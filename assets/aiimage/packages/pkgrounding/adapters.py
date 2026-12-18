# -*- coding: utf-8 -*-
"""Adaptador do Model Runtime para o Grounding DINO. Tarefas:
  detect        {image, prompts:[{text, class_id}], box_threshold?, text_threshold?, nms_iou?, max_results?, request_id?, run_id?} → {annotations[], image, timing, …}
  detect_batch  {items:[{image}], prompts, …}  (≤ 16 imagens; lotes grandes: plugin pkgrounding.batch)
  session       {op: cancel|info, request_id?}  (não espera pela GPU: max_concurrency ≥ 2)
Saídas = propostas (origin model, status pending, type bbox). Licença: LICENSE_NOTICE.md."""
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import gd_core as core              # noqa: E402
from pkmodel import ModelPlugin     # noqa: E402


class GroundingDino(ModelPlugin):
    def load(self, ctx):
        cfg = dict(core.DEFAULTS)
        cfg.update({k: v for k, v in (ctx.params or {}).items() if v is not None})
        self.cfg = cfg
        self.eng = core.Engine(core.make_backend(cfg, ctx.model_dir, ctx.device), cfg, ctx.version, "s3:ai-models/models/%s/%s/" % (ctx.model_id, ctx.version))

    def _opts(self, i):
        return {k: i.get(k, self.cfg.get(k)) for k in ("box_threshold", "text_threshold", "nms_iou")} | {"max_results": i.get("max_results", 100)}

    def predict(self, task, inputs, ctx):
        e = self.eng
        if task == "session":
            if inputs["op"] == "cancel":
                e.cancels.cancel(inputs.get("request_id") or "")
            return {"ok": True, "stats": e.stats.summary(), "vram_mb": e.be.vram_mb(), "backend": e.be.name}
        try:
            if task == "detect":
                img = inputs["image"]
                return e.detect(img["path"], img.get("sha256") or "path:" + img["path"], inputs["prompts"], self._opts(inputs), inputs.get("request_id"), inputs.get("run_id"))
            if task == "detect_batch":
                out, t0 = [], time.time()
                for it in inputs["items"]:
                    if e.cancels.is_cancelled(inputs.get("request_id")) or ctx.stopping:
                        break
                    img = it["image"]
                    out.append(e.detect(img["path"], img.get("sha256") or "path:" + img["path"], inputs["prompts"], self._opts(inputs), inputs.get("request_id"), inputs.get("run_id")))
                return {"results": out, "total_ms": round((time.time() - t0) * 1000, 1), "cancelled": len(out) < len(inputs["items"])}
        except core.Cancelled:
            return {"annotations": [], "cancelled": True, "timing": {}, "image": {}}
        except core.GdError as ex:
            raise ValueError(str(ex))
        raise ValueError("tarefa desconhecida: %s" % task)

    def memory(self):
        e = getattr(self, "eng", None)
        return {"vram_mb": e.be.vram_mb()} if e else None

    def healthcheck(self):
        return getattr(self, "eng", None) is not None

    def unload(self):
        e = getattr(self, "eng", None)
        if e:
            e.be.free()
        self.eng = None
