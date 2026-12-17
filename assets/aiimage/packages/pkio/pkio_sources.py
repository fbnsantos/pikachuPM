# -*- coding: utf-8 -*-
"""Origens de importação do pacote pkio: pasta local do servidor, entradas do MinIO (já transferidas pelo monitor da
tarefa), objectos S3 externos (URLs pré-assinados pelo PK — as credenciais nunca chegam ao agente), arquivos ZIP/TAR
(extraídos com verificação de caminhos, ligações e tamanho) e repositórios Git com Git LFS.

Nunca há comandos livres: o git corre com argumentos fixos, URL https validado, sem hooks nem ajudantes de
credenciais, e só lê. A origem nunca é alterada (a pasta local e o arquivo são só lidos)."""
import hashlib
import json
import os
import re
import shutil
import ssl
import stat
import subprocess
import tarfile
import time
import urllib.error
import urllib.request
import zipfile

GIT_URL = re.compile(r"^https://[A-Za-z0-9.-]+(:\d{1,5})?(/[A-Za-z0-9._~%!$&'()*+,;=:@-]+)+/?$")
GIT_REF = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._/-]{0,199}$")
MAX_ARCHIVE_FILES = 2000000
CHUNK = 1 << 20


class SourceError(RuntimeError):
    pass


def _safe_member(name):
    """Caminho relativo seguro dentro do destino, ou None (absoluto, '..', unidade do Windows)."""
    n = name.replace("\\", "/")
    if n.startswith("/") or re.match(r"^[A-Za-z]:", n):
        return None
    parts = [p for p in n.split("/") if p not in ("", ".")]
    if not parts or any(p == ".." for p in parts):
        return None
    return "/".join(parts)


def extract(archive, dest, max_bytes, probs, cancel=lambda: False):
    """ZIP ou TAR (gz, bz2, xz) → dest. Recusa caminhos fora do destino, ligações, dispositivos e
    expansões acima de max_bytes (bombas de compressão). Devolve o número de ficheiros."""
    os.makedirs(dest, exist_ok=True)
    total, n = 0, 0
    base = os.path.basename(archive)
    if zipfile.is_zipfile(archive):
        with zipfile.ZipFile(archive) as z:
            for zi in z.infolist():
                if cancel():
                    raise SourceError("cancelado")
                if zi.is_dir():
                    continue
                rel = _safe_member(zi.filename)
                mode = (zi.external_attr >> 16) & 0o170000
                if rel is None or mode in (stat.S_IFLNK, stat.S_IFCHR, stat.S_IFBLK, stat.S_IFIFO):
                    probs.append({"severity": "warning", "code": "unsafe_member", "file": base, "msg": "entrada ignorada (caminho fora do arquivo ou ligação): %s" % zi.filename[:200]})
                    continue
                total += zi.file_size
                n += 1
                if total > max_bytes or n > MAX_ARCHIVE_FILES:
                    raise SourceError("o arquivo expande para mais de %d MB ou %d ficheiros (limite)" % (max_bytes >> 20, MAX_ARCHIVE_FILES))
                out = os.path.join(dest, rel)
                os.makedirs(os.path.dirname(out), exist_ok=True)
                with z.open(zi) as src, open(out, "wb") as dst:
                    got = 0
                    while True:
                        b = src.read(CHUNK)
                        if not b:
                            break
                        got += len(b)
                        if got > zi.file_size:   # tamanho declarado falso
                            raise SourceError("%s: conteúdo maior do que o declarado no ZIP" % zi.filename[:200])
                        dst.write(b)
        return n
    if tarfile.is_tarfile(archive):
        with tarfile.open(archive) as t:
            for m in t:
                if cancel():
                    raise SourceError("cancelado")
                if m.isdir():
                    continue
                rel = _safe_member(m.name)
                if rel is None or not m.isfile():
                    probs.append({"severity": "warning", "code": "unsafe_member", "file": base, "msg": "entrada ignorada (caminho fora do arquivo, ligação ou dispositivo): %s" % m.name[:200]})
                    continue
                total += m.size
                n += 1
                if total > max_bytes or n > MAX_ARCHIVE_FILES:
                    raise SourceError("o arquivo expande para mais de %d MB ou %d ficheiros (limite)" % (max_bytes >> 20, MAX_ARCHIVE_FILES))
                out = os.path.join(dest, rel)
                os.makedirs(os.path.dirname(out), exist_ok=True)
                src = t.extractfile(m)
                with src, open(out, "wb") as dst:
                    shutil.copyfileobj(src, dst, CHUNK)
        return n
    raise SourceError("%s não é um ZIP nem um TAR" % base)


def is_archive(path):
    low = path.lower()
    return low.endswith((".zip", ".tar", ".tar.gz", ".tgz", ".tar.bz2", ".tbz2", ".tar.xz", ".txz"))


def download_urls(list_path, dest, max_bytes, probs, progress, cancel=lambda: False, verify=True):
    """Lista do PK [{"key", "url", "size", "etag"?}] (S3 externo, URLs pré-assinados de curta duração) → dest/<key>."""
    with open(list_path, encoding="utf-8") as f:
        spec = json.load(f)
    items = spec.get("objects") or []
    ctx = ssl.create_default_context() if verify and spec.get("verify_tls", True) else ssl._create_unverified_context()
    total = 0
    for i, o in enumerate(items):
        if cancel():
            raise SourceError("cancelado")
        rel = _safe_member(o.get("key") or "")
        if rel is None:
            probs.append({"severity": "warning", "code": "unsafe_member", "file": str(o.get("key"))[:200], "msg": "chave ignorada (caminho inseguro)"})
            continue
        total += int(o.get("size") or 0)
        if total > max_bytes:
            raise SourceError("a origem tem mais de %d MB (limite max_mb)" % (max_bytes >> 20))
        out = os.path.join(dest, rel)
        os.makedirs(os.path.dirname(out), exist_ok=True)
        for attempt in range(4):
            try:
                with urllib.request.urlopen(o["url"], timeout=120, context=ctx) as r, open(out + ".part", "wb") as dst:
                    shutil.copyfileobj(r, dst, CHUNK)
                os.replace(out + ".part", out)
                break
            except (urllib.error.URLError, OSError) as e:
                if attempt == 3:
                    probs.append({"severity": "error", "code": "download_failed", "file": rel, "msg": "não foi possível ler do S3: %s" % str(e)[:200]})
                time.sleep(2 * (attempt + 1))
        progress("a ler do S3: %d/%d" % (i + 1, len(items)))
    return len(items)


def git_clone(url, ref, dest, lfs, probs, log, timeout=3600, _allow_local=False):
    """git clone --depth 1 (https público), sem hooks, sem ajudantes de credenciais e sem perguntas no terminal;
    com Git LFS, git lfs pull. Devolve o commit."""
    if not (GIT_URL.match(url or "") or (_allow_local and (url or "").startswith("file://"))):
        raise SourceError("URL do repositório inválido: só https://servidor/caminho (sem credenciais no URL)")
    if "@" in url.split("/")[2]:
        raise SourceError("não ponhas credenciais no URL do repositório")
    if ref and not GIT_REF.match(ref):
        raise SourceError("ramo/etiqueta inválido")
    git = shutil.which("git")
    if not git:
        raise SourceError("git não está instalado neste servidor (receita de instalação ou apt install git)")
    env = {"PATH": os.environ.get("PATH", "/usr/bin:/bin"), "HOME": dest + ".home", "LANG": "C.UTF-8", "GIT_TERMINAL_PROMPT": "0",
           "GIT_CONFIG_NOSYSTEM": "1", "GIT_LFS_SKIP_SMUDGE": "1", "GIT_ASKPASS": "/bin/true", "SSH_ASKPASS": "/bin/true"}
    os.makedirs(env["HOME"], exist_ok=True)
    safe = ["-c", "core.hooksPath=/dev/null", "-c", "credential.helper=", "-c", "protocol.allow=never", "-c", "protocol.https.allow=always",
            "-c", "core.symlinks=false"] + (["-c", "protocol.file.allow=always"] if _allow_local else [])
    cmd = [git] + safe + ["clone", "--depth", "1", "--no-tags", "--single-branch"] + (["--branch", ref] if ref else []) + ["--", url, dest]
    log("git clone %s%s" % (url, " (%s)" % ref if ref else ""))
    r = subprocess.run(cmd, env=env, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=timeout)
    if r.returncode != 0:
        raise SourceError("git clone falhou: %s" % r.stdout.decode("utf-8", "replace")[-500:])
    commit = subprocess.run([git, "-C", dest, "rev-parse", "HEAD"], env=env, stdout=subprocess.PIPE, timeout=60).stdout.decode().strip()
    pointers = _lfs_pointers(dest)
    if pointers:
        lfs_ok = lfs and subprocess.run([git, "lfs", "version"], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0
        if lfs and lfs_ok:
            log("git lfs pull (%d ficheiros)" % len(pointers))
            r = subprocess.run([git] + safe + ["-C", dest, "lfs", "pull"], env=dict(env, GIT_LFS_SKIP_SMUDGE="0"), stdin=subprocess.DEVNULL,
                               stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=timeout)
            if r.returncode != 0:
                probs.append({"severity": "error", "code": "lfs_failed", "file": url, "msg": "git lfs pull falhou: %s" % r.stdout.decode("utf-8", "replace")[-300:]})
            pointers = _lfs_pointers(dest)
        for p in pointers[:1000]:
            probs.append({"severity": "error", "code": "lfs_pointer", "file": p, "msg": "ficheiro Git LFS não transferido (%s)" % ("git-lfs não instalado" if lfs else "lfs desligado")})
    shutil.rmtree(os.path.join(dest, ".git"), ignore_errors=True)
    shutil.rmtree(env["HOME"], ignore_errors=True)
    return commit


def _lfs_pointers(root):
    out = []
    for d, dirs, fs in os.walk(root):
        if ".git" in dirs:
            dirs.remove(".git")
        for f in fs:
            p = os.path.join(d, f)
            try:
                if os.path.getsize(p) < 300:
                    with open(p, "rb") as fh:
                        if fh.read(40).startswith(b"version https://git-lfs.github.com/spec/"):
                            out.append(os.path.relpath(p, root).replace(os.sep, "/"))
            except OSError:
                continue
    return out


def sha256_file(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for b in iter(lambda: f.read(CHUNK), b""):
            h.update(b)
    return h.hexdigest()
