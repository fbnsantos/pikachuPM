<?php
// api/aiimage_training.php — Training Manager (página Training): treina detectores (AI_TR_FW: YOLO, RT-DETR, LibreYOLO…) nos servidores emparelhados com uma versão imutável de um dataset.
//   tr_options  o que se pode treinar com esta versão: implementações, modelos base aprovados, hiperparâmetros (do package.json), imagens utilizáveis, licenças
//   tr_create   congela o pedido no MinIO (classes, anotações, semente, hiperparâmetros) e lança a tarefa pk<implementação>.train no Job Manager
//   tr_list / tr_get / tr_file   treinos do projecto; um treino (métricas por época, checkpoints, tarefas, avaliações, artefactos); um ficheiro de texto dele
//   tr_resume   continua do último checkpoint no MinIO, em qualquer servidor (ou recomeça do zero, com o mesmo pedido)
//   tr_eval / tr_cancel
// Regras:
//   • O PK nunca treina: cada implementação é um plugin independente de um pacote assinado (AI_TR_FW). Uma GPU por treino; a VRAM de várias GPUs nunca se soma.
//   • Só versões publicadas. O conjunto de teste nunca chega à tarefa de treino: nem imagens, nem anotações, nem contagens. Uma imagem que seja «teste» em
//     qualquer versão do dataset não entra no treino nem na validação.
//   • Falta de anotação não é ausência de objecto: só entram no treino imagens em que todas as classes escolhidas estão verificadas (cobertura), ou, se a pessoa o
//     declarar, imagens anotadas sem cobertura registada.
//   • O limiar de confiança escolhe-se na validação e aplica-se ao teste. O teste mede-se uma vez por treino, com a referência congelada no início.
//   • Nada se substitui no MinIO: cada execução escreve em training/<treino>/<execução>/. O modelo final entra no Model Registry como rascunho (aprovar é de um administrador).
//   • Pseudo-labels e knowledge distillation só entram por $deps['tr_ext'], preparado no servidor por aiimage_teacher.php: o browser não os consegue pedir aqui. Só no treino; a validação e o teste são sempre humanos.
//   • As classes originais não mudam: o modelo guarda a correspondência índice → classe da ontologia (classes.json).
// Funções testadas sobre SQLite em tests/aiimage/test_training.py.

require_once __DIR__ . '/aiimage_active.php';

const AI_TR_FORMAT = 'pktrain/1';
const AI_TR_FORMAT_KD = 'pktrain/2';   // com professor (knowledge distillation): os pacotes anteriores a 1.1.0 recusam o pedido em vez de ignorar o professor
const AI_TR_EVAL = 'pktrain-eval/1';
const AI_TR_BUCKET = 'ai-experiments';
const AI_TR_ACTIONS = ['tr_options', 'tr_create', 'tr_list', 'tr_get', 'tr_file', 'tr_resume', 'tr_eval', 'tr_cancel'];
const AI_TR_GET = ['tr_options', 'tr_list', 'tr_get', 'tr_file'];
const AI_TR_OPEN = ['training', 'registering', 'evaluating'];
const AI_TR_STALE_MIN = 10;
const AI_TR_IMAGES_MAX = 200000;
const AI_TR_TIMEOUT = 1209600;   // 14 dias
// Licenças verificadas nas fontes oficiais em 2026-12-21 e 22 (ver LICENSE_NOTICE.md de cada pacote)
const AI_TR_FW = [
    'yolo' => ['pkg' => 'pkyolo', 'label' => 'YOLO (Ultralytics)', 'resume' => true, 'license' => ['spdx' => 'AGPL-3.0', 'url' => 'https://www.ultralytics.com/license',
        'summary' => 'Código AGPL-3.0. A Ultralytics declara que os modelos treinados com ele também ficam sob AGPL-3.0, mesmo só para uso interno e mesmo sem pesos pré-treinados. Sem cumprir a AGPL (publicar o código da obra derivada) é preciso a licença Ultralytics Enterprise.']],
    'libre' => ['pkg' => 'pklibre', 'label' => 'LibreYOLO', 'resume' => true, 'license' => ['spdx' => 'MIT', 'url' => 'https://github.com/LibreYOLO/libreyolo/blob/main/LICENSE',
        'summary' => 'Alternativa à Ultralytics sem AGPL: YOLOv9, YOLOX, RTMDet, PP-PicoDet, D-FINE, RF-DETR, DEIMv2 e EdgeCrafter. Código MIT. O modelo treinado herda a licença dos pesos do modelo base: MIT ou Apache-2.0, excepto o DEIMv2-S, que usa o DINOv3 e fica sob a DINOv3 License (tem restrições de utilização).']],
    'rtdetr' => ['pkg' => 'pkrtdetr', 'label' => 'RT-DETR, LW-DETR e EfficientDet', 'resume' => true, 'license' => ['spdx' => 'Apache-2.0', 'url' => 'https://github.com/lyuwenyu/RT-DETR/blob/main/LICENSE',
        'summary' => 'Código original, implementações (transformers e effdet) e pesos dos modelos base do catálogo declarados Apache-2.0: permite uso comercial, mantendo os avisos. Os pesos foram treinados em COCO, cujas imagens têm condições próprias.']],
    'h2detr' => ['pkg' => 'pkh2detr', 'label' => 'H2-DETR', 'resume' => true, 'license' => ['spdx' => 'LicenseRef-H2-DETR-NonCommercial', 'commercial' => false, 'url' => 'https://github.com/Intellindust-AI-Lab/H2-DETR/blob/decdc730f7b0a711d5f36fcd1bb0b4713b73b694/LICENSE.md',
        'summary' => 'SÓ USO NÃO COMERCIAL: investigação, ensino e avaliação. O código, os pesos e os modelos treinados a partir deles não podem ser usados em produtos nem em serviços pagos sem uma licença comercial da Intellindust. Quem os redistribuir tem de incluir a licença.']],
];

function ai_tr_schema(PDO $pdo): void {
    $lite = ai_ds_sqlite($pdo);
    $id = $lite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $dt = $lite ? 'TEXT' : 'DATETIME'; $big = $lite ? 'TEXT' : 'MEDIUMTEXT';
    $o = $lite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $ix = fn(string $s) => $lite ? '' : ", $s";
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_tr_runs (id $id, uuid CHAR(36) NOT NULL UNIQUE, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, name VARCHAR(120) NOT NULL, framework VARCHAR(16) NOT NULL,
        config_json $big NOT NULL, request_sha CHAR(64) NOT NULL, model_id VARCHAR(64) NOT NULL, model_version VARCHAR(32) NULL, status VARCHAR(12) NOT NULL, job_uuid CHAR(36) NULL, run_key VARCHAR(40) NULL, summary_json $big NULL,
        error VARCHAR(500) NULL, created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL, ended_at $dt NULL" . $ix('INDEX idx_ds (dataset_id, id), INDEX idx_st (status), INDEX idx_model (model_id)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_tr_jobs (id $id, train_id INT NOT NULL, kind VARCHAR(8) NOT NULL, attempt INT NOT NULL, job_uuid CHAR(36) NOT NULL UNIQUE, status VARCHAR(12) NOT NULL, resumed_from VARCHAR(500) NULL,
        result_json $big NULL, error VARCHAR(500) NULL, created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL" . $ix('INDEX idx_train (train_id, kind)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_tr_metrics (train_id INT NOT NULL, epoch INT NOT NULL, data_json " . ($lite ? 'TEXT' : 'VARCHAR(2000)') . " NOT NULL, PRIMARY KEY (train_id, epoch))$o");
}

// ───────────────────────── regras puras ─────────────────────────
function ai_tr_package(string $fw): array {   // package.json do pacote no disco do PK: os hiperparâmetros têm uma só definição
    static $c = [];
    return $c[$fw] ??= (json_decode((string)@file_get_contents(__DIR__ . '/../assets/aiimage/packages/' . AI_TR_FW[$fw]['pkg'] . '/package.json'), true) ?: []);
}
function ai_tr_params(array $schema, $given): array {
    if (!is_array($given)) $given = [];
    if ($x = array_diff(array_keys($given), array_keys($schema))) ai_pj_fail(422, 'Hiperparâmetro desconhecido: ' . mb_substr(implode(', ', $x), 0, 100));
    $o = [];
    foreach ($schema as $k => $d) {
        $v = $given[$k] ?? null;
        if ($v === null || $v === '') { $o[$k] = $d['default']; continue; }
        switch ($d['type']) {
        case 'bool': if (!is_bool($v)) ai_pj_fail(422, "$k: sim ou não"); break;
        case 'enum': if (!in_array($v, $d['values'], true)) ai_pj_fail(422, "$k: um de " . implode(', ', $d['values'])); break;
        default:
            if ((!is_int($v) && !is_float($v)) || !is_finite((float)$v) || ($d['type'] === 'int' && floor((float)$v) != $v)) ai_pj_fail(422, "$k: número" . ($d['type'] === 'int' ? ' inteiro' : ''));
            if ((isset($d['min']) && $v < $d['min']) || (isset($d['max']) && $v > $d['max'])) ai_pj_fail(422, "$k: entre {$d['min']} e {$d['max']}");
            $v = $d['type'] === 'int' ? (int)$v : (float)$v;
        }
        $o[$k] = $v;
    }
    if (isset($o['imgsz']) && $o['imgsz'] % 32) ai_pj_fail(422, 'imgsz: múltiplo de 32');
    return $o;
}
function ai_tr_slug(string $s): string {
    $s = strtr(mb_strtolower($s), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);
    return trim(substr(trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-'), 0, 50), '-') ?: 'modelo';
}
// Métricas de uma época → só números conhecidos
function ai_tr_epoch($r): ?array {
    if (!is_array($r) || !is_int($r['epoch'] ?? null) || $r['epoch'] < 1 || $r['epoch'] > 100000) return null;
    $o = [];
    foreach (['train_loss', 'val_loss', 'map50', 'map', 'precision', 'recall', 'lr', 'seconds'] as $k) if (is_int($r[$k] ?? null) || is_float($r[$k] ?? null)) $o[$k] = round((float)$r[$k], 8);
    if (is_array($r['parts'] ?? null)) foreach (array_slice($r['parts'], 0, 12, true) as $k => $v) if (is_string($k) && preg_match('~^[\w./()-]{1,40}$~', $k) && (is_int($v) || is_float($v))) $o['parts'][$k] = round((float)$v, 6);
    return $o ? ['epoch' => $r['epoch']] + $o : null;
}
function ai_tr_eval_clean($m, array $classes, string $sha): ?array {
    if (!is_array($m) || ($m['format'] ?? '') !== AI_TR_EVAL || ($m['truth_sha'] ?? '') !== $sha || !is_array($m['total'] ?? null) || !is_array($m['classes'] ?? null)) return null;
    $row = function ($r) { $o = []; foreach (['ap50', 'ap', 'precision', 'recall', 'f1'] as $k) $o[$k] = is_numeric($r[$k] ?? null) ? max(0.0, min(1.0, (float)$r[$k])) : null; foreach (['images', 'gt', 'tp', 'fp', 'fn'] as $k) $o[$k] = max(0, (int)($r[$k] ?? 0)); return $o; };
    $names = array_column($classes, 'name', 'id'); $cl = [];
    foreach ($m['classes'] as $id => $r) if (isset($names[$id]) && is_array($r)) $cl[] = ['id' => (int)$id, 'name' => $names[$id]] + $row($r);
    return ['images' => (int)($m['images'] ?? 0), 'conf' => max(0.0, min(1.0, (float)($m['conf'] ?? 0))), 'conf_from' => ($m['conf_from'] ?? '') === 'given' ? 'given' : 'best_f1', 'ms_per_image' => is_numeric($m['ms_per_image'] ?? null) ? round((float)$m['ms_per_image'], 1) : null, 'peak_vram_mb' => is_int($m['peak_vram_mb'] ?? null) && $m['peak_vram_mb'] > 0 ? $m['peak_vram_mb'] : null,
            'total' => $row($m['total']), 'classes' => $cl];
}

// ───────────────────────── dados ─────────────────────────
// Imagens por conjunto. Teste em QUALQUER versão do dataset ganha: não entra em treino nem em validação (contam-se em `excluded`).
function ai_tr_splits(PDO $pdo, int $did, int $vid): array {
    $st = $pdo->prepare("SELECT DISTINCT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id JOIN aiimg_ds_versions v ON v.id=m.version_id WHERE v.dataset_id=? AND m.split='test'");
    $st->execute([$did]);
    $any = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    $st = $pdo->prepare("SELECT i.sha256, i.size, m.split FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND m.split IN ('train','val','test') ORDER BY i.sha256");
    $st->execute([$vid]);
    $R = ['test' => [], 'val' => [], 'train' => []]; $x = [];
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        if ($r['split'] !== 'test' && isset($any[$r['sha256']])) $x[$r['sha256']] = 1;
        else $R[$r['split']][$r['sha256']] = (int)$r['size'];
    }
    // o mesmo ficheiro em dois conjuntos (colecções diferentes): fica só no mais protegido
    $x += array_intersect_key($R['train'], $R['test'] + $R['val']) + array_intersect_key($R['val'], $R['test']);
    $R['val'] = array_diff_key($R['val'], $R['test']);
    $R['train'] = array_diff_key($R['train'], $R['test'], $R['val']);
    return $R + ['excluded' => count($x)];
}
// Imagens com verdade verificada: $all = só as que têm TODAS as classes verificadas (treino); senão, as que têm alguma (avaliação).
function ai_tr_rows(PDO $pdo, int $did, array $shas, array $classes, array $sel, bool $assume, bool $all, bool $light = false): Generator {
    foreach (array_chunk($shas, 1000) as $ch) {
        $ch = array_map('strval', $ch);
        [$A] = ai_al_annotations($pdo, $did, $ch, $classes, $light);
        foreach ($ch as $sha) {
            if (!($x = $A[$sha] ?? null)) continue;
            $known = in_array($x['cov']['status'] ?? null, ['partial', 'complete', 'empty'], true) ? $x['cov']['known'] : ($assume && $x['n'] > 0 && !$x['cov'] ? $sel : []);
            if (in_array(null, $x['nobox'], true)) $known = [];   // máscara semântica: diz o que há, mas não separa objectos
            $known = array_values(array_intersect($sel, array_map('intval', $known), array_diff($sel, $x['nobox'])));
            if (!$known || ($all && count($known) < count($sel))) continue;
            yield ['sha256' => $sha, 'known' => $known, 'anns' => array_values(array_map(fn($a) => ['class' => $a['class'], 'box' => $a['box']], array_filter($x['anns'], fn($a) => in_array($a['class'], $known, true))))];
        }
    }
}
function ai_tr_servers(PDO $pdo, int $uid, bool $adm): array {   // os que a pessoa pode usar no Job Manager
    $o = [];
    foreach ($pdo->query("SELECT * FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $s) {
        if (!$adm && (int)$s['owner_id'] !== $uid) continue;
        $pl = array_column((json_decode((string)$s['runtime_json'], true) ?: [])['plugins'] ?? [], null, 'id');
        $g = json_decode((string)($s['metrics_json'] ?? ''), true)['gpus'] ?? null;
        $fw = [];
        foreach (AI_TR_FW as $k => $f) $fw[$k] = !isset($pl[$f['pkg'] . '.train']) ? 'sem o pacote ' . $f['pkg'] : (!empty($pl[$f['pkg'] . '.train']['unavailable']) ? mb_substr((string)$pl[$f['pkg'] . '.train']['unavailable'], 0, 200) : null);
        $o[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'missing' => $fw, 'vram_mb' => is_array($g) && $g ? max(array_map(fn($x) => (int)($x['mem_total'] ?? 0), $g)) : null];
    }
    return $o;
}
function ai_tr_bases(PDO $pdo, string $fw): array {   // modelos aprovados do Model Registry que esta implementação sabe continuar
    $o = [];
    foreach ($pdo->query("SELECT * FROM aiimg_mr_versions WHERE status='approved' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $m = json_decode($v['manifest'], true) ?: [];
        if (($m['entry']['package'] ?? '') !== AI_TR_FW[$fw]['pkg']) continue;
        $o[] = ['id' => $v['model_id'], 'version' => $v['version'], 'name' => $m['name'] ?? $v['model_id'], 'license' => $m['license'] ?? null, 'trained' => ($m['source']['kind'] ?? '') === 'trained', 'vram_mb' => (int)($m['requirements']['vram_mb'] ?? 0),
              'imgsz' => $m['params']['properties']['imgsz']['default'] ?? null];
    }
    return $o;
}
function ai_tr_json(array $deps, string $key): ?array {
    $b = !empty($deps['store']['get']) ? ($deps['store']['get'])(AI_TR_BUCKET, $key) : null;
    $d = is_string($b) ? json_decode($b, true) : null;
    return is_array($d) ? $d : null;
}
function ai_tr_set(PDO $pdo, int $id, array $from, string $to, array $f = [], string $table = 'aiimg_tr_runs'): bool { return ai_al_move($pdo, $table, $id, $from, $to, $f); }
function ai_tr_info(array $deps, ?string $job): array { return $job && !empty($deps['job_info']) ? (($deps['job_info'])([$job])[$job] ?? []) : []; }

// ───────────────────────── tarefas ─────────────────────────
function ai_tr_job(PDO $pdo, array $r, string $kind, int $uid, ?string $from = null): string {
    $n = (int)ai_pj_row($pdo, 'SELECT COUNT(*) AS n FROM aiimg_tr_jobs WHERE train_id=? AND kind=?', [$r['id'], $kind])['n'] + 1;
    $u = ai_io_uuid(); $now = ai_pj_now();
    $pdo->prepare("INSERT INTO aiimg_tr_jobs (train_id, kind, attempt, job_uuid, status, resumed_from, created_by, created_at, updated_at) VALUES (?,?,?,?,'running',?,?,?,?)")->execute([$r['id'], $kind, $n, $u, $from, $uid, $now, $now]);
    return $u;
}
function ai_tr_job_drop(PDO $pdo, string $u, Throwable $e): void { $pdo->prepare("UPDATE aiimg_tr_jobs SET status='failed', error=?, updated_at=? WHERE job_uuid=?")->execute([ai_al_err($e), ai_pj_now(), $u]); }
function ai_tr_launch(PDO $pdo, array $r, array $deps, int $uid, ?string $ckpt = null): string {
    $c = json_decode($r['config_json'], true); $p = "training/{$r['uuid']}";
    $in = [['kind' => 's3', 'ref' => AI_TR_BUCKET . "/$p/request/", 'name' => 'pedido'], ['kind' => 's3', 'ref' => "ai-datasets/$p/train-val.jsonl", 'name' => 'imagens']];
    foreach ($c['base']['weights'] as $w) $in[] = ['kind' => 's3', 'ref' => $w['ref'], 'name' => 'base'];
    if (!empty($c['distill'])) $in[] = ['kind' => 's3', 'ref' => "ai-models/models/{$c['distill']['teacher']['id']}/{$c['distill']['teacher']['version']}/", 'name' => 'professor'];
    if ($ckpt !== null) $in[] = ['kind' => 's3', 'ref' => AI_TR_BUCKET . "/$ckpt/", 'name' => 'checkpoint'];
    $u = ai_tr_job($pdo, $r, 'train', $uid, $ckpt);
    try {
        ($deps['job'])(['uuid' => $u, 'type' => AI_TR_FW[$r['framework']]['pkg'] . '.train', 'name' => mb_substr('Treino: ' . $r['name'], 0, 80), 'params' => (object)$c['params'], 'inputs' => $in,
            'outputs' => [['kind' => 's3', 'ref' => AI_TR_BUCKET . "/$p/{run_id}/out/", 'name' => 'resultado']], 'server_id' => $c['server_id'], 'category' => 'training', 'timeout' => AI_TR_TIMEOUT,
            'requirements' => ['gpus' => 1] + ($c['vram_mb'] ? ['vram_mb' => $c['vram_mb']] : []), 'auto_recover' => true]);   // interrompido (servidor reiniciado): o Job Manager retoma-o no mesmo servidor
    } catch (Throwable $e) { ai_tr_job_drop($pdo, $u, $e); throw $e; }
    return $u;
}
function ai_tr_launch_eval(PDO $pdo, array $r, string $split, float $conf, array $deps, int $uid): string {
    $c = json_decode($r['config_json'], true); $p = "training/{$r['uuid']}";
    $u = ai_tr_job($pdo, $r, $split, $uid);
    try {
        ($deps['job'])(['uuid' => $u, 'type' => AI_TR_FW[$r['framework']]['pkg'] . '.evaluate', 'name' => mb_substr(($split === 'test' ? 'Teste: ' : 'Validação: ') . $r['name'], 0, 80), 'params' => (object)['conf' => $conf],
            'inputs' => [['kind' => 's3', 'ref' => AI_TR_BUCKET . "/$p/eval-$split/request/", 'name' => 'pedido'], ['kind' => 's3', 'ref' => "ai-datasets/$p/$split.jsonl", 'name' => 'imagens'],
                         ['kind' => 's3', 'ref' => "ai-models/models/{$r['model_id']}/{$r['model_version']}/", 'name' => 'modelo']],   // o que ficou registado
            'outputs' => [['kind' => 's3', 'ref' => AI_TR_BUCKET . "/$p/eval-$split/{run_id}/", 'name' => 'métricas']], 'server_id' => $c['server_id'], 'category' => 'batch', 'timeout' => 86400, 'requirements' => ['gpus' => 1]]);
    } catch (Throwable $e) { ai_tr_job_drop($pdo, $u, $e); throw $e; }
    return $u;
}
// Checkpoints completos no MinIO (o meta.json é o último ficheiro a ser enviado), do mais recente para o mais antigo
// Só contam os escritos em nome de quem lançou o treino: um .pt é pickle, e quem o plantasse correria código no servidor de outra pessoa.
function ai_tr_checkpoints(PDO $pdo, string $uuid): array {
    $own = (int)(ai_pj_row($pdo, 'SELECT created_by FROM aiimg_tr_runs WHERE uuid=?', [$uuid])['created_by'] ?? 0);
    $st = $pdo->prepare("SELECT okey, created_by FROM aiimg_store_objects WHERE bucket=? AND okey LIKE ?");
    $st->execute([AI_TR_BUCKET, "training/$uuid/%/checkpoints/%"]);
    $o = $bad = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!preg_match('~^(training/[0-9a-f-]{36}/(\w+)/checkpoints/e(\d+))/(.+)$~D', $r['okey'], $m)) continue;
        if ((int)$r['created_by'] !== $own) $bad[$m[1]] = 1;
        if ($m[4] === 'meta.json') $o[$m[1]] = ['key' => $m[1], 'run' => $m[2], 'epoch' => (int)$m[3]];
    }
    $o = array_values(array_diff_key($o, $bad));
    usort($o, fn($a, $b) => $b['epoch'] <=> $a['epoch'] ?: strcmp($b['key'], $a['key']));
    return $o;
}
function ai_tr_metrics_put(PDO $pdo, int $id, iterable $rows): void {
    $st = $pdo->prepare('REPLACE INTO aiimg_tr_metrics (train_id, epoch, data_json) VALUES (?,?,?)');
    foreach ($rows as $r) if ($r = ai_tr_epoch($r)) $st->execute([$id, $r['epoch'], ai_ds_json($r)]);
}
function ai_tr_metrics_file(PDO $pdo, array $r, string $key, array $deps): void {
    $b = !empty($deps['store']['get']) ? ($deps['store']['get'])(AI_TR_BUCKET, $key) : null;
    if (is_string($b)) ai_tr_metrics_put($pdo, (int)$r['id'], array_map(fn($l) => json_decode($l, true), array_slice(explode("\n", $b), 0, 100001)));
}

// ───────────────────────── registo do modelo ─────────────────────────
// Copia os ficheiros do modelo (com o SHA-256 que o servidor calculou) para ai-models e cria um rascunho no Model Registry. Idempotente: a versão fica escolhida antes de copiar.
function ai_tr_register(PDO $pdo, array &$r, array $res, array $deps, array $names): void {
    if (empty($deps['store']['copy'])) ai_pj_fail(409, 'Armazenamento (MinIO) indisponível');
    $c = json_decode($r['config_json'], true); $mid = $r['model_id'];
    if (!$r['model_version']) {
        for ($n = 0; $n < 200; $n++) {
            if (ai_mr_version($pdo, $mid, "1.$n")) continue;
            if (ai_pj_row($pdo, 'SELECT id FROM aiimg_tr_runs WHERE model_id=? AND model_version=?', [$mid, "1.$n"])) continue;
            $h = ($deps['store']['head'])('ai-models', "models/$mid/1.$n/" . $res['files'][0]['name']);
            if (!is_array($h)) ai_pj_fail(502, 'Não foi possível consultar o MinIO');
            if ($h['size'] < 0) break;
        }
        $r['model_version'] = "1.$n";
        $pdo->prepare('UPDATE aiimg_tr_runs SET model_version=? WHERE id=?')->execute([$r['model_version'], $r['id']]);
    }
    $ver = $r['model_version']; $w = [];
    foreach ($res['files'] as $f) {
        $dst = "models/$mid/$ver/{$f['name']}";
        if ($e = ($deps['store']['copy'])(AI_TR_BUCKET, "training/{$r['uuid']}/{$r['run_key']}/out/model/{$f['name']}", 'ai-models', $dst, $f['sha256'], $f['size'])) ai_pj_fail(502, "Copiar {$f['name']} para ai-models: $e");
        $w[] = $f + ['ref' => "ai-models/$dst"];
    }
    $b = ai_mr_version($pdo, $c['base']['id'], $c['base']['version']);
    if (!$b) ai_pj_fail(409, 'O modelo base já não está no Model Registry');
    $m = json_decode($b['manifest'], true);
    $best = $res['best'];
    $pc = fn($v) => $v === null ? '—' : number_format(100 * $v, 1, ',', '') . ' %';
    $m = ['id' => $mid, 'version' => $ver, 'name' => $r['name'], 'weights' => $w, 'source' => ['kind' => 'trained', 'url' => '', 'ref' => 'pk-training:' . $r['uuid'], 'citation' => $m['source']['citation'] ?? ''],
          'description' => mb_substr("Treinado no PK a partir de {$c['base']['id']} {$c['base']['version']} com «{$c['dataset']['name']}» v{$c['dataset']['number']}: melhor época {$res['best_epoch']} de {$res['epochs']}, mAP50 {$pc($best['map50'] ?? null)} e mAP50-95 {$pc($best['map'] ?? null)} na validação durante o treino. Classes: "
              . implode(', ', array_column($c['classes'], 'name')) . '.' . (!empty($c['sources']['pseudo']) ? " {$c['sources']['pseudo']} das {$c['images']['train']} imagens de treino têm pseudo-labels (anotações de modelos, por confirmar)." : '')
              . (!empty($c['distill']) ? " Knowledge distillation ({$c['distill']['method']}) com o professor {$c['distill']['teacher']['id']} {$c['distill']['teacher']['version']}." : ''), 0, 1000)] + $m;
    // o modelo herda a licença do que o produziu: nunca menos restritiva do que a da implementação
    if ($r['framework'] === 'yolo') $m['license'] = ['spdx' => 'AGPL-3.0', 'url' => AI_TR_FW['yolo']['license']['url'], 'commercial' => $m['license']['commercial'] ?? null];
    if ($r['framework'] === 'h2detr') $m['license'] = array_intersect_key(AI_TR_FW['h2detr']['license'], ['spdx' => 1, 'url' => 1, 'commercial' => 1]);
    if (isset($m['params']['properties']['imgsz']['default'], $c['params']['imgsz'])) $m['params']['properties']['imgsz']['default'] = $c['params']['imgsz'];   // corre no tamanho em que aprendeu
    $old = ai_mr_version($pdo, $mid, $ver);
    if (!$old || $old['status'] === 'draft') ai_mr_api($pdo, 'mr_save', 'POST', (int)$r['created_by'], true, ['manifest' => $m], [], $names);   // acto do PK: quem treina não precisa de ser administrador; aprovar, sim
}

// ───────────────────────── avanço (página aberta ou contacto de um agente) ─────────────────────────
function ai_tr_result(array $r, array $deps): array {   // result.json do servidor, validado
    $x = ai_tr_json($deps, "training/{$r['uuid']}/{$r['run_key']}/out/result.json");
    if (!$x || ($x['format'] ?? '') !== 'pktrain-result/1' || ($x['request_sha'] ?? '') !== $r['request_sha']) ai_pj_fail(502, 'A tarefa terminou sem um resultado válido');
    $f = [];
    foreach (array_slice(is_array($x['files'] ?? null) ? $x['files'] : [], 0, 40) as $w)
        if (is_array($w) && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}$/D', (string)($w['name'] ?? '')) && preg_match('/^[0-9a-f]{64}$/D', (string)($w['sha256'] ?? '')) && is_int($w['size'] ?? null) && $w['size'] > 0) $f[] = ['name' => $w['name'], 'sha256' => $w['sha256'], 'size' => $w['size']];
    if (!$f || count($f) !== count($x['files'])) ai_pj_fail(502, 'O resultado não traz um modelo válido');
    $env = [];
    foreach (is_array($x['environment'] ?? null) ? $x['environment'] : [] as $k => $v) if (is_scalar($v) && count($env) < 30) $env[mb_substr((string)$k, 0, 40)] = is_string($v) ? mb_substr($v, 0, 200) : $v;
    $int = fn($k) => is_int($x[$k] ?? null) ? max(0, $x[$k]) : null;
    return ['files' => $f, 'best' => array_diff_key(ai_tr_epoch(['epoch' => 1] + (is_array($x['best'] ?? null) ? $x['best'] : [])) ?? [], ['epoch' => 1, 'parts' => 1]), 'best_epoch' => $int('best_epoch'), 'epochs' => $int('epochs'), 'resumed_from' => $int('resumed_from'),
            'stopped_early' => !empty($x['stopped_early']), 'seconds' => $int('seconds'), 'peak_vram_mb' => $int('peak_vram_mb'), 'package' => ['name' => mb_substr((string)($x['package']['name'] ?? ''), 0, 40), 'version' => mb_substr((string)($x['package']['version'] ?? ''), 0, 20)], 'environment' => $env];
}
function ai_tr_sync(PDO $pdo, array $base, callable $depsFor, callable $isAdm, array $names, ?int $only = null, int $max = 3): int {
    $old = date('Y-m-d H:i:s', time() - 60 * AI_TR_STALE_MIN); $n = 0;
    $q = $only !== null ? 'id=' . $only : "status IN ('training','registering','evaluating')";
    $pdo->prepare("UPDATE aiimg_tr_runs SET status='failed', error='O lançamento foi interrompido: tenta de novo' WHERE status='launching' AND updated_at<?")->execute([$old]);
    foreach ($pdo->query("SELECT * FROM aiimg_tr_runs WHERE $q ORDER BY id LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($n >= $max) break;
        $id = (int)$r['id']; $u = (int)$r['created_by'];
        $fail = fn(string $m, array $from, string $to = 'failed') => ai_tr_set($pdo, $id, $from, $to, ['error' => mb_substr($m, 0, 500), 'ended_at' => ai_pj_now()]);
        try {
            if (in_array($r['status'], ['training', 'failed', 'cancelled'], true)) {
                $i = ai_tr_info($base, $r['job_uuid']); $js = $i['status'] ?? null; $done = ai_emb_done($js);
                if ($r['status'] !== 'training') {   // repetida ou recuperada à mão em Jobs: volta a acompanhar-se
                    if ($done !== null || !ai_pj_row($pdo, "SELECT id FROM aiimg_tr_jobs WHERE job_uuid=? AND status<>'completed'", [$r['job_uuid']])) continue;
                    ai_tr_set($pdo, $id, [$r['status']], 'training', ['error' => null, 'ended_at' => null]);
                    $pdo->prepare("UPDATE aiimg_tr_jobs SET status='running', error=NULL, updated_at=? WHERE job_uuid=?")->execute([ai_pj_now(), $r['job_uuid']]);
                    continue;
                }
                $pm = $i['progress']['metrics'] ?? null;
                if (is_array($pm) && isset($pm['epoch']) && !ai_pj_row($pdo, 'SELECT epoch FROM aiimg_tr_metrics WHERE train_id=? AND epoch=?', [$id, (int)$pm['epoch']])) ai_tr_metrics_put($pdo, $id, [['epoch' => (int)$pm['epoch']] + $pm]);
                if ($done === null) continue;
                $n++;
                $pdo->prepare("UPDATE aiimg_tr_jobs SET status=?, error=?, updated_at=? WHERE job_uuid=?")->execute([$done ? 'completed' : ($js === 'cancelled' ? 'cancelled' : 'failed'), $done ? null : mb_substr((string)($i['error'] ?? ''), 0, 500), ai_pj_now(), $r['job_uuid']]);
                if (!$done) {
                    if ($ck = ai_tr_checkpoints($pdo, $r['uuid'])) ai_tr_metrics_file($pdo, $r, $ck[0]['key'] . '/metrics.jsonl', $depsFor($u));
                    $js === 'cancelled' ? $fail('Treino cancelado', ['training'], 'cancelled') : $fail('O treino não terminou: ' . (($i['error'] ?? '') ?: 'vê o registo em Jobs'), ['training']);
                    continue;
                }
                if (!preg_match('/^\w{1,40}$/D', (string)($i['run_id'] ?? ''))) { $fail('Não se sabe que execução produziu o resultado', ['training']); continue; }
                if (!ai_tr_set($pdo, $id, ['training'], 'registering', ['run_key' => $i['run_id']])) continue;
                $r['status'] = 'registering'; $r['run_key'] = $i['run_id'];
            } elseif ($r['status'] === 'registering') {
                if ($r['updated_at'] > $old) continue;
                $st = $pdo->prepare("UPDATE aiimg_tr_runs SET updated_at=? WHERE id=? AND status='registering' AND updated_at=?");   // interrompido a meio: só um pedido o retoma
                $st->execute([ai_pj_now(), $id, $r['updated_at']]);
                if ($st->rowCount() !== 1) continue;
                $n++;
            }
            if ($r['status'] === 'registering') {
                $deps = $depsFor($u); $c = json_decode($r['config_json'], true);
                $res = ai_tr_result($r, $deps);
                ai_tr_metrics_file($pdo, $r, "training/{$r['uuid']}/{$r['run_key']}/out/metrics.jsonl", $deps);
                ai_tr_register($pdo, $r, $res, $deps, $names);
                $pdo->prepare('UPDATE aiimg_tr_runs SET summary_json=? WHERE id=?')->execute([ai_ds_json($res), $id]);
                ai_pj_audit($pdo, $u, (int)$r['project_id'], 'training.registered', "model:{$r['model_id']}", ['training' => $r['uuid'], 'version' => $r['model_version']]);
                ai_tr_set($pdo, $id, ['registering'], 'evaluating');
                ai_tr_launch_eval($pdo, $r, 'val', 0.0, $deps, $u);
                continue;
            }
            // avaliações
            if ($r['status'] === 'evaluating' || $only !== null) ai_tr_sync_evals($pdo, $r, $base, $depsFor, $n);
        } catch (Throwable $e) {
            if (!($e instanceof AiPjError)) error_log('aiimage training: ' . $e->getMessage());
            // o modelo já registado não se perde por uma avaliação não arrancar
            $r['status'] === 'registering' && ai_pj_row($pdo, "SELECT id FROM aiimg_tr_runs WHERE id=? AND status='evaluating'", [$id])
                ? ai_tr_set($pdo, $id, ['evaluating'], 'done', ['error' => 'A avaliação não arrancou: ' . ai_al_err($e), 'ended_at' => ai_pj_now()]) : $fail(ai_al_err($e), AI_TR_OPEN);
        }
    }
    return $n;
}
function ai_tr_sync_evals(PDO $pdo, array $r, array $base, callable $depsFor, int &$n): void {
    $id = (int)$r['id']; $c = json_decode($r['config_json'], true);
    $st = $pdo->prepare("SELECT * FROM aiimg_tr_jobs WHERE train_id=? AND kind<>'train' AND status='running' ORDER BY id"); $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
        $i = ai_tr_info($base, $j['job_uuid']); $done = ai_emb_done($i['status'] ?? null);
        if ($done === null) continue;
        $n++; $m = null; $err = null;
        if ($done) {
            $m = preg_match('/^\w{1,40}$/D', (string)($i['run_id'] ?? '')) ? ai_tr_eval_clean(ai_tr_json($depsFor((int)$r['created_by']), "training/{$r['uuid']}/eval-{$j['kind']}/{$i['run_id']}/metrics.json"), $c['classes'], $c['truth'][$j['kind']]['sha256']) : null;
            if (!$m) $err = 'A avaliação terminou sem métricas válidas';
        } else $err = ($i['error'] ?? '') ?: 'A avaliação não terminou: vê o registo em Jobs';
        ai_tr_set($pdo, (int)$j['id'], ['running'], $m ? 'completed' : (($i['status'] ?? '') === 'cancelled' ? 'cancelled' : 'failed'), ['result_json' => $m ? ai_ds_json($m) : null, 'error' => $err !== null ? mb_substr($err, 0, 500) : null], 'aiimg_tr_jobs');
        // o limiar vem da validação; só depois se mede no teste
        if ($m && $j['kind'] === 'val' && !empty($c['truth']['test']) && !empty($c['eval_test']) && !ai_pj_row($pdo, "SELECT id FROM aiimg_tr_jobs WHERE train_id=? AND kind='test'", [$id]))
            ai_tr_launch_eval($pdo, $r, 'test', (float)$m['conf'], $depsFor((int)$r['created_by']), (int)$r['created_by']);
    }
    if (!ai_pj_row($pdo, "SELECT id FROM aiimg_tr_jobs WHERE train_id=? AND kind<>'train' AND status='running' LIMIT 1", [$id])) ai_tr_set($pdo, $id, ['evaluating'], 'done', ['ended_at' => ai_pj_now()]);
}

// ───────────────────────── leitura ─────────────────────────
function ai_tr_evals(PDO $pdo, int $id): array {   // a última avaliação concluída de cada conjunto
    $o = ['val' => null, 'test' => null];
    $st = $pdo->prepare("SELECT kind, result_json, updated_at FROM aiimg_tr_jobs WHERE train_id=? AND kind<>'train' AND status='completed' ORDER BY id"); $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) $o[$j['kind']] = json_decode($j['result_json'], true) + ['at' => $j['updated_at']];
    return $o;
}
function ai_tr_public(PDO $pdo, array $r, array $names): array {
    $c = json_decode($r['config_json'], true); $s = $r['summary_json'] ? json_decode($r['summary_json'], true) : null;
    $mv = $r['model_version'] ? ai_mr_version($pdo, $r['model_id'], $r['model_version']) : null;
    return ['uuid' => $r['uuid'], 'name' => $r['name'], 'framework' => $r['framework'], 'framework_label' => AI_TR_FW[$r['framework']]['label'] ?? $r['framework'], 'status' => $r['status'], 'error' => $r['error'], 'dataset' => $c['dataset'], 'base' => ['id' => $c['base']['id'], 'version' => $c['base']['version']],
            'model' => ['id' => $r['model_id'], 'version' => $r['model_version'], 'status' => $mv['status'] ?? null], 'epochs' => $c['params']['epochs'], 'images' => $c['images'], 'created_by' => $names[$r['created_by']] ?? null, 'created_at' => $r['created_at'], 'ended_at' => $r['ended_at'],
            'sources' => $c['sources'] ?? null, 'distill' => $c['distill'] ?? null, 'study' => $c['study'] ?? null, 'best' => $s['best'] ?? null, 'evals' => ai_tr_evals($pdo, (int)$r['id'])];
}
function ai_tr_ctx(PDO $pdo, string $uuid, int $uid, bool $isAdmin, string $cap = 'view'): array {
    $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_tr_runs WHERE uuid=?', [$uuid]);
    if (!$r) ai_pj_fail(404, 'Treino não encontrado');
    $S = ai_md_scope($pdo, ['version_id' => (int)$r['version_id']], $uid, $isAdmin);
    ai_md_need($pdo, $S, $cap, $uid, 'training');
    return [$r, $S];
}

function ai_tr_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps, callable $depsFor, callable $isAdm): array {
    if (!in_array($action, AI_TR_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = in_array($action, AI_TR_GET, true) ? $get : $in; $now = ai_pj_now();
    $sync = fn(?int $id) => ai_tr_sync($pdo, $deps, $depsFor, $isAdm, $names, $id);
    $mine = function (array $r) use ($uid, $isAdmin) { if (!$isAdmin && (int)$r['created_by'] !== $uid) ai_pj_fail(403, 'Só quem lançou o treino (ou um administrador) o pode fazer: as tarefas correm nos servidores dessa pessoa'); };
    switch ($action) {
    case 'tr_options': {   // ?version_id
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        ai_md_need($pdo, $S, 'view', $uid, 'training');
        $fw = [];
        foreach (AI_TR_FW as $k => $f) $fw[] = ['id' => $k, 'label' => $f['label'], 'package' => $f['pkg'], 'resume' => $f['resume'], 'license' => $f['license'], 'params' => ai_tr_package($k)['plugins']['train']['params'] ?? [], 'vram_mb' => ai_tr_package($k)['plugins']['train']['resources']['vram_mb'] ?? null, 'bases' => ai_tr_bases($pdo, $k)];
        $o = ['agg' => ai_ex_is_agg($pdo, $S), 'status' => $S['c']['v']['status'], 'caps' => $S['caps'], 'frameworks' => $fw, 'servers' => ai_tr_servers($pdo, $uid, $isAdmin), 'name' => $S['name'], 'model_id' => ai_tr_slug($S['c']['d']['name'])];
        if ($o['agg']) return $o;
        $cls = ai_on_classes(ai_on_doc_of($S['c']['d'])); $all = ai_an_classes($S['c']['d']) ?? []; $obj = ai_on_objects($cls);
        $sel = isset($P['classes']) && $P['classes'] !== '' ? array_values(array_intersect($obj, array_map('intval', explode(',', (string)$P['classes'])))) : null;
        $R = ai_tr_splits($pdo, (int)$S['dataset_id'], (int)$S['id']); $cnt = array_fill_keys($obj, ['train' => 0, 'val' => 0]); $im = ['excluded' => $R['excluded']];
        foreach (['train', 'val'] as $sp) foreach (array_chunk(array_map('strval', array_keys($R[$sp])), 2000) as $ch) { [, $n] = ai_al_annotations($pdo, (int)$S['dataset_id'], $ch, array_intersect_key($all, array_flip($obj)), true); foreach ($n as $i => $v) if (isset($cnt[$i])) $cnt[$i][$sp] += $v; }
        $sel ??= array_values(array_filter($obj, fn($i) => $cnt[$i]['train'] > 0));
        foreach (['train', 'val', 'test'] as $sp) {
            $im[$sp] = ['total' => count($R[$sp])];
            foreach (['verified' => false, 'assumed' => true] as $k => $as) $im[$sp][$k] = $sel ? iterator_count(ai_tr_rows($pdo, (int)$S['dataset_id'], array_keys($R[$sp]), $all, $sel, $as, $sp === 'train', true)) : 0;
        }
        $st = $pdo->prepare("SELECT COUNT(*) AS n FROM aiimg_tr_jobs j JOIN aiimg_tr_runs r ON r.id=j.train_id WHERE r.version_id=? AND j.kind='test' AND j.status='completed'"); $st->execute([$S['id']]);
        return $o + ['images' => $im, 'selected' => $sel, 'classes' => array_map(fn($i) => ['id' => $i, 'name' => $all[$i] ?? "#$i"] + $cnt[$i], $obj), 'test_uses' => (int)$st->fetchColumn()];
    }
    case 'tr_create': {   // {version_id, name?, framework, base{id,version}, params{}, classes[], assume_complete?, server_id?, vram_mb?, model_id?, eval_test?, accept_license}
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin); $did = (int)$S['dataset_id']; $v = $S['c']['v'];
        ai_md_need($pdo, $S, 'run', $uid, 'training.create');
        if (ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'Treina-se com uma versão de dataset (os agregados anotam-se nas versões de origem)');
        if ($v['status'] !== 'published') ai_pj_fail(422, 'Treina-se com uma versão publicada (imutável): publica primeiro esta versão em Datasets');
        $fw = (string)($P['framework'] ?? '');
        if (!isset(AI_TR_FW[$fw])) ai_pj_fail(422, 'framework: ' . implode(' ou ', array_keys(AI_TR_FW)));
        if (($P['accept_license'] ?? null) !== true) ai_pj_fail(422, 'Confirma que leste e aceitas as condições de licença (' . AI_TR_FW[$fw]['license']['spdx'] . ')');
        if (empty($deps['store']['put']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
        $schema = ai_tr_package($fw)['plugins']['train']['params'] ?? null;
        if (!$schema) ai_pj_fail(500, 'Pacote ' . AI_TR_FW[$fw]['pkg'] . ' em falta no PK');
        $par = ai_tr_params($schema, $P['params'] ?? []);
        $b = is_array($P['base'] ?? null) ? ai_mr_version($pdo, (string)($P['base']['id'] ?? ''), (string)($P['base']['version'] ?? '')) : null;
        $bm = $b ? json_decode($b['manifest'], true) : null;
        if (!$b || $b['status'] !== 'approved' || ($bm['entry']['package'] ?? '') !== AI_TR_FW[$fw]['pkg']) ai_pj_fail(422, 'Escolhe um modelo base ' . AI_TR_FW[$fw]['label'] . ' aprovado no Model Registry');
        if (count($bm['weights']) > 15) ai_pj_fail(422, 'O modelo base tem demasiados ficheiros');
        $sid = !empty($P['server_id']) ? (int)$P['server_id'] : null;
        if ($sid) {
            $s = array_column(ai_tr_servers($pdo, $uid, $isAdmin), null, 'id')[$sid] ?? null;
            if (!$s) ai_pj_fail(404, 'Servidor não encontrado entre os teus');
            if ($s['missing'][$fw] !== null) ai_pj_fail(409, "{$s['name']}: {$s['missing'][$fw]}");
        }
        $vram = !empty($P['vram_mb']) ? ai_mr_int($P['vram_mb'], 1024, 1048576) : 0;
        if ($vram === null) ai_pj_fail(422, 'vram_mb: entre 1024 e 1048576');
        $all = ai_an_classes($S['c']['d']) ?? []; $obj = ai_on_objects(ai_on_classes(ai_on_doc_of($S['c']['d'])));
        $sel = is_array($P['classes'] ?? null) ? array_values(array_unique(array_filter($P['classes'], 'is_int'))) : [];
        if (!$sel || array_diff($sel, $obj)) ai_pj_fail(422, 'classes: escolhe pelo menos uma classe de objectos da ontologia');
        sort($sel);
        $name = ai_pj_text($P['name'] ?? '', 120) ?: AI_TR_FW[$fw]['label'] . ' · ' . $S['c']['d']['name'];
        $mid = (string)($P['model_id'] ?? '') ?: ai_tr_slug($S['c']['d']['name']) . "-$fw";
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/D', $mid)) ai_pj_fail(422, 'model_id: minúsculas, números, . _ - (2 a 64)');
        // um nome de modelo pertence a quem o criou: não se acrescentam versões a modelos de outro projecto nem a modelos enviados à mão
        if (ai_pj_row($pdo, 'SELECT model_id FROM aiimg_mr_versions WHERE model_id=?', [$mid]) && !ai_pj_row($pdo, 'SELECT id FROM aiimg_tr_runs WHERE model_id=? AND project_id=?', [$mid, $S['project_id']])) ai_pj_fail(409, "Já existe um modelo «{$mid}» que não foi treinado neste projecto: escolhe outro identificador");
        if (ai_pj_row($pdo, 'SELECT id FROM aiimg_tr_runs WHERE model_id=? AND project_id<>?', [$mid, $S['project_id']])) ai_pj_fail(409, "O identificador «{$mid}» já é usado por outro projecto");
        $R = ai_tr_splits($pdo, $did, (int)$S['id']); $as = !empty($P['assume_complete']);
        if (count($R['train']) + count($R['val']) > AI_TR_IMAGES_MAX) ai_pj_fail(422, 'Demasiadas imagens (máx. ' . AI_TR_IMAGES_MAX . ')');
        $body = ''; $mf = ['train' => '', 'val' => '', 'test' => '']; $cnt = ['train' => 0, 'val' => 0, 'test' => 0]; $box = array_fill_keys($sel, 0); $gt = ['val' => 0, 'test' => 0]; $truth = ['val' => '', 'test' => ''];
        $hs = [];
        $eval = ($P['eval_test'] ?? true) !== false;   // a referência do teste congela-se sempre; isto só decide se se mede no fim
        foreach (['train', 'val', 'test'] as $sp) {
            foreach (ai_tr_rows($pdo, $did, array_keys($R[$sp]), $all, $sel, $as, $sp === 'train') as $x) {
                $cnt[$sp]++;
                $mf[$sp] .= ai_ds_json(['sha256' => $x['sha256'], 'size' => $R[$sp][$x['sha256']]]) . "\n";
                if ($sp === 'train') { $hs[] = $x['sha256']; foreach ($x['anns'] as $a) $box[$a['class']]++; }
                else { $truth[$sp] .= ai_ds_json($x) . "\n"; $gt[$sp] += count($x['anns']); }
                // durante o treino a validação só serve para escolher a época: usa as imagens com todas as classes verificadas, se as houver
                if ($sp !== 'test' && ($sp === 'train' || count($x['known']) === count($sel))) $body .= ai_ds_json(['sha256' => $x['sha256'], 'split' => $sp, 'anns' => $x['anns']]) . "\n";
            }
        }
        $ext = is_array($deps['tr_ext'] ?? null) ? $deps['tr_ext'] : null; $src = null;
        if ($ext) {
            $src = ['human' => $cnt['train'], 'pseudo' => 0, 'human_boxes' => array_sum($box), 'pseudo_boxes' => 0]; $seen = array_flip($hs);
            foreach (!empty($ext['rows']) ? ($ext['rows'])($sel, $as) : [] as $x) {   // [{sha256, anns: [{class, box, source, conf?}]}]
                if (!isset($R['train'][$x['sha256']]) || isset($seen[$x['sha256']]) || !$x['anns']) continue;
                $seen[$x['sha256']] = 1; $cnt['train']++; $src['pseudo']++;
                foreach ($x['anns'] as $a) { $box[$a['class']]++; $src[$a['source'] === 'human' ? 'human_boxes' : 'pseudo_boxes']++; }
                $mf['train'] .= ai_ds_json(['sha256' => $x['sha256'], 'size' => $R['train'][$x['sha256']]]) . "\n";
                $body .= ai_ds_json(['sha256' => $x['sha256'], 'split' => 'train', 'source' => 'pseudo', 'anns' => $x['anns']]) . "\n";
            }
        }
        if (!$cnt['train']) ai_pj_fail(422, 'Nenhuma imagem de treino tem todas as classes escolhidas verificadas. Marca a cobertura no Annotation Studio, ou declara que as imagens anotadas estão completas');
        if ($z = array_keys(array_filter($box, fn($n) => !$n))) ai_pj_fail(422, 'Sem objectos validados no treino para: ' . implode(', ', array_map(fn($i) => $all[$i] ?? "#$i", $z)) . '. Retira essas classes ou anota-as');
        if (!$gt['val'] || !str_contains($body, '"split":"val"')) ai_pj_fail(422, 'A validação precisa de imagens com objectos e com todas as classes escolhidas verificadas: é por ela que se escolhe a melhor época');
        if ($eval && $R['test'] && !$gt['test']) ai_pj_fail(422, 'As imagens de teste não têm objectos verificados destas classes: verifica-as ou desliga a avaliação no teste');
        $u = ai_io_uuid(); $p = "training/$u"; $classes = [];
        foreach ($sel as $k => $i) $classes[] = ['index' => $k, 'id' => $i, 'name' => $all[$i] ?? "#$i"];
        $base = ['id' => $b['model_id'], 'version' => $b['version'], 'license' => $bm['license'], 'weights' => array_map(fn($w) => array_intersect_key($w, ['name' => 1, 'sha256' => 1, 'size' => 1, 'ref' => 1]), $bm['weights'])];
        $ds = ['id' => $did, 'version_id' => (int)$S['id'], 'number' => (int)$v['number'], 'name' => $S['c']['d']['name'], 'manifest_sha256' => $v['manifest_sha256']];
        $kd = $ext && !empty($ext['distill']) ? ($ext['distill'])($fw, $base, $classes) : null;   // verificado contra as classes e a implementação deste treino
        $spec = ai_ds_json(['format' => $kd ? AI_TR_FORMAT_KD : AI_TR_FORMAT, 'run' => $u, 'framework' => $fw, 'dataset' => $ds, 'classes' => $classes, 'base' => $base, 'params' => $par, 'images' => ['train' => $cnt['train'], 'val' => $cnt['val']],
            'items_sha256' => hash('sha256', $body), 'checkpoints' => "$p/{run_id}/checkpoints", 'license' => AI_TR_FW[$fw]['license']['spdx']] + ($kd ? ['distill' => $kd] : []) + ($src ? ['sources' => $src] : []));
        ai_emb_put($deps, AI_TR_BUCKET, "$p/request/spec.json", $spec, 'application/json');
        ai_emb_put($deps, AI_TR_BUCKET, "$p/request/items.jsonl", $body, 'application/x-ndjson');
        ai_emb_put($deps, 'ai-datasets', "$p/train-val.jsonl", $mf['train'] . $mf['val'], 'application/x-ndjson');
        $tr = [];
        foreach (['val', 'test'] as $sp) if ($gt[$sp]) {   // a referência fica congelada agora: anotações que mudem depois não alteram a medida
            $tr[$sp] = ['sha256' => hash('sha256', $truth[$sp]), 'images' => $cnt[$sp], 'objects' => $gt[$sp]];
            ai_emb_put($deps, AI_TR_BUCKET, "$p/eval-$sp/request/spec.json", ai_ds_json(['format' => AI_TR_EVAL, 'run' => $u, 'framework' => $fw, 'split' => $sp, 'classes' => $classes, 'imgsz' => $par['imgsz'], 'truth_sha' => $tr[$sp]['sha256']]), 'application/json');
            ai_emb_put($deps, AI_TR_BUCKET, "$p/eval-$sp/request/truth.jsonl", $truth[$sp], 'application/x-ndjson');
            ai_emb_put($deps, 'ai-datasets', "$p/$sp.jsonl", $mf[$sp], 'application/x-ndjson');
        }
        $cfg = ['params' => $par, 'classes' => $classes, 'base' => $base, 'dataset' => $ds, 'server_id' => $sid, 'vram_mb' => $vram, 'assume_complete' => $as, 'eval_test' => $eval && !empty($tr['test']), 'images' => $cnt, 'boxes' => array_sum($box), 'excluded' => $R['excluded'],
                'truth' => $tr, 'package' => ['name' => AI_TR_FW[$fw]['pkg'], 'version' => ai_tr_package($fw)['version'] ?? null], 'license' => ['spdx' => AI_TR_FW[$fw]['license']['spdx'], 'accepted_by' => $uid, 'accepted_at' => $now]] + ($ext ? ['sources' => $src, 'distill' => $kd, 'study' => $ext['study'] ?? null] : []);
        $pdo->prepare("INSERT INTO aiimg_tr_runs (uuid, project_id, dataset_id, version_id, name, framework, config_json, request_sha, model_id, status, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,'training',?,?,?)")
            ->execute([$u, $S['project_id'], $did, $S['id'], $name, $fw, ai_ds_json($cfg), hash('sha256', $spec), $mid, $uid, $now, $now]);
        $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_tr_runs WHERE uuid=?', [$u]);
        try { $j = ai_tr_launch($pdo, $r, $deps, $uid); }
        catch (Throwable $e) { ai_tr_set($pdo, (int)$r['id'], ['training'], 'failed', ['error' => ai_al_err($e), 'ended_at' => $now]); throw $e; }
        $pdo->prepare('UPDATE aiimg_tr_runs SET job_uuid=? WHERE id=?')->execute([$j, $r['id']]);
        ai_pj_audit($pdo, $uid, $S['project_id'], 'training.create', "training:$u", ['framework' => $fw, 'version_id' => (int)$S['id'], 'base' => "{$base['id']} {$base['version']}", 'license' => $cfg['license']['spdx']]);
        return ['uuid' => $u, 'job_uuid' => $j, 'images' => $cnt, 'boxes' => $cfg['boxes'], 'excluded' => $R['excluded'], 'model_id' => $mid];
    }
    case 'tr_list': {   // ?version_id → treinos de todas as versões deste dataset
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        ai_md_need($pdo, $S, 'view', $uid, 'training');
        $sync(null);
        $st = $pdo->prepare('SELECT * FROM aiimg_tr_runs WHERE dataset_id=? ORDER BY id DESC LIMIT 200'); $st->execute([$S['dataset_id']]);
        return ['trainings' => array_map(fn($r) => ai_tr_public($pdo, $r, $names), $st->fetchAll(PDO::FETCH_ASSOC)), 'caps' => $S['caps'], 'status' => $S['c']['v']['status'], 'agg' => ai_ex_is_agg($pdo, $S)];
    }
    case 'tr_get': {   // ?uuid
        [$r, $S] = ai_tr_ctx($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        $sync((int)$r['id']);
        $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_tr_runs WHERE id=?', [$r['id']]); $c = json_decode($r['config_json'], true);
        $st = $pdo->prepare('SELECT * FROM aiimg_tr_jobs WHERE train_id=? ORDER BY id'); $st->execute([$r['id']]); $jobs = $st->fetchAll(PDO::FETCH_ASSOC);
        $live = array_values(array_column(array_filter($jobs, fn($j) => $j['status'] === 'running'), 'job_uuid')); $ji = $live && !empty($deps['job_info']) ? ($deps['job_info'])($live) : [];
        $st = $pdo->prepare('SELECT data_json FROM aiimg_tr_metrics WHERE train_id=? ORDER BY epoch'); $st->execute([$r['id']]);
        $m = array_map(fn($x) => json_decode($x, true), $st->fetchAll(PDO::FETCH_COLUMN));
        $st = $pdo->prepare('SELECT okey, size, sha256 FROM aiimg_store_objects WHERE bucket=? AND okey LIKE ? ORDER BY okey LIMIT 500'); $st->execute([AI_TR_BUCKET, "training/{$r['uuid']}/%"]);
        $st2 = $pdo->prepare("SELECT COUNT(*) AS n FROM aiimg_tr_jobs j JOIN aiimg_tr_runs t ON t.id=j.train_id WHERE t.version_id=? AND j.kind='test' AND j.status='completed'"); $st2->execute([$r['version_id']]);
        $ck = ai_tr_checkpoints($pdo, $r['uuid']); $own = $isAdmin || (int)$r['created_by'] === $uid; $run = in_array('run', $S['caps'], true);
        $jst = $ji[$r['job_uuid']]['status'] ?? null;
        return ['training' => ai_tr_public($pdo, $r, $names) + ['config' => array_diff_key($c, ['truth' => 1]) + ['truth' => array_map(fn($t) => array_diff_key($t, ['x' => 1]), $c['truth'])], 'request_sha' => $r['request_sha'], 'summary' => $r['summary_json'] ? json_decode($r['summary_json'], true) : null, 'version_id' => (int)$r['version_id']],
            'jobs' => array_map(fn($j) => ['kind' => $j['kind'], 'attempt' => (int)$j['attempt'], 'job_uuid' => $j['job_uuid'], 'status' => $j['status'], 'resumed_from' => $j['resumed_from'], 'error' => $j['error'], 'created_at' => $j['created_at'], 'live' => $ji[$j['job_uuid']] ?? null], $jobs),
            'metrics' => $m, 'checkpoints' => array_slice($ck, 0, 50), 'artifacts' => array_map(fn($a) => ['key' => substr($a['okey'], strlen("training/{$r['uuid']}/")), 'size' => (int)$a['size'], 'sha256' => $a['sha256']], $st->fetchAll(PDO::FETCH_ASSOC)),
            'test_uses' => (int)$st2->fetchColumn(), 'caps' => $S['caps'], 'license' => AI_TR_FW[$r['framework']]['license'],
            'can' => ['cancel' => $run && $own && in_array($r['status'], ['training', 'evaluating'], true), 'resume' => $run && $own && $ck && (in_array($r['status'], ['failed', 'cancelled'], true) || $jst === 'interrupted') && !$r['run_key'],
                      'restart' => $run && $own && in_array($r['status'], ['failed', 'cancelled'], true) && !$r['run_key'], 'eval' => $run && $own && in_array($r['status'], ['done'], true)]];
    }
    case 'tr_file': {   // ?uuid&key → ficheiro de texto do treino (configuração, ambiente, registo, métricas): até 1 MB
        [$r] = ai_tr_ctx($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        $k = "training/{$r['uuid']}/" . (string)($P['key'] ?? '');
        $o = ai_pj_row($pdo, 'SELECT size FROM aiimg_store_objects WHERE bucket=? AND okey=?', [AI_TR_BUCKET, $k]);
        if (!$o || !preg_match('/\.(json|jsonl|txt|log|csv|yaml)$/D', $k)) ai_pj_fail(404, 'Ficheiro não encontrado');
        if ((int)$o['size'] > 1048576) ai_pj_fail(413, 'Ficheiro grande demais para mostrar aqui: está em ' . AI_TR_BUCKET . "/$k");
        $b = ($deps['store']['get'] ?? fn() => null)(AI_TR_BUCKET, $k);
        if (!is_string($b)) ai_pj_fail(502, 'O ficheiro não está legível no MinIO');
        return ['key' => $P['key'], 'text' => mb_convert_encoding($b, 'UTF-8', 'UTF-8')];
    }
    case 'tr_resume': {   // {uuid, restart?} → continua do último checkpoint; restart = do zero, com o mesmo pedido
        [$r] = ai_tr_ctx($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run'); $mine($r);
        $D = $depsFor((int)$r['created_by']); $i = ai_tr_info($deps, $r['job_uuid']); $re = !empty($P['restart']);
        if ($r['run_key'] || $r['status'] === 'done') ai_pj_fail(409, 'Este treino já terminou');
        if (!in_array($r['status'], ['failed', 'cancelled'], true) && ($i['status'] ?? null) !== 'interrupted') ai_pj_fail(409, 'O treino ainda está a decorrer');
        if (!$re && !AI_TR_FW[$r['framework']]['resume']) ai_pj_fail(409, 'Esta implementação não permite retomar');
        $ck = $re ? null : (ai_tr_checkpoints($pdo, $r['uuid'])[0] ?? null);
        if (!$re && !$ck) ai_pj_fail(409, 'Ainda não há nenhum checkpoint guardado: só se pode recomeçar do zero');
        if (($i['status'] ?? null) === 'interrupted') ($D['job_cancel'])($r['job_uuid']);   // se reaparecer, não ficam dois treinos a escrever o mesmo
        if (!ai_tr_set($pdo, (int)$r['id'], [$r['status']], 'launching')) ai_pj_fail(409, 'O treino mudou de estado entretanto: actualiza a página');
        try { $j = ai_tr_launch($pdo, $r, $D, (int)$r['created_by'], $ck['key'] ?? null); }
        catch (Throwable $e) { ai_tr_set($pdo, (int)$r['id'], ['launching'], 'failed', ['error' => ai_al_err($e)]); throw $e; }
        $pdo->prepare("UPDATE aiimg_tr_jobs SET status='failed', updated_at=? WHERE train_id=? AND kind='train' AND status='running' AND job_uuid<>?")->execute([$now, $r['id'], $j]);
        $pdo->prepare('DELETE FROM aiimg_tr_metrics WHERE train_id=? AND epoch>?')->execute([$r['id'], $ck['epoch'] ?? 0]);   // as épocas seguintes voltam a ser medidas
        ai_tr_set($pdo, (int)$r['id'], ['launching'], 'training', ['job_uuid' => $j, 'error' => null, 'ended_at' => null]);
        ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'training.' . ($re ? 'restart' : 'resume'), "training:{$r['uuid']}", ['epoch' => $ck['epoch'] ?? 0]);
        return ['ok' => true, 'job_uuid' => $j, 'epoch' => $ck['epoch'] ?? 0];
    }
    case 'tr_eval': {   // {uuid, split: val|test} → repete uma avaliação que falhou, ou mede no teste se não se mediu no fim
        [$r] = ai_tr_ctx($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run'); $mine($r); $sp = (string)($P['split'] ?? ''); $c = json_decode($r['config_json'], true);
        if (!in_array($sp, ['val', 'test'], true)) ai_pj_fail(422, 'split: val ou test');
        if ($r['status'] !== 'done') ai_pj_fail(409, 'Espera que o treino e as avaliações em curso acabem');
        if (empty($c['truth'][$sp])) ai_pj_fail(409, 'Este treino não guardou uma referência de ' . ($sp === 'test' ? 'teste' : 'validação'));
        $e = ai_tr_evals($pdo, (int)$r['id']);
        if ($e[$sp]) ai_pj_fail(409, $sp === 'test' ? 'O teste mede-se uma só vez por treino' : 'A validação já foi medida');
        if ($sp === 'test' && !$e['val']) ai_pj_fail(409, 'Mede primeiro a validação: é ela que dá o limiar de confiança');
        if (!ai_tr_set($pdo, (int)$r['id'], ['done'], 'evaluating', ['error' => null, 'ended_at' => null])) ai_pj_fail(409, 'O treino mudou de estado entretanto');
        try { $j = ai_tr_launch_eval($pdo, $r, $sp, $sp === 'test' ? (float)$e['val']['conf'] : 0.0, $depsFor((int)$r['created_by']), (int)$r['created_by']); }
        catch (Throwable $x) { ai_tr_set($pdo, (int)$r['id'], ['evaluating'], 'done', ['ended_at' => $now]); throw $x; }
        return ['ok' => true, 'job_uuid' => $j];
    }
    case 'tr_cancel': {   // os checkpoints ficam: pode retomar-se depois
        [$r] = ai_tr_ctx($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run'); $mine($r);
        if (!in_array($r['status'], ['training', 'evaluating'], true)) ai_pj_fail(409, 'Não há nada a decorrer');
        $D = $depsFor((int)$r['created_by']);
        $st = $pdo->prepare("SELECT job_uuid FROM aiimg_tr_jobs WHERE train_id=? AND status='running'"); $st->execute([$r['id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $j) ($D['job_cancel'])($j);
        ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'training.cancel', "training:{$r['uuid']}");
        $sync((int)$r['id']);
        return ['ok' => true];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
    return [];
}
