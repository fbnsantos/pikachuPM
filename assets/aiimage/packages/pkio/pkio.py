# -*- coding: utf-8 -*-
"""Pacote pkio: importação e exportação de datasets (tarefas do Job Manager, só biblioteca padrão).

ds_import — lê uma origem (pasta do servidor, MinIO, S3 externo, ZIP/TAR, Git/LFS), reconhece o formato (COCO,
YOLO, Pascal VOC, LabelMe ou só imagens), verifica tudo e escreve nos resultados da tarefa
(ai-derived/imports/<tarefa>/):
    report.json        resumo, classes da origem (tal como estão), problemas (duplicados, ficheiros inválidos,
                       anotações inconsistentes), proveniência;
    images.jsonl       uma linha por imagem única: nome, SHA-256, tamanho, dimensões, todos os caminhos;
    annotations.jsonl  um documento pk-aiimage-annotation 1.0 por imagem (origin import, coordenadas em píxeis da
                       imagem original, ext.source = ficheiro e posição de origem);
    classes.json       as classes da origem (id, nome, id na origem) — o PK nunca as altera sozinho;
    sources.jsonl      os ficheiros de anotação originais (também guardados no ai-raw, imutáveis).
As imagens (e os ficheiros de anotação) vão para o ai-raw endereçadas pelo conteúdo (duplicados não se enviam).
Nada é escrito no dataset: o PK mostra o relatório e só aplica quando alguém confirma.

ds_export — converte uma versão publicada (manifesto + anotações escritas pelo PK) para COCO, YOLO, Pascal VOC,
LabelMe, só imagens ou o formato interno, por split, e grava o arquivo nos resultados (ai-derived/exports/…)."""
import hashlib
import json
import os
import shutil
import tarfile
import time
import zipfile

import pk_annotation as pka
import pkio_formats as F
import pkio_sources as S

SKIP_DIRS = {".git", "__MACOSX", ".svn", ".hg", ".DS_Store"}
ANN_EXT = {".json", ".xml", ".txt", ".yaml", ".yml", ".names", ".labels"}
MAX_PROBLEMS = 20000
READER_REJECT = {"unknown_class", "duplicate_ann_id", "bad_geometry", "bad_line", "orphan_annotation"}   # anotações recusadas na leitura
FMT_NAME = {"coco": "COCO", "yolo": "YOLO", "voc": "Pascal VOC", "labelme": "LabelMe", "images": "imagens"}


def _now():
    return time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())


def _scan(root):
    out = []
    for d, dirs, fs in os.walk(root):
        dirs[:] = sorted(x for x in dirs if x not in SKIP_DIRS and not x.startswith("."))
        for f in sorted(fs):
            if f.startswith(".") or f in ("Thumbs.db", "desktop.ini"):
                continue
            p = os.path.join(d, f)
            if os.path.isfile(p) and not os.path.islink(p):
                out.append(os.path.relpath(p, root).replace(os.sep, "/"))
    return out


def _ann_id(sha, src):
    return "i" + hashlib.sha1(("%s|%s|%s" % (sha, src.get("file"), src.get("ref"))).encode("utf-8")).hexdigest()[:24]


def _clip(a, W, H, tol, src):
    """Coordenadas fora da imagem até tol píxeis → encostadas à margem, com os valores originais em ext.source.
    Devolve True se alterou."""
    if tol <= 0:
        return False
    orig, changed = {}, [False]

    def c(v, hi):
        if v is None:
            return v
        if -tol <= v < 0:
            changed[0] = True
            return 0
        if hi < v <= hi + tol:
            changed[0] = True
            return hi
        return v
    t = a["type"]
    if "bbox" in a and isinstance(a["bbox"], dict):
        b = dict(a["bbox"])
        x1, y1 = c(b["x"], W), c(b["y"], H)
        x2, y2 = c(b["x"] + b["w"], W), c(b["y"] + b["h"], H)
        nb = {"x": F.r6(x1), "y": F.r6(y1), "w": F.r6(x2 - x1), "h": F.r6(y2 - y1)}
        if nb != b:
            orig["bbox"], a["bbox"] = b, nb
    if t == "polygon":
        ch0 = changed[0]
        polys = [{"outer": [[c(x, W), c(y, H)] for x, y in p["outer"]], **({"holes": [[[c(x, W), c(y, H)] for x, y in h] for h in p["holes"]]} if p.get("holes") else {})} for p in a["polygons"]]
        if changed[0] and not ch0:
            orig["polygons"], a["polygons"] = a["polygons"], polys
    if t == "keypoints":
        ch0 = changed[0]
        kps = [dict(k, x=c(k["x"], W), y=c(k["y"], H)) for k in a["keypoints"]]
        if changed[0] and not ch0:
            orig["keypoints"], a["keypoints"] = a["keypoints"], kps
    if orig:
        src["original"] = orig
        return True
    return False


class _NoUpload:
    def put(self, path, name):
        return {"status": "skipped", "sha256": S.sha256_file(path), "size": os.path.getsize(path)}


class _Uploader:
    """Envio para o ai-raw pelo agente (URLs pré-assinados pedidos ao PK com o run_id: permissões de quem criou a tarefa)."""
    def __init__(self, ctx):
        import pkagent_objstore as obj
        self.obj, self.cl = obj, obj.Client(run_id=ctx.run_id)
        self.cancel = lambda: ctx.stopping

    def put(self, path, name):
        return self.obj.upload(self.cl, path, "ai-raw", name=name, cancel=self.cancel, cache=False)


def _root(params, ctx, probs):
    """Pasta com a origem já legível localmente (a origem nunca é alterada) e a descrição da proveniência."""
    src = params.get("source") or "path"
    wd = ctx.workdir
    max_b = int(params.get("max_mb", 200000)) << 20
    note = lambda m: ctx.progress(None, m)
    if src == "path":
        p = params.get("path")
        if not p:
            raise S.SourceError("indica a pasta (dentro de data/datasets do servidor)")
        if os.path.isfile(p) and S.is_archive(p):
            dst = os.path.join(wd, "src")
            S.extract(p, dst, max_b, probs, lambda: ctx.stopping)
            return dst, {"kind": "archive", "path": p, "sha256": S.sha256_file(p), "size": os.path.getsize(p)}
        if not os.path.isdir(p):
            raise S.SourceError("a pasta %s não existe" % p)
        return p, {"kind": "path", "path": p}
    if src == "archive":
        p = params.get("path")
        if not p and ctx.inputs:
            d = ctx.inputs[0]["path"]
            fs = [os.path.join(d, x) for x in os.listdir(d)] if os.path.isdir(d) else []
            p = fs[0] if len(fs) == 1 else None
            ref = ctx.inputs[0].get("ref")
        else:
            ref = None
        if not p or not os.path.isfile(p):
            raise S.SourceError("arquivo não encontrado (um ficheiro .zip/.tar em data/datasets ou um objecto do MinIO)")
        dst = os.path.join(wd, "src")
        n = S.extract(p, dst, max_b, probs, lambda: ctx.stopping)
        ctx.log("arquivo %s: %d ficheiros extraídos" % (os.path.basename(p), n))
        return dst, {"kind": "archive", "path": ref or p, "sha256": S.sha256_file(p), "size": os.path.getsize(p)}
    if src == "minio":
        if not ctx.inputs:
            raise S.SourceError("sem entrada do MinIO")
        d = ctx.inputs[0]["path"]
        fs = os.listdir(d) if os.path.isdir(d) else []
        if len(fs) == 1 and S.is_archive(fs[0]):
            dst = os.path.join(wd, "src")
            S.extract(os.path.join(d, fs[0]), dst, max_b, probs, lambda: ctx.stopping)
            return dst, {"kind": "minio", "ref": ctx.inputs[0].get("ref"), "archive": fs[0]}
        return d, {"kind": "minio", "ref": ctx.inputs[0].get("ref")}
    if src == "s3":
        if not ctx.inputs:
            raise S.SourceError("sem lista de objectos do S3 (o PK prepara-a ao criar a importação)")
        lst = os.path.join(ctx.inputs[0]["path"], "urls.json")
        with open(lst, encoding="utf-8") as f:
            meta = json.load(f)
        dst = os.path.join(wd, "src")
        S.download_urls(lst, dst, max_b, probs, note, lambda: ctx.stopping)
        return dst, {"kind": "s3", "connection": meta.get("connection"), "bucket": meta.get("bucket"), "prefix": meta.get("prefix"), "objects": len(meta.get("objects") or [])}
    if src == "git":
        dst = os.path.join(wd, "src")
        if os.path.isdir(dst):
            shutil.rmtree(dst)
        commit = S.git_clone(params.get("url") or "", params.get("git_ref") or "", dst, bool(params.get("lfs", True)), probs, ctx.log,
                             _allow_local=bool(params.get("_allow_local")))
        return dst, {"kind": "git", "url": params.get("url"), "ref": params.get("git_ref") or None, "commit": commit}
    raise S.SourceError("origem desconhecida: %s" % src)


def ds_import(params, ctx, uploader=None):
    t0 = time.time()
    probs = []
    root, prov = _root(params, ctx, probs)
    files = _scan(root)
    packed = [f for f in files if S.is_archive(f)]
    if packed and len(packed) <= 20 and not any(os.path.splitext(f)[1].lower() in F.IMG_EXT for f in files):   # ex.: um repositório Git que só traz o dataset num .zip
        left, dst = int(params.get("max_mb", 200000)) << 20, os.path.join(ctx.workdir, "unpacked")
        for i, f in enumerate(packed):
            d = os.path.join(dst, "%02d" % i) if len(packed) > 1 else dst
            S.extract(os.path.join(root, f), d, left, probs, lambda: ctx.stopping)
            left -= sum(os.path.getsize(os.path.join(d, x)) for x in _scan(d))
        ctx.log("sem imagens soltas: %d arquivo(s) da origem extraídos (%s)" % (len(packed), ", ".join(packed)[:300]))
        root, prov = dst, dict(prov, archives=packed)
        files = _scan(root)
    max_files = int(params.get("max_files", 1000000))
    if len(files) > max_files:
        raise S.SourceError("%d ficheiros na origem (limite max_files = %d)" % (len(files), max_files))
    fmt = params.get("format") or "auto"
    why = None
    if fmt == "auto":
        fmt, why = F.detect(root, files)
    ctx.log("origem %s: %d ficheiros, formato %s%s" % (prov["kind"], len(files), fmt, " (%s)" % why if why else ""))
    man_ok, man_files = F.check_manifests(root, files, probs)
    if man_files:
        ctx.log("manifestos %s: %d ficheiros confirmados" % (", ".join(man_files), man_ok))
    up = uploader or (_Uploader(ctx) if params.get("upload", True) else _NoUpload())
    prefix = (params.get("name_prefix") or "").strip("/")
    pre = prefix + "/" if prefix else ""

    # imagens: cabeçalho, SHA-256, duplicados
    images, by_sha, invalid, others = {}, {}, 0, 0
    img_files = [f for f in files if os.path.splitext(f)[1].lower() in F.IMG_EXT]
    for i, rel in enumerate(img_files):
        if ctx.stopping:
            raise S.SourceError("cancelado")
        p = os.path.join(root, rel)
        info = F.image_info(p)
        if "problem" in info:
            invalid += 1
            probs.append(F.problem("error", "invalid_image", rel, info["msg"]))
            continue
        info["sha256"], info["size"] = S.sha256_file(p), os.path.getsize(p)
        if info["sha256"] in by_sha:
            first = by_sha[info["sha256"]]
            probs.append(F.problem("warning", "duplicate", rel, "conteúdo igual a %s (uma só imagem no PK; os dois caminhos ficam na proveniência)" % first))
            images[first].setdefault("dups", []).append(rel)
            images[rel] = dict(info, dup_of=first)
            continue
        by_sha[info["sha256"]] = rel
        images[rel] = info
        ctx.progress(40.0 * (i + 1) / max(1, len(img_files)), "a verificar imagens: %d/%d" % (i + 1, len(img_files)), step=i + 1, total=len(img_files))
    for f in files:
        if os.path.splitext(f)[1].lower() not in F.IMG_EXT and os.path.splitext(f)[1].lower() not in ANN_EXT:
            others += 1
    classes, anns, dims, used = {}, {}, {}, []
    if fmt != "images":
        valid = {k: v for k, v in images.items() if "dup_of" not in v}
        readable = dict(valid, **{k: images[v["dup_of"]] for k, v in images.items() if "dup_of" in v})
        if fmt == "coco":
            classes, anns, dims, used = F.read_coco(root, files, readable, probs, params.get("annotations") or None)
        else:
            classes, anns, dims, used = F.READERS[fmt](root, files, readable, probs)
        if not used:
            probs.append(F.problem("error", "no_annotations", fmt, "não encontrei ficheiros de anotação %s" % FMT_NAME.get(fmt, fmt)))
    n_read_bad = sum(1 for p in probs if p["code"] in READER_REJECT)
    n_read_unattr = sum(1 for p in probs if p["code"] in READER_REJECT and p["code"] != "orphan_annotation")   # recusas na leitura sem imagem conhecida
    for cid, c in classes.items():
        if c.get("name") is not None and not pka.text_ok(c["name"], 100):
            probs.append(F.problem("error", "class_name", "classes", "nome da classe %d com mais de 100 caracteres ou caracteres de controlo" % cid, ref=cid))
    val_classes = {cid: (c["name"] if c.get("name") is not None else "") for cid, c in classes.items()}
    tol = float(params.get("clip_px", 0.5))
    author = {"id": None, "name": "importação %s" % FMT_NAME.get(fmt, fmt)}
    docs, n_ok, n_bad, n_clip, per_class = [], 0, n_read_bad, 0, {}
    for k, (rel, info) in enumerate(sorted(images.items())):
        if "dup_of" in info:
            continue
        lst = list(anns.get(rel, []))
        for d in info.get("dups", []):
            lst += anns.get(d, [])
        W, H = info["width"], info["height"]
        decl = [dims[x] for x in [rel] + info.get("dups", []) if x in dims]
        bad_dims = next((d for d in decl if tuple(d) != (W, H)), None)
        if bad_dims and lst:
            rot = info.get("orientation", 1) in (5, 6, 7, 8) and tuple(bad_dims) == (H, W)
            probs.append(F.problem("error", "exif_rotated" if rot else "dims_mismatch", rel,
                                   ("as anotações foram feitas na imagem rodada pela orientação EXIF (%dx%d declarado, %dx%d no ficheiro): não convertidas — corrige na origem"
                                    if rot else "dimensões declaradas %dx%d ≠ %dx%d do ficheiro: %d anotação(ões) não importada(s)") % ((bad_dims[0], bad_dims[1], W, H) + (() if rot else (len(lst),)))))
            n_bad += len(lst)
            info["rejected"] = len(lst)
            continue
        out = []
        seen = set()
        for a in lst:
            src = a.pop("source")
            if _clip(a, W, H, tol, src):
                n_clip += 1
                probs.append(F.problem("warning", "clipped", src["file"], "coordenadas até %.2g px fora da imagem encostadas à margem (originais em ext.source.original)" % tol, ref=src.get("ref")))
            aid = _ann_id(info["sha256"], src)
            if aid in seen:
                probs.append(F.problem("error", "duplicate_ann_id", src["file"], "anotação repetida", ref=src.get("ref")))
                n_bad += 1
                info["rejected"] = info.get("rejected", 0) + 1
                continue
            seen.add(aid)
            o = {"id": aid, "image": info["sha256"], "type": a.pop("type"), "origin": "import", "status": "pending", "author": author}
            o.update(a)
            o["ext"] = {"source": dict(src, format=fmt, path=rel)}
            out.append(o)
        doc = {"format": pka.FORMAT, "schema_version": pka.SCHEMA, "image": {"sha256": info["sha256"], "width": W, "height": H, "name": pre + rel}, "annotations": out}
        r = pka.validate_doc(doc, classes=val_classes if classes else None, mode="input", require_meta=False)
        bad_idx = {}
        for e in r["errors"]:
            if e["path"].startswith("annotations["):
                i = int(e["path"][12:e["path"].index("]")])
                bad_idx.setdefault(i, e)
        for i, e in sorted(bad_idx.items()):
            s = out[i]["ext"]["source"]
            probs.append(F.problem("error", "invalid_annotation", s["file"], "%s: %s (%s)" % (e["path"].split(".", 1)[-1] if "." in e["path"] else e["path"], e["msg"], e["code"]), ref=s.get("ref")))
        n_bad += len(bad_idx)
        if bad_idx:
            info["rejected"] = info.get("rejected", 0) + len(bad_idx)
        keep = [a for i, a in enumerate(out) if i not in bad_idx]
        if keep:
            doc["annotations"] = keep
            r2 = pka.validate_doc(doc, classes=val_classes if classes else None, mode="input", require_meta=False)
            if not r2["ok"]:   # não devia acontecer: regista e não importa a imagem
                probs.append(F.problem("error", "invalid_annotation", rel, "documento inválido: %s" % r2["errors"][0]["msg"]))
                n_bad += len(keep)
                info["rejected"] = info.get("rejected", 0) + len(keep)
                continue
            docs.append(r2["doc"])
            n_ok += len(keep)
            for a in keep:
                cid = (a.get("class") or {}).get("id")
                if cid is not None:
                    per_class[cid] = per_class.get(cid, 0) + 1
        info["annotations"] = len(keep)
        ctx.progress(40 + 20.0 * (k + 1) / max(1, len(images)), "a converter anotações")
    # envio para o ai-raw (imagens únicas e ficheiros de anotação originais)
    uniq = [(rel, info) for rel, info in sorted(images.items()) if "dup_of" not in info]
    stats = {"stored": 0, "exists": 0, "copied": 0, "skipped": 0}
    for i, (rel, info) in enumerate(uniq):
        if ctx.stopping:
            raise S.SourceError("cancelado")
        d = up.put(os.path.join(root, rel), pre + rel)
        if d["sha256"] != info["sha256"]:
            raise S.SourceError("%s mudou durante a importação" % rel)
        stats[d["status"]] = stats.get(d["status"], 0) + 1
        ctx.progress(60 + 38.0 * (i + 1) / max(1, len(uniq)), "a enviar originais para o ai-raw: %d/%d" % (i + 1, len(uniq)), step=i + 1, total=len(uniq))
    sources = []
    for rel in sorted(set(used)):
        p = os.path.join(root, rel)
        if os.path.isfile(p):
            d = up.put(p, pre + rel)
            sources.append({"name": pre + rel, "sha256": d["sha256"], "size": d["size"], "role": "annotations"})
    # resultados
    out_dir = ctx.outputs[0]["path"] if ctx.outputs else os.path.join(ctx.workdir, "out")
    os.makedirs(out_dir, exist_ok=True)
    cls_list = [{"id": cid, "name": c.get("name"), "source_id": c.get("source_id", cid), "annotations": per_class.get(cid, 0),
                 **({"extra": c["extra"]} if c.get("extra") else {})} for cid, c in sorted(classes.items())]
    sev = {"error": 0, "warning": 0}
    by_code = {}
    for p in probs:
        sev[p["severity"]] += 1
        by_code[p["code"]] = by_code.get(p["code"], 0) + 1
    summary = {"format": fmt, "detected_from": why, "files": len(files), "images": len(uniq), "image_files": len(img_files),
               "duplicates": sum(len(i.get("dups", [])) for _r, i in uniq), "invalid_files": invalid, "other_files": others,
               "annotated_images": len(docs), "annotations": n_ok, "annotations_rejected": n_bad,
               "annotations_rejected_unattributed": n_read_unattr, "annotations_clipped": n_clip,
               "classes": len(cls_list), "errors": sev["error"], "warnings": sev["warning"], "problems_by_code": by_code,
               "upload": stats, "annotation_files": len(sources), "manifest_verified": man_ok, "manifests": man_files, "seconds": round(time.time() - t0, 1)}
    with open(os.path.join(out_dir, "images.jsonl"), "w", encoding="utf-8") as f:
        for rel, info in uniq:
            f.write(json.dumps({"name": pre + rel, "sha256": info["sha256"], "size": info["size"], "width": info["width"], "height": info["height"],
                                "format": info["format"], "paths": [pre + rel] + [pre + d for d in info.get("dups", [])],
                                "annotations": info.get("annotations", 0), "rejected": info.get("rejected", 0)}, ensure_ascii=False, sort_keys=True) + "\n")
    with open(os.path.join(out_dir, "annotations.jsonl"), "w", encoding="utf-8") as f:
        for d in docs:
            f.write(pka.doc_json(d) + "\n")
    with open(os.path.join(out_dir, "classes.json"), "w", encoding="utf-8") as f:
        json.dump({"format": fmt, "classes": cls_list}, f, ensure_ascii=False, indent=1)
    with open(os.path.join(out_dir, "sources.jsonl"), "w", encoding="utf-8") as f:
        for s in sources:
            f.write(json.dumps(s, ensure_ascii=False, sort_keys=True) + "\n")
    report = {"kind": "pkio-import-report", "version": 1, "created_at": _now(), "source": prov, "name_prefix": prefix, "summary": summary,
              "classes": cls_list, "problems": probs[:MAX_PROBLEMS], "problems_truncated": max(0, len(probs) - MAX_PROBLEMS),
              "params": {k: v for k, v in params.items() if not k.startswith("_")}}
    with open(os.path.join(out_dir, "report.json"), "w", encoding="utf-8") as f:
        json.dump(report, f, ensure_ascii=False, indent=1)
    ctx.log("%d imagens (%d duplicados, %d inválidas), %d anotações (%d recusadas), %d classes, %d erros, %d avisos" % (
        summary["images"], summary["duplicates"], invalid, n_ok, n_bad, len(cls_list), sev["error"], sev["warning"]))
    return {"summary": summary, "classes": cls_list[:500], "problems": probs[:50], "source": prov}


# ── exportação ──
def _load_manifest(d):
    m = [os.path.join(d, x) for x in os.listdir(d) if x.endswith(".jsonl")]
    if not m:
        raise S.SourceError("sem manifesto da versão na entrada")
    items = []
    with open(m[0], encoding="utf-8") as f:
        for line in f:
            line = line.strip()
            if not line:
                continue
            e = json.loads(line)
            if isinstance(e, dict) and isinstance(e.get("sha256"), str):
                items.append(e)
    return items


def _mask_counts(a, fetch):
    """Máscara de instância → RLE (linhas) em memória: inline, .rle.json ou PNG no MinIO."""
    m = a["mask"]
    if m.get("counts") is not None:
        return m["counts"]
    data = fetch(m["ref"], m["sha256"])
    if m["ref"].endswith(".rle.json"):
        return json.loads(data.decode("utf-8"))["counts"]
    w, h, vals = F.png_decode(data)
    return F.rle_encode(vals)


class _Fetcher:
    def __init__(self, ctx):
        import pkagent_objstore as obj
        self.obj, self.cl, self.dir = obj, obj.Client(run_id=ctx.run_id), os.path.join(ctx.workdir, "masks")

    def __call__(self, ref, sha):
        b, k = self.obj.split_ref(ref)
        p = os.path.join(self.dir, sha)
        if not os.path.isfile(p):
            self.obj.download(self.cl, p, b, k, sha)
        with open(p, "rb") as f:
            return f.read()


# ── cobertura: o que se sabe de cada imagem (do PK, request/coverage.jsonl) ──
# Por classe de destino: complete (todas as ocorrências anotadas, com os tipos indicados), partial, absent (verificada
# ausente), not_annotated (omitida), conflict. Uma imagem sem anotações NÃO é uma imagem sem objectos.
TASK_TYPES = {"any": None, "detect": {"bbox", "obbox", "polygon", "mask", "keypoints"}, "segment": {"polygon", "mask", "semantic"},
              "classify": {"classification", "bbox", "obbox", "polygon", "mask", "keypoints", "count", "semantic"}}
AUTO_COMPLETENESS = {"coco": "annotated", "yolo": "strict", "voc": "strict", "labelme": "strict", "images": "all", "pk": "all"}


def _class_state(st, task):
    """estado de uma classe numa imagem, para uma tarefa: complete | absent | partial | not_annotated | conflict"""
    if not st:
        return "not_annotated"
    if st["state"] == "complete":
        need = TASK_TYPES[task]
        if need is not None and st.get("types") is not None and not (set(st["types"]) & need):
            return "partial"   # completa noutro tipo (ex.: caixas) — para segmentação não chega
    return st["state"]


def _task_annotations(doc, task, warn):
    """anotações que a tarefa usa (detect: polígonos → caixa; classify: uma etiqueta por classe presente)"""
    if task == "any":
        return doc["annotations"]
    out = []
    for a in doc["annotations"]:
        t = a["type"]
        if task == "detect":
            if t in ("bbox", "obbox") or (t == "keypoints" and a.get("bbox")):
                out.append(a)
            elif t == "polygon":
                out.append(dict(a, type="bbox", bbox=F.bbox_of([pt for pg in a["polygons"] for pt in pg["outer"]]), polygons=None))
            elif t == "mask" and a.get("bbox"):
                out.append(dict(a, type="bbox", mask=None))
            elif t == "mask":
                warn.append("%s: máscara sem caixa — não entra na detecção" % a["id"])
        elif task == "segment":
            if t in ("polygon", "mask", "semantic"):
                out.append(a)
        elif task == "classify":
            if t == "classification":
                out.append(a)
    if task == "classify":
        have = {(a.get("class") or {}).get("id") for a in out}
        for a in doc["annotations"]:
            cid = (a.get("class") or {}).get("id")
            if a["type"] in TASK_TYPES["classify"] and a["type"] != "classification" and cid is not None and cid not in have:
                have.add(cid)
                out.append({"id": "cls-" + a["id"], "type": "classification", "image": a["image"], "class": a["class"], "origin": a["origin"],
                            "status": a["status"], "ext": {"pk_derived_from": a["id"]}})
    return [{k: v for k, v in a.items() if v is not None} for a in out]


def _region_bbox(a):
    t = a["type"]
    if t == "bbox":
        return a["bbox"]
    if t == "polygon":
        return F.bbox_of([pt for pg in a["polygons"] for pt in pg["outer"]])
    if t == "obbox":
        return F.bbox_of(F.obbox_corners(a["obbox"]))
    return a.get("bbox")


def ds_export(params, ctx, fetch=None):
    t0 = time.time()
    fmt = params.get("format") or "coco"
    if len(ctx.inputs) < 2:
        raise S.SourceError("a exportação precisa do manifesto da versão e do pedido do PK")
    man_dir, req_dir = ctx.inputs[0]["path"], ctx.inputs[1]["path"]
    with open(os.path.join(req_dir, "spec.json"), encoding="utf-8") as f:
        spec = json.load(f)
    classes = sorted(spec.get("classes") or [], key=lambda c: c["id"])
    items = _load_manifest(man_dir)
    docs = {}
    ap = os.path.join(req_dir, "annotations.jsonl")
    if os.path.isfile(ap):
        with open(ap, encoding="utf-8") as f:
            for line in f:
                if line.strip():
                    d = json.loads(line)
                    docs[d["image"]["sha256"]] = d
    warn, skipped = [], {}
    task = params.get("task") or "any"
    if task not in TASK_TYPES:
        raise S.SourceError("tarefa desconhecida: %s" % task)
    cov = None
    cp = os.path.join(req_dir, spec.get("coverage") or "coverage.jsonl")
    if os.path.isfile(cp):
        cov = {}
        with open(cp, encoding="utf-8") as f:
            for line in f:
                if line.strip():
                    d = json.loads(line)
                    cov[d["sha256"]] = d
    comp = params.get("completeness") or "auto"
    if comp == "auto":
        comp = AUTO_COMPLETENESS[fmt] if cov is not None else "all"
    if comp not in ("strict", "annotated", "all"):
        raise S.SourceError("completude desconhecida: %s" % comp)
    by_id = {c["id"]: c for c in classes}
    for c in classes:   # hierarquia → supercategoria (COCO)
        if c.get("parent") is not None and c["parent"] in by_id:
            c.setdefault("extra", {})["supercategory"] = by_id[c["parent"]]["name"]
    excluded = {"unlabeled": 0, "incomplete": 0, "unknown_regions": 0}
    unk_id = (max([c["id"] for c in classes] or [-1]) + 1) if fmt == "coco" and cov and any(d.get("unknown") for d in cov.values()) else None
    if fmt == "yolo":
        ids = [c["id"] for c in classes]
        if ids != list(range(len(ids))):
            if not params.get("yolo_remap"):
                raise S.SourceError("o YOLO precisa de classes numeradas 0…n-1 e a ontologia tem %s: activa yolo_remap para renumerar só no ficheiro exportado (fica yolo_classes_map.json)" % ids)
            remap = {c["id"]: i for i, c in enumerate(classes)}
            for d in docs.values():
                for a in d["annotations"]:
                    if a.get("class"):
                        a["class"] = dict(a["class"], id=remap[a["class"]["id"]])
            warn.append("classes renumeradas só no export: %s" % json.dumps({str(k): v for k, v in remap.items()}))
            classes = [dict(c, id=remap[c["id"]], pk_id=c["id"]) for c in classes]
    name = spec.get("name") or "dataset"
    out_root = os.path.join(ctx.workdir, "export", name)
    if os.path.isdir(out_root):
        shutil.rmtree(out_root)
    os.makedirs(out_root)
    fetch = fetch or (_Fetcher(ctx) if any(a["type"] == "mask" and a["mask"].get("ref") for d in docs.values() for a in d["annotations"]) else None)
    by_split, used_names = {}, set()
    for e in items:
        split = e.get("split") if e.get("split") in ("train", "val", "test") else "all"
        base = os.path.basename(e.get("name") or e["path"]) or e["sha256"]
        stem, ext = os.path.splitext(base)
        ext = ext or os.path.splitext(e["path"])[1]
        fn = stem + ext
        if (split, fn.lower()) in used_names:
            fn = "%s_%s%s" % (stem, e["sha256"][:8], ext)
        used_names.add((split, fn.lower()))
        src = os.path.join(man_dir, "files", e["path"])
        doc = docs.get(e["sha256"]) or {"annotations": [], "image": {}}
        extra = None
        if cov is not None:
            cl = cov.get(e["sha256"]) or {"classes": {}, "unknown": []}
            st = {c["id"]: _class_state((cl.get("classes") or {}).get(str(c.get("pk_id", c["id"]))), task) for c in classes if (c.get("role") or "object") == "object"}
            unknown = cl.get("unknown") or []
            known = all(v in ("complete", "absent") for v in st.values())
            anns = _task_annotations(doc, task, warn)
            something = bool(anns) or any(v in ("complete", "absent") for v in st.values())
            if comp == "strict" and not (known and not unknown):
                excluded["unknown_regions" if known and unknown else "incomplete" if something else "unlabeled"] += 1
                continue
            if comp == "annotated" and not something and not unknown:
                excluded["unlabeled"] += 1
                continue
            if unknown and fmt not in ("coco", "pk"):
                warn.append("%s: %d anotação(ões) de classe desconhecida não cabem em %s (perdem-se: a imagem fica com regiões não anotadas)" % (e["sha256"][:12], len(unknown), fmt))
            doc = dict(doc, annotations=list(anns))
            if unk_id is not None:
                for u in unknown:
                    b = _region_bbox(u["annotation"]) if u.get("annotation") else None
                    if b:
                        doc["annotations"].append({"id": "unk-" + u["annotation"]["id"], "type": "bbox", "bbox": b, "class": {"id": unk_id}, "ext": {"pk_unknown": True}})
            extra = {"neg_category_ids": sorted(t for t, v in st.items() if v == "absent"),
                     "not_exhaustive_category_ids": sorted(t for t, v in st.items() if v in ("partial", "conflict")),
                     "pk_not_annotated_category_ids": sorted(t for t, v in st.items() if v == "not_annotated"),
                     "pk_coverage": {str(t): v for t, v in st.items()}, "pk_unknown": len(unknown)}
        w, h = doc["image"].get("width"), doc["image"].get("height")
        if not w:
            info = F.image_info(src) if os.path.isfile(src) else {}
            w, h = info.get("width"), info.get("height")
        by_split.setdefault(split, []).append({"file": fn, "src": src, "width": w, "height": h, "doc": doc, "sha256": e["sha256"], "coverage": extra,
                                               "unknown": (cov.get(e["sha256"]) or {}).get("unknown") if cov else None})
    img_dir = {"coco": "images", "yolo": "images", "voc": "JPEGImages", "labelme": "images", "images": "images", "pk": "images"}[fmt]
    n_ann, total = 0, sum(len(v) for v in by_split.values())
    k = 0
    for split, lst in sorted(by_split.items()):
        for it in lst:
            k += 1
            if params.get("include_images", True):
                dst = os.path.join(out_root, img_dir, split if fmt != "voc" else "", it["file"])
                os.makedirs(os.path.dirname(dst), exist_ok=True)
                if not os.path.isfile(it["src"]):
                    raise S.SourceError("original %s não foi transferido" % it["sha256"])
                try:
                    os.link(it["src"], dst)
                except OSError:
                    shutil.copyfile(it["src"], dst)
            if fmt == "coco" and fetch:
                for a in it["doc"]["annotations"]:
                    if a["type"] == "mask" and a["mask"].get("ref"):
                        a["mask"] = dict(a["mask"], counts=_mask_counts(a, fetch))
            ctx.progress(90.0 * k / max(1, total), "a preparar %s: %d/%d" % (split, k, total))
        if fmt == "coco":
            w_, n = F.write_coco(out_root, split, lst, classes + ([{"id": unk_id, "name": "_desconhecida", "pk_role": "unknown"}] if unk_id is not None else []))
        elif fmt == "yolo":
            w_, n = F.write_yolo(out_root, split, lst, classes, img_dir)
        elif fmt == "voc":
            w_, n = F.write_voc(out_root, split, lst, classes)
        elif fmt == "labelme":
            w_, n = F.write_labelme(out_root, split, lst, classes, img_dir)
        elif fmt == "pk":
            os.makedirs(os.path.join(out_root, "annotations"), exist_ok=True)
            with open(os.path.join(out_root, "annotations", split + ".jsonl"), "w", encoding="utf-8") as f:
                for it in lst:
                    if it["doc"]["annotations"]:
                        f.write(pka.doc_json(dict(it["doc"], image=dict(it["doc"]["image"], name="%s/%s/%s" % (img_dir, split, it["file"])))) + "\n")
            w_, n = [], sum(len(it["doc"]["annotations"]) for it in lst)
            if cov is not None:
                os.makedirs(os.path.join(out_root, "coverage"), exist_ok=True)
                with open(os.path.join(out_root, "coverage", split + ".jsonl"), "w", encoding="utf-8") as f:
                    for it in lst:
                        f.write(json.dumps({"file": "%s/%s/%s" % (img_dir, split, it["file"]), "sha256": it["sha256"], "classes": (it["coverage"] or {}).get("pk_coverage", {}),
                                            "unknown": it["unknown"] or []}, ensure_ascii=False) + "\n")
        else:
            w_, n = [], 0
        for msg in w_:
            t = msg.split("tipo ", 1)[-1].split(" ", 1)[0] if "tipo " in msg else "outro"
            skipped[t] = skipped.get(t, 0) + 1
        warn += w_
        n_ann += n
    if fmt == "yolo":
        F.write_yolo_yaml(out_root, set(by_split), classes)
        if any("pk_id" in c for c in classes):
            with open(os.path.join(out_root, "yolo_classes_map.json"), "w", encoding="utf-8") as f:
                json.dump({str(c["id"]): {"pk_id": c["pk_id"], "name": c["name"]} for c in classes}, f, ensure_ascii=False, indent=1)
    meta = {"kind": "pkio-export", "format": fmt, "created_at": _now(), "dataset": spec.get("dataset"), "version": spec.get("version"),
            "manifest_sha256": spec.get("manifest_sha256"), "classes": classes, "statuses": spec.get("statuses"),
            "splits": {s: len(v) for s, v in by_split.items()}, "annotations": n_ann, "skipped_by_type": skipped,
            "task": task, "completeness": comp, "excluded": excluded, "aggregate": spec.get("aggregate", False),
            "coverage_note": "imagens sem anotação não são imagens sem objectos: ver neg_category_ids / not_exhaustive_category_ids / pk_not_annotated_category_ids (COCO) ou coverage/ (pk)"}
    with open(os.path.join(out_root, "pk_export.json"), "w", encoding="utf-8") as f:
        json.dump(meta, f, ensure_ascii=False, indent=1)
    if fmt == "pk":
        with open(os.path.join(out_root, "ontology.json"), "w", encoding="utf-8") as f:
            json.dump({"classes": classes}, f, ensure_ascii=False, indent=1)
    out_dir = ctx.outputs[0]["path"] if ctx.outputs else os.path.join(ctx.workdir, "out")
    os.makedirs(out_dir, exist_ok=True)
    arch = params.get("archive") or "zip"
    fname = "%s-v%s-%s" % (name, spec.get("version") or "x", fmt)
    if arch == "zip":
        target = os.path.join(out_dir, fname + ".zip")
        with zipfile.ZipFile(target, "w", zipfile.ZIP_DEFLATED, allowZip64=True) as z:
            for d, _dirs, fs in os.walk(out_root):
                for f in sorted(fs):
                    p = os.path.join(d, f)
                    rel = os.path.relpath(p, os.path.dirname(out_root)).replace(os.sep, "/")
                    z.write(p, rel, compress_type=zipfile.ZIP_STORED if os.path.splitext(f)[1].lower() in F.IMG_EXT else zipfile.ZIP_DEFLATED)
    elif arch == "tar.gz":
        target = os.path.join(out_dir, fname + ".tar.gz")
        with tarfile.open(target, "w:gz") as t:
            t.add(out_root, arcname=name)
    else:
        target = os.path.join(out_dir, fname)
        shutil.copytree(out_root, target)
    res = {"format": fmt, "archive": arch, "file": os.path.basename(target), "images": total, "annotations": n_ann, "splits": meta["splits"],
           "skipped_by_type": skipped, "warnings": warn[:200], "warnings_total": len(warn), "seconds": round(time.time() - t0, 1),
           "task": task, "completeness": comp, "excluded": excluded}
    if os.path.isfile(target):
        res.update(size=os.path.getsize(target), sha256=S.sha256_file(target))
    ctx.log("exportação %s: %d imagens, %d anotações%s" % (fmt, total, n_ann, ", %d avisos" % len(warn) if warn else ""))
    return res
