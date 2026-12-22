# -*- coding: utf-8 -*-
"""Formatos de datasets do pacote pkio (só biblioteca padrão): leitura de cabeçalhos de imagem e conversão
COCO / YOLO (detect, segment, obb, pose) / Pascal VOC / LabelMe ↔ anotações intermédias no referencial da imagem
original (píxeis). Nada aqui altera classes: os ids e nomes vêm da origem tal como estão.

Anotação intermédia (antes de ganhar id e imagem):
    {"type": "bbox", "class": {"id": 3, "name": "folha"} | None, "bbox": {...} | "obbox" | "polygons" | "mask" |
     "keypoints" | "attributes" | "count", "confidence": 0.8?, "attributes": {...}?, "source": {"file", "ref", ...}}
Problema: {"severity": "error" | "warning", "code", "file", "msg", "ref"?}
"""
import json
import math
import os
import re
import struct
import xml.etree.ElementTree as ET
import zlib

IMG_EXT = {".png", ".jpg", ".jpeg", ".gif", ".bmp", ".webp", ".tif", ".tiff"}
MAX_JSON = 2 << 30          # anotações COCO até 2 GB
ROUND = 6


def problem(severity, code, file, msg, ref=None):
    p = {"severity": severity, "code": code, "file": file, "msg": msg}
    if ref is not None:
        p["ref"] = ref
    return p


def r6(v):
    v = round(float(v), ROUND)
    return int(v) if v == int(v) and abs(v) < 1e15 else v


# ── imagens ──
def _jpeg(f):
    """(largura, altura, orientação EXIF)"""
    f.seek(2)
    orient = 1
    while True:
        b = f.read(1)
        while b and b != b"\xff":
            b = f.read(1)
        while b == b"\xff":
            b = f.read(1)
        if not b:
            return None, None, orient
        m = b[0]
        if m in (0xD8, 0x01) or 0xD0 <= m <= 0xD7:
            continue
        seg = f.read(2)
        if len(seg) < 2:
            return None, None, orient
        ln = struct.unpack(">H", seg)[0]
        if m == 0xE1 and ln > 16:
            d = f.read(ln - 2)
            if d[:6] == b"Exif\0\0":
                orient = _exif_orientation(d[6:]) or 1
            continue
        if m in (0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF):
            d = f.read(5)
            if len(d) < 5:
                return None, None, orient
            h, w = struct.unpack(">HH", d[1:5])
            return w, h, orient
        f.seek(ln - 2, 1)


def _exif_orientation(t):
    try:
        e = "<" if t[:2] == b"II" else ">"
        off = struct.unpack(e + "I", t[4:8])[0]
        n = struct.unpack(e + "H", t[off:off + 2])[0]
        for i in range(n):
            p = off + 2 + 12 * i
            tag, typ = struct.unpack(e + "HH", t[p:p + 4])
            if tag == 0x0112 and typ == 3:
                return struct.unpack(e + "H", t[p + 8:p + 10])[0]
    except (struct.error, IndexError):
        return None
    return None


def _tiff(f):
    h = f.read(8)
    e = "<" if h[:2] == b"II" else ">"
    off = struct.unpack(e + "I", h[4:8])[0]
    f.seek(off)
    n = struct.unpack(e + "H", f.read(2))[0]
    w = ht = None
    orient = 1
    for _ in range(min(n, 500)):
        tag, typ, _cnt = struct.unpack(e + "HHI", f.read(8))
        raw = f.read(4)
        v = struct.unpack(e + "H", raw[:2])[0] if typ == 3 else struct.unpack(e + "I", raw)[0]
        if tag == 256:
            w = v
        elif tag == 257:
            ht = v
        elif tag == 274:
            orient = v
    return w, ht, orient


def image_info(path):
    """{"format", "width", "height", "orientation"} ou {"problem": código, "msg"} (ficheiro inválido)."""
    try:
        size = os.path.getsize(path)
        with open(path, "rb") as f:
            h = f.read(32)
            if size == 0:
                return {"problem": "empty", "msg": "ficheiro vazio"}
            fmt, w, ht, orient = None, None, None, 1
            if h[:8] == b"\x89PNG\r\n\x1a\n" and h[12:16] == b"IHDR":
                fmt = "png"
                w, ht = struct.unpack(">II", h[16:24])
                if zlib.crc32(h[12:29]) & 0xffffffff != struct.unpack(">I", h[29:33] if len(h) >= 33 else (h[29:] + f.read(1)))[0]:
                    return {"problem": "corrupt", "msg": "PNG com o cabeçalho corrompido (CRC)"}
                f.seek(max(0, size - 12))
                if f.read(12)[4:8] != b"IEND":
                    return {"problem": "truncated", "msg": "PNG incompleto (sem IEND no fim)"}
            elif h[:6] in (b"GIF87a", b"GIF89a"):
                fmt = "gif"
                w, ht = struct.unpack("<HH", h[6:10])
            elif h[:2] == b"BM" and len(h) >= 26:
                fmt = "bmp"
                w, ht = struct.unpack("<ii", h[18:26])
                ht = abs(ht)
            elif h[:4] == b"RIFF" and h[8:12] == b"WEBP":
                fmt = "webp"
                f.seek(12)
                c = f.read(30)
                if c[:4] == b"VP8X":
                    w, ht = 1 + int.from_bytes(c[12:15], "little"), 1 + int.from_bytes(c[15:18], "little")
                elif c[:4] == b"VP8 " and c[11:14] == b"\x9d\x01\x2a":
                    w, ht = struct.unpack("<HH", c[14:18])
                    w, ht = w & 0x3fff, ht & 0x3fff
                elif c[:4] == b"VP8L" and c[8:9] == b"\x2f":
                    b = int.from_bytes(c[9:13], "little")
                    w, ht = (b & 0x3fff) + 1, ((b >> 14) & 0x3fff) + 1
            elif h[:2] == b"\xff\xd8":
                fmt = "jpeg"
                w, ht, orient = _jpeg(f)
                f.seek(max(0, size - 2))
                if w and f.read(2) != b"\xff\xd9":
                    f.seek(max(0, size - 4096))
                    if b"\xff\xd9" not in f.read():
                        return {"problem": "truncated", "msg": "JPEG incompleto (sem marcador de fim)"}
            elif h[:4] in (b"II*\0", b"MM\0*"):
                fmt = "tiff"
                f.seek(0)
                w, ht, orient = _tiff(f)
            if not fmt:
                return {"problem": "not_image", "msg": "não é uma imagem reconhecida (PNG, JPEG, GIF, BMP, WebP, TIFF)"}
            if not w or not ht or w <= 0 or ht <= 0 or w > 1000000 or ht > 1000000:
                return {"problem": "corrupt", "msg": "%s sem dimensões válidas" % fmt.upper()}
            return {"format": fmt, "width": int(w), "height": int(ht), "orientation": int(orient or 1)}
    except (OSError, struct.error, ValueError) as e:
        return {"problem": "unreadable", "msg": "ilegível: %s" % e}


# ── RLE: interno = linha a linha (row-major), COCO = coluna a coluna (column-major) ──
def rle_decode(counts, n):
    out = bytearray(n)
    p, v = 0, 0
    for c in counts:
        if v:
            out[p:p + c] = b"\x01" * c
        p += c
        v ^= 1
    return out


def rle_encode(buf):
    counts, v, run = [], 0, 0
    for b in buf:
        b = 1 if b else 0
        if b == v:
            run += 1
        else:
            counts.append(run)
            v, run = b, 1
    counts.append(run)
    return counts


def rle_transpose(counts, h, w, to_rows):
    """COCO (colunas) → interno (linhas) com to_rows=True; o inverso com False."""
    src = rle_decode(counts, h * w)
    dst = bytearray(h * w)
    for y in range(h):
        row = y * w
        for x in range(w):
            if to_rows:
                dst[row + x] = src[x * h + y]
            else:
                dst[x * h + y] = src[row + x]
    return rle_encode(dst)


def coco_rle_from_string(s):
    cnts, p = [], 0
    while p < len(s):
        x, k, more = 0, 0, 1
        while more:
            c = ord(s[p]) - 48
            x |= (c & 0x1f) << (5 * k)
            more = c & 0x20
            p += 1
            k += 1
            if not more and (c & 0x10):
                x |= -1 << (5 * k)
        if len(cnts) > 2:
            x += cnts[-2]
        cnts.append(x)
    return cnts


def coco_rle_to_string(cnts):
    s = []
    for i, x in enumerate(cnts):
        if i > 2:
            x -= cnts[i - 2]
        more = True
        while more:
            c = x & 0x1f
            x >>= 5
            more = (x != -1) if (c & 0x10) else (x != 0)
            if more:
                c |= 0x20
            s.append(chr(c + 48))
    return "".join(s)


def png_decode(data):
    """PNG não entrelaçado de 8 bits (cinzento ou paleta) ou 16 bits cinzento → (largura, altura, valores por píxel)."""
    if data[:8] != b"\x89PNG\r\n\x1a\n":
        raise ValueError("não é PNG")
    p, idat, w = 8, [], None
    while p < len(data):
        n = struct.unpack(">I", data[p:p + 4])[0]
        t, d = data[p + 4:p + 8], data[p + 8:p + 8 + n]
        if t == b"IHDR":
            w, h, depth, ctype, _c, _f, inter = struct.unpack(">IIBBBBB", d)
            if inter or ctype not in (0, 3) or depth not in (8, 16) or (ctype == 3 and depth != 8):
                raise ValueError("PNG não suportado (só cinzento 8/16 bits ou paleta 8 bits, sem entrelaçamento)")
        elif t == b"IDAT":
            idat.append(d)
        elif t == b"IEND":
            break
        p += 12 + n
    if w is None:
        raise ValueError("PNG sem IHDR")
    bpp = depth // 8
    raw = zlib.decompress(b"".join(idat))
    stride = w * bpp
    prev = bytearray(stride)
    vals = []
    for y in range(h):
        ft = raw[y * (stride + 1)]
        line = bytearray(raw[y * (stride + 1) + 1:(y + 1) * (stride + 1)])
        for i in range(stride):
            a = line[i - bpp] if i >= bpp else 0
            b = prev[i]
            c = prev[i - bpp] if i >= bpp else 0
            if ft == 1:
                line[i] = (line[i] + a) & 255
            elif ft == 2:
                line[i] = (line[i] + b) & 255
            elif ft == 3:
                line[i] = (line[i] + (a + b) // 2) & 255
            elif ft == 4:
                pa, pb, pc = abs(b - c), abs(a - c), abs(a + b - 2 * c)
                line[i] = (line[i] + (a if pa <= pb and pa <= pc else b if pb <= pc else c)) & 255
        vals.extend(line if bpp == 1 else [line[i] << 8 | line[i + 1] for i in range(0, stride, 2)])
        prev = line
    return w, h, vals


# ── utilitários de geometria ──
def poly_area(pts):
    return abs(sum(pts[i][0] * pts[(i + 1) % len(pts)][1] - pts[(i + 1) % len(pts)][0] * pts[i][1] for i in range(len(pts)))) / 2


def bbox_of(points):
    xs, ys = [p[0] for p in points], [p[1] for p in points]
    return {"x": r6(min(xs)), "y": r6(min(ys)), "w": r6(max(xs) - min(xs)), "h": r6(max(ys) - min(ys))}


def corners_to_obbox(c):
    """4 cantos (x, y) → (obbox, None) se for um rectângulo (tolerância 1 %), senão (None, motivo)."""
    (x1, y1), (x2, y2), (x3, y3), (x4, y4) = c
    w, h = math.hypot(x2 - x1, y2 - y1), math.hypot(x3 - x2, y3 - y2)
    d1, d2 = math.hypot(x3 - x1, y3 - y1), math.hypot(x4 - x2, y4 - y2)
    if w <= 0 or h <= 0 or abs(d1 - d2) > 0.01 * max(d1, d2) or abs(math.hypot(w, h) - d1) > 0.01 * d1:
        return None, "os 4 pontos não formam um rectângulo"
    ang = math.degrees(math.atan2(y2 - y1, x2 - x1))
    if ang <= -180:
        ang += 360
    return {"cx": r6((x1 + x3) / 2), "cy": r6((y1 + y3) / 2), "w": r6(w), "h": r6(h), "angle": r6(ang)}, None


def obbox_corners(o):
    a = math.radians(o["angle"])
    ca, sa = math.cos(a), math.sin(a)
    out = []
    for dx, dy in ((-1, -1), (1, -1), (1, 1), (-1, 1)):
        x, y = dx * o["w"] / 2, dy * o["h"] / 2
        out.append((o["cx"] + x * ca - y * sa, o["cy"] + x * sa + y * ca))
    return out


def _cls(classes, cid):
    c = classes.get(cid)
    return {"id": cid, "name": c["name"]} if c and c.get("name") is not None else {"id": cid}


def _load_json(path, root, probs):
    rel = os.path.relpath(path, root).replace(os.sep, "/")
    try:
        if os.path.getsize(path) > MAX_JSON:
            probs.append(problem("error", "too_large", rel, "ficheiro de anotações demasiado grande"))
            return None
        with open(path, encoding="utf-8-sig") as f:
            return json.load(f)
    except (OSError, ValueError, UnicodeDecodeError) as e:
        probs.append(problem("error", "parse_error", rel, "JSON inválido: %s" % str(e)[:200]))
        return None


# ── detecção ──
# Várias pastas de dataset debaixo da mesma origem (lote1/images, lote1/annotations, lote2/…): a "raiz" de um ficheiro é
# a pasta acima de images/ ou annotations/; uma anotação procura primeiro a imagem com a mesma raiz.
IMG_DIRS = {"images", "image", "imgs", "img", "jpegimages", "photos", "fotos", "imagens"}
ANN_DIRS = {"annotations", "annotation", "labels", "label", "ann", "anns", "annots", "xml", "json", "anotacoes", "anotações"}


def ds_root(rel):
    d = os.path.dirname(rel)
    return os.path.dirname(d) if os.path.basename(d).lower() in IMG_DIRS | ANN_DIRS else d


def _same_root(cands, ref):
    r = ds_root(ref)
    return [p for p in cands if ds_root(p) == r]


def _yolo_txt(files, images):
    """.txt numa pasta de anotações com o mesmo nome (sem extensão) de uma imagem da mesma raiz → YOLO provável"""
    keys = {(ds_root(p), os.path.splitext(os.path.basename(p))[0]) for p in images}
    for f in files:
        if f.lower().endswith(".txt") and os.path.basename(os.path.dirname(f)).lower() in ANN_DIRS and (ds_root(f), os.path.splitext(os.path.basename(f))[0]) in keys:
            return f
    return None


def _is_names(f):
    """Ficheiro com um nome de classe por linha: classes.txt (LabelImg), obj.names (darknet), _darknet.labels (Roboflow)"""
    b = os.path.basename(f).lower()
    return b in ("classes.txt", "obj.names") or b.endswith("darknet.labels")


def _yolo_beside(root, files, images):
    """.txt ao lado da imagem com o mesmo nome (darknet, LabelImg) e com linhas «classe x y w h»: legendas e notas em .txt não contam"""
    stems = {os.path.splitext(p)[0] for p in images}
    n = 0
    for f in files:
        if not f.lower().endswith(".txt") or _is_names(f) or os.path.splitext(f)[0] not in stems:
            continue
        with open(os.path.join(root, f), encoding="utf-8-sig", errors="replace") as fh:
            t = fh.read(4096).split("\n")[0].split()
        if len(t) >= 5 and t[0].isdigit():
            try:
                if all(-0.5 <= float(x) <= 1.5 for x in t[1:5]):
                    return f
            except ValueError:
                pass
        n += 1
        if n >= 200:   # as primeiras podem estar vazias (imagens sem objectos)
            break
    return None


def check_manifests(root, files, probs):
    """Manifestos CSV que acompanham a origem (ex.: _Manifest.csv com path,md5,size): confirma que cada ficheiro listado
    chegou inteiro (tamanho e MD5). Só verifica — o manifesto não muda o que se importa. Devolve (verificados, manifestos)."""
    import csv
    import hashlib
    have = set(files)
    ok_n, used = 0, []
    for mf in files:
        if not re.match(r"^_?manifest\.csv$", os.path.basename(mf), re.I):
            continue
        base = os.path.dirname(mf)
        try:
            with open(os.path.join(root, mf), encoding="utf-8-sig", newline="") as fh:
                rows = list(csv.DictReader(fh))
        except (OSError, UnicodeDecodeError, csv.Error) as e:
            probs.append(problem("warning", "manifest_unreadable", mf, "manifesto ilegível: %s" % str(e)[:200]))
            continue
        cols = {c.lower().strip(): c for c in (rows[0].keys() if rows else [])}
        pc = cols.get("path") or cols.get("file") or cols.get("filename")
        if not pc:
            continue
        used.append(mf)
        for r in rows:
            rel = (r.get(pc) or "").replace("\\", "/").strip().lstrip("./")
            if not rel:
                continue
            f = (base + "/" + rel) if base else rel
            if f not in have:
                probs.append(problem("error", "manifest_missing", f, "listado em %s mas não chegou à origem" % mf))
                continue
            p = os.path.join(root, f)
            size, md5 = (r.get(cols.get("size", "")) or "").strip(), (r.get(cols.get("md5", "")) or "").strip().lower()
            if size.isdigit() and int(size) != os.path.getsize(p):
                probs.append(problem("error", "manifest_mismatch", f, "tamanho %d ≠ %s do manifesto (ficheiro incompleto?)" % (os.path.getsize(p), size)))
                continue
            if re.match(r"^[0-9a-f]{32}$", md5):
                h = hashlib.md5()
                with open(p, "rb") as fh:
                    for b in iter(lambda: fh.read(1 << 20), b""):
                        h.update(b)
                if h.hexdigest() != md5:
                    probs.append(problem("error", "manifest_mismatch", f, "MD5 diferente do manifesto (ficheiro alterado ou corrompido na transferência)"))
                    continue
            ok_n += 1
    return ok_n, used


def detect(root, files):
    """Formato provável a partir dos ficheiros (caminhos relativos). Devolve (formato, motivo)."""
    names = set(files)
    jsons = [f for f in files if f.lower().endswith(".json")]
    for f in jsons:
        if os.path.getsize(os.path.join(root, f)) > 64 << 20:
            head = open(os.path.join(root, f), "rb").read(1 << 16).decode("utf-8", "replace")
            if '"images"' in head and ('"annotations"' in head or '"categories"' in head):
                return "coco", f
            continue
        try:
            with open(os.path.join(root, f), encoding="utf-8-sig") as fh:
                d = json.load(fh)
        except (OSError, ValueError, UnicodeDecodeError):
            continue
        if isinstance(d, dict) and isinstance(d.get("images"), list) and ("annotations" in d or "categories" in d):
            return "coco", f
    if any(f.lower().endswith(".xml") for f in files):
        for f in files:
            if f.lower().endswith(".xml"):
                try:
                    if ET.parse(os.path.join(root, f)).getroot().tag == "annotation":
                        return "voc", f
                except (ET.ParseError, OSError):
                    continue
    for f in jsons:
        try:
            with open(os.path.join(root, f), encoding="utf-8-sig") as fh:
                d = json.load(fh)
        except (OSError, ValueError, UnicodeDecodeError):
            continue
        if isinstance(d, dict) and isinstance(d.get("shapes"), list) and "imagePath" in d:
            return "labelme", f
    yamls = [f for f in files if os.path.basename(f).lower() in ("data.yaml", "data.yml", "dataset.yaml")]
    if yamls or any(_is_names(f) for f in files) or any(f.lower().endswith(".txt") and "/labels/" in "/" + f for f in files):
        return "yolo", yamls[0] if yamls else "labels/*.txt"
    imgs = [f for f in files if os.path.splitext(f)[1].lower() in IMG_EXT]
    t = _yolo_txt(files, imgs) or _yolo_beside(root, files, imgs)
    if t:
        return "yolo", t
    return "images", "sem ficheiros de anotação reconhecidos"


# ── COCO ──
def read_coco(root, files, images, probs, ann_file=None):
    """images: {caminho relativo: info}. → (classes {id: {...}}, {caminho: [anotações]}, {caminho: (w, h) declarados}, ficheiros usados)"""
    cands = [ann_file] if ann_file else [f for f in files if f.lower().endswith(".json")]
    classes, out, dims, used = {}, {}, {}, []
    by_base = {}
    for p in images:
        by_base.setdefault(os.path.basename(p), []).append(p)
    for jf in cands:
        d = _load_json(os.path.join(root, jf), root, probs)
        if not (isinstance(d, dict) and isinstance(d.get("images"), list)):
            continue
        used.append(jf)
        kp_names = {}
        for c in d.get("categories") or []:
            if not isinstance(c, dict) or not isinstance(c.get("id"), int) or isinstance(c.get("id"), bool):
                probs.append(problem("error", "bad_class", jf, "categoria sem id inteiro", ref=c.get("id") if isinstance(c, dict) else None))
                continue
            name = c.get("name") if isinstance(c.get("name"), str) else None
            prev = classes.get(c["id"])
            if prev and prev["name"] != name:
                probs.append(problem("error", "class_conflict", jf, "categoria %d com nomes diferentes: %r e %r" % (c["id"], prev["name"], name), ref=c["id"]))
                continue
            extra = {k: c[k] for k in ("supercategory", "keypoints", "skeleton") if k in c}
            classes[c["id"]] = {"id": c["id"], "name": name, "source_id": c["id"], "extra": extra}
            if isinstance(c.get("keypoints"), list):
                kp_names[c["id"]] = [str(k) for k in c["keypoints"]]
        imgs = {}
        for im in d["images"]:
            if not isinstance(im, dict) or "id" not in im or not isinstance(im.get("file_name"), str):
                probs.append(problem("error", "bad_image_entry", jf, "imagem sem id ou file_name"))
                continue
            fn = im["file_name"].replace("\\", "/").lstrip("./")
            path = fn if fn in images else None
            if path is None:
                ends = [cand for cand in images if cand.endswith("/" + fn)]
                same = _same_root(ends, jf)
                path = same[0] if same else (ends[0] if len(ends) == 1 else None)
            if path is None:
                bs = by_base.get(os.path.basename(fn), [])
                same = _same_root(bs, jf)
                path = same[0] if len(same) == 1 else (bs[0] if len(bs) == 1 else None)
            if path is None:
                probs.append(problem("error", "missing_image", jf, "imagem %s não encontrada" % fn, ref=im["id"]))
                continue
            imgs[im["id"]] = path
            out.setdefault(path, [])
            if isinstance(im.get("width"), int) and isinstance(im.get("height"), int):
                dims[path] = (im["width"], im["height"])
        seen = set()
        for a in d.get("annotations") or []:
            if not isinstance(a, dict):
                continue
            ref = a.get("id")
            if ref in seen:
                probs.append(problem("error", "duplicate_ann_id", jf, "id de anotação repetido", ref=ref))
                continue
            seen.add(ref)
            path = imgs.get(a.get("image_id"))
            if path is None:
                probs.append(problem("error", "orphan_annotation", jf, "anotação para uma imagem inexistente (image_id %r)" % a.get("image_id"), ref=ref))
                continue
            cid = a.get("category_id")
            if cid not in classes:
                probs.append(problem("error", "unknown_class", jf, "category_id %r não está em categories" % cid, ref=ref))
                continue
            src = {"file": jf, "ref": ref}
            if a.get("iscrowd"):
                src["iscrowd"] = 1
            base = {"class": _cls(classes, cid), "source": src}
            if isinstance(a.get("score"), (int, float)) and not isinstance(a.get("score"), bool):
                base["confidence"] = r6(a["score"])
            if isinstance(a.get("attributes"), dict):
                base["attributes"] = a["attributes"]
            if isinstance(a.get("track_id"), (int, str)):
                base["track_id"] = str(a["track_id"])
            seg, bb = a.get("segmentation"), a.get("bbox")
            bbox = None
            if isinstance(bb, list) and len(bb) == 4 and all(isinstance(v, (int, float)) for v in bb):
                bbox = {"x": r6(bb[0]), "y": r6(bb[1]), "w": r6(bb[2]), "h": r6(bb[3])}
            kps = a.get("keypoints")
            if isinstance(kps, list) and kps and any(kps[2::3]):
                names = kp_names.get(cid) or ["kp%d" % i for i in range(len(kps) // 3)]
                pts = []
                for i in range(len(kps) // 3):
                    x, y, v = kps[3 * i:3 * i + 3]
                    v = int(v)
                    pts.append({"name": names[i] if i < len(names) else "kp%d" % i, "x": None if v == 0 else r6(x), "y": None if v == 0 else r6(y), "v": v})
                ann = dict(base, type="keypoints", keypoints=pts)
                if bbox:
                    ann["bbox"] = bbox
                out[path].append(ann)
                continue
            if isinstance(seg, list) and seg:
                polys = []
                for ring in seg:
                    if not isinstance(ring, list) or len(ring) < 6 or len(ring) % 2:
                        probs.append(problem("error", "bad_geometry", jf, "polígono com menos de 3 pontos ou coordenadas ímpares", ref=ref))
                        polys = None
                        break
                    polys.append({"outer": [[r6(ring[i]), r6(ring[i + 1])] for i in range(0, len(ring), 2)]})
                if polys:
                    out[path].append(dict(base, type="polygon", polygons=polys))
                continue
            if isinstance(seg, dict) and "counts" in seg and isinstance(seg.get("size"), list) and len(seg["size"]) == 2:
                h, w = int(seg["size"][0]), int(seg["size"][1])
                cnts = coco_rle_from_string(seg["counts"]) if isinstance(seg["counts"], str) else seg["counts"]
                if not isinstance(cnts, list) or sum(cnts) != h * w:
                    probs.append(problem("error", "bad_geometry", jf, "RLE com soma diferente de altura × largura", ref=ref))
                    continue
                ann = dict(base, type="mask", mask={"encoding": "rle", "size": [h, w], "counts": rle_transpose(cnts, h, w, True)})
                if bbox:
                    ann["bbox"] = bbox
                out[path].append(ann)
                continue
            if bbox:
                out[path].append(dict(base, type="bbox", bbox=bbox))
            else:
                probs.append(problem("error", "bad_geometry", jf, "anotação sem bbox, segmentation nem keypoints válidos", ref=ref))
    return classes, out, dims, used


def write_coco(out_dir, split, items, classes):
    """items: [{"file": nome no export, "width", "height", "doc"}] → annotations/instances_<split>.json; devolve avisos."""
    warn, anns = [], []
    cats = [dict({"id": c["id"], "name": c["name"], "supercategory": (c.get("extra") or {}).get("supercategory", "")}, **({"pk_role": c.get("pk_role") or c.get("role")} if (c.get("pk_role") or c.get("role")) else {}))
            for c in classes]
    kp_cat = {}
    imgs = []
    for i, it in enumerate(items, 1):
        imgs.append(dict({"id": i, "file_name": it["file"], "width": it["width"], "height": it["height"]}, **(it.get("coverage") or {})))
        for a in it["doc"]["annotations"]:
            t = a["type"]
            cid = (a.get("class") or {}).get("id")
            o = {"id": len(anns) + 1, "image_id": i, "category_id": cid, "iscrowd": 0}
            if a.get("confidence") is not None:
                o["score"] = a["confidence"]
            if t == "bbox":
                b = a["bbox"]
                o.update(bbox=[b["x"], b["y"], b["w"], b["h"]], area=r6(b["w"] * b["h"]), segmentation=[])
                if (a.get("ext") or {}).get("pk_unknown"):
                    o["iscrowd"] = 1   # região com objecto(s) de classe desconhecida: ignorar no treino/avaliação
            elif t == "polygon":
                if any(p.get("holes") for p in a["polygons"]):
                    warn.append("%s: polígono com buracos — o COCO não os representa (exportado só o contorno)" % a["id"])
                pts = [pt for p in a["polygons"] for pt in p["outer"]]
                o.update(segmentation=[[c for pt in p["outer"] for c in pt] for p in a["polygons"]], bbox=list(bbox_of(pts).values()),
                         area=r6(sum(poly_area(p["outer"]) for p in a["polygons"])))
            elif t == "mask" and a["mask"].get("counts") is not None:
                h, w = a["mask"]["size"]
                cols = rle_transpose(a["mask"]["counts"], h, w, False)
                o.update(segmentation={"size": [h, w], "counts": coco_rle_to_string(cols)}, area=sum(cols[1::2]), iscrowd=1 if (a.get("ext") or {}).get("source", {}).get("iscrowd") else 0)
                if a.get("bbox"):
                    o["bbox"] = [a["bbox"][k] for k in ("x", "y", "w", "h")]
            elif t == "keypoints":
                flat, names = [], []
                for k in a["keypoints"]:
                    flat += [0, 0, 0] if k["v"] == 0 else [k["x"], k["y"], k["v"]]
                    names.append(k["name"])
                kp_cat.setdefault(cid, names)
                o.update(keypoints=flat, num_keypoints=sum(1 for k in a["keypoints"] if k["v"] > 0))
                if a.get("bbox"):
                    o["bbox"] = [a["bbox"][k] for k in ("x", "y", "w", "h")]
            else:
                warn.append("%s: tipo %s não tem equivalente no COCO (não exportado)" % (a["id"], t))
                continue
            anns.append(o)
    for c in cats:
        if c["id"] in kp_cat:
            c["keypoints"] = kp_cat[c["id"]]
    os.makedirs(os.path.join(out_dir, "annotations"), exist_ok=True)
    with open(os.path.join(out_dir, "annotations", "instances_%s.json" % split), "w", encoding="utf-8") as f:
        json.dump({"info": {"description": "exportado pelo PK (pkio)"}, "images": imgs, "annotations": anns, "categories": cats}, f, ensure_ascii=False)
    return warn, len(anns)


# ── YOLO ──
def _yaml_names(text):
    """names de um data.yaml (lista em linha, lista em bloco ou dicionário id: nome) e kpt_shape — sem PyYAML."""
    names, kpt = None, None
    lines = [re.sub(r"(^|\s)#[^'\"]*$", "", ln).rstrip() for ln in text.splitlines()]
    for i, ln in enumerate(lines):
        s = ln
        m = re.match(r"^names\s*:\s*(.*)$", s)
        if m:
            v = m.group(1).strip()
            if v.startswith("["):
                body = v
                j = i
                while not body.rstrip().endswith("]") and j + 1 < len(lines):
                    j += 1
                    body += lines[j].strip()
                names = {k: _unq(x) for k, x in enumerate(_split_list(body.strip()[1:-1]))}
            elif v.startswith("{"):
                names = {}
                for part in _split_list(v.strip()[1:-1]):
                    k, _, n = part.partition(":")
                    if k.strip().isdigit():
                        names[int(k)] = _unq(n.strip())
            elif v == "":
                names = {}
                for ln2 in lines[i + 1:]:
                    if ln2.strip() == "" or ln2.lstrip().startswith("#"):
                        continue
                    if not ln2.startswith((" ", "\t", "-")):
                        break
                    t = ln2.strip()
                    if t.startswith("-"):
                        names[len(names)] = _unq(t[1:].strip())
                    else:
                        k, _, n = t.partition(":")
                        if k.strip().isdigit():
                            names[int(k.strip())] = _unq(n.strip())
        m = re.match(r"^kpt_shape\s*:\s*\[\s*(\d+)\s*,\s*(\d+)\s*\]", s)
        if m:
            kpt = (int(m.group(1)), int(m.group(2)))
    return names, kpt


def _split_list(s):
    out, cur, q = [], "", None
    for ch in s:
        if q:
            cur += ch
            if ch == q:
                q = None
        elif ch in "'\"":
            q = ch
            cur += ch
        elif ch == ",":
            out.append(cur.strip())
            cur = ""
        else:
            cur += ch
    if cur.strip():
        out.append(cur.strip())
    return out


def _unq(s):
    s = s.strip()
    return s[1:-1] if len(s) >= 2 and s[0] == s[-1] and s[0] in "'\"" else s


def read_yolo(root, files, images, probs):
    classes, kpt, yf = {}, None, None
    for f in files:
        b = os.path.basename(f).lower()
        if b in ("data.yaml", "data.yml", "dataset.yaml"):
            yf = f
            with open(os.path.join(root, f), encoding="utf-8-sig", errors="replace") as fh:
                names, kpt = _yaml_names(fh.read())
            for k, n in (names or {}).items():
                classes[k] = {"id": k, "name": n, "source_id": k}
            break
    used = [yf] if yf else []
    if not classes:
        first = None
        for f in files:
            if not _is_names(f):
                continue
            with open(os.path.join(root, f), encoding="utf-8-sig", errors="replace") as fh:
                names = [x.strip() for x in fh if x.strip()]
            used.append(f)
            if first is None:
                first = (f, names)
                classes = {k: {"id": k, "name": n, "source_id": k} for k, n in enumerate(names)}
            elif names != first[1]:   # uma lista por pasta (train, valid, test): têm de ser iguais, ou o mesmo número queria dizer coisas diferentes
                probs.append(problem("error", "class_conflict", f, "lista de classes diferente de %s: usei a de %s; confirma as anotações desta pasta ou importa-a à parte" % (first[0], first[0])))
    stem = {}
    for p in images:
        s = os.path.splitext(p)[0]
        stem[s] = p
        stem.setdefault(re.sub(r"(^|/)images/", r"\1labels/", s, count=1), p)
    by_root = {}
    for p in images:
        by_root.setdefault((ds_root(p), os.path.splitext(os.path.basename(p))[0]), p)
    out, unnamed = {p: [] for p in images}, set()
    for f in files:
        if not f.lower().endswith(".txt") or _is_names(f) or f.lower().endswith(("readme.txt", "license.txt")):
            continue
        s = os.path.splitext(f)[0]
        path = stem.get(s) or stem.get(re.sub(r"(^|/)labels/", r"\1images/", s, count=1))
        if path is None and os.path.basename(os.path.dirname(f)).lower() in ANN_DIRS:
            path = by_root.get((ds_root(f), os.path.basename(s)))
        if path is None:
            if "/labels/" in "/" + f or os.path.dirname(f) == "labels":
                probs.append(problem("warning", "orphan_label", f, "ficheiro de etiquetas sem imagem correspondente"))
            continue
        used.append(f)
        info = images[path]
        W, H = info["width"], info["height"]
        with open(os.path.join(root, f), encoding="utf-8-sig", errors="replace") as fh:
            for ln, line in enumerate(fh, 1):
                t = line.split()
                if not t:
                    continue
                try:
                    cid, v = int(t[0]), [float(x) for x in t[1:]]
                except ValueError:
                    probs.append(problem("error", "bad_line", f, "linha %d: valores não numéricos" % ln, ref=ln))
                    continue
                if any(math.isnan(x) or math.isinf(x) for x in v):
                    probs.append(problem("error", "bad_line", f, "linha %d: NaN/infinito" % ln, ref=ln))
                    continue
                if classes and cid not in classes:
                    probs.append(problem("error", "unknown_class", f, "linha %d: classe %d não está em names" % (ln, cid), ref=ln))
                    continue
                if not classes:
                    unnamed.add(cid)
                base = {"class": _cls(classes, cid), "source": {"file": f, "ref": ln}}
                n = len(v)
                if kpt and n >= 4 + kpt[0] * kpt[1] - 0 and n in (4 + kpt[0] * kpt[1], 5 + kpt[0] * kpt[1]):
                    cx, cy, w, h = v[:4]
                    pts = []
                    for i in range(kpt[0]):
                        q = v[4 + i * kpt[1]:4 + (i + 1) * kpt[1]]
                        vis = int(q[2]) if kpt[1] == 3 else 2
                        pts.append({"name": "kp%d" % i, "x": None if vis == 0 else r6(q[0] * W), "y": None if vis == 0 else r6(q[1] * H), "v": vis})
                    a = dict(base, type="keypoints", keypoints=pts, bbox={"x": r6((cx - w / 2) * W), "y": r6((cy - h / 2) * H), "w": r6(w * W), "h": r6(h * H)})
                elif n in (4, 5):
                    cx, cy, w, h = v[:4]
                    a = dict(base, type="bbox", bbox={"x": r6((cx - w / 2) * W), "y": r6((cy - h / 2) * H), "w": r6(w * W), "h": r6(h * H)})
                    if n == 5:
                        a["confidence"] = r6(v[4])
                elif n == 8:
                    c = [(v[i] * W, v[i + 1] * H) for i in range(0, 8, 2)]
                    ob, why = corners_to_obbox(c)
                    if ob:
                        a = dict(base, type="obbox", obbox=ob)
                    else:
                        a = dict(base, type="polygon", polygons=[{"outer": [[r6(x), r6(y)] for x, y in c]}])
                        probs.append(problem("warning", "obb_not_rect", f, "linha %d: %s — importado como polígono" % (ln, why), ref=ln))
                elif n >= 6 and n % 2 == 0:
                    a = dict(base, type="polygon", polygons=[{"outer": [[r6(v[i] * W), r6(v[i + 1] * H)] for i in range(0, n, 2)]}])
                else:
                    probs.append(problem("error", "bad_line", f, "linha %d: %d valores (esperado 4 caixa, 8 caixa orientada, ≥ 6 pares polígono ou pose)" % (ln, n), ref=ln))
                    continue
                out[path].append(a)
    for cid in sorted(unnamed):
        classes[cid] = {"id": cid, "name": None, "source_id": cid}
        probs.append(problem("error", "class_unnamed", yf or "data.yaml", "classe %d sem nome (sem data.yaml nem classes.txt)" % cid, ref=cid))
    return classes, out, {}, used


def write_yolo(out_dir, split, items, classes, rel_img, warn_types=True):
    warn, n = [], 0
    for it in items:
        lines = []
        W, H = it["width"], it["height"]
        for a in it["doc"]["annotations"]:
            cid = (a.get("class") or {}).get("id")
            t = a["type"]
            if t == "bbox":
                b = a["bbox"]
                lines.append("%d %.6f %.6f %.6f %.6f" % (cid, (b["x"] + b["w"] / 2) / W, (b["y"] + b["h"] / 2) / H, b["w"] / W, b["h"] / H))
            elif t == "obbox":
                lines.append("%d " % cid + " ".join("%.6f %.6f" % (x / W, y / H) for x, y in obbox_corners(a["obbox"])))
            elif t == "polygon":
                for p in a["polygons"]:
                    if p.get("holes"):
                        warn.append("%s: polígono com buracos — o YOLO não os representa (exportado só o contorno)" % a["id"])
                    lines.append("%d " % cid + " ".join("%.6f %.6f" % (x / W, y / H) for x, y in p["outer"]))
            elif t == "keypoints" and a.get("bbox"):
                b = a["bbox"]
                kp = " ".join("%.6f %.6f %d" % ((k["x"] or 0) / W, (k["y"] or 0) / H, k["v"]) for k in a["keypoints"])
                lines.append("%d %.6f %.6f %.6f %.6f %s" % (cid, (b["x"] + b["w"] / 2) / W, (b["y"] + b["h"] / 2) / H, b["w"] / W, b["h"] / H, kp))
            else:
                if warn_types:
                    warn.append("%s: tipo %s não tem equivalente no YOLO (não exportado)" % (a["id"], t))
                continue
            n += 1
        p = os.path.join(out_dir, "labels", split, os.path.splitext(it["file"])[0] + ".txt")
        os.makedirs(os.path.dirname(p), exist_ok=True)
        with open(p, "w", encoding="utf-8") as f:
            f.write("".join(l + "\n" for l in lines))
    return warn, n


def write_yolo_yaml(out_dir, splits, classes):
    with open(os.path.join(out_dir, "data.yaml"), "w", encoding="utf-8") as f:
        f.write("# exportado pelo PK (pkio)\npath: .\n")
        for s in ("train", "val", "test"):
            if s in splits:
                f.write("%s: images/%s\n" % (s, s))
        f.write("names:\n")
        for c in classes:
            f.write("  %d: %s\n" % (c["id"], json.dumps(c["name"], ensure_ascii=False)))


# ── Pascal VOC ──
def _num(el, tag):
    e = el.find(tag)
    return float(e.text) if e is not None and e.text and e.text.strip() else None


def read_voc(root, files, images, probs):
    names, out, dims, used = [], {}, {}, []
    by = {}
    for p in images:
        by.setdefault(os.path.basename(p), []).append(p)
        by.setdefault(os.path.splitext(os.path.basename(p))[0], []).append(p)
    raw = []
    for f in files:
        if not f.lower().endswith(".xml"):
            continue
        try:
            r = ET.parse(os.path.join(root, f)).getroot()
        except (ET.ParseError, OSError) as e:
            probs.append(problem("error", "parse_error", f, "XML inválido: %s" % str(e)[:200]))
            continue
        if r.tag != "annotation":
            continue
        fn = (r.findtext("filename") or "").strip()
        c = by.get(fn) or by.get(os.path.splitext(os.path.basename(f))[0]) or []
        if len(c) > 1:
            same = [p for p in c if os.path.dirname(p).replace("JPEGImages", "") == os.path.dirname(f).replace("Annotations", "")] or _same_root(c, f)
            c = same or c[:1]
        if not c:
            probs.append(problem("error", "missing_image", f, "imagem %s não encontrada" % (fn or "?")))
            continue
        used.append(f)
        path = c[0]
        out.setdefault(path, [])
        sz = r.find("size")
        if sz is not None and _num(sz, "width") and _num(sz, "height"):
            dims[path] = (int(_num(sz, "width")), int(_num(sz, "height")))
        for i, o in enumerate(r.findall("object"), 1):
            name = (o.findtext("name") or "").strip()
            if not name:
                probs.append(problem("error", "unknown_class", f, "objecto %d sem nome" % i, ref=i))
                continue
            if name not in names:
                names.append(name)
            bb = o.find("bndbox")
            vals = [_num(bb, k) for k in ("xmin", "ymin", "xmax", "ymax")] if bb is not None else [None]
            if None in vals:
                probs.append(problem("error", "bad_geometry", f, "objecto %d (%s) sem bndbox completo" % (i, name), ref=i))
                continue
            x1, y1, x2, y2 = vals
            attrs = {}
            for k in ("difficult", "truncated", "occluded"):
                v = o.findtext(k)
                if v is not None and v.strip() in ("0", "1"):
                    attrs[k] = v.strip() == "1"
            pose = (o.findtext("pose") or "").strip()
            if pose and pose != "Unspecified":
                attrs["pose"] = pose
            # VOC clássico é 1-based e inclusivo: (xmin-1, ymin-1) a (xmax, ymax) no referencial contínuo
            raw.append((path, name, {"type": "bbox", "bbox": {"x": r6(x1 - 1), "y": r6(y1 - 1), "w": r6(x2 - x1 + 1), "h": r6(y2 - y1 + 1)},
                                     "source": {"file": f, "ref": i, "voc": [x1, y1, x2, y2]}, **({"attributes": attrs} if attrs else {})}))
    classes = {i: {"id": i, "name": n, "source_id": n} for i, n in enumerate(sorted(names))}
    rev = {c["name"]: c["id"] for c in classes.values()}
    for path, name, a in raw:
        a["class"] = {"id": rev[name], "name": name}
        out[path].append(a)
    return classes, out, dims, used


def write_voc(out_dir, split, items, classes):
    names = {c["id"]: c["name"] for c in classes}
    warn, n = [], 0
    os.makedirs(os.path.join(out_dir, "Annotations"), exist_ok=True)
    os.makedirs(os.path.join(out_dir, "ImageSets", "Main"), exist_ok=True)
    with open(os.path.join(out_dir, "ImageSets", "Main", split + ".txt"), "a", encoding="utf-8") as lst:
        for it in items:
            r = ET.Element("annotation")
            ET.SubElement(r, "folder").text = "JPEGImages"
            ET.SubElement(r, "filename").text = os.path.basename(it["file"])
            s = ET.SubElement(r, "size")
            for k, v in (("width", it["width"]), ("height", it["height"]), ("depth", 3)):
                ET.SubElement(s, k).text = str(v)
            for a in it["doc"]["annotations"]:
                if a["type"] != "bbox":
                    warn.append("%s: tipo %s não tem equivalente no Pascal VOC (não exportado)" % (a["id"], a["type"]))
                    continue
                b = a["bbox"]
                o = ET.SubElement(r, "object")
                ET.SubElement(o, "name").text = names.get(a["class"]["id"], str(a["class"]["id"]))
                at = a.get("attributes") or {}
                for k in ("truncated", "difficult", "occluded"):
                    if k in at:
                        ET.SubElement(o, k).text = "1" if at[k] else "0"
                bb = ET.SubElement(o, "bndbox")
                for k, v in (("xmin", b["x"] + 1), ("ymin", b["y"] + 1), ("xmax", b["x"] + b["w"]), ("ymax", b["y"] + b["h"])):
                    ET.SubElement(bb, k).text = ("%d" % v) if float(v).is_integer() else ("%.3f" % v)
                n += 1
            stem = os.path.splitext(os.path.basename(it["file"]))[0]
            ET.ElementTree(r).write(os.path.join(out_dir, "Annotations", stem + ".xml"), encoding="utf-8", xml_declaration=True)
            lst.write(stem + "\n")
    return warn, n


# ── LabelMe ──
def read_labelme(root, files, images, probs):
    names, out, dims, used, raw = [], {}, {}, [], []
    for f in files:
        if not f.lower().endswith(".json"):
            continue
        d = _load_json(os.path.join(root, f), root, [])
        if not (isinstance(d, dict) and isinstance(d.get("shapes"), list) and "imagePath" in d):
            continue
        ip = os.path.normpath(os.path.join(os.path.dirname(f), str(d.get("imagePath") or "").replace("\\", "/"))).replace(os.sep, "/")
        path = ip if ip in images else None
        if path is None:
            s = os.path.splitext(f)[0]
            path = next((p for p in images if os.path.splitext(p)[0] == s), None)
        if path is None:
            probs.append(problem("error", "missing_image", f, "imagem %s não encontrada%s" % (d.get("imagePath"), " (o imageData embebido não é importado)" if d.get("imageData") else "")))
            continue
        used.append(f)
        out.setdefault(path, [])
        if isinstance(d.get("imageWidth"), int) and isinstance(d.get("imageHeight"), int):
            dims[path] = (d["imageWidth"], d["imageHeight"])
        flags = {k: v for k, v in (d.get("flags") or {}).items() if isinstance(v, bool)} if isinstance(d.get("flags"), dict) else {}
        if flags:
            raw.append((path, None, {"type": "attributes", "attributes": {re.sub(r"[^A-Za-z0-9_.-]", "_", k)[:64] or "flag": v for k, v in flags.items()}, "source": {"file": f, "ref": "flags"}}))
        groups = {}
        for i, s in enumerate(d["shapes"], 1):
            if not isinstance(s, dict):
                continue
            label = str(s.get("label") or "").strip()
            st = s.get("shape_type") or "polygon"
            pts = s.get("points") or []
            if not label:
                probs.append(problem("error", "unknown_class", f, "forma %d sem etiqueta" % i, ref=i))
                continue
            try:
                pts = [[r6(p[0]), r6(p[1])] for p in pts]
            except (TypeError, IndexError, ValueError):
                probs.append(problem("error", "bad_geometry", f, "forma %d com pontos inválidos" % i, ref=i))
                continue
            src = {"file": f, "ref": i}
            if s.get("group_id") is not None:
                src["group_id"] = s["group_id"]
            attrs = {k: v for k, v in (s.get("flags") or {}).items() if isinstance(v, bool)} if isinstance(s.get("flags"), dict) else {}
            extra = {"attributes": {re.sub(r"[^A-Za-z0-9_.-]", "_", k)[:64] or "flag": v for k, v in attrs.items()}} if attrs else {}
            if s.get("description"):
                src["description"] = str(s["description"])[:500]
            if st == "rectangle" and len(pts) == 2:
                (x1, y1), (x2, y2) = pts
                a = {"type": "bbox", "bbox": {"x": min(x1, x2), "y": min(y1, y2), "w": r6(abs(x2 - x1)), "h": r6(abs(y2 - y1))}}
            elif st == "polygon" and len(pts) >= 3:
                a = {"type": "polygon", "polygons": [{"outer": pts}]}
            elif st == "point" and len(pts) == 1 and s.get("group_id") is not None:
                groups.setdefault(s["group_id"], []).append((label, pts[0], src))
                continue
            elif st in ("point", "points") and pts:
                a = {"type": "keypoints", "keypoints": [{"name": "p%d" % j, "x": p[0], "y": p[1], "v": 2} for j, p in enumerate(pts)]}
            else:
                probs.append(problem("warning", "unsupported_shape", f, "forma %d (%s, %d pontos) não importada — fica no ficheiro original" % (i, st, len(pts)), ref=i))
                continue
            if label not in names:
                names.append(label)
            raw.append((path, label, dict(a, source=src, **extra)))
        for g, members in groups.items():   # pontos com o mesmo group_id = um conjunto de pontos-chave
            lab = members[0][0]
            if lab not in names:
                names.append(lab)
            raw.append((path, lab, {"type": "keypoints", "keypoints": [{"name": "p%d" % j, "x": p[0], "y": p[1], "v": 2} for j, (_l, p, _s) in enumerate(members)],
                                    "source": {"file": f, "ref": "group:%s" % g, "group_id": g}}))
    classes = {i: {"id": i, "name": n, "source_id": n} for i, n in enumerate(sorted(names))}
    rev = {c["name"]: c["id"] for c in classes.values()}
    for path, label, a in raw:
        if label is not None:
            a["class"] = {"id": rev[label], "name": label}
        out[path].append(a)
    return classes, out, dims, used


def write_labelme(out_dir, split, items, classes, img_rel):
    names = {c["id"]: c["name"] for c in classes}
    warn, n = [], 0
    for it in items:
        shapes, flags = [], {}
        for a in it["doc"]["annotations"]:
            lab = names.get((a.get("class") or {}).get("id"), "")
            t = a["type"]
            if t == "bbox":
                b = a["bbox"]
                shapes.append({"label": lab, "points": [[b["x"], b["y"]], [b["x"] + b["w"], b["y"] + b["h"]]], "shape_type": "rectangle", "group_id": None, "flags": {}})
            elif t == "polygon":
                for p in a["polygons"]:
                    if p.get("holes"):
                        warn.append("%s: polígono com buracos — o LabelMe não os representa (exportado só o contorno)" % a["id"])
                    shapes.append({"label": lab, "points": p["outer"], "shape_type": "polygon", "group_id": None, "flags": {}})
            elif t == "keypoints":
                g = len(shapes) + 1
                for k in a["keypoints"]:
                    if k["v"]:
                        shapes.append({"label": lab, "points": [[k["x"], k["y"]]], "shape_type": "point", "group_id": g, "flags": {}})
            elif t == "classification":
                flags[lab] = True
            elif t == "attributes":
                flags.update({k: v for k, v in a["attributes"].items() if isinstance(v, bool)})
            else:
                warn.append("%s: tipo %s não tem equivalente no LabelMe (não exportado)" % (a["id"], t))
                continue
            n += 1
        d = {"version": "5.2.1", "flags": flags, "shapes": shapes, "imagePath": os.path.basename(it["file"]), "imageData": None,
             "imageHeight": it["height"], "imageWidth": it["width"]}
        p = os.path.join(out_dir, img_rel, split, os.path.splitext(it["file"])[0] + ".json")
        os.makedirs(os.path.dirname(p), exist_ok=True)
        with open(p, "w", encoding="utf-8") as f:
            json.dump(d, f, ensure_ascii=False, indent=1)
    return warn, n


READERS = {"coco": read_coco, "yolo": read_yolo, "voc": read_voc, "labelme": read_labelme}
