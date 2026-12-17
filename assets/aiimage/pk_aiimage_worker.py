#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
PK AI image worker — linha de comandos para trabalhos, plugins e modelos (usa pkagent_tasks/plugins/models).

Cada trabalho corre num processo próprio (sessão nova, não é filho do agente nem do serviço), por isso
actualizar ou reiniciar o agente não o interrompe. O registo fica em ~/.local/share/pk-aiimage/jobs/
e o agente reporta-o ao PK; enquanto houver trabalhos (ou processos na GPU) as actualizações normais esperam.

Uso (caminho estável: ~/.local/share/pk-aiimage/current/pk_aiimage_worker.py):
  pk_aiimage_worker.py run --name treino [--kind train|infer|other] [--cwd DIR] [--gpus 0,1] [--cpus 8] [--mem 32G] [--vram 20G] [--force] -- python train.py
      --gpus/--cpus/--mem/--vram: recursos reservados (aparecem no PK; --gpus limita CUDA_VISIBLE_DEVICES)
      --force: arrancar mesmo com o servidor em modo de manutenção
  pk_aiimage_worker.py list | logs ID [-f] [--err] | stop ID [--force] | result ID
  pk_aiimage_worker.py recover      (retoma trabalhos cujo monitor terminou; o agente fá-lo sozinho a cada minuto)
  pk_aiimage_worker.py plugins      (ambiente, recursos e parâmetros de cada plugin)
  pk_aiimage_worker.py plugin pkdemo.cpu_burn --params '{"seconds": 30}'   (ou --params @ficheiro.json)
      os parâmetros são validados pelo esquema do plugin; os recursos declarados pelo plugin são reservados e
      o trabalho só arranca se couberem nos livres
  pk_aiimage_worker.py models [list] | models add NOME VERSÃO FICHEIRO… [--framework X]
  pk_aiimage_worker.py store ingest PASTA|FICHEIRO… [--dataset NOME --version V]   (originais → ai-raw + manifesto)
  pk_aiimage_worker.py store put FICHEIRO bucket/chave | get bucket/chave DESTINO | ls bucket/prefixo | cache [--prune]
      transferências directas com o MinIO (o PK só assina URLs temporários; permissões do dono deste servidor)
  pk_aiimage_worker.py services [--allow docker] [--deny docker]
      serviços que o PK pode pedir para reiniciar (o agente pode sempre; os do sistema só se autorizados AQUI)
"""
import argparse
import json
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import pk_aiimage_agent as boot   # noqa: E402
import pkagent_executor             # noqa: E402
import pkagent_models               # noqa: E402
import pkagent_plugins              # noqa: E402
import pkagent_tasks                # noqa: E402

VERSION = boot.VERSION


def mb(v):
    """'32G', '512M', '1.5T' ou MB → MB."""
    if v in (None, ""):
        return None
    m = {"k": 1.0 / 1024, "m": 1, "g": 1024, "t": 1048576}
    s = str(v).strip().lower().rstrip("b").rstrip("i")
    return int(float(s[:-1]) * m[s[-1]]) if s and s[-1] in m else int(float(s))


def reserve_of(a):
    try:
        return pkagent_tasks.norm_reserve({"gpus": a.gpus, "cpus": a.cpus, "mem_mb": mb(a.mem), "vram_mb": mb(a.vram)})
    except ValueError as e:
        sys.exit("Reserva inválida: %s" % e)


def cmd_run(a):
    if not a.cmd:
        sys.exit("Falta o comando: … run --name X -- comando args")
    cmd = a.cmd[1:] if a.cmd[0] == "--" else a.cmd
    res = reserve_of(a)
    for w in pkagent_tasks.conflicts(res):
        print("aviso:", w, file=sys.stderr)
    try:
        jid = pkagent_tasks.launch(cmd, a.name, a.kind, a.cwd, foreground=a.foreground, reserve=res, force=a.force)
    except pkagent_tasks.Maintenance as e:
        sys.exit(str(e))
    if not a.foreground:
        print(jid)


def cmd_list(_a):
    mt = pkagent_tasks.maintenance()
    if mt.get("on"):
        print("** servidor em modo de manutenção%s **" % (": " + mt["note"] if mt.get("note") else ""))
    for j in pkagent_tasks.all_jobs():
        prog = j.get("progress") or {}
        print("%-26s %-8s %-6s %-22s %s%s" % (j["id"], j["status"], j.get("kind") or "", j["name"][:22],
                                             " ".join(j.get("cmd") or [])[:50] if not j.get("plugin") else "plugin " + j["plugin"],
                                             " (%s%%)" % prog["pct"] if prog.get("pct") is not None and j["status"] == "running" else ""))


def cmd_logs(a):
    p = pkagent_tasks.jpath(a.id, "err" if a.err else "log")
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
        pid = pkagent_tasks.stop(a.id, force=a.force)
    except (ValueError, OSError) as e:
        sys.exit(str(e))
    print("%s enviado a %s (%s)." % ("SIGKILL" if a.force else "Pedido de paragem", a.id, pid))


def cmd_recover(_a):
    for jid, act in pkagent_tasks.recover() or []:
        print(jid, act)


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
        if p.get("invalid"):
            print("%-32s INVÁLIDO: %s" % (p["id"], p["invalid"]))
            continue
        r = p.get("resources") or {}
        print("%-32s %-14s %-7s %s%s" % (p["id"], p["package"] + " " + p["version"], p["runtime"], p["description"],
                                       " [indisponível: %s]" % p["unavailable"] if p.get("unavailable") else ""))
        if r:
            print("    recursos: " + ", ".join("%s=%s" % kv for kv in sorted(r.items())))
        for k, d in sorted((p.get("params") or {}).items()):
            extra = ", ".join("%s=%s" % (x, d[x]) for x in ("default", "min", "max", "values", "area") if x in d)
            print("    --params %-16s %-6s %s%s%s" % (k, d["type"], "obrigatório " if d.get("required") else "",
                                                    d.get("description", ""), " (%s)" % extra if extra else ""))


def cmd_plugin(a):
    params = {}
    if a.params:
        try:
            params = json.load(open(a.params[1:])) if a.params.startswith("@") else json.loads(a.params)
        except (OSError, ValueError) as e:
            sys.exit("--params inválido: %s" % e)
    try:
        jid = pkagent_plugins.run(a.id, params, a.name, a.foreground, reserve=reserve_of(a), force=a.force)
    except KeyError as e:
        sys.exit(str(e).strip("'\""))
    except pkagent_executor.ParamError as e:
        sys.exit("Parâmetros inválidos: %s" % e)
    except (pkagent_tasks.Maintenance, pkagent_tasks.Refused, pkagent_executor.RuntimeUnavailable) as e:
        sys.exit(str(e))
    if not a.foreground:
        print(jid)


def cmd_store(a):
    import pkagent_objstore as st

    def bar(done, total, *rest):
        sys.stderr.write("\r  %5.1f%%  %s" % (100.0 * done / total if total else 100, " ".join(str(x) for x in rest)[:70].ljust(70)))
        sys.stderr.flush()
    try:
        if a.sop == "cache":
            if a.prune:
                print(json.dumps(st.cache_prune()))
            print(json.dumps(dict(st.cache_stats(), root=st.cache_root(), max_gb=st.settings().get("cache_gb"))))
            return
        cl = st.Client()
        if a.sop == "ingest":
            r = st.ingest(cl, a.paths, a.dataset, a.version, progress=lambda i, n, rel, s: bar(i, n, s, rel))
            sys.stderr.write("\n")
            print(json.dumps(r, indent=1))
        elif a.sop == "put":
            b, k = st.split_ref(a.ref)
            if not b:
                raise SystemExit("bucket desconhecido (%s)" % ", ".join(st.BUCKETS))
            r = st.upload(cl, a.file, b, None if b == "ai-raw" else (k or os.path.basename(a.file)), progress=bar, cache=False)
            sys.stderr.write("\n")
            print(json.dumps(r))
        elif a.sop == "get":
            b, k = st.split_ref(a.ref)
            if not b or not k:
                raise SystemExit("usa bucket/chave")
            dest = os.path.join(a.dest, os.path.basename(k)) if os.path.isdir(a.dest) else a.dest
            r = st.download(cl, dest, b, k, progress=bar)
            sys.stderr.write("\n")
            print(json.dumps(dict(r, dest=dest)))
        elif a.sop == "ls":
            b, k = st.split_ref(a.ref)
            if not b:
                raise SystemExit("bucket desconhecido (%s)" % ", ".join(st.BUCKETS))
            for o in st.list_objects(cl, b, k):
                print("%12d  %s" % (o["size"], o["key"]))
    except st.StoreError as e:
        sys.stderr.write("\n")
        raise SystemExit("erro: %s" % e)


def cmd_services(a):
    import pkagent_services
    cfg = boot.load_config() or {}
    cur = [s for s in cfg.get("allow_services") or [] if s in pkagent_services.SERVICES and s != "agent"]
    for s in a.allow + a.deny:
        if s not in pkagent_services.SERVICES or s == "agent":
            raise SystemExit("serviço desconhecido: %s (conhecidos: %s)" % (s, ", ".join(k for k in pkagent_services.SERVICES if k != "agent")))
    if a.allow or a.deny:
        cur = [s for s in dict.fromkeys(cur + a.allow) if s not in a.deny]
        cfg["allow_services"] = cur
        boot.save_config(cfg)
        print("Guardado em %s (o agente usa-o no próximo arranque)." % boot.CONFIG_FILE)
    for s, d in pkagent_services.SERVICES.items():
        print("%-22s %s" % (s, "autorizado" if s == "agent" or s in cur else "não autorizado"))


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


def res_args(p):
    p.add_argument("--gpus", help="GPUs reservadas, ex: 0,1")
    p.add_argument("--cpus", type=float, help="CPUs reservadas")
    p.add_argument("--mem", help="RAM reservada, ex: 32G")
    p.add_argument("--vram", help="VRAM reservada (total), ex: 20G")
    p.add_argument("--force", action="store_true", help="arrancar mesmo em modo de manutenção")


def main():
    ap = argparse.ArgumentParser(description="PK AI image worker v" + VERSION)
    sub = ap.add_subparsers(dest="op")
    r = sub.add_parser("run")
    r.add_argument("--name")
    r.add_argument("--kind", choices=["train", "infer", "other"], default="other")
    r.add_argument("--cwd")
    r.add_argument("--foreground", action="store_true", help="não se desliga do terminal")
    for p in (r,):
        res_args(p)
    r.add_argument("cmd", nargs=argparse.REMAINDER)
    sub.add_parser("list")
    lg = sub.add_parser("logs")
    lg.add_argument("id")
    lg.add_argument("-f", "--follow", action="store_true")
    lg.add_argument("--err", action="store_true", help="stderr (trabalhos do executor)")
    st = sub.add_parser("stop")
    st.add_argument("id")
    st.add_argument("--force", action="store_true", help="SIGKILL imediato")
    sub.add_parser("result").add_argument("id")
    sub.add_parser("recover")
    sub.add_parser("plugins")
    pl = sub.add_parser("plugin")
    pl.add_argument("id", help="pacote.plugin")
    pl.add_argument("--params", help="JSON ou @ficheiro.json")
    pl.add_argument("--name")
    pl.add_argument("--foreground", action="store_true")
    res_args(pl)
    mo = sub.add_parser("models")
    ms = mo.add_subparsers(dest="mop")
    ms.add_parser("list")
    ma = ms.add_parser("add")
    ma.add_argument("name")
    ma.add_argument("version")
    ma.add_argument("files", nargs="+")
    ma.add_argument("--framework")
    ma.add_argument("--notes")
    so = sub.add_parser("store")
    ss = so.add_subparsers(dest="sop")
    si = ss.add_parser("ingest")
    si.add_argument("paths", nargs="+")
    si.add_argument("--dataset")
    si.add_argument("--version")
    sp = ss.add_parser("put")
    sp.add_argument("file")
    sp.add_argument("ref")
    sg = ss.add_parser("get")
    sg.add_argument("ref")
    sg.add_argument("dest")
    ss.add_parser("ls").add_argument("ref")
    ss.add_parser("cache").add_argument("--prune", action="store_true")
    sv = sub.add_parser("services")
    sv.add_argument("--allow", action="append", default=[])
    sv.add_argument("--deny", action="append", default=[])
    a = ap.parse_args()
    fn = {"services": cmd_services, "store": cmd_store, "run": cmd_run, "list": cmd_list, "logs": cmd_logs, "stop": cmd_stop, "result": cmd_result, "recover": cmd_recover,
          "plugins": cmd_plugins, "plugin": cmd_plugin, "models": cmd_models}.get(a.op)
    if not fn:
        return ap.print_help()
    fn(a)


if __name__ == "__main__":
    main()
