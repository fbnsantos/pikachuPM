# -*- coding: utf-8 -*-
"""Vectores de um índice pkdino (vectors.f16 + ids.jsonl), só os das imagens candidatas. numpy quando existe; Python puro para conjuntos pequenos."""
import json
import math
import os
import struct

from al_geom import ActiveError, jsonl

PURE_MAX = 3000


def _np():
    try:
        import numpy
        return numpy
    except ImportError:
        return None


class Vectors:
    def __init__(self, d, keep, np="auto"):
        """keep(meta) → True para guardar o vector. As linhas que não passam nunca são usadas (nem como vizinhos)."""
        with open(os.path.join(d, "manifest.json"), encoding="utf-8") as f:
            m = json.load(f)
        if m.get("format") != "pkdino-index/1":
            raise ActiveError("formato de índice desconhecido: %s" % m.get("format"))
        self.dims, n = int(m["dims"]), int(m["count"])
        self.np = _np() if np == "auto" else np
        self.metas, rows, seen = [], [], set()
        total = 0
        for i, meta in enumerate(jsonl(os.path.join(d, "ids.jsonl"))):
            total += 1
            k = (meta.get("kind"), meta.get("sha256"), meta.get("ann_uid"))
            if k in seen or not keep(meta):
                continue
            seen.add(k)
            self.metas.append(meta)
            rows.append(i)
        if total != n:
            raise ActiveError("índice incoerente: %d linhas para %d vectores" % (total, n))
        self.ignored = n - len(rows)
        if self.np is None and len(rows) > PURE_MAX:
            raise ActiveError("sem numpy neste servidor só até %d vectores (instala a receita «dinov3»)" % PURE_MAX)
        size = 2 * self.dims
        with open(os.path.join(d, "vectors.f16"), "rb") as f:
            if self.np is not None:
                mm = self.np.memmap(f, dtype="<f2", mode="r", shape=(n, self.dims)) if n else self.np.zeros((0, self.dims))
                self.mat = self.np.array(mm[rows], dtype="float32") if rows else self.np.zeros((0, self.dims), dtype="float32")
            else:
                self.mat = []
                for i in rows:
                    f.seek(i * size)
                    self.mat.append(struct.unpack("<%de" % self.dims, f.read(size)))

    def sims(self, i, rows=None):
        """Semelhança (coseno: os vectores vêm normalizados) do vector i com os de `rows`."""
        if self.np is not None:
            return ((self.mat if rows is None else self.mat[rows]) @ self.mat[i]).tolist()
        v = self.mat[i]
        return [sum(a * b for a, b in zip(v, self.mat[j])) for j in (range(len(self.mat)) if rows is None else rows)]

    def knn(self, src, dst, k, chunk=1024):
        """Para cada linha de `src`, as k mais próximas de `dst` (sem ela própria) → [[(sim, linha)]]."""
        k = max(1, k)
        out = []
        if self.np is not None and dst:
            np, D = self.np, self.mat[dst]
            for s in range(0, len(src), chunk):
                S = self.mat[src[s:s + chunk]] @ D.T
                kk = min(k + 1, S.shape[1])
                top = np.argpartition(-S, kk - 1, axis=1)[:, :kk]
                for o, row in enumerate(top):
                    me = src[s + o]
                    c = sorted(((float(S[o, j]), dst[int(j)]) for j in row), key=lambda x: (-x[0], x[1]))
                    out.append([x for x in c if x[1] != me][:k])
            return out
        for i in src:
            c = sorted(((v, j) for v, j in zip(self.sims(i, dst), dst) if j != i), key=lambda x: (-x[0], x[1]))
            out.append(c[:k])
        return out


def robust_z(vals):
    """z robusto (mediana/MAD) de cada valor."""
    s = sorted(vals)
    med = s[len(s) // 2]
    mad = sorted(abs(v - med) for v in s)[len(s) // 2]
    mad = max(mad, 1e-6 * max(1.0, abs(med)), 1e-9)
    return [(v - med) / (1.4826 * mad) if math.isfinite(v) else 0.0 for v in vals]
