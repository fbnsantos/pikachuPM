# -*- coding: utf-8 -*-
"""Monitorização barata do servidor: /proc (CPU por diferença de /proc/stat, load, memória), disco e
GPUs NVIDIA (pkagent_gpu: NVML, ou nvidia-smi se não houver NVML). Sem dependências externas."""
import os
import time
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

    @staticmethod
    def cpu_temp():
        """Temperatura mais alta dos sensores de CPU (hwmon coretemp/k10temp/zenpower/cpu_thermal; senão thermal_zone x86_pkg_temp)."""
        best = None
        try:
            for h in os.listdir("/sys/class/hwmon"):
                d = os.path.join("/sys/class/hwmon", h)
                try:
                    with open(os.path.join(d, "name")) as f:
                        name = f.read().strip()
                except OSError:
                    continue
                if name not in ("coretemp", "k10temp", "zenpower", "cpu_thermal", "soc_thermal"):
                    continue
                for n in os.listdir(d):
                    if n.startswith("temp") and n.endswith("_input"):
                        try:
                            with open(os.path.join(d, n)) as f:
                                t = int(f.read().strip()) / 1000.0
                        except (OSError, ValueError):
                            continue
                        if -40 < t < 150 and (best is None or t > best):
                            best = t
        except OSError:
            pass
        if best is None:
            try:
                for z in os.listdir("/sys/class/thermal"):
                    if not z.startswith("thermal_zone"):
                        continue
                    with open("/sys/class/thermal/%s/type" % z) as f:
                        if f.read().strip() not in ("x86_pkg_temp", "cpu-thermal", "soc-thermal"):
                            continue
                    with open("/sys/class/thermal/%s/temp" % z) as f:
                        t = int(f.read().strip()) / 1000.0
                    if -40 < t < 150 and (best is None or t > best):
                        best = t
            except (OSError, ValueError):
                pass
        return round(best, 1) if best is not None else None

    _procs_cache = {"at": 0, "v": None}

    def gpu_procs_cached(self, every=30):
        """Processos nas GPUs (pid, nome, MiB, GPU) — no máximo a cada 30 s e até 30 (nvidia-smi é lento)."""
        c = self._procs_cache
        if time.time() - c["at"] >= every:
            try:
                c["v"] = (self.gpu.procs() or [])[:30]
            except Exception:
                c["v"] = None
            c["at"] = time.time()
        return c["v"]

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
        gpus = self.gpus()
        return {"cpu_pct": self.cpu_pct(), "load": load, "cores": os.cpu_count(), "mem": self.mem(),
                "disk": self.disk(), "gpus": gpus, "python": platform.python_version(), "uptime": up,
                "cpu_temp": self.cpu_temp(), "gpu_procs": self.gpu_procs_cached() if gpus else None}


def selftest():
    Metrics().collect()
