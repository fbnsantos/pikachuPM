#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Pacote pksam3 (SAM 3) com o backend de teste (sem torch): prompts, RLE, conversão para o formato de anotação (validada por
pk_annotation.py), cache de embeddings, sessões, cancelamento, estatísticas, adaptador do Model Runtime, lote com retoma e manifesto.
    python3 -I tests/aiimage/test_sam3.py"""
import json
import os
import shutil
import sys
import tempfile
import threading
import time

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
A = os.path.join(ROOT, "assets", "aiimage")
os.environ.update(PK_SAM3_ALLOW_FAKE="1", PYTHONDONTWRITEBYTECODE="1")
sys.path.insert(0, A)
sys.path.insert(0, os.path.join(A, "packages", "pksam3"))
import pk_annotation as pa      # noqa: E402
import pkmodel                  # noqa: E402
import sam3_core as core        # noqa: E402
import sam3_batch               # noqa: E402
import adapters                 # noqa: E402

FAILS = []
T = tempfile.mkdtemp(prefix="pk-sam3-")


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


def image(name, w=24, h=16, objs=None):
    p = os.path.join(T, name)
    with open(p, "w") as f:
        json.dump({"w": w, "h": h, "objects": objs if objs is not None else [{"box": [2, 2, 8, 8], "score": .9, "text": "uva"}, {"box": [10, 4, 20, 12], "score": .6, "text": "uva"}]}, f)
    return p


# ── prompts ──
P = core.norm_prompt({"kind": "text", "text": " uva ", "class_id": "3"})
ok(P["text"] == "uva" and P["class_id"] == 3, "prompt de texto normalizado")
for bad, why in [({"kind": "x", "class_id": 1}, "kind"), ({"kind": "text", "class_id": 1}, "texto em falta"), ({"kind": "points", "class_id": 1, "points": [{"x": 1, "y": 1, "label": 0}]}, "sem ponto positivo"),
                 ({"kind": "box", "class_id": 1, "boxes": [{"box": [5, 5, 5, 9]}]}, "caixa sem área"), ({"kind": "box", "class_id": 1}, "box sem caixa"),
                 ({"kind": "text", "class_id": 1, "text": "a" * 201}, "texto longo"), ({"kind": "points", "class_id": 1, "text": "a", "points": [{"x": 1, "y": 1}]}, "texto em pontos"),
                 ({"kind": "text", "text": "a"}, "sem classe"), ({"kind": "points", "class_id": 1, "points": [{"x": float("nan"), "y": 1}]}, "NaN")]:
    raises(lambda b=bad: core.norm_prompt(b), core.Sam3Error, "prompt inválido recusado: " + why)
raises(lambda: core.norm_prompts([]), core.Sam3Error, "lista de prompts vazia")
raises(lambda: core.norm_prompts([{"kind": "text", "text": "a", "class_id": 1}] * 17), core.Sam3Error, "demasiados prompts")

# ── RLE ──
rows = [[0, 1, 1, 0], [0, 0, 0, 0], [1, 1, 1, 1]]
counts, area, bb = core.rle_from_rows(rows, 4)
ok(sum(counts) == 12 and area == 6 and bb == [0, 0, 4, 3] and counts[0] == 1, "RLE linha a linha, começa por fundo: %s %s" % (counts, bb))
ok(core.rle_decode_rows(counts, 3, 4) == rows, "RLE decodifica igual")
ok(core.rle_from_rows([[1, 1], [1, 1]], 2)[0] == [0, 4], "máscara a cheio começa com 0")
ok(core.iou_boxes([0, 0, 10, 10], [5, 5, 15, 15]) == 25 / 175, "IoU de caixas")

# ── motor ──
SHA_A, SHA_B, SHA_C = "a" * 64, "b" * 64, "c" * 64
img = image("a.json")
be = core.FakeBackend({})
eng = core.Engine(be, dict(core.LOAD_SCHEMA_DEFAULTS, cache_entries=2), "1.0", "s3:ai-models/models/sam3/1.0/")
pr = [{"kind": "text", "text": "uva", "class_id": 5}]
r1 = eng.segment(img, SHA_A, pr, {}, session="s1")
ok(len(r1["annotations"]) == 2 and r1["image"] == {"width": 24, "height": 16} and not r1["timing"]["cache_hit"] and be.embeds == 1, "1.º prompt: embedding calculado, 2 instâncias")
r2 = eng.segment(img, SHA_A, [{"kind": "box", "class_id": 5, "boxes": [{"box": [1, 1, 6, 6]}]}], {}, session="s1")
ok(r2["timing"]["cache_hit"] and be.embeds == 1, "2.º prompt na mesma imagem reutiliza o embedding (sem novo cálculo)")
ok(eng.cache.info()["hits"] == 1 and eng.cache.info()["misses"] == 1, "contadores da cache")
SHA_A, SHA_B, SHA_C = "a" * 64, "b" * 64, "c" * 64
eng.segment(image("b.json"), SHA_B, pr, {})
eng.segment(image("c.json"), SHA_C, pr, {})
ok(eng.cache.info()["entries"] == 2 and eng.cache.info()["evictions"] == 1 and eng.cache.get(SHA_A) is None, "LRU: a mais antiga é despejada (máx. 2)")
use = eng.sessions.images_in_use()
ok(SHA_A in use, "a sessão s1 regista a imagem em uso")
eng.relieve()
ok(eng.cache.info()["entries"] == 1 and eng.cache.get(SHA_C) is not None, "alívio de VRAM: despeja o que nenhuma sessão usa, mantém a mais recente")
ok(eng.sessions.close("s1") and not eng.sessions.close("s1"), "fechar sessão")
raises(lambda: eng.segment(img, "k", pr, {}, session="mau id!"), core.Sam3Error, "id de sessão inválido")

# ── conversão para o formato de anotação ──
a0 = r1["annotations"][0]
ok(a0["origin"] == "model" and a0["status"] == "pending" and a0["model"] == {"name": "sam3", "version": "1.0", "ref": "s3:ai-models/models/sam3/1.0/"}, "proposta: origin model, status pending, modelo e versão")
ok(a0["confidence"] == .9 and a0["class"] == {"id": 5} and a0["type"] == "mask" and a0["mask"]["size"] == [16, 24], "confiança, classe e tamanho [altura, largura]")
doc = {"format": "pk-aiimage-annotation", "schema_version": "1.0", "image": {"sha256": "a" * 64, "width": 24, "height": 16}, "annotations": r1["annotations"]}
v = pa.validate_doc(doc, classes={5: "uva"}, mode="input", require_meta=False)
ok(v["ok"], "documento válido no validador do formato (mode input): %s" % v["errors"][:2])
ok(v["ok"] and all(pa.category(a) == "proposal" for a in v["doc"]["annotations"]), "categoria derivada = proposta automática")
bad = json.loads(json.dumps(doc))
bad["annotations"][0]["mask"]["counts"][0] += 1
ok(not pa.validate_doc(bad, classes={5: "uva"}, mode="input", require_meta=False)["ok"], "RLE que não soma altura×largura é recusado")
# limite de resultado
big = [{"id": "x%d" % i, "confidence": i / 100, "pad": "z" * 4000} for i in range(100)]
kept = core.fit_result(big, 20000)
ok(len(json.dumps(kept)) <= 20000 and kept[0]["confidence"] == .99 and len(kept) < 100, "cabe no limite do pedido, tira as de menor confiança")

# ── cancelamento ──
slow = core.FakeBackend({"fake_delay_s": 0.4})
e2 = core.Engine(slow, dict(core.LOAD_SCHEMA_DEFAULTS), "1.0")
many = [{"kind": "text", "text": "uva", "class_id": 5}] * 6
res = {}


def work():
    res["r"] = e2.segment(img, "k1", many, {}, request_id="req1")
th = threading.Thread(target=work)
th.start()
time.sleep(0.7)
e2.sessions.cancel("req1")
th.join(10)
ok(res["r"]["cancelled"] and len(res["r"]["annotations"]) < 12, "cancelamento cooperativo entre prompts (parcial)")
e2.sessions.cancel("req2")
raises(lambda: e2.segment(img, "k2", many, {}, request_id="req2"), core.Cancelled, "pedido cancelado antes de começar")

# ── estatísticas ──
s = eng.stats.summary()
ok(s["requests"] == 4 and s["total_ms"]["p50"] is not None and s["total_ms"]["p95"] >= s["total_ms"]["p50"] and s["window"] == 4, "estatísticas p50/p95: %s" % s["total_ms"])
ok(len(s["cold_ms"]) >= 1, "arranques a frio registados")

# ── adaptador (Model Runtime) ──
class Ctx:
    model_id, version, model_dir, workdir, tasks, params = "sam3", "1.0", T, T, ["segment", "segment_batch", "session"], {"backend": "fake"}
    device, gpu_ids, stopping = "cpu", [], False
man = json.load(open(os.path.join(A, "packages", "pksam3", "models", "sam3.json")))
ios = {t: {"input": pkmodel.norm_schema(v["input"]), "output": pkmodel.norm_schema(v["output"])} for t, v in man["io"].items()}
ad = adapters.Sam3()
ad.load(Ctx())
inp, errs = pkmodel.validate(ios["segment"]["input"], {"image": {"path": img, "sha256": "d" * 64}, "prompts": [{"kind": "text", "text": "uva", "class_id": 5}], "session": "s9", "request_id": "r9"})
ok(not errs, "manifesto: entrada de segment válida %s" % errs)
out = ad.predict("segment", inp, Ctx())
_, oe = pkmodel.validate(ios["segment"]["output"], out)
ok(not oe and len(out["annotations"]) == 2 and out["vram_mb"] == 0, "adaptador segment: saída conforme o esquema")
inp2, e2_ = pkmodel.validate(ios["segment"]["input"], {"image": {"path": img, "sha256": "d" * 64}, "prompts": [{"kind": "points", "class_id": 5, "points": [{"x": 4, "y": 4, "label": 1}, {"x": 6, "y": 6, "label": 1}]}], "session": "s9"})
o2 = ad.predict("segment", inp2, Ctx())
ok(not e2_ and o2["timing"]["cache_hit"], "sessão s9: 2.º prompt com cache")
bi, be_ = pkmodel.validate(ios["segment_batch"]["input"], {"items": [{"image": {"path": img}, "prompts": [{"kind": "text", "text": "uva", "class_id": 5}]}, {"image": {"path": image("d.json")}, "prompts": [{"kind": "text", "text": "uva", "class_id": 5}]}]})
bo = ad.predict("segment_batch", bi, Ctx())
ok(not be_ and len(bo["results"]) == 2 and not bo["cancelled"], "segment_batch")
si = ad.predict("session", {"op": "info"}, Ctx())
ok(si["cache"]["entries"] >= 1 and si["backend"] == "fake" and "text" in si["kinds"] and si["stats"]["requests"] >= 3, "session info: cache, backend, estatísticas")
ad.predict("session", {"op": "cancel", "request_id": "rX"}, Ctx())
ok(ad.eng.sessions.is_cancelled("rX"), "session cancel regista o pedido")
raises(lambda: ad.predict("segment", {"image": {"path": img}, "prompts": [{"kind": "points", "class_id": 5, "points": []}]}, Ctx()), ValueError, "prompt inválido → erro de entrada")
ok(ad.memory() == {"vram_mb": 0} and ad.healthcheck(), "memory/healthcheck")
ad.unload()
ok(ad.eng is None and not ad.healthcheck(), "unload liberta o motor")
os.environ.pop("PK_SAM3_ALLOW_FAKE")
raises(lambda: core.make_backend({"backend": "fake"}, T, "cpu"), core.Sam3Error, "backend fake recusado sem PK_SAM3_ALLOW_FAKE")
os.environ["PK_SAM3_ALLOW_FAKE"] = "1"
raises(lambda: core.make_backend({"backend": "xx"}, T, "cpu"), core.Sam3Error, "backend desconhecido")

# ── lote com retoma ──
files = os.path.join(T, "man", "files")
os.makedirs(files)
shas = []
for i in range(5):
    sha = ("%02d" % i) * 32
    shas.append(sha)
    shutil.copy(image("i%d.json" % i), os.path.join(files, sha))
req = os.path.join(T, "req")
os.makedirs(req)
json.dump({"format": sam3_batch.FORMAT, "run": "run-1", "model": {"id": "sam3", "version": "1.0"}, "config": {"backend": "fake"}}, open(os.path.join(req, "spec.json"), "w"))
with open(os.path.join(req, "items.jsonl"), "w") as f:
    for sha in shas + ["ff" * 32]:
        f.write(json.dumps({"sha256": sha, "prompts": [{"kind": "text", "text": "uva", "class_id": 5}]}) + "\n")
outd = os.path.join(T, "out")


class BCtx:
    data_dir = T
    inputs = [{"path": os.path.join(T, "man")}, {"path": req}]
    outputs = [{"path": outd}]
    stopping = False
    def progress(self, p): pass
r = sam3_batch.batch({"shard_rows": 2}, BCtx())
ok(r["complete"] and r["images"] == 5 and r["failed"] == 1 and r["proposals"] == 10 and r["shards"] == [0, 1, 2], "lote: 5 imagens, 1 falha (original em falta), 3 fragmentos")
lines = [json.loads(l) for l in open(os.path.join(outd, "proposals-00000.jsonl"))]
ok(len(lines) == 2 and lines[0]["annotations"][0]["status"] == "pending", "fragmento com propostas pending")
os.unlink(os.path.join(outd, "proposals-00001.jsonl"))
prog = json.load(open(os.path.join(outd, "progress.json")))
prog["done"] = [0, 2]
prog["images"], prog["proposals"] = 3, 6
json.dump(prog, open(os.path.join(outd, "progress.json"), "w"))
r = sam3_batch.batch({"shard_rows": 2}, BCtx())
ok(r["complete"] and os.path.isfile(os.path.join(outd, "proposals-00001.jsonl")) and r["images"] == 5, "retoma: só refaz o fragmento em falta")

# ── manifesto de exemplo ──
ok(man["license"]["commercial"] is None and man["license"]["spdx"] == "sam-license" and man["entry"]["package"] == "pksam3", "manifesto: licença com commercial desconhecido (null)")
ok(man["policy"]["max_concurrency"] >= 2, "max_concurrency ≥ 2 (cancelar/estado não esperam pela GPU)")
pj = json.load(open(os.path.join(A, "packages", "pksam3", "package.json")))
ok("batch" in pj["plugins"] and pj["models"]["Sam3"]["class"] == "Sam3", "package.json declara o plugin batch e o adaptador")
shutil.rmtree(T, ignore_errors=True)
print("\n" + ("Tudo ok" if not FAILS else "FALHAS: %d" % len(FAILS)))
sys.exit(1 if FAILS else 0)
