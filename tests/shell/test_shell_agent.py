#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Teste de execução prolongada do agente da Shell remota (assets/shell/pk_shell_agent.py).

Corre o agente real num processo à parte contra um PK falso (HTTP/1.1 com keep-alive, mesma lógica de
long-poll que api/shell.php) e mede: pedidos por acção, ligações TCP, consultas DNS (getaddrinfo contado no
processo do agente), CPU e threads (/proc/<pid>), latência do eco e recuperação após falhas.

Uso (Linux/WSL):
  python3 -I tests/shell/test_shell_agent.py               ~2,5 min
  PK_SHELL_LONG=600 python3 -I tests/shell/test_shell_agent.py   fase em repouso de 10 min (e 2 min activa)
"""
import base64
import hashlib
import http.server
import json
import os
import re
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import threading
import time

HERE = os.path.dirname(os.path.abspath(__file__))
AGENT = os.path.join(HERE, "..", "..", "assets", "shell", "pk_shell_agent.py")
TOKEN = "pkd_teste_" + "x" * 20
HOLD = 3.0                       # long-poll do PK falso (o real segura 25 s; aqui encurta-se o teste)
LONG = int(os.environ.get("PK_SHELL_LONG") or 0)
CLK = os.sysconf("SC_CLK_TCK")

FAILS = []


def ok(cond, msg):
    print(("OK   " if cond else "FAIL ") + msg, flush=True)
    if not cond:
        FAILS.append(msg)


# ── PK falso ─────────────────────────────────────────────────────────────
class PK:
    def __init__(self):
        self.cv = threading.Condition()
        self.mode = "normal"        # normal | nohold (responde logo vazio) | legacy (como o PK antigo: fechos acordam sempre) | 503
        self.revoked = False
        self.sessions = {}          # sid → dict(status, cols, rows, out, info, close_sent)
        self.inputs = []            # [id, sid, bytes]
        self.next_in = 1
        self.req = {}               # acção → nº de pedidos
        self.conns = 0
        self.polls = []             # (t, body)
        self.outputs = []           # t de cada agent_output
        self.update = None          # (version, script bytes)

    def count(self, action):
        with self.cv:
            self.req[action] = self.req.get(action, 0) + 1

    def open_session(self, sid, cols=100, rows=30):
        with self.cv:
            self.sessions[sid] = dict(status="pending", cols=cols, rows=rows, out=bytearray(), info=None, close_sent=None)
            self.cv.notify_all()

    def type(self, sid, data):
        with self.cv:
            self.inputs.append([self.next_in, sid, data.encode() if isinstance(data, str) else data])
            self.next_in += 1
            self.cv.notify_all()

    def close(self, sid):
        with self.cv:
            if self.sessions[sid]["status"] != "closed":
                self.sessions[sid]["status"] = "closing"
                self.sessions[sid]["close_sent"] = None
            self.cv.notify_all()

    def out(self, sid):
        with self.cv:
            return bytes(self.sessions[sid]["out"])

    # resposta do agent_poll (mesmas regras que api/shell.php + shell_lib.php)
    def _compute(self, agent_sids, opened):
        res = {"open": [], "input": [], "resize": [], "close": []}
        for sid, s in self.sessions.items():
            if s["status"] == "pending":
                s["status"] = "open"
                opened.append(sid)
                res["open"].append({"sid": sid, "cols": s["cols"], "rows": s["rows"]})
        wake = False
        for sid, s in self.sessions.items():
            if s["status"] == "closing":
                res["close"].append(sid)
                if self.mode == "legacy" or s["close_sent"] is None or time.time() - s["close_sent"] >= 15:
                    wake = True
        for sid in agent_sids:
            s = self.sessions.get(sid)
            if (s is None or s["status"] == "closed") and sid not in res["close"]:
                res["close"].append(sid)
                wake = wake or self.mode == "legacy"
        allowed = set(agent_sids) | set(opened)
        for i, sid, data in self.inputs:
            if sid in allowed and self.sessions.get(sid, {}).get("status") == "open":
                res["input"].append({"id": i, "sid": sid, "data": base64.b64encode(data).decode()})
        return res, bool(res["open"] or res["input"] or res["resize"] or wake)

    def poll(self, body):
        with self.cv:
            self.polls.append((time.time(), body))
            for sid, last in (body.get("ack") or {}).items():
                self.inputs = [x for x in self.inputs if not (x[1] == int(sid) and x[0] <= int(last))]
            agent_sids = [int(x) for x in body.get("sessions") or []]
            if self.update and not agent_sids:
                ver, code = self.update
                return {"open": [], "input": [], "resize": [], "close": [],
                        "update": {"version": ver, "sha256": hashlib.sha256(code).hexdigest()}}
            hold = 0 if (self.mode == "nohold" or body.get("nowait")) else min(float(body.get("wait") or 20), HOLD)
            deadline = time.time() + hold
            opened = []
            while True:
                res, wake = self._compute(agent_sids, opened)
                if wake or time.time() >= deadline:
                    break
                self.cv.wait(min(0.05, max(0.0, deadline - time.time())))
            for sid in res["close"]:
                if sid in self.sessions and self.sessions[sid]["status"] == "closing":
                    self.sessions[sid]["close_sent"] = time.time()
            return res

    def output(self, body):
        with self.cv:
            self.outputs.append(time.time())
            for c in body.get("chunks") or []:
                s = self.sessions.get(c["sid"])
                if s and s["status"] != "closed":
                    s["out"] += base64.b64decode(c["data"])
            for c in body.get("closed") or []:
                s = self.sessions.get(c["sid"])
                if s:
                    s["status"], s["info"] = "closed", c.get("info")
            self.cv.notify_all()
        return {"ok": True}


def make_handler(pk):
    class H(http.server.BaseHTTPRequestHandler):
        protocol_version = "HTTP/1.1"

        def setup(self):
            super().setup()
            with pk.cv:
                pk.conns += 1

        def log_message(self, *a):
            pass

        def _send(self, code, payload, ctype="application/json"):
            data = payload if isinstance(payload, bytes) else json.dumps(payload).encode()
            self.send_response(code)
            self.send_header("Content-Type", ctype)
            self.send_header("Content-Length", str(len(data)))
            self.end_headers()
            self.wfile.write(data)

        def do_POST(self):
            n = int(self.headers.get("Content-Length") or 0)
            body = json.loads(self.rfile.read(n) or b"{}")
            action = re.search(r"action=(\w+)", self.path).group(1)
            pk.count(action)
            if pk.mode == "503":
                return self._send(503, {"error": "manutenção"})
            if pk.revoked or self.headers.get("X-PK-Agent-Token") != TOKEN:
                return self._send(401, {"error": "Dispositivo revogado"})
            if action == "agent_poll":
                return self._send(200, pk.poll(body))
            if action == "agent_output":
                return self._send(200, pk.output(body))
            if action == "agent_update":
                return self._send(200, pk.update[1], "text/x-python")
            self._send(400, {"error": "acção"})
    return H


class Server:
    def __init__(self, pk, port=0):
        self.pk, self.port = pk, port
        self.start()

    def start(self):
        http.server.ThreadingHTTPServer.allow_reuse_address = True
        self.httpd = http.server.ThreadingHTTPServer(("127.0.0.1", self.port), make_handler(self.pk))
        self.httpd.daemon_threads = True
        self.port = self.httpd.server_address[1]
        threading.Thread(target=self.httpd.serve_forever, daemon=True).start()

    def stop(self):
        self.httpd.shutdown()
        self.httpd.server_close()


# ── Agente num processo à parte ──────────────────────────────────────────
WRAPPER = r'''
import os, runpy, socket, sys
real, n = socket.getaddrinfo, [0]
def gai(host, *a, **k):
    n[0] += 1
    with open(os.environ["PK_TEST_DNS"], "w") as f:
        f.write(str(n[0]))
    return real(host, *a, **k)
socket.getaddrinfo = gai
sys.argv = [sys.argv[1], "--run"]
runpy.run_path(sys.argv[0], run_name="__main__")
'''


class AgentProc:
    def __init__(self, tmp, port):
        self.tmp = tmp
        self.cfg_dir = os.path.join(tmp, "cfg")
        self.home = os.path.join(tmp, "home")
        os.makedirs(self.cfg_dir)
        os.makedirs(self.home)
        self.cfg = {"api_url": "http://localhost:%d/api/shell.php" % port, "token": TOKEN, "device_id": 1, "name": "teste",
                    "pair_code_used": "x"}
        with open(os.path.join(self.cfg_dir, "agent.json"), "w") as f:
            json.dump(self.cfg, f)
        self.script = os.path.join(tmp, "pk_shell_agent.py")
        shutil.copy2(AGENT, self.script)
        wrapper = os.path.join(tmp, "wrapper.py")
        with open(wrapper, "w") as f:
            f.write(WRAPPER)
        self.dns_file = os.path.join(tmp, "dns.txt")
        self.log_path = os.path.join(tmp, "agent.log")
        env = {"PATH": "/usr/bin:/bin", "HOME": self.home, "SHELL": "/bin/bash", "LANG": "C.UTF-8",
               "PK_SHELL_CONFIG_DIR": self.cfg_dir, "PK_TEST_DNS": self.dns_file}
        self.logf = open(self.log_path, "w")
        self.p = subprocess.Popen([sys.executable, "-I", wrapper, self.script], env=env, stdout=self.logf,
                                  stderr=subprocess.STDOUT, start_new_session=True)

    def dns(self):
        try:
            with open(self.dns_file) as f:
                return int(f.read() or 0)
        except OSError:
            return 0

    def threads(self):
        with open("/proc/%d/status" % self.p.pid) as f:
            return int(re.search(r"Threads:\s+(\d+)", f.read()).group(1))

    def cpu(self):
        with open("/proc/%d/stat" % self.p.pid) as f:
            st = f.read().rsplit(")", 1)[1].split()
        return (int(st[11]) + int(st[12])) / CLK   # utime + stime (s)

    def log(self):
        with open(self.log_path) as f:
            return f.read()

    def stop(self):
        if self.p.poll() is None:
            self.p.send_signal(signal.SIGTERM)
            try:
                self.p.wait(10)
            except subprocess.TimeoutExpired:
                os.killpg(self.p.pid, signal.SIGKILL)
        self.logf.close()


def wait_for(cond, timeout, step=0.05):
    t = time.time() + timeout
    while time.time() < t:
        if cond():
            return True
        time.sleep(step)
    return cond()


def polls_between(pk, t0, t1):
    with pk.cv:
        return sum(1 for t, _ in pk.polls if t0 <= t < t1)


def measure(pk, ag, secs):
    """Pedidos/ligações/DNS/CPU durante `secs` segundos."""
    with pk.cv:
        r0, c0 = sum(pk.req.values()), pk.conns
    d0, cpu0, t0 = ag.dns(), ag.cpu(), time.time()
    peak = 0
    while time.time() - t0 < secs:
        time.sleep(min(1.0, secs))
        peak = max(peak, ag.threads())
    el = time.time() - t0
    with pk.cv:
        r1, c1 = sum(pk.req.values()), pk.conns
    return dict(req=r1 - r0, conns=c1 - c0, dns=ag.dns() - d0, cpu_pct=100.0 * (ag.cpu() - cpu0) / el,
                threads=peak, secs=el, req_per_h=(r1 - r0) * 3600.0 / el)


def fmt(m):
    return "%(req)d pedidos em %(secs).0fs (%(req_per_h).0f/h), %(conns)d ligações, %(dns)d DNS, CPU %(cpu_pct).2f%%, %(threads)d threads" % m


def main():
    if not sys.platform.startswith("linux"):
        sys.exit("só Linux/WSL (pty, /proc)")
    tmp = tempfile.mkdtemp(prefix="pkshell-")
    pk = PK()
    srv = Server(pk)
    ag = AgentProc(tmp, srv.port)
    try:
        run(pk, srv, ag, tmp)
    finally:
        ag.stop()
        subprocess.run(["pkill", "-f", "sleep 3001"], stderr=subprocess.DEVNULL)
        try:
            srv.stop()
        except Exception:
            pass
        if FAILS:
            print("\n--- log do agente ---\n" + ag.log()[-4000:])
        shutil.rmtree(tmp, ignore_errors=True)
    print("\n%d falha(s)" % len(FAILS) if FAILS else "\nTudo ok")
    sys.exit(1 if FAILS else 0)


def run(pk, srv, ag, tmp):
    ok(wait_for(lambda: pk.req.get("agent_poll", 0) >= 1, 10), "agente arranca e faz o 1.º poll")
    first = pk.polls[0][1]
    ok(first.get("version") == "1.2" and first.get("wait") == 25 and "stats" in first,
       "1.º poll: versão 1.2, pede long-poll de 25 s e envia estatísticas")

    # 1. repouso
    idle = LONG or 24
    m = measure(pk, ag, idle)
    exp = idle / HOLD
    ok(m["req"] <= exp + 3, "repouso: ~1 poll por long-poll (%s; esperado ≤ %.0f)" % (fmt(m), exp + 3))
    ok(m["conns"] <= 1 and m["dns"] <= 1, "repouso: ligação persistente e DNS em cache (%d ligações, %d DNS)" % (m["conns"], m["dns"]))
    ok(m["threads"] <= 3, "repouso: ≤ 3 threads (%d)" % m["threads"])
    ok(m["cpu_pct"] < 1.0, "repouso: CPU < 1%% de um núcleo (%.2f%%)" % m["cpu_pct"])
    real_h = m["req"] * 3600.0 / m["secs"] * HOLD / 25
    print("     (com o long-poll real de 25 s isto dá ~%.0f pedidos/h e ~0 DNS/h; antes: ~130 000 DNS/h)" % real_h)

    # 2. PK que responde logo (sem segurar o pedido): o agente impõe o intervalo mínimo
    pk.mode = "nohold"
    m = measure(pk, ag, 12)
    pk.mode = "normal"
    ok(m["req"] <= 12 / 2.0 + 2, "respostas vazias imediatas: intervalo mínimo de 2 s em repouso (%s)" % fmt(m))
    ok(m["conns"] <= 1 and m["dns"] <= 1, "… sem ligações nem DNS novos (%d, %d)" % (m["conns"], m["dns"]))

    # 3. sessão activa: eco, teclas uma a uma, output em massa
    pk.open_session(1)
    ok(wait_for(lambda: len(pk.out(1)) > 0, 8), "sessão 1 aberta: prompt recebido")
    time.sleep(0.5)
    t = time.time()
    pk.type(1, "echo pk-$((40+2))\n")
    ok(wait_for(lambda: b"pk-42" in pk.out(1), 5), "comando executado e output devolvido")
    echo_ms = (time.time() - t) * 1000
    ok(echo_ms < 800, "latência comando → output %.0f ms" % echo_ms)
    with pk.cv:
        o0 = len(pk.outputs)
        r0 = pk.req.get("agent_poll", 0)
    word = "abcdefghijklmnopqrstuvwxyz0123456789ABCD"
    lat = []
    for ch in word:
        t = time.time()
        before = len(pk.out(1))
        pk.type(1, ch)
        wait_for(lambda: len(pk.out(1)) > before, 3, 0.005)
        lat.append((time.time() - t) * 1000)
        time.sleep(0.03)
    with pk.cv:
        n_out = len(pk.outputs) - o0
        n_poll = pk.req.get("agent_poll", 0) - r0
    lat.sort()
    ok(n_out <= len(word) and n_poll <= len(word) + 2,
       "%d teclas: %d envios de output e %d polls (nunca mais do que um por tecla)" % (len(word), n_out, n_poll))
    ok(lat[len(lat) // 2] < 250, "eco das teclas responsivo: mediana %.0f ms, p90 %.0f ms" % (lat[len(lat) // 2], lat[int(len(lat) * 0.9)]))
    pk.type(1, "\x15")   # limpa a linha
    time.sleep(0.3)
    with pk.cv:
        o0 = len(pk.outputs)
    t = time.time()
    pk.type(1, "seq 1 150000; echo fim-$((1+1))\n")
    ok(wait_for(lambda: b"fim-2" in pk.out(1), 30), "output em massa (seq 1 150000, ~1 MB) recebido por inteiro")
    with pk.cv:
        n_out = len(pk.outputs) - o0
    data = pk.out(1)
    ok(b"\r\n149999\r\n150000\r\n" in data, "… sem perdas nem ordem trocada")
    ok(n_out <= 40, "… agrupado: %d pedidos para ~1 MB em %.1f s (não um por fragmento)" % (n_out, time.time() - t))
    m = measure(pk, ag, LONG // 5 if LONG else 9)
    ok(m["req"] <= m["secs"] / HOLD + 3, "sessão aberta sem actividade: só o long-poll (%s)" % fmt(m))
    ok(m["threads"] <= 4 and m["cpu_pct"] < 1.0, "… 1 thread por sessão e CPU baixo (%d threads, %.2f%%)" % (m["threads"], m["cpu_pct"]))

    # 4. sessão «zombie»: a shell termina mas um processo em fundo mantém o PTY aberto; PK antigo pede o fecho em ciclo
    pk.type(1, "setsid sleep 3001 & exit\n")
    ok(wait_for(lambda: pk.sessions[1]["status"] == "closed", 8),
       "shell terminou com um processo de fundo a segurar o PTY: sessão fechada (%s)" % pk.sessions[1]["info"])
    pk.open_session(2)
    ok(wait_for(lambda: len(pk.out(2)) > 0, 8), "sessão 2 aberta")
    pk.type(2, "trap '' HUP TERM; setsid sleep 3001 &\n")
    time.sleep(1)
    pk.mode = "legacy"
    t0 = time.time()
    pk.close(2)
    closed = wait_for(lambda: pk.sessions[2]["status"] == "closed", 10)
    ok(closed, "fecho pedido com a shell a ignorar HUP/TERM: terminada em %.1f s (%s)" % (time.time() - t0, pk.sessions[2]["info"]))
    m = measure(pk, ag, 6)
    pk.mode = "normal"
    ok(m["req"] <= 6 / 2.0 + 2, "PK antigo (fechos acordam sempre o long-poll): sem ciclo apertado (%s)" % fmt(m))
    ok(wait_for(lambda: ag.threads() <= 3, 5), "threads de volta ao mínimo depois do fecho (%d)" % ag.threads())
    subprocess.run(["pkill", "-f", "sleep 3001"], stderr=subprocess.DEVNULL)

    # 5. abrir/fechar muitas sessões: sem acumular threads
    for sid in range(10, 30):
        pk.open_session(sid)
        wait_for(lambda: len(pk.out(sid)) > 0, 5)
        pk.close(sid)
    ok(wait_for(lambda: all(pk.sessions[s]["status"] == "closed" for s in range(10, 30)), 20), "20 sessões abertas e fechadas")
    ok(wait_for(lambda: ag.threads() <= 3, 6), "sem acumulação de threads (%d)" % ag.threads())

    # 6. PK indisponível (HTTP 503 e depois ligação recusada): recuo exponencial com jitter e recuperação
    pk.mode = "503"
    m = measure(pk, ag, 14)
    ok(2 <= m["req"] <= 7, "PK com erro 503 durante 14 s: %d tentativas (recuo 1, 2, 4, 8 s × jitter)" % m["req"])
    pk.mode = "normal"
    t0 = time.time()
    with pk.cv:
        p0 = len(pk.polls)
    ok(wait_for(lambda: len(pk.polls) > p0, 20), "recupera depois do 503 em %.1f s" % (time.time() - t0))
    srv.stop()
    time.sleep(12)
    srv.start()
    t0 = time.time()
    with pk.cv:
        p0 = len(pk.polls)
    ok(wait_for(lambda: len(pk.polls) > p0, 25), "recupera depois de 12 s com ligação recusada em %.1f s" % (time.time() - t0))
    log = ag.log()
    ok("Estado: PK indisponível" in log and "Ligação ao PK restabelecida" in log and "Estado: inactivo" in log,
       "estados inactivo / sessão activa / PK indisponível registados no log")
    ok(log.count("Sem ligação ao PK") <= 6, "log sem uma linha por tentativa (%d)" % log.count("Sem ligação ao PK"))
    pk.open_session(40)
    ok(wait_for(lambda: len(pk.out(40)) > 0, 8), "depois da falha: nova sessão abre normalmente")
    pk.close(40)
    wait_for(lambda: pk.sessions[40]["status"] == "closed", 8)

    # 7. actualização automática: mantém o emparelhamento (agent.json) e o processo (execv)
    with open(AGENT, "rb") as f:
        code = f.read().replace(b'VERSION = "1.2"', b'VERSION = "1.2.9"', 1)
    pid = ag.p.pid
    with pk.cv:
        p0 = len(pk.polls)
        pk.update = ("1.2.9", code)
    ok(wait_for(lambda: any(b.get("version") == "1.2.9" for _, b in pk.polls[p0:]), 15), "actualizado: o agente novo reporta v1.2.9")
    pk.update = None
    with open(os.path.join(ag.cfg_dir, "agent.json")) as f:
        ok(json.load(f)["token"] == TOKEN, "o emparelhamento (token em agent.json) mantém-se")
    ok(ag.p.pid == pid and ag.p.poll() is None and os.path.exists(ag.script + ".bak"),
       "mesmo processo (execv, o systemd não vê reinício) e cópia .bak da versão anterior")
    pk.open_session(50)
    ok(wait_for(lambda: len(pk.out(50)) > 0, 8), "depois da actualização: a shell abre")
    pk.close(50)
    wait_for(lambda: pk.sessions[50]["status"] == "closed", 8)

    # 8. revogado → sai com o código 3 (o systemd não volta a arrancar)
    pk.revoked = True
    ag.p.wait(HOLD + 15) if wait_for(lambda: ag.p.poll() is not None, HOLD + 15) else None
    ok(ag.p.poll() == 3, "token revogado: o agente termina com o código 3 (%s)" % ag.p.poll())


if __name__ == "__main__":
    main()
