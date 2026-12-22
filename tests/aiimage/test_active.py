#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Active Learning: estratégias do pacote pkactive (contas feitas à mão) e o circuito completo com o PK real (SQLite) e os pacotes reais.
O que mais importa aqui: o conjunto de teste nunca é escolhido, contado, comparado nem usado para medir — mesmo com um servidor que o devolva.
    python3 -I tests/aiimage/test_active.py"""
import hashlib
import json
import os
import shutil
import struct
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
A = os.path.join(os.path.dirname(os.path.dirname(HERE)), "assets", "aiimage")
os.environ.update(PK_GD_ALLOW_FAKE="1", PYTHONDONTWRITEBYTECODE="1")
sys.dont_write_bytecode = True
for p in ("", "packages/pkgrounding", "packages/pkactive"):
    sys.path.insert(0, os.path.join(A, p))
import al_analyze, al_eval, al_geom, al_select, al_vec      # noqa: E401,E402
import gd_batch, gd_core                        # noqa: E401,E402

FAILS = []
T = tempfile.mkdtemp(prefix="pk-al-")
S3 = os.path.join(T, "s3")


def ok(c, m, d=None):
    print(("OK   " if c else "FAIL ") + m + ("" if c or d is None else "  ← %s" % (d,)), flush=True)
    if not c:
        FAILS.append(m)


near = lambda a, b, e=1e-3: abs(a - b) < e


class Ctx:
    stopping, data_dir, run_id = False, T, "r"

    def __init__(self, inputs, out):
        self.inputs, self.outputs = [{"path": p} for p in inputs], [{"path": out}]

    def progress(self, *a, **k): pass
    def log(self, *a): pass


def w(path, x):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "wb" if isinstance(x, bytes) else "w") as f:
        f.write(x if isinstance(x, (bytes, str)) else json.dumps(x))


O = lambda c, box, conf: {"class": c, "box": box, "conf": conf}
an = lambda c, box, conf: {"type": "bbox", "class": {"id": c}, "bbox": {"x": box[0], "y": box[1], "w": box[2] - box[0], "h": box[3] - box[1]}, "confidence": conf}
C0 = lambda **k: dict({"seen": True, "verified": False, "anns": [], "nobox": set(), "rejected": [], "preds": {}}, **k)
B1, B2 = [0, 0, 10, 10], [50, 50, 60, 60]
D = al_select.DEF

# ── estratégias ──
v, why = al_select.uncertainty(C0(), {0: [O(1, B1, .5), O(1, B2, .9)]}, [{}], D["uncertainty"])
ok(near(v, (1 + .2) / 2) and why[0]["conf"] == .5, "incerteza: máxima no ponto de decisão, média dos objectos mais incertos", (v, why))
ok(al_select.uncertainty(C0(), {}, [{}], D["uncertainty"])[0] is None and al_select.uncertainty(C0(), {0: []}, [{}], D["uncertainty"])[0] == 0, "modelo que não viu a imagem = sem dados; que não viu nada = 0")
two = [{"classes": None}, {"classes": None}]
v, why = al_select.disagreement(C0(), {0: [O(1, B1, .8)], 1: [O(1, [0, 0, 10, 9], .8)]}, two, D["disagreement"])
ok(v == 0 and not why, "divergência: dois modelos de acordo = 0")
v, why = al_select.disagreement(C0(), {0: [O(1, B1, .8)], 1: [O(2, B1, .6), O(1, B2, .9)]}, two, D["disagreement"])
ok(near(v, 1.6 / 2.1) and sorted(r["code"] for r in why) == ["model_class", "model_missing"], "outra classe no mesmo sítio e objecto que só um vê", (v, why))
ok(al_select.disagreement(C0(), {0: [O(1, B1, .8)], 1: [O(2, B2, .9)]}, [{"classes": [1]}, {"classes": [1, 3]}], D["disagreement"])[1][0]["class"] == 1, "só contam as classes que os dois modelos sabem procurar")
ok(al_select.disagreement(C0(), {0: [O(1, B1, .8)], 1: []}, [{"classes": [1]}, {"classes": [2]}], D["disagreement"])[0] is None, "sem classes em comum não há divergência")
v, why = al_select.rare_classes(C0(), {0: [O(1, B1, .9), O(2, B2, .8)]}, {1: 100, 2: 5, 3: 0}, D["rare_classes"])
ok(near(v, (1 - 5 / 35) * .8) and len(why) == 1 and why[0]["class"] == 2 and why[0]["target"] == 35, "classe rara: abaixo da média, com contagem e alvo no motivo", (v, why))
a1 = {"uid": "a1", "class": 1, "box": B1}
v, why = al_select.label_errors(C0(anns=[a1]), {0: [O(2, B1, .9)]}, D["label_errors"])
ok(near(v, .9) and why[0]["code"] == "label_class" and why[0]["ann"] == "a1" and why[0]["class2"] == 2, "erro de classe: aponta a anotação e a classe do modelo")
ok(al_select.label_errors(C0(anns=[a1]), {0: [O(2, B1, .9), O(1, B1, .85)]}, D["label_errors"])[0] == 0, "se o modelo também vê a classe anotada, não é erro")
ok(al_select.label_errors(C0(anns=[a1]), {0: [O(2, B1, .9)]}, D["label_errors"], {(1, 2)})[0] == 0, "classe mais geral/específica da ontologia não é conflito")
v, why = al_select.label_errors(C0(anns=[a1]), {0: [O(1, [0, 0, 10, 40], .9)]}, D["label_errors"])
ok(why[0]["code"] == "label_box" and near(why[0]["iou"], .25), "caixa mal ajustada")
mo = lambda c, objs: al_select.missing_objects(c, {0: objs}, D["missing_objects"])
ok(mo(C0(anns=[a1]), [O(1, B1, .9), O(1, B2, .8)])[1] == [{"code": "missing_object", "score": .64, "src": 0, "class": 1, "box": B2, "conf": .8, "verified": False}], "objecto por anotar: só onde não há nenhuma anotação")
ok(mo(C0(seen=False), [O(1, B2, .9)])[0] is None, "imagem que ninguém anotou não tem «objectos em falta»")
ok(mo(C0(rejected=[{"class": 1, "box": B2}]), [O(1, B2, .9)])[0] == 0, "o que uma pessoa já rejeitou não volta a ser sugerido")
ok(mo(C0(nobox={1}), [O(1, B2, .9), O(2, B2, .7)])[1][0]["class"] == 2, "classe anotada sem posição (máscara/classificação) não gera falsos alarmes")
ok(near(mo(C0(verified=True), [O(1, B2, .9)])[0], .9), "contradizer uma imagem dada como completa pesa mais")


# ── embeddings ──
def index(d, rows):   # [(meta, vector)]
    n = len(rows[0][1])
    w(os.path.join(d, "manifest.json"), {"format": "pkdino-index/1", "dims": n, "count": len(rows)})
    w(os.path.join(d, "ids.jsonl"), "".join(json.dumps(m) + "\n" for m, _ in rows))
    buf = b""
    for _, v in rows:
        s = sum(x * x for x in v) ** .5
        buf += struct.pack("<%de" % n, *[x / s for x in v])
    w(os.path.join(d, "vectors.f16"), buf)
    return d


IX = [({"kind": "image", "sha256": "s%02d" % i}, [1, i / 100, 0]) for i in range(20)] + [({"kind": "image", "sha256": "odd"}, [0, 0, 1]), ({"kind": "image", "sha256": "TESTE"}, [0, 0.01, 1])]
d = index(os.path.join(T, "ix"), IX)
C = {m["sha256"]: C0(seen=m["sha256"] in ("s00", "s01")) for m, _ in IX if m["sha256"] != "TESTE"}
for np_ in ("auto", None):
    V = al_vec.Vectors(d, lambda m: m["sha256"] in C, np_)
    tag = "numpy" if V.np is not None else "Python puro"
    out = {"outliers": {}}
    al_select.embed_signals(C, V, {"outliers": dict(D["outliers"], z=5)}, {}, out)   # os vectores estão numa linha: as pontas têm z≈3,8
    ok([s for s, x in out["outliers"].items() if x[0] > 0] == ["odd"] and V.ignored == 1, "outlier isolado, com o vizinho de teste fora do cálculo (%s)" % tag, out)
    dv = al_select.Diversity(C, V)
    ok(dv.get("s00") == 0 and dv.get("odd") == 1 and dv.get("s19") < .1, "diversidade: distância ao que já está anotado (%s)" % tag, (dv.get("s19"),))
    r = al_select.choose(C, {"diversity": {}}, {"diversity": 1.0}, 3, "weighted", dv)
    ok([x[0] for x in r[:2]] == ["odd", "s19"] and r[2][0] not in ("s18", "s17"), "farthest-first: a terceira escolha já evita as vizinhas da segunda (%s)" % tag, r)
if al_vec._np() is None:
    print("     (numpy não instalado aqui: só foi testado o caminho em Python puro)")
rows = [({"kind": "object", "sha256": "o%d" % i, "ann_uid": "u%d" % i}, [1, i / 50, 0]) for i in range(6)] + [({"kind": "object", "sha256": "o%d" % i, "ann_uid": "u%d" % i}, [0, i / 50, 1]) for i in range(6, 12)]
C = {"o%d" % i: C0(anns=[{"uid": "u%d" % i, "class": 1 if i < 5 else 2, "box": B1}]) for i in range(12)}
V = al_vec.Vectors(index(os.path.join(T, "ix2"), rows), lambda m: True)
out = {"label_errors": {}}
al_select.embed_signals(C, V, {"label_errors": dict(D["label_errors"], k=5)}, {}, out)
bad = {s: x[1][0] for s, x in out["label_errors"].items() if x[0] > 0}
ok(list(bad) == ["o5"] and bad["o5"]["class"] == 2 and bad["o5"]["class2"] == 1 and bad["o5"]["ann"] == "u5", "erro de anotação pelos objectos parecidos", bad)

# ── combinação ──
sc = {"uncertainty": {"a": [.9, []], "b": [.5, []], "c": [0, []]}, "outliers": {"b": [.6, []], "c": [1, []]}}
C = {k: C0() for k in "abcd"}
one_ = lambda cb, n, wt: [(x[0], x[1], x[3]) for x in al_select.choose(C, sc, wt, n, cb, None)]
ok(one_("weighted", 9, {"uncertainty": 1, "outliers": 1}) == [("b", .55, None), ("c", .5, None), ("a", .45, None)], "soma ponderada; imagem sem motivos nunca é escolhida", one_("weighted", 9, {"uncertainty": 1, "outliers": 1}))
ok([x[0] for x in one_("max", 9, {"uncertainty": 1, "outliers": 1})] == ["c", "a", "b"], "estratégia mais forte")
ok(one_("quota", 3, {"uncertainty": 2, "outliers": 1}) == [("a", .9, "uncertainty"), ("b", .5, "uncertainty"), ("c", 1.0, "outliers")], "quotas por peso, com a estratégia que escolheu cada imagem", one_("quota", 3, {"uncertainty": 2, "outliers": 1}))

# ── métricas ──
ok(near(al_eval.ap101([(.9, 1), (.8, 0), (.7, 1)], 2), (51 + 50 * 2 / 3) / 101), "AP interpolada em 101 pontos (como o COCO)", al_eval.ap101([(.9, 1), (.8, 0), (.7, 1)], 2))


def ev(truth, preds, **k):
    q = tempfile.mkdtemp(dir=T)
    w(q + "/r/spec.json", dict({"format": al_eval.FORMAT, "eval": "e", "conf": .5, "truth_sha": "t", "classes": [{"id": 1}, {"id": 2}]}, **k))
    w(q + "/r/truth.jsonl", "".join(json.dumps(t) + "\n" for t in truth))
    w(q + "/p/proposals-00000.jsonl", "".join(json.dumps({"sha256": s, "annotations": [an(*x) for x in a]}) + "\n" for s, a in preds.items()))
    al_eval.evaluate({}, Ctx([q + "/r", q + "/p"], q + "/o"))
    return json.load(open(q + "/o/metrics.json"))


m = ev([{"sha256": "v1", "known": [1, 2], "anns": [{"class": 1, "box": B1}]}, {"sha256": "v2", "known": [1], "anns": [{"class": 1, "box": B2}]}],
       {"v1": [(1, B1, .9), (2, B2, .9)], "v2": [(2, B1, .95), (1, B1, .6)], "TESTE": [(1, B1, .99)]})
ok(m["classes"]["1"]["tp"] == 1 and m["classes"]["1"]["fp"] == 1 and m["classes"]["1"]["fn"] == 1 and m["classes"]["2"]["fp"] == 1 and m["ignored"] == 1, "classe não verificada numa imagem não conta como erro; imagem fora da validação ignorada", m)
try:
    ev([{"sha256": "v1", "known": [1], "anns": [{"class": 1, "box": B1}]}], {"x": []})
    ok(False, "modelo que não processou a validação: recusado")
except al_geom.ActiveError as e:
    ok("não é comparável" in str(e), "modelo que não processou a validação: recusado")

# ═════════ circuito completo ═════════
php = subprocess.Popen(["php", os.path.join(HERE, "agentic_cli.php"), S3], stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True, encoding="utf-8")


def raw(**q):
    php.stdin.write(json.dumps(q) + "\n")
    php.stdin.flush()
    l = php.stdout.readline()
    try:
        r = json.loads(l)
    except ValueError:
        raise SystemExit("PHP: " + l + php.stdout.read())
    return r["code"], r["body"]


def api(uid, action, get=None, **inn):
    return raw(do="api", uid=uid, action=action, **{"in": inn}, get=get or {})


def sql(s):
    c, r = raw(do="sql", sql=s)
    assert c == 200, r
    return r


one = lambda s: list(sql(s)[0].values())[0]
OWNER, RES, ANN, VIEW, OUT = 2, 4, 5, 6, 7
P = api(OWNER, "project_save", name="Vinhas")[1]["id"]
api(OUT, "project_save", name="Outro")
for u, r in ((RES, "researcher"), (ANN, "annotator"), (VIEW, "viewer")):
    api(OWNER, "project_member", id=P, user_id=u, role=r)
IMG = {}
for i in range(40):
    b = json.dumps({"w": 100, "h": 100, "n": i, "objects": [{"box": B1, "score": .9, "text": "cacho"}] + ([{"box": B2, "score": .8, "text": "cacho"}] if i % 2 else [])}).encode()
    s = hashlib.sha256(b).hexdigest()
    IMG[s] = b
    k = "sha256/%s/%s/%s" % (s[:2], s[2:4], s)
    sql("INSERT INTO aiimg_store_objects (bucket, okey, key_hash, sha256, size, name) VALUES ('ai-raw','%s','%s','%s',%d,'voo/%02d.jpg')" % (k, hashlib.sha256(k.encode()).hexdigest(), s, len(b), i))
SH = list(IMG)
C = api(RES, "collection_save", project_id=P, name="Voo", modality="rgb")[1]["id"]
api(RES, "collection_import", id=C, mode="store", prefix="voo/")
DS = api(RES, "dataset_save", project_id=P, name="Uvas", ontology={"classes": [{"id": 1, "name": "cacho"}, {"id": 2, "name": "folha"}, {"id": 3, "name": "praga"}]})[1]["id"]
V = one("SELECT id FROM aiimg_ds_versions WHERE dataset_id=%d" % DS)
IID = {r["sha256"]: r["id"] for r in sql("SELECT id, sha256 FROM aiimg_items")}
TRAIN, NONE, VAL, TEST = SH[:20], SH[20:28], SH[28:34], SH[34:]
for sp, xs in (("train", TRAIN), ("none", NONE), ("val", VAL), ("test", TEST)):
    c, r = api(RES, "ds_members_add", version_id=V, split=sp, filter={"collection_id": C, "item_ids": [IID[s] for s in xs]})
    assert c == 200, r
m = json.load(open(os.path.join(A, "packages/pkgrounding/models/grounding-dino-tiny.json"), encoding="utf-8"))
for x in m["weights"]:
    x.update(sha256="a" * 64, size=1)
ok(raw(do="model", manifest=m)[0] == 200, "modelo aprovado")


def put(sha, anns, uid=ANN, origin="human"):
    doc = {"format": "pk-aiimage-annotation", "schema_version": "1.0", "image": {"sha256": sha, "width": 100, "height": 100}, "annotations": [
        dict({"id": u, "image": sha, "type": "bbox", "class": {"id": c}, "origin": origin, "bbox": {"x": b[0], "y": b[1], "w": b[2] - b[0], "h": b[3] - b[1]}}, **(x or {})) for u, c, b, x in anns]}
    c, r = api(uid, "an_put", dataset_id=DS, document=doc)
    assert c == 200, r


for n, s in enumerate(TRAIN[:6]):
    put(s, [("h%d" % n, 1, B1, None)])
for n, s in enumerate(TEST):      # o teste está anotado com uma classe que não existe no treino: se contasse, a praga deixava de ser rara
    put(s, [("t%d" % n, 3, B1, None), ("tt%d" % n, 3, B2, None)])
for n, s in enumerate(VAL):
    put(s, [("v%d" % n, 1, B1, None)] + ([("w%d" % n, 1, B2, None)] if SH.index(s) % 2 else []))
put(TRAIN[7], [("prop1", 1, B1, {"model": {"name": "yolo", "version": "1"}, "confidence": .51})], origin="model")

# previsões de dois lotes sobre TODAS as imagens; as de teste são as mais tentadoras de todas
PR = {s: ([O(1, B1, .95)], [O(1, B1, .9)]) for s in SH}
for s in TEST + VAL:
    PR[s] = ([O(1, B1, .5), O(3, B2, .99)], [O(2, B1, .99)])
PR[TRAIN[0]] = ([O(2, B1, .9)], [O(1, B1, .9)])                       # erro de classe
PR[TRAIN[1]] = ([O(1, B1, .9), O(2, B2, .8)], [O(1, B1, .9)])         # objecto por anotar
PR[NONE[0]] = ([O(1, B1, .5)], [O(1, B1, .9)])                        # incerta
PR[NONE[1]] = ([O(1, B1, .9), O(3, B2, .9)], [O(1, B1, .9)])          # classe sem anotações


def batch(kind, uuid, side, mv="1.0", preds=None, prompts=((1, "cacho"), (2, "folha"), (3, "praga"))):
    t, d = ("aiimg_gd_batches", "grounding") if kind == "gd" else ("aiimg_sam_batches", "sam3")
    sql("INSERT INTO %s (uuid, project_id, dataset_id, version_id, name, model_id, model_version, config_json, prompts_json, status, job_uuid, summary_json, created_by, created_at, updated_at) VALUES ('%s',%d,%d,%d,'lote','%s','%s','{}','%s','ready','%s','{\"images\":40}',4,'2026-01-01','2026-01-01')"
        % (t, uuid, P, DS, V, "grounding-dino-tiny" if kind == "gd" else "sam3", mv, json.dumps([{"class_id": c, "text": x} for c, x in prompts]), uuid))
    p = preds or {s: x[side] for s, x in PR.items()}
    w("%s/ai-derived/%s/batches/%s/out/proposals-00000.jsonl" % (S3, d, uuid), "".join(json.dumps({"sha256": s, "width": 100, "height": 100, "annotations": [an(o["class"], o["box"], o["conf"]) for o in q]}) + "\n" for s, q in p.items()))
    w("%s/ai-derived/%s/batches/%s/out/run.json" % (S3, d, uuid), {"complete": True})


batch("gd", "00000000-0000-4000-8000-000000000001", 0)
batch("sam", "00000000-0000-4000-8000-000000000002", 1)
GD, SAM = "gd:00000000-0000-4000-8000-000000000001", "sam:00000000-0000-4000-8000-000000000002"
vec = {s: [1, i / 200, 0, 0] for i, s in enumerate(SH)}
vec[NONE[2]] = [0, 0, 1, 0]                       # muito diferente
for i, s in enumerate(TEST):
    vec[s] = [0, 0, 1, i / 100]                   # vizinhas de teste: se fossem usadas, deixava de ser um outlier
EMB = dict(run="r1", dataset_id=DS)
index("%s/ai-derived/emb/indexes/ix-1/v1/out" % S3, [(dict(EMB, kind="image", sha256=s, id=s), v) for s, v in vec.items()])
sql("INSERT INTO aiimg_emb_runs (uuid, project_id, name, scope_kind, scope_id, model_id, model_version, config_json, kinds_json, status, created_by, created_at, updated_at) VALUES ('r1',%d,'r','version',%d,'d','1','{}','[]','ready',4,'2026-01-01','2026-01-01')" % (P, V))
sql("INSERT INTO aiimg_emb_indexes (uuid, project_id, name, created_by, created_at) VALUES ('ix-1',%d,'vinha',4,'2026-01-01')" % P)
sql("INSERT INTO aiimg_emb_versions (index_id, version, status, type, model_id, model_version, config_json, runs_json, created_by, created_at, updated_at) VALUES (1,1,'ready','flat','d','1','{}','[\"r1\"]',4,'2026-01-01','2026-01-01')")

# ── opções e permissões ──
c, o = api(RES, "al_options", {"version_id": V})
ok(c == 200 and o["images"] == {"pool": 28, "seen": 6, "val": 6, "val_verified": 0, "val_annotated": 6, "test": 6}, "candidatas sem teste nem validação; validação por verificar não serve de referência", o)
ok({x["name"]: x["count"] for x in o["classes"]} == {"cacho": 6, "folha": 0, "praga": 0}, "as contagens por classe ignoram teste, validação e propostas por decidir", o["classes"])
ok([s["id"] for s in o["sources"]] == [GD, SAM, "db:yolo@1"] and "ref" not in o["sources"][0], "modelos com previsões", o["sources"])
S_ = lambda *k, **p: {x: {"weight": 1, "params": p.get(x, {})} for x in k}
cfg = {"strategies": S_("uncertainty", "disagreement", "rare_classes", "label_errors", "missing_objects", "outliers", "diversity"), "budget": 12, "sources": [GD, SAM], "index_version_id": 1, "eval": {"assume_complete": True}, "task": {"assignees": [ANN], "reviewer_id": RES}}
new = lambda uid=RES, **k: api(uid, "al_create", version_id=V, name="", config=dict(cfg, **k))
ok(api(VIEW, "al_options", {"version_id": V})[0] == 200 and new(VIEW)[0] == 403 and new(ANN)[0] == 403 and new(OUT)[0] == 404, "quem só vê ou anota não cria ciclos; de fora nem sabe que existe")
for k, code, why in (({"strategies": {}}, 422, "sem estratégias"), ({"strategies": {"shell": 1}}, 422, "estratégia inventada"), ({"strategies": S_("uncertainty", uncertainty={"center": 5})}, 422, "parâmetro fora dos limites"),
                     ({"sources": [GD], "strategies": S_("disagreement")}, 422, "divergência com um só modelo"), ({"index_version_id": None, "strategies": S_("diversity")}, 422, "diversidade sem índice"), ({"budget": 99999}, 422, "imagens a mais"),
                     ({"sources": ["gd:outro"]}, 404, "previsões de outro dataset"), ({"task": {"assignees": [VIEW]}}, 422, "anotador sem permissão"), ({"combine": "x"}, 422, "combinação desconhecida")):
    c, r = new(**k)
    ok(c == code, "recusado: " + why, (c, r))
ok(one("SELECT COUNT(*) FROM aiimg_al_cycles") == 0, "nenhum pedido recusado deixou um ciclo")

# ── servidor simulado ──
JOBS = []


def work():
    for j in sql("SELECT * FROM jobs WHERE status='queued'"):
        sp = json.loads(j["spec"])
        JOBS.append(sp)
        inp = []
        for i in sp["inputs"]:
            p = os.path.join(S3, i["ref"])
            if p.endswith(".jsonl"):
                q = tempfile.mkdtemp(dir=T)
                for l in open(p):
                    s = json.loads(l)["sha256"]
                    w(os.path.join(q, "files", s), IMG[s])
                p = q
            inp.append(p)
        c = Ctx(inp, os.path.join(S3, sp["outputs"][0]["ref"]))
        st = "completed"
        try:
            if sp["type"] == "pkgrounding.batch":
                k = dict(gd_core.DEFAULTS, backend="fake")
                gd_batch.batch({}, c, gd_core.Engine(gd_core.make_backend(k, T, "cpu"), k, "1.0", "s3:x/"))
            elif sp["type"] == "pkactive.analyze":
                al_analyze.analyze({}, c)
            elif sp["type"].startswith("pkactive.select"):
                al_select.select({}, c)
            else:
                al_eval.evaluate({}, c)
        except Exception as e:
            print("     tarefa falhou:", type(e).__name__, e)
            st = "failed"
        sql("UPDATE jobs SET status='%s' WHERE uuid='%s'" % (st, j["uuid"]))


# ── ciclo 1 ──
sql("UPDATE aiimg_annotations SET created_at='2026-01-01 00:00:00'")   # anotadas antes do ciclo (o teste corre todo no mesmo segundo)
c, r = new()
ok(c == 200 and r["number"] == 1, "ciclo criado", (c, r))
U1 = r["uuid"]
req = "%s/ai-derived/active/%s/request/" % (S3, U1)
txt = open(req + "candidates.jsonl").read() + open(req + "spec.json").read()
ok(not any(s in txt for s in TEST + VAL) and txt.count('"sha256"') == 28, "o pedido ao servidor não leva nenhuma imagem de teste nem de validação")
sp = json.loads(open(req + "spec.json").read())
ok(sp["class_counts"] == {"1": 6, "2": 0, "3": 0} and "h0" in txt and "t0" not in txt and "v0" not in txt, "nem as anotações delas", sp["class_counts"])
ok(api(RES, "al_get", {"uuid": U1})[1]["cycle"]["status"] == "scoring", "à espera do servidor")
work()
c, g = api(VIEW, "al_get", {"uuid": U1})   # quem abre a página não precisa de poder criar tarefas: o ciclo avança em nome de quem o criou
ok(c == 200 and g["cycle"]["status"] == "tasked" and len(g["tasks"]) == 2, "selecção importada e tarefas criadas sozinhas", g)
c, it = api(RES, "al_items", {"uuid": U1})
by = {x["sha256"]: x for x in it["items"]}
ok(it["total"] == 12 and not set(by) & set(TEST + VAL), "12 imagens, nenhuma de teste nem de validação")
codes = lambda s: {x["code"] for x in by[s]["reasons"]} if s in by else None
ok("label_class" in (codes(TRAIN[0]) or ()) and by[TRAIN[0]]["purpose"] == "review", "possível erro de anotação → rever", by.get(TRAIN[0]))
t = [x for x in by[TRAIN[0]]["reasons"] if x["code"] == "label_class"][0]
ok(t["text"] == "Anotado como «cacho», mas grounding-dino-tiny 1.0 vê «folha» (90%)" and t["annotation_id"] == "h0" and t["box"] == B1, "motivo em português, ligado à anotação e à posição", t)
ok("missing_object" in (codes(TRAIN[1]) or ()) and "uncertain_object" in (codes(NONE[0]) or ()) and "rare_predicted" in (codes(NONE[1]) or ()) and "outlier_image" in (codes(NONE[2]) or ()), "objecto por anotar, incerteza, classe rara e outlier", {s: codes(s) for s in (TRAIN[1], NONE[0], NONE[1], NONE[2])})
ok(by[NONE[0]]["purpose"] == "annotate" and all(x["reasons"] for x in it["items"]) and all(x["task_id"] for x in it["items"]), "imagem nova → anotar; todas têm motivo e tarefa")
ok(g["cycle"]["summary"]["test_excluded"] == 6 and g["cycle"]["eval"]["images"] == 6 and g["cycle"]["eval"]["assumed"], "o ciclo regista quantas imagens de teste ficaram de fora e a referência de validação", g["cycle"])
tk = {x["name"].split(":")[1].split("—")[0].strip(): x["id"] for x in g["tasks"]}
q = api(ANN, "wf_task_get", {"task_id": tk["rever anotações"]})[1]
ok([x["sha256"] for x in q["items"]] == [x["sha256"] for x in it["items"] if x["purpose"] == "review"] and all(x["assignee"]["id"] == ANN for x in q["items"]), "a fila do anotador segue a prioridade do ciclo", [x["sha256"][:6] for x in q["items"]])
wi = api(ANN, "wf_image", {"version_id": V, "sha256": TRAIN[0]})[1]["workflow"]
ok(any(x["code"] == "label_class" for x in wi["why"]), "o motivo aparece a quem anota (Annotation Studio)", wi.get("why"))
ok(one("SELECT COUNT(*) FROM aiimg_annotations WHERE uid='h0'") == 1 and one("SELECT class_id FROM aiimg_annotations WHERE uid='h0'") == 1, "nenhuma anotação foi alterada pelo ciclo")
ok(api(RES, "al_tasks", uuid=U1)[0] == 409, "as tarefas não se criam duas vezes")
ok(api(RES, "al_items", {"uuid": U1, "strategy": "missing_objects"})[1]["total"] == g_ if (g_ := next(x["images"] for x in g["by_strategy"] if x["id"] == "missing_objects")) else False, "filtrar por estratégia")

# ── o que as pessoas fizeram ──
rv = [x["sha256"] for x in it["items"] if x["purpose"] == "review"]
put(TRAIN[0], [("h0", 2, B1, None)])
c, r = api(ANN, "wf_submit", task_id=tk["rever anotações"], shas=rv)
oc = api(RES, "al_get", {"uuid": U1})[1]["outcome"]
ok(oc["reviewed"] == len(rv) and oc["changed"] == 1 and oc["strategies"]["label_errors"]["changed"] == 1, "resultado por estratégia: revistas e corrigidas", (oc, r))

# ── medição antes/depois ──
c, r = api(RES, "al_eval_create", uuid=U1, phase="before", model={"id": "grounding-dino-tiny", "version": "1.0"}, prompts={"1": "cacho"}, conf=.5)
ok(c == 200, "medição «antes» lançada", r)
seen_imgs = lambda sp: {json.loads(l)["sha256"] for l in open(os.path.join(S3, sp["inputs"][0]["ref"]))}
work(); api(RES, "al_get", {"uuid": U1}); work()
g = api(RES, "al_get", {"uuid": U1})[1]
ok(g["evals"][0]["status"] == "ready" and near(g["evals"][0]["total"]["ap50"], 1.0) and g["compare"] is None, "o modelo processa a validação e é medido contra as anotações", g["evals"])
ok(set().union(*[seen_imgs(x) for x in JOBS if x["type"] == "pkgrounding.batch"]) == set(VAL), "o modelo só correu nas imagens de validação, nunca nas de teste")
ok(api(ANN, "al_eval_create", uuid=U1, phase="after", model={"id": "x", "version": "1"})[0] == 403, "anotador não lança medições")
# o mesmo lote na página Experiments: a referência e o limiar do ciclo, os mesmos números
gb = "gd:" + one("SELECT uuid FROM aiimg_gd_batches ORDER BY id DESC LIMIT 1")
c, r = api(RES, "xp_analyze", ref=gb)
ok(c == 200, "o lote medido num ciclo analisa-se sem declarar nada", r)
sql("UPDATE jobs SET run_id='r1' WHERE status='queued'")
work()
an_ = os.path.join(S3, "ai-derived/experiments/%s" % r["analyses"]["val"])
os.rename(an_ + "/{run_id}", an_ + "/r1")
x = api(RES, "xp_get", {"ref": gb})[1]
e_, m_ = x["experiment"]["evals"]["val"], g["evals"][0]["total"]
ok(e_["total"]["f1"] == m_["f1"] and e_["total"]["iou"] == 1.0 and x["analysis"]["val"]["confusion"]["m"][0][0] == m_["tp"] and e_["conf"] == .5, "a análise usa a referência congelada do ciclo", (x["experiment"], m_))
half = {s: [O(1, B1, .9)] + ([O(1, [70, 70, 90, 90], .8)] if n < 3 else []) for n, s in enumerate(VAL)}
batch("gd", "00000000-0000-4000-8000-000000000003", 0, "2.0", half, ((1, "cacho"),))
c, r = api(RES, "al_eval_create", uuid=U1, phase="after", source="gd:00000000-0000-4000-8000-000000000003", conf=.9)
api(RES, "al_get", {"uuid": U1}); work()
g = api(RES, "al_get", {"uuid": U1})[1]
cp = g["compare"]
ok(cp and cp["before"]["recall"] == 1.0 and cp["after"]["tp"] == 6 and cp["after"]["fp"] == 3 and cp["after"]["fn"] == 3 and cp["conf"] == .5, "antes e depois na mesma referência; o «depois» usa o limiar do «antes»", cp)
put(VAL[0], [("v0", 2, B2, None)])
ok(json.dumps(api(RES, "al_get", {"uuid": U1})[1]["compare"]) == json.dumps(cp), "mudar anotações de validação depois não altera a referência do ciclo")
ok(api(RES, "al_eval_create", uuid=U1, phase="test", model={"id": "grounding-dino-tiny", "version": "1.0"})[0] == 422, "não há medição sobre o conjunto de teste")

# ── ciclo 2: um servidor que devolve o que não deve ──
c, r = new(task={"auto": False}, strategies=S_("uncertainty"), index_version_id=None)
U2 = r["uuid"]
b2 = {json.loads(l)["sha256"] for l in open("%s/ai-derived/active/%s/request/candidates.jsonl" % (S3, U2))}
bl = set(json.load(open("%s/ai-derived/active/%s/request/spec.json" % (S3, U2)))["blocked"])
ok(set(by) <= bl and len(b2) == 28, "as imagens do ciclo anterior continuam a dar contexto mas não se repetem", len(bl))
free = sorted(b2 - bl)
why = {"strategy": "uncertainty", "code": "uncertain_object", "score": .9, "src": 0, "class": 1, "box": B1, "conf": .5}
moved = free[0]
sql("UPDATE aiimg_ds_members SET split='test' WHERE item_id=%d" % IID[moved])   # passou a ser de teste enquanto o servidor calculava
w("%s/ai-derived/active/%s/out/selection.json" % (S3, U2), {"format": al_select.FORMAT, "cycle": U2, "stats": {}, "items": [
    {"sha256": s, "score": 1, "scores": {"uncertainty": 1}, "reasons": rr} for s, rr in ((TEST[0], [why]), (VAL[0], [why]), (moved, [why]), (free[1], []), (free[2], [dict(why, code="<b>")]), (free[3], [dict(why, **{"class": 99})]), (free[4], [why, dict(why, src=7)]))]})
sql("UPDATE jobs SET status='completed' WHERE uuid='%s'" % U2)
g = api(RES, "al_get", {"uuid": U2})[1]
i2 = api(RES, "al_items", {"uuid": U2})[1]
ok([x["sha256"] for x in i2["items"]] == [free[4]] and len(i2["items"][0]["reasons"]) == 1 and g["cycle"]["summary"]["dropped"] == 6, "o PK deita fora teste, validação, o que passou a teste e escolhas sem motivo válido", (i2["total"], g["cycle"]["summary"]))
ok(g["cycle"]["status"] == "ready" and not g["tasks"], "sem criação automática, espera por uma pessoa")
sql("UPDATE aiimg_ds_members SET split='test' WHERE item_id=%d" % IID[free[4]])
ok(api(RES, "al_tasks", uuid=U2)[0] == 409 and api(RES, "al_get", {"uuid": U2})[1]["cycle"]["status"] == "ready", "uma imagem que entretanto passou a teste não vai para a tarefa")
sql("UPDATE aiimg_ds_members SET split='train' WHERE item_id=%d" % IID[free[4]])
ok(api(ANN, "al_tasks", uuid=U2)[0] == 403 and len(api(RES, "al_tasks", uuid=U2)[1]["tasks"]) == 1, "criar as tarefas à mão exige poder rever")
ok(api(RES, "al_close", uuid=U2)[0] == 200 and api(RES, "al_close", uuid=U2)[0] == 409, "fechar o ciclo")

# teste noutra versão do dataset também exclui
sql("UPDATE aiimg_ds_members SET split='train' WHERE version_id=%d AND split='none'" % V)
c, r = api(OWNER, "ds_publish", version_id=V, notes="v1")
V2 = r.get("draft_id") if c == 200 else None
ok(V2, "versão publicada", r)
sql("UPDATE aiimg_ds_members SET split='train' WHERE version_id=%d" % V2)
o = api(RES, "al_options", {"version_id": V2})[1]["images"]
ok(o["test"] == 7 and o["val"] == 0 and o["pool"] == 33, "uma imagem de teste numa versão anterior continua proibida numa versão nova", o)

# falha e cancelamento
c, r = new(strategies=S_("uncertainty"), index_version_id=None, sources=[GD])
sql("UPDATE jobs SET status='failed' WHERE uuid='%s'" % r["uuid"])
ok(api(RES, "al_get", {"uuid": r["uuid"]})[1]["cycle"]["status"] == "failed", "tarefa falhada → ciclo falhado")
c, r = new(strategies=S_("uncertainty"), index_version_id=None, sources=[GD])
ok(api(RES, "al_cancel", uuid=r["uuid"])[0] == 200 and one("SELECT status FROM jobs WHERE uuid='%s'" % r["uuid"]) == "cancelled", "cancelar pára a tarefa")
ok(len(api(RES, "al_cycles", {"version_id": V})[1]["cycles"]) == 4, "lista de ciclos do dataset")

php.stdin.close()
php.wait()
shutil.rmtree(T, ignore_errors=True)
print("\n%s" % ("Tudo ok" if not FAILS else "%d falha(s): %s" % (len(FAILS), "; ".join(FAILS))))
sys.exit(1 if FAILS else 0)
