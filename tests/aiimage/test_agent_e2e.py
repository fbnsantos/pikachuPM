#!/usr/bin/env python3
"""
Integração do agente AI Image (sem MySQL): processos reais do agente (supervisor + filho + worker) contra um
PK simulado que implementa o contrato de AIIMAGE_ARCHITECTURE.md. Manifestos e assinaturas são gerados pelo
código PHP real (tests/aiimage/sign_helper.php → api/aiimage.php: ai_build_manifest/ai_sign).

Requisitos: Linux (ou WSL), python3 ≥ 3.6, php-cli com sodium, git não é preciso.
Uso:  python3 tests/aiimage/test_agent_e2e.py        (≈ 3–4 min; código de saída 0 = tudo ok)

Cobre: assinatura PHP→Python (vários textos, adulteração), migração 1.0→2.x mantendo o token, release assinada
instalada e confirmada, manifesto adulterado, manifesto assinado mas mal formado (agente não cai), actualização,
promoção do supervisor, rollback automático, não repetir versão falhada, "tentar de novo" (clear_failed),
adiamento com trabalho em curso, urgente sem matar o trabalho, worker (run/list/logs/stop), paragem com SIGTERM.
"""
import base64, hashlib, http.server, importlib.util, json, os, shutil, signal, subprocess, sys, tempfile, threading, time

sys.dont_write_bytecode = True   # não deixar __pycache__ em assets/
HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, "..", ".."))
API = os.path.join(REPO, "api", "aiimage.php")
ASSETS = os.path.join(REPO, "assets", "aiimage")
V1 = os.path.join(HERE, "fixtures", "pk_aiimage_agent_v1.py")
FILES = ("pk_aiimage_agent.py", "pk_aiimage_worker.py")
FAILS = []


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

# módulo do agente (para usar a verificação Ed25519 dele)
spec = importlib.util.spec_from_file_location("agent", os.path.join(ASSETS, "pk_aiimage_agent.py"))
agent = importlib.util.module_from_spec(spec)
spec.loader.exec_module(agent)


def sign_raw(text):
    return json.loads(php(HERE + "/sign_helper.php", API, "raw", stdin=text))


def mkrel(ver, patch=None):
    d = os.path.join(T, "src-" + ver)
    os.makedirs(d)
    for n in FILES:
        c = open(os.path.join(ASSETS, n)).read()
        if n == "pk_aiimage_agent.py":
            c = c.replace('VERSION = "%s"' % agent.VERSION, 'VERSION = "%s"' % ver, 1)
            if patch:
                c = patch(c)
        open(os.path.join(d, n), "w").write(c)
    j = json.loads(php(HERE + "/sign_helper.php", API, "release", d))
    j["files"] = {n: open(os.path.join(d, n), "rb").read() for n in FILES}
    j["urgent"] = False
    return j


# ── 1. assinatura PHP (sodium) → verificação Python (RFC 8032) ──
r = sign_raw('{"version":"9.9.9","texto":"olá ✓"}')
pub, sig = base64.b64decode(r["pubkey"]), base64.b64decode(r["signature"])
ok(agent.ed25519_verify(pub, r["manifest"].encode(), sig), "assinatura do PHP verifica no agente")
ok(not agent.ed25519_verify(pub, r["manifest"].encode() + b" ", sig), "texto alterado → assinatura rejeitada")
ok(not agent.ed25519_verify(pub, r["manifest"].encode(), sig[:-1] + bytes([sig[-1] ^ 1])), "assinatura alterada → rejeitada")
ok(subprocess.run([sys.executable, os.path.join(ASSETS, "pk_aiimage_agent.py"), "--selftest"], stdout=subprocess.PIPE).returncode == 0, "--selftest")

# ── PK simulado (contrato de agent_poll / agent_release_file / agent_update) ──
S = {"target": None, "failed": None, "history": [], "proto": None, "release_sha": None, "clear": None}
PUB = None


def fill(code):
    return (code.replace("__PK_API_URL__", URL).replace("__PK_PAIR_CODE__", "").replace("__PK_DEVICE__", "lab")
            .replace("__PK_RUN_AS__", "").replace("__PK_PUBKEY__", PUB))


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
        t = S["target"]
        if act == "agent_release_file":
            if t and b.get("version") == t["version"] and b.get("name") in t["files"]:
                return self.send(200, t["files"][b["name"]], True)
            return self.send(404, {"error": "não encontrado"})
        if act == "agent_update":
            return self.send(200, fill(t["files"]["pk_aiimage_agent.py"].decode()).encode(), True)
        proto, rel = b.get("proto", 1), b.get("release") or {}
        S["proto"], S["release_sha"], S["rel"] = proto, rel.get("current_sha"), rel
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
        if S["clear"]:
            res["clear_failed"], S["clear"] = S["clear"], None
        if t and t["version"] != S["failed"]:
            msha = hashlib.sha256(t["manifest"].encode()).hexdigest()
            if proto >= 2:
                if msha != rel.get("current_sha") and rel.get("pending") != t["version"]:
                    res["release"] = {k: t[k] for k in ("version", "manifest", "signature", "urgent")}
            elif b.get("version") != t["version"]:
                res["update"] = {"version": t["version"], "sha256": hashlib.sha256(fill(t["files"]["pk_aiimage_agent.py"].decode()).encode()).hexdigest()}
        self.send(200, res)


srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), H)
URL = "http://127.0.0.1:%d/api/aiimage.php" % srv.server_address[1]
threading.Thread(target=srv.serve_forever, daemon=True).start()

home = os.path.join(T, "home")
cfgd = os.path.join(home, ".config", "pk-aiimage")
inst = os.path.join(home, ".local", "share", "pk-aiimage")
os.makedirs(cfgd)
os.makedirs(inst)
env = dict(os.environ, HOME=home, PK_AIIMAGE_CONFIG_DIR=cfgd, PK_AIIMAGE_INSTALL_DIR=inst)
base = mkrel(agent.VERSION)
PUB = base["pubkey"]
json.dump({"api_url": URL, "token": "pka_x", "server_id": 1, "name": "lab"}, open(os.path.join(cfgd, "agent.json"), "w"))
stable = os.path.join(inst, "pk_aiimage_agent.py")
open(stable, "w").write(open(V1).read().replace("__PK_API_URL__", URL).replace("__PK_PAIR_CODE__", "")
                        .replace("__PK_DEVICE__", "lab").replace("__PK_RUN_AS__", "").replace("__PK_TEMPLATE_SHA__", "a" * 64))
logp = os.path.join(T, "agent.log")
proc = subprocess.Popen([sys.executable, stable, "--run"], env=env, stdout=open(logp, "w"), stderr=subprocess.STDOUT)
types = lambda: [(h["type"], h["version"]) for h in S["history"]]
msha = lambda r: hashlib.sha256(r["manifest"].encode()).hexdigest()
state = lambda: json.load(open(os.path.join(cfgd, "state.json")))


def wait(cond, secs, msg):
    t0 = time.time()
    while time.time() - t0 < secs:
        if cond():
            return ok(True, msg + " (%ds)" % (time.time() - t0))
        if proc.poll() is not None:
            break
        time.sleep(0.5)
    ok(False, msg)
    print(open(logp).read()[-3000:])
    return False


def worker(*a):
    return subprocess.run([sys.executable, os.path.join(inst, "current", "pk_aiimage_worker.py")] + list(a), env=env,
                          stdout=subprocess.PIPE, stderr=subprocess.STDOUT, universal_newlines=True)


try:
    S["target"] = base
    wait(lambda: S["proto"] == 2, 40, "agente 1.0 migrou para 2.x pelo canal antigo (mesmo token)")
    wait(lambda: S["release_sha"] == msha(base), 60, "release assinada instalada e confirmada")
    ok(("adopted", agent.VERSION) in types() and ("healthy", agent.VERSION) in types(), "histórico: adopted + healthy")
    ok(json.load(open(os.path.join(cfgd, "agent.json"))).get("release_pubkey") == PUB, "chave pública fixada no agent.json")
    ok(os.path.exists(os.path.join(inst, "current", "pk_aiimage_worker.py")), "current → release com worker")

    tam = mkrel("2.90.1")
    tam = dict(tam, manifest=tam["manifest"].replace('"schema":1', '"schema":2'))
    S["target"] = tam
    wait(lambda: ("failed", "2.90.1") in types(), 40, "manifesto adulterado rejeitado")

    m = json.loads(mkrel("2.90.2")["manifest"])
    for f in m["files"]:
        f.pop("size")
    bad = sign_raw(json.dumps(m))
    S["target"] = {"version": "2.90.2", "manifest": bad["manifest"], "signature": bad["signature"], "urgent": False, "files": {}}
    wait(lambda: ("failed", "2.90.2") in types(), 40, "manifesto assinado mas mal formado → rejeitado")
    ok(proc.poll() is None and state()["current"] == agent.VERSION and not state().get("crashes"), "agente não caiu nem fez rollback")

    good = mkrel("2.90.3")
    S["target"] = good
    wait(lambda: S["release_sha"] == msha(good), 60, "2.90.3 instalada e saudável")
    ok('VERSION = "2.90.3"' in open(stable).read(), "supervisor estável promovido")

    broken = mkrel("2.90.4", lambda c: c.replace('        log("Agente v%s ligado a %s" % (VERSION, self.api.url))', "        raise SystemExit(9)"))
    S["target"] = broken
    wait(lambda: ("rollback", "2.90.3") in types(), 90, "2.90.4 não arranca → rollback para 2.90.3")
    ok(state()["current"] == "2.90.3" and "2.90.4" in state()["failed"], "2.90.4 marcada falhada no agente")
    S["failed"] = None   # o PK deixa de a bloquear, mas o agente ainda a tem como falhada
    time.sleep(12)
    ok(state()["current"] == "2.90.3" and state()["pending"] is None, "não repete a versão falhada")
    S["target"] = mkrel("2.90.5")
    S["clear"] = "2.90.4"
    wait(lambda: "2.90.4" not in state()["failed"], 30, "clear_failed (Tentar de novo) limpa a falha no agente")

    os.makedirs(os.path.join(inst, "jobs"), exist_ok=True)
    r = worker("run", "--name", "treino", "--kind", "train", "--", "sh", "-c", "echo ola-worker; sleep 600")
    jid = r.stdout.strip()
    time.sleep(1)
    lst = worker("list").stdout
    ok(jid in lst and "running" in lst, "worker: trabalho em curso (%s)" % jid)
    S["target"] = mkrel("2.90.6")
    wait(lambda: ("deferred", "2.90.6") in types(), 40, "actualização adiada com trabalho em curso")
    time.sleep(12)
    ok(state()["current"] != "2.90.6", "não instalou enquanto ocupado")
    S["target"]["urgent"] = True
    wait(lambda: S["release_sha"] == msha(S["target"]), 60, "urgente: instalada")
    job = json.load(open(os.path.join(inst, "jobs", jid + ".json")))
    ok(job["status"] == "running" and agent.pid_alive(job["pid"]), "o trabalho não foi interrompido pela actualização")
    ok("ola-worker" in worker("logs", jid).stdout, "worker logs")
    worker("stop", jid)
    time.sleep(1.5)
    ok(json.load(open(os.path.join(inst, "jobs", jid + ".json")))["status"] == "failed", "worker stop → estado final registado")
    print("histórico:", types())
finally:
    proc.send_signal(signal.SIGTERM)
    try:
        proc.wait(20)
        ok(True, "supervisor pára com SIGTERM")
    except subprocess.TimeoutExpired:
        proc.kill()
        ok(False, "supervisor pára com SIGTERM")
    subprocess.run(["pkill", "-f", inst])
    shutil.rmtree(T, ignore_errors=True)

print("\n%d falha(s)" % len(FAILS))
sys.exit(1 if FAILS else 0)
