# -*- coding: utf-8 -*-
"""Núcleo do pacote pkgrounding (Grounding DINO, detecção open-vocabulary) — só biblioteca padrão fora dos backends reais.
Texto em linguagem natural → caixas. Cada previsão sai como PROPOSTA no formato pk-aiimage-annotation (type bbox, origin model, status pending) com o
modelo, a versão, o prompt, os parâmetros e a confiança. Nunca se valida nada aqui (e o PK também não valida detecções por política)."""
import json
import os
import re
import threading
import time
import uuid
from collections import OrderedDict

MODEL_NAME = "grounding-dino"
MAX_PROMPTS = 32
MAX_TEXT = 100
MAX_CAPTION = 800            # o modelo corta a 256 tokens (max_text_len): prompts longos não ficam todos
RESULT_BYTES = 150000
SHA_RE = re.compile(r"^[0-9a-f]{64}$")
DEFAULTS = {"backend": "transformers", "dtype": "fp32", "box_threshold": 0.35, "text_threshold": 0.25, "nms_iou": 0.7, "checkpoint": None, "config": None}


class GdError(ValueError):
    pass


class Cancelled(Exception):
    pass


def _num(v, lo, hi, name):
    if isinstance(v, bool) or not isinstance(v, (int, float)) or v != v or v < lo or v > hi:
        raise GdError("%s: número entre %s e %s" % (name, lo, hi))
    return float(v)


def norm_prompts(ps):
    """[{text, class_id}] → lista normalizada. Cada frase é um conceito («cacho de uvas», «a red car»); o modelo recebe-as em minúsculas separadas por pontos."""
    if not isinstance(ps, list) or not ps or len(ps) > MAX_PROMPTS:
        raise GdError("prompts: 1–%d frases" % MAX_PROMPTS)
    out, seen = [], set()
    for i, p in enumerate(ps):
        if not isinstance(p, dict):
            raise GdError("prompts[%d]: objecto {text, class_id}" % i)
        t = re.sub(r"\s+", " ", str(p.get("text") or "")).strip().strip(".").strip().lower()
        if not t or len(t) > MAX_TEXT or "." in t:
            raise GdError("prompts[%d].text: 1–%d caracteres, sem pontos" % (i, MAX_TEXT))
        try:
            cid = int(p.get("class_id"))
        except (TypeError, ValueError):
            raise GdError("prompts[%d].class_id: classe da ontologia em falta" % i)
        if t in seen:
            raise GdError("prompts[%d]: frase repetida «%s»" % (i, t))
        seen.add(t)
        out.append({"text": t, "class_id": cid})
    if len(caption(out)) > MAX_CAPTION:
        raise GdError("prompts: texto total demasiado longo (máx. %d caracteres; o modelo lê no máximo 256 tokens)" % MAX_CAPTION)
    return out


def caption(prompts):
    return ". ".join(p["text"] for p in prompts) + "."


def norm_opts(o):
    o = o or {}
    return {"box_threshold": _num(o.get("box_threshold", DEFAULTS["box_threshold"]), 0.01, 0.99, "box_threshold"),
            "text_threshold": _num(o.get("text_threshold", DEFAULTS["text_threshold"]), 0.01, 0.99, "text_threshold"),
            "nms_iou": _num(o.get("nms_iou", DEFAULTS["nms_iou"]), 0.1, 1.0, "nms_iou"), "max_results": int(max(1, min(500, int(o.get("max_results") or 100))))}


def match_prompt(label, prompts):
    """Associa a frase devolvida pelo modelo a um prompt (igual; senão a maior frase contida ou que contém). None = não se sabe a classe."""
    l = re.sub(r"[\s.]+", " ", str(label or "").lower()).strip()
    if not l:
        return None
    for p in prompts:
        if p["text"] == l:
            return p
    best = None
    for p in prompts:
        if p["text"] in l or l in p["text"]:
            if best is None or len(p["text"]) > len(best["text"]):
                best = p
    return best


def iou(a, b):
    ix = max(0.0, min(a[2], b[2]) - max(a[0], b[0]))
    iy = max(0.0, min(a[3], b[3]) - max(a[1], b[1]))
    i = ix * iy
    u = (a[2] - a[0]) * (a[3] - a[1]) + (b[2] - b[0]) * (b[3] - b[1]) - i
    return i / u if u > 0 else 0.0


def nms(dets, thr):
    """Por classe: mantém a de maior confiança e descarta as que se sobrepõem em mais de `thr`."""
    keep = []
    for d in sorted(dets, key=lambda d: -d["score"]):
        if all(k["class_id"] != d["class_id"] or iou(k["box"], d["box"]) <= thr for k in keep):
            keep.append(d)
    return keep


def to_annotation(d, prompt, opts, size, version, ref=None, run_id=None, sha=None, backend=None):
    """d: {"box": [x1,y1,x2,y2] em píxeis da imagem original, "score", "phrase"} → anotação bbox (proposta).
    Regista modelo+versão (model), prompt e frase detectada (attributes) e parâmetros (ext.grounding)."""
    h, w = size
    x1, y1 = max(0.0, min(d["box"][0], w)), max(0.0, min(d["box"][1], h))
    x2, y2 = max(0.0, min(d["box"][2], w)), max(0.0, min(d["box"][3], h))
    a = {"id": "gd-" + uuid.uuid4().hex[:12], "type": "bbox", "class": {"id": prompt["class_id"]},
         "bbox": {"x": round(x1, 2), "y": round(y1, 2), "w": round(x2 - x1, 2), "h": round(y2 - y1, 2)},
         "origin": "model", "status": "pending", "model": {"name": MODEL_NAME, "version": str(version)},
         "confidence": round(max(0.0, min(1.0, float(d["score"]))), 4),
         "attributes": {"gd_prompt": prompt["text"], "gd_phrase": str(d.get("phrase") or prompt["text"])[:200]},
         "ext": {"grounding": {"box_threshold": opts["box_threshold"], "text_threshold": opts["text_threshold"], "nms_iou": opts["nms_iou"], "backend": backend}}}
    if sha and SHA_RE.match(sha):
        a["image"] = sha
    if ref:
        a["model"]["ref"] = ref
    if run_id:
        a["model"]["run_id"] = str(run_id)[:64]
    return a


def fit_result(anns, limit=RESULT_BYTES):
    anns = sorted(anns, key=lambda a: -(a.get("confidence") or 0))
    while anns and len(json.dumps(anns, separators=(",", ":"))) > limit:
        anns = anns[:-max(1, len(anns) // 10)]
    return anns


class Cancels:
    def __init__(self):
        self.s = OrderedDict()
        self.lock = threading.Lock()

    def cancel(self, rid):
        with self.lock:
            self.s[rid] = time.time()
            while len(self.s) > 512:
                self.s.popitem(last=False)

    def is_cancelled(self, rid):
        return bool(rid) and rid in self.s


class Stats:
    def __init__(self, n=200):
        self.n, self.rows, self.total, self.lock = n, [], 0, threading.Lock()

    def add(self, **kv):
        with self.lock:
            self.rows.append(kv)
            self.total += 1
            if len(self.rows) > self.n:
                self.rows.pop(0)

    @staticmethod
    def pct(vals, q):
        v = sorted(vals)
        return round(v[min(len(v) - 1, int(round(q * (len(v) - 1))))], 1) if v else None

    def summary(self):
        with self.lock:
            rows = list(self.rows)
        out = {"requests": self.total, "window": len(rows)}
        vals = [r["total_ms"] for r in rows if isinstance(r.get("total_ms"), (int, float))]
        out["total_ms"] = {"p50": self.pct(vals, .5), "p95": self.pct(vals, .95), "max": round(max(vals), 1) if vals else None}
        out["peak_vram_mb"] = max([r["vram_mb"] for r in rows if isinstance(r.get("vram_mb"), (int, float))] or [None]) if rows else None
        return out


# ── backends: open(path) → imagem; size_of → (h, w); detect(im, caption, opts) → [{"box": xyxy px, "score", "phrase"}] ──
class FakeBackend:
    """Só para testes (PK_GD_ALLOW_FAKE=1): «imagens» são JSON {"w","h","objects":[{"box","score","text"}]}."""
    name = "fake"

    def __init__(self, cfg=None):
        if os.environ.get("PK_GD_ALLOW_FAKE") != "1":
            raise GdError("o backend fake só existe com PK_GD_ALLOW_FAKE=1 (testes)")
        self.delay = float((cfg or {}).get("fake_delay_s") or 0)

    def open(self, path):
        with open(path, encoding="utf-8") as f:
            return json.load(f)

    def size_of(self, im):
        return im["h"], im["w"]

    def detect(self, im, cap, opts):
        time.sleep(self.delay)
        phrases = [p.strip() for p in cap.split(".") if p.strip()]
        return [{"box": o["box"], "score": o.get("score", .9), "phrase": o.get("text", "")} for o in im["objects"]
                if o.get("score", .9) >= opts["box_threshold"] and any(p in o.get("text", "") or o.get("text", "") in p for p in phrases)]

    def vram_mb(self):
        return 0

    def free(self):
        pass


class TransformersBackend:
    """transformers: AutoProcessor + AutoModelForZeroShotObjectDetection (GroundingDinoForObjectDetection). Pesos da pasta local (MinIO → agente), nunca do hub."""
    name = "transformers"

    def __init__(self, cfg, model_dir, device):
        import torch
        from transformers import AutoModelForZeroShotObjectDetection, AutoProcessor
        self.torch, self.device = torch, device
        self.proc = AutoProcessor.from_pretrained(model_dir)
        dt = {"fp16": torch.float16, "fp32": torch.float32}.get(cfg.get("dtype", "fp32"), torch.float32)
        self.model = AutoModelForZeroShotObjectDetection.from_pretrained(model_dir, torch_dtype=dt if device != "cpu" else torch.float32).to(device).eval()

    def open(self, path):
        from PIL import Image
        return Image.open(path).convert("RGB")

    def size_of(self, im):
        return im.height, im.width

    def detect(self, im, cap, opts):
        import inspect
        t = self.torch
        h, w = self.size_of(im)
        inp = self.proc(images=im, text=cap, return_tensors="pt").to(self.device)
        with t.inference_mode():
            out = self.model(**inp)
        fn = self.proc.post_process_grounded_object_detection
        names = inspect.signature(fn).parameters     # a documentação usa `threshold`; o cartão do modelo, `box_threshold`
        kw = {"text_threshold": opts["text_threshold"], "target_sizes": [(h, w)]}
        kw["threshold" if "threshold" in names else "box_threshold"] = opts["box_threshold"]
        if "input_ids" in names:
            kw["input_ids"] = inp["input_ids"]
        r = fn(out, **kw)[0]
        labels = r.get("text_labels") or r.get("labels") or []
        return [{"box": [float(x) for x in b], "score": float(s), "phrase": str(l)} for b, s, l in zip(r["boxes"].tolist(), r["scores"].tolist(), labels)]

    def vram_mb(self):
        t = self.torch
        return round(t.cuda.memory_reserved() / 1048576) if t.cuda.is_available() and str(self.device).startswith("cuda") else 0

    def free(self):
        self.model = None
        try:
            self.torch.cuda.empty_cache()
        except Exception:
            pass


class OfficialBackend:
    """Repositório IDEA-Research/GroundingDINO: load_model + predict (caixas normalizadas cx,cy,w,h → convertidas para xyxy em píxeis)."""
    name = "official"

    def __init__(self, cfg, model_dir, device):
        import torch
        from groundingdino.util.inference import load_model
        if not cfg.get("config") or not cfg.get("checkpoint"):
            raise GdError("o backend official precisa de params.config e params.checkpoint (ficheiros dentro da pasta do modelo)")
        self.torch = torch
        self.model = load_model(os.path.join(model_dir, cfg["config"]), os.path.join(model_dir, cfg["checkpoint"]), device=device)
        self.device = device

    def open(self, path):
        from groundingdino.util.inference import load_image
        return load_image(path)      # (imagem original, tensor)

    def size_of(self, im):
        return im[0].shape[0], im[0].shape[1]

    def detect(self, im, cap, opts):
        from groundingdino.util.inference import predict
        h, w = self.size_of(im)
        boxes, logits, phrases = predict(model=self.model, image=im[1], caption=cap, box_threshold=opts["box_threshold"], text_threshold=opts["text_threshold"], device=self.device)
        out = []
        for b, s, p in zip(boxes.tolist(), logits.tolist(), phrases):
            cx, cy, bw, bh = b
            if max(abs(cx), abs(cy), bw, bh) <= 1.5:     # normalizadas (comportamento do repositório; confirmar na 1.ª execução)
                cx, cy, bw, bh = cx * w, cy * h, bw * w, bh * h
            out.append({"box": [cx - bw / 2, cy - bh / 2, cx + bw / 2, cy + bh / 2], "score": float(s), "phrase": p})
        return out

    def vram_mb(self):
        t = self.torch
        return round(t.cuda.memory_reserved() / 1048576) if t.cuda.is_available() else 0

    def free(self):
        self.model = None
        try:
            self.torch.cuda.empty_cache()
        except Exception:
            pass


def make_backend(cfg, model_dir, device):
    b = cfg.get("backend", "transformers")
    if b == "fake":
        return FakeBackend(cfg)
    if b == "official":
        return OfficialBackend(cfg, model_dir, device)
    if b == "transformers":
        return TransformersBackend(cfg, model_dir, device)
    raise GdError("backend desconhecido: %s" % b)


class Engine:
    def __init__(self, backend, cfg, version, ref=None):
        self.be, self.cfg, self.version, self.ref = backend, cfg, version, ref
        self.cancels, self.stats = Cancels(), Stats()
        self.lock = threading.Lock()

    def detect(self, path, key, prompts, opts, request_id=None, run_id=None):
        t0 = time.time()
        prompts, opts = norm_prompts(prompts), norm_opts(opts)
        if self.cancels.is_cancelled(request_id):
            raise Cancelled()
        with self.lock:
            if self.cancels.is_cancelled(request_id):
                raise Cancelled()
            im = self.be.open(path)
            h, w = self.be.size_of(im)
            raw = self.be.detect(im, caption(prompts), opts)
        dets, unmatched = [], 0
        for r in raw:
            p = match_prompt(r["phrase"], prompts)
            if p is None:
                unmatched += 1
                continue
            dets.append({"box": r["box"], "score": r["score"], "phrase": r["phrase"], "class_id": p["class_id"], "prompt": p})
        dets = nms(dets, opts["nms_iou"])[:opts["max_results"]]
        anns = [to_annotation(d, d["prompt"], opts, (h, w), self.version, self.ref, run_id, key, self.be.name) for d in dets
                if d["box"][2] - d["box"][0] >= 1 and d["box"][3] - d["box"][1] >= 1]
        kept = fit_result(anns)
        total = round((time.time() - t0) * 1000, 1)
        vram = self.be.vram_mb()
        self.stats.add(total_ms=total, vram_mb=vram)
        return {"annotations": kept, "dropped": len(anns) - len(kept), "unmatched": unmatched, "image": {"width": w, "height": h},
                "timing": {"total_ms": total}, "cancelled": False, "vram_mb": vram, "caption": caption(prompts)}
