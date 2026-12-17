# -*- coding: utf-8 -*-
"""Tarefas de demonstração do executor genérico (pkagent_executor). Só biblioteca padrão; sem modelos de IA.

  cpu_burn      carga de CPU em W processos durante N s (mede operações/s) — runtime python ou docker
  gpu_check     verifica as GPUs atribuídas com nvidia-smi; carga opcional com CuPy/PyTorch se existirem
  file_process  percorre uma pasta de datasets (hash/tamanho/linhas) com checkpoint — runtime venv
  long_run      execução prolongada em passos com checkpoint; retoma numa recuperação

Cada função recebe (params, ctx): os params já vêm validados pelo esquema do package.json.
"""
import csv
import fnmatch
import hashlib
import multiprocessing
import os
import shutil
import subprocess
import time


def _burn(seconds, counter):
    end = time.time() + seconds
    h = hashlib.sha256()
    n = 0
    while time.time() < end:
        for _ in range(2000):
            h.update(b"pk")
        n += 2000
        with counter.get_lock():
            counter.value += 2000
    return n


def cpu_burn(params, ctx):
    secs, workers = params["seconds"], params["workers"]
    ctx.log("carga de CPU: %d processo(s) durante %ds (CPUs visíveis: %s)" % (workers, secs, _cpus()))
    mp = multiprocessing.get_context("fork")
    counters = [mp.Value("q", 0) for _ in range(workers)]
    procs = [mp.Process(target=_burn, args=(secs, c), daemon=True) for c in counters]
    t0 = time.time()
    for p in procs:
        p.start()
    last, last_n, rates = t0, 0, []
    try:
        while any(p.is_alive() for p in procs):
            time.sleep(0.5)
            now = time.time()
            n = sum(c.value for c in counters)
            if now - last >= 1:
                rate = (n - last_n) / (now - last)
                rates.append(rate)
                last, last_n = now, n
                ctx.progress(min(99.0, 100.0 * (now - t0) / secs), "%.2f M ops/s" % (rate / 1e6),
                             eta=max(0, int(secs - (now - t0))), metrics={"ops_per_s": rate, "workers": workers})
    finally:
        for p in procs:
            if p.is_alive():
                p.terminate()
    total = sum(c.value for c in counters)
    el = time.time() - t0
    return {"workers": workers, "seconds": round(el, 2), "ops": total, "ops_per_s": round(total / el, 1),
            "ops_per_s_per_worker": round(total / el / workers, 1), "cpus_visible": _cpus(),
            "peak_ops_per_s": round(max(rates), 1) if rates else None}


def _cpus():
    try:
        return sorted(os.sched_getaffinity(0))
    except (AttributeError, OSError):
        return None


def _smi():
    if not shutil.which("nvidia-smi"):
        return None, "nvidia-smi não encontrado"
    q = "index,uuid,name,memory.total,memory.used,temperature.gpu,utilization.gpu"
    try:
        out = subprocess.run(["nvidia-smi", "--query-gpu=" + q, "--format=csv,noheader,nounits"], stdout=subprocess.PIPE,
                             stderr=subprocess.PIPE, universal_newlines=True, timeout=20)
    except (OSError, subprocess.TimeoutExpired) as e:
        return None, str(e)
    if out.returncode != 0:
        return None, (out.stderr or out.stdout).strip()[-200:]
    rows = []
    for line in out.stdout.strip().splitlines():
        f = [x.strip() for x in line.split(",")]
        if len(f) == 7:
            num = lambda v: float(v) if v.replace(".", "", 1).isdigit() else None   # noqa: E731
            rows.append({"index": int(f[0]), "uuid": f[1], "name": f[2], "mem_total_mb": num(f[3]), "mem_used_mb": num(f[4]),
                         "temp_c": num(f[5]), "util_pct": num(f[6])})
    return rows, None


def _load_lib():
    try:
        import cupy
        return "cupy", cupy
    except Exception:
        pass
    try:
        import torch
        if torch.cuda.is_available():
            return "torch", torch
    except Exception:
        pass
    return None, None


def gpu_check(params, ctx):
    vis = os.environ.get("CUDA_VISIBLE_DEVICES")
    ctx.log("GPUs atribuídas (CUDA_VISIBLE_DEVICES): %s" % vis)
    rows, err = _smi()
    if rows is None:
        raise RuntimeError("sem acesso às GPUs: %s" % err)
    mine = [r for r in rows if vis is None or str(r["index"]) in vis.split(",") or r["uuid"] in vis.split(",")]
    if not mine:
        raise RuntimeError("nenhuma das GPUs atribuídas (%s) está visível" % vis)
    for r in mine:
        ctx.log("GPU %(index)d: %(name)s, %(mem_total_mb)s MiB, %(temp_c)s °C" % r)
    lib, mod = _load_lib() if params["load"] else (None, None)
    secs, size = params["seconds"], params["size"]
    samples, flops, t0 = [], 0.0, time.time()
    if lib:
        ctx.log("carga com %s: matrizes %dx%d" % (lib, size, size))
        if lib == "cupy":
            a = mod.random.random((size, size), dtype=mod.float32)
            sync = mod.cuda.Device().synchronize
            mm = lambda: a @ a   # noqa: E731
        else:
            a = mod.rand((size, size), device="cuda")
            sync = mod.cuda.synchronize
            mm = lambda: a @ a   # noqa: E731
    else:
        ctx.log("sem CuPy/PyTorch com CUDA: só amostragem com nvidia-smi (sem carga)")
    last = 0
    while time.time() - t0 < secs:
        if lib:
            for _ in range(10):
                mm()
            sync()
            flops += 10 * 2.0 * size ** 3
        else:
            time.sleep(0.5)
        if time.time() - last >= 1:
            last = time.time()
            rows, _ = _smi()
            cur = [r for r in (rows or []) if r["index"] in [m["index"] for m in mine]]
            samples.append(cur)
            el = time.time() - t0
            ctx.progress(min(99.0, 100.0 * el / secs), "GPU %s" % ", ".join("%s%%" % r["util_pct"] for r in cur),
                         eta=int(max(0, secs - el)),
                         metrics=dict({"util_pct": max([r["util_pct"] or 0 for r in cur] or [0]),
                                       "temp_c": max([r["temp_c"] or 0 for r in cur] or [0])},
                                      **({"gflops": flops / el / 1e9} if lib else {})))
    el = time.time() - t0
    peak = lambda k: max([r[k] or 0 for s in samples for r in s] or [0])   # noqa: E731
    return {"gpus": mine, "cuda_visible_devices": vis, "library": lib, "seconds": round(el, 2),
            "gflops": round(flops / el / 1e9, 1) if lib else None, "peak_util_pct": peak("util_pct"), "peak_temp_c": peak("temp_c"),
            "peak_mem_used_mb": peak("mem_used_mb")}


def _hash_file(path, algo):
    if algo == "none":
        return None, None
    h = hashlib.new(algo)
    lines, text = 0, True
    with open(path, "rb") as f:
        for b in iter(lambda: f.read(1 << 20), b""):
            h.update(b)
            if text:
                if b"\x00" in b:
                    text = False
                else:
                    lines += b.count(b"\n")
    return h.hexdigest(), lines if text else None


def file_process(params, ctx):
    root, pat, algo = params["input"], params["pattern"], params["hash"]
    ctx.log("a listar %s (padrão %s)" % (root, pat))
    files = []
    for d, dirs, names in os.walk(root):
        dirs.sort()
        for n in sorted(names):
            if fnmatch.fnmatch(n, pat):
                files.append(os.path.relpath(os.path.join(d, n), root))
                if len(files) >= params["max_files"]:
                    break
        if len(files) >= params["max_files"]:
            break
    st = ctx.load_state() or {}
    done = st.get("done", 0) if st.get("total") == len(files) else 0
    out = os.path.join(ctx.workdir, "manifest.csv")
    if done and st.get("csv") and os.path.isfile(st["csv"]) and st["csv"] != out:   # recuperação: continua o CSV anterior
        shutil.copyfile(st["csv"], out)
    if done:
        ctx.log("a retomar: %d de %d ficheiros já processados" % (done, len(files)))
    tot_bytes, tot_lines = st.get("bytes", 0) if done else 0, st.get("lines", 0) if done else 0
    t0 = time.time()
    with open(out, "a" if done else "w", newline="") as f:
        w = csv.writer(f)
        if not done:
            w.writerow(["file", "bytes", algo if algo != "none" else "hash", "lines"])
        try:
            for i in range(done, len(files)):
                p = os.path.join(root, files[i])
                try:
                    size = os.path.getsize(p)
                    digest, lines = _hash_file(p, algo)
                except OSError as e:
                    ctx.log("erro em %s: %s" % (files[i], e))
                    continue
                w.writerow([files[i], size, digest or "", "" if lines is None else lines])
                tot_bytes += size
                tot_lines += lines or 0
                done = i + 1
                if params["throttle_ms"]:
                    time.sleep(params["throttle_ms"] / 1000.0)
                if done % 50 == 0 or done == len(files):
                    f.flush()
                    ctx.save_state({"done": done, "total": len(files), "bytes": tot_bytes, "lines": tot_lines, "csv": out})
                el = max(time.time() - t0, 1e-6)
                ctx.progress(step=done, total=len(files), msg=files[i][-60:],
                             eta=int((len(files) - done) * el / max(1, done - (st.get("done", 0) if st.get("total") == len(files) else 0))),
                             metrics={"files_per_s": done / el, "mb": tot_bytes / 1048576.0})
        finally:
            f.flush()
            ctx.save_state({"done": done, "total": len(files), "bytes": tot_bytes, "lines": tot_lines, "csv": out})
    return {"input": root, "pattern": pat, "files": len(files), "bytes": tot_bytes, "text_lines": tot_lines, "hash": algo,
            "manifest": out, "resumed": bool(st.get("done")) and st.get("total") == len(files)}


def long_run(params, ctx):
    steps, dt = params["steps"], params["step_secs"]
    st = ctx.load_state() or {}
    start = int(st.get("step", 0)) if st.get("steps") == steps else 0
    if start:
        ctx.log("a retomar no passo %d de %d (checkpoint)" % (start, steps))
    ballast = bytearray(params["mem_mb"] * 1048576) if params["mem_mb"] else None   # para testar o limite de memória
    if ballast:
        for i in range(0, len(ballast), 4096):
            ballast[i] = 1
        ctx.log("%d MB ocupados" % params["mem_mb"])
    step = start
    try:
        while step < steps:
            if params["fail_at"] and step + 1 == params["fail_at"]:
                raise RuntimeError("falha de demonstração no passo %d" % (step + 1))
            time.sleep(dt)
            step += 1
            ctx.save_state({"step": step, "steps": steps, "t": time.time()})
            ctx.progress(step=step, total=steps, msg="passo %d/%d" % (step, steps), eta=int((steps - step) * dt),
                         metrics={"step": step})
            if step % max(1, int(60 / dt)) == 0:
                ctx.log("passo %d/%d" % (step, steps))
    finally:
        ctx.save_state({"step": step, "steps": steps, "t": time.time()})
        if step < steps:
            ctx.log("parado no passo %d/%d (checkpoint gravado)" % (step, steps))
    return {"steps": steps, "resumed_from": start or None, "step_secs": dt}
