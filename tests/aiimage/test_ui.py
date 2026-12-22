#!/usr/bin/env python3
# Testes automáticos da interface (AI Image): arranca o ui_harness.py (API real do PK sobre SQLite), abre cada tests/aiimage/ui/<nome>.test.js
# num Chrome/Edge sem janela (--headless --dump-dom) e lê o resultado que a página escreve em <pre id="uitest-out">.
#   python3 tests/aiimage/test_ui.py [nome …]        (por omissão: todos os de tests/aiimage/ui)
# Browser: $PK_UI_BROWSER, ou Chrome/Chromium/Edge do Linux ou do Windows (a partir do WSL). Sem browser → SALTADO (sai com 0).
# Precisa de rede para o CDN jsdelivr (Bootstrap e Konva.js, como no PK).
import glob, json, os, re, shutil, socket, subprocess, sys, tempfile, time, threading

HERE = os.path.dirname(os.path.abspath(__file__))
WIN = ["/mnt/c/Program Files/Google/Chrome/Application/chrome.exe", "/mnt/c/Program Files (x86)/Google/Chrome/Application/chrome.exe",
       "/mnt/c/Program Files (x86)/Microsoft/Edge/Application/msedge.exe", "/mnt/c/Program Files/Microsoft/Edge/Application/msedge.exe"]


def browser():
    if os.environ.get("PK_UI_BROWSER"):
        return os.environ["PK_UI_BROWSER"]
    for b in ("chromium", "chromium-browser", "google-chrome", "google-chrome-stable", "microsoft-edge"):
        p = shutil.which(b)
        if p:
            return p
    for p in WIN:
        if os.path.exists(p):
            return p
    return None


def wintemp():   # o perfil do browser do Windows tem de ficar no TEMP do utilizador do Windows
    try:
        t = subprocess.check_output(["cmd.exe", "/c", "echo %TEMP%"], stderr=subprocess.DEVNULL, cwd="/mnt/c").decode().strip()
        return subprocess.check_output(["wslpath", "-u", t]).decode().strip()
    except Exception:
        return None


def free_port():
    s = socket.socket()
    s.bind(("127.0.0.1", 0))
    p = s.getsockname()[1]
    s.close()
    return p


def main():
    names = sys.argv[1:] or sorted(os.path.basename(f)[:-8] for f in glob.glob(os.path.join(HERE, "ui", "*.test.js")))
    b = browser()
    if not b:
        print("SALTADO: sem Chrome/Chromium/Edge (define PK_UI_BROWSER)")
        return 0
    fails = 0
    for name in names:   # um servidor (e uma base) por ficheiro: o que um teste grava não chega ao seguinte
        port = free_port()
        srv = subprocess.Popen([sys.executable, "-I", os.path.join(HERE, "ui_harness.py"), str(port)], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
        try:
            line = srv.stdout.readline()
            if "http://" not in line:
                print("FAIL ui_harness não arrancou: " + line + srv.stdout.read()[:2000])
                return 1
            threading.Thread(target=lambda: [None for _ in srv.stdout], daemon=True).start()   # ler sempre: com o canal cheio (64 KB de registo de pedidos) o servidor parava a meio
            for _ in range(100):
                try:
                    socket.create_connection(("127.0.0.1", port), 0.2).close()
                    break
                except OSError:
                    time.sleep(0.1)
            win = b.startswith("/mnt/")
            prof = tempfile.mkdtemp(prefix="pk-uitest-", dir=wintemp() if win else None)
            profArg = subprocess.check_output(["wslpath", "-w", prof]).decode().strip() if win else prof
            url = "http://localhost:%d/?uid=5&uitest=%s#/overview" % (port, name)
            # a página espera pelas respostas da API (php) e pelo CDN; o orçamento de tempo virtual só avança quando não há pedidos pendentes
            cmd = [b, "--headless=new", "--disable-gpu", "--no-first-run", "--no-default-browser-check", "--disable-extensions", "--window-size=1400,900",
                   "--user-data-dir=" + profArg, "--virtual-time-budget=180000", "--run-all-compositor-stages-before-draw", "--dump-dom", url]
            m = None
            for attempt in (1, 2):   # o browser às vezes não arranca à primeira (perfil novo): uma segunda tentativa
                t0 = time.time()
                try:
                    p = subprocess.run(cmd, capture_output=True, timeout=300)
                    dom, err = p.stdout.decode("utf-8", "replace"), p.stderr.decode("utf-8", "replace")
                except subprocess.TimeoutExpired:
                    dom, err = "", "timeout"
                m = re.search(r'<pre id="uitest-out"[^>]*>(.*?)</pre>', dom, re.S)
                if m or time.time() - t0 > 30:
                    break
            shutil.rmtree(prof, ignore_errors=True)
            if not m:
                print("FAIL %s: sem resultado (a página não terminou em %ds) %s" % (name, time.time() - t0, err[-600:]))
                fails += 1
                continue
            import html as H
            res = json.loads(H.unescape(m.group(1)))
            for r in res["results"]:
                print(("OK   " if r["ok"] else "FAIL ") + name + ": " + r["name"] + ("" if r["ok"] else "  — " + str(r.get("detail"))))
                fails += 0 if r["ok"] else 1
            print("     (%d verificações, %.1fs)" % (len(res["results"]), time.time() - t0))
        finally:
            srv.terminate()
            try:
                srv.wait(5)
            except subprocess.TimeoutExpired:
                srv.kill()
    print("\n%d falha(s)" % fails if fails else "\nTudo ok")
    return 1 if fails else 0


if __name__ == "__main__":
    sys.exit(main())
