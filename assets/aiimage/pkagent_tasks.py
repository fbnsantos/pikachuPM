# -*- coding: utf-8 -*-
"""Execução de tarefas pesadas (treino, inferência, plugins) fora do processo do agente.

Cada trabalho corre num processo próprio: duplo fork + sessão nova (não é filho do agente, do supervisor nem
do terminal). Um processo "monitor" pequeno espera pelo comando e regista o estado final; o agente só lê os
ficheiros jobs/<id>.json|log. Actualizar, reiniciar ou parar o agente não interrompe os trabalhos (o serviço
systemd usa KillMode=process — ver pkagent_install). Enquanto houver trabalhos a correr (ou processos na GPU),
as actualizações normais do agente esperam.
"""
import json
import os
import signal
import subprocess
import sys
import tempfile
import time

import pk_aiimage_agent as boot

KINDS = ("train", "infer", "plugin", "other")
KEEP_DONE = 200            # registos de trabalhos terminados guardados (os mais recentes)


def jobs_dir():
    return boot.JOBS_DIR


def jpath(jid, ext="json"):
    return os.path.join(jobs_dir(), "%s.%s" % (jid, ext))


def save(job):
    os.makedirs(jobs_dir(), mode=0o700, exist_ok=True)
    fd, tmp = tempfile.mkstemp(prefix=".tmp-", dir=jobs_dir())
    with os.fdopen(fd, "w") as f:
        json.dump(job, f)
    os.replace(tmp, jpath(job["id"]))


def load(jid):
    with open(jpath(jid)) as f:
        return json.load(f)


def update(jid, **kv):
    """Actualiza campos de um trabalho sem apagar os que outro processo escreveu (progresso, resultado)."""
    try:
        j = load(jid)
    except (OSError, ValueError):
        return
    j.update(kv)
    save(j)


def new_id():
    return time.strftime("%Y%m%d-%H%M%S-") + os.urandom(3).hex()


def launch(cmd, name=None, kind="other", cwd=None, env=None, meta=None, foreground=False, jid=None):
    """Arranca `cmd` num processo próprio. Devolve o id (no processo que chamou; o monitor nunca regressa)."""
    if not cmd:
        raise ValueError("comando vazio")
    jid = jid or new_id()
    job = {"id": jid, "name": (name or os.path.basename(cmd[0]))[:80], "kind": kind if kind in KINDS else "other",
           "cmd": list(cmd), "cwd": os.path.abspath(cwd or os.getcwd()), "status": "starting", "pid": None,
           "started": int(time.time()), "ended": None, "exit_code": None, "worker": boot.VERSION}
    job.update(meta or {})
    save(job)
    if not foreground:
        sys.stdout.flush()
        sys.stderr.flush()
        if os.fork() > 0:
            return jid
        os.setsid()
        if os.fork() > 0:
            os._exit(0)
        devnull = os.open(os.devnull, os.O_RDWR)
        for fd in (0, 1, 2):
            os.dup2(devnull, fd)
        try:
            _monitor(job, env)
        finally:
            os._exit(0)
    _monitor(job, env)
    return jid


def _monitor(job, env):
    jid = job["id"]
    e = dict(os.environ, PK_AIIMAGE_JOB_ID=jid, **(env or {}))
    with open(jpath(jid, "log"), "ab") as logf:
        try:
            p = subprocess.Popen(job["cmd"], cwd=job["cwd"], stdout=logf, stderr=subprocess.STDOUT,
                                 stdin=subprocess.DEVNULL, env=e)
        except OSError as ex:
            logf.write(("pk-worker: não foi possível arrancar: %s\n" % ex).encode())
            update(jid, status="failed", ended=int(time.time()), exit_code=127)
            return
        update(jid, status="running", pid=p.pid, monitor_pid=os.getpid())
        for s in (signal.SIGTERM, signal.SIGINT, signal.SIGHUP):
            signal.signal(s, lambda sig, _f: p.send_signal(sig))
        rc = p.wait()
    update(jid, status="done" if rc == 0 else "failed", ended=int(time.time()), exit_code=rc)


def all_jobs():
    out = []
    try:
        names = sorted(os.listdir(jobs_dir()))
    except OSError:
        return out
    for n in names:
        if not n.endswith(".json") or n.count(".") != 1:   # <id>.json (não .params.json / .result.json)
            continue
        try:
            with open(os.path.join(jobs_dir(), n)) as f:
                j = json.load(f)
        except (OSError, ValueError):
            continue
        if j.get("status") in ("running", "starting") and j.get("pid") and not boot.pid_alive(j.get("pid")):
            j["status"] = "lost"
        out.append(j)
    return out


def list_jobs(limit_done=5):
    """Resumo para o PK: em curso + os últimos terminados."""
    keys = ("id", "name", "kind", "status", "pid", "started", "ended", "exit_code", "plugin", "progress")
    out = [{k: j.get(k) for k in keys} for j in all_jobs()]
    running = [j for j in out if j["status"] in ("running", "starting")]
    done = sorted([j for j in out if j["status"] not in ("running", "starting")], key=lambda j: j.get("ended") or 0)
    return running + (done[-limit_done:] if limit_done else [])


def running_jobs():
    return [j for j in all_jobs() if j.get("status") in ("running", "starting")]


def busy_info(metrics):
    jobs = running_jobs()
    gp = metrics.gpu_procs()
    return {"busy": bool(jobs or gp), "jobs": len(jobs), "gpu_procs": len(gp),
            "gpu_names": sorted({p["name"] for p in gp})[:10]}


def stop(jid):
    j = load(jid)
    if j.get("status") != "running" or not boot.pid_alive(j.get("pid")):
        raise ValueError("O trabalho %s não está a correr." % jid)
    os.kill(j["pid"], signal.SIGTERM)
    return j["pid"]


def prune(keep=KEEP_DONE, min_age_days=30):
    """Apaga registos antigos de trabalhos terminados (mantém os `keep` mais recentes)."""
    done = sorted([j for j in all_jobs() if j.get("status") not in ("running", "starting")], key=lambda j: j.get("ended") or 0)
    cut = time.time() - min_age_days * 86400
    n = 0
    for j in done[:-keep] if len(done) > keep else []:
        if (j.get("ended") or 0) < cut:
            for ext in ("json", "log", "result.json", "params.json"):
                try:
                    os.remove(jpath(j["id"], ext))
                except OSError:
                    pass
            n += 1
    return n


def selftest():
    assert len(new_id()) > 15
