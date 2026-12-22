#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Corre um detector exportado pelo PK num computador pequeno (Raspberry Pi 4/5, outros ARM64) ou num PC, sem PyTorch.

    python3 edge_run.py imagem.jpg [--conf 0.4] [--threads 4]      detecções em JSON
    python3 edge_run.py imagem.jpg --bench 50                       tempo por imagem

Precisa de numpy, Pillow e do motor do modelo: onnxruntime (modelos .onnx) ou ncnn (modelos .ncnn). O ficheiro edge.json, na mesma pasta, diz como preparar a imagem e ler a saída.
Cópia idêntica nos pacotes pkedge, pkyolo, pkrtdetr, pklibre e pkh2detr: o que se mede no PK é o que corre no dispositivo."""
import json
import os
import sys
import time

FORMATS = ("pkedge-model/1", "pkedge-model/2")   # 2: traz «fit» (como a imagem encaixa na entrada); as versões anteriores deste ficheiro recusam-no
MAX_DETS = 300


def fit(im, s, how):
    """A imagem em s×s: «letterbox» (sem deformar, margens dos dois lados), «topleft» (sem deformar, margens à direita e em baixo) ou «stretch» → (imagem, escala x, escala y, margem x, margem y)."""
    from PIL import Image
    if how == "stretch":
        return im.resize((s, s), Image.BILINEAR), s / im.width, s / im.height, 0, 0
    if how not in ("letterbox", "topleft"):
        raise ValueError("encaixe da imagem desconhecido: %s" % how)
    o, r, x, y = letterbox(im, s, how == "letterbox")
    return o, r, r, x, y


def letterbox(im, s, center=True):
    """Cabe em s×s sem deformar, com margens cinzentas → (imagem, escala, margem x, margem y)."""
    from PIL import Image
    w, h = im.size
    r = min(s / w, s / h)
    nw, nh = max(1, round(w * r)), max(1, round(h * r))
    x, y = ((s - nw) // 2, (s - nh) // 2) if center else (0, 0)
    o = Image.new("RGB", (s, s), (114, 114, 114))
    o.paste(im.resize((nw, nh), Image.BILINEAR), (x, y))
    return o, r, x, y


def nms(boxes, scores, cls, iou):
    """Índices que ficam, por confiança; só se compara dentro da mesma classe."""
    import numpy as np
    keep, order = [], np.argsort(-scores, kind="stable")
    area = np.maximum(0, boxes[:, 2] - boxes[:, 0]) * np.maximum(0, boxes[:, 3] - boxes[:, 1])
    while order.size and len(keep) < MAX_DETS:
        i, rest = order[0], order[1:]
        keep.append(int(i))
        w = np.maximum(0, np.minimum(boxes[i, 2], boxes[rest, 2]) - np.maximum(boxes[i, 0], boxes[rest, 0]))
        h = np.maximum(0, np.minimum(boxes[i, 3], boxes[rest, 3]) - np.maximum(boxes[i, 1], boxes[rest, 1]))
        inter = w * h
        order = rest[(cls[rest] != cls[i]) | (inter <= iou * np.maximum(1e-9, area[i] + area[rest] - inter))]
    return keep


def read_yolo(o, nc, conf, iou):
    """(1, 4+nc, N) com caixas centro/dimensão, ou (1, M, 6) já sem repetidas → (caixas, confianças, classes) em píxeis da entrada."""
    import numpy as np
    o = np.asarray(o, dtype=np.float32)
    o = o[0] if o.ndim == 3 else o
    if o.shape[1] == 6 and o.shape[0] != 4 + nc:
        o = o[o[:, 4] >= conf][:MAX_DETS]
        return o[:, :4], o[:, 4], o[:, 5].astype(int)
    if o.shape[0] != 4 + nc:
        raise ValueError("saída do modelo com forma inesperada: %s" % (o.shape,))
    cls = o[4:].argmax(0)
    sc = o[4:].max(0)
    k = sc >= conf
    b, sc, cls = o[:4, k].T, sc[k], cls[k]
    b = np.concatenate([b[:, :2] - b[:, 2:] / 2, b[:, :2] + b[:, 2:] / 2], 1)
    k = nms(b, sc, cls, iou)
    return b[k], sc[k], cls[k]


def read_rtdetr(logits, boxes, conf):
    """logits (1, Q, C) e caixas (1, Q, 4) centro/dimensão de 0 a 1 → (caixas 0–1, confianças, classes)."""
    import numpy as np
    p = 1 / (1 + np.exp(-np.clip(np.asarray(logits[0], dtype=np.float32), -60, 60)))
    n, f = p.shape[1], p.reshape(-1)
    k = np.argsort(-f, kind="stable")[:MAX_DETS]
    k = k[f[k] >= conf]
    b = np.asarray(boxes[0], dtype=np.float32)[k // n]
    return np.concatenate([b[:, :2] - b[:, 2:] / 2, b[:, :2] + b[:, 2:] / 2], 1), f[k], k % n


class Model:
    def __init__(self, d, threads=0):
        with open(os.path.join(d, "edge.json"), encoding="utf-8") as f:
            self.info = json.load(f)
        if self.info.get("format") not in FORMATS:
            raise ValueError("edge.json noutro formato: %s" % self.info.get("format"))
        self.nc, self.size, self.threads = len(self.info["classes"]), self.info["imgsz"], threads or os.cpu_count() or 1
        p = os.path.join(d, self.info["file"])
        if self.info["runtime"] == "onnx":
            import onnxruntime as ort
            o = ort.SessionOptions()
            o.intra_op_num_threads = self.threads
            self.s = ort.InferenceSession(p, o, providers=["CPUExecutionProvider"])
            self.engine, n = "onnxruntime " + ort.__version__, self.s.get_inputs()[0].name
            self.fn = lambda x: self.s.run(None, {n: x})
        elif self.info["runtime"] == "ncnn":
            import ncnn
            self.s = ncnn.Net()
            self.s.opt.num_threads = self.threads
            if self.s.load_param(p) or self.s.load_model(p[:-6] + ".bin"):
                raise ValueError("o ncnn não conseguiu abrir o modelo")
            self.engine = "ncnn " + str(getattr(ncnn, "__version__", ""))
            self.fn = self._ncnn
        else:
            raise ValueError("motor desconhecido: %s" % self.info["runtime"])

    def _ncnn(self, x):
        import ncnn
        import numpy as np
        ex = self.s.create_extractor()
        ex.input(self.s.input_names()[0], ncnn.Mat(np.ascontiguousarray(x[0])))
        return [np.array(ex.extract(n)[1])[None] for n in sorted(self.s.output_names())]

    def __call__(self, im, conf=None):
        """im: PIL RGB → ([(índice da classe, [x1, y1, x2, y2], confiança)], {pre, infer, post} em ms). Píxeis da imagem dada."""
        import numpy as np
        conf = self.info.get("conf") or 0.25 if conf is None else conf
        w, h = im.size
        t0 = time.perf_counter()
        q, rx, ry, px, py = fit(im, self.size, self.info.get("fit") or ("letterbox" if self.info["layout"] == "yolo" else "stretch"))
        x = np.ascontiguousarray(np.asarray(q, dtype=np.float32).transpose(2, 0, 1)[None] / 255.0)
        t1 = time.perf_counter()
        o = self.fn(x)
        t2 = time.perf_counter()
        if self.info["layout"] == "yolo":
            b, s, c = read_yolo(o[0], self.nc, conf, self.info.get("iou") or 0.7)
            b = (b - np.array([px, py, px, py], dtype=np.float32)) / np.array([rx, ry, rx, ry], dtype=np.float32)
        else:
            b, s, c = read_rtdetr(o[0], o[1], conf)
            b = b * np.array([w, h, w, h], dtype=np.float32)
        b = np.clip(b, 0, [w, h, w, h])
        d = [(int(i), [round(float(v), 2) for v in k], float(p)) for i, k, p in zip(c, b, s)]
        t3 = time.perf_counter()
        return d, {"pre": 1000 * (t1 - t0), "infer": 1000 * (t2 - t1), "post": 1000 * (t3 - t2)}


def main():
    import argparse
    from PIL import Image
    a = argparse.ArgumentParser(description="Detecção com um modelo exportado pelo PK")
    a.add_argument("image")
    a.add_argument("--conf", type=float)
    a.add_argument("--threads", type=int, default=0)
    a.add_argument("--bench", type=int, default=0, help="repetir N vezes e mostrar os tempos")
    a = a.parse_args()
    m = Model(os.path.dirname(os.path.abspath(__file__)), a.threads)
    im = Image.open(a.image).convert("RGB")
    d, _ = m(im, a.conf)
    out = {"model": m.info.get("model"), "detections": [{"class": m.info["classes"][i]["name"], "box": b, "score": round(s, 4)} for i, b, s in d]}
    if a.bench > 0:
        T = [m(im, a.conf)[1] for _ in range(a.bench)]
        tot = sorted(sum(t.values()) for t in T)
        out["bench"] = {"engine": m.engine, "threads": m.threads, "runs": a.bench, "median_ms": round(tot[len(tot) // 2], 1), "infer_ms": round(sorted(t["infer"] for t in T)[len(T) // 2], 1)}
    json.dump(out, sys.stdout, ensure_ascii=False, indent=1)
    print()


if __name__ == "__main__":
    main()
