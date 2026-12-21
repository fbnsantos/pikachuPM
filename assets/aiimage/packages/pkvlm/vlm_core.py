# -*- coding: utf-8 -*-
"""VLM local (imagem + texto → texto) para o Agentic Labeling. Perguntas fechadas: a resposta é sempre reduzida a sim/não/incerto ou a ids de classes
conhecidas; o texto livre só se usa para escrever planos (modo think), que o PK valida. Backends: transformers e fake (só com PK_VLM_ALLOW_FAKE=1)."""
import json
import os
import re

DEFAULTS = {"backend": "transformers", "dtype": "auto", "max_side": 1280, "max_new_tokens": 64}


class VlmError(Exception):
    pass


class TransformersBackend:
    """AutoProcessor + AutoModelForImageTextToText com o chat template do modelo. Pesos da pasta local (MinIO → agente), nunca do hub."""
    name = "transformers"

    def __init__(self, cfg, model_dir, device):
        import torch
        import transformers
        cls = getattr(transformers, "AutoModelForImageTextToText", None) or getattr(transformers, "AutoModelForMultimodalLM", None)
        if cls is None:
            raise VlmError("versão do transformers sem AutoModelForImageTextToText: actualiza a receita vlm-transformers")
        self.torch, self.device = torch, device
        self.proc = transformers.AutoProcessor.from_pretrained(model_dir, local_files_only=True)
        dt = {"fp16": torch.float16, "bf16": torch.bfloat16, "fp32": torch.float32}.get(cfg.get("dtype"), "auto")
        self.model = cls.from_pretrained(model_dir, torch_dtype=dt if device != "cpu" else torch.float32, local_files_only=True).to(device).eval()

    def open(self, path):
        from PIL import Image
        return Image.open(path).convert("RGB")   # sem rodar pelo EXIF: o mesmo referencial do SAM 3 e do Grounding DINO

    def size(self, im):
        return im.width, im.height

    def region(self, im, box):
        """Recorte com contexto e a região marcada a vermelho."""
        from PIL import ImageDraw
        x1, y1, x2, y2 = box
        mx, my = max(16, (x2 - x1) * .35), max(16, (y2 - y1) * .35)
        o = (int(max(0, x1 - mx)), int(max(0, y1 - my)), int(min(im.width, x2 + mx)), int(min(im.height, y2 + my)))
        c = im.crop(o)
        ImageDraw.Draw(c).rectangle([x1 - o[0], y1 - o[1], x2 - o[0], y2 - o[1]], outline=(255, 0, 0), width=max(2, int(max(c.size) / 200)))
        return c

    def ask(self, im, text, cfg, max_new):
        content = [{"type": "text", "text": text}]
        if im is not None:
            k = cfg["max_side"] / max(im.size)
            content.insert(0, {"type": "image", "image": im.resize((max(28, round(im.width * k)), max(28, round(im.height * k)))) if k < 1 else im})
        inp = self.proc.apply_chat_template([{"role": "user", "content": content}], add_generation_prompt=True, tokenize=True, return_dict=True, return_tensors="pt").to(self.device)
        with self.torch.inference_mode():
            out = self.model.generate(**inp, max_new_tokens=max_new, do_sample=False)
        return self.proc.batch_decode(out[:, inp["input_ids"].shape[1]:], skip_special_tokens=True)[0].strip()


class FakeBackend:
    """Testes: a «imagem» é um JSON {"w","h","objects":[{"box","text"}]}; responde pelo que lá está."""
    name = "fake"

    def __init__(self, cfg, model_dir, device):
        pass

    def open(self, path):
        with open(path, encoding="utf-8") as f:
            return json.load(f)

    def size(self, im):
        return im["w"], im["h"]

    def region(self, im, box):
        x, y = (box[0] + box[2]) / 2, (box[1] + box[3]) / 2
        return {"objects": [o for o in im["objects"] if o["box"][0] <= x <= o["box"][2] and o["box"][1] <= y <= o["box"][3]]}

    def ask(self, im, text, cfg, max_new):
        if im is None:
            return os.environ.get("PK_VLM_FAKE_TEXT", "")
        have = [o.get("truth") or o["text"] for o in im["objects"]]
        if "JSON list" in text:
            return "Sure: %s" % json.dumps([int(i) for i, n in re.findall(r"^(\d+): (.+)$", text, re.M) if n in have])
        return "Yes." if any(h in text for h in have) else "no"


def make_backend(cfg, model_dir, device):
    b = cfg.get("backend") or "transformers"
    if b == "fake":
        if os.environ.get("PK_VLM_ALLOW_FAKE") != "1":
            raise VlmError("backend fake só nos testes")
        return FakeBackend(cfg, model_dir, device)
    if b != "transformers":
        raise VlmError("backend desconhecido: %s" % b)
    return TransformersBackend(cfg, model_dir, device)


def yes_no(text):
    m = re.match(r"\W*(yes|no|sim|n[aã]o|unsure)\b", (text or "").strip().lower())
    return {"yes": "yes", "sim": "yes", "no": "no", "nao": "no", "não": "no"}.get(m.group(1), "unsure") if m else "unsure"


def class_ids(text, allowed):
    m = re.search(r"\[[\d,\s]*\]", text or "")
    if not m:
        raise VlmError("resposta sem lista de classes: %s" % (text or "")[:80])
    return [i for i in dict.fromkeys(json.loads(m.group(0))) if i in allowed]


class Engine:
    def __init__(self, backend, cfg):
        self.be, self.cfg = backend, dict(DEFAULTS, **{k: v for k, v in (cfg or {}).items() if v is not None})

    def _yn(self, im, q):
        return yes_no(self.be.ask(im, q + "\nAnswer with one word: yes, no or unsure.", self.cfg, 8))

    def filter(self, path, question):
        im = self.be.open(path)
        w, h = self.be.size(im)
        return {"width": w, "height": h, "answer": self._yn(im, "Question about this image: " + question)}

    def classify(self, path, classes):
        im = self.be.open(path)
        w, h = self.be.size(im)
        t = self.be.ask(im, "Which of these classes are clearly visible in the image?\n%s\nAnswer with only a JSON list of ids, for example [1, 4]. Use [] if none." % "\n".join("%d: %s" % (c["id"], c["name"]) for c in classes),
                        self.cfg, int(self.cfg["max_new_tokens"]))
        return {"width": w, "height": h, "classes": [{"id": i} for i in class_ids(t, {c["id"] for c in classes})]}

    def verify(self, path, regions, question):
        im = self.be.open(path)
        w, h = self.be.size(im)
        out = []
        for r in regions:
            a = self._yn(self.be.region(im, r["box"]), "The red rectangle marks one object. Is that object: %s?%s" % (r["label"], " " + question if question else ""))
            out.append({"id": r["id"], "ok": {"yes": True, "no": False}.get(a)})
        return {"width": w, "height": h, "regions": out}

    def think(self, text):
        return {"text": self.be.ask(None, text, self.cfg, 2048)[:20000]}
