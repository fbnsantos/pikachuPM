#!/usr/bin/env python3
"""pk_annotation — validador do formato interno de anotação do AI Image ("pk-aiimage-annotation", schema 1.0).

Só biblioteca padrão (Python 3.8+). Para plugins/agentes que produzem propostas automáticas ou convertem formatos:
validam localmente antes de enviar ao PK (api/aiimage.php?action=an_put), que volta a validar com
api/aiimage_annotation_format.php. Os dois validadores dão os mesmos erros (caminho + código) e a mesma forma
canónica para os casos de tests/aiimage/fixtures/annotations (tests/aiimage/test_annotation_compat.py).

Especificação: AIIMAGE_ANNOTATION_FORMAT.md. Uso:
    python3 pk_annotation.py validate doc.json [--input] [--classes ontologia.json]
    import pk_annotation; r = pk_annotation.validate_doc(doc)  # {"ok", "errors", "warnings", "doc"}
"""
import json
import math
import re
import sys

FORMAT = "pk-aiimage-annotation"
SCHEMA = "1.0"
MAJOR, MINOR = 1, 0
TYPES = ["classification", "bbox", "obbox", "polygon", "mask", "semantic", "keypoints", "attributes", "relation", "count"]
GEOM = {"classification": None, "bbox": "bbox", "obbox": "obbox", "polygon": "polygons", "mask": "mask", "semantic": "mask",
        "keypoints": "keypoints", "attributes": None, "relation": "relation", "count": "count"}
CLASS_REQUIRED = {"classification", "bbox", "obbox", "polygon", "mask", "keypoints", "count"}
ORIGINS = ["human", "model", "import"]
STATUS = ["pending", "validated", "rejected"]
CATEGORIES = ["human", "proposal", "corrected", "rejected", "validated"]
MASK_BUCKETS = ["ai-datasets", "ai-derived"]
MAX_ANNS, MAX_POINTS, MAX_KEYPOINTS, RLE_INLINE, MAX_DIM, EPS = 10000, 100000, 500, 20000, 1000000, 1e-6
DOC_KEYS = ["format", "schema_version", "image", "annotations", "ext"]
IMG_KEYS = ["sha256", "width", "height", "name"]
KEYS = ["id", "revision", "image", "type", "class", "origin", "status", "author", "model", "confidence", "derived_from", "review", "created_at",
        "bbox", "obbox", "polygons", "mask", "labels", "keypoints", "relation", "count", "region", "attributes", "track_id", "ext"]

_ID = re.compile(r"[A-Za-z0-9][A-Za-z0-9._:\-]{0,63}")
_SHA = re.compile(r"[0-9a-f]{64}")
_TIME = re.compile(r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z")
_VER = re.compile(r"(\d{1,3})\.(\d{1,3})")
_CTRL = re.compile(r"[\x00-\x1f\x7f]")
_ATTR = re.compile(r"[A-Za-z_][A-Za-z0-9_.\-]{0,63}")
_PRED = re.compile(r"[a-z][a-z0-9_]{0,63}")
_LABEL = re.compile(r"0|[1-9]\d{0,4}")
_REF = re.compile(r"(%s)/[^\x00-\x1f\\]{1,900}" % "|".join(MASK_BUCKETS))
_REF_BAD = re.compile(r"(^|/)\.\.?(/|$)|//")


# Em PHP um objecto e uma lista JSON vazios são o mesmo ([]): aqui também, para os dois validadores concordarem.
def is_obj(v):
    return isinstance(v, dict) or v == []


def is_list(v):
    return isinstance(v, list) or v == {}


def is_num(v):
    return isinstance(v, (int, float)) and not isinstance(v, bool) and math.isfinite(v)


def is_int(v):
    return isinstance(v, int) and not isinstance(v, bool)


def id_ok(v):
    return isinstance(v, str) and _ID.fullmatch(v) is not None


def sha_ok(v):
    return isinstance(v, str) and _SHA.fullmatch(v) is not None


def time_ok(v):
    return isinstance(v, str) and _TIME.fullmatch(v) is not None


def text_ok(v, mx):
    return isinstance(v, str) and v != "" and len(v) <= mx and not _CTRL.search(v)


def _items(v):
    return v.items() if isinstance(v, dict) else []


def _seq(v):
    return v if isinstance(v, list) else []


def order(o, keys):
    out = {k: o[k] for k in keys if k in o}
    for k in sorted(k for k in o if k not in out):
        out[k] = o[k]
    return out


def parse_version(v):
    m = _VER.fullmatch(v) if isinstance(v, str) else None
    return (int(m.group(1)), int(m.group(2))) if m else None


def category(a):
    if a.get("status") == "validated":
        return "validated"
    if a.get("status") == "rejected":
        return "rejected"
    if a.get("derived_from"):
        return "corrected"
    return "proposal" if a.get("origin") == "model" else "human"


def doc_json(doc):
    """JSON canónico (bytes estáveis) — igual ao do PK para documentos com números simples."""
    return json.dumps(doc, ensure_ascii=False, separators=(",", ":"))


def validate_doc(doc, classes=None, mode="stored", known_ids=(), require_meta=True):
    """classes: {id: nome} da ontologia ou None. mode "input": aceita máscaras PNG em base64 e RLE grandes (o PK grava-as no MinIO)."""
    E, W = [], []

    def err(p, c, m):
        E.append({"path": p, "code": c, "msg": m})

    def fail():
        return {"ok": False, "errors": E, "warnings": W, "doc": None}

    if not is_obj(doc):
        err("", "type", "o documento tem de ser um objecto JSON")
        return fail()
    doc = doc if isinstance(doc, dict) else {}
    if doc.get("format") != FORMAT:
        err("format", "format", 'format tem de ser "%s"' % FORMAT)
        return fail()
    ver = parse_version(doc.get("schema_version"))
    if not ver:
        err("schema_version", "version", 'schema_version em falta ou inválida (ex.: "1.0")')
        return fail()
    if ver[0] != MAJOR:
        err("schema_version", "version_major", "versão %d.%d incompatível: este leitor só lê %d.x" % (ver[0], ver[1], MAJOR))
        return fail()
    newer = ver[1] > MINOR

    def unknown(o, known, path):
        for k in o:
            if k in known:
                continue
            p = k if path == "" else "%s.%s" % (path, k)
            if newer:
                W.append({"path": p, "code": "unknown_field", "msg": "campo desconhecido (schema mais recente): preservado"})
            else:
                err(p, "unknown_field", 'campo desconhecido no schema 1.0 (extensões vão em "ext")')

    unknown(doc, DOC_KEYS, "")
    if "ext" in doc and not is_obj(doc["ext"]):
        err("ext", "type", "ext tem de ser um objecto")
    img = doc.get("image")
    n0 = len(E)   # erros na imagem impedem validar as coordenadas (os outros não)
    if not is_obj(img):
        err("image", "required", "image {sha256, width, height} em falta")
        return fail()
    img = img if isinstance(img, dict) else {}
    unknown(img, IMG_KEYS, "image")
    if not sha_ok(img.get("sha256")):
        err("image.sha256", "sha256", "SHA-256 do ficheiro original (64 hexadecimais minúsculos)")
    for k in ("width", "height"):
        v = img.get(k)
        if not is_int(v) or v < 1 or v > MAX_DIM:
            err("image." + k, "dimension", "%s em píxeis da imagem original (inteiro 1–%d)" % (k, MAX_DIM))
    if "name" in img and not text_ok(img["name"], 512):
        err("image.name", "text", "nome com 1–512 caracteres")
    if len(E) > n0:
        return fail()
    anns = doc.get("annotations")
    if not is_list(anns):
        err("annotations", "required", "annotations tem de ser uma lista")
        return fail()
    anns = anns if isinstance(anns, list) else []
    if len(anns) > MAX_ANNS:
        err("annotations", "limit", "no máximo %d anotações por imagem" % MAX_ANNS)
        return fail()
    ids = {}
    for i, a in enumerate(anns):
        if isinstance(a, dict) and id_ok(a.get("id")):
            if a["id"] in ids:
                err("annotations[%d].id" % i, "duplicate", "id repetido no documento")
            ids[a["id"]] = a.get("type")
    known = dict(ids)
    for k in known_ids:
        known.setdefault(str(k), "known")
    out = []
    opt = {"classes": classes, "mode": mode, "require_meta": require_meta}
    for i, a in enumerate(anns):
        n = _validate_ann(a, img, opt, "annotations[%d]" % i, err, unknown, known)
        if n is not None:
            out.append(n)
    if E:
        return fail()
    d = {"format": FORMAT, "schema_version": "%d.%d" % ver, "image": order(img, IMG_KEYS), "annotations": out}
    for k, v in doc.items():
        if k not in ("format", "schema_version", "image", "annotations"):
            d[k] = v
    return {"ok": True, "errors": [], "warnings": W, "doc": order(d, DOC_KEYS)}


def _validate_ann(a, img, opt, P, err, unknown, known):
    st = {"bad": False}

    def E(p, c, m):
        st["bad"] = True
        err(P if p == "" else "%s.%s" % (P, p), c, m)

    if not is_obj(a):
        E("", "type", "cada anotação é um objecto")
        return None
    a = a if isinstance(a, dict) else {}
    typ = a.get("type")
    if not isinstance(typ, str) or typ not in GEOM:
        E("type", "enum", "type: " + ", ".join(TYPES))
        return None
    geom = GEOM[typ]
    allowed = ["id", "revision", "image", "type", "class", "origin", "status", "author", "model", "confidence", "derived_from", "review",
               "created_at", "attributes", "track_id", "ext"]
    if geom:
        allowed.append(geom)
    if typ == "semantic":
        allowed.append("labels")
    if typ in ("mask", "keypoints"):
        allowed.append("bbox")
    if typ == "count":
        allowed.append("region")
    unknown(a, allowed, P)
    meta = opt.get("require_meta", True)
    iw, ih = img["width"], img["height"]

    if not id_ok(a.get("id")):
        E("id", "id", "id: 1–64 caracteres [A-Za-z0-9._:-], a começar por letra ou dígito")
    if "revision" in a or meta:
        r = a.get("revision")
        if not is_int(r) or r < 1:
            E("revision", "revision", "revision: inteiro ≥ 1")
    if a.get("image") != img["sha256"]:
        E("image", "image", "image tem de ser o SHA-256 da imagem do documento")
    if a.get("class") is not None:
        c = a["class"]
        if not is_obj(c) or not is_int(c.get("id") if isinstance(c, dict) else None) or c["id"] < 0:
            E("class", "class", "class: {id (inteiro ≥ 0 da ontologia), name}")
        else:
            unknown(c, ["id", "name"], P + ".class")
            if "name" in c and not text_ok(c["name"], 100):
                E("class.name", "text", "nome da classe com 1–100 caracteres")
            cls = opt.get("classes")
            if isinstance(cls, dict):
                if c["id"] not in cls:
                    E("class.id", "ontology", "classe %d não existe na ontologia do dataset" % c["id"])
                elif isinstance(c.get("name"), str) and c["name"].lower() != cls[c["id"]].lower():
                    E("class.name", "ontology", 'a classe %d chama-se "%s" na ontologia' % (c["id"], cls[c["id"]]))
        if typ == "semantic":
            E("class", "forbidden", "semantic não tem classe: as classes estão em labels")
    elif typ in CLASS_REQUIRED:
        E("class", "required", "class é obrigatória em " + typ)
    origin = a.get("origin")
    if not isinstance(origin, str) or origin not in ORIGINS:
        E("origin", "enum", "origin: " + ", ".join(ORIGINS))
    status = a.get("status")
    if not isinstance(status, str) or status not in STATUS:
        E("status", "enum", "status: " + ", ".join(STATUS))

    def person(v, p):
        if not is_obj(v) or not isinstance(v, dict) or ("id" not in v and "name" not in v):
            E(p, "person", p + ": {id, name}")
            return
        unknown(v, ["id", "name"], "%s.%s" % (P, p))
        if v.get("id") is not None and (not is_int(v["id"]) or v["id"] < 1):
            E(p + ".id", "person", "id do utilizador do PK (inteiro ≥ 1) ou null")
        if "name" in v and not text_ok(v["name"], 100):
            E(p + ".name", "text", "nome com 1–100 caracteres")

    if a.get("author") is not None:
        person(a["author"], "author")
    elif origin == "human":
        E("author", "required", "uma anotação humana tem autor")

    def model_ok(m, p):
        if not isinstance(m, dict) or not text_ok(m.get("name"), 200) or not text_ok(m.get("version"), 100):
            E(p, "model", p + ": {name, version} (e opcional ref, run_id)")
            return
        unknown(m, ["name", "version", "ref", "run_id"], "%s.%s" % (P, p))
        if "ref" in m and not text_ok(m["ref"], 900):
            E(p + ".ref", "text", "ref do modelo (ex.: s3:ai-models/…)")
        if "run_id" in m and not text_ok(m["run_id"], 100):
            E(p + ".run_id", "text", "run_id da execução")

    if a.get("model") is not None:
        model_ok(a["model"], "model")
        if origin == "human":
            E("model", "forbidden", "uma anotação humana não tem modelo (uma correcção de proposta guarda-o em derived_from)")
    elif origin == "model":
        E("model", "required", "uma proposta automática indica o modelo {name, version}")
    if a.get("confidence") is not None:
        cf = a["confidence"]
        if not is_num(cf) or cf < 0 or cf > 1:
            E("confidence", "range", "confidence entre 0 e 1 (ou null)")
        elif origin == "human":
            E("confidence", "forbidden", "confidence só em propostas automáticas ou importadas")
    if a.get("derived_from") is not None:
        d = a["derived_from"]
        if not isinstance(d, dict) or not is_int(d.get("revision")) or d["revision"] < 1 or d.get("origin") not in ORIGINS:
            E("derived_from", "derived", "derived_from: {revision, origin, model?, confidence?} da revisão corrigida")
        else:
            unknown(d, ["revision", "origin", "model", "confidence"], P + ".derived_from")
            if d.get("model") is not None:
                model_ok(d["model"], "derived_from.model")
            if d.get("confidence") is not None and (not is_num(d["confidence"]) or d["confidence"] < 0 or d["confidence"] > 1):
                E("derived_from.confidence", "range", "confidence entre 0 e 1")
            if is_int(a.get("revision")) and d["revision"] >= a["revision"]:
                E("derived_from.revision", "derived", "derived_from aponta para uma revisão anterior")
    if a.get("review") is not None:
        r = a["review"]
        if not isinstance(r, dict) or "by" not in r:
            E("review", "review", "review: {by: {id, name}, at, note?}")
        else:
            unknown(r, ["by", "at", "note"], P + ".review")
            person(r["by"], "review.by")
            if not time_ok(r.get("at")):
                E("review.at", "time", "data UTC ISO 8601 (AAAA-MM-DDTHH:MM:SSZ)")
            if "note" in r and not text_ok(r["note"], 1000):
                E("review.note", "text", "nota com 1–1000 caracteres")
        if status == "pending":
            E("review", "forbidden", "uma anotação por rever não tem review")
    elif status in ("validated", "rejected"):
        E("review", "required", "validada/rejeitada: review {by, at} obrigatório")
    if "created_at" in a or meta:
        if not time_ok(a.get("created_at")):
            E("created_at", "time", "created_at: data UTC ISO 8601 (AAAA-MM-DDTHH:MM:SSZ)")
    if "track_id" in a and not id_ok(a["track_id"]):
        E("track_id", "id", "track_id: identificador do objecto ao longo do vídeo/sequência")
    if "ext" in a and not is_obj(a["ext"]):
        E("ext", "type", "ext tem de ser um objecto")
    if "attributes" in a:
        _check_attrs(a["attributes"], E)
    elif typ == "attributes":
        E("attributes", "required", "type attributes precisa de attributes")
    if typ == "attributes" and "attributes" in a and is_obj(a["attributes"]) and not a["attributes"]:
        E("attributes", "required", "type attributes precisa de pelo menos um atributo")

    def inside(x, y):
        return x >= -EPS and y >= -EPS and x <= iw + EPS and y <= ih + EPS

    def bbox_ok(b, p):
        if not isinstance(b, dict) or not all(is_num(b.get(k)) for k in ("x", "y", "w", "h")):
            E(p, "geometry", p + ": {x, y, w, h} em píxeis")
            return
        unknown(b, ["x", "y", "w", "h"], "%s.%s" % (P, p))
        if b["w"] <= 0 or b["h"] <= 0:
            E(p, "empty", "largura e altura > 0")
        elif not inside(b["x"], b["y"]) or not inside(b["x"] + b["w"], b["y"] + b["h"]):
            E(p, "bounds", "fora da imagem (as coordenadas são da imagem original)")

    def pt_ok(pt):
        return isinstance(pt, list) and len(pt) == 2 and is_num(pt[0]) and is_num(pt[1])

    def polys_ok(ps, p):
        if not is_list(ps) or not ps:
            E(p, "geometry", p + ": lista de {outer: [[x, y], …], holes: [[[x, y], …]]}")
            return
        total = 0
        for k, poly in enumerate(_seq(ps)):
            if not isinstance(poly, dict) or "outer" not in poly:
                E("%s[%d]" % (p, k), "geometry", "polígono: {outer, holes?}")
                continue
            unknown(poly, ["outer", "holes"], "%s.%s[%d]" % (P, p, k))
            rings = [("outer", poly["outer"])]
            if "holes" in poly:
                if not is_list(poly["holes"]):
                    E("%s[%d].holes" % (p, k), "geometry", "holes: lista de anéis")
                    continue
                rings += [("holes[%d]" % h, r) for h, r in enumerate(_seq(poly["holes"]))]
            for rn, ring in rings:
                rp = "%s[%d].%s" % (p, k, rn)
                if not is_list(ring) or len(ring) < 3:
                    E(rp, "ring", "anel com pelo menos 3 pontos [x, y]")
                    continue
                total += len(ring)
                area, ok = 0.0, True
                for j, pt in enumerate(ring):
                    if not pt_ok(pt):
                        E("%s[%d]" % (rp, j), "point", "ponto [x, y]")
                        ok = False
                        break
                    if not inside(pt[0], pt[1]):
                        E("%s[%d]" % (rp, j), "bounds", "ponto fora da imagem")
                        ok = False
                        break
                    q = ring[(j + 1) % len(ring)]
                    if pt_ok(q):
                        area += pt[0] * q[1] - q[0] * pt[1]
                if ok and abs(area) / 2 <= EPS:
                    E(rp, "empty", "anel com área nula")
        if total > MAX_POINTS:
            E(p, "limit", "no máximo %d pontos" % MAX_POINTS)

    if typ == "bbox":
        bbox_ok(a.get("bbox"), "bbox")
    elif typ == "obbox":
        b = a.get("obbox")
        if not isinstance(b, dict) or not all(is_num(b.get(k)) for k in ("cx", "cy", "w", "h", "angle")):
            E("obbox", "geometry", "obbox: {cx, cy, w, h, angle} (ângulo em graus, sentido horário, ]-180, 180])")
        else:
            unknown(b, ["cx", "cy", "w", "h", "angle"], P + ".obbox")
            if b["w"] <= 0 or b["h"] <= 0:
                E("obbox", "empty", "largura e altura > 0")
            elif not inside(b["cx"], b["cy"]):
                E("obbox", "bounds", "o centro tem de estar dentro da imagem")
            if b["angle"] <= -180 or b["angle"] > 180:
                E("obbox.angle", "range", "ângulo em ]-180, 180] graus")
    elif typ == "polygon":
        polys_ok(a.get("polygons"), "polygons")
    elif typ in ("mask", "semantic"):
        _check_mask(a.get("mask"), typ, img, opt.get("mode") == "input", E, unknown, P)
        if typ == "mask" and "bbox" in a:
            bbox_ok(a["bbox"], "bbox")
        if typ == "semantic":
            lab = a.get("labels")
            if isinstance(lab, list):   # como em PHP: {"0": …, "1": …} e [ … ] são o mesmo
                lab = {str(i): x for i, x in enumerate(lab)}
            if not isinstance(lab, dict) or not lab:
                E("labels", "required", 'labels: {"<valor do píxel>": id da classe | null (fundo/ignorar)}')
            else:
                cls = opt.get("classes")
                for val, cid in lab.items():
                    if _LABEL.fullmatch(val) is None or int(val) > 65535:
                        E("labels." + val, "label", "chave = valor do píxel (0–65535)")
                    elif cid is not None and (not is_int(cid) or cid < 0):
                        E("labels." + val, "label", "id da classe (inteiro ≥ 0) ou null")
                    elif cid is not None and isinstance(cls, dict) and cid not in cls:
                        E("labels." + val, "ontology", "classe %d não existe na ontologia do dataset" % cid)
    elif typ == "keypoints":
        k = a.get("keypoints")
        if not is_list(k) or not k or len(k) > MAX_KEYPOINTS:
            E("keypoints", "geometry", "keypoints: lista (1–%d) de {name, x, y, v}" % MAX_KEYPOINTS)
        else:
            names = set()
            for j, pt in enumerate(_seq(k)):
                pp = "keypoints[%d]" % j
                if not isinstance(pt, dict) or not text_ok(pt.get("name"), 64) or not is_int(pt.get("v")) or pt["v"] not in (0, 1, 2):
                    E(pp, "point", "{name, x, y, v} com v = 0 (não marcado), 1 (oculto) ou 2 (visível)")
                    continue
                unknown(pt, ["name", "x", "y", "v"], "%s.%s" % (P, pp))
                if pt["name"] in names:
                    E(pp + ".name", "duplicate", "nome do ponto repetido")
                names.add(pt["name"])
                if pt["v"] == 0:
                    if pt.get("x") is not None or pt.get("y") is not None:
                        E(pp, "point", "ponto não marcado (v = 0): x e y null")
                    continue
                if not is_num(pt.get("x")) or not is_num(pt.get("y")):
                    E(pp, "point", "x e y em píxeis")
                elif not inside(pt["x"], pt["y"]):
                    E(pp, "bounds", "ponto fora da imagem")
        if "bbox" in a:
            bbox_ok(a["bbox"], "bbox")
    elif typ == "relation":
        r = a.get("relation")
        if (not isinstance(r, dict) or not id_ok(r.get("subject")) or not id_ok(r.get("object")) or not isinstance(r.get("predicate"), str)
                or _PRED.fullmatch(r["predicate"]) is None):
            E("relation", "geometry", "relation: {subject, object (ids de anotações da mesma imagem), predicate (ex.: part_of, on_top_of)}")
        else:
            unknown(r, ["subject", "object", "predicate"], P + ".relation")
            if r["subject"] == r["object"]:
                E("relation", "self", "uma anotação não se relaciona consigo própria")
            for s in ("subject", "object"):
                if r[s] not in known:
                    E("relation." + s, "reference", "não há anotação %s nesta imagem" % r[s])
                elif known[r[s]] == "relation":
                    E("relation." + s, "reference", "uma relação liga objectos, não outras relações")
    elif typ == "count":
        if not is_int(a.get("count")) or a["count"] < 0:
            E("count", "count", "count: inteiro ≥ 0")
        if "region" in a:
            rg = a["region"]
            if not isinstance(rg, dict) or len(rg) != 1 or not ("bbox" in rg or "polygons" in rg):
                E("region", "geometry", "region: {bbox} ou {polygons} (sem region = imagem inteira)")
            elif "bbox" in rg:
                bbox_ok(rg["bbox"], "region.bbox")
            else:
                polys_ok(rg["polygons"], "region.polygons")
    if st["bad"]:
        return None
    return canonical(a)


def _check_attrs(v, E):
    if not is_obj(v):
        E("attributes", "attributes", "attributes: objecto {nome: valor}")
        return
    if len(v) > 100:
        E("attributes", "limit", "no máximo 100 atributos")
        return

    def scalar(x):
        return isinstance(x, bool) or is_num(x) or (isinstance(x, str) and len(x) <= 500)
    for k, x in _items(v):
        if _ATTR.fullmatch(k) is None:
            E("attributes." + k, "attribute", "nome do atributo: [A-Za-z_][A-Za-z0-9_.-]{0,63}")
            continue
        if scalar(x):
            continue
        if is_list(x) and len(x) <= 100 and all(scalar(y) for y in _seq(x)):
            continue
        E("attributes." + k, "attribute", "valor: texto (≤ 500), número, booleano ou lista (≤ 100) destes")


def _check_mask(m, typ, img, inp, E, unknown, P):
    iw, ih = img["width"], img["height"]
    if not isinstance(m, dict) or m.get("encoding") not in ("rle", "png"):
        E("mask", "mask", "mask: {encoding: rle|png, size: [altura, largura], counts | ref + sha256}")
        return
    enc = m["encoding"]
    unknown(m, ["encoding", "size", "counts", "ref", "sha256", "bytes", "data"], P + ".mask")
    sz = m.get("size")
    if not isinstance(sz, list) or len(sz) != 2 or not is_int(sz[0]) or not is_int(sz[1]) or sz[0] != ih or sz[1] != iw:
        E("mask.size", "size", "size [altura, largura] = [%d, %d] (a máscara está no referencial da imagem original)" % (ih, iw))
    if typ == "semantic" and enc != "png":
        E("mask.encoding", "encoding", "semantic usa um PNG com o valor de cada píxel (ver labels)")
    has_ref, has_counts, has_data = "ref" in m, "counts" in m, "data" in m
    if has_data and not inp:
        E("mask.data", "forbidden", "data (PNG em base64) só na entrada: o PK grava-o no MinIO e substitui por ref")
        return
    if has_data:
        if enc != "png" or has_ref or has_counts or not isinstance(m["data"], str) or m["data"] == "":
            E("mask.data", "mask", "data: PNG em base64 (sem ref/counts)")
        return
    if has_ref:
        if has_counts:
            E("mask", "mask", "ref ou counts, não os dois")
        ref = m["ref"]
        if not isinstance(ref, str) or _REF.fullmatch(ref) is None or _REF_BAD.search(ref):
            E("mask.ref", "ref", 'ref: "ai-datasets/<chave>" ou "ai-derived/<chave>" no MinIO')
        if not sha_ok(m.get("sha256")):
            E("mask.sha256", "sha256", "sha256 do ficheiro da máscara")
        if "bytes" in m and (not is_int(m["bytes"]) or m["bytes"] < 1):
            E("mask.bytes", "size", "bytes: tamanho do ficheiro")
        return
    if enc != "rle" or not has_counts:
        E("mask", "mask", "PNG só por referência (ref + sha256) ou, na entrada, data" if enc == "png" else "RLE: counts ou ref")
        return
    if "sha256" in m or "bytes" in m:
        E("mask", "mask", "sha256/bytes só com ref")
    c = m["counts"]
    if not is_list(c) or not c:
        E("mask.counts", "rle", "counts: lista de comprimentos alternados (fundo, objecto, …) por linhas")
        return
    if len(c) > RLE_INLINE and not inp:
        E("mask.counts", "limit", "RLE com mais de %d números vai para o MinIO (ref)" % RLE_INLINE)
        return
    total = 0
    for j, n in enumerate(c):
        if not is_int(n) or n < 0 or (n == 0 and j > 0):
            E("mask.counts[%d]" % j, "rle", "comprimentos inteiros > 0 (só o primeiro pode ser 0)")
            return
        total += n
    if total != iw * ih:
        E("mask.counts", "rle", "a soma de counts (%d) tem de ser altura × largura (%d)" % (total, iw * ih))


def canonical(a):
    a = dict(a)
    if isinstance(a.get("author"), dict):
        a["author"] = order(a["author"], ["id", "name"])
    if isinstance(a.get("class"), dict):
        a["class"] = order(a["class"], ["id", "name"])
    if isinstance(a.get("model"), dict):
        a["model"] = order(a["model"], ["name", "version", "ref", "run_id"])
    if isinstance(a.get("derived_from"), dict):
        d = order(a["derived_from"], ["revision", "origin", "model", "confidence"])
        if isinstance(d.get("model"), dict):
            d["model"] = order(d["model"], ["name", "version", "ref", "run_id"])
        a["derived_from"] = d
    if isinstance(a.get("review"), dict):
        r = order(a["review"], ["by", "at", "note"])
        r["by"] = order(r["by"], ["id", "name"])
        a["review"] = r
    if isinstance(a.get("bbox"), dict):
        a["bbox"] = order(a["bbox"], ["x", "y", "w", "h"])
    if isinstance(a.get("obbox"), dict):
        a["obbox"] = order(a["obbox"], ["cx", "cy", "w", "h", "angle"])
    if isinstance(a.get("polygons"), list):
        a["polygons"] = [order(p, ["outer", "holes"]) for p in a["polygons"]]
    if isinstance(a.get("mask"), dict):
        a["mask"] = order(a["mask"], ["encoding", "size", "counts", "ref", "sha256", "bytes", "data"])
    if isinstance(a.get("labels"), dict):
        a["labels"] = {k: a["labels"][k] for k in sorted(a["labels"], key=int)}
    if isinstance(a.get("keypoints"), list):
        a["keypoints"] = [order(p, ["name", "x", "y", "v"]) for p in a["keypoints"]]
    if isinstance(a.get("relation"), dict):
        a["relation"] = order(a["relation"], ["subject", "object", "predicate"])
    rg = a.get("region")
    if isinstance(rg, dict):
        rg = dict(rg)
        if isinstance(rg.get("bbox"), dict):
            rg["bbox"] = order(rg["bbox"], ["x", "y", "w", "h"])
        if isinstance(rg.get("polygons"), list):
            rg["polygons"] = [order(p, ["outer", "holes"]) for p in rg["polygons"]]
        a["region"] = rg
    if isinstance(a.get("attributes"), dict):
        a["attributes"] = {k: a["attributes"][k] for k in sorted(a["attributes"])}
    return order(a, KEYS)


def main(argv):
    if len(argv) < 2 or argv[0] != "validate":
        print(__doc__)
        return 2
    with open(argv[1], encoding="utf-8") as f:
        doc = json.load(f)
    classes = None
    if "--classes" in argv:
        with open(argv[argv.index("--classes") + 1], encoding="utf-8") as f:
            o = json.load(f)
        classes = {int(c["id"]): c["name"] for c in (o.get("classes", o) if isinstance(o, dict) else o)}
    inp = "--input" in argv
    r = validate_doc(doc, classes=classes, mode="input" if inp else "stored", require_meta=not inp)
    print(json.dumps(r, ensure_ascii=False, indent=1))
    return 0 if r["ok"] else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
