# -*- coding: utf-8 -*-
"""Exportação para dispositivos edge (cópia idêntica nos pacotes de treino; a conversão de cada modelo está em backend.py).

  entradas «pedido» (spec.json pktrain-export/1, items.jsonl com as imagens de calibração), «imagens» (só de treino), «modelo»
  saída: export.json, <variante>/{modelo, edge.json, edge_run.py, LEIA-ME.txt}, <variante>.zip (o mesmo, para levar para o dispositivo)

onnx = 32 bits · onnx-int8 = convoluções em 8 bits, com intervalos medidos em imagens de treino (nunca validação nem teste: a medida ficava viciada)
ncnn, ncnn-fp16 = só YOLO. Cada variante é comparada com o modelo original em algumas imagens; uma que falhe não impede as outras."""
import os
import shutil
import sys
import zipfile

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import backend as impl      # noqa: E402
import tr_core as core      # noqa: E402

FORMAT, EDGE = "pktrain-export/1", "pkedge-model"
VARIANTS = {"onnx": ("onnx", "fp32"), "onnx-int8": ("onnx", "int8"), "ncnn": ("ncnn", "fp32"), "ncnn-fp16": ("ncnn", "fp16")}
PARITY = 8          # imagens comparadas com o modelo original
README = """Modelo %(name)s %(version)s, variante %(variant)s (%(runtime)s, %(quant)s), %(imgsz)d px.

Raspberry Pi OS de 64 bits (Pi 4 ou 5):
  python3 -m venv env && . env/bin/activate
  pip install numpy pillow %(pip)s
  python3 edge_run.py imagem.jpg
  python3 edge_run.py imagem.jpg --bench 50

Usa edge_run.py como exemplo para integrar no teu programa: Model(pasta)(imagem PIL) devolve as detecções.
Licença do modelo: %(license)s
"""


def quantize_int8(src, dst, paths, load):
    """Só as convoluções: a descodificação das caixas e a atenção ficam em 32 bits, porque caixas (0–640) e confianças (0–1) no mesmo intervalo de 8 bits perdiam as confianças."""
    from onnxruntime.quantization import CalibrationDataReader, QuantFormat, QuantType, quantize_static
    from onnxruntime.quantization.shape_inference import quant_pre_process
    import onnxruntime as ort
    name = ort.InferenceSession(src, providers=["CPUExecutionProvider"]).get_inputs()[0].name

    class Reader(CalibrationDataReader):
        def __init__(self):
            self.it = iter(paths)

        def get_next(self):
            p = next(self.it, None)
            return None if p is None else {name: load(p)}
    tmp = src + ".pre.onnx"
    quant_pre_process(src, tmp, skip_symbolic_shape=True)
    try:
        quantize_static(tmp, dst, Reader(), quant_format=QuantFormat.QDQ, op_types_to_quantize=["Conv"], per_channel=True, activation_type=QuantType.QInt8, weight_type=QuantType.QInt8)
    finally:
        os.remove(tmp)


def loader(layout, size, how=None):
    def load(p):   # a mesma preparação que edge_run.py faz
        import numpy as np
        import edge_run
        q = edge_run.fit(core.open_image(p), size, how or ("letterbox" if layout == "yolo" else "stretch"))[0]
        return np.ascontiguousarray(np.asarray(q, dtype=np.float32).transpose(2, 0, 1)[None] / 255.0)
    return load


def parity(ref, got, conf):
    """Detecções do original (acima do limiar) que a variante também dá: mesma classe, IoU >= 0,5 → (comuns, original, variante, soma do IoU)."""
    A, B, m, s = [d for d in ref if d[2] >= conf], [d for d in got if d[2] >= conf], 0, 0.0
    free = set(range(len(B)))
    for a in sorted(A, key=lambda d: -d[2]):
        v, j = max(((core.iou(a[1], B[k][1]), -k) for k in free if B[k][0] == a[0]), default=(0, 0))
        if v >= 0.5:
            free.discard(-j)
            m, s = m + 1, s + v
    return m, len(A), len(B), s


def export(params, ctx):
    be = core.pick_backend(impl.Backend)
    spec, rows, sha = core.read_request(ctx, FORMAT, impl.FRAMEWORK, "items.jsonl")
    man, mdl, out = core.one_input(ctx, "imagens"), core.one_input(ctx, "modelo"), ctx.outputs[0]["path"]
    cl = core.load(os.path.join(mdl, "classes.json"))
    if [(c["index"], c["id"]) for c in cl] != [(c["index"], c["id"]) for c in spec["classes"]]:
        raise core.TrainError("o modelo não tem as classes do pedido")
    os.makedirs(out, exist_ok=True)
    imgs = [p for p in (os.path.join(man, "files", r["sha256"]) for r in rows) if os.path.isfile(p)]
    names, conf, size = [c["name"] for c in cl], float(spec.get("conf") or 0.25), spec["imgsz"]
    fn = be.predictor(mdl, size, names)
    ref = {p: fn(p) for p in imgs[:PARITY]}
    be.free()
    R, base = [], os.path.join(ctx.workdir, "base.onnx")
    for k, v in enumerate(spec["variants"]):
        d, (rt, q) = os.path.join(out, v), VARIANTS[v]
        r = {"id": v, "runtime": rt, "quantization": q}
        try:
            os.makedirs(d, exist_ok=True)
            if rt == "onnx":
                if not os.path.isfile(base):
                    be.export_onnx(mdl, base, size)
                f = "model.onnx"
                if q == "fp32":
                    shutil.copyfile(base, os.path.join(d, f))
                else:
                    if not imgs:
                        raise core.TrainError("a quantização precisa de imagens de calibração")
                    (be.quantize if hasattr(be, "quantize") else quantize_int8)(base, os.path.join(d, f), imgs, loader(be.layout, size, getattr(be, "fit", None)))
                    r["calibration_images"] = len(imgs)
            else:
                f = "model.ncnn.param"
                be.export_ncnn(mdl, d, size, q == "fp16")
            core.dump(os.path.join(d, "edge.json"), {"format": EDGE + ("/2" if getattr(be, "fit", None) else "/1"), "runtime": rt, "file": f, "quantization": q, "imgsz": size, "layout": be.layout, "classes": [{"id": c["id"], "name": c["name"]} for c in cl], "conf": conf, "iou": getattr(be, "iou", 0.7), **({"fit": be.fit} if getattr(be, "fit", None) else {}),
                                                     "model": spec["model"], "license": spec.get("license"), "export": spec["run"]})
            shutil.copyfile(os.path.join(core.HERE, "edge_run.py"), os.path.join(d, "edge_run.py"))
            with open(os.path.join(d, "LEIA-ME.txt"), "w", encoding="utf-8") as fh:
                fh.write(README % {"name": spec["model"]["id"], "version": spec["model"]["version"], "variant": v, "runtime": rt, "quant": q, "imgsz": size, "pip": "onnxruntime" if rt == "onnx" else "ncnn", "license": spec.get("license") or "por verificar"})
            try:   # não conseguir correr aqui (falta o motor) não invalida o ficheiro
                e = core.edge_model(d)
                t = [parity(ref[p], e(core.edge_image(p), 0.001)[0], conf) for p in ref]
                m, a, b, s = (sum(x[i] for x in t) for i in range(4))
                r["parity"] = {"images": len(t), "reference": a, "variant": b, "common": m, "iou": round(s / m, 4) if m else None}
            except ImportError as e:
                r["parity"], r["note"] = None, "não comparado com o original: %s" % str(e)[:200]
            fs = sorted(os.listdir(d))
            r["files"] = [{"name": x, "sha256": core.sha256(os.path.join(d, x)), "size": os.path.getsize(os.path.join(d, x))} for x in fs]
            r["size"] = sum(x["size"] for x in r["files"] if x["name"].startswith("model."))
            z = os.path.join(out, v + ".zip")
            with zipfile.ZipFile(z, "w", zipfile.ZIP_DEFLATED) as zf:
                for x in fs:
                    zf.write(os.path.join(d, x), "%s-%s/%s" % (spec["model"]["id"], v, x))
            r["zip"] = {"name": v + ".zip", "sha256": core.sha256(z), "size": os.path.getsize(z)}
            ctx.log("%s: %.1f MB%s" % (v, r["size"] / 1048576, ", %(common)d de %(reference)d detecções iguais às do original" % r["parity"] if r.get("parity") else ""))
        except Exception as e:   # noqa: BLE001  uma variante que não se consegue não perde as outras
            shutil.rmtree(d, ignore_errors=True)
            r = {"id": v, "runtime": rt, "quantization": q, "error": "%s: %s" % (type(e).__name__, str(e)[:300])}
            ctx.log("%s falhou: %s" % (v, r["error"]))
        R.append(r)
        ctx.progress(100.0 * (k + 1) / len(spec["variants"]), v)
    if all("error" in r for r in R):
        raise core.TrainError("nenhuma variante se conseguiu exportar: " + "; ".join("%s (%s)" % (r["id"], r["error"]) for r in R)[:900])
    core.dump(os.path.join(out, "export.json"), {"format": FORMAT, "run": spec["run"], "request_sha": sha, "variants": R, "package": core.code_version(ctx), "environment": core.environment(tuple(be.libs) + ("onnx", "onnxruntime", "ncnn", "pnnx"))})
    return {"variants": [r["id"] for r in R if "error" not in r], "failed": [r["id"] for r in R if "error" in r]}
