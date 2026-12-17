<?php
// api/aiimage_annotations.php — anotações dos datasets no formato interno (api/aiimage_annotation_format.php, schema 1.0).
// Metadados e revisões em MySQL (aiimg_annotations, aiimg_an_images); máscaras e outros artefactos volumosos no MinIO
// (ai-datasets/annotations/masks/sha256/<aa>/<bb>/<sha256>.png|.rle.json, endereçados pelo conteúdo, nunca substituídos).
// SQL portável: tests/aiimage/test_annotations.php corre em SQLite com um MinIO simulado.
//
// Regras:
//   • Cada alteração é uma revisão nova (nunca se altera nem apaga uma revisão); só a última está "is_current".
//     Rejeitar é um estado (status rejected), não um apagamento.
//   • Quem envia uma revisão diz qual cria (revision = actual + 1): outra → 409 (alguém alterou entretanto).
//   • Uma revisão humana de uma proposta automática/importada fica "corrigida": o PK grava derived_from com a revisão,
//     a origem, o modelo e a confiança da proposta (calculado no servidor, não vem do cliente).
//   • Validar/rejeitar (status validated/rejected) precisa da capacidade review do projecto; o PK escreve review {by, at}.
//   • Uma anotação humana tem sempre o utilizador do PK como autor (não o que o cliente diz).
//   • A imagem tem de fazer parte do dataset (numa versão qualquer); as dimensões da imagem fixam-se à primeira anotação.

require_once __DIR__ . '/aiimage_annotation_format.php';

const AI_AN_ACTIONS = ['an_schema', 'an_validate', 'an_put', 'an_review', 'an_list', 'an_doc', 'an_history'];
const AI_AN_GET = ['an_schema', 'an_list', 'an_doc', 'an_history'];
const AI_AN_PUT_MAX_DOCS = 100;
const AI_AN_REVIEW_MAX = 1000;
const AI_AN_PNG_MAX = 64 << 20;   // PNG em base64 aceite na entrada (o resto vai pelo agente directamente para o MinIO)

function ai_an_schema(PDO $pdo): void {
    if (ai_ds_sqlite($pdo)) {
        foreach ([
            "CREATE TABLE IF NOT EXISTS aiimg_an_images (sha256 TEXT PRIMARY KEY, width INT NOT NULL, height INT NOT NULL, created_at TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS aiimg_annotations (id INTEGER PRIMARY KEY AUTOINCREMENT, dataset_id INT NOT NULL, uid TEXT NOT NULL, revision INT NOT NULL,
                is_current INT NOT NULL DEFAULT 1, image_sha256 TEXT NOT NULL, type TEXT NOT NULL, class_id INT NULL, origin TEXT NOT NULL, status TEXT NOT NULL,
                category TEXT NOT NULL, author_id INT NULL, model_name TEXT NULL, model_version TEXT NULL, confidence REAL NULL, schema_minor INT NOT NULL DEFAULT 0,
                data_json TEXT NOT NULL, data_sha256 TEXT NOT NULL, created_by INT NULL, created_at TEXT NOT NULL, UNIQUE (dataset_id, uid, revision))",
            "CREATE INDEX IF NOT EXISTS idx_an_img ON aiimg_annotations (dataset_id, image_sha256, is_current)",
            "CREATE INDEX IF NOT EXISTS idx_an_cat ON aiimg_annotations (dataset_id, is_current, category)",
        ] as $q) $pdo->exec($q);
        return;
    }
    $o = "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    $types = "'" . implode("','", array_keys(AI_AN_TYPES)) . "'";
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_an_images (sha256 CHAR(64) PRIMARY KEY, width INT NOT NULL, height INT NOT NULL, created_at DATETIME NOT NULL) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_annotations (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, dataset_id INT NOT NULL, uid VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, revision INT NOT NULL,
        is_current TINYINT NOT NULL DEFAULT 1, image_sha256 CHAR(64) NOT NULL, type ENUM($types) NOT NULL, class_id INT NULL,
        origin ENUM('human','model','import') NOT NULL, status ENUM('pending','validated','rejected') NOT NULL,
        category ENUM('human','proposal','corrected','rejected','validated') NOT NULL, author_id INT NULL, model_name VARCHAR(200) NULL, model_version VARCHAR(100) NULL,
        confidence DOUBLE NULL, schema_minor INT NOT NULL DEFAULT 0, data_json MEDIUMTEXT NOT NULL, data_sha256 CHAR(64) NOT NULL, created_by INT NULL, created_at DATETIME NOT NULL,
        UNIQUE KEY uk_rev (dataset_id, uid, revision), INDEX idx_img (dataset_id, image_sha256, is_current), INDEX idx_cat (dataset_id, is_current, category),
        INDEX idx_class (dataset_id, is_current, class_id)) $o");
}

function ai_an_utc(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
// Ontologia do dataset → [id => nome] (null = sem ontologia: qualquer classe)
function ai_an_classes(array $d): ?array {
    $o = json_decode((string)($d['ontology_json'] ?? ''), true);
    $cl = is_array($o) ? ($o['classes'] ?? []) : [];
    if (!$cl) return null;
    $m = [];
    foreach ($cl as $c) $m[(int)$c['id']] = (string)$c['name'];
    return $m;
}
function ai_an_image_in_ds(PDO $pdo, int $did, string $sha): bool {
    return (bool)ai_pj_row($pdo, "SELECT 1 AS x FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id JOIN aiimg_ds_versions v ON v.id=m.version_id
                                  WHERE v.dataset_id=? AND i.sha256=? LIMIT 1", [$did, $sha]);
}
function ai_an_current(PDO $pdo, int $did, string $sha): array {
    $st = $pdo->prepare("SELECT * FROM aiimg_annotations WHERE dataset_id=? AND image_sha256=? AND is_current=1 ORDER BY id");
    $st->execute([$did, $sha]);
    return array_column($st->fetchAll(PDO::FETCH_ASSOC), null, 'uid');
}
// Conteúdo de uma anotação sem os campos que mudam em cada revisão (para detectar reenvios iguais)
function ai_an_content_sha(array $a): string {
    unset($a['revision'], $a['created_at']);
    return hash('sha256', ai_an_json($a));
}
// Entrada (an_put): o que o PK decide — autor das humanas, estado por omissão (pending) e quem/quando reviu
function ai_an_prefill($doc, array $me, string $now) {
    if (!is_array($doc) || !is_array($doc['annotations'] ?? null)) return $doc;
    foreach ($doc['annotations'] as &$a) {
        if (!is_array($a)) continue;
        if (($a['origin'] ?? null) === 'human') $a['author'] = $me;
        if (!array_key_exists('status', $a)) $a['status'] = 'pending';
        if (in_array($a['status'], ['validated', 'rejected'], true)) $a['review'] = ['by' => $me, 'at' => $now] + (is_array($a['review'] ?? null) && isset($a['review']['note']) ? ['note' => $a['review']['note']] : []);
        elseif ($a['status'] === 'pending') unset($a['review']);
    }
    unset($a);
    return $doc;
}
function ai_an_row_public(array $r): array {
    return ['id' => $r['uid'], 'revision' => (int)$r['revision'], 'category' => $r['category'], 'current' => (bool)$r['is_current'],
            'annotation' => json_decode($r['data_json'], true)];
}
function ai_an_err_msg(array $errors): string {
    return implode('; ', array_map(fn($e) => ($e['path'] !== '' ? $e['path'] . ': ' : '') . $e['msg'], array_slice($errors, 0, 8))) . (count($errors) > 8 ? ' (+' . (count($errors) - 8) . ')' : '');
}
class AiAnInvalid extends AiPjError {
    public array $errors;
    public function __construct(array $errors, int $code = 422) { $this->errors = $errors; parent::__construct('Anotação inválida: ' . ai_an_err_msg($errors), $code); }
}

// Máscaras na entrada (PNG em base64 ou RLE grande) → MinIO; referências dadas pelo cliente → confirmadas no MinIO (existe, mesmo SHA-256)
function ai_an_store_masks(array &$doc, array $store): void {
    $img = $doc['image'];
    foreach ($doc['annotations'] as $i => &$a) {
        if (!isset($a['mask'])) continue;
        $m = $a['mask'];
        $p = "annotations[$i].mask";
        $body = null;
        if (isset($m['data'])) {
            $raw = base64_decode((string)$m['data'], true);
            if ($raw === false || strlen($raw) > AI_AN_PNG_MAX) throw new AiAnInvalid([['path' => "$p.data", 'code' => 'png', 'msg' => 'PNG em base64 inválido ou maior que 64 MB']]);
            $pi = ai_an_png_info($raw);
            if (!$pi) throw new AiAnInvalid([['path' => "$p.data", 'code' => 'png', 'msg' => 'não é um PNG']]);
            if ($pi[0] !== $img['width'] || $pi[1] !== $img['height']) throw new AiAnInvalid([['path' => "$p.data", 'code' => 'size', 'msg' => "o PNG tem {$pi[0]}×{$pi[1]}; a imagem original tem {$img['width']}×{$img['height']}"]]);
            if ($a['type'] === 'semantic' && !in_array($pi[3], [0, 3], true)) throw new AiAnInvalid([['path' => "$p.data", 'code' => 'png', 'msg' => 'semantic: PNG em tons de cinzento (8/16 bits) ou com paleta — o valor do píxel é a etiqueta']]);
            [$body, $ext, $ctype] = [$raw, 'png', 'image/png'];
        } elseif (isset($m['counts']) && count($m['counts']) > AI_AN_RLE_INLINE) {
            [$body, $ext, $ctype] = [ai_an_json(['encoding' => 'rle', 'size' => $m['size'], 'counts' => $m['counts']]), 'rle.json', 'application/json'];
        }
        if ($body !== null) {
            if (empty($store['put'])) ai_pj_fail(409, 'O armazenamento MinIO não está configurado (página Storage): as máscaras têm de ficar no MinIO');
            $sha = hash('sha256', $body);
            $key = 'annotations/masks/sha256/' . substr($sha, 0, 2) . '/' . substr($sha, 2, 2) . "/$sha.$ext";
            $e = ($store['put'])('ai-datasets', $key, $body, $sha, $ctype);
            if ($e !== null) ai_pj_fail(502, 'Não foi possível gravar a máscara no MinIO: ' . ($e === 'exists' ? 'a chave já existe com outro conteúdo' : $e));
            $a['mask'] = ['encoding' => $m['encoding'], 'size' => $m['size'], 'ref' => "ai-datasets/$key", 'sha256' => $sha, 'bytes' => strlen($body)];
        } elseif (isset($m['ref'])) {
            if (empty($store['head'])) ai_pj_fail(409, 'O armazenamento MinIO não está configurado: não é possível confirmar ' . $m['ref']);
            [$b, $k] = explode('/', $m['ref'], 2);
            $h = ($store['head'])($b, $k);
            if ($h === null) ai_pj_fail(502, 'MinIO inacessível ao confirmar ' . $m['ref']);
            if (($h['size'] ?? -1) < 0) throw new AiAnInvalid([['path' => "$p.ref", 'code' => 'missing', 'msg' => "{$m['ref']} não existe no MinIO (envia-o primeiro, ex.: pk_aiimage_worker.py store put)"]]);
            if ($h['sha256'] !== null && $h['sha256'] !== $m['sha256']) throw new AiAnInvalid([['path' => "$p.sha256", 'code' => 'sha256', 'msg' => "o objecto {$m['ref']} tem outro SHA-256"]]);
            if (isset($m['bytes']) && $h['size'] !== $m['bytes']) throw new AiAnInvalid([['path' => "$p.bytes", 'code' => 'size', 'msg' => "o objecto tem {$h['size']} bytes"]]);
            $a['mask']['bytes'] = $h['size'];
            $a['mask'] = ai_an_order($a['mask'], ['encoding', 'size', 'counts', 'ref', 'sha256', 'bytes']);
        }
    }
    unset($a);
}

/**
 * Acções das anotações. $store como em ai_ds_api: ['put' => fn(bucket, key, body, sha, ctype): ?erro, 'head' => fn(bucket, key)].
 */
// $opt (só chamadas internas, nunca do browser): retract_own → retirar (rejected) as próprias anotações humanas por rever sem a permissão de rever (Annotation Studio);
// retract_proposals → o mesmo para propostas automáticas por decidir (workflow: dispensar uma proposta sem ser revisor)
function ai_an_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $store = [], array $opt = []): array {
    if (!in_array($action, AI_AN_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $uname = fn($id) => $names[(int)$id] ?? ('user' . (int)$id);
    $me = ['id' => $uid, 'name' => $uname($uid)];
    switch ($action) {
    case 'an_schema':
        return ['format' => AI_AN_FORMAT, 'schema_version' => AI_AN_SCHEMA, 'types' => AI_AN_TYPES, 'origins' => AI_AN_ORIGINS, 'status' => AI_AN_STATUS,
                'categories' => AI_AN_CATEGORIES, 'limits' => ['annotations' => AI_AN_MAX_ANNS, 'points' => AI_AN_MAX_POINTS, 'rle_inline' => AI_AN_RLE_INLINE],
                'mask_buckets' => AI_AN_MASK_BUCKETS, 'json_schema' => 'assets/aiimage/schemas/annotation-1.0.schema.json'];

    case 'an_validate': {   // valida sem gravar (ferramentas, importadores, agentes)
        $classes = null; $known = [];
        if (!empty($in['dataset_id'])) {
            $c = ai_ds_ctx($pdo, (int)$in['dataset_id'], $uid, $isAdmin);
            $classes = ai_an_classes($c['d']);
            if (ai_an_sha($in['document']['image']['sha256'] ?? null)) $known = array_map(fn($r) => $r['type'], ai_an_current($pdo, $c['id'], $in['document']['image']['sha256']));
        }
        $doc = !empty($in['input']) ? ai_an_prefill($in['document'] ?? null, $me, ai_an_utc()) : ($in['document'] ?? null);
        $r = ai_an_validate_doc($doc, ['classes' => $classes, 'mode' => !empty($in['input']) ? 'input' : 'stored', 'require_meta' => empty($in['input']), 'known_ids' => array_keys($known)]);
        return ['ok' => $r['ok'], 'errors' => $r['errors'], 'warnings' => $r['warnings'], 'document' => $r['doc']];
    }

    case 'an_put': {   // {dataset_id, document | documents: […]} — cada documento = anotações (novas ou revisões) de uma imagem
        $c = ai_ds_ctx($pdo, (int)($in['dataset_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'annotate', $uid, 'an_put');
        $did = $c['id'];
        $docs = isset($in['documents']) ? $in['documents'] : [$in['document'] ?? null];
        if (!ai_an_list($docs) || !$docs || count($docs) > AI_AN_PUT_MAX_DOCS) ai_pj_fail(422, 'documents: 1–' . AI_AN_PUT_MAX_DOCS . ' documentos (um por imagem)');
        $canReview = ai_pj_can($c['home'], 'review');
        $classes = ai_an_classes($c['d']);
        $now = ai_an_utc();
        $out = []; $warnings = []; $cats = [];
        foreach ($docs as $di => $doc) {
            $doc = ai_an_prefill($doc, $me, $now);
            $sha = is_array($doc) ? ($doc['image']['sha256'] ?? null) : null;
            $cur = ai_an_sha($sha) ? ai_an_current($pdo, $did, $sha) : [];
            $r = ai_an_validate_doc($doc, ['classes' => $classes, 'mode' => 'input', 'require_meta' => false, 'known_ids' => array_keys($cur)]);
            if (!$r['ok']) throw new AiAnInvalid(array_map(fn($e) => ['path' => "documents[$di]." . $e['path']] + $e, $r['errors']));
            $d = $r['doc'];
            $img = $d['image'];
            if (!ai_an_image_in_ds($pdo, $did, $img['sha256'])) throw new AiAnInvalid([['path' => "documents[$di].image.sha256", 'code' => 'dataset', 'msg' => 'a imagem não faz parte deste dataset']]);
            $dim = ai_pj_row($pdo, "SELECT width, height FROM aiimg_an_images WHERE sha256=?", [$img['sha256']]);
            if ($dim && ((int)$dim['width'] !== $img['width'] || (int)$dim['height'] !== $img['height']))
                throw new AiAnInvalid([['path' => "documents[$di].image", 'code' => 'dimension', 'msg' => "a imagem original tem {$dim['width']}×{$dim['height']} píxeis (as coordenadas são nesse referencial)"]]);
            foreach ($r['warnings'] as $w) $warnings[] = ['path' => "documents[$di]." . $w['path']] + $w;
            [$maj, $minor] = ai_an_parse_version($d['schema_version']);
            // revisões, autoria, correcções e revisão humana (decididas no servidor)
            foreach ($d['annotations'] as $ai => &$a) {
                $p = "documents[$di].annotations[$ai]";
                $old = $cur[$a['id']] ?? null;
                $want = $a['revision'] ?? null;
                if ($old) {
                    if ($want !== null && $want !== (int)$old['revision'] + 1) ai_pj_fail(409, "$p: a anotação {$a['id']} está na revisão {$old['revision']} (alterada entretanto?): envia revision = " . ((int)$old['revision'] + 1));
                    $a['revision'] = (int)$old['revision'] + 1;
                } else {
                    if ($want !== null && $want !== 1) ai_pj_fail(409, "$p: a anotação {$a['id']} não existe: a primeira revisão é 1");
                    $taken = ai_pj_row($pdo, "SELECT image_sha256 FROM aiimg_annotations WHERE dataset_id=? AND uid=? LIMIT 1", [$did, $a['id']]);
                    if ($taken) ai_pj_fail(409, "$p: o id {$a['id']} já é usado noutra imagem deste dataset");
                    $a['revision'] = 1;
                }
                unset($a['derived_from']);
                if ($old && $a['origin'] === 'human') {
                    $prev = json_decode($old['data_json'], true);
                    if (!empty($prev['derived_from'])) $a['derived_from'] = $prev['derived_from'];
                    elseif ($prev['origin'] !== 'human') $a['derived_from'] = array_filter(['revision' => (int)$old['revision'], 'origin' => $prev['origin'],
                        'model' => $prev['model'] ?? null, 'confidence' => $prev['confidence'] ?? null], fn($x) => $x !== null);
                }
                if ($a['status'] !== 'pending') {
                    $prevA = $old ? json_decode($old['data_json'], true) : null;
                    $ownRetract = !empty($opt['retract_own']) && $a['status'] === 'rejected' && $prevA && $prevA['origin'] === 'human'
                                  && (int)($prevA['author']['id'] ?? 0) === $uid && $prevA['status'] === 'pending';
                    // quem só anota também pode dispensar (rejected) uma proposta automática por decidir: não a valida, e o revisor vê quem a retirou (workflow)
                    if (!$ownRetract && !empty($opt['retract_proposals']) && $a['status'] === 'rejected' && $prevA && $prevA['origin'] !== 'human' && $prevA['status'] === 'pending') $ownRetract = true;
                    if (!$canReview && !$ownRetract) { ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'denied', 'an_put', ['cap' => 'review', 'dataset' => $c['d']['name']], false);
                                       ai_pj_fail(403, "$p: validar/rejeitar precisa da permissão de rever anotações"); }
                }
                $a['created_at'] = $now;
                $a = ai_an_canon($a);
                if ($old && ai_an_content_sha(json_decode($old['data_json'], true)) === ai_an_content_sha($a)) {   // reenvio igual: não cria revisão
                    $out[] = ['id' => $a['id'], 'revision' => (int)$old['revision'], 'category' => $old['category'], 'status' => 'unchanged'];
                    $a = null;
                    continue;
                }
            }
            unset($a);
            $d['annotations'] = array_values(array_filter($d['annotations']));
            if (!$d['annotations']) continue;
            ai_an_store_masks($d, $store);
            $chk = ai_an_validate_doc($d, ['classes' => $classes, 'known_ids' => array_keys($cur)]);   // o que fica gravado é sempre válido em 1.x
            if (!$chk['ok']) throw new AiAnInvalid(array_map(fn($e) => ['path' => "documents[$di]." . $e['path']] + $e, $chk['errors']));
            $pdo->beginTransaction();
            try {
                if (!$dim) $pdo->prepare(ai_ds_ignore($pdo) . " INTO aiimg_an_images (sha256, width, height, created_at) VALUES (?,?,?,?)")->execute([$img['sha256'], $img['width'], $img['height'], ai_pj_now()]);
                $off = $pdo->prepare("UPDATE aiimg_annotations SET is_current=0 WHERE dataset_id=? AND uid=? AND is_current=1 AND revision=?");
                $ins = $pdo->prepare("INSERT INTO aiimg_annotations (dataset_id, uid, revision, is_current, image_sha256, type, class_id, origin, status, category, author_id,
                                      model_name, model_version, confidence, schema_minor, data_json, data_sha256, created_by, created_at) VALUES (?,?,?,1,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                foreach ($chk['doc']['annotations'] as $a) {
                    if ($a['revision'] > 1) { $off->execute([$did, $a['id'], $a['revision'] - 1]); if ($off->rowCount() !== 1) throw new AiPjError("A anotação {$a['id']} mudou entretanto", 409); }
                    $j = ai_an_json($a);
                    $cat = ai_an_category($a);
                    $ins->execute([$did, $a['id'], $a['revision'], $img['sha256'], $a['type'], $a['class']['id'] ?? null, $a['origin'], $a['status'], $cat,
                                   $a['author']['id'] ?? null, $a['model']['name'] ?? null, $a['model']['version'] ?? null, $a['confidence'] ?? null, $minor, $j, hash('sha256', $j), $uid, ai_pj_now()]);
                    $out[] = ['id' => $a['id'], 'revision' => $a['revision'], 'category' => $cat, 'status' => $a['revision'] > 1 ? 'revised' : 'created'];
                    $cats[$cat] = ($cats[$cat] ?? 0) + 1;
                }
                $pdo->commit();
            } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        }
        if ($cats) ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'annotation.put', "dataset:$did", ['name' => $c['d']['name'], 'images' => count($docs), 'saved' => array_sum($cats), 'categories' => $cats]);
        return ['ok' => true, 'annotations' => $out, 'warnings' => $warnings];
    }

    case 'an_review': {   // {dataset_id, items: [{id, revision (a actual), decision: validate|reject|reopen, note?}]}
        $c = ai_ds_ctx($pdo, (int)($in['dataset_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'review', $uid, 'an_review');
        $did = $c['id'];
        $items = $in['items'] ?? null;
        if (!ai_an_list($items) || !$items || count($items) > AI_AN_REVIEW_MAX) ai_pj_fail(422, 'items: 1–' . AI_AN_REVIEW_MAX);
        $now = ai_an_utc();
        $out = []; $n = ['validate' => 0, 'reject' => 0, 'reopen' => 0];
        $pdo->beginTransaction();
        try {
            foreach ($items as $i => $it) {
                $dec = $it['decision'] ?? null;
                if (!is_array($it) || !isset($n[$dec]) || !ai_an_id_ok($it['id'] ?? null) || !is_int($it['revision'] ?? null)) throw new AiPjError("items[$i]: {id, revision, decision: validate|reject|reopen}", 422);
                $old = ai_pj_row($pdo, "SELECT * FROM aiimg_annotations WHERE dataset_id=? AND uid=? AND is_current=1", [$did, $it['id']]);
                if (!$old) throw new AiPjError("items[$i]: a anotação {$it['id']} não existe", 404);
                if ((int)$old['revision'] !== $it['revision']) throw new AiPjError("items[$i]: a anotação {$it['id']} está na revisão {$old['revision']} (alterada entretanto)", 409);
                $a = json_decode($old['data_json'], true);
                $st = ['validate' => 'validated', 'reject' => 'rejected', 'reopen' => 'pending'][$dec];
                if ($a['status'] === $st) { $out[] = ['id' => $it['id'], 'revision' => (int)$old['revision'], 'category' => $old['category'], 'status' => 'unchanged']; continue; }
                $note = ai_pj_text($it['note'] ?? '', 1000);
                $a['status'] = $st;
                unset($a['review']);
                if ($st !== 'pending') $a['review'] = array_filter(['by' => $me, 'at' => $now, 'note' => $note !== '' ? $note : null], fn($x) => $x !== null);
                $a['revision'] = (int)$old['revision'] + 1;
                $a['created_at'] = $now;
                $a = ai_an_canon($a);
                $j = ai_an_json($a);
                $cat = ai_an_category($a);
                $pdo->prepare("UPDATE aiimg_annotations SET is_current=0 WHERE id=?")->execute([(int)$old['id']]);
                $pdo->prepare("INSERT INTO aiimg_annotations (dataset_id, uid, revision, is_current, image_sha256, type, class_id, origin, status, category, author_id,
                               model_name, model_version, confidence, schema_minor, data_json, data_sha256, created_by, created_at) VALUES (?,?,?,1,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$did, $a['id'], $a['revision'], $old['image_sha256'], $old['type'], $old['class_id'], $old['origin'], $st, $cat, $old['author_id'],
                               $old['model_name'], $old['model_version'], $old['confidence'], (int)$old['schema_minor'], $j, hash('sha256', $j), $uid, ai_pj_now()]);
                $out[] = ['id' => $a['id'], 'revision' => $a['revision'], 'category' => $cat, 'status' => 'revised'];
                $n[$dec]++;
            }
            if (array_sum($n)) ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'annotation.review', "dataset:$did", ['name' => $c['d']['name']] + array_filter($n));
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        return ['ok' => true, 'annotations' => $out];
    }

    case 'an_list': {   // ?dataset_id&image&category&type&class_id&page → revisões actuais + contagens
        $c = ai_ds_ctx($pdo, (int)($get['dataset_id'] ?? 0), $uid, $isAdmin);
        $did = $c['id'];
        $w = ['dataset_id=?', 'is_current=1']; $args = [$did];
        if (isset($get['image']) && $get['image'] !== '') { if (!ai_an_sha($get['image'])) ai_pj_fail(422, 'image: SHA-256'); $w[] = 'image_sha256=?'; $args[] = $get['image']; }
        $cnt = $pdo->prepare("SELECT category, type, COUNT(*) AS n FROM aiimg_annotations WHERE " . implode(' AND ', $w) . " GROUP BY category, type");
        $cnt->execute($args);
        $byCat = array_fill_keys(array_keys(AI_AN_CATEGORIES), 0); $byType = [];
        foreach ($cnt->fetchAll(PDO::FETCH_ASSOC) as $r) { $byCat[$r['category']] += (int)$r['n']; $byType[$r['type']] = ($byType[$r['type']] ?? 0) + (int)$r['n']; }
        foreach (['category' => AI_AN_CATEGORIES, 'type' => AI_AN_TYPES] as $k => $allowed) if (!empty($get[$k])) {
            if (!isset($allowed[$get[$k]])) ai_pj_fail(422, "$k inválido");
            $w[] = "$k=?"; $args[] = $get[$k];
        }
        if (isset($get['class_id']) && $get['class_id'] !== '') { $w[] = 'class_id=?'; $args[] = (int)$get['class_id']; }
        $page = ai_ds_page($get);
        $st = $pdo->prepare("SELECT * FROM aiimg_annotations WHERE " . implode(' AND ', $w) . " ORDER BY image_sha256, id LIMIT " . (AI_DS_PAGE + 1) . " OFFSET " . ($page * AI_DS_PAGE));
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return ['annotations' => array_map('ai_an_row_public', array_slice($rows, 0, AI_DS_PAGE)), 'more' => count($rows) > AI_DS_PAGE, 'page' => $page,
                'counts' => ['category' => $byCat, 'type' => $byType], 'can_annotate' => ai_pj_can($c['home'] ?? ['caps' => []], 'annotate') && (bool)$c['home'],
                'can_review' => (bool)$c['home'] && ai_pj_can($c['home'], 'review')];
    }

    case 'an_doc': {   // ?dataset_id&image → documento canónico (todas as revisões actuais da imagem, incluindo rejeitadas)
        $c = ai_ds_ctx($pdo, (int)($get['dataset_id'] ?? 0), $uid, $isAdmin);
        $sha = (string)($get['image'] ?? '');
        if (!ai_an_sha($sha)) ai_pj_fail(422, 'image: SHA-256');
        $dim = ai_pj_row($pdo, "SELECT width, height FROM aiimg_an_images WHERE sha256=?", [$sha]);
        $cur = ai_an_current($pdo, $c['id'], $sha);
        if (!$dim || !$cur) ai_pj_fail(404, 'Sem anotações para esta imagem neste dataset');
        $minor = max(array_map(fn($r) => (int)$r['schema_minor'], $cur));
        $name = ai_pj_row($pdo, "SELECT i.name FROM aiimg_items i JOIN aiimg_ds_members m ON m.item_id=i.id JOIN aiimg_ds_versions v ON v.id=m.version_id WHERE v.dataset_id=? AND i.sha256=? LIMIT 1", [$c['id'], $sha]);
        $doc = ['format' => AI_AN_FORMAT, 'schema_version' => AI_AN_MAJOR . '.' . max($minor, AI_AN_MINOR),
                'image' => array_filter(['sha256' => $sha, 'width' => (int)$dim['width'], 'height' => (int)$dim['height'], 'name' => ($name['name'] ?? '') !== '' ? $name['name'] : null], fn($x) => $x !== null),
                'annotations' => array_values(array_map(fn($r) => json_decode($r['data_json'], true), $cur))];
        return ['document' => $doc, 'sha256' => hash('sha256', ai_an_doc_json($doc))];
    }

    case 'an_history': {   // ?dataset_id&id → todas as revisões
        $c = ai_ds_ctx($pdo, (int)($get['dataset_id'] ?? 0), $uid, $isAdmin);
        $st = $pdo->prepare("SELECT * FROM aiimg_annotations WHERE dataset_id=? AND uid=? ORDER BY revision");
        $st->execute([$c['id'], (string)($get['id'] ?? '')]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) ai_pj_fail(404, 'Anotação não encontrada');
        return ['id' => $rows[0]['uid'], 'revisions' => array_map(fn($r) => ai_an_row_public($r) + ['by' => $r['created_by'] ? $uname($r['created_by']) : null], $rows)];
    }
    }
    ai_pj_fail(400, 'Acção desconhecida');
    return [];
}
