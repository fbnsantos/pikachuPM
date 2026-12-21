# -*- coding: utf-8 -*-
"""Adaptador do Model Runtime para VLMs (tarefa caption: pergunta livre sobre uma imagem, resposta em texto). O Agentic Labeling usa o lote pkvlm.batch."""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import vlm_core as core             # noqa: E402
from pkmodel import ModelPlugin     # noqa: E402


class Vlm(ModelPlugin):
    def load(self, ctx):
        self.eng = core.Engine(core.make_backend(ctx.params or {}, ctx.model_dir, ctx.device), ctx.params)

    def predict(self, task, inputs, ctx):
        if task != "caption":
            raise ValueError("tarefa desconhecida: %s" % task)
        return {"text": self.eng.be.ask(self.eng.be.open(inputs["image"]["path"]), inputs.get("question") or "Describe this image.", self.eng.cfg, inputs.get("max_new_tokens") or 256)}

    def unload(self):
        self.eng = None
