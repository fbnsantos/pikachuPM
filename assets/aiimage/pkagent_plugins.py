# -*- coding: utf-8 -*-
"""Plugins de processamento, fornecidos pelos pacotes (pkagent_packages) — são os únicos tipos de tarefa.

Um pacote declara no manifesto (vem do package.json no PK, assinado):
    "plugins": {"image_stats": {"module": "imgtools", "function": "image_stats", "kind": "infer",
                                "description": "…", "runtime": …, "params": …, "resources": …, "timeout": …}}
(runtime/params/resources/timeout: ver pkagent_executor). O plugin "imgtools.image_stats" é uma função
fn(params: dict, ctx) -> dict e corre SEMPRE como trabalho do pkagent_tasks, num processo próprio, nunca dentro do
agente:  <python> -I pkagent_runner.py jobs/<job>.spec.json  (no venv ou no contentor, conforme o runtime).
O ctx (pkagent_runner.Context) dá: ctx.job_id, ctx.workdir (data/results/<job>/), ctx.data_dir, ctx.log(msg),
ctx.progress(pct, msg, step=, total=, eta=, metrics=), ctx.save_state()/load_state(), ctx.model_path(nome, versão),
ctx.stopping. Tarefas do Job Manager (pkagent_djobs) dão também ctx.uuid, ctx.run_id, ctx.inputs / ctx.outputs e
ctx.resume ({"run_id", "workdir"} da execução interrompida que se está a recuperar, ou None).
O resultado (dict JSON) fica em jobs/<job>.result.json.
"""
import re

import pkagent_executor
import pkagent_packages
import pkagent_tasks

ID_RE = re.compile(r"^([a-z][a-z0-9_]{1,39})\.([A-Za-z_][A-Za-z0-9_]{0,63})$")


def _scan():
    ok, bad = {}, {}
    for name, ver, d, m in pkagent_packages.active():
        for pid, p in (m.get("plugins") or {}).items():
            key = "%s.%s" % (name, pid)
            if not isinstance(p, dict) or not re.match(r"^[A-Za-z_]\w{0,63}$", str(pid)):
                continue
            if not re.match(r"^[A-Za-z_][\w.]{0,100}$", str(p.get("module", ""))) or not re.match(r"^[A-Za-z_]\w{0,63}$", str(p.get("function", ""))):
                bad[key] = "module/function inválidos"
                continue
            try:
                ex = pkagent_executor.norm_plugin(pid, p)
            except (ValueError, TypeError, re.error) as e:
                bad[key] = "manifesto inválido: %s" % e
                continue
            ok[key] = {"package": name, "version": ver, "dir": d, "module": p["module"], "function": p["function"],
                       "kind": p.get("kind") if p.get("kind") in ("train", "infer") else "plugin",
                       "description": str(p.get("description", ""))[:200], "exec": ex}
    return ok, bad


def discover():
    """{id: {package, version, dir, module, function, kind, description, exec}} dos pacotes activos (válidos)."""
    return _scan()[0]


def report():
    ok, bad = _scan()
    out = []
    for k, v in sorted(ok.items()):
        ex = v["exec"]
        out.append({"id": k, "package": v["package"], "version": v["version"], "kind": v["kind"],
                    "description": v["description"], "runtime": ex["runtime"], "params": ex["schema"],
                    "additional_params": ex["additional"], "resources": ex["resources"], "timeout": ex["timeout"],
                    "image": (ex.get("docker") or {}).get("image"), "unavailable": pkagent_executor.availability(ex)})
    out += [{"id": k, "invalid": why} for k, why in sorted(bad.items())]
    return out


def run(plugin_id, params=None, name=None, foreground=False, reserve=None, force=False, jid=None, timeout=None, meta=None):
    """Valida os parâmetros e lança o plugin como trabalho independente (pkagent_executor). Devolve o id.
    meta: campos extra guardados no registo do trabalho (o Job Manager usa "uuid" e "djob")."""
    p = discover().get(plugin_id)
    if not p:
        raise KeyError("plugin %s não instalado (ver: pk_aiimage_worker.py plugins)" % plugin_id)
    if pkagent_tasks.maintenance().get("on") and not force:
        raise pkagent_tasks.Maintenance("Servidor em modo de manutenção no PK. Usa --force para arrancar na mesma.")
    return pkagent_executor.submit(plugin_id, p, params, name=name, reserve=reserve, jid=jid, timeout=timeout, meta=meta,
                                   foreground=foreground, force=force)


def selftest():
    assert ID_RE.match("imgtools.image_stats") and not ID_RE.match("x/../y")
