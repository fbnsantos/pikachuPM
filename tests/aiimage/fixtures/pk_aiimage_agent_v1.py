#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
PK AI image agent — liga este servidor/computador ao PK (pikachuPM → Infraestrutura → AI image).

O agente faz um pedido HTTPS ao PK a cada ~30 s (heartbeat) com o estado da máquina
(CPU, memória, disco, GPUs NVIDIA). Não abre portas nem precisa de IP público.

Actualização automática: sempre que o script do agente muda no PK, a resposta ao heartbeat
traz a versão nova; o agente descarrega-a pelo canal autenticado, confere sha256 + sintaxe,
guarda uma cópia (.bak), substitui-se e reinicia. Se a versão nova falhar, fica a antiga.

Uso:
  python3 pk_aiimage_agent.py              emparelha (1.ª vez) e corre em primeiro plano (Ctrl+C para sair)
  python3 pk_aiimage_agent.py --install    emparelha e instala como serviço systemd do utilizador actual
  sudo python3 pk_aiimage_agent.py --install --user ai
                                           serviço de sistema que corre como 'ai' (--create-user cria-o)
  python3 pk_aiimage_agent.py --status     mostra a configuração e testa a ligação
  python3 pk_aiimage_agent.py --uninstall  remove o serviço, o token e os ficheiros instalados

Só usa a biblioteca padrão do Python (3.6+).
"""

import argparse
import getpass
import hashlib
import json
import os
import platform
import pwd
import shutil
import signal
import socket
import ssl
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request

# Preenchidos pelo PK quando o script é descarregado
API_URL = "__PK_API_URL__"
PAIR_CODE = "__PK_PAIR_CODE__"
DEVICE_NAME = "__PK_DEVICE__"
RUN_AS = "__PK_RUN_AS__"
TEMPLATE_SHA = "__PK_TEMPLATE_SHA__"   # sha256 do modelo no PK — muda sempre que o script é alterado

VERSION = "1.0"
EXIT_REVOKED = 3
SERVICE = "pk-aiimage-agent"
SCRIPT_NAME = "pk_aiimage_agent.py"
HOME = CONFIG_DIR = CONFIG_FILE = INSTALL_DIR = None


def set_home(home, config_dir=None):
    global HOME, CONFIG_DIR, CONFIG_FILE, INSTALL_DIR
    HOME = home
    CONFIG_DIR = config_dir or os.path.join(home, ".config", "pk-aiimage")
    CONFIG_FILE = os.path.join(CONFIG_DIR, "agent.json")
    INSTALL_DIR = os.path.join(home, ".local", "share", "pk-aiimage")


set_home(os.path.expanduser("~"), os.environ.get("PK_AIIMAGE_CONFIG_DIR"))


def log(*a):
    print(time.strftime("%Y-%m-%d %H:%M:%S"), *a, flush=True)


def placeholder(v):
    return not v or "__PK_" in v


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
    return {"hostname": socket.gethostname(), "os": osname, "user": user, "version": VERSION,
            "template_sha": "" if placeholder(TEMPLATE_SHA) else TEMPLATE_SHA}


# ── Métricas (baratas: /proc + nvidia-smi) ───────────────────────────────
class Metrics:
    def __init__(self):
        self.prev = None        # (total, idle) de /proc/stat
        self.has_nvsmi = shutil.which("nvidia-smi") is not None

    def cpu_pct(self):
        """% de CPU desde a última leitura (média do intervalo entre heartbeats)."""
        try:
            with open("/proc/stat") as f:
                v = [int(x) for x in f.readline().split()[1:]]
        except (OSError, ValueError):
            return None
        idle = v[3] + (v[4] if len(v) > 4 else 0)
        total = sum(v[:8])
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

    def gpus(self):
        if not self.has_nvsmi:
            return None
        try:
            r = subprocess.run(["nvidia-smi", "--query-gpu=name,utilization.gpu,memory.used,memory.total,temperature.gpu",
                                "--format=csv,noheader,nounits"], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                               universal_newlines=True, timeout=10)
        except (OSError, subprocess.SubprocessError):
            return None
        out = []
        for line in r.stdout.strip().splitlines():
            p = [x.strip() for x in line.split(",")]
            if len(p) < 5:
                continue
            num = lambda x: float(x) if x.replace(".", "", 1).isdigit() else None
            out.append({"name": p[0][:80], "util": num(p[1]), "mem_used": num(p[2]), "mem_total": num(p[3]), "temp": num(p[4])})
        return out

    def collect(self):
        try:
            load = [round(x, 2) for x in os.getloadavg()]
        except OSError:
            load = None
        return {"cpu_pct": self.cpu_pct(), "load": load, "cores": os.cpu_count(), "mem": self.mem(),
                "disk": self.disk(), "gpus": self.gpus(), "python": platform.python_version(),
                "uptime": self.uptime()}

    @staticmethod
    def uptime():
        try:
            with open("/proc/uptime") as f:
                return int(float(f.read().split()[0]))
        except (OSError, ValueError):
            return None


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
    save_config(cfg)
    log("Emparelhado como \"%s\". Token guardado em %s" % (cfg["name"], CONFIG_FILE))
    return cfg


def ensure_paired():
    cfg = load_config()
    if cfg and cfg.get("token"):
        # instalador novo (re-emparelhamento) substitui o token antigo
        if not placeholder(PAIR_CODE) and cfg.get("pair_code_used") != PAIR_CODE:
            try:
                return pair()
            except SystemExit:
                log("Código deste instalador já usado; mantém-se o token existente.")
        return cfg
    return pair()


# ── Agente ───────────────────────────────────────────────────────────────
class Agent:
    def __init__(self, cfg):
        self.api = Api(cfg["api_url"], cfg["token"])
        self.metrics = Metrics()
        self.stop = threading.Event()

    def self_update(self, info):
        path = os.path.realpath(sys.argv[0] if sys.argv and sys.argv[0].endswith(".py") else __file__)
        log("Há uma versão nova do agente no PK (v%s) — a actualizar…" % info.get("version"))
        code = self.api.post("agent_update", {}, timeout=60, raw=True)
        if hashlib.sha256(code).hexdigest() != info.get("sha256"):
            raise RuntimeError("sha256 não confere")
        compile(code, path, "exec")   # erro de sintaxe → não substitui
        tmp = path + ".new"
        fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o700)
        with os.fdopen(fd, "wb") as f:
            f.write(code)
        try:
            shutil.copy2(path, path + ".bak")
        except OSError:
            pass
        os.replace(tmp, path)
        log("Agente actualizado para v%s — a reiniciar…" % info.get("version"))
        sys.stdout.flush()
        os.execv(sys.executable, [sys.executable, path, "--run"])

    def run(self):
        log("Agente v%s ligado a %s (Ctrl+C para sair)" % (VERSION, self.api.url))
        self.metrics.cpu_pct()          # 1.ª leitura (base para a % do próximo intervalo)
        interval, backoff, update_error = 5, 5, None   # o 1.º heartbeat vai cedo, já com % de CPU
        while not self.stop.wait(interval):
            body = dict(host_info(), metrics=self.metrics.collect())
            if update_error:
                body["update_error"] = update_error
            try:
                r = self.api.post("agent_poll", body)
                update_error, backoff = None, 5
                interval = max(10, min(300, int(r.get("interval") or 30)))
                if r.get("update"):
                    try:
                        self.self_update(r["update"])
                    except Exception as e:
                        update_error = str(e)[:200]
                        log("Actualização falhou (continua a versão actual): %s" % update_error)
                        interval = 2
            except Revoked as e:
                log("Acesso revogado pelo PK (%s). Emparelha de novo para voltar a ligar." % e)
                sys.exit(EXIT_REVOKED)
            except Exception as e:
                log("Sem ligação ao PK (%s). Nova tentativa em %ss…" % (e, backoff))
                interval, backoff = backoff, min(backoff * 2, 120)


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
            os.chown(n, pw.pw_uid, pw.pw_gid)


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
    target = os.path.join(INSTALL_DIR, SCRIPT_NAME)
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
    if os.path.exists(CONFIG_FILE):
        os.remove(CONFIG_FILE)
        print("Removido", CONFIG_FILE)
    if os.path.isdir(INSTALL_DIR):
        shutil.rmtree(INSTALL_DIR, ignore_errors=True)
        print("Removido", INSTALL_DIR)
    print("Feito. No PK podes apagar este servidor da lista.")


def status():
    cfg = load_config()
    if not cfg:
        print("Não emparelhado (sem %s)." % CONFIG_FILE)
        return
    print("Agente:    v%s (modelo %s)" % (VERSION, TEMPLATE_SHA[:12]))
    print("PK:        %s" % cfg.get("api_url"))
    print("Servidor:  %s (id %s)" % (cfg.get("name"), cfg.get("server_id")))
    try:
        r = Api(cfg["api_url"], cfg["token"]).post("agent_poll", dict(host_info(), metrics=Metrics().collect()))
        print("Ligação:   OK" + (" — há actualização (v%s), aplica-se no serviço" % r["update"].get("version") if r.get("update") else ""))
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
    g.add_argument("--run", action="store_true", help="correr com a configuração existente (usado pelo serviço)")
    ap.add_argument("--user", metavar="NOME", help="(com sudo) utilizador Linux com que o serviço corre")
    ap.add_argument("--create-user", action="store_true", help="criar o utilizador de --user se não existir")
    ap.add_argument("--version", action="version", version="pk-aiimage-agent " + VERSION)
    a = ap.parse_args()
    if a.install:
        return install(a.user, a.create_user)
    if a.uninstall:
        return uninstall(a.user)
    if a.status:
        return status()
    if a.run:
        cfg = load_config()
        if not cfg or not cfg.get("token"):
            sys.exit("Sem configuração em %s — corre o instalador do PK primeiro." % CONFIG_FILE)
    else:
        cfg = ensure_paired()
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
    try:
        Agent(cfg).run()
    except KeyboardInterrupt:
        log("Agente terminado.")


if __name__ == "__main__":
    main()
