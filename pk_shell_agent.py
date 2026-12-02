#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
PK Shell Agent — liga a shell deste computador (Linux/macOS) ao PK (pikachuPM).

O agente faz pedidos HTTPS ao PK (long-poll); não abre portas nem precisa de IP público.
Cada "Abrir shell" no PK cria um pseudo-terminal (PTY) com a shell de login do utilizador
que corre o agente — usa um utilizador normal, não root.

Uso:
  python3 pk_shell_agent.py              emparelha (1.ª vez) e corre em primeiro plano (Ctrl+C para sair)
  python3 pk_shell_agent.py --install    emparelha e instala como serviço systemd do utilizador actual
  sudo python3 pk_shell_agent.py --install --user joao
                                         instala um serviço de sistema que corre como 'joao'
                                         (as shells abertas no PK são do 'joao'); --create-user cria-o
  python3 pk_shell_agent.py --status     mostra a configuração e testa a ligação
  python3 pk_shell_agent.py --uninstall  remove o serviço, o token e os ficheiros instalados
                                         (use sudo e --user se foi instalado com --user)

O PK pode pedir a actualização remota do agente: o script novo é descarregado pelo canal
autenticado, verificado (sha256 + sintaxe) e substitui este ficheiro, sem shells abertas.

Só usa a biblioteca padrão do Python (3.6+).
"""

import argparse
import base64
import errno
import fcntl
import getpass
import hashlib
import json
import os
import platform
import pty
import pwd
import queue
import shutil
import signal
import socket
import ssl
import struct
import subprocess
import sys
import termios
import threading
import time
import urllib.error
import urllib.request

# Preenchidos pelo PK quando o instalador é descarregado
API_URL = "http://localhost:8800/api/shell.php"
PAIR_CODE = "ICmN4bh0BZZljNeIR8uGmH7G2Wo1Meqz"
DEVICE_NAME = "Servidor GPU"
RUN_AS = ""        # utilizador sugerido no PK para o serviço (opcional)

VERSION = "1.1"
EXIT_REVOKED = 3

SERVICE = "pk-shell-agent"
HOME = CONFIG_DIR = CONFIG_FILE = INSTALL_DIR = None


def set_home(home, config_dir=None):
    """Define onde ficam o token e o script (pode ser a home de outro utilizador ao instalar com --user)."""
    global HOME, CONFIG_DIR, CONFIG_FILE, INSTALL_DIR
    HOME = home
    CONFIG_DIR = config_dir or os.path.join(home, ".config", "pk-shell")
    CONFIG_FILE = os.path.join(CONFIG_DIR, "agent.json")
    INSTALL_DIR = os.path.join(home, ".local", "share", "pk-shell")


set_home(os.path.expanduser("~"), os.environ.get("PK_SHELL_CONFIG_DIR"))


def log(*a):
    print(time.strftime("%Y-%m-%d %H:%M:%S"), *a, flush=True)


# ── Configuração ─────────────────────────────────────────────────────────
def load_config():
    try:
        with open(CONFIG_FILE) as f:
            return json.load(f)
    except (OSError, ValueError):
        return None


def save_config(cfg):
    os.makedirs(CONFIG_DIR, mode=0o700, exist_ok=True)
    os.chmod(CONFIG_DIR, 0o700)
    tmp = CONFIG_FILE + ".tmp"
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as f:
        json.dump(cfg, f, indent=2)
    os.replace(tmp, CONFIG_FILE)


def host_info():
    try:
        osname = platform.platform()
        if os.path.exists("/etc/os-release"):
            with open("/etc/os-release") as f:
                for line in f:
                    if line.startswith("PRETTY_NAME="):
                        osname = line.split("=", 1)[1].strip().strip('"')
                        break
    except OSError:
        osname = platform.system()
    return {"hostname": socket.gethostname(), "os": osname, "user": getpass.getuser(), "version": VERSION}


# ── HTTP ─────────────────────────────────────────────────────────────────
class Revoked(Exception):
    pass


class Api:
    def __init__(self, url, token=None):
        self.url = url
        self.token = token
        self.ctx = ssl.create_default_context()

    def post(self, action, body, timeout=20, raw=False):
        data = json.dumps(body).encode()
        req = urllib.request.Request(self.url + "?action=" + action, data=data, method="POST")
        req.add_header("Content-Type", "application/json")
        req.add_header("User-Agent", "pk-shell-agent/" + VERSION)
        if self.token:
            req.add_header("Authorization", "Bearer " + self.token)
            req.add_header("X-PK-Agent-Token", self.token)
        try:
            with urllib.request.urlopen(req, timeout=timeout, context=self.ctx) as r:
                if raw:
                    return r.read()
                return json.loads(r.read().decode() or "{}")
        except urllib.error.HTTPError as e:
            try:
                msg = json.loads(e.read().decode()).get("error", "")
            except Exception:
                msg = ""
            if e.code == 401 and self.token:
                raise Revoked(msg or "token inválido")
            raise RuntimeError("HTTP %s %s" % (e.code, msg))


def pair():
    if "__PK_" in API_URL or "__PK_" in PAIR_CODE:
        sys.exit("Este ficheiro é o modelo. Descarrega o instalador a partir do PK (Infraestrutura → Shell remota).")
    if API_URL.startswith("http://"):
        log("AVISO: o PK está a ser acedido por HTTP sem TLS; o tráfego da shell não vai cifrado.")
    log("A emparelhar com o PK (%s)…" % DEVICE_NAME)
    try:
        r = Api(API_URL).post("pair", dict(code=PAIR_CODE, **host_info()))
    except RuntimeError as e:
        sys.exit("Falhou o emparelhamento: %s" % e)
    cfg = {"api_url": API_URL, "token": r["token"], "device_id": r["device_id"], "name": r.get("name", DEVICE_NAME)}
    save_config(cfg)
    log("Emparelhado como \"%s\". Token guardado em %s" % (cfg["name"], CONFIG_FILE))
    return cfg


def ensure_paired():
    cfg = load_config()
    if cfg and cfg.get("token"):
        # um instalador novo (re-emparelhamento) substitui o token antigo
        if PAIR_CODE and "__PK_" not in PAIR_CODE and cfg.get("pair_code_used") != PAIR_CODE:
            try:
                cfg = pair()
            except SystemExit:
                if not cfg.get("token"):
                    raise
                log("Código deste instalador já usado; mantém-se o token existente.")
                cfg = load_config()
        return cfg
    return pair()


# ── Sessões PTY ──────────────────────────────────────────────────────────
def user_shell():
    sh = os.environ.get("SHELL")
    if not sh:
        try:
            sh = pwd.getpwuid(os.getuid()).pw_shell
        except KeyError:
            sh = None
    for c in (sh, "/bin/bash", "/bin/sh"):
        if c and os.path.exists(c):
            return c
    return "/bin/sh"


class Session:
    def __init__(self, agent, sid, cols, rows):
        self.agent = agent
        self.sid = sid
        self.closed = False
        shell = user_shell()
        pid, fd = pty.fork()
        if pid == 0:  # filho
            try:
                os.chdir(HOME)
            except OSError:
                pass
            env = dict(os.environ)
            env.update({"TERM": "xterm-256color", "COLORTERM": "truecolor", "PK_SHELL": "1"})
            env.pop("INVOCATION_ID", None)
            env.pop("JOURNAL_STREAM", None)
            os.execvpe(shell, ["-" + os.path.basename(shell)], env)  # shell de login
        self.pid, self.fd = pid, fd
        self.resize(cols, rows)
        threading.Thread(target=self._reader, daemon=True).start()
        log("Sessão %s aberta (%s, pid %s)" % (sid, shell, pid))

    def resize(self, cols, rows):
        try:
            fcntl.ioctl(self.fd, termios.TIOCSWINSZ, struct.pack("HHHH", rows, cols, 0, 0))
        except OSError:
            pass

    def write(self, data):
        view = memoryview(data)
        while view and not self.closed:
            try:
                n = os.write(self.fd, view)
                view = view[n:]
            except OSError as e:
                if e.errno == errno.EAGAIN:
                    time.sleep(0.01)
                    continue
                break

    def _reader(self):
        while True:
            try:
                data = os.read(self.fd, 65536)
            except OSError:
                break
            if not data:
                break
            self.agent.outq.put((self.sid, data))
        info = "Sessão terminada"
        try:
            _, status = os.waitpid(self.pid, 0)
            if os.WIFEXITED(status):
                info = "Shell terminou (código %d)" % os.WEXITSTATUS(status)
            elif os.WIFSIGNALED(status):
                info = "Shell terminada (sinal %d)" % os.WTERMSIG(status)
        except ChildProcessError:
            pass
        self.closed = True
        try:
            os.close(self.fd)
        except OSError:
            pass
        self.agent.session_ended(self.sid, info)

    def kill(self):
        if self.closed:
            return
        for sig, wait in ((signal.SIGHUP, 1.0), (signal.SIGTERM, 1.0), (signal.SIGKILL, 0)):
            try:
                os.killpg(os.getpgid(self.pid), sig)
            except (OSError, ProcessLookupError):
                try:
                    os.kill(self.pid, sig)
                except OSError:
                    return
            t = time.time() + wait
            while time.time() < t and not self.closed:
                time.sleep(0.05)
            if self.closed:
                return


# ── Agente ───────────────────────────────────────────────────────────────
class Agent:
    def __init__(self, cfg):
        self.api = Api(cfg["api_url"], cfg["token"])
        self.sessions = {}
        self.lock = threading.Lock()
        self.outq = queue.Queue()
        self.ack = {}
        self.stop = threading.Event()
        self.revoked = False

    def session_ended(self, sid, info):
        with self.lock:
            self.sessions.pop(sid, None)
        self.outq.put((sid, None, info))
        log("Sessão %s: %s" % (sid, info))

    def sender(self):
        """Junta o output (≤60 ms) e envia em lote, mantendo a ordem."""
        while not self.stop.is_set():
            try:
                first = self.outq.get(timeout=1)
            except queue.Empty:
                continue
            items = [first]
            deadline = time.time() + 0.06
            size = len(first[1] or b"")
            while size < 512 * 1024:
                t = deadline - time.time()
                if t <= 0:
                    break
                try:
                    it = self.outq.get(timeout=t)
                except queue.Empty:
                    break
                items.append(it)
                size += len(it[1] or b"")
            chunks, closed, buf, order = [], [], {}, []
            for it in items:
                if it[1] is None:
                    closed.append({"sid": it[0], "info": it[2]})
                    continue
                if it[0] not in buf:
                    buf[it[0]] = bytearray()
                    order.append(it[0])
                buf[it[0]] += it[1]
            for sid in order:
                data = bytes(buf[sid])
                for i in range(0, len(data), 192 * 1024):
                    chunks.append({"sid": sid, "data": base64.b64encode(data[i:i + 192 * 1024]).decode()})
            body = {"chunks": chunks, "closed": closed}
            for attempt in range(6):
                try:
                    self.api.post("agent_output", body, timeout=20)
                    break
                except Revoked:
                    self.revoked = True
                    self.stop.set()
                    return
                except Exception as e:
                    log("Erro a enviar output (%s), nova tentativa…" % e)
                    time.sleep(min(2 ** attempt, 10))

    def handle(self, r):
        for o in r.get("open", []):
            sid = o["sid"]
            with self.lock:
                if sid in self.sessions:
                    continue
            try:
                s = Session(self, sid, o.get("cols", 80), o.get("rows", 24))
                with self.lock:
                    self.sessions[sid] = s
            except Exception as e:
                self.outq.put((sid, ("\r\nPK agent: não foi possível abrir a shell: %s\r\n" % e).encode()))
                self.outq.put((sid, None, "Erro ao abrir shell"))
        for i in r.get("input", []):
            sid = i["sid"]
            self.ack[str(sid)] = max(self.ack.get(str(sid), 0), i["id"])
            with self.lock:
                s = self.sessions.get(sid)
            if s:
                s.write(base64.b64decode(i["data"]))
        for z in r.get("resize", []):
            with self.lock:
                s = self.sessions.get(z["sid"])
            if s:
                s.resize(z["cols"], z["rows"])
        for sid in r.get("close", []):
            with self.lock:
                s = self.sessions.get(sid)
            if s:
                threading.Thread(target=s.kill, daemon=True).start()
            self.ack.pop(str(sid), None)

    def self_update(self, info):
        """Descarrega o script actual do PK, verifica-o e substitui-se a si próprio (sem shells abertas)."""
        path = os.path.realpath(sys.argv[0] if sys.argv and sys.argv[0].endswith(".py") else __file__)
        log("O PK pediu actualização para v%s (actual v%s)…" % (info.get("version"), VERSION))
        code = self.api.post("agent_update", {}, timeout=60, raw=True)
        if hashlib.sha256(code).hexdigest() != info.get("sha256"):
            raise RuntimeError("sha256 não confere")
        compile(code, path, "exec")  # erro de sintaxe → não substitui
        tmp = path + ".new"
        fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o700)
        with os.fdopen(fd, "wb") as f:
            f.write(code)
        try:
            shutil.copy2(path, path + ".bak")  # versão anterior, por precaução
        except OSError:
            pass
        os.replace(tmp, path)
        log("Agente actualizado para v%s — a reiniciar…" % info.get("version"))
        sys.stdout.flush()
        os.execv(sys.executable, [sys.executable, path, "--run"])

    def run(self):
        threading.Thread(target=self.sender, daemon=True).start()
        log("Agente v%s ligado a %s — à espera de sessões. (Ctrl+C para sair)" % (VERSION, self.api.url))
        first, backoff, update_error = True, 2, None
        while not self.stop.is_set():
            with self.lock:
                live = list(self.sessions.keys())
            body = {"ack": self.ack, "sessions": live}
            if first:
                body.update(host_info())
            if update_error:
                body["update_error"] = update_error
            try:
                r = self.api.post("agent_poll", body, timeout=45)
                first, backoff, update_error = False, 2, None
                # o servidor já apagou o input confirmado
                self.ack = {k: v for k, v in self.ack.items() if int(k) in live}
                self.handle(r)
                if r.get("update") and not self.sessions:
                    try:
                        self.self_update(r["update"])
                    except Exception as e:
                        update_error = str(e)[:200]
                        log("Actualização falhou: %s" % update_error)
            except Revoked as e:
                self.revoked = True
                log("Acesso revogado pelo PK (%s). Emparelha de novo para voltar a ligar." % e)
                break
            except Exception as e:
                log("Sem ligação ao PK (%s). Nova tentativa em %ss…" % (e, backoff))
                self.stop.wait(backoff)
                backoff = min(backoff * 2, 60)
        self.stop.set()
        with self.lock:
            sessions = list(self.sessions.values())
        for s in sessions:
            s.kill()
        if self.revoked:
            sys.exit(EXIT_REVOKED)


# ── Instalação (systemd) ─────────────────────────────────────────────────
def is_root():
    return os.geteuid() == 0


def current_user():
    try:
        return pwd.getpwuid(os.getuid()).pw_name
    except KeyError:
        return getpass.getuser()


def preset_user():
    return RUN_AS if RUN_AS and "__PK_" not in RUN_AS else None


SYSTEM_UNIT = "/etc/systemd/system/%s.service" % SERVICE


def user_unit():
    return os.path.join(HOME, ".config", "systemd", "user", "%s.service" % SERVICE)


def systemctl(system, *args):
    cmd = ["systemctl"] + ([] if system else ["--user"]) + list(args)
    return subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, universal_newlines=True)


def makedirs_owned(path, pw, mode=0o700):
    """Cria as pastas em falta (incl. ~/.config, ~/.local) com dono = utilizador alvo."""
    missing = []
    p = path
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
            os.chown(n, pw.pw_uid, pw.pw_gid)


def target_pw(user, create=False):
    """Resolve o utilizador com que o serviço vai correr (só root pode escolher outro)."""
    try:
        return pwd.getpwnam(user)
    except KeyError:
        if not create:
            sys.exit("O utilizador '%s' não existe neste computador. Cria-o (sudo useradd -m %s) "
                     "ou acrescenta --create-user." % (user, user))
        r = subprocess.run(["useradd", "-m", "-s", "/bin/bash", user], stdout=subprocess.PIPE,
                           stderr=subprocess.STDOUT, universal_newlines=True)
        if r.returncode != 0:
            sys.exit("Não foi possível criar o utilizador '%s': %s" % (user, r.stdout.strip()))
        print("Utilizador '%s' criado (sem password; define com: sudo passwd %s)." % (user, user))
        return pwd.getpwnam(user)


def install(user=None, create_user=False):
    me = current_user()
    user = user or preset_user()
    if not user and is_root():
        user = os.environ.get("SUDO_USER") or "root"
    user = user or me
    system = is_root()
    if user != me and not system:
        sys.exit("Para instalar o agente para o utilizador '%s' usa sudo:\n  sudo %s %s --install --user %s"
                 % (user, sys.executable, os.path.abspath(__file__), user))
    pw = target_pw(user, create_user) if system else None
    if pw:
        if pw.pw_uid == 0:
            print("AVISO: o serviço vai correr como root — as shells abertas pelo PK terão privilégios de root.")
        set_home(pw.pw_dir)
        makedirs_owned(CONFIG_DIR, pw)
        makedirs_owned(INSTALL_DIR, pw)
    cfg = ensure_paired()
    cfg["pair_code_used"] = PAIR_CODE
    save_config(cfg)
    os.makedirs(INSTALL_DIR, mode=0o700, exist_ok=True)
    target = os.path.join(INSTALL_DIR, "pk_shell_agent.py")
    if os.path.realpath(__file__) != os.path.realpath(target):
        shutil.copy2(os.path.realpath(__file__), target)
    os.chmod(target, 0o700)
    if pw:
        chown_tree(CONFIG_DIR, pw)
        chown_tree(INSTALL_DIR, pw)
    print("Agente instalado para o utilizador '%s' em %s" % (user, target))

    if not shutil.which("systemctl"):
        print("\nsystemd não encontrado. Para arrancar com o PC, adiciona ao crontab do utilizador (%s):"
              % ("sudo crontab -u %s -e" % user if system else "crontab -e"))
        print("  @reboot %s %s --run >> %s/agent.log 2>&1" % (sys.executable, target, CONFIG_DIR))
        return

    if system:
        unit = """[Unit]
Description=PK remote shell agent (%(user)s)
After=network-online.target
Wants=network-online.target

[Service]
User=%(user)s
Group=%(group)s
WorkingDirectory=%(home)s
Environment=HOME=%(home)s
ExecStart=%(py)s %(script)s --run
Restart=always
RestartSec=10
RestartPreventExitStatus=%(rc)d

[Install]
WantedBy=multi-user.target
""" % dict(user=user, group=grp_name(pw.pw_gid), home=pw.pw_dir, py=sys.executable, script=target, rc=EXIT_REVOKED)
        up = SYSTEM_UNIT
    else:
        unit = """[Unit]
Description=PK remote shell agent
After=network-online.target
Wants=network-online.target

[Service]
ExecStart=%s %s --run
Restart=always
RestartSec=10
RestartPreventExitStatus=%d

[Install]
WantedBy=default.target
""" % (sys.executable, target, EXIT_REVOKED)
        up = user_unit()
        os.makedirs(os.path.dirname(up), exist_ok=True)
    with open(up, "w") as f:
        f.write(unit)
    systemctl(system, "daemon-reload")
    systemctl(system, "restart" if systemctl(system, "is-active", SERVICE).stdout.strip() == "active" else "start", SERVICE)
    r = systemctl(system, "enable", SERVICE)
    if r.returncode != 0 or systemctl(system, "is-active", SERVICE).stdout.strip() not in ("active", "activating"):
        print(r.stdout)
        sys.exit("Não foi possível activar o serviço. Corre em primeiro plano: %s %s --run" % (sys.executable, target))
    print("\n✔ Serviço '%s' instalado e a correr como '%s'." % (SERVICE, user))
    if not system:
        linger = subprocess.run(["loginctl", "show-user", user, "-p", "Linger"],
                                stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, universal_newlines=True)
        if "Linger=yes" not in (linger.stdout or ""):
            print("Para o agente correr mesmo sem sessão iniciada (após reboot), executa uma vez:")
            print("  sudo loginctl enable-linger %s" % user)
        print("Ver logs:  journalctl --user -u %s -f" % SERVICE)
        print("Remover:   %s %s --uninstall" % (sys.executable, target))
    else:
        print("Ver logs:  sudo journalctl -u %s -f" % SERVICE)
        print("Remover:   sudo %s %s --uninstall --user %s" % (sys.executable, target, user))


def grp_name(gid):
    try:
        import grp
        return grp.getgrgid(gid).gr_name
    except (ImportError, KeyError):
        return str(gid)


def uninstall(user=None):
    system = is_root()
    if system:
        user = user or preset_user() or os.environ.get("SUDO_USER") or "root"
        try:
            set_home(pwd.getpwnam(user).pw_dir)
        except KeyError:
            pass
        if shutil.which("systemctl") and os.path.exists(SYSTEM_UNIT):
            systemctl(True, "disable", "--now", SERVICE)
            os.remove(SYSTEM_UNIT)
            systemctl(True, "daemon-reload")
            print("Serviço de sistema removido.")
    elif os.path.exists(SYSTEM_UNIT):
        print("Há um serviço de sistema instalado — para o remover corre com sudo e --user.")
    if shutil.which("systemctl") and os.path.exists(user_unit()) and not system:
        systemctl(False, "disable", "--now", SERVICE)
        os.remove(user_unit())
        systemctl(False, "daemon-reload")
        print("Serviço do utilizador removido.")
    if os.path.exists(CONFIG_FILE):
        os.remove(CONFIG_FILE)
        print("Removido", CONFIG_FILE)
    if os.path.isdir(INSTALL_DIR):
        shutil.rmtree(INSTALL_DIR, ignore_errors=True)
        print("Removido", INSTALL_DIR)
    print("Feito. No PK podes apagar este computador da lista.")


def status():
    cfg = load_config()
    if not cfg:
        print("Não emparelhado (sem %s)." % CONFIG_FILE)
        return
    print("Agente:      v%s" % VERSION)
    print("PK:          %s" % cfg.get("api_url"))
    print("Computador:  %s (id %s)" % (cfg.get("name"), cfg.get("device_id")))
    print("Config:      %s" % CONFIG_FILE)
    if shutil.which("systemctl"):
        if os.path.exists(SYSTEM_UNIT):
            print("Serviço:     %s (sistema)" % systemctl(True, "is-active", SERVICE).stdout.strip())
        if os.path.exists(user_unit()):
            print("Serviço:     %s (utilizador)" % systemctl(False, "is-active", SERVICE).stdout.strip())
    try:
        Api(cfg["api_url"], cfg["token"]).post("agent_poll", dict(nowait=1, sessions=[], ack={}, **host_info()), timeout=20)
        print("Ligação:     OK")
    except Revoked as e:
        print("Ligação:     token revogado (%s)" % e)
    except Exception as e:
        print("Ligação:     falhou (%s)" % e)


def main():
    if os.name != "posix":
        sys.exit("O agente só funciona em Linux/macOS (precisa de pty).")
    ap = argparse.ArgumentParser(description="PK Shell Agent v" + VERSION)
    g = ap.add_mutually_exclusive_group()
    g.add_argument("--install", action="store_true", help="emparelhar e instalar como serviço systemd")
    g.add_argument("--uninstall", action="store_true", help="remover serviço e token")
    g.add_argument("--status", action="store_true", help="mostrar estado")
    g.add_argument("--run", action="store_true", help="correr com a configuração existente (usado pelo serviço)")
    ap.add_argument("--user", metavar="NOME", help="(com sudo) utilizador Linux com que o serviço corre")
    ap.add_argument("--create-user", action="store_true", help="criar o utilizador de --user se não existir")
    ap.add_argument("--version", action="version", version="pk-shell-agent " + VERSION)
    a = ap.parse_args()
    if a.install:
        return install(a.user, a.create_user)
    if a.uninstall:
        return uninstall(a.user)
    if a.status:
        return status()
    if a.user:
        sys.exit("--user só se usa com --install/--uninstall. Para correr como outro utilizador: sudo -u %s %s %s"
                 % (a.user, sys.executable, os.path.abspath(__file__)))
    if a.run:
        cfg = load_config()
        if not cfg or not cfg.get("token"):
            sys.exit("Sem configuração em %s — corre o instalador do PK primeiro." % CONFIG_FILE)
    else:
        cfg = ensure_paired()
        cfg["pair_code_used"] = PAIR_CODE
        save_config(cfg)
    signal.signal(signal.SIGTERM, lambda *_: (_ for _ in ()).throw(KeyboardInterrupt()))
    agent = Agent(cfg)
    try:
        agent.run()
    except KeyboardInterrupt:
        agent.stop.set()
        with agent.lock:
            for s in list(agent.sessions.values()):
                s.kill()
        log("Agente terminado.")


if __name__ == "__main__":
    main()
