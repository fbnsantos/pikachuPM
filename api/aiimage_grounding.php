<?php
// AI Image — Grounding DINO (PK schema 26): detecção open-vocabulary (frases em linguagem natural → caixas) no Annotation Studio e em lote.
// O PK NUNCA corre o modelo: cria pedidos de inferência do Model Runtime (aiimg_mr_cmds, tarefa `detect` do pacote assinado pkgrounding) ou
// trabalhos `pkgrounding.batch` do Job Manager, e lê os resultados.
//   • gd_models     GET   modelos Grounding DINO aprovados + servidores (estado, VRAM) + modelos SAM 3 disponíveis
//   • gd_detect     POST  {version_id, sha256, server_id, model_id?, version?, prompts:[{text,class_id}], box_threshold?, text_threshold?, nms_iou?, max_results?, bench?} → {run_id}
//   • gd_poll       GET   ?run_id → {status, annotations[] (pré-visualização, ainda NÃO gravadas), timing}
//   • gd_cancel     POST  {run_id}
//   • gd_commit     POST  {run_id, ids?} → grava como PROPOSTAS (origin model, status pending) com an_put — NUNCA se validam automaticamente
//   • gd_to_sam     POST  {run_id, ids?, server_id?, …} → pedido SAM 3 (tarefa segment) que usa as caixas detectadas como prompts `box`; o resto segue por sam_poll/sam_commit
//   • gd_metrics    GET   latência e recursos por servidor/modelo
//   • gd_batch_create / gd_batches / gd_batch_import   detecção em lote (milhares de imagens) com importação por fragmentos
// Regras: as detecções são sempre propostas automáticas separadas das anotações humanas (origin model, status pending); não existe política de validação
// automática para o Grounding DINO — só uma pessoa com «rever» valida (an_review); o PK revalida cada caixa com o validador do formato e nunca confia no agente;
// cada previsão regista modelo, versão, prompt, parâmetros e confiança; as anotações só se gravam pelas acções an_*; nada se apaga.

const AI_GD_PKG = 'pkgrounding';
const AI_GD_ACTIONS = ['gd_models', 'gd_detect', 'gd_poll', 'gd_cancel', 'gd_commit', 'gd_to_sam', 'gd_metrics', 'gd_batch_create', 'gd_batches', 'gd_batch_import'];
const AI_GD_GET = ['gd_models', 'gd_poll', 'gd_metrics', 'gd_batches'];
const AI_GD_OPEN_RUNS = 8;
const AI_GD_MAX_IMAGES = 100000;
const AI_GD_TO_SAM_MAX = 16;

function ai_gd_schema(PDO $pdo): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        foreach (["CREATE TABLE IF NOT EXISTS aiimg_gd_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, kind TEXT NOT NULL, user_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL,
                image_sha TEXT NOT NULL, server_id INT NOT NULL, model_id TEXT NOT NULL, model_version TEXT NOT NULL, cmd_id INT NULL, status TEXT NOT NULL, prompts_json TEXT NOT NULL, options_json TEXT NULL,
                result_json TEXT NULL, n_ann INT NULL, total_ms REAL NULL, e2e_ms REAL NULL, cold INT NULL, vram_mb INT NULL, error TEXT NULL, committed_json TEXT NULL, created_ms INT NOT NULL, created_at TEXT NOT NULL, ended_at TEXT NULL)",
                "CREATE TABLE IF NOT EXISTS aiimg_gd_batches (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, name TEXT NOT NULL,
                model_id TEXT NOT NULL, model_version TEXT NOT NULL, config_json TEXT NOT NULL, prompts_json TEXT NOT NULL, status TEXT NOT NULL, job_uuid TEXT NULL, summary_json TEXT NULL, imported_json TEXT NULL,
                error TEXT NULL, created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)"] as $q) $pdo->exec($q);
        return;
    }
    $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_gd_runs (id BIGINT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, kind VARCHAR(12) NOT NULL, user_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL,
        image_sha CHAR(64) NOT NULL, server_id INT NOT NULL, model_id VARCHAR(64) NOT NULL, model_version VARCHAR(32) NOT NULL, cmd_id BIGINT NULL, status VARCHAR(10) NOT NULL,
        prompts_json TEXT NOT NULL, options_json TEXT NULL, result_json MEDIUMTEXT NULL, n_ann INT NULL, total_ms DOUBLE NULL, e2e_ms DOUBLE NULL, cold TINYINT NULL, vram_mb INT NULL, error VARCHAR(600) NULL,
        committed_json TEXT NULL, created_ms BIGINT NOT NULL, created_at DATETIME NOT NULL, ended_at DATETIME NULL,
        UNIQUE KEY uk_uuid (uuid), INDEX idx_user (user_id, status), INDEX idx_srv (server_id, model_id, kind, id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_gd_batches (id INT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, name VARCHAR(160) NOT NULL,
        model_id VARCHAR(64) NOT NULL, model_version VARCHAR(32) NOT NULL, config_json TEXT NOT NULL, prompts_json TEXT NOT NULL, status VARCHAR(8) NOT NULL, job_uuid CHAR(36) NULL, summary_json TEXT NULL,
        imported_json TEXT NULL, error VARCHAR(500) NULL, created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE KEY uk_uuid (uuid), INDEX idx_ds (dataset_id)) $o");
}

// ── regras puras (testadas em tests/aiimage/test_grounding.php) ──
// Frases do browser → [{text, class_id}] (minúsculas, sem pontos: o modelo recebe «a. b.»). $classes = ids da ontologia do dataset. Lança AiPjError 422.
function ai_gd_clean_prompts($ps, ?array $classes): array {
    if (!is_array($ps) || !array_is_list($ps) || !$ps || count($ps) > 32) ai_pj_fail(422, 'prompts: 1–32 frases');
    $out = []; $seen = []; $len = 0;
    foreach ($ps as $i => $p) {
        if (!is_array($p)) ai_pj_fail(422, "prompts[$i]: objecto {text, class_id}");
        $t = mb_strtolower(trim(preg_replace('/\s+/u', ' ', trim((string)($p['text'] ?? ''))), " ."));
        if ($t === '' || mb_strlen($t) > 100 || str_contains($t, '.')) ai_pj_fail(422, "prompts[$i].text: 1–100 caracteres, sem pontos");
        $cid = $p['class_id'] ?? null;
        if (!is_int($cid) || ($classes !== null && !isset($classes[$cid]))) ai_pj_fail(422, "prompts[$i].class_id: escolhe uma classe da ontologia do dataset");
        if (isset($seen[$t])) ai_pj_fail(422, "prompts[$i]: frase repetida «$t»");
        $seen[$t] = 1; $len += mb_strlen($t) + 2;
        $out[] = ['text' => $t, 'class_id' => $cid];
    }
    if ($len > 800) ai_pj_fail(422, 'prompts: texto total demasiado longo (máx. 800 caracteres; o modelo lê no máximo 256 tokens)');
    return $out;
}

function ai_gd_opts(array $P): array {
    $o = [];
    foreach (['box_threshold' => [0.01, 0.99], 'text_threshold' => [0.01, 0.99], 'nms_iou' => [0.1, 1.0]] as $k => [$lo, $hi])
        if (isset($P[$k]) && ai_sam_num($P[$k]) !== null) $o[$k] = max($lo, min($hi, (float)$P[$k]));
    if (isset($P['max_results'])) $o['max_results'] = max(1, min(500, (int)$P['max_results']));
    return $o;
}

// Caixa devolvida pelo agente → proposta (ou null). Nunca confia no agente: origin/status/modelo são decididos aqui; a caixa tem de ser finita, com área e dentro da imagem.
function ai_gd_sanitize(array $a, string $sha, ?array $classes, ?array $dim = null): ?array {
    if (($a['type'] ?? null) !== 'bbox' || !isset($a['class']['id']) || !is_array($a['bbox'] ?? null) || !isset($a['id']) || !is_string($a['id'])) return null;
    if (!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $a['id'])) return null;
    if ($classes !== null && !isset($classes[(int)$a['class']['id']])) return null;
    $b = [];
    foreach (['x', 'y', 'w', 'h'] as $k) { $v = ai_sam_num($a['bbox'][$k] ?? null); if ($v === null) return null; $b[$k] = $v; }
    if ($b['x'] < 0 || $b['y'] < 0 || $b['w'] < 1 || $b['h'] < 1) return null;
    if ($dim && ($b['x'] + $b['w'] > $dim[0] + 0.01 || $b['y'] + $b['h'] > $dim[1] + 0.01)) return null;
    $o = ['id' => $a['id'], 'image' => $sha, 'type' => 'bbox', 'class' => ['id' => (int)$a['class']['id']], 'bbox' => $b, 'origin' => 'model', 'status' => 'pending'];
    $mod = is_array($a['model'] ?? null) ? $a['model'] : [];
    $o['model'] = array_filter(['name' => 'grounding-dino', 'version' => mb_substr((string)($mod['version'] ?? ''), 0, 32) ?: '0', 'ref' => isset($mod['ref']) ? mb_substr((string)$mod['ref'], 0, 200) : null,
                                'run_id' => isset($mod['run_id']) ? mb_substr((string)$mod['run_id'], 0, 64) : null], fn($x) => $x !== null);
    if (isset($a['confidence']) && ai_sam_num($a['confidence']) !== null) $o['confidence'] = max(0.0, min(1.0, (float)$a['confidence']));
    if (is_array($a['attributes'] ?? null)) {
        $at = [];
        foreach (['gd_prompt', 'gd_phrase'] as $k) if (isset($a['attributes'][$k]) && is_string($a['attributes'][$k])) $at[$k] = mb_substr($a['attributes'][$k], 0, 200);
        if ($at) $o['attributes'] = $at;
    }
    $g = $a['ext']['grounding'] ?? null;
    if (is_array($g)) {   // parâmetros usados (só números e o nome do backend)
        $e = [];
        foreach (['box_threshold', 'text_threshold', 'nms_iou'] as $k) if (ai_sam_num($g[$k] ?? null) !== null) $e[$k] = (float)$g[$k];
        if (isset($g['backend']) && is_string($g['backend'])) $e['backend'] = mb_substr($g['backend'], 0, 24);
        if ($e) $o['ext'] = ['grounding' => $e];
    }
    return $o;
}

// Detecções escolhidas → prompts `box` do SAM 3 (uma caixa positiva por prompt, na classe da detecção). Máx. AI_GD_TO_SAM_MAX por pedido.
function ai_gd_boxes_to_sam(array $anns): array {
    $out = [];
    foreach (array_slice($anns, 0, AI_GD_TO_SAM_MAX) as $a) {
        $b = $a['bbox'] ?? null;
        if (!is_array($b)) continue;
        $out[] = ['kind' => 'box', 'class_id' => (int)$a['class']['id'], 'boxes' => [['box' => [(float)$b['x'], (float)$b['y'], (float)$b['x'] + (float)$b['w'], (float)$b['y'] + (float)$b['h']], 'label' => 1]]];
    }
    return $out;
}

// ── acesso ──
function ai_gd_model(PDO $pdo, string $mid, string $ver): array {
    $v = ai_mr_version($pdo, $mid, $ver);
    if (!$v) ai_pj_fail(404, 'Modelo não registado');
    if ($v['status'] !== 'approved') ai_pj_fail(409, 'A versão do modelo não está aprovada (aprovar = aceitar a licença)');
    $m = json_decode($v['manifest'], true) ?: [];
    if (($m['entry']['package'] ?? '') !== AI_GD_PKG || !in_array('detect', $m['tasks'] ?? [], true)) ai_pj_fail(422, 'O modelo não é um adaptador Grounding DINO (pacote ' . AI_GD_PKG . ')');
    return $m;
}
function ai_gd_run(PDO $pdo, string $uuid, int $uid, bool $isAdmin): array {
    $r = ai_pj_row($pdo, "SELECT * FROM aiimg_gd_runs WHERE uuid=?", [$uuid]);
    if (!$r || ((int)$r['user_id'] !== $uid && !$isAdmin)) ai_pj_fail(404, 'Pedido não encontrado');
    return $r;
}
function ai_gd_mr(PDO $pdo, array $names, int $uid, bool $isAdmin, array $in): array {
    return ai_mr_api($pdo, 'mr_cmd', 'POST', $uid, $isAdmin, $in, [], $names);
}

// Valida o resultado do agente, guarda as propostas e as medições (uma só vez).
function ai_gd_settle(PDO $pdo, array $run, array $names): array {
    if ($run['status'] !== 'queued' || !$run['cmd_id']) return $run;
    $c = ai_pj_row($pdo, "SELECT * FROM aiimg_mr_cmds WHERE id=?", [(int)$run['cmd_id']]);
    if (!$c) return $run;
    $now = ai_pj_now();
    if ($c['status'] === 'failed') {
        $pdo->prepare("UPDATE aiimg_gd_runs SET status='failed', error=?, ended_at=? WHERE id=? AND status='queued'")->execute([mb_substr((string)$c['error'], 0, 600), $now, $run['id']]);
        return ai_pj_row($pdo, "SELECT * FROM aiimg_gd_runs WHERE id=?", [$run['id']]);
    }
    if ($c['status'] !== 'done') return $run;
    $res = json_decode((string)$c['result_json'], true) ?: [];
    $out = is_array($res['output'] ?? null) ? $res['output'] : [];
    $d = ai_pj_row($pdo, "SELECT * FROM aiimg_datasets WHERE id=?", [(int)$run['dataset_id']]);
    $classes = $d ? ai_an_classes($d) : null;
    $w = (int)($out['image']['width'] ?? 0); $h = (int)($out['image']['height'] ?? 0);
    $anns = [];
    if ($w > 0 && $h > 0)
        foreach (is_array($out['annotations'] ?? null) ? $out['annotations'] : [] as $a)
            if (is_array($a) && ($s = ai_gd_sanitize($a, $run['image_sha'], $classes, [$w, $h]))) {
                $r = ai_an_validate_doc(['format' => 'pk-aiimage-annotation', 'schema_version' => '1.0', 'image' => ['sha256' => $run['image_sha'], 'width' => $w, 'height' => $h], 'annotations' => [$s]],
                                        ['classes' => $classes, 'mode' => 'input', 'require_meta' => false]);
                if ($r['ok']) $anns[] = $s;   // o validador do formato decide; o que não passa não chega ao utilizador
            }
    $t = is_array($out['timing'] ?? null) ? $out['timing'] : [];
    $status = !empty($out['cancelled']) ? 'cancelled' : 'done';
    $e2e = round(microtime(true) * 1000 - (float)$run['created_ms'], 1);
    $pdo->prepare("UPDATE aiimg_gd_runs SET status=?, result_json=?, n_ann=?, total_ms=?, e2e_ms=?, cold=?, vram_mb=?, ended_at=? WHERE id=? AND status='queued'")
        ->execute([$status, ai_ds_json(['annotations' => $anns, 'image' => ['width' => $w, 'height' => $h], 'dropped' => (int)($out['dropped'] ?? 0), 'unmatched' => (int)($out['unmatched'] ?? 0), 'caption' => mb_substr((string)($out['caption'] ?? ''), 0, 900)]),
                   count($anns), $t['total_ms'] ?? null, $e2e, !empty($res['cold_start']) ? 1 : 0, isset($out['vram_mb']) ? (int)$out['vram_mb'] : null, $now, $run['id']]);
    return ai_pj_row($pdo, "SELECT * FROM aiimg_gd_runs WHERE id=?", [$run['id']]);
}

// Documento de anotação com as propostas escolhidas → an_put. Só propostas (origin model, pending): sem validação automática.
function ai_gd_put(PDO $pdo, array $S, string $sha, array $anns, array $dim, int $uid, bool $isAdmin, array $names, array $store): array {
    $doc = ['format' => 'pk-aiimage-annotation', 'schema_version' => '1.0', 'image' => ['sha256' => $sha, 'width' => $dim[0], 'height' => $dim[1]], 'annotations' => array_values($anns)];
    $r = ai_an_api($pdo, 'an_put', 'POST', $uid, $isAdmin, $names, ['dataset_id' => (int)$S['dataset_id'], 'document' => $doc], [], $store);
    return ['saved' => $r['annotations'] ?? [], 'warnings' => $r['warnings'] ?? []];
}

function ai_gd_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps): array {
    if (!in_array($action, AI_GD_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = in_array($action, AI_GD_GET, true) ? $get : $in;
    $store = $deps['store'] ?? [];
    $now = ai_pj_now();
    switch ($action) {
    case 'gd_models': {
        $models = []; $sam = [];
        foreach ($pdo->query("SELECT * FROM aiimg_mr_versions WHERE status='approved' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $m = json_decode($v['manifest'], true) ?: [];
            $pk = $m['entry']['package'] ?? '';
            if ($pk === AI_GD_PKG && in_array('detect', $m['tasks'] ?? [], true))
                $models[] = ['model_id' => $v['model_id'], 'version' => $v['version'], 'name' => $m['name'] ?? $v['model_id'], 'license' => $m['license'] ?? null, 'vram_mb' => $m['requirements']['vram_mb'] ?? null];
            elseif ($pk === AI_SAM_PKG && in_array('segment', $m['tasks'] ?? [], true))
                $sam[] = ['model_id' => $v['model_id'], 'version' => $v['version'], 'name' => $m['name'] ?? $v['model_id']];
        }
        $servers = [];
        if ($models) foreach ($pdo->query("SELECT id, name, owner_id, last_seen, runtime_json FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $rt = $s['runtime_json'] ? (json_decode($s['runtime_json'], true) ?: []) : [];
            if (!in_array('modelrt', (array)($rt['features'] ?? []), true) || !ai_mr_can_infer($pdo, $s, $uid, $isAdmin)) continue;
            $st = [];
            foreach (($rt['modelrt']['models'] ?? []) as $mm)
                foreach (array_merge($models, $sam) as $m) if ($mm['id'] === $m['model_id'] && $mm['version'] === $m['version']) $st[$m['model_id'] . '@' . $m['version']] = ['state' => $mm['state'], 'vram_mb' => $mm['vram_mb'] ?? null, 'installed' => !empty($mm['installed']), 'load_s' => $mm['load_s'] ?? null];
            $servers[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'last_seen' => $s['last_seen'], 'models' => $st, 'gpus' => $rt['modelrt']['gpus'] ?? []];
        }
        return ['models' => $models, 'sam_models' => $sam, 'servers' => $servers];
    }
    case 'gd_detect': {   // {version_id, sha256, server_id, model_id?, version?, prompts, box_threshold?, text_threshold?, nms_iou?, max_results?, bench?}
        [$S, $it] = ai_as_scope($pdo, $P, $uid, $isAdmin, 'annotate');
        $did = (int)$S['dataset_id'];
        $c = ai_ds_ctx($pdo, $did, $uid, $isAdmin);
        $mid = (string)($P['model_id'] ?? ''); $ver = (string)($P['version'] ?? '');
        if ($mid === '' || $ver === '') {   // por omissão: o Grounding DINO aprovado mais recente
            foreach ($pdo->query("SELECT model_id, version FROM aiimg_mr_versions WHERE status='approved' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $v)
                if (($m = json_decode((string)(ai_mr_version($pdo, $v['model_id'], $v['version'])['manifest'] ?? '{}'), true)) && ($m['entry']['package'] ?? '') === AI_GD_PKG) { $mid = $v['model_id']; $ver = $v['version']; break; }
            if ($mid === '') ai_pj_fail(404, 'Não há nenhum modelo Grounding DINO aprovado (Models → «Novo modelo Grounding DINO»)');
        }
        ai_gd_model($pdo, $mid, $ver);
        $open = ai_pj_row($pdo, "SELECT COUNT(*) n FROM aiimg_gd_runs WHERE user_id=? AND status='queued'", [$uid]);
        if ((int)$open['n'] >= AI_GD_OPEN_RUNS) ai_pj_fail(429, 'Demasiados pedidos Grounding DINO por resolver: espera ou cancela alguns');
        $prompts = ai_gd_clean_prompts($P['prompts'] ?? null, ai_an_classes($c['d']));
        $opts = ai_gd_opts($P);
        $uuid = ai_io_uuid();
        $inputs = ['image' => ['sha256' => $it['sha256']], 'prompts' => $prompts, 'request_id' => $uuid, 'run_id' => $uuid] + $opts;
        $r = ai_gd_mr($pdo, $names, $uid, $isAdmin, ['op' => 'infer', 'server_id' => (int)($P['server_id'] ?? 0), 'model_id' => $mid, 'version' => $ver,
                    'params' => ['task' => 'detect', 'inputs' => $inputs, 'auto_load' => true, 'timeout' => 300]]);
        $pdo->prepare("INSERT INTO aiimg_gd_runs (uuid, kind, user_id, dataset_id, version_id, image_sha, server_id, model_id, model_version, cmd_id, status, prompts_json, options_json, created_ms, created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,'queued',?,?,?,?)")
            ->execute([$uuid, !empty($P['bench']) ? 'bench' : 'interactive', $uid, $did, (int)$S['id'], $it['sha256'], (int)$P['server_id'], $mid, $ver, (int)$r['id'], ai_ds_json($prompts), ai_ds_json((object)$opts), (int)round(microtime(true) * 1000), $now]);
        return ['ok' => true, 'run_id' => $uuid, 'cmd_id' => (int)$r['id'], 'model' => ['id' => $mid, 'version' => $ver]];
    }
    case 'gd_poll': {
        $run = ai_gd_settle($pdo, ai_gd_run($pdo, (string)($P['run_id'] ?? ''), $uid, $isAdmin), $names);
        $o = ['run_id' => $run['uuid'], 'status' => $run['status'], 'error' => $run['error'], 'server_id' => (int)$run['server_id']];
        if ($run['status'] === 'queued') {
            $c = ai_pj_row($pdo, "SELECT status, progress FROM aiimg_mr_cmds WHERE id=?", [(int)$run['cmd_id']]);
            $o['cmd'] = $c ? ['status' => $c['status'], 'progress' => $c['progress']] : null;
        }
        if (in_array($run['status'], ['done', 'cancelled'], true) && $run['result_json']) {
            $r = json_decode($run['result_json'], true) ?: [];
            $o += ['annotations' => $r['annotations'] ?? [], 'image' => $r['image'] ?? null, 'dropped' => $r['dropped'] ?? 0, 'unmatched' => $r['unmatched'] ?? 0, 'caption' => $r['caption'] ?? null,
                   'committed' => $run['committed_json'] ? json_decode($run['committed_json'], true) : [],
                   'timing' => ['total_ms' => $run['total_ms'] !== null ? (float)$run['total_ms'] : null, 'e2e_ms' => $run['e2e_ms'] !== null ? (float)$run['e2e_ms'] : null, 'cold_start' => (bool)$run['cold'], 'vram_mb' => $run['vram_mb'] !== null ? (int)$run['vram_mb'] : null]];
        }
        return $o;
    }
    case 'gd_cancel': {
        $run = ai_gd_run($pdo, (string)($P['run_id'] ?? ''), $uid, $isAdmin);
        if ($run['status'] !== 'queued') return ['ok' => true, 'status' => $run['status']];
        $c = ai_pj_row($pdo, "SELECT id, status FROM aiimg_mr_cmds WHERE id=?", [(int)$run['cmd_id']]);
        if ($c && $c['status'] === 'queued') $pdo->prepare("UPDATE aiimg_mr_cmds SET status='failed', error='cancelado', ended_at=? WHERE id=? AND status='queued'")->execute([$now, $c['id']]);
        else try { ai_gd_mr($pdo, $names, $uid, $isAdmin, ['op' => 'infer', 'server_id' => (int)$run['server_id'], 'model_id' => $run['model_id'], 'version' => $run['model_version'],
                    'params' => ['task' => 'session', 'inputs' => ['op' => 'cancel', 'request_id' => $run['uuid']], 'auto_load' => false, 'timeout' => 30]]); } catch (AiPjError $e) {}
        $pdo->prepare("UPDATE aiimg_gd_runs SET status='cancelled', ended_at=? WHERE id=? AND status='queued'")->execute([$now, $run['id']]);
        return ['ok' => true, 'status' => 'cancelled'];
    }
    case 'gd_commit': {   // {run_id, ids?: [..]} — grava como propostas por validar; nunca valida
        $run = ai_gd_run($pdo, (string)($P['run_id'] ?? ''), $uid, $isAdmin);
        if ((int)$run['user_id'] !== $uid) ai_pj_fail(403, 'Só quem pediu a detecção a pode gravar');
        $run = ai_gd_settle($pdo, $run, $names);
        if ($run['status'] !== 'done' || !$run['result_json']) ai_pj_fail(409, 'A detecção ainda não terminou');
        [$S] = ai_as_scope($pdo, ['version_id' => $run['version_id'], 'sha256' => $run['image_sha']], $uid, $isAdmin, 'annotate');
        $r = json_decode($run['result_json'], true) ?: [];
        $done = $run['committed_json'] ? json_decode($run['committed_json'], true) : [];
        $want = isset($P['ids']) && is_array($P['ids']) ? array_map('strval', $P['ids']) : null;
        $pick = [];
        foreach ($r['annotations'] ?? [] as $a) {
            if (in_array($a['id'], $done, true) || ($want !== null && !in_array($a['id'], $want, true))) continue;
            $pick[] = $a;
        }
        if (!$pick) ai_pj_fail(422, 'Nada para gravar (já gravadas ou nenhuma seleccionada)');
        $res = ai_gd_put($pdo, $S, $run['image_sha'], $pick, [(int)($r['image']['width'] ?? 0), (int)($r['image']['height'] ?? 0)], $uid, $isAdmin, $names, $store);
        $ids = array_column($pick, 'id');
        $pdo->prepare("UPDATE aiimg_gd_runs SET committed_json=? WHERE id=?")->execute([ai_ds_json(array_merge($done, $ids)), $run['id']]);
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'gd.commit', 'dataset:' . $S['dataset_id'], ['run' => $run['uuid'], 'saved' => count($ids), 'model' => $run['model_id'] . ' ' . $run['model_version']]);
        return ['ok' => true] + $res;
    }
    case 'gd_to_sam': {   // {run_id, ids?, server_id?, model_id?, version?, threshold?, mask_threshold?} — caixas detectadas → prompts `box` do SAM 3
        $run = ai_gd_run($pdo, (string)($P['run_id'] ?? ''), $uid, $isAdmin);
        if ((int)$run['user_id'] !== $uid) ai_pj_fail(403, 'Só quem pediu a detecção a pode usar como prompts');
        $run = ai_gd_settle($pdo, $run, $names);
        if ($run['status'] !== 'done' || !$run['result_json']) ai_pj_fail(409, 'A detecção ainda não terminou');
        if (!function_exists('ai_sam_api')) ai_pj_fail(409, 'SAM 3 indisponível neste PK');
        $r = json_decode($run['result_json'], true) ?: [];
        $want = isset($P['ids']) && is_array($P['ids']) ? array_map('strval', $P['ids']) : null;
        $pick = array_values(array_filter($r['annotations'] ?? [], fn($a) => $want === null || in_array($a['id'], $want, true)));
        usort($pick, fn($a, $b) => ($b['confidence'] ?? 0) <=> ($a['confidence'] ?? 0));
        if (count($pick) > AI_GD_TO_SAM_MAX) ai_pj_fail(422, 'Selecciona no máximo ' . AI_GD_TO_SAM_MAX . ' detecções por pedido ao SAM 3');
        $prompts = ai_gd_boxes_to_sam($pick);
        if (!$prompts) ai_pj_fail(422, 'Nenhuma detecção seleccionada');
        $sam = ['version_id' => (int)$run['version_id'], 'sha256' => $run['image_sha'], 'server_id' => (int)($P['server_id'] ?? $run['server_id']), 'prompts' => $prompts];
        foreach (['model_id', 'version', 'threshold', 'mask_threshold'] as $k) if (isset($P[$k])) $sam[$k] = $P[$k];
        $res = ai_sam_api($pdo, 'sam_segment', 'POST', $uid, $isAdmin, $names, $sam, [], $deps);   // mesmas permissões e limites do SAM 3
        [$S] = ai_as_scope($pdo, ['version_id' => $run['version_id'], 'sha256' => $run['image_sha']], $uid, $isAdmin, 'annotate');
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'gd.to_sam', 'dataset:' . $run['dataset_id'], ['gd_run' => $run['uuid'], 'sam_run' => $res['run_id'] ?? null, 'boxes' => count($prompts)]);
        return ['ok' => true, 'sam_run_id' => $res['run_id'] ?? null, 'prompts' => count($prompts)];
    }
    case 'gd_metrics': {
        $rows = $pdo->query("SELECT server_id, model_id, model_version, kind, total_ms, e2e_ms, cold, vram_mb, status FROM aiimg_gd_runs WHERE status IN ('done','failed') ORDER BY id DESC LIMIT 4000")->fetchAll(PDO::FETCH_ASSOC);
        $g = [];
        foreach ($rows as $r) {
            $k = $r['server_id'] . '|' . $r['model_id'] . '|' . $r['model_version'] . '|' . $r['kind'];
            $e = &$g[$k];
            $e = $e ?? ['server_id' => (int)$r['server_id'], 'model_id' => $r['model_id'], 'version' => $r['model_version'], 'kind' => $r['kind'], 'n' => 0, 'failed' => 0, 'cold' => 0, 'tot' => [], 'e2e' => [], 'cold_ms' => [], 'vram' => null];
            if ($e['n'] >= 500) { unset($e); continue; }
            $e['n']++;
            if ($r['status'] === 'failed') { $e['failed']++; unset($e); continue; }
            if ($r['total_ms'] !== null) $e['tot'][] = (float)$r['total_ms'];
            if ($r['e2e_ms'] !== null) $e['e2e'][] = (float)$r['e2e_ms'];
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
                      'total_ms' => ['p50' => ai_sam_pct($e['tot'], .5), 'p95' => ai_sam_pct($e['tot'], .95)], 'e2e_ms' => ['p50' => ai_sam_pct($e['e2e'], .5), 'p95' => ai_sam_pct($e['e2e'], .95)],
                      'cold_starts' => $e['cold'], 'cold_e2e_ms' => $e['cold_ms'] ? ai_sam_pct($e['cold_ms'], .5) : null, 'peak_vram_mb' => $e['vram'], 'now' => $cur,
                      'gpus' => array_slice((array)($rt['modelrt']['gpus'] ?? []), 0, 8), 'gpu_names' => array_map(fn($x) => is_array($x) ? ($x['name'] ?? null) : null, array_slice((array)$inv, 0, 8))];
        }
        usort($out, fn($a, $b) => [$a['server'], $a['kind']] <=> [$b['server'], $b['kind']]);
        return ['metrics' => $out];
    }
    case 'gd_batch_create': {   // {version_id, model_id, model_version, prompts[], server_id?, only_unannotated?, shas?, box_threshold?, text_threshold?, nms_iou?, max_results?, name?}
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        if ($S['kind'] !== 'version' || ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'O lote grava propostas numa versão de dataset (não em agregados)');
        ai_md_need($pdo, $S, 'run', $uid, 'gd_batch_create');
        ai_md_need($pdo, $S, 'annotate', $uid, 'gd_batch_create');
        $did = (int)$S['dataset_id'];
        $c = ai_ds_ctx($pdo, $did, $uid, $isAdmin);
        $mid = (string)($P['model_id'] ?? ''); $ver = (string)($P['model_version'] ?? $P['version'] ?? '');
        ai_gd_model($pdo, $mid, $ver);
        $prompts = ai_gd_clean_prompts($P['prompts'] ?? null, ai_an_classes($c['d']));
        if (empty($deps['store']['put']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
        $skip = [];
        if (!empty($P['only_unannotated'])) foreach ($pdo->query("SELECT DISTINCT image_sha256 FROM aiimg_annotations WHERE dataset_id=$did AND is_current=1 AND status<>'rejected'")->fetchAll(PDO::FETCH_COLUMN) as $x) $skip[$x] = 1;
        $only = isset($P['shas']) ? array_flip(ai_ex_shas($P['shas'])) : null;   // subconjunto explícito (sempre dentro da versão)
        $uuid = ai_io_uuid();
        $shas = []; $items = []; $manifest = ''; $after = 0;
        do {
            [$rows, $after] = ai_md_items($pdo, $S, $after, 2000);
            foreach ($rows as $r) {
                if (isset($shas[$r['sha256']]) || isset($skip[$r['sha256']]) || ($only !== null && !isset($only[$r['sha256']]))) continue;
                $shas[$r['sha256']] = (int)$r['size'];
                $items[] = ai_ds_json(['sha256' => $r['sha256']]);
            }
        } while ($after !== null && count($shas) < AI_GD_MAX_IMAGES);
        if (!$shas) ai_pj_fail(422, 'Âmbito sem imagens para analisar');
        foreach ($shas as $sha => $size) $manifest .= ai_ds_json(['path' => $sha, 'sha256' => $sha, 'size' => $size]) . "\n";
        $b = (string)($P['backend'] ?? 'transformers');
        $cfg = ['backend' => in_array($b, ['transformers', 'official'], true) ? $b : 'transformers', 'dtype' => in_array($P['dtype'] ?? 'fp32', ['fp16', 'fp32'], true) ? ($P['dtype'] ?? 'fp32') : 'fp32'] + ai_gd_opts($P);
        $spec = ai_ds_json(['format' => 'pkgrounding-batch/1', 'run' => $uuid, 'model' => ['id' => $mid, 'version' => $ver], 'config' => ['backend' => $cfg['backend'], 'dtype' => $cfg['dtype']],
                            'prompts' => $prompts, 'options' => ai_gd_opts($P), 'scope' => ['kind' => 'version', 'id' => (int)$S['id'], 'name' => $S['name']]]);
        $pre = "grounding/batches/$uuid";
        ai_emb_put($deps, 'ai-datasets', "$pre/images.jsonl", $manifest, 'application/x-ndjson');
        ai_emb_put($deps, 'ai-derived', "$pre/request/spec.json", $spec, 'application/json');
        ai_emb_put($deps, 'ai-derived', "$pre/request/items.jsonl", implode("\n", $items) . "\n", 'application/x-ndjson');
        $jr = ($deps['job'])(['uuid' => $uuid, 'type' => AI_GD_PKG . '.batch', 'name' => mb_substr('Grounding DINO: ' . $S['name'], 0, 80), 'params' => (object)[],
                              'inputs' => [['kind' => 's3', 'ref' => "ai-datasets/$pre/images.jsonl", 'name' => 'imagens'], ['kind' => 's3', 'ref' => "ai-derived/$pre/request/", 'name' => 'pedido']],
                              'outputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/out/", 'name' => 'propostas']],
                              'server_id' => !empty($P['server_id']) ? (int)$P['server_id'] : null, 'category' => 'batch', 'timeout' => 2 * 86400]);
        $name = mb_substr(trim((string)($P['name'] ?? '')) ?: ($S['name'] . ' · Grounding DINO'), 0, 160);
        $pdo->prepare("INSERT INTO aiimg_gd_batches (uuid, project_id, dataset_id, version_id, name, model_id, model_version, config_json, prompts_json, status, job_uuid, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,'queued',?,?,?,?)")
            ->execute([$uuid, $S['project_id'], $did, (int)$S['id'], $name, $mid, $ver, ai_ds_json($cfg), ai_ds_json($prompts), $uuid, $uid, $now, $now]);
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'gd.batch', 'version:' . $S['id'], ['images' => count($shas), 'prompts' => count($prompts), 'model' => "$mid $ver"]);
        return ['ok' => true, 'uuid' => $uuid, 'images' => count($shas), 'warning' => $jr['warning'] ?? null];
    }
    case 'gd_batches': {
        $vis = ai_pj_visible($pdo, $uid, $isAdmin);
        if (!$vis) return ['batches' => []];
        $in_ = implode(',', array_map('intval', array_keys($vis)));
        $rows = $pdo->query("SELECT * FROM aiimg_gd_batches WHERE project_id IN ($in_) ORDER BY id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$b) {
            if ($b['status'] === 'queued' && !empty($deps['job_status'])) {
                $done = ai_emb_done(($deps['job_status'])($b['job_uuid']));
                if ($done !== null) {
                    $run = $done ? ai_emb_get_json($deps, "grounding/batches/{$b['uuid']}/out/run.json") : null;
                    $ok = $done && $run && ($run['format'] ?? '') === 'pkgrounding-batch/1';
                    $pdo->prepare("UPDATE aiimg_gd_batches SET status=?, summary_json=?, error=?, updated_at=? WHERE id=?")
                        ->execute([$ok ? 'ready' : 'failed', $ok ? ai_ds_json(array_intersect_key($run, array_flip(['images', 'proposals', 'failed', 'complete', 'seconds', 'stats', 'shards', 'items', 'package']))) : null, $ok ? null : ($done ? 'resultado em falta' : 'a tarefa não terminou com sucesso'), $now, $b['id']]);
                    $b = ai_pj_row($pdo, "SELECT * FROM aiimg_gd_batches WHERE id=?", [$b['id']]);
                }
            }
        }
        unset($b);
        return ['batches' => array_map(fn($b) => ['uuid' => $b['uuid'], 'name' => $b['name'], 'dataset_id' => (int)$b['dataset_id'], 'version_id' => (int)$b['version_id'], 'model' => $b['model_id'] . ' ' . $b['model_version'], 'status' => $b['status'],
            'prompts' => json_decode($b['prompts_json'], true), 'config' => json_decode($b['config_json'], true), 'summary' => $b['summary_json'] ? json_decode($b['summary_json'], true) : null, 'imported' => $b['imported_json'] ? json_decode($b['imported_json'], true) : null,
            'error' => $b['error'], 'by' => $names[$b['created_by']] ?? null, 'created_at' => $b['created_at']], $rows)];
    }
    case 'gd_batch_import': {   // {uuid, shard} — importa UM fragmento de propostas; o browser repete até acabar. Sempre pending.
        $b = ai_pj_row($pdo, "SELECT * FROM aiimg_gd_batches WHERE uuid=?", [(string)($P['uuid'] ?? '')]);
        if (!$b) ai_pj_fail(404, 'Lote não encontrado');
        $S = ai_md_scope($pdo, ['version_id' => (int)$b['version_id']], $uid, $isAdmin);
        ai_md_need($pdo, $S, 'annotate', $uid, 'gd_batch_import');
        if ($b['status'] !== 'ready') ai_pj_fail(409, 'O lote ainda não terminou');
        if (empty($deps['lines'])) ai_pj_fail(409, 'Armazenamento (MinIO) indisponível');
        $sum = json_decode((string)$b['summary_json'], true) ?: [];
        $shard = (int)($P['shard'] ?? -1);
        if (!in_array($shard, array_map('intval', $sum['shards'] ?? []), true)) ai_pj_fail(422, 'Fragmento inexistente neste lote');
        $imp = $b['imported_json'] ? json_decode($b['imported_json'], true) : ['shards' => [], 'saved' => 0, 'skipped' => 0, 'errors' => []];
        if (in_array($shard, $imp['shards'], true)) return ['ok' => true, 'already' => true, 'imported' => $imp];
        $c = ai_ds_ctx($pdo, (int)$b['dataset_id'], $uid, $isAdmin);
        $classes = ai_an_classes($c['d']);
        $docs = [];
        $rc = ($deps['lines'])('ai-derived', sprintf("grounding/batches/%s/out/proposals-%05d.jsonl", $b['uuid'], $shard), function (array $d) use (&$docs) { if (count($docs) < 1000) $docs[] = $d; });
        if ($rc !== true) ai_pj_fail(502, 'Fragmento ilegível: ' . (is_string($rc) ? $rc : 'em falta'));
        foreach ($docs as $d) {
            $sha = (string)($d['sha256'] ?? '');
            if (!preg_match('/^[0-9a-f]{64}$/', $sha) || (int)($d['width'] ?? 0) < 1 || (int)($d['height'] ?? 0) < 1) continue;
            $dim = [(int)$d['width'], (int)$d['height']];
            $cur = ai_an_current($pdo, (int)$b['dataset_id'], $sha);
            $anns = [];
            foreach ((array)($d['annotations'] ?? []) as $a) if (is_array($a) && ($s = ai_gd_sanitize($a, $sha, $classes, $dim)) && !isset($cur[$s['id']])) $anns[] = $s;
            if (!$anns) { $imp['skipped']++; continue; }
            try {
                $res = ai_gd_put($pdo, $S, $sha, $anns, $dim, $uid, $isAdmin, $names, $store);
                $imp['saved'] += count($res['saved']);
            } catch (Throwable $e) { $imp['skipped']++; if (count($imp['errors']) < 5) $imp['errors'][] = substr($sha, 0, 8) . ': ' . mb_substr($e->getMessage(), 0, 160); }
        }
        $imp['shards'][] = $shard;
        $pdo->prepare("UPDATE aiimg_gd_batches SET imported_json=?, updated_at=? WHERE id=?")->execute([ai_ds_json($imp), $now, $b['id']]);
        ai_pj_audit($pdo, $uid, (int)$b['project_id'], 'gd.batch_import', 'dataset:' . $b['dataset_id'], ['batch' => $b['uuid'], 'shard' => $shard, 'saved' => $imp['saved']]);
        return ['ok' => true, 'imported' => $imp];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
}
