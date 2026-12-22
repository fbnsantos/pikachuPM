# -*- coding: utf-8 -*-
"""pkedge.measure — mede um modelo exportado neste dispositivo: latência, memória, arranque, dimensão e, com todas as imagens da validação, a precisão.

  entradas «pedido» (spec.json pkedge-measure/1 + truth.jsonl), «imagens», «modelo» (pasta da variante) ; saída: measure.json, predictions.jsonl
A latência é preparar + inferir + ler a saída, uma imagem de cada vez, sem contar abrir o ficheiro. Só CPU: é o que há num Raspberry Pi."""
import json
import os
import platform
import resource
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import tr_core as core      # noqa: E402

FORMAT = "pkedge-measure/1"
WARMUP = 3


def _read(p, d=None):
    try:
        with open(p, encoding="utf-8", errors="replace") as f:
            return f.read().strip("\0 \n")
    except OSError:
        return d


def rss_mb():
    for l in (_read("/proc/self/status") or "").splitlines():
        if l.startswith("VmRSS:"):
            return int(l.split()[1]) / 1024.0
    return None


def temperature():
    v = _read("/sys/class/thermal/thermal_zone0/temp")
    return round(int(v) / 1000.0, 1) if v and v.lstrip("-").isdigit() else None


def device():
    cpu = next((l.split(":", 1)[1].strip() for l in (_read("/proc/cpuinfo") or "").splitlines() if l.lower().startswith("model name")), "")
    mem = next((int(l.split()[1]) // 1024 for l in (_read("/proc/meminfo") or "").splitlines() if l.startswith("MemTotal:")), None)
    return {"model": (_read("/proc/device-tree/model") or cpu or platform.node())[:120], "arch": platform.machine(), "cpu": cpu[:120], "cores": os.cpu_count(), "mem_mb": mem,
            "governor": _read("/sys/devices/system/cpu/cpu0/cpufreq/scaling_governor")}


def pct(v, p):
    v = sorted(v)
    return round(v[min(len(v) - 1, int(p * len(v)))], 2)


def measure(params, ctx):
    d = core.one_input(ctx, "pedido")
    spec = core.load(os.path.join(d, "spec.json"))
    if spec.get("format") != FORMAT:
        raise core.TrainError("pedido noutro formato (%s): actualiza o pacote pkedge" % spec.get("format"))
    if core.sha256(os.path.join(d, "truth.jsonl")) != spec["truth_sha"]:
        raise core.TrainError("a referência não corresponde ao pedido")
    truth, man, mdl, out = list(core.jsonl(os.path.join(d, "truth.jsonl"))), core.one_input(ctx, "imagens"), core.one_input(ctx, "modelo"), ctx.outputs[0]["path"]
    for f in spec["files"]:
        if core.sha256(os.path.join(mdl, f["name"])) != f["sha256"]:
            raise core.TrainError("%s não é o ficheiro exportado" % f["name"])
    use = truth if spec["full"] else truth[:spec["images"]]
    if not use:
        raise core.TrainError("sem imagens para medir")
    os.makedirs(out, exist_ok=True)
    before, t0 = rss_mb(), time.time()
    m = core.edge_model(mdl, int(spec.get("threads") or 0))
    load_ms = 1000 * (time.time() - t0)
    ids = [c["id"] for c in m.info["classes"]]
    if ids != [c["id"] for c in spec["classes"]]:
        raise core.TrainError("o modelo não tem as classes do pedido")
    first = core.edge_image(os.path.join(man, "files", use[0]["sha256"]))
    for _ in range(WARMUP):
        m(first, 0.001)
    P, T, t_start, cool = {}, [], time.time(), temperature()
    with open(os.path.join(out, "predictions.jsonl"), "w", encoding="utf-8") as f:
        for k, t in enumerate(use):
            det, ms = m(core.edge_image(os.path.join(man, "files", t["sha256"])), 0.001)
            P[t["sha256"]] = [(ids[i], b, c) for i, b, c in det]
            T.append(ms)
            f.write(json.dumps({"sha256": t["sha256"], "detections": [{"class": i, "box": b, "conf": round(c, 4)} for i, b, c in P[t["sha256"]]]}) + "\n")
            ctx.progress(100.0 * (k + 1) / len(use), "%d de %d imagens" % (k + 1, len(use)))
    tot, peak = [sum(x.values()) for x in T], resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024.0
    r = {"format": FORMAT, "run": spec["run"], "variant": spec["variant"], "truth_sha": spec["truth_sha"], "images": len(use), "threads": m.threads, "engine": m.engine, "load_ms": round(load_ms, 1),
         "ms": dict({"p50": pct(tot, .5), "p95": pct(tot, .95), "mean": round(sum(tot) / len(tot), 2)}, **{k: pct([x[k] for x in T], .5) for k in ("pre", "infer", "post")}),
         "rss_peak_mb": round(peak, 1), "rss_model_mb": round(max(0.0, peak - before), 1) if before else None, "device": device(), "temperature": {"start": cool, "end": temperature()}, "seconds": int(time.time() - t_start),
         "metrics": None, "package": core.code_version(ctx)}
    if spec["full"]:
        e = core.evaluate(truth, P, ids)
        r["metrics"] = {k: e[k] for k in ("conf", "conf_from", "images", "total", "classes")}
    core.dump(os.path.join(out, "measure.json"), r)
    ctx.log("%s em %s: %.1f ms por imagem (p95 %.1f), %.0f MB de memória%s" % (spec["variant"], r["device"]["model"], r["ms"]["p50"], r["ms"]["p95"], peak, ", mAP50-95 %s" % r["metrics"]["total"]["ap"] if r["metrics"] else ""))
    return {"ms": r["ms"]["p50"], "rss_mb": r["rss_peak_mb"], "ap": r["metrics"]["total"]["ap"] if r["metrics"] else None}
