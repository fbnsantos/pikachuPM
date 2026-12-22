# -*- coding: utf-8 -*-
"""Plugins train, evaluate e predict (o export está em tr_export.py; cópia idêntica nos pacotes de treino; o que é próprio de cada implementação está em backend.py).

train     entradas «pedido» (spec.json, items.jsonl), «imagens» (manifesto só com treino e validação), «base» (ficheiros do modelo base), «checkpoint» e «professor» (opcionais)
evaluate  entradas «pedido» (spec.json, truth.jsonl), «imagens», «modelo»; params.conf 0 = escolher o limiar por F1 (validação), senão usar esse (teste)
predict   entradas «pedido» (spec.json, items.jsonl), «imagens», «modelo»: um modelo treinado no PK faz de professor e escreve previsões (proposals-NNNNN.jsonl), nunca anotações"""
import json
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import backend as impl      # noqa: E402
import tr_core as core      # noqa: E402

TrainError = core.TrainError


def train(params, ctx):
    be = core.pick_backend(impl.Backend)
    spec, rows, sha = core.read_request(ctx, core.FORMAT, impl.FRAMEWORK, "items.jsonl")
    if {k: params.get(k) for k in spec["params"]} != spec["params"]:
        raise TrainError("os parâmetros da tarefa não são os do pedido")
    base = os.path.join(ctx.workdir, "base")
    os.makedirs(base, exist_ok=True)
    want = {w["name"]: w["sha256"] for w in spec["base"]["weights"]}
    for d in core.inputs(ctx, "base"):
        for f in os.listdir(d):
            if want.get(f) != core.sha256(os.path.join(d, f)):
                raise TrainError("o ficheiro %s do modelo base não corresponde ao aprovado" % f)
            want.pop(f)
            if not os.path.exists(os.path.join(base, f)):
                core.place(os.path.join(d, f), os.path.join(base, f))
    if want:
        raise TrainError("faltam ficheiros do modelo base: %s" % ", ".join(sorted(want)))
    out = ctx.outputs[0]["path"]
    os.makedirs(os.path.join(out, "model"), exist_ok=True)
    with core.Tee(os.path.join(out, "train.log")):
        core.seed_all(spec["params"]["seed"])
        items, bad = core.image_items(rows, core.one_input(ctx, "imagens"), spec["classes"], be.size)
        ctx.log("%d imagens de treino, %d de validação, %d classes; semente %d" % (sum(i["split"] == "train" for i in items), sum(i["split"] == "val" for i in items), len(spec["classes"]), spec["params"]["seed"]))
        ps = {r["sha256"] for r in rows if r.get("source") == "pseudo"}
        if ps:
            ctx.log("%d das imagens de treino têm pseudo-labels: anotações escritas por modelos, por confirmar" % sum(i["sha256"] in ps for i in items))
        for b in bad:
            ctx.log("imagem ignorada %s: %s" % (b["sha256"], b["error"]))
        job = core.Job(ctx, spec, sha, items, base)
        job.find_resume()
        if job.distill:
            job.teacher_dir = core.teacher_dir(ctx, spec)
            ctx.log("knowledge distillation (%s) com o professor %s %s" % (job.distill["method"], job.distill["teacher"]["id"], job.distill["teacher"]["version"]))
        r = be.train(job)
        if not job.rows:
            raise TrainError("o treino terminou sem nenhuma época")
        env = core.environment(be.libs)
        for n, p in r["files"].items():
            core.place(p, os.path.join(out, "model", n))
    core.dump(os.path.join(out, "model", "classes.json"), [{k: c[k] for k in ("index", "id", "name")} for c in spec["classes"]])
    core.dump(os.path.join(out, "config.json"), dict(spec, request_sha=sha))
    core.dump(os.path.join(out, "environment.json"), env)
    job.write_metrics(os.path.join(out, "metrics.jsonl"))
    if bad:
        core.dump(os.path.join(out, "skipped.json"), bad)
    be_row = next((x for x in job.rows if x["epoch"] == job.best_epoch), job.rows[-1])
    md = os.path.join(out, "model")
    code = core.code_version(ctx)
    res = {"format": core.RESULT, "run": spec["run"], "request_sha": sha, "framework": impl.FRAMEWORK, "seed": spec["params"]["seed"],
           "files": [{"name": f, "sha256": core.sha256(os.path.join(md, f)), "size": os.path.getsize(os.path.join(md, f))} for f in sorted(os.listdir(md))],
           "best_epoch": be_row["epoch"], "best": {k: v for k, v in be_row.items() if k not in ("epoch", "parts")}, "epochs": job.rows[-1]["epoch"], "resumed_from": job.start or None,
           "stopped_early": job.rows[-1]["epoch"] < job.epochs, "seconds": job.seconds(), "peak_vram_mb": be.vram_mb(), "skipped": len(bad), "package": code, "environment": dict(env, code_sha256=code["code_sha256"])}
    core.dump(os.path.join(out, "result.json"), res)
    return {"best_epoch": res["best_epoch"], "map50": be_row.get("map50"), "map": be_row.get("map"), "epochs": res["epochs"]}


def evaluate(params, ctx):
    be = core.pick_backend(impl.Backend)
    spec, truth, _ = core.read_request(ctx, core.EVAL, impl.FRAMEWORK, "truth.jsonl")
    man, mdl = core.one_input(ctx, "imagens"), core.one_input(ctx, "modelo")
    cl = core.load(os.path.join(mdl, "classes.json"))
    if [(c["index"], c["id"]) for c in cl] != [(c["index"], c["id"]) for c in spec["classes"]]:
        raise TrainError("o modelo não tem as classes do pedido")
    ids = [c["id"] for c in cl]
    conf = float(params.get("conf") or 0) or None
    if spec["split"] == "test" and conf is None:
        raise TrainError("no teste o limiar de confiança vem da validação")
    predict = be.predictor(mdl, spec["imgsz"], [c["name"] for c in cl])
    out = ctx.outputs[0]["path"]
    os.makedirs(out, exist_ok=True)
    P, ms = {}, []
    with open(os.path.join(out, "predictions.jsonl"), "w", encoding="utf-8") as f:
        for k, t in enumerate(truth):
            t0 = time.time()
            P[t["sha256"]] = [(ids[i], [float(x) for x in b], float(c)) for i, b, c in predict(os.path.join(man, "files", t["sha256"]))]
            ms.append(1000 * (time.time() - t0))
            f.write(json.dumps({"sha256": t["sha256"], "detections": [{"class": i, "box": [round(x, 1) for x in b], "conf": round(c, 4)} for i, b, c in P[t["sha256"]]]}) + "\n")
            ctx.progress(100.0 * (k + 1) / len(truth), "%d de %d imagens" % (k + 1, len(truth)))
    m = core.evaluate(truth, P, ids, conf)
    ms = sorted(ms[1:] or ms)   # a primeira inclui o arranque da GPU
    m.update(format=core.EVAL, run=spec["run"], split=spec["split"], truth_sha=spec["truth_sha"], ms_per_image=round(ms[len(ms) // 2], 1), peak_vram_mb=be.vram_mb(), package=core.code_version(ctx))
    core.dump(os.path.join(out, "metrics.json"), m)
    core.dump(os.path.join(out, "environment.json"), core.environment(be.libs))
    ctx.log("%s: mAP50 %s, mAP50-95 %s em %d imagens (limiar %s)" % (spec["split"], m["total"]["ap50"], m["total"]["ap"], len(truth), m["conf"]))
    return {"ap50": m["total"]["ap50"], "ap": m["total"]["ap"], "images": len(truth), "conf": m["conf"]}


def predict(params, ctx):
    be = core.pick_backend(impl.Backend)
    spec, rows, _ = core.read_request(ctx, core.PREDICT, impl.FRAMEWORK, "items.jsonl")
    man, mdl, out = core.one_input(ctx, "imagens"), core.one_input(ctx, "modelo"), ctx.outputs[0]["path"]
    cl, want = core.load(os.path.join(mdl, "classes.json")), {c["id"] for c in spec["classes"]}
    if not want & {c["id"] for c in cl}:
        raise TrainError("este modelo não conhece nenhuma das classes pedidas")
    fn = be.predictor(mdl, spec["imgsz"], [c["name"] for c in cl])
    os.makedirs(out, exist_ok=True)
    bad, n = 0, 0
    for k in range(0, len(rows), 500):
        with open(os.path.join(out, "proposals-%05d.jsonl" % (k // 500)), "w", encoding="utf-8") as f:
            for i, r in enumerate(rows[k:k + 500]):
                p = os.path.join(man, "files", r["sha256"])
                try:
                    w, h = be.size(p)
                    d = [(cl[c]["id"], core.clip_box(b, w, h), s) for c, b, s in fn(p) if cl[c]["id"] in want and s >= spec["conf"]]
                except (OSError, ValueError) as e:
                    bad += 1
                    ctx.log("imagem ignorada %s: %s" % (r["sha256"][:12], str(e)[:200]))
                    continue
                d = [x for x in d if x[1]]
                n += len(d)
                f.write(json.dumps({"sha256": r["sha256"], "width": w, "height": h, "annotations": [{"type": "bbox", "class": {"id": c}, "bbox": {"x": round(b[0], 2), "y": round(b[1], 2), "w": round(b[2] - b[0], 2), "h": round(b[3] - b[1], 2)},
                                                                                                       "confidence": round(float(s), 4)} for c, b, s in d]}, separators=(",", ":")) + "\n")
                ctx.progress(100.0 * (k + i + 1) / len(rows), "%d de %d imagens" % (k + i + 1, len(rows)))
    core.dump(os.path.join(out, "run.json"), {"format": core.PREDICT, "run": spec["run"], "images": len(rows) - bad, "failed": bad, "detections": n, "complete": True, "peak_vram_mb": be.vram_mb(), "package": core.code_version(ctx)})
    return {"images": len(rows) - bad, "detections": n, "failed": bad}
