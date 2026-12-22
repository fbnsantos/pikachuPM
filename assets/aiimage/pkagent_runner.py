# -*- coding: utf-8 -*-
"""Corre um plugin dentro do processo do trabalho — em qualquer ambiente: o Python do agente, um ambiente virtual
isolado (python -I) ou um contentor Docker. Só usa a biblioteca padrão (o contentor e o venv não têm o agente).

    python3 pkagent_runner.py <spec.json>

spec (escrito pelo pkagent_executor): job_id, plugin, module, function, package_dir, params (já validados),
workdir, result_path, data_dir, models_dir, uuid, run_id, inputs, outputs, resume, agent_dir (só fora do Docker).

O plugin é  fn(params, ctx) -> dict. ctx dá: job_id, uuid, run_id, params, inputs, outputs, resume, workdir,
data_dir, log(msg), progress(pct=None, msg="", step=None, total=None, eta=None, metrics=None), save_state(dict),
load_state() (checkpoint em workdir/state.json; numa recuperação lê o da execução anterior), model_path(nome, versão),
stopping (True depois de SIGTERM). Entradas/resultados no MinIO (kind "s3", buckets ai-*) trazem "path": a pasta
local onde o agente já pôs as entradas, e onde o plugin escreve os resultados (enviados no fim, se terminar bem). O SIGTERM (cancelamento, timeout, limite) levanta SystemExit(143) no plugin: use
try/finally para gravar um checkpoint — o SIGKILL chega ao fim do período de graça.
O progresso vai para o stdout em linhas "##pk-progress {json}" (o monitor do trabalho lê-as); o resultado (dict JSON)
fica em result_path.
"""
import atexit
import json
import os
import shutil
import signal
import sys
import tempfile
import time
import traceback

MARK = "##pk-progress "


class Context:
    def __init__(self, spec):
        self.spec = spec
        self.job_id = spec.get("job_id")
        self.uuid = spec.get("uuid")
        self.run_id = spec.get("run_id")
        self.params = spec.get("params") or {}
        self.resume = spec.get("resume")
        self.data_dir = spec.get("data_dir")
        self.workdir = spec.get("workdir")
        # entradas/resultados do MinIO (ai-*): "path" é a pasta local (já preenchida / a preencher pelo plugin)
        absp = lambda refs: [dict(r, path=os.path.join(self.workdir, r["path"])) if isinstance(r, dict) and r.get("path") else r for r in refs or []]
        self.inputs = absp(spec.get("inputs"))
        self.outputs = absp(spec.get("outputs"))
        self.stopping = False
        self._last = 0.0
        os.makedirs(self.workdir, exist_ok=True)

    def log(self, msg):
        print(time.strftime("%H:%M:%S"), msg, flush=True)

    def progress(self, pct=None, msg="", step=None, total=None, eta=None, metrics=None, force=False):
        """Progresso estruturado (no máx. 1 por segundo, excepto force ou 100 %)."""
        now = time.time()
        if not force and now - self._last < 1 and (pct is None or pct < 100):
            return
        self._last = now
        o = {"msg": str(msg)[:120]}
        for k, v in (("pct", pct), ("step", step), ("total", total), ("eta", eta)):
            if v is not None:
                o[k] = v
        if metrics:
            o["metrics"] = metrics
        sys.stdout.write(MARK + json.dumps(o, default=str) + "\n")
        sys.stdout.flush()

    def _state_file(self, d):
        return os.path.join(d, "state.json") if d else None

    def save_state(self, state):
        p = self._state_file(self.workdir)
        with open(p + ".tmp", "w") as f:
            json.dump(state, f)
        os.replace(p + ".tmp", p)

    def load_state(self):
        dirs = [self.workdir] + ([self.resume.get("workdir")] if isinstance(self.resume, dict) else [])
        for d in dirs:
            p = self._state_file(d)
            if p and os.path.isfile(p):
                try:
                    with open(p) as f:
                        return json.load(f)
                except (OSError, ValueError):
                    continue
        return None

    def mark_cached(self, kind, ref):
        """Regista que `kind:ref` (s3, url, path) está agora na cache local deste servidor — o escalonador do PK
        prefere este servidor para tarefas com os mesmos dados. Melhor esforço: sem erro se a cache não for gravável."""
        if kind not in ("s3", "url", "path") or not isinstance(ref, str) or not ref or len(ref) > 300:
            return False
        p = os.path.join(self.data_dir or "", "cache", "index.json")
        try:
            try:
                with open(p) as f:
                    idx = json.load(f)
            except (OSError, ValueError):
                idx = {}
            keys = idx.get("keys") if isinstance(idx.get("keys"), dict) else {}
            keys["%s:%s" % (kind, ref.strip("/"))] = int(time.time())
            if len(keys) > 500:   # fica com as 500 mais recentes
                keys = dict(sorted(keys.items(), key=lambda kv: kv[1])[-500:])
            tmp = "%s.%d.tmp" % (p, os.getpid())
            with open(tmp, "w") as f:
                json.dump({"keys": keys}, f)
            os.replace(tmp, p)
            return True
        except OSError:
            return False

    def model_path(self, name, version=None):
        try:
            import pkagent_models   # fora do Docker (o agente está no sys.path)
            return pkagent_models.path(name, version)
        except ImportError:
            pass
        root = os.path.join(self.spec.get("models_dir") or "", name)
        vs = sorted(v for v in (os.listdir(root) if os.path.isdir(root) else []) if not v.startswith("."))
        if version:
            vs = [v for v in vs if v == version]
        if not vs:
            raise KeyError("modelo %s %s não disponível neste ambiente" % (name, version or ""))
        return os.path.join(root, vs[-1])


def _write_result(path, result):
    tmp = path + ".tmp"
    with open(tmp, "w") as f:
        json.dump(result if result is not None else {}, f, indent=1, default=str)
    os.replace(tmp, path)


def _short_sockets():
    """O multiprocessing cria sockets AF_UNIX em TMPDIR/pymp-XXXXXXXX/listener-XXXXXXXX (mais 32 caracteres) e o Linux só
    aceita 107: com a pasta de trabalho em TMPDIR, o DataLoader do PyTorch falhava com "AF_UNIX path too long" e o treino
    ficava parado. Só a pasta dos sockets passa para um sítio curto e privado (0700); os outros temporários ficam onde estavam."""
    if len(os.fsencode(tempfile.gettempdir())) + 32 <= 100:
        return
    for base in ("/tmp", "/var/tmp", "/dev/shm"):
        try:
            d = tempfile.mkdtemp(prefix="pkmp-", dir=base)
            break
        except OSError:
            continue
    else:
        return
    pid = os.getpid()
    atexit.register(lambda: os.getpid() == pid and shutil.rmtree(d, ignore_errors=True))
    import multiprocessing.process as mp
    mp.current_process()._config["tempdir"] = d   # é aqui que multiprocessing.util.get_temp_dir() a procura; os filhos herdam-na


def main(spec_path):
    with open(spec_path) as f:
        spec = json.load(f)
    if spec.get("agent_dir"):
        sys.path.insert(0, spec["agent_dir"])
    sys.path.insert(0, spec["package_dir"])
    ctx = Context(spec)

    def on_term(sig, _f):
        ctx.stopping = True
        raise SystemExit(143)
    signal.signal(signal.SIGTERM, on_term)
    _short_sockets()
    import importlib
    fn = getattr(importlib.import_module(spec["module"]), spec["function"])
    ctx.log("plugin %s (pacote %s %s, %s, %s)" % (spec.get("plugin"), spec.get("package"), spec.get("package_version"),
                                                 spec.get("runtime", "python"), sys.executable))
    result = fn(ctx.params, ctx)
    _write_result(spec["result_path"], result)
    ctx.progress(100, "concluído", force=True)


if __name__ == "__main__":
    if len(sys.argv) != 2:
        sys.exit("uso: pkagent_runner.py <spec.json>")
    try:
        main(sys.argv[1])
    except SystemExit:
        raise
    except BaseException:
        traceback.print_exc()
        sys.exit(1)
