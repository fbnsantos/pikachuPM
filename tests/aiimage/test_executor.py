#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Executor genérico de tarefas (pkagent_executor + pkagent_tasks + pkagent_runner) com o pacote pkdemo real.

Corre os processos a sério (sem PK): validação dos parâmetros, stdout/stderr separados, progresso estruturado,
timeout, cancelamento, limite de memória, admissão por recursos (várias tarefas em simultâneo), identificação
persistente (PID reutilizado / outro arranque), recuperação depois de o monitor morrer (processo vivo → monitor
retomado; terminou → código recuperado do shim), venv isolado, retoma a partir de checkpoint e Docker (se existir;
senão só a construção do comando e a indisponibilidade).
    python3 -I tests/aiimage/test_executor.py
"""
import json
import os
import shutil
import signal
import subprocess
import sys
import tempfile
import time

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
A = os.path.join(ROOT, "assets", "aiimage")
T = tempfile.mkdtemp(prefix="pk-exec-")
os.environ.update(HOME=T, PK_AIIMAGE_INSTALL_DIR=os.path.join(T, "inst"), PK_AIIMAGE_CONFIG_DIR=os.path.join(T, "cfg"),
                  PK_AIIMAGE_CPUS="2", PK_AIIMAGE_MEM_MB="4096", PYTHONDONTWRITEBYTECODE="1")
os.environ.pop("PK_AIIMAGE_BOOT_ID", None)
sys.path.insert(0, A)
import pk_aiimage_agent as boot   # noqa: E402
import pkagent_executor as ex     # noqa: E402
import pkagent_packages           # noqa: E402
import pkagent_plugins            # noqa: E402
import pkagent_storage            # noqa: E402
import pkagent_tasks as tasks     # noqa: E402

FAILS = []


def ok(cond, msg):
    print(("OK   " if cond else "FAIL ") + msg, flush=True)
    if not cond:
        FAILS.append(msg)
    return cond


def wait(fn, secs, msg):
    end = time.time() + secs
    while time.time() < end:
        try:
            v = fn()
        except Exception:
            v = None
        if v:
            return ok(True, msg)
        time.sleep(0.3)
    return ok(False, msg + " (tempo esgotado)")


def install_pkg():
    src = os.path.join(A, "packages", "pkdemo")
    meta = json.load(open(os.path.join(src, "package.json")))
    d = pkagent_packages.pdir("pkdemo", meta["version"])
    os.makedirs(d)
    shutil.copy(os.path.join(src, "pkdemo.py"), d)
    json.dump(dict(meta, product="pk-aiimage-package", files=[]), open(os.path.join(d, "manifest.json"), "w"))
    os.symlink(meta["version"], pkagent_packages.pdir("pkdemo", "current"))
    leg = pkagent_packages.pdir("legacy", "1.0.0")   # plugin antigo, sem esquema de parâmetros
    os.makedirs(leg)
    open(os.path.join(leg, "legacy.py"), "w").write("def echo(params, ctx):\n    ctx.progress(50, 'meio')\n    return {'got': params}\n")
    json.dump({"name": "legacy", "version": "1.0.0", "plugins": {"echo": {"module": "legacy", "function": "echo"}}},
              open(os.path.join(leg, "manifest.json"), "w"))
    os.symlink("1.0.0", pkagent_packages.pdir("legacy", "current"))
    bad = pkagent_packages.pdir("badpkg", "1.0.0")
    os.makedirs(bad)
    json.dump({"name": "badpkg", "version": "1.0.0", "plugins": {"sh": {"module": "x", "function": "y", "runtime": "shell"}}},
              open(os.path.join(bad, "manifest.json"), "w"))
    os.symlink("1.0.0", pkagent_packages.pdir("badpkg", "current"))
    with pkagent_packages.index_tx() as idx:
        for n, v in (("pkdemo", meta["version"]), ("legacy", "1.0.0"), ("badpkg", "1.0.0")):
            idx[n] = {"version": v, "active": True}


def job(jid):
    return tasks.load(jid)


def final(jid, secs=60):
    wait(lambda: tasks.effective(job(jid)) not in tasks.ACTIVE, secs, "%s terminou" % jid)
    return job(jid)


def run(pid, params=None, **kw):
    return pkagent_plugins.run(pid, params or {}, **kw)


def read(jid, ext):
    try:
        return open(tasks.jpath(jid, ext)).read()
    except OSError:
        return ""


def main():
    boot.set_home(T, os.environ["PK_AIIMAGE_CONFIG_DIR"])
    pkagent_storage.ensure_dirs()
    install_pkg()
    tasks.selftest()
    ex.selftest()

    # ── registo dos plugins ──
    rep = {p["id"]: p for p in pkagent_plugins.report()}
    ok(set(rep) >= {"pkdemo.cpu_burn", "pkdemo.cpu_burn_docker", "pkdemo.gpu_check", "pkdemo.file_process", "pkdemo.long_run",
                    "legacy.echo", "badpkg.sh"}, "plugins registados: %s" % sorted(rep))
    ok(rep["badpkg.sh"].get("invalid") and "badpkg.sh" not in pkagent_plugins.discover(), "runtime desconhecido → plugin inválido, não executável")
    ok(rep["pkdemo.cpu_burn"]["params"]["seconds"]["default"] == 20 and rep["pkdemo.file_process"]["runtime"] == "venv"
       and rep["pkdemo.gpu_check"]["resources"]["gpus"] == 1, "relatório com runtime, esquema e recursos")

    # ── validação dos parâmetros ──
    bad = [("pkdemo.cpu_burn", {"seconds": 0}), ("pkdemo.cpu_burn", {"seconds": "x"}), ("pkdemo.cpu_burn", {"cmd": "rm -rf /"}),
           ("pkdemo.file_process", {}), ("pkdemo.file_process", {"input": "../../etc"}), ("pkdemo.file_process", {"input": "nada"}),
           ("pkdemo.file_process", {"input": ".", "hash": "crc"}), ("pkdemo.file_process", {"input": ".", "pattern": "a;b"}),
           ("pkdemo.long_run", {"steps": 2.5})]
    for pid, p in bad:
        try:
            run(pid, p)
            ok(False, "%s %s devia ser recusado" % (pid, p))
        except ex.ParamError as e:
            ok(True, "parâmetros recusados: %s %s → %s" % (pid, json.dumps(p), e))
    ok(not [n for n in (os.listdir(boot.JOBS_DIR) if os.path.isdir(boot.JOBS_DIR) else []) if n.endswith(".json") and n.count(".") == 1], "nenhum trabalho criado com parâmetros inválidos")

    # ── CPU: stdout/stderr, progresso estruturado, resultado ──
    j1 = run("pkdemo.cpu_burn", {"seconds": 3})
    wait(lambda: (job(j1).get("progress") or {}).get("metrics", {}).get("ops_per_s"), 15, "progresso estruturado com métricas (ops/s)")
    r = final(j1)
    res = json.loads(read(j1, "result.json") or "{}")
    ok(r["status"] == "done" and r["exit_code"] == 0 and res.get("ops", 0) > 0, "cpu_burn concluído: %s ops/s" % res.get("ops_per_s"))
    ok(r["progress"]["pct"] == 100 and r["reserve"] == {"cpus": 1, "mem_mb": 128}, "progresso final 100 %% e reserva do plugin: %s" % r["reserve"])
    ok("##pk-progress" in read(j1, "log") and "plugin pkdemo.cpu_burn" in read(j1, "log") and not read(j1, "err").strip(),
       "stdout em .log (com linhas de progresso), stderr vazio em .err")
    ok(r["ident"]["pid"] == r["pid"] and r["ident"]["start"] and r["ident"]["boot"] and r["monitor"]["start"],
       "identificação persistente do processo e do monitor (pid + início + boot_id)")
    ok(r["limits"].get("cpuset") is None or len(r["limits"]["cpuset"]) == 1, "afinidade limitada às CPUs reservadas: %s" % r["limits"].get("cpuset"))
    ok(res.get("cpus_visible") and len(res["cpus_visible"]) == 1, "o plugin só vê 1 CPU: %s" % res.get("cpus_visible"))

    # plugin antigo sem esquema: aceita o objecto; erro do plugin → stderr
    j2 = run("legacy.echo", {"qualquer": [1, 2]})
    r = final(j2)
    ok(r["status"] == "done" and json.loads(read(j2, "result.json")) == {"got": {"qualquer": [1, 2]}}, "plugin sem esquema continua a funcionar")
    j3 = run("pkdemo.long_run", {"steps": 3, "step_secs": 0.2, "fail_at": 2})
    r = final(j3)
    ok(r["status"] == "failed" and r["exit_code"] == 1 and "falha de demonstração" in read(j3, "err"), "exceção do plugin → failed, traceback no stderr")

    # ── várias tarefas em simultâneo, admissão por recursos (2 CPUs) ──
    a = run("pkdemo.cpu_burn", {"seconds": 6})
    b = run("pkdemo.cpu_burn", {"seconds": 6})
    wait(lambda: job(a)["status"] == "running" and job(b)["status"] == "running", 10, "duas tarefas de CPU a correr ao mesmo tempo")
    ca, cb = job(a)["limits"].get("cpuset"), job(b)["limits"].get("cpuset")
    ok(ca != cb or ca is None, "CPUs diferentes para cada uma: %s / %s" % (ca, cb))
    try:
        run("pkdemo.cpu_burn", {"seconds": 1})
        ok(False, "3.ª tarefa devia ser recusada (sem CPUs livres)")
    except tasks.Refused as e:
        ok("CPUs insuficientes" in str(e), "3.ª tarefa recusada: %s" % e)
    cap = tasks.capacity()
    ok(cap["cpus_free"] == 0 and cap["jobs"] == 2, "capacidade: %s" % cap)
    final(a)
    final(b)
    ok(tasks.capacity()["cpus_free"] == 2, "recursos libertados no fim")

    # ── timeout ──
    j4 = run("pkdemo.long_run", {"steps": 100, "step_secs": 0.5}, timeout=3)
    r = final(j4, 60)
    ok(r["status"] == "failed" and r.get("timed_out") and r["stop_reason"] == "timeout" and "tempo limite" in read(j4, "err"),
       "timeout → failed/timed_out (%s)" % r["exit_code"])

    # ── cancelamento: SIGTERM, o plugin grava o checkpoint (finally) ──
    j5 = run("pkdemo.long_run", {"steps": 100, "step_secs": 0.3})
    wait(lambda: (job(j5).get("progress") or {}).get("step", 0) >= 2, 20, "long_run a avançar")
    tasks.stop(j5)
    r = final(j5, 40)
    st = json.load(open(os.path.join(r["workdir"], "state.json")))
    ok(r["status"] == "failed" and r.get("cancelled") and r["stop_reason"] == "cancelled" and r["exit_code"] == 143,
       "cancelamento → failed/cancelled, código 143")
    ok(2 <= st["step"] < 100 and "checkpoint gravado" in read(j5, "log"), "checkpoint gravado ao parar (passo %s)" % st["step"])
    ok((r.get("ended") or 0) - (r.get("stopping") or 0) < 10, "parou dentro do período de graça (sem SIGKILL)")

    # ── retoma a partir do checkpoint (como numa recuperação do Job Manager) ──
    j6 = run("pkdemo.long_run", {"steps": st["step"] + 2, "step_secs": 0.2},
             meta={"djob": {"uuid": None, "run_id": "r" * 32, "resume": {"run_id": "x" * 32, "workdir": r["workdir"]}}})
    final(j6)
    ok(json.loads(read(j6, "result.json")).get("resumed_from") is None, "outro nº de passos → não retoma o checkpoint antigo")
    j6 = run("pkdemo.long_run", {"steps": 100, "step_secs": 0.1},
             meta={"djob": {"run_id": "r" * 32, "resume": {"run_id": "x" * 32, "workdir": r["workdir"]}}})
    r6 = final(j6)
    ok(r6["status"] == "done" and json.loads(read(j6, "result.json")).get("resumed_from") == st["step"], "retoma no passo %s do checkpoint" % st["step"])

    # ── memória partilhada entre processos (workers do DataLoader): conta uma vez ──
    c = subprocess.Popen([sys.executable, "-c", "import os, time\nb = bytearray(os.urandom(1 << 20)) * 200\n"
                          "for i in range(4):\n    if os.fork() == 0:\n        sum(b[::4096]); time.sleep(60); os._exit(0)\n"
                          "time.sleep(2); print('ok', flush=True); time.sleep(60)"], stdout=subprocess.PIPE, start_new_session=True)
    try:
        c.stdout.readline()
        rss, pss = tasks.session_mem_mb(c.pid, 1 << 30), tasks.session_mem_mb(c.pid, 400)
        ok(rss > 900 and 200 <= pss < 300, "5 processos a partilhar 200 MB: a soma do RSS dá %d MB, a memória real é %d MB" % (rss, pss))
    finally:
        os.killpg(c.pid, signal.SIGKILL)
        c.wait()

    # ── limite de memória ──
    j7 = run("pkdemo.long_run", {"steps": 50, "step_secs": 0.5, "mem_mb": 400})
    r = final(j7, 60)
    ok(r["status"] == "failed" and r.get("mem_exceeded") and r.get("mem_used_mb", 0) > 400 and "memória excedida" in read(j7, "err"),
       "memória acima da reserva (128 MB) → parado: %s" % read(j7, "err").strip().splitlines()[-2:])

    # ── recuperação: o monitor morre, o processo continua → novo monitor ──
    j8 = run("pkdemo.long_run", {"steps": 12, "step_secs": 0.5})
    wait(lambda: job(j8)["status"] == "running" and job(j8).get("pid"), 10, "long_run a correr")
    m = job(j8)["monitor"]["pid"]
    os.kill(m, signal.SIGKILL)
    wait(lambda: not tasks.alive(job(j8)["monitor"]), 5, "monitor morto (SIGKILL)")
    ok(tasks.alive(job(j8)["ident"]), "o processo do trabalho continua vivo sem monitor")
    acts = dict(tasks.recover())
    ok(acts.get(j8) == "adopted", "recover() retoma o monitor: %s" % acts)
    wait(lambda: tasks.alive(job(j8).get("monitor")) and job(j8)["monitor"]["pid"] != m, 5, "novo monitor com identificação própria")
    ok(dict(tasks.recover()).get(j8) is None, "recover() repetido não adopta duas vezes")
    r = final(j8, 30)
    ok(r["status"] == "done" and r["exit_code"] == 0 and r.get("adopted") and (r["progress"] or {}).get("pct") == 100,
       "terminou com o monitor retomado (código 0, progresso 100 %%): %s" % {k: r.get(k) for k in ("status", "exit_code", "adopted", "progress")})

    # ── o monitor morre e o trabalho termina sem monitor → código recuperado do shim ──
    j9 = run("pkdemo.long_run", {"steps": 4, "step_secs": 0.5, "fail_at": 3})
    wait(lambda: job(j9).get("pid"), 10, "a correr")
    os.kill(job(j9)["monitor"]["pid"], signal.SIGKILL)
    wait(lambda: os.path.exists(tasks.jpath(j9, "exit")), 20, "o shim gravou o código de saída")
    ok(tasks.effective(job(j9)) == "failed" and job(j9)["status"] == "running", "estado efectivo já é failed (registo ainda diz running)")
    acts = dict(tasks.recover())
    r = job(j9)
    ok(acts.get(j9) == "finished" and r["status"] == "failed" and r["exit_code"] == 1 and r.get("recovered"),
       "recover() fecha o registo com o código 1 do shim")

    # ── shim morto (SIGKILL ao pid do trabalho) → o comando morre também (PDEATHSIG) → lost ──
    j10 = run("pkdemo.long_run", {"steps": 100, "step_secs": 0.5})
    wait(lambda: job(j10).get("pid"), 10, "a correr")
    kids = subprocess.run(["pgrep", "-P", str(job(j10)["pid"])], stdout=subprocess.PIPE, universal_newlines=True).stdout.split()
    os.kill(job(j10)["pid"], signal.SIGKILL)
    r = final(j10, 20)
    ok(r["status"] == "lost", "processo morto por sinal externo → lost (o Job Manager reporta interrupted)")
    time.sleep(0.5)
    ok(kids and not [k for k in kids if os.path.exists("/proc/%s" % k)], "o comando do plugin não ficou órfão: %s" % kids)

    # ── SIGTERM ao monitor sem pedido de cancelamento (ex.: paragem do serviço): o trabalho continua ──
    j11 = run("pkdemo.long_run", {"steps": 6, "step_secs": 0.5})
    wait(lambda: job(j11).get("pid"), 10, "a correr")
    os.kill(job(j11)["monitor"]["pid"], signal.SIGTERM)
    wait(lambda: job(j11).get("detached_at"), 5, "monitor saiu sem parar o trabalho")
    ok(tasks.alive(job(j11)["ident"]) and tasks.effective(job(j11)) == "running", "o trabalho continua a correr")
    ok(dict(tasks.recover()).get(j11) == "adopted", "e é retomado pelo recover()")
    r = final(j11, 30)
    ok(r["status"] == "done", "terminou normalmente")

    # ── identificação persistente: PID reutilizado / outro arranque do servidor ──
    me = tasks.ident(os.getpid())
    ok(tasks.alive(me) and not tasks.alive(dict(me, start=me["start"] + 7)) and not tasks.alive(dict(me, boot="outro")),
       "PID vivo mas com outro início ou outro boot_id → não é o mesmo processo")
    fake = {"id": "fake-reboot", "name": "x", "status": "running", "pid": os.getpid(), "ident": dict(me, boot="antes-do-reinicio"),
            "monitor": dict(tasks.ident(1), boot="antes-do-reinicio"), "started": int(time.time()) - 500, "runtime": {"type": "process"}}
    tasks.save(fake)
    ok(tasks.effective(tasks.load("fake-reboot")) == "lost", "registo de antes de um reinício (PIDs reutilizados) → lost")
    ok(dict(tasks.recover()).get("fake-reboot") == "lost" and tasks.load("fake-reboot")["status"] == "lost", "recover() fecha-o como lost")

    # ── venv isolado + processamento de ficheiros com retoma ──
    ds = os.path.join(pkagent_storage.area("datasets"), "demo")
    os.makedirs(os.path.join(ds, "sub"))
    for i in range(30):
        open(os.path.join(ds, "sub" if i % 3 else "", "f%02d.txt" % i), "w").write("linha\n" * (i + 1))
    open(os.path.join(ds, "img.bin"), "wb").write(b"\x00\x01" * 100)
    j12 = run("pkdemo.file_process", {"input": "demo", "pattern": "*.txt", "throttle_ms": 150})
    wait(lambda: (job(j12).get("progress") or {}).get("step", 0) >= 5, 60, "file_process a avançar (passo/total)")
    ok(os.path.exists(ex.venv_python("pkdemo")), "ambiente virtual pkdemo criado em data/envs (sem rede)")
    ok(os.path.join("envs", "pkdemo", "bin", "python") in read(j12, "log"), "o plugin corre com o Python do venv")
    tasks.stop(j12)
    r = final(j12, 30)
    st = json.load(open(os.path.join(r["workdir"], "state.json")))
    ok(r.get("cancelled") and 5 <= st["done"] < 30, "parado a meio (%s/30)" % st["done"])
    j13 = run("pkdemo.file_process", {"input": "demo", "pattern": "*.txt"},
              meta={"djob": {"run_id": "s" * 32, "resume": {"run_id": "t" * 32, "workdir": r["workdir"]}}})
    r = final(j13, 60)
    res = json.loads(read(j13, "result.json") or "{}")
    rows = open(res.get("manifest") or os.devnull).read().strip().splitlines()
    ok(r["status"] == "done" and res.get("resumed") and res["files"] == 30 and len(rows) == 31 and res["text_lines"] == sum(range(1, 31)),
       "retomou e processou os 30 ficheiros (manifest.csv com %d linhas)" % len(rows))

    # ── GPU: sem GPU atribuída → recusado; com nvidia-smi simulado → verificação ──
    try:
        run("pkdemo.gpu_check", {})
        ok(False, "gpu_check sem GPU atribuída devia ser recusado")
    except tasks.Refused as e:
        ok("GPU" in str(e), "gpu_check sem GPU atribuída → recusado (%s)" % e)
    fb = os.path.join(T, "fakebin")
    os.makedirs(fb)
    with open(os.path.join(fb, "nvidia-smi"), "w") as f:
        f.write("#!/bin/sh\necho '0, GPU-aaaa, Fake GPU, 24576, 1200, 41, 7'\necho '1, GPU-bbbb, Fake GPU, 24576, 10, 35, 0'\n")
    os.chmod(os.path.join(fb, "nvidia-smi"), 0o755)
    old = os.environ["PATH"]
    os.environ["PATH"] = fb + os.pathsep + old
    j14 = run("pkdemo.gpu_check", {"seconds": 2, "load": False}, reserve={"gpus": [1]})
    r = final(j14, 30)
    os.environ["PATH"] = old
    res = json.loads(read(j14, "result.json") or "{}")
    ok(r["status"] == "done" and [g["index"] for g in res.get("gpus", [])] == [1] and res.get("cuda_visible_devices") == "1",
       "gpu_check vê só a GPU atribuída (CUDA_VISIBLE_DEVICES=1): %s" % [g.get("name") for g in res.get("gpus", [])])
    ok(r["reserve"].get("gpus") == [1], "GPU 1 reservada durante a tarefa")
    j15 = run("pkdemo.gpu_check", {"seconds": 1}, reserve={"gpus": [0]})
    r = final(j15, 30)
    ok(r["status"] == "failed" and "sem acesso às GPUs" in read(j15, "err"), "sem nvidia-smi → falha com o motivo")

    # ── Docker ──
    p = pkagent_plugins.discover()["pkdemo.cpu_burn_docker"]
    di = ex.docker_info()
    os.makedirs(os.path.join(T, "w"), exist_ok=True)
    cmd, rt, rspec = ex._docker_cmd("jid-x", p, p["exec"], {"cpus": 1, "mem_mb": 256, "gpus": [0]},
                                    {"params": {"seconds": 5}, "resume": None}, os.path.join(T, "w"), os.path.join(A, "pkagent_runner.py"))
    s = " ".join(cmd)
    ok(cmd[:3] == ["docker", "run", "-d"] and "--network none" in s and "--cap-drop ALL" in s and "no-new-privileges" in s
       and "--memory 256m" in s and "--cpus 1" in s and "--gpus device=0" in s and "target=/pk/pkg,readonly" in s
       and cmd[-4:] == ["python:3.12-slim", "python3", "/pk/runner.py", "/pk/spec.json"] and rt["container"] == "pk-job-jid-x",
       "comando docker: sem rede, sem capacidades, limites, GPU, montagens só-leitura, comando fixo")
    ok(rspec["workdir"] == "/pk/work" and rspec["result_path"] == "/pk/work/result.json" and rspec["agent_dir"] is None, "spec dentro do contentor")
    if di["ok"]:
        j16 = run("pkdemo.cpu_burn_docker", {"seconds": 3})
        r = final(j16, 300)
        res = json.loads(read(j16, "result.json") or "{}")
        ok(r["status"] == "done" and res.get("ops", 0) > 0 and r["runtime"]["type"] == "docker", "cpu_burn no Docker concluído: %s" % res.get("ops_per_s"))
        ok(tasks.container_state(r["runtime"]["container"]) is None, "contentor removido no fim")
    else:
        ok(rep["pkdemo.cpu_burn_docker"]["unavailable"], "sem Docker: plugin reportado como indisponível (%s)" % rep["pkdemo.cpu_burn_docker"]["unavailable"])
        try:
            run("pkdemo.cpu_burn_docker", {})
            ok(False, "devia ser recusado sem Docker")
        except ex.RuntimeUnavailable as e:
            ok(True, "sem Docker → recusado: %s" % e)
        print("(Docker indisponível aqui: execução real em contentor não testada)")

    # ── sockets do multiprocessing com uma pasta de trabalho comprida (DataLoader do PyTorch) ──
    d = os.path.join(T, "sock")
    pk, wd = os.path.join(d, "pkg"), os.path.join(d, "w" * max(1, 77 - len(d) - 1))
    os.makedirs(pk)
    os.makedirs(wd)
    with open(os.path.join(pk, "pksock.py"), "w") as f:
        f.write("import multiprocessing as mp, os, stat, tempfile\n"
                "from multiprocessing import resource_sharer, util\n"
                "def child(q, fd):\n    q.put([util.get_temp_dir(), os.read(fd.detach(), 2).decode()])\n"
                "def run(p, ctx):\n    out = {}\n    for m in ('fork', 'spawn'):\n        c = mp.get_context(m)\n        q = c.Queue()\n"
                "        r, w = os.pipe()\n        os.write(w, b'ok')\n        k = c.Process(target=child, args=(q, resource_sharer.DupFd(r)))\n"
                "        k.start()\n        out[m] = q.get(timeout=30)\n        k.join()\n"
                "    t = util.get_temp_dir()\n    return dict(out, dir=t, mode=stat.S_IMODE(os.stat(t).st_mode), tmp=tempfile.gettempdir())\n")
    with open(os.path.join(d, "s.json"), "w") as f:
        json.dump({"module": "pksock", "function": "run", "package_dir": pk, "workdir": wd, "result_path": os.path.join(d, "r.json"), "params": {}}, f)
    r = subprocess.run([sys.executable, "-I", os.path.join(A, "pkagent_runner.py"), os.path.join(d, "s.json")], env=dict(os.environ, TMPDIR=wd),
                       stdout=subprocess.PIPE, stderr=subprocess.STDOUT, universal_newlines=True, timeout=120)
    ok(r.returncode == 0, "sockets: o plugin corre com uma pasta de %d caracteres %s" % (len(wd), r.stdout[-300:] if r.returncode else ""))
    if r.returncode == 0:
        with open(os.path.join(d, "r.json")) as f:
            res = json.load(f)
        ok(len(wd) + 32 > 107 and res["dir"].startswith("/tmp/pkmp-") and res["mode"] == 0o700, "sockets numa pasta curta e privada: %s" % res["dir"])
        ok(res["fork"] == res["spawn"] == [res["dir"], "ok"], "descritores passam entre processos (fork e spawn)")
        ok(res["tmp"] == wd and not os.path.exists(res["dir"]), "os outros temporários ficam na pasta de trabalho e a dos sockets é apagada")

    # ── manutenção ──
    with boot.state_tx() as st_:
        st_["maintenance"] = {"on": True, "note": "teste"}
    try:
        run("pkdemo.cpu_burn", {})
        ok(False, "em manutenção devia recusar")
    except tasks.Maintenance:
        ok(True, "em manutenção → recusado")
    with boot.state_tx() as st_:
        st_["maintenance"] = {"on": False}
    ok(not tasks.running_jobs(), "nenhum trabalho ficou a correr")


if __name__ == "__main__":
    try:
        main()
    finally:
        for j in tasks.running_jobs():
            try:
                tasks.stop(j["id"], force=True)
            except Exception:
                pass
        shutil.rmtree(T, ignore_errors=True)
    print("\n%d falha(s)" % len(FAILS))
    sys.exit(1 if FAILS else 0)
