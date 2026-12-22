#!/usr/bin/env python3
"""Ferramentas de sistema simuladas para tests/aiimage/test_recipes.py (um só script, chamado por links com o nome
de cada ferramenta). Estado em $PK_AIIMAGE_TEST_STATE (JSON); ficheiros de sistema em $PK_AIIMAGE_SYSROOT.
Nunca toca no sistema real."""
import json
import os
import re
import sys

STATE = os.environ["PK_AIIMAGE_TEST_STATE"]
ROOT = os.environ["PK_AIIMAGE_SYSROOT"]
REAL_PY = os.environ.get("PK_AIIMAGE_TEST_REALPY", "/usr/bin/python3")
KNOWN = {"ca-certificates": "20240203", "curl": "8.5.0", "gnupg": "2.4.4", "docker-ce": "5:27.3.1-1", "docker-ce-cli": "5:27.3.1-1",
         "containerd.io": "1.7.22-1", "docker-buildx-plugin": "0.17.1-1", "docker-compose-plugin": "2.29.7-1",
         "nvidia-container-toolkit": "1.17.3-1", "nvidia-container-toolkit-base": "1.17.3-1", "libnvidia-container1": "1.17.3-1",
         "libnvidia-container-tools": "1.17.3-1", "nvidia-driver-560": "560.35.03-0", "docker.io": "24.0.7"}
REPO = {"docker-ce": "docker", "docker-ce-cli": "docker", "containerd.io": "docker", "docker-buildx-plugin": "docker",
        "docker-compose-plugin": "docker", "nvidia-container-toolkit": "nvidia-container-toolkit"}
DEPS = {"nvidia-container-toolkit": ["nvidia-container-toolkit-base", "libnvidia-container1", "libnvidia-container-tools"]}


def load():
    try:
        with open(STATE) as f:
            return json.load(f)
    except (OSError, ValueError):
        return {}


def save(s):
    with open(STATE, "w") as f:
        json.dump(s, f)


def log_call(s, name, argv):
    s.setdefault("calls", []).append([name] + argv)


def repo_ok(p):
    r = REPO.get(p)
    return not r or os.path.exists(ROOT + "/etc/apt/sources.list.d/%s.list" % r)


def apt(argv, s):
    args, i = [], 0
    while i < len(argv):
        a = argv[i]
        if a == "-o":
            i += 2
            continue
        if not a.startswith("-"):
            args.append(a)
        i += 1
    sim = "-s" in argv
    cmd, pkgs = (args[0], args[1:]) if args else ("", [])
    inst = s.setdefault("pkgs", {})
    if cmd == "update":
        print("Reading package lists... Done")
        return 0
    if cmd == "install":
        todo = []
        for p in pkgs:
            if p not in KNOWN or not repo_ok(p):
                print("E: Unable to locate package %s" % p, file=sys.stderr)
                return 100
            for q in [p] + DEPS.get(p, []) + (["nvidia-driver-560"] if p == "nvidia-container-toolkit" and os.environ.get("PK_AIIMAGE_TEST_APT_DRIVER") else []):
                if q not in inst and q not in todo:
                    todo.append(q)
        if sim:
            for q in todo:
                print("Inst %s (%s Ubuntu:24.04/noble [amd64])" % (q, KNOWN[q]))
            return 0
        for q in todo:
            inst[q] = KNOWN[q]
            print("Setting up %s (%s) ..." % (q, KNOWN[q]))
        if "docker-ce" in todo:
            s.setdefault("units", {})["docker"] = ["enabled", "active"]
            s.setdefault("groups_exist", []).append("docker")
        return 0
    if cmd == "remove":
        for p in pkgs:
            inst.pop(p, None)
            for q in DEPS.get(p, []):
                inst.pop(q, None)
            if p == "docker-ce":
                s.get("units", {}).pop("docker", None)
        return 0
    return 1


def main():
    name = os.path.basename(sys.argv[0])
    argv = sys.argv[1:]
    s = load()
    if name == "python3.99":
        return fake_python(argv)
    log_call(s, name, argv)
    rc = 0
    try:
        if name == "sudo":
            if argv and argv[0] == "-n":
                argv = argv[1:]
            if os.environ.get("PK_AIIMAGE_TEST_SUDO_DENY"):
                print("sudo: a password is required", file=sys.stderr)
                return 1
            save(s)
            os.execvp(argv[0], argv)
        elif name == "apt-get":
            rc = apt(argv, s)
        elif name == "dpkg-query":
            p = argv[-1]
            v = s.get("pkgs", {}).get(p)
            if v:
                sys.stdout.write("install ok installed %s" % v)
            else:
                print("dpkg-query: no packages found matching %s" % p, file=sys.stderr)
                rc = 1
        elif name == "systemctl" and argv[0] == "--user":   # serviços do utilizador: a unidade existe se o ficheiro existir
            cmd, unit = argv[1], argv[-1]
            uu = s.setdefault("user_units", {})
            there = os.path.exists(os.path.expanduser("~/.config/systemd/user/%s.service" % unit))
            if os.environ.get("PK_AIIMAGE_TEST_NO_USER_BUS"):
                print("Failed to connect to bus: No medium found", file=sys.stderr)
                rc = 1
            elif cmd == "is-active":
                print(uu.get(unit, "inactive"))
                rc = 0 if uu.get(unit) == "active" else 3
            elif cmd in ("start", "restart", "enable"):
                rc = 0 if there else 5
                if there:
                    uu[unit] = "active"
            elif cmd == "disable":
                uu.pop(unit, None)
        elif name == "systemctl":
            cmd, unit = argv[0], argv[-1]
            u = s.setdefault("units", {}).get(unit)
            if cmd == "is-enabled":
                print(u[0] if u else "not-found")
                rc = 0 if u and u[0] == "enabled" else 1
            elif cmd == "is-active":
                print(u[1] if u else "inactive")
                rc = 0 if u and u[1] == "active" else 3
            elif cmd == "enable":
                if not u:
                    print("Failed to enable unit: Unit file %s.service does not exist." % unit, file=sys.stderr)
                    rc = 1
                else:
                    s["units"][unit] = ["enabled", "active"]
            elif cmd == "restart":
                if not u:
                    rc = 5
                else:
                    s["restarts"] = s.get("restarts", 0) + 1
                    try:
                        with open(ROOT + "/etc/docker/daemon.json") as f:
                            s["runtimes"] = sorted((json.load(f).get("runtimes") or {}))
                    except (OSError, ValueError):
                        s["runtimes"] = []
        elif name == "docker":
            if "docker-ce" not in s.get("pkgs", {}):
                print("docker: command not found", file=sys.stderr)
                return 127
            if argv == ["--version"]:
                print("Docker version 27.3.1, build ce12230")
            elif argv[:2] == ["compose", "version"]:
                print("Docker Compose version v2.29.7")
            elif argv[:1] == ["info"]:
                if (s.get("units", {}).get("docker") or ["", ""])[1] != "active":
                    rc = 1
                else:
                    print(json.dumps({r: {} for r in ["runc"] + s.get("runtimes", [])}))
            elif argv[:1] == ["ps"]:
                print("\n".join(s.get("containers", [])))
        elif name == "nvidia-ctk":
            if "nvidia-container-toolkit" not in s.get("pkgs", {}):
                return 127
            if argv == ["--version"]:
                print("NVIDIA Container Toolkit CLI version 1.17.3\ncommit: 16f37fcafcbdaf41f1de43d8bff2c1b1c4e0b0ab")
            elif argv[:2] == ["runtime", "configure"]:
                cfg = [a.split("=", 1)[1] for a in argv if a.startswith("--config=")][0]
                try:
                    with open(cfg) as f:
                        d = json.load(f)
                except (OSError, ValueError):
                    d = {}
                d.setdefault("runtimes", {})["nvidia"] = {"args": [], "path": "nvidia-container-runtime"}
                os.makedirs(os.path.dirname(cfg), exist_ok=True)
                with open(cfg, "w") as f:
                    json.dump(d, f, indent=4)
                print("INFO Wrote updated config to %s" % cfg)
        elif name == "usermod":
            s.setdefault("groups", []).append(argv[argv.index("-aG") + 1])
        elif name == "gpasswd":
            g = argv[-1]
            s["groups"] = [x for x in s.get("groups", []) if x != g]
        elif name == "id":
            print(" ".join(["tester"] + s.get("groups", [])))
        else:
            rc = 2
    finally:
        save(s)
    return rc


# ── interpretador simulado: venv sem ensurepip e um "pip" que só regista pacotes ──
WRAP = """#!%(py)s
import os, sys
sys.argv[0] = %(me)r
os.environ["PK_AIIMAGE_TEST_VENV"] = %(venv)r
exec(open(%(fake)r).read())
"""


def fake_python(argv):
    if argv[:2] == ["-m", "venv"]:
        p = argv[2]
        os.makedirs(p + "/bin", exist_ok=True)
        os.makedirs(p + "/site/pip", exist_ok=True)
        with open(p + "/site/pip/__init__.py", "w") as f:
            f.write("__version__ = '24.2'\n")
        meta(p, "pip", "24.2")
        with open(p + "/bin/python", "w") as f:
            f.write(WRAP % {"py": REAL_PY, "me": p + "/bin/python", "venv": p, "fake": os.path.abspath(__file__)})
        os.chmod(p + "/bin/python", 0o755)
        return 0
    if argv[:2] == ["-c", "import ensurepip"]:
        return 0
    os.execv(REAL_PY, [REAL_PY] + argv)


def meta(venv, name, ver):
    d = "%s/site/%s-%s.dist-info" % (venv, name.replace("-", "_"), ver)
    os.makedirs(d, exist_ok=True)
    with open(d + "/METADATA", "w") as f:
        f.write("Metadata-Version: 2.1\nName: %s\nVersion: %s\n" % (name, ver))


MODS = {"opencv-python-headless": "cv2", "opencv-python": "cv2", "opencv-contrib-python-headless": "cv2", "opencv-contrib-python": "cv2"}


def pip(venv, argv):
    s = load()
    log_call(s, "pip", argv)
    save(s)
    cmd, rest = argv[0], argv[1:]
    index = None
    specs = []
    i = 0
    while i < len(rest):
        a = rest[i]
        if a in ("--index-url", "--find-links"):
            index = rest[i + 1] if a == "--index-url" else index
            i += 2
            continue
        if not a.startswith("-"):
            specs.append(a)
        i += 1
    if os.environ.get("PK_AIIMAGE_TEST_PIP_FAIL") and any(x.startswith(os.environ["PK_AIIMAGE_TEST_PIP_FAIL"]) for x in specs):
        print("ERROR: No matching distribution found", file=sys.stderr)
        return 1
    for spec in specs:
        m = re.match(r"^([A-Za-z0-9._\-]+)(\[[^\]]*\])?(.*)$", spec)
        name = m.group(1)
        mod = MODS.get(name, name.lower().replace("-", "_"))
        if cmd == "uninstall":
            import shutil
            for n in os.listdir(venv + "/site"):
                if n.startswith(name.replace("-", "_") + "-") and n.endswith(".dist-info"):
                    shutil.rmtree(venv + "/site/" + n)
            shutil.rmtree(venv + "/site/" + mod, ignore_errors=True)
            print("Successfully uninstalled %s" % name)
            continue
        vm = re.search(r"(?:>=|==|~=)([0-9][0-9.]*)", m.group(3))
        ver = vm.group(1) if vm else "1.0.0"
        cu = re.search(r"/whl/(cu\d+|cpu)$", index or "")
        if name in ("torch", "torchvision") and cu:
            ver += "+" + cu.group(1)
        meta(venv, name, ver)
        os.makedirs(venv + "/site/" + mod, exist_ok=True)
        body = "__version__ = %r\n" % ver
        if mod == "torch":
            on = bool(cu and cu.group(1) != "cpu")
            body += ("class cuda:\n    is_available = staticmethod(lambda: %r)\n    device_count = staticmethod(lambda: 1)\n"
                     "    get_device_name = staticmethod(lambda i: 'NVIDIA RTX 4090')\nclass version:\n    cuda = %r\n") % (on, "12.4" if on else None)
        with open(venv + "/site/%s/__init__.py" % mod, "w") as f:
            f.write(body)
        print("Successfully installed %s-%s" % (name, ver))
    return 0


if os.environ.get("PK_AIIMAGE_TEST_VENV") and sys.argv[0].endswith("/bin/python"):   # python de um ambiente simulado
    _v = os.environ.pop("PK_AIIMAGE_TEST_VENV")
    _a = sys.argv[1:]
    if _a[:2] == ["-m", "pip"]:
        sys.exit(pip(_v, _a[2:]))
    os.environ["PYTHONPATH"] = _v + "/site"
    os.execv(REAL_PY, [REAL_PY] + _a)
elif __name__ == "__main__":
    sys.exit(main())
