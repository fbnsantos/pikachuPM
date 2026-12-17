# -*- coding: utf-8 -*-
"""pkmedia — preparação de imagens para o browser, nos servidores emparelhados (nunca no PK).

Plugin pkmedia.prepare: o PK envia (entradas da tarefa)
  [0] manifesto ai-datasets/media/requests/<uuid>.jsonl → o agente transfere os originais do ai-raw para files/<sha256>
  [1] pedido ai-derived/media/<uuid>/request/ (spec.json + tasks.jsonl)
e recebe (saída [0], enviada para ai-derived/media/<uuid>/) os derivados e index.jsonl, uma linha por (imagem, variante):
  {"sha256", "variant", "recipe", "status": ready|skipped|failed, "key", "sha", "size", "ctype", "width", "height", "info", "error"}

Variantes (os parâmetros vêm do PK em spec.json; o PK só pede as que ainda não tem — é ele que faz a cache):
  thumb / preview  WebP reduzido (sem ampliar), no referencial da imagem original (sem rodar pela orientação EXIF)
  webp             WebP com a resolução original (até 16383 px por lado)
  tiles            pirâmide de tiles WebP num só ficheiro (tiles.pack) + tabela de deslocamentos (o PK serve cada tile por Range)
  meta             metadados (formato, dimensões, bandas, bits, EXIF, ICC, DPI, GPS)
  msi              composição RGB de imagens multiespectrais / 16 bits (bandas escolhidas, esticamento por percentis)
  mask             rasterização das anotações (polígonos, máscaras RLE/PNG, mapas semânticos) num mapa de classes PNG + sobreposição

Pillow faz as imagens (receita "pillow" no Installation Manager); numpy + tifffile, se existirem, lêem TIFF com muitas bandas
sem as carregar todas. Metadados básicos e máscaras usam só a biblioteca padrão.
"""
import hashlib
import json
import math
import os
import struct
import time
import zlib

FORMAT = "pkmedia/1"
WEBP_MAX = 16383
MASK_IGNORE = {8: 255, 16: 65535}


class MediaError(Exception):
    pass


class Skip(Exception):
    """A variante não se aplica a esta imagem (fica em cache como "skipped", com o motivo)."""


def _pil():
    try:
        from PIL import Image
    except ImportError:
        raise MediaError("Pillow não está instalado neste ambiente (instala a receita pillow no Installation Manager)")
    return Image


def _np():
    try:
        import numpy
        return numpy
    except ImportError:
        return None


def _sha(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for b in iter(lambda: f.read(1 << 20), b""):
            h.update(b)
    return h.hexdigest()


# ── cabeçalhos (biblioteca padrão) ──
def sniff(path):
    """{"format", "width", "height", "bands"?, "bits"?} só a partir do cabeçalho (sem descodificar a imagem)."""
    with open(path, "rb") as f:
        h = f.read(64)
        if h[:8] == b"\x89PNG\r\n\x1a\n" and h[12:16] == b"IHDR":
            w, ht, depth, ct = struct.unpack(">IIBB", h[16:26])
            return {"format": "png", "width": w, "height": ht, "bits": depth, "bands": {0: 1, 2: 3, 3: 1, 4: 2, 6: 4}.get(ct)}
        if h[:6] in (b"GIF87a", b"GIF89a"):
            w, ht = struct.unpack("<HH", h[6:10])
            return {"format": "gif", "width": w, "height": ht, "bits": 8}
        if h[:2] == b"BM" and len(h) >= 30:
            w, ht = struct.unpack("<ii", h[18:26])
            return {"format": "bmp", "width": w, "height": abs(ht), "bits": struct.unpack("<H", h[28:30])[0]}
        if h[:4] == b"RIFF" and h[8:12] == b"WEBP":
            c = h[12:16]
            if c == b"VP8X":
                return {"format": "webp", "width": 1 + int.from_bytes(h[24:27], "little"), "height": 1 + int.from_bytes(h[27:30], "little")}
            if c == b"VP8 " and h[23:26] == b"\x9d\x01\x2a":
                w, ht = struct.unpack("<HH", h[26:30])
                return {"format": "webp", "width": w & 0x3FFF, "height": ht & 0x3FFF}
            if c == b"VP8L" and h[20:21] == b"\x2f":
                b = int.from_bytes(h[21:25], "little")
                return {"format": "webp", "width": (b & 0x3FFF) + 1, "height": ((b >> 14) & 0x3FFF) + 1}
            return {"format": "webp"}
        if h[:4] in (b"II*\x00", b"MM\x00*"):
            return _tiff_header(f, h[:2] == b"II")
        if h[:2] == b"\xff\xd8":
            return _jpeg_header(f)
    return {"format": None}


def _tiff_header(f, le):
    e = "<" if le else ">"
    f.seek(4)
    off = struct.unpack(e + "I", f.read(4))[0]
    f.seek(off)
    n = struct.unpack(e + "H", f.read(2))[0]
    tags = {}
    for _ in range(min(n, 500)):
        tag, typ, cnt = struct.unpack(e + "HHI", f.read(8))
        raw = f.read(4)
        if cnt == 1 and typ == 3:
            tags[tag] = struct.unpack(e + "H", raw[:2])[0]
        elif cnt == 1 and typ == 4:
            tags[tag] = struct.unpack(e + "I", raw)[0]
        elif typ == 3 and cnt == 2:
            tags[tag] = struct.unpack(e + "H", raw[:2])[0]
    return {"format": "tiff", "width": tags.get(256), "height": tags.get(257), "bands": tags.get(277, 1), "bits": tags.get(258)}


def _jpeg_header(f):
    f.seek(2)
    while True:
        b = f.read(1)
        while b and b != b"\xff":
            b = f.read(1)
        while b == b"\xff":
            b = f.read(1)
        if not b:
            return {"format": "jpeg"}
        m = b[0]
        if m in (0xD8, 0x01) or 0xD0 <= m <= 0xD7:
            continue
        seg = f.read(2)
        if len(seg) < 2:
            return {"format": "jpeg"}
        ln = struct.unpack(">H", seg)[0]
        if m in (0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF):
            d = f.read(6)
            ht, w = struct.unpack(">HH", d[1:5])
            return {"format": "jpeg", "width": w, "height": ht, "bits": d[0], "bands": d[5]}
        f.seek(ln - 2, 1)


# ── PNG (biblioteca padrão): codificação em blocos, sem a imagem inteira comprimida em memória ──
def _chunk(t, d):
    return struct.pack(">I", len(d)) + t + d + struct.pack(">I", zlib.crc32(t + d) & 0xFFFFFFFF)


def png_write(path, w, h, rows, bits=8, ctype=0):
    """rows: iterável de bytes por linha (sem o byte do filtro). ctype 0 = cinzento, 6 = RGBA."""
    z = zlib.compressobj(6)
    with open(path, "wb") as f:
        f.write(b"\x89PNG\r\n\x1a\n" + _chunk(b"IHDR", struct.pack(">IIBBBBB", w, h, bits, ctype, 0, 0, 0)))
        buf = []
        for r in rows:
            c = z.compress(b"\x00" + bytes(r))
            if c:
                buf.append(c)
            if sum(map(len, buf)) > 1 << 20:
                f.write(_chunk(b"IDAT", b"".join(buf)))
                buf = []
        buf.append(z.flush())
        f.write(_chunk(b"IDAT", b"".join(buf)) + _chunk(b"IEND", b""))


def png_decode(data):
    """PNG não entrelaçado de 8 bits (cinzento ou paleta) ou 16 bits cinzento → (largura, altura, valores por píxel)."""
    if data[:8] != b"\x89PNG\r\n\x1a\n":
        raise MediaError("não é PNG")
    p, idat, w = 8, [], None
    while p < len(data):
        n = struct.unpack(">I", data[p:p + 4])[0]
        t, d = data[p + 4:p + 8], data[p + 8:p + 8 + n]
        if t == b"IHDR":
            w, h, depth, ctype, _c, _f, inter = struct.unpack(">IIBBBBB", d)
            if inter or ctype not in (0, 3) or depth not in (8, 16) or (ctype == 3 and depth != 8):
                raise MediaError("PNG de máscara não suportado (só cinzento 8/16 bits ou paleta 8 bits, sem entrelaçamento)")
        elif t == b"IDAT":
            idat.append(d)
        elif t == b"IEND":
            break
        p += 12 + n
    if w is None:
        raise MediaError("PNG sem IHDR")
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


# ── máscaras ──
def fill_polygons(lab, w, h, polygons, value):
    """Pinta (regra par-ímpar, centro dos píxeis) um multi-polígono {outer, holes} em lab (lista de linhas)."""
    for poly in polygons:
        rings = [poly["outer"]] + list(poly.get("holes") or [])
        edges = []
        for ring in rings:
            for i in range(len(ring)):
                (x0, y0), (x1, y1) = ring[i][:2], ring[(i + 1) % len(ring)][:2]
                if y0 != y1:
                    edges.append((x0, y0, x1, y1) if y0 < y1 else (x1, y1, x0, y0))
        if not edges:
            continue
        ymin = max(0, int(math.floor(min(e[1] for e in edges))))
        ymax = min(h - 1, int(math.ceil(max(e[3] for e in edges))))
        for y in range(ymin, ymax + 1):
            cy = y + 0.5
            xs = sorted(x0 + (cy - y0) * (x1 - x0) / (y1 - y0) for x0, y0, x1, y1 in edges if y0 <= cy < y1)
            row = lab[y]
            for k in range(0, len(xs) - 1, 2):
                a = max(0, int(math.ceil(xs[k] - 0.5)))
                b = min(w, int(math.ceil(xs[k + 1] - 0.5)))
                for x in range(a, b):
                    row[x] = value


def rle_rows(counts, w, h):
    """RLE por linhas (fundo, objecto, …) → píxeis do objecto por linha: [(y, x0, x1), …]"""
    out, p, fg = [], 0, False
    for c in counts:
        if fg and c:
            s, e = p, p + c
            while s < e:
                y, x = divmod(s, w)
                n = min(e - s, w - x)
                if y < h:
                    out.append((y, x, x + n))
                s += n
        p += c
        fg = not fg
    return out


def rasterize(doc, fetch=None, palette=None):
    """Documento de anotação → (largura, altura, bits, linhas do mapa de classes, info).
    Valor do píxel = id da classe + 1; 0 = fundo/sem anotação; o valor máximo (255 ou 65535) = classe desconhecida.
    A ordem é a do documento (as anotações seguintes ficam por cima); mapas semânticos primeiro."""
    img = doc["image"]
    w, h = int(img["width"]), int(img["height"])
    anns = [a for a in doc.get("annotations") or [] if a.get("type") in ("polygon", "mask", "semantic")]
    ids = [int(a["class"]["id"]) for a in anns if isinstance(a.get("class"), dict) and isinstance(a["class"].get("id"), int)]
    for a in anns:
        if a["type"] == "semantic":
            ids += [int(c) for c in (a.get("labels") or {}).values() if isinstance(c, int)]
    bits = 8 if max(ids + [0]) + 1 < 255 else 16
    ign = MASK_IGNORE[bits]
    lab = [([0] * w) for _ in range(h)]
    used, skipped = {}, []
    order = [a for a in anns if a["type"] == "semantic"] + [a for a in anns if a["type"] != "semantic"]
    for a in order:
        cid = a["class"]["id"] if isinstance(a.get("class"), dict) and isinstance(a["class"].get("id"), int) else None
        val = cid + 1 if cid is not None else ign
        try:
            if a["type"] == "polygon":
                fill_polygons(lab, w, h, a.get("polygons") or [], val)
            elif a["type"] == "mask":
                m = a["mask"]
                if m.get("counts") is not None:
                    counts = m["counts"]
                elif fetch is None:
                    raise MediaError("máscara no MinIO sem acesso ao armazenamento")
                elif m["ref"].endswith(".rle.json"):
                    counts = json.loads(fetch(m["ref"], m["sha256"]).decode("utf-8"))["counts"]
                else:
                    mw, mh, vals = png_decode(fetch(m["ref"], m["sha256"]))
                    if (mw, mh) != (w, h):
                        raise MediaError("dimensões da máscara diferentes das da imagem")
                    for y in range(h):
                        row, base = lab[y], y * w
                        for x in range(w):
                            if vals[base + x]:
                                row[x] = val
                    counts = None
                if counts is not None:
                    for y, x0, x1 in rle_rows(counts, w, h):
                        lab[y][x0:x1] = [val] * (x1 - x0)
            else:   # semantic: valor do píxel → classe (null = fundo)
                m = a["mask"]
                if fetch is None or not m.get("ref"):
                    raise MediaError("mapa semântico no MinIO sem acesso ao armazenamento")
                mw, mh, vals = png_decode(fetch(m["ref"], m["sha256"]))
                if (mw, mh) != (w, h):
                    raise MediaError("dimensões do mapa semântico diferentes das da imagem")
                tr = {int(k): (int(v) + 1 if isinstance(v, int) else 0) for k, v in (a.get("labels") or {}).items()}
                for y in range(h):
                    row, base = lab[y], y * w
                    for x in range(w):
                        t = tr.get(vals[base + x], 0)
                        if t:
                            row[x] = t
        except MediaError as e:
            skipped.append({"id": a.get("id"), "type": a["type"], "error": str(e)})
            continue
    for row in lab:
        for v in row:
            if v:
                used[v] = used.get(v, 0) + 1
    info = {"encoding": "class_id+1", "background": 0, "unknown": ign, "bits": bits,
            "pixels": {("unknown" if v == ign else str(v - 1)): n for v, n in sorted(used.items())},
            "annotations": len(order), "skipped": skipped}
    return w, h, bits, lab, info


def _colour(cid, palette):
    c = (palette or {}).get(str(cid))
    if isinstance(c, str) and len(c) == 7 and c[0] == "#":
        try:
            return int(c[1:3], 16), int(c[3:5], 16), int(c[5:7], 16)
        except ValueError:
            pass
    g = (cid * 0.618033988749895) % 1.0   # cores distintas e estáveis por id
    i, f = int(g * 6), g * 6 - int(g * 6)
    q, t = int(255 * (1 - f) * 0.85), int(255 * f * 0.85)
    return [(217, t, 30), (q, 217, 30), (30, 217, t), (30, q, 217), (t, 30, 217), (217, 30, q)][i % 6]


def mask_outputs(lab, w, h, bits, info, base, size, palette):
    """Grava <base>.png (mapa de classes) e <base>-overlay.png (RGBA reduzido, por vizinho mais próximo)."""
    if bits == 8:
        png_write(base + ".png", w, h, (bytes(r) for r in lab), 8, 0)
    else:
        png_write(base + ".png", w, h, (b"".join(struct.pack(">H", v) for v in r) for r in lab), 16, 0)
    s = min(1.0, float(size) / max(w, h))
    ow, oh = max(1, int(round(w * s))), max(1, int(round(h * s)))
    ign = MASK_IGNORE[bits]
    cols = {}

    def px(v):
        if v not in cols:
            cols[v] = b"\x00\x00\x00\x00" if v == 0 else (b"\x80\x80\x80\xa0" if v == ign else bytes(_colour(v - 1, palette)) + b"\xa0")
        return cols[v]

    xs = [min(w - 1, int((x + 0.5) / s)) for x in range(ow)]
    rows = (b"".join(px(lab[min(h - 1, int((y + 0.5) / s))][x]) for x in xs) for y in range(oh))
    png_write(base + "-overlay.png", ow, oh, rows, 8, 6)
    return ow, oh


# ── imagens (Pillow) ──
def _percentile_from_hist(hist, lo, hi, p):
    tot = float(sum(hist)) or 1.0
    acc = 0.0
    for i, n in enumerate(hist):
        acc += n
        if acc / tot * 100.0 >= p:
            return lo + (hi - lo) * i / float(len(hist) - 1)
    return hi


def _stretch_pil(im, pct):
    """Imagem de 1 banda de 16/32 bits ou vírgula flutuante → 'L' com esticamento por percentis."""
    Image = _pil()
    f = im.convert("F") if im.mode != "F" else im
    lo, hi = f.getextrema()
    if hi <= lo:
        return Image.new("L", im.size, 0), [lo, hi]
    hist = f.histogram(extrema=(lo, hi))
    a, b = _percentile_from_hist(hist, lo, hi, pct[0]), _percentile_from_hist(hist, lo, hi, pct[1])
    if b <= a:
        a, b = lo, hi
    k = 255.0 / (b - a)
    return f.point(lambda v: (v - a) * k).convert("L"), [round(a, 4), round(b, 4)]


def _tiff_array(path, max_side=None):
    """TIFF com muitas bandas (numpy + tifffile): (array H×W×C reduzido por passo, n bandas, dtype, (W, H)). None se não der."""
    np = _np()
    try:
        import tifffile
    except ImportError:
        return None
    if np is None:
        return None
    try:
        arr = tifffile.memmap(path)
    except Exception:
        try:
            arr = tifffile.imread(path, aszarr=False)
        except Exception:
            return None
    if arr.ndim == 2:
        arr = arr[:, :, None]
    elif arr.ndim == 3 and arr.shape[0] < min(arr.shape[1], arr.shape[2]) and arr.shape[0] <= 512:
        arr = np.moveaxis(arr, 0, 2)   # C×H×W → H×W×C (sem copiar)
    elif arr.ndim != 3:
        return None
    H, W, C = arr.shape
    step = max(1, int(math.ceil(max(W, H) / float(max_side)))) if max_side else 1
    return arr[::step, ::step, :], C, str(arr.dtype), (W, H)


def load_display(path, target=None, bands=None, pct=(2.0, 98.0), max_pixels=None):
    """Imagem pronta a mostrar (RGB/RGBA/L de 8 bits) + informação (bandas, intervalos). target: lado máximo (reduz já na leitura)."""
    Image = _pil()
    if max_pixels:
        Image.MAX_IMAGE_PIXELS = int(max_pixels)
    info = {}
    im = None
    try:
        im = Image.open(path)
        if target and im.format == "JPEG":
            im.draft("RGB", (target, target))   # descodifica já reduzido (1/2, 1/4, 1/8)
        im.load()
    except Exception as e:
        hd = sniff(path)
        ta = _tiff_array(path, target) if hd.get("format") == "tiff" else None
        if ta is None:
            raise MediaError("não foi possível ler a imagem: %s" % e)
        return _from_array(ta, bands, pct, info)
    info.update({"mode": im.mode, "bands": len(im.getbands()), "size": list(im.size)})
    if im.mode in ("RGB", "L", "RGBA", "LA"):
        out = im
    elif im.mode == "P":
        out = im.convert("RGBA" if "transparency" in im.info else "RGB")
    elif im.mode in ("1", "CMYK", "YCbCr", "LAB", "HSV", "RGBX", "RGBa", "La", "PA"):
        out = im.convert("RGBA" if im.mode in ("RGBa", "La", "PA") else "RGB")
    elif im.mode.startswith("I") or im.mode == "F":
        out, rng = _stretch_pil(im, pct)
        info["stretch"] = [rng]
    else:
        out = im.convert("RGB")
    if target and max(out.size) > target:
        out = out.copy()
        out.thumbnail((target, target), Image.LANCZOS, reducing_gap=3.0)
    return out, info


def _from_array(ta, bands, pct, info):
    Image, np = _pil(), _np()
    arr, C, dtype, (W, H) = ta
    use = [b - 1 for b in (bands or []) if 1 <= b <= C] or ([0, 1, 2] if C >= 3 else [0])
    use = use[:3] if len(use) >= 3 else use[:1]
    ch, rngs = [], []
    for b in use:
        x = np.asarray(arr[:, :, b], dtype=np.float32)
        fin = x[np.isfinite(x)]
        a, z = (float(np.percentile(fin, pct[0])), float(np.percentile(fin, pct[1]))) if fin.size else (0.0, 1.0)
        if z <= a:
            z = a + 1.0
        ch.append(np.clip((np.nan_to_num(x, nan=a) - a) * (255.0 / (z - a)), 0, 255).astype(np.uint8))
        rngs.append([round(a, 4), round(z, 4)])
    out = Image.fromarray(np.dstack(ch) if len(ch) == 3 else ch[0], "RGB" if len(ch) == 3 else "L")
    info.update({"bands": C, "dtype": dtype, "size": [W, H], "used_bands": [b + 1 for b in use], "stretch": rngs, "reader": "tifffile"})
    return out, info


def _webp(im, path, quality, lossless=False):
    if im.mode not in ("RGB", "RGBA", "L"):
        im = im.convert("RGB")
    im.save(path, "WEBP", quality=int(quality), method=4, lossless=bool(lossless))


def is_plain(info):
    """Imagem "normal" de 8 bits com até 4 bandas (não precisa de composição multiespectral)."""
    return info.get("reader") != "tifffile" and info.get("mode") in ("RGB", "RGBA", "L", "LA", "P", "1", "CMYK", "YCbCr", "PA") and not info.get("stretch")


def build_tiles(im, base, tile, quality):
    """Pirâmide (do nível mais pequeno ao original) num só ficheiro <base>.pack; devolve a tabela de deslocamentos."""
    Image = _pil()
    W, H = im.size
    levels = []
    cur = im
    while True:
        levels.append(cur)
        if max(cur.size) <= tile:
            break
        cur = cur.reduce(2) if hasattr(cur, "reduce") else cur.resize((max(1, cur.size[0] // 2), max(1, cur.size[1] // 2)), Image.LANCZOS)
    levels.reverse()
    table, off = [], 0
    import io
    with open(base + ".pack", "wb") as f:
        for lv in levels:
            w, h = lv.size
            cols, rows = int(math.ceil(w / float(tile))), int(math.ceil(h / float(tile)))
            offs = []
            for r in range(rows):
                for c in range(cols):
                    b = io.BytesIO()
                    _webp(lv.crop((c * tile, r * tile, min(w, (c + 1) * tile), min(h, (r + 1) * tile))), b, quality)
                    d = b.getvalue()
                    f.write(d)
                    offs.append([off, len(d)])
                    off += len(d)
            table.append({"w": w, "h": h, "cols": cols, "rows": rows, "offsets": offs})
    return {"tile": tile, "width": W, "height": H, "format": "webp", "levels": table, "bytes": off}


def metadata(path, deep=True):
    m = dict(sniff(path))
    m["size"] = os.path.getsize(path)
    if not deep:
        return m
    try:
        Image = _pil()
    except MediaError:
        m["note"] = "só cabeçalho (sem Pillow)"
        return m
    try:
        with Image.open(path) as im:
            m.update({"format": (im.format or m.get("format") or "").lower() or None, "width": im.size[0], "height": im.size[1], "mode": im.mode,
                      "bands": len(im.getbands()), "frames": getattr(im, "n_frames", 1), "icc": bool(im.info.get("icc_profile"))})
            if im.info.get("dpi"):
                m["dpi"] = [round(float(x), 2) for x in im.info["dpi"]]
            ex = im.getexif()
            if ex:
                m["exif"] = _exif(ex)
    except Exception as e:   # TIFF multiespectral que o Pillow não abre: fica o cabeçalho
        ta = _tiff_array(path, 64) if m.get("format") == "tiff" else None
        if ta:
            m.update({"bands": ta[1], "dtype": ta[2], "width": ta[3][0], "height": ta[3][1]})
        else:
            m["note"] = "Pillow não abriu: %s" % str(e)[:200]
    return m


EXIF_TAGS = {271: "make", 272: "model", 274: "orientation", 305: "software", 306: "datetime", 315: "artist"}
EXIF_SUB = {33434: "exposure_time", 33437: "f_number", 34855: "iso", 36867: "datetime_original", 37386: "focal_length", 42036: "lens"}


def _num(v):
    try:
        return round(float(v), 6)
    except (TypeError, ValueError, ZeroDivisionError):
        return None


def _exif(ex):
    o = {}
    for t, k in EXIF_TAGS.items():
        if t in ex:
            o[k] = ex[t] if isinstance(ex[t], int) else str(ex[t])[:120]
    try:
        sub = ex.get_ifd(0x8769)
    except Exception:
        sub = {}
    for t, k in EXIF_SUB.items():
        if t in sub:
            v = sub[t]
            o[k] = v if isinstance(v, int) else (_num(v) if k != "datetime_original" and k != "lens" else str(v)[:120])
    try:
        g = ex.get_ifd(0x8825)
    except Exception:
        g = {}
    if g and 2 in g and 4 in g:
        def dms(v, ref):
            d = sum(_num(x) / (60 ** i) for i, x in enumerate(v[:3]) if _num(x) is not None)
            return round(-d if ref in ("S", "W") else d, 7)
        try:
            o["gps"] = {"lat": dms(g[2], g.get(1)), "lon": dms(g[4], g.get(3))}
            if 6 in g and _num(g[6]) is not None:
                o["gps"]["alt"] = _num(g[6])
        except Exception:
            pass
    return o


# ── execução ──
EXT = {"thumb": ".webp", "preview": ".webp", "webp": ".webp", "msi": ".webp", "meta": ".json", "tiles": ".pack", "mask": ".png"}
CTYPE = {".webp": "image/webp", ".json": "application/json", ".pack": "application/octet-stream", ".png": "image/png"}


def process(path, sha, items, out_dir, spec, doc=None, fetch=None):
    """Produz as variantes pedidas de uma imagem. Devolve as linhas do índice (uma por variante pedida)."""
    rel_dir = "%s/%s" % (sha[:2], sha)
    os.makedirs(os.path.join(out_dir, rel_dir), exist_ok=True)
    lines = []
    disp = {}   # imagens já carregadas por lado máximo (None = original)
    mp = spec.get("max_pixels")

    def get(target, bands=None, pct=(2.0, 98.0)):
        k = (target, tuple(bands or ()), tuple(pct))
        if k not in disp:
            big = [x for x in disp if x[1:] == k[1:] and (x[0] is None or (target and x[0] >= target))]
            if big:   # reduz a partir de uma já carregada (não volta a descodificar)
                Image = _pil()
                im = disp[big[0]][0].copy()
                if target:
                    im.thumbnail((target, target), Image.LANCZOS, reducing_gap=3.0)
                disp[k] = (im, disp[big[0]][1])
            else:
                disp[k] = load_display(path, target, bands, pct, mp)
        return disp[k]

    for it in sorted(items, key=lambda i: 0 if i["variant"] in ("webp", "tiles") else 1):   # o original primeiro (as reduções reutilizam-no)
        v, rc, P = it["variant"], it["recipe"], it.get("params") or {}
        rel = "%s/%s-%s%s" % (rel_dir, v, rc, EXT[v])
        dst = os.path.join(out_dir, rel)
        line = {"sha256": sha, "variant": v, "recipe": rc}
        try:
            info, wh = {}, (None, None)
            if v == "meta":
                info = metadata(path)
                with open(dst, "w", encoding="utf-8") as f:
                    json.dump(info, f, ensure_ascii=False, sort_keys=True, default=str)
                wh = (info.get("width"), info.get("height"))
            elif v in ("thumb", "preview"):
                im, inf = get(int(P.get("size", 256)))
                _webp(im, dst, P.get("quality", 80))
                wh, info = im.size, {k: inf[k] for k in ("mode", "bands", "stretch", "size") if k in inf}
            elif v == "webp":
                hd = sniff(path)
                if max(hd.get("width") or 0, hd.get("height") or 0) > WEBP_MAX:
                    raise Skip("WebP tem no máximo %d px por lado: usa os tiles" % WEBP_MAX)
                im, inf = get(None)
                if max(im.size) > WEBP_MAX:
                    raise Skip("WebP tem no máximo %d px por lado: usa os tiles" % WEBP_MAX)
                _webp(im, dst, P.get("quality", 90))
                wh = im.size
            elif v == "tiles":
                hd = sniff(path)
                side = max(hd.get("width") or 0, hd.get("height") or 0)
                if side and side <= int(P.get("min_side", 4096)):
                    raise Skip("imagem com %d px no lado maior: não precisa de tiles (mínimo %d)" % (side, int(P.get("min_side", 4096))))
                im, inf = get(None)
                if max(im.size) <= int(P.get("min_side", 4096)):
                    raise Skip("imagem pequena: não precisa de tiles")
                info = build_tiles(im, dst[:-len(".pack")], int(P.get("tile", 512)), P.get("quality", 85))
                wh = im.size
            elif v == "msi":
                im, inf = get(int(P.get("size", 1024)), P.get("bands"), tuple(P.get("stretch") or (2.0, 98.0)))
                if is_plain(inf) and not P.get("force"):
                    raise Skip("imagem de 8 bits com até 4 bandas: a pré-visualização normal já serve")
                _webp(im, dst, P.get("quality", 85))
                wh, info = im.size, {k: inf[k] for k in ("mode", "bands", "dtype", "used_bands", "stretch", "size", "reader") if k in inf}
            elif v == "mask":
                if not doc:
                    raise Skip("sem anotações rasterizáveis")
                w, h, bits, lab, info = rasterize(doc, fetch, P.get("palette"))
                if not info["pixels"]:
                    info["empty"] = True   # nada pintado: o mapa só tem fundo (≠ "sem objectos" — ver a cobertura)
                ow, oh = mask_outputs(lab, w, h, bits, info, dst[:-len(".png")], int(P.get("overlay_size", 1024)), P.get("palette"))
                ov = dst[:-len(".png")] + "-overlay.png"
                info["overlay"] = {"key": rel[:-len(".png")] + "-overlay.png", "sha": _sha(ov), "size": os.path.getsize(ov), "width": ow, "height": oh}
                info["dataset_id"] = P.get("dataset_id")
                wh = (w, h)
            else:
                raise MediaError("variante desconhecida: %s" % v)
            line.update({"status": "ready", "key": rel, "sha": _sha(dst), "size": os.path.getsize(dst), "ctype": CTYPE[EXT[v]],
                         "width": wh[0], "height": wh[1], "info": info})
        except Skip as e:
            line.update({"status": "skipped", "error": str(e)})
        except MemoryError:
            line.update({"status": "failed", "error": "memória insuficiente (reduz max_pixels ou usa um servidor com mais memória)"})
        except (MediaError, OSError, ValueError, KeyError, TypeError, IndexError) as e:
            line.update({"status": "failed", "error": str(e)[:300] or e.__class__.__name__})
        for p in (dst, dst[:-len(".png")] + "-overlay.png"):
            if line["status"] != "ready" and os.path.isfile(p):
                os.remove(p)   # nada a meio para enviar
        lines.append(line)
    disp.clear()
    return lines


class _Fetcher:
    def __init__(self, ctx):
        import pkagent_objstore as obj
        self.obj, self.cl, self.dir = obj, obj.Client(run_id=ctx.run_id), os.path.join(ctx.workdir, "masks")

    def __call__(self, ref, sha):
        b, k = self.obj.split_ref(ref)
        p = os.path.join(self.dir, sha)
        if not os.path.isfile(p):
            self.obj.download(self.cl, p, b, k, sha)
        with open(p, "rb") as f:
            return f.read()


def prepare(params, ctx, fetch=None):
    t0 = time.time()
    if len(ctx.inputs) < 2 or not ctx.outputs:
        raise MediaError("a tarefa precisa do manifesto, do pedido do PK e de uma saída")
    man_dir, req_dir, out_dir = ctx.inputs[0]["path"], ctx.inputs[1]["path"], ctx.outputs[0]["path"]
    os.makedirs(out_dir, exist_ok=True)
    with open(os.path.join(req_dir, "spec.json"), encoding="utf-8") as f:
        spec = json.load(f)
    if spec.get("format") != FORMAT:
        raise MediaError("pedido noutro formato (%s): actualiza o pacote pkmedia" % spec.get("format"))
    if params.get("max_pixels"):
        spec["max_pixels"] = int(params["max_pixels"]) * 1000000
    tasks = []
    with open(os.path.join(req_dir, "tasks.jsonl"), encoding="utf-8") as f:
        for line in f:
            if line.strip():
                tasks.append(json.loads(line))
    idx = os.path.join(out_dir, "index.jsonl")
    done = set()
    if os.path.isfile(idx):   # retoma: o que já está no índice não se refaz
        with open(idx, encoding="utf-8") as f:
            for line in f:
                try:
                    d = json.loads(line)
                    done.add((d["sha256"], d["variant"], d["recipe"]))
                except (ValueError, KeyError):
                    pass
    need_fetch = any(it["variant"] == "mask" for t in tasks for it in t["items"])
    if need_fetch and fetch is None:
        try:
            fetch = _Fetcher(ctx)
        except ImportError:
            fetch = None
    pil = None
    try:
        import PIL
        pil = PIL.__version__
    except ImportError:
        if any(it["variant"] not in ("meta", "mask") for t in tasks for it in t["items"]):
            ctx.log("aviso: Pillow em falta — só metadados e máscaras; o resto falha (instala a receita pillow)")
    tot = {"images": len(tasks), "ready": 0, "skipped": 0, "failed": 0, "bytes": 0, "resumed": len(done)}
    stopped = False
    with open(idx, "a", encoding="utf-8") as fi:
        for i, t in enumerate(tasks):
            if getattr(ctx, "stopping", False):
                stopped = True
                break
            sha = t["sha256"]
            items = [it for it in t["items"] if (sha, it["variant"], it["recipe"]) not in done]
            if not items:
                continue
            src = os.path.join(man_dir, "files", sha)
            if not os.path.isfile(src):
                lines = [{"sha256": sha, "variant": it["variant"], "recipe": it["recipe"], "status": "failed", "error": "original não transferido"} for it in items]
            else:
                lines = process(src, sha, items, out_dir, spec, t.get("doc"), fetch)
            for ln in lines:
                fi.write(json.dumps(ln, ensure_ascii=False, sort_keys=True) + "\n")
                tot[ln["status"]] += 1
                tot["bytes"] += ln.get("size") or 0
            fi.flush()
            ctx.progress(100.0 * (i + 1) / max(1, len(tasks)), "imagens: %d/%d (%d prontas, %d falhas)" % (i + 1, len(tasks), tot["ready"], tot["failed"]),
                         step=i + 1, total=len(tasks))
    tot.update({"seconds": round(time.time() - t0, 1), "pillow": pil, "stopped": stopped})
    ctx.log("pkmedia: %(images)d imagens · %(ready)d derivados prontos · %(skipped)d não aplicáveis · %(failed)d falhas · %(bytes)d bytes" % tot)
    return tot
