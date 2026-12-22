<?php
// api/aiimage_experiments.php — página Experiments: consultar, pesquisar e comparar treinos (Training Manager) e inferências em lote (Grounding DINO, SAM 3).
//   xp_list      experiências do dataset (ou do projecto), com métricas, latência, memória e dimensão do modelo; pesquisa por texto
//   xp_get       uma experiência: métricas por conjunto e classe, matriz de confusão, evolução, configuração e origem (com verificações)
//   xp_compare   2 a 6 experiências lado a lado, com avisos quando os números não são comparáveis
//   xp_analyze   lança a análise de erros (pkactive.analyze, só CPU) sobre previsões já guardadas: não volta a correr o modelo
//   xp_items     falsos positivos, falsos negativos e exemplos difíceis (só da validação)
//   xp_select    envia esses exemplos para anotar ou rever (selecção do Data Explorer, aberta no Annotation Studio)
// Regras:
//   • Não há um segundo registo: uma experiência é uma leitura do que Training, Grounding DINO, SAM 3 e Active Learning já gravam. Só a análise de erros é nova.
//     (Por isso não se usa MLflow: ver AIIMAGE_ARCHITECTURE.md §4.32.)
//   • O conjunto de teste só dá números agregados. Exemplos do teste nunca se guardam, mostram ou enviam para anotar, mesmo que um servidor os devolva.
//   • O PK não calcula métricas: a tarefa corre num servidor; aqui valida-se e mostra-se.
//   • Nada altera anotações, classes, modelos ou resultados.
// Testes: tests/aiimage/test_experiments.py e tests/aiimage/ui/experiments.test.js

require_once __DIR__ . '/aiimage_training.php';

const AI_XP_ACTIONS = ['xp_list', 'xp_get', 'xp_compare', 'xp_analyze', 'xp_items', 'xp_select'];
const AI_XP_GET = ['xp_list', 'xp_get', 'xp_compare', 'xp_items'];
const AI_XP_FORMAT = 'pkexperiment-analysis/1';
const AI_XP_MAX = 500;             // experiências por lista
const AI_XP_ITEMS_MAX = 3000;      // = ITEMS_MAX de al_analyze.py
const AI_XP_STALE_MIN = 10;
const AI_XP_BATCH = ['gd' => ['aiimg_gd_batches', 'grounding', 'Grounding DINO', 'pkgrounding'], 'sam' => ['aiimg_sam_batches', 'sam3', 'SAM 3', 'pksam3']];
const AI_XP_TYPES = [
    'fp' => ['class' => 'Outra classe', 'duplicate' => 'Repetida', 'place' => 'Mal colocada', 'background' => 'Sem objecto'],
    'fn' => ['class' => 'Trocada por outra', 'weak' => 'Confiança baixa', 'place' => 'Mal colocada', 'missed' => 'Não vista'],
    'hard' => ['weak' => 'Certa com pouca confiança', 'loose' => 'Certa com caixa folgada'],
];

function ai_xp_schema(PDO $pdo): void {
    $lite = ai_ds_sqlite($pdo);
    $id = $lite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $dt = $lite ? 'TEXT' : 'DATETIME'; $big = $lite ? 'TEXT' : 'MEDIUMTEXT';
    $o = $lite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $ix = fn(string $s) => $lite ? '' : ", $s";
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_xp_analyses (id $id, uuid CHAR(36) NOT NULL UNIQUE, ref VARCHAR(48) NOT NULL, split VARCHAR(5) NOT NULL, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL,
        truth_sha CHAR(64) NOT NULL, config_json $big NOT NULL, status VARCHAR(12) NOT NULL, result_json $big NULL, error VARCHAR(500) NULL, created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL"
        . $ix('INDEX idx_ref (ref, split), INDEX idx_st (status), INDEX idx_ds (dataset_id)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_xp_items (analysis_id INT NOT NULL, sha256 CHAR(64) NOT NULL, score DOUBLE NOT NULL, fp INT NOT NULL, fn INT NOT NULL, hard INT NOT NULL, data_json " . ($lite ? 'TEXT' : 'MEDIUMTEXT') . " NOT NULL,
        PRIMARY KEY (analysis_id, sha256)" . $ix('INDEX idx_score (analysis_id, score)') . ")$o");
}

// ───────────────────────── validação do que vem do servidor ─────────────────────────
function ai_xp_num($v, float $lo, float $hi): ?float { return (is_int($v) || is_float($v)) && is_finite((float)$v) ? max($lo, min($hi, (float)$v)) : null; }
function ai_xp_row($r): array {
    $o = [];
    foreach (['ap50', 'ap', 'precision', 'recall', 'f1', 'iou', 'count_exact'] as $k) $o[$k] = ai_xp_num($r[$k] ?? null, 0, 1);
    $o['count_mae'] = ai_xp_num($r['count_mae'] ?? null, 0, 1e6); $o['count_bias'] = ai_xp_num($r['count_bias'] ?? null, -1e6, 1e6);
    foreach (['images', 'gt', 'tp', 'fp', 'fn'] as $k) $o[$k] = max(0, (int)(is_numeric($r[$k] ?? null) ? $r[$k] : 0));
    return $o;
}
function ai_xp_clean($m, array $classes, string $sha, string $uuid): ?array {   // $classes: [id => nome] do pedido
    if (!is_array($m) || ($m['format'] ?? '') !== AI_XP_FORMAT || ($m['truth_sha'] ?? '') !== $sha || ($m['analysis'] ?? '') !== $uuid || !is_array($m['total'] ?? null) || !is_array($m['classes'] ?? null)) return null;
    $ids = $m['confusion']['ids'] ?? null; $M = $m['confusion']['m'] ?? null;
    if (!is_array($ids) || !ai_xp_islist($ids) || !is_array($M) || count($M) !== count($ids) + 1 || count(array_unique($ids, SORT_REGULAR)) !== count($ids)) return null;
    foreach ($ids as $i) if (!is_int($i) || !isset($classes[$i])) return null;
    $mm = [];
    foreach ($M as $r) {
        if (!is_array($r) || count($r) !== count($ids) + 1) return null;
        foreach ($r as $v) if (!is_int($v) || $v < 0) return null;
        $mm[] = array_values($r);
    }
    $cl = [];
    foreach ($m['classes'] as $id => $r) if (isset($classes[$id]) && is_array($r)) $cl[] = ['id' => (int)$id, 'name' => $classes[$id]] + ai_xp_row($r);
    $ty = [];
    foreach (AI_XP_TYPES as $k => $t) foreach ($t as $c => $_) if (is_int($m['types'][$k][$c] ?? null) && $m['types'][$k][$c] > 0) $ty[$k][$c] = $m['types'][$k][$c];
    return ['images' => max(0, (int)($m['images'] ?? 0)), 'missing' => max(0, (int)($m['missing'] ?? 0)), 'conf' => ai_xp_num($m['conf'] ?? null, 0, 1), 'conf_from' => ($m['conf_from'] ?? '') === 'given' ? 'given' : 'best_f1',
            'total' => ai_xp_row($m['total']), 'classes' => $cl, 'confusion' => ['ids' => $ids, 'm' => $mm], 'types' => $ty, 'items_total' => max(0, (int)($m['items_total'] ?? 0))];
}
function ai_xp_islist(array $a): bool { return !$a || array_keys($a) === range(0, count($a) - 1); }   // array_is_list só existe a partir do PHP 8.1
function ai_xp_errors($l, array $classes): array {
    $o = [];
    foreach (array_slice(is_array($l) ? $l : [], 0, 60) as $e) {
        if (!is_array($e) || !isset(AI_XP_TYPES[$e['k'] ?? ''][$e['t'] ?? '']) || !isset($classes[$e['c'] ?? '']) || !is_array($e['b'] ?? null) || count($e['b']) !== 4) continue;
        $b = array_map(fn($v) => ai_xp_num($v, -1e6, 1e6), array_values($e['b']));
        if (in_array(null, $b, true) || $b[2] <= $b[0] || $b[3] <= $b[1]) continue;
        $o[] = ['k' => $e['k'], 't' => $e['t'], 'c' => (int)$e['c'], 'b' => $b] + (isset($classes[$e['o'] ?? '']) ? ['o' => (int)$e['o']] : []) + (($s = ai_xp_num($e['s'] ?? null, 0, 1)) !== null ? ['s' => $s] : []) + (($v = ai_xp_num($e['v'] ?? null, 0, 1)) !== null ? ['v' => $v] : []);
    }
    return $o;
}
function ai_xp_text(array $e, array $classes): string {
    $n = fn($i) => '«' . ($classes[$i] ?? "#$i") . '»'; $c = $n($e['c']); $o = isset($e['o']) ? $n($e['o']) : 'outra classe';
    $s = isset($e['s']) ? ' (confiança ' . number_format($e['s'], 2, ',', '') . ')' : '';
    switch ($e['k'] . '.' . $e['t']) {
    case 'fp.class': return "O modelo diz $c$s; está anotado $o";
    case 'fp.duplicate': return "$c apontado outra vez no mesmo objecto$s";
    case 'fp.place': return "$c com a caixa mal colocada$s";
    case 'fp.background': return "$c$s onde não há anotação";
    case 'fn.class': return "$c anotado; o modelo diz $o";
    case 'fn.weak': return "$c visto com confiança abaixo do limiar$s";
    case 'fn.place': return "$c anotado; o modelo colocou mal a caixa";
    case 'fn.missed': return "$c anotado que o modelo não viu";
    case 'hard.weak': return "$c certo por pouco$s";
    }
    return "$c certo, mas com a caixa folgada" . (isset($e['v']) ? ' (IoU ' . number_format($e['v'], 2, ',', '') . ')' : '');
}

// ───────────────────────── experiências (leitura do que já existe) ─────────────────────────
function ai_xp_memo(?string $k, ?callable $f = null) {   // evita repetir a mesma consulta em cada linha da lista; limpa-se em cada pedido
    static $c = [];
    if ($k === null) return $c = [];
    return array_key_exists($k, $c) ? $c[$k] : $c[$k] = $f();
}
function ai_xp_test(PDO $pdo, int $did): array {   // imagens de teste em QUALQUER versão do dataset: nunca se mostram como exemplo
    $st = $pdo->prepare("SELECT DISTINCT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id JOIN aiimg_ds_versions v ON v.id=m.version_id WHERE v.dataset_id=? AND m.split='test'"); $st->execute([$did]);
    return array_flip($st->fetchAll(PDO::FETCH_COLUMN));
}
function ai_xp_size(PDO $pdo, string $id, ?string $ver): array {   // [modelo no registo, dimensão dos pesos]
    if ($ver === null || $ver === '') return [null, null];
    $v = ai_xp_memo("mr:$id@$ver", fn() => ai_mr_version($pdo, $id, $ver)); $m = $v ? json_decode($v['manifest'], true) : null;
    return [$v ? ['status' => $v['status'], 'source' => $m['source'] ?? null, 'weights' => $m['weights'] ?? [], 'name' => $m['name'] ?? $id, 'license' => $m['license']['spdx'] ?? null] : null, $m ? array_sum(array_column($m['weights'] ?? [], 'size')) : null];
}
function ai_xp_analyses(PDO $pdo, string $ref): array {   // por conjunto: a última pronta; se não houver, a última
    $o = [];
    $st = $pdo->prepare('SELECT * FROM aiimg_xp_analyses WHERE ref=? ORDER BY id'); $st->execute([$ref]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) if (($o[$a['split']]['status'] ?? '') !== 'ready' || $a['status'] === 'ready') $o[$a['split']] = $a;
    return $o;
}
// Medida (o que a avaliação do treino ou do Active Learning mediu) + o que só a análise sabe
function ai_xp_eval(?array $base, ?array $a, ?string $sha): ?array {
    $r = $a && $a['status'] === 'ready' && ($sha === null || $a['truth_sha'] === $sha) ? json_decode($a['result_json'], true) : null;
    if (!$base && !$r) return null;
    $x = $base ?? ['images' => $r['images'], 'conf' => $r['conf'], 'conf_from' => $r['conf_from'], 'total' => $r['total'], 'classes' => $r['classes']];
    if ($r && $base) {
        $add = ['iou' => 1, 'count_mae' => 1, 'count_bias' => 1, 'count_exact' => 1]; $by = array_column($r['classes'], null, 'id');
        $x['total'] += array_intersect_key($r['total'], $add);
        foreach ($x['classes'] as &$c) $c += array_intersect_key($by[$c['id']] ?? [], $add);
        unset($c);
    }
    return $x + ['truth_sha' => $sha ?? $a['truth_sha'], 'analysis' => $a ? $a['uuid'] : null];
}
function ai_xp_apub(array $an, array $names): array { return array_map(fn($a) => ['uuid' => $a['uuid'], 'status' => $a['status'], 'error' => $a['error'], 'by' => $names[$a['created_by']] ?? null, 'at' => $a['created_at']], $an); }

function ai_xp_train(PDO $pdo, array $r, array $S, array $names): array {
    $c = json_decode($r['config_json'], true); $s = $r['summary_json'] ? json_decode($r['summary_json'], true) : null; $ref = 'tr:' . $r['uuid'];
    $e = ai_tr_evals($pdo, (int)$r['id']); $an = ai_xp_analyses($pdo, $ref); [$mv, $size] = ai_xp_size($pdo, $r['model_id'], $r['model_version']); $ev = [];
    foreach (['val', 'test'] as $sp) $ev[$sp] = $e[$sp] ? ai_xp_eval($e[$sp], $an[$sp] ?? null, $c['truth'][$sp]['sha256'] ?? null) : null;
    $st = ['done' => 'done', 'failed' => 'failed', 'cancelled' => 'cancelled'][$r['status']] ?? 'running';
    return ['ref' => $ref, 'uuid' => $r['uuid'], 'kind' => 'train', 'source' => 'tr', 'tool' => AI_TR_FW[$r['framework']]['label'] ?? $r['framework'], 'name' => $r['name'], 'status' => $st, 'error' => $r['error'], 'created_by' => $names[$r['created_by']] ?? null, 'created_at' => $r['created_at'],
            'seconds' => $s['seconds'] ?? null, 'epochs' => $s['epochs'] ?? null, 'model' => ['id' => $r['model_id'], 'version' => $r['model_version'], 'status' => $mv['status'] ?? null, 'size' => $size], 'base' => ['id' => $c['base']['id'], 'version' => $c['base']['version']],
            'dataset' => $c['dataset'], 'classes' => array_map(fn($x) => ['id' => $x['id'], 'name' => $x['name']], $c['classes']), 'params' => $c['params'], 'images' => array_sum($c['images']), 'evals' => $ev,
            'ms' => $e['test']['ms_per_image'] ?? $e['val']['ms_per_image'] ?? null, 'vram_mb' => $e['val']['peak_vram_mb'] ?? null, 'train_vram_mb' => $s['peak_vram_mb'] ?? null, 'analyses' => ai_xp_apub($an, $names), 'assumed' => !empty($c['assume_complete'])];
}
function ai_xp_batch(PDO $pdo, string $k, array $b, array $S, array $names): array {
    $cfg = json_decode($b['config_json'], true) ?: []; $s = $b['summary_json'] ? (json_decode($b['summary_json'], true) ?: []) : []; $pr = json_decode($b['prompts_json'], true) ?: []; $ref = "$k:" . $b['uuid'];
    $an = ai_xp_analyses($pdo, $ref); $al = ai_xp_al($pdo, (int)$b['dataset_id'])[$b['uuid']] ?? null; $all = ai_an_classes($S['c']['d']) ?? [];
    [$mv, $size] = ai_xp_size($pdo, $b['model_id'], $b['model_version']); $cl = [];
    foreach ($pr as $p) if (isset($p['class_id'])) $cl[(int)$p['class_id']] = ['id' => (int)$p['class_id'], 'name' => $all[(int)$p['class_id']] ?? "#{$p['class_id']}"];
    $m = $al ? $al['m'] : null;
    if ($m) $m = ['images' => $m['images'], 'conf' => $m['conf'], 'conf_from' => 'given', 'total' => ai_xp_row($m['total']), 'classes' => array_values(array_map(fn($i, $x) => ['id' => (int)$i, 'name' => $all[$i] ?? "#$i"] + ai_xp_row($x), array_keys($m['classes']), $m['classes']))];
    if ($m) { $z = array_flip(['iou', 'count_mae', 'count_bias', 'count_exact']); $m['total'] = array_diff_key($m['total'], $z); foreach ($m['classes'] as &$x) $x = array_diff_key($x, $z); unset($x); }
    $v = $S['c']['v'];
    if ((int)$v['id'] !== (int)$b['version_id']) $v = ai_pj_row($pdo, 'SELECT * FROM aiimg_ds_versions WHERE id=?', [$b['version_id']]) ?: ['number' => null, 'status' => null, 'manifest_sha256' => null];
    $par = array_filter($cfg, 'is_scalar');
    foreach ($pr as $i => $p) if (is_string($p['text'] ?? null)) $par['frase: ' . ($all[(int)($p['class_id'] ?? -1)] ?? ($i + 1))] = $p['text'];
    return ['ref' => $ref, 'uuid' => $b['uuid'], 'kind' => 'infer', 'source' => $k, 'tool' => AI_XP_BATCH[$k][2], 'name' => $b['name'], 'status' => ['ready' => 'done', 'failed' => 'failed'][$b['status']] ?? 'running', 'error' => $b['error'], 'created_by' => $names[$b['created_by']] ?? null, 'created_at' => $b['created_at'],
            'seconds' => isset($s['seconds']) ? (int)$s['seconds'] : null, 'epochs' => null, 'model' => ['id' => $b['model_id'], 'version' => $b['model_version'], 'status' => $mv['status'] ?? null, 'size' => $size], 'base' => null,
            'dataset' => ['id' => (int)$b['dataset_id'], 'version_id' => (int)$b['version_id'], 'number' => $v['number'] !== null ? (int)$v['number'] : null, 'name' => $S['c']['d']['name'], 'manifest_sha256' => $v['status'] === 'published' ? $v['manifest_sha256'] : null],
            'classes' => array_values($cl), 'params' => $par, 'images' => isset($s['images']) ? (int)$s['images'] : null, 'evals' => ['val' => ai_xp_eval($m, $an['val'] ?? null, $al['sha'] ?? null), 'test' => null],
            'ms' => ai_xp_num($s['stats']['total_ms']['p50'] ?? null, 0, 1e9), 'vram_mb' => ($vm = ai_xp_num($s['stats']['peak_vram_mb'] ?? null, 0, 1e7)) !== null ? (int)$vm : null, 'train_vram_mb' => null, 'analyses' => ai_xp_apub($an, $names),
            'assumed' => !empty(json_decode($an['val']['config_json'] ?? '{}', true)['assumed']) || !empty($al['assumed'])];
}
function ai_xp_al(PDO $pdo, int $did): array {   // medições do Active Learning (validação congelada do ciclo), por lote
    return ai_xp_memo("al:$did", fn() => ai_xp_al_read($pdo, $did));
}
function ai_xp_al_read(PDO $pdo, int $did): array {
    $st = $pdo->prepare("SELECT e.source_json, e.metrics_json, c.uuid AS cycle, c.eval_json FROM aiimg_al_evals e JOIN aiimg_al_cycles c ON c.id=e.cycle_id WHERE c.dataset_id=? AND e.status='ready' ORDER BY e.id"); $st->execute([$did]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $s = json_decode($r['source_json'], true); $m = json_decode((string)$r['metrics_json'], true); $ev = json_decode((string)$r['eval_json'], true);
        if ($m && isset($s['batch'])) $o[$s['batch']] = ['cycle' => $r['cycle'], 'm' => $m, 'sha' => $m['truth_sha'], 'assumed' => !empty($ev['assumed']), 'classes' => array_values(array_intersect($ev['classes'] ?? [], $s['classes'] ?? []))];
    }
    return $o;
}
function ai_xp_batches(PDO $pdo, int $uid, bool $isAdmin, array $names, array $deps): void {   // actualiza os lotes que terminaram
    ai_gd_api($pdo, 'gd_batches', 'GET', $uid, $isAdmin, $names, [], [], $deps);
    ai_sam_api($pdo, 'sam_batches', 'GET', $uid, $isAdmin, $names, [], [], $deps);
}
// Referência «tr:uuid» | «gd:uuid» | «sam:uuid» → [linha, âmbito, tipo]; 404 se não existe ou a pessoa não vê o dataset
function ai_xp_find(PDO $pdo, $ref, int $uid, bool $isAdmin, array $deps, array $names, string $cap = 'view'): array {
    if (!is_string($ref) || !preg_match('/^(tr|gd|sam):([0-9a-f-]{36})$/D', $ref, $m)) ai_pj_fail(422, 'ref: tr:, gd: ou sam: e o identificador');
    $row = fn() => ai_pj_row($pdo, 'SELECT * FROM ' . ($m[1] === 'tr' ? 'aiimg_tr_runs' : AI_XP_BATCH[$m[1]][0]) . ' WHERE uuid=?', [$m[2]]);
    $r = $row();
    if (!$r) ai_pj_fail(404, 'Experiência não encontrada');
    $S = ai_md_scope($pdo, ['version_id' => (int)$r['version_id']], $uid, $isAdmin);
    ai_md_need($pdo, $S, $cap, $uid, 'experiments');
    if ($m[1] !== 'tr' && $r['status'] === 'queued') { ai_xp_batches($pdo, $uid, $isAdmin, $names, $deps); $r = $row(); }
    return [$r, $S, $m[1]];
}
function ai_xp_norm(PDO $pdo, array $f, array $names): array { return $f[2] === 'tr' ? ai_xp_train($pdo, $f[0], $f[1], $names) : ai_xp_batch($pdo, $f[2], $f[0], $f[1], $names); }
function ai_xp_match(array $x, string $q): bool {   // todas as palavras, em qualquer campo descritivo
    $p = [];
    foreach ($x['params'] as $k => $v) $p[] = "$k=" . (is_bool($v) ? ($v ? 'true' : 'false') : $v);
    $h = mb_strtolower(implode(' ', array_merge([$x['name'], $x['tool'], $x['model']['id'], $x['model']['version'], $x['base']['id'] ?? '', $x['dataset']['name'], 'v' . $x['dataset']['number'], $x['created_by'], $x['uuid']], array_column($x['classes'], 'name'), $p)));
    foreach (preg_split('/\s+/u', mb_strtolower(trim($q)), -1, PREG_SPLIT_NO_EMPTY) as $w) if (!str_contains($h, $w)) return false;
    return true;
}

// ───────────────────────── análise de erros ─────────────────────────
function ai_xp_start(PDO $pdo, string $ref, string $split, array $S, array $x, array $deps, int $uid): string {   // $x: truth, conf, classes[id=>nome], pred (ref S3 com / no fim), pred_classes, assumed, server_id
    $u = ai_io_uuid(); $now = ai_pj_now(); $sha = hash('sha256', $x['truth']); $cl = [];
    foreach ($x['classes'] as $i => $n) $cl[] = ['id' => (int)$i, 'name' => $n];
    ai_emb_put($deps, 'ai-derived', "experiments/$u/request/spec.json", ai_ds_json(['format' => AI_XP_FORMAT, 'analysis' => $u, 'ref' => $ref, 'split' => $split, 'truth_sha' => $sha, 'conf' => $x['conf'], 'classes' => $cl, 'pred_classes' => $x['pred_classes'] ?? null, 'items' => $split === 'val']), 'application/json');
    ai_emb_put($deps, 'ai-derived', "experiments/$u/request/truth.jsonl", $x['truth'], 'application/x-ndjson');
    $pdo->prepare("INSERT INTO aiimg_xp_analyses (uuid, ref, split, project_id, dataset_id, version_id, truth_sha, config_json, status, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,'running',?,?,?)")
        ->execute([$u, $ref, $split, $S['project_id'], $S['dataset_id'], $S['id'], $sha, ai_ds_json(['classes' => $cl, 'conf' => $x['conf'], 'pred' => $x['pred'], 'assumed' => !empty($x['assumed'])]), $uid, $now, $now]);
    try {
        ($deps['job'])(['uuid' => $u, 'type' => AI_AL_PKG . '.analyze', 'name' => mb_substr(($split === 'test' ? 'Análise do teste: ' : 'Análise de erros: ') . $x['name'], 0, 80), 'params' => (object)[],
            'inputs' => [['kind' => 's3', 'ref' => "ai-derived/experiments/$u/request/", 'name' => 'referência'], ['kind' => 's3', 'ref' => $x['pred'], 'name' => 'previsões']],
            'outputs' => [['kind' => 's3', 'ref' => "ai-derived/experiments/$u/{run_id}/", 'name' => 'análise']], 'server_id' => $x['server_id'], 'category' => 'batch', 'timeout' => 43200]);
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE aiimg_xp_analyses SET status='failed', error=?, updated_at=? WHERE uuid=?")->execute([ai_al_err($e), $now, $u]);
        throw $e;
    }
    return $u;
}
function ai_xp_analyze(PDO $pdo, array $f, array $P, array $deps, int $uid): array {
    [$r, $S, $k] = $f; $ref = "$k:" . $r['uuid']; $an = ai_xp_analyses($pdo, $ref); $sid = !empty($P['server_id']) ? (int)$P['server_id'] : null; $out = [];
    if (empty($deps['store']['put']) || empty($deps['store']['get']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
    $free = fn(string $sp) => !in_array($an[$sp]['status'] ?? '', ['running', 'importing', 'ready'], true);
    if ($k === 'tr') {
        $c = json_decode($r['config_json'], true); $p = "training/{$r['uuid']}"; $did = false;
        $st = $pdo->prepare("SELECT * FROM aiimg_tr_jobs WHERE train_id=? AND kind IN ('val','test') AND status='completed' ORDER BY id"); $st->execute([$r['id']]);
        foreach (array_column($st->fetchAll(PDO::FETCH_ASSOC), null, 'kind') as $sp => $j) {
            $did = true;
            if (!$free($sp)) continue;
            $run = ai_tr_info($deps, $j['job_uuid'])['run_id'] ?? null;
            if (!preg_match('/^\w{1,40}$/D', (string)$run)) ai_pj_fail(409, 'Já não se sabe que execução mediu este modelo: a tarefa foi retirada do Job Manager');
            $t = ($deps['store']['get'])(AI_TR_BUCKET, "$p/eval-$sp/request/truth.jsonl");
            if (!is_string($t) || hash('sha256', $t) !== $c['truth'][$sp]['sha256']) ai_pj_fail(502, 'A referência congelada deste treino não está legível no MinIO');
            $out[$sp] = ai_xp_start($pdo, $ref, $sp, $S, ['name' => $r['name'], 'truth' => $t, 'conf' => (float)json_decode($j['result_json'], true)['conf'], 'classes' => array_column($c['classes'], 'name', 'id'),
                'pred' => AI_TR_BUCKET . "/$p/eval-$sp/$run/", 'assumed' => !empty($c['assume_complete']), 'server_id' => $sid], $deps, $uid);
        }
        if (!$did) ai_pj_fail(409, 'Este treino ainda não foi avaliado: os erros analisam-se sobre as previsões da avaliação');
    } else {
        if ($r['status'] !== 'ready') ai_pj_fail(409, 'O lote ainda não terminou');
        if (!$free('val')) ai_pj_fail(409, 'Este lote já foi analisado ou está a sê-lo');
        $all = ai_an_classes($S['c']['d']) ?? []; $pre = AI_XP_BATCH[$k][1] . "/batches/{$r['uuid']}"; $al = ai_xp_al($pdo, (int)$S['dataset_id'])[$r['uuid']] ?? null;
        if ($al) {   // já medido num ciclo de Active Learning: a mesma referência e o mesmo limiar
            $t = ($deps['store']['get'])('ai-derived', "active/{$al['cycle']}/eval/truth.jsonl"); $conf = (float)$al['m']['conf']; $sel = $al['classes']; $as = $al['assumed'];
            if (!is_string($t) || hash('sha256', $t) !== $al['sha'] || !$sel) ai_pj_fail(502, 'A referência desta medição não está legível no MinIO');
            $sel = array_values(array_unique(array_map('intval', $sel)));
        } else {
            $obj = ai_on_objects(ai_on_classes(ai_on_doc_of($S['c']['d']))); $sel = [];
            foreach (json_decode($r['prompts_json'], true) ?: [] as $q) if (isset($q['class_id']) && in_array((int)$q['class_id'], $obj, true)) $sel[(int)$q['class_id']] = (int)$q['class_id'];
            sort($sel);
            if (!$sel) ai_pj_fail(422, 'As frases deste lote não estão ligadas a classes de objectos da ontologia');
            $val = ai_tr_splits($pdo, (int)$S['dataset_id'], (int)$S['id'])['val']; $in = [];
            if (empty($deps['lines']) || !($deps['lines'])('ai-derived', "$pre/request/items.jsonl", function ($d) use (&$in, $val) { if (isset($val[$d['sha256'] ?? ''])) $in[$d['sha256']] = 1; })) ai_pj_fail(502, 'O pedido deste lote não está legível no MinIO');
            if (!$in) ai_pj_fail(409, 'Este lote não processou imagens de validação: só nelas se medem modelos');
            ksort($in); $as = ($P['assume_complete'] ?? null) === true; $t = ''; $n = 0; $conf = null;
            foreach (ai_tr_rows($pdo, (int)$S['dataset_id'], array_map('strval', array_keys($in)), $all, $sel, $as, false) as $x) { $t .= ai_ds_json($x) . "\n"; $n += count($x['anns']); }
            if (!$n) ai_pj_fail(409, 'As imagens de validação deste lote não têm objectos verificados destas classes. Marca a cobertura no Annotation Studio' . ($as ? '' : ', ou declara que as imagens anotadas estão completas'));
        }
        $out['val'] = ai_xp_start($pdo, $ref, 'val', $S, ['name' => $r['name'], 'truth' => $t, 'conf' => $conf, 'classes' => array_intersect_key($all, array_flip($sel)), 'pred_classes' => $sel, 'pred' => "ai-derived/$pre/out/", 'assumed' => $as, 'server_id' => $sid], $deps, $uid);
    }
    if (!$out) ai_pj_fail(409, 'Já está tudo analisado, ou a sê-lo');
    ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'experiments.analyze', $ref, ['splits' => array_keys($out)]);
    return ['ok' => true, 'analyses' => $out];
}
function ai_xp_sync(PDO $pdo, array $base, callable $depsFor, ?string $ref = null, int $max = 3): int {
    $n = 0;
    $pdo->prepare("UPDATE aiimg_xp_analyses SET status='failed', error='A leitura do resultado foi interrompida: volta a analisar' WHERE status='importing' AND updated_at<?")->execute([date('Y-m-d H:i:s', time() - 60 * AI_XP_STALE_MIN)]);
    $st = $pdo->prepare("SELECT * FROM aiimg_xp_analyses WHERE status='running'" . ($ref !== null ? ' AND ref=?' : '') . ' ORDER BY id LIMIT 50'); $st->execute($ref !== null ? [$ref] : []);
    $L = $st->fetchAll(PDO::FETCH_ASSOC);
    $info = $L && !empty($base['job_info']) ? ($base['job_info'])(array_column($L, 'uuid')) : [];
    foreach ($L as $a) {
        if ($n >= $max) break;
        $i = $info[$a['uuid']] ?? []; $done = ai_emb_done($i['status'] ?? null);
        if ($done === null) continue;
        $n++; $id = (int)$a['id'];
        if (!$done) { ai_al_move($pdo, 'aiimg_xp_analyses', $id, ['running'], 'failed', ['error' => mb_substr(($i['error'] ?? '') ?: 'A análise não terminou: vê o registo em Jobs', 0, 500)]); continue; }
        if (!ai_al_move($pdo, 'aiimg_xp_analyses', $id, ['running'], 'importing')) continue;
        try {
            $deps = $depsFor((int)$a['created_by']); $run = (string)($i['run_id'] ?? '');
            if (!preg_match('/^\w{1,40}$/D', $run)) ai_pj_fail(502, 'Não se sabe que execução produziu a análise');
            $cl = array_column(json_decode($a['config_json'], true)['classes'], 'name', 'id');
            $m = ai_xp_clean(ai_emb_get_json($deps, "experiments/{$a['uuid']}/$run/analysis.json"), $cl, $a['truth_sha'], $a['uuid']);
            if (!$m) ai_pj_fail(502, 'A análise terminou sem um resultado válido');
            $rows = [];
            if ($a['split'] === 'val') {   // só imagens da referência pedida, e nunca do teste
                $ok = []; $rd = $deps['lines'];
                $rd('ai-derived', "experiments/{$a['uuid']}/request/truth.jsonl", function ($d) use (&$ok) { if (is_string($d['sha256'] ?? null)) $ok[$d['sha256']] = 1; });
                $ok = array_diff_key($ok, ai_xp_test($pdo, (int)$a['dataset_id']));
                $rd('ai-derived', "experiments/{$a['uuid']}/$run/items.jsonl", function ($d) use (&$rows, $ok, $cl) {
                    $sha = $d['sha256'] ?? null;
                    if (!is_string($sha) || !isset($ok[$sha]) || isset($rows[$sha]) || count($rows) >= AI_XP_ITEMS_MAX || !($e = ai_xp_errors($d['errors'] ?? null, $cl))) return;
                    $k = array_count_values(array_column($e, 'k')); $c = fn($x) => max($k[$x] ?? 0, min(100000, (int)(is_numeric($d[$x] ?? null) ? $d[$x] : 0)));
                    $rows[$sha] = [ai_xp_num($d['score'] ?? null, 0, 1e6) ?? 0.0, $c('fp'), $c('fn'), $c('hard'), ai_ds_json(['gt' => max(0, (int)($d['gt'] ?? 0)), 'pred' => max(0, (int)($d['pred'] ?? 0)), 'errors' => $e])];
                });
            }
            $pdo->beginTransaction();
            $ins = $pdo->prepare('INSERT INTO aiimg_xp_items (analysis_id, sha256, score, fp, fn, hard, data_json) VALUES (?,?,?,?,?,?,?)');
            foreach ($rows as $sha => $x) $ins->execute(array_merge([$id, $sha], $x));
            $pdo->commit();
            ai_al_move($pdo, 'aiimg_xp_analyses', $id, ['importing'], 'ready', ['result_json' => ai_ds_json($m + ['items' => count($rows)])]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (!($e instanceof AiPjError)) error_log('aiimage experiments: ' . $e->getMessage());
            ai_al_move($pdo, 'aiimg_xp_analyses', $id, ['importing'], 'failed', ['error' => ai_al_err($e)]);
        }
    }
    return $n;
}
// Erros da análise mais recente nesta imagem: aparecem no Annotation Studio (suspeitas a confirmar, nunca correcções)
function ai_xp_why(PDO $pdo, array $S, string $sha): ?array {
    if (empty($S['dataset_id'])) return null;
    $r = ai_pj_row($pdo, "SELECT a.ref, x.data_json FROM aiimg_xp_items x JOIN aiimg_xp_analyses a ON a.id=x.analysis_id WHERE a.dataset_id=? AND a.status='ready' AND a.split='val' AND x.sha256=? ORDER BY a.id DESC LIMIT 1", [$S['dataset_id'], $sha]);
    if (!$r || isset(ai_xp_test($pdo, (int)$S['dataset_id'])[$sha])) return null;
    [$k, $u] = explode(':', $r['ref']); $cl = ai_an_classes($S['c']['d']) ?? [];
    $m = ai_pj_row($pdo, 'SELECT name FROM ' . ($k === 'tr' ? 'aiimg_tr_runs' : AI_XP_BATCH[$k][0]) . ' WHERE uuid=?', [$u]);
    return ['ref' => $r['ref'], 'name' => $m['name'] ?? $r['ref'], 'errors' => array_map(fn($e) => ['kind' => $e['k'], 'box' => $e['b'], 'text' => ai_xp_text($e, $cl)], array_slice(json_decode($r['data_json'], true)['errors'], 0, 12))];
}

// ───────────────────────── origem ─────────────────────────
function ai_xp_origin(PDO $pdo, array $f, array $x, callable $sees): array {
    [$r, $S, $k] = $f; $ck = []; $add = function (?bool $ok, string $t) use (&$ck) { $ck[] = ['ok' => $ok, 'text' => $t]; };
    $c = json_decode($r['config_json'], true); $s = $r['summary_json'] ? (json_decode($r['summary_json'], true) ?: []) : [];
    $v = ai_pj_row($pdo, 'SELECT number, status, manifest_sha256 FROM aiimg_ds_versions WHERE id=?', [$r['version_id']]);
    [$mv] = ai_xp_size($pdo, $x['model']['id'], $x['model']['version']);
    if ($k === 'tr') $add($v && $v['status'] === 'published' && $v['manifest_sha256'] === $c['dataset']['manifest_sha256'], 'A versão do dataset é a mesma (manifesto)');
    else $add($v && $v['status'] === 'published' ? true : null, $v && $v['status'] === 'published' ? 'A versão do dataset está publicada: é imutável' : 'A versão do dataset está em trabalho: pode ter mudado desde esta execução');
    $sha = fn(array $l) => (function ($m) { ksort($m); return $m; })(array_column($l, 'sha256', 'name'));
    if ($k === 'tr' && $x['model']['version']) $add($mv && ($mv['source']['ref'] ?? '') === 'pk-training:' . $r['uuid'] && $sha($mv['weights']) === $sha($s['files'] ?? []), 'Os pesos no Model Registry são os que este treino produziu (SHA-256)');
    elseif ($k !== 'tr') $add((bool)$mv, $mv ? 'O modelo está no Model Registry' : 'O modelo já não está no Model Registry');
    $pk = $s['package'] ?? ($c['package'] ?? null); $code = $s['environment']['code_sha256'] ?? $pk['code_sha256'] ?? null; $code = is_string($code) && preg_match('/^[0-9a-f]{64}$/D', $code) ? $code : null;
    $add($code ? true : null, $code ? 'O código que correu está identificado (SHA-256)' : ($x['status'] === 'done' ? 'O código não ficou registado: execução anterior a este registo' : 'O código regista-se quando a execução terminar'));
    // de onde vem o modelo, e o que saiu dele
    $up = null; $from = $k === 'tr' ? $x['base'] : $x['model'];
    [$bm] = ai_xp_size($pdo, $from['id'], $from['version']);
    if ($bm && preg_match('/^pk-training:([0-9a-f-]{36})$/D', (string)($bm['source']['ref'] ?? ''), $m) && ($p = ai_pj_row($pdo, 'SELECT uuid, name, version_id FROM aiimg_tr_runs WHERE uuid=?', [$m[1]])) && $sees((int)$p['version_id'])) $up = ['ref' => 'tr:' . $p['uuid'], 'name' => $p['name']];
    $down = [];
    if ($k === 'tr' && $x['model']['version']) {
        $st = $pdo->prepare('SELECT uuid, name, version_id, config_json FROM aiimg_tr_runs WHERE project_id=? AND id>? ORDER BY id LIMIT 500'); $st->execute([$r['project_id'], $r['id']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) { $b = json_decode($t['config_json'], true)['base']; if ($b['id'] === $x['model']['id'] && $b['version'] === $x['model']['version'] && $sees((int)$t['version_id'])) $down[] = ['ref' => 'tr:' . $t['uuid'], 'name' => $t['name']]; }
    }
    $jobs = [];
    if ($k === 'tr') { $st = $pdo->prepare('SELECT kind, attempt, job_uuid, status FROM aiimg_tr_jobs WHERE train_id=? ORDER BY id'); $st->execute([$r['id']]); $jobs = $st->fetchAll(PDO::FETCH_ASSOC); }
    elseif ($r['job_uuid']) $jobs = [['kind' => 'infer', 'attempt' => 1, 'job_uuid' => $r['job_uuid'], 'status' => $r['status']]];
    return ['checks' => $ck, 'model' => ['id' => $x['model']['id'], 'version' => $x['model']['version'], 'status' => $mv['status'] ?? null, 'license' => $mv['license'] ?? null, 'weights' => array_map(fn($w) => ['name' => $w['name'], 'sha256' => $w['sha256'], 'size' => $w['size'] ?? null], $mv['weights'] ?? [])],
            'base' => $x['base'], 'from' => $up, 'used_by' => $down, 'code' => ['package' => $pk['name'] ?? null, 'version' => $pk['version'] ?? null, 'sha256' => $code], 'environment' => $s['environment'] ?? null,
            'dataset' => $x['dataset'] + ['status' => $v['status'] ?? null], 'request_sha' => $r['request_sha'] ?? null, 'seed' => $c['params']['seed'] ?? null, 'jobs' => $jobs];
}
function ai_xp_epochs(PDO $pdo, array $f): array {
    if ($f[2] !== 'tr') return [];
    $st = $pdo->prepare('SELECT data_json FROM aiimg_tr_metrics WHERE train_id=? ORDER BY epoch'); $st->execute([$f[0]['id']]);
    return array_map(fn($d) => array_diff_key(json_decode($d, true), ['parts' => 1]), $st->fetchAll(PDO::FETCH_COLUMN));
}
// Porque é que estes números não se podem pôr lado a lado sem cuidado
function ai_xp_notes(array $X): array {
    $o = [];
    foreach (['val' => 'validação', 'test' => 'teste'] as $sp => $l) {
        $E = array_values(array_filter(array_map(fn($x) => $x['evals'][$sp], $X)));
        if (count($E) < 2) continue;
        if (count(array_unique(array_column($E, 'truth_sha'))) > 1) $o[] = "Na $l, as referências são diferentes (outras imagens, classes ou anotações): as diferenças podem vir dos dados e não do modelo.";
    }
    if (count(array_filter($X, fn($x) => !$x['evals']['val'])) > 0) $o[] = 'Há experiências sem medida na validação: abre-as para as analisar.';
    if (count(array_filter($X, fn($x) => $x['evals']['test'])) > 1) $o[] = 'Escolher o modelo pelos números do teste torna-os optimistas: escolhe pela validação.';
    if (count(array_unique(array_map(fn($x) => $x['kind'], $X))) > 1) $o[] = 'A latência dos treinos mede-se uma imagem de cada vez na avaliação; a dos lotes, durante o lote, e pode ter sido noutra GPU.';
    return $o;
}

function ai_xp_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps, callable $depsFor): array {
    if (!in_array($action, AI_XP_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = in_array($action, AI_XP_GET, true) ? $get : $in;
    ai_xp_memo(null);
    $scope = function (int $vid) use ($pdo, $uid, $isAdmin): ?array { static $c = []; if (!array_key_exists($vid, $c)) { try { $S = ai_md_scope($pdo, ['version_id' => $vid], $uid, $isAdmin); $c[$vid] = in_array('view', $S['caps'], true) ? $S : null; } catch (AiPjError $e) { $c[$vid] = null; } } return $c[$vid]; };
    switch ($action) {
    case 'xp_list': {   // ?version_id&scope=dataset|project&q&kind=train|infer
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        ai_md_need($pdo, $S, 'view', $uid, 'experiments');
        ai_xp_batches($pdo, $uid, $isAdmin, $names, $deps);
        ai_xp_sync($pdo, $deps, $depsFor);
        [$w, $a] = ($P['scope'] ?? '') === 'project' ? ['project_id=?', [$S['project_id']]] : ['dataset_id=?', [$S['dataset_id']]];
        $q = mb_substr((string)($P['q'] ?? ''), 0, 200); $kind = (string)($P['kind'] ?? ''); $X = []; $more = false;
        foreach (['tr' => 'aiimg_tr_runs', 'gd' => 'aiimg_gd_batches', 'sam' => 'aiimg_sam_batches'] as $k => $t) {
            if ($kind !== '' && $kind !== ($k === 'tr' ? 'train' : 'infer')) continue;
            $st = $pdo->prepare("SELECT * FROM $t WHERE $w ORDER BY id DESC LIMIT " . (AI_XP_MAX + 1)); $st->execute($a);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC); $more = $more || count($rows) > AI_XP_MAX;
            foreach (array_slice($rows, 0, AI_XP_MAX) as $r) if (($s = $scope((int)$r['version_id'])) && ai_xp_match($x = ai_xp_norm($pdo, [$r, $s, $k], $names), $q)) { foreach ($x['evals'] as &$e) if ($e) unset($e['classes']); unset($e); $X[] = $x; }
        }
        usort($X, fn($x, $y) => strcmp($y['created_at'], $x['created_at']) ?: strcmp($x['ref'], $y['ref']));
        return ['experiments' => array_slice($X, 0, AI_XP_MAX), 'more' => $more || count($X) > AI_XP_MAX, 'caps' => $S['caps'], 'agg' => ai_ex_is_agg($pdo, $S)];
    }
    case 'xp_get': {   // ?ref
        $f = ai_xp_find($pdo, $P['ref'] ?? '', $uid, $isAdmin, $deps, $names);
        ai_xp_sync($pdo, $deps, $depsFor, (string)$P['ref']);
        $x = ai_xp_norm($pdo, $f, $names); $A = [];
        foreach (ai_xp_analyses($pdo, $x['ref']) as $sp => $a) if ($a['status'] === 'ready') { $r = json_decode($a['result_json'], true); $A[$sp] = ['uuid' => $a['uuid'], 'confusion' => $r['confusion'], 'types' => (object)$r['types'], 'images' => $r['images'], 'missing' => $r['missing'], 'items' => $r['items'], 'items_total' => $r['items_total'], 'names' => array_column(json_decode($a['config_json'], true)['classes'], 'name', 'id')]; }
        $can = in_array('run', $f[1]['caps'], true);
        $need = $f[2] === 'tr' ? array_filter(['val', 'test'], fn($s) => $x['evals'][$s] && !in_array($x['analyses'][$s]['status'] ?? '', ['running', 'importing', 'ready'], true)) : ($x['status'] === 'done' && !in_array($x['analyses']['val']['status'] ?? '', ['running', 'importing', 'ready'], true) ? ['val'] : []);
        return ['experiment' => $x, 'analysis' => (object)$A, 'epochs' => ai_xp_epochs($pdo, $f), 'origin' => ai_xp_origin($pdo, $f, $x, fn(int $v) => (bool)$scope($v)), 'types' => AI_XP_TYPES,
                'can' => ['analyze' => $can && $need, 'annotate' => in_array('annotate', $f[1]['caps'], true), 'review' => in_array('review', $f[1]['caps'], true)], 'ask_complete' => $f[2] !== 'tr' && !isset(ai_xp_al($pdo, (int)$f[1]['dataset_id'])[$f[0]['uuid']])];
    }
    case 'xp_compare': {   // ?refs=a,b,…
        $l = array_values(array_unique(array_filter(explode(',', (string)($P['refs'] ?? '')))));
        if (count($l) < 2 || count($l) > 6) ai_pj_fail(422, 'Escolhe entre 2 e 6 experiências');
        $X = [];
        foreach ($l as $ref) { $f = ai_xp_find($pdo, $ref, $uid, $isAdmin, $deps, $names); $an = ai_xp_analyses($pdo, $ref)['val'] ?? null; $a = $an && $an['status'] === 'ready' ? json_decode($an['result_json'], true) : null;
            $X[] = ai_xp_norm($pdo, $f, $names) + ['series' => ai_xp_epochs($pdo, $f), 'confusion' => $a ? $a['confusion'] + ['names' => array_column(json_decode($an['config_json'], true)['classes'], 'name', 'id')] : null]; }
        return ['experiments' => $X, 'notes' => ai_xp_notes($X)];
    }
    case 'xp_analyze':     // {ref, assume_complete?, server_id?}
        return ai_xp_analyze($pdo, ai_xp_find($pdo, $P['ref'] ?? '', $uid, $isAdmin, $deps, $names, 'run'), $P, $deps, $uid);
    case 'xp_items': case 'xp_select': {   // ref, kind: fp|fn|hard, type?, class? [, page] | {…, shas?, purpose: annotate|review, name?}
        [$r, $S, $k] = ai_xp_find($pdo, $P['ref'] ?? '', $uid, $isAdmin, $deps, $names); $ref = "$k:" . $r['uuid'];
        $a = ai_xp_analyses($pdo, $ref)['val'] ?? null;
        if (!$a || $a['status'] !== 'ready') ai_pj_fail(409, 'Os erros desta experiência ainda não foram analisados');
        $kind = (string)($P['kind'] ?? ''); $type = (string)($P['type'] ?? ''); $cid = isset($P['class']) && $P['class'] !== '' ? (int)$P['class'] : null;
        if ($kind !== '' && !isset(AI_XP_TYPES[$kind])) ai_pj_fail(422, 'kind: fp, fn ou hard');
        if ($type !== '' && !isset(AI_XP_TYPES[$kind][$type])) ai_pj_fail(422, 'type desconhecido');
        $test = ai_xp_test($pdo, (int)$S['dataset_id']);   // outra versão pode ter posto no teste uma imagem que era de validação
        $st = $pdo->prepare('SELECT * FROM aiimg_xp_items WHERE analysis_id=?' . ($kind !== '' ? " AND $kind>0" : '') . ' ORDER BY score DESC, sha256'); $st->execute([$a['id']]);
        $L = [];
        while ($x = $st->fetch(PDO::FETCH_ASSOC)) {
            if (isset($test[$x['sha256']])) continue;
            $d = json_decode($x['data_json'], true);
            $hit = array_values(array_filter($d['errors'], fn($e) => ($kind === '' || $e['k'] === $kind) && ($type === '' || $e['t'] === $type) && ($cid === null || $e['c'] === $cid || ($e['o'] ?? null) === $cid)));
            if ($hit) $L[$x['sha256']] = ['sha256' => $x['sha256'], 'score' => (float)$x['score'], 'gt' => $d['gt'], 'pred' => $d['pred'], 'fp' => (int)$x['fp'], 'fn' => (int)$x['fn'], 'hard' => (int)$x['hard'], 'e' => $hit];
        }
        if ($action === 'xp_select') {
            $pur = (string)($P['purpose'] ?? '');
            if (!in_array($pur, ['annotate', 'review'], true)) ai_pj_fail(422, 'purpose: annotate ou review');
            $shas = isset($P['shas']) ? array_values(array_intersect(ai_ex_shas($P['shas']), array_map('strval', array_keys($L)))) : array_map('strval', array_keys($L));
            if (!$shas) ai_pj_fail(422, 'Nenhuma imagem com estes erros');
            $s = ai_ex_api($pdo, 'ex_send', 'POST', $uid, $isAdmin, $names, ['version_id' => (int)$S['id'], 'shas' => $shas, 'purpose' => $pur, 'name' => ai_pj_text($P['name'] ?? '', 120) ?: mb_substr('Erros de ' . $r['name'], 0, 120),
                'note' => 'Imagens da validação onde o modelo e as anotações discordam (Experiments). São suspeitas a confirmar: o erro pode ser do modelo ou da anotação.'], [], $deps);
            return ['ok' => true, 'selection' => $s['selection'], 'version_id' => (int)$S['id']];
        }
        $page = max(0, min(10000, (int)($P['page'] ?? 0))); $lim = 24; $tot = count($L); $L = array_slice($L, $page * $lim, $lim, true); $shas = array_map('strval', array_keys($L)); $im = $dim = [];
        if ($shas) {
            $st = $pdo->prepare('SELECT i.id, i.sha256, i.size, i.name, i.collection_id, m.split FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND i.sha256 IN (' . ai_wf_in($shas) . ') ORDER BY i.id'); $st->execute(array_merge([$S['id']], $shas));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $im[$x['sha256']] ??= $x;
            $st = $pdo->prepare('SELECT sha256, width, height FROM aiimg_an_images WHERE sha256 IN (' . ai_wf_in($shas) . ')'); $st->execute($shas);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $dim[$x['sha256']] = [(int)$x['width'], (int)$x['height']];
        }
        $pub = $im ? array_column(ai_md_items_public($pdo, $S, array_values($im), $deps, ['thumb', 'meta']), null, 'sha256') : []; $cl = ai_an_classes($S['c']['d']) ?? [];
        return ['analysis' => $a['uuid'], 'version_id' => (int)$S['id'], 'total' => $tot, 'page' => $page, 'pages' => (int)ceil($tot / $lim), 'items' => array_values(array_map(fn($x) => array_diff_key($x, ['e' => 1]) + ['name' => $im[$x['sha256']]['name'] ?? $x['sha256'], 'in_version' => isset($im[$x['sha256']]),
            'dims' => $dim[$x['sha256']] ?? null, 'v' => $pub[$x['sha256']]['v'] ?? null, 'errors' => array_map(fn($e) => ['kind' => $e['k'], 'type' => $e['t'], 'box' => $e['b'], 'text' => ai_xp_text($e, $cl)], $x['e'])], $L))];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
    return [];
}
