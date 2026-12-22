<?php
// AI Image — anotar com um modelo guardado (PK schema 37): o Annotation Studio corre um detector do Model Registry (treinado no PK ou base) e as caixas entram como propostas.
// O PK NUNCA corre o modelo: cria pedidos de inferência do Model Runtime (aiimg_mr_cmds, tarefa `detect`) e lê o resultado. Não precisa de pacotes nem de agentes novos.
//   dt_models   GET   ?version_id → detectores guardados (também os que ainda não servem, com o motivo), servidores e as classes que cada modelo treinado conhece
//   dt_run      POST  {version_id, sha256, server_id, model_id, version} → {run_id}
//   dt_warm     POST  {version_id, server_id} → avisa o servidor de que vêm aí pedidos (deixa de esperar pelo heartbeat de 30 s)
//   dt_poll     GET   ?run_id → {status, detections[] (ainda NÃO gravadas), map, image}; ?run_ids=a,b,… → {runs[]} (uma série pergunta por todas de uma vez)
//   dt_cancel   POST  {run_id}
//   dt_commit   POST  {run_id, map{etiqueta: classe|null}, min_conf, ids?, width?, height?} → grava como PROPOSTAS (origin model, status pending) com an_put
// Regras: nunca se valida sozinho (só uma pessoa com «rever», an_review); as etiquetas do modelo só passam a classes do dataset por uma correspondência explícita ou de nome igual,
// e a etiqueta original fica em attributes.dt_label; não se repete o que já está anotado, proposto ou rejeitado no mesmo sítio; o PK nunca confia no agente. Nada se apaga.

const AI_DT_ACTIONS = ['dt_models', 'dt_warm', 'dt_run', 'dt_poll', 'dt_cancel', 'dt_commit'];
const AI_DT_GET = ['dt_models', 'dt_poll'];
const AI_DT_OPEN_RUNS = 24;     // uma série segue em lote: com poucos pedidos de cada vez, o servidor passa o tempo à espera do PK
const AI_DT_MAX = 300;
const AI_DT_CONF = 0.05;        // o servidor devolve a partir daqui; o limiar escolhido aplica-se depois, sem voltar a correr
const AI_DT_SAME_IOU = 0.7;     // a partir daqui é o mesmo objecto

function ai_dt_schema(PDO $pdo): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_dt_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, user_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, image_sha TEXT NOT NULL,
            server_id INT NOT NULL, model_id TEXT NOT NULL, model_version TEXT NOT NULL, cmd_id INT NULL, status TEXT NOT NULL, result_json TEXT NULL, n_det INT NULL, total_ms REAL NULL, cold INT NULL,
            error TEXT NULL, committed_json TEXT NULL, created_at TEXT NOT NULL, ended_at TEXT NULL)");
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_dt_runs (id BIGINT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, user_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, image_sha CHAR(64) NOT NULL,
        server_id INT NOT NULL, model_id VARCHAR(64) NOT NULL, model_version VARCHAR(32) NOT NULL, cmd_id BIGINT NULL, status VARCHAR(10) NOT NULL, result_json MEDIUMTEXT NULL, n_det INT NULL, total_ms DOUBLE NULL, cold TINYINT NULL,
        error VARCHAR(600) NULL, committed_json TEXT NULL, created_at DATETIME NOT NULL, ended_at DATETIME NULL,
        UNIQUE KEY uk_uuid (uuid), INDEX idx_user (user_id, status), INDEX idx_ds (dataset_id, image_sha)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

// ── regras puras (testadas em tests/aiimage/test_detect.php) ──
// Detecções do agente → [{id, label, score, box [x1,y1,x2,y2]}], por confiança. null = o modelo não devolveu uma lista de detecções.
function ai_dt_clean($dets, string $run): ?array {
    if (!is_array($dets) || !array_is_list($dets)) return null;
    $o = [];
    foreach (array_slice($dets, 0, AI_DT_MAX) as $i => $d) {
        if (!is_array($d) || !is_array($d['box'] ?? null) || count($d['box']) !== 4) continue;
        $b = array_map(fn($v) => is_int($v) || is_float($v) ? (float)$v : NAN, array_values($d['box']));
        $l = is_string($d['label'] ?? null) || is_int($d['label'] ?? null) ? mb_substr(trim((string)$d['label']), 0, 100) : '';
        $s = $d['score'] ?? null;
        if ($l === '' || array_filter($b, fn($v) => !is_finite($v)) || !(is_int($s) || is_float($s)) || !is_finite((float)$s) || $b[2] <= $b[0] || $b[3] <= $b[1]) continue;
        $o[] = ['id' => 'dt-' . substr(str_replace('-', '', $run), 0, 12) . "-$i", 'label' => $l, 'score' => round(max(0.0, min(1.0, (float)$s)), 4), 'box' => $b];
    }
    usort($o, fn($a, $b) => $b['score'] <=> $a['score']);
    return $o;
}
// Correspondência de partida: etiqueta do modelo → classe do dataset. $trained = [id => nome] do treino, só se foi neste dataset (os ids são os mesmos, mesmo que a classe tenha mudado de nome).
function ai_dt_default_map(array $labels, array $classes, ?array $trained = null): array {
    $by = $o = [];
    foreach ($classes as $id => $n) $by[mb_strtolower(trim((string)$n))] ??= (int)$id;
    foreach ($labels as $l) {
        $id = $trained !== null ? array_search($l, $trained, true) : false;
        $o[$l] = $id !== false && isset($classes[$id]) ? (int)$id : ($by[mb_strtolower(trim((string)$l))] ?? null);
    }
    return $o;
}
// Correspondência pedida pelo browser: só etiquetas conhecidas e classes da ontologia
function ai_dt_clean_map($m, array $labels, array $classes): array {
    if (!is_array($m)) ai_pj_fail(422, 'map: {etiqueta do modelo: id da classe, ou null para ignorar}');
    $o = [];
    foreach ($m as $l => $c) {
        if (!in_array((string)$l, $labels, true) || $c === null) continue;
        if (!is_int($c) || !isset($classes[$c])) ai_pj_fail(422, 'map: «' . mb_substr((string)$l, 0, 60) . '» aponta para uma classe que não está na ontologia do dataset');
        $o[(string)$l] = $c;
    }
    return $o;
}
// Detecções → propostas. $known = [{class (null = qualquer), box}] do que já existe na imagem. Devolve [propostas, contagens do que ficou de fora].
function ai_dt_build(array $dets, array $map, float $min, ?array $ids, array $done, array $dim, array $known, string $sha, array $model): array {
    $o = []; $n = ['low' => 0, 'unmapped' => 0, 'existing' => 0, 'outside' => 0];
    foreach ($dets as $d) {
        if (in_array($d['id'], $done, true) || ($ids !== null && !in_array($d['id'], $ids, true))) continue;
        if ($d['score'] < $min) { $n['low']++; continue; }
        $c = $map[$d['label']] ?? null;
        if ($c === null) { $n['unmapped']++; continue; }
        $b = [max(0.0, $d['box'][0]), max(0.0, $d['box'][1]), min((float)$dim[0], $d['box'][2]), min((float)$dim[1], $d['box'][3])];
        if ($b[2] - $b[0] < 1 || $b[3] - $b[1] < 1) { $n['outside']++; continue; }
        foreach ($known as $k) if (($k['class'] === null || $k['class'] === $c) && ai_ts_iou($k['box'], $b) >= AI_DT_SAME_IOU) { $n['existing']++; continue 2; }
        $o[] = ['id' => $d['id'], 'image' => $sha, 'type' => 'bbox', 'class' => ['id' => $c], 'bbox' => ['x' => round($b[0], 2), 'y' => round($b[1], 2), 'w' => round($b[2] - $b[0], 2), 'h' => round($b[3] - $b[1], 2)],
                'origin' => 'model', 'status' => 'pending', 'model' => $model, 'confidence' => $d['score'], 'attributes' => ['dt_label' => $d['label']]];
    }
    return [$o, $n];
}
// Detector utilizável aqui: tarefa detect que devolve `detections` (os do pacote pkgrounding precisam de frases e têm a sua ferramenta)
function ai_dt_is(array $m): bool {
    return in_array('detect', $m['tasks'] ?? [], true) && ($m['entry']['package'] ?? '') !== AI_GD_PKG && isset($m['io']['detect']['output']['properties']['detections']);
}

// ── acesso ──
function ai_dt_run(PDO $pdo, string $uuid, int $uid, bool $isAdmin): array {
    $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_dt_runs WHERE uuid=?', [$uuid]);
    if (!$r || ((int)$r['user_id'] !== $uid && !$isAdmin)) ai_pj_fail(404, 'Pedido não encontrado');
    return $r;
}
function ai_dt_trained(PDO $pdo, string $mid, string $ver): ?array {   // [id => nome] das classes do treino e o dataset
    $t = ai_pj_row($pdo, 'SELECT dataset_id, config_json FROM aiimg_tr_runs WHERE model_id=? AND model_version=?', [$mid, $ver]);
    if (!$t) return null;
    $c = [];
    foreach ((json_decode((string)$t['config_json'], true) ?: [])['classes'] ?? [] as $x) $c[(int)$x['id']] = (string)$x['name'];
    return ['dataset_id' => (int)$t['dataset_id'], 'classes' => $c];
}
function ai_dt_map_for(PDO $pdo, array $labels, array $classes, int $did, ?array $t): object {
    return (object)ai_dt_default_map($labels, $classes, $t && $t['dataset_id'] === $did ? $t['classes'] : null);
}
function ai_dt_settle(PDO $pdo, array $run): array {   // lê o resultado do agente uma só vez
    if ($run['status'] !== 'queued' || !$run['cmd_id']) return $run;
    $c = ai_pj_row($pdo, 'SELECT * FROM aiimg_mr_cmds WHERE id=?', [(int)$run['cmd_id']]);
    if (!$c || !in_array($c['status'], ['done', 'failed'], true)) return $run;
    $err = null; $dets = null; $res = [];
    if ($c['status'] === 'failed') $err = (string)$c['error'] ?: 'falhou';
    else {
        $res = json_decode((string)$c['result_json'], true) ?: [];
        $dets = ai_dt_clean($res['output']['detections'] ?? null, $run['uuid']);
        if ($dets === null) $err = !empty($res['truncated']) ? 'O modelo devolveu demasiadas detecções para um só pedido' : 'O modelo não devolveu detecções num formato conhecido';
    }
    $pdo->prepare("UPDATE aiimg_dt_runs SET status=?, result_json=?, n_det=?, total_ms=?, cold=?, error=?, ended_at=? WHERE id=? AND status='queued'")
        ->execute([$err === null ? 'done' : 'failed', $dets === null ? null : ai_ds_json($dets), $dets === null ? null : count($dets), $res['total_ms'] ?? null, !empty($res['cold_start']) ? 1 : 0, $err === null ? null : mb_substr($err, 0, 600), ai_pj_now(), $run['id']]);
    return ai_pj_row($pdo, 'SELECT * FROM aiimg_dt_runs WHERE id=?', [$run['id']]);
}
function ai_dt_dims(PDO $pdo, array $S, array $it, array $deps): array {   // [dimensões do PK ou null, item público]
    $pub = ai_md_items_public($pdo, $S, [$it], $deps, ['meta'])[0];
    return [ai_as_dims($pdo, $it['sha256'], $pub), $pub];
}

function ai_dt_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps): array {
    $isGet = in_array($action, AI_DT_GET, true);
    if (!$isGet && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = $isGet ? $get : $in;
    $now = ai_pj_now();
    switch ($action) {
    case 'dt_models': {
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        ai_md_need($pdo, $S, 'annotate', $uid, 'dt_models');
        $did = (int)$S['dataset_id']; $classes = ai_an_classes($S['c']['d']) ?? [];
        $models = $tools = [];
        foreach ($pdo->query("SELECT * FROM aiimg_mr_versions WHERE status IN ('approved','draft') ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $m = json_decode($v['manifest'], true) ?: [];
            if ($v['status'] === 'approved' && in_array($m['entry']['package'] ?? '', [AI_GD_PKG, AI_SAM_PKG], true)) { $tools[$m['entry']['package'] === AI_GD_PKG ? 'gd' : 'sam'] = 1; continue; }
            if (!ai_dt_is($m)) continue;
            $t = ai_dt_trained($pdo, $v['model_id'], $v['version']); $lab = $t ? array_values($t['classes']) : null;
            $models[] = ['model_id' => $v['model_id'], 'version' => $v['version'], 'name' => $m['name'] ?? $v['model_id'], 'status' => $v['status'], 'license' => $m['license']['spdx'] ?? null, 'commercial' => $m['license']['commercial'] ?? null,
                'trained' => (bool)$t, 'here' => $t && $t['dataset_id'] === $did, 'labels' => $lab, 'map' => $lab === null ? null : ai_dt_map_for($pdo, $lab, $classes, $did, $t)];
        }
        usort($models, fn($a, $b) => [$b['here'], $b['trained'], $b['status'] === 'approved'] <=> [$a['here'], $a['trained'], $a['status'] === 'approved']);   // primeiro os deste dataset; dentro de cada grupo, os mais recentes
        $servers = [];
        if ($models) foreach ($pdo->query('SELECT * FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $rt = json_decode((string)$s['runtime_json'], true) ?: [];
            if (!in_array('modelrt', (array)($rt['features'] ?? []), true) || !ai_mr_can_infer($pdo, $s, $uid, $isAdmin)) continue;
            $st = [];
            foreach ($rt['modelrt']['models'] ?? [] as $x) $st[$x['id'] . '@' . $x['version']] = ['state' => $x['state'], 'installed' => !empty($x['installed']), 'error' => $x['error'] ?? null];
            $servers[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'online' => $s['last_seen'] && strtotime($s['last_seen']) > time() - 300, 'can_manage' => $isAdmin || (int)$s['owner_id'] === $uid, 'models' => (object)$st];
        }
        return ['models' => $models, 'servers' => $servers, 'tools' => array_keys($tools), 'is_admin' => $isAdmin];
    }
    case 'dt_warm': {
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        ai_md_need($pdo, $S, 'annotate', $uid, 'dt_warm');
        $s = ai_pj_row($pdo, 'SELECT * FROM aiimg_servers WHERE id=? AND token_hash IS NOT NULL', [(int)($P['server_id'] ?? 0)]);
        if (!$s || !ai_mr_can_infer($pdo, $s, $uid, $isAdmin)) ai_pj_fail(403, 'Não podes usar este servidor');
        ai_mr_warm($pdo, (int)$s['id'], 120);
        return ['ok' => true];
    }
    case 'dt_run': {
        [$S, $it] = ai_as_scope($pdo, $P, $uid, $isAdmin, 'annotate');
        if (!ai_an_classes($S['c']['d'])) ai_pj_fail(422, 'A ontologia do dataset não tem classes');
        $mid = (string)($P['model_id'] ?? ''); $ver = (string)($P['version'] ?? '');
        $v = ai_mr_version($pdo, $mid, $ver);
        if (!$v) ai_pj_fail(404, 'Modelo não registado');
        if ($v['status'] !== 'approved') ai_pj_fail(409, 'Este modelo ainda não está aprovado: um administrador aprova-o em Models');
        $m = json_decode($v['manifest'], true) ?: [];
        if (!ai_dt_is($m)) ai_pj_fail(422, 'Este modelo não devolve caixas: escolhe um detector');
        if ((int)ai_pj_row($pdo, "SELECT COUNT(*) n FROM aiimg_dt_runs WHERE user_id=? AND status='queued'", [$uid])['n'] >= AI_DT_OPEN_RUNS) {
            foreach ($pdo->query("SELECT * FROM aiimg_dt_runs WHERE user_id=$uid AND status='queued'")->fetchAll(PDO::FETCH_ASSOC) as $r) ai_dt_settle($pdo, $r);   // os de uma página fechada podem já ter acabado
            if ((int)ai_pj_row($pdo, "SELECT COUNT(*) n FROM aiimg_dt_runs WHERE user_id=? AND status='queued'", [$uid])['n'] >= AI_DT_OPEN_RUNS) ai_pj_fail(429, 'Demasiados pedidos por resolver: espera pelos anteriores');
        }
        $props = $m['io']['detect']['input']['properties'] ?? [];
        $inputs = ['image' => ['sha256' => $it['sha256']]];
        if (isset($props['conf'])) $inputs['conf'] = AI_DT_CONF;
        if (isset($props['max_results'])) $inputs['max_results'] = min(AI_DT_MAX, (int)($props['max_results']['max'] ?? AI_DT_MAX));
        $r = ai_mr_api($pdo, 'mr_cmd', 'POST', $uid, $isAdmin, ['op' => 'infer', 'server_id' => (int)($P['server_id'] ?? 0), 'model_id' => $mid, 'version' => $ver,
                       'params' => ['task' => 'detect', 'inputs' => $inputs, 'auto_load' => true, 'timeout' => 600]], [], $names);   // confirma também quem pode usar o servidor
        $uuid = ai_io_uuid();
        $pdo->prepare("INSERT INTO aiimg_dt_runs (uuid, user_id, dataset_id, version_id, image_sha, server_id, model_id, model_version, cmd_id, status, created_at) VALUES (?,?,?,?,?,?,?,?,?,'queued',?)")
            ->execute([$uuid, $uid, (int)$S['dataset_id'], (int)$S['id'], $it['sha256'], (int)$P['server_id'], $mid, $ver, (int)$r['id'], $now]);
        return ['ok' => true, 'run_id' => $uuid];
    }
    case 'dt_poll': {
        if (isset($P['run_ids'])) {
            $o = [];
            foreach (array_slice(array_unique(explode(',', (string)$P['run_ids'])), 0, AI_DT_OPEN_RUNS) as $id) {
                try { $o[] = ai_dt_api($pdo, 'dt_poll', 'GET', $uid, $isAdmin, $names, [], ['run_id' => $id], $deps); }
                catch (AiPjError $e) { $o[] = ['run_id' => $id, 'status' => 'failed', 'error' => $e->getMessage()]; }
            }
            return ['runs' => $o];
        }
        $run = ai_dt_settle($pdo, ai_dt_run($pdo, (string)($P['run_id'] ?? ''), $uid, $isAdmin));
        $o = ['run_id' => $run['uuid'], 'status' => $run['status'], 'error' => $run['error']];
        if ($run['status'] === 'queued') $o['cmd'] = ai_pj_row($pdo, 'SELECT status, progress FROM aiimg_mr_cmds WHERE id=?', [(int)$run['cmd_id']]);
        if ($run['status'] === 'done') {
            [$S, $it] = ai_as_scope($pdo, ['version_id' => $run['version_id'], 'sha256' => $run['image_sha']], $uid, $isAdmin, 'annotate');
            $dets = json_decode((string)$run['result_json'], true) ?: [];
            [$dim, $pub] = ai_dt_dims($pdo, $S, $it, $deps);
            $o += ['detections' => $dets, 'image' => $dim ? ['width' => $dim[0], 'height' => $dim[1]] : null, 'original' => $pub['original'] ?? null, 'browser_native' => $pub['browser_native'] ?? false,
                   'map' => ai_dt_map_for($pdo, array_values(array_unique(array_column($dets, 'label'))), ai_an_classes($S['c']['d']) ?? [], (int)$run['dataset_id'], ai_dt_trained($pdo, $run['model_id'], $run['model_version'])),
                   'total_ms' => $run['total_ms'] !== null ? (float)$run['total_ms'] : null, 'cold_start' => (bool)$run['cold']];
        }
        return $o;
    }
    case 'dt_cancel': {
        $run = ai_dt_run($pdo, (string)($P['run_id'] ?? ''), $uid, $isAdmin);
        if ($run['status'] !== 'queued') return ['ok' => true, 'status' => $run['status']];
        $pdo->prepare("UPDATE aiimg_mr_cmds SET status='failed', error='cancelado', ended_at=? WHERE id=? AND status='queued'")->execute([$now, (int)$run['cmd_id']]);   // o que já seguiu para o servidor acaba, mas ignora-se
        $pdo->prepare("UPDATE aiimg_dt_runs SET status='cancelled', ended_at=? WHERE id=? AND status='queued'")->execute([$now, $run['id']]);
        return ['ok' => true, 'status' => 'cancelled'];
    }
    case 'dt_commit': {
        $run = ai_dt_run($pdo, (string)($P['run_id'] ?? ''), $uid, $isAdmin);
        if ((int)$run['user_id'] !== $uid) ai_pj_fail(403, 'Só quem pediu a detecção a pode gravar');
        $run = ai_dt_settle($pdo, $run);
        if ($run['status'] !== 'done') ai_pj_fail(409, 'A detecção não terminou com sucesso');
        [$S, $it] = ai_as_scope($pdo, ['version_id' => $run['version_id'], 'sha256' => $run['image_sha']], $uid, $isAdmin, 'annotate');
        $did = (int)$S['dataset_id']; $sha = $run['image_sha'];
        $classes = ai_an_classes($S['c']['d']) ?? [];
        $dets = json_decode((string)$run['result_json'], true) ?: [];
        $map = ai_dt_clean_map($P['map'] ?? null, array_values(array_unique(array_column($dets, 'label'))), $classes);
        $min = ai_ts_num($P['min_conf'] ?? null, AI_DT_CONF, 1.0, 0.25, 'min_conf');
        if (isset($P['ids']) && !is_array($P['ids'])) ai_pj_fail(422, 'ids: lista');
        $ids = isset($P['ids']) ? array_map('strval', array_filter($P['ids'], 'is_scalar')) : null;
        [$dim] = ai_dt_dims($pdo, $S, $it, $deps);
        if (!$dim) {   // ainda sem dimensões no PK: as do original, lidas pelo browser (como em as_save)
            $dim = [(int)($P['width'] ?? 0), (int)($P['height'] ?? 0)];
            if ($dim[0] < 1 || $dim[1] < 1) ai_pj_fail(422, 'width/height: dimensões da imagem original');
        }
        $A = ai_al_annotations($pdo, $did, [$sha], $classes)[0][$sha] ?? null;
        $known = $A ? array_merge($A['anns'], $A['rejected'], ...array_values($A['preds'])) : [];
        $done = $run['committed_json'] ? json_decode($run['committed_json'], true) : [];
        [$new, $n] = ai_dt_build($dets, $map, $min, $ids, $done, $dim, $known, $sha, ['name' => $run['model_id'], 'version' => $run['model_version'], 'run_id' => $run['uuid']]);
        if (!$new) return ['ok' => true, 'saved' => [], 'skipped' => $n];   // também é um resultado: numa série segue-se para a imagem seguinte
        $r = ai_gd_put($pdo, $S, $sha, $new, $dim, $uid, $isAdmin, $names, $deps['store'] ?? []);
        $pdo->prepare('UPDATE aiimg_dt_runs SET committed_json=? WHERE id=?')->execute([ai_ds_json(array_merge($done, array_column($new, 'id'))), $run['id']]);
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'dt.commit', "dataset:$did", ['run' => $run['uuid'], 'image' => substr($sha, 0, 12), 'saved' => count($new), 'model' => $run['model_id'] . ' ' . $run['model_version'], 'min_conf' => $min]);
        return ['ok' => true, 'saved' => $r['saved'], 'skipped' => $n];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
}
