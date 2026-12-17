# -*- coding: utf-8 -*-
"""Projecção 2D de um índice de embeddings (PCA ou UMAP) + análises para a vista interactiva do Data Explorer.

Corre num servidor de processamento (plugin pkdino.project), nunca no PK. Saída: um único projection.json em colunas
(`pkdino-projection/1`): coordenadas, proveniência de cada ponto, clusters, pontuação de outlier, suspeitas de classe errada
e semelhança entre classes. Só stdlib; usa numpy (PCA rápido) e umap-learn (UMAP) quando existem.
"""
import hashlib
import json
import math
import random

import vindex

FORMAT = "pkdino-projection/1"
METHODS = ("pca", "umap")
MAX_POINTS = 200000
ATTRS = ("origin", "status", "model", "confidence")   # atributos do embedding (instantâneo no momento do cálculo)


class ProjectionError(RuntimeError):
    pass


def _sample(n, max_points, seed):
    if n <= max_points:
        return list(range(n))
    rnd = random.Random(seed)
    return sorted(rnd.sample(range(n), max_points))


def pca2(idx, rows):
    """Duas primeiras componentes principais dos vectores `rows` → (xs, ys, variância explicada)."""
    np = idx.np
    if np is not None:
        X = np.array([idx.mat[i] for i in rows], dtype="float64")
        X -= X.mean(axis=0)
        if X.shape[0] > 20000:   # ajusta numa amostra e projecta tudo
            sub = X[np.random.RandomState(0).choice(X.shape[0], 20000, replace=False)]
        else:
            sub = X
        _u, s, vt = np.linalg.svd(sub, full_matrices=False)
        comp = vt[:2]
        Y = X @ comp.T
        tot = float((s ** 2).sum()) or 1.0
        ev = [float(s[0] ** 2 / tot), float(s[1] ** 2 / tot) if len(s) > 1 else 0.0]
        return Y[:, 0].tolist(), (Y[:, 1].tolist() if Y.shape[1] > 1 else [0.0] * len(rows)), ev
    # Python puro: iteração de potência com deflação sobre os dados centrados
    X = [idx.vec(i) for i in rows]
    d, n = len(X[0]), len(X)
    mean = [sum(r[j] for r in X) / n for j in range(d)]
    X = [[r[j] - mean[j] for j in range(d)] for r in X]
    total = sum(v * v for r in X for v in r) or 1.0
    comps, evs = [], []
    rnd = random.Random(0)
    for _ in range(2):
        v = [rnd.random() - 0.5 for _ in range(d)]
        for _it in range(60):
            for c in comps:   # ortogonaliza
                p = sum(a * b for a, b in zip(v, c))
                v = [a - p * b for a, b in zip(v, c)]
            w = [0.0] * d
            for r in X:
                p = sum(a * b for a, b in zip(r, v))
                for j in range(d):
                    w[j] += p * r[j]
            nv = math.sqrt(sum(a * a for a in w)) or 1.0
            v = [a / nv for a in w]
        comps.append(v)
        evs.append(sum(sum(a * b for a, b in zip(r, v)) ** 2 for r in X) / total)
    return [sum(a * b for a, b in zip(r, comps[0])) for r in X], [sum(a * b for a, b in zip(r, comps[1])) for r in X], evs


def umap2(idx, rows, p):
    try:
        import umap   # noqa: F401  (umap-learn)
    except ImportError:
        raise ProjectionError("UMAP não está instalado neste servidor (receita «dinov3»: pip umap-learn); usa PCA ou instala-o")
    np = idx.np
    if np is None:
        raise ProjectionError("UMAP precisa de numpy")
    X = np.array([idx.mat[i] for i in rows], dtype="float32")
    red = umap.UMAP(n_components=2, n_neighbors=int(p.get("n_neighbors") or 15), min_dist=float(p.get("min_dist") if p.get("min_dist") is not None else 0.1),
                    metric="cosine", random_state=int(p.get("seed") or 0), low_memory=len(rows) > 50000)
    Y = red.fit_transform(X)
    return Y[:, 0].tolist(), Y[:, 1].tolist(), None


def _dict_col(values):
    """Valores categóricos → (tabela, índices); None fica -1."""
    table, pos, out = [], {}, []
    for v in values:
        if v is None:
            out.append(-1)
            continue
        if v not in pos:
            pos[v] = len(table)
            table.append(v)
        out.append(pos[v])
    return table, out


def class_analysis(idx, rows, knn, cls, k_sim=0.0):
    """Centróides por classe → semelhança entre classes e coesão; suspeitas de classe errada por votação dos vizinhos."""
    by = {}
    for r, c in zip(range(len(rows)), cls):
        if c is not None:
            by.setdefault(c, []).append(rows[r])
    ids = sorted(by, key=lambda c: -len(by[c]))[:60]
    cents = {}
    for c in ids:
        acc = None
        for i in by[c]:
            v = idx.vec(i)
            acc = v[:] if acc is None else [a + b for a, b in zip(acc, v)]
        nrm = math.sqrt(sum(a * a for a in acc)) or 1.0
        cents[c] = [a / nrm for a in acc]
    sim = [[round(vindex.dot(cents[a], cents[b]), 4) for b in ids] for a in ids]
    pairs = sorted(({"a": ids[i], "b": ids[j], "sim": sim[i][j]} for i in range(len(ids)) for j in range(i + 1, len(ids))), key=lambda x: -x["sim"])[:40]
    return {"ids": ids, "counts": [len(by[c]) for c in ids], "sim": sim, "pairs": pairs}


def project(idx, p, allowed=None):
    """p: method, n_neighbors, min_dist, seed, max_points, clusters (k, 0 = nenhum), k (vizinhos), z, kinds, suspect_share."""
    if allowed is not None and set(m.get("run") for m in idx.metas) - set(allowed):
        raise ProjectionError("sem acesso a todas as origens deste índice")
    method = p.get("method") or "pca"
    if method not in METHODS:
        raise ProjectionError("method: pca ou umap")
    kinds = set(p.get("kinds") or [])
    maxp = max(10, min(int(p.get("max_points") or 50000), MAX_POINTS))
    cand = [i for i, m in enumerate(idx.metas) if not kinds or m.get("kind") in kinds]
    if len(cand) < 3:
        raise ProjectionError("pontos a menos para projectar (%d)" % len(cand))
    pick = _sample(len(cand), maxp, int(p.get("seed") or 0))
    rows = [cand[i] for i in pick]
    if method == "pca":
        xs, ys, ev = pca2(idx, rows)
    else:
        xs, ys, ev = umap2(idx, rows, p)
    metas = [idx.metas[i] for i in rows]
    pos = {r: n for n, r in enumerate(rows)}
    # vizinhos (só entre os pontos apresentados: é o que o utilizador vê e confere)
    k = max(2, min(int(p.get("k") or 10), max(2, len(rows) - 1)))
    sub = _SubIndex(idx, rows)
    knn = sub.knn(k)
    # outliers (distância média aos vizinhos, z robusto por MAD)
    sc = [1.0 - (sum(s for s, _ in row) / len(row) if row else 1.0) for row in knn]
    sv = sorted(sc)
    med = sv[len(sv) // 2]
    mad = sorted(abs(s - med) for s in sv)[len(sv) // 2] or 1e-9
    oz = [round((s - med) / (1.4826 * mad), 2) for s in sc]
    # clusters
    clu = [-1] * len(rows)
    kc = int(p.get("clusters") or 0)
    if kc > 0:
        kc = min(kc, len(rows))
        assign = vindex.kmeans(sub, kc, seed=int(p.get("seed") or 0))
        assign = assign[0] if isinstance(assign, tuple) else assign
        clu = [int(a) for a in assign]
    # suspeitas de classe errada e classe sugerida
    cls = [m.get("class") for m in metas]
    share = float(p.get("suspect_share") or 0.6)
    sus, sug = [0.0] * len(rows), [None] * len(rows)
    for n, row in enumerate(knn):
        if cls[n] is None:
            continue
        votes, tot = {}, 0.0
        for s, j in row:
            if cls[j] is None:
                continue
            w = max(s, 0.0)
            votes[cls[j]] = votes.get(cls[j], 0.0) + w
            tot += w
        if tot <= 0:
            continue
        best = max(votes, key=votes.get)
        if best != cls[n] and votes[best] / tot >= share:
            sus[n] = round(votes[best] / tot, 3)
            sug[n] = best
    ctab, cidx = _dict_col([m.get("kind") for m in metas])
    rtab, ridx = _dict_col([m.get("run") for m in metas])
    out = {"format": FORMAT, "method": method, "params": {k_: v for k_, v in p.items() if k_ != "allowed_runs"}, "explained": ev,
           "index": {"uuid": idx.m.get("index_uuid"), "version": idx.m.get("version"), "count": idx.n, "dims": idx.dims, "engine": idx.engine, "model": idx.m["model"], "params": idx.m["params"]},
           "n_total": len(cand), "n": len(rows), "sampled": len(rows) < len(cand),
           "kinds": ctab, "runs": rtab, "columns": {
               "id": [m.get("id") for m in metas], "x": [round(v, 4) for v in xs], "y": [round(v, 4) for v in ys], "kind": cidx, "run": ridx,
               "sha": [m.get("sha256") for m in metas], "ds": [m.get("dataset_id") for m in metas], "cls": cls, "box": [m.get("box") for m in metas],
               "ann": [m.get("ann_uid") for m in metas], "clu": clu, "oz": oz, "sus": sus, "sug": sug}}
    for a in ATTRS:
        vals = [m.get(a) for m in metas]
        if a == "confidence":
            out["columns"][a] = [None if v is None else round(float(v), 4) for v in vals]
        else:
            t, ix = _dict_col(vals)
            out["columns"][a] = ix
            out.setdefault("categories", {})[a] = t
    out["outlier"] = {"median_distance": round(med, 5), "threshold_z": float(p.get("z") or 3.0), "k": k, "flagged": sum(1 for z in oz if z > float(p.get("z") or 3.0))}
    out["clusters"] = _cluster_summary(clu, metas, cls) if kc > 0 else []
    out["suspects"] = {"share": share, "count": sum(1 for s in sus if s)}
    out["classes"] = class_analysis(idx, rows, knn, cls)
    return out


def _cluster_summary(clu, metas, cls):
    g = {}
    for n, c in enumerate(clu):
        g.setdefault(c, []).append(n)
    res = []
    for c, mem in sorted(g.items(), key=lambda kv: -len(kv[1])):
        cc = {}
        for n in mem:
            if cls[n] is not None:
                cc[cls[n]] = cc.get(cls[n], 0) + 1
        top = sorted(cc.items(), key=lambda kv: -kv[1])[:3]
        res.append({"cluster": c, "size": len(mem), "top_classes": [{"class": a, "n": b} for a, b in top], "purity": round(top[0][1] / sum(cc.values()), 3) if cc else None})
    return res


class _SubIndex:
    """Vista de um sub-conjunto de linhas de um Index (mesma interface mínima: vec, search, n, np, mat para kmeans/knn)."""

    def __init__(self, idx, rows):
        self.idx, self.rows, self.n, self.dims, self.np, self.fa = idx, rows, len(rows), idx.dims, idx.np, idx.fa
        self._mat = None
        self.metas = [idx.metas[i] for i in rows]

    @property
    def mat(self):
        if self._mat is None:
            if self.np is not None:
                self._mat = self.idx.mat[self.rows]
            else:
                self._mat = [self.idx.mat[i] for i in self.rows]
        return self._mat

    def vec(self, i):
        r = self.mat[i]
        return [float(x) for x in r] if self.np is not None else list(r)

    def search(self, queries, k):
        k = max(1, min(k, self.n))
        if self.np is not None:
            S = self.np.array(queries, dtype="float32") @ self.mat.T
            out = []
            for row in S:
                top = self.np.argpartition(-row, min(k, len(row) - 1))[:k]
                top = top[self.np.argsort(-row[top])]
                out.append([(float(row[i]), int(i)) for i in top])
            return out
        return [sorted(((vindex.dot(q, r), i) for i, r in enumerate(self.mat)), reverse=True)[:k] for q in queries]

    def knn(self, k, chunk=2048):
        res, kk = [], min(k + 1, self.n)
        for s in range(0, self.n, chunk):
            qs = [self.vec(i) for i in range(s, min(self.n, s + chunk))]
            for off, row in enumerate(self.search(qs, kk)):
                me = s + off
                res.append([(d, j) for d, j in row if j != me][:k])
        return res


def digest(obj):
    return hashlib.sha256(json.dumps(obj, sort_keys=True).encode()).hexdigest()
