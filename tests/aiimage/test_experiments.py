#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Experiments: a análise de erros (matriz de confusão, IoU, contagem, falsos positivos e negativos), com contas feitas à mão, e o circuito com o PK real (SQLite), o runner real do
agente e os plugins reais com backends de teste. O que mais importa: nenhum exemplo do teste se vê, mesmo que um servidor o devolva; os números da análise batem com os da avaliação.
    python3 -I tests/aiimage/test_experiments.py"""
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
sys.path.insert(0, os.path.join(A, "packages", "pkactive"))
import al_analyze   # noqa: E402
import al_geom      # noqa: E402

T = tempfile.mkdtemp(prefix="pkexp-")
S3 = os.path.join(T, "s3")
FAILS = []


def ok(c, m, d=None):
    print(("OK   " if c else "FAIL ") + m + ("" if c or d is None else "  ← %s" % (d,)), flush=True)
    if not c:
        FAILS.append(m)


def w(path, x):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "wb" if isinstance(x, bytes) else "w", encoding=None if isinstance(x, bytes) else "utf-8") as f:
        f.write(x if isinstance(x, (bytes, str)) else json.dumps(x))


near = lambda a, b, e=1e-3: a is not None and abs(a - b) < e
B1, B2, B3 = [0, 0, 10, 10], [50, 50, 60, 60], [20, 20, 30, 30]


class Ctx:
    def __init__(self, inputs, out):
        self.inputs, self.outputs = [{"path": p} for p in inputs], [{"path": out}]

    def progress(self, *a, **k): pass
    def log(self, *a): pass


def an(truth, preds, **k):
    q = tempfile.mkdtemp(dir=T)
    w(q + "/r/spec.json", dict({"format": al_analyze.FORMAT, "analysis": "e", "conf": .5, "truth_sha": "t", "split": "val", "items": True, "classes": [{"id": 1}, {"id": 2}]}, **k))
    w(q + "/r/truth.jsonl", "".join(json.dumps({"sha256": s, "known": kn, "anns": [{"class": c, "box": b} for c, b in a]}) + "\n" for s, kn, a in truth))
    w(q + "/p/predictions.jsonl", "".join(json.dumps({"sha256": s, "detections": [{"class": c, "box": b, "conf": f} for c, b, f in a]}) + "\n" for s, a in preds.items()))
    al_analyze.analyze({}, Ctx([q + "/r", q + "/p"], q + "/o"))
    p = q + "/o/items.jsonl"
    return json.load(open(q + "/o/analysis.json")), ({x["sha256"]: x for x in map(json.loads, open(p))} if os.path.exists(p) else None)


# ── contas à mão ──
m, it = an([("a", [1, 2], [(1, B1), (2, B2)]), ("b", [1, 2], [(1, B1), (1, B2)]), ("c", [1], [])],
           {"a": [(1, B1, .9), (1, B2, .8)],                       # certo; a folha (2) foi dada como 1
            "b": [(1, B1, .9), (1, B1, .7), (1, B2, .3)],           # certo; repetido; o segundo ficou abaixo do limiar
            "c": [(1, B3, .6), (2, B3, .99)]})                      # sem objecto; a classe 2 não foi verificada nesta imagem
ok(m["confusion"] == {"ids": [1, 2], "m": [[2, 0, 1], [1, 0, 0], [2, 0, 0]]}, "matriz: linhas verdadeiras, colunas previstas, última é o fundo", m["confusion"])
t = m["total"]
ok((t["gt"], t["tp"], t["fp"], t["fn"]) == (4, 2, 3, 2) and near(t["precision"], .4) and near(t["recall"], .5) and near(t["f1"], 4 / 9) and t["iou"] == 1, "precisão, recall, F1 e IoU", t)
ok(near(t["count_mae"], 1 / 3) and near(t["count_bias"], 1 / 3) and near(t["count_exact"], 2 / 3), "contagem por imagem: 2/2, 2/2 e 1/0", t)
ok(near(m["classes"]["1"]["count_mae"], 2 / 3) and m["classes"]["2"]["count_bias"] == -.5 and m["classes"]["2"]["images"] == 2, "contagem por classe só onde a classe foi verificada", m["classes"])
ok(m["types"] == {"fp": {"class": 1, "duplicate": 1, "background": 1}, "fn": {"class": 1, "weak": 1}, "hard": {}}, "tipos de erro", m["types"])
ok(it["a"]["errors"][0] == {"k": "fn", "t": "class", "c": 2, "o": 1, "b": B2, "s": .8, "v": 1} and near(it["a"]["score"], 1.8) and near(it["b"]["score"], 1.7), "erros por imagem, com a posição e a dificuldade", it)
ok(sum(m["confusion"]["m"][0]) + sum(m["confusion"]["m"][1]) == t["gt"] and sum(r[0] + r[1] for r in m["confusion"]["m"]) == t["tp"] + t["fp"], "a matriz soma o mesmo que as contagens")
m, it = an([("a", [1], [(1, B1), (1, B2)])], {"a": [(1, [0, 0, 10, 5.5], .55), (1, [50, 50, 64, 64], .9), (1, B3, .5)]})
ok(m["total"]["tp"] == 2 and it["a"]["hard"] == 2 and {e["t"] for e in it["a"]["errors"] if e["k"] == "hard"} == {"weak", "loose"}, "exemplos difíceis: certos por pouco", it["a"])
m, it = an([("a", [1], [(1, B1)])], {"a": [(1, [5, 0, 15, 10], .9)]})
ok(m["types"]["fp"] == {"place": 1} and m["types"]["fn"] == {"place": 1} and m["confusion"]["m"] == [[0, 0, 1], [0, 0, 0], [1, 0, 0]], "caixa mal colocada (IoU 1/3)", m)
m, it = an([("a", [1], [(1, B1)])], {"a": [(1, B1, .4), (1, B2, .3)]}, conf=None)
ok(m["conf"] == .4 and m["conf_from"] == "best_f1" and not m["total"]["fp"], "sem limiar dado, o do melhor F1", m["conf"])
m, it = an([("a", [1], [(1, B1)])], {"a": [(1, B2, .9)]}, split="test", items=False)
ok(it is None and m["total"]["fp"] == 1 and m["items_saved"] == 0, "no teste não se escrevem exemplos")
for t_, a, k in (("teste sem limiar", {"a": []}, {"conf": None, "split": "test"}), ("modelo que não processou as imagens", {}, {})):
    try:
        an([("a", [1], [(1, B1)])], a, **k)
        ok(False, "recusado: " + t_)
    except al_geom.ActiveError:
        ok(True, "recusado: " + t_)
import importlib.util   # noqa: E402
sp_ = importlib.util.spec_from_file_location("trc", os.path.join(A, "packages", "pkyolo", "tr_core.py"))
trc = importlib.util.module_from_spec(sp_)
sp_.loader.exec_module(trc)
import random   # noqa: E402
R = random.Random(5)
rb = lambda: (lambda x, y: [x, y, x + R.uniform(5, 15), y + R.uniform(5, 15)])(R.uniform(0, 30), R.uniform(0, 30))
tr, pr = [], {}
for i in range(60):
    g = [(R.choice([1, 2]), rb()) for _ in range(R.randint(0, 4))]
    tr.append((str(i), [1, 2] if i % 3 else [1], [x for x in g if i % 3 or x[0] == 1]))
    pr[str(i)] = [(c if R.random() < .8 else 3 - c, [v + R.uniform(-2, 2) for v in b], R.random()) for c, b in g] + [(R.choice([1, 2]), rb(), R.random()) for _ in range(R.randint(0, 2))]
m, _ = an(tr, pr, conf=.3)
e = trc.evaluate([{"sha256": s, "known": k, "anns": [{"class": c, "box": b} for c, b in a]} for s, k, a in tr], pr, [1, 2], .3)
ok(all(near(m["total"][k], e["total"][k]) for k in ("gt", "tp", "fp", "fn", "ap50", "ap", "precision", "recall", "f1")), "os números coincidem com os da avaliação do treino", (m["total"], e["total"]))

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
for i in range(40):     # o cacho em B1 vê-se bem; nas ímpares há um falso em B3 com confiança alta
    b = json.dumps({"w": 100, "h": 100, "n": i, "objects": [{"box": B1, "class": "cacho", "text": "cacho", "score": .9}] + ([{"box": B3, "class": "cacho", "text": "cacho", "score": .95}] if i % 2 else [])}).encode()
    s = hashlib.sha256(b).hexdigest()
    IMG[s] = b
    k = "sha256/%s/%s/%s" % (s[:2], s[2:4], s)
    sql("INSERT INTO aiimg_store_objects (bucket, okey, key_hash, sha256, size, name) VALUES ('ai-raw','%s','%s','%s',%d,'voo/%02d.jpg')" % (k, hashlib.sha256(k.encode()).hexdigest(), s, len(b), i))
SH = list(IMG)
C = api(RES, "collection_save", project_id=P, name="Voo", modality="rgb")[1]["id"]
api(RES, "collection_import", id=C, mode="store", prefix="voo/")
DS = api(RES, "dataset_save", project_id=P, name="Uvas", ontology={"classes": [{"id": 7, "name": "cacho"}, {"id": 2, "name": "folha"}]})[1]["id"]
V = one("SELECT id FROM aiimg_ds_versions WHERE dataset_id=%d" % DS)
IID = {r["sha256"]: r["id"] for r in sql("SELECT id, sha256 FROM aiimg_items")}
TRAIN, VAL, TEST = SH[:20], SH[20:30], SH[30:]
for sp, xs in (("train", TRAIN), ("val", VAL), ("test", TEST)):
    c, r = api(RES, "ds_members_add", version_id=V, split=sp, filter={"collection_id": C, "item_ids": [IID[s] for s in xs]})
    assert c == 200, r
for n, s in enumerate(SH):
    doc = {"format": "pk-aiimage-annotation", "schema_version": "1.0", "image": {"sha256": s, "width": 100, "height": 100}, "annotations": [
        {"id": "%s%d" % (u, n), "image": s, "type": "bbox", "class": {"id": 7}, "origin": "human", "bbox": {"x": b[0], "y": b[1], "w": 10, "h": 10}} for u, b in (("a", B1),) + ((("b", B2),) if n % 5 == 0 else ())]}
    assert api(ANN, "an_put", dataset_id=DS, document=doc)[0] == 200
m = json.load(open(os.path.join(A, "packages/pkyolo/models/yolo11n.json"), encoding="utf-8"))
for x in m["weights"]:
    x.update(sha256=hashlib.sha256(b"base").hexdigest(), size=4)
    w("%s/%s" % (S3, x["ref"]), b"base")
raw(do="model", manifest=m)
m = json.load(open(os.path.join(A, "packages/pkgrounding/models/grounding-dino-tiny.json"), encoding="utf-8"))
for x in m["weights"]:
    x.update(sha256="a" * 64, size=1000)
raw(do="model", manifest=m)
if api(OWNER, "ds_publish", version_id=V)[0] != 200:
    sql("UPDATE aiimg_ds_versions SET status='published', manifest_sha256='%s' WHERE id=%d" % ("c" * 64, V))
STUB = os.path.join(T, "agente")
w(STUB + "/pkagent_objstore.py", "class Client:\n    def __init__(self, run_id=None): pass\ndef upload(*a, **k): pass\n")
N = [0]


def work(only=None, after=None):
    """Faz de agente para as tarefas em fila: o runner e os plugins reais. after(pasta de saída, tarefa) altera o resultado antes de o PK o ver."""
    for j in sql("SELECT * FROM jobs WHERE status='queued' ORDER BY rowid"):
        spec = json.loads(j["spec"])
        if only and spec["type"] != only:
            continue
        N[0] += 1
        run = "run%d" % N[0]
        pkg, fn = spec["type"].split(".")
        meta = json.load(open(os.path.join(A, "packages", pkg, "package.json"), encoding="utf-8"))
        wd, ins, used = os.path.join(T, run), [], set()
        for k, r in enumerate(spec["inputs"]):
            n = r["name"] if r["name"] not in used else "%s_%d" % (r["name"], k)
            used.add(n)
            src, dst = os.path.join(S3, r["ref"]), os.path.join(wd, "inputs", n)
            if r["ref"].endswith("/"):
                shutil.copytree(src, dst)
            else:
                os.makedirs(dst)
                shutil.copy(src, dst)
                if r["ref"].startswith("ai-datasets/"):
                    for l in open(src):
                        s = json.loads(l)["sha256"]
                        w(dst + "/files/" + s, IMG[s])
            ins.append(dict(r, path="inputs/" + n))
        out = [dict(r, path="outputs/%d" % i) for i, r in enumerate(spec["outputs"])]
        P_ = {k: v.get("default") for k, v in meta["plugins"][fn]["params"].items()}
        P_.update(spec["params"])
        sj = {"job_id": run, "uuid": j["uuid"], "run_id": run, "plugin": spec["type"], "package": pkg, "package_version": meta["version"], "module": meta["plugins"][fn]["module"], "function": meta["plugins"][fn]["function"], "package_dir": os.path.join(A, "packages", pkg),
              "params": P_, "workdir": wd, "result_path": wd + "/result.json", "data_dir": T, "inputs": ins, "outputs": out, "agent_dir": STUB}
        w(wd + "/spec.json", sj)
        if spec["type"] == "pkgrounding.batch":     # com o backend de testes no lugar do modelo
            code = "import sys, json\nsys.path[:0] = [%r]\nimport gd_batch, gd_core\nS = json.load(open(%r))\nclass C:\n    stopping, data_dir, run_id, spec = False, %r, 'r', S\n    inputs = [{'path': %r + '/' + x['path']} for x in S['inputs']]\n    outputs = [{'path': %r + '/' + x['path']} for x in S['outputs']]\n" \
                   "    def progress(self, *a, **k): pass\n    def log(self, *a): pass\nk = dict(gd_core.DEFAULTS, backend='fake')\ngd_batch.batch({}, C(), gd_core.Engine(gd_core.make_backend(k, %r, 'cpu'), k, '1.0', 's3:x/'))" % (sj["package_dir"], wd + "/spec.json", T, wd, wd, T)
            p = subprocess.run([sys.executable, "-c", code], capture_output=True, text=True, env=dict(os.environ, PK_GD_ALLOW_FAKE="1"))
        else:
            p = subprocess.run([sys.executable, os.path.join(A, "pkagent_runner.py"), wd + "/spec.json"], capture_output=True, text=True, env=dict(os.environ, PK_TR_FAKE="1"))
        if p.returncode:
            print("     tarefa falhou:", spec["type"], (p.stdout + p.stderr)[-500:])
        else:
            if after:
                after(os.path.join(wd, "outputs", "0"), spec)
            for r in out:
                d = os.path.join(S3, r["ref"].replace("{run_id}", run))
                if os.path.isdir(os.path.join(wd, r["path"])):
                    shutil.copytree(os.path.join(wd, r["path"]), d, dirs_exist_ok=True)
        for dd, _, fs in os.walk(os.path.join(S3, "ai-experiments")):
            for f in fs:
                k = os.path.relpath(os.path.join(dd, f), os.path.join(S3, "ai-experiments"))
                if not sql("SELECT 1 FROM aiimg_store_objects WHERE okey='%s'" % k):
                    d = open(os.path.join(dd, f), "rb").read()
                    sql("INSERT INTO aiimg_store_objects VALUES ('ai-experiments','%s','%s','%s',%d,'%s',%d)" % (k, hashlib.sha256(k.encode()).hexdigest(), hashlib.sha256(d).hexdigest(), len(d), f, j["uid"]))
        sql("UPDATE jobs SET status='%s', run_id='%s' WHERE uuid='%s'" % ("failed" if p.returncode else "completed", run, j["uuid"]))


train = lambda **k: api(RES, "tr_create", **dict(dict(version_id=V, framework="yolo", base={"id": "yolo11n", "version": "1.0"}, params={"epochs": 3, "seed": 5}, classes=[7], accept_license=True, assume_complete=True), **k))
xl = lambda uid=RES, **k: api(uid, "xp_list", dict({"version_id": V}, **k))
xg = lambda ref, uid=RES: api(uid, "xp_get", {"ref": ref})
xi = lambda ref, uid=RES, **k: api(uid, "xp_items", dict({"ref": ref}, **k))
c, r = train(name="Primeiro")
assert c == 200, r
U = r["uuid"]
c, r = xl()
ok(c == 200 and r["experiments"][0]["status"] == "running" and r["experiments"][0]["evals"] == {"val": None, "test": None}, "um treino a correr já se vê", r)
ok(api(RES, "xp_analyze", ref="tr:" + U)[0] == 409, "sem avaliação não há erros para analisar")
for _ in range(3):
    work()
    api(RES, "tr_get", {"uuid": U})
sql("UPDATE aiimg_mr_versions SET status='approved'")
c, r = train(name="Segundo", params={"epochs": 5, "seed": 5}, base={"id": "uvas-yolo", "version": "1.0"})
assert c == 200, r
U2 = r["uuid"]
for _ in range(3):
    work()
    api(RES, "tr_get", {"uuid": U2})
c, r = api(RES, "gd_batch_create", version_id=V, model_id="grounding-dino-tiny", model_version="1.0", prompts=[{"text": "cacho", "class_id": 7}], name="Lote DINO")
assert c == 200, r
G = r["uuid"]
work()
c, r = xl()
X = {x["name"]: x for x in r["experiments"]}
ok(c == 200 and set(X) == {"Primeiro", "Segundo", "Lote DINO"} and all(x["status"] == "done" for x in X.values()), "treinos e inferências na mesma lista", r)
x = X["Primeiro"]
ok(x["evals"]["val"]["total"]["recall"] is not None and x["model"]["size"] > 0 and x["ms"] is not None and x["params"]["epochs"] == 3 and x["dataset"]["version_id"] == V and "iou" not in x["evals"]["val"]["total"], "métricas, dimensão do modelo e latência", x)
ok(X["Lote DINO"]["evals"]["val"] is None and X["Lote DINO"]["model"]["size"] == 1000 * len(m["weights"]) and X["Lote DINO"]["ms"] is not None and X["Lote DINO"]["images"] == 40, "um lote sem referência não tem métricas, mas tem latência e dimensão", X["Lote DINO"])
q = lambda s, **k: [x["name"] for x in xl(q=s, **k)[1]["experiments"]]
ok(q("primeiro") == ["Primeiro"] and set(q("CACHO")) == {"Primeiro", "Segundo", "Lote DINO"} and q("epochs=5") == ["Segundo"] and q("grounding uvas") == ["Lote DINO"] and q("nada") == [], "pesquisa por nome, classe, modelo e hiperparâmetro")
ok(set(q("", kind="train")) == {"Primeiro", "Segundo"} and q("", kind="infer") == ["Lote DINO"] and len(q("", scope="project")) == 3, "filtro por tipo e âmbito")
ok(xl(OUT)[0] in (403, 404) and xg("tr:" + U, OUT)[0] in (403, 404) and api(OUT, "xp_compare", {"refs": "tr:%s,tr:%s" % (U, U2)})[0] in (403, 404) and xg("tr:" + U, VIEW)[0] == 200, "quem não vê o dataset não vê a experiência; quem só vê, consulta")
ok([xg(r)[0] for r in ("xx:" + U, "tr:1' OR 1", "gd:" + U)] == [422, 422, 404], "referências inválidas")

# ── origem ──
o = xg("tr:" + U)[1]["origin"]
ok([k["ok"] for k in o["checks"]] == [True, True, True] and len(o["code"]["sha256"]) == 64 and o["code"]["package"] == "pkyolo" and o["seed"] == 5 and o["dataset"]["number"] and o["request_sha"] and {j["kind"] for j in o["jobs"]} == {"train", "val", "test"}, "origem completa e verificada", o)
ok(o["used_by"] == [{"ref": "tr:" + U2, "name": "Segundo"}] and xg("tr:" + U2)[1]["origin"]["from"] == {"ref": "tr:" + U, "name": "Primeiro"}, "de que treino veio o modelo base, e o que nasceu deste")
o = xg("gd:" + G)[1]["origin"]
ok(o["checks"][2]["ok"] and o["code"]["package"] == "pkgrounding" and o["code"]["version"] == "1.0.1", "o lote regista o código que correu", o["code"])
mf = one("SELECT manifest FROM aiimg_mr_versions WHERE model_id='uvas-yolo' AND version='1.0'")
sql("UPDATE aiimg_mr_versions SET manifest=replace(manifest, '%s', '%s') WHERE model_id='uvas-yolo' AND version='1.0'" % (json.loads(mf)["weights"][0]["sha256"], "0" * 64))
ok(xg("tr:" + U)[1]["origin"]["checks"][1]["ok"] is False, "pesos trocados no registo: vê-se")
sql("UPDATE aiimg_mr_versions SET manifest='%s' WHERE model_id='uvas-yolo' AND version='1.0'" % mf.replace("'", "''"))

# ── análise ──
ok(api(VIEW, "xp_analyze", ref="tr:" + U)[0] == 403 and api(ANN, "xp_analyze", ref="tr:" + U)[0] == 403 and xi("tr:" + U)[0] == 409, "quem não pode executar não analisa; sem análise não há exemplos")
before = sql("SELECT COUNT(*) AS n, MAX(id) AS m FROM aiimg_annotations")
c, r = api(RES, "xp_analyze", ref="tr:" + U)
ok(c == 200 and set(r["analyses"]) == {"val", "test"} and api(RES, "xp_analyze", ref="tr:" + U)[0] == 409, "analisa validação e teste, uma só vez", r)
sp = {k: json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % u)) for k, u in r["analyses"].items()}
ok(all(s["type"] == "pkactive.analyze" and "requirements" not in s for s in sp.values()) and '"items":false' in open("%s/%s/spec.json" % (S3, sp["test"]["inputs"][0]["ref"])).read().replace(" ", ""), "só CPU; ao teste não se pedem exemplos")


def evil(d, spec):      # um servidor alterado devolve exemplos do teste, uma imagem de fora e lixo
    with open(d + "/items.jsonl", "a") as f:
        for s in (TEST[0], TRAIN[0], "x" * 64):
            f.write(json.dumps({"sha256": s, "score": 99, "fp": 1, "fn": 0, "hard": 0, "gt": 1, "pred": 2, "errors": [{"k": "fp", "t": "background", "c": 7, "b": B1, "s": .9}]}) + "\n")
        f.write(json.dumps({"sha256": VAL[0], "score": 99, "errors": [{"k": "<b>", "t": "x", "c": 7, "b": B1}]}) + "\n")


work(after=evil)
c, g = xg("tr:" + U)
a, e = g["analysis"], g["experiment"]["evals"]
ok(c == 200 and set(a) == {"val", "test"} and not g["can"]["analyze"], "análises importadas ao abrir a página", g["experiment"]["analyses"])
ok(a["val"]["confusion"]["m"] == [[e["val"]["total"]["tp"], e["val"]["total"]["fn"]], [e["val"]["total"]["fp"], 0]] and a["test"]["confusion"]["m"][0][0] == e["test"]["total"]["tp"], "a matriz bate certo com a avaliação do treino", (a["val"], e["val"]))
ok(e["val"]["total"]["iou"] == 1 and e["val"]["total"]["count_mae"] is not None and "iou" in e["test"]["classes"][0], "IoU e erros de contagem juntam-se às métricas")
c, r = xi("tr:" + U)
got = {x["sha256"] for x in r["items"]}
ok(c == 200 and got and got <= set(VAL) and r["total"] == len(got) and one("SELECT COUNT(*) FROM aiimg_xp_items WHERE sha256 IN ('%s','%s')" % (TEST[0], TRAIN[0])) == 0, "exemplos só da validação, mesmo com um servidor que devolve outros", len(got))
fp, fn = xi("tr:" + U, kind="fp")[1], xi("tr:" + U, kind="fn")[1]
exp_fp, exp_fn = {s for s in VAL if SH.index(s) % 2}, {s for s in VAL if SH.index(s) % 5 == 0}
ok({x["sha256"] for x in fp["items"]} == exp_fp and {x["sha256"] for x in fn["items"]} == exp_fn, "falsos positivos e negativos são os que se esperavam", (len(fp["items"]), len(fn["items"])))
ok(fn["items"][0]["errors"][0]["text"] == "«cacho» anotado que o modelo não viu" and fp["items"][0]["errors"][0]["box"] == B3 and fp["items"][0]["dims"] == [100, 100], "cada erro diz o que aconteceu e onde", fn["items"][0])
ok(xi("tr:" + U, kind="fp", type="duplicate")[1]["total"] == 0 and xi("tr:" + U, kind="xx")[0] == 422 and xi("tr:" + U, kind="fp", type="missed")[0] == 422 and xi("tr:" + U, **{"class": 2})[1]["total"] == 0, "filtros por tipo e classe")

# ── Data Explorer e Annotation Studio ──
F = {"errors": {"analysis": a["val"]["uuid"], "kind": "fn"}}
c, r = api(VIEW, "ex_query", {"version_id": V, "f": json.dumps(F)})
ok(c == 200 and {x["sha256"] for x in r["items"]} == exp_fn, "o Data Explorer filtra pelos erros", r)
ok(api(VIEW, "ex_query", {"version_id": V, "f": json.dumps({"errors": {"analysis": a["test"]["uuid"]}})})[0] == 404, "o filtro não aceita a análise do teste")
c, r = api(ANN, "xp_select", ref="tr:" + U, kind="fn", purpose="annotate")
ok(c == 200 and r["selection"]["count"] == len(exp_fn) and r["version_id"] == V, "selecção para anotar", r)
ok({x["sha256"] for x in sql("SELECT sha256 FROM aiimg_ex_sel_items WHERE selection_id=%d" % r["selection"]["id"])} == exp_fn, "com as imagens certas")
c, r = api(ANN, "xp_select", ref="tr:" + U, purpose="annotate", shas=[TEST[0], VAL[1]])
ok(c == 200 and r["selection"]["count"] == 1, "imagens do teste pedidas à mão não entram", r)
ok(api(VIEW, "xp_select", ref="tr:" + U, purpose="annotate")[0] == 403 and api(ANN, "xp_select", ref="tr:" + U, purpose="batch")[0] == 422, "quem só vê não cria selecções; só anotar ou rever")
s0 = sorted(exp_fn)[0]
c, r = api(ANN, "as_image", {"version_id": V, "sha256": s0})
if c == 200:
    v = r.get("model_errors") or {}
    ok(v.get("name") == "Primeiro" and v["errors"][0]["text"].startswith("«cacho»"), "o Annotation Studio mostra os erros do modelo nesta imagem", list(r))
else:
    ok(False, "abrir no Annotation Studio", (c, r))
ok(sql("SELECT COUNT(*) AS n, MAX(id) AS m FROM aiimg_annotations") == before, "nada disto altera anotações")
mc = [x["name"] for x in sql("PRAGMA table_info(aiimg_ds_members)") if x["name"] not in ("id", "version_id", "split")]
cols = [x["name"] for x in sql("PRAGMA table_info(aiimg_ds_versions)") if x["name"] not in ("id", "number")]
sql("INSERT INTO aiimg_ds_versions (number, %s) SELECT 99, %s FROM aiimg_ds_versions WHERE id=%d" % (", ".join(cols), ", ".join("NULL" if "uuid" in x else x for x in cols), V))
V2 = one("SELECT MAX(id) FROM aiimg_ds_versions")
sql("INSERT INTO aiimg_ds_members (version_id, split, %s) SELECT %d, 'test', %s FROM aiimg_ds_members WHERE version_id=%d AND item_id=%d" % (", ".join(mc), V2, ", ".join(mc), V, IID[s0]))
ok(s0 not in {x["sha256"] for x in xi("tr:" + U)[1]["items"]} and s0 not in {x["sha256"] for x in api(VIEW, "ex_query", {"version_id": V, "f": json.dumps(F)})[1]["items"]}, "imagem que entretanto passou a teste noutra versão deixa de se mostrar")
sql("DELETE FROM aiimg_ds_members WHERE version_id=%d" % V2)

# ── lote de inferência: referência criada a pedido ──
ok(xg("gd:" + G)[1]["ask_complete"] and api(RES, "xp_analyze", ref="gd:" + G)[0] == 409, "sem cobertura nem declaração não se mede um lote")
c, r = api(RES, "xp_analyze", ref="gd:" + G, assume_complete=True)
ok(c == 200 and list(r["analyses"]) == ["val"], "com a declaração, mede-se na validação", r)
tt = open("%s/ai-derived/experiments/%s/request/truth.jsonl" % (S3, r["analyses"]["val"])).read()
ok(all(s in tt for s in VAL) and not any(s in tt for s in TEST + TRAIN), "a referência do lote só tem validação")
work()
ok(raw(do="xp_sync")[1]["n"] == 1, "o contacto do agente importa a análise")
g = xg("gd:" + G)[1]
t = g["experiment"]["evals"]["val"]
ok(t["conf_from"] == "best_f1" and t["total"]["gt"] == 12 and t["total"]["iou"] == 1 and g["experiment"]["assumed"] and api(RES, "xp_analyze", ref="gd:" + G)[0] == 409, "métricas do lote, com a declaração à vista", t)

# ── comparar ──
c, r = api(VIEW, "xp_compare", {"refs": "tr:%s,tr:%s,gd:%s" % (U, U2, G)})
ok(c == 200 and [len(x["series"]) for x in r["experiments"]] == [3, 5, 0] and [x["params"].get("epochs") for x in r["experiments"]] == [3, 5, None], "comparação com evolução e hiperparâmetros", r)
ok(any("teste torna-os optimistas" in n for n in r["notes"]) and any("latência" in n for n in r["notes"]), "avisos sobre o que não é comparável", r["notes"])
ok(r["experiments"][0]["evals"]["val"]["truth_sha"] == r["experiments"][1]["evals"]["val"]["truth_sha"] and not any("validação, as referências" in n for n in api(VIEW, "xp_compare", {"refs": "tr:%s,tr:%s" % (U, U2)})[1]["notes"]), "a mesma referência não dá aviso")
ok(api(RES, "xp_compare", {"refs": "tr:" + U})[0] == 422 and api(RES, "xp_compare", {"refs": ",".join("tr:%036d" % i for i in range(7))})[0] == 422, "entre 2 e 6")

# ── resultados maus ──
for why, f in (("matriz com a forma errada", lambda x: x["confusion"]["m"].pop()), ("referência trocada", lambda x: x.update(truth_sha="0" * 64)), ("classe inventada", lambda x: x["confusion"].update(ids=[99])), ("resultado de outra análise", lambda x: x.update(analysis="outra")), ("contagem negativa", lambda x: x["confusion"]["m"][0].__setitem__(0, -5))):
    sql("DELETE FROM aiimg_xp_analyses WHERE ref='tr:%s'" % U2)
    api(RES, "xp_analyze", ref="tr:" + U2)

    def bad(d, spec):
        x = json.load(open(d + "/analysis.json"))
        f(x)
        json.dump(x, open(d + "/analysis.json", "w"))
    work(after=bad)
    g = xg("tr:" + U2)[1]
    ok(g["experiment"]["analyses"]["val"]["status"] == "failed" and not g["analysis"] and g["can"]["analyze"], "recusado: " + why, g["experiment"]["analyses"])
c, r = api(RES, "xp_analyze", ref="tr:" + U2)
sql("UPDATE jobs SET status='failed', error='sem memória' WHERE uuid='%s'" % r["analyses"]["val"])
ok(xg("tr:" + U2)[1]["experiment"]["analyses"]["val"]["error"] == "sem memória", "falha do servidor à vista")
p = "%s/ai-experiments/training/%s/eval-val/request/truth.jsonl" % (S3, U2)
sql("DELETE FROM aiimg_xp_analyses WHERE ref='tr:%s'" % U2)
w(p, open(p).read() + "\n")
ok(api(RES, "xp_analyze", ref="tr:" + U2)[0] == 502, "referência alterada no MinIO: não se usa")

php.stdin.close()
shutil.rmtree(T, ignore_errors=True)
print("\n%s" % ("TUDO OK" if not FAILS else "%d FALHAS:\n  %s" % (len(FAILS), "\n  ".join(FAILS))))
sys.exit(1 if FAILS else 0)
