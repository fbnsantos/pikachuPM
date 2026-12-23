#!/usr/bin/env python3
"""
Página de teste da interface AI Image sem PHP nem BD: renderiza tabs/aiimage.php com o php-cli, troca o fetch()
por uma API simulada (servidores, GPUs, trabalhos, releases, histórico) e serve em http://127.0.0.1:8765/.

  python3 tests/aiimage/ui_harness.py [porta]      (Ctrl+C para parar)

No browser: abrir http://127.0.0.1:8765/#/overview e percorrer as secções. Os pedidos POST feitos pela UI
ficam em window.__calls (consola do browser) e erros de JavaScript aparecem no título da página ("ERR …").
"""
import http.server, json, os, shutil, subprocess, sys, tempfile, threading, time

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, "..", ".."))
PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 8765

PJ_ACTIONS = json.loads(subprocess.check_output(["php", "-r", "require 'api/aiimage_media.php'; require 'api/aiimage_context.php'; require 'api/aiimage_explorer.php'; require 'api/aiimage_studio.php'; require 'api/aiimage_active.php'; require 'api/aiimage_agentic.php'; require_once 'api/aiimage_training.php'; require_once 'api/aiimage_experiments.php'; require_once 'api/aiimage_teacher.php'; require_once 'api/aiimage_pipelines.php'; require_once 'api/aiimage_detect.php'; require_once 'api/aiimage_genimg.php'; echo json_encode(array_merge(AI_PJ_ACTIONS, AI_DS_ACTIONS, AI_AN_ACTIONS, AI_ON_ACTIONS, AI_MD_ACTIONS, AI_CX_ACTIONS, AI_EX_ACTIONS, AI_AS_ACTIONS, AI_AG_ACTIONS, AI_AL_ACTIONS, AI_TR_ACTIONS, AI_XP_ACTIONS, AI_TS_ACTIONS, AI_PL_ACTIONS, AI_WF_ACTIONS, AI_DT_ACTIONS, AI_GI_ACTIONS, ['test_gi', 'gd_models', 'mr_cmd', 'mr_cmd_get', 'test_dt', 'test_ag_engine', 'test_al_result', 'test_tr']));"], cwd=REPO).decode())
tab = subprocess.check_output(["php", os.path.join(REPO, "tabs", "aiimage.php")], cwd=REPO).decode()
now, ts = int(time.time()), time.strftime("%Y-%m-%d %H:%M:%S")
# plugins do pacote de demonstração tal como o agente 2.5 os reporta (runtime, esquema, recursos; Docker indisponível)
PKDEMO = [{"id": "pkdemo." + k, "version": "1.0.0", "kind": "plugin", "description": v["description"], "runtime": v.get("runtime", "python"),
           "params": v.get("params"), "additional_params": False, "resources": v.get("resources"), "timeout": v.get("timeout"),
           "image": (v.get("docker") or {}).get("image"), "unavailable": "docker não instalado" if v.get("runtime") == "docker" else None}
          for k, v in json.load(open(os.path.join(REPO, "assets", "aiimage", "packages", "pkdemo", "package.json"), encoding="utf-8"))["plugins"].items()]
srv = lambda **k: dict({"notes": "", "run_as": "", "owner": "admin", "mine": True, "can_manage": True, "paired": True, "online": True,
                        "os": "Ubuntu 24.04", "agent_user": "ai", "proto": 2, "signed": True, "updates_paused": False, "failed_version": None,
                        "last_ip": "10.0.0.5", "last_seen": ts, "paired_at": "2026-12-10 10:00:00", "metrics": None, "runtime": None}, **k)
CHECKS = [{"check": c, "ok": True, "detail": d} for c, d in (("files", "12 ficheiros"), ("names", "nomes planos"), ("text", "texto completo"),
                  ("stable", "nenhum ficheiro alterado nos últimos 10 s"), ("version", "VERSION 2.0.1"), ("placeholders", "ok"), ("selftest", "selftest ok v2.0.1"))]
MOCK = {
    "servers": [
        srv(id=1, name="GPU lab", hostname="gpu01", agent_version="2.0.0", release_version="2.0.0", target_version="2.0.0", target_why="aprovada", up_to_date=True, available_version="2.0.0",
            last_ok={"at": ts, "type": "healthy", "version": "2.0.0"}, tags=["gpu", "laboratório"], notes="Bastidor 2, sala 1.04",
            maintenance=False, maintenance_note="", maintenance_since=None, inventory_at=ts, inventory_pending=False,
            inventory={"cpu": {"model": "AMD EPYC 7543 32-Core Processor", "arch": "x86_64", "logical": 64, "physical": 32, "sockets": 1, "allowed": 64,
                               "max_mhz": 3700, "flags": ["avx", "avx2", "fma"]},
                       "memory": {"total": 270e9, "swap": 8e9},
                       "storage": {"filesystems": [{"mount": "/", "fs": "ext4", "device": "/dev/nvme0n1p2", "total": 1.9e12, "kind": "ssd"},
                                                   {"mount": "/data", "fs": "xfs", "device": "/dev/md0", "total": 16e12, "kind": "hdd"},
                                                   {"mount": "/mnt/nas", "fs": "nfs4", "device": "nas:/vol", "total": 80e12, "kind": "rede"}],
                                   "data_dir": "/data/pk", "data_mount": "/data"},
                       "os": {"name": "Ubuntu 24.04.1 LTS", "kernel": "6.8.0-45-generic", "virtualization": None, "libc": "glibc 2.39"},
                       "gpu": {"source": "nvml", "count": 2, "driver": "550.54.14", "nvml": "12.550.54.14", "devices_present": True,
                               "devices": [{"index": i, "name": "NVIDIA RTX 4090", "uuid": "GPU-%d1a2b3c4d5e6f7" % i, "vram_mb": 24564, "compute_cap": "8.9",
                                            "power_limit_w": 450} for i in (0, 1)]},
                       "cuda": {"driver_max": "12.4", "toolkit": "12.6", "runtime_libs": ["12"], "cudnn": ["9"], "compute_caps": ["8.9"], "usable": True,
                                "notes": ["toolkit CUDA 12.6 é mais recente que o suportado pelo driver (12.4): actualiza o driver"]},
                       "containers": {"docker": {"version": "27.3.1", "server_version": "27.3.1", "daemon": True, "runtimes": ["nvidia", "runc"], "gpu": True},
                                      "nvidia_toolkit": {"ctk": "1.16.2", "cli": "1.16.2", "runtime": True, "cdi": True}},
                       "python": {"agent": {"version": "3.12.3", "pip": True, "venv": True, "frameworks": ["numpy", "torch", "ultralytics"]},
                                  "interpreters": ["3.10", "3.12"], "conda": "24.7.1",
                                  "envs": [{"type": "conda", "name": "base"}, {"type": "conda", "name": "yolo", "python": "3.11"}, {"type": "venv", "name": "sam", "python": "3.12"}]}},
            last_error={"at": "2026-12-16 09:00:00", "type": "rollback", "version": "1.9.9", "detail": "2.0.0-rc sem confirmação em 300 s"},
            metrics={"cpu_pct": 37.5, "load": [3.1, 2.4, 1.9], "cores": 16, "mem": {"total": 68719476736, "available": 30000000000},
                     "disk": {"free": 400e9, "total": 1000e9}, "python": "3.12.3",
                     "gpus": [{"name": "NVIDIA RTX 4090", "util": 88, "mem_used": 20000, "mem_total": 24564, "temp": 87, "power_w": 380}, {"name": "NVIDIA RTX 4090", "util": 0, "mem_used": 300, "mem_total": 24564, "temp": 35, "power_w": 22}],
                     "cpu_temp": 64, "gpu_procs": [{"pid": 4242, "name": "python3", "mem": 19500, "gpu": 0}, {"pid": 990, "name": "Xorg", "mem": 300, "gpu": 1}]},
            runtime={"busy": {"busy": True, "jobs": 2, "gpu_procs": 1, "per_gpu": {"0": {"procs": 1, "mem": 20000}},
                              "reserved": {"gpus": [0], "cpus": 16, "mem_mb": 65536, "vram_mb": 20480, "jobs": 1}},
                     "features": ["packages", "plugins", "delta", "inventory", "maintenance", "reserve", "recipes", "jobs", "log_inc", "services"],
                     "services": [{"id": "agent", "title": "Agente PK", "allowed": True, "state": "active"}, {"id": "docker", "title": "Docker", "allowed": True, "state": "active"},
                                  {"id": "containerd", "title": "containerd", "allowed": False, "state": None}],
                     "packages": {"imgtools": {"version": "1.0.0", "active": True, "failed": []}},
                     "plugins": [{"id": "imgtools.image_stats", "version": "1.0.0", "kind": "infer", "description": "Conta imagens por formato"}] + PKDEMO,
                     "install": {"mode": "system", "kill_mode": "control-group", "systemd": True},
                     "jobs": [{"id": "20261216-1", "name": "treino-yolo", "kind": "train", "status": "running", "started": now - 5000},
                              {"id": "dj-20261216-2", "name": "stats", "kind": "infer", "plugin": "imgtools.image_stats", "status": "running", "uuid": "3f1c2b9a-7d4e-4a1b-9c2d-1e2f3a4b5c6d",
                               "progress": {"pct": 42.5, "msg": "425/1000"}, "started": now - 60},
                              {"id": "20261215-9", "name": "infer", "kind": "infer", "status": "failed", "started": now - 90000, "ended": now - 88000, "exit_code": 1},
                              {"id": "dj-20261217-3", "name": "cpu docker", "kind": "plugin", "plugin": "pkdemo.cpu_burn_docker", "status": "failed", "runtime": "docker",
                               "stop_reason": "memory", "reserve": {"cpus": 1, "mem_mb": 256}, "started": now - 600, "ended": now - 500, "exit_code": 137},
                              {"id": "dj-20261217-4", "name": "longa", "kind": "plugin", "plugin": "pkdemo.long_run", "status": "running", "adopted": True, "runtime": "process",
                               "reserve": {"cpus": 0.25, "mem_mb": 128}, "progress": {"pct": 30, "msg": "passo 18/60", "step": 18, "total": 60, "eta": 420, "metrics": {"step": 18}}, "started": now - 200}],
                     "release": {"current": "2.0.0", "previous": None, "failed": [], "deferred": "2.0.1"}}),
        srv(id=2, name="Jetson", hostname="jet", online=False, owner="ana", mine=False, agent_version="1.0", release_version="1.0", proto=1, signed=False,
            target_version=None, target_why="v2.0.0 incompatível: Python 3.5.2 < 3.6", available_version="2.0.0", up_to_date=None,
            last_ok=None, last_error={"at": ts, "type": "failed", "version": "2.0.0", "detail": "agente 1.0: Python 3.5 não suportado"},
            tags=["jetson", "edge"], maintenance=True, maintenance_note="troca de fonte", maintenance_since="2026-12-16 08:00:00",
            last_seen="2026-12-15 10:00:00"),
        srv(id=3, name="Novo", paired=False, online=False, run_as="ai", proto=1, installer_url="https://pk/api/aiimage.php?action=installer&code=abc",
            pair_expires="2026-12-17 20:00", cmd_install="curl … && sudo python3 pk_aiimage_agent.py --install --user ai", cmd_run="curl … && python3 pk_aiimage_agent.py"),
    ],
    "releases": [
        {"id": 2, "version": "2.0.1", "status": "testing", "urgent": False, "notes": "worker logs", "sha": "ab" * 32, "canary_server_id": 1, "test_ok": None,
         "test_result": "adiada: 1 trabalho(s)", "checks": CHECKS, "created_at": "2026-12-16 20:00", "created_by": "admin", "approved_at": None, "approved_by": None},
        {"id": 1, "version": "2.0.0", "status": "approved", "urgent": False, "notes": "1.ª assinada", "sha": "cd" * 32, "canary_server_id": 1, "test_ok": True,
         "test_result": "ok", "created_at": "2026-12-16 18:00", "created_by": "admin", "approved_at": "2026-12-16 19:05", "approved_by": "admin"}],
    "packages": [{"id": 1, "name": "imgtools", "version": "1.0.0", "status": "approved", "notes": "", "sha": "ef" * 32,
                  "description": "Ferramentas de imagem", "files": 1, "size": 4100, "plugins": ["image_stats"],
                  "requires": {"python": "3.6", "agent": "2.1.0"},
                  "checks": [{"check": "text", "ok": True, "detail": "1 ficheiros"}, {"check": "plugins", "ok": True, "detail": "1 plugins"},
                             {"check": "compile", "ok": True, "detail": "não executado: sem python3/proc_open no servidor do PK"}], "created_at": ts, "created_by": "admin", "approved_at": ts, "approved_by": "admin"}],
    "disk_packages": [{"name": "imgtools", "version": "1.1.0", "description": "x", "valid": True, "is_new": True}],
    "disk_version": "2.0.2", "disk_is_new": True, "paused": False, "pubkey": "3f2a9c0d11aa22bb", "is_admin": True,
    "pk_cpu": {"cores": 8, "load": [3.2, 1.9, 1.1], "load_per_cpu": [0.4, 0.24, 0.14], "procs": {"running": 3, "total": 412},
               "cpu": {"now": {"pct": 23.4, "iowait": 6.1, "steal": 0, "span": 20}, "windows": [60, 300, 900],
                       "avg": [{"pct": 21.0, "span": 60}, {"pct": 14.2, "span": 300}, None]},
               "mem": {"total": 16e9, "available": 9e9}, "swap": {"total": 2e9, "free": 1.6e9}, "disk": {"total": 500e9, "free": 120e9},
               "net": {"now": {"rx": 2500000, "tx": 180000, "span": 20}, "avg5": {"rx": 900000, "tx": 120000, "span": 300}, "ifaces": ["eth0"]},
               "samples": 20, "at": ts},
}
# Installation Manager: as receitas reais do disco, no formato de ai_recipes_public
def _pub(i, f):
    r = json.load(open(os.path.join(REPO, "assets", "aiimage", "recipes", f)))
    return {"id": i, "rid": r["id"], "version": r["version"], "title": r["title"], "status": "active", "sha": "ab" * 32, "description": r.get("description", ""),
            "privileged": r["privileged"], "operations": r["operations"], "requires": r.get("requires", {}), "params": r.get("params", {}),
            "depends": [d["recipe"] for d in r.get("depends", [])], "steps": [{"id": x["id"], "title": x.get("title", x["id"]), "op": x["op"]} for x in r["steps"]],
            "verify": [x.get("title", x["check"]) for x in r["verify"]], "recover": r.get("recover", {}), "checks": CHECKS[:3], "created_at": ts, "created_by": "admin"}
MOCK["recipes"] = [_pub(i + 1, f) for i, f in enumerate(sorted(os.listdir(os.path.join(REPO, "assets", "aiimage", "recipes"))))]
MOCK["disk_recipes"] = [{"rid": "opencv", "version": "1.1.0", "title": "OpenCV", "valid": True, "is_new": True, "published": "1.0.0"}]
MOCK["install_state"] = {"1": {"docker-engine": {"version": "1.0.0", "mode": "apply", "ok": True, "at": ts, "error": None},
                               "nvidia-container-toolkit": {"version": "1.0.0", "mode": "verify", "ok": False, "at": ts, "error": "runtime nvidia não registado"}}}
_i = lambda **k: dict({"server_id": 1, "version": "1.0.0", "params": {}, "requested_by": "admin", "requested_at": ts, "approved_by": None, "approved_at": None,
                       "dry_run_id": None, "recover_of": None, "sent_at": None, "started_at": None, "ended_at": None, "progress": None, "error": None}, **k)
MOCK["installs"] = [
    _i(id=7, rid="pytorch-cuda", mode="apply", status="running", params={"venv": "pk-ai", "cuda": "auto"}, approved_by="admin", started_at=ts,
       progress={"pct": 47.5, "msg": "torch e torchvision (cu124)"}),
    _i(id=6, rid="nvidia-container-toolkit", mode="apply", status="awaiting", params={"allow_restart": False}, dry_run_id=5, requested_by="ana"),
    _i(id=5, rid="nvidia-container-toolkit", mode="dry_run", status="done", params={"allow_restart": False}, ended_at=ts),
    _i(id=4, rid="docker-engine", mode="apply", status="done", params={"add_agent_to_group": True}, approved_by="admin", ended_at=ts),
    _i(id=3, rid="minio-sdk", mode="apply", status="failed", params={"venv": "pk-ai"}, ended_at=ts, error="dependências em falta: python-venv")]
_dry = {"ok": True, "mode": "dry_run", "changed": False, "would_change": ["repo", "pkgs", "runtime", "restart"],
        "requirements": [{"check": "distro", "ok": True, "detail": "ubuntu 24.04"}, {"check": "gpu", "ok": True, "detail": "GPU NVIDIA com driver (CUDA 12.4)"},
                         {"check": "sudo", "ok": True, "detail": "sudo sem password disponível"}],
        "deps": [{"recipe": "docker-engine", "ok": True, "detail": "verificada"}],
        "steps": [{"id": "prereq", "title": "Pré-requisitos (curl, gnupg)", "status": "ok", "detail": "já feito — instalados: curl 8.5.0, gnupg 2.4.4"},
                  {"id": "repo", "title": "Repositório NVIDIA Container Toolkit", "status": "planned", "detail": "adicionar o repositório nvidia-container-toolkit"},
                  {"id": "pkgs", "title": "Pacote nvidia-container-toolkit", "status": "planned", "detail": "instalar 4 pacote(s): nvidia-container-toolkit, …"},
                  {"id": "runtime", "title": "Runtime nvidia no Docker", "status": "planned", "detail": "nvidia-ctk runtime configure --runtime=docker"},
                  {"id": "restart", "title": "Reiniciar o Docker", "status": "planned", "detail": "systemctl restart docker"}],
        "verify": [{"check": "command", "title": "nvidia-ctk", "ok": False, "detail": "nvidia-ctk não responde"}], "notes": [], "recovered": []}
INST = {str(x["id"]): dict(x, log="10:00:01 Receita %s · modo %s\n10:00:02 [ 10%%] requisitos\n" % (x["rid"], x["mode"]),
                           result=_dry if x["id"] in (5, 6) else None) for x in MOCK["installs"]}
INST["8"] = dict(INST["5"], id=8, rid="docker-engine", status="running", result=None, ended_at=None, progress={"pct": 30, "msg": "Repositório Docker"})
_J = lambda **k: dict({"type": "imgtools.image_stats", "params": {"path": "/dados/imagens"}, "priority": 5, "requirements": {}, "pin_server_id": None,
                       "server_id": 1, "run_id": None, "last_run": None, "recover_of": None, "cancel_requested": False, "timeout": 86400, "inputs": [{"kind": "path", "ref": "/dados/imagens", "name": ""}],
                       "outputs": [{"kind": "s3", "ref": "resultados/stats/", "name": ""}], "max_attempts": 1, "auto_recover": False, "attempts": 1, "failures": 0, "progress": None,
                       "error": None, "exit_code": None, "created_by": "admin", "created_at": "2026-12-17 09:00:00", "assigned_at": "2026-12-17 09:00:05",
                       "started_at": "2026-12-17 09:00:06", "ended_at": None, "lease_expires": None, "last_report": ts, "can_manage": True,
                       "category": "batch", "preemptible": False, "preempt_requested": False, "preemptions": 0, "planned_server_id": None, "gpus": [], "sched_note": None}, **k)
R = lambda c: c * 32
MOCK["jobs"] = [
    _J(id=7, uuid="3f1c2b9a-7d4e-4a1b-9c2d-1e2f3a4b5c6d", name="stats imagens", status="running", run_id=R("a"), lease_expires="2026-12-17 23:59:00",
       type="pkdemo.file_process", params={"input": "fotos", "pattern": "*.jpg"},
       progress={"pct": 42.5, "msg": "fotos/img_0425.jpg", "step": 425, "total": 1000, "eta": 95, "metrics": {"files_per_s": 6.1, "mb": 812.4}},
       preemptible=True, preempt_requested=True, preemptions=1, sched_note="atribuída: em cache: path:/dados/imagens; CPU 12%"),
    _J(id=8, uuid="5d4c3b2a-1f0e-4d9c-8b7a-6f5e4d3c2b1a", name="detecção ao vivo", status="queued", server_id=None, category="interactive", attempts=0, started_at=None, assigned_at=None,
       requirements={"gpus": 1, "vram_mb": 16384, "models": ["yolo:2"]}, planned_server_id=1, gpus=[0],
       sched_note="reservada para gpu-01: GPU 0 (24 GB); modelo yolo:2 instalado (pontuação 27.5)"),
    _J(id=9, uuid="6e5d4c3b-2a1f-4e0d-9c8b-7a6f5e4d3c2b", name="treino grande", status="queued", server_id=None, category="training", attempts=0, started_at=None, assigned_at=None,
       requirements={"gpus": 1, "vram_mb": 81920}, sched_note="à espera: sem 1 GPU(s) com 81920 MiB livres (a VRAM não se soma entre GPUs nem entre servidores)"),
    _J(id=6, uuid="8a7b6c5d-4e3f-4a2b-8c1d-0e9f8a7b6c5d", name="treino yolo", type="djtest.slow", status="interrupted", run_id=R("b"), priority=8,
       requirements={"gpus": 2, "vram_mb": 20480, "tags": ["gpu"]}, error="sem notícias do servidor há mais de 300 s (a execução pode continuar; é reconciliada quando o agente voltar)", auto_recover=True),
    _J(id=5, uuid="1b2c3d4e-5f6a-4b7c-8d9e-0f1a2b3c4d5e", name="inferência lote 3", status="queued", server_id=None, pin_server_id=2, priority=9, attempts=0, started_at=None, assigned_at=None),
    _J(id=4, uuid="9e8d7c6b-5a4f-4e3d-9c2b-1a0f9e8d7c6b", name="stats antigas", status="completed", ended_at="2026-12-17 09:03:00", progress={"pct": 100, "msg": "concluído"}),
    _J(id=3, uuid="2c3d4e5f-6a7b-4c8d-9e0f-1a2b3c4d5e6f", name="avaliação", status="failed", error="o plugin terminou com o código 1", attempts=3, failures=3, max_attempts=3, ended_at="2026-12-17 08:00:00", can_manage=False),
]
MOCK["job_lease"] = 300
MOCK["mon_config"] = {"offline_on": 1, "offline_min": 5, "disk_on": 1, "disk_pct": 10, "disk_gb": 20, "gpu_temp_on": 1, "gpu_temp_c": 85, "cpu_temp_on": 1, "cpu_temp_c": 90,
                      "install_on": 1, "job_on": 1, "m5_days": 2, "h1_days": 90, "alerts_days": 30}
MOCK["alerts"] = [{"id": 1, "key": "srv:1:gpu0", "server_id": 1, "server": "gpu-01", "kind": "gpu_temp", "severity": "warning", "message": "gpu-01: GPU 0 a 87 °C (limite 85 °C)",
                   "first_at": "2026-12-17 09:40:00", "last_at": "2026-12-17 09:40:00", "open": True, "resolved_at": None, "ack_by": None, "ack_at": None},
                  {"id": 2, "key": "off:2", "server_id": 2, "server": "cpu-02", "kind": "offline", "severity": "critical", "message": "cpu-02: sem comunicação com o PK",
                   "first_at": "2026-12-17 08:00:00", "last_at": "2026-12-17 08:00:00", "open": True, "resolved_at": None, "ack_by": "admin", "ack_at": "2026-12-17 08:05:00"},
                  {"id": 3, "key": "job:8a7b6c5d", "server_id": 1, "server": "gpu-01", "kind": "job_interrupted", "severity": "warning", "message": "Tarefa interrompida: treino yolo — sem notícias",
                   "first_at": "2026-12-17 09:10:00", "last_at": "2026-12-17 09:10:00", "open": True, "resolved_at": None, "ack_by": None, "ack_at": None}]
MOCK["service_actions"] = [{"id": 5, "server_id": 1, "service": "agent", "status": "done", "requested_by": "admin", "requested_at": "2026-12-17 09:00:00", "ended_at": "2026-12-17 09:00:20", "detail": "agente reiniciado (pid 4321)"}]
import math
_t0 = int(time.time()) // 300 * 300
SERIES = {"-1": [{"t": _t0 - i * 300, "util": round(40 + 30 * math.sin(i / 8), 1), "util_max": 90, "mem": 30000 + i * 40, "mem_total": 65536, "temp": 55 + (i % 7),
                  "disk_free": 400000 - i * 50, "procs": 2} for i in range(288, -1, -1) if not 100 < i < 110],
          "0": [{"t": _t0 - i * 300, "util": round(70 + 25 * math.sin(i / 5), 1), "util_max": 99, "mem": 18000 + (i % 30) * 50, "mem_total": 24564, "temp": 70 + (i % 18), "disk_free": None, "procs": 1}
                for i in range(288, -1, -1)]}
MOCK["sched"] = {"limits": {"interactive": 0, "batch": 4, "training": 0}, "per_user": {"interactive": 4, "batch": 0, "training": 2},
                 "per_server": {"interactive": 0, "batch": 0, "training": 1}, "reserve_gpus": 0, "preempt_after": 30,
                 "handoff": {"interactive": 10, "batch": 90, "training": 180}, "aging_min": 15, "stale_s": 120}
JOBS = {j["uuid"]: dict(j, log="09:00:06 plugin %s (pacote imgtools 1.0.0)\n09:00:07 a processar…\n" % j["type"],
                        result={"images": 1000, "outputs": [{"kind": "s3", "ref": "resultados/stats/sumario.json"}]} if j["status"] == "completed" else None,
                        runs=[{"run_id": j["run_id"] or R("c"), "server_id": 1, "attempt": 1, "status": "running" if j["status"] == "running" else j["status"], "recover_of": None,
                               "local_id": "dj-20261217-090005-aaaaaaaa", "assigned_at": "2026-12-17 09:00:05", "started_at": "2026-12-17 09:00:06", "ended_at": j["ended_at"],
                               "last_report": ts, "detail": j["error"], "current": bool(j["run_id"])}] if j["attempts"] else []) for j in MOCK["jobs"]}
SHA = "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08"
STORE = {"config": {"endpoint": "https://minio.lab:9000", "agent_endpoint": "", "region": "us-east-1", "access_key": "pk-aiimage", "path_style": 1, "verify_tls": 1,
                    "part_mb": 64, "url_ttl": 3600, "cache_gb": 50, "cond_put": 1, "has_secret": True, "enabled": True},
         "buckets": {"ai-raw": "dados originais (imutáveis, endereçados pelo SHA-256)", "ai-datasets": "manifestos e anotações", "ai-derived": "thumbnails, embeddings e resultados derivados",
                     "ai-models": "pesos dos modelos", "ai-experiments": "resultados de experiências e treino"},
         "defaults": {"ai-raw": "read", "ai-datasets": "read", "ai-derived": "write", "ai-models": "read", "ai-experiments": "write"},
         "mine": {"ai-raw": "write", "ai-datasets": "write", "ai-derived": "write", "ai-models": "write", "ai-experiments": "write"},
         "rules": [{"user_id": 0, "bucket": "ai-models", "level": "write"}, {"user_id": 3, "bucket": "*", "level": "none"}, {"user_id": 3, "bucket": "ai-datasets", "level": "read"}],
         "users": {"1": "admin", "2": "ana", "3": "rui"}, "is_admin": True, "objects": 48213,
         "agents": [{"id": 1, "name": "gpu-01", "online": True, "supported": True, "objstore": {"ok": True, "error": "", "at": now - 120, "cache": {"bytes": 31.5e9, "files": 9120, "max": 50 * 2 ** 30}}},
                    {"id": 2, "name": "cpu-02", "online": True, "supported": True, "objstore": {"ok": False, "error": "minio.lab:9000: ligação recusada", "at": now - 300, "cache": {"bytes": 0, "files": 0, "max": 50 * 2 ** 30}}},
                    {"id": 3, "name": "velho", "online": False, "supported": False, "objstore": None}],
         "usage": {"disks": {"count": 4, "offline": 0, "total": 64e12, "free": 41e12, "used": 23e12, "note": "espaço bruto dos discos (com erasure coding a capacidade útil é menor)"},
                   "buckets": {"ai-raw": {"bytes": 18.2e12, "objects": 41200}, "ai-datasets": {"bytes": 52e6, "objects": 31}, "ai-derived": {"bytes": 610e9, "objects": 6800},
                               "ai-models": {"bytes": 420e9, "objects": 130}, "ai-experiments": {"bytes": 1.1e12, "objects": 52}}, "source": "admin", "partial": False, "at": now - 900}}
LS = {"": {"folders": ["sha256/"], "files": [], "truncated": False, "next": None},
      "ai-datasets": {"folders": ["vinhas/"], "files": [{"key": "README.md", "size": 1200, "etag": "x", "sha256": SHA, "name": "README.md", "by": "ana", "indexed_at": ts}], "truncated": False, "next": None},
      "ai-datasets/vinhas/": {"folders": ["vinhas/1/", "vinhas/2/"], "files": [], "truncated": False, "next": None},
      "ai-datasets/vinhas/1/": {"folders": [], "files": [{"key": "vinhas/1/manifest.jsonl", "size": 2.1e6, "sha256": SHA, "name": "manifest.jsonl", "by": "ana", "indexed_at": ts},
                                                       {"key": "vinhas/1/pesos-grandes.bin", "size": 3e9, "sha256": None}], "truncated": True, "next": "t2"}}
HIST = {"history": [{"at": ts, "type": "healthy", "version": "2.0.0", "from_version": "1.0", "detail": "heartbeat e selftest ok"},
                    {"at": ts, "type": "deferred", "version": "2.0.1", "from_version": "2.0.0", "detail": "1 trabalho(s) em curso"}]}
html = """<!doctype html><html><head><meta charset="utf-8"><title>AI Image (simulado)</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
window.__calls = []; const MOCK = %s, HIST = %s, INST = %s, JOBS = %s, SERIES = %s, STORE = %s, LS = %s;
const realFetch = window.fetch, PJ = %s;
// Projects: backend real (projects_cli.php sobre SQLite). Utilizador: ?uid=N no URL (1 admin, 2 ana, 3 rui, 4 marta, 5 joão, 6 sofia)
window.__uid = +(new URLSearchParams(location.search).get('uid') || 2);
// o envio por partes usa XMLHttpRequest (tem progresso): aqui passa pelo mesmo fetch simulado. window.__hang = {n: vezes} deixa a parte n sem resposta
window.XMLHttpRequest = class { constructor() { this.upload = {}; } open(m, u) { this.u = u; } setRequestHeader() {}
  abort() { this.dead = true; if (this.onabort) this.onabort(); }
  async send(b) { const n = new URL(this.u, location.href).searchParams.get('n'); await 0; this.upload.onprogress({loaded: b.byteLength});
    if ((window.__hang || {})[n] > 0) { window.__hang[n]--; if (window.__hangUp) this.upload.onload(); return; }
    this.upload.onload(); const r = await window.fetch(this.u, {method: 'POST', body: b}); if (this.dead) return; this.status = r.status; this.responseText = JSON.stringify(await r.json()); this.onload(); } };
window.fetch = async (url, opt) => { window.__calls.push([url, opt && opt.body]);
  const a = new URL(url, location.href).searchParams.get('action');
  const q = new URL(url, location.href).searchParams;
  if (!a && /\\/packages\\/.*\\.json/.test(url)) return realFetch(url, opt);   // manifestos de exemplo dos modelos (ficheiros reais)
  if (PJ.includes(a)) return realFetch('/pj?' + q + '&uid=' + window.__uid, opt && opt.body ? {method: 'POST', body: opt.body} : {});
  // ligações S3 do PK (api/s3.php): lista, buckets e pastas simulados (o PK real lista com as credenciais da ligação)
  if (String(url).includes('api/s3.php')) {
    const S3LS = {'': {folders: ['voos/'], files: []}, 'voos/': {folders: ['voos/lote1/', 'voos/lote2/', 'voos/docs/'], files: []},
      'voos/lote1/': {folders: ['voos/lote1/annotations/', 'voos/lote1/images/'], files: [{key: 'voos/lote1/_Manifest.csv', size: 900}]},
      'voos/lote2/': {folders: ['voos/lote2/annotations/', 'voos/lote2/images/'], files: [{key: 'voos/lote2/_Manifest.csv', size: 800}]},
      'voos/docs/': {folders: [], files: [{key: 'voos/docs/leia.pdf', size: 10}]}};
    const px = q.get('prefix') || '';
    const r = a === 'list' ? {connections: [{id: 5, name: 'NAS do laboratório', bucket: ''}], is_admin: false, max_upload: 1 << 30}
      : a === 'buckets' ? {buckets: [{name: 'campo'}, {name: 'arquivo'}], fixed: false}
      : a === 'ls' ? Object.assign({truncated: false, next: null, bucket: q.get('bucket'), prefix: px, root: ''}, S3LS[px] || {folders: [], files: []}) : {};
    return {ok: true, status: 200, json: async () => r};
  }
  // envio de um arquivo do computador: partes pequenas para o teste; a 1.ª tentativa da parte 2 falha (repete-se)
  if (a === 'io_upload_start') { const b = JSON.parse(opt.body); window.__up = {start: b, parts: {}, tries: {}}; return {ok: true, status: 200, json: async () => ({ticket: 'tk', part_size: 100000, parts: Math.ceil(b.size / 100000), ref: 'ai-derived/uploads/u1/' + b.name})}; }
  if (a === 'io_upload_part') {
    const n = +q.get('n'); window.__up.tries[n] = (window.__up.tries[n] || 0) + 1;
    if (n === 2 && window.__up.tries[n] === 1) return {ok: false, status: 502, json: async () => ({error: 'MinIO ocupado'})};
    const buf = opt.body, sha = btoa(String.fromCharCode(...new Uint8Array(await crypto.subtle.digest('SHA-256', buf))));
    window.__up.parts[n] = {size: buf.byteLength, ok: sha === q.get('sha'), first: new Uint8Array(buf)[0]};
    return {ok: true, status: 200, json: async () => ({n, etag: 'e' + n, sha})};
  }
  if (a === 'io_upload_done') { window.__up.done = JSON.parse(opt.body); return {ok: true, status: 200, json: async () => ({ref: 'ai-derived/uploads/u1/' + window.__up.start.name, size: window.__up.start.size})}; }
  if (a === 'io_import') { (window.__imports = window.__imports || []).push(JSON.parse(opt.body)); return {ok: true, status: 200, json: async () => ({ok: true, id: 9, job_uuid: 'x'})}; }
  // importações/exportações (pkio): respostas simuladas (o backend real é testado em test_io.php)
  if (a && a.startsWith('io_')) {
    const IMP = {id: 1, kind: 'import', job_uuid: '7a1b2c3d-0000-4000-8000-000000000001', format: 'auto', status: 'created', project_id: 1, dataset_id: +(q.get('dataset_id') || 0) || null, collection_id: null,
      collection_name: 'COCO da equipa', source: {kind: 'git', url: 'https://example.org/vinha.git'}, job: {status: 'completed', progress: null, error: null}, created_by: 'ana', created_at: '2026-12-17 10:00:00',
      summary: {format: 'coco', images: 120, annotations: 940, errors: 3, warnings: 5}};
    const RUN = Object.assign({}, IMP, {id: 2, job_uuid: '7a1b2c3d-0000-4000-8000-000000000002', source: {kind: 'path', path: 'equipa/yolo'}, format: 'yolo', job: {status: 'running', progress: {msg: 'a verificar 40/200'}}, summary: null});
    const EXP = {id: 3, kind: 'export', job_uuid: '7a1b2c3d-0000-4000-8000-000000000003', format: 'yolo', status: 'created', source: {version: 1, statuses: ['pending', 'validated']}, job: {status: 'completed'},
      result: {file: 'vinha-v1-yolo.zip', size: 52428800, images: 120, annotations: 900}, output: 'ai-derived/exports/x/out/vinha-v1-yolo.zip', created_by: 'ana', created_at: '2026-12-17 11:00:00'};
    const rep = {source: {kind: 'git', url: 'https://example.org/vinha.git', commit: '0123456789abcdef'}, created_at: '2026-12-17 10:05:00', problems_total: 8, params: {upload: true},
      summary: {format: 'coco', detected_from: 'annotations/instances.json', images: 120, duplicates: 2, invalid_files: 1, annotations: 940, annotations_rejected: 3, annotations_clipped: 4, classes: 3, errors: 3, warnings: 5,
                problems_by_code: {duplicate: 2, invalid_image: 1, bad_geometry: 2, unknown_class: 1, clipped: 2}},
      classes: [{id: 1, name: 'cacho', source_id: 1, annotations: 600}, {id: 2, name: 'folha', source_id: 2, annotations: 300}, {id: 7, name: 'praga', source_id: 7, annotations: 40}]};
    const io = a === 'io_list' ? {items: [IMP, RUN, EXP]}
      : a === 'io_get' ? Object.assign({}, IMP, {dataset_id: 1, report: rep, can_apply: true, folder_splits: {train: 100, val: 12, test: 8, none: 0, conflicts: 2},
          class_plan: {matched: 1, missing: [{id: 7, name: 'praga'}], conflicts: [{id: 2, name: 'folha', why: 'no dataset o id 2 é "tronco"'}], ontology: [{id: 1, name: 'cacho'}, {id: 2, name: 'tronco'}]}})
      : a === 'io_problems' ? {total: 8, page: 0, truncated: 0, problems: [{severity: 'warning', code: 'duplicate', file: 'img/b.jpg', ref: null, msg: 'igual a img/a.jpg'},
          {severity: 'error', code: 'bad_geometry', file: 'annotations/instances.json', ref: 17, msg: 'caixa com largura 0'}]}
      : a === 'io_apply' ? (window.__ioB = JSON.parse(opt.body), window.__ioA = (window.__ioA || 0) + 1, {ok: true, done: window.__ioA > 1, offset: window.__ioA * 60, total: 120})
      : {ok: true, id: 9, job_uuid: 'x', annotations: 900};
    return {ok: true, status: 200, json: async () => io};
  }
  const body = a === 'list' ? MOCK : a === 'history' ? HIST : a === 'install_get' ? {install: INST[q.get('id')]} : a === 'install_create' ? {ok: true, id: 8, status: 'queued'}
    : a === 'sched_config' && !(opt && opt.body) ? {config: MOCK.sched, categories: ['interactive', 'batch', 'training']}
    : a === 'sched_config' ? {ok: true, config: JSON.parse(opt.body).config}
    : a === 'metrics' ? {server_id: 1, res: 300, from: Math.floor(Date.now() / 1000) - 86400, series: SERIES}
    : a === 'job_log' || a === 'install_log' ? (() => { const all = (q.get('stream') === 'err' ? 'aviso: memória\\n'.repeat(3) : 'linha de saída\\n'.repeat(40)); const from = +q.get('from');
        window.__logs = (window.__logs || 0) + 1; const chunk = from === 0 ? all : (window.__logs %% 2 ? 'linha nova ' + window.__logs + '\\n' : '');
        window.__tot = (from === 0 ? 0 : from) + new TextEncoder().encode(chunk).length; return {total: window.__tot, base: 0, text: chunk, live: true}; })()
    : a === 'store_info' ? STORE : a === 'store_usage' ? STORE.usage
    : a === 'store_ls' ? (LS[q.get('bucket') + (q.get('prefix') ? '/' + q.get('prefix') : '')] || (q.get('token') ? {folders: [], files: [{key: 'vinhas/1/z.json', size: 10}], truncated: false} : LS['']))
    : a === 'store_find' ? {objects: [{bucket: 'ai-raw', key: 'sha256/9f/86/' + STORE.objects, name: 'fotos/a.jpg', size: 5000, sha256: '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08'}]}
    : a === 'store_test' ? {ok: true, cond_put: true, steps: [{id: 'auth', ok: true, msg: 'credenciais aceites (5 buckets visíveis)'}, {id: 'buckets', ok: true, msg: 'os 5 buckets existem'},
        {id: 'write', ok: true, msg: 'escrita em ai-experiments ok'}, {id: 'versioning', ok: true, msg: 'versões activas no ai-raw'}, {id: 'admin', ok: false, msg: 'sem permissão admin:ServerInfo (capacidade só por bucket)'}]}
    : a === 'store_buckets' ? {buckets: {'ai-raw': {ok: true, msg: 'já existia'}, 'ai-models': {ok: true, msg: 'criado; ciclo de vida'}}}
    : a === 'store_perms' ? {ok: true, rules: JSON.parse(opt.body).rules}
    : a === 'monitor' ? {config: MOCK.mon_config, alerts: MOCK.alerts, is_admin: true}
    : a === 'job_get' ? {job: Object.assign({log_inc: true, log: null}, JOBS[q.get('uuid')])} : a === 'job_create' ? {ok: true, uuid: '3f1c2b9a-7d4e-4a1b-9c2d-1e2f3a4b5c6d', id: 8} : {ok: true};
  return {ok: true, status: 200, json: async () => body}; };
window.onerror = (m, s, l) => { document.title = 'ERR ' + m + ' @' + l; };
</script></head><body><header style="background:#ffcc00;padding:10px">Cabeçalho do PK (simulado)</header><main style="padding:20px">%s</main>
<script>/* testes automáticos da interface: ?uitest=<nome> carrega tests/aiimage/ui/<nome>.test.js (tests/aiimage/test_ui.py) */
{ const t = new URLSearchParams(location.search).get('uitest'); if (t && /^[a-z0-9_-]+$/.test(t)) { const s = document.createElement('script'); s.src = '/uitest/' + t + '.test.js'; document.body.appendChild(s); } }</script></body></html>
""" % (json.dumps(MOCK), json.dumps(HIST), json.dumps(INST), json.dumps(JOBS), json.dumps(SERIES), json.dumps(STORE), json.dumps(LS), json.dumps(PJ_ACTIONS), tab)

root = tempfile.mkdtemp(prefix="aiimg-ui-")
PJ_DB = os.path.join(root, "projects.sqlite")
PJ_LOCK = threading.Lock()   # um pedido de cada vez: o SQLite recusa escritas em paralelo (o MySQL do PK não)


class Handler(http.server.SimpleHTTPRequestHandler):
    def _pj(self, body):
        from urllib.parse import urlparse, parse_qs
        q = {k: v[0] for k, v in parse_qs(urlparse(self.path).query).items()}
        uid, action = q.pop("uid", "2"), q.get("action", "")
        with PJ_LOCK:
            r = subprocess.run(["php", os.path.join(HERE, "projects_cli.php"), PJ_DB, action, "POST" if body is not None else "GET", uid],
                               input=json.dumps({"in": json.loads(body or "{}") if body else {}, "get": q}).encode(), stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        try:
            out = json.loads(r.stdout.decode())
        except ValueError:
            out = {"code": 500, "body": {"error": (r.stdout + r.stderr).decode()[-500:]}}
        raw = "raw" in out
        data = out["raw"].encode() if raw else json.dumps(out["body"]).encode()
        self.send_response(out["code"])
        self.send_header("Content-Type", "application/x-ndjson" if raw else "application/json")
        if raw:
            self.send_header("Content-Disposition", 'attachment; filename="%s"' % out["filename"])
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def _img(self):   # md_get simulado: PNG gerado (cor pelo sha; tiles com a grelha e o nível)
        import struct, zlib, hashlib
        from urllib.parse import urlparse, parse_qs
        q = {k: v[0] for k, v in parse_qs(urlparse(self.path).query).items()}
        h = hashlib.sha256((q.get("s", "") + q.get("v", "")).encode()).digest()
        w, ht = {"thumb": (256, 171), "preview": (1024, 683), "tiles": (512, 512), "orig": (1500, 1000)}.get(q.get("v"), (64, 64))
        z = int(q.get("z", 0) or 0)
        rows = b""
        for y in range(ht):
            line = bytearray()
            for x in range(w):
                edge = q.get("v") == "tiles" and (x < 2 or y < 2)
                stripe = ((x // (8 << min(z, 3))) + (y // (8 << min(z, 3)))) % 2
                line += bytes((255, 255, 255) if edge else ((h[0] + 40 * stripe) % 256, (h[1] + 30 * z) % 256, h[2]))
            rows += b"\x00" + bytes(line)
        ch = lambda t, d: struct.pack(">I", len(d)) + t + d + struct.pack(">I", zlib.crc32(t + d) & 0xFFFFFFFF)
        data = b"\x89PNG\r\n\x1a\n" + ch(b"IHDR", struct.pack(">IIBBBBB", w, ht, 8, 2, 0, 0, 0)) + ch(b"IDAT", zlib.compress(rows, 1)) + ch(b"IEND", b"")
        self.send_response(200)
        self.send_header("Content-Type", "image/png")
        self.send_header("Cache-Control", "private, max-age=31536000, immutable")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        if self.path.startswith("/api/aiimage.php?action=md_get"):
            return self._img()
        if self.path.startswith("/pj?") or self.path.startswith("/api/aiimage.php?action=ds_manifest"):
            return self._pj(None)
        return super().do_GET()

    def do_POST(self):
        if self.path.startswith("/pj?"):
            return self._pj(self.rfile.read(int(self.headers.get("Content-Length") or 0)).decode())
        self.send_error(404)
shutil.copytree(os.path.join(REPO, "assets", "aiimage", "app"), os.path.join(root, "assets", "aiimage", "app"))
shutil.copytree(os.path.join(REPO, "assets", "aiimage", "packages"), os.path.join(root, "assets", "aiimage", "packages"), ignore=shutil.ignore_patterns("*.py", "__pycache__"))
if os.path.isdir(os.path.join(HERE, "ui")): shutil.copytree(os.path.join(HERE, "ui"), os.path.join(root, "uitest"))
os.makedirs(os.path.join(root, "assets", "shell"))
shutil.copy(os.path.join(REPO, "assets", "shell", "pk_shell_term.js"), os.path.join(root, "assets", "shell"))
open(os.path.join(root, "remote_shell.html"), "wb").write(subprocess.check_output(["php", os.path.join(REPO, "tabs", "remote_shell.php")]))
open(os.path.join(root, "index.html"), "w", encoding="utf-8").write(html)
os.chdir(root)
print("http://127.0.0.1:%d/#/overview  (Ctrl+C para parar)" % PORT, flush=True)
try:
    http.server.ThreadingHTTPServer(("127.0.0.1", PORT), Handler).serve_forever()
except KeyboardInterrupt:
    pass
finally:
    shutil.rmtree(root, ignore_errors=True)
