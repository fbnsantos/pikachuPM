# -*- coding: utf-8 -*-
"""O agente: interpretar → planear → (aprovação) → executar passo a passo → reflectir → rever o plano ou terminar.

O agente não executa nada por si: pede ao PK o passo «s3» do plano aprovado (pk.call("tool", step="s3")) e observa o resultado. Não recebe credenciais,
nem caminhos, nem comandos. Estado = dict JSON gravado no PK depois de cada nó; repetir um passo devolve a chamada já feita, por isso retomar é seguro.
Limites: o PK recusa o que os passe ({"limit": …}) e o agente termina com o que tem."""
import time

import ag_plan as P
from ag_graph import END, Graph


class Cancelled(Exception):
    pass


class Stopping(Exception):
    pass


class PkError(Exception):
    """O PK recusou o pedido (4xx)."""


class Agent:
    def __init__(self, pk, ctx, engine, sleep=time.sleep, poll=(2, 15)):
        self.pk, self.ctx, self.engine, self.sleep, self.poll = pk, ctx, engine, sleep, poll
        self.events, self.info = [], None

    # ── canal ──
    def call(self, op, **kw):
        if self.ctx.stopping:
            raise Stopping()
        r = self.pk.call(op, **kw)
        if r.get("cancel"):
            raise Cancelled()
        return r

    def log(self, kind, msg, level="info", **data):
        self.ctx.log("[%s] %s" % (kind, msg))
        self.events.append({"kind": kind, "level": level, "message": str(msg)[:1000], "data": data or None})

    def flush(self):
        if self.events:
            ev, self.events = self.events[:200], self.events[200:]
            self.call("log", events=ev)

    def after(self, node, st):
        if node == "finish":   # o PK já fechou a execução
            return
        self.call("checkpoint", state=st, node=st["node"] if st["node"] != END else node)
        self.flush()

    def wait(self, op, **kw):
        """Repete o pedido até a chamada terminar (a tarefa corre noutro processo ou servidor)."""
        gap = self.poll[0]
        while True:
            r = self.call(op, **kw)
            if "call" not in r or r["call"]["status"] in ("done", "failed", "cancelled"):
                return r
            t = time.time() + gap
            while time.time() < t:
                if self.ctx.stopping:
                    raise Stopping()
                self.sleep(min(1, gap))
            gap = min(self.poll[1], gap * 1.5)

    # ── grafo ──
    def graph(self):
        g = Graph("interpret")
        g.add("interpret", self.n_interpret, lambda s: "plan", ["plan"])
        g.add("plan", self.n_plan, lambda s: "finish" if s.get("stop") else "gate", ["gate", "finish"])
        g.add("gate", self.n_gate, lambda s: {"approved": "act", "rejected": "interpret"}.get(s["plan_status"], END), ["act", "interpret", END])
        g.add("act", self.n_act, lambda s: "finish" if s.get("limit") else "act" if s["i"] < len(s["plan"]["steps"]) else "reflect", ["act", "reflect", "finish"])
        g.add("reflect", self.n_reflect, lambda s: "plan" if s.get("next") else "finish", ["plan", "finish"])
        g.add("finish", self.n_finish, lambda s: END, [END])
        return g

    def run(self):
        self.info = self.call("start", engine=self.engine.name)
        st = self.info.get("checkpoint") or {"v": 1, "node": None, "history": []}
        st["obs"] = st.get("obs") or {}
        pl = self.info.get("plan")
        for p in (pl and pl["plan"], st.get("plan"), st.get("next")):   # no PHP, {} volta como []
            for s in (p["steps"] if isinstance(p, dict) else []):
                s["args"] = s.get("args") or {}
        if st.get("node") in (END, "finish") or (pl and st.get("rev") != pl["rev"]):
            # à espera de aprovação, falhada e retomada, ou morreu entre gravar o plano e o checkpoint: recomeça no plano actual (os passos feitos não se repetem)
            st.pop("limit", None)
            st["node"] = "gate" if pl else None
            if pl:
                st["history"] = [h for h in st["history"] if h["plan"] != pl["rev"]]
                self.adopt(st, pl)
        self.log("engine", "motor %s; %s" % (self.engine.name, "a retomar em «%s»" % st["node"] if st.get("node") else "execução nova"))
        try:
            self.engine.run(self.graph(), st, self.after)
        except (Cancelled, Stopping):
            raise
        except Exception as e:
            self.log("engine", "%s: %s" % (type(e).__name__, e), "error")
            self.flush()
            raise
        self.flush()
        return st

    def adopt(self, st, pl):
        for s in pl["plan"]["steps"]:
            s["args"] = s.get("args") or {}
        st.update(plan=pl["plan"], rev=pl["rev"], plan_status=pl["status"], i=0, obs={}, next=None, stop=None)

    # ── nós ──
    def n_interpret(self, st):
        st["intent"] = P.interpret(self.info)
        names = [c["name"] for c in self.info["classes"] if c["id"] in st["intent"]["classes"]]
        self.log("interpret", "classes: %s; pedido: %s" % (", ".join(names) or "nenhuma reconhecida", ", ".join(k for k in P.INTENTS if st["intent"][k]) or "sem operação explícita"), intent=st["intent"])

    def think(self, st):
        """Plano escrito pelo VLM; até 2 tentativas, a segunda com os erros da primeira. → resposta do PK ao plano, ou None se terminou."""
        errs = None
        for n in (1, 2):
            r = self.wait("think", prompt=P.vlm_prompt(self.info, st["history"], errs), n=n)
            if r.get("limit"):
                return r
            c = r.get("call") or {}
            if c.get("status") != "done":
                raise P.PlanError("o VLM não respondeu: %s" % (c.get("error") or r.get("error") or c.get("status")))
            try:
                plan = P.parse_json(c["result"]["text"])
            except P.PlanError as e:
                errs = [str(e)]
                continue
            if plan.get("finish") and st["history"]:
                return {"finish": str(plan.get("summary") or "")[:500]}
            r = self.call("plan", plan=plan, planner="vlm")
            if not r.get("errors"):
                return r
            errs = r["errors"]
            self.log("plan", "plano do VLM recusado (tentativa %d): %s" % (n, "; ".join(errs)), "warn")
        raise P.PlanError("o VLM não conseguiu um plano válido: %s" % "; ".join(errs))

    def n_plan(self, st):
        st["stop"] = None
        mode, nxt, r = self.info["planner"], st.get("next"), None
        st["next"] = None
        if mode == "vlm" or (mode == "auto" and self.info.get("has_vlm")):
            try:
                r = self.think(st)
            except P.PlanError as e:
                if mode == "vlm":
                    st["stop"] = {"error": str(e)}
                    return
                self.log("plan", "%s; uso as regras" % e, "warn")
        if r is None:
            try:
                plan = nxt if isinstance(nxt, dict) else P.rule_plan(self.info, st["intent"]) if not st["history"] or st.get("plan_status") == "rejected" else None
            except P.PlanError as e:
                st["stop"] = {"error": str(e)}
                return
            if plan is None:
                st["stop"] = {"ok": True}
                return
            r = self.call("plan", plan=plan, planner="rules")
            if r.get("errors"):
                st["stop"] = {"error": "plano recusado: " + "; ".join(r["errors"])}
                return
        if "finish" in r:
            self.log("plan", "o planeador deu o trabalho por terminado: " + r["finish"])
            st["stop"] = {"ok": True}
        elif r.get("limit"):
            self.log("limit", r["error"], "warn")
            st["stop"] = {"ok": True, "limit": r["error"]} if st["history"] else {"error": r["error"]}
        else:
            self.adopt(st, r["plan"])
            self.log("plan", "plano %d: %s" % (st["rev"], st["plan"]["summary"]))

    def n_gate(self, st):
        pl = self.info.get("plan")
        if pl and pl["rev"] == st["rev"] and st["plan_status"] == "pending":
            st["plan_status"] = pl["status"]
        if st["plan_status"] == "pending":
            self.log("plan", "plano %d à espera de aprovação: o motor pára e continua depois da decisão" % st["rev"])

    def n_act(self, st):
        s = st["plan"]["steps"][st["i"]]
        dep = [(r, st["obs"].get(P.REF.match(r).group(2)) if not P.REF.match(r).group(1) else {"status": "done"}) for r in P.refs(s)]
        dead = [r for r, o in dep if not o or o["status"] != "done" or P.empty(o.get("result"))]
        if dead and len(dead) == len(dep):   # nada com que trabalhar: não se gasta um pedido
            o = {"status": "skipped", "error": "%s sem resultados" % ", ".join(dead)}
        else:
            self.log("step", "%s %s: %s" % (s["id"], s["tool"], s.get("why") or ""), args=s["args"])
            self.flush()
            r = self.wait("tool", step=s["id"])
            if r.get("limit"):
                self.log("limit", r["error"], "warn")
                st["limit"] = r["error"]
                return
            c = r.get("call") or {"status": "failed", "error": r.get("error")}
            o = {"status": c["status"], "result": c.get("result"), "error": c.get("error"), "job": c.get("job_uuid")}
        st["obs"][s["id"]] = o
        st["history"].append({"plan": st["rev"], "step": s["id"], "tool": s["tool"], "status": o["status"], "result": o.get("result"), "error": o.get("error")})
        st["i"] += 1
        self.log("observe", "%s %s: %s" % (s["id"], o["status"], o.get("error") or o.get("result")), "info" if o["status"] == "done" else "warn")
        self.ctx.progress(100.0 * st["i"] / len(st["plan"]["steps"]), "plano %d, passo %d/%d" % (st["rev"], st["i"], len(st["plan"]["steps"])), force=True)

    def n_reflect(self, st):
        st["next"] = None
        bad = [k for k, o in st["obs"].items() if o["status"] != "done" or P.empty(o.get("result"))]
        if not bad:
            self.log("reflect", "todos os passos deram resultados")
            return
        if any(o["status"] == "cancelled" for o in st["obs"].values()):
            self.log("reflect", "uma pessoa interrompeu uma etapa: não insisto")
            return
        if st["rev"] >= self.info["limits"]["max_iterations"] + 40:
            return
        if self.info["planner"] != "rules" and self.info.get("has_vlm"):
            st["next"] = P.revise(self.info, st["plan"], st["rev"], st["obs"]) or True   # o VLM decide; as regras ficam de reserva
        else:
            st["next"] = P.revise(self.info, st["plan"], st["rev"], st["obs"])
        self.log("reflect", "passos sem resultado: %s; %s" % (", ".join(bad), "vou rever o plano" if st["next"] else "não há revisão automática possível"), "warn")

    def n_finish(self, st):
        h = st["history"]
        stop = st.get("stop") or {}
        saved = sum((x.get("result") or {}).get("saved", 0) for x in h if x["tool"] == "propose")
        imgs = sum((x.get("result") or {}).get("images", 0) for x in h if x["tool"] == "propose")
        lim = st.get("limit") or stop.get("limit")
        now = [x for x in h if x["plan"] == st.get("rev")] or h   # o que conta é o último plano: uma etapa repetida com sucesso apaga a falha antiga
        fails = [x for x in now if x["status"] == "failed"]
        halt = [x for x in now if x["status"] == "cancelled"]
        err = stop.get("error") or lim or (("%s falhou: %s" % (fails[-1]["tool"], fails[-1]["error"])) if fails else None) or (("%s: etapa interrompida por uma pessoa" % halt[-1]["tool"]) if halt else None)
        done = [x for x in h if x["status"] == "done"]
        status = "failed" if not done else "partial" if err else "done"
        lines = [P.report(h, saved, imgs)]
        lines += ["Plano %d, %s (%s): %s" % (x["plan"], x["step"], x["tool"], x.get("error") or x.get("result")) for x in h]
        st["outcome"] = status
        self.log("finish", lines[0])
        self.flush()
        self.call("finish", status=status, summary="\n".join(lines)[:4000], error=err)
