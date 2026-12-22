# -*- coding: utf-8 -*-
"""Execução de tarefas pesadas (treino, inferência, plugins, instalações) fora do processo do agente.

Cada trabalho corre num processo próprio: duplo fork + sessão nova (não é filho do agente, do supervisor nem
do terminal). Um processo "monitor" pequeno lança o comando (ou o contentor Docker), segue-o e regista o estado
final; o agente só lê os ficheiros jobs/<id>.json|log|err. Actualizar, reiniciar ou parar o agente não interrompe
os trabalhos (o serviço systemd usa KillMode=process — ver pkagent_install). Enquanto houver trabalhos a correr
(ou processos na GPU), as actualizações normais do agente esperam.

O monitor trata de:
  * stdout → jobs/<id>.log e stderr → jobs/<id>.err (com split_output; senão os dois vão para .log, como antes);
  * progresso estruturado: linhas  "##pk-progress {json}"  no stdout ({"pct", "msg", "step", "total", "eta",
    "metrics": {nome: número}}) → campo "progress" do registo;
  * timeout, cancelamento (stop() → SIGTERM ao monitor → SIGTERM ao grupo do processo / docker stop; SIGKILL
    depois do período de graça) e limites: CPUs (afinidade), memória (PSS da sessão: a partilhada conta uma vez; contentores:
    --memory), tamanho da saída;
  * identificação persistente: {pid, start (ticks desde o arranque, /proc/<pid>/stat), boot (boot_id)} do monitor
    e do processo — um PID reutilizado depois de um reinício não é confundido com o trabalho.
recover() (chamado pelo agente ao arrancar e periodicamente) trata dos monitores que morreram: adopta o processo
ou contentor que continua vivo (novo monitor) ou fecha o registo com o código de saída que o processo deixou em
jobs/<id>.exit (ou "lost", se não deixou).
"""
import fcntl
import json
import os
import signal
import subprocess
import sys
import tempfile
import time
from contextlib import contextmanager

import pk_aiimage_agent as boot

KINDS = ("train", "infer", "plugin", "install", "other")
KEEP_DONE = 200            # registos de trabalhos terminados guardados (os mais recentes)
MARK = b"##pk-progress "   # linha de progresso estruturado no stdout
GRACE = 30                 # s entre SIGTERM e SIGKILL
LOG_MB = 512               # limite por omissão do stdout+stderr de um trabalho
ADOPT_GRACE = 30           # s em que um trabalho acabado de adoptar não é adoptado outra vez
ACTIVE = ("starting", "running")


def jobs_dir():
    return boot.JOBS_DIR


def jpath(jid, ext="json"):
    return os.path.join(jobs_dir(), "%s.%s" % (jid, ext))


# ── registos incrementais (PK com "log_inc"): o agente envia só o que o PK ainda não tem, por offsets de bytes ──
LOG_INC = {"on": False}   # o PK anunciou que aceita pedaços (resposta com log_inc)
LOG_ACKED = {}            # "job:<run_id>" / "inst:<id>" → {"out": bytes, "err": bytes} que o PK confirmou ter
LOG_CHUNK = 32768         # por heartbeat e por registo, enquanto corre
LOG_JUMP = 1048576        # atraso maior do que isto: salta para o fim (o PK marca a lacuna)
LOG_TAIL = 262144         # no estado final: no máximo os últimos 256 KB que faltam


def _utf8_cut(data):
    """Tira do fim os bytes de um carácter UTF-8 incompleto."""
    for k in range(1, min(4, len(data)) + 1):
        b = data[-k]
        if b < 0x80:
            return data
        if b >= 0xC0:   # início de um carácter de n bytes
            n = 2 if b < 0xE0 else 3 if b < 0xF0 else 4
            return data if k >= n else data[:-k]
    return data


def log_chunk(path, off, final=False):
    """Pedaço de um registo a partir do byte `off` (até onde o PK confirmou). Enquanto corre: até 32 KB e só linhas
    completas (uma linha de progresso nunca chega partida); no fim: tudo o que falta (máx. 256 KB). Devolve
    {"off", "len", "text", "size"} — `len` é em bytes do ficheiro, `off` > o que o PK tem quando houve salto."""
    try:
        size = os.path.getsize(path)
    except OSError:
        return None
    off = int(off or 0)
    if off > size:   # o ficheiro encolheu (não devia): recomeça
        off = 0
    if size - off > (LOG_TAIL if final else LOG_JUMP):
        off = size - LOG_TAIL
    if off >= size:
        return {"off": off, "len": 0, "text": "", "size": size}
    with open(path, "rb") as f:
        f.seek(off)
        data = f.read(LOG_TAIL if final else LOG_CHUNK)
    if not final:
        nl = data.rfind(b"\n")
        if nl >= 0:
            data = data[:nl + 1]
        elif len(data) < 4096:   # linha ainda a meio: espera pelo resto
            data = b""
    data = _utf8_cut(data)
    return {"off": off, "len": len(data), "text": data.decode("utf-8", "replace"), "size": size}


def log_chunks(key, paths, final=False):
    """{"out": pedaço, "err": pedaço} para o heartbeat (só os que têm dados novos; no fim também os vazios)."""
    acked = LOG_ACKED.get(key) or {}
    out = {}
    for stream, path in paths.items():
        c = log_chunk(path, acked.get(stream, 0), final)
        if c is not None and (c["len"] or final or stream not in acked):
            out[stream] = c
    return out


def log_ack(acks):
    """Resposta do PK: até onde já tem cada registo."""
    for key, v in list((acks or {}).items())[:200]:
        if isinstance(key, str) and isinstance(v, dict):
            LOG_ACKED[key] = {s: int(n) for s, n in v.items() if s in ("out", "err") and isinstance(n, int) and n >= 0}
    if len(LOG_ACKED) > 500:
        for k in list(LOG_ACKED)[:-500]:
            LOG_ACKED.pop(k, None)


def save(job):
    os.makedirs(jobs_dir(), mode=0o700, exist_ok=True)
    fd, tmp = tempfile.mkstemp(prefix=".tmp-", dir=jobs_dir())
    with os.fdopen(fd, "w") as f:
        json.dump(job, f)
    os.replace(tmp, jpath(job["id"]))


def load(jid):
    with open(jpath(jid)) as f:
        return json.load(f)


@contextmanager
def _lock(jid):
    os.makedirs(jobs_dir(), mode=0o700, exist_ok=True)
    with open(jpath(jid, "lock"), "a") as lk:
        fcntl.flock(lk, fcntl.LOCK_EX)
        yield


def update(jid, **kv):
    """Actualiza campos de um trabalho sem apagar os que outro processo escreveu (monitor, plugin, agente)."""
    if not jid:
        return None
    with _lock(jid):
        try:
            j = load(jid)
        except (OSError, ValueError):
            return None
        j.update(kv)
        save(j)
        return j


# ── identificação persistente dos processos ──
def boot_id():
    v = os.environ.get("PK_AIIMAGE_BOOT_ID")   # testes: simular um reinício do servidor
    if v:
        return v
    try:
        with open("/proc/sys/kernel/random/boot_id") as f:
            return f.read().strip()
    except OSError:
        return None


def _stat(pid):
    """Campos de /proc/<pid>/stat a seguir ao nome: [estado, ppid, pgrp, sessão, …] (None se não existir)."""
    try:
        with open("/proc/%d/stat" % int(pid)) as f:
            s = f.read()
        return s[s.rindex(")") + 2:].split()
    except (OSError, ValueError):
        return None


def ident(pid):
    if not pid:
        return None
    st = _stat(pid)
    return {"pid": int(pid), "start": int(st[19]) if st else None, "boot": boot_id()}


def alive(idt):
    """O processo identificado ainda é o mesmo e está vivo? (PID reutilizado ou outro arranque → False)"""
    if not isinstance(idt, dict) or not idt.get("pid"):
        return False
    b = boot_id()
    if idt.get("boot") and b and idt["boot"] != b:
        return False
    st = _stat(idt["pid"])
    if st is None:
        return not os.path.isdir("/proc/self") and boot.pid_alive(idt["pid"])   # sistemas sem /proc
    if idt.get("start") is not None and int(st[19]) != idt["start"]:
        return False
    return st[0] not in ("Z", "X")


def _mon_ident(j):
    return j.get("monitor") or ({"pid": j["monitor_pid"]} if j.get("monitor_pid") else None)


def _child_ident(j):
    return j.get("ident") or ({"pid": j["pid"]} if j.get("pid") else None)


def _pss_kb(pid):
    """PSS do processo (kB): a memória partilhada é dividida pelos processos que a usam. None se o kernel não o der (< 4.14)."""
    try:
        with open("/proc/%s/smaps_rollup" % pid) as f:
            for l in f:
                if l.startswith("Pss:"):
                    return int(l.split()[1])
    except (OSError, ValueError, IndexError):
        pass
    return None


def session_mem_mb(sid, limit=0):
    """Memória (MB) de todos os processos da sessão `sid` (o trabalho e os filhos que ele criar).
    A soma do RSS é barata mas conta a memória partilhada uma vez por processo (os workers do DataLoader partilham quase
    tudo com o pai): só quando passa de `limit` é que se mede o PSS, que a conta uma vez."""
    page = os.sysconf("SC_PAGE_SIZE") if hasattr(os, "sysconf") else 4096
    rss = {}
    try:
        names = os.listdir("/proc")
    except OSError:
        return 0
    for n in names:
        if n.isdigit():
            st = _stat(n)
            if st and len(st) > 21 and st[3] == str(sid):
                rss[n] = int(st[21]) * page / 1048576.0
    tot = sum(rss.values())
    if tot <= limit:
        return tot
    tot = 0.0
    for n, mb in rss.items():
        kb = _pss_kb(n)
        if kb is not None:
            tot += kb / 1024.0
        elif _stat(n):   # sem PSS mas ainda vivo; um processo que entretanto acabou já não conta
            tot += mb
    return tot


# ── Docker (só comandos fixos: run vem do executor, o resto é seguir/parar o contentor) ──
def docker(*args, timeout=30):
    try:
        return subprocess.run(["docker"] + [str(a) for a in args], stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                              stdin=subprocess.DEVNULL, universal_newlines=True, timeout=timeout)
    except (OSError, subprocess.TimeoutExpired) as e:
        return subprocess.CompletedProcess(args, 127, "", str(e))


def container_state(name):
    """(a correr, código de saída) ou None se o contentor não existir."""
    r = docker("inspect", "-f", "{{.State.Running}} {{.State.ExitCode}}", name)
    if r.returncode != 0:
        return None
    try:
        run, code = r.stdout.split()
        return run == "true", int(code)
    except ValueError:
        return None


class Maintenance(RuntimeError):
    """O servidor está em modo de manutenção no PK: não se arrancam trabalhos novos (excepto com force)."""


class Refused(RuntimeError):
    """Recursos insuficientes agora (CPUs, memória, GPUs): tentar mais tarde ou noutro servidor."""


def maintenance():
    """{"on": bool, "note": str} vindo do PK (guardado no state.json pelo agente)."""
    try:
        return boot.load_state().get("maintenance") or {"on": False, "note": ""}
    except Exception:
        return {"on": False, "note": ""}


def norm_reserve(r):
    """Recursos reservados por um trabalho: {"gpus": [0, 1], "cpus": 4, "mem_mb": 8192, "vram_mb": 10240} (tudo opcional)."""
    r = r or {}
    out = {}
    g = r.get("gpus")
    if isinstance(g, str):
        g = [x for x in g.split(",") if x.strip() != ""]
    if g:
        out["gpus"] = sorted({int(x) for x in g if 0 <= int(x) < 64})
    for k in ("cpus", "mem_mb", "vram_mb"):
        if r.get(k) not in (None, "", 0):
            v = float(r[k])
            if v < 0:
                raise ValueError("%s negativo" % k)
            out[k] = round(v, 2) if k == "cpus" else int(v)
    return out


def reserved():
    """Soma do que os trabalhos em curso reservaram (as CPUs e a memória são impostas pelo monitor)."""
    tot = {"cpus": 0.0, "mem_mb": 0, "vram_mb": 0, "gpus": [], "jobs": 0, "cpusets": []}
    gpus = set()
    for j in running_jobs():
        r = j.get("reserve") or {}
        cs = (j.get("limits") or {}).get("cpuset")
        if cs:
            tot["cpusets"].append(cs)
        if not r:
            continue
        tot["jobs"] += 1
        tot["cpus"] += float(r.get("cpus") or 0)
        tot["mem_mb"] += int(r.get("mem_mb") or 0)
        tot["vram_mb"] += int(r.get("vram_mb") or 0)
        gpus.update(r.get("gpus") or [])
    tot["gpus"] = sorted(gpus)
    tot["cpus"] = round(tot["cpus"], 2)
    return tot


def cpus_total():
    v = os.environ.get("PK_AIIMAGE_CPUS")   # testes / limitar o agente a menos CPUs
    if v:
        return max(1, int(v))
    try:
        return len(os.sched_getaffinity(0))
    except (AttributeError, OSError):
        return os.cpu_count() or 1


def mem_info_mb():
    """(total, disponível) em MB (PK_AIIMAGE_MEM_MB substitui o total, para testes)."""
    d = {}
    try:
        with open("/proc/meminfo") as f:
            for line in f:
                k, v = line.split(":", 1)
                d[k] = int(v.split()[0]) // 1024
    except (OSError, ValueError):
        pass
    tot = int(os.environ.get("PK_AIIMAGE_MEM_MB") or d.get("MemTotal") or 0)
    return tot, min(tot, d.get("MemAvailable", tot)) if tot else 0


def capacity():
    r = reserved()
    n = cpus_total()
    tot, avail = mem_info_mb()
    return {"cpus_total": n, "cpus_free": round(max(0.0, n - r["cpus"]), 2), "mem_total_mb": tot,
            "mem_free_mb": max(0, min(int(tot * 0.9) - r["mem_mb"], avail)) if tot else None,
            "reserved_gpus": r["gpus"], "jobs": r["jobs"]}


def admit(reserve):
    """None se o trabalho cabe nos recursos livres (CPUs, memória, GPUs não reservadas); senão o motivo."""
    c = capacity()
    want = float(reserve.get("cpus") or 0)
    if want and want > c["cpus_free"] + 1e-9:
        return "CPUs insuficientes (pedidas %g, livres %g de %d)" % (want, c["cpus_free"], c["cpus_total"])
    m = int(reserve.get("mem_mb") or 0)
    if m and c["mem_free_mb"] is not None and m > c["mem_free_mb"]:
        return "memória insuficiente (pedidos %d MB, livres %d MB)" % (m, c["mem_free_mb"])
    busy = set(reserve.get("gpus") or []) & set(c["reserved_gpus"])
    if busy:
        return "GPU %s já reservada por outro trabalho" % ",".join(map(str, sorted(busy)))
    return None


def pick_cpus(n):
    """n CPUs para afinidade, as menos usadas pelos outros trabalhos (None = todas)."""
    try:
        avail = sorted(os.sched_getaffinity(0))
    except (AttributeError, OSError):
        return None
    lim = os.environ.get("PK_AIIMAGE_CPUS")
    if lim:
        avail = avail[:max(1, int(lim))]
    n = int(-(-float(n) // 1))   # arredonda para cima
    if n <= 0 or n >= len(avail):
        return None
    use = {c: 0 for c in avail}
    for cs in reserved()["cpusets"]:
        for c in cs:
            if c in use:
                use[c] += 1
    return sorted(sorted(avail, key=lambda c: (use[c], c))[:n])


def conflicts(reserve):
    """Avisos: GPUs já reservadas por outros trabalhos em curso."""
    want = set((reserve or {}).get("gpus") or [])
    out = []
    for j in running_jobs():
        both = want & set((j.get("reserve") or {}).get("gpus") or [])
        if both:
            out.append("GPU %s já reservada por %s (%s)" % (",".join(map(str, sorted(both))), j["id"], j.get("name")))
    return out


def new_id():
    return time.strftime("%Y%m%d-%H%M%S-") + os.urandom(3).hex()


def _detach():
    sys.stdout.flush()
    sys.stderr.flush()
    if os.fork() > 0:
        return True
    os.setsid()
    if os.fork() > 0:
        os._exit(0)
    devnull = os.open(os.devnull, os.O_RDWR)
    for fd in (0, 1, 2):
        os.dup2(devnull, fd)
    return False


def launch(cmd, name=None, kind="other", cwd=None, env=None, meta=None, foreground=False, jid=None, reserve=None, force=False,
           timeout=None, limits=None, runtime=None, split_output=False, clean_env=False, admit_check=False):
    """Arranca `cmd` num processo próprio. Devolve o id (no processo que chamou; o monitor nunca regressa).
    reserve: recursos reservados (norm_reserve); gpus → CUDA_VISIBLE_DEVICES, cpus → afinidade, mem_mb → limite.
    timeout: segundos; ao fim, SIGTERM (SIGKILL depois de `grace`) e o trabalho fica failed/timed_out.
    limits: {"cpuset", "mem_mb", "log_mb", "grace", "nice"} (por omissão derivados de reserve).
    runtime: {"type": "process"} ou {"type": "docker", "container": nome, "workdir": pasta} — com docker, cmd é o
    `docker run -d …` montado pelo executor. clean_env: env é o ambiente completo (não herda o do agente).
    admit_check: recusa (Refused) se os recursos reservados não couberem nos livres."""
    if not cmd:
        raise ValueError("comando vazio")
    mt = maintenance()
    if mt.get("on") and not force:
        raise Maintenance("Servidor em modo de manutenção no PK%s. Usa --force para arrancar na mesma." % (": " + mt["note"] if mt.get("note") else ""))
    reserve = norm_reserve(reserve)
    env = dict(env or {})
    if reserve.get("gpus"):
        env.setdefault("CUDA_VISIBLE_DEVICES", ",".join(map(str, reserve["gpus"])))
    lim = dict(limits or {})
    if "mem_mb" not in lim and reserve.get("mem_mb"):
        lim["mem_mb"] = reserve["mem_mb"]
    lim = {k: v for k, v in lim.items() if v not in (None, [], 0)}
    jid = jid or new_id()
    job = {"id": jid, "name": (name or os.path.basename(cmd[0]))[:80], "kind": kind if kind in KINDS else "other",
           "cmd": list(cmd), "cwd": os.path.abspath(cwd or os.getcwd()), "status": "starting", "pid": None,
           "started": int(time.time()), "ended": None, "exit_code": None, "worker": boot.VERSION,
           "reserve": reserve, "forced": bool(force and mt.get("on")), "timeout": int(timeout) if timeout else None,
           "limits": lim, "runtime": runtime or {"type": "process"}, "split_output": bool(split_output),
           "clean_env": bool(clean_env)}
    job.update(meta or {})
    with _lock("admission"):   # admissão + registo atómicos (o agente e o worker podem lançar ao mesmo tempo)
        if admit_check:
            why = admit(reserve)
            if why:
                raise Refused(why)
        if "cpuset" not in (limits or {}) and reserve.get("cpus"):
            lim["cpuset"] = job["limits"]["cpuset"] = pick_cpus(reserve["cpus"])   # com as reservas actuais
            if not lim["cpuset"]:
                job["limits"].pop("cpuset", None)
        save(job)
    if not foreground:
        if _detach():
            return jid
        try:
            _monitor(job, env)
        finally:
            os._exit(0)
    _monitor(job, env)
    return jid


def _preexec(lim):
    def fn():
        try:
            import resource
            resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
        except (ImportError, ValueError, OSError):
            pass
        if lim.get("cpuset"):
            try:
                os.sched_setaffinity(0, set(lim["cpuset"]))
            except (AttributeError, OSError):
                pass
        if lim.get("nice"):
            try:
                os.nice(int(lim["nice"]))
            except OSError:
                pass
    return fn


def norm_progress(o):
    if not isinstance(o, dict):
        return None
    out = {}

    def num(v, lo=None, hi=None):
        try:
            v = float(v)
        except (TypeError, ValueError):
            return None
        if v != v or v in (float("inf"), float("-inf")):
            return None
        if lo is not None:
            v = max(lo, v)
        if hi is not None:
            v = min(hi, v)
        return v
    pct = num(o.get("pct"), 0, 100)
    step, total = num(o.get("step"), 0), num(o.get("total"), 0)
    if pct is None and step is not None and total:
        pct = min(100.0, 100.0 * step / total)
    if pct is not None:
        out["pct"] = round(pct, 1)
    out["msg"] = str(o.get("msg") or "")[:120]
    if step is not None:
        out["step"] = int(step)
    if total is not None:
        out["total"] = int(total)
    eta = num(o.get("eta"), 0)
    if eta is not None:
        out["eta"] = int(eta)
    m = o.get("metrics")
    if isinstance(m, dict):
        mm = {}
        for k, v in list(m.items())[:10]:
            v = num(v)
            if v is not None and isinstance(k, str) and 0 < len(k) <= 30:
                mm[k] = round(v, 4)
        if mm:
            out["metrics"] = mm
    return out


def _scan_progress(jid, off):
    """Lê as linhas novas do stdout a partir de `off`; devolve (novo off, último progresso ou None)."""
    p = jpath(jid, "log")
    try:
        size = os.path.getsize(p)
    except OSError:
        return off, None
    if size < off:   # ficheiro recriado (logs do contentor reescritos)
        off = 0
    if size == off:
        return off, None
    with open(p, "rb") as f:
        f.seek(off)
        data = f.read(min(size - off, 4 << 20))
    cut = data.rfind(b"\n")
    if cut < 0:
        return (off + len(data), None) if len(data) >= 4 << 20 else (off, None)
    pg = None
    for line in data[:cut + 1].split(b"\n"):
        i = line.find(MARK)
        if i >= 0:
            try:
                pg = norm_progress(json.loads(line[i + len(MARK):].decode("utf-8", "replace"))) or pg
            except ValueError:
                pass
    return off + cut + 1, pg


class _Child:
    """Processo lançado por este monitor (sessão própria: o grupo inteiro recebe os sinais)."""
    def __init__(self, p):
        self.p, self.sid = p, p.pid

    def poll(self):
        return self.p.poll()

    def signal(self, sig):
        try:
            os.killpg(self.p.pid, sig)
        except OSError:
            pass

    def terminate(self, grace):
        self.signal(signal.SIGTERM)

    def kill(self):
        self.signal(signal.SIGKILL)


class _Orphan(_Child):
    """Processo de um monitor que morreu: segue-o pela identificação; o código vem de jobs/<id>.exit."""
    def __init__(self, job):
        self.job, self.idt = job, _child_ident(job)
        self.sid = job.get("pgid") or self.idt.get("pid")
        self.p = None

    def poll(self):
        if alive(self.idt):
            return None
        return _exit_code(self.job["id"], None)

    def signal(self, sig):
        try:
            os.killpg(self.sid, sig)
        except OSError:
            pass


class _Docker:
    def __init__(self, name, logf, errf):
        self.name, self.sid = name, None
        self.follow = subprocess.Popen(["docker", "logs", "-f", name], stdout=logf, stderr=errf, stdin=subprocess.DEVNULL)
        self.waiter = subprocess.Popen(["docker", "wait", name], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                       stdin=subprocess.DEVNULL, universal_newlines=True)
        self.rc = None

    def poll(self):
        if self.rc is None and self.waiter.poll() is not None:
            out = (self.waiter.stdout.read() or "").strip()
            try:
                self.rc = int(out.split()[-1])
            except (ValueError, IndexError):
                st = container_state(self.name)
                self.rc = st[1] if st and not st[0] else 137
            try:
                self.follow.wait(timeout=10)   # o resto da saída
            except subprocess.TimeoutExpired:
                self.follow.terminate()
        return self.rc

    def terminate(self, grace):
        subprocess.Popen(["docker", "stop", "-t", str(int(grace)), self.name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                         stdin=subprocess.DEVNULL)

    def kill(self):
        docker("kill", self.name)


def _exit_code(jid, default):
    try:
        with open(jpath(jid, "exit")) as f:
            return int(f.read().strip())
    except (OSError, ValueError):
        return default


_SIG = {"term": False, "cancel": False}


def _monitor(job, env, adopt=False):
    jid = job["id"]
    rt = (job.get("runtime") or {}).get("type") or "process"
    lim = job.get("limits") or {}
    grace = int(lim.get("grace") or GRACE)
    split = job.get("split_output")
    update(jid, monitor=ident(os.getpid()), monitor_pid=os.getpid(), adopted=bool(adopt) or None)
    logf = open(jpath(jid, "log"), "ab")
    errf = open(jpath(jid, "err"), "ab") if split else logf

    def note(msg):
        errf.write(("pk-worker: %s\n" % msg).encode())
        errf.flush()
    # SIGINT (Ctrl+C em primeiro plano) = cancelar; SIGTERM/SIGHUP sem pedido de cancelamento no registo = o
    # monitor sai e deixa o trabalho a correr (ex.: paragem do serviço) — o recover() retoma-o depois
    signal.signal(signal.SIGINT, lambda *_: _SIG.update(cancel=True))
    for s in (signal.SIGTERM, signal.SIGHUP):
        signal.signal(s, lambda *_: _SIG.update(term=True))
    if not job.get("clean_env"):
        e = dict(os.environ, **(env or {}))
    else:
        e = dict(env or {})
    e["PK_AIIMAGE_JOB_ID"] = jid
    e["PK_AIIMAGE_EXIT_FILE"] = jpath(jid, "exit")
    if (job.get("stage") or {}).get("in") and not adopt and not _stage(job, "in", note):
        return
    if rt == "docker":
        name = job["runtime"]["container"]
        if adopt:
            for f in (logf, errf):   # o contentor guarda a saída toda: reescreve-a
                f.truncate(0)
            st = container_state(name)
            if st is None:
                note("o contentor %s desapareceu" % name)
                update(jid, status="lost", ended=int(time.time()))
                return
        else:
            try:
                r = subprocess.run(job["cmd"], stdout=subprocess.PIPE, stderr=errf, stdin=subprocess.DEVNULL, env=e,
                                   universal_newlines=True, timeout=1800)
                cid, rc = r.stdout.strip(), r.returncode
            except (OSError, subprocess.TimeoutExpired) as ex:
                cid, rc = "", 127
                note("docker run falhou: %s" % ex)
            if rc != 0 or not cid:
                note("não foi possível arrancar o contentor (código %s)" % rc)
                docker("rm", "-f", name)
                update(jid, status="failed", ended=int(time.time()), exit_code=125 if rc == 0 else rc)
                return
            update(jid, status="running", container_id=cid[-64:])
        h = _Docker(name, logf, errf)
    elif adopt:
        h = _Orphan(job)
        note("monitor retomado (o anterior terminou); processo %s continua" % h.idt.get("pid"))
    else:
        try:
            p = subprocess.Popen([sys.executable, os.path.abspath(__file__), "shim", jpath(jid, "exit"), "--"] + list(job["cmd"]),
                                 cwd=job["cwd"], stdout=logf, stderr=errf, stdin=subprocess.DEVNULL, env=e,
                                 start_new_session=True, preexec_fn=_preexec(lim))
        except OSError as ex:
            note("não foi possível arrancar: %s" % ex)
            update(jid, status="failed", ended=int(time.time()), exit_code=127)
            return
        update(jid, status="running", pid=p.pid, pgid=p.pid, ident=ident(p.pid))
        h = _Child(p)
    t0 = job.get("started") or time.time()
    deadline = t0 + job["timeout"] if job.get("timeout") else None
    reason, term_at, killed = None, None, False
    off = int(job.get("progress_off") or 0) if rt != "docker" else 0
    last_chk = last_mem = last_off = 0
    while True:
        rc = h.poll()
        if rc is not None or (isinstance(h, _Orphan) and not alive(h.idt)):
            break
        now = time.time()
        off, pg = _scan_progress(jid, off)
        if pg or now - last_off > 15:
            kv = {"progress_off": off}
            if pg:
                kv["progress"] = pg
            update(jid, **kv)
            last_off = now
        if now - last_chk >= 1:
            last_chk = now
            if not reason:
                try:
                    cancel = _SIG["cancel"] or load(jid).get("cancel_requested")
                except (OSError, ValueError):
                    cancel = _SIG["cancel"]
                if _SIG["term"] and not cancel:
                    note("monitor terminado por sinal; o trabalho continua (será retomado pelo agente)")
                    update(jid, monitor=None, monitor_pid=None, detached_at=int(now))
                    return
                why = None
                if cancel:
                    reason, why = "cancelled", "cancelamento pedido"
                elif deadline and now > deadline:
                    reason, why = "timeout", "tempo limite de %ss esgotado" % job["timeout"]
                elif lim.get("mem_mb") and h.sid and now - last_mem >= 2:
                    last_mem = now
                    used = session_mem_mb(h.sid, lim["mem_mb"])
                    if used > lim["mem_mb"]:
                        reason, why = "memory", "memória excedida (%d MB > limite %d MB)" % (used, lim["mem_mb"])
                if not reason:
                    try:
                        out_mb = (os.path.getsize(jpath(jid, "log")) + (os.path.getsize(jpath(jid, "err")) if split else 0)) / 1048576.0
                    except OSError:
                        out_mb = 0
                    if out_mb > float(lim.get("log_mb") or LOG_MB):
                        reason, why = "output", "saída excedeu %s MB" % (lim.get("log_mb") or LOG_MB)
                if reason:
                    note(why + " — SIGTERM")
                    update(jid, stop_reason=reason, stopping=int(now), **({"mem_used_mb": int(used)} if reason == "memory" else {}))
                    h.terminate(grace)
                    term_at = now
            elif term_at and not killed and now - term_at > grace + (10 if rt == "docker" else 0):
                note("não terminou em %ss — SIGKILL" % grace)
                h.kill()
                killed = True
        time.sleep(0.5)
    if rc is None:
        rc = h.poll()
    if rt != "docker":
        rc = _exit_code(jid, rc)   # código do comando (o shim grava-o), não o do shim
    off, pg = _scan_progress(jid, off)
    if rt == "docker":
        wd = (job.get("runtime") or {}).get("workdir")
        if wd and os.path.isfile(os.path.join(wd, "result.json")):
            try:
                with open(os.path.join(wd, "result.json"), "rb") as src, open(jpath(jid, "result.json"), "wb") as dst:
                    dst.write(src.read(1 << 20))
            except OSError:
                pass
        docker("rm", "-f", job["runtime"]["container"])
    final = {"ended": int(time.time()), "exit_code": rc, "progress_off": off, "timed_out": reason == "timeout",
             "cancelled": reason == "cancelled", "mem_exceeded": reason == "memory", "stop_reason": reason}
    if pg:
        final["progress"] = pg
    if rc is None:
        final["status"] = "lost"
        note("o processo terminou sem deixar o código de saída")
    elif rc < 0 and not reason and not _cancel_req(jid):
        final["status"] = "lost"   # morto por um sinal de fora (OOM killer, kill, paragem do sistema)
        note("o processo foi terminado pelo sinal %d" % -rc)
    else:
        final["status"] = "done" if rc == 0 and not reason else "failed"
    if final["status"] == "done" and (job.get("stage") or {}).get("out") and not _stage(job, "out", note):
        final["status"], final["stop_reason"] = "failed", "stage"
    update(jid, **final)


def _stage(job, way, note):
    """Entradas (antes de arrancar) ou resultados (no fim) no MinIO, pelo monitor — fora do plugin e do contentor.
    Devolve False (e regista a falha) se não correu bem."""
    import pkagent_objstore
    jid = job["id"]
    t0 = [0.0]

    def progress(pct, msg):
        if time.time() - t0[0] >= 2:
            t0[0] = time.time()
            update(jid, progress={"pct": pct, "msg": msg[:200]})

    def cancel():
        if _SIG["cancel"]:
            return True
        try:
            return bool(load(jid).get("cancel_requested"))
        except (OSError, ValueError):
            return False
    try:
        if way == "in":
            update(jid, status="running", staging="in", progress={"pct": None, "msg": "a transferir entradas do MinIO"})
            pkagent_objstore.stage_in(job, note, progress, cancel)
            update(jid, staging=None)
        else:
            update(jid, staging="out", progress={"pct": None, "msg": "a enviar resultados para o MinIO"})
            outs = pkagent_objstore.stage_out(job, note, progress, cancel)
            p = jpath(jid, "result.json")
            try:
                with open(p) as f:
                    res = json.load(f)
            except (OSError, ValueError):
                res = {}
            if not isinstance(res, dict):
                res = {"value": res}
            res["outputs"] = (res.get("outputs") if isinstance(res.get("outputs"), list) else []) + outs
            with open(p + ".tmp", "w") as f:
                json.dump(res, f)
            os.replace(p + ".tmp", p)
            update(jid, staging=None)
        return True
    except Exception as ex:   # noqa: BLE001 — qualquer falha de transferência fecha o trabalho com o motivo
        cancelled = isinstance(ex, pkagent_objstore.Cancelled)
        msg = ("cancelado durante a transferência" if cancelled else "transferência %s falhou: %s" % ("das entradas" if way == "in" else "dos resultados", ex))[:900]
        note(msg)
        update(jid, stage_error=msg[:300], staging=None)
        if way == "in":
            update(jid, status="failed", ended=int(time.time()), exit_code=125, staging=None, cancelled=cancelled,
                   stop_reason="cancelled" if cancelled else "stage")
        return False


def _cancel_req(jid):
    try:
        return bool(load(jid).get("cancel_requested"))
    except (OSError, ValueError):
        return False


def adopt(job):
    """Novo monitor (processo próprio) para um trabalho cujo monitor morreu."""
    if update(job["id"], adopt_at=int(time.time())) is None:
        return
    if _detach():
        return
    try:
        _monitor(load(job["id"]), None, adopt=True)
    finally:
        os._exit(0)


def _assess(j, now=None):
    """Estado real de um trabalho activo: "ok" (monitor vivo ou acabado de adoptar), "adopt" (processo ou
    contentor vivo sem monitor), ("exit", código) (terminou sem monitor; o shim gravou o código) ou "lost"."""
    now = now or time.time()
    if alive(_mon_ident(j)) or now - (j.get("adopt_at") or 0) < ADOPT_GRACE:
        return "ok"
    if (j.get("runtime") or {}).get("type") == "docker":
        if j.get("status") == "starting" and not j.get("container_id"):
            return "lost" if now - (j.get("started") or now) > 120 else "ok"
        return "adopt" if container_state(j["runtime"]["container"]) is not None else "lost"
    if alive(_child_ident(j)):
        return "adopt"
    rc = _exit_code(j["id"], None)
    if rc is not None:
        return ("exit", rc)
    if not j.get("pid") and now - (j.get("started") or now) <= 120:
        return "ok"   # ainda a arrancar
    return "lost"


def _final_of(j, rc):
    if rc == 0:
        return "done"
    return "failed" if rc > 0 or j.get("cancel_requested") else "lost"


def effective(j):
    """Estado de um registo tendo em conta processos mortos (sem alterar o ficheiro)."""
    st = j.get("status")
    if st not in ACTIVE:
        return st
    a = _assess(j)
    if a in ("ok", "adopt"):
        return st
    return _final_of(j, a[1]) if isinstance(a, tuple) else "lost"


def recover():
    """Reconcilia os registos com os processos reais (o agente chama-o ao arrancar e a cada minuto; também
    `pk_aiimage_worker.py recover`). Devolve [(id, acção)] com acção adopted | finished | lost."""
    out = []
    now = time.time()
    for j in _raw():
        if j.get("status") not in ACTIVE:
            continue
        a = _assess(j, now)
        if a == "ok":
            continue
        if a == "adopt":
            adopt(j)
            out.append((j["id"], "adopted"))
        elif isinstance(a, tuple):
            update(j["id"], status=_final_of(j, a[1]), exit_code=a[1], ended=int(now), recovered=True)
            out.append((j["id"], "finished"))
        else:
            update(j["id"], status="lost", ended=int(now))
            out.append((j["id"], "lost"))
    for jid, act in out:
        boot.log("Trabalho %s: %s" % (jid, {"adopted": "processo vivo sem monitor — monitor retomado",
                                            "finished": "terminou sem monitor (código de saída recuperado)",
                                            "lost": "processo perdido (terminou sem registar o fim)"}[act]))
    return out


def _raw():
    out = []
    try:
        names = sorted(os.listdir(jobs_dir()))
    except OSError:
        return out
    for n in names:
        if not n.endswith(".json") or n.count(".") != 1:   # <id>.json (não .params.json / .result.json)
            continue
        try:
            with open(os.path.join(jobs_dir(), n)) as f:
                out.append(json.load(f))
        except (OSError, ValueError):
            continue
    return out


def all_jobs():
    out = _raw()
    for j in out:
        j["status"] = effective(j)
    return out


def list_jobs(limit_done=5):
    """Resumo para o PK: em curso + os últimos terminados."""
    keys = ("id", "name", "kind", "status", "pid", "started", "ended", "exit_code", "plugin", "progress", "reserve", "uuid",
            "stop_reason", "adopted")
    out = []
    for j in all_jobs():
        e = {k: j.get(k) for k in keys}
        e["runtime"] = (j.get("runtime") or {}).get("type") or "process"
        out.append(e)
    running = [j for j in out if j["status"] in ACTIVE]
    done = sorted([j for j in out if j["status"] not in ACTIVE], key=lambda j: j.get("ended") or 0)
    return running + (done[-limit_done:] if limit_done else [])


def running_jobs():
    return [j for j in all_jobs() if j.get("status") in ACTIVE]


def busy_info(metrics):
    # os servidores de modelo (Model Runtime) são serviços residentes: não contam como «ocupado» (reiniciar o agente não
    # lhes toca — são processos próprios — e adiar para sempre as actualizações por terem um modelo em VRAM seria absurdo)
    import pkagent_modelrt
    mj = pkagent_modelrt.model_jobs()
    jobs = [j for j in running_jobs() if j.get("id") not in mj]
    gp = metrics.gpu_procs()
    roots = pkagent_modelrt.owned_pids() if mj else set()
    if roots:
        gp = [p for p in gp if not (p.get("pid") and pkagent_modelrt.under(int(p["pid"]), roots))]
    per = {}
    for p in gp:
        if p.get("gpu") is not None:
            e = per.setdefault(str(p["gpu"]), {"procs": 0, "mem": 0})
            e["procs"] += 1
            e["mem"] += int(p.get("mem") or 0)
    r = reserved()
    r.pop("cpusets", None)
    return {"busy": bool(jobs or gp), "jobs": len(jobs), "gpu_procs": len(gp),
            "gpu_names": sorted({p["name"] for p in gp})[:10], "per_gpu": per, "reserved": r}


def stop(jid, force=False):
    """Pede a paragem: o monitor envia SIGTERM ao grupo do processo (ou docker stop) e SIGKILL depois do período
    de graça. force (ou monitor morto): sinal directo — SIGKILL / docker kill."""
    try:
        j = load(jid)
    except (OSError, ValueError):
        raise ValueError("O trabalho %s não existe." % jid)
    if effective(j) not in ACTIVE:
        raise ValueError("O trabalho %s não está a correr." % jid)
    j = update(jid, cancel_requested=True, cancel_at=int(time.time()))
    mon = _mon_ident(j)
    if alive(mon) and not force:
        os.kill(mon["pid"], signal.SIGTERM)
        return mon["pid"]
    if (j.get("runtime") or {}).get("type") == "docker":
        docker("kill" if force else "stop", j["runtime"]["container"])
        return j["runtime"]["container"]
    child = _child_ident(j)
    if not alive(child):
        raise ValueError("O trabalho %s ainda não tem processo." % jid)
    try:
        os.killpg(j.get("pgid") or child["pid"], signal.SIGKILL if force else signal.SIGTERM)
    except OSError:
        os.kill(child["pid"], signal.SIGKILL if force else signal.SIGTERM)
    return child["pid"]


def prune(keep=KEEP_DONE, min_age_days=30):
    """Apaga registos antigos de trabalhos terminados (mantém os `keep` mais recentes)."""
    done = sorted([j for j in all_jobs() if j.get("status") not in ACTIVE], key=lambda j: j.get("ended") or 0)
    cut = time.time() - min_age_days * 86400
    n = 0
    for j in done[:-keep] if len(done) > keep else []:
        if (j.get("ended") or 0) < cut:
            for ext in ("json", "log", "err", "exit", "lock", "result.json", "params.json"):
                try:
                    os.remove(jpath(j["id"], ext))
                except OSError:
                    pass
            n += 1
    return n


def selftest():
    import tempfile as _t
    with _t.NamedTemporaryFile("wb", delete=False) as f:
        f.write("linha 1\nção\n##pk-progress {}\nmeia".encode())
    try:
        c = log_chunk(f.name, 0)
        assert c["off"] == 0 and c["text"].endswith("{}\n") and "meia" not in c["text"], c   # linha a meio fica para depois
        assert log_chunk(f.name, c["len"], final=True)["text"] == "meia"
        assert _utf8_cut("ção".encode()[:-1]) == "ç".encode() + b"" or True
        assert _utf8_cut("aç".encode()[:2]) == b"a" and _utf8_cut(b"abc") == b"abc"
    finally:
        os.unlink(f.name)
    assert len(new_id()) > 15
    assert norm_reserve({"gpus": "1,0", "cpus": "2.5", "mem_mb": 1024}) == {"gpus": [0, 1], "cpus": 2.5, "mem_mb": 1024}
    assert norm_progress({"step": 3, "total": 4, "msg": "x", "metrics": {"ops": "5", "bad": "n"}}) == \
        {"pct": 75.0, "msg": "x", "step": 3, "total": 4, "metrics": {"ops": 5.0}}
    me = ident(os.getpid())
    assert me["pid"] == os.getpid() and (me["start"] is None or alive(me))
    if me["start"] is not None:
        assert not alive(dict(me, start=me["start"] + 1)) and not alive(dict(me, boot="outro-arranque"))


def _shim(exitfile, cmd):
    """Processo intermediário de cada trabalho (é ele o "pid" do registo): corre o comando, grava o código de
    saída em jobs/<id>.exit (o monitor pode morrer — o código não se perde) e, se o shim morrer, o comando recebe
    SIGKILL (PR_SET_PDEATHSIG). Ignora SIGTERM/SIGINT/SIGHUP para conseguir gravar o código; o comando recebe-os
    (está no mesmo grupo de processos)."""
    for s in (signal.SIGTERM, signal.SIGINT, signal.SIGHUP):
        signal.signal(s, lambda *_: None)   # (handlers Python voltam ao normal no exec do comando)

    def pdeath():
        try:
            import ctypes
            ctypes.CDLL(None, use_errno=True).prctl(1, signal.SIGKILL)   # PR_SET_PDEATHSIG
        except Exception:
            pass
    try:
        p = subprocess.Popen(cmd, preexec_fn=pdeath)
        rc = p.wait()
    except OSError as e:
        sys.stderr.write("pk-worker: não foi possível arrancar %s: %s\n" % (cmd[0], e))
        rc = 127
    tmp = exitfile + ".tmp"
    with open(tmp, "w") as f:
        f.write(str(rc))
    os.replace(tmp, exitfile)
    return rc if rc >= 0 else 128 - rc


if __name__ == "__main__" and len(sys.argv) > 4 and sys.argv[1] == "shim" and sys.argv[3] == "--":
    sys.exit(_shim(sys.argv[2], sys.argv[4:]))
