# -*- coding: utf-8 -*-
"""Actualizações do agente: releases assinadas (Ed25519), validação, instalação atómica e confirmação de saúde.

Fluxo: o PK oferece {versão, manifesto, assinatura}; valida-se a assinatura com a chave fixada no emparelhamento,
os requisitos, o sha256/tamanho/sintaxe de cada ficheiro e o --selftest da release nova; instala-se em
releases/<v>/ (rename atómico) e o filho sai com 75. O supervisor arranca-a; o 1.º heartbeat com sucesso
confirma-a (confirm_health) e promove o supervisor estável (com os módulos embebidos). Uma actualização normal
espera enquanto houver trabalhos ou processos na GPU; "urgente" instala sem os terminar (não são filhos do agente).
"""
import base64
import hashlib
import json
import os
import platform
import re
import shutil
import subprocess
import sys
import tempfile
import time

import pk_aiimage_agent as boot

# ── Ed25519 (verificação, RFC 8032) — a stdlib não tem; só se usa para validar releases e pacotes ──
_P = 2 ** 255 - 19
_Q = 2 ** 252 + 27742317777372353535851937790883648493
_D = -121665 * pow(121666, _P - 2, _P) % _P
_I = pow(2, (_P - 1) // 4, _P)


def _add(a, b):
    x1, y1, z1, t1 = a
    x2, y2, z2, t2 = b
    A_, B_ = (y1 - x1) * (y2 - x2) % _P, (y1 + x1) * (y2 + x2) % _P
    C_, D_ = 2 * t1 * t2 * _D % _P, 2 * z1 * z2 % _P
    E_, F_, G_, H_ = B_ - A_, D_ - C_, D_ + C_, B_ + A_
    return (E_ * F_ % _P, G_ * H_ % _P, F_ * G_ % _P, E_ * H_ % _P)


def _mul(s, pt):
    q = (0, 1, 1, 0)
    while s > 0:
        if s & 1:
            q = _add(q, pt)
        pt = _add(pt, pt)
        s >>= 1
    return q


def _eq(a, b):
    return (a[0] * b[2] - b[0] * a[2]) % _P == 0 and (a[1] * b[2] - b[1] * a[2]) % _P == 0


def _xrecover(y, sign):
    if y >= _P:
        return None
    x2 = (y * y - 1) * pow(_D * y * y + 1, _P - 2, _P)
    if x2 == 0:
        return None if sign else 0
    x = pow(x2, (_P + 3) // 8, _P)
    if (x * x - x2) % _P != 0:
        x = x * _I % _P
    if (x * x - x2) % _P != 0:
        return None
    if (x & 1) != sign:
        x = _P - x
    return x


def _decompress(s):
    if len(s) != 32:
        return None
    y = int.from_bytes(s, "little")
    sign, y = y >> 255, y & ((1 << 255) - 1)
    x = _xrecover(y, sign)
    return None if x is None else (x, y, 1, x * y % _P)


_GY = 4 * pow(5, _P - 2, _P) % _P
_GX = _xrecover(_GY, 0)
_G = (_GX, _GY, 1, _GX * _GY % _P)


def ed25519_verify(pub, msg, sig):
    if len(pub) != 32 or len(sig) != 64:
        return False
    A = _decompress(pub)
    R = _decompress(sig[:32])
    s = int.from_bytes(sig[32:], "little")
    if A is None or R is None or s >= _Q:
        return False
    h = int.from_bytes(hashlib.sha512(sig[:32] + pub + msg).digest(), "little") % _Q
    return _eq(_mul(s, _G), _add(R, _mul(h, A)))


# ── Validação ────────────────────────────────────────────────────────────
class ReleaseError(Exception):
    pass


FLAT_NAME = r"^[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$"                       # releases (compatível com a 2.0)
PATH_NAME = r"^(?:[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}/){0,4}[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$"   # pacotes


def verify_signed(manifest, signature, pubkey_b64, product, name_re=FLAT_NAME):
    """Assinatura + estrutura de um manifesto (releases e pacotes). Devolve (dict, sha256 do texto)."""
    if not pubkey_b64:
        raise ReleaseError("sem chave pública fixada (re-emparelha o servidor)")
    try:
        pub = base64.b64decode(pubkey_b64)
        sig = base64.b64decode(signature)
        raw = manifest.encode()
    except Exception:
        raise ReleaseError("oferta mal formada")
    if not ed25519_verify(pub, raw, sig):
        raise ReleaseError("assinatura inválida")
    try:
        m = json.loads(raw.decode())
        files = m["files"]
        assert isinstance(files, list) and files and all(
            isinstance(f, dict) and isinstance(f.get("size"), int) and f["size"] >= 0
            and re.match(r"^[0-9a-f]{64}$", str(f.get("sha256", ""))) for f in files)
    except (ValueError, KeyError, AssertionError, TypeError):
        raise ReleaseError("manifesto mal formado")
    if m.get("product") != product:
        raise ReleaseError("manifesto de outro produto")
    names = [str(f.get("name", "")) for f in files]
    if len(set(names)) != len(names) or any(not re.match(name_re, n) or ".." in n.split("/") for n in names):
        raise ReleaseError("lista de ficheiros inválida")
    if not re.match(r"^\d+(\.\d+){1,3}$", str(m.get("version", ""))):
        raise ReleaseError("versão inválida")
    return m, hashlib.sha256(raw).hexdigest()


def verify_offer(offer, pubkey_b64):
    try:
        m, sha = verify_signed(offer["manifest"], offer["signature"], pubkey_b64, boot.PRODUCT)
    except (KeyError, TypeError):
        raise ReleaseError("oferta mal formada")
    if m.get("version") != offer.get("version"):
        raise ReleaseError("manifesto não corresponde à oferta")
    if m.get("entry") not in [f["name"] for f in m["files"]]:
        raise ReleaseError("lista de ficheiros inválida")
    return m, sha


def check_requirements(req, where=None):
    py = req.get("python")
    if py and boot.vtuple(platform.python_version()) < boot.vtuple(py):
        raise ReleaseError("precisa de Python %s (há %s)" % (py, platform.python_version()))
    plat = req.get("platform")
    if plat and not sys.platform.startswith(plat):
        raise ReleaseError("só para %s (isto é %s)" % (plat, sys.platform))
    ag = req.get("agent")
    if ag and boot.vtuple(boot.VERSION) < boot.vtuple(ag):
        raise ReleaseError("precisa do agente %s (há %s)" % (ag, boot.VERSION))
    mb = int(req.get("min_free_mb") or 0)
    if mb:
        where = where or boot.INSTALL_DIR
        os.makedirs(where, exist_ok=True)
        free = shutil.disk_usage(where).free // (1 << 20)
        if free < mb:
            raise ReleaseError("precisa de %d MB livres (há %d)" % (mb, free))
    for cmd in req.get("commands") or []:
        if not shutil.which(cmd):
            raise ReleaseError("falta o comando %s" % cmd)


def fetch_files(m, dst, get):
    """Descarrega e confere cada ficheiro do manifesto para dst (get(nome) → bytes)."""
    for f in m["files"]:
        data = get(f["name"])
        if len(data) != int(f["size"]) or hashlib.sha256(data).hexdigest() != f["sha256"]:
            raise ReleaseError("%s: sha256/tamanho não confere" % f["name"])
        if f["name"].endswith(".py"):
            try:
                compile(data, f["name"], "exec")
            except SyntaxError as e:
                raise ReleaseError("%s: erro de sintaxe (%s)" % (f["name"], e))
        p = os.path.join(dst, f["name"])
        os.makedirs(os.path.dirname(p), mode=0o700, exist_ok=True)
        with open(p, "wb") as fh:
            fh.write(data)
        os.chmod(p, 0o700 if f["name"].endswith(".py") else 0o600)


def atomic_dir(tmp, dst):
    old = None
    if os.path.exists(dst):
        old = dst + ".old-%d" % os.getpid()
        os.rename(dst, old)
    os.rename(tmp, dst)
    if old:
        shutil.rmtree(old, ignore_errors=True)


def install_release(api, offer, pubkey):
    """Valida e instala em releases/<versão>/ (atómico). Não muda a release em uso."""
    m, msha = verify_offer(offer, pubkey)
    check_requirements(m.get("requires") or {})
    v = m["version"]
    os.makedirs(boot.RELEASES_DIR, mode=0o700, exist_ok=True)
    tmp = tempfile.mkdtemp(prefix=".new-%s-" % v, dir=boot.RELEASES_DIR)
    try:
        fetch_files(m, tmp, lambda n: api.post("agent_release_file", {"version": v, "name": n}, timeout=120, raw=True))
        with open(os.path.join(tmp, "manifest.json"), "w") as fh:
            fh.write(offer["manifest"])
        with open(os.path.join(tmp, "manifest.sig"), "w") as fh:
            fh.write(offer["signature"])
        r = subprocess.run([sys.executable, os.path.join(tmp, m["entry"]), "--selftest"], stdout=subprocess.PIPE,
                           stderr=subprocess.STDOUT, universal_newlines=True, timeout=120)
        if r.returncode != 0:
            raise ReleaseError("selftest falhou: " + r.stdout.strip()[-200:])
        atomic_dir(tmp, boot.release_dir(v))
        tmp = None
    finally:
        if tmp:
            shutil.rmtree(tmp, ignore_errors=True)
    return v, msha


def confirm_health():
    """1.º heartbeat com sucesso da release pendente → passa a actual; promove o supervisor estável."""
    st0 = boot.load_state()
    p = st0.get("pending")
    if not p or p.get("version") != boot.VERSION:
        return
    entry = os.path.realpath(boot.__file__)
    r = subprocess.run([sys.executable, entry, "--selftest"], stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                       universal_newlines=True, timeout=120)
    if r.returncode != 0:
        boot.log("Selftest falhou depois de arrancar: %s" % r.stdout.strip()[-200:])
        raise SystemExit(1)   # o supervisor conta a falha e faz rollback
    with boot.state_tx() as st:
        p = st.get("pending")
        if not p or p.get("version") != boot.VERSION:
            return
        if st.get("current") and st["current"] != boot.VERSION:
            st["previous"] = st["current"]
        frm = st.get("current")
        st.update(current=boot.VERSION, current_sha=p.get("sha"), pending=None, deferred=None, crashes=[])
        st["failed"].pop(boot.VERSION, None)
        boot.add_event(st, "healthy", boot.VERSION, "heartbeat e selftest ok", frm)
        boot.prune_releases(st)
    # o supervisor estável passa a ser o desta release, com os módulos embebidos (aplica-se no próximo arranque)
    try:
        boot.write_stable(entry, boot.sibling_files(os.path.dirname(entry)))
    except OSError as e:
        boot.log("Não foi possível actualizar %s: %s" % (boot.stable_path(), e))
    boot.log("Release v%s confirmada (saudável)." % boot.VERSION)


def handle_offer(api, cfg, offer, busy):
    v = offer.get("version")
    st = boot.load_state()
    if not v or v in st["failed"] or (st.get("pending") or {}).get("version") == v:
        return
    if busy["busy"] and not offer.get("urgent"):
        if st.get("deferred") != v:
            with boot.state_tx() as s:
                s["deferred"] = v
                boot.add_event(s, "deferred", v, "%d trabalho(s), %d processo(s) GPU em curso" % (busy["jobs"], busy["gpu_procs"]), boot.VERSION)
            boot.log("Release v%s adiada: há processos em curso." % v)
        return
    boot.log("A instalar a release v%s…" % v)
    try:
        v, msha = install_release(api, offer, cfg.get("release_pubkey"))
    except Exception as e:   # oferta mal formada/inesperada nunca derruba o agente
        with boot.state_tx() as s:
            s["failed"][str(v)[:32]] = str(e)[:200]
            boot.add_event(s, "failed", v, "validação: %s" % e, boot.VERSION)
        boot.log("Release v%s rejeitada: %s" % (v, e))
        return
    with boot.state_tx() as s:
        s["pending"] = {"version": v, "sha": msha, "started": int(time.time()), "tries": 0}
        boot.add_event(s, "installed", v, "validada e instalada; a arrancar", boot.VERSION)
    boot.log("Release v%s instalada — a reiniciar o agente…" % v)
    raise SystemExit(boot.EXIT_RESTART)


def selftest():
    pub = bytes.fromhex("d75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a")
    sig = bytes.fromhex("e5564300c360ac729086e2cc806e828a84877f1eb8e5d974d873e065224901555fb8821590a33bacc61e39701cf9b46bd25bf5f0595bbe24655141438e7a100b")
    assert ed25519_verify(pub, b"", sig), "ed25519 (vector RFC 8032)"
    assert not ed25519_verify(pub, b"x", sig), "ed25519 aceita assinatura errada"
    assert re.match(PATH_NAME, "a/b.py") and not re.match(FLAT_NAME, "a/b.py")
