# Formato interno de anotação do AI Image — `pk-aiimage-annotation` 1.0

Formato único para todas as anotações do PK: o que as pessoas desenham, o que os modelos propõem e o que se importa de outras ferramentas. Converte-se de e para COCO, YOLO, VOC, CVAT e semelhantes nos importadores e exportadores; internamente só existe este formato.

| | |
|---|---|
| Validador do PK (PHP) | `api/aiimage_annotation_format.php` (`ai_an_validate_doc`) |
| Validador para agentes e plugins (Python, só biblioteca padrão) | `assets/aiimage/pk_annotation.py` (`validate_doc`, e na linha de comandos `python3 pk_annotation.py validate doc.json`) |
| JSON Schema (para ferramentas externas) | `assets/aiimage/schemas/annotation-1.0.schema.json` |
| Gravação, revisões e API | `api/aiimage_annotations.php` (acções `an_*` de `api/aiimage.php`) |
| Casos de compatibilidade | `tests/aiimage/fixtures/annotations/` (lidos pelos dois validadores) |

Os dois validadores têm de dar **os mesmos erros** (caminho e código) e **a mesma forma canónica** para os casos partilhados. O teste `tests/aiimage/test_annotation_compat.py` verifica isto. O JSON Schema não exprime todas as regras (limites da imagem, soma do RLE, referências entre anotações, ontologia): o que conta são os validadores.

## 1. Documento

Um documento JSON tem todas as anotações de **uma imagem original**:

```json
{
  "format": "pk-aiimage-annotation",
  "schema_version": "1.0",
  "image": {"sha256": "<64 hex>", "width": 4000, "height": 3000, "name": "2025-vindima/quinta-a/IMG_1.jpg"},
  "annotations": [ … ],
  "ext": { … }
}
```

| Campo | Obrigatório | Descrição |
|---|---|---|
| `format` | sim | sempre `"pk-aiimage-annotation"` |
| `schema_version` | sim | `"<principal>.<secundária>"`; ver §6 |
| `image.sha256` | sim | SHA-256 do ficheiro original no `ai-raw` (`sha256/<aa>/<bb>/<sha256>`) |
| `image.width`, `image.height` | sim | dimensões da imagem **original**, em píxeis (inteiros, 1–1 000 000) |
| `image.name` | não | nome original (informativo) |
| `annotations` | sim | lista (até 10 000) |
| `ext` | não | extensões livres de quem produz; preservam-se sempre |

### Referencial das coordenadas

Todas as coordenadas estão em píxeis da **imagem original**: nem redimensionada, nem recortada, nem rodada pela orientação EXIF.

- A origem fica no canto superior esquerdo, com x para a direita e y para baixo.
- As coordenadas são contínuas: o píxel (i, j) ocupa [i, i+1) × [j, j+1).
- Um ponto está dentro da imagem quando 0 ≤ x ≤ largura e 0 ≤ y ≤ altura.
- Uma caixa que vai até à margem tem `x + w = largura`.

Quem mostra ou treina em escala reduzida converte à entrada e à saída. O PK guarda sempre no referencial original. As dimensões ficam fixas na primeira anotação de cada imagem (`aiimg_an_images`): um documento com outras dimensões é recusado.

## 2. Anotação: campos comuns

| Campo | Obrigatório | Descrição |
|---|---|---|
| `id` | sim | identificador estável (`[A-Za-z0-9][A-Za-z0-9._:-]{0,63}`), único no dataset; o mesmo em todas as revisões |
| `revision` | sim (o PK preenche na entrada) | inteiro ≥ 1; cada alteração cria uma revisão nova |
| `image` | sim | SHA-256 da imagem do documento |
| `type` | sim | ver §3 |
| `class` | depende do tipo | `{id, name?}`; `id` é o id da classe na **ontologia do dataset**; `name`, se vier, tem de coincidir (sem distinguir maiúsculas) |
| `origin` | sim | `human` · `model` (proposta automática) · `import` (de outra ferramenta ou formato) |
| `status` | sim (por omissão `pending`) | estado de validação: `pending` (por rever) · `validated` · `rejected` |
| `author` | sim nas humanas | `{id, name}`; `id` é o utilizador do PK, ou `null` quando é externo (importações) |
| `model` | sim nas propostas | `{name, version, ref?, run_id?}`: modelo, versão, ficheiro (`s3:ai-models/…`) e execução |
| `confidence` | não | 0–1 ou `null`; só em `model`/`import` |
| `derived_from` | não (o PK escreve-o) | numa revisão humana que corrigiu uma proposta: `{revision, origin, model?, confidence?}` da revisão corrigida |
| `review` | sim se `validated`/`rejected`; proibido se `pending` | `{by: {id, name}, at, note?}` |
| `created_at` | sim (o PK preenche) | quando a revisão foi criada (UTC, `AAAA-MM-DDTHH:MM:SSZ`) |
| `attributes` | não (obrigatório no tipo `attributes`) | `{nome: valor}`; valor = texto (≤ 500), número, booleano ou lista (≤ 100) destes; nomes `[A-Za-z_][A-Za-z0-9_.-]{0,63}`; até 100 |
| `track_id` | não | o mesmo objecto ao longo de um vídeo ou sequência |
| `ext` | não | extensões livres |

### Categorias: humana, proposta, corrigida, rejeitada, validada

A categoria **não se grava**. Deriva de `origin`, `status` e `derived_from` (`ai_an_category`, `pk_annotation.category`), pela primeira regra que se aplica:

| Categoria | Regra |
|---|---|
| `validated` (validada) | `status = validated` |
| `rejected` (rejeitada) | `status = rejected` |
| `corrected` (corrigida) | tem `derived_from`: uma pessoa alterou uma proposta automática ou importada |
| `proposal` (proposta automática) | `origin = model` (por rever) |
| `human` (humana) | os restantes casos: `origin = human`, ou importada sem correcção |

Uma proposta validada sem alterações mantém `origin = model`, o modelo e a confiança. Assim fica registado que foi o modelo que a fez e que uma pessoa a confirmou (`review.by`).

## 3. Tipos e geometria

| `type` | Classe | Campos | Regras |
|---|---|---|---|
| `classification` | obrigatória | — | etiqueta da imagem inteira |
| `bbox` | obrigatória | `bbox: {x, y, w, h}` | `w, h > 0`; dentro da imagem |
| `obbox` | obrigatória | `obbox: {cx, cy, w, h, angle}` | centro dentro da imagem (os cantos podem sair); `angle` em graus, sentido horário (y para baixo), em ]-180, 180] |
| `polygon` | obrigatória | `polygons: [{outer: [[x, y], …], holes?: [[[x, y], …], …]}, …]` | vários polígonos (multi-polígono) com buracos; cada anel tem ≥ 3 pontos, área > 0 e pontos dentro da imagem; até 100 000 pontos |
| `mask` | obrigatória | `mask` (§4), `bbox?` | máscara de **instância** (um objecto) |
| `semantic` | **proibida** | `mask` PNG (§4), `labels: {"<valor do píxel>": id da classe \| null}` | mapa de etiquetas da imagem inteira; `null` é fundo/ignorar; valores de 0 a 65535 |
| `keypoints` | obrigatória | `keypoints: [{name, x, y, v}, …]`, `bbox?` | `v`: 0 não marcado (`x`, `y` = `null`), 1 oculto, 2 visível; nomes únicos; até 500 |
| `attributes` | opcional | `attributes` (≥ 1) | atributos da imagem (tempo, desfoque, …); os atributos de um objecto vão no campo `attributes` dessa anotação |
| `relation` | opcional | `relation: {subject, object, predicate}` | ids de anotações **da mesma imagem** (no documento ou já gravadas); não liga relações nem uma anotação a si própria; `predicate` em `[a-z][a-z0-9_]{0,63}` (`part_of`, `on_top_of`, …) |
| `count` | obrigatória | `count` (inteiro ≥ 0), `region?: {bbox} \| {polygons}` | sem `region` conta na imagem inteira |

Um campo de geometria de outro tipo (por exemplo `bbox` numa `classification`) é um campo desconhecido.

## 4. Máscaras e artefactos volumosos

`mask` tem `encoding` e `size: [altura, largura]`, que tem de ser **igual** à imagem original. Há três formas:

| Forma | Campos | Onde fica |
|---|---|---|
| RLE no documento | `encoding: "rle"`, `counts: [n0, n1, …]` | no MySQL, só até 20 000 números (`AI_AN_RLE_INLINE`) |
| Ficheiro no MinIO | `encoding: "rle"` ou `"png"`, `ref`, `sha256`, `bytes?` | `ref` = `ai-datasets/<chave>` ou `ai-derived/<chave>` |
| Só na entrada (`an_put`) | `encoding: "png"`, `data` (PNG em base64, ≤ 64 MB) | o PK grava-o e substitui `data` por `ref` |

Regras do RLE e dos ficheiros:

- **RLE**: comprimentos alternados fundo/objecto, linha a linha (a ordem das linhas da imagem), a começar pelo fundo (o primeiro pode ser 0). A soma tem de ser altura × largura.
- **PNG de instância**: píxel ≠ 0 = objecto.
- **PNG semântico**: tons de cinzento de 8 ou 16 bits, ou paleta; o valor do píxel é a chave de `labels`.
- **Na entrada (`an_put`)**:
  - Um PNG em `data`, ou um RLE com mais de 20 000 números, é gravado pelo PK no MinIO. A chave é `ai-datasets/annotations/masks/sha256/<aa>/<bb>/<sha256>.png` ou `….rle.json`: é endereçada pelo conteúdo, nunca é substituída (`If-None-Match`) e fica indexada em `aiimg_store_objects`.
  - O documento fica com `ref`, `sha256` e `bytes`. Nenhum PNG em base64 fica na base de dados.
  - O PK confere as dimensões do PNG com as da imagem.
- **Ficheiros grandes** (por exemplo, máscaras de um modelo a correr num servidor): o agente envia-os directamente para o MinIO (`pk_aiimage_worker.py store put`, ou o resultado de uma tarefa em `ai-derived/…`) e o documento leva só `ref` + `sha256`. O PK confirma no MinIO que o objecto existe com esse SHA-256 antes de aceitar.

## 5. Revisões e regras do PK

Uma anotação nunca se altera nem se apaga: cada mudança é uma **revisão nova** (`aiimg_annotations`, com `is_current` só na última). Rejeitar é também uma revisão nova, com `status = rejected`.

- **Concorrência**: quem altera envia `revision` = actual + 1, ou omite `revision`. Outro valor devolve 409, porque alguém alterou entretanto. Um reenvio igual (o mesmo conteúdo, sem contar `revision`/`created_at`) não cria revisão (`unchanged`), o que é útil para agentes que repetem pedidos.
- **Decidido no servidor**: o autor das anotações humanas é o utilizador que envia; `created_at`; `review.by`/`review.at`; `derived_from` (a revisão humana de uma proposta guarda a revisão, a origem, o modelo e a confiança da proposta; correcções seguintes mantêm-no).
- **Permissões** (capacidades do Projects, verificadas no servidor):

  | Acção | Capacidade |
  |---|---|
  | anotar (`an_put`) | `annotate` |
  | validar, rejeitar ou reabrir (`an_review`, ou `status` ≠ `pending` no `an_put`) | `review` (gestor e investigador por omissão; ajustável por projecto) |
  | ler | `view` |

  Num dataset partilhado com outro projecto, as anotações só se lêem. As gravações, as revisões e as recusas ficam no histórico de auditoria.
- **Dataset**: a imagem tem de fazer parte do dataset (numa versão qualquer) e as classes têm de existir na ontologia do dataset.
- **Ids**: um `id` pertence a uma imagem; usá-lo noutra devolve 409.

API (`api/aiimage.php?action=…`):

| Acção | Método | Entrada | Resultado |
|---|---|---|---|
| `an_schema` | GET | — | versão, tipos, origens, estados, categorias, limites |
| `an_validate` | POST | `{document, dataset_id?, input?}` | `{ok, errors: [{path, code, msg}], warnings, document}` (não grava) |
| `an_put` | POST | `{dataset_id, document}` ou `{dataset_id, documents: [≤ 100]}` | `{annotations: [{id, revision, category, status: created\|revised\|unchanged}], warnings}`; inválido → 422 com `errors` |
| `an_review` | POST | `{dataset_id, items: [{id, revision, decision: validate\|reject\|reopen, note?}]}` | revisões novas |
| `an_list` | GET | `dataset_id`, `image?`, `category?`, `type?`, `class_id?`, `page?` | revisões actuais, contagens por categoria e tipo |
| `an_doc` | GET | `dataset_id`, `image` | documento canónico da imagem + SHA-256 (exportação estável) |
| `an_history` | GET | `dataset_id`, `id` | todas as revisões |

### Cobertura: o que a ausência de anotações (não) quer dizer

O documento lista as anotações que existem; **não** diz que não há mais objectos. Uma imagem sem anotações é *não anotada*, não *sem objectos*. O PK guarda à parte, por dataset e imagem, a **cobertura** (`aiimg_an_coverage`, revisões imutáveis): `unlabeled`, `partial`, `complete` (todas as ocorrências das classes de objectos) ou `empty` (verificada sem objectos), e por classe `complete`/`absent`/`partial`, com os tipos verificados. Só uma pessoa (`cov_set`) ou uma importação declarada exaustiva a definem; o servidor recusa contradições ("sem objectos" com anotações, classe ausente mas anotada). Na exportação vai em `request/coverage.jsonl` e decide que imagens entram e com que campos (ver `AIIMAGE_ARCHITECTURE.md` §4.19). Num dataset agregado, as anotações das origens lêem-se com ids `s<dataset>.<id>` e `ext.pk_aggregate` (dataset, id e revisão originais, classe original, relação da correspondência) — o documento gravado na origem não muda.

## 6. Versões do schema e compatibilidade

- **`schema_version` = `"<principal>.<secundária>"`**.
  - Um leitor 1.0 lê qualquer **1.x**.
  - Numa **1.0**, campos desconhecidos são **erro**: as extensões vão em `ext`.
  - Num **1.m mais recente** (m > 0), campos desconhecidos são aceites com **aviso** (`unknown_field`) e **preservados** tal como vieram. O PK grava-os e exporta o documento com a mesma versão secundária.
  - Outra versão principal (**2.0**) é recusada (`version_major`).
- **O que pode mudar numa versão secundária** (1.1, 1.2, …): só acrescentar campos opcionais, tipos ou valores, sem mudar o significado dos existentes. Remover ou alterar um campo, mudar o referencial das coordenadas ou a codificação das máscaras exige uma versão principal nova e um conversor.
- **Forma canónica**: ordem fixa dos campos, com os desconhecidos no fim por ordem alfabética, as etiquetas por valor e os atributos por nome. Os números e as coordenadas ficam como vieram, sem arredondamentos.
- **Bytes congelados**: a forma canónica do documento de referência (`golden-1.0.json`, com os 10 tipos e as 5 categorias) está congelada em `golden-1.0.canonical.json`. O teste falha se os bytes mudarem: mudar a forma canónica é mudar o formato.
- **Erros**: cada erro tem `path` (por exemplo `annotations[3].polygons[0].holes[1][2]`), `code` estável e `msg` em português. Os códigos fazem parte do contrato (os dois validadores dão os mesmos):

  `type`, `format`, `version`, `version_major`, `unknown_field`, `required`, `forbidden`, `enum`, `id`, `duplicate`, `sha256`, `dimension`, `text`, `limit`, `image`, `class`, `ontology`, `person`, `model`, `range`, `derived`, `review`, `time`, `attributes`, `attribute`, `geometry`, `empty`, `bounds`, `ring`, `point`, `mask`, `size`, `encoding`, `rle`, `ref`, `label`, `reference`, `self`, `count`, `revision`, `png`, `missing`, `dataset`

## 7. Exemplo

O documento `tests/aiimage/fixtures/annotations/golden-1.0.json` tem um exemplo de cada tipo:

- uma classificação humana;
- uma proposta de um modelo YOLO, com confiança, atributos e `track_id`;
- uma caixa orientada validada;
- um polígono com buraco corrigido a partir de uma proposta;
- uma máscara RLE e outra PNG no MinIO;
- uma segmentação semântica;
- pontos-chave com um ponto não marcado;
- atributos da imagem;
- uma relação;
- uma contagem importada e rejeitada.
