# -*- coding: utf-8 -*-
"""Comunicação com o PK: heartbeat (agent_poll) e despacho das respostas para os outros módulos.

Corre no processo filho do supervisor (--agent). Não executa trabalho pesado: isso é do pkagent_tasks,
em processos próprios. Uma excepção aqui nunca derruba o agente (contaria como crash → rollback).
"""
import os
import threading

import pk_aiimage_agent as boot
import pkagent_install
import pkagent_models
import pkagent_monitor
import pkagent_packages
import pkagent_plugins
import pkagent_storage
import pkagent_tasks
import pkagent_updates

MODULE_VERSION = "1"


class Api:
    def __init__(self, url, token=None):
        self.url = url
        self.token = token

    def post(self, action, body, timeout=30, raw=False):
        return boot.http_post(self.url, action, body, self.token, timeout, raw)


class Agent:
    def __init__(self, cfg):
        self.cfg = cfg
        self.api = Api(cfg["api_url"], cfg["token"])
        self.metrics = pkagent_monitor.Metrics()
        self.stop = threading.Event()

    def body(self, st, busy):
        return dict(boot.host_info(), features=boot.FEATURES, metrics=self.metrics.collect(), busy=busy,
                    jobs=pkagent_tasks.list_jobs(),
                    release={"current": st.get("current"), "current_sha": st.get("current_sha"),
                             "previous": st.get("previous"), "pending": (st.get("pending") or {}).get("version"),
                             "failed": sorted(st["failed"].keys()), "deferred": st.get("deferred")},
                    packages=pkagent_packages.report(), plugins=pkagent_plugins.report(),
                    storage=pkagent_storage.report(), models=pkagent_models.report(),
                    install=pkagent_install.report(), events=st["events"][-50:])

    def handle(self, r, busy):
        ack = set(r.get("ack_events") or [])
        cf = r.get("clear_failed")
        if ack or cf:
            with boot.state_tx() as s:
                s["events"] = [e for e in s["events"] if e["id"] not in ack]
                if cf:
                    s["failed"].pop(cf, None)
                    if s.get("deferred") == cf:
                        s["deferred"] = None
        if r.get("clear_pkg_failed"):
            pkagent_packages.clear_failed()
        pkagent_updates.confirm_health()
        if "packages" in r or "packages_wanted" in r:
            pkagent_packages.sync(self.api, r.get("packages") or [], r.get("packages_wanted"), self.cfg.get("release_pubkey"))
        if r.get("release"):
            pkagent_updates.handle_offer(self.api, self.cfg, r["release"], busy)

    def run(self):
        boot.log("Agente v%s ligado a %s" % (boot.VERSION, self.api.url))
        self.metrics.cpu_pct()
        pkagent_install.check_unit()
        pkagent_storage.ensure_dirs()
        interval, backoff = 5, 5
        ppid = os.getppid()
        while not self.stop.wait(interval):
            if os.getppid() != ppid:   # supervisor morreu (KillMode=process): não ficar órfão a duplicar o agente
                boot.log("Supervisor terminou — o agente também termina.")
                return
            try:
                st = boot.load_state()
                busy = pkagent_tasks.busy_info(self.metrics)
                r = self.api.post("agent_poll", self.body(st, busy))
                backoff = 5
                interval = max(10, min(300, int(r.get("interval") or 30)))
                self.handle(r, busy)
                pkagent_storage.housekeeping()
            except boot.Revoked as e:
                boot.log("Acesso revogado pelo PK (%s). Emparelha de novo para voltar a ligar." % e)
                raise SystemExit(boot.EXIT_REVOKED)
            except (RuntimeError, OSError, ValueError) as e:
                boot.log("Sem ligação ao PK (%s). Nova tentativa em %ss…" % (e, backoff))
                interval, backoff = backoff, min(backoff * 2, 120)
            except Exception as e:   # resposta inesperada: regista e continua (não conta como crash)
                boot.log("Erro inesperado no heartbeat (%s: %s)" % (type(e).__name__, e))
                interval, backoff = backoff, min(backoff * 2, 120)
            if (boot.load_state().get("pending") or {}).get("version") == boot.VERSION:
                interval = min(interval, 10)   # à espera de confirmar a saúde


def status_ping(cfg):
    return Api(cfg["api_url"], cfg["token"]).post("agent_poll", dict(boot.host_info(), status_only=1))


def selftest():
    """Chamado por pk_aiimage_agent.py --selftest: cada módulo verifica-se a si próprio."""
    for m in (pkagent_updates, pkagent_monitor, pkagent_tasks, pkagent_storage, pkagent_models,
              pkagent_packages, pkagent_plugins, pkagent_install):
        if hasattr(m, "selftest"):
            m.selftest()
