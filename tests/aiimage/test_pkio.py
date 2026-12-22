# -*- coding: utf-8 -*-
"""Pacote pkio (importação/exportação de datasets): leitores COCO/YOLO/VOC/LabelMe/imagens, verificações
(duplicados, ficheiros inválidos, anotações inconsistentes, EXIF), classes sem alterações, coordenadas no
referencial original, arquivos ZIP/TAR seguros, Git local, exportação e ida-e-volta. Sem rede nem MinIO (envio simulado).
Uso: python3 -I tests/aiimage/test_pkio.py   (código 0 = tudo ok)"""
import io
import json
import os
import shutil
import struct
import subprocess
import sys
import tarfile
import tempfile
import zipfile
import zlib

HERE = os.path.dirname(os.path.abspath(__file__))
PKG = os.path.join(HERE, "..", "..", "assets", "aiimage", "packages", "pkio")
sys.path.insert(0, PKG)
import pkio  # noqa: E402
import pkio_formats as F  # noqa: E402
import pkio_sources as S  # noqa: E402

FAILS = [0]


def ok(c, msg):
    print(("OK   " if c else "FAIL ") + msg)
    if not c:
        FAILS[0] += 1


def png(w, h, seed=0, vals=None):
    def chunk(t, d):
        return struct.pack(">I", len(d)) + t + d + struct.pack(">I", zlib.crc32(t + d) & 0xffffffff)
    rows = b"".join(b"\0" + bytes(((x + y + seed) % 251 if vals is None else vals[y * w + x]) for x in range(w)) for y in range(h))
    return b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", w, h, 8, 0, 0, 0, 0)) + chunk(b"IDAT", zlib.compress(rows)) + chunk(b"IEND", b"")


def jpeg(w, h, orient=1):
    app1 = b""
    if orient != 1:
        tiff = b"II*\0" + struct.pack("<I", 8) + struct.pack("<H", 1) + struct.pack("<HHIHH", 0x0112, 3, 1, orient, 0) + b"\0\0\0\0"
        body = b"Exif\0\0" + tiff
        app1 = b"\xff\xe1" + struct.pack(">H", len(body) + 2) + body
    sof = b"\xff\xc0" + struct.pack(">HBHHB", 11, 8, h, w, 1) + b"\x01\x11\x00"
    return b"\xff\xd8" + app1 + sof + b"\xff\xda\x00\x02" + b"\x00" * 16 + b"\xff\xd9"


def wr(root, rel, data):
    p = os.path.join(root, rel)
    os.makedirs(os.path.dirname(p), exist_ok=True)
    with open(p, "wb" if isinstance(data, bytes) else "w", **({} if isinstance(data, bytes) else {"encoding": "utf-8"})) as f:
        f.write(data)
    return p


class Ctx:
    def __init__(self, wd, inputs=(), outputs=None):
        self.workdir, self.run_id, self.stopping = wd, "r" * 32, False
        os.makedirs(wd, exist_ok=True)
        self.inputs = list(inputs)
        self.outputs = [{"path": outputs or os.path.join(wd, "out")}]
        self.logs = []

    def log(self, m):
        self.logs.append(m)

    def progress(self, *a, **k):
        pass


class Up:
    def __init__(self):
        self.names = []

    def put(self, path, name):
        self.names.append(name)
        return {"status": "stored", "sha256": S.sha256_file(path), "size": os.path.getsize(path)}


def run_import(root, wd, **params):
    ctx = Ctx(wd)
    up = Up()
    res = pkio.ds_import(dict({"source": "path", "path": root}, **params), ctx, uploader=up if params.get("upload", True) else None)
    out = ctx.outputs[0]["path"]
    rd = lambda n: [json.loads(l) for l in open(os.path.join(out, n), encoding="utf-8") if l.strip()]
    return res, json.load(open(os.path.join(out, "report.json"), encoding="utf-8")), rd("images.jsonl"), rd("annotations.jsonl"), up


def codes(rep):
    return sorted(set(p["code"] for p in rep["problems"]))


T = tempfile.mkdtemp(prefix="pkio-")
try:
    # ── cabeçalhos de imagem ──
    d0 = os.path.join(T, "hdr")
    ok(F.image_info(wr(d0, "a.png", png(30, 20))) == {"format": "png", "width": 30, "height": 20, "orientation": 1}, "PNG: formato e dimensões")
    ok(F.image_info(wr(d0, "b.jpg", jpeg(640, 480, 6))) == {"format": "jpeg", "width": 640, "height": 480, "orientation": 6}, "JPEG: dimensões e orientação EXIF")
    ok(F.image_info(wr(d0, "t.png", png(30, 20)[:-20]))["problem"] == "truncated", "PNG incompleto detectado")
    ok(F.image_info(wr(d0, "c.png", png(30, 20)[:20] + b"xxxx" + png(30, 20)[24:]))["problem"] == "corrupt", "PNG com cabeçalho corrompido (CRC)")
    ok(F.image_info(wr(d0, "x.jpg", b"isto nao e uma imagem"))["problem"] == "not_image" and F.image_info(wr(d0, "e.png", b""))["problem"] == "empty", "texto com extensão de imagem e ficheiro vazio")
    ok(F.image_info(wr(d0, "j.jpg", jpeg(64, 48)[:-2]))["problem"] == "truncated", "JPEG sem marcador de fim")
    # RLE
    buf = bytes([0, 1, 1, 0, 0, 1, 0, 0, 0, 1, 1, 1])   # 3×4 linha a linha
    rows = F.rle_encode(buf)
    cols = F.rle_transpose(rows, 3, 4, False)
    ok(F.rle_transpose(cols, 3, 4, True) == rows and bytes(F.rle_decode(rows, 12)) == buf, "RLE linhas ↔ colunas (COCO) sem perdas")
    ok(F.coco_rle_from_string(F.coco_rle_to_string([0, 5, 3, 120, 7, 1, 2000])) == [0, 5, 3, 120, 7, 1, 2000], "RLE comprimido do COCO: codificar/descodificar")
    ok(F.png_decode(png(5, 3, vals=[0, 1, 2, 3, 4] * 3))[2] == [0, 1, 2, 3, 4] * 3, "PNG de máscara descodificado")
    ob, _ = F.corners_to_obbox([(10, 10), (50, 10), (50, 30), (10, 30)])
    ok(ob == {"cx": 30, "cy": 20, "w": 40, "h": 20, "angle": 0} and F.corners_to_obbox([(0, 0), (10, 0), (12, 9), (0, 5)])[0] is None, "caixa orientada a partir de 4 cantos; quadrilátero qualquer recusado")
    ok([tuple(round(v, 6) for v in p) for p in F.obbox_corners(ob)] == [(10, 10), (50, 10), (50, 30), (10, 30)], "cantos de uma caixa orientada")
    names, kpt = F._yaml_names("path: .\nnames:\n  0: míldio\n  1: 'oídio'\n  2: folha # comentário\nkpt_shape: [3, 3]\n")
    ok(names == {0: "míldio", 1: "oídio", 2: "folha"} and kpt == (3, 3), "data.yaml: names em dicionário e kpt_shape")
    ok(F._yaml_names("names: ['a, b', \"c\"]\n")[0] == {0: "a, b", 1: "c"} and F._yaml_names("names:\n- x\n- y\n")[0] == {0: "x", 1: "y"}, "data.yaml: lista em linha e em bloco")

    # ── COCO ──
    c = os.path.join(T, "coco")
    a_png = png(100, 80, 1)
    wr(c, "images/a.png", a_png)
    wr(c, "images/b.png", png(64, 64, 2))
    wr(c, "images/copia/a.png", a_png)              # duplicado (mesmo conteúdo)
    wr(c, "images/d.png", png(40, 30, 3))
    wr(c, "images/estragada.png", png(40, 30, 4)[:-30])
    wr(c, "images/nada.jpg", b"texto")
    rle_rows = F.rle_encode(bytes(1 if 10 <= x < 20 and 5 <= y < 9 else 0 for y in range(80) for x in range(100)))
    coco = {"images": [{"id": 1, "file_name": "a.png", "width": 100, "height": 80}, {"id": 2, "file_name": "images/b.png", "width": 64, "height": 64},
                       {"id": 3, "file_name": "d.png", "width": 41, "height": 30}, {"id": 4, "file_name": "falta.png", "width": 9, "height": 9}],
            "categories": [{"id": 1, "name": "míldio", "supercategory": "doença"}, {"id": 5, "name": "Folha"},
                           {"id": 7, "name": "inseto", "keypoints": ["cabeça", "cauda"], "skeleton": [[1, 2]]}],
            "annotations": [
                {"id": 10, "image_id": 1, "category_id": 1, "bbox": [10.5, 5.25, 20, 10], "score": 0.91, "attributes": {"severidade": 2}},
                {"id": 11, "image_id": 1, "category_id": 5, "segmentation": [[1, 1, 50, 1, 50, 40, 1, 40], [60, 60, 70, 60, 65, 70]], "bbox": [1, 1, 69, 69]},
                {"id": 12, "image_id": 1, "category_id": 1, "segmentation": {"size": [80, 100], "counts": F.rle_transpose(rle_rows, 80, 100, False)}, "iscrowd": 1},
                {"id": 13, "image_id": 2, "category_id": 1, "segmentation": {"size": [64, 64], "counts": F.coco_rle_to_string([100, 20, 64 * 64 - 120])}},
                {"id": 14, "image_id": 2, "category_id": 7, "keypoints": [5, 6, 2, 0, 0, 0], "bbox": [1, 1, 20, 20]},
                {"id": 15, "image_id": 2, "category_id": 1, "bbox": [50, 50, 30, 30]},          # sai da imagem
                {"id": 16, "image_id": 2, "category_id": 1, "bbox": [0, 0, 64.3, 10]},          # 0,3 px fora → encostado
                {"id": 17, "image_id": 2, "category_id": 99, "bbox": [1, 1, 2, 2]},             # classe inexistente
                {"id": 18, "image_id": 9, "category_id": 1, "bbox": [1, 1, 2, 2]},              # imagem inexistente
                {"id": 18, "image_id": 1, "category_id": 1, "bbox": [1, 1, 2, 2]},              # id repetido
                {"id": 19, "image_id": 3, "category_id": 1, "bbox": [1, 1, 2, 2]},              # dimensões declaradas erradas
                {"id": 20, "image_id": 1, "category_id": 1, "bbox": [5, 5, 0, 3]},              # largura 0
            ]}
    wr(c, "annotations/instances.json", json.dumps(coco, ensure_ascii=False))
    res, rep, imgs, docs, up = run_import(c, os.path.join(T, "w-coco"), name_prefix="vinha 2025")
    s = rep["summary"]
    ok(s["format"] == "coco" and s["detected_from"] == "annotations/instances.json", "COCO reconhecido automaticamente")
    ok(s["images"] == 3 and s["duplicates"] == 1 and s["invalid_files"] == 2, "3 imagens únicas, 1 duplicado, 2 ficheiros inválidos")
    dup = next(i for i in imgs if i["name"] == "vinha 2025/images/a.png")
    ok(dup["paths"] == ["vinha 2025/images/a.png", "vinha 2025/images/copia/a.png"], "duplicado: os dois caminhos ficam na proveniência")
    ok([cl["name"] for cl in rep["classes"]] == ["míldio", "Folha", "inseto"] and [cl["id"] for cl in rep["classes"]] == [1, 5, 7]
       and rep["classes"][0]["extra"] == {"supercategory": "doença"}, "classes da origem tal como estão (ids, nomes com maiúsculas, supercategoria)")
    ok(set(codes(rep)) >= {"duplicate", "invalid_image", "missing_image", "orphan_annotation", "unknown_class", "duplicate_ann_id", "dims_mismatch", "invalid_annotation", "clipped"},
       "problemas: duplicado, inválido, imagem em falta, classe desconhecida, id repetido, dimensões, fora da imagem, encostado " + str(codes(rep)))
    by = {d["image"]["name"]: d for d in docs}
    da = by["vinha 2025/images/a.png"]["annotations"]
    bb = next(a for a in da if a["ext"]["source"]["ref"] == 10)
    ok(bb["bbox"] == {"x": 10.5, "y": 5.25, "w": 20, "h": 10} and bb["confidence"] == 0.91 and bb["attributes"] == {"severidade": 2}
       and bb["origin"] == "import" and bb["status"] == "pending" and bb["class"] == {"id": 1, "name": "míldio"}, "bbox: coordenadas originais, confiança, atributos, origem import")
    poly = next(a for a in da if a["ext"]["source"]["ref"] == 11)
    ok(poly["type"] == "polygon" and len(poly["polygons"]) == 2 and poly["polygons"][1]["outer"] == [[60, 60], [70, 60], [65, 70]], "polígono COCO com duas partes")
    m = next(a for a in da if a["ext"]["source"]["ref"] == 12)
    ok(m["type"] == "mask" and m["mask"]["counts"] == rle_rows and m["ext"]["source"]["iscrowd"] == 1, "RLE do COCO (colunas) convertido para linhas sem perdas")
    db = by["vinha 2025/images/b.png"]["annotations"]
    kp = next(a for a in db if a["type"] == "keypoints")
    ok(kp["keypoints"] == [{"name": "cabeça", "x": 5, "y": 6, "v": 2}, {"name": "cauda", "x": None, "y": None, "v": 0}], "pontos-chave com nomes da categoria; não marcado = null")
    ok(next(a for a in db if a["ext"]["source"]["ref"] == 13)["mask"]["counts"] == F.rle_transpose([100, 20, 64 * 64 - 120], 64, 64, True), "RLE comprimido (string) do COCO")
    cl = next(a for a in db if a["ext"]["source"]["ref"] == 16)
    ok(cl["bbox"] == {"x": 0, "y": 0, "w": 64, "h": 10} and cl["ext"]["source"]["original"]["bbox"]["w"] == 64.3, "0,3 px fora encostado à margem; original guardado")
    ok(not any(a["ext"]["source"]["ref"] in (15, 17, 20) for a in db + da), "anotações fora da imagem, de classe inexistente ou degeneradas não entram")
    ok("vinha 2025/images/d.png" not in by and s["annotations_rejected"] == 6, "imagem com dimensões declaradas erradas: anotações não importadas (imagem sim)")
    ok(sorted(up.names) == sorted(["vinha 2025/images/a.png", "vinha 2025/images/b.png", "vinha 2025/images/d.png", "vinha 2025/annotations/instances.json"]),
       "enviados para o ai-raw: imagens únicas + ficheiro de anotações original (nem duplicados nem inválidos)")
    ok(all(a["id"].startswith("i") and len(a["id"]) == 25 for d in docs for a in d["annotations"]), "ids estáveis derivados de imagem + ficheiro + posição")
    _r2, _rep2, _i2, docs2, _u2 = run_import(c, os.path.join(T, "w-coco2"), name_prefix="vinha 2025")
    ok([a["id"] for d in docs2 for a in d["annotations"]] == [a["id"] for d in docs for a in d["annotations"]], "reimportar dá os mesmos ids (o PK não duplica)")
    sys.path.insert(0, os.path.join(HERE, "..", "..", "assets", "aiimage"))
    import pk_annotation as pka_main  # noqa: E402
    ok(all(pka_main.validate_doc(d, mode="input", require_meta=False)["ok"] for d in docs), "todos os documentos são pk-aiimage-annotation 1.0 válidos")
    ok(open(os.path.join(PKG, "pk_annotation.py"), "rb").read() == open(os.path.join(HERE, "..", "..", "assets", "aiimage", "pk_annotation.py"), "rb").read(),
       "o pacote leva a mesma versão do validador (assets/aiimage/pk_annotation.py)")

    # ── EXIF rodado ──
    e = os.path.join(T, "exif")
    wr(e, "r.jpg", jpeg(640, 480, 6))
    wr(e, "c.json", json.dumps({"images": [{"id": 1, "file_name": "r.jpg", "width": 480, "height": 640}], "categories": [{"id": 1, "name": "x"}],
                                "annotations": [{"id": 1, "image_id": 1, "category_id": 1, "bbox": [1, 1, 5, 5]}]}))
    _r, rep, _i, docs, _u = run_import(e, os.path.join(T, "w-exif"))
    ok("exif_rotated" in codes(rep) and not docs, "anotações feitas na imagem rodada pelo EXIF: detectado, não convertido")

    # ── YOLO ──
    y = os.path.join(T, "yolo")
    wr(y, "data.yaml", "path: .\ntrain: images/train\nnames:\n  0: míldio\n  1: folha\n")
    wr(y, "images/train/x.png", png(200, 100, 5))
    wr(y, "images/val/z.png", png(50, 50, 6))
    wr(y, "labels/train/x.txt", "0 0.5 0.5 0.2 0.4\n1 0.1 0.1 0.3 0.1 0.3 0.4\n0 0.25 0.2 0.75 0.2 0.75 0.6 0.25 0.6\n0 0.5 0.5 0.1 0.1 0.77\n3 0.5 0.5 0.1 0.1\n0 a b c d\n0 0.5\n")
    wr(y, "labels/val/z.txt", "")
    wr(y, "labels/train/orfa.txt", "0 0.5 0.5 0.1 0.1\n")
    _r, rep, imgs, docs, _u = run_import(y, os.path.join(T, "w-yolo"))
    ann = docs[0]["annotations"]
    ok(rep["summary"]["format"] == "yolo" and [cl["name"] for cl in rep["classes"]] == ["míldio", "folha"], "YOLO: data.yaml lido; classes por índice")
    ok(next(a for a in ann if a["ext"]["source"]["ref"] == 1)["bbox"] == {"x": 80, "y": 30, "w": 40, "h": 40}, "YOLO: caixa normalizada → píxeis da imagem original")
    ok(next(a for a in ann if a["ext"]["source"]["ref"] == 2)["polygons"][0]["outer"] == [[20, 10], [60, 10], [60, 40]], "YOLO segment → polígono")
    ok(next(a for a in ann if a["ext"]["source"]["ref"] == 3)["obbox"] == {"cx": 100, "cy": 40, "w": 100, "h": 40, "angle": 0}, "YOLO obb → caixa orientada")
    ok(next(a for a in ann if a["ext"]["source"]["ref"] == 4)["confidence"] == 0.77, "YOLO com confiança (previsões)")
    ok({"unknown_class", "bad_line", "orphan_label"} <= set(codes(rep)) and len(ann) == 4, "YOLO: classe fora de names, linhas inválidas, etiquetas sem imagem")
    ok(len(imgs) == 2 and [i["annotations"] for i in imgs] == [4, 0], "imagem sem etiquetas importada sem anotações")
    y2 = os.path.join(T, "yolo-sem-nomes")
    wr(y2, "images/a.png", png(10, 10))
    wr(y2, "labels/a.txt", "4 0.5 0.5 0.2 0.2\n")
    _r, rep, _i, docs, _u = run_import(y2, os.path.join(T, "w-yolo2"))
    ok(rep["classes"] == [{"id": 4, "name": None, "source_id": 4, "annotations": 1}] and "class_unnamed" in codes(rep), "YOLO sem nomes: classe 4 sem nome (não inventada), assinalada")

    # darknet (Roboflow, LabelImg): .txt ao lado da imagem e as classes em _darknet.labels, uma lista por pasta (ex.: humain-lab/vine-trunk)
    dk = os.path.join(T, "darknet")
    for i, d in enumerate(("train", "train/Original_photos", "valid", "test")):
        wr(dk, "git/%s/_darknet.labels" % d, "trunk")
        wr(dk, "git/%s/vine_%d.jpg" % (d, i), jpeg(416, 416 + i))
        wr(dk, "git/%s/vine_%d.txt" % (d, i), "" if i == 0 else "0 0.5 0.5 0.25 0.5")
    _r, rep, imgs, docs, _u = run_import(dk, os.path.join(T, "w-darknet"))
    ok(rep["summary"]["format"] == "yolo" and rep["summary"]["images"] == 4 and rep["summary"]["annotations"] == 3 and rep["classes"] == [{"id": 0, "name": "trunk", "source_id": 0, "annotations": 3}] and not rep["problems"], "darknet: .txt ao lado das imagens e classes de _darknet.labels")
    os.makedirs(os.path.join(T, "repo-zip"))
    shutil.make_archive(os.path.join(T, "repo-zip", "dataset"), "zip", dk)
    wr(os.path.join(T, "repo-zip"), "README.md", "x")
    _r, rep, _i, docs, _u = run_import(os.path.join(T, "repo-zip"), os.path.join(T, "w-repo"))
    ok(rep["summary"]["annotations"] == 3 and rep["source"]["archives"] == ["dataset.zip"], "repositório que só traz o dataset num .zip: extraído")
    wr(dk, "git/test/_darknet.labels", "leaf\ntrunk")
    _r, rep, _i, docs, _u = run_import(dk, os.path.join(T, "w-darknet2"))
    ok("class_conflict" in codes(rep), "listas de classes diferentes entre pastas: assinalado")
    cap = os.path.join(T, "legendas")
    wr(cap, "a.png", png(10, 10))
    wr(cap, "a.txt", "2 cachos de uvas na vinha")
    _r, rep, _i, docs, _u = run_import(cap, os.path.join(T, "w-cap"))
    ok(rep["summary"]["format"] == "images", "legendas em .txt não são tomadas por YOLO")

    # ── Pascal VOC ──
    v = os.path.join(T, "voc")
    wr(v, "JPEGImages/001.jpg", jpeg(300, 200))
    wr(v, "Annotations/001.xml", """<annotation><filename>001.jpg</filename><size><width>300</width><height>200</height><depth>3</depth></size>
      <object><name>videira</name><pose>Left</pose><truncated>1</truncated><difficult>0</difficult><bndbox><xmin>11</xmin><ymin>21</ymin><xmax>110</xmax><ymax>120</ymax></bndbox></object>
      <object><name>cacho</name><bndbox><xmin>1</xmin><ymin>1</ymin><xmax>300</xmax><ymax>200</ymax></bndbox></object>
      <object><name>cacho</name><bndbox><xmin>1</xmin></bndbox></object></annotation>""")
    wr(v, "Annotations/002.xml", "<annotation><filename>falta.jpg</filename></annotation>")
    wr(v, "Annotations/mau.xml", "<annotation><filename>")
    _r, rep, _i, docs, _u = run_import(v, os.path.join(T, "w-voc"))
    ann = docs[0]["annotations"]
    ok(rep["summary"]["format"] == "voc" and [cl["name"] for cl in rep["classes"]] == ["cacho", "videira"], "VOC: classes pelos nomes (ids por ordem alfabética)")
    ok(ann[0]["bbox"] == {"x": 10, "y": 20, "w": 100, "h": 100} and ann[0]["attributes"] == {"truncated": True, "difficult": False, "pose": "Left"}
       and ann[0]["ext"]["source"]["voc"] == [11, 21, 110, 120], "VOC 1-based inclusivo → píxeis contínuos; atributos difficult/truncated/pose; valores originais guardados")
    ok(ann[1]["bbox"] == {"x": 0, "y": 0, "w": 300, "h": 200}, "VOC: caixa da imagem inteira fica dentro")
    ok({"bad_geometry", "missing_image", "parse_error"} <= set(codes(rep)), "VOC: bndbox incompleto, imagem em falta, XML inválido")

    # ── LabelMe ──
    lm = os.path.join(T, "labelme")
    wr(lm, "fotos/p1.png", png(120, 90, 7))
    wr(lm, "fotos/p1.json", json.dumps({"version": "5.2.1", "flags": {"nublado": True}, "imagePath": "p1.png", "imageData": None, "imageHeight": 90, "imageWidth": 120,
        "shapes": [{"label": "folha", "points": [[10, 10], [40, 30]], "shape_type": "rectangle", "group_id": None, "flags": {"oculta": False}},
                   {"label": "lesão", "points": [[50, 50], [70, 50], [60, 70]], "shape_type": "polygon"},
                   {"label": "inseto", "points": [[5, 5]], "shape_type": "point", "group_id": 3},
                   {"label": "inseto", "points": [[8, 9]], "shape_type": "point", "group_id": 3},
                   {"label": "folha", "points": [[1, 1], [5, 5]], "shape_type": "circle"},
                   {"label": "", "points": [[1, 1], [5, 5]], "shape_type": "rectangle"}]}))
    _r, rep, _i, docs, _u = run_import(lm, os.path.join(T, "w-lm"))
    ann = docs[0]["annotations"]
    types = sorted(a["type"] for a in ann)
    ok(rep["summary"]["format"] == "labelme" and types == ["attributes", "bbox", "keypoints", "polygon"], "LabelMe: rectângulo, polígono, pontos agrupados, flags da imagem")
    ok(next(a for a in ann if a["type"] == "bbox")["attributes"] == {"oculta": False} and next(a for a in ann if a["type"] == "attributes")["attributes"] == {"nublado": True}, "LabelMe: flags → atributos")
    ok({"unsupported_shape", "unknown_class"} <= set(codes(rep)), "LabelMe: círculo não suportado (fica no original) e forma sem etiqueta")

    # ── só imagens ──
    im = os.path.join(T, "imagens")
    wr(im, "a/1.png", png(8, 8, 1))
    wr(im, "a/2.png", png(8, 8, 2))
    wr(im, "LEIA-ME.md", "x")
    _r, rep, imgs, docs, up = run_import(im, os.path.join(T, "w-img"))
    ok(rep["summary"]["format"] == "images" and len(imgs) == 2 and not docs and rep["summary"]["other_files"] == 1 and up.names == ["a/1.png", "a/2.png"], "imagens sem anotação")
    _r, rep, imgs, docs, up = run_import(im, os.path.join(T, "w-img2"), upload=False)
    ok(len(imgs) == 2 and rep["summary"]["upload"]["skipped"] == 2, "só analisar (sem enviar)")

    # ── ZIP / TAR ──
    zp = os.path.join(T, "arq", "ds.zip")
    os.makedirs(os.path.dirname(zp))
    with zipfile.ZipFile(zp, "w") as z:
        z.writestr("ds/images/a.png", png(10, 10, 1))
        z.writestr("../fora.txt", "mal")
        z.writestr("/abs.txt", "mal")
        zi = zipfile.ZipInfo("ds/ligacao")
        zi.external_attr = (0o120777 << 16)
        z.writestr(zi, "/etc/passwd")
    ctx = Ctx(os.path.join(T, "w-zip"))
    res = pkio.ds_import({"source": "archive", "path": zp}, ctx, uploader=Up())
    rep = json.load(open(os.path.join(ctx.outputs[0]["path"], "report.json"), encoding="utf-8"))
    ok(res["summary"]["images"] == 1 and rep["source"]["kind"] == "archive" and len(rep["source"]["sha256"]) == 64, "ZIP extraído; proveniência com o SHA-256 do arquivo")
    ok(sum(1 for p in rep["problems"] if p["code"] == "unsafe_member") == 3 and not os.path.exists(os.path.join(T, "w-zip", "fora.txt")) and not os.path.exists(os.path.join(T, "fora.txt")),
       "ZIP: caminhos com .., absolutos e ligações simbólicas ignorados")
    big = os.path.join(T, "arq", "bomba.zip")
    with zipfile.ZipFile(big, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr("zeros.bin", b"\0" * (3 << 20))
    try:
        S.extract(big, os.path.join(T, "w-bomba"), 1 << 20, [])
        ok(False, "bomba de compressão travada")
    except S.SourceError as ex:
        ok("expande" in str(ex), "bomba de compressão travada (limite max_mb)")
    tp = os.path.join(T, "arq", "ds.tar.gz")
    with tarfile.open(tp, "w:gz") as t:
        for name, data in (("ds/b.png", png(12, 12, 3)), ("/etc/x", b"mal"), ("ds/../../y", b"mal")):
            ti = tarfile.TarInfo(name)
            ti.size = len(data)
            t.addfile(ti, io.BytesIO(data))
        ti = tarfile.TarInfo("ds/lig")
        ti.type, ti.linkname = tarfile.SYMTYPE, "/etc/passwd"
        t.addfile(ti)
    ctx = Ctx(os.path.join(T, "w-tar"))
    res = pkio.ds_import({"source": "path", "path": tp}, ctx, uploader=Up())
    rep = json.load(open(os.path.join(ctx.outputs[0]["path"], "report.json"), encoding="utf-8"))
    ok(res["summary"]["images"] == 1 and sum(1 for p in rep["problems"] if p["code"] == "unsafe_member") == 3, "TAR.GZ: caminhos absolutos, .. e ligações ignorados")
    # MinIO (entrada já transferida pelo monitor) e S3 externo
    ctx = Ctx(os.path.join(T, "w-minio"), inputs=[{"path": im, "ref": "ai-raw/x/"}])
    res = pkio.ds_import({"source": "minio"}, ctx, uploader=Up())
    ok(res["summary"]["images"] == 2 and res["source"] == {"kind": "minio", "ref": "ai-raw/x/"}, "MinIO: a entrada transferida pelo monitor é a origem")
    lst = os.path.join(T, "s3req")
    wr(lst, "urls.json", json.dumps({"connection": "NAS", "bucket": "b", "prefix": "p/", "objects": [{"key": "i/a.png", "url": "file://" + os.path.join(im, "a", "1.png"), "size": 100},
                                                                                                     {"key": "../mal.png", "url": "file:///etc/passwd", "size": 1}]}))
    ctx = Ctx(os.path.join(T, "w-s3"), inputs=[{"path": lst}])
    res = pkio.ds_import({"source": "s3"}, ctx, uploader=Up())
    ok(res["summary"]["images"] == 1 and res["source"]["kind"] == "s3" and res["source"]["connection"] == "NAS", "S3 externo: lê a lista de URLs pré-assinados do PK; chave insegura ignorada")
    # Git
    for bad in ("http://x.org/r.git", "https://user:pw@x.org/r.git", "file:///tmp/r", "https://x.org/r.git;rm -rf /", "ssh://x.org/r"):
        try:
            S.git_clone(bad, "", os.path.join(T, "g-bad"), True, [], lambda m: None)
            ok(False, "URL recusado: " + bad)
        except S.SourceError:
            pass
    ok(True, "Git: só https sem credenciais nem caracteres de shell (http, user:pw@, file://, ssh, ; recusados)")
    if shutil.which("git"):
        repo = os.path.join(T, "repo")
        os.makedirs(repo)
        env = dict(os.environ, GIT_AUTHOR_NAME="t", GIT_AUTHOR_EMAIL="t@t", GIT_COMMITTER_NAME="t", GIT_COMMITTER_EMAIL="t@t")
        wr(repo, "imagens/a.png", png(9, 9, 4))
        wr(repo, "imagens/grande.png", "version https://git-lfs.github.com/spec/v1\noid sha256:" + "a" * 64 + "\nsize 123456\n")
        for cmd in (["git", "init", "-q"], ["git", "add", "."], ["git", "commit", "-qm", "x"]):
            subprocess.run(cmd, cwd=repo, env=env, check=True, stdout=subprocess.DEVNULL)
        ctx = Ctx(os.path.join(T, "w-git"))
        res = pkio.ds_import({"source": "git", "url": "file://" + repo, "lfs": False, "_allow_local": True}, ctx, uploader=Up())
        rep = json.load(open(os.path.join(ctx.outputs[0]["path"], "report.json"), encoding="utf-8"))
        ok(res["summary"]["images"] == 1 and len(rep["source"]["commit"]) == 40 and "lfs_pointer" in codes(rep), "Git: clone (commit na proveniência); ponteiro LFS por transferir assinalado")
    else:
        print("SALTADO: git não instalado (clone local)")

    # ── exportação e ida-e-volta ──
    _r, rep, imgs, docs, _u = run_import(c, os.path.join(T, "w-src"))
    man = os.path.join(T, "exp-man")
    os.makedirs(os.path.join(man, "files", "train"))
    os.makedirs(os.path.join(man, "files", "val"))
    lines = []
    for k, i in enumerate(imgs):
        split = "train" if k < 2 else "val"
        src = os.path.join(c, i["name"])
        p = "%s/%s.png" % (split, i["sha256"])
        shutil.copyfile(src, os.path.join(man, "files", p))
        lines.append({"sha256": i["sha256"], "path": p, "size": i["size"], "split": split, "name": i["name"], "collection": 1})
    wr(man, "manifest.jsonl", json.dumps({"type": "pk-dataset-manifest"}) + "\n" + "".join(json.dumps(l) + "\n" for l in lines))
    req = os.path.join(T, "exp-req")
    cls = [{"id": cl["id"], "name": cl["name"]} for cl in rep["classes"]]
    wr(req, "spec.json", json.dumps({"name": "vinha", "dataset": 3, "version": 2, "classes": cls, "statuses": ["pending", "validated"]}))
    wr(req, "annotations.jsonl", "".join(json.dumps(d, ensure_ascii=False) + "\n" for d in docs))

    def export(fmt, **kw):
        ctx = Ctx(os.path.join(T, "w-exp-" + fmt), inputs=[{"path": man}, {"path": req}])
        r = pkio.ds_export(dict({"format": fmt, "archive": "zip"}, **kw), ctx)
        out = os.path.join(T, "x-" + fmt)
        with zipfile.ZipFile(os.path.join(ctx.outputs[0]["path"], r["file"])) as z:
            z.extractall(out)
        return r, os.path.join(out, "vinha")
    r, d = export("coco")
    tr = json.load(open(os.path.join(d, "annotations", "instances_train.json"), encoding="utf-8"))
    ok(r["file"] == "vinha-v2-coco.zip" and len(r["sha256"]) == 64 and r["splits"] == {"train": 2, "val": 1} and os.path.isfile(os.path.join(d, "images", "train", "a.png")),
       "COCO exportado em ZIP por split, com as imagens e nomes originais")
    ok([cc["name"] for cc in tr["categories"]] == ["míldio", "Folha", "inseto"] and [cc["id"] for cc in tr["categories"]] == [1, 5, 7], "COCO: categorias com os ids e nomes do dataset")
    _r, rep2, _i, docs_back, _u = run_import(d, os.path.join(T, "w-back"))
    geo = lambda ds: sorted(json.dumps({k: a.get(k) for k in ("type", "class", "bbox", "polygons", "keypoints", "mask")}, sort_keys=True) for dd in ds for a in dd["annotations"])
    ok(geo(docs_back) == geo(docs), "ida-e-volta COCO: as mesmas anotações (caixas, polígonos, máscaras RLE, pontos-chave) e classes")
    ok(json.load(open(os.path.join(d, "pk_export.json"), encoding="utf-8"))["version"] == 2, "pk_export.json com a versão e o resumo")
    try:
        export("yolo")
        ok(False, "YOLO com classes 1,5,7 sem renumerar → recusado")
    except S.SourceError as ex:
        ok("yolo_remap" in str(ex), "YOLO com ids 1, 5, 7: recusado sem renumeração explícita (as classes não mudam sozinhas)")
    r, d = export("yolo", yolo_remap=True)
    mp = json.load(open(os.path.join(d, "yolo_classes_map.json"), encoding="utf-8"))
    yml = open(os.path.join(d, "data.yaml"), encoding="utf-8").read()
    ok(mp == {"0": {"pk_id": 1, "name": "míldio"}, "1": {"pk_id": 5, "name": "Folha"}, "2": {"pk_id": 7, "name": "inseto"}} and "train: images/train" in yml and '1: "Folha"' in yml,
       "YOLO renumerado só no export, com tabela de correspondência e data.yaml")
    ok(r["skipped_by_type"].get("mask") == 2, "YOLO: máscaras sem equivalente contadas como não exportadas")
    _r, rep3, _i, docs_y, _u = run_import(d, os.path.join(T, "w-back-y"))
    bx = lambda ds: sorted((a["class"]["id"], tuple(round(a["bbox"][k], 3) for k in "xywh")) for dd in ds for a in dd["annotations"] if a["type"] == "bbox")
    ok(bx(docs_y) == sorted((cmap, b) for cmap, b in [({1: 0, 5: 1, 7: 2}[i], b) for i, b in bx(docs)]), "ida-e-volta YOLO: caixas iguais (à precisão do YOLO)")
    r, d = export("voc")
    _r, rep4, _i, docs_v, _u = run_import(d, os.path.join(T, "w-back-v"))
    ok(sorted(tuple(a["bbox"][k] for k in "xywh") for dd in docs_v for a in dd["annotations"]) == sorted(tuple(a["bbox"][k] for k in "xywh") for dd in docs for a in dd["annotations"] if a["type"] == "bbox"),
       "ida-e-volta Pascal VOC: caixas iguais")
    r, d = export("labelme")
    _r, rep5, _i, docs_l, _u = run_import(d, os.path.join(T, "w-back-l"))
    ok(rep5["summary"]["format"] == "labelme" and sum(len(dd["annotations"]) for dd in docs_l) >= 4, "ida-e-volta LabelMe")
    r, d = export("pk")
    back = [json.loads(l) for l in open(os.path.join(d, "annotations", "train.jsonl"), encoding="utf-8")]
    ok(sum(len(x["annotations"]) for x in back) + sum(len(json.loads(l)["annotations"]) for l in open(os.path.join(d, "annotations", "val.jsonl"), encoding="utf-8"))
       == sum(len(x["annotations"]) for x in docs) and os.path.isfile(os.path.join(d, "ontology.json")), "formato interno: sem perdas, com a ontologia")
    r, d = export("images", include_images=True)
    ok(r["annotations"] == 0 and len(os.listdir(os.path.join(d, "images", "train"))) == 2, "só imagens")
    ctx = Ctx(os.path.join(T, "w-exp-tar"), inputs=[{"path": man}, {"path": req}])
    r = pkio.ds_export({"format": "coco", "archive": "tar.gz"}, ctx)
    ok(r["file"].endswith(".tar.gz") and tarfile.is_tarfile(os.path.join(ctx.outputs[0]["path"], r["file"])), "exportação em TAR.GZ")
    # máscara no MinIO (PNG) → RLE no COCO
    mreq = os.path.join(T, "exp-req2")
    mdoc = json.loads(json.dumps(docs[0]))
    mask_png = png(100, 80, vals=[1 if 30 <= x < 40 and 10 <= yy < 20 else 0 for yy in range(80) for x in range(100)])
    mdoc["annotations"] = [{"id": "mm", "image": mdoc["image"]["sha256"], "type": "mask", "class": {"id": 1}, "origin": "human", "status": "pending",
                            "mask": {"encoding": "png", "size": [80, 100], "ref": "ai-datasets/annotations/masks/x.png", "sha256": "f" * 64}}]
    wr(mreq, "spec.json", json.dumps({"name": "vinha", "version": 2, "classes": cls}))
    wr(mreq, "annotations.jsonl", json.dumps(mdoc) + "\n")
    got = []
    ctx = Ctx(os.path.join(T, "w-exp-mask"), inputs=[{"path": man}, {"path": mreq}])
    r = pkio.ds_export({"format": "coco"}, ctx, fetch=lambda ref, sha: got.append(ref) or mask_png)
    with zipfile.ZipFile(os.path.join(ctx.outputs[0]["path"], r["file"])) as z:
        inst = json.loads(z.read("vinha/annotations/instances_train.json"))
    seg = inst["annotations"][0]["segmentation"]
    ok(got == ["ai-datasets/annotations/masks/x.png"] and inst["annotations"][0]["area"] == 100
       and F.rle_transpose(F.coco_rle_from_string(seg["counts"]), 80, 100, True) == F.rle_encode(bytes(1 if 30 <= x < 40 and 10 <= yy < 20 else 0 for yy in range(80) for x in range(100))),
       "máscara PNG no MinIO → RLE do COCO (lida do MinIO pelo agente)")
    # ── cobertura: imagem sem anotações ≠ imagem sem objectos ──
    creq = os.path.join(T, "exp-req3")
    s0, s1, s2 = imgs[0]["sha256"], imgs[1]["sha256"], imgs[2]["sha256"]
    cdocs = [d for d in docs if d["image"]["sha256"] != s2]
    box0 = next(a for d in cdocs if d["image"]["sha256"] == s0 for a in d["annotations"] if a["type"] == "bbox")

    def creq_write(cov, name="exp-req3"):
        q = os.path.join(T, name)
        wr(q, "spec.json", json.dumps({"name": "vinha", "version": 2, "classes": [dict(c, parent=1) if c["id"] == 5 else c for c in cls] + [{"id": 9, "name": "nota", "role": "ignore"}],
                                       "coverage": "coverage.jsonl"}))
        wr(q, "annotations.jsonl", "".join(json.dumps(d, ensure_ascii=False) + "\n" for d in cdocs))
        wr(q, "coverage.jsonl", "".join(json.dumps(l) + "\n" for l in cov))
        return q
    full = {"1": {"state": "complete", "types": None}, "5": {"state": "complete", "types": None}, "7": {"state": "absent", "types": None}}
    cov = [{"sha256": s0, "classes": full, "unknown": []}, {"sha256": s1, "classes": {"1": {"state": "partial", "types": ["bbox"]}}, "unknown": []}]
    q = creq_write(cov)

    def cexport(fmt, q, **kw):
        ctx = Ctx(os.path.join(T, "w-cov-%s-%d" % (fmt, len(os.listdir(T)))), inputs=[{"path": man}, {"path": q}])
        r = pkio.ds_export(dict({"format": fmt, "archive": "zip"}, **kw), ctx)
        return r, zipfile.ZipFile(os.path.join(ctx.outputs[0]["path"], r["file"]))
    r, z = cexport("yolo", q, yolo_remap=True)
    names = [n for n in z.namelist() if "/labels/" in n and n.endswith(".txt")]
    ok(r["completeness"] == "strict" and r["images"] == 1 and r["excluded"] == {"unlabeled": 1, "incomplete": 1, "unknown_regions": 0} and len(names) == 1,
       "YOLO (strict por omissão): só a imagem com todas as classes completas ou ausentes; a parcial e a não anotada ficam de fora (não viram negativos)")
    r, z = cexport("coco", q)
    inst = {}
    for n in z.namelist():
        if n.endswith(".json") and "/annotations/" in n:
            for im in json.loads(z.read(n))["images"]:
                inst[im["file_name"]] = im
    by = {im.get("pk_coverage", {}).get("1"): im for im in inst.values()}
    i0, i1 = by["complete"], by["partial"]
    ok(r["completeness"] == "annotated" and r["images"] == 2 and r["excluded"]["unlabeled"] == 1 and i0["neg_category_ids"] == [7] and i0["not_exhaustive_category_ids"] == []
       and i1["not_exhaustive_category_ids"] == [1] and i1["pk_not_annotated_category_ids"] == [5, 7] and i1["neg_category_ids"] == [] and "9" not in json.dumps(i0["neg_category_ids"]),
       "COCO (annotated): neg_category_ids só das verificadas ausentes; parcial em not_exhaustive; não anotada em pk_not_annotated; a classe ignore não entra")
    cats = json.loads(z.read([n for n in z.namelist() if n.endswith(".json") and "/annotations/" in n][0]))["categories"]
    ok(any(c["name"] == "Folha" and c["supercategory"] == "míldio" for c in cats) and any(c.get("pk_role") == "ignore" for c in cats), "COCO: hierarquia como supercategoria; papel da classe")
    r, z = cexport("coco", q, completeness="all")
    ok(r["images"] == 3 and r["excluded"] == {"unlabeled": 0, "incomplete": 0, "unknown_regions": 0}, "completeness=all: todas as imagens, com os campos de cobertura")
    cov2 = [{"sha256": s0, "classes": dict(full, **{"1": {"state": "complete", "types": ["bbox"]}}), "unknown": []}]
    r, z = cexport("coco", creq_write(cov2, "exp-req4"), task="segment", completeness="strict")
    ok(r["images"] == 0 and r["excluded"] == {"unlabeled": 1, "incomplete": 2, "unknown_regions": 0}, "tarefa segment: completa só em caixas não chega para segmentação; anotada sem cobertura também não (strict)")
    r, z = cexport("coco", creq_write(cov2, "exp-req4b"), task="detect", completeness="strict")
    ok(r["images"] == 1 and r["task"] == "detect", "tarefa detect: completa em caixas chega")
    cov3 = [{"sha256": s0, "classes": full, "unknown": [{"annotation": dict(box0, id="s4.zz"), "dataset_id": 4, "source_class": {"id": 3, "name": "praga"}, "relation": "unmapped"}]}]
    q3 = creq_write(cov3, "exp-req5")
    r, z = cexport("yolo", q3, yolo_remap=True)
    ok(r["images"] == 0 and r["excluded"]["unknown_regions"] == 1, "strict: imagem com objectos de classe desconhecida fica de fora (não se treina como se não tivesse nada)")
    r, z = cexport("coco", q3)
    ii = json.loads(z.read([n for n in z.namelist() if n.endswith("instances_train.json")][0]))
    unk = [c for c in ii["categories"] if c["name"] == "_desconhecida"]
    ok(unk and unk[0]["pk_role"] == "unknown" and any(a["category_id"] == unk[0]["id"] and a["iscrowd"] == 1 for a in ii["annotations"]),
       "COCO: regiões de classe desconhecida como _desconhecida com iscrowd=1 (ignoradas no treino)")
    r, z = cexport("pk", q)
    cl = [json.loads(l) for n in z.namelist() if "/coverage/" in n for l in z.read(n).decode().splitlines()]
    ok(len(cl) == 3 and {c["sha256"]: c["classes"].get("7") for c in cl}[s0] == "absent" and {c["sha256"]: c["classes"] for c in cl}[s2]["1"] == "not_annotated",
       "formato interno: coverage/<split>.jsonl com o estado de cada classe por imagem")
    r, z = cexport("coco", q, completeness="strict")
    ok(r["images"] == 1, "COCO strict pedido explicitamente")

    # ── várias pastas de dataset na mesma origem (lote/images, lote/annotations, _Manifest.csv), nomes repetidos entre lotes ──
    dm = os.path.join(T, "multi-yolo")
    for k, lote in enumerate(["lote1", "lote2"]):
        for j in range(2):
            wr(dm, "%s/images/%04d.png" % (lote, j), png(40, 30, seed=10 * k + j + 1))
            wr(dm, "%s/annotations/%04d.txt" % (lote, j), "%d 0.5 0.5 0.%d 0.2\n" % (k, j + 2))
        wr(dm, "%s/annotations/classes.txt" % lote, "folha\nfruto\n")
        wr(dm, "%s/_Manifest.csv" % lote, "file,annotation\nimages/0000.png,annotations/0000.txt\n")
    res, rep, imgs, anns, up = run_import(dm, os.path.join(T, "w-my"))
    s_ = rep["summary"]
    ok(s_["format"] == "yolo" and s_["images"] == 4 and s_["annotations"] == 4 and s_["annotations_rejected"] == 0,
       "YOLO em lote*/annotations/*.txt (sem pasta labels/) reconhecido e lido: %s" % json.dumps({k: s_[k] for k in ("format", "detected_from", "images", "annotations", "annotations_rejected")}))
    by = {i["name"]: i for i in imgs}
    cls = {a["image"]["name"]: a["annotations"][0]["class"]["id"] for a in anns}
    ok(cls.get("lote1/images/0000.png") == 0 and cls.get("lote2/images/0000.png") == 1 and all(by[n]["annotations"] == 1 for n in by),
       "cada etiqueta vai para a imagem do seu lote (0000.png existe nos dois)")
    ok(s_["other_files"] == 2 and "orphan_label" not in codes(rep), "_Manifest.csv contado como outro ficheiro, sem etiquetas órfãs")
    # o caso real: um lote com images/ (jpg e png), annotations/*.txt (vazios = sem objectos marcados), _Manifest.csv (path,md5,size,…), sem classes.txt
    import hashlib
    dl = os.path.join(T, "lote-real")
    rows = []
    for j, (ext, txt) in enumerate([(".jpg", "0 0.435547 0.330729 0.088281 0.061458\n"), (".png", ""), (".jpg", "0 0.5 0.5 0.1 0.1\n1 0.2 0.2 0.1 0.1\n")]):
        data = jpeg(64, 48) if ext == ".jpg" else png(64, 48, seed=j)
        if ext == ".jpg":
            data = data + bytes([j])   # conteúdos diferentes
        for rel, b in (("images/081QE1_%d%s" % (j, ext), data), ("annotations/081QE1_%d.txt" % j, txt.encode())):
            wr(dl, rel, b)
            rows.append("%s,%s,%d,torino:test/x,orig/%s" % (rel, hashlib.md5(b).hexdigest(), len(b), rel))
    wr(dl, "_Manifest.csv", "path,md5,size,image_id,original\n" + "\n".join(rows) + "\n")
    res, rep, imgs, anns, up = run_import(dl, os.path.join(T, "w-real"))
    s_ = rep["summary"]
    ok(s_["format"] == "yolo" and s_["images"] == 3 and s_["annotations"] == 3 and s_["annotated_images"] == 2 and s_["manifest_verified"] == 6,
       "lote real: YOLO reconhecido, as 3 imagens importadas (a sem objectos também), 3 anotações, manifesto com os 6 ficheiros confirmados %s" % json.dumps({k: s_.get(k) for k in ("format", "images", "annotations", "annotated_images", "manifest_verified")}))
    ok([c["name"] for c in rep["classes"]] == [None, None] and codes(rep) == ["class_unnamed"], "sem classes.txt: as classes 0 e 1 ficam sem nome e o relatório diz porquê (dás-lhes nome ou fazes a correspondência ao aplicar)")
    wr(dl, "images/081QE1_1.png", png(64, 48, seed=99))   # chegou diferente
    os.remove(os.path.join(dl, "annotations/081QE1_2.txt"))
    res, rep, imgs, anns, up = run_import(dl, os.path.join(T, "w-real2"))
    ok("manifest_mismatch" in codes(rep) and "manifest_missing" in codes(rep) and rep["summary"]["manifest_verified"] == 4, "manifesto: ficheiro alterado e ficheiro em falta → erros no relatório")
    dc = os.path.join(T, "multi-coco")
    for k, lote in enumerate(["lote1", "lote2"]):
        wr(dc, "%s/images/0000.png" % lote, png(40, 30, seed=50 + k))
        wr(dc, "%s/annotations/instances.json" % lote, json.dumps({"images": [{"id": 1, "file_name": "0000.png", "width": 40, "height": 30}],
            "categories": [{"id": 1, "name": "folha"}], "annotations": [{"id": 1, "image_id": 1, "category_id": 1, "bbox": [1 + 10 * k, 2, 5, 6]}]}))
    res, rep, imgs, anns, up = run_import(dc, os.path.join(T, "w-mc"))
    bx = {a["image"]["name"]: a["annotations"][0]["bbox"]["x"] for a in anns}
    ok(rep["summary"]["format"] == "coco" and bx == {"lote1/images/0000.png": 1, "lote2/images/0000.png": 11},
       "COCO por lote: o file_name procura primeiro a imagem do mesmo lote %s" % json.dumps(bx))
finally:
    shutil.rmtree(T, ignore_errors=True)

print("%d falha(s)" % FAILS[0])
sys.exit(1 if FAILS[0] else 0)
