# -*- coding: utf-8 -*-
"""Armazenamento MinIO do AI Image: transferências directas agente ↔ MinIO (só biblioteca padrão).

O agente nunca tem as credenciais do MinIO: pede ao PK (acção agent_store, com o token do agente e, numa tarefa,
o run_id — valem as permissões de quem criou a tarefa) URLs pré-assinados de curta duração, um por objecto ou parte,
com o SHA-256 assinado. O PK verifica e indexa no fim; os dados nunca passam pelo PK.

  * envio: SHA-256 do ficheiro e de cada parte numa só leitura; duplicado (o mesmo conteúdo já existe) → nada a
    enviar; até 1 parte → PUT único; maior → multipart em paralelo (THREADS), retomável (estado em
    cache/uploads/), com cada parte verificada pelo MinIO (x-amz-checksum-sha256);
  * leitura: GET com retoma (Range), SHA-256 verificado contra o do PK; o ficheiro fica na cache local
    endereçada pelo conteúdo (cache/objects/<aa>/<sha256>, só de leitura) e é ligado (hardlink) ao destino;
  * cache: limite cache_gb (do PK), sai o que foi usado há mais tempo; um ficheiro da cache alterado (tamanho ou
    mtime diferentes do registado) é descartado e lido de novo;
  * tarefas: o monitor de cada tarefa (pkagent_tasks) chama stage_in() antes de arrancar o plugin e stage_out()
    no fim (entradas/resultados kind "s3" nos buckets ai-*), fora do processo do plugin e do contentor;
  * ai-raw é imutável e endereçado pelo conteúdo: ingest() envia ficheiros originais e grava o manifesto do
    dataset em ai-datasets/<nome>/<versão>/manifest.jsonl.
"""
import base64
import hashlib
import json
import os
import shutil
import ssl
import tempfile
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

import pk_aiimage_agent as boot

BUCKETS = ("ai-raw", "ai-datasets", "ai-derived", "ai-models", "ai-experiments")
READ = 1 << 20
THREADS = 4
RETRIES = 5
HEALTH_EVERY = 300
MAX_LIST = 200000          # objectos por prefixo numa entrada de tarefa


class StoreError(RuntimeError):
    pass


class Cancelled(StoreError):
    pass


# ── configuração vinda do PK (heartbeat) ──
def _settings_path():
    return os.path.join(boot.CONFIG_DIR, "objstore.json")


def settings():
    try:
        with open(_settings_path()) as f:
            d = json.load(f)
            return d if isinstance(d, dict) else {}
    except (OSError, ValueError):
        return {}


def save_settings(d):
    if not isinstance(d, dict) or d == settings():
        return
    tmp = _settings_path() + ".%d.tmp" % os.getpid()
    with open(tmp, "w") as f:
        json.dump(d, f)
    os.replace(tmp, _settings_path())


def _ssl(verify=True):
    return ssl.create_default_context() if verify else ssl._create_unverified_context()


# ── PK ──
class Client:
    def __init__(self, run_id=None, cfg=None):
        cfg = cfg or boot.load_config() or {}
        if not cfg.get("token"):
            raise StoreError("agente não emparelhado")
        self.url, self.token, self.run_id = cfg["api_url"], cfg["token"], run_id
        self.verify = bool(settings().get("verify_tls", 1))

    def call(self, op, **kw):
        body = dict(kw, op=op)
        if self.run_id:
            body["run_id"] = self.run_id
        err = None
        for i in range(4):
            try:
                return boot.http_post(self.url, "agent_store", body, self.token, timeout=120)
            except RuntimeError as e:   # HTTP com mensagem do PK
                msg = str(e)
                if msg.startswith("HTTP 5") and "503" not in msg[:8]:
                    err = msg
                    time.sleep(2 * (i + 1))
                    continue
                raise StoreError(msg.split(" ", 2)[-1] if msg.startswith("HTTP") else msg)
            except (urllib.error.URLError, OSError) as e:
                err = str(e)
                time.sleep(2 * (i + 1))
        raise StoreError("PK inacessível: %s" % err)


# ── HTTP directo ao MinIO ──
class _Slice:
    """Parte de um ficheiro como corpo de um PUT (sem a carregar toda em memória)."""
    def __init__(self, path, off, n):
        self.f = open(path, "rb")
        self.f.seek(off)
        self.left = n

    def read(self, n=-1):
        if self.left <= 0:
            return b""
        n = self.left if n is None or n < 0 else min(n, self.left)
        b = self.f.read(n)
        self.left -= len(b)
        return b

    def close(self):
        self.f.close()


def _put(url, headers, path, off, n, verify):
    body = _Slice(path, off, n)
    try:
        req = urllib.request.Request(url, data=body, method="PUT")
        for k, v in (headers or {}).items():
            req.add_header(k, v)
        req.add_header("Content-Length", str(n))
        with urllib.request.urlopen(req, timeout=600, context=_ssl(verify)) as r:
            return r.status, r.headers.get("ETag", "")
    except urllib.error.HTTPError as e:
        return e.code, (e.read()[:600] or b"").decode("utf-8", "replace")
    finally:
        body.close()


def _s3_msg(text):
    import re
    c = re.search(r"<Code>([^<]+)</Code>", text or "")
    return c.group(1) if c else (text or "")[:120]


def hash_file(path, part_size, cancel=None):
    """(sha256 hex, [sha256 base64 de cada parte], tamanho) numa só leitura."""
    full, part, parts, n, cur = hashlib.sha256(), hashlib.sha256(), [], 0, 0
    with open(path, "rb") as f:
        while True:
            b = f.read(min(READ, part_size - cur))
            if not b:
                break
            if cancel and cancel():
                raise Cancelled("cancelado")
            full.update(b)
            part.update(b)
            n += len(b)
            cur += len(b)
            if cur == part_size:
                parts.append(base64.b64encode(part.digest()).decode())
                part, cur = hashlib.sha256(), 0
    if cur or not parts:
        parts.append(base64.b64encode(part.digest()).decode())
    return full.hexdigest(), parts, n


# ── cache local endereçada pelo conteúdo ──
def cache_root():
    return os.path.join(boot.DATA_DIR, "cache", "objects")


def _cpath(sha):
    return os.path.join(cache_root(), sha[:2], sha)


def _cmeta(sha):
    return _cpath(sha) + ".meta"


def cache_valid(sha):
    try:
        st = os.stat(_cpath(sha))
        with open(_cmeta(sha)) as f:
            m = json.load(f)
        return st.st_size == m["size"] and st.st_mtime_ns == m["mtime_ns"]
    except (OSError, ValueError, KeyError, TypeError):
        return False


def _cache_touch(sha, ref=None):
    try:
        with open(_cmeta(sha)) as f:
            m = json.load(f)
        m["used"] = int(time.time())
        if ref and ref not in m.setdefault("refs", []):
            m["refs"] = (m["refs"] + [ref])[-20:]
        tmp = _cmeta(sha) + ".%d.tmp" % os.getpid()
        with open(tmp, "w") as f:
            json.dump(m, f)
        os.replace(tmp, _cmeta(sha))
    except (OSError, ValueError):
        pass


def cache_add(path, sha, ref=None, move=False):
    """Põe `path` na cache (move ou hardlink; nunca copia ficheiros grandes de propósito). Devolve o caminho na cache."""
    dst = _cpath(sha)
    if cache_valid(sha):
        if move:
            os.unlink(path)
        _cache_touch(sha, ref)
        return dst
    os.makedirs(os.path.dirname(dst), mode=0o700, exist_ok=True)
    try:
        if move:
            os.replace(path, dst)
        else:
            if os.path.exists(dst):
                os.unlink(dst)
            os.link(path, dst)
    except OSError:
        return None   # outro sistema de ficheiros: fica fora da cache
    os.chmod(dst, 0o444)
    st = os.stat(dst)
    with open(_cmeta(sha), "w") as f:
        json.dump({"size": st.st_size, "mtime_ns": st.st_mtime_ns, "used": int(time.time()), "refs": [ref] if ref else []}, f)
    return dst


def cache_stats():
    tot = n = 0
    for d, _, fs in os.walk(cache_root()):
        for f in fs:
            if len(f) == 64:
                try:
                    tot += os.path.getsize(os.path.join(d, f))
                    n += 1
                except OSError:
                    pass
    return {"bytes": tot, "files": n}


def cache_prune(max_bytes=None, keep=()):
    """Retira da cache os ficheiros usados há mais tempo até caber em max_bytes (por omissão cache_gb do PK)."""
    if max_bytes is None:
        max_bytes = int(settings().get("cache_gb", 50)) << 30
    ents = []
    for d, _, fs in os.walk(cache_root()):
        for f in fs:
            if len(f) == 64:
                p = os.path.join(d, f)
                try:
                    with open(p + ".meta") as mf:
                        used = json.load(mf).get("used", 0)
                except (OSError, ValueError):
                    used = 0
                try:
                    ents.append((used, os.path.getsize(p), f))
                except OSError:
                    pass
    tot = sum(e[1] for e in ents)
    removed = 0
    for used, size, sha in sorted(ents):
        if tot <= max_bytes:
            break
        if sha in keep:
            continue
        for p in (_cpath(sha), _cmeta(sha)):
            try:
                os.unlink(p)
            except OSError:
                pass
        tot -= size
        removed += 1
    return {"removed": removed, "bytes": tot}


def _link(src, dst):
    os.makedirs(os.path.dirname(dst) or ".", exist_ok=True)
    if os.path.lexists(dst):
        os.unlink(dst)
    try:
        os.link(src, dst)
    except OSError:
        shutil.copyfile(src, dst)


def _mark_cached(ref):
    """Afinidade do escalonador: regista s3:<bucket/chave> em cache/index.json (como ctx.mark_cached)."""
    p = os.path.join(boot.DATA_DIR, "cache", "index.json")
    try:
        try:
            with open(p) as f:
                idx = json.load(f)
        except (OSError, ValueError):
            idx = {}
        keys = idx.get("keys") if isinstance(idx.get("keys"), dict) else {}
        keys["s3:" + ref.strip("/")] = int(time.time())
        if len(keys) > 500:
            keys = dict(sorted(keys.items(), key=lambda kv: kv[1])[-500:])
        os.makedirs(os.path.dirname(p), exist_ok=True)
        tmp = "%s.%d.tmp" % (p, os.getpid())
        with open(tmp, "w") as f:
            json.dump({"keys": keys}, f)
        os.replace(tmp, p)
    except OSError:
        pass


# ── envio ──
def _upload_state(path, bucket, key):
    h = hashlib.sha256(("%s\0%s\0%s" % (os.path.abspath(path), bucket, key or "")).encode()).hexdigest()[:32]
    d = os.path.join(boot.DATA_DIR, "cache", "uploads")
    os.makedirs(d, mode=0o700, exist_ok=True)
    return os.path.join(d, h + ".json")


def upload(cl, path, bucket, key=None, name=None, ctype=None, progress=None, cancel=None, cache=True):
    """Envia um ficheiro. Devolve {"status": exists|copied|stored, "bucket", "key", "sha256", "size"}."""
    if bucket not in BUCKETS:
        raise StoreError("bucket desconhecido: %s" % bucket)
    part = int(settings().get("part_mb", 64)) << 20
    st = os.stat(path)
    spath = _upload_state(path, bucket, key)
    try:
        with open(spath) as f:
            state = json.load(f)
        if state.get("mtime_ns") != st.st_mtime_ns or state.get("size") != st.st_size:
            state = None
    except (OSError, ValueError):
        state = None
    if state:   # retoma (o ticket assinado pelo PK guarda o envio multipart)
        sha, parts, size, part = state["sha256"], state["part_sha"], state["size"], state["part_size"]
    else:
        sha, parts, size = hash_file(path, part, cancel)
    meta = {"bucket": bucket, "sha256": sha, "size": size, "name": name or os.path.basename(path), "content_type": ctype or ""}
    if key:
        meta["key"] = key
    r = None
    if not (state and state.get("ticket")):
        for _ in range(2):
            r = cl.call("put", part_size=part, part_sha={str(i + 1): p for i, p in enumerate(parts[:200])} if size > part else None, **meta)
            if r.get("status") != "part_size":
                break
            part = int(r["part_size"])   # o PK subiu o tamanho da parte (máx. 10 000 partes)
            sha, parts, size = hash_file(path, part, cancel)
        if r["status"] in ("exists", "copied"):
            if cache:
                cache_add(path, sha, "%s/%s" % (bucket, r["key"]))
            return r
        if r["status"] != "upload":
            raise StoreError("resposta inesperada do PK: %s" % r.get("status"))
        if r["mode"] == "single":
            code, info = _put(r["url"], r["headers"], path, 0, size, cl.verify)
            if code != 200:
                raise StoreError("envio para o MinIO falhou: HTTP %s %s" % (code, _s3_msg(info)))
            if progress:
                progress(size, size)
            d = cl.call("done", ticket=r["ticket"])
            if cache:
                cache_add(path, sha, "%s/%s" % (bucket, d["key"]))
            return d
        state = {"ticket": r["ticket"], "sha256": sha, "size": size, "part_size": r["part_size"], "part_sha": parts,
                 "done": {}, "mtime_ns": st.st_mtime_ns, "key": r["key"]}
        _save_state(spath, state)
    try:
        d = _multipart(cl, path, state, spath, (r or {}).get("urls") or {}, progress, cancel)
    except StoreError as e:
        if r is None and "ticket" in str(e):   # envio retomado com o ticket expirado (> 7 dias): recomeça
            os.unlink(spath)
            return upload(cl, path, bucket, key, name, ctype, progress, cancel, cache)
        raise
    try:
        os.unlink(spath)
    except OSError:
        pass
    if cache:
        cache_add(path, d["sha256"], "%s/%s" % (bucket, d["key"]))
    return d


def _save_state(p, s):
    tmp = p + ".tmp"
    with open(tmp, "w") as f:
        json.dump(s, f)
    os.replace(tmp, p)


def _multipart(cl, path, state, spath, urls, progress, cancel):
    size, psz, shas = state["size"], state["part_size"], state["part_sha"]
    n = len(shas)
    lock = threading.Lock()
    todo = [i for i in range(1, n + 1) if str(i) not in state["done"]]
    sent = [sum(min(psz, size - (int(i) - 1) * psz) for i in state["done"])]
    errors = []

    def want_urls(nums):
        r = cl.call("parts", ticket=state["ticket"], part_sha={str(i): shas[i - 1] for i in nums})
        urls.update(r["urls"])

    def worker():
        while True:
            with lock:
                if not todo or errors:
                    return
                i = todo.pop(0)
                need = [j for j in [i] + todo[:THREADS * 8] if str(j) not in urls][:200]
            try:
                if cancel and cancel():
                    raise Cancelled("cancelado")
                if need:
                    want_urls(need)
                off, ln = (i - 1) * psz, min(psz, size - (i - 1) * psz)
                for a in range(RETRIES):
                    u = urls.get(str(i))
                    code, etag = _put(u["url"], u["headers"], path, off, ln, cl.verify)
                    if code == 200 and etag:
                        break
                    if code == 403:   # URL expirado: pede outro
                        urls.pop(str(i), None)
                        want_urls([i])
                    if code == 400 and ("BadDigest" in etag or "ChecksumMismatch" in etag or "InvalidDigest" in etag):
                        raise StoreError("parte %d: o ficheiro mudou durante o envio (checksum diferente)" % i)
                    time.sleep(min(30, 2 ** a))
                else:
                    raise StoreError("parte %d: HTTP %s %s" % (i, code, _s3_msg(etag)))
                with lock:
                    state["done"][str(i)] = etag.strip('"')
                    _save_state(spath, state)
                    sent[0] += ln
                    if progress:
                        progress(sent[0], size)
            except Exception as e:   # noqa: BLE001 — o primeiro erro pára os outros
                with lock:
                    errors.append(e)
                return

    ts = [threading.Thread(target=worker, daemon=True) for _ in range(min(THREADS, max(1, len(todo))))]
    for t in ts:
        t.start()
    for t in ts:
        t.join()
    if errors:
        raise errors[0]
    parts = [{"n": i, "etag": state["done"][str(i)], "sha": shas[i - 1]} for i in range(1, n + 1)]
    return cl.call("done", ticket=state["ticket"], parts=parts)


# ── leitura ──
def download(cl, dest, bucket=None, key=None, sha256=None, progress=None, cancel=None, cache=True):
    """Lê um objecto para `dest` (verificado). Devolve {"bucket", "key", "sha256", "size", "cached": bool}."""
    g = cl.call("get", bucket=bucket or "", key=key or "", sha256=sha256 or "")
    sha, size = g.get("sha256"), int(g["size"])
    ref = "%s/%s" % (g["bucket"], g["key"])
    if sha and cache and cache_valid(sha):
        _link(_cpath(sha), dest)
        _cache_touch(sha, ref)
        _mark_cached(ref)
        return dict(g, cached=True, url=None)
    tmpdir = os.path.join(boot.DATA_DIR, "cache", "tmp")
    os.makedirs(tmpdir, mode=0o700, exist_ok=True)
    part = os.path.join(tmpdir, hashlib.sha256(ref.encode()).hexdigest()[:32] + ".part")
    h = hashlib.sha256()
    have = 0
    if os.path.exists(part):   # retoma: o que já veio conta para o SHA-256
        with open(part, "rb") as f:
            for b in iter(lambda: f.read(READ), b""):
                h.update(b)
                have += len(b)
        if have > size:
            os.unlink(part)
            h, have = hashlib.sha256(), 0
    url = g["url"]
    for a in range(RETRIES):
        if have >= size:
            break
        try:
            req = urllib.request.Request(url)
            if have:
                req.add_header("Range", "bytes=%d-" % have)
            with urllib.request.urlopen(req, timeout=120, context=_ssl(cl.verify)) as r:
                if have and r.status != 206:   # o servidor ignorou o Range: recomeça
                    h, have = hashlib.sha256(), 0
                    mode = "wb"
                else:
                    mode = "ab"
                with open(part, mode) as f:
                    for b in iter(lambda: r.read(READ), b""):
                        if cancel and cancel():
                            raise Cancelled("cancelado")
                        f.write(b)
                        h.update(b)
                        have += len(b)
                        if progress:
                            progress(have, size)
        except urllib.error.HTTPError as e:
            if e.code == 403:   # URL expirado
                url = cl.call("get", bucket=g["bucket"], key=g["key"])["url"]
            elif e.code == 416 and have >= size:
                break
            elif e.code in (404, 400):
                raise StoreError("%s: HTTP %s" % (ref, e.code))
            time.sleep(min(30, 2 ** a))
        except (urllib.error.URLError, OSError):
            time.sleep(min(30, 2 ** a))
    if have != size:
        raise StoreError("%s: recebidos %d de %d bytes" % (ref, have, size))
    got = h.hexdigest()
    if sha and got != sha:
        os.unlink(part)
        raise StoreError("%s: SHA-256 diferente do registado (%s ≠ %s) — ficheiro descartado" % (ref, got[:12], sha[:12]))
    if cache and int(settings().get("cache_gb", 50)) > 0:
        c = cache_add(part, got, ref, move=True)
        if c:
            _link(c, dest)
            _mark_cached(ref)
            cache_prune(keep=(got,))
            return dict(g, sha256=got, cached=False, url=None)
    os.makedirs(os.path.dirname(dest) or ".", exist_ok=True)
    os.replace(part, dest)
    return dict(g, sha256=got, cached=False, url=None)


def list_objects(cl, bucket, prefix):
    out, tok = [], None
    while True:
        r = cl.call("list", bucket=bucket, prefix=prefix, token=tok or "")
        out += r["objects"]
        tok = r.get("next")
        if not tok or len(out) >= MAX_LIST:
            return out


def split_ref(ref):
    ref = (ref or "").strip().lstrip("/")
    b, _, k = ref.partition("/")
    return (b, k) if b in BUCKETS else (None, None)


def _safe_rel(p):
    parts = [x for x in str(p).replace("\\", "/").split("/") if x not in ("", ".", "..")]
    return "/".join(parts)


# ── tarefas: entradas e resultados ──
def stage_refs(refs, kind):
    """Refs kind s3 nos buckets ai-* com a pasta local relativa à pasta de trabalho (inputs/… ou outputs/…)."""
    out, used = [], set()
    for i, r in enumerate(refs or []):
        if r.get("kind") != "s3" or not split_ref(r.get("ref"))[0]:
            continue
        base = _safe_rel(r.get("name") or "") .replace("/", "_") or str(i + 1)
        n, k = base, 2
        while n in used:
            n, k = "%s_%d" % (base, k), k + 1
        used.add(n)
        out.append(dict(r, path="%s/%s" % (kind, n), index=i))
    return out


def stage_in(job, note, progress, cancel):
    st = job.get("stage") or {}
    wd = job.get("workdir") or job.get("cwd")
    cl = Client(run_id=st.get("run_id"))
    tot = {"files": 0, "bytes": 0, "cached": 0}
    for r in st.get("in") or []:
        b, k = split_ref(r["ref"])
        dst = os.path.join(wd, r["path"])
        os.makedirs(dst, exist_ok=True)
        items = []   # (bucket, key, sha, destino)
        single = None
        if k and not k.endswith("/"):
            try:
                single = cl.call("stat", bucket=b, key=k)
            except StoreError as e:
                if "não existe" not in str(e):
                    raise
        if single and b == "ai-datasets" and k.endswith(".jsonl"):   # manifesto: o próprio + os originais (ai-raw)
            mpath = os.path.join(dst, os.path.basename(k))
            download(cl, mpath, b, k, cancel=cancel)
            with open(mpath, encoding="utf-8") as f:
                for ln, line in enumerate(f, 1):
                    line = line.strip()
                    if not line:
                        continue
                    try:
                        e = json.loads(line)
                    except ValueError:
                        raise StoreError("%s linha %d: JSON inválido" % (k, ln))
                    if not isinstance(e, dict) or not isinstance(e.get("sha256"), str) or len(e["sha256"]) != 64:
                        continue
                    rel = _safe_rel(e.get("path") or e["sha256"])
                    items.append(("ai-raw", None, e["sha256"], os.path.join(dst, "files", rel)))
            tot["files"] += 1
        elif single:
            items.append((b, k, None, os.path.join(dst, os.path.basename(k))))
        else:
            pre = k if (not k or k.endswith("/")) else k + "/"
            for o in list_objects(cl, b, pre):
                rel = _safe_rel(o["key"][len(pre):])
                if rel:
                    items.append((b, o["key"], None, os.path.join(dst, rel)))
            if not items:
                raise StoreError("%s: não existe (nem como prefixo)" % r["ref"])
        t0, last = time.time(), 0
        b0, c0 = tot["bytes"], tot["cached"]
        for j, (ib, ik, isha, idst) in enumerate(items):
            if cancel():
                raise Cancelled("cancelado")
            d = download(cl, idst, ib, ik, isha, cancel=cancel)
            tot["files"] += 1
            tot["bytes"] += int(d["size"])
            tot["cached"] += 1 if d.get("cached") else 0
            if time.time() - last > 2:
                last = time.time()
                progress(None, "a transferir entradas: %d/%d ficheiros (%.1f GB, %d da cache)" % (j + 1, len(items), tot["bytes"] / 1e9, tot["cached"]))
        note("entradas: %s → %s (%d ficheiros, %.1f MB, %d da cache local, %.0f s)" % (r["ref"], r["path"], len(items), (tot["bytes"] - b0) / 1e6, tot["cached"] - c0, time.time() - t0))
    return tot


def stage_out(job, note, progress, cancel):
    st = job.get("stage") or {}
    wd = job.get("workdir") or job.get("cwd")
    cl = Client(run_id=st.get("run_id"))
    out = []
    for r in st.get("out") or []:
        b, k = split_ref(r["ref"])
        k = k.replace("{uuid}", st.get("uuid") or "").replace("{run_id}", st.get("run_id") or "")
        src = os.path.join(wd, r["path"])
        files = []
        for d, dirs, fs in os.walk(src):
            dirs.sort()
            for f in sorted(fs):
                p = os.path.join(d, f)
                if os.path.isfile(p) and not os.path.islink(p):
                    files.append(p)
        for j, p in enumerate(files):
            if cancel():
                raise Cancelled("cancelado")
            rel = os.path.relpath(p, src).replace(os.sep, "/")
            key = (k.rstrip("/") + "/" + rel) if k else rel
            progress(None, "a enviar resultados: %d/%d (%s)" % (j + 1, len(files), rel[:60]))
            d = upload(cl, p, b, key, name=os.path.basename(p), cancel=cancel)
            out.append({"kind": "s3", "ref": "%s/%s" % (d["bucket"], d["key"]), "sha256": d["sha256"], "size": d["size"], "status": d["status"],
                        "output": r.get("name") or str(r["index"] + 1)})
        note("resultados: %s → %s/%s (%d ficheiros: %d enviados, %d já existiam)" % (r["path"], b, k, len(files),
             sum(1 for x in out[-len(files):] if x["status"] == "stored") if files else 0,
             sum(1 for x in out[-len(files):] if x["status"] != "stored") if files else 0))
    return out


# ── dados originais (ai-raw) e manifestos ──
def ingest(cl, paths, dataset=None, version=None, progress=None, cancel=None):
    """Envia ficheiros originais para o ai-raw (chave = SHA-256; duplicados não se enviam) e, com dataset/versão,
    grava ai-datasets/<dataset>/<versão>/manifest.jsonl ({"path", "sha256", "size"} por linha, ordenado)."""
    files = []
    for p in paths:
        if os.path.isdir(p):
            for d, dirs, fs in os.walk(p):
                dirs.sort()
                for f in sorted(fs):
                    fp = os.path.join(d, f)
                    if os.path.isfile(fp) and not os.path.islink(fp) and not f.startswith("."):
                        files.append((fp, os.path.relpath(fp, p).replace(os.sep, "/")))
        elif os.path.isfile(p):
            files.append((p, os.path.basename(p)))
        else:
            raise StoreError("não existe: %s" % p)
    lines, stats = [], {"stored": 0, "exists": 0, "copied": 0, "bytes_sent": 0}
    for i, (fp, rel) in enumerate(files):
        d = upload(cl, fp, "ai-raw", name=rel, cancel=cancel, cache=False)   # não liga (nem torna só de leitura) os ficheiros do utilizador
        stats[d["status"]] = stats.get(d["status"], 0) + 1
        if d["status"] == "stored":
            stats["bytes_sent"] += d["size"]
        lines.append({"path": rel, "sha256": d["sha256"], "size": d["size"]})
        if progress:
            progress(i + 1, len(files), rel, d["status"])
    res = {"files": len(files), "stats": stats}
    if dataset:
        body = "".join(json.dumps(x, ensure_ascii=False, sort_keys=True) + "\n" for x in sorted(lines, key=lambda x: x["path"]))
        fd, tmp = tempfile.mkstemp(suffix=".jsonl")
        try:
            with os.fdopen(fd, "w", encoding="utf-8") as f:
                f.write(body)
            m = upload(cl, tmp, "ai-datasets", "%s/%s/manifest.jsonl" % (dataset, version or "1"), name="manifest.jsonl",
                       ctype="application/x-ndjson", cache=False)
        finally:
            os.unlink(tmp)
        res["manifest"] = m
    return res


# ── saúde (heartbeat) ──
class Health:
    def __init__(self):
        self.last = 0
        self.state = None

    def report(self):
        """Parte lenta do heartbeat: só muda quando o estado muda (o tempo de resposta não entra no digest)."""
        s = settings()
        if not s.get("enabled"):
            return None
        if time.time() - self.last >= HEALTH_EVERY or self.state is None:
            self.last = time.time()
            t0 = time.time()
            try:
                with urllib.request.urlopen(s["health"], timeout=5, context=_ssl(s.get("verify_tls", 1))) as r:
                    ok, err = r.status == 200, "" if r.status == 200 else "HTTP %s" % r.status
            except Exception as e:   # noqa: BLE001
                ok, err = False, str(e)[:200]
            c = cache_stats()
            self.state = {"ok": ok, "error": err, "ms": 0 if ok else int((time.time() - t0) * 1000), "at": int(time.time()) // 3600 * 3600,
                          "cache": {"bytes": c["bytes"] // (100 << 20) * (100 << 20), "files": c["files"], "max": int(s.get("cache_gb", 50)) << 30}}
        return self.state


def selftest():
    import tempfile as _t
    d = _t.mkdtemp()
    try:
        p = os.path.join(d, "f")
        with open(p, "wb") as f:
            f.write(b"a" * (5 << 20) + b"b" * 10)
        sha, parts, n = hash_file(p, 5 << 20)
        assert n == (5 << 20) + 10 and len(parts) == 2 and sha == hashlib.sha256(b"a" * (5 << 20) + b"b" * 10).hexdigest()
        assert parts[1] == base64.b64encode(hashlib.sha256(b"b" * 10).digest()).decode()
        assert hash_file(os.path.join(d, "f"), 64 << 20)[1] == [base64.b64encode(bytes.fromhex(sha)).decode()]
        with open(os.path.join(d, "e"), "wb"):
            pass
        assert len(hash_file(os.path.join(d, "e"), 5 << 20)[1]) == 1
        assert split_ref("ai-raw/sha256/aa") == ("ai-raw", "sha256/aa") and split_ref("outro/x") == (None, None)
        assert _safe_rel("../a/./b//c") == "a/b/c"
        refs = stage_refs([{"kind": "s3", "ref": "ai-raw/x", "name": "img"}, {"kind": "path", "ref": "/x"},
                           {"kind": "s3", "ref": "ai-derived/y/", "name": "img"}, {"kind": "s3", "ref": "bucket/z"}], "inputs")
        assert [r["path"] for r in refs] == ["inputs/img", "inputs/img_2"], refs
    finally:
        shutil.rmtree(d, ignore_errors=True)
