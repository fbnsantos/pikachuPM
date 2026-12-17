# -*- coding: utf-8 -*-
"""pkdino — plugins de embeddings DINOv3 e análise por semelhança, nos servidores emparelhados (nunca no PK).

  pkdino.embed    entradas: [0] manifesto ai-datasets (o agente transfere os originais do ai-raw para files/<sha256>)
                            [1] pedido ai-derived (spec.json + items.jsonl)
                  saída [0]: fragmentos vectors-NNNNN.f16 + meta-NNNNN.jsonl + run.json (modelo, versão, parâmetros, dimensões, pesos)
                  items.jsonl: {"ref", "sha256", "kind": image|roi|object, "box"?: [x1,y1,x2,y2], "ann_uid"?, "dataset_id"?, "class"?}
  pkdino.index    entradas: [0] pedido (spec.json) · [1..] saídas de pkdino.embed (ordem de spec.runs) ; saída [0]: versão do índice
  pkdino.project  entradas: [0] pedido (spec.json: params, allowed_runs) · [1] versão do índice ; saída [0]: projection.json (PCA/UMAP 2D, clusters,
                  outliers, suspeitas de classe errada, semelhança entre classes) — a vista interactiva do Data Explorer
  pkdino.analyze  entradas: [0] pedido (spec.json: op, params, queries, allowed_runs) · [1] versão do índice · [2] manifesto com os originais das
                  consultas (opcional) ; saída [0]: result.json (+ assignment.jsonl no clustering)
"""
import json
import os
import time

import dino_core
import projection
import vindex

EMBED_FORMAT = "pkdino-embed/1"
RESULT_FORMAT = "pkdino-result/1"
KINDS = ("image", "roi", "object")


class DinoJobError(Exception):
    pass


def _read_jsonl(path):
    with open(path, encoding="utf-8") as f:
        for line in f:
            if line.strip():
                yield json.loads(line)


def _json_dump(path, obj):
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(obj, f, ensure_ascii=False, sort_keys=True)
    os.replace(tmp, path)


def model_dir_of(ctx, model):
    d = os.path.join(ctx.data_dir or "", "models", model["id"], model["version"])
    if not os.path.isfile(os.path.join(d, "model.json")):
        raise DinoJobError("o modelo %s %s não está instalado neste servidor (Models → Servidores → Instalar)" % (model["id"], model["version"]))
    return d


def model_weights(d):
    try:
        with open(os.path.join(d, "model.json"), encoding="utf-8") as f:
            meta = json.load(f)
        return [{"name": x["name"], "sha256": x["sha256"]} for x in meta.get("files", [])], (meta.get("manifest") or {}).get("license")
    except (OSError, ValueError, KeyError):
        return [], None


def embed(params, ctx, embedder=None):
    t0 = time.time()
    if len(ctx.inputs) < 2 or not ctx.outputs:
        raise DinoJobError("a tarefa precisa do manifesto, do pedido e de uma saída")
    man_dir, req_dir, out = ctx.inputs[0]["path"], ctx.inputs[1]["path"], ctx.outputs[0]["path"]
    os.makedirs(out, exist_ok=True)
    with open(os.path.join(req_dir, "spec.json"), encoding="utf-8") as f:
        spec = json.load(f)
    if spec.get("format") != EMBED_FORMAT:
        raise DinoJobError("pedido noutro formato (%s): actualiza o pacote pkdino" % spec.get("format"))
    model = spec["model"]
    cfg = dino_core.norm_config(spec.get("embedding"))
    mdir = model_dir_of(ctx, model) if cfg["backend"] != "fake" else (ctx.data_dir or "")
    if embedder is None:
        embedder = dino_core.Embedder(cfg, mdir)
    be = embedder.be
    weights, lic = model_weights(mdir) if cfg["backend"] != "fake" else ([], None)
    items = [it for it in _read_jsonl(os.path.join(req_dir, "items.jsonl"))]
    items.sort(key=lambda it: (it["sha256"], it.get("ref", "")))
    shard_rows = int(params.get("shard_rows") or 20000)
    prog_path = os.path.join(out, "progress.json")
    prog = {"done": [], "shards": [], "failed": 0, "counts": {}}
    if os.path.isfile(prog_path):
        with open(prog_path, encoding="utf-8") as f:
            prog = json.load(f)
    nchunk = (len(items) + shard_rows - 1) // shard_rows
    fails = open(os.path.join(out, "failed.jsonl"), "a", encoding="utf-8")
    try:
        for c in range(nchunk):
            if c in prog["done"]:
                continue
            if getattr(ctx, "stopping", False):
                break
            chunk = items[c * shard_rows:(c + 1) * shard_rows]
            vecs, metas, pending = [], [], []

            def flush():
                if pending:
                    vs = be.embed([p[0] for p in pending])
                    for v, p in zip(vs, pending):
                        vecs.append(v)
                        metas.append(p[1])
                    del pending[:]
            i = 0
            while i < len(chunk):
                sha = chunk[i]["sha256"]
                group = []
                while i < len(chunk) and chunk[i]["sha256"] == sha:
                    group.append(chunk[i])
                    i += 1
                path = os.path.join(man_dir, "files", sha)
                try:
                    if not os.path.isfile(path):
                        raise DinoJobError("original não transferido")
                    im = be.open(path)
                    w, h = be.size_of(im)
                    for it in group:
                        kind = it.get("kind", "image")
                        if kind not in KINDS:
                            raise DinoJobError("kind inválido: %s" % kind)
                        box = None
                        if kind != "image":
                            b = it.get("box")
                            if not (isinstance(b, list) and len(b) == 4):
                                fails.write(json.dumps({"ref": it.get("ref"), "sha256": sha, "error": "box em falta"}) + "\n")
                                prog["failed"] += 1
                                continue
                            box = [max(0.0, min(float(b[0]), w)), max(0.0, min(float(b[1]), h)), max(0.0, min(float(b[2]), w)), max(0.0, min(float(b[3]), h))]
                            if box[2] - box[0] < 1 or box[3] - box[1] < 1:
                                fails.write(json.dumps({"ref": it.get("ref"), "sha256": sha, "error": "região vazia"}) + "\n")
                                prog["failed"] += 1
                                continue
                        crop = be.crop(im, box)
                        meta = {"id": it["ref"], "sha256": sha, "kind": kind, "w": w, "h": h}
                        for k in ("ann_uid", "dataset_id", "class", "origin", "status", "model", "confidence"):
                            if it.get(k) is not None:
                                meta[k] = it[k]
                        if box:
                            meta["box"] = [round(v, 1) for v in box]
                        pending.append((crop, meta))
                        if len(pending) >= cfg["batch_size"]:
                            flush()
                except (DinoJobError, OSError, ValueError) as e:
                    for it in group:
                        fails.write(json.dumps({"ref": it.get("ref"), "sha256": sha, "error": str(e)[:200]}) + "\n")
                        prog["failed"] += 1
            flush()
            fails.flush()
            sh = None
            if vecs:
                vn, mn = "vectors-%05d.f16" % c, "meta-%05d.jsonl" % c
                with open(os.path.join(out, vn + ".tmp"), "wb") as f:
                    for v in vecs:
                        f.write(dino_core.pack_f16(v))
                with open(os.path.join(out, mn + ".tmp"), "w", encoding="utf-8") as f:
                    for m in metas:
                        f.write(json.dumps(m, ensure_ascii=False, sort_keys=True) + "\n")
                os.replace(os.path.join(out, vn + ".tmp"), os.path.join(out, vn))
                os.replace(os.path.join(out, mn + ".tmp"), os.path.join(out, mn))
                sh = {"vectors": vn, "meta": mn, "rows": len(vecs), "chunk": c}
                prog["shards"].append(sh)
                for m in metas:
                    prog["counts"][m["kind"]] = prog["counts"].get(m["kind"], 0) + 1
            prog["done"].append(c)
            _json_dump(prog_path, prog)
            ctx.progress(100.0 * len(prog["done"]) / max(nchunk, 1), "%d/%d fragmentos" % (len(prog["done"]), nchunk), force=True)
    finally:
        fails.close()
    complete = len(prog["done"]) == nchunk
    count = sum(s["rows"] for s in prog["shards"])
    run = {"format": EMBED_FORMAT, "run": spec["run"], "dims": embedder.dims, "count": count, "failed": prog["failed"], "kinds": prog["counts"],
           "model": dict(model, weights=weights, license=(lic or {}).get("spdx") if isinstance(lic, dict) else None),
           "params": dict(cfg, **{k: embedder.info().get(k) for k in ("revision", "device", "dtype") if embedder.info().get(k)}),
           "shards": sorted(prog["shards"], key=lambda s: s["chunk"]), "complete": complete, "created_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
           "elapsed_s": round(time.time() - t0, 1)}
    _json_dump(os.path.join(out, "run.json"), run)
    if not complete:
        raise DinoJobError("interrompido: %d de %d fragmentos (a tarefa retoma deste ponto)" % (len(prog["done"]), nchunk))
    if count == 0:
        raise DinoJobError("nenhum embedding calculado (%d itens falharam; ver failed.jsonl)" % prog["failed"])
    return {"count": count, "failed": prog["failed"], "dims": embedder.dims, "kinds": prog["counts"]}


def index(params, ctx):
    if len(ctx.inputs) < 2 or not ctx.outputs:
        raise DinoJobError("a tarefa precisa do pedido, das execuções de embeddings e de uma saída")
    with open(os.path.join(ctx.inputs[0]["path"], "spec.json"), encoding="utf-8") as f:
        spec = json.load(f)
    dirs = [i["path"] for i in ctx.inputs[1:]]
    if len(dirs) != len(spec.get("runs") or []):
        raise DinoJobError("%d execuções pedidas, %d recebidas" % (len(spec.get("runs") or []), len(dirs)))
    for d, ru in zip(dirs, spec["runs"]):
        if vindex.read_run(d)["run"] != ru:
            raise DinoJobError("execução %s não corresponde à entrada" % ru)
    m = vindex.build(ctx.outputs[0]["path"], dirs, spec, log=ctx.log)
    return {"count": m["count"], "dims": m["dims"], "type": m["type"], "faiss": m["faiss"]}


def analyze(params, ctx, embedder_factory=None):
    t0 = time.time()
    if len(ctx.inputs) < 2 or not ctx.outputs:
        raise DinoJobError("a tarefa precisa do pedido, do índice e de uma saída")
    req, idir, out = ctx.inputs[0]["path"], ctx.inputs[1]["path"], ctx.outputs[0]["path"]
    os.makedirs(out, exist_ok=True)
    with open(os.path.join(req, "spec.json"), encoding="utf-8") as f:
        spec = json.load(f)
    idx = vindex.Index(idir)
    op = spec.get("op")
    if op not in vindex.OPS:
        raise DinoJobError("operação desconhecida: %s" % op)
    p = dict(spec.get("params") or {}, allowed_runs=spec.get("allowed_runs"))
    if op == "search":
        p["queries"] = spec.get("queries") or []
    embed_fn = None
    if op == "search" and any(not (q.get("ref") in idx.by_id) for q in p["queries"]):
        files = os.path.join(ctx.inputs[2]["path"], "files") if len(ctx.inputs) > 2 else None
        holder = {}

        def embed_fn(q):
            if "e" not in holder:
                m = idx.m["model"]
                cfgp = {k: idx.m["params"].get(k) for k in ("backend", "size", "pooling", "norm", "crop_mode", "context", "dtype") if idx.m["params"].get(k) is not None}
                holder["e"] = (embedder_factory or dino_core.Embedder)(cfgp, model_dir_of(ctx, m) if cfgp.get("backend") != "fake" else (ctx.data_dir or ""))
            path = os.path.join(files or "", q.get("sha256") or "x")
            if not os.path.isfile(path):
                raise DinoJobError("a imagem da consulta não foi transferida")
            e = holder["e"]
            im = e.be.open(path)
            w, h = e.be.size_of(im)
            box = q.get("box")
            if box:
                box = [max(0.0, min(float(box[0]), w)), max(0.0, min(float(box[1]), h)), max(0.0, min(float(box[2]), w)), max(0.0, min(float(box[3]), h))]
            return e.be.embed([e.be.crop(im, box)])[0]
    res = vindex.OPS[op](idx, p) if op != "search" else vindex.op_search(idx, p, embed_fn)
    assign = res.pop("assign", None)
    if assign is not None:
        with open(os.path.join(out, "assignment.jsonl"), "w", encoding="utf-8") as f:
            for i, c in enumerate(assign):
                f.write(json.dumps({"i": i, "id": idx.metas[i]["id"], "cluster": c}) + "\n")
        res["assignment_file"] = "assignment.jsonl"
    result = {"format": RESULT_FORMAT, "op": op, "index": {"uuid": idx.m.get("index_uuid"), "version": idx.m.get("version"), "count": idx.n, "dims": idx.dims,
                                                           "engine": idx.engine, "model": idx.m["model"], "params": idx.m["params"]},
              "params": {k: v for k, v in (spec.get("params") or {}).items()}, "elapsed_s": round(time.time() - t0, 2), "result": res}
    _json_dump(os.path.join(out, "result.json"), result)
    return {"op": op, "elapsed_s": result["elapsed_s"], "engine": idx.engine}


def project(params, ctx):
    t0 = time.time()
    if len(ctx.inputs) < 2 or not ctx.outputs:
        raise DinoJobError("a tarefa precisa do pedido, do índice e de uma saída")
    with open(os.path.join(ctx.inputs[0]["path"], "spec.json"), encoding="utf-8") as f:
        spec = json.load(f)
    idx = vindex.Index(ctx.inputs[1]["path"])
    out = ctx.outputs[0]["path"]
    os.makedirs(out, exist_ok=True)
    try:
        res = projection.project(idx, spec.get("params") or {}, spec.get("allowed_runs"))
    except projection.ProjectionError as e:
        raise DinoJobError(str(e))
    res["elapsed_s"] = round(time.time() - t0, 2)
    res["projection_uuid"] = spec.get("projection_uuid")
    _json_dump(os.path.join(out, "projection.json"), res)
    return {"n": res["n"], "method": res["method"], "elapsed_s": res["elapsed_s"]}
