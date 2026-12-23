#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Pacote pkgenimg (imagens sintéticas) sem torch: tamanhos, sementes, lote com retoma, falhas, e o caminho diffusers com bibliotecas simuladas
(argumentos de cada modelo, 4 bits, colocação na GPU). NÃO prova que os modelos reais correm: isso só num servidor com GPU e os pesos.
    python3 -I tests/aiimage/test_genimg.py"""
import contextlib
import json
import os
import shutil
import sys
import tempfile
import types

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
A = os.path.join(ROOT, "assets", "aiimage")
sys.path.insert(0, A)
sys.path.insert(0, os.path.join(A, "packages", "pkgenimg"))
import genimg_batch as gb       # noqa: E402
import genimg_core as core      # noqa: E402

FAILS = []
T = tempfile.mkdtemp(prefix="pk-gi-")


def ok(c, m):
    print(("OK   " if c else "FAIL ") + m, flush=True)
    if not c:
        FAILS.append(m)


def raises(f, exc, m, txt=""):
    try:
        f()
        ok(False, m + " (não levantou)")
    except exc as e:
        ok(txt in str(e), m + ("" if txt in str(e) else " → " + str(e)))


# ── tamanhos e sementes ──
ok(core.fit(4000, 3000, 1) == (1184, 880), "12 MP → ~1 MP com a mesma proporção: %s" % (core.fit(4000, 3000, 1),))
ok(core.fit(640, 480, 1) == (640, 480), "uma imagem pequena não é aumentada")
ok(all(v % 16 == 0 and v >= 256 for w, h in ((100, 90), (1921, 1081), (300, 9000)) for v in core.fit(w, h, 1)), "sempre múltiplos de 16 e pelo menos 256")
ok(core.seed_for(7, "a" * 64, 0) == core.seed_for(7, "a" * 64, 0) != core.seed_for(7, "a" * 64, 1) != core.seed_for(7, "b" * 64, 0), "semente repetível e própria de cada variante e imagem")
raises(lambda: core.make_backend({"backend": "fake"}, T, "cpu"), core.GenError, "backend de teste recusado fora dos testes")
os.environ["PK_GENIMG_ALLOW_FAKE"] = "1"

# ── lote ──
man, req, outd = (os.path.join(T, x) for x in ("man", "req", "out"))
os.makedirs(os.path.join(man, "files"))
os.makedirs(req)
shas = ["%064x" % i for i in range(1, 6)]
for i, s in enumerate(shas[:4]):
    with open(os.path.join(man, "files", s), "w") as f:
        json.dump({"w": 640, "h": 480, "v": "boom" if i == 3 else "foto%d" % i}, f)


def spec(prompt="chuva", variants=2, **k):
    with open(os.path.join(req, "spec.json"), "w") as f:
        json.dump(dict({"format": gb.FORMAT, "run": "r1", "model": {"id": "m", "version": "1.0"}, "prompt": prompt, "seed": 5, "variants": variants, "config": {"backend": "fake"}}, **k), f)


spec()
with open(os.path.join(req, "items.jsonl"), "w") as f:
    f.write("".join(json.dumps({"sha256": s}) + "\n" for s in shas))


class Ctx:
    data_dir = T
    inputs = [{"path": man}, {"path": req}]
    outputs = [{"path": outd}]
    stopping = False
    prog = []

    def progress(self, *a):
        self.prog.append(a)


def results():
    o = []
    for n in sorted(os.listdir(outd)):
        if n.startswith("results-") and n.endswith(".jsonl"):
            with open(os.path.join(outd, n)) as f:
                o += [json.loads(x) for x in f]
    return o


before = {s: core.sha_file(os.path.join(man, "files", s)) for s in shas[:4]}
r = gb.batch({"shard_rows": 2}, Ctx())
R = results()
ok(r["complete"] and r["images"] == 6 and r["failed"] == 4 and r["shards"] == [0, 1, 2], "3 imagens × 2 variantes; a que falha e a que não chegou não param o lote: %s" % r)
ok(all(core.sha_file(os.path.join(outd, "images", x["sha256"] + ".jpg")) == x["sha256"] and os.path.getsize(os.path.join(outd, "images", x["sha256"] + ".jpg")) == x["size"] for x in R), "cada ficheiro confere com o SHA-256 e o tamanho indicados")
ok(all(os.path.isfile(os.path.join(outd, d, k + ".jpg")) for x in R for d, k in (("thumbs", x["sha256"]), ("before", x["src"]))), "miniaturas do resultado e do original")
ok(len({x["sha256"] for x in R}) == 6 and {x["src"] for x in R} == set(shas[:3]), "variantes diferentes, todas ligadas ao original")
ok(before == {s: core.sha_file(os.path.join(man, "files", s)) for s in shas[:4]}, "os originais ficam iguais")
with open(os.path.join(outd, "failed.jsonl")) as f:
    ff = [json.loads(x) for x in f]
ok(sorted({x["error"] for x in ff}) == ["CUDA out of memory", "original não transferido"] and len(ff) == 4, "falhas com o motivo")
ok(Ctx.prog and Ctx.prog[-1][0] <= 100 and not [n for n in os.listdir(os.path.join(outd, "images")) if n.startswith(".tmp")], "progresso até 100 % e sem temporários")

with open(os.path.join(outd, "progress.json")) as f:
    p = json.load(f)
os.unlink(os.path.join(outd, "results-00001.jsonl"))
p.update(done=[0, 2], images=4, failed=2)
with open(os.path.join(outd, "progress.json"), "w") as f:
    json.dump(p, f)
calls = []


class Spy(core.FakeBackend):
    def edit(self, im, *a):
        calls.append(im["v"])
        return super().edit(im, *a)


r = gb.batch({"shard_rows": 2}, Ctx(), engine=core.Engine(Spy({}, T, "cpu"), {}))
ok(r["images"] == 6 and calls == ["foto2", "foto2", "boom", "boom"] and sorted(x["sha256"] for x in results()) == sorted(x["sha256"] for x in R), "retoma: só o fragmento em falta, com o mesmo resultado: %s" % calls)

shutil.rmtree(outd)
c = Ctx()
c.stopping = True
ok(gb.batch({"shard_rows": 2}, c)["complete"] is False and not results(), "parar a meio não deixa fragmentos incompletos")
shutil.rmtree(outd)
spec("boom")
raises(lambda: gb.batch({"shard_rows": 1}, Ctx()), gb.BatchError, "tudo a falhar é um erro com o motivo", "CUDA out of memory")
spec(format="outro/1")
raises(lambda: gb.batch({}, Ctx()), gb.BatchError, "pedido noutro formato recusado", "actualiza")
spec(config={"backend": "diffusers"})
raises(lambda: gb.batch({}, Ctx()), gb.BatchError, "modelo por instalar: diz qual", "não está instalado")

# ── diffusers simulado ──
LOG = []


def fake_libs(free):
    class Part:
        @classmethod
        def from_pretrained(cls, d, **k):
            LOG.append((cls.__name__, k))
            return cls()

    class Pipe:
        @classmethod
        def from_pretrained(cls, d, **k):
            LOG.append(("pipe", k))
            return cls()

        def to(self, d):
            LOG.append(("to", d))

        def enable_model_cpu_offload(self):
            LOG.append(("offload", None))

        def set_progress_bar_config(self, **k):
            pass

        def __call__(self, **k):
            LOG.append(("call", k))
            return types.SimpleNamespace(images=[Im(k["width"], k["height"])])

    torch = types.ModuleType("torch")
    torch.bfloat16 = "bf16"
    torch.cuda = types.SimpleNamespace(mem_get_info=lambda: (free << 20, 0), memory_allocated=lambda: 0)
    torch.Generator = lambda d: types.SimpleNamespace(manual_seed=lambda s: ("gen", s))
    torch.inference_mode = contextlib.nullcontext
    dif, tra = types.ModuleType("diffusers"), types.ModuleType("transformers")
    dif.__version__ = "0.40"
    dif.Flux2KleinPipeline = type("Flux2KleinPipeline", (Pipe,), {})
    dif.QwenImageEditPlusPipeline = type("QwenImageEditPlusPipeline", (Pipe,), {})
    dif.QwenImageTransformer2DModel = type("QwenImageTransformer2DModel", (Part,), {})
    tra.Qwen2_5_VLForConditionalGeneration = type("Qwen2_5_VL", (Part,), {})
    for m, n in ((dif, "dif"), (tra, "tra")):
        m.BitsAndBytesConfig = lambda _n=n, **k: (_n, k)
    sys.modules.update(torch=torch, diffusers=dif, transformers=tra)


class Im:
    flat = False

    def __init__(self, w, h):
        self.width, self.height, self.size = w, h, (w, h)

    def convert(self, m):
        return self

    def resize(self, s, f):
        return Im(*s)

    def getextrema(self):
        return ((3, 3),) * 3 if Im.flat else ((0, 255),) * 3


def model(cls):
    d = os.path.join(T, cls)
    os.makedirs(d, exist_ok=True)
    with open(os.path.join(d, "model_index.json"), "w") as f:
        json.dump({"_class_name": cls, "transformer": ["diffusers", "QwenImageTransformer2DModel"], "text_encoder": ["transformers", "Qwen2_5_VLForConditionalGeneration"]}, f)
    return d


def last(k):
    return [x[1] for x in LOG if x[0] == k][-1]


fake_libs(48000)
e = core.Engine(core.make_backend({}, model("Flux2KleinPipeline"), "cuda:0"), {"max_mp": 1})
e.edit(Im(4000, 3000), "rain", 9)
k = last("call")
ok(e.be.placement == "gpu" and last("pipe") == {"torch_dtype": "bf16", "local_files_only": True}, "FLUX: todo na GPU, só com ficheiros locais")
ok(k["num_inference_steps"] == 4 and k["guidance_scale"] == 1.0 and (k["width"], k["height"]) == k["image"].size == (1184, 880) and k["generator"] == ("gen", 9) and "negative_prompt" not in k and "true_cfg_scale" not in k, "FLUX: 4 passos e só os argumentos que aceita")
ok(core.make_backend({"offload": True}, model("Flux2KleinPipeline"), "cuda:0").placement == "offload", "poupar memória respeitado")
fake_libs(12000)
ok(core.make_backend({}, model("Flux2KleinPipeline"), "cuda:0").placement == "offload", "sem memória livre que chegue: por componentes")
fake_libs(48000)
e = core.Engine(core.make_backend({}, model("QwenImageEditPlusPipeline"), "cuda:0"), {})
e.edit(Im(800, 608), "fog", 3)
k, q = last("call"), last("QwenImageTransformer2DModel")
ok(e.be.quant == "4bit" and q["quantization_config"][0] == "dif" and q["quantization_config"][1]["bnb_4bit_quant_type"] == "nf4" and q["subfolder"] == "transformer" and last("Qwen2_5_VL")["quantization_config"][0] == "tra"
   and set(last("pipe")) == {"torch_dtype", "local_files_only", "transformer", "text_encoder"}, "Qwen: transformer e text_encoder a 4 bits, cada um com a configuração da sua biblioteca")
ok(k["num_inference_steps"] == 40 and k["true_cfg_scale"] == 4.0 and k["guidance_scale"] == 1.0 and k["negative_prompt"] == " " and isinstance(k["image"], list), "Qwen: os argumentos dele")
Im.flat = True
raises(lambda: e.edit(Im(800, 608), "fog", 3), core.GenError, "imagem toda da mesma cor recusada", "vazia")
raises(lambda: core.make_backend({}, model("OutroPipeline"), "cuda:0"), core.GenError, "outro tipo de modelo recusado", "não suportado")
del sys.modules["diffusers"].Flux2KleinPipeline
raises(lambda: core.make_backend({}, model("Flux2KleinPipeline"), "cuda:0"), core.GenError, "diffusers antigo: diz o que fazer", "genimg")

# ── gravação real, se houver Pillow ──
try:
    from PIL import Image
except ImportError:
    print("SALTADO gravação do JPEG (sem Pillow)")
else:
    be = core.DiffusersBackend.__new__(core.DiffusersBackend)
    src, dst = os.path.join(T, "a.jpg"), os.path.join(T, "b.jpg")
    im = Image.new("RGB", (60, 40), (10, 200, 30))
    ex = Image.Exif()
    ex[274] = 6
    im.save(src, exif=ex)
    o = be.open(src)
    be.save(o, dst)
    with Image.open(dst) as j:
        ok(be.size(o) == (40, 60) and j.getexif()[270] == core.MARK and j.getexif().get(274) in (None, 1), "orientação do EXIF aplicada; o resultado leva a indicação de imagem sintética")
    Image.new("I;16", (8, 8)).save(os.path.join(T, "c.png"))
    raises(lambda: be.open(os.path.join(T, "c.png")), core.GenError, "16 bits recusado", "8 bits")

# ── adaptador, manifestos, pacote e receita ──
import adapters     # noqa: E402
ad = adapters.ImageEdit.__new__(adapters.ImageEdit)
ad.load(types.SimpleNamespace(params={"backend": "fake"}, model_dir=T, device="cpu"))
res = ad.predict("other", {"image": {"path": os.path.join(man, "files", shas[0])}, "prompt": "x"}, None)
ok(res["width"] == 640 and res["preview_jpeg_b64"], "adaptador: pré-visualização")
pj = json.load(open(os.path.join(A, "packages", "pkgenimg", "package.json"), encoding="utf-8"))
rc = json.load(open(os.path.join(A, "recipes", "genimg.json"), encoding="utf-8"))
import pkagent_executor     # noqa: E402
import pkagent_recipes      # noqa: E402
import pkmodel      # noqa: E402
ok(pkagent_executor.norm_plugin("pkgenimg.batch", pj["plugins"]["batch"])["runtime"] == "venv", "plugin aceite pelo executor do agente")
ok(pkagent_recipes.validate(rc) == [], "receita aceite pelo agente: %s" % pkagent_recipes.validate(rc))
for n, w in (("flux2-klein-4b", 18), ("qwen-image-edit-2511", 33)):
    m = json.load(open(os.path.join(A, "packages", "pkgenimg", "models", n + ".json"), encoding="utf-8"))
    names = [x["name"] for x in m["weights"]]
    ok(m["license"]["spdx"] == "Apache-2.0" and len(set(names)) == w and "model_index.json" in names and all(x["ref"].endswith("/1.0/" + x["name"]) for x in m["weights"])
       and m["runtime"]["venv"]["name"] == pj["plugins"]["batch"]["venv"]["name"] == rc["params"]["venv"]["default"] and m["dependencies"]["recipe"] == rc["id"] and m["tasks"] == pj["models"]["ImageEdit"]["tasks"], n + ": manifesto coerente com o pacote e a receita")
    pkmodel.norm_schema(m["io"]["other"]["input"])
    pkmodel.norm_schema(m["io"]["other"]["output"])
    pkmodel.norm_schema(m["params"])
shutil.rmtree(T, ignore_errors=True)
print("\n" + ("Tudo ok" if not FAILS else "FALHAS: %d" % len(FAILS)))
sys.exit(1 if FAILS else 0)
