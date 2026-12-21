# -*- coding: utf-8 -*-
"""Interface Python comum dos modelos do PK (Model Runtime). Só biblioteca padrão: o agente base não leva
dependências de IA — o código que importa torch/onnx/etc. vive no ambiente do modelo (venv ou Docker) e no pacote
assinado que traz o adaptador.

Um adaptador é uma classe que herda de ModelPlugin e que o manifesto do modelo indica em  entry:
{"package": "pkdemo_models", "module": "adapters", "class": "TextStats"}:

    from pkmodel import ModelPlugin

    class Detector(ModelPlugin):
        def load(self, ctx):                          # uma vez, ao carregar (aqui se pesa o modelo na GPU)
            import torch
            self.net = torch.load(ctx.weight("yolov8n.pt"), map_location=ctx.device)
        def predict(self, task, inputs, ctx):         # por pedido; `inputs` já validado contra io[task].input
            img = inputs["image"]["path"]             # imagens chegam como {"path": …, "sha256": …}
            return {"boxes": [...]}                   # validado contra io[task].output
        def unload(self):                             # libertar memória (a seguir o processo termina)
            del self.net
        def memory(self):                             # opcional: {"vram_mb": …, "ram_mb": …} reais
            return {"vram_mb": torch.cuda.memory_reserved() // 2**20}

ctx (ModelContext): model_id, version, model_dir, device ("cuda:0"/"cpu"), gpu_ids, params (parâmetros de
carregamento validados), tasks, weight(nome) → caminho do ficheiro de pesos verificado, log(msg), stopping.

Esquemas de entrada/saída (subconjunto de JSON Schema, validado igual no PK, no agente e aqui):
    {"type": "object", "required": ["image"], "properties": {
        "image": {"type": "image"},                                 # {"sha256": …} do ai-raw ou {"path": …}
        "conf": {"type": "number", "min": 0, "max": 1, "default": 0.25},
        "classes": {"type": "array", "items": {"type": "string"}, "max_items": 100},
        "mode": {"type": "enum", "values": ["fast", "accurate"]},
        "name": {"type": "string", "max_len": 200}, "n": {"type": "integer"}, "ok": {"type": "boolean"},
        "extra": {"type": "object", "properties": {…}}}}
"""
import re

SCHEMA_TYPES = ("object", "string", "number", "integer", "boolean", "array", "enum", "image", "any")
TASKS = ("detect", "classify", "segment", "embed", "caption", "ocr", "keypoints", "depth", "track", "text", "other",
         "detect_batch", "segment_batch", "session")   # igual a AI_MR_TASKS (api/aiimage_models.php)
_NAME = re.compile(r"^[A-Za-z_][A-Za-z0-9_]{0,39}$")
SHA = re.compile(r"^[0-9a-f]{64}$")
MAX_DEPTH = 6


class SchemaError(ValueError):
    pass


def norm_schema(s, path="$", depth=0):
    """Valida o esquema (manifesto) e devolve a forma normalizada; levanta SchemaError."""
    if depth > MAX_DEPTH:
        raise SchemaError("%s: esquema demasiado fundo" % path)
    if not isinstance(s, dict):
        raise SchemaError("%s: esquema tem de ser um objecto" % path)
    t = s.get("type", "any")
    if t not in SCHEMA_TYPES:
        raise SchemaError("%s: tipo %r desconhecido" % (path, t))
    o = {"type": t}
    if s.get("description"):
        o["description"] = str(s["description"])[:200]
    if "default" in s:
        o["default"] = s["default"]
    for k in ("min", "max"):
        if s.get(k) is not None:
            if isinstance(s[k], bool) or not isinstance(s[k], (int, float)):
                raise SchemaError("%s: %s tem de ser numérico" % (path, k))
            o[k] = s[k]
    if t == "string":
        o["max_len"] = int(s.get("max_len") or 10000)
        if s.get("pattern"):
            re.compile(s["pattern"])
            o["pattern"] = str(s["pattern"])
    if t == "enum":
        v = s.get("values")
        if not isinstance(v, list) or not v or len(v) > 200 or not all(isinstance(x, (str, int)) and not isinstance(x, bool) for x in v):
            raise SchemaError("%s: enum precisa de values (texto ou inteiros)" % path)
        o["values"] = v
    if t == "array":
        o["max_items"] = int(s.get("max_items") or 1000)
        if s.get("items") is not None:
            o["items"] = norm_schema(s["items"], path + "[]", depth + 1)
    if t == "object":
        props = s.get("properties") or {}
        if not isinstance(props, dict) or len(props) > 60:
            raise SchemaError("%s: properties inválido (máx. 60)" % path)
        o["properties"] = {}
        for k, v in props.items():
            if not _NAME.match(str(k)):
                raise SchemaError("%s: nome de campo inválido %r" % (path, k))
            o["properties"][k] = norm_schema(v, "%s.%s" % (path, k), depth + 1)
        req = s.get("required") or []
        if not isinstance(req, list) or any(r not in o["properties"] for r in req):
            raise SchemaError("%s: required refere campos inexistentes" % path)
        o["required"] = list(req)
        o["additional"] = bool(s.get("additional"))
    return o


def validate(schema, value, path="$"):
    """Valida `value` contra um esquema normalizado. Devolve (valor_com_defaults, [erros])."""
    errs = []
    t = schema["type"]
    if t == "any":
        return value, errs
    if t == "object":
        if not isinstance(value, dict):
            return value, ["%s: tem de ser um objecto" % path]
        out = {}
        props = schema.get("properties", {})
        for k in schema.get("required", []):
            if k not in value and "default" not in props[k]:
                errs.append("%s.%s: obrigatório" % (path, k))
        for k, v in value.items():
            if k not in props:
                if schema.get("additional"):
                    out[k] = v
                else:
                    errs.append("%s.%s: campo não declarado" % (path, k))
                continue
            out[k], e = validate(props[k], v, "%s.%s" % (path, k))
            errs += e
        for k, p in props.items():
            if k not in value and "default" in p:
                out[k] = p["default"]
        return out, errs
    if t == "string":
        if not isinstance(value, str) or len(value) > schema.get("max_len", 10000):
            return value, ["%s: texto inválido ou demasiado longo" % path]
        if schema.get("pattern") and not re.search(schema["pattern"], value):
            errs.append("%s: não cumpre o padrão" % path)
        return value, errs
    if t in ("number", "integer"):
        if isinstance(value, bool) or not isinstance(value, (int, float)) or (t == "integer" and isinstance(value, float) and value != int(value)):
            return value, ["%s: tem de ser %s" % (path, "um inteiro" if t == "integer" else "um número")]
        if value != value or value in (float("inf"), float("-inf")):
            return value, ["%s: valor não finito" % path]
        if "min" in schema and value < schema["min"]:
            errs.append("%s: mínimo %s" % (path, schema["min"]))
        if "max" in schema and value > schema["max"]:
            errs.append("%s: máximo %s" % (path, schema["max"]))
        return (int(value) if t == "integer" else value), errs
    if t == "boolean":
        return value, ([] if isinstance(value, bool) else ["%s: tem de ser verdadeiro/falso" % path])
    if t == "enum":
        return value, ([] if value in schema["values"] else ["%s: valor fora de %s" % (path, schema["values"])])
    if t == "array":
        if not isinstance(value, list) or len(value) > schema.get("max_items", 1000):
            return value, ["%s: lista inválida ou demasiado longa" % path]
        if "items" not in schema:
            return value, errs
        out = []
        for i, v in enumerate(value):
            x, e = validate(schema["items"], v, "%s[%d]" % (path, i))
            out.append(x)
            errs += e
        return out, errs
    if t == "image":
        if not isinstance(value, dict):
            return value, ["%s: imagem tem de ser {\"sha256\": …} ou {\"path\": …}" % path]
        sha, p = value.get("sha256"), value.get("path")
        if sha is not None and not (isinstance(sha, str) and SHA.match(sha)):
            errs.append("%s.sha256 inválido" % path)
        if p is not None and (not isinstance(p, str) or not p or len(p) > 400):
            errs.append("%s.path inválido" % path)
        if sha is None and p is None:
            errs.append("%s: indica sha256 ou path" % path)
        return value, errs
    return value, errs


class ModelContext:
    def __init__(self, spec, log, weights, device, gpu_ids, params):
        self.model_id = spec.get("model_id")
        self.version = spec.get("version")
        self.model_dir = spec.get("model_dir")
        self.workdir = spec.get("workdir")
        self.tasks = spec.get("tasks") or []
        self.params = params
        self.device = device
        self.gpu_ids = gpu_ids
        self._weights = weights
        self._log = log
        self.stopping = False

    def weight(self, name):
        if name not in self._weights:
            raise KeyError("o modelo não declara os pesos %r (declarados: %s)" % (name, ", ".join(sorted(self._weights))))
        return self._weights[name]

    def log(self, msg):
        self._log(msg)


class ModelPlugin:
    """Classe base dos adaptadores. Só `predict` é obrigatório."""
    def load(self, ctx):
        pass

    def predict(self, task, inputs, ctx):
        raise NotImplementedError

    def unload(self):
        pass

    def memory(self):
        return None

    def healthcheck(self):
        return True


def selftest():
    s = norm_schema({"type": "object", "required": ["image"], "properties": {
        "image": {"type": "image"}, "conf": {"type": "number", "min": 0, "max": 1, "default": 0.25},
        "mode": {"type": "enum", "values": ["a", "b"]}, "tags": {"type": "array", "items": {"type": "string"}, "max_items": 2}}})
    v, e = validate(s, {"image": {"sha256": "a" * 64}})
    assert not e and v["conf"] == 0.25, (v, e)
    for bad in ({}, {"image": {"sha256": "x"}}, {"image": {"path": "a"}, "conf": 2}, {"image": {"path": "a"}, "mode": "c"},
                {"image": {"path": "a"}, "tags": ["a", "b", "c"]}, {"image": {"path": "a"}, "zzz": 1}, {"image": {"path": "a"}, "conf": True}):
        assert validate(s, bad)[1], bad
    for bad in ({"type": "code"}, {"type": "enum"}, {"type": "object", "required": ["x"]}, {"type": "object", "properties": {"1x": {}}}):
        try:
            norm_schema(bad)
            raise AssertionError("aceitou %r" % bad)
        except SchemaError:
            pass
