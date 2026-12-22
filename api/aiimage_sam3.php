<?php
// AI Image — SAM 3 (PK schema 25): segmentação assistida no Annotation Studio e em lote. O PK NUNCA corre o modelo: cria pedidos de inferência do
// Model Runtime (aiimg_mr_cmds, tarefa `segment` do pacote assinado pksam3) ou trabalhos `pksam3.batch` do Job Manager, e lê os resultados.
//   • sam_models     GET   modelos SAM 3 aprovados + servidores (estado, VRAM) + política do dataset
//   • sam_segment    POST  {version_id, sha256, server_id, model_id?, version?, prompts[], session?, threshold?, bench?} → {run_id, cmd_id}
//   • sam_poll       GET   ?run_id → {status, annotations[] (pré-visualização, ainda NÃO gravadas), timing}
//   • sam_cancel     POST  {run_id}   • sam_session_close POST {run_id|session, server_id…}
//   • sam_commit     POST  {run_id, ids?} → grava como PROPOSTAS (origin model, status pending) com an_put; a política explícita pode validar
//   • sam_policy_get / sam_policy_set  política de validação automática por dataset (só quem tem «rever»)
//   • sam_metrics    GET   latência e recursos por servidor/modelo (execuções reais + medições «bench»)
//   • sam_batch_create / sam_batches / sam_batch_import   segmentação em lote (milhares de imagens) com importação por fragmentos
// Regras: nada se valida em silêncio (só pessoa ou política explícita de um dataset, aplicada como o utilizador que a definiu e só se ele ainda
// puder rever); o PK revalida cada proposta com o validador do formato; as anotações só se gravam pelas acções an_*; nada se apaga.

const AI_SAM_PKG = 'pksam3';
const AI_SAM_ACTIONS = ['sam_models', 'sam_segment', 'sam_poll', 'sam_cancel', 'sam_session_close', 'sam_commit', 'sam_policy_get', 'sam_policy_set', 'sam_metrics',
                        'sam_batch_create', 'sam_batches', 'sam_batch_import'];
const AI_SAM_GET = ['sam_models', 'sam_poll', 'sam_policy_get', 'sam_metrics', 'sam_batches'];
const AI_SAM_OPEN_RUNS = 8;           // pedidos por resolver, por utilizador
const AI_SAM_MAX_IMAGES = 100000;
const AI_SAM_KINDS = ['text', 'exemplar', 'points', 'box'];
const AI_SAM_BATCH_KINDS = ['text', 'exemplar', 'box'];

function ai_sam_schema(PDO $pdo): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        foreach (["CREATE TABLE IF NOT EXISTS aiimg_sam_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, kind TEXT NOT NULL, user_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL,
                image_sha TEXT NOT NULL, server_id INT NOT NULL, model_id TEXT NOT NULL, model_version TEXT NOT NULL, cmd_id INT NULL, session TEXT NULL, status TEXT NOT NULL, prompts_json TEXT NOT NULL,
                result_json TEXT NULL, n_ann INT NULL, total_ms REAL NULL, embed_ms REAL NULL, prompt_ms REAL NULL, e2e_ms REAL NULL, cache_hit INT NULL, cold INT NULL, vram_mb INT NULL, error TEXT NULL,
                committed_json TEXT NULL, created_ms INT NOT NULL, created_at TEXT NOT NULL, ended_at TEXT NULL)",
                "CREATE TABLE IF NOT EXISTS aiimg_sam_policy (dataset_id INT PRIMARY KEY, auto_validate INT NOT NULL, min_conf REAL NOT NULL, class_ids_json TEXT NULL, approver_id INT NOT NULL, note TEXT NULL, updated_at TEXT NOT NULL)",
                "CREATE TABLE IF NOT EXISTS aiimg_sam_batches (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, name TEXT NOT NULL,
                model_id TEXT NOT NULL, model_version TEXT NOT NULL, config_json TEXT NOT NULL, prompts_json TEXT NOT NULL, status TEXT NOT NULL, job_uuid TEXT NULL, summary_json TEXT NULL, imported_json TEXT NULL,
                error TEXT NULL, created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)"] as $q) $pdo->exec($q);
        return;
    }
    $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_sam_runs (id BIGINT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, kind VARCHAR(12) NOT NULL, user_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL,
        image_sha CHAR(64) NOT NULL, server_id INT NOT NULL, model_id VARCHAR(64) NOT NULL, model_version VARCHAR(32) NOT NULL, cmd_id BIGINT NULL, session VARCHAR(64) NULL, status VARCHAR(10) NOT NULL,
        prompts_json TEXT NOT NULL, result_json MEDIUMTEXT NULL, n_ann INT NULL, total_ms DOUBLE NULL, embed_ms DOUBLE NULL, prompt_ms DOUBLE NULL, e2e_ms DOUBLE NULL, cache_hit TINYINT NULL, cold TINYINT NULL,
        vram_mb INT NULL, error VARCHAR(600) NULL, committed_json TEXT NULL, created_ms BIGINT NOT NULL, created_at DATETIME NOT NULL, ended_at DATETIME NULL,
        UNIQUE KEY uk_uuid (uuid), INDEX idx_user (user_id, status), INDEX idx_srv (server_id, model_id, kind, id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_sam_policy (dataset_id INT PRIMARY KEY, auto_validate TINYINT NOT NULL, min_conf DOUBLE NOT NULL, class_ids_json VARCHAR(2000) NULL, approver_id INT NOT NULL,
        note VARCHAR(300) NULL, updated_at DATETIME NOT NULL) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_sam_batches (id INT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, name VARCHAR(160) NOT NULL,
        model_id VARCHAR(64) NOT NULL, model_version VARCHAR(32) NOT NULL, config_json TEXT NOT NULL, prompts_json TEXT NOT NULL, status VARCHAR(8) NOT NULL, job_uuid CHAR(36) NULL, summary_json TEXT NULL,
        imported_json TEXT NULL, error VARCHAR(500) NULL, created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE KEY uk_uuid (uuid), INDEX idx_ds (dataset_id)) $o");
}

// ── regras puras (testadas em tests/aiimage/test_sam3.php) ──
function ai_sam_num($v): ?float { return (is_int($v) || is_float($v)) && is_finite((float)$v) ? (float)$v : null; }

// Prompts do browser → forma enviada ao agente; $classes = ids da ontologia do dataset. Lança AiPjError 422.
function ai_sam_clean_prompts($ps, ?array $classes, array $kinds = AI_SAM_KINDS, ?array $dims = null): array {
    if (!is_array($ps) || !array_is_list($ps) || !$ps || count($ps) > 16) ai_pj_fail(422, 'prompts: 1–16');
    $out = [];
    foreach ($ps as $i => $p) {
        if (!is_array($p) || !in_array($p['kind'] ?? null, $kinds, true)) ai_pj_fail(422, "prompts[$i].kind: " . implode(', ', $kinds));
        $cid = $p['class_id'] ?? null;
        if (!is_int($cid) || ($classes !== null && !isset($classes[$cid]))) ai_pj_fail(422, "prompts[$i].class_id: escolhe uma classe da ontologia do dataset");
        $o = ['kind' => $p['kind'], 'class_id' => $cid];
        if (isset($p['text']) && $p['text'] !== '') {
            $t = trim((string)$p['text']);
            if ($t === '' || mb_strlen($t) > 200) ai_pj_fail(422, "prompts[$i].text: 1–200 caracteres");
            $o['text'] = $t;
        }
        foreach (['points' => 64, 'boxes' => 64] as $k => $mx) {
            if (!isset($p[$k])) continue;
            if (!is_array($p[$k]) || !array_is_list($p[$k]) || count($p[$k]) > $mx) ai_pj_fail(422, "prompts[$i].$k: máx. $mx");
            foreach ($p[$k] as $q) {
                if (!is_array($q)) ai_pj_fail(422, "prompts[$i].$k: itens inválidos");
                if ($k === 'points') {
                    $x = ai_sam_num($q['x'] ?? null); $y = ai_sam_num($q['y'] ?? null);
                    if ($x === null || $y === null || ($dims && ($x < 0 || $y < 0 || $x > $dims[0] || $y > $dims[1]))) ai_pj_fail(422, "prompts[$i].points: coordenadas inválidas ou fora da imagem");
                    $o['points'][] = ['x' => $x, 'y' => $y, 'label' => !empty($q['label']) ? 1 : 0];
                } else {
                    $b = $q['box'] ?? null;
                    if (!is_array($b) || count($b) !== 4 || in_array(null, array_map('ai_sam_num', $b), true)) ai_pj_fail(422, "prompts[$i].boxes: box = [x1,y1,x2,y2]");
                    $b = array_map('floatval', array_values($b));
                    if ($b[2] <= $b[0] || $b[3] <= $b[1]) ai_pj_fail(422, "prompts[$i].boxes: caixa sem área");
                    if ($dims) $b = array_map('floatval', [max(0, $b[0]), max(0, $b[1]), min($dims[0], $b[2]), min($dims[1], $b[3])]);
                    $o['boxes'][] = ['box' => $b, 'label' => array_key_exists('label', $q) && empty($q['label']) ? 0 : 1];
                }
            }
        }
        $k = $o['kind'];
        if ($k === 'text' && !isset($o['text'])) ai_pj_fail(422, "prompts[$i]: o prompt de texto precisa de text");
        if ($k === 'points' && !array_filter($o['points'] ?? [], fn($q) => $q['label'])) ai_pj_fail(422, "prompts[$i]: pelo menos um ponto positivo");
        if ($k === 'box' && count($o['boxes'] ?? []) !== 1) ai_pj_fail(422, "prompts[$i]: o prompt box leva exactamente uma caixa");
        if ($k === 'exemplar' && !array_filter($o['boxes'] ?? [], fn($q) => $q['label']) && !isset($o['text'])) ai_pj_fail(422, "prompts[$i]: o exemplo precisa de uma caixa positiva ou de texto");
        $out[] = $o;
    }
    return $out;
}

// Proposta vinda do agente → anotação do formato (ou null). NUNCA confia em origin/status/autor/revisão do agente.
function ai_sam_sanitize(array $a, string $sha, ?array $classes): ?array {
    if (($a['type'] ?? null) !== 'mask' || !isset($a['class']['id']) || !is_array($a['mask'] ?? null) || !isset($a['id']) || !is_string($a['id'])) return null;
    if (!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $a['id'])) return null;
    if ($classes !== null && !isset($classes[(int)$a['class']['id']])) return null;
    $m = $a['mask'];
    if (($m['encoding'] ?? '') !== 'rle' || !is_array($m['counts'] ?? null)) return null;   // o agente só envia RLE inline (cabe no resultado)
    $o = ['id' => $a['id'], 'image' => $sha, 'type' => 'mask', 'class' => ['id' => (int)$a['class']['id']], 'mask' => ['encoding' => 'rle', 'size' => array_values((array)($m['size'] ?? [])), 'counts' => array_values($m['counts'])],
          'origin' => 'model', 'status' => 'pending'];
    if (isset($a['bbox']) && is_array($a['bbox'])) $o['bbox'] = array_intersect_key($a['bbox'], array_flip(['x', 'y', 'w', 'h']));
    $mod = is_array($a['model'] ?? null) ? $a['model'] : [];
    $o['model'] = array_filter(['name' => 'sam3', 'version' => mb_substr((string)($mod['version'] ?? ''), 0, 32) ?: '0', 'ref' => isset($mod['ref']) ? mb_substr((string)$mod['ref'], 0, 200) : null,
                                'run_id' => isset($mod['run_id']) ? mb_substr((string)$mod['run_id'], 0, 64) : null], fn($x) => $x !== null);
    if (isset($a['confidence']) && ai_sam_num($a['confidence']) !== null) $o['confidence'] = max(0.0, min(1.0, (float)$a['confidence']));
    if (is_array($a['attributes'] ?? null)) $o['attributes'] = array_intersect_key($a['attributes'], ['sam3_prompt' => 1]);
    return $o;
}

// Política explícita de validação automática: devolve true se a proposta se pode validar sem uma pessoa.
function ai_sam_policy_allows(?array $pol, array $ann): bool {
    if (!$pol || empty($pol['auto_validate'])) return false;
    $c = $ann['confidence'] ?? null;
    if ($c === null || (float)$c < (float)$pol['min_conf']) return false;
    $cls = $pol['class_ids'] ?? null;
    return !$cls || in_array((int)($ann['class']['id'] ?? -1), array_map('intval', $cls), true);
}

function ai_sam_pct(array $v, float $q): ?float {
    if (!$v) return null;
    sort($v);
    return round($v[(int)min(count($v) - 1, round($q * (count($v) - 1)))], 1);
}

// ── acesso ──
function ai_sam_model(PDO $pdo, string $mid, string $ver): array {
    $v = ai_mr_version($pdo, $mid, $ver);
    if (!$v) ai_pj_fail(404, 'Modelo não registado');
    if ($v['status'] !== 'approved') ai_pj_fail(409, 'A versão do modelo não está aprovada (aprovar = aceitar a licença)');
    $m = json_decode($v['manifest'], true) ?: [];
    if (($m['entry']['package'] ?? '') !== AI_SAM_PKG || !in_array('segment', $m['tasks'] ?? [], true)) ai_pj_fail(422, 'O modelo não é um adaptador SAM 3 (pacote ' . AI_SAM_PKG . ')');
    return $m;
}
function ai_sam_policy(PDO $pdo, int $did): ?array {
    $r = ai_pj_row($pdo, "SELECT * FROM aiimg_sam_policy WHERE dataset_id=?", [$did]);
    return $r ? ['auto_validate' => (bool)$r['auto_validate'], 'min_conf' => (float)$r['min_conf'], 'class_ids' => $r['class_ids_json'] ? json_decode($r['class_ids_json'], true) : null,
                 'approver_id' => (int)$r['approver_id'], 'note' => $r['note'], 'updated_at' => $r['updated_at']] : null;
}
function ai_sam_run(PDO $pdo, string $uuid, int $uid, bool $isAdmin): array {
    $r = ai_pj_row($pdo, "SELECT * FROM aiimg_sam_runs WHERE uuid=?", [$uuid]);
    if (!$r || ((int)$r['user_id'] !== $uid && !$isAdmin)) ai_pj_fail(404, 'Pedido não encontrado');
    return $r;
}
function ai_sam_mr(PDO $pdo, array $names, int $uid, bool $isAdmin, array $in): array {
    return ai_mr_api($pdo, 'mr_cmd', 'POST', $uid, $isAdmin, $in, [], $names);
}

// Valida o resultado do agente, guarda as propostas e as medições (uma só vez).
function ai_sam_settle(PDO $pdo, array $run, array $names): array {
    if ($run['status'] !== 'queued' || !$run['cmd_id']) return $run;
    $c = ai_pj_row($pdo, "SELECT * FROM aiimg_mr_cmds WHERE id=?", [(int)$run['cmd_id']]);
    if (!$c) return $run;
    $now = ai_pj_now();
    if ($c['status'] === 'failed') {
        $pdo->prepare("UPDATE aiimg_sam_runs SET status='failed', error=?, ended_at=? WHERE id=? AND status='queued'")->execute([mb_substr((string)$c['error'], 0, 600), $now, $run['id']]);
        return ai_pj_row($pdo, "SELECT * FROM aiimg_sam_runs WHERE id=?", [$run['id']]);
    }
    if ($c['status'] !== 'done') return $run;
    $res = json_decode((string)$c['result_json'], true) ?: [];
    $out = is_array($res['output'] ?? null) ? $res['output'] : [];
    $d = ai_pj_row($pdo, "SELECT * FROM aiimg_datasets WHERE id=?", [(int)$run['dataset_id']]);
    $classes = $d ? ai_an_classes($d) : null;
    $anns = [];
    foreach (is_array($out['annotations'] ?? null) ? $out['annotations'] : [] as $a)
        if (is_array($a) && ($s = ai_sam_sanitize($a, $run['image_sha'], $classes))) $anns[] = $s;
    $w = (int)($out['image']['width'] ?? 0); $h = (int)($out['image']['height'] ?? 0);
    if ($anns && $w > 0 && $h > 0) {   // o validador do formato decide (dimensões, RLE, classes); o que não passa não chega ao utilizador
        $good = [];
        foreach ($anns as $a) {
            $r = ai_an_validate_doc(['format' => 'pk-aiimage-annotation', 'schema_version' => '1.0', 'image' => ['sha256' => $run['image_sha'], 'width' => $w, 'height' => $h], 'annotations' => [$a]],
                                    ['classes' => $classes, 'mode' => 'input', 'require_meta' => false]);
            if ($r['ok']) $good[] = $a;
        }
        $anns = $good;
    } else $anns = [];
    $t = is_array($out['timing'] ?? null) ? $out['timing'] : [];
    $status = !empty($out['cancelled']) ? 'cancelled' : 'done';
    $e2e = round(microtime(true) * 1000 - (float)$run['created_ms'], 1);
    $pdo->prepare("UPDATE aiimg_sam_runs SET status=?, result_json=?, n_ann=?, total_ms=?, embed_ms=?, prompt_ms=?, e2e_ms=?, cache_hit=?, cold=?, vram_mb=?, ended_at=? WHERE id=? AND status='queued'")
        ->execute([$status, ai_ds_json(['annotations' => $anns, 'image' => ['width' => $w, 'height' => $h], 'dropped' => (int)($out['dropped'] ?? 0), 'cache' => $out['cache'] ?? null]),
                   count($anns), $t['total_ms'] ?? null, $t['embed_ms'] ?? null, $t['prompt_ms'] ?? null, $e2e,
                   !empty($t['cache_hit']) ? 1 : 0, !empty($res['cold_start']) ? 1 : 0, isset($out['vram_mb']) ? (int)$out['vram_mb'] : null, $now, $run['id']]);
    return ai_pj_row($pdo, "SELECT * FROM aiimg_sam_runs WHERE id=?", [$run['id']]);
}

function ai_sam_pol_public(?array $p, array $names): ?array {
    return $p ? ['auto_validate' => $p['auto_validate'], 'min_conf' => $p['min_conf'], 'class_ids' => $p['class_ids'], 'approver' => $names[$p['approver_id']] ?? null, 'note' => $p['note'], 'updated_at' => $p['updated_at']] : null;
}

// Aplica a política do dataset às anotações recém-gravadas: valida como o aprovador da política, se ele ainda puder rever (senão ficam por validar).
function ai_sam_apply_policy(PDO $pdo, int $did, array $saved, array $anns, array $names, array $store): array {
    $pol = ai_sam_policy($pdo, $did);
    if (!$pol || !$pol['auto_validate']) return [];
    $byId = [];
    foreach ($anns as $a) $byId[$a['id']] = $a;
    $items = [];
    foreach ($saved as $s) {
        $a = $byId[$s['id']] ?? null;
        if ($a && $s['status'] === 'created' && ai_sam_policy_allows($pol, $a))
            $items[] = ['id' => $s['id'], 'revision' => (int)$s['revision'], 'decision' => 'validate', 'note' => 'Política SAM 3: confiança ≥ ' . $pol['min_conf'] . ($pol['note'] ? ' — ' . mb_substr($pol['note'], 0, 200) : '')];
    }
    if (!$items) return [];
    try {
        ai_an_api($pdo, 'an_review', 'POST', $pol['approver_id'], false, $names, ['dataset_id' => $did, 'items' => $items], [], $store);
    } catch (Throwable $e) { return []; }   // o aprovador já não pode rever (ou outra falha): ficam todas por validar
    return array_column($items, 'id');
}

// Documento de anotação com as propostas escolhidas → an_put (só propostas: origin model, pending).
function ai_sam_put(PDO $pdo, array $S, string $sha, array $anns, array $dim, int $uid, bool $isAdmin, array $names, array $store, array $opt = []): array {
    $doc = ['format' => 'pk-aiimage-annotation', 'schema_version' => '1.0', 'image' => ['sha256' => $sha, 'width' => $dim[0], 'height' => $dim[1]], 'annotations' => array_values($anns)];
    $r = ai_an_api($pdo, 'an_put', 'POST', $uid, $isAdmin, $names, ['dataset_id' => (int)$S['dataset_id'], 'document' => $doc], [], $store, $opt);
    $auto = ai_sam_apply_policy($pdo, (int)$S['dataset_id'], $r['annotations'] ?? [], $anns, $names, $store);
    return ['saved' => $r['annotations'] ?? [], 'auto_validated' => $auto, 'warnings' => $r['warnings'] ?? []];
}

function ai_sam_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps): array {
    if (!in_array($action, AI_SAM_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = in_array($action, AI_SAM_GET, true) ? $get : $in;
    $store = $deps['store'] ?? [];
    $now = ai_pj_now();
    switch ($action) {
    case 'sam_models': {
        $models = [];
        foreach ($pdo->query("SELECT * FROM aiimg_mr_versions WHERE status='approved' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $m = json_decode($v['manifest'], true) ?: [];
            if (($m['entry']['package'] ?? '') !== AI_SAM_PKG || !in_array('segment', $m['tasks'] ?? [], true)) continue;
            $models[] = ['model_id' => $v['model_id'], 'version' => $v['version'], 'name' => $m['name'] ?? $v['model_id'], 'license' => $m['license'] ?? null,
                         'kinds' => ['text', 'exemplar', 'points', 'box'], 'vram_mb' => $m['requirements']['vram_mb'] ?? null];
        }
        $servers = [];
        if ($models) foreach ($pdo->query("SELECT id, name, owner_id, last_seen, runtime_json FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $rt = $s['runtime_json'] ? (json_decode($s['runtime_json'], true) ?: []) : [];
            if (!in_array('modelrt', (array)($rt['features'] ?? []), true) || !ai_mr_can_infer($pdo, $s, $uid, $isAdmin)) continue;
            $st = [];
            foreach (($rt['modelrt']['models'] ?? []) as $mm)
                foreach ($models as $m) if ($mm['id'] === $m['model_id'] && $mm['version'] === $m['version']) $st[$m['model_id'] . '@' . $m['version']] = ['state' => $mm['state'], 'vram_mb' => $mm['vram_mb'] ?? null, 'installed' => !empty($mm['installed']), 'load_s' => $mm['load_s'] ?? null];
            $servers[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'last_seen' => $s['last_seen'], 'models' => $st, 'gpus' => $rt['modelrt']['gpus'] ?? []];
        }
        $pol = null;
        if (!empty($P['dataset_id'])) { $c = ai_ds_ctx($pdo, (int)$P['dataset_id'], $uid, $isAdmin); $pol = ai_sam_pol_public(ai_sam_policy($pdo, $c['id']), $names); }
        return ['models' => $models, 'servers' => $servers, 'policy' => $pol];
    }
    case 'sam_segment': {   // {version_id, sha256, server_id, model_id?, version?, prompts, session?, threshold?, mask_threshold?, max_results?, multimask?, bench?}
        [$S, $it] = ai_as_scope($pdo, $P, $uid, $isAdmin, 'annotate');
        $did = (int)$S['dataset_id'];
        $c = ai_ds_ctx($pdo, $did, $uid, $isAdmin);
        $mid = (string)($P['model_id'] ?? ''); $ver = (string)($P['version'] ?? '');
        if ($mid === '' || $ver === '') {   // por omissão: o SAM 3 aprovado mais recente
            foreach ($pdo->query("SELECT model_id, version FROM aiimg_mr_versions WHERE status='approved' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $v)
                if (($m = json_decode((string)(ai_mr_version($pdo, $v['model_id'], $v['version'])['manifest'] ?? '{}'), true)) && ($m['entry']['package'] ?? '') === AI_SAM_PKG) { $mid = $v['model_id']; $ver = $v['version']; break; }
            if ($mid === '') ai_pj_fail(404, 'Não há nenhum modelo SAM 3 aprovado (Models → «Novo modelo SAM 3»)');
        }
        ai_sam_model($pdo, $mid, $ver);
        $open = ai_pj_row($pdo, "SELECT COUNT(*) n FROM aiimg_sam_runs WHERE user_id=? AND status='queued'", [$uid]);
        if ((int)$open['n'] >= AI_SAM_OPEN_RUNS) ai_pj_fail(429, 'Demasiados pedidos SAM 3 por resolver: espera ou cancela alguns');
        $dimRow = ai_pj_row($pdo, "SELECT width, height FROM aiimg_an_images WHERE sha256=?", [$it['sha256']]);
        $dims = $dimRow ? [(int)$dimRow['width'], (int)$dimRow['height']] : null;
        $prompts = ai_sam_clean_prompts($P['prompts'] ?? null, ai_an_classes($c['d']), AI_SAM_KINDS, $dims);
        $sid = isset($P['session']) && preg_match('/^[A-Za-z0-9_.:-]{1,48}$/', (string)$P['session']) ? 'u' . $uid . '-' . $P['session'] : null;
        $uuid = ai_io_uuid();
        $inputs = ['image' => ['sha256' => $it['sha256']], 'prompts' => $prompts, 'request_id' => $uuid, 'run_id' => $uuid];
        if ($sid) $inputs['session'] = $sid;
        foreach (['threshold' => [0, 1], 'mask_threshold' => [0, 1]] as $k => [$lo, $hi])
            if (isset($P[$k]) && ai_sam_num($P[$k]) !== null) $inputs[$k] = max($lo, min($hi, (float)$P[$k]));
        if (isset($P['max_results'])) $inputs['max_results'] = max(1, min(500, (int)$P['max_results']));
        if (!empty($P['multimask'])) $inputs['multimask'] = true;
        $r = ai_sam_mr($pdo, $names, $uid, $isAdmin, ['op' => 'infer', 'server_id' => (int)($P['server_id'] ?? 0), 'model_id' => $mid, 'version' => $ver,
                    'params' => ['task' => 'segment', 'inputs' => $inputs, 'auto_load' => true, 'timeout' => 300]]);
        $pdo->prepare("INSERT INTO aiimg_sam_runs (uuid, kind, user_id, dataset_id, version_id, image_sha, server_id, model_id, model_version, cmd_id, session, status, prompts_json, created_ms, created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,'queued',?,?,?)")
            ->execute([$uuid, !empty($P['bench']) ? 'bench' : 'interactive', $uid, $did, (int)$S['id'], $it['sha256'], (int)$P['server_id'], $mid, $ver, (int)$r['id'], $sid, ai_ds_json($prompts), (int)round(microtime(true) * 1000), $now]);
        return ['ok' => true, 'run_id' => $uuid, 'cmd_id' => (int)$r['id'], 'model' => ['id' => $mid, 'version' => $ver]];
    }
    case 'sam_poll': {
        $run = ai_sam_settle($pdo, ai_sam_run($pdo, (string)($P['run_id'] ?? ''), $uid, $isAdmin), $names);
        $o = ['run_id' => $run['uuid'], 'status' => $run['status'], 'error' => $run['error'], 'server_id' => (int)$run['server_id']];
        if ($run['status'] === 'queued') {   // estado do pedido no agente (para o utilizador saber se está a carregar o modelo)
            $c = ai_pj_row($pdo, "SELECT status, progress FROM aiimg_mr_cmds WHERE id=?", [(int)$run['cmd_id']]);
            $o['cmd'] = $c ? ['status' => $c['status'], 'progress' => $c['progress']] : null;
        }
        if (in_array($run['status'], ['done', 'cancelled'], true) && $run['result_json']) {
            $r = json_decode($run['result_json'], true) ?: [];
            $o += ['annotations' => $r['annotations'] ?? [], 'image' => $r['image'] ?? null, 'dropped' => $r['dropped'] ?? 0, 'committed' => $run['committed_json'] ? json_decode($run['committed_json'], true) : [],
                   'timing' => ['total_ms' => $run['total_ms'] !== null ? (float)$run['total_ms'] : null, 'embed_ms' => $run['embed_ms'] !== null ? (float)$run['embed_ms'] : null, 'prompt_ms' => $run['prompt_ms'] !== null ? (float)$run['prompt_ms'] : null,
                              'e2e_ms' => $run['e2e_ms'] !== null ? (float)$run['e2e_ms'] : null, 'cache_hit' => (bool)$run['cache_hit'], 'cold_start' => (bool)$run['cold'], 'vram_mb' => $run['vram_mb'] !== null ? (int)$run['vram_mb'] : null]];
        }
        return $o;
    }
    case 'sam_cancel': {
        $run = ai_sam_run($pdo, (string)($P['run_id'] ?? ''), $uid, $isAdmin);
        if ($run['status'] !== 'queued') return ['ok' => true, 'status' => $run['status']];
        $c = ai_pj_row($pdo, "SELECT id, status FROM aiimg_mr_cmds WHERE id=?", [(int)$run['cmd_id']]);
        if ($c && $c['status'] === 'queued') $pdo->prepare("UPDATE aiimg_mr_cmds SET status='failed', error='cancelado', ended_at=? WHERE id=? AND status='queued'")->execute([$now, $c['id']]);
        else try { ai_sam_mr($pdo, $names, $uid, $isAdmin, ['op' => 'infer', 'server_id' => (int)$run['server_id'], 'model_id' => $run['model_id'], 'version' => $run['model_version'],
                    'params' => ['task' => 'session', 'inputs' => ['op' => 'cancel', 'request_id' => $run['uuid']], 'auto_load' => false, 'timeout' => 30]]); } catch (AiPjError $e) {}
        $pdo->prepare("UPDATE aiimg_sam_runs SET status='cancelled', ended_at=? WHERE id=? AND status='queued'")->execute([$now, $run['id']]);
        return ['ok' => true, 'status' => 'cancelled'];
    }
    case 'sam_session_close': {   // liberta a cache de embeddings desta sessão do estúdio (opcional: expira sozinha)
        $run = ai_sam_run($pdo, (string)($P['run_id'] ?? ''), $uid, $isAdmin);
        if (!$run['session']) return ['ok' => true];
        try { ai_sam_mr($pdo, $names, $uid, $isAdmin, ['op' => 'infer', 'server_id' => (int)$run['server_id'], 'model_id' => $run['model_id'], 'version' => $run['model_version'],
                    'params' => ['task' => 'session', 'inputs' => ['op' => 'close', 'session' => $run['session']], 'auto_load' => false, 'timeout' => 30]]); } catch (AiPjError $e) {}
        return ['ok' => true];
    }
    case 'sam_commit': {   // {run_id, ids?: [..]} — grava como propostas por validar (ou valida pela política explícita do dataset)
        $run = ai_sam_run($pdo, (string)($P['run_id'] ?? ''), $uid, $isAdmin);
        if ((int)$run['user_id'] !== $uid) ai_pj_fail(403, 'Só quem pediu a segmentação a pode gravar');
        $run = ai_sam_settle($pdo, $run, $names);
        if (!in_array($run['status'], ['done'], true) || !$run['result_json']) ai_pj_fail(409, 'A segmentação ainda não terminou');
        [$S, $it] = ai_as_scope($pdo, ['version_id' => $run['version_id'], 'sha256' => $run['image_sha']], $uid, $isAdmin, 'annotate');
        $r = json_decode($run['result_json'], true) ?: [];
        $done = $run['committed_json'] ? json_decode($run['committed_json'], true) : [];
        $want = isset($P['ids']) && is_array($P['ids']) ? array_map('strval', $P['ids']) : null;
        $pick = [];
        foreach ($r['annotations'] ?? [] as $a) {
            if (in_array($a['id'], $done, true) || ($want !== null && !in_array($a['id'], $want, true))) continue;
            $pick[] = $a;
        }
        if (!$pick) ai_pj_fail(422, 'Nada para gravar (já gravadas ou nenhuma seleccionada)');
        $w = (int)($r['image']['width'] ?? 0); $h = (int)($r['image']['height'] ?? 0);
        $res = ai_sam_put($pdo, $S, $run['image_sha'], $pick, [$w, $h], $uid, $isAdmin, $names, $store);
        $ids = array_column($pick, 'id');
        $pdo->prepare("UPDATE aiimg_sam_runs SET committed_json=? WHERE id=?")->execute([ai_ds_json(array_merge($done, $ids)), $run['id']]);
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'sam3.commit', 'dataset:' . $S['dataset_id'], ['run' => $run['uuid'], 'saved' => count($ids), 'auto_validated' => count($res['auto_validated']), 'model' => $run['model_id'] . ' ' . $run['model_version']]);
        return ['ok' => true] + $res;
    }
    case 'sam_policy_get': {
        $c = ai_ds_ctx($pdo, (int)($P['dataset_id'] ?? 0), $uid, $isAdmin);
        return ['policy' => ai_sam_pol_public(ai_sam_policy($pdo, $c['id']), $names), 'can_set' => in_array('review', $c['caps'], true), 'classes' => $c['d'] ? (ai_an_classes($c['d']) ?? (object)[]) : (object)[]];
    }
    case 'sam_policy_set': {   // {dataset_id, auto_validate, min_conf, class_ids?, note?} — só com «rever»; fica registada em nome de quem a define
        $c = ai_ds_ctx($pdo, (int)($P['dataset_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'review', $uid, 'sam_policy_set');
        $on = !empty($P['auto_validate']);
        $min = ai_sam_num($P['min_conf'] ?? 0.9);
        if ($min === null || $min < 0.5 || $min > 1) ai_pj_fail(422, 'min_conf: entre 0,5 e 1');
        $cls = null;
        if (!empty($P['class_ids'])) {
            $cl = ai_an_classes($c['d']) ?? [];
            if (!is_array($P['class_ids'])) ai_pj_fail(422, 'class_ids: lista');
            $cls = array_values(array_unique(array_map('intval', $P['class_ids'])));
            foreach ($cls as $x) if (!isset($cl[$x])) ai_pj_fail(422, "class_ids: a classe $x não existe no dataset");
        }
        $note = mb_substr(trim((string)($P['note'] ?? '')), 0, 300);
        $pdo->prepare("DELETE FROM aiimg_sam_policy WHERE dataset_id=?")->execute([$c['id']]);
        $pdo->prepare("INSERT INTO aiimg_sam_policy (dataset_id, auto_validate, min_conf, class_ids_json, approver_id, note, updated_at) VALUES (?,?,?,?,?,?,?)")
            ->execute([$c['id'], $on ? 1 : 0, $min, $cls ? ai_ds_json($cls) : null, $uid, $note ?: null, $now]);
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'sam3.policy', 'dataset:' . $c['id'], ['auto_validate' => $on, 'min_conf' => $min, 'classes' => $cls]);
        return ['ok' => true, 'policy' => ai_sam_pol_public(ai_sam_policy($pdo, $c['id']), $names)];
    }
    case 'sam_metrics': {   // latência e recursos por servidor e modelo (últimas 500 execuções concluídas de cada tipo)
        $rows = $pdo->query("SELECT server_id, model_id, model_version, kind, total_ms, embed_ms, prompt_ms, e2e_ms, cache_hit, cold, vram_mb, status FROM aiimg_sam_runs WHERE status IN ('done','failed') ORDER BY id DESC LIMIT 4000")->fetchAll(PDO::FETCH_ASSOC);
        $g = [];
        foreach ($rows as $r) {
            $k = $r['server_id'] . '|' . $r['model_id'] . '|' . $r['model_version'] . '|' . $r['kind'];
            $e = &$g[$k];
            $e = $e ?? ['server_id' => (int)$r['server_id'], 'model_id' => $r['model_id'], 'version' => $r['model_version'], 'kind' => $r['kind'], 'n' => 0, 'failed' => 0, 'hits' => 0, 'cold' => 0, 'tot' => [], 'emb' => [], 'prm' => [], 'e2e' => [], 'cold_ms' => [], 'vram' => null];
            if ($e['n'] >= 500) { unset($e); continue; }
            $e['n']++;
            if ($r['status'] === 'failed') { $e['failed']++; unset($e); continue; }
            if ($r['total_ms'] !== null) $e['tot'][] = (float)$r['total_ms'];
            if ($r['embed_ms'] !== null && !$r['cache_hit']) $e['emb'][] = (float)$r['embed_ms'];
            if ($r['prompt_ms'] !== null) $e['prm'][] = (float)$r['prompt_ms'];
            if ($r['e2e_ms'] !== null) $e['e2e'][] = (float)$r['e2e_ms'];
            if ($r['cache_hit']) $e['hits']++;
            if ($r['cold']) { $e['cold']++; if ($r['e2e_ms'] !== null) $e['cold_ms'][] = (float)$r['e2e_ms']; }
            if ($r['vram_mb'] !== null) $e['vram'] = max((int)$e['vram'], (int)$r['vram_mb']);
            unset($e);
        }
        $srv = [];
        foreach ($pdo->query("SELECT id, name, runtime_json FROM aiimg_servers WHERE token_hash IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $s) $srv[(int)$s['id']] = $s;
        $out = [];
        foreach ($g as $e) {
            $s = $srv[$e['server_id']] ?? null;
            $rt = $s && $s['runtime_json'] ? (json_decode($s['runtime_json'], true) ?: []) : [];
            $cur = null;
            foreach (($rt['modelrt']['models'] ?? []) as $mm) if ($mm['id'] === $e['model_id'] && $mm['version'] === $e['version']) $cur = ['state' => $mm['state'], 'vram_mb' => $mm['vram_mb'] ?? null, 'load_s' => $mm['load_s'] ?? null, 'requests' => $mm['requests'] ?? null, 'errors' => $mm['errors'] ?? null];
            $inv = $rt['inventory']['gpus'] ?? ($rt['gpus'] ?? []);
            $out[] = ['server_id' => $e['server_id'], 'server' => $s['name'] ?? ('#' . $e['server_id']), 'model_id' => $e['model_id'], 'version' => $e['version'], 'kind' => $e['kind'], 'n' => $e['n'], 'failed' => $e['failed'],
                      'total_ms' => ['p50' => ai_sam_pct($e['tot'], .5), 'p95' => ai_sam_pct($e['tot'], .95)], 'embed_ms' => ['p50' => ai_sam_pct($e['emb'], .5), 'p95' => ai_sam_pct($e['emb'], .95)],
                      'prompt_ms' => ['p50' => ai_sam_pct($e['prm'], .5), 'p95' => ai_sam_pct($e['prm'], .95)], 'e2e_ms' => ['p50' => ai_sam_pct($e['e2e'], .5), 'p95' => ai_sam_pct($e['e2e'], .95)],
                      'cache_hit_rate' => $e['n'] ? round($e['hits'] / max(1, $e['n'] - $e['failed']), 3) : null, 'cold_starts' => $e['cold'], 'cold_e2e_ms' => $e['cold_ms'] ? ai_sam_pct($e['cold_ms'], .5) : null,
                      'peak_vram_mb' => $e['vram'], 'now' => $cur, 'gpus' => array_slice((array)($rt['modelrt']['gpus'] ?? []), 0, 8), 'gpu_names' => array_map(fn($x) => is_array($x) ? ($x['name'] ?? null) : null, array_slice((array)$inv, 0, 8))];
        }
        usort($out, fn($a, $b) => [$a['server'], $a['kind']] <=> [$b['server'], $b['kind']]);
        return ['metrics' => $out];
    }
    case 'sam_batch_create': {   // {version_id, model_id?, version?, prompts[] | per_image{sha: prompts[]}, shas?, server_id?, only_unannotated?, threshold?, max_results?, name?}
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        if ($S['kind'] !== 'version' || ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'O lote grava propostas numa versão de dataset (não em agregados)');
        ai_md_need($pdo, $S, 'run', $uid, 'sam_batch_create');
        ai_md_need($pdo, $S, 'annotate', $uid, 'sam_batch_create');
        $did = (int)$S['dataset_id'];
        $c = ai_ds_ctx($pdo, $did, $uid, $isAdmin);
        $mid = (string)($P['model_id'] ?? ''); $ver = (string)($P['model_version'] ?? $P['version'] ?? '');
        ai_sam_model($pdo, $mid, $ver);
        $per = null;   // prompts diferentes por imagem (ex.: as caixas do Grounding DINO de cada uma) → define também o subconjunto
        if (isset($P['per_image'])) {
            if (!is_array($P['per_image']) || !$P['per_image'] || count($P['per_image']) > AI_EX_SHAS_MAX) ai_pj_fail(422, 'per_image: 1–' . AI_EX_SHAS_MAX . ' imagens');
            $per = [];
            foreach ($P['per_image'] as $sha => $ps) $per[(string)$sha] = ai_sam_clean_prompts($ps, ai_an_classes($c['d']), AI_SAM_BATCH_KINDS);
            $prompts = [['kind' => 'box', 'per_image' => count($per)]];
        } else $prompts = ai_sam_clean_prompts($P['prompts'] ?? null, ai_an_classes($c['d']), AI_SAM_BATCH_KINDS);
        $only = $per ?? (isset($P['shas']) ? array_flip(ai_ex_shas($P['shas'])) : null);
        if (empty($deps['store']['put']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
        $skip = [];
        if (!empty($P['only_unannotated'])) foreach ($pdo->query("SELECT DISTINCT image_sha256 FROM aiimg_annotations WHERE dataset_id=$did AND is_current=1 AND status<>'rejected'")->fetchAll(PDO::FETCH_COLUMN) as $x) $skip[$x] = 1;
        $uuid = ai_io_uuid();
        $shas = []; $items = []; $manifest = ''; $after = 0;
        do {
            [$rows, $after] = ai_md_items($pdo, $S, $after, 2000);
            foreach ($rows as $r) {
                if (isset($shas[$r['sha256']]) || isset($skip[$r['sha256']]) || ($only !== null && !isset($only[$r['sha256']]))) continue;
                $shas[$r['sha256']] = (int)$r['size'];
                $items[] = ai_ds_json(['sha256' => $r['sha256'], 'prompts' => $per[$r['sha256']] ?? $prompts]);
            }
        } while ($after !== null && count($shas) < AI_SAM_MAX_IMAGES);
        if (!$shas) ai_pj_fail(422, 'Âmbito sem imagens para segmentar');
        foreach ($shas as $sha => $size) $manifest .= ai_ds_json(['path' => $sha, 'sha256' => $sha, 'size' => $size]) . "\n";
        $cfg = ['backend' => in_array($P['backend'] ?? 'transformers', ['transformers', 'official'], true) ? ($P['backend'] ?? 'transformers') : 'transformers', 'dtype' => in_array($P['dtype'] ?? 'bf16', ['bf16', 'fp16', 'fp32'], true) ? ($P['dtype'] ?? 'bf16') : 'bf16',
                'threshold' => max(0.0, min(1.0, (float)($P['threshold'] ?? 0.5))), 'mask_threshold' => max(0.0, min(1.0, (float)($P['mask_threshold'] ?? 0.5)))];
        $spec = ai_ds_json(['format' => 'pksam3-batch/1', 'run' => $uuid, 'model' => ['id' => $mid, 'version' => $ver], 'config' => $cfg, 'max_results' => max(1, min(500, (int)($P['max_results'] ?? 100))),
                            'scope' => ['kind' => 'version', 'id' => (int)$S['id'], 'name' => $S['name']]]);
        $pre = "sam3/batches/$uuid";
        ai_emb_put($deps, 'ai-datasets', "$pre/images.jsonl", $manifest, 'application/x-ndjson');
        ai_emb_put($deps, 'ai-derived', "$pre/request/spec.json", $spec, 'application/json');
        ai_emb_put($deps, 'ai-derived', "$pre/request/items.jsonl", implode("\n", $items) . "\n", 'application/x-ndjson');
        $jr = ($deps['job'])(['uuid' => $uuid, 'type' => AI_SAM_PKG . '.batch', 'name' => mb_substr('SAM 3: ' . $S['name'], 0, 80), 'params' => (object)[],
                              'inputs' => [['kind' => 's3', 'ref' => "ai-datasets/$pre/images.jsonl", 'name' => 'imagens'], ['kind' => 's3', 'ref' => "ai-derived/$pre/request/", 'name' => 'pedido']],
                              'outputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/out/", 'name' => 'propostas']],
                              'server_id' => !empty($P['server_id']) ? (int)$P['server_id'] : null, 'category' => 'batch', 'timeout' => 2 * 86400]);
        $name = mb_substr(trim((string)($P['name'] ?? '')) ?: ($S['name'] . ' · SAM 3'), 0, 160);
        $pdo->prepare("INSERT INTO aiimg_sam_batches (uuid, project_id, dataset_id, version_id, name, model_id, model_version, config_json, prompts_json, status, job_uuid, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,'queued',?,?,?,?)")
            ->execute([$uuid, $S['project_id'], $did, (int)$S['id'], $name, $mid, $ver, ai_ds_json($cfg), ai_ds_json($prompts), $uuid, $uid, $now, $now]);
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'sam3.batch', 'version:' . $S['id'], ['images' => count($shas), 'prompts' => count($prompts), 'model' => "$mid $ver"]);
        return ['ok' => true, 'uuid' => $uuid, 'images' => count($shas), 'warning' => $jr['warning'] ?? null];
    }
    case 'sam_batches': {
        $vis = ai_pj_visible($pdo, $uid, $isAdmin);
        if (!$vis) return ['batches' => []];
        $in_ = implode(',', array_map('intval', array_keys($vis)));
        $rows = $pdo->query("SELECT * FROM aiimg_sam_batches WHERE project_id IN ($in_) ORDER BY id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$b) {
            if ($b['status'] === 'queued' && !empty($deps['job_status'])) {
                $done = ai_emb_done(($deps['job_status'])($b['job_uuid']));
                if ($done !== null) {
                    $run = $done ? ai_emb_get_json($deps, "sam3/batches/{$b['uuid']}/out/run.json") : null;
                    $ok = $done && $run && ($run['format'] ?? '') === 'pksam3-batch/1';
                    $pdo->prepare("UPDATE aiimg_sam_batches SET status=?, summary_json=?, error=?, updated_at=? WHERE id=?")
                        ->execute([$ok ? 'ready' : 'failed', $ok ? ai_ds_json(array_intersect_key($run, array_flip(['images', 'proposals', 'failed', 'complete', 'seconds', 'stats', 'shards', 'items', 'package']))) : null, $ok ? null : ($done ? 'resultado em falta' : 'a tarefa não terminou com sucesso'), $now, $b['id']]);
                    $b = ai_pj_row($pdo, "SELECT * FROM aiimg_sam_batches WHERE id=?", [$b['id']]);
                }
            }
        }
        unset($b);
        return ['batches' => array_map(fn($b) => ['uuid' => $b['uuid'], 'name' => $b['name'], 'dataset_id' => (int)$b['dataset_id'], 'version_id' => (int)$b['version_id'], 'model' => $b['model_id'] . ' ' . $b['model_version'], 'status' => $b['status'],
            'prompts' => json_decode($b['prompts_json'], true), 'summary' => $b['summary_json'] ? json_decode($b['summary_json'], true) : null, 'imported' => $b['imported_json'] ? json_decode($b['imported_json'], true) : null,
            'error' => $b['error'], 'by' => $names[$b['created_by']] ?? null, 'created_at' => $b['created_at']], $rows)];
    }
    case 'sam_batch_import': {   // {uuid, shard} — importa UM fragmento de propostas (≤ algumas centenas de imagens); o browser repete até acabar
        $b = ai_pj_row($pdo, "SELECT * FROM aiimg_sam_batches WHERE uuid=?", [(string)($P['uuid'] ?? '')]);
        if (!$b) ai_pj_fail(404, 'Lote não encontrado');
        [$S] = [ai_md_scope($pdo, ['version_id' => (int)$b['version_id']], $uid, $isAdmin)];
        ai_md_need($pdo, $S, 'annotate', $uid, 'sam_batch_import');
        if ($b['status'] !== 'ready') ai_pj_fail(409, 'O lote ainda não terminou');
        if (empty($deps['lines'])) ai_pj_fail(409, 'Armazenamento (MinIO) indisponível');
        $sum = json_decode((string)$b['summary_json'], true) ?: [];
        $shard = (int)($P['shard'] ?? -1);
        if (!in_array($shard, array_map('intval', $sum['shards'] ?? []), true)) ai_pj_fail(422, 'Fragmento inexistente neste lote');
        $imp = $b['imported_json'] ? json_decode($b['imported_json'], true) : ['shards' => [], 'saved' => 0, 'auto_validated' => 0, 'skipped' => 0, 'errors' => []];
        if (in_array($shard, $imp['shards'], true)) return ['ok' => true, 'already' => true, 'imported' => $imp];
        $c = ai_ds_ctx($pdo, (int)$b['dataset_id'], $uid, $isAdmin);
        $classes = ai_an_classes($c['d']);
        $docs = [];
        $rc = ($deps['lines'])('ai-derived', sprintf("sam3/batches/%s/out/proposals-%05d.jsonl", $b['uuid'], $shard), function (array $d) use (&$docs) { if (count($docs) < 1000) $docs[] = $d; });
        if ($rc !== true) ai_pj_fail(502, 'Fragmento ilegível: ' . (is_string($rc) ? $rc : 'em falta'));
        foreach ($docs as $d) {
            $sha = (string)($d['sha256'] ?? '');
            if (!preg_match('/^[0-9a-f]{64}$/', $sha)) continue;
            $cur = ai_an_current($pdo, (int)$b['dataset_id'], $sha);
            $anns = [];
            foreach ((array)($d['annotations'] ?? []) as $a) if (is_array($a) && ($s = ai_sam_sanitize($a, $sha, $classes)) && !isset($cur[$s['id']])) $anns[] = $s;
            if (!$anns) { $imp['skipped']++; continue; }
            try {
                $res = ai_sam_put($pdo, $S, $sha, $anns, [(int)$d['width'], (int)$d['height']], $uid, $isAdmin, $names, $store);
                $imp['saved'] += count($res['saved']); $imp['auto_validated'] += count($res['auto_validated']);
            } catch (Throwable $e) { $imp['skipped']++; if (count($imp['errors']) < 5) $imp['errors'][] = substr($sha, 0, 8) . ': ' . mb_substr($e->getMessage(), 0, 160); }
        }
        $imp['shards'][] = $shard;
        $pdo->prepare("UPDATE aiimg_sam_batches SET imported_json=?, updated_at=? WHERE id=?")->execute([ai_ds_json($imp), $now, $b['id']]);
        ai_pj_audit($pdo, $uid, (int)$b['project_id'], 'sam3.batch_import', 'dataset:' . $b['dataset_id'], ['batch' => $b['uuid'], 'shard' => $shard, 'saved' => $imp['saved'], 'auto_validated' => $imp['auto_validated']]);
        return ['ok' => true, 'imported' => $imp];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
}
