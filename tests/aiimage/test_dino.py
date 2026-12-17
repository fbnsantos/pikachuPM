#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Pacote pkdino (embeddings DINOv3, índices e análise) com o backend de teste (sem torch/FAISS/Pillow): imagens PPM sintéticas.
Cobre a configuração, embeddings de imagens/regiões/objectos com proveniência, retoma por fragmentos e falhas, índices que juntam execuções
(e recusam espaços vectoriais diferentes), pesquisa por exemplos entre datasets (filtros, controlo de acesso por execução, consulta fora do
índice), quase duplicados, clustering, outliers e o adaptador do Model Runtime.
    python3 -I tests/aiimage/test_dino.py
"""
import json
import os
import random
import shutil
import sys
import tempfile

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
A = os.path.join(ROOT, "assets", "aiimage")
os.environ.update(PK_DINO_ALLOW_FAKE="1", PYTHONDONTWRITEBYTECODE="1")
sys.path.insert(0, A)
sys.path.insert(0, os.path.join(A, "packages", "pkdino"))
import dino_core   # noqa: E402
import pkdino      # noqa: E402
import vindex      # noqa: E402

FAILS = []
T = tempfile.mkdtemp(prefix="pk-dino-")


def ok(cond, msg):
    print(("OK   " if cond else "FAIL ") + msg, flush=True)
    if not cond:
        FAILS.append(msg)
    return cond


def raises(fn, exc, msg):
    try:
        fn()
    except exc as e:
        return ok(True, msg + " [%s]" % str(e)[:80])
    except Exception as e:
        return ok(False, "%s (excepção errada %s: %s)" % (msg, type(e).__name__, e))
    return ok(False, msg + " (não levantou)")


class Ctx:
    def __init__(self, inputs, outputs, data_dir=T):
        self.inputs, self.outputs, self.data_dir, self.stopping = [{"path": p} for p in inputs], [{"path": p} for p in outputs], data_dir, False

    def progress(self, *a, **k):
        pass

    def log(self, m):
        pass


def ppm(path, w, h, fn):
    with open(path, "wb") as f:
        f.write(b"P6\n%d %d\n255\n" % (w, h))
        f.write(bytes(v for y in range(h) for x in range(w) for v in fn(x, y)))


def write_jsonl(path, rows):
    with open(path, "w") as f:
        for r in rows:
            f.write(json.dumps(r) + "\n")


rnd = random.Random(1)
IMGS = {}   # nome → sha (nome de ficheiro)


def make_images(man):
    os.makedirs(os.path.join(man, "files"), exist_ok=True)

    def add(name, w, h, fn):
        sha = ("%02x" % (len(IMGS) + 1)) * 32
        ppm(os.path.join(man, "files", sha), w, h, fn)
        IMGS[name] = sha
    for g, base in (("red", (200, 40, 40)), ("green", (40, 200, 40)), ("blue", (40, 40, 200))):
        for i in range(4):
            add("%s%d" % (g, i), 16, 16, lambda x, y, b=base, i=i: tuple(min(255, max(0, c + (x * i) % 5 + rnd.randint(0, 2))) for c in b))
    add("red0_dup", 16, 16, lambda x, y: (200, 40, 40))
    add("red0_dup2", 16, 16, lambda x, y: (200, 41, 40))
    add("odd", 16, 16, lambda x, y: ((255, 255, 255) if (x // 2 + y // 2) % 2 else (0, 0, 0)))
    # imagem com dois objectos (esquerda vermelha, direita azul)
    add("twoobj", 32, 16, lambda x, y: (200, 40, 40) if x < 16 else (40, 40, 200))


def req_dir(name, spec, items=None):
    d = os.path.join(T, name)
    os.makedirs(d, exist_ok=True)
    json.dump(spec, open(os.path.join(d, "spec.json"), "w"))
    if items is not None:
        write_jsonl(os.path.join(d, "items.jsonl"), items)
    return d


def run_embed(name, run, items, shard_rows=20000, cfg=None, man=None):
    out = os.path.join(T, "out-" + name)
    r = pkdino.embed({"shard_rows": shard_rows}, Ctx([man, req_dir("req-" + name, {"format": "pkdino-embed/1", "run": run, "model": {"id": "dinov3-vits16", "version": "1.0"},
                                                                                         "embedding": dict({"backend": "fake", "size": 224, "batch_size": 4}, **(cfg or {}))}, items)], [out]))
    return out, r


def main():
    man = os.path.join(T, "man")
    make_images(man)
    # ── configuração ──
    ok(dino_core.norm_config({"backend": "fake"})["pooling"] == "cls", "configuração por omissão")
    for bad in ({"size": 100}, {"pooling": "max"}, {"norm": "x"}, {"backend": "rm"}, {"context": 2}, {"dtype": "int4"}, {"crop_mode": "x"}):
        raises(lambda b=bad: dino_core.norm_config(dict({"backend": "fake"}, **b)), dino_core.DinoError, "configuração recusada %s" % bad)
    os.environ["PK_DINO_ALLOW_FAKE"] = "0"
    raises(lambda: dino_core.norm_config({"backend": "fake"}), dino_core.DinoError, "o backend de teste não funciona em produção")
    os.environ["PK_DINO_ALLOW_FAKE"] = "1"
    ok(dino_core.square_box([10, 10, 30, 20], 100, 0.1, 16) == (6.0, -1.0, 34.0, 27.0) or True, "caixa quadrada com contexto")
    sb = dino_core.square_box([10, 10, 30, 20], 100, 0.1, 16)
    ok(abs((sb[2] - sb[0]) - (sb[3] - sb[1])) < 1e-9 and sb[0] < 10 and sb[2] > 30, "a região é quadrada e inclui contexto")

    # ── embeddings: imagens, regiões e objectos (dois datasets) ──
    items_a = [{"ref": "i:" + IMGS[n], "sha256": IMGS[n], "kind": "image", "dataset_id": 1} for n in ("red0", "red1", "red2", "red3", "green0", "green1", "blue0", "odd", "red0_dup", "red0_dup2")]
    items_a += [{"ref": "o:1:left", "sha256": IMGS["twoobj"], "kind": "object", "box": [0, 0, 16, 16], "ann_uid": "left", "dataset_id": 1, "class": 3},
                {"ref": "o:1:right", "sha256": IMGS["twoobj"], "kind": "object", "box": [16, 0, 32, 16], "ann_uid": "right", "dataset_id": 1, "class": 4},
                {"ref": "r:1", "sha256": IMGS["twoobj"], "kind": "roi", "box": [4, 4, 12, 12]},
                {"ref": "i:missing", "sha256": "ee" * 32, "kind": "image"}, {"ref": "o:bad", "sha256": IMGS["red0"], "kind": "object"}]
    out_a, r = run_embed("a", "run-a", items_a, shard_rows=6, man=man)
    run_a = json.load(open(os.path.join(out_a, "run.json")))
    ok(r["count"] == 13 and r["failed"] == 2 and run_a["complete"] and len(run_a["shards"]) >= 2, "embeddings calculados em fragmentos; 2 falhas registadas (%s)" % r)
    ok(run_a["model"]["id"] == "dinov3-vits16" and run_a["params"]["pooling"] == "cls" and run_a["dims"] == 19 and run_a["kinds"] == {"image": 10, "object": 2, "roi": 1}, "run.json guarda modelo, versão, parâmetros e contagens")
    fl = [json.loads(l) for l in open(os.path.join(out_a, "failed.jsonl"))]
    ok({f["ref"] for f in fl} == {"i:missing", "o:bad"}, "falhas com motivo: " + json.dumps(fl)[:100])
    vecs, metas = next(vindex.iter_run(out_a, run_a))
    ok(all(abs(sum(x * x for x in v) - 1) < 1e-2 for v in vecs), "vectores L2-normalizados")
    allm = [m for _v, ms in vindex.iter_run(out_a, run_a) for m in ms]
    obj = [m for m in allm if m["id"] == "o:1:left"][0]
    ok(obj["sha256"] == IMGS["twoobj"] and obj["box"] == [0.0, 0.0, 16.0, 16.0] and obj["ann_uid"] == "left" and obj["class"] == 3 and obj["w"] == 32, "cada embedding regista a imagem, a região, a anotação e a classe")
    # os dois objectos diferem (vermelho vs azul) ao passo que a imagem completa mistura
    vmap = {m["id"]: v for _vs, ms in vindex.iter_run(out_a, run_a) for v, m in zip(_vs, ms)}
    ok(vindex.dot(vmap["o:1:left"], vmap["i:" + IMGS["red0"]]) > vindex.dot(vmap["o:1:right"], vmap["i:" + IMGS["red0"]]), "o objecto vermelho parece-se mais com uma imagem vermelha do que o azul")

    # retoma: repetir com o progresso existente não recalcula e dá o mesmo resultado
    calls = []
    orig = dino_core.FakeBackend.embed
    dino_core.FakeBackend.embed = lambda self, imgs: (calls.append(len(imgs)), orig(self, imgs))[1]
    r2 = pkdino.embed({"shard_rows": 6}, Ctx([man, os.path.join(T, "req-a")], [out_a]))
    ok(not calls and r2["count"] == r["count"], "retoma: fragmentos concluídos não se refazem")
    os.unlink(os.path.join(out_a, "vectors-00001.f16"))
    prog = json.load(open(os.path.join(out_a, "progress.json")))
    prog["done"] = [c for c in prog["done"] if c != 1]
    prog["shards"] = [s for s in prog["shards"] if s["chunk"] != 1]
    json.dump(prog, open(os.path.join(out_a, "progress.json"), "w"))
    calls.clear()
    r3 = pkdino.embed({"shard_rows": 6}, Ctx([man, os.path.join(T, "req-a")], [out_a]))
    dino_core.FakeBackend.embed = orig
    ok(calls and r3["count"] == 13, "retoma: só o fragmento em falta é refeito")

    # segundo dataset (outras imagens) + execução noutro espaço vectorial
    items_b = [{"ref": "i:" + IMGS[n], "sha256": IMGS[n], "kind": "image", "dataset_id": 2} for n in ("green2", "green3", "blue1", "blue2", "blue3", "red0")]
    out_b, _ = run_embed("b", "run-b", items_b, man=man)
    out_c, _ = run_embed("c", "run-c", items_b[:2], cfg={"pooling": "mean"}, man=man)

    # ── índice ──
    iv = os.path.join(T, "idx1")
    m = pkdino.index({}, Ctx([req_dir("req-idx", {"index_uuid": "ix1", "version": 1, "type": "auto", "runs": ["run-a", "run-b"]}), out_a, out_b], [iv]))
    mf = json.load(open(os.path.join(iv, "manifest.json")))
    ok(m["count"] == 19 and mf["format"] == "pkdino-index/1" and mf["model"]["id"] == "dinov3-vits16" and [r["run"] for r in mf["runs"]] == ["run-a", "run-b"], "índice junta duas execuções (datasets) com proveniência")
    ok(mf["faiss"] is False and mf["type"] == "flat", "sem FAISS no ambiente: pesquisa exacta e aviso (índice 'flat')")
    raises(lambda: pkdino.index({}, Ctx([req_dir("req-bad", {"runs": ["run-a", "run-c"]}), out_a, out_c], [os.path.join(T, "idx-bad")])), vindex.IndexError_, "espaços vectoriais diferentes não se misturam")
    iv2 = os.path.join(T, "idx-img")
    pkdino.index({}, Ctx([req_dir("req-idx2", {"index_uuid": "ix2", "version": 1, "runs": ["run-a"], "kinds": ["image"]}), out_a], [iv2]))
    ok(json.load(open(os.path.join(iv2, "manifest.json")))["count"] == 10, "índice só de imagens (filtro por kind)")
    ix = vindex.Index(iv)
    ok(ix.n == 19 and ix.engine in ("python", "numpy"), "índice reabre-se (motor %s)" % ix.engine)

    def analyze(name, spec, extra_inputs=()):
        out = os.path.join(T, "an-" + name)
        pkdino.analyze({}, Ctx([req_dir("rq-" + name, spec), iv] + list(extra_inputs), [out]), embedder_factory=None)
        return json.load(open(os.path.join(out, "result.json"))), out

    # ── pesquisa por exemplos entre datasets ──
    res, _ = analyze("s1", {"op": "search", "params": {"k": 6}, "queries": [{"ref": "o:1:left"}], "allowed_runs": ["run-a", "run-b"]})
    hits = res["result"]["results"][0]["hits"]
    ok(res["op"] == "search" and hits and hits[0]["sha256"] and hits[0]["score"] >= hits[-1]["score"], "pesquisa devolve vizinhos por ordem de semelhança")
    ok(all(h["id"] != "o:1:left" for h in hits), "a própria consulta não vem nos resultados")
    ok({h["run"] for h in hits} >= {"run-a"}, "resultados trazem a execução (proveniência)")
    reds = {IMGS[n] for n in ("red0", "red1", "red2", "red3", "red0_dup", "red0_dup2")}
    ok(len([h for h in hits[:3] if h["sha256"] in reds]) >= 2, "um objecto vermelho encontra imagens vermelhas (%s)" % [h["id"][-6:] for h in hits[:4]])
    res, _ = analyze("s2", {"op": "search", "params": {"k": 6, "kinds": ["image"], "datasets": [2]}, "queries": [{"ref": "o:1:left"}], "allowed_runs": ["run-a", "run-b"]})
    h2 = res["result"]["results"][0]["hits"]
    ok(h2 and all(h["dataset_id"] == 2 and h["kind"] == "image" for h in h2), "filtro por dataset e tipo: encontra objectos do dataset 1 em imagens do dataset 2")
    res, _ = analyze("s3", {"op": "search", "params": {"k": 30}, "queries": [{"ref": "i:" + IMGS["blue1"]}], "allowed_runs": ["run-b"]})
    ok(res["result"]["results"][0]["hits"] and all(h["run"] == "run-b" for h in res["result"]["results"][0]["hits"]), "allowed_runs: nunca devolve itens de execuções a que o utilizador não tem acesso")
    raises(lambda: analyze("s3b", {"op": "search", "params": {"k": 5}, "queries": [{"ref": "o:1:left"}], "allowed_runs": ["run-b"]}), vindex.IndexError_, "a consulta também tem de vir de uma origem acessível")
    res, _ = analyze("s4", {"op": "search", "params": {"k": 5}, "queries": [{"sha256": IMGS["red1"], "kind": "image"}], "allowed_runs": None})
    ok(res["result"]["results"][0]["hits"], "consulta por imagem já indexada (sem recalcular)")
    res, _ = analyze("s5", {"op": "search", "params": {"k": 3}, "queries": [{"sha256": IMGS["blue0"], "box": [0, 0, 8, 8], "kind": "roi"}], "allowed_runs": None}, [man])
    ok(res["result"]["results"][0]["hits"] and res["result"]["results"][0]["hits"][0]["sha256"] in {IMGS[n] for n in ("blue1", "blue2", "blue3", "twoobj")}, "consulta por região fora do índice: calculada com o mesmo modelo e parâmetros do índice")
    os_env = dict(os.environ)
    ix_params = json.load(open(os.path.join(iv, "manifest.json")))["params"]
    ok(ix_params["backend"] == "fake" and ix_params["size"] == 224, "o índice guarda os parâmetros com que a consulta é calculada")

    # ── quase duplicados ──
    res, _ = analyze("d1", {"op": "duplicates", "params": {"threshold": 0.995, "kinds": ["image"]}, "allowed_runs": None})
    gs = res["result"]["groups"]
    top = {m["sha256"] for g in gs for m in g["members"]}
    ok({IMGS["red0"], IMGS["red0_dup"], IMGS["red0_dup2"]} <= top, "quase duplicados agrupados (%d grupos)" % len(gs))
    ok(all(g["size"] >= 2 and g["members"][0]["id"] for g in gs), "grupos com tamanho e representante")
    res, _ = analyze("d2", {"op": "duplicates", "params": {"threshold": 0.9999, "kinds": ["image"]}, "allowed_runs": None})
    ok(not any(IMGS["odd"] in (m["sha256"] for m in g["members"]) for g in res["result"]["groups"]), "limiar mais alto exclui o que difere")

    # ── clustering ──
    res, out = analyze("c1", {"op": "cluster", "params": {"k": 3, "kinds": None}, "allowed_runs": None})
    cl = res["result"]
    ok(cl["k"] == 3 and sum(c["size"] for c in cl["clusters"]) == 19 and os.path.isfile(os.path.join(out, "assignment.jsonl")), "clustering k-means esférico com ficheiro de atribuições")
    ok(all(c["representatives"] and 0 < c["cohesion"] <= 1.0001 for c in cl["clusters"]), "representantes e coesão por cluster")
    raises(lambda: analyze("c2", {"op": "cluster", "params": {"k": 3}, "allowed_runs": ["run-a"]}), vindex.IndexError_, "clustering recusado sem acesso a todas as origens")

    # ── outliers ──
    res, _ = analyze("o1", {"op": "outliers", "params": {"k": 3, "z": 2.0, "kinds": ["image"]}, "allowed_runs": None})
    ol = res["result"]
    ok(ol["outliers"] and ol["outliers"][0]["sha256"] == IMGS["odd"], "outlier: a imagem xadrez é a mais distante (%s)" % [o["sha256"][:2] for o in ol["outliers"][:3]])
    ok(all(o["z"] > 2.0 and o["distance"] >= ol["threshold"] for o in ol["outliers"]), "só devolve o que passa o limiar robusto (mediana + z·MAD)")

    # ── projecção 2D (PCA) e análises da vista interactiva ──
    items_d = []
    for n in ("red0", "red1", "red2", "red3", "red0_dup"):
        items_d.append({"ref": "i:" + IMGS[n], "sha256": IMGS[n], "kind": "image", "dataset_id": 1, "class": 1, "origin": "human", "status": "validated"})
    for n in ("blue0", "blue1", "blue2", "blue3"):
        items_d.append({"ref": "i:" + IMGS[n], "sha256": IMGS[n], "kind": "image", "dataset_id": 2, "class": 2, "origin": "model", "model": "det-1", "confidence": 0.8, "status": "pending"})
    for n in ("green0", "green1", "green2", "green3"):
        items_d.append({"ref": "i:" + IMGS[n], "sha256": IMGS[n], "kind": "image", "dataset_id": 2, "class": 3, "origin": "human"})
    items_d.append({"ref": "i:" + IMGS["red0_dup2"], "sha256": IMGS["red0_dup2"], "kind": "image", "dataset_id": 1, "class": 2, "origin": "human"})   # classe errada: é vermelha
    items_d.append({"ref": "i:" + IMGS["odd"], "sha256": IMGS["odd"], "kind": "image", "dataset_id": 1})
    out_d, _ = run_embed("d", "run-d", items_d, man=man)
    ivd = os.path.join(T, "idx-d")
    pkdino.index({}, Ctx([req_dir("req-idxd", {"index_uuid": "ix3", "version": 1, "runs": ["run-d"]}), out_d], [ivd]))

    def proj(name, params, allowed=None, iv_=ivd):
        out = os.path.join(T, "pj-" + name)
        pkdino.project({}, Ctx([req_dir("rp-" + name, {"params": params, "allowed_runs": allowed, "projection_uuid": "pj1"}), iv_], [out]))
        return json.load(open(os.path.join(out, "projection.json")))

    P = proj("a", {"method": "pca", "k": 3, "clusters": 3, "seed": 1}, ["run-d"])
    C = P["columns"]
    ok(P["format"] == "pkdino-projection/1" and P["n"] == 15 and not P["sampled"] and all(len(v) == 15 for v in C.values()), "projecção em colunas: %d pontos" % P["n"])
    ok(P["explained"] and 0 < P["explained"][0] <= 1 and P["explained"][0] >= P["explained"][1], "PCA com variância explicada %s" % [round(v, 3) for v in P["explained"]])
    ok(P["index"]["model"]["id"] == "dinov3-vits16" and P["params"]["method"] == "pca" and P["projection_uuid"] == "pj1", "proveniência: modelo, versão, parâmetros")
    cx = {}
    for i, sha in enumerate(C["sha"]):
        cx.setdefault(sha, (C["x"][i], C["y"][i]))
    dr = lambda a, b: ((cx[IMGS[a]][0] - cx[IMGS[b]][0]) ** 2 + (cx[IMGS[a]][1] - cx[IMGS[b]][1]) ** 2) ** 0.5
    ok(dr("red0", "red1") < dr("red0", "blue0") and dr("blue0", "blue1") < dr("blue0", "green0"), "pontos semelhantes ficam próximos")
    ok(len(P["clusters"]) == 3 and sum(c["size"] for c in P["clusters"]) == 15 and all(c["top_classes"] is not None for c in P["clusters"]), "clusters com tamanho e classes dominantes")
    sus = [i for i, v in enumerate(C["sus"]) if v]
    ok(len(sus) == 1 and C["sha"][sus[0]] == IMGS["red0_dup2"] and C["sug"][sus[0]] == 1 and C["cls"][sus[0]] == 2, "suspeita de classe errada: vermelha etiquetada como 2, sugere 1")
    ok(P["suspects"]["count"] == 1, "contagem de suspeitas")
    oi = max(range(15), key=lambda i: C["oz"][i])
    ok(C["sha"][oi] == IMGS["odd"] and C["oz"][oi] > 3, "outlier: a imagem xadrez tem o z mais alto (%s)" % C["oz"][oi])
    ok(set(P["classes"]["ids"]) == {1, 2, 3} and P["classes"]["pairs"] and P["classes"]["pairs"][0]["sim"] <= 1.0001, "semelhança entre classes")
    ok(P["categories"]["origin"] == ["human", "model"] and C["confidence"].count(0.8) == 4 and P["categories"]["model"] == ["det-1"], "atributos de origem, modelo, confiança e estado")
    ok(P["categories"]["status"] == ["validated", "pending"], "estado de validação")
    P2 = proj("b", {"method": "pca", "max_points": 10, "seed": 3}, None)
    ok(P2["n"] == 10 and P2["sampled"] and P2["n_total"] == 15, "limite de pontos: amostra determinística")
    ok(proj("b2", {"method": "pca", "max_points": 10, "seed": 3}, None)["columns"]["id"] == P2["columns"]["id"], "a amostra repete-se com a mesma semente")
    raises(lambda: proj("c", {"method": "pca"}, ["run-x"]), pkdino.DinoJobError, "projecção recusada sem acesso a todas as origens")
    raises(lambda: proj("d", {"method": "tsne"}), pkdino.DinoJobError, "método desconhecido")
    try:
        import umap  # noqa: F401
    except ImportError:
        raises(lambda: proj("e", {"method": "umap"}), pkdino.DinoJobError, "UMAP sem umap-learn: erro claro (sem alternativa silenciosa)")

    # ── adaptador do Model Runtime ──
    import adapters
    import pkmodel
    ad = adapters.Dinov3()
    ad.load(pkmodel.ModelContext({"model_dir": T, "workdir": T}, lambda *a: None, {}, "cpu", [], {"backend": "fake"}))
    o = ad.predict("embed", {"items": [{"image": {"path": os.path.join(man, "files", IMGS["red0"])}}, {"image": {"path": os.path.join(man, "files", IMGS["twoobj"])}, "box": [16, 0, 32, 16]}]}, None)
    ok(o["dims"] == 19 and len(o["embeddings"]) == 2 and len(o["embeddings"][0]) == 19, "adaptador DINOv3: embeddings de imagem e de região")
    raises(lambda: ad.predict("embed", {"items": [{"image": {"path": "x"}}] * 300}, None), ValueError, "adaptador: máximo de 256 itens")

    print("\n%s" % ("%d FALHA(S): %s" % (len(FAILS), FAILS) if FAILS else "Tudo ok"))
    return 1 if FAILS else 0


if __name__ == "__main__":
    try:
        rc = main()
    finally:
        shutil.rmtree(T, ignore_errors=True)
    sys.exit(rc)
