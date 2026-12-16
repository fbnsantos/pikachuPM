# -*- coding: utf-8 -*-
"""Inventário do servidor: o que existe (recursos físicos e software), não o que está a ser usado.

CPU, RAM, armazenamento, sistema operativo, GPUs/VRAM/driver NVIDIA/CUDA (pkagent_gpu: NVML ou nvidia-smi),
Docker, NVIDIA Container Toolkit, Python e ambientes de execução (venv, conda, apptainer, frameworks
instalados — detectados sem os importar). É recolhido no arranque e depois de hora a hora (ou a pedido do
PK); o heartbeat leva só o digest e o inventário completo vai apenas quando muda (ver pkagent_comm).
"""
import glob
import hashlib
import importlib.util
import json
import os
import platform
import re
import shutil
import socket
import subprocess
import sys
import time

import pk_aiimage_agent as boot
import pkagent_gpu

EVERY = 3600                   # s entre recolhas
FS_REAL = {"ext2", "ext3", "ext4", "xfs", "btrfs", "zfs", "f2fs", "jfs", "reiserfs", "vfat", "exfat", "ntfs", "ntfs3", "fuseblk",
           "nfs", "nfs4", "cifs", "smb3", "lustre", "beegfs", "gpfs", "ceph", "fuse.glusterfs", "9p", "drvfs", "virtiofs"}
FRAMEWORKS = ("numpy", "torch", "torchvision", "tensorflow", "jax", "onnxruntime", "tensorrt", "ultralytics", "cv2", "PIL",
              "transformers", "sklearn")


def _run(cmd, timeout=5):
    """Saída de um comando (ou None). Só para o inventário: corre de hora a hora, nunca no heartbeat."""
    exe = shutil.which(cmd[0]) if not os.path.isabs(cmd[0]) else cmd[0]
    if not exe:
        return None
    try:
        r = subprocess.run([exe] + cmd[1:], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, universal_newlines=True, timeout=timeout)
    except (OSError, subprocess.SubprocessError):
        return None
    return r.stdout.strip() if r.returncode == 0 else None


def _ver(text):
    m = re.search(r"(\d+\.\d+(?:\.\d+)?)", text or "")
    return m.group(1) if m else None


def _read(path, default=""):
    try:
        with open(path) as f:
            return f.read()
    except OSError:
        return default


def cpu():
    info = _read("/proc/cpuinfo")
    model = None
    for key in ("model name", "Hardware", "Model", "cpu model", "Processor"):
        m = re.search(r"^%s\s*:\s*(.+)$" % key, info, re.M)
        if m:
            model = m.group(1).strip()
            break
    cores = set()
    pid = cid = None
    for line in info.splitlines() + [""]:
        if line.startswith("physical id"):
            pid = line.split(":")[1].strip()
        elif line.startswith("core id"):
            cid = line.split(":")[1].strip()
        elif not line.strip():
            if cid is not None:
                cores.add((pid, cid))
            pid = cid = None
    fl = re.search(r"^(?:flags|Features)\s*:\s*(.+)$", info, re.M)
    flags = set(fl.group(1).split()) if fl else set()
    try:
        allowed = len(os.sched_getaffinity(0))
    except (AttributeError, OSError):
        allowed = os.cpu_count()
    mhz = _read("/sys/devices/system/cpu/cpu0/cpufreq/cpuinfo_max_freq").strip()
    return {"model": (model or platform.processor() or "?")[:120], "arch": platform.machine(), "logical": os.cpu_count(),
            "physical": len(cores) or None, "sockets": len({p for p, _ in cores if p is not None}) or None, "allowed": allowed,
            "max_mhz": int(int(mhz) / 1000) if mhz.isdigit() else None,
            "flags": sorted(flags & {"avx", "avx2", "avx512f", "avx512_bf16", "amx_tile", "fma", "sse4_2", "asimd", "sve", "neon"})}


def memory():
    d = {}
    for line in _read("/proc/meminfo").splitlines():
        k, _, v = line.partition(":")
        if v.split() and v.split()[0].isdigit():
            d[k] = int(v.split()[0]) * 1024
    return {"total": d.get("MemTotal"), "swap": d.get("SwapTotal"), "hugepages": d.get("HugePages_Total")}


def storage():
    seen, out = set(), []
    for line in _read("/proc/mounts").splitlines():
        p = line.split()
        if len(p) < 3 or p[2] not in FS_REAL:
            continue
        mnt = p[1].replace("\\040", " ")
        if mnt.startswith(("/snap/", "/boot/efi", "/var/lib/docker", "/run/", "/usr/lib/wsl", "/usr/src/", "/init")):
            continue
        try:
            st, vf = os.stat(mnt), os.statvfs(mnt)
        except OSError:
            continue
        if st.st_dev in seen or not vf.f_blocks:
            continue
        seen.add(st.st_dev)
        dev = os.path.basename(p[0])
        base = re.sub(r"p?\d+$", "", dev) if not dev.startswith("nvme") else re.sub(r"p\d+$", "", dev)
        rot = _read("/sys/block/%s/queue/rotational" % base).strip()
        out.append({"mount": mnt[:120], "fs": p[2], "device": p[0][:80], "total": vf.f_blocks * vf.f_frsize,
                    "kind": "rede" if p[2] in ("nfs", "nfs4", "cifs", "smb3", "lustre", "beegfs", "gpfs", "ceph", "fuse.glusterfs") else
                            ("hdd" if rot == "1" else "ssd" if rot == "0" else None)})
        if len(out) >= 20:
            break
    data = boot.DATA_DIR or boot.HOME
    return {"filesystems": out, "data_dir": data, "data_mount": _mount_of(data, out)}


def _mount_of(path, fss):
    best = None
    for f in fss:
        if path and (path == f["mount"] or path.startswith(f["mount"].rstrip("/") + "/")) and (not best or len(f["mount"]) > len(best)):
            best = f["mount"]
    return best


def osinfo():
    rel = {}
    for line in _read("/etc/os-release").splitlines():
        k, _, v = line.partition("=")
        rel[k] = v.strip().strip('"')
    ver = _read("/proc/version")
    virt = "wsl" if "microsoft" in ver.lower() else ("container" if os.path.exists("/.dockerenv") or os.path.exists("/run/.containerenv") else None)
    if not virt:
        prod = _read("/sys/class/dmi/id/product_name").strip().lower()
        virt = next((v for v in ("kvm", "vmware", "virtualbox", "qemu", "hyper-v", "xen") if v in prod), None)
    libc = platform.libc_ver()
    return {"name": rel.get("PRETTY_NAME") or platform.system(), "id": rel.get("ID"), "version": rel.get("VERSION_ID"),
            "kernel": platform.release(), "hostname": socket.gethostname(), "virtualization": virt,
            "libc": "%s %s" % libc if libc[0] else None}


def cuda(driver, gpus):
    nvcc = _ver(_run(["nvcc", "--version"]) or "")
    if not nvcc:
        for p in sorted(glob.glob("/usr/local/cuda*/bin/nvcc"), reverse=True):
            nvcc = _ver(_run([p, "--version"]) or "")
            if nvcc:
                break
    libs = sorted({m.group(1) for m in re.finditer(r"libcudart\.so\.([\d.]+)", _run(["ldconfig", "-p"]) or "")})
    cudnn = sorted({m.group(1) for m in re.finditer(r"libcudnn\.so\.(\d+)", _run(["ldconfig", "-p"]) or "")})
    drv = driver.get("cuda")
    notes = []
    if gpus and not drv:
        notes.append("versão CUDA do driver desconhecida")
    if nvcc and drv and boot.vtuple(nvcc)[:2] > boot.vtuple(drv)[:2]:
        notes.append("toolkit CUDA %s é mais recente que o suportado pelo driver (%s): actualiza o driver" % (nvcc, drv))
    if not gpus:
        notes.append("sem GPU NVIDIA")
    return {"driver_max": drv, "toolkit": nvcc, "runtime_libs": libs[:6], "cudnn": cudnn[:4],
            "compute_caps": sorted({g["compute_cap"] for g in gpus if g.get("compute_cap")}),
            "usable": bool(gpus and drv), "notes": notes}


def containers():
    out = {}
    for eng in ("docker", "podman"):
        if not shutil.which(eng):
            continue
        e = {"version": _ver(_run([eng, "--version"]) or ""), "daemon": None, "runtimes": [], "gpu": False}
        info = _run([eng, "info", "--format", "{{json .}}"], timeout=8)
        if info:
            try:
                j = json.loads(info)
                e["daemon"] = True
                e["server_version"] = j.get("ServerVersion") or (j.get("version") or {}).get("Version")
                e["runtimes"] = sorted((j.get("Runtimes") or {}).keys())[:10]
                e["gpu"] = "nvidia" in e["runtimes"] or bool(j.get("CDISpecDirs") and glob.glob("/etc/cdi/nvidia*.y*ml"))
            except ValueError:
                pass
        else:
            sock = "/var/run/docker.sock" if eng == "docker" else None
            e["daemon"] = False if sock and os.path.exists(sock) else None
            e["note"] = "sem permissão para o daemon (grupo docker?)" if sock and os.path.exists(sock) else "daemon não acessível"
        out[eng] = e
    tk = {"ctk": _ver(_run(["nvidia-ctk", "--version"]) or ""), "cli": _ver(_run(["nvidia-container-cli", "--version"]) or ""),
          "runtime": bool(shutil.which("nvidia-container-runtime")), "cdi": bool(glob.glob("/etc/cdi/nvidia*.y*ml") or glob.glob("/var/run/cdi/nvidia*.y*ml"))}
    out["nvidia_toolkit"] = tk if (tk["ctk"] or tk["cli"] or tk["runtime"]) else None
    for eng in ("apptainer", "singularity"):
        if shutil.which(eng):
            out[eng] = {"version": _ver(_run([eng, "--version"]) or "")}
    return out


def python_envs():
    me = {"version": platform.python_version(), "executable": sys.executable, "implementation": platform.python_implementation(),
          "pip": importlib.util.find_spec("pip") is not None, "venv": importlib.util.find_spec("venv") is not None,
          "frameworks": sorted(n for n in FRAMEWORKS if _has(n))}
    interp = set()
    for d in os.environ.get("PATH", "/usr/bin").split(os.pathsep) + ["/usr/bin", "/usr/local/bin"]:
        for p in glob.glob(os.path.join(d, "python3.*")):
            if re.match(r".*/python3\.\d+$", p) and os.access(p, os.X_OK):
                interp.add(os.path.basename(p)[6:])
    envs = []
    home = boot.HOME or os.path.expanduser("~")
    conda = os.environ.get("CONDA_EXE") or next((p for p in (os.path.join(home, b, "bin", "conda") for b in ("miniconda3", "anaconda3", "miniforge3", "mambaforge"))
                                                 if os.path.exists(p)), None) or ("/opt/conda/bin/conda" if os.path.exists("/opt/conda/bin/conda") else None)
    if conda:
        base = os.path.dirname(os.path.dirname(conda))
        envs.append({"type": "conda", "name": "base", "path": base})
        for e in sorted(glob.glob(os.path.join(base, "envs", "*")))[:20]:
            envs.append({"type": "conda", "name": os.path.basename(e), "path": e, "python": _env_py(e)})
    for d in (os.path.join(home, ".virtualenvs"), os.path.join(home, "venvs"), os.path.join(home, ".venvs"), os.path.join(home, ".pyenv", "versions")):
        for e in sorted(glob.glob(os.path.join(d, "*")))[:20]:
            if os.path.exists(os.path.join(e, "bin", "python")):
                envs.append({"type": "pyenv" if ".pyenv" in d else "venv", "name": os.path.basename(e), "path": e, "python": _env_py(e)})
    return {"agent": me, "interpreters": sorted(interp, key=boot.vtuple), "conda": _ver(_run([conda, "--version"]) or "") if conda else None,
            "envs": envs[:40]}


def _has(mod):
    try:
        return importlib.util.find_spec(mod) is not None   # localiza o pacote sem o importar
    except (ImportError, ValueError):
        return False


def _env_py(path):
    for p in glob.glob(os.path.join(path, "lib", "python3.*")):
        return os.path.basename(p)[6:]
    cfg = _read(os.path.join(path, "pyvenv.cfg"))
    m = re.search(r"^version\w*\s*=\s*([\d.]+)", cfg, re.M)
    return m.group(1) if m else None


def collect(gpu=None):
    gpu = gpu or pkagent_gpu.Gpu()
    gpus = gpu.static()
    drv = gpu.driver() if gpus else {"driver": None, "nvml": None, "cuda": None}
    inv = {"schema": 1, "cpu": cpu(), "memory": memory(), "storage": storage(), "os": osinfo(),
           "gpu": {"source": gpu.source, "count": len(gpus), "devices": gpus, "driver": drv.get("driver"), "nvml": drv.get("nvml"),
                   "devices_present": bool(glob.glob("/dev/nvidia[0-9]*") or (os.path.exists("/dev/dxg") and os.path.exists("/usr/lib/wsl/lib/libnvidia-ml.so.1")))},
           "cuda": cuda(drv, gpus), "containers": containers(), "python": python_envs()}
    return inv


def digest(obj):
    return hashlib.sha256(json.dumps(obj, sort_keys=True, separators=(",", ":")).encode()).hexdigest()


class Inventory:
    """Inventário em cache no processo do agente; recolhe de novo de hora a hora ou quando o PK pede."""

    def __init__(self, gpu=None):
        self.gpu = gpu
        self.data, self.sha, self.at = None, None, 0

    def get(self, force=False):
        if force or self.data is None or time.time() - self.at > EVERY:
            try:
                self.data = collect(self.gpu)
            except Exception as e:   # nunca derruba o heartbeat
                boot.log("Inventário incompleto (%s: %s)" % (type(e).__name__, e))
                self.data = self.data or {"schema": 1, "error": str(e)[:200]}
            self.sha, self.at = digest(self.data), time.time()
        return self.data, self.sha


def selftest():
    """Rápido e sem comandos externos (corre antes de instalar releases e no PK): só as partes lidas de /proc e /sys."""
    inv = {"cpu": cpu(), "memory": memory(), "storage": storage(), "os": osinfo()}
    assert inv["cpu"]["logical"] and inv["memory"]["total"]
    assert digest(inv) == digest(json.loads(json.dumps(inv)))
