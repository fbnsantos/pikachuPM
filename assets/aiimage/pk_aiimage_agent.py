#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
PK AI image agent — bootstrap. Liga este servidor ao PK (pikachuPM → Infraestrutura → AI Image).

Este ficheiro é pequeno de propósito e só usa a biblioteca padrão. Contém apenas o que tem de funcionar sozinho:
caminhos, configuração e estado, emparelhamento, o supervisor (--run, arrancado pelo systemd) com verificação
de saúde e rollback, e o carregamento dos módulos. Tudo o resto está em módulos da mesma release:

  pkagent_comm.py      comunicação com o PK (heartbeat, despacho das respostas)
  pkagent_updates.py   releases assinadas: validação, instalação atómica, confirmação de saúde
  pkagent_monitor.py   métricas (CPU, memória, disco, GPUs)
  pkagent_install.py   serviço systemd: instalar, remover, estado
  pkagent_tasks.py     trabalhos em processos próprios (não são filhos do agente)
  pkagent_storage.py   pastas de dados, ocupação, limpeza
  pkagent_models.py    registo local de modelos
  pkagent_modelrt.py   Model Runtime (instalar/carregar/executar modelos do Registry); pkagent_modelserver.py + pkmodel.py: servidor e SDK dos modelos
  pkagent_packages.py  pacotes Python versionados e assinados distribuídos pelo PK
  pkagent_plugins.py   plugins de processamento (vêm nos pacotes; correm como trabalhos)
  pkagent_executor.py  executor genérico: parâmetros validados, python / venv / docker, recursos e limites
  pkagent_runner.py    corre o plugin dentro do processo do trabalho (só biblioteca padrão)
  pkagent_objstore.py  MinIO: envios multipart/leituras directas com URLs assinados pelo PK, SHA-256, cache local
  pkagent_services.py  reinício de serviços autorizados (agente; docker/containerd/nvidia-persistenced só se autorizados)
  pk_aiimage_worker.py linha de comandos para trabalhos, plugins e modelos

O instalador descarregado do PK é este ficheiro com os módulos embebidos (BUNDLE); no 1.º arranque são
extraídos para releases/<versão>/. Numa release assinada os módulos vêm como ficheiros separados.

Uso:
  python3 pk_aiimage_agent.py              emparelha (1.ª vez) e corre em primeiro plano (Ctrl+C para sair)
  python3 pk_aiimage_agent.py --install    emparelha e instala como serviço systemd do utilizador actual
  sudo python3 pk_aiimage_agent.py --install --user ai     serviço de sistema que corre como 'ai'
  python3 pk_aiimage_agent.py --status     mostra a configuração, releases e testa a ligação
  python3 pk_aiimage_agent.py --uninstall  remove o serviço, o token e os ficheiros instalados
"""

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
import time
import urllib.error
import urllib.request
from contextlib import contextmanager

if __name__ == "__main__":   # os módulos fazem "import pk_aiimage_agent": que seja este mesmo módulo
    sys.modules.setdefault("pk_aiimage_agent", sys.modules["__main__"])

# Preenchidos pelo PK no instalador (numa release assinada ficam por preencher: a configuração vem do agent.json)
API_URL = "__PK_API_URL__"
PAIR_CODE = "__PK_PAIR_CODE__"
DEVICE_NAME = "__PK_DEVICE__"
RUN_AS = "__PK_RUN_AS__"
RELEASE_PUBKEY = "__PK_PUBKEY__"      # chave pública Ed25519 (base64) das releases; fixada no agent.json
BUNDLE = "__PK_BUNDLE__"              # módulos embebidos (base64 de JSON {nome: base64}); vazio numa release

VERSION = "2.8.1"                     # tem de mudar em cada release (o PK recusa versões repetidas)
REQUIRES_PYTHON = "3.6"
REQUIRES_PLATFORM = "linux"
REQUIRES_FREE_MB = 50
PRODUCT = "pk-aiimage-agent"
PROTO = 2
FEATURES = ["packages", "plugins"]    # capacidades anunciadas ao PK (o PK só envia o que o agente conhece)

EXIT_REVOKED = 3
EXIT_RESTART = 75                     # filho → supervisor: "release nova instalada, arranca-a"
HEALTH_TIMEOUT = 300                  # s para a release nova fazer um heartbeat com sucesso
MAX_TRIES = 2                         # arranques falhados da release pendente antes do rollback
SERVICE = "pk-aiimage-agent"
SCRIPT_NAME = "pk_aiimage_agent.py"
WORKER_NAME = "pk_aiimage_worker.py"
MODULE_RE = re.compile(r"^(pkagent_[a-z0-9_]+\.py|pk_aiimage_worker\.py|pkmodel\.py)$")
HOME = CONFIG_DIR = CONFIG_FILE = STATE_FILE = INSTALL_DIR = RELEASES_DIR = CURRENT_LINK = JOBS_DIR = None
PACKAGES_DIR = DATA_DIR = None


def set_home(home, config_dir=None):
    global HOME, CONFIG_DIR, CONFIG_FILE, STATE_FILE, INSTALL_DIR, RELEASES_DIR, CURRENT_LINK, JOBS_DIR, PACKAGES_DIR, DATA_DIR
    HOME = home
    CONFIG_DIR = config_dir or os.path.join(home, ".config", "pk-aiimage")
    CONFIG_FILE = os.path.join(CONFIG_DIR, "agent.json")
    STATE_FILE = os.path.join(CONFIG_DIR, "state.json")
    INSTALL_DIR = os.environ.get("PK_AIIMAGE_INSTALL_DIR") or os.path.join(home, ".local", "share", "pk-aiimage")
    RELEASES_DIR = os.path.join(INSTALL_DIR, "releases")
    CURRENT_LINK = os.path.join(INSTALL_DIR, "current")
    JOBS_DIR = os.path.join(INSTALL_DIR, "jobs")
    PACKAGES_DIR = os.path.join(INSTALL_DIR, "packages")
    DATA_DIR = os.path.join(INSTALL_DIR, "data")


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


def pid_alive(pid):
    try:
        os.kill(int(pid), 0)
        return True
    except (OSError, ValueError, TypeError):
        return False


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
    """Lê-modifica-grava o state.json com lock (supervisor, agente e worker escrevem)."""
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


# ── HTTP mínimo (o resto da comunicação está em pkagent_comm) ────────────
class Revoked(Exception):
    pass


_CTX = ssl.create_default_context()


def http_post(url, action, body, token=None, timeout=30, raw=False):
    req = urllib.request.Request(url + "?action=" + action, data=json.dumps(body).encode(), method="POST")
    req.add_header("Content-Type", "application/json")
    req.add_header("User-Agent", "pk-aiimage-agent/" + VERSION)
    if token:
        req.add_header("Authorization", "Bearer " + token)
        req.add_header("X-PK-Agent-Token", token)
    try:
        with urllib.request.urlopen(req, timeout=timeout, context=_CTX) as r:
            data = r.read()
            return data if raw else json.loads(data.decode() or "{}")
    except urllib.error.HTTPError as e:
        try:
            msg = json.loads(e.read().decode()).get("error", "")
        except Exception:
            msg = ""
        if e.code == 401 and token:
            raise Revoked(msg or "token inválido")
        raise RuntimeError("HTTP %s %s" % (e.code, msg))


# ── Emparelhamento ───────────────────────────────────────────────────────
def pair():
    if placeholder(API_URL) or placeholder(PAIR_CODE):
        sys.exit("Este ficheiro é o modelo. Descarrega o instalador a partir do PK (Infraestrutura → AI Image).")
    if API_URL.startswith("http://"):
        log("AVISO: o PK está a ser acedido por HTTP sem TLS.")
    log("A emparelhar com o PK (%s)…" % DEVICE_NAME)
    try:
        r = http_post(API_URL, "pair", dict(code=PAIR_CODE, **host_info()))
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


# ── Módulos: embebidos (instalador / supervisor estável) ou ao lado deste ficheiro (release) ──
def bundle_files():
    """{nome: bytes} dos módulos embebidos neste ficheiro (vazio numa release assinada)."""
    if placeholder(BUNDLE):
        return {}
    try:
        d = json.loads(base64.b64decode(BUNDLE).decode())
        return {n: base64.b64decode(c) for n, c in d.items() if MODULE_RE.match(n)}
    except Exception as e:
        log("Módulos embebidos ilegíveis: %s" % e)
        return {}


def sibling_files(d):
    try:
        names = os.listdir(d)
    except OSError:
        return {}
    out = {}
    for n in names:
        if MODULE_RE.match(n):
            with open(os.path.join(d, n), "rb") as f:
                out[n] = f.read()
    return out


def with_bundle(entry_src, files):
    """Este bootstrap com os módulos embebidos (o supervisor estável consegue sempre reconstruir a release)."""
    if isinstance(entry_src, bytes):
        entry_src = entry_src.decode()
    b = base64.b64encode(json.dumps({n: base64.b64encode(c).decode() for n, c in sorted(files.items())}).encode()).decode()
    return re.sub(r'^BUNDLE = "[^"\n]*"', lambda _m: 'BUNDLE = "%s"' % b, entry_src, count=1, flags=re.M)


def write_stable(entry_path, files):
    with open(entry_path, "rb") as f:
        atomic_write(stable_path(), with_bundle(f.read(), files).encode(), 0o700)


_TMP_MODS = None


def load_modules():
    """Torna importáveis os pkagent_*: pasta deste ficheiro, módulos embebidos ou a release actual."""
    global _TMP_MODS
    here = os.path.dirname(os.path.realpath(__file__))
    for d in (here,):
        if os.path.exists(os.path.join(d, "pkagent_comm.py")):
            sys.path.insert(0, d)
            return d
    files = bundle_files()
    if files:
        if not _TMP_MODS:
            _TMP_MODS = tempfile.mkdtemp(prefix="pk-aiimage-mods-")
            for n, c in files.items():
                with open(os.path.join(_TMP_MODS, n), "wb") as f:
                    f.write(c)
            import atexit
            atexit.register(shutil.rmtree, _TMP_MODS, True)
        sys.path.insert(0, _TMP_MODS)
        return _TMP_MODS
    cur = os.path.realpath(CURRENT_LINK)
    if os.path.exists(os.path.join(cur, "pkagent_comm.py")):
        sys.path.insert(0, cur)
        return cur
    sys.exit("Módulos do agente em falta. Descarrega de novo o instalador no PK.")


# ── Supervisor (--run) ───────────────────────────────────────────────────
def adopt_self():
    """1.º arranque desta versão (instalador, migração do 1.x ou releases/ apagada): regista-se como release
    actual com os módulos embebidos/ao lado. Não é assinada; o PK reenvia-a assinada no 1.º heartbeat."""
    here = os.path.realpath(__file__)
    files = bundle_files() or sibling_files(os.path.dirname(here))
    os.makedirs(RELEASES_DIR, mode=0o700, exist_ok=True)
    dst = release_dir(VERSION)
    tmp = tempfile.mkdtemp(prefix=".adopt-", dir=RELEASES_DIR)
    with open(here, "rb") as f:
        src = f.read()
    with open(os.path.join(tmp, SCRIPT_NAME), "wb") as f:
        f.write(src)
    os.chmod(os.path.join(tmp, SCRIPT_NAME), 0o700)
    for n, c in files.items():
        with open(os.path.join(tmp, n), "wb") as f:
            f.write(c)
        os.chmod(os.path.join(tmp, n), 0o700)
    if os.path.exists(dst):
        shutil.rmtree(dst, ignore_errors=True)
    os.rename(tmp, dst)
    if os.path.realpath(stable_path()) != here or not bundle_files():
        atomic_write(stable_path(), with_bundle(src, files).encode(), 0o700)
    cfg = load_config() or {}
    if not cfg.get("release_pubkey") and not placeholder(RELEASE_PUBKEY):
        cfg["release_pubkey"] = RELEASE_PUBKEY
        save_config(cfg)
    with state_tx() as st:
        frm = st.get("current")
        st.update(current=VERSION, current_sha=None, pending=None)
        add_event(st, "adopted", VERSION, "agente instalado/migrado (%d módulos; sem assinatura: o PK envia a release assinada)"
                  % len(files), frm)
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


# ── Arranque ─────────────────────────────────────────────────────────────
def selftest():
    """Verificações rápidas antes de se instalar/promover esta release (sem efeitos): bootstrap + módulos."""
    assert vtuple("2.10.0") > vtuple("2.9.1")
    assert with_bundle('x\nBUNDLE = "a"\n', {"pkagent_x.py": b"1"}).count("BUNDLE = ") == 1
    load_state()
    load_modules()
    import pkagent_comm
    pkagent_comm.selftest()
    print("selftest ok v%s" % VERSION)


def main():
    if os.name != "posix":
        sys.exit("O agente funciona em Linux (e macOS, com menos métricas).")
    import argparse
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
        except BaseException as e:
            print("selftest: %s: %s" % (type(e).__name__, e))
            sys.exit(1)
        return
    if a.install or a.uninstall or a.status:
        load_modules()
        import pkagent_install
        if a.install:
            return pkagent_install.install(a.user, a.create_user)
        if a.uninstall:
            return pkagent_install.uninstall(a.user)
        return pkagent_install.status()
    if a.run or a.agent:
        cfg = load_config()
        if not cfg or not cfg.get("token"):
            sys.exit("Sem configuração em %s — corre o instalador do PK primeiro." % CONFIG_FILE)
    else:
        cfg = ensure_paired()
    if a.agent:
        load_modules()
        import pkagent_comm
        signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
        try:
            pkagent_comm.Agent(cfg).run()
        except KeyboardInterrupt:
            pass
        return
    Supervisor().run()


if __name__ == "__main__":
    main()
