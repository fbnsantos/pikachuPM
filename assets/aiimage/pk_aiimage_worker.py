#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
PK AI image worker — linha de comandos para trabalhos, plugins e modelos (usa pkagent_tasks/plugins/models).

Cada trabalho corre num processo próprio (sessão nova, não é filho do agente nem do serviço), por isso
actualizar ou reiniciar o agente não o interrompe. O registo fica em ~/.local/share/pk-aiimage/jobs/
e o agente reporta-o ao PK; enquanto houver trabalhos (ou processos na GPU) as actualizações normais esperam.

Uso (caminho estável: ~/.local/share/pk-aiimage/current/pk_aiimage_worker.py):
  pk_aiimage_worker.py run --name treino [--kind train|infer|other] [--cwd DIR] -- python train.py --epochs 10
  pk_aiimage_worker.py list | logs ID [-f] | stop ID | result ID
  pk_aiimage_worker.py plugins
  pk_aiimage_worker.py plugin imgtools.image_stats --params '{"path": "/dados/imagens"}'   (ou --params @ficheiro.json)
  pk_aiimage_worker.py models [list] | models add NOME VERSÃO FICHEIRO… [--framework X]
"""
import argparse
import json
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import pk_aiimage_agent as boot   # noqa: E402
import pkagent_models               # noqa: E402
import pkagent_plugins              # noqa: E402
import pkagent_tasks                # noqa: E402

VERSION = boot.VERSION


def cmd_run(a):
    if not a.cmd:
        sys.exit("Falta o comando: … run --name X -- comando args")
    cmd = a.cmd[1:] if a.cmd[0] == "--" else a.cmd
    jid = pkagent_tasks.launch(cmd, a.name, a.kind, a.cwd, foreground=a.foreground)
    if not a.foreground:
        print(jid)


def cmd_list(_a):
    for j in pkagent_tasks.all_jobs():
        prog = j.get("progress") or {}
        print("%-26s %-8s %-6s %-22s %s%s" % (j["id"], j["status"], j.get("kind") or "", j["name"][:22],
                                             " ".join(j.get("cmd") or [])[:50] if not j.get("plugin") else "plugin " + j["plugin"],
                                             " (%s%%)" % prog["pct"] if prog.get("pct") is not None and j["status"] == "running" else ""))


def cmd_logs(a):
    p = pkagent_tasks.jpath(a.id, "log")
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
            elif pkagent_tasks.load(a.id)["status"] not in ("running", "starting"):
                break
            time.sleep(1)


def cmd_stop(a):
    try:
        pid = pkagent_tasks.stop(a.id)
    except (ValueError, OSError) as e:
        sys.exit(str(e))
    print("SIGTERM enviado a %s (pid %s)." % (a.id, pid))


def cmd_result(a):
    p = pkagent_tasks.jpath(a.id, "result.json")
    if not os.path.exists(p):
        sys.exit("Sem resultado para %s (estado: %s)" % (a.id, pkagent_tasks.load(a.id).get("status")))
    with open(p) as f:
        print(f.read())


def cmd_plugins(_a):
    ps = pkagent_plugins.report()
    if not ps:
        print("Nenhum plugin instalado (vêm nos pacotes aprovados no PK → Agent Updates → Pacotes).")
    for p in ps:
        print("%-32s %-10s %s" % (p["id"], p["package"] + " " + p["version"], p["description"]))


def cmd_plugin(a):
    params = {}
    if a.params:
        try:
            params = json.load(open(a.params[1:])) if a.params.startswith("@") else json.loads(a.params)
        except (OSError, ValueError) as e:
            sys.exit("--params inválido: %s" % e)
    try:
        jid = pkagent_plugins.run(a.id, params, a.name, a.foreground)
    except KeyError as e:
        sys.exit(str(e).strip("'\""))
    if not a.foreground:
        print(jid)


def cmd_models(a):
    if a.mop == "add":
        try:
            m = pkagent_models.register(a.name, a.version, a.files, a.framework or "", a.notes or "")
        except ValueError as e:
            sys.exit(str(e))
        print("Registado %s %s (%d ficheiro(s))." % (m["name"], m["version"], len(m["files"])))
        return
    for m in pkagent_models.list_models():
        print("%-30s %-12s %-12s %8.1f MB" % (m["name"], m["version"], m.get("framework", ""),
                                              sum(f["size"] for f in m["files"]) / 1048576.0))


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
    for n in ("stop", "result"):
        sub.add_parser(n).add_argument("id")
    sub.add_parser("plugins")
    pl = sub.add_parser("plugin")
    pl.add_argument("id", help="pacote.plugin")
    pl.add_argument("--params", help="JSON ou @ficheiro.json")
    pl.add_argument("--name")
    pl.add_argument("--foreground", action="store_true")
    mo = sub.add_parser("models")
    ms = mo.add_subparsers(dest="mop")
    ms.add_parser("list")
    ma = ms.add_parser("add")
    ma.add_argument("name")
    ma.add_argument("version")
    ma.add_argument("files", nargs="+")
    ma.add_argument("--framework")
    ma.add_argument("--notes")
    a = ap.parse_args()
    fn = {"run": cmd_run, "list": cmd_list, "logs": cmd_logs, "stop": cmd_stop, "result": cmd_result,
          "plugins": cmd_plugins, "plugin": cmd_plugin, "models": cmd_models}.get(a.op)
    if not fn:
        return ap.print_help()
    fn(a)


if __name__ == "__main__":
    main()
