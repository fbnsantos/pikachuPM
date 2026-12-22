<?php
// AI Image — Model Registry (PK schema 22). Os modelos correm nos agentes (assets/aiimage/pkagent_modelrt.py); o PK só guarda o registo,
// assina os manifestos aprovados e entrega pedidos aos agentes pelo heartbeat. Ver AIIMAGE_ARCHITECTURE.md (Model Registry).
//   Registo      mr_list · mr_get · mr_save (rascunho) · mr_approve (assina) · mr_retire · mr_reactivate · mr_validate
//   Servidores   mr_cmd (install | verify | update | load | unload | remove | infer | import | policy) · mr_cmd_get · mr_cmds · mr_server_set
//
// Regras a manter:
//   • O manifesto aprovado é imutável e assinado (Ed25519, a mesma chave das releases; produto «pk-aiimage-model»). O agente só o aceita assinado.
//   • O código de um modelo vem SEMPRE de um pacote assinado já instalado no agente (entry.package) — o PK nunca envia código nem comandos livres;
//     o ambiente (python | venv | docker) é validado como o dos plugins; as dependências do manifesto são informativas (o pip é do Installation Manager).
//   • Os pesos vivem no MinIO (bucket ai-models, nunca substituídos nem apagados pelo PK) e só se referenciam como «ai-models/<chave>».
//   • Aprovar/retirar/criar versões = administradores. Instalar/descarregar/carregar/remover/actualizar/verificar = dono do servidor ou admin.
//     Inferir = admin, dono do servidor ou membro de algum projecto (os resultados só os vê quem os pediu, o dono do servidor e os admins).
//   • As regras de validação são duplicadas em pkagent_modelrt.norm_manifest (Python): mudar uma obriga a mudar a outra (tests/aiimage/test_models.*).

if (!function_exists('array_is_list')) { function array_is_list(array $a): bool { return $a === [] || array_keys($a) === range(0, count($a) - 1); } }   // PHP < 8.1

const AI_MR_ACTIONS = ['mr_list', 'mr_get', 'mr_save', 'mr_validate', 'mr_approve', 'mr_retire', 'mr_reactivate', 'mr_cmd', 'mr_cmd_get', 'mr_cmds', 'mr_server_set'];
const AI_MR_PRODUCT = 'pk-aiimage-model';
const AI_MR_OPS = ['install', 'verify', 'update', 'load', 'unload', 'remove', 'infer', 'import', 'policy'];
const AI_MR_NEEDS_APPROVED = ['install', 'update', 'load', 'infer'];     // não se instala/carrega uma versão retirada ou em rascunho
const AI_MR_WITH_MANIFEST = ['install', 'verify', 'update', 'load', 'infer', 'policy'];
const AI_MR_TASKS = ['detect', 'classify', 'segment', 'embed', 'caption', 'ocr', 'keypoints', 'depth', 'track', 'text', 'other',
                     'detect_batch', 'segment_batch', 'session'];   // as três últimas: lotes pequenos e controlo de sessão dos adaptadores SAM 3 / Grounding DINO
const AI_MR_SCHEMA_TYPES = ['object', 'string', 'number', 'integer', 'boolean', 'array', 'enum', 'image', 'any'];
const AI_MR_SRC_KINDS = ['huggingface', 'github', 'url', 'vendor', 'trained', 'local', 'other'];
const AI_MR_POLICY_DEFAULT = ['idle_unload_s' => 900, 'keep_loaded' => false, 'max_requests' => 0, 'max_rss_mb' => 0, 'max_consecutive_errors' => 5,
                              'restart_on_crash' => true, 'load_timeout_s' => 600, 'max_concurrency' => 1];
const AI_MR_POLICY_LIMITS = ['idle_unload_s' => [0, 2592000], 'max_requests' => [0, 1000000000], 'max_rss_mb' => [0, 4194304],
                             'max_consecutive_errors' => [1, 1000], 'load_timeout_s' => [10, 7200], 'max_concurrency' => [1, 32]];
const AI_MR_INFER_MAX = 1048576;   // bytes do pedido de inferência
const AI_MR_RESULT_MAX = 200000;

function ai_mr_schema(PDO $pdo): void {
    if (ai_ds_sqlite($pdo)) {
        foreach ([
            "CREATE TABLE IF NOT EXISTS aiimg_mr_models (id INTEGER PRIMARY KEY AUTOINCREMENT, model_id TEXT NOT NULL UNIQUE, name TEXT NOT NULL, description TEXT NULL, created_by INT NULL, created_at TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS aiimg_mr_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, model_id TEXT NOT NULL, version TEXT NOT NULL, manifest TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'draft',
                signed_text TEXT NULL, signature TEXT NULL, sha TEXT NULL, created_by INT NULL, created_at TEXT NOT NULL, approved_by INT NULL, approved_at TEXT NULL, retired_at TEXT NULL, UNIQUE (model_id, version))",
            "CREATE TABLE IF NOT EXISTS aiimg_mr_cmds (id INTEGER PRIMARY KEY AUTOINCREMENT, server_id INT NOT NULL, model_id TEXT NULL, version TEXT NULL, op TEXT NOT NULL, params_json TEXT NULL, policy_json TEXT NULL,
                status TEXT NOT NULL DEFAULT 'queued', attempts INT NOT NULL DEFAULT 0, progress TEXT NULL, result_json TEXT NULL, error TEXT NULL, requested_by INT NULL, created_at TEXT NOT NULL,
                sent_at TEXT NULL, updated_at TEXT NULL, ended_at TEXT NULL)",
            "CREATE INDEX IF NOT EXISTS idx_mr_cmds ON aiimg_mr_cmds (server_id, status, id)",
            "CREATE TABLE IF NOT EXISTS aiimg_mr_server (server_id INTEGER PRIMARY KEY, vram_budget_mb INT NULL, updated_by INT NULL, updated_at TEXT NULL)",
            "CREATE TABLE IF NOT EXISTS aiimg_mr_fast (server_id INTEGER PRIMARY KEY, until_ts INT NOT NULL)",
        ] as $q) $pdo->exec($q);
        return;
    }
    $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_mr_models (id INT AUTO_INCREMENT PRIMARY KEY, model_id VARCHAR(64) NOT NULL, name VARCHAR(120) NOT NULL, description VARCHAR(1000) NULL,
        created_by INT NULL, created_at DATETIME NOT NULL, UNIQUE KEY uq_model (model_id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_mr_versions (id INT AUTO_INCREMENT PRIMARY KEY, model_id VARCHAR(64) NOT NULL, version VARCHAR(32) NOT NULL, manifest MEDIUMTEXT NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'draft', signed_text MEDIUMTEXT NULL, signature VARCHAR(100) NULL, sha CHAR(64) NULL, created_by INT NULL, created_at DATETIME NOT NULL,
        approved_by INT NULL, approved_at DATETIME NULL, retired_at DATETIME NULL, UNIQUE KEY uq_ver (model_id, version)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_mr_cmds (id INT AUTO_INCREMENT PRIMARY KEY, server_id INT NOT NULL, model_id VARCHAR(64) NULL, version VARCHAR(32) NULL, op VARCHAR(12) NOT NULL,
        params_json MEDIUMTEXT NULL, policy_json TEXT NULL, status VARCHAR(8) NOT NULL DEFAULT 'queued', attempts TINYINT NOT NULL DEFAULT 0, progress VARCHAR(200) NULL, result_json MEDIUMTEXT NULL,
        error VARCHAR(800) NULL, requested_by INT NULL, created_at DATETIME NOT NULL, sent_at DATETIME NULL, updated_at DATETIME NULL, ended_at DATETIME NULL,
        INDEX idx_srv (server_id, status, id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_mr_server (server_id INT NOT NULL PRIMARY KEY, vram_budget_mb INT NULL, updated_by INT NULL, updated_at DATETIME NULL) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_mr_fast (server_id INT NOT NULL PRIMARY KEY, until_ts BIGINT NOT NULL) $o");   // schema 38
}

// ───────────────────────── validação do manifesto (puras) ─────────────────────────
function ai_mr_int($v, int $lo, int $hi): ?int {
    return (is_int($v) || (is_float($v) && floor($v) == $v)) && $v >= $lo && $v <= $hi ? (int)$v : null;
}
// Esquema de entrada/saída → forma normalizada (mesma que pkmodel.norm_schema). Levanta InvalidArgumentException.
function ai_mr_norm_schema($s, string $path = '$', int $depth = 0): array {
    if ($depth > 6) throw new InvalidArgumentException("$path: esquema demasiado fundo");
    if (!is_array($s) || ($s && array_is_list($s))) throw new InvalidArgumentException("$path: esquema tem de ser um objecto");
    $t = $s['type'] ?? 'any';
    if (!is_string($t) || !in_array($t, AI_MR_SCHEMA_TYPES, true)) throw new InvalidArgumentException("$path: tipo desconhecido");
    $o = ['type' => $t];
    if (!empty($s['description'])) $o['description'] = mb_substr((string)$s['description'], 0, 200);
    if (array_key_exists('default', $s)) $o['default'] = $s['default'];
    foreach (['min', 'max'] as $k) if (isset($s[$k])) {
        if (!is_int($s[$k]) && !is_float($s[$k])) throw new InvalidArgumentException("$path: $k tem de ser numérico");
        $o[$k] = $s[$k];
    }
    if ($t === 'string') {
        $o['max_len'] = (int)($s['max_len'] ?? 0) ?: 10000;
        if (!empty($s['pattern'])) {
            if (!is_string($s['pattern']) || strlen($s['pattern']) > 200 || @preg_match('~' . str_replace('~', '\~', $s['pattern']) . '~u', '') === false) throw new InvalidArgumentException("$path: pattern inválido");
            $o['pattern'] = $s['pattern'];
        }
    }
    if ($t === 'enum') {
        $v = $s['values'] ?? null;
        if (!is_array($v) || !$v || count($v) > 200 || array_filter($v, fn($x) => !is_string($x) && !is_int($x))) throw new InvalidArgumentException("$path: enum precisa de values (texto ou inteiros)");
        $o['values'] = array_values($v);
    }
    if ($t === 'array') {
        $o['max_items'] = (int)($s['max_items'] ?? 0) ?: 1000;
        if (isset($s['items'])) $o['items'] = ai_mr_norm_schema($s['items'], $path . '[]', $depth + 1);
    }
    if ($t === 'object') {
        $props = $s['properties'] ?? [];
        if (!is_array($props) || count($props) > 60) throw new InvalidArgumentException("$path: properties inválido (máx. 60)");
        $np = [];
        foreach ($props as $k => $v) {
            if (!is_string($k) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,39}$/', $k)) throw new InvalidArgumentException("$path: nome de campo inválido");
            $np[$k] = ai_mr_norm_schema($v, "$path.$k", $depth + 1);
        }
        $req = $s['required'] ?? [];
        if (!is_array($req) || array_filter($req, fn($r) => !is_string($r) || !isset($np[$r]))) throw new InvalidArgumentException("$path: required refere campos inexistentes");
        $o['properties'] = $np ?: new stdClass();
        $o['required'] = array_values($req);
        $o['additional'] = !empty($s['additional']);
    }
    return $o;
}
function ai_mr_norm_policy($p, bool $strict, array &$errs): array {
    $out = AI_MR_POLICY_DEFAULT;
    if ($p === null) return $out;
    if (!is_array($p) || ($p && array_is_list($p))) { $errs[] = 'policy tem de ser um objecto'; return $out; }
    foreach ($p as $k => $v) {
        if (!array_key_exists($k, AI_MR_POLICY_DEFAULT)) { if ($strict) $errs[] = "policy.$k desconhecido"; continue; }
        if (is_bool(AI_MR_POLICY_DEFAULT[$k])) { if (!is_bool($v)) $errs[] = "policy.$k: verdadeiro/falso"; else $out[$k] = $v; continue; }
        [$lo, $hi] = AI_MR_POLICY_LIMITS[$k];
        if (($n = ai_mr_int($v, $lo, $hi)) === null) $errs[] = "policy.$k: inteiro entre $lo e $hi"; else $out[$k] = $n;
    }
    return $out;
}
// Manifesto → [normalizado|null, erros[]]
function ai_mr_norm_manifest($m): array {
    $errs = [];
    if (!is_array($m) || ($m && array_is_list($m))) return [null, ['manifesto tem de ser um objecto']];
    $o = [];
    $id = (string)($m['id'] ?? ''); $ver = (string)($m['version'] ?? '');
    if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/', $id)) $errs[] = 'id: minúsculas, números, . _ - (2–64)';
    if (!preg_match('/^\d+(\.\d+){1,3}([-+][A-Za-z0-9.]{1,20})?$/', $ver)) $errs[] = 'version: x.y[.z] (opcional -sufixo)';
    $o['id'] = $id; $o['version'] = $ver;
    $o['name'] = mb_substr((string)(($m['name'] ?? '') !== '' ? $m['name'] : $id), 0, 120);
    $o['description'] = mb_substr((string)($m['description'] ?? ''), 0, 1000);
    $lic = $m['license'] ?? null;
    if (!is_array($lic) || trim((string)($lic['spdx'] ?? '')) === '' || mb_strlen((string)$lic['spdx']) > 80) { $errs[] = 'license.spdx: obrigatório (identificador SPDX ou nome da licença)'; $lic = []; }
    $o['license'] = ['spdx' => mb_substr((string)($lic['spdx'] ?? ''), 0, 80), 'url' => mb_substr((string)($lic['url'] ?? ''), 0, 300), 'commercial' => is_bool($lic['commercial'] ?? null) ? $lic['commercial'] : null];
    $src = $m['source'] ?? null;
    if (!is_array($src) || !in_array($src['kind'] ?? null, AI_MR_SRC_KINDS, true)) { $errs[] = 'source.kind: um de ' . implode(', ', AI_MR_SRC_KINDS); $src = []; }
    $o['source'] = ['kind' => $src['kind'] ?? null, 'url' => mb_substr((string)($src['url'] ?? ''), 0, 300), 'ref' => mb_substr((string)($src['ref'] ?? ''), 0, 120), 'citation' => mb_substr((string)($src['citation'] ?? ''), 0, 400)];
    $o['weights'] = [];
    $w = $m['weights'] ?? null;
    if (!is_array($w) || !$w || count($w) > 200 || !array_is_list($w)) $errs[] = 'weights: lista de 1 a 200 ficheiros';
    else {
        $seen = [];
        foreach ($w as $i => $x) {
            $nm = is_array($x) ? (string)($x['name'] ?? '') : '';
            if (!preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}(/[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}){0,3}$~', $nm) || in_array('..', explode('/', $nm), true)) { $errs[] = "weights[$i].name inválido"; continue; }
            if (isset($seen[$nm])) $errs[] = "weights[$i]: nome repetido";
            $seen[$nm] = 1;
            if (!preg_match('/^[0-9a-f]{64}$/', (string)($x['sha256'] ?? ''))) $errs[] = "weights[$i].sha256 inválido";
            if (!is_int($x['size'] ?? null) || $x['size'] < 0) $errs[] = "weights[$i].size inválido";
            $ref = (string)($x['ref'] ?? '');
            if (!str_starts_with($ref, 'ai-models/') || preg_match('~[\x00-\x1f\\\\]~', $ref) || strlen($ref) > 890 || array_intersect(explode('/', $ref), ['', '.', '..']))
                $errs[] = "weights[$i].ref: ai-models/<chave>";
            elseif (function_exists('ai_st_key_problem') && ($pr = ai_st_key_problem('ai-models', substr($ref, 10)))) $errs[] = "weights[$i].ref: $pr";
            $o['weights'][] = ['name' => $nm, 'sha256' => $x['sha256'] ?? null, 'size' => $x['size'] ?? null, 'ref' => $ref];
        }
    }
    $e = $m['entry'] ?? null;
    if (!is_array($e) || !preg_match('/^[a-z][a-z0-9_]{1,39}$/', (string)($e['package'] ?? '')) || !preg_match('/^[A-Za-z_][\w.]{0,100}$/', (string)($e['module'] ?? ''))
        || !preg_match('/^[A-Za-z_]\w{0,63}$/', (string)($e['class'] ?? ''))) { $errs[] = 'entry: {package, module, class} (adaptador de um pacote assinado)'; $e = []; }
    $o['entry'] = ['package' => $e['package'] ?? null, 'module' => $e['module'] ?? null, 'class' => $e['class'] ?? null];
    $rt = $m['runtime'] ?? ['type' => 'python'];
    $o['runtime'] = ['type' => 'python'];
    if (!is_array($rt)) $errs[] = 'runtime tem de ser um objecto';
    else {
        $ty = $rt['type'] ?? 'python';
        if (!in_array($ty, ['python', 'venv', 'docker'], true)) $errs[] = 'runtime.type: python, venv ou docker';
        else {
            $o['runtime']['type'] = $ty;
            if ($ty === 'venv') {
                $v = $rt['venv'] ?? [];
                if (is_string($v)) $v = ['name' => $v];
                if (!is_array($v) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/', (string)($v['name'] ?? ''))) $errs[] = 'runtime.venv.name inválido';
                else $o['runtime']['venv'] = ['name' => $v['name']];
            }
            if ($ty === 'docker') {
                $d = $rt['docker'] ?? [];
                if (!is_array($d) || !preg_match('#^[a-z0-9][a-z0-9._/-]{0,199}(:[A-Za-z0-9._-]{1,128})?(@sha256:[a-f0-9]{64})?$#', (string)($d['image'] ?? ''))) $errs[] = 'runtime.docker.image inválida';
                elseif (!preg_match('/^python3?(\.\d{1,2})?$/', (string)($d['python'] ?? 'python3'))) $errs[] = 'runtime.docker.python: python3 ou python3.X';
                elseif (!in_array($d['pull'] ?? 'missing', ['missing', 'never'], true)) $errs[] = 'runtime.docker.pull: missing ou never';
                else $o['runtime']['docker'] = ['image' => $d['image'], 'python' => $d['python'] ?? 'python3', 'network' => !empty($d['network']), 'gpu' => !empty($d['gpu']), 'pull' => $d['pull'] ?? 'missing'];
            }
        }
    }
    $d = $m['dependencies'] ?? [];
    if (!is_array($d)) { $errs[] = 'dependencies tem de ser um objecto'; $d = []; }
    $pk = $d['packages'] ?? [];
    $pipRe = '/^[A-Za-z0-9_.\-\[\]]+([<>=!~]=?[A-Za-z0-9_.*+\-]+(,[<>=!~]=?[A-Za-z0-9_.*+\-]+)*)?$/';
    if (!is_array($pk) || count($pk) > 100 || array_filter($pk, fn($x) => !is_string($x) || $x === '' || strlen($x) > 120 || !preg_match($pipRe, $x))) { $errs[] = 'dependencies.packages: lista de requisitos pip (ex.: torch>=2.1)'; $pk = []; }
    $o['dependencies'] = ['python' => mb_substr((string)($d['python'] ?? ''), 0, 30), 'packages' => array_values($pk), 'recipe' => mb_substr((string)($d['recipe'] ?? ''), 0, 64)];
    $r = $m['requirements'] ?? [];
    if (!is_array($r)) { $errs[] = 'requirements tem de ser um objecto'; $r = []; }
    $req = ['gpu' => !empty($r['gpu'])];
    foreach (['gpu_count' => [0, 16], 'vram_mb' => [0, 2097152], 'ram_mb' => [0, 4194304], 'cpus' => [0, 512]] as $k => [$lo, $hi]) {
        if (!empty($r[$k])) { if (($n = ai_mr_int($r[$k], $lo, $hi)) === null) $errs[] = "requirements.$k: inteiro entre $lo e $hi"; else $req[$k] = $n; }
    }
    if ($req['gpu'] && empty($req['gpu_count'])) $req['gpu_count'] = 1;
    if ($req['gpu'] && empty($req['vram_mb'])) $errs[] = 'requirements.vram_mb: obrigatório para modelos de GPU';
    foreach (['min_compute', 'cuda'] as $k) if (!empty($r[$k])) {
        if (!preg_match('/^(>=)?\d{1,2}(\.\d{1,2})?$/', (string)$r[$k])) $errs[] = "requirements.$k: ex. 7.0 ou >=11.8"; else $req[$k] = (string)$r[$k];
    }
    $o['requirements'] = $req;
    $t = $m['tasks'] ?? null;
    if (!is_array($t) || !$t || !array_is_list($t) || array_diff($t, AI_MR_TASKS) || count(array_unique($t)) !== count($t)) { $errs[] = 'tasks: uma ou mais de ' . implode(', ', AI_MR_TASKS); $t = []; }
    $o['tasks'] = $t;
    $io = $m['io'] ?? null;
    $o['io'] = [];
    if (!is_array($io) || array_diff(array_keys($io), $t) || array_diff($t, array_keys($io))) $errs[] = 'io: um {input, output} por cada tarefa declarada';
    else foreach ($t as $task) {
        try {
            if (!is_array($io[$task]) || !isset($io[$task]['input'], $io[$task]['output'])) throw new InvalidArgumentException('falta input/output');
            $in = ai_mr_norm_schema($io[$task]['input'], "io.$task.input");
            $out = ai_mr_norm_schema($io[$task]['output'], "io.$task.output");
            if ($in['type'] !== 'object' || $out['type'] !== 'object') throw new InvalidArgumentException('entrada e saída têm de ser objectos');
            $o['io'][$task] = ['input' => $in, 'output' => $out];
        } catch (InvalidArgumentException $ex) { $errs[] = "io.$task: " . $ex->getMessage(); }
    }
    if (isset($m['params'])) {
        try { $o['params'] = ai_mr_norm_schema($m['params'], 'params'); if ($o['params']['type'] !== 'object') throw new InvalidArgumentException('tem de ser do tipo object'); }
        catch (InvalidArgumentException $ex) { $errs[] = 'params: ' . $ex->getMessage(); }
    }
    $o['policy'] = ai_mr_norm_policy($m['policy'] ?? null, true, $errs);
    return [$errs ? null : $o, $errs];
}
function ai_mr_json($v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION); }
// Texto assinado: é exactamente isto que o agente verifica e depois lê (d.model)
function ai_mr_signed_text(array $manifest, int $approvedAt): string { return ai_mr_json(['product' => AI_MR_PRODUCT, 'schema' => 1, 'approved_at' => $approvedAt, 'model' => $manifest]); }

// Relatório do agente (heartbeat) → forma segura para guardar/mostrar
function ai_mr_norm_report($r): ?array {
    if (!is_array($r)) return null;
    $states = ['absent', 'installing', 'installed', 'loading', 'loaded', 'unloading', 'failed'];
    $items = [];
    foreach (array_slice(is_array($r['models'] ?? null) ? array_values($r['models']) : [], 0, 100) as $m) {
        if (!is_array($m) || !preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/', (string)($m['id'] ?? '')) || !preg_match('/^\d+(\.\d+){1,3}([-+][A-Za-z0-9.]{1,20})?$/', (string)($m['version'] ?? ''))) continue;
        $e = [];
        $pol = is_array($m['policy'] ?? null) ? ai_mr_norm_policy($m['policy'], false, $e) : null;
        $items[] = ['id' => $m['id'], 'version' => $m['version'], 'state' => in_array($m['state'] ?? '', $states, true) ? $m['state'] : 'absent',
                    'pinned' => !empty($m['pinned']), 'installed' => !empty($m['installed']), 'vram_mb' => ai_n($m['vram_mb'] ?? null, 0), 'ram_mb' => ai_n($m['ram_mb'] ?? null, 0),
                    'vram_decl' => ai_n($m['vram_decl'] ?? null, 0), 'gpu_ids' => array_values(array_map('intval', array_slice(is_array($m['gpu_ids'] ?? null) ? $m['gpu_ids'] : [], 0, 16))),
                    'requests' => ai_n($m['requests'] ?? null, 0), 'errors' => ai_n($m['errors'] ?? null, 0), 'inflight' => (int)ai_n($m['inflight'] ?? 0, 0, 1000),
                    'last_used' => ai_n($m['last_used'] ?? null, 0), 'loaded_at' => ai_n($m['loaded_at'] ?? null, 0), 'load_s' => ai_n($m['load_s'] ?? null, 0, 100000),
                    'error' => ai_s($m['error'] ?? '', 300) ?: null, 'verified_at' => ai_n($m['verified_at'] ?? null, 0), 'verify_ok' => isset($m['verify_ok']) ? !empty($m['verify_ok']) : null,
                    'installed_at' => ai_n($m['installed_at'] ?? null, 0), 'size' => ai_n($m['size'] ?? null, 0), 'policy' => $pol,
                    'stop_reason' => ai_s($m['stop_reason'] ?? '', 120) ?: null];
    }
    $cmds = [];
    foreach (array_slice(is_array($r['cmds'] ?? null) ? array_values($r['cmds']) : [], 0, 50) as $c)
        if (is_array($c) && ($id = (int)ai_n($c['id'] ?? 0, 0))) $cmds[] = ['id' => $id, 'status' => in_array($c['status'] ?? '', ['running', 'done', 'failed'], true) ? $c['status'] : 'running',
            'progress' => is_array($c['progress'] ?? null) ? ['pct' => (int)ai_n($c['progress']['pct'] ?? 0, 0, 100), 'msg' => ai_s($c['progress']['msg'] ?? '', 120)] : null,
            'result' => $c['result'] ?? null, 'error' => ai_s($c['error'] ?? '', 800) ?: null];
    $gp = [];
    foreach (array_slice(is_array($r['gpus'] ?? null) ? $r['gpus'] : [], 0, 16) as $g) if (is_array($g)) $gp[] = ['i' => (int)ai_n($g['i'] ?? 0, 0, 63), 'total' => ai_n($g['total'] ?? null, 0), 'used' => ai_n($g['used'] ?? null, 0)];
    return ['models' => $items, 'cmds' => $cmds, 'budget_mb' => ai_n($r['budget_mb'] ?? null, 0), 'gpus' => $gp, 'docker' => !empty($r['docker'])];
}

// ───────────────────────── heartbeat ─────────────────────────
const AI_MR_BATCH = 24;       // inferências entregues e ainda por responder, por servidor (o agente relata no máximo 30 pedidos de cada vez)
// Alguém está (ou vai estar já a seguir) a correr modelos neste servidor: contactos curtos durante $secs, senão cada resposta espera pelo heartbeat de 30 s.
function ai_mr_warm(PDO $pdo, int $sid, int $secs): void {
    $t = time() + $secs;
    $st = $pdo->prepare('SELECT until_ts FROM aiimg_mr_fast WHERE server_id=?');
    $st->execute([$sid]);
    if ((int)$st->fetchColumn() < $t) $pdo->prepare('REPLACE INTO aiimg_mr_fast (server_id, until_ts) VALUES (?,?)')->execute([$sid, $t]);
}
function ai_mr_open_infer(PDO $pdo, int $sid, string $in): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_mr_cmds WHERE server_id=? AND status IN ($in) AND op='infer'");
    $st->execute([$sid]);
    return (int)$st->fetchColumn();
}
function ai_mr_is_fast(PDO $pdo, int $sid): bool {
    $st = $pdo->prepare('SELECT until_ts FROM aiimg_mr_fast WHERE server_id=?');
    $st->execute([$sid]);
    return (int)$st->fetchColumn() > time() || ai_mr_open_infer($pdo, $sid, "'queued','sent','running'") > 0;
}
// Pedidos para o agente + relatórios dos que ele executou. $rep = relatório normalizado (ou null).
function ai_mr_poll(PDO $pdo, array $s, ?array $rep, array &$res): void {
    $sid = (int)$s['id'];
    $now = date('Y-m-d H:i:s');
    $acks = [];
    $reported = [];
    $get = $pdo->prepare("SELECT id, status FROM aiimg_mr_cmds WHERE id=? AND server_id=?");
    foreach (($rep['cmds'] ?? []) as $c) {
        $reported[$c['id']] = 1;
        $get->execute([$c['id'], $sid]);
        $row = $get->fetch();
        if (!$row) { $acks[] = $c['id']; continue; }                           // não é nosso: o agente pode esquecê-lo
        if (in_array($row['status'], ['done', 'failed'], true)) { $acks[] = $c['id']; continue; }   // já fechado
        if ($c['status'] === 'running') {
            $pdo->prepare("UPDATE aiimg_mr_cmds SET status='running', progress=?, updated_at=? WHERE id=?")->execute([$c['progress'] ? ($c['progress']['pct'] . '% ' . $c['progress']['msg']) : null, $now, $c['id']]);
            continue;
        }
        $result = $c['status'] === 'done' ? ai_mr_json($c['result'] ?? new stdClass()) : null;
        if ($result !== null && strlen($result) > AI_MR_RESULT_MAX) $result = ai_mr_json(['truncated' => true]);
        $pdo->prepare("UPDATE aiimg_mr_cmds SET status=?, result_json=?, error=?, progress=NULL, updated_at=?, ended_at=? WHERE id=?")
            ->execute([$c['status'], $result, $c['status'] === 'failed' ? ($c['error'] ?: 'falhou') : null, $now, $now, $c['id']]);
        $acks[] = $c['id'];
    }
    if ($acks) $res['model_ack'] = array_values(array_unique($acks));
    // pedidos enviados e nunca confirmados (heartbeat perdido / agente reiniciado): volta à fila, 3 tentativas
    if ($rep !== null) {
        $lim = date('Y-m-d H:i:s', time() - 180);
        $st = $pdo->prepare("SELECT id, attempts FROM aiimg_mr_cmds WHERE server_id=? AND status='sent' AND sent_at < ?");
        $st->execute([$sid, $lim]);
        foreach ($st->fetchAll() as $r) {
            if (isset($reported[(int)$r['id']])) continue;
            if ((int)$r['attempts'] >= 3) $pdo->prepare("UPDATE aiimg_mr_cmds SET status='failed', error='o agente não confirmou o pedido', ended_at=? WHERE id=?")->execute([$now, $r['id']]);
            else $pdo->prepare("UPDATE aiimg_mr_cmds SET status='queued' WHERE id=?")->execute([$r['id']]);
        }
    }
    $set = $pdo->prepare("SELECT vram_budget_mb FROM aiimg_mr_server WHERE server_id=?");
    $set->execute([$sid]);
    $res['model_settings'] = ['vram_budget_mb' => ($b = $set->fetchColumn()) ? (int)$b : null];
    // as inferências são rápidas e seguem em lote; as operações pesadas (instalar, carregar…) continuam a ir poucas de cada vez
    $room = max(0, AI_MR_BATCH - ai_mr_open_infer($pdo, $sid, "'sent','running'"));
    $q = $pdo->prepare("SELECT * FROM aiimg_mr_cmds WHERE server_id=? AND status='queued' ORDER BY id LIMIT 60");
    $q->execute([$sid]);
    $out = []; $ops = 0;
    $send = $pdo->prepare("UPDATE aiimg_mr_cmds SET status='sent', sent_at=?, attempts=attempts+1 WHERE id=? AND status='queued'");
    foreach ($q->fetchAll() as $c) {
        if ($c['op'] === 'infer' ? $room-- <= 0 : $ops++ >= 5) continue;
        $send->execute([$now, $c['id']]);
        if (!$send->rowCount()) continue;   // o outro contacto do agente (agent_models) levou-o
        $item = ['id' => (int)$c['id'], 'op' => $c['op'], 'model' => $c['model_id'], 'version' => $c['version'],
                 'params' => $c['params_json'] ? (json_decode($c['params_json'], true) ?: new stdClass()) : new stdClass(),
                 'policy' => $c['policy_json'] ? json_decode($c['policy_json'], true) : null];
        if (in_array($c['op'], AI_MR_WITH_MANIFEST, true) && $c['model_id'] && $c['version']) {
            $v = ai_mr_version($pdo, (string)$c['model_id'], (string)$c['version']);
            if ($v && $v['status'] === 'approved' && $v['signature']) { $item['manifest'] = $v['signed_text']; $item['signature'] = $v['signature']; }
        }
        $out[] = $item;
    }
    if ($out) $res['model_cmds'] = $out;
    $res['model_fast'] = ai_mr_is_fast($pdo, $sid);   // agente 2.9.3+: passa a perguntar por agent_models de segundo a segundo
    if ($out || $res['model_fast']) $res['interval'] = min($res['interval'] ?? 30, 5);
}

// ───────────────────────── API web ─────────────────────────
function ai_mr_version(PDO $pdo, string $id, string $ver): ?array {
    $st = $pdo->prepare("SELECT * FROM aiimg_mr_versions WHERE model_id=? AND version=?");
    $st->execute([$id, $ver]);
    return $st->fetch() ?: null;
}
function ai_mr_version_public(array $v, bool $full): array {
    $m = json_decode($v['manifest'], true) ?: [];
    $o = ['model_id' => $v['model_id'], 'version' => $v['version'], 'status' => $v['status'], 'created_at' => $v['created_at'], 'approved_at' => $v['approved_at'], 'retired_at' => $v['retired_at'],
          'signed' => (bool)$v['signature'], 'tasks' => $m['tasks'] ?? [], 'license' => $m['license']['spdx'] ?? null, 'runtime' => $m['runtime']['type'] ?? 'python',
          'gpu' => !empty($m['requirements']['gpu']), 'vram_mb' => $m['requirements']['vram_mb'] ?? null, 'size' => array_sum(array_map(fn($w) => (int)($w['size'] ?? 0), $m['weights'] ?? []))];
    if ($full) $o['manifest'] = $m;
    return $o;
}
function ai_mr_can_infer(PDO $pdo, array $s, int $uid, bool $isAdmin): bool {
    if ($isAdmin || (int)$s['owner_id'] === $uid) return true;
    $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_project_members WHERE user_id=? AND role IN ('manager','researcher')");
    $st->execute([$uid]);
    if ((int)$st->fetchColumn() > 0) return true;
    // num projecto público de outra pessoa também se é investigador (o próprio não conta: ninguém ganha acesso por tornar público o seu)
    return $uid > 0 && ai_pj_row($pdo, "SELECT id FROM aiimg_projects WHERE public_role='researcher' AND status='active' AND owner_id<>? LIMIT 1", [$uid]) !== null;
}
function ai_mr_cmd_public(array $c, array $names, bool $withResult): array {
    return ['id' => (int)$c['id'], 'server_id' => (int)$c['server_id'], 'model_id' => $c['model_id'], 'version' => $c['version'], 'op' => $c['op'], 'status' => $c['status'],
            'progress' => $c['progress'], 'error' => $c['error'], 'requested_by' => $names[$c['requested_by']] ?? null, 'created_at' => $c['created_at'], 'ended_at' => $c['ended_at'],
            'result' => $withResult && $c['result_json'] ? json_decode($c['result_json'], true) : null, 'has_result' => (bool)$c['result_json']];
}

function ai_mr_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $in, array $get, array $names = []): array {
    $post = function () use ($method) { if ($method !== 'POST') ai_pj_fail(405, 'POST'); };
    $now = date('Y-m-d H:i:s');
    switch ($action) {
    case 'mr_list': {
        $models = [];
        foreach ($pdo->query("SELECT * FROM aiimg_mr_models ORDER BY model_id")->fetchAll() as $m) $models[$m['model_id']] = ['model_id' => $m['model_id'], 'name' => $m['name'], 'description' => $m['description'], 'versions' => []];
        foreach ($pdo->query("SELECT * FROM aiimg_mr_versions ORDER BY id")->fetchAll() as $v)
            if (isset($models[$v['model_id']])) $models[$v['model_id']]['versions'][] = ai_mr_version_public($v, false);
        $servers = [];
        foreach ($pdo->query("SELECT id, name, owner_id, last_seen, runtime_json FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY name")->fetchAll() as $s) {
            $rt = $s['runtime_json'] ? (json_decode($s['runtime_json'], true) ?: []) : [];
            $bud = $pdo->prepare("SELECT vram_budget_mb FROM aiimg_mr_server WHERE server_id=?");
            $bud->execute([$s['id']]);
            $servers[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'owner' => $names[$s['owner_id']] ?? null, 'can_manage' => $isAdmin || (int)$s['owner_id'] === $uid,
                          'can_infer' => ai_mr_can_infer($pdo, $s, $uid, $isAdmin), 'last_seen' => $s['last_seen'], 'supported' => in_array('modelrt', (array)($rt['features'] ?? []), true),
                          'modelrt' => $rt['modelrt'] ?? null, 'budget_mb' => ($b = $bud->fetchColumn()) ? (int)$b : null];
        }
        return ['models' => array_values($models), 'servers' => $servers, 'is_admin' => $isAdmin, 'tasks' => AI_MR_TASKS, 'policy_default' => AI_MR_POLICY_DEFAULT];
    }
    case 'mr_get': {
        $v = ai_mr_version($pdo, (string)($get['model_id'] ?? ''), (string)($get['version'] ?? ''));
        if (!$v) ai_pj_fail(404, 'Versão não encontrada');
        return ai_mr_version_public($v, true) + ['signed_text' => $isAdmin ? $v['signed_text'] : null];
    }
    case 'mr_validate': {   // valida sem gravar (a interface mostra os erros ao escrever)
        $post();
        [$n, $errs] = ai_mr_norm_manifest($in['manifest'] ?? null);
        return ['ok' => !$errs, 'errors' => $errs, 'manifest' => $n];
    }
    case 'mr_save': {       // cria/substitui um RASCUNHO (versões aprovadas nunca mudam: cria-se uma versão nova)
        $post();
        if (!$isAdmin) ai_pj_fail(403, 'Só administradores definem modelos');
        [$n, $errs] = ai_mr_norm_manifest($in['manifest'] ?? null);
        if ($errs) ai_pj_fail(422, 'Manifesto inválido: ' . implode('; ', array_slice($errs, 0, 6)));
        $v = ai_mr_version($pdo, $n['id'], $n['version']);
        if ($v && $v['status'] !== 'draft') ai_pj_fail(409, 'A versão ' . $n['version'] . ' já está ' . ($v['status'] === 'approved' ? 'aprovada' : 'retirada') . ' e é imutável: cria uma versão nova');
        $pdo->prepare(ai_ds_sqlite($pdo) ? "INSERT OR IGNORE INTO aiimg_mr_models (model_id, name, description, created_by, created_at) VALUES (?,?,?,?,?)"
                                          : "INSERT IGNORE INTO aiimg_mr_models (model_id, name, description, created_by, created_at) VALUES (?,?,?,?,?)")
            ->execute([$n['id'], $n['name'], $n['description'], $uid, $now]);
        $pdo->prepare("UPDATE aiimg_mr_models SET name=?, description=? WHERE model_id=?")->execute([$n['name'], $n['description'], $n['id']]);
        if ($v) $pdo->prepare("UPDATE aiimg_mr_versions SET manifest=? WHERE id=?")->execute([ai_mr_json($n), $v['id']]);
        else $pdo->prepare("INSERT INTO aiimg_mr_versions (model_id, version, manifest, status, created_by, created_at) VALUES (?,?,?,'draft',?,?)")->execute([$n['id'], $n['version'], ai_mr_json($n), $uid, $now]);
        return ['ok' => true, 'model_id' => $n['id'], 'version' => $n['version']];
    }
    case 'mr_approve': {
        $post();
        if (!$isAdmin) ai_pj_fail(403, 'Só administradores aprovam modelos');
        $v = ai_mr_version($pdo, (string)($in['model_id'] ?? ''), (string)($in['version'] ?? ''));
        if (!$v) ai_pj_fail(404, 'Versão não encontrada');
        if ($v['status'] !== 'draft') ai_pj_fail(409, 'Só se aprovam rascunhos');
        [$n, $errs] = ai_mr_norm_manifest(json_decode($v['manifest'], true));
        if ($errs) ai_pj_fail(422, 'Manifesto inválido: ' . implode('; ', array_slice($errs, 0, 4)));
        $text = ai_mr_signed_text($n, time());
        $pdo->prepare("UPDATE aiimg_mr_versions SET status='approved', signed_text=?, signature=?, sha=?, approved_by=?, approved_at=? WHERE id=? AND status='draft'")
            ->execute([$text, ai_sign($text), hash('sha256', $text), $uid, $now, $v['id']]);
        return ['ok' => true];
    }
    case 'mr_retire': case 'mr_reactivate': {
        $post();
        if (!$isAdmin) ai_pj_fail(403, 'Só administradores');
        $v = ai_mr_version($pdo, (string)($in['model_id'] ?? ''), (string)($in['version'] ?? ''));
        if (!$v) ai_pj_fail(404, 'Versão não encontrada');
        if ($action === 'mr_retire') {
            if ($v['status'] !== 'approved') ai_pj_fail(409, 'Só se retiram versões aprovadas');
            $pdo->prepare("UPDATE aiimg_mr_versions SET status='retired', retired_at=? WHERE id=?")->execute([$now, $v['id']]);
        } else {
            if ($v['status'] !== 'retired') ai_pj_fail(409, 'Só se reactivam versões retiradas');
            $pdo->prepare("UPDATE aiimg_mr_versions SET status='approved', retired_at=NULL WHERE id=?")->execute([$v['id']]);   // o texto assinado mantém-se (imutável)
        }
        return ['ok' => true];
    }
    case 'mr_server_set': {   // orçamento de VRAM reservado aos modelos neste servidor (dono/admin)
        $post();
        $s = ai_mr_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin, true);
        $b = $in['vram_budget_mb'] ?? null;
        if ($b !== null && $b !== '' && ai_mr_int($b, 256, 2097152) === null) ai_pj_fail(422, 'vram_budget_mb: inteiro entre 256 e 2097152 (ou vazio = sem orçamento)');
        $b = ($b === null || $b === '') ? null : (int)$b;
        $pdo->prepare(ai_ds_sqlite($pdo) ? "REPLACE INTO aiimg_mr_server (server_id, vram_budget_mb, updated_by, updated_at) VALUES (?,?,?,?)"
                                          : "REPLACE INTO aiimg_mr_server (server_id, vram_budget_mb, updated_by, updated_at) VALUES (?,?,?,?)")->execute([$s['id'], $b, $uid, $now]);
        return ['ok' => true];
    }
    case 'mr_cmd': {
        $post();
        $op = (string)($in['op'] ?? '');
        if (!in_array($op, AI_MR_OPS, true)) ai_pj_fail(422, 'Operação desconhecida');
        $infer = $op === 'infer';
        $s = ai_mr_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin, !$infer);
        if ($infer && !ai_mr_can_infer($pdo, $s, $uid, $isAdmin)) ai_pj_fail(403, 'Precisas de pertencer a um projecto (gestor ou investigador) para executar modelos');
        $rt = $s['runtime_json'] ? (json_decode($s['runtime_json'], true) ?: []) : [];
        if (!in_array('modelrt', (array)($rt['features'] ?? []), true)) ai_pj_fail(409, 'O agente deste servidor não tem o Model Runtime (precisa da versão 2.8 ou superior)');
        $mid = (string)($in['model_id'] ?? ''); $ver = (string)($in['version'] ?? '');
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/', $mid) || !preg_match('/^\d+(\.\d+){1,3}([-+][A-Za-z0-9.]{1,20})?$/', $ver)) ai_pj_fail(422, 'Modelo/versão inválidos');
        $v = ai_mr_version($pdo, $mid, $ver);
        if (!in_array($op, ['import', 'unload', 'remove'], true) && !$v) ai_pj_fail(404, 'Versão não registada');   // descarregar/remover também se pode o que já não está no registo
        if (in_array($op, AI_MR_NEEDS_APPROVED, true) && $v['status'] !== 'approved') ai_pj_fail(409, 'A versão ' . $ver . ' não está aprovada');
        $params = is_array($in['params'] ?? null) ? $in['params'] : [];
        $policy = null;
        if (isset($in['policy'])) {
            $e = [];
            $policy = array_intersect_key(is_array($in['policy']) ? $in['policy'] : [], AI_MR_POLICY_DEFAULT);
            ai_mr_norm_policy($policy, false, $e);
            if ($e) ai_pj_fail(422, implode('; ', $e));
        }
        if ($op === 'policy' && isset($params['pinned'])) $params = ['pinned' => !empty($params['pinned'])];
        if ($op === 'import') {
            if (!isset($params['dir']) || !is_string($params['dir']) || !preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}(/[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}){0,4}$~', $params['dir']) || in_array('..', explode('/', $params['dir']), true))
                ai_pj_fail(422, 'dir: pasta relativa à área de modelos do agente (ex.: _import/yolo)');
            $params = ['dir' => $params['dir']];
        }
        if ($infer) {
            $man = json_decode($v['manifest'], true);
            $task = (string)($params['task'] ?? (count($man['tasks'] ?? []) === 1 ? $man['tasks'][0] : ''));
            if (!in_array($task, $man['tasks'] ?? [], true)) ai_pj_fail(422, 'tarefa não suportada (' . implode(', ', $man['tasks'] ?? []) . ')');
            $params = ['task' => $task, 'inputs' => $params['inputs'] ?? new stdClass(), 'auto_load' => ($params['auto_load'] ?? true) !== false,
                       'timeout' => max(1, min(600, (int)($params['timeout'] ?? 120))), 'load_params' => is_array($params['load_params'] ?? null) ? $params['load_params'] : new stdClass()];
            if (strlen(ai_mr_json($params)) > AI_MR_INFER_MAX) ai_pj_fail(413, 'Pedido demasiado grande (usa imagens do ai-raw por sha256, não dados inline)');
        }
        if (in_array($op, ['load', 'update'], true)) $params = ['load_params' => is_array($params['load_params'] ?? null) ? $params['load_params'] : new stdClass(),
                                                                'remove_old' => !empty($params['remove_old']), 'load' => !empty($params['load'])];
        $dup = $pdo->prepare("SELECT id FROM aiimg_mr_cmds WHERE server_id=? AND model_id=? AND version=? AND op=? AND status IN ('queued','sent','running') LIMIT 1");
        $dup->execute([$s['id'], $mid, $ver, $op]);
        if (!$infer && ($d = $dup->fetchColumn())) ai_pj_fail(409, 'Já há um pedido igual em curso (#' . $d . ')');
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM aiimg_mr_cmds WHERE server_id=? AND status IN ('queued','sent','running')");
        $cnt->execute([$s['id']]);
        if ((int)$cnt->fetchColumn() >= 40) ai_pj_fail(429, 'Fila de pedidos deste servidor cheia');
        $pdo->prepare("INSERT INTO aiimg_mr_cmds (server_id, model_id, version, op, params_json, policy_json, status, requested_by, created_at) VALUES (?,?,?,?,?,?,'queued',?,?)")
            ->execute([$s['id'], $mid, $ver, $op, ai_mr_json($params ?: new stdClass()), $policy ? ai_mr_json($policy) : null, $uid, $now]);
        $id = (int)$pdo->lastInsertId();
        if ($infer) ai_mr_warm($pdo, (int)$s['id'], 60);   // o pedido seguinte da mesma pessoa não espera 30 s
        if (!$infer) ai_history($pdo, (int)$s['id'], 'model', null, null, "modelo $mid $ver: $op (pedido #$id)");
        return ['ok' => true, 'id' => $id];
    }
    case 'mr_cmd_get': case 'mr_cmds': {
        if ($action === 'mr_cmd_get') {
            $st = $pdo->prepare("SELECT * FROM aiimg_mr_cmds WHERE id=?");
            $st->execute([(int)($get['id'] ?? 0)]);
            $c = $st->fetch();
            if (!$c) ai_pj_fail(404, 'Pedido não encontrado');
            $s = ai_mr_server($pdo, (int)$c['server_id'], $uid, $isAdmin, false);
            $see = $isAdmin || (int)$c['requested_by'] === $uid || (int)$s['owner_id'] === $uid;
            return ['cmd' => ai_mr_cmd_public($c, $names, $see)];
        }
        $sid = (int)($get['server_id'] ?? 0);
        $q = $sid ? $pdo->prepare("SELECT * FROM aiimg_mr_cmds WHERE server_id=? ORDER BY id DESC LIMIT 60") : $pdo->prepare("SELECT * FROM aiimg_mr_cmds WHERE ?=0 ORDER BY id DESC LIMIT 60");
        $q->execute([$sid]);
        $owners = [];
        foreach ($pdo->query("SELECT id, owner_id FROM aiimg_servers")->fetchAll() as $r) $owners[(int)$r['id']] = (int)$r['owner_id'];
        return ['cmds' => array_map(fn($c) => ai_mr_cmd_public($c, $names, $isAdmin || (int)$c['requested_by'] === $uid || ($owners[(int)$c['server_id']] ?? 0) === $uid), $q->fetchAll())];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
    return [];
}
function ai_mr_server(PDO $pdo, int $id, int $uid, bool $isAdmin, bool $manage): array {
    $st = $pdo->prepare("SELECT * FROM aiimg_servers WHERE id=? AND token_hash IS NOT NULL");
    $st->execute([$id]);
    $s = $st->fetch();
    if (!$s) ai_pj_fail(404, 'Servidor não encontrado');
    if ($manage && (int)$s['owner_id'] !== $uid && !$isAdmin) ai_pj_fail(403, 'Só o dono do servidor ou um administrador pode fazer isto');
    return $s;
}
