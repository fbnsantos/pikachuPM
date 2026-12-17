# -*- coding: utf-8 -*-
"""Reinício de serviços autorizados, a pedido do PK.

Só os serviços desta lista fixa podem ser reiniciados — o PK nunca envia comandos, só o identificador:
  * agent               — o próprio agente (o supervisor arranca-o de novo; os trabalhos continuam: correm em
                          processos próprios e são retomados pelo pkagent_tasks.recover);
  * docker, containerd, nvidia-persistenced — serviços systemd, com `sudo -n systemctl restart <unit>`.
Os serviços de sistema só ficam autorizados se o administrador DO SERVIDOR os puser em agent.json:
    "allow_services": ["docker"]
(ou `pk_aiimage_worker.py services --allow docker`). O Docker não é reiniciado com contentores a correr, salvo
pedido explícito ("force") — e nunca com contentores de trabalhos do agente.

O pedido tem um id do PK; o resultado fica em services.json e é reportado (service_results) até o PK confirmar
(service_ack) — repetir o pedido (resposta perdida) não reinicia duas vezes.
"""
import json
import os
import subprocess
import time

import pk_aiimage_agent as boot
import pkagent_tasks

SERVICES = {
    "agent": {"title": "Agente PK", "unit": None},
    "docker": {"title": "Docker", "unit": "docker"},
    "containerd": {"title": "containerd", "unit": "containerd"},
    "nvidia-persistenced": {"title": "NVIDIA Persistence Daemon", "unit": "nvidia-persistenced"},
}
_active = {"at": 0, "v": {}}


def _file():
    return os.path.join(boot.CONFIG_DIR, "services.json")


def _load():
    try:
        with open(_file()) as f:
            d = json.load(f)
        return d if isinstance(d.get("results"), dict) else {"results": {}}
    except (OSError, ValueError, AttributeError):
        return {"results": {}}


def _save(d):
    boot.atomic_write(_file(), json.dumps(d))


def allowed(cfg):
    extra = (cfg or {}).get("allow_services") or []
    return ["agent"] + [s for s in SERVICES if s != "agent" and s in extra]


def _is_active(unit):
    try:
        p = subprocess.run(["systemctl", "is-active", unit], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                           universal_newlines=True, timeout=5)
        return p.stdout.strip() or "unknown"
    except (OSError, subprocess.SubprocessError):
        return None


def report(cfg):
    """[{id, title, allowed, state}] — estado dos serviços autorizados (no máximo a cada 60 s)."""
    ok = allowed(cfg)
    if time.time() - _active["at"] >= 60:
        _active["v"] = {s: _is_active(SERVICES[s]["unit"]) for s in ok if SERVICES[s]["unit"]}
        _active["at"] = time.time()
    return [{"id": s, "title": SERVICES[s]["title"], "allowed": s in ok,
             "state": "active" if s == "agent" else _active["v"].get(s)} for s in SERVICES]


def results():
    d = _load()
    changed = False
    for r in d["results"].values():   # reinício do agente: só fica "done" quando o agente novo arranca
        if r.get("status") == "restarting" and r.get("pid") != os.getpid():
            r.update(status="done", detail="agente reiniciado (pid %d)" % os.getpid(), ended=int(time.time()))
            changed = True
    if changed:
        _save(d)
    return [dict(v, id=int(k)) for k, v in d["results"].items() if not v.get("acked") and v.get("status") != "restarting"]


def ack(ids):
    d = _load()
    now = int(time.time())
    for i in ids or []:
        r = d["results"].get(str(i))
        if r:
            r["acked"] = now
    d["results"] = {k: v for k, v in d["results"].items() if not v.get("acked") or now - v["acked"] < 86400}
    _save(d)


def _our_containers():
    return [j for j in pkagent_tasks.all_jobs() if j.get("status") in ("running", "starting") and (j.get("runtime") or {}).get("type") == "docker"]


def _sudo(argv, timeout):
    argv = argv if os.geteuid() == 0 else ["sudo", "-n"] + argv
    p = subprocess.run(argv, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, universal_newlines=True, timeout=timeout)
    if p.returncode:
        out = p.stdout.strip()[-300:]
        if "password is required" in out:
            out = "o sudo pede password: configura sudo sem password para `systemctl restart` deste serviço"
        raise RuntimeError(out or "código %d" % p.returncode)


def handle(actions, cfg):
    """Executa os pedidos novos. Devolve True se o agente deve reiniciar-se agora."""
    d = _load()
    restart = False
    for a in (actions or [])[:5]:
        if not isinstance(a, dict) or not isinstance(a.get("id"), int):
            continue
        key = str(a["id"])
        if key in d["results"]:
            continue   # já tratado (resposta perdida): o resultado é reenviado
        svc = str(a.get("service") or "")
        r = {"service": svc, "at": int(time.time())}
        if svc not in SERVICES:
            r.update(status="refused", detail="serviço desconhecido")
        elif svc not in allowed(cfg):
            r.update(status="refused", detail="não autorizado neste servidor (agent.json → allow_services)")
        elif svc == "agent":
            r.update(status="restarting", detail="a reiniciar o agente", pid=os.getpid())
            restart = True
        else:
            try:
                if svc in ("docker", "containerd"):
                    ours = _our_containers()
                    if ours:
                        raise RuntimeError("%d trabalho(s) do agente em contentores a correr — reiniciar interrompia-os" % len(ours))
                    if svc == "docker" and not a.get("force"):
                        p = subprocess.run(["docker", "ps", "-q"], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, universal_newlines=True, timeout=20)
                        n = len(p.stdout.split()) if p.returncode == 0 else 0
                        if n:
                            raise RuntimeError("%d contentor(es) a correr: repete com \"forçar\" para os interromper" % n)
                _sudo(["systemctl", "restart", SERVICES[svc]["unit"]], 180)
                r.update(status="done", detail="%s reiniciado (%s)" % (svc, _is_active(SERVICES[svc]["unit"]) or "?"))
                _active["at"] = 0
            except (OSError, subprocess.SubprocessError, RuntimeError) as e:
                r.update(status="failed", detail=str(e)[:300])
        r["ended"] = int(time.time()) if r["status"] != "restarting" else None
        d["results"][key] = r
        boot.log("Serviço %s: %s — %s" % (svc, r["status"], r["detail"]))
    _save(d)
    return restart


def selftest():
    assert allowed({"allow_services": ["docker", "rm -rf", "agent"]}) == ["agent", "docker"]
    assert allowed({}) == ["agent"]
