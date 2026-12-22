#!/usr/bin/env python3
"""
Installation Manager (sem MySQL nem root): as receitas reais de assets/aiimage/recipes/, verificadas e assinadas pelo
código PHP real (sign_helper.php → ai_recipe_checks/ai_build_recipe_manifest/ai_sign), executadas pelo motor real do
agente (pkagent_recipes.receive → trabalho → report/ack) contra ferramentas de sistema simuladas
(fixtures/fake_sys.py: sudo, apt-get, dpkg-query, systemctl, docker, nvidia-ctk, usermod, id, pip). Os ficheiros de
sistema vão para uma pasta temporária (PK_AIIMAGE_SYSROOT); nada no sistema real é alterado.

Uso: python3 tests/aiimage/test_recipes.py   (≈ 1 min; código 0 = tudo ok). Requisitos: Linux/WSL, python3, php-cli com sodium.
"""
import hashlib, json, os, shutil, subprocess, sys, tempfile, time

sys.dont_write_bytecode = True
HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, "..", ".."))
API = os.path.join(REPO, "api", "aiimage.php")
ASSETS = os.path.join(REPO, "assets", "aiimage")
RECIPES = os.path.join(ASSETS, "recipes")
FAILS = []
T = tempfile.mkdtemp(prefix="aiimg-recipes-")


def ok(cond, msg):
    print(("OK   " if cond else "FAIL ") + msg, flush=True)
    if not cond:
        FAILS.append(msg)
    return cond


# ── ambiente simulado (antes de importar o agente: HOME e PATH) ──
BIN, ROOT, STATE = T + "/bin", T + "/root", T + "/state.json"
os.makedirs(BIN)
os.makedirs(ROOT + "/etc/apt/sources.list.d")
os.makedirs(T + "/home")
open(ROOT + "/etc/os-release", "w").write('ID=ubuntu\nID_LIKE=debian\nVERSION_ID="24.04"\nVERSION_CODENAME=noble\nUBUNTU_CODENAME=noble\n')
for n in ("sudo", "apt-get", "dpkg-query", "systemctl", "docker", "nvidia-ctk", "usermod", "gpasswd", "id", "python3.99"):
    os.symlink(os.path.join(HERE, "fixtures", "fake_sys.py"), os.path.join(BIN, n))
DL = T + "/downloads"
os.makedirs(DL)
for url in ("https://download.docker.com/linux/ubuntu/gpg", "https://nvidia.github.io/libnvidia-container/gpgkey"):
    open(os.path.join(DL, hashlib.sha1(url.encode()).hexdigest()), "w").write("-----BEGIN PGP PUBLIC KEY BLOCK-----\nteste\n-----END PGP PUBLIC KEY BLOCK-----\n")
SMI = T + "/nvidia-smi"
open(SMI, "w").write("""#!/bin/sh
case "$1" in
  "") echo "| NVIDIA-SMI 550.54.14    Driver Version: 550.54.14    CUDA Version: 12.4 |" ;;
  --query-gpu=driver_version) echo "550.54.14" ;;
  --query-gpu=index,name,uuid,memory.total,compute_cap,power.limit) echo "0, NVIDIA RTX 4090, GPU-1a2b3c, 24564, 8.9, 450.00" ;;
  *) exit 6 ;;
esac
""")
os.chmod(SMI, 0o755)
os.environ.update(HOME=T + "/home", PATH=BIN + ":" + os.environ.get("PATH", "/usr/bin:/bin"), PYTHONDONTWRITEBYTECODE="1",
                  PK_AIIMAGE_SYSROOT=ROOT, PK_AIIMAGE_TEST_STATE=STATE, PK_AIIMAGE_TEST_DOWNLOADS=DL,
                  PK_AIIMAGE_TEST_REALPY=shutil.which("python3") or sys.executable, PK_AIIMAGE_NO_NVML="1", PK_AIIMAGE_NVSMI=SMI)
os.environ.pop("PK_AIIMAGE_CONFIG_DIR", None)
os.environ.pop("PK_AIIMAGE_INSTALL_DIR", None)
sys.path.insert(0, ASSETS)
import pk_aiimage_agent as boot   # noqa: E402
import pkagent_recipes as R       # noqa: E402
os.makedirs(boot.JOBS_DIR)


def php(*args, stdin=None):
    return subprocess.run(["php"] + list(args), input=stdin, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                          universal_newlines=True, check=True, env=os.environ).stdout


os.environ["SK"] = php("-r", "echo base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));")


def publish(path):
    return json.loads(php(HERE + "/sign_helper.php", API, "recipe", ASSETS + "/", path))


def state():
    try:
        return json.load(open(STATE))
    except (OSError, ValueError):
        return {}


def set_state(**kv):
    s = state()
    s.update(kv)
    json.dump(s, open(STATE, "w"))


# ── 1. verificações do PK (código PHP real) ──
PUB = {}
for f in sorted(os.listdir(RECIPES)):
    j = publish(os.path.join(RECIPES, f))
    ok(not j["failed"], "PK: receita %s passa nas verificações (%s)" % (f, "; ".join(c["detail"] for c in j["checks"] if c["check"] == "agent_validate")))
    PUB[f[:-5]] = j
PUBKEY = PUB["docker-engine"]["pubkey"]


def bad_recipe(change, name="mal"):
    r = json.load(open(os.path.join(RECIPES, "docker-engine.json")))
    r["id"] = name
    change(r)
    p = os.path.join(T, name + ".json")
    open(p, "w").write(json.dumps(r) + "\n")
    return publish(p)


j = bad_recipe(lambda r: r["steps"][2]["args"]["packages"].append("nvidia-driver-560"))
ok(j["failed"] and "proibido" in " ".join(j["failed"]), "PK recusa receita que instala o driver NVIDIA")
j = bad_recipe(lambda r: r["steps"][2]["args"]["packages"].append("linux-image-generic"))
ok(j["failed"], "PK recusa receita que instala o kernel")
j = bad_recipe(lambda r: (r["operations"].append("shell"), r["steps"].append({"id": "x", "op": "shell", "args": {"cmd": "curl x | sh"}})))
ok(j["failed"] and "operations" in " ".join(j["failed"]), "PK recusa operação 'shell' (execução arbitrária)")
j = bad_recipe(lambda r: r.update(privileged=False))
ok(j["failed"], "PK recusa receita privilegiada declarada como não privilegiada")
j = bad_recipe(lambda r: r["steps"][0]["args"].update(packages=["curl; rm -rf /"]))
ok(j["failed"] and "motor do agente" in " ".join(j["failed"]), "motor do agente recusa argumentos com caracteres de shell")

# ── 2. validação do agente (sem passar pelo PK) ──
r = json.load(open(os.path.join(RECIPES, "python-venv.json")))
ok(not R.validate(r), "agente: receita python-venv válida")
for what, change in (("venv '../x'", lambda r: r["params"]["venv"].update(default="../x")),
                     ("pip 'pip;id'", lambda r: r["steps"][1]["args"].update(packages=["pip;id"])),
                     ("argumento extra 'cmd'", lambda r: r["steps"][0]["args"].update(cmd="id")),
                     ("índice pip desconhecido", lambda r: r["steps"][1]["args"].update(index="http://mau.example/simple")),
                     ("check desconhecido", lambda r: r["verify"].append({"check": "exec", "args": {}}))):
    rr = json.loads(json.dumps(r))
    change(rr)
    ok(R.validate(rr), "agente recusa %s" % what)
try:
    R.resolve(r, {"venv": "x", "outro": 1}, None)
    ok(False, "parâmetro desconhecido recusado")
except R.RecipeError:
    ok(True, "parâmetro desconhecido recusado")
ok(R.pick_cuda("12.4") == "cu124" and R.pick_cuda("12.9") == "cu128" and R.pick_cuda("11.4") == "cpu" and R.pick_cuda(None) == "cpu",
   "variante CUDA escolhida pela versão do driver")

# ── 3. execução pelo agente (receive → trabalho → report → ack) ──
N = [0]


def run(rid, mode, params=None, recover_of=None, tamper=False, recipe=None, timeout=90, shell=None):
    N[0] += 1
    iid = N[0]
    p = recipe or PUB[rid]
    man = p["manifest"] + (" " if tamper else "")
    deps = [{"recipe": PUB[d["recipe"]]["manifest"], "signature": PUB[d["recipe"]]["signature"]}
            for d in (json.loads(p["manifest"])["recipe"].get("depends") or [])]
    R.receive([{"id": iid, "mode": mode, "recipe": man, "signature": p["signature"], "deps": deps, "params": params or {},
                "recover_of": recover_of, **({"shell": shell} if shell else {})}], PUBKEY)
    t0 = time.time()
    while time.time() - t0 < timeout:
        e = [x for x in R.report() if x["id"] == iid]
        if e and e[0]["status"] != "running":
            R.ack([iid])
            res = e[0].get("result") or {}
            res["_status"], res["_log"], res["_id"] = e[0]["status"], e[0].get("log", ""), iid
            return res
        time.sleep(0.3)
    return {"_status": "timeout", "error": "não terminou", "_log": "", "_id": iid}


def steps(res):
    return {s["id"]: s["status"] for s in res.get("steps", [])}


x = run("docker-engine", "dry_run", tamper=True)
ok(x["_status"] == "failed" and "assinatura" in (x.get("error") or ""), "manifesto alterado → recusado pelo agente (assinatura)")
bad = json.loads(PUB["docker-engine"]["manifest"])
bad["recipe"]["operations"].append("shell")
bad["recipe"]["steps"].append({"id": "sh", "op": "shell", "args": {"cmd": "id"}})
signed = json.loads(php(HERE + "/sign_helper.php", API, "raw", stdin=json.dumps(bad)))
x = run("docker-engine", "apply", recipe=signed)
ok(x["_status"] == "failed" and "inválida" in (x.get("error") or ""), "receita assinada mas com operação 'shell' → recusada pelo agente")

# Docker Engine
set_state(pkgs={"docker.io": "24.0.7"})
x = run("docker-engine", "dry_run")
ok(not x["ok"] and any(q["check"] == "conflicts" and not q["ok"] for q in x["requirements"]), "dry-run: docker.io instalado é um conflito (não é removido)")
set_state(pkgs={})
x = run("docker-engine", "dry_run")
ok(x["_status"] == "done" and x["ok"] and set(x.get("would_change", [])) == {"prereq", "repo", "pkgs", "service", "group"},
   "dry-run do Docker: planeia os 5 passos")
ok(not state().get("pkgs") and not os.path.exists(ROOT + "/etc/apt/sources.list.d/docker.list"), "dry-run não alterou nada")
ok("Inst docker-ce" in x["_log"] or "docker-ce" in json.dumps(x["steps"]), "dry-run mostra o que o apt instalaria")
os.environ["PK_AIIMAGE_TEST_SUDO_DENY"] = "1"
x = run("docker-engine", "apply")
del os.environ["PK_AIIMAGE_TEST_SUDO_DENY"]
ok(x["_status"] == "failed" and "sudo" in (x.get("error") or ""), "sem sudo sem password → falha antes de alterar (requisito sudo)")
x = run("docker-engine", "apply")
ok(x["_status"] == "done" and x["ok"] and x["changed"], "instala o Docker Engine (%s)" % (x.get("error") or "ok"))
ok(all(c["ok"] for c in x["verify"]) and len(x["verify"]) == 4, "verificação após instalação: 4/4")
ok(open(ROOT + "/etc/apt/sources.list.d/docker.list").read().startswith("deb [signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu noble stable"),
   "repositório docker com a chave fixada e o codename certo")
ok("docker" in state().get("groups", []), "utilizador do agente no grupo docker")
ok("$ sudo -n apt-get install -y --no-install-recommends" in x["_log"] and "[ 10%]" in x["_log"].replace("[ 1", "[ 1"), "log com comandos e progresso")
x = run("docker-engine", "apply")
ok(x["ok"] and not x["changed"] and set(steps(x).values()) == {"ok"}, "idempotente: 2.ª instalação não altera nada")
x = run("docker-engine", "verify")
ok(x["ok"] and x["verify"], "verificação isolada do Docker ok")
x = run("docker-engine", "apply", params={"add_agent_to_group": False})
ok(steps(x).get("group") == "skipped", "parâmetro bool desactiva o passo do grupo")
# Docker instalado pelas instruções oficiais (repositório em docker.sources, deb822) e agente sem sudo
os.rename(ROOT + "/etc/apt/sources.list.d/docker.list", T + "/docker.list.bak")
open(ROOT + "/etc/apt/sources.list.d/docker.sources", "w").write(
    "Types: deb\nURIs: https://download.docker.com/linux/ubuntu\nSuites: noble\nComponents: stable\nSigned-By: /etc/apt/keyrings/docker.asc\n")
os.environ["PK_AIIMAGE_TEST_SUDO_DENY"] = "1"
x = run("docker-engine", "dry_run")
ok(x["ok"] and steps(x).get("repo") == "ok" and "docker.sources" in json.dumps(x["steps"]) and not x.get("would_change"),
   "repositório já configurado noutro ficheiro (docker.sources) → passo feito, nada a alterar (%s)" % (x.get("error") or steps(x)))
ok(any(q["check"] == "sudo" and q["ok"] and "não é preciso" in q["detail"] for q in x["requirements"]), "sem sudo mas tudo feito → o requisito sudo não bloqueia")
ok(not os.path.exists(ROOT + "/etc/apt/sources.list.d/docker.list"), "não acrescenta um segundo ficheiro do repositório")
x = run("docker-engine", "apply")
ok(x["ok"] and not x["changed"], "instalação sem sudo com tudo feito → ok sem alterações (%s)" % (x.get("error") or "ok"))
open(ROOT + "/etc/apt/sources.list.d/docker.sources", "a").write("Enabled: no\n")
x = run("docker-engine", "dry_run")
ok(not x["ok"] and steps(x).get("repo") == "planned" and any(q["check"] == "sudo" and not q["ok"] and "Repositório Docker" in q["detail"] for q in x["requirements"]),
   "repositório desactivado (Enabled: no) → por fazer; sem sudo bloqueia e diz para que passo")
del os.environ["PK_AIIMAGE_TEST_SUDO_DENY"]
os.remove(ROOT + "/etc/apt/sources.list.d/docker.sources")
os.rename(T + "/docker.list.bak", ROOT + "/etc/apt/sources.list.d/docker.list")

# NVIDIA Container Toolkit
os.environ["PK_AIIMAGE_NVSMI"] = "/bin/false"
x = run("nvidia-container-toolkit", "dry_run")
os.environ["PK_AIIMAGE_NVSMI"] = SMI
ok(not x["ok"] and any(q["check"] == "gpu" and not q["ok"] for q in x["requirements"]), "sem GPU/driver → requisito falha (o driver não é instalado)")
os.environ["PK_AIIMAGE_TEST_APT_DRIVER"] = "1"
x = run("nvidia-container-toolkit", "apply")
del os.environ["PK_AIIMAGE_TEST_APT_DRIVER"]
ok(x["_status"] == "failed" and "drivers NVIDIA" in (x.get("error") or "") and "nvidia-driver-560" not in state().get("pkgs", {}),
   "transacção apt que traria o driver NVIDIA → recusada, nada instalado")
ok(x.get("recovered") is not None, "recuperação automática após a falha (recover.auto)")
ok(not os.path.exists(ROOT + "/etc/apt/sources.list.d/nvidia-container-toolkit.list"), "recuperação removeu o repositório criado")
set_state(containers=["c0ffee"])
x = run("nvidia-container-toolkit", "apply")
ok(x["_status"] == "failed" and "contentor" in (x.get("error") or ""), "não reinicia o Docker com contentores a correr")
ok(not os.path.exists(ROOT + "/etc/docker/daemon.json") and "nvidia-container-toolkit" not in state().get("pkgs", {}),
   "recuperação: daemon.json reposto (não existia) e pacote removido")
x = run("nvidia-container-toolkit", "apply", params={"allow_restart": True})
ok(x["ok"] and steps(x).get("restart") == "done" and state().get("restarts") == 1, "com allow_restart instala e reinicia o Docker (%s)" % (x.get("error") or "ok"))
ok(any(c["check"] == "docker_runtime" and c["ok"] for c in x["verify"]), "runtime nvidia registado no Docker")
x = run("nvidia-container-toolkit", "apply", params={"allow_restart": True})
ok(x["ok"] and not x["changed"] and steps(x).get("restart") == "skipped", "idempotente: sem alterações o Docker não é reiniciado")
set_state(containers=[])

# Python, PyTorch, OpenCV, Transformers, MinIO
x = run("minio-sdk", "apply")
ok(x["_status"] == "failed" and any(not d["ok"] and "requisitos da dependência" in d["detail"] for d in x["deps"]),
   "dependência em falta que não se pode instalar (requisitos dela: %s) bloqueia a instalação" % "; ".join(d["detail"] for d in x["deps"])[:160])
x = run("python-venv", "apply", params={"python": "python3.99"})
ok(x["ok"] and os.path.exists(boot.DATA_DIR + "/envs/pk-ai/.pk-venv"), "ambiente virtual criado em data/envs/pk-ai (%s)" % (x.get("error") or "ok"))
x = run("python-venv", "apply", params={"python": "python3.99"})
ok(x["ok"] and steps(x).get("venv") == "ok", "idempotente: ambiente já existe")

# dependências em falta instalam-se antes dos passos: o dry-run mostra os passos delas, o apply instala e verifica,
# a recuperação desfaz com as regras de cada receita; privilegiadas e com dependências próprias continuam a bloquear
def custom(rid_base, change):
    m = json.loads(PUB[rid_base]["manifest"])
    change(m["recipe"])
    return json.loads(php(HERE + "/sign_helper.php", API, "raw", stdin=json.dumps(m)))
auto = custom("minio-sdk", lambda r: (r.update(id="minio-dep"), r["params"]["venv"].update(default="pk-dep"),
                                      r["depends"][0]["params"].update(python="python3.99")))
envdir = boot.DATA_DIR + "/envs/pk-dep"
x = run("minio-sdk", "dry_run", recipe=auto)
ok(x["ok"] and x["deps"][0].get("auto") and steps(x).get("python-venv/venv") == "planned" and "python-venv/venv" in x["would_change"] and not os.path.exists(envdir),
   "dry-run: dependência em falta mostrada como \"será instalada antes\" com os passos dela, sem alterar nada (%s)" % (x.get("error") or x["deps"][0]["detail"]))
x = run("minio-sdk", "apply", recipe=auto)
ok(x["ok"] and os.path.exists(envdir + "/.pk-venv") and steps(x).get("python-venv/venv") == "done" and steps(x).get("minio") == "done",
   "apply: instala primeiro o ambiente (dependência), verifica-o e depois a receita (%s)" % (x.get("error") or "ok"))
jr = (R.load_rec(x["_id"], "journal.json") or {}).get("journal") or []
ok({e.get("op"): e.get("recipe") for e in jr} == {"venv_create": "python-venv", "pip_install": "minio-dep"} or
   ({e.get("recipe") for e in jr if e.get("op") == "venv_create"} == {"python-venv"} and {e.get("recipe") for e in jr if e.get("op") == "pip_install"} >= {"minio-dep"}),
   "diário: cada alteração fica com a receita a que pertence (%s)" % [(e.get("op"), e.get("recipe")) for e in jr])
x2 = run("minio-sdk", "recover", recover_of=x["_id"], recipe=auto)
ok(x2["ok"] and not os.path.exists(envdir) and any(r_["op"] == "venv_create" and r_["ok"] for r_ in x2["recovered"]),
   "recuperação: desfaz também o ambiente criado pela dependência (recover.undo do python-venv) (%s)" % (x2.get("error") or x2.get("recovered")))
chain = custom("minio-sdk", lambda r: (r.update(id="usa-minio"), r["params"]["venv"].update(default="pk-cadeia"),
                                       r.update(depends=[{"recipe": "minio-sdk", "params": {"venv": "{venv}"}}])))
x = run("minio-sdk", "dry_run", recipe=chain)
ok(not x["ok"] and "dependências próprias" in x["deps"][0]["detail"] and not any(s_["id"].startswith("minio-sdk/") for s_ in x["steps"]),
   "dependência que tem dependências próprias: não se instala sozinha (bloqueia, com o motivo)")
priv = custom("minio-sdk", lambda r: (r.update(id="usa-docker"), r.update(depends=[{"recipe": "docker-engine", "params": {}}])))
keep = state().get("pkgs", {})
set_state(pkgs={})
x = run("minio-sdk", "dry_run", recipe=priv)
set_state(pkgs=keep)
ok(not x["ok"] and "privilegiada" in x["deps"][0]["detail"], "dependência privilegiada em falta: não se instala sozinha (%s)" % x["deps"][0]["detail"][:120])
x = run("pytorch-cuda", "dry_run")
ok(x["ok"] and x["params"]["cuda"] == "cu124" and "cu124" in json.dumps(x["steps"]), "PyTorch: variante cu124 escolhida pelo driver (CUDA 12.4)")
x = run("pytorch-cuda", "apply")
ok(x["ok"] and any("cuda=True" in c["detail"] for c in x["verify"]), "PyTorch instalado e torch.cuda disponível (%s)" % (x.get("error") or "ok"))
ok(any(c[0] == "pip" and "https://download.pytorch.org/whl/cu124" in c for c in state()["calls"]), "pip usou o índice oficial cu124")
for rid in ("opencv", "hf-transformers", "minio-sdk"):
    x = run(rid, "apply")
    ok(x["ok"] and x["changed"], "%s instalado e verificado (%s)" % (rid, x.get("error") or "; ".join(c["detail"] for c in x["verify"])))
x = run("minio-sdk", "apply")
ok(x["ok"] and not x["changed"], "idempotente: minio já instalado")
minio_id = N[0] - 1
x = run("minio-sdk", "recover", recover_of=minio_id)
ok(x["ok"] and any("minio" in r["detail"] for r in x["recovered"]), "recuperação desinstala o que a instalação adicionou")
x = run("minio-sdk", "verify")
ok(not x["ok"], "depois da recuperação a verificação falha (minio removido)")
os.environ["PK_AIIMAGE_TEST_PIP_FAIL"] = "minio"
x = run("minio-sdk", "apply")
del os.environ["PK_AIIMAGE_TEST_PIP_FAIL"]
ok(x["_status"] == "failed" and "pip" in (x.get("error") or ""), "falha do pip é reportada com o erro")
x = run("minio-sdk", "apply")
ok(x["ok"], "nova tentativa depois da falha instala")
x = run("python-venv", "apply", params={"venv": "../x"})
ok(x["_status"] == "failed" and "inválido" in (x.get("error") or ""), "parâmetro com '../' recusado na execução")

# ── Shell remota: instalador assinado e ligado ao pedido, com o agente real (PK simulado) ──
import threading                    # noqa: E402
from http.server import BaseHTTPRequestHandler, HTTPServer   # noqa: E402
PAIRS = []


class FakePK(BaseHTTPRequestHandler):
    def do_POST(self):
        b = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        good = b.get("code") == "cod-unico" and not PAIRS
        PAIRS.append(b)
        out = json.dumps({"token": "pkd_x", "device_id": 5, "name": "srv"} if good else {"error": "Código inválido"}).encode()
        self.send_response(200 if good else 404)
        self.send_header("Content-Length", str(len(out)))
        self.end_headers()
        self.wfile.write(out)

    def log_message(self, *a):
        pass


web = HTTPServer(("127.0.0.1", 0), FakePK)
threading.Thread(target=web.serve_forever, daemon=True).start()
SRC = open(os.path.join(REPO, "assets", "shell", "pk_shell_agent.py"), encoding="utf-8").read()
FILLED = SRC.replace("__PK_API_URL__", "http://127.0.0.1:%d/api/shell.php" % web.server_port).replace("__PK_PAIR_CODE__", "cod-unico").replace("__PK_DEVICE__", "srv").replace("__PK_RUN_AS__", "")


def bundle(iid, script=None):
    j = json.loads(php(HERE + "/sign_helper.php", API, "raw", stdin=json.dumps({"product": "pk-shell-agent", "install_id": iid, "script": script or FILLED})))
    return {"manifest": j["manifest"], "signature": j["signature"]}


SHCFG, SHPY = T + "/home/.config/pk-shell/agent.json", T + "/home/.local/share/pk-shell/pk_shell_agent.py"
x = run("remote-shell", "dry_run")
ok(x["ok"] and x["would_change"] == ["shell"], "shell: dry-run diz o que faria (%s)" % (x.get("error") or "ok"))
os.environ["PK_AIIMAGE_TEST_NO_USER_BUS"] = "1"
x = run("remote-shell", "apply", shell=bundle(N[0] + 1))
del os.environ["PK_AIIMAGE_TEST_NO_USER_BUS"]
ok(x["_status"] == "failed" and "enable-linger" in (x.get("error") or "") and not PAIRS, "shell: sem systemd de utilizador diz o que correr e não emparelha")
x = run("remote-shell", "apply")
ok(x["_status"] == "failed" and "aprovada" in (x.get("error") or ""), "shell: sem instalador do PK (não aprovada) não instala")
b = bundle(N[0] + 1)
b["manifest"] = b["manifest"].replace("srv", "xrv")
x = run("remote-shell", "apply", shell=b)
ok(x["_status"] == "failed" and "assinatura" in (x.get("error") or ""), "shell: instalador alterado → recusado")
x = run("remote-shell", "apply", shell=bundle(9999))
ok(x["_status"] == "failed" and "deste pedido" in (x.get("error") or "") and not PAIRS, "shell: instalador de outro pedido → recusado")
x = run("remote-shell", "apply", recipe=custom("python-venv", lambda r: r.update(id="traz-shell", depends=[{"recipe": "remote-shell", "params": {}}])))
ok(x["_status"] == "failed" and "dependência" in (x.get("error") or ""), "shell: não se instala como dependência de outra receita")
x = run("remote-shell", "apply", shell=bundle(N[0] + 1))
ok(x["ok"] and x["changed"] and len(PAIRS) == 1 and os.path.isfile(SHPY) and json.load(open(SHCFG))["token"] == "pkd_x",
   "shell: instalada, emparelhada e com o serviço activo (%s)" % (x.get("error") or x["verify"][0]["detail"]))
sid = x["_id"]
ok("cod-unico" not in x["_log"] and "cod-unico" not in json.dumps(x) and not [f for f in os.listdir(R.installs_dir()) if "shell" in f],
   "shell: o código não fica no registo nem em ficheiros temporários")
ok(not any(c[0] == "sudo" and "pk-shell" in " ".join(c) for c in state()["calls"]), "shell: não usa sudo")
x = run("remote-shell", "apply", shell=bundle(N[0] + 1))
ok(x["ok"] and not x["changed"] and len(PAIRS) == 1, "shell: já instalada → não volta a emparelhar")
x = run("remote-shell", "recover", recover_of=sid)
ok(x["ok"] and not os.path.exists(SHPY) and not os.path.exists(SHCFG) and not state()["user_units"], "shell: recuperação remove serviço, token e ficheiros (%s)" % (x.get("error") or "ok"))
x = run("remote-shell", "apply", shell=bundle(N[0] + 1))
ok(x["_status"] == "failed" and not os.path.exists(SHCFG), "shell: código já usado → falha sem deixar nada")
web.shutdown()

# nunca shell, nunca drivers/kernel nas chamadas feitas
calls = state().get("calls", [])
ok(not any(c[0] in ("sh", "bash") or any(";" in a or "|" in a for a in c) for c in calls), "nenhuma chamada a uma shell nem com metacaracteres")
ok(not any(c[0] == "apt-get" and any(R.FORBIDDEN_APT.match(a) for a in c) for c in calls), "nenhuma chamada apt com drivers NVIDIA/kernel")
# relatório: depois do ack deixa de ser enviado
ok(R.report() == [], "operações confirmadas pelo PK deixam de ser reportadas")

shutil.rmtree(T, ignore_errors=True)
print("\n%d falha(s)" % len(FAILS))
sys.exit(1 if FAILS else 0)
