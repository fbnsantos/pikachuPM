# -*- coding: utf-8 -*-
"""Monitorização barata do servidor: /proc (CPU por diferença de /proc/stat, load, memória), disco e
GPUs NVIDIA (nvidia-smi, só se existir). Sem dependências externas."""
import os
import platform
import shutil
import subprocess

import pk_aiimage_agent as boot


def _num(x):
    try:
        return float(x)
    except ValueError:
        return None


class Metrics:
    def __init__(self):
        self.prev = None
        self.has_nvsmi = shutil.which("nvidia-smi") is not None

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

    def _nvsmi(self, query, kind="gpu"):
        if not self.has_nvsmi:
            return None
        try:
            r = subprocess.run(["nvidia-smi", "--query-%s=%s" % (kind, query), "--format=csv,noheader,nounits"],
                               stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, universal_newlines=True, timeout=10)
        except (OSError, subprocess.SubprocessError):
            return None
        return [[x.strip() for x in line.split(",")] for line in r.stdout.strip().splitlines() if line.strip()]

    def gpus(self):
        rows = self._nvsmi("name,utilization.gpu,memory.used,memory.total,temperature.gpu")
        if rows is None:
            return None
        return [{"name": p[0][:80], "util": _num(p[1]), "mem_used": _num(p[2]), "mem_total": _num(p[3]), "temp": _num(p[4])}
                for p in rows if len(p) >= 5]

    def gpu_procs(self):
        rows = self._nvsmi("pid,process_name,used_memory", "compute-apps")
        return [{"pid": int(p[0]) if p[0].isdigit() else None, "name": os.path.basename(p[1])[:60], "mem": _num(p[2])}
                for p in (rows or []) if len(p) >= 3]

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
