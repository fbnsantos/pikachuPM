# -*- coding: utf-8 -*-
"""Comunicação com o PK: heartbeat (agent_poll) e despacho das respostas para os outros módulos.

Corre no processo filho do supervisor (--agent). Não executa trabalho pesado: isso é do pkagent_tasks,
em processos próprios. Uma excepção aqui nunca derruba o agente (contaria como crash → rollback).

Heartbeat pequeno: métricas, ocupação, trabalhos, release e eventos vão sempre; as partes que mudam pouco
(SLOW: pacotes, plugins, armazenamento, modelos, instalação, inventário, serviços, MinIO) vão só como digest
("digests": {parte: sha256}) e completas apenas quando o digest muda ou o PK as pede ("resend"). Um PK
que não responda "delta" recebe tudo em todos os heartbeats (compatível com PKs antigos).
"""
import os
import threading
import time

import pk_aiimage_agent as boot
import pkagent_djobs
import pkagent_executor
import pkagent_gpu
import pkagent_install
import pkagent_inventory
import pkagent_modelrt
import pkagent_models
import pkagent_monitor
import pkagent_objstore
import pkagent_packages
import pkagent_plugins
import pkagent_recipes
import pkagent_services
import pkagent_storage
import pkagent_tasks
import pkagent_updates

MODULE_VERSION = "7"
FEATURES = ["delta", "inventory", "maintenance", "reserve", "recipes", "jobs", "executor", "log_inc", "services", "objstore", "modelrt"]
SLOW = ("packages", "plugins", "storage", "models", "install", "inventory", "services", "objstore")


class Api:
    def __init__(self, url, token=None):
        self.url = url
        self.token = token

    def post(self, action, body, timeout=30, raw=False):
        return boot.http_post(self.url, action, body, self.token, timeout, raw)


class Agent:
    def __init__(self, cfg):
        self.cfg = cfg
        self.objstore = pkagent_objstore.Health()
        self.api = Api(cfg["api_url"], cfg["token"])
        self.metrics = pkagent_monitor.Metrics()
        self.inventory = pkagent_inventory.Inventory(self.metrics.gpu)
        self.stop = threading.Event()
        self.fast = threading.Event()   # o PK tem alguém a correr modelos aqui: via rápida ligada
        self.delta = False     # o PK aceita digests em vez das partes completas
        self.sent = {}         # parte → digest que o PK já tem
        self.last_recover = 0
        self.offline_since = None   # 1.ª falha de ligação seguida (reconciliação das tarefas ao voltar)

    def slow_parts(self):
        inv, isha = self.inventory.get()
        parts = {"packages": pkagent_packages.report(), "plugins": pkagent_plugins.report(), "storage": pkagent_storage.report(),
                 "models": pkagent_models.report(), "install": pkagent_install.report(), "inventory": inv,
                 "services": pkagent_services.report(self.cfg), "objstore": self.objstore.report()}
        dig = {k: (isha if k == "inventory" else pkagent_inventory.digest(v)) for k, v in parts.items()}
        return parts, dig

    def body(self, st, busy):
        b = dict(boot.host_info(), features=list(boot.FEATURES) + FEATURES, metrics=self.metrics.collect(), busy=busy,
                 jobs=pkagent_tasks.list_jobs(),
                 release={"current": st.get("current"), "current_sha": st.get("current_sha"),
                          "previous": st.get("previous"), "pending": (st.get("pending") or {}).get("version"),
                          "failed": sorted(st["failed"].keys()), "deferred": st.get("deferred")},
                 events=st["events"][-50:], maintenance=bool((st.get("maintenance") or {}).get("on")))
        inst = pkagent_recipes.report()
        if inst:
            b["installs"] = inst
        b["djobs"] = pkagent_djobs.report()
        mr = pkagent_modelrt.report()   # Model Runtime: pequeno e sempre actual (estado, VRAM, comandos por confirmar)
        if mr["models"] or mr["cmds"]:
            b["modelrt"] = mr
        sr = pkagent_services.results()
        if sr:
            b["service_results"] = sr
        b["djobs_cap"] = pkagent_djobs.capacity((b["metrics"] or {}).get("gpus"), self.cfg)
        if self.offline_since:
            b["djobs_reconnect"] = {"offline_secs": int(time.time() - self.offline_since)}
        parts, dig = self.slow_parts()
        b["digests"] = dig
        for k, v in parts.items():
            if not self.delta or self.sent.get(k) != dig[k]:
                b[k] = v
        return b

    def after(self, b, r):
        """Regista o que o PK passou a ter (só se ele confirmar o modo delta) e o que pediu de novo."""
        self.delta = bool(r.get("delta"))
        if not self.delta:
            self.sent = {}
            return
        for k in SLOW:
            if k in b:
                self.sent[k] = b["digests"][k]
        for k in r.get("resend") or []:
            self.sent.pop(k, None)
        if r.get("inventory_refresh"):
            self.inventory.get(force=True)
            self.sent.pop("inventory", None)
        mt = r.get("maintenance")
        if isinstance(mt, dict):
            new = {"on": bool(mt.get("on")), "note": str(mt.get("note") or "")[:200]}
            if (boot.load_state().get("maintenance") or {"on": False, "note": ""}) != new:
                with boot.state_tx() as s:
                    s["maintenance"] = new
                boot.log("Modo de manutenção %s no PK%s" % ("activado" if new["on"] else "desactivado", ": " + new["note"] if new["note"] else ""))

    def handle(self, r, busy):
        # registos incrementais: o PK diz até onde tem cada um (o próximo heartbeat envia só o resto)
        pkagent_tasks.LOG_INC["on"] = bool(r.get("log_inc"))
        if isinstance(r.get("log_ack"), dict):
            pkagent_tasks.log_ack(r["log_ack"])
        if r.get("service_ack"):
            pkagent_services.ack(r["service_ack"])
        if isinstance(r.get("objstore"), dict):   # MinIO: endereço de saúde e parâmetros (nunca credenciais)
            o = r["objstore"]
            pkagent_objstore.save_settings({"enabled": bool(o.get("enabled")), "health": str(o.get("health") or "")[:300],
                                            "part_mb": int(o.get("part_mb") or 64), "cache_gb": int(o.get("cache_gb") if o.get("cache_gb") is not None else 50),
                                            "verify_tls": 1 if o.get("verify_tls", 1) else 0})
        if r.get("service_actions") and pkagent_services.handle(r["service_actions"], self.cfg):
            boot.log("Reinício do agente pedido pelo PK (os trabalhos continuam a correr).")
            raise SystemExit(boot.EXIT_RESTART)   # o supervisor arranca o agente de novo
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
        if isinstance(r.get("model_settings"), dict):
            pkagent_modelrt.set_settings(r["model_settings"])
        if r.get("model_ack"):
            pkagent_modelrt.ack(r["model_ack"])
        if r.get("model_cmds"):
            pkagent_modelrt.receive(r["model_cmds"], self.cfg.get("release_pubkey"))
        if r.get("model_fast"):
            self.fast.set()
        if r.get("install_ack"):
            pkagent_recipes.ack(r["install_ack"])
        if r.get("installs"):
            pkagent_recipes.receive(r["installs"], self.cfg.get("release_pubkey"))
        # Job Manager: confirmações e paragens antes das ofertas novas (libertam capacidade)
        if r.get("job_ack"):
            pkagent_djobs.ack(r["job_ack"])
        if r.get("job_abort"):
            pkagent_djobs.abort(r["job_abort"])
        if r.get("job_cancel"):
            pkagent_djobs.cancel(r["job_cancel"])
        if r.get("job_offers"):
            pkagent_djobs.receive(r["job_offers"], self.metrics.gpus(), self.cfg)
        if r.get("release"):
            pkagent_updates.handle_offer(self.api, self.cfg, r["release"], busy)

    def fast_loop(self):
        """Via rápida dos modelos: enquanto o PK disser que há quem espere por inferências, troca só pedidos e resultados
        (agent_models), de segundo a segundo ou mal um acabe. O heartbeat normal continua igual; em repouso isto não corre."""
        while not self.stop.is_set():
            if not self.fast.wait(5):
                continue
            pkagent_modelrt.finished.clear()
            try:
                r = self.api.post("agent_models", {"cmds": pkagent_modelrt.cmds_report()})
                if r.get("model_ack"):
                    pkagent_modelrt.ack(r["model_ack"])
                if r.get("model_cmds"):
                    pkagent_modelrt.receive(r["model_cmds"], self.cfg.get("release_pubkey"))
                if not r.get("model_fast"):
                    self.fast.clear()
                    continue
            except Exception:   # sem ligação, revogado ou PK antigo: o heartbeat trata disso e volta a ligar a via rápida
                self.fast.clear()
                continue
            self.stop.wait(0.2)                       # junta os que acabam quase ao mesmo tempo
            pkagent_modelrt.finished.wait(0.8)

    def recover(self):
        """Trabalhos cujo monitor terminou (reinício do servidor, OOM, kill): retoma o monitor do processo que
        continua vivo ou fecha o registo com o código que o processo deixou."""
        self.last_recover = time.time()
        try:
            pkagent_tasks.recover()
        except Exception as e:   # nunca derruba o agente
            boot.log("Recuperação dos trabalhos falhou (%s: %s)" % (type(e).__name__, e))

    def run(self):
        boot.log("Agente v%s ligado a %s" % (boot.VERSION, self.api.url))
        self.metrics.cpu_pct()
        pkagent_install.check_unit()
        pkagent_storage.ensure_dirs()
        self.recover()
        pkagent_modelrt.start(self.cfg, self.metrics.gpus)
        threading.Thread(target=self.fast_loop, daemon=True, name="modelfast").start()
        interval, backoff = 5, 5
        ppid = os.getppid()
        while not self.stop.wait(interval):
            if os.getppid() != ppid:   # supervisor morreu (KillMode=process): não ficar órfão a duplicar o agente
                boot.log("Supervisor terminou — o agente também termina.")
                return
            if time.time() - self.last_recover >= 60:   # também sem ligação ao PK
                self.recover()
            try:
                st = boot.load_state()
                busy = pkagent_tasks.busy_info(self.metrics)
                b = self.body(st, busy)
                r = self.api.post("agent_poll", b)
                backoff = 5
                if self.offline_since:
                    boot.log("Ligação ao PK restabelecida após %ss — tarefas reconciliadas." % int(time.time() - self.offline_since))
                    self.offline_since = None
                interval = max(5, min(300, int(r.get("interval") or 30)))   # 5 s: o PK tem tarefas interactivas
                self.after(b, r)
                self.handle(r, busy)
                pkagent_storage.housekeeping()
                if pkagent_modelrt.active():
                    interval = min(interval, 5)   # comandos/inferências de modelos: respostas rápidas ao PK
                if pkagent_recipes.running() or b.get("installs"):
                    interval = min(interval, 5)   # progresso das instalações chega depressa ao PK
                elif b.get("djobs") or r.get("job_offers"):
                    interval = min(interval, 10)  # tarefas: renova o lease e reporta o progresso
            except boot.Revoked as e:
                boot.log("Acesso revogado pelo PK (%s). Emparelha de novo para voltar a ligar." % e)
                raise SystemExit(boot.EXIT_REVOKED)
            except (RuntimeError, OSError, ValueError) as e:
                boot.log("Sem ligação ao PK (%s). Nova tentativa em %ss… (as tarefas em curso continuam)" % (e, backoff))
                self.offline_since = self.offline_since or time.time()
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
              pkagent_packages, pkagent_plugins, pkagent_install, pkagent_inventory, pkagent_gpu, pkagent_recipes, pkagent_djobs, pkagent_modelrt,
              pkagent_executor, pkagent_services, pkagent_objstore):
        if hasattr(m, "selftest"):
            m.selftest()
