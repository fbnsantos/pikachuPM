#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Training Manager: métricas e checkpoints dos pacotes pkyolo/pkrtdetr (contas feitas à mão) e o circuito completo com o PK real (SQLite), o runner real do agente e os plugins
reais com um backend de testes no lugar do Ultralytics/transformers. O que mais importa: o conjunto de teste nunca chega ao treino, só entram imagens verificadas, um treino
interrompido continua noutro servidor com o mesmo resultado, e um ficheiro plantado por outra pessoa nunca é carregado.
    python3 -I tests/aiimage/test_training.py"""
import hashlib
import json
import os
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
A = os.path.join(os.path.dirname(os.path.dirname(HERE)), "assets", "aiimage")
sys.dont_write_bytecode = True
os.environ["PYTHONDONTWRITEBYTECODE"] = "1"
PK = {"yolo": os.path.join(A, "packages", "pkyolo"), "libre": os.path.join(A, "packages", "pklibre"), "rtdetr": os.path.join(A, "packages", "pkrtdetr"), "h2detr": os.path.join(A, "packages", "pkh2detr")}
sys.path.insert(0, PK["yolo"])
import tr_core as core   # noqa: E402

T = tempfile.mkdtemp(prefix="pktrain-")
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
B1, B2 = [0, 0, 10, 10], [50, 50, 60, 60]

# ── pacotes ──
rb = lambda k, f: open(os.path.join(PK[k], f), "rb").read()
for f in ("tr_core.py", "tr_plugin.py", "tr_export.py", "adapters.py", "edge_run.py"):
    ok(len({rb(k, f) for k in PK}) == 1, "%s idêntico nos quatro pacotes de treino" % f)
ok(rb("rtdetr", "loop.py") == rb("h2detr", "loop.py"), "loop.py idêntico em pkrtdetr e pkh2detr")
for k, p in PK.items():
    src = open(os.path.join(p, "backend.py"), encoding="utf-8").read()
    ok("import tr_core" in src and "PK_TR_FAKE" not in src and os.path.isfile(os.path.join(p, "LICENSE_NOTICE.md")), "%s: independente e com a licença documentada" % k)
    ok({"epochs", "imgsz", "batch", "seed", "checkpoint_every"} <= set(json.load(open(os.path.join(p, "package.json"), encoding="utf-8"))["plugins"]["train"]["params"]), "%s: hiperparâmetros comuns" % k)

# ── métricas ──
ok(near(core.ap101([(.9, 1), (.8, 0), (.7, 1)], 2), (51 + 50 * 2 / 3) / 101), "AP interpolada em 101 pontos")
tr = [{"sha256": "a", "known": [1, 2], "anns": [{"class": 1, "box": B1}]}, {"sha256": "b", "known": [1], "anns": [{"class": 1, "box": B2}]}]
m = core.evaluate(tr, {"a": [(1, B1, .9), (2, B2, .9)], "b": [(2, B1, .95), (1, B1, .6)]}, [1, 2], .5)
ok(m["classes"]["1"]["tp"] == 1 and m["classes"]["1"]["fp"] == 1 and m["classes"]["1"]["fn"] == 1 and m["classes"]["2"]["fp"] == 1 and m["conf_from"] == "given", "classe não verificada numa imagem não conta como erro", m)
m = core.evaluate(tr, {"a": [(1, B1, .8), (1, B1, .7)], "b": [(1, B2, .4), (1, B1, .3)]}, [1])
ok(m["conf"] == .4 and m["total"]["recall"] == 1 and near(m["total"]["f1"], .8) and m["conf_from"] == "best_f1", "limiar com o melhor F1; detecção repetida do mesmo objecto é erro", m)
m = core.evaluate([tr[0]], {"a": [(1, [0, 0, 10, 8], .9)]}, [1], .5)
ok(m["total"]["ap50"] == 1 and near(m["total"]["ap"], .7), "mAP50-95: IoU 0,8 conta em 7 dos 10 limiares", m)
ok(core.best_conf([(.5, 1), (.5, 0), (.5, 0)], 1) == .5, "confianças empatadas não se separam")
ok(core.clip_box([-5, -5, 10, 10], 8, 100) == [0, 0, 8, 10] and core.clip_box([9, 0, 20, 5], 9.5, 100) is None, "caixas cortadas à imagem")
rows = [{"sha256": "x", "split": "test", "anns": []}]
try:
    core.image_items(rows, T, [{"id": 1, "index": 0}], lambda p: (1, 1))
    ok(False, "o plugin recusa imagens de teste")
except core.TrainError as e:
    ok("test" in str(e), "o plugin recusa imagens de teste no pedido de treino")

# checkpoints
d = os.path.join(T, "ck")
w(d + "/last.pt", "pesos")
meta = {"format": core.CKPT, "request_sha": "r", "framework": "yolo", "epoch": 3, "files": {"last.pt": core.sha256(d + "/last.pt")}}
w(d + "/meta.json", meta)
ok(core.valid_checkpoint(d, "r", "yolo") and not core.valid_checkpoint(d, "outro", "yolo") and not core.valid_checkpoint(d, "r", "rtdetr"), "checkpoint só serve ao mesmo pedido e implementação")
w(d + "/last.pt", "pesoS")
ok(not core.valid_checkpoint(d, "r", "yolo"), "checkpoint alterado recusado")
w(d + "/meta.json", dict(meta, files={"../last.pt": "x"}))
ok(not core.valid_checkpoint(d, "r", "yolo"), "nome com .. recusado")

# recorte e espelho do RT-DETR (sem torch)
import importlib.util   # noqa: E402
sys.path.append(PK["rtdetr"])   # loop.py; tr_core continua a ser o do pkyolo
sp_ = importlib.util.spec_from_file_location("rtb", os.path.join(PK["rtdetr"], "backend.py"))
rtb = importlib.util.module_from_spec(sp_)
sp_.loader.exec_module(rtb)
try:
    from PIL import Image
    import random
    p0 = {"crop": 0, "fliplr": 1, "flipud": 0, "color": 0}
    im = Image.new("RGB", (100, 80))
    for x in range(10, 30):
        for y in range(20, 30):
            im.putpixel((x, y), (255, 0, 0))
    i2, a2 = rtb.augment(im, [(0, [10, 20, 30, 30])], p0, random.Random(1))
    ok(a2 == [(0, [70, 20, 90, 30])] and i2.getpixel((75, 25)) == (255, 0, 0) and i2.getpixel((15, 25)) == (0, 0, 0), "espelho: a caixa acompanha a imagem", a2)
    i2, a2 = rtb.augment(im, [(0, [10, 20, 30, 30])], dict(p0, fliplr=0, flipud=1), random.Random(1))
    ok(a2 == [(0, [10, 50, 30, 60])] and i2.getpixel((15, 55)) == (255, 0, 0), "espelho vertical", a2)
    good = n = 0
    for s in range(200):
        i2, a2 = rtb.augment(im, [(0, [10, 20, 30, 30])], dict(p0, crop=1, fliplr=0), random.Random(s))
        for _, b in a2:
            n += 1
            good += i2.getpixel((int((b[0] + b[2]) / 2), int((b[1] + b[3]) / 2))) == (255, 0, 0) and b[2] <= i2.width and b[3] <= i2.height
    ok(good == n > 150, "recorte: a caixa continua em cima do objecto", (good, n))
except ImportError:
    print("     (Pillow não instalado: aumentos do RT-DETR não testados)")
ok(rtb.ema_decay(1) < .001 and rtb.ema_decay(20000) > .999, "EMA: arranque gradual")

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
sync = lambda: raw(do="tr_sync")
OWNER, RES, ANN, VIEW, OUT = 2, 4, 5, 6, 7
P = api(OWNER, "project_save", name="Vinhas")[1]["id"]
P2 = api(OUT, "project_save", name="Outro")[1]["id"]
for u, r in ((RES, "researcher"), (ANN, "annotator"), (VIEW, "viewer")):
    api(OWNER, "project_member", id=P, user_id=u, role=r)
IMG = {}
for i in range(40):
    b = json.dumps({"w": 100, "h": 100, "n": i, "objects": [{"box": B1, "class": "cacho", "score": .9}] + ([{"box": B2, "class": "folha", "score": .6}] if i % 2 else []) + [{"box": [80, 80, 99, 99], "class": "cacho", "score": .2}]}).encode()
    s = hashlib.sha256(b).hexdigest()
    IMG[s] = b
    k = "sha256/%s/%s/%s" % (s[:2], s[2:4], s)
    sql("INSERT INTO aiimg_store_objects (bucket, okey, key_hash, sha256, size, name) VALUES ('ai-raw','%s','%s','%s',%d,'voo/%02d.jpg')" % (k, hashlib.sha256(k.encode()).hexdigest(), s, len(b), i))
SH = list(IMG)
C = api(RES, "collection_save", project_id=P, name="Voo", modality="rgb")[1]["id"]
api(RES, "collection_import", id=C, mode="store", prefix="voo/")
DS = api(RES, "dataset_save", project_id=P, name="Uvas do Douro", ontology={"classes": [{"id": 7, "name": "cacho"}, {"id": 2, "name": "folha"}, {"id": 3, "name": "praga"}]})[1]["id"]
V = one("SELECT id FROM aiimg_ds_versions WHERE dataset_id=%d" % DS)
IID = {r["sha256"]: r["id"] for r in sql("SELECT id, sha256 FROM aiimg_items")}
TRAIN, NONE, VAL, TEST = SH[:16], SH[16:24], SH[24:32], SH[32:]
for sp, xs in (("train", TRAIN), ("none", NONE), ("val", VAL), ("test", TEST)):
    c, r = api(RES, "ds_members_add", version_id=V, split=sp, filter={"collection_id": C, "item_ids": [IID[s] for s in xs]})
    assert c == 200, r


def put(sha, anns, uid=ANN, origin="human"):
    doc = {"format": "pk-aiimage-annotation", "schema_version": "1.0", "image": {"sha256": sha, "width": 100, "height": 100}, "annotations": [
        dict({"id": u, "image": sha, "type": "bbox", "class": {"id": c}, "origin": origin, "bbox": {"x": b[0], "y": b[1], "w": b[2] - b[0], "h": b[3] - b[1]}}, **(x or {})) for u, c, b, x in anns]}
    c, r = api(uid, "an_put", dataset_id=DS, document=doc)
    assert c == 200, r


for n, s in enumerate(SH):
    if s in NONE or s == TRAIN[15] or s == VAL[7]:
        continue
    put(s, [("h%d" % n, 7, B1, None)] + ([("f%d" % n, 2, B2, None)] if n % 2 else []))
put(TRAIN[14], [("p1", 2, B1, {"model": {"name": "x", "version": "1"}, "confidence": .9})], origin="model")   # proposta por validar: não treina

MF = {}
for fw, f in (("yolo", "yolo11n"), ("libre", "yolox-nano"), ("rtdetr", "rtdetr-r50vd"), ("h2detr", "h2-detr-s")):
    m = json.load(open(os.path.join(PK[fw], "models", f + ".json"), encoding="utf-8"))
    for x in m["weights"]:
        b = json.dumps({"base": x["name"]}).encode()
        x.update(sha256=hashlib.sha256(b).hexdigest(), size=len(b))
        w("%s/%s" % (S3, x["ref"]), b)
    MF[fw] = m
    c, r = raw(do="model", manifest=m)
    ok(c == 200 and not r["errors"], "manifesto do modelo base %s válido" % f, r)
bad = []
for fw, p in PK.items():   # todos os manifestos do catálogo: válidos, com o pacote e a receita que dizem
    for f in sorted(os.listdir(os.path.join(p, "models"))):
        m = json.load(open(os.path.join(p, "models", f), encoding="utf-8"))
        for x in m["weights"]:
            x.update(sha256="b" * 64, size=1)
        c, r = raw(do="model", manifest=dict(m, id="cat-" + m["id"], weights=[dict(x, ref=x["ref"].replace("/%s/" % m["id"], "/cat-%s/" % m["id"])) for x in m["weights"]]), status="draft")
        rec = json.load(open(os.path.join(A, "recipes", m["dependencies"]["recipe"] + ".json"), encoding="utf-8"))
        if c != 200 or r["errors"] or m["id"] + ".json" != f or m["entry"]["package"] != os.path.basename(p) or m["params"]["properties"]["imgsz"]["default"] % 32 or rec["privileged"] or (fw == "libre") != (m["runtime"]["venv"]["name"] == "pk-libre"):
            bad.append((f, r))
ok(not bad, "todos os modelos base do catálogo têm manifesto válido, pacote, ambiente e receita certos", bad)
raw(do="model", manifest=dict(MF["yolo"], id="yolo-rascunho"), status="draft")
rt = {"plugins": [{"id": "pkyolo.train", "kind": "train", "resources": {"gpus": 1, "vram_mb": 8192}}, {"id": "pkyolo.evaluate"}]}
sql("INSERT INTO aiimg_servers (id, name, owner_id, token_hash, runtime_json) VALUES (1,'gpu',%d,'h','%s'), (2,'gpu2',%d,'h','{}'), (3,'da-dona',%d,'h','%s')" % (RES, json.dumps(rt), RES, OWNER, json.dumps(rt)))
BY = {"id": "yolo11n", "version": "1.0"}
par = {"epochs": 6, "checkpoint_every": 2, "seed": 11}
new = lambda uid=RES, **k: api(uid, "tr_create", **dict(dict(version_id=V, framework="yolo", base=BY, params=par, classes=[7, 2], accept_license=True, assume_complete=True), **k))

# ── opções e recusas ──
c, o = api(RES, "tr_options", {"version_id": V})
im = {k: (v["verified"], v["assumed"], v["total"]) for k, v in o["images"].items() if k != "excluded"}
ok(c == 200 and im == {"train": (0, 15, 16), "val": (0, 7, 8), "test": (0, 8, 8)} and o["selected"] == [7, 2], "imagens por verificar não contam sem declaração; a que ninguém anotou nunca conta", (im, o["selected"]))
ok({x["name"]: (x["train"], x["val"]) for x in o["classes"]} == {"cacho": (15, 7), "folha": (7, 3), "praga": (0, 0)} and "test" not in o["classes"][0], "contagens por classe sem revelar o teste", o["classes"])
ok([s["id"] for s in o["servers"]] == [1, 2] and o["servers"][0]["missing"] == {"yolo": None, "libre": "sem o pacote pklibre", "rtdetr": "sem o pacote pkrtdetr", "h2detr": "sem o pacote pkh2detr"}, "só os servidores da pessoa, com o que lhes falta", o["servers"])
ok([b["id"] for f in o["frameworks"] for b in f["bases"]] == ["yolo11n", "yolox-nano", "rtdetr-r50vd", "h2-detr-s"] and o["frameworks"][0]["license"]["spdx"] == "AGPL-3.0", "só modelos base aprovados, com a licença da implementação")
c, r = new()
ok(c == 422 and "publicada" in r, "versão em trabalho: não se treina", r)
c, r = api(OWNER, "ds_publish", version_id=V)
if c != 200:
    sql("UPDATE aiimg_ds_versions SET status='published', manifest_sha256='%s' WHERE id=%d" % ("c" * 64, V))
for t, k, code, why in (("sem aceitar a licença", {"accept_license": False}, 422, "licença"), ("licença «1»", {"accept_license": 1}, 422, "licença"), ("implementação desconhecida", {"framework": "detectron"}, 422, "framework"),
                        ("modelo base por aprovar", {"base": {"id": "yolo-rascunho", "version": "1.0"}}, 422, "aprovado"), ("modelo base de outra implementação", {"base": {"id": "rtdetr-r50vd", "version": "1.0"}}, 422, "aprovado"),
                        ("hiperparâmetro inventado", {"params": {"cmd": "rm"}}, 422, "desconhecido"), ("épocas a mais", {"params": {"epochs": 99999}}, 422, "epochs"), ("tipo errado", {"params": {"epochs": "6"}}, 422, "número"), ("booleano errado", {"params": {"amp": 1}}, 422, "sim ou não"),
                        ("tamanho que não é múltiplo de 32", {"params": {"imgsz": 650}}, 422, "múltiplo"), ("classe fora da ontologia", {"classes": [7, 99]}, 422, "ontologia"), ("sem classes", {"classes": []}, 422, "classe"),
                        ("classe sem objectos no treino", {"classes": [7, 3]}, 422, "praga"), ("imagens sem cobertura e sem declaração", {"assume_complete": False}, 422, "verificadas"),
                        ("servidor de outra pessoa", {"server_id": 3}, 404, "teus"), ("servidor sem o pacote", {"server_id": 2}, 409, "pkyolo"), ("modelo que não é deste projecto", {"model_id": "yolo11n"}, 409, "outro identificador"), ("identificador com barras", {"model_id": "../x"}, 422, "model_id")):
    c, r = new(**k)
    ok(c == code and why in str(r), "recusado: " + t, (c, r))
ok([new(u)[0] for u in (ANN, VIEW)] == [403, 403] and new(OUT)[0] in (403, 404) and api(OUT, "tr_list", {"version_id": V})[0] in (403, 404), "sem permissão para executar, ou de fora do projecto: recusado")
ok(one("SELECT COUNT(*) FROM jobs") == 0 and one("SELECT COUNT(*) FROM aiimg_tr_runs") == 0, "nenhuma recusa deixou tarefas ou treinos")

# ── servidor de treino: o runner real, com o MinIO numa pasta ──
STUB = os.path.join(T, "agente")
w(STUB + "/pkagent_objstore.py", '''import os, shutil, json
class Client:
    def __init__(self, run_id=None): self.run_id = run_id
def upload(cl, path, bucket, key=None, name=None, cache=True):
    if os.environ.get("PK_UP_FAIL"): raise RuntimeError("PK inacessível")
    d = os.path.join(%r, bucket, key)
    assert not os.path.exists(d), key
    os.makedirs(os.path.dirname(d), exist_ok=True); shutil.copyfile(path, d)
''' % S3)


def index(uid):
    have = {r["okey"] for r in sql("SELECT okey FROM aiimg_store_objects WHERE bucket='ai-experiments'")}
    root = os.path.join(S3, "ai-experiments")
    for dd, _, fs in os.walk(root):
        for f in fs:
            k = os.path.relpath(os.path.join(dd, f), root)
            if k not in have:
                p = os.path.join(dd, f)
                sql("INSERT INTO aiimg_store_objects VALUES ('ai-experiments','%s','%s','%s',%d,'%s',%d)" % (k, hashlib.sha256(k.encode()).hexdigest(), core.sha256(p), os.path.getsize(p), f, uid))


N = [0]


def work(job, resume=None, env=None, status=None, touch=None):
    """Faz de agente: prepara as entradas, corre o plugin real e envia as saídas se terminar bem. → (código, pasta de trabalho, registo)"""
    N[0] += 1
    run, spec = "run%d" % N[0], json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % job))
    pkg, fn = spec["type"].split(".")
    meta = json.load(open(os.path.join(A, "packages", pkg, "package.json"), encoding="utf-8"))["plugins"][fn]
    wd, used, ins = os.path.join(T, run), set(), []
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
                    s = json.loads(l)["sha256"]
                    w(dst + "/files/" + s, IMG[s])
        ins.append(dict(r, path="inputs/" + n))
    out = [dict(r, path="outputs/%d" % i) for i, r in enumerate(spec["outputs"])]
    if touch:
        touch(wd)
    params = {k: v.get("default") for k, v in meta["params"].items()}
    params.update(spec["params"])
    w(wd + "/spec.json", {"job_id": run, "uuid": job, "run_id": run, "plugin": spec["type"], "package": pkg, "package_version": "1.0.0", "module": meta["module"], "function": meta["function"], "package_dir": os.path.join(A, "packages", pkg), "params": params,
                          "workdir": wd, "result_path": wd + "/result.json", "data_dir": T, "inputs": ins, "outputs": out, "resume": resume, "agent_dir": STUB})
    sql("UPDATE jobs SET status='running', run_id='%s' WHERE uuid='%s'" % (run, job))
    p = subprocess.run([sys.executable, os.path.join(A, "pkagent_runner.py"), wd + "/spec.json"], capture_output=True, text=True, env=dict(os.environ, PK_TR_FAKE="1", **(env or {})))
    prog = [json.loads(l[14:]) for l in p.stdout.splitlines() if l.startswith("##pk-progress ")]
    uid = one("SELECT uid FROM jobs WHERE uuid='%s'" % job)
    if p.returncode == 0:
        for r in out:
            shutil.copytree(os.path.join(wd, r["path"]), os.path.join(S3, r["ref"].replace("{run_id}", run)), dirs_exist_ok=True)
    index(uid)
    sql("UPDATE jobs SET status='%s', error=%s, progress='%s' WHERE uuid='%s'" % (status or ("completed" if p.returncode == 0 else "failed"), "NULL" if p.returncode == 0 else "'saiu com %d'" % p.returncode, json.dumps(prog[-2] if len(prog) > 1 else {}).replace("'", ""), job))
    return p.returncode, wd, p.stdout + p.stderr, run


get = lambda u, uid=RES: api(uid, "tr_get", {"uuid": u})[1]
rd = lambda p: json.load(open(os.path.join(S3, p), encoding="utf-8"))

# ── treino inteiro ──
c, r = new(name="Cachos", server_id=1)
ok(c == 200 and r["images"] == {"train": 15, "val": 7, "test": 8} and r["boxes"] == 22 and r["model_id"] == "uvas-do-douro-yolo", "treino criado", (c, r))
U, J = r["uuid"], r["job_uuid"]
spec = json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % J))
ok(spec["type"] == "pkyolo.train" and spec["category"] == "training" and spec["requirements"] == {"gpus": 1} and spec["auto_recover"] and spec["server_id"] == 1 and spec["params"]["seed"] == 11 and spec["params"]["batch"] == 16, "tarefa: uma GPU, recuperação automática, parâmetros completos", spec)
req = "ai-experiments/training/%s/request" % U
its = [json.loads(l) for l in open("%s/%s/items.jsonl" % (S3, req))]
blob = open("%s/%s/items.jsonl" % (S3, req)).read() + open("%s/%s/spec.json" % (S3, req)).read() + open("%s/ai-datasets/training/%s/train-val.jsonl" % (S3, U)).read()
ok({i["sha256"] for i in its if i["split"] == "train"} == set(TRAIN[:15]) and not any(s in blob for s in TEST + NONE) and '"test"' not in blob, "o pedido de treino não traz nem uma imagem, anotação ou contagem do teste")
ok(not any(i.get("ref", "").find("eval-") >= 0 for i in spec["inputs"]) and all(a["class"] in (7, 2) for i in its for a in i["anns"]) and sum(len(i["anns"]) for i in its if i["sha256"] == TRAIN[14]) == 1, "propostas por validar não treinam")
sp = rd(req + "/spec.json")
ok(sp["classes"] == [{"index": 0, "id": 2, "name": "folha"}, {"index": 1, "id": 7, "name": "cacho"}] or [c["index"] for c in sp["classes"]] == [0, 1], "índices seguidos com a classe original ao lado", sp["classes"])
rc, wd, log, run = work(J)
ok(rc == 0, "o plugin real correu até ao fim", log[-600:])
out = "ai-experiments/training/%s/%s/out" % (U, run)
ok(sorted(os.listdir(os.path.join(S3, out))) == ["config.json", "environment.json", "metrics.jsonl", "model", "result.json", "train.log"], "configuração, ambiente, métricas, registo e modelo guardados", os.listdir(os.path.join(S3, out)))
res, tl = rd(out + "/result.json"), open(os.path.join(S3, out, "train.log")).read()
ok(res["seed"] == 11 and res["best_epoch"] == 6 and len(res["package"]["code_sha256"]) == 64 and res["environment"]["python"] and "semente 11" in tl and "##pk-progress" not in tl, "semente, versão do código e ambiente registados", res)
ck = sorted(x for x in os.listdir("%s/ai-experiments/training/%s/%s/checkpoints" % (S3, U, run)))
ok(ck == ["e00002", "e00004"], "checkpoints enviados durante o treino, a cada 2 épocas", ck)
g = get(U)
ok(g["training"]["status"] == "evaluating" and g["training"]["model"] == {"id": "uvas-do-douro-yolo", "version": "1.0", "status": "draft"} and [x["epoch"] for x in g["metrics"]] == [1, 2, 3, 4, 5, 6], "modelo registado como rascunho e métricas de todas as épocas", (g["training"]["status"], g["training"]["error"], g["training"]["model"]))
mf = json.loads(one("SELECT manifest FROM aiimg_mr_versions WHERE model_id='uvas-do-douro-yolo'"))
ok(mf["source"]["kind"] == "trained" and mf["source"]["ref"] == "pk-training:" + U and mf["license"]["spdx"] == "AGPL-3.0" and sorted(x["name"] for x in mf["weights"]) == ["classes.json", "model.pt"] and mf["entry"]["package"] == "pkyolo", "Model Registry: origem, licença e ficheiros", mf)
ok(all(core.sha256(os.path.join(S3, x["ref"])) == x["sha256"] for x in mf["weights"]), "pesos copiados para ai-models com o SHA-256 certo")
ok(api(RES, "mr_approve", model_id="uvas-do-douro-yolo", version="1.0")[0] == 403, "quem treina não aprova o modelo")
ej = [j for j in g["jobs"] if j["kind"] == "val"][0]["job_uuid"]
ok(not [j for j in g["jobs"] if j["kind"] == "test"], "o teste espera pela validação")
rc, _, log, _ = work(ej)
ok(rc == 0, "avaliação na validação", log[-500:])
g = get(U)
v = g["training"]["evals"]["val"]
ok(v and v["conf"] == .6 and v["conf_from"] == "best_f1" and v["images"] == 7 and v["total"]["precision"] == 1 and v["total"]["recall"] == 1, "a validação escolhe o limiar que separa os falsos positivos", v)
tj = [j for j in g["jobs"] if j["kind"] == "test"][0]["job_uuid"]
ts = json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % tj))
ok(ts["params"]["conf"] == v["conf"] and ts["type"] == "pkyolo.evaluate", "o teste usa o limiar da validação")
put(TEST[0], [("tardia", 2, [30, 30, 40, 40], None)])   # anotar o teste depois do início não muda a medida
work(tj)
g = get(U)
t = g["training"]["evals"]["test"]
ok(g["training"]["status"] == "done" and t["conf_from"] == "given" and t["images"] == 8 and t["total"]["gt"] == 12 and g["test_uses"] == 1, "teste medido com a referência congelada no início", (g["training"]["status"], t))
ok(api(RES, "tr_eval", uuid=U, split="test")[0] == 409 and api(RES, "tr_resume", uuid=U)[0] == 409, "o teste mede-se uma só vez; um treino concluído não se retoma")
ok(api(VIEW, "tr_get", {"uuid": U})[0] == 200 and get(U, VIEW)["can"] == {"cancel": False, "resume": False, "restart": False, "eval": False} and api(OUT, "tr_get", {"uuid": U})[0] in (403, 404), "quem só vê não tem acções; de fora não vê")
ok("semente 11" in api(VIEW, "tr_file", {"uuid": U, "key": run + "/out/train.log"})[1]["text"], "ler o registo guardado")
ok([api(RES, "tr_file", {"uuid": U, "key": k})[0] for k in ("../../x.json", run + "/out/model/model.pt", "../%s/request/spec.json" % U)] == [404, 404, 404], "só ficheiros de texto deste treino")

# ── interrupção e retoma noutro servidor ──
c, r = new(name="Interrompido")
U2, J2 = r["uuid"], r["job_uuid"]
rc, wd2, log, run2 = work(J2, env={"PK_TR_DIE": "5"})
g = get(U2)
ok(rc == 143 and g["training"]["status"] == "failed" and g["can"]["resume"] and [k["epoch"] for k in g["checkpoints"]] == [4, 2] and [m["epoch"] for m in g["metrics"]][:4] == [1, 2, 3, 4], "servidor caiu na época 5: há checkpoint da 4", (rc, g["training"], g["checkpoints"]))
ok(api(OWNER, "tr_resume", uuid=U2)[0] == 403, "só quem lançou retoma")
# outra pessoa com escrita no bucket planta um checkpoint «mais recente»
w("%s/ai-experiments/training/%s/%s/checkpoints/e00099/meta.json" % (S3, U2, "runx"), "{}")
index(OUT)
w("%s/ai-experiments/training/%s/%s/checkpoints/e00004/extra.pt" % (S3, U2, run2), "x")
index(OUT)
ok([k["epoch"] for k in get(U2)["checkpoints"]] == [2], "checkpoints com ficheiros de outra pessoa não se usam", get(U2)["checkpoints"])
c, r = api(RES, "tr_resume", uuid=U2)
ok(c == 200 and r["epoch"] == 2 and [m["epoch"] for m in get(U2)["metrics"]] == [1, 2], "retoma do último checkpoint de confiança", (c, r))
s2 = json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % r["job_uuid"]))
ok(s2["inputs"][-1]["name"] == "checkpoint" and s2["params"] == json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % J2))["params"], "mesmos hiperparâmetros e semente")
rc, _, log, run3 = work(r["job_uuid"])
r3 = rd("ai-experiments/training/%s/%s/out/result.json" % (U2, run3))
ok(rc == 0 and r3["resumed_from"] == 2 and r3["epochs"] == 6, "a tarefa continuou da época 2", (log[-400:], r3))
m1, m3 = rd(out + "/model/model.pt"), rd("ai-experiments/training/%s/%s/out/model/model.pt" % (U2, run3))
ok(m1 == m3, "retomar dá o mesmo modelo que treinar de seguida (mesma semente)", (m1, m3))
g = get(U2)
ok(g["training"]["model"]["version"] == "1.1" and [m["epoch"] for m in g["metrics"]] == [1, 2, 3, 4, 5, 6] and [j["attempt"] for j in g["jobs"] if j["kind"] == "train"] == [1, 2], "versão seguinte do mesmo modelo, com as duas tentativas registadas", g["training"])

# recuperação automática no mesmo servidor: a pasta de trabalho anterior tem a época mais recente
c, r = new(name="Recuperado", params=dict(par, checkpoint_every=0), eval_test=False)
rc, wd4, log, _ = work(r["job_uuid"], env={"PK_TR_DIE": "5"}, status="interrupted")
g = get(r["uuid"])
ok(rc == 143 and g["training"]["status"] == "training" and not g["checkpoints"] and not g["can"]["resume"], "interrompida: espera pela recuperação do Job Manager", g["training"])
rc, _, log, run5 = work(r["job_uuid"], resume={"run_id": "x", "workdir": wd4})
ok(rc == 0 and rd("ai-experiments/training/%s/%s/out/result.json" % (r["uuid"], run5))["resumed_from"] == 5, "o plugin continuou da época 5 a partir do disco", log[-400:])
g = get(r["uuid"])
work([j for j in g["jobs"] if j["kind"] == "val"][0]["job_uuid"])
g = get(r["uuid"])
ok(g["training"]["status"] == "done" and not g["training"]["evals"]["test"] and g["can"]["eval"], "sem pedir o teste, não se mede", g["training"]["status"])
ok(api(RES, "tr_eval", uuid=r["uuid"], split="test")[0] == 200, "mas pode medir-se depois")
work([j for j in get(r["uuid"])["jobs"] if j["kind"] == "test"][0]["job_uuid"])
g = get(r["uuid"])
ok(g["training"]["status"] == "done" and g["training"]["evals"]["test"]["total"]["gt"] == 13, "com a referência do início e uma só vez", g["training"]["evals"]["test"])

# MinIO em baixo a meio: o treino não morre
c, r = new(name="Sem rede", eval_test=False)
rc, _, log, _ = work(r["job_uuid"], env={"PK_UP_FAIL": "1"})
ok(rc == 0 and "não foi enviado" in log, "falha a enviar um checkpoint: avisa e continua", log[-300:])

# ficheiros trocados pelo caminho
for t, f, why in (("modelo base trocado", lambda d: w(d + "/inputs/base/yolo11n.pt", "outro"), "não corresponde ao aprovado"), ("anotações alteradas", lambda d: open(d + "/inputs/pedido/items.jsonl", "a").write("\n{}"), "não corresponde ao pedido"),
                  ("original em falta", lambda d: os.remove(d + "/inputs/imagens/files/" + TRAIN[0]), "não se conseguem ler")):
    c, r = new(name=t)
    rc, _, log, _ = work(r["job_uuid"], touch=f)
    ok(rc == 1 and why in log, t + ": o plugin pára", log[-300:])
    ok(get(r["uuid"])["training"]["status"] == "failed" and get(r["uuid"])["can"]["restart"] and not get(r["uuid"])["can"]["resume"], t + ": falha à vista, só recomeça do zero")

# resultado forjado
c, r = new(name="Forjado")
work(r["job_uuid"])
rn = one("SELECT run_id FROM jobs WHERE uuid='%s'" % r["job_uuid"])
p = "%s/ai-experiments/training/%s/%s/out/result.json" % (S3, r["uuid"], rn)
x = json.load(open(p))
x["files"][0]["sha256"] = "0" * 64
json.dump(x, open(p, "w"))
g = get(r["uuid"])
ok(g["training"]["status"] == "failed" and "origem" in g["training"]["error"] and not one("SELECT COUNT(*) FROM aiimg_mr_versions WHERE manifest LIKE '%%%s%%'" % r["uuid"]), "ficheiro que não corresponde ao resultado: nada se regista", g["training"]["error"])

# cancelar
c, r = new(name="Cancelar")
ok(api(ANN, "tr_cancel", uuid=r["uuid"])[0] == 403 and api(RES, "tr_cancel", uuid=r["uuid"])[0] == 200 and get(r["uuid"])["training"]["status"] == "cancelled" and one("SELECT status FROM jobs WHERE uuid='%s'" % r["job_uuid"]) == "cancelled", "cancelar pára a tarefa")
ok(api(RES, "tr_resume", uuid=r["uuid"])[0] == 409 and api(RES, "tr_resume", uuid=r["uuid"], restart=True)[0] == 200 and get(r["uuid"])["training"]["status"] == "training", "sem checkpoint não se retoma, mas recomeça-se")
api(RES, "tr_cancel", uuid=r["uuid"])

# o transformers verdadeiro não corre aqui: um falso, que falha no train() como o 5.27 offline se os kernels do hub estiverem ligados
FK = os.path.join(T, "falso")
w(os.path.join(FK, "scipy.py"), "")
w(os.path.join(FK, "torch.py"), "")
w(os.path.join(FK, "transformers.py"), """import os
class M:
    config = type("C", (), {"model_type": "rt_detr_v2"})
    def __init__(s): s.k = os.getenv("USE_HUB_KERNELS", "YES").lower() in ("true", "1", "y", "yes", "on")
    @classmethod
    def from_pretrained(c, *a, **k): return c()
    def train(s):
        if s.k and os.environ["HF_HUB_OFFLINE"] == "1": raise ValueError("kernels-community/activation is not available in the local cache")
AutoImageProcessor = AutoModelForObjectDetection = M
CONFIG_MAPPING = {}
""")
w(os.path.join(FK, "m", "config.json"), {"model_type": "rt_detr_v2"})
w(os.path.join(FK, "l", "config.json"), {"model_type": "lw_detr"})
HF = "import sys; sys.path[:0] = sys.argv[1:]; import backend; backend.Backend()._load(sys.argv[1] + '/%s', ['uva'])[0].train()"
q = subprocess.run([sys.executable, "-c", HF % "m", FK, PK["rtdetr"]], capture_output=True, text=True, env=dict(os.environ, USE_HUB_KERNELS="YES"))
ok(q.returncode == 0, "RT-DETR: os kernels do hub ficam desligados", q.stderr[-300:])
q = subprocess.run([sys.executable, "-c", HF % "l", FK, PK["rtdetr"]], capture_output=True, text=True, encoding="utf-8")
ok(q.returncode and "receita «lwdetr»" in q.stderr, "LW-DETR com um transformers antigo: diz que receita instalar", q.stderr[-300:])

# ── RT-DETR pelo contacto do agente, a partir do modelo base dele ──
c, r = new(framework="rtdetr", base={"id": "rtdetr-r50vd", "version": "1.0"}, params={"epochs": 2}, name="Transformador", classes=[7])
s5 = json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % r["job_uuid"]))
ok(c == 200 and s5["type"] == "pkrtdetr.train" and [i["name"] for i in s5["inputs"]].count("base") == 3, "RT-DETR: cada ficheiro do modelo base é uma entrada", (c, r))
rc, _, log, _ = work(r["job_uuid"])
ok(rc == 0, "pacote pkrtdetr correu sozinho", log[-400:])
for _ in range(6):   # há outros treinos em aberto à frente
    c, y = sync()
ok(c == 200 and one("SELECT status FROM aiimg_tr_runs WHERE uuid='%s'" % r["uuid"]) == "evaluating", "o contacto do agente basta para registar o modelo")
mf = json.loads(one("SELECT manifest FROM aiimg_mr_versions WHERE model_id='uvas-do-douro-rtdetr'"))
ok(mf["license"]["spdx"] == "Apache-2.0" and mf["entry"]["package"] == "pkrtdetr", "RT-DETR: licença herdada do modelo base", mf["license"])

# ── LibreYOLO (alternativa à Ultralytics) e H2-DETR (só uso não comercial) ──
for fw, lic, com, file in (("libre", "Apache-2.0", True, "model.pt"), ("h2detr", "LicenseRef-H2-DETR-NonCommercial", False, "model.safetensors")):
    c, r = new(framework=fw, base={"id": MF[fw]["id"], "version": "1.0"}, params={"epochs": 2, "imgsz": 416}, name=fw, classes=[7])
    ok(c == 200 and json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % r["job_uuid"]))["type"] == os.path.basename(PK[fw]) + ".train", "%s: tarefa do pacote certo" % fw, (c, r))
    rc, _, log, _ = work(r["job_uuid"])
    ok(rc == 0, "%s: o pacote correu sozinho" % fw, log[-400:])
    for _ in range(8):
        sync()
    mf = json.loads(one("SELECT manifest FROM aiimg_mr_versions WHERE model_id='uvas-do-douro-%s'" % fw) or "{}")
    ok(mf and (mf["license"]["spdx"], mf["license"]["commercial"]) == (lic, com) and file in [x["name"] for x in mf["weights"]] and mf["params"]["properties"]["imgsz"]["default"] == 416
       and mf["runtime"]["venv"]["name"] == MF[fw]["runtime"]["venv"]["name"], "%s: modelo registado com a licença, o ambiente e o tamanho de imagem certos" % fw, mf)

# o código do H2-DETR só corre se for exactamente o verificado
import zipfile   # noqa: E402
Z = os.path.join(T, "h2")
os.makedirs(Z)
tryh2 = lambda: subprocess.run([sys.executable, "-c", "import sys; sys.path.insert(0, sys.argv[1]); import backend; backend.engine(sys.argv[2])", PK["h2detr"], Z], capture_output=True, text=True, encoding="utf-8")
q = tryh2()
ok(q.returncode and "falta o código oficial" in q.stderr, "H2-DETR sem o .zip: diz o que falta", q.stderr[-300:])
with zipfile.ZipFile(os.path.join(Z, "x.zip"), "w") as z:
    z.writestr("a/LICENSE.md", "x")
    z.writestr("a/engine/__init__.py", "open(%r, 'w')" % os.path.join(T, "corri"))
q = tryh2()
ok(q.returncode and "não é o da versão verificada" in q.stderr and not os.path.exists(os.path.join(T, "corri")), "H2-DETR com código alterado: recusado antes de correr", q.stderr[-300:])

# LibreYOLO: nas épocas finais a média móvel não congela o modelo
sp_ = importlib.util.spec_from_file_location("lib", os.path.join(PK["libre"], "backend.py"))
lib = importlib.util.module_from_spec(sp_)
sp_.loader.exec_module(lib)
ok(lib.final_decay(40, 8, 10) < .03 and .99 < lib.final_decay(10000, 8, 10) < .9999, "LibreYOLO: inércia final proporcional ao treino")
sql("UPDATE aiimg_mr_versions SET status='approved' WHERE model_id='uvas-do-douro-yolo' AND version='1.0'")
c, r = new(base={"id": "uvas-do-douro-yolo", "version": "1.0"}, name="Continuação")
ok(c == 200, "um modelo treinado e aprovado serve de base a outro treino", r)
rc, _, log, _ = work(r["job_uuid"])
ok(rc == 0 and get(r["uuid"])["training"]["model"]["version"], "e treina", log[-400:])

# teste de outra versão do dataset
import re   # noqa: E402
cols = [x["name"] for x in sql("PRAGMA table_info(aiimg_ds_versions)") if x["name"] not in ("id", "number")]
sql("INSERT INTO aiimg_ds_versions (number, %s) SELECT 99, %s FROM aiimg_ds_versions WHERE id=%d" % (", ".join(cols), ", ".join("NULL" if re.search("uuid", x) else x for x in cols), V))
V2 = one("SELECT MAX(id) FROM aiimg_ds_versions")
mc = [x["name"] for x in sql("PRAGMA table_info(aiimg_ds_members)") if x["name"] not in ("id", "version_id", "split")]
sql("INSERT INTO aiimg_ds_members (version_id, split, %s) SELECT %d, 'test', %s FROM aiimg_ds_members WHERE version_id=%d AND item_id=%d" % (", ".join(mc), V2, ", ".join(mc), V, IID[TRAIN[0]]))
c, r = new(name="Outra versão")
its = open("%s/ai-experiments/training/%s/request/items.jsonl" % (S3, r["uuid"])).read()
ok(r["excluded"] == 1 and TRAIN[0] not in its and r["images"]["train"] == 14, "imagem que é teste noutra versão do dataset fica fora do treino", r)

# cobertura registada: dispensa a declaração, e uma imagem vazia verificada é um exemplo sem objectos
c, r = api(ANN, "cov_set", dataset_id=DS, images=[TRAIN[15]], coverage={"status": "empty"})
c2, r2 = api(ANN, "cov_set", dataset_id=DS, images=TRAIN[1:4] + VAL[:3], coverage={"status": "complete", "complete": [7, 2, 3]})
ok(c == c2 == 200, "cobertura registada", (r, r2))
c, r = new(name="Verificadas", assume_complete=False, eval_test=False)
its = [json.loads(l) for l in open("%s/ai-experiments/training/%s/request/items.jsonl" % (S3, r["uuid"]))] if c == 200 else r
ok(c == 200 and r["images"] == {"train": 4, "val": 3, "test": 0} and [i["anns"] for i in its if i["sha256"] == TRAIN[15]] == [[]], "treina só com as verificadas; a vazia entra sem objectos", its)

# adaptador do Model Runtime
code = '''import sys, json
sys.path[:0] = [%r, %r]
import adapters
class C: model_dir, model_id, version, params, device = %r, "m", "1.0", {}, "cpu"
a = adapters.Detector(); a.load(C)
print(json.dumps(a.predict("detect", {"image": {"path": %r}, "conf": .5}, C)))''' % (A, PK["yolo"], os.path.join(S3, "ai-models/models/uvas-do-douro-yolo/1.0"), os.path.join(T, "um.json"))
w(os.path.join(T, "um.json"), IMG[SH[1]])
q = subprocess.run([sys.executable, "-c", code], capture_output=True, text=True, env=dict(os.environ, PK_TR_FAKE="1"))
r = json.loads(q.stdout or "{}")
ok([(d["label"], d["score"]) for d in r.get("detections", [])] == [("cacho", .9), ("folha", .6)] and {x["class"]["id"] for x in r["annotations"]} == {7, 2} and all(x["status"] == "pending" and x["origin"] == "model" for x in r["annotations"]), "o modelo treinado devolve propostas nas classes da ontologia", q.stderr[-400:] or r)

php.stdin.close()
shutil.rmtree(T, ignore_errors=True)
print("\n%s" % ("TUDO OK" if not FAILS else "%d FALHAS:\n  %s" % (len(FAILS), "\n  ".join(FAILS))))
sys.exit(1 if FAILS else 0)
