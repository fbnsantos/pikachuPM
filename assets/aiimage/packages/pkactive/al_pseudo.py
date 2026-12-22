# -*- coding: utf-8 -*-
"""pkactive.pseudo — compara professores e junta as previsões deles em pseudo-labels (aprendizagem Teacher–Student). Não corre modelos: só CPU, só biblioteca padrão.

  entradas: [0] pedido (spec.json, truth.jsonl, items.jsonl) · «p0», «p1»… previsões de cada professor ; saída [0]: result.json, labels.jsonl

Pseudo-label = anotação escrita por modelos, por confirmar. Não é knowledge distillation (essa corre dentro do treino do estudante).
Regras: a confiança de um objecto é a média dos professores que conhecem a classe (quem não o viu conta 0). O limiar de cada classe é o menor que atinge a precisão pedida na
VALIDAÇÃO; sem lá chegar, nada dessa classe é aceite sem uma pessoa. Uma imagem com uma só dúvida vai inteira para revisão: usá-la ensinaria que o objecto duvidoso não existe.
O que uma pessoa anotou, verificou ou rejeitou ganha sempre."""
import json
import os

from al_analyze import best_conf, read_any
from al_eval import IOUS, MISSING_MAX, ap101, assign, mean
from al_geom import ActiveError, dump, iou, jsonl, load_spec

FORMAT = "pkteacher-pseudo/1"
MAX_DETS = 100
CROSS = 0.7      # duas classes no mesmo sítio
CLASH = 0.5      # com o que uma pessoa já decidiu
MIN_HITS = 5     # menos do que isto na validação não chega para fixar um limiar


def measure(T, P, cids, conf=None):
    """As mesmas contas de tr_core.evaluate (o teste compara-as). T: {sha: {known, anns}}; P: {sha: [{class, box, conf}]}."""
    A = {}
    for cid in cids:
        rows = [([a for a in t["anns"] if a["class"] == cid], sorted((p for p in P.get(s, []) if p["class"] == cid), key=lambda p: -p["conf"])[:MAX_DETS]) for s, t in T.items() if cid in t["known"]]
        if rows:
            A[cid] = (len(rows), sum(len(g) for g, _ in rows), {thr: [(p["conf"], ok) for g, pr in rows for p, ok in zip(pr, assign(g, pr, thr))] for thr in IOUS})
    n = sum(a[1] for a in A.values())
    if not n:
        return None
    if conf is None:
        conf = best_conf([h for a in A.values() for h in a[2][0.5]], n)
    R = {}
    for cid, (im, gt, h) in A.items():
        good = [ok for c, ok in h[0.5] if c >= conf]
        R[cid] = dict(_row([ap101(h[t], gt) for t in IOUS], sum(good), len(good), gt), images=im)
    tp, np_ = sum(r["tp"] for r in R.values()), sum(r["tp"] + r["fp"] for r in R.values())
    return {"conf": conf, "images": len(T), "total": dict(_row([None], tp, np_, n), ap50=_rd(mean([r["ap50"] for r in R.values()])), ap=_rd(mean([r["ap"] for r in R.values()])), images=len(T)),
            "classes": {str(k): v for k, v in R.items()}}


def _rd(v):
    return None if v is None else round(v, 4)


def _row(aps, tp, n, gt):
    return {"gt": gt, "tp": tp, "fp": n - tp, "fn": gt - tp, "ap50": _rd(aps[0]), "ap": _rd(mean(aps)), "precision": _rd(tp / n) if n else None, "recall": _rd(tp / gt) if gt else None,
            "f1": _rd(2 * tp / (n + gt)) if n + gt else None}


def fuse(dets, cids, knows, thr):
    """dets: [[{class, box, conf}]] por professor; knows: [conjunto de classes] → [{class, box, conf, by: [índices]}]. Cada professor entra uma só vez em cada objecto."""
    out = []
    for cid in cids:
        T = [k for k, s in enumerate(knows) if cid in s]
        if not T:
            continue
        C = []
        for c, k, b in sorted(((d["conf"], k, d["box"]) for k in T for d in sorted((x for x in dets[k] if x["class"] == cid), key=lambda x: -x["conf"])[:MAX_DETS]), key=lambda x: (-x[0], x[1], x[2])):
            best = max(((iou(q["box"], b), -i) for i, q in enumerate(C) if k not in q["m"]), default=(0, 0))
            if best[0] >= thr:
                q = C[-best[1]]
                q["m"][k] = (c, b)
                w = sum(v[0] for v in q["m"].values()) or 1.0
                q["box"] = [sum(v[0] * v[1][i] for v in q["m"].values()) / w for i in range(4)]
            else:
                C.append({"box": list(b), "m": {k: (c, b)}})
        out += [{"class": cid, "box": [round(x, 1) for x in q["box"]], "conf": round(sum(v[0] for v in q["m"].values()) / len(T), 4), "by": sorted(q["m"])} for q in C]
    return sorted(out, key=lambda x: -x["conf"])


def threshold(hits, target):
    """Menor limiar com precisão >= alvo na validação → (limiar, precisão, nº de detecções acima) ou None se não se consegue."""
    hits = sorted(hits, key=lambda h: -h[0])
    tp, best = 0, None
    for k, (c, ok) in enumerate(hits):
        tp += bool(ok)
        if k + 1 < len(hits) and hits[k + 1][0] == c:
            continue
        if k + 1 >= MIN_HITS and tp / (k + 1) >= target - 1e-9:
            best = (c, tp / (k + 1), k + 1)
    return best


def sort_out(item, F, thr, doubt, agree, knows):
    """Decide cada detecção de uma imagem → {labels, state}. labels: o que uma pessoa anotou (source human) + pseudo-labels (accept ou doubt)."""
    human, rej, known = item.get("anns") or [], item.get("rejected") or [], set(item.get("known") or [])
    L, nd = [], 0
    for d in F:
        if d["class"] in known or d["conf"] < doubt or any(iou(h["box"], d["box"]) >= CLASH for h in human) or any(r["class"] in (d["class"], None) and iou(r["box"], d["box"]) >= CLASH for r in rej):
            continue
        t = thr.get(d["class"])
        need = min(agree, sum(d["class"] in s for s in knows))
        L.append(dict(d, state="accept" if t is not None and d["conf"] >= t and len(d["by"]) >= need else "doubt"))
    keep = []
    for d in L:   # por confiança: a segunda classe no mesmo sítio não se escolhe por nós
        o = next((k for k in keep if k["class"] != d["class"] and iou(k["box"], d["box"]) >= CROSS), None)
        if o:
            o["state"] = "doubt"
            o["other"] = d["class"]
        else:
            keep.append(d)
    nd = sum(d["state"] == "doubt" for d in keep)
    return {"labels": [dict(h, source="human") for h in human] + [dict(d, source="pseudo") for d in keep], "state": "review" if nd else "auto" if keep else "empty",
            "score": round(sum(1 - abs(2 * d["conf"] - 1) for d in keep if d["state"] == "doubt"), 4)}


def agreement(A, B, ca, cb, shas, cids):
    """2·comuns / total das detecções acima do limiar de cada professor (IoU 0,5, mesma classe)."""
    m = n = 0
    for s in shas:
        for c in cids:
            a, b = ([p for p in sorted(X.get(s, []), key=lambda p: -p["conf"]) if p["class"] == c and p["conf"] >= t] for X, t in ((A, ca), (B, cb)))
            m, n = m + sum(assign(a, b, 0.5)), n + len(a) + len(b)
    return round(2 * m / n, 4) if n else None


def pseudo(params, ctx):
    spec = load_spec(ctx, FORMAT)
    d, out, cfg = ctx.inputs[0]["path"], ctx.outputs[0]["path"], spec["config"]
    os.makedirs(out, exist_ok=True)
    T = {t["sha256"]: t for t in jsonl(os.path.join(d, "truth.jsonl"))}
    I = {i["sha256"]: i for i in jsonl(os.path.join(d, "items.jsonl"))}
    if set(T) & set(I):
        raise ActiveError("uma imagem não pode ser de validação e receber pseudo-labels")
    cids, by = [int(c["id"]) for c in spec["classes"]], {i.get("name"): i["path"] for i in ctx.inputs}
    P, D, rep = [], [], []
    knows = [set(int(c) for c in t["classes"]) & set(cids) for t in spec["teachers"]]
    keep = dict(T)
    keep.update(I)
    for k, t in enumerate(spec["teachers"]):
        if "p%d" % k not in by:
            raise ActiveError("faltam as previsões do professor %s" % t["label"])
        p, _ = read_any(by["p%d" % k], keep)
        miss = {"val": len(set(T) - set(p)), "train": len(set(I) - set(p))}
        if miss["val"] > MISSING_MAX * len(T) or miss["train"] > MISSING_MAX * len(I):
            raise ActiveError("o professor %s não processou %d das %d imagens" % (t["label"], miss["val"] + miss["train"], len(T) + len(I)))
        P.append(p)
        D.append(_dims(by["p%d" % k], I))
        m = measure(T, p, sorted(knows[k])) if T else None
        rep.append({"label": t["label"], "metrics": m, "missing": miss["val"] + miss["train"], "detections": sum(len([x for x in p.get(s, []) if x["conf"] >= (m["conf"] if m else cfg["accept"])]) for s in I)})
        ctx.log("%s: %s" % (t["label"], "mAP50 %.3f na validação" % (m["total"]["ap50"] or 0) if m else "sem validação para medir"))
    V = {s: fuse([p.get(s, []) for p in P], cids, knows, cfg["iou"]) for s in T}
    cons = measure(T, V, cids) if T else None
    thr, cal = {}, {}
    for c in cids:
        if cfg.get("precision"):   # só os objectos que passam o acordo exigido contam para o limiar, como depois na aceitação
            need = min(cfg["agree"], sum(c in s for s in knows))
            H = []
            for s, t in T.items():
                if c in t["known"]:
                    pr = [x for x in V[s] if x["class"] == c and len(x["by"]) >= need]
                    H += [(x["conf"], ok) for x, ok in zip(pr, assign([a for a in t["anns"] if a["class"] == c], pr, 0.5))]
            r = threshold(H, cfg["precision"])
            thr[c] = max(r[0], cfg["doubt"]) if r else None
            cal[c] = {"threshold": thr[c], "precision": round(r[1], 4) if r else None, "n": r[2] if r else len(H)}
        else:
            thr[c] = cfg["accept"]
            cal[c] = {"threshold": thr[c], "precision": None, "n": None}
    n, tot = {"auto": 0, "review": 0, "empty": 0, "missing": 0}, {str(c): {"accept": 0, "doubt": 0} for c in cids}
    with open(os.path.join(out, "labels.jsonl"), "w", encoding="utf-8") as f:
        for k, (s, it) in enumerate(sorted(I.items())):
            if any(s not in p for p in P):   # um professor não a viu: não se decide nada
                n["missing"] += 1
                continue
            r = sort_out(it, fuse([p[s] for p in P], cids, knows, cfg["iou"]), thr, cfg["doubt"], cfg["agree"], knows)
            n[r["state"]] += 1
            for x in r["labels"]:
                if x["source"] == "pseudo":
                    tot[str(x["class"])][x["state"]] += 1
            w = next((q[s] for q in D if s in q), None)
            f.write(json.dumps(dict(r, sha256=s, size=w), separators=(",", ":")) + "\n")
            if k % 500 == 0:
                ctx.progress(100.0 * (k + 1) / len(I), "%d de %d imagens" % (k + 1, len(I)))
    pairs = []
    for a in range(len(P)):
        for b in range(a + 1, len(P)):
            ca, cb = (rep[x]["metrics"]["conf"] if rep[x]["metrics"] else cfg["accept"] for x in (a, b))
            pairs.append({"a": a, "b": b, "agreement": agreement(P[a], P[b], ca, cb, list(I), sorted(knows[a] & knows[b]))})
    dump(os.path.join(out, "result.json"), {"format": FORMAT, "round": spec["round"], "truth_sha": spec["truth_sha"], "teachers": rep, "consensus": cons, "pairs": pairs, "images": n,
                                            "classes": {str(c): dict(cal[c], **tot[str(c)]) for c in cids}})
    ctx.log("%(auto)d imagens aceites, %(review)d para rever, %(empty)d sem objectos previstos" % n)
    return n


def _dims(d, keep):
    o = {}
    for f in sorted(os.listdir(d)):
        if f.startswith("proposals-") and f.endswith(".jsonl"):
            for r in jsonl(os.path.join(d, f)):
                if r.get("sha256") in keep and r.get("width") and r.get("height"):
                    o[r["sha256"]] = [int(r["width"]), int(r["height"])]
    return o
