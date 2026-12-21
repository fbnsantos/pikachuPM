# -*- coding: utf-8 -*-
"""pkactive.evaluate — mede previsões contra o conjunto de validação congelado do ciclo (nunca o de teste).

  entradas: [0] pedido (spec.json + truth.jsonl) · [1] saída do lote do modelo (proposals-NNNNN.jsonl) ; saída [0]: metrics.json

truth.jsonl traz, por imagem, só as classes verificadas (`known`: completas ou ausentes). Uma detecção de uma classe não verificada nessa imagem
não conta como erro: falta de anotação não é ausência de objecto. As mesmas imagens, anotações e limiares servem antes e depois do ciclo.
"""
import os

from al_geom import ActiveError, dump, iou, jsonl, load_spec, read_predictions

FORMAT = "pkactive-eval/1"
IOUS = [0.5 + 0.05 * i for i in range(10)]
MISSING_MAX = 0.05


def ap101(hits, n_gt):
    """Precisão média interpolada em 101 pontos (como o COCO). hits: [(confiança, acertou)]."""
    if not n_gt:
        return None
    hits = sorted(hits, key=lambda h: -h[0])
    tp = fp = 0
    rec, pre = [], []
    for _, ok in hits:
        tp, fp = tp + bool(ok), fp + (not ok)
        rec.append(tp / n_gt)
        pre.append(tp / (tp + fp))
    for i in range(len(pre) - 2, -1, -1):
        pre[i] = max(pre[i], pre[i + 1])
    tot, i = 0.0, 0
    for k in range(101):
        while i < len(rec) and rec[i] < k / 100 - 1e-12:
            i += 1
        tot += pre[i] if i < len(pre) else 0.0
    return tot / 101


def assign(gt, pr, thr):
    """Cada previsão (por confiança) fica com a anotação livre mais sobreposta com IoU ≥ thr → [acertou]."""
    used, out = set(), []
    for p in pr:
        best, bj = thr - 1e-9, None
        for j, g in enumerate(gt):
            if j not in used:
                v = iou(g["box"], p["box"])
                if v >= best and (bj is None or v > best):
                    best, bj = v, j
        if bj is not None:
            used.add(bj)
        out.append(bj is not None)
    return out


def mean(v):
    v = [x for x in v if x is not None]
    return sum(v) / len(v) if v else None


def evaluate(params, ctx):
    spec = load_spec(ctx, FORMAT)
    if len(ctx.inputs) < 2:
        raise ActiveError("faltam as previsões do modelo")
    T = {t["sha256"]: t for t in jsonl(os.path.join(ctx.inputs[0]["path"], "truth.jsonl"))}
    if not T:
        raise ActiveError("conjunto de avaliação vazio")
    P, ignored = read_predictions(ctx.inputs[1]["path"], T)
    missing = sorted(set(T) - set(P))
    if len(missing) > MISSING_MAX * len(T):
        raise ActiveError("o modelo não processou %d das %d imagens de validação: não é comparável" % (len(missing), len(T)))
    conf, R = float(spec.get("conf") or 0.5), {}
    vocab = spec.get("pred_classes")
    for c in spec["classes"]:
        cid = int(c["id"])
        if vocab is not None and cid not in vocab:
            continue   # classe que não foi pedida ao modelo
        hits, tp, fp, n_gt, n_img = {t: [] for t in IOUS}, 0, 0, 0, 0
        for sha, t in T.items():
            if cid not in t["known"]:
                continue
            n_img += 1
            gt = [a for a in t["anns"] if a["class"] == cid]
            pr = sorted((p for p in P.get(sha, []) if p["class"] == cid), key=lambda p: -p["conf"])
            n_gt += len(gt)
            for thr in IOUS:
                hits[thr] += [(p["conf"], ok) for p, ok in zip(pr, assign(gt, pr, thr))]
            good = assign(gt, [p for p in pr if p["conf"] >= conf], 0.5)
            tp, fp = tp + sum(good), fp + len(good) - sum(good)
        if not n_img:
            continue
        aps = [ap101(hits[t], n_gt) for t in IOUS]
        pre, rec = tp / (tp + fp) if tp + fp else None, tp / n_gt if n_gt else None
        R[cid] = {"images": n_img, "gt": n_gt, "tp": tp, "fp": fp, "fn": n_gt - tp, "ap50": aps[0], "ap": mean(aps), "precision": pre, "recall": rec,
                  "f1": 2 * tp / (2 * tp + fp + n_gt - tp) if tp + fp + n_gt else None}
    if not any(r["gt"] for r in R.values()):
        raise ActiveError("sem anotações verificadas das classes pedidas ao modelo")
    s = {k: sum(r[k] for r in R.values()) for k in ("tp", "fp", "fn", "gt")}
    tot = dict(s, ap50=mean([r["ap50"] for r in R.values()]), ap=mean([r["ap"] for r in R.values()]), precision=s["tp"] / (s["tp"] + s["fp"]) if s["tp"] + s["fp"] else None,
               recall=s["tp"] / s["gt"], f1=2 * s["tp"] / (2 * s["tp"] + s["fp"] + s["fn"]))
    rd = lambda d: {k: (round(v, 4) if isinstance(v, float) else v) for k, v in d.items()}
    os.makedirs(ctx.outputs[0]["path"], exist_ok=True)
    dump(os.path.join(ctx.outputs[0]["path"], "metrics.json"), {"format": FORMAT, "eval": spec.get("eval"), "truth_sha": spec.get("truth_sha"), "images": len(T), "missing": len(missing),
                                                               "ignored": ignored, "conf": conf, "total": rd(tot), "classes": {str(k): rd(v) for k, v in R.items()}})
    ctx.log("mAP50 %.3f em %d imagens de validação" % (tot["ap50"] or 0, len(T)))
    return {"ap50": round(tot["ap50"] or 0, 4), "images": len(T)}
