# -*- coding: utf-8 -*-
"""Edição de imagens por instrução (imagem + texto → imagem nova) com modelos abertos, sempre a partir da pasta local (MinIO → agente), nunca do hub.
Backends: diffusers (FLUX.2 klein 4B, Qwen-Image-Edit) e fake (só com PK_GENIMG_ALLOW_FAKE=1). As imagens geradas são sintéticas: levam essa
indicação no EXIF e o PK regista-as como tal. O original nunca é alterado."""
import hashlib
import json
import math
import os
import zlib

# classe do pipeline (model_index.json) → omissões; need = VRAM livre (MB, estimativa) para ficar todo na GPU; com menos, passa por componentes (mais lento)
KINDS = {
    "Flux2KleinPipeline": {"steps": 4, "guidance": 1.0, "quant": "none", "need": {"none": 21000, "4bit": 10000}},
    "QwenImageEditPlusPipeline": {"steps": 40, "guidance": 4.0, "quant": "4bit", "need": {"none": 66000, "4bit": 23000}},
}
DEFAULTS = {"backend": "diffusers", "quant": None, "offload": False, "steps": None, "guidance": None, "max_mp": 1.0, "negative": " "}
MARK = "Synthetic image (AI-generated) - PK AI Image"


class GenError(Exception):
    pass


def fit(w, h, max_mp):
    """Tamanho de trabalho: mantém a proporção, nunca aumenta, múltiplos de 16 (o que os modelos aceitam), lado mínimo 256."""
    if w < 1 or h < 1:
        raise GenError("imagem sem dimensões")
    k = min(1.0, math.sqrt(float(max_mp) * 1048576.0 / (w * h)))
    return tuple(max(256, int(round(v * k / 16.0)) * 16) for v in (w, h))


def seed_for(seed, sha, variant):
    """Semente própria de cada resultado: o mesmo pedido repete o mesmo ruído, e variantes da mesma imagem são diferentes."""
    return (int(seed) + zlib.crc32(sha.encode()) + int(variant) * 7919) % 2147483647


def sha_file(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for b in iter(lambda: f.read(1 << 20), b""):
            h.update(b)
    return h.hexdigest()


class DiffusersBackend:
    name = "diffusers"

    def __init__(self, cfg, model_dir, device):
        import diffusers
        import torch
        import transformers
        try:
            with open(os.path.join(model_dir, "model_index.json"), encoding="utf-8") as f:
                idx = json.load(f)
        except (OSError, ValueError):
            raise GenError("falta o model_index.json do modelo (formato diffusers)")
        self.kind = idx.get("_class_name")
        if self.kind not in KINDS:
            raise GenError("tipo de modelo não suportado: %s" % self.kind)
        cls = getattr(diffusers, self.kind, None)
        if cls is None:
            raise GenError("a versão do diffusers (%s) não tem %s: actualiza a receita genimg" % (diffusers.__version__, self.kind))
        if device == "cpu":
            raise GenError("este modelo precisa de uma GPU")
        self.torch = torch
        quant = cfg.get("quant") or KINDS[self.kind]["quant"]
        kw = {"torch_dtype": torch.bfloat16, "local_files_only": True}
        comps = {}
        if quant == "4bit":
            opt = {"load_in_4bit": True, "bnb_4bit_quant_type": "nf4", "bnb_4bit_compute_dtype": torch.bfloat16}
            for part, lib in (("transformer", diffusers), ("text_encoder", transformers)):
                comps[part] = getattr(lib, idx[part][1]).from_pretrained(model_dir, subfolder=part, quantization_config=lib.BitsAndBytesConfig(**opt), **kw)
        elif quant != "none":
            raise GenError("quant: none ou 4bit")
        self.pipe = cls.from_pretrained(model_dir, **dict(kw, **comps))
        free = torch.cuda.mem_get_info()[0] / 1048576.0
        if not cfg.get("offload") and free + torch.cuda.memory_allocated() / 1048576.0 >= KINDS[self.kind]["need"][quant]:
            self.pipe.to(device)
            self.placement = "gpu"
        else:
            self.pipe.enable_model_cpu_offload()
            self.placement = "offload"
        self.pipe.set_progress_bar_config(disable=True)
        self.quant = quant

    def open(self, path):
        from PIL import Image, ImageOps
        im = Image.open(path)
        if im.mode not in ("RGB", "RGBA", "L", "P", "LA", "CMYK", "YCbCr"):
            raise GenError("só imagens a cores de 8 bits (esta é %s)" % im.mode)
        return ImageOps.exif_transpose(im).convert("RGB")

    def size(self, im):
        return im.width, im.height

    def edit(self, im, prompt, seed, size, cfg):
        k = KINDS[self.kind]
        g = cfg.get("guidance")
        a = {"image": im if im.size == size else im.resize(size, 1), "prompt": prompt, "width": size[0], "height": size[1],
             "num_inference_steps": int(cfg.get("steps") or k["steps"]), "generator": self.torch.Generator("cpu").manual_seed(seed)}
        g = k["guidance"] if g is None else float(g)
        if self.kind == "QwenImageEditPlusPipeline":
            a.update(image=[a["image"]], true_cfg_scale=g, negative_prompt=cfg.get("negative") or " ", guidance_scale=1.0)
        else:
            a["guidance_scale"] = g
        with self.torch.inference_mode():
            out = self.pipe(**a).images[0].convert("RGB")
        if all(lo == hi for lo, hi in out.getextrema()):
            raise GenError("o modelo devolveu uma imagem vazia")
        return out

    def save(self, im, path, max_side=None):
        from PIL import Image
        if max_side:
            im = im.copy()
            im.thumbnail((max_side, max_side), 1)
        ex = Image.Exif()
        ex[270], ex[305] = MARK, "pkgenimg"
        im.save(path, "JPEG", quality=80 if max_side else 95, subsampling=2 if max_side else 0, exif=ex)


class FakeBackend:
    """Testes: a «imagem» é um JSON {"w","h","v"}; a instrução «boom» falha."""
    name, kind, placement, quant = "fake", "fake", "cpu", "none"

    def __init__(self, cfg, model_dir, device):
        pass

    def open(self, path):
        with open(path, encoding="utf-8") as f:
            return json.load(f)

    def size(self, im):
        return im["w"], im["h"]

    def edit(self, im, prompt, seed, size, cfg):
        if "boom" in prompt or im.get("v") == "boom":
            raise RuntimeError("CUDA out of memory")
        return {"w": size[0], "h": size[1], "v": "%s|%s|%d" % (im["v"], prompt, seed)}

    def save(self, im, path, max_side=None):
        with open(path, "w", encoding="utf-8") as f:
            json.dump(dict(im, thumb=bool(max_side)), f, sort_keys=True)


def make_backend(cfg, model_dir, device):
    b = cfg.get("backend") or "diffusers"
    if b == "fake":
        if os.environ.get("PK_GENIMG_ALLOW_FAKE") != "1":
            raise GenError("backend fake só nos testes")
        return FakeBackend(cfg, model_dir, device)
    if b != "diffusers":
        raise GenError("backend desconhecido: %s" % b)
    return DiffusersBackend(cfg, model_dir, device)


class Engine:
    def __init__(self, backend, cfg):
        self.be, self.cfg = backend, dict(DEFAULTS, **{k: v for k, v in (cfg or {}).items() if v is not None})

    def edit(self, im, prompt, seed):
        size = fit(*self.be.size(im), max_mp=self.cfg["max_mp"])
        return self.be.edit(im, prompt, seed, size, self.cfg)
