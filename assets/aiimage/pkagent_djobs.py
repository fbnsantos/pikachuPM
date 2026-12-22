# -*- coding: utf-8 -*-
"""Job Manager distribuído: tarefas atribuídas pelo PK e executadas por este agente.

A ligação é sempre iniciada pelo agente (heartbeat agent_poll). Em cada heartbeat o agente envia:
  "djobs":     o estado de cada execução que conhece e o PK ainda não confirmou (as activas vão sempre);
  "djobs_cap": capacidade (máx. de tarefas, quantas correm, GPUs livres, se aceita tarefas novas);
  "djobs_reconnect": {"offline_secs": N} enquanto não houver um heartbeat bem sucedido depois de uma falha.
e o PK responde com "job_offers" (atribuições), "job_cancel", "job_abort" (execução substituída ou desconhecida)
e "job_ack" (estados finais já guardados).

Cada atribuição tem um run_id (identificador da execução, 32 hex) além do UUID da tarefa: o PK só aceita
relatórios da execução actual, por isso uma execução antiga (p.ex. de antes de um retry) recebe job_abort em vez
de sobrepor o resultado. Tudo é idempotente: uma oferta repetida (resposta perdida, reenvio) com o mesmo run_id
não arranca outro processo, e os relatórios são reenviados até haver job_ack.

O tipo de uma tarefa é um plugin de um pacote aprovado e assinado no PK (pkagent_plugins): não há tarefas com
comandos livres. Cada execução corre como trabalho do pkagent_tasks, num processo próprio, por isso:
  * perder a ligação ao PK NÃO interrompe a tarefa — o agente nunca a pára por falta de heartbeat; o lease é só
    do lado do PK (passado o lease sem notícias marca-a "interrupted" e reconcilia quando o agente voltar);
  * reiniciar/actualizar o agente também não (o registo fica em djobs/<run_id>.json).
O tempo limite da tarefa é imposto aqui (pelo monitor do pkagent_tasks), não pelo PK. A execução em si é do
pkagent_executor: parâmetros validados pelo esquema do plugin, ambiente (python / venv / docker), reserva de
recursos com admissão (várias tarefas em simultâneo enquanto houver CPUs, memória e GPUs livres) e limites.
Parâmetros inválidos → "failed" com no_retry (repetir não adianta); recursos ou ambiente em falta → "rejected"
(o PK volta a pô-la na fila e tenta outro servidor).
"""
import json
import os
import re
import tempfile
import time

import pk_aiimage_agent as boot
import pkagent_executor
import pkagent_plugins
import pkagent_storage
import pkagent_tasks

UUID = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$")
RUN = re.compile(r"^[0-9a-f]{32}$")
REF_KINDS = ("s3", "path", "model", "dataset", "job", "url")
ACTIVE = ("accepted", "running")
FINAL = ("completed", "failed", "cancelled", "interrupted", "rejected")
KEEP_SECS = 7 * 86400       # registos confirmados pelo PK guardados (para recuperar checkpoints / auditoria)
START_GRACE = 120           # s que um trabalho pode ficar "starting" sem pid antes de contar como perdido
LOG_RUNNING, LOG_FINAL, RESULT_MAX = 3000, 60000, 200000
MAX_REPORTS = 30


def ddir():
    return os.path.join(boot.DATA_DIR, "djobs")


def rpath(run_id):
    return os.path.join(ddir(), run_id + ".json")


def _save(r):
    os.makedirs(ddir(), mode=0o700, exist_ok=True)
    fd, tmp = tempfile.mkstemp(prefix=".tmp-", dir=ddir())
    with os.fdopen(fd, "w") as f:
        json.dump(r, f)
    os.replace(tmp, rpath(r["run_id"]))


def _load(run_id):
    try:
        with open(rpath(run_id)) as f:
            return json.load(f)
    except (OSError, ValueError):
        return None


def records():
    out = []
    try:
        names = sorted(os.listdir(ddir()))
    except OSError:
        return out
    for n in names:
        if n.endswith(".json") and RUN.match(n[:-5]):
            r = _load(n[:-5])
            if r:
                out.append(r)
    return out


def _local(r):
    try:
        return pkagent_tasks.load(r["local_id"])
    except (OSError, ValueError, KeyError):
        return None


def refresh(r):
    """Actualiza o estado de uma execução a partir do trabalho local. Devolve True se mudou."""
    if r["status"] not in ACTIVE:
        return False
    j = _local(r)
    now = int(time.time())
    st, err = r["status"], None
    if j is None:
        if now - r.get("received", now) > START_GRACE:
            st, err = "interrupted", "o registo local do trabalho desapareceu"
    else:
        js = pkagent_tasks.effective(j)
        if js == "running":
            st = "running"
            if r.get("cancel"):   # o cancelamento chegou antes de o processo arrancar: pára agora
                _stop(r)
        elif js == "lost":
            st, err = "interrupted", "o processo terminou sem registar o fim (reinício do servidor?)"
        elif js == "done":
            st = "completed"
        elif js == "failed":
            if r.get("cancel"):
                st, err = "cancelled", r.get("cancel_reason") or "cancelada"
            elif j.get("timed_out"):
                st, err = "failed", "tempo limite de %ss esgotado" % j.get("timeout")
            elif j.get("stop_reason") == "memory":
                st, err = "failed", "limite de memória excedido (%slimite %s MB)" % ("usou %s MB, " % j["mem_used_mb"] if j.get("mem_used_mb") else "", (j.get("limits") or {}).get("mem_mb"))
            elif j.get("stop_reason") == "output":
                st, err = "failed", "saída demasiado grande"
            elif j.get("stop_reason") == "stage":
                st, err = "failed", j.get("stage_error") or "transferência de/para o MinIO falhou"
            elif j.get("exit_code") == 125 and (j.get("runtime") or {}).get("type") == "docker":
                st, err = "failed", "o contentor não arrancou (ver o log)"
            else:
                st, err = "failed", "o plugin terminou com o código %s" % j.get("exit_code")
        r["progress"] = j.get("progress") or r.get("progress")
        r["exit_code"] = j.get("exit_code")
        r["started"] = j.get("started")
    if st == r["status"] and st not in ACTIVE:
        return False
    changed = st != r["status"]
    r["status"] = st
    if st in FINAL:
        r["ended"] = r.get("ended") or now
        if err and not r.get("error"):
            r["error"] = err
    _save(r)
    return changed


def _tail(path, n):
    try:
        with open(path, "rb") as f:
            f.seek(0, 2)
            size = f.tell()
            f.seek(max(0, size - n))
            return f.read().decode("utf-8", "replace")
    except OSError:
        return None


def _result(r):
    p = pkagent_tasks.jpath(r["local_id"], "result.json")
    try:
        if os.path.getsize(p) > RESULT_MAX:
            return {"_truncated": True, "bytes": os.path.getsize(p)}
        with open(p) as f:
            v = json.load(f)
        return v if isinstance(v, dict) else {"value": v}
    except (OSError, ValueError):
        return None


def job_log(jid, n):
    """Fim do stdout (sem as linhas de progresso) e, se houver, do stderr."""
    out = _tail(pkagent_tasks.jpath(jid, "log"), n)
    if out is not None:
        out = "\n".join(l for l in out.split("\n") if not l.startswith("##pk-progress "))
    err = _tail(pkagent_tasks.jpath(jid, "err"), n // 2)
    if err:
        out = ((out or "").rstrip("\n")[-(n // 2):] + "\n── stderr ──\n" + err) if out else err
    return out


def report():
    """Relatórios para o heartbeat: execuções activas primeiro, depois as finais que o PK ainda não confirmou."""
    out = []
    recs = [r for r in records() if not r.get("acked")]
    for r in recs:
        refresh(r)
    recs.sort(key=lambda r: (r["status"] not in ACTIVE, r.get("received", 0)))
    for r in recs[:MAX_REPORTS]:
        fin = r["status"] in FINAL
        e = {"uuid": r["uuid"], "run_id": r["run_id"], "status": r["status"], "local_id": r.get("local_id"),
             "progress": r.get("progress"), "exit_code": r.get("exit_code"), "error": r.get("error"),
             "started": r.get("started"), "ended": r.get("ended")}
        if r.get("no_retry"):
            e["no_retry"] = True
        if r.get("gpus"):
            e["gpus"] = r["gpus"]   # as GPUs que o agente usou (o escalonador do PK conta-as como ocupadas)
        if r.get("local_id") and r["status"] != "rejected":
            if pkagent_tasks.LOG_INC["on"]:   # só o que o PK ainda não tem (stdout e stderr separados, por offsets)
                e["logs"] = pkagent_tasks.log_chunks("job:" + r["run_id"], {"out": pkagent_tasks.jpath(r["local_id"], "log"),
                                                                          "err": pkagent_tasks.jpath(r["local_id"], "err")}, fin)
            else:
                e["log"] = job_log(r["local_id"], LOG_FINAL if fin else LOG_RUNNING)
            if fin:
                e["result"] = _result(r)
        out.append(e)
    return out


def active():
    return [r for r in records() if r["status"] in ACTIVE]


def max_jobs(ngpus, cfg=None):
    """Máximo de tarefas em simultâneo (PK_AIIMAGE_DJOBS_MAX / djobs_max no config). Por omissão: o maior entre o
    nº de GPUs e min(8, CPUs) — cada tarefa só arranca se a sua reserva couber nos recursos livres."""
    v = os.environ.get("PK_AIIMAGE_DJOBS_MAX") or (cfg or {}).get("djobs_max")
    try:
        return max(0, min(64, int(v)))
    except (TypeError, ValueError):
        return max(1, ngpus, min(8, pkagent_tasks.cpus_total()))


def capacity(gpus, cfg=None):
    """gpus: lista das GPUs das métricas ([{"mem_total": MiB, …}]). As GPUs reservadas por trabalhos em curso
    (deste módulo ou lançados à mão com --gpus) não contam como livres."""
    n = len(gpus or [])
    run = len(active())
    mx = max_jobs(n, cfg)
    res = set(pkagent_tasks.reserved()["gpus"])
    mt = pkagent_tasks.maintenance()
    c = pkagent_tasks.capacity()
    return {"max": mx, "running": run, "free_gpus": [i for i in range(n) if i not in res],
            "accepting": bool(not mt.get("on") and run < mx), "cpus_total": c["cpus_total"], "cpus_free": c["cpus_free"],
            "mem_free_mb": c["mem_free_mb"], "docker": pkagent_executor.docker_info()["ok"]}


def _refs(v):
    out = []
    for x in (v or [])[:20]:
        if isinstance(x, dict) and x.get("kind") in REF_KINDS and isinstance(x.get("ref"), str) and 0 < len(x["ref"]) <= 500:
            out.append({"kind": x["kind"], "ref": x["ref"], "name": str(x.get("name") or "")[:60]})
    return out


def _pick_gpus(want, vram_mb, gpus, free, prefer=None):
    """GPUs livres com VRAM total ≥ vram_mb (por GPU: a memória de GPUs diferentes nunca se soma). As escolhidas
    pelo escalonador do PK (`prefer`) primeiro, se ainda estiverem livres."""
    def fits(i):
        g = gpus[i] if 0 <= i < len(gpus) else None
        return not vram_mb or ((g or {}).get("mem_total") or 0) >= vram_mb
    ok = [i for i in free if fits(i)]
    pref = [i for i in (prefer or []) if isinstance(i, int) and i in ok]
    ok = pref + [i for i in ok if i not in pref]
    return ok[:want] if len(ok) >= want else None


def receive(offers, gpus, cfg=None):
    """Aceita (ou recusa) as tarefas atribuídas. Idempotente: um run_id já conhecido é ignorado."""
    gpus = gpus or []
    for o in (offers or [])[:10]:
        if not isinstance(o, dict):
            continue
        uuid, run_id, typ = str(o.get("uuid", "")), str(o.get("run_id", "")), str(o.get("type", ""))
        if not UUID.match(uuid) or not RUN.match(run_id) or os.path.exists(rpath(run_id)):
            continue
        req = o.get("requirements") if isinstance(o.get("requirements"), dict) else {}
        r = {"uuid": uuid, "run_id": run_id, "type": typ, "name": str(o.get("name") or typ)[:80], "status": "accepted",
             "received": int(time.time()), "local_id": "dj-" + time.strftime("%Y%m%d-%H%M%S-") + run_id[:8],
             "attempt": o.get("attempt"), "recover_of": o.get("recover_of") if RUN.match(str(o.get("recover_of") or "")) else None,
             "acked": False, "cancel": False}
        why = None
        cap = capacity(gpus, cfg)
        want = int(req.get("gpus") or 0)
        pick = []
        if pkagent_tasks.maintenance().get("on"):
            why = "servidor em modo de manutenção"
        elif not cap["accepting"]:
            why = "sem capacidade (%d/%d tarefas)" % (cap["running"], cap["max"])
        elif not pkagent_plugins.ID_RE.match(typ) or typ not in pkagent_plugins.discover():
            why = "tipo %s não instalado neste servidor" % typ
        else:
            want = max(want, int(pkagent_plugins.discover()[typ]["exec"]["resources"].get("gpus") or 0))
        if why:
            pass
        elif want:
            pick = _pick_gpus(want, int(req.get("vram_mb") or 0), gpus, cap["free_gpus"],
                              o.get("gpus") if isinstance(o.get("gpus"), list) else None)
            if pick is None:
                why = "GPUs livres insuficientes (%d pedidas)" % want
        if why:
            r.update(status="rejected", error=why, ended=int(time.time()))
            _save(r)
            boot.log("Tarefa %s recusada: %s" % (uuid, why))
            continue
        resume = None
        if r["recover_of"]:
            old = _load(r["recover_of"])
            resume = {"run_id": r["recover_of"], "workdir": os.path.join(pkagent_storage.area("results"), old["local_id"]) if old and old.get("local_id") else None}
        reserve = {k: req[k] for k in ("cpus", "mem_mb", "vram_mb") if req.get(k)}
        if pick:
            reserve["gpus"] = pick
        r["gpus"] = pick
        _save(r)   # antes de arrancar: uma oferta repetida nunca lança um segundo processo
        try:
            to = int(o.get("timeout") or 0) or None
            pkagent_plugins.run(typ, o.get("params") if isinstance(o.get("params"), dict) else {}, r["name"], reserve=reserve,
                                jid=r["local_id"], timeout=to,
                                meta={"uuid": uuid, "djob": {"uuid": uuid, "run_id": run_id, "inputs": _refs(o.get("inputs")),
                                                             "outputs": _refs(o.get("outputs")), "resume": resume}})
            boot.log("Tarefa %s (%s) aceite: execução %s, trabalho %s" % (uuid, typ, run_id[:8], r["local_id"]))
        except pkagent_executor.ParamError as e:   # repetir não adianta
            r.update(status="failed", error="parâmetros inválidos: %s" % e, ended=int(time.time()), no_retry=True)
            _save(r)
            boot.log("Tarefa %s recusada: parâmetros inválidos (%s)" % (uuid, e))
        except (pkagent_tasks.Refused, pkagent_executor.RuntimeUnavailable) as e:   # o PK tenta mais tarde / outro servidor
            r.update(status="rejected", error=str(e), ended=int(time.time()))
            _save(r)
            boot.log("Tarefa %s recusada: %s" % (uuid, e))
        except Exception as e:   # não arrancou: o PK volta a pô-la na fila
            r.update(status="rejected", error="não arrancou: %s" % e, ended=int(time.time()))
            _save(r)


def _stop(r):
    """SIGTERM; se o processo continuar 60 s depois do pedido de paragem, SIGKILL."""
    j = _local(r)
    if not (j and pkagent_tasks.effective(j) in pkagent_tasks.ACTIVE):
        return
    try:
        if time.time() - (r.get("cancel_at") or time.time()) > 60:
            pkagent_tasks.stop(r["local_id"], force=True)
        elif not j.get("cancel_requested"):
            pkagent_tasks.stop(r["local_id"])
    except (ValueError, OSError):
        pass


def cancel(items, reason="cancelada no PK"):
    """Pede a paragem (SIGTERM) das execuções indicadas: [{"run_id": …}]. Idempotente."""
    for it in (items or [])[:50]:
        rid = str((it or {}).get("run_id", "")) if isinstance(it, dict) else ""
        r = _load(rid) if RUN.match(rid) else None
        if not r or r["status"] not in ACTIVE:
            continue
        if not r.get("cancel"):
            r.update(cancel=True, cancel_at=int(time.time()), cancel_reason=str((it or {}).get("reason") or reason)[:200])
            _save(r)
            boot.log("Tarefa %s: a parar a execução %s (%s)" % (r["uuid"], rid[:8], r["cancel_reason"]))
        _stop(r)


def abort(items):
    """Execuções que o PK já não considera actuais (substituídas por um retry, tarefa terminada, desconhecidas)."""
    cancel(items, "execução substituída ou desconhecida no PK")


def ack(run_ids):
    for rid in (run_ids or [])[:100]:
        r = _load(str(rid)) if RUN.match(str(rid)) else None
        if r and r["status"] in FINAL and not r.get("acked"):
            r["acked"] = True
            r["acked_at"] = int(time.time())
            _save(r)
    prune()


def prune(keep_secs=KEEP_SECS):
    cut = time.time() - keep_secs
    for r in records():
        if r.get("acked") and (r.get("acked_at") or 0) < cut:
            try:
                os.remove(rpath(r["run_id"]))
            except OSError:
                pass


def selftest():
    assert UUID.match("123e4567-e89b-42d3-a456-426614174000") and not UUID.match("../x")
    assert RUN.match("0" * 32) and not RUN.match("0" * 31)
    assert _refs([{"kind": "s3", "ref": "b/k"}, {"kind": "sh", "ref": "x"}]) == [{"kind": "s3", "ref": "b/k", "name": ""}]
    assert _pick_gpus(2, 10000, [{"mem_total": 8000}, {"mem_total": 24000}, {"mem_total": 24000}], [0, 1, 2]) == [1, 2]
    assert _pick_gpus(2, 0, [{}, {}], [1]) is None
    assert _pick_gpus(1, 0, [{}, {}, {}], [0, 1, 2], prefer=[2]) == [2]   # GPU escolhida pelo PK, se livre
    assert _pick_gpus(1, 0, [{}, {}], [0, 1], prefer=[5, "x"]) == [0]
    assert _pick_gpus(1, 30000, [{"mem_total": 24000}, {"mem_total": 48000}], [0, 1], prefer=[0]) == [1]   # VRAM por GPU
