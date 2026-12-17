# -*- coding: utf-8 -*-
"""Ajuda para tests/aiimage/test_io.php: corre o plugin pkio real sem agente nem MinIO.
  pkio_cli.py fixture <pasta>                         dataset COCO pequeno (3 imagens, 1 duplicado, classes 1/2/9)
  pkio_cli.py import <pasta> <saída> [parâmetros JSON] ds_import (parâmetros da tarefa criada pelo PK; a origem passa a
                                                      ser <pasta>) com envio simulado → report.json, images.jsonl, …
  pkio_cli.py zipcat <arquivo.zip> <sufixo>            conteúdo da entrada do ZIP que acaba em <sufixo>
  pkio_cli.py export <manifesto.jsonl> <imagens> <pedido> <saída> <formato>
                                                      ds_export (o manifesto aponta para <imagens>/<sha256>)"""
import json
import os
import shutil
import struct
import sys
import zlib

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "..", "assets", "aiimage", "packages", "pkio"))
import pkio  # noqa: E402
import pkio_sources as S  # noqa: E402


def png(w, h, seed):
    def chunk(t, d):
        return struct.pack(">I", len(d)) + t + d + struct.pack(">I", zlib.crc32(t + d) & 0xffffffff)
    rows = b"".join(b"\0" + bytes((x * 3 + y + seed) % 251 for x in range(w)) for y in range(h))
    return b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", w, h, 8, 0, 0, 0, 0)) + chunk(b"IDAT", zlib.compress(rows)) + chunk(b"IEND", b"")


class Ctx:
    def __init__(self, wd, out, inputs=()):
        self.workdir, self.run_id, self.stopping, self.inputs = wd, "r" * 32, False, list(inputs)
        self.outputs = [{"path": out}]
        os.makedirs(wd, exist_ok=True)

    def log(self, m):
        pass

    def progress(self, *a, **k):
        pass


class Up:
    def put(self, path, name):
        return {"status": "stored", "sha256": S.sha256_file(path), "size": os.path.getsize(path)}


def fixture(d):
    os.makedirs(os.path.join(d, "img"), exist_ok=True)
    for n, (w, h, s) in {"a.png": (100, 80, 1), "b.png": (60, 40, 2), "c.png": (50, 50, 3)}.items():
        with open(os.path.join(d, "img", n), "wb") as f:
            f.write(png(w, h, s))
    shutil.copyfile(os.path.join(d, "img", "a.png"), os.path.join(d, "img", "a_copia.png"))
    coco = {"images": [{"id": 1, "file_name": "img/a.png", "width": 100, "height": 80}, {"id": 2, "file_name": "img/b.png", "width": 60, "height": 40},
                       {"id": 3, "file_name": "img/c.png", "width": 50, "height": 50}],
            "categories": [{"id": 1, "name": "míldio"}, {"id": 2, "name": "Oidio"}, {"id": 9, "name": "praga"}],
            "annotations": [{"id": 1, "image_id": 1, "category_id": 1, "bbox": [10, 10, 20, 20]},
                            {"id": 2, "image_id": 1, "category_id": 2, "segmentation": [[1, 1, 30, 1, 30, 30]]},
                            {"id": 3, "image_id": 2, "category_id": 9, "bbox": [5, 5, 10, 10], "score": 0.5},
                            {"id": 4, "image_id": 2, "category_id": 1, "bbox": [55, 5, 10, 10]}]}
    with open(os.path.join(d, "coco.json"), "w", encoding="utf-8") as f:
        json.dump(coco, f, ensure_ascii=False)


def main(a):
    if a[0] == "fixture":
        fixture(a[1])
    elif a[0] == "import":
        p = dict(json.loads(a[3]) if len(a) > 3 else {}, source="path", path=a[1])
        res = pkio.ds_import(p, Ctx(a[2] + ".wd", a[2]), uploader=Up() if p.get("upload", True) else None)
        print(json.dumps(res, ensure_ascii=False))
    elif a[0] == "zipcat":
        import zipfile
        with zipfile.ZipFile(a[1]) as z:
            n = next(x for x in z.namelist() if x.endswith(a[2]))
            sys.stdout.write(z.read(n).decode("utf-8"))
    elif a[0] == "export":
        man, imgs, req, out, fmt = a[1:6]
        stage = out + ".man"
        os.makedirs(stage, exist_ok=True)
        shutil.copyfile(man, os.path.join(stage, "manifest.jsonl"))
        for line in open(man, encoding="utf-8"):
            e = json.loads(line)
            if "sha256" in e:
                dst = os.path.join(stage, "files", e["path"])
                os.makedirs(os.path.dirname(dst), exist_ok=True)
                shutil.copyfile(os.path.join(imgs, e["sha256"]), dst)
        print(json.dumps(pkio.ds_export({"format": fmt, "archive": "zip"}, Ctx(out + ".wd", out, [{"path": stage}, {"path": req}])), ensure_ascii=False))


if __name__ == "__main__":
    main(sys.argv[1:])
