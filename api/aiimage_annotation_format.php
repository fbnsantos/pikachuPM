<?php
// api/aiimage_annotation_format.php — formato interno universal de anotação do AI Image ("pk-aiimage-annotation", schema 1.0).
// Funções puras (sem BD nem MinIO). Especificação: AIIMAGE_ANNOTATION_FORMAT.md; JSON Schema: assets/aiimage/schemas/annotation-1.0.schema.json.
// O validador Python equivalente (agentes/plugins) é assets/aiimage/pk_annotation.py — os dois têm de dar os mesmos erros
// (caminho + código) e a mesma forma canónica para tests/aiimage/fixtures/annotations/* (tests/aiimage/test_annotation_compat.py).
//
// Regras de compatibilidade:
//   • schema_version "1.m": quem lê 1.0 aceita qualquer 1.m. Em 1.0 campos desconhecidos são erro; num 1.m mais recente
//     (m > 0) são aceites com aviso e preservados tal como vieram. Outra versão principal ("2.0") é recusada.
//   • "ext" (objecto) é livre em qualquer versão e preserva-se sempre (extensões de quem produz).
//   • As coordenadas estão sempre em píxeis da imagem original (sem redimensionar nem rodar): origem no canto superior
//     esquerdo, x para a direita, y para baixo, contínuas (o píxel (i, j) ocupa [i, i+1) × [j, j+1)).

const AI_AN_FORMAT = 'pk-aiimage-annotation';
const AI_AN_SCHEMA = '1.0';
const AI_AN_MAJOR = 1;
const AI_AN_MINOR = 0;
const AI_AN_TYPES = [
    'classification' => 'classificação da imagem',
    'bbox'           => 'caixa delimitadora',
    'obbox'          => 'caixa delimitadora orientada',
    'polygon'        => 'polígono(s), com buracos',
    'mask'           => 'máscara de instância',
    'semantic'       => 'segmentação semântica (mapa de etiquetas)',
    'keypoints'      => 'pontos-chave',
    'attributes'     => 'atributos da imagem',
    'relation'       => 'relação entre objectos',
    'count'          => 'contagem',
];
// campo de geometria de cada tipo (null = sem geometria)
const AI_AN_GEOM = ['classification' => null, 'bbox' => 'bbox', 'obbox' => 'obbox', 'polygon' => 'polygons', 'mask' => 'mask', 'semantic' => 'mask',
                    'keypoints' => 'keypoints', 'attributes' => null, 'relation' => 'relation', 'count' => 'count'];
const AI_AN_CLASS_REQUIRED = ['classification', 'bbox', 'obbox', 'polygon', 'mask', 'keypoints', 'count'];   // semantic: sem classe (usa labels)
const AI_AN_ORIGINS = ['human' => 'humana', 'model' => 'proposta automática (modelo)', 'import' => 'importada de outro formato/ferramenta'];
const AI_AN_STATUS = ['pending' => 'por rever', 'validated' => 'validada', 'rejected' => 'rejeitada'];
// categoria derivada (não se grava): humana, proposta automática, corrigida, rejeitada, validada
const AI_AN_CATEGORIES = ['human' => 'humana', 'proposal' => 'proposta automática', 'corrected' => 'corrigida', 'rejected' => 'rejeitada', 'validated' => 'validada'];
const AI_AN_MASK_BUCKETS = ['ai-datasets', 'ai-derived'];   // onde podem estar máscaras/artefactos referenciados
const AI_AN_MAX_ANNS = 10000;            // anotações por documento (imagem)
const AI_AN_MAX_POINTS = 100000;         // vértices por polígono(s)
const AI_AN_MAX_KEYPOINTS = 500;
const AI_AN_RLE_INLINE = 20000;          // números de um RLE que podem ficar no próprio documento (acima vai para o MinIO)
const AI_AN_MAX_DIM = 1000000;           // largura/altura máxima de uma imagem (píxeis)
const AI_AN_EPS = 1e-6;
// ordem canónica dos campos
const AI_AN_DOC_KEYS = ['format', 'schema_version', 'image', 'annotations', 'ext'];
const AI_AN_IMG_KEYS = ['sha256', 'width', 'height', 'name'];
const AI_AN_KEYS = ['id', 'revision', 'image', 'type', 'class', 'origin', 'status', 'author', 'model', 'confidence', 'derived_from', 'review', 'created_at',
                    'bbox', 'obbox', 'polygons', 'mask', 'labels', 'keypoints', 'relation', 'count', 'region', 'attributes', 'track_id', 'ext'];

// ── utilitários ──
function ai_an_num($v): bool { return (is_int($v) || is_float($v)) && is_finite((float)$v); }
function ai_an_int($v): bool { return is_int($v); }
function ai_an_list($v): bool { return is_array($v) && ($v === [] || array_keys($v) === range(0, count($v) - 1)); }
function ai_an_obj($v): bool { return is_array($v) && !($v !== [] && array_keys($v) === range(0, count($v) - 1)); }   // [] vale como objecto vazio
function ai_an_sha($v): bool { return is_string($v) && preg_match('/^[0-9a-f]{64}$/D', $v) === 1; }
function ai_an_id_ok($v): bool { return is_string($v) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\-]{0,63}$/D', $v) === 1; }
function ai_an_time_ok($v): bool { return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/D', $v) === 1; }
function ai_an_text_ok($v, int $max): bool { return is_string($v) && $v !== '' && mb_check_encoding($v, 'UTF-8') && mb_strlen($v) <= $max && !preg_match('/[\x00-\x1f\x7f]/', $v); }
// O PHP descodifica {} e {"0": …, "1": …} como listas: labels, attributes e ext voltam a ser objectos JSON ao codificar
function ai_an_objfix($v) {
    if (!is_array($v)) return $v;
    foreach ($v as $k => $x) {
        if (is_array($x) && in_array($k, ['labels', 'attributes', 'ext'], true)) $v[$k] = (object)$x;
        elseif (is_array($x)) $v[$k] = ai_an_objfix($x);
    }
    return $v;
}
function ai_an_json($v): string { return json_encode(ai_an_objfix($v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION); }
// reordena as chaves conhecidas; as desconhecidas (preservadas) vão no fim por ordem alfabética
function ai_an_order(array $o, array $keys): array {
    $out = [];
    foreach ($keys as $k) if (array_key_exists($k, $o)) $out[$k] = $o[$k];
    $rest = array_diff_key($o, $out);
    ksort($rest, SORT_STRING);
    return $out + $rest;
}
function ai_an_parse_version($v): ?array { return is_string($v) && preg_match('/^(\d{1,3})\.(\d{1,3})$/D', $v, $m) ? [(int)$m[1], (int)$m[2]] : null; }

// Categoria derivada de uma anotação (para listar e contar)
function ai_an_category(array $a): string {
    if (($a['status'] ?? '') === 'validated') return 'validated';
    if (($a['status'] ?? '') === 'rejected') return 'rejected';
    if (!empty($a['derived_from'])) return 'corrected';
    return ($a['origin'] ?? '') === 'model' ? 'proposal' : 'human';
}

/**
 * Valida um documento (todas as anotações de uma imagem) e devolve a forma canónica.
 * $opt: classes => [id => nome] da ontologia (null = não verifica), mode => 'stored' (por omissão: máscaras só por referência)
 *       | 'input' (aceita máscaras PNG em base64 "data" e RLE grandes, que o PK grava no MinIO), known_ids => ids de outras
 *       anotações da mesma imagem (para relações), require_meta => false aceita anotações sem revision/created_at (o PK preenche).
 * → ['ok' => bool, 'errors' => [['path', 'code', 'msg']], 'warnings' => [...], 'doc' => documento canónico | null]
 */
function ai_an_validate_doc($doc, array $opt = []): array {
    $E = $W = [];
    $err = function (string $p, string $c, string $m) use (&$E) { $E[] = ['path' => $p, 'code' => $c, 'msg' => $m]; };
    $warn = function (string $p, string $c, string $m) use (&$W) { $W[] = ['path' => $p, 'code' => $c, 'msg' => $m]; };
    $fail = function () use (&$E, &$W) { return ['ok' => false, 'errors' => $E, 'warnings' => $W, 'doc' => null]; };   // (não fn(): captura por valor)
    if (!ai_an_obj($doc)) { $err('', 'type', 'o documento tem de ser um objecto JSON'); return $fail(); }
    if (($doc['format'] ?? null) !== AI_AN_FORMAT) { $err('format', 'format', 'format tem de ser "' . AI_AN_FORMAT . '"'); return $fail(); }
    $ver = ai_an_parse_version($doc['schema_version'] ?? null);
    if (!$ver) { $err('schema_version', 'version', 'schema_version em falta ou inválida (ex.: "1.0")'); return $fail(); }
    if ($ver[0] !== AI_AN_MAJOR) { $err('schema_version', 'version_major', "versão {$ver[0]}.{$ver[1]} incompatível: este leitor só lê " . AI_AN_MAJOR . '.x'); return $fail(); }
    $newer = $ver[1] > AI_AN_MINOR;
    $unknown = function (array $o, array $known, string $path) use ($newer, $err, $warn) {
        foreach (array_diff(array_keys($o), $known) as $k) {
            $p = $path === '' ? (string)$k : "$path.$k";
            if ($newer) $warn($p, 'unknown_field', "campo desconhecido (schema mais recente): preservado");
            else $err($p, 'unknown_field', 'campo desconhecido no schema 1.0 (extensões vão em "ext")');
        }
    };
    $unknown($doc, AI_AN_DOC_KEYS, '');
    if (array_key_exists('ext', $doc) && !ai_an_obj($doc['ext'])) $err('ext', 'type', 'ext tem de ser um objecto');

    // imagem
    $img = $doc['image'] ?? null;
    $n0 = count($E);   // erros na imagem impedem validar as coordenadas (os outros não)
    if (!ai_an_obj($img)) { $err('image', 'required', 'image {sha256, width, height} em falta'); return $fail(); }
    $unknown($img, AI_AN_IMG_KEYS, 'image');
    if (!ai_an_sha($img['sha256'] ?? null)) $err('image.sha256', 'sha256', 'SHA-256 do ficheiro original (64 hexadecimais minúsculos)');
    foreach (['width', 'height'] as $k) if (!ai_an_int($img[$k] ?? null) || $img[$k] < 1 || $img[$k] > AI_AN_MAX_DIM) $err("image.$k", 'dimension', "$k em píxeis da imagem original (inteiro 1–" . AI_AN_MAX_DIM . ')');
    if (array_key_exists('name', $img) && !ai_an_text_ok($img['name'], 512)) $err('image.name', 'text', 'nome com 1–512 caracteres');
    if (count($E) > $n0) return $fail();

    $anns = $doc['annotations'] ?? null;
    if (!ai_an_list($anns)) { $err('annotations', 'required', 'annotations tem de ser uma lista'); return $fail(); }
    if (count($anns) > AI_AN_MAX_ANNS) { $err('annotations', 'limit', 'no máximo ' . AI_AN_MAX_ANNS . ' anotações por imagem'); return $fail(); }
    $ids = [];
    foreach ($anns as $i => $a) if (is_array($a) && ai_an_id_ok($a['id'] ?? null)) {
        if (isset($ids[$a['id']])) $err("annotations[$i].id", 'duplicate', 'id repetido no documento');
        $ids[$a['id']] = $a['type'] ?? null;
    }
    $known = $ids + array_fill_keys(array_map('strval', (array)($opt['known_ids'] ?? [])), 'known');
    $out = [];
    foreach ($anns as $i => $a) {
        $n = ai_an_validate_ann($a, $img, $opt, "annotations[$i]", $err, $warn, $unknown, $known);
        if ($n !== null) $out[] = $n;
    }
    if ($E) return $fail();
    $d = ['format' => AI_AN_FORMAT, 'schema_version' => $ver[0] . '.' . $ver[1], 'image' => ai_an_order($img, AI_AN_IMG_KEYS), 'annotations' => $out];
    foreach (array_diff_key($doc, array_flip(['format', 'schema_version', 'image', 'annotations'])) as $k => $v) $d[$k] = $v;
    return ['ok' => true, 'errors' => [], 'warnings' => $W, 'doc' => ai_an_order($d, AI_AN_DOC_KEYS)];
}

function ai_an_validate_ann($a, array $img, array $opt, string $P, callable $err, callable $warn, callable $unknown, array $known): ?array {
    $e0 = 0;
    $bad = false;
    $E = function (string $p, string $c, string $m) use ($err, &$bad, $P) { $bad = true; $err($p === '' ? $P : "$P.$p", $c, $m); };
    if (!ai_an_obj($a)) { $E('', 'type', 'cada anotação é um objecto'); return null; }
    $type = $a['type'] ?? null;
    if (!is_string($type) || !isset(AI_AN_TYPES[$type])) { $E('type', 'enum', 'type: ' . implode(', ', array_keys(AI_AN_TYPES))); return null; }
    $geom = AI_AN_GEOM[$type];
    $allowed = ['id', 'revision', 'image', 'type', 'class', 'origin', 'status', 'author', 'model', 'confidence', 'derived_from', 'review', 'created_at', 'attributes', 'track_id', 'ext'];
    if ($geom) $allowed[] = $geom;
    if ($type === 'semantic') $allowed[] = 'labels';
    if (in_array($type, ['mask', 'keypoints'], true)) $allowed[] = 'bbox';
    if ($type === 'count') $allowed[] = 'region';
    $unknown($a, $allowed, $P);
    $meta = ($opt['require_meta'] ?? true);
    $iw = $img['width']; $ih = $img['height'];

    if (!ai_an_id_ok($a['id'] ?? null)) $E('id', 'id', 'id: 1–64 caracteres [A-Za-z0-9._:-], a começar por letra ou dígito');
    if (array_key_exists('revision', $a) || $meta) { if (!ai_an_int($a['revision'] ?? null) || $a['revision'] < 1) $E('revision', 'revision', 'revision: inteiro ≥ 1'); }
    if (($a['image'] ?? null) !== $img['sha256']) $E('image', 'image', 'image tem de ser o SHA-256 da imagem do documento');
    // classe
    if (array_key_exists('class', $a) && $a['class'] !== null) {
        $c = $a['class'];
        if (!ai_an_obj($c) || !ai_an_int($c['id'] ?? null) || $c['id'] < 0) $E('class', 'class', 'class: {id (inteiro ≥ 0 da ontologia), name}');
        else {
            $unknown($c, ['id', 'name'], "$P.class");
            if (array_key_exists('name', $c) && !ai_an_text_ok($c['name'], 100)) $E('class.name', 'text', 'nome da classe com 1–100 caracteres');
            $cls = $opt['classes'] ?? null;
            if (is_array($cls)) {
                if (!isset($cls[$c['id']])) $E('class.id', 'ontology', "classe {$c['id']} não existe na ontologia do dataset");
                elseif (isset($c['name']) && is_string($c['name']) && mb_strtolower($c['name']) !== mb_strtolower($cls[$c['id']])) $E('class.name', 'ontology', "a classe {$c['id']} chama-se \"{$cls[$c['id']]}\" na ontologia");
            }
        }
        if ($type === 'semantic') $E('class', 'forbidden', 'semantic não tem classe: as classes estão em labels');
    } elseif (in_array($type, AI_AN_CLASS_REQUIRED, true)) $E('class', 'required', "class é obrigatória em $type");
    // origem, estado, autor, modelo, confiança
    $origin = $a['origin'] ?? null;
    if (!is_string($origin) || !isset(AI_AN_ORIGINS[$origin])) $E('origin', 'enum', 'origin: ' . implode(', ', array_keys(AI_AN_ORIGINS)));
    $status = $a['status'] ?? null;
    if (!is_string($status) || !isset(AI_AN_STATUS[$status])) $E('status', 'enum', 'status: ' . implode(', ', array_keys(AI_AN_STATUS)));
    $person = function ($v, string $p) use ($E, $unknown, $P) {
        if (!ai_an_obj($v) || (!array_key_exists('id', $v) && !array_key_exists('name', $v))) { $E($p, 'person', "$p: {id, name}"); return; }
        $unknown($v, ['id', 'name'], "$P.$p");
        if (array_key_exists('id', $v) && $v['id'] !== null && (!ai_an_int($v['id']) || $v['id'] < 1)) $E("$p.id", 'person', 'id do utilizador do PK (inteiro ≥ 1) ou null');
        if (array_key_exists('name', $v) && !ai_an_text_ok($v['name'], 100)) $E("$p.name", 'text', 'nome com 1–100 caracteres');
    };
    if (array_key_exists('author', $a) && $a['author'] !== null) $person($a['author'], 'author');
    elseif ($origin === 'human') $E('author', 'required', 'uma anotação humana tem autor');
    $modelOk = function ($m, string $p) use ($E, $unknown, $P) {
        if (!ai_an_obj($m) || !ai_an_text_ok($m['name'] ?? null, 200) || !ai_an_text_ok($m['version'] ?? null, 100)) { $E($p, 'model', "$p: {name, version} (e opcional ref, run_id)"); return; }
        $unknown($m, ['name', 'version', 'ref', 'run_id'], "$P.$p");
        if (array_key_exists('ref', $m) && !ai_an_text_ok($m['ref'], 900)) $E("$p.ref", 'text', 'ref do modelo (ex.: s3:ai-models/…)');
        if (array_key_exists('run_id', $m) && !ai_an_text_ok($m['run_id'], 100)) $E("$p.run_id", 'text', 'run_id da execução');
    };
    if (array_key_exists('model', $a) && $a['model'] !== null) {
        $modelOk($a['model'], 'model');
        if ($origin === 'human') $E('model', 'forbidden', 'uma anotação humana não tem modelo (uma correcção de proposta guarda-o em derived_from)');
    } elseif ($origin === 'model') $E('model', 'required', 'uma proposta automática indica o modelo {name, version}');
    if (array_key_exists('confidence', $a) && $a['confidence'] !== null) {
        if (!ai_an_num($a['confidence']) || $a['confidence'] < 0 || $a['confidence'] > 1) $E('confidence', 'range', 'confidence entre 0 e 1 (ou null)');
        elseif ($origin === 'human') $E('confidence', 'forbidden', 'confidence só em propostas automáticas ou importadas');
    }
    if (array_key_exists('derived_from', $a) && $a['derived_from'] !== null) {
        $d = $a['derived_from'];
        if (!ai_an_obj($d) || !ai_an_int($d['revision'] ?? null) || $d['revision'] < 1 || !is_string($d['origin'] ?? null) || !isset(AI_AN_ORIGINS[$d['origin']])) $E('derived_from', 'derived', 'derived_from: {revision, origin, model?, confidence?} da revisão corrigida');
        else {
            $unknown($d, ['revision', 'origin', 'model', 'confidence'], "$P.derived_from");
            if (isset($d['model'])) $modelOk($d['model'], 'derived_from.model');
            if (isset($d['confidence']) && (!ai_an_num($d['confidence']) || $d['confidence'] < 0 || $d['confidence'] > 1)) $E('derived_from.confidence', 'range', 'confidence entre 0 e 1');
            if (ai_an_int($a['revision'] ?? null) && $d['revision'] >= $a['revision']) $E('derived_from.revision', 'derived', 'derived_from aponta para uma revisão anterior');
        }
    }
    if (array_key_exists('review', $a) && $a['review'] !== null) {
        $r = $a['review'];
        if (!ai_an_obj($r) || !array_key_exists('by', $r)) $E('review', 'review', 'review: {by: {id, name}, at, note?}');
        else {
            $unknown($r, ['by', 'at', 'note'], "$P.review");
            $person($r['by'], 'review.by');
            if (!ai_an_time_ok($r['at'] ?? null)) $E('review.at', 'time', 'data UTC ISO 8601 (AAAA-MM-DDTHH:MM:SSZ)');
            if (array_key_exists('note', $r) && !ai_an_text_ok($r['note'], 1000)) $E('review.note', 'text', 'nota com 1–1000 caracteres');
        }
        if ($status === 'pending') $E('review', 'forbidden', 'uma anotação por rever não tem review');
    } elseif (in_array($status, ['validated', 'rejected'], true)) $E('review', 'required', 'validada/rejeitada: review {by, at} obrigatório');
    if (array_key_exists('created_at', $a) || $meta) { if (!ai_an_time_ok($a['created_at'] ?? null)) $E('created_at', 'time', 'created_at: data UTC ISO 8601 (AAAA-MM-DDTHH:MM:SSZ)'); }
    if (array_key_exists('track_id', $a) && !ai_an_id_ok($a['track_id'])) $E('track_id', 'id', 'track_id: identificador do objecto ao longo do vídeo/sequência');
    if (array_key_exists('ext', $a) && !ai_an_obj($a['ext'])) $E('ext', 'type', 'ext tem de ser um objecto');
    // atributos
    if (array_key_exists('attributes', $a)) ai_an_check_attrs($a['attributes'], $E);
    elseif ($type === 'attributes') $E('attributes', 'required', 'type attributes precisa de attributes');
    if ($type === 'attributes' && array_key_exists('attributes', $a) && ai_an_obj($a['attributes']) && !$a['attributes']) $E('attributes', 'required', 'type attributes precisa de pelo menos um atributo');

    // geometria (no referencial da imagem original)
    $in = fn($x, $y) => $x >= -AI_AN_EPS && $y >= -AI_AN_EPS && $x <= $iw + AI_AN_EPS && $y <= $ih + AI_AN_EPS;
    $bboxOk = function ($b, string $p) use ($E, $unknown, $P, $in) {
        if (!ai_an_obj($b) || !ai_an_num($b['x'] ?? null) || !ai_an_num($b['y'] ?? null) || !ai_an_num($b['w'] ?? null) || !ai_an_num($b['h'] ?? null)) { $E($p, 'geometry', "$p: {x, y, w, h} em píxeis"); return; }
        $unknown($b, ['x', 'y', 'w', 'h'], "$P.$p");
        if ($b['w'] <= 0 || $b['h'] <= 0) $E($p, 'empty', 'largura e altura > 0');
        elseif (!$in($b['x'], $b['y']) || !$in($b['x'] + $b['w'], $b['y'] + $b['h'])) $E($p, 'bounds', 'fora da imagem (as coordenadas são da imagem original)');
    };
    $polysOk = function ($ps, string $p) use ($E, $unknown, $P, $in) {
        if (!ai_an_list($ps) || !$ps) { $E($p, 'geometry', "$p: lista de {outer: [[x, y], …], holes: [[[x, y], …]]}"); return; }
        $total = 0;
        foreach ($ps as $k => $poly) {
            if (!ai_an_obj($poly) || !array_key_exists('outer', $poly)) { $E("{$p}[$k]", 'geometry', 'polígono: {outer, holes?}'); continue; }
            $unknown($poly, ['outer', 'holes'], "$P.{$p}[$k]");
            $rings = [['outer', $poly['outer']]];
            if (array_key_exists('holes', $poly)) {
                if (!ai_an_list($poly['holes'])) { $E("{$p}[$k].holes", 'geometry', 'holes: lista de anéis'); continue; }
                foreach ($poly['holes'] as $h => $r) $rings[] = ["holes[$h]", $r];
            }
            foreach ($rings as [$rn, $ring]) {
                $rp = "{$p}[$k].$rn";
                if (!ai_an_list($ring) || count($ring) < 3) { $E($rp, 'ring', 'anel com pelo menos 3 pontos [x, y]'); continue; }
                $total += count($ring);
                $area = 0.0; $ok = true;
                foreach ($ring as $j => $pt) {
                    if (!ai_an_list($pt) || count($pt) !== 2 || !ai_an_num($pt[0]) || !ai_an_num($pt[1])) { $E("{$rp}[$j]", 'point', 'ponto [x, y]'); $ok = false; break; }
                    if (!$in($pt[0], $pt[1])) { $E("{$rp}[$j]", 'bounds', 'ponto fora da imagem'); $ok = false; break; }
                    $q = $ring[($j + 1) % count($ring)];
                    if (ai_an_list($q) && count($q) === 2 && ai_an_num($q[0]) && ai_an_num($q[1])) $area += $pt[0] * $q[1] - $q[0] * $pt[1];
                }
                if ($ok && abs($area) / 2 <= AI_AN_EPS) $E($rp, 'empty', 'anel com área nula');
            }
        }
        if ($total > AI_AN_MAX_POINTS) $E($p, 'limit', 'no máximo ' . AI_AN_MAX_POINTS . ' pontos');
    };
    switch ($type) {
    case 'bbox': $bboxOk($a['bbox'] ?? null, 'bbox'); break;
    case 'obbox': {
        $b = $a['obbox'] ?? null;
        if (!ai_an_obj($b) || !ai_an_num($b['cx'] ?? null) || !ai_an_num($b['cy'] ?? null) || !ai_an_num($b['w'] ?? null) || !ai_an_num($b['h'] ?? null) || !ai_an_num($b['angle'] ?? null)) { $E('obbox', 'geometry', 'obbox: {cx, cy, w, h, angle} (ângulo em graus, sentido horário, ]-180, 180])'); break; }
        $unknown($b, ['cx', 'cy', 'w', 'h', 'angle'], "$P.obbox");
        if ($b['w'] <= 0 || $b['h'] <= 0) $E('obbox', 'empty', 'largura e altura > 0');
        elseif (!$in($b['cx'], $b['cy'])) $E('obbox', 'bounds', 'o centro tem de estar dentro da imagem');
        if ($b['angle'] <= -180 || $b['angle'] > 180) $E('obbox.angle', 'range', 'ângulo em ]-180, 180] graus');
        break;
    }
    case 'polygon': $polysOk($a['polygons'] ?? null, 'polygons'); break;
    case 'mask': case 'semantic': {
        ai_an_check_mask($a['mask'] ?? null, $type, $img, ($opt['mode'] ?? 'stored') === 'input', $E, $unknown, $P);
        if ($type === 'mask' && array_key_exists('bbox', $a)) $bboxOk($a['bbox'], 'bbox');
        if ($type === 'semantic') {
            $l = $a['labels'] ?? null;
            if (!is_array($l) || !$l) { $E('labels', 'required', 'labels: {"<valor do píxel>": id da classe | null (fundo/ignorar)}'); break; }
            $cls = $opt['classes'] ?? null;
            foreach ($l as $val => $cid) {
                if (!preg_match('/^(0|[1-9]\d{0,4})$/D', (string)$val) || (int)$val > 65535) $E("labels.$val", 'label', 'chave = valor do píxel (0–65535)');
                elseif ($cid !== null && (!ai_an_int($cid) || $cid < 0)) $E("labels.$val", 'label', 'id da classe (inteiro ≥ 0) ou null');
                elseif ($cid !== null && is_array($cls) && !isset($cls[$cid])) $E("labels.$val", 'ontology', "classe $cid não existe na ontologia do dataset");
            }
        }
        break;
    }
    case 'keypoints': {
        $k = $a['keypoints'] ?? null;
        if (!ai_an_list($k) || !$k || count($k) > AI_AN_MAX_KEYPOINTS) { $E('keypoints', 'geometry', 'keypoints: lista (1–' . AI_AN_MAX_KEYPOINTS . ') de {name, x, y, v}'); break; }
        $names = [];
        foreach ($k as $j => $pt) {
            $pp = "keypoints[$j]";
            if (!ai_an_obj($pt) || !ai_an_text_ok($pt['name'] ?? null, 64) || !in_array($pt['v'] ?? null, [0, 1, 2], true)) { $E($pp, 'point', '{name, x, y, v} com v = 0 (não marcado), 1 (oculto) ou 2 (visível)'); continue; }
            $unknown($pt, ['name', 'x', 'y', 'v'], "$P.$pp");
            if (isset($names[$pt['name']])) $E("$pp.name", 'duplicate', 'nome do ponto repetido');
            $names[$pt['name']] = true;
            if ($pt['v'] === 0) { if (($pt['x'] ?? null) !== null || ($pt['y'] ?? null) !== null) $E($pp, 'point', 'ponto não marcado (v = 0): x e y null'); continue; }
            if (!ai_an_num($pt['x'] ?? null) || !ai_an_num($pt['y'] ?? null)) $E($pp, 'point', 'x e y em píxeis');
            elseif (!$in($pt['x'], $pt['y'])) $E($pp, 'bounds', 'ponto fora da imagem');
        }
        if (array_key_exists('bbox', $a)) $bboxOk($a['bbox'], 'bbox');
        break;
    }
    case 'relation': {
        $r = $a['relation'] ?? null;
        if (!ai_an_obj($r) || !ai_an_id_ok($r['subject'] ?? null) || !ai_an_id_ok($r['object'] ?? null) || !is_string($r['predicate'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $r['predicate'])) {
            $E('relation', 'geometry', 'relation: {subject, object (ids de anotações da mesma imagem), predicate (ex.: part_of, on_top_of)}'); break;
        }
        $unknown($r, ['subject', 'object', 'predicate'], "$P.relation");
        if ($r['subject'] === $r['object']) $E('relation', 'self', 'uma anotação não se relaciona consigo própria');
        foreach (['subject', 'object'] as $s) {
            if (!isset($known[$r[$s]])) $E("relation.$s", 'reference', "não há anotação {$r[$s]} nesta imagem");
            elseif ($known[$r[$s]] === 'relation') $E("relation.$s", 'reference', 'uma relação liga objectos, não outras relações');
        }
        break;
    }
    case 'count': {
        if (!ai_an_int($a['count'] ?? null) || $a['count'] < 0) $E('count', 'count', 'count: inteiro ≥ 0');
        if (array_key_exists('region', $a)) {
            $rg = $a['region'];
            if (!ai_an_obj($rg) || count($rg) !== 1 || !(array_key_exists('bbox', $rg) || array_key_exists('polygons', $rg))) $E('region', 'geometry', 'region: {bbox} ou {polygons} (sem region = imagem inteira)');
            elseif (array_key_exists('bbox', $rg)) $bboxOk($rg['bbox'], 'region.bbox');
            else $polysOk($rg['polygons'], 'region.polygons');
        }
        break;
    }
    }
    if ($bad) return null;
    return ai_an_canon($a);
}

function ai_an_check_attrs($v, callable $E): void {
    if (!ai_an_obj($v)) { $E('attributes', 'attributes', 'attributes: objecto {nome: valor}'); return; }
    if (count($v) > 100) { $E('attributes', 'limit', 'no máximo 100 atributos'); return; }
    $scalar = fn($x) => is_bool($x) || ai_an_num($x) || (is_string($x) && mb_check_encoding($x, 'UTF-8') && mb_strlen($x) <= 500);
    foreach ($v as $k => $x) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.\-]{0,63}$/D', (string)$k)) { $E("attributes.$k", 'attribute', 'nome do atributo: [A-Za-z_][A-Za-z0-9_.-]{0,63}'); continue; }
        if ($scalar($x)) continue;
        if (ai_an_list($x) && count($x) <= 100 && !array_filter($x, fn($y) => !$scalar($y))) continue;
        $E("attributes.$k", 'attribute', 'valor: texto (≤ 500), número, booleano ou lista (≤ 100) destes');
    }
}

// Máscara: RLE (no documento se pequena) ou PNG/RLE no MinIO por referência. Mesmo tamanho que a imagem original.
function ai_an_check_mask($m, string $type, array $img, bool $input, callable $E, callable $unknown, string $P): void {
    $iw = $img['width']; $ih = $img['height'];
    if (!ai_an_obj($m) || !in_array($m['encoding'] ?? null, ['rle', 'png'], true)) { $E('mask', 'mask', 'mask: {encoding: rle|png, size: [altura, largura], counts | ref + sha256}'); return; }
    $enc = $m['encoding'];
    $unknown($m, ['encoding', 'size', 'counts', 'ref', 'sha256', 'bytes', 'data'], "$P.mask");
    $sz = $m['size'] ?? null;
    if (!ai_an_list($sz) || count($sz) !== 2 || $sz[0] !== $ih || $sz[1] !== $iw) $E('mask.size', 'size', "size [altura, largura] = [$ih, $iw] (a máscara está no referencial da imagem original)");
    if ($type === 'semantic' && $enc !== 'png') $E('mask.encoding', 'encoding', 'semantic usa um PNG com o valor de cada píxel (ver labels)');
    $hasRef = array_key_exists('ref', $m); $hasCounts = array_key_exists('counts', $m); $hasData = array_key_exists('data', $m);
    if ($hasData && !$input) { $E('mask.data', 'forbidden', 'data (PNG em base64) só na entrada: o PK grava-o no MinIO e substitui por ref'); return; }
    if ($hasData) {
        if ($enc !== 'png' || $hasRef || $hasCounts || !is_string($m['data']) || $m['data'] === '') $E('mask.data', 'mask', 'data: PNG em base64 (sem ref/counts)');
        return;
    }
    if ($hasRef) {
        if ($hasCounts) $E('mask', 'mask', 'ref ou counts, não os dois');
        if (!is_string($m['ref']) || !preg_match('~^(' . implode('|', AI_AN_MASK_BUCKETS) . ')/[^\x00-\x1f\\\\]{1,900}$~D', $m['ref']) || preg_match('~(^|/)\.\.?(/|$)|//~', $m['ref']))
            $E('mask.ref', 'ref', 'ref: "ai-datasets/<chave>" ou "ai-derived/<chave>" no MinIO');
        if (!ai_an_sha($m['sha256'] ?? null)) $E('mask.sha256', 'sha256', 'sha256 do ficheiro da máscara');
        if (array_key_exists('bytes', $m) && (!ai_an_int($m['bytes']) || $m['bytes'] < 1)) $E('mask.bytes', 'size', 'bytes: tamanho do ficheiro');
        return;
    }
    if ($enc !== 'rle' || !$hasCounts) { $E('mask', 'mask', $enc === 'png' ? 'PNG só por referência (ref + sha256) ou, na entrada, data' : 'RLE: counts ou ref'); return; }
    if (array_key_exists('sha256', $m) || array_key_exists('bytes', $m)) $E('mask', 'mask', 'sha256/bytes só com ref');
    $c = $m['counts'];
    if (!ai_an_list($c) || !$c) { $E('mask.counts', 'rle', 'counts: lista de comprimentos alternados (fundo, objecto, …) por linhas'); return; }
    if (count($c) > AI_AN_RLE_INLINE && !$input) { $E('mask.counts', 'limit', 'RLE com mais de ' . AI_AN_RLE_INLINE . ' números vai para o MinIO (ref)'); return; }
    $sum = 0;
    foreach ($c as $j => $n) {
        if (!ai_an_int($n) || $n < 0 || ($n === 0 && $j > 0)) { $E("mask.counts[$j]", 'rle', 'comprimentos inteiros > 0 (só o primeiro pode ser 0)'); return; }
        $sum += $n;
    }
    if ($sum !== $iw * $ih) $E('mask.counts', 'rle', "a soma de counts ($sum) tem de ser altura × largura (" . ($iw * $ih) . ')');
}

// Forma canónica de uma anotação válida (ordem dos campos; classe/pessoas/geometria também ordenadas)
function ai_an_canon(array $a): array {
    foreach (['author'] as $k) if (isset($a[$k]) && is_array($a[$k])) $a[$k] = ai_an_order($a[$k], ['id', 'name']);
    if (isset($a['class']) && is_array($a['class'])) $a['class'] = ai_an_order($a['class'], ['id', 'name']);
    if (isset($a['model']) && is_array($a['model'])) $a['model'] = ai_an_order($a['model'], ['name', 'version', 'ref', 'run_id']);
    if (isset($a['derived_from']) && is_array($a['derived_from'])) {
        $a['derived_from'] = ai_an_order($a['derived_from'], ['revision', 'origin', 'model', 'confidence']);
        if (isset($a['derived_from']['model'])) $a['derived_from']['model'] = ai_an_order($a['derived_from']['model'], ['name', 'version', 'ref', 'run_id']);
    }
    if (isset($a['review']) && is_array($a['review'])) { $a['review'] = ai_an_order($a['review'], ['by', 'at', 'note']); $a['review']['by'] = ai_an_order($a['review']['by'], ['id', 'name']); }
    foreach (['bbox'] as $k) if (isset($a[$k])) $a[$k] = ai_an_order($a[$k], ['x', 'y', 'w', 'h']);
    if (isset($a['obbox'])) $a['obbox'] = ai_an_order($a['obbox'], ['cx', 'cy', 'w', 'h', 'angle']);
    if (isset($a['polygons'])) $a['polygons'] = array_map(fn($p) => ai_an_order($p, ['outer', 'holes']), $a['polygons']);
    if (isset($a['mask'])) $a['mask'] = ai_an_order($a['mask'], ['encoding', 'size', 'counts', 'ref', 'sha256', 'bytes', 'data']);
    if (isset($a['labels'])) { $l = $a['labels']; uksort($l, fn($x, $y) => (int)$x <=> (int)$y); $a['labels'] = $l; }
    if (isset($a['keypoints'])) $a['keypoints'] = array_map(fn($p) => ai_an_order($p, ['name', 'x', 'y', 'v']), $a['keypoints']);
    if (isset($a['relation'])) $a['relation'] = ai_an_order($a['relation'], ['subject', 'object', 'predicate']);
    if (isset($a['region']['bbox'])) $a['region']['bbox'] = ai_an_order($a['region']['bbox'], ['x', 'y', 'w', 'h']);
    if (isset($a['region']['polygons'])) $a['region']['polygons'] = array_map(fn($p) => ai_an_order($p, ['outer', 'holes']), $a['region']['polygons']);
    if (isset($a['attributes']) && is_array($a['attributes'])) { $x = $a['attributes']; ksort($x, SORT_STRING); $a['attributes'] = $x; }
    return ai_an_order($a, AI_AN_KEYS);
}

// Documento canónico em JSON (bytes estáveis: o mesmo conteúdo dá sempre o mesmo SHA-256)
function ai_an_doc_json(array $doc): string { return ai_an_json($doc); }

// Cabeçalho PNG → [largura, altura, profundidade, tipo de cor] ou null
function ai_an_png_info(string $b): ?array {
    if (strlen($b) < 33 || substr($b, 0, 8) !== "\x89PNG\r\n\x1a\n" || substr($b, 12, 4) !== 'IHDR') return null;
    $u = unpack('Nw/Nh/Cdepth/Ccolor', substr($b, 16, 10));
    return [$u['w'], $u['h'], $u['depth'], $u['color']];
}
