# -*- coding: utf-8 -*-
"""Detectores do LibreYOLO (código MIT; cada modelo tem a licença dos seus pesos: ver LICENSE_NOTICE.md), em alternativa à Ultralytics:
YOLOv9, YOLOX, RTMDet, PP-PicoDet, D-FINE, RF-DETR, DEIMv2 e EdgeCrafter. O ficheiro .pt do modelo base diz qual é.
O pacote não inclui nem altera código do LibreYOLO: usa a biblioteca instalada pela receita «libreyolo»."""
import json
import math
import os
import shutil

import tr_core as core

FRAMEWORK = "libre"
FAMILIES = {"yolo9": "YOLOv9", "yolox": "YOLOX", "rtmdet": "RTMDet", "picodet": "PP-PicoDet", "dfine": "D-FINE", "rfdetr": "RF-DETR", "deimv2": "DEIMv2", "ec": "EdgeCrafter"}
DETR = ("dfine", "rfdetr", "deimv2", "ec")   # sem NMS
MOSAIC = ("yolo9", "yolox", "rtmdet", "picodet")   # as outras têm os seus próprios aumentos


FINAL = {"dfine": 4, "ec": 4, "deimv2": 12}   # épocas finais sem aumentos fortes; no DEIMv2 pequeno seriam 32: num treino curto, todas


def final_decay(images, batch, epochs):
    """Nessas épocas finais o LibreYOLO passa a média móvel dos pesos para 0,9999 fixo. Com poucos passos isso congela o modelo que se entrega nos pesos iniciais:
    a inércia nunca passa da que a subida gradual já atingiu."""
    return 0.9999 * (1 - math.exp(-max(1, epochs * math.ceil(images / max(1, batch))) / 2000))


def _libre():
    """Sem rede: os pesos vêm do MinIO. Tem de ser definido antes do import."""
    os.environ.update(HF_HUB_OFFLINE="1", TRANSFORMERS_OFFLINE="1", HF_HUB_DISABLE_TELEMETRY="1", USE_HUB_KERNELS="0")
    try:
        import torch
        if not hasattr(torch.jit, "script"):   # retirado do torch recente; aqui só servia para acelerar
            torch.jit.script = lambda f=None, *a, **k: f
        from libreyolo import LibreYOLO
    except ImportError as e:
        raise core.TrainError("o LibreYOLO não está pronto neste ambiente (%s): instala a receita «libreyolo» em Installations" % e)
    return LibreYOLO


def _pt(d):
    f = sorted(x for x in os.listdir(d) if x.endswith(".pt"))
    if len(f) != 1:
        raise core.TrainError("o modelo tem de ter exactamente um ficheiro .pt (tem %d)" % len(f))
    return os.path.join(d, f[0])


def _open(p, dev=None):
    m = _libre()(p, device=dev or "auto")
    fam = str(getattr(m, "FAMILY", None) or getattr(m, "family", ""))
    if fam not in FAMILIES:
        raise core.TrainError("o modelo base é da família «%s»: aqui treinam-se %s" % (fam, ", ".join(FAMILIES.values())))
    if getattr(m, "task", "detect") != "detect":
        raise core.TrainError("o modelo base é de «%s», não de detecção" % m.task)
    m.model.eval()   # vários modelos vêm em modo de treino e o predict não o muda: cada previsão alterava as médias do batch norm (quem treina volta a ligá-lo)
    return m, fam


class Epochs:
    """Recebe do LibreYOLO o fim de cada época, já com last.pt (e best.pt) escritos."""
    def __init__(self, job, W):
        self.job, self.W = job, W

    def on_train_epoch_end(self, e):
        q = {str(k).lower(): v for k, v in dict(e.val_metrics or {}).items()}

        def get(*ks):
            return next((float(q[k]) for k in ks if isinstance(q.get(k), (int, float))), None)
        if get("metrics/map50-95", "map50-95", "map") is None:   # o LibreYOLO só regista o erro e continua: sem validação não há modelo para escolher
            raise core.TrainError("a validação da época %d falhou: ver o registo do treino" % e.epoch)
        lr = e.lr if not hasattr(e.lr, "values") else next(iter(e.lr.values()), None)
        # o «precision»/«recall» que o LibreYOLO dá são resumos COCO (AP e AR), não a precisão e o recall do PK: não se registam
        it = {str(k): float(v) for k, v in dict(e.train_loss_items or {}).items() if isinstance(v, (int, float))}
        self.job.epoch_end(e.epoch, best=bool(e.is_best), train_loss=e.train_loss, map50=get("metrics/map50", "map50"), map=get("metrics/map50-95", "map50-95", "map"),
                           lr=lr, parts=it)
        f = {n: os.path.join(self.W, n) for n in ("last.pt", "best.pt")}
        if all(os.path.isfile(p) for p in f.values()):
            self.job.checkpoint(e.epoch, f, e.epoch >= self.job.epochs)


def _flat(rgb):
    from PIL import Image
    return Image.new("RGB", (64, 64), rgb)


def _pre(x0, x1):
    """A normalização de cada família, medida no seu próprio pré-processamento com uma imagem preta e uma de cor (255, 128, 64) → (canais trocados?, escala, desvio)."""
    d = [b - a for a, b in zip(x0, x1)]
    bgr = d[0] < d[2]
    c = (64, 128, 255) if bgr else (255, 128, 64)
    return bgr, [255.0 * v / k for v, k in zip(d, c)], x0


def decode(t, fam, o, nc):
    if fam in DETR:
        a, b = (o["pred_logits"], o["pred_boxes"]) if isinstance(o, dict) else (o[1], o[0])
        return a[..., :nc], b
    if fam == "yolo9":
        p = o["predictions"]
        b, s = p[:, :4], p[:, 4:]
    else:
        B, S = [], []
        for i in range(len(o) if fam == "yolox" else len(o[0])):
            q, st = o[i] if fam == "yolox" else o[1][i], 8 * 2 ** i
            h, w = int(q.shape[-2]), int(q.shape[-1])
            off = 0.5 if fam == "picodet" else 0.0
            y, x = t.meshgrid((t.arange(h, dtype=t.float32) + off) * st, (t.arange(w, dtype=t.float32) + off) * st, indexing="ij")
            g = t.stack([x, y]).flatten(1)[None]   # (1, 2, N)
            if fam == "yolox":
                q = q.flatten(2)
                c, e = q[:, :2] * st + g, q[:, 2:4].exp() * st / 2
                B.append(t.cat([c - e, c + e], 1))
                S.append(q[:, 4:5] * q[:, 5:])   # em inferência já vêm como probabilidades
                continue
            q = q.flatten(2)
            if fam == "picodet":   # cada distância é uma distribuição sobre 0…reg_max
                k = q.shape[1] // 4
                q = (q.view(1, 4, k, -1).softmax(2) * t.arange(k, dtype=t.float32).view(1, 1, k, 1)).sum(2) * st
            B.append(t.cat([g - q[:, :2], g + q[:, 2:]], 1))
            S.append(o[0][i].flatten(2).sigmoid())
        b, s = t.cat(B, 2), t.cat(S, 2)
    return t.cat([(b[:, :2] + b[:, 2:]) / 2, b[:, 2:] - b[:, :2], s], 1)   # centro e dimensão, em píxeis da entrada


class Backend:
    libs, layout = ("libreyolo", "transformers"), "yolo"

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
            json.dump({"path": root, "train": "images/train", "val": "images/val", "nc": len(job.names), "names": job.names}, f)
        return y

    def train(self, job):
        p, save = job.params, os.path.join(job.work, "run")
        W = os.path.join(save, "weights")
        shutil.rmtree(save, ignore_errors=True)
        os.makedirs(W)
        if job.resume:   # o melhor modelo até aqui tem de continuar a existir se nenhuma época seguinte o superar
            for f in ("last.pt", "best.pt"):
                shutil.copyfile(os.path.join(job.resume, f), os.path.join(W, f))
        best = os.path.join(W, "best.pt")
        if job.finished or job.start >= job.epochs:
            return {"files": {"model.pt": best}}
        _libre()
        import torch
        self.torch = torch
        dev = "0" if torch.cuda.is_available() else "cpu"
        m, fam = _open(os.path.join(W, "last.pt") if job.resume else _pt(job.base_dir), "cpu" if dev == "cpu" else "cuda:0")
        job.ctx.log("família %s, tamanho %s" % (FAMILIES[fam], getattr(m, "size", "?")))
        k = dict(data=self.dataset(job), epochs=p["epochs"], batch=p["batch"], imgsz=p["imgsz"], device=dev, workers=p["workers"], seed=p["seed"], project=job.work, name="run", exist_ok=True,
                 amp=p["amp"] and dev != "cpu", patience=p["patience"] or p["epochs"], eval_interval=1, flip_prob=p["fliplr"], flipud=p["flipud"], resume=bool(job.resume), callbacks=[Epochs(job, W)])
        if p["lr0"] > 0:   # 0 = a que os autores de cada família usam
            k["lr0"] = p["lr0"]
        if fam in MOSAIC:
            k.update(mosaic_prob=p["mosaic"], no_aug_epochs=min(15, p["epochs"] // 5))
        if fam in FINAL:
            n = min(FINAL[fam], p["epochs"] // 5)
            k.update(no_aug_epochs=n, ema_restart_decay=final_decay(len(job.split("train")), p["batch"], p["epochs"] - n))
        m.train(**k)
        if not os.path.isfile(best):
            raise core.TrainError("o treino terminou sem modelo")
        s = torch.load(best, map_location="cpu", weights_only=False)   # escrito por este treino; o estado do optimizador multiplicava o ficheiro por três ou mais
        s.pop("optimizer", None)
        out = os.path.join(job.work, "model.pt")
        torch.save(s, out)
        return {"files": {"model.pt": out}}

    def predictor(self, model_dir, imgsz, names):
        _libre()
        import torch
        self.torch = torch
        self.model, _ = _open(_pt(model_dir), "cuda:0" if torch.cuda.is_available() else "cpu")

        def predict(path):
            im = core.open_image(path)
            b = self.model.predict(im, imgsz=imgsz, conf=0.001, iou=0.7, max_det=300, verbose=False)
            b = (b[0] if isinstance(b, list) else b).boxes
            d = [(int(i), core.clip_box(box, *im.size), float(c)) for i, box, c in zip(b.cls.tolist(), b.xyxy.tolist(), b.conf.tolist())]
            return [x for x in d if x[1]]
        n = self.model.names
        predict.names = dict(n) if hasattr(n, "items") else dict(enumerate(n))
        return predict

    def export_onnx(self, model_dir, path, imgsz):
        import inspect
        _libre()
        import torch as t
        m, fam = _open(_pt(model_dir), "cpu")
        self.layout, self.fit = ("rtdetr", "stretch") if fam in DETR else ("yolo", "stretch" if fam == "picodet" else "letterbox" if getattr(m, "letterbox_pad", None) == "center" else "topleft")
        nc, net = len(m.names), m.model.float().eval()
        x0, x1 = (m._preprocess(_flat(v), input_size=imgsz)[0][0, :, 3, 3].tolist() for v in ((0, 0, 0), (255, 128, 64)))
        pre = _pre(x0, x1)

        class Net(t.nn.Module):
            """Imagens RGB 0–1 → o que o edge_run.py lê: (1, 4+classes, N) em píxeis, ou logits e caixas 0–1."""
            def __init__(self):
                super().__init__()
                self.m = net
                self.register_buffer("a", t.tensor(pre[1], dtype=t.float32).view(1, 3, 1, 1))
                self.register_buffer("b", t.tensor(pre[2], dtype=t.float32).view(1, 3, 1, 1))

            def forward(self, images):
                x = (images[:, [2, 1, 0]] if pre[0] else images) * self.a + self.b
                return decode(t, fam, self.m(x), nc)
        kw = dict(opset_version=17, input_names=["images"], output_names=["logits", "boxes"] if fam in DETR else ["output"])
        if "dynamo" in inspect.signature(t.onnx.export).parameters:
            kw["dynamo"] = False
        with t.no_grad():
            t.onnx.export(Net(), (t.rand(1, 3, imgsz, imgsz),), path, **kw)

    def export_ncnn(self, model_dir, d, imgsz, half):
        raise core.TrainError("este modelo não se exporta para NCNN: usa ONNX")

    def vram_mb(self):
        t = getattr(self, "torch", None)
        return int(t.cuda.max_memory_reserved() // 1048576) if t and t.cuda.is_available() else 0

    def free(self):
        self.model = None
        if getattr(self, "torch", None) and self.torch.cuda.is_available():
            self.torch.cuda.empty_cache()
