#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
PK Broker Agent — gere o Mosquitto (MQTT), o MediaMTX (WebRTC) e o coturn (TURN) deste servidor a partir do PK.

Instala-se como serviço systemd (root) e arranca com a máquina. Faz pedidos HTTPS ao PK
(long-poll; não abre portas), aplica a configuração definida no PK (utilizadores, passwords,
acessos a tópicos/caminhos, listeners, WebRTC), reinicia serviços quando pedido e envia o estado.

Uso (como root):
  sudo python3 pk_broker_agent.py --install                 emparelha e instala o serviço
  sudo python3 pk_broker_agent.py --install --install-deps  idem + instala mosquitto (apt) e MediaMTX
  sudo python3 pk_broker_agent.py --status                  estado e teste de ligação
  sudo python3 pk_broker_agent.py --enable-coturn           instala o coturn (apt) e deixa o PK geri-lo
  sudo python3 pk_broker_agent.py --uninstall               remove o agente (mantém mosquitto/mediamtx)

Segurança (definida localmente em /etc/pk-broker/agent.json, o PK não a pode alterar):
  allowed_dirs      pastas onde o agente pode escrever configuração
  allowed_services  serviços que o PK pode reiniciar / ver logs
  allow_run_hooks   false → recusa configurações MediaMTX com runOn* (execução de comandos)
  allow_mosquitto_plugins false → recusa linhas plugin/auth_plugin nas opções extra do mosquitto
  allow_acme        false → recusa pedidos de certificados Let's Encrypt (certbot)

Só usa a biblioteca padrão do Python (3.6+).
"""

import argparse
import hashlib
import json
import os
import platform
import re
import shutil
import socket
import ssl
import subprocess
import sys
import tarfile
import tempfile
import time
import urllib.error
import urllib.request

API_URL = "__PK_API_URL__"
PAIR_CODE = "__PK_PAIR_CODE__"
SERVER_NAME = "__PK_SERVER__"

VERSION = "1.4"
EXIT_REVOKED = 3
SERVICE = "pk-broker-agent"

# Para testes sem root: PK_BROKER_ROOT prefixa todos os caminhos geridos; PK_BROKER_FAKE_SYSTEMD simula o systemctl.
ROOT = os.environ.get("PK_BROKER_ROOT", "").rstrip("/")
FAKE_SYSTEMD = bool(os.environ.get("PK_BROKER_FAKE_SYSTEMD"))
CONFIG_DIR = os.environ.get("PK_BROKER_CONFIG_DIR") or (ROOT + "/etc/pk-broker")
CONFIG_FILE = os.path.join(CONFIG_DIR, "agent.json")
INSTALL_DIR = ROOT + "/opt/pk-broker"
BACKUP_DIR = ROOT + "/var/lib/pk-broker/backup"
UNIT_FILE = ROOT + "/etc/systemd/system/%s.service" % SERVICE

DEFAULT_LOCAL = {
    "allowed_dirs": ["/etc/mosquitto", "/usr/local/etc", "/etc/mediamtx", "/etc/turnserver.conf", "/etc/coturn"],
    "allowed_services": ["mosquitto", "mediamtx", "coturn"],
    "allow_run_hooks": False,
    "allow_mosquitto_plugins": False,
    "allow_acme": True,   # deixa o PK pedir certificados Let's Encrypt (instala o certbot e usa a porta 80 durante segundos)
}


def log(*a):
    print(time.strftime("%Y-%m-%d %H:%M:%S"), *a, flush=True)


def need_root():
    if os.geteuid() != 0 and not ROOT:
        sys.exit("Corre como root:  sudo %s %s %s" % (sys.executable, os.path.abspath(__file__), " ".join(sys.argv[1:])))


# ── Configuração local ───────────────────────────────────────────────────
def load_config():
    try:
        with open(CONFIG_FILE) as f:
            cfg = json.load(f)
    except (OSError, ValueError):
        return None
    for k, v in DEFAULT_LOCAL.items():
        cfg.setdefault(k, v)
    return cfg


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
    except OSError:
        pass
    return {"hostname": socket.gethostname(), "os": osname, "version": VERSION}


# ── HTTP ─────────────────────────────────────────────────────────────────
class Revoked(Exception):
    pass


class Api:
    def __init__(self, url, token=None):
        self.url, self.token = url, token
        self.ctx = ssl.create_default_context()

    def post(self, action, body, timeout=30, raw=False):
        req = urllib.request.Request(self.url + "?action=" + action, data=json.dumps(body).encode(), method="POST")
        req.add_header("Content-Type", "application/json")
        req.add_header("User-Agent", "pk-broker-agent/" + VERSION)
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
    if "__PK_" in API_URL or not PAIR_CODE or "__PK_" in PAIR_CODE:
        sys.exit("Este ficheiro não tem código de emparelhamento. Descarrega o instalador no PK (Infraestrutura → MQTT & WebRTC).")
    if API_URL.startswith("http://"):
        log("AVISO: o PK está a ser acedido por HTTP sem TLS.")
    log("A emparelhar com o PK (%s)…" % SERVER_NAME)
    try:
        r = Api(API_URL).post("pair", dict(code=PAIR_CODE, **host_info()))
    except RuntimeError as e:
        sys.exit("Falhou o emparelhamento: %s" % e)
    cfg = load_config() or {}
    for k, v in DEFAULT_LOCAL.items():
        cfg.setdefault(k, v)
    cfg.update(api_url=API_URL, token=r["token"], server_id=r["server_id"], name=r.get("name", SERVER_NAME),
               pair_code_used=PAIR_CODE, applied_rev=0)
    save_config(cfg)
    log("Emparelhado como \"%s\". Configuração em %s" % (cfg["name"], CONFIG_FILE))
    return cfg


def ensure_paired():
    cfg = load_config()
    if cfg and cfg.get("token") and (not PAIR_CODE or "__PK_" in PAIR_CODE or cfg.get("pair_code_used") == PAIR_CODE):
        return cfg
    return pair()


# ── systemd ──────────────────────────────────────────────────────────────
def run(cmd, timeout=60):
    try:
        r = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, universal_newlines=True, timeout=timeout)
        return r.returncode, r.stdout
    except FileNotFoundError:
        return 127, "%s: comando não encontrado" % cmd[0]
    except subprocess.TimeoutExpired:
        return 124, "timeout: %s" % " ".join(cmd)


def systemctl(*args):
    if FAKE_SYSTEMD:
        svc = args[-1]
        failed = os.path.exists(ROOT + "/fail_" + svc)
        if args[0] == "is-active":
            return (3, "failed\n") if failed else (0, "active\n")
        if args[0] == "show":
            return 0, "ActiveState=%s\nSubState=%s\nActiveEnterTimestamp=Thu 2026-12-10 10:00:00 WET\nLoadState=loaded\n" % (
                ("failed", "failed") if failed else ("active", "running"))
        if args[0] in ("restart", "reload", "start"):
            return (1, "Job for %s.service failed.\n" % svc) if failed else (0, "")
        return 0, ""
    return run(["systemctl"] + list(args))


def mosq_logfiles(conf_dir="/etc/mosquitto"):
    """Ficheiros de 'log_dest file …' no mosquitto.conf e conf.d — no Debian/Ubuntu os erros vão para lá, não para o journal."""
    files, confs = [], [conf_dir + "/mosquitto.conf"]
    try:
        confs += sorted(os.path.join(conf_dir, "conf.d", f) for f in os.listdir(ROOT + conf_dir + "/conf.d") if f.endswith(".conf"))
    except OSError:
        pass
    for c in confs:
        for m in re.finditer(r"^\s*log_dest\s+file\s+(\S+)", read_file(c) or "", re.M):
            if m.group(1) not in files:
                files.append(m.group(1))
    return files


def mosq_conf_values(key, conf_dir="/etc/mosquitto"):
    """Valores de uma opção (ex: certfile) no mosquitto.conf e conf.d/*.conf."""
    vals, confs = [], [conf_dir + "/mosquitto.conf"]
    try:
        confs += sorted(os.path.join(conf_dir, "conf.d", f) for f in os.listdir(ROOT + conf_dir + "/conf.d") if f.endswith(".conf"))
    except OSError:
        pass
    for c in confs:
        for m in re.finditer(r"^\s*%s\s+(\S+)" % re.escape(key), read_file(c) or "", re.M):
            if m.group(1) not in vals:
                vals.append(m.group(1))
    return vals


# ── Espaço em disco ──────────────────────────────────────────────────────
DISK_PATHS = ["/", "/var", "/var/log", "/var/lib/mosquitto", "/etc", "/tmp", "/home"]


def mount_of(path):
    p = os.path.realpath(ROOT + path)
    while not os.path.ismount(p) and p not in ("/", ""):
        p = os.path.dirname(p)
    return (p[len(ROOT):] if ROOT and p.startswith(ROOT) else p) or "/"


def disk_usage(extra=()):
    """Uma entrada por sistema de ficheiros (st_dev) que contém as pastas relevantes."""
    out, seen = [], {}
    for path in DISK_PATHS + [p for p in extra if p]:
        try:
            dev = os.stat(ROOT + path).st_dev
            if dev in seen:
                if path not in seen[dev]["paths"]:
                    seen[dev]["paths"].append(path)
                continue
            v = os.statvfs(ROOT + path)
        except OSError:
            continue
        d = {"mount": mount_of(path), "paths": [path], "total": v.f_blocks * v.f_frsize,
             "free": v.f_bavail * v.f_frsize, "used": (v.f_blocks - v.f_bfree) * v.f_frsize,
             "inodes": v.f_files, "inodes_free": v.f_favail}
        seen[dev] = d
        out.append(d)
    return out


def big_files():
    """Tamanho dos ficheiros que costumam encher o disco num broker (logs e base de persistência do mosquitto)."""
    files = list(mosq_logfiles())
    locs = mosq_conf_values("persistence_location") or ["/var/lib/mosquitto/"]
    names = mosq_conf_values("persistence_file") or ["mosquitto.db"]
    files += [os.path.join(locs[0], names[0])]
    out = []
    for f in files:
        try:
            out.append({"path": f, "size": os.path.getsize(ROOT + f)})
        except OSError:
            pass
    if not FAKE_SYSTEMD:
        rc, txt = run(["journalctl", "--disk-usage"], timeout=10)
        m = re.search(r"take up ([\d.]+\s*[KMGT]?)", txt or "")
        if rc == 0 and m:
            out.append({"path": "journal (systemd)", "human": m.group(1).replace(" ", "")})
    return out


def disk_warning():
    """Texto de aviso se algum disco estiver (quase) cheio — usado nas mensagens de erro."""
    w = []
    for d in disk_usage():
        if d["total"] and (d["free"] < 50 * 1024 * 1024 or d["free"] * 100 < d["total"] * 2):
            w.append("%s com só %.1f MB livres" % (d["mount"], d["free"] / 1048576.0))
        if d["inodes"] and d["inodes_free"] * 100 < d["inodes"]:
            w.append("%s sem inodes livres (%d)" % (d["mount"], d["inodes_free"]))
    return ("\n\n⚠ DISCO CHEIO: %s — o mosquitto não consegue gravar a base de dados nem os logs. Liberta espaço primeiro."
            % "; ".join(w)) if w else ""


# ── Certificados ─────────────────────────────────────────────────────────
_cert_cache = {}


def cert_info(path):
    r = {"path": path, "exists": False}
    try:
        st = os.stat(ROOT + path)
    except OSError:
        return r
    key = (path, st.st_mtime, st.st_size)
    if key in _cert_cache:
        return dict(_cert_cache[key])
    r["exists"] = True
    try:
        with open(ROOT + path, "rb") as f:
            r["sha256"] = hashlib.sha256(f.read()).hexdigest()
    except OSError as e:
        r["error"] = e.strerror
        return r
    rc, out = run(["openssl", "x509", "-noout", "-subject", "-issuer", "-enddate", "-in", ROOT + path], timeout=10)
    if rc == 0:
        for line in out.splitlines():
            k, _, v = line.partition("=")
            if k == "subject":
                r["subject"] = v.strip()
            elif k == "issuer":
                r["issuer"] = v.strip()
            elif k == "notAfter":
                try:
                    r["not_after"] = int(ssl.cert_time_to_seconds(v.strip()))
                except ValueError:
                    pass
    else:
        try:
            d = ssl._ssl._test_decode_cert(ROOT + path)
            fmt = lambda t: ", ".join("%s=%s" % x for rdn in t for x in rdn)
            r.update(subject=fmt(d.get("subject", ())), issuer=fmt(d.get("issuer", ())),
                     not_after=int(ssl.cert_time_to_seconds(d["notAfter"])))
        except Exception as e:
            r["error"] = "não consegui ler o certificado (%s)" % e
    _cert_cache[key] = dict(r)
    return r


def tail_file(path, lines):
    try:
        with open(ROOT + path, "rb") as f:
            f.seek(0, 2)
            f.seek(max(0, f.tell() - 64000))
            return "\n".join(f.read().decode("utf-8", "replace").splitlines()[-lines:])
    except OSError as e:
        return "(não foi possível ler %s: %s)" % (path, e.strerror)


def journal(svc, lines=80, since=None):
    """Journal do serviço (desde 'since', se dado) + o ficheiro de log próprio do mosquitto, se existir."""
    if FAKE_SYSTEMD:
        out = "(simulado) últimas linhas de %s\n" % svc
    else:
        cmd = ["journalctl", "-u", svc, "--no-pager", "-o", "short-iso"] + (["--since", since] if since else ["-n", str(lines)])
        out = "\n".join(run(cmd)[1].splitlines()[-lines:]) + "\n"
    if "mosquitto" in svc:
        for lf in mosq_logfiles():
            out += "\n--- %s (últimas linhas) ---\n%s\n" % (lf, tail_file(lf, 30))
    return out


def svc_state(svc):
    rc, out = systemctl("show", "-p", "ActiveState,SubState,ActiveEnterTimestamp,LoadState", svc)
    d = dict(l.split("=", 1) for l in out.splitlines() if "=" in l)
    return {"active": d.get("ActiveState", "unknown"), "sub": d.get("SubState", ""),
            "since": d.get("ActiveEnterTimestamp", ""), "loaded": d.get("LoadState", "") != "not-found"}


_versions = {}


def tool_versions():
    if not _versions:
        rc, out = run(["mosquitto", "-h"], timeout=5)
        m = re.search(r"mosquitto version (\S+)", out)
        _versions["mosquitto"] = m.group(1) if m else None
        rc, out = run(["mediamtx", "--version"], timeout=5)
        if rc != 0 and os.path.exists("/usr/local/bin/mediamtx"):
            rc, out = run(["/usr/local/bin/mediamtx", "--version"], timeout=5)
        _versions["mediamtx"] = out.strip().splitlines()[0] if rc == 0 and out.strip() else None
        _versions["coturn"] = None
        if shutil.which("turnserver"):
            rc, out = run(["turnserver", "--version"], timeout=5)
            m = re.search(r"(\d+\.\d+\.\d+(?:\.\d+)?)", out)
            _versions["coturn"] = m.group(1) if m else None
    return dict(_versions)


# ── Aplicar configuração ─────────────────────────────────────────────────
class ApplyError(Exception):
    pass


def check_path(cfg, path):
    real = os.path.normpath(path)
    if not real.startswith("/") or ".." in path.split("/"):
        raise ApplyError("caminho inválido: %s" % path)
    if not any(real == d or real.startswith(d.rstrip("/") + "/") for d in cfg["allowed_dirs"]):
        raise ApplyError("o PK pediu para escrever em %s, fora de allowed_dirs (%s). Acrescenta a pasta em %s se for intencional."
                         % (real, ", ".join(cfg["allowed_dirs"]), CONFIG_FILE))
    return real


def check_content(cfg, path, text):
    if path.endswith((".yml", ".yaml")) and not cfg.get("allow_run_hooks"):
        if re.search(r"^\s*runOn\w*\s*:\s*\S", text, re.M):
            raise ApplyError("configuração MediaMTX com runOn* (executa comandos) recusada; activa allow_run_hooks em %s" % CONFIG_FILE)
    if path.endswith(".conf") and not cfg.get("allow_mosquitto_plugins"):
        if re.search(r"^\s*(auth_)?plugin\b", text, re.M):
            raise ApplyError("opção plugin do mosquitto recusada; activa allow_mosquitto_plugins em %s" % CONFIG_FILE)


def group_exists(name):
    try:
        import grp
        return grp.getgrnam(name).gr_gid
    except (ImportError, KeyError):
        return None


def write_file(real, text, secret, group=None):
    target = ROOT + real
    os.makedirs(os.path.dirname(target), exist_ok=True)
    tmp = target + ".pk-tmp"
    mode = 0o640 if secret else 0o644
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, mode)
    with os.fdopen(fd, "w") as f:
        f.write(text)
    os.chmod(tmp, mode)
    # ficheiros com segredos ficam do utilizador do serviço (mosquitto/mediamtx), 0640
    gid = group_exists(group) if group else None
    if gid is not None and os.geteuid() == 0:
        try:
            import pwd
            uid = pwd.getpwnam(group).pw_uid if secret else 0
        except (ImportError, KeyError):
            uid = 0
        os.chown(tmp, uid, gid)
    os.replace(tmp, target)


def read_file(real):
    try:
        with open(ROOT + real) as f:
            return f.read()
    except OSError:
        return None


COTURN_HINT = (" Para o PK gerir o coturn, corre no servidor:  sudo python3 /opt/pk-broker/pk_broker_agent.py --enable-coturn"
               " (instala o coturn e acrescenta /etc/turnserver.conf, /etc/coturn e coturn a %s)" % CONFIG_FILE)


def enable_coturn():
    """Instala o coturn (apt) e autoriza o PK a geri-lo (allowed_dirs/allowed_services). Corre-se à mão, como root."""
    need_root()
    if not shutil.which("turnserver"):
        if not shutil.which("apt-get"):
            sys.exit("turnserver não encontrado e sem apt-get — instala o coturn com o gestor de pacotes e repete.")
        log("A instalar coturn (apt)…")
        rc, out = run(["apt-get", "install", "-y", "coturn"], timeout=900)
        if rc != 0:
            run(["apt-get", "update"], timeout=900)
            rc, out = run(["apt-get", "install", "-y", "coturn"], timeout=900)
        if rc != 0:
            sys.exit("Falhou a instalação do coturn:\n" + out[-2000:])
    # pacotes Debian/Ubuntu antigos só arrancam com TURNSERVER_ENABLED=1
    dflt = ROOT + "/etc/default/coturn"
    try:
        with open(dflt) as f:
            txt = f.read()
        if not re.search(r"^\s*TURNSERVER_ENABLED=1", txt, re.M):
            txt = re.sub(r"^\s*#?\s*TURNSERVER_ENABLED=.*$", "TURNSERVER_ENABLED=1", txt, flags=re.M)
            if "TURNSERVER_ENABLED=1" not in txt:
                txt += "\nTURNSERVER_ENABLED=1\n"
            with open(dflt, "w") as f:
                f.write(txt)
    except OSError:
        pass
    cfg = load_config()
    if cfg:
        changed = False
        for d in ("/etc/turnserver.conf", "/etc/coturn"):
            if d not in cfg["allowed_dirs"]:
                cfg["allowed_dirs"].append(d)
                changed = True
        if "coturn" not in cfg["allowed_services"]:
            cfg["allowed_services"].append("coturn")
            changed = True
        if changed:
            save_config(cfg)
            print("Autorizado em %s: /etc/turnserver.conf, /etc/coturn, serviço coturn." % CONFIG_FILE)
        systemctl("restart", SERVICE)
    else:
        print("Agente ainda não emparelhado — instala-o primeiro (--install).")
    systemctl("enable", "coturn")
    print("\n✔ coturn pronto. No PK: separador TURN → activar → Guardar → Aplicar configuração.")
    print("Firewall: abre a porta TURN (3478 udp+tcp), a TLS se usares (5349 tcp) e o intervalo de relay (udp).")


# ── Let's Encrypt (certbot) ──────────────────────────────────────────────
LE_DIR = ROOT + "/etc/letsencrypt"
DOMAIN_RE = re.compile(r"^(?=.{1,253}$)(\*\.)?([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$")


def certbot_bin():
    for c in (shutil.which("certbot"), "/snap/bin/certbot", "/usr/bin/certbot"):
        if c and os.path.exists(c):
            return c
    return None


def certbot_args():
    # em testes (PK_BROKER_ROOT) o certbot escreve dentro da raiz falsa
    return ["--config-dir", LE_DIR, "--work-dir", ROOT + "/var/lib/letsencrypt", "--logs-dir", ROOT + "/var/log/letsencrypt"] if ROOT else []


def port_busy(port):
    s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    try:
        s.bind(("0.0.0.0", port))
        return False
    except OSError:
        return True
    finally:
        s.close()


def acme_hook_path():
    return os.path.join(CONFIG_DIR, "acme-deploy-%s.sh" % "mosquitto")


def write_acme_hook(a):
    """Script chamado pelo certbot após cada renovação: copia o certificado para o mosquitto e reinicia-o."""
    q = lambda x: "'" + x.replace("'", "'\\''") + "'"
    own = lambda g: "-o %s -g %s " % (g, g) if g and re.match(r"^[\w.-]+$", g) and group_exists(g) is not None else ""
    txt = """#!/bin/sh
# Gerado pelo PK broker agent — corre após cada renovação Let's Encrypt de %(name)s.
set -e
L="${RENEWED_LINEAGE:-%(live)s}"
""" % dict(name=a["cert_name"], live=LE_DIR + "/live/" + a["cert_name"])
    targets = [dict(certfile=a["certfile"], keyfile=a["keyfile"], group="mosquitto", service=a["service"])] + list(a.get("extra", []))
    for e in targets:
        txt += 'install -D -m 640 %s"$L/fullchain.pem" %s\n' % (own(e.get("group")), q(ROOT + e["certfile"]))
        txt += 'install -D -m 640 %s"$L/privkey.pem" %s\n' % (own(e.get("group")), q(ROOT + e["keyfile"]))
    for svc in dict.fromkeys(e["service"] for e in targets):
        txt += "systemctl restart %s || true\n" % q(svc)
    path = acme_hook_path()
    os.makedirs(os.path.dirname(path), mode=0o700, exist_ok=True)
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o700)
    with os.fdopen(fd, "w") as f:
        f.write(txt)
    os.chmod(path, 0o700)
    return path


def acme_obtain(cfg, a):
    """Garante que existe um certificado Let's Encrypt para os domínios pedidos (certbot certonly --keep-until-expiring).
    Devolve (fullchain, privkey, nota). Lança ApplyError se não houver certificado nenhum."""
    if not cfg.get("allow_acme", True):
        raise ApplyError("pedidos Let's Encrypt desactivados neste servidor (allow_acme em %s)" % CONFIG_FILE)
    name = a.get("cert_name") or "pk-mosquitto"
    if not re.match(r"^[\w.-]{1,64}$", name):
        raise ApplyError("nome de certificado inválido")
    domains = [d.lower() for d in a.get("domains", [])]
    if not domains or len(domains) > 20 or not all(DOMAIN_RE.match(d) and not d.startswith("*") for d in domains):
        raise ApplyError("domínios inválidos: %s" % ", ".join(domains))
    method = a.get("method", "standalone")
    for k in ("certfile", "keyfile"):
        check_path(cfg, a[k])
    for e in a.get("extra", []):   # validar antes de escrever o hook (corre como root em cada renovação)
        if e.get("service") not in cfg["allowed_services"]:
            raise ApplyError("serviço %s não está em allowed_services%s" % (e.get("service"), COTURN_HINT if e.get("service") == "coturn" else ""))
        for k in ("certfile", "keyfile"):
            check_path(cfg, e[k])
    live = LE_DIR + "/live/" + name
    bin_ = certbot_bin()
    if not bin_:
        if not shutil.which("apt-get"):
            raise ApplyError("certbot não está instalado e não há apt-get — instala o certbot à mão")
        log("A instalar certbot (apt)…")
        rc, out = run(["apt-get", "install", "-y", "certbot"], timeout=900)
        if rc != 0:
            run(["apt-get", "update"], timeout=900)
            rc, out = run(["apt-get", "install", "-y", "certbot"], timeout=900)
        bin_ = certbot_bin()
        if not bin_:
            raise ApplyError("falhou a instalação do certbot:\n" + out[-1500:])
    hook = write_acme_hook(dict(a, cert_name=name))
    cmd = [bin_, "certonly", "--non-interactive", "--agree-tos", "--keep-until-expiring", "--cert-name", name,
           "--deploy-hook", hook] + certbot_args()
    cmd += ["-m", a["email"]] if a.get("email") else ["--register-unsafely-without-email"]
    if a.get("staging"):
        cmd.append("--staging")
    if method == "webroot":
        wr = a.get("webroot", "")
        if not re.match(r"^/[\w./-]+$", wr) or ".." in wr or not os.path.isdir(ROOT + wr):
            raise ApplyError("pasta webroot inválida ou inexistente: %s" % wr)
        cmd += ["--webroot", "-w", ROOT + wr]
    else:
        if port_busy(80) and not FAKE_SYSTEMD:
            raise ApplyError("a porta 80 está ocupada (nginx/apache?) — o método standalone precisa dela livre. "
                             "Usa o método webroot com a pasta do site (ex: /var/www/html).")
        cmd.append("--standalone")
    for d in domains:
        cmd += ["-d", d]
    log("Let's Encrypt: %s" % " ".join(domains))
    rc, out = run(cmd, timeout=300)
    cert, key = read_file(live[len(ROOT):] + "/fullchain.pem"), read_file(live[len(ROOT):] + "/privkey.pem")
    tail = "\n".join(l for l in out.splitlines() if l.strip())[-2500:]
    if rc != 0:
        if cert and key and read_file(a["certfile"]):
            return cert, key, "⚠ Let's Encrypt falhou — mantém-se o certificado actual:\n" + tail
        raise ApplyError("o certbot não conseguiu obter o certificado para %s:\n%s" % (", ".join(domains), tail))
    if not cert or not key:
        raise ApplyError("o certbot terminou mas não encontrei %s/fullchain.pem" % live)
    cfg["acme_cert_name"] = name
    renewed = "not yet due" not in out.lower() and "no action taken" not in out.lower()
    return cert, key, ("certificado Let's Encrypt %s para %s" % ("obtido" if renewed else "em dia", ", ".join(domains)))


def acme_status(cfg):
    name = cfg.get("acme_cert_name")
    if not name:
        return None
    timer = "inactive"
    for t in ("certbot.timer", "snap.certbot.renew.timer"):
        if systemctl("is-active", t)[0] == 0:
            timer = t
            break
    if timer == "inactive" and os.path.exists(ROOT + "/etc/cron.d/certbot"):
        timer = "cron"
    return {"cert_name": name, "timer": timer, "live": cert_info(LE_DIR[len(ROOT):] + "/live/%s/fullchain.pem" % name)}


def apply_bundle(cfg, b):
    """Escreve os ficheiros alterados, reinicia os serviços afectados e faz rollback se algum falhar."""
    rev = b.get("rev", 0)
    plan = []  # (componente, serviço, caminho, conteúdo, secreto, grupo)
    if b.get("mosquitto"):
        mo = b["mosquitto"]
        for p, t in mo["files"].items():
            plan.append(("mosquitto", mo["service"], p, t, not p.endswith(".conf"), "mosquitto"))
    if b.get("mediamtx"):
        mm = b["mediamtx"]
        for p, t in mm["files"].items():
            plan.append(("mediamtx", mm["service"], p, t, True, "mediamtx"))
    if b.get("coturn"):
        ct = b["coturn"]
        for p, t in ct["files"].items():
            plan.append(("coturn", ct["service"], p, t, True, "turnserver"))
    for comp, svc, p, t, _, _ in plan:
        if comp == "coturn" and not any(p == d or p.startswith(d.rstrip("/") + "/") for d in cfg["allowed_dirs"]):
            raise ApplyError("o PK pediu para escrever %s, fora de allowed_dirs.%s" % (p, COTURN_HINT))
        check_path(cfg, p)
        check_content(cfg, p, t)
        if svc not in cfg["allowed_services"]:
            raise ApplyError("serviço %s não está em allowed_services (%s)%s" % (svc, CONFIG_FILE, COTURN_HINT if comp == "coturn" else ""))

    notes, changed = [], {}
    # Let's Encrypt: obtém/verifica o certificado antes de escrever a configuração que o usa
    if b.get("acme") and b.get("mosquitto"):
        a = b["acme"]
        cert, key, note = acme_obtain(cfg, a)
        notes.append(note)
        plan.append(("mosquitto", b["mosquitto"]["service"], a["certfile"], cert, True, "mosquitto"))
        plan.append(("mosquitto", b["mosquitto"]["service"], a["keyfile"], key, True, "mosquitto"))
        for e in a.get("extra", []):   # cópias para outros serviços (ex: coturn)
            if e["service"] not in cfg["allowed_services"]:
                raise ApplyError("serviço %s não está em allowed_services%s" % (e["service"], COTURN_HINT if e["service"] == "coturn" else ""))
            for k in ("certfile", "keyfile"):
                check_path(cfg, e[k])
            plan.append(("coturn", e["service"], e["certfile"], cert, True, e.get("group")))
            plan.append(("coturn", e["service"], e["keyfile"], key, True, e.get("group")))
    elif b.get("mosquitto") and cfg.get("acme_cert_name"):
        name = cfg.pop("acme_cert_name", None)
        try:   # o certbot continua a renovar, mas o hook deixa de mexer no mosquitto
            with open(acme_hook_path(), "w") as f:
                f.write("#!/bin/sh\n# Let's Encrypt desligado no PK — não copia nada para o mosquitto.\nexit 0\n")
        except OSError:
            pass
        notes.append("Let's Encrypt desligado no PK: o mosquitto deixa de receber as renovações. "
                     "Para apagar o certificado do servidor: sudo certbot delete --cert-name %s" % name)
    # mosquitto.conf tem de incluir conf.d
    if b.get("mosquitto"):
        main = b["mosquitto"]["dir"].rstrip("/") + "/mosquitto.conf"
        txt = read_file(main)
        if txt is not None and not re.search(r"^\s*include_dir\s+\S*conf\.d", txt, re.M):
            plan.append(("mosquitto", b["mosquitto"]["service"], main, txt.rstrip("\n") + "\ninclude_dir %s/conf.d\n" % b["mosquitto"]["dir"].rstrip("/"), False, None))
            notes.append("acrescentado include_dir a %s" % main)

    bdir = os.path.join(BACKUP_DIR, "rev%d-%d" % (rev, int(time.time())))
    backups = []
    for comp, svc, p, t, secret, grp_ in plan:
        old = read_file(p)
        if old == t:
            continue
        if old is not None:
            os.makedirs(bdir, mode=0o700, exist_ok=True)
            bk = os.path.join(bdir, p.strip("/").replace("/", "__"))
            with open(bk, "w") as f:
                f.write(old)
        backups.append((p, old, secret, grp_))
        write_file(p, t, secret, grp_)
        only_auth = p.endswith(("pk_passwd", "pk_acl"))
        prev = changed.get(svc)
        changed[svc] = "reload" if only_auth and prev in (None, "reload") else "restart"

    if not changed:
        return True, "Sem alterações nos ficheiros (rev %d)" % rev + ("; " + "; ".join(notes) if notes else "") + "."

    failed = []
    since = time.strftime("%Y-%m-%d %H:%M:%S")
    for svc, how in changed.items():
        if not svc_state(svc)["loaded"]:
            failed.append("%s: serviço não instalado (%s)" % (svc, "usa --enable-coturn" if svc == "coturn" else "usa --install-deps"))
            continue
        if how == "reload":
            rc, out = systemctl("reload", svc)
            if rc != 0:
                rc, out = systemctl("restart", svc)
        else:
            rc, out = systemctl("restart", svc)
        time.sleep(0 if FAKE_SYSTEMD else 3)
        if rc != 0 or systemctl("is-active", svc)[0] != 0:
            failed.append("%s não arrancou:\n%s" % (svc, journal(svc, 40, since)))

    if failed:
        for p, old, secret, grp_ in backups:
            if old is None:
                try:
                    os.remove(ROOT + p)
                except OSError:
                    pass
            else:
                write_file(p, old, secret, grp_)
        down = []
        for svc in changed:
            systemctl("restart", svc)
        time.sleep(0 if FAKE_SYSTEMD else 3)
        for svc in changed:
            if systemctl("is-active", svc)[0] != 0:
                down.append(svc)
        head = "Configuração rev %d recusada — repostos os ficheiros anteriores." % rev
        if down:
            head += ("\n\n⚠ ATENÇÃO: %s continua PARADO mesmo com a configuração anterior — o problema não vem da configuração do PK"
                     " (ex: base de dados de persistência, permissões, porta ocupada). Vê o erro abaixo." % ", ".join(down))
        else:
            head += " Os serviços voltaram a arrancar com a configuração anterior."
        return False, head + disk_warning() + "\n\n" + "\n\n".join(failed)
    msg = "Aplicada rev %d: %s." % (rev, ", ".join("%s %s" % (s, "recarregado" if h == "reload" else "reiniciado") for s, h in changed.items()))
    if notes:
        msg += " " + "; ".join(notes)
    return True, msg


# ── Agente ───────────────────────────────────────────────────────────────
class Agent:
    def __init__(self, cfg):
        self.cfg = cfg
        self.api = Api(cfg["api_url"], cfg["token"])
        self.services = list(cfg["allowed_services"])

    def status(self):
        st = {"services": {}, "tools": tool_versions(), "agent": VERSION, "uptime": self.uptime(),
              "allowed_services": self.cfg["allowed_services"], "allowed_dirs": self.cfg["allowed_dirs"]}
        for s in self.services:
            st["services"][s] = svc_state(s)
        for k, fn in (("disk", disk_usage), ("big_files", big_files), ("acme", lambda: acme_status(self.cfg)),
                      ("certs", lambda: [cert_info(p) for p in mosq_conf_values("certfile")])):
            try:
                st[k] = fn()
            except Exception as e:
                st[k + "_error"] = str(e)[:200]
        return st

    @staticmethod
    def uptime():
        try:
            with open("/proc/uptime") as f:
                return int(float(f.read().split()[0]))
        except OSError:
            return None

    def command(self, c):
        t, arg = c.get("type"), c.get("arg") or ""
        if t in ("restart", "logs") and arg not in self.cfg["allowed_services"]:
            return False, "Serviço %s não está em allowed_services (%s)." % (arg, CONFIG_FILE)
        if t == "restart":
            rc, out = systemctl("restart", arg)
            time.sleep(0 if FAKE_SYSTEMD else 2)
            ok = rc == 0 and systemctl("is-active", arg)[0] == 0
            return ok, (out.strip() or ("%s reiniciado." % arg if ok else "%s falhou:%s\n%s" % (arg, disk_warning(), journal(arg, 30))))
        if t == "logs":
            return True, journal(arg, 150)
        if t == "status":
            return True, json.dumps(self.status(), indent=2, ensure_ascii=False)
        if t == "acme_renew":
            name, bin_ = self.cfg.get("acme_cert_name"), certbot_bin()
            if not name or not bin_:
                return False, "Este servidor não tem certificado Let's Encrypt gerido pelo PK."
            rc, out = run([bin_, "renew", "--non-interactive", "--cert-name", name] + certbot_args(), timeout=300)
            return rc == 0, out.strip() or "certbot terminou (código %d)" % rc
        if t == "reapply":
            self.cfg["applied_rev"] = -1
            return True, "A configuração vai ser aplicada de novo."
        return False, "Comando desconhecido: %s" % t

    def self_update(self, info):
        path = os.path.realpath(sys.argv[0] if sys.argv and sys.argv[0].endswith(".py") else __file__)
        log("O PK pediu actualização para v%s (actual v%s)…" % (info.get("version"), VERSION))
        code = self.api.post("agent_update", {}, timeout=60, raw=True)
        if hashlib.sha256(code).hexdigest() != info.get("sha256"):
            raise RuntimeError("sha256 não confere")
        compile(code, path, "exec")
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
        os.execv(sys.executable, [sys.executable, path, "--run"])

    def run(self):
        log("Agente v%s ligado a %s" % (VERSION, self.api.url))
        first, backoff = True, 2
        results, config_result, update_error = [], None, None
        while True:
            body = {"applied_rev": self.cfg.get("applied_rev", 0), "status": self.status()}
            if first:
                body.update(host_info())
            if results:
                body["results"] = results
            if config_result:
                body["config_result"] = config_result
            if update_error:
                body["update_error"] = update_error
            try:
                r = self.api.post("agent_poll", body, timeout=60)
            except Revoked as e:
                log("Acesso revogado pelo PK (%s). Emparelha de novo para voltar a ligar." % e)
                sys.exit(EXIT_REVOKED)
            except Exception as e:
                log("Sem ligação ao PK (%s). Nova tentativa em %ss…" % (e, backoff))
                time.sleep(backoff)
                backoff = min(backoff * 2, 60)
                continue
            first, backoff = False, 2
            results, config_result, update_error = [], None, None

            if r.get("update"):
                try:
                    self.self_update(r["update"])
                except Exception as e:
                    update_error = str(e)[:200]
                    log("Actualização falhou: %s" % update_error)
                continue

            if r.get("services"):
                self.services = [s for s in r["services"] if s in self.cfg["allowed_services"]] or list(self.cfg["allowed_services"])

            for c in r.get("commands", []):
                try:
                    ok, out = self.command(c)
                except Exception as e:
                    ok, out = False, "Erro: %s" % e
                log("Comando %s %s → %s" % (c.get("type"), c.get("arg") or "", "ok" if ok else "erro"))
                results.append({"id": c["id"], "ok": ok, "output": out[-150000:]})

            want = r.get("config_rev", 0)
            if want > self.cfg.get("applied_rev", 0) or self.cfg.get("applied_rev") == -1:
                try:
                    bundle = self.api.post("agent_config", {}, timeout=60)
                    ok, msg = apply_bundle(self.cfg, bundle)
                except ApplyError as e:
                    ok, msg = False, "Configuração recusada pelo agente: %s" % e
                except Exception as e:
                    ok, msg = False, "Erro a aplicar: %s" % e
                log(msg.splitlines()[0])
                self.cfg["applied_rev"] = want
                save_config(self.cfg)
                config_result = {"rev": want, "ok": ok, "msg": msg}


# ── Instalação ───────────────────────────────────────────────────────────
def arch_asset():
    m = platform.machine().lower()
    return {"x86_64": "linux_amd64", "amd64": "linux_amd64", "aarch64": "linux_arm64", "arm64": "linux_arm64",
            "armv7l": "linux_armv7", "armv6l": "linux_armv6"}.get(m)


def install_deps():
    if shutil.which("apt-get"):
        if not shutil.which("mosquitto"):
            log("A instalar mosquitto (apt)…")
            rc, out = run(["apt-get", "install", "-y", "mosquitto", "mosquitto-clients"], timeout=900)
            if rc != 0:
                run(["apt-get", "update"], timeout=900)
                rc, out = run(["apt-get", "install", "-y", "mosquitto", "mosquitto-clients"], timeout=900)
            print(out[-2000:])
        run(["systemctl", "enable", "mosquitto"])
    else:
        print("apt-get não encontrado: instala o mosquitto com o gestor de pacotes desta distribuição.")

    if not shutil.which("mediamtx") and not os.path.exists("/usr/local/bin/mediamtx"):
        suffix = arch_asset()
        if not suffix:
            print("Arquitectura %s sem binário MediaMTX conhecido; instala à mão." % platform.machine())
            return
        log("A procurar a última versão do MediaMTX (GitHub)…")
        req = urllib.request.Request("https://api.github.com/repos/bluenviron/mediamtx/releases/latest",
                                     headers={"User-Agent": "pk-broker-agent", "Accept": "application/vnd.github+json"})
        rel = json.loads(urllib.request.urlopen(req, timeout=30).read().decode())
        asset = next((a for a in rel.get("assets", []) if a["name"].endswith(suffix + ".tar.gz")), None)
        if not asset:
            print("Não encontrei o binário %s na versão %s." % (suffix, rel.get("tag_name")))
            return
        log("A descarregar %s…" % asset["name"])
        with tempfile.TemporaryDirectory() as td:
            tgz = os.path.join(td, "m.tgz")
            with urllib.request.urlopen(asset["browser_download_url"], timeout=300) as r, open(tgz, "wb") as f:
                shutil.copyfileobj(r, f)
            with tarfile.open(tgz) as t:
                member = t.getmember("mediamtx")
                t.extract(member, td)
            shutil.copy2(os.path.join(td, "mediamtx"), "/usr/local/bin/mediamtx")
            os.chmod("/usr/local/bin/mediamtx", 0o755)
        if not group_exists("mediamtx"):
            run(["useradd", "--system", "--no-create-home", "--shell", "/usr/sbin/nologin", "mediamtx"])
        os.makedirs("/usr/local/etc", exist_ok=True)
        if not os.path.exists("/usr/local/etc/mediamtx.yml"):
            with open("/usr/local/etc/mediamtx.yml", "w") as f:
                f.write("# será substituído pelo PK\nwebrtc: true\n")
        with open("/etc/systemd/system/mediamtx.service", "w") as f:
            f.write("""[Unit]
Description=MediaMTX (RTSP/WebRTC)
After=network-online.target
Wants=network-online.target

[Service]
User=mediamtx
Group=mediamtx
ExecStart=/usr/local/bin/mediamtx /usr/local/etc/mediamtx.yml
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
""")
        run(["systemctl", "daemon-reload"])
        run(["systemctl", "enable", "--now", "mediamtx"])
        log("MediaMTX %s instalado em /usr/local/bin/mediamtx (serviço mediamtx, utilizador mediamtx)." % rel.get("tag_name"))


def install(deps):
    need_root()
    cfg = ensure_paired()
    if deps:
        install_deps()
    os.makedirs(INSTALL_DIR, mode=0o700, exist_ok=True)
    target = os.path.join(INSTALL_DIR, "pk_broker_agent.py")
    if os.path.realpath(__file__) != os.path.realpath(target):
        shutil.copy2(os.path.realpath(__file__), target)
    os.chmod(target, 0o700)
    if not shutil.which("systemctl") and not FAKE_SYSTEMD:
        print("systemd não encontrado. Acrescenta ao crontab do root:  @reboot %s %s --run" % (sys.executable, target))
        return
    os.makedirs(os.path.dirname(UNIT_FILE), exist_ok=True)
    with open(UNIT_FILE, "w") as f:
        f.write("""[Unit]
Description=PK broker agent (MQTT/WebRTC)
After=network-online.target
Wants=network-online.target

[Service]
ExecStart=%s %s --run
Restart=always
RestartSec=10
RestartPreventExitStatus=%d

[Install]
WantedBy=multi-user.target
""" % (sys.executable, target, EXIT_REVOKED))
    systemctl("daemon-reload")
    systemctl("enable", SERVICE)
    systemctl("restart", SERVICE)
    print("\n✔ Agente instalado (%s) e serviço '%s' activo." % (target, SERVICE))
    print("Regras locais de segurança: %s (allowed_dirs / allowed_services)" % CONFIG_FILE)
    print("Logs: sudo journalctl -u %s -f" % SERVICE)
    print("Remover: sudo %s %s --uninstall" % (sys.executable, target))
    if not shutil.which("mosquitto") or not (shutil.which("mediamtx") or os.path.exists("/usr/local/bin/mediamtx")):
        print("\nNota: mosquitto e/ou MediaMTX não encontrados. Para os instalar: sudo %s %s --install-deps" % (sys.executable, target))


def uninstall():
    need_root()
    if os.path.exists(UNIT_FILE):
        systemctl("disable", "--now", SERVICE)
        os.remove(UNIT_FILE)
        systemctl("daemon-reload")
        print("Serviço removido.")
    for p in (CONFIG_FILE,):
        if os.path.exists(p):
            os.remove(p)
    shutil.rmtree(INSTALL_DIR, ignore_errors=True)
    print("Agente removido. O mosquitto, o MediaMTX e os ficheiros de configuração gerados ficam como estão.")
    print("Cópias de segurança das configurações anteriores: %s" % BACKUP_DIR)


def status():
    cfg = load_config()
    if not cfg:
        print("Não emparelhado (sem %s)." % CONFIG_FILE)
        return
    print("Agente:      v%s" % VERSION)
    print("PK:          %s" % cfg.get("api_url"))
    print("Servidor:    %s (id %s)" % (cfg.get("name"), cfg.get("server_id")))
    print("Config. rev: %s" % cfg.get("applied_rev"))
    print("Pastas:      %s" % ", ".join(cfg["allowed_dirs"]))
    for s in cfg["allowed_services"] + [SERVICE]:
        st = svc_state(s)
        print("  %-18s %s %s" % (s, st["active"], "" if st["loaded"] else "(não instalado)"))
    try:
        Api(cfg["api_url"], cfg["token"]).post("agent_poll", dict(nowait=1, applied_rev=cfg.get("applied_rev", 0), **host_info()), timeout=20)
        print("Ligação:     OK")
    except Revoked as e:
        print("Ligação:     token revogado (%s)" % e)
    except Exception as e:
        print("Ligação:     falhou (%s)" % e)


def main():
    if os.name != "posix":
        sys.exit("O agente só funciona em Linux.")
    ap = argparse.ArgumentParser(description="PK Broker Agent v" + VERSION)
    g = ap.add_mutually_exclusive_group()
    g.add_argument("--install", action="store_true", help="emparelhar e instalar como serviço systemd")
    g.add_argument("--uninstall", action="store_true", help="remover o agente")
    g.add_argument("--status", action="store_true", help="mostrar estado")
    g.add_argument("--run", action="store_true", help="correr (usado pelo serviço)")
    ap.add_argument("--install-deps", action="store_true", help="instalar mosquitto (apt) e MediaMTX (GitHub)")
    ap.add_argument("--enable-coturn", action="store_true", help="instalar o coturn (apt) e autorizar o PK a geri-lo")
    ap.add_argument("--version", action="version", version="pk-broker-agent " + VERSION)
    a = ap.parse_args()
    if a.install:
        return install(a.install_deps)
    if a.uninstall:
        return uninstall()
    if a.status:
        return status()
    if a.enable_coturn:
        return enable_coturn()
    if a.install_deps:
        need_root()
        return install_deps()
    need_root()
    if a.run:
        cfg = load_config()
        if not cfg or not cfg.get("token"):
            sys.exit("Sem configuração em %s — corre o instalador do PK primeiro." % CONFIG_FILE)
    else:
        cfg = ensure_paired()
    try:
        Agent(cfg).run()
    except KeyboardInterrupt:
        log("Agente terminado.")


if __name__ == "__main__":
    main()
