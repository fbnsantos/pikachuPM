# -*- coding: utf-8 -*-
"""Detectores de código aberto Apache-2.0 (ver LICENSE_NOTICE.md), treinados com o ciclo de loop.py:
  RT-DETR, RT-DETRv2 e LW-DETR   pela biblioteca transformers
  EfficientDet-Lite              pela biblioteca effdet
O modelo base diz qual é: config.json com model_type, ou o ficheiro tf_efficientdet_lite*.pth original."""
import json
import os
import re

import tr_core as core
from loop import LoopBackend, Norm, augment, ema_decay, old_jit  # noqa: F401

FRAMEWORK = "rtdetr"
os.environ.update(HF_HUB_OFFLINE="1", TRANSFORMERS_OFFLINE="1", HF_HUB_DISABLE_TELEMETRY="1",   # os pesos vêm do MinIO, nunca do hub
                  USE_HUB_KERNELS="0")   # transformers >= 5.27 liga-os por omissão: ao treinar descarrega código do hub e, offline, falha


class Hf:
    """RT-DETR, RT-DETRv2 e LW-DETR."""
    RATE = {"": (1e-4, 0.1), "lw_detr": (1e-4, 1.0)}

    def load(self, be, d, names, imgsz):
        try:
            import scipy  # noqa: F401  (a associação húngara da função de perda precisa dele)
            from transformers import CONFIG_MAPPING, AutoImageProcessor, AutoModelForObjectDetection
        except ImportError as e:
            raise core.TrainError("ambiente por preparar (%s): instala a receita «rtdetr» em Installations" % e)
        kw = {"id2label": dict(enumerate(names)), "label2id": {n: i for i, n in enumerate(names)}, "ignore_mismatched_sizes": True} if names else {}
        k = str(core.load(os.path.join(d, "config.json")).get("model_type"))
        if not k.startswith("rt_detr") and k != "lw_detr":
            raise core.TrainError("o modelo base é «%s»: este pacote treina RT-DETR, LW-DETR e EfficientDet-Lite" % k)
        if k == "lw_detr" and k not in CONFIG_MAPPING:
            raise core.TrainError("o LW-DETR precisa do transformers 5: instala a receita «lwdetr» em Installations")
        if names and k.startswith("rt_detr"):
            kw["initializer_bias_prior_prob"] = 0.01   # como no original; o transformers usaria 1/(classes+1), e com poucas classes tudo começava por ser um objecto
        m = AutoModelForObjectDetection.from_pretrained(d, local_files_only=True, **kw)
        return m, AutoImageProcessor.from_pretrained(d, local_files_only=True)

    def loss(self, model, x, y):
        o = model(pixel_values=x, labels=y)
        return o.loss, o.loss_dict or {}, o

    def save(self, model, proc, d):
        model.save_pretrained(d, safe_serialization=True)
        proc.save_pretrained(d)

    def infer(self, be, model, proc, ims, imgsz, dev):
        x = proc(images=ims, return_tensors="pt", size={"height": imgsz, "width": imgsz})["pixel_values"].to(dev)
        with be.torch.inference_mode():
            o = model(pixel_values=x)
        rs = proc.post_process_object_detection(o, threshold=0.001, target_sizes=[(i.height, i.width) for i in ims])
        return [[(int(l), b, float(s)) for s, l, b in zip(r["scores"].tolist(), r["labels"].tolist(), r["boxes"].tolist())] for r in rs]

    def labels(self, model):
        return {int(k): v for k, v in model.config.id2label.items()}

    def onnx(self, be, model, proc, path, imgsz):
        t = be.torch
        mean, std = (proc.image_mean, proc.image_std) if getattr(proc, "do_normalize", False) else ((0, 0, 0), (1, 1, 1))

        class Net(t.nn.Module):
            def __init__(self):
                super().__init__()
                self.m = model.eval()
                self.register_buffer("mean", t.tensor(mean, dtype=t.float32).view(1, 3, 1, 1))
                self.register_buffer("std", t.tensor(std, dtype=t.float32).view(1, 3, 1, 1))

            def forward(self, images):
                o = self.m(pixel_values=(images - self.mean) / self.std)
                return o.logits, o.pred_boxes
        be._onnx(Net(), path, imgsz)


class Eff:
    """EfficientDet-Lite. Ficheiros de um modelo treinado: config.json {model_type, arch, imgsz, names} e model.safetensors."""
    RATE = {"": (2e-3, 1.0)}

    def load(self, be, d, names, imgsz):
        old_jit(be.torch)
        try:
            from effdet import EfficientDet, get_efficientdet_config
            from safetensors.torch import load_file
        except ImportError as e:
            raise core.TrainError("ambiente por preparar (%s): instala a receita «effdet» em Installations" % e)
        if imgsz < 192:   # abaixo disto não há caixas candidatas que cheguem para o effdet
            raise core.TrainError("o EfficientDet-Lite precisa de imagens com pelo menos 192 píxeis")
        t, c = be.torch, _config(d)
        if c:
            arch, known, sd = c["arch"], c["names"], load_file(os.path.join(d, "model.safetensors"))
        else:
            f = _lite(d)
            arch, known, sd = re.match(r"tf_efficientdet_lite\d", f).group(0), None, _legacy(t, os.path.join(d, f))
        cfg = get_efficientdet_config(arch)
        cfg.image_size = (imgsz, imgsz)
        if known:
            cfg.num_classes = len(known)
        m = EfficientDet(cfg, pretrained_backbone=False)
        m.load_state_dict(sd)
        if names:
            known = list(names)
            m.reset_head(num_classes=len(known))
        m.pk_arch, m.pk_names, m.pk_imgsz = arch, known or [], imgsz
        return m, Norm(cfg.mean, cfg.std)

    def loss(self, model, x, y):
        from effdet import DetBenchTrain
        import torch as t
        b = model.__dict__.get("pk_bench")
        if b is None:   # fora dos módulos do modelo, para não entrar nos pesos nem na EMA
            b = model.__dict__["pk_bench"] = DetBenchTrain(model).to(x.device)
        s, n = model.pk_imgsz, max(1, max(len(q["class_labels"]) for q in y))
        bb, cl = x.new_zeros((len(y), n, 4), dtype=t.float32), x.new_full((len(y), n), -1, dtype=t.float32)
        for i, q in enumerate(y):   # caixas y1, x1, y2, x2 em píxeis da entrada; classes a partir de 1; -1 = sem objecto
            k = len(q["class_labels"])
            c, e = q["boxes"][:, [1, 0]], q["boxes"][:, [3, 2]] / 2
            bb[i, :k], cl[i, :k] = s * t.cat([c - e, c + e], 1), q["class_labels"].float() + 1
        o = b(x, {"bbox": bb, "cls": cl})
        return o["loss"], {"loss_class": o["class_loss"], "loss_bbox": o["box_loss"]}, o

    def save(self, model, proc, d):
        from safetensors.torch import save_file
        save_file({k: v.contiguous().cpu().clone() for k, v in model.state_dict().items()}, os.path.join(d, "model.safetensors"))
        with open(os.path.join(d, "config.json"), "w", encoding="utf-8") as f:
            json.dump({"model_type": "efficientdet_lite", "arch": model.pk_arch, "imgsz": model.pk_imgsz, "names": model.pk_names}, f, ensure_ascii=False)

    def infer(self, be, model, proc, ims, imgsz, dev):
        from effdet import DetBenchPredict
        b = model.__dict__.get("pk_predict")
        if b is None:
            b = model.__dict__["pk_predict"] = DetBenchPredict(model).to(dev).eval()
        with be.torch.inference_mode():
            r = b(proc(images=ims, size={"height": imgsz, "width": imgsz})["pixel_values"].to(dev)).float().cpu().tolist()
        o = []
        for im, ds in zip(ims, r):
            w, h = im.width / imgsz, im.height / imgsz
            o.append([(int(c) - 1, q, float(s)) for x1, y1, x2, y2, s, c in ds if s >= 0.001 and c >= 1 for q in [core.clip_box([x1 * w, y1 * h, x2 * w, y2 * h], im.width, im.height)] if q])
        return o

    def labels(self, model):
        return dict(enumerate(model.pk_names))

    def onnx(self, be, model, proc, path, imgsz):
        t = be.torch
        from effdet.anchors import Anchors
        an = Anchors.from_config(model.config).boxes.float()   # y1, x1, y2, x2 em píxeis da entrada
        be.layout, be.fit, be.iou, nc = "yolo", "stretch", 0.5, model.config.num_classes   # 0,5: a NMS do effdet

        class Net(t.nn.Module):
            """Imagens 0–1 → (1, 4+classes, N): centro e dimensão em píxeis, e probabilidades; a repetição de caixas resolve-se em edge_run.py."""
            def __init__(self):
                super().__init__()
                self.m = model.eval()
                self.register_buffer("mean", t.tensor(proc.mean, dtype=t.float32).view(1, 3, 1, 1))
                self.register_buffer("std", t.tensor(proc.std, dtype=t.float32).view(1, 3, 1, 1))
                self.register_buffer("c", ((an[:, :2] + an[:, 2:]) / 2)[None])
                self.register_buffer("s", (an[:, 2:] - an[:, :2])[None])

            def forward(self, images):
                cl, bx = self.m((images - self.mean) / self.std)
                flat = lambda x, k: t.cat([q.permute(0, 2, 3, 1).reshape(1, -1, k) for q in x], 1)
                p, r = flat(cl, nc).sigmoid(), flat(bx, 4)
                c, s = r[..., :2] * self.s + self.c, r[..., 2:].exp() * self.s
                return t.cat([c.flip(-1), s.flip(-1), p], -1).transpose(1, 2)
        be._onnx(Net(), path, imgsz, ["output"])


def _legacy(t, p):
    """Os pesos oficiais são de um formato antigo que o modo seguro do torch recente já não lê; fora dele só se lê este ficheiro, aprovado no Model Registry e com o SHA-256 confirmado."""
    try:
        return t.load(p, map_location="cpu", weights_only=True)
    except Exception:   # noqa: BLE001  o tipo do erro muda com a versão
        return t.load(p, map_location="cpu", weights_only=False)


def _config(d):
    """config.json de um EfficientDet treinado no PK, ou None."""
    try:
        with open(os.path.join(d, "config.json"), encoding="utf-8") as f:
            c = json.load(f)
        return c if c.get("model_type") == "efficientdet_lite" else None
    except (OSError, ValueError):
        return None


def _lite(d):
    f = [x for x in os.listdir(d) if re.match(r"tf_efficientdet_lite\d.*\.pth$", x)]
    return f[0] if len(f) == 1 else None


class Backend(LoopBackend):
    libs = ("transformers", "effdet", "timm", "safetensors", "scipy")

    def _load(self, d, names=None, imgsz=640):
        try:
            import torch
        except ImportError as e:
            raise core.TrainError("ambiente por preparar (%s): instala a receita «rtdetr» em Installations" % e)
        self.torch = torch
        self.arch = Eff() if _config(d) or _lite(d) else Hf()
        return self.arch.load(self, d, names, imgsz)

    def loss(self, model, x, y, epoch):
        return self.arch.loss(model, x, y)

    def rate(self, model):
        return self.arch.RATE.get(str(getattr(getattr(model, "config", None), "model_type", "")), self.arch.RATE[""])

    def save(self, model, proc, d):
        self.arch.save(model, proc, d)

    def _infer(self, model, proc, ims, imgsz, dev):
        return self.arch.infer(self, model, proc, ims, imgsz, dev)

    def labels(self, model):
        return self.arch.labels(model)

    def distiller(self, model, job, dev):
        teacher = self._load(job.teacher_dir, None, job.params["imgsz"])[0]
        if not all(str(getattr(getattr(m, "config", None), "model_type", "")).startswith("rt_detr") for m in (model, teacher)):
            raise core.TrainError("a destilação só existe entre modelos RT-DETR: usa o professor para pseudo-labels")
        import kd as K
        return K.Distiller(self.torch, model, teacher, job.distill, dev)

    def export_onnx(self, model_dir, path, imgsz):
        model, proc = self._load(model_dir, None, imgsz)
        self.arch.onnx(self, model, proc, path, imgsz)
