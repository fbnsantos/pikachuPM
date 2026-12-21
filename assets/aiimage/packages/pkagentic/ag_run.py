# -*- coding: utf-8 -*-
"""Entradas do pacote no Job Manager: run (motor próprio) e run_langgraph (LangGraph num venv). O trabalho não leva parâmetros: a execução,
o plano, os limites e o checkpoint estão no PK, ligados a esta tarefa."""
import random
import time
import urllib.error

from ag_agent import Agent, Cancelled, PkError, Stopping
from ag_graph import make_engine

RETRY_S = 1800   # PK em baixo ou ocupado: insistir até 30 min antes de falhar (a execução retoma-se depois)


class Pk:
    """Canal com o PK (agent_agentic), autenticado pelo agente do servidor. O token fica aqui dentro: nem o agente nem os modelos o vêem."""
    def __init__(self, ctx):
        import pkagent_objstore as obj
        cl = obj.Client(run_id=ctx.run_id)
        self._post = lambda body: obj.boot.http_post(cl.url, "agent_agentic", dict(body, run_id=ctx.run_id), cl.token, timeout=300)
        self.ctx = ctx

    def call(self, op, **kw):
        t0, n = time.time(), 0
        while True:
            try:
                return self._post(dict(kw, op=op))
            except (urllib.error.URLError, OSError) as e:
                err = e
            except RuntimeError as e:   # "HTTP 409 mensagem"
                p = str(e).split(" ", 2)
                if len(p) < 2 or not (p[1] == "429" or p[1].startswith("5")):
                    raise PkError(p[2] if len(p) > 2 else str(e))
                err = e
            if time.time() - t0 > RETRY_S:
                raise PkError("PK inacessível: %s" % err)
            n += 1
            t = time.time() + min(60, 2 ** n) * (0.7 + random.random() * 0.6)
            while time.time() < t:
                if self.ctx.stopping:
                    raise Stopping()
                time.sleep(0.5)


def _run(ctx, engine, pk=None):
    a = Agent(pk or Pk(ctx), ctx, make_engine(engine))
    try:
        st = a.run()
    except Cancelled:
        ctx.log("cancelada no PK")
        return {"status": "cancelled"}
    except Stopping:
        ctx.log("interrompida: o checkpoint está no PK")
        return {"status": "interrupted"}
    return {"status": st.get("outcome") or "awaiting"}


def run(params, ctx):
    return _run(ctx, "builtin")


def run_langgraph(params, ctx):
    return _run(ctx, "langgraph")
