# -*- coding: utf-8 -*-
"""Pacote pkmedia (derivados de imagens nos servidores emparelhados): cabeçalhos, PNG, rasterização de máscaras
(polígonos com buracos, RLE, PNG, semântico), sobreposição, metadados e a execução do plugin (índice, retoma, falhas).
Com Pillow instalado testa também miniaturas WebP, tiles, 16 bits e o referencial original (sem rodar pela EXIF).
Uso: python3 -I tests/aiimage/test_pkmedia.py   (código 0 = tudo ok)"""
import hashlib
import json
import os
import shutil
import struct
import sys
import tempfile
import zlib

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, "..", "..", "assets", "aiimage", "packages", "pkmedia"))
import pkmedia as M  # noqa: E402

FAILS = [0]


def ok(c, msg):
    print(("OK   " if c else "FAIL ") + msg)
    if not c:
        FAILS[0] += 1


def png_gray(w, h, vals, bits=8):
    rows = b"".join(b"\x00" + (bytes(vals[y * w:(y + 1) * w]) if bits == 8 else b"".join(struct.pack(">H", v) for v in vals[y * w:(y + 1) * w])) for y in range(h))
    ch = lambda t, d: struct.pack(">I", len(d)) + t + d + struct.pack(">I", zlib.crc32(t + d) & 0xFFFFFFFF)
    return b"\x89PNG\r\n\x1a\n" + ch(b"IHDR", struct.pack(">IIBBBBB", w, h, bits, 0, 0, 0, 0)) + ch(b"IDAT", zlib.compress(rows)) + ch(b"IEND", b"")


def jpeg_header(w, h):
    return b"\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xff\xc0\x00\x11\x08" + struct.pack(">HH", h, w) + b"\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01\xff\xd9"


def tiff_header(w, h, bands, bits):
    ent = [(256, 3, 1, w), (257, 3, 1, h), (258, 3, 1, bits), (277, 3, 1, bands)]
    d = b"II*\x00" + struct.pack("<I", 8) + struct.pack("<H", len(ent))
    for t, ty, c, v in ent:
        d += struct.pack("<HHI", t, ty, c) + struct.pack("<HH", v, 0)
    return d + b"\x00\x00\x00\x00"


tmp = tempfile.mkdtemp(prefix="pkmedia_")
try:
    # ── cabeçalhos ──
    p = os.path.join(tmp, "a.png")
    open(p, "wb").write(png_gray(7, 5, [0] * 35))
    ok(M.sniff(p) == {"format": "png", "width": 7, "height": 5, "bits": 8, "bands": 1}, "PNG: dimensões, bits e bandas só do cabeçalho")
    open(p, "wb").write(jpeg_header(4000, 3000))
    s = M.sniff(p)
    ok(s["format"] == "jpeg" and s["width"] == 4000 and s["height"] == 3000 and s["bands"] == 3, "JPEG: SOF lido sem descodificar")
    open(p, "wb").write(tiff_header(9000, 6000, 10, 16))
    s = M.sniff(p)
    ok(s == {"format": "tiff", "width": 9000, "height": 6000, "bands": 10, "bits": 16}, "TIFF multiespectral: 10 bandas de 16 bits no cabeçalho")
    open(p, "wb").write(b"lixo" * 20)
    ok(M.sniff(p) == {"format": None}, "ficheiro desconhecido")

    # ── PNG ida e volta (8 e 16 bits) ──
    q = os.path.join(tmp, "m.png")
    M.png_write(q, 5, 3, [bytes([1, 2, 3, 4, 5]), bytes([0] * 5), bytes([9] * 5)], 8, 0)
    ok(M.png_decode(open(q, "rb").read()) == (5, 3, [1, 2, 3, 4, 5, 0, 0, 0, 0, 0, 9, 9, 9, 9, 9]), "PNG 8 bits: escrita em blocos e leitura")
    M.png_write(q, 2, 2, [struct.pack(">HH", 300, 65535), struct.pack(">HH", 0, 1)], 16, 0)
    ok(M.png_decode(open(q, "rb").read()) == (2, 2, [300, 65535, 0, 1]), "PNG 16 bits")

    # ── polígonos: centro dos píxeis, buracos, margem ──
    lab = [[0] * 10 for _ in range(10)]
    M.fill_polygons(lab, 10, 10, [{"outer": [[0, 0], [10, 0], [10, 10], [0, 10]], "holes": [[[3, 3], [7, 3], [7, 7], [3, 7]]]}], 5)
    n = sum(1 for r in lab for v in r if v == 5)
    ok(n == 100 - 16 and lab[5][5] == 0 and lab[0][0] == 5 and lab[9][9] == 5, "polígono com buraco: 84 píxeis (o buraco fica vazio; a margem conta)")
    lab = [[0] * 10 for _ in range(10)]
    M.fill_polygons(lab, 10, 10, [{"outer": [[2, 2], [4, 2], [4, 4], [2, 4]]}], 1)
    ok(sum(map(sum, lab)) == 4 and lab[2][2] == 1 and lab[3][3] == 1 and lab[4][4] == 0, "quadrado [2,4)×[2,4) → exactamente 4 píxeis (referencial contínuo do formato)")
    lab = [[0] * 4 for _ in range(4)]
    M.fill_polygons(lab, 4, 4, [{"outer": [[-5, -5], [50, -5], [50, 50]]}], 2)
    ok(all(len(r) == 4 for r in lab), "polígono fora da imagem: recortado (sem índices fora)")
    ok(M.rle_rows([3, 4, 2, 3], 4, 3) == [(0, 3, 4), (1, 0, 3), (2, 1, 4)], "RLE por linhas → segmentos por linha (atravessa linhas)")

    # ── rasterização de um documento ──
    W, H = 8, 6
    sem = png_gray(W, H, [7] * (W * 3) + [0] * (W * 3))
    bin_png = png_gray(W, H, [0] * (W * 5) + [255] * W)
    store = {"ai-datasets/sem.png": sem, "ai-datasets/b.png": bin_png}
    fetch = lambda ref, sha: store[ref]
    doc = {"image": {"sha256": "a" * 64, "width": W, "height": H}, "annotations": [
        {"id": "p", "type": "polygon", "class": {"id": 2}, "polygons": [{"outer": [[0, 0], [2, 0], [2, 2], [0, 2]]}]},
        {"id": "s", "type": "semantic", "mask": {"encoding": "png", "ref": "ai-datasets/sem.png", "sha256": "b" * 64, "size": [H, W]}, "labels": {"7": 1, "0": None}},
        {"id": "r", "type": "mask", "class": {"id": 0}, "mask": {"encoding": "rle", "size": [H, W], "counts": [W * 4 + 6, 2, W * 2 - 8]}},
        {"id": "u", "type": "polygon", "polygons": [{"outer": [[6, 0], [8, 0], [8, 1], [6, 1]]}]},
        {"id": "b", "type": "bbox", "class": {"id": 9}, "bbox": {"x": 0, "y": 0, "w": 8, "h": 6}},
        {"id": "m", "type": "mask", "class": {"id": 1}, "mask": {"encoding": "png", "ref": "ai-datasets/b.png", "sha256": "c" * 64, "size": [H, W]}},
        {"id": "x", "type": "mask", "class": {"id": 1}, "mask": {"encoding": "png", "ref": "ai-datasets/falta.png", "sha256": "d" * 64, "size": [H, W]}}]}
    try:
        w, h, bits, lab, info = M.rasterize(doc, lambda r, s: store[r] if r in store else (_ for _ in ()).throw(M.MediaError("não existe")))
    except Exception as e:
        ok(False, "rasterize: %s" % e)
        w = h = bits = 0
        lab, info = [], {"pixels": {}, "skipped": []}
    ok(bits == 8 and (w, h) == (W, H), "mapa de 8 bits (ids < 254)")
    ok(lab[0][0] == 3 and lab[1][1] == 3, "polígono por cima do mapa semântico (classe 2 → valor 3)")
    ok(lab[0][4] == 2 and lab[2][5] == 2 and lab[3][0] == 0, "semântico: valor 7 → classe 1 (valor 2); null = fundo")
    ok(lab[4][6] == 1 and lab[4][7] == 1 and lab[4][5] == 0, "máscara RLE por linhas (classe 0 → valor 1)")
    ok(lab[0][6] == 255 and lab[0][7] == 255, "anotação sem classe → valor 255 (desconhecida, nunca fundo)")
    ok(all(lab[5][x] == 2 for x in range(W)), "máscara PNG binária (classe 1)")
    ok(info["pixels"].get("unknown") == 2 and info["pixels"].get("2") == 4 and info["annotations"] == 6, "info: píxeis por classe e desconhecidos; caixas não se rasterizam")
    ok(len(info["skipped"]) == 1 and info["skipped"][0]["id"] == "x" and "não existe" in info["skipped"][0]["error"], "máscara inacessível: registada como por rasterizar (o resto continua)")
    big = {"image": {"sha256": "a" * 64, "width": 4, "height": 4}, "annotations": [{"id": "p", "type": "polygon", "class": {"id": 300}, "polygons": [{"outer": [[0, 0], [4, 0], [4, 4]]}]}]}
    w2, h2, b2, l2, i2 = M.rasterize(big)
    ok(b2 == 16 and l2[0][3] == 301 and i2["unknown"] == 65535, "ids ≥ 254 → mapa de 16 bits")
    base = os.path.join(tmp, "mask")
    ow, oh = M.mask_outputs(lab, W, H, bits, info, base, 4, {"2": "#ff0000"})
    d = M.png_decode(open(base + ".png", "rb").read())
    ok(d[0] == W and d[2][0] == 3 and (ow, oh) == (4, 3) and open(base + "-overlay.png", "rb").read()[25] == 6, "saídas: mapa de classes (PNG) e sobreposição RGBA reduzida")

    # ── execução do plugin (sem Pillow: metadados e máscaras; o resto falha com motivo) ──
    try:
        import PIL  # noqa: F401
        HAVE_PIL = True
    except ImportError:
        HAVE_PIL = False

    class Ctx:
        def __init__(self, root):
            self.workdir = root
            self.inputs = [{"path": os.path.join(root, "in/man")}, {"path": os.path.join(root, "in/req")}]
            self.outputs = [{"path": os.path.join(root, "out")}]
            self.run_id = "r1"
            self.stopping = False
            self.logs, self.prog = [], []

        def log(self, m):
            self.logs.append(m)

        def progress(self, *a, **k):
            self.prog.append(a)

    root = os.path.join(tmp, "job")
    os.makedirs(os.path.join(root, "in/man/files"))
    os.makedirs(os.path.join(root, "in/req"))
    imgs = {}
    for i, data in enumerate([png_gray(20, 10, list(range(200))), jpeg_header(640, 480)]):
        sha = hashlib.sha256(data).hexdigest()
        imgs[i] = sha
        open(os.path.join(root, "in/man/files", sha), "wb").write(data)
    missing = "f" * 64
    mdoc = {"image": {"sha256": imgs[0], "width": 20, "height": 10}, "annotations": [{"id": "p", "type": "polygon", "class": {"id": 0}, "polygons": [{"outer": [[0, 0], [10, 0], [10, 10], [0, 10]]}]}]}
    json.dump({"format": M.FORMAT, "version": 1}, open(os.path.join(root, "in/req/spec.json"), "w"))
    tasks = [{"sha256": imgs[0], "items": [{"variant": "meta", "recipe": "r1"}, {"variant": "mask", "recipe": "r2", "params": {"dataset_id": 3, "overlay_size": 8}},
                                          {"variant": "thumb", "recipe": "r3", "params": {"size": 8}}], "doc": mdoc},
             {"sha256": imgs[1], "items": [{"variant": "meta", "recipe": "r1"}, {"variant": "tiles", "recipe": "r4", "params": {"min_side": 4096}}]},
             {"sha256": missing, "items": [{"variant": "meta", "recipe": "r1"}]}]
    open(os.path.join(root, "in/req/tasks.jsonl"), "w").write("\n".join(json.dumps(t) for t in tasks) + "\n")
    ctx = Ctx(root)
    res = M.prepare({}, ctx, fetch=lambda r, s: b"")
    idx = [json.loads(l) for l in open(os.path.join(root, "out/index.jsonl"))]
    by = {(l["sha256"], l["variant"]): l for l in idx}
    ok(len(idx) == 6 and res["images"] == 3, "índice: uma linha por (imagem, variante) pedida")
    m0 = by[(imgs[0], "meta")]
    ok(m0["status"] == "ready" and m0["width"] == 20 and m0["info"]["format"] == "png" and m0["key"] == "%s/%s/meta-r1.json" % (imgs[0][:2], imgs[0])
       and m0["sha"] == hashlib.sha256(open(os.path.join(root, "out", m0["key"]), "rb").read()).hexdigest(), "metadados: ficheiro + sha256 + dimensões; chave relativa por sha da imagem")
    mk = by[(imgs[0], "mask")]
    ok(mk["status"] == "ready" and mk["ctype"] == "image/png" and mk["info"]["pixels"] == {"0": 100} and mk["info"]["dataset_id"] == 3
       and os.path.isfile(os.path.join(root, "out", mk["info"]["overlay"]["key"])), "máscara: mapa + sobreposição (chave no info) + píxeis")
    ok(by[(imgs[1], "tiles")]["status"] == "skipped" and "não precisa de tiles" in by[(imgs[1], "tiles")]["error"], "tiles numa imagem de 640 px: não aplicável (pelo cabeçalho, sem descodificar)")
    ok(by[(missing, "meta")]["status"] == "failed" and by[(missing, "meta")]["error"] == "original não transferido", "original em falta: falha com motivo (não pára a tarefa)")
    th = by[(imgs[0], "thumb")]
    if HAVE_PIL:
        ok(th["status"] == "ready" and th["ctype"] == "image/webp" and max(th["width"], th["height"]) == 8, "miniatura WebP (Pillow)")
    else:
        ok(th["status"] == "failed" and "pillow" in th["error"].lower() and any("Pillow em falta" in l for l in ctx.logs), "sem Pillow: miniatura falha com o motivo (instalar a receita pillow); o resto faz-se")
    ok(not [f for f in os.listdir(os.path.join(root, "out", imgs[0][:2], imgs[0])) if f.startswith("thumb")] or HAVE_PIL, "nada a meio: derivados que falham não ficam na saída")
    res2 = M.prepare({}, ctx, fetch=lambda r, s: b"")
    ok(res2["resumed"] == 6 and len(open(os.path.join(root, "out/index.jsonl")).readlines()) == 6, "retoma: o que está no índice não se refaz")
    json.dump({"format": "pkmedia/9"}, open(os.path.join(root, "in/req/spec.json"), "w"))
    try:
        M.prepare({}, ctx)
        ok(False, "formato de pedido desconhecido recusado")
    except M.MediaError as e:
        ok("pkmedia" in str(e), "formato de pedido desconhecido recusado")

    # ── com Pillow: miniaturas, tiles, 16 bits, EXIF ──
    if HAVE_PIL:
        from PIL import Image
        big = os.path.join(tmp, "big.png")
        Image.new("RGB", (5000, 1200), (10, 200, 30)).save(big)
        out = os.path.join(tmp, "o2")
        lines = M.process(big, "b" * 64, [{"variant": "tiles", "recipe": "t", "params": {"tile": 512, "min_side": 4096}}, {"variant": "preview", "recipe": "p", "params": {"size": 1024}},
                                         {"variant": "webp", "recipe": "w", "params": {}}], out, {})
        L = {l["variant"]: l for l in lines}
        T = L["tiles"]["info"]
        ok(L["tiles"]["status"] == "ready" and T["levels"][-1]["w"] == 5000 and T["levels"][0]["w"] <= 512 and T["levels"][-1]["cols"] == 10, "tiles: pirâmide até ao original, tiles de 512")
        pk = open(os.path.join(out, L["tiles"]["key"]), "rb").read()
        o, n = T["levels"][-1]["offsets"][3]
        ok(pk[o:o + 4] == b"RIFF" and pk[o + 8:o + 12] == b"WEBP" and T["bytes"] == len(pk), "cada tile é um WebP inteiro no seu intervalo do tiles.pack")
        ok(L["preview"]["width"] == 1024 and L["webp"]["status"] == "ready", "pré-visualização 1024 e WebP integral")
        g16 = os.path.join(tmp, "g16.png")
        Image.new("I;16", (50, 50), 4000).save(g16)
        l16 = M.process(g16, "c" * 64, [{"variant": "msi", "recipe": "m", "params": {"size": 64}}], os.path.join(tmp, "o3"), {})[0]
        ok(l16["status"] == "ready" and "stretch" in l16["info"], "16 bits: composição esticada por percentis")
        rot = os.path.join(tmp, "rot.jpg")
        ex = Image.Exif()
        ex[274] = 6
        Image.new("RGB", (300, 100), (1, 2, 3)).save(rot, exif=ex.tobytes())
        lr = M.process(rot, "d" * 64, [{"variant": "thumb", "recipe": "t", "params": {"size": 64}}, {"variant": "meta", "recipe": "m"}], os.path.join(tmp, "o4"), {})
        ok(lr[0]["width"] > lr[0]["height"] and lr[1]["info"]["exif"]["orientation"] == 6, "miniatura no referencial original (não roda pela EXIF); orientação nos metadados")
    else:
        print("(sem Pillow: testes de miniaturas, tiles, 16 bits e EXIF saltados)")
finally:
    shutil.rmtree(tmp, ignore_errors=True)

print("%d falha(s)" % FAILS[0])
sys.exit(1 if FAILS[0] else 0)
