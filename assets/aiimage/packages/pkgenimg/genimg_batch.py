# -*- coding: utf-8 -*-
"""pkgenimg.batch — imagens sintéticas a partir de imagens de treino, como trabalho do Job Manager, com retoma por fragmentos.
  entradas: [0] manifesto ai-datasets (originais em files/<sha256>) · [1] pedido ai-derived (spec.json, items.jsonl {sha256})
  saída [0]: images/<sha256>.jpg, thumbs/<sha256>.jpg, before/<original>.jpg, results-NNNNN.jsonl, failed.jsonl, progress.json, run.json
Nada entra em datasets daqui: o PK mostra os resultados e uma pessoa escolhe os que ficam."""
import json
import os
import time

import genimg_core as core

FORMAT = "pkgenimg-batch/1"
THUMB = 512


class BatchError(Exception):
    pass


def _dump(path, obj):
    with open(path + ".tmp", "w", encoding="utf-8") as f:
        json.dump(obj, f, ensure_ascii=False, sort_keys=True)
    os.replace(path + ".tmp", path)


def batch(params, ctx, engine=None):
    t0 = time.time()
    if len(ctx.inputs) < 2 or not ctx.outputs:
        raise BatchError("a tarefa precisa das imagens, do pedido e de uma saída")
    files, req, out = os.path.join(ctx.inputs[0]["path"], "files"), ctx.inputs[1]["path"], ctx.outputs[0]["path"]
    for d in ("images", "thumbs", "before"):
        os.makedirs(os.path.join(out, d), exist_ok=True)
    with open(os.path.join(req, "spec.json"), encoding="utf-8") as f:
        spec = json.load(f)
    if spec.get("format") != FORMAT:
        raise BatchError("pedido noutro formato (%s): actualiza o pacote pkgenimg" % spec.get("format"))
    model, prompt, seed, nv = spec["model"], str(spec["prompt"]), int(spec["seed"]), int(spec["variants"])
    with open(os.path.join(req, "items.jsonl"), encoding="utf-8") as f:
        items = sorted(json.loads(l)["sha256"] for l in f if l.strip())
    if engine is None:
        mdir = os.path.join(ctx.data_dir or "", "models", model["id"], model["version"])
        cfg = spec.get("config") or {}
        if cfg.get("backend") != "fake" and not os.path.isfile(os.path.join(mdir, "model.json")):
            raise BatchError("o modelo %s %s não está instalado neste servidor" % (model["id"], model["version"]))
        dev = "cuda:0" if os.environ.get("CUDA_VISIBLE_DEVICES", "0") not in ("", "-1") else "cpu"
        engine = core.Engine(core.make_backend(cfg, mdir, dev), cfg)
    be = engine.be
    size = int(params.get("shard_rows") or 10)
    n = (len(items) + size - 1) // size
    ppath = os.path.join(out, "progress.json")
    prog = {"done": [], "images": 0, "failed": 0}
    if os.path.isfile(ppath):
        with open(ppath, encoding="utf-8") as f:
            prog = json.load(f)
    total, first = len(items) * nv, None

    def one(sha, v, im):
        s = core.seed_for(seed, sha, v)
        t = time.time()
        res = engine.edit(im, prompt, s)
        tmp = os.path.join(out, "images", ".tmp-%s-%d" % (sha[:16], v))
        be.save(res, tmp)
        h = core.sha_file(tmp)
        os.replace(tmp, os.path.join(out, "images", h + ".jpg"))
        be.save(res, os.path.join(out, "thumbs", h + ".jpg"), THUMB)
        w, hh = be.size(res)
        return {"src": sha, "variant": v, "seed": s, "sha256": h, "width": w, "height": hh, "size": os.path.getsize(os.path.join(out, "images", h + ".jpg")), "seconds": round(time.time() - t, 2)}

    for c in range(n):
        if c in prog["done"]:
            continue
        lines, bad = [], []
        for k, sha in enumerate(items[c * size:(c + 1) * size]):
            im = None
            for v in range(nv):
                if ctx.stopping:
                    break
                try:
                    if im is None:
                        p = os.path.join(files, sha)
                        if not os.path.isfile(p):
                            raise BatchError("original não transferido")
                        im = be.open(p)
                        be.save(im, os.path.join(out, "before", sha + ".jpg"), THUMB)
                    lines.append(one(sha, v, im))
                except (core.GenError, BatchError, OSError, ValueError, RuntimeError) as e:   # RuntimeError inclui falta de memória na GPU
                    first = first or str(e)[:300]
                    bad.append({"src": sha, "variant": v, "error": str(e)[:300]})
                    if im is None:
                        bad += [{"src": sha, "variant": x, "error": str(e)[:300]} for x in range(v + 1, nv)]
                        break
                d = (c * size + k) * nv + v + 1
                ctx.progress(100.0 * d / total, "imagem %d de %d" % (d, total))
        if ctx.stopping:
            break
        p = os.path.join(out, "results-%05d.jsonl" % c)
        with open(p + ".tmp", "w", encoding="utf-8") as f:
            f.write("".join(json.dumps(x, sort_keys=True) + "\n" for x in lines))
        os.replace(p + ".tmp", p)
        with open(os.path.join(out, "failed.jsonl"), "a", encoding="utf-8") as f:
            f.write("".join(json.dumps(x, ensure_ascii=False, sort_keys=True) + "\n" for x in bad))
        prog["done"].append(c)
        prog["images"] += len(lines)
        prog["failed"] += len(bad)
        _dump(ppath, prog)
        if not prog["images"] and prog["failed"] >= 3:   # nada funciona: não vale a pena insistir nas restantes
            break
    if prog["failed"] and not prog["images"]:
        raise BatchError("nenhuma imagem gerada: %s" % (first or "ver failed.jsonl"))
    run = {"format": FORMAT, "run": spec.get("run"), "model": model, "images": prog["images"], "failed": prog["failed"], "shards": sorted(prog["done"]), "complete": len(prog["done"]) == n,
           "seconds": round(time.time() - t0, 1), "backend": be.name, "pipeline": be.kind, "placement": be.placement, "quant": be.quant}
    _dump(os.path.join(out, "run.json"), run)
    return run
