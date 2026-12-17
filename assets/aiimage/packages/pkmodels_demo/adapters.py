# -*- coding: utf-8 -*-
"""Adaptadores de demonstração do Model Runtime. Só biblioteca padrão. Copia e adapta para um modelo real:
as bibliotecas pesadas (torch, onnxruntime…) importam-se DENTRO de load(), no ambiente do modelo (venv/Docker)."""
import os
import time

from pkmodel import ModelPlugin


class TextStats(ModelPlugin):
    """task "text": {"text": str, "fail": bool?} → {"chars", "words", "lines", "upper", "load_id"}"""

    def load(self, ctx):
        self.calls = 0
        delay = float(ctx.params.get("load_delay_s", 0))
        if delay:
            ctx.log("a simular carregamento (%.1fs)…" % delay)
            time.sleep(delay)
        with open(ctx.weight("vocab.txt")) as f:       # os "pesos": um ficheiro de texto verificado pelo agente
            self.vocab = {l.strip() for l in f if l.strip()}
        self.load_id = os.getpid()

    def predict(self, task, inputs, ctx):
        if inputs.get("fail"):
            raise RuntimeError("falha pedida")
        t = inputs["text"]
        self.calls += 1
        return {"chars": len(t), "words": len(t.split()), "lines": t.count("\n") + 1, "upper": t.upper(),
                "known": sorted(w for w in set(t.lower().split()) if w in self.vocab), "load_id": self.load_id}

    def memory(self):
        return {"ram_mb": 1, "vram_mb": 0}

    def unload(self):
        self.vocab = None


class MeanColor(ModelPlugin):
    """task "other": {"image": imagem PPM/PGM} → {"width", "height", "mean": [r, g, b]}"""

    def predict(self, task, inputs, ctx):
        with open(inputs["image"]["path"], "rb") as f:
            data = f.read()
        parts = data.split(None, 4)
        magic, w, h, mx = parts[0], int(parts[1]), int(parts[2]), int(parts[3])
        body = data[len(data) - w * h * (3 if magic == b"P6" else 1):]
        if magic == b"P6":
            n = w * h
            mean = [sum(body[c::3]) / float(n) for c in range(3)]
        elif magic == b"P5":
            m = sum(body) / float(w * h)
            mean = [m, m, m]
        else:
            raise ValueError("só PPM (P6) ou PGM (P5)")
        return {"width": w, "height": h, "mean": [round(x, 2) for x in mean]}
