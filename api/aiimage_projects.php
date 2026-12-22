<?php
// api/aiimage_projects.php — AI Image → Projects: projectos com proprietário, colaboradores e papéis, permissões por
// projecto, etiquetas e referências para datasets, modelos, pipelines e experiências; histórico de auditoria.
// Chamado por api/aiimage.php (depois da autenticação por sessão do PK) através de ai_pj_api(); sem sessão nem
// $_GET/$_POST aqui. SQL portável (MySQL e SQLite) para os testes correrem sem MySQL: tests/aiimage/test_projects.php.
//
// Princípios:
//   • Utilizadores e autenticação são os do PK: user_id da sessão, nomes de user_tokens, administradores de
//     admin_users (ver api/aiimage.php). Não há contas próprias.
//   • Papéis: administrador (admin do PK: todos os projectos, todos os direitos), proprietário (um por projecto, todos
//     os direitos), e por projecto gestor, investigador, anotador e consulta (aiimg_project_members).
//   • Cada papel dá um conjunto de capacidades (AI_PJ_DEFAULT_PERMS). Os gestores podem ajustar, por projecto, só as
//     capacidades de AI_PJ_TUNABLE para investigador/anotador/consulta (aiimg_projects.perms_json guarda as
//     diferenças). Gerir membros/permissões, apagar e transferir nunca se dão a esses papéis.
//   • Projecto público (aiimg_projects.public_role = 'researcher'): qualquer utilizador do PK tem pelo menos o papel de
//     investigador, sem linha em aiimg_project_members; quem tiver um papel superior mantém-no. Só quem gere
//     colaboradores o liga ou desliga (ou quem cria o projecto).
//   • Tudo é verificado aqui, no servidor (ai_pj_need); a interface só esconde botões. Quem não pertence a um
//     projecto recebe 404 (não fica a saber que existe). As recusas ficam no histórico (acção "denied").
//   • Datasets, modelos, pipelines e experiências são registos (aiimg_assets) que apontam para objectos/prefixos do
//     MinIO (bucket + chave); um registo pertence a um projecto de origem e pode ser partilhado com outros projectos
//     (aiimg_project_refs, modo "shared") — partilhar é só mais uma referência: nenhum ficheiro é copiado.
//     Apagar um projecto ou retirar uma referência apaga só registos; os ficheiros no MinIO nunca são apagados.
//   • Projecto arquivado = só leitura (ver, histórico, reactivar, transferir, apagar).
//   • O acesso aos ficheiros no MinIO continua a ser o da página Storage (permissões por bucket).

require_once __DIR__ . '/aiimage_store.php';   // AI_ST_BUCKETS, ai_st_key_problem

const AI_PJ_ROLES = ['manager' => 'Gestor', 'researcher' => 'Investigador', 'annotator' => 'Anotador', 'viewer' => 'Consulta'];
const AI_PJ_ROLE_LABELS = ['admin' => 'Administrador', 'owner' => 'Proprietário'] + AI_PJ_ROLES;
const AI_PJ_CAPS = [
    'view'           => 'ver o projecto, os colaboradores e as referências',
    'annotate'       => 'anotar imagens dos datasets do projecto',
    'review'         => 'validar e rejeitar anotações (incluindo propostas automáticas)',
    'run'            => 'lançar pipelines, treinos e experiências do projecto',
    'edit_refs'      => 'acrescentar, alterar e retirar datasets, modelos, pipelines e experiências',
    'publish'        => 'publicar versões imutáveis dos datasets do projecto',
    'share'          => 'partilhar datasets e modelos deste projecto com outros projectos',
    'view_audit'     => 'ver o histórico de auditoria do projecto',
    'edit_meta'      => 'alterar o nome, a descrição e as etiquetas',
    'manage_members' => 'gerir colaboradores e papéis',
    'manage_perms'   => 'alterar as permissões dos papéis',
    'archive'        => 'arquivar e reactivar o projecto',
    'transfer'       => 'transferir o projecto para outro proprietário',
    'delete'         => 'apagar o projecto (só os registos; os ficheiros ficam)',
];
const AI_PJ_DEFAULT_PERMS = [
    'manager'    => ['view', 'annotate', 'review', 'run', 'edit_refs', 'publish', 'share', 'view_audit', 'edit_meta', 'manage_members', 'manage_perms', 'archive'],
    'researcher' => ['view', 'annotate', 'review', 'run', 'edit_refs'],
    'annotator'  => ['view', 'annotate'],
    'viewer'     => ['view'],
];
const AI_PJ_TUNABLE = ['annotate', 'review', 'run', 'edit_refs', 'publish', 'share', 'view_audit'];   // ajustáveis por projecto…
const AI_PJ_TUNABLE_ROLES = ['researcher', 'annotator', 'viewer'];                // …só para estes papéis
const AI_PJ_ARCHIVED_CAPS = ['view', 'view_audit', 'archive', 'transfer', 'delete'];
// tipo => [rótulo, bucket onde ficam os ficheiros, localização obrigatória, partilhável entre projectos]
const AI_PJ_KINDS = [
    'dataset'    => ['Datasets', 'ai-datasets', true, true],
    'model'      => ['Modelos', 'ai-models', true, true],
    'pipeline'   => ['Pipelines', 'ai-experiments', false, false],
    'experiment' => ['Experiências', 'ai-experiments', false, false],
];
const AI_PJ_ACTIONS = ['projects', 'project_get', 'project_save', 'project_archive', 'project_delete', 'project_owner', 'project_member',
                       'project_perms', 'project_audit', 'asset_save', 'asset_share', 'asset_unlink', 'audit'];
const AI_PJ_GET = ['projects', 'project_get', 'project_audit', 'audit'];

class AiPjError extends Exception {}
function ai_pj_fail(int $code, string $msg): void { throw new AiPjError($msg, $code); }
function ai_pj_now(): string { return date('Y-m-d H:i:s'); }

// ── validação (puras) ──
function ai_pj_text($v, int $max, bool $multiline = false): string {
    if (!is_scalar($v)) return '';
    $s = str_replace("\r\n", "\n", trim((string)$v));
    $s = preg_replace($multiline ? '/[\x00-\x09\x0b-\x1f\x7f]/u' : '/[\x00-\x1f\x7f]/u', '', $s) ?? '';   // UTF-8 inválido → ''
    return mb_substr($s, 0, $max);
}
function ai_pj_name($v, int $max = 100): array {
    $n = ai_pj_text($v, $max + 1);
    if ($n === '') return [null, 'O nome é obrigatório'];
    if (mb_strlen($n) > $max) return [null, "O nome tem no máximo $max caracteres"];
    return [$n, null];
}
// "visão, GPU" ou ["visão", "GPU"] → lista sem repetidos (sem distinguir maiúsculas), máx. 20 de 40 caracteres
function ai_pj_tags($v): array {
    $list = is_array($v) ? $v : preg_split('/[,;\n]+/', is_scalar($v) ? (string)$v : '');
    $out = [];
    foreach ($list as $t) {
        $t = ai_pj_text($t, 41);
        if ($t === '') continue;
        if (mb_strlen($t) > 40 || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} _.+#\-]*$/u', $t)) return [null, 'Etiqueta inválida: ' . mb_substr($t, 0, 40) . ' (letras, números, espaço, _ . + # -; até 40)'];
        $out[mb_strtolower($t)] = $t;
    }
    if (count($out) > 20) return [null, 'No máximo 20 etiquetas'];
    return [array_values($out), null];
}
// Matriz completa papel => [capacidades] a partir das diferenças guardadas no projecto
function ai_pj_perms(?string $json): array {
    $m = AI_PJ_DEFAULT_PERMS;
    $ov = $json ? json_decode($json, true) : null;
    if (is_array($ov)) foreach (AI_PJ_TUNABLE_ROLES as $r) foreach (AI_PJ_TUNABLE as $c) {
        if (!is_bool($ov[$r][$c] ?? null)) continue;
        $m[$r] = $ov[$r][$c] ? array_merge($m[$r], [$c]) : array_diff($m[$r], [$c]);
    }
    foreach ($m as $r => $caps) $m[$r] = array_values(array_intersect(array_keys(AI_PJ_CAPS), $caps));   // ordem canónica
    return $m;
}
// Pedido {papel: {capacidade: bool}} → [diferenças para guardar ([] = as de omissão), erro]
function ai_pj_perms_input($in): array {
    if (!is_array($in)) return [null, 'Permissões em falta'];
    $ov = [];
    foreach ($in as $r => $caps) {
        if (!isset(AI_PJ_ROLES[$r]) || !is_array($caps)) return [null, 'Papel desconhecido: ' . mb_substr((string)$r, 0, 30)];
        foreach ($caps as $c => $on) {
            if (!isset(AI_PJ_CAPS[$c]) || !is_bool($on)) return [null, 'Capacidade desconhecida: ' . mb_substr((string)$c, 0, 30)];
            $def = in_array($c, AI_PJ_DEFAULT_PERMS[$r], true);
            if ($on === $def) continue;
            if (!in_array($r, AI_PJ_TUNABLE_ROLES, true) || !in_array($c, AI_PJ_TUNABLE, true))
                return [null, 'Não se pode alterar "' . AI_PJ_CAPS[$c] . '" para ' . AI_PJ_ROLES[$r]];
            $ov[$r][$c] = $on;
        }
    }
    return [$ov, null];
}
function ai_pj_is_public(array $p): bool { return ($p['public_role'] ?? null) === 'researcher'; }
// Papel efectivo de um utilizador num projecto (null = não pertence)
function ai_pj_role(array $p, int $uid, bool $isAdmin, ?string $member): ?string {
    if ($isAdmin) return 'admin';
    if ($uid && (int)$p['owner_id'] === $uid) return 'owner';
    if ($uid > 0 && ai_pj_is_public($p) && $member !== 'manager') return 'researcher';
    return $member !== null && isset(AI_PJ_ROLES[$member]) ? $member : null;
}
function ai_pj_caps(?string $role, array $matrix, bool $archived): array {
    if ($role === null) return [];
    $caps = in_array($role, ['admin', 'owner'], true) ? array_keys(AI_PJ_CAPS) : ($matrix[$role] ?? []);
    return $archived ? array_values(array_intersect($caps, AI_PJ_ARCHIVED_CAPS)) : $caps;
}
// Localização no MinIO: chave de um objecto ou prefixo terminado em "/" (datasets em várias partes)
function ai_pj_location(string $kind, $bucket, $key): array {
    $b = AI_PJ_KINDS[$kind][1];
    $key = is_scalar($key) ? trim((string)$key) : '';
    $bucket = is_scalar($bucket) ? trim((string)$bucket) : '';
    if ($key === '') return AI_PJ_KINDS[$kind][2] ? [null, null, 'Indica a localização no MinIO (chave ou prefixo em ' . $b . ')'] : [null, null, null];
    if ($bucket !== '' && $bucket !== $b) return [null, null, AI_PJ_KINDS[$kind][0] . " ficam no bucket $b"];
    $prob = ai_st_key_problem($b, str_ends_with($key, '/') ? substr($key, 0, -1) : $key);
    return $prob ? [null, null, 'Localização inválida: ' . $prob] : [$b, $key, null];
}
function ai_pj_asset_input(array $in, ?array $old): array {
    $kind = $old ? $old['kind'] : (string)($in['kind'] ?? '');
    if (!isset(AI_PJ_KINDS[$kind])) return [null, 'Tipo desconhecido (dataset, model, pipeline ou experiment)'];
    [$name, $e] = ai_pj_name($in['name'] ?? '', 120);
    if ($e) return [null, $e];
    $ver = ai_pj_text($in['version'] ?? '', 41);
    if ($ver !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._+\-]{0,39}$/', $ver)) return [null, 'Versão inválida (ex.: 1.2.0, v3, 2026-12)'];
    [$b, $k, $e] = ai_pj_location($kind, $in['bucket'] ?? '', $in['key'] ?? '');
    if ($e) return [null, $e];
    return [['kind' => $kind, 'name' => $name, 'version' => $ver, 'description' => ai_pj_text($in['description'] ?? '', 2000, true), 'bucket' => $b, 'okey' => $k], null];
}

// ── base de dados ──
function ai_pj_schema(PDO $pdo): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {   // testes
        foreach ([
            "CREATE TABLE IF NOT EXISTS aiimg_projects (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE COLLATE NOCASE, description TEXT NULL,
                owner_id INT NOT NULL, tags_json TEXT NULL, perms_json TEXT NULL, public_role TEXT NULL, status TEXT NOT NULL DEFAULT 'active', created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS aiimg_project_members (project_id INT NOT NULL, user_id INT NOT NULL, role TEXT NOT NULL, added_by INT NULL, added_at TEXT NOT NULL, PRIMARY KEY (project_id, user_id))",
            "CREATE TABLE IF NOT EXISTS aiimg_assets (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, name TEXT NOT NULL, version TEXT NOT NULL DEFAULT '', description TEXT NULL,
                bucket TEXT NULL, okey TEXT NULL, sha256 TEXT NULL, size INT NULL, home_project_id INT NOT NULL, created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                UNIQUE (home_project_id, kind, name, version))",
            "CREATE TABLE IF NOT EXISTS aiimg_project_refs (project_id INT NOT NULL, asset_id INT NOT NULL, mode TEXT NOT NULL, added_by INT NULL, added_at TEXT NOT NULL, PRIMARY KEY (project_id, asset_id))",
            "CREATE TABLE IF NOT EXISTS aiimg_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT NOT NULL, user_id INT NULL, project_id INT NULL, action TEXT NOT NULL, target TEXT NULL, detail TEXT NULL, ok INT NOT NULL DEFAULT 1, ip TEXT NULL)",
        ] as $q) $pdo->exec($q);
        return;
    }
    $o = "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_projects (
        id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, description TEXT NULL, owner_id INT NOT NULL,
        tags_json TEXT NULL, perms_json TEXT NULL, status ENUM('active','archived') NOT NULL DEFAULT 'active',
        created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
        public_role VARCHAR(20) NULL,
        UNIQUE KEY uk_name (name), INDEX idx_owner (owner_id)) $o");
    if (!$pdo->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='aiimg_projects' AND COLUMN_NAME='public_role'")->fetchColumn())   // schema 35
        $pdo->exec("ALTER TABLE aiimg_projects ADD COLUMN public_role VARCHAR(20) NULL");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_project_members (
        project_id INT NOT NULL, user_id INT NOT NULL, role ENUM('manager','researcher','annotator','viewer') NOT NULL,
        added_by INT NULL, added_at DATETIME NOT NULL, PRIMARY KEY (project_id, user_id), INDEX idx_user (user_id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_assets (
        id INT AUTO_INCREMENT PRIMARY KEY, kind ENUM('dataset','model','pipeline','experiment') NOT NULL, name VARCHAR(120) NOT NULL,
        version VARCHAR(40) NOT NULL DEFAULT '', description TEXT NULL, bucket VARCHAR(63) NULL, okey VARCHAR(1024) NULL,
        sha256 CHAR(64) NULL, size BIGINT NULL, home_project_id INT NOT NULL, created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
        UNIQUE KEY uk_name (home_project_id, kind, name, version)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_project_refs (
        project_id INT NOT NULL, asset_id INT NOT NULL, mode ENUM('home','shared') NOT NULL, added_by INT NULL, added_at DATETIME NOT NULL,
        PRIMARY KEY (project_id, asset_id), INDEX idx_asset (asset_id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_audit (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, at DATETIME NOT NULL, user_id INT NULL, project_id INT NULL, action VARCHAR(40) NOT NULL,
        target VARCHAR(160) NULL, detail TEXT NULL, ok TINYINT NOT NULL DEFAULT 1, ip VARCHAR(45) NULL,
        INDEX idx_proj (project_id, id), INDEX idx_at (at)) $o");
}
// Histórico de auditoria (também usado por outras partes do AI Image: project_id = null)
function ai_pj_audit(PDO $pdo, int $uid, ?int $pid, string $action, string $target = '', $detail = null, bool $ok = true): void {
    $d = $detail === null ? null : mb_substr(json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 0, 4000);
    $pdo->prepare("INSERT INTO aiimg_audit (at, user_id, project_id, action, target, detail, ok, ip) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([ai_pj_now(), $uid ?: null, $pid, mb_substr($action, 0, 40), mb_substr($target, 0, 160), $d, $ok ? 1 : 0,
                   substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null]);
}
function ai_pj_row(PDO $pdo, string $sql, array $args): ?array {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}
// Projecto + papel e capacidades do utilizador. Quem não pertence recebe 404.
function ai_pj_ctx(PDO $pdo, int $pid, int $uid, bool $isAdmin): array {
    $p = $pid > 0 ? ai_pj_row($pdo, "SELECT * FROM aiimg_projects WHERE id=?", [$pid]) : null;
    $m = $p ? ai_pj_row($pdo, "SELECT role FROM aiimg_project_members WHERE project_id=? AND user_id=?", [$pid, $uid]) : null;
    $role = $p ? ai_pj_role($p, $uid, $isAdmin, $m['role'] ?? null) : null;
    if ($role === null) ai_pj_fail(404, 'Projecto não encontrado');
    $matrix = ai_pj_perms($p['perms_json']);
    return ['p' => $p, 'id' => (int)$p['id'], 'role' => $role, 'matrix' => $matrix, 'caps' => ai_pj_caps($role, $matrix, $p['status'] === 'archived')];
}
function ai_pj_ctx_or_null(PDO $pdo, int $pid, int $uid, bool $isAdmin): ?array {
    try { return ai_pj_ctx($pdo, $pid, $uid, $isAdmin); } catch (AiPjError $e) { return null; }
}
function ai_pj_can(array $ctx, string $cap): bool { return in_array($cap, $ctx['caps'], true); }
function ai_pj_need(PDO $pdo, array $ctx, string $cap, int $uid, string $action): void {
    if (ai_pj_can($ctx, $cap)) return;
    ai_pj_audit($pdo, $uid, $ctx['id'], 'denied', $action, ['cap' => $cap, 'role' => $ctx['role']], false);
    $arch = $ctx['p']['status'] === 'archived' && in_array($cap, ai_pj_caps($ctx['role'], $ctx['matrix'], false), true);
    ai_pj_fail(403, 'Sem permissão: ' . ($arch ? 'o projecto está arquivado (só leitura)' : 'o papel ' . AI_PJ_ROLE_LABELS[$ctx['role']] . ' não permite ' . AI_PJ_CAPS[$cap]));
}
// Projectos que o utilizador vê: [id => [linha, papel]]
function ai_pj_visible(PDO $pdo, int $uid, bool $isAdmin): array {
    $mine = [];
    $st = $pdo->prepare("SELECT project_id, role FROM aiimg_project_members WHERE user_id=?");
    $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mine[(int)$r['project_id']] = $r['role'];
    $out = [];
    foreach ($pdo->query("SELECT * FROM aiimg_projects ORDER BY status, name")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $role = ai_pj_role($p, $uid, $isAdmin, $mine[(int)$p['id']] ?? null);
        if ($role !== null) $out[(int)$p['id']] = [$p, $role];
    }
    return $out;
}
function ai_pj_public(array $p, string $role, array $caps, callable $uname): array {
    return ['id' => (int)$p['id'], 'name' => $p['name'], 'description' => (string)$p['description'], 'owner_id' => (int)$p['owner_id'],
            'owner' => $uname($p['owner_id']), 'tags' => json_decode((string)$p['tags_json'], true) ?: [], 'status' => $p['status'], 'public' => ai_pj_is_public($p),
            'role' => $role, 'role_label' => AI_PJ_ROLE_LABELS[$role], 'caps' => $caps, 'created_at' => $p['created_at'], 'updated_at' => $p['updated_at']];
}
function ai_pj_audit_public(array $r, callable $uname, array $pnames, bool $isAdmin): array {
    return ['id' => (int)$r['id'], 'at' => $r['at'], 'user_id' => $r['user_id'] === null ? null : (int)$r['user_id'], 'user' => $r['user_id'] === null ? '' : $uname($r['user_id']),
            'project_id' => $r['project_id'] === null ? null : (int)$r['project_id'], 'project' => $r['project_id'] === null ? null : ($pnames[(int)$r['project_id']] ?? null),
            'action' => $r['action'], 'target' => (string)$r['target'], 'detail' => $r['detail'] === null ? null : json_decode($r['detail'], true),
            'ok' => (bool)(int)$r['ok']] + ($isAdmin ? ['ip' => $r['ip']] : []);
}
function ai_pj_touch(PDO $pdo, int $pid): void { $pdo->prepare("UPDATE aiimg_projects SET updated_at=? WHERE id=?")->execute([ai_pj_now(), $pid]); }
// SHA-256 e tamanho do índice do Storage, se a chave for um objecto já registado
function ai_pj_store_info(PDO $pdo, ?string $bucket, ?string $key): array {
    if (!$bucket || !$key || str_ends_with($key, '/')) return [null, null];
    try { $r = ai_pj_row($pdo, "SELECT sha256, size FROM aiimg_store_objects WHERE bucket=? AND key_hash=?", [$bucket, hash('sha256', $key)]); }
    catch (PDOException $e) { $r = null; }
    return $r ? [$r['sha256'], (int)$r['size']] : [null, null];
}

// ── API (web; sessão já verificada) ──
function ai_pj_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get): array {
    if (!in_array($action, AI_PJ_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $uname = fn($id) => $names[(int)$id] ?? ('user' . (int)$id);
    $user = function ($id) use ($names): int {
        $id = (int)$id;
        if (!isset($names[$id])) ai_pj_fail(404, 'Utilizador do PK desconhecido');
        return $id;
    };
    $now = ai_pj_now();
    switch ($action) {
    case 'projects': {
        $vis = ai_pj_visible($pdo, $uid, $isAdmin);
        $cnt = [];
        foreach ($pdo->query("SELECT project_id, COUNT(*) AS n FROM aiimg_project_members GROUP BY project_id")->fetchAll(PDO::FETCH_ASSOC) as $r) $cnt[(int)$r['project_id']]['members'] = (int)$r['n'];
        foreach ($pdo->query("SELECT r.project_id, a.kind, COUNT(*) AS n FROM aiimg_project_refs r JOIN aiimg_assets a ON a.id=r.asset_id GROUP BY r.project_id, a.kind")->fetchAll(PDO::FETCH_ASSOC) as $r)
            $cnt[(int)$r['project_id']][$r['kind']] = (int)$r['n'];
        $out = [];
        foreach ($vis as $id => [$p, $role]) {
            $c = $cnt[$id] ?? [];
            $out[] = ai_pj_public($p, $role, ai_pj_caps($role, ai_pj_perms($p['perms_json']), $p['status'] === 'archived'), $uname)
                   + ['counts' => ['members' => ($c['members'] ?? 0) + 1] + array_map(fn($k) => $c[$k] ?? 0, array_combine(array_keys(AI_PJ_KINDS), array_keys(AI_PJ_KINDS)))];
        }
        return ['projects' => $out, 'is_admin' => $isAdmin, 'roles' => AI_PJ_ROLES, 'role_labels' => AI_PJ_ROLE_LABELS, 'caps' => AI_PJ_CAPS,
                'kinds' => array_map(fn($k) => ['label' => $k[0], 'bucket' => $k[1], 'location_required' => $k[2], 'shareable' => $k[3]], AI_PJ_KINDS)];
    }
    case 'project_get': {
        $c = ai_pj_ctx($pdo, (int)($get['id'] ?? 0), $uid, $isAdmin);
        $pid = $c['id'];
        $st = $pdo->prepare("SELECT user_id, role, added_by, added_at FROM aiimg_project_members WHERE project_id=? ORDER BY user_id");
        $st->execute([$pid]);
        $members = array_map(fn($m) => ['user_id' => (int)$m['user_id'], 'user' => $uname($m['user_id']), 'role' => $m['role'], 'role_label' => AI_PJ_ROLES[$m['role']] ?? $m['role'],
                                        'added_at' => $m['added_at'], 'added_by' => $m['added_by'] === null ? '' : $uname($m['added_by'])], $st->fetchAll(PDO::FETCH_ASSOC));
        $st = $pdo->prepare("SELECT a.*, r.mode, r.added_at AS linked_at, r.added_by AS linked_by, p.name AS home_name
                             FROM aiimg_project_refs r JOIN aiimg_assets a ON a.id=r.asset_id JOIN aiimg_projects p ON p.id=a.home_project_id
                             WHERE r.project_id=? ORDER BY a.kind, a.name, a.version");
        $st->execute([$pid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $shared = [];
        if ($ids = array_map(fn($a) => (int)$a['id'], array_filter($rows, fn($a) => $a['mode'] === 'home'))) {
            foreach ($pdo->query("SELECT r.asset_id, p.id, p.name FROM aiimg_project_refs r JOIN aiimg_projects p ON p.id=r.project_id
                                  WHERE r.mode='shared' AND r.asset_id IN (" . implode(',', $ids) . ") ORDER BY p.name")->fetchAll(PDO::FETCH_ASSOC) as $r)
                $shared[(int)$r['asset_id']][] = ['id' => (int)$r['id'], 'name' => $r['name']];
        }
        $canShare = ai_pj_can($c, 'share');
        $assets = array_map(function ($a) use ($shared, $canShare, $uname) {
            $sw = $shared[(int)$a['id']] ?? [];
            return ['id' => (int)$a['id'], 'kind' => $a['kind'], 'name' => $a['name'], 'version' => (string)$a['version'], 'description' => (string)$a['description'],
                    'bucket' => $a['bucket'], 'key' => $a['okey'], 'sha256' => $a['sha256'], 'size' => $a['size'] === null ? null : (int)$a['size'],
                    'mode' => $a['mode'], 'home_project_id' => (int)$a['home_project_id'], 'home' => $a['home_name'],
                    'shared_count' => count($sw), 'shared_with' => $canShare && $a['mode'] === 'home' ? $sw : null,
                    'created_by' => $a['created_by'] === null ? '' : $uname($a['created_by']), 'created_at' => $a['created_at'],
                    'linked_at' => $a['linked_at'], 'linked_by' => $a['linked_by'] === null ? '' : $uname($a['linked_by'])];
        }, $rows);
        $targets = [];
        if ($canShare) foreach (ai_pj_visible($pdo, $uid, $isAdmin) as $id => [$p, $role])
            if ($id !== $pid && in_array('edit_refs', ai_pj_caps($role, ai_pj_perms($p['perms_json']), $p['status'] === 'archived'), true)) $targets[] = ['id' => $id, 'name' => $p['name'], 'public' => ai_pj_is_public($p)];
        $users = [];
        if (ai_pj_can($c, 'manage_members') || ai_pj_can($c, 'transfer')) {
            foreach ($names as $id => $n) $users[] = ['id' => (int)$id, 'name' => $n];
            usort($users, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        }
        return ['project' => ai_pj_public($c['p'], $c['role'], $c['caps'], $uname), 'members' => $members, 'assets' => $assets,
                'me' => $uid, 'perms' => $c['matrix'], 'tunable' => ['roles' => AI_PJ_TUNABLE_ROLES, 'caps' => AI_PJ_TUNABLE], 'share_targets' => $targets, 'users' => $users];
    }
    case 'project_save': {
        [$name, $e] = ai_pj_name($in['name'] ?? '');
        if ($e) ai_pj_fail(422, $e);
        [$tags, $e] = ai_pj_tags($in['tags'] ?? []);
        if ($e) ai_pj_fail(422, $e);
        $desc = ai_pj_text($in['description'] ?? '', 4000, true);
        $pid = (int)($in['id'] ?? 0);
        $c = $pid ? ai_pj_ctx($pdo, $pid, $uid, $isAdmin) : null;
        if ($c) ai_pj_need($pdo, $c, 'edit_meta', $uid, 'project_save');
        if (isset($in['public']) && !is_bool($in['public'])) ai_pj_fail(422, 'public: true ou false');
        $was = $c && ai_pj_is_public($c['p']);
        $pub = $in['public'] ?? $was;   // omitido = não muda (novo: privado)
        if ($c && $pub !== $was) ai_pj_need($pdo, $c, 'manage_members', $uid, 'project_save');
        if (ai_pj_row($pdo, "SELECT id FROM aiimg_projects WHERE LOWER(name)=LOWER(?) AND id<>?", [$name, $pid])) ai_pj_fail(409, 'Já existe um projecto com esse nome');
        $tj = $tags ? json_encode($tags, JSON_UNESCAPED_UNICODE) : null;
        if (!$c) {
            $pdo->prepare("INSERT INTO aiimg_projects (name, description, owner_id, tags_json, perms_json, public_role, status, created_by, created_at, updated_at) VALUES (?,?,?,?,NULL,?,'active',?,?,?)")
                ->execute([$name, $desc, $uid, $tj, $pub ? 'researcher' : null, $uid, $now, $now]);
            $pid = (int)$pdo->lastInsertId();
            ai_pj_audit($pdo, $uid, $pid, 'project.create', "project:$pid", ['name' => $name, 'tags' => $tags, 'public' => $pub]);
            return ['ok' => true, 'id' => $pid];
        }
        $old = $c['p'];
        $chg = [];
        if ($old['name'] !== $name) $chg['name'] = [$old['name'], $name];
        if ((string)$old['description'] !== $desc) $chg['description'] = true;
        if ((json_decode((string)$old['tags_json'], true) ?: []) !== $tags) $chg['tags'] = [json_decode((string)$old['tags_json'], true) ?: [], $tags];
        if ($pub !== $was) $chg['public'] = [$was, $pub];
        if ($chg) {
            $pdo->prepare("UPDATE aiimg_projects SET name=?, description=?, tags_json=?, public_role=?, updated_at=? WHERE id=?")->execute([$name, $desc, $tj, $pub ? 'researcher' : null, $now, $pid]);
            ai_pj_audit($pdo, $uid, $pid, 'project.update', "project:$pid", $chg);
        }
        return ['ok' => true, 'id' => $pid, 'changed' => array_keys($chg)];
    }
    case 'project_archive': {
        $c = ai_pj_ctx($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $c, 'archive', $uid, 'project_archive');
        $st = empty($in['archived']) ? 'active' : 'archived';
        if ($st !== $c['p']['status']) {
            $pdo->prepare("UPDATE aiimg_projects SET status=?, updated_at=? WHERE id=?")->execute([$st, $now, $c['id']]);
            ai_pj_audit($pdo, $uid, $c['id'], $st === 'archived' ? 'project.archive' : 'project.unarchive', "project:{$c['id']}");
        }
        return ['ok' => true, 'status' => $st];
    }
    case 'project_delete': {   // só registos; nunca ficheiros do MinIO
        $c = ai_pj_ctx($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $c, 'delete', $uid, 'project_delete');
        $pid = $c['id'];
        if ($c['p']['status'] !== 'archived') ai_pj_fail(409, 'Arquiva o projecto antes de o apagar');
        if ((string)($in['confirm'] ?? '') !== $c['p']['name']) ai_pj_fail(422, 'Escreve o nome do projecto para confirmar');
        $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_project_refs r JOIN aiimg_assets a ON a.id=r.asset_id WHERE a.home_project_id=? AND r.project_id<>?");
        $st->execute([$pid, $pid]);
        if ($n = (int)$st->fetchColumn()) ai_pj_fail(409, "Há $n partilha(s) de datasets/modelos deste projecto com outros projectos: retira-as primeiro");
        $st = $pdo->prepare("SELECT a.id, a.kind, a.name, a.home_project_id FROM aiimg_project_refs r JOIN aiimg_assets a ON a.id=r.asset_id WHERE r.project_id=? AND r.mode='shared'");
        $st->execute([$pid]);
        $in_ = $st->fetchAll(PDO::FETCH_ASSOC);
        $pdo->beginTransaction();
        foreach (["DELETE FROM aiimg_project_refs WHERE project_id=?", "DELETE FROM aiimg_assets WHERE home_project_id=?",
                  "DELETE FROM aiimg_project_members WHERE project_id=?", "DELETE FROM aiimg_projects WHERE id=?"] as $q) $pdo->prepare($q)->execute([$pid]);
        foreach ($in_ as $a) ai_pj_audit($pdo, $uid, (int)$a['home_project_id'], 'asset.unshare', "asset:{$a['id']}", ['name' => $a['name'], 'from_project' => $c['p']['name'], 'why' => 'projecto apagado']);
        ai_pj_audit($pdo, $uid, $pid, 'project.delete', "project:$pid", ['name' => $c['p']['name'], 'files' => 'ficheiros no MinIO intactos']);
        $pdo->commit();
        return ['ok' => true];
    }
    case 'project_owner': {
        $c = ai_pj_ctx($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $c, 'transfer', $uid, 'project_owner');
        $to = $user($in['user_id'] ?? 0);
        $from = (int)$c['p']['owner_id'];
        if ($to === $from) ai_pj_fail(409, 'Esse utilizador já é o proprietário');
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE aiimg_projects SET owner_id=?, updated_at=? WHERE id=?")->execute([$to, $now, $c['id']]);
        $pdo->prepare("DELETE FROM aiimg_project_members WHERE project_id=? AND user_id IN (?,?)")->execute([$c['id'], $to, $from]);
        $pdo->prepare("INSERT INTO aiimg_project_members (project_id, user_id, role, added_by, added_at) VALUES (?,?,'manager',?,?)")->execute([$c['id'], $from, $uid, $now]);
        ai_pj_audit($pdo, $uid, $c['id'], 'project.owner', "user:$to", ['from' => $uname($from), 'to' => $uname($to), 'previous_owner_role' => 'manager']);
        $pdo->commit();
        return ['ok' => true];
    }
    case 'project_member': {   // role vazio = retirar
        $c = ai_pj_ctx($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $c, 'manage_members', $uid, 'project_member');
        $to = $user($in['user_id'] ?? 0);
        $role = (string)($in['role'] ?? '');
        if ($role !== '' && !isset(AI_PJ_ROLES[$role])) ai_pj_fail(422, 'Papel desconhecido (manager, researcher, annotator ou viewer)');
        if ($to === (int)$c['p']['owner_id']) ai_pj_fail(409, 'O proprietário já tem todos os direitos (para o mudar usa "Transferir")');
        if ($to === $uid && !in_array($c['role'], ['admin', 'owner'], true)) {
            ai_pj_audit($pdo, $uid, $c['id'], 'denied', 'project_member', ['why' => 'próprio papel'], false);
            ai_pj_fail(403, 'Não podes alterar o teu próprio papel (pede ao proprietário ou a outro gestor)');
        }
        $old = ai_pj_row($pdo, "SELECT role FROM aiimg_project_members WHERE project_id=? AND user_id=?", [$c['id'], $to])['role'] ?? null;
        if ($old === ($role === '' ? null : $role)) return ['ok' => true, 'changed' => false];
        if ($role === '') {
            $pdo->prepare("DELETE FROM aiimg_project_members WHERE project_id=? AND user_id=?")->execute([$c['id'], $to]);
            ai_pj_audit($pdo, $uid, $c['id'], 'member.remove', "user:$to", ['user' => $uname($to), 'role' => $old]);
        } elseif ($old === null) {
            $pdo->prepare("INSERT INTO aiimg_project_members (project_id, user_id, role, added_by, added_at) VALUES (?,?,?,?,?)")->execute([$c['id'], $to, $role, $uid, $now]);
            ai_pj_audit($pdo, $uid, $c['id'], 'member.add', "user:$to", ['user' => $uname($to), 'role' => $role]);
        } else {
            $pdo->prepare("UPDATE aiimg_project_members SET role=? WHERE project_id=? AND user_id=?")->execute([$role, $c['id'], $to]);
            ai_pj_audit($pdo, $uid, $c['id'], 'member.role', "user:$to", ['user' => $uname($to), 'from' => $old, 'to' => $role]);
        }
        ai_pj_touch($pdo, $c['id']);
        return ['ok' => true, 'changed' => true];
    }
    case 'project_perms': {
        $c = ai_pj_ctx($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $c, 'manage_perms', $uid, 'project_perms');
        [$ov, $e] = ai_pj_perms_input($in['perms'] ?? null);
        if ($e) ai_pj_fail(422, $e);
        $new = ai_pj_perms($ov ? json_encode($ov) : null);
        $diff = [];
        foreach (AI_PJ_TUNABLE_ROLES as $r) foreach (AI_PJ_TUNABLE as $cap) {
            $a = in_array($cap, $c['matrix'][$r], true);
            $b = in_array($cap, $new[$r], true);
            if ($a !== $b) $diff[] = "$r.$cap: " . ($b ? 'sim' : 'não');
        }
        if ($diff) {
            $pdo->prepare("UPDATE aiimg_projects SET perms_json=?, updated_at=? WHERE id=?")->execute([$ov ? json_encode($ov) : null, $now, $c['id']]);
            ai_pj_audit($pdo, $uid, $c['id'], 'perms.update', "project:{$c['id']}", ['changes' => $diff]);
        }
        return ['ok' => true, 'perms' => $new, 'changes' => $diff];
    }
    case 'asset_save': {   // criar (projecto de origem) ou alterar um registo do próprio projecto
        $c = ai_pj_ctx($pdo, (int)($in['project_id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $c, 'edit_refs', $uid, 'asset_save');
        $aid = (int)($in['id'] ?? 0);
        $old = $aid ? ai_pj_row($pdo, "SELECT * FROM aiimg_assets WHERE id=?", [$aid]) : null;
        if ($aid && (!$old || !ai_pj_row($pdo, "SELECT 1 FROM aiimg_project_refs WHERE project_id=? AND asset_id=?", [$c['id'], $aid]))) ai_pj_fail(404, 'Referência não encontrada neste projecto');
        if ($old && (int)$old['home_project_id'] !== $c['id']) ai_pj_fail(409, 'Partilhado por outro projecto: só se altera no projecto de origem');
        [$a, $e] = ai_pj_asset_input($in, $old);
        if ($e) ai_pj_fail(422, $e);
        if (ai_pj_row($pdo, "SELECT id FROM aiimg_assets WHERE home_project_id=? AND kind=? AND name=? AND version=? AND id<>?", [$c['id'], $a['kind'], $a['name'], $a['version'], $aid]))
            ai_pj_fail(409, 'Já existe neste projecto um registo com esse nome e versão');
        [$sha, $size] = ai_pj_store_info($pdo, $a['bucket'], $a['okey']);
        $loc = $a['okey'] === null ? null : $a['bucket'] . '/' . $a['okey'];
        if (!$old) {
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO aiimg_assets (kind, name, version, description, bucket, okey, sha256, size, home_project_id, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$a['kind'], $a['name'], $a['version'], $a['description'], $a['bucket'], $a['okey'], $sha, $size, $c['id'], $uid, $now, $now]);
            $aid = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO aiimg_project_refs (project_id, asset_id, mode, added_by, added_at) VALUES (?,?,'home',?,?)")->execute([$c['id'], $aid, $uid, $now]);
            ai_pj_audit($pdo, $uid, $c['id'], 'asset.create', "asset:$aid", ['kind' => $a['kind'], 'name' => $a['name'], 'version' => $a['version'], 'location' => $loc]);
            $pdo->commit();
        } else {
            $pdo->prepare("UPDATE aiimg_assets SET name=?, version=?, description=?, bucket=?, okey=?, sha256=?, size=?, updated_at=? WHERE id=?")
                ->execute([$a['name'], $a['version'], $a['description'], $a['bucket'], $a['okey'], $sha, $size, $now, $aid]);
            $oloc = $old['okey'] === null ? null : $old['bucket'] . '/' . $old['okey'];
            ai_pj_audit($pdo, $uid, $c['id'], 'asset.update', "asset:$aid", ['kind' => $a['kind'], 'name' => $a['name'], 'version' => $a['version']]
                        + ($oloc !== $loc ? ['location' => [$oloc, $loc]] : []));
        }
        ai_pj_touch($pdo, $c['id']);
        return ['ok' => true, 'id' => $aid, 'sha256' => $sha];
    }
    case 'asset_share': {   // mais uma referência noutro projecto — nenhum ficheiro é copiado
        $a = ai_pj_row($pdo, "SELECT * FROM aiimg_assets WHERE id=?", [(int)($in['asset_id'] ?? 0)]);
        if (!$a) ai_pj_fail(404, 'Referência não encontrada');
        $home = ai_pj_ctx($pdo, (int)$a['home_project_id'], $uid, $isAdmin);
        if (!AI_PJ_KINDS[$a['kind']][3]) ai_pj_fail(422, 'Só datasets e modelos se partilham entre projectos');
        ai_pj_need($pdo, $home, 'share', $uid, 'asset_share');
        $t = ai_pj_ctx($pdo, (int)($in['project_id'] ?? 0), $uid, $isAdmin);
        if ($t['id'] === $home['id']) ai_pj_fail(409, 'Este é o projecto de origem');
        ai_pj_need($pdo, $t, 'edit_refs', $uid, 'asset_share');
        if (ai_pj_row($pdo, "SELECT 1 FROM aiimg_project_refs WHERE project_id=? AND asset_id=?", [$t['id'], (int)$a['id']])) ai_pj_fail(409, 'Já está nesse projecto');
        $pdo->prepare("INSERT INTO aiimg_project_refs (project_id, asset_id, mode, added_by, added_at) VALUES (?,?,'shared',?,?)")->execute([$t['id'], (int)$a['id'], $uid, $now]);
        ai_pj_audit($pdo, $uid, $home['id'], 'asset.share', "asset:{$a['id']}", ['name' => $a['name'], 'kind' => $a['kind'], 'to_project' => $t['p']['name']]);
        ai_pj_audit($pdo, $uid, $t['id'], 'asset.share_in', "asset:{$a['id']}", ['name' => $a['name'], 'kind' => $a['kind'], 'from_project' => $home['p']['name']]);
        ai_pj_touch($pdo, $t['id']);
        return ['ok' => true];
    }
    case 'asset_unlink': {   // retira a referência deste projecto (no de origem: apaga o registo, se não estiver partilhado)
        $a = ai_pj_row($pdo, "SELECT * FROM aiimg_assets WHERE id=?", [(int)($in['asset_id'] ?? 0)]);
        $pid = (int)($in['project_id'] ?? 0);
        $ref = $a ? ai_pj_row($pdo, "SELECT mode FROM aiimg_project_refs WHERE project_id=? AND asset_id=?", [$pid, (int)$a['id']]) : null;
        $cT = ai_pj_ctx_or_null($pdo, $pid, $uid, $isAdmin);
        $cH = $a ? ai_pj_ctx_or_null($pdo, (int)$a['home_project_id'], $uid, $isAdmin) : null;
        if (!$ref || (!$cT && !$cH)) ai_pj_fail(404, 'Referência não encontrada');
        $info = ['name' => $a['name'], 'kind' => $a['kind'], 'version' => $a['version']];
        if ($ref['mode'] === 'home') {
            if (!$cT) ai_pj_fail(404, 'Referência não encontrada');
            ai_pj_need($pdo, $cT, 'edit_refs', $uid, 'asset_unlink');
            $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_project_refs WHERE asset_id=? AND project_id<>?");
            $st->execute([(int)$a['id'], $pid]);
            if ($n = (int)$st->fetchColumn()) ai_pj_fail(409, "Partilhado com $n projecto(s): retira primeiro as partilhas");
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM aiimg_project_refs WHERE asset_id=?")->execute([(int)$a['id']]);
            $pdo->prepare("DELETE FROM aiimg_assets WHERE id=?")->execute([(int)$a['id']]);
            ai_pj_audit($pdo, $uid, $pid, 'asset.delete', "asset:{$a['id']}", $info + ['files' => 'ficheiros no MinIO intactos']);
            $pdo->commit();
        } else {   // partilha: quem gere as referências do projecto que a recebeu, ou quem partilha no de origem
            if (!(($cT && ai_pj_can($cT, 'edit_refs')) || ($cH && ai_pj_can($cH, 'share')))) ai_pj_need($pdo, $cT ?: $cH, $cT ? 'edit_refs' : 'share', $uid, 'asset_unlink');
            $pdo->prepare("DELETE FROM aiimg_project_refs WHERE project_id=? AND asset_id=?")->execute([$pid, (int)$a['id']]);
            $tname = ai_pj_row($pdo, "SELECT name FROM aiimg_projects WHERE id=?", [$pid])['name'] ?? '';
            ai_pj_audit($pdo, $uid, $pid, 'asset.unshare', "asset:{$a['id']}", $info + ['from_project' => $cH['p']['name'] ?? $a['home_project_id']]);
            ai_pj_audit($pdo, $uid, (int)$a['home_project_id'], 'asset.unshare', "asset:{$a['id']}", $info + ['to_project' => $tname]);
        }
        ai_pj_touch($pdo, $pid);
        return ['ok' => true];
    }
    case 'project_audit':
    case 'audit': {   // histórico de um projecto (view_audit) ou global (administradores)
        $before = max(0, (int)($get['before'] ?? 0));
        $w = [];
        $args = [];
        if ($action === 'project_audit') {
            $c = ai_pj_ctx($pdo, (int)($get['id'] ?? 0), $uid, $isAdmin);
            ai_pj_need($pdo, $c, 'view_audit', $uid, 'project_audit');
            $w[] = 'project_id=?';
            $args[] = $c['id'];
        } else {
            if (!$isAdmin) {
                ai_pj_audit($pdo, $uid, null, 'denied', 'audit', null, false);
                ai_pj_fail(403, 'Só administradores vêem o histórico global');
            }
            if (!empty($get['project_id'])) { $w[] = 'project_id=?'; $args[] = (int)$get['project_id']; }
            if (!empty($get['denied'])) $w[] = 'ok=0';
        }
        if ($before) { $w[] = 'id<?'; $args[] = $before; }
        $lim = $action === 'audit' ? 200 : 100;
        $st = $pdo->prepare("SELECT * FROM aiimg_audit" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY id DESC LIMIT " . ($lim + 1));
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $pn = [];
        foreach ($pdo->query("SELECT project_id, detail FROM aiimg_audit WHERE action='project.delete'")->fetchAll(PDO::FETCH_ASSOC) as $p)   // apagados: o nome fica no registo
            $pn[(int)$p['project_id']] = (json_decode((string)$p['detail'], true)['name'] ?? ('#' . $p['project_id'])) . ' (apagado)';
        foreach ($pdo->query("SELECT id, name FROM aiimg_projects")->fetchAll(PDO::FETCH_ASSOC) as $p) $pn[(int)$p['id']] = $p['name'];
        return ['entries' => array_map(fn($r) => ai_pj_audit_public($r, $uname, $pn, $isAdmin), array_slice($rows, 0, $lim)), 'more' => count($rows) > $lim];
    }
    }
    ai_pj_fail(400, 'Acção desconhecida');
    return [];
}
