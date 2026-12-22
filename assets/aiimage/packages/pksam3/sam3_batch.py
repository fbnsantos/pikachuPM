# -*- coding: utf-8 -*-
"""pksam3.batch — segmentação em lote como trabalho do Job Manager (milhares de imagens), sem passar pelo Model Runtime.
  entradas: [0] manifesto ai-datasets (o agente transfere os originais para files/<sha256>) · [1] pedido ai-derived (spec.json + items.jsonl)
  saída [0]: proposals-NNNNN.jsonl (uma linha por imagem: {"sha256","width","height","annotations":[…]}), run.json, failed.jsonl, progress.json
items.jsonl: {"sha256", "prompts": [{kind, class_id, text?, boxes?}…]}   (lote só aceita text/exemplar/box: o modelo decide por si; sem cliques)
Retoma por fragmentos; as propostas continuam por validar (o PK importa-as como pending; só uma política explícita as valida)."""
import hashlib
import json
import os
import time

import sam3_core as core

FORMAT = "pksam3-batch/1"


class BatchError(Exception):
    pass


def _jsonl(path):
    with open(path, encoding="utf-8") as f:
        for l in f:
            if l.strip():
                yield json.loads(l)


def _code(ctx):
    """Que código produziu este lote (página Experiments): pacote, versão e SHA-256 dos seus ficheiros .py."""
    here, h = os.path.dirname(os.path.abspath(__file__)), hashlib.sha256()
    for n in sorted(x for x in os.listdir(here) if x.endswith(".py")):
        with open(os.path.join(here, n), "rb") as f:
            h.update(("%s %s\n" % (n, hashlib.sha256(f.read()).hexdigest())).encode())
    s = getattr(ctx, "spec", None) or {}
    return {"name": s.get("package") or os.path.basename(here), "version": str(s.get("package_version") or ""), "code_sha256": h.hexdigest()}


def _dump(path, obj):
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(obj, f, ensure_ascii=False, sort_keys=True)
    os.replace(tmp, path)


def batch(params, ctx, engine=None):
    t0 = time.time()
    if len(ctx.inputs) < 2 or not ctx.outputs:
        raise BatchError("a tarefa precisa do manifesto, do pedido e de uma saída")
    man_dir, req_dir, out = ctx.inputs[0]["path"], ctx.inputs[1]["path"], ctx.outputs[0]["path"]
    os.makedirs(out, exist_ok=True)
    with open(os.path.join(req_dir, "spec.json"), encoding="utf-8") as f:
        spec = json.load(f)
    if spec.get("format") != FORMAT:
        raise BatchError("pedido noutro formato (%s): actualiza o pacote pksam3" % spec.get("format"))
    model = spec["model"]
    cfg = dict(core.LOAD_SCHEMA_DEFAULTS)
    cfg.update(spec.get("config") or {})
    if engine is None:
        mdir = os.path.join(ctx.data_dir or "", "models", model["id"], model["version"])
        if cfg["backend"] != "fake" and not os.path.isfile(os.path.join(mdir, "model.json")):
            raise BatchError("o modelo %s %s não está instalado neste servidor" % (model["id"], model["version"]))
        device = "cuda:0" if os.environ.get("CUDA_VISIBLE_DEVICES", "0") not in ("", "-1") and cfg["backend"] != "fake" else "cpu"
        engine = core.Engine(core.make_backend(cfg, mdir, device), cfg, model["version"], "s3:ai-models/models/%s/%s/" % (model["id"], model["version"]))
    opts = {"threshold": cfg["threshold"], "mask_threshold": cfg["mask_threshold"], "max_results": int(spec.get("max_results") or 100)}
    items = sorted(_jsonl(os.path.join(req_dir, "items.jsonl")), key=lambda it: it["sha256"])
    shard = int(params.get("shard_rows") or 200)
    prog_path = os.path.join(out, "progress.json")
    prog = {"done": [], "images": 0, "proposals": 0, "failed": 0}
    if os.path.isfile(prog_path):
        with open(prog_path, encoding="utf-8") as f:
            prog = json.load(f)
    fails = open(os.path.join(out, "failed.jsonl"), "a", encoding="utf-8")
    try:
        for c in range((len(items) + shard - 1) // shard):
            if c in prog["done"]:
                continue
            if getattr(ctx, "stopping", False):
                break
            lines = []
            for it in items[c * shard:(c + 1) * shard]:
                path = os.path.join(man_dir, "files", it["sha256"])
                try:
                    if not os.path.isfile(path):
                        raise BatchError("original não transferido")
                    r = engine.segment(path, it["sha256"], it["prompts"], opts, None, None, spec.get("run"))
                    lines.append(json.dumps({"sha256": it["sha256"], "width": r["image"]["width"], "height": r["image"]["height"], "annotations": r["annotations"],
                                             "dropped": r["dropped"], "total_ms": r["timing"]["total_ms"]}, ensure_ascii=False, separators=(",", ":")))
                    prog["proposals"] += len(r["annotations"])
                    prog["images"] += 1
                except (core.Sam3Error, BatchError, OSError) as e:
                    fails.write(json.dumps({"sha256": it["sha256"], "error": str(e)[:300]}) + "\n")
                    prog["failed"] += 1
                if engine.sessions is not None and prog["images"] % 50 == 0:
                    engine.relieve()
            tmp = os.path.join(out, "proposals-%05d.jsonl.tmp" % c)
            with open(tmp, "w", encoding="utf-8") as f:
                f.write("\n".join(lines) + ("\n" if lines else ""))
            os.replace(tmp, os.path.join(out, "proposals-%05d.jsonl" % c))
            prog["done"].append(c)
            _dump(prog_path, prog)
            if hasattr(ctx, "progress"):
                ctx.progress(100.0 * len(prog["done"]) / max(1, (len(items) + shard - 1) // shard))
    finally:
        fails.close()
    complete = len(prog["done"]) == (len(items) + shard - 1) // shard
    run = {"format": FORMAT, "run": spec.get("run"), "model": model, "config": {k: cfg[k] for k in ("backend", "dtype", "threshold", "mask_threshold")},
           "items": len(items), "images": prog["images"], "proposals": prog["proposals"], "failed": prog["failed"], "complete": complete,
           "seconds": round(time.time() - t0, 1), "stats": engine.stats.summary(), "shards": sorted(prog["done"]), "package": _code(ctx)}
    _dump(os.path.join(out, "run.json"), run)
    return run
