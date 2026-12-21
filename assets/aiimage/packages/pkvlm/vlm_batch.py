# -*- coding: utf-8 -*-
"""pkvlm.batch — perguntas a um VLM local como trabalho do Job Manager, com retoma por fragmentos.
  entradas: [0] pedido ai-derived (spec.json, items.jsonl) · [1] manifesto ai-datasets (originais em files/<sha256>; não existe no modo think)
  saída [0]: results-NNNNN.jsonl, run.json, failed.jsonl, progress.json
Modos: filter {id, sha256} · classify {id, sha256} · verify {id, sha256, regions[{id, box, label}]} · think {id, text}"""
import json
import os
import time

import vlm_core as core

FORMAT = "pkvlm-batch/1"
MODES = ("filter", "classify", "verify", "think")


class BatchError(Exception):
    pass


def _dump(path, obj):
    with open(path + ".tmp", "w", encoding="utf-8") as f:
        json.dump(obj, f, ensure_ascii=False, sort_keys=True)
    os.replace(path + ".tmp", path)


def batch(params, ctx, engine=None):
    t0 = time.time()
    if not ctx.inputs or not ctx.outputs:
        raise BatchError("a tarefa precisa do pedido e de uma saída")
    req, out = ctx.inputs[0]["path"], ctx.outputs[0]["path"]
    files = os.path.join(ctx.inputs[1]["path"], "files") if len(ctx.inputs) > 1 else None
    os.makedirs(out, exist_ok=True)
    with open(os.path.join(req, "spec.json"), encoding="utf-8") as f:
        spec = json.load(f)
    if spec.get("format") != FORMAT or spec.get("mode") not in MODES:
        raise BatchError("pedido noutro formato (%s): actualiza o pacote pkvlm" % spec.get("format"))
    mode, model = spec["mode"], spec["model"]
    with open(os.path.join(req, "items.jsonl"), encoding="utf-8") as f:
        items = sorted((json.loads(l) for l in f if l.strip()), key=lambda i: i["id"])
    if engine is None:
        mdir = os.path.join(ctx.data_dir or "", "models", model["id"], model["version"])
        cfg = spec.get("config") or {}
        if cfg.get("backend") != "fake" and not os.path.isfile(os.path.join(mdir, "model.json")):
            raise BatchError("o modelo %s %s não está instalado neste servidor" % (model["id"], model["version"]))
        dev = "cuda:0" if os.environ.get("CUDA_VISIBLE_DEVICES", "0") not in ("", "-1") else "cpu"
        engine = core.Engine(core.make_backend(cfg, mdir, dev), cfg)

    def one(it):
        if mode == "think":
            return dict(engine.think(it["text"]), id=it["id"])
        p = os.path.join(files or "", it["sha256"])
        if not files or not os.path.isfile(p):
            raise BatchError("original não transferido")
        r = engine.filter(p, spec["question"]) if mode == "filter" else engine.classify(p, spec["classes"]) if mode == "classify" else engine.verify(p, it["regions"], spec.get("question") or "")
        return dict(r, sha256=it["sha256"])
    size = int(params.get("shard_rows") or 100)
    n = (len(items) + size - 1) // size
    ppath = os.path.join(out, "progress.json")
    prog = {"done": [], "images": 0, "failed": 0}
    if os.path.isfile(ppath):
        with open(ppath, encoding="utf-8") as f:
            prog = json.load(f)
    for c in range(n):
        if c in prog["done"]:
            continue
        lines, bad = [], []
        for k, it in enumerate(items[c * size:(c + 1) * size]):
            if ctx.stopping:
                break
            try:
                lines.append(json.dumps(one(it), ensure_ascii=False, separators=(",", ":")))
            except (core.VlmError, BatchError, OSError, ValueError) as e:
                if mode == "think":
                    raise
                bad.append(json.dumps({"id": it["id"], "error": str(e)[:300]}, ensure_ascii=False))
            ctx.progress(100.0 * (c * size + k + 1) / len(items), "%s %d/%d" % (mode, c * size + k + 1, len(items)))
        if ctx.stopping:
            break
        p = os.path.join(out, "results-%05d.jsonl" % c)
        with open(p + ".tmp", "w", encoding="utf-8") as f:
            f.write("".join(l + "\n" for l in lines))
        os.replace(p + ".tmp", p)
        with open(os.path.join(out, "failed.jsonl"), "a", encoding="utf-8") as f:
            f.write("".join(l + "\n" for l in bad))
        prog["done"].append(c)
        prog["images"] += len(lines)
        prog["failed"] += len(bad)
        _dump(ppath, prog)
    if prog["failed"] and not prog["images"]:
        raise BatchError("nenhum item processado: ver failed.jsonl")
    run = {"format": FORMAT, "run": spec.get("run"), "model": model, "mode": mode, "items": len(items), "images": prog["images"], "failed": prog["failed"], "shards": sorted(prog["done"]),
           "complete": len(prog["done"]) == n, "seconds": round(time.time() - t0, 1)}
    _dump(os.path.join(out, "run.json"), run)
    return run
