# -*- coding: utf-8 -*-
"""Ultralytics YOLO (AGPL-3.0: ver LICENSE_NOTICE.md). O pacote não inclui nem altera código da Ultralytics: usa a biblioteca instalada pela receita «ultralytics»."""
import json
import os
import re
import shutil

import tr_core as core

FRAMEWORK = "yolo"


def _ultralytics(work):
    """Sem rede: nem telemetria, nem descargas de tipos de letra ou pesos, nem instalações automáticas. Tem de ser definido antes do import."""
    os.environ.update(YOLO_OFFLINE="1", YOLO_AUTOINSTALL="false")
    os.environ.setdefault("YOLO_CONFIG_DIR", work)
    try:
        from ultralytics import YOLO
    except ImportError as e:
        raise core.TrainError("ultralytics não está pronto neste ambiente (%s): instala a receita «ultralytics» em Installations" % e)
    return YOLO


def _pt(d):
    f = sorted(x for x in os.listdir(d) if x.endswith(".pt"))
    if len(f) != 1:
        raise core.TrainError("o modelo YOLO tem de ter exactamente um ficheiro .pt (tem %d)" % len(f))
    return os.path.join(d, f[0])


def _family(m):
    """«yolo11», «yolov8», «yolo26»… do ficheiro de arquitectura guardado no modelo."""
    f = re.match(r"yolov?\d+", os.path.basename(str((getattr(m.model, "yaml", None) or {}).get("yaml_file") or "")).lower())
    return f.group(0) if f else None


class Backend:
    libs, layout = ("ultralytics", "ultralytics-opencv-headless"), "yolo"

    def size(self, p):
        from PIL import Image
        with Image.open(p) as im:
            if im.mode.startswith(("I", "F")):
                raise core.TrainError("imagem de mais de 8 bits por canal")
            return im.size

    def dataset(self, job):
        """Estrutura YOLO na pasta de trabalho: as imagens são ligações para os originais (que só se lêem); as que o OpenCV leria de outra forma são copiadas."""
        from PIL import Image
        root = os.path.join(job.work, "dataset")
        shutil.rmtree(root, ignore_errors=True)
        for s in ("train", "val"):
            for k in ("images", "labels"):
                os.makedirs(os.path.join(root, k, s))
        ext = {"JPEG": ".jpg", "PNG": ".png", "BMP": ".bmp", "WEBP": ".webp"}
        for it in job.items:
            with Image.open(it["path"]) as im:
                e, ok = ext.get(im.format), im.mode in ("RGB", "L") and im.getexif().get(274, 1) in (0, 1)
            if e == ".jpg" and ok:
                with open(it["path"], "rb") as f:   # JPEG truncado: algumas versões reescrevem o ficheiro
                    f.seek(-2, 2)
                    ok = f.read() == b"\xff\xd9"
            dst = os.path.join(root, "images", it["split"], it["sha256"])
            if e and ok:
                os.symlink(os.path.abspath(it["path"]), dst + e)
            else:
                core.open_image(it["path"]).save(dst + ".png")   # sem EXIF: os píxeis ficam como a anotação os viu
            with open(os.path.join(root, "labels", it["split"], it["sha256"] + ".txt"), "w") as f:
                for i, (x1, y1, x2, y2) in it["anns"]:
                    f.write("%d %.6f %.6f %.6f %.6f\n" % (i, (x1 + x2) / 2 / it["w"], (y1 + y2) / 2 / it["h"], (x2 - x1) / it["w"], (y2 - y1) / it["h"]))
        y = os.path.join(root, "data.yaml")
        with open(y, "w", encoding="utf-8") as f:   # JSON é YAML válido
            json.dump({"path": root, "train": "images/train", "val": "images/val", "names": {str(i): n for i, n in enumerate(job.names)}}, f)
        return y

    def train(self, job):
        YOLO = _ultralytics(job.work)
        import torch
        self.torch = torch
        save, p = os.path.join(job.work, "run"), job.params
        W = os.path.join(save, "weights")
        shutil.rmtree(save, ignore_errors=True)
        os.makedirs(W)
        if job.resume:   # o melhor modelo até aqui tem de continuar a existir se nenhuma época seguinte o superar
            for f in ("last.pt", "best.pt"):
                shutil.copyfile(os.path.join(job.resume, f), os.path.join(W, f))
        if job.finished or job.start >= job.epochs:
            return {"files": {"model.pt": os.path.join(W, "best.pt")}}
        common = dict(data=self.dataset(job), save_dir=save, plots=False, val=True, workers=p["workers"], device=0 if torch.cuda.is_available() else "cpu", batch=p["batch"], imgsz=p["imgsz"], patience=p["patience"] or p["epochs"], freeze=p["freeze"] or None)
        m = YOLO(os.path.join(W, "last.pt") if job.resume else _pt(job.base_dir))
        if getattr(m, "task", "detect") != "detect":
            raise core.TrainError("o modelo base é de «%s», não de detecção" % m.task)

        if job.distill:   # a destilação da própria Ultralytics: características que entram na cabeça de detecção, dentro da mesma família
            common.update(self._teacher(YOLO, job, m))
            if job.resume:   # o checkpoint guarda o caminho do professor no servidor onde foi escrito
                p0 = os.path.join(W, "last.pt")
                s = torch.load(p0, map_location="cpu", weights_only=False)   # nosso: escrito por este treino e com o SHA-256 confirmado
                s["train_args"]["distill_model"] = common["distill_model"]
                torch.save(s, p0)
                m = YOLO(p0)

        def saved(t):   # depois da validação e de escrever last.pt/best.pt
            q = {k: float(v) for k, v in (t.metrics or {}).items()}
            tr = t.label_loss_items(t.tloss, prefix="train")
            va = {k: v for k, v in q.items() if k.startswith("val/")}
            job.epoch_end(t.epoch + 1, best=t.fitness is not None and t.best_fitness == t.fitness, train_loss=sum(float(v) for v in tr.values()), val_loss=sum(va.values()) if va else None,
                          map50=q.get("metrics/mAP50(B)"), map=q.get("metrics/mAP50-95(B)"), precision=q.get("metrics/precision(B)"), recall=q.get("metrics/recall(B)"),
                          lr=next(iter(t.lr.values()), None) if getattr(t, "lr", None) else None, parts=dict(tr, **va))
            if os.path.isfile(str(t.best)):
                job.checkpoint(t.epoch + 1, {"last.pt": str(t.last), "best.pt": str(t.best)}, bool(t.stop))
        m.add_callback("on_model_save", saved)
        if job.resume:
            m.train(resume=True, **common)   # o resto (taxas, aumentos, semente, optimizador) vem do checkpoint
        else:
            m.train(epochs=p["epochs"], optimizer=p["optimizer"], lr0=p["lr0"], weight_decay=p["weight_decay"], mosaic=p["mosaic"], fliplr=p["fliplr"], flipud=p["flipud"], amp=p["amp"], seed=p["seed"], deterministic=True,
                    save=True, exist_ok=True, pretrained=True, **common)
        best = os.path.join(W, "best.pt")
        if not os.path.isfile(best):
            raise core.TrainError("o treino terminou sem modelo")
        return {"files": {"model.pt": best}}

    def _teacher(self, YOLO, job, student):
        from ultralytics.utils import DEFAULT_CFG_DICT
        if "distill_model" not in DEFAULT_CFG_DICT:
            raise core.TrainError("esta versão do ultralytics não tem knowledge distillation: volta a instalar a receita «ultralytics»")
        if job.distill["method"] != "features":
            raise core.TrainError("em YOLO a destilação faz-se por características (features)")
        p = _pt(job.teacher_dir)
        t = YOLO(p)
        a, b = _family(t), _family(student)
        if a is None or a != b:
            raise core.TrainError("professor (%s) e estudante (%s) têm de ser da mesma família YOLO" % (a or "desconhecida", b or "desconhecida"))
        if [t.names[i] for i in sorted(t.names)] != job.names:
            raise core.TrainError("o professor não tem as mesmas classes, pela mesma ordem")
        return {"distill_model": p, "dis": job.distill["weight"]}

    def export_onnx(self, model_dir, path, imgsz):
        self._export(model_dir, path, format="onnx", imgsz=imgsz, opset=17, simplify=False, dynamic=False)

    def export_ncnn(self, model_dir, d, imgsz, half):
        try:
            import ncnn   # noqa: F401
            import pnnx   # noqa: F401
        except ImportError as e:
            raise core.TrainError("falta o %s: instala a receita «edge-export» em Installations" % e.name)
        from ultralytics.utils import DEFAULT_CFG_DICT
        q = {"quantize": 16} if "quantize" in DEFAULT_CFG_DICT else {"half": True}
        self._export(model_dir, d, format="ncnn", imgsz=imgsz, **(q if half else {}))

    def _export(self, model_dir, dst, **k):
        """A Ultralytics escreve ao lado do .pt: trabalha-se numa cópia, para não tocar no modelo registado."""
        import tempfile
        YOLO = _ultralytics(os.environ.get("TMPDIR") or "/tmp")
        tmp = tempfile.mkdtemp(prefix="pkexport-")
        try:
            p = os.path.join(tmp, "model.pt")
            shutil.copyfile(_pt(model_dir), p)
            r = str(YOLO(p).export(device="cpu", **k))
            if os.path.isdir(r):
                for f in ("model.ncnn.param", "model.ncnn.bin"):
                    shutil.copyfile(os.path.join(r, f), os.path.join(dst, f))
            else:
                shutil.copyfile(r, dst)
        finally:
            shutil.rmtree(tmp, ignore_errors=True)

    def predictor(self, model_dir, imgsz, names):
        YOLO = _ultralytics(os.environ.get("TMPDIR") or "/tmp")
        import numpy as np
        import torch
        self.torch, self.model = torch, YOLO(_pt(model_dir))
        dev = 0 if torch.cuda.is_available() else "cpu"

        def predict(path):
            a = np.ascontiguousarray(np.asarray(core.open_image(path))[:, :, ::-1])   # BGR, sem rodar pelo EXIF
            b = self.model.predict(a, imgsz=imgsz, conf=0.001, iou=0.7, max_det=300, device=dev, verbose=False)[0].boxes
            return [(int(i), box, float(c)) for i, box, c in zip(b.cls.tolist(), b.xyxy.tolist(), b.conf.tolist())]
        predict.names = dict(self.model.names)
        return predict

    def vram_mb(self):
        t = getattr(self, "torch", None)
        return int(t.cuda.max_memory_reserved() // 1048576) if t and t.cuda.is_available() else 0

    def free(self):
        self.model = None
        if getattr(self, "torch", None) and self.torch.cuda.is_available():
            self.torch.cuda.empty_cache()
