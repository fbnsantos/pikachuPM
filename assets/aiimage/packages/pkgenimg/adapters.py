# -*- coding: utf-8 -*-
"""Adaptador do Model Runtime (tarefa other: uma imagem e uma instrução → pré-visualização pequena). Para gerar imagens a sério usa-se o lote pkgenimg.batch."""
import base64
import os
import sys
import tempfile

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import genimg_core as core          # noqa: E402
from pkmodel import ModelPlugin     # noqa: E402


class ImageEdit(ModelPlugin):
    def load(self, ctx):
        self.eng = core.Engine(core.make_backend(ctx.params or {}, ctx.model_dir, ctx.device), ctx.params)

    def predict(self, task, inputs, ctx):
        if task != "other":
            raise ValueError("tarefa desconhecida: %s" % task)
        be = self.eng.be
        res = self.eng.edit(be.open(inputs["image"]["path"]), inputs["prompt"], int(inputs.get("seed") or 0))
        fd, p = tempfile.mkstemp(suffix=".jpg")
        os.close(fd)
        try:
            be.save(res, p, 512)
            with open(p, "rb") as f:
                b = base64.b64encode(f.read()).decode()
        finally:
            os.unlink(p)
        w, h = be.size(res)
        return {"preview_jpeg_b64": b, "width": w, "height": h}

    def unload(self):
        self.eng = None
