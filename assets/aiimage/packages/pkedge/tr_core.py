# -*- coding: utf-8 -*-
"""Núcleo comum dos pacotes de treino do PK (cópia idêntica nos pacotes de treino e no pkedge: cada pacote é independente). Só biblioteca padrão; Pillow para abrir imagens.

Contratos: pedido pktrain/1 (spec.json + items.jsonl) → out/{result.json, metrics.jsonl, config.json, environment.json, classes.json, train.log, model/…};
pktrain-eval/1 (spec.json + truth.jsonl) → metrics.json + predictions.jsonl. Coordenadas: píxeis guardados no ficheiro original, sem aplicar a orientação EXIF (a convenção do PK).
Checkpoints: ckpt/last na pasta de trabalho em cada época (retoma no mesmo servidor) e, a cada N épocas, uma chave nova no MinIO (retoma noutro servidor); o meta.json
é o último ficheiro a sair, por isso um checkpoint sem ele está incompleto e não se usa."""
import hashlib
import json
import math
import os
import random
import shutil
import sys
import time

FORMAT, EVAL, RESULT, CKPT, PREDICT = "pktrain/1", "pktrain-eval/1", "pktrain-result/1", "pktrain-checkpoint/1", "pktrain-predict/1"
FORMAT_KD = "pktrain/2"   # pedido com professor: um pacote anterior recusa-o em vez de treinar sem a destilação
IOUS = [0.5 + 0.05 * i for i in range(10)]
MAX_DETS = 100          # por classe e imagem, como o COCO
BAD_MAX = 0.01          # fracção de imagens ilegíveis tolerada
HERE = os.path.dirname(os.path.abspath(__file__))


class TrainError(ValueError):
    pass


# ── ficheiros ──
def dump(path, obj):
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(obj, f, ensure_ascii=False, sort_keys=True, indent=1)
    os.replace(tmp, path)


def load(path):
    with open(path, encoding="utf-8") as f:
        return json.load(f)


def jsonl(path):
    with open(path, encoding="utf-8") as f:
        for l in f:
            if l.strip():
                yield json.loads(l)


def sha256(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for b in iter(lambda: f.read(1 << 20), b""):
            h.update(b)
    return h.hexdigest()


def place(src, dst):
    """Hardlink se der, senão cópia. Só para ficheiros nossos (checkpoints): os originais ligam-se com symlink e nunca se escrevem."""
    os.makedirs(os.path.dirname(dst), exist_ok=True)
    try:
        os.link(src, dst)
    except OSError:
        shutil.copyfile(src, dst)


def inputs(ctx, name):
    return [i["path"] for i in ctx.inputs if i.get("name") == name]


def one_input(ctx, name):
    p = inputs(ctx, name)
    if len(p) != 1:
        raise TrainError("a tarefa precisa de uma entrada «%s»" % name)
    return p[0]


# ── pedido ──
def read_request(ctx, fmt, framework, body):
    d = one_input(ctx, "pedido")
    spec = load(os.path.join(d, "spec.json"))
    if spec.get("format") != fmt and not (fmt == FORMAT and spec.get("format") == FORMAT_KD):
        raise TrainError("pedido noutro formato (%s): actualiza o pacote" % spec.get("format"))
    if spec.get("framework") != framework:
        raise TrainError("o pedido é para %s, não para %s" % (spec.get("framework"), framework))
    cl = spec["classes"]
    if [c["index"] for c in cl] != list(range(len(cl))) or not cl or len({c["id"] for c in cl}) != len(cl):
        raise TrainError("classes inválidas no pedido")
    p = os.path.join(d, body)
    if sha256(p) != spec["truth_sha" if fmt == EVAL else "items_sha256"]:
        raise TrainError("%s não corresponde ao pedido" % body)
    return spec, list(jsonl(p)), sha256(os.path.join(d, "spec.json"))


def clip_box(b, w, h):
    x1, y1, x2, y2 = max(0.0, min(b[0], w)), max(0.0, min(b[1], h)), max(0.0, min(b[2], w)), max(0.0, min(b[3], h))
    return [x1, y1, x2, y2] if x2 - x1 >= 1 and y2 - y1 >= 1 else None


def open_image(path):
    """RGB, com os píxeis tal como estão guardados (sem rodar pela orientação EXIF)."""
    from PIL import Image
    Image.MAX_IMAGE_PIXELS = None
    im = Image.open(path)
    if im.mode.startswith(("I", "F")):
        raise TrainError("imagem de %s bits: só se treina com RGB ou tons de cinzento de 8 bits" % im.mode)
    return im.convert("RGB")


def image_items(rows, man, classes, sizer):
    """[{sha256, path, w, h, split, anns:[(índice, caixa)]}] + ilegíveis. O conjunto de teste nunca devia cá chegar: se chegar, pára."""
    idx = {c["id"]: c["index"] for c in classes}
    out, bad, seen = [], [], {}
    for r in rows:
        if r["split"] not in ("train", "val"):
            raise TrainError("o pedido de treino traz imagens de «%s»" % r["split"])
        if r["sha256"] in seen:
            raise TrainError("a mesma imagem aparece duas vezes no pedido (%s)" % r["sha256"][:12])
        seen[r["sha256"]] = 1
        p = os.path.join(man, "files", r["sha256"])
        try:
            w, h = sizer(p)
        except Exception as e:
            bad.append({"sha256": r["sha256"], "error": str(e)[:200]})
            continue
        an = [(idx[a["class"]], clip_box(a["box"], w, h)) for a in r["anns"]]
        out.append({"sha256": r["sha256"], "path": p, "w": w, "h": h, "split": r["split"], "anns": [a for a in an if a[1]]})
    if len(bad) > max(BAD_MAX * len(rows), 0):
        raise TrainError("%d de %d imagens não se conseguem ler (ex.: %s: %s)" % (len(bad), len(rows), bad[0]["sha256"][:12], bad[0]["error"]))
    for s in ("train", "val"):
        if not any(i["anns"] for i in out if i["split"] == s):
            raise TrainError("sem objectos em «%s»" % s)
    return out, bad


# ── métricas (as mesmas definições do pacote pkactive) ──
def iou(a, b):
    i = max(0.0, min(a[2], b[2]) - max(a[0], b[0])) * max(0.0, min(a[3], b[3]) - max(a[1], b[1]))
    u = (a[2] - a[0]) * (a[3] - a[1]) + (b[2] - b[0]) * (b[3] - b[1]) - i
    return i / u if u > 0 else 0.0


def ap101(hits, n_gt):
    """Precisão média interpolada em 101 pontos (como o COCO). hits: [(confiança, acertou)]."""
    if not n_gt:
        return None
    hits = sorted(hits, key=lambda h: -h[0])
    tp = fp = 0
    rec, pre = [], []
    for _, ok in hits:
        tp, fp = tp + bool(ok), fp + (not ok)
        rec.append(tp / n_gt)
        pre.append(tp / (tp + fp))
    for i in range(len(pre) - 2, -1, -1):
        pre[i] = max(pre[i], pre[i + 1])
    tot, i = 0.0, 0
    for k in range(101):
        while i < len(rec) and rec[i] < k / 100 - 1e-12:
            i += 1
        tot += pre[i] if i < len(pre) else 0.0
    return tot / 101


def assign(cand, thr):
    """cand: por detecção (já por confiança), [(iou, j)] das anotações sobrepostas → [acertou]."""
    used, out = set(), []
    for c in cand:
        best = max(((v, -j) for v, j in c if j not in used and v >= thr - 1e-9), default=None)
        if best:
            used.add(-best[1])
        out.append(best is not None)
    return out


def _mean(v):
    v = [x for x in v if x is not None]
    return sum(v) / len(v) if v else None


def best_conf(hits, n_gt):
    """Limiar que maximiza F1 (IoU 0,5), sobre todas as classes juntas."""
    hits = sorted(hits, key=lambda h: -h[0])
    tp, best = 0, (-1.0, 0.25)
    for k, (c, ok) in enumerate(hits):
        tp += bool(ok)
        if k + 1 < len(hits) and hits[k + 1][0] == c:
            continue   # empates: só se corta entre confianças diferentes
        f = 2 * tp / (k + 1 + n_gt)
        if f > best[0]:
            best = (f, c)
    return max(0.001, min(0.99, math.floor(best[1] * 1e4) / 1e4))


def evaluate(truth, preds, classes, conf=None):
    """truth: [{sha256, known:[id], anns:[{class, box}]}]; preds: {sha: [(id, caixa, confiança)]}. Detecções de classes não verificadas nessa imagem não contam.
    conf None → escolhe o limiar (só se faz na validação)."""
    A, n_gt, n_im = {}, {}, {}
    for cid in classes:
        rows = []
        for t in truth:
            if cid not in t["known"]:
                continue
            gt = [a["box"] for a in t["anns"] if a["class"] == cid]
            pr = sorted((p for p in preds.get(t["sha256"], []) if p[0] == cid), key=lambda p: -p[2])[:MAX_DETS]
            n_im[cid], n_gt[cid] = n_im.get(cid, 0) + 1, n_gt.get(cid, 0) + len(gt)
            rows.append(([p[2] for p in pr], [[(v, j) for v, j in ((iou(g, p[1]), j) for j, g in enumerate(gt)) if v >= 0.5 - 1e-9] for p in pr]))
        if cid in n_im:
            A[cid] = {thr: [(c, ok) for cs, cand in rows for c, ok in zip(cs, assign(cand, thr))] for thr in IOUS}
    if not any(n_gt.values()):
        raise TrainError("sem anotações verificadas para medir")
    chosen = conf is None
    if chosen:
        conf = best_conf([h for a in A.values() for h in a[0.5]], sum(n_gt.values()))
    R = {}
    for cid, a in A.items():
        good = [ok for c, ok in a[0.5] if c >= conf]
        R[cid] = _row([ap101(a[t], n_gt[cid]) for t in IOUS], sum(good), len(good), n_gt[cid])
        R[cid]["images"] = n_im[cid]
    T = _row([None], sum(r["tp"] for r in R.values()), sum(r["tp"] + r["fp"] for r in R.values()), sum(n_gt.values()))
    T.update(ap50=_rd(_mean([r["ap50"] for r in R.values()])), ap=_rd(_mean([r["ap"] for r in R.values()])), images=len(truth))
    return {"conf": conf, "conf_from": "best_f1" if chosen else "given", "images": len(truth), "total": T, "classes": {str(k): v for k, v in R.items()}}


def _rd(v):
    return None if v is None else round(v, 4)


def _row(aps, tp, n, gt):
    return {"gt": gt, "tp": tp, "fp": n - tp, "fn": gt - tp, "ap50": _rd(aps[0]), "ap": _rd(_mean(aps)), "precision": _rd(tp / n) if n else None, "recall": _rd(tp / gt) if gt else None,
            "f1": _rd(2 * tp / (n + gt)) if n + gt else None}


# ── reprodutibilidade ──
def seed_all(seed):
    random.seed(seed)
    os.environ["PYTHONHASHSEED"] = str(seed)
    for name in ("numpy", "torch"):
        m = sys.modules.get(name)
        if m is not None:
            m.random.seed(seed % 2 ** 32) if name == "numpy" else m.manual_seed(seed)


def code_version(ctx):
    h = hashlib.sha256()
    for f in sorted(os.listdir(HERE)):
        if f.endswith(".py"):
            h.update(("%s %s\n" % (f, sha256(os.path.join(HERE, f)))).encode())
    s = getattr(ctx, "spec", None) or {}
    return {"name": s.get("package") or os.path.basename(HERE), "version": str(s.get("package_version") or ""), "code_sha256": h.hexdigest()}


def environment(libs):
    import platform
    from importlib import metadata
    e = {"python": platform.python_version(), "system": platform.platform()}
    for l in tuple(libs) + ("torch", "torchvision", "numpy", "Pillow"):
        try:
            e[l] = metadata.version(l)
        except metadata.PackageNotFoundError:
            pass
    t = sys.modules.get("torch")
    if t is not None and hasattr(t, "version"):
        e["cuda"] = t.version.cuda
        e["cudnn"] = str(t.backends.cudnn.version())
        if t.cuda.is_available():
            e["gpu"] = t.cuda.get_device_name(0)
            e["gpu_mem_mb"] = t.cuda.get_device_properties(0).total_memory // 1048576
    return e


class Tee:
    """Copia para train.log o que vai para o registo da tarefa (sem as linhas de progresso)."""
    def __init__(self, path):
        self.f, self.o, self.e = open(path, "a", encoding="utf-8", errors="replace"), sys.stdout, sys.stderr

    def __enter__(self):
        sys.stdout, sys.stderr = _Dup(self.o, self.f), _Dup(self.e, self.f)
        return self

    def __exit__(self, *a):
        sys.stdout, sys.stderr = self.o, self.e
        self.f.close()


class _Dup:
    def __init__(self, a, f):
        self.a, self.f = a, f

    def write(self, s):
        self.a.write(s)
        if not s.startswith("##pk-progress"):
            try:
                self.f.write(s)
            except ValueError:
                pass
        return len(s)

    def flush(self):
        self.a.flush()

    def __getattr__(self, k):
        return getattr(self.a, k)


# ── checkpoints ──
def valid_checkpoint(d, request_sha, framework):
    """meta.json de um checkpoint completo e deste mesmo pedido, ou None."""
    try:
        m = load(os.path.join(d, "meta.json"))
        if m.get("format") != CKPT or m["request_sha"] != request_sha or m["framework"] != framework or m["epoch"] < 1:
            return None
        for n, s in m["files"].items():
            if ".." in n.split("/") or n.startswith("/") or sha256(os.path.join(d, n)) != s:
                return None
        return m
    except (OSError, ValueError, KeyError, TypeError, AttributeError):
        return None


class Uploader:
    """Envia checkpoints durante o treino. Uma falha não pára o treino: fica no registo e o checkpoint seguinte volta a tentar."""
    def __init__(self, ctx, prefix):
        self.ctx, self.prefix, self.cl = ctx, prefix.replace("{run_id}", str(ctx.run_id or "")), None

    def send(self, d, meta):
        try:
            import pkagent_objstore as obj
            self.cl = self.cl or obj.Client(run_id=self.ctx.run_id)
            t0 = time.time()
            for n in list(meta["files"]) + ["meta.json"]:   # o meta.json no fim: sem ele o checkpoint não conta
                obj.upload(self.cl, os.path.join(d, n), "ai-experiments", "%s/e%05d/%s" % (self.prefix, meta["epoch"], n), name=os.path.basename(n), cache=False)
            self.ctx.log("checkpoint da época %d guardado no MinIO (%.0f s)" % (meta["epoch"], time.time() - t0))
            return True
        except Exception as e:   # noqa: BLE001
            self.ctx.log("AVISO: o checkpoint da época %d não foi enviado (%s: %s); o treino continua" % (meta["epoch"], type(e).__name__, str(e)[:200]))
            return False


class Job:
    """O que um backend precisa para treinar: dados preparados, retoma e registo por época."""
    def __init__(self, ctx, spec, request_sha, items, base_dir, uploader=None):
        self.ctx, self.spec, self.request_sha = ctx, spec, request_sha
        self.params, self.names, self.items, self.base_dir = spec["params"], [c["name"] for c in spec["classes"]], items, base_dir
        self.epochs, self.work = self.params["epochs"], ctx.workdir
        self.up = uploader or Uploader(ctx, spec["checkpoints"])
        self.distill, self.teacher_dir = spec.get("distill"), None   # {method, weight, temperature, teacher} e a pasta com o modelo professor
        self.rows, self.resume, self.start, self.finished, self.best_epoch, self.t0 = [], None, 0, False, None, time.time()
        self.spent, self._ep = 0.0, time.time()

    def find_resume(self):
        c = []
        old = (self.ctx.resume or {}).get("workdir") if isinstance(self.ctx.resume, dict) else None
        for w in [self.work, old]:
            c += [os.path.join(w, "ckpt", x) for x in ("last", "old")] if w else []
        c += inputs(self.ctx, "checkpoint")
        best = None
        for d in c:
            m = valid_checkpoint(d, self.request_sha, self.spec["framework"]) if os.path.isdir(d) else None
            if m and (best is None or m["epoch"] > best[1]["epoch"]):
                best = (d, m)
        if not best:
            if inputs(self.ctx, "checkpoint"):
                raise TrainError("o checkpoint indicado está incompleto ou é de outro pedido")
            return
        d, m = best
        self.resume = os.path.join(self.work, "resume")   # cópia própria: a rotação de ckpt/ não lhe toca
        if os.path.abspath(d) != os.path.abspath(self.resume):
            shutil.rmtree(self.resume, ignore_errors=True)
            shutil.copytree(d, self.resume)
        self.start, self.finished, self.best_epoch, self.spent = m["epoch"], bool(m.get("finished")), m.get("best_epoch"), float(m.get("seconds") or 0)
        self.rows = [r for r in jsonl(os.path.join(self.resume, "metrics.jsonl")) if r["epoch"] <= self.start]
        self.ctx.log("a retomar depois da época %d de %d" % (self.start, self.epochs))

    def split(self, s):
        return [i for i in self.items if i["split"] == s]

    def seconds(self):
        return int(self.spent + time.time() - self.t0)

    def epoch_end(self, epoch, best=False, **m):
        """Regista as métricas de uma época (1…N). Repetida → ignorada."""
        if self.rows and self.rows[-1]["epoch"] >= epoch:
            return
        now = time.time()
        r = {"epoch": epoch, "seconds": round(now - self._ep, 1)}
        self._ep = now
        for k, v in m.items():
            if k == "parts":
                r["parts"] = {a: round(float(b), 6) for a, b in v.items() if math.isfinite(float(b))}
            elif v is not None and math.isfinite(float(v)):
                r[k] = round(float(v), 8)
        self.rows.append(r)
        if best:
            self.best_epoch = epoch
        left = (self.seconds() / max(1, epoch)) * (self.epochs - epoch)
        self.ctx.progress(100.0 * epoch / self.epochs, "época %d de %d" % (epoch, self.epochs), step=epoch, total=self.epochs, eta=int(left),
                          metrics={k: v for k, v in r.items() if k != "parts"}, force=True)

    def checkpoint(self, epoch, files, finished=False):
        """files: {nome: caminho}. Guarda em ckpt/last (com troca atómica) e envia a cada checkpoint_every épocas."""
        root = os.path.join(self.work, "ckpt")
        new, last, old = (os.path.join(root, x) for x in ("new", "last", "old"))
        shutil.rmtree(new, ignore_errors=True)
        os.makedirs(new)
        for n, p in files.items():
            dst = os.path.join(new, n)
            os.makedirs(os.path.dirname(dst), exist_ok=True)
            shutil.copyfile(p, dst)
        self.write_metrics(os.path.join(new, "metrics.jsonl"))
        names = list(files) + ["metrics.jsonl"]
        meta = {"format": CKPT, "framework": self.spec["framework"], "run": self.spec["run"], "request_sha": self.request_sha, "epoch": epoch, "epochs": self.epochs, "best_epoch": self.best_epoch,
                "finished": bool(finished), "seconds": self.seconds(), "files": {n: sha256(os.path.join(new, n)) for n in names}}
        dump(os.path.join(new, "meta.json"), meta)
        shutil.rmtree(old, ignore_errors=True)
        if os.path.isdir(last):
            os.rename(last, old)
        os.rename(new, last)
        shutil.rmtree(old, ignore_errors=True)
        n = self.params["checkpoint_every"]
        if n and epoch % n == 0 and epoch < self.epochs and not finished:   # o último não: o modelo final sai já a seguir
            self.up.send(last, meta)

    def write_metrics(self, path):
        with open(path, "w", encoding="utf-8") as f:
            for r in self.rows:
                f.write(json.dumps(r, sort_keys=True) + "\n")


# ── professor e modelos exportados ──
def teacher_dir(ctx, spec):
    """Pasta com os ficheiros aprovados do professor (knowledge distillation), com as classes confirmadas."""
    d = one_input(ctx, "professor")
    want = {w["name"]: w["sha256"] for w in spec["distill"]["teacher"]["weights"]}
    for n, s in want.items():
        if not os.path.isfile(os.path.join(d, n)) or sha256(os.path.join(d, n)) != s:
            raise TrainError("o ficheiro %s do professor não corresponde ao aprovado" % n)
    if any(f not in want for f in os.listdir(d)):
        raise TrainError("a pasta do professor traz ficheiros que não foram aprovados")
    c = load(os.path.join(d, "classes.json")) if "classes.json" in want else None
    if c is None or [(x["index"], x["id"]) for x in c] != [(x["index"], x["id"]) for x in spec["classes"]]:
        raise TrainError("o professor não tem as mesmas classes, pela mesma ordem: a destilação não é possível (usa-o para pseudo-labels)")
    return d


def edge_model(d, threads=0):
    if os.environ.get("PK_TR_FAKE") == "1":
        return FakeEdge(d, threads)
    import edge_run
    return edge_run.Model(d, threads)


def edge_image(p):
    return p if os.environ.get("PK_TR_FAKE") == "1" else open_image(p)


# ── backend de testes ──
class FakeEdge:
    """Modelo exportado, nos testes: as mesmas «imagens» JSON; «lose» = objectos abaixo desta confiança que a quantização perdeu."""
    def __init__(self, d, threads):
        self.info, self.threads, self.engine = load(os.path.join(d, "edge.json")), threads or 1, "fake 1"
        self.m = load(os.path.join(d, self.info["file"]))

    def __call__(self, p, conf=None):
        n = [c["name"] for c in self.info["classes"]]
        d = [(n.index(o["class"]), o["box"], o.get("score", .9)) for o in fake_objects(self.m, p) if o["class"] in n]
        return [x for x in d if x[2] >= max(conf or 0, self.m.get("lose", 0))], {"pre": 1.0, "infer": 8.0 if self.m.get("lose") else 20.0, "post": 1.0}


def fake_objects(model, p):
    """Um modelo de testes pode trazer «only» (classes que vê), «shift» (caixas deslocadas) e «scale» (confianças)."""
    for o in load(p).get("objects", []):
        if o["class"] in (model.get("only") or [o["class"]]):
            yield {"class": o["class"], "box": [v + model.get("shift", 0) for v in o["box"]], "score": round(o.get("score", .9) * model.get("scale", 1), 4)}


class FakeBackend:
    """Só para testes (PK_TR_FAKE=1): «imagens» são JSON {"w","h","objects":[{"box","class","score"}]}; o «modelo» aprende em `epochs` passos."""
    libs, VRAM, layout = (), None, "yolo"

    def size(self, p):
        d = load(p)
        return d["w"], d["h"]

    def train(self, job):
        W = os.path.join(job.work, "fake")
        os.makedirs(W, exist_ok=True)
        st = load(os.path.join(job.resume, "state.json")) if job.resume else {"w": 0.0, "best": -1, "trace": []}
        if job.resume:
            shutil.copyfile(os.path.join(job.resume, "best.json"), os.path.join(W, "best.json"))
        for ep in range(job.start + 1, job.epochs + 1) if not job.finished else []:
            seed_all(job.params["seed"] + ep)
            st["trace"].append(round(random.random(), 6))
            st["w"] = ep / job.epochs
            better = st["w"] > st["best"]
            if better:
                st["best"] = st["w"]
                dump(os.path.join(W, "best.json"), dict({"w": st["w"], "trace": st["trace"]}, **({"distilled": job.distill["method"], "from": sorted(os.listdir(job.teacher_dir))} if job.distill else {})))
            job.epoch_end(ep, best=better, train_loss=1 - st["w"] / 2, val_loss=1 - st["w"] / 3, map50=st["w"], map=st["w"] / 2, precision=.9, recall=st["w"], lr=job.params["lr0"], parts=dict({"box": .1}, **({"kd": .2} if job.distill else {})))
            dump(os.path.join(W, "state.json"), st)
            job.checkpoint(ep, {"state.json": os.path.join(W, "state.json"), "best.json": os.path.join(W, "best.json")}, ep == job.epochs)
            if os.environ.get("PK_TR_DIE") == str(ep):
                raise SystemExit(143)
        return {"files": {"model.pt" if job.spec["framework"] in ("yolo", "libre") else "model.safetensors": os.path.join(W, "best.json")}}

    def predictor(self, model_dir, imgsz, names):
        f = [x for x in os.listdir(model_dir) if x.startswith("model.")]
        m = load(os.path.join(model_dir, f[0])) if f else {}

        def predict(p):
            return [(names.index(o["class"]), o["box"], o["score"]) for o in fake_objects(m, p) if o["class"] in names]
        return predict

    def export_onnx(self, model_dir, path, imgsz):
        dump(path, load(os.path.join(model_dir, next(x for x in os.listdir(model_dir) if x.startswith("model.")))))

    def quantize(self, src, dst, paths, load_):
        dump(dst, dict(load(src), lose=.5, trace=[]))

    def export_ncnn(self, model_dir, d, imgsz, half):
        raise TrainError("o ncnn não está instalado")

    def vram_mb(self):
        return 0

    def free(self):
        pass


def pick_backend(cls):
    return FakeBackend() if os.environ.get("PK_TR_FAKE") == "1" else cls()
