# -*- coding: utf-8 -*-
"""Índices vectoriais do pkdino: FAISS quando existe (faiss-cpu/gpu + numpy no ambiente do modelo), com alternativa exacta em numpy ou
Python puro (mais lenta: testes e servidores sem FAISS). Tudo corre nos servidores de processamento — nunca no PK.

Directório de uma versão de índice (imutável, enviado para o MinIO):
  manifest.json   formato, modelo/versão/parâmetros de embedding, tipo do índice, dims, contagem, execuções de origem
  vectors.f16     N×dims float16 (L2-normalizados; produto interno = coseno) — alimenta clustering/outliers e a pesquisa exacta
  ids.jsonl       uma linha por vector: {"id", "run", "sha256", "kind", "box"?, "ann_uid"?, "dataset_id"?, "class"?, "w"?, "h"?}
  index.faiss     índice FAISS (flat | hnsw | ivf), se o FAISS existia ao construir
Fragmentos de embeddings (saída de pkdino.embed): vectors-NNNNN.f16 + meta-NNNNN.jsonl + run.json.
"""
import json
import math
import os
import random
import struct

from dino_core import l2, unpack_f16, pack_f16

FORMAT = "pkdino-index/1"
INDEX_TYPES = ("auto", "flat", "hnsw", "ivf")
MAX_K = 500


class IndexError_(RuntimeError):
    pass


def _np():
    try:
        import numpy
        return numpy
    except ImportError:
        return None


def _faiss():
    try:
        import faiss
        return faiss
    except ImportError:
        return None


def dot(a, b):
    return sum(x * y for x, y in zip(a, b))


# ── leitura dos fragmentos ──
def read_run(d):
    """(run.json, [(vectores, metas)...] por fragmento) de um directório de embeddings."""
    with open(os.path.join(d, "run.json"), encoding="utf-8") as f:
        run = json.load(f)
    if run.get("format") != "pkdino-embed/1":
        raise IndexError_("%s: formato de embeddings desconhecido (%s)" % (d, run.get("format")))
    return run


def iter_run(d, run):
    dims = run["dims"]
    for sh in run.get("shards", []):
        with open(os.path.join(d, sh["vectors"]), "rb") as f:
            vecs = unpack_f16(f.read(), dims)
        metas = []
        with open(os.path.join(d, sh["meta"]), encoding="utf-8") as f:
            for line in f:
                if line.strip():
                    metas.append(json.loads(line))
        if len(vecs) != len(metas):
            raise IndexError_("%s: %d vectores para %d linhas de metadados" % (sh["vectors"], len(vecs), len(metas)))
        yield vecs, metas


def same_embedding_space(a, b):
    """Duas execuções só se juntam num índice se o espaço vectorial for o mesmo."""
    ka = (a["model"].get("id"), a["model"].get("version"), a["dims"], a["params"].get("pooling"), a["params"].get("size"), a["params"].get("norm"), a["params"].get("backend"))
    kb = (b["model"].get("id"), b["model"].get("version"), b["dims"], b["params"].get("pooling"), b["params"].get("size"), b["params"].get("norm"), b["params"].get("backend"))
    return ka == kb


def choose_type(n, want):
    if want and want != "auto":
        return want
    return "flat" if n <= 50000 else "hnsw" if n <= 3000000 else "ivf"


# ── construção ──
def build(out_dir, run_dirs, spec, log=print):
    """Junta execuções de embeddings num índice versionado. Devolve o manifesto."""
    os.makedirs(out_dir, exist_ok=True)
    runs, ref = [], None
    for d in run_dirs:
        r = read_run(d)
        if ref is None:
            ref = r
        elif not same_embedding_space(ref, r):
            raise IndexError_("execuções com espaços vectoriais diferentes (modelo/versão/dimensão/pooling/tamanho): não se misturam num índice")
        runs.append((d, r))
    if not runs:
        raise IndexError_("sem execuções de embeddings")
    dims = ref["dims"]
    kinds = set(spec.get("kinds") or [])
    seen, n = set(), 0
    srcs = []
    with open(os.path.join(out_dir, "vectors.f16"), "wb") as fv, open(os.path.join(out_dir, "ids.jsonl"), "w", encoding="utf-8") as fi:
        for d, r in runs:
            cnt = 0
            for vecs, metas in iter_run(d, r):
                for v, m in zip(vecs, metas):
                    if kinds and m.get("kind") not in kinds:
                        continue
                    key = (r["run"], m.get("id"))
                    if key in seen:
                        continue
                    seen.add(key)
                    fv.write(pack_f16(l2(v)))
                    m = dict(m, run=r["run"])
                    m.setdefault("id", "%s:%d" % (r["run"], cnt))
                    fi.write(json.dumps(m, ensure_ascii=False, sort_keys=True) + "\n")
                    cnt += 1
                    n += 1
            srcs.append({"run": r["run"], "count": cnt, "model": r["model"], "params": r["params"]})
    if n == 0:
        raise IndexError_("nenhum vector no índice (filtros demasiado restritivos?)")
    typ = choose_type(n, spec.get("type"))
    manifest = {"format": FORMAT, "index_uuid": spec.get("index_uuid"), "version": spec.get("version"), "type": typ, "metric": "ip", "dims": dims, "count": n,
                "model": ref["model"], "params": ref["params"], "runs": srcs, "faiss": False, "kinds": sorted(kinds) or None}
    fa, np = _faiss(), _np()
    if fa is not None and np is not None:
        mat = load_matrix(out_dir, dims, n)
        idx = make_faiss(fa, np, typ, dims, mat, spec)
        fa.write_index(idx, os.path.join(out_dir, "index.faiss"))
        manifest["faiss"] = True
        manifest["faiss_version"] = getattr(fa, "__version__", None)
    else:
        log("aviso: FAISS/numpy não instalados — o índice usa pesquisa exacta (vectors.f16); instala faiss-cpu para índices grandes")
        manifest["type"] = "flat"
    with open(os.path.join(out_dir, "manifest.json"), "w", encoding="utf-8") as f:
        json.dump(manifest, f, ensure_ascii=False, indent=1, sort_keys=True)
    return manifest


def load_matrix(d, dims, n):
    np = _np()
    with open(os.path.join(d, "vectors.f16"), "rb") as f:
        buf = f.read()
    if np is not None:
        return np.frombuffer(buf, dtype="<f2", count=n * dims).reshape(n, dims).astype("float32")
    return unpack_f16(buf, dims)


def make_faiss(fa, np, typ, dims, mat, spec):
    mat = np.ascontiguousarray(mat, dtype="float32")
    n = mat.shape[0]
    if typ == "flat":
        idx = fa.IndexFlatIP(dims)
    elif typ == "hnsw":
        idx = fa.IndexHNSWFlat(dims, int(spec.get("hnsw_m") or 32), fa.METRIC_INNER_PRODUCT)
        idx.hnsw.efConstruction = int(spec.get("ef_construction") or 200)
    elif typ == "ivf":
        nlist = int(spec.get("nlist") or max(16, min(65536, int(4 * math.sqrt(n)))))
        q = fa.IndexFlatIP(dims)
        idx = fa.IndexIVFFlat(q, dims, nlist, fa.METRIC_INNER_PRODUCT)
        sample = mat[np.random.RandomState(0).choice(n, min(n, max(nlist * 40, 50000)), replace=False)] if n > nlist * 40 else mat
        idx.train(sample)
        idx.nprobe = int(spec.get("nprobe") or 16)
    else:
        raise IndexError_("tipo de índice desconhecido: %s" % typ)
    idx.add(mat)
    return idx


# ── abertura e pesquisa ──
class Index:
    def __init__(self, d):
        self.dir = d
        with open(os.path.join(d, "manifest.json"), encoding="utf-8") as f:
            self.m = json.load(f)
        if self.m.get("format") != FORMAT:
            raise IndexError_("formato de índice desconhecido: %s" % self.m.get("format"))
        self.dims, self.n = self.m["dims"], self.m["count"]
        self.metas = []
        with open(os.path.join(d, "ids.jsonl"), encoding="utf-8") as f:
            for line in f:
                if line.strip():
                    self.metas.append(json.loads(line))
        if len(self.metas) != self.n:
            raise IndexError_("índice incoerente: %d linhas para %d vectores" % (len(self.metas), self.n))
        self.np, self.fa = _np(), _faiss()
        self._mat = None
        self.faiss_index = None
        fp = os.path.join(d, "index.faiss")
        if self.m.get("faiss") and os.path.isfile(fp) and self.fa is not None and self.np is not None:
            self.faiss_index = self.fa.read_index(fp)
        self.by_id = {m["id"]: i for i, m in enumerate(self.metas)}
        self.engine = "faiss-" + self.m["type"] if self.faiss_index is not None else ("numpy" if self.np is not None else "python")

    @property
    def mat(self):
        if self._mat is None:
            self._mat = load_matrix(self.dir, self.dims, self.n)
        return self._mat

    def vec(self, i):
        r = self.mat[i]
        return [float(x) for x in r] if self.np is not None else list(r)

    def search(self, queries, k):
        """queries: lista de vectores → [[(sim, i)...]] por consulta (decrescente)."""
        k = max(1, min(k, self.n, MAX_K * 20))
        if self.faiss_index is not None:
            Q = self.np.ascontiguousarray(self.np.array(queries, dtype="float32"))
            D, I = self.faiss_index.search(Q, k)
            return [[(float(d), int(i)) for d, i in zip(dr, ir) if i >= 0] for dr, ir in zip(D, I)]
        if self.np is not None:
            S = self.np.array(queries, dtype="float32") @ self.mat.T
            out = []
            for row in S:
                top = self.np.argpartition(-row, min(k, len(row) - 1))[:k]
                top = top[self.np.argsort(-row[top])]
                out.append([(float(row[i]), int(i)) for i in top])
            return out
        mat = self.mat
        out = []
        for q in queries:
            sc = sorted(((dot(q, r), i) for i, r in enumerate(mat)), reverse=True)[:k]
            out.append(sc)
        return out

    def knn_all(self, k, chunk=2048):
        """Para cada vector, os k vizinhos mais próximos EXCLUINDO ele próprio → [[(sim, i)]]."""
        res = []
        kk = min(k + 1, self.n)
        for s in range(0, self.n, chunk):
            qs = [self.vec(i) for i in range(s, min(self.n, s + chunk))]
            for off, row in enumerate(self.search(qs, kk)):
                me = s + off
                res.append([(d, j) for d, j in row if j != me][:k])
        return res


def public(i, m, sim=None):
    o = {k: m[k] for k in ("id", "run", "sha256", "kind", "box", "ann_uid", "dataset_id", "class", "w", "h") if k in m}
    o["i"] = i
    if sim is not None:
        o["score"] = round(sim, 5)
    return o


# ── operações ──
def query_vectors(idx, queries, embed_fn=None, allowed=None):
    """Cada consulta: {"ref"} (vector já indexado) | {"sha256","box"?,"ann_uid"?} (procura no índice; senão calcula com o modelo)."""
    out = []
    for q in queries:
        i = None
        if q.get("ref") in idx.by_id:
            i = idx.by_id[q["ref"]]
        else:
            for j, m in enumerate(idx.metas):
                if m.get("sha256") == q.get("sha256") and (q.get("ann_uid") is None or m.get("ann_uid") == q.get("ann_uid")) \
                        and (q.get("ann_uid") is not None or _same_box(m.get("box"), q.get("box"))) and (q.get("kind") in (None, m.get("kind"))):
                    i = j
                    break
        if i is not None:
            if allowed is not None and idx.metas[i].get("run") not in allowed:
                raise IndexError_("sem acesso à origem da consulta")
            out.append((idx.vec(i), i))
        else:
            if embed_fn is None:
                raise IndexError_("consulta fora do índice e sem modelo para a calcular")
            out.append((embed_fn(q), None))
    return out


def _same_box(a, b):
    if not a and not b:
        return True
    return bool(a and b and all(abs(x - y) < 1.0 for x, y in zip(a, b)))


def op_search(idx, p, embed_fn=None):
    k = max(1, min(int(p.get("k") or 20), MAX_K))
    allowed = set(p["allowed_runs"]) if p.get("allowed_runs") is not None else None
    qs = query_vectors(idx, p.get("queries") or [], embed_fn, allowed)
    kinds, dss, ncls = set(p.get("kinds") or []), set(p.get("datasets") or []), set(p.get("exclude_datasets") or [])
    classes = set(p.get("classes") or [])
    min_sim = float(p.get("min_sim") or -1)
    over = k * 4 + 20
    results = []
    for (v, own), q in zip(qs, p["queries"]):
        hits, fetch = [], over
        while True:
            row = idx.search([v], min(fetch, idx.n))[0]
            hits = []
            for sim, j in row:
                m = idx.metas[j]
                if j == own and p.get("exclude_self", True):
                    continue
                if p.get("exclude_same_image", True) and q.get("sha256") and m.get("sha256") == q["sha256"]:
                    continue
                if (allowed is not None and m.get("run") not in allowed) or (kinds and m.get("kind") not in kinds) or (dss and m.get("dataset_id") not in dss) \
                        or (m.get("dataset_id") in ncls) or (classes and m.get("class") not in classes) or sim < min_sim:
                    continue
                hits.append(public(j, m, sim))
                if len(hits) >= k:
                    break
            if len(hits) >= k or fetch >= idx.n:
                break
            fetch *= 4       # os filtros comeram os vizinhos: procura mais fundo
        results.append({"query": q, "hits": hits})
    return {"results": results}


def op_duplicates(idx, p):
    thr = float(p.get("threshold") or 0.95)
    k = max(2, min(int(p.get("k") or 16), 100))
    allowed = set(p["allowed_runs"]) if p.get("allowed_runs") is not None else None
    kinds = set(p.get("kinds") or [])
    cross = bool(p.get("cross_dataset_only"))
    parent = list(range(idx.n))

    def find(x):
        while parent[x] != x:
            parent[x] = parent[parent[x]]
            x = parent[x]
        return x
    pairs = {}
    for i, row in enumerate(idx.knn_all(k)):
        mi = idx.metas[i]
        if (kinds and mi.get("kind") not in kinds) or (allowed is not None and mi.get("run") not in allowed):
            continue
        for sim, j in row:
            if sim < thr:
                break
            mj = idx.metas[j]
            if (kinds and mj.get("kind") not in kinds) or (allowed is not None and mj.get("run") not in allowed):
                continue
            if mi.get("sha256") == mj.get("sha256") and mi.get("kind") == mj.get("kind") == "image":
                continue          # a mesma imagem em dois datasets não é «quase duplicada»: é a mesma
            if mi.get("kind") != "image" and mi.get("sha256") == mj.get("sha256") and not p.get("same_image_objects"):
                continue          # objectos da mesma imagem só se comparam a pedido
            if cross and mi.get("dataset_id") == mj.get("dataset_id"):
                continue
            pairs[(min(i, j), max(i, j))] = max(sim, pairs.get((min(i, j), max(i, j)), -1))
            parent[find(i)] = find(j)
    groups = {}
    for (a, b), s in pairs.items():
        groups.setdefault(find(a), set()).update((a, b))
    out = []
    for members in groups.values():
        ms = sorted(members)
        sims = {i: 0.0 for i in ms}
        for (a, b), s in pairs.items():
            if a in sims and b in sims:
                sims[a] += s
                sims[b] += s
        rep = max(ms, key=lambda i: sims[i])
        out.append({"size": len(ms), "rep": rep, "members": [public(i, idx.metas[i], (pairs.get((min(i, rep), max(i, rep))) if i != rep else 1.0)) for i in sorted(ms, key=lambda i: -sims[i])]})
    out.sort(key=lambda g: -g["size"])
    return {"threshold": thr, "groups": out[:int(p.get("max_groups") or 500)], "total_groups": len(out), "items_in_groups": sum(g["size"] for g in out)}


def kmeans(idx, k, iters=25, seed=0):
    """Atribuições + centróides (esféricos: vectores e centróides normalizados)."""
    np, fa = idx.np, idx.fa
    n = idx.n
    if np is not None and fa is not None:
        km = fa.Kmeans(idx.dims, k, niter=iters, spherical=True, seed=seed, verbose=False)
        km.train(np.ascontiguousarray(idx.mat))
        _, a = km.index.search(np.ascontiguousarray(idx.mat), 1)
        return [int(x) for x in a[:, 0]], [list(map(float, c)) for c in km.centroids]
    rnd = random.Random(seed)
    vecs = [idx.vec(i) for i in range(n)] if np is None else None
    if np is not None:
        M = idx.mat
        cent = [M[rnd.randrange(n)].copy()]
        for _ in range(1, k):                                     # k-means++ (coseno)
            d = 1.0 - np.max(M @ np.array(cent).T, axis=1)
            d = np.clip(d, 0, None) ** 2
            cent.append(M[np.searchsorted(np.cumsum(d), rnd.random() * d.sum()) % n].copy())
        C = np.array(cent)
        for _ in range(iters):
            a = np.argmax(M @ C.T, axis=1)
            for c in range(k):
                sel = M[a == c]
                if len(sel):
                    v = sel.sum(axis=0)
                    C[c] = v / (np.linalg.norm(v) or 1.0)
        a = np.argmax(M @ C.T, axis=1)
        return [int(x) for x in a], [list(map(float, c)) for c in C]
    cent = [list(vecs[rnd.randrange(n)])]
    while len(cent) < k:
        d = [max(0.0, 1.0 - max(dot(v, c) for c in cent)) ** 2 for v in vecs]
        t, acc = rnd.random() * (sum(d) or 1.0), 0.0
        pick = n - 1
        for i, x in enumerate(d):
            acc += x
            if acc >= t:
                pick = i
                break
        cent.append(list(vecs[pick]))
    a = [0] * n
    for _ in range(iters):
        changed = False
        for i, v in enumerate(vecs):
            b = max(range(k), key=lambda c: dot(v, cent[c]))
            if b != a[i]:
                a[i], changed = b, True
        for c in range(k):
            mem = [vecs[i] for i in range(n) if a[i] == c]
            if mem:
                cent[c] = l2([sum(col) for col in zip(*mem)])
        if not changed:
            break
    return a, cent


def op_cluster(idx, p):
    allowed = p.get("allowed_runs")
    if allowed is not None and set(m.get("run") for m in idx.metas) - set(allowed):
        raise IndexError_("sem acesso a todas as origens deste índice: o clustering usa todos os vectores")
    k = int(p.get("k") or max(2, min(100, int(math.sqrt(idx.n / 2.0)) or 2)))
    k = max(1, min(k, idx.n))
    assign, cent = kmeans(idx, k, seed=int(p.get("seed") or 0))
    clusters = []
    for c in range(len(cent)):
        mem = [i for i, a in enumerate(assign) if a == c]
        if not mem:
            continue
        sims = sorted(((dot(idx.vec(i), cent[c]), i) for i in mem), reverse=True)
        clusters.append({"cluster": c, "size": len(mem), "cohesion": round(sum(s for s, _ in sims) / len(sims), 5),
                         "representatives": [public(i, idx.metas[i], s) for s, i in sims[:int(p.get("reps") or 6)]],
                         "members": [i for _, i in sims] if len(mem) <= int(p.get("max_members") or 2000) else None})
    clusters.sort(key=lambda c: -c["size"])
    return {"k": len(clusters), "clusters": clusters, "assignment_file": None, "assign": assign}


def op_outliers(idx, p):
    allowed = p.get("allowed_runs")
    if allowed is not None and set(m.get("run") for m in idx.metas) - set(allowed):
        raise IndexError_("sem acesso a todas as origens deste índice")
    k = max(1, min(int(p.get("k") or 10), max(1, idx.n - 1)))
    kinds = set(p.get("kinds") or [])
    scores = []
    for i, row in enumerate(idx.knn_all(k)):
        if kinds and idx.metas[i].get("kind") not in kinds:
            continue
        if row:
            scores.append((1.0 - sum(s for s, _ in row) / len(row), i))
    if not scores:
        return {"outliers": [], "threshold": None, "scored": 0}
    vals = sorted(s for s, _ in scores)
    med = vals[len(vals) // 2]
    mad = sorted(abs(s - med) for s in vals)[len(vals) // 2] or 1e-9
    z = float(p.get("z") or 3.5)
    thr = med + z * 1.4826 * mad
    top = sorted([(s, i) for s, i in scores if s > thr], reverse=True)[:int(p.get("max_items") or 500)]
    return {"scored": len(scores), "median_distance": round(med, 5), "threshold": round(thr, 5), "z": z, "k": k,
            "outliers": [dict(public(i, idx.metas[i], 1 - s), distance=round(s, 5), z=round((s - med) / (1.4826 * mad), 2)) for s, i in top]}


OPS = {"search": op_search, "duplicates": op_duplicates, "cluster": op_cluster, "outliers": op_outliers}
