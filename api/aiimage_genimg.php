<?php
// AI Image — imagens sintéticas (PK schema 39): edição de imagens por instrução com modelos abertos e LOCAIS (pacote pkgenimg: FLUX.2 klein 4B, Qwen-Image-Edit).
// Sem serviços externos nem custos por imagem: o PK cria uma tarefa num servidor próprio (Job Manager) e lê o resultado; nunca corre o modelo.
//   gi_models   GET   ?version_id → modelos aprovados do pacote, servidores que os têm, imagens de partida possíveis e conflitos do rascunho
//   gi_run      POST  {version_id, model_id, model_version, prompt, shas[] | sample, variants, seed?, server_id?, low_vram?, max_mp?, confirm} → {uuid}
//   gi_runs     GET   ?version_id → pedidos do dataset
//   gi_results  GET   ?uuid&after → imagens geradas (antes/depois)
//   gi_cancel   POST  {uuid}
//   gi_accept   POST  {uuid, shas[]} → passam a originais (ai-raw), a uma colecção de sintéticas e ao treino da versão em trabalho
//   gi_fix      POST  {version_id} → retira do rascunho as sintéticas feitas a partir de imagens que hoje são de validação/teste
//   gi_image    GET   ?uuid&sha&v=thumb|full|before (entregue em api/aiimage.php, plano em ai_gi_file)
// Regras: só se parte de imagens de treino ou sem split, nunca de validação/teste nem de outra sintética; uma sintética NUNCA fica em validação/teste (ai_gi_guard depois de
// cada alteração de splits, ai_gi_gate antes de publicar, sem excepção possível); nada entra num dataset sem uma pessoa escolher; as anotações do original não se copiam;
// o original nunca é alterado; modelo, instrução e semente ficam registados em cada imagem.

const AI_GI_ACTIONS = ['gi_models', 'gi_run', 'gi_runs', 'gi_results', 'gi_cancel', 'gi_accept', 'gi_fix'];
const AI_GI_GET = ['gi_models', 'gi_runs', 'gi_results'];
const AI_GI_PKG = 'pkgenimg';
const AI_GI_FORMAT = 'pkgenimg-batch/1';
const AI_GI_TEST = 8;            // até aqui é uma experiência; acima disto pede confirmação
const AI_GI_MAX_SRC = 2000;
const AI_GI_MAX_OUT = 4000;
const AI_GI_ACCEPT = 40;         // imagens por pedido (cada uma é uma cópia dentro do MinIO)
// VRAM a reservar (MB) por modelo: [normal, a poupar memória]. Estimativas a partir do tamanho dos pesos; por medir.
const AI_GI_VRAM = ['flux2' => [21504, 14336], 'qwen' => [24576, 18432]];

function ai_gi_schema(PDO $pdo): void {
    if (ai_ds_sqlite($pdo)) {
        foreach (["CREATE TABLE IF NOT EXISTS aiimg_gi_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, model_id TEXT NOT NULL,
                model_version TEXT NOT NULL, prompt TEXT NOT NULL, params_json TEXT NOT NULL, sources INT NOT NULL, status TEXT NOT NULL, summary_json TEXT NULL, error TEXT NULL, collection_id INT NULL,
                created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS aiimg_gi_images (id INTEGER PRIMARY KEY AUTOINCREMENT, run_id INT NOT NULL, sha256 TEXT NOT NULL, src_sha256 TEXT NOT NULL, seed INT NOT NULL, width INT NOT NULL, height INT NOT NULL,
                size INT NOT NULL, accepted_by INT NULL, accepted_at TEXT NULL, UNIQUE (run_id, sha256))",
            "CREATE INDEX IF NOT EXISTS idx_gi_sha ON aiimg_gi_images (sha256)"] as $q) $pdo->exec($q);
        return;
    }
    $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_gi_runs (id INT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, model_id VARCHAR(64) NOT NULL,
        model_version VARCHAR(32) NOT NULL, prompt TEXT NOT NULL, params_json TEXT NOT NULL, sources INT NOT NULL, status VARCHAR(10) NOT NULL, summary_json TEXT NULL, error VARCHAR(600) NULL, collection_id INT NULL,
        created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE KEY uk_uuid (uuid), INDEX idx_ds (dataset_id, id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_gi_images (id BIGINT AUTO_INCREMENT PRIMARY KEY, run_id INT NOT NULL, sha256 CHAR(64) NOT NULL, src_sha256 CHAR(64) NOT NULL, seed BIGINT NOT NULL, width INT NOT NULL, height INT NOT NULL,
        size BIGINT NOT NULL, accepted_by INT NULL, accepted_at DATETIME NULL, UNIQUE KEY uk_img (run_id, sha256), INDEX idx_sha (sha256)) $o");
}

// ── sintéticas e splits ──
// Sintéticas de uma versão → [item_id => ['split', 'src' => split do original nesta versão, ou null se lá não está]] (com o original em vários splits conta o pior)
function ai_gi_members(PDO $pdo, int $vid): array {
    if (!$pdo->query('SELECT 1 FROM aiimg_gi_images LIMIT 1')->fetchColumn()) return [];
    $st = $pdo->prepare("SELECT m.item_id, m.split, g.src_sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id JOIN aiimg_gi_images g ON g.sha256=i.sha256 WHERE m.version_id=?");
    $st->execute([$vid]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $src = ai_gi_splits($pdo, "m.version_id=$vid", array_column($rows, 'src_sha256'));
    $o = [];
    foreach ($rows as $r) $o[(int)$r['item_id']] = ['split' => $r['split'], 'src' => $src[$r['src_sha256']] ?? null];
    return $o;
}
// sha256 → pior split (test > val > train > none) entre os membros que cumprem $where
function ai_gi_splits(PDO $pdo, string $where, array $shas): array {
    $rank = ['none' => 0, 'train' => 1, 'val' => 2, 'test' => 3];
    $o = [];
    foreach (array_chunk(array_values(array_unique($shas)), 1000) as $ch) {
        $st = $pdo->prepare("SELECT i.sha256, m.split FROM aiimg_items i JOIN aiimg_ds_members m ON m.item_id=i.id WHERE $where AND i.sha256 IN (" . implode(',', array_fill(0, count($ch), '?')) . ')');
        $st->execute($ch);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($o[$r['sha256']]) || $rank[$r['split']] > $rank[$o[$r['sha256']]]) $o[$r['sha256']] = $r['split'];
    }
    return $o;
}
// Depois de qualquer alteração de splits num rascunho: a sintética segue o original (treino → treino; sem split, validação ou teste → sem split) e nunca fica em validação/teste.
function ai_gi_guard(PDO $pdo, int $vid): int {
    $by = [];
    foreach (ai_gi_members($pdo, $vid) as $id => $m) {
        $to = $m['src'] === null ? (in_array($m['split'], ['val', 'test'], true) ? 'train' : $m['split']) : ($m['src'] === 'train' ? 'train' : 'none');
        if ($to !== $m['split']) $by[$to][] = $id;
    }
    $n = 0;
    foreach ($by as $to => $ids) foreach (array_chunk($ids, 1000) as $ch) {
        $pdo->prepare("UPDATE aiimg_ds_members SET split=? WHERE version_id=? AND item_id IN (" . implode(',', $ch) . ")")->execute([$to, $vid]);
        $n += count($ch);
    }
    return $n;
}
function ai_gi_conflicts(PDO $pdo, int $vid): array {   // itens a retirar: o original é hoje de validação/teste, ou a própria sintética está lá
    return array_keys(array_filter(ai_gi_members($pdo, $vid), fn($m) => in_array($m['src'], ['val', 'test'], true) || in_array($m['split'], ['val', 'test'], true)));
}
function ai_gi_gate(PDO $pdo, int $vid): void {   // antes de publicar; não há forma de aceitar
    if ($n = count(ai_gi_conflicts($pdo, $vid)))
        ai_pj_fail(409, "$n imagem(ns) sintética(s) feitas a partir de imagens de validação ou teste: retira-as em «Imagens sintéticas» → «Retirar as que estão em conflito» antes de publicar");
}

// ── modelos e servidores ──
function ai_gi_manifest(PDO $pdo, string $mid, string $ver): array {
    $v = ai_mr_version($pdo, $mid, $ver);
    if (!$v) ai_pj_fail(404, 'Modelo não registado');
    $m = json_decode($v['manifest'], true) ?: [];
    if (($m['entry']['package'] ?? '') !== AI_GI_PKG) ai_pj_fail(422, 'O modelo não edita imagens (pacote ' . AI_GI_PKG . ')');
    if ($v['status'] !== 'approved') ai_pj_fail(409, 'A versão do modelo não está aprovada (aprovar = aceitar a licença)');
    return $m;
}
function ai_gi_vram(string $mid, array $man, bool $low): int {
    foreach (AI_GI_VRAM as $k => $v) if (str_starts_with($mid, $k)) return $v[$low ? 1 : 0];
    return max(14336, (int)($man['requirements']['vram_mb'] ?? 0));
}
function ai_gi_servers(PDO $pdo, int $uid, bool $isAdmin): array {   // servidores emparelhados e os modelos que têm instalados ("id:versão")
    $o = [];
    foreach ($pdo->query("SELECT id, name, owner_id, last_seen, runtime_json FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $rt = json_decode((string)$s['runtime_json'], true) ?: [];
        $have = [];
        foreach ((array)($rt['models']['items'] ?? []) as $m) if (is_array($m) && isset($m['name'], $m['version'])) $have[] = $m['name'] . ':' . $m['version'];
        $o[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'online' => $s['last_seen'] && strtotime($s['last_seen']) > time() - 180, 'can_pick' => $isAdmin || (int)$s['owner_id'] === $uid, 'models' => $have];
    }
    return $o;
}

// ── imagens de partida ──
// Imagens de treino ou sem split desta versão que não são de teste noutra versão do dataset nem sintéticas → [sha => [size, name]]
function ai_gi_sources(PDO $pdo, array $S): array {
    $did = (int)$S['dataset_id'];
    $o = []; $bad = []; $after = 0;
    do {
        [$rows, $after] = ai_md_items($pdo, $S, $after, 2000);
        foreach ($rows as $r) { if (in_array($r['split'], ['train', 'none'], true)) $o[$r['sha256']] = [(int)$r['size'], (string)$r['name']]; else $bad[$r['sha256']] = 1; }
    } while ($after !== null);
    $st = $pdo->query("SELECT DISTINCT i.sha256 FROM aiimg_ds_members m JOIN aiimg_ds_versions v ON v.id=m.version_id JOIN aiimg_items i ON i.id=m.item_id WHERE v.dataset_id=$did AND m.split='test'
                       UNION SELECT g.sha256 FROM aiimg_gi_images g");
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) $bad[$x] = 1;
    return array_diff_key($o, $bad);
}
function ai_gi_row(PDO $pdo, string $uuid, int $uid, bool $isAdmin): array {   // [pedido, contexto do dataset]
    $r = ai_pj_row($pdo, "SELECT * FROM aiimg_gi_runs WHERE uuid=?", [$uuid]);
    if (!$r) ai_pj_fail(404, 'Pedido não encontrado');
    return [$r, ai_ds_ctx($pdo, (int)$r['dataset_id'], $uid, $isAdmin)];   // 404 a quem não vê o dataset
}
function ai_gi_settle(PDO $pdo, array $r, array $deps): array {   // tarefa acabada → lista de imagens (uma só vez); o que o servidor diz é sempre verificado
    if ($r['status'] !== 'queued' || empty($deps['job_status'])) return $r;
    $js = ($deps['job_status'])($r['uuid']);
    $done = ai_emb_done($js);
    if ($done === null) return $r;
    $pre = "genimg/{$r['uuid']}";
    $run = $done ? ai_emb_get_json($deps, "$pre/out/run.json") : null;
    $rows = []; $err = null; $sum = null;
    if (!$done) {
        $err = $js === 'cancelled' ? 'cancelada' : 'a tarefa não terminou com sucesso';
        if ($js !== 'cancelled' && !empty($deps['job_info'])) { $i = ($deps['job_info'])([$r['uuid']]); $err = (string)($i[$r['uuid']]['error'] ?? '') ?: $err; }
    } elseif (!$run || ($run['format'] ?? '') !== AI_GI_FORMAT || !is_array($run['shards'] ?? null)) $err = 'resultado em falta';
    else {
        $asked = [];
        if (!is_string($req = ($deps['store']['get'])('ai-derived', "$pre/request/items.jsonl"))) return $r;
        foreach (explode("\n", $req) as $l) if ($d = json_decode($l, true)) $asked[$d['sha256']] = 1;
        foreach (array_slice($run['shards'], 0, AI_GI_MAX_SRC) as $c) {
          $rd = ($deps['lines'])('ai-derived', sprintf('%s/out/results-%05d.jsonl', $pre, (int)$c), function (array $x) use (&$rows, $asked) {
            if (!ai_st_sha_ok((string)($x['sha256'] ?? '')) || !isset($asked[$x['src'] ?? '']) || count($rows) >= AI_GI_MAX_OUT) return;
            foreach (['width', 'height', 'size'] as $k) if (!is_int($x[$k] ?? null) || $x[$k] < 1) return;
            $rows[$x['sha256']] = [$x['sha256'], $x['src'], (int)($x['seed'] ?? 0), $x['width'], $x['height'], $x['size']];
          });
          if (is_string($rd)) return $r;   // MinIO momentaneamente indisponível: tenta-se no próximo pedido
        }
        $sum = array_intersect_key($run, array_flip(['failed', 'seconds', 'placement', 'quant', 'pipeline'])) + ['images' => count($rows)];
        if (!$rows) $err = 'nenhuma imagem válida no resultado';
    }
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("UPDATE aiimg_gi_runs SET status=?, summary_json=?, error=?, updated_at=? WHERE id=? AND status='queued'");
        $st->execute([$err === null ? 'ready' : ($js === 'cancelled' ? 'cancelled' : 'failed'), $sum ? ai_ds_json($sum) : null, $err === null ? null : mb_substr($err, 0, 600), ai_pj_now(), $r['id']]);
        if ($st->rowCount() && $err === null) {
            $in = $pdo->prepare(ai_ds_ignore($pdo) . ' INTO aiimg_gi_images (run_id, sha256, src_sha256, seed, width, height, size) VALUES (?,?,?,?,?,?,?)');
            foreach ($rows as $x) $in->execute(array_merge([$r['id']], $x));
        }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return ai_pj_row($pdo, "SELECT * FROM aiimg_gi_runs WHERE id=?", [$r['id']]);
}
function ai_gi_public(PDO $pdo, array $r, array $names, array $deps): array {
    $i = $r['status'] === 'queued' && !empty($deps['job_info']) ? (($deps['job_info'])([$r['uuid']])[$r['uuid']] ?? null) : null;
    $n = ai_pj_row($pdo, "SELECT COUNT(*) AS n, COUNT(accepted_at) AS a FROM aiimg_gi_images WHERE run_id=?", [$r['id']]);
    return ['uuid' => $r['uuid'], 'version_id' => (int)$r['version_id'], 'model' => $r['model_id'] . ' ' . $r['model_version'], 'prompt' => $r['prompt'], 'params' => json_decode($r['params_json'], true), 'sources' => (int)$r['sources'],
            'status' => $r['status'], 'summary' => $r['summary_json'] ? json_decode($r['summary_json'], true) : null, 'error' => $r['error'], 'images' => (int)$n['n'], 'accepted' => (int)$n['a'],
            'job' => $i ? ['status' => $i['status'], 'progress' => $i['progress'], 'server' => $i['server']] : null, 'by' => $names[$r['created_by']] ?? null, 'mine' => false, 'created_at' => $r['created_at']];
}
// Ficheiro de uma imagem do pedido → [bucket, key, size|null]
function ai_gi_file(PDO $pdo, array $get, int $uid, bool $isAdmin): array {
    [$r] = ai_gi_row($pdo, (string)($get['uuid'] ?? ''), $uid, $isAdmin);
    $sha = (string)($get['sha'] ?? ''); $v = (string)($get['v'] ?? 'thumb');
    if (!ai_st_sha_ok($sha) || !in_array($v, ['thumb', 'full', 'before'], true)) ai_pj_fail(422, 'Pedido inválido');
    $x = ai_pj_row($pdo, 'SELECT size FROM aiimg_gi_images WHERE run_id=? AND ' . ($v === 'before' ? 'src_sha256' : 'sha256') . '=? LIMIT 1', [$r['id'], $sha]);
    if (!$x) ai_pj_fail(404, 'Imagem não encontrada');
    return ['bucket' => 'ai-derived', 'key' => "genimg/{$r['uuid']}/out/" . ['thumb' => 'thumbs', 'full' => 'images', 'before' => 'before'][$v] . "/$sha.jpg", 'size' => $v === 'full' ? (int)$x['size'] : null];
}

function ai_gi_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps): array {
    $isGet = in_array($action, AI_GI_GET, true);
    if (!$isGet && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = $isGet ? $get : $in;
    $now = ai_pj_now();
    $store = $deps['store'] ?? [];
    switch ($action) {
    case 'gi_models': {
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        $srv = ai_gi_servers($pdo, $uid, $isAdmin);
        $models = [];
        foreach ($pdo->query("SELECT model_id, version, manifest FROM aiimg_mr_versions WHERE status='approved' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $m = json_decode($v['manifest'], true) ?: [];
            if (($m['entry']['package'] ?? '') !== AI_GI_PKG) continue;
            $k = $v['model_id'] . ':' . $v['version'];
            $models[] = ['model_id' => $v['model_id'], 'version' => $v['version'], 'name' => $m['name'] ?? $v['model_id'], 'license' => $m['license']['spdx'] ?? null, 'description' => $m['description'] ?? '',
                         'vram_mb' => ai_gi_vram($v['model_id'], $m, false), 'vram_low_mb' => ai_gi_vram($v['model_id'], $m, true),
                         'servers' => array_values(array_map(fn($s) => ['id' => $s['id'], 'name' => $s['name'], 'online' => $s['online'], 'can_pick' => $s['can_pick']], array_filter($srv, fn($s) => in_array($k, $s['models'], true))))];
        }
        usort($models, fn($a, $b) => [!$a['servers'], !str_starts_with($a['model_id'], 'flux2')] <=> [!$b['servers'], !str_starts_with($b['model_id'], 'flux2')]);
        $agg = ai_ex_is_agg($pdo, $S);
        $draft = ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? AND status='draft' ORDER BY id DESC LIMIT 1", [(int)$S['dataset_id']]);
        $why = $agg ? 'Este dataset é agregado: gera as imagens num dos datasets de origem.' : ($S['modality'] !== 'rgb' ? 'Estes modelos só editam imagens a cores normais (RGB).' : null);
        return ['models' => $models, 'sources' => $why ? 0 : count(ai_gi_sources($pdo, $S)), 'blocked' => $why, 'can_run' => in_array('run', $S['caps'], true), 'can_accept' => in_array('edit_refs', $S['caps'], true),
                'draft_id' => $draft ? (int)$draft['id'] : null, 'conflicts' => $draft ? count(ai_gi_conflicts($pdo, (int)$draft['id'])) : 0, 'test_max' => AI_GI_TEST, 'max_sources' => AI_GI_MAX_SRC, 'max_images' => AI_GI_MAX_OUT];
    }
    case 'gi_run': {
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        ai_md_need($pdo, $S, 'run', $uid, 'gi_run');
        if (ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'Gera as imagens num dos datasets de origem, não no agregado');
        if ($S['modality'] !== 'rgb') ai_pj_fail(422, 'Estes modelos só editam imagens a cores normais (RGB)');
        $mid = (string)($P['model_id'] ?? ''); $ver = (string)($P['model_version'] ?? '');
        $man = ai_gi_manifest($pdo, $mid, $ver);
        $prompt = trim((string)($P['prompt'] ?? ''));
        if (!mb_check_encoding($prompt, 'UTF-8') || mb_strlen($prompt) < 3 || mb_strlen($prompt) > 1500) ai_pj_fail(422, 'Escreve a alteração pretendida (3 a 1500 caracteres)');
        $nv = (int)($P['variants'] ?? 1);
        if ($nv < 1 || $nv > 4) ai_pj_fail(422, 'Variantes por imagem: 1 a 4');
        $mp = $P['max_mp'] ?? 1;
        if (!(is_int($mp) || is_float($mp)) || $mp < 0.25 || $mp > 2) ai_pj_fail(422, 'Tamanho máximo: 0,25 a 2 megapixéis');
        $seed = isset($P['seed']) && is_int($P['seed']) && $P['seed'] >= 0 && $P['seed'] < 2147483647 ? $P['seed'] : random_int(1, 2000000000);
        $src = ai_gi_sources($pdo, $S);
        if (isset($P['shas'])) {
            $want = ai_ex_shas($P['shas'], AI_GI_MAX_SRC);
            if (!$want) ai_pj_fail(422, 'Escolhe pelo menos uma imagem');
            if ($bad = array_diff($want, array_keys($src))) ai_pj_fail(422, count($bad) . ' das imagens escolhidas não podem servir de partida (são de validação ou teste, já são sintéticas ou não estão nesta versão)');
            $src = array_intersect_key($src, array_flip($want));
        } else {
            $n = (int)($P['sample'] ?? 0);
            if ($n < 1 || $n > AI_GI_MAX_SRC) ai_pj_fail(422, 'Número de imagens: 1 a ' . AI_GI_MAX_SRC);
            uksort($src, fn($a, $b) => strcmp(hash('sha256', "$seed|$a"), hash('sha256', "$seed|$b")));   // amostra ao acaso, repetível com a mesma semente
            $src = array_slice($src, 0, $n, true);
        }
        if (!$src) ai_pj_fail(422, 'Esta versão não tem imagens de treino (ou sem split) que possam servir de partida');
        $total = count($src) * $nv;
        if ($total > AI_GI_MAX_OUT) ai_pj_fail(422, "São $total imagens: o máximo por pedido é " . AI_GI_MAX_OUT);
        if ($total > AI_GI_TEST && empty($P['confirm'])) ai_pj_fail(409, "Confirma: vão ser geradas $total imagens, o que ocupa a GPU durante bastante tempo");
        if (empty($store['put']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
        $sid = !empty($P['server_id']) ? (int)$P['server_id'] : null;
        $have = array_filter(ai_gi_servers($pdo, $uid, $isAdmin), fn($s) => in_array("$mid:$ver", $s['models'], true) && ($sid === null || $s['id'] === $sid));
        if (!$have) ai_pj_fail(409, $sid ? 'Esse servidor não tem o modelo instalado' : 'Nenhum servidor tem este modelo instalado: activa-o em Models');
        $low = !empty($P['low_vram']);
        $uuid = ai_io_uuid();
        $pre = "genimg/$uuid";
        $par = ['variants' => $nv, 'seed' => $seed, 'max_mp' => (float)$mp, 'low_vram' => $low];
        $manifest = $items = '';
        foreach ($src as $sha => [$size]) { $manifest .= ai_ds_json(['path' => $sha, 'sha256' => $sha, 'size' => $size]) . "\n"; $items .= ai_ds_json(['sha256' => $sha]) . "\n"; }
        ai_emb_put($deps, 'ai-datasets', "$pre/images.jsonl", $manifest, 'application/x-ndjson');
        ai_emb_put($deps, 'ai-derived', "$pre/request/spec.json", ai_ds_json(['format' => AI_GI_FORMAT, 'run' => $uuid, 'model' => ['id' => $mid, 'version' => $ver], 'prompt' => $prompt, 'seed' => $seed, 'variants' => $nv,
                                                                             'config' => ['backend' => 'diffusers', 'max_mp' => (float)$mp, 'offload' => $low]]), 'application/json');
        ai_emb_put($deps, 'ai-derived', "$pre/request/items.jsonl", $items, 'application/x-ndjson');
        $jr = ($deps['job'])(['uuid' => $uuid, 'type' => AI_GI_PKG . '.batch', 'name' => mb_substr('Imagens sintéticas: ' . $S['name'], 0, 80), 'params' => (object)[],
                              'inputs' => [['kind' => 's3', 'ref' => "ai-datasets/$pre/images.jsonl", 'name' => 'imagens'], ['kind' => 's3', 'ref' => "ai-derived/$pre/request/", 'name' => 'pedido']],
                              'outputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/out/", 'name' => 'imagens geradas']], 'server_id' => $sid,
                              'requirements' => ['gpus' => 1, 'vram_mb' => ai_gi_vram($mid, $man, $low), 'mem_mb' => max(20480, (int)($man['requirements']['ram_mb'] ?? 0)), 'models' => ["$mid:$ver"]],
                              'category' => 'batch', 'timeout' => 2 * 86400]);
        $pdo->prepare("INSERT INTO aiimg_gi_runs (uuid, project_id, dataset_id, version_id, model_id, model_version, prompt, params_json, sources, status, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,'queued',?,?,?)")
            ->execute([$uuid, (int)$S['project_id'], (int)$S['dataset_id'], (int)$S['id'], $mid, $ver, $prompt, ai_ds_json($par), count($src), $uid, $now, $now]);
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'genimg.run', 'version:' . $S['id'], ['model' => "$mid $ver", 'sources' => count($src), 'images' => $total, 'prompt' => mb_substr($prompt, 0, 300)]);
        return ['ok' => true, 'uuid' => $uuid, 'sources' => count($src), 'images' => $total, 'warning' => $jr['warning'] ?? null];
    }
    case 'gi_runs': {
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        $st = $pdo->prepare('SELECT * FROM aiimg_gi_runs WHERE dataset_id=? ORDER BY id DESC LIMIT 50');
        $st->execute([(int)$S['dataset_id']]);
        return ['runs' => array_map(fn($r) => ['mine' => (int)$r['created_by'] === $uid] + ai_gi_public($pdo, ai_gi_settle($pdo, $r, $deps), $names, $deps), $st->fetchAll(PDO::FETCH_ASSOC))];
    }
    case 'gi_results': {
        [$r] = ai_gi_row($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        $r = ai_gi_settle($pdo, $r, $deps);
        $st = $pdo->prepare('SELECT * FROM aiimg_gi_images WHERE run_id=? AND id>? ORDER BY id LIMIT 61');
        $st->execute([$r['id'], (int)($P['after'] ?? 0)]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows) > 60;
        if ($more) array_pop($rows);
        return ['run' => ['mine' => (int)$r['created_by'] === $uid] + ai_gi_public($pdo, $r, $names, $deps), 'next' => $more ? (int)end($rows)['id'] : null,
                'items' => array_map(fn($x) => ['sha256' => $x['sha256'], 'src' => $x['src_sha256'], 'seed' => (int)$x['seed'], 'width' => (int)$x['width'], 'height' => (int)$x['height'], 'accepted' => $x['accepted_at'] !== null], $rows)];
    }
    case 'gi_cancel': {
        [$r, $c] = ai_gi_row($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'run', $uid, 'gi_cancel');
        if ((int)$r['created_by'] !== $uid) ai_pj_fail(403, 'Só quem pediu pode cancelar aqui (um administrador cancela a tarefa em Jobs)');
        if ($r['status'] !== 'queued') ai_pj_fail(409, 'Este pedido já terminou');
        if (!empty($deps['job_cancel'])) ($deps['job_cancel'])($r['uuid']);
        return ['ok' => true];
    }
    case 'gi_accept': {
        [$r, $c] = ai_gi_row($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'edit_refs', $uid, 'gi_accept');
        $shas = ai_ex_shas($P['shas'] ?? null, AI_GI_ACCEPT);
        if (!$shas) ai_pj_fail(422, 'Escolhe pelo menos uma imagem');
        if (empty($store['copy'])) ai_pj_fail(409, 'O armazenamento MinIO não está configurado (página Storage)');
        $did = (int)$r['dataset_id'];
        $draft = ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? AND status='draft' ORDER BY id DESC LIMIT 1", [$did]);
        if (!$draft) ai_pj_fail(409, 'O dataset não tem uma versão em trabalho: cria-a em Datasets');
        $vid = (int)$draft['id'];
        $st = $pdo->prepare('SELECT * FROM aiimg_gi_images WHERE run_id=? AND sha256 IN (' . implode(',', array_fill(0, count($shas), '?')) . ')');
        $st->execute(array_merge([$r['id']], $shas));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== count($shas)) ai_pj_fail(404, 'Imagem não encontrada neste pedido');
        // o original pode ter mudado de split desde a geração: volta-se a verificar aqui
        $src = array_column($rows, 'src_sha256');
        $here = ai_gi_splits($pdo, "m.version_id=$vid", $src);
        $test = ai_gi_splits($pdo, "m.split='test' AND m.version_id IN (SELECT id FROM aiimg_ds_versions WHERE dataset_id=$did)", $src);
        $ok = array_values(array_filter($rows, fn($x) => !isset($test[$x['src_sha256']]) && ($here[$x['src_sha256']] ?? '') !== 'val'));
        $skipped = count($rows) - count($ok);
        if (!$ok) ai_pj_fail(409, 'Os originais destas imagens são agora de validação ou teste: não podem entrar no treino');
        // colecção das sintéticas deste dataset: a dos pedidos anteriores, a que já tem o nome, ou uma nova
        $cid = (int)(ai_pj_row($pdo, 'SELECT r.collection_id AS id FROM aiimg_gi_runs r JOIN aiimg_collections c ON c.id=r.collection_id WHERE r.dataset_id=? AND c.project_id=? ORDER BY r.id DESC LIMIT 1', [$did, (int)$c['d']['project_id']])['id'] ?? 0);
        if (!$cid) {
            $name = mb_substr('Sintéticas — ' . $c['d']['name'], 0, 120);
            $cid = (int)(ai_pj_row($pdo, 'SELECT id FROM aiimg_collections WHERE project_id=? AND LOWER(name)=LOWER(?)', [(int)$c['d']['project_id'], $name])['id'] ?? 0)
                ?: (int)ai_ds_api($pdo, 'collection_save', 'POST', $uid, $isAdmin, $names, ['project_id' => (int)$c['d']['project_id'], 'name' => $name, 'modality' => 'rgb', 'provenance' => ['source' => 'geradas no AI Image (Imagens sintéticas)'],
                    'description' => 'Imagens geradas por IA a partir de imagens de treino. O modelo, a instrução e o original de cada uma estão nos metadados. Só podem ser usadas em treino.'], [], $store)['id'];
        }
        $info = [];   // nome e campos de grupo do original: a divisão automática mantém-na no grupo dele
        $q = $pdo->prepare('SELECT i.* FROM aiimg_items i JOIN aiimg_ds_members m ON m.item_id=i.id WHERE m.version_id IN (?, ?) AND i.sha256=? LIMIT 1');
        $lines = []; $done = []; $fail = null;
        foreach ($ok as $x) {
            $e = ($store['copy'])('ai-derived', "genimg/{$r['uuid']}/out/images/{$x['sha256']}.jpg", 'ai-raw', ai_st_cas_key($x['sha256']), $x['sha256'], (int)$x['size']);
            if ($e !== null) { $fail = $e; continue; }
            if (!isset($info[$x['src_sha256']])) { $q->execute([$vid, (int)$r['version_id'], $x['src_sha256']]); $info[$x['src_sha256']] = $q->fetch(PDO::FETCH_ASSOC) ?: []; }
            $i = $info[$x['src_sha256']];
            $base = pathinfo((string)($i['name'] ?? ''), PATHINFO_FILENAME) ?: substr($x['src_sha256'], 0, 12);
            $lines[] = ['sha256' => $x['sha256'], 'name' => 'sintetica/' . mb_substr($base, 0, 200) . '-' . substr($x['sha256'], 0, 8) . '.jpg',
                        'meta' => ['synthetic' => true, 'parent' => $x['src_sha256'], 'model' => $r['model_id'] . ' ' . $r['model_version'], 'prompt' => mb_substr($r['prompt'], 0, 500), 'seed' => (int)$x['seed'], 'run' => $r['uuid']]]
                       + array_filter(array_intersect_key($i, array_flip(['campaign', 'site', 'acq_date', 'video', 'sequence', 'frame'])), fn($v) => $v !== null);
            $done[] = $x['sha256'];
        }
        if (!$done) ai_pj_fail(502, "MinIO: $fail");
        $ci = ai_ds_api($pdo, 'collection_import', 'POST', $uid, $isAdmin, $names, ['id' => $cid, 'mode' => 'lines', 'lines' => $lines], [], $store);
        if (!empty($ci['errors'])) ai_pj_fail(502, 'A colecção recusou imagens: ' . (is_array($ci['errors'][0]) ? ai_ds_json($ci['errors'][0]) : $ci['errors'][0]));
        $ph = implode(',', array_fill(0, count($done), '?'));
        $st = $pdo->prepare(ai_ds_ignore($pdo) . " INTO aiimg_ds_members (version_id, item_id, split) SELECT ?, id, 'train' FROM aiimg_items WHERE collection_id=? AND sha256 IN ($ph)");
        $st->execute(array_merge([$vid, $cid], $done));
        $added = $st->rowCount();
        ai_gi_guard($pdo, $vid);
        $pdo->prepare("UPDATE aiimg_gi_images SET accepted_by=?, accepted_at=? WHERE run_id=? AND accepted_at IS NULL AND sha256 IN ($ph)")->execute(array_merge([$uid, $now, $r['id']], $done));
        $pdo->prepare('UPDATE aiimg_gi_runs SET collection_id=?, updated_at=? WHERE id=?')->execute([$cid, $now, $r['id']]);
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'genimg.accept', "dataset:$did", ['name' => $c['d']['name'], 'items' => $added, 'run' => $r['uuid'], 'skipped' => $skipped]);
        return ['ok' => true, 'added' => $added, 'accepted' => $done, 'skipped' => $skipped, 'failed' => count($ok) - count($done), 'error' => $fail, 'version_id' => $vid, 'collection_id' => $cid];
    }
    case 'gi_fix': {
        $c = ai_ds_version_ctx($pdo, (int)($P['version_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'edit_refs', $uid, 'gi_fix');
        ai_ds_draft($c);
        $vid = (int)$c['v']['id'];
        $ids = ai_gi_conflicts($pdo, $vid);
        foreach (array_chunk($ids, 1000) as $ch) $pdo->prepare('DELETE FROM aiimg_ds_members WHERE version_id=? AND item_id IN (' . implode(',', $ch) . ')')->execute([$vid]);
        if ($ids) ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'dataset.remove', "dataset:{$c['id']}", ['name' => $c['d']['name'], 'items' => count($ids), 'why' => 'sintéticas de originais de validação/teste']);
        return ['ok' => true, 'removed' => count($ids)];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
    return [];
}
