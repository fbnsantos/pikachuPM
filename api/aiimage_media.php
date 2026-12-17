<?php
// api/aiimage_media.php — preparação e entrega de imagens ao browser (PK schema 16).
//
// O PK nunca processa imagens: pede derivados (miniaturas, pré-visualizações, WebP, tiles, metadados, composição
// multiespectral, máscaras rasterizadas) ao plugin pkmedia.prepare, que corre nos servidores emparelhados e grava os
// resultados no ai-derived. A cache é do PK: cada derivado é identificado por (sha256 do original, variante, receita) em
// aiimg_media; a receita é o hash dos parâmetros, por isso um derivado pronto nunca se recalcula e mudar parâmetros cria outro.
//
// Entrega ao browser (md_get): sempre autenticada pela sessão do PK e com permissões verificadas aqui (o utilizador vê a
// imagem num projecto). Os servidores de processamento ficam atrás da firewall: o browser nunca fala com eles. Com o MinIO:
//   stream  (omissão) o PK transmite o objecto em blocos de 64 KB (nunca a imagem inteira em memória), com Range;
//   accel   o PK autoriza e devolve X-Accel-Redirect: o nginx faz de reverse proxy para o MinIO (que continua fechado ao browser);
//   presign o browser vai buscar ao MinIO por um URL assinado e curto, com uma chave SÓ DE LEITURA própria (nunca a do PK).
// URLs estáveis por conteúdo → Cache-Control immutable + ETag; If-None-Match → 304 sem tocar no MinIO.
require_once __DIR__ . '/aiimage_io.php';   // ai_io_uuid; datasets, anotações e cobertura (ontologias)

const AI_MD_ACTIONS = ['md_list', 'md_status', 'md_prepare', 'md_config', 'md_config_save', 'md_probe'];
const AI_MD_GET = ['md_list', 'md_status', 'md_config'];
const AI_MD_FORMAT = 'pkmedia/1';
const AI_MD_VERSION = 1;   // sobe quando o significado de uma receita mudar (gera derivados novos)
const AI_MD_VARIANTS = [
    'thumb'   => ['size' => 256, 'quality' => 80],
    'preview' => ['size' => 1024, 'quality' => 82],
    'webp'    => ['quality' => 90],
    'tiles'   => ['tile' => 512, 'quality' => 85, 'min_side' => 4096],
    'meta'    => [],
    'msi'     => ['size' => 1024, 'quality' => 85, 'stretch' => [2, 98]],
    'mask'    => ['overlay_size' => 1024],
];
const AI_MD_LABELS = ['thumb' => 'miniatura 256 px', 'preview' => 'pré-visualização 1024 px', 'webp' => 'WebP (resolução original)', 'tiles' => 'tiles (imagens grandes)',
                      'meta' => 'metadados', 'msi' => 'composição multiespectral', 'mask' => 'máscaras rasterizadas'];
const AI_MD_STATUS = ['queued', 'ready', 'skipped', 'failed'];
const AI_MD_PAGE = 60;
const AI_MD_PAGE_MAX = 200;
const AI_MD_BATCH = 2000;            // imagens por tarefa (o resto num pedido seguinte)
const AI_MD_SYNC_JOBS = 8;           // tarefas terminadas lidas por pedido
const AI_MD_DELIVERY = ['stream', 'accel', 'presign'];
const AI_MD_CFG_DEFAULTS = ['delivery' => 'stream', 'accel_prefix' => '/_pk_media', 'browser_endpoint' => '', 'ro_access_key' => '', 'presign_ttl' => 600];
const AI_MD_INLINE = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'];
const AI_MD_EXT_CTYPE = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'avif' => 'image/avif',
                         'tif' => 'image/tiff', 'tiff' => 'image/tiff', 'bmp' => 'image/bmp'];
// PNG 1×1 transparente: objecto de teste da acessibilidade do MinIO a partir do browser
const AI_MD_PROBE_KEY = 'media/_probe/pixel.png';
const AI_MD_PROBE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

function ai_md_schema(PDO $pdo): void {
    if (ai_ds_sqlite($pdo)) {
        foreach ([
            "CREATE TABLE IF NOT EXISTS aiimg_media (id INTEGER PRIMARY KEY AUTOINCREMENT, src_sha256 TEXT NOT NULL, variant TEXT NOT NULL, recipe TEXT NOT NULL,
                dataset_id INT NULL, status TEXT NOT NULL, job_uuid TEXT NULL, obj_key TEXT NULL, sha256 TEXT NULL, size INT NULL, ctype TEXT NULL, width INT NULL, height INT NULL,
                info_json TEXT NULL, error TEXT NULL, requested_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (src_sha256, variant, recipe))",
            "CREATE INDEX IF NOT EXISTS idx_media_job ON aiimg_media (job_uuid, status)",
        ] as $q) $pdo->exec($q);
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_media (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, src_sha256 CHAR(64) NOT NULL, variant VARCHAR(16) NOT NULL, recipe CHAR(12) NOT NULL, dataset_id INT NULL,
        status ENUM('queued','ready','skipped','failed') NOT NULL, job_uuid CHAR(36) NULL, obj_key VARCHAR(400) NULL, sha256 CHAR(64) NULL, size BIGINT NULL,
        ctype VARCHAR(60) NULL, width INT NULL, height INT NULL, info_json MEDIUMTEXT NULL, error VARCHAR(400) NULL, requested_by INT NULL,
        created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE KEY uk_media (src_sha256, variant, recipe), INDEX idx_job (job_uuid, status))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

// ── receitas ──
function ai_md_params(string $v, array $extra = []): array { return AI_MD_VARIANTS[$v] + $extra; }
function ai_md_recipe(string $v, array $extra = []): string {
    return substr(sha1(ai_ds_json([AI_MD_VERSION, $v, ai_md_params($v, $extra)])), 0, 12);
}
function ai_md_bands($v): ?array {
    if ($v === null || $v === '' || $v === []) return null;
    if (is_string($v)) $v = array_map('trim', explode(',', $v));
    if (!is_array($v) || !in_array(count($v), [1, 3], true)) ai_pj_fail(422, 'Bandas: 1 ou 3 números (1 = a primeira banda), por exemplo 4,3,2');
    $o = [];
    foreach ($v as $b) {
        if (!is_numeric($b) || (int)$b != $b || (int)$b < 1 || (int)$b > 512) ai_pj_fail(422, 'Bandas: inteiros de 1 a 512');
        $o[] = (int)$b;
    }
    return $o;
}
function ai_md_msi_extra(?array $bands): array { return $bands ? ['bands' => $bands] : []; }
// Só o que a rasterização usa (geometria + classe): o hash muda quando as máscaras mudam, não quando muda um comentário
function ai_md_mask_doc(?array $doc): ?array {
    if (!$doc) return null;
    $keep = [];
    foreach ($doc['annotations'] ?? [] as $a) {
        if (!in_array($a['type'] ?? '', ['polygon', 'mask', 'semantic'], true)) continue;
        $k = ['id' => $a['id'] ?? null, 'type' => $a['type'], 'class' => isset($a['class']['id']) ? ['id' => (int)$a['class']['id']] : null];
        foreach (['polygons', 'mask', 'labels'] as $f) if (isset($a[$f])) $k[$f] = $a[$f];
        $keep[] = $k;
    }
    if (!$keep) return null;
    return ['image' => $doc['image'], 'annotations' => $keep];
}
function ai_md_palette(array $d): array {
    $o = [];
    foreach (ai_on_classes(ai_on_doc_of($d)) as $id => $c) if (!empty($c['color']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string)$c['color'])) $o[(string)$id] = strtolower($c['color']);
    ksort($o);
    return $o;
}
function ai_md_mask_extra(int $did, array $mdoc, array $palette): array {
    return ['dataset_id' => $did, 'doc' => substr(sha1(ai_ds_json($mdoc)), 0, 16), 'palette' => $palette ? substr(sha1(ai_ds_json($palette)), 0, 8) : ''];
}

// ── âmbito (colecção ou versão de dataset) ──
function ai_md_scope(PDO $pdo, array $in, int $uid, bool $isAdmin): array {
    if (!empty($in['version_id'])) {
        $c = ai_ds_version_ctx($pdo, (int)$in['version_id'], $uid, $isAdmin);
        return ['kind' => 'version', 'c' => $c, 'id' => (int)$c['v']['id'], 'dataset_id' => $c['id'], 'name' => $c['d']['name'] . ($c['v']['number'] !== null ? ' v' . $c['v']['number'] : ' (versão em trabalho)'),
                'modality' => $c['d']['modality'], 'caps' => $c['caps'], 'project_id' => (int)$c['d']['project_id']];
    }
    if (!empty($in['collection_id'])) {
        $cc = ai_ds_coll_ctx($pdo, (int)$in['collection_id'], $uid, $isAdmin);
        return ['kind' => 'collection', 'c' => $cc, 'id' => (int)$cc['c']['id'], 'dataset_id' => null, 'name' => $cc['c']['name'],
                'modality' => $cc['c']['modality'], 'caps' => $cc['p']['caps'], 'project_id' => (int)$cc['p']['id']];
    }
    ai_pj_fail(422, 'Indica collection_id ou version_id');
    return [];
}
function ai_md_need(PDO $pdo, array $S, string $cap, int $uid, string $action): void {
    if ($S['kind'] === 'version') { ai_ds_need($pdo, $S['c'], $cap, $uid, $action); return; }
    ai_pj_need($pdo, $S['c']['p'], $cap, $uid, $action);
}
// Itens do âmbito por páginas (chave: id do item, crescente) → [linhas, próximo cursor|null]
function ai_md_items(PDO $pdo, array $S, int $after, int $limit, ?string $split = null): array {
    if ($S['kind'] === 'version') {
        $w = 'm.version_id=? AND m.item_id>?';
        $a = [$S['id'], $after];
        if ($split !== null) { $w .= ' AND m.split=?'; $a[] = $split; }
        $st = $pdo->prepare("SELECT i.id, i.sha256, i.size, i.name, i.collection_id, m.split FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE $w ORDER BY m.item_id LIMIT " . ($limit + 1));
    } else {
        $st = $pdo->prepare("SELECT i.id, i.sha256, i.size, i.name, i.collection_id, NULL AS split FROM aiimg_items i WHERE i.collection_id=? AND i.id>? ORDER BY i.id LIMIT " . ($limit + 1));
        $a = [$S['id'], $after];
    }
    $st->execute($a);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $next = null;
    if (count($rows) > $limit) { array_pop($rows); $next = (int)end($rows)['id']; }
    return [$rows, $next];
}
function ai_md_count(PDO $pdo, array $S, ?string $split = null): int {
    if ($S['kind'] === 'version') {
        $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_ds_members m WHERE m.version_id=?" . ($split !== null ? " AND m.split=?" : ''));
        $st->execute($split !== null ? [$S['id'], $split] : [$S['id']]);
    } else {
        $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_items WHERE collection_id=?");
        $st->execute([$S['id']]);
    }
    return (int)$st->fetchColumn();
}
// Documentos rasterizáveis (versão de dataset; num agregado, os das origens pelas correspondências aceites) → [sha => doc]
function ai_md_mask_docs(PDO $pdo, array $S, array $shas): array {
    if ($S['kind'] !== 'version' || !$shas) return [];
    $o = [];
    foreach (ai_cov_lines($pdo, $S['c'], ['pending', 'validated'], true, $shas) as [$sha, $doc, $line]) if ($m = ai_md_mask_doc($doc)) $o[$sha] = ['full' => $doc, 'mask' => $m];
    return $o;
}
// Receitas actuais por variante para um conjunto de imagens: [sha => [variant => recipe]] (mask só onde há anotações)
function ai_md_current(PDO $pdo, array $S, array $shas, array $variants, ?array $bands, ?array &$docs = null): array {
    $base = [];
    foreach ($variants as $v) if ($v !== 'mask') $base[$v] = ai_md_recipe($v, $v === 'msi' ? ai_md_msi_extra($bands) : []);
    $o = array_fill_keys($shas, $base);
    $docs = [];
    if (in_array('mask', $variants, true) && $S['kind'] === 'version') {
        $docs = ai_md_mask_docs($pdo, $S, $shas);
        $pal = ai_md_palette($S['c']['d']);
        foreach ($docs as $sha => $dd) $o[$sha]['mask'] = ai_md_recipe('mask', ai_md_mask_extra($S['dataset_id'], $dd['mask'], $pal));
    }
    return $o;
}
function ai_md_rows(PDO $pdo, array $shas): array {
    $o = [];
    foreach (array_chunk(array_values(array_unique($shas)), 400) as $ch) {
        $st = $pdo->prepare("SELECT * FROM aiimg_media WHERE src_sha256 IN (" . implode(',', array_fill(0, count($ch), '?')) . ")");
        $st->execute($ch);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['src_sha256']][$r['variant'] . ':' . $r['recipe']] = $r;
    }
    return $o;
}

// Itens (linhas de aiimg_items com id, sha256, size, name, split) → cartões públicos com o estado e o URL de cada variante
// (sincroniza as tarefas que terminaram); $variants: as que interessam (a máscara obriga a ler as anotações: só no visualizador)
function ai_md_items_public(PDO $pdo, array $S, array $items, array $deps, array $variants, ?array $bands = null): array {
    $shas = array_values(array_unique(array_column($items, 'sha256')));
    $cur = ai_md_current($pdo, $S, $shas, $variants, $bands);
    $rows = ai_md_rows($pdo, $shas);
    $q = [];
    foreach ($shas as $s) foreach ($cur[$s] as $v => $rc) if (($rows[$s]["$v:$rc"]['status'] ?? '') === 'queued') $q[$rows[$s]["$v:$rc"]['job_uuid']] = true;
    if ($q && ai_md_sync($pdo, $deps, array_keys($q))['synced']) $rows = ai_md_rows($pdo, $shas);
    $dims = [];
    if ($shas) {
        $st = $pdo->prepare("SELECT sha256, width, height FROM aiimg_an_images WHERE sha256 IN (" . implode(',', array_fill(0, count($shas), '?')) . ")");
        $st->execute($shas);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $dims[$r['sha256']] = [(int)$r['width'], (int)$r['height']];
    }
    $out = [];
    foreach ($items as $it) {
        $s = $it['sha256'];
        $V = [];
        foreach ($variants as $v) {
            if (!isset($cur[$s][$v])) { if ($v === 'mask') $V[$v] = ['status' => $S['kind'] === 'version' ? 'none' : 'n/a']; continue; }
            $V[$v] = ai_md_variant_public($rows[$s][$v . ':' . $cur[$s][$v]] ?? null, $s);
        }
        $m = $V['meta']['meta'] ?? null;
        $wh = $dims[$s] ?? ($m && isset($m['width'], $m['height']) ? [(int)$m['width'], (int)$m['height']] : null);
        $ct = ai_md_guess_ctype((string)$it['name']);
        $out[] = ['id' => (int)$it['id'], 'sha256' => $s, 'name' => $it['name'], 'size' => (int)$it['size'], 'split' => $it['split'],
                  'width' => $wh[0] ?? null, 'height' => $wh[1] ?? null, 'ctype' => $ct, 'browser_native' => in_array($ct, AI_MD_INLINE, true),
                  'original' => ai_md_url($s, 'orig'), 'v' => $V];
    }
    return $out;
}

// ── resultados das tarefas → aiimg_media ──
// $deps: job_status(uuid) → estado|null; lines(bucket, key, callable(array linha)) → true | false (não existe) | string (erro)
function ai_md_sync(PDO $pdo, array $deps, ?array $uuids = null): array {
    if (empty($deps['job_status']) || empty($deps['lines'])) return ['synced' => 0];
    if ($uuids === null) $uuids = $pdo->query("SELECT DISTINCT job_uuid FROM aiimg_media WHERE status='queued' AND job_uuid IS NOT NULL ORDER BY job_uuid")->fetchAll(PDO::FETCH_COLUMN);
    $n = 0;
    $now = ai_pj_now();
    foreach ($uuids as $u) {
        if ($n >= AI_MD_SYNC_JOBS) break;
        $js = ($deps['job_status'])($u);
        if (in_array($js, ['queued', 'assigned', 'running', 'interrupted'], true)) continue;   // interrompida: pode ser recuperada
        $n++;
        $upd = $pdo->prepare("UPDATE aiimg_media SET status=?, obj_key=?, sha256=?, size=?, ctype=?, width=?, height=?, info_json=?, error=?, updated_at=?
                              WHERE src_sha256=? AND variant=? AND recipe=? AND job_uuid=? AND status='queued'");
        $res = $js === null ? false : ($deps['lines'])('ai-derived', "media/$u/out/index.jsonl", function (array $l) use ($upd, $u, $now) {
            $st = in_array($l['status'] ?? '', ['ready', 'skipped', 'failed'], true) ? $l['status'] : 'failed';
            if (!is_string($l['sha256'] ?? null) || !preg_match('/^[0-9a-f]{64}$/', $l['sha256']) || !isset(AI_MD_VARIANTS[$l['variant'] ?? '']) || !is_string($l['recipe'] ?? null)) return;
            $key = $st === 'ready' && is_string($l['key'] ?? null) && ai_st_key_problem('ai-derived', "media/$u/out/{$l['key']}") === null ? "media/$u/out/{$l['key']}" : null;
            if ($st === 'ready' && ($key === null || !is_string($l['sha'] ?? null) || !preg_match('/^[0-9a-f]{64}$/', $l['sha']))) { $st = 'failed'; $l['error'] = 'resultado inválido no índice'; }
            $info = is_array($l['info'] ?? null) ? $l['info'] : null;
            if ($info && isset($info['overlay']['key'])) $info['overlay']['key'] = "media/$u/out/" . $info['overlay']['key'];
            $upd->execute([$st, $key, $st === 'ready' ? $l['sha'] : null, $st === 'ready' ? (int)($l['size'] ?? 0) : null, $st === 'ready' ? mb_substr((string)($l['ctype'] ?? ''), 0, 60) : null,
                           is_int($l['width'] ?? null) ? $l['width'] : null, is_int($l['height'] ?? null) ? $l['height'] : null,
                           $info ? ai_ds_json($info) : null, isset($l['error']) ? mb_substr((string)$l['error'], 0, 400) : null, $now, $l['sha256'], $l['variant'], $l['recipe'], $u]);
        });
        $why = $js === null ? 'a tarefa já não existe' : (is_string($res) ? 'índice ilegível: ' . $res : ($res === false ? "a tarefa terminou ($js) sem índice de resultados" : "a tarefa terminou ($js) sem este derivado"));
        $pdo->prepare("UPDATE aiimg_media SET status='failed', error=?, updated_at=? WHERE job_uuid=? AND status='queued'")->execute([mb_substr($why, 0, 400), $now, $u]);
    }
    return ['synced' => $n];
}

// ── acesso a uma imagem: o utilizador vê-a num projecto (colecção do projecto, ou dataset partilhado com ele) ──
function ai_md_can_see(PDO $pdo, string $sha, int $uid, bool $isAdmin): bool {
    if ($isAdmin) return (bool)ai_pj_row($pdo, "SELECT 1 AS x FROM aiimg_items WHERE sha256=? LIMIT 1", [$sha]);
    $vis = array_keys(ai_pj_visible($pdo, $uid, false));
    if (!$vis) return false;
    $in = implode(',', array_map('intval', $vis));
    if (ai_pj_row($pdo, "SELECT 1 AS x FROM aiimg_items i JOIN aiimg_collections c ON c.id=i.collection_id WHERE i.sha256=? AND c.project_id IN ($in) LIMIT 1", [$sha])) return true;
    return (bool)ai_pj_row($pdo, "SELECT 1 AS x FROM aiimg_items i JOIN aiimg_ds_members m ON m.item_id=i.id JOIN aiimg_ds_versions v ON v.id=m.version_id
                                  JOIN aiimg_datasets d ON d.id=v.dataset_id JOIN aiimg_project_refs r ON r.asset_id=d.asset_id AND r.mode='shared'
                                  WHERE i.sha256=? AND r.project_id IN ($in) LIMIT 1", [$sha]);
}
function ai_md_url(string $sha, string $v, ?string $r = null, array $extra = []): string {
    return 'api/aiimage.php?' . http_build_query(['action' => 'md_get', 's' => $sha, 'v' => $v] + ($r !== null ? ['r' => $r] : []) + $extra);
}
function ai_md_guess_ctype(string $name): string {
    return AI_MD_EXT_CTYPE[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
}
function ai_md_tiles_public(?array $info): ?array {
    if (!$info || empty($info['levels'])) return null;
    return ['tile' => (int)$info['tile'], 'width' => (int)$info['width'], 'height' => (int)$info['height'],
            'levels' => array_map(fn($l) => ['w' => (int)$l['w'], 'h' => (int)$l['h'], 'cols' => (int)$l['cols'], 'rows' => (int)$l['rows']], $info['levels'])];
}
function ai_md_variant_public(?array $r, string $sha): array {
    if (!$r) return ['status' => 'missing'];
    $o = ['status' => $r['status']];
    if ($r['error']) $o['error'] = $r['error'];
    if ($r['status'] !== 'ready') return $o;
    $o += ['url' => ai_md_url($sha, $r['variant'], $r['recipe']), 'width' => $r['width'] !== null ? (int)$r['width'] : null, 'height' => $r['height'] !== null ? (int)$r['height'] : null, 'size' => (int)$r['size']];
    $info = json_decode((string)$r['info_json'], true) ?: [];
    if ($r['variant'] === 'tiles') $o['tiles'] = ai_md_tiles_public($info);
    if ($r['variant'] === 'meta') $o['meta'] = $info;
    if ($r['variant'] === 'msi') $o['bands'] = array_intersect_key($info, ['bands' => 1, 'dtype' => 1, 'used_bands' => 1, 'stretch' => 1]);
    if ($r['variant'] === 'mask') {
        $o['overlay'] = isset($info['overlay']) ? ai_md_url($sha, 'mask', $r['recipe'], ['o' => 1]) : null;
        $o['pixels'] = $info['pixels'] ?? [];
        $o['skipped'] = $info['skipped'] ?? [];
        $o['empty'] = !empty($info['empty']);
    }
    return $o;
}

// ── configuração da entrega ──
function ai_md_config(?array $raw): array {
    $c = AI_MD_CFG_DEFAULTS;
    foreach ((array)$raw as $k => $v) if (array_key_exists($k, $c)) $c[$k] = $v;
    if (!in_array($c['delivery'], AI_MD_DELIVERY, true)) $c['delivery'] = 'stream';
    $c['accel_prefix'] = preg_match('~^/[A-Za-z0-9_\-]{1,40}$~', (string)$c['accel_prefix']) ? (string)$c['accel_prefix'] : '/_pk_media';
    $u = trim((string)$c['browser_endpoint']);
    $c['browser_endpoint'] = preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+(/[A-Za-z0-9._~\-/]*)?$#', $u) ? rtrim($u, '/') : '';
    $c['ro_access_key'] = preg_match('/^[\x21-\x7e]{1,128}$/', (string)$c['ro_access_key']) ? (string)$c['ro_access_key'] : '';
    $c['presign_ttl'] = max(60, min(3600, (int)$c['presign_ttl']));
    return $c;
}
// Cliente S3 para URLs que o browser usa: endereço público do MinIO + chave só de leitura (a do PK nunca sai do servidor)
function ai_md_browser_client(array $scfg, array $mcfg, string $roSecret): ?array {
    if ($mcfg['browser_endpoint'] === '' || $mcfg['ro_access_key'] === '' || $roSecret === '') return null;
    if ($mcfg['ro_access_key'] === ($scfg['access_key'] ?? null)) return null;   // nunca a chave do PK
    $c = ai_st_client($scfg, $roSecret);
    $c['endpoint'] = $mcfg['browser_endpoint'];
    $c['access_key'] = $mcfg['ro_access_key'];
    return $c;
}

// ── entrega (md_get): plano de resposta, testável sem rede ──
// Devolve ['code', 'headers', 'bucket'?, 'key'?, 'range'?, 'mode'?: stream|accel|presign, 'error'?]
function ai_md_plan(PDO $pdo, array $get, array $server, int $uid, bool $isAdmin, array $mcfg): array {
    $err = fn(int $c, string $m) => ['code' => $c, 'error' => $m, 'headers' => []];
    $sha = strtolower((string)($get['s'] ?? ''));
    $v = (string)($get['v'] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $sha)) return $err(400, 's: sha256 da imagem');
    if ($v !== 'orig' && !isset(AI_MD_VARIANTS[$v])) return $err(400, 'v: orig, ' . implode(', ', array_keys(AI_MD_VARIANTS)));
    if (!ai_md_can_see($pdo, $sha, $uid, $isAdmin)) return $err(404, 'Imagem não encontrada');
    $cache = ['Cache-Control' => 'private, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"];
    $inm = trim((string)($server['HTTP_IF_NONE_MATCH'] ?? ''));
    $range = isset($server['HTTP_RANGE']) && preg_match('/^bytes=\d*-\d*$/', (string)$server['HTTP_RANGE']) ? (string)$server['HTTP_RANGE'] : null;
    $mode = $mcfg['delivery'];
    if ($v === 'orig') {
        $it = ai_pj_row($pdo, "SELECT name, size FROM aiimg_items WHERE sha256=? ORDER BY id LIMIT 1", [$sha]);
        $ct = ai_md_guess_ctype((string)$it['name']);
        $etag = '"' . $sha . '"';
        $h = $cache + ['ETag' => $etag, 'Content-Type' => in_array($ct, AI_MD_INLINE, true) ? $ct : 'application/octet-stream', 'Accept-Ranges' => 'bytes'];
        if (!in_array($ct, AI_MD_INLINE, true)) $h['Content-Disposition'] = "attachment; filename*=UTF-8''" . rawurlencode(basename((string)$it['name']) ?: $sha);
        if ($inm !== '' && $inm === $etag) return ['code' => 304, 'headers' => $h];
        return ['code' => 200, 'headers' => $h, 'bucket' => 'ai-raw', 'key' => ai_st_cas_key($sha), 'range' => $range, 'mode' => $mode, 'size' => (int)$it['size']];
    }
    $r = (string)($get['r'] ?? '');
    if ($r === '') $r = ai_md_recipe($v, $v === 'msi' ? ai_md_msi_extra(isset($get['b']) ? ai_md_bands((string)$get['b']) : null) : []);
    if (!preg_match('/^[0-9a-f]{12}$/', $r)) return $err(400, 'r: receita');
    $row = ai_pj_row($pdo, "SELECT * FROM aiimg_media WHERE src_sha256=? AND variant=? AND recipe=?", [$sha, $v, $r]);
    if ($v === 'mask' && $row) {   // as máscaras mostram anotações: é preciso ver o dataset (não só a imagem)
        try { ai_ds_ctx($pdo, (int)$row['dataset_id'], $uid, $isAdmin); } catch (AiPjError $e) { return $err(404, 'Imagem não encontrada'); }
    }
    if (!$row || $row['status'] !== 'ready') return ['code' => 404, 'error' => $row ? ($row['status'] === 'queued' ? 'Em preparação' : ($row['error'] ?: 'Não disponível')) : 'Ainda não preparado',
                                                    'headers' => ['Cache-Control' => 'no-store'], 'media_status' => $row['status'] ?? 'missing'];
    $info = json_decode((string)$row['info_json'], true) ?: [];
    $key = (string)$row['obj_key'];
    $etag = '"' . $row['sha256'] . '"';
    $ct = (string)$row['ctype'];
    $size = (int)$row['size'];
    if ($v === 'mask' && !empty($get['o'])) {
        if (empty($info['overlay']['key'])) return $err(404, 'Sem sobreposição');
        [$key, $etag, $ct, $size] = [$info['overlay']['key'], '"' . $info['overlay']['sha'] . '"', 'image/png', (int)$info['overlay']['size']];
    }
    if ($v === 'tiles') {   // um tile: um intervalo do tiles.pack (sempre pelo PK: o intervalo não vem do browser)
        $z = (int)($get['z'] ?? -1); $x = (int)($get['x'] ?? -1); $y = (int)($get['y'] ?? -1);
        $L = $info['levels'][$z] ?? null;
        if (!$L || $x < 0 || $y < 0 || $x >= (int)$L['cols'] || $y >= (int)$L['rows']) return $err(404, 'Tile fora da pirâmide');
        [$off, $len] = $L['offsets'][$y * (int)$L['cols'] + $x];
        $etag = '"' . $row['sha256'] . "-$z-$x-$y\"";
        $h = $cache + ['ETag' => $etag, 'Content-Type' => 'image/webp'];
        if ($inm !== '' && $inm === $etag) return ['code' => 304, 'headers' => $h];
        return ['code' => 200, 'headers' => $h, 'bucket' => 'ai-derived', 'key' => $key, 'range' => 'bytes=' . (int)$off . '-' . ((int)$off + (int)$len - 1), 'mode' => 'stream',
                'size' => (int)$len, 'slice' => true];
    }
    if ($v === 'meta') $ct = 'application/json; charset=utf-8';
    $h = $cache + ['ETag' => $etag, 'Content-Type' => $ct ?: 'application/octet-stream', 'Accept-Ranges' => 'bytes'];
    if ($inm !== '' && $inm === $etag) return ['code' => 304, 'headers' => $h];
    return ['code' => 200, 'headers' => $h, 'bucket' => 'ai-derived', 'key' => $key, 'range' => $range, 'mode' => $mode, 'size' => $size];
}

// ── API (JSON) ──
// $deps: store.put(bucket, key, body, sha, ctype) → null|erro, store.head(bucket, key), job(spec) → ['uuid', 'warning'?],
//        job_status, lines (ai_md_sync), setting(k) / set_setting(k, v), encrypt / decrypt, browser_presign(bucket, key, ttl) → url|null
function ai_md_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $in, array $get, array $deps = []): array {
    if (!in_array($action, AI_MD_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $now = ai_pj_now();
    switch ($action) {
    case 'md_list': {   // ?collection_id|version_id, after (cursor), limit, split
        $S = ai_md_scope($pdo, $get, $uid, $isAdmin);
        $limit = max(1, min(AI_MD_PAGE_MAX, (int)($get['limit'] ?? AI_MD_PAGE)));
        $after = max(0, (int)($get['after'] ?? 0));
        $split = isset($get['split']) && isset(AI_DS_SPLITS[$get['split']]) ? (string)$get['split'] : null;
        [$items, $next] = ai_md_items($pdo, $S, $after, $limit, $split);
        $bands = isset($get['bands']) ? ai_md_bands((string)$get['bands']) : null;
        $out = ai_md_items_public($pdo, $S, $items, $deps, array_keys(AI_MD_VARIANTS), $bands);
        return ['scope' => ['kind' => $S['kind'], 'id' => $S['id'], 'name' => $S['name'], 'modality' => $S['modality'], 'dataset_id' => $S['dataset_id'],
                            'can_run' => in_array('run', $S['caps'], true)],
                'total' => $after === 0 ? ai_md_count($pdo, $S, $split) : null, 'items' => $out, 'next' => $next, 'limit' => $limit,
                'variants' => AI_MD_LABELS, 'recipes' => array_map(fn($v) => ai_md_recipe($v), array_combine(array_keys(AI_MD_VARIANTS), array_keys(AI_MD_VARIANTS)))];
    }
    case 'md_status': {   // contagens por variante/estado no âmbito (receitas actuais; máscaras não incluídas: dependem das anotações)
        $S = ai_md_scope($pdo, $get, $uid, $isAdmin);
        ai_md_sync($pdo, $deps);
        $bands = isset($get['bands']) ? ai_md_bands((string)$get['bands']) : null;
        $total = ai_md_count($pdo, $S);
        $src = $S['kind'] === 'version' ? "SELECT DISTINCT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?" : "SELECT DISTINCT sha256 FROM aiimg_items WHERE collection_id=?";
        $cnt = [];
        $jobs = [];
        foreach (AI_MD_VARIANTS as $v => $_) {
            if ($v === 'mask') continue;
            $rc = ai_md_recipe($v, $v === 'msi' ? ai_md_msi_extra($bands) : []);
            $st = $pdo->prepare("SELECT md.status, COUNT(*) AS n, MIN(md.job_uuid) AS j FROM ($src) s JOIN aiimg_media md ON md.src_sha256=s.sha256 AND md.variant=? AND md.recipe=? GROUP BY md.status");
            $st->execute([$S['id'], $v, $rc]);
            $cnt[$v] = array_fill_keys(AI_MD_STATUS, 0);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $cnt[$v][$r['status']] = (int)$r['n']; if ($r['status'] === 'queued' && $r['j']) $jobs[$r['j']] = true; }
        }
        $st = $pdo->prepare($src);
        $st->execute([$S['id']]);
        $distinct = count($st->fetchAll(PDO::FETCH_COLUMN));
        return ['scope' => ['kind' => $S['kind'], 'id' => $S['id'], 'name' => $S['name'], 'modality' => $S['modality'], 'can_run' => in_array('run', $S['caps'], true)],
                'items' => $total, 'images' => $distinct, 'counts' => $cnt, 'labels' => AI_MD_LABELS, 'jobs' => array_keys($jobs)];
    }
    case 'md_prepare': {   // {collection_id|version_id, variants[], bands?, retry?, only?: [sha], server_id?}
        $S = ai_md_scope($pdo, $in, $uid, $isAdmin);
        ai_md_need($pdo, $S, 'run', $uid, 'md_prepare');
        if (empty($deps['store']['put']) || empty($deps['job'])) ai_pj_fail(409, 'O armazenamento MinIO ou o Job Manager não está disponível');
        $vars = $in['variants'] ?? ['thumb', 'preview', 'meta'];
        if (!is_array($vars) || !$vars || array_diff($vars, array_keys(AI_MD_VARIANTS))) ai_pj_fail(422, 'Variantes: ' . implode(', ', array_keys(AI_MD_VARIANTS)));
        $vars = array_values(array_unique($vars));
        if (in_array('mask', $vars, true) && $S['kind'] !== 'version') ai_pj_fail(422, 'As máscaras rasterizam as anotações de um dataset: escolhe uma versão de dataset');
        $bands = ai_md_bands($in['bands'] ?? null);
        $retry = !empty($in['retry']);
        $only = null;
        if (isset($in['only'])) {
            if (!is_array($in['only']) || count($in['only']) > 1000) ai_pj_fail(422, 'only: até 1000 sha256');
            $only = array_values(array_unique(array_filter($in['only'], fn($s) => is_string($s) && preg_match('/^[0-9a-f]{64}$/', $s))));
        }
        ai_md_sync($pdo, $deps);
        $pal = $S['kind'] === 'version' ? ai_md_palette($S['c']['d']) : [];
        $tasks = $man = [];
        $nItems = $existing = 0;
        $more = false;
        $after = 0;
        do {   // percorre o âmbito por páginas até ter AI_MD_BATCH imagens com algo por fazer
            [$items, $after] = ai_md_items($pdo, $S, $after, 500);
            $sizes = array_column($items, 'size', 'sha256');
            $shas = array_keys($sizes);
            if ($only !== null) $shas = array_values(array_intersect($shas, $only));
            if (!$shas) continue;
            $docs = [];
            $cur = ai_md_current($pdo, $S, $shas, $vars, $bands, $docs);
            $rows = ai_md_rows($pdo, $shas);
            foreach ($shas as $s) {
                if (isset($tasks[$s])) continue;
                $its = [];
                foreach ($cur[$s] as $v => $rc) {
                    $r = $rows[$s]["$v:$rc"] ?? null;
                    if ($r && ($r['status'] !== 'failed' || !$retry)) { $existing++; continue; }   // pronto, não aplicável, em fila — ou falhou e não se pediu nova tentativa
                    $P = ai_md_params($v, $v === 'msi' ? ai_md_msi_extra($bands) : []);
                    if ($v === 'mask') $P = ai_md_params('mask', ['dataset_id' => $S['dataset_id'], 'palette' => (object)$pal]);   // objecto {"<id>": "#rrggbb"} (não lista)
                    $its[] = ['variant' => $v, 'recipe' => $rc, 'params' => $P];
                }
                if (!$its) continue;
                if (count($tasks) >= AI_MD_BATCH) { $more = true; break 2; }
                $t = ['sha256' => $s, 'items' => $its];
                if (isset($docs[$s]) && in_array('mask', array_column($its, 'variant'), true)) $t['doc'] = $docs[$s]['full'];
                $tasks[$s] = $t;
                $man[] = ai_ds_json(['path' => $s, 'sha256' => $s, 'size' => (int)$sizes[$s]]);
                $nItems += count($its);
            }
        } while ($after !== null);
        if (!$tasks) return ['ok' => true, 'job_uuid' => null, 'images' => 0, 'items' => 0, 'existing' => $existing, 'more' => false];
        $uuid = ai_io_uuid();
        $spec = ['format' => AI_MD_FORMAT, 'version' => AI_MD_VERSION, 'scope' => ['kind' => $S['kind'], 'id' => $S['id'], 'name' => $S['name'], 'modality' => $S['modality']],
                 'images' => count($tasks), 'items' => $nItems, 'created_at' => gmdate('Y-m-d\TH:i:s\Z')];
        $tl = '';
        foreach ($tasks as $t) $tl .= ai_ds_json($t) . "\n";
        $mbody = implode("\n", $man) . "\n";
        foreach ([['ai-datasets', "media/requests/$uuid.jsonl", $mbody, 'application/x-ndjson'], ['ai-derived', "media/$uuid/request/spec.json", ai_ds_json($spec), 'application/json'],
                  ['ai-derived', "media/$uuid/request/tasks.jsonl", $tl, 'application/x-ndjson']] as [$b, $k, $body, $ct]) {
            if ($e = ($deps['store']['put'])($b, $k, $body, hash('sha256', $body), $ct)) ai_pj_fail(502, "MinIO ($b/$k): $e");
        }
        $job = ($deps['job'])(['uuid' => $uuid, 'type' => 'pkmedia.prepare', 'name' => mb_substr('Imagens: ' . $S['name'], 0, 80), 'params' => (object)[],
                               'inputs' => [['kind' => 's3', 'ref' => "ai-datasets/media/requests/$uuid.jsonl", 'name' => 'originais'], ['kind' => 's3', 'ref' => "ai-derived/media/$uuid/request/", 'name' => 'pedido']],
                               'outputs' => [['kind' => 's3', 'ref' => "ai-derived/media/$uuid/out/", 'name' => 'derivados']],
                               'server_id' => !empty($in['server_id']) ? (int)$in['server_id'] : null, 'category' => 'batch', 'timeout' => 2 * 86400]);
        $ins = $pdo->prepare(ai_ds_ignore($pdo) . " INTO aiimg_media (src_sha256, variant, recipe, dataset_id, status, job_uuid, requested_by, created_at, updated_at) VALUES (?,?,?,?,'queued',?,?,?,?)");
        $re = $pdo->prepare("UPDATE aiimg_media SET status='queued', job_uuid=?, error=NULL, requested_by=?, updated_at=? WHERE src_sha256=? AND variant=? AND recipe=? AND status='failed'");
        foreach ($tasks as $s => $t) foreach ($t['items'] as $it) {
            $ins->execute([$s, $it['variant'], $it['recipe'], $it['variant'] === 'mask' ? $S['dataset_id'] : null, $uuid, $uid, $now, $now]);
            if (!$ins->rowCount()) $re->execute([$uuid, $uid, $now, $s, $it['variant'], $it['recipe']]);
        }
        ai_pj_audit($pdo, $uid, $S['project_id'], 'media.prepare', $S['kind'] . ':' . $S['id'], ['name' => $S['name'], 'variants' => $vars, 'images' => count($tasks), 'job' => substr($uuid, 0, 8)]);
        return ['ok' => true, 'job_uuid' => $uuid, 'images' => count($tasks), 'items' => $nItems, 'existing' => $existing, 'more' => $more, 'warning' => $job['warning'] ?? null];
    }
    case 'md_config': {
        if (!$isAdmin) ai_pj_fail(403, 'Só administradores');
        $c = ai_md_config(json_decode((string)($deps['setting'])('media_config'), true));
        return ['config' => $c, 'has_ro_secret' => (string)($deps['setting'])('media_ro_secret') !== '', 'delivery' => AI_MD_DELIVERY];
    }
    case 'md_config_save': {
        if (!$isAdmin) ai_pj_fail(403, 'Só administradores');
        $old = ai_md_config(json_decode((string)($deps['setting'])('media_config'), true));
        $c = ai_md_config(($in['config'] ?? []) + $old);
        $sec = $in['ro_secret'] ?? null;
        if (is_string($sec) && $sec !== '') {
            if (!preg_match('/^[\x21-\x7e]{8,128}$/', $sec)) ai_pj_fail(422, 'Segredo da chave só de leitura: 8 a 128 caracteres visíveis');
            ($deps['set_setting'])('media_ro_secret', ($deps['encrypt'])($sec));
        }
        if (!empty($in['clear_ro_secret'])) ($deps['set_setting'])('media_ro_secret', null);
        $hasSec = (string)($deps['setting'])('media_ro_secret') !== '';
        if ($c['delivery'] === 'presign' && ($c['browser_endpoint'] === '' || $c['ro_access_key'] === '' || !$hasSec))
            ai_pj_fail(422, 'URLs assinados precisam do endereço do MinIO visto pelo browser e de uma chave só de leitura (nunca a do PK)');
        if ($c['delivery'] === 'presign' && $c['ro_access_key'] === (string)($deps['pk_access_key'] ?? '')) ai_pj_fail(422, 'A chave só de leitura tem de ser outra que não a do PK');
        ($deps['set_setting'])('media_config', ai_ds_json($c));
        ai_pj_audit($pdo, $uid, null, 'media.config', $c['delivery'], ['delivery' => $c['delivery'], 'browser_endpoint' => $c['browser_endpoint'], 'ro_key' => $c['ro_access_key'] !== '']);
        return ['ok' => true, 'config' => $c, 'has_ro_secret' => $hasSec];
    }
    case 'md_probe': {   // URLs para o browser testar: pelo PK (stream / accel) e directo ao MinIO (presign)
        if (!$isAdmin) ai_pj_fail(403, 'Só administradores');
        if (empty($deps['store']['put'])) ai_pj_fail(409, 'Armazenamento não configurado');
        $png = base64_decode(AI_MD_PROBE_PNG);
        if ($e = ($deps['store']['put'])('ai-derived', AI_MD_PROBE_KEY, $png, hash('sha256', $png), 'image/png')) ai_pj_fail(502, "MinIO: $e");
        $t = (string)time();
        $pre = isset($deps['browser_presign']) ? ($deps['browser_presign'])('ai-derived', AI_MD_PROBE_KEY, 300) : null;
        return ['ok' => true, 'pk' => 'api/aiimage.php?action=md_get&probe=stream&t=' . $t, 'accel' => 'api/aiimage.php?action=md_get&probe=accel&t=' . $t,
                'presign' => $pre, 'note' => $pre ? null : 'sem endereço público do MinIO ou sem chave só de leitura: o teste directo não se faz'];
    }
    }
    ai_pj_fail(400, 'Acção desconhecida');
    return [];
}
