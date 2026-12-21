# -*- coding: utf-8 -*-
"""pkactive.select — escolhe as imagens prioritárias para anotar ou rever e regista porquê.

  entradas: [0] pedido ai-derived (spec.json + candidates.jsonl) · [spec.index_input] versão de um índice pkdino (opcional)
            · [spec.sources[].input] saídas de lotes de modelos (proposals-NNNNN.jsonl)
  saída [0]: selection.json

candidates.jsonl é o universo inteiro da selecção, preparado pelo PK SEM as imagens de teste (nem as de validação usadas para medir). O que não
estiver lá — previsões, vectores, vizinhos — é ignorado aqui também: nenhuma pontuação, contagem ou distância usa outras imagens.
Cada estratégia dá 0–1 a cada imagem e os motivos (imagem ou objecto). Um objecto por anotar é sempre uma suspeita, nunca um facto.
"""
import os
import time

from al_geom import ActiveError, dump, iou, jsonl, load_spec, match, read_predictions
from al_vec import Vectors, robust_z

FORMAT = "pkactive-select/1"
STRATEGIES = ("uncertainty", "disagreement", "diversity", "rare_classes", "outliers", "label_errors", "missing_objects")
REASONS_PER_IMAGE = 20
DEF = {
    "uncertainty": {"center": 0.5, "top": 3},
    "disagreement": {"iou": 0.5, "min_conf": 0.2},
    "diversity": {},
    "rare_classes": {"target": 0, "min_conf": 0.3, "k": 5},
    "outliers": {"k": 10, "z": 3.0},
    "label_errors": {"iou": 0.5, "min_conf": 0.5, "k": 10, "share": 0.6},
    "missing_objects": {"iou": 0.3, "min_conf": 0.5},
}


def same(a, b, rel):
    """A mesma classe, ou uma é caso particular da outra (ontologia): isso não é um conflito."""
    return a == b or (a, b) in rel or (b, a) in rel


def r4(v):
    return round(float(v), 4)


# ── estratégias sobre previsões e anotações ──
def uncertainty(c, P, srcs, p):
    """Confiança junto do ponto de decisão. Por fonte: média dos `top` objectos mais incertos; entre fontes: o máximo."""
    best, why, mid, span = None, [], p["center"], max(p["center"], 1 - p["center"])
    for s, objs in P.items():
        u = sorted(((max(0.0, 1 - abs(o["conf"] - mid) / span), n) for n, o in enumerate(objs)), key=lambda x: (-x[0], x[1]))[:int(p["top"])]
        v = sum(x for x, _ in u) / len(u) if u else 0.0
        best = v if best is None else max(best, v)
        why += [{"code": "uncertain_object", "score": r4(x), "src": s, "class": objs[n]["class"], "box": objs[n]["box"], "conf": r4(objs[n]["conf"])} for x, n in u if x > 0]
    return best, why


def disagreement(c, P, srcs, p, rel=()):
    """Entre cada par de modelos que viram a imagem: peso do que não coincide. Só conta as classes que ambos sabem procurar."""
    keys, tot, why = sorted(P), [], []
    for x in range(len(keys)):
        for y in range(x + 1, len(keys)):
            a, b = keys[x], keys[y]
            ca, cb = srcs[a].get("classes"), srcs[b].get("classes")
            common = None if ca is None and cb is None else set(ca if cb is None else cb if ca is None else set(ca) & set(cb))
            if common is not None and not common:
                continue
            A, B = [[o for o in P[k] if o["conf"] >= p["min_conf"] and (common is None or o["class"] in common)] for k in (a, b)]
            pairs = match(A, B, p["iou"])
            agree = dis = 0.0
            ua, ub = {i for i, _, _ in pairs}, {j for _, j, _ in pairs}
            for i, j, v in pairs:
                w = (A[i]["conf"] + B[j]["conf"]) / 2
                if same(A[i]["class"], B[j]["class"], rel):
                    agree += w
                else:
                    dis += w
                    why.append({"code": "model_class", "score": r4(w), "src": a, "src2": b, "class": A[i]["class"], "class2": B[j]["class"], "box": A[i]["box"], "conf": r4(A[i]["conf"]), "conf2": r4(B[j]["conf"]), "iou": r4(v)})
            for S, used, s, t in ((A, ua, a, b), (B, ub, b, a)):
                for i, o in enumerate(S):
                    if i not in used:
                        dis += o["conf"]
                        why.append({"code": "model_missing", "score": r4(o["conf"]), "src": s, "src2": t, "class": o["class"], "box": o["box"], "conf": r4(o["conf"])})
            tot.append(dis / (dis + agree + 0.5) if dis else 0.0)
    return (max(tot) if tot else None), why


def rare_target(counts, p):
    return float(p["target"]) if p["target"] else max(1.0, sum(counts.values()) / max(1, len(counts)))


def rare_classes(c, P, counts, p):
    """Previsão de uma classe com menos anotações do que o alvo (0 = a média das classes)."""
    if not P:
        return None, []
    t, best, why, done = rare_target(counts, p), 0.0, [], set()
    for s, objs in P.items():
        for o in sorted(objs, key=lambda o: -o["conf"]):
            if o["conf"] < p["min_conf"] or o["class"] not in counts:
                continue
            v = max(0.0, 1 - counts[o["class"]] / t) * o["conf"]
            if v <= 0:
                continue
            best = max(best, v)
            if (s, o["class"]) not in done:
                done.add((s, o["class"]))
                why.append({"code": "rare_predicted", "score": r4(v), "src": s, "class": o["class"], "box": o["box"], "conf": r4(o["conf"]), "count": counts[o["class"]], "target": round(t)})
    return best, why


def label_errors(c, P, p, rel=()):
    """Anotação humana contra um modelo confiante no mesmo sítio: outra classe, ou caixa mal ajustada."""
    if not c["anns"] or not P:
        return None, []
    best, why, seen = 0.0, [], {}
    for s, objs in P.items():
        O = [o for o in objs if o["conf"] >= p["min_conf"]]
        for i, j, v in match(c["anns"], O, 0.1):
            a, o = c["anns"][i], O[j]
            if v >= p["iou"] and not same(a["class"], o["class"], rel):
                # se o mesmo modelo também vê ali a classe anotada com confiança parecida, não há conflito
                if any(q["class"] == a["class"] and iou(q["box"], a["box"]) >= p["iou"] and q["conf"] >= o["conf"] - 0.1 for q in objs):
                    continue
                r = {"code": "label_class", "score": r4(o["conf"]), "src": s, "ann": a["uid"], "class": a["class"], "class2": o["class"], "box": a["box"], "conf": r4(o["conf"]), "iou": r4(v)}
            elif v < p["iou"] and a["class"] == o["class"]:
                r = {"code": "label_box", "score": r4(o["conf"] * (1 - v / p["iou"]) * 0.8), "src": s, "ann": a["uid"], "class": a["class"], "box": a["box"], "box2": o["box"], "conf": r4(o["conf"]), "iou": r4(v)}
            else:
                continue
            best = max(best, r["score"])
            k = (r["ann"], r["code"])
            if k not in seen or seen[k]["score"] < r["score"]:
                seen[k] = r
    why = list(seen.values())
    return best, why


def missing_objects(c, P, p):
    """Modelo confiante onde ninguém anotou, só em imagens que alguém já anotou ou verificou. Não repete o que uma pessoa já rejeitou."""
    if not c["seen"] or not P:
        return None, []
    best, why = 0.0, []
    for s, objs in P.items():
        for o in objs:
            if o["conf"] < p["min_conf"] or o["class"] in c["nobox"] or None in c["nobox"]:
                continue
            if any(iou(a["box"], o["box"]) >= p["iou"] for a in c["anns"]) or any(iou(a["box"], o["box"]) >= 0.5 for a in c["rejected"]):
                continue
            if any(w["class"] == o["class"] and iou(w["box"], o["box"]) >= 0.5 for w in why):
                continue
            v = o["conf"] * (1.0 if c["verified"] else 0.8)   # contradiz uma imagem dada como completa: mais forte
            best = max(best, v)
            why.append({"code": "missing_object", "score": r4(v), "src": s, "class": o["class"], "box": o["box"], "conf": r4(o["conf"]), "verified": bool(c["verified"])})
    return best, why


# ── estratégias sobre embeddings ──
def embed_signals(C, V, cfg, counts, out, rel=()):
    """Outliers, vizinhos com outra classe e semelhança com imagens de classes raras. Escreve em out[estratégia][sha] = [pontuação, motivos]."""
    rows = {"image": [], "object": []}
    for n, m in enumerate(V.metas):
        rows[m["kind"]].append(n)

    def add(st, sha, v, r):
        cur = out[st].setdefault(sha, [0.0, []])
        cur[0] = max(cur[0], v)
        if r:
            cur[1].append(r)
    ann = {(sha, a["uid"]): a for sha, c in C.items() for a in c["anns"]}
    if "outliers" in cfg:
        p = cfg["outliers"]
        for kind, rr in rows.items():
            if len(rr) < 10:
                continue
            k = min(int(p["k"]), len(rr) - 1)
            z = robust_z([1 - sum(s for s, _ in nb) / len(nb) for nb in V.knn(rr, rr, k)])
            for n, zz in zip(rr, z):
                m = V.metas[n]
                v = min(1.0, zz / (2 * p["z"])) if zz >= p["z"] else 0.0
                r = None
                if v:
                    r = {"code": "outlier_" + kind, "score": r4(v), "z": round(min(zz, 1e6), 2)}
                    if kind == "object":
                        a = ann[(m["sha256"], m["ann_uid"])]
                        r.update({"ann": a["uid"], "class": a["class"], "box": a["box"]})
                add("outliers", m["sha256"], v, r)
    if "label_errors" in cfg and len(rows["object"]) >= 5:
        p, rr = cfg["label_errors"], rows["object"]
        cls = {n: ann[(V.metas[n]["sha256"], V.metas[n]["ann_uid"])]["class"] for n in rr}
        for n, nb in zip(rr, V.knn(rr, rr, min(int(p["k"]), len(rr) - 1))):
            votes = {}
            for s, j in nb:
                votes[cls[j]] = votes.get(cls[j], 0.0) + max(s, 0.0)
            tot = sum(votes.values())
            m = V.metas[n]
            best = max(sorted(votes), key=lambda c: votes[c]) if tot > 0 else cls[n]
            share = votes[best] / tot if tot > 0 else 0.0
            if not same(best, cls[n], rel) and share >= p["share"]:
                a = ann[(m["sha256"], m["ann_uid"])]
                add("label_errors", m["sha256"], share, {"code": "label_neighbors", "score": r4(share), "ann": a["uid"], "class": a["class"], "class2": best, "box": a["box"], "share": r4(share), "k": len(nb)})
            else:
                add("label_errors", m["sha256"], 0.0, None)
    if "rare_classes" in cfg:
        p = cfg["rare_classes"]
        t = rare_target(counts, p)
        lab = [n for n in rows["image"] if C[V.metas[n]["sha256"]]["anns"]]
        new = [n for n in rows["image"] if not C[V.metas[n]["sha256"]]["seen"]]
        if lab and new:
            for n, nb in zip(new, V.knn(new, lab, int(p["k"]))):
                sh = {}
                for s, j in nb:
                    for c in {a["class"] for a in C[V.metas[j]["sha256"]]["anns"]}:
                        sh[c] = sh.get(c, 0) + 1.0 / len(nb)
                top = max(((max(0.0, 1 - counts[c] / t) * f, -c) for c, f in sh.items() if c in counts), default=(0.0, 0))
                v = top[0] * 0.8   # parecença, não previsão: vale menos do que um modelo a apontar o objecto
                add("rare_classes", V.metas[n]["sha256"], v, {"code": "rare_similar", "score": r4(v), "class": -top[1], "count": counts[-top[1]], "target": round(t), "share": r4(sh[-top[1]])} if v > 0 else None)


class Diversity:
    """Farthest-first: distância (1 − coseno) de cada candidata ao já anotado e ao já escolhido, relativa à maior distância inicial."""

    def __init__(self, C, V):
        self.V, self.rows = V, [n for n, m in enumerate(V.metas) if m["kind"] == "image"]
        self.pos = {V.metas[n]["sha256"]: k for k, n in enumerate(self.rows)}
        lab = [n for n in self.rows if C[V.metas[n]["sha256"]]["seen"]]
        if lab:
            self.d = [max(0.0, 1 - nb[0][0]) if nb else 0.0 for nb in V.knn(self.rows, lab, 1)]
            done = set(lab)
            self.d = [0.0 if n in done else x for n, x in zip(self.rows, self.d)]
        else:
            self.d = [1.0] * len(self.rows)
        self.scale = max(self.d + [1e-6])
        self.empty = not lab

    def get(self, sha):
        k = self.pos.get(sha)
        return None if k is None else min(1.0, self.d[k] / self.scale)

    def take(self, sha):
        k = self.pos.get(sha)
        if k is None:
            return
        s = self.V.sims(self.rows[k], self.rows)
        new = [max(0.0, 1 - x) for x in s]
        self.d = [min(a, b) for a, b in zip(self.d, new)]
        self.d[k] = 0.0
        if self.empty:
            self.empty, self.scale = False, max(self.d + [1e-6])


def choose(C, scores, weights, budget, combine, div, stop=lambda: False, progress=None):
    """→ [(sha, pontuação, {estratégia: valor}, estratégia da quota|None)]. Nunca escolhe uma imagem sem nenhum motivo (pontuação 0)."""
    W = sum(weights.values()) or 1.0
    wmax = max(weights.values(), default=1.0)
    order = sorted(C)
    val = lambda st, sha: (scores[st].get(sha) or [0.0])[0] or 0.0
    fixed = [s for s in weights if s != "diversity"]
    if combine == "max":
        base = {s: max([weights[t] * val(t, s) for t in fixed] + [0.0]) / wmax for s in order}
    else:
        base = {s: sum(weights[t] * val(t, s) for t in fixed) / W for s in order}
    out, left = [], set(order)

    def add(sha, sc, via=None):
        sv = {t: (None if sha not in scores[t] or scores[t][sha][0] is None else r4(scores[t][sha][0])) for t in fixed}
        if "diversity" in weights:
            d = div.get(sha) if div else None
            sv["diversity"] = None if d is None else r4(d)
        out.append((sha, r4(sc), sv, via))
        left.discard(sha)
        if div and "diversity" in weights:
            div.take(sha)
        if progress and len(out) % 50 == 0:
            progress(60 + 35.0 * len(out) / budget)

    def dv(sha):
        return (div.get(sha) or 0.0) if div else 0.0
    if combine == "quota":
        n = {t: int(budget * w / W) for t, w in weights.items()}
        for t in sorted(weights, key=lambda t: (-(budget * weights[t] / W - n[t]), t))[:budget - sum(n.values())]:
            n[t] += 1
        for t in sorted(weights, key=lambda t: (t == "diversity", -weights[t], t)):   # a diversidade no fim: completa o que as outras não cobriram
            if t != "diversity":
                for sha in sorted((s for s in left if val(t, s) > 0), key=lambda s: (-val(t, s), s))[:n[t]]:
                    add(sha, val(t, sha), t)
                continue
            for _ in range(n[t]):
                cand = [(dv(s), s) for s in left if dv(s) > 0]
                if not cand or stop():
                    break
                d, sha = min(cand, key=lambda x: (-x[0], x[1]))
                add(sha, d, t)
        return out
    wd = weights.get("diversity", 0.0)
    if not (div and wd):
        for sha in sorted(order, key=lambda s: (-base[s], s))[:budget]:
            if base[sha] > 0:
                add(sha, base[sha])
        return out
    gain = (lambda s: max(base[s], wd * dv(s) / wmax)) if combine == "max" else (lambda s: base[s] + wd * dv(s) / W)
    while left and len(out) < budget and not stop():
        g, sha = min(((gain(s), s) for s in left), key=lambda x: (-x[0], x[1]))
        if g <= 0:
            break
        add(sha, g)
    return out


def select(params, ctx, np="auto"):
    t0 = time.time()
    spec = load_spec(ctx, FORMAT)
    req, out_dir = ctx.inputs[0]["path"], ctx.outputs[0]["path"]
    os.makedirs(out_dir, exist_ok=True)
    prog = ctx.progress if hasattr(ctx, "progress") else (lambda v: None)
    cfg, weights = {}, {}
    for st, x in spec["strategies"].items():
        if st not in STRATEGIES:
            raise ActiveError("estratégia desconhecida: %s" % st)
        weights[st] = float(x.get("weight") or 0)
        cfg[st] = dict(DEF[st], **(x.get("params") or {}))
    weights = {k: v for k, v in weights.items() if v > 0}
    cfg = {k: cfg[k] for k in weights}
    if not weights:
        raise ActiveError("nenhuma estratégia com peso")
    C = {}
    for c in jsonl(os.path.join(req, "candidates.jsonl")):
        C[c["sha256"]] = {"seen": bool(c.get("seen")), "verified": bool(c.get("verified")), "anns": c.get("anns") or [], "nobox": set(c.get("nobox") or []), "rejected": c.get("rejected") or [], "preds": c.get("preds") or {}}
    # só o que pode ser escolhido; as restantes candidatas servem de contexto (contagens, vizinhos, o que já está anotado)
    blocked = set(spec.get("blocked") or [])
    srcs, ignored, P = spec.get("sources") or [], {}, {sha: {} for sha in C}
    for n, s in enumerate(srcs):
        if s.get("input") is None:
            for sha, c in C.items():
                if str(n) in c["preds"]:
                    P[sha][n] = c["preds"][str(n)]
            continue
        got, ig = read_predictions(ctx.inputs[int(s["input"])]["path"], C)
        ignored[s["id"]] = ig
        for sha, objs in got.items():
            P[sha][n] = objs
    prog(20)
    rel = {(int(a), int(b)) for a, b in spec.get("related") or []}
    counts = {int(k): int(v) for k, v in (spec.get("class_counts") or {}).items()}
    scores = {t: {} for t in weights}
    for sha, c in C.items():
        for t, f in (("uncertainty", lambda: uncertainty(c, P[sha], srcs, cfg[t])), ("disagreement", lambda: disagreement(c, P[sha], srcs, cfg[t], rel)),
                     ("rare_classes", lambda: rare_classes(c, P[sha], counts, cfg[t])), ("label_errors", lambda: label_errors(c, P[sha], cfg[t], rel)),
                     ("missing_objects", lambda: missing_objects(c, P[sha], cfg[t]))):
            if t in cfg:
                v, why = f()
                if v is not None:
                    scores[t][sha] = [v, why]
    div, V = None, None
    if spec.get("index_input") is not None:
        uids = {(sha, a["uid"]) for sha, c in C.items() for a in c["anns"]}
        V = Vectors(ctx.inputs[int(spec["index_input"])]["path"], lambda m: m.get("sha256") in C and (m.get("kind") == "image" or (m.get("kind") == "object" and (m["sha256"], m.get("ann_uid")) in uids)), np)
        ignored["index"] = V.ignored
        prog(35)
        embed_signals(C, V, cfg, counts, scores, rel)
        if "diversity" in weights:
            div = Diversity(C, V)
    prog(60)
    pool = {sha: c for sha, c in C.items() if sha not in blocked}
    sel = choose(pool, scores, weights, int(spec["budget"]), spec.get("combine") or "weighted", div, lambda: bool(getattr(ctx, "stopping", False)), prog)
    if getattr(ctx, "stopping", False):
        raise ActiveError("interrompida")
    items = []
    for rank, (sha, sc, sv, via) in enumerate(sel):
        why = []
        for t in weights:
            if t == "diversity":
                if sv.get(t):
                    why.append({"strategy": t, "code": "diverse", "score": sv[t]})
            else:
                why += [dict(r, strategy=t) for r in (scores[t].get(sha) or [0, []])[1]]
        why.sort(key=lambda r: (-r["score"] * weights[r["strategy"]], r["strategy"], r["code"], str(r.get("ann")), str(r.get("box"))))
        keep, per = [], {}
        for r in why:   # pelo menos o motivo mais forte de cada estratégia, até ao limite
            per[r["strategy"]] = per.get(r["strategy"], 0) + 1
            if per[r["strategy"]] == 1:
                keep.append(r)
        keep += [r for r in why if not any(r is q for q in keep)]
        items.append({"sha256": sha, "rank": rank + 1, "score": sc, "scores": sv, "via": via, "reasons": keep[:REASONS_PER_IMAGE], "reasons_total": len(why)})
    stats = {"candidates": len(C), "selectable": len(pool), "selected": len(items), "ignored": ignored, "seconds": round(time.time() - t0, 1),
             "with_data": {t: (len(div.rows) if div else 0) if t == "diversity" else len(scores[t]) for t in weights},
             "flagged": {t: sum(1 for x in items if (x["scores"].get(t) or 0) > 0) for t in weights}}
    dump(os.path.join(out_dir, "selection.json"), {"format": FORMAT, "cycle": spec.get("cycle"), "items": items, "stats": stats})
    ctx.log("%d imagens escolhidas de %d candidatas" % (len(items), len(pool)))
    return {"selected": len(items), "candidates": len(C)}
