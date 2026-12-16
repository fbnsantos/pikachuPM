# -*- coding: utf-8 -*-
"""Pacote de exemplo imgtools: lê só os cabeçalhos das imagens (biblioteca padrão, sem dependências de IA)."""
import os
import struct

EXT = {".png", ".jpg", ".jpeg", ".gif", ".bmp", ".webp"}


def image_size(path):
    """(formato, largura, altura) ou (formato, None, None) se não for possível ler."""
    with open(path, "rb") as f:
        h = f.read(32)
        if h[:8] == b"\x89PNG\r\n\x1a\n" and h[12:16] == b"IHDR":
            w, ht = struct.unpack(">II", h[16:24])
            return "png", w, ht
        if h[:6] in (b"GIF87a", b"GIF89a"):
            w, ht = struct.unpack("<HH", h[6:10])
            return "gif", w, ht
        if h[:2] == b"BM" and len(h) >= 26:
            w, ht = struct.unpack("<ii", h[18:26])
            return "bmp", w, abs(ht)
        if h[:4] == b"RIFF" and h[8:12] == b"WEBP":
            if h[12:16] == b"VP8X":
                return "webp", 1 + int.from_bytes(h[24:27], "little"), 1 + int.from_bytes(f.read(3), "little")
            return "webp", None, None
        if h[:2] == b"\xff\xd8":
            f.seek(2)
            while True:
                b = f.read(1)
                while b and b != b"\xff":
                    b = f.read(1)
                while b == b"\xff":
                    b = f.read(1)
                if not b:
                    break
                m = b[0]
                if m in (0xD8, 0x01) or 0xD0 <= m <= 0xD7:
                    continue
                seg = f.read(2)
                if len(seg) < 2:
                    break
                ln = struct.unpack(">H", seg)[0]
                if m in (0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF):
                    d = f.read(5)
                    ht, w = struct.unpack(">HH", d[1:5])
                    return "jpeg", w, ht
                f.seek(ln - 2, 1)
            return "jpeg", None, None
    return None, None, None


def image_stats(params, ctx):
    """params: {"path": pasta, "recursive": true, "limit": 100000}"""
    root = params.get("path") or ctx.data_dir
    if not os.path.isdir(root):
        raise ValueError("pasta não encontrada: %s" % root)
    files = []
    for d, _dirs, names in os.walk(root):
        files += [os.path.join(d, n) for n in names if os.path.splitext(n)[1].lower() in EXT]
        if not params.get("recursive", True):
            break
    files = files[: int(params.get("limit", 100000))]
    ctx.log("%d imagens em %s" % (len(files), root))
    formats, sizes, bad = {}, [], 0
    for i, p in enumerate(files):
        try:
            fmt, w, h = image_size(p)
        except OSError:
            fmt, w, h = None, None, None
        if not fmt:
            bad += 1
            continue
        formats[fmt] = formats.get(fmt, 0) + 1
        if w and h:
            sizes.append((w, h))
        ctx.progress(100.0 * (i + 1) / max(1, len(files)), "%d/%d" % (i + 1, len(files)))
    res = {"path": root, "images": len(files), "unreadable": bad, "formats": formats}
    if sizes:
        ws, hs = [s[0] for s in sizes], [s[1] for s in sizes]
        res.update(width={"min": min(ws), "max": max(ws), "avg": round(sum(ws) / len(ws), 1)},
                   height={"min": min(hs), "max": max(hs), "avg": round(sum(hs) / len(hs), 1)})
    ctx.log("concluído: %s" % res)
    return res
