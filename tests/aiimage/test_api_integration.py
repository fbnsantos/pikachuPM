#!/usr/bin/env python3
"""
Integração da API real (api/aiimage.php) com MySQL/MariaDB + um agente real instalado pelo instalador da API.

NÃO usa a BD do PK: copia a API e os ficheiros do agente para uma pasta temporária com um config.php próprio,
apaga e recria as tabelas aiimg_* da BD de teste e serve com `php -S 127.0.0.1:<porta>`.

Requisitos: Linux/WSL, python3, php-cli com pdo_mysql + sodium, uma BD MySQL/MariaDB vazia de teste.
  export PK_TEST_DB_NAME=pk_test_aiimage        # tem de conter "test" (as tabelas aiimg_* são apagadas)
  export PK_TEST_DB_HOST=127.0.0.1 PK_TEST_DB_USER=… PK_TEST_DB_PASS=…
  python3 tests/aiimage/test_api_integration.py   (código de saída 0 = tudo ok)
"""
import base64, hashlib, http.cookiejar, importlib.util, json, os, shutil, signal, socket, subprocess, sys, tempfile, time
import urllib.error, urllib.parse, urllib.request

sys.dont_write_bytecode = True   # não deixar __pycache__ em assets/
HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, "..", ".."))
FAILS = []
DB = {k: os.environ.get("PK_TEST_DB_" + k.upper(), d) for k, d in (("host", "127.0.0.1"), ("name", ""), ("user", "root"), ("pass", ""))}


def ok(cond, msg):
    print(("OK   " if cond else "FAIL ") + msg, flush=True)
    if not cond:
        FAILS.append(msg)
    return cond


def skip(msg):
    print("SALTADO: " + msg)
    sys.exit(77)


if "test" not in DB["name"]:
    skip("define PK_TEST_DB_NAME (tem de conter 'test'; as tabelas aiimg_* dessa BD são apagadas).")
mods = subprocess.run(["php", "-m"], stdout=subprocess.PIPE, universal_newlines=True).stdout.lower()
if "pdo_mysql" not in mods or "sodium" not in mods:
    skip("o php-cli precisa de pdo_mysql e sodium.")

spec = importlib.util.spec_from_file_location("agent", os.path.join(REPO, "assets", "aiimage", "pk_aiimage_agent.py"))
agent = importlib.util.module_from_spec(spec)
spec.loader.exec_module(agent)

# ── webroot temporário ──
W = tempfile.mkdtemp(prefix="aiimg-api-")
os.makedirs(os.path.join(W, "api"))
os.makedirs(os.path.join(W, "assets", "aiimage"))
shutil.copy(os.path.join(REPO, "api", "aiimage.php"), os.path.join(W, "api"))
for n in ("pk_aiimage_agent.py", "pk_aiimage_worker.py"):
    shutil.copy(os.path.join(REPO, "assets", "aiimage", n), os.path.join(W, "assets", "aiimage"))
SK = subprocess.check_output(["php", "-r", "echo base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));"]).decode()
q = lambda v: "'" + v.replace("\\", "\\\\").replace("'", "\\'") + "'"
open(os.path.join(W, "config.php"), "w").write("<?php\n$db_host=%s; $db_name=%s; $db_user=%s; $db_pass=%s;\ndefine('PK_AIIMAGE_SIGNING_KEY', %s);\n"
                                               % (q(DB["host"]), q(DB["name"]), q(DB["user"]), q(DB["pass"]), q(SK)))
open(os.path.join(W, "api", "_test_login.php"), "w").write("<?php session_start(); $_SESSION['user_id'] = (int)$_GET['uid']; echo 'ok';\n")
open(os.path.join(W, "setup.php"), "w").write("""<?php
require __DIR__ . '/config.php';
$pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach (['aiimg_servers','aiimg_releases','aiimg_release_files','aiimg_history','aiimg_settings','admin_users','user_tokens'] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
$pdo->exec("CREATE TABLE admin_users (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL)");
$pdo->exec("INSERT INTO admin_users (user_id) VALUES (1)");
$pdo->exec("CREATE TABLE user_tokens (user_id INT PRIMARY KEY, username VARCHAR(50))");
$pdo->exec("INSERT INTO user_tokens VALUES (1,'admin'),(2,'ana')");
echo "ok";
""")
ok(subprocess.check_output(["php", os.path.join(W, "setup.php")]).decode() == "ok", "BD de teste preparada")

sock = socket.socket()
sock.bind(("127.0.0.1", 0))
PORT = sock.getsockname()[1]
sock.close()
srv = subprocess.Popen(["php", "-S", "127.0.0.1:%d" % PORT, "-t", W], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                       env=dict(os.environ, PHP_CLI_SERVER_WORKERS="4"))
BASE = "http://127.0.0.1:%d/api/" % PORT
API = BASE + "aiimage.php"
for _ in range(50):
    try:
        urllib.request.urlopen(BASE + "_test_login.php?uid=0", timeout=1)
        break
    except Exception:
        time.sleep(0.1)


def call(opener, action, body=None, params=None, header=True, headers=None):
    url = API + "?" + urllib.parse.urlencode(dict({"action": action}, **(params or {})))
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(url, data=data, method="POST" if data is not None else "GET")
    req.add_header("Content-Type", "application/json")
    if header and data is not None:
        req.add_header("X-PK-AIImage", "1")
    for k, v in (headers or {}).items():
        req.add_header(k, v)
    try:
        with opener.open(req, timeout=30) as r:
            raw, code, hdr = r.read(), r.status, r.headers
    except urllib.error.HTTPError as e:
        raw, code, hdr = e.read(), e.code, e.headers
    try:
        return code, json.loads(raw.decode()), hdr
    except ValueError:
        return code, raw, hdr


def web(uid):
    o = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    o.open(BASE + "_test_login.php?uid=%d" % uid).read()
    return o


ANON = urllib.request.build_opener()


def ag(token, action, body):
    return call(ANON, action, body, header=False, headers={"Authorization": "Bearer " + token, "X-PK-Agent-Token": token})


def srv_of(o, sid):
    return next(s for s in call(o, "list")[1]["servers"] if s["id"] == sid)


proc = None
try:
    admin, ana = web(1), web(2)
    ok(call(ANON, "list")[0] == 401, "web sem sessão → 401")
    ok(call(admin, "create", {"name": "x"}, header=False)[0] == 403, "POST sem X-PK-AIImage → 403")
    c, j, _ = call(admin, "create", {"name": "GPU lab", "notes": "n"})
    ok(c == 200 and j["server"]["installer_url"], "criar servidor (instalador gerado)")
    s1 = j["server"]
    code = urllib.parse.parse_qs(urllib.parse.urlparse(s1["installer_url"]).query)["code"][0]
    c, inst, _ = call(ANON, "installer", params={"code": code})
    lst = call(admin, "list")[1]
    ok(c == 200 and isinstance(inst, bytes) and ('PAIR_CODE = "%s"' % code).encode() in inst and b"__PK_PUBKEY__" not in inst,
       "instalador com código, URL e chave pública preenchidos")
    ok(call(ANON, "installer", params={"code": "errado"})[0] == 404, "instalador com código errado → 404")
    ok(call(ANON, "pair", {"code": "errado"}, header=False)[0] == 404, "pair com código errado → 404")
    c, p, _ = call(ANON, "pair", {"code": code, "hostname": "gpu01", "os": "Linux", "user": "ai", "version": "2.0.0", "proto": 2}, header=False)
    ok(c == 200 and p["token"].startswith("pka_") and p["release_pubkey"], "pair → token pka_ + chave pública")
    TOK, PUB = p["token"], p["release_pubkey"]
    ok(call(ANON, "pair", {"code": code}, header=False)[0] == 404, "pair_code é de uso único")

    evil = {"cpu_pct": "99<script>", "load": [1, 2, 3, 4], "cores": 8, "mem": {"total": 100, "available": 40},
            "gpus": [{"name": "<img src=x onerror=alert(1)>", "util": "50", "mem_used": 1, "mem_total": 2, "temp": 60}], "python": "3.12<b>"}
    beat = {"proto": 2, "version": "2.0.0", "hostname": "gpu01", "metrics": evil,
            "busy": {"busy": False, "jobs": 0, "gpu_procs": 0},
            "jobs": [{"id": "j1", "name": "<b>x</b>", "kind": "train", "status": "running", "pid": 5, "started": 1, "exit_code": "\"><script>"}],
            "release": {"current": "2.0.0", "current_sha": None, "failed": []}, "events": []}
    c, r, _ = ag(TOK, "agent_poll", beat)
    ok(c == 200 and r["interval"] == 30 and "release" not in r, "heartbeat sem release aprovada → sem oferta")
    s = srv_of(admin, s1["id"])
    g = s["metrics"]["gpus"][0]
    ok(s["online"] and "<" not in g["name"] and s["metrics"]["cpu_pct"] is None and s["metrics"]["python"] is None
       and len(s["metrics"]["load"]) == 3, "métricas normalizadas (sem HTML, só números/versões)")
    ok("<" not in s["runtime"]["jobs"][0]["name"] and s["runtime"]["jobs"][0]["exit_code"] is None, "trabalhos normalizados")
    ok(s["target_why"] == "sem release aprovada", "alvo: sem release aprovada")

    ok(call(ana, "release_create", {"notes": "x"})[0] == 403, "não-admin não cria releases")
    c, j, _ = call(admin, "release_create", {"notes": "primeira"})
    ok(c == 200 and j["version"] == agent.VERSION, "criar release v%s" % agent.VERSION)
    RID, V = j["id"], j["version"]
    ok(call(admin, "release_create", {})[0] == 409, "versão repetida → 409")
    ok("release" not in ag(TOK, "agent_poll", beat)[1], "rascunho não é oferecido")

    ok(call(admin, "release_test", {"id": RID, "server_id": s1["id"]})[0] == 200, "release em teste no servidor 1")
    r = ag(TOK, "agent_poll", beat)[1]
    off = r.get("release")
    ok(off and off["version"] == V, "canário recebe a oferta")
    ok(agent.ed25519_verify(base64.b64decode(PUB), off["manifest"].encode(), base64.b64decode(off["signature"])), "assinatura da API verifica no agente")
    MSHA = hashlib.sha256(off["manifest"].encode()).hexdigest()
    man = json.loads(off["manifest"])
    for f in man["files"]:
        c, data, _ = ag(TOK, "agent_release_file", {"version": V, "name": f["name"]})
        ok(c == 200 and hashlib.sha256(data).hexdigest() == f["sha256"] and len(data) == f["size"], "ficheiro %s confere com o manifesto" % f["name"])
    ok(ag(TOK, "agent_release_file", {"version": V, "name": "../config.php"})[0] == 404, "agent_release_file só serve ficheiros da release")
    ok(agent.verify_offer(off, PUB)[1] == MSHA, "verify_offer do agente aceita a oferta da API")

    ev = {"id": "a1b2c3d4e5f60708", "at": int(time.time()), "type": "healthy", "version": V, "from": "1.0", "detail": "ok"}
    r = ag(TOK, "agent_poll", dict(beat, events=[ev], release={"current": V, "current_sha": MSHA}))[1]
    ok(ev["id"] in r["ack_events"] and "release" not in r, "evento confirmado (ack) e actualizado → sem oferta")
    rel = next(x for x in call(admin, "list")[1]["releases"] if x["id"] == RID)
    ok(rel["test_ok"] is True, "teste do canário ok")
    n1 = len(call(admin, "history", params={"id": s1["id"]})[1]["history"])
    ag(TOK, "agent_poll", dict(beat, events=[ev], release={"current": V, "current_sha": MSHA}))
    ok(len(call(ana, "history", params={"id": s1["id"]})[1]["history"]) == n1, "evento reenviado não duplica (e outro utilizador lê o histórico)")

    ok(call(admin, "release_approve", {"id": RID})[0] == 200, "aprovar (teste ok)")
    fev = {"id": "b1b2c3d4e5f60708", "at": int(time.time()), "type": "failed", "version": V, "from": "2.0.0", "detail": "x"}
    ag(TOK, "agent_poll", dict(beat, events=[fev]))
    ok(srv_of(admin, s1["id"])["failed_version"] == V and "release" not in ag(TOK, "agent_poll", beat)[1], "versão falhada não é oferecida")
    call(admin, "retry_update", {"id": s1["id"]})
    r = ag(TOK, "agent_poll", beat)[1]
    ok(r.get("clear_failed") == V and r.get("release"), "Tentar de novo → clear_failed + nova oferta")
    call(admin, "set_paused", {"paused": True})
    ok("release" not in ag(TOK, "agent_poll", beat)[1] and "global" in srv_of(admin, s1["id"])["target_why"], "pausa global")
    call(admin, "set_paused", {"paused": False})
    call(admin, "server_pause", {"id": s1["id"], "paused": True})
    ok("release" not in ag(TOK, "agent_poll", beat)[1], "pausa por servidor")
    call(admin, "server_pause", {"id": s1["id"], "paused": False})
    ok("release" in ag(TOK, "agent_poll", beat)[1], "retomar → oferta de novo")

    # agente 1.0 (sem proto): migração pelo canal antigo
    s2 = call(admin, "create", {"name": "Jetson"})[1]["server"]
    code2 = urllib.parse.parse_qs(urllib.parse.urlparse(s2["installer_url"]).query)["code"][0]
    TOK2 = call(ANON, "pair", {"code": code2, "hostname": "jet", "version": "1.0"}, header=False)[1]["token"]
    r = ag(TOK2, "agent_poll", {"version": "1.0", "template_sha": "a" * 64, "metrics": {}})[1]
    ok(r.get("update", {}).get("version") == V, "agente 1.0 recebe update pelo canal antigo")
    c, script, hdr = ag(TOK2, "agent_update", {})
    ok(c == 200 and hashlib.sha256(script).hexdigest() == r["update"]["sha256"] == hdr["X-PK-Agent-Sha256"] and PUB.encode() in script,
       "agent_update: sha256 confere e traz a chave pública")
    ag(TOK2, "agent_poll", {"version": "1.0", "update_error": "teste"})
    ok(srv_of(admin, s2["id"])["failed_version"] == V, "update_error do 1.0 → versão marcada falhada")

    # permissões
    ok(call(ana, "delete", {"id": s1["id"]})[0] == 403, "não-dono não-admin não apaga")
    ok(call(ana, "release_approve", {"id": RID, "force": True})[0] == 403, "não-admin não aprova")
    ok("pk_cpu" in call(admin, "pk_cpu")[1], "pk_cpu")

    # agente real instalado pelo instalador da API
    s3 = call(admin, "create", {"name": "real"})[1]["server"]
    home = os.path.join(W, "home")
    os.makedirs(home)
    instp = os.path.join(home, "pk_aiimage_agent.py")
    urllib.request.urlretrieve(s3["installer_url"], instp)
    env = dict(os.environ, HOME=home)
    logp = os.path.join(W, "agent.log")
    proc = subprocess.Popen([sys.executable, instp], env=env, stdout=open(logp, "w"), stderr=subprocess.STDOUT)
    t0 = time.time()
    while time.time() - t0 < 90:
        st = srv_of(admin, s3["id"])
        if st.get("up_to_date") and st.get("signed"):
            break
        time.sleep(1)
    ok(st.get("up_to_date") and st.get("signed"), "agente real: emparelhou, recebeu a release assinada e confirmou (%ds)" % (time.time() - t0))
    h = [e["type"] for e in call(admin, "history", params={"id": s3["id"]})[1]["history"]]
    ok("paired" in h and "healthy" in h and "installed" in h, "histórico do agente real: %s" % h)
    if FAILS:
        print(open(logp).read()[-2000:])

    call(admin, "revoke", {"id": s1["id"]})
    ok(ag(TOK, "agent_poll", beat)[0] == 401, "token revogado → 401")
    call(admin, "release_retire", {"id": RID})
    ok(srv_of(admin, s2["id"])["target_version"] is None, "release retirada deixa de ser alvo")
finally:
    if proc:
        proc.send_signal(signal.SIGTERM)
        try:
            proc.wait(20)
        except subprocess.TimeoutExpired:
            proc.kill()
    srv.terminate()
    shutil.rmtree(W, ignore_errors=True)

print("\n%d falha(s)" % len(FAILS))
sys.exit(1 if FAILS else 0)
