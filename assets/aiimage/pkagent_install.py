# -*- coding: utf-8 -*-
"""Gestão da instalação do agente: serviço systemd (utilizador ou sistema), remoção e estado.

O serviço usa KillMode=process: parar/reiniciar o serviço só termina o supervisor (que termina o agente filho);
os trabalhos do pkagent_tasks continuam. Os serviços de utilizador instalados antes disto são corrigidos no
arranque do agente (check_unit); os de sistema precisam de reinstalação com sudo (o estado aparece no PK).
"""
import os
import pwd
import shutil
import subprocess
import sys

import pk_aiimage_agent as boot

SYSTEM_UNIT = "/etc/systemd/system/%s.service" % boot.SERVICE


def is_root():
    return os.geteuid() == 0


def current_user():
    try:
        return pwd.getpwuid(os.getuid()).pw_name
    except KeyError:
        import getpass
        return getpass.getuser()


def user_unit():
    return os.path.join(boot.HOME, ".config", "systemd", "user", "%s.service" % boot.SERVICE)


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


def service_lines(target):
    return ("ExecStart=%s %s --run\nRestart=always\nRestartSec=10\nRestartPreventExitStatus=%d\n"
            "KillMode=process\n" % (sys.executable, target, boot.EXIT_REVOKED))


def install(user=None, create_user=False):
    me = current_user()
    user = user or (None if boot.placeholder(boot.RUN_AS) else boot.RUN_AS)
    system = is_root()
    if not user and system:
        user = os.environ.get("SUDO_USER") or "root"
    user = user or me
    src = os.path.realpath(boot.__file__)
    if user != me and not system:
        sys.exit("Para instalar para o utilizador '%s' usa sudo:\n  sudo %s %s --install --user %s"
                 % (user, sys.executable, src, user))
    pw = target_pw(user, create_user) if system else None
    if pw:
        boot.set_home(pw.pw_dir)
        makedirs_owned(boot.CONFIG_DIR, pw)
        makedirs_owned(boot.INSTALL_DIR, pw)
    cfg = boot.ensure_paired()
    os.makedirs(boot.INSTALL_DIR, mode=0o700, exist_ok=True)
    target = boot.stable_path()
    if src != os.path.realpath(target):   # o supervisor estável leva sempre os módulos embebidos
        boot.write_stable(src, boot.bundle_files() or boot.sibling_files(os.path.dirname(src)))
    os.chmod(target, 0o700)
    if pw:
        chown_tree(boot.CONFIG_DIR, pw)
        chown_tree(boot.INSTALL_DIR, pw)
    print("Agente instalado para '%s' em %s (servidor \"%s\")" % (user, target, cfg.get("name")))

    if not shutil.which("systemctl"):
        print("\nsystemd não encontrado. Para arrancar com a máquina, adiciona ao crontab (%s):"
              % ("sudo crontab -u %s -e" % user if system else "crontab -e"))
        print("  @reboot %s %s --run >> %s/agent.log 2>&1" % (sys.executable, target, boot.CONFIG_DIR))
        return
    if system:
        unit = ("[Unit]\nDescription=PK AI image agent (%s)\nAfter=network-online.target\nWants=network-online.target\n\n"
                "[Service]\nUser=%s\nGroup=%s\nWorkingDirectory=%s\nEnvironment=HOME=%s\n%s\n[Install]\nWantedBy=multi-user.target\n"
                % (user, user, grp_name(pw.pw_gid), pw.pw_dir, pw.pw_dir, service_lines(target)))
        up = SYSTEM_UNIT
    else:
        unit = ("[Unit]\nDescription=PK AI image agent\nAfter=network-online.target\nWants=network-online.target\n\n"
                "[Service]\n%s\n[Install]\nWantedBy=default.target\n" % service_lines(target))
        up = user_unit()
        os.makedirs(os.path.dirname(up), exist_ok=True)
    with open(up, "w") as f:
        f.write(unit)
    systemctl(system, "daemon-reload")
    systemctl(system, "enable", boot.SERVICE)
    systemctl(system, "restart", boot.SERVICE)
    if systemctl(system, "is-active", boot.SERVICE).stdout.strip() not in ("active", "activating"):
        sys.exit("Não foi possível arrancar o serviço. Corre em primeiro plano: %s %s --run" % (sys.executable, target))
    print("\n✔ Serviço '%s' a correr como '%s'." % (boot.SERVICE, user))
    worker = os.path.join(boot.CURRENT_LINK, boot.WORKER_NAME)
    print("Trabalhos e plugins (correm à parte; não são interrompidos por actualizações):")
    print("  python3 %s run --name NOME -- comando …" % worker)
    print("  python3 %s plugins" % worker)
    if system:
        print("Ver logs:  sudo journalctl -u %s -f" % boot.SERVICE)
        print("Remover:   sudo %s %s --uninstall --user %s" % (sys.executable, target, user))
    else:
        linger = subprocess.run(["loginctl", "show-user", user, "-p", "Linger"], stdout=subprocess.PIPE,
                                stderr=subprocess.DEVNULL, universal_newlines=True)
        if "Linger=yes" not in (linger.stdout or ""):
            print("Para o agente correr sem sessão iniciada (após reboot): sudo loginctl enable-linger %s" % user)
        print("Ver logs:  journalctl --user -u %s -f" % boot.SERVICE)
        print("Remover:   %s %s --uninstall" % (sys.executable, target))


def uninstall(user=None):
    system = is_root()
    if system:
        user = user or (None if boot.placeholder(boot.RUN_AS) else boot.RUN_AS) or os.environ.get("SUDO_USER") or "root"
        try:
            boot.set_home(pwd.getpwnam(user).pw_dir)
        except KeyError:
            pass
        if shutil.which("systemctl") and os.path.exists(SYSTEM_UNIT):
            systemctl(True, "disable", "--now", boot.SERVICE)
            os.remove(SYSTEM_UNIT)
            systemctl(True, "daemon-reload")
            print("Serviço de sistema removido.")
    elif shutil.which("systemctl") and os.path.exists(user_unit()):
        systemctl(False, "disable", "--now", boot.SERVICE)
        os.remove(user_unit())
        systemctl(False, "daemon-reload")
        print("Serviço do utilizador removido.")
    for f in (boot.CONFIG_FILE, boot.STATE_FILE):
        if os.path.exists(f):
            os.remove(f)
            print("Removido", f)
    for d in (boot.RELEASES_DIR, boot.PACKAGES_DIR):
        shutil.rmtree(d, ignore_errors=True)
    for f in (boot.stable_path(), boot.CURRENT_LINK):
        try:
            os.remove(f)
        except OSError:
            pass
    print("Feito (ficam %s e %s, com os registos dos trabalhos e os dados). No PK podes remover este servidor."
          % (boot.JOBS_DIR, boot.DATA_DIR))


def unit_path():
    if os.path.exists(user_unit()):
        return "user", user_unit()
    if os.path.exists(SYSTEM_UNIT):
        return "system", SYSTEM_UNIT
    return ("none", None)


def report():
    mode, up = unit_path()
    km = None
    if up:
        try:
            with open(up) as f:
                km = "process" if "KillMode=process" in f.read() else "control-group"
        except OSError:
            pass
    return {"mode": mode, "kill_mode": km, "systemd": bool(os.environ.get("INVOCATION_ID"))}


def check_unit():
    """Serviço de utilizador antigo (sem KillMode=process): corrige-o para os trabalhos sobreviverem a reinícios."""
    mode, up = unit_path()
    if mode != "user":
        return
    try:
        with open(up) as f:
            txt = f.read()
        if "KillMode=" in txt or "[Service]\n" not in txt:
            return
        boot.atomic_write(up, txt.replace("[Service]\n", "[Service]\nKillMode=process\n", 1), 0o644)
        systemctl(False, "daemon-reload")
        boot.log("Serviço actualizado com KillMode=process (os trabalhos sobrevivem a reinícios do serviço).")
    except OSError as e:
        boot.log("Não foi possível actualizar o serviço: %s" % e)


def status():
    import pkagent_comm
    import pkagent_packages
    import pkagent_plugins
    import pkagent_tasks
    cfg = boot.load_config()
    if not cfg:
        print("Não emparelhado (sem %s)." % boot.CONFIG_FILE)
        return
    st = boot.load_state()
    print("Agente:    v%s" % boot.VERSION)
    print("Release:   actual %s · anterior %s · pendente %s" % (st.get("current"), st.get("previous"),
                                                                 (st.get("pending") or {}).get("version")))
    if st["failed"]:
        print("Falhadas:  " + "; ".join("%s (%s)" % kv for kv in st["failed"].items()))
    print("Assinatura: %s" % ("chave fixada" if cfg.get("release_pubkey") else "SEM chave (re-emparelha)"))
    print("PK:        %s" % cfg.get("api_url"))
    print("Servidor:  %s (id %s)" % (cfg.get("name"), cfg.get("server_id")))
    r = report()
    print("Serviço:   %s%s" % (r["mode"], " · KillMode=%s" % r["kill_mode"] if r["kill_mode"] else ""))
    pk = pkagent_packages.report()
    print("Pacotes:   %s" % (", ".join("%s %s%s" % (n, e["version"], "" if e["active"] else " (inactivo)") for n, e in pk.items()) or "nenhum"))
    print("Plugins:   %s" % (", ".join(p["id"] for p in pkagent_plugins.report()) or "nenhum"))
    print("Trabalhos: %d em curso" % len(pkagent_tasks.running_jobs()))
    try:
        pkagent_comm.status_ping(cfg)
        print("Ligação:   OK")
    except boot.Revoked as e:
        print("Ligação:   token revogado (%s)" % e)
    except Exception as e:
        print("Ligação:   falhou (%s)" % e)
