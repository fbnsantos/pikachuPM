#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Pipelines: documento e versões, compatibilidade das ligações, motor (paralelo, checkpoints, cache, falhas, cancelamento), disparos automáticos e proveniência.
PK real (SQLite). Os trabalhos correm com os pacotes reais pkgrounding, pksam3, pkvlm, pkyolo e pkactive sobre backends de teste; pkio, pkmedia e pkdino são simulados
(têm os seus testes). Não valida GPU, MySQL nem MinIO.
Uso: python3 -I tests/aiimage/test_pipelines.py   (código 0 = tudo ok)"""
import atexit
import copy
import hashlib
import json
import os
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
A = os.path.join(HERE, "..", "..", "assets", "aiimage")
PK = os.path.join(A, "packages")
os.environ.update(PK_GD_ALLOW_FAKE="1", PK_SAM3_ALLOW_FAKE="1", PK_VLM_ALLOW_FAKE="1")
sys.dont_write_bytecode = True
for p in ("pkgrounding", "pksam3", "pkvlm"):
    sys.path.insert(0, os.path.join(PK, p))
import gd_batch, gd_core, sam3_batch, sam3_core, vlm_batch, vlm_core      # noqa: E401,E402

T = tempfile.mkdtemp(prefix="aiimg-pl-")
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
B1, B2 = [0, 0, 10, 10], [50, 50, 60, 60]

# ── dados ──
P = api(OWNER, "project_save", name="Vinhas")[1]["id"]
for u, r in ((RES, "researcher"), (ANN, "annotator"), (VIEW, "viewer")):
    api(OWNER, "project_member", id=P, user_id=u, role=r)
IMG = {}


def image(i, folder="voo", empty=False):
    ob = [] if empty else [{"box": B1, "class": "cacho", "text": "grape bunch", "score": .9}] + ([{"box": B2, "class": "folha", "text": "leaf", "score": .8}] if i % 2 else [])
    b = json.dumps({"w": 100, "h": 100, "n": i, "objects": ob}).encode()
    s = hashlib.sha256(b).hexdigest()
    IMG[s] = b
    k = "sha256/%s/%s/%s" % (s[:2], s[2:4], s)
    sql("INSERT INTO aiimg_store_objects (bucket, okey, key_hash, sha256, size, name) VALUES ('ai-raw','%s','%s','%s',%d,'%s/%03d.jpg')" % (k, hashlib.sha256(k.encode()).hexdigest(), s, len(b), folder, i))
    return s


SH = [image(i, empty=i == 14) for i in range(30)]
C = api(RES, "collection_save", project_id=P, name="Voo", modality="rgb")[1]["id"]
api(RES, "collection_import", id=C, mode="store", prefix="voo/")
ONT = {"classes": [{"id": 7, "name": "cacho"}, {"id": 2, "name": "folha"}]}


def dataset(name, splits):
    d = api(RES, "dataset_save", project_id=P, name=name, ontology=ONT)[1]["id"]
    v = one("SELECT id FROM aiimg_ds_versions WHERE dataset_id=%d" % d)
    iid = {r["sha256"]: r["id"] for r in sql("SELECT id, sha256 FROM aiimg_items")}
    for sp, xs in splits:
        c, r = api(RES, "ds_members_add", version_id=v, split=sp, filter={"collection_id": C, "item_ids": [iid[x] for x in xs]})
        assert c == 200, r
    return d, v


def put(did, sha, anns, uid=ANN):
    doc = {"format": "pk-aiimage-annotation", "schema_version": "1.0", "image": {"sha256": sha, "width": 100, "height": 100}, "annotations": [
        {"id": u, "image": sha, "type": "bbox", "class": {"id": c}, "origin": "human", "bbox": {"x": b[0], "y": b[1], "w": b[2] - b[0], "h": b[3] - b[1]}} for u, c, b in anns]}
    c, r = api(uid, "an_put", dataset_id=did, document=doc)
    assert c == 200, r


DS, V = dataset("Uvas", (("none", SH[:20]), ("test", SH[20:24])))
MOD = {}
for key, f in (("detect", "pkgrounding/models/grounding-dino-tiny"), ("segment", "pksam3/models/sam3"), ("vlm", "pkvlm/models/qwen2.5-vl-7b-instruct"), ("embed", "pkdino/models/dinov3-vits16"), ("yolo", "pkyolo/models/yolo11n")):
    m = json.load(open(os.path.join(PK, f + ".json"), encoding="utf-8"))
    for x in m["weights"]:
        b = json.dumps({"base": x["name"]}).encode()
        x.update(sha256=hashlib.sha256(b).hexdigest(), size=len(b))
        w("%s/%s" % (S3, x["ref"]), b)
    c, r = raw(do="model", manifest=m)
    assert c == 200 and not r["errors"], r
    MOD[key] = {"id": m["id"], "version": m["version"]}
pl = [{"id": x} for x in ("pkio.ds_import", "pkmedia.prepare", "pkdino.embed", "pkdino.analyze", "pkgrounding.batch", "pksam3.batch", "pkvlm.batch", "pkyolo.train", "pkyolo.evaluate", "pkyolo.predict", "pkyolo.export", "pkactive.select", "pkactive.pseudo", "pkactive.analyze", "pkagentic.run")]
for i, o in ((1, RES), (2, OWNER)):
    sql("INSERT INTO aiimg_servers (id, name, owner_id, token_hash, runtime_json) VALUES (%d,'gpu%d',%d,'h','%s')" % (i, i, o, json.dumps({"plugins": pl})))

# ── servidor simulado ──
STUB = os.path.join(T, "agente")
w(STUB + "/pkagent_objstore.py", '''import os, shutil
class Client:
    def __init__(self, run_id=None): self.run_id = run_id
def upload(cl, path, bucket, key=None, name=None, cache=True):
    d = os.path.join(%r, bucket, key)
    os.makedirs(os.path.dirname(d), exist_ok=True); shutil.copyfile(path, d)
''' % S3)
RUN, FAIL, IMPORT = [], {}, {}
N = [0]


class JCtx:
    data_dir, stopping, run_id = T, False, "r"

    def progress(self, *a, **k): pass
    def log(self, *a): pass


def runner(job, spec, run):   # plugins de treino: o runner verdadeiro do agente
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
                    w(dst + "/files/" + x["sha256"], IMG[x["sha256"]])
        ins.append(dict(r, path="inputs/" + n))
    out = [dict(r, path="outputs/%d" % i) for i, r in enumerate(spec["outputs"])]
    params = {k: v.get("default") for k, v in meta["params"].items()}
    params.update(spec["params"] or {})
    w(wd + "/spec.json", {"job_id": run, "uuid": job, "run_id": run, "plugin": spec["type"], "package": pkg, "package_version": pj["version"], "module": meta["module"], "function": meta["function"], "package_dir": os.path.join(PK, pkg), "params": params,
                          "workdir": wd, "result_path": wd + "/result.json", "data_dir": T, "inputs": ins, "outputs": out, "resume": None, "agent_dir": STUB})
    p = subprocess.run([sys.executable, os.path.join(A, "pkagent_runner.py"), wd + "/spec.json"], capture_output=True, text=True, env=dict(os.environ, PK_TR_FAKE="1"))
    if p.returncode:
        raise RuntimeError((p.stdout + p.stderr)[-700:])
    for r in out:
        shutil.copytree(os.path.join(wd, r["path"]), os.path.join(S3, r["ref"].replace("{run_id}", run)), dirs_exist_ok=True)


def work(only=None):
    """Corre as tarefas em fila. Devolve os tipos."""
    done = []
    for j in sql("SELECT * FROM jobs WHERE status='queued'"):
        sp = json.loads(j["spec"])
        t = sp["type"]
        if t.startswith("pkagentic.") or (only and not t.startswith(only)):
            continue
        N[0] += 1
        run = "run%d" % N[0]
        done.append(t)
        RUN.append(t)
        st, err = "completed", ""
        c, wd = JCtx(), tempfile.mkdtemp(dir=T)
        c.inputs, c.outputs = [], [{"path": os.path.join(S3, o["ref"])} for o in sp["outputs"]]
        try:
            if FAIL.get(t, 0) > 0:
                FAIL[t] -= 1
                raise RuntimeError("falha de teste")
            if t in ("pkgrounding.batch", "pksam3.batch", "pkvlm.batch"):
                for n, i in enumerate(sp.get("inputs") or []):
                    p = os.path.join(S3, i["ref"])
                    if i["ref"].endswith(".jsonl"):
                        d = os.path.join(wd, "in%d" % n)
                        for l in open(p):
                            s = json.loads(l)["sha256"]
                            w(os.path.join(d, "files", s), IMG[s])
                        p = d
                    c.inputs.append({"path": p})
                if t[:6] == "pkgrou":
                    cfg = dict(gd_core.DEFAULTS, backend="fake")
                    gd_batch.batch({}, c, gd_core.Engine(gd_core.make_backend(cfg, T, "cpu"), cfg, "1.0", "s3:x/"))
                elif t[:6] == "pksam3":
                    cfg = dict(sam3_core.LOAD_SCHEMA_DEFAULTS, backend="fake")
                    sam3_batch.batch({}, c, sam3_core.Engine(sam3_core.make_backend(cfg, T, "cpu"), cfg, "1.0", "s3:x/"))
                else:
                    vlm_batch.batch({}, c, vlm_core.Engine(vlm_core.make_backend({"backend": "fake"}, T, "cpu"), {}))
            elif t.startswith("pkdino."):
                k = t.split(".")[1]
                rq = json.load(open(os.path.join(S3, [i["ref"] for i in sp["inputs"] if i["ref"].endswith("/request/")][0], "spec.json")))
                if k == "embed":
                    f, o = "run.json", {"format": "pkdino-embed/1", "complete": True, "count": 24, "dims": 4, "kinds": {"image": 24}}
                elif k == "index":
                    f, o = "manifest.json", {"format": "pkdino-index/1", "dims": 4, "count": 24, "type": "flat", "faiss": False}
                else:   # parecidas: 5 da versão, uma de teste e uma de fora
                    f, o = "result.json", {"format": "pkdino-result/1", "result": {"results": [{"query": q, "hits": [{"sha256": s, "run": rq["allowed_runs"][0], "score": .9} for s in SH[10:15] + [SH[21], "f" * 64]]} for q in rq["queries"]]}}
                w(os.path.join(c.outputs[0]["path"], f), o)
            elif t == "pkmedia.prepare":
                d = os.path.join(S3, sp["inputs"][1]["ref"])
                out = [{"sha256": x["sha256"], "variant": i["variant"], "recipe": i["recipe"], "status": "ready", "key": "a/%s" % x["sha256"], "sha": "b" * 64, "size": 1, "ctype": "image/webp"} for x in map(json.loads, open(d + "tasks.jsonl")) for i in x["items"]]
                w(os.path.join(c.outputs[0]["path"], "index.jsonl"), "".join(json.dumps(x) + "\n" for x in out))
            elif t == "pkio.ds_import":
                sh = IMPORT["shas"]
                d = c.outputs[0]["path"]
                w(d + "/report.json", {"kind": "pkio-import-report", "classes": [], "params": {"upload": True}, "summary": {"format": "images"}})
                w(d + "/images.jsonl", "".join(json.dumps({"sha256": s, "name": s[:8] + ".jpg", "width": 100, "height": 100, "format": "jpeg", "paths": [s[:8]]}) + "\n" for s in sh))
                w(d + "/annotations.jsonl", "")
            else:
                runner(j["uuid"], sp, run)
        except Exception as e:
            st, err = "failed", str(e)
            if "teste" not in err:
                print("     (%s: %s)" % (t, err[-500:]))
        sql("UPDATE jobs SET status='%s', run_id='%s', error='%s' WHERE uuid='%s' AND status='queued'" % (st, run, err.replace("'", "")[:200], j["uuid"]))
    return done


sync = lambda: raw(do="pl_sync")
queued = lambda: sorted(json.loads(j["spec"])["type"] for j in sql("SELECT spec FROM jobs WHERE status='queued'"))
nd = lambda i, op, **p: {"id": i, "op": op, "params": p}
ed = lambda a, b: dict(zip(("from", "to"), ({"node": x.split(".")[0], "port": x.split(".")[1]} for x in (a, b))))
doc = lambda nodes, *edges, **s: {"format": "pk-pipeline/1", "nodes": nodes, "edges": [ed(*e.split(">")) for e in edges], "settings": s}
PR = [{"class": "cacho", "text": "grape bunch"}, {"class": "Folha", "text": "leaf"}]


def save(name, d, uid=RES, **k):
    c, r = api(uid, "pl_save", project_id=P, name=name, document=d, **k)
    return r if c == 200 else (c, r)


def launch(u, uid=RES, vid=None, **k):
    c, q = api(uid, "pl_check", uuid=u, version_id=vid or V)
    return api(uid, "pl_run", uuid=u, version_id=vid or V, confirm=q["token"] if c == 200 else "", **k)


def get(u, uid=RES):
    c, r = api(uid, "pl_run_get", {"uuid": u})
    assert c == 200, r
    return r, {n["node"]: n for n in r["nodes"]}


def drive(u, turns=14):
    for _ in range(turns):
        work()
        sync()
        r, n = get(u)
        if r["run"]["status"] != "running" or (not queued() and any(x["status"] == "waiting" for x in n.values()) and not any(x["status"] in ("running", "starting") for x in n.values())):
            break
    return r, n


# ═════════ documento ═════════
D0 = doc([nd("d", "dataset"), nd("g", "detect", model=MOD["detect"], prompts=PR)], "d.images>g.images")
c, r = raw(do="pl_doc", doc=D0)
ok(c == 200 and r["problems"] == [] and r["doc"]["nodes"][1]["params"]["box_threshold"] == .35 and raw(do="pl_doc", doc=r["doc"])[1]["sha"] == r["sha"], "o documento é normalizado e o mesmo conteúdo dá o mesmo SHA-256", (c, r))
for m, f, why in (("operação inventada", lambda d: d["nodes"].append(nd("x", "shell")), "não registada"), ("parâmetro inventado", lambda d: d["nodes"][0]["params"].update(cmd="rm -rf /"), "desconhecido"), ("campo inventado no nó", lambda d: d["nodes"][0].update(script="x"), "desconhecido"),
                  ("campo inventado no documento", lambda d: d.update(command="x"), "desconhecido"), ("ids repetidos", lambda d: d["nodes"].append(nd("d", "dataset")), "dois nós"), ("saída que não existe", lambda d: d["edges"].append(ed("d.nada", "g.images")), "não tem a saída"),
                  ("ligação a um nó que não existe", lambda d: d["edges"].append(ed("z.images", "g.images")), "não existe"), ("valor fora dos limites", lambda d: d["nodes"][1]["params"].update(box_threshold=7), "entre"), ("operação de outra versão", lambda d: d["nodes"][0].update(v=9), "versão"),
                  ("modelo com caminho", lambda d: d["nodes"][1]["params"].update(model={"id": "../x", "version": "1"}), "Model Registry"), ("outro formato", lambda d: d.update(format="x/1"), "formato")):
    d = copy.deepcopy(D0)
    f(d)
    c, r = raw(do="pl_doc", doc=d)
    ok(c == 422 and why in str(r), "recusado: " + m, (c, r))
pb = lambda d: " | ".join(x["msg"] for x in raw(do="pl_doc", doc=d)[1]["problems"])
ok("precisa de «versão publicada»" in pb(doc([nd("d", "dataset"), nd("t", "train", base=MOD["yolo"])], "d.version>t.dataset")), "uma versão de trabalho não entra num treino")
ok(pb(doc([nd("d", "dataset", which="published"), nd("t", "train", base=MOD["yolo"])], "d.version>t.dataset")) == "", "a publicada entra")
ok("ciclo" in pb(doc([nd("a", "prepare"), nd("b", "prepare")], "a.images>b.images", "b.images>a.images")), "ciclos detectados")
ok("falta ligar" in pb(doc([nd("g", "detect", model=MOD["detect"], prompts=PR)])) and "falta preencher" in pb(doc([nd("d", "dataset"), nd("g", "detect")], "d.images>g.images")) and "só aceita uma ligação" in pb(doc([nd("d", "dataset"), nd("e", "dataset"), nd("p", "prepare")], "d.images>p.images", "e.images>p.images")), "entradas por ligar, parâmetros por preencher e ligações a mais")
ok("pelo menos uma" in pb(doc([nd("s", "segment", model=MOD["segment"])])) and "falta preencher" in pb(doc([nd("i", "import", collection="x", source="path")])) and "MinIO" not in pb(doc([nd("i", "import", collection="x", source="path", path="a")])), "campos obrigatórios só contam na opção em que se usam")

# ── gravar e versões ──
c, r = api(RES, "pl_options", {"version_id": V})
ok(c == 200 and {o["id"] for o in r["ops"]} >= {"import", "prepare", "embed", "similar", "detect", "segment", "classify", "agentic", "active", "review", "train", "distill", "evaluate", "export"} and [m["id"] for m in r["models"]["base"]] == [MOD["yolo"]["id"]] and len(r["templates"]) == 3, "catálogo com as 14 operações pedidas, modelos aprovados e pontos de partida", r if c != 200 else [o["id"] for o in r["ops"]])
s = save("Pré-anotar", D0)
PL = s["uuid"]
ok(s["number"] == 1 and save("x", D0, ANN)[0] == 403 and save("x", D0, VIEW)[0] == 403 and save("x", D0, OUT)[0] == 404, "grava quem pode executar", s)
D1 = copy.deepcopy(D0)
D1["nodes"][1]["params"]["box_threshold"] = .5
ok(save("Pré-anotar", D0, uuid=PL, base=1)["unchanged"] and save("Pré-anotar", D1, uuid=PL, base=1)["number"] == 2 and save("Pré-anotar", D0, uuid=PL, base=1)[0] == 409, "gravar igual não cria versão; gravar por cima de outra versão é recusado")
c, r = api(VIEW, "pl_get", {"uuid": PL, "number": 1})
ok(c == 200 and r["document"]["nodes"][1]["params"]["box_threshold"] == .35 and r["pipeline"]["number"] == 2 and len(r["versions"]) == 2, "as versões anteriores ficam como eram", r)
ok(api(OUT, "pl_get", {"uuid": PL})[0] == 404 and api(VIEW, "pl_run", uuid=PL, version_id=V)[0] == 403, "de fora não se vê; quem só consulta não lança")
bad = save("Incompleto", doc([nd("d", "dataset"), nd("g", "detect")], "d.images>g.images"))
c, r = launch(bad["uuid"])
ok(bad["problems"] and c == 422 and "falta preencher" in r, "um pipeline incompleto grava-se, mas não corre", (c, r))
x = copy.deepcopy(D0)
x["nodes"][1]["params"]["prompts"] = [{"class": "praga", "text": "pest"}]
c, r = launch(save("Classe errada", x)["uuid"])
ok(c == 422 and "não tem a classe «praga»" in r, "classes verificadas no dataset em que se lança", (c, r))

# ═════════ execução: paralelo, dados que passam, revisão, proveniência ═════════
F = doc([nd("d", "dataset"), nd("p", "prepare"), nd("g", "detect", model=MOD["detect"], prompts=PR), nd("k", "classify", model=MOD["vlm"], prompts=PR), nd("s", "segment", model=MOD["segment"]), nd("r", "review", assignees=[ANN], reviewer_id=RES)],
        "d.images>p.images", "d.images>g.images", "d.images>k.images", "g.batch>s.batch", "s.images>r.images", "p.images>r.after", "k.images>r.after", max_parallel=2)
fl = save("Fluxo", F)["uuid"]
c, r = launch(fl)
ok(c == 200, "execução lançada", r)
R1 = r["uuid"]
g, n = get(R1)
ok(n["d"]["status"] == "done" and n["d"]["output"]["images"]["n"] == 20 and queued() == ["pkgrounding.batch", "pkmedia.prepare"] and n["k"]["status"] == "pending", "20 imagens sem as de teste; dois nós ao mesmo tempo, o terceiro espera a vez", (queued(), {k: v["status"] for k, v in n.items()}))
work("pkmedia")
sync()
g, n = get(R1)
ok(n["p"]["status"] == "done" and "pkvlm.batch" in queued(), "assim que um acaba, começa o seguinte", queued())
g, n = drive(R1)
ok({k: v["status"] for k, v in n.items()} == {"d": "done", "p": "done", "g": "done", "k": "done", "s": "done", "r": "waiting"} and g["run"]["status"] == "running", "tudo feito, à espera da revisão humana", {k: (v["status"], v["error"], v["stop"]) for k, v in n.items()})
ok(n["g"]["output"]["images"]["n"] == 19 and n["s"]["output"]["images"]["n"] == 19 and n["g"]["result"]["n"] == 29, "a imagem sem objectos não segue; as caixas detectadas são segmentadas", (n["g"]["output"], n["s"]["output"], n["g"]["result"]))
an = sql("SELECT type, status, origin, COUNT(*) AS n FROM aiimg_annotations WHERE dataset_id=%d GROUP BY type, status, origin" % DS)
ok({(a["type"], a["status"]) for a in an} >= {("bbox", "pending"), ("classification", "pending")} and all(a["status"] == "pending" and a["origin"] == "model" for a in an), "os resultados são propostas por validar", an)
e = [json.loads(a["data_json"]) for a in sql("SELECT data_json FROM aiimg_annotations WHERE dataset_id=%d AND type='classification' LIMIT 1" % DS)][0]
ok(e["ext"]["pipeline"]["run"] == R1 and e["ext"]["pipeline"]["node"] == "k", "cada classificação diz que execução a propôs", e)
ok(not any(x in json.dumps(sql("SELECT image_sha256 FROM aiimg_annotations")) for x in SH[20:24]), "nenhum modelo tocou nas imagens de teste")
task = one("SELECT id FROM aiimg_wf_tasks")
sql("UPDATE aiimg_wf_items SET state='approved' WHERE task_id=%d AND sha256 IN (SELECT sha256 FROM aiimg_wf_items WHERE task_id=%d ORDER BY pos LIMIT 4)" % (task, task))
sync()
ok(get(R1)[1]["r"]["progress"] == {"done": 4, "total": 19}, "o progresso da revisão vê-se na execução", get(R1)[1]["r"])
sql("UPDATE aiimg_wf_items SET state='approved' WHERE task_id=%d" % task)
sync()
g, n = get(R1)
ok(g["run"]["status"] == "done" and n["r"]["output"]["images"]["n"] == 19, "acabada a revisão, a execução termina", g["run"])
c, v = api(VIEW, "pl_provenance", {"uuid": R1})
q = {x["node"]: x for x in v["nodes"]}
ok(c == 200 and v["format"] == "pk-pipeline-run/1" and v["pipeline"]["sha256"] == g["run"]["sha256"] and v["pipeline"]["document"]["nodes"] and q["g"]["params"]["model"] == MOD["detect"] and q["g"]["jobs"][0]["status"] == "completed" and q["g"]["jobs"][0]["run_id"] and q["s"]["depends_on"] == [{"node": "g", "port": "batch", "as": "batch"}]
   and len(q["g"]["images_sha256"]) == 64 and {x["kind"] for x in q["s"]["references"]} == {"sam3"}, "proveniência: documento, modelos, entradas, tarefas e saídas de cada nó", q.get("g"))
ok(json.load(open("%s/ai-experiments/pipelines/%s/run-0.json" % (S3, R1), encoding="utf-8"))["run"] == R1, "a proveniência fica também no MinIO")
gb = [x["ref"] for x in n["g"]["refs"]][0]
ok(api(RES, "pl_origin", {"ref": gb})[1]["origin"][0]["run"] == R1 and api(OUT, "pl_origin", {"ref": gb})[1]["origin"] == [], "de um lote chega-se à execução que o fez")

# ── cache ──
sql("UPDATE aiimg_wf_tasks SET status='closed'")
k0 = len(RUN)
R2 = launch(fl)[1]["uuid"]
g, n = drive(R2)
ok(all(n[k]["cached"] == R1 for k in "gks") and "pkgrounding.batch" not in RUN[k0:] and "pksam3.batch" not in RUN[k0:] and n["r"]["status"] == "waiting", "mesmas entradas, modelo e parâmetros: aproveita-se o resultado", ({k: (v["status"], v["cached"]) for k, v in n.items()}, RUN[k0:]))
v = {x["node"]: x for x in api(RES, "pl_provenance", {"uuid": R2})[1]["nodes"]}
ok(v["g"]["reused_from"] == {"run": R1, "node": "g"} and v["g"]["jobs"], "a proveniência aponta para a execução original")
ok(api(RES, "pl_cancel", uuid=R2)[0] == 200 and get(R2)[0]["run"]["status"] == "cancelled", "cancelar enquanto espera por pessoas")
g, n = drive(launch(fl)[1]["uuid"])
ok(g["run"]["status"] == "done" and "noutra tarefa aberta" in (n["r"]["stop"] or ""), "imagens que já estão a ser revistas não abrem outra tarefa, e não é uma falha", n["r"])
sql("UPDATE aiimg_wf_tasks SET status='closed'")
g1 = save("Só detectar", D0)["uuid"]
R3 = launch(g1, no_cache=True)[1]["uuid"]
ok(queued() == ["pkgrounding.batch"], "sem cache, a pedido", queued())

# ── cancelamento ──
ok(api(OWNER, "pl_cancel", uuid=R3)[0] == 403 and api(RES, "pl_cancel", uuid=R3)[0] == 200 and queued() == [] and get(R3)[1]["g"]["status"] == "cancelled" and api(RES, "pl_cancel", uuid=R3)[0] == 409, "cancelar pára as tarefas no Job Manager; só quem lançou, ou um administrador")
sync()
ok(queued() == [] and one("SELECT COUNT(*) FROM aiimg_pl_runs WHERE status='running'") == 0, "nada mais se lança depois")

# ── falhas ──
D2 = copy.deepcopy(D0)
D2["nodes"].append(nd("s", "segment", model=MOD["segment"]))
D2["nodes"].append(nd("p", "prepare"))
D2["edges"] += [ed("g.batch", "s.batch"), ed("d.images", "p.images")]
D2["nodes"][1]["params"]["box_threshold"] = .4
f1 = save("Falhas", D2)["uuid"]
FAIL["pkgrounding.batch"] = 1
R4 = launch(f1)[1]["uuid"]
work(), sync()
g, n = get(R4)
ok(n["g"]["status"] == "pending" and n["g"]["retry_at"] and "falha de teste" in n["g"]["error"] and g["run"]["status"] == "running", "uma tarefa que cai volta a tentar-se sozinha, com intervalo", n["g"])
sql("UPDATE aiimg_pl_nodes SET next_at=0")
FAIL["pkgrounding.batch"] = 1
sync(), work(), sync()
g, n = drive(R4)
ok({k: v["status"] for k, v in n.items()} == {"d": "done", "g": "failed", "s": "skipped", "p": "done"} and g["run"]["status"] == "failed" and n["g"]["attempt"] == 2, "esgotadas as tentativas: falha o nó, saltam-se os que dependem dele, o outro ramo acaba", {k: (v["status"], v["error"]) for k, v in n.items()})
k0 = len(RUN)
ok(api(VIEW, "pl_resume", uuid=R4)[0] == 403 and api(RES, "pl_resume", uuid=R4)[0] == 200, "retomar")
g, n = drive(R4)
ok(g["run"]["status"] == "done" and RUN[k0:] == ["pkgrounding.batch", "pksam3.batch"] and g["run"]["resumed"] == 1, "ao retomar só corre o que faltava", (g["run"], RUN[k0:]))
ok(api(RES, "pl_resume", uuid=R4)[0] == 409, "uma execução concluída não se retoma")
raw(do="refuse", code=429, n=1)
x = copy.deepcopy(D0)
x["nodes"][1]["params"]["box_threshold"] = .41
f2 = save("Cheio", x)["uuid"]
R5 = launch(f2)[1]["uuid"]
g, n = get(R5)
ok(n["g"]["status"] == "pending" and n["g"]["retry_at"] and n["g"]["attempt"] == 0, "limite de tarefas atingido: espera a vez, sem gastar tentativas", n["g"])
sql("UPDATE aiimg_pl_nodes SET next_at=0")
raw(do="refuse", code=422, n=1)
sync()
g, n = get(R5)
ok(n["g"]["status"] == "failed" and "recusado" in n["g"]["error"], "um pedido recusado por ser inválido não se repete", n["g"])
R6 = launch(save("Preso", dict(x, settings={"cache": False}))["uuid"])[1]["uuid"]
sql("UPDATE aiimg_pl_nodes SET status='starting', updated_at='2020-01-01 00:00:00' WHERE node='g' AND run_id=(SELECT id FROM aiimg_pl_runs WHERE uuid='%s')" % R6)
sync()
ok(get(R6)[1]["g"]["status"] == "failed" and "interrompido" in get(R6)[1]["g"]["error"], "um arranque que morreu a meio não se repete às cegas", get(R6)[1]["g"])
sql("UPDATE jobs SET status='cancelled' WHERE status='queued'")
stp = copy.deepcopy(x)
stp["nodes"] += [nd("p", "prepare"), nd("q", "prepare")]
stp["edges"] += [ed("d.images", "p.images"), ed("p.images", "q.images")]
stp["settings"] = {"on_fail": "stop", "retries": 0, "cache": False}
R7 = launch(save("Parar tudo", stp)["uuid"])[1]["uuid"]
FAIL["pkgrounding.batch"] = 1
work("pkgrounding")
sync()
g, n = drive(R7)
ok(g["run"]["status"] == "failed" and n["g"]["status"] == "failed" and (n["q"]["status"] in ("skipped", "done")), "«parar tudo» quando um nó falha", {k: v["status"] for k, v in n.items()})
sql("UPDATE aiimg_mr_versions SET status='retired' WHERE model_id='%s'" % MOD["detect"]["id"])
c, r = launch(f1)
ok(c == 422 and "não está aprovado" in r, "um modelo retirado do registo já não corre, nem pela cache", (c, r))
sql("UPDATE aiimg_mr_versions SET status='approved' WHERE model_id='%s'" % MOD["detect"]["id"])

# ═════════ embeddings, semelhança, active learning ═════════
E = doc([nd("d", "dataset", limit=3), nd("e", "embed", model=MOD["embed"]), nd("q", "similar", k=10), nd("a", "active", strategies=["diversity"], budget=5)], "d.version>e.version", "d.images>q.images", "e.index>q.index", "e.index>a.index", "d.version>a.version")
R8 = launch(save("Escolher", E)["uuid"])[1]["uuid"]
for _ in range(4):
    work("pkdino"), sync()
g, n = get(R8)
ok(n["e"]["status"] == "done" and n["e"]["output"]["index"]["index_version_id"] and n["q"]["status"] == "done" and n["q"]["output"]["images"]["n"] == 5, "embeddings, índice e parecidas da mesma versão, sem a de teste nem a de fora", {k: (v["status"], v["error"], v["output"]) for k, v in n.items()})
cy = sql("SELECT * FROM aiimg_al_cycles")
ok(n["a"]["status"] == "running" and len(cy) == 1 and json.loads(cy[0]["config_json"])["task"]["auto"] is False and "pkactive.select" in " ".join(queued()), "o Active Learning recebe o índice, e a tarefa de revisão fica para o nó próprio", (n["a"], queued()))
api(RES, "pl_cancel", uuid=R8)
ok(one("SELECT status FROM aiimg_al_cycles") == "cancelled" and queued() == [], "cancelar o pipeline cancela o ciclo")

# ═════════ importação ═════════
NEW = [image(100 + i, "outro") for i in range(3)]
IMPORT["shas"] = SH[:2] + NEW
I = doc([nd("i", "import", collection="Voo", source="path", path="novo"), nd("g", "detect", model=MOD["detect"], prompts=PR)], "i.images>g.images")
ip = save("Importar", I)["uuid"]
R9 = launch(ip)[1]["uuid"]
g, n = drive(R9)
ok(g["run"]["status"] == "done" and n["i"]["output"]["images"]["n"] == 3 and n["g"]["result"]["images"] == 3, "importa para a colecção existente e seguem só as imagens novas", {k: (v["status"], v["error"], v["stop"], v["output"]) for k, v in n.items()})
R10 = launch(ip)[1]["uuid"]
g, n = drive(R10)
ok(g["run"]["status"] == "done" and n["i"]["stop"] and n["g"]["status"] == "skipped", "sem imagens novas não se faz nada, e não é uma falha", {k: (v["status"], v["stop"], v["error"]) for k, v in n.items()})

# ═════════ treino: publicar, treinar, avaliar, exportar, destilar ═════════
DT, VT = dataset("Treino", (("train", SH[:12]), ("val", SH[12:20]), ("test", SH[20:28])))
for k, x in enumerate(SH[:28]):
    if k != 14:
        put(DT, x, [("t%d" % k, 7, B1)] + ([("f%d" % k, 2, B2)] if k % 2 else []))
        api(OWNER, "an_review", dataset_id=DT, uids=["t%d" % k, "f%d" % k][:1 + k % 2], decision="validated")
sql("UPDATE aiimg_annotations SET status='validated', category='validated' WHERE dataset_id=%d AND is_current=1" % DT)
tp = dict(base=MOD["yolo"], epochs=3, imgsz=640, batch=8, assume_complete=True)
G = doc([nd("d", "dataset"), nd("u", "publish", notes="do pipeline"), nd("t", "train", **tp), nd("v", "evaluate", min_ap50=.2), nd("x", "export", variants=["onnx"])], "d.version>u.version", "u.version>t.dataset", "t.model>v.model", "v.model>x.model")
gt = save("Treinar", G)["uuid"]
who = OWNER   # publicar é da dona do projecto, não do investigador
c, q = api(RES, "pl_check", uuid=gt, version_id=VT)
ok(any("publicar" in p["msg"] for p in q["problems"]) and api(RES, "pl_run", uuid=gt, version_id=VT, confirm=q["token"])[0] == 422, "sem permissão para publicar, não se lança", q)
c, q = api(who, "pl_check", uuid=gt, version_id=VT)
t = " ".join(x["text"] for x in q["needs"])
ok(c == 200 and "publica" in t and "Aceitas a licença AGPL" in t and api(who, "pl_run", uuid=gt, version_id=VT)[0] == 409 and api(who, "pl_run", uuid=gt, version_id=VT, confirm="0" * 64)[0] == 409, "publicar e treinar pedem confirmação, presa a esta versão e a este dataset", (c, q))
c, r = launch(gt, who, VT)
ok(c == 200, "treino lançado", r)
RT = r["uuid"]
g, n = get(RT, who)
ok(n["u"]["status"] == "done" and one("SELECT status FROM aiimg_ds_versions WHERE id=%d" % VT) == "published", "a versão é publicada pelo módulo dos datasets", n["u"])
for _ in range(16):
    work(), sync()
    g, n = get(RT, who)
    if g["run"]["status"] != "running":
        break
ok(g["run"]["status"] == "done" and n["t"]["output"]["model"]["model_version"] and n["v"]["output"]["report"]["val"]["ap50"] > .2 and n["v"]["output"]["report"]["test"] is None and n["x"]["output"]["export"]["variants"] == ["onnx"], "treinar, avaliar na validação e exportar", {k: (v["status"], v["error"], v["stop"], v["output"]) for k, v in n.items()})
cf = json.loads(one("SELECT confirm_json FROM aiimg_pl_runs WHERE uuid='%s'" % RT))
ok(cf["by"] == who and cf["needs"] and one("SELECT COUNT(*) FROM aiimg_tr_jobs WHERE kind='test'") == 0, "fica registado quem confirmou; o teste não foi usado", cf)
v = {x["node"]: x for x in api(who, "pl_provenance", {"uuid": RT})[1]["nodes"]}
ok(len(v["t"]["jobs"]) >= 2 and v["x"]["references"][0]["kind"] == "export", "as tarefas do treino e da avaliação entram na proveniência", v["t"]["jobs"])
gd2 = api(who, "pl_get", {"uuid": gt})[1]["document"]
i0 = [i for i, z in enumerate(gd2["nodes"]) if z["op"] == "evaluate"][0]
gd2["nodes"][i0]["params"].update(min_ap50=1.0 if n["v"]["output"]["report"]["val"]["ap50"] < 1 else .999, errors=False)
if n["v"]["output"]["report"]["val"]["ap50"] < .999:
    save("Exigente", gd2, who)
    RX = launch(save("Exigente 2", gd2, who)["uuid"], who, VT)[1]["uuid"]
    g, m = drive(RX)
    ok(g["run"]["status"] == "done" and m["t"]["cached"] and m["x"]["status"] == "skipped" and "abaixo do mínimo" in m["v"]["stop"], "abaixo do mínimo não se exporta, e o treino igual não se repete", {k: (v["status"], v["stop"], v["cached"]) for k, v in m.items()})
VP = one("SELECT MAX(id) FROM aiimg_ds_versions WHERE dataset_id=%d AND status='published'" % DT)
K = doc([nd("d", "dataset", which="published"), nd("t", "train", **tp), nd("s", "distill", student=MOD["yolo"], pseudo=False, method="features", epochs=2, batch=8, assume_complete=True)], "d.version>t.dataset", "d.version>s.dataset", "t.model>s.teacher")
c, r = launch(save("Destilar", K, who)["uuid"], who, VP)
ok(c == 200, "destilação lançada", r)
g, n = drive(r["uuid"], 20)
sp = json.load(open("%s/ai-experiments/training/%s/request/spec.json" % (S3, n["s"]["output"]["model"]["training"]), encoding="utf-8")) if n["s"]["output"] else {}
ok(g["run"]["status"] == "done" and n["t"]["cached"] and sp.get("distill", {}).get("method") == "features" and sp["distill"]["teacher"]["id"] == n["t"]["output"]["model"]["model_id"], "o modelo treinado no pipeline serve de professor à destilação", {k: (v["status"], v["error"]) for k, v in n.items()})
FAIL["pkyolo.train"] = 1
K2 = doc([nd("d", "dataset", which="published"), nd("t", "train", **dict(tp, epochs=4))], "d.version>t.dataset", retries=0)
u = launch(save("Treino que cai", K2, who)["uuid"], who, VP)[1]["uuid"]
g, n = drive(u)
tid = [x["ref"] for x in n["t"]["refs"]][0]
sql("INSERT INTO aiimg_store_objects (bucket, okey, key_hash, sha256, size, name, created_by) VALUES ('ai-experiments','training/%s/runx/checkpoints/e0002/meta.json','k','%s',1,'c',%d)" % (tid, "d" * 64, who))
c, r = api(who, "pl_resume", uuid=u)
g, n = get(u, who)
ok(c == 200 and [x["ref"] for x in n["t"]["refs"]] == [tid] and one("SELECT resumed_from FROM aiimg_tr_jobs ORDER BY id DESC LIMIT 1"), "retomar um treino continua do checkpoint, não cria outro treino", (r, n["t"], sql("SELECT * FROM aiimg_tr_jobs ORDER BY id DESC LIMIT 1")))
api(who, "pl_cancel", uuid=u)
ok(one("SELECT status FROM aiimg_tr_runs WHERE uuid='%s'" % tid) == "cancelled", "cancelar o pipeline cancela o treino")

# ═════════ agente ═════════
AG = save("Agente", doc([nd("d", "dataset"), nd("a", "agentic", instruction="Anota os cachos", detect=MOD["detect"], approve="auto")], "d.version>a.version"))["uuid"]
c, q = api(RES, "pl_check", uuid=AG, version_id=V)
ok("sem esperar" in q["needs"][0]["text"], "um agente que corre sozinho pede confirmação", q)
u = launch(AG)[1]["uuid"]
ar = sql("SELECT * FROM aiimg_ag_runs ORDER BY id DESC LIMIT 1")[0]
cg = json.loads(ar["config_json"])
ok(get(u)[1]["a"]["status"] == "running" and not {"train", "publish_dataset", "request_review"} & set(cg["tools"]), "o agente não publica, não treina nem cria tarefas: são nós próprios", cg)
sql("UPDATE aiimg_ag_runs SET status='awaiting'")
sync()
ok(get(u)[1]["a"]["status"] == "waiting" and "aprova" in get(u)[1]["a"]["wait"], "mostra quando o agente espera aprovação", get(u)[1]["a"])
api(RES, "pl_cancel", uuid=u)
ok(one("SELECT status FROM aiimg_ag_runs ORDER BY id DESC LIMIT 1") == "cancelled", "cancelar o pipeline cancela o agente")

# ═════════ disparos automáticos ═════════
wh = lambda f, **c_: raw(do="pl_when", c=c_, **{"from": f})[1]
ok(wh("2026-03-02 10:00", every="day", at="09:30") == "2026-03-03 09:30" and wh("2026-03-02 08:00", every="day", at="09:30") == "2026-03-02 09:30" and wh("2026-03-02 10:00", every="week", at="09:30", days=[1, 5]) == "2026-03-06 09:30" and wh("2026-03-06 09:30", every="week", at="09:30", days=[5]) == "2026-03-13 09:30"
   and wh("2026-03-02 10:00", every="hours", hours=6) == "2026-03-02 16:00", "próxima hora: diária, semanal e de N em N horas")
trig = lambda u, kind, cfg, uid=RES, **k: api(uid, "pl_trigger_save", uuid=u, version_id=V, kind=kind, config=cfg, confirm=(api(uid, "pl_check", uuid=u, version_id=V)[1] or {}).get("token", "") if uid != VIEW else "", **k)
ok(trig(g1, "schedule", {"every": "day", "at": "25:00"})[0] == 422 and trig(g1, "cron", {})[0] == 422 and trig(g1, "schedule", {"every": "day", "at": "03:00"}, VIEW)[0] == 403 and trig(g1, "data", {})[0] == 422, "disparos inválidos, sem permissão ou sem o nó de imagens novas: recusados")
c, r = trig(g1, "schedule", {"every": "day", "at": "03:00"})
ok(c == 200 and r["next_at"].endswith("03:00:00"), "horário activado", (c, r))
runs = lambda u: api(RES, "pl_runs", {"uuid": u})[1]["runs"]
n0 = len(runs(g1))
sync()
ok(len(runs(g1)) == n0, "antes da hora não corre")
sql("UPDATE aiimg_pl_triggers SET next_at=1")
sync()
z = runs(g1)
ok(len(z) == n0 + 1 and z[0]["source"] == "schedule" and z[0]["by"] == "inv" and one("SELECT next_at FROM aiimg_pl_triggers") > 1e9, "chegada a hora, corre em nome de quem activou, e marca a próxima", z[:1])
sql("UPDATE aiimg_pl_triggers SET next_at=1")
sql("UPDATE aiimg_pl_runs SET status='running' WHERE uuid='%s'" % z[0]["uuid"])
sql("UPDATE aiimg_pl_nodes SET status='waiting' WHERE run_id=(SELECT id FROM aiimg_pl_runs WHERE uuid='%s')" % z[0]["uuid"])
sql("UPDATE aiimg_pl_runs SET lock_until=99999999999 WHERE uuid='%s'" % z[0]["uuid"])
sync()
t = api(RES, "pl_get", {"uuid": g1})[1]["triggers"][0]
ok(len(runs(g1)) == n0 + 1 and "ainda decorre" in t["error"], "com a anterior a decorrer não se lança outra", t)
sql("UPDATE aiimg_pl_runs SET lock_until=0, status='done' WHERE uuid='%s'" % z[0]["uuid"])
ok(api(RES, "pl_trigger_off", trigger=t["uuid"])[0] == 200 and not api(RES, "pl_get", {"uuid": g1})[1]["triggers"][0]["enabled"], "desligar")
c, q = api(who, "pl_check", uuid=gt, version_id=VP)
ok(api(who, "pl_trigger_save", uuid=gt, version_id=VP, kind="schedule", config={"every": "hours", "hours": 24})[0] == 409, "um treino periódico só se activa com confirmação explícita")

ND = copy.deepcopy(D0)
ND["nodes"][0]["params"] = {"images": "new", "limit": 2}
np = save("Imagens novas", ND)["uuid"]
CX = api(RES, "collection_save", project_id=P, name="Câmara", modality="rgb")[1]["id"]
c, r = trig(np, "data", {"min_images": 3, "quiet_min": 0, "collection_id": CX})
ok(c == 200, "à espera de dados novos", r)
tick = lambda: (sql("UPDATE aiimg_pl_triggers SET next_at=1 WHERE enabled=1"), sync())
tick()
ok(runs(np) == [], "o que já lá estava não conta como novo", api(RES, "pl_get", {"uuid": np})[1]["triggers"])
X = [image(200 + i, "camara") for i in range(5)]
sql("UPDATE aiimg_store_objects SET name=name || '-ja' WHERE sha256 IN (%s)" % ",".join("'%s'" % h for h in X[2:]))
api(RES, "collection_import", id=CX, mode="store", prefix="camara/200")
api(RES, "collection_import", id=CX, mode="store", prefix="camara/201")
tick()
ok(runs(np) == [] and api(RES, "pl_get", {"uuid": np})[1]["triggers"][0]["waiting"] == 2, "abaixo do mínimo espera por mais", api(RES, "pl_get", {"uuid": np})[1]["triggers"][0])
api(RES, "collection_import", id=CX, mode="store", prefix="camara/")
tick()
z = runs(np)
ok(len(z) == 1 and z[0]["source"] == "data", "chegaram imagens suficientes à colecção: entram no dataset e o pipeline corre", (z, api(RES, "pl_get", {"uuid": np})[1]["triggers"][0]))
g, n = drive(z[0]["uuid"])
ok(n["d"]["output"]["images"]["n"] == 2 and g["run"]["status"] == "done", "trata até ao limite por execução", n["d"])
tick()
z = runs(np)
ok(len(z) == 2, "o que sobrou fica para a execução seguinte", z)
FAIL["pkgrounding.batch"] = 2
work(), sync(), sql("UPDATE aiimg_pl_nodes SET next_at=0"), sync(), work(), sync()
FAIL.clear()
ok(runs(np)[0]["status"] == "failed", "falhou", runs(np)[0])
tick()
ok(len(runs(np)) == 2, "depois de uma falha não insiste com as mesmas imagens")
api(RES, "pl_resume", uuid=runs(np)[0]["uuid"])
drive(runs(np)[0]["uuid"])
u = launch(np)[1]["uuid"]
g, n = drive(u)
ok(n["d"]["output"]["images"]["n"] == 1, "cada imagem é tratada uma só vez; à mão trata a que falta", n["d"])
g, n = drive(launch(np)[1]["uuid"])
ok(n["d"]["stop"] == "Não há imagens novas" and n["g"]["status"] == "skipped" and g["run"]["status"] == "done", "sem imagens novas termina logo", n["d"])
api(OWNER, "project_member", id=P, user_id=RES, role="viewer")
api(OWNER, "project_member", id=P, user_id=RES, role="")
sql("DELETE FROM aiimg_project_members WHERE user_id=%d" % RES)
sql("UPDATE aiimg_pl_triggers SET kind='schedule', config_json='{\"every\":\"hours\",\"hours\":1}' WHERE enabled=1")
for _ in range(4):
    tick()
t = api(OWNER, "pl_get", {"uuid": np})[1]["triggers"][0]
ok(not t["enabled"] and "3 falhas" in t["error"], "se quem activou perder o acesso ao projecto, o disparo desliga-se", t)
ok(api(OWNER, "pl_archive", uuid=PL)[0] == 200 and PL not in [x["uuid"] for x in api(OWNER, "pl_list", {"project_id": P})[1]["pipelines"]] and api(OWNER, "pl_get", {"uuid": PL})[0] == 200, "arquivar não apaga nada")

php.stdin.close()
print("\n%d falha(s)" % len(FAILS) if FAILS else "\nTUDO OK")
sys.exit(1 if FAILS else 0)
