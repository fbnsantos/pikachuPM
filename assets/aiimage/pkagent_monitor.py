# -*- coding: utf-8 -*-
"""Monitorização barata do servidor: /proc (CPU por diferença de /proc/stat, load, memória), disco e
GPUs NVIDIA (pkagent_gpu: NVML, ou nvidia-smi se não houver NVML). Sem dependências externas."""
import os
import platform
import shutil

import pk_aiimage_agent as boot
import pkagent_gpu


def _num(x):
    try:
        return float(x)
    except ValueError:
        return None


class Metrics:
    def __init__(self):
        self.prev = None
        self.gpu = pkagent_gpu.Gpu()   # NVML se existir (sem processos por heartbeat), senão nvidia-smi

    def cpu_pct(self):
        try:
            with open("/proc/stat") as f:
                v = [int(x) for x in f.readline().split()[1:]]
        except (OSError, ValueError):
            return None
        idle, total = v[3] + (v[4] if len(v) > 4 else 0), sum(v[:8])
        prev, self.prev = self.prev, (total, idle)
        if not prev or total <= prev[0]:
            return None
        return round(100.0 * (1 - (idle - prev[1]) / float(total - prev[0])), 1)

    @staticmethod
    def mem():
        try:
            d = {}
            with open("/proc/meminfo") as f:
                for line in f:
                    k, v = line.split(":", 1)
                    d[k] = int(v.split()[0]) * 1024
            return {"total": d["MemTotal"], "available": d.get("MemAvailable", d.get("MemFree", 0))}
        except (OSError, KeyError, ValueError):
            return None

    @staticmethod
    def disk():
        try:
            u = shutil.disk_usage(boot.HOME or "/")
            return {"path": boot.HOME, "total": u.total, "free": u.free}
        except OSError:
            return None

    def gpus(self):
        return self.gpu.dynamic()

    def gpu_procs(self):
        return self.gpu.procs()

    def collect(self):
        try:
            load = [round(x, 2) for x in os.getloadavg()]
        except OSError:
            load = None
        try:
            with open("/proc/uptime") as f:
                up = int(float(f.read().split()[0]))
        except (OSError, ValueError):
            up = None
        return {"cpu_pct": self.cpu_pct(), "load": load, "cores": os.cpu_count(), "mem": self.mem(),
                "disk": self.disk(), "gpus": self.gpus(), "python": platform.python_version(), "uptime": up}


def selftest():
    Metrics().collect()
