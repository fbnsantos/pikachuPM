# -*- coding: utf-8 -*-
"""Pacotes Python adicionais distribuídos pelo PK (versionados e assinados, como as releases).

O PK envia no heartbeat as ofertas {name, version, manifest, signature} dos pacotes aprovados que este servidor
ainda não tem, e packages_wanted = nomes que devem estar activos. Cada pacote é validado (assinatura Ed25519 com
a chave fixada, produto, requisitos, sha256/tamanho/sintaxe de cada ficheiro), instalado em
packages/<nome>/<versão>/ (rename atómico) e activado pelo symlink packages/<nome>/current. Instalar um pacote
não reinicia o agente: os trabalhos novos usam a versão nova, os que estão a correr continuam com a deles.
Guarda-se a versão actual e a anterior (e qualquer versão usada por um trabalho em curso).
"""
import fcntl
import json
import os
import re
import shutil
import tempfile
from contextlib import contextmanager

import pk_aiimage_agent as boot
import pkagent_tasks
import pkagent_updates as upd

PRODUCT = "pk-aiimage-package"
NAME_RE = re.compile(r"^[a-z][a-z0-9_]{1,39}$")


def pdir(name=None, version=None):
    parts = [boot.PACKAGES_DIR] + [x for x in (name, version) if x]
    return os.path.join(*parts)


def _index_file():
    return os.path.join(boot.PACKAGES_DIR, "index.json")


def load_index():
    try:
        with open(_index_file()) as f:
            d = json.load(f)
        return d if isinstance(d, dict) else {}
    except (OSError, ValueError):
        return {}


@contextmanager
def index_tx():
    os.makedirs(boot.PACKAGES_DIR, mode=0o700, exist_ok=True)
    with open(os.path.join(boot.PACKAGES_DIR, "index.lock"), "a") as lk:
        fcntl.flock(lk, fcntl.LOCK_EX)
        idx = load_index()
        yield idx
        boot.atomic_write(_index_file(), json.dumps(idx, indent=1))


def _event(typ, name, version, detail, frm=None):
    with boot.state_tx() as st:
        boot.add_event(st, typ, version, "%s: %s" % (name, detail), frm)


def active():
    """[(nome, versão, pasta real, manifesto)] dos pacotes activos."""
    out = []
    for name, e in sorted(load_index().items()):
        if not e.get("active") or not e.get("version"):
            continue
        d = os.path.realpath(pdir(name, "current"))
        try:
            with open(os.path.join(d, "manifest.json")) as f:
                m = json.load(f)
        except (OSError, ValueError):
            continue
        out.append((name, e["version"], d, m))
    return out


def report():
    return {n: {"version": e.get("version"), "sha": e.get("sha"), "active": bool(e.get("active")),
                "failed": sorted((e.get("failed") or {}).keys())[-10:]} for n, e in load_index().items()}


def clear_failed():
    with index_tx() as idx:
        for e in idx.values():
            e["failed"] = {}


def _set_current(name, version):
    link = pdir(name, "current")
    tmp = link + ".tmp"
    try:
        os.unlink(tmp)
    except OSError:
        pass
    os.symlink(version, tmp)
    os.replace(tmp, link)


def _prune(name, keep):
    in_use = {os.path.basename(os.path.normpath(j.get("package_dir") or "")) for j in pkagent_tasks.running_jobs()
              if j.get("package") == name}
    try:
        vs = os.listdir(pdir(name))
    except OSError:
        return
    for v in vs:
        if v not in keep | in_use and not v.startswith((".", "current")):
            shutil.rmtree(pdir(name, v), ignore_errors=True)


def install(api, offer, pubkey):
    name, ver = str(offer.get("name", "")), str(offer.get("version", ""))
    if not NAME_RE.match(name):
        raise upd.ReleaseError("nome de pacote inválido")
    try:
        m, sha = upd.verify_signed(offer["manifest"], offer["signature"], pubkey, PRODUCT, upd.PATH_NAME)
    except (KeyError, TypeError):
        raise upd.ReleaseError("oferta mal formada")
    if m.get("name") != name or m.get("version") != ver:
        raise upd.ReleaseError("manifesto não corresponde à oferta")
    upd.check_requirements(m.get("requires") or {}, boot.INSTALL_DIR)
    os.makedirs(pdir(name), mode=0o700, exist_ok=True)
    tmp = tempfile.mkdtemp(prefix=".new-%s-" % ver, dir=pdir(name))
    try:
        upd.fetch_files(m, tmp, lambda f: api.post("agent_package_file", {"name": name, "version": ver, "file": f},
                                                   timeout=300, raw=True))
        with open(os.path.join(tmp, "manifest.json"), "w") as fh:
            fh.write(offer["manifest"])
        with open(os.path.join(tmp, "manifest.sig"), "w") as fh:
            fh.write(offer["signature"])
        upd.atomic_dir(tmp, pdir(name, ver))
        tmp = None
    finally:
        if tmp:
            shutil.rmtree(tmp, ignore_errors=True)
    return m, sha


def sync(api, offers, wanted, pubkey):
    """Instala as ofertas e desactiva os pacotes que o PK já não quer (retirados)."""
    idx = load_index()
    for o in offers[:20]:
        name, ver = str(o.get("name", ""))[:40], str(o.get("version", ""))[:32]
        e = idx.get(name) or {}
        if ver in (e.get("failed") or {}) or (e.get("version") == ver and e.get("active")):
            continue
        try:
            m, sha = install(api, o, pubkey)
        except Exception as ex:   # nunca derruba o agente
            with index_tx() as ix:
                ix.setdefault(name, {}).setdefault("failed", {})[ver] = str(ex)[:200]
            _event("pkgfailed", name, ver, str(ex))
            boot.log("Pacote %s %s rejeitado: %s" % (name, ver, ex))
            continue
        _set_current(name, ver)
        with index_tx() as ix:
            cur = ix.setdefault(name, {})
            prev = cur.get("version") if cur.get("version") != ver else cur.get("previous")
            cur.update(version=ver, sha=sha, previous=prev, active=True)
            cur.setdefault("failed", {}).pop(ver, None)
        _prune(name, {ver, prev})
        _event("pkginstalled", name, ver, "instalado (%d ficheiros)" % len(m["files"]), prev)
        boot.log("Pacote %s %s instalado." % (name, ver))
    if wanted is not None:
        for name, e in list(load_index().items()):
            if e.get("active") and name not in wanted:
                try:
                    os.unlink(pdir(name, "current"))
                except OSError:
                    pass
                with index_tx() as ix:
                    ix[name]["active"] = False
                _event("pkgremoved", name, e.get("version"), "desactivado (retirado no PK)")


def selftest():
    assert NAME_RE.match("imgtools") and not NAME_RE.match("../x")
