<?php
// AI Image — Embeddings DINOv3, índices FAISS versionados e pesquisa por semelhança (PK schema 23).
// O PK só REGISTA e ENCAMINHA: os embeddings, os índices e todas as pesquisas vectoriais correm nos servidores de processamento
// (plugins do pacote pkdino: pkdino.embed | pkdino.index | pkdino.analyze), com os dados no MinIO (ai-derived). Nunca há cálculo vectorial aqui.
//   Modelos      emb_models  (versões aprovadas do Model Registry com a tarefa «embed» do pacote pkdino + onde estão instaladas)
//   Embeddings   emb_run_create · emb_runs          (imagens completas e objectos anotados de uma versão de dataset / colecção)
//   Índices      emb_index_create · emb_indexes      (versões imutáveis: o que se muda é uma versão nova; juntam execuções de vários datasets)
//   Análises     emb_analyze (search | duplicates | cluster | outliers) · emb_analysis_get · emb_analyses
//   Projecções   emb_project (PCA | UMAP 2D num servidor) · emb_projections · emb_projection_data — resultados derivados versionados (emb/projections/<uuid>/out/projection.json);
//                clusters, outliers, suspeitas de classe errada e semelhança entre classes vêm calculados do servidor; o PK só transmite o ficheiro (nunca o decodifica).
//
// Regras a manter:
//   • Cada execução regista modelo, versão, parâmetros (aiimg_emb_runs.config_json + run.json no MinIO) e, por embedding, a imagem (sha256),
//     a região/anotação e a execução (meta-*.jsonl). Só se juntam num índice execuções do mesmo espaço vectorial (modelo, versão, backend, tamanho, pooling, norm).
//   • Criar embeddings exige a capacidade «run» do âmbito; o modelo tem de estar aprovado no Registry (aprovar = aceitar a licença do modelo).
//   • Índices: juntar execuções de outros projectos exige «view» nesses projectos; versões de índice nunca mudam; nada se apaga no MinIO.
//   • Pesquisas devolvem só itens de execuções de projectos que o utilizador vê (`allowed_runs`, aplicado no servidor de processamento E aqui);
//     clustering/outliers/duplicados exigem acesso a todas as execuções do índice.
//   • Consultas por imagem/objecto exigem acesso ao dataset da imagem (o original é transferido pelo agente por sha256).
//   • Resultados grandes ficam no MinIO; o PK só lê result.json (≤ 64 MB) quando alguém o pede e filtra-o outra vez.

const AI_EMB_ACTIONS = ['emb_models', 'emb_runs', 'emb_run_create', 'emb_indexes', 'emb_index_create', 'emb_analyze', 'emb_analysis_get', 'emb_analyses', 'emb_project', 'emb_projections', 'emb_projection_data'];
const AI_EMB_GET = ['emb_models', 'emb_runs', 'emb_indexes', 'emb_analysis_get', 'emb_analyses', 'emb_projections', 'emb_projection_data'];
const AI_EMB_PROJ_METHODS = ['pca', 'umap'];
const AI_EMB_PKG = 'pkdino';
const AI_EMB_EMBED_FORMAT = 'pkdino-embed/1';
const AI_EMB_OPS = ['search', 'duplicates', 'cluster', 'outliers'];
const AI_EMB_KINDS = ['image', 'object', 'roi'];
const AI_EMB_MAX_IMAGES = 500000;
const AI_EMB_MAX_OBJECTS = 1000000;
const AI_EMB_RESULT_MAX = 64 * 1048576;
const AI_EMB_OPEN_PER_USER = 6;

function ai_emb_schema(PDO $pdo): void {
    if (ai_ds_sqlite($pdo)) {
        foreach ([
            "CREATE TABLE IF NOT EXISTS aiimg_emb_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, project_id INT NOT NULL, scope_kind TEXT NOT NULL, scope_id INT NOT NULL, dataset_id INT NULL,
                name TEXT NOT NULL, model_id TEXT NOT NULL, model_version TEXT NOT NULL, config_json TEXT NOT NULL, kinds_json TEXT NOT NULL, status TEXT NOT NULL, job_uuid TEXT NULL, count INT NULL, failed INT NULL,
                dims INT NULL, kinds_count_json TEXT NULL, error TEXT NULL, created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS aiimg_emb_indexes (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, project_id INT NOT NULL, name TEXT NOT NULL, created_by INT NULL, created_at TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS aiimg_emb_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, index_id INT NOT NULL, version INT NOT NULL, status TEXT NOT NULL, job_uuid TEXT NULL, type TEXT NOT NULL,
                dims INT NULL, count INT NULL, model_id TEXT NOT NULL, model_version TEXT NOT NULL, config_json TEXT NOT NULL, runs_json TEXT NOT NULL, kinds_json TEXT NULL, engine TEXT NULL, error TEXT NULL,
                created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (index_id, version))",
            "CREATE TABLE IF NOT EXISTS aiimg_emb_projections (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, version_id INT NOT NULL, rev INT NOT NULL, project_id INT NOT NULL, method TEXT NOT NULL,
                params_json TEXT NOT NULL, status TEXT NOT NULL, job_uuid TEXT NULL, summary_json TEXT NULL, error TEXT NULL, created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (version_id, rev))",
            "CREATE TABLE IF NOT EXISTS aiimg_emb_analyses (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, version_id INT NOT NULL, project_id INT NOT NULL, op TEXT NOT NULL, params_json TEXT NOT NULL,
                query_json TEXT NULL, status TEXT NOT NULL, job_uuid TEXT NULL, summary_json TEXT NULL, error TEXT NULL, created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
        ] as $q) $pdo->exec($q);
        return;
    }
    $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_emb_runs (id INT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, project_id INT NOT NULL, scope_kind VARCHAR(12) NOT NULL, scope_id INT NOT NULL, dataset_id INT NULL,
        name VARCHAR(160) NOT NULL, model_id VARCHAR(64) NOT NULL, model_version VARCHAR(32) NOT NULL, config_json TEXT NOT NULL, kinds_json VARCHAR(100) NOT NULL, status VARCHAR(8) NOT NULL, job_uuid CHAR(36) NULL,
        count INT NULL, failed INT NULL, dims INT NULL, kinds_count_json VARCHAR(200) NULL, error VARCHAR(500) NULL, created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
        UNIQUE KEY uk_uuid (uuid), INDEX idx_proj (project_id, status), INDEX idx_scope (scope_kind, scope_id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_emb_indexes (id INT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, project_id INT NOT NULL, name VARCHAR(160) NOT NULL, created_by INT NULL,
        created_at DATETIME NOT NULL, UNIQUE KEY uk_uuid (uuid), INDEX idx_proj (project_id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_emb_versions (id INT AUTO_INCREMENT PRIMARY KEY, index_id INT NOT NULL, version INT NOT NULL, status VARCHAR(8) NOT NULL, job_uuid CHAR(36) NULL, type VARCHAR(8) NOT NULL,
        dims INT NULL, count INT NULL, model_id VARCHAR(64) NOT NULL, model_version VARCHAR(32) NOT NULL, config_json TEXT NOT NULL, runs_json TEXT NOT NULL, kinds_json VARCHAR(100) NULL, engine VARCHAR(40) NULL,
        error VARCHAR(500) NULL, created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE KEY uk_ver (index_id, version)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_emb_projections (id INT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, version_id INT NOT NULL, rev INT NOT NULL, project_id INT NOT NULL, method VARCHAR(8) NOT NULL,
        params_json TEXT NOT NULL, status VARCHAR(8) NOT NULL, job_uuid CHAR(36) NULL, summary_json VARCHAR(2000) NULL, error VARCHAR(500) NULL, created_by INT NULL, created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL, UNIQUE KEY uk_uuid (uuid), UNIQUE KEY uk_rev (version_id, rev)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_emb_analyses (id INT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, version_id INT NOT NULL, project_id INT NOT NULL, op VARCHAR(12) NOT NULL, params_json TEXT NOT NULL,
        query_json MEDIUMTEXT NULL, status VARCHAR(8) NOT NULL, job_uuid CHAR(36) NULL, summary_json VARCHAR(2000) NULL, error VARCHAR(500) NULL, created_by INT NULL, created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL, UNIQUE KEY uk_uuid (uuid), INDEX idx_ver (version_id, id), INDEX idx_user (created_by, status)) $o");
}

// ───────────────────────── regras puras ─────────────────────────
// Configuração de embedding (espelha dino_core.norm_config; o backend «fake» só existe nos testes do agente)
function ai_emb_norm_config($c, array &$errs): array {
    $c = is_array($c) ? $c : [];
    $o = ['backend' => (string)($c['backend'] ?? 'transformers'), 'size' => (int)($c['size'] ?? 224), 'pooling' => (string)($c['pooling'] ?? 'cls'), 'norm' => (string)($c['norm'] ?? 'lvd'),
          'crop_mode' => (string)($c['crop_mode'] ?? 'square_pad'), 'context' => (float)($c['context'] ?? 0.1), 'min_side' => (int)($c['min_side'] ?? 16), 'dtype' => (string)($c['dtype'] ?? 'auto'),
          'batch_size' => (int)($c['batch_size'] ?? 32)];
    if (!in_array($o['backend'], ['transformers', 'hub'], true)) $errs[] = 'backend: transformers ou hub';
    if ($o['size'] % 16 || $o['size'] < 64 || $o['size'] > 1024) $errs[] = 'size: múltiplo de 16 entre 64 e 1024';
    if (!in_array($o['pooling'], ['cls', 'mean', 'cls_mean'], true)) $errs[] = 'pooling: cls, mean ou cls_mean';
    if (!in_array($o['norm'], ['lvd', 'sat'], true)) $errs[] = 'norm: lvd (imagens) ou sat (satélite)';
    if (!in_array($o['crop_mode'], ['square_pad', 'stretch'], true)) $errs[] = 'crop_mode: square_pad ou stretch';
    if ($o['context'] < 0 || $o['context'] > 1) $errs[] = 'context: fracção 0–1';
    if (!in_array($o['dtype'], ['auto', 'float32', 'float16', 'bfloat16'], true)) $errs[] = 'dtype inválido';
    $o['min_side'] = max(1, min(512, $o['min_side']));
    $o['batch_size'] = max(1, min(256, $o['batch_size']));
    return $o;
}
// Dois conjuntos de embeddings só se juntam se tiverem o mesmo espaço vectorial
function ai_emb_space_key(array $run): string {
    $c = json_decode($run['config_json'], true) ?: [];
    return implode('|', [$run['model_id'], $run['model_version'], $c['backend'] ?? '', $c['size'] ?? '', $c['pooling'] ?? '', $c['norm'] ?? '']);
}
function ai_emb_prefix_run(string $uuid): string { return "emb/runs/$uuid"; }
function ai_emb_prefix_index(string $uuid, int $v): string { return "emb/indexes/$uuid/v$v"; }
function ai_emb_prefix_analysis(string $uuid): string { return "emb/analyses/$uuid"; }
function ai_emb_prefix_projection(string $uuid): string { return "emb/projections/$uuid"; }
// Parâmetros da projecção (espelham projection.project): só estes campos seguem para o servidor
function ai_emb_project_params($p, array &$errs): array {
    $p = is_array($p) ? $p : [];
    $o = ['method' => (string)($p['method'] ?? 'pca')];
    if (!in_array($o['method'], AI_EMB_PROJ_METHODS, true)) $errs[] = 'method: pca ou umap';
    $num = function (string $k, float $lo, float $hi, bool $int = true) use ($p, &$o, &$errs) {
        if (!isset($p[$k])) return;
        if (!is_numeric($p[$k]) || $p[$k] < $lo || $p[$k] > $hi) { $errs[] = "$k: entre $lo e $hi"; return; }
        $o[$k] = $int ? (int)$p[$k] : (float)$p[$k];
    };
    $num('max_points', 10, 200000); $num('clusters', 0, 200); $num('k', 2, 100); $num('seed', 0, 1000000); $num('n_neighbors', 2, 200);
    $num('min_dist', 0, 1, false); $num('z', 0.5, 20, false); $num('suspect_share', 0.5, 1, false);
    if (isset($p['kinds'])) {
        if (!is_array($p['kinds']) || array_diff($p['kinds'], AI_EMB_KINDS)) $errs[] = 'kinds: image, object, roi';
        else $o['kinds'] = array_values($p['kinds']);
    }
    return $o;
}
function ai_emb_params(string $op, $p, array &$errs): array {
    $p = is_array($p) ? $p : [];
    $o = [];
    $num = function (string $k, float $lo, float $hi, bool $int = false) use ($p, &$o, &$errs) {
        if (!isset($p[$k])) return;
        if (!is_numeric($p[$k]) || $p[$k] < $lo || $p[$k] > $hi) { $errs[] = "$k: entre $lo e $hi"; return; }
        $o[$k] = $int ? (int)$p[$k] : (float)$p[$k];
    };
    $arr = function (string $k, callable $ok, int $max = 100) use ($p, &$o, &$errs) {
        if (!isset($p[$k])) return;
        if (!is_array($p[$k]) || count($p[$k]) > $max || array_filter($p[$k], fn($x) => !$ok($x))) { $errs[] = "$k: lista inválida"; return; }
        $o[$k] = array_values($p[$k]);
    };
    $kinds = fn($x) => in_array($x, AI_EMB_KINDS, true);
    $int = fn($x) => is_int($x);
    switch ($op) {
    case 'search':
        $num('k', 1, 200, true); $num('min_sim', -1, 1); $arr('kinds', $kinds, 3); $arr('datasets', $int); $arr('exclude_datasets', $int); $arr('classes', $int, 200);
        foreach (['exclude_same_image', 'exclude_self'] as $b) if (isset($p[$b])) $o[$b] = (bool)$p[$b];
        break;
    case 'duplicates':
        $num('threshold', 0.5, 1); $num('k', 2, 100, true); $num('max_groups', 1, 2000, true); $arr('kinds', $kinds, 3);
        foreach (['cross_dataset_only', 'same_image_objects'] as $b) if (isset($p[$b])) $o[$b] = (bool)$p[$b];
        break;
    case 'cluster': $num('k', 1, 2000, true); $num('seed', 0, 1000000, true); $num('reps', 1, 20, true); $num('max_members', 0, 20000, true); break;
    case 'outliers': $num('k', 1, 200, true); $num('z', 0.5, 20); $num('max_items', 1, 5000, true); $arr('kinds', $kinds, 3); break;
    }
    return $o;
}
// Resultado do servidor → só o que o utilizador pode ver (defesa em profundidade: o plugin já filtra por allowed_runs)
function ai_emb_filter_result(array $res, array $allowed): array {
    $ok = fn($m) => !is_array($m) || !isset($m['run']) || isset($allowed[$m['run']]);
    $r = &$res['result'];
    if (isset($r['results'])) foreach ($r['results'] as &$q) $q['hits'] = array_values(array_filter($q['hits'] ?? [], $ok));
    unset($q);
    foreach (['groups'] as $k) if (isset($r[$k])) {
        foreach ($r[$k] as &$g) { $g['members'] = array_values(array_filter($g['members'] ?? [], $ok)); $g['size'] = count($g['members']); }
        unset($g);
        $r[$k] = array_values(array_filter($r[$k], fn($g) => $g['size'] >= 2));
    }
    if (isset($r['clusters'])) foreach ($r['clusters'] as &$c) $c['representatives'] = array_values(array_filter($c['representatives'] ?? [], $ok));
    unset($c);
    if (isset($r['outliers'])) $r['outliers'] = array_values(array_filter($r['outliers'], $ok));
    return $res;
}

// ───────────────────────── sincronização com os trabalhos ─────────────────────────
function ai_emb_done(?string $js): ?bool {   // null = ainda a correr
    if ($js === null) return false;
    if (in_array($js, ['queued', 'assigned', 'running', 'interrupted'], true)) return null;
    return $js === 'completed';
}
function ai_emb_get_json(array $deps, string $key): ?array {
    if (empty($deps['store']['get'])) return null;
    $b = ($deps['store']['get'])('ai-derived', $key);
    $d = is_string($b) ? json_decode($b, true) : null;
    return is_array($d) ? $d : null;
}
function ai_emb_sync_runs(PDO $pdo, array $deps, array $rows): void {
    if (empty($deps['job_status'])) return;
    foreach ($rows as $r) {
        if ($r['status'] !== 'queued' || !$r['job_uuid']) continue;
        $done = ai_emb_done(($deps['job_status'])($r['job_uuid']));
        if ($done === null) continue;
        $run = $done ? ai_emb_get_json($deps, ai_emb_prefix_run($r['uuid']) . '/out/run.json') : null;
        $ok = $done && $run && ($run['format'] ?? '') === AI_EMB_EMBED_FORMAT && !empty($run['complete']) && (int)($run['count'] ?? 0) > 0;
        $pdo->prepare("UPDATE aiimg_emb_runs SET status=?, count=?, failed=?, dims=?, kinds_count_json=?, error=?, updated_at=? WHERE id=?")
            ->execute([$ok ? 'ready' : 'failed', $ok ? (int)$run['count'] : null, $ok ? (int)($run['failed'] ?? 0) : null, $ok ? (int)$run['dims'] : null, $ok ? ai_ds_json($run['kinds'] ?? new stdClass()) : null,
                       $ok ? null : ($done ? 'a tarefa terminou sem um resultado válido' : 'a tarefa não terminou com sucesso'), ai_pj_now(), $r['id']]);
    }
}
function ai_emb_sync_versions(PDO $pdo, array $deps, array $rows, string $iuuid): void {
    if (empty($deps['job_status'])) return;
    foreach ($rows as $v) {
        if ($v['status'] !== 'queued' || !$v['job_uuid']) continue;
        $done = ai_emb_done(($deps['job_status'])($v['job_uuid']));
        if ($done === null) continue;
        $m = $done ? ai_emb_get_json($deps, ai_emb_prefix_index($iuuid, (int)$v['version']) . '/out/manifest.json') : null;
        $ok = $done && $m && ($m['format'] ?? '') === 'pkdino-index/1';
        $pdo->prepare("UPDATE aiimg_emb_versions SET status=?, dims=?, count=?, type=?, engine=?, error=?, updated_at=? WHERE id=?")
            ->execute([$ok ? 'ready' : 'failed', $ok ? (int)$m['dims'] : null, $ok ? (int)$m['count'] : null, $ok ? (string)$m['type'] : $v['type'], $ok ? ($m['faiss'] ? 'faiss ' . ($m['faiss_version'] ?? '') : 'exacto') : null,
                       $ok ? null : ($done ? 'a tarefa terminou sem manifesto de índice' : 'a tarefa não terminou com sucesso'), ai_pj_now(), $v['id']]);
    }
}
function ai_emb_sync_projections(PDO $pdo, array $deps, array $rows): void {
    if (empty($deps['job_status'])) return;
    foreach ($rows as $a) {
        if ($a['status'] !== 'queued' || !$a['job_uuid']) continue;
        $js = ($deps['job_status'])($a['job_uuid']);
        $done = ai_emb_done($js);
        if ($done === null) continue;
        $ok = false; $sum = null; $err = $done ? null : 'a tarefa não terminou com sucesso';
        if ($done) {
            $h = !empty($deps['store']['head']) ? ($deps['store']['head'])('ai-derived', ai_emb_prefix_projection($a['uuid']) . '/out/projection.json') : null;
            $ok = is_array($h) && ($h['size'] ?? -1) > 0;
            if ($ok) $sum = ai_ds_json(['bytes' => (int)$h['size']]); else $err = 'a tarefa terminou sem projecção';
        }
        $pdo->prepare("UPDATE aiimg_emb_projections SET status=?, summary_json=?, error=?, updated_at=? WHERE id=?")->execute([$ok ? 'ready' : 'failed', $sum, $ok ? null : $err, ai_pj_now(), $a['id']]);
    }
}
function ai_emb_sync_analyses(PDO $pdo, array $deps, array $rows): void {
    if (empty($deps['job_status'])) return;
    foreach ($rows as $a) {
        if ($a['status'] !== 'queued' || !$a['job_uuid']) continue;
        $done = ai_emb_done(($deps['job_status'])($a['job_uuid']));
        if ($done === null) continue;
        $res = $done ? ai_emb_get_json($deps, ai_emb_prefix_analysis($a['uuid']) . '/out/result.json') : null;
        $ok = $done && $res && ($res['format'] ?? '') === 'pkdino-result/1';
        $sum = $ok ? ai_ds_json(['engine' => $res['index']['engine'] ?? null, 'elapsed_s' => $res['elapsed_s'] ?? null]) : null;
        $pdo->prepare("UPDATE aiimg_emb_analyses SET status=?, summary_json=?, error=?, updated_at=? WHERE id=?")
            ->execute([$ok ? 'ready' : 'failed', $sum, $ok ? null : ($done ? 'resultado ilegível ou em falta' : 'a tarefa não terminou com sucesso'), ai_pj_now(), $a['id']]);
    }
}

// ───────────────────────── API ─────────────────────────
function ai_emb_run_public(array $r, callable $uname): array {
    return ['id' => (int)$r['id'], 'uuid' => $r['uuid'], 'project_id' => (int)$r['project_id'], 'name' => $r['name'], 'scope' => ['kind' => $r['scope_kind'], 'id' => (int)$r['scope_id'], 'dataset_id' => $r['dataset_id'] !== null ? (int)$r['dataset_id'] : null],
            'model' => ['id' => $r['model_id'], 'version' => $r['model_version']], 'config' => json_decode($r['config_json'], true), 'kinds' => json_decode($r['kinds_json'], true), 'status' => $r['status'],
            'job_uuid' => $r['job_uuid'], 'count' => $r['count'] !== null ? (int)$r['count'] : null, 'failed' => $r['failed'] !== null ? (int)$r['failed'] : null, 'dims' => $r['dims'] !== null ? (int)$r['dims'] : null,
            'kinds_count' => $r['kinds_count_json'] ? json_decode($r['kinds_count_json'], true) : null, 'error' => $r['error'], 'created_by' => $uname((int)$r['created_by']), 'created_at' => $r['created_at']];
}
function ai_emb_version_public(array $v): array {
    return ['id' => (int)$v['id'], 'version' => (int)$v['version'], 'status' => $v['status'], 'job_uuid' => $v['job_uuid'], 'type' => $v['type'], 'dims' => $v['dims'] !== null ? (int)$v['dims'] : null,
            'count' => $v['count'] !== null ? (int)$v['count'] : null, 'engine' => $v['engine'], 'model' => ['id' => $v['model_id'], 'version' => $v['model_version']], 'config' => json_decode($v['config_json'], true),
            'runs' => json_decode($v['runs_json'], true), 'kinds' => $v['kinds_json'] ? json_decode($v['kinds_json'], true) : null, 'error' => $v['error'], 'created_at' => $v['created_at']];
}
function ai_emb_analysis_public(array $a, callable $uname): array {
    return ['id' => (int)$a['id'], 'uuid' => $a['uuid'], 'version_id' => (int)$a['version_id'], 'op' => $a['op'], 'params' => json_decode($a['params_json'], true), 'status' => $a['status'], 'job_uuid' => $a['job_uuid'],
            'summary' => $a['summary_json'] ? json_decode($a['summary_json'], true) : null, 'error' => $a['error'], 'created_by' => $uname((int)$a['created_by']), 'created_at' => $a['created_at']];
}
function ai_emb_model(PDO $pdo, string $id, string $ver): array {
    $v = function_exists('ai_mr_version') ? ai_mr_version($pdo, $id, $ver) : null;
    $m = $v ? json_decode($v['manifest'], true) : null;
    if (!$v || $v['status'] !== 'approved') ai_pj_fail(409, 'O modelo ' . $id . ' ' . $ver . ' não está aprovado no Model Registry');
    if (($m['entry']['package'] ?? '') !== AI_EMB_PKG || !in_array('embed', $m['tasks'] ?? [], true)) ai_pj_fail(422, 'O modelo não é um adaptador de embeddings do pacote ' . AI_EMB_PKG);
    return $m;
}
// Execuções acessíveis ao utilizador → [uuid => true]
function ai_emb_allowed_runs(PDO $pdo, array $runs, int $uid, bool $isAdmin): array {
    $ok = []; $cache = [];
    foreach ($runs as $r) {
        $p = (int)$r['project_id'];
        if (!isset($cache[$p])) { $c = ai_pj_ctx_or_null($pdo, $p, $uid, $isAdmin); $cache[$p] = $c && ai_pj_can($c, 'view'); }
        if ($cache[$p]) $ok[$r['uuid']] = true;
    }
    return $ok;
}
function ai_emb_put(array $deps, string $bucket, string $key, string $body, string $ct): void {
    if ($e = ($deps['store']['put'])($bucket, $key, $body, hash('sha256', $body), $ct)) ai_pj_fail(502, "MinIO ($bucket/$key): $e");
}

// Versão de índice acessível ao utilizador (404 se não vê o projecto); `ready` exige estado pronto. Devolve a linha com iuuid/pid/iname.
function ai_emb_version_for(PDO $pdo, int $vid, int $uid, bool $isAdmin, array $deps, bool $ready = true): array {
    $q = "SELECT v.*, i.uuid AS iuuid, i.project_id AS pid, i.name AS iname FROM aiimg_emb_versions v JOIN aiimg_emb_indexes i ON i.id=v.index_id WHERE v.id=?";
    $ver = ai_pj_row($pdo, $q, [$vid]);
    $pc = $ver ? ai_pj_ctx_or_null($pdo, (int)$ver['pid'], $uid, $isAdmin) : null;
    if (!$pc || !ai_pj_can($pc, 'view')) ai_pj_fail(404, 'Versão de índice não encontrada');
    if ($ver['status'] === 'queued') { ai_emb_sync_versions($pdo, $deps, [$ver], $ver['iuuid']); $ver = ai_pj_row($pdo, $q, [$vid]); }
    if ($ready && $ver['status'] !== 'ready') ai_pj_fail(409, 'O índice ainda não está pronto');
    return $ver;
}
// [execuções acessíveis (uuid→true), execuções da versão (uuid[])]
function ai_emb_allowed_for_version(PDO $pdo, array $ver, int $uid, bool $isAdmin): array {
    $uu = json_decode($ver['runs_json'], true) ?: [];
    $rr = [];
    foreach ($uu as $u) if ($r = ai_pj_row($pdo, "SELECT uuid, project_id FROM aiimg_emb_runs WHERE uuid=?", [$u])) $rr[] = $r;
    return [ai_emb_allowed_runs($pdo, $rr, $uid, $isAdmin), $uu];
}
function ai_emb_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps = []): array {
    if (!in_array($action, AI_EMB_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = in_array($action, AI_EMB_GET, true) ? $get : $in;
    $uname = fn(int $u) => $names[$u] ?? ($u ? "user$u" : '');
    $now = ai_pj_now();
    switch ($action) {
    case 'emb_models': {   // modelos de embeddings aprovados + servidores onde estão instalados
        $out = [];
        foreach ($pdo->query("SELECT * FROM aiimg_mr_versions WHERE status='approved' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $m = json_decode($v['manifest'], true);
            if (($m['entry']['package'] ?? '') !== AI_EMB_PKG || !in_array('embed', $m['tasks'] ?? [], true)) continue;
            $out[$v['model_id'] . '@' . $v['version']] = ['id' => $v['model_id'], 'version' => $v['version'], 'name' => $m['name'] ?? $v['model_id'], 'license' => $m['license'] ?? null,
                                                          'source' => $m['source'] ?? null, 'servers' => []];
        }
        foreach ($pdo->query("SELECT id, name, runtime_json FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $rt = $s['runtime_json'] ? (json_decode($s['runtime_json'], true) ?: []) : [];
            $plug = array_filter((array)($rt['plugins'] ?? []), fn($p) => str_starts_with((string)($p['id'] ?? ''), AI_EMB_PKG . '.'));
            foreach ((array)($rt['modelrt']['models'] ?? []) as $m)
                if (!empty($m['installed']) && isset($out[$m['id'] . '@' . $m['version']])) $out[$m['id'] . '@' . $m['version']]['servers'][] = ['id' => (int)$s['id'], 'name' => $s['name'], 'plugins' => count($plug)];
        }
        $e = [];
        return ['models' => array_values($out), 'defaults' => ai_emb_norm_config([], $e), 'license_note' => 'Aprovar o modelo no Registry equivale a aceitar a licença do modelo (DINOv3 License da Meta: ver packages/pkdino/LICENSE_NOTICE.md).'];
    }
    case 'emb_runs': {
        $vis = ai_pj_visible($pdo, $uid, $isAdmin);
        if (!$vis) return ['runs' => []];
        $in_ = implode(',', array_map('intval', array_keys($vis)));
        $rows = $pdo->query("SELECT * FROM aiimg_emb_runs WHERE project_id IN ($in_) ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        if (array_filter($rows, fn($r) => $r['status'] === 'queued')) { ai_emb_sync_runs($pdo, $deps, $rows); $rows = $pdo->query("SELECT * FROM aiimg_emb_runs WHERE project_id IN ($in_) ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC); }
        if (!empty($P['scope_kind']) && !empty($P['scope_id'])) $rows = array_values(array_filter($rows, fn($r) => $r['scope_kind'] === $P['scope_kind'] && (int)$r['scope_id'] === (int)$P['scope_id']));
        return ['runs' => array_map(fn($r) => ai_emb_run_public($r, $uname), $rows)];
    }
    case 'emb_run_create': {   // {version_id|collection_id, model_id, model_version, kinds[image|object], classes?, embedding?{…}, server_id?, name?}
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        ai_md_need($pdo, $S, 'run', $uid, 'emb_run_create');
        $man = ai_emb_model($pdo, (string)($P['model_id'] ?? ''), (string)($P['model_version'] ?? ''));
        $errs = [];
        $cfg = ai_emb_norm_config($P['embedding'] ?? [], $errs);
        $kinds = array_values(array_unique(is_array($P['kinds'] ?? null) ? $P['kinds'] : ['image']));
        if (!$kinds || array_diff($kinds, ['image', 'object'])) $errs[] = 'kinds: image e/ou object';
        if (in_array('object', $kinds, true) && $S['kind'] !== 'version') $errs[] = 'objectos anotados só numa versão de dataset (as anotações são do dataset)';
        if ($errs) ai_pj_fail(422, implode('; ', $errs));
        if (empty($deps['store']['put']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
        $classes = is_array($P['classes'] ?? null) ? array_map('intval', $P['classes']) : [];
        $uuid = ai_io_uuid();
        $shas = []; $items = []; $nImg = 0; $nObj = 0;
        $manifest = '';
        $after = 0;
        do {
            [$rows, $after] = ai_md_items($pdo, $S, $after, 2000);
            foreach ($rows as $r) {
                if (isset($shas[$r['sha256']])) continue;
                $shas[$r['sha256']] = (int)$r['size'];
                if (in_array('image', $kinds, true)) { $items[] = ['ref' => 'i:' . $r['sha256'], 'sha256' => $r['sha256'], 'kind' => 'image', 'dataset_id' => $S['dataset_id']]; $nImg++; }
            }
        } while ($after !== null && count($shas) < AI_EMB_MAX_IMAGES);
        if (!$shas) ai_pj_fail(422, 'Âmbito sem imagens');
        if (in_array('object', $kinds, true)) {
            $did = (int)$S['dataset_id'];
            $last = 0; $seen = [];
            do {
                $st = $pdo->prepare("SELECT a.id, a.uid, a.image_sha256, a.class_id, a.data_json, a.origin, a.status, a.model_name, a.model_version, a.confidence FROM aiimg_annotations a JOIN aiimg_items i ON i.sha256=a.image_sha256 JOIN aiimg_ds_members m ON m.item_id=i.id
                                     WHERE a.dataset_id=? AND a.is_current=1 AND a.category<>'rejected' AND a.status<>'rejected' AND m.version_id=? AND a.id>? ORDER BY a.id LIMIT 2000");
                $st->execute([$did, $S['id'], $last]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $r) {
                    $last = (int)$r['id'];
                    if (isset($seen[$r['uid']]) || ($classes && !in_array((int)$r['class_id'], $classes, true))) continue;
                    $box = function_exists('ai_wf_bbox') ? ai_wf_bbox(json_decode($r['data_json'], true) ?: []) : null;
                    if (!$box || $box[2] - $box[0] < 1 || $box[3] - $box[1] < 1) continue;
                    $seen[$r['uid']] = 1;
                    $it = ['ref' => 'o:' . $did . ':' . $r['uid'], 'sha256' => $r['image_sha256'], 'kind' => 'object', 'box' => array_map(fn($v) => round((float)$v, 1), $box), 'ann_uid' => $r['uid'], 'dataset_id' => $did];
                    if ($r['class_id'] !== null) $it['class'] = (int)$r['class_id'];
                    $it['origin'] = $r['origin']; $it['status'] = $r['status'];   // instantâneo no momento do cálculo (a vista de projecção colore por estes campos)
                    if ($r['model_name'] !== null && $r['model_name'] !== '') $it['model'] = $r['model_name'] . ($r['model_version'] ? ' ' . $r['model_version'] : '');
                    if ($r['confidence'] !== null) $it['confidence'] = round((float)$r['confidence'], 4);
                    $items[] = $it; $nObj++;
                }
            } while (count($rows) === 2000 && $nObj < AI_EMB_MAX_OBJECTS);
        }
        if (!$items) ai_pj_fail(422, 'Nada para calcular (sem anotações com região nesta versão?)');
        foreach ($shas as $sha => $size) $manifest .= ai_ds_json(['path' => $sha, 'sha256' => $sha, 'size' => $size]) . "\n";
        $spec = ai_ds_json(['format' => AI_EMB_EMBED_FORMAT, 'run' => $uuid, 'model' => ['id' => $P['model_id'], 'version' => $P['model_version']], 'embedding' => $cfg, 'kinds' => $kinds,
                            'scope' => ['kind' => $S['kind'], 'id' => $S['id'], 'name' => $S['name']]]);
        $pre = ai_emb_prefix_run($uuid);
        $itemsBody = implode("\n", array_map('ai_ds_json', $items)) . "\n";
        ai_emb_put($deps, 'ai-datasets', "$pre/images.jsonl", $manifest, 'application/x-ndjson');
        ai_emb_put($deps, 'ai-derived', "$pre/request/spec.json", $spec, 'application/json');
        ai_emb_put($deps, 'ai-derived', "$pre/request/items.jsonl", $itemsBody, 'application/x-ndjson');
        $jr = ($deps['job'])(['uuid' => $uuid, 'type' => AI_EMB_PKG . '.embed', 'name' => mb_substr('Embeddings ' . $P['model_id'] . ': ' . $S['name'], 0, 80), 'params' => (object)[],
                              'inputs' => [['kind' => 's3', 'ref' => "ai-datasets/$pre/images.jsonl", 'name' => 'imagens'], ['kind' => 's3', 'ref' => "ai-derived/$pre/request/", 'name' => 'pedido']],
                              'outputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/out/", 'name' => 'embeddings']],
                              'server_id' => !empty($P['server_id']) ? (int)$P['server_id'] : null, 'category' => 'batch', 'timeout' => 2 * 86400]);
        $name = mb_substr(trim((string)($P['name'] ?? '')) ?: ($S['name'] . ' · ' . $P['model_id']), 0, 160);
        $pdo->prepare("INSERT INTO aiimg_emb_runs (uuid, project_id, scope_kind, scope_id, dataset_id, name, model_id, model_version, config_json, kinds_json, status, job_uuid, created_by, created_at, updated_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,'queued',?,?,?,?)")
            ->execute([$uuid, $S['project_id'], $S['kind'], $S['id'], $S['dataset_id'], $name, $P['model_id'], $P['model_version'], ai_ds_json($cfg), ai_ds_json($kinds), $uuid, $uid, $now, $now]);
        ai_pj_audit($pdo, $uid, $S['project_id'], 'embeddings.run', $S['kind'] . ':' . $S['id'], ['model' => $P['model_id'] . ' ' . $P['model_version'], 'images' => $nImg, 'objects' => $nObj]);
        return ['ok' => true, 'uuid' => $uuid, 'images' => count($shas), 'items' => count($items), 'objects' => $nObj, 'warning' => $jr['warning'] ?? null];
    }
    case 'emb_indexes': {
        $vis = ai_pj_visible($pdo, $uid, $isAdmin);
        if (!$vis) return ['indexes' => []];
        $in_ = implode(',', array_map('intval', array_keys($vis)));
        $out = [];
        foreach ($pdo->query("SELECT * FROM aiimg_emb_indexes WHERE project_id IN ($in_) ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC) as $ix) {
            $st = $pdo->prepare("SELECT * FROM aiimg_emb_versions WHERE index_id=? ORDER BY version DESC");
            $st->execute([$ix['id']]);
            $vs = $st->fetchAll(PDO::FETCH_ASSOC);
            if (array_filter($vs, fn($v) => $v['status'] === 'queued')) { ai_emb_sync_versions($pdo, $deps, $vs, $ix['uuid']); $st->execute([$ix['id']]); $vs = $st->fetchAll(PDO::FETCH_ASSOC); }
            $out[] = ['id' => (int)$ix['id'], 'uuid' => $ix['uuid'], 'project_id' => (int)$ix['project_id'], 'name' => $ix['name'], 'created_at' => $ix['created_at'], 'versions' => array_map('ai_emb_version_public', $vs)];
        }
        return ['indexes' => $out];
    }
    case 'emb_index_create': {   // {project_id, name, run_ids[]|run_uuids[], index_id? (versão nova), type?, kinds?}
        $runsIn = is_array($P['run_uuids'] ?? null) ? $P['run_uuids'] : [];
        if (!$runsIn || count($runsIn) > 20) ai_pj_fail(422, 'run_uuids: 1 a 20 execuções de embeddings');
        $runs = [];
        foreach ($runsIn as $u) {
            $r = ai_pj_row($pdo, "SELECT * FROM aiimg_emb_runs WHERE uuid=?", [(string)$u]);
            if (!$r) ai_pj_fail(404, 'Execução de embeddings não encontrada');
            $c = ai_pj_ctx_or_null($pdo, (int)$r['project_id'], $uid, $isAdmin);
            if (!$c || !ai_pj_can($c, 'view')) ai_pj_fail(404, 'Execução de embeddings não encontrada');
            if ($r['status'] === 'queued') ai_emb_sync_runs($pdo, $deps, [$r]);
            $r = ai_pj_row($pdo, "SELECT * FROM aiimg_emb_runs WHERE id=?", [$r['id']]);
            if ($r['status'] !== 'ready') ai_pj_fail(409, 'A execução «' . $r['name'] . '» ainda não está pronta (' . $r['status'] . ')');
            $runs[$r['uuid']] = $r;
        }
        if (count(array_unique(array_map('ai_emb_space_key', $runs))) !== 1) ai_pj_fail(422, 'Só se juntam execuções com o mesmo modelo, versão, backend, tamanho, pooling e normalização');
        $first = reset($runs);
        $type = (string)($P['type'] ?? 'auto');
        if (!in_array($type, ['auto', 'flat', 'hnsw', 'ivf'], true)) ai_pj_fail(422, 'type: auto, flat, hnsw ou ivf');
        $kinds = is_array($P['kinds'] ?? null) ? array_values(array_intersect($P['kinds'], AI_EMB_KINDS)) : [];
        if (!empty($P['index_id'])) {
            $ix = ai_pj_row($pdo, "SELECT * FROM aiimg_emb_indexes WHERE id=?", [(int)$P['index_id']]);
            $pc = $ix ? ai_pj_ctx_or_null($pdo, (int)$ix['project_id'], $uid, $isAdmin) : null;
            if (!$pc) ai_pj_fail(404, 'Índice não encontrado');
        } else {
            $pc = ai_pj_ctx($pdo, (int)($P['project_id'] ?? 0), $uid, $isAdmin);
            $nm = trim((string)($P['name'] ?? ''));
            if ($nm === '') ai_pj_fail(422, 'name: dá um nome ao índice');
            $ix = null;
        }
        ai_pj_need($pdo, $pc, 'run', $uid, 'emb_index_create');
        if (empty($deps['store']['put']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
        if (!$ix) {
            $iu = ai_io_uuid();
            $pdo->prepare("INSERT INTO aiimg_emb_indexes (uuid, project_id, name, created_by, created_at) VALUES (?,?,?,?,?)")->execute([$iu, $pc['id'], mb_substr($nm, 0, 160), $uid, $now]);
            $ix = ai_pj_row($pdo, "SELECT * FROM aiimg_emb_indexes WHERE uuid=?", [$iu]);
        }
        $vn = (int)$pdo->query("SELECT COALESCE(MAX(version),0) FROM aiimg_emb_versions WHERE index_id=" . (int)$ix['id'])->fetchColumn() + 1;
        $pre = ai_emb_prefix_index($ix['uuid'], $vn);
        $spec = ai_ds_json(['index_uuid' => $ix['uuid'], 'version' => $vn, 'type' => $type, 'kinds' => $kinds, 'runs' => array_keys($runs)]);
        ai_emb_put($deps, 'ai-derived', "$pre/request/spec.json", $spec, 'application/json');
        $ju = ai_io_uuid();
        $inputs = [['kind' => 's3', 'ref' => "ai-derived/$pre/request/", 'name' => 'pedido']];
        foreach ($runs as $u => $r) $inputs[] = ['kind' => 's3', 'ref' => 'ai-derived/' . ai_emb_prefix_run($u) . '/out/', 'name' => 'embeddings ' . substr($u, 0, 8)];
        $jr = ($deps['job'])(['uuid' => $ju, 'type' => AI_EMB_PKG . '.index', 'name' => mb_substr('Índice ' . $ix['name'] . ' v' . $vn, 0, 80), 'params' => (object)[], 'inputs' => $inputs,
                              'outputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/out/", 'name' => 'índice']], 'server_id' => !empty($P['server_id']) ? (int)$P['server_id'] : null, 'category' => 'batch', 'timeout' => 86400]);
        $pdo->prepare("INSERT INTO aiimg_emb_versions (index_id, version, status, job_uuid, type, model_id, model_version, config_json, runs_json, kinds_json, created_by, created_at, updated_at)
                       VALUES (?,?,'queued',?,?,?,?,?,?,?,?,?,?)")
            ->execute([$ix['id'], $vn, $ju, $type, $first['model_id'], $first['model_version'], $first['config_json'], ai_ds_json(array_keys($runs)), $kinds ? ai_ds_json($kinds) : null, $uid, $now, $now]);
        ai_pj_audit($pdo, $uid, (int)$pc['id'], 'embeddings.index', $ix['uuid'] . ' v' . $vn, ['runs' => count($runs)]);
        return ['ok' => true, 'index_id' => (int)$ix['id'], 'version' => $vn, 'job_uuid' => $ju, 'warning' => $jr['warning'] ?? null];
    }
    case 'emb_analyze': {   // {version_id, op, params?, queries?[{ref}|{dataset_id, sha256, box?, ann_uid?, kind?}], server_id?}
        $ver = ai_pj_row($pdo, "SELECT v.*, i.uuid AS iuuid, i.project_id AS pid, i.name AS iname FROM aiimg_emb_versions v JOIN aiimg_emb_indexes i ON i.id=v.index_id WHERE v.id=?", [(int)($P['version_id'] ?? 0)]);
        $pc = $ver ? ai_pj_ctx_or_null($pdo, (int)$ver['pid'], $uid, $isAdmin) : null;
        if (!$pc || !ai_pj_can($pc, 'view')) ai_pj_fail(404, 'Versão de índice não encontrada');
        if ($ver['status'] === 'queued') ai_emb_sync_versions($pdo, $deps, [$ver], $ver['iuuid']);
        $ver = ai_pj_row($pdo, "SELECT v.*, i.uuid AS iuuid, i.project_id AS pid, i.name AS iname FROM aiimg_emb_versions v JOIN aiimg_emb_indexes i ON i.id=v.index_id WHERE v.id=?", [$ver['id']]);
        if ($ver['status'] !== 'ready') ai_pj_fail(409, 'O índice ainda não está pronto');
        $op = (string)($P['op'] ?? '');
        if (!in_array($op, AI_EMB_OPS, true)) ai_pj_fail(422, 'op: ' . implode(', ', AI_EMB_OPS));
        $errs = [];
        $params = ai_emb_params($op, $P['params'] ?? [], $errs);
        if ($errs) ai_pj_fail(422, implode('; ', $errs));
        $open = (int)$pdo->query("SELECT COUNT(*) FROM aiimg_emb_analyses WHERE created_by=" . (int)$uid . " AND status='queued'")->fetchColumn();
        if ($open >= AI_EMB_OPEN_PER_USER) ai_pj_fail(429, 'Tens ' . $open . ' análises por concluir: espera que terminem');
        $runUuids = json_decode($ver['runs_json'], true) ?: [];
        $runRows = [];
        foreach ($runUuids as $u) if ($r = ai_pj_row($pdo, "SELECT uuid, project_id FROM aiimg_emb_runs WHERE uuid=?", [$u])) $runRows[] = $r;
        $allowed = ai_emb_allowed_runs($pdo, $runRows, $uid, $isAdmin);
        if (!$allowed) ai_pj_fail(403, 'Sem acesso às origens deste índice');
        if ($op !== 'search' && count($allowed) !== count($runUuids)) ai_pj_fail(403, 'Esta operação usa todos os vectores do índice e não tens acesso a todas as suas origens');
        $queries = []; $qsha = [];
        if ($op === 'search') {
            $qs = is_array($P['queries'] ?? null) ? array_slice($P['queries'], 0, 20) : [];
            if (!$qs) ai_pj_fail(422, 'queries: pelo menos uma consulta');
            foreach ($qs as $q) {
                if (!is_array($q)) ai_pj_fail(422, 'consulta inválida');
                if (isset($q['ref'])) {
                    if (!is_string($q['ref']) || strlen($q['ref']) > 200) ai_pj_fail(422, 'ref inválida');
                    $queries[] = ['ref' => $q['ref']];
                    continue;
                }
                $sha = (string)($q['sha256'] ?? '');
                if (!preg_match('/^[0-9a-f]{64}$/', $sha)) ai_pj_fail(422, 'consulta: sha256 da imagem');
                $d = ai_ds_ctx($pdo, (int)($q['dataset_id'] ?? 0), $uid, $isAdmin);   // 404 se não vê o dataset
                if (!ai_an_image_in_ds($pdo, (int)$d['id'], $sha)) ai_pj_fail(404, 'A imagem não pertence a esse dataset');
                $box = null;
                if (isset($q['box'])) {
                    if (!is_array($q['box']) || count($q['box']) !== 4 || array_filter($q['box'], fn($v) => !is_numeric($v))) ai_pj_fail(422, 'box: [x1,y1,x2,y2]');
                    $box = array_map('floatval', $q['box']);
                }
                $queries[] = array_filter(['sha256' => $sha, 'box' => $box, 'ann_uid' => isset($q['ann_uid']) ? (string)$q['ann_uid'] : null, 'kind' => $box ? (isset($q['ann_uid']) ? 'object' : 'roi') : 'image', 'dataset_id' => (int)$d['id']], fn($v) => $v !== null);
                $qsha[$sha] = 1;
            }
        }
        $au = ai_io_uuid();
        $pre = ai_emb_prefix_analysis($au);
        $spec = ai_ds_json(['op' => $op, 'params' => (object)$params, 'queries' => $queries, 'allowed_runs' => array_keys($allowed)]);
        ai_emb_put($deps, 'ai-derived', "$pre/request/spec.json", $spec, 'application/json');
        $inputs = [['kind' => 's3', 'ref' => "ai-derived/$pre/request/", 'name' => 'pedido'], ['kind' => 's3', 'ref' => 'ai-derived/' . ai_emb_prefix_index($ver['iuuid'], (int)$ver['version']) . '/out/', 'name' => 'índice']];
        if ($qsha) {
            $mf = '';
            foreach ($qsha as $sha => $_) $mf .= ai_ds_json(['path' => $sha, 'sha256' => $sha, 'size' => 0]) . "\n";
            ai_emb_put($deps, 'ai-datasets', "$pre/queries.jsonl", $mf, 'application/x-ndjson');
            $inputs[] = ['kind' => 's3', 'ref' => "ai-datasets/$pre/queries.jsonl", 'name' => 'consultas'];
        }
        $jr = ($deps['job'])(['uuid' => $au, 'type' => AI_EMB_PKG . '.analyze', 'name' => mb_substr(['search' => 'Semelhança', 'duplicates' => 'Quase duplicados', 'cluster' => 'Clusters', 'outliers' => 'Outliers'][$op] . ': ' . $ver['iname'], 0, 80),
                              'params' => (object)[], 'inputs' => $inputs, 'outputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/out/", 'name' => 'resultado']],
                              'server_id' => !empty($P['server_id']) ? (int)$P['server_id'] : null, 'category' => $op === 'search' ? 'interactive' : 'batch', 'timeout' => 43200]);
        $pdo->prepare("INSERT INTO aiimg_emb_analyses (uuid, version_id, project_id, op, params_json, query_json, status, job_uuid, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,'queued',?,?,?,?)")
            ->execute([$au, $ver['id'], $ver['pid'], $op, ai_ds_json((object)$params), $queries ? ai_ds_json($queries) : null, $au, $uid, $now, $now]);
        return ['ok' => true, 'id' => (int)$pdo->lastInsertId(), 'uuid' => $au, 'warning' => $jr['warning'] ?? null];
    }
    case 'emb_project': {   // {version_id, method?, params…, server_id?} → trabalho pkdino.project (projecção 2D + análises) → versão nova e imutável da projecção
        $ver = ai_emb_version_for($pdo, (int)($P['version_id'] ?? 0), $uid, $isAdmin, $deps);
        $errs = [];
        $params = ai_emb_project_params($P['params'] ?? $P, $errs);
        if ($errs) ai_pj_fail(422, implode('; ', $errs));
        $allowed = ai_emb_allowed_for_version($pdo, $ver, $uid, $isAdmin);
        if (count($allowed[0]) !== count($allowed[1])) ai_pj_fail(403, 'A projecção usa todos os vectores do índice e não tens acesso a todas as suas origens');
        if (empty($deps['store']['put']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
        $open = (int)$pdo->query("SELECT COUNT(*) FROM aiimg_emb_projections WHERE created_by=" . (int)$uid . " AND status='queued'")->fetchColumn();
        if ($open >= AI_EMB_OPEN_PER_USER) ai_pj_fail(429, 'Tens ' . $open . ' projecções por concluir');
        $rev = (int)$pdo->query("SELECT COALESCE(MAX(rev),0) FROM aiimg_emb_projections WHERE version_id=" . (int)$ver['id'])->fetchColumn() + 1;
        $pu = ai_io_uuid();
        $pre = ai_emb_prefix_projection($pu);
        ai_emb_put($deps, 'ai-derived', "$pre/request/spec.json", ai_ds_json(['projection_uuid' => $pu, 'params' => (object)$params, 'allowed_runs' => array_keys($allowed[0])]), 'application/json');
        $jr = ($deps['job'])(['uuid' => $pu, 'type' => AI_EMB_PKG . '.project', 'name' => mb_substr(strtoupper($params['method']) . ' 2D: ' . $ver['iname'] . ' v' . $ver['version'], 0, 80), 'params' => (object)[],
                              'inputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/request/", 'name' => 'pedido'], ['kind' => 's3', 'ref' => 'ai-derived/' . ai_emb_prefix_index($ver['iuuid'], (int)$ver['version']) . '/out/', 'name' => 'índice']],
                              'outputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/out/", 'name' => 'projecção']], 'server_id' => !empty($P['server_id']) ? (int)$P['server_id'] : null, 'category' => 'batch', 'timeout' => 43200]);
        $pdo->prepare("INSERT INTO aiimg_emb_projections (uuid, version_id, rev, project_id, method, params_json, status, job_uuid, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,'queued',?,?,?,?)")
            ->execute([$pu, $ver['id'], $rev, $ver['pid'], $params['method'], ai_ds_json((object)$params), $pu, $uid, $now, $now]);
        ai_pj_audit($pdo, $uid, (int)$ver['pid'], 'embeddings.project', $ver['iuuid'] . ' v' . $ver['version'] . ' p' . $rev, ['method' => $params['method']]);
        return ['ok' => true, 'uuid' => $pu, 'rev' => $rev, 'warning' => $jr['warning'] ?? null];
    }
    case 'emb_projections': {   // ?version_id → projecções da versão de índice (mais recentes primeiro)
        $ver = ai_emb_version_for($pdo, (int)($P['version_id'] ?? 0), $uid, $isAdmin, $deps, false);
        $st = $pdo->prepare("SELECT * FROM aiimg_emb_projections WHERE version_id=? ORDER BY rev DESC LIMIT 40");
        $st->execute([$ver['id']]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (array_filter($rows, fn($r) => $r['status'] === 'queued')) { ai_emb_sync_projections($pdo, $deps, $rows); $st->execute([$ver['id']]); $rows = $st->fetchAll(PDO::FETCH_ASSOC); }
        return ['projections' => array_map(fn($r) => ['id' => (int)$r['id'], 'uuid' => $r['uuid'], 'rev' => (int)$r['rev'], 'method' => $r['method'], 'params' => json_decode($r['params_json'], true), 'status' => $r['status'],
            'job_uuid' => $r['job_uuid'], 'summary' => $r['summary_json'] ? json_decode($r['summary_json'], true) : null, 'error' => $r['error'], 'created_by' => $uname((int)$r['created_by']), 'created_at' => $r['created_at']], $rows)];
    }
    case 'emb_projection_data': {   // ?uuid → projection.json tal como o servidor o gerou (transmitido sem decodificar)
        $a = ai_pj_row($pdo, "SELECT p.*, v.runs_json, v.index_id FROM aiimg_emb_projections p JOIN aiimg_emb_versions v ON v.id=p.version_id WHERE p.uuid=?", [(string)($P['uuid'] ?? '')]);
        $pc = $a ? ai_pj_ctx_or_null($pdo, (int)$a['project_id'], $uid, $isAdmin) : null;
        if (!$pc || !ai_pj_can($pc, 'view')) ai_pj_fail(404, 'Projecção não encontrada');
        if ($a['status'] !== 'ready') ai_pj_fail(409, 'A projecção ainda não está pronta');
        $runRows = [];
        foreach (json_decode($a['runs_json'], true) ?: [] as $u) if ($r = ai_pj_row($pdo, "SELECT uuid, project_id FROM aiimg_emb_runs WHERE uuid=?", [$u])) $runRows[] = $r;
        if (count(ai_emb_allowed_runs($pdo, $runRows, $uid, $isAdmin)) !== count($runRows)) ai_pj_fail(403, 'Sem acesso a todas as origens desta projecção');
        if (empty($deps['store']['get'])) ai_pj_fail(409, 'Armazenamento (MinIO) indisponível');
        $body = ($deps['store']['get'])('ai-derived', ai_emb_prefix_projection($a['uuid']) . '/out/projection.json');
        if (!is_string($body) || $body === '') ai_pj_fail(502, 'Projecção indisponível no MinIO');
        return ['_raw' => $body];
    }
    case 'emb_analyses': {   // ?version_id → análises recentes do índice (do projecto)
        $ver = ai_pj_row($pdo, "SELECT v.*, i.project_id AS pid FROM aiimg_emb_versions v JOIN aiimg_emb_indexes i ON i.id=v.index_id WHERE v.id=?", [(int)($P['version_id'] ?? 0)]);
        $pc = $ver ? ai_pj_ctx_or_null($pdo, (int)$ver['pid'], $uid, $isAdmin) : null;
        if (!$pc) ai_pj_fail(404, 'Versão de índice não encontrada');
        $st = $pdo->prepare("SELECT * FROM aiimg_emb_analyses WHERE version_id=? ORDER BY id DESC LIMIT 40");
        $st->execute([$ver['id']]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (array_filter($rows, fn($r) => $r['status'] === 'queued')) { ai_emb_sync_analyses($pdo, $deps, $rows); $st->execute([$ver['id']]); $rows = $st->fetchAll(PDO::FETCH_ASSOC); }
        return ['analyses' => array_map(fn($r) => ai_emb_analysis_public($r, $uname), $rows)];
    }
    case 'emb_analysis_get': {   // ?id|uuid → estado e, se terminou, o resultado filtrado pelo que o utilizador pode ver
        $a = ai_pj_row($pdo, "SELECT * FROM aiimg_emb_analyses WHERE " . (!empty($P['uuid']) ? 'uuid=?' : 'id=?'), [!empty($P['uuid']) ? (string)$P['uuid'] : (int)($P['id'] ?? 0)]);
        $pc = $a ? ai_pj_ctx_or_null($pdo, (int)$a['project_id'], $uid, $isAdmin) : null;
        if (!$pc) ai_pj_fail(404, 'Análise não encontrada');
        if ($a['status'] === 'queued') { ai_emb_sync_analyses($pdo, $deps, [$a]); $a = ai_pj_row($pdo, "SELECT * FROM aiimg_emb_analyses WHERE id=?", [$a['id']]); }
        $out = ['analysis' => ai_emb_analysis_public($a, $uname)];
        if ($a['status'] === 'ready') {
            $ver = ai_pj_row($pdo, "SELECT v.runs_json FROM aiimg_emb_versions v WHERE v.id=?", [$a['version_id']]);
            $runRows = [];
            foreach (json_decode($ver['runs_json'], true) ?: [] as $u) if ($r = ai_pj_row($pdo, "SELECT uuid, project_id FROM aiimg_emb_runs WHERE uuid=?", [$u])) $runRows[] = $r;
            $res = ai_emb_get_json($deps, ai_emb_prefix_analysis($a['uuid']) . '/out/result.json');
            if ($res === null) ai_pj_fail(502, 'Resultado indisponível no MinIO');
            $out['result'] = ai_emb_filter_result($res, ai_emb_allowed_runs($pdo, $runRows, $uid, $isAdmin));
        }
        return $out;
    }
    }
    ai_pj_fail(400, 'Acção desconhecida');
    return [];
}
