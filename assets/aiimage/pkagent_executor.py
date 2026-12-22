# -*- coding: utf-8 -*-
"""Executor genérico de tarefas: cada tipo de tarefa é um plugin de um pacote assinado (pkagent_packages) que
declara no manifesto como corre, que parâmetros aceita e que recursos usa. Nunca há comandos livres: o comando é
sempre  <python> pkagent_runner.py <spec>  com o módulo/função do plugin.

    "plugins": {"cpu_burn": {
        "module": "pkdemo", "function": "cpu_burn", "kind": "other", "description": "…",
        "runtime": "python" | "venv" | "docker",            (por omissão "python": o interpretador do agente)
        "venv": {"name": "pkdemo", "create": true, "system_site": false},   (runtime venv)
        "docker": {"image": "python:3.12-slim", "python": "python3", "network": false, "gpu": false,
                   "pull": "missing" | "never"},                            (runtime docker)
        "params": {"seconds": {"type": "int", "min": 1, "max": 86400, "default": 30, "description": "…"}, …},
        "additional_params": false,                          (parâmetros não declarados → erro)
        "resources": {"cpus": 1, "mem_mb": 512, "gpus": 0, "vram_mb": 0},   (reserva mínima do trabalho)
        "timeout": 3600}}                                    (s; o pedido pode baixar, nunca subir)

Tipos de parâmetro: str (max_len, pattern), int / float (min, max), bool, enum (values), list (items: str|int|float,
max_items), path (area: datasets|results|models|cache, must: file|dir|any — relativo à área; nunca sai dela).
Todos aceitam required, default e description.

Ambientes:
  python  o interpretador do agente com -I e ambiente limpo (só PATH/HOME/LANG/PK_AIIMAGE_*/CUDA_VISIBLE_DEVICES);
  venv    data/envs/<nome>/bin/python -I (criado pelo Installation Manager — receita python-venv — ou aqui, sem
          rede, com "create": true e sem dependências);
  docker  docker run -d com --cpus/--cpuset-cpus/--memory/--pids-limit, --cap-drop ALL, no-new-privileges, sem rede
          por omissão, utilizador do agente, --gpus device=… se houver GPUs reservadas; monta só a pasta de trabalho
          (rw), o pacote e o runner (ro) e os caminhos dos parâmetros path (ro).
Limites (impostos pelo monitor do pkagent_tasks): CPUs por afinidade, memória (PSS da sessão; --memory no Docker),
tempo e tamanho da saída. Admissão: o trabalho só arranca se a reserva couber nos recursos livres (CPUs, memória,
GPUs não reservadas) — várias tarefas correm em simultâneo enquanto houver recursos.
"""
import json
import os
import re
import shutil
import subprocess
import sys
import time

import pk_aiimage_agent as boot
import pkagent_objstore
import pkagent_packages
import pkagent_storage
import pkagent_tasks

RUNTIMES = ("python", "venv", "docker")
TYPES = ("str", "int", "float", "bool", "enum", "list", "path")
PATH_AREAS = ("datasets", "results", "models", "cache")
NAME_RE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$")
IMAGE_RE = re.compile(r"^[a-z0-9][a-z0-9._/-]{0,199}(:[A-Za-z0-9._-]{1,128})?(@sha256:[a-f0-9]{64})?$")
PNAME_RE = re.compile(r"^[A-Za-z_][A-Za-z0-9_]{0,39}$")
MAX_PARAMS_BYTES = 65536
_DOCKER = {"t": 0, "info": None}


class ParamError(ValueError):
    pass


class RuntimeUnavailable(RuntimeError):
    pass


# ── manifesto ──
def _num(v, lo=None, hi=None, integer=False):
    if isinstance(v, bool) or not isinstance(v, (int, float)):
        raise ValueError("não é número")
    if integer and int(v) != v:
        raise ValueError("não é inteiro")
    if (lo is not None and v < lo) or (hi is not None and v > hi):
        raise ValueError("fora dos limites")
    return int(v) if integer else float(v)


def norm_schema(schema):
    """Valida o esquema de parâmetros do manifesto. Devolve-o normalizado ou levanta ValueError."""
    if schema is None:
        return None
    if not isinstance(schema, dict) or len(schema) > 40:
        raise ValueError("params tem de ser um objecto (máx. 40 parâmetros)")
    out = {}
    for name, d in schema.items():
        if not PNAME_RE.match(str(name)) or not isinstance(d, dict):
            raise ValueError("parâmetro %r inválido" % name)
        t = d.get("type")
        if t not in TYPES:
            raise ValueError("parâmetro %s: tipo %r desconhecido" % (name, t))
        e = {"type": t, "required": bool(d.get("required")), "description": str(d.get("description") or "")[:200]}
        for k in ("min", "max"):
            if d.get(k) is not None:
                e[k] = _num(d[k])
        if t == "str":
            e["max_len"] = int(d.get("max_len") or 1000)
            if d.get("pattern"):
                re.compile(d["pattern"])
                e["pattern"] = str(d["pattern"])
        if t == "enum":
            vals = d.get("values")
            if not isinstance(vals, list) or not vals or not all(isinstance(v, str) for v in vals):
                raise ValueError("parâmetro %s: enum sem values" % name)
            e["values"] = vals[:100]
        if t == "list":
            if d.get("items", "str") not in ("str", "int", "float"):
                raise ValueError("parâmetro %s: items tem de ser str, int ou float" % name)
            e["items"] = d.get("items", "str")
            e["max_items"] = int(d.get("max_items") or 100)
        if t == "path":
            if d.get("area", "datasets") not in PATH_AREAS:
                raise ValueError("parâmetro %s: área %r desconhecida" % (name, d.get("area")))
            if d.get("must", "any") not in ("file", "dir", "any"):
                raise ValueError("parâmetro %s: must inválido" % name)
            e["area"] = d.get("area", "datasets")
            e["must"] = d.get("must", "any")
        if "default" in d:
            e["default"] = check_value(name, e, d["default"], resolve=False)
        out[name] = e
    return out


def norm_plugin(pid, p):
    """Entrada de plugin do manifesto → especificação do executor (levanta ValueError se for inválida)."""
    rt = p.get("runtime") or "python"
    if rt not in RUNTIMES:
        raise ValueError("runtime %r desconhecido" % rt)
    spec = {"runtime": rt, "schema": norm_schema(p.get("params")), "additional": bool(p.get("additional_params")),
            "resources": {}, "timeout": None}
    res = p.get("resources") or {}
    if not isinstance(res, dict):
        raise ValueError("resources tem de ser um objecto")
    for k, (lo, hi) in {"cpus": (0, 1024), "mem_mb": (0, 1 << 24), "gpus": (0, 16), "vram_mb": (0, 1 << 22)}.items():
        if res.get(k) not in (None, 0):
            spec["resources"][k] = _num(res[k], lo, hi, integer=(k != "cpus"))
    if p.get("timeout") is not None:
        spec["timeout"] = _num(p["timeout"], 10, 30 * 86400, integer=True)
    if rt == "venv":
        v = p.get("venv") or {}
        if isinstance(v, str):
            v = {"name": v}
        if not NAME_RE.match(str(v.get("name", ""))):
            raise ValueError("venv: nome inválido")
        spec["venv"] = {"name": v["name"], "create": bool(v.get("create")), "system_site": bool(v.get("system_site"))}
    if rt == "docker":
        d = p.get("docker") or {}
        if not IMAGE_RE.match(str(d.get("image", ""))):
            raise ValueError("docker: imagem inválida")
        if not re.match(r"^python3?(\.\d{1,2})?$", str(d.get("python", "python3"))):
            raise ValueError("docker: python tem de ser python3 ou python3.X")
        if d.get("pull", "missing") not in ("missing", "never"):
            raise ValueError("docker: pull tem de ser missing ou never")
        spec["docker"] = {"image": d["image"], "python": d.get("python", "python3"), "network": bool(d.get("network")),
                          "gpu": bool(d.get("gpu")), "pull": d.get("pull", "missing")}
    return spec


# ── parâmetros ──
def check_value(name, d, v, resolve=True):
    t = d["type"]
    try:
        if t == "str":
            if not isinstance(v, str) or len(v) > d.get("max_len", 1000):
                raise ValueError("texto até %d caracteres" % d.get("max_len", 1000))
            if d.get("pattern") and not re.fullmatch(d["pattern"], v):
                raise ValueError("não corresponde ao padrão %s" % d["pattern"])
            return v
        if t in ("int", "float"):
            if isinstance(v, str) and re.fullmatch(r"-?\d+(\.\d+)?", v.strip()):
                v = float(v)
            return _num(v, d.get("min"), d.get("max"), integer=(t == "int"))
        if t == "bool":
            if isinstance(v, bool):
                return v
            if v in ("true", "false", 0, 1):
                return v in ("true", 1)
            raise ValueError("tem de ser true/false")
        if t == "enum":
            if v not in d["values"]:
                raise ValueError("um de: %s" % ", ".join(d["values"]))
            return v
        if t == "list":
            if not isinstance(v, list) or len(v) > d["max_items"]:
                raise ValueError("lista até %d elementos" % d["max_items"])
            it = {"type": d["items"], "min": d.get("min"), "max": d.get("max")}
            return [check_value(name, {k: x for k, x in it.items() if x is not None}, x, resolve) for x in v]
        if t == "path":
            if not isinstance(v, str) or not v.strip() or len(v) > 500 or "\x00" in v:
                raise ValueError("caminho inválido")
            rel = os.path.normpath(v.strip().lstrip("/"))
            if rel.startswith("..") or os.path.isabs(rel):
                raise ValueError("o caminho tem de ficar dentro da área %s" % d["area"])
            if not resolve:
                return rel
            base = os.path.realpath(pkagent_storage.area(d["area"]))
            full = os.path.realpath(os.path.join(base, rel))
            if full != base and not full.startswith(base + os.sep):
                raise ValueError("o caminho sai da área %s" % d["area"])
            if d["must"] == "file" and not os.path.isfile(full):
                raise ValueError("ficheiro %s/%s não existe" % (d["area"], rel))
            if d["must"] == "dir" and not os.path.isdir(full):
                raise ValueError("pasta %s/%s não existe" % (d["area"], rel))
            if d["must"] == "any" and not os.path.exists(full):
                raise ValueError("%s/%s não existe" % (d["area"], rel))
            return full
    except ValueError as e:
        raise ParamError("%s: %s" % (name, e))
    raise ParamError("%s: tipo desconhecido" % name)


def validate(spec, params, resolve=True):
    """Parâmetros do pedido → parâmetros limpos (com os valores por omissão). Levanta ParamError."""
    params = params if params is not None else {}
    if not isinstance(params, dict):
        raise ParamError("os parâmetros têm de ser um objecto JSON")
    if len(json.dumps(params, default=str)) > MAX_PARAMS_BYTES:
        raise ParamError("parâmetros demasiado grandes (máx. 64 KB)")
    schema = spec.get("schema")
    if schema is None:   # plugin antigo, sem esquema: aceita o objecto como vem
        return dict(params)
    unknown = sorted(set(params) - set(schema))
    if unknown and not spec.get("additional"):
        raise ParamError("parâmetro(s) desconhecido(s): %s" % ", ".join(unknown))
    out = {k: params[k] for k in unknown}
    for name, d in schema.items():
        if params.get(name) is None:
            if d.get("required"):
                raise ParamError("%s: obrigatório" % name)
            if "default" in d:
                v = d["default"]
                out[name] = check_value(name, d, v, resolve) if d["type"] == "path" else v
            continue
        out[name] = check_value(name, d, params[name], resolve)
    return out


# ── ambientes ──
def docker_info():
    """{"ok", "error", "nvidia"} — em cache durante 60 s."""
    if time.time() - _DOCKER["t"] < 60 and _DOCKER["info"] is not None:
        return _DOCKER["info"]
    if not shutil.which("docker"):
        info = {"ok": False, "error": "docker não instalado", "nvidia": False}
    else:
        r = pkagent_tasks.docker("info", "--format", "{{json .Runtimes}}", timeout=15)
        if r.returncode != 0:
            info = {"ok": False, "error": "docker sem acesso: " + ((r.stderr or "").strip().splitlines() or ["?"])[-1][:150],
                    "nvidia": False}
        else:
            info = {"ok": True, "error": None, "nvidia": "nvidia" in (r.stdout or "")}
    _DOCKER.update(t=time.time(), info=info)
    return info


def envs_dir():
    return os.path.join(boot.DATA_DIR, "envs")


def venv_python(name):
    return os.path.join(envs_dir(), name, "bin", "python")


def ensure_venv(v):
    py = venv_python(v["name"])
    if os.path.exists(py):
        return py
    if not v.get("create"):
        raise RuntimeUnavailable("ambiente Python %s não existe (instala-o com a receita python-venv)" % v["name"])
    args = [sys.executable, "-m", "venv", "--without-pip"] + (["--system-site-packages"] if v.get("system_site") else [])
    r = subprocess.run(args + [os.path.join(envs_dir(), v["name"])], stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                       universal_newlines=True, timeout=300)
    if r.returncode != 0 or not os.path.exists(py):
        raise RuntimeUnavailable("não foi possível criar o ambiente %s: %s" % (v["name"], r.stdout.strip()[-200:]))
    with open(os.path.join(envs_dir(), v["name"], ".pk-venv"), "w") as f:
        json.dump({"name": v["name"], "created": int(time.time()), "by": "executor"}, f)
    return py


def availability(spec):
    """None se o ambiente do plugin está disponível neste servidor; senão o motivo."""
    rt = spec["runtime"]
    if rt == "venv":
        if not os.path.exists(venv_python(spec["venv"]["name"])) and not spec["venv"]["create"]:
            return "ambiente Python %s em falta" % spec["venv"]["name"]
    if rt == "docker":
        di = docker_info()
        if not di["ok"]:
            return di["error"]
        if (spec["docker"]["gpu"] or spec["resources"].get("gpus")) and not di["nvidia"]:
            return "Docker sem runtime NVIDIA (nvidia-container-toolkit)"
    return None


def _base_env(extra):
    e = {k: v for k, v in os.environ.items() if k in ("PATH", "HOME", "LANG", "LC_ALL", "TZ", "USER", "LOGNAME")
         or k.startswith("PK_AIIMAGE_")}
    e.setdefault("PATH", "/usr/local/bin:/usr/bin:/bin")
    e.setdefault("LANG", "C.UTF-8")
    e["PYTHONUNBUFFERED"] = "1"
    e["PYTHONDONTWRITEBYTECODE"] = "1"
    e.update(extra)
    return e


def resources_for(spec, reserve):
    """Reserva final: o máximo entre o que o plugin declara e o que o pedido traz (GPUs: as atribuídas)."""
    r = dict(pkagent_tasks.norm_reserve(reserve))
    dres = spec["resources"]
    for k in ("cpus", "mem_mb", "vram_mb"):
        if dres.get(k) and float(dres[k]) > float(r.get(k) or 0):
            r[k] = dres[k]
    if dres.get("gpus") and len(r.get("gpus") or []) < dres["gpus"]:
        raise pkagent_tasks.Refused("o plugin precisa de %d GPU(s) atribuída(s)" % dres["gpus"])
    return r


def submit(plugin_id, plugin, params=None, name=None, reserve=None, jid=None, timeout=None, meta=None, foreground=False,
           force=False):
    """Valida e lança um plugin como trabalho (processo próprio). Devolve o id do trabalho local.
    plugin: entrada de pkagent_plugins.discover() (com "exec": especificação do executor).
    Levanta ParamError, RuntimeUnavailable, pkagent_tasks.Refused ou pkagent_tasks.Maintenance."""
    spec = plugin["exec"]
    why = availability(spec)
    if why:
        raise RuntimeUnavailable(why)
    clean = validate(spec, params)
    res = resources_for(spec, reserve)
    if spec.get("timeout"):
        timeout = min(int(timeout), spec["timeout"]) if timeout else spec["timeout"]
    jid = jid or pkagent_tasks.new_id()
    workdir = os.path.join(pkagent_storage.area("results"), jid)
    os.makedirs(workdir, mode=0o700, exist_ok=True)
    os.makedirs(boot.JOBS_DIR, mode=0o700, exist_ok=True)
    dj = (meta or {}).get("djob") or {}
    # entradas/resultados nos buckets ai-* do MinIO: o monitor transfere-os (antes/depois) para inputs/<n> e de outputs/<n>
    s_in, s_out = pkagent_objstore.stage_refs(dj.get("inputs"), "inputs"), pkagent_objstore.stage_refs(dj.get("outputs"), "outputs")
    stage = None
    if s_in or s_out:
        if not pkagent_objstore.settings().get("enabled"):
            raise RuntimeUnavailable("a tarefa usa o armazenamento MinIO (ai-*) mas o PK ainda não o configurou")
        stage = {"in": s_in, "out": s_out, "run_id": dj.get("run_id"), "uuid": dj.get("uuid")}
        for r in s_out:
            os.makedirs(os.path.join(workdir, r["path"]), exist_ok=True)

    def with_paths(refs, staged):
        p = {r["index"]: r["path"] for r in staged}
        return [dict(r, path=p[i]) if i in p else r for i, r in enumerate(refs or [])]
    agent_dir = os.path.dirname(os.path.abspath(__file__))
    runner = os.path.join(agent_dir, "pkagent_runner.py")
    rspec = {"job_id": jid, "plugin": plugin_id, "package": plugin["package"], "package_version": plugin["version"],
             "module": plugin["module"], "function": plugin["function"], "runtime": spec["runtime"],
             "package_dir": plugin["dir"], "params": clean, "workdir": workdir,
             "result_path": pkagent_tasks.jpath(jid, "result.json"), "data_dir": boot.DATA_DIR,
             "models_dir": pkagent_storage.area("models"), "agent_dir": agent_dir,
             "uuid": dj.get("uuid"), "run_id": dj.get("run_id"), "inputs": with_paths(dj.get("inputs"), s_in),
             "outputs": with_paths(dj.get("outputs"), s_out), "resume": dj.get("resume")}
    with open(pkagent_tasks.jpath(jid, "params.json"), "w") as f:
        json.dump(clean, f)
    # HOME aponta para a pasta de trabalho: sem isto o objstore.Client não encontra agent.json (token) e falha com
    # "agente não emparelhado". Só em processo local (o contentor Docker não tem acesso à configuração do agente).
    env = _base_env({"HOME": workdir, "TMPDIR": workdir, "PK_AIIMAGE_CONFIG_DIR": boot.CONFIG_DIR,
                     "PK_AIIMAGE_INSTALL_DIR": boot.INSTALL_DIR})
    runtime = {"type": "process", "env": spec["runtime"]}
    if spec["runtime"] == "docker":
        cmd, runtime, rspec = _docker_cmd(jid, plugin, spec, res, rspec, workdir, runner)
    else:
        py = sys.executable if spec["runtime"] == "python" else ensure_venv(spec["venv"])
        if spec["runtime"] == "venv":
            env["VIRTUAL_ENV"] = os.path.dirname(os.path.dirname(py))
            env["PATH"] = os.path.dirname(py) + os.pathsep + env["PATH"]
        cmd = [py, "-I", runner, pkagent_tasks.jpath(jid, "spec.json")]
    with open(pkagent_tasks.jpath(jid, "spec.json"), "w") as f:
        json.dump(rspec, f)
    return pkagent_tasks.launch(cmd, name=name or plugin_id, kind=plugin["kind"], cwd=workdir, env=env, jid=jid,
                                reserve=res, force=force, timeout=timeout, runtime=runtime, split_output=True,
                                clean_env=True, admit_check=True, foreground=foreground,
                                meta=dict(meta or {}, plugin=plugin_id, package=plugin["package"],
                                          package_version=plugin["version"], package_dir=plugin["dir"],
                                          workdir=workdir, stage=stage))


def _docker_cmd(jid, plugin, spec, res, rspec, workdir, runner):
    d = spec["docker"]
    name = "pk-job-" + re.sub(r"[^a-zA-Z0-9_.-]", "-", jid)
    cmd = ["docker", "run", "-d", "--name", name, "--label", "pk.aiimage.job=" + jid, "--init",
           "--pids-limit", "4096", "--security-opt", "no-new-privileges", "--cap-drop", "ALL",
           "--user", "%d:%d" % (os.getuid(), os.getgid()), "--workdir", "/pk/work",
           "--pull", "never" if d["pull"] == "never" else "missing"]
    if not d["network"]:
        cmd += ["--network", "none"]
    if res.get("cpus"):
        cmd += ["--cpus", str(res["cpus"])]
        cs = pkagent_tasks.pick_cpus(res["cpus"])
        if cs:
            cmd += ["--cpuset-cpus", ",".join(map(str, cs))]
    if res.get("mem_mb"):
        cmd += ["--memory", "%dm" % res["mem_mb"], "--memory-swap", "%dm" % res["mem_mb"]]
    if res.get("gpus"):
        cmd += ["--gpus", "device=" + ",".join(map(str, res["gpus"]))]
    mounts = [(workdir, "/pk/work", "rw"), (plugin["dir"], "/pk/pkg", "ro"), (runner, "/pk/runner.py", "ro"),
              (pkagent_tasks.jpath(jid, "spec.json"), "/pk/spec.json", "ro")]
    params = dict(rspec["params"])
    for k, sd in (spec.get("schema") or {}).items():
        if sd["type"] == "path" and isinstance(params.get(k), str):
            target = "/pk/in/" + k
            mounts.append((params[k], target, "ro"))
            params[k] = target
    for src, dst, mode in mounts:
        cmd += ["--mount", "type=bind,source=%s,target=%s%s" % (src, dst, ",readonly" if mode == "ro" else "")]
    for k, v in (("PK_AIIMAGE_JOB_ID", jid), ("HOME", "/pk/work"), ("PYTHONUNBUFFERED", "1"),
                 ("PYTHONDONTWRITEBYTECODE", "1")):
        cmd += ["-e", "%s=%s" % (k, v)]
    if res.get("gpus"):
        cmd += ["-e", "NVIDIA_VISIBLE_DEVICES=" + ",".join(map(str, res["gpus"]))]
    cmd += [d["image"], d["python"], "/pk/runner.py", "/pk/spec.json"]
    rspec = dict(rspec, params=params, package_dir="/pk/pkg", workdir="/pk/work", result_path="/pk/work/result.json",
                 data_dir=None, models_dir=None, agent_dir=None,
                 resume=dict(rspec["resume"], workdir=None) if isinstance(rspec.get("resume"), dict) else None)
    return cmd, {"type": "docker", "container": name, "workdir": workdir, "image": d["image"]}, rspec


def selftest():
    s = norm_plugin("x", {"params": {"n": {"type": "int", "min": 1, "max": 10, "default": 2},
                                     "mode": {"type": "enum", "values": ["a", "b"], "required": True},
                                     "tags": {"type": "list", "items": "str", "max_items": 2}},
                          "resources": {"cpus": 1.5, "mem_mb": 256}})
    assert validate(s, {"mode": "a"}) == {"n": 2, "mode": "a"}
    for bad in ({"mode": "c"}, {}, {"mode": "a", "n": 11}, {"mode": "a", "x": 1}, {"mode": "a", "tags": ["a", "b", "c"]},
                {"mode": "a", "n": 1.5}, {"mode": "a", "n": True}):
        try:
            validate(s, bad)
            raise AssertionError("aceitou %r" % bad)
        except ParamError:
            pass
    p = norm_plugin("y", {"params": {"src": {"type": "path", "area": "datasets"}}})
    for bad in ("../x", "/../../etc"):
        try:
            validate(p, {"src": bad}, resolve=False)
            raise AssertionError("aceitou %r" % bad)
        except ParamError:
            pass
    for bad in ({"runtime": "shell"}, {"runtime": "docker", "docker": {"image": "x; rm"}},
                {"params": {"a": {"type": "code"}}}, {"runtime": "venv", "venv": "../x"}):
        try:
            norm_plugin("z", bad)
            raise AssertionError("aceitou %r" % bad)
        except ValueError:
            pass
