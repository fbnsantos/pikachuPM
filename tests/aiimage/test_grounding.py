#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Pacote pkgrounding (Grounding DINO) com o backend de teste (sem torch): prompts, limiares, NMS, conversão para o formato de anotação
(validada por pk_annotation.py), cancelamento, adaptador do Model Runtime, lote com retoma e manifesto.
    python3 -I tests/aiimage/test_grounding.py"""
import json
import os
import shutil
import sys
import tempfile

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
A = os.path.join(ROOT, "assets", "aiimage")
os.environ.update(PK_GD_ALLOW_FAKE="1", PYTHONDONTWRITEBYTECODE="1")
sys.path.insert(0, A)
sys.path.insert(0, os.path.join(A, "packages", "pkgrounding"))
import pk_annotation as pa      # noqa: E402
import pkmodel                  # noqa: E402
import gd_core as core          # noqa: E402
import gd_batch                 # noqa: E402
import adapters                 # noqa: E402

FAILS = []
T = tempfile.mkdtemp(prefix="pk-gd-")


def ok(c, m):
    print(("OK   " if c else "FAIL ") + m, flush=True)
    if not c:
        FAILS.append(m)


def raises(f, exc, m):
    try:
        f()
        ok(False, m + " (não levantou)")
    except exc:
        ok(True, m)


def image(name, objs=None, w=40, h=30):
    p = os.path.join(T, name)
    json.dump({"w": w, "h": h, "objects": objs if objs is not None else [
        {"box": [2, 2, 12, 12], "score": .9, "text": "cacho de uvas"}, {"box": [3, 3, 12, 12], "score": .6, "text": "cacho de uvas"},
        {"box": [20, 5, 35, 25], "score": .8, "text": "folha"}, {"box": [1, 1, 4, 4], "score": .2, "text": "folha"}, {"box": [15, 15, 18, 18], "score": .9, "text": "carro"}]}, open(p, "w"))
    return p


# ── prompts ──
P = core.norm_prompts([{"text": " Cacho de Uvas. ", "class_id": "3"}, {"text": "folha", "class_id": 4}])
ok(P[0]["text"] == "cacho de uvas" and P[0]["class_id"] == 3 and core.caption(P) == "cacho de uvas. folha.", "prompts normalizados (minúsculas, sem pontos) e legenda")
for bad, why in [([], "vazia"), ([{"text": "", "class_id": 1}], "texto vazio"), ([{"text": "a. b", "class_id": 1}], "ponto no meio"), ([{"text": "a"}], "sem classe"),
                 ([{"text": "a", "class_id": 1}, {"text": "A", "class_id": 2}], "repetida"), ([{"text": "x" * 101, "class_id": 1}], "longa"), ("x", "não é lista"),
                 ([{"text": "palavra " * 12, "class_id": i} for i in range(1)] * 0 + [{"text": "w%d " % i * 10, "class_id": i} for i in range(30)], "legenda total longa")]:
    raises(lambda b=bad: core.norm_prompts(b), core.GdError, "prompts inválidos recusados: " + why)
raises(lambda: core.norm_opts({"box_threshold": 2}), core.GdError, "limiar fora de [0,1]")
raises(lambda: core.norm_opts({"text_threshold": float("nan")}), core.GdError, "limiar NaN")
ok(core.norm_opts({})["box_threshold"] == 0.35, "limiares por omissão")

# ── associação frase→classe e NMS ──
ok(core.match_prompt("cacho de uvas", P)["class_id"] == 3 and core.match_prompt("folha .", P)["class_id"] == 4, "frase igual associa a classe")
ok(core.match_prompt("uvas", P)["class_id"] == 3 and core.match_prompt("carro", P) is None and core.match_prompt("", P) is None, "frase parcial associa; desconhecida → sem classe")
ok(abs(core.iou([0, 0, 10, 10], [0, 0, 10, 10]) - 1) < 1e-9 and core.iou([0, 0, 1, 1], [5, 5, 6, 6]) == 0, "IoU")
k = core.nms([{"box": [0, 0, 10, 10], "score": .5, "class_id": 1}, {"box": [1, 1, 10, 10], "score": .9, "class_id": 1}, {"box": [1, 1, 10, 10], "score": .8, "class_id": 2}], .7)
ok(len(k) == 2 and k[0]["score"] == .9, "NMS por classe (classes diferentes não se suprimem)")

# ── motor ──
cfg = dict(core.DEFAULTS, backend="fake")
eng = core.Engine(core.make_backend(cfg, T, "cpu"), cfg, "1.0", "s3:ai-models/models/grounding-dino-tiny/1.0/")
img = image("a.json")
sha = "e" * 64
r = eng.detect(img, sha, P, {"box_threshold": 0.35, "text_threshold": 0.25}, "r1", "run9")
ok(len(r["annotations"]) == 2 and r["unmatched"] == 0 and r["caption"] == "cacho de uvas. folha.", "motor: carro fora dos prompts, folha de 0.2 abaixo do limiar, NMS junta os cachos")
a = r["annotations"][0]
ok(a["type"] == "bbox" and a["origin"] == "model" and a["status"] == "pending" and a["model"]["name"] == "grounding-dino" and a["model"]["version"] == "1.0", "proposta: origin model, pending, modelo+versão")
ok(a["attributes"]["gd_prompt"] == "cacho de uvas" and a["ext"]["grounding"]["box_threshold"] == 0.35 and a["confidence"] == 0.9 and a["image"] == sha and a["model"]["run_id"] == "run9", "regista prompt, parâmetros, confiança, imagem e execução")
doc = {"format": "pk-aiimage-annotation", "schema_version": "1.0", "image": {"sha256": sha, "width": 40, "height": 30}, "annotations": r["annotations"]}
v = pa.validate_doc(doc, classes={3: "cacho", 4: "folha"}, mode="input", require_meta=False)
errs = [] if v["ok"] else v.get("errors")
ok(not errs and all(pa.category(x) == "proposal" for x in v["doc"]["annotations"]), "propostas válidas e categoria = proposta automática %s" % (errs,))
eng.cancels.cancel("rc")
raises(lambda: eng.detect(img, sha, P, {}, "rc"), core.Cancelled, "pedido cancelado não corre")
e0 = eng.detect(image("b.json", [{"box": [1, 1, 100, 100], "score": .9, "text": "folha"}]), sha, P, {}, None)
b = e0["annotations"][0]["bbox"]
ok(b["x"] == 1 and b["x"] + b["w"] <= 40 and b["y"] + b["h"] <= 30, "caixa limitada à imagem")
ok(eng.stats.summary()["requests"] >= 2, "estatísticas")

# ── adaptador ──
class Ctx:
    model_id, version, model_dir, workdir, tasks, params = "grounding-dino-tiny", "1.0", T, T, ["detect", "detect_batch", "session"], {"backend": "fake"}
    device, gpu_ids, stopping = "cpu", [], False
man = json.load(open(os.path.join(A, "packages", "pkgrounding", "models", "grounding-dino-tiny.json")))
ios = {t: {"input": pkmodel.norm_schema(v["input"]), "output": pkmodel.norm_schema(v["output"])} for t, v in man["io"].items()}
ad = adapters.GroundingDino()
ad.load(Ctx())
inp, errs = pkmodel.validate(ios["detect"]["input"], {"image": {"path": img, "sha256": "d" * 64}, "prompts": [{"text": "folha", "class_id": 4}], "request_id": "r5", "box_threshold": 0.5})
ok(not errs, "manifesto: entrada de detect válida %s" % errs)
out = ad.predict("detect", inp, Ctx())
_, oe = pkmodel.validate(ios["detect"]["output"], out)
ok(not oe and len(out["annotations"]) == 1 and out["annotations"][0]["ext"]["grounding"]["box_threshold"] == 0.5, "adaptador detect: saída conforme, limiar do pedido")
bi, be_ = pkmodel.validate(ios["detect_batch"]["input"], {"items": [{"image": {"path": img}}, {"image": {"path": image("d.json")}}], "prompts": [{"text": "folha", "class_id": 4}]})
bo = ad.predict("detect_batch", bi, Ctx())
ok(not be_ and len(bo["results"]) == 2 and not bo["cancelled"], "detect_batch")
si = ad.predict("session", {"op": "info"}, Ctx())
ok(si["backend"] == "fake" and si["stats"]["requests"] >= 3, "session info")
ad.predict("session", {"op": "cancel", "request_id": "rX"}, Ctx())
cx = ad.predict("detect", dict(inp, request_id="rX"), Ctx())
ok(cx["cancelled"] is True and cx["annotations"] == [], "cancelar por request_id")
raises(lambda: ad.predict("detect", {"image": {"path": img}, "prompts": []}, Ctx()), ValueError, "prompts inválidos → erro de entrada")
raises(lambda: core.make_backend({"backend": "fake"}, T, "cpu") if os.environ.pop("PK_GD_ALLOW_FAKE") else None, core.GdError, "backend fake recusado sem PK_GD_ALLOW_FAKE")
os.environ["PK_GD_ALLOW_FAKE"] = "1"

# ── lote com retoma ──
man_dir = os.path.join(T, "man", "files")
os.makedirs(man_dir)
req = os.path.join(T, "req")
os.makedirs(req)
shas = ["%064x" % i for i in range(1, 7)]
for s in shas[:5]:
    shutil.copy(image("o-%s.json" % s[-2:]), os.path.join(man_dir, s))
json.dump({"format": "pkgrounding-batch/1", "run": "run1", "model": {"id": "grounding-dino-tiny", "version": "1.0"}, "config": {"backend": "fake"},
           "prompts": [{"text": "folha", "class_id": 4}, {"text": "cacho de uvas", "class_id": 3}], "options": {}}, open(os.path.join(req, "spec.json"), "w"))
with open(os.path.join(req, "items.jsonl"), "w") as f:
    for s in shas:
        f.write(json.dumps({"sha256": s}) + "\n")
outd = os.path.join(T, "out")


class BCtx:
    data_dir = T
    inputs = [{"path": os.path.join(T, "man")}, {"path": req}]
    outputs = [{"path": outd}]
    stopping = False
    def progress(self, p): pass
r = gd_batch.batch({"shard_rows": 2}, BCtx())
ok(r["complete"] and r["images"] == 5 and r["failed"] == 1 and r["proposals"] == 10 and r["shards"] == [0, 1, 2], "lote: 5 imagens, 1 falha (original em falta), 3 fragmentos")
lines = [json.loads(l) for l in open(os.path.join(outd, "proposals-00000.jsonl"))]
ok(len(lines) == 2 and lines[0]["annotations"][0]["status"] == "pending", "fragmento com propostas pending")
os.unlink(os.path.join(outd, "proposals-00001.jsonl"))
prog = json.load(open(os.path.join(outd, "progress.json")))
prog["done"] = [0, 2]
prog["images"], prog["proposals"] = 3, 6
json.dump(prog, open(os.path.join(outd, "progress.json"), "w"))
r = gd_batch.batch({"shard_rows": 2}, BCtx())
ok(r["complete"] and os.path.isfile(os.path.join(outd, "proposals-00001.jsonl")) and r["images"] == 5, "retoma: só refaz o fragmento em falta")

# ── manifesto / pacote ──
ok(man["license"]["commercial"] is None and man["entry"]["package"] == "pkgrounding" and man["policy"]["max_concurrency"] >= 2, "manifesto: commercial null, max_concurrency ≥ 2")
pj = json.load(open(os.path.join(A, "packages", "pkgrounding", "package.json")))
ok("batch" in pj["plugins"] and pj["models"]["GroundingDino"]["tasks"] == man["tasks"], "package.json coerente com o manifesto")
ok(json.load(open(os.path.join(A, "recipes", "groundingdino.json")))["id"] == "groundingdino", "receita groundingdino")
shutil.rmtree(T, ignore_errors=True)
print("\n" + ("Tudo ok" if not FAILS else "FALHAS: %d" % len(FAILS)))
sys.exit(1 if FAILS else 0)
