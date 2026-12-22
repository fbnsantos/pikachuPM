# -*- coding: utf-8 -*-
"""pkactive.analyze — analisa previsões já guardadas (treinos, lotes de inferência) contra uma referência congelada. Não corre modelos: só CPU, só biblioteca padrão.

  entradas: [0] pedido (spec.json + truth.jsonl) · [1] previsões (predictions.jsonl dos treinos ou proposals-NNNNN.jsonl dos lotes) ; saída [0]: analysis.json e, se pedido, items.jsonl

Matriz de confusão (linha = classe verdadeira, coluna = classe prevista, última = fundo): primeiro emparelham-se detecções e anotações da MESMA classe com IoU ≥ 0,5, como na
precisão e no recall, por isso a diagonal são os acertos; só o que sobra se cruza entre classes. Uma classe não verificada numa imagem não conta nessa imagem.
No conjunto de teste não se escrevem exemplos (spec.items = false): vê-los para corrigir o modelo gastava o teste.
"""
import json
import math
import os

import al_geom
from al_eval import IOUS, MISSING_MAX, ap101, mean
from al_geom import ActiveError, dump, iou, jsonl, load_spec

FORMAT = "pkexperiment-analysis/1"
MAX_DETS = 100          # por classe e imagem, como o COCO
ITEMS_MAX = 3000        # imagens com exemplos (as piores primeiro)
ERRORS_MAX = 60         # por imagem
WEAK, LOOSE, NEAR = 0.1, 0.6, 0.1   # certo por pouco: confiança a menos de 0,1 do limiar, ou IoU < 0,6; «mal colocada»: IoU entre 0,1 e 0,5


def read_any(d, keep):
    p = os.path.join(d, "predictions.jsonl")
    if not os.path.isfile(p):
        return al_geom.read_predictions(d, keep)
    out, ignored = {}, 0
    for r in jsonl(p):
        if r.get("sha256") not in keep:
            ignored += 1
            continue
        out[r["sha256"]] = [{"class": int(a["class"]), "box": [float(v) for v in a["box"]], "conf": max(0.0, min(1.0, float(a["conf"])))} for a in r.get("detections") or []]
    return out, ignored


def pair(gt, pr, thr):
    """Cada previsão (por confiança) fica com a anotação livre mais sobreposta → [(j, iou) ou None]."""
    used, out = set(), []
    for p in pr:
        best = max(((iou(g["box"], p["box"]), -j) for j, g in enumerate(gt) if j not in used), default=(0, 0))
        if gt and len(used) < len(gt) and best[0] >= thr - 1e-9:
            used.add(-best[1])
            out.append((-best[1], best[0]))
        else:
            out.append(None)
    return out


def best_conf(hits, n_gt):
    """Limiar que maximiza F1 (IoU 0,5), sobre todas as classes juntas."""
    hits = sorted(hits, key=lambda h: -h[0])
    tp, best = 0, (-1.0, 0.25)
    for k, (c, ok) in enumerate(hits):
        tp += bool(ok)
        if k + 1 < len(hits) and hits[k + 1][0] == c:
            continue
        f = 2 * tp / (k + 1 + n_gt)
        if f > best[0]:
            best = (f, c)
    return max(0.001, min(0.99, math.floor(best[1] * 1e4) / 1e4))


def look(gt, pr, low, conf):
    """Uma imagem: gt = anotações, pr = detecções acima do limiar, low = abaixo dele. → (certos [(classe, iou)], erros, confusões [(verdadeira, prevista)])."""
    good, errs, conf_, free_p, free_g = [], [], [], [], set(range(len(gt)))
    for cid in sorted({p["class"] for p in pr}):
        P = [p for p in pr if p["class"] == cid]
        G = [j for j, g in enumerate(gt) if g["class"] == cid]
        for p, m in zip(P, pair([gt[j] for j in G], P, 0.5)):
            if m is None:
                free_p.append(p)
                continue
            free_g.discard(G[m[0]])
            good.append((cid, m[1]))
            t = "weak" if p["conf"] < conf + WEAK else "loose" if m[1] < LOOSE else None
            if t:
                errs.append({"k": "hard", "t": t, "c": cid, "b": p["box"], "s": p["conf"], "v": m[1]})
    left = sorted(free_g)
    crossed_p, crossed_g = set(), set()
    for i, j, v in al_geom.match(free_p, [gt[x] for x in left], 0.5):
        p, g = free_p[i], gt[left[j]]
        crossed_p.add(i)
        crossed_g.add(left[j])
        conf_.append((g["class"], p["class"]))
        errs.append({"k": "fp", "t": "class", "c": p["class"], "o": g["class"], "b": p["box"], "s": p["conf"], "v": v})
        errs.append({"k": "fn", "t": "class", "c": g["class"], "o": p["class"], "b": g["box"], "s": p["conf"], "v": v})
    for i, p in enumerate(free_p):
        if i in crossed_p:
            continue
        v = max((iou(g["box"], p["box"]) for g in gt if g["class"] == p["class"]), default=0)
        conf_.append((None, p["class"]))
        errs.append({"k": "fp", "t": "duplicate" if v >= 0.5 else "place" if v >= NEAR else "background", "c": p["class"], "b": p["box"], "s": p["conf"], "v": v})
    for j in left:
        if j in crossed_g:
            continue
        g = gt[j]
        w = max((p["conf"] for p in low if p["class"] == g["class"] and iou(g["box"], p["box"]) >= 0.5), default=None)
        v = max((iou(g["box"], p["box"]) for p in pr if p["class"] == g["class"]), default=0)
        conf_.append((g["class"], None))
        errs.append({"k": "fn", "t": "weak" if w is not None else "place" if v >= NEAR else "missed", "c": g["class"], "b": g["box"], "s": w, "v": v})
    return good, errs, conf_


def analyze(params, ctx):
    spec = load_spec(ctx, FORMAT)
    if len(ctx.inputs) < 2:
        raise ActiveError("faltam as previsões do modelo")
    T = {t["sha256"]: t for t in jsonl(os.path.join(ctx.inputs[0]["path"], "truth.jsonl"))}
    if not T:
        raise ActiveError("referência vazia")
    P, ignored = read_any(ctx.inputs[1]["path"], T)
    missing = len(set(T) - set(P))
    if missing > MISSING_MAX * len(T):
        raise ActiveError("o modelo não processou %d das %d imagens da referência" % (missing, len(T)))
    ids = [int(c["id"]) for c in spec["classes"]]
    if spec.get("pred_classes") is not None:
        ids = [i for i in ids if i in spec["pred_classes"]]   # classes que não foram pedidas ao modelo
    rows = {}
    for sha, t in T.items():
        K = [i for i in ids if i in t["known"]]
        if K:
            rows[sha] = (K, [a for a in t["anns"] if a["class"] in K],
                         [p for i in K for p in sorted((p for p in P.get(sha, []) if p["class"] == i), key=lambda p: -p["conf"])[:MAX_DETS]])
    n_gt = {i: sum(a["class"] == i for _, G, _ in rows.values() for a in G) for i in ids}
    if not any(n_gt.values()):
        raise ActiveError("sem anotações verificadas para medir")
    hits = {i: {t: [] for t in IOUS} for i in ids}
    for K, G, D in rows.values():
        for i in K:
            g, d = [a for a in G if a["class"] == i], [p for p in D if p["class"] == i]
            for t in IOUS:
                hits[i][t] += [(p["conf"], m is not None) for p, m in zip(d, pair(g, d, t))]
    given = spec.get("conf")
    conf = float(given) if given is not None else best_conf([h for i in ids for h in hits[i][0.5]], sum(n_gt.values()))
    if given is None and spec.get("split") == "test":
        raise ActiveError("no teste o limiar de confiança vem da validação")

    at = {c: k for k, c in enumerate(ids)}
    bg, M = len(ids), [[0] * (len(ids) + 1) for _ in range(len(ids) + 1)]
    C = {i: {"images": 0, "tp": 0, "np": 0, "iou": 0.0, "abs": 0, "sum": 0, "exact": 0} for i in ids}
    A = {"abs": 0, "sum": 0, "exact": 0}
    types, items = {"fp": {}, "fn": {}, "hard": {}}, []
    for n, (sha, (K, G, D)) in enumerate(rows.items()):
        pr = [p for p in D if p["conf"] >= conf]
        good, errs, cf = look(G, pr, [p for p in D if p["conf"] < conf], conf)
        for c, v in good:
            C[c]["tp"] += 1
            C[c]["iou"] += v
            M[at[c]][at[c]] += 1
        for a, b in cf:
            M[bg if a is None else at[a]][bg if b is None else at[b]] += 1
        for i in K:
            np, d = sum(p["class"] == i for p in pr), 0
            d = np - sum(a["class"] == i for a in G)
            C[i]["images"] += 1
            C[i]["np"] += np
            C[i]["abs"] += abs(d)
            C[i]["sum"] += d
            C[i]["exact"] += d == 0
        d = len(pr) - len(G)
        A["abs"], A["sum"], A["exact"] = A["abs"] + abs(d), A["sum"] + d, A["exact"] + (d == 0)
        for e in errs:
            types[e["k"]][e["t"]] = types[e["k"]].get(e["t"], 0) + 1
        if errs and spec.get("items"):
            k = {x: [e for e in errs if e["k"] == x] for x in ("fp", "fn", "hard")}
            # dificuldade: um objecto falhado vale 1, um falso positivo vale a confiança com que foi dado, um acerto por pouco vale meio
            score = len(k["fn"]) + sum(e["s"] for e in k["fp"]) + 0.5 * len(k["hard"])
            errs.sort(key=lambda e: ({"fn": 0, "fp": 1, "hard": 2}[e["k"]], -(e["s"] or 0)))
            items.append({"sha256": sha, "score": round(score, 4), "gt": len(G), "pred": len(pr), "fp": len(k["fp"]), "fn": len(k["fn"]), "hard": len(k["hard"]),
                          "errors": [{a: ([round(x, 1) for x in b] if a == "b" else round(b, 4) if isinstance(b, float) else b) for a, b in e.items() if b is not None} for e in errs[:ERRORS_MAX]]})
        if n % 200 == 0:
            ctx.progress(100.0 * n / len(rows), "%d de %d imagens" % (n, len(rows)))

    rd = lambda v: None if v is None else round(v, 4)

    def row(tp, np, gt, aps, ious, c, n):
        return {"gt": gt, "tp": tp, "fp": np - tp, "fn": gt - tp, "images": n, "precision": rd(tp / np if np else None), "recall": rd(tp / gt if gt else None), "f1": rd(2 * tp / (np + gt) if np + gt else None),
                "ap50": rd(aps[0]), "ap": rd(aps[1]), "iou": rd(ious / tp if tp else None), "count_mae": rd(c["abs"] / n), "count_bias": rd(c["sum"] / n), "count_exact": rd(c["exact"] / n)}

    R = {}
    for i in ids:
        c = C[i]
        if c["images"]:
            aps = [ap101(hits[i][t], n_gt[i]) for t in IOUS]
            R[str(i)] = row(c["tp"], c["np"], n_gt[i], (aps[0], mean(aps)), c["iou"], c, c["images"])
    s = lambda k: sum(c[k] for c in C.values())
    tot = row(s("tp"), s("np"), sum(n_gt.values()), (mean([r["ap50"] for r in R.values()]), mean([r["ap"] for r in R.values()])), s("iou"), A, len(rows))
    out = ctx.outputs[0]["path"]
    os.makedirs(out, exist_ok=True)
    items.sort(key=lambda x: (-x["score"], x["sha256"]))
    if spec.get("items"):
        with open(os.path.join(out, "items.jsonl"), "w", encoding="utf-8") as f:
            for x in items[:ITEMS_MAX]:
                f.write(json.dumps(x, sort_keys=True) + "\n")
    dump(os.path.join(out, "analysis.json"), {"format": FORMAT, "analysis": spec.get("analysis"), "truth_sha": spec.get("truth_sha"), "split": spec.get("split"), "images": len(rows), "missing": missing, "ignored": ignored,
                                              "conf": conf, "conf_from": "best_f1" if given is None else "given", "total": tot, "classes": R, "confusion": {"ids": ids, "m": M}, "types": types,
                                              "items_total": len(items), "items_saved": min(len(items), ITEMS_MAX) if spec.get("items") else 0})
    ctx.log("%d imagens: F1 %s, IoU médio %s, erro médio de contagem %s" % (len(rows), tot["f1"], tot["iou"], tot["count_mae"]))
    return {"f1": tot["f1"], "iou": tot["iou"], "count_mae": tot["count_mae"], "images": len(rows)}
