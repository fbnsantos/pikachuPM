# -*- coding: utf-8 -*-
"""Da instrução ao plano. Dois planeadores com o mesmo resultado ({"summary", "steps": [{id, tool, args, why}]}):
  rules  regras deterministas em português e inglês, sem nenhum modelo
  vlm    um VLM/LLM local escreve o plano em JSON (a pergunta corre como tarefa do Job Manager)
Nenhum deles tem autoridade: o PK valida tudo contra o catálogo de ferramentas e a ontologia, e uma pessoa aprova o plano."""
import json
import re
import unicodedata

FLOOR = 0.15          # limiar mínimo das caixas a que a revisão automática do plano desce
REF = re.compile(r"^\$(?:r(\d+)\.)?(s\d+)$")


class PlanError(Exception):
    pass


def norm(t):
    t = unicodedata.normalize("NFKD", str(t).lower())
    return re.sub(r"\s+", " ", "".join(c for c in t if not unicodedata.combining(c)).replace("_", " ")).strip()


def _word(w):   # palavra com plural simples: cacho(s), folha(s), flor(es), cão → caes não
    w = w[:-1] if len(w) > 3 and w.endswith("s") else w
    return re.escape(w) + r"(?:s|es)?"


def find_classes(text, classes):
    out = []
    for c in classes:
        for name in (c.get("name"), c.get("prompt")):
            words = re.findall(r"\w+", norm(name or ""))
            if words and re.search(r"\b" + r"\W+".join(_word(w) for w in words) + r"\b", text):
                out.append(c)
                break
    return out


INTENTS = {
    "segment": r"\bsegment|\bmascara|\bmask|\bcontorn|\boutline",
    "detect": r"\bdetec|\blocali[zs]|\bencontr|\bcaixas?\b|\bbox|\bfind\b|\blocate",
    "classify": r"\bclassific|\bclassify|\betiquet|\btag\b",
    "verify": r"\bverific|\bconfirm|\bverify|\bdouble.?check",
    "similar": r"\bsemelhant|\bparecid|\bsimilar",
    "unannotated": r"\b(por|sem|nao) anota|\bunannotated|\bunlabell?ed|\bwithout annotation",
    "no_review": r"\bsem revis|\bwithout review|\bno review",
    "all": r"\btod[ao]s as classes|\btudo\b|\ball classes|\beverything",
    "search": r"\bprocur|\bpesquis|\bmostr|\blista\b|\bencontr\w* (?:\w+ ){0,2}(?:imagens|fotos)|\bsearch|\bshow\b|\bfind (?:\w+ ){0,2}(?:images|photos)",
    "cluster": r"\bagrup|\bcluster|\bgroup",
    "train": r"\btrein(?:a|ar|e|em)\b|\b(?:lanc|comec|inici|faz)\w* (?:um |o )?treino\b|\btrain (?:a|an|the|new|model)\b|\bfine.?tun",
    "publish": r"\bpublica\b|\bpublicar|\bpublique|\bpublish",
    "info": r"\bquant[ao]s\b|\bresum|\bestatistic|\bdistribuic|\bhow many|\bstatistic",
    "previous": r"\b(?:ness|dess|est|ess|aquel|dest|nest)[ae]s (?:imagens|fotos|resultados)|\bmesmas imagens|\b(?:these|those|same) (?:images|photos|results)",
}
OPS = ("detect", "segment", "classify", "search", "similar", "cluster", "train", "publish", "info")   # o que se pode pedir (o resto são condições)
NEGATED = {"segment": r"segment", "verify": r"(?:verific|confirm|verify)", "classify": r"classif", "detect": r"detec"}


def interpret(info):
    """Instrução + correcções da pessoa → intenção (só leitura do texto; não decide permissões).
    Numa conversa, o que a mensagem não diz (classes, operação) vem das instruções anteriores: «agora segmenta-os»."""
    parts = [norm(t) for t in [info["instruction"]] + list(info.get("feedback") or [])]
    text = " . ".join(parts)
    it = {k: False for k in INTENTS}
    cl = []
    for t in parts:   # por ordem: a última correcção manda
        for k, p in INTENTS.items():
            if k in NEGATED and re.search(r"\b(?:sem|nao|without|no|don.?t)\s+(?:\w+\s+)?%s" % NEGATED[k], t):
                it[k] = False
            elif re.search(p, t):
                it[k] = True
        new = find_classes(t, info["classes"])
        only = [c for c in new if any(re.search(r"\b(?:so|apenas|somente|only)\s+(?:\w+\s+){0,2}?" + r"\W+".join(_word(x) for x in re.findall(r"\w+", norm(n))) + r"\b", t) for n in (c["name"], c.get("prompt")) if n)]
        cl = new if only else cl + [c for c in new if c not in cl]
    if it["search"] and it["detect"] and not re.search(r"\bdetec|\blocali[zs]|\bcaixas?\b|\bbox|\blocate", text):
        it["detect"] = False   # «encontra imagens …» é procurar, não anotar
    past = [interpret({"instruction": h.get("instruction") or "", "feedback": h.get("feedback"), "classes": info["classes"]}) for h in info.get("history") or []]
    if past and not any(it[k] for k in OPS):   # só uma correcção («afinal só folhas»): repete o que se pediu antes
        for k in OPS:
            it[k] = past[-1][k]
        it["verify"] = it["verify"] or past[-1]["verify"]
    marks = it["detect"] or it["segment"] or it["classify"]
    if it["cluster"]:
        it["similar"] = False   # «agrupa as parecidas» é agrupar
    if past and marks and not cl and re.search(r"\w-(?:os|as|los|las)\b", text):
        it["previous"] = True
    if not cl and not it["all"] and (marks or not any(it[k] for k in OPS)):
        for h in reversed(past):
            if h["classes"]:
                cl = [c for c in info["classes"] if c["id"] in h["classes"]]
                break
    if not cl and (it["all"] or len(info["classes"]) == 1):
        cl = info["classes"]
    it["classes"] = [c["id"] for c in cl]
    m = re.search(r"\b(?:ate|no maximo|maximo de|primeiras|up to|first|max)\s+(\d{1,5})\s+(?:imagens|fotos|images)", text)
    it["limit"] = int(m.group(1)) if m else None
    m = re.search(r"\bconf(?:ianca|idence)\D{0,20}?(\d{1,3}\s*%|\d(?:[.,]\d+)?)", text)
    v = m and (float(m.group(1).rstrip("% ")) / 100 if "%" in m.group(1) else float(m.group(1).replace(",", ".")))
    it["min_confidence"] = v if v and 0 < v <= 1 else None
    it["split"] = [s for s, p in (("train", r"\b(?:no|do|in|split)\s+(?:treino|train)"), ("val", r"\b(?:na|da|in|split)\s+(?:validacao|val)\b"), ("test", r"\b(?:no|do|in|split)\s+(?:teste|test)\b")) if re.search(p, text)]
    m = re.search(r"\b(?:so|apenas|only)\s+(?:as\s+|nas\s+|in\s+)?(?:imagens|fotos|images)\s+(?:com|onde|em que|que|with|where|showing)\s+([^,.;]{3,120})", text)
    it["filter"] = m.group(1).strip() if m else None
    m = re.search(r"\b(\d{1,3})\s+(?:grupos|clusters|groups)", text)
    it["groups"] = int(m.group(1)) if m and int(m.group(1)) > 0 else None
    m = re.search(r"\b(\d{1,4})\s+(?:epocas|epochs)", text)
    it["epochs"] = int(m.group(1)) if m and int(m.group(1)) > 0 else None
    return it


def _prompts(info, ids):
    out, seen = [], set()
    for c in info["classes"]:
        if c["id"] not in ids:
            continue
        t = re.sub(r"\s+", " ", (c.get("prompt") or c["name"]).replace("_", " ").replace(".", " ")).strip().lower()
        if t and t not in seen:
            seen.add(t)
            out.append({"text": t[:100], "class_id": c["id"]})
    return out


def rule_plan(info, it):
    T = {t["name"] for t in info["tools"]}
    ids = it["classes"]
    other = any(it.get(k) for k in ("search", "cluster", "train", "publish", "info"))
    region = it["detect"] or it["segment"] or not (it["classify"] or other)
    prev = it.get("previous") and "previous_images" in T
    if not ids and (region or it["classify"] or (it["similar"] and not prev)):
        raise PlanError("a instrução não refere nenhuma classe da ontologia (%s). Usa o nome de uma classe ou escreve «todas as classes»."
                        % ", ".join(c["name"] for c in info["classes"][:20]))
    steps, notes = [], []

    def add(tool, args, why):
        steps.append({"id": "s%d" % (len(steps) + 1), "tool": tool, "args": {k: v for k, v in args.items() if v not in (None, [], "")}, "why": why})
        return "$" + steps[-1]["id"]
    got = {}

    def index(what):
        if "ix" not in got:
            if not info.get("has_index") and "dino_index" not in T:
                raise PlanError("%s precisa de um índice ou de um modelo DINOv3" % what)
            got["ix"] = None if info.get("has_index") else add("dino_index", {}, "ainda não há índice de semelhança escolhido")
        return got["ix"]
    if it.get("info"):
        add("dataset_info", {}, "contar imagens e anotações")
    q = {"split": it["split"], "limit": it["limit"]}
    if it["unannotated"]:
        q["annotated"] = False
    img = None
    if not (region or it["classify"] or it.get("search") or it["similar"]):
        pass   # agrupar, publicar, treinar ou resumir não escolhem imagens
    elif it["similar"] and "similar_search" in T and "dataset_query" in T:
        ref = add("previous_images", {}, "as imagens do resultado anterior") if prev else add("dataset_query", {"classes": ids, "limit": 20}, "exemplos já anotados destas classes")
        ix = index("a pesquisa por semelhança")
        img = add("similar_search", {"images": ref, "index": ix, "k": min(200, it["limit"] or 100)}, "imagens parecidas com os exemplos (DINOv3)")
    else:
        if it["similar"]:
            notes.append("sem pesquisa por semelhança disponível")
        if not (region or it["classify"]) and ids:
            q["classes"] = ids   # só procurar: imagens que já têm anotações destas classes
        img = add("previous_images", {"limit": it["limit"]}, "as imagens do resultado anterior desta conversa") if prev else add("dataset_query", q, "imagens sem anotações" if it["unannotated"] else "imagens da versão")
    if img and it["filter"]:
        if "vlm_filter" in T:
            img = add("vlm_filter", {"images": img, "question": "A imagem mostra: %s?" % it["filter"]}, "só interessam estas imagens")
        else:
            raise PlanError("a instrução pede para escolher imagens pelo conteúdo («%s») e isso precisa de um VLM" % it["filter"])
    P, cand = _prompts(info, ids), []
    if it["classify"] or (region and not ({"detect", "segment"} & T) and "vlm_classify" in T):
        if "vlm_classify" not in T:
            raise PlanError("classificar imagens precisa de um VLM")
        cand.append(add("vlm_classify", {"images": img, "classes": ids}, "classes presentes em cada imagem"))
        region = region and bool({"detect", "segment"} & T)
    if region:
        if it["segment"] and "segment" not in T:
            raise PlanError("segmentar precisa de um modelo SAM 3")
        if "detect" in T:
            d = add("detect", {"images": img, "prompts": P[:32]}, "localizar por frases (Grounding DINO)")
            if it["verify"]:
                if "vlm_verify" not in T:
                    raise PlanError("a verificação pedida precisa de um VLM")
                d = add("vlm_verify", {"from": d}, "um segundo modelo confirma cada caixa")
            if it["segment"]:
                s = add("segment", {"from": d}, "máscaras a partir das caixas (SAM 3)")
                cand += [d, s] if it["detect"] and re.search(r"\bcaixas?\b|\bbox", norm(info["instruction"])) else [s]
            else:
                cand.append(d)
        elif "segment" in T:
            s = add("segment", {"images": img, "prompts": P[:16]}, "segmentar por frases (SAM 3)")
            if it["verify"]:
                if "vlm_verify" not in T:
                    raise PlanError("a verificação pedida precisa de um VLM")
                s = add("vlm_verify", {"from": s}, "um segundo modelo confirma cada máscara")
            cand.append(s)
        else:
            raise PlanError("nenhum modelo disponível para localizar objectos")
    if cand:
        p = add("propose", {"from": cand, "min_confidence": it["min_confidence"]}, "gravar como propostas por validar")
    if cand and "request_review" in T and not it["no_review"]:
        add("request_review", {"from": p}, "as propostas só contam depois de uma pessoa as rever")
    if it.get("cluster"):
        ix = index("agrupar imagens")
        if "cluster" not in T:
            raise PlanError("agrupar imagens não está disponível nesta execução")
        add("cluster", {"index": ix, "k": it.get("groups")}, "juntar as imagens parecidas (DINOv3)")
    if it.get("publish"):
        if "publish_dataset" not in T:
            raise PlanError("não tens permissão para publicar versões deste dataset (ou a ferramenta está desligada)")
        add("publish_dataset", {}, "congelar esta versão do dataset (não se pode desfazer)")
    if it.get("train"):
        if "train" not in T:
            raise PlanError("treinar precisa de um pacote de treino instalado num dos teus servidores e escolhido nas definições da conversa")
        add("train", {"epochs": it.get("epochs")}, "treinar com o conjunto de treino e medir na validação; o teste fica de fora")
    if not steps:
        raise PlanError("não percebi o que fazer: diz, por exemplo, detectar, segmentar, classificar, procurar, agrupar ou treinar")
    names = [c["name"] for c in info["classes"] if c["id"] in ids] if cand or it.get("search") or it["similar"] else []
    return {"summary": "%s%s.%s" % (" → ".join(s["tool"] for s in steps), ": " + ", ".join(names) if names else "", " Nota: %s." % "; ".join(notes) if notes else ""), "steps": steps}


def refs(step):
    v = [step["args"].get(k) for k in ("images", "from", "index")]
    return [r for x in v for r in (x if isinstance(x, list) else [x]) if isinstance(r, str) and REF.match(r)]


def empty(res):
    """O resultado de um passo não tem nada com que continuar?"""
    for k in ("candidates", "saved", "groups", "images"):
        if k in (res or {}):
            return not res[k]
    return False


def revise(info, plan, rev, obs):
    """Crítica determinista: uma detecção sem candidatas repete-se com limiares mais baixos, reaproveitando os passos anteriores. None = nada a rever."""
    for i, s in enumerate(plan["steps"]):
        o = obs.get(s["id"]) or {}
        key = {"detect": "box_threshold", "segment": "threshold"}.get(s["tool"])
        if not key or o.get("status") != "done" or not empty(o.get("result")) or not (o["result"] or {}).get("images"):
            continue
        cur = s["args"].get(key, 0.35 if s["tool"] == "detect" else 0.5)
        if cur <= FLOOR + 1e-9:
            return None
        new = round(max(FLOOR, cur - 0.12), 2)
        steps, ids = [], {}

        def ref(r):
            m = REF.match(r)
            return r if m.group(1) else ("$" + ids[m.group(2)] if m.group(2) in ids else "$r%d.%s" % (rev, m.group(2)))
        for t in plan["steps"][i:]:
            a = {k: (ref(v) if isinstance(v, str) and REF.match(v) else [ref(x) for x in v] if k == "from" and isinstance(v, list) else v) for k, v in t["args"].items()}
            ids[t["id"]] = "s%d" % (len(steps) + 1)
            steps.append({"id": ids[t["id"]], "tool": t["tool"], "args": a, "why": t.get("why", "")})
        steps[0]["args"][key] = new
        if s["tool"] == "detect":
            steps[0]["args"]["text_threshold"] = round(max(FLOOR, min(new, s["args"].get("text_threshold", 0.25) - 0.05)), 2)
        steps[0]["why"] = "sem candidatas com limiar %.2f: repetir com %.2f" % (cur, new)
        return {"summary": "Rever: %s sem candidatas; limiar %.2f → %.2f." % (s["tool"], cur, new), "steps": steps}
    return None


def report(hist, saved, images):
    """Uma frase para a pessoa com o que saiu da execução."""
    out = []
    last = {x["tool"]: x.get("result") or {} for x in hist if x["status"] == "done"}
    if "propose" in last:
        out.append("%d propostas por validar em %d imagens." % (saved, images))
    if "cluster" in last:
        out.append("%d grupos de imagens parecidas." % (last["cluster"].get("groups") or 0))
    if "publish_dataset" in last:
        out.append("Versão %s publicada." % last["publish_dataset"].get("number"))
    if "train" in last:
        out.append("Treino lançado: acompanha-o nesta conversa ou em Jobs.")
    if "dataset_info" in last:
        r = last["dataset_info"]
        out.append("%s imagens, %s com anotações." % (r.get("images"), r.get("annotated_images")))
    if not out:
        n = next((x["result"]["images"] for x in reversed(hist) if x["status"] == "done" and "images" in (x.get("result") or {})), None)
        out.append("%d imagens encontradas." % n if n is not None else "Sem resultados.")
    return " ".join(out)


# ── planeador por modelo ──
def vlm_prompt(info, history, errors=None):
    tools = [{"name": t["name"], "does": t["description"], "returns": t["out"], "args": t["args"]} for t in info["tools"]]
    j = lambda x: json.dumps(x, ensure_ascii=False, separators=(",", ":"))
    p = ["You plan image-annotation work. Reply with ONE JSON object and nothing else.",
         "Plan format: {\"summary\": str, \"steps\": [{\"id\": \"s1\", \"tool\": str, \"args\": {}, \"why\": str}]}. At most 12 steps, ids s1, s2, ... in order.",
         "A step uses the result of an earlier step with \"$s1\" (this plan) or \"$r1.s2\" (step s2 of previous plan 1). Use only the tools and arguments listed. "
         "Argument types: ref = one reference, refs = list of references, classes = list of class ids, prompts = [{\"text\": short English noun phrase, \"class_id\": id}].",
         "Annotations are only saved by propose. When the user asks to annotate, end with propose and then request_review when they are available. Searching, grouping or counting needs no propose. "
         "Use publish_dataset or train only if the user explicitly asks for it. Do not invent classes.",
         "TOOLS: " + j(tools), "CLASSES: " + j(info["classes"]), "SIMILARITY INDEX CONFIGURED: " + ("yes" if info.get("has_index") else "no"), "LIMITS: " + j(info["limits"]),
         "INSTRUCTION FROM THE USER: " + j(info["instruction"])]
    if info.get("history"):
        p.append("EARLIER MESSAGES OF THIS CONVERSATION (oldest first; previous_images returns the images of the last one): " + j([{k: h.get(k) for k in ("instruction", "status", "summary")} for h in info["history"]])[-6000:])
    if info.get("feedback"):
        p.append("CORRECTIONS FROM THE USER TO EARLIER PLANS: " + j(info["feedback"]))
    if history:
        p.append("ALREADY EXECUTED (plan, step, tool, status, result): " + j(history)[-8000:])
        p.append("If the work is finished or cannot improve, reply {\"finish\": true, \"summary\": str}. Otherwise reply with a new plan containing only the remaining steps.")
    if errors:
        p.append("YOUR PREVIOUS PLAN WAS REFUSED: " + j(errors)[:3000])
    return "\n\n".join(p)


def parse_json(text):
    """Primeiro objecto JSON completo do texto (os modelos juntam por vezes prosa ou ```json)."""
    dec = json.JSONDecoder()
    for m in re.finditer(r"\{", text or ""):
        try:
            v, _ = dec.raw_decode(text[m.start():])
        except ValueError:
            continue
        if isinstance(v, dict) and ("steps" in v or "finish" in v):
            return v
    raise PlanError("o modelo não devolveu um plano em JSON")
