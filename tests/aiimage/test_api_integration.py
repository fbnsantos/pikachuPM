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

sys.path.insert(0, os.path.join(REPO, "assets", "aiimage"))
import pk_aiimage_agent as agent   # noqa: E402
import pkagent_updates as upd      # noqa: E402

# ── webroot temporário ──
W = tempfile.mkdtemp(prefix="aiimg-api-")
os.makedirs(os.path.join(W, "api"))
os.makedirs(os.path.join(W, "assets", "aiimage"))
shutil.copy(os.path.join(REPO, "api", "aiimage.php"), os.path.join(W, "api"))
for n in os.listdir(os.path.join(REPO, "assets", "aiimage")):
    if n.endswith(".py"):
        shutil.copy2(os.path.join(REPO, "assets", "aiimage", n), os.path.join(W, "assets", "aiimage"))   # copy2: mantém a data (verificação "não está a ser editado")
shutil.copytree(os.path.join(REPO, "assets", "aiimage", "packages"), os.path.join(W, "assets", "aiimage", "packages"))
shutil.copytree(os.path.join(REPO, "assets", "aiimage", "recipes"), os.path.join(W, "assets", "aiimage", "recipes"))
SK = subprocess.check_output(["php", "-r", "echo base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));"]).decode()
q = lambda v: "'" + v.replace("\\", "\\\\").replace("'", "\\'") + "'"
open(os.path.join(W, "config.php"), "w").write("<?php\n$db_host=%s; $db_name=%s; $db_user=%s; $db_pass=%s;\ndefine('PK_AIIMAGE_SIGNING_KEY', %s);\n"
                                               % (q(DB["host"]), q(DB["name"]), q(DB["user"]), q(DB["pass"]), q(SK)))
open(os.path.join(W, "api", "_test_login.php"), "w").write("<?php session_start(); $_SESSION['user_id'] = (int)$_GET['uid']; echo 'ok';\n")
open(os.path.join(W, "setup.php"), "w").write("""<?php
require __DIR__ . '/config.php';
$pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach (['aiimg_servers','aiimg_releases','aiimg_release_files','aiimg_history','aiimg_settings','aiimg_packages','aiimg_package_files','aiimg_recipes','aiimg_installs','aiimg_jobs','aiimg_job_runs','admin_users','user_tokens'] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
$pdo->exec("CREATE TABLE admin_users (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL)");
$pdo->exec("INSERT INTO admin_users (user_id) VALUES (1)");
$pdo->exec("CREATE TABLE user_tokens (user_id INT PRIMARY KEY, username VARCHAR(50))");
$pdo->exec("INSERT INTO user_tokens VALUES (1,'admin'),(2,'ana')");
echo "ok";
""")
ok(subprocess.check_output(["php", os.path.join(W, "setup.php")]).decode() == "ok", "BD de teste preparada")
open(os.path.join(W, "sql.php"), "w").write("""<?php
require __DIR__ . '/config.php';
$pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
echo $pdo->exec($argv[1]);
""")
sql = lambda q: subprocess.check_output(["php", os.path.join(W, "sql.php"), q]).decode()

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
    bm = __import__("re").search(rb'^BUNDLE = "([^"]*)"', inst, __import__("re").M)
    mods = sorted(json.loads(base64.b64decode(bm.group(1)))) if bm else []
    ok("pkagent_comm.py" in mods and "pk_aiimage_worker.py" in mods and "pk_aiimage_agent.py" not in mods,
       "instalador traz os módulos embebidos (%d)" % len(mods))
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
    WA = os.path.join(W, "assets", "aiimage")
    old = lambda f: os.utime(f, (time.time() - 60, time.time() - 60))
    for n in os.listdir(WA):
        if n.endswith(".py"):
            old(os.path.join(WA, n))
    os.utime(os.path.join(WA, "pkagent_comm.py"))   # "acabado de gravar"
    c, j, _ = call(admin, "release_create", {"notes": "a meio"})
    ok(c == 422 and any(k["check"] == "stable" and not k["ok"] for k in j.get("checks", [])), "ficheiro em edição → release recusada (422)")
    c, t, _ = call(ANON, "installer", params={"code": code})
    ok(c == 503, "sem release aprovada e ficheiros em edição → instalador recusado (503)")
    old(os.path.join(WA, "pkagent_comm.py"))
    keep = open(os.path.join(WA, "pkagent_tasks.py"), "rb").read()
    open(os.path.join(WA, "pkagent_tasks.py"), "wb").write(keep + b"def partido(:\n")
    old(os.path.join(WA, "pkagent_tasks.py"))
    c, j, _ = call(admin, "release_create", {"notes": "partida"})
    ok(c == 422 and [k["check"] for k in j["checks"] if not k["ok"]] in (["selftest"], ["text"]), "módulo com erro de sintaxe → release recusada")
    open(os.path.join(WA, "pkagent_tasks.py"), "wb").write(keep)
    old(os.path.join(WA, "pkagent_tasks.py"))
    ok(not [r for r in call(admin, "list")[1]["releases"]], "nenhuma release ficou criada pelas tentativas recusadas")
    c, j, _ = call(admin, "release_create", {"notes": "primeira"})
    ok(c == 200 and j["version"] == agent.VERSION and all(k["ok"] for k in j["checks"]), "criar release v%s (verificações: %s)"
       % (agent.VERSION, ", ".join(k["check"] for k in j.get("checks", []))))
    RID, V = j["id"], j["version"]
    ok(call(admin, "release_create", {})[0] == 409, "versão repetida → 409")
    ok("release" not in ag(TOK, "agent_poll", beat)[1], "rascunho não é oferecido")

    ok(call(admin, "release_test", {"id": RID, "server_id": s1["id"]})[0] == 200, "release em teste no servidor 1")
    r = ag(TOK, "agent_poll", beat)[1]
    off = r.get("release")
    ok(off and off["version"] == V, "canário recebe a oferta")
    ok(upd.ed25519_verify(base64.b64decode(PUB), off["manifest"].encode(), base64.b64decode(off["signature"])), "assinatura da API verifica no agente")
    MSHA = hashlib.sha256(off["manifest"].encode()).hexdigest()
    man = json.loads(off["manifest"])
    for f in man["files"]:
        c, data, _ = ag(TOK, "agent_release_file", {"version": V, "name": f["name"]})
        ok(c == 200 and hashlib.sha256(data).hexdigest() == f["sha256"] and len(data) == f["size"], "ficheiro %s confere com o manifesto" % f["name"])
    ok(ag(TOK, "agent_release_file", {"version": V, "name": "../config.php"})[0] == 404, "agent_release_file só serve ficheiros da release")
    ok(upd.verify_offer(off, PUB)[1] == MSHA, "verify_offer do agente aceita a oferta da API")

    ev = {"id": "a1b2c3d4e5f60708", "at": int(time.time()), "type": "healthy", "version": V, "from": "1.0", "detail": "ok"}
    r = ag(TOK, "agent_poll", dict(beat, events=[ev], release={"current": V, "current_sha": MSHA}))[1]
    ok(ev["id"] in r["ack_events"] and "release" not in r, "evento confirmado (ack) e actualizado → sem oferta")
    rel = next(x for x in call(admin, "list")[1]["releases"] if x["id"] == RID)
    ok(rel["test_ok"] is True, "teste do canário ok")
    n1 = len(call(admin, "history", params={"id": s1["id"]})[1]["history"])
    ag(TOK, "agent_poll", dict(beat, events=[ev], release={"current": V, "current_sha": MSHA}))
    ok(len(call(ana, "history", params={"id": s1["id"]})[1]["history"]) == n1, "evento reenviado não duplica (e outro utilizador lê o histórico)")

    ok(call(admin, "release_approve", {"id": RID})[0] == 200, "aprovar (teste ok)")
    s = srv_of(admin, s1["id"])
    ok(s["available_version"] == V and s["last_ok"]["type"] == "healthy" and s["last_error"] is None, "Agent Updates: disponível, última actualização, sem erro")
    rl = next(x for x in call(admin, "list")[1]["releases"] if x["id"] == RID)
    ok(rl["checks"] and all(k["ok"] for k in rl["checks"]), "verificações guardadas com a release")
    ok(len(man["files"]) >= 10 and all(__import__("re").match(upd.FLAT_NAME, f["name"]) for f in man["files"]),
       "release com bootstrap + módulos (%d ficheiros, nomes aceites pela 2.0)" % len(man["files"]))

    # pacotes (a versão do imgtools é a do disco)
    IV = json.load(open(os.path.join(REPO, "assets", "aiimage", "packages", "imgtools", "package.json")))["version"]
    IV2 = ".".join(IV.split(".")[:-1] + [str(int(IV.split(".")[-1]) + 1)])
    beatP = dict(beat, version=V, features=["packages", "plugins"], release={"current": V, "current_sha": MSHA})
    ok(call(ana, "package_create", {"name": "imgtools"})[0] == 403, "não-admin não cria pacotes")
    ok(call(admin, "package_create", {"name": "../x"})[0] == 400, "nome de pacote inválido → 400")
    c, j, _ = call(admin, "package_create", {"name": "imgtools", "notes": "1.º"})
    ok(c == 200 and j["version"] == IV, "criar pacote imgtools %s a partir do disco" % IV)
    PID = j["id"]
    ok(call(admin, "package_create", {"name": "imgtools"})[0] == 409, "versão de pacote repetida → 409")
    r = ag(TOK, "agent_poll", beatP)[1]
    ok(r.get("packages") == [] and r.get("packages_wanted") == [], "rascunho de pacote não é oferecido")
    ok(call(admin, "package_approve", {"id": PID})[0] == 200, "aprovar pacote")
    ok("packages" not in ag(TOK, "agent_poll", beat)[1], "agente sem feature 'packages' (2.0) não recebe pacotes")
    r = ag(TOK, "agent_poll", beatP)[1]
    po = (r.get("packages") or [None])[0]
    ok(po and po["name"] == "imgtools" and r["packages_wanted"] == ["imgtools"], "pacote aprovado oferecido")
    ok(ag(TOK, "agent_poll", dict(beatP, version="2.0.5"))[1]["packages"] == [], "pacote que exige agente 2.1 não é oferecido a um agente mais antigo")
    pm, psha = upd.verify_signed(po["manifest"], po["signature"], PUB, "pk-aiimage-package", upd.PATH_NAME)
    ok(pm["plugins"]["image_stats"]["function"] == "image_stats", "manifesto do pacote assinado, com plugins")
    for f in pm["files"]:
        c, data, _ = ag(TOK, "agent_package_file", {"name": "imgtools", "version": IV, "file": f["name"]})
        ok(c == 200 and hashlib.sha256(data).hexdigest() == f["sha256"], "ficheiro do pacote %s confere" % f["name"])
    ok(ag(TOK, "agent_package_file", {"name": "imgtools", "version": "9.9", "file": "imgtools.py"})[0] == 404, "versão inexistente → 404")
    have = {"imgtools": {"version": IV, "sha": psha, "active": True, "failed": []}}
    r = ag(TOK, "agent_poll", dict(beatP, packages=have, plugins=[{"id": "imgtools.image_stats", "version": IV, "kind": "infer",
                                                                  "description": "<b>x</b>"}, {"id": "../mau"}]))[1]
    ok(r["packages"] == [], "pacote já instalado → sem oferta")
    rt = srv_of(admin, s1["id"])["runtime"]
    ok(rt["packages"]["imgtools"]["active"] and [p["id"] for p in rt["plugins"]] == ["imgtools.image_stats"]
       and "<" not in rt["plugins"][0]["description"], "pacotes/plugins reportados e normalizados")
    failedP = {"imgtools": {"version": None, "sha": None, "active": False, "failed": [IV]}}
    ok(ag(TOK, "agent_poll", dict(beatP, packages=failedP))[1]["packages"] == [], "versão de pacote falhada não é oferecida")
    call(admin, "retry_update", {"id": s1["id"], "packages": True})
    r = ag(TOK, "agent_poll", dict(beatP, packages=failedP))[1]
    ok(r.get("clear_pkg_failed") and r["packages"], "Repetir pacotes → clear_pkg_failed + oferta")
    call(admin, "package_retire", {"id": PID})
    r = ag(TOK, "agent_poll", dict(beatP, packages=have))[1]
    ok(r["packages_wanted"] == [] and r["packages"] == [], "pacote retirado → deixa de ser desejado")
    ok(call(admin, "package_reactivate", {"id": PID})[0] == 200 and call(admin, "package_reactivate", {"id": PID})[0] == 409, "pacote retirado → reactivado (rascunho); repetir → 409")
    ok(ag(TOK, "agent_poll", dict(beatP, packages=have))[1]["packages_wanted"] == [], "pacote reactivado fica em rascunho: não é oferecido até ser aprovado")
    call(admin, "package_retire", {"id": PID})
    fev = {"id": "b1b2c3d4e5f60708", "at": int(time.time()), "type": "failed", "version": V, "from": "2.0.0", "detail": "x"}
    ag(TOK, "agent_poll", dict(beat, events=[fev]))
    ok(srv_of(admin, s1["id"])["failed_version"] == V and "release" not in ag(TOK, "agent_poll", beat)[1], "versão falhada não é oferecida")
    le = srv_of(admin, s1["id"])["last_error"]
    ok(le and le["type"] == "failed" and le["version"] == V, "Agent Updates mostra o último erro")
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
    ok(c == 200 and hashlib.sha256(script).hexdigest() == r["update"]["sha256"] == hdr["X-PK-Agent-Sha256"] and PUB.encode() in script
       and b"__PK_BUNDLE__" not in script, "agent_update: sha256 confere e traz a chave pública e os módulos")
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
    env = dict(os.environ, HOME=home, PYTHONDONTWRITEBYTECODE="1")

    # (a versão do disco já existe e está retirada: cria-se a seguinte no webroot para o agente real a receber)
    pj = os.path.join(W, "assets", "aiimage", "packages", "imgtools", "package.json")
    pm = json.load(open(pj)); pm["version"] = IV2; json.dump(pm, open(pj, "w")); f_ = open(pj, "a"); f_.write("\n"); f_.close()
    old(pj)
    PID2 = call(admin, "package_create", {"name": "imgtools"})[1]["id"]
    call(admin, "package_approve", {"id": PID2})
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
    t0 = time.time()
    while time.time() - t0 < 60 and not ((srv_of(admin, s3["id"]).get("runtime") or {}).get("plugins")):
        time.sleep(1)
    rt = srv_of(admin, s3["id"]).get("runtime") or {}
    ok([p["id"] for p in rt.get("plugins") or []] == ["imgtools.image_stats"] and rt["packages"]["imgtools"]["version"] == "1.0.1",
       "agente real instalou o pacote imgtools 1.0.1 e reporta o plugin")
    if FAILS:
        print(open(logp).read()[-2000:])

    # tags, descrição, manutenção
    ok(call(admin, "update", {"id": s1["id"], "tags": "gpu, Lab, GPU", "notes": "sala 1"})[0] == 200 and srv_of(admin, s1["id"])["tags"] == ["gpu", "Lab"],
       "tags normalizadas (sem repetidas)")
    ok(call(admin, "update", {"id": s1["id"], "tags": "<b>x</b>"})[0] == 400, "tag inválida → 400")
    ok(call(ana, "server_maintenance", {"id": s1["id"], "on": True})[0] == 403, "não-dono não põe em manutenção")
    call(admin, "server_maintenance", {"id": s1["id"], "on": True, "note": "troca <de> disco"})
    sv = srv_of(admin, s1["id"])
    ok(sv["maintenance"] and sv["maintenance_note"] == "troca de disco" and sv["maintenance_since"] and sv["target_why"] == "servidor em manutenção",
       "modo de manutenção: sem actualizações automáticas")
    beatD = dict(beat, version=V, features=["packages", "plugins", "delta", "inventory", "maintenance", "reserve"],
                 release={"current": V, "current_sha": MSHA})
    r = ag(TOK, "agent_poll", beatD)[1]
    ok(r.get("maintenance") == {"on": True, "note": "troca de disco"} and "packages" not in r and "release" not in r,
       "manutenção chega ao agente; sem ofertas de release/pacotes")
    call(admin, "server_maintenance", {"id": s1["id"], "on": False})
    ok(not srv_of(admin, s1["id"])["maintenance"] and ag(TOK, "agent_poll", beatD)[1]["maintenance"]["on"] is False, "fim da manutenção")
    h = [e["type"] for e in call(admin, "history", params={"id": s1["id"]})[1]["history"]]
    ok("maintenance" in h and "maint_off" in h, "manutenção no histórico")

    # heartbeat delta + inventário
    INV = {"schema": 1, "cpu": {"model": "EPYC <script>", "logical": 64}, "memory": {"total": 270e9},
           "gpu": {"count": 1, "devices": [{"index": 0, "name": "RTX 4090", "vram_mb": 24564}]}, "x": {"<bad>": 1}}
    dg = {k: hashlib.sha256(k.encode()).hexdigest() for k in ("packages", "plugins", "storage", "models", "install")}
    dg["inventory"] = "f" * 64
    pl = [{"id": "imgtools.image_stats", "version": "1.0.1", "kind": "infer", "description": "x"}]
    r = ag(TOK, "agent_poll", dict(beatD, digests=dg, inventory=INV, plugins=pl, packages={}, storage={}, models={}, install={}))[1]
    ok(r.get("delta") is True and not r.get("resend"), "delta: PK guarda as partes completas e os digests")
    sv = srv_of(admin, s1["id"])
    ok(sv["inventory"]["cpu"]["model"] == "EPYC script" and sv["inventory"]["gpu"]["devices"][0]["vram_mb"] == 24564
       and "<bad>" not in json.dumps(sv["inventory"]) and sv["inventory_at"], "inventário guardado e normalizado")
    r = ag(TOK, "agent_poll", dict(beatD, digests=dg))[1]
    ok(not r.get("resend") and [p["id"] for p in srv_of(admin, s1["id"])["runtime"]["plugins"]] == ["imgtools.image_stats"],
       "heartbeat só com digests: nada a reenviar e o runtime mantém as partes lentas")
    r = ag(TOK, "agent_poll", dict(beatD, digests=dict(dg, inventory="e" * 64, plugins="d" * 64)))[1]
    ok(sorted(r.get("resend") or []) == ["inventory", "plugins"], "digest diferente → resend dessas partes")
    ok(srv_of(admin, s1["id"])["inventory"]["cpu"]["logical"] == 64, "inventário anterior mantém-se até chegar o novo")
    ok("delta" not in ag(TOK, "agent_poll", beat)[1], "agente sem 'delta' (2.1) recebe o protocolo antigo")
    call(admin, "inventory_refresh", {"id": s1["id"]})
    ok(srv_of(admin, s1["id"])["inventory_pending"] and ag(TOK, "agent_poll", dict(beatD, digests=dg))[1].get("inventory_refresh") is True,
       "Recolher de novo → inventory_refresh (uma vez)")
    ok("inventory_refresh" not in ag(TOK, "agent_poll", dict(beatD, digests=dg))[1], "inventory_refresh não se repete")
    r = ag(TOK, "agent_poll", dict(beatD, digests=dg, busy={"busy": True, "jobs": 1, "gpu_procs": 1, "per_gpu": {"0": {"procs": 1, "mem": 9000}},
                                                         "reserved": {"gpus": [0, "x", 99], "cpus": 4, "mem_mb": 8192, "jobs": 1}}))
    b = srv_of(admin, s1["id"])["runtime"]["busy"]
    ok(b["reserved"] == {"gpus": [0], "cpus": 4, "mem_mb": 8192, "jobs": 1} and b["per_gpu"] == {"0": {"procs": 1, "mem": 9000}},
       "recursos reservados e por GPU normalizados")

    # Installation Manager
    ok(call(ana, "recipe_publish", {"rid": "minio-sdk"})[0] == 403, "só admins publicam receitas")
    c, j, _ = call(admin, "recipe_publish", {"rid": "minio-sdk"})
    ok(c == 200 and j["version"] == "1.0.0", "publicar receita (verificada e assinada)")
    ok(call(admin, "recipe_publish", {"rid": "python-venv"})[0] == 200, "publicar a dependência python-venv")
    ok(call(admin, "recipe_publish", {"rid": "minio-sdk"})[0] == 409, "a mesma versão não se publica duas vezes")
    ok(call(admin, "recipe_publish", {"rid": "../x"})[0] == 404, "id de receita inválido")
    L = call(admin, "list")[1]
    ok([r["rid"] for r in L["recipes"]] == ["minio-sdk", "python-venv"] and any(d["rid"] == "docker-engine" and d["is_new"] for d in L["disk_recipes"]),
       "list: receitas publicadas e as novas do disco")
    beatR = dict(beatD, features=beatD["features"] + ["recipes"], digests=dg)
    ag(TOK, "agent_poll", beatR)
    pk = {"venv": "pk-ai"}
    ok(call(admin, "install_create", {"server_id": s1["id"], "rid": "minio-sdk", "mode": "apply", "params": pk})[0] == 409, "instalação sem dry-run → 409")
    ok(call(admin, "install_create", {"server_id": s1["id"], "rid": "minio-sdk", "mode": "dry_run", "params": {"venv": "../x"}})[0] == 400, "parâmetro inválido → 400")
    ok(call(admin, "install_create", {"server_id": s1["id"], "rid": "minio-sdk", "mode": "dry_run", "params": {"cmd": "id"}})[0] == 400, "parâmetro desconhecido → 400")
    ok(call(ana, "install_create", {"server_id": s1["id"], "rid": "minio-sdk", "mode": "dry_run", "params": pk})[0] == 403, "não-dono não pede operações")
    c, j, _ = call(admin, "install_create", {"server_id": s1["id"], "rid": "minio-sdk", "mode": "dry_run", "params": pk})
    d1 = j["id"]
    ok(c == 200 and j["status"] == "queued", "dry-run fica logo em fila (não altera nada)")
    ok(call(admin, "install_create", {"server_id": s1["id"], "rid": "minio-sdk", "mode": "verify", "params": pk})[0] == 409, "uma operação pendente por receita e servidor")
    r = ag(TOK, "agent_poll", beatR)[1]
    o = (r.get("installs") or [{}])[0]
    ok(o.get("id") == d1 and o.get("mode") == "dry_run" and json.loads(o["recipe"])["product"] == "pk-aiimage-recipe" and o.get("signature")
       and len(o.get("deps") or []) == 1 and o.get("params") == pk, "pedido assinado enviado no heartbeat, com a dependência")
    ok("installs" not in ag(TOK, "agent_poll", beatR)[1], "um pedido de cada vez (enviado, ainda sem relatório)")
    ag(TOK, "agent_poll", dict(beatR, installs=[{"id": d1, "status": "running", "progress": {"pct": 40, "msg": "<b>x"}, "log": "linha 1"}]))
    I = call(admin, "install_get", params={"id": d1})[1]["install"]
    ok(I["status"] == "running" and I["progress"] == {"pct": 40, "msg": "bx"} and I["log"] == "linha 1", "progresso e log normalizados")
    res = {"ok": True, "mode": "dry_run", "changed": False, "would_change": ["minio"], "steps": [{"id": "minio", "status": "planned", "detail": "<script>"}], "verify": []}
    r = ag(TOK, "agent_poll", dict(beatR, installs=[{"id": d1, "status": "done", "log": "linha 1\nfim", "result": res}]))[1]
    ok(r.get("install_ack") == [d1], "relatório final → install_ack")
    I = call(admin, "install_get", params={"id": d1})[1]["install"]
    ok(I["status"] == "done" and I["ended_at"] and I["result"]["would_change"] == ["minio"] and "<script>" not in json.dumps(I["result"]), "resultado guardado e normalizado")
    ok(ag(TOK, "agent_poll", dict(beatR, installs=[{"id": d1, "status": "done"}]))[1].get("install_ack") == [d1], "relatório repetido → só ack")
    c, j, _ = call(admin, "install_create", {"server_id": s1["id"], "rid": "minio-sdk", "mode": "apply", "params": pk})
    a1 = j["id"]
    ok(c == 200 and j["status"] == "awaiting", "pedido de instalação aguarda aprovação")
    ok("installs" not in ag(TOK, "agent_poll", beatR)[1], "por aprovar: não é enviado ao agente")
    ok(call(ana, "install_approve", {"id": a1, "confirm": True})[0] == 403, "só admins aprovam")
    ok(call(admin, "install_approve", {"id": a1})[0] == 400, "aprovar exige a confirmação explícita")
    ok(call(admin, "install_approve", {"id": a1, "confirm": True})[0] == 200, "admin aprova")
    r = ag(TOK, "agent_poll", beatR)[1]
    ok((r.get("installs") or [{}])[0].get("id") == a1, "aprovado → enviado")
    ag(TOK, "agent_poll", dict(beatR, installs=[{"id": a1, "status": "failed", "log": "x", "result": {"ok": False, "error": "pip falhou", "changed": True}}]))
    L = call(admin, "list")[1]
    ok(L["install_state"][str(s1["id"])]["minio-sdk"]["ok"] is False and next(i for i in L["installs"] if i["id"] == a1)["error"] == "pip falhou",
       "estado por servidor e erro da instalação")
    c, j, _ = call(admin, "install_create", {"server_id": s1["id"], "rid": "minio-sdk", "mode": "verify", "params": pk})
    ok(call(admin, "install_cancel", {"id": j["id"]})[0] == 200 and call(admin, "install_get", params={"id": j["id"]})[1]["install"]["status"] == "cancelled",
       "cancelar antes de enviar")
    c, j, _ = call(admin, "install_create", {"server_id": s1["id"], "rid": "minio-sdk", "mode": "recover", "recover_of": a1, "params": pk})
    ok(c == 200 and j["status"] == "awaiting", "recuperação pedida (aguarda aprovação)")
    call(admin, "install_approve", {"id": j["id"], "confirm": True})
    o = (ag(TOK, "agent_poll", beatR)[1].get("installs") or [{}])[0]
    ok(o.get("mode") == "recover" and o.get("recover_of") == a1, "recuperação enviada com recover_of")
    ok(call(admin, "install_cancel", {"id": j["id"]})[0] == 409, "já enviada: não se cancela")
    h = [e["type"] for e in call(admin, "history", params={"id": s1["id"]})[1]["history"]]
    ok("instreq" in h and "instok" in h and "install" in h and "installfail" in h, "Installation Manager no histórico")

    # Job Manager distribuído
    PLG = [{"id": "imgtools.image_stats", "version": "1.0.0", "kind": "infer", "description": "x"}]
    beatJ = dict(beatR, features=beatR["features"] + ["jobs"], plugins=PLG, djobs=[], djobs_cap={"max": 1, "running": 0, "free_gpus": [0], "accepting": True})
    beatJ.pop("digests", None)
    jp = lambda **k: ag(TOK, "agent_poll", dict(beatJ, **k))[1]
    jg = lambda u: call(admin, "job_get", params={"uuid": u})[1]["job"]
    U1, U2, U3 = (str(__import__("uuid").uuid4()) for _ in range(3))
    ok(call(admin, "job_create", {"type": "rm -rf /"})[0] == 422, "tipo que não é plugin → 422")
    ok(call(ana, "job_create", {"type": "imgtools.image_stats", "server_id": s1["id"]})[0] == 403, "não-dono não fixa tarefas no servidor de outro")
    c, j, _ = call(admin, "job_create", {"uuid": U1, "type": "imgtools.image_stats", "name": "<b>stats</b>", "params": {"path": "/d"}, "priority": 3,
                                          "inputs": "path:/d", "outputs": "s3:res/x", "timeout": 600, "max_attempts": 2})
    ok(c == 200 and j["uuid"] == U1, "lançar tarefa (UUID do cliente)")
    c, j2, _ = call(admin, "job_create", {"uuid": U1, "type": "imgtools.image_stats"})
    ok(c == 200 and j2.get("existing") and j2["id"] == j["id"], "repetir o pedido com o mesmo UUID → a mesma tarefa (idempotente)")
    ok(call(ana, "job_create", {"uuid": U1, "type": "imgtools.image_stats"})[0] == 409, "UUID de outro utilizador → 409")
    call(admin, "job_create", {"uuid": U2, "type": "imgtools.image_stats", "priority": 9, "requirements": {"gpus": 2}})
    c, j3, _ = call(ana, "job_create", {"uuid": U3, "type": "imgtools.image_stats", "priority": 9})
    ok(c == 200, "outro utilizador lança uma tarefa sem servidor fixo")
    r = jp()
    offs = r.get("job_offers") or []
    ok([o["uuid"] for o in offs] == [U1] and len(offs[0]["run_id"]) == 32 and offs[0]["params"] == {"path": "/d"} and offs[0]["inputs"][0]["ref"] == "/d",
       "atribuição: a de prioridade 9 com 2 GPUs não cabe, a da ana não corre no servidor do admin → só U1")
    R1 = offs[0]["run_id"] if offs else ""
    J = jg(U1)
    ok(J["status"] == "assigned" and J["run_id"] == R1 and J["server_id"] == s1["id"] and "<" not in J["name"], "tarefa atribuída (nome sem HTML)")
    r = jp()
    ok([(o["uuid"], o["run_id"]) for o in r.get("job_offers") or []] == [(U1, R1)], "sem confirmação do agente → reenvia a mesma execução (mesmo run_id)")
    rp = lambda st, rid=R1, u=U1, **k: dict({"uuid": u, "run_id": rid, "status": st, "local_id": "dj-x"}, **k)
    r = jp(djobs=[rp("running", progress={"pct": 30, "msg": "<i>a"}, log="linha 1")], djobs_cap={"max": 1, "running": 1, "free_gpus": [0], "accepting": False})
    J = jg(U1)
    ok(J["status"] == "running" and J["progress"] == {"pct": 30, "msg": "ia"} and J["log"] == "linha 1" and J["lease_expires"] and not r.get("job_offers"),
       "relatório running → lease renovado, progresso normalizado, sem novas ofertas (sem capacidade)")
    sql("UPDATE aiimg_jobs SET lease_expires = NOW() - INTERVAL 1 SECOND WHERE uuid='%s'" % U1)
    ok(jg(U1)["status"] == "interrupted", "lease expirado (servidor sem comunicação) → interrupted")
    r = jp(djobs=[rp("running", progress={"pct": 60, "msg": ""})], djobs_reconnect={"offline_secs": 400}, djobs_cap={"max": 1, "running": 1, "free_gpus": [0], "accepting": False})
    ok(jg(U1)["status"] == "running", "agente volta e reporta a mesma execução → reconciliada (running)")
    h = call(admin, "history", params={"id": s1["id"]})[1]["history"]
    ok(any(e["type"] == "jobinterrupt" for e in h) and any(e["type"] == "jobreconcile" for e in h), "interrupção e reconciliação no histórico")
    ok(call(admin, "job_cancel", {"uuid": U1})[0] == 200 and jg(U1)["cancel_requested"], "cancelar a correr → pedido ao agente")
    r = jp(djobs=[rp("running")])
    ok((r.get("job_cancel") or [{}])[0].get("run_id") == R1, "job_cancel enviado no heartbeat")
    r = jp(djobs=[rp("cancelled", error="cancelada no PK", log="fim")])
    ok(r.get("job_ack") == [R1] and jg(U1)["status"] == "cancelled", "relatório cancelled → ack e estado final")
    ok(jp(djobs=[rp("cancelled")]).get("job_ack") == [R1], "relatório final repetido → só ack")
    ok(call(admin, "job_cancel", {"uuid": U1})[0] == 409, "já terminada: não se cancela")
    ok(call(admin, "job_retry", {"uuid": U1})[0] == 200 and jg(U1)["status"] == "queued", "retry → em fila")
    r = jp()
    R2 = ((r.get("job_offers") or [{}])[0]).get("run_id")
    ok(R2 and R2 != R1 and jg(U1)["attempts"] == 2, "nova execução com outro run_id")
    r = jp(djobs=[rp("running"), rp("running", rid=R2)])
    ok([a["run_id"] for a in r.get("job_abort") or []] == [R1] and jg(U1)["run_id"] == R2, "execução antiga que reaparece → job_abort (não duplica)")
    r = jp(djobs=[rp("failed", rid=R2, error="código 1")])
    J = jg(U1)
    ok(J["status"] == "queued" and J["failures"] == 1, "falhou com tentativas restantes → retry automático")
    r = jp()
    R3 = ((r.get("job_offers") or [{}])[0]).get("run_id")
    jp(djobs=[rp("running", rid=R3)])
    jp(djobs=[rp("completed", rid=R3, result={"images": 5, "x": "<script>"}, log="ok")])
    J = jg(U1)
    ok(J["status"] == "completed" and J["result"]["images"] == 5 and "<script>" not in json.dumps(J["result"]) and len(J["runs"]) == 3,
       "concluída: resultado normalizado e 3 execuções no histórico da tarefa")
    U4 = str(__import__("uuid").uuid4())
    call(admin, "job_create", {"uuid": U4, "type": "imgtools.image_stats", "auto_recover": True})
    R4 = ((jp().get("job_offers") or [{}])[0]).get("run_id")
    jp(djobs=[rp("running", rid=R4, u=U4)])
    sql("UPDATE aiimg_jobs SET lease_expires = NOW() - INTERVAL 700 SECOND WHERE uuid='%s'" % U4)
    call(admin, "list")
    call(admin, "list")
    J = jg(U4)
    ok(J["status"] == "queued" and J["last_run"] == R4 and J["recover_of"] == R4, "recuperação automática: sem notícias há mais de 2 leases → em fila")
    r = jp(djobs=[rp("running", rid=R4, u=U4)])
    ok(jg(U4)["status"] == "running" and jg(U4)["run_id"] == R4 and not r.get("job_offers"), "execução antiga volta antes da reatribuição → retomada, sem duplicar")
    jp(djobs=[rp("interrupted", rid=R4, u=U4, error="o processo terminou sem registar o fim")])
    J = jg(U4)
    ok(J["status"] == "queued" and J["recover_of"] == R4, "processo perdido + recuperação automática → em fila com recover_of")
    o = (jp().get("job_offers") or [{}])[0]
    ok(o.get("recover_of") == R4, "nova execução leva recover_of (ctx.resume no agente)")
    ok(call(ana, "job_cancel", {"uuid": U4})[0] == 403, "outro utilizador não cancela")
    ok(call(admin, "job_priority", {"uuid": U3, "priority": 1})[0] == 200, "mudar a prioridade de uma tarefa em fila")
    L = call(admin, "list")[1]
    ok({j["uuid"] for j in L["jobs"]} >= {U1, U2, U3, U4} and L["job_lease"] == 300, "list: tarefas e lease")

    call(admin, "revoke", {"id": s1["id"]})
    ok(ag(TOK, "agent_poll", beat)[0] == 401, "token revogado → 401")
    call(admin, "release_retire", {"id": RID})
    ok(srv_of(admin, s2["id"])["target_version"] is None, "release retirada deixa de ser alvo")
    ok(call(ana, "release_reactivate", {"id": RID})[0] == 403, "não-admin não reactiva releases")
    ok(call(admin, "release_reactivate", {"id": RID})[0] == 200 and call(admin, "release_reactivate", {"id": RID})[0] == 409, "release retirada → reactivada (rascunho); repetir → 409")
    ok(srv_of(admin, s2["id"])["target_version"] is None, "reactivada fica em rascunho: não é alvo até ser aprovada")
    ok(call(admin, "release_approve", {"id": RID, "force": True})[0] == 200, "release reactivada pode voltar a ser aprovada")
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
