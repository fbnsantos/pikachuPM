# -*- coding: utf-8 -*-
"""GPUs NVIDIA: NVML (libnvidia-ml, por ctypes — sem processos, barato a cada heartbeat) e nvidia-smi como
alternativa. Sem dependências externas; sem GPU/driver devolve listas vazias.

  gpu = Gpu()            # escolhe NVML ou nvidia-smi uma vez
  gpu.static()           # inventário: nomes, UUID, VRAM, capacidade de computação, driver, CUDA máx. do driver
  gpu.dynamic()          # métricas: utilização, VRAM usada/livre, temperatura, potência
  gpu.procs()            # processos de computação: pid, nome, VRAM, índice da GPU

Variáveis (testes): PK_AIIMAGE_NO_NVML=1 força o nvidia-smi; PK_AIIMAGE_NVML_LIB caminho da biblioteca;
PK_AIIMAGE_NVSMI comando nvidia-smi.
"""
import ctypes
import os
import re
import shutil
import subprocess

NVML_OK = 0
NVML_INSUFFICIENT_SIZE = 7
LIBS = ("libnvidia-ml.so.1", "libnvidia-ml.so", "/usr/lib/wsl/lib/libnvidia-ml.so.1",
        "/usr/lib/x86_64-linux-gnu/libnvidia-ml.so.1", "/usr/lib64/libnvidia-ml.so.1", "/usr/lib/aarch64-linux-gnu/libnvidia-ml.so.1")


def _num(x):
    try:
        return float(x)
    except (TypeError, ValueError):
        return None


class _Mem(ctypes.Structure):
    _fields_ = [("total", ctypes.c_ulonglong), ("free", ctypes.c_ulonglong), ("used", ctypes.c_ulonglong)]


class _Util(ctypes.Structure):
    _fields_ = [("gpu", ctypes.c_uint), ("memory", ctypes.c_uint)]


class _ProcV2(ctypes.Structure):   # nvmlProcessInfo_v2_t (…_v2): pid, usedGpuMemory, gpuInstanceId, computeInstanceId
    _fields_ = [("pid", ctypes.c_uint), ("used", ctypes.c_ulonglong), ("gi", ctypes.c_uint), ("ci", ctypes.c_uint)]


class _ProcV1(ctypes.Structure):   # nvmlProcessInfo_v1_t (drivers antigos)
    _fields_ = [("pid", ctypes.c_uint), ("used", ctypes.c_ulonglong)]


class Nvml:
    """Interface mínima à NVML. Cada função em falta/erro devolve None (drivers diferentes têm funções diferentes)."""

    def __init__(self):
        self.lib = None
        if os.environ.get("PK_AIIMAGE_NO_NVML"):
            return
        for name in ([os.environ["PK_AIIMAGE_NVML_LIB"]] if os.environ.get("PK_AIIMAGE_NVML_LIB") else []) + list(LIBS):
            try:
                lib = ctypes.CDLL(name)
            except OSError:
                continue
            init = getattr(lib, "nvmlInit_v2", None) or getattr(lib, "nvmlInit", None)
            if init and init() == NVML_OK:
                self.lib = lib
                break
        self.handles = []
        if self.lib:
            n = ctypes.c_uint(0)
            if self._call("nvmlDeviceGetCount_v2", ctypes.byref(n)) is None and self._call("nvmlDeviceGetCount", ctypes.byref(n)) is None:
                n.value = 0
            for i in range(n.value):
                h = ctypes.c_void_p()
                if self._call("nvmlDeviceGetHandleByIndex_v2", ctypes.c_uint(i), ctypes.byref(h)) is None:
                    self._call("nvmlDeviceGetHandleByIndex", ctypes.c_uint(i), ctypes.byref(h))
                self.handles.append(h)

    def ok(self):
        return self.lib is not None

    def _call(self, fn, *args):
        f = getattr(self.lib, fn, None)
        if f is None:
            return None
        try:
            rc = f(*args)
        except Exception:   # assinatura inesperada numa versão do driver: ignora essa função
            return None
        return True if rc == NVML_OK else None

    def _str(self, fn, *args, size=96):
        buf = ctypes.create_string_buffer(size)
        if self._call(fn, *(args + (buf, ctypes.c_uint(size)))) is None:
            return None
        return buf.value.decode("utf-8", "replace")

    def _uint(self, fn, *args):
        v = ctypes.c_uint(0)
        return v.value if self._call(fn, *(args + (ctypes.byref(v),))) else None

    def driver(self):
        cuda = ctypes.c_int(0)
        ok = self._call("nvmlSystemGetCudaDriverVersion_v2", ctypes.byref(cuda)) or self._call("nvmlSystemGetCudaDriverVersion", ctypes.byref(cuda))
        return {"driver": self._str("nvmlSystemGetDriverVersion", size=80), "nvml": self._str("nvmlSystemGetNVMLVersion", size=80),
                "cuda": ("%d.%d" % (cuda.value // 1000, (cuda.value % 1000) // 10)) if ok and cuda.value else None}

    def static(self):
        out = []
        for i, h in enumerate(self.handles):
            m, major, minor = _Mem(), ctypes.c_int(0), ctypes.c_int(0)
            cc = self._call("nvmlDeviceGetCudaComputeCapability", h, ctypes.byref(major), ctypes.byref(minor))
            plim = self._uint("nvmlDeviceGetPowerManagementLimit", h)
            out.append({"index": i, "name": self._str("nvmlDeviceGetName", h), "uuid": self._str("nvmlDeviceGetUUID", h),
                        "vram_mb": round(m.total / 1048576) if self._call("nvmlDeviceGetMemoryInfo", h, ctypes.byref(m)) else None,
                        "compute_cap": "%d.%d" % (major.value, minor.value) if cc else None,
                        "power_limit_w": round(plim / 1000.0) if plim else None})
        return out

    def dynamic(self):
        out = []
        for h in self.handles:
            m, u = _Mem(), _Util()
            hm = self._call("nvmlDeviceGetMemoryInfo", h, ctypes.byref(m))
            hu = self._call("nvmlDeviceGetUtilizationRates", h, ctypes.byref(u))
            pw = self._uint("nvmlDeviceGetPowerUsage", h)
            out.append({"name": (self._str("nvmlDeviceGetName", h) or "")[:80], "util": float(u.gpu) if hu else None,
                        "mem_used": round(m.used / 1048576) if hm else None, "mem_total": round(m.total / 1048576) if hm else None,
                        "temp": _num(self._uint("nvmlDeviceGetTemperature", h, ctypes.c_int(0))),
                        "power_w": round(pw / 1000.0) if pw else None})
        return out

    def procs(self):
        out = []
        for i, h in enumerate(self.handles):
            for fn, st in (("nvmlDeviceGetComputeRunningProcesses_v2", _ProcV2), ("nvmlDeviceGetComputeRunningProcesses", _ProcV1)):
                f = getattr(self.lib, fn, None)
                if f is None:
                    continue
                n = ctypes.c_uint(0)
                try:
                    rc = f(h, ctypes.byref(n), None)
                    if rc not in (NVML_OK, NVML_INSUFFICIENT_SIZE):
                        continue
                    n = ctypes.c_uint(n.value + 8)
                    arr = (st * n.value)()
                    if f(h, ctypes.byref(n), arr) != NVML_OK:
                        continue
                except Exception:
                    continue
                for p in arr[:n.value]:
                    out.append({"pid": int(p.pid), "name": _pname(p.pid), "mem": round(p.used / 1048576) if p.used < 2 ** 62 else None, "gpu": i})
                break
        return out


def _pname(pid):
    try:
        with open("/proc/%d/comm" % pid) as f:
            return f.read().strip()[:60]
    except OSError:
        return "?"


class Smi:
    """nvidia-smi: um processo por chamada (usado só quando a NVML não está disponível)."""

    def __init__(self):
        self.cmd = os.environ.get("PK_AIIMAGE_NVSMI") or shutil.which("nvidia-smi")

    def ok(self):
        return bool(self.cmd)

    def run(self, args, timeout=10):
        try:
            r = subprocess.run([self.cmd] + args, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, universal_newlines=True, timeout=timeout)
        except (OSError, subprocess.SubprocessError):
            return None
        return r.stdout if r.returncode == 0 else None

    def query(self, fields, kind="gpu"):
        out = self.run(["--query-%s=%s" % (kind, fields), "--format=csv,noheader,nounits"])
        if out is None:
            return None
        return [[x.strip() for x in line.split(",")] for line in out.strip().splitlines() if line.strip()]

    def driver(self):
        head = self.run([]) or ""
        m = re.search(r"CUDA Version:\s*([\d.]+)", head)
        rows = self.query("driver_version") or [[None]]
        return {"driver": rows[0][0] if rows and rows[0] else None, "nvml": None, "cuda": m.group(1) if m else None}

    def static(self):
        rows = self.query("index,name,uuid,memory.total,compute_cap,power.limit")
        cc = True
        if rows is None:   # drivers antigos não têm compute_cap
            rows, cc = self.query("index,name,uuid,memory.total,power.limit"), False
        out = []
        for p in rows or []:
            if cc and len(p) >= 6:
                out.append({"index": int(_num(p[0]) or 0), "name": p[1][:80], "uuid": p[2][:80], "vram_mb": _num(p[3]),
                            "compute_cap": p[4] if re.match(r"^\d+\.\d+$", p[4]) else None, "power_limit_w": _num(p[5])})
            elif len(p) >= 5:
                out.append({"index": int(_num(p[0]) or 0), "name": p[1][:80], "uuid": p[2][:80], "vram_mb": _num(p[3]),
                            "compute_cap": None, "power_limit_w": _num(p[4])})
        return out

    def dynamic(self):
        rows = self.query("name,utilization.gpu,memory.used,memory.total,temperature.gpu,power.draw")
        return [{"name": p[0][:80], "util": _num(p[1]), "mem_used": _num(p[2]), "mem_total": _num(p[3]), "temp": _num(p[4]),
                 "power_w": _num(p[5])} for p in (rows or []) if len(p) >= 6]

    def procs(self):
        rows = self.query("pid,process_name,used_memory,gpu_uuid", "compute-apps")
        idx = {g["uuid"]: g["index"] for g in self.static()} if rows else {}
        return [{"pid": int(p[0]) if p[0].isdigit() else None, "name": os.path.basename(p[1])[:60], "mem": _num(p[2]), "gpu": idx.get(p[3])}
                for p in (rows or []) if len(p) >= 4]


class Gpu:
    def __init__(self):
        n = Nvml()
        self.backend = n if n.ok() else Smi()
        self.source = "nvml" if n.ok() else ("nvidia-smi" if self.backend.ok() else None)

    def static(self):
        return self.backend.static() if self.source else []

    def driver(self):
        return self.backend.driver() if self.source else {"driver": None, "nvml": None, "cuda": None}

    def dynamic(self):
        return self.backend.dynamic() if self.source else None

    def procs(self):
        return self.backend.procs() if self.source else []


def selftest():
    g = Gpu()
    assert isinstance(g.static(), list) and isinstance(g.procs(), list)
