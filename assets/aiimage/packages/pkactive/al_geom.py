# -*- coding: utf-8 -*-
"""Caixas, correspondências e leitura das previsões (proposals-NNNNN.jsonl de pkgrounding.batch / pksam3.batch)."""
import glob
import json
import math
import os


class ActiveError(Exception):
    pass


def jsonl(path):
    with open(path, encoding="utf-8") as f:
        for line in f:
            if line.strip():
                yield json.loads(line)


def dump(path, obj):
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(obj, f, ensure_ascii=False, sort_keys=True)
    os.replace(tmp, path)


def load_spec(ctx, fmt):
    if not ctx.inputs or not ctx.outputs:
        raise ActiveError("a tarefa precisa do pedido e de uma saída")
    with open(os.path.join(ctx.inputs[0]["path"], "spec.json"), encoding="utf-8") as f:
        spec = json.load(f)
    if spec.get("format") != fmt:
        raise ActiveError("pedido noutro formato (%s): actualiza o pacote pkactive" % spec.get("format"))
    return spec


def box_of(a):
    """[x1, y1, x2, y2] de uma anotação (bbox, máscara com caixa, polígono ou caixa orientada); None se não tem posição."""
    b = a.get("bbox")
    if isinstance(b, dict):
        return [b["x"], b["y"], b["x"] + b["w"], b["y"] + b["h"]]
    if a.get("polygons"):
        pts = [p for g in a["polygons"] for p in g.get("outer", [])]
        if pts:
            return [min(p[0] for p in pts), min(p[1] for p in pts), max(p[0] for p in pts), max(p[1] for p in pts)]
    o = a.get("obbox")
    if isinstance(o, dict):
        t = math.radians(o.get("angle") or 0)
        w = abs(o["w"] * math.cos(t)) + abs(o["h"] * math.sin(t))
        h = abs(o["w"] * math.sin(t)) + abs(o["h"] * math.cos(t))
        return [o["cx"] - w / 2, o["cy"] - h / 2, o["cx"] + w / 2, o["cy"] + h / 2]
    return None


def iou(a, b):
    w, h = min(a[2], b[2]) - max(a[0], b[0]), min(a[3], b[3]) - max(a[1], b[1])
    if w <= 0 or h <= 0:
        return 0.0
    i = w * h
    u = (a[2] - a[0]) * (a[3] - a[1]) + (b[2] - b[0]) * (b[3] - b[1]) - i
    return i / u if u > 0 else 0.0


def match(A, B, thr):
    """Pares (i, j, iou), cada caixa só uma vez, os mais sobrepostos primeiro."""
    c = sorted(((iou(a["box"], b["box"]), i, j) for i, a in enumerate(A) for j, b in enumerate(B)), key=lambda x: (-x[0], x[1], x[2]))
    ua, ub, out = set(), set(), []
    for v, i, j in c:
        if v < thr or v <= 0:
            break
        if i not in ua and j not in ub:
            ua.add(i)
            ub.add(j)
            out.append((i, j, v))
    return out


def read_predictions(d, keep):
    """→ ({sha: [{class, box, conf}]}, imagens ignoradas). Só as imagens de `keep`: tudo o resto (incluindo teste) nem chega a ser guardado."""
    files = sorted(glob.glob(os.path.join(d, "proposals-*.jsonl")))
    if not files:
        raise ActiveError("sem previsões em %s" % d)
    out, ignored = {}, 0
    for f in files:
        for r in jsonl(f):
            sha = r.get("sha256")
            if sha not in keep:
                ignored += 1
                continue
            p = out.setdefault(sha, [])
            for a in r.get("annotations") or []:
                b, c, s = box_of(a), (a.get("class") or {}).get("id"), a.get("confidence")
                if b and c is not None and s is not None:
                    p.append({"class": int(c), "box": [round(float(v), 2) for v in b], "conf": max(0.0, min(1.0, float(s)))})
    return out, ignored
