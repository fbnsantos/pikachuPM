# -*- coding: utf-8 -*-
"""Gestão de armazenamento local do agente.

Pastas em ~/.local/share/pk-aiimage/data/: datasets/, models/ (ver pkagent_models), results/ (saída dos
plugins), cache/. Reporta ao PK o espaço livre e a ocupação de cada pasta. A ocupação é calculada no máximo de
10 em 10 min e com limite de ficheiros, para não pesar em pastas grandes. A limpeza automática só apaga
registos antigos de trabalhos terminados — nunca dados, modelos ou resultados.
"""
import os
import shutil
import time

import pk_aiimage_agent as boot
import pkagent_tasks

AREAS = ("datasets", "models", "results", "cache")
SCAN_EVERY = 600
SCAN_MAX_FILES = 200000
_cache = {"at": 0, "areas": {}}
_house = {"at": 0}


def area(name):
    if name not in AREAS:
        raise ValueError("área desconhecida: %s" % name)
    return os.path.join(boot.DATA_DIR, name)


def ensure_dirs():
    for a in AREAS:
        os.makedirs(area(a), mode=0o700, exist_ok=True)


def dir_size(path, limit=SCAN_MAX_FILES):
    """(bytes, ficheiros, completo?) — pára ao fim de `limit` ficheiros."""
    total = files = 0
    for root, _dirs, names in os.walk(path):
        for n in names:
            try:
                total += os.lstat(os.path.join(root, n)).st_size
            except OSError:
                continue
            files += 1
            if files >= limit:
                return total, files, False
    return total, files, True


def usage(force=False):
    if force or time.time() - _cache["at"] > SCAN_EVERY:
        _cache["areas"] = {}
        for a in AREAS:
            b, n, full = dir_size(area(a))
            _cache["areas"][a] = {"bytes": b, "files": n, "complete": full}
        _cache["at"] = time.time()
    return _cache["areas"]


def report():
    try:
        du = shutil.disk_usage(boot.INSTALL_DIR if os.path.isdir(boot.INSTALL_DIR) else boot.HOME)
        # arredondado a 256 MiB: esta parte só vai ao PK quando o digest muda (o valor exacto vai em metrics.disk)
        disk = {"total": du.total, "free": du.free // (256 << 20) * (256 << 20)}
    except OSError:
        disk = None
    return {"disk": disk, "areas": usage(), "scanned_at": int(_cache["at"]), "cached": cached_keys()}


CACHED_MAX_CHARS = 12000


def cached_keys():
    """O que este servidor já tem localmente, para a afinidade do escalonador do PK: dataset:<nome> (pastas em
    datasets/), model:<nome>:<versão> (pkagent_models) e as fontes s3/url/path que os plugins registaram com
    ctx.mark_cached() em cache/index.json (as mais recentes primeiro). Limitado a ~12 000 caracteres."""
    out = []
    try:
        out += ["dataset:" + n for n in sorted(os.listdir(area("datasets"))) if not n.startswith(".") and os.path.isdir(os.path.join(area("datasets"), n))]
    except OSError:
        pass
    try:
        import pkagent_models
        out += ["model:%s:%s" % (m["name"], m["version"]) for m in pkagent_models.list_models()]
    except Exception:   # nunca impedir o relatório por causa de um modelo mal registado
        pass
    try:
        import json
        with open(os.path.join(area("cache"), "index.json")) as f:
            keys = json.load(f).get("keys") or {}
        out += [k for k, _ in sorted(keys.items(), key=lambda kv: -int(kv[1] if isinstance(kv[1], (int, float)) else 0))
                if isinstance(k, str) and k.split(":", 1)[0] in ("s3", "url", "path")]
    except (OSError, ValueError, AttributeError):
        pass
    res, n = [], 0
    for k in out:
        if len(k) > 320 or k in res:
            continue
        n += len(k) + 4
        if n > CACHED_MAX_CHARS:
            break
        res.append(k)
    return res


def housekeeping():
    """Uma vez por hora: apaga registos de trabalhos terminados há > 30 dias além dos 200 mais recentes."""
    if time.time() - _house["at"] < 3600:
        return
    _house["at"] = time.time()
    try:
        n = pkagent_tasks.prune()
        if n:
            boot.log("Limpeza: %d registo(s) antigos de trabalhos removidos." % n)
    except OSError as e:
        boot.log("Limpeza falhou: %s" % e)


def selftest():
    assert dir_size(os.path.dirname(os.path.abspath(__file__)), 5)[1] <= 5
    assert isinstance(cached_keys(), list)
