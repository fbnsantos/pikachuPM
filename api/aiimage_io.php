<?php
// AI Image — importação e exportação de datasets (PK schema 14). O trabalho pesado corre nos servidores emparelhados
// como tarefas do Job Manager (pacote assinado pkio: plugins pkio.ds_import / pkio.ds_export, nunca comandos livres);
// aqui só se criam as tarefas, se lêem os relatórios (MinIO, ai-derived/imports/<tarefa>/) e se aplica ao dataset.
//
//   • Importar: origem = pasta do servidor (data/datasets), objecto/prefixo do MinIO, prefixo de uma ligação S3 do PK
//     (o PK lista e pré-assina URLs de leitura de 24 h, guardados no MinIO — as credenciais nunca saem do PK nem vão
//     para o browser), arquivo ZIP/TAR ou repositório Git (https). O plugin envia os originais para o ai-raw e escreve
//     o relatório (duplicados, ficheiros inválidos, anotações inconsistentes) — nada muda no dataset até "Aplicar".
//   • Aplicar (por páginas): colecção + itens (referências ao ai-raw), membros da versão de trabalho e anotações
//     (an_put, origin import). As classes da origem nunca são renomeadas, fundidas nem renumeradas pelo PK:
//     coincidem (mesmo id e nome) com a ontologia, são acrescentadas só com add_missing_classes, ou o utilizador
//     indica a correspondência (class_map). Qualquer outro caso → 409 com a lista de conflitos.
//   • Exportar: uma versão publicada (manifesto) + as anotações actuais (filtradas por estado) → plugin ds_export →
//     arquivo COCO / YOLO / Pascal VOC / LabelMe / só imagens / formato interno em ai-derived/exports/<tarefa>/out/.
//   • Enviar do computador (io_upload_*): um ZIP/TAR do browser em partes pelo PK (o browser nunca fala com o MinIO nem
//     recebe credenciais) → multipart em ai-derived/uploads/<uuid>/<nome>, cada parte com SHA-256 verificado; depois
//     importa-se como «arquivo do MinIO». O envio só acrescenta (nada é substituído nem apagado).
// Permissões: importar = run + edit_refs no projecto; aplicar = edit_refs (+ annotate se houver anotações);
// exportar = view do dataset + run (no projecto de origem ou no projecto com que foi partilhado). Auditoria io.*.

require_once __DIR__ . '/aiimage_ontology.php';   // cobertura das anotações e agregados (exportação)
const AI_IO_ACTIONS = ['io_list', 'io_get', 'io_problems', 'io_import', 'io_apply', 'io_export', 'io_upload_start', 'io_upload_part', 'io_upload_done', 'mr_upload_start'];
const AI_IO_GET = ['io_list', 'io_get', 'io_problems'];
const AI_IO_SOURCES = ['path', 'minio', 's3', 'archive', 'git'];
const AI_IO_IN_FORMATS = ['auto', 'coco', 'yolo', 'voc', 'labelme', 'images'];
const AI_IO_OUT_FORMATS = ['coco', 'yolo', 'voc', 'labelme', 'images', 'pk'];
const AI_IO_STATUSES = ['pending', 'validated', 'rejected'];
const AI_IO_COMPLETENESS = ['auto', 'strict', 'annotated', 'all'];   // que imagens entram num formato que não sabe dizer "não anotada" (ver ds_export)
const AI_IO_TASKS = ['any', 'detect', 'segment', 'classify'];
const AI_IO_PAGE = 2000;             // imagens por pedido de aplicar
const AI_IO_S3_MAX = 50000;          // objectos de uma ligação S3 por importação
const AI_IO_UPLOAD_MAX = 50 << 30;   // arquivo enviado do browser (bytes)
const AI_IO_UPLOAD_EXT = '/\.(zip|tar|tgz|tar\.gz|tar\.bz2|tbz2|tar\.xz|txz)$/i';
const AI_IO_GIT_URL = '#^https://[A-Za-z0-9.-]+(:\d{1,5})?(/[A-Za-z0-9._~%!$&\'()*+,;=:@-]+)+/?$#D';
const AI_IO_GIT_REF = '#^[A-Za-z0-9][A-Za-z0-9._/-]{0,199}$#D';

function ai_io_schema(PDO $pdo): void {
    if (ai_ds_sqlite($pdo)) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_io (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, job_uuid TEXT NOT NULL UNIQUE, project_id INT NOT NULL,
            dataset_id INT NULL, collection_id INT NULL, collection_name TEXT NULL, version_id INT NULL, format TEXT NOT NULL, source_json TEXT NULL, params_json TEXT NULL,
            status TEXT NOT NULL DEFAULT 'created', report_json TEXT NULL, apply_json TEXT NULL, created_by INT NOT NULL, created_at TEXT NOT NULL,
            applied_by INT NULL, applied_at TEXT NULL)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_io_project ON aiimg_io (project_id, id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_io_dataset ON aiimg_io (dataset_id, id)");
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_io (
        id INT AUTO_INCREMENT PRIMARY KEY,
        kind ENUM('import','export') NOT NULL,
        job_uuid CHAR(36) NOT NULL,
        project_id INT NOT NULL,
        dataset_id INT NULL,
        collection_id INT NULL,
        collection_name VARCHAR(120) NULL,
        version_id INT NULL,
        format VARCHAR(20) NOT NULL,
        source_json TEXT NULL,
        params_json TEXT NULL,
        status ENUM('created','applying','applied') NOT NULL DEFAULT 'created',
        report_json MEDIUMTEXT NULL,
        apply_json MEDIUMTEXT NULL,
        created_by INT NOT NULL,
        created_at DATETIME NOT NULL,
        applied_by INT NULL,
        applied_at DATETIME NULL,
        UNIQUE KEY uk_job (job_uuid),
        INDEX idx_project (project_id, id),
        INDEX idx_dataset (dataset_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function ai_io_uuid(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
}
function ai_io_prefix(array $r): string { return ($r['kind'] === 'import' ? 'imports/' : 'exports/') . $r['job_uuid'] . '/'; }
function ai_io_rel_path($v): ?string {   // caminho relativo a data/datasets (o agente volta a verificar)
    $v = trim(str_replace('\\', '/', (string)$v), '/ ');
    if ($v === '' || strlen($v) > 500 || preg_match('/[\x00-\x1f]/', $v)) return null;
    foreach (explode('/', $v) as $p) if ($p === '..' || $p === '') return null;
    return $v;
}
function ai_io_jsonl(string $body): array {
    $o = [];
    foreach (preg_split('/\r?\n/', $body) as $l) if (trim($l) !== '' && is_array($x = json_decode($l, true))) $o[] = $x;
    return $o;
}
/** Split de uma imagem importada pelas pastas da origem (a mais próxima do ficheiro: train/valid/test e sinónimos) → [split, há conflito].
 *  Conteúdo igual em pastas de splits diferentes fica num só: teste antes de validação antes de treino, para o teste nunca ir parar ao treino. */
function ai_io_folder_split(array $img): array {
    static $M = ['train' => 'train', 'training' => 'train', 'treino' => 'train', 'val' => 'val', 'valid' => 'val', 'validation' => 'val', 'validacao' => 'val', 'validação' => 'val',
                 'test' => 'test', 'testing' => 'test', 'teste' => 'test'];
    $f = [];
    foreach (($img['paths'] ?? []) ?: [$img['name'] ?? ''] as $p) {
        $d = explode('/', mb_strtolower((string)$p, 'UTF-8'));
        array_pop($d);
        foreach (array_reverse($d) as $x) if (isset($M[$x])) { $f[$M[$x]] = true; break; }
    }
    foreach (['test', 'val', 'train'] as $s) if (isset($f[$s])) return [$s, count($f) > 1];
    return ['none', false];
}
function ai_io_get_obj(array $store, string $key): string {
    if (empty($store['get'])) ai_pj_fail(409, 'O armazenamento MinIO não está configurado (página Storage)');
    $b = ($store['get'])('ai-derived', $key);
    if (!is_string($b)) ai_pj_fail(404, "Resultado da tarefa em falta no MinIO: ai-derived/$key");
    return $b;
}
// Chave de um objecto S3 relativa ao prefixo importado: "voos/lote1" e "voos/lote1/" dão "images/a.jpg" (nunca "/images/a.jpg",
// que a tarefa recusaria como caminho absoluto); um prefixo que é o próprio ficheiro dá o nome do ficheiro.
function ai_io_s3_rel(string $prefix, string $key): string {
    $rel = ltrim(substr($key, strlen($prefix)), '/');
    return $rel !== '' ? $rel : basename($key);
}
function ai_io_put_obj(array $store, string $key, string $body, string $ctype): void {
    if (empty($store['put'])) ai_pj_fail(409, 'O armazenamento MinIO não está configurado (página Storage)');
    $e = ($store['put'])('ai-derived', $key, $body, hash('sha256', $body), $ctype);
    if ($e !== null) ai_pj_fail(502, "Não foi possível gravar ai-derived/$key: $e");
}
function ai_io_row(PDO $pdo, int $id, int $uid, bool $isAdmin): array {
    $r = $id > 0 ? ai_pj_row($pdo, "SELECT * FROM aiimg_io WHERE id=?", [$id]) : null;
    if (!$r) ai_pj_fail(404, 'Importação/exportação não encontrada');
    if ($r['dataset_id']) { $c = ai_ds_ctx($pdo, (int)$r['dataset_id'], $uid, $isAdmin); $p = $c['home'] ?? $c['via']; }
    else { $c = null; $p = ai_pj_ctx($pdo, (int)$r['project_id'], $uid, $isAdmin); }
    if ($r['kind'] === 'import' && $c && !$c['home']) ai_pj_fail(404, 'Importação não encontrada');
    return ['r' => $r, 'c' => $c, 'p' => $p];
}
// Ficheiro de uma exportação concluída: [bucket, chave, nome]. Quem vê o dataset (no projecto dele ou por partilha) pode transferir;
// a permissão é a do projecto, não a regra geral do Storage para o ai-derived.
function ai_io_download_target(PDO $pdo, int $id, int $uid, bool $isAdmin): array {
    $x = ai_io_row($pdo, $id, $uid, $isAdmin);
    if ($x['r']['kind'] !== 'export') ai_pj_fail(404, 'Exportação não encontrada');
    $j = ai_io_job($pdo, $x['r']['job_uuid']);
    $res = $j && $j['status'] === 'completed' && $j['result_json'] ? json_decode($j['result_json'], true) : null;
    $f = (string)($res['file'] ?? '');
    if ($f === '' || !preg_match('#^[A-Za-z0-9._-]{1,200}$#', $f)) ai_pj_fail(409, 'A exportação ainda não terminou (ou não produziu um arquivo)');
    return ['ai-derived', ai_io_prefix($x['r']) . 'out/' . $f, $f];
}
function ai_io_job(PDO $pdo, string $uuid): ?array {
    return ai_pj_row($pdo, "SELECT uuid, status, progress_json, error, result_json, server_id, created_at, started_at, ended_at FROM aiimg_jobs WHERE uuid=?", [$uuid]);
}
function ai_io_public(PDO $pdo, array $r, callable $uname): array {
    $j = ai_io_job($pdo, $r['job_uuid']);
    $res = $j && $j['result_json'] ? json_decode($j['result_json'], true) : null;
    return ['id' => (int)$r['id'], 'kind' => $r['kind'], 'job_uuid' => $r['job_uuid'], 'format' => $r['format'], 'status' => $r['status'],
            'project_id' => (int)$r['project_id'], 'dataset_id' => $r['dataset_id'] !== null ? (int)$r['dataset_id'] : null,
            'collection_id' => $r['collection_id'] !== null ? (int)$r['collection_id'] : null, 'collection_name' => $r['collection_name'],
            'version_id' => $r['version_id'] !== null ? (int)$r['version_id'] : null,
            'source' => json_decode((string)$r['source_json'], true), 'params' => json_decode((string)$r['params_json'], true),
            'job' => $j ? ['status' => $j['status'], 'progress' => json_decode((string)$j['progress_json'], true), 'error' => $j['error'],
                           'started_at' => $j['started_at'], 'ended_at' => $j['ended_at']] : null,
            'summary' => $res['summary'] ?? null, 'result' => $r['kind'] === 'export' ? $res : null,
            'output' => $r['kind'] === 'export' && isset($res['file']) ? 'ai-derived/' . ai_io_prefix($r) . 'out/' . $res['file'] : null,
            'apply' => json_decode((string)$r['apply_json'], true),
            'created_by' => $uname($r['created_by']), 'created_at' => $r['created_at'], 'applied_by' => $r['applied_by'] ? $uname($r['applied_by']) : null, 'applied_at' => $r['applied_at']];
}
// Relatório completo (MinIO; guardado na BD depois de a tarefa terminar)
function ai_io_report(PDO $pdo, array $r, array $store): ?array {
    if ($r['report_json']) return json_decode($r['report_json'], true);
    $j = ai_io_job($pdo, $r['job_uuid']);
    if (!$j || $j['status'] !== 'completed') return null;
    $rep = json_decode(ai_io_get_obj($store, ai_io_prefix($r) . 'report.json'), true);
    if (!is_array($rep) || ($rep['kind'] ?? '') !== 'pkio-import-report') ai_pj_fail(502, 'Relatório da importação inválido');
    $pdo->prepare("UPDATE aiimg_io SET report_json=? WHERE id=?")->execute([ai_ds_json($rep), (int)$r['id']]);
    return $rep;
}
// Classes da origem → ontologia do dataset, sem alterações automáticas. [mapa origem→dataset, classes a acrescentar, conflitos]
function ai_io_class_plan(array $src, array $ont, bool $addMissing, array $map): array {
    $byId = $byName = [];
    foreach ($ont as $c) { $byId[(int)$c['id']] = $c['name']; $byName[mb_strtolower($c['name'])] = (int)$c['id']; }
    $out = $add = $conf = [];
    foreach ($src as $s) {
        $sid = (int)$s['id'];
        $name = $s['name'] ?? null;
        $used = (int)($s['annotations'] ?? 0) > 0;
        if (array_key_exists((string)$sid, $map)) {
            $t = $map[(string)$sid];
            if (!is_int($t) || !isset($byId[$t])) { $conf[] = ['id' => $sid, 'name' => $name, 'why' => 'a correspondência indicada aponta para uma classe que não existe no dataset']; continue; }
            $out[$sid] = $t;
            continue;
        }
        if (isset($byId[$sid]) && $name !== null && $byId[$sid] === $name) { $out[$sid] = $sid; continue; }
        $why = null;
        if ($name === null) $why = 'a origem não dá nome a esta classe';
        elseif (isset($byId[$sid])) $why = "no dataset a classe $sid chama-se \"{$byId[$sid]}\"";
        elseif (isset($byName[mb_strtolower($name)])) $why = 'o dataset tem "' . $byId[$byName[mb_strtolower($name)]] . "\" com o id {$byName[mb_strtolower($name)]}";
        elseif ($addMissing) { $add[] = ['id' => $sid, 'name' => $name]; $byId[$sid] = $name; $byName[mb_strtolower($name)] = $sid; $out[$sid] = $sid; continue; }
        else $why = 'não existe no dataset';
        if ($used) $conf[] = ['id' => $sid, 'name' => $name, 'why' => $why, 'annotations' => (int)$s['annotations']];
    }
    return [$out, $add, $conf];
}

// Cobertura de uma página de uma importação "exaustiva": para as classes da origem mapeadas, as anotadas ficam completas e
// as outras verificadas ausentes. Imagens com anotações recusadas (na leitura ou ao gravar) ficam de fora (não se sabe).
function ai_io_apply_coverage(PDO $pdo, array $c, array $page, array $batch, array $failed, array &$st, int $uid): void {
    $ex = $st['exhaustive'];
    $ont = ai_on_classes(json_decode((string)$c['d']['ontology_json'], true));
    $shas = [];
    foreach ($page as $i) {
        if (!empty($i['rejected']) || isset($failed[$i['sha256']])) { $st['coverage']['skipped']++; continue; }
        $shas[] = $i['sha256'];
    }
    if (!$shas) return;
    $anns = ai_agg_ann_rows($pdo, $c['id'], $shas, null, ['pending', 'validated']);
    $groups = [];
    foreach ($shas as $sha) {
        $has = array_keys(ai_cov_eff_one(null, $anns[$sha] ?? [])['annotated']);
        $comp = array_values(array_intersect($ex['classes'], $has));
        $abs = array_values(array_diff($ex['classes'], $has));
        $status = $ex['all'] ? ($comp ? 'complete' : 'empty') : ($comp ? 'partial' : 'unlabeled');
        if (!$ex['all'] && !$comp) $status = 'partial';   // verificada ausente para as classes da origem, o resto por saber
        $data = $status === 'empty' ? ['status' => 'empty'] : ['status' => $status, 'complete' => $comp, 'absent' => $abs];
        [$d, $e] = ai_cov_input($data + ['types' => $ex['types']], $ont);
        if ($e) { $st['coverage']['refused']++; continue; }
        $groups[ai_ds_json($d)][] = $sha;
    }
    foreach ($groups as $j => $list) {
        $r = ai_cov_write($pdo, $c['id'], $list, json_decode($j, true), 'import', $uid, $anns, $ont);
        $st['coverage']['set'] += $r['set'];
        $st['coverage']['unchanged'] += $r['unchanged'];
        $st['coverage']['refused'] += count($r['refused']);
    }
}

function ai_io_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps = []): array {
    if (!in_array($action, AI_IO_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $uname = fn($id) => $names[(int)$id] ?? ('user' . (int)$id);
    $store = $deps['store'] ?? [];
    $now = ai_pj_now();
    switch ($action) {
    case 'io_list': {   // ?project_id | ?dataset_id
        if (!empty($get['dataset_id'])) {
            $c = ai_ds_ctx($pdo, (int)$get['dataset_id'], $uid, $isAdmin);
            $st = $pdo->prepare("SELECT * FROM aiimg_io WHERE dataset_id=? " . ($c['home'] ? '' : "AND kind='export' ") . "ORDER BY id DESC LIMIT 200");
            $st->execute([$c['id']]);
        } else {
            $p = ai_pj_ctx($pdo, (int)($get['project_id'] ?? 0), $uid, $isAdmin);
            $st = $pdo->prepare("SELECT * FROM aiimg_io WHERE project_id=? ORDER BY id DESC LIMIT 200");
            $st->execute([$p['id']]);
        }
        return ['items' => array_map(fn($r) => ai_io_public($pdo, $r, $uname), $st->fetchAll(PDO::FETCH_ASSOC))];
    }
    case 'io_get': {
        $x = ai_io_row($pdo, (int)($get['id'] ?? 0), $uid, $isAdmin);
        $o = ai_io_public($pdo, $x['r'], $uname);
        if ($x['r']['kind'] === 'import' && ($rep = ai_io_report($pdo, $x['r'], $store))) {
            $o['report'] = ['source' => $rep['source'] ?? null, 'summary' => $rep['summary'] ?? null, 'classes' => $rep['classes'] ?? [],
                            'problems_total' => count($rep['problems'] ?? []) + (int)($rep['problems_truncated'] ?? 0), 'created_at' => $rep['created_at'] ?? null,
                            'params' => ['upload' => (bool)($rep['params']['upload'] ?? true)]];
            if ($x['r']['dataset_id']) {
                $ont = json_decode((string)ai_pj_row($pdo, "SELECT ontology_json FROM aiimg_datasets WHERE id=?", [(int)$x['r']['dataset_id']])['ontology_json'], true)['classes'] ?? [];
                [$m, $add, $conf] = ai_io_class_plan($rep['classes'] ?? [], $ont, false, []);
                [, $add2] = ai_io_class_plan($rep['classes'] ?? [], $ont, true, []);
                $o['class_plan'] = ['matched' => count($m), 'missing' => $add2, 'conflicts' => array_values(array_filter($conf, fn($c) => !in_array($c['id'], array_column($add2, 'id'), true))), 'ontology' => $ont];
            }
        }
        $o['can_apply'] = $x['r']['kind'] === 'import' && ai_pj_can($x['p'], 'edit_refs');
        if (isset($o['report']) && $o['can_apply'] && $x['r']['dataset_id'] && $x['r']['status'] !== 'applied') {   // o que daria o split pelas pastas (só se a origem as tiver)
            try { $im = ai_io_jsonl(ai_io_get_obj($store, ai_io_prefix($x['r']) . 'images.jsonl')); } catch (AiPjError $e) { $im = []; }
            $n = ['train' => 0, 'val' => 0, 'test' => 0, 'none' => 0, 'conflicts' => 0];
            foreach ($im as $i) { [$s, $cf] = ai_io_folder_split($i); $n[$s]++; $n['conflicts'] += (int)$cf; }
            if ($n['train'] + $n['val'] + $n['test']) $o['folder_splits'] = $n;
        }
        return $o;
    }
    case 'io_problems': {   // ?id&severity&code&page → problemas do relatório (100 por página)
        $x = ai_io_row($pdo, (int)($get['id'] ?? 0), $uid, $isAdmin);
        $rep = ai_io_report($pdo, $x['r'], $store);
        if (!$rep) ai_pj_fail(409, 'A importação ainda não terminou');
        $ps = array_values(array_filter($rep['problems'] ?? [], fn($p) => (empty($get['severity']) || $p['severity'] === $get['severity']) && (empty($get['code']) || $p['code'] === $get['code'])));
        $page = max(0, (int)($get['page'] ?? 0));
        return ['total' => count($ps), 'page' => $page, 'problems' => array_slice($ps, $page * 100, 100), 'truncated' => (int)($rep['problems_truncated'] ?? 0)];
    }

    case 'io_upload_start': {   // {project_id, name, size} → {ticket, part_size, parts, ref}
        $p = ai_pj_ctx($pdo, (int)($in['project_id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $p, 'edit_refs', $uid, 'io_upload');
        ai_pj_need($pdo, $p, 'run', $uid, 'io_upload');
        $up = $deps['upload'] ?? null;
        if (!$up || empty($store['head'])) ai_pj_fail(409, 'O armazenamento MinIO não está configurado (página Storage)');
        $name = basename(str_replace('\\', '/', trim((string)($in['name'] ?? ''))));
        $name = preg_replace('/[\x00-\x1f\x7f]+/', '', $name);
        if ($name === '' || mb_strlen($name) > 200 || !preg_match(AI_IO_UPLOAD_EXT, $name)) ai_pj_fail(422, 'Só arquivos .zip, .tar, .tar.gz/.tgz, .tar.bz2 ou .tar.xz');
        $size = $in['size'] ?? null;
        if (!is_int($size) || $size < 1) ai_pj_fail(422, 'Tamanho inválido');
        if ($size > AI_IO_UPLOAD_MAX) ai_pj_fail(413, 'Arquivo com mais de ' . (AI_IO_UPLOAD_MAX >> 30) . ' GB: copia-o para data/datasets de um servidor (scp) e importa por caminho');
        $max = (int)$up['part_max'];   // limitado pelo post_max_size do PHP
        if ($max < 5 << 20) ai_pj_fail(409, 'O PHP do PK aceita pedidos de só ' . round($max / 1048576, 1) . ' MB: aumenta post_max_size para pelo menos 16M (o S3 exige partes ≥ 5 MB)');
        $part = min($max, max(8 << 20, (int)ceil($size / 10000)));
        if ((int)ceil($size / $part) > 10000) ai_pj_fail(413, 'Arquivo grande demais para o post_max_size actual (máx. 10 000 partes)');
        $uuid = ai_io_uuid();
        $key = "uploads/$uuid/$name";
        $u = ($up['start'])('ai-derived', $key, $name);
        if (is_array($u)) ai_pj_fail(502, 'Não foi possível iniciar o envio para o MinIO: ' . $u['error']);
        $t = ai_st_ticket($up['key'], ['b' => 'ai-derived', 'k' => $key, 'u' => $u, 'z' => $size, 'p' => $part, 'uid' => $uid, 'pid' => (int)$p['id'], 'n' => $name, 'exp' => time() + 2 * 86400]);
        ai_pj_audit($pdo, $uid, $p['id'], 'io.upload', "ai-derived/$key", ['name' => $name, 'size' => $size]);
        return ['ticket' => $t, 'part_size' => $part, 'parts' => (int)ceil($size / $part), 'ref' => "ai-derived/$key"];
    }
    case 'mr_upload_start': {   // admin: {model_id, version, name, size} → envio por partes de um ficheiro de pesos para ai-models/models/<id>/<versão>/<nome>
        // (partes e conclusão: io_upload_part / io_upload_done, comuns). Nunca substitui um objecto existente; o SHA-256 do ficheiro inteiro calcula-o o browser
        // e o agente volta a verificá-lo ao instalar (um valor errado no manifesto faz a instalação falhar, nunca aceitar bytes diferentes).
        if (!$isAdmin) ai_pj_fail(403, 'Só os administradores enviam pesos de modelos');
        $up = $deps['upload'] ?? null;
        if (!$up || empty($store['head'])) ai_pj_fail(409, 'O armazenamento MinIO não está configurado (página Storage)');
        $mid = (string)($in['model_id'] ?? ''); $ver = (string)($in['version'] ?? ''); $name = (string)($in['name'] ?? '');
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/', $mid) || !preg_match('/^\d+(\.\d+){1,3}([-+][A-Za-z0-9.]{1,20})?$/', $ver)) ai_pj_fail(422, 'model_id/versão inválidos');
        if (!preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}(/[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}){0,3}$~D', $name) || str_contains($name, '..')) ai_pj_fail(422, 'Nome de ficheiro inválido');   // como no manifesto: até 3 subpastas
        $size = $in['size'] ?? null;
        if (!is_int($size) || $size < 1) ai_pj_fail(422, 'Tamanho inválido');
        if ($size > 40 << 30) ai_pj_fail(413, 'Ficheiro com mais de 40 GB');
        $max = (int)$up['part_max'];
        if ($max < 5 << 20) ai_pj_fail(409, 'O PHP do PK aceita pedidos de só ' . round($max / 1048576, 1) . ' MB: aumenta post_max_size para pelo menos 16M (o S3 exige partes ≥ 5 MB)');
        $part = min($max, max(8 << 20, (int)ceil($size / 10000)));
        if ((int)ceil($size / $part) > 10000) ai_pj_fail(413, 'Ficheiro grande demais para o post_max_size actual (máx. 10 000 partes)');
        $key = "models/$mid/$ver/$name";
        if ($pr = ai_st_key_problem('ai-models', $key)) ai_pj_fail(422, $pr);
        $h = ($store['head'])('ai-models', $key);
        if (!is_array($h)) ai_pj_fail(502, 'Não foi possível consultar o MinIO');
        if (($h['size'] ?? -1) >= 0) ai_pj_fail(409, "ai-models/$key já existe e o PK nunca substitui objectos: usa uma versão nova do modelo");
        $u = ($up['start'])('ai-models', $key, basename($name));
        if (is_array($u)) ai_pj_fail(502, 'Não foi possível iniciar o envio para o MinIO: ' . $u['error']);
        $t = ai_st_ticket($up['key'], ['b' => 'ai-models', 'k' => $key, 'u' => $u, 'z' => $size, 'p' => $part, 'uid' => $uid, 'pid' => null, 'n' => $name, 'exp' => time() + 2 * 86400]);
        ai_pj_audit($pdo, $uid, null, 'models.upload', "ai-models/$key", ['size' => $size]);
        return ['ticket' => $t, 'part_size' => $part, 'parts' => (int)ceil($size / $part), 'ref' => "ai-models/$key"];
    }
    case 'io_upload_part': {   // ?ticket&n&sha=<base64 SHA-256 da parte>, corpo = bytes da parte → {n, etag}
        $up = $deps['upload'] ?? null;
        $t = $up ? ai_st_ticket_read($up['key'], $get['ticket'] ?? null) : null;
        if (!$t || $t['uid'] !== $uid) ai_pj_fail(400, 'Envio inválido ou expirado: recomeça');
        $n = (int)($get['n'] ?? 0);
        $cnt = (int)ceil($t['z'] / $t['p']);
        if ($n < 1 || $n > $cnt) ai_pj_fail(422, "Parte $n fora de 1–$cnt");
        $body = (string)($in['_raw'] ?? '');
        $want = $n < $cnt ? $t['p'] : $t['z'] - ($cnt - 1) * $t['p'];
        if (strlen($body) !== $want) ai_pj_fail(422, "Parte $n com " . strlen($body) . " bytes (esperados $want)");
        $b64 = base64_encode(hash('sha256', $body, true));
        if (!hash_equals($b64, (string)($get['sha'] ?? ''))) ai_pj_fail(422, "Parte $n corrompida no caminho (SHA-256 diferente): reenvia-a");
        $e = ($up['part'])($t['b'], $t['k'], $t['u'], $n, $body, $b64);
        if (is_array($e)) ai_pj_fail(502, "Parte $n: " . $e['error']);
        return ['n' => $n, 'etag' => $e, 'sha' => $b64];
    }
    case 'io_upload_done': {   // {ticket, parts: [{n, etag, sha}]} → {ref, size}
        $up = $deps['upload'] ?? null;
        $t = $up ? ai_st_ticket_read($up['key'], $in['ticket'] ?? null) : null;
        if (!$t || $t['uid'] !== $uid) ai_pj_fail(400, 'Envio inválido ou expirado: recomeça');
        $cnt = (int)ceil($t['z'] / $t['p']);
        $parts = [];
        foreach ((array)($in['parts'] ?? []) as $x) {
            if (!is_array($x) || !is_int($x['n'] ?? null) || !preg_match('/^"?[0-9a-fA-F\-]{1,80}"?$/', (string)($x['etag'] ?? '')) || !ai_st_b64_ok($x['sha'] ?? null)) ai_pj_fail(422, 'Lista de partes inválida');
            $parts[$x['n']] = ['n' => $x['n'], 'etag' => $x['etag'], 'sha' => $x['sha']];
        }
        ksort($parts);
        if (array_keys($parts) !== range(1, $cnt)) ai_pj_fail(422, "Faltam partes (esperadas $cnt)");
        $e = ($up['done'])($t['b'], $t['k'], $t['u'], array_values($parts));
        $h = ($store['head'])($t['b'], $t['k']);
        if ($e !== null && !(is_array($h) && $h['size'] === $t['z'])) ai_pj_fail(502, 'Concluir o envio falhou: ' . $e);
        if (!is_array($h) || $h['size'] !== $t['z']) ai_pj_fail(502, 'O arquivo não ficou completo no MinIO (' . (is_array($h) ? $h['size'] : '?') . " de {$t['z']} bytes)");
        ai_pj_audit($pdo, $uid, $t['pid'], 'io.upload_done', "{$t['b']}/{$t['k']}", ['size' => $t['z'], 'parts' => $cnt]);
        return ['ref' => "{$t['b']}/{$t['k']}", 'size' => $t['z'], 'name' => $t['n']];
    }
    case 'io_import': {
        $p = ai_pj_ctx($pdo, (int)($in['project_id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $p, 'edit_refs', $uid, 'io_import');
        ai_pj_need($pdo, $p, 'run', $uid, 'io_import');
        if (empty($deps['job'])) ai_pj_fail(409, 'Job Manager indisponível');
        $did = (int)($in['dataset_id'] ?? 0);
        if ($did) {
            $dc = ai_ds_ctx($pdo, $did, $uid, $isAdmin);
            if (!$dc['home'] || (int)$dc['home']['id'] !== (int)$p['id']) ai_pj_fail(422, 'O dataset tem de ser deste projecto (um dataset partilhado não recebe importações)');
        }
        $cid = (int)($in['collection_id'] ?? 0);
        $cname = null;
        if ($cid) {
            $cc = ai_ds_coll_ctx($pdo, $cid, $uid, $isAdmin);
            if ((int)$cc['p']['id'] !== (int)$p['id']) ai_pj_fail(422, 'A colecção tem de ser deste projecto');
        } else {
            [$cname, $e] = ai_pj_name($in['collection_name'] ?? '', 120);
            if ($e) ai_pj_fail(422, 'Colecção: escolhe uma existente ou dá nome a uma nova');
            if (ai_pj_row($pdo, "SELECT id FROM aiimg_collections WHERE project_id=? AND LOWER(name)=LOWER(?)", [$p['id'], $cname])) ai_pj_fail(409, 'Já existe uma colecção com esse nome: escolhe-a na lista');
        }
        $fmt = (string)($in['format'] ?? 'auto');
        if (!in_array($fmt, AI_IO_IN_FORMATS, true)) ai_pj_fail(422, 'Formato desconhecido');
        $s = is_array($in['source'] ?? null) ? $in['source'] : [];
        $kind = (string)($s['kind'] ?? '');
        if (!in_array($kind, AI_IO_SOURCES, true)) ai_pj_fail(422, 'Origem: path, minio, s3, archive ou git');
        $uuid = ai_io_uuid();
        $params = ['source' => $kind, 'format' => $fmt, 'upload' => !isset($in['upload']) || !empty($in['upload'])];
        $inputs = [];
        $src = ['kind' => $kind];
        if ($kind === 'path' || ($kind === 'archive' && empty($s['ref']))) {
            $rel = ai_io_rel_path($s['path'] ?? '');
            if ($rel === null) ai_pj_fail(422, 'Caminho inválido (relativo a data/datasets no servidor, sem ..)');
            $params['path'] = $rel;
            $src['path'] = $rel;
        } elseif ($kind === 'minio' || $kind === 'archive') {
            $ref = trim((string)($s['ref'] ?? ''), '/ ');
            [$b, $k] = array_pad(explode('/', $ref, 2), 2, '');
            if (!isset(AI_ST_BUCKETS[$b]) || ($kind === 'archive' && $k === '')) ai_pj_fail(422, 'Referência do MinIO: bucket ai-*/prefixo' . ($kind === 'archive' ? '/ficheiro' : ''));
            if ($k !== '' && ($pr = ai_st_key_problem($b, rtrim($k, '/')))) ai_pj_fail(422, $pr);
            $inputs[] = ['kind' => 's3', 'ref' => $ref . ($kind === 'minio' && $k !== '' && !preg_match('/\.(zip|tar|tgz|gz|bz2|xz)$/i', $k) ? '/' : ''), 'name' => 'origem'];
            $src['ref'] = $ref;
        } elseif ($kind === 's3') {
            if (empty($deps['s3list'])) ai_pj_fail(409, 'Ligações S3 indisponíveis');
            $l = ($deps['s3list'])((int)($s['connection_id'] ?? 0), (string)($s['bucket'] ?? ''), (string)($s['prefix'] ?? ''), AI_IO_S3_MAX);
            if (isset($l['error'])) ai_pj_fail($l['code'] ?? 422, $l['error']);
            if (!$l['objects']) ai_pj_fail(422, 'Nenhum objecto nesse prefixo');
            $body = ai_ds_json(['connection' => $l['connection'], 'bucket' => $l['bucket'], 'prefix' => $l['prefix'], 'verify_tls' => $l['verify_tls'] ?? true,
                                'expires_at' => $l['expires_at'] ?? null, 'objects' => $l['objects']]);
            ai_io_put_obj($store, "imports/$uuid/request/urls.json", $body, 'application/json');
            $inputs[] = ['kind' => 's3', 'ref' => "ai-derived/imports/$uuid/request/", 'name' => 'lista'];
            $src += ['connection' => $l['connection'], 'bucket' => $l['bucket'], 'prefix' => $l['prefix'], 'objects' => count($l['objects'])];
        } else {   // git
            $url = trim((string)($s['url'] ?? ''));
            if (!preg_match(AI_IO_GIT_URL, $url) || str_contains(explode('/', $url)[2] ?? '', '@')) ai_pj_fail(422, 'Repositório: https://servidor/caminho (público, sem credenciais no URL)');
            $ref = trim((string)($s['git_ref'] ?? ''));
            if ($ref !== '' && !preg_match(AI_IO_GIT_REF, $ref)) ai_pj_fail(422, 'Ramo/etiqueta inválido');
            $params += ['url' => $url, 'lfs' => !isset($s['lfs']) || !empty($s['lfs'])] + ($ref !== '' ? ['git_ref' => $ref] : []);
            $src += ['url' => $url, 'git_ref' => $ref ?: null];
        }
        if ($fmt === 'coco' && ($a = trim((string)($in['annotations'] ?? ''))) !== '') {
            if (!preg_match('#^[A-Za-z0-9_./ -]{1,300}$#D', $a) || str_contains($a, '..')) ai_pj_fail(422, 'Ficheiro COCO inválido');
            $params['annotations'] = $a;
        }
        if (isset($in['clip_px'])) {
            if (!is_numeric($in['clip_px']) || $in['clip_px'] < 0 || $in['clip_px'] > 5) ai_pj_fail(422, 'Tolerância: 0 a 5 px');
            $params['clip_px'] = (float)$in['clip_px'];
        }
        $pre = trim((string)($in['name_prefix'] ?? ''), '/ ');
        if ($pre !== '') {
            if (!preg_match('#^[A-Za-z0-9_.@ -][A-Za-z0-9_./@ -]{0,199}$#D', $pre) || str_contains($pre, '..')) ai_pj_fail(422, 'Prefixo do nome inválido');
            $params['name_prefix'] = $pre;
        }
        $label = $cname ?? $cc['c']['name'];
        $job = ($deps['job'])(['uuid' => $uuid, 'type' => 'pkio.ds_import', 'name' => mb_substr('Importar ' . ($fmt === 'auto' ? '' : $fmt . ' ') . '→ ' . $label, 0, 80),
                               'params' => $params, 'inputs' => $inputs, 'outputs' => [['kind' => 's3', 'ref' => "ai-derived/imports/$uuid/", 'name' => 'relatório']],
                               'server_id' => !empty($in['server_id']) ? (int)$in['server_id'] : null, 'category' => 'batch', 'timeout' => 7 * 86400,
                              ]);
        $pdo->prepare("INSERT INTO aiimg_io (kind, job_uuid, project_id, dataset_id, collection_id, collection_name, format, source_json, params_json, created_by, created_at)
                       VALUES ('import',?,?,?,?,?,?,?,?,?,?)")
            ->execute([$uuid, $p['id'], $did ?: null, $cid ?: null, $cname, $fmt, ai_ds_json($src), ai_ds_json($params), $uid, $now]);
        $id = (int)$pdo->lastInsertId();
        ai_pj_audit($pdo, $uid, $p['id'], 'io.import', "io:$id", ['name' => $label, 'source' => $kind, 'format' => $fmt, 'job' => substr($uuid, 0, 8)]);
        return ['ok' => true, 'id' => $id, 'job_uuid' => $uuid, 'warning' => $job['warning'] ?? null];
    }

    case 'io_apply': {   // {id, add_missing_classes, class_map: {id origem: id dataset}, split: train|val|test|none|folders} — por páginas: repetir enquanto done=false
        $x = ai_io_row($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $r = $x['r'];
        $p = $x['p'];
        if ($r['kind'] !== 'import') ai_pj_fail(422, 'Só as importações se aplicam');
        ai_pj_need($pdo, $p, 'edit_refs', $uid, 'io_apply');
        if ($r['status'] === 'applied') ai_pj_fail(409, 'Esta importação já foi aplicada');
        $j = ai_io_job($pdo, $r['job_uuid']);
        if (!$j || $j['status'] !== 'completed') ai_pj_fail(409, 'A tarefa de importação ainda não terminou com sucesso');
        $rep = ai_io_report($pdo, $r, $store);
        if (!empty($rep['params']) && empty($rep['params']['upload'] ?? true)) ai_pj_fail(409, 'Importação só de análise (sem envio para o ai-raw): cria outra com envio para aplicar');
        $st = json_decode((string)$r['apply_json'], true) ?: [];
        $split = (string)($in['split'] ?? ($st['split'] ?? 'none'));
        if ($split !== 'folders' && !isset(AI_DS_SPLITS[$split])) ai_pj_fail(422, 'Split desconhecido');
        $images = ai_io_jsonl(ai_io_get_obj($store, ai_io_prefix($r) . 'images.jsonl'));
        $hasDs = (bool)$r['dataset_id'];
        $docs = $hasDs ? ai_io_jsonl(ai_io_get_obj($store, ai_io_prefix($r) . 'annotations.jsonl')) : [];
        $c = $hasDs ? $x['c'] : null;
        if ($docs) ai_ds_need($pdo, $c, 'annotate', $uid, 'io_apply');
        if (!isset($st['offset'])) {   // primeira página: classes, colecção, versão de trabalho
            $map = [];
            if ($hasDs) {
                $cm = is_array($in['class_map'] ?? null) ? $in['class_map'] : [];
                $cm = array_map(fn($v) => is_numeric($v) ? (int)$v : $v, $cm);
                $ont = json_decode((string)$c['d']['ontology_json'], true)['classes'] ?? [];
                [$map, $add, $conf] = ai_io_class_plan($rep['classes'] ?? [], $ont, !empty($in['add_missing_classes']), $cm);
                if ($conf) throw new AiIoConflict($conf);
                if ($add) {
                    [$o2, $e] = ai_ds_ontology(['classes' => array_merge($ont, $add)]);
                    if ($e) ai_pj_fail(422, $e);
                    $pdo->prepare("UPDATE aiimg_datasets SET ontology_json=?, updated_at=? WHERE id=?")->execute([ai_ds_json($o2), $now, $c['id']]);
                    ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'dataset.update', "dataset:{$c['id']}", ['name' => $c['d']['name'], 'changed' => ['ontology_json'], 'added_classes' => array_column($add, 'name'), 'import' => (int)$r['id']]);
                }
            }
            $cid = (int)$r['collection_id'];
            if (!$cid) {
                $src = json_decode((string)$r['source_json'], true) ?: [];
                $origin = $src['url'] ?? ($src['ref'] ?? ($src['path'] ?? (($src['connection'] ?? '') . ':' . ($src['bucket'] ?? '') . '/' . ($src['prefix'] ?? ''))));
                $cid = ai_ds_api($pdo, 'collection_save', 'POST', $uid, $isAdmin, $names, ['project_id' => $p['id'], 'name' => $r['collection_name'],
                    'description' => 'Importado (' . ($rep['summary']['format'] ?? $r['format']) . ') pela tarefa ' . $r['job_uuid'],
                    'provenance' => ['source' => mb_substr((string)$origin, 0, 500), 'method' => 'importação pkio ' . ($rep['summary']['format'] ?? '')]], [])['id'];
            }
            $vid = 0;
            if ($hasDs) {
                $v = ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? AND status='draft'", [$c['id']]);
                $last = ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? AND status='published' ORDER BY number DESC LIMIT 1", [$c['id']]);
                $vid = $v ? (int)$v['id'] : (int)ai_ds_api($pdo, 'ds_draft_create', 'POST', $uid, $isAdmin, $names, ['dataset_id' => $c['id']] + ($last ? ['from_version_id' => (int)$last['id']] : []), [])['id'];
            }
            // "origem exaustiva" (explícito, desligado por omissão): a pessoa declara que a origem anotou TODAS as ocorrências
            // das suas classes; só então uma imagem sem anotações dessas classes fica "verificada ausente". Sem isto a
            // cobertura fica por declarar (imagens sem anotação = não anotadas, nunca "sem objectos").
            $exh = null;
            if (!empty($in['exhaustive'])) {
                if (!$hasDs) ai_pj_fail(422, 'Origem exaustiva: só numa importação para um dataset');
                ai_ds_need($pdo, $c, 'annotate', $uid, 'io_apply');
                if (!isset($rep['summary']['annotations_rejected_unattributed'])) ai_pj_fail(409, 'Origem exaustiva: este relatório é de uma versão do pkio anterior a 1.1.0 (sem as recusas por imagem): importa de novo');
                if ((int)$rep['summary']['annotations_rejected_unattributed'] > 0)
                    ai_pj_fail(409, 'Origem exaustiva: ' . (int)$rep['summary']['annotations_rejected_unattributed'] . ' anotação(ões) recusada(s) na leitura sem imagem identificável — não se pode garantir que as imagens sem anotação estão verificadas');
                $ontC = ai_on_classes(json_decode((string)$c['d']['ontology_json'], true));
                $tg = array_values(array_unique(array_filter(array_map('intval', array_values($map)), fn($t) => ($ontC[$t]['role'] ?? 'object') === 'object')));
                sort($tg);
                if (!$tg) ai_pj_fail(422, 'Origem exaustiva: nenhuma classe da origem corresponde a uma classe de objectos do dataset');
                $types = [];
                foreach ($docs as $d) foreach ($d['annotations'] as $a) $types[$a['type']] = true;
                $exh = ['classes' => $tg, 'types' => $types ? array_keys($types) : null, 'all' => !array_diff(ai_on_objects($ontC), $tg)];
            }
            $st = ['offset' => 0, 'aoffset' => 0, 'map' => $map, 'exhaustive' => $exh, 'coverage' => ['set' => 0, 'unchanged' => 0, 'skipped' => 0, 'refused' => 0], 'collection_id' => $cid, 'version_id' => $vid, 'split' => $split, 'added' => 0, 'existing' => 0, 'members' => 0,
                   'annotations' => ['created' => 0, 'revised' => 0, 'unchanged' => 0, 'failed' => 0], 'errors' => [], 'started_by' => $uid];
            $pdo->prepare("UPDATE aiimg_io SET status='applying', collection_id=? WHERE id=?")->execute([$cid, (int)$r['id']]);
        }
        $map = $st['map'];
        $page = array_slice($images, $st['offset'], AI_IO_PAGE);
        if ($page) {
            $lines = array_map(fn($i) => ['sha256' => $i['sha256'], 'name' => $i['name'],
                                          'meta' => array_filter(['width' => $i['width'], 'height' => $i['height'], 'format' => $i['format'],
                                                                  'paths' => count($i['paths'] ?? []) > 1 ? array_slice($i['paths'], 0, 20) : null, 'import' => (int)$r['id']], fn($v) => $v !== null)], $page);
            $ci = ai_ds_api($pdo, 'collection_import', 'POST', $uid, $isAdmin, $names, ['id' => $st['collection_id'], 'mode' => 'lines', 'lines' => $lines], []);
            $st['added'] += $ci['added'];
            $st['existing'] += $ci['existing'];
            foreach ($ci['errors'] as $e) if (count($st['errors']) < 200) $st['errors'][] = $e;
            if ($st['version_id']) {
                $folders = $st['split'] === 'folders';
                $by = [];
                foreach ($page as $i) $by[$folders ? ai_io_folder_split($i)[0] : $st['split']][] = $i['sha256'];
                foreach ($by as $sp => $shas) {
                    $its = "FROM aiimg_items WHERE collection_id=? AND sha256 IN (" . implode(',', array_fill(0, count($shas), '?')) . ")";
                    $q = $pdo->prepare(ai_ds_ignore($pdo) . " INTO aiimg_ds_members (version_id, item_id, split) SELECT ?, id, ? $its");
                    $q->execute(array_merge([$st['version_id'], $sp, $st['collection_id']], $shas));
                    $st['members'] += $q->rowCount();
                    if (!$folders || $sp === 'none') continue;
                    // imagens que já estavam na versão de trabalho: preenche as que não têm split; nunca muda um split já escolhido
                    $q = $pdo->prepare("UPDATE aiimg_ds_members SET split=? WHERE version_id=? AND split='none' AND version_id IN (SELECT id FROM aiimg_ds_versions WHERE status='draft') AND item_id IN (SELECT id $its)");
                    $q->execute(array_merge([$sp, $st['version_id'], $st['collection_id']], $shas));
                    $st['split_filled'] = ($st['split_filled'] ?? 0) + $q->rowCount();
                    $q = $pdo->prepare("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=? AND split<>? AND item_id IN (SELECT id $its)");
                    $q->execute(array_merge([$st['version_id'], $sp, $st['collection_id']], $shas));
                    $st['split_kept'] = ($st['split_kept'] ?? 0) + (int)$q->fetchColumn();
                }
                if (function_exists('ai_gi_guard') && ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE id=? AND status='draft'", [$st['version_id']])) ai_gi_guard($pdo, (int)$st['version_id']);   // imagens sintéticas: só em treino
            }
            $inPage = array_flip(array_column($page, 'sha256'));
            $batch = [];
            $failedShas = [];
            while ($st['aoffset'] < count($docs) && isset($inPage[$docs[$st['aoffset']]['image']['sha256'] ?? ''])) {
                $d = $docs[$st['aoffset']++];
                foreach ($d['annotations'] as &$a) {
                    if (!isset($a['class']['id'])) continue;
                    $sid = (int)$a['class']['id'];
                    if (!isset($map[$sid]) && !isset($map[(string)$sid])) { $a = null; continue; }
                    $tid = $map[$sid] ?? $map[(string)$sid];
                    $a['ext']['source']['class'] = $a['class'];   // classe tal como veio da origem (proveniência)
                    $a['class'] = ['id' => $tid];                 // o nome é o da ontologia do dataset
                }
                unset($a);
                $d['annotations'] = array_values(array_filter($d['annotations']));
                if ($d['annotations']) $batch[] = $d;
            }
            foreach (array_chunk($batch, AI_AN_PUT_MAX_DOCS) as $chunk) {
                $put = function (array $ds) use ($pdo, $uid, $isAdmin, $names, $c, $store) {
                    return ai_an_api($pdo, 'an_put', 'POST', $uid, $isAdmin, $names, ['dataset_id' => $c['id'], 'documents' => $ds], [], $store);
                };
                try { $res = [$put($chunk)]; }
                catch (AiPjError $e) {   // um documento recusado não trava os outros: um a um, com o erro registado
                    $res = [];
                    foreach ($chunk as $d) {
                        try { $res[] = $put([$d]); }
                        catch (AiAnInvalid $e2) { $failedShas[$d['image']['sha256']] = true; $st['annotations']['failed'] += count($d['annotations']); if (count($st['errors']) < 200) $st['errors'][] = ($d['image']['name'] ?? substr($d['image']['sha256'], 0, 12)) . ': ' . ($e2->errors[0]['msg'] ?? $e2->getMessage()); }
                        catch (AiPjError $e2) { $failedShas[$d['image']['sha256']] = true; $st['annotations']['failed'] += count($d['annotations']); if (count($st['errors']) < 200) $st['errors'][] = ($d['image']['name'] ?? substr($d['image']['sha256'], 0, 12)) . ': ' . $e2->getMessage(); }
                    }
                }
                foreach ($res as $rr) foreach ($rr['annotations'] as $a) $st['annotations'][$a['status']] = ($st['annotations'][$a['status']] ?? 0) + 1;
            }
            if (!empty($st['exhaustive'])) ai_io_apply_coverage($pdo, $c, $page, $batch, $failedShas, $st, $uid);
            $st['offset'] += count($page);
        }
        $done = $st['offset'] >= count($images);
        $pdo->prepare("UPDATE aiimg_io SET apply_json=?" . ($done ? ", status='applied', applied_by=?, applied_at=?" : '') . " WHERE id=?")
            ->execute($done ? [ai_ds_json($st), $uid, $now, (int)$r['id']] : [ai_ds_json($st), (int)$r['id']]);
        if ($done) ai_pj_audit($pdo, $uid, $p['id'], 'io.apply', "io:{$r['id']}", ['name' => $r['collection_name'] ?? ('colecção ' . $st['collection_id']), 'images' => count($images),
                                                                                    'added' => $st['added'], 'members' => $st['members'], 'split' => $st['split'], 'annotations' => $st['annotations']]
                                                                                    + (!empty($st['exhaustive']) ? ['coverage' => $st['coverage']] : []));
        return ['ok' => true, 'done' => $done, 'offset' => $st['offset'], 'total' => count($images), 'state' => $st];
    }

    case 'io_export': {   // {version_id, format, archive, include_images, yolo_remap, statuses, server_id}
        $c = ai_ds_version_ctx($pdo, (int)($in['version_id'] ?? 0), $uid, $isAdmin);
        $p = $c['home'] ?? $c['via'];
        if (!ai_pj_can($p, 'run') && $c['d']['asset_id']) {   // sem run no projecto de origem: um projecto com que foi partilhado onde o tenha
            $st = $pdo->prepare("SELECT project_id FROM aiimg_project_refs WHERE asset_id=? AND mode='shared'");
            $st->execute([(int)$c['d']['asset_id']]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pid) if (($x = ai_pj_ctx_or_null($pdo, (int)$pid, $uid, $isAdmin)) && ai_pj_can($x, 'run')) { $p = $x; break; }
        }
        ai_pj_need($pdo, $p, 'run', $uid, 'io_export');
        if (empty($deps['job'])) ai_pj_fail(409, 'Job Manager indisponível');
        $v = $c['v'];
        if ($v['status'] !== 'published' || !$v['manifest_key']) ai_pj_fail(409, 'Só se exportam versões publicadas (com manifesto no MinIO)');
        $fmt = (string)($in['format'] ?? 'coco');
        if (!in_array($fmt, AI_IO_OUT_FORMATS, true)) ai_pj_fail(422, 'Formato: ' . implode(', ', AI_IO_OUT_FORMATS));
        $arch = (string)($in['archive'] ?? 'zip');
        if (!in_array($arch, ['zip', 'tar.gz', 'none'], true)) ai_pj_fail(422, 'Arquivo: zip, tar.gz ou none');
        $sts = $in['statuses'] ?? ['pending', 'validated'];
        if (!is_array($sts) || !$sts || array_diff($sts, AI_IO_STATUSES)) ai_pj_fail(422, 'Estados: pending, validated, rejected');
        $sts = array_values(array_unique($sts));
        $uuid = ai_io_uuid();
        $ont = json_decode((string)$c['d']['ontology_json'], true)['classes'] ?? [];
        $comp = (string)($in['completeness'] ?? 'auto');
        if (!in_array($comp, AI_IO_COMPLETENESS, true)) ai_pj_fail(422, 'Completude: ' . implode(', ', AI_IO_COMPLETENESS));
        $task = (string)($in['task'] ?? 'any');
        if (!in_array($task, AI_IO_TASKS, true)) ai_pj_fail(422, 'Tarefa: ' . implode(', ', AI_IO_TASKS));
        // documentos de anotação (no referencial do dataset; num agregado, as das origens pelas correspondências aceites)
        // e cobertura por imagem/classe: o plugin não trata imagens sem anotação como imagens sem objectos
        $body = $covBody = '';
        $n = $nu = 0;
        $byState = ['known' => 0, 'unlabeled' => 0, 'partial' => 0];
        $obj = ai_on_objects(ai_on_classes(['classes' => $ont]));
        foreach (ai_cov_lines($pdo, $c, $sts, true) as [$sha, $doc, $line]) {
            if ($doc && $doc['annotations']) { $body .= ai_an_doc_json($doc) . "\n"; $n += count($doc['annotations']); }
            $covBody .= ai_ds_json(['sha256' => $sha, 'classes' => (object)$line['classes'], 'unknown' => $line['unknown'], 'sources' => array_column($line['sources'], 'dataset_id'), 'ignored' => $line['ignored']]) . "\n";
            $nu += count($line['unknown']);
            $byState[ai_cov_known($line, $obj) ? 'known' : (!$line['classes'] && !$line['unknown'] ? 'unlabeled' : 'partial')]++;
        }
        $spec = ['name' => preg_replace('/[^A-Za-z0-9_.-]+/', '_', $c['d']['name']) ?: 'dataset', 'dataset' => $c['id'], 'dataset_name' => $c['d']['name'], 'version' => (int)$v['number'],
                 'manifest_key' => $v['manifest_key'], 'manifest_sha256' => $v['manifest_sha256'],
                 'classes' => array_map(fn($k) => ['id' => (int)$k['id'], 'name' => $k['name']] + array_intersect_key($k, ['parent' => 1, 'role' => 1]), $ont),
                 'statuses' => $sts, 'annotations' => $n, 'coverage' => 'coverage.jsonl', 'aggregate' => ai_agg_is($pdo, $c['id']), 'images_by_coverage' => $byState,
                 'unknown_annotations' => $nu, 'created_at' => gmdate('Y-m-d\TH:i:s\Z')];
        ai_io_put_obj($store, "exports/$uuid/request/spec.json", ai_ds_json($spec), 'application/json');
        ai_io_put_obj($store, "exports/$uuid/request/annotations.jsonl", $body, 'application/x-ndjson');
        ai_io_put_obj($store, "exports/$uuid/request/coverage.jsonl", $covBody, 'application/x-ndjson');
        $params = ['format' => $fmt, 'archive' => $arch, 'include_images' => !isset($in['include_images']) || !empty($in['include_images']), 'yolo_remap' => !empty($in['yolo_remap']),
                   'completeness' => $comp, 'task' => $task];
        $job = ($deps['job'])(['uuid' => $uuid, 'type' => 'pkio.ds_export', 'name' => mb_substr("Exportar {$c['d']['name']} v{$v['number']} ($fmt)", 0, 80), 'params' => $params,
                               'inputs' => [['kind' => 's3', 'ref' => 'ai-datasets/' . $v['manifest_key'], 'name' => 'manifesto'], ['kind' => 's3', 'ref' => "ai-derived/exports/$uuid/request/", 'name' => 'pedido']],
                               'outputs' => [['kind' => 's3', 'ref' => "ai-derived/exports/$uuid/out/", 'name' => 'arquivo']],
                               'server_id' => !empty($in['server_id']) ? (int)$in['server_id'] : null, 'category' => 'batch', 'timeout' => 7 * 86400]);
        $pdo->prepare("INSERT INTO aiimg_io (kind, job_uuid, project_id, dataset_id, version_id, format, source_json, params_json, created_by, created_at) VALUES ('export',?,?,?,?,?,?,?,?,?)")
            ->execute([$uuid, $p['id'], $c['id'], (int)$v['id'], $fmt, ai_ds_json(['version' => (int)$v['number'], 'statuses' => $sts, 'annotations' => $n, 'images' => (int)$v['item_count'], 'completeness' => $comp, 'task' => $task, 'coverage' => $byState]), ai_ds_json($params), $uid, $now]);
        $id = (int)$pdo->lastInsertId();
        ai_pj_audit($pdo, $uid, $p['id'], 'io.export', "io:$id", ['name' => $c['d']['name'], 'version' => (int)$v['number'], 'format' => $fmt, 'annotations' => $n, 'job' => substr($uuid, 0, 8)]);
        return ['ok' => true, 'id' => $id, 'job_uuid' => $uuid, 'annotations' => $n, 'coverage' => $byState, 'unknown_annotations' => $nu, 'warning' => $job['warning'] ?? null];
    }
    }
    ai_pj_fail(400, 'Acção desconhecida');
    return [];
}

class AiIoConflict extends AiPjError {
    public array $conflicts;
    public function __construct(array $conflicts) {
        parent::__construct('As classes da origem não coincidem com a ontologia do dataset: nada foi alterado. Indica a correspondência ou acrescenta as classes em falta.', 409);
        $this->conflicts = $conflicts;
    }
}
