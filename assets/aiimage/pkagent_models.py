# -*- coding: utf-8 -*-
"""Gestão local de modelos (sem dependências de IA): registo versionado de ficheiros de modelo.

Cada modelo fica em data/models/<nome>/<versão>/ com os ficheiros e um model.json
{name, version, framework, created, notes, files[{name, sha256, size}]}. Os plugins e trabalhos usam
path(nome, versão) para os localizar. O registo é reportado ao PK (só metadados, nunca os ficheiros).
"""
import hashlib
import json
import os
import re
import shutil
import tempfile
import time

import pk_aiimage_agent as boot
import pkagent_storage

NAME_RE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$")


def root():
    return pkagent_storage.area("models")


def _sha(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for b in iter(lambda: f.read(1 << 20), b""):
            h.update(b)
    return h.hexdigest()


def register(name, version, paths, framework="", notes=""):
    """Copia ficheiros para o registo (atómico). Uma versão registada não é substituída."""
    if not NAME_RE.match(name) or not NAME_RE.match(version):
        raise ValueError("nome/versão inválidos (letras, números, _ . -)")
    dst = os.path.join(root(), name, version)
    if os.path.exists(dst):
        raise ValueError("o modelo %s %s já existe" % (name, version))
    os.makedirs(os.path.dirname(dst), mode=0o700, exist_ok=True)
    tmp = tempfile.mkdtemp(prefix=".new-", dir=os.path.dirname(dst))
    try:
        files = []
        for p in paths:
            if not os.path.isfile(p):
                raise ValueError("não é um ficheiro: %s" % p)
            n = os.path.basename(p)
            shutil.copy2(p, os.path.join(tmp, n))
            files.append({"name": n, "sha256": _sha(p), "size": os.path.getsize(p)})
        meta = {"name": name, "version": version, "framework": str(framework)[:40], "notes": str(notes)[:500],
                "created": int(time.time()), "files": files}
        with open(os.path.join(tmp, "model.json"), "w") as f:
            json.dump(meta, f, indent=1)
        os.rename(tmp, dst)
        tmp = None
        return meta
    finally:
        if tmp:
            shutil.rmtree(tmp, ignore_errors=True)


def list_models():
    out = []
    try:
        names = sorted(os.listdir(root()))
    except OSError:
        return out
    for n in names:
        d = os.path.join(root(), n)
        if n.startswith(".") or not os.path.isdir(d):
            continue
        for v in sorted(os.listdir(d), key=boot.vtuple):
            try:
                with open(os.path.join(d, v, "model.json")) as f:
                    out.append(json.load(f))
            except (OSError, ValueError):
                continue
    return out


def path(name, version=None):
    """Pasta de um modelo (a versão mais recente se `version` faltar)."""
    vs = [m for m in list_models() if m["name"] == name and (version is None or m["version"] == version)]
    if not vs:
        raise KeyError("modelo %s %s não registado" % (name, version or ""))
    m = vs[-1]
    return os.path.join(root(), m["name"], m["version"])


def report(limit=50):
    ms = list_models()
    return {"count": len(ms), "items": [{"name": m["name"], "version": m["version"], "framework": m.get("framework", ""),
                                         "size": sum(f.get("size", 0) for f in m.get("files", [])), "created": m.get("created")}
                                        for m in ms[-limit:]]}


def selftest():
    assert NAME_RE.match("yolo-v8.n") and not NAME_RE.match("../x")
