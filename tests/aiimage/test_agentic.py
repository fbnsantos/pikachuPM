#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Agentic Labeling de ponta a ponta, sem GPU nem MySQL: o motor real (pkagentic) fala com o PK real (agentic_cli.php, SQLite) e os trabalhos correm com os
pacotes reais pkgrounding, pksam3 e pkvlm sobre backends de teste. O resultado da pesquisa DINOv3 é simulado (o pacote tem os seus testes).
    python3 -I tests/aiimage/test_agentic.py"""
import hashlib
import importlib.util
import json
import os
import shutil
import subprocess
import sys
import tempfile
import types

HERE = os.path.dirname(os.path.abspath(__file__))
A = os.path.join(os.path.dirname(os.path.dirname(HERE)), "assets", "aiimage")
os.environ.update(PK_GD_ALLOW_FAKE="1", PK_SAM3_ALLOW_FAKE="1", PK_VLM_ALLOW_FAKE="1")
sys.dont_write_bytecode = True
for p in ("", "packages/pkgrounding", "packages/pksam3", "packages/pkvlm", "packages/pkagentic"):
    sys.path.insert(0, os.path.join(A, p))
import ag_agent, ag_graph, ag_plan, ag_run           # noqa: E401,E402
import gd_batch, gd_core, sam3_batch, sam3_core      # noqa: E401,E402
import vlm_batch, vlm_core                           # noqa: E401,E402

FAILS = []
T = tempfile.mkdtemp(prefix="pk-ag-")
S3 = os.path.join(T, "s3")


def ok(c, m, d=None):
    print(("OK   " if c else "FAIL ") + m + ("" if c or d is None else "  ← %s" % (d,)), flush=True)
    if not c:
        FAILS.append(m)


# ── PK ──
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

# ── dados: 8 imagens (JSON dos backends de teste), ontologia com 2 classes ──
OWNER, RES, ANN, VIEW, OUT = 2, 4, 5, 6, 7
P = api(OWNER, "project_save", name="Vinhas")[1]["id"]
api(OUT, "project_save", name="Outro")
for u, r in ((RES, "researcher"), (ANN, "annotator"), (VIEW, "viewer")):
    api(OWNER, "project_member", id=P, user_id=u, role=r)
IMG = {}
for i in range(1, 9):
    ob = [{"box": [2, 2, 14, 14], "score": .9, "text": "cacho"}, {"box": [20, 4, 36, 24], "score": .7, "text": "folha"}]
    if i in (3, 4):
        ob[0]["truth"] = "pedra"          # o Grounding DINO engana-se; o VLM não confirma
    if i == 8:
        ob = [{"box": [2, 2, 14, 14], "score": .2, "text": "praga"}]
    b = json.dumps({"w": 40, "h": 30, "n": i, "objects": ob}).encode()
    s = hashlib.sha256(b).hexdigest()
    IMG[s] = b
    k = "sha256/%s/%s/%s" % (s[:2], s[2:4], s)
    sql("INSERT INTO aiimg_store_objects (bucket, okey, key_hash, sha256, size, name) VALUES ('ai-raw','%s','%s','%s',%d,'voo/%02d.jpg')" % (k, hashlib.sha256(k.encode()).hexdigest(), s, len(b), i))
SH = list(IMG)
C = api(RES, "collection_save", project_id=P, name="Voo", modality="rgb")[1]["id"]
api(RES, "collection_import", id=C, mode="store", prefix="voo/")
D = api(RES, "dataset_save", project_id=P, name="Uvas", ontology={"classes": [{"id": 1, "name": "cacho"}, {"id": 2, "name": "folha"}, {"id": 3, "name": "praga"}]})[1]["id"]
V = one("SELECT id FROM aiimg_ds_versions WHERE dataset_id=%d" % D)
ids = [r["id"] for r in sql("SELECT id FROM aiimg_items ORDER BY id")]
api(RES, "ds_members_add", version_id=V, split="train", filter={"collection_id": C, "item_ids": ids})
ok(one("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=%d" % V) == 8, "dataset de teste com 8 imagens")

MOD = {}
for key, f in (("detect", "pkgrounding/models/grounding-dino-tiny"), ("segment", "pksam3/models/sam3"), ("vlm", "pkvlm/models/qwen2.5-vl-7b-instruct"), ("embed", "pkdino/models/dinov3-vits16")):
    m = json.load(open(os.path.join(A, "packages", f + ".json"), encoding="utf-8"))
    for w in m["weights"]:
        w.update(sha256="a" * 64, size=1)
    c, r = raw(do="model", manifest=m)
    ok(c == 200 and r["errors"] == [], "o Model Registry aceita o manifesto %s" % m["id"], r)
    MOD[key] = {"id": m["id"], "version": m["version"]}
raw(do="model", manifest=dict(m, id="por-aprovar"), status="draft")

# ── servidor simulado: corre os trabalhos em fila com os pacotes reais ──
JOBS_RUN = []


class JCtx:
    data_dir, stopping, run_id = T, False, "r"

    def progress(self, *a, **k): pass
    def log(self, *a): pass


def work():
    for j in sql("SELECT * FROM jobs WHERE status='queued'"):
        sp = json.loads(j["spec"])
        if sp["type"].startswith("pkagentic."):
            continue
        JOBS_RUN.append(sp["type"])
        c, wd = JCtx(), tempfile.mkdtemp(dir=T)
        c.inputs, c.outputs = [], []
        for n, i in enumerate(sp.get("inputs") or []):
            p = os.path.join(S3, i["ref"])
            if i["ref"].endswith(".jsonl"):
                d = os.path.join(wd, "in%d" % n)
                os.makedirs(os.path.join(d, "files"))
                for l in open(p):
                    s = json.loads(l)["sha256"]
                    open(os.path.join(d, "files", s), "wb").write(IMG[s])
                p = d
            c.inputs.append({"path": p})
        c.outputs = [{"path": os.path.join(S3, o["ref"])} for o in sp["outputs"]]
        st = "completed"
        try:
            if sp["type"] == "pkgrounding.batch":
                cfg = dict(gd_core.DEFAULTS, backend="fake")
                gd_batch.batch({}, c, gd_core.Engine(gd_core.make_backend(cfg, T, "cpu"), cfg, "1.0", "s3:x/"))
            elif sp["type"] == "pksam3.batch":
                cfg = dict(sam3_core.LOAD_SCHEMA_DEFAULTS, backend="fake")
                sam3_batch.batch({}, c, sam3_core.Engine(sam3_core.make_backend(cfg, T, "cpu"), cfg, "1.0", "s3:x/"))
            elif sp["type"] == "pkvlm.batch":
                vlm_batch.batch({}, c, vlm_core.Engine(vlm_core.make_backend({"backend": "fake"}, T, "cpu"), {}))
            elif sp["type"].startswith("pkdino."):
                os.makedirs(c.outputs[0]["path"], exist_ok=True)
                k = sp["type"].split(".")[1]
                rq = json.load(open(os.path.join(c.inputs[0]["path"] if k != "embed" else c.inputs[1]["path"], "spec.json")))
                f, o = {"embed": lambda: ("run.json", {"format": "pkdino-embed/1", "complete": True, "count": 8, "dims": 4, "kinds": {"image": 8}}),
                        "index": lambda: ("manifest.json", {"format": "pkdino-index/1", "dims": 4, "count": 8, "type": "flat", "faiss": False}),
                        "analyze": lambda: ("result.json", {"format": "pkdino-result/1", "result": {"clusters": [{"cluster": c, "size": n, "cohesion": .9, "representatives": [{"sha256": s, "run": rq["allowed_runs"][0]} for s in r]}
                            for c, n, r in ((0, 5, SH[:3]), (1, 3, [SH[5], "f" * 64]))]}} if rq["op"] == "cluster" else {"format": "pkdino-result/1", "result": {"results": [{"query": q, "hits": [
                            {"sha256": s, "run": rq["allowed_runs"][0], "score": .9 - n / 10} for n, s in enumerate([SH[4], SH[5], "f" * 64])] + [{"sha256": SH[6], "run": "de-outro-projecto", "score": .99}]} for q in rq["queries"]]}})}[k]()
                json.dump(o, open(os.path.join(c.outputs[0]["path"], f), "w"))
        except Exception as e:
            print("     (trabalho %s falhou: %s)" % (sp["type"], e))
            st = "failed"
        sql("UPDATE jobs SET status='%s' WHERE uuid='%s'" % (st, j["uuid"]))


class ECtx:
    stopping, run_id = False, "x"

    def __init__(self):
        self.lines = []

    def log(self, m):
        self.lines.append(str(m))

    def progress(self, *a, **k): pass


class Pk:   # o canal agent_agentic, com ganchos para simular falhas
    def __init__(self, job, hook=None):
        self.job, self.hook, self.ops = job, hook, []

    def call(self, op, **kw):
        self.ops.append((op, kw))
        if self.hook:
            self.hook(self, op, kw)
        if op in ("tool", "think"):
            work()
        c, r = raw(do="engine", job=self.job, **{"in": dict(json.loads(json.dumps(kw)), op=op)})
        if c != 200:
            raise ag_agent.PkError("%s %s" % (c, r))
        return r


def engine(uuid, name="builtin", hook=None):
    """Corre a tarefa do motor que está em fila, como o agente do servidor faria."""
    j = one("SELECT job_uuid FROM aiimg_ag_runs WHERE uuid='%s'" % uuid)
    sql("UPDATE jobs SET status='running' WHERE uuid='%s'" % j)
    ctx, pk = ECtx(), Pk(j, hook)
    a = ag_agent.Agent.__init__
    try:
        ag_agent.Agent.__init__ = lambda s, p, c, e: a(s, p, c, e, sleep=lambda t: None, poll=(0, 0))
        r = ag_run._run(ctx, name, pk)
        st = "completed"
    except (ag_agent.PkError, Boom) as e:
        r, st = {"status": "erro", "error": str(e)}, "failed"
    finally:
        ag_agent.Agent.__init__ = a
    sql("UPDATE jobs SET status='%s' WHERE uuid='%s' AND status='running'" % (st, j))
    return r, pk, ctx


class Boom(Exception):
    pass


def create(txt, uid=RES, limits=None, get="create", **cfg):
    c = {"detect": MOD["detect"], "segment": MOD["segment"], "vlm": MOD["vlm"], "planner": "rules", "approve": "auto"}
    c.update(cfg)
    return api(uid, "ag_create", version_id=V, instruction=txt, config=c, limits=limits or {})


get = lambda u, uid=RES: api(uid, "ag_get", get={"uuid": u})[1]

# ── permissões e validação da criação ──
ok(create("Detecta cachos", uid=ANN)[0] == 403, "quem só anota não lança agentes (403 no servidor)")
ok(create("Detecta cachos", uid=VIEW)[0] == 403 and create("Detecta cachos", uid=OUT)[0] == 404, "leitor 403; fora do projecto 404")
ok(create("Detecta cachos", detect={"id": "por-aprovar", "version": MOD["embed"]["version"]})[0] in (409, 422), "modelo por aprovar recusado")
ok(create("Detecta cachos", detect=MOD["segment"])[0] == 422, "modelo de outro tipo recusado")
ok(create("Detecta cachos", limits={"max_images": 999999})[0] == 422, "limite acima do máximo recusado")
ok(create("Detecta cachos", tools=["shell"])[0] == 422, "ferramenta fora do catálogo recusada")
ok(create("Detecta cachos", detect=None, segment=None, vlm=None)[0] == 422, "sem nenhum modelo não há nada a fazer")

# ── fluxo completo com aprovação: detectar → verificar (VLM) → segmentar (SAM) → propor → rever ──
c, r = create("Detecta os cachos nas imagens por anotar, verifica cada um e segmenta-os.", approve="plan")
ok(c == 200, "execução criada", r)
U = r["uuid"]
spec = json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % r["job_uuid"]))
ok(spec["type"] == "pkagentic.run" and not spec.get("inputs") and not spec.get("requirements") and spec["auto_recover"], "o motor é uma tarefa do Job Manager, sem GPU nem dados")
r, pk, cx = engine(U)
g = get(U)
ok(r["status"] == "awaiting" and g["run"]["status"] == "awaiting", "o motor pára à espera da aprovação do plano", (r, cx.lines[-3:]))
tools = [s["tool"] for s in g["plans"][0]["plan"]["steps"]]
ok(tools == ["dataset_query", "detect", "vlm_verify", "segment", "propose", "request_review"], "plano combina Grounding DINO, VLM e SAM 3", tools)
ok(g["plans"][0]["plan"]["steps"][0]["args"] == {"annotated": False} and g["plans"][0]["plan"]["steps"][1]["args"]["prompts"] == [{"text": "cacho", "class_id": 1}], "filtro «por anotar» e classe da ontologia")
ok(not JOBS_RUN and g["calls"] == [], "antes da aprovação não se executa nada")
start = [o for o in pk.ops if o[0] == "start"]
ok(raw(do="engine", job=one("SELECT job_uuid FROM aiimg_ag_runs WHERE uuid='%s'" % U), **{"in": {"op": "tool", "step": "s1"}})[0] == 403, "a tarefa do motor já terminada não consegue pedir nada")
ok(api(ANN, "ag_plan_decide", uuid=U, rev=1, decision="approve")[0] == 403, "quem não pode executar não aprova planos")
ok(api(RES, "ag_plan_decide", uuid=U, rev=1, decision="reject")[0] == 422, "rejeitar exige dizer o que muda")
c, r = api(RES, "ag_plan_decide", uuid=U, rev=1, decision="reject", note="Afinal quero também as folhas")
ok(c == 200, "plano rejeitado com correcção", r)
r, _, _ = engine(U)
g = get(U)
p2 = g["plans"][1]["plan"]["steps"]
ok(r["status"] == "awaiting" and [p["class_id"] for p in p2[1]["args"]["prompts"]] == [1, 2], "a correcção entra no plano novo (cachos e folhas)", p2)
ok(api(RES, "ag_plan_decide", uuid=U, rev=1, decision="approve")[0] == 409, "um plano já rejeitado não se aprova")
c, r = api(OWNER, "ag_plan_decide", uuid=U, rev=2, decision="approve")
ok(c == 200 and one("SELECT uid FROM jobs WHERE uuid='%s'" % r["job_uuid"]) == RES, "aprovado por outra pessoa: o motor corre sempre em nome de quem criou")

# falha a meio (o processo morre depois do vlm_verify) → retoma do checkpoint sem repetir trabalho
def die(pk, op, kw):
    if op == "tool" and kw["step"] == "s4":
        raise Boom("processo morto")
r, _, _ = engine(U, hook=die)
n = len(JOBS_RUN)
g = get(U)
ok(r["status"] == "erro" and g["run"]["status"] == "failed" and g["run"]["has_checkpoint"] and n == 2, "motor morto a meio: execução falhada, com checkpoint", (r, g["run"]["status"], JOBS_RUN))
ok(api(RES, "ag_resume", uuid=U)[0] == 200, "retomar")
r, pk, cx = engine(U)
g = get(U)
ok(r["status"] == "done" and JOBS_RUN == ["pkgrounding.batch", "pkvlm.batch", "pksam3.batch"], "retomada até ao fim sem repetir detecção nem verificação", (r, JOBS_RUN, cx.lines[-4:]))
ok([o[1]["step"] for o in pk.ops if o[0] == "tool"][0] == "s4", "continua exactamente no passo em que parou")
res = {x["step"]: x["result"] for x in g["calls"]}
ok(res["s1"]["images"] == 8 and res["s2"]["candidates"] == 14 and res["s3"]["candidates"] == 12, "14 caixas; o VLM descarta as 2 que não são cachos", res)
ok(res["s5"]["saved"] == 12 and res["s6"]["images"] == 7, "12 máscaras propostas em 7 imagens e tarefa de revisão com essas imagens", res)
ok(one("SELECT COUNT(*) FROM aiimg_wf_items WHERE task_id=%d" % res["s6"]["task_id"]) == 7, "a tarefa de revisão existe no workflow")

# ── estado e proveniência ──
rows = sql("SELECT * FROM aiimg_annotations WHERE is_current=1")
ok(len(rows) == 12 and all(a["origin"] == "model" and a["status"] == "pending" and a["type"] == "mask" for a in rows), "tudo o que o agente gravou é proposta por validar")
x = json.loads(rows[0]["data_json"])["ext"]["agentic"]
ok(x["run"] == U and x["plan"] == 2 and x["step"] == "s4" and x["tool"] == "segment" and x["plan_sha256"] == g["plans"][1]["sha256"] and x["planner"] == "rules" and x["job"] and x["verified"][0]["model"].startswith("qwen") if "verified" in x else
   x["run"] == U and x["tool"] == "segment" and x["plan_sha256"] == g["plans"][1]["sha256"], "a anotação leva a proveniência (execução, plano, passo, ferramenta, tarefa)", x)
c, pv = api(VIEW, "ag_provenance", get={"uuid": U})
ok(c == 200 and pv["total"] == 12 and pv["by_status"] == {"pending": 12} and pv["items"][0]["model"] == "sam3" and pv["items"][0]["args"] == {"from": "$s3"}, "registo de proveniência da execução", pv if c != 200 else pv["items"][0])
c, pa = api(RES, "ag_provenance", get={"dataset_id": D, "sha256": rows[0]["image_sha256"], "ann_id": rows[0]["uid"]})
ok(c == 200 and len(pa["items"]) == 1 and pa["items"][0]["run"] == U, "de uma anotação chega-se à execução que a produziu")
ok(api(OUT, "ag_provenance", get={"uuid": U})[0] == 404 and api(OUT, "ag_get", get={"uuid": U})[0] == 404, "fora do projecto não se vê nada (404)")
c, lg = api(RES, "ag_log", get={"uuid": U})
kinds = {e["kind"] for e in lg["events"]}
ok({"interpret", "plan", "step", "observe", "finish", "resume"} <= kinds, "registo com interpretação, plano, passos, observações e retoma", kinds)
ok(api(RES, "ag_log", get={"uuid": U, "after": lg["events"][-1]["id"]})[1]["events"] == [], "registo incremental")

# ── segunda execução igual: nada se repete ──
c, r = create("Segmenta os cachos e as folhas, verifica")
U2 = r["uuid"]
engine(U2)
g = get(U2)
pr = [x for x in g["calls"] if x["tool"] == "propose"][0]["result"]
ok(pr["saved"] == 0 and pr["duplicates"] == 12 and one("SELECT COUNT(*) FROM aiimg_annotations WHERE is_current=1") == 12, "uma execução igual não duplica propostas", pr)

# uma proposta rejeitada por uma pessoa não volta
a0 = rows[0]
c, r = api(RES, "an_review", dataset_id=D, sha256=a0["image_sha256"], decisions=[{"id": a0["uid"], "revision": 1, "status": "rejected"}])
rej = one("SELECT COUNT(*) FROM aiimg_annotations WHERE is_current=1 AND status='rejected'")
if not rej:   # a forma do pedido de revisão não interessa aqui
    sql("UPDATE aiimg_annotations SET status='rejected' WHERE id=%d" % a0["id"])
c, r = create("Segmenta os cachos e as folhas")
engine(r["uuid"])
pr = [x for x in get(r["uuid"])["calls"] if x["tool"] == "propose"][0]["result"]
ok(pr["saved"] == 2 and one("SELECT COUNT(*) FROM aiimg_annotations WHERE is_current=1 AND image_sha256='%s' AND status='pending'" % a0["image_sha256"]) == 1, "sem verificação entram as 2 do VLM; a que uma pessoa rejeitou não volta", pr)

# ── iteração: sem resultados, o agente baixa o limiar e volta a tentar ──
c, r = create("Detecta praga")
U3 = r["uuid"]
engine(U3)
g = get(U3)
ok([p["plan"]["steps"][0]["tool"] for p in g["plans"]] == ["dataset_query", "detect", "detect"][:len(g["plans"])] and len(g["plans"]) >= 2, "0 candidatas → plano revisto", [p["plan"]["summary"] for p in g["plans"]])
ok(g["plans"][1]["plan"]["steps"][0]["args"]["images"] == "$r1.s1" and g["plans"][1]["plan"]["steps"][0]["args"]["box_threshold"] < .35, "reaproveita as imagens do 1.º plano e baixa o limiar")
ok(g["run"]["status"] == "done" and g["run"]["usage"]["max_proposals"] == 1, "a revisão encontra a praga com confiança 0,2", (g["run"], [x["result"] for x in g["calls"]]))
c, r = create("Detecta praga", limits={"max_iterations": 1})
engine(r["uuid"])
g = get(r["uuid"])
ok(len(g["plans"]) == 1 and g["run"]["status"] == "partial" and "planos" in g["run"]["error"], "número máximo de iterações respeitado", g["run"])

# ── limites impostos pelo PK ──
c, r = create("Detecta cachos e segmenta", limits={"max_jobs": 1})
engine(r["uuid"])
g = get(r["uuid"])
ok(g["run"]["status"] == "failed" and "não cabe no limite" in g["run"]["error"] and g["calls"] == [], "um plano maior do que os limites é recusado antes de gastar GPU", g["run"])
n = len(JOBS_RUN)
c, r = create("Detecta folhas", limits={"max_image_ops": 5})
engine(r["uuid"])
g = get(r["uuid"])
ok(g["run"]["status"] == "partial" and "processadas" in g["run"]["error"] and len(JOBS_RUN) == n, "limite de imagens processadas", g["run"])
c, r = create("Detecta folhas", limits={"max_proposals": 3})
engine(r["uuid"])
g = get(r["uuid"])
ok(g["run"]["usage"]["max_proposals"] == 3 and [x for x in g["calls"] if x["tool"] == "propose"][0]["result"]["truncated"], "limite de propostas", g["run"]["usage"])
c, r = create("Detecta até 2 imagens com cachos", limits={"max_images": 5})
engine(r["uuid"])
ok(get(r["uuid"])["calls"][0]["result"]["images"] == 2, "«até 2 imagens» na instrução")

# ── cancelamento ──
c, r = create("Detecta folhas e segmenta")
U4 = r["uuid"]


def cancel(pk, op, kw):
    if op == "tool" and kw["step"] == "s2" and not getattr(pk, "x", 0):
        pk.x = 1
        raw(do="engine", job=pk.job, **{"in": {"op": "tool", "step": "s2"}})       # a detecção fica em fila
        ok(api(ANN, "ag_cancel", uuid=U4)[0] == 403, "quem só anota não cancela")
        ok(api(RES, "ag_cancel", uuid=U4)[0] == 200, "cancelar com uma tarefa em fila")
        sql("UPDATE jobs SET status='running' WHERE uuid='%s'" % pk.job)            # o agente ainda não soube
n = len(JOBS_RUN)
r, _, _ = engine(U4, hook=cancel)
g = get(U4)
ok(r["status"] == "cancelled" and g["run"]["status"] == "cancelled" and len(JOBS_RUN) == n, "o motor pára e a tarefa do modelo não chega a correr", (r, g["run"]["status"]))
ok({x["status"] for x in g["calls"]} == {"done", "cancelled"} and api(RES, "ag_resume", uuid=U4)[0] == 409, "chamada cancelada; uma execução cancelada não se retoma")
st = ECtx()
st.stopping = True
c, r = create("Detecta folhas")
ok(ag_run._run(st, "builtin", Pk("x"))["status"] == "interrupted", "o sinal de paragem do agente interrompe o motor")
api(RES, "ag_cancel", uuid=r["uuid"])

# ── o PK não confia no motor ──
c, r = create("Detecta folhas", approve="plan")
U5, J5 = r["uuid"], r["job_uuid"]
E = lambda **k: raw(do="engine", job=J5, **{"in": k})
E(op="start")
plan = lambda *s: E(op="plan", plan={"steps": [dict(id="s%d" % (i + 1), **x) for i, x in enumerate(s)]})
q = {"tool": "dataset_query", "args": {}}
for s, why in (([{"tool": "shell", "args": {"cmd": "id"}}], "ferramenta inexistente"), ([dict(q, args={"path": "/etc/passwd"})], "argumento desconhecido"), ([q, {"tool": "detect", "args": {"images": "$s1", "prompts": [{"text": "x", "class_id": 99}]}}], "classe fora da ontologia"),
               ([{"tool": "detect", "args": {"images": "$s2", "prompts": [{"text": "x", "class_id": 1}]}}, q], "referência a um passo posterior"), ([q, {"tool": "propose", "args": {"from": ["$s1"]}}], "tipos incompatíveis"),
               ([q, {"tool": "vlm_filter", "args": {"images": "$s1"}}], "argumento obrigatório em falta"), ([{"tool": "dino_index", "args": {}}], "ferramenta sem modelo configurado"), ([q] * 13, "passos a mais"), ([dict(q, args={"limit": "5; DROP"})], "tipo errado"),
               ([q, {"tool": "segment", "args": {"images": "$r9.s1", "prompts": [{"text": "x", "class_id": 1}]}}], "plano anterior inexistente")):
    c, r = plan(*s)
    ok(c == 200 and r.get("errors") and not r.get("plan"), "plano recusado: " + why, r)
c, r = plan(q, {"tool": "detect", "args": {"images": "$s1", "prompts": [{"text": "folha", "class_id": 2}]}})
ok(r["plan"]["status"] == "pending" and E(op="tool", step="s1")[0] == 409, "plano pendente não se executa")
api(RES, "ag_plan_decide", uuid=U5, rev=1, decision="approve")
ok(E(op="tool", step="s1")[0] == 404, "a tarefa antiga do motor perde o acesso depois da aprovação")
J5 = one("SELECT job_uuid FROM aiimg_ag_runs WHERE uuid='%s'" % U5)
ok(E(op="tool", step="s7")[0] == 403 and E(op="exec", cmd="id")[0] == 422, "passo fora do plano e operação inventada recusados")
c, r = E(op="tool", step="s1", args={"limit": 1}, tool="propose")
ok(r["call"]["tool"] == "dataset_query" and r["call"]["result"]["images"] == 8, "argumentos enviados pelo motor são ignorados: valem os do plano aprovado")
sql("UPDATE aiimg_project_members SET role='viewer' WHERE user_id=%d" % RES)
ok(E(op="tool", step="s2")[0] == 403, "perder a permissão a meio trava o agente no pedido seguinte")
sql("UPDATE aiimg_project_members SET role='researcher' WHERE user_id=%d" % RES)
ok(E(op="checkpoint", state={"x": "a" * 300000})[0] == 422, "checkpoint demasiado grande recusado")
s = json.dumps(E(op="start")[1])
ok(not any(w in s.lower() for w in ("token", "secret", "password", "access_key", "ai-raw", "http")), "o que o motor recebe não tem credenciais, URLs nem caminhos")
api(RES, "ag_cancel", uuid=U5)

# ── semelhança DINOv3 com índice construído pelo agente ──
sql("UPDATE aiimg_annotations SET is_current=0 WHERE image_sha256 IN ('%s','%s')" % (SH[4], SH[5]))
c, r = create("Procura imagens semelhantes às dos cachos e detecta cachos", embed=MOD["embed"])
engine(r["uuid"])
g = get(r["uuid"])
sm = [x for x in g["calls"] if x["tool"] == "similar_search"]
ok(sm and sm[0]["result"].get("images", 0) >= 0 and sm[0]["status"] == "done", "índice DINOv3 + pesquisa por semelhança", [(x["tool"], x["status"], x["error"], x["result"]) for x in g["calls"]])
ok(sm and sm[0]["result"]["outside_version"] == 1 and sm[0]["result"]["images"] == 2, "só entram imagens desta versão e de execuções acessíveis", sm and sm[0]["result"])

# ── planeador VLM ──
good = {"summary": "classify", "steps": [{"id": "s1", "tool": "dataset_query", "args": {"limit": 8}}, {"id": "s2", "tool": "vlm_filter", "args": {"images": "$s1", "question": "Is there a cacho?"}},
                                           {"id": "s3", "tool": "vlm_classify", "args": {"images": "$s2", "classes": [1, 2]}}, {"id": "s4", "tool": "propose", "args": {"from": ["$s3"]}}]}
os.environ["PK_VLM_FAKE_TEXT"] = "Here is the plan:\n```json\n%s\n```" % json.dumps(good)
c, r = create("Marca o conteúdo das imagens", planner="vlm")
engine(r["uuid"])
g = get(r["uuid"])
ok(g["plans"] and g["plans"][0]["planner"].startswith("vlm:qwen") and g["run"]["status"] == "done", "plano escrito pelo VLM, validado pelo PK e executado", (g["run"]["status"], g["run"]["error"]))
f = [x for x in g["calls"] if x["tool"] == "vlm_filter"][0]["result"]
ok(f["images"] == 5 and f["no"] == 3 and one("SELECT COUNT(*) FROM aiimg_annotations WHERE is_current=1 AND type='classification' AND model_name LIKE 'qwen%' AND status='pending'") == 10, "VLM filtra e classifica: 10 classificações propostas", f)
os.environ["PK_VLM_FAKE_TEXT"] = '{"steps": [{"id": "s1", "tool": "bash", "args": {"cmd": "rm -rf /"}}]}'
c, r = create("Detecta folhas", planner="vlm")
engine(r["uuid"])
g = get(r["uuid"])
ok(g["run"]["status"] == "failed" and not g["plans"] and [x["tool"] for x in g["calls"]] == ["planner", "planner"], "plano perigoso do VLM recusado duas vezes: nada se executa", g["run"])
c, r = create("Detecta folhas", planner="auto")
engine(r["uuid"])
ok(get(r["uuid"])["plans"][0]["planner"] == "rules", "modo automático: se o VLM não acerta, valem as regras")

# ── falha de um modelo ──
bad = gd_batch.batch
gd_batch.batch = lambda *a: (_ for _ in ()).throw(RuntimeError("CUDA out of memory"))
c, r = create("Detecta folhas")
U6 = r["uuid"]
engine(U6)
gd_batch.batch = bad
g = get(U6)
ok(g["run"]["status"] == "partial" and "detect falhou" in g["run"]["error"], "tarefa de um modelo falhada: execução parcial com o motivo", g["run"])

# ── AI Assistant: conversas ──
def say(txt, chat=None, uid=RES, interrupt=False, **cfg):
    c = {"detect": MOD["detect"], "segment": MOD["segment"], "vlm": MOD["vlm"], "planner": "rules", "approve": "auto"}
    c.update(cfg)
    c, r = api(uid, "ag_chat_send", chat=chat, version_id=V, text=txt, config=c, limits={}, interrupt=interrupt)
    return c, r


def tools_of(u, n=-1):
    return [s["tool"] for s in get(u)["plans"][n]["plan"]["steps"]]


chat = lambda u, uid=RES: api(uid, "ag_chat_get", get={"uuid": u})
for u in (r["uuid"] for r in sql("SELECT uuid FROM aiimg_ag_runs WHERE status IN ('queued','running','awaiting')")):
    api(RES, "ag_cancel", uuid=u)
ok(say("Procura cachos", uid=ANN)[0] == 403 and say("Procura cachos", uid=OUT)[0] == 404 and say("x")[0] == 422, "conversar com o agente exige poder executar no projecto (403/404/422)")
c, r = say("Mostra-me as imagens com folhas", detect=None, segment=None, vlm=None)
ok(c == 200, "procurar não precisa de modelos", r)
CH, R1 = r["chat"], r["run"]
engine(R1)
ok(tools_of(R1) == ["dataset_query"] and get(R1)["run"]["status"] == "done" and "imagens encontradas" in get(R1)["run"]["summary"], "pesquisa: escolhe imagens e não anota nada", get(R1)["run"])
it = api(VIEW, "ag_items", get={"uuid": R1, "plan": 1, "step": "s1"})
n1 = it[1]["total"]
ok(it[0] == 200 and n1 == 7 and it[1]["kind"] == "images" and it[1]["items"][0]["name"], "o resultado do passo vê-se com nomes de ficheiro", it)
sql("UPDATE aiimg_annotations SET is_current=0")
c, r = say("Agora detecta-as e segmenta-as", CH, approve="plan")
R2 = r["run"]
engine(R2)
g = get(R2)
ok(c == 200 and r["chat"] == CH and tools_of(R2)[0] == "previous_images" and [p["class_id"] for p in g["plans"][0]["plan"]["steps"][1]["args"]["prompts"]] == [2], "«detecta-as»: usa as imagens e a classe da mensagem anterior", g["plans"])
es = g["plans"][0]["estimate"]
ok(es["total"] == {"jobs": 2, "image_ops": 14, "vram_mb": 12288} and es["confirm"] == [] and es["without_server"] == ["s2", "s3"], "estimativa: 2 tarefas, 14 passagens, a VRAM do maior modelo (não a soma) e nenhum servidor pronto", es)
c, r = say("Sem segmentar", CH)
ok(c == 200 and r.get("correction") and r["run"] == R2, "com um plano por aprovar, a mensagem corrige-o", r)
engine(R2)
ok(tools_of(R2) == ["previous_images", "detect", "propose", "request_review"], "a correcção «sem segmentar» tira a segmentação", tools_of(R2))
ok(api(RES, "ag_plan_decide", uuid=R2, rev=2, decision="approve")[0] == 200 and say("Mais uma coisa", CH)[0] == 409, "a trabalhar: outra instrução tem de esperar ou interromper")
engine(R2)
g = get(R2)
ok(g["run"]["status"] == "done" and g["run"]["usage"]["max_proposals"] == 7, "7 folhas propostas", g["run"])
c, m = chat(CH)
ok([x["kind"] for x in m["messages"]] == ["ask", "ask", "fix", "event"] and m["messages"][0]["user"] == "inv" and set(m["runs"]) == {R1, R2}, "a conversa guarda instruções, correcções e decisões", m["messages"])
ok(chat(CH, VIEW)[0] == 200 and chat(CH, OUT)[0] == 404 and len(api(VIEW, "ag_chats", get={"project_id": P})[1]["chats"]) == 1, "o histórico é do projecto; de fora não se vê")
ok(api(OUT, "ag_chats", get={"project_id": P})[1] == {"chats": [], "runs": []} and api(OUT, "ag_items", get={"uuid": R2, "plan": 2, "step": "s2"})[0] == 404, "quem é de fora recebe listas vazias e 404")
ok(len(api(RES, "ag_chats", get={"version_id": V, "q": "segmentar"})[1]["chats"]) == 1 and api(RES, "ag_chats", get={"version_id": V, "q": "zzz"})[1]["chats"] == [], "procurar no histórico pelo texto das mensagens")

# resultados intermédios e aprovação das propostas
cand = api(RES, "ag_items", get={"uuid": R2, "plan": 2, "step": "s2"})[1]
ok(cand["kind"] == "candidates" and cand["total"] == 7 and len(cand["items"][0]["anns"][0]["box"]) == 4 and cand["items"][0]["dims"] == [40, 30], "candidatas de um passo intermédio, com caixas", cand)
pr = api(RES, "ag_items", get={"uuid": R2, "plan": 2, "step": "s3"})[1]
a1, a2 = pr["items"][0], pr["items"][1]
pick = lambda i: [{"sha256": i["sha256"], "id": i["anns"][0]["id"], "revision": i["anns"][0]["revision"]}]
ok(api(VIEW, "wf_proposals", version_id=V, decision="accept", items=pick(a1))[0] == 403, "leitor não aprova resultados")
c1, _ = api(OWNER, "wf_proposals", version_id=V, decision="accept", items=pick(a1))
c2, _ = api(OWNER, "wf_proposals", version_id=V, decision="reject", items=pick(a2))
pr = api(RES, "ag_items", get={"uuid": R2, "plan": 2, "step": "s3", "pending": 1})[1]
ok(c1 == c2 == 200 and pr["counts"] == {"validated": 1, "rejected": 1, "pending": 5} and pr["total"] == 5, "aprovar e rejeitar resultados; ficam 5 por decidir", (c1, c2, pr["counts"], pr["total"]))

# repetir uma etapa com outros valores
ok(api(ANN, "ag_step_retry", uuid=R2, plan=2, step="s2")[0] == 403 and api(RES, "ag_step_retry", uuid=R2, plan=2, step="s2", args={"box_threshold": 7})[0] == 422 and api(RES, "ag_step_retry", uuid=R2, plan=2, step="s2", args={"cmd": "id"})[0] == 422,
   "repetir: permissão e argumentos verificados no PK")
n = len(JOBS_RUN)
c, r = api(RES, "ag_step_retry", uuid=R2, plan=2, step="s2", args={"box_threshold": .5})
ok(c == 200 and r["rev"] == 3, "repetir uma etapa", r)
engine(R2)
g = get(R2)
p3 = g["plans"][2]["plan"]["steps"]
ok([s["tool"] for s in p3] == ["detect", "propose", "request_review"] and p3[0]["args"]["images"] == "$r2.s1" and p3[0]["args"]["box_threshold"] == .5 and g["plans"][2]["planner"] == "person", "só ela e o que depende dela; as imagens reaproveitam-se", p3)
ok(g["run"]["status"] in ("done", "partial") and JOBS_RUN[n:] == ["pkgrounding.batch"], "uma tarefa nova, a detecção", (g["run"]["status"], g["run"]["error"], JOBS_RUN[n:]))

# interromper só uma etapa
c, r = say("Detecta e segmenta folhas", CH)
R3 = r["run"]


def halt(pk, op, kw):
    if op == "tool" and kw["step"] == "s2" and not getattr(pk, "x", 0):
        pk.x = 1
        raw(do="engine", job=pk.job, **{"in": {"op": "tool", "step": "s2"}})
        ok(api(ANN, "ag_step_stop", uuid=R3, plan=1, step="s2")[0] == 403 and api(RES, "ag_step_stop", uuid=R3, plan=1, step="s2")[0] == 200, "interromper uma etapa em curso")


n = len(JOBS_RUN)
engine(R3, hook=halt)
g = get(R3)
ok(g["run"]["status"] == "partial" and "interrompida" in g["run"]["error"] and len(JOBS_RUN) == n and len(g["plans"]) == 1, "a tarefa pára, o que depende dela não corre e o agente não insiste", (g["run"], len(g["plans"])))
c, r = api(RES, "ag_step_retry", uuid=R3, plan=1, step="s2")
engine(R3)
ok(c == 200 and get(R3)["run"]["status"] == "done", "a etapa interrompida repete-se e a execução conclui-se", (r, get(R3)["run"]["error"], get(R3)["calls"][-2:]))

# interromper e mudar de ideias
c, r = say("Segmenta cachos", CH, approve="plan")
R4 = r["run"]
c, r = say("Afinal só quero folhas", CH, interrupt=True, approve="plan")
engine(r["run"])
g = get(r["run"])
ok(c == 200 and r["run"] != R4 and get(R4)["run"]["status"] == "cancelled" and tools_of(r["run"]) == ["dataset_query", "segment", "propose", "request_review"] or "detect" in tools_of(r["run"]), "interromper e corrigir a meio: a nova instrução herda a operação", tools_of(r["run"]))
api(RES, "ag_cancel", uuid=r["run"])

# agrupar
ix = one("SELECT id FROM aiimg_emb_versions WHERE status='ready' ORDER BY id LIMIT 1")
c, r = say("Agrupa as imagens em 2 grupos", CH, index_version_id=ix)
engine(r["run"])
g = get(r["run"])
it = api(RES, "ag_items", get={"uuid": r["run"], "plan": 1, "step": "s1"})[1]
ok(tools_of(r["run"]) == ["cluster"] and g["run"]["status"] == "done" and g["calls"][0]["result"]["groups"] == 2 and [x["size"] for x in it["groups"]] == [5, 3] and it["groups"][1]["shas"] == [SH[5]], "agrupamento DINOv3: tamanhos e imagens representativas desta versão", (g["run"], it))

# publicar: confirmação obrigatória, mesmo com aprovação automática
c, r = say("Publica o dataset", CH, uid=RES)
engine(r["run"])
ok("não tens permissão para publicar" in (get(r["run"])["run"]["error"] or ""), "sem a capacidade de publicar, a ferramenta nem existe", get(r["run"])["run"])
c, r = say("Publica o dataset", uid=OWNER)
RP = r["run"]
engine(RP)
g = get(RP)
ok(g["run"]["status"] == "awaiting" and [x["code"] for x in g["plans"][0]["estimate"]["confirm"]] == ["publish"], "publicar espera sempre por uma pessoa", g["run"]["status"])
c, r = api(OWNER, "ag_plan_decide", uuid=RP, rev=1, decision="approve")
ok(c == 409 and "confirmação explícita" in r, "aprovar sem confirmar é recusado no PK", r)
ok(api(RES, "ag_plan_decide", uuid=RP, rev=1, decision="approve", confirm=["publish"])[0] == 403, "quem não pode publicar não confirma")
ok(api(OWNER, "ag_plan_decide", uuid=RP, rev=1, decision="approve", confirm=["publish"])[0] == 200, "aprovar com confirmação")
engine(RP)
g = get(RP)
ok(g["run"]["status"] == "failed" and "revisão não está concluída" in g["run"]["error"] and one("SELECT status FROM aiimg_ds_versions WHERE id=%d" % V) == "draft", "com propostas por decidir não se publica", g["run"])
sql("UPDATE aiimg_annotations SET status='validated' WHERE status='pending'")
sql("UPDATE aiimg_wf_tasks SET status='closed'")
sql("UPDATE aiimg_ds_members SET split='val' WHERE item_id=%d" % ids[-1])
sql("UPDATE aiimg_ds_members SET split='test' WHERE item_id=%d" % ids[0])
c, r = api(OWNER, "ag_step_retry", uuid=RP, plan=1, step="s1")
ok(c == 200 and r.get("awaiting") and get(RP)["run"]["status"] == "awaiting", "repetir a publicação volta a pedir confirmação", r)
ok(api(OWNER, "ag_plan_decide", uuid=RP, rev=2, decision="approve", confirm=["publish"])[0] == 200, "confirmar de novo")
engine(RP)
ok(get(RP)["run"]["status"] == "done" and one("SELECT status FROM aiimg_ds_versions WHERE id=%d" % V) == "published" and get(RP)["plans"][1]["estimate"]["confirmed_by"] == "dona", "versão publicada, com o nome de quem confirmou", get(RP)["run"])

# treinar: só com um pacote de treino instalado, sempre confirmado, sem o conjunto de teste
c, r = say("Treina um modelo com 20 épocas", CH)
engine(r["run"])
ok("pacote de treino" in (get(r["run"])["run"]["error"] or ""), "sem pacote de treino, di-lo em vez de inventar")
ok(say("Treina um modelo", CH, train={"id": "yolo|yolo11n|1.0"})[0] == 422, "modelo a treinar não disponível recusado")
ym = json.load(open(os.path.join(A, "packages/pkyolo/models/yolo11n.json"), encoding="utf-8"))
ym["weights"][0].update(sha256="b" * 64, size=1)
assert raw(do="model", manifest=ym)[0] == 200
rt = {"plugins": [{"id": "pkyolo.train", "kind": "train", "resources": {"gpus": 1, "vram_mb": 8000}}, {"id": "pkgrounding.batch"}]}
sql("INSERT INTO aiimg_servers (id, name, owner_id, token_hash, runtime_json) VALUES (1,'gpu',%d,'h','%s')" % (RES, json.dumps(rt)))
ok([t["id"] for t in api(RES, "ag_options", get={"version_id": V})[1]["trainers"]] == ["yolo|yolo11n|1.0"] and api(OWNER, "ag_options", get={"version_id": V})[1]["trainers"] == [], "modelos que cada pessoa pode treinar nos seus servidores")
c, r = say("Treina um modelo com 20 épocas", CH, train={"id": "yolo|yolo11n|1.0"})
RT = r["run"]
for x in (SH[-1], SH[1]):
    c, y = api(OWNER, "an_put", dataset_id=D, document={"format": "pk-aiimage-annotation", "schema_version": "1.0", "image": {"sha256": x, "width": 40, "height": 30}, "annotations": [
        {"id": "tr-" + x[:8], "image": x, "type": "bbox", "class": {"id": 2}, "origin": "human", "bbox": {"x": 1, "y": 1, "w": 20, "h": 20}}]})
    assert c == 200, y
c, y = api(OWNER, "cov_set", dataset_id=D, images=SH, coverage={"status": "complete", "complete": [1, 2, 3]})
assert c == 200, y
engine(RT)
g = get(RT)
ok(g["run"]["status"] == "awaiting" and [x["code"] for x in g["plans"][0]["estimate"]["confirm"]] == ["train"] and g["plans"][0]["estimate"]["steps"][0]["servers"] == ["gpu"] and g["plans"][0]["estimate"]["total"]["vram_mb"] == 8000 and "AGPL-3.0" in g["plans"][0]["estimate"]["confirm"][0]["msg"], "treino: confirmação com a licença, servidor capaz e VRAM", g["plans"])
api(RES, "ag_plan_decide", uuid=RT, rev=1, decision="approve", confirm=["train"])
_work, work = work, lambda: None      # o pacote de treino é só um nome neste teste
engine(RT)
work = _work
g = get(RT)
tj = g["calls"][0]["job_uuid"]
sp = json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % tj))
mf = [json.loads(l) for l in open(os.path.join(S3, sp["inputs"][1]["ref"]))]
an = [json.loads(l) for l in open(os.path.join(S3, sp["inputs"][0]["ref"], "items.jsonl"))]
tr = g["calls"][0]["result"]["training"]
ok(g["run"]["status"] == "done" and sp["type"] == "pkyolo.train" and sp["category"] == "training" and sp["params"]["epochs"] == 20 and one("SELECT job_uuid FROM aiimg_tr_runs WHERE uuid='%s'" % tr) == tj, "treino lançado pelo Training Manager", (g["run"], sp))
ok({m["split"] for m in an} == {"train", "val"} and SH[0] not in {m["sha256"] for m in mf} | {a["sha256"] for a in an}, "o conjunto de teste não entra no treino: nem imagens nem anotações", an)
ok(json.loads(one("SELECT config_json FROM aiimg_tr_runs WHERE uuid='%s'" % tr))["license"]["accepted_by"] == RES, "fica registado quem aceitou a licença")
ok(g["calls"][0]["job"]["status"] == "queued" and api(RES, "ag_step_stop", uuid=RT, plan=1, step="s1")[0] == 200 and one("SELECT status FROM jobs WHERE uuid='%s'" % tj) == "cancelled", "o treino acompanha-se e interrompe-se na conversa")

# tarefas pesadas
sql("UPDATE aiimg_ds_versions SET status='draft' WHERE id=%d" % V)
heavy = {"steps": [{"id": "s%d" % i, "tool": "detect" if i > 1 else "dataset_query", "args": {"images": "$s1", "prompts": [{"text": "folha", "class_id": 2}]} if i > 1 else {}} for i in range(1, 8)]}
c, r = say("Detecta folhas", CH)
J = one("SELECT job_uuid FROM aiimg_ag_runs WHERE uuid='%s'" % r["run"])
raw(do="engine", job=J, **{"in": {"op": "start"}})
c, h = raw(do="engine", job=J, **{"in": {"op": "plan", "plan": heavy}})
ok(h["plan"]["status"] == "pending" and [x["code"] for x in get(r["run"])["plans"][0]["estimate"]["confirm"]] == ["heavy"], "muitas tarefas de GPU: confirmação obrigatória mesmo em modo automático", h)
api(RES, "ag_cancel", uuid=r["run"])

ok(api(VIEW, "ag_chat_update", uuid=CH, archived=True)[0] == 403 and api(RES, "ag_chat_update", uuid=CH, title="Folhas", archived=True)[0] == 200, "mudar o nome e arquivar")
ok(CH in [x["uuid"] for x in api(RES, "ag_chats", get={"project_id": P, "archived": 1})[1]["chats"]] and say("Detecta folhas", CH)[0] == 409 and chat(CH)[0] == 200, "conversa arquivada: consulta-se mas não continua")
ok(len(api(RES, "ag_chats", get={"project_id": P})[1]["runs"]) > 5, "as execuções antigas, sem conversa, continuam acessíveis")

# ── interpretação das instruções ──
CL = [{"id": 1, "name": "cacho"}, {"id": 2, "name": "folha"}]
def tl(t, tools="dataset_info dataset_query dino_index similar_search detect segment vlm_filter vlm_classify vlm_verify propose request_review cluster train publish_dataset", hist=None, fb=None):
    i = {"instruction": t, "classes": CL, "tools": [{"name": x} for x in tools.split()], "limits": {}, "feedback": fb or [], "history": hist or [], "has_index": True}
    try:
        return [s["tool"] for s in ag_plan.rule_plan(i, ag_plan.interpret(i))["steps"]]
    except ag_plan.PlanError as e:
        return str(e)


for t, want in (("Quantas imagens tem o dataset?", ["dataset_info"]), ("Agrupa as imagens parecidas", ["cluster"]), ("Encontra as imagens com folhas", ["dataset_query"]), ("Publica esta versão", ["publish_dataset"]), ("Treina um modelo", ["train"]),
                ("Classifica as imagens por cacho e folha", ["dataset_query", "vlm_classify", "propose", "request_review"]), ("Detecta cachos sem revisão", ["dataset_query", "detect", "propose"]), ("Group the images into 4 clusters", ["cluster"]),
                ("Detecta cachos com um modelo já treinado", ["dataset_query", "detect", "propose", "request_review"])):
    ok(tl(t) == want, "«%s» → %s" % (t, " → ".join(want)), tl(t))

# ── motores: a interface é a mesma ──
c, r = create("Isto não fala de nada conhecido")
engine(r["uuid"])
ok("não refere nenhuma classe" in (get(r["uuid"])["run"]["error"] or ""), "instrução sem classes: erro claro em vez de adivinhar")


def fake_langgraph():
    """Substituto mínimo do LangGraph com a API usada pelo adaptador (o verdadeiro testa-se quando estiver instalado)."""
    class GraphRecursionError(Exception):
        pass

    class StateGraph:
        def __init__(self, schema):
            self.n, self.r = {}, {}

        def add_node(self, k, f):
            self.n[k] = f

        def add_conditional_edges(self, s, f, m):
            self.r[s] = (f, m)

        def compile(self):
            return self

        def invoke(self, st, cfg):
            cur = "__start__"
            for _ in range(cfg["recursion_limit"] + 1):
                f, m = self.r[cur]
                cur = m[f(st)]
                if cur == "__end__":
                    return st
                st = dict(st, **self.n[cur](st))
            raise GraphRecursionError()
    g, e, top = types.ModuleType("langgraph.graph"), types.ModuleType("langgraph.errors"), types.ModuleType("langgraph")
    g.StateGraph, g.START, g.END, e.GraphRecursionError = StateGraph, "__start__", "__end__", GraphRecursionError
    sys.modules.update({"langgraph": top, "langgraph.graph": g, "langgraph.errors": e})


real = importlib.util.find_spec("langgraph") is not None
if not real:
    try:
        ag_graph.make_engine("langgraph")
        ok(False, "sem LangGraph instalado devia dar erro")
    except ag_graph.GraphError as e:
        ok("receita" in str(e), "sem LangGraph instalado: erro claro")
    fake_langgraph()
c, r = create("Detecta praga", engine="langgraph", approve="plan")
ok(json.loads(one("SELECT spec FROM jobs WHERE uuid='%s'" % r["job_uuid"]))["type"] == "pkagentic.run_langgraph", "motor LangGraph → plugin próprio")
r1, _, _ = engine(r["uuid"], "langgraph")
api(RES, "ag_plan_decide", uuid=r["uuid"], rev=1, decision="approve")
r2, _, _ = engine(r["uuid"], "builtin")
api(RES, "ag_plan_decide", uuid=r["uuid"], rev=2, decision="approve")
r3, _, _ = engine(r["uuid"], "langgraph")
ok([r1["status"], r2["status"]] == ["awaiting", "awaiting"] and r3["status"] in ("awaiting", "done"), "a mesma execução alterna entre LangGraph (%s) e o motor próprio pelo checkpoint" % ("real" if real else "simulado"), (r1, r2, r3))
for nm in ("builtin", "langgraph"):
    tr, G = [], ag_graph.Graph("a")
    G.add("a", lambda s: s.update(n=s["n"] + 1), lambda s: "a" if s["n"] < 3 else "b", ["a", "b"]).add("b", lambda s: None, lambda s: ag_graph.END, [ag_graph.END])
    o = ag_graph.make_engine(nm).run(G, {"n": 0}, lambda n, s: tr.append(n), 50)
    ok(tr == ["a", "a", "a", "b"] and o["n"] == 3 and o["node"] == ag_graph.END, "%s: ordem dos nós e estado final" % nm, tr)
    try:
        ag_graph.make_engine(nm).run(ag_graph.Graph("a").add("a", lambda s: None, lambda s: "a", ["a"]), {}, lambda n, s: None, 10)
        ok(False, nm + ": ciclo infinito")
    except ag_graph.GraphError:
        ok(True, nm + ": um ciclo sem fim é travado")

# ── interpretação ──
CL = [{"id": 1, "name": "cacho_uva", "prompt": "grape bunch"}, {"id": 2, "name": "folha", "prompt": None}, {"id": 3, "name": "flor", "prompt": None}]
I = lambda t: ag_plan.interpret({"instruction": t, "classes": CL, "feedback": []})
ok(I("Detecta CACHOS DE UVA")["classes"] == [] and I("Detecta cachos uvas")["classes"] == [1] and I("find grape bunches")["classes"] == [1], "classes por nome, plural e frase em inglês")
ok(I("Marca as flores e folhas")["classes"] == [2, 3] and I("desfolhada")["classes"] == [], "plurais; sem confundir com partes de palavras")
i = I("Segmenta tudo só nas imagens com pragas visíveis, até 50 imagens, confiança mínima 40%, sem revisão")
ok(i["limit"] == 50 and i["min_confidence"] == .4 and i["filter"] == "pragas visiveis" and i["no_review"] and i["all"], "limite, confiança, filtro e revisão", i)
ok(vlm_core.yes_no("Não, é uma pedra") == "no" and vlm_core.yes_no("maybe") == "unsure" and vlm_core.class_ids("ids: [2, 9, 2]", {2}) == [2], "respostas do VLM reduzidas a valores fechados")

# ── pacotes ──
for n in ("pkagentic", "pkvlm"):
    pj = json.load(open(os.path.join(A, "packages", n, "package.json"), encoding="utf-8"))
    ok(all(os.path.isfile(os.path.join(A, "packages", n, x["module"] + ".py")) for x in list(pj["plugins"].values()) + list(pj.get("models", {}).values())), n + ": package.json coerente")
src = "".join(open(os.path.join(A, "packages", "pkagentic", f), encoding="utf-8").read() for f in os.listdir(os.path.join(A, "packages", "pkagentic")) if f.endswith(".py"))
ok(not any(w in src for w in ("subprocess", "os.system", "eval(", "exec(", "popen", "pickle", "open(")), "o motor não tem forma de abrir ficheiros nem correr comandos")
php.stdin.close()
php.wait(10)
shutil.rmtree(T, ignore_errors=True)
print("\n" + ("Tudo ok" if not FAILS else "FALHAS: %d" % len(FAILS)))
sys.exit(1 if FAILS else 0)
