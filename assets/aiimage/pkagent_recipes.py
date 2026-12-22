# -*- coding: utf-8 -*-
"""Installation Manager do agente: receitas de instalação declarativas, assinadas pelo PK.

Uma receita (JSON) declara requisitos, parâmetros, dependências (outras receitas), as operações que está
autorizada a usar, os passos, as verificações finais e o procedimento de recuperação. Não há execução
arbitrária: cada passo é uma operação implementada AQUI (OPS) e cada verificação um teste daqui (CHECKS);
os argumentos passam por expressões regulares e listas fechadas (repositórios, índices pip, serviços, grupos,
probes), e todos os comandos são listas argv construídas por este código — nunca uma linha de shell.

Modos: dry_run (só verifica e planeia, não altera nada) · apply (instala; idempotente: cada passo verifica
primeiro e salta se já estiver feito; verifica depois de cada passo e no fim) · verify (só as verificações) ·
recover (desfaz, em ordem inversa, o que uma instalação anterior registou no diário, para as operações que a
receita declara em recover.undo).

Nunca instala/actualiza drivers NVIDIA nem o kernel: os pacotes apt são filtrados (FORBIDDEN_APT) e antes de
instalar simula-se a transacção (apt-get -s) e recusa-se se mexer em algum desses pacotes.

Operações privilegiadas usam `sudo -n` (sem password; falha com mensagem clara se não estiver configurado) ou
correm directamente se o agente for root. Cada operação corre num processo próprio (pkagent_tasks), não no
agente: `python3 pkagent_recipes.py exec <id>`.

Variáveis só para testes: PK_AIIMAGE_SYSROOT (prefixo dos ficheiros de sistema), PK_AIIMAGE_TEST_DOWNLOADS
(pasta com as transferências, por sha1 do URL), PK_AIIMAGE_PIP_FIND_LINKS (pip --no-index --find-links).
"""
import base64
import hashlib
import json
import os
import pwd
import re
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.request

if __name__ == "__main__":
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import pk_aiimage_agent as boot   # noqa: E402
import pkagent_tasks              # noqa: E402

PRODUCT = "pk-aiimage-recipe"
SHELL_PRODUCT = "pk-shell-agent"   # instalador da Shell remota, assinado pelo PK para uma instalação concreta
SHELL_UNIT = "pk-shell-agent"
MODES = ("dry_run", "apply", "verify", "recover")
NAME = re.compile(r"^[a-z][a-z0-9_\-]{0,39}$")
RID = re.compile(r"^[a-z][a-z0-9\-]{1,39}$")
VER = re.compile(r"^\d+(\.\d+){1,3}$")
APT_NAME = re.compile(r"^[a-z0-9][a-z0-9+.\-]{1,62}$")
PIP_SPEC = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._\-]{0,63}(\[[A-Za-z0-9,_\-]{1,60}\])?"
                      r"((==|>=|<=|~=|!=|<|>)[A-Za-z0-9.*+!\-]{1,40}(,(==|>=|<=|~=|!=|<|>)[A-Za-z0-9.*+!\-]{1,40})?)?$")
# Nunca: drivers NVIDIA, módulos do kernel, kernel
FORBIDDEN_APT = re.compile(r"^(linux-(image|headers|modules|generic|signed|kernel|firmware|lowlatency|hwe)|nvidia-(driver|dkms|kernel|headless|utils|"
                           r"compute-utils|firmware|fabricmanager|settings|prime|[0-9])|libnvidia-(gl|compute|extra|decode|encode|fbc|cfg|common|ifr)|"
                           r"cuda-drivers|xserver-xorg-video-nvidia|firmware-nvidia|dkms$)")
REPOS = ("docker", "nvidia-container-toolkit")
PIP_INDEXES = {"pytorch-cpu": "https://download.pytorch.org/whl/cpu", "pytorch-cu118": "https://download.pytorch.org/whl/cu118",
               "pytorch-cu121": "https://download.pytorch.org/whl/cu121", "pytorch-cu124": "https://download.pytorch.org/whl/cu124",
               "pytorch-cu126": "https://download.pytorch.org/whl/cu126", "pytorch-cu128": "https://download.pytorch.org/whl/cu128"}
CUDA_VARIANTS = (("cu128", "12.8"), ("cu126", "12.6"), ("cu124", "12.4"), ("cu121", "12.1"), ("cu118", "11.8"))
UNITS = ("docker", "containerd")
GROUPS = ("docker", "video", "render")
TOOLS = {"docker": ["docker", "--version"], "docker-compose": ["docker", "compose", "version"], "containerd": ["containerd", "--version"],
         "nvidia-ctk": ["nvidia-ctk", "--version"], "nvidia-container-cli": ["nvidia-container-cli", "--version"]}
# probes: código fixo deste ficheiro, corrido com o Python do ambiente; imprime um JSON
PROBES = {
    "pip": "import json, pip; print(json.dumps({'version': pip.__version__}))",
    "torch": ("import json, torch\nc = torch.cuda.is_available()\n"
              "print(json.dumps({'version': torch.__version__, 'cuda': c, 'cuda_version': torch.version.cuda,"
              " 'devices': torch.cuda.device_count() if c else 0, 'device0': torch.cuda.get_device_name(0) if c else None}))"),
    "cv2": "import json, cv2; print(json.dumps({'version': cv2.__version__, 'cuda_devices': getattr(getattr(cv2, 'cuda', None), 'getCudaEnabledDeviceCount', lambda: 0)()}))",
    "transformers": "import json, transformers, huggingface_hub; print(json.dumps({'version': transformers.__version__, 'hub': huggingface_hub.__version__}))",
    "minio": "import json, minio; print(json.dumps({'version': minio.__version__}))",
}
PARAM_TYPES = ("name", "choice", "bool", "python", "cuda")
OPS = {}       # nome → (privilegiada, validar args)
CHECKS = {}
OPDOC = {"apt_repo": "adicionar um repositório apt conhecido", "apt_install": "instalar pacotes apt (nunca drivers/kernel)",
         "systemd_enable": "activar e arrancar um serviço conhecido", "service_restart": "reiniciar um serviço conhecido",
         "group_add": "juntar o utilizador do agente a um grupo conhecido", "nvidia_ctk_runtime": "configurar o runtime NVIDIA no Docker",
         "venv_create": "criar um ambiente virtual Python em data/envs", "pip_install": "instalar pacotes pip num ambiente do PK",
         "pk_shell_agent": "instalar o agente da Shell remota (assinado pelo PK, com aprovação de um administrador)"}


class RecipeError(Exception):
    pass


def sysroot(path):
    return (os.environ.get("PK_AIIMAGE_SYSROOT") or "") + path


def envs_dir():
    return os.path.join(boot.DATA_DIR, "envs")


def installs_dir():
    return os.path.join(boot.INSTALL_DIR, "installs")


def agent_user():
    return pwd.getpwuid(os.getuid()).pw_name


# ══════════ validação (também usada pelo PK: `python3 pkagent_recipes.py validate ficheiro.json`) ══════════
def _str_list(v, rx, what, n=40):
    if not isinstance(v, list) or not v or len(v) > n or not all(isinstance(x, str) for x in v):
        raise RecipeError("%s: lista de 1 a %d textos" % (what, n))
    for x in v:
        if "{" not in x and not rx.match(x):
            raise RecipeError("%s: valor inválido %r" % (what, x))
    return v


def _args_ok(op, a):
    """Valida a forma dos argumentos (antes de substituir parâmetros; depois volta a validar-se em resolve)."""
    keys = {"apt_repo": {"repo"}, "apt_install": {"packages"}, "systemd_enable": {"unit"}, "service_restart": {"unit", "allow_running_containers"},
            "group_add": {"group"}, "nvidia_ctk_runtime": {"engine"}, "venv_create": {"name", "python"},
            "pip_install": {"venv", "packages", "index", "upgrade"},
            "dpkg_installed": {"packages"}, "dpkg_absent": {"packages"}, "command": {"tool", "min_version"}, "service_active": {"unit"},
            "group_member": {"group"}, "docker_runtime": {"name"}, "venv_ok": {"venv"}, "pip_installed": {"venv", "packages"},
            "python_probe": {"venv", "probe", "expect"},
            "pk_shell_agent": set(), "shell_agent_active": set()}[op]
    if not isinstance(a, dict) or set(a) - keys:
        raise RecipeError("%s: argumentos não permitidos: %s" % (op, sorted(set(a or {}) - keys)))


def _concrete(op, a):
    """Validação final dos argumentos já com os parâmetros substituídos."""
    def one(v, allowed, what):
        if v not in allowed:
            raise RecipeError("%s: %s %r não é permitido (%s)" % (op, what, v, ", ".join(allowed)))
    if op == "apt_repo":
        one(a.get("repo"), REPOS, "repositório")
    elif op in ("apt_install", "dpkg_installed", "dpkg_absent"):
        _str_list(a.get("packages"), APT_NAME, op + ".packages")
        bad = [p for p in a["packages"] if FORBIDDEN_APT.match(p)]
        if bad and op == "apt_install":
            raise RecipeError("pacotes proibidos (drivers NVIDIA/kernel nunca são instalados pelo PK): %s" % ", ".join(bad))
    elif op in ("systemd_enable", "service_restart", "service_active"):
        one(a.get("unit"), UNITS, "serviço")
    elif op in ("group_add", "group_member"):
        one(a.get("group"), GROUPS, "grupo")
    elif op == "nvidia_ctk_runtime":
        one(a.get("engine"), ("docker",), "motor")
    elif op == "docker_runtime":
        one(a.get("name"), ("nvidia",), "runtime")
    elif op == "venv_create":
        if not NAME.match(str(a.get("name", ""))):
            raise RecipeError("venv_create: nome de ambiente inválido")
        if not re.match(r"^python3(\.\d{1,2})?$", str(a.get("python") or "python3")):
            raise RecipeError("venv_create: interpretador inválido (python3 ou python3.X)")
    elif op in ("pip_install", "pip_installed"):
        if not NAME.match(str(a.get("venv", ""))):
            raise RecipeError("%s: ambiente inválido" % op)
        _str_list(a.get("packages"), PIP_SPEC, op + ".packages")
        if a.get("index") is not None:
            one(a["index"], sorted(PIP_INDEXES), "índice pip")
    elif op in ("venv_ok", "python_probe"):
        if not NAME.match(str(a.get("venv", ""))):
            raise RecipeError("%s: ambiente inválido" % op)
        if op == "python_probe":
            one(a.get("probe"), sorted(PROBES), "probe")
            if not isinstance(a.get("expect", {}), dict):
                raise RecipeError("python_probe.expect tem de ser um objecto")
    elif op == "command":
        one(a.get("tool"), sorted(TOOLS), "ferramenta")
        if a.get("min_version") is not None and not VER.match(str(a["min_version"])):
            raise RecipeError("command.min_version inválida")


def validate(r):
    """Erros de estrutura da receita (lista vazia = válida)."""
    errs = []

    def err(m):
        errs.append(m)
    if not isinstance(r, dict):
        return ["a receita tem de ser um objecto JSON"]
    allowed = {"id", "version", "title", "description", "requires", "params", "depends", "privileged", "operations", "steps", "verify",
               "recover", "notes"}
    if set(r) - allowed:
        err("campos desconhecidos: %s" % sorted(set(r) - allowed))
    if not RID.match(str(r.get("id", ""))):
        err("id inválido (minúsculas, números e -)")
    if not VER.match(str(r.get("version", ""))):
        err("version inválida")
    if not isinstance(r.get("title"), str) or not r["title"].strip():
        err("falta title")
    params = r.get("params") or {}
    if not isinstance(params, dict):
        err("params tem de ser um objecto")
        params = {}
    for k, p in params.items():
        if not NAME.match(k) or not isinstance(p, dict) or p.get("type") not in PARAM_TYPES:
            err("parâmetro %s inválido (tipos: %s)" % (k, ", ".join(PARAM_TYPES)))
            continue
        if p["type"] == "choice" and not (isinstance(p.get("choices"), list) and all(isinstance(c, str) and NAME.match(c) for c in p["choices"])):
            err("parâmetro %s: choices inválidas" % k)
        try:
            norm_param(p, p.get("default"))
        except RecipeError as e:
            err("parâmetro %s: default inválido (%s)" % (k, e))
    ops = r.get("operations") if isinstance(r.get("operations"), list) else []
    unknown = [o for o in ops if o not in OPS]
    if not ops or unknown:
        err("operations não autorizadas: %s (só %s)" % (", ".join(map(str, unknown)) or "nenhuma", ", ".join(sorted(OPS))))
        ops = [o for o in ops if o in OPS]
    priv = any(OPS[o][0] for o in ops)
    if bool(r.get("privileged")) != priv:
        err("privileged tem de ser %s (operações %s)" % ("true" if priv else "false", "privilegiadas" if priv else "sem privilégios"))
    steps = r.get("steps")
    if not isinstance(steps, list) or not steps or len(steps) > 30:
        err("steps: 1 a 30 passos")
        steps = []
    ids = set()
    for i, s in enumerate(steps):
        where = "passo %d" % (i + 1)
        if not isinstance(s, dict) or set(s) - {"id", "op", "args", "title", "only_if_changed", "when"}:
            err("%s: campos permitidos id, op, args, title, only_if_changed, when" % where)
            continue
        if not NAME.match(str(s.get("id", ""))) or s["id"] in ids:
            err("%s: id em falta ou repetido" % where)
        ids.add(s.get("id"))
        if s.get("op") not in ops:
            err("%s: operação %r não está em operations" % (where, s.get("op")))
            continue
        try:
            _args_ok(s["op"], s.get("args") or {})
        except RecipeError as e:
            err("%s: %s" % (where, e))
        if s.get("when") is not None and (params.get(s["when"]) or {}).get("type") != "bool":
            err("%s: when tem de ser o nome de um parâmetro bool" % where)
        oic = s.get("only_if_changed")
        if oic is not None and not (isinstance(oic, list) and all(x in ids for x in oic)):
            err("%s: only_if_changed tem de referir passos anteriores" % where)
    for i, c in enumerate(r.get("verify") or []):
        if not isinstance(c, dict) or c.get("check") not in CHECKS or set(c) - {"check", "args", "title"}:
            err("verificação %d: check conhecido (%s)" % (i + 1, ", ".join(sorted(CHECKS))))
            continue
        try:
            _args_ok(c["check"], c.get("args") or {})
        except RecipeError as e:
            err("verificação %d: %s" % (i + 1, e))
    if not r.get("verify"):
        err("verify: pelo menos uma verificação")
    rec = r.get("recover") or {}
    if not isinstance(rec, dict) or set(rec) - {"undo", "notes", "auto"} or any(o not in ops for o in rec.get("undo") or []):
        err("recover: {undo: [operações da receita], notes, auto}")
    for d in r.get("depends") or []:
        if not isinstance(d, dict) or not RID.match(str(d.get("recipe", ""))) or not isinstance(d.get("params", {}), dict):
            err("depends: [{recipe, params}]")
    req = r.get("requires") or {}
    if not isinstance(req, dict) or set(req) - {"distro", "python", "agent", "gpu", "min_free_mb", "commands", "python_modules", "conflicts_dpkg"}:
        err("requires: campos desconhecidos")
    if not errs:   # forma concreta com os valores por omissão
        try:
            resolve(r, {}, gpu_cuda=None)
        except RecipeError as e:
            err(str(e))
    return errs


def norm_param(p, v):
    t = p["type"]
    if v is None:
        v = p.get("default")
    if t == "bool":
        return bool(v) and v not in ("0", "false", "no")
    v = str(v if v is not None else "")
    if t == "name" and not NAME.match(v):
        raise RecipeError("nome inválido %r" % v)
    if t == "choice" and v not in p.get("choices", []):
        raise RecipeError("valor %r fora de %s" % (v, p.get("choices")))
    if t == "python" and not re.match(r"^python3(\.\d{1,2})?$", v):
        raise RecipeError("interpretador inválido %r" % v)
    if t == "cuda" and v not in ("auto", "cpu") + tuple(c for c, _ in CUDA_VARIANTS):
        raise RecipeError("variante CUDA inválida %r" % v)
    return v


def pick_cuda(driver_cuda):
    if not driver_cuda:
        return "cpu"
    for name, need in CUDA_VARIANTS:
        if boot.vtuple(driver_cuda) >= boot.vtuple(need):
            return name
    return "cpu"


def resolve(r, given, gpu_cuda):
    """Parâmetros validados + passos/verificações com os valores substituídos e validados."""
    vals = {}
    for k, p in (r.get("params") or {}).items():
        v = norm_param(p, (given or {}).get(k))
        if p["type"] == "cuda" and v == "auto":
            v = pick_cuda(gpu_cuda)
        vals[k] = v
    unknown = set(given or {}) - set(vals)
    if unknown:
        raise RecipeError("parâmetros desconhecidos: %s" % sorted(unknown))

    def sub(x):
        if isinstance(x, str):
            m = re.fullmatch(r"\{(\w+)\}", x)
            if m and m.group(1) in vals:
                return vals[m.group(1)]   # valor inteiro (bool)
            return re.sub(r"\{(\w+)\}", lambda m: str(vals[m.group(1)]) if m.group(1) in vals else m.group(0), x)
        if isinstance(x, list):
            return [sub(y) for y in x]
        if isinstance(x, dict):
            return {k: sub(v) for k, v in x.items()}
        return x
    steps = [dict(s, args=sub(s.get("args") or {}), title=str(sub(s.get("title") or s["id"]))) for s in r["steps"]]
    checks = [dict(c, args=sub(c.get("args") or {})) for c in r.get("verify") or []]
    for s in steps:
        _concrete(s["op"], s["args"])
    for c in checks:
        _concrete(c["check"], c["args"])
    deps = [{"recipe": d["recipe"], "params": sub(d.get("params") or {})} for d in r.get("depends") or []]
    return vals, steps, checks, deps


# ══════════ execução ══════════
class Ctx:
    def __init__(self, iid, mode, dry):
        self.iid, self.mode, self.dry = iid, mode, dry
        self.journal = []
        self.recipe_id = None   # receita principal (etiqueta das entradas do diário)
        self.notes = []
        self._t = 0
        self.root = os.geteuid() == 0
        self.vals = {}
        self.gpu_cuda = None
        self.shell = None       # {api_url, name, script} da Shell remota (só numa instalação aprovada)

    def log(self, msg):
        print(time.strftime("%H:%M:%S"), msg, flush=True)

    def progress(self, pct, msg):
        self.log("[%3d%%] %s" % (pct, msg))
        pkagent_tasks.update(os.environ.get("PK_AIIMAGE_JOB_ID", ""), progress={"pct": round(pct, 1), "msg": str(msg)[:120]})

    def run(self, argv, priv=False, timeout=600, capture=False, ok_codes=(0,)):
        """Corre argv (lista; nunca shell). priv → sudo -n se não formos root. capture → devolve a saída sem a registar."""
        if priv and not self.root:
            argv = ["sudo", "-n"] + argv
        env = {"PATH": os.environ.get("PATH", "/usr/bin:/bin"), "LANG": "C.UTF-8", "LC_ALL": "C.UTF-8", "HOME": boot.HOME or "/tmp",
               "DEBIAN_FRONTEND": "noninteractive", "PIP_DISABLE_PIP_VERSION_CHECK": "1", "PYTHONDONTWRITEBYTECODE": "1"}
        rt = os.environ.get("XDG_RUNTIME_DIR") or "/run/user/%d" % os.getuid()
        if os.path.isdir(rt):   # systemctl --user
            env["XDG_RUNTIME_DIR"] = rt
        for k, v in os.environ.items():   # só para os testes (ferramentas simuladas)
            if k == "PK_AIIMAGE_SYSROOT" or k.startswith("PK_AIIMAGE_TEST_"):
                env[k] = v
        if not capture:
            self.log("$ " + " ".join(argv))
        tail = []
        try:
            p = subprocess.Popen(argv, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, stdin=subprocess.DEVNULL, env=env,
                                 universal_newlines=True, errors="replace")
        except FileNotFoundError:
            raise RecipeError("comando não encontrado: %s" % argv[0])
        t0 = time.time()
        out = []
        try:
            for line in p.stdout:
                out.append(line)
                if not capture:
                    print("  " + line.rstrip()[:400], flush=True)
                if time.time() - t0 > timeout:
                    p.kill()
                    raise RecipeError("%s excedeu %d s" % (argv[0], timeout))
            p.wait(timeout=max(1, timeout - (time.time() - t0)))
        except subprocess.TimeoutExpired:
            p.kill()
            raise RecipeError("%s excedeu %d s" % (argv[0], timeout))
        text = "".join(out)
        if p.returncode not in ok_codes:
            tail = text.strip()[-500:]
            if argv[0] == "sudo" and "password is required" in text:
                raise RecipeError("é preciso root e o sudo pede password: configura sudo sem password para %s nestes comandos "
                                  "(AIIMAGE_ARCHITECTURE.md §4.9) ou corre o agente como root" % agent_user())
            raise RecipeError("%s terminou com código %d%s" % (" ".join(argv[:4]), p.returncode, (": " + tail) if tail and capture else ""))
        return text

    def try_run(self, argv, priv=False, timeout=60):
        try:
            return self.run(argv, priv, timeout, capture=True)
        except RecipeError:
            return None


# ── utilitários ──
def os_release():
    d = {}
    try:
        with open(sysroot("/etc/os-release")) as f:
            for line in f:
                k, _, v = line.strip().partition("=")
                d[k] = v.strip('"')
    except OSError:
        pass
    return d


def download(url, limit=2000000):
    if not url.startswith("https://"):
        raise RecipeError("só https")
    test = os.environ.get("PK_AIIMAGE_TEST_DOWNLOADS")
    if test:
        with open(os.path.join(test, hashlib.sha1(url.encode()).hexdigest()), "rb") as f:
            return f.read()
    try:
        with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": "pk-aiimage-agent/" + boot.VERSION}), timeout=60) as r:
            data = r.read(limit + 1)
    except Exception as e:
        raise RecipeError("não foi possível descarregar %s (%s)" % (url, e))
    if len(data) > limit:
        raise RecipeError("%s grande demais" % url)
    return data


def put_file(ctx, path, data, mode="0644"):
    """Grava um ficheiro de sistema (via sudo install, a partir de um temporário nosso)."""
    tmp = os.path.join(installs_dir(), ".tmp-%s" % os.urandom(4).hex())
    with open(tmp, "wb") as f:
        f.write(data)
    try:
        ctx.run(["install", "-D", "-m", mode, tmp, sysroot(path)], priv=True, timeout=60)
    finally:
        os.unlink(tmp)


def read_text(path):
    try:
        with open(sysroot(path)) as f:
            return f.read()
    except OSError:
        return None


def dpkg_status(ctx, pkgs):
    out = {}
    for p in pkgs:
        s = ctx.try_run(["dpkg-query", "-W", "-f=${Status} ${Version}", p], timeout=30) or ""
        out[p] = s.split()[-1] if s.startswith("install ok installed") else None
    return out


def venv_path(name):
    return os.path.join(envs_dir(), name)


def venv_python(name):
    return os.path.join(venv_path(name), "bin", "python")


PIP_CHECK = r"""
import json, re, sys
try:
    from importlib.metadata import version as _ver
except ImportError:
    import pkg_resources
    def _ver(n):
        return pkg_resources.get_distribution(n).version
def v(s):
    return tuple(int(x) if x.isdigit() else 0 for x in re.findall(r"\d+|[a-z]+", s.lower())[:6])
out = {}
for spec in sys.argv[1:]:
    m = re.match(r"^([A-Za-z0-9][A-Za-z0-9._\-]*)(\[[^\]]*\])?(.*)$", spec)
    name, cond = m.group(1), m.group(3)
    try:
        have = _ver(name)
    except Exception:
        out[spec] = None
        continue
    ok = True
    for op, want in re.findall(r"(==|>=|<=|~=|!=|<|>)([^,]+)", cond):
        a, b = v(have), v(want.replace("*", ""))
        ok = ok and {"==": a[:len(b)] == b, ">=": a >= b, "<=": a <= b, "~=": a >= b, "!=": a != b, "<": a < b, ">": a > b}[op]
    out[spec] = have if ok else "!" + have
print(json.dumps(out))
"""


def pip_state(ctx, venv, specs):
    out = ctx.try_run([venv_python(venv), "-c", PIP_CHECK] + list(specs), timeout=120)
    try:
        return json.loads(out.strip().splitlines()[-1]) if out else {s: None for s in specs}
    except (ValueError, IndexError):
        return {s: None for s in specs}


def docker_runtimes(ctx):
    for priv in (False, True):
        out = ctx.try_run(["docker", "info", "--format", "{{json .Runtimes}}"], priv=priv, timeout=30)
        if out:
            try:
                return sorted(json.loads(out.strip().splitlines()[-1]) or {})
            except ValueError:
                pass
    return None


# ══════════ operações (check → já feito?, plan → o que faria, apply, undo) ══════════
def op(name, privileged):
    def deco(cls):
        OPS[name] = (privileged, cls)
        return cls
    return deco


class Op:
    def __init__(self, ctx, args):
        self.ctx, self.a = ctx, args

    def check(self):
        return False, ""

    def plan(self):
        return OPDOC.get(type(self).NAME, "")

    def apply(self):
        raise NotImplementedError

    def undo(self, rec):
        return "nada a desfazer"


def _repo_spec(repo):
    osr = os_release()
    did = (osr.get("ID") or "").lower()
    like = (osr.get("ID_LIKE") or "").lower().split()
    if repo == "docker":
        base = did if did in ("ubuntu", "debian") else ("ubuntu" if "ubuntu" in like else "debian" if "debian" in like else None)
        if not base:
            raise RecipeError("repositório Docker só para Ubuntu/Debian (sistema: %s)" % (did or "?"))
        code = osr.get("UBUNTU_CODENAME") if base == "ubuntu" and osr.get("UBUNTU_CODENAME") else osr.get("VERSION_CODENAME")
        if not code or not re.match(r"^[a-z]{2,20}$", code):
            raise RecipeError("codename da distribuição desconhecido")
        key = "/etc/apt/keyrings/docker.asc"
        return {"key_url": "https://download.docker.com/linux/%s/gpg" % base, "key": key, "list": "/etc/apt/sources.list.d/docker.list",
                "text": "deb [signed-by=%s] https://download.docker.com/linux/%s %s stable\n" % (key, base, code),
                "uri": "https://download.docker.com/linux/%s" % base, "suite": code}
    key = "/etc/apt/keyrings/nvidia-container-toolkit.asc"
    return {"key_url": "https://nvidia.github.io/libnvidia-container/gpgkey", "key": key, "list": "/etc/apt/sources.list.d/nvidia-container-toolkit.list",
            "text": "deb [signed-by=%s] https://nvidia.github.io/libnvidia-container/stable/deb/$(ARCH) /\n" % key,
            "uri": "https://nvidia.github.io/libnvidia-container/stable/deb", "suite": None}


def apt_source_with(uri, suite):
    """Ficheiro apt (sources.list, *.list ou *.sources em deb822) que já activa este repositório — configurado à mão
    ou pelas instruções oficiais (ex.: /etc/apt/sources.list.d/docker.sources). None se nenhum."""
    d = "/etc/apt/sources.list.d"
    try:
        names = sorted(os.listdir(sysroot(d)))
    except OSError:
        names = []
    files = ["/etc/apt/sources.list"] + [d + "/" + n for n in names if n.endswith((".list", ".sources"))]
    uri = uri.rstrip("/")

    def has(text):
        return re.search(re.escape(uri) + r"/?(\s|$)", text) and (not suite or re.search(r"(^|\s)" + re.escape(suite) + r"(\s|$)", text))
    for p in files:
        t = read_text(p)
        if not t:
            continue
        if p.endswith(".sources"):   # deb822: estrofes separadas por linhas vazias
            for st in re.split(r"\n\s*\n", t):
                st = "\n".join(l for l in st.splitlines() if not l.lstrip().startswith("#"))
                if re.search(r"(?im)^Types:.*\bdeb\b", st) and has(st) and not re.search(r"(?im)^Enabled:\s*no\b", st):
                    return p
        else:
            for l in t.splitlines():
                l = l.strip()
                if l.startswith("deb ") and has(l):
                    return p
    return None


@op("apt_repo", True)
class AptRepo(Op):
    NAME = "apt_repo"

    def check(self):
        s = _repo_spec(self.a["repo"])
        if read_text(s["list"]) == s["text"] and read_text(s["key"]) is not None:
            return True, "repositório %s configurado" % self.a["repo"]
        other = apt_source_with(s["uri"], s["suite"])   # já existe noutro ficheiro: não se acrescenta outro (o apt queixava-se de duplicados)
        if other:
            return True, "repositório %s já configurado em %s" % (self.a["repo"], other)
        return False, ""

    def plan(self):
        s = _repo_spec(self.a["repo"])
        return "adicionar o repositório %s (%s, chave %s) e apt-get update" % (self.a["repo"], s["list"], s["key_url"])

    def apply(self):
        s = _repo_spec(self.a["repo"])
        key = download(s["key_url"])
        if b"BEGIN PGP PUBLIC KEY BLOCK" not in key:
            raise RecipeError("a chave descarregada não é uma chave PGP")
        created = [p for p in (s["key"], s["list"]) if read_text(p) is None]
        put_file(self.ctx, s["key"], key)
        put_file(self.ctx, s["list"], s["text"].encode())
        self.ctx.journal.append({"op": "apt_repo", "files": created})
        self.ctx.run(["apt-get", "update", "-o", "DPkg::Lock::Timeout=300"], priv=True, timeout=900)

    def undo(self, rec):
        for p in rec.get("files") or []:
            self.ctx.run(["rm", "-f", sysroot(p)], priv=True, timeout=60)
        return "removido: %s" % ", ".join(rec.get("files") or []) if rec.get("files") else "nada criado por esta instalação"


def apt_simulate(ctx, pkgs):
    out = ctx.try_run(["apt-get", "-s", "-o", "Debug::NoLocking=1", "install", "--no-install-recommends"] + pkgs, timeout=300)
    if out is None:
        return None
    acts = []
    for line in out.splitlines():
        m = re.match(r"^Inst (\S+)( \[([^\]]+)\])?", line)
        if m:
            acts.append((m.group(1), m.group(3)))
    return acts


@op("apt_install", True)
class AptInstall(Op):
    NAME = "apt_install"

    def check(self):
        st = dpkg_status(self.ctx, self.a["packages"])
        miss = [p for p, v in st.items() if not v]
        return not miss, "instalados: " + ", ".join("%s %s" % (p, v) for p, v in st.items() if v) if not miss else "em falta: " + ", ".join(miss)

    def guard(self):
        acts = apt_simulate(self.ctx, self.a["packages"])
        if acts is None:
            return None
        bad = [p for p, _ in acts if FORBIDDEN_APT.match(p)]
        if bad:
            raise RecipeError("recusado: a transacção apt instalaria/actualizaria drivers NVIDIA ou kernel (%s). Faz essa actualização à mão." % ", ".join(bad))
        return acts

    def plan(self):
        acts = self.guard()
        if acts is None:
            return "instalar %s (simulação só possível depois dos passos anteriores, ex.: repositório)" % ", ".join(self.a["packages"])
        new = [p for p, old in acts if not old]
        up = ["%s (de %s)" % (p, old) for p, old in acts if old]
        return "instalar %d pacote(s): %s%s" % (len(new), ", ".join(new[:30]), ("; actualizar: " + ", ".join(up[:20])) if up else "")

    def apply(self):
        before = dpkg_status(self.ctx, self.a["packages"])
        if self.guard() is None:
            raise RecipeError("apt-get -s falhou (pacote desconhecido ou repositório em falta)")
        self.ctx.run(["apt-get", "install", "-y", "--no-install-recommends", "-o", "DPkg::Lock::Timeout=300"] + self.a["packages"], priv=True, timeout=3600)
        self.ctx.journal.append({"op": "apt_install", "packages": [p for p, v in before.items() if not v]})

    def undo(self, rec):
        p = rec.get("packages") or []
        if p:
            self.ctx.run(["apt-get", "remove", "-y", "-o", "DPkg::Lock::Timeout=300"] + p, priv=True, timeout=1800)
        return "removidos: %s" % ", ".join(p) if p else "nenhum pacote foi instalado por esta instalação"


def unit_state(ctx, unit):
    return ((ctx.try_run(["systemctl", "is-enabled", unit], timeout=20) or "").strip(), (ctx.try_run(["systemctl", "is-active", unit], timeout=20) or "").strip())


@op("systemd_enable", True)
class SystemdEnable(Op):
    NAME = "systemd_enable"

    def check(self):
        en, ac = unit_state(self.ctx, self.a["unit"])
        return en == "enabled" and ac == "active", "%s: %s, %s" % (self.a["unit"], en or "?", ac or "?")

    def plan(self):
        return "systemctl enable --now %s" % self.a["unit"]

    def apply(self):
        self.ctx.run(["systemctl", "enable", "--now", self.a["unit"]], priv=True, timeout=300)


def docker_containers(ctx):
    for priv in (False, True):
        out = ctx.try_run(["docker", "ps", "-q"], priv=priv, timeout=30)
        if out is not None:
            return [x for x in out.split() if x]
    return None


@op("service_restart", True)
class ServiceRestart(Op):
    NAME = "service_restart"

    def plan(self):
        n = docker_containers(self.ctx) if self.a["unit"] == "docker" else []
        return "systemctl restart %s%s" % (self.a["unit"], (" — ATENÇÃO: %d contentor(es) a correr seriam interrompidos" % len(n)) if n else "")

    def apply(self):
        if self.a["unit"] == "docker":
            n = docker_containers(self.ctx)
            if n and not self.a.get("allow_running_containers"):
                raise RecipeError("há %d contentor(es) Docker a correr: o reinício interrompia-os. Pára-os ou repete com allow_restart." % len(n))
        self.ctx.run(["systemctl", "restart", self.a["unit"]], priv=True, timeout=300)


@op("group_add", True)
class GroupAdd(Op):
    NAME = "group_add"

    def check(self):
        u = agent_user()
        gs = (self.ctx.try_run(["id", "-nG", u], timeout=20) or "").split()
        return self.a["group"] in gs, "%s %s no grupo %s" % (u, "está" if self.a["group"] in gs else "não está", self.a["group"])

    def plan(self):
        return "usermod -aG %s %s (efeito em sessões novas; reiniciar o serviço do agente)" % (self.a["group"], agent_user())

    def apply(self):
        self.ctx.run(["usermod", "-aG", self.a["group"], agent_user()], priv=True, timeout=60)
        self.ctx.journal.append({"op": "group_add", "group": self.a["group"], "user": agent_user()})
        self.ctx.notes.append("o utilizador %s entrou no grupo %s: reinicia o serviço do agente para os trabalhos o usarem" % (agent_user(), self.a["group"]))

    def undo(self, rec):
        self.ctx.run(["gpasswd", "-d", rec["user"], rec["group"]], priv=True, timeout=60)
        return "%s retirado do grupo %s" % (rec["user"], rec["group"])


DAEMON_JSON = "/etc/docker/daemon.json"


@op("nvidia_ctk_runtime", True)
class NvidiaCtkRuntime(Op):
    NAME = "nvidia_ctk_runtime"

    def check(self):
        try:
            ok = "nvidia" in (json.loads(read_text(DAEMON_JSON) or "{}").get("runtimes") or {})
        except ValueError:
            ok = False
        return ok, "runtime nvidia em %s" % DAEMON_JSON if ok else ""

    def plan(self):
        return "nvidia-ctk runtime configure --runtime=docker (altera %s; cópia guardada para recuperação)" % DAEMON_JSON

    def apply(self):
        self.ctx.journal.append({"op": "nvidia_ctk_runtime", "backup": read_text(DAEMON_JSON)})
        self.ctx.run(["nvidia-ctk", "runtime", "configure", "--runtime=docker", "--config=" + sysroot(DAEMON_JSON)], priv=True, timeout=120)

    def undo(self, rec):
        if rec.get("backup") is None:
            self.ctx.run(["rm", "-f", sysroot(DAEMON_JSON)], priv=True, timeout=60)
            return "%s removido (não existia antes)" % DAEMON_JSON
        put_file(self.ctx, DAEMON_JSON, rec["backup"].encode())
        return "%s reposto (reinicia o Docker para aplicar)" % DAEMON_JSON


@op("venv_create", False)
class VenvCreate(Op):
    NAME = "venv_create"

    def marker(self):
        try:
            with open(os.path.join(venv_path(self.a["name"]), ".pk-venv")) as f:
                return json.load(f)
        except (OSError, ValueError):
            return None

    def check(self):
        p = venv_path(self.a["name"])
        if os.path.exists(p) and not self.marker():
            raise RecipeError("%s existe e não foi criado pelo PK: não lhe toco" % p)
        ok = self.marker() is not None and self.ctx.try_run([venv_python(self.a["name"]), "-c", "import pip"], timeout=60) is not None
        return ok, "ambiente %s em %s" % (self.a["name"], p) if ok else ""

    def plan(self):
        return "%s -m venv %s" % (self.a.get("python") or "python3", venv_path(self.a["name"]))

    def apply(self):
        py = shutil.which(self.a.get("python") or "python3")
        if not py:
            raise RecipeError("interpretador %s não encontrado" % (self.a.get("python") or "python3"))
        p = venv_path(self.a["name"])
        os.makedirs(envs_dir(), mode=0o700, exist_ok=True)
        created = not os.path.exists(p)
        try:
            self.ctx.run([py, "-m", "venv", p], timeout=600)
        except RecipeError as e:
            raise RecipeError("%s — no Debian/Ubuntu falta o pacote python3-venv (sudo apt install python3-venv)" % e)
        if self.ctx.try_run([venv_python(self.a["name"]), "-c", "import pip"], timeout=60) is None:
            raise RecipeError("ambiente criado sem pip (falta python3-venv/ensurepip)")
        with open(os.path.join(p, ".pk-venv"), "w") as f:
            json.dump({"install": self.ctx.iid, "created": int(time.time()), "python": py}, f)
        if created:
            self.ctx.journal.append({"op": "venv_create", "path": p, "install": self.ctx.iid})

    def undo(self, rec):
        m = self.marker()
        if m and m.get("install") == rec.get("install") and os.path.realpath(rec["path"]).startswith(os.path.realpath(envs_dir()) + os.sep):
            shutil.rmtree(rec["path"])
            return "ambiente %s apagado" % rec["path"]
        return "ambiente não foi criado por esta instalação: mantido"


@op("pip_install", False)
class PipInstall(Op):
    NAME = "pip_install"

    def check(self):
        if not os.path.exists(venv_python(self.a["venv"])):
            return False, "ambiente %s não existe" % self.a["venv"]
        st = pip_state(self.ctx, self.a["venv"], self.a["packages"])
        miss = [s for s, v in st.items() if not v or v.startswith("!")]
        return not miss, ("instalados: " + ", ".join("%s=%s" % (s.split("[")[0].split("=")[0].split(">")[0].split("<")[0], v) for s, v in st.items())) if not miss else "em falta: " + ", ".join(miss)

    def plan(self):
        idx = self.a.get("index")
        return "pip install %s%s no ambiente %s" % (" ".join(self.a["packages"]), (" --index-url " + PIP_INDEXES[idx]) if idx else "", self.a["venv"])

    def apply(self):
        py = venv_python(self.a["venv"])
        if not os.path.exists(py):
            raise RecipeError("ambiente %s não existe (instala primeiro a receita python-venv)" % self.a["venv"])
        before = pip_state(self.ctx, self.a["venv"], self.a["packages"])
        argv = [py, "-m", "pip", "install", "--no-input"]
        if os.environ.get("PK_AIIMAGE_PIP_FIND_LINKS"):
            argv += ["--no-index", "--find-links", os.environ["PK_AIIMAGE_PIP_FIND_LINKS"]]
        elif self.a.get("index"):
            argv += ["--index-url", PIP_INDEXES[self.a["index"]]]
        if self.a.get("upgrade"):
            argv.append("--upgrade")
        self.ctx.run(argv + self.a["packages"], timeout=7200)
        names = [re.match(r"^[A-Za-z0-9._\-]+", s).group(0) for s, v in before.items() if not v]
        self.ctx.journal.append({"op": "pip_install", "venv": self.a["venv"], "packages": names})

    def undo(self, rec):
        p = rec.get("packages") or []
        if p and os.path.exists(venv_python(rec["venv"])):
            self.ctx.run([venv_python(rec["venv"]), "-m", "pip", "uninstall", "-y"] + p, timeout=1800)
        return "desinstalados: %s" % ", ".join(p) if p else "nada instalado por esta instalação"


@op("pk_shell_agent", False)
class PkShellAgent(Op):
    """Instala o agente da Shell remota (assets/shell/pk_shell_agent.py). O script e o código de emparelhamento vêm do PK
    num texto assinado e ligado a esta instalação (ver receive); não há argumentos: a receita não escolhe o que corre."""
    NAME = "pk_shell_agent"

    @staticmethod
    def config():
        return os.path.join(boot.HOME, ".config", "pk-shell", "agent.json")

    @staticmethod
    def script():
        return os.path.join(boot.HOME, ".local", "share", "pk-shell", "pk_shell_agent.py")

    def check(self):
        act = lambda *u: (self.ctx.try_run(["systemctl"] + list(u) + ["is-active", SHELL_UNIT], timeout=20) or "").strip() == "active"   # noqa: E731
        if os.path.isfile(sysroot("/etc/systemd/system/%s.service" % SHELL_UNIT)) and act():
            return True, "serviço de sistema %s activo" % SHELL_UNIT
        if os.path.isfile(self.config()) and act("--user"):
            return True, "serviço %s activo (utilizador %s)" % (SHELL_UNIT, agent_user())
        return False, "o serviço %s não está activo" % SHELL_UNIT

    def plan(self):
        if self.ctx.root:
            raise RecipeError("o agente do AI Image corre como root e a shell ficaria com root: instala-a à mão com sudo … --install --user <utilizador>")
        if self.ctx.try_run(["systemctl", "--user", "show-environment"], timeout=20) is None:
            raise RecipeError("não há systemd de utilizador para %s: corre uma vez no servidor «sudo loginctl enable-linger %s» e tenta de novo"
                              % (agent_user(), agent_user()))
        return "instalar o serviço %s com o utilizador %s (sem sudo) e emparelhá-lo com o PK" % (SHELL_UNIT, agent_user())

    def apply(self):
        sh = self.ctx.shell
        if not sh:
            raise RecipeError("o PK não enviou o instalador da shell (só o envia numa instalação aprovada por um administrador)")
        compile(sh["script"], "pk_shell_agent.py", "exec")
        if not os.path.exists(self.config()):   # só se desfaz o que não existia
            self.ctx.journal.append({"op": "pk_shell_agent"})
            save_rec(self.ctx.iid, {"journal": self.ctx.journal}, "journal.json")
        d = tempfile.mkdtemp(prefix=".shell-", dir=installs_dir())   # 0700: o script leva o código de emparelhamento (uso único)
        try:
            p = os.path.join(d, "pk_shell_agent.py")
            with open(p, "w", encoding="utf-8") as f:
                f.write(sh["script"])
            self.ctx.run([sys.executable, p, "--install"], timeout=180)
        finally:
            shutil.rmtree(d, ignore_errors=True)
        if "Linger=yes" not in (self.ctx.try_run(["loginctl", "show-user", agent_user(), "-p", "Linger"], timeout=20) or ""):
            self.ctx.notes.append("para a shell ficar ligada depois de um reinício sem ninguém entrar no servidor, corre uma vez: sudo loginctl enable-linger %s" % agent_user())

    def undo(self, rec):
        if not os.path.isfile(self.script()):
            return "nada a remover"
        self.ctx.run([sys.executable, self.script(), "--uninstall"], timeout=120)
        return "agente da Shell remota removido"


# ══════════ verificações ══════════
def check(name):
    def deco(fn):
        CHECKS[name] = fn
        return fn
    return deco


@check("dpkg_installed")
def _c_dpkg(ctx, a):
    st = dpkg_status(ctx, a["packages"])
    miss = [p for p, v in st.items() if not v]
    return not miss, ", ".join("%s %s" % (p, v or "em falta") for p, v in st.items())


@check("dpkg_absent")
def _c_dpkg_absent(ctx, a):
    st = dpkg_status(ctx, a["packages"])
    there = [p for p, v in st.items() if v]
    return not there, ("instalados (em conflito): " + ", ".join(there)) if there else "nenhum instalado"


@check("command")
def _c_command(ctx, a):
    out = ctx.try_run(TOOLS[a["tool"]], timeout=30)
    if out is None:
        return False, "%s não responde" % a["tool"]
    m = re.search(r"(\d+\.\d+(\.\d+)?)", out)
    v = m.group(1) if m else None
    if a.get("min_version") and (not v or boot.vtuple(v) < boot.vtuple(a["min_version"])):
        return False, "%s %s < %s" % (a["tool"], v, a["min_version"])
    return True, "%s %s" % (a["tool"], v or "?")


@check("service_active")
def _c_service(ctx, a):
    en, ac = unit_state(ctx, a["unit"])
    return ac == "active", "%s: %s, %s" % (a["unit"], en or "?", ac or "?")


@check("shell_agent_active")
def _c_shell(ctx, a):
    return PkShellAgent(ctx, a).check()


@check("group_member")
def _c_group(ctx, a):
    return GroupAdd(ctx, a).check()


@check("docker_runtime")
def _c_runtime(ctx, a):
    rts = docker_runtimes(ctx)
    if rts is None:
        return False, "docker info falhou (daemon parado ou sem permissão)"
    return a["name"] in rts, "runtimes: %s" % ", ".join(rts)


@check("venv_ok")
def _c_venv(ctx, a):
    out = ctx.try_run([venv_python(a["venv"]), "-c", "import sys, pip; print(sys.version.split()[0], pip.__version__)"], timeout=60)
    return bool(out), ("Python %s, pip %s" % tuple(out.split()[:2])) if out and len(out.split()) >= 2 else "ambiente %s inexistente ou sem pip" % a["venv"]


@check("pip_installed")
def _c_pip(ctx, a):
    st = pip_state(ctx, a["venv"], a["packages"])
    return all(v and not v.startswith("!") for v in st.values()), ", ".join("%s: %s" % (s, v or "em falta") for s, v in st.items())


@check("python_probe")
def _c_probe(ctx, a):
    out = ctx.try_run([venv_python(a["venv"]), "-c", PROBES[a["probe"]]], timeout=300)
    if not out:
        return False, "import %s falhou no ambiente %s" % (a["probe"], a["venv"])
    try:
        got = json.loads(out.strip().splitlines()[-1])
    except (ValueError, IndexError):
        return False, out.strip()[-200:]
    bad = []
    for k, want in (a.get("expect") or {}).items():
        if want == "if_gpu":   # exigir só com GPU NVIDIA com driver e variante CUDA (não "cpu")
            if not ctx.gpu_cuda or ctx.vals.get("cuda") == "cpu":
                continue
            want = True
        if got.get(k) != want:
            bad.append("%s=%r (esperado %r)" % (k, got.get(k), want))
    return not bad, ", ".join("%s=%s" % (k, v) for k, v in got.items() if v not in (None, "")) + ((" — " + "; ".join(bad)) if bad else "")


# ══════════ requisitos ══════════
def requirements(ctx, r, vals):
    req = r.get("requires") or {}
    out = []

    def add(name, ok, detail):
        out.append({"check": name, "ok": bool(ok), "detail": detail})
    osr = os_release()
    if req.get("distro"):
        did = (osr.get("ID") or "?").lower()
        like = (osr.get("ID_LIKE") or "").lower().split()
        add("distro", did in req["distro"] or any(x in req["distro"] for x in like), "%s %s (suportadas: %s)" % (did, osr.get("VERSION_ID", ""), ", ".join(req["distro"])))
    if req.get("agent"):
        add("agent", boot.vtuple(boot.VERSION) >= boot.vtuple(req["agent"]), "agente %s (mínimo %s)" % (boot.VERSION, req["agent"]))
    py = shutil.which(vals.get("python") or "python3") if any(s["op"] == "venv_create" for s in r["steps"]) else sys.executable
    if req.get("python"):
        v = ctx.try_run([py, "-c", "import platform; print(platform.python_version())"], timeout=30) if py else None
        v = (v or "").strip()
        add("python", v and boot.vtuple(v) >= boot.vtuple(req["python"]), "Python %s (mínimo %s)" % (v or "não encontrado", req["python"]))
    for m in req.get("python_modules") or []:
        if re.match(r"^[a-z_][a-z0-9_]{0,40}$", m):
            ok = py and ctx.try_run([py, "-c", "import " + m], timeout=30) is not None
            add("python:" + m, ok, ("módulo %s disponível" % m) if ok else "falta o módulo %s (Debian/Ubuntu: sudo apt install python3-venv)" % m)
    if req.get("gpu"):
        add("gpu", ctx.gpu_cuda, "GPU NVIDIA com driver (CUDA %s)" % ctx.gpu_cuda if ctx.gpu_cuda else "sem GPU NVIDIA com driver — o driver não é instalado pelo PK")
    if req.get("min_free_mb"):
        try:
            free = shutil.disk_usage(boot.DATA_DIR if os.path.isdir(boot.DATA_DIR) else boot.HOME).free // 1048576
        except OSError:
            free = 0
        add("disk", free >= int(req["min_free_mb"]), "%d MB livres (mínimo %s)" % (free, req["min_free_mb"]))
    for c in req.get("commands") or []:
        if re.match(r"^[a-z0-9][a-z0-9._\-]{0,40}$", c):
            add("cmd:" + c, shutil.which(c), "%s %s" % (c, "encontrado" if shutil.which(c) else "em falta"))
    if req.get("conflicts_dpkg"):
        ok, det = _c_dpkg_absent(ctx, {"packages": req["conflicts_dpkg"]})
        add("conflicts", ok, det if ok else det + " — remove-os primeiro (não o faço automaticamente)")
    if r.get("privileged"):
        if ctx.root:
            add("root", True, "o agente corre como root")
        else:
            ok = ctx.try_run(["sudo", "-n", "true"], timeout=20) is not None
            add("sudo", ok, "sudo sem password disponível" if ok else
                "precisa de root: configura sudo sem password para %s (ver AIIMAGE_ARCHITECTURE.md §4.9) ou corre o agente como root" % agent_user())
    return out


# ══════════ registos, diário, relatório ══════════
def rec_path(iid, ext="json"):
    return os.path.join(installs_dir(), "%d.%s" % (int(iid), ext))


def load_rec(iid, ext="json"):
    try:
        with open(rec_path(iid, ext)) as f:
            return json.load(f)
    except (OSError, ValueError):
        return None


def save_rec(iid, data, ext="json", mode=0o644):
    os.makedirs(installs_dir(), mode=0o700, exist_ok=True)
    tmp = rec_path(iid, ext) + ".tmp"
    with os.fdopen(os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, mode), "w") as f:
        json.dump(data, f)
    os.replace(tmp, rec_path(iid, ext))


def signed_json(text, sig, pubkey, what):
    import pkagent_updates
    try:
        ok = pkagent_updates.ed25519_verify(base64.b64decode(pubkey), text.encode(), base64.b64decode(sig))
    except Exception:
        ok = False
    if not ok:
        raise RecipeError("assinatura %s inválida" % what)
    return json.loads(text)


def verify_signed(text, sig, pubkey):
    m = signed_json(text, sig, pubkey, "da receita")
    if m.get("product") != PRODUCT or not isinstance(m.get("recipe"), dict):
        raise RecipeError("não é uma receita do PK")
    return m["recipe"]


def shell_payload(o, r, iid, pubkey):
    """Instalador da Shell remota enviado com uma instalação aprovada: assinado e ligado a este pedido (não serve noutro)."""
    if o.get("mode") != "apply" or "pk_shell_agent" not in r["operations"] or not o.get("shell"):
        return None
    m = signed_json(o["shell"].get("manifest", ""), o["shell"].get("signature", ""), pubkey, "do instalador da shell")
    if m.get("product") != SHELL_PRODUCT or m.get("install_id") != iid or not isinstance(m.get("script"), str):
        raise RecipeError("o instalador da shell não é deste pedido")
    return {"script": m["script"]}


def running():
    return [j for j in pkagent_tasks.running_jobs() if j.get("install_id")]


def receive(offers, pubkey):
    """Pedidos do PK (heartbeat): verifica, regista e lança — um de cada vez; repetidos são ignorados."""
    for o in offers or []:
        try:
            iid = int(o.get("id"))
        except (TypeError, ValueError):
            continue
        if load_rec(iid) or running():
            continue
        rec = {"id": iid, "mode": o.get("mode"), "received": int(time.time()), "status": "starting", "acked": False}
        try:
            if o.get("mode") not in MODES:
                raise RecipeError("modo inválido")
            r = verify_signed(o.get("recipe", ""), o.get("signature", ""), pubkey)
            errs = validate(r)
            if errs:
                raise RecipeError("receita inválida: " + "; ".join(errs[:5]))
            deps = []
            for d in o.get("deps") or []:
                dr = verify_signed(d.get("recipe", ""), d.get("signature", ""), pubkey)
                if validate(dr):
                    raise RecipeError("dependência %s inválida" % dr.get("id"))
                if "pk_shell_agent" in dr["operations"]:
                    raise RecipeError("a Shell remota não se instala como dependência: tem de ser pedida e aprovada à parte")
                deps.append(dr)
            sh = shell_payload(o, r, iid, pubkey)
            if sh:
                save_rec(iid, sh, "shell.json", 0o600)   # apagado quando a operação começa
            rec.update(recipe=r["id"], version=r["version"])
            save_rec(iid, {"recipe": r, "deps": deps, "params": o.get("params") or {}, "mode": o["mode"],
                           "recover_of": o.get("recover_of")}, "req.json")
            me = os.path.abspath(__file__)
            jid = pkagent_tasks.new_id()
            rec["jid"] = jid
            save_rec(iid, rec)
            os.makedirs(installs_dir(), mode=0o700, exist_ok=True)
            pkagent_tasks.launch([sys.executable, me, "exec", str(iid)], name="%s %s (%s)" % (r["id"], r["version"], o["mode"]), kind="install",
                                 cwd=installs_dir(), jid=jid, force=True, meta={"install_id": iid, "recipe": r["id"]})
        except (RecipeError, ValueError, KeyError, TypeError) as e:
            rec.update(status="failed", result={"ok": False, "error": str(e)[:500]}, ended=int(time.time()))
            save_rec(iid, rec)
            boot.log("Instalação %d recusada: %s" % (iid, e))


def _log_tail(path, lim):
    try:
        with open(path, "rb") as f:
            f.seek(0, 2)
            f.seek(max(0, f.tell() - lim))
            return f.read().decode("utf-8", "replace")
    except OSError:
        return ""


def report():
    """Estado das operações ainda não confirmadas pelo PK (pequeno enquanto correm; registo completo no fim)."""
    out = []
    try:
        names = sorted(os.listdir(installs_dir()))
    except OSError:
        return out
    for n in names:
        if not re.match(r"^\d+\.json$", n):
            continue
        rec = load_rec(int(n[:-5]))
        if not rec or rec.get("acked"):
            continue
        e = {"id": rec["id"], "status": rec.get("status"), "mode": rec.get("mode")}
        job = None
        if rec.get("jid"):
            try:
                job = pkagent_tasks.load(rec["jid"])
            except (OSError, ValueError):
                job = None
        if job:
            st = job.get("status")
            if st in ("running", "starting") and job.get("pid") and not boot.pid_alive(job["pid"]):
                st = "lost"
            e["status"] = {"done": "done", "failed": "failed", "lost": "failed"}.get(st, "running")
            e["progress"] = job.get("progress")
            e["started"], e["ended"] = job.get("started"), job.get("ended")
            if pkagent_tasks.LOG_INC["on"]:   # só o que o PK ainda não tem (offsets de bytes)
                e["logs"] = pkagent_tasks.log_chunks("inst:%s" % rec["id"], {"out": pkagent_tasks.jpath(rec["jid"], "log")}, e["status"] != "running")
            else:
                e["log"] = _log_tail(pkagent_tasks.jpath(rec["jid"], "log"), 60000 if e["status"] != "running" else 3000)
            if e["status"] != "running":
                try:
                    with open(pkagent_tasks.jpath(rec["jid"], "result.json")) as f:
                        e["result"] = json.load(f)
                except (OSError, ValueError):
                    e["result"] = {"ok": False, "error": "o processo da instalação terminou sem resultado (código %s)" % job.get("exit_code")}
                if e["status"] == "done" and not e["result"].get("ok"):
                    e["status"] = "failed"
        else:
            e["result"] = rec.get("result")
        out.append(e)
    return out[:10]


def ack(ids):
    prune()
    for i in ids or []:
        try:
            rec = load_rec(int(i))
        except (TypeError, ValueError):
            continue
        if rec and not rec.get("acked"):
            rec["acked"] = True
            save_rec(int(i), rec)


# ══════════ processo da operação ══════════
def execute(iid):
    req = load_rec(iid, "req.json")
    mode = req["mode"]
    r = req["recipe"]
    import pkagent_gpu
    ctx = Ctx(iid, mode, mode == "dry_run")
    ctx.shell = load_rec(iid, "shell.json")
    if ctx.shell:
        os.remove(rec_path(iid, "shell.json"))
    drv = pkagent_gpu.Gpu().driver() if pkagent_gpu.Gpu().static() else {}
    ctx.gpu_cuda = drv.get("cuda")
    res = {"ok": False, "mode": mode, "recipe": r["id"], "version": r["version"], "requirements": [], "deps": [], "steps": [], "verify": [],
           "changed": False, "notes": [], "recovered": [], "error": None}
    jid = os.environ.get("PK_AIIMAGE_JOB_ID", "")

    def save():
        res["notes"] = ctx.notes
        with open(pkagent_tasks.jpath(jid, "result.json"), "w") as f:
            json.dump(res, f)
    try:
        ctx.log("Receita %s %s · modo %s · utilizador %s%s" % (r["id"], r["version"], mode, agent_user(), " (root)" if ctx.root else ""))
        vals, steps, checks, deps = resolve(r, req.get("params"), ctx.gpu_cuda)
        res["params"] = ctx.vals = vals
        ctx.recipe_id = r["id"]
        ctx.log("Parâmetros: %s" % json.dumps(vals, ensure_ascii=False))
        if mode == "recover":
            return recover(ctx, r, req, res, save)
        ctx.progress(2, "requisitos")
        res["requirements"] = requirements(ctx, r, vals) if mode != "verify" else []
        for q in res["requirements"]:
            ctx.log("%s requisito %s: %s" % ("✓" if q["ok"] else "✗", q["check"], q["detail"]))
        # dependências: as verificações de cada receita de que esta depende; as que faltam instalam-se antes dos passos
        # (só receitas assinadas enviadas pelo PK, não privilegiadas e sem dependências próprias; o dry-run mostra os passos delas)
        by_id = {d["id"]: d for d in req.get("deps") or []}
        todo = []
        for d in deps:
            dr = by_id.get(d["recipe"])
            if not dr:
                res["deps"].append({"recipe": d["recipe"], "ok": False, "detail": "receita não enviada pelo PK (não aprovada?)"})
                continue
            dvals, dsteps, dchecks, ddeps = resolve(dr, d["params"], ctx.gpu_cuda)
            got = [run_check(ctx, c) for c in dchecks]
            ok = all(c["ok"] for c in got)
            missing = "; ".join(c["detail"] for c in got if not c["ok"])
            entry = {"recipe": d["recipe"], "ok": ok, "detail": missing or "verificada"}
            if not ok and mode != "verify":
                why = None
                if dr.get("privileged"):
                    why = "receita privilegiada: instala-a primeiro à parte"
                elif ddeps:
                    why = "tem dependências próprias (%s): instala-a primeiro à parte" % ", ".join(x["recipe"] for x in ddeps)
                else:
                    dreq = requirements(ctx, dr, dvals)
                    bad = [q for q in dreq if not q["ok"]]
                    if bad:
                        why = "requisitos da dependência em falta: " + "; ".join("%s (%s)" % (q["check"], q["detail"]) for q in bad)
                if why:
                    entry["detail"] = "%s — %s" % (missing, why)
                else:
                    entry.update(ok=True, auto=True, detail="%s — %s %s %s" % (missing, "será instalada antes:" if ctx.dry else "instalada antes:", dr["id"], dr["version"]))
                    todo.append((dr, dvals, dsteps, dchecks))
            res["deps"].append(entry)
            ctx.log("%s dependência %s: %s" % ("✓" if entry["ok"] else "✗", d["recipe"], entry["detail"]))
        # sem root/sudo só é bloqueio se algum passo privilegiado tiver de mudar alguma coisa (ex.: Docker já instalado à mão)
        priv_req = [q for q in res["requirements"] if q["check"] in ("sudo", "root") and not q["ok"]]
        if priv_req and mode != "verify":
            pend = []
            for s in steps:
                if not OPS[s["op"]][0] or (s.get("when") and not vals.get(s["when"])) or s.get("only_if_changed"):
                    continue
                try:
                    if not OPS[s["op"]][1](ctx, s["args"]).check()[0]:
                        pend.append(s.get("title") or s["id"])
                except RecipeError:
                    pend.append(s.get("title") or s["id"])
            if pend:
                priv_req[0]["detail"] += " — necessário para: " + ", ".join(pend)
            else:
                priv_req[0].update(ok=True, detail="sem sudo sem password, mas não é preciso: os passos que precisam de root já estão feitos")
                ctx.log("✓ requisito %s: %s" % (priv_req[0]["check"], priv_req[0]["detail"]))
        blockers = [q for q in res["requirements"] + res["deps"] if not q["ok"]]
        if mode == "verify":
            res["verify"] = verify_all(ctx, checks, 10, 95)
            res["ok"] = all(c["ok"] for c in res["verify"])
            return
        if blockers and mode == "apply":
            raise RecipeError("requisitos/dependências em falta: " + "; ".join((q.get("check") or q.get("recipe")) for q in blockers))
        for k, (dr, dvals, dsteps, dchecks) in enumerate(todo):
            ctx.log("Dependência %s %s: %s" % (dr["id"], dr["version"], "o que faria" if ctx.dry else "instalar"))
            ctx.vals = dvals
            try:
                run_steps(ctx, dsteps, dvals, res, 6 + 4.0 * k / len(todo), 6 + 4.0 * (k + 1) / len(todo), dr["id"])
            finally:
                ctx.vals = vals
            if not ctx.dry:
                got = [run_check(ctx, c) for c in dchecks]
                if not all(c["ok"] for c in got):
                    raise RecipeError("dependência %s: a verificação continua a falhar depois de instalar (%s)" % (dr["id"], "; ".join(c["detail"] for c in got if not c["ok"])))
                ctx.log("✓ dependência %s instalada e verificada" % dr["id"])
        run_steps(ctx, steps, vals, res, 10, 85, None)
        res["verify"] = verify_all(ctx, checks, 88, 98)
        if ctx.dry:
            res["ok"] = not blockers and not any(s["status"] == "blocked" for s in res["steps"])
            res["would_change"] = [s["id"] for s in res["steps"] if s["status"] == "planned"]
            ctx.log("Dry-run: %s" % ("nada a fazer (já instalado)" if not res["would_change"] else "alteraria %s" % ", ".join(res["would_change"])))
        else:
            res["ok"] = all(c["ok"] for c in res["verify"])
            if not res["ok"]:
                raise RecipeError("verificação final falhou: " + "; ".join(c["detail"] for c in res["verify"] if not c["ok"]))
    except Exception as e:   # noqa: BLE001 — tudo vai para o resultado
        res["ok"] = False
        res["error"] = "%s" % e if isinstance(e, RecipeError) else "%s: %s" % (type(e).__name__, e)
        ctx.log("✗ ERRO: %s" % res["error"])
        if mode == "apply" and ctx.journal and (r.get("recover") or {}).get("auto"):
            ctx.log("Recuperação automática (recover.auto)…")
            res["recovered"] = undo_journal(ctx, r, ctx.journal, by_deps(req))
    finally:
        ctx.progress(100, "concluído" if res["ok"] else "falhou")
        save()
    sys.exit(0 if res["ok"] else 1)


def by_deps(req):
    out = {}
    for d in (req or {}).get("deps") or []:
        if isinstance(d, dict) and d.get("id"):
            out[d["id"]] = d
    return out


def run_steps(ctx, steps, vals, res, p0, p1, dep):
    """Passos de uma receita (ou de uma dependência, dep = id: os ids ficam "dep/passo"); dry-run só planeia."""
    iid = ctx.iid
    changed_ids = set()
    n = len(steps)
    for i, s in enumerate(steps):
        pct = p0 + (p1 - p0) * i / max(1, n)
        title = (s.get("title") or s["id"]) if not dep else "[%s] %s" % (dep, s.get("title") or s["id"])
        impl = OPS[s["op"]][1](ctx, s["args"])
        entry = {"id": s["id"] if not dep else "%s/%s" % (dep, s["id"]), "title": title, "op": s["op"], "status": None, "detail": ""}
        res["steps"].append(entry)
        if s.get("when") and not vals.get(s["when"]):
            entry.update(status="skipped", detail="desactivado pelo parâmetro %s" % s["when"])
            ctx.log("· %s: saltado (%s)" % (title, entry["detail"]))
            continue
        if s.get("only_if_changed") and not (set(s["only_if_changed"]) & changed_ids):
            entry.update(status="skipped", detail="nada mudou nos passos %s" % ", ".join(s["only_if_changed"]))
            ctx.log("· %s: saltado (%s)" % (title, entry["detail"]))
            continue
        ctx.progress(pct, title)
        done, det = impl.check()
        if done:
            entry.update(status="ok", detail="já feito — " + det)
            ctx.log("✓ %s: já feito (%s)" % (title, det))
            continue
        if ctx.dry:
            try:
                entry.update(status="planned", detail=impl.plan())
            except RecipeError as e:
                entry.update(status="blocked", detail=str(e))
            ctx.log("→ %s: %s" % (title, entry["detail"]))
            continue
        ctx.log("→ %s: %s" % (title, impl.plan()))
        save_rec(iid, {"journal": ctx.journal}, "journal.json")
        mark = len(ctx.journal)
        try:
            impl.apply()
        finally:
            for e in ctx.journal[mark:]:   # o diário sabe de que receita é cada alteração (para desfazer com as regras dela)
                e.setdefault("recipe", dep or ctx.recipe_id)
            save_rec(iid, {"journal": ctx.journal}, "journal.json")
        res["changed"] = True
        changed_ids.add(s["id"])
        if s["op"] != "service_restart":
            done, det = impl.check()
            if not done:
                raise RecipeError("%s: depois de aplicar, a verificação continua a falhar (%s)" % (title, det))
        entry.update(status="done", detail=det or "feito")
        ctx.log("✓ %s: feito" % title)


def run_check(ctx, c):
    try:
        ok, det = CHECKS[c["check"]](ctx, c["args"])
    except RecipeError as e:
        ok, det = False, str(e)
    return {"check": c["check"], "title": c.get("title") or c["check"], "ok": bool(ok), "detail": det}


def verify_all(ctx, checks, p0, p1):
    out = []
    for i, c in enumerate(checks):
        ctx.progress(p0 + (p1 - p0) * i / max(1, len(checks)), "verificar: " + (c.get("title") or c["check"]))
        out.append(run_check(ctx, c))
        ctx.log("%s %s: %s" % ("✓" if out[-1]["ok"] else "✗", out[-1]["title"], out[-1]["detail"]))
    return out


def undo_journal(ctx, r, journal, deps=None):
    """Desfaz o diário (do fim para o início); uma entrada de uma dependência segue o recover.undo dessa receita."""
    out = []
    for e in reversed(journal):
        owner = (deps or {}).get(e.get("recipe")) if e.get("recipe") and e.get("recipe") != r.get("id") else r
        allowed = set(((owner or {}).get("recover") or {}).get("undo") or [])
        if e.get("op") not in allowed:
            out.append({"op": e.get("op"), "ok": True, "detail": "não desfeito (a receita não o autoriza)"})
            continue
        try:
            det = OPS[e["op"]][1](ctx, {"name": os.path.basename(e.get("path", "")) or "x", "repo": "docker", "packages": ["x1"],
                                        "unit": "docker", "group": e.get("group", "docker"), "engine": "docker",
                                        "venv": e.get("venv", "x")}).undo(e)
            out.append({"op": e["op"], "ok": True, "detail": det})
        except Exception as ex:   # noqa: BLE001
            out.append({"op": e["op"], "ok": False, "detail": str(ex)[:300]})
        ctx.log("↩ %s: %s" % (e["op"], out[-1]["detail"]))
    return out


def recover(ctx, r, req, res, save):
    of = req.get("recover_of")
    j = load_rec(int(of), "journal.json") if of else None
    if not j:
        raise RecipeError("sem diário da instalação %s neste servidor (nada a desfazer)" % of)
    ctx.progress(10, "desfazer a instalação %s" % of)
    res["recovered"] = undo_journal(ctx, r, j.get("journal") or [], by_deps(req))
    res["ok"] = all(x["ok"] for x in res["recovered"])
    res["changed"] = any("não desfeito" not in x["detail"] for x in res["recovered"])
    if res["ok"]:
        save_rec(int(of), {"journal": [], "recovered_by": ctx.iid}, "journal.json")
    save()


def prune(days=30):
    cut = time.time() - days * 86400
    try:
        names = os.listdir(installs_dir())
    except OSError:
        return
    for n in names:
        m = re.match(r"^(\d+)\.json$", n)
        if m:
            rec = load_rec(int(m.group(1)))
            if rec and rec.get("acked") and (rec.get("received") or 0) < cut:
                for ext in ("json", "req.json"):   # o diário fica (para recuperação)
                    try:
                        os.remove(rec_path(int(m.group(1)), ext))
                    except OSError:
                        pass


def selftest():
    good = {"id": "x-test", "version": "1.0.0", "title": "t", "privileged": False, "operations": ["venv_create", "pip_install"],
            "params": {"venv": {"type": "name", "default": "ai"}, "cuda": {"type": "cuda", "default": "auto"}},
            "steps": [{"id": "env", "op": "venv_create", "args": {"name": "{venv}"}},
                      {"id": "pip", "op": "pip_install", "args": {"venv": "{venv}", "packages": ["torch"], "index": "pytorch-{cuda}"}}],
            "verify": [{"check": "pip_installed", "args": {"venv": "{venv}", "packages": ["torch"]}}], "recover": {"undo": ["pip_install"]}}
    assert validate(good) == [], validate(good)
    assert resolve(good, {}, "12.4")[1][1]["args"]["index"] == "pytorch-cu124" and pick_cuda(None) == "cpu"
    bad = dict(good, steps=[{"id": "a", "op": "apt_install", "args": {"packages": ["nvidia-driver-550"]}}])
    assert validate(bad)
    assert FORBIDDEN_APT.match("linux-image-generic") and not FORBIDDEN_APT.match("nvidia-container-toolkit") and not FORBIDDEN_APT.match("docker-ce")


if __name__ == "__main__":
    if len(sys.argv) >= 3 and sys.argv[1] == "exec":
        execute(int(sys.argv[2]))
    elif len(sys.argv) >= 3 and sys.argv[1] == "validate":   # usado pelo PK ao criar a receita
        try:
            with open(sys.argv[2]) as f:
                errs = validate(json.load(f))
        except (OSError, ValueError) as e:
            errs = ["JSON inválido: %s" % e]
        print(json.dumps({"ok": not errs, "errors": errs}, ensure_ascii=False))
        sys.exit(0 if not errs else 1)
    else:
        sys.exit("uso: pkagent_recipes.py exec ID | validate receita.json")
