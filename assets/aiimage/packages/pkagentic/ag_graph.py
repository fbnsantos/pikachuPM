# -*- coding: utf-8 -*-
"""Interface do grafo do agente, independente da framework.

O agente (ag_agent.py) só conhece Graph: nós (funções que alteram o estado, um dict serializável em JSON) e rotas (funções que dizem o nó seguinte).
Quem percorre o grafo é um motor:
  builtin    só biblioteca padrão; está sempre disponível
  langgraph  LangGraph (StateGraph), se estiver instalado no ambiente (receita «langgraph»)
Os dois têm o mesmo contrato: começam em state["node"] (retoma) ou na entrada, chamam after(nó, estado) depois de cada nó (checkpoint, cancelamento)
e param em END. O checkpoint é nosso e igual nos dois: uma execução começada num motor pode continuar no outro.
Outra framework: herdar de GraphEngine e registar em ENGINES."""

END = "__end__"


class GraphError(Exception):
    pass


class Graph:
    def __init__(self, entry):
        self.entry, self.nodes, self.routes, self.targets = entry, {}, {}, {}

    def add(self, name, fn, route, targets):
        """route(state) → um dos targets (ou END)"""
        self.nodes[name], self.routes[name], self.targets[name] = fn, route, tuple(targets)
        return self

    def check(self):
        for n in [self.entry] + [t for ts in self.targets.values() for t in ts if t != END]:
            if n not in self.nodes:
                raise GraphError("nó desconhecido: %s" % n)
        return self

    def start(self, state):
        n = state.get("node") or self.entry
        if n != END and n not in self.nodes:
            raise GraphError("checkpoint com um nó desconhecido: %s" % n)
        return n

    def step(self, name, state, after):
        """Um nó: executa, escolhe o seguinte, grava-o no estado e avisa. Comum a todos os motores."""
        self.nodes[name](state)
        nxt = self.routes[name](state)
        if nxt != END and nxt not in self.targets[name]:
            raise GraphError("rota inválida: %s → %s" % (name, nxt))
        state["node"] = nxt
        after(name, state)
        return nxt


class GraphEngine:
    name = "?"

    def run(self, graph, state, after, max_steps=1000):
        raise NotImplementedError


class BuiltinEngine(GraphEngine):
    name = "builtin"

    def run(self, graph, state, after, max_steps=1000):
        node = graph.check().start(state)
        for _ in range(max_steps):
            if node == END:
                return state
            node = graph.step(node, state, after)
        if node == END:
            return state
        raise GraphError("o grafo passou %d passos sem terminar" % max_steps)


class LangGraphEngine(GraphEngine):
    name = "langgraph"

    def __init__(self):
        try:
            from langgraph.errors import GraphRecursionError
            from langgraph.graph import END as LG_END, START, StateGraph
        except ImportError as e:
            raise GraphError("LangGraph não está instalado neste ambiente (receita «langgraph»): %s" % e)
        self.lg = (StateGraph, START, LG_END, GraphRecursionError)

    def run(self, graph, state, after, max_steps=1000):
        from typing import TypedDict
        StateGraph, START, LG_END, RecursionErr = self.lg
        graph.check()

        class S(TypedDict):
            s: dict

        def node(name):
            def fn(st):
                s = st["s"]
                graph.step(name, s, after)
                return {"s": s}
            return fn
        b = StateGraph(S)
        for n in graph.nodes:
            b.add_node(n, node(n))
        go = lambda st: LG_END if st["s"].get("node") == END else st["s"]["node"]
        state["node"] = graph.start(state)
        b.add_conditional_edges(START, go, {**{n: n for n in graph.nodes}, LG_END: LG_END})
        for n in graph.nodes:
            b.add_conditional_edges(n, go, {**{t: t for t in graph.targets[n] if t != END}, LG_END: LG_END})
        try:
            out = b.compile().invoke({"s": state}, {"recursion_limit": max_steps})
        except RecursionErr:
            raise GraphError("o grafo passou %d passos sem terminar" % max_steps)
        return out["s"]


ENGINES = {"builtin": BuiltinEngine, "langgraph": LangGraphEngine}


def make_engine(name):
    if name not in ENGINES:
        raise GraphError("motor desconhecido: %s" % name)
    return ENGINES[name]()
