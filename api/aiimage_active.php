<?php
// AI Image — Active Learning e controlo de qualidade (PK schema 29).
//   al_options      o que há neste dataset: modelos com previsões, índices, classes, quantas imagens são candidatas
//   al_create       ciclo novo: estratégias, pesos e limites → tarefa pkactive.select num servidor (e, se pedido, a medição «antes»)
//   al_cycles · al_get · al_items      ciclos, progresso, resultado por estratégia; imagens escolhidas com os motivos
//   al_tasks        cria as tarefas de revisão humana (automático, salvo se o ciclo foi criado sem essa opção)
//   al_eval_create  mede um modelo antes/depois do ciclo → lote do modelo + tarefa pkactive.evaluate
//   al_cancel · al_close
//
// O CONJUNTO DE TESTE NUNCA ENTRA AQUI. Uma imagem que esteja em «teste» em qualquer versão do dataset não é candidata, não conta nas estatísticas,
// não serve de vizinha nos embeddings e as previsões sobre ela são ignoradas (ai_al_universe + a mesma filtragem no pacote). Volta a ser verificado ao
// importar o resultado e ao criar as tarefas. Os modelos medem-se só no conjunto de VALIDAÇÃO, que por isso também nunca é escolhido para anotar.
// O ciclo só escolhe e pergunta: não altera classes, não valida anotações nem conclui que falta um objecto — quem decide é uma pessoa.
if (!function_exists('ai_wf_api')) require_once __DIR__ . '/aiimage_workflow.php';
if (!function_exists('ai_emb_api')) require_once __DIR__ . '/aiimage_embeddings.php';
if (!function_exists('ai_sam_api')) require_once __DIR__ . '/aiimage_sam3.php';
if (!function_exists('ai_gd_api')) require_once __DIR__ . '/aiimage_grounding.php';

const AI_AL_PKG = 'pkactive';
const AI_AL_SELECT = 'pkactive-select/1';
const AI_AL_EVAL = 'pkactive-eval/1';
const AI_AL_ACTIONS = ['al_options', 'al_create', 'al_cycles', 'al_get', 'al_items', 'al_tasks', 'al_eval_create', 'al_cancel', 'al_close'];
const AI_AL_GET = ['al_options', 'al_cycles', 'al_get', 'al_items'];
const AI_AL_BUDGET_MAX = 2000;
const AI_AL_IMAGES_MAX = 100000;
const AI_AL_EVAL_MAX = 5000;
const AI_AL_OPEN_PER_USER = 5;
const AI_AL_STALE_MIN = 10;          // importação/lançamento interrompido a meio: ao fim deste tempo pode ser retomado
const AI_AL_COMBINE = ['weighted' => 'soma ponderada', 'max' => 'a estratégia mais forte', 'quota' => 'uma quota para cada estratégia'];
// needs: preds = previsões de um modelo · preds2 = de dois modelos · index = índice de embeddings. params: [mín, máx, por omissão, inteiro?, texto]
const AI_AL_STRATEGIES = [
    'uncertainty' => ['label' => 'Incerteza dos modelos', 'desc' => 'O modelo hesita: a confiança está perto do ponto de decisão.', 'needs' => ['preds'],
        'params' => ['center' => [0.05, 0.95, 0.5, false, 'Ponto de decisão (confiança)'], 'top' => [1, 50, 3, true, 'Objectos mais incertos a considerar por imagem']]],
    'disagreement' => ['label' => 'Divergência entre modelos', 'desc' => 'Dois ou mais modelos não vêem o mesmo na imagem.', 'needs' => ['preds2'],
        'params' => ['iou' => [0.1, 0.95, 0.5, false, 'Sobreposição para serem o mesmo objecto (IoU)'], 'min_conf' => [0, 0.99, 0.2, false, 'Confiança mínima']]],
    'diversity' => ['label' => 'Diversidade', 'desc' => 'Imagens diferentes das já anotadas e entre si (embeddings).', 'needs' => ['index'], 'params' => []],
    'rare_classes' => ['label' => 'Classes sub-representadas', 'desc' => 'Imagens onde deve haver classes com poucas anotações.', 'needs' => ['preds', 'index'],
        'params' => ['target' => [0, 1000000, 0, true, 'Anotações desejadas por classe (0 = a média das classes)'], 'min_conf' => [0, 0.99, 0.3, false, 'Confiança mínima'], 'k' => [1, 50, 5, true, 'Imagens anotadas parecidas a consultar']]],
    'outliers' => ['label' => 'Outliers', 'desc' => 'Imagens ou objectos muito diferentes de todos os outros.', 'needs' => ['index'],
        'params' => ['k' => [1, 100, 10, true, 'Vizinhos'], 'z' => [1, 20, 3, false, 'Desvio a partir do qual conta (z)']]],
    'label_errors' => ['label' => 'Possíveis erros de anotação', 'desc' => 'Anotações que um modelo confiante ou os objectos parecidos contradizem.', 'needs' => ['preds', 'index'],
        'params' => ['iou' => [0.1, 0.95, 0.5, false, 'Sobreposição para serem o mesmo objecto (IoU)'], 'min_conf' => [0, 0.99, 0.5, false, 'Confiança mínima do modelo'], 'k' => [3, 100, 10, true, 'Objectos parecidos a consultar'],
                     'share' => [0.5, 1, 0.6, false, 'Fracção dos parecidos com outra classe']]],
    'missing_objects' => ['label' => 'Objectos não anotados', 'desc' => 'Um modelo confiante vê algo onde ninguém anotou, em imagens já anotadas.', 'needs' => ['preds'],
        'params' => ['iou' => [0.05, 0.95, 0.3, false, 'Sobreposição a partir da qual já está anotado (IoU)'], 'min_conf' => [0, 0.99, 0.5, false, 'Confiança mínima']]],
];
const AI_AL_CODES = ['uncertain_object' => 'uncertainty', 'model_class' => 'disagreement', 'model_missing' => 'disagreement', 'diverse' => 'diversity', 'rare_predicted' => 'rare_classes', 'rare_similar' => 'rare_classes',
    'outlier_image' => 'outliers', 'outlier_object' => 'outliers', 'label_class' => 'label_errors', 'label_box' => 'label_errors', 'label_neighbors' => 'label_errors', 'missing_object' => 'missing_objects'];
const AI_AL_OPEN = ['scoring', 'importing'];
const AI_AL_EVAL_OPEN = ['predicting', 'launching', 'measuring'];

function ai_al_schema(PDO $pdo): void {
    if (ai_ds_sqlite($pdo)) {
        foreach (["CREATE TABLE IF NOT EXISTS aiimg_al_cycles (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, number INT NOT NULL,
                name TEXT NOT NULL, status TEXT NOT NULL, config_json TEXT NOT NULL, eval_json TEXT NULL, summary_json TEXT NULL, error TEXT NULL, job_uuid TEXT NULL, created_by INT NOT NULL, created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL, tasked_at TEXT NULL, closed_at TEXT NULL, UNIQUE (dataset_id, number))",
            "CREATE TABLE IF NOT EXISTS aiimg_al_items (cycle_id INT NOT NULL, sha256 TEXT NOT NULL, pos INT NOT NULL, score REAL NOT NULL, scores_json TEXT NOT NULL, purpose TEXT NOT NULL, via TEXT NULL, task_id INT NULL, PRIMARY KEY (cycle_id, sha256))",
            "CREATE INDEX IF NOT EXISTS idx_al_task ON aiimg_al_items (task_id, sha256)",
            "CREATE TABLE IF NOT EXISTS aiimg_al_reasons (id INTEGER PRIMARY KEY AUTOINCREMENT, cycle_id INT NOT NULL, sha256 TEXT NOT NULL, strategy TEXT NOT NULL, code TEXT NOT NULL, score REAL NOT NULL, ann_uid TEXT NULL,
                class_id INT NULL, box_json TEXT NULL, data_json TEXT NOT NULL)",
            "CREATE INDEX IF NOT EXISTS idx_al_reasons ON aiimg_al_reasons (cycle_id, sha256)",
            "CREATE TABLE IF NOT EXISTS aiimg_al_evals (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, cycle_id INT NOT NULL, phase TEXT NOT NULL, model TEXT NOT NULL, source_json TEXT NOT NULL, status TEXT NOT NULL,
                job_uuid TEXT NULL, metrics_json TEXT NULL, error TEXT NULL, created_by INT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)"] as $q) $pdo->exec($q);
        return;
    }
    $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_al_cycles (id INT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, number INT NOT NULL,
        name VARCHAR(120) NOT NULL, status VARCHAR(12) NOT NULL, config_json MEDIUMTEXT NOT NULL, eval_json TEXT NULL, summary_json TEXT NULL, error VARCHAR(500) NULL, job_uuid CHAR(36) NULL, created_by INT NOT NULL, created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL, tasked_at DATETIME NULL, closed_at DATETIME NULL, UNIQUE KEY uk_uuid (uuid), UNIQUE KEY uk_num (dataset_id, number), INDEX idx_st (status)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_al_items (cycle_id INT NOT NULL, sha256 CHAR(64) NOT NULL, pos INT NOT NULL, score DOUBLE NOT NULL, scores_json VARCHAR(500) NOT NULL, purpose VARCHAR(8) NOT NULL, via VARCHAR(20) NULL,
        task_id INT NULL, PRIMARY KEY (cycle_id, sha256), INDEX idx_pos (cycle_id, pos), INDEX idx_task (task_id, sha256)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_al_reasons (id BIGINT AUTO_INCREMENT PRIMARY KEY, cycle_id INT NOT NULL, sha256 CHAR(64) NOT NULL, strategy VARCHAR(20) NOT NULL, code VARCHAR(20) NOT NULL, score DOUBLE NOT NULL,
        ann_uid VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL, class_id INT NULL, box_json VARCHAR(120) NULL, data_json TEXT NOT NULL, INDEX idx_img (cycle_id, sha256)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_al_evals (id INT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, cycle_id INT NOT NULL, phase VARCHAR(8) NOT NULL, model VARCHAR(120) NOT NULL, source_json TEXT NOT NULL, status VARCHAR(12) NOT NULL,
        job_uuid CHAR(36) NULL, metrics_json MEDIUMTEXT NULL, error VARCHAR(500) NULL, created_by INT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE KEY uk_uuid (uuid), INDEX idx_cycle (cycle_id), INDEX idx_st (status)) $o");
}

// ───────────────────────── regras puras ─────────────────────────
// Configuração do ciclo → normalizada. $have = ['preds' => nº de modelos com previsões, 'index' => bool]
function ai_al_config(array $k, array $have): array {
    $o = ['strategies' => []];
    foreach (is_array($k['strategies'] ?? null) ? $k['strategies'] : [] as $st => $x) {
        $d = AI_AL_STRATEGIES[$st] ?? null;
        if (!$d) ai_pj_fail(422, 'strategies: estratégia desconhecida');
        $w = is_array($x) ? ($x['weight'] ?? 1) : $x;
        if (!is_numeric($w) || $w < 0 || $w > 10) ai_pj_fail(422, "{$d['label']}: peso entre 0 e 10");
        if ((float)$w == 0.0) continue;
        $p = [];
        foreach ($d['params'] as $pk => [$lo, $hi, $def, $int, $lab]) {
            $v = $x['params'][$pk] ?? $def;
            if (!is_numeric($v) || $v < $lo || $v > $hi) ai_pj_fail(422, "{$d['label']} — $lab: entre $lo e $hi");
            $p[$pk] = $int ? (int)$v : (float)$v;
        }
        $ok = array_filter($d['needs'], fn($n) => $n === 'index' ? $have['index'] : $have['preds'] >= ($n === 'preds2' ? 2 : 1));
        if (!$ok) ai_pj_fail(422, "{$d['label']}: precisa de " . implode(' ou de ', array_map(fn($n) => ['preds' => 'previsões de um modelo', 'preds2' => 'previsões de dois modelos', 'index' => 'um índice de embeddings'][$n], $d['needs'])));
        $o['strategies'][$st] = ['weight' => (float)$w, 'params' => $p];
    }
    if (!$o['strategies']) ai_pj_fail(422, 'Escolhe pelo menos uma estratégia');
    $o['combine'] = $k['combine'] ?? 'weighted';
    if (!is_string($o['combine']) || !isset(AI_AL_COMBINE[$o['combine']])) ai_pj_fail(422, 'combine: ' . implode(', ', array_keys(AI_AL_COMBINE)));
    $o['budget'] = (int)($k['budget'] ?? 100);
    if ($o['budget'] < 1 || $o['budget'] > AI_AL_BUDGET_MAX) ai_pj_fail(422, 'Número de imagens: entre 1 e ' . AI_AL_BUDGET_MAX);
    $o['pool'] = $k['pool'] ?? 'all';
    if (!in_array($o['pool'], ['all', 'unannotated', 'annotated'], true)) ai_pj_fail(422, 'pool: all, unannotated ou annotated');
    return $o;
}
// Um motivo vindo do servidor → só o que é esperado (ou null). Nunca se confia em texto do servidor: a frase é escrita no PK.
function ai_al_reason_clean($r, array $classes, int $nsrc, array $used): ?array {
    if (!is_array($r) || !is_string($r['code'] ?? null) || (AI_AL_CODES[$r['code']] ?? null) !== ($r['strategy'] ?? '') || !isset($used[$r['strategy']])) return null;
    $num = fn($v) => (is_int($v) || is_float($v)) && is_finite((float)$v);
    if (!$num($r['score'] ?? null)) return null;
    $o = ['strategy' => $r['strategy'], 'code' => $r['code'], 'score' => max(0.0, min(1.0, (float)$r['score'])), 'data' => []];
    foreach (['class', 'class2'] as $k) if (isset($r[$k])) { if (!is_int($r[$k]) || !isset($classes[$r[$k]])) return null; $o['data'][$k] = $r[$k]; }
    foreach (['src', 'src2'] as $k) if (isset($r[$k])) { if (!is_int($r[$k]) || $r[$k] < 0 || $r[$k] >= $nsrc) return null; $o['data'][$k] = $r[$k]; }
    foreach (['box', 'box2'] as $k) if (isset($r[$k])) {
        if (!is_array($r[$k]) || count($r[$k]) !== 4 || array_filter($r[$k], fn($v) => !$num($v))) return null;
        $o['data'][$k] = array_map(fn($v) => round((float)$v, 1), array_values($r[$k]));
    }
    if (isset($r['ann'])) { if (!ai_an_id_ok($r['ann'])) return null; $o['data']['ann'] = $r['ann']; }
    foreach (['conf', 'conf2', 'iou', 'share', 'z', 'count', 'target', 'k'] as $k) if (isset($r[$k])) { if (!$num($r[$k])) return null; $o['data'][$k] = $r[$k]; }
    if (isset($r['verified'])) $o['data']['verified'] = (bool)$r['verified'];
    return $o;
}
function ai_al_text(string $code, array $d, array $classes, array $srcs): string {
    $c = fn($k) => '«' . ($classes[$d[$k] ?? -1] ?? '#' . ($d[$k] ?? '?')) . '»';
    $s = fn($k) => $srcs[$d[$k] ?? -1]['label'] ?? 'o modelo';
    $p = fn($k) => round(100 * (float)($d[$k] ?? 0)) . '%';
    switch ($code) {
    case 'uncertain_object': return $s('src') . ' hesita em ' . $c('class') . ' (confiança ' . $p('conf') . ')';
    case 'model_class': return $s('src') . ' vê ' . $c('class') . ' e ' . $s('src2') . ' vê ' . $c('class2') . ' no mesmo sítio';
    case 'model_missing': return $s('src') . ' vê ' . $c('class') . ' (' . $p('conf') . ') e ' . $s('src2') . ' não';
    case 'diverse': return 'Diferente das imagens já anotadas e das outras escolhidas';
    case 'rare_predicted': return $s('src') . ' vê ' . $c('class') . ' (' . $p('conf') . '), classe com ' . (int)($d['count'] ?? 0) . ' de ' . (int)($d['target'] ?? 0) . ' anotações desejadas';
    case 'rare_similar': return 'Parecida com imagens que têm ' . $c('class') . ', classe com ' . (int)($d['count'] ?? 0) . ' de ' . (int)($d['target'] ?? 0) . ' anotações desejadas';
    case 'outlier_image': return 'Imagem muito diferente das outras do dataset';
    case 'outlier_object': return 'Objecto anotado ' . $c('class') . ' muito diferente dos outros objectos';
    case 'label_class': return 'Anotado como ' . $c('class') . ', mas ' . $s('src') . ' vê ' . $c('class2') . ' (' . $p('conf') . ')';
    case 'label_box': return 'A caixa de ' . $c('class') . ' não coincide com a de ' . $s('src') . ' (sobreposição de ' . $p('iou') . ')';
    case 'label_neighbors': return 'Anotado como ' . $c('class') . ', mas ' . $p('share') . ' dos objectos mais parecidos são ' . $c('class2');
    case 'missing_object': return $s('src') . ' vê ' . $c('class') . ' (' . $p('conf') . ') onde não há anotação' . (!empty($d['verified']) ? ', numa imagem dada como completa' : '');
    }
    return $code;
}
// Antes × depois: só as classes medidas nos dois lados (senão os totais não se comparam). null se não forem comparáveis.
function ai_al_compare(?array $a, ?array $b): ?array {
    if (!$a || !$b || ($a['truth_sha'] ?? 1) !== ($b['truth_sha'] ?? 2) || abs((float)$a['conf'] - (float)$b['conf']) > 1e-9) return null;
    $ids = array_values(array_intersect(array_keys($a['classes']), array_keys($b['classes'])));
    if (!$ids) return null;
    $tot = function (array $m) use ($ids): array {
        $t = ['tp' => 0, 'fp' => 0, 'fn' => 0]; $ap = ['ap50' => [], 'ap' => []];
        foreach ($ids as $i) {
            foreach ($t as $k => $_) $t[$k] += (int)$m['classes'][$i][$k];
            foreach ($ap as $k => $_) if ($m['classes'][$i][$k] !== null) $ap[$k][] = $m['classes'][$i][$k];
        }
        $div = fn($x, $y) => $y > 0 ? round($x / $y, 4) : null;
        return ['ap50' => $ap['ap50'] ? round(array_sum($ap['ap50']) / count($ap['ap50']), 4) : null, 'ap' => $ap['ap'] ? round(array_sum($ap['ap']) / count($ap['ap']), 4) : null,
                'precision' => $div($t['tp'], $t['tp'] + $t['fp']), 'recall' => $div($t['tp'], $t['tp'] + $t['fn']), 'f1' => $div(2 * $t['tp'], 2 * $t['tp'] + $t['fp'] + $t['fn'])] + $t;
    };
    $cl = [];
    foreach ($ids as $i) $cl[] = ['id' => (int)$i, 'gt' => $a['classes'][$i]['gt'], 'before' => $a['classes'][$i]['ap50'], 'after' => $b['classes'][$i]['ap50']];
    return ['before' => $tot($a), 'after' => $tot($b), 'classes' => $cl, 'partial' => count($ids) < max(count($a['classes']), count($b['classes'])), 'images' => $a['images'], 'conf' => $a['conf']];
}
function ai_al_metrics_clean($m, array $classes): ?array {
    if (!is_array($m) || ($m['format'] ?? '') !== AI_AL_EVAL || !is_array($m['total'] ?? null) || !is_array($m['classes'] ?? null)) return null;
    $row = function ($r) { $o = []; foreach (['ap50', 'ap', 'precision', 'recall', 'f1'] as $k) $o[$k] = is_numeric($r[$k] ?? null) ? max(0.0, min(1.0, (float)$r[$k])) : null; foreach (['images', 'gt', 'tp', 'fp', 'fn'] as $k) $o[$k] = max(0, (int)($r[$k] ?? 0)); return $o; };
    $cl = [];
    foreach ($m['classes'] as $id => $r) if (isset($classes[$id]) && is_array($r)) $cl[(int)$id] = $row($r);
    return $cl ? ['truth_sha' => (string)($m['truth_sha'] ?? ''), 'images' => (int)($m['images'] ?? 0), 'missing' => (int)($m['missing'] ?? 0), 'conf' => (float)($m['conf'] ?? 0), 'total' => $row($m['total']), 'classes' => $cl] : null;
}

// ───────────────────────── universo da selecção (sem teste) ─────────────────────────
// Imagens da versão: ['pool' => sha => true, 'val' => sha => true, 'test' => nº de imagens retiradas por serem de teste]. «Teste» em QUALQUER versão do dataset exclui.
function ai_al_universe(PDO $pdo, int $did, int $vid): array {
    $st = $pdo->prepare("SELECT DISTINCT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id JOIN aiimg_ds_versions v ON v.id=m.version_id WHERE v.dataset_id=? AND m.split='test'");
    $st->execute([$did]);
    $test = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    $st = $pdo->prepare("SELECT i.sha256, m.split FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? ORDER BY i.sha256");
    $st->execute([$vid]);
    $U = ['pool' => [], 'val' => [], 'test' => 0]; $t = [];
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        if (isset($test[$r['sha256']])) $t[$r['sha256']] = true;
        elseif ($r['split'] === 'val') $U['val'][$r['sha256']] = true;
        else $U['pool'][$r['sha256']] = true;
    }
    $U['pool'] = array_diff_key($U['pool'], $U['val']);
    $U['test'] = count($t);
    return $U;
}
// Anotações por imagem no que interessa aqui: humanas/aceites (com e sem caixa), rejeitadas, propostas por decidir por modelo, cobertura explícita.
// Uma proposta por decidir é uma PREVISÃO, não uma anotação. → [sha => [...]], [contagem por classe]
// $light: sem ler as geometrias (só para contar)
function ai_al_annotations(PDO $pdo, int $did, array $shas, array $classes, bool $light = false): array {
    $o = []; $n = array_fill_keys(array_keys($classes), 0);
    $box = function (array $d): ?array { $b = ai_wf_bbox($d); return $b && $b[2] > $b[0] && $b[3] > $b[1] ? array_map(fn($v) => round((float)$v, 1), $b) : null; };
    foreach (array_chunk($shas, 400) as $ch) {
        $st = $pdo->prepare("SELECT uid, image_sha256, type, class_id, category, model_name, model_version, confidence, " . ($light ? "''" : 'data_json') . " AS data_json FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND image_sha256 IN (" . ai_wf_in($ch) . ") ORDER BY id");
        $st->execute(array_merge([$did], $ch));
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $x = &$o[$r['image_sha256']];
            $x ??= ['anns' => [], 'nobox' => [], 'rejected' => [], 'preds' => [], 'cov' => null, 'n' => 0];
            $cid = $r['class_id'] !== null ? (int)$r['class_id'] : null;
            $b = $light ? (in_array($r['type'], ['bbox', 'obbox', 'polygon', 'mask', 'keypoints'], true) ? [0, 0, 1, 1] : null) : $box(json_decode($r['data_json'], true) ?: []);
            if ($r['category'] === 'rejected') { if ($b) $x['rejected'][] = ['class' => $cid, 'box' => $b]; }
            elseif ($r['category'] === 'proposal') {
                if ($b && $cid !== null && $r['confidence'] !== null && $r['model_name']) $x['preds'][$r['model_name'] . '@' . $r['model_version']][] = ['class' => $cid, 'box' => $b, 'conf' => (float)$r['confidence']];
            } else {
                $x['n']++;
                if ($cid !== null && isset($n[$cid])) $n[$cid]++;
                if ($b && $cid !== null) $x['anns'][] = ['uid' => $r['uid'], 'class' => $cid, 'box' => $b];
                elseif ($cid !== null || $r['type'] === 'semantic') $x['nobox'][$cid ?? 'null'] = $cid;   // semântica: cobre a imagem toda, sem objectos separados
            }
            unset($x);
        }
    }
    foreach (ai_cov_records($pdo, $did, $shas, null) as $sha => $r) {
        $o[$sha] ??= ['anns' => [], 'nobox' => [], 'rejected' => [], 'preds' => [], 'cov' => null, 'n' => 0];
        $d = json_decode($r['data_json'], true) ?: [];
        $o[$sha]['cov'] = ['status' => $r['status'], 'known' => array_values(array_unique(array_merge($d['complete'] ?? [], $d['absent'] ?? [])))];
    }
    foreach ($o as &$x) $x['nobox'] = array_values($x['nobox']);
    return [$o, $n];
}
function ai_al_seen(?array $x): bool { return $x !== null && ($x['n'] > 0 || in_array($x['cov']['status'] ?? null, ['partial', 'complete', 'empty'], true)); }
// Modelos com previsões para este dataset: lotes prontos (Grounding DINO, SAM 3) e propostas por decidir já gravadas
function ai_al_sources(PDO $pdo, int $did, array $deps, int $uid, bool $isAdmin, array $names): array {
    ai_gd_api($pdo, 'gd_batches', 'GET', $uid, $isAdmin, $names, [], [], $deps);   // actualiza os que terminaram
    ai_sam_api($pdo, 'sam_batches', 'GET', $uid, $isAdmin, $names, [], [], $deps);
    $o = [];
    foreach (['gd' => 'aiimg_gd_batches', 'sam' => 'aiimg_sam_batches'] as $k => $t) {
        $st = $pdo->prepare("SELECT uuid, name, model_id, model_version, prompts_json, summary_json, created_at FROM $t WHERE dataset_id=? AND status='ready' ORDER BY id DESC LIMIT 50");
        $st->execute([$did]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $pr = json_decode($b['prompts_json'], true) ?: [];
            $cl = array_values(array_unique(array_filter(array_column($pr, 'class_id'), 'is_int')));
            $o["$k:{$b['uuid']}"] = ['id' => "$k:{$b['uuid']}", 'kind' => $k, 'model' => ['id' => $b['model_id'], 'version' => $b['model_version']], 'label' => $b['model_id'] . ' ' . $b['model_version'], 'name' => $b['name'],
                'classes' => $cl ?: null, 'images' => (json_decode((string)$b['summary_json'], true) ?: [])['images'] ?? null, 'prompts' => $pr, 'created_at' => $b['created_at'],
                'ref' => 'ai-derived/' . ($k === 'gd' ? 'grounding' : 'sam3') . "/batches/{$b['uuid']}/out/"];
        }
    }
    $st = $pdo->prepare("SELECT model_name, model_version, COUNT(DISTINCT image_sha256) AS n FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND category='proposal' AND model_name IS NOT NULL AND confidence IS NOT NULL
                         GROUP BY model_name, model_version ORDER BY model_name, model_version LIMIT 50");
    $st->execute([$did]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $m = $r['model_name'] . '@' . $r['model_version'];
        $o["db:$m"] = ['id' => "db:$m", 'kind' => 'db', 'model' => ['id' => $r['model_name'], 'version' => (string)$r['model_version']], 'label' => trim($r['model_name'] . ' ' . $r['model_version']), 'name' => 'propostas por decidir', 'classes' => null, 'images' => (int)$r['n'], 'key' => $m, 'ref' => null];
    }
    return $o;
}
// Imagens de validação que servem de referência: só as classes verificadas de cada uma (nunca «não anotado» = «não há»).
// $assume: quem cria o ciclo declara que as imagens de validação anotadas estão completas.
function ai_al_truth(PDO $pdo, int $did, array $val, array $classes, array $objects, bool $assume, bool $light = false): array {
    $out = []; $A = [];
    foreach ($val as $n => $sha) {
        if ($n % 2000 === 0) [$A] = ai_al_annotations($pdo, $did, array_slice($val, $n, 2000), $classes, $light);
        $x = $A[$sha] ?? null;
        if (!$x) continue;
        $known = in_array($x['cov']['status'] ?? null, ['partial', 'complete', 'empty'], true) ? $x['cov']['known'] : ($assume && $x['n'] > 0 && !$x['cov'] ? $objects : []);
        if (in_array(null, $x['nobox'], true)) $known = [];
        $known = array_values(array_intersect(array_map('intval', $known), $objects, array_diff($objects, $x['nobox'])));
        if (!$known) continue;
        $out[] = ['sha256' => $sha, 'known' => $known, 'anns' => array_values(array_filter($x['anns'], fn($a) => in_array($a['class'], $known, true)))];
        if (count($out) >= AI_AL_EVAL_MAX) break;
    }
    return $out;
}

// ───────────────────────── ciclo ─────────────────────────
function ai_al_cycle(PDO $pdo, string $uuid, int $uid, bool $isAdmin, string $cap = 'view'): array {   // [ciclo, âmbito, dataset]
    $c = ai_pj_row($pdo, 'SELECT * FROM aiimg_al_cycles WHERE uuid=?', [$uuid]);
    if (!$c) ai_pj_fail(404, 'Ciclo não encontrado');
    $S = ai_md_scope($pdo, ['version_id' => (int)$c['version_id']], $uid, $isAdmin);
    ai_md_need($pdo, $S, $cap, $uid, 'al_cycle');
    return [$c, $S, $S['c']['d']];
}
function ai_al_move(PDO $pdo, string $table, int $id, array $from, string $to, array $f = []): bool {   // mudança de estado condicional: só um pedido a faz
    $set = 'status=?, updated_at=?'; $a = [$to, ai_pj_now()];
    foreach ($f as $k => $v) { $set .= ", $k=?"; $a[] = $v; }
    $st = $pdo->prepare("UPDATE $table SET $set WHERE id=? AND status IN (" . ai_wf_in($from) . ')');
    $st->execute(array_merge($a, [$id], $from));
    return $st->rowCount() === 1;
}
function ai_al_err(Throwable $e): string { return mb_substr($e instanceof AiPjError ? $e->getMessage() : 'erro interno (ver o registo do PHP)', 0, 500); }

function ai_al_import(PDO $pdo, array $c, array $deps, int $uid, bool $isAdmin, array $names): void {
    $res = ai_emb_get_json($deps, "active/{$c['uuid']}/out/selection.json");
    if (!$res || ($res['format'] ?? '') !== AI_AL_SELECT || !is_array($res['items'] ?? null) || ($res['cycle'] ?? '') !== $c['uuid']) ai_pj_fail(502, 'A tarefa terminou sem um resultado válido');
    $S = ai_md_scope($pdo, ['version_id' => (int)$c['version_id']], $uid, $isAdmin);
    $cfg = json_decode($c['config_json'], true);
    $did = (int)$c['dataset_id'];
    $classes = ai_an_classes($S['c']['d']) ?? [];
    $U = ai_al_universe($pdo, $did, (int)$c['version_id']);   // outra vez: as divisões podem ter mudado, e o resultado vem de fora
    $rows = $why = []; $drop = 0;
    foreach (array_slice($res['items'], 0, (int)$cfg['budget']) as $it) {
        $sha = is_array($it) ? ($it['sha256'] ?? null) : null;
        if (!is_string($sha) || !isset($U['pool'][$sha]) || isset($rows[$sha])) { $drop++; continue; }
        $R = array_values(array_filter(array_map(fn($r) => ai_al_reason_clean($r, $classes, count($cfg['sources']), $cfg['strategies']), array_slice((array)($it['reasons'] ?? []), 0, 20))));
        if (!$R || !is_numeric($it['score'] ?? null)) { $drop++; continue; }   // sem motivo registado não há escolha
        $sc = [];
        foreach ($cfg['strategies'] as $k => $_) $sc[$k] = is_numeric($it['scores'][$k] ?? null) ? round(max(0, min(1, (float)$it['scores'][$k])), 4) : null;
        $rows[$sha] = [max(0.0, (float)$it['score']), $sc, isset($cfg['strategies'][$it['via'] ?? '']) ? $it['via'] : null];
        $why[$sha] = $R;
    }
    [$A] = ai_al_annotations($pdo, $did, array_keys($rows), $classes);
    $pdo->beginTransaction();
    try {
        foreach (['aiimg_al_items', 'aiimg_al_reasons'] as $t) $pdo->prepare("DELETE FROM $t WHERE cycle_id=?")->execute([$c['id']]);
        $i1 = $pdo->prepare('INSERT INTO aiimg_al_items (cycle_id, sha256, pos, score, scores_json, purpose, via) VALUES (?,?,?,?,?,?,?)');
        $i2 = $pdo->prepare('INSERT INTO aiimg_al_reasons (cycle_id, sha256, strategy, code, score, ann_uid, class_id, box_json, data_json) VALUES (?,?,?,?,?,?,?,?,?)');
        $pos = 0;
        foreach ($rows as $sha => [$score, $sc, $via]) {
            $i1->execute([$c['id'], $sha, ++$pos, $score, ai_ds_json($sc), ai_al_seen($A[$sha] ?? null) ? 'review' : 'annotate', $via]);
            foreach ($why[$sha] as $r) $i2->execute([$c['id'], $sha, $r['strategy'], $r['code'], $r['score'], $r['data']['ann'] ?? null, $r['data']['class'] ?? null, isset($r['data']['box']) ? ai_ds_json($r['data']['box']) : null, ai_ds_json((object)$r['data'])]);
        }
        $stt = is_array($res['stats'] ?? null) ? $res['stats'] : [];
        $int = fn($a) => array_map('intval', array_intersect_key(is_array($a) ? $a : [], AI_AL_STRATEGIES));
        $sum = (json_decode((string)$c['summary_json'], true) ?: []) + ['selected' => $pos, 'dropped' => $drop, 'with_data' => (object)$int($stt['with_data'] ?? null)];
        $pdo->prepare("UPDATE aiimg_al_cycles SET status='ready', summary_json=?, error=NULL, updated_at=? WHERE id=?")->execute([ai_ds_json($sum), ai_pj_now(), $c['id']]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    ai_pj_audit($pdo, $uid, (int)$c['project_id'], 'active.selected', 'cycle:' . $c['uuid'], ['images' => $pos, 'dropped' => $drop]);
    if ($pos && !empty($cfg['task']['auto'])) {
        try { ai_al_make_tasks($pdo, ai_pj_row($pdo, 'SELECT * FROM aiimg_al_cycles WHERE id=?', [$c['id']]), $cfg['task'], $deps, $uid, $isAdmin, $names); }
        catch (Throwable $e) {
            if (!($e instanceof AiPjError)) error_log('aiimage active: ' . $e->getMessage());
            $pdo->prepare('UPDATE aiimg_al_cycles SET error=? WHERE id=?')->execute([mb_substr('Tarefas por criar: ' . ai_al_err($e), 0, 500), $c['id']]);
        }
    }
}
// Tarefas de revisão humana: uma para anotar (ninguém viu a imagem) e outra para rever anotações existentes. As permissões são as de wf_task_create.
function ai_al_make_tasks(PDO $pdo, array $c, array $t, array $deps, int $uid, bool $isAdmin, array $names): array {
    if (!ai_al_move($pdo, 'aiimg_al_cycles', (int)$c['id'], ['ready'], 'tasking')) ai_pj_fail(409, 'As tarefas deste ciclo já foram criadas ou estão a ser criadas');
    $made = []; $skipped = 0;
    try {
        $U = ai_al_universe($pdo, (int)$c['dataset_id'], (int)$c['version_id']);
        $st = $pdo->prepare('SELECT sha256, purpose, pos FROM aiimg_al_items WHERE cycle_id=? AND task_id IS NULL ORDER BY pos');
        $st->execute([$c['id']]);
        $g = ['annotate' => [], 'review' => []];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($U['pool'][$r['sha256']])) $g[$r['purpose']][$r['sha256']] = (int)$r['pos']; else $skipped++;
        if (!$g['annotate'] && !$g['review']) ai_pj_fail(409, 'Nenhuma imagem deste ciclo pode ir para uma tarefa');
        foreach (['review' => 'rever anotações', 'annotate' => 'anotar'] as $k => $lab) {
            if (!$g[$k]) continue;
            try {
                $r = ai_wf_api($pdo, 'wf_task_create', 'POST', $uid, $isAdmin, $names, ['version_id' => (int)$c['version_id'], 'name' => mb_substr("Active Learning {$c['number']}: $lab — {$c['name']}", 0, 120), 'shas' => array_keys($g[$k]),
                    'description' => 'Imagens escolhidas pelo ciclo ' . $c['number'] . ' de Active Learning, por ordem de prioridade. O motivo de cada escolha aparece no Annotation Studio; é uma suspeita a confirmar, não uma correcção a fazer.',
                    'assignees' => $t['assignees'] ?? [], 'reviewer_id' => $t['reviewer_id'] ?? null, 'priority' => $t['priority'] ?? 1, 'due_date' => $t['due_date'] ?? null, 'four_eyes' => $t['four_eyes'] ?? false], [], $deps);
            } catch (AiPjError $e) {
                if ($e->getCode() !== 409) throw $e;   // 409: já estão todas noutra tarefa aberta
                $skipped += count($g[$k]);
                continue;
            }
            $tid = (int)$r['task']['id'];
            $made[] = $tid; $skipped += (int)$r['skipped'];
            $up = $pdo->prepare('UPDATE aiimg_wf_items SET pos=? WHERE task_id=? AND sha256=?');   // a fila de trabalho segue a prioridade do ciclo
            $u2 = $pdo->prepare('UPDATE aiimg_al_items SET task_id=? WHERE cycle_id=? AND sha256=?');
            foreach ($g[$k] as $sha => $pos) { $up->execute([$pos, $tid, $sha]); if ($up->rowCount()) $u2->execute([$tid, $c['id'], $sha]); }
        }
        if (!$made) ai_pj_fail(409, 'Todas as imagens escolhidas já estão noutras tarefas abertas');
    } catch (Throwable $e) {
        ai_al_move($pdo, 'aiimg_al_cycles', (int)$c['id'], ['tasking'], $made ? 'tasked' : 'ready', $made ? ['tasked_at' => ai_pj_now()] : []);
        throw $e;
    }
    ai_al_move($pdo, 'aiimg_al_cycles', (int)$c['id'], ['tasking'], 'tasked', ['tasked_at' => ai_pj_now(), 'error' => $skipped ? "$skipped imagens ficaram de fora: já estavam noutra tarefa aberta ou deixaram de ser candidatas" : null]);
    ai_pj_audit($pdo, $uid, (int)$c['project_id'], 'active.tasks', 'cycle:' . $c['uuid'], ['tasks' => $made, 'skipped' => $skipped]);
    return ['tasks' => $made, 'skipped' => $skipped];
}

// ───────────────────────── medição antes/depois (validação) ─────────────────────────
function ai_al_eval_start(PDO $pdo, array $c, array $S, array $P, array $deps, int $uid, bool $isAdmin, array $names): array {
    $phase = (string)($P['phase'] ?? '');
    if (!in_array($phase, ['before', 'after'], true)) ai_pj_fail(422, 'phase: before ou after');
    $ev = json_decode((string)$c['eval_json'], true) ?: [];
    if (empty($ev['images'])) ai_pj_fail(409, 'Este ciclo não tem imagens de validação verificadas para medir modelos');
    if (empty($deps['store']['put']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
    $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_al_evals WHERE cycle_id=? AND phase=? AND status IN ('predicting','launching','measuring')");
    $st->execute([$c['id'], $phase]);
    if ((int)$st->fetchColumn()) ai_pj_fail(409, 'Já há uma medição em curso para esta fase');
    // o outro lado, se já existir, fixa o limiar e as frases: só assim os números se comparam
    $o = ai_pj_row($pdo, "SELECT source_json FROM aiimg_al_evals WHERE cycle_id=? AND phase<>? AND status<>'failed' ORDER BY id DESC LIMIT 1", [$c['id'], $phase]);
    $ref = $o ? json_decode($o['source_json'], true) : null;
    $conf = $ref ? (float)$ref['conf'] : (is_numeric($P['conf'] ?? null) ? (float)$P['conf'] : 0.4);
    if ($conf < 0.05 || $conf > 0.95) ai_pj_fail(422, 'conf: entre 0,05 e 0,95');
    $did = (int)$c['dataset_id'];
    if (!empty($P['source'])) {   // lote já feito sobre as imagens de validação
        $src = ai_al_sources($pdo, $did, $deps, $uid, $isAdmin, $names)[(string)$P['source']] ?? null;
        if (!$src || $src['kind'] === 'db') ai_pj_fail(404, 'Lote de previsões não encontrado neste dataset');
        $x = ['kind' => $src['kind'], 'batch' => substr($src['id'], strlen($src['kind']) + 1), 'model' => $src['model'], 'classes' => $src['classes'], 'prompts' => $src['prompts'], 'ready' => true];
    } else {
        $mid = (string)($P['model']['id'] ?? ''); $ver = (string)($P['model']['version'] ?? '');
        $v = ai_mr_version($pdo, $mid, $ver);
        $pkg = $v ? ((json_decode($v['manifest'], true) ?: [])['entry']['package'] ?? '') : '';
        $kind = [AI_GD_PKG => 'gd', AI_SAM_PKG => 'sam'][$pkg] ?? null;
        if (!$kind) ai_pj_fail(422, 'Escolhe um modelo de detecção ou segmentação aprovado');
        $classes = ai_an_classes($S['c']['d']) ?? [];
        $pr = [];
        foreach (is_array($P['prompts'] ?? null) ? $P['prompts'] : [] as $cid => $t) if (trim((string)$t) !== '') $pr[] = ['text' => (string)$t, 'class_id' => (int)$cid];
        if (!$pr && $ref) $pr = array_values(array_filter(array_map(fn($p) => is_string($p['text'] ?? null) ? ['text' => $p['text'], 'class_id' => (int)$p['class_id']] : null, $ref['prompts'] ?? [])));
        if (!$pr) foreach (array_slice($ev['classes'], 0, 16) as $cid) $pr[] = ['text' => str_replace('.', ' ', $classes[$cid] ?? ''), 'class_id' => (int)$cid];
        $b = ['version_id' => (int)$c['version_id'], 'model_id' => $mid, 'model_version' => $ver, 'server_id' => $P['server_id'] ?? null, 'name' => "Medição ($phase) · ciclo {$c['number']}", 'max_results' => 300,
              'shas' => array_column(ai_al_truth_read($c, $ev, $deps), 'sha256')];
        // limiar baixo: a precisão média precisa também das previsões fracas; a precisão/recall usa $conf
        if ($kind === 'gd') $r = ai_gd_api($pdo, 'gd_batch_create', 'POST', $uid, $isAdmin, $names, $b + ['prompts' => $pr, 'box_threshold' => 0.1, 'text_threshold' => 0.1], [], $deps);
        else $r = ai_sam_api($pdo, 'sam_batch_create', 'POST', $uid, $isAdmin, $names, $b + ['prompts' => array_map(fn($p) => ['kind' => 'text'] + $p, $pr), 'threshold' => 0.1], [], $deps);
        $x = ['kind' => $kind, 'batch' => $r['uuid'], 'model' => ['id' => $mid, 'version' => $ver], 'classes' => array_values(array_unique(array_column($pr, 'class_id'))), 'prompts' => $pr];
    }
    $x += ['conf' => $conf, 'server_id' => !empty($P['server_id']) ? (int)$P['server_id'] : null];
    $u = ai_io_uuid(); $now = ai_pj_now();
    $pdo->prepare("INSERT INTO aiimg_al_evals (uuid, cycle_id, phase, model, source_json, status, created_by, created_at, updated_at) VALUES (?,?,?,?,?,'predicting',?,?,?)")
        ->execute([$u, $c['id'], $phase, mb_substr($x['model']['id'] . ' ' . $x['model']['version'], 0, 120), ai_ds_json($x), $uid, $now, $now]);
    ai_pj_audit($pdo, $uid, (int)$c['project_id'], 'active.eval', 'cycle:' . $c['uuid'], ['phase' => $phase, 'model' => $x['model']]);
    return ['uuid' => $u, 'batch' => $x['batch']];
}
function ai_al_truth_read(array $c, array $ev, array $deps): array {
    $b = !empty($deps['store']['get']) ? ($deps['store']['get'])('ai-derived', "active/{$c['uuid']}/eval/truth.jsonl") : null;
    if (!is_string($b) || hash('sha256', $b) !== $ev['truth_sha']) ai_pj_fail(502, 'O conjunto de validação deste ciclo não está legível no MinIO');
    return array_map(fn($l) => json_decode($l, true), explode("\n", trim($b)));
}
function ai_al_eval_launch(PDO $pdo, array $e, array $c, array $deps, array $S): void {   // o lote do modelo acabou: compara com a referência
    $x = json_decode($e['source_json'], true);
    $pre = ($x['kind'] === 'gd' ? 'grounding' : 'sam3') . "/batches/{$x['batch']}/out";
    $run = ai_emb_get_json($deps, "$pre/run.json");
    if (!$run || empty($run['complete'])) ai_pj_fail(409, 'O modelo não acabou de processar as imagens de validação');
    $ev = json_decode($c['eval_json'], true);
    $cls = ai_an_classes($S['c']['d']) ?? [];
    $truth = implode("\n", array_map('ai_ds_json', ai_al_truth_read($c, $ev, $deps))) . "\n";
    $q = "active/evals/{$e['uuid']}";
    ai_emb_put($deps, 'ai-derived', "$q/request/spec.json", ai_ds_json(['format' => AI_AL_EVAL, 'eval' => $e['uuid'], 'conf' => $x['conf'], 'truth_sha' => $ev['truth_sha'], 'pred_classes' => $x['classes'],
        'classes' => array_map(fn($i) => ['id' => (int)$i, 'name' => $cls[$i] ?? "#$i"], $ev['classes'])]), 'application/json');
    ai_emb_put($deps, 'ai-derived', "$q/request/truth.jsonl", $truth, 'application/x-ndjson');
    ($deps['job'])(['uuid' => $e['uuid'], 'type' => AI_AL_PKG . '.evaluate', 'name' => mb_substr("Medição: {$e['model']}", 0, 80), 'params' => (object)[],
        'inputs' => [['kind' => 's3', 'ref' => "ai-derived/$q/request/", 'name' => 'referência'], ['kind' => 's3', 'ref' => "ai-derived/$pre/", 'name' => 'previsões']],
        'outputs' => [['kind' => 's3', 'ref' => "ai-derived/$q/out/", 'name' => 'métricas']], 'server_id' => $x['server_id'], 'category' => 'batch', 'timeout' => 43200]);
}

// ───────────────────────── avanço (página aberta ou contacto de um agente) ─────────────────────────
// Age sempre em nome de quem criou o ciclo/medição, com as permissões que essa pessoa tem agora. Cada passo muda o estado antes de agir: não se repete.
function ai_al_sync(PDO $pdo, callable $jobStatus, callable $depsFor, callable $isAdm, array $names, ?int $cycle = null, int $max = 3): int {
    $old = date('Y-m-d H:i:s', time() - 60 * AI_AL_STALE_MIN);
    $n = 0;
    $w = $cycle !== null ? ' AND id=' . $cycle : '';
    foreach ($pdo->query("SELECT * FROM aiimg_al_cycles WHERE status IN ('scoring','importing')$w ORDER BY id LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if ($n >= $max) return $n;
        if ($c['status'] === 'importing' && $c['updated_at'] > $old) continue;
        $done = ai_emb_done($jobStatus($c['job_uuid']));
        if ($done === null) continue;
        $n++;
        if (!$done) { ai_al_move($pdo, 'aiimg_al_cycles', (int)$c['id'], AI_AL_OPEN, 'failed', ['error' => 'A tarefa de selecção não terminou com sucesso']); continue; }
        $st = $pdo->prepare("UPDATE aiimg_al_cycles SET status='importing', updated_at=? WHERE id=? AND status=? AND updated_at=?");
        $st->execute([ai_pj_now(), $c['id'], $c['status'], $c['updated_at']]);
        if ($st->rowCount() !== 1) continue;
        $u = (int)$c['created_by'];
        try { ai_al_import($pdo, $c, $depsFor($u), $u, $isAdm($u), $names); }
        catch (Throwable $e) {
            if (!($e instanceof AiPjError)) error_log('aiimage active: ' . $e->getMessage());
            ai_al_move($pdo, 'aiimg_al_cycles', (int)$c['id'], ['importing'], 'failed', ['error' => ai_al_err($e)]);
        }
    }
    $w = $cycle !== null ? ' AND e.cycle_id=' . $cycle : '';
    foreach ($pdo->query("SELECT e.* FROM aiimg_al_evals e WHERE e.status IN ('predicting','launching','measuring')$w ORDER BY e.id LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) as $e) {
        if ($n >= $max) return $n;
        $fail = fn(string $m) => ai_al_move($pdo, 'aiimg_al_evals', (int)$e['id'], AI_AL_EVAL_OPEN, 'failed', ['error' => $m]);
        if ($e['status'] === 'launching') { if ($e['updated_at'] < $old) $fail('O PK não conseguiu lançar a medição'); continue; }
        $x = json_decode($e['source_json'], true);
        $done = $e['status'] === 'predicting' && !empty($x['ready']) ? true : ai_emb_done($jobStatus($e['status'] === 'predicting' ? $x['batch'] : $e['job_uuid']));
        if ($done === null) continue;
        $n++;
        if (!$done) { $fail($e['status'] === 'predicting' ? 'O lote do modelo não terminou com sucesso' : 'A tarefa de medição não terminou com sucesso: vê o registo em Jobs'); continue; }
        $u = (int)$e['created_by'];
        try {
            $deps = $depsFor($u);
            $c = ai_pj_row($pdo, 'SELECT * FROM aiimg_al_cycles WHERE id=?', [$e['cycle_id']]);
            $S = ai_md_scope($pdo, ['version_id' => (int)$c['version_id']], $u, $isAdm($u));
            if ($e['status'] === 'predicting') {
                if (!ai_al_move($pdo, 'aiimg_al_evals', (int)$e['id'], ['predicting'], 'launching')) continue;
                ai_md_need($pdo, $S, 'run', $u, 'al_eval');
                ai_al_eval_launch($pdo, $e, $c, $deps, $S);
                ai_al_move($pdo, 'aiimg_al_evals', (int)$e['id'], ['launching'], 'measuring', ['job_uuid' => $e['uuid']]);
            } else {
                $m = ai_al_metrics_clean(ai_emb_get_json($deps, "active/evals/{$e['uuid']}/out/metrics.json"), ai_an_classes($S['c']['d']) ?? []);
                if (!$m || $m['truth_sha'] !== json_decode($c['eval_json'], true)['truth_sha']) ai_pj_fail(502, 'A tarefa terminou sem métricas válidas');
                ai_al_move($pdo, 'aiimg_al_evals', (int)$e['id'], ['measuring'], 'ready', ['metrics_json' => ai_ds_json($m)]);
            }
        } catch (Throwable $err) {
            if (!($err instanceof AiPjError)) error_log('aiimage active: ' . $err->getMessage());
            $fail(ai_al_err($err));
        }
    }
    return $n;
}

// ───────────────────────── leitura ─────────────────────────
// Porque é que uma imagem está nesta tarefa (Annotation Studio)
function ai_al_why(PDO $pdo, array $S, string $sha, int $taskId): array {
    $c = ai_pj_row($pdo, 'SELECT c.* FROM aiimg_al_items i JOIN aiimg_al_cycles c ON c.id=i.cycle_id WHERE i.task_id=? AND i.sha256=? LIMIT 1', [$taskId, $sha]);
    return $c ? ai_al_reasons($pdo, $c, [$sha], ai_an_classes($S['c']['d']) ?? [])[$sha] ?? [] : [];
}
function ai_al_reasons(PDO $pdo, array $c, array $shas, array $classes): array {
    $srcs = json_decode($c['config_json'], true)['sources'] ?? []; $o = [];
    foreach (array_chunk($shas, 400) as $ch) {
        $st = $pdo->prepare('SELECT * FROM aiimg_al_reasons WHERE cycle_id=? AND sha256 IN (' . ai_wf_in($ch) . ') ORDER BY id');
        $st->execute(array_merge([$c['id']], $ch));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode($r['data_json'], true) ?: [];
            $o[$r['sha256']][] = ['strategy' => $r['strategy'], 'label' => AI_AL_STRATEGIES[$r['strategy']]['label'] ?? $r['strategy'], 'code' => $r['code'], 'score' => (float)$r['score'], 'annotation_id' => $r['ann_uid'],
                                  'box' => $d['box'] ?? null, 'text' => ai_al_text($r['code'], $d, $classes, $srcs)];
        }
    }
    return $o;
}
function ai_al_public(array $c, array $names): array {
    $cfg = json_decode($c['config_json'], true); $ev = json_decode((string)$c['eval_json'], true) ?: null;
    foreach ($cfg['sources'] as &$s) unset($s['ref'], $s['key']);
    return ['uuid' => $c['uuid'], 'number' => (int)$c['number'], 'name' => $c['name'], 'status' => $c['status'], 'dataset_id' => (int)$c['dataset_id'], 'version_id' => (int)$c['version_id'], 'config' => $cfg,
            'eval' => $ev ? ['images' => $ev['images'], 'classes' => $ev['classes'], 'assumed' => $ev['assumed']] : null, 'summary' => json_decode((string)$c['summary_json'], true), 'error' => $c['error'], 'job_uuid' => $c['job_uuid'],
            'created_by' => $names[(int)$c['created_by']] ?? '', 'created_at' => $c['created_at'], 'tasked_at' => $c['tasked_at'], 'closed_at' => $c['closed_at']];
}
// O que as pessoas fizeram com o que cada estratégia apontou: revistas (submetidas/decididas) e, dessas, em quantas houve alterações às anotações
function ai_al_outcome(PDO $pdo, array $c): array {
    $o = ['images' => 0, 'reviewed' => 0, 'changed' => 0, 'strategies' => []];
    if (!$c['tasked_at']) return $o;
    $st = $pdo->prepare('SELECT i.sha256, i.scores_json, w.state FROM aiimg_al_items i JOIN aiimg_wf_items w ON w.task_id=i.task_id AND w.sha256=i.sha256 WHERE i.cycle_id=?');
    $st->execute([$c['id']]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $ch = [];
    foreach (array_chunk(array_column($rows, 'sha256'), 400) as $s) {   // rejeitar uma proposta de modelo também é uma decisão, mas não muda as anotações humanas
        $q = $pdo->prepare("SELECT DISTINCT a.image_sha256 FROM aiimg_annotations a WHERE a.dataset_id=? AND a.created_at>=? AND a.image_sha256 IN (" . ai_wf_in($s) . ") AND (a.category IN ('human','corrected') OR (a.category='rejected' AND a.origin<>'model'))");
        $q->execute(array_merge([(int)$c['dataset_id'], $c['tasked_at']], $s));
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $x) $ch[$x] = true;
    }
    foreach ($rows as $r) {
        $rev = in_array($r['state'], ['review', 'approved'], true); $chg = $rev && isset($ch[$r['sha256']]);
        $o['images']++; $o['reviewed'] += $rev; $o['changed'] += $chg;
        foreach (json_decode($r['scores_json'], true) ?: [] as $k => $v) {
            if (!$v) continue;
            $o['strategies'][$k] ??= ['images' => 0, 'reviewed' => 0, 'changed' => 0];
            $o['strategies'][$k]['images']++; $o['strategies'][$k]['reviewed'] += $rev; $o['strategies'][$k]['changed'] += $chg;
        }
    }
    return $o;
}
function ai_al_evals(PDO $pdo, array $c, array $names): array {
    $st = $pdo->prepare('SELECT * FROM aiimg_al_evals WHERE cycle_id=? ORDER BY id DESC');
    $st->execute([$c['id']]);
    $last = ['before' => null, 'after' => null]; $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $m = $e['metrics_json'] ? json_decode($e['metrics_json'], true) : null;
        if ($m && !$last[$e['phase']]) $last[$e['phase']] = $m;
        $x = json_decode($e['source_json'], true);
        $out[] = ['uuid' => $e['uuid'], 'phase' => $e['phase'], 'model' => $e['model'], 'status' => $e['status'], 'error' => $e['error'], 'conf' => $x['conf'], 'batch' => $x['batch'], 'job_uuid' => $e['job_uuid'],
                  'total' => $m['total'] ?? null, 'missing' => $m['missing'] ?? null, 'created_by' => $names[(int)$e['created_by']] ?? '', 'created_at' => $e['created_at']];
    }
    return ['evals' => $out, 'compare' => ai_al_compare($last['before'], $last['after'])];
}

// ───────────────────────── API ─────────────────────────
function ai_al_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps, ?callable $depsFor = null, ?callable $isAdm = null): array {
    if (!in_array($action, AI_AL_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = in_array($action, AI_AL_GET, true) ? $get : $in;
    $now = ai_pj_now();
    $sync = function (int $cid) use ($pdo, $deps, $depsFor, $isAdm, $names) { if (!empty($deps['job_status']) && $depsFor && $isAdm) ai_al_sync($pdo, $deps['job_status'], $depsFor, $isAdm, $names, $cid); };
    $scope = function () use ($pdo, $P, $uid, $isAdmin): array {
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        ai_md_need($pdo, $S, 'view', $uid, 'active_learning');
        return $S;
    };
    switch ($action) {
    case 'al_options': {   // ?version_id
        $S = $scope(); $did = (int)$S['dataset_id'];
        if (ai_ex_is_agg($pdo, $S)) return ['agg' => true, 'caps' => $S['caps']];
        $cls = ai_on_classes(ai_on_doc_of($S['c']['d'])); $names_ = ai_an_classes($S['c']['d']) ?? []; $obj = ai_on_objects($cls);
        $U = ai_al_universe($pdo, $did, (int)$S['id']);
        $ocl = array_intersect_key($names_, array_flip($obj)); $cnt = array_fill_keys($obj, 0); $seen = 0;
        foreach (array_chunk(array_map('strval', array_keys($U['pool'])), 2000) as $ch) {
            [$A, $n] = ai_al_annotations($pdo, $did, $ch, $ocl, true);
            $seen += count(array_filter($A, 'ai_al_seen'));
            foreach ($n as $i => $v) $cnt[$i] += $v;
        }
        $val = array_map('strval', array_keys($U['val']));
        $models = [];
        foreach ($pdo->query("SELECT * FROM aiimg_mr_versions WHERE status='approved' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $m = json_decode($v['manifest'], true) ?: [];
            if (in_array($m['entry']['package'] ?? '', [AI_GD_PKG, AI_SAM_PKG], true)) $models[] = ['id' => $v['model_id'], 'version' => $v['version'], 'name' => $m['name'] ?? $v['model_id']];
        }
        $ix = $pdo->prepare("SELECT v.id, v.version, v.count, v.model_id, i.name FROM aiimg_emb_versions v JOIN aiimg_emb_indexes i ON i.id=v.index_id WHERE i.project_id=? AND v.status='ready' ORDER BY v.id DESC LIMIT 50");
        $ix->execute([$S['project_id']]);
        $srv = [];
        foreach ($pdo->query('SELECT id, name, owner_id, runtime_json FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $s) {
            if (!$isAdmin && (int)$s['owner_id'] !== $uid) continue;
            $pl = array_column((json_decode((string)$s['runtime_json'], true) ?: [])['plugins'] ?? [], 'id');
            $srv[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'ready' => in_array(AI_AL_PKG . '.select', $pl, true)];
        }
        return ['agg' => false, 'caps' => $S['caps'], 'classes' => array_map(fn($i) => ['id' => $i, 'name' => $names_[$i], 'count' => $cnt[$i]], $obj),
                'images' => ['pool' => count($U['pool']), 'seen' => $seen, 'val' => count($val), 'val_verified' => count(ai_al_truth($pdo, $did, $val, $names_, $obj, false, true)),
                             'val_annotated' => count(ai_al_truth($pdo, $did, $val, $names_, $obj, true, true)), 'test' => $U['test']],
                'strategies' => AI_AL_STRATEGIES, 'combine' => AI_AL_COMBINE, 'budget_max' => AI_AL_BUDGET_MAX, 'indexes' => $ix->fetchAll(PDO::FETCH_ASSOC), 'models' => $models, 'servers' => $srv,
                'sources' => array_map(fn($s) => array_diff_key($s, ['ref' => 1, 'prompts' => 1, 'key' => 1]), array_values(ai_al_sources($pdo, $did, $deps, $uid, $isAdmin, $names)))];
    }
    case 'al_create': {   // {version_id, name?, config{strategies{id:{weight,params}}, combine, budget, pool, sources[], index_version_id?, server_id?, repeat?, task{auto, assignees[], reviewer_id?, priority?, due_date?, four_eyes?}, eval{assume_complete?, model?|source?, conf?, prompts?}}}
        $S = $scope(); $did = (int)$S['dataset_id'];
        if (ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'O Active Learning trabalha sobre uma versão de dataset (os agregados anotam-se nas versões de origem)');
        ai_md_need($pdo, $S, 'run', $uid, 'al_create');
        $k = is_array($P['config'] ?? null) ? $P['config'] : [];
        $all = ai_al_sources($pdo, $did, $deps, $uid, $isAdmin, $names);
        $srcs = [];
        foreach (is_array($k['sources'] ?? null) ? array_slice($k['sources'], 0, 8) : [] as $id) {
            if (!is_string($id) || !isset($all[$id])) ai_pj_fail(404, 'Previsões não encontradas neste dataset');
            $srcs[$id] = $all[$id];
        }
        $ver = !empty($k['index_version_id']) ? ai_emb_version_for($pdo, (int)$k['index_version_id'], $uid, $isAdmin, $deps) : null;
        if ($ver) { [$ok, $uu] = ai_emb_allowed_for_version($pdo, $ver, $uid, $isAdmin); if (count($ok) !== count($uu)) ai_pj_fail(403, 'Não tens acesso a todas as origens deste índice'); }
        // dois lotes do mesmo modelo não são dois modelos: a divergência entre eles não quer dizer nada
        $cfg = ai_al_config($k, ['preds' => count(array_unique(array_map(fn($s) => $s['model']['id'] . '@' . $s['model']['version'], $srcs))), 'index' => $ver !== null]);
        $cfg['sources'] = array_map(fn($s) => array_diff_key($s, ['prompts' => 1]), array_values($srcs));
        $cfg['index_version_id'] = $ver ? (int)$ver['id'] : null;
        $cfg['index_name'] = $ver ? $ver['iname'] . ' v' . $ver['version'] : null;
        $cfg['server_id'] = !empty($k['server_id']) ? (int)$k['server_id'] : null;
        $cfg['repeat'] = !empty($k['repeat']);
        $t = is_array($k['task'] ?? null) ? $k['task'] : [];
        $cfg['task'] = ['auto' => $t['auto'] ?? true ? true : false, 'assignees' => array_values(array_unique(array_filter(array_map('intval', (array)($t['assignees'] ?? []))))), 'reviewer_id' => !empty($t['reviewer_id']) ? (int)$t['reviewer_id'] : null,
                        'priority' => ai_wf_prio($t['priority'] ?? null), 'due_date' => ai_wf_date($t['due_date'] ?? null), 'four_eyes' => !empty($t['four_eyes'])];
        if ($cfg['task']['auto']) ai_md_need($pdo, $S, 'review', $uid, 'wf_task_create');
        foreach ($cfg['task']['assignees'] as $u) if (!ai_wf_user_cap($pdo, (int)$S['project_id'], $u, 'annotate')) ai_pj_fail(422, 'O utilizador ' . ($names[$u] ?? "user$u") . ' não pode anotar neste projecto');
        if ($cfg['task']['reviewer_id'] && !ai_wf_user_cap($pdo, (int)$S['project_id'], $cfg['task']['reviewer_id'], 'review')) ai_pj_fail(422, 'O revisor escolhido não pode rever neste projecto');
        if (empty($deps['store']['put']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
        $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_al_cycles WHERE created_by=? AND status IN ('scoring','importing')");
        $st->execute([$uid]);
        if ((int)$st->fetchColumn() >= AI_AL_OPEN_PER_USER) ai_pj_fail(429, 'Tens ' . AI_AL_OPEN_PER_USER . ' ciclos em cálculo: espera que terminem');
        $cd = ai_on_classes(ai_on_doc_of($S['c']['d'])); $classes = ai_an_classes($S['c']['d']) ?? []; $obj = ai_on_objects($cd);
        if (!$classes) ai_pj_fail(422, 'O dataset precisa de uma ontologia com classes');
        $U = ai_al_universe($pdo, $did, (int)$S['id']);
        $pool = array_map('strval', array_keys($U['pool']));
        if (!$pool) ai_pj_fail(422, 'Não há imagens candidatas: todas são de validação ou de teste');
        if (count($pool) > AI_AL_IMAGES_MAX) ai_pj_fail(422, 'Demasiadas imagens (até ' . AI_AL_IMAGES_MAX . ')');
        $ocl = array_intersect_key($classes, array_flip($obj)); $cnt = array_fill_keys($obj, 0); $A = [];
        // fora da escolha (mas ainda contexto): em tarefas abertas, já escolhidas num ciclo anterior, ou fora do tipo de imagens pedido
        $st = $pdo->prepare("SELECT DISTINCT w.sha256 FROM aiimg_wf_items w JOIN aiimg_wf_tasks t ON t.id=w.task_id WHERE w.dataset_id=? AND t.status='open'");
        $st->execute([$did]);
        $busy = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
        if (!$cfg['repeat']) {
            $st = $pdo->prepare('SELECT DISTINCT i.sha256 FROM aiimg_al_items i JOIN aiimg_al_cycles c ON c.id=i.cycle_id WHERE c.dataset_id=? AND i.task_id IS NOT NULL');
            $st->execute([$did]);
            $busy += array_flip($st->fetchAll(PDO::FETCH_COLUMN));
        }
        $keys = array_column(array_filter($cfg['sources'], fn($s) => $s['kind'] === 'db'), 'key', 'id');
        $blocked = []; $doc = '';
        foreach ($pool as $n0 => $sha) {   // aos blocos: num dataset grande as anotações não cabem todas em memória
            if ($n0 % 2000 === 0) { [$A, $n] = ai_al_annotations($pdo, $did, array_slice($pool, $n0, 2000), $ocl); foreach ($n as $i => $v) $cnt[$i] += $v; }
            $x = $A[$sha] ?? null; $seen = ai_al_seen($x);
            if (isset($busy[$sha]) || ($cfg['pool'] === 'unannotated' && $seen) || ($cfg['pool'] === 'annotated' && !$seen)) $blocked[] = $sha;
            $pr = [];
            foreach ($cfg['sources'] as $n => $s) if (isset($keys[$s['id']], $x['preds'][$keys[$s['id']]])) $pr[(string)$n] = $x['preds'][$keys[$s['id']]];
            $doc .= ai_ds_json(['sha256' => $sha] + ($x ? array_filter(['seen' => $seen, 'verified' => in_array($x['cov']['status'] ?? null, ['complete', 'empty'], true), 'anns' => $x['anns'], 'nobox' => $x['nobox'], 'rejected' => $x['rejected'], 'preds' => $pr ? (object)$pr : null]) : [])) . "\n";
        }
        if (count($blocked) === count($pool)) ai_pj_fail(409, 'Não sobra nenhuma imagem para escolher: as candidatas já estão em tarefas abertas, em ciclos anteriores, ou não são do tipo pedido');
        $e = is_array($k['eval'] ?? null) ? $k['eval'] : [];
        $truth = ai_al_truth($pdo, $did, array_map('strval', array_keys($U['val'])), $classes, $obj, !empty($e['assume_complete']));
        $uuid = ai_io_uuid(); $pre = "active/$uuid"; $ev = null; $warn = [];
        if ($truth) {   // congelada agora: antes e depois medem-se contra exactamente as mesmas imagens e anotações
            $body = implode("\n", array_map('ai_ds_json', $truth)) . "\n";
            $has = [];
            foreach ($truth as $x) foreach ($x['anns'] as $a) $has[$a['class']] = true;
            $ev = ['images' => count($truth), 'truth_sha' => hash('sha256', $body), 'classes' => array_map('intval', array_values(array_intersect($obj, array_keys($has)))), 'assumed' => !empty($e['assume_complete'])];
            if ($ev['classes']) ai_emb_put($deps, 'ai-derived', "$pre/eval/truth.jsonl", $body, 'application/x-ndjson'); else $ev = null;
        }
        $rel = [];
        foreach ($obj as $i) foreach (ai_on_ancestors($cd, $i) as $p) $rel[] = [$i, $p];
        $inputs = [['kind' => 's3', 'ref' => "ai-derived/$pre/request/", 'name' => 'candidatas']]; $ss = []; $ixn = null;
        if ($ver) { $ixn = count($inputs); $inputs[] = ['kind' => 's3', 'ref' => 'ai-derived/' . ai_emb_prefix_index($ver['iuuid'], (int)$ver['version']) . '/out/', 'name' => 'índice']; }
        foreach ($cfg['sources'] as $s) {
            $ss[] = ['id' => $s['id'], 'label' => $s['label'], 'classes' => $s['classes'], 'input' => $s['ref'] ? count($inputs) : null];
            if ($s['ref']) $inputs[] = ['kind' => 's3', 'ref' => $s['ref'], 'name' => mb_substr('previsões ' . $s['label'], 0, 60)];
        }
        $spec = ['format' => AI_AL_SELECT, 'cycle' => $uuid, 'budget' => $cfg['budget'], 'combine' => $cfg['combine'], 'strategies' => array_map(fn($x) => ['weight' => $x['weight'], 'params' => (object)$x['params']], $cfg['strategies']),
                 'class_counts' => (object)$cnt, 'related' => $rel, 'sources' => $ss, 'index_input' => $ixn, 'blocked' => $blocked];
        ai_emb_put($deps, 'ai-derived', "$pre/request/spec.json", ai_ds_json($spec), 'application/json');
        ai_emb_put($deps, 'ai-derived', "$pre/request/candidates.jsonl", $doc, 'application/x-ndjson');
        $st = $pdo->prepare('SELECT COALESCE(MAX(number),0)+1 FROM aiimg_al_cycles WHERE dataset_id=?');
        $st->execute([$did]);
        $num = (int)$st->fetchColumn();
        $name = ai_pj_text($P['name'] ?? '', 80) ?: 'Ciclo ' . $num;
        $sum = ['pool' => count($pool), 'selectable' => count($pool) - count($blocked), 'test_excluded' => $U['test'], 'val_excluded' => count($U['val']), 'class_counts' => (object)$cnt];
        try {
            $pdo->prepare("INSERT INTO aiimg_al_cycles (uuid, project_id, dataset_id, version_id, number, name, status, config_json, eval_json, summary_json, job_uuid, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,'scoring',?,?,?,?,?,?,?)")
                ->execute([$uuid, $S['project_id'], $did, $S['id'], $num, $name, ai_ds_json($cfg), $ev ? ai_ds_json($ev) : null, ai_ds_json($sum), $uuid, $uid, $now, $now]);
        } catch (PDOException $x) { if ((string)$x->getCode() === '23000') ai_pj_fail(409, 'Outra pessoa criou um ciclo neste dataset ao mesmo tempo: tenta de novo'); throw $x; }
        try {
            $jr = ($deps['job'])(['uuid' => $uuid, 'type' => AI_AL_PKG . ($ver ? '.select_embed' : '.select'), 'name' => mb_substr("Active Learning $num: " . $S['name'], 0, 80), 'params' => (object)[], 'inputs' => $inputs,
                                  'outputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/out/", 'name' => 'selecção']], 'server_id' => $cfg['server_id'], 'category' => 'batch', 'timeout' => 43200]);
        } catch (AiPjError $x) { $pdo->prepare("UPDATE aiimg_al_cycles SET status='failed', error=? WHERE uuid=?")->execute([ai_al_err($x), $uuid]); throw $x; }
        if (!empty($jr['warning'])) $warn[] = $jr['warning'];
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'active.create', 'cycle:' . $uuid, ['dataset' => $S['name'], 'strategies' => array_keys($cfg['strategies']), 'budget' => $cfg['budget'], 'test_excluded' => $U['test']]);
        if (!empty($e['model']) || !empty($e['source'])) {
            try { ai_al_eval_start($pdo, ai_pj_row($pdo, 'SELECT * FROM aiimg_al_cycles WHERE uuid=?', [$uuid]), $S, ['phase' => 'before', 'server_id' => $cfg['server_id']] + $e, $deps, $uid, $isAdmin, $names); }
            catch (AiPjError $x) { $warn[] = 'A medição «antes» não arrancou: ' . $x->getMessage(); }
        }
        return ['ok' => true, 'uuid' => $uuid, 'number' => $num, 'warning' => implode(' · ', $warn) ?: null];
    }
    case 'al_cycles': {   // ?version_id → ciclos do dataset
        $S = $scope();
        $q = 'SELECT * FROM aiimg_al_cycles WHERE dataset_id=? ORDER BY number DESC LIMIT 100';
        $st = $pdo->prepare($q); $st->execute([$S['dataset_id']]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (in_array($c['status'], AI_AL_OPEN, true)) { $sync((int)$c['id']); $c = ai_pj_row($pdo, 'SELECT * FROM aiimg_al_cycles WHERE id=?', [$c['id']]); }
            $e = ai_al_evals($pdo, $c, $names);
            $out[] = array_diff_key(ai_al_public($c, $names), ['config' => 1]) + ['outcome' => array_diff_key(ai_al_outcome($pdo, $c), ['strategies' => 1]), 'compare' => $e['compare'] ? array_diff_key($e['compare'], ['classes' => 1]) : null];
        }
        return ['caps' => $S['caps'], 'agg' => ai_ex_is_agg($pdo, $S), 'cycles' => $out];
    }
    case 'al_get': {   // ?uuid
        [$c, $S, $d] = ai_al_cycle($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        $sync((int)$c['id']);
        $c = ai_pj_row($pdo, 'SELECT * FROM aiimg_al_cycles WHERE id=?', [$c['id']]);
        $st = $pdo->prepare('SELECT DISTINCT t.id, t.name, t.status FROM aiimg_al_items i JOIN aiimg_wf_tasks t ON t.id=i.task_id WHERE i.cycle_id=? ORDER BY t.id');
        $st->execute([$c['id']]);
        $tk = $st->fetchAll(PDO::FETCH_ASSOC);
        $cn = $tk ? ai_wf_counts($pdo, array_map('intval', array_column($tk, 'id'))) : [];
        $st = $pdo->prepare('SELECT strategy, COUNT(DISTINCT sha256) AS n, COUNT(*) AS r FROM aiimg_al_reasons WHERE cycle_id=? GROUP BY strategy');
        $st->execute([$c['id']]);
        return ['cycle' => ai_al_public($c, $names), 'dataset' => $S['name'], 'caps' => $S['caps'], 'classes' => (object)(ai_an_classes($d) ?? []), 'strategies' => array_map(fn($s) => ['label' => $s['label'], 'desc' => $s['desc']], AI_AL_STRATEGIES),
                'by_strategy' => array_map(fn($r) => ['id' => $r['strategy'], 'images' => (int)$r['n'], 'reasons' => (int)$r['r']], $st->fetchAll(PDO::FETCH_ASSOC)),
                'tasks' => array_map(fn($t) => ['id' => (int)$t['id'], 'name' => $t['name'], 'status' => $t['status'], 'counts' => $cn[(int)$t['id']] ?? null], $tk), 'outcome' => ai_al_outcome($pdo, $c)] + ai_al_evals($pdo, $c, $names);
    }
    case 'al_items': {   // ?uuid[&strategy][&purpose][&page] → imagens escolhidas, por prioridade, com os motivos
        [$c, $S, $d] = ai_al_cycle($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        $w = ['i.cycle_id=?']; $a = [$c['id']];
        if (isset(AI_AL_STRATEGIES[$P['strategy'] ?? ''])) { $w[] = 'i.sha256 IN (SELECT r.sha256 FROM aiimg_al_reasons r WHERE r.cycle_id=? AND r.strategy=?)'; array_push($a, $c['id'], $P['strategy']); }
        if (in_array($P['purpose'] ?? '', ['annotate', 'review'], true)) { $w[] = 'i.purpose=?'; $a[] = $P['purpose']; }
        $page = max(0, min(10000, (int)($P['page'] ?? 0))); $lim = 24;
        $w = implode(' AND ', $w);
        $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_al_items i WHERE $w"); $st->execute($a);
        $total = (int)$st->fetchColumn();
        $st = $pdo->prepare("SELECT i.*, w.state FROM aiimg_al_items i LEFT JOIN aiimg_wf_items w ON w.task_id=i.task_id AND w.sha256=i.sha256 WHERE $w ORDER BY i.pos LIMIT $lim OFFSET " . ($page * $lim));
        $st->execute($a);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $shas = array_column($rows, 'sha256'); $im = $dim = [];
        if ($shas) {
            $st = $pdo->prepare('SELECT i.id, i.sha256, i.size, i.name, i.collection_id, m.split FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND i.sha256 IN (' . ai_wf_in($shas) . ') ORDER BY i.id');
            $st->execute(array_merge([$c['version_id']], $shas));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $im[$r['sha256']] ??= $r;
            $st = $pdo->prepare('SELECT sha256, width, height FROM aiimg_an_images WHERE sha256 IN (' . ai_wf_in($shas) . ')');
            $st->execute($shas);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $dim[$r['sha256']] = [(int)$r['width'], (int)$r['height']];
        }
        $pub = $im ? array_column(ai_md_items_public($pdo, $S, array_values($im), $deps, ['thumb', 'meta']), null, 'sha256') : [];
        $why = ai_al_reasons($pdo, $c, $shas, ai_an_classes($d) ?? []);
        return ['total' => $total, 'page' => $page, 'pages' => (int)ceil($total / $lim), 'items' => array_map(fn($r) => ['sha256' => $r['sha256'], 'rank' => (int)$r['pos'], 'name' => $im[$r['sha256']]['name'] ?? $r['sha256'], 'in_version' => isset($im[$r['sha256']]),
            'score' => (float)$r['score'], 'scores' => json_decode($r['scores_json'], true), 'purpose' => $r['purpose'], 'via' => $r['via'], 'task_id' => $r['task_id'] !== null ? (int)$r['task_id'] : null, 'state' => $r['state'],
            'dims' => $dim[$r['sha256']] ?? null, 'v' => $pub[$r['sha256']]['v'] ?? null, 'reasons' => $why[$r['sha256']] ?? []], $rows)];
    }
    case 'al_tasks': {   // {uuid, task{…}} → cria as tarefas (quando não foi automático, ou depois de uma falha)
        [$c, $S] = ai_al_cycle($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'review');
        if ($c['status'] !== 'ready') ai_pj_fail(409, 'Só se criam tarefas de uma selecção pronta e ainda sem tarefas');
        return ['ok' => true] + ai_al_make_tasks($pdo, $c, is_array($P['task'] ?? null) ? $P['task'] : json_decode($c['config_json'], true)['task'], $deps, $uid, $isAdmin, $names);
    }
    case 'al_eval_create': {   // {uuid, phase: before|after, model{id,version} | source, prompts{class_id: frase}?, conf?, server_id?}
        [$c, $S] = ai_al_cycle($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run');
        return ['ok' => true] + ai_al_eval_start($pdo, $c, $S, $P, $deps, $uid, $isAdmin, $names);
    }
    case 'al_cancel': case 'al_close': {
        [$c] = ai_al_cycle($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run');
        $x = $action === 'al_cancel';
        if (!ai_al_move($pdo, 'aiimg_al_cycles', (int)$c['id'], $x ? ['scoring'] : ['ready', 'tasked'], $x ? 'cancelled' : 'closed', $x ? [] : ['closed_at' => $now]))
            ai_pj_fail(409, $x ? 'Só se cancela enquanto a selecção está a ser calculada' : 'Só se fecha um ciclo com a selecção pronta');
        if ($x && !empty($deps['job_cancel'])) ($deps['job_cancel'])($c['job_uuid']);
        ai_pj_audit($pdo, $uid, (int)$c['project_id'], $x ? 'active.cancel' : 'active.close', 'cycle:' . $c['uuid']);
        return ['ok' => true];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
    return [];
}
