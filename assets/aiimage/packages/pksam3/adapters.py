# -*- coding: utf-8 -*-
"""Adaptador do Model Runtime para o SAM 3 (Meta). Tarefas:
  segment        {image, prompts[], session?, request_id?, threshold?, mask_threshold?, max_results?, multimask?}  → {annotations[], image, timing, cache, …}
  segment_batch  {items:[{image, prompts[]}], session?, request_id?, …}                                          → {results:[…]}  (≤ 16 imagens; lotes grandes: plugin pksam3.batch)
  session        {op: close|cancel|info|clear_cache, session?, request_id?}                                      → estado (não espera pela GPU: política max_concurrency ≥ 2)
O modelo fica residente em VRAM; o embedding da imagem fica em cache (LRU) enquanto se fazem vários prompts na mesma imagem.
Todas as saídas são propostas (origin model, status pending) no formato pk-aiimage-annotation. Licença: LICENSE_NOTICE.md."""
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import sam3_core as core            # noqa: E402
from pkmodel import ModelPlugin     # noqa: E402


class Sam3(ModelPlugin):
    def load(self, ctx):
        cfg = dict(core.LOAD_SCHEMA_DEFAULTS)
        cfg.update({k: v for k, v in (ctx.params or {}).items() if v is not None})
        be = core.make_backend(cfg, ctx.model_dir, ctx.device)
        self.ctx = ctx
        self.eng = core.Engine(be, cfg, ctx.version, ref="s3:ai-models/models/%s/%s/" % (ctx.model_id, ctx.version))
        self.cfg = cfg

    @staticmethod
    def _key(img):
        return img.get("sha256") or ("path:" + img["path"])

    def _opts(self, inputs):
        return {"threshold": inputs.get("threshold", self.cfg["threshold"]), "mask_threshold": inputs.get("mask_threshold", self.cfg["mask_threshold"]),
                "max_results": inputs.get("max_results", 100), "multimask": bool(inputs.get("multimask"))}

    def predict(self, task, inputs, ctx):
        e = self.eng
        if task == "session":
            op, sid = inputs["op"], inputs.get("session")
            if op == "cancel":
                e.sessions.cancel(inputs.get("request_id") or "")
            elif op == "close" and sid:
                e.sessions.close(sid)
            elif op == "clear_cache":
                e.relieve()
            return {"ok": True, "sessions": e.sessions.info(), "cache": e.cache.info(), "stats": e.stats.summary(), "vram_mb": e.be.vram_mb(),
                    "backend": e.be.name, "kinds": list(e.be.kinds)}
        try:
            if task == "segment":
                img = inputs["image"]
                r = e.segment(img["path"], self._key(img), inputs["prompts"], self._opts(inputs), inputs.get("session"), inputs.get("request_id"), inputs.get("run_id"))
                if self._pressure():
                    e.relieve()
                return r
            if task == "segment_batch":
                out, t0 = [], time.time()
                for it in inputs["items"]:
                    if e.sessions.is_cancelled(inputs.get("request_id")) or ctx.stopping:
                        out.append({"cancelled": True, "annotations": []})
                        break
                    img = it["image"]
                    out.append(e.segment(img["path"], self._key(img), it["prompts"], self._opts(inputs), inputs.get("session"), inputs.get("request_id"), inputs.get("run_id")))
                    if self._pressure():
                        e.relieve()
                return {"results": out, "total_ms": round((time.time() - t0) * 1000, 1), "cancelled": any(r.get("cancelled") for r in out)}
        except core.Cancelled:
            return {"annotations": [], "cancelled": True, "timing": {}, "image": {}}
        except core.Sam3Error as ex:
            raise ValueError(str(ex))
        raise ValueError("tarefa desconhecida: %s" % task)

    def _pressure(self):
        """VRAM reservada acima do orçamento da cache + modelo → despeja a cache (o modelo mantém-se)."""
        lim = self.cfg.get("vram_limit_mb")
        return bool(lim) and self.eng.be.vram_mb() > int(lim)

    def memory(self):
        e = getattr(self, "eng", None)
        return {"vram_mb": e.be.vram_mb()} if e else None

    def healthcheck(self):
        return getattr(self, "eng", None) is not None

    def unload(self):
        e = getattr(self, "eng", None)
        if e:
            e.cache.trim(0)
            e.be.free()
        self.eng = None
