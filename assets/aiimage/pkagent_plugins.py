# -*- coding: utf-8 -*-
"""Plugins de processamento, fornecidos pelos pacotes (pkagent_packages).

Um pacote declara no manifesto (vem do package.json no PK):
    "plugins": {"image_stats": {"module": "imgtools", "function": "image_stats",
                                "kind": "infer", "description": "…"}}
O plugin "imgtools.image_stats" é uma função  fn(params: dict, ctx) -> dict  e corre SEMPRE como trabalho do
pkagent_tasks, num processo próprio, nunca dentro do agente:  python3 pkagent_plugins.py exec <job>
O ctx dá: ctx.job_id, ctx.workdir (data/results/<job>/), ctx.data_dir, ctx.log(msg), ctx.progress(pct, msg),
ctx.model_path(nome, versão=None). O resultado (dict JSON) fica em jobs/<job>.result.json.
Tarefas do Job Manager (pkagent_djobs) dão também: ctx.uuid, ctx.run_id, ctx.inputs / ctx.outputs (referências
[{"kind": "s3"|"path"|"model"|"dataset"|"job"|"url", "ref": "…"}]) e ctx.resume ({"run_id", "workdir"} da execução
interrompida que se está a recuperar, ou None) — um plugin que guarde checkpoints em ctx.workdir pode continuar daí.
"""
import json
import os
import re
import sys
import time
import traceback

if __name__ == "__main__":   # processo do trabalho: importar o bootstrap e os módulos desta release
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import pk_aiimage_agent as boot
import pkagent_models
import pkagent_packages
import pkagent_storage
import pkagent_tasks

ID_RE = re.compile(r"^([a-z][a-z0-9_]{1,39})\.([A-Za-z_][A-Za-z0-9_]{0,63})$")


def discover():
    """{id: {package, version, dir, module, function, kind, description}} dos pacotes activos."""
    out = {}
    for name, ver, d, m in pkagent_packages.active():
        for pid, p in (m.get("plugins") or {}).items():
            if not isinstance(p, dict) or not re.match(r"^[A-Za-z_]\w{0,63}$", str(pid)):
                continue
            if not re.match(r"^[A-Za-z_][\w.]{0,100}$", str(p.get("module", ""))) or not re.match(r"^[A-Za-z_]\w{0,63}$", str(p.get("function", ""))):
                continue
            out["%s.%s" % (name, pid)] = {"package": name, "version": ver, "dir": d, "module": p["module"],
                                          "function": p["function"], "kind": p.get("kind") if p.get("kind") in ("train", "infer") else "plugin",
                                          "description": str(p.get("description", ""))[:200]}
    return out


def report():
    return [{"id": k, "package": v["package"], "version": v["version"], "kind": v["kind"], "description": v["description"]}
            for k, v in sorted(discover().items())]


def run(plugin_id, params=None, name=None, foreground=False, reserve=None, force=False, jid=None, timeout=None, meta=None):
    """Lança o plugin como trabalho independente. Devolve o id do trabalho.
    meta: campos extra guardados no registo do trabalho (o Job Manager usa "uuid" e "djob")."""
    p = discover().get(plugin_id)
    if not p:
        raise KeyError("plugin %s não instalado (ver: pk_aiimage_worker.py plugins)" % plugin_id)
    if pkagent_tasks.maintenance().get("on") and not force:
        raise pkagent_tasks.Maintenance("Servidor em modo de manutenção no PK. Usa --force para arrancar na mesma.")
    jid = jid or pkagent_tasks.new_id()
    os.makedirs(boot.JOBS_DIR, mode=0o700, exist_ok=True)
    with open(pkagent_tasks.jpath(jid, "params.json"), "w") as f:
        json.dump(params or {}, f)
    me = os.path.join(os.path.dirname(os.path.abspath(__file__)), "pkagent_plugins.py")
    return pkagent_tasks.launch([sys.executable, me, "exec", jid], name=name or plugin_id, kind=p["kind"],
                                cwd=pkagent_storage.area("results"), foreground=foreground, jid=jid, reserve=reserve, force=force,
                                timeout=timeout, meta=dict(meta or {}, plugin=plugin_id, package=p["package"],
                                                           package_version=p["version"], package_dir=p["dir"]))


class Context:
    def __init__(self, jid, job=None):
        self.job_id = jid
        dj = (job or {}).get("djob") or {}
        self.uuid = dj.get("uuid")
        self.run_id = dj.get("run_id")
        self.inputs = dj.get("inputs") or []
        self.outputs = dj.get("outputs") or []
        self.resume = dj.get("resume")
        self.data_dir = boot.DATA_DIR
        self.workdir = os.path.join(pkagent_storage.area("results"), jid)
        os.makedirs(self.workdir, mode=0o700, exist_ok=True)
        self._last = 0

    def log(self, msg):
        print(time.strftime("%H:%M:%S"), msg, flush=True)

    def progress(self, pct, msg=""):
        if time.time() - self._last < 2 and pct < 100:   # no máx. uma escrita a cada 2 s
            return
        self._last = time.time()
        pkagent_tasks.update(self.job_id, progress={"pct": max(0, min(100, round(float(pct), 1))), "msg": str(msg)[:120]})

    @staticmethod
    def model_path(name, version=None):
        return pkagent_models.path(name, version)


def _exec(jid):
    """Corre dentro do processo do trabalho (lançado por run())."""
    job = pkagent_tasks.load(jid)
    with open(pkagent_tasks.jpath(jid, "params.json")) as f:
        params = json.load(f)
    p = discover().get(job["plugin"])
    d = job.get("package_dir") or (p or {}).get("dir")
    spec = p or {}
    if not d or not os.path.isdir(d):
        raise SystemExit("pacote do plugin %s em falta" % job["plugin"])
    if not spec:   # pacote desactivado entretanto: usa o manifesto da pasta registada no trabalho
        with open(os.path.join(d, "manifest.json")) as f:
            spec = json.load(f)["plugins"][job["plugin"].split(".", 1)[1]]
    sys.path.insert(0, d)
    import importlib
    fn = getattr(importlib.import_module(spec["module"]), spec["function"])
    ctx = Context(jid, job)
    ctx.log("plugin %s (pacote %s %s)" % (job["plugin"], job.get("package"), job.get("package_version")))
    result = fn(params, ctx)
    with open(pkagent_tasks.jpath(jid, "result.json"), "w") as f:
        json.dump(result if result is not None else {}, f, indent=1, default=str)
    pkagent_tasks.update(jid, progress={"pct": 100, "msg": "concluído"})


def selftest():
    assert ID_RE.match("imgtools.image_stats") and not ID_RE.match("x/../y")


if __name__ == "__main__" and len(sys.argv) == 3 and sys.argv[1] == "exec":
    try:
        _exec(sys.argv[2])
    except SystemExit:
        raise
    except BaseException:
        traceback.print_exc()
        sys.exit(1)
