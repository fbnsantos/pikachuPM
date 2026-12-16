#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
PK AI image agent — liga este servidor/computador ao PK (pikachuPM → Infraestrutura → AI image).

Dois papéis no mesmo ficheiro:
  • supervisor (--run, o que o serviço systemd arranca): escolhe a release a correr, arranca o agente
    como processo filho, verifica a saúde depois de uma actualização e faz rollback automático;
  • agente de comunicação (--agent, filho): heartbeat HTTPS ao PK a cada ~30 s com o estado da máquina,
    recebe releases assinadas e instala-as.
Os processos de treino/inferência são do pk_aiimage_worker.py (vem na mesma release): correm à parte,
não são filhos do agente, e uma actualização normal espera que terminem.

Actualizações (só releases aprovadas no PK, ou em teste neste servidor):
  1. o PK oferece {versão, manifesto, assinatura Ed25519};
  2. o agente valida a assinatura com a chave pública fixada no emparelhamento, os requisitos
     (Python, sistema, disco) e o sha256 + sintaxe de cada ficheiro, e corre --selftest na release nova;
  3. instala em releases/<versão>/ (rename atómico) e marca-a "pendente";
  4. o supervisor arranca a nova; se não fizer um heartbeat com sucesso em 5 min, ou terminar com erro,
     volta à anterior e marca a versão como falhada (não é tentada de novo até "Tentar de novo" no PK).

Uso:
  python3 pk_aiimage_agent.py              emparelha (1.ª vez) e corre em primeiro plano (Ctrl+C para sair)
  python3 pk_aiimage_agent.py --install    emparelha e instala como serviço systemd do utilizador actual
  sudo python3 pk_aiimage_agent.py --install --user ai     serviço de sistema que corre como 'ai'
  python3 pk_aiimage_agent.py --status     mostra a configuração, releases e testa a ligação
  python3 pk_aiimage_agent.py --uninstall  remove o serviço, o token e os ficheiros instalados

Só usa a biblioteca padrão do Python (3.6+).
"""

import argparse
import base64
import fcntl
import getpass
import hashlib
import json
import os
import platform
import pwd
import re
import shutil
import signal
import socket
import ssl
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.request
from contextlib import contextmanager

# Preenchidos pelo PK no instalador (numa release assinada ficam por preencher: a configuração vem do agent.json)
API_URL = "__PK_API_URL__"
PAIR_CODE = "__PK_PAIR_CODE__"
DEVICE_NAME = "__PK_DEVICE__"
RUN_AS = "__PK_RUN_AS__"
RELEASE_PUBKEY = "__PK_PUBKEY__"      # chave pública Ed25519 (base64) das releases; fixada no agent.json

VERSION = "2.0.0"                     # tem de mudar em cada release (o PK recusa versões repetidas)
REQUIRES_PYTHON = "3.6"
REQUIRES_PLATFORM = "linux"
REQUIRES_FREE_MB = 50
PRODUCT = "pk-aiimage-agent"
PROTO = 2

EXIT_REVOKED = 3
EXIT_RESTART = 75                     # filho → supervisor: "release nova instalada, arranca-a"
HEALTH_TIMEOUT = 300                  # s para a release nova fazer um heartbeat com sucesso
MAX_TRIES = 2                         # arranques falhados da release pendente antes do rollback
SERVICE = "pk-aiimage-agent"
SCRIPT_NAME = "pk_aiimage_agent.py"
WORKER_NAME = "pk_aiimage_worker.py"
HOME = CONFIG_DIR = CONFIG_FILE = STATE_FILE = INSTALL_DIR = RELEASES_DIR = CURRENT_LINK = JOBS_DIR = None


def set_home(home, config_dir=None):
    global HOME, CONFIG_DIR, CONFIG_FILE, STATE_FILE, INSTALL_DIR, RELEASES_DIR, CURRENT_LINK, JOBS_DIR
    HOME = home
    CONFIG_DIR = config_dir or os.path.join(home, ".config", "pk-aiimage")
    CONFIG_FILE = os.path.join(CONFIG_DIR, "agent.json")
    STATE_FILE = os.path.join(CONFIG_DIR, "state.json")
    INSTALL_DIR = os.environ.get("PK_AIIMAGE_INSTALL_DIR") or os.path.join(home, ".local", "share", "pk-aiimage")
    RELEASES_DIR = os.path.join(INSTALL_DIR, "releases")
    CURRENT_LINK = os.path.join(INSTALL_DIR, "current")
    JOBS_DIR = os.path.join(INSTALL_DIR, "jobs")


set_home(os.path.expanduser("~"), os.environ.get("PK_AIIMAGE_CONFIG_DIR"))


def log(*a):
    print(time.strftime("%Y-%m-%d %H:%M:%S"), *a, flush=True)


def placeholder(v):
    return not v or "__PK_" in v


def vtuple(v):
    return tuple(int(x) for x in re.findall(r"\d+", str(v or "0")))


def stable_path():
    return os.path.join(INSTALL_DIR, SCRIPT_NAME)


def release_dir(v):
    return os.path.join(RELEASES_DIR, v)


def file_sha(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for b in iter(lambda: f.read(1 << 16), b""):
            h.update(b)
    return h.hexdigest()


def atomic_write(path, data, mode=0o600):
    d = os.path.dirname(path)
    fd, tmp = tempfile.mkstemp(prefix=".tmp-", dir=d)
    try:
        with os.fdopen(fd, "wb") as f:
            f.write(data if isinstance(data, bytes) else data.encode())
            f.flush()
            os.fsync(f.fileno())
        os.chmod(tmp, mode)
        os.replace(tmp, path)
    except BaseException:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        raise


# ── Ed25519 (verificação, RFC 8032) — stdlib não tem; só se usa para validar releases ──
_P = 2 ** 255 - 19
_Q = 2 ** 252 + 27742317777372353535851937790883648493
_D = -121665 * pow(121666, _P - 2, _P) % _P
_I = pow(2, (_P - 1) // 4, _P)


def _add(a, b):
    A = (a[1] - a[0]) * (b[1] - b[0]) % _P
    B = (a[1] + a[0]) * (b[1] + b[0]) % _P
    C = 2 * a[3] * b[3] * _D % _P
    D = 2 * a[2] * b[2] % _P
    E, F, G, H = B - A, D - C, D + C, B + A
    return (E * F % _P, G * H % _P, F * G % _P, E * H % _P)


def _mul(s, pt):
    r = (0, 1, 1, 0)
    while s > 0:
        if s & 1:
            r = _add(r, pt)
        pt = _add(pt, pt)
        s >>= 1
    return r


def _eq(a, b):
    return (a[0] * b[2] - b[0] * a[2]) % _P == 0 and (a[1] * b[2] - b[1] * a[2]) % _P == 0


def _xrecover(y, sign):
    if y >= _P:
        return None
    x2 = (y * y - 1) * pow(_D * y * y + 1, _P - 2, _P) % _P
    if x2 == 0:
        return None if sign else 0
    x = pow(x2, (_P + 3) // 8, _P)
    if (x * x - x2) % _P:
        x = x * _I % _P
    if (x * x - x2) % _P:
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
    A, R = _decompress(pub), _decompress(sig[:32])
    if not A or not R:
        return False
    s = int.from_bytes(sig[32:], "little")
    if s >= _Q:
        return False
    h = int.from_bytes(hashlib.sha512(sig[:32] + pub + msg).digest(), "little") % _Q
    return _eq(_mul(s, _G), _add(R, _mul(h, A)))


# ── Configuração e estado ────────────────────────────────────────────────
def load_config():
    try:
        with open(CONFIG_FILE) as f:
            return json.load(f)
    except (OSError, ValueError):
        return None


def save_config(cfg):
    os.makedirs(CONFIG_DIR, mode=0o700, exist_ok=True)
    os.chmod(CONFIG_DIR, 0o700)
    atomic_write(CONFIG_FILE, json.dumps(cfg, indent=2))


def empty_state():
    return {"current": None, "current_sha": None, "previous": None, "pending": None,
            "failed": {}, "deferred": None, "events": [], "crashes": []}


def load_state():
    try:
        with open(STATE_FILE) as f:
            st = json.load(f)
        for k, v in empty_state().items():
            st.setdefault(k, v)
        return st
    except (OSError, ValueError):
        return empty_state()


@contextmanager
def state_tx():
    """Lê-modifica-grava o state.json com lock (supervisor e agente escrevem os dois)."""
    os.makedirs(CONFIG_DIR, mode=0o700, exist_ok=True)
    with open(os.path.join(CONFIG_DIR, "state.lock"), "a") as lk:
        fcntl.flock(lk, fcntl.LOCK_EX)
        st = load_state()
        yield st
        st["events"] = st["events"][-100:]
        atomic_write(STATE_FILE, json.dumps(st, indent=1))


def add_event(st, typ, version=None, detail="", frm=None):
    st["events"].append({"id": base64.b16encode(os.urandom(8)).decode().lower(), "at": int(time.time()),
                         "type": typ, "version": version, "from": frm, "detail": str(detail)[:250]})


def set_current_link(v):
    tmp = CURRENT_LINK + ".tmp"
    try:
        os.unlink(tmp)
    except OSError:
        pass
    os.symlink(os.path.join("releases", v), tmp)
    os.replace(tmp, CURRENT_LINK)


def prune_releases(st):
    keep = {st.get("current"), st.get("previous"), (st.get("pending") or {}).get("version")}
    try:
        names = os.listdir(RELEASES_DIR)
    except OSError:
        return
    for n in names:
        if n not in keep:
            shutil.rmtree(os.path.join(RELEASES_DIR, n), ignore_errors=True)


def host_info():
    osname = platform.platform()
    try:
        with open("/etc/os-release") as f:
            for line in f:
                if line.startswith("PRETTY_NAME="):
                    osname = line.split("=", 1)[1].strip().strip('"')
                    break
    except OSError:
        pass
    try:
        user = pwd.getpwuid(os.getuid()).pw_name
    except KeyError:
        user = getpass.getuser()
    return {"hostname": socket.gethostname(), "os": osname, "user": user, "version": VERSION, "proto": PROTO}


# ── Métricas e ocupação (baratas: /proc + nvidia-smi) ────────────────────
def _num(x):
    try:
        return float(x)
    except ValueError:
        return None


class Metrics:
    def __init__(self):
        self.prev = None
        self.has_nvsmi = shutil.which("nvidia-smi") is not None

    def cpu_pct(self):
        try:
            with open("/proc/stat") as f:
                v = [int(x) for x in f.readline().split()[1:]]
        except (OSError, ValueError):
            return None
        idle, total = v[3] + (v[4] if len(v) > 4 else 0), sum(v[:8])
        prev, self.prev = self.prev, (total, idle)
        if not prev or total <= prev[0]:
            return None
        return round(100.0 * (1 - (idle - prev[1]) / float(total - prev[0])), 1)

    @staticmethod
    def mem():
        try:
            d = {}
            with open("/proc/meminfo") as f:
                for line in f:
                    k, v = line.split(":", 1)
                    d[k] = int(v.split()[0]) * 1024
            return {"total": d["MemTotal"], "available": d.get("MemAvailable", d.get("MemFree", 0))}
        except (OSError, KeyError, ValueError):
            return None

    @staticmethod
    def disk():
        try:
            u = shutil.disk_usage(HOME or "/")
            return {"path": HOME, "total": u.total, "free": u.free}
        except OSError:
            return None

    def _nvsmi(self, query, kind="gpu"):
        if not self.has_nvsmi:
            return None
        try:
            r = subprocess.run(["nvidia-smi", "--query-%s=%s" % (kind, query), "--format=csv,noheader,nounits"],
                               stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, universal_newlines=True, timeout=10)
        except (OSError, subprocess.SubprocessError):
            return None
        return [[x.strip() for x in line.split(",")] for line in r.stdout.strip().splitlines() if line.strip()]

    def gpus(self):
        rows = self._nvsmi("name,utilization.gpu,memory.used,memory.total,temperature.gpu")
        if rows is None:
            return None
        return [{"name": p[0][:80], "util": _num(p[1]), "mem_used": _num(p[2]), "mem_total": _num(p[3]), "temp": _num(p[4])}
                for p in rows if len(p) >= 5]

    def gpu_procs(self):
        rows = self._nvsmi("pid,process_name,used_memory", "compute-apps")
        return [{"pid": int(p[0]) if p[0].isdigit() else None, "name": os.path.basename(p[1])[:60], "mem": _num(p[2])}
                for p in (rows or []) if len(p) >= 3]

    def collect(self):
        try:
            load = [round(x, 2) for x in os.getloadavg()]
        except OSError:
            load = None
        try:
            with open("/proc/uptime") as f:
                up = int(float(f.read().split()[0]))
        except (OSError, ValueError):
            up = None
        return {"cpu_pct": self.cpu_pct(), "load": load, "cores": os.cpu_count(), "mem": self.mem(),
                "disk": self.disk(), "gpus": self.gpus(), "python": platform.python_version(), "uptime": up}


def pid_alive(pid):
    try:
        os.kill(int(pid), 0)
        return True
    except (OSError, ValueError, TypeError):
        return False


def list_jobs(limit_done=5):
    """Trabalhos lançados pelo pk_aiimage_worker.py (ficheiros em jobs/)."""
    out = []
    try:
        names = sorted(os.listdir(JOBS_DIR))
    except OSError:
        return out
    for n in names:
        if not n.endswith(".json"):
            continue
        try:
            with open(os.path.join(JOBS_DIR, n)) as f:
                j = json.load(f)
        except (OSError, ValueError):
            continue
        if j.get("status") == "running" and not pid_alive(j.get("pid")):
            j["status"] = "lost"
        out.append({k: j.get(k) for k in ("id", "name", "kind", "status", "pid", "started", "ended", "exit_code")})
    running = [j for j in out if j["status"] == "running"]
    done = sorted([j for j in out if j["status"] != "running"], key=lambda j: j.get("ended") or 0)[-limit_done:]
    return running + done


def busy_info(metrics):
    jobs = [j for j in list_jobs(0) if j["status"] == "running"]
    gp = metrics.gpu_procs()
    return {"busy": bool(jobs or gp), "jobs": len(jobs), "gpu_procs": len(gp),
            "gpu_names": sorted({p["name"] for p in gp})[:10]}


# ── HTTP ─────────────────────────────────────────────────────────────────
class Revoked(Exception):
    pass


class Api:
    def __init__(self, url, token=None):
        self.url = url
        self.token = token
        self.ctx = ssl.create_default_context()

    def post(self, action, body, timeout=30, raw=False):
        req = urllib.request.Request(self.url + "?action=" + action, data=json.dumps(body).encode(), method="POST")
        req.add_header("Content-Type", "application/json")
        req.add_header("User-Agent", "pk-aiimage-agent/" + VERSION)
        if self.token:
            req.add_header("Authorization", "Bearer " + self.token)
            req.add_header("X-PK-Agent-Token", self.token)
        try:
            with urllib.request.urlopen(req, timeout=timeout, context=self.ctx) as r:
                data = r.read()
                return data if raw else json.loads(data.decode() or "{}")
        except urllib.error.HTTPError as e:
            try:
                msg = json.loads(e.read().decode()).get("error", "")
            except Exception:
                msg = ""
            if e.code == 401 and self.token:
                raise Revoked(msg or "token inválido")
            raise RuntimeError("HTTP %s %s" % (e.code, msg))


def pair():
    if placeholder(API_URL) or placeholder(PAIR_CODE):
        sys.exit("Este ficheiro é o modelo. Descarrega o instalador a partir do PK (Infraestrutura → AI image).")
    if API_URL.startswith("http://"):
        log("AVISO: o PK está a ser acedido por HTTP sem TLS.")
    log("A emparelhar com o PK (%s)…" % DEVICE_NAME)
    try:
        r = Api(API_URL).post("pair", dict(code=PAIR_CODE, **host_info()))
    except RuntimeError as e:
        sys.exit("Falhou o emparelhamento: %s" % e)
    cfg = {"api_url": API_URL, "token": r["token"], "server_id": r["server_id"], "name": r.get("name", DEVICE_NAME),
           "pair_code_used": PAIR_CODE}
    pub = r.get("release_pubkey") or ("" if placeholder(RELEASE_PUBKEY) else RELEASE_PUBKEY)
    if pub:
        cfg["release_pubkey"] = pub
    save_config(cfg)
    log("Emparelhado como \"%s\". Token guardado em %s" % (cfg["name"], CONFIG_FILE))
    return cfg


def ensure_paired():
    cfg = load_config()
    if cfg and cfg.get("token"):
        if not placeholder(PAIR_CODE) and cfg.get("pair_code_used") != PAIR_CODE:
            try:
                return pair()
            except SystemExit:
                log("Código deste instalador já usado; mantém-se o token existente.")
        return cfg
    return pair()


# ── Validação e instalação de uma release ────────────────────────────────
class ReleaseError(Exception):
    pass


def check_requirements(req):
    py = req.get("python")
    if py and vtuple(platform.python_version()) < vtuple(py):
        raise ReleaseError("precisa de Python %s (há %s)" % (py, platform.python_version()))
    plat = req.get("platform")
    if plat and not sys.platform.startswith(plat):
        raise ReleaseError("só para %s (isto é %s)" % (plat, sys.platform))
    mb = int(req.get("min_free_mb") or 0)
    if mb:
        os.makedirs(INSTALL_DIR, exist_ok=True)
        free = shutil.disk_usage(INSTALL_DIR).free // (1 << 20)
        if free < mb:
            raise ReleaseError("precisa de %d MB livres (há %d)" % (mb, free))
    for cmd in req.get("commands") or []:
        if not shutil.which(cmd):
            raise ReleaseError("falta o comando %s" % cmd)


def verify_offer(offer, pubkey_b64):
    if not pubkey_b64:
        raise ReleaseError("sem chave pública fixada (re-emparelha o servidor)")
    try:
        pub = base64.b64decode(pubkey_b64)
        sig = base64.b64decode(offer["signature"])
        raw = offer["manifest"].encode()
    except Exception:
        raise ReleaseError("oferta mal formada")
    if not ed25519_verify(pub, raw, sig):
        raise ReleaseError("assinatura inválida")
    try:
        m = json.loads(raw.decode())
        files = m["files"]
        assert isinstance(files, list) and files and all(isinstance(f, dict) and isinstance(f.get("size"), int)
                                                         and re.match(r"^[0-9a-f]{64}$", str(f.get("sha256", ""))) for f in files)
    except (ValueError, KeyError, AssertionError, TypeError):
        raise ReleaseError("manifesto mal formado")
    if m.get("product") != PRODUCT or m.get("version") != offer.get("version"):
        raise ReleaseError("manifesto não corresponde à oferta")
    names = [f.get("name", "") for f in m.get("files", [])]
    if m.get("entry") not in names or any(not re.match(r"^[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$", n) for n in names):
        raise ReleaseError("lista de ficheiros inválida")
    if not re.match(r"^\d+(\.\d+){1,3}$", m["version"]):
        raise ReleaseError("versão inválida")
    return m, hashlib.sha256(raw).hexdigest()


def install_release(api, offer, pubkey):
    """Valida e instala em releases/<versão>/ (atómico). Não muda a release em uso."""
    m, msha = verify_offer(offer, pubkey)
    check_requirements(m.get("requires") or {})
    v = m["version"]
    os.makedirs(RELEASES_DIR, mode=0o700, exist_ok=True)
    tmp = tempfile.mkdtemp(prefix=".new-%s-" % v, dir=RELEASES_DIR)
    try:
        for f in m["files"]:
            data = api.post("agent_release_file", {"version": v, "name": f["name"]}, timeout=120, raw=True)
            if len(data) != int(f["size"]) or hashlib.sha256(data).hexdigest() != f["sha256"]:
                raise ReleaseError("%s: sha256/tamanho não confere" % f["name"])
            if f["name"].endswith(".py"):
                try:
                    compile(data, f["name"], "exec")
                except SyntaxError as e:
                    raise ReleaseError("%s: erro de sintaxe (%s)" % (f["name"], e))
            p = os.path.join(tmp, f["name"])
            with open(p, "wb") as fh:
                fh.write(data)
            os.chmod(p, 0o700 if f["name"].endswith(".py") else 0o600)
        with open(os.path.join(tmp, "manifest.json"), "w") as fh:
            fh.write(offer["manifest"])
        with open(os.path.join(tmp, "manifest.sig"), "w") as fh:
            fh.write(offer["signature"])
        r = subprocess.run([sys.executable, os.path.join(tmp, m["entry"]), "--selftest"], stdout=subprocess.PIPE,
                           stderr=subprocess.STDOUT, universal_newlines=True, timeout=120)
        if r.returncode != 0:
            raise ReleaseError("selftest falhou: " + r.stdout.strip()[-200:])
        dst = release_dir(v)
        old = None
        if os.path.exists(dst):
            old = dst + ".old-%d" % os.getpid()
            os.rename(dst, old)
        os.rename(tmp, dst)
        tmp = None
        if old:
            shutil.rmtree(old, ignore_errors=True)
    finally:
        if tmp:
            shutil.rmtree(tmp, ignore_errors=True)
    return v, msha


def selftest():
    """Verificações rápidas antes de se instalar/promover esta release (sem efeitos)."""
    pub = bytes.fromhex("d75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a")
    sig = bytes.fromhex("e5564300c360ac729086e2cc806e828a84877f1eb8e5d974d873e065224901555fb8821590a33bacc61e39701cf9b46bd25bf5f0595bbe24655141438e7a100b")
    assert ed25519_verify(pub, b"", sig), "ed25519 (vector RFC 8032)"
    assert not ed25519_verify(pub, b"x", sig), "ed25519 aceita assinatura errada"
    assert vtuple("2.10.0") > vtuple("2.9.1")
    Metrics().collect()
    load_state()
    here = os.path.dirname(os.path.realpath(__file__))
    w = os.path.join(here, WORKER_NAME)
    if os.path.exists(w):
        with open(w, "rb") as f:
            compile(f.read(), w, "exec")
    print("selftest ok v%s" % VERSION)


# ── Agente de comunicação (processo filho) ───────────────────────────────
class Agent:
    def __init__(self, cfg):
        self.cfg = cfg
        self.api = Api(cfg["api_url"], cfg["token"])
        self.metrics = Metrics()
        self.stop = threading.Event()

    def confirm_health(self):
        """1.º heartbeat com sucesso da release pendente → passa a actual; promove o supervisor."""
        st0 = load_state()
        p = st0.get("pending")
        if not p or p.get("version") != VERSION:
            return
        here = os.path.realpath(__file__)
        r = subprocess.run([sys.executable, here, "--selftest"], stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                           universal_newlines=True, timeout=120)
        if r.returncode != 0:
            log("Selftest falhou depois de arrancar: %s" % r.stdout.strip()[-200:])
            sys.exit(1)   # o supervisor conta a falha e faz rollback
        with state_tx() as st:
            p = st.get("pending")
            if not p or p.get("version") != VERSION:
                return
            if st.get("current") and st["current"] != VERSION:
                st["previous"] = st["current"]
            frm = st.get("current")
            st.update(current=VERSION, current_sha=p.get("sha"), pending=None, deferred=None, crashes=[])
            st["failed"].pop(VERSION, None)
            add_event(st, "healthy", VERSION, "heartbeat e selftest ok", frm)
            prune_releases(st)
        # o supervisor estável passa a ser o desta release (aplica-se no próximo arranque dele)
        try:
            with open(here, "rb") as f:
                atomic_write(stable_path(), f.read(), 0o700)
        except OSError as e:
            log("Não foi possível actualizar %s: %s" % (stable_path(), e))
        log("Release v%s confirmada (saudável)." % VERSION)

    def handle_offer(self, offer, busy):
        v = offer.get("version")
        st = load_state()
        if not v or v in st["failed"] or (st.get("pending") or {}).get("version") == v:
            return
        if busy["busy"] and not offer.get("urgent"):
            if st.get("deferred") != v:
                with state_tx() as s:
                    s["deferred"] = v
                    add_event(s, "deferred", v, "%d trabalho(s), %d processo(s) GPU em curso" % (busy["jobs"], busy["gpu_procs"]), VERSION)
                log("Release v%s adiada: há processos em curso." % v)
            return
        log("A instalar a release v%s…" % v)
        try:
            v, msha = install_release(self.api, offer, self.cfg.get("release_pubkey"))
        except Exception as e:   # oferta mal formada/inesperada nunca derruba o agente (contaria como crash → rollback)
            with state_tx() as s:
                s["failed"][v] = str(e)[:200]
                add_event(s, "failed", v, "validação: %s" % e, VERSION)
            log("Release v%s rejeitada: %s" % (v, e))
            return
        with state_tx() as s:
            s["pending"] = {"version": v, "sha": msha, "started": int(time.time()), "tries": 0}
            add_event(s, "installed", v, "validada e instalada; a arrancar", VERSION)
        log("Release v%s instalada — a reiniciar o agente…" % v)
        sys.exit(EXIT_RESTART)

    def run(self):
        log("Agente v%s ligado a %s" % (VERSION, self.api.url))
        self.metrics.cpu_pct()
        interval, backoff = 5, 5
        while not self.stop.wait(interval):
            st = load_state()
            busy = busy_info(self.metrics)
            events = st["events"][-50:]
            body = dict(host_info(), metrics=self.metrics.collect(), busy=busy, jobs=list_jobs(),
                        release={"current": st.get("current"), "current_sha": st.get("current_sha"),
                                 "previous": st.get("previous"), "pending": (st.get("pending") or {}).get("version"),
                                 "failed": sorted(st["failed"].keys()), "deferred": st.get("deferred")},
                        events=events)
            try:
                r = self.api.post("agent_poll", body)
                backoff = 5
                interval = max(10, min(300, int(r.get("interval") or 30)))
                ack = set(r.get("ack_events") or [])
                cf = r.get("clear_failed")
                if ack or cf:
                    with state_tx() as s:
                        s["events"] = [e for e in s["events"] if e["id"] not in ack]
                        if cf:
                            s["failed"].pop(cf, None)
                            if s.get("deferred") == cf:
                                s["deferred"] = None
                self.confirm_health()
                if r.get("release"):
                    self.handle_offer(r["release"], busy)
            except Revoked as e:
                log("Acesso revogado pelo PK (%s). Emparelha de novo para voltar a ligar." % e)
                sys.exit(EXIT_REVOKED)
            except (RuntimeError, OSError, ValueError) as e:
                log("Sem ligação ao PK (%s). Nova tentativa em %ss…" % (e, backoff))
                interval, backoff = backoff, min(backoff * 2, 120)
            except Exception as e:   # resposta inesperada: regista e continua (não conta como crash)
                log("Erro inesperado no heartbeat (%s: %s)" % (type(e).__name__, e))
                interval, backoff = backoff, min(backoff * 2, 120)
            if (load_state().get("pending") or {}).get("version") == VERSION:
                interval = min(interval, 10)   # à espera de confirmar a saúde


# ── Supervisor (--run) ───────────────────────────────────────────────────
def adopt_self():
    """1.º arranque desta versão (instalador ou migração do agente 1.x): regista-se como release actual.
    Não é assinada (veio pelo canal autenticado); o PK reenvia-a assinada no 1.º heartbeat."""
    here = os.path.realpath(__file__)
    os.makedirs(RELEASES_DIR, mode=0o700, exist_ok=True)
    dst = release_dir(VERSION)
    tmp = tempfile.mkdtemp(prefix=".adopt-", dir=RELEASES_DIR)
    shutil.copy2(here, os.path.join(tmp, SCRIPT_NAME))
    w = os.path.join(os.path.dirname(here), WORKER_NAME)
    if os.path.exists(w):
        shutil.copy2(w, os.path.join(tmp, WORKER_NAME))
    if os.path.exists(dst):
        shutil.rmtree(dst, ignore_errors=True)
    os.rename(tmp, dst)
    if os.path.realpath(stable_path()) != here:
        with open(here, "rb") as f:
            atomic_write(stable_path(), f.read(), 0o700)
    cfg = load_config() or {}
    if not cfg.get("release_pubkey") and not placeholder(RELEASE_PUBKEY):
        cfg["release_pubkey"] = RELEASE_PUBKEY
        save_config(cfg)
    with state_tx() as st:
        frm = st.get("current")
        st.update(current=VERSION, current_sha=None, pending=None)
        add_event(st, "adopted", VERSION, "agente instalado/migrado (sem assinatura; o PK envia a release assinada)", frm)
    set_current_link(VERSION)


def rollback(reason):
    with state_tx() as st:
        p = st.get("pending")
        if p:
            bad = p["version"]
            st["pending"] = None
        else:
            bad = st.get("current")
            if not st.get("previous"):
                add_event(st, "crash", bad, reason + " (sem versão anterior para voltar)")
                return
            st["current"], st["previous"], st["current_sha"] = st["previous"], None, None
        st["failed"][bad] = reason[:200]
        st["crashes"] = []
        add_event(st, "rollback", st.get("current"), reason, bad)
        cur = st.get("current")
    log("ROLLBACK de v%s → v%s: %s" % (bad, cur, reason))


class Supervisor:
    def __init__(self):
        self.child = None
        self.stopping = False
        try:
            self.self_sha = file_sha(os.path.realpath(__file__))
        except OSError:
            self.self_sha = None

    def on_term(self, *_):
        self.stopping = True
        if self.child and self.child.poll() is None:
            self.child.terminate()

    def maybe_reexec(self):
        """Se o supervisor estável foi promovido por uma release nova, reinicia-se com ele (mesmo PID)."""
        sp = stable_path()
        if os.path.realpath(__file__) != os.path.realpath(sp):
            return
        try:
            if file_sha(sp) != self.self_sha:
                log("Supervisor actualizado — a reiniciar o supervisor…")
                os.execv(sys.executable, [sys.executable, sp, "--run"])
        except OSError:
            pass

    def run(self):
        signal.signal(signal.SIGTERM, self.on_term)
        signal.signal(signal.SIGINT, self.on_term)
        st = load_state()
        if not st.get("current") or not os.path.exists(os.path.join(release_dir(st["current"]), SCRIPT_NAME)):
            adopt_self()
        backoff = 5
        while not self.stopping:
            st = load_state()
            p = st.get("pending")
            ver = p["version"] if p else st["current"]
            entry = os.path.join(release_dir(ver), SCRIPT_NAME)
            if not os.path.exists(entry):
                if p:
                    rollback("ficheiros da release em falta")
                    continue
                adopt_self()
                continue
            if p:
                tries = 0
                with state_tx() as s:
                    if s.get("pending"):
                        s["pending"]["tries"] = s["pending"].get("tries", 0) + 1
                        tries = s["pending"]["tries"]
                if tries > MAX_TRIES:
                    rollback("a release nova não arrancou (%d tentativas)" % MAX_TRIES)
                    continue
                log("A arrancar a release nova v%s (verificação de saúde, tentativa %d)…" % (ver, tries))
            set_current_link(ver)
            started = time.time()
            self.child = subprocess.Popen([sys.executable, entry, "--agent"])
            rc = None
            while rc is None:
                try:
                    rc = self.child.wait(timeout=2)
                except subprocess.TimeoutExpired:
                    if p and time.time() - started > HEALTH_TIMEOUT and \
                            (load_state().get("pending") or {}).get("version") == ver:
                        log("Release v%s sem confirmação de saúde em %d s — a parar." % (ver, HEALTH_TIMEOUT))
                        self.child.terminate()
                        try:
                            self.child.wait(timeout=15)
                        except subprocess.TimeoutExpired:
                            self.child.kill()
                        rollback("sem heartbeat com sucesso em %d s" % HEALTH_TIMEOUT)
                        rc = "rolled"
            if self.stopping:
                break
            if rc == "rolled":
                continue
            if rc == EXIT_REVOKED:
                sys.exit(EXIT_REVOKED)
            if rc == EXIT_RESTART or rc == 0:
                backoff = 5
                self.maybe_reexec()
                continue
            # terminou com erro
            st = load_state()
            if (st.get("pending") or {}).get("version") == ver:
                log("Release nova v%s terminou com código %s." % (ver, rc))
                if (st["pending"].get("tries") or 0) >= MAX_TRIES:
                    rollback("a release nova terminou com código %s" % rc)
                continue
            now = time.time()
            with state_tx() as s:
                s["crashes"] = [t for t in s.get("crashes", []) if now - t < 600] + [now]
                n = len(s["crashes"])
            if n >= 3 and st.get("previous"):
                rollback("v%s terminou %d vezes em 10 min (código %s)" % (ver, n, rc))
                continue
            log("Agente terminou com código %s; a reiniciar em %ss…" % (rc, backoff))
            time.sleep(backoff)
            backoff = min(backoff * 2, 120)
        log("Supervisor terminado.")


# ── Instalação (systemd) ─────────────────────────────────────────────────
def is_root():
    return os.geteuid() == 0


def current_user():
    try:
        return pwd.getpwuid(os.getuid()).pw_name
    except KeyError:
        return getpass.getuser()


SYSTEM_UNIT = "/etc/systemd/system/%s.service" % SERVICE


def user_unit():
    return os.path.join(HOME, ".config", "systemd", "user", "%s.service" % SERVICE)


def systemctl(system, *args):
    return subprocess.run(["systemctl"] + ([] if system else ["--user"]) + list(args),
                          stdout=subprocess.PIPE, stderr=subprocess.STDOUT, universal_newlines=True)


def makedirs_owned(path, pw, mode=0o700):
    missing, p = [], path
    while not os.path.isdir(p):
        missing.append(p)
        p = os.path.dirname(p)
    for d in reversed(missing):
        os.mkdir(d, mode if d == path else 0o755)
        if pw:
            os.chown(d, pw.pw_uid, pw.pw_gid)


def chown_tree(path, pw):
    for root, dirs, files in os.walk(path):
        for n in [root] + [os.path.join(root, x) for x in dirs + files]:
            os.lchown(n, pw.pw_uid, pw.pw_gid)


def target_pw(user, create=False):
    try:
        return pwd.getpwnam(user)
    except KeyError:
        if not create:
            sys.exit("O utilizador '%s' não existe. Cria-o (sudo useradd -m %s) ou acrescenta --create-user." % (user, user))
        r = subprocess.run(["useradd", "-m", "-s", "/bin/bash", user], stdout=subprocess.PIPE,
                           stderr=subprocess.STDOUT, universal_newlines=True)
        if r.returncode != 0:
            sys.exit("Não foi possível criar o utilizador '%s': %s" % (user, r.stdout.strip()))
        return pwd.getpwnam(user)


def grp_name(gid):
    try:
        import grp
        return grp.getgrgid(gid).gr_name
    except (ImportError, KeyError):
        return str(gid)


def install(user=None, create_user=False):
    me = current_user()
    user = user or (None if placeholder(RUN_AS) else RUN_AS)
    system = is_root()
    if not user and system:
        user = os.environ.get("SUDO_USER") or "root"
    user = user or me
    if user != me and not system:
        sys.exit("Para instalar para o utilizador '%s' usa sudo:\n  sudo %s %s --install --user %s"
                 % (user, sys.executable, os.path.abspath(__file__), user))
    pw = target_pw(user, create_user) if system else None
    if pw:
        set_home(pw.pw_dir)
        makedirs_owned(CONFIG_DIR, pw)
        makedirs_owned(INSTALL_DIR, pw)
    cfg = ensure_paired()
    os.makedirs(INSTALL_DIR, mode=0o700, exist_ok=True)
    target = stable_path()
    if os.path.realpath(__file__) != os.path.realpath(target):
        shutil.copy2(os.path.realpath(__file__), target)
    os.chmod(target, 0o700)
    if pw:
        chown_tree(CONFIG_DIR, pw)
        chown_tree(INSTALL_DIR, pw)
    print("Agente instalado para '%s' em %s (servidor \"%s\")" % (user, target, cfg.get("name")))

    if not shutil.which("systemctl"):
        print("\nsystemd não encontrado. Para arrancar com a máquina, adiciona ao crontab (%s):"
              % ("sudo crontab -u %s -e" % user if system else "crontab -e"))
        print("  @reboot %s %s --run >> %s/agent.log 2>&1" % (sys.executable, target, CONFIG_DIR))
        return
    common = "ExecStart=%s %s --run\nRestart=always\nRestartSec=10\nRestartPreventExitStatus=%d\n" % (sys.executable, target, EXIT_REVOKED)
    if system:
        unit = ("[Unit]\nDescription=PK AI image agent (%s)\nAfter=network-online.target\nWants=network-online.target\n\n"
                "[Service]\nUser=%s\nGroup=%s\nWorkingDirectory=%s\nEnvironment=HOME=%s\n%s\n[Install]\nWantedBy=multi-user.target\n"
                % (user, user, grp_name(pw.pw_gid), pw.pw_dir, pw.pw_dir, common))
        up = SYSTEM_UNIT
    else:
        unit = ("[Unit]\nDescription=PK AI image agent\nAfter=network-online.target\nWants=network-online.target\n\n"
                "[Service]\n%s\n[Install]\nWantedBy=default.target\n" % common)
        up = user_unit()
        os.makedirs(os.path.dirname(up), exist_ok=True)
    with open(up, "w") as f:
        f.write(unit)
    systemctl(system, "daemon-reload")
    systemctl(system, "enable", SERVICE)
    systemctl(system, "restart", SERVICE)
    if systemctl(system, "is-active", SERVICE).stdout.strip() not in ("active", "activating"):
        sys.exit("Não foi possível arrancar o serviço. Corre em primeiro plano: %s %s --run" % (sys.executable, target))
    print("\n✔ Serviço '%s' a correr como '%s'." % (SERVICE, user))
    worker = os.path.join(CURRENT_LINK, WORKER_NAME)
    print("Treino/inferência acompanhados pelo PK (não são interrompidos por actualizações):")
    print("  python3 %s run --name NOME -- comando …" % worker)
    if system:
        print("Ver logs:  sudo journalctl -u %s -f" % SERVICE)
        print("Remover:   sudo %s %s --uninstall --user %s" % (sys.executable, target, user))
    else:
        linger = subprocess.run(["loginctl", "show-user", user, "-p", "Linger"], stdout=subprocess.PIPE,
                                stderr=subprocess.DEVNULL, universal_newlines=True)
        if "Linger=yes" not in (linger.stdout or ""):
            print("Para o agente correr sem sessão iniciada (após reboot): sudo loginctl enable-linger %s" % user)
        print("Ver logs:  journalctl --user -u %s -f" % SERVICE)
        print("Remover:   %s %s --uninstall" % (sys.executable, target))


def uninstall(user=None):
    system = is_root()
    if system:
        user = user or (None if placeholder(RUN_AS) else RUN_AS) or os.environ.get("SUDO_USER") or "root"
        try:
            set_home(pwd.getpwnam(user).pw_dir)
        except KeyError:
            pass
        if shutil.which("systemctl") and os.path.exists(SYSTEM_UNIT):
            systemctl(True, "disable", "--now", SERVICE)
            os.remove(SYSTEM_UNIT)
            systemctl(True, "daemon-reload")
            print("Serviço de sistema removido.")
    elif shutil.which("systemctl") and os.path.exists(user_unit()):
        systemctl(False, "disable", "--now", SERVICE)
        os.remove(user_unit())
        systemctl(False, "daemon-reload")
        print("Serviço do utilizador removido.")
    for f in (CONFIG_FILE, STATE_FILE):
        if os.path.exists(f):
            os.remove(f)
            print("Removido", f)
    for d in (RELEASES_DIR,):
        shutil.rmtree(d, ignore_errors=True)
    for f in (stable_path(), CURRENT_LINK):
        try:
            os.remove(f)
        except OSError:
            pass
    print("Feito (a pasta %s fica com os registos dos trabalhos). No PK podes remover este servidor." % JOBS_DIR)


def status():
    cfg = load_config()
    if not cfg:
        print("Não emparelhado (sem %s)." % CONFIG_FILE)
        return
    st = load_state()
    print("Agente:    v%s" % VERSION)
    print("Release:   actual %s · anterior %s · pendente %s" % (st.get("current"), st.get("previous"),
                                                                 (st.get("pending") or {}).get("version")))
    if st["failed"]:
        print("Falhadas:  " + "; ".join("%s (%s)" % kv for kv in st["failed"].items()))
    print("Assinatura: %s" % ("chave fixada" if cfg.get("release_pubkey") else "SEM chave (re-emparelha)"))
    print("PK:        %s" % cfg.get("api_url"))
    print("Servidor:  %s (id %s)" % (cfg.get("name"), cfg.get("server_id")))
    jobs = [j for j in list_jobs(0) if j["status"] == "running"]
    print("Trabalhos: %d em curso" % len(jobs))
    try:
        Api(cfg["api_url"], cfg["token"]).post("agent_poll", dict(host_info(), status_only=1))
        print("Ligação:   OK")
    except Revoked as e:
        print("Ligação:   token revogado (%s)" % e)
    except Exception as e:
        print("Ligação:   falhou (%s)" % e)


def main():
    if os.name != "posix":
        sys.exit("O agente funciona em Linux (e macOS, com menos métricas).")
    ap = argparse.ArgumentParser(description="PK AI image agent v" + VERSION)
    g = ap.add_mutually_exclusive_group()
    g.add_argument("--install", action="store_true", help="emparelhar e instalar como serviço systemd")
    g.add_argument("--uninstall", action="store_true", help="remover serviço e token")
    g.add_argument("--status", action="store_true", help="mostrar estado")
    g.add_argument("--run", action="store_true", help="supervisor com a configuração existente (usado pelo serviço)")
    g.add_argument("--agent", action="store_true", help=argparse.SUPPRESS)
    g.add_argument("--selftest", action="store_true", help=argparse.SUPPRESS)
    ap.add_argument("--user", metavar="NOME", help="(com sudo) utilizador Linux com que o serviço corre")
    ap.add_argument("--create-user", action="store_true", help="criar o utilizador de --user se não existir")
    ap.add_argument("--version", action="version", version="pk-aiimage-agent " + VERSION)
    a = ap.parse_args()
    if a.selftest:
        try:
            selftest()
        except Exception as e:
            print("selftest: %s" % e)
            sys.exit(1)
        return
    if a.install:
        return install(a.user, a.create_user)
    if a.uninstall:
        return uninstall(a.user)
    if a.status:
        return status()
    if a.run or a.agent:
        cfg = load_config()
        if not cfg or not cfg.get("token"):
            sys.exit("Sem configuração em %s — corre o instalador do PK primeiro." % CONFIG_FILE)
    else:
        ensure_paired()
    if a.agent:
        signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
        try:
            Agent(cfg).run()
        except KeyboardInterrupt:
            pass
        return
    Supervisor().run()


if __name__ == "__main__":
    main()
