# -*- coding: utf-8 -*-
"""Adaptador do Model Runtime (cópia idêntica nos pacotes de treino). Tarefa:
  detect {image, conf?, max_results?} → {detections:[{label, score, box}], annotations:[…]}
Com um modelo treinado no PK (classes.json) as detecções saem também como propostas pk-aiimage-annotation, por validar, nas classes da ontologia."""
import os
import sys
import time
import uuid

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import backend as impl              # noqa: E402
import tr_core as core              # noqa: E402
from pkmodel import ModelPlugin     # noqa: E402


class Detector(ModelPlugin):
    def load(self, ctx):
        p = os.path.join(ctx.model_dir, "classes.json")
        self.classes = core.load(p) if os.path.isfile(p) else None
        self.id, self.version, self.params = ctx.model_id, ctx.version, ctx.params or {}
        self.be = core.pick_backend(impl.Backend)
        self.fn = self.be.predictor(ctx.model_dir, int(self.params.get("imgsz") or 640), [c["name"] for c in self.classes] if self.classes else None)

    def predict(self, task, inputs, ctx):
        if task != "detect":
            raise ValueError("tarefa desconhecida: %s" % task)
        t0, conf = time.time(), float(inputs.get("conf") or self.params.get("conf") or 0.25)
        det = sorted((d for d in self.fn(inputs["image"]["path"]) if d[2] >= conf), key=lambda d: -d[2])[:int(inputs.get("max_results") or 100)]
        names = [c["name"] for c in self.classes] if self.classes else getattr(self.fn, "names", {})
        label = lambda i: str(names[i]) if self.classes or i in names else str(i)
        out = {"detections": [{"label": label(i), "score": round(c, 4), "box": [round(x, 2) for x in b]} for i, b, c in det], "annotations": [], "timing": {"total_ms": round(1000 * (time.time() - t0), 1)}}
        for i, b, c in det if self.classes else []:
            out["annotations"].append({"id": "tr-" + uuid.uuid4().hex[:12], "type": "bbox", "class": {"id": self.classes[i]["id"]}, "bbox": {"x": round(b[0], 2), "y": round(b[1], 2), "w": round(b[2] - b[0], 2), "h": round(b[3] - b[1], 2)},
                                       "origin": "model", "status": "pending", "model": {"name": self.id, "version": str(self.version)}, "confidence": round(c, 4)})
        return out

    def memory(self):
        return {"vram_mb": self.be.vram_mb()} if getattr(self, "be", None) else None

    def healthcheck(self):
        return getattr(self, "fn", None) is not None

    def unload(self):
        self.fn = None
        if getattr(self, "be", None):
            self.be.free()
