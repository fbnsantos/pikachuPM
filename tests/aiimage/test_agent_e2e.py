#!/usr/bin/env python3
"""
Integração do agente AI Image (sem MySQL): processos reais do agente (supervisor + filho + worker + plugins)
contra um PK simulado que implementa o contrato de AIIMAGE_ARCHITECTURE.md. Manifestos, assinaturas e módulos
embebidos são gerados pelo código PHP real (tests/aiimage/sign_helper.php → api/aiimage.php).

Requisitos: Linux (ou WSL), python3 ≥ 3.6, php-cli com sodium.
Uso:  python3 tests/aiimage/test_agent_e2e.py        (≈ 5 min; código de saída 0 = tudo ok)

Fase A (agente 1.0 instalado): migração 1.0 → 2.1 (instalador com módulos embebidos, mesmo token), release
assinada, manifesto adulterado / assinado mas mal formado, actualização, promoção do supervisor, rollback,
"Tentar de novo", adiamento com trabalho em curso, urgente sem o matar, worker, pacotes (instalar, adulterado,
retirar), plugin como trabalho independente, reconstrução da release a partir do supervisor estável.
Fase B (agente 2.0.0 instalado): actualização 2.0.0 → 2.1 modular pelo mecanismo da 2.0.
"""
import base64, hashlib, http.server, json, os, shutil, signal, struct, subprocess, sys, tempfile, threading, time
import uuid as uuidlib

sys.dont_write_bytecode = True   # não deixar __pycache__ em assets/
HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, "..", ".."))
API = os.path.join(REPO, "api", "aiimage.php")
ASSETS = os.path.join(REPO, "assets", "aiimage")
V1 = os.path.join(HERE, "fixtures", "pk_aiimage_agent_v1.py")
V20 = os.path.join(HERE, "fixtures", "v2_0")
FAILS = []
sys.path.insert(0, ASSETS)
import pk_aiimage_agent as agent   # noqa: E402
import pkagent_updates as upd      # noqa: E402


def ok(cond, msg):
    print(("OK   " if cond else "FAIL ") + msg, flush=True)
    if not cond:
        FAILS.append(msg)
    return cond


def php(*args, stdin=None):
    return subprocess.run(["php"] + list(args), input=stdin, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                          universal_newlines=True, check=True, env=os.environ).stdout


os.environ["SK"] = php("-r", "echo base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));")
T = tempfile.mkdtemp(prefix="aiimg-e2e-")
helper = lambda *a, **k: json.loads(php(HERE + "/sign_helper.php", API, *a, **k))
sign_raw = lambda text: helper("raw", stdin=text)
AGENT_FILES = sorted(n for n in os.listdir(ASSETS) if n.endswith(".py") and (n.startswith("pkagent_") or n in ("pk_aiimage_agent.py", "pk_aiimage_worker.py", "pkmodel.py")))   # = ai_agent_files() do PHP


def mkrel(ver, patch=None):
    d = os.path.join(T, "src-" + ver)
    os.makedirs(d)
    for n in AGENT_FILES:
        c = open(os.path.join(ASSETS, n)).read()
        if n == "pk_aiimage_agent.py":
            c = c.replace('VERSION = "%s"' % agent.VERSION, 'VERSION = "%s"' % ver, 1)
        if patch and n in patch:
            c = patch[n](c)
        open(os.path.join(d, n), "w").write(c)
    j = helper("release", d)
    j["files"] = {n: open(os.path.join(d, n), "rb").read() for n in j["names"]}
    j["bundle"] = helper("bundle", d)["bundle"]
    j["urgent"] = False
    return j


DJTEST = {"package.json": json.dumps({"name": "djtest", "version": "1.0.0", "description": "Plugins de teste do Job Manager",
                                       "requires": {"python": "3.6", "agent": "2.4.0", "min_free_mb": 1},
                                       "plugins": {"slow": {"module": "djtest", "function": "slow", "kind": "train", "description": "espera"},
                                                   "fail": {"module": "djtest", "function": "fail", "kind": "infer", "description": "falha"}}}),
          "djtest.py": """import os, time


def slow(params, ctx):
    n = float(params.get("secs", 5))
    t0 = time.time()
    k = 0
    while time.time() - t0 < n:
        ctx.progress(100.0 * (time.time() - t0) / n, "a trabalhar")
        for _ in range(int(params.get("chatty", 0))):   # muita saída (registos incrementais)
            k += 1
            print("linha %06d çãé " % k + "x" * 60, flush=True)
            if k % 10 == 0:
                import sys
                print("aviso %d" % k, file=sys.stderr, flush=True)
        open(os.path.join(ctx.workdir, "checkpoint.txt"), "w").write(str(time.time()))
        time.sleep(0.5)
    return {"ok": True, "uuid": ctx.uuid, "run_id": ctx.run_id, "inputs": ctx.inputs, "outputs": ctx.outputs,
            "resume": ctx.resume, "cuda": os.environ.get("CUDA_VISIBLE_DEVICES"), "workdir": ctx.workdir}


def fail(params, ctx):
    raise RuntimeError("falha de teste")
"""}


def mkdj():
    d = os.path.join(T, "pkgsrc-djtest")
    os.makedirs(os.path.join(d, "packages", "djtest"))
    for n, c in DJTEST.items():
        open(os.path.join(d, "packages", "djtest", n), "w").write(c + ("" if c.endswith("\n") else "\n"))
    j = helper("package", d, "djtest")
    j["files"] = {n: base64.b64decode(c) for n, c in j["files"].items()}
    return j


def mkpkg(version=None, tamper=False):
    d = os.path.join(T, "pkgsrc-%s-%s" % (version, tamper))
    shutil.copytree(os.path.join(ASSETS, "packages"), os.path.join(d, "packages"))
    if version:
        pj = os.path.join(d, "packages", "imgtools", "package.json")
        m = json.load(open(pj))
        m["version"] = version
        json.dump(m, open(pj, "w"))
    j = helper("package", d, "imgtools")
    j["files"] = {n: base64.b64decode(c) for n, c in j["files"].items()}
    if tamper:
        j["files"]["imgtools.py"] += b"\n# alterado\n"
    return j


# ── 1. assinatura PHP (sodium) → verificação Python (RFC 8032) ──
r = sign_raw('{"version":"9.9.9","texto":"olá ✓"}')
pub, sig = base64.b64decode(r["pubkey"]), base64.b64decode(r["signature"])
ok(upd.ed25519_verify(pub, r["manifest"].encode(), sig), "assinatura do PHP verifica no agente")
ok(not upd.ed25519_verify(pub, r["manifest"].encode() + b" ", sig), "texto alterado → assinatura rejeitada")
ok(not upd.ed25519_verify(pub, r["manifest"].encode(), sig[:-1] + bytes([sig[-1] ^ 1])), "assinatura alterada → rejeitada")
ok(subprocess.run([sys.executable, os.path.join(ASSETS, "pk_aiimage_agent.py"), "--selftest"], stdout=subprocess.PIPE,
                  env=dict(os.environ, PYTHONDONTWRITEBYTECODE="1")).returncode == 0,
   "--selftest (bootstrap + todos os módulos)")
ok(len(open(os.path.join(ASSETS, "pk_aiimage_agent.py")).read().splitlines()) < 650, "bootstrap pequeno")
ok(all(upd.re.match(upd.FLAT_NAME, n) for n in AGENT_FILES), "nomes dos ficheiros da release aceites por agentes 2.0")

# ── PK simulado (contrato de agent_poll / agent_release_file / agent_update / agent_package_file) ──
S = {}
PUB = None
SLOW = ("packages", "plugins", "storage", "models", "install", "inventory", "services")


def reset():
    S.clear()
    S.update(target=None, failed=None, history=[], proto=None, release_sha=None, clear=None, rel={}, body={},
             pkgs={}, clear_pkg=False, slow={}, dig={}, raw=[], maint=None, refresh=False,
             inst_offer=[], inst_rep={}, inst_seen=[],
             dj_rep={}, dj_seen=[], dj_bodies=[], job_offers=[], job_cancel=[], job_abort=[], down=False,
             log_inc=False, logs={}, log_sent=0, drop_ack=0, svc_actions=[], svc_results={}, services=None)


def fill(t):
    return (t["files"]["pk_aiimage_agent.py"].decode().replace("__PK_API_URL__", URL).replace("__PK_PAIR_CODE__", "")
            .replace("__PK_DEVICE__", "lab").replace("__PK_RUN_AS__", "").replace("__PK_PUBKEY__", PUB)
            .replace("__PK_BUNDLE__", t["bundle"]))


class H(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def send(self, code, data, raw=False):
        self.send_response(code)
        self.end_headers()
        self.wfile.write(data if raw else json.dumps(data).encode())

    def do_POST(self):
        act = self.path.split("action=")[1]
        b = json.loads(self.rfile.read(int(self.headers["Content-Length"])) or b"{}")
        if self.headers.get("Authorization") != "Bearer pka_x":
            return self.send(401, {"error": "revogado"})
        if S["down"] and act == "agent_poll":   # PK inacessível (falha de rede / manutenção do PK)
            return self.send(503, {"error": "indisponível"})
        t = S["target"]
        if act == "agent_release_file":
            if t and b.get("version") == t["version"] and b.get("name") in t["files"]:
                return self.send(200, t["files"][b["name"]], True)
            return self.send(404, {"error": "não encontrado"})
        if act == "agent_package_file":
            p = S["pkgs"].get(b.get("name"))
            if p and p["version"] == b.get("version") and b.get("file") in p["files"]:
                return self.send(200, p["files"][b["file"]], True)
            return self.send(404, {"error": "não encontrado"})
        if act == "agent_update":
            return self.send(200, fill(t).encode(), True)
        proto, rel = b.get("proto", 1), b.get("release") or {}
        feats = b.get("features") or []
        delta = "delta" in feats and not b.get("status_only")
        resend = []
        if delta:   # como o PK: partes lentas guardadas; pede as que faltam (digest diferente)
            S["raw"].append((len(json.dumps(b)), sorted(k for k in SLOW if k in b)))
            for k in SLOW:
                if k in b:
                    S["slow"][k], S["dig"][k] = b[k], (b.get("digests") or {}).get(k)
                elif (b.get("digests") or {}).get(k) != S["dig"].get(k):
                    resend.append(k)
            b = dict(b, **{k: v for k, v in S["slow"].items() if k not in b})
        S["proto"], S["release_sha"], S["rel"], S["body"] = proto, rel.get("current_sha"), rel, b
        ack = []
        for e in b.get("events", []):
            ack.append(e["id"])
            if e["id"] in [h["id"] for h in S["history"]]:
                continue
            S["history"].append(e)
            if e["type"] in ("failed", "rollback"):
                S["failed"] = e["from"] if e["type"] == "rollback" else e["version"]
            if e["type"] == "healthy" and S["failed"] == e["version"]:
                S["failed"] = None
        if proto < 2 and b.get("update_error"):
            S["failed"] = t["version"]
        res = {"ok": True, "interval": 10, "ack_events": ack}
        if delta:
            res["delta"] = True
            if resend:
                res["resend"] = resend
        if "maintenance" in feats and S["maint"] is not None:
            res["maintenance"] = S["maint"]
        if S["refresh"] and "inventory" in feats:
            res["inventory_refresh"], S["refresh"] = True, False
        if "recipes" in feats and not b.get("status_only"):   # Installation Manager: relatórios → ack; próximo pedido
            for r in b.get("installs") or []:
                S["inst_rep"][r["id"]] = r
                S["inst_seen"].append(r["id"])
            fin = [r["id"] for r in b.get("installs") or [] if r["status"] != "running"]
            if fin:
                res["install_ack"] = fin
            if S["inst_offer"]:
                res["installs"], S["inst_offer"] = S["inst_offer"], []
        if "jobs" in feats and not b.get("status_only"):   # Job Manager: relatórios → ack dos finais; ofertas/paragens pendentes
            S["dj_bodies"].append({k: b.get(k) for k in ("djobs", "djobs_cap", "djobs_reconnect")})
            for r in b.get("djobs") or []:
                S["dj_rep"][r["run_id"]] = r
                S["dj_seen"].append(r["run_id"])
            fin = [r["run_id"] for r in b.get("djobs") or [] if r["status"] not in ("accepted", "running")]
            if fin:
                res["job_ack"] = fin
            if S["log_inc"]:   # registos incrementais: junta por offsets e confirma até onde tem
                res["log_inc"] = 1
                acks = {}
                for r in b.get("djobs") or []:
                    for st, c in (r.get("logs") or {}).items():
                        L = S["logs"].setdefault((r["run_id"], st), {"have": 0, "text": "", "dups": 0})
                        S["log_sent"] += len(c["text"].encode())
                        if c["off"] + c["len"] <= L["have"]:
                            L["dups"] += 1
                        elif c["off"] <= L["have"]:
                            L["text"] += c["text"].encode()[L["have"] - c["off"]:].decode()
                            L["have"] = c["off"] + c["len"]
                        else:
                            L["text"] += "[lacuna]"
                            L["have"] = c["off"] + c["len"]
                        acks.setdefault("job:" + r["run_id"], {})[st] = L["have"]
                if S["drop_ack"] > 0 and acks:   # resposta "perdida": o agente reenvia de trás
                    S["drop_ack"] -= 1
                elif acks:
                    res["log_ack"] = acks
            for k in ("job_offers", "job_cancel", "job_abort"):
                if S[k]:
                    res[k], S[k] = S[k], []
        if "services" in feats and not b.get("status_only"):
            if "services" in b:   # parte lenta: só vem quando muda
                S["services"] = b["services"]
            done = []
            for r in b.get("service_results") or []:
                S["svc_results"][r["id"]] = r
                done.append(r["id"])
            if done:
                res["service_ack"] = done
            if S["svc_actions"]:
                res["service_actions"], S["svc_actions"] = S["svc_actions"], []
        if S["clear"]:
            res["clear_failed"], S["clear"] = S["clear"], None
        if t and t["version"] != S["failed"]:
            msha = hashlib.sha256(t["manifest"].encode()).hexdigest()
            if proto >= 2:
                if msha != rel.get("current_sha") and rel.get("pending") != t["version"]:
                    res["release"] = {k: t[k] for k in ("version", "manifest", "signature", "urgent")}
            elif b.get("version") != t["version"]:
                res["update"] = {"version": t["version"], "sha256": hashlib.sha256(fill(t).encode()).hexdigest()}
        if "packages" in (b.get("features") or []):
            have = b.get("packages") or {}
            if S["clear_pkg"]:
                res["clear_pkg_failed"], S["clear_pkg"] = True, False
            res["packages_wanted"] = sorted(S["pkgs"])
            res["packages"] = [dict(name=n, **{k: p[k] for k in ("manifest", "signature", "version")}) for n, p in sorted(S["pkgs"].items())
                               if not ((have.get(n) or {}).get("sha") == hashlib.sha256(p["manifest"].encode()).hexdigest()
                                       and (have.get(n) or {}).get("active"))
                               and (p["version"] not in (have.get(n) or {}).get("failed", []) or res.get("clear_pkg_failed"))]
        self.send(200, res)


srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), H)
URL = "http://127.0.0.1:%d/api/aiimage.php" % srv.server_address[1]
threading.Thread(target=srv.serve_forever, daemon=True).start()

base = mkrel(agent.VERSION)
PUB = base["pubkey"]
types = lambda: [(h["type"], h["version"]) for h in S["history"]]
msha = lambda r: hashlib.sha256(r["manifest"].encode()).hexdigest()


NVSMI = os.path.join(T, "fake-nvidia-smi")
open(NVSMI, "w").write("""#!/bin/sh
case "$1" in
  "") echo "| NVIDIA-SMI 550.54.14    Driver Version: 550.54.14    CUDA Version: 12.4 |" ;;
  --query-gpu=driver_version) echo "550.54.14" ;;
  --query-gpu=index,name,uuid,memory.total,compute_cap,power.limit) echo "0, NVIDIA RTX 4090, GPU-1a2b3c, 24564, 8.9, 450.00" ;;
  --query-gpu=name,utilization.gpu,memory.used,memory.total,temperature.gpu,power.draw) echo "NVIDIA RTX 4090, 37, 1200, 24564, 55, 120.50" ;;
  --query-compute-apps=*) ;;
  *) exit 6 ;;
esac
""")
os.chmod(NVSMI, 0o755)


class Env:
    def __init__(self, name):
        self.home = os.path.join(T, name)
        self.cfgd = os.path.join(self.home, ".config", "pk-aiimage")
        self.inst = os.path.join(self.home, ".local", "share", "pk-aiimage")
        os.makedirs(self.cfgd)
        os.makedirs(self.inst)
        self.env = dict(os.environ, HOME=self.home, PK_AIIMAGE_CONFIG_DIR=self.cfgd, PK_AIIMAGE_INSTALL_DIR=self.inst,
                        PYTHONDONTWRITEBYTECODE="1", PK_AIIMAGE_NO_NVML="1", PK_AIIMAGE_NVSMI=NVSMI)
        self.stable = os.path.join(self.inst, "pk_aiimage_agent.py")
        self.logp = os.path.join(T, name + ".log")
        self.proc = None
        json.dump({"api_url": URL, "token": "pka_x", "server_id": 1, "name": "lab"}, open(os.path.join(self.cfgd, "agent.json"), "w"))

    def start(self):
        self.proc = subprocess.Popen([sys.executable, self.stable, "--run"], env=self.env, stdout=open(self.logp, "a"),
                                     stderr=subprocess.STDOUT)

    def stop(self):
        if not self.proc or self.proc.poll() is not None:
            return True
        self.proc.send_signal(signal.SIGTERM)
        try:
            self.proc.wait(20)
            return True
        except subprocess.TimeoutExpired:
            self.proc.kill()
            return False

    def state(self):
        return json.load(open(os.path.join(self.cfgd, "state.json")))

    def worker(self, *a):
        return subprocess.run([sys.executable, os.path.join(self.inst, "current", "pk_aiimage_worker.py")] + list(a), env=self.env,
                              stdout=subprocess.PIPE, stderr=subprocess.STDOUT, universal_newlines=True)

    def wait(self, cond, secs, msg):
        t0 = time.time()
        while time.time() - t0 < secs:
            try:
                if cond():
                    return ok(True, msg + " (%ds)" % (time.time() - t0))
            except (OSError, ValueError, KeyError, TypeError):
                pass
            if self.proc.poll() is not None:
                break
            time.sleep(0.5)
        ok(False, msg)
        print(open(self.logp).read()[-3000:])
        return False


def fill_v(src):
    return (src.replace("__PK_API_URL__", URL).replace("__PK_PAIR_CODE__", "").replace("__PK_DEVICE__", "lab")
            .replace("__PK_RUN_AS__", "").replace("__PK_TEMPLATE_SHA__", "a" * 64).replace("__PK_PUBKEY__", PUB))


E = None
try:
    # ════════ Fase A: agente 1.0 instalado ════════
    reset()
    E = Env("homeA")
    open(E.stable, "w").write(fill_v(open(V1).read()))
    E.start()
    S["target"] = base
    E.wait(lambda: S["proto"] == 2, 40, "agente 1.0 migrou para 2.1 pelo canal antigo (mesmo token)")
    E.wait(lambda: S["release_sha"] == msha(base), 60, "release assinada instalada e confirmada")
    ok(("adopted", agent.VERSION) in types() and ("healthy", agent.VERSION) in types(), "histórico: adopted + healthy")
    ok(json.load(open(os.path.join(E.cfgd, "agent.json"))).get("release_pubkey") == PUB, "chave pública fixada no agent.json")
    cur = os.path.realpath(os.path.join(E.inst, "current"))
    ok(sorted(n for n in os.listdir(cur) if n.endswith(".py")) == AGENT_FILES, "release com bootstrap + %d módulos + worker" % (len(AGENT_FILES) - 2))
    ok("packages" in S["body"].get("features", []) and isinstance(S["body"].get("storage"), dict)
       and S["body"].get("install", {}).get("mode") == "none", "heartbeat modular: features, storage, install")
    ok(not agent.placeholder(agent.re.search(r'^BUNDLE = "([^"]*)"', open(E.stable).read(), agent.re.M).group(1)),
       "supervisor estável traz os módulos embebidos")

    tam = mkrel("2.90.1")
    tam = dict(tam, manifest=tam["manifest"].replace('"schema":1', '"schema":2'))
    S["target"] = tam
    E.wait(lambda: ("failed", "2.90.1") in types(), 40, "manifesto adulterado rejeitado")

    m = json.loads(mkrel("2.90.2")["manifest"])
    for f in m["files"]:
        f.pop("size")
    bad = sign_raw(json.dumps(m))
    S["target"] = {"version": "2.90.2", "manifest": bad["manifest"], "signature": bad["signature"], "urgent": False, "files": {}}
    E.wait(lambda: ("failed", "2.90.2") in types(), 40, "manifesto assinado mas mal formado → rejeitado")
    ok(E.proc.poll() is None and E.state()["current"] == agent.VERSION and not E.state().get("crashes"), "agente não caiu nem fez rollback")

    good = mkrel("2.90.3")
    S["target"] = good
    E.wait(lambda: S["release_sha"] == msha(good), 60, "2.90.3 instalada e saudável")
    ok('VERSION = "2.90.3"' in open(E.stable).read(), "supervisor estável promovido")

    broken = mkrel("2.90.4", {"pkagent_comm.py": lambda c: c.replace(
        '        boot.log("Agente v%s ligado a %s" % (boot.VERSION, self.api.url))', "        raise SystemExit(9)")})
    S["target"] = broken
    E.wait(lambda: ("rollback", "2.90.3") in types(), 90, "2.90.4 (módulo partido) não arranca → rollback para 2.90.3")
    ok(E.state()["current"] == "2.90.3" and "2.90.4" in E.state()["failed"], "2.90.4 marcada falhada no agente")
    S["failed"] = None
    time.sleep(12)
    ok(E.state()["current"] == "2.90.3" and E.state()["pending"] is None, "não repete a versão falhada")
    S["target"] = mkrel("2.90.5")
    S["clear"] = "2.90.4"
    E.wait(lambda: "2.90.4" not in E.state()["failed"], 30, "clear_failed (Tentar de novo) limpa a falha no agente")
    E.wait(lambda: S["release_sha"] == msha(S["target"]), 60, "2.90.5 instalada")

    # inventário + heartbeat delta
    E.wait(lambda: len(S["raw"]) >= 3 and not S["raw"][-1][1], 30, "heartbeat delta: partes lentas só como digest")
    full = max(n for n, k in S["raw"] if "inventory" in k)
    small = S["raw"][-1][0]
    ok(small < full / 2 and small < 6000, "heartbeat pequeno: %d bytes (com inventário e partes lentas: %d)" % (small, full))
    iv = S["slow"].get("inventory") or {}
    g = iv.get("gpu") or {}
    ok(iv.get("cpu", {}).get("logical") and iv.get("memory", {}).get("total") and iv.get("os", {}).get("kernel")
       and iv.get("python", {}).get("agent", {}).get("version"), "inventário: CPU, RAM, SO, Python")
    ok(g.get("source") == "nvidia-smi" and g.get("driver") == "550.54.14" and (g.get("devices") or [{}])[0].get("name") == "NVIDIA RTX 4090"
       and g["devices"][0].get("compute_cap") == "8.9" and g["devices"][0].get("vram_mb") == 24564, "inventário GPU (nvidia-smi sem NVML): %s" % g.get("devices"))
    ok((iv.get("cuda") or {}).get("driver_max") == "12.4" and iv["cuda"].get("usable"), "CUDA suportado pelo driver: 12.4")
    ok("containers" in iv and "storage" in iv and isinstance(iv["storage"].get("filesystems"), list), "inventário: contentores e armazenamento")
    mg = (S["body"].get("metrics") or {}).get("gpus") or [{}]
    ok(mg[0].get("util") == 37 and mg[0].get("power_w") == 120.5, "métricas da GPU no heartbeat (utilização, potência)")
    S["dig"].pop("inventory")
    n0 = len(S["raw"])
    E.wait(lambda: any("inventory" in k for _, k in S["raw"][n0:]), 30, "PK sem o inventário → resend → agente reenvia-o")
    n0 = len(S["raw"])
    E.wait(lambda: len(S["raw"]) > n0 + 1 and not S["raw"][-1][1], 30, "depois volta aos heartbeats pequenos")
    S["refresh"] = True
    n0 = len(S["raw"])
    E.wait(lambda: any("inventory" in k for _, k in S["raw"][n0:]), 30, "inventory_refresh: recolhe e envia de novo")

    # modo de manutenção + reservas
    S["maint"] = {"on": True, "note": "troca de disco"}
    E.wait(lambda: (E.state().get("maintenance") or {}).get("on"), 30, "modo de manutenção chega ao agente")
    r = E.worker("run", "--name", "x", "--", "true")
    ok(r.returncode != 0 and "manutenção" in r.stdout and "troca de disco" in r.stdout, "worker recusa trabalhos novos em manutenção")
    E.wait(lambda: S["body"].get("maintenance") is True, 30, "agente reporta a manutenção no heartbeat seguinte")
    ok("manutenção" in E.worker("list").stdout, "worker list mostra a manutenção")
    r = E.worker("run", "--force", "--name", "reserva", "--gpus", "0", "--cpus", "2", "--mem", "1G", "--vram", "4G", "--",
                 "sh", "-c", "echo cvd=$CUDA_VISIBLE_DEVICES; sleep 40")
    rj = r.stdout.strip().splitlines()[-1] if r.returncode == 0 and r.stdout.strip() else "?"
    ok(r.returncode == 0, "--force arranca mesmo em manutenção")
    E.wait(lambda: (S["body"].get("busy") or {}).get("reserved", {}).get("gpus") == [0], 30, "reserva reportada no heartbeat")
    rv = S["body"]["busy"]["reserved"]
    ok((rv.get("cpus"), rv.get("mem_mb"), rv.get("vram_mb"), rv.get("jobs")) == (2.0, 1024, 4096, 1), "reservado: 2 CPU, 1 GB RAM, 4 GB VRAM, 1 trabalho")
    ok("cvd=0" in E.worker("logs", rj).stdout, "--gpus limita CUDA_VISIBLE_DEVICES")
    ok(json.load(open(os.path.join(E.inst, "jobs", rj + ".json"))).get("forced") is True, "trabalho forçado em manutenção fica marcado")
    w = E.worker("run", "--force", "--gpus", "0", "--name", "y", "--", "true")
    ok("já reservada" in w.stdout, "aviso: GPU já reservada por outro trabalho")
    E.worker("stop", rj)
    S["maint"] = {"on": False, "note": ""}
    E.wait(lambda: not (E.state().get("maintenance") or {}).get("on"), 30, "fim da manutenção chega ao agente")
    E.wait(lambda: not (S["body"].get("busy") or {}).get("reserved", {}).get("jobs"), 30, "trabalho terminado → reserva libertada")

    # Installation Manager pelo heartbeat: pedido assinado → trabalho "install" → relatório → ack
    rec = json.loads(php(HERE + "/sign_helper.php", API, "recipe", ASSETS + "/", os.path.join(ASSETS, "recipes", "python-venv.json")))
    ok(not rec["failed"], "receita python-venv assinada pelo PK")
    ok("recipes" in S["body"].get("features", []), "agente anuncia a feature recipes")
    S["inst_offer"] = [{"id": 901, "mode": "dry_run", "recipe": rec["manifest"], "signature": rec["signature"], "deps": [], "params": {"venv": "e2e"}}]
    E.wait(lambda: (S["inst_rep"].get(901) or {}).get("status") in ("done", "failed"), 60, "dry-run pedido pelo PK corre e é reportado")
    r9 = S["inst_rep"].get(901) or {}
    res9 = r9.get("result") or {}
    ok(res9.get("mode") == "dry_run" and res9.get("steps") and res9.get("params", {}).get("venv") == "e2e" and "Receita python-venv" in r9.get("log", ""),
       "relatório com passos, parâmetros e log")
    ok(not os.path.exists(os.path.join(E.inst, "data", "envs", "e2e")), "dry-run pelo heartbeat não criou o ambiente")
    ok(any(json.load(open(os.path.join(E.inst, "jobs", f))).get("install_id") == 901 and json.load(open(os.path.join(E.inst, "jobs", f))).get("kind") == "install"
           for f in os.listdir(os.path.join(E.inst, "jobs")) if f.endswith(".json") and f.count(".") == 1), "corre como trabalho do tipo install")
    S["inst_offer"] = [{"id": 902, "mode": "dry_run", "recipe": rec["manifest"] + " ", "signature": rec["signature"], "deps": [], "params": {}}]
    E.wait(lambda: (S["inst_rep"].get(902) or {}).get("status") == "failed", 30, "pedido com manifesto alterado → recusado e reportado")
    ok("assinatura" in json.dumps(S["inst_rep"][902].get("result")), "motivo: assinatura")
    n = len(S["inst_seen"])
    time.sleep(12)
    ok(not [i for i in S["inst_seen"][n:] if i in (901, 902)], "depois do ack o agente deixa de reportar as operações")

    # pacotes + plugins
    S["pkgs"] = {"imgtools": mkpkg("1.0.0")}
    E.wait(lambda: (S["body"].get("packages") or {}).get("imgtools", {}).get("active"), 40, "pacote imgtools instalado (sem reiniciar o agente)")
    ok(("pkginstalled", "1.0.0") in types() and E.state()["current"] == "2.90.5", "evento pkginstalled; release não mudou")
    E.wait(lambda: [p["id"] for p in S["body"].get("plugins", [])] == ["imgtools.image_stats"], 20, "plugin imgtools.image_stats reportado ao PK")
    imgs = os.path.join(T, "imgs")
    os.makedirs(os.path.join(imgs, "sub"))
    open(os.path.join(imgs, "a.png"), "wb").write(b"\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR" + struct.pack(">II", 640, 480) + b"\x08\x02" + b"\0" * 20)
    open(os.path.join(imgs, "b.gif"), "wb").write(b"GIF89a" + struct.pack("<HH", 32, 16) + b"\0" * 20)
    open(os.path.join(imgs, "sub", "c.jpg"), "wb").write(b"\xff\xd8\xff\xc0\x00\x11\x08" + struct.pack(">HH", 200, 300) + b"\x03" + b"\0" * 12)
    open(os.path.join(imgs, "sub", "d.bmp"), "wb").write(b"BM" + b"\0" * 16 + struct.pack("<ii", 100, -50) + b"\0" * 10)
    open(os.path.join(imgs, "e.png"), "wb").write(b"lixo")
    out = E.worker("plugin", "imgtools.image_stats", "--params", json.dumps({"path": imgs})).stdout.strip()
    jid = out.splitlines()[-1] if out else "?"
    E.wait(lambda: E.worker("result", jid).returncode == 0, 20, "plugin correu como trabalho independente (%s)" % jid)
    try:
        res = json.loads(E.worker("result", jid).stdout)
    except ValueError:
        res = {}
    ok(res.get("images") == 5 and res.get("unreadable") == 1 and res.get("formats") == {"png": 1, "gif": 1, "jpeg": 1, "bmp": 1}
       and res.get("width", {}).get("max") == 640 and res.get("height", {}).get("min") == 16,
       "resultado do plugin: %s" % {k: res.get(k) for k in ("images", "formats", "width", "height")})
    jfile = os.path.join(E.inst, "jobs", jid + ".json")
    E.wait(lambda: json.load(open(jfile)).get("status") == "done", 10, "o monitor regista o fim (verifica o processo a cada 0,5 s)")
    try:
        job = json.load(open(jfile))
    except (OSError, ValueError):
        job = {}
    ok(job.get("status") == "done" and job.get("kind") == "infer" and (job.get("progress") or {}).get("pct") == 100
       and job.get("package_version") == "1.0.0", "registo do trabalho: done, progresso 100%, versão do pacote")
    ok(job.get("monitor_pid") not in (None, E.proc.pid), "o trabalho não é filho do agente")

    # ── Job Manager distribuído (contrato do agent_poll: djobs / djobs_cap / job_offers / job_cancel / job_abort / job_ack) ──
    ok("jobs" in S["body"].get("features", []), "agente anuncia a feature jobs")
    cap = (S["dj_bodies"][-1] if S["dj_bodies"] else {}).get("djobs_cap") or {}
    ok(cap.get("max", 0) >= 1 and cap.get("accepting") is True and cap.get("free_gpus") == [0] and cap.get("cpus_free", 0) > 0
       and "mem_free_mb" in cap, "capacidade reportada (máx., GPUs, CPUs e memória livres): %s" % cap)
    ok("executor" in S["body"].get("features", []) and all("runtime" in p for p in S["body"].get("plugins", []) if not p.get("invalid")),
       "agente anuncia o executor; plugins com runtime")
    S["pkgs"] = {"imgtools": S["pkgs"]["imgtools"], "djtest": mkdj()}
    E.wait(lambda: {"djtest.slow", "djtest.fail"} <= {p["id"] for p in S["body"].get("plugins", [])}, 40, "pacote de teste djtest instalado")
    rid = lambda: os.urandom(16).hex()
    djrep = lambda r: S["dj_rep"].get(r) or {}

    def offer(typ, params, **kw):
        o = dict({"uuid": str(uuidlib.uuid4()), "run_id": rid(), "type": typ, "name": "e2e " + typ, "params": params,
                  "requirements": {}, "timeout": 600, "inputs": [], "outputs": [], "attempt": 1, "lease": 300}, **kw)
        S["job_offers"] = [o]
        return o
    local = lambda u: [n for n in os.listdir(os.path.join(E.inst, "jobs")) if n.endswith(".json") and n.count(".") == 1
                       and json.load(open(os.path.join(E.inst, "jobs", n))).get("uuid") == u]

    o1 = offer("imgtools.image_stats", {"path": imgs}, inputs=[{"kind": "path", "ref": imgs}], outputs=[{"kind": "s3", "ref": "res/x"}])
    E.wait(lambda: djrep(o1["run_id"]).get("status") == "completed", 40, "tarefa atribuída pelo PK corre e é reportada completed")
    ok((djrep(o1["run_id"]).get("result") or {}).get("images") == 5 and djrep(o1["run_id"]).get("uuid") == o1["uuid"], "resultado e UUID no relatório")
    n = len(S["dj_seen"])
    S["job_offers"] = [o1]   # oferta repetida (resposta perdida): mesmo run_id → não arranca outro processo
    time.sleep(22)
    ok(len(local(o1["uuid"])) == 1, "oferta repetida com o mesmo run_id não duplica a execução")
    ok(o1["run_id"] not in S["dj_seen"][n:], "depois do job_ack a execução deixa de ser reportada")

    o2 = offer("djtest.slow", {"secs": 30}, requirements={"gpus": 1}, inputs=[{"kind": "s3", "ref": "dados/a"}])
    E.wait(lambda: djrep(o2["run_id"]).get("status") == "running" and (djrep(o2["run_id"]).get("progress") or {}).get("pct"), 30, "tarefa longa a correr com progresso")
    E.wait(lambda: (S["body"].get("busy") or {}).get("reserved", {}).get("gpus") == [0], 20, "GPU 0 reservada para a tarefa")
    ok((S["dj_bodies"][-1].get("djobs_cap") or {}).get("free_gpus") == [], "GPU ocupada: sem GPUs livres (tarefas só de CPU continuam a ser aceites)")
    S["down"] = True
    t_down = time.time()
    lj = lambda: json.load(open(os.path.join(E.inst, "jobs", djrep(o2["run_id"])["local_id"] + ".json")))
    p0 = (lj().get("progress") or {}).get("pct") or 0
    time.sleep(14)
    ok(lj().get("status") == "running" and ((lj().get("progress") or {}).get("pct") or 0) > p0, "PK inacessível há %ds: a tarefa continua a correr" % (time.time() - t_down))
    ok("as tarefas em curso continuam" in open(E.logp).read(), "o agente regista a falha e não pára a tarefa")
    S["down"] = False
    nb = len(S["dj_bodies"])
    E.wait(lambda: any((x.get("djobs_reconnect") or {}).get("offline_secs", 0) > 0 for x in S["dj_bodies"][nb:]), 40, "ao reconectar envia djobs_reconnect (reconciliação)")
    rb = [x for x in S["dj_bodies"][nb:] if x.get("djobs_reconnect")][0]
    ok(any(r["run_id"] == o2["run_id"] and r["status"] in ("running", "completed") for r in rb.get("djobs") or []), "e o estado da execução no mesmo heartbeat")
    ok(not any(x.get("djobs_reconnect") for x in S["dj_bodies"][-1:]) or len(S["dj_bodies"]) == nb + 1, "djobs_reconnect só até um heartbeat correr bem")
    E.wait(lambda: djrep(o2["run_id"]).get("status") == "completed", 40, "tarefa longa terminou depois da falha de rede")
    r2 = djrep(o2["run_id"]).get("result") or {}
    ok(r2.get("cuda") == "0" and r2.get("inputs") == [{"kind": "s3", "ref": "dados/a", "name": ""}] and r2.get("run_id") == o2["run_id"],
       "plugin recebeu CUDA_VISIBLE_DEVICES=0, entradas e run_id: %s" % {k: r2.get(k) for k in ("cuda", "inputs")})

    o3 = offer("djtest.slow", {"secs": 600}, recover_of=o2["run_id"])
    E.wait(lambda: djrep(o3["run_id"]).get("status") == "running", 30, "recuperação: nova execução a correr")
    ctxr = json.load(open(os.path.join(E.inst, "jobs", djrep(o3["run_id"])["local_id"] + ".json"))).get("djob", {}).get("resume") or {}
    ok(ctxr.get("run_id") == o2["run_id"] and ctxr.get("workdir") == r2.get("workdir") and os.path.exists(os.path.join(ctxr["workdir"], "checkpoint.txt")),
       "ctx.resume aponta para a pasta (checkpoints) da execução anterior")
    S["job_cancel"] = [{"uuid": o3["uuid"], "run_id": o3["run_id"]}]
    E.wait(lambda: djrep(o3["run_id"]).get("status") == "cancelled", 40, "job_cancel → processo parado e reportado cancelled")

    o4 = offer("djtest.slow", {"secs": 600})
    E.wait(lambda: djrep(o4["run_id"]).get("status") == "running", 30, "outra execução a correr")
    S["job_abort"] = [{"run_id": o4["run_id"], "reason": "execução substituída"}]
    E.wait(lambda: djrep(o4["run_id"]).get("status") == "cancelled", 40, "job_abort (execução substituída) → parada")
    ok("substituída" in (djrep(o4["run_id"]).get("error") or ""), "motivo do abort no relatório")

    o5 = offer("djtest.slow", {"secs": 600}, timeout=3)
    E.wait(lambda: djrep(o5["run_id"]).get("status") == "failed", 50, "timeout da tarefa imposto pelo agente")
    ok("tempo limite" in (djrep(o5["run_id"]).get("error") or ""), "motivo: tempo limite")
    o6 = offer("djtest.fail", {})
    E.wait(lambda: djrep(o6["run_id"]).get("status") == "failed", 30, "plugin com erro → failed")
    ok("RuntimeError" in (djrep(o6["run_id"]).get("log") or ""), "log com o erro do plugin")
    o7 = offer("nao.existe", {})
    E.wait(lambda: djrep(o7["run_id"]).get("status") == "rejected", 30, "tipo não instalado → rejected")
    o8 = offer("djtest.slow", {"secs": 600})
    E.wait(lambda: djrep(o8["run_id"]).get("status") == "running", 30, "execução para simular perda do processo")
    jj = json.load(open(os.path.join(E.inst, "jobs", djrep(o8["run_id"])["local_id"] + ".json")))
    for pid in (jj.get("monitor_pid"), jj.get("pid")):
        try:
            os.kill(pid, signal.SIGKILL)
        except (OSError, TypeError):
            pass
    E.wait(lambda: djrep(o8["run_id"]).get("status") == "interrupted", 40, "processo morto sem registar o fim → interrupted")
    # registos incrementais (PK com log_inc): pedaços por offsets, confirmação, reenvio sem duplicar
    S["log_inc"], S["drop_ack"] = True, 2
    o10 = offer("djtest.slow", {"secs": 12, "chatty": 80})
    E.wait(lambda: djrep(o10["run_id"]).get("status") == "completed", 60, "tarefa com muita saída concluída (log_inc)")
    lid = djrep(o10["run_id"])["local_id"]
    raw_out = open(os.path.join(E.inst, "jobs", lid + ".log"), encoding="utf-8").read()
    raw_err = open(os.path.join(E.inst, "jobs", lid + ".err"), encoding="utf-8").read()
    got_out = "".join(l for l in S["logs"].get((o10["run_id"], "out"), {}).get("text", "").splitlines(True) if not l.startswith("##pk-progress "))
    want_out = "".join(l for l in raw_out.splitlines(True) if not l.startswith("##pk-progress "))
    ok(len(raw_out) > 100000 and got_out == want_out, "stdout reconstruído pelos pedaços = ficheiro (%d KB, sem lacunas nem duplicados)" % (len(raw_out) // 1024))
    ok(S["logs"].get((o10["run_id"], "err"), {}).get("text") == raw_err and "aviso 10" in raw_err, "stderr separado e completo")
    ok("log" not in djrep(o10["run_id"]), "com log_inc não envia o fim completo em cada relatório")
    sent = S["log_sent"]
    ok(sent < 1.6 * len((raw_out + raw_err).encode()), "bytes enviados ≈ tamanho do registo (%d KB para %d KB; 2 acks perdidos)" % (sent // 1024, len((raw_out + raw_err).encode()) // 1024))

    # serviços: só os autorizados no servidor; o agente reinicia-se e os trabalhos continuam
    E.wait(lambda: S["services"] is not None, 30, "o agente reporta os serviços")
    sv = {x["id"]: x for x in S["services"] or []}
    ok(sv.get("agent", {}).get("allowed") and not sv.get("docker", {}).get("allowed"), "agente autorizado; docker não (agent.json sem allow_services)")
    S["svc_actions"] = [{"id": 1, "service": "docker"}, {"id": 2, "service": "rm -rf /"}]
    E.wait(lambda: 1 in S["svc_results"] and 2 in S["svc_results"], 30, "pedidos de serviço respondidos")
    ok(S["svc_results"][1]["status"] == "refused" and "não autorizado" in S["svc_results"][1]["detail"] and S["svc_results"][2]["status"] == "refused",
       "docker não autorizado e serviço desconhecido → recusados")
    o11 = offer("djtest.slow", {"secs": 60})
    E.wait(lambda: djrep(o11["run_id"]).get("status") == "running", 30, "trabalho a correr antes do reinício do agente")
    S["svc_actions"] = [{"id": 3, "service": "agent"}]
    E.wait(lambda: S["svc_results"].get(3, {}).get("status") == "done", 60, "reinício do agente pedido pelo PK → feito (agente novo reporta)")
    ok(djrep(o11["run_id"]).get("status") == "running", "o trabalho continua depois do reinício do agente")
    S["svc_actions"] = [{"id": 3, "service": "agent"}]   # resposta perdida: o mesmo pedido outra vez
    time.sleep(15)
    ok(open(E.logp).read().count("Reinício do agente pedido pelo PK") == 1, "pedido repetido não reinicia outra vez")
    S["job_cancel"] = [{"uuid": o11["uuid"], "run_id": o11["run_id"]}]
    E.wait(lambda: djrep(o11["run_id"]).get("status") == "cancelled", 40, "trabalho parado")
    S["log_inc"] = False

    S["maint"] = {"on": True, "note": "teste"}
    E.wait(lambda: S["body"].get("maintenance") is True, 30, "manutenção activada")
    o9 = offer("djtest.slow", {"secs": 1})
    E.wait(lambda: djrep(o9["run_id"]).get("status") == "rejected" and "manutenção" in djrep(o9["run_id"]).get("error", ""), 30, "em manutenção → recusa tarefas")
    S["maint"] = {"on": False, "note": ""}
    S["pkgs"] = {"imgtools": S["pkgs"]["imgtools"]}
    E.wait(lambda: not (S["body"].get("packages") or {}).get("djtest", {}).get("active"), 30, "pacote djtest retirado")

    S["pkgs"] = {"imgtools": mkpkg("1.0.1", tamper=True)}
    E.wait(lambda: ("pkgfailed", "1.0.1") in types(), 40, "pacote adulterado (sha256) rejeitado")
    ok((S["body"]["packages"]["imgtools"]["version"], S["body"]["packages"]["imgtools"]["active"]) == ("1.0.0", True), "continua activa a 1.0.0")
    S["pkgs"] = {"imgtools": mkpkg("1.0.2")}
    E.wait(lambda: S["body"]["packages"]["imgtools"]["version"] == "1.0.2", 40, "pacote 1.0.2 instalado")
    ok(sorted(os.listdir(os.path.join(E.inst, "packages", "imgtools"))) == ["1.0.0", "1.0.2", "current"], "guarda a versão actual e a anterior")
    S["pkgs"] = {}
    E.wait(lambda: not S["body"]["packages"]["imgtools"]["active"], 30, "pacote retirado no PK → desactivado")
    ok(S["body"].get("plugins") == [] and ("pkgremoved", "1.0.2") in types(), "plugin deixou de estar disponível")

    # trabalho em curso: adia; urgente instala sem o matar
    r = E.worker("run", "--name", "treino", "--kind", "train", "--", "sh", "-c", "echo ola-worker; sleep 600")
    jid = r.stdout.strip()
    time.sleep(1)
    lst = E.worker("list").stdout
    ok(jid in lst and "running" in lst, "worker: trabalho em curso (%s)" % jid)
    S["target"] = mkrel("2.90.6")
    E.wait(lambda: ("deferred", "2.90.6") in types(), 40, "actualização adiada com trabalho em curso")
    time.sleep(12)
    ok(E.state()["current"] != "2.90.6", "não instalou enquanto ocupado")
    S["target"]["urgent"] = True
    E.wait(lambda: S["release_sha"] == msha(S["target"]), 60, "urgente: instalada")
    job = json.load(open(os.path.join(E.inst, "jobs", jid + ".json")))
    ok(job["status"] == "running" and agent.pid_alive(job["pid"]), "o trabalho não foi interrompido pela actualização")
    ok("ola-worker" in E.worker("logs", jid).stdout, "worker logs")

    # reconstrução: releases/ apagada → o supervisor estável extrai os módulos embebidos
    ok(E.stop(), "supervisor pára com SIGTERM")
    ok(agent.pid_alive(job["pid"]), "o trabalho sobrevive à paragem do agente")
    shutil.rmtree(os.path.join(E.inst, "releases"))
    os.unlink(os.path.join(E.inst, "current"))
    n0 = len(S["history"])
    E.start()
    E.wait(lambda: any(h["type"] == "adopted" for h in S["history"][n0:]) and S["release_sha"] == msha(S["target"]), 60,
           "releases/ apagada: supervisor estável reconstrói e volta a receber a release assinada")
    E.worker("stop", jid)
    time.sleep(1.5)
    ok(json.load(open(os.path.join(E.inst, "jobs", jid + ".json")))["status"] == "failed", "worker stop → estado final registado")
    print("histórico A:", types())
    ok(E.stop(), "supervisor pára com SIGTERM")

    # ════════ Fase B: agente 2.0.0 instalado → 2.1 modular ════════
    reset()
    E = Env("homeB")
    open(E.stable, "w").write(fill_v(open(os.path.join(V20, "pk_aiimage_agent.py")).read()))
    shutil.copy(os.path.join(V20, "pk_aiimage_worker.py"), os.path.join(E.inst, "pk_aiimage_worker.py"))
    E.start()
    E.wait(lambda: ("adopted", "2.0.0") in types(), 30, "agente 2.0.0 (monolítico) a correr")
    ok("features" not in S["body"], "2.0.0 não anuncia features (o PK não lhe envia pacotes)")
    S["target"] = base
    E.wait(lambda: S["release_sha"] == msha(base), 90, "2.0.0 instalou a 2.1 modular pelo seu próprio mecanismo")
    ok(("installed", agent.VERSION) in types() and ("healthy", agent.VERSION) in types(), "histórico B: installed + healthy")
    E.wait(lambda: 'VERSION = "%s"' % agent.VERSION in open(E.stable).read() and "packages" in S["body"].get("features", []), 30,
           "supervisor estável passou a ser o bootstrap 2.1 (com módulos embebidos)")
    print("histórico B:", types())
    ok(E.stop(), "supervisor pára com SIGTERM")
finally:
    if E:
        E.stop()
    subprocess.run(["pkill", "-f", T])
    shutil.rmtree(T, ignore_errors=True)

print("\n%d falha(s)" % len(FAILS))
sys.exit(1 if FAILS else 0)
