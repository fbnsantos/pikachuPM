#!/usr/bin/env python3
"""Compatibilidade do formato de anotação (pk-aiimage-annotation 1.x) entre o validador do PK (PHP) e o dos agentes/plugins (Python).

  • os casos partilhados (fixtures/annotations/cases.json) dão os erros/avisos esperados (caminho + código) nos dois;
  • a forma canónica é a mesma nos dois (e, para o documento de referência, os mesmos bytes que estão congelados em
    golden-1.0.canonical.json — mudar estes bytes é mudar o formato: exige schema_version nova);
  • um documento 1.1 (de um produtor mais recente) é lido por um leitor 1.0 com avisos e os campos desconhecidos
    preservam-se; 2.0 é recusado; a forma canónica é idempotente.
Uso: python3 tests/aiimage/test_annotation_compat.py   (precisa de php no PATH)
"""
import copy
import json
import os
import subprocess
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
FX = os.path.join(ROOT, "tests", "aiimage", "fixtures", "annotations")
sys.path.insert(0, os.path.join(ROOT, "assets", "aiimage"))
import pk_annotation as pa  # noqa: E402

FAILS = []


def ok(c, msg):
    print(("OK   " if c else "FAIL ") + msg)
    if not c:
        FAILS.append(msg)


def rd(n):
    with open(os.path.join(FX, n), encoding="utf-8") as f:
        return json.load(f)


def pairs(lst):
    return sorted([e["path"], e["code"]] for e in lst)


php = json.loads(subprocess.run(["php", os.path.join(ROOT, "tests", "aiimage", "annotation_cli.php")], capture_output=True, check=True).stdout)
cases = rd("cases.json")["cases"]
ont = {c["id"]: c["name"] for c in rd("ontology.json")["classes"]}
ok(len(php["cases"]) == len(cases) == len({c["name"] for c in cases}) and len(cases) >= 80, "%d casos partilhados, nomes únicos" % len(cases))
diff_php, diff_py, diff_canon = [], [], []
for c, p in zip(cases, php["cases"]):
    e, o = c["expect"], c["options"]
    cl = {int(k): v for k, v in o["classes"].items()} if o.get("classes") else None
    r = pa.validate_doc(c["document"], classes=cl, mode=o.get("mode", "stored"), known_ids=o.get("known_ids", []), require_meta=o.get("require_meta", True))
    if p["ok"] != e["ok"] or sorted(p["errors"]) != e["errors"] or sorted(p["warnings"]) != e["warnings"]:
        diff_php.append("%s: %s" % (c["name"], p["errors"]))
    if r["ok"] != e["ok"] or pairs(r["errors"]) != e["errors"] or pairs(r["warnings"]) != e["warnings"]:
        diff_py.append("%s: %s" % (c["name"], pairs(r["errors"])))
    if r["ok"] and p["ok"] and json.loads(p["doc"]) != r["doc"]:
        diff_canon.append(c["name"])
ok(not diff_php, "PHP: erros e avisos esperados em todos os casos %s" % diff_php[:3])
ok(not diff_py, "Python: erros e avisos esperados em todos os casos %s" % diff_py[:3])
ok(not diff_canon, "forma canónica igual nos dois validadores %s" % diff_canon[:3])
ok(sum(1 for c in cases if c["expect"]["ok"]) >= 12 and sum(1 for c in cases if not c["expect"]["ok"]) >= 60, "casos válidos e inválidos (todos os tipos e regras)")

# documento de referência (os 10 tipos, as 5 categorias, máscaras por RLE e por referência ao MinIO)
golden = rd("golden-1.0.json")
r = pa.validate_doc(golden, classes=ont)
with open(os.path.join(FX, "golden-1.0.canonical.json"), encoding="utf-8") as f:
    frozen = f.read().rstrip("\n")
ok(r["ok"] and php["golden"]["ok"], "referência 1.0 válida nos dois")
ok(php["golden"]["json"] == frozen, "PHP: bytes canónicos iguais aos congelados em golden-1.0.canonical.json")
ok(pa.doc_json(r["doc"]) == frozen, "Python: os mesmos bytes canónicos")
ok({a["type"] for a in r["doc"]["annotations"]} == set(pa.TYPES), "a referência tem os 10 tipos")
ok({pa.category(a) for a in r["doc"]["annotations"]} == set(pa.CATEGORIES), "…e as 5 categorias (humana, proposta, corrigida, rejeitada, validada)")
ok(list(r["doc"]["annotations"][1]) == [k for k in pa.KEYS if k in r["doc"]["annotations"][1]] and list(r["doc"]["annotations"][6]["labels"]) == ["0", "1", "2"],
   "ordem canónica dos campos e das etiquetas")
again = pa.validate_doc(json.loads(frozen), classes=ont)
ok(again["ok"] and pa.doc_json(again["doc"]) == frozen, "forma canónica idempotente")
coords = [a.get("bbox") or a.get("obbox") for a in golden["annotations"] if a["type"] in ("bbox", "obbox")]
ok([a.get("bbox") or a.get("obbox") for a in r["doc"]["annotations"] if a["type"] in ("bbox", "obbox")] == coords, "coordenadas intactas (referencial da imagem original)")

# versões do schema
fut = php["future"]
ok(fut["ok"] and sorted(fut["warnings"]) == sorted([["provenance", "unknown_field"], ["annotations[1].quality", "unknown_field"], ["annotations[1].bbox.rotation_hint", "unknown_field"]]),
   "1.1 lido por um leitor 1.0: aceite com avisos (PHP)")
rf = pa.validate_doc(rd("future-1.1.json"), classes=ont)
ok(rf["ok"] and pairs(rf["warnings"]) == sorted(fut["warnings"]), "…e com os mesmos avisos (Python)")
fd = json.loads(fut["json"])
ok(fd["schema_version"] == "1.1" and fd["provenance"] == {"tool": "pk-studio 2"} and fd["annotations"][1]["quality"] == 0.9 and fd["annotations"][1]["bbox"]["rotation_hint"] == 0
   and fd == rf["doc"], "campos desconhecidos de 1.1 preservados (o PK grava-os sem os perder)")
g2 = copy.deepcopy(golden)
g2["schema_version"] = "2.0"
ok(pairs(pa.validate_doc(g2)["errors"]) == [["schema_version", "version_major"]], "2.0 recusado (outra versão principal)")
big = {"format": pa.FORMAT, "schema_version": "1.0", "image": {"sha256": "a" * 64, "width": 100, "height": 50},
       "annotations": [{"id": "m", "revision": 1, "image": "a" * 64, "type": "mask", "class": {"id": 1}, "origin": "human", "author": {"id": 1}, "status": "pending",
                        "created_at": "2026-12-17T10:00:00Z", "mask": {"encoding": "rle", "size": [50, 100], "counts": [1] * (pa.RLE_INLINE + 1)}}]}
ok(pairs(pa.validate_doc(big)["errors"]) == [["annotations[0].mask.counts", "limit"]] and pa.validate_doc(big, mode="input", require_meta=False)["errors"][0]["code"] == "rle",
   "RLE acima de %d números: só na entrada (o PK grava-o no MinIO)" % pa.RLE_INLINE)

# JSON Schema (documentação para ferramentas externas) coerente com os validadores
with open(os.path.join(ROOT, "assets", "aiimage", "schemas", "annotation-1.0.schema.json"), encoding="utf-8") as f:
    js = json.load(f)
defs = js["$defs"]
ok(js["properties"]["format"]["const"] == pa.FORMAT and sorted(defs["annotation"]["properties"]["type"]["enum"]) == sorted(pa.TYPES)
   and defs["annotation"]["properties"]["origin"]["enum"] == pa.ORIGINS and defs["annotation"]["properties"]["status"]["enum"] == pa.STATUS
   and set(defs["annotation"]["properties"]) == set(pa.KEYS), "JSON Schema: tipos, origens, estados e campos iguais aos dos validadores")
try:
    import jsonschema  # opcional
    jsonschema.validate(golden, js)
    jsonschema.validate(json.loads(frozen), js)
    ok(True, "JSON Schema valida a referência (jsonschema instalado)")
except ImportError:
    print("--   jsonschema não instalado: validação do JSON Schema saltada")

# linha de comandos
p = subprocess.run([sys.executable, "-I", os.path.join(ROOT, "assets", "aiimage", "pk_annotation.py"), "validate", os.path.join(FX, "golden-1.0.json"),
                    "--classes", os.path.join(FX, "ontology.json")], capture_output=True, text=True)
ok(p.returncode == 0 and json.loads(p.stdout)["ok"], "pk_annotation.py validate (linha de comandos)")

print("\n%d falha(s)" % len(FAILS))
sys.exit(1 if FAILS else 0)
