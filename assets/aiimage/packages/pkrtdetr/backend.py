# -*- coding: utf-8 -*-
"""RT-DETR / RT-DETRv2 pela biblioteca transformers (Apache-2.0: ver LICENSE_NOTICE.md). Optimização como no repositório original: AdamW, taxa menor no backbone,
corte de gradiente 0,1 e média móvel dos pesos (EMA), que é a que se valida e se entrega. Aumentos: espelho, recorte e cor (não inclui todos os do original)."""
import copy
import inspect
import math
import os
import random
import shutil

import tr_core as core

FRAMEWORK = "rtdetr"
os.environ.update(HF_HUB_OFFLINE="1", TRANSFORMERS_OFFLINE="1", HF_HUB_DISABLE_TELEMETRY="1",   # os pesos vêm do MinIO, nunca do hub
                  USE_HUB_KERNELS="0")   # transformers >= 5.27 liga-os por omissão: ao treinar descarrega código do hub e, offline, falha


def augment(im, anns, p, rnd):
    """im PIL RGB, anns [(índice, [x1,y1,x2,y2])] → (im, anns). Um objecto cortado a menos de 30 % da área deixa de contar."""
    from PIL import ImageEnhance
    w, h = im.size
    if rnd.random() < p["crop"]:
        cw, ch = int(w * rnd.uniform(.5, 1)), int(h * rnd.uniform(.5, 1))
        x, y = rnd.randint(0, w - cw), rnd.randint(0, h - ch)
        keep = []
        for i, b in anns:
            c = core.clip_box([b[0] - x, b[1] - y, b[2] - x, b[3] - y], cw, ch)
            if c and (c[2] - c[0]) * (c[3] - c[1]) >= .3 * (b[2] - b[0]) * (b[3] - b[1]):
                keep.append((i, c))
        if keep and cw > 32 and ch > 32:
            im, anns, w, h = im.crop((x, y, x + cw, y + ch)), keep, cw, ch
    if rnd.random() < p["fliplr"]:
        im, anns = im.transpose(0), [(i, [w - b[2], b[1], w - b[0], b[3]]) for i, b in anns]   # 0 = FLIP_LEFT_RIGHT
    if rnd.random() < p["flipud"]:
        im, anns = im.transpose(1), [(i, [b[0], h - b[3], b[2], h - b[1]]) for i, b in anns]
    if p["color"]:
        for E in (ImageEnhance.Brightness, ImageEnhance.Contrast, ImageEnhance.Color):
            im = E(im).enhance(rnd.uniform(1 - p["color"], 1 + p["color"]))
    return im, anns


def ema_decay(step, top=0.9999, warm=2000):
    return top * (1 - math.exp(-step / warm))


class Data:
    def __init__(self, items, params, proc, train, epoch=0):
        self.items, self.p, self.proc, self.train, self.epoch = items, params, proc, train, epoch

    def __len__(self):
        return len(self.items)

    def __getitem__(self, k):
        import torch
        it = self.items[k]
        im, an = core.open_image(it["path"]), it["anns"]
        if self.train:   # depende só da semente, da época e da imagem: o mesmo com qualquer número de workers
            im, an = augment(im, an, self.p, random.Random("%d/%d/%d" % (self.p["seed"], self.epoch, k)))
        w, h = im.size
        s = self.p["imgsz"]
        x = self.proc(images=im, return_tensors="pt", size={"height": s, "width": s})["pixel_values"][0]
        b = [[(q[0] + q[2]) / 2 / w, (q[1] + q[3]) / 2 / h, (q[2] - q[0]) / w, (q[3] - q[1]) / h] for _, q in an]
        return x, {"class_labels": torch.tensor([i for i, _ in an], dtype=torch.long), "boxes": torch.tensor(b, dtype=torch.float32).reshape(-1, 4)}


def collate(rows):
    import torch
    return torch.stack([r[0] for r in rows]), [r[1] for r in rows]


class Backend:
    libs, layout = ("transformers", "safetensors", "scipy"), "rtdetr"

    def size(self, p):
        from PIL import Image
        with Image.open(p) as im:
            if im.mode.startswith(("I", "F")):
                raise core.TrainError("imagem de mais de 8 bits por canal")
            return im.size

    def _load(self, d, names=None):
        try:
            import scipy  # noqa: F401  (a associação húngara da função de perda precisa dele)
            import torch
            from transformers import AutoImageProcessor, AutoModelForObjectDetection
        except ImportError as e:
            raise core.TrainError("ambiente por preparar (%s): instala a receita «rtdetr» em Installations" % e)
        self.torch = torch
        kw = {"id2label": dict(enumerate(names)), "label2id": {n: i for i, n in enumerate(names)}, "ignore_mismatched_sizes": True} if names else {}
        m = AutoModelForObjectDetection.from_pretrained(d, local_files_only=True, **kw)
        if not str(m.config.model_type).startswith("rt_detr"):
            raise core.TrainError("o modelo base é «%s», não RT-DETR" % m.config.model_type)
        return m, AutoImageProcessor.from_pretrained(d, local_files_only=True)

    def train(self, job):
        p = job.params
        D = job.resume and os.path.join(job.resume, "best")
        if job.finished or job.start >= job.epochs:
            return {"files": {f: os.path.join(D, f) for f in os.listdir(D)}}
        model, proc = self._load(job.base_dir, job.names)
        t = self.torch
        dev = "cuda:0" if t.cuda.is_available() else "cpu"
        model.to(dev)
        ema = copy.deepcopy(model).eval()
        for q in ema.parameters():
            q.requires_grad_(False)
        kd = None
        if job.distill:   # depois da cópia para a EMA: as ligações ao professor não vão com ela
            import kd as K
            kd = K.Distiller(t, model, self._load(job.teacher_dir)[0], job.distill, dev)
        groups = {}
        for n, q in model.named_parameters():
            if q.requires_grad:
                bb, nd = "backbone" in n, q.ndim < 2   # normas e enviesamentos sem weight decay
                groups.setdefault((bb, nd), []).append(q)
        if kd and len(kd.adapt):
            groups[(False, None)] = list(kd.adapt.parameters())
        top = [p["lr0"] * (p["backbone_lr"] if bb else 1) for bb, _ in groups]
        opt = t.optim.AdamW([{"params": v, "lr": l, "weight_decay": 0.0 if nd else p["weight_decay"]} for ((_, nd), v), l in zip(groups.items(), top)])
        amp = p["amp"] and dev != "cpu"
        dt = t.bfloat16 if amp and t.cuda.is_bf16_supported() else t.float16
        scaler = t.cuda.amp.GradScaler(enabled=amp and dt == t.float16)
        step, best, since = 0, -1.0, 0
        W = os.path.join(job.work, "rtdetr")
        bd, sp = os.path.join(W, "best"), os.path.join(W, "state.pt")
        shutil.rmtree(W, ignore_errors=True)
        os.makedirs(bd)
        if job.resume:
            s = t.load(os.path.join(job.resume, "state.pt"), map_location=dev, weights_only=True)
            model.load_state_dict(s["model"])
            ema.load_state_dict(s["ema"])
            opt.load_state_dict(s["opt"])
            scaler.load_state_dict(s["scaler"]) if s["scaler"] else None
            if kd and len(kd.adapt):
                kd.adapt.load_state_dict(s["kd"])
            step, best, since = s["step"], s["best"], s["since"]
            for f in os.listdir(D):
                shutil.copyfile(os.path.join(D, f), os.path.join(bd, f))
        tr, va = job.split("train"), job.split("val")
        truth = [{"sha256": i["sha256"], "known": list(range(len(job.names))), "anns": [{"class": c, "box": b} for c, b in i["anns"]]} for i in va]
        kw = dict(batch_size=p["batch"], num_workers=p["workers"], collate_fn=collate, pin_memory=dev != "cpu")
        for ep in range(job.start + 1, job.epochs + 1):
            core.seed_all(p["seed"] + ep)
            dl = t.utils.data.DataLoader(Data(tr, p, proc, True, ep), shuffle=True, generator=t.Generator().manual_seed(p["seed"] + ep), **kw)
            model.train()
            tot, n, parts = 0.0, 0, {}
            for k, (x, y) in enumerate(dl):
                f = min(1.0, (step + 1) / max(1, p["warmup_steps"]))
                for g, l in zip(opt.param_groups, top):
                    g["lr"] = l * f
                with t.autocast("cuda" if dev != "cpu" else "cpu", dtype=dt, enabled=amp):
                    x = x.to(dev, non_blocking=True)
                    o = model(pixel_values=x, labels=[{a: b.to(dev) for a, b in q.items()} for q in y])
                    loss, extra = o.loss, {}
                    if kd:
                        more, extra = kd(x, o)
                        loss = loss + more
                if not math.isfinite(float(loss)):
                    raise core.TrainError("a perda deixou de ser um número na época %d: baixa lr0 ou desliga amp" % ep)
                opt.zero_grad(set_to_none=True)
                scaler.scale(loss).backward()
                scaler.unscale_(opt)
                t.nn.utils.clip_grad_norm_(model.parameters(), 0.1)
                scaler.step(opt)
                scaler.update()
                step += 1
                d = ema_decay(step)
                with t.no_grad():
                    ms = model.state_dict()
                    for a, v in ema.state_dict().items():
                        v.mul_(d).add_(ms[a], alpha=1 - d) if v.dtype.is_floating_point else v.copy_(ms[a])
                tot, n = tot + float(loss) * len(y), n + len(y)
                for a, v in extra.items():
                    parts[a] = parts.get(a, 0.0) + v * len(y)
                for a in ("loss_vfl", "loss_bbox", "loss_giou"):
                    if o.loss_dict and a in o.loss_dict:
                        parts[a] = parts.get(a, 0.0) + float(o.loss_dict[a]) * len(y)
                job.ctx.progress(100.0 * (ep - 1 + (k + 1) / len(dl)) / job.epochs, "época %d de %d, passo %d de %d" % (ep, job.epochs, k + 1, len(dl)), step=ep - 1, total=job.epochs)
            P = {}
            vl = t.utils.data.DataLoader(va, batch_size=p["batch"], collate_fn=list)
            for rows in vl:
                for i, r in zip(rows, self._infer(ema, proc, [core.open_image(q["path"]) for q in rows], p["imgsz"], dev)):
                    P[i["sha256"]] = r
            m = core.evaluate(truth, P, range(len(job.names)))["total"]
            q = m["ap"] or 0.0
            better = q > best
            since = 0 if better else since + 1
            if better:
                best = q
                ema.save_pretrained(bd, safe_serialization=True)
                proc.save_pretrained(bd)
            job.epoch_end(ep, best=better, train_loss=tot / max(1, n), map50=m["ap50"], map=m["ap"], precision=m["precision"], recall=m["recall"], lr=max(g["lr"] for g in opt.param_groups), parts={a: v / n for a, v in parts.items()})
            t.save({"model": model.state_dict(), "ema": ema.state_dict(), "opt": opt.state_dict(), "scaler": scaler.state_dict(), "step": step, "best": best, "since": since, "kd": kd.adapt.state_dict() if kd else None}, sp)
            stop = ep == job.epochs or bool(p["patience"] and since >= p["patience"])
            job.checkpoint(ep, dict({"state.pt": sp}, **{"best/" + f: os.path.join(bd, f) for f in os.listdir(bd)}), stop)
            if stop:
                break
        return {"files": {f: os.path.join(bd, f) for f in os.listdir(bd)}}

    def _infer(self, model, proc, ims, imgsz, dev):
        t = self.torch
        x = proc(images=ims, return_tensors="pt", size={"height": imgsz, "width": imgsz})["pixel_values"].to(dev)
        with t.inference_mode():
            o = model(pixel_values=x)
        rs = proc.post_process_object_detection(o, threshold=0.001, target_sizes=[(i.height, i.width) for i in ims])
        return [[(int(l), b, float(s)) for s, l, b in zip(r["scores"].tolist(), r["labels"].tolist(), r["boxes"].tolist())] for r in rs]

    def export_onnx(self, model_dir, path, imgsz):
        model, _ = self._load(model_dir)
        t = self.torch

        class Net(t.nn.Module):
            def __init__(self):
                super().__init__()
                self.m = model.eval()

            def forward(self, images):
                o = self.m(pixel_values=images)
                return o.logits, o.pred_boxes
        kw = dict(opset_version=17, input_names=["images"], output_names=["logits", "boxes"])   # grid_sample só existe a partir da 16
        if "dynamo" in inspect.signature(t.onnx.export).parameters:
            kw["dynamo"] = False
        with t.no_grad():
            t.onnx.export(Net().eval(), (t.zeros(1, 3, imgsz, imgsz),), path, **kw)

    def export_ncnn(self, model_dir, d, imgsz, half):
        raise core.TrainError("o RT-DETR não se exporta para NCNN")

    def predictor(self, model_dir, imgsz, names):
        model, proc = self._load(model_dir)
        dev = "cuda:0" if self.torch.cuda.is_available() else "cpu"
        self.model = model.to(dev).eval()

        def predict(path):
            return self._infer(self.model, proc, [core.open_image(path)], imgsz, dev)[0]
        predict.names = {int(k): v for k, v in model.config.id2label.items()}
        return predict

    def vram_mb(self):
        t = getattr(self, "torch", None)
        return int(t.cuda.max_memory_reserved() // 1048576) if t and t.cuda.is_available() else 0

    def free(self):
        self.model = None
        if getattr(self, "torch", None) and self.torch.cuda.is_available():
            self.torch.cuda.empty_cache()
