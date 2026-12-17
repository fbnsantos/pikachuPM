# -*- coding: utf-8 -*-
"""DINOv3 → vectores. Camada de modelo do pacote pkdino (usada pelo adaptador do Model Runtime e pelos trabalhos em lote).

Implementação oficial: github.com/facebookresearch/dinov3 (Meta, «DINOv3 License», 19-08-2025) e os pesos em Hugging Face
(facebook/dinov3-*-pretrain-lvd1689m|sat493m, acesso com aceitação dos termos). Este pacote NÃO inclui nem redistribui código nem pesos do
DINOv3: o administrador obtém-nos da Meta/Hugging Face (aceitando a licença), importa-os para o MinIO (ai-models) e regista o modelo no
Model Registry; o agente instala-os de lá. Ver LICENSE_NOTICE.md.

Backends:
  transformers  AutoModel.from_pretrained(<pasta do modelo instalada>)   (transformers >= 4.56) — o normal
  hub           torch.hub.load(<repo>, <entrada>, source="local", weights=<ficheiro>)  — repo oficial clonado dentro da pasta do modelo
  fake          só para testes (PK_DINO_ALLOW_FAKE=1): características de cor/grelha de imagens PPM, sem torch nem Pillow

Pré-processamento (README oficial): redimensionar para size×size (bicúbico, antialias), escala 0–1, normalizar com as médias/desvios do
conjunto de pré-treino (LVD-1689M: imagens web; SAT-493M: satélite). O tamanho tem de ser múltiplo de 16 (patch).
"""
import math
import os
import struct

LICENSE_ID = "dinov3-license"
NORMS = {"lvd": ((0.485, 0.456, 0.406), (0.229, 0.224, 0.225)), "sat": ((0.430, 0.411, 0.296), (0.213, 0.156, 0.143))}
POOLINGS = ("cls", "mean", "cls_mean")
CROP_MODES = ("square_pad", "stretch")
# variantes publicadas (dimensão do embedding por token; ConvNeXt não verificada)
VARIANTS = {"dinov3-vits16": 384, "dinov3-vits16plus": 384, "dinov3-vitb16": 768, "dinov3-vitl16": 1024, "dinov3-vith16plus": 1280, "dinov3-vit7b16": 4096}
FILL = (124, 116, 104)


class DinoError(RuntimeError):
    pass


def norm_config(c):
    """Parâmetros de embedding validados (iguais para o lote, o adaptador e o registo de proveniência)."""
    c = dict(c or {})
    o = {"backend": c.get("backend") or "transformers", "size": int(c.get("size") or 224), "pooling": c.get("pooling") or "cls",
         "norm": c.get("norm") or "lvd", "crop_mode": c.get("crop_mode") or "square_pad", "context": float(c.get("context", 0.1)),
         "min_side": int(c.get("min_side") or 16), "dtype": c.get("dtype") or "auto", "batch_size": int(c.get("batch_size") or 32)}
    if o["backend"] not in ("transformers", "hub", "fake"):
        raise DinoError("backend desconhecido: %s" % o["backend"])
    if o["backend"] == "fake" and os.environ.get("PK_DINO_ALLOW_FAKE") != "1":
        raise DinoError("o backend fake só existe para testes")
    if o["size"] % 16 or not 64 <= o["size"] <= 1024:
        raise DinoError("size: múltiplo de 16 entre 64 e 1024")
    if o["pooling"] not in POOLINGS:
        raise DinoError("pooling: %s" % "|".join(POOLINGS))
    if o["norm"] not in NORMS:
        raise DinoError("norm: lvd (imagens) ou sat (satélite)")
    if o["crop_mode"] not in CROP_MODES:
        raise DinoError("crop_mode: %s" % "|".join(CROP_MODES))
    if not 0 <= o["context"] <= 1:
        raise DinoError("context: fracção 0–1")
    if o["dtype"] not in ("auto", "float32", "float16", "bfloat16"):
        raise DinoError("dtype inválido")
    o["batch_size"] = max(1, min(256, o["batch_size"]))
    return o


def square_box(box, size, context, min_side):
    """Região quadrada (pode sair da imagem) à volta de `box` com margem de contexto."""
    x1, y1, x2, y2 = [float(v) for v in box]
    w, h = max(x2 - x1, 1.0), max(y2 - y1, 1.0)
    side = max(w, h, float(min_side)) * (1.0 + 2.0 * context)
    cx, cy = (x1 + x2) / 2.0, (y1 + y2) / 2.0
    return (cx - side / 2.0, cy - side / 2.0, cx + side / 2.0, cy + side / 2.0)


def l2(v):
    n = math.sqrt(sum(x * x for x in v)) or 1.0
    return [x / n for x in v]


# ── imagem mínima para testes (PPM P6) ──
class PpmImage:
    def __init__(self, w, h, data):
        self.size, self.data = (w, h), data

    @classmethod
    def open(cls, path):
        with open(path, "rb") as f:
            raw = f.read()
        parts = raw.split(None, 4)
        if parts[0] != b"P6":
            raise DinoError("o backend de teste só lê PPM (P6)")
        w, h = int(parts[1]), int(parts[2])
        return cls(w, h, raw[len(raw) - w * h * 3:])

    def crop(self, box):
        w, h = self.size
        x1, y1, x2, y2 = [int(round(v)) for v in box]
        x1, y1, x2, y2 = max(0, x1), max(0, y1), min(w, max(x2, x1 + 1)), min(h, max(y2, y1 + 1))
        rows = [self.data[(y * w + x1) * 3:(y * w + x2) * 3] for y in range(y1, y2)]
        return PpmImage(max(1, x2 - x1), max(1, y2 - y1), b"".join(rows))


class FakeBackend:
    """Determinístico e sem dependências: cor média + grelha 4×4 de luminância. Só para testes."""
    name = "fake"
    dims = 19

    def __init__(self, cfg, model_dir):
        self.cfg = cfg

    def open(self, path):
        return PpmImage.open(path)

    def size_of(self, img):
        return img.size

    def crop(self, img, box):
        return img.crop(box) if box else img

    def embed(self, imgs):
        out = []
        for im in imgs:
            w, h = im.size
            d = im.data
            n = w * h
            feats = [sum(d[c::3]) / (255.0 * n) for c in range(3)]
            for gy in range(4):
                for gx in range(4):
                    ys, ye = gy * h // 4, max(gy * h // 4 + 1, (gy + 1) * h // 4)
                    xs, xe = gx * w // 4, max(gx * w // 4 + 1, (gx + 1) * w // 4)
                    acc, c = 0, 0
                    for y in range(ys, min(ye, h)):
                        for x in range(xs, min(xe, w)):
                            i = (y * w + x) * 3
                            acc += d[i] * 0.3 + d[i + 1] * 0.59 + d[i + 2] * 0.11
                            c += 1
                    feats.append(acc / (255.0 * max(c, 1)))
            out.append(l2([f - 0.25 for f in feats]))
        return out

    def info(self):
        return {"backend": "fake", "revision": None, "weights": []}


class TorchBackend:
    """transformers / hub. Importa torch dentro do ambiente do modelo (nunca no agente base)."""

    def __init__(self, cfg, model_dir):
        try:
            import torch
            from PIL import Image
        except ImportError as e:
            raise DinoError("faltam dependências no ambiente do modelo (%s): torch e Pillow — instala-as numa receita/venv" % e)
        self.torch, self.Image, self.cfg = torch, Image, cfg
        self.name = cfg["backend"]
        self.device = "cuda" if torch.cuda.is_available() else "cpu"
        dtype = cfg["dtype"]
        if dtype == "auto":
            dtype = "float16" if self.device == "cuda" else "float32"
        self.dtype = getattr(torch, dtype)
        self.patch = 16
        if self.name == "transformers":
            try:
                import transformers
                from transformers import AutoModel
            except ImportError as e:
                raise DinoError("falta transformers >= 4.56: %s" % e)
            self.model = AutoModel.from_pretrained(model_dir, torch_dtype=self.dtype, local_files_only=True)
            c = self.model.config
            self.patch = int(getattr(c, "patch_size", 16))
            self.regs = int(getattr(c, "num_register_tokens", 4))
            self.hidden = int(c.hidden_size)
            self.revision = getattr(c, "_commit_hash", None) or str(getattr(transformers, "__version__", ""))
        else:   # hub: <model_dir>/repo (clone oficial) + <model_dir>/<weights> ; entrada em cfg["hub_entry"]
            repo = os.path.join(model_dir, "repo")
            entry = cfg.get("hub_entry") or "dinov3_vits16"
            wfile = cfg.get("hub_weights") or "weights.pth"
            if not os.path.isdir(repo):
                raise DinoError("backend hub: falta o clone oficial em <modelo>/repo (github.com/facebookresearch/dinov3)")
            self.model = torch.hub.load(repo, entry, source="local", weights=os.path.join(model_dir, wfile))
            self.regs = int(getattr(self.model, "n_storage_tokens", 4))
            self.hidden = int(getattr(self.model, "embed_dim"))
            self.revision = entry
        self.model.to(self.device).eval()
        mean, std = NORMS[cfg["norm"]]
        self.mean = torch.tensor(mean, dtype=torch.float32, device=self.device).view(1, 3, 1, 1)
        self.std = torch.tensor(std, dtype=torch.float32, device=self.device).view(1, 3, 1, 1)
        if cfg["size"] % self.patch:
            raise DinoError("size tem de ser múltiplo do patch (%d)" % self.patch)
        self.dims = self.hidden * (2 if cfg["pooling"] == "cls_mean" else 1)

    def open(self, path):
        return self.Image.open(path).convert("RGB")

    def size_of(self, img):
        return img.size

    def crop(self, img, box):
        if not box:
            return img
        if self.cfg["crop_mode"] == "stretch":
            x1, y1, x2, y2 = [int(round(v)) for v in box]
            return img.crop((max(0, x1), max(0, y1), min(img.size[0], max(x2, x1 + 1)), min(img.size[1], max(y2, y1 + 1))))
        sx1, sy1, sx2, sy2 = [int(round(v)) for v in square_box(box, img.size, self.cfg["context"], self.cfg["min_side"])]
        side = max(sx2 - sx1, 1)
        canvas = self.Image.new("RGB", (side, side), FILL)
        ix1, iy1, ix2, iy2 = max(sx1, 0), max(sy1, 0), min(sx2, img.size[0]), min(sy2, img.size[1])
        if ix2 > ix1 and iy2 > iy1:
            canvas.paste(img.crop((ix1, iy1, ix2, iy2)), (ix1 - sx1, iy1 - sy1))
        return canvas

    def embed(self, imgs):
        torch, S = self.torch, self.cfg["size"]
        xs = []
        for im in imgs:
            r = im.resize((S, S), self.Image.BICUBIC)
            xs.append(torch.frombuffer(bytearray(r.tobytes()), dtype=torch.uint8).view(S, S, 3).permute(2, 0, 1))
        x = torch.stack(xs).to(self.device).float() / 255.0
        x = ((x - self.mean) / self.std).to(self.dtype)
        with torch.inference_mode():
            if self.name == "transformers":
                o = self.model(pixel_values=x)
                seq = o.last_hidden_state
                expect = 1 + self.regs + (S // self.patch) ** 2
                if seq.shape[1] != expect:
                    raise DinoError("saída inesperada do modelo: %d tokens (esperados %d = 1 CLS + %d registos + %d patches)" % (seq.shape[1], expect, self.regs, (S // self.patch) ** 2))
                cls, patches = o.pooler_output if getattr(o, "pooler_output", None) is not None else seq[:, 0], seq[:, 1 + self.regs:]
            else:
                f = self.model.forward_features(x)
                cls, patches = f["x_norm_clstoken"], f["x_norm_patchtokens"]
            pool = self.cfg["pooling"]
            v = cls if pool == "cls" else patches.mean(1) if pool == "mean" else torch.cat([torch.nn.functional.normalize(cls.float(), dim=-1), torch.nn.functional.normalize(patches.float().mean(1), dim=-1)], dim=-1)
            v = torch.nn.functional.normalize(v.float(), dim=-1)
        return v.cpu().tolist()

    def info(self):
        return {"backend": self.name, "revision": self.revision, "device": self.device, "dtype": str(self.dtype).replace("torch.", "")}


def make_backend(cfg, model_dir):
    cfg = norm_config(cfg)
    return (FakeBackend if cfg["backend"] == "fake" else TorchBackend)(cfg, model_dir), cfg


class Embedder:
    """Imagens completas, regiões (box) e objectos anotados → vectores L2-normalizados (produto interno = coseno)."""

    def __init__(self, cfg, model_dir):
        self.be, self.cfg = make_backend(cfg, model_dir)
        self.dims = self.be.dims

    def embed_images(self, paths_boxes):
        """[(caminho, box|None)] → [vector]; abre cada imagem uma vez por chamada (agrupa por caminho)."""
        cache, crops = {}, []
        for p, b in paths_boxes:
            if p not in cache:
                cache = {p: self.be.open(p)}   # só a última imagem fica em memória: o chamador ordena por imagem
            im = cache[p]
            crops.append(self.be.crop(im, b))
        out = []
        bs = self.cfg["batch_size"]
        for i in range(0, len(crops), bs):
            out += self.be.embed(crops[i:i + bs])
        return out

    def info(self):
        return dict(self.be.info(), dims=self.dims, **{k: self.cfg[k] for k in ("size", "pooling", "norm", "crop_mode", "context")})


# ── formato dos fragmentos: float16 pequeno-endian, linha a linha ──
def pack_f16(vec):
    return struct.pack("<%de" % len(vec), *vec)


def unpack_f16(buf, dims):
    n = len(buf) // (2 * dims)
    flat = struct.unpack("<%de" % (n * dims), buf[:n * dims * 2])
    return [list(flat[i * dims:(i + 1) * dims]) for i in range(n)]
