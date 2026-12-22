# -*- coding: utf-8 -*-
"""H2-DETR (Intellindust), pela implementação oficial. SÓ PARA USO NÃO COMERCIAL: ver LICENSE_NOTICE.md.
O código dos autores não vem no pacote nem se descarrega: é um dos ficheiros do modelo base (o .zip do commit abaixo, do GitHub) e só corre se for exactamente o que foi verificado."""
import hashlib
import importlib.util
import json
import os
import re
import shutil
import sys
import tempfile
import types
import zipfile

import tr_core as core
from loop import LoopBackend, Norm, old_jit

FRAMEWORK = "h2detr"
COMMIT = "decdc730f7b0a711d5f36fcd1bb0b4713b73b694"
SOURCE = "9773f1edbb8db77ab6e834eb2514b94cb5be5a1e748d87c4a63655e6ae5352e3"   # SHA-256 da lista «caminho sha256» de engine/*.py, configs/*.yml e LICENSE.md
ZIP = "h2detr-source.zip"
HEAD = re.compile(r"^decoder\.(denoising_class_embed|enc_score_head|dec_score_head\.\d+|pre_score_head)\.|^decoder\.(anchors|valid_mask)$")   # dependem das classes ou do tamanho da imagem


def source(d):
    """O .zip com o código oficial, confirmado ficheiro a ficheiro → {caminho: bytes}."""
    f = [x for x in os.listdir(d) if x.endswith(".zip")]
    if len(f) != 1:
        raise core.TrainError("falta o código oficial do H2-DETR: junta aos pesos o .zip de https://github.com/Intellindust-AI-Lab/H2-DETR/archive/%s.zip" % COMMIT)
    got, h = {}, hashlib.sha256()
    try:
        with zipfile.ZipFile(os.path.join(d, f[0])) as z:
            for i in sorted(z.infolist(), key=lambda q: q.filename):
                r = i.filename.partition("/")[2]
                if i.is_dir() or i.file_size > 2 ** 20 or not (r == "LICENSE.md" or (r.startswith("engine/") and r.endswith(".py")) or (r.startswith("configs/") and r.endswith(".yml"))):
                    continue
                got[r] = z.read(i)
                h.update(("%s %s\n" % (r, hashlib.sha256(got[r]).hexdigest())).encode())
    except (zipfile.BadZipFile, RuntimeError, NotImplementedError) as e:
        raise core.TrainError("não se consegue ler o .zip com o código do H2-DETR: %s" % e)
    if h.hexdigest() != SOURCE:   # nomes incluídos: nenhum caminho fora do esperado chega ao disco
        raise core.TrainError("o código do H2-DETR não é o da versão verificada (%s): não corre" % COMMIT[:10])
    return got


def engine(d):
    """Extrai o código confirmado para uma pasta própria e importa-o → pasta."""
    got = source(d)
    if "engine" in sys.modules:
        return os.path.dirname(os.path.dirname(os.path.abspath(sys.modules["engine"].__file__)))
    root = tempfile.mkdtemp(prefix="h2detr-", dir=os.environ.get("TMPDIR") or None)
    for r, b in got.items():
        p = os.path.join(root, *r.split("/"))
        os.makedirs(os.path.dirname(p), exist_ok=True)
        with open(p, "wb") as f:
            f.write(b)
    sys.path.insert(0, root)
    if importlib.util.find_spec("tensorboard") is None:   # o motor importa-o só para gráficos que o PK não usa
        s = types.ModuleType("torch.utils.tensorboard")
        s.SummaryWriter = None
        sys.modules["torch.utils.tensorboard"] = s
    try:
        import engine as _  # noqa: F401
        from engine.core import YAMLConfig  # noqa: F401
    except ImportError as e:
        raise core.TrainError("ambiente por preparar (%s): instala a receita «h2detr» em Installations" % e)
    return root


class Backend(LoopBackend):
    libs = ("torchvision", "scipy", "safetensors", "pycocotools")

    def _load(self, d, names=None, imgsz=640):
        try:
            import torch
            from safetensors.torch import load_file
        except ImportError as e:
            raise core.TrainError("ambiente por preparar (%s): instala a receita «h2detr» em Installations" % e)
        old_jit(torch)
        self.torch, root = torch, engine(d)
        from engine.core import YAMLConfig
        c = os.path.join(d, "config.json")
        if os.path.isfile(c):   # treinado no PK
            c = core.load(c)
            if c.get("model_type") != "h2detr" or c.get("size") not in ("s", "m", "l", "x"):
                raise core.TrainError("config.json não é de um H2-DETR treinado no PK")
            size, known, sd = c["size"], c["names"], load_file(os.path.join(d, "model.safetensors"))
        else:
            f = [x for x in os.listdir(d) if re.match(r"^h2detr_[smlx]\.pth$", x)]
            if len(f) != 1:
                raise core.TrainError("falta o ficheiro de pesos h2detr_s.pth (ou _m, _l, _x)")
            size, known = f[0][7], None
            sd = torch.load(os.path.join(d, f[0]), map_location="cpu", weights_only=True)
            sd = sd["ema"]["module"] if "ema" in sd else sd.get("model", sd)
        cls = list(names or known or [])
        y = YAMLConfig(os.path.join(root, "configs", "h2detr", "h2detr_%s.yml" % size), num_classes=len(cls) or 80, remap_mscoco_category=False, eval_spatial_size=[imgsz, imgsz],
                       HierarchicalHybridViTAdapter={"skip_load_backbone": True})   # senão o motor ia buscar pesos à rede
        m, own = y.model, y.model.state_dict()
        use = {k: v for k, v in sd.items() if k in own and own[k].shape == v.shape}
        lost = [k for k in own if k not in use and not HEAD.match(k)]
        if lost:
            raise core.TrainError("os pesos não correspondem ao H2-DETR-%s: faltam %d, como %s" % (size.upper(), len(lost), lost[0]))
        m.load_state_dict(use, strict=False)
        self.criterion = y.criterion if names else None
        m.pk = {"model_type": "h2detr", "size": size, "imgsz": imgsz, "names": cls}
        m.pk_zip = os.path.join(d, next(x for x in os.listdir(d) if x.endswith(".zip")))
        return m, Norm((0.485, 0.456, 0.406), (0.229, 0.224, 0.225))

    def rate(self, model):
        return 5e-4, 0.05

    def in_backbone(self, name):
        return name.startswith("backbone.")

    def loss(self, model, x, y, epoch):
        t = self.torch
        g = [{"labels": q["class_labels"], "boxes": q["boxes"]} for q in y]
        o = model(x, targets=g)
        with t.autocast(x.device.type, enabled=False):
            d = self.criterion.to(x.device).train()(o, g, epoch=epoch - 1, step=0, global_step=0, epoch_step=1)
        return sum(d.values()), d, o

    def save(self, model, proc, d):
        from safetensors.torch import save_file
        save_file({k: v.contiguous().cpu().clone() for k, v in model.state_dict().items()}, os.path.join(d, "model.safetensors"))
        with open(os.path.join(d, "config.json"), "w", encoding="utf-8") as f:
            json.dump(model.pk, f, ensure_ascii=False)
        shutil.copyfile(model.pk_zip, os.path.join(d, ZIP))   # o modelo treinado leva o código e a licença de que depende

    def labels(self, model):
        return dict(enumerate(model.pk["names"]))

    def _infer(self, model, proc, ims, imgsz, dev):
        t = self.torch
        with t.inference_mode():
            o = model(proc(images=ims, size={"height": imgsz, "width": imgsz})["pixel_values"].to(dev))
        out = []
        for im, l, b in zip(ims, o["pred_logits"].float().sigmoid(), o["pred_boxes"].float()):
            s, k = l.flatten().topk(min(300, l.numel()))
            b = b[k // l.shape[1]] * t.tensor([im.width, im.height] * 2, device=b.device)
            b = t.cat([b[:, :2] - b[:, 2:] / 2, b[:, :2] + b[:, 2:] / 2], 1)
            r = [(int(i), core.clip_box(q, im.width, im.height), float(v)) for i, q, v in zip((k % l.shape[1]).tolist(), b.tolist(), s.tolist()) if v >= 0.001]
            out.append([q for q in r if q[1]])
        return out

    def export_onnx(self, model_dir, path, imgsz):
        model, proc = self._load(model_dir, None, imgsz)
        t = self.torch

        class Net(t.nn.Module):
            def __init__(self):
                super().__init__()
                self.m = model.deploy()
                self.register_buffer("mean", t.tensor(proc.mean, dtype=t.float32).view(1, 3, 1, 1))
                self.register_buffer("std", t.tensor(proc.std, dtype=t.float32).view(1, 3, 1, 1))

            def forward(self, images):
                o = self.m((images - self.mean) / self.std)
                return o["pred_logits"], o["pred_boxes"]
        self._onnx(Net(), path, imgsz)
