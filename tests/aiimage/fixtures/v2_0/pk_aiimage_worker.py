#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
PK AI image worker — executa trabalhos de treino/inferência separados do agente de comunicação.

Cada trabalho corre num processo próprio (sessão nova, não é filho do agente nem do serviço), por isso
actualizar ou reiniciar o agente não o interrompe. O registo fica em ~/.local/share/pk-aiimage/jobs/
e o agente reporta-o ao PK; enquanto houver trabalhos (ou processos na GPU) as actualizações normais
esperam.

Uso (o caminho estável é ~/.local/share/pk-aiimage/current/pk_aiimage_worker.py):
  pk_aiimage_worker.py run --name treino-sd [--kind train|infer] [--cwd DIR] -- python train.py --epochs 10
  pk_aiimage_worker.py list
  pk_aiimage_worker.py logs ID [-f]
  pk_aiimage_worker.py stop ID

Só usa a biblioteca padrão do Python (3.6+).
"""

import argparse
import json
import os
import signal
import subprocess
import sys
import tempfile
import time

VERSION = "2.0.0"
JOBS_DIR = os.path.join(os.environ.get("PK_AIIMAGE_INSTALL_DIR") or os.path.join(os.path.expanduser("~"), ".local", "share", "pk-aiimage"), "jobs")


def jpath(jid, ext="json"):
    return os.path.join(JOBS_DIR, "%s.%s" % (jid, ext))


def save(job):
    fd, tmp = tempfile.mkstemp(prefix=".tmp-", dir=JOBS_DIR)
    with os.fdopen(fd, "w") as f:
        json.dump(job, f)
    os.replace(tmp, jpath(job["id"]))


def load(jid):
    with open(jpath(jid)) as f:
        return json.load(f)


def alive(pid):
    try:
        os.kill(int(pid), 0)
        return True
    except (OSError, ValueError, TypeError):
        return False


def cmd_run(a):
    if not a.cmd:
        sys.exit("Falta o comando: … run --name X -- comando args")
    cmd = a.cmd[1:] if a.cmd[0] == "--" else a.cmd
    os.makedirs(JOBS_DIR, mode=0o700, exist_ok=True)
    jid = time.strftime("%Y%m%d-%H%M%S-") + os.urandom(3).hex()
    job = {"id": jid, "name": (a.name or os.path.basename(cmd[0]))[:80], "kind": a.kind, "cmd": cmd,
           "cwd": os.path.abspath(a.cwd or os.getcwd()), "status": "starting", "pid": None,
           "started": int(time.time()), "ended": None, "exit_code": None, "worker": VERSION}
    save(job)
    if not a.foreground:
        # desliga-se do terminal e do processo que o lançou (duplo fork + sessão nova)
        if os.fork() > 0:
            print(jid)
            return
        os.setsid()
        if os.fork() > 0:
            os._exit(0)
        devnull = os.open(os.devnull, os.O_RDWR)
        for fd in (0, 1, 2):
            os.dup2(devnull, fd)
    with open(jpath(jid, "log"), "ab") as logf:
        try:
            p = subprocess.Popen(cmd, cwd=job["cwd"], stdout=logf, stderr=subprocess.STDOUT, stdin=subprocess.DEVNULL)
        except OSError as e:
            logf.write(("pk-worker: não foi possível arrancar: %s\n" % e).encode())
            job.update(status="failed", ended=int(time.time()), exit_code=127)
            save(job)
            return
        job.update(status="running", pid=p.pid, monitor_pid=os.getpid())
        save(job)
        for s in (signal.SIGTERM, signal.SIGINT, signal.SIGHUP):
            signal.signal(s, lambda sig, _f: p.send_signal(sig))
        rc = p.wait()
    job.update(status="done" if rc == 0 else "failed", ended=int(time.time()), exit_code=rc)
    save(job)


def cmd_list(_a):
    try:
        names = sorted(n for n in os.listdir(JOBS_DIR) if n.endswith(".json"))
    except OSError:
        names = []
    for n in names:
        j = load(n[:-5])
        st = j["status"]
        if st == "running" and not alive(j.get("pid")):
            st = "lost"
        print("%-26s %-8s %-6s %-20s %s" % (j["id"], st, j.get("kind") or "", j["name"], " ".join(j["cmd"])[:60]))


def cmd_logs(a):
    p = jpath(a.id, "log")
    if not os.path.exists(p):
        sys.exit("Sem registo para %s" % a.id)
    with open(p, "rb") as f:
        sys.stdout.buffer.write(f.read())
        sys.stdout.flush()
        while a.follow:
            b = f.read()
            if b:
                sys.stdout.buffer.write(b)
                sys.stdout.flush()
            elif load(a.id)["status"] != "running":
                break
            time.sleep(1)


def cmd_stop(a):
    j = load(a.id)
    if j["status"] != "running" or not alive(j.get("pid")):
        sys.exit("O trabalho %s não está a correr." % a.id)
    os.kill(j["pid"], signal.SIGTERM)
    print("SIGTERM enviado a %s (pid %s)." % (a.id, j["pid"]))


def main():
    ap = argparse.ArgumentParser(description="PK AI image worker v" + VERSION)
    sub = ap.add_subparsers(dest="op")
    r = sub.add_parser("run")
    r.add_argument("--name")
    r.add_argument("--kind", choices=["train", "infer", "other"], default="other")
    r.add_argument("--cwd")
    r.add_argument("--foreground", action="store_true", help="não se desliga do terminal")
    r.add_argument("cmd", nargs=argparse.REMAINDER)
    sub.add_parser("list")
    lg = sub.add_parser("logs")
    lg.add_argument("id")
    lg.add_argument("-f", "--follow", action="store_true")
    st = sub.add_parser("stop")
    st.add_argument("id")
    a = ap.parse_args()
    if a.op == "run":
        return cmd_run(a)
    if a.op == "list":
        return cmd_list(a)
    if a.op == "logs":
        return cmd_logs(a)
    if a.op == "stop":
        return cmd_stop(a)
    ap.print_help()


if __name__ == "__main__":
    main()
