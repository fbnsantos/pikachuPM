# -*- coding: utf-8 -*-
"""Adaptador do Model Runtime para o DINOv3 (task "embed"). O modelo fica residente em VRAM; para lotes grandes usa o plugin pkdino.embed.
Os pesos (pasta Hugging Face: config.json, preprocessor_config.json, model.safetensors…) vêm do MinIO pelo Model Registry; torch/transformers
importam-se no ambiente do modelo, nunca no agente. Licença: LICENSE_NOTICE.md."""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import dino_core                    # noqa: E402
from pkmodel import ModelPlugin     # noqa: E402


class Dinov3(ModelPlugin):
    """task "embed": {"items": [{"image": {"sha256"}, "box"?: [x1,y1,x2,y2]}], "pooling"?} → {"embeddings": [[…]], "dims", "info"}
    Parâmetros de carregamento (params do manifesto): size, pooling, norm (lvd|sat), crop_mode, context, dtype, backend."""

    def load(self, ctx):
        cfg = dict(ctx.params or {})
        self.emb = dino_core.Embedder(cfg, ctx.model_dir)
        self.n = 0

    def predict(self, task, inputs, ctx):
        be, out = self.emb.be, []
        items = inputs["items"]
        if len(items) > 256:
            raise ValueError("no máximo 256 itens por pedido (usa pkdino.embed para lotes)")
        crops = []
        for it in items:
            im = be.open(it["image"]["path"])
            w, h = be.size_of(im)
            b = it.get("box")
            crops.append(be.crop(im, [max(0.0, min(float(b[0]), w)), max(0.0, min(float(b[1]), h)), max(0.0, min(float(b[2]), w)), max(0.0, min(float(b[3]), h))] if b else None))
        bs = self.emb.cfg["batch_size"]
        for i in range(0, len(crops), bs):
            out += be.embed(crops[i:i + bs])
        self.n += len(items)
        return {"embeddings": [[round(x, 6) for x in v] for v in out], "dims": self.emb.dims, "info": self.emb.info()}

    def memory(self):
        try:
            import torch
            return {"vram_mb": round(torch.cuda.memory_allocated() / 1048576) if torch.cuda.is_available() else 0}
        except ImportError:
            return {"vram_mb": 0}

    def unload(self):
        self.emb = None
        try:
            import torch
            torch.cuda.empty_cache()
        except ImportError:
            pass
