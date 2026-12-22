# -*- coding: utf-8 -*-
"""Model Runtime: instala, verifica, atualiza, carrega, descarrega e executa modelos do Model Registry do PK.

Sem dependências de IA no agente: cada modelo corre num processo próprio (pkagent_modelserver.py) dentro do ambiente que o
manifesto declara — o Python do agente, um venv (criado pelo Installation Manager) ou um contentor Docker — e o código do
modelo vem de um pacote assinado (pkagent_packages) que traz um adaptador pkmodel.ModelPlugin.

Manifesto (assinado pelo PK, produto "pk-aiimage-model"; mesmas regras em api/aiimage_models.php, ai_mr_norm):
  id, version, name, license{spdx,url,commercial}, source{kind,url,ref}, weights[{name,sha256,size,ref}], entry{package,module,class},
  runtime{type: python|venv|docker, venv{name}, docker{image,python,network,pull}}, dependencies{python,packages[],recipe},
  requirements{gpu,gpu_count,vram_mb,ram_mb,cpus,min_compute,cuda}, tasks[], io{tarefa:{input,output}}, params (esquema do load),
  policy{idle_unload_s,keep_loaded,max_requests,max_rss_mb,max_consecutive_errors,restart_on_crash,load_timeout_s,max_concurrency}.

Pesos: ficam no MinIO (bucket ai-models, nunca substituídos) e são descarregados com a cache local por SHA-256 do
pkagent_objstore (um peso partilhado por várias versões/servidores sai uma só vez da rede e liga-se por link).

Estado no disco: data/models/<id>/<versão>/ (ficheiros + model.json) e data/models/.rt/ (state.json, cmds/, work/<chave>/).
Os servidores de modelo são trabalhos do pkagent_tasks (sessão própria): sobrevivem a reinícios do agente; o agente volta a
adoptá-los. Supervisão (tick, 3 s): processo vivo, status.json renovado, políticas de libertação (inactividade, pedidos,
memória, erros seguidos), reinício após falha com recuo e disjuntor, despejo LRU por falta de VRAM.
Comandos do PK (heartbeat → model_cmds): install | verify | update | load | unload | remove | infer | import | policy.
"""
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import threading
import time
import uuid

import pk_aiimage_agent as boot
import pkagent_executor
import pkagent_models
import pkagent_objstore
import pkagent_packages
import pkagent_storage
import pkagent_tasks
import pkmodel

PRODUCT = "pk-aiimage-model"
ID_RE = re.compile(r"^[a-z0-9][a-z0-9._-]{1,63}$")
VER_RE = re.compile(r"^\d+(\.\d+){1,3}([-+][A-Za-z0-9.]{1,20})?$")
WNAME_RE = re.compile(r"^[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}(/[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}){0,3}$")
PKG_RE = re.compile(r"^[a-z][a-z0-9_]{1,39}$")
MOD_RE = re.compile(r"^[A-Za-z_][\w.]{0,100}$")
CLS_RE = re.compile(r"^[A-Za-z_]\w{0,63}$")
OPS = ("install", "verify", "update", "load", "unload", "remove", "infer", "import", "policy")
SRC_KINDS = ("huggingface", "github", "url", "vendor", "trained", "local", "other")
POLICY_DEFAULT = {"idle_unload_s": 900, "keep_loaded": False, "max_requests": 0, "max_rss_mb": 0, "max_consecutive_errors": 5,
                  "restart_on_crash": True, "load_timeout_s": 600, "max_concurrency": 1}
POLICY_LIMITS = {"idle_unload_s": (0, 30 * 86400), "max_requests": (0, 10 ** 9), "max_rss_mb": (0, 1 << 22),
                 "max_consecutive_errors": (1, 1000), "load_timeout_s": (10, 7200), "max_concurrency": (1, 32)}
STALE_S = 30           # status.json sem renovar durante tanto tempo → servidor preso
VRAM_MARGIN_MB = 256
RESULT_MAX = 200000
CRASH_WINDOW, CRASH_MAX = 600, 3


class ModelError(RuntimeError):
    pass


class ManifestError(ValueError):
    def __init__(self, errors):
        ValueError.__init__(self, "; ".join(errors[:6]))
        self.errors = errors


_lock = threading.RLock()
_mlocks = {}
_threads = {"sem": threading.Semaphore(3)}
finished = threading.Event()      # acabou um comando: a via rápida relata-o já (pkagent_comm.Agent.fast_loop)
_recv = threading.Lock()          # o heartbeat e a via rápida podem trazer pedidos ao mesmo tempo
_ctx = {"gpus": None, "cfg": None, "started": False, "client": None}


def rt_dir():
    return os.path.join(pkagent_storage.area("models"), ".rt")


def _p(*a):
    return os.path.join(rt_dir(), *a)


def key_of(mid, ver):
    return "%s@%s" % (mid, ver)


def _mlock(key):
    with _lock:
        return _mlocks.setdefault(key, threading.RLock())


# ── manifesto ──
def _int(v, lo, hi, name, errs):
    if isinstance(v, bool) or not isinstance(v, (int, float)) or v != int(v) or not lo <= int(v) <= hi:
        errs.append("%s: inteiro entre %d e %d" % (name, lo, hi))
        return None
    return int(v)


def norm_policy(p, strict=True):
    """Política de memória/supervisão normalizada (valores em falta → omissão). Levanta ManifestError."""
    errs, out = [], dict(POLICY_DEFAULT)
    if p is None:
        return out
    if not isinstance(p, dict):
        raise ManifestError(["policy tem de ser um objecto"])
    for k, v in p.items():
        if k not in POLICY_DEFAULT:
            if strict:
                errs.append("policy.%s desconhecido" % k)
            continue
        if isinstance(POLICY_DEFAULT[k], bool):
            if not isinstance(v, bool):
                errs.append("policy.%s: verdadeiro/falso" % k)
            else:
                out[k] = v
        else:
            lo, hi = POLICY_LIMITS[k]
            n = _int(v, lo, hi, "policy." + k, errs)
            if n is not None:
                out[k] = n
    if errs:
        raise ManifestError(errs)
    return out


def norm_manifest(m):
    """Valida o manifesto de um modelo e devolve a forma normalizada. Levanta ManifestError com todos os problemas."""
    errs = []
    if not isinstance(m, dict):
        raise ManifestError(["manifesto tem de ser um objecto"])
    o = {}
    if not ID_RE.match(str(m.get("id", ""))):
        errs.append("id: minúsculas, números, . _ - (2–64)")
    if not VER_RE.match(str(m.get("version", ""))):
        errs.append("version: x.y[.z] (opcional -sufixo)")
    o["id"], o["version"] = str(m.get("id", "")), str(m.get("version", ""))
    o["name"] = str(m.get("name") or m.get("id") or "")[:120]
    o["description"] = str(m.get("description") or "")[:1000]
    lic = m.get("license")
    if not isinstance(lic, dict) or not str(lic.get("spdx", "")).strip() or len(str(lic.get("spdx"))) > 80:
        errs.append("license.spdx: obrigatório (identificador SPDX ou nome da licença)")
        lic = {}
    o["license"] = {"spdx": str(lic.get("spdx", ""))[:80], "url": str(lic.get("url") or "")[:300], "commercial": lic.get("commercial") if isinstance(lic.get("commercial"), bool) else None}
    src = m.get("source")
    if not isinstance(src, dict) or src.get("kind") not in SRC_KINDS:
        errs.append("source.kind: um de %s" % ", ".join(SRC_KINDS))
        src = {}
    o["source"] = {"kind": src.get("kind"), "url": str(src.get("url") or "")[:300], "ref": str(src.get("ref") or "")[:120], "citation": str(src.get("citation") or "")[:400]}
    w = m.get("weights")
    o["weights"] = []
    if not isinstance(w, list) or not w or len(w) > 200:
        errs.append("weights: lista de 1 a 200 ficheiros")
    else:
        seen = set()
        for i, x in enumerate(w):
            if not isinstance(x, dict) or not WNAME_RE.match(str(x.get("name", ""))) or ".." in str(x.get("name")).split("/"):
                errs.append("weights[%d].name inválido" % i)
                continue
            if x["name"] in seen:
                errs.append("weights[%d]: nome repetido" % i)
            seen.add(x["name"])
            if not re.match(r"^[0-9a-f]{64}$", str(x.get("sha256", ""))):
                errs.append("weights[%d].sha256 inválido" % i)
            if isinstance(x.get("size"), bool) or not isinstance(x.get("size"), int) or x["size"] < 0:
                errs.append("weights[%d].size inválido" % i)
            ref = str(x.get("ref", ""))
            if not re.match(r"^ai-models/[^\x00-\x1f\\]{1,880}$", ref) or any(s in ("", ".", "..") for s in ref.split("/")):
                errs.append("weights[%d].ref: ai-models/<chave>" % i)
            o["weights"].append({"name": x.get("name"), "sha256": x.get("sha256"), "size": x.get("size"), "ref": ref})
    e = m.get("entry")
    if not isinstance(e, dict) or not PKG_RE.match(str(e.get("package", ""))) or not MOD_RE.match(str(e.get("module", ""))) or not CLS_RE.match(str(e.get("class", ""))):
        errs.append("entry: {package, module, class} (adaptador de um pacote assinado)")
        e = {}
    o["entry"] = {"package": e.get("package"), "module": e.get("module"), "class": e.get("class")}
    rt = m.get("runtime") or {"type": "python"}
    try:
        spec = pkagent_executor.norm_plugin("model", {"runtime": rt.get("type", "python"), "venv": rt.get("venv"), "docker": rt.get("docker")}) if isinstance(rt, dict) else None
        if spec is None:
            raise ValueError("runtime tem de ser um objecto")
        o["runtime"] = {"type": spec["runtime"]}
        if spec["runtime"] == "venv":
            o["runtime"]["venv"] = {"name": spec["venv"]["name"]}
        if spec["runtime"] == "docker":
            o["runtime"]["docker"] = spec["docker"]
    except (ValueError, TypeError) as ex:
        errs.append("runtime: %s" % ex)
        o["runtime"] = {"type": "python"}
    d = m.get("dependencies") or {}
    if not isinstance(d, dict):
        errs.append("dependencies tem de ser um objecto")
        d = {}
    pk = d.get("packages") or []
    if not isinstance(pk, list) or len(pk) > 100 or not all(isinstance(x, str) and 0 < len(x) <= 120 and re.match(r"^[A-Za-z0-9_.\-\[\]]+([<>=!~]=?[A-Za-z0-9_.*+\-]+(,[<>=!~]=?[A-Za-z0-9_.*+\-]+)*)?$", x) for x in pk):
        errs.append("dependencies.packages: lista de requisitos pip (ex.: torch>=2.1)")
        pk = []
    o["dependencies"] = {"python": str(d.get("python") or "")[:30], "packages": pk, "recipe": str(d.get("recipe") or "")[:64]}
    r = m.get("requirements") or {}
    if not isinstance(r, dict):
        errs.append("requirements tem de ser um objecto")
        r = {}
    req = {"gpu": bool(r.get("gpu"))}
    for k, lo, hi in (("gpu_count", 0, 16), ("vram_mb", 0, 1 << 21), ("ram_mb", 0, 1 << 22), ("cpus", 0, 512)):
        if r.get(k) not in (None, 0):
            n = _int(r[k], lo, hi, "requirements." + k, errs)
            if n is not None:
                req[k] = n
    if req["gpu"] and not req.get("gpu_count"):
        req["gpu_count"] = 1
    if req["gpu"] and not req.get("vram_mb"):
        errs.append("requirements.vram_mb: obrigatório para modelos de GPU")
    for k in ("min_compute", "cuda"):
        if r.get(k):
            if not re.match(r"^(>=)?\d{1,2}(\.\d{1,2})?$", str(r[k])):
                errs.append("requirements.%s: ex. 7.0 ou >=11.8" % k)
            else:
                req[k] = str(r[k])
    o["requirements"] = req
    t = m.get("tasks")
    if not isinstance(t, list) or not t or any(x not in pkmodel.TASKS for x in t) or len(set(t)) != len(t):
        errs.append("tasks: uma ou mais de %s" % ", ".join(pkmodel.TASKS))
        t = []
    o["tasks"] = list(t)
    io = m.get("io")
    o["io"] = {}
    if not isinstance(io, dict) or set(io) != set(t):
        errs.append("io: um {input, output} por cada tarefa declarada")
    else:
        for task in t:
            try:
                if not isinstance(io[task], dict) or "input" not in io[task] or "output" not in io[task]:
                    raise pkmodel.SchemaError("falta input/output")
                o["io"][task] = {"input": pkmodel.norm_schema(io[task]["input"], "io.%s.input" % task), "output": pkmodel.norm_schema(io[task]["output"], "io.%s.output" % task)}
                if o["io"][task]["input"]["type"] != "object" or o["io"][task]["output"]["type"] != "object":
                    raise pkmodel.SchemaError("entrada e saída têm de ser objectos")
            except (pkmodel.SchemaError, re.error) as ex:
                errs.append("io.%s: %s" % (task, ex))
    if m.get("params") is not None:
        try:
            o["params"] = pkmodel.norm_schema(m["params"], "params")
            if o["params"]["type"] != "object":
                raise pkmodel.SchemaError("tem de ser do tipo object")
        except (pkmodel.SchemaError, re.error) as ex:
            errs.append("params: %s" % ex)
    try:
        o["policy"] = norm_policy(m.get("policy"))
    except ManifestError as ex:
        errs += ex.errors
    if errs:
        raise ManifestError(errs)
    return o


def verify_signed(text, sig, pubkey):
    import base64
    import pkagent_updates
    try:
        ok = pkagent_updates.ed25519_verify(base64.b64decode(pubkey), text.encode(), base64.b64decode(sig))
    except Exception:
        ok = False
    if not ok:
        raise ModelError("assinatura do manifesto inválida")
    d = json.loads(text)
    if d.get("product") != PRODUCT or not isinstance(d.get("model"), dict):
        raise ModelError("não é um manifesto de modelo do PK")
    return norm_manifest(d["model"])


# ── estado persistente ──
def _state():
    try:
        with open(_p("state.json")) as f:
            return json.load(f)
    except (OSError, ValueError):
        return {"models": {}, "settings": {}}


def _save(st):
    os.makedirs(rt_dir(), mode=0o700, exist_ok=True)
    tmp = _p("state.json.tmp")
    with open(tmp, "w") as f:
        json.dump(st, f)
    os.replace(tmp, _p("state.json"))


def _upd(key, **kv):
    with _lock:
        st = _state()
        m = st["models"].setdefault(key, {})
        m.update(kv)
        _save(st)
        return dict(m)


def _get(key):
    return (_state()["models"].get(key) or {})


def model_dir(mid, ver):
    return os.path.join(pkagent_storage.area("models"), mid, ver)


def stored_manifest(mid, ver):
    try:
        with open(os.path.join(model_dir(mid, ver), "model.json")) as f:
            return json.load(f).get("manifest")
    except (OSError, ValueError):
        return None


# ── comandos ──
def _cmd_path(cid):
    return _p("cmds", "%d.json" % cid)


def _cmd_save(c):
    os.makedirs(_p("cmds"), mode=0o700, exist_ok=True)
    tmp = _cmd_path(c["id"]) + ".tmp"
    with open(tmp, "w") as f:
        json.dump(c, f)
    os.replace(tmp, _cmd_path(c["id"]))


def _cmd_load(cid):
    try:
        with open(_cmd_path(cid)) as f:
            return json.load(f)
    except (OSError, ValueError):
        return None


def _cmd_update(cid, **kv):
    with _lock:
        c = _cmd_load(cid) or {"id": cid}
        c.update(kv)
        _cmd_save(c)
        return c


def receive(cmds, pubkey):
    """Pedidos do PK: verifica a assinatura, regista e executa num fio próprio (o heartbeat não espera)."""
    for o in cmds or []:
        try:
            cid = int(o.get("id"))
        except (TypeError, ValueError):
            continue
        with _recv:
            if _cmd_load(cid):
                continue
            c = {"id": cid, "op": o.get("op"), "model": o.get("model"), "version": o.get("version"), "status": "running",
                 "received": int(time.time()), "acked": False}
            _cmd_save(c)
        try:
            if o.get("op") not in OPS:
                raise ModelError("operação desconhecida")
            man = None
            if o.get("manifest"):
                man = verify_signed(o["manifest"], o.get("signature", ""), pubkey)
            threading.Thread(target=_run, args=(c, o, man), daemon=True).start()
        except (ModelError, ManifestError, ValueError) as e:
            _cmd_update(cid, status="failed", error=str(e)[:400], ended=int(time.time()))


def _run(c, o, man):
    cid, op = c["id"], o["op"]
    heavy = op in ("install", "verify", "update", "import")
    if heavy:
        _threads["sem"].acquire()
    try:
        mid, ver = o.get("model"), o.get("version")
        if man:
            mid, ver = man["id"], man["version"]
        if not mid or not ver or not ID_RE.match(str(mid)) or not VER_RE.match(str(ver)):
            raise ModelError("modelo/versão inválidos")
        if man is None:
            man = stored_manifest(mid, ver)
        _cmd_update(cid, model=mid, version=ver)
        res = HANDLERS[op](cid, mid, ver, man, o.get("params") or {}, o.get("policy"))
        _cmd_update(cid, status="done", result=_cap(res), ended=int(time.time()))
    except (ModelError, ManifestError, pkagent_objstore.StoreError, pkagent_tasks.Refused, pkagent_tasks.Maintenance,
            pkagent_executor.RuntimeUnavailable, pkagent_executor.ParamError, ValueError, OSError, KeyError) as e:
        _cmd_update(cid, status="failed", error=str(e)[:600], ended=int(time.time()))
    except Exception as e:   # nunca derruba o agente
        boot.log("Model Runtime: comando %s falhou (%s: %s)" % (cid, type(e).__name__, e))
        _cmd_update(cid, status="failed", error="%s: %s" % (type(e).__name__, e), ended=int(time.time()))
    finally:
        if heavy:
            _threads["sem"].release()
        finished.set()


def _cap(res):
    s = json.dumps(res, ensure_ascii=False, default=str)
    if len(s) > RESULT_MAX:
        return {"truncated": True, "preview": s[:2000]}
    return json.loads(s)


def ack(ids):
    for i in ids or []:
        try:
            os.unlink(_cmd_path(int(i)))
        except (OSError, ValueError):
            pass


def _progress(cid, pct, msg):
    _cmd_update(cid, progress={"pct": pct, "msg": str(msg)[:120]})


# ── cliente do MinIO e transferências ──
def _client():
    return pkagent_objstore.Client()


def _fetch(w, dest, cb=None):
    """Descarrega um peso (verificado, com cache local por SHA-256). Substituível nos testes."""
    bucket, key = w["ref"].split("/", 1)
    return pkagent_objstore.download(_client(), dest, bucket=bucket, key=key, sha256=w["sha256"], progress=cb)


def _sha(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for b in iter(lambda: f.read(1 << 20), b""):
            h.update(b)
    return h.hexdigest()


def op_install(cid, mid, ver, man, params, policy):
    if not man:
        raise ModelError("falta o manifesto")
    key = key_of(mid, ver)
    with _mlock(key):
        dst = model_dir(mid, ver)
        st = _get(key)
        if os.path.exists(os.path.join(dst, "model.json")) and st.get("state") not in ("failed", "installing"):
            bad = _bad_files(dst, man)
            if not bad:
                _upd(key, id=mid, version=ver, state=st.get("state") if st.get("state") in ("loaded", "loading") else "installed", error=None)
                return {"installed": True, "already": True, "files": len(man["weights"])}
            shutil.rmtree(dst, ignore_errors=True)   # incompleto/corrompido: volta a descarregar (a cache local evita a rede)
        _upd(key, id=mid, version=ver, state="installing", error=None, manifest_sha=hashlib.sha256(json.dumps(man, sort_keys=True).encode()).hexdigest())
        os.makedirs(os.path.dirname(dst), mode=0o700, exist_ok=True)
        tmp = os.path.join(os.path.dirname(dst), ".new-%s-%s" % (ver, uuid.uuid4().hex[:8]))
        os.makedirs(tmp, mode=0o700)
        total = sum(w["size"] for w in man["weights"]) or 1
        done = 0
        stats = {"cached": 0, "downloaded": 0}
        try:
            for w in man["weights"]:
                out = os.path.join(tmp, w["name"])
                os.makedirs(os.path.dirname(out), exist_ok=True)
                base = done
                r = _fetch(w, out, lambda *a, _b=base: _progress(cid, int(100 * (_b + (a[0] if a and isinstance(a[0], (int, float)) else 0)) / total), w["name"]))
                if not os.path.exists(out) or os.path.getsize(out) != w["size"] or _sha(out) != w["sha256"]:
                    raise ModelError("peso %s: tamanho ou SHA-256 não conferem com o manifesto" % w["name"])
                stats["cached" if (r or {}).get("cached") else "downloaded"] += 1
                done += w["size"]
                _progress(cid, int(100 * done / total), w["name"])
            meta = {"name": mid, "version": ver, "framework": str(man["entry"]["package"]), "notes": man.get("description", "")[:500],
                    "created": int(time.time()), "files": [{"name": w["name"], "sha256": w["sha256"], "size": w["size"]} for w in man["weights"]],
                    "manifest": man}
            with open(os.path.join(tmp, "model.json"), "w") as f:
                json.dump(meta, f, indent=1)
            os.rename(tmp, dst)
            tmp = None
        except BaseException as e:
            _upd(key, state="failed", error=str(e)[:300])
            raise
        finally:
            if tmp:
                shutil.rmtree(tmp, ignore_errors=True)
        _upd(key, state="installed", installed_at=int(time.time()), error=None, size=total if total > 1 else 0)
        return {"installed": True, "files": len(man["weights"]), "bytes": sum(w["size"] for w in man["weights"]), **stats}


def _bad_files(d, man):
    bad = []
    for w in man["weights"]:
        p = os.path.join(d, w["name"])
        if not os.path.isfile(p) or os.path.getsize(p) != w["size"]:
            bad.append(w["name"])
    return bad


def _entry_dir(man):
    for name, ver, d, m in pkagent_packages.active():
        if name == man["entry"]["package"]:
            return name, ver, d
    return None


def op_verify(cid, mid, ver, man, params, policy):
    if not man:
        raise ModelError("modelo não instalado (sem manifesto)")
    key = key_of(mid, ver)
    d = model_dir(mid, ver)
    checks = []

    def chk(name, ok, msg):
        checks.append({"name": name, "ok": bool(ok), "msg": str(msg)[:300]})
    n = len(man["weights"])
    if not os.path.isfile(os.path.join(d, "model.json")):
        chk("files", False, "modelo não instalado neste servidor")
    else:
        bad = []
        for i, w in enumerate(man["weights"]):
            p = os.path.join(d, w["name"])
            _progress(cid, int(100 * i / max(1, n)), w["name"])
            if not os.path.isfile(p) or os.path.getsize(p) != w["size"] or _sha(p) != w["sha256"]:
                bad.append(w["name"])
        chk("files", not bad, "%d pesos verificados (SHA-256)" % n if not bad else "em falta/alterados: " + ", ".join(bad[:5]))
    pe = _entry_dir(man)
    chk("package", pe, ("pacote %s v%s activo" % (pe[0], pe[1])) if pe else "pacote %s não está activo neste servidor (Agent Updates → pacotes)" % man["entry"]["package"])
    if pe:
        mp = os.path.join(pe[2], *man["entry"]["module"].split("."))
        chk("adapter", os.path.isfile(mp + ".py") or os.path.isfile(os.path.join(mp, "__init__.py")), "módulo %s no pacote" % man["entry"]["module"])
    spec = _exec_spec(man)
    why = pkagent_executor.availability(spec)
    chk("env", why is None, "ambiente %s disponível" % man["runtime"]["type"] if why is None else why)
    if man["runtime"]["type"] == "docker" and why is None:
        r = pkagent_tasks.docker("image", "inspect", man["runtime"]["docker"]["image"], timeout=20)
        if r.returncode != 0 and man["runtime"]["docker"].get("pull") == "never":
            chk("image", False, "imagem %s não existe localmente (pull=never)" % man["runtime"]["docker"]["image"])
        else:
            chk("image", True, "imagem local" if r.returncode == 0 else "será descarregada ao carregar")
    req = man["requirements"]
    if req.get("gpu"):
        gp = _gpus()
        ok = [g for g in gp if (g.get("mem_total") or 0) >= req.get("vram_mb", 0)]
        chk("gpu", len(ok) >= req.get("gpu_count", 1), "%d GPU(s) com ≥ %d MB de VRAM total" % (len(ok), req.get("vram_mb", 0)))
    if pe and why is None and man["runtime"]["type"] != "docker":
        try:
            r = _check_import(mid, ver, man, spec, pe[2])
            chk("import", r[0], r[1])
        except Exception as e:
            chk("import", False, "%s: %s" % (type(e).__name__, e))
    ok = all(c["ok"] for c in checks)
    _upd(key, verified_at=int(time.time()), verify_ok=ok, **({"state": "installed"} if ok and _get(key).get("state") in ("failed",) else {}))
    return {"ok": ok, "checks": checks}


def _exec_spec(man):
    r = man["runtime"]
    return pkagent_executor.norm_plugin("model", {"runtime": r["type"], "venv": r.get("venv"), "docker": r.get("docker"),
                                                  "resources": {"gpus": man["requirements"].get("gpu_count", 0) if man["requirements"].get("gpu") else 0}})


def _py(spec):
    if spec["runtime"] == "python":
        return sys.executable
    return pkagent_executor.ensure_venv(spec["venv"])


def _check_import(mid, ver, man, spec, pkgdir):
    """Importa o adaptador no ambiente do modelo (sem carregar pesos)."""
    wd = os.path.join(rt_dir(), "check-" + uuid.uuid4().hex[:8])
    os.makedirs(wd, mode=0o700)
    try:
        sp = _server_spec(mid, ver, man, wd, pkgdir, [], {}, docker=False)
        with open(os.path.join(wd, "spec.json"), "w") as f:
            json.dump(sp, f)
        py = _py(spec)
        env = pkagent_executor._base_env({"HOME": wd, "TMPDIR": wd})
        r = subprocess.run([py, "-I", _server_script(), "--check", os.path.join(wd, "spec.json")], stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                           universal_newlines=True, timeout=90, env=env, cwd=wd)
        out = (r.stdout or "").strip().splitlines()
        return r.returncode == 0, ("adaptador importado no ambiente" if r.returncode == 0 else (out[-1] if out else "falhou (código %d)" % r.returncode)[:300])
    finally:
        shutil.rmtree(wd, ignore_errors=True)


def _server_script():
    return os.path.join(os.path.dirname(os.path.abspath(__file__)), "pkagent_modelserver.py")


def _server_spec(mid, ver, man, workdir, pkgdir, gpu_ids, params, docker):
    d = model_dir(mid, ver)
    md = "/pk/model" if docker else d
    return {"model_id": mid, "version": ver, "model_dir": md, "workdir": "/pk/work" if docker else workdir,
            "weights": {w["name"]: "%s/%s" % (md, w["name"]) for w in man["weights"]},
            "entry": man["entry"], "package_dir": "/pk/pkg" if docker else pkgdir, "tasks": man["tasks"], "io": man["io"],
            "params_schema": man.get("params"), "params": params, "gpu_ids": [0 for _ in gpu_ids] if docker else gpu_ids,
            "max_concurrency": (man.get("policy") or {}).get("max_concurrency", 1),
            "agent_dir": None if docker else os.path.dirname(os.path.abspath(__file__))}


# ── GPUs ──
def _gpus():
    try:
        return (_ctx["gpus"]() if _ctx["gpus"] else []) or []
    except Exception:
        return []


def _loaded_keys():
    return [k for k, m in _state()["models"].items() if m.get("state") in ("loaded", "loading")]


def _pick_gpus(req, exclude=()):
    """Índices das GPUs com VRAM livre suficiente (uma por gpu_count); None se não couber."""
    need = req.get("vram_mb", 0) + VRAM_MARGIN_MB
    cand = []
    for i, g in enumerate(_gpus()):
        if g.get("mem_total") is None:
            continue
        free = (g["mem_total"] or 0) - (g.get("mem_used") or 0)
        if free >= need and i not in exclude:
            cand.append((free, i))
    cand.sort(reverse=True)
    n = req.get("gpu_count", 1)
    return sorted(i for _f, i in cand[:n]) if len(cand) >= n else None


def _evict_for(req, protect):
    """Descarrega modelos inactivos e não fixados (os menos usados primeiro) até caber um pedido de VRAM."""
    st = _state()["models"]
    victims = sorted([(m.get("last_used") or m.get("loaded_at") or 0, k) for k, m in st.items()
                      if m.get("state") == "loaded" and k != protect and not (m.get("policy") or {}).get("keep_loaded") and not m.get("pinned")
                      and (m.get("inflight") or 0) == 0 and (m.get("gpu_ids") or []) and m.get("vram_mb_decl")])
    freed = []
    for _t, k in victims:
        if _pick_gpus(req) is not None:
            break
        boot.log("Model Runtime: a descarregar %s para libertar VRAM (LRU)." % k)
        _unload(k, reason="evicted")
        freed.append(k)
        for _ in range(40):       # o driver demora a devolver a memória
            if _pick_gpus(req) is not None:
                break
            time.sleep(0.5)
    return freed


# ── carregar / descarregar ──
def _policy_for(man, override, key):
    p = dict(man.get("policy") or POLICY_DEFAULT)
    saved = _get(key).get("policy_override") or {}
    p.update(saved)
    if override:
        p.update(norm_policy(override, strict=False))
    return p


def _wd(key):
    return _p("work", re.sub(r"[^A-Za-z0-9_.-]", "_", key))


def op_load(cid, mid, ver, man, params, policy):
    if not man:
        raise ModelError("modelo não instalado")
    return _load(key_of(mid, ver), mid, ver, man, params.get("load_params") or {}, policy, cid)


def _load(key, mid, ver, man, params, policy, cid=None):
    with _mlock(key):
        cur = _get(key)
        if cur.get("state") == "loaded" and _alive(cur):
            if policy:
                _upd(key, policy=_policy_for(man, policy, key), **({"policy_override": norm_policy(policy, strict=False)} if policy else {}))
            return {"loaded": True, "already": True, "load_s": cur.get("load_s")}
        d = model_dir(mid, ver)
        if not os.path.isfile(os.path.join(d, "model.json")) or _bad_files(d, man):
            raise ModelError("modelo não instalado (ou ficheiros em falta): instala-o primeiro")
        pe = _entry_dir(man)
        if not pe:
            raise ModelError("o pacote %s não está activo neste servidor" % man["entry"]["package"])
        spec = _exec_spec(man)
        why = pkagent_executor.availability(spec)
        if why:
            raise pkagent_executor.RuntimeUnavailable(why)
        if pkagent_tasks.maintenance().get("on"):
            raise pkagent_tasks.Maintenance("servidor em manutenção: não se carregam modelos")
        pol = _policy_for(man, policy, key)
        req = man["requirements"]
        gpu_ids = []
        if req.get("gpu"):
            gpu_ids = _pick_gpus(req)
            if gpu_ids is None:
                _evict_for(req, key)
                gpu_ids = _pick_gpus(req)
            if gpu_ids is None:
                raise ModelError("VRAM insuficiente: o modelo precisa de %d MB (+margem) em %d GPU(s) e não há memória livre, nem modelos inactivos para descarregar" % (req.get("vram_mb", 0), req.get("gpu_count", 1)))
        if params is None:
            params = {}
        if man.get("params"):
            params, errs = pkmodel.validate(man["params"], params)
            if errs:
                raise ModelError("parâmetros de carregamento inválidos: " + "; ".join(errs[:3]))
        _upd(key, id=mid, version=ver, state="loading", error=None, gpu_ids=gpu_ids, policy=pol, vram_mb_decl=req.get("vram_mb", 0),
             load_params=params, **({"policy_override": norm_policy(policy, strict=False)} if policy else {}))
        try:
            jid = _spawn(key, mid, ver, man, spec, pe[2], gpu_ids, params)
        except BaseException as e:
            _upd(key, state="failed", error=str(e)[:300])
            raise
        _upd(key, jid=jid, loading_since=int(time.time()), desired="loaded")
        t0 = time.time()
        limit = pol.get("load_timeout_s", 600)
        wd = _wd(key)
        while time.time() - t0 < limit:
            s = _status(wd)
            if s and s.get("state") == "loaded":
                _upd(key, state="loaded", loaded_at=s.get("loaded_at"), load_s=s.get("load_s"), vram_mb=s.get("vram_mb"), ram_mb=s.get("ram_mb"),
                     last_used=None, restarts=[r for r in (_get(key).get("restarts") or []) if time.time() - r < CRASH_WINDOW], container_pid=_container_pid(jid))
                if cid:
                    _progress(cid, 100, "carregado")
                return {"loaded": True, "load_s": s.get("load_s"), "gpus": gpu_ids, "job": jid}
            if s and s.get("state") == "failed":
                msg = s.get("error") or "falhou"
                _stop_wait(jid, 5)
                _upd(key, state="failed", error=msg[:300], desired="installed")
                raise ModelError("falhou ao carregar: " + msg)
            if not _job_active(jid):
                msg = _log_tail(jid) or "o processo terminou"
                _upd(key, state="failed", error=msg[:300], desired="installed")
                raise ModelError("o servidor do modelo terminou ao carregar: " + msg)
            if cid:
                _progress(cid, min(95, int(100 * (time.time() - t0) / limit)), "a carregar…")
            time.sleep(0.3)
        _stop_wait(jid)
        _upd(key, state="failed", error="tempo limite de carregamento (%ds)" % limit, desired="installed")
        raise ModelError("tempo limite de carregamento (%ds)" % limit)


def _spawn(key, mid, ver, man, spec, pkgdir, gpu_ids, params):
    wd = _wd(key)
    shutil.rmtree(wd, ignore_errors=True)
    for sub in ("req", "res", "in"):
        os.makedirs(os.path.join(wd, sub), mode=0o700, exist_ok=True)
    req = man["requirements"]
    res = {}
    if gpu_ids:
        res["gpus"] = gpu_ids
        res["vram_mb"] = req.get("vram_mb", 0)
    if req.get("cpus"):
        res["cpus"] = req["cpus"]
    if req.get("ram_mb"):
        res["mem_mb"] = req["ram_mb"]
    jid = pkagent_tasks.new_id()
    docker = spec["runtime"] == "docker"
    sp = _server_spec(mid, ver, man, wd, pkgdir, gpu_ids, params, docker)
    sjson = pkagent_tasks.jpath(jid, "spec.json")
    os.makedirs(boot.JOBS_DIR, mode=0o700, exist_ok=True)
    with open(sjson, "w") as f:
        json.dump(sp, f)
    env = pkagent_executor._base_env({"HOME": wd, "TMPDIR": wd, "PK_AIIMAGE_CONFIG_DIR": boot.CONFIG_DIR, "PK_AIIMAGE_INSTALL_DIR": boot.INSTALL_DIR})
    script = _server_script()
    if docker:
        plugin = {"dir": pkgdir, "package": man["entry"]["package"], "version": "", "kind": "other"}
        rspec = {"params": {}, "resume": None}
        cmd, runtime, _r = pkagent_executor._docker_cmd(jid, plugin, spec, pkagent_tasks.norm_reserve(res), rspec, wd, script)
        image = spec["docker"]["image"]
        idx = len(cmd) - 1 - cmd[::-1].index(image) if image in cmd else None
        if idx is None:
            raise ModelError("não foi possível montar o comando docker")
        extra = ["--mount", "type=bind,source=%s,target=/pk/model,readonly" % model_dir(mid, ver),
                 "--mount", "type=bind,source=%s,target=/pk/pkmodel.py,readonly" % os.path.join(os.path.dirname(script), "pkmodel.py"), "-e", "PYTHONPATH=/pk"]
        cmd = cmd[:idx] + extra + cmd[idx:]
    else:
        py = _py(spec)
        if spec["runtime"] == "venv":
            env["VIRTUAL_ENV"] = os.path.dirname(os.path.dirname(py))
            env["PATH"] = os.path.dirname(py) + os.pathsep + env["PATH"]
        cmd = [py, "-I", script, sjson]
        runtime = {"type": "process", "env": spec["runtime"]}
    return pkagent_tasks.launch(cmd, name="model:" + key, kind="other", cwd=wd, env=env, jid=jid, reserve=pkagent_tasks.norm_reserve(res), timeout=None,
                                runtime=runtime, split_output=True, clean_env=True, admit_check=True,
                                meta={"model": {"id": mid, "version": ver}, "workdir": wd})


def _container_pid(jid):
    try:
        j = pkagent_tasks.load(jid)
        c = (j.get("runtime") or {}).get("container")
        if c:
            r = pkagent_tasks.docker("inspect", "-f", "{{.State.Pid}}", c, timeout=10)
            return int(r.stdout.strip()) if r.returncode == 0 and r.stdout.strip().isdigit() else None
    except Exception:
        pass
    return None


def _status(wd):
    try:
        with open(os.path.join(wd, "status.json")) as f:
            return json.load(f)
    except (OSError, ValueError):
        return None


def _job_active(jid):
    try:
        return pkagent_tasks.effective(pkagent_tasks.load(jid)) in pkagent_tasks.ACTIVE
    except (OSError, ValueError, KeyError):
        return False


def _alive(m):
    return bool(m.get("jid")) and _job_active(m["jid"])


def _stop_wait(jid, secs=12):
    """Pede a paragem e espera; SIGKILL se não terminar."""
    _kill(jid)
    t = time.time()
    while time.time() - t < secs and _job_active(jid):
        time.sleep(0.2)
    if _job_active(jid):
        _kill(jid, force=True)
        t = time.time()
        while time.time() - t < 5 and _job_active(jid):
            time.sleep(0.2)


def _kill(jid, force=False):
    try:
        pkagent_tasks.stop(jid, force=force)
    except (ValueError, OSError, KeyError):
        pass


def _log_tail(jid):
    try:
        j = pkagent_tasks.load(jid)
        lp = j.get("log") or pkagent_tasks.jpath(jid, "log")
        for cand in (lp, pkagent_tasks.jpath(jid, "log"), pkagent_tasks.jpath(jid, "err")):
            if cand and os.path.isfile(cand):
                with open(cand, errors="replace") as f:
                    lines = [l.strip() for l in f.read().splitlines() if l.strip()]
                if lines:
                    return lines[-1][:300]
    except Exception:
        pass
    return None


def op_unload(cid, mid, ver, man, params, policy):
    key = key_of(mid, ver)
    if _get(key).get("state") not in ("loaded", "loading", "failed"):
        return {"unloaded": True, "already": True}
    _unload(key, reason="user")
    return {"unloaded": True}


def _unload(key, reason="user", keep_desired=False):
    with _mlock(key):
        m = _get(key)
        jid = m.get("jid")
        if not jid:
            _upd(key, state="installed" if os.path.isdir(model_dir(*key.split("@"))) else "absent")
            return
        _upd(key, state="unloading", desired="installed" if not keep_desired else "loaded", stop_reason=reason)
        wd = _wd(key)
        try:
            _send(wd, {"op": "unload"}, timeout=5)
        except ModelError:
            pass
        t0 = time.time()
        while time.time() - t0 < 40 and _job_active(jid):
            time.sleep(0.3)
        if _job_active(jid):
            _kill(jid)
            t1 = time.time()
            while time.time() - t1 < 15 and _job_active(jid):
                time.sleep(0.3)
            if _job_active(jid):
                _kill(jid, force=True)
        _upd(key, state="installed", jid=None, vram_mb=None, ram_mb=None, inflight=0, container_pid=None)
        boot.log("Model Runtime: %s descarregado (%s)." % (key, reason))


def op_remove(cid, mid, ver, man, params, policy):
    key = key_of(mid, ver)
    if _get(key).get("state") in ("loaded", "loading"):
        _unload(key, reason="remove")
    with _mlock(key):
        shutil.rmtree(model_dir(mid, ver), ignore_errors=True)
        try:
            os.rmdir(os.path.dirname(model_dir(mid, ver)))
        except OSError:
            pass
        shutil.rmtree(_wd(key), ignore_errors=True)
        with _lock:
            st = _state()
            st["models"].pop(key, None)
            _save(st)
    return {"removed": True, "note": "os pesos continuam no MinIO (nunca se apagam daqui)"}


def op_update(cid, mid, ver, man, params, policy):
    """Instala a versão nova e, se uma versão anterior do mesmo modelo estava carregada, passa a carregar a nova
    (descarrega a antiga primeiro: não há VRAM para as duas). `remove_old` apaga as versões antigas deste servidor."""
    if not man:
        raise ModelError("falta o manifesto")
    r = op_install(cid, mid, ver, man, {}, None)
    olds = [k for k in _state()["models"] if k.split("@")[0] == mid and k != key_of(mid, ver)]
    was = [k for k in olds if _get(k).get("state") in ("loaded", "loading")]
    pol = policy or (_get(was[0]).get("policy_override") if was else None)
    for k in was:
        _unload(k, reason="update")
    out = {"installed": r, "replaced": olds}
    if was or params.get("load"):
        try:
            out["load"] = _load(key_of(mid, ver), mid, ver, man, params.get("load_params") or {}, pol)
        except Exception as e:   # volta atrás: recarrega a versão antiga
            out["load_error"] = str(e)[:300]
            for k in was:
                om = stored_manifest(*k.split("@"))
                if om:
                    try:
                        _load(k, k.split("@")[0], k.split("@")[1], om, _get(k).get("load_params") or {}, None)
                        out["rolled_back_to"] = k
                    except Exception:
                        pass
            raise ModelError("a versão %s foi instalada mas não carregou (%s)%s" % (ver, str(e)[:200], "; a anterior foi recarregada" if out.get("rolled_back_to") else ""))
    if params.get("remove_old"):
        for k in olds:
            if _get(k).get("state") not in ("loaded", "loading"):
                op_remove(cid, *k.split("@"), None, {}, None)
        out["removed_old"] = True
    return out


def op_policy(cid, mid, ver, man, params, policy):
    key = key_of(mid, ver)
    ov = norm_policy(policy or {}, strict=False) if policy else {}
    base = dict((man or {}).get("policy") or POLICY_DEFAULT)
    base.update(ov)
    _upd(key, id=mid, version=ver, policy_override=ov, policy=base, **({"pinned": bool(params["pinned"])} if "pinned" in params else {}))
    return {"policy": base, "pinned": _get(key).get("pinned", False)}


# ── pedidos de inferência ──
def _send(wd, req, timeout=120, rid=None):
    rid = rid or uuid.uuid4().hex
    rq, rs = os.path.join(wd, "req"), os.path.join(wd, "res")
    tmp = os.path.join(rq, rid + ".tmp")
    with open(tmp, "w") as f:
        json.dump(req, f)
    os.replace(tmp, os.path.join(rq, rid + ".json"))
    out = os.path.join(rs, rid + ".json")
    t0 = time.time()
    while time.time() - t0 < timeout:
        if os.path.exists(out):
            try:
                with open(out) as f:
                    d = json.load(f)
            except ValueError:
                time.sleep(0.01)
                continue
            try:
                os.unlink(out)
            except OSError:
                pass
            return d
        time.sleep(0.01 if time.time() - t0 < 2 else 0.05)
    try:
        os.unlink(os.path.join(rq, rid + ".json"))
    except OSError:
        pass
    raise ModelError("tempo limite (%ds) à espera do modelo" % timeout)


def _stage_images(schema, value, wd, cid=None):
    t = schema["type"]
    if t == "image" and isinstance(value, dict):
        if value.get("path") and not value.get("sha256"):
            raise ModelError("path de imagem só é aceite com sha256 (a imagem tem de vir do ai-raw)")
        sha = value["sha256"]
        rel = "in/" + sha
        dest = os.path.join(wd, rel)
        if not os.path.exists(dest):
            key = "sha256/%s/%s/%s" % (sha[:2], sha[2:4], sha)
            pkagent_objstore.download(_client(), dest, bucket="ai-raw", key=key, sha256=sha)
        else:
            os.utime(dest)      # em uso: _trim_inputs não lhe toca
        value.pop("path", None)
        value["path"] = rel
    elif t == "object" and isinstance(value, dict):
        for k, sub in schema.get("properties", {}).items():
            if k in value:
                _stage_images(sub, value[k], wd, cid)
    elif t == "array" and isinstance(value, list) and "items" in schema:
        for v in value:
            _stage_images(schema["items"], v, wd, cid)


def op_infer(cid, mid, ver, man, params, policy):
    if not man:
        raise ModelError("modelo não instalado")
    key = key_of(mid, ver)
    task = params.get("task") or (man["tasks"][0] if len(man["tasks"]) == 1 else None)
    if task not in man["io"]:
        raise ModelError("tarefa %r não suportada (suportadas: %s)" % (task, ", ".join(man["tasks"])))
    inputs, errs = pkmodel.validate(man["io"][task]["input"], params.get("inputs"))
    if errs:
        raise ModelError("entrada inválida: " + "; ".join(errs[:5]))
    t0 = time.time()
    cold = False
    m = _get(key)
    if not (m.get("state") == "loaded" and _alive(m)):
        if params.get("auto_load", True) is False:
            raise ModelError("o modelo não está carregado (carrega-o ou activa o carregamento automático)")
        _load(key, mid, ver, man, params.get("load_params") or {}, policy)
        cold = True
    wd = _wd(key)
    _stage_images(man["io"][task]["input"], inputs, wd, cid)
    with _lock:
        st = _state()
        mm = st["models"].setdefault(key, {})
        mm["inflight"] = (mm.get("inflight") or 0) + 1
        mm["last_used"] = int(time.time())
        _save(st)
    try:
        timeout = max(1, min(3600, int(params.get("timeout") or 120)))
        r = _send(wd, {"op": "predict", "task": task, "inputs": inputs}, timeout=timeout)
    finally:
        with _lock:
            st = _state()
            mm = st["models"].setdefault(key, {})
            mm["inflight"] = max(0, (mm.get("inflight") or 1) - 1)
            mm["last_used"] = int(time.time())
            _save(st)
    if not r.get("ok"):
        raise ModelError("%s: %s" % ("entrada recusada pelo modelo" if r.get("kind") == "input" else "erro do modelo", r.get("error")))
    return {"output": r["output"], "model_ms": r.get("ms"), "total_ms": round((time.time() - t0) * 1000, 1), "cold_start": cold, "task": task}


def op_import(cid, mid, ver, man, params, policy):
    """Envia para o MinIO (ai-models/models/<id>/<versão>/…) os ficheiros de uma pasta local (relativa à pasta de modelos do
    agente, p.ex. `_import/yolo` ou um modelo já registado `yolo/1.0`). Nunca substitui objectos. Devolve a lista `weights`
    pronta a colar no manifesto."""
    rel = str(params.get("dir") or "")
    base = os.path.realpath(pkagent_storage.area("models"))
    src = os.path.realpath(os.path.join(base, rel))
    if not rel or not src.startswith(base + os.sep) or not os.path.isdir(src) or any(p.startswith(".") for p in rel.split("/")):
        raise ModelError("dir tem de ser uma pasta dentro de %s (ex.: _import/nome)" % base)
    files = []
    for d, dirs, fs in os.walk(src):
        dirs[:] = sorted(x for x in dirs if not x.startswith("."))
        for f in sorted(fs):
            if f.startswith(".") or f == "model.json":
                continue
            fp = os.path.join(d, f)
            if os.path.isfile(fp) and not os.path.islink(fp):
                files.append((fp, os.path.relpath(fp, src).replace(os.sep, "/")))
    if not files or len(files) > 200:
        raise ModelError("a pasta não tem ficheiros (ou tem mais de 200)")
    cl = _client()
    out = []
    for i, (fp, name) in enumerate(files):
        if not WNAME_RE.match(name):
            raise ModelError("nome de ficheiro não suportado: %s" % name)
        key = "models/%s/%s/%s" % (mid, ver, name)
        r = pkagent_objstore.upload(cl, fp, "ai-models", key=key, name=name, cache=False)
        out.append({"name": name, "sha256": r["sha256"], "size": r["size"], "ref": "ai-models/" + r["key"], "status": r["status"]})
        _progress(cid, int(100 * (i + 1) / len(files)), name)
    return {"weights": out}


HANDLERS = {"install": op_install, "verify": op_verify, "update": op_update, "load": op_load, "unload": op_unload, "remove": op_remove,
            "infer": op_infer, "import": op_import, "policy": op_policy}


# ── supervisão ──
def tick():
    """Um passo de supervisão. Nunca levanta."""
    try:
        now = time.time()
        for key, m in list(_state()["models"].items()):
            if m.get("state") in ("loaded", "loading"):
                _supervise(key, m, now)
        _enforce_budget()
    except Exception as e:
        boot.log("Model Runtime: supervisão falhou (%s: %s)" % (type(e).__name__, e))


def _supervise(key, m, now):
    mid, ver = key.split("@")
    jid = m.get("jid")
    if m.get("state") == "loading":
        return                                   # a thread do carregamento é quem vigia
    if not _mlock(key).acquire(blocking=False):
        return
    try:
        m = _get(key)
        if m.get("state") != "loaded":
            return
        s = _status(_wd(key)) or {}
        pol = dict(POLICY_DEFAULT, **(m.get("policy") or {}))
        if not jid or not _job_active(jid):
            _crashed(key, m, "o processo do modelo terminou", pol)
            return
        if s.get("t") and now - s["t"] > STALE_S:
            boot.log("Model Runtime: %s não responde há %ds — a terminar." % (key, now - s["t"]))
            _kill(jid)
            time.sleep(2)
            if _job_active(jid):
                _kill(jid, force=True)
            _crashed(key, m, "sem sinal de vida (%ds)" % (now - s["t"]), pol)
            return
        _upd(key, requests=s.get("requests"), errors=s.get("errors"), vram_mb=s.get("vram_mb"), ram_mb=s.get("ram_mb"), rss_mb=s.get("rss_mb"),
             inflight=s.get("inflight", 0), **({"last_used": s["last_used"]} if s.get("last_used") and s["last_used"] > (m.get("last_used") or 0) else {}))
        idle_for = now - (max(m.get("last_used") or 0, s.get("last_used") or 0) or m.get("loaded_at") or now)
        busy = s.get("inflight", 0) > 0 or (m.get("inflight") or 0) > 0
        if not busy:
            _trim_inputs(_wd(key), now)
        if pol["idle_unload_s"] and not pol["keep_loaded"] and not m.get("pinned") and not busy and idle_for > pol["idle_unload_s"]:
            _unload(key, reason="idle")
        elif pol["max_requests"] and (s.get("requests") or 0) >= pol["max_requests"] and not busy:
            _reload(key, mid, ver, "limite de %d pedidos (previne fugas de memória)" % pol["max_requests"])
        elif pol["max_rss_mb"] and (s.get("rss_mb") or 0) > pol["max_rss_mb"] and not busy:
            _reload(key, mid, ver, "RAM %d MB acima do limite %d MB" % (s["rss_mb"], pol["max_rss_mb"]))
        elif (s.get("consecutive_errors") or 0) >= pol["max_consecutive_errors"] and not busy:
            _reload(key, mid, ver, "%d erros seguidos" % s["consecutive_errors"])
    finally:
        _mlock(key).release()


def _trim_inputs(wd, now, keep_s=600):
    """Imagens descarregadas para o modelo: uma série de milhares não pode encher o disco enquanto ele fica carregado."""
    d = os.path.join(wd, "in")
    try:
        for n in os.listdir(d):
            p = os.path.join(d, n)
            if now - os.path.getmtime(p) > keep_s:
                os.unlink(p)
    except OSError:
        pass


def _reload(key, mid, ver, why):
    boot.log("Model Runtime: a recarregar %s (%s)." % (key, why))
    man = stored_manifest(mid, ver)
    m = _get(key)
    _unload(key, reason="reload: " + why)
    if man:
        try:
            _load(key, mid, ver, man, m.get("load_params") or {}, None)
        except Exception as e:
            _upd(key, state="failed", error="recarga falhou: %s" % str(e)[:250])


def _crashed(key, m, why, pol):
    mid, ver = key.split("@")
    now = time.time()
    rs = [r for r in (m.get("restarts") or []) if now - r < CRASH_WINDOW] + [now]
    _upd(key, jid=None, vram_mb=None, ram_mb=None, inflight=0, restarts=rs)
    tail = _log_tail(m.get("jid") or "") if m.get("jid") else None
    msg = why + (" — " + tail if tail else "")
    man = stored_manifest(mid, ver)
    if not pol.get("restart_on_crash") or not man or m.get("desired") != "loaded":
        _upd(key, state="failed", error=msg[:300], desired="installed")
        boot.log("Model Runtime: %s terminou (%s)." % (key, msg))
        return
    if len(rs) > CRASH_MAX:
        _upd(key, state="failed", error=("instável: %d falhas em %ds; reinício automático desligado. " % (len(rs), CRASH_WINDOW)) + msg[:200], desired="installed")
        boot.log("Model Runtime: %s demasiado instável — não reinicia mais." % key)
        return
    time.sleep(min(30, 2 ** len(rs)))
    boot.log("Model Runtime: a reiniciar %s após falha (%s)." % (key, msg))
    try:
        _upd(key, state="installed")
        _load(key, mid, ver, man, m.get("load_params") or {}, None)
    except Exception as e:
        _upd(key, state="failed", error="reinício falhou: %s" % str(e)[:250], desired="installed")


def _enforce_budget():
    """Orçamento de VRAM do servidor (definido no PK): acima dele descarrega os modelos inactivos menos usados."""
    budget = (_state().get("settings") or {}).get("vram_budget_mb")
    if not budget:
        return
    st = _state()["models"]
    loaded = [(k, m) for k, m in st.items() if m.get("state") == "loaded"]
    used = sum((m.get("vram_mb") or m.get("vram_mb_decl") or 0) for _k, m in loaded)
    if used <= budget:
        return
    for _t, k in sorted((m.get("last_used") or m.get("loaded_at") or 0, k) for k, m in loaded
                        if not (m.get("policy") or {}).get("keep_loaded") and not m.get("pinned") and not (m.get("inflight") or 0)):
        _unload(k, reason="orçamento de VRAM")
        used -= (st[k].get("vram_mb") or st[k].get("vram_mb_decl") or 0)
        if used <= budget:
            break


def adopt():
    """No arranque do agente: reconcilia o estado com os processos que sobreviveram."""
    with _lock:
        st = _state()
        for key, m in st["models"].items():
            if m.get("state") in ("loaded", "loading", "unloading"):
                if m.get("state") == "loaded" and m.get("jid") and _job_active(m["jid"]):
                    continue                     # continua a servir: o agente volta a supervisioná-lo
                m.update(state="installed" if os.path.isdir(model_dir(*key.split("@"))) else "absent", jid=None, vram_mb=None, ram_mb=None, inflight=0)
        _save(st)
    cdir = _p("cmds")
    for n in (os.listdir(cdir) if os.path.isdir(cdir) else []):
        try:
            c = _cmd_load(int(n.split(".")[0]))
        except ValueError:
            continue
        if c and c.get("status") == "running":
            _cmd_update(c["id"], status="failed", error="o agente reiniciou durante a operação (repete-a)", ended=int(time.time()))


def start(cfg, gpus_fn):
    _ctx.update(cfg=cfg, gpus=gpus_fn)
    if _ctx["started"]:
        return
    _ctx["started"] = True
    os.makedirs(rt_dir(), mode=0o700, exist_ok=True)
    adopt()

    def loop():
        while True:
            time.sleep(3)
            tick()
    threading.Thread(target=loop, daemon=True, name="modelrt").start()


def set_settings(d):
    """Parâmetros do servidor vindos do PK (heartbeat): orçamento de VRAM."""
    if not isinstance(d, dict):
        return
    with _lock:
        st = _state()
        b = d.get("vram_budget_mb")
        st.setdefault("settings", {})["vram_budget_mb"] = int(b) if isinstance(b, (int, float)) and not isinstance(b, bool) and b > 0 else None
        _save(st)


def owned_pids():
    """PIDs dos servidores de modelo (e dos contentores): o agente não os conta como «ocupado» nem como processos
    de GPU alheios ao decidir actualizações (reiniciar o agente não os afecta)."""
    out = set()
    for m in _state()["models"].values():
        if m.get("state") in ("loaded", "loading") and m.get("jid"):
            try:
                j = pkagent_tasks.load(m["jid"])
                for k in ("pid", "child_pid"):
                    if j.get(k):
                        out.add(int(j[k]))
                for k in ("child", "mon"):
                    if isinstance(j.get(k), dict) and j[k].get("pid"):
                        out.add(int(j[k]["pid"]))
            except (OSError, ValueError):
                pass
            if m.get("container_pid"):
                out.add(int(m["container_pid"]))
    return out


def under(pid, roots, depth=12):
    """O processo `pid` descende de algum dos `roots`?"""
    for _ in range(depth):
        if pid in roots:
            return True
        st = pkagent_tasks._stat(pid)
        if not st:
            return False
        pid = int(st[1])
        if pid <= 1:
            return False
    return False


def model_jobs():
    return {m["jid"] for m in _state()["models"].values() if m.get("jid")}


def cmds_report():
    """Comandos por confirmar pelo PK (no máximo 30): primeiro os acabados, que têm alguém à espera."""
    cmds = []
    cdir = _p("cmds")
    for n in os.listdir(cdir) if os.path.isdir(cdir) else []:
        try:
            c = _cmd_load(int(n.split(".")[0]))
        except ValueError:
            continue
        if c:
            cmds.append({k: c.get(k) for k in ("id", "op", "model", "version", "status", "progress", "result", "error", "ended")})
    return sorted(cmds, key=lambda c: (c["status"] == "running", c["id"]))[:30]


def report():
    st = _state()
    items = []
    for key, m in sorted(st["models"].items()):
        mid, ver = key.split("@")
        d = model_dir(mid, ver)
        if m.get("state") == "loaded":      # valores vivos do servidor (a supervisão só os copia de 3 em 3 s)
            s = _status(_wd(key)) or {}
            m = dict(m, **{k: s[k] for k in ("requests", "errors", "vram_mb", "ram_mb", "inflight") if s.get(k) is not None})
            if s.get("last_used"):
                m["last_used"] = max(s["last_used"], m.get("last_used") or 0)
        items.append({"id": mid, "version": ver, "state": m.get("state") or "absent", "desired": m.get("desired"), "pinned": bool(m.get("pinned")),
                      "installed": os.path.isfile(os.path.join(d, "model.json")), "vram_mb": m.get("vram_mb"), "ram_mb": m.get("ram_mb"),
                      "vram_decl": m.get("vram_mb_decl"), "gpu_ids": m.get("gpu_ids") or [], "requests": m.get("requests"), "errors": m.get("errors"),
                      "inflight": m.get("inflight") or 0, "last_used": m.get("last_used"), "loaded_at": m.get("loaded_at"), "load_s": m.get("load_s"),
                      "error": m.get("error"), "verified_at": m.get("verified_at"), "verify_ok": m.get("verify_ok"), "installed_at": m.get("installed_at"),
                      "size": m.get("size"), "policy": m.get("policy"), "job": m.get("jid"), "stop_reason": m.get("stop_reason")})
    gp = _gpus()
    return {"models": items, "cmds": cmds_report(), "budget_mb": (st.get("settings") or {}).get("vram_budget_mb"),
            "gpus": [{"i": i, "total": g.get("mem_total"), "used": g.get("mem_used")} for i, g in enumerate(gp)],
            "docker": pkagent_executor.docker_info().get("ok") if shutil.which("docker") else False}


def active():
    """Há comandos em curso ou modelos a carregar? (o agente acelera o heartbeat)"""
    st = _state()
    if any(m.get("state") in ("loading", "installing") or (m.get("inflight") or 0) for m in st["models"].values()):
        return True
    cdir = _p("cmds")
    for n in os.listdir(cdir) if os.path.isdir(cdir) else []:
        try:
            c = _cmd_load(int(n.split(".")[0]))
        except ValueError:
            continue
        if c and c.get("status") == "running":
            return True
    return False


def selftest():
    pkmodel.selftest()
    base = {"id": "demo-model", "version": "1.0", "license": {"spdx": "MIT"}, "source": {"kind": "local"},
            "weights": [{"name": "w.bin", "sha256": "a" * 64, "size": 1, "ref": "ai-models/models/demo-model/1.0/w.bin"}],
            "entry": {"package": "pkmodels_demo", "module": "adapters", "class": "TextStats"}, "tasks": ["text"],
            "io": {"text": {"input": {"type": "object", "properties": {"text": {"type": "string"}}, "required": ["text"]}, "output": {"type": "object", "additional": True}}}}
    n = norm_manifest(base)
    assert n["policy"]["idle_unload_s"] == 900 and n["runtime"]["type"] == "python"
    for bad in ({"id": "X"}, {"license": {}}, {"weights": []}, {"tasks": ["magia"]}, {"runtime": {"type": "shell"}},
                {"requirements": {"gpu": True}}, {"policy": {"idle_unload_s": -1}}, {"io": {}}):
        try:
            norm_manifest(dict(base, **bad))
            raise AssertionError("aceitou %r" % bad)
        except ManifestError:
            pass
