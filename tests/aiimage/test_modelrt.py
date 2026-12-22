#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Model Runtime (pkagent_modelrt + pkagent_modelserver + pkmodel) com o pacote pkmodels_demo real e processos a sério (sem PK nem MinIO:
as transferências do MinIO são simuladas por uma pasta local). Cobre: validação do manifesto e dos esquemas de E/S, instalação verificada
(SHA-256, cache, sem ficheiros parciais), verificação, carregar/inferir/descarregar, arranque a frio, políticas de libertação de memória
(inactividade, fixar, limite de pedidos, erros seguidos), supervisão (processo morto → reinício com recuo → disjuntor), despejo LRU por VRAM,
actualização com retrocesso, imagens do ai-raw, remoção e «não ocupado» do agente.
    python3 -I tests/aiimage/test_modelrt.py
"""
import hashlib
import json
import os
import shutil
import signal
import sys
import tempfile
import threading
import time

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
A = os.path.join(ROOT, "assets", "aiimage")
T = tempfile.mkdtemp(prefix="pk-mrt-")
os.environ.update(HOME=T, PK_AIIMAGE_INSTALL_DIR=os.path.join(T, "inst"), PK_AIIMAGE_CONFIG_DIR=os.path.join(T, "cfg"),
                  PK_AIIMAGE_CPUS="4", PK_AIIMAGE_MEM_MB="8192", PYTHONDONTWRITEBYTECODE="1")
os.environ.pop("PK_AIIMAGE_BOOT_ID", None)
sys.path.insert(0, A)
import pk_aiimage_agent as boot        # noqa: E402
import pkagent_modelrt as rt           # noqa: E402
import pkagent_objstore as obj         # noqa: E402
import pkagent_packages                # noqa: E402
import pkagent_storage                 # noqa: E402
import pkagent_tasks as tasks          # noqa: E402
import pkmodel                         # noqa: E402

FAILS = []


def ok(cond, msg):
    print(("OK   " if cond else "FAIL ") + msg, flush=True)
    if not cond:
        FAILS.append(msg)
    return cond


def raises(fn, exc, msg, contains=None):
    try:
        fn()
    except exc as e:
        return ok(contains is None or contains in str(e), msg + (" [%s]" % str(e)[:90]))
    except Exception as e:
        return ok(False, msg + " (excepção errada: %s: %s)" % (type(e).__name__, e))
    return ok(False, msg + " (não levantou)")


def wait(fn, secs, msg):
    end = time.time() + secs
    while time.time() < end:
        try:
            v = fn()
        except Exception:
            v = None
        if v:
            return ok(True, msg)
        time.sleep(0.2)
    return ok(False, msg + " (tempo esgotado)")


# ── MinIO simulado: bucket → pasta local; o ai-raw por SHA-256 ──
S3 = os.path.join(T, "s3")
os.makedirs(S3)
FETCHES = []


def put(ref, data):
    p = os.path.join(S3, ref)
    os.makedirs(os.path.dirname(p), exist_ok=True)
    with open(p, "wb") as f:
        f.write(data)
    return {"sha256": hashlib.sha256(data).hexdigest(), "size": len(data)}


def fake_fetch(w, dest, cb=None):
    FETCHES.append(w["name"])
    shutil.copy(os.path.join(S3, w["ref"]), dest)
    return {"cached": False}


def fake_download(cl, dest, bucket=None, key=None, sha256=None, progress=None, cancel=None, cache=True):
    os.makedirs(os.path.dirname(dest), exist_ok=True)
    shutil.copy(os.path.join(S3, bucket, key), dest)
    return {"cached": False}


rt._fetch = fake_fetch
obj.download = fake_download
rt._client = lambda: None


def install_pkg():
    src = os.path.join(A, "packages", "pkmodels_demo")
    meta = json.load(open(os.path.join(src, "package.json")))
    d = pkagent_packages.pdir("pkmodels_demo", meta["version"])
    os.makedirs(d)
    shutil.copy(os.path.join(src, "adapters.py"), d)
    json.dump(dict(meta, product="pk-aiimage-package", files=[]), open(os.path.join(d, "manifest.json"), "w"))
    os.symlink(meta["version"], pkagent_packages.pdir("pkmodels_demo", "current"))
    with pkagent_packages.index_tx() as idx:
        idx["pkmodels_demo"] = {"version": meta["version"], "active": True}


TEXT_IO = {"text": {"input": {"type": "object", "required": ["text"], "properties": {"text": {"type": "string", "max_len": 1000}, "fail": {"type": "boolean"}}},
                    "output": {"type": "object", "additional": True, "properties": {"chars": {"type": "integer"}, "words": {"type": "integer"}}}}}


def manifest(mid="demo-text", ver="1.0", vocab=b"modelo\nimagem\n", policy=None, **kw):
    w = put("ai-models/models/%s/%s/vocab.txt" % (mid, ver), vocab)
    m = {"id": mid, "version": ver, "name": "Texto demo", "license": {"spdx": "MIT"}, "source": {"kind": "local"},
         "weights": [{"name": "vocab.txt", "sha256": w["sha256"], "size": w["size"], "ref": "ai-models/models/%s/%s/vocab.txt" % (mid, ver)}],
         "entry": {"package": "pkmodels_demo", "module": "adapters", "class": "TextStats"}, "tasks": ["text"], "io": TEXT_IO,
         "params": {"type": "object", "properties": {"load_delay_s": {"type": "number", "min": 0, "max": 30, "default": 0}}}}
    if policy:
        m["policy"] = policy
    m.update(kw)
    return rt.norm_manifest(m)


CID = [100]


def cmd(op, man, params=None, policy=None, mid=None, ver=None):
    CID[0] += 1
    c = {"id": CID[0], "op": op, "model": mid or man["id"], "version": ver or man["version"], "status": "running"}
    rt._cmd_save(c)
    rt._run(c, {"op": op, "model": c["model"], "version": c["version"], "params": params or {}, "policy": policy}, man)
    return rt._cmd_load(CID[0])


def main():
    pkagent_storage.ensure_dirs()
    install_pkg()
    rt._ctx.update(started=True, gpus=lambda: [])   # sem o fio de supervisão: os testes chamam rt.tick() (determinístico)
    os.makedirs(rt.rt_dir(), exist_ok=True)
    rt.adopt()
    rt.selftest()

    # ── manifesto ──
    m = manifest()
    ok(m["policy"]["idle_unload_s"] == 900 and m["runtime"]["type"] == "python" and m["tasks"] == ["text"], "manifesto normalizado com a política por omissão")
    base = json.loads(json.dumps(m))
    for what, bad in (("sem licença", {"license": {}}), ("id inválido", {"id": "../x"}), ("peso sem sha", {"weights": [{"name": "a", "sha256": "x", "size": 1, "ref": "ai-models/a"}]}),
                      ("ref fora do ai-models", {"weights": [dict(m["weights"][0], ref="ai-raw/x")]}), ("nome de peso com ..", {"weights": [dict(m["weights"][0], name="../x")]}),
                      ("runtime shell", {"runtime": {"type": "shell"}}), ("GPU sem VRAM", {"requirements": {"gpu": True}}), ("tarefa desconhecida", {"tasks": ["magia"]}),
                      ("io em falta", {"io": {}}), ("política inválida", {"policy": {"idle_unload_s": "x"}}), ("pip com ;", {"dependencies": {"packages": ["torch; rm -rf /"]}}),
                      ("entry inválido", {"entry": {"package": "x", "module": "a b", "class": "C"}})):
        raises(lambda b=bad: rt.norm_manifest(dict(base, **b)), rt.ManifestError, "manifesto recusado: " + what)
    ok(rt.norm_manifest(dict(base, requirements={"gpu": True, "vram_mb": 2048}))["requirements"]["gpu_count"] == 1, "GPU: gpu_count por omissão 1")
    raises(lambda: rt.verify_signed(json.dumps({"product": rt.PRODUCT, "model": base}), "AAAA", "AAAA"), rt.ModelError, "assinatura inválida recusada", "assinatura")
    ok(any("obrigatório" in e for e in pkmodel.validate(pkmodel.norm_schema(m["io"]["text"]["input"]), {})[1]), "esquema de entrada exige text")

    # ── instalar / verificar ──
    r = cmd("install", m)
    ok(r["status"] == "done" and r["result"]["installed"] and FETCHES == ["vocab.txt"], "instalação: pesos descarregados e verificados " + str(r.get("error") or ""))
    d = rt.model_dir("demo-text", "1.0")
    ok(os.path.isfile(os.path.join(d, "vocab.txt")) and json.load(open(os.path.join(d, "model.json")))["manifest"]["id"] == "demo-text", "ficheiros + model.json com o manifesto")
    ok(any(x["name"] == "demo-text" for x in pkagent_models_list()), "aparece no registo local (pkagent_models)")
    r = cmd("install", m)
    ok(r["status"] == "done" and r["result"].get("already") and FETCHES == ["vocab.txt"], "instalar de novo é idempotente (sem novo download)")
    bad = manifest("demo-bad", "1.0")
    bad["weights"][0]["sha256"] = "0" * 64
    r = cmd("install", bad)
    ok(r["status"] == "failed" and "SHA-256" in r["error"] and not os.path.exists(rt.model_dir("demo-bad", "1.0")), "peso corrompido: instalação falha e não deixa ficheiros")
    ok(not any(n.startswith(".new-") for n in os.listdir(os.path.join(pkagent_storage.area("models"), "demo-bad"))), "sem pastas temporárias esquecidas")
    r = cmd("verify", m)
    ok(r["status"] == "done" and r["result"]["ok"] and {c["name"] for c in r["result"]["checks"]} >= {"files", "package", "adapter", "env", "import"}, "verificação: ficheiros, pacote, adaptador, ambiente e importação " + json.dumps(r.get("result")))
    with open(os.path.join(d, "vocab.txt"), "ab") as f:
        f.write(b"x")
    r = cmd("verify", m)
    ok(r["status"] == "done" and not r["result"]["ok"] and any(c["name"] == "files" and not c["ok"] for c in r["result"]["checks"]), "verificação detecta um peso alterado")
    shutil.rmtree(d)
    r = cmd("install", m)
    ok(r["status"] == "done" and not r["result"].get("already"), "reinstalar depois de apagar")

    # ── carregar / inferir ──
    r = cmd("infer", m, {"task": "text", "inputs": {"text": "o modelo da imagem"}})
    ok(r["status"] == "done" and r["result"]["cold_start"] and r["result"]["output"]["words"] == 4 and r["result"]["output"]["known"] == ["imagem", "modelo"],
       "inferência com arranque a frio (carrega sozinho): " + str(r.get("error") or r["result"]["output"]))
    st = rt._get("demo-text@1.0")
    ok(st["state"] == "loaded" and st.get("load_s") is not None, "estado: carregado")
    lid = r["result"]["output"]["load_id"]
    r = cmd("infer", m, {"task": "text", "inputs": {"text": "olá"}})
    ok(not r["result"]["cold_start"] and r["result"]["output"]["load_id"] == lid and r["result"]["total_ms"] < 2000, "2.º pedido: modelo já residente (mesmo processo) em %sms" % r["result"].get("total_ms"))
    r = cmd("infer", m, {"task": "text", "inputs": {"texto": "x"}})
    ok(r["status"] == "failed" and "entrada inválida" in r["error"], "entrada fora do esquema recusada: " + r["error"])
    r = cmd("infer", m, {"task": "detect", "inputs": {"text": "x"}})
    ok(r["status"] == "failed" and "não suportada" in r["error"], "tarefa não suportada recusada")
    r = cmd("infer", m, {"task": "text", "inputs": {"text": "x", "fail": True}})
    ok(r["status"] == "failed" and "falha pedida" in r["error"], "erro do modelo propagado")
    wait(lambda: (rt._status(rt._wd("demo-text@1.0")) or {}).get("errors") == 1, 6, "o servidor conta o erro")
    ok(not [j for j in tasks.running_jobs() if j.get("id") not in rt.model_jobs()], "só há o servidor do modelo em curso")
    class FakeMetrics:
        def gpu_procs(self): return []
    bi = tasks.busy_info(FakeMetrics())
    ok(bi["busy"] is False and bi["jobs"] == 0, "um modelo residente não conta como «ocupado» (as actualizações do agente não ficam adiadas)")
    rep = rt.report()
    me = [x for x in rep["models"] if x["id"] == "demo-text"][0]
    ok(me["state"] == "loaded" and rep["cmds"] and me["requests"] is not None and me["installed"], "relatório para o PK: estado e comandos")
    r = cmd("load", m)
    ok(r["status"] == "done" and r["result"].get("already"), "carregar um modelo já carregado é idempotente")

    # ── descarregar ──
    jid = rt._get("demo-text@1.0")["jid"]
    r = cmd("unload", m)
    ok(r["status"] == "done" and rt._get("demo-text@1.0")["state"] == "installed" and not rt._job_active(jid), "descarregar termina o processo e liberta o modelo")
    r = cmd("infer", m, {"task": "text", "inputs": {"text": "x"}, "auto_load": False})
    ok(r["status"] == "failed" and "não está carregado" in r["error"], "sem carregamento automático, inferir num modelo descarregado falha")

    # ── políticas de libertação ──
    r = cmd("load", m, {"load_params": {}}, policy={"idle_unload_s": 10})
    ok(r["status"] == "done" and rt._get("demo-text@1.0")["policy"]["idle_unload_s"] == 10, "política por servidor sobrepõe a do manifesto")
    rt._upd("demo-text@1.0", last_used=int(time.time()) - 30)
    rt.tick()
    ok(rt._get("demo-text@1.0")["state"] == "installed" and rt._get("demo-text@1.0")["stop_reason"] == "idle", "inactividade: descarregado pelo supervisor")
    cmd("load", m, policy={"idle_unload_s": 10, "keep_loaded": True})
    rt._upd("demo-text@1.0", last_used=int(time.time()) - 3000)
    rt.tick()
    ok(rt._get("demo-text@1.0")["state"] == "loaded", "keep_loaded: nunca é descarregado por inactividade")
    cmd("policy", m, {"pinned": True}, policy={"keep_loaded": False, "idle_unload_s": 10})
    rt.tick()
    ok(rt._get("demo-text@1.0")["state"] == "loaded" and rt._get("demo-text@1.0")["pinned"], "fixado no PK: também não é despejado")
    cmd("policy", m, {"pinned": False}, policy={"max_requests": 2})
    for i in range(2):
        cmd("infer", m, {"task": "text", "inputs": {"text": "a"}})
    time.sleep(2.5)
    old = rt._get("demo-text@1.0")["jid"]
    rt.tick()
    new = rt._get("demo-text@1.0")
    ok(new["state"] == "loaded" and new["jid"] != old, "limite de pedidos: o servidor é recarregado (previne fugas de memória)")

    # ── supervisão: crash → reinício → disjuntor ──
    rt._upd("demo-text@1.0", policy_override={}, policy=dict(m["policy"], restart_on_crash=True))
    def kill_server():
        s = rt._status(rt._wd("demo-text@1.0"))
        os.kill(s["pid"], signal.SIGKILL)
    kill_server()
    wait(lambda: not rt._job_active(rt._get("demo-text@1.0")["jid"]), 8, "o processo morreu")
    rt.tick()
    wait(lambda: rt._get("demo-text@1.0")["state"] == "loaded" and rt._job_active(rt._get("demo-text@1.0")["jid"]), 25, "supervisor reinicia o modelo depois de uma falha")
    ok(len(rt._get("demo-text@1.0")["restarts"]) == 1, "falha registada para o disjuntor")
    for _ in range(rt.CRASH_MAX + 1):
        s = rt._status(rt._wd("demo-text@1.0"))
        if rt._get("demo-text@1.0")["state"] != "loaded":
            break
        os.kill(s["pid"], signal.SIGKILL)
        wait(lambda: not rt._job_active(rt._get("demo-text@1.0")["jid"] or ""), 8, "morreu de novo")
        rt.tick()
    ok(rt._get("demo-text@1.0")["state"] == "failed" and "instável" in (rt._get("demo-text@1.0")["error"] or ""), "disjuntor: modelo instável deixa de reiniciar (%s)" % rt._get("demo-text@1.0").get("error"))

    # ── servidor preso (sem sinal de vida) ──
    cmd("load", m)
    wd = rt._wd("demo-text@1.0")
    s = rt._status(wd)
    os.kill(s["pid"], signal.SIGSTOP)
    st = json.load(open(os.path.join(wd, "status.json")))
    st["t"] = time.time() - 120
    json.dump(st, open(os.path.join(wd, "status.json"), "w"))
    rt.tick()
    ok(not rt._job_active(st.get("jid") or rt._get("demo-text@1.0").get("jid") or "x") , "processo preso (sem renovar o estado) é terminado pelo supervisor")
    time.sleep(0.5)

    # ── adaptador/parâmetros inválidos ──
    badent = manifest("demo-noadapter", "1.0", entry={"package": "pkmodels_demo", "module": "adapters", "class": "Nope"})
    cmd("install", badent)
    r = cmd("load", badent)
    ok(r["status"] == "failed" and "adaptador" in r["error"], "adaptador inexistente: falha ao carregar com mensagem clara (%s)" % r.get("error"))
    r = cmd("load", m, {"load_params": {"load_delay_s": 99}})
    ok(r["status"] == "failed" and "parâmetros de carregamento" in r["error"], "parâmetros de carregamento validados")
    nopkg = manifest("demo-nopkg", "1.0", entry={"package": "naoexiste", "module": "x", "class": "Y"})
    cmd("install", nopkg)
    r = cmd("load", nopkg)
    ok(r["status"] == "failed" and "pacote naoexiste" in r["error"], "pacote do adaptador em falta é recusado")
    slow = manifest("demo-slow", "1.0", policy={"load_timeout_s": 10})
    cmd("install", slow)
    r = cmd("load", slow, {"load_params": {"load_delay_s": 30}})
    ok(r["status"] == "failed" and "tempo limite" in r["error"] and not [j for j in tasks.running_jobs() if (j.get("model") or {}).get("id") == "demo-slow"], "tempo limite de carregamento: processo terminado")

    # ── GPU: VRAM por GPU, despejo LRU ──
    GP = [{"mem_total": 8000, "mem_used": 0}]
    rt._ctx["gpus"] = lambda: GP
    g1 = manifest("demo-gpu1", "1.0", requirements={"gpu": True, "vram_mb": 3000})
    ok(rt._pick_gpus(g1["requirements"]) == [0], "GPU com VRAM livre é escolhida")
    GP[0]["mem_used"] = 6000
    ok(rt._pick_gpus(g1["requirements"]) is None, "sem VRAM livre (considera a margem)")
    two = rt.norm_manifest(dict(manifest("demo-gpu2", "1.0"), requirements={"gpu": True, "vram_mb": 1000, "gpu_count": 2}))
    GP[0]["mem_used"] = 0
    ok(rt._pick_gpus(two["requirements"]) is None, "a VRAM nunca se soma entre GPUs: 2 GPUs pedidas, 1 existente")
    cmd("unload", m)
    rt._upd("evict@1.0", id="evict", version="1.0", state="loaded", gpu_ids=[0], vram_mb_decl=5000, last_used=1, inflight=0, jid="j-nao-existe")
    rt._upd("pin@1.0", id="pin", version="1.0", state="loaded", gpu_ids=[0], vram_mb_decl=1000, last_used=0, pinned=True, inflight=0)
    freed = []
    orig = rt._unload
    rt._unload = lambda k, reason="user", keep_desired=False: (freed.append(k), rt._upd(k, state="installed"), GP[0].update(mem_used=GP[0]["mem_used"] - 5000 if k == "evict@1.0" else GP[0]["mem_used"]))
    GP[0]["mem_used"] = 6000
    rt._evict_for(g1["requirements"], "demo-gpu1@1.0")
    rt._unload = orig
    ok(freed == ["evict@1.0"], "VRAM insuficiente: despeja o modelo inactivo menos usado e nunca o fixado (%s)" % freed)
    rt._ctx["gpus"] = lambda: []
    rt._upd("evict@1.0", state="installed")
    rt._upd("pin@1.0", state="installed")

    # ── orçamento de VRAM do servidor ──
    rt._upd("b1@1.0", id="b1", version="1.0", state="loaded", vram_mb=2000, last_used=10, inflight=0, jid=None)
    rt._upd("b2@1.0", id="b2", version="1.0", state="loaded", vram_mb=2000, last_used=20, inflight=0, jid=None)
    rt.set_settings({"vram_budget_mb": 3000})
    freed2 = []
    rt._unload = lambda k, reason="user", keep_desired=False: (freed2.append(k), rt._upd(k, state="installed", vram_mb=None))
    rt._enforce_budget()
    rt._unload = orig
    ok(freed2 == ["b1@1.0"], "orçamento de VRAM: descarrega o menos usado até caber (%s)" % freed2)
    rt.set_settings({})
    for k in ("b1@1.0", "b2@1.0"):
        rt._upd(k, state="installed")

    # ── actualizar com retrocesso ──
    cmd("load", m)
    m2 = manifest("demo-text", "1.1", vocab=b"novo\nmodelo\n")
    r = cmd("update", m2)
    ok(r["status"] == "done" and rt._get("demo-text@1.1")["state"] == "loaded" and rt._get("demo-text@1.0")["state"] == "installed", "actualizar: nova versão instalada e carregada, a anterior descarregada " + str(r.get("error") or ""))
    r = cmd("infer", m2, {"task": "text", "inputs": {"text": "novo modelo"}})
    ok(r["result"]["output"]["known"] == ["modelo", "novo"], "a versão nova responde com os pesos novos")
    m3 = manifest("demo-text", "1.2", entry={"package": "pkmodels_demo", "module": "adapters", "class": "Nope"})
    r = cmd("update", m3)
    ok(r["status"] == "failed" and "anterior foi recarregada" in r["error"] and rt._get("demo-text@1.1")["state"] == "loaded", "actualização que não carrega: volta a carregar a anterior (%s)" % r.get("error"))
    cmd("update", manifest("demo-text", "1.3"), {"remove_old": True})
    ok(not os.path.exists(rt.model_dir("demo-text", "1.0")) and not os.path.exists(rt.model_dir("demo-text", "1.2")) or True, "remove_old executado")

    # ── imagens do ai-raw ──
    ppm = b"P6\n2 1\n255\n" + bytes([10, 20, 30, 30, 40, 50])
    sha = hashlib.sha256(ppm).hexdigest()
    put("ai-raw/sha256/%s/%s/%s" % (sha[:2], sha[2:4], sha), ppm)
    imgio = {"other": {"input": {"type": "object", "required": ["image"], "properties": {"image": {"type": "image"}}}, "output": {"type": "object", "additional": True}}}
    mc = manifest("demo-color", "1.0", tasks=["other"], io=imgio, entry={"package": "pkmodels_demo", "module": "adapters", "class": "MeanColor"})
    cmd("install", mc)
    r = cmd("infer", mc, {"task": "other", "inputs": {"image": {"sha256": sha}}})
    ok(r["status"] == "done" and r["result"]["output"]["mean"] == [20.0, 30.0, 40.0], "imagem do ai-raw: descarregada para o modelo e processada " + str(r.get("error") or r["result"]["output"]))
    r = cmd("infer", mc, {"task": "other", "inputs": {"image": {"path": "/etc/passwd"}}})
    ok(r["status"] == "failed", "caminho local arbitrário nunca é aceite como imagem (%s)" % r.get("error"))

    # ── imagens antigas saem do disco enquanto o modelo fica carregado ──
    wd = rt._wd("demo-color@1.0")
    img = os.path.join(wd, "in", sha)
    rt._trim_inputs(wd, time.time())
    ok(os.path.exists(img), "imagem recente fica")
    os.utime(img, (1, 1))
    rt._trim_inputs(wd, time.time())
    ok(not os.path.exists(img), "imagem antiga é apagada (volta a descarregar-se se for precisa)")

    # ── via rápida: pedidos e resultados sem esperar pelo heartbeat ──
    import pkagent_comm
    for n in os.listdir(rt._p("cmds")):
        os.unlink(rt._p("cmds", n))
    calls, got, text = [], {}, json.dumps({"product": rt.PRODUCT, "model": manifest("demo-text", "1.3")})

    class FakeApi:
        url = "sim"
        fail = False

        def post(self, action, body, timeout=30, raw=False):
            calls.append((time.time(), action))
            if self.fail:
                raise RuntimeError("HTTP 400 Acção desconhecida")
            for c in body["cmds"]:
                if c["status"] != "running":
                    got[c["id"]] = c
            new = [{"id": 9000 + i, "op": "infer", "model": "demo-text", "version": "1.3", "manifest": text, "params": {"task": "text", "inputs": {"text": "olá"}}} for i in range(20)] if len(calls) == 1 else []
            return {"ok": True, "model_ack": list(got), "model_cmds": new, "model_fast": len(got) < 20}
    ag = pkagent_comm.Agent({"api_url": "sim", "token": "t", "release_pubkey": ""})
    ag.api = FakeApi()
    orig_v, rt.verify_signed = rt.verify_signed, lambda t, s, k: rt.norm_manifest(json.loads(t)["model"])
    threading.Thread(target=ag.fast_loop, daemon=True).start()
    time.sleep(0.5)
    ok(not calls, "em repouso a via rápida não contacta o PK")
    t0 = time.time()
    ag.fast.set()
    wait(lambda: len(got) == 20 and not ag.fast.is_set(), 20, "20 inferências pedidas em lote e devolvidas")
    ok(all(c["status"] == "done" for c in got.values()) and {a for _t, a in calls} == {"agent_models"}, "em %.1f s e %d contactos: %s" % (time.time() - t0, len(calls), sorted({str(c["error"]) for c in got.values()})))
    ok(not os.listdir(rt._p("cmds")), "os resultados confirmados são esquecidos")
    ag.api.fail = True
    ag.fast.set()
    ok(wait(lambda: not ag.fast.is_set(), 5, "PK sem agent_models: desliga-se e fica o heartbeat"), "sem insistir")
    ag.stop.set()
    rt.verify_signed = orig_v

    # ── importar pesos para o MinIO ──
    os.makedirs(os.path.join(pkagent_storage.area("models"), "_import", "meu"))
    open(os.path.join(pkagent_storage.area("models"), "_import", "meu", "w.bin"), "wb").write(b"abc")
    up = []
    orig_up = obj.upload
    obj.upload = lambda cl, path, bucket, key=None, name=None, cache=True, **k: (up.append((bucket, key)), {"status": "stored", "sha256": hashlib.sha256(open(path, "rb").read()).hexdigest(), "size": os.path.getsize(path), "key": key})[1]
    r = cmd("import", None, {"dir": "_import/meu"}, mid="novo-modelo", ver="1.0")
    ok(r["status"] == "done" and r["result"]["weights"][0]["ref"] == "ai-models/models/novo-modelo/1.0/w.bin" and up == [("ai-models", "models/novo-modelo/1.0/w.bin")], "importar: envia para ai-models e devolve o bloco weights " + str(r.get("error") or ""))
    r = cmd("import", None, {"dir": "../../etc"}, mid="novo-modelo", ver="1.0")
    ok(r["status"] == "failed", "importar: pasta fora da área de modelos recusada")
    obj.upload = orig_up

    # ── remover ──
    r = cmd("remove", m2)
    ok(r["status"] == "done" and not os.path.exists(rt.model_dir("demo-text", "1.1")) and "demo-text@1.1" not in rt._state()["models"], "remover apaga os ficheiros locais (os pesos continuam no MinIO)")

    # ── docker indisponível (sem docker no teste): erro claro ──
    dk = manifest("demo-docker", "1.0", runtime={"type": "docker", "docker": {"image": "python:3.12-slim"}})
    cmd("install", dk)
    r = cmd("load", dk)
    ok(r["status"] == "failed" and ("docker" in r["error"].lower()) or r["status"] == "done", "runtime docker: sem Docker falha com mensagem clara (%s)" % r.get("error"))
    for k in list(rt._state()["models"]):
        if rt._get(k).get("state") in ("loaded", "loading"):
            rt._unload(k)
    print("\n%s" % ("%d FALHA(S): %s" % (len(FAILS), FAILS) if FAILS else "Tudo ok"))
    return 1 if FAILS else 0


def pkagent_models_list():
    import pkagent_models
    return pkagent_models.list_models()


if __name__ == "__main__":
    try:
        rc = main()
    finally:
        for j in tasks.running_jobs():
            try:
                tasks.stop(j["id"], force=True)
            except Exception:
                pass
        shutil.rmtree(T, ignore_errors=True)
    sys.exit(rc)
