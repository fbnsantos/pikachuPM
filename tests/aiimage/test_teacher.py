#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Teacher–Student: consenso entre professores (contas feitas à mão), pseudo-labels, revisão humana, treino com e sem destilação, exportação, medição e comparação.
PK real (SQLite), runner real e plugins reais, com o backend de testes (PK_TR_FAKE): não valida PyTorch, Ultralytics, transformers, ONNX Runtime nem um Raspberry Pi.
Uso: python3 -I tests/aiimage/test_teacher.py   (código 0 = tudo ok). Requisitos: Linux/WSL, python3, php-cli com sqlite."""
import atexit
import hashlib
import json
import os
import shutil
import subprocess
import sys
import tempfile
import zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
A = os.path.join(HERE, "..", "..", "assets", "aiimage")
PK = os.path.join(A, "packages")
sys.dont_write_bytecode = True
for p in ("pkyolo", "pkactive"):
    sys.path.insert(0, os.path.join(PK, p))
import al_pseudo as ps          # noqa: E402
import edge_run                 # noqa: E402
import tr_core as core          # noqa: E402
import tr_export                # noqa: E402

T = tempfile.mkdtemp(prefix="aiimg-ts-")
atexit.register(shutil.rmtree, T, True)
S3 = os.path.join(T, "s3")
FAILS = []


def ok(c, m, d=None):
    print(("OK   " if c else "FAIL ") + m + ("" if c or d is None else "  ← %s" % (d,)), flush=True)
    if not c:
        FAILS.append(m)


def w(path, x):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "wb" if isinstance(x, bytes) else "w") as f:
        f.write(x if isinstance(x, (bytes, str)) else json.dumps(x))


near = lambda a, b, e=1e-3: a is not None and abs(a - b) < e
B1, B2, B3 = [0, 0, 10, 10], [50, 50, 60, 60], [80, 80, 99, 99]
D = lambda c, b, s: {"class": c, "box": b, "conf": s}

# ── pacotes ──
same = lambda f, *k: len({open(os.path.join(PK, p, f), "rb").read() for p in k}) == 1
ok(same("tr_core.py", "pkyolo", "pkedge") and same("edge_run.py", "pkyolo", "pkedge"), "ficheiros comuns idênticos nos pacotes: mede-se o mesmo código que vai para o dispositivo")
src = open(os.path.join(PK, "pkedge", "edge_run.py"), encoding="utf-8").read()
ok("import torch" not in src and "ultralytics" not in src and "import tr_" not in src, "o exemplo para o dispositivo não depende do PyTorch nem do PK")

# ── consenso ──
F = ps.fuse([[D(1, [0, 0, 10, 10], .9)], [D(1, [0, 0, 10, 8], .6)]], [1], [{1}, {1}], .5)
ok(len(F) == 1 and near(F[0]["conf"], .75) and F[0]["by"] == [0, 1] and near(F[0]["box"][3], 9.2), "dois professores: caixa ponderada pela confiança e confiança média", F)
F = ps.fuse([[D(1, B1, .9)], []], [1], [{1}, {1}], .5)
ok(near(F[0]["conf"], .45) and F[0]["by"] == [0], "quem conhece a classe e não viu o objecto baixa a confiança", F)
F = ps.fuse([[D(1, B1, .9)], []], [1], [{1}, {2}], .5)
ok(near(F[0]["conf"], .9), "quem não conhece a classe não conta", F)
F = ps.fuse([[D(1, B1, .9), D(1, [0, 0, 10, 9], .8)]], [1], [{1}], .5)
ok(len(F) == 2, "o mesmo professor não confirma o próprio objecto", F)
it = {"anns": [], "rejected": [], "known": []}
s = lambda dets, item=it, agree=1, thr=.6, knows=({1, 2}, {1, 2}): ps.sort_out(item, [dict({"by": [0]}, **d) for d in dets], {1: thr, 2: thr}, .3, agree, list(knows))
ok([s(x)["state"] for x in ([D(1, B1, .9)], [D(1, B1, .9), D(2, B2, .4)], [D(1, B1, .2)], [])] == ["auto", "review", "empty", "empty"], "uma dúvida manda a imagem inteira para revisão; sem detecções nunca é «aceite»")
ok(s([D(1, B1, .9)], agree=2)["state"] == "review" and s([D(1, B1, .9)], agree=2, knows=({1}, {2}))["state"] == "auto", "acordo mínimo: só entre os que conhecem a classe")
ok(s([D(1, B1, .9), D(2, B1, .8)])["labels"][0].get("other") == 2 and s([D(1, B1, .9), D(2, B1, .8)])["state"] == "review", "duas classes no mesmo sítio: decide uma pessoa")
ok(s([D(1, B1, .9)], thr=None)["state"] == "review", "classe sem limiar fiável: nada se aceita sozinho")
h = s([D(1, B1, .9), D(1, B2, .9), D(2, B3, .9)], {"anns": [{"class": 1, "box": B1}], "rejected": [{"class": 1, "box": B2}], "known": [2]})
ok([x["source"] for x in h["labels"]] == ["human"] and h["state"] == "empty", "o que uma pessoa anotou, rejeitou ou verificou ganha sempre", h)
ok(ps.threshold([(.9, 1)] * 6 + [(.5, 0)] * 2, .9)[0] == .9 and ps.threshold([(.9, 1)] * 4, .9) is None and ps.threshold([(.9, 0)] * 9, .9) is None, "limiar pela precisão na validação; com poucos exemplos não há limiar")
tr = {"a": {"sha256": "a", "known": [1, 2], "anns": [{"class": 1, "box": B1}, {"class": 2, "box": B2}]}, "b": {"sha256": "b", "known": [1], "anns": [{"class": 1, "box": B2}]}, "c": {"sha256": "c", "known": [1, 2], "anns": []}}
pr = {"a": [D(1, [0, 0, 10, 8], .9), D(2, B2, .4), D(1, B3, .3)], "b": [D(1, B2, .7), D(2, B1, .9)], "c": [D(2, B1, .5)]}
m1, m2 = ps.measure(tr, pr, [1, 2]), core.evaluate(list(tr.values()), {k: [(x["class"], x["box"], x["conf"]) for x in v] for k, v in pr.items()}, [1, 2])
ok(m1["conf"] == m2["conf"] and all(m1["total"][k] == m2["total"][k] for k in ("ap50", "ap", "precision", "recall", "f1", "tp", "fp", "fn")) and all(near(m1["classes"][c]["ap"], m2["classes"][c]["ap"], 1e-4) for c in ("1", "2")), "a medida dos professores é a mesma da avaliação dos estudantes", (m1, m2))
ok(ps.agreement({"a": [D(1, B1, .9), D(1, B2, .9)]}, {"a": [D(1, B1, .9), D(1, B3, .1)]}, .5, .5, ["a"], [1]) == round(2 / 3, 4), "concordância entre dois professores")
ok(tr_export.parity([(0, B1, .9), (1, B2, .9), (0, B3, .1)], [(0, B1, .8), (0, B2, .8)], .5) == (1, 2, 2, 1.0), "comparação da variante com o original: mesma classe e IoU")

# ── leitura das saídas (se houver numpy) ──
try:
    import numpy as np
    o = np.zeros((1, 6, 3), dtype=np.float32)
    o[0, :, 0], o[0, :, 1], o[0, :, 2] = [50, 50, 20, 20, .9, .1], [51, 50, 20, 20, .8, .1], [50, 50, 20, 20, .1, .7]
    b, sc, c = edge_run.read_yolo(o, 2, .3, .7)
    ok(sorted(c.tolist()) == [0, 1] and b[0].tolist() == [40, 40, 60, 60], "YOLO: centro/dimensão → cantos e supressão por classe", (b, c))
    b, sc, c = edge_run.read_rtdetr(np.array([[[4., -9], [-9, -9]]]), np.array([[[.5, .5, .2, .2], [0, 0, 0, 0]]]), .5)
    ok(c.tolist() == [0] and near(float(b[0][0]), .4, 1e-4), "RT-DETR: logits e caixas de 0 a 1", (b, c))
except ImportError:
    print("     (numpy não instalado: leitura das saídas ONNX não testada)")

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
rd = lambda p: json.load(open(os.path.join(S3, p), encoding="utf-8"))
lines = lambda p: [json.loads(l) for l in open(os.path.join(S3, p), encoding="utf-8") if l.strip()]
OWNER, RES, ANN, VIEW, OUT = 2, 4, 5, 6, 7

# Pareto (regra do PK)
R = [{"ap": .5, "ms": 50, "size": 10, "rss": 100}, {"ap": .4, "ms": 20, "size": 5, "rss": 80}, {"ap": .39, "ms": 30, "size": 5, "rss": 60}, {"ap": .5, "ms": 60, "size": 4, "rss": None}]
rows, best = raw(do="ts_pareto", rows=R)[1]
ok([x["front"] for x in rows] == [True, True, False, False] and best == 0, "frente de Pareto: nada melhor em precisão e latência ao mesmo tempo", (rows, best))
rows, best = raw(do="ts_pareto", rows=R, lim={"ms": 40})[1]
ok(best == 1 and [x["fits"] for x in rows] == [False, True, True, False], "com limite de latência, a melhor precisão que lá cabe")
rows, best = raw(do="ts_pareto", rows=R, lim={"rss": 70})[1]
ok(best == 2 and raw(do="ts_pareto", rows=R, lim={"ms": 1})[1][1] is None, "sem memória medida não cumpre um limite de memória; sem candidatos não se escolhe", (rows, best))

P = api(OWNER, "project_save", name="Vinhas")[1]["id"]
for u, r in ((RES, "researcher"), (ANN, "annotator"), (VIEW, "viewer")):
    api(OWNER, "project_member", id=P, user_id=u, role=r)
IMG = {}
for i in range(40):   # par: só cacho; ímpar: cacho e folha; 12 e 13: um cacho pouco nítido; 14: nada
    ob = [] if i == 14 else [{"box": B1, "class": "cacho", "score": .9}] + ([{"box": B2, "class": "folha", "score": .8}] if i % 2 else []) + ([{"box": B3, "class": "cacho", "score": .4}] if i in (12, 13) else [{"box": B3, "class": "cacho", "score": .1}])
    b = json.dumps({"w": 100, "h": 100, "n": i, "objects": ob}).encode()
    s_ = hashlib.sha256(b).hexdigest()
    IMG[s_] = b
    k = "sha256/%s/%s/%s" % (s_[:2], s_[2:4], s_)
    sql("INSERT INTO aiimg_store_objects (bucket, okey, key_hash, sha256, size, name) VALUES ('ai-raw','%s','%s','%s',%d,'voo/%02d.jpg')" % (k, hashlib.sha256(k.encode()).hexdigest(), s_, len(b), i))
SH = list(IMG)
C = api(RES, "collection_save", project_id=P, name="Voo", modality="rgb")[1]["id"]
api(RES, "collection_import", id=C, mode="store", prefix="voo/")
DS = api(RES, "dataset_save", project_id=P, name="Uvas", ontology={"classes": [{"id": 7, "name": "cacho"}, {"id": 2, "name": "folha"}, {"id": 3, "name": "praga"}]})[1]["id"]
V = one("SELECT id FROM aiimg_ds_versions WHERE dataset_id=%d" % DS)
IID = {r["sha256"]: r["id"] for r in sql("SELECT id, sha256 FROM aiimg_items")}
HUM, POOL, VAL, TEST = SH[:6], SH[6:16], SH[24:32], SH[32:]
for sp, xs in (("train", SH[:16]), ("none", SH[16:24]), ("val", VAL), ("test", TEST)):
    c, r = api(RES, "ds_members_add", version_id=V, split=sp, filter={"collection_id": C, "item_ids": [IID[x] for x in xs]})
    assert c == 200, r


def put(sha, anns, uid=ANN):
    doc = {"format": "pk-aiimage-annotation", "schema_version": "1.0", "image": {"sha256": sha, "width": 100, "height": 100}, "annotations": [
        {"id": u, "image": sha, "type": "bbox", "class": {"id": c}, "origin": "human", "bbox": {"x": b[0], "y": b[1], "w": b[2] - b[0], "h": b[3] - b[1]}} for u, c, b in anns]}
    c, r = api(uid, "an_put", dataset_id=DS, document=doc)
    assert c == 200, r


for n, x in enumerate(SH):
    if x in HUM + VAL + TEST:
        put(x, [("h%d" % n, 7, B1)] + ([("f%d" % n, 2, B2)] if n % 2 else []))
c, r = api(OWNER, "ds_publish", version_id=V)
if c != 200:
    sql("UPDATE aiimg_ds_versions SET status='published', manifest_sha256='%s' WHERE id=%d" % ("c" * 64, V))
for pk, f in (("pkyolo", "yolo11n"), ("pkrtdetr", "rtdetr-r50vd"), ("pkrtdetr", "lw-detr-tiny"), ("pkrtdetr", "efficientdet-lite0"), ("pklibre", "yolov9-t")):
    m = json.load(open(os.path.join(PK, pk, "models", f + ".json"), encoding="utf-8"))
    for x in m["weights"]:
        b = json.dumps({"base": x["name"]}).encode()
        x.update(sha256=hashlib.sha256(b).hexdigest(), size=len(b))
        w("%s/%s" % (S3, x["ref"]), b)
    c, r = raw(do="model", manifest=m)
    assert c == 200 and not r["errors"], r
gdm = next(os.path.join(PK, "pkgrounding", "models", f) for f in sorted(os.listdir(os.path.join(PK, "pkgrounding", "models"))) if f.endswith(".json"))
gdm = json.load(open(gdm, encoding="utf-8"))
for x in gdm["weights"]:
    x.update(sha256="a" * 64, size=1)
c, r = raw(do="model", manifest=gdm)
assert c == 200 and not r["errors"], r
GD = {"model_id": gdm["id"], "model_version": gdm["version"]}
pl = [{"id": x} for x in ("pkyolo.train", "pkyolo.evaluate", "pkyolo.predict", "pkyolo.export", "pkrtdetr.train", "pkactive.pseudo", "pkgrounding.batch")]
for i, (n, o, q) in enumerate((("gpu", RES, pl), ("raspberry", RES, [{"id": "pkedge.measure"}]), ("da-dona", OWNER, pl))):
    sql("INSERT INTO aiimg_servers (id, name, owner_id, token_hash, runtime_json) VALUES (%d,'%s',%d,'h','%s')" % (i + 1, n, o, json.dumps({"plugins": q})))
Y = {"id": "yolo11n", "version": "1.0"}

STUB = os.path.join(T, "agente")
w(STUB + "/pkagent_objstore.py", '''import os, shutil
class Client:
    def __init__(self, run_id=None): self.run_id = run_id
def upload(cl, path, bucket, key=None, name=None, cache=True):
    d = os.path.join(%r, bucket, key)
    os.makedirs(os.path.dirname(d), exist_ok=True); shutil.copyfile(path, d)
''' % S3)
N = [0]


def work(job, mod=None):
    """Faz de agente: prepara as entradas, corre o plugin real e envia as saídas se terminar bem."""
    N[0] += 1
    run, spec = "run%d" % N[0], json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % job))
    pkg, fn = spec["type"].split(".")
    pj = json.load(open(os.path.join(PK, pkg, "package.json"), encoding="utf-8"))
    meta, wd, used, ins = pj["plugins"][fn], os.path.join(T, run), set(), []
    for r in spec["inputs"]:
        n, k = r["name"], 2
        while n in used:
            n, k = "%s_%d" % (r["name"], k), k + 1
        used.add(n)
        src, dst = os.path.join(S3, r["ref"]), os.path.join(wd, "inputs", n)
        os.makedirs(dst)
        if r["ref"].endswith("/"):
            shutil.copytree(src, dst, dirs_exist_ok=True)
        else:
            shutil.copy(src, dst)
            if r["ref"].startswith("ai-datasets/"):
                os.makedirs(dst + "/files")
                for l in open(src):
                    x = json.loads(l)
                    assert x["size"] == len(IMG[x["sha256"]]), "tamanho errado no manifesto"
                    w(dst + "/files/" + x["sha256"], IMG[x["sha256"]])
        ins.append(dict(r, path="inputs/" + n))
    if mod:
        mod(wd + "/inputs")
    out = [dict(r, path="outputs/%d" % i) for i, r in enumerate(spec["outputs"])]
    params = {k: v.get("default") for k, v in meta["params"].items()}
    params.update(spec["params"] or {})
    w(wd + "/spec.json", {"job_id": run, "uuid": job, "run_id": run, "plugin": spec["type"], "package": pkg, "package_version": pj["version"], "module": meta["module"], "function": meta["function"], "package_dir": os.path.join(PK, pkg), "params": params,
                          "workdir": wd, "result_path": wd + "/result.json", "data_dir": T, "inputs": ins, "outputs": out, "resume": None, "agent_dir": STUB})
    p = subprocess.run([sys.executable, os.path.join(A, "pkagent_runner.py"), wd + "/spec.json"], capture_output=True, text=True, env=dict(os.environ, PK_TR_FAKE="1"))
    if p.returncode == 0:
        for r in out:
            shutil.copytree(os.path.join(wd, r["path"]), os.path.join(S3, r["ref"].replace("{run_id}", run)), dirs_exist_ok=True)
    sql("UPDATE jobs SET status='%s', error=%s, run_id='%s' WHERE uuid='%s'" % ("completed" if p.returncode == 0 else "failed", "NULL" if p.returncode == 0 else "'saiu com %d'" % p.returncode, run, job))
    return p.returncode, p.stdout + p.stderr, run


spec_of = lambda j: json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % j))


def finish(u):
    """Leva um treino até ao fim: treino, registo, validação e teste."""
    rc, log, _ = work(one("SELECT job_uuid FROM aiimg_tr_runs WHERE uuid='%s'" % u))
    assert rc == 0, log[-900:]
    for _ in range(2):
        api(RES, "tr_get", {"uuid": u})
        for j in sql("SELECT j.job_uuid AS job_uuid FROM aiimg_tr_jobs j JOIN aiimg_tr_runs r ON r.id=j.train_id WHERE r.uuid='%s' AND j.status='running'" % u):
            rc, log, _ = work(j["job_uuid"])
            assert rc == 0, log[-900:]
    g = api(RES, "tr_get", {"uuid": u})[1]["training"]
    assert g["status"] == "done", g
    return g


# ── um professor treinado só com anotações humanas ──
par = {"epochs": 3, "checkpoint_every": 0, "seed": 1}
c, r = api(RES, "tr_create", version_id=V, framework="yolo", base=Y, params=par, classes=[7, 2], accept_license=True, assume_complete=True, name="Professor", model_id="professor")
ok(c == 200 and r["images"]["train"] == 6, "treino do professor, só com as imagens anotadas", (c, r))
g = finish(r["uuid"])
sp0 = rd("ai-experiments/training/%s/request/spec.json" % r["uuid"])
ok(sp0["format"] == "pktrain/1" and "distill" not in sp0 and "sources" not in sp0 and g["sources"] is None, "um treino normal não muda: mesmo formato, sem professor")
TR = {"model_id": "professor", "model_version": "1.0"}
c, r = api(RES, "tr_create", version_id=V, framework="yolo", base=Y, params=par, classes=[7, 2], accept_license=True, assume_complete=True, distill={"method": "features"}, tr_ext={"rows": 1}, name="x", model_id="xx")
ok(c == 200 and "distill" not in rd("ai-experiments/training/%s/request/spec.json" % r["uuid"]), "tr_create ignora professores enviados pelo browser")

# ── opções ──
c, o = api(RES, "ts_options", {"version_id": V, "classes": "2,7", "framework": "yolo", "base": "yolo11n@1.0"})
t = {x["model_id"]: x for x in o["teachers"]}
ok(c == 200 and set(t) == {"professor", gdm["id"]} and t["professor"]["kd"]["methods"] == ["features"] and t[gdm["id"]]["kd"]["methods"] == [] and "pseudo-labels" in t[gdm["id"]]["kd"]["reason"], "Grounding DINO serve para pseudo-labels, não para destilação; YOLO da mesma família destila por características", t)
kd = lambda **q: {x["model_id"]: x for x in api(RES, "ts_options", dict({"version_id": V, "classes": "2,7", "framework": "yolo"}, **q))[1]["teachers"]}["professor"]["kd"]
ok(kd(framework="rtdetr")["methods"] == [] and kd(classes="7")["methods"] == [], "outra arquitectura ou outras classes: destilação recusada com motivo")
ok(kd(framework="libre", base="yolov9-t@1.0")["methods"] == [] and "LibreYOLO" in kd(framework="libre", base="yolov9-t@1.0")["reason"], "LibreYOLO: sem destilação, com motivo", kd(framework="libre"))
sql("UPDATE aiimg_tr_runs SET framework='rtdetr' WHERE model_id='professor'")
ok(len(kd(framework="rtdetr", base="rtdetr-r50vd@1.0")["methods"]) == 3 and kd(framework="rtdetr", base="lw-detr-tiny@1.0")["methods"] == [] == kd(framework="rtdetr", base="efficientdet-lite0@1.0")["methods"], "RT-DETR destila; LW-DETR e EfficientDet não")
sql("UPDATE aiimg_tr_runs SET framework='yolo' WHERE model_id='professor'")
try:   # encaixe da imagem na entrada: o PK e o dispositivo têm de fazer o mesmo
    from PIL import Image
    sys.path.insert(0, os.path.join(PK, "pkedge"))
    import edge_run
    im = Image.new("RGB", (200, 100), (255, 0, 0))
    g = {h: edge_run.fit(im, 100, h) for h in ("letterbox", "topleft", "stretch")}
    ok([g[h][1:] for h in ("letterbox", "topleft", "stretch")] == [(.5, .5, 0, 25), (.5, .5, 0, 0), (.5, 1, 0, 0)] and g["topleft"][0].getpixel((5, 5)) == (255, 0, 0) == g["stretch"][0].getpixel((99, 99)) and g["letterbox"][0].getpixel((5, 5)) == (114, 114, 114), "encaixe da imagem: ao centro, ao canto e esticada", {h: v[1:] for h, v in g.items()})
except ImportError:
    print("     (Pillow não instalado: encaixe da imagem não testado)")
ok([x["model_id"] for x in api(OWNER, "ts_options", {"version_id": V})[1]["teachers"]] == [gdm["id"]], "um modelo por aprovar só serve de professor a quem o treinou")

# ── estudo ──
PR = [{"text": "grape bunch", "class_id": 7}, {"text": "leaf", "class_id": 2}]
base = dict(version_id=V, name="Edge", classes=[7, 2], teachers=[TR, dict(GD, prompts=PR)], student={"framework": "yolo", "base": Y}, policy={"accept": .6, "doubt": .3, "assume_complete": True}, accept_teachers=True)
new = lambda uid=RES, **k: api(uid, "ts_create", **dict(base, **k))
for d, k, code, why in (("sem professores", {"teachers": []}, 422, "professores"), ("professor que não existe", {"teachers": [{"model_id": "nada", "model_version": "1"}]}, 422, "aprovado"), ("professor repetido", {"teachers": [TR, TR]}, 422, "duas vezes"), ("Grounding DINO sem frases", {"teachers": [GD]}, 422, "prompts"),
                        ("classe que nenhum professor conhece", {"classes": [7, 2, 3]}, 422, "praga"), ("sem confirmar as licenças", {"accept_teachers": False}, 422, "licenças"), ("dúvida acima da aceitação", {"policy": {"accept": .3, "doubt": .6}}, 422, "dúvida"), ("regra inventada", {"policy": {"x": 1}}, 422, "desconhecida"),
                        ("estudante de outra implementação", {"student": {"framework": "rtdetr", "base": Y}}, 422, "RT-DETR")):
    c, r = new(**k)
    ok(c == code and why in str(r), "recusado: " + d, (c, r))
ok([new(u)[0] for u in (ANN, VIEW)] == [403, 403] and new(OUT)[0] in (403, 404), "sem permissão para executar, ou de fora do projecto: recusado")
c, r = new()
ok(c == 200, "estudo criado", r)
ST = r["uuid"]
get = lambda uid=RES: api(uid, "ts_get", {"uuid": ST})[1]
ok(api(OUT, "ts_get", {"uuid": ST})[0] in (403, 404) and get(VIEW)["can"] == {"round": False, "train": False, "cancel": False, "close": False, "review": False}, "quem só vê não tem acções; de fora não vê")
ok(api(OWNER, "ts_round", uuid=ST)[0] == 403 and api(VIEW, "ts_round", uuid=ST)[0] == 403, "só quem criou o estudo lança ciclos")

# ── ciclo 1 ──
c, r = api(RES, "ts_round", uuid=ST)
ok(c == 200 and r["images"]["pool"] == 10 and r["images"]["val"] == 8 and r["images"]["verified"] == 6, "ciclo: 10 imagens por anotar, 8 de validação", (c, r))
R1 = r["uuid"]
ok(api(RES, "ts_round", uuid=ST)[0] == 409, "um ciclo de cada vez")
cfg = json.loads(one("SELECT config_json FROM aiimg_ts_rounds WHERE uuid='%s'" % R1))
jt, jg = cfg["teachers"][0]["job"], cfg["teachers"][1]["job"]
blob = "".join(open(os.path.join(dd, f), encoding="utf-8").read() for dd, _, fs in os.walk(S3) if R1 in dd or jg in dd for f in fs)
ok(blob.count(POOL[0]) >= 2 and not any(x in blob for x in TEST + SH[16:24]), "nenhum professor recebe imagens de teste ou fora do treino")
ok(cfg["teachers"][0]["seen_val"] == 0 and get()["rounds"][0]["status"] == "predicting", "a aguardar os professores")
rc, log, _ = work(jt)
ok(rc == 0, "o professor treinado prevê (plugin real)", log[-600:])
raw(do="ts_sync")
ok(get()["rounds"][0]["status"] == "predicting", "espera por todos os professores")
an = lambda c, b, s_: {"type": "bbox", "class": {"id": c}, "bbox": {"x": b[0], "y": b[1], "w": b[2] - b[0], "h": b[3] - b[1]}, "confidence": s_}
gp = []
for x in POOL + VAL:   # o segundo professor vê os cachos, mas falha as folhas da imagem 7
    q = json.loads(IMG[x])
    gp.append({"sha256": x, "width": 100, "height": 100, "annotations": [an({"cacho": 7, "folha": 2}[z["class"]], z["box"], z["score"]) for z in q["objects"] if not (z["class"] == "folha" and q["n"] == 7)]})
w("%s/ai-derived/grounding/batches/%s/out/proposals-00000.jsonl" % (S3, jg), "".join(json.dumps(x) + "\n" for x in gp))
sql("UPDATE jobs SET status='completed', run_id='g1' WHERE uuid='%s'" % jg)
raw(do="ts_sync")
g = get()["rounds"][0]
ok(g["status"] == "fusing" and spec_of(g["job_uuid"])["type"] == "pkactive.pseudo" and [i["name"] for i in spec_of(g["job_uuid"])["inputs"]] == ["pedido", "p0", "p1"], "com todas as previsões, calcula o consenso", g["error"])
rc, log, _ = work(g["job_uuid"])
ok(rc == 0, "consenso (plugin real)", log[-800:])
g = get()["rounds"][0]
z = g["result"]
ok(g["status"] == "ready" and z["images"] == {"auto": 6, "review": 3, "empty": 1, "missing": 0}, "6 aceites, 3 com dúvidas, 1 sem detecções", (g["status"], g["error"], z and z["images"]))
ok(z["teachers"][0]["metrics"]["total"]["ap50"] == 1 and z["consensus"]["total"]["recall"] == 1 and z["pairs"][0]["agreement"] > .9, "professores comparados na validação", (z["teachers"], z["pairs"]))
st = {r["sha256"]: r["state"] for r in sql("SELECT sha256, state FROM aiimg_ts_items")}
ok(st[SH[7]] == "review" and st[SH[12]] == st[SH[13]] == "review" and st[SH[14]] == "empty", "em revisão: o objecto pouco nítido e aquele em que os professores discordam", st)
ok(one("SELECT COUNT(*) FROM aiimg_annotations WHERE origin='model'") == 0, "os pseudo-labels aceites não passam a anotações")
c, r = api(VIEW, "ts_items", {"uuid": R1, "state": "review"})
ok(c == 200 and r["total"] == 3 and all(any(l["state"] == "doubt" for l in i["labels"]) for i in r["items"]) and api(OUT, "ts_items", {"uuid": R1})[0] in (403, 404), "ver o que cada imagem propõe", r)

# ── revisão humana ──
ok(api(ANN, "ts_review", uuid=R1)[0] == 403, "quem não pode rever não cria tarefas de revisão")
c, r = api(RES, "ts_review", uuid=R1, limit=2, assignees=[ANN])
ok(c == 200 and r["images"] == 2, "tarefa de revisão com as mais incertas", (c, r))
RV = [x["sha256"] for x in sql("SELECT sha256 FROM aiimg_wf_items WHERE task_id=%d ORDER BY pos" % r["task_id"])]
an_ = sql("SELECT status, category, origin, model_name, uid, image_sha256, confidence FROM aiimg_annotations WHERE origin='model'")
ok(len(an_) == r["proposals"] >= 4 and all(a["category"] == "proposal" and a["status"] == "pending" and a["model_name"] == "teacher-consensus" and a["image_sha256"] in RV for a in an_), "entram como propostas por validar, com a proveniência", an_)
c, r2 = api(RES, "ts_review", uuid=R1)
ok(c == 200 and r2["images"] == 1 and api(RES, "ts_review", uuid=R1)[0] == 409, "a mesma imagem não vai para duas tarefas", (c, r2))

# ── estudante com pseudo-labels ──
put(SH[8], [("tarde", 7, [20, 20, 40, 40])])   # sem cobertura declarada nesta versão, conta como verificada (assume_complete): deixa de receber pseudo-labels
tr = lambda **k: api(RES, "ts_train", **dict(dict(uuid=ST, round=R1, params=par, accept_license=True, name="Estudante", model_id="estudante"), **k))
c, r = tr()
ok(c == 200 and r["sources"] == {"human": 7, "pseudo": 5, "human_boxes": 10, "pseudo_boxes": 8}, "treino com anotações humanas e pseudo-labels, contados à parte", (c, r))
U1 = r["uuid"]
its = lines("ai-experiments/training/%s/request/items.jsonl" % U1)
sp = rd("ai-experiments/training/%s/request/spec.json" % U1)
psr = [i for i in its if i.get("source") == "pseudo"]
ok({i["sha256"] for i in psr} == {SH[i] for i in (6, 9, 10, 11, 15)} and all(a["source"] == "pseudo" and a["conf"] >= .6 for i in psr for a in i["anns"]) and all("source" not in i for i in its if i["split"] == "val"), "só imagens aceites, com a origem de cada caixa; a validação é só humana", psr)
ok(sp["format"] == "pktrain/1" and "distill" not in sp and not any(i["name"] == "professor" for i in spec_of(r["job_uuid"])["inputs"]), "pseudo-labeling não leva professor para o treino")
g1 = finish(U1)
mf = json.loads(one("SELECT manifest FROM aiimg_mr_versions WHERE model_id='estudante'"))
ok("pseudo-labels" in mf["description"] and g1["study"]["round"] == 1 and "distilled" not in open("%s/ai-models/models/estudante/1.0/model.pt" % S3).read(), "o modelo registado diz que treinou com pseudo-labels", mf["description"])

# ── destilação ──
K = {"model_id": "professor", "model_version": "1.0", "method": "features"}
for d, k, why in (("método impossível em YOLO", dict(K, method="logits"), "métodos"), ("peso absurdo", dict(K, weight=1e9), "weight"), ("Grounding DINO", dict(K, model_id=GD["model_id"], model_version=GD["model_version"]), "vocabulário aberto"), ("modelo desconhecido", dict(K, model_id="nada"), "professor")):
    c, r = tr(distill=k, model_id="kd")
    ok(c == 422 and why in str(r), "destilação recusada: " + d, (c, r))
ok(tr(distill=K, classes=[7], model_id="kd")[0] == 422, "destilação recusada: outras classes")
c, r = tr(distill=K, round=None, name="Destilado", model_id="kd")
ok(c == 200 and r["sources"]["pseudo"] == 0, "destilação sem pseudo-labels: duas técnicas independentes", (c, r))
U2 = r["uuid"]
sp = rd("ai-experiments/training/%s/request/spec.json" % U2)
ok(sp["format"] == "pktrain/2" and sp["distill"]["method"] == "features" and sp["distill"]["weight"] == 6 and any(i["name"] == "professor" and i["ref"] == "ai-models/models/professor/1.0/" for i in spec_of(r["job_uuid"])["inputs"]), "o professor vai para o treino, num formato que os pacotes antigos recusam", sp.get("distill"))
rc, log, _ = work(r["job_uuid"], lambda d: open(d + "/professor/model.pt", "a").write(" "))
ok(rc != 0 and "não corresponde ao aprovado" in log, "ficheiro do professor alterado: o treino recusa", log[-300:])
api(RES, "tr_get", {"uuid": U2})
c, r = api(RES, "tr_resume", uuid=U2, restart=True)
ok(c == 200, "recomeçar mantém o professor", r)
g2 = finish(U2)
ok('"distilled": "features"' in open("%s/ai-models/models/kd/1.0/model.pt" % S3).read() and g2["distill"]["teacher"]["id"] == "professor" and "destillation" not in str(g2), "o treino usou o professor e regista-o")

# ── ciclo 2: o estudante passa a professor, com precisão pedida ──
c, r = api(RES, "ts_round", uuid=ST, teachers=[{"model_id": "estudante", "model_version": "1.0"}], policy={"mode": "precision", "precision": .95, "assume_complete": True})
ok(c == 200 and r["number"] == 2 and r["images"]["pool"] == 9, "segundo ciclo, com o estudante como professor", (c, r))
raw(do="ts_sync")
rc, log, _ = work(json.loads(one("SELECT config_json FROM aiimg_ts_rounds WHERE uuid='%s'" % r["uuid"]))["teachers"][0]["job"])
raw(do="ts_sync")
g = get()["rounds"][0]
rc, log, _ = work(g["job_uuid"])
g = get()["rounds"][0]
cl = {x["name"]: x for x in g["result"]["classes"]} if g["result"] else {}
ok(g["status"] == "ready" and cl["cacho"]["threshold"] == .9 and cl["cacho"]["precision"] == 1 and cl["folha"]["threshold"] is None and cl["folha"]["accept"] == 0, "limiar por classe a partir da validação; a folha (4 exemplos) não tem limiar e nada se aceita", (g["error"], cl))
x = get()
ok([q["round"] for q in x["trainings"]] == [1, None] and len({q["truth"] for q in x["trainings"]}) == 1 and x["can"]["round"], "histórico do estudo: ciclos e estudantes com a mesma referência", [(q["round"], q["truth"]) for q in x["trainings"]])
c, r = api(RES, "ts_round", uuid=ST)
ok(c == 200 and api(RES, "ts_cancel", uuid=ST)[0] == 200 and get()["rounds"][0]["status"] == "cancelled" and one("SELECT COUNT(*) FROM jobs WHERE status='queued' AND spec LIKE '%%predict%%'") == 0, "cancelar um ciclo cancela as tarefas dos professores", r)
c, r = api(RES, "ts_round", uuid=ST)
sql("UPDATE jobs SET status='failed', error='sem memória' WHERE status='queued' AND spec LIKE '%predict%'")
ok("sem memória" in (get()["rounds"][0]["error"] or ""), "professor que falha: o ciclo diz porquê")

# ── exportar ──
ok(api(RES, "ts_export", uuid=U1, variants=["tflite"])[0] == 422 and api(VIEW, "ts_export", uuid=U1, variants=["onnx"])[0] == 403 and api(OWNER, "ts_export", uuid=U1, variants=["onnx"])[0] == 403, "variante desconhecida, sem permissão, ou rascunho de outra pessoa: recusado")
c, r = api(RES, "ts_export", uuid=U1, variants=["onnx", "onnx-int8", "ncnn"], server_id=1)
ok(c == 200 and api(RES, "ts_export", uuid=U1, variants=["onnx"], server_id=2)[0] == 409, "exportação lançada; num servidor sem o pacote é recusada", (c, r))
E1 = r["uuid"]
cal = {i["sha256"] for i in lines("ai-experiments/exports/%s/request/items.jsonl" % E1)}
ok(cal and cal <= set(SH[:16]) and not cal & set(VAL + TEST), "calibração só com imagens de treino")
rc, log, run = work(r["job_uuid"])
ok(rc == 0, "exportação (plugin real)", log[-600:])
m = api(VIEW, "ts_exports", {"version_id": V})[1]["models"]
e = next(x for x in m if x["uuid"] == U1)["exports"][0]
v = {x["id"]: x for x in e["result"]["variants"]} if e["result"] else {}
ok(e["status"] == "ready" and "error" in v["ncnn"] and v["onnx"]["parity"]["common"] == v["onnx"]["parity"]["reference"] > 0 and v["onnx-int8"]["parity"]["common"] <= v["onnx"]["parity"]["common"], "uma variante que falha não perde as outras; compara-se com o original", (e["error"], v))
c, f = raw(do="ts_file", uid=VIEW, get={"uuid": E1, "variant": "onnx"})
with zipfile.ZipFile(os.path.join(S3, f["bucket"], f["key"])) as zf:
    ok(sorted(n.split("/")[1] for n in zf.namelist()) == ["LEIA-ME.txt", "edge.json", "edge_run.py", "model.onnx"] and f["filename"] == "estudante-1.0-onnx.zip", "pacote para o dispositivo: modelo, configuração, exemplo e instruções", zf.namelist())
ok(raw(do="ts_file", uid=OUT, get={"uuid": E1, "variant": "onnx"})[0] in (403, 404) and raw(do="ts_file", uid=RES, get={"uuid": E1, "variant": "ncnn"})[0] == 404 and raw(do="ts_file", uid=RES, get={"uuid": E1, "variant": "../x"})[0] == 404, "descarregar: só quem vê o projecto e só variantes que existem")

# ── medir no Raspberry Pi ──
ok(api(RES, "ts_measure", uuid=E1, variant="ncnn", server_id=2)[0] == 409 and api(RES, "ts_measure", uuid=E1, variant="onnx")[0] == 422 and api(RES, "ts_measure", uuid=E1, variant="onnx", server_id=1)[0] == 409, "medir: variante exportada, dispositivo escolhido e com o pacote pkedge")
for var in ("onnx", "onnx-int8"):
    c, r = api(RES, "ts_measure", uuid=E1, variant=var, server_id=2)
    ok(c == 200 and r["images"] == 8, "medição de %s lançada" % var, (c, r))
    q = open("%s/ai-datasets/exports/%s/measures/%s/images.jsonl" % (S3, E1, r["uuid"])).read()
    ok(not any(x in q for x in TEST), "não usa o teste")
    rc, log, _ = work(r["uuid"])
    ok(rc == 0, "medição (plugin real)", log[-600:])
c, r = api(RES, "ts_measure", uuid=E1, variant="onnx", server_id=2, full=False, images=5, threads=1)
rc, log, _ = work(r["uuid"], lambda d: open(d + "/modelo/model.onnx", "a").write(" "))
ok(rc != 0 and "não é o ficheiro exportado" in log, "ficheiro trocado: não se mede", log[-300:])
c, r = api(RES, "ts_measure", uuid=E1, variant="onnx", server_id=2, full=False, images=5, threads=1)
work(r["uuid"])
c, r = api(VIEW, "ts_compare", {"version_id": V})
q = {x["variant"]: x for x in r["rows"]}
ok(c == 200 and len(r["groups"]) == 1 and set(q) == {"onnx", "onnx-int8"} and q["onnx"]["ms"] > q["onnx-int8"]["ms"] and q["onnx"]["ap"] == q["onnx"]["ref_ap"] and q["onnx"]["rss"] > 0 and q["onnx"]["size"] > 0, "comparação: precisão, latência, memória e dimensão medidas no dispositivo", r)
ok(len(r["partial"]) == 1 and r["partial"][0]["ap"] is None, "uma medição só de latência fica à parte: não tem precisão")
c, r = api(VIEW, "ts_compare", {"version_id": V, "ms": "15"})
ok(r["rows"][r["best"]]["variant"] == "onnx-int8", "com um limite de latência escolhe a variante que cabe", r)
ok(api(OUT, "ts_compare", {"version_id": V})[0] in (403, 404), "de fora do projecto não se compara")
ok(api(RES, "ts_cancel", uuid=ST)[0] == 409 and api(RES, "ts_close", uuid=ST)[0] == 200 and api(RES, "ts_round", uuid=ST)[0] == 409 and tr()[0] == 409, "estudo fechado: nem ciclos nem treinos novos")

php.stdin.close()
print("\n%d falha(s): %s" % (len(FAILS), FAILS) if FAILS else "\nTUDO OK")
sys.exit(1 if FAILS else 0)
