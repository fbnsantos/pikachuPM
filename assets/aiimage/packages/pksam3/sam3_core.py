# -*- coding: utf-8 -*-
"""Núcleo do pacote pksam3 (SAM 3, Meta) — lógica independente do modelo, só biblioteca padrão:
prompts, sessões, cache de embeddings, cancelamento, estatísticas de latência, conversão para o formato interno de anotação
(pk-aiimage-annotation 1.x) e os backends (oficial `sam3`, `transformers`, e `fake` só para testes).

Regras (ver CLAUDE.md, "SAM 3"):
  • todo o resultado do modelo é uma PROPOSTA: origin "model", status "pending", model{name,version}, confidence; nunca "validated";
  • coordenadas sempre em píxeis da imagem original; máscaras em RLE linha a linha (começa por fundo), como no formato de anotação;
  • o PK nunca corre o modelo; aqui não se importa torch/numpy no topo (só dentro dos backends reais).
"""
import json
import os
import re
import threading
import time
import uuid
from collections import OrderedDict

MODEL_NAME = "sam3"
KINDS = ("text", "points", "box", "exemplar")
MAX_PROMPTS = 16
MAX_POINTS = 64
MAX_TEXT = 200
SHA_RE = re.compile(r"^[0-9a-f]{64}$")
SESSION_RE = re.compile(r"^[A-Za-z0-9_.:-]{1,64}$")
RESULT_BYTES = 150000        # o resultado de um pedido do Model Runtime tem de caber nos 200 kB do PK (AI_MR_RESULT_MAX)


class Sam3Error(ValueError):
    pass


class Cancelled(Exception):
    pass


# ── prompts ─────────────────────────────────────────────────────────────────────────────────────────────────────
def _num(v, name):
    if isinstance(v, bool) or not isinstance(v, (int, float)) or v != v or v in (float("inf"), float("-inf")):
        raise Sam3Error("%s: tem de ser um número finito" % name)
    return float(v)


def norm_prompt(p, i=0):
    """Valida um prompt e devolve a forma normalizada. kind:
         text      {"text"}                       conceito em texto («cacho de uvas») → todas as instâncias (PCS)
         exemplar  {"boxes":[{"box","label"}]}    caixas de exemplo (+ / −) → todas as instâncias parecidas (+ "text" opcional)
         points    {"points":[{"x","y","label"}]} cliques (1 = objecto, 0 = fundo) → UM objecto (estilo SAM 2, «tracker»)
         box       {"box":[x1,y1,x2,y2]}          caixa à volta de UM objecto (+ pontos opcionais para refinar)"""
    if not isinstance(p, dict):
        raise Sam3Error("prompts[%d]: tem de ser um objecto" % i)
    k = p.get("kind")
    if k not in KINDS:
        raise Sam3Error("prompts[%d].kind: um de %s" % (i, ", ".join(KINDS)))
    o = {"kind": k}
    try:
        o["class_id"] = int(p.get("class_id"))
    except (TypeError, ValueError):
        raise Sam3Error("prompts[%d].class_id: classe da ontologia em falta" % i)
    if p.get("text") is not None:
        t = str(p["text"]).strip()
        if not t or len(t) > MAX_TEXT:
            raise Sam3Error("prompts[%d].text: 1–%d caracteres" % (i, MAX_TEXT))
        o["text"] = t
    if k == "text" and "text" not in o:
        raise Sam3Error("prompts[%d]: o prompt de texto precisa de text" % i)
    if k in ("points", "box") and "text" in o:
        raise Sam3Error("prompts[%d]: text só em prompts text/exemplar" % i)
    pts = p.get("points") or []
    if len(pts) > MAX_POINTS:
        raise Sam3Error("prompts[%d].points: máx. %d" % (i, MAX_POINTS))
    o["points"] = [{"x": _num(q.get("x"), "points.x"), "y": _num(q.get("y"), "points.y"), "label": 1 if int(q.get("label", 1)) else 0} for q in pts]
    if k == "points" and not any(q["label"] for q in o["points"]):
        raise Sam3Error("prompts[%d]: precisa de pelo menos um ponto positivo (label 1)" % i)
    if k != "points" and o["points"] and k != "box":
        raise Sam3Error("prompts[%d]: points só em prompts points/box" % i)
    bx = p.get("boxes") or []
    if k == "box" and p.get("box"):
        bx = [{"box": p["box"], "label": 1}]
    if len(bx) > MAX_POINTS:
        raise Sam3Error("prompts[%d].boxes: máx. %d" % (i, MAX_POINTS))
    o["boxes"] = []
    for b in bx:
        v = b.get("box")
        if not (isinstance(v, list) and len(v) == 4):
            raise Sam3Error("prompts[%d].boxes: box = [x1,y1,x2,y2]" % i)
        v = [_num(x, "box") for x in v]
        if v[2] <= v[0] or v[3] <= v[1]:
            raise Sam3Error("prompts[%d].boxes: caixa sem área" % i)
        o["boxes"].append({"box": v, "label": 1 if int(b.get("label", 1)) else 0})
    if k == "box" and len(o["boxes"]) != 1:
        raise Sam3Error("prompts[%d]: o prompt box leva exactamente uma caixa" % i)
    if k == "exemplar" and not any(b["label"] for b in o["boxes"]) and "text" not in o:
        raise Sam3Error("prompts[%d]: o exemplo precisa de uma caixa positiva ou de texto" % i)
    return o


def norm_prompts(ps):
    if not isinstance(ps, list) or not ps or len(ps) > MAX_PROMPTS:
        raise Sam3Error("prompts: 1–%d prompts" % MAX_PROMPTS)
    return [norm_prompt(p, i) for i, p in enumerate(ps)]


# ── máscaras → RLE / caixa ──────────────────────────────────────────────────────────────────────────────────────
def rle_from_rows(rows, w):
    """rows: iterável de linhas (listas/bytes/arrays 0/1) → (counts, area, bbox|None). RLE linha a linha, começa por fundo."""
    counts, cur, run, area = [], 0, 0, 0
    x0 = y0 = x1 = y1 = None
    for y, row in enumerate(rows):
        for x in range(w):
            v = 1 if row[x] else 0
            if v != cur:
                counts.append(run)
                cur, run = v, 0
            run += 1
            if v:
                area += 1
                x0 = x if x0 is None or x < x0 else x0
                x1 = x if x1 is None or x > x1 else x1
                y0 = y if y0 is None else y0
                y1 = y
    counts.append(run)
    return counts, area, ([x0, y0, x1 + 1, y1 + 1] if area else None)


def rle_numpy(mask):
    """Versão rápida para numpy (2D bool/0-1): mesmas regras que rle_from_rows."""
    import numpy as np
    m = np.asarray(mask).astype(np.uint8).ravel()
    n = m.size
    if n == 0:
        raise Sam3Error("máscara vazia")
    d = np.flatnonzero(np.diff(m)) + 1
    bounds = np.concatenate(([0], d, [n]))
    counts = np.diff(bounds).tolist()
    if m[0] == 1:
        counts.insert(0, 0)
    h, w = np.asarray(mask).shape
    area = int(m.sum())
    if not area:
        return counts, 0, None
    ys, xs = np.nonzero(np.asarray(mask))
    return counts, area, [int(xs.min()), int(ys.min()), int(xs.max()) + 1, int(ys.max()) + 1]


def rle_decode_rows(counts, h, w):
    flat, v = [], 0
    for c in counts:
        flat.extend([v] * c)
        v ^= 1
    if len(flat) != h * w:
        raise Sam3Error("RLE não soma %dx%d" % (h, w))
    return [flat[y * w:(y + 1) * w] for y in range(h)]


def iou_boxes(a, b):
    ix = max(0.0, min(a[2], b[2]) - max(a[0], b[0]))
    iy = max(0.0, min(a[3], b[3]) - max(a[1], b[1]))
    inter = ix * iy
    u = (a[2] - a[0]) * (a[3] - a[1]) + (b[2] - b[0]) * (b[3] - b[1]) - inter
    return inter / u if u > 0 else 0.0


# ── conversão para o formato interno de anotação ────────────────────────────────────────────────────────────────
def to_annotation(inst, prompt, size, model_version, ref=None, run_id=None, idx=0, sha=None):
    """inst: {"counts", "bbox": [x1,y1,x2,y2], "score", "area"} → anotação «mask» do formato pk-aiimage-annotation 1.x
    (instância, proposta automática: origin model, status pending; o PK acrescenta created_at e decide autor/revisão)."""
    h, w = size
    x1, y1, x2, y2 = inst["bbox"]
    a = {"id": "sam3-" + uuid.uuid4().hex[:12], "type": "mask", "class": {"id": prompt["class_id"]},
         "mask": {"encoding": "rle", "size": [h, w], "counts": inst["counts"]},
         "bbox": {"x": round(x1, 2), "y": round(y1, 2), "w": round(x2 - x1, 2), "h": round(y2 - y1, 2)},
         "origin": "model", "status": "pending",
         "model": {"name": MODEL_NAME, "version": str(model_version)},
         "attributes": {"sam3_prompt": prompt["kind"] + (": " + prompt["text"] if prompt.get("text") else "")[:200]}}
    if sha and SHA_RE.match(sha):
        a["image"] = sha
    if ref:
        a["model"]["ref"] = ref
    if run_id:
        a["model"]["run_id"] = str(run_id)[:64]
    sc = inst.get("score")
    if isinstance(sc, (int, float)) and sc == sc:
        a["confidence"] = round(max(0.0, min(1.0, float(sc))), 4)
    return a


def fit_result(anns, limit=RESULT_BYTES):
    """Limita o resultado ao que cabe no pedido do Model Runtime: tira as de menor confiança. → (anns, dropped)"""
    anns = sorted(anns, key=lambda a: -(a.get("confidence") or 0))
    while anns and len(json.dumps(anns, separators=(",", ":"))) > limit:
        anns = anns[:-max(1, len(anns) // 10)]
    return anns


# ── cache de embeddings e sessões ───────────────────────────────────────────────────────────────────────────────
class EmbeddingCache:
    """LRU de «estados de imagem» (embeddings já calculados). `budget_mb` limita a memória estimada (VRAM); entradas em uso por uma
    sessão aberta só se despejam quando não há alternativa (mais antigas primeiro)."""

    def __init__(self, max_entries=8, budget_mb=2048):
        self.max_entries = max(0, int(max_entries))
        self.budget = int(budget_mb) * 1048576
        self.d = OrderedDict()
        self.hits = self.misses = self.evictions = 0
        self.lock = threading.RLock()

    def get(self, key):
        with self.lock:
            e = self.d.get(key)
            if e is None:
                self.misses += 1
                return None
            self.d.move_to_end(key)
            self.hits += 1
            return e["state"]

    def put(self, key, state, nbytes=0):
        if not self.max_entries:
            return
        with self.lock:
            self.d[key] = {"state": state, "bytes": int(nbytes), "t": time.time()}
            self.d.move_to_end(key)
            self._shrink()

    def _shrink(self):
        while len(self.d) > self.max_entries or (self.budget and len(self.d) > 1 and self.bytes() > self.budget):
            self.d.popitem(last=False)
            self.evictions += 1

    def bytes(self):
        return sum(e["bytes"] for e in self.d.values())

    def trim(self, keep=0):
        """Despeja tudo menos as `keep` entradas mais recentes (pressão de VRAM)."""
        with self.lock:
            while len(self.d) > keep:
                self.d.popitem(last=False)
                self.evictions += 1

    def drop(self, key):
        with self.lock:
            self.d.pop(key, None)

    def info(self):
        with self.lock:
            return {"entries": len(self.d), "bytes": self.bytes(), "hits": self.hits, "misses": self.misses, "evictions": self.evictions,
                    "max_entries": self.max_entries, "budget_mb": self.budget // 1048576}


class Sessions:
    """Sessões de inferência: guardam a imagem activa (para reutilizar o embedding) e o histórico curto de prompts; expiram por inactividade.
    O cancelamento é cooperativo: `cancel(request_id)` marca o pedido; quem executa verifica entre prompts/itens."""

    def __init__(self, ttl_s=900, max_sessions=16):
        self.ttl, self.max = int(ttl_s), int(max_sessions)
        self.s = OrderedDict()
        self.cancelled = OrderedDict()
        self.lock = threading.RLock()

    def touch(self, sid, image_key=None):
        now = time.time()
        with self.lock:
            self.expire(now)
            if sid not in self.s:
                if len(self.s) >= self.max:
                    self.s.popitem(last=False)
                self.s[sid] = {"created": now, "requests": 0, "image": None, "prompts": 0}
            e = self.s[sid]
            e["last"] = now
            e["requests"] += 1
            if image_key:
                e["image"] = image_key
            self.s.move_to_end(sid)
            return e

    def expire(self, now=None):
        now = now or time.time()
        with self.lock:
            for sid in [k for k, v in self.s.items() if now - v.get("last", v["created"]) > self.ttl]:
                del self.s[sid]

    def close(self, sid):
        with self.lock:
            return self.s.pop(sid, None) is not None

    def images_in_use(self):
        with self.lock:
            return {v["image"] for v in self.s.values() if v.get("image")}

    def cancel(self, request_id):
        with self.lock:
            self.cancelled[request_id] = time.time()
            while len(self.cancelled) > 512:
                self.cancelled.popitem(last=False)

    def is_cancelled(self, request_id):
        return bool(request_id) and request_id in self.cancelled

    def info(self):
        with self.lock:
            return {"open": len(self.s), "sessions": [{"id": k, "requests": v["requests"], "age_s": int(time.time() - v["created"])} for k, v in list(self.s.items())[-8:]]}


class Stats:
    """Latências e recursos observados (janela deslizante): o PK mostra-os por servidor/GPU e compara servidores."""

    def __init__(self, n=200):
        self.n = n
        self.rows = []
        self.lock = threading.Lock()
        self.total = 0

    def add(self, **kv):
        with self.lock:
            self.rows.append(kv)
            self.total += 1
            if len(self.rows) > self.n:
                self.rows.pop(0)

    @staticmethod
    def pct(vals, q):
        v = sorted(vals)
        if not v:
            return None
        return round(v[min(len(v) - 1, int(round(q * (len(v) - 1))))], 1)

    def summary(self):
        with self.lock:
            rows = list(self.rows)
        out = {"requests": self.total, "window": len(rows)}
        for k in ("total_ms", "embed_ms", "prompt_ms"):
            vals = [r[k] for r in rows if isinstance(r.get(k), (int, float))]
            out[k] = {"p50": self.pct(vals, .5), "p95": self.pct(vals, .95), "max": round(max(vals), 1) if vals else None}
        out["cold_ms"] = [r["total_ms"] for r in rows if r.get("cold")][-5:]
        out["peak_vram_mb"] = max([r["vram_mb"] for r in rows if isinstance(r.get("vram_mb"), (int, float))] or [None]) if rows else None
        return out


# ── backends ────────────────────────────────────────────────────────────────────────────────────────────────────
class Backend:
    """Contrato: open(path) → imagem; size_of(im) → (h, w); embed(im) → (estado, nbytes) [o que se guarda na cache];
    run(state, im, prompt, opts) → lista de {"counts", "bbox", "score"}; vram_mb(); free(); supports(kind) → bool."""
    name = "?"
    kinds = KINDS

    def supports(self, kind):
        return kind in self.kinds


class FakeBackend(Backend):
    """Só para testes (PK_SAM3_ALLOW_FAKE=1): «imagens» são ficheiros JSON {"w","h","objects":[{"box","score","text"?}]}; a máscara de cada
    objecto é o seu rectângulo. Não importa bibliotecas de IA."""
    name = "fake"

    def __init__(self, cfg=None):
        if os.environ.get("PK_SAM3_ALLOW_FAKE") != "1":
            raise Sam3Error("o backend fake só existe com PK_SAM3_ALLOW_FAKE=1 (testes)")
        self.embeds = 0
        self.delay = float((cfg or {}).get("fake_delay_s") or 0)

    def open(self, path):
        with open(path, encoding="utf-8") as f:
            return json.load(f)

    def size_of(self, im):
        return im["h"], im["w"]

    def embed(self, im):
        self.embeds += 1
        time.sleep(self.delay)
        return {"objects": im["objects"], "h": im["h"], "w": im["w"]}, 4 * 1048576

    def _inst(self, st, box, score):
        x1, y1, x2, y2 = [int(round(v)) for v in box]
        rows = [[1 if x1 <= x < x2 and y1 <= y < y2 else 0 for x in range(st["w"])] for y in range(st["h"])]
        counts, area, bb = rle_from_rows(rows, st["w"])
        return {"counts": counts, "bbox": bb, "score": score}

    def run(self, st, im, p, opts):
        time.sleep(self.delay / 4)
        k, out = p["kind"], []
        if k in ("text", "exemplar"):
            for o in st["objects"]:
                if p.get("text") is None or p["text"] in (o.get("text") or ""):
                    out.append(self._inst(st, o["box"], o.get("score", .9)))
        elif k == "box":
            out.append(self._inst(st, p["boxes"][0]["box"], .95))
        else:
            pos = [q for q in p["points"] if q["label"]]
            xs, ys = [q["x"] for q in pos], [q["y"] for q in pos]
            out.append(self._inst(st, [min(xs) - 2, min(ys) - 2, max(xs) + 3, max(ys) + 3], .9))
        return [i for i in out if i["bbox"]]

    def vram_mb(self):
        return 0

    def free(self):
        pass


class TransformersBackend(Backend):
    """Integração oficial da Hugging Face (transformers): Sam3Model (texto/exemplos, todas as instâncias) e Sam3TrackerModel (pontos/caixa,
    um objecto, estilo SAM 2). Os pesos vêm da pasta local do modelo (MinIO → agente), nunca do hub."""
    name = "transformers"

    def __init__(self, cfg, model_dir, device):
        import torch
        from transformers import Sam3Model, Sam3Processor
        self.torch, self.device = torch, device
        dt = {"bf16": torch.bfloat16, "fp16": torch.float16, "fp32": torch.float32}[cfg.get("dtype", "bf16")]
        self.dtype = dt if device != "cpu" else torch.float32
        self.proc = Sam3Processor.from_pretrained(model_dir)
        self.model = Sam3Model.from_pretrained(model_dir, torch_dtype=self.dtype).to(device).eval()
        self.tracker = None
        self.cfg, self.model_dir = cfg, model_dir
        if cfg.get("tracker", True):
            try:
                from transformers import Sam3TrackerModel, Sam3TrackerProcessor
                self.tproc = Sam3TrackerProcessor.from_pretrained(model_dir)
                self.tracker = Sam3TrackerModel.from_pretrained(model_dir, torch_dtype=self.dtype).to(device).eval()
            except Exception as e:    # pesos sem módulo de tracker: só texto/exemplos
                self.tracker_error = "%s: %s" % (type(e).__name__, e)
        self.kinds = ("text", "exemplar") + (("points", "box") if self.tracker is not None else ())

    def open(self, path):
        from PIL import Image
        return Image.open(path).convert("RGB")

    def size_of(self, im):
        return im.height, im.width

    def embed(self, im):
        t = self.torch
        with t.inference_mode():
            inp = self.proc(images=im, return_tensors="pt").to(self.device)
            pv = inp["pixel_values"].to(self.dtype)
            vis = self.model.get_vision_features(pixel_values=pv)
            nb = sum(x.numel() * x.element_size() for x in (vis if isinstance(vis, (tuple, list)) else [getattr(vis, "last_hidden_state", vis)]) if hasattr(x, "numel"))
        return {"vision": vis, "sizes": inp.get("original_sizes"), "tracker": None}, nb

    def _decode(self, res, h, w):
        out = []
        masks, boxes, scores = res["masks"], res["boxes"], res["scores"]
        for m, b, s in zip(masks, boxes, scores):
            counts, area, bb = rle_numpy(m.cpu().numpy() if hasattr(m, "cpu") else m)
            if area:
                out.append({"counts": counts, "bbox": bb, "score": float(s)})
        return out

    def run(self, st, im, p, opts):
        t = self.torch
        h, w = self.size_of(im)
        th, mth = opts.get("threshold", 0.5), opts.get("mask_threshold", 0.5)
        with t.inference_mode():
            if p["kind"] in ("text", "exemplar"):
                kw = {"images": im, "return_tensors": "pt"}
                if p.get("text"):
                    kw["text"] = p["text"]
                if p["boxes"]:
                    kw["input_boxes"] = [[b["box"] for b in p["boxes"]]]
                    kw["input_boxes_labels"] = [[b["label"] for b in p["boxes"]]]
                inp = self.proc(**kw).to(self.device)
                inp.pop("pixel_values", None)
                outs = self.model(vision_embeds=st["vision"], **{k: v for k, v in inp.items() if k != "pixel_values"})
                res = self.proc.post_process_instance_segmentation(outs, threshold=th, mask_threshold=mth, target_sizes=[[h, w]])[0]
                return self._decode(res, h, w)
            if self.tracker is None:
                raise Sam3Error("este modelo não tem o módulo de pontos/caixas (Sam3Tracker)")
            kw = {"images": im, "return_tensors": "pt"}
            if p["points"]:
                kw["input_points"] = [[[[q["x"], q["y"]] for q in p["points"]]]]
                kw["input_labels"] = [[[q["label"] for q in p["points"]]]]
            if p["boxes"]:
                kw["input_boxes"] = [[p["boxes"][0]["box"]]]
            inp = self.tproc(**kw).to(self.device)
            outs = self.tracker(**inp, multimask_output=bool(opts.get("multimask")))
            masks = self.tproc.post_process_masks(outs.pred_masks.cpu(), inp["original_sizes"].cpu(), binarize=True)[0]
            scores = outs.iou_scores.cpu().flatten().tolist()
            masks = masks.reshape(-1, h, w)
            best = max(range(len(scores)), key=lambda i: scores[i]) if not opts.get("multimask") else None
            ids = [best] if best is not None else range(len(scores))
            out = []
            for i in ids:
                counts, area, bb = rle_numpy(masks[i].numpy())
                if area:
                    out.append({"counts": counts, "bbox": bb, "score": float(scores[i])})
            return out

    def vram_mb(self):
        t = self.torch
        return round(t.cuda.memory_reserved() / 1048576) if t.cuda.is_available() and str(self.device).startswith("cuda") else 0

    def free(self):
        self.model = self.tracker = None
        try:
            self.torch.cuda.empty_cache()
        except Exception:
            pass


class OfficialBackend(Backend):
    """Implementação oficial (repositório facebookresearch/sam3): build_sam3_image_model + Sam3Processor. O README documenta set_image e
    set_text_prompt (texto → todas as instâncias); o estado devolvido por set_image é reutilizado entre prompts (cache de embeddings).
    Pontos/caixas isolados só existem aqui se a versão instalada expuser add_geometric_prompt; senão recusa-se (usa o backend transformers)."""
    name = "official"

    def __init__(self, cfg, model_dir, device):
        import torch
        from sam3.model_builder import build_sam3_image_model
        from sam3.model.sam3_image_processor import Sam3Processor
        self.torch, self.device = torch, device
        ck = cfg.get("checkpoint")
        kw = {}
        if ck:
            kw["checkpoint_path"] = os.path.join(model_dir, ck)
            kw["load_from_HF"] = False
        self.model = build_sam3_image_model(**kw)
        self.proc = Sam3Processor(self.model, confidence_threshold=float(cfg.get("threshold", 0.5)))
        self.kinds = ("text",) + (("exemplar",) if hasattr(self.proc, "add_geometric_prompt") else ())

    def open(self, path):
        from PIL import Image
        return Image.open(path).convert("RGB")

    def size_of(self, im):
        return im.height, im.width

    def embed(self, im):
        with self.torch.inference_mode():
            state = self.proc.set_image(im)
        nb = 0
        try:
            nb = int(self.torch.cuda.memory_allocated()) if self.torch.cuda.is_available() else 0
        except Exception:
            pass
        return state, 0 if not nb else min(nb, 1 << 30)

    def run(self, st, im, p, opts):
        with self.torch.inference_mode():
            if hasattr(self.proc, "reset_all_prompts"):
                self.proc.reset_all_prompts(st)
            if p.get("text"):
                out = self.proc.set_text_prompt(state=st, prompt=p["text"])
            else:
                out = st
            if p["kind"] == "exemplar":
                if not hasattr(self.proc, "add_geometric_prompt"):
                    raise Sam3Error("esta versão do sam3 não expõe prompts por caixa: usa o backend transformers")
                h, w = self.size_of(im)
                for b in p["boxes"]:
                    x1, y1, x2, y2 = b["box"]
                    out = self.proc.add_geometric_prompt(box=[(x1 + x2) / 2 / w, (y1 + y2) / 2 / h, (x2 - x1) / w, (y2 - y1) / h], label=bool(b["label"]), state=st)
        res = []
        for m, s in zip(out["masks"], out["scores"]):
            arr = m.squeeze().cpu().numpy() if hasattr(m, "cpu") else m
            counts, area, bb = rle_numpy(arr > 0 if arr.dtype != bool else arr)
            if area:
                res.append({"counts": counts, "bbox": bb, "score": float(s)})
        return res

    def vram_mb(self):
        t = self.torch
        return round(t.cuda.memory_reserved() / 1048576) if t.cuda.is_available() else 0

    def free(self):
        self.model = self.proc = None
        try:
            self.torch.cuda.empty_cache()
        except Exception:
            pass


LOAD_SCHEMA_DEFAULTS = {"backend": "transformers", "dtype": "bf16", "tracker": True, "cache_entries": 8, "cache_mb": 2048, "session_ttl_s": 900,
                        "threshold": 0.5, "mask_threshold": 0.5, "checkpoint": None}


def make_backend(cfg, model_dir, device):
    b = cfg.get("backend", "transformers")
    if b == "fake":
        return FakeBackend(cfg)
    if b == "official":
        return OfficialBackend(cfg, model_dir, device)
    if b == "transformers":
        return TransformersBackend(cfg, model_dir, device)
    raise Sam3Error("backend desconhecido: %s" % b)


# ── motor: sessões + cache + backend ────────────────────────────────────────────────────────────────────────────
class Engine:
    def __init__(self, backend, cfg, version, ref=None):
        self.be, self.cfg, self.version, self.ref = backend, cfg, version, ref
        self.cache = EmbeddingCache(cfg.get("cache_entries", 8), cfg.get("cache_mb", 2048))
        self.sessions = Sessions(cfg.get("session_ttl_s", 900))
        self.stats = Stats()
        self.imglock = threading.Lock()      # a GPU serve um cálculo de cada vez; os pedidos de cancelar/ver estado não esperam por ela
        self.last = {}

    def _state(self, key, path, im_cache):
        st = self.cache.get(key)
        if st is not None:
            return st, True, 0.0
        t = time.time()
        im = im_cache["im"] = im_cache.get("im") or self.be.open(path)
        st, nb = self.be.embed(im)
        self.cache.put(key, st, nb)
        return st, False, (time.time() - t) * 1000

    def segment(self, path, key, prompts, opts, session=None, request_id=None, run_id=None, size_hint=None):
        """→ {"annotations", "image": {"width","height"}, "timing", "cache", "cancelled", "dropped"}"""
        t0 = time.time()
        prompts = norm_prompts(prompts)
        for p in prompts:
            if not self.be.supports(p["kind"]):
                raise Sam3Error("o backend %s não suporta prompts %r (suporta: %s)" % (self.be.name, p["kind"], ", ".join(self.be.kinds)))
        if session:
            if not SESSION_RE.match(session):
                raise Sam3Error("session inválida")
            self.sessions.touch(session, key)
        cancelled = False
        anns = []
        timing = {}
        im_cache = {}
        with self.imglock:
            if self.sessions.is_cancelled(request_id):
                raise Cancelled()
            st, hit, emb_ms = self._state(key, path, im_cache)
            im = im_cache.get("im") or self.be.open(path)
            h, w = self.be.size_of(im)
            tp = time.time()
            for i, p in enumerate(prompts):
                if self.sessions.is_cancelled(request_id):
                    cancelled = True
                    break
                for inst in self.be.run(st, im, p, opts)[:int(opts.get("max_results", 100))]:
                    anns.append(to_annotation(inst, p, (h, w), self.version, self.ref, run_id, i, key))
            timing["prompt_ms"] = round((time.time() - tp) * 1000, 1)
        timing["embed_ms"] = round(emb_ms, 1)
        timing["total_ms"] = round((time.time() - t0) * 1000, 1)
        timing["cache_hit"] = hit
        kept = fit_result(anns)
        vram = self.be.vram_mb()
        self.stats.add(total_ms=timing["total_ms"], embed_ms=timing["embed_ms"], prompt_ms=timing["prompt_ms"], cold=not hit, vram_mb=vram)
        return {"annotations": kept, "dropped": len(anns) - len(kept), "image": {"width": w, "height": h}, "timing": timing, "cancelled": cancelled,
                "cache": self.cache.info(), "vram_mb": vram}

    def relieve(self):
        """Pressão de VRAM: despeja o que nenhuma sessão aberta usa (menos a entrada mais recente)."""
        use = self.sessions.images_in_use()
        with self.cache.lock:
            newest = next(reversed(self.cache.d), None)
            for k in [k for k in self.cache.d if k not in use and k != newest]:
                self.cache.drop(k)
                self.cache.evictions += 1
