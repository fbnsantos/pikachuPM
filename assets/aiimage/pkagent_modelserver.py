# -*- coding: utf-8 -*-
"""Servidor de um modelo carregado (Model Runtime). Corre DENTRO do ambiente do modelo — o Python do agente, um venv
ou um contentor Docker — e só usa a biblioteca padrão (os pesos e as bibliotecas pesadas vêm do ambiente).

    python3 -I pkagent_modelserver.py <spec.json>          serve até receber "unload" ou SIGTERM
    python3 -I pkagent_modelserver.py --check <spec.json>   importa o adaptador sem carregar pesos (verificação)

Protocolo por ficheiros na pasta de trabalho (funciona igual em Docker, sem sockets nem portas):
    req/<id>.json   {"op": "predict", "task": …, "inputs": {…}}  |  {"op": "unload"|"ping"}   (o agente escreve .tmp e renomeia)
    res/<id>.json   {"ok": true, "output": {…}, "ms": 12.3}  |  {"ok": false, "error": "…", "kind": "input|runtime"}
    status.json     {"state": "loading|loaded|unloading|failed", "pid", "rss_mb", "vram_mb", "requests", "errors", "load_s", …}
                    renovado a cada 2 s (o agente vigia-o: sem renovar durante 30 s → o processo é terminado).
A saída vai para o stdout (registo do trabalho). O adaptador é uma subclasse de pkmodel.ModelPlugin.
"""
import importlib
import json
import os
import signal
import sys
import threading
import time
import traceback

HERE = os.path.dirname(os.path.abspath(__file__))


def _rss_mb():
    try:
        with open("/proc/self/status") as f:
            for l in f:
                if l.startswith("VmRSS:"):
                    return int(l.split()[1]) // 1024
    except OSError:
        pass
    return None


def _write(path, obj):
    tmp = path + ".tmp"
    with open(tmp, "w") as f:
        json.dump(obj, f)
    os.replace(tmp, path)


def _log(msg):
    print(time.strftime("%H:%M:%S"), msg, flush=True)


def main(argv):
    check = "--check" in argv
    args = [a for a in argv if not a.startswith("--")]
    with open(args[0]) as f:
        spec = json.load(f)
    for d in (spec.get("agent_dir"), "/pk", HERE):     # pkmodel.py: pasta da release (processo local) ou /pk (Docker)
        if d and os.path.isdir(d) and d not in sys.path:
            sys.path.append(d)
    pkg = spec.get("package_dir")
    if pkg and os.path.isdir(pkg):
        sys.path.insert(0, pkg)
    import pkmodel
    workdir = spec["workdir"]
    os.makedirs(os.path.join(workdir, "req"), exist_ok=True)
    os.makedirs(os.path.join(workdir, "res"), exist_ok=True)
    sfile = os.path.join(workdir, "status.json")
    stat = {"state": "loading", "pid": os.getpid(), "requests": 0, "errors": 0, "consecutive_errors": 0, "started": int(time.time()),
            "loaded_at": None, "load_s": None, "last_used": None, "vram_mb": None, "ram_mb": None, "inflight": 0, "error": None}
    lock = threading.Lock()
    stop = threading.Event()

    def publish():
        with lock:
            stat["rss_mb"] = _rss_mb()
            stat["t"] = time.time()
            _write(sfile, stat)

    def fail(state, msg):
        stat.update(state=state, error=str(msg)[:500])
        publish()

    entry = spec["entry"]
    try:
        mod = importlib.import_module(entry["module"])
        cls = getattr(mod, entry["class"])
        if not (isinstance(cls, type) and issubclass(cls, pkmodel.ModelPlugin)):
            raise TypeError("%s.%s não herda de pkmodel.ModelPlugin" % (entry["module"], entry["class"]))
    except Exception as e:
        _log("adaptador inválido: %s: %s" % (type(e).__name__, e))
        fail("failed", "adaptador: %s: %s" % (type(e).__name__, e))
        return 2
    if check:
        _log("adaptador %s.%s importado" % (entry["module"], entry["class"]))
        publish()
        return 0
    ios = {t: {"input": pkmodel.norm_schema(v["input"]), "output": pkmodel.norm_schema(v["output"])} for t, v in (spec.get("io") or {}).items()}
    pschema = pkmodel.norm_schema(spec["params_schema"]) if spec.get("params_schema") else None
    params = spec.get("params") or {}
    if pschema:
        params, errs = pkmodel.validate(pschema, params)
        if errs:
            fail("failed", "parâmetros de carregamento inválidos: " + "; ".join(errs[:3]))
            return 2
    gpu_ids = spec.get("gpu_ids") or []
    ctx = pkmodel.ModelContext(spec, _log, spec.get("weights") or {}, "cuda:0" if gpu_ids else "cpu", gpu_ids, params)

    def term(*_a):
        stop.set()
        ctx.stopping = True
    signal.signal(signal.SIGTERM, term)
    signal.signal(signal.SIGINT, term)
    inst = cls()
    publish()
    t0 = time.time()
    try:
        inst.load(ctx)
    except BaseException as e:
        _log("falha ao carregar: " + "".join(traceback.format_exception_only(type(e), e)).strip())
        fail("failed", "load: %s: %s" % (type(e).__name__, e))
        return 3
    stat.update(state="loaded", loaded_at=int(time.time()), load_s=round(time.time() - t0, 2))
    _poll_mem(inst, stat)
    publish()
    _log("modelo %s %s carregado em %.1fs" % (spec.get("model_id"), spec.get("version"), stat["load_s"]))

    def beat():
        while not stop.wait(2):
            _poll_mem(inst, stat)
            publish()
    threading.Thread(target=beat, daemon=True).start()

    sem = threading.Semaphore(max(1, int(spec.get("max_concurrency") or 1)))
    seen = set()

    def handle(rid, path):
        sem.acquire()
        try:
            with open(path) as f:
                req = json.load(f)
            op = req.get("op")
            if op == "ping":
                res = {"ok": True, "output": {"state": stat["state"]}}
            elif op == "unload":
                res = {"ok": True, "output": {}}
                stop.set()
            elif op == "predict":
                res = _predict(inst, ctx, ios, req, workdir, stat, lock)
            else:
                res = {"ok": False, "error": "operação desconhecida", "kind": "input"}
        except Exception as e:
            res = {"ok": False, "error": "pedido ilegível: %s" % e, "kind": "input"}
        finally:
            try:
                os.unlink(path)
            except OSError:
                pass
        _write(os.path.join(workdir, "res", rid + ".json"), res)
        sem.release()

    reqdir = os.path.join(workdir, "req")
    while not stop.is_set():
        try:
            names = sorted(n for n in os.listdir(reqdir) if n.endswith(".json"))
        except OSError:
            names = []
        for n in names:
            rid = n[:-5]
            if rid in seen or not rid.replace("-", "").replace("_", "").isalnum():
                continue
            seen.add(rid)
            threading.Thread(target=handle, args=(rid, os.path.join(reqdir, n)), daemon=True).start()
        if len(seen) > 5000:
            seen.clear()
        if not names:
            stop.wait(0.02)
    stat["state"] = "unloading"
    publish()
    for _ in range(300):          # pedidos em curso terminam antes de libertar o modelo (máx. 30 s)
        if not stat["inflight"]:
            break
        time.sleep(0.1)
    try:
        inst.unload()
    except Exception as e:
        _log("unload falhou: %s" % e)
    stat["state"] = "unloaded"
    publish()
    return 0


def _poll_mem(inst, stat):
    try:
        m = inst.memory()
        if isinstance(m, dict):
            for k in ("vram_mb", "ram_mb"):
                if isinstance(m.get(k), (int, float)):
                    stat[k] = int(m[k])
    except Exception:
        pass


def _predict(inst, ctx, ios, req, workdir, stat, lock):
    import pkmodel
    task = req.get("task")
    io = ios.get(task)
    if not io:
        return {"ok": False, "error": "tarefa %r não suportada (suportadas: %s)" % (task, ", ".join(ios) or "—"), "kind": "input"}
    inputs, errs = pkmodel.validate(io["input"], req.get("inputs"))
    if errs:
        return {"ok": False, "error": "entrada inválida: " + "; ".join(errs[:5]), "kind": "input"}
    _abs_images(io["input"], inputs, workdir)
    with lock:
        stat["inflight"] += 1
    t0 = time.time()
    try:
        out = inst.predict(task, inputs, ctx)
        out, oerrs = pkmodel.validate(io["output"], out)
        if oerrs:
            raise ValueError("saída fora do esquema: " + "; ".join(oerrs[:5]))
        json.dumps(out)
        with lock:
            stat["requests"] += 1
            stat["consecutive_errors"] = 0
            stat["last_used"] = int(time.time())
        return {"ok": True, "output": out, "ms": round((time.time() - t0) * 1000, 1)}
    except BaseException as e:
        with lock:
            stat["errors"] += 1
            stat["consecutive_errors"] += 1
        _log("predict falhou: " + "".join(traceback.format_exception_only(type(e), e)).strip())
        return {"ok": False, "error": "%s: %s" % (type(e).__name__, e), "kind": "runtime", "ms": round((time.time() - t0) * 1000, 1)}
    finally:
        with lock:
            stat["inflight"] -= 1


def _abs_images(schema, value, workdir):
    """As imagens `path` relativas (preparadas pelo agente em in/) passam a absolutas dentro da pasta de trabalho."""
    t = schema["type"]
    if t == "image" and isinstance(value, dict) and isinstance(value.get("path"), str) and not os.path.isabs(value["path"]):
        p = os.path.normpath(os.path.join(workdir, value["path"]))
        if p.startswith(os.path.normpath(workdir) + os.sep):
            value["path"] = p
    elif t == "object" and isinstance(value, dict):
        for k, sub in schema.get("properties", {}).items():
            if k in value:
                _abs_images(sub, value[k], workdir)
    elif t == "array" and isinstance(value, list) and "items" in schema:
        for v in value:
            _abs_images(schema["items"], v, workdir)


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
