<?php
// api/aiimage_context.php — contexto de trabalho comum da aplicação AI Image (PK schema 17).
//
// Projecto, dataset, versão e servidor de processamento escolhidos no topo da área de trabalho, guardados por utilizador
// (aiimg_user_prefs) e partilháveis pelo URL (#/<módulo>?p=&ds=&dv=&srv=). O PK valida SEMPRE cada parte contra as
// permissões e a disponibilidade actuais: o que o utilizador já não pode ver (ou já não existe) é retirado do contexto,
// com o motivo, e nunca se devolve informação de recursos inacessíveis. Servidor "auto" = o escalonador escolhe;
// um servidor indicado tem de estar emparelhado e ser do utilizador (ou o utilizador ser administrador) — a mesma regra
// com que as tarefas são aceites; offline ou em manutenção fica no contexto, mas assinalado (as tarefas esperam por ele).

const AI_CX_ACTIONS = ['ctx_get', 'ctx_save'];
const AI_CX_GET = ['ctx_get'];
const AI_CX_ONLINE_SECS = 90;

function ai_cx_schema(PDO $pdo): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_user_prefs (user_id INT NOT NULL, k TEXT NOT NULL, v TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (user_id, k))");
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_user_prefs (user_id INT NOT NULL, k VARCHAR(40) NOT NULL, v TEXT NOT NULL, updated_at DATETIME NOT NULL,
                PRIMARY KEY (user_id, k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function ai_cx_pref(PDO $pdo, int $uid, string $k): ?array {
    $r = ai_pj_row($pdo, "SELECT v FROM aiimg_user_prefs WHERE user_id=? AND k=?", [$uid, $k]);
    return $r ? (json_decode($r['v'], true) ?: null) : null;
}
function ai_cx_set_pref(PDO $pdo, int $uid, string $k, array $v): void {
    $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR REPLACE' : 'REPLACE';
    $pdo->prepare("$sql INTO aiimg_user_prefs (user_id, k, v, updated_at) VALUES (?,?,?,?)")->execute([$uid, $k, json_encode($v, JSON_UNESCAPED_UNICODE), ai_pj_now()]);
}
// Pedido → {project_id, dataset_id, version_id, server} (inteiros ou null; server 'auto' ou id)
function ai_cx_input(array $in): array {
    $id = fn($v) => is_numeric($v) && (int)$v > 0 ? (int)$v : null;
    $srv = $in['server'] ?? 'auto';
    return ['project_id' => $id($in['project_id'] ?? null), 'dataset_id' => $id($in['dataset_id'] ?? null), 'version_id' => $id($in['version_id'] ?? null),
            'server' => is_numeric($srv) && (int)$srv > 0 ? (int)$srv : 'auto'];
}
// Datasets que se vêem a partir de um projecto: os dele e os partilhados com ele
function ai_cx_datasets(PDO $pdo, int $pid): array {
    $st = $pdo->prepare("SELECT d.id, d.name, d.project_id, d.modality, 'home' AS via FROM aiimg_datasets d WHERE d.project_id=?
                         UNION SELECT d.id, d.name, d.project_id, d.modality, 'shared' AS via FROM aiimg_datasets d JOIN aiimg_project_refs r ON r.asset_id=d.asset_id AND r.mode='shared'
                         WHERE r.project_id=? AND d.project_id<>? ORDER BY name");
    $st->execute([$pid, $pid, $pid]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['id']] = ['id' => (int)$r['id'], 'name' => $r['name'], 'modality' => $r['modality'], 'shared' => $r['via'] === 'shared',
                                                                          'aggregate' => function_exists('ai_agg_is') && ai_agg_is($pdo, (int)$r['id'])];
    return $o;
}
function ai_cx_versions(PDO $pdo, int $did): array {
    $st = $pdo->prepare("SELECT id, number, status, item_count, published_at FROM aiimg_ds_versions WHERE dataset_id=? ORDER BY number IS NULL DESC, number DESC");
    $st->execute([$did]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) $o[(int)$v['id']] = ['id' => (int)$v['id'], 'number' => $v['number'] === null ? null : (int)$v['number'], 'status' => $v['status'],
                                                                         'items' => $v['item_count'] === null ? null : (int)$v['item_count']];
    return $o;
}
// Servidores onde o utilizador pode mandar correr tarefas (os seus; todos se for administrador), com a disponibilidade
function ai_cx_servers(PDO $pdo, int $uid, bool $isAdmin, ?int $now = null): array {
    $now = $now ?? time();
    $st = $pdo->prepare("SELECT id, name, owner_id, token_hash, last_seen, maintenance, runtime_json FROM aiimg_servers WHERE token_hash IS NOT NULL" . ($isAdmin ? '' : ' AND owner_id=?') . " ORDER BY name");
    $st->execute($isAdmin ? [] : [$uid]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $online = $s['last_seen'] && $now - strtotime($s['last_seen']) < AI_CX_ONLINE_SECS;
        $plugins = array_values(array_filter(array_column((json_decode((string)$s['runtime_json'], true) ?: [])['plugins'] ?? [], 'id'), 'is_string'));
        $o[(int)$s['id']] = ['id' => (int)$s['id'], 'name' => $s['name'], 'online' => $online, 'maintenance' => (bool)(int)$s['maintenance'], 'mine' => (int)$s['owner_id'] === $uid,
                             'available' => $online && !(int)$s['maintenance'], 'plugins' => $plugins];
    }
    return $o;
}
// Valida o contexto pedido: devolve o contexto efectivo (só o que o utilizador pode usar), as opções de cada selector e os avisos
function ai_cx_resolve(PDO $pdo, array $want, int $uid, bool $isAdmin, ?int $now = null): array {
    $w = ai_cx_input($want);
    $issues = [];
    $vis = ai_pj_visible($pdo, $uid, $isAdmin);
    $projects = [];
    foreach ($vis as $pid => [$p, $role]) $projects[] = ['id' => $pid, 'name' => $p['name'], 'role' => $role, 'archived' => $p['status'] === 'archived'];
    $pid = $w['project_id'];
    if ($pid !== null && !isset($vis[$pid])) { $issues[] = ['field' => 'project', 'msg' => 'O projecto indicado não existe ou já não tens acesso a ele']; $pid = null; }
    // só o dataset indicado (de um link): o projecto é o de origem, se o vir, ou um com que está partilhado
    if ($pid === null && $w['dataset_id'] !== null) {
        $d = ai_pj_row($pdo, "SELECT project_id, asset_id FROM aiimg_datasets WHERE id=?", [$w['dataset_id']]);
        if ($d && isset($vis[(int)$d['project_id']])) $pid = (int)$d['project_id'];
        elseif ($d && $d['asset_id']) {
            $st = $pdo->prepare("SELECT project_id FROM aiimg_project_refs WHERE asset_id=? AND mode='shared' ORDER BY project_id");
            $st->execute([(int)$d['asset_id']]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) if (isset($vis[(int)$x])) { $pid = (int)$x; break; }
        }
    }
    $datasets = $pid !== null ? ai_cx_datasets($pdo, $pid) : [];
    $did = $w['dataset_id'];
    if ($did !== null && !isset($datasets[$did])) { $issues[] = ['field' => 'dataset', 'msg' => $pid === null ? 'O dataset indicado não existe ou não tens acesso a ele' : 'O dataset indicado não existe, não é deste projecto ou não está partilhado com ele']; $did = null; }
    $versions = $did !== null ? ai_cx_versions($pdo, $did) : [];
    $vid = $w['version_id'];
    if ($vid !== null && $did === null) $vid = null;   // sem dataset (recusado ou não indicado) não há versão
    elseif ($vid !== null && !isset($versions[$vid])) { $issues[] = ['field' => 'version', 'msg' => 'A versão indicada não existe neste dataset']; $vid = null; }
    if ($vid === null && $versions) {   // por omissão a última publicada (senão a de trabalho)
        foreach ($versions as $v) if ($v['status'] === 'published') { $vid = $v['id']; break; }
        $vid = $vid ?? array_key_first($versions);
    }
    $servers = ai_cx_servers($pdo, $uid, $isAdmin, $now);
    $srv = $w['server'];
    if ($srv !== 'auto' && !isset($servers[$srv])) { $issues[] = ['field' => 'server', 'msg' => 'O servidor indicado não existe, não está emparelhado ou não é teu: escolha automática']; $srv = 'auto'; }
    elseif ($srv !== 'auto' && !$servers[$srv]['available'])
        $issues[] = ['field' => 'server', 'level' => 'warning', 'msg' => 'O servidor ' . $servers[$srv]['name'] . ($servers[$srv]['maintenance'] ? ' está em manutenção' : ' está offline') . ': as tarefas ficam à espera dele'];
    $proj = $pid !== null ? $vis[$pid] : null;
    return ['context' => ['project_id' => $pid, 'dataset_id' => $did, 'version_id' => $vid, 'server' => $srv],
            'project' => $proj ? ['id' => $pid, 'name' => $proj[0]['name'], 'role' => $proj[1], 'archived' => $proj[0]['status'] === 'archived'] : null,
            'dataset' => $did !== null ? $datasets[$did] : null, 'version' => $vid !== null ? $versions[$vid] : null, 'server' => $srv !== 'auto' ? $servers[$srv] : null,
            'options' => ['projects' => $projects, 'datasets' => array_values($datasets), 'versions' => array_values($versions), 'servers' => array_values($servers)],
            'issues' => $issues];
}

function ai_cx_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $in, array $get): array {
    if (!in_array($action, AI_CX_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    if ($action === 'ctx_get') {   // ?project_id&dataset_id&version_id&server (do URL) — senão o guardado
        $fromUrl = array_intersect_key($get, ['project_id' => 1, 'dataset_id' => 1, 'version_id' => 1, 'server' => 1]);
        $saved = ai_cx_pref($pdo, $uid, 'context');
        $r = ai_cx_resolve($pdo, $fromUrl ?: ($saved ?? []), $uid, $isAdmin);
        return $r + ['source' => $fromUrl ? 'url' : ($saved ? 'saved' : 'default'), 'saved' => $saved];
    }
    if ($action === 'ctx_save') {   // grava só o que passou a validação
        $r = ai_cx_resolve($pdo, (array)($in['context'] ?? $in), $uid, $isAdmin);
        ai_cx_set_pref($pdo, $uid, 'context', $r['context']);
        return $r + ['ok' => true];
    }
    ai_pj_fail(400, 'Acção desconhecida');
    return [];
}
