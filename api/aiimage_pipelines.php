<?php
// AI Image → Pipelines: pipelines reutilizáveis, versionados e com proveniência.
//
// - Um pipeline é um documento JSON (pk-pipeline/1): nós, ligações e definições. Cada gravação cria uma versão IMUTÁVEL com o seu SHA-256.
// - Um nó é uma operação do catálogo fechado de api/aiimage_pipeline_ops.php: o documento nunca leva comandos, código nem tipos de tarefa livres.
// - O PK não processa nada pesado: guarda o estado, lança tarefas no Job Manager através dos módulos existentes e lê os resultados aos bocados.
//   A máquina de estados avança no contacto dos agentes (ai_pl_sync) e quando alguém tem a página da execução aberta; não há processos no PK.
// - Cada linha de aiimg_pl_nodes é um checkpoint: o que terminou não se repete ao retomar. Um nó igual (operação, parâmetros e entradas) aproveita
//   o resultado de outra execução do mesmo projecto (cache).
// - Quem lança (ou activa um disparo automático) é o dono da execução: cada passo corre com as permissões dessa pessoa nesse momento.
// - Publicar, treinar, usar GPU em muitas imagens ou deixar um agente correr sozinho pede confirmação explícita, ligada à versão exacta do pipeline.
if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) { http_response_code(404); exit; }
require_once __DIR__ . '/aiimage_pipeline_ops.php';

const AI_PL_FORMAT = 'pk-pipeline/1';
const AI_PL_RUN_FORMAT = 'pk-pipeline-run/1';
const AI_PL_ACTIONS = ['pl_options', 'pl_list', 'pl_get', 'pl_validate', 'pl_save', 'pl_archive', 'pl_check', 'pl_run', 'pl_runs', 'pl_run_get', 'pl_cancel', 'pl_resume', 'pl_provenance', 'pl_origin', 'pl_trigger_save', 'pl_trigger_off'];
const AI_PL_GET = ['pl_options', 'pl_list', 'pl_get', 'pl_runs', 'pl_run_get', 'pl_provenance', 'pl_origin'];
const AI_PL_NODES_MAX = 40;
const AI_PL_EDGES_MAX = 200;
const AI_PL_OPEN_PER_USER = 10;
const AI_PL_LOCK = 300;          // segundos: um pedido que morra a meio não prende a execução
const AI_PL_STALE = 600;         // um arranque sem resposta ao fim disto conta como interrompido
const AI_PL_HEAVY = 1000;        // imagens × modelos a partir das quais se pede confirmação
const AI_PL_PLUGIN = ['import' => 'pkio.ds_import', 'prepare' => 'pkmedia.prepare', 'embed' => 'pkdino.embed', 'similar' => 'pkdino.analyze', 'detect' => 'pkgrounding.batch', 'segment' => 'pksam3.batch', 'classify' => 'pkvlm.batch', 'agentic' => 'pkagentic.run'];

function ai_pl_schema(PDO $pdo): void {
    $l = ai_ds_sqlite($pdo); $id = $l ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT AUTO_INCREMENT PRIMARY KEY'; $dt = $l ? 'TEXT' : 'DATETIME'; $big = $l ? 'TEXT' : 'MEDIUMTEXT';
    $o = $l ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'; $ix = fn(string $s) => $l ? '' : ", $s";
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_pipelines (id $id, uuid CHAR(36) NOT NULL UNIQUE, project_id INT NOT NULL, name VARCHAR(120) NOT NULL, description VARCHAR(1000) NULL, number INT NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'active',
        created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL" . $ix('INDEX idx_pj (project_id, status)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_pl_versions (id $id, pipeline_id BIGINT NOT NULL, number INT NOT NULL, doc_json $big NOT NULL, sha256 CHAR(64) NOT NULL, note VARCHAR(300) NULL, created_by INT NOT NULL, created_at $dt NOT NULL, UNIQUE (pipeline_id, number))$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_pl_runs (id $id, uuid CHAR(36) NOT NULL UNIQUE, pipeline_id BIGINT NOT NULL, number INT NOT NULL, version_sha CHAR(64) NOT NULL, project_id INT NOT NULL, dataset_id INT NULL, name VARCHAR(160) NOT NULL, status VARCHAR(12) NOT NULL,
        source VARCHAR(10) NOT NULL, trigger_id BIGINT NULL, confirm_json TEXT NULL, no_cache INT NOT NULL DEFAULT 0, resumed INT NOT NULL DEFAULT 0, error VARCHAR(500) NULL, lock_until BIGINT NOT NULL DEFAULT 0, checked_at BIGINT NOT NULL DEFAULT 0,
        created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL, ended_at $dt NULL" . $ix('INDEX idx_pl (pipeline_id, id), INDEX idx_st (status, checked_at), INDEX idx_tr (trigger_id)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_pl_nodes (id $id, run_id BIGINT NOT NULL, node VARCHAR(40) NOT NULL, op VARCHAR(20) NOT NULL, label VARCHAR(80) NOT NULL, pos INT NOT NULL, project_id INT NOT NULL, status VARCHAR(12) NOT NULL, attempt INT NOT NULL DEFAULT 0, next_at BIGINT NOT NULL DEFAULT 0,
        cache_key CHAR(64) NULL, cached_from BIGINT NULL, params_json $big NULL, inputs_json $big NULL, state_json $big NULL, output_json $big NULL, images_json $big NULL, stop VARCHAR(300) NULL, error VARCHAR(500) NULL,
        started_at $dt NULL, updated_at $dt NOT NULL, ended_at $dt NULL, UNIQUE (run_id, node)" . $ix('INDEX idx_cache (cache_key, status)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_pl_refs (id $id, run_id BIGINT NOT NULL, node VARCHAR(40) NOT NULL, kind VARCHAR(16) NOT NULL, ref VARCHAR(160) NOT NULL, attempt INT NOT NULL, created_at $dt NOT NULL" . $ix('INDEX idx_ref (ref), INDEX idx_run (run_id, node)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_pl_events (id $id, run_id BIGINT NOT NULL, node VARCHAR(40) NULL, level VARCHAR(8) NOT NULL, msg VARCHAR(600) NOT NULL, created_at $dt NOT NULL" . $ix('INDEX idx_run (run_id, id)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_pl_seen (scope VARCHAR(80) NOT NULL, sha256 CHAR(64) NOT NULL, PRIMARY KEY (scope, sha256))$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_pl_triggers (id $id, uuid CHAR(36) NOT NULL UNIQUE, pipeline_id BIGINT NOT NULL, number INT NOT NULL, dataset_id INT NULL, kind VARCHAR(10) NOT NULL, config_json TEXT NOT NULL, confirm_json TEXT NULL, state_json TEXT NULL, enabled INT NOT NULL DEFAULT 1,
        next_at BIGINT NOT NULL, fails INT NOT NULL DEFAULT 0, last_error VARCHAR(500) NULL, last_run_id BIGINT NULL, created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL" . $ix('INDEX idx_due (enabled, next_at), INDEX idx_pl (pipeline_id)') . ")$o");
    if ($l) foreach (['refs (ref)', 'refs (run_id, node)', 'nodes (cache_key, status)', 'events (run_id, id)', 'runs (pipeline_id, id)'] as $i => $t) $pdo->exec("CREATE INDEX IF NOT EXISTS idx_pl_$i ON aiimg_pl_$t");
}

// ───────────────────────── documento ─────────────────────────
// Um parâmetro → [valor normalizado, problema|null]. Valor do tipo errado = 422 (documento mal feito); valor por preencher = problema (grava-se, mas não se executa).
function ai_pl_param(array $d, $v, string $lab): array {
    $bad = fn(string $t) => ai_pj_fail(422, "$lab: $t"); $req = !empty($d['req']); $miss = $req ? 'falta preencher' : null;
    if ($v === null) $v = $d['def'];
    switch ($d['t']) {
    case 'int': if (is_string($v) && preg_match('/^-?\d{1,9}$/D', $v)) $v = (int)$v; if (is_float($v) && $v === floor($v)) $v = (int)$v;
        if (!is_int($v) || $v < $d['min'] || $v > $d['max'] || (isset($d['step']) && $v % $d['step'])) $bad("inteiro entre {$d['min']} e {$d['max']}" . (isset($d['step']) ? ", múltiplo de {$d['step']}" : '')); return [$v, null];
    case 'num': if (!is_numeric($v) || $v < $d['min'] || $v > $d['max']) $bad("número entre {$d['min']} e {$d['max']}"); return [round((float)$v, 6), null];
    case 'bool': if (!is_bool($v)) $bad('sim ou não'); return [$v, null];
    case 'enum': $v = is_int($v) ? (string)$v : $v; if (!is_string($v) || !isset($d['values'][$v])) $bad('opção desconhecida'); return [$v, null];
    case 'multi': if (!is_array($v)) $bad('lista de opções'); foreach ($v as $e) if (!is_string($e) || !isset($d['values'][$e])) $bad('opção desconhecida'); $v = array_values(array_unique($v)); return [$v, $v ? null : 'escolhe pelo menos uma opção'];
    case 'text': case 'long': if (!is_string($v)) $bad('texto'); if (mb_strlen($v) > $d['max']) $bad("até {$d['max']} caracteres"); $v = ai_pj_text($v, $d['max'], $d['t'] === 'long'); return [$v, $v === '' ? $miss : null];
    case 'model':
        if (!$v) return [null, $miss];
        if (!is_array($v) || !is_string($v['id'] ?? null) || !is_string($v['version'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $v['id']) || !preg_match('/^[\w.+-]{1,64}$/D', $v['version'])) $bad('modelo e versão do Model Registry');
        return [['id' => $v['id'], 'version' => $v['version']], null];
    case 'prompts': {
        if (!is_array($v) || count($v) > 50) $bad('até 50 frases'); $o = []; $m = null;
        foreach ($v as $q) {
            if (!is_array($q) || !is_string($q['class'] ?? null) || !is_string($q['text'] ?? null)) $bad('pares classe e frase');
            $c = ai_pj_text($q['class'], 120); $t = ai_pj_text($q['text'], 200); if ($c === '' && $t === '') continue;
            if ($c === '' || $t === '') $m = 'há uma classe sem frase, ou uma frase sem classe';
            $o[] = ['class' => $c, 'text' => $t];
        }
        return [$o, $m ?? ($o ? null : $miss)];
    }
    case 'classes': if (!is_array($v) || count($v) > 200 || array_filter($v, fn($e) => !is_string($e) || mb_strlen($e) > 120)) $bad('lista de nomes de classes'); return [array_values(array_unique(array_filter(array_map(fn($e) => ai_pj_text($e, 120), $v), 'strlen'))), null];
    case 'users': if (!is_array($v) || count($v) > 50 || array_filter($v, fn($e) => !is_int($e) || $e < 1)) $bad('lista de pessoas'); return [array_values(array_unique($v)), null];
    case 'user': case 'dataset': case 'server': case 'connection': $v = $v ?: 0; if (is_string($v) && ctype_digit($v)) $v = (int)$v; if (!is_int($v) || $v < 0) $bad('escolha inválida'); return [$v, $v ? null : $miss];
    }
    $bad('tipo desconhecido');
    return [];
}
function ai_pl_shown(array $d, array $p): bool { foreach ($d['show'] ?? [] as $k => $vals) if (!in_array($p[$k] ?? null, $vals, true)) return false; return true; }
function ai_pl_out_type(string $op, array $p, string $port): ?string {
    $o = ai_pl_ops()[$op]; if ($b = $o['out_by'][$port] ?? null) return $b[1][$p[$b[0]]] ?? null;
    return $o['out'][$port] ?? null;
}
// Documento recebido → [documento normalizado (o mesmo conteúdo dá sempre o mesmo SHA-256), problemas [{node?, param?, port?, edge?, msg}]]
function ai_pl_doc($d): array {
    if (!is_array($d) || ($d['format'] ?? AI_PL_FORMAT) !== AI_PL_FORMAT) ai_pj_fail(422, 'Documento: o formato tem de ser ' . AI_PL_FORMAT);
    if ($x = array_diff(array_keys($d), ['format', 'nodes', 'edges', 'settings', 'name', 'description', 'sha256'])) ai_pj_fail(422, 'Campo desconhecido no documento: ' . mb_substr(implode(', ', $x), 0, 80));
    $N = is_array($d['nodes'] ?? null) ? array_values($d['nodes']) : ai_pj_fail(422, 'nodes: lista de nós'); $E = is_array($d['edges'] ?? []) ? array_values($d['edges'] ?? []) : ai_pj_fail(422, 'edges: lista de ligações');
    if (count($N) > AI_PL_NODES_MAX || count($E) > AI_PL_EDGES_MAX) ai_pj_fail(422, 'Até ' . AI_PL_NODES_MAX . ' nós e ' . AI_PL_EDGES_MAX . ' ligações');
    $ops = ai_pl_ops(); $nodes = $probs = $edges = [];
    foreach ($N as $n) {
        $id = is_array($n) ? ($n['id'] ?? null) : null;
        if (!is_string($id) || !preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $id)) ai_pj_fail(422, 'Nó sem identificador válido (minúsculas, números e _)');
        if (isset($nodes[$id])) ai_pj_fail(422, "Há dois nós com o identificador $id");
        if ($k = array_diff(array_keys($n), ['id', 'op', 'v', 'label', 'params', 'position'])) ai_pj_fail(422, "$id: campo desconhecido " . mb_substr(implode(', ', $k), 0, 60));
        $op = $n['op'] ?? null; if (!is_string($op) || !isset($ops[$op])) ai_pj_fail(422, "$id: operação não registada na plataforma");
        if (($n['v'] ?? $ops[$op]['v']) !== $ops[$op]['v']) ai_pj_fail(422, "$id: versão da operação $op não suportada");
        $lab = ai_pj_text($n['label'] ?? '', 80) ?: $ops[$op]['label']; $in = is_array($n['params'] ?? []) ? ($n['params'] ?? []) : ai_pj_fail(422, "$lab: params"); $p = [];
        if ($k = array_diff(array_keys($in), array_keys($ops[$op]['params']))) ai_pj_fail(422, "$lab: parâmetro desconhecido " . mb_substr(implode(', ', $k), 0, 60));
        $q = []; foreach ($ops[$op]['params'] as $k => $sp) { [$p[$k], $e] = ai_pl_param($sp, $in[$k] ?? null, "$lab — {$sp['label']}"); if ($e) $q[$k] = $e; }
        foreach ($q as $k => $e) if (ai_pl_shown($ops[$op]['params'][$k], $p)) $probs[] = ['node' => $id, 'param' => $k, 'msg' => "$lab — {$ops[$op]['params'][$k]['label']}: $e"];
        $xy = is_array($n['position'] ?? null) ? $n['position'] : []; $c = fn($v) => is_numeric($v) ? (int)max(-100000, min(100000, round((float)$v))) : 0;
        $nodes[$id] = ['id' => $id, 'op' => $op, 'v' => $ops[$op]['v'], 'label' => $lab, 'params' => $p, 'position' => ['x' => $c($xy['x'] ?? 0), 'y' => $c($xy['y'] ?? 0)]];
    }
    $seen = $used = [];
    foreach ($E as $e) {
        $f = is_array($e) ? ($e['from'] ?? null) : null; $t = is_array($e) ? ($e['to'] ?? null) : null;
        if (!is_array($f) || !is_array($t) || !is_string($f['node'] ?? null) || !is_string($t['node'] ?? null) || !is_string($f['port'] ?? null) || !is_string($t['port'] ?? null)) ai_pj_fail(422, 'Ligação: {from: {node, port}, to: {node, port}}');
        if (!isset($nodes[$f['node']], $nodes[$t['node']])) ai_pj_fail(422, 'Ligação a um nó que não existe');
        $a = $nodes[$f['node']]; $b = $nodes[$t['node']]; $k = "{$a['id']}.{$f['port']}>{$b['id']}.{$t['port']}"; $ot = ai_pl_out_type($a['op'], $a['params'], $f['port']); $ip = $ops[$b['op']]['in'][$t['port']] ?? null;
        if (!$ot) ai_pj_fail(422, "{$a['label']}: não tem a saída {$f['port']}"); if (!$ip) ai_pj_fail(422, "{$b['label']}: não tem a entrada {$t['port']}");
        if (isset($seen[$k])) continue; $seen[$k] = 1;
        if ($a['id'] === $b['id']) ai_pj_fail(422, "{$a['label']}: um nó não se liga a si próprio");
        if (!in_array($ot, AI_PL_ACCEPTS[$ip[0]], true)) $probs[] = ['node' => $b['id'], 'port' => $t['port'], 'edge' => $k, 'msg' => "{$a['label']} → {$b['label']}: sai «" . AI_PL_TYPES[$ot] . '» e a entrada precisa de «' . AI_PL_TYPES[$ip[0]] . '»'];
        if (empty($ip[2]) && isset($used["{$b['id']}.{$t['port']}"])) $probs[] = ['node' => $b['id'], 'port' => $t['port'], 'edge' => $k, 'msg' => "{$b['label']}: a entrada «" . AI_PL_TYPES[$ip[0]] . '» só aceita uma ligação'];
        $used["{$b['id']}.{$t['port']}"] = 1; $edges[] = ['from' => ['node' => $a['id'], 'port' => $f['port']], 'to' => ['node' => $b['id'], 'port' => $t['port']]];
    }
    foreach ($nodes as $n) {
        foreach ($ops[$n['op']]['in'] as $port => $ip) if ($ip[1] && !isset($used["{$n['id']}.$port"])) $probs[] = ['node' => $n['id'], 'port' => $port, 'msg' => "{$n['label']}: falta ligar a entrada «" . AI_PL_TYPES[$ip[0]] . '»'];
        if (($o1 = $ops[$n['op']]['need_one'] ?? null) && !array_filter($o1, fn($q) => isset($used["{$n['id']}.$q"]))) $probs[] = ['node' => $n['id'], 'port' => $o1[0], 'msg' => "{$n['label']}: liga pelo menos uma destas entradas: " . implode(', ', array_map(fn($q) => AI_PL_TYPES[$ops[$n['op']]['in'][$q][0]], $o1))];
    }
    if (!$nodes) $probs[] = ['msg' => 'O pipeline ainda não tem operações'];
    $doc = ['format' => AI_PL_FORMAT, 'nodes' => array_values($nodes), 'edges' => $edges]; 
    if (ai_pl_order($doc) === null) $probs[] = ['msg' => 'As ligações formam um ciclo: um pipeline tem de ter princípio e fim'];
    $s = is_array($d['settings'] ?? null) ? $d['settings'] : []; if ($k = array_diff(array_keys($s), ['max_parallel', 'retries', 'cache', 'on_fail', 'server_id'])) ai_pj_fail(422, 'settings: ' . mb_substr(implode(', ', $k), 0, 60));
    $g = fn(string $k, array $sp) => ai_pl_param($sp, $s[$k] ?? null, $sp['label'])[0];
    $doc['settings'] = ['max_parallel' => $g('max_parallel', ['t' => 'int', 'label' => 'Nós ao mesmo tempo', 'min' => 1, 'max' => 8, 'def' => 3]), 'retries' => $g('retries', ['t' => 'int', 'label' => 'Tentativas automáticas', 'min' => 0, 'max' => 5, 'def' => 1]), 'cache' => $g('cache', ['t' => 'bool', 'label' => 'Cache', 'def' => true]),
        'on_fail' => $g('on_fail', ['t' => 'enum', 'label' => 'Quando um nó falha', 'values' => ['continue' => 1, 'stop' => 1], 'def' => 'continue']), 'server_id' => $g('server_id', ['t' => 'server', 'label' => 'Servidor', 'def' => 0])];
    return [$doc, $probs];
}
function ai_pl_sha(array $doc): string { return hash('sha256', ai_ds_json($doc)); }
function ai_pl_order(array $doc): ?array {   // ordem de execução, ou null se houver um ciclo
    $in = array_fill_keys(array_column($doc['nodes'], 'id'), 0); $out = [];
    foreach ($doc['edges'] as $e) { $in[$e['to']['node']]++; $out[$e['from']['node']][] = $e['to']['node']; }
    $q = array_keys(array_filter($in, fn($n) => !$n)); $o = [];
    while ($q) { $a = array_shift($q); $o[] = (string)$a; foreach ($out[$a] ?? [] as $b) if (!--$in[$b]) $q[] = $b; }
    return count($o) === count($in) ? $o : null;
}

// ───────────────────────── verificar antes de executar ─────────────────────────
// O que falta, avisos, e o que precisa de confirmação explícita. `token` prende a confirmação a esta versão, este dataset e esta lista.
function ai_pl_check(PDO $pdo, array $doc, array $probs, int $pid, ?int $did, int $uid, bool $adm): array {
    $ops = ai_pl_ops(); $needs = $warn = []; $of = $im = []; $srv = array_column(ai_ag_servers($pdo, $uid, $adm), null, 'id'); $P = array_column($doc['nodes'], null, 'id'); $memo = []; $gpu = 0;
    $bad = function (?string $n, string $m, ?string $k = null) use (&$probs) { $probs[] = array_filter(['node' => $n, 'param' => $k, 'msg' => $m]); };
    $ctx = function (int $d) use ($pdo, $uid, $adm, &$memo) { if (!array_key_exists($d, $memo)) try { $memo[$d] = ai_ds_ctx($pdo, $d, $uid, $adm); } catch (AiPjError $e) { $memo[$d] = null; } return $memo[$d]; };
    if (!ai_pj_can(ai_pj_ctx($pdo, $pid, $uid, $adm), 'run')) $bad(null, 'O teu papel neste projecto não permite lançar pipelines');
    foreach (ai_pl_order($doc) ?? [] as $id) {
        $n = $P[$id]; $o = $ops[$n['op']]; $p = $n['params']; $L = $n['label'];
        if (isset($o['params']['dataset_id'])) { $of[$id] = $p['dataset_id'] ?: $did; if (!$of[$id]) $bad($id, "$L: escolhe um dataset, ou lança o pipeline com um dataset no topo da página", 'dataset_id'); $im[$id] = $p['limit'] ?? AI_PL_IMAGES_MAX; }
        else foreach ($doc['edges'] as $e) if ($e['to']['node'] === $id && $e['to']['port'] !== 'after' && isset($of[$e['from']['node']])) { $of[$id] ??= $of[$e['from']['node']]; $im[$id] = max($im[$id] ?? 0, $im[$e['from']['node']]); }
        $c = !empty($of[$id]) ? $ctx($of[$id]) : null;
        if (!empty($of[$id])) {
            if (!$c) { $bad($id, "$L: não tens acesso ao dataset"); continue; }
            if (!in_array($o['cap'], $c['caps'], true)) $bad($id, "$L: o teu papel não permite " . (AI_PJ_CAPS[$o['cap']] ?? $o['cap']) . " em {$c['d']['name']}");
            if ((int)$c['d']['project_id'] !== $pid) $bad($id, "$L: {$c['d']['name']} é de outro projecto", isset($o['params']['dataset_id']) ? 'dataset_id' : null);
            if (ai_agg_is($pdo, (int)$of[$id])) $bad($id, "$L: {$c['d']['name']} é um agregado; usa os datasets de origem");
            if ($n['op'] === 'dataset') $im[$id] = min($im[$id], (int)ai_pj_row($pdo, 'SELECT COUNT(DISTINCT m.item_id) AS n FROM aiimg_ds_members m JOIN aiimg_ds_versions v ON v.id=m.version_id WHERE v.id=(SELECT MAX(id) FROM aiimg_ds_versions WHERE dataset_id=? AND status=?)', [$of[$id], $p['which'] === 'draft' ? 'draft' : 'published'])['n']);
            $have = array_map('mb_strtolower', ai_an_classes($c['d']) ?? []);
            foreach (array_unique(array_merge(array_column($p['prompts'] ?? [], 'class'), $p['classes'] ?? [])) as $k) if ($k !== '' && !in_array(mb_strtolower($k), $have, true)) $bad($id, "$L: {$c['d']['name']} não tem a classe «{$k}»");
        }
        foreach ($o['params'] as $k => $sp) if ($sp['t'] === 'model' && $p[$k]) {
            $pk = ai_pl_model_kind($pdo, $p[$k]);
            if ($pk === null) $bad($id, "$L — {$sp['label']}: {$p[$k]['id']} {$p[$k]['version']} não está aprovado no Model Registry", $k);
            elseif (!in_array($pk, AI_PL_MODEL_PKG[$sp['kind']], true)) $bad($id, "$L — {$sp['label']}: {$p[$k]['id']} não serve para isto", $k);
        }
        if (!empty($o['server'])) {
            $s = $p['server_id'] ?: $doc['settings']['server_id']; $plug = AI_PL_PLUGIN[$n['op']] ?? null; $has = fn($v) => in_array($plug, $v['plugins'], true);
            if ($s && !isset($srv[$s])) $bad($id, "$L: o servidor escolhido não é um dos teus", 'server_id');
            elseif ($plug && !array_filter($s ? [$srv[$s]] : $srv, $has)) $warn[] = "$L: " . ($s ? "{$srv[$s]['name']} não tem" : 'nenhum dos teus servidores tem') . " o plugin $plug instalado; a tarefa fica à espera em fila";
        }
        $x = fn(string $t) => $needs[] = ['node' => $id, 'text' => $t]; $lic = fn($m) => $m && ($v = ai_mr_version($pdo, $m['id'], $m['version'])) ? (json_decode($v['manifest'], true)['license']['spdx'] ?? json_decode($v['manifest'], true)['license']['name'] ?? 'a do modelo') : null;
        if ($n['op'] === 'publish') $needs[] = ['node' => $id, 'text' => "$L: publica a versão de trabalho" . ($c ? " de {$c['d']['name']}" : '') . '. Uma versão publicada não se altera.'];
        if (in_array($n['op'], ['train', 'distill'], true)) { $m = $p['base'] ?? $p['student']; $fw = $m ? array_search(ai_pl_model_kind($pdo, $m), array_map(fn($f) => $f['pkg'], AI_TR_FW), true) : false; $needs[] = ['node' => $id, 'text' => "$L: treina {$p['epochs']} épocas com " . ($m['id'] ?? '?') . ($fw ? '. Aceitas a licença ' . AI_TR_FW[$fw]['license']['spdx'] : '') . ($n['op'] === 'distill' ? ' e que as licenças dos professores' . ($p['teacher'] ? ' (' . $lic($p['teacher']) . ')' : '') . ' permitem usar os resultados deles para treinar outro modelo' : '') . '.']; }
        if ($n['op'] === 'agentic' && $p['approve'] === 'auto') $needs[] = ['node' => $id, 'text' => "$L: o agente corre sem esperar que alguém aprove o plano, em até {$p['max_images']} imagens."];
        if ($n['op'] === 'evaluate' && $p['test']) $needs[] = ['node' => $id, 'text' => "$L: mede o modelo no conjunto de teste (uma só vez por treino)."];
        if (($o['heavy'] ?? '') === 'gpu') $gpu += $im[$id] ?? 0;
    }
    if ($gpu > AI_PL_HEAVY) $needs[] = ['node' => null, 'text' => 'Até ' . number_format($gpu, 0, ',', ' ') . ' passagens de imagens por modelos em GPU.'];
    return ['problems' => $probs, 'warnings' => $warn, 'needs' => $needs, 'token' => hash('sha256', ai_ds_json([ai_pl_sha($doc), $did, $needs]))];
}

// ───────────────────────── execução ─────────────────────────
function ai_pl_event(PDO $pdo, int $rid, ?string $node, string $lvl, string $msg): void { $pdo->prepare('INSERT INTO aiimg_pl_events (run_id, node, level, msg, created_at) VALUES (?,?,?,?,?)')->execute([$rid, $node, $lvl, mb_substr($msg, 0, 600), ai_pj_now()]); }
function ai_pl_version(PDO $pdo, int $plid, int $n): array { return ai_pj_row($pdo, 'SELECT * FROM aiimg_pl_versions WHERE pipeline_id=? AND number=?', [$plid, $n]) ?: ai_pj_fail(404, 'Versão do pipeline não encontrada'); }
function ai_pl_launch(PDO $pdo, array $pl, array $v, ?int $did, string $src, ?int $trig, ?array $confirm, bool $nocache, int $uid): string {
    $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_pl_runs WHERE created_by=? AND status='running'"); $st->execute([$uid]);
    if ((int)$st->fetchColumn() >= AI_PL_OPEN_PER_USER) ai_pj_fail(429, 'Tens ' . AI_PL_OPEN_PER_USER . ' execuções abertas: espera que terminem ou cancela uma');
    $doc = json_decode($v['doc_json'], true); $now = ai_pj_now(); $u = ai_io_uuid(); $pos = array_flip(ai_pl_order($doc));
    if (array_filter($doc['nodes'], fn($n) => $n['op'] === 'dataset' && $n['params']['images'] === 'new') && ai_pj_row($pdo, "SELECT id FROM aiimg_pl_runs WHERE pipeline_id=? AND status='running' AND COALESCE(dataset_id,0)=?", [$pl['id'], (int)$did]))
        ai_pj_fail(409, 'Já há uma execução deste pipeline a tratar as imagens novas deste dataset: espera que acabe');
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO aiimg_pl_runs (uuid, pipeline_id, number, version_sha, project_id, dataset_id, name, status, source, trigger_id, confirm_json, no_cache, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,'running',?,?,?,?,?,?,?)")
            ->execute([$u, $pl['id'], $v['number'], $v['sha256'], $pl['project_id'], $did, mb_substr($pl['name'], 0, 80), $src, $trig, $confirm ? ai_ds_json($confirm) : null, (int)$nocache, $uid, $now, $now]);
        $rid = (int)$pdo->lastInsertId(); $ins = $pdo->prepare("INSERT INTO aiimg_pl_nodes (run_id, node, op, label, pos, project_id, status, updated_at) VALUES (?,?,?,?,?,?,'pending',?)");
        foreach ($doc['nodes'] as $n) $ins->execute([$rid, $n['id'], $n['op'], $n['label'], $pos[$n['id']], $pl['project_id'], $now]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    ai_pl_event($pdo, $rid, null, 'info', ['manual' => 'Lançada à mão', 'schedule' => 'Lançada pelo horário', 'data' => 'Lançada pela chegada de imagens novas'][$src] . " (versão {$v['number']})");
    ai_pj_audit($pdo, $uid, (int)$pl['project_id'], 'pipeline.run', "run:$u", ['pipeline' => $pl['uuid'], 'version' => (int)$v['number'], 'sha256' => $v['sha256'], 'source' => $src, 'confirmed' => count($confirm['needs'] ?? [])]);
    return $u;
}
function ai_pl_set(PDO $pdo, int $id, array $from, array $f): bool {   // mudança condicional: um cancelamento feito entretanto ganha sempre
    $f['updated_at'] = ai_pj_now(); $st = $pdo->prepare('UPDATE aiimg_pl_nodes SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($f))) . ' WHERE id=? AND status IN (' . ai_wf_in($from) . ')');
    $st->execute(array_merge(array_values($f), [$id], $from)); if ($st->rowCount() === 1) return true;
    // O MySQL conta só as linhas que mudaram: gravar o mesmo estado no mesmo segundo dá 0 sem ninguém ter cancelado nada
    return (!isset($f['status']) || in_array($f['status'], $from, true)) && in_array(ai_pj_row($pdo, 'SELECT status FROM aiimg_pl_nodes WHERE id=?', [$id])['status'] ?? null, $from, true);
}
function ai_pl_inputs(array $doc, array $rows, string $id): array {   // valores que chegam a um nó, por porta
    $o = []; $ports = ai_pl_ops()[$rows[$id]['op']]['in'];
    foreach ($doc['edges'] as $e) if ($e['to']['node'] === $id && $e['to']['port'] !== 'after') {
        $r = $rows[$e['from']['node']]; $v = json_decode((string)$r['output_json'], true)[$e['from']['port']] ?? null; if ($v === null) continue;
        if ($e['from']['port'] === 'images' && $r['images_json'] !== null) { unset($v['n']); $v['shas'] = json_decode($r['images_json'], true); }
        if (!empty($ports[$e['to']['port']][2])) $o[$e['to']['port']][] = $v; else $o[$e['to']['port']] = $v;
    }
    return $o;
}
function ai_pl_cache_key(array $x): string {
    $pdo = $x['pdo']; $f = []; $vid = null;
    foreach ($x['in'] as $k => $v) { $f[$k] = isset($v[0]) ? array_map(fn($e) => ai_pl_fp($x, $e), $v) : ai_pl_fp($x, $v); $vid ??= $v['version_id'] ?? ($v[0]['version_id'] ?? null); }
    ksort($f); $k = ['op' => $x['op'], 'v' => ai_pl_ops()[$x['op']]['v'], 'params' => array_diff_key($x['p'], ['server_id' => 1]), 'in' => $f];
    if ($vid && (isset($x['p']['prompts']) || isset($x['p']['classes']))) $k['ontology'] = hash('sha256', (string)ai_pj_row($pdo, 'SELECT d.ontology_json FROM aiimg_datasets d JOIN aiimg_ds_versions v ON v.dataset_id=d.id WHERE v.id=?', [$vid])['ontology_json']);
    if ($vid && in_array($x['op'], ['train', 'distill'], true)) $k['annotations'] = ai_pl_ann_fp($pdo, (int)ai_pj_row($pdo, 'SELECT dataset_id FROM aiimg_ds_versions WHERE id=?', [$vid])['dataset_id']);
    return hash('sha256', ai_ds_json($k));
}
// Guarda o resultado de um passo. Se a execução foi cancelada enquanto se lançava, pára logo o que se lançou.
function ai_pl_store(PDO $pdo, array $x, array $r, array $from): bool {
    $n = $x['node']; $rid = (int)$n['run_id']; $f = ['status' => $r['s'], 'state_json' => ai_ds_json($r['state'])];
    if ($r['s'] === 'done') {
        $out = $r['out'] ?? []; $im = $out['images']['shas'] ?? null; if (isset($out['images'])) { unset($out['images']['shas']); if ($im !== null) $out['images']['n'] = count($im); }
        $f += ['output_json' => ai_ds_json($out), 'images_json' => $im !== null ? ai_ds_json($im) : null, 'stop' => isset($r['stop']) ? mb_substr($r['stop'], 0, 300) : null, 'error' => null, 'ended_at' => ai_pj_now()];
    }
    $ok = ai_pl_set($pdo, (int)$n['id'], $from, $f);
    $ins = $pdo->prepare('INSERT INTO aiimg_pl_refs (run_id, node, kind, ref, attempt, created_at) VALUES (?,?,?,?,?,?)');
    foreach ($r['refs'] ?? [] as [$k, $ref]) if ($ref) $ins->execute([$rid, $n['node'], $k, $ref, $n['attempt'], ai_pj_now()]);
    if (!$ok) { ai_pl_stop(['state' => $r['state']] + $x); return false; }
    if (!empty($r['msg'])) ai_pl_event($pdo, $rid, $n['node'], 'info', "{$n['label']}: {$r['msg']}");
    if ($r['s'] === 'done') ai_pl_event($pdo, $rid, $n['node'], 'info', "{$n['label']}: " . (isset($r['stop']) ? "{$r['stop']}. Os nós que dependem deste não correm." : 'concluído'));
    elseif ($r['s'] === 'waiting' && $n['status'] !== 'waiting') ai_pl_event($pdo, $rid, $n['node'], 'info', "{$n['label']}: à espera de pessoas");
    return true;
}
// Uma falha: passageira (servidor ocupado, limite de tarefas, tarefa que caiu) volta a tentar-se com intervalos crescentes; as outras param o nó.
function ai_pl_failure(PDO $pdo, array $x, Throwable $e, array $doc, array $from): void {
    $n = $x['node']; $c = $e instanceof AiPjError ? $e->getCode() : 500; $msg = ai_al_err($e); if (!$e instanceof AiPjError) error_log('aiimage pipelines: ' . $e);
    $s = $x['state']; $try = (int)$n['attempt']; $job = $e instanceof AiPlJobFail;
    if (in_array($n['status'], ['running', 'waiting'], true) && !$job && ($c === 429 || $c >= 500) && ($s['poll_errors'] ?? 0) < 10) {   // não se conseguiu ver o resultado: a tarefa continua
        ai_pl_set($pdo, (int)$n['id'], $from, ['state_json' => ai_ds_json(['poll_errors' => ($s['poll_errors'] ?? 0) + 1] + $s), 'error' => $msg, 'next_at' => time() + 60]); return;
    }
    $busy = $c === 429; if ($busy) $s['busy'] = ($s['busy'] ?? 0) + 1;
    if (($busy && $s['busy'] < 200) || (($job || $c >= 500) && $try <= $doc['settings']['retries'])) {
        $w = $busy ? 120 : 60 * 4 ** ($try - 1);
        if (ai_pl_set($pdo, (int)$n['id'], $from, ['status' => 'pending', 'next_at' => time() + $w, 'error' => $msg, 'attempt' => $busy ? max(0, $try - 1) : $try, 'state_json' => ai_ds_json($s)]) && (!$busy || $s['busy'] === 1)) ai_pl_event($pdo, (int)$n['run_id'], $n['node'], 'warn', "{$n['label']}: $msg. Volta a tentar daqui a " . max(1, intdiv($w, 60)) . ' min.');
        return;
    }
    if (ai_pl_set($pdo, (int)$n['id'], $from, ['status' => 'failed', 'error' => $msg, 'ended_at' => ai_pj_now()])) ai_pl_event($pdo, (int)$n['run_id'], $n['node'], 'error', "{$n['label']}: $msg");
}
// Avança uma execução até não haver novidades ou acabar o tempo. Um pedido de cada vez (lock_until).
function ai_pl_advance(PDO $pdo, int $rid, callable $depsFor, callable $isAdm, array $names, int $secs = 3): bool {
    $t0 = time(); $st = $pdo->prepare("UPDATE aiimg_pl_runs SET lock_until=?, checked_at=? WHERE id=? AND status='running' AND lock_until<?"); $st->execute([$t0 + AI_PL_LOCK, $t0, $rid, $t0]);
    if ($st->rowCount() !== 1) return false;
    try {
        $run = ai_pj_row($pdo, 'SELECT * FROM aiimg_pl_runs WHERE id=?', [$rid]); $doc = json_decode(ai_pl_version($pdo, (int)$run['pipeline_id'], (int)$run['number'])['doc_json'], true); $uid = (int)$run['created_by']; $ops = ai_pl_ops(); $D = array_column($doc['nodes'], null, 'id');
        $base = ['pdo' => $pdo, 'uid' => $uid, 'adm' => (bool)$isAdm($uid), 'names' => $names, 'deps' => $depsFor($uid), 'depsFor' => $depsFor, 'isAdm' => $isAdm, 'run' => $run, 'budget' => $t0 + $secs];
        $load = function () use ($pdo, $rid) { $q = $pdo->prepare('SELECT * FROM aiimg_pl_nodes WHERE run_id=? ORDER BY pos'); $q->execute([$rid]); return array_column($q->fetchAll(PDO::FETCH_ASSOC), null, 'node'); };
        $alive = fn() => ai_pj_row($pdo, 'SELECT status FROM aiimg_pl_runs WHERE id=?', [$rid])['status'] === 'running';
        $rows = []; $N = function (array $s) use (&$rows): int { return count(array_filter($rows, fn($r) => in_array($r['status'], $s, true))); };
        $quiet = [];   // já vistos neste pedido e sem novidades
        do {
            $moved = false; $rows = $load();
            foreach ($rows as $id => $n) {
                if (!in_array($n['status'], ['starting', 'running', 'waiting'], true) || isset($quiet[$id])) continue;
                $x = $base + ['node' => $n, 'op' => $n['op'], 'state' => json_decode((string)$n['state_json'], true) ?: [], 'p' => json_decode((string)$n['params_json'], true) ?: [], 'in' => ai_pl_inputs($doc, $rows, $id)];
                if ($n['status'] === 'starting') {   // o pedido que o lançava morreu: não se repete sozinho, porque a tarefa pode ter ficado criada
                    if (strtotime($n['updated_at']) < $t0 - AI_PL_STALE) { ai_pl_failure($pdo, $x, new AiPjError('O arranque foi interrompido: vê em Jobs se ficou uma tarefa a correr, e depois retoma', 409), $doc, ['starting']); $moved = true; } else $quiet[$id] = 1;
                    continue;
                }
                if ((int)$n['next_at'] > time()) { $quiet[$id] = 1; continue; }
                try {
                    $r = ai_pl_poll($x); unset($r['state']['poll_errors']);
                    if ($r['s'] === $n['status'] && $r['state'] == $x['state'] && empty($r['refs'])) { $quiet[$id] = 1; continue; }
                    ai_pl_store($pdo, $x, $r, ['running', 'waiting']); $moved = true;
                } catch (Throwable $e) { ai_pl_failure($pdo, $x, $e, $doc, ['running', 'waiting']); $quiet[$id] = 1; $moved = true; }
                if (time() >= $base['budget']) break 2;
            }
            $rows = $load(); $failed = $N(['failed']);
            foreach ($rows as $id => $n) {
                if ($n['status'] !== 'pending') continue;
                $wait = false; $skip = null;
                if ($failed && $doc['settings']['on_fail'] === 'stop') $skip = 'Outra parte do pipeline falhou';
                foreach ($doc['edges'] as $e) if ($e['to']['node'] === $id) {
                    $u = $rows[$e['from']['node']];
                    if ($u['status'] === 'done') { if ($u['stop'] !== null) $skip = "{$u['label']}: {$u['stop']}"; }
                    elseif (in_array($u['status'], ['failed', 'cancelled', 'skipped'], true)) $skip ??= "{$u['label']} não terminou"; else $wait = true;
                }
                if ($skip !== null) { if (ai_pl_set($pdo, (int)$n['id'], ['pending'], ['status' => 'skipped', 'error' => mb_substr($skip, 0, 500), 'ended_at' => ai_pj_now()])) { $rows[$id]['status'] = 'skipped'; $moved = true; } continue; }
                if ($wait || (int)$n['next_at'] > time() || $N(['starting', 'running']) >= $doc['settings']['max_parallel']) continue;   // quem espera por pessoas não ocupa lugar
                if (!$alive() || !ai_pl_set($pdo, (int)$n['id'], ['pending'], ['status' => 'starting', 'attempt' => (int)$n['attempt'] + 1, 'started_at' => $n['started_at'] ?? ai_pj_now(), 'next_at' => 0])) continue;
                $moved = true; $n['attempt'] = (int)$n['attempt'] + 1; $n['status'] = 'starting'; $p = $D[$id]['params'];
                if (array_key_exists('dataset_id', $p)) $p['dataset_id'] = $p['dataset_id'] ?: (int)$run['dataset_id'];
                if (array_key_exists('server_id', $p)) $p['server_id'] = ($p['server_id'] ?: $doc['settings']['server_id']) ?: null;
                $x = $base + ['node' => $n, 'op' => $n['op'], 'state' => json_decode((string)$n['state_json'], true) ?: [], 'p' => $p, 'in' => ai_pl_inputs($doc, $rows, $id)];
                try {
                    foreach ($ops[$n['op']]['params'] as $k => $sp) if ($sp['t'] === 'model' && $p[$k] && ai_pl_model_kind($pdo, $p[$k]) === null) ai_pj_fail(422, "O modelo {$p[$k]['id']} {$p[$k]['version']} já não está aprovado");
                    $key = !empty($ops[$n['op']]['cache']) ? ai_pl_cache_key($x) : null; $fp = []; foreach ($x['in'] as $k => $v) $fp[$k] = isset($v[0]) ? array_map(fn($e) => ai_pl_fp($x, $e), $v) : ai_pl_fp($x, $v);
                    ai_pl_set($pdo, (int)$n['id'], ['starting'], ['params_json' => ai_ds_json($p), 'inputs_json' => ai_ds_json((object)$fp), 'cache_key' => $key]);
                    $hit = $key && $doc['settings']['cache'] && !(int)$run['no_cache'] ? ai_pj_row($pdo, "SELECT * FROM aiimg_pl_nodes WHERE cache_key=? AND status='done' AND cached_from IS NULL AND project_id=? AND id<>? ORDER BY id DESC LIMIT 1", [$key, $run['project_id'], $n['id']]) : null;
                    if ($hit) {
                        if (ai_pl_set($pdo, (int)$n['id'], ['starting'], ['status' => 'done', 'cached_from' => $hit['id'], 'output_json' => $hit['output_json'], 'images_json' => $hit['images_json'], 'state_json' => $hit['state_json'], 'stop' => $hit['stop'], 'error' => null, 'ended_at' => ai_pj_now()]))
                            ai_pl_event($pdo, $rid, $id, 'info', "{$n['label']}: resultado aproveitado de outra execução com as mesmas entradas");
                    } else ai_pl_store($pdo, $x, ($n['attempt'] > 1 || $run['resumed'] ? ai_pl_resume_node($x) : null) ?? ai_pl_start($x), ['starting']);
                } catch (Throwable $e) { ai_pl_failure($pdo, $x, $e, $doc, ['starting']); }
                $rows = $load(); if (time() >= $base['budget']) break;
            }
            $rows = $load();
        } while ($moved && time() < $base['budget']);
        $rows = $load(); if (!$N(['pending', 'starting', 'running', 'waiting'])) ai_pl_finish($pdo, $base, $doc, $rows);
    } finally { $pdo->prepare('UPDATE aiimg_pl_runs SET lock_until=0 WHERE id=?')->execute([$rid]); }
    return true;
}
function ai_pl_finish(PDO $pdo, array $x, array $doc, array $rows): void {
    $bad = array_filter($rows, fn($r) => $r['status'] === 'failed'); $run = $x['run']; $rid = (int)$run['id']; $s = $bad ? 'failed' : 'done'; $now = ai_pj_now();
    $st = $pdo->prepare("UPDATE aiimg_pl_runs SET status=?, error=?, ended_at=?, updated_at=? WHERE id=? AND status='running'"); $st->execute([$s, $bad ? mb_substr(reset($bad)['label'] . ': ' . reset($bad)['error'], 0, 500) : null, $now, $now, $rid]);
    if ($st->rowCount() !== 1) return;
    ai_pl_event($pdo, $rid, null, $bad ? 'error' : 'info', $bad ? 'Terminou com falhas: o que ficou feito aproveita-se ao retomar' : 'Pipeline concluído');
    if (!$bad) foreach ($doc['nodes'] as $n) if ($n['op'] === 'dataset' && $n['params']['images'] === 'new' && $rows[$n['id']]['images_json']) {   // só agora contam como tratadas: uma execução que falhe não perde imagens
        $did = json_decode($rows[$n['id']]['params_json'], true)['dataset_id']; $sc = "p:{$run['pipeline_id']}:{$n['id']}:$did";
        foreach (array_chunk(json_decode($rows[$n['id']]['images_json'], true), 400) as $ch) $pdo->prepare(ai_ds_ignore($pdo) . ' INTO aiimg_pl_seen (scope, sha256) VALUES ' . implode(',', array_fill(0, count($ch), '(?,?)')))->execute(array_merge(...array_map(fn($h) => [$sc, $h], $ch)));
    }
    if (!empty($x['deps']['store']['put'])) try {   // registo imutável da proveniência, ao lado dos resultados
        ai_emb_put($x['deps'], AI_TR_BUCKET, "pipelines/{$run['uuid']}/run-" . (int)$run['resumed'] . '.json', ai_ds_json(ai_pl_prov($pdo, ai_pj_row($pdo, 'SELECT * FROM aiimg_pl_runs WHERE id=?', [$rid]), $x['names'], $x['deps'])), 'application/json');
    } catch (AiPjError $e) { ai_pl_event($pdo, $rid, null, 'warn', 'A proveniência não ficou no MinIO (' . $e->getMessage() . '): continua disponível nesta página'); }
}
function ai_pl_prov(PDO $pdo, array $run, array $names, array $deps): array {
    $v = ai_pl_version($pdo, (int)$run['pipeline_id'], (int)$run['number']); $pl = ai_pj_row($pdo, 'SELECT uuid, name FROM aiimg_pipelines WHERE id=?', [$run['pipeline_id']]); $doc = json_decode($v['doc_json'], true); $N = [];
    $q = $pdo->prepare('SELECT * FROM aiimg_pl_nodes WHERE run_id=? ORDER BY pos'); $q->execute([$run['id']]); $R = $pdo->prepare('SELECT kind, ref, attempt FROM aiimg_pl_refs WHERE run_id=? AND node=? ORDER BY id');
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $n) {
        $src = $n; $from = null;
        if ($n['cached_from']) { $src = ai_pj_row($pdo, 'SELECT n.*, r.uuid AS ruuid FROM aiimg_pl_nodes n JOIN aiimg_pl_runs r ON r.id=n.run_id WHERE n.id=?', [$n['cached_from']]); $from = ['run' => $src['ruuid'], 'node' => $src['node']]; }
        $R->execute([$src['run_id'], $src['node']]); $refs = $R->fetchAll(PDO::FETCH_ASSOC); $jobs = ai_pl_node_jobs($pdo, json_decode((string)$src['state_json'], true) ?: [], $refs); $info = $jobs && !empty($deps['job_info']) ? ($deps['job_info'])($jobs) : [];
        $N[] = ['node' => $n['node'], 'operation' => $n['op'], 'operation_version' => ai_pl_ops()[$n['op']]['v'], 'label' => $n['label'], 'status' => $n['status'], 'attempts' => (int)$n['attempt'], 'params' => json_decode((string)$n['params_json'], true),
            'depends_on' => array_values(array_map(fn($e) => ['node' => $e['from']['node'], 'port' => $e['from']['port'], 'as' => $e['to']['port']], array_filter($doc['edges'], fn($e) => $e['to']['node'] === $n['node']))), 'inputs' => json_decode((string)$n['inputs_json'], true), 'outputs' => json_decode((string)$n['output_json'], true),
            'images_sha256' => $n['images_json'] !== null ? hash('sha256', $n['images_json']) : null, 'stopped' => $n['stop'], 'error' => $n['error'], 'cache_key' => $n['cache_key'], 'reused_from' => $from, 'references' => array_values(array_filter($refs, fn($r) => $r['kind'] !== 'job')),
            'jobs' => array_map(fn($j) => ['uuid' => $j, 'server' => $info[$j]['server'] ?? null, 'run_id' => $info[$j]['run_id'] ?? null, 'status' => $info[$j]['status'] ?? null], $jobs), 'started_at' => $n['started_at'], 'ended_at' => $n['ended_at']];
    }
    return ['format' => AI_PL_RUN_FORMAT, 'run' => $run['uuid'], 'status' => $run['status'], 'pipeline' => ['uuid' => $pl['uuid'], 'name' => $pl['name'], 'version' => (int)$run['number'], 'sha256' => $run['version_sha'], 'document' => $doc], 'project_id' => (int)$run['project_id'], 'dataset_id' => $run['dataset_id'] !== null ? (int)$run['dataset_id'] : null,
            'source' => $run['source'], 'started_by' => $names[$run['created_by']] ?? "user{$run['created_by']}", 'confirmed' => json_decode((string)$run['confirm_json'], true), 'resumed' => (int)$run['resumed'], 'created_at' => $run['created_at'], 'ended_at' => $run['ended_at'], 'nodes' => $N];
}

// ───────────────────────── disparos automáticos ─────────────────────────
function ai_pl_when(array $c, int $from): int {   // próxima hora de um horário, depois de $from
    if ($c['every'] === 'hours') return $from + 3600 * $c['hours'];
    [$h, $m] = array_map('intval', explode(':', $c['at'])); $d = (new DateTimeImmutable('@' . $from))->setTimezone(new DateTimeZone(date_default_timezone_get()));
    for ($i = 0; $i < 9; $i++) { $t = $d->modify("+$i day")->setTime($h, $m); if ($t->getTimestamp() > $from && ($c['every'] === 'day' || in_array((int)$t->format('N'), $c['days'], true))) return $t->getTimestamp(); }
    return $from + 86400;
}
function ai_pl_trigger_config(string $kind, $c): array {
    $c = is_array($c) ? $c : []; $i = fn($k, $lo, $hi, $def, $l) => ai_pl_param(['t' => 'int', 'min' => $lo, 'max' => $hi, 'def' => $def, 'label' => $l], $c[$k] ?? null, $l)[0];
    if ($kind === 'schedule') {
        $e = $c['every'] ?? 'day'; if (!in_array($e, ['hours', 'day', 'week'], true)) ai_pj_fail(422, 'every: hours, day ou week');
        if ($e === 'hours') return ['every' => 'hours', 'hours' => $i('hours', 1, 720, 24, 'Horas')];
        if (!is_string($c['at'] ?? null) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $c['at'])) ai_pj_fail(422, 'Hora: HH:MM');
        $d = $e === 'week' ? array_values(array_unique(array_filter((array)($c['days'] ?? []), fn($v) => is_int($v) && $v >= 1 && $v <= 7))) : []; if ($e === 'week' && !$d) ai_pj_fail(422, 'Escolhe pelo menos um dia da semana'); sort($d);
        return ['every' => $e, 'at' => $c['at']] + ($d ? ['days' => $d] : []);
    }
    if ($kind !== 'data') ai_pj_fail(422, 'kind: schedule ou data');
    return ['min_images' => $i('min_images', 1, AI_PL_IMAGES_MAX, 1, 'Imagens novas, no mínimo'), 'quiet_min' => $i('quiet_min', 0, 1440, 10, 'Minutos sem chegarem mais'), 'collection_id' => $i('collection_id', 0, PHP_INT_MAX, 0, 'Colecção')];
}
// Um pipeline que se lança pela chegada de dados tem de começar num nó Dataset com «só as que este pipeline ainda não tratou»
function ai_pl_new_nodes(array $doc, ?int $did): array { $o = []; foreach ($doc['nodes'] as $n) if ($n['op'] === 'dataset' && $n['params']['images'] === 'new') $o[$n['id']] = ['dataset_id' => $n['params']['dataset_id'] ?: $did, 'limit' => 1] + $n['params']; return $o; }
function ai_pl_new_count(array $x, array $doc, int $plid, ?int $did): int {
    $t = 0;
    foreach (ai_pl_new_nodes($doc, $did) as $id => $p) if ($p['which'] === 'draft' && $p['dataset_id'] && ($v = ai_pl_draft($x['pdo'], (int)$p['dataset_id']))) { [$a, $l] = ai_pl_pick(['run' => ['pipeline_id' => $plid], 'node' => ['node' => $id]] + $x, ai_pl_scope($x, $v), $p); $t += count($a) + $l; }
    return $t;
}
function ai_pl_tick(PDO $pdo, callable $depsFor, callable $isAdm, array $names, int $max = 2): int {
    $now = time(); $st = $pdo->prepare('SELECT * FROM aiimg_pl_triggers WHERE enabled=1 AND next_at<=? ORDER BY next_at LIMIT ' . $max); $st->execute([$now]); $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $c = json_decode($t['config_json'], true); $next = $t['kind'] === 'schedule' ? ai_pl_when($c, $now) : $now + 60; $id = (int)$t['id']; $uid = (int)$t['created_by']; $S = json_decode((string)$t['state_json'], true) ?: [];
        $u = $pdo->prepare('UPDATE aiimg_pl_triggers SET next_at=? WHERE id=? AND next_at=? AND enabled=1'); $u->execute([$next, $id, $t['next_at']]); if ($u->rowCount() !== 1) continue;   // outro pedido ficou com ele
        $set = function (array $f) use ($pdo, $id) { $f['updated_at'] = ai_pj_now(); $pdo->prepare('UPDATE aiimg_pl_triggers SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($f))) . ' WHERE id=?')->execute(array_merge(array_values($f), [$id])); };
        try {
            $pl = ai_pj_row($pdo, 'SELECT * FROM aiimg_pipelines WHERE id=?', [$t['pipeline_id']]); $did = $t['dataset_id'] !== null ? (int)$t['dataset_id'] : null; $adm = (bool)$isAdm($uid);
            $last = $t['last_run_id'] ? ai_pj_row($pdo, 'SELECT status FROM aiimg_pl_runs WHERE id=?', [$t['last_run_id']])['status'] ?? null : null;
            if ($last === 'running') { if ($t['kind'] === 'schedule') $set(['last_error' => 'A execução anterior ainda decorre: esta vez não se lançou outra']); continue; }
            $v = ai_pl_version($pdo, (int)$t['pipeline_id'], (int)$t['number']); $doc = json_decode($v['doc_json'], true); $x = ['pdo' => $pdo, 'uid' => $uid, 'adm' => $adm];
            if ($t['kind'] === 'data') {
                if ($c['collection_id'] && ($dv = ai_pl_draft($pdo, (int)$did))) ai_ds_api($pdo, 'ds_members_add', 'POST', $uid, $adm, $names, ['version_id' => $dv, 'split' => 'none', 'filter' => ['collection_id' => $c['collection_id']]], []);
                $k = ai_pl_new_count($x, $doc, (int)$pl['id'], $did);
                if ($k !== ($S['count'] ?? 0)) { $S = ['count' => $k, 'since' => $now] + $S; $set(['state_json' => ai_ds_json($S)]); }
                if ($k < $c['min_images'] || $now - ($S['since'] ?? $now) < 60 * $c['quiet_min'] || (in_array($last, ['failed', 'cancelled'], true) && $k === ($S['fired'] ?? -1))) { if ($t['fails'] || $t['last_error']) $set(['fails' => 0, 'last_error' => null]); continue; }   // depois de uma falha só se volta a lançar quando chegarem mais
                $S['fired'] = $k; $set(['state_json' => ai_ds_json($S)]);
            }
            if (($pl['status'] ?? '') !== 'active') ai_pj_fail(409, 'O pipeline foi arquivado');
            $ck = ai_pl_check($pdo, $doc, ai_pl_doc($doc)[1], (int)$pl['project_id'], $did, $uid, $adm); if ($ck['problems']) ai_pj_fail(422, $ck['problems'][0]['msg']);
            $r = ai_pl_launch($pdo, $pl, $v, $did, $t['kind'], $id, json_decode((string)$t['confirm_json'], true), false, $uid);
            $set(['last_run_id' => ai_pj_row($pdo, 'SELECT id FROM aiimg_pl_runs WHERE uuid=?', [$r])['id'], 'fails' => 0, 'last_error' => null]); $n++;
        } catch (Throwable $e) {
            if (!$e instanceof AiPjError) error_log('aiimage pipelines: ' . $e);
            $f = $e->getCode() === 429 ? (int)$t['fails'] : (int)$t['fails'] + 1; $off = $f >= 3; $set(['fails' => $f, 'last_error' => mb_substr(ai_al_err($e) . ($off ? '. Desligado ao fim de 3 falhas seguidas.' : ''), 0, 500), 'enabled' => $off ? 0 : 1]);
        }
    }
    return $n;
}
// Chamado no contacto de um agente (e com as páginas abertas): disparos que chegaram à hora e a execução há mais tempo por ver
function ai_pl_sync(PDO $pdo, callable $depsFor, callable $isAdm, array $names, int $max = 1, int $secs = 2, int $every = 8): int {
    $n = ai_pl_tick($pdo, $depsFor, $isAdm, $names);
    $st = $pdo->prepare("SELECT id FROM aiimg_pl_runs WHERE status='running' AND checked_at<=? ORDER BY checked_at, id LIMIT " . $max); $st->execute([time() - $every]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) if (ai_pl_advance($pdo, (int)$id, $depsFor, $isAdm, $names, $secs)) $n++;
    return $n;
}

// ───────────────────────── API ─────────────────────────
function ai_pl_row(PDO $pdo, $uuid, int $uid, bool $adm, string $cap = 'view'): array {
    $p = ai_pj_row($pdo, 'SELECT * FROM aiimg_pipelines WHERE uuid=?', [is_string($uuid) ? $uuid : '']); $c = $p ? ai_pj_ctx_or_null($pdo, (int)$p['project_id'], $uid, $adm) : null;
    if (!$c || !ai_pj_can($c, 'view')) ai_pj_fail(404, 'Pipeline não encontrado');
    if ($cap !== 'view') ai_pj_need($pdo, $c, $cap, $uid, 'pipeline');
    return [$p, $c];
}
function ai_pl_run_row(PDO $pdo, $uuid, int $uid, bool $adm, bool $mine = false): array {
    $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_pl_runs WHERE uuid=?', [is_string($uuid) ? $uuid : '']); $c = $r ? ai_pj_ctx_or_null($pdo, (int)$r['project_id'], $uid, $adm) : null;
    if (!$c || !ai_pj_can($c, 'view')) ai_pj_fail(404, 'Execução não encontrada');
    if ($mine) { ai_pj_need($pdo, $c, 'run', $uid, 'pipeline'); if (!$adm && (int)$r['created_by'] !== $uid) ai_pj_fail(403, 'Só quem lançou a execução, ou um administrador, a pode parar ou retomar'); }
    return [$r, $c];
}
function ai_pl_run_public(PDO $pdo, array $r, array $names): array {
    $q = $pdo->prepare('SELECT status, COUNT(*) AS n FROM aiimg_pl_nodes WHERE run_id=? GROUP BY status'); $q->execute([$r['id']]);
    return ['uuid' => $r['uuid'], 'name' => $r['name'], 'number' => (int)$r['number'], 'sha256' => $r['version_sha'], 'status' => $r['status'], 'source' => $r['source'], 'error' => $r['error'], 'dataset_id' => $r['dataset_id'] !== null ? (int)$r['dataset_id'] : null, 'by' => $names[$r['created_by']] ?? null, 'resumed' => (int)$r['resumed'],
            'counts' => (object)array_map('intval', array_column($q->fetchAll(PDO::FETCH_ASSOC), 'n', 'status')), 'created_at' => $r['created_at'], 'ended_at' => $r['ended_at']];
}
function ai_pl_trigger_public(PDO $pdo, array $t, array $names): array {
    $d = $t['dataset_id'] ? ai_pj_row($pdo, 'SELECT name FROM aiimg_datasets WHERE id=?', [$t['dataset_id']]) : null; $r = $t['last_run_id'] ? ai_pj_row($pdo, 'SELECT uuid, status, created_at FROM aiimg_pl_runs WHERE id=?', [$t['last_run_id']]) : null; $s = json_decode((string)$t['state_json'], true) ?: [];
    return ['uuid' => $t['uuid'], 'kind' => $t['kind'], 'number' => (int)$t['number'], 'config' => json_decode($t['config_json'], true), 'enabled' => (bool)$t['enabled'], 'dataset_id' => $t['dataset_id'] !== null ? (int)$t['dataset_id'] : null, 'dataset' => $d['name'] ?? null, 'waiting' => $s['count'] ?? null, 'next_at' => $t['kind'] === 'schedule' && $t['enabled'] ? date('Y-m-d H:i:s', (int)$t['next_at']) : null,
            'error' => $t['last_error'], 'last_run' => $r, 'by' => $names[$t['created_by']] ?? null, 'needs' => (json_decode((string)$t['confirm_json'], true) ?: [])['needs'] ?? []];
}
// Modelos para começar: sem modelos nem classes escolhidos, para servirem em qualquer projecto
function ai_pl_templates(): array {
    $n = fn($id, $op, $x, $y, $p = []) => ['id' => $id, 'op' => $op, 'params' => (object)$p, 'position' => ['x' => $x, 'y' => $y]]; $e = fn($a, $ap, $b, $bp) => ['from' => ['node' => $a, 'port' => $ap], 'to' => ['node' => $b, 'port' => $bp]];
    return [
        ['name' => 'Pré-anotar imagens novas', 'desc' => 'As imagens que ainda não foram tratadas são preparadas, detectadas e segmentadas, e seguem para revisão.', 'nodes' => [$n('dados', 'dataset', 0, 80, ['images' => 'new']), $n('preparar', 'prepare', 280, 0), $n('detectar', 'detect', 280, 180), $n('segmentar', 'segment', 560, 180), $n('rever', 'review', 840, 120)],
         'edges' => [$e('dados', 'images', 'preparar', 'images'), $e('dados', 'images', 'detectar', 'images'), $e('detectar', 'batch', 'segmentar', 'batch'), $e('segmentar', 'images', 'rever', 'images'), $e('preparar', 'images', 'rever', 'after')]],
        ['name' => 'Escolher o que anotar a seguir', 'desc' => 'Embeddings e previsões alimentam o Active Learning, que escolhe as imagens para revisão.', 'nodes' => [$n('dados', 'dataset', 0, 100), $n('embeddings', 'embed', 280, 0), $n('detectar', 'detect', 280, 200), $n('escolher', 'active', 560, 100, ['strategies' => ['diversity', 'uncertainty']]), $n('rever', 'review', 840, 100)],
         'edges' => [$e('dados', 'version', 'embeddings', 'version'), $e('dados', 'images', 'detectar', 'images'), $e('dados', 'version', 'escolher', 'version'), $e('embeddings', 'index', 'escolher', 'index'), $e('detectar', 'batch', 'escolher', 'batch'), $e('escolher', 'images', 'rever', 'images')]],
        ['name' => 'Treinar, avaliar e exportar', 'desc' => 'A última versão publicada treina um detector, que só se exporta se chegar ao AP50 mínimo.', 'nodes' => [$n('dados', 'dataset', 0, 60, ['which' => 'published']), $n('treinar', 'train', 280, 60), $n('avaliar', 'evaluate', 560, 60, ['min_ap50' => 0.5]), $n('exportar', 'export', 840, 60)],
         'edges' => [$e('dados', 'version', 'treinar', 'dataset'), $e('treinar', 'model', 'avaliar', 'model'), $e('avaliar', 'model', 'exportar', 'model')]],
    ];
}
function ai_pl_api(PDO $pdo, string $action, string $method, int $uid, bool $adm, array $names, array $in, array $get, callable $depsFor, callable $isAdm): array {
    $rd = in_array($action, AI_PL_GET, true); if (!$rd && $method !== 'POST') ai_pj_fail(405, 'POST'); $P = $rd ? $get : $in; $now = ai_pj_now();
    $did = function () use ($pdo, $P, $uid, $adm): ?int { return !empty($P['version_id']) ? (int)ai_md_scope($pdo, ['version_id' => (int)$P['version_id']], $uid, $adm)['dataset_id'] : null; };
    $proj = function (string $cap = 'view') use ($pdo, $P, $uid, $adm): array { $pid = (int)($P['project_id'] ?? 0) ?: (!empty($P['version_id']) ? (int)ai_md_scope($pdo, ['version_id' => (int)$P['version_id']], $uid, $adm)['project_id'] : 0); $c = ai_pj_ctx($pdo, $pid, $uid, $adm); ai_pj_need($pdo, $c, $cap, $uid, 'pipeline'); return $c; };
    $ver = fn(array $pl) => ai_pl_version($pdo, (int)$pl['id'], (int)($P['number'] ?? 0) ?: (int)$pl['number']);
    switch ($action) {
    case 'pl_options': {   // ?version_id | ?project_id → catálogo e o que se pode escolher nos parâmetros
        $c = $proj(); $pid = $c['id']; $M = array_fill_keys(array_keys(AI_PL_MODEL_PKG), []);
        foreach ($pdo->query("SELECT model_id, version, manifest FROM aiimg_mr_versions WHERE status='approved' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $v) { $m = json_decode($v['manifest'], true) ?: []; foreach (AI_PL_MODEL_PKG as $k => $pk) if (in_array($m['entry']['package'] ?? '', $pk, true)) $M[$k][] = ['id' => $v['model_id'], 'version' => $v['version'], 'name' => $m['name'] ?? $v['model_id'], 'license' => $m['license']['spdx'] ?? null]; }
        $q = $pdo->prepare('SELECT id, name, ontology_json FROM aiimg_datasets WHERE project_id=? ORDER BY name'); $q->execute([$pid]); $DS = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $d) if (!ai_agg_is($pdo, (int)$d['id'])) $DS[] = ['id' => (int)$d['id'], 'name' => $d['name'], 'classes' => array_values(ai_an_classes($d) ?? [])];
        $q = $pdo->prepare('SELECT id, name FROM aiimg_collections WHERE project_id=? ORDER BY name'); $q->execute([$pid]); $C = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $pdo->prepare('SELECT user_id FROM aiimg_project_members WHERE project_id=?'); $q->execute([$pid]); $U = [];
        foreach (array_unique(array_merge([(int)$c['p']['owner_id']], ai_pj_is_public($c['p']) ? array_keys($names) : [], array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)))) as $u) $U[] = ['id' => $u, 'name' => $names[$u] ?? "user$u", 'annotate' => ai_wf_user_cap($pdo, $pid, $u, 'annotate'), 'review' => ai_wf_user_cap($pdo, $pid, $u, 'review')];
        $ops = []; foreach (ai_pl_ops() as $id => $o) $ops[] = ['id' => $id, 'params' => (object)array_map(fn($p) => isset($p['values']) ? ['values' => array_map(fn($k, $l) => [(string)$k, $l], array_keys($p['values']), $p['values'])] + $p : $p, $o['params'])] + $o;
        return ['format' => AI_PL_FORMAT, 'project_id' => $pid, 'project' => $c['p']['name'], 'caps' => $c['caps'], 'dataset_id' => $did(), 'ops' => $ops, 'types' => AI_PL_TYPES, 'accepts' => AI_PL_ACCEPTS, 'models' => $M, 'servers' => array_map(fn($s) => ['id' => $s['id'], 'name' => $s['name']], ai_ag_servers($pdo, $uid, $adm)),
                'datasets' => $DS, 'collections' => array_map(fn($x) => ['id' => (int)$x['id'], 'name' => $x['name']], $C), 'users' => $U, 'templates' => ai_pl_templates(), 'timezone' => date_default_timezone_get()];
    }
    case 'pl_list': {   // ?version_id | ?project_id [&archived=1]
        $c = $proj(); ai_pl_sync($pdo, $depsFor, $isAdm, $names, 1, 1); $q = $pdo->prepare('SELECT * FROM aiimg_pipelines WHERE project_id=? AND status=? ORDER BY updated_at DESC, id DESC LIMIT 200'); $q->execute([$c['id'], empty($P['archived']) ? 'active' : 'archived']); $L = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $v = ai_pl_version($pdo, (int)$p['id'], (int)$p['number']); $d = json_decode($v['doc_json'], true); $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_pl_runs WHERE pipeline_id=? ORDER BY id DESC LIMIT 1', [$p['id']]);
            $L[] = ['uuid' => $p['uuid'], 'name' => $p['name'], 'description' => $p['description'], 'number' => (int)$p['number'], 'ops' => array_column($d['nodes'], 'op'), 'by' => $names[$p['created_by']] ?? null, 'updated_at' => $p['updated_at'], 'last_run' => $r ? ai_pl_run_public($pdo, $r, $names) : null, 'triggers' => (int)ai_pj_row($pdo, 'SELECT COUNT(*) AS n FROM aiimg_pl_triggers WHERE pipeline_id=? AND enabled=1', [$p['id']])['n'],
                    'problems' => count(ai_pl_doc($d)[1])];
        }
        return ['pipelines' => $L, 'project' => $c['p']['name'], 'caps' => $c['caps']];
    }
    case 'pl_get': {   // ?uuid[&number]
        [$pl, $c] = ai_pl_row($pdo, $P['uuid'] ?? '', $uid, $adm); $v = $ver($pl); $doc = json_decode($v['doc_json'], true);
        $q = $pdo->prepare('SELECT number, sha256, note, created_by, created_at FROM aiimg_pl_versions WHERE pipeline_id=? ORDER BY number DESC LIMIT 200'); $q->execute([$pl['id']]); $t = $pdo->prepare('SELECT * FROM aiimg_pl_triggers WHERE pipeline_id=? ORDER BY enabled DESC, id DESC LIMIT 50'); $t->execute([$pl['id']]);
        return ['pipeline' => ['uuid' => $pl['uuid'], 'name' => $pl['name'], 'description' => $pl['description'], 'number' => (int)$pl['number'], 'status' => $pl['status'], 'project_id' => (int)$pl['project_id'], 'by' => $names[$pl['created_by']] ?? null], 'number' => (int)$v['number'], 'sha256' => $v['sha256'], 'document' => $doc, 'problems' => ai_pl_doc($doc)[1],
                'versions' => array_map(fn($x) => ['number' => (int)$x['number'], 'sha256' => $x['sha256'], 'note' => $x['note'], 'by' => $names[$x['created_by']] ?? null, 'created_at' => $x['created_at']], $q->fetchAll(PDO::FETCH_ASSOC)), 'triggers' => array_map(fn($x) => ai_pl_trigger_public($pdo, $x, $names), $t->fetchAll(PDO::FETCH_ASSOC)), 'caps' => $c['caps']];
    }
    case 'pl_validate': { $proj(); [$d, $e] = ai_pl_doc($P['document'] ?? null); return ['document' => $d, 'sha256' => ai_pl_sha($d), 'problems' => $e]; }
    case 'pl_save': {   // {uuid?, base?, project_id | version_id, name, description?, document, note?} → nova versão (as anteriores ficam). Grava-se mesmo incompleto; só não se executa.
        [$d, $e] = ai_pl_doc($P['document'] ?? null); $sha = ai_pl_sha($d); $name = ai_pj_text($P['name'] ?? '', 120); if ($name === '') ai_pj_fail(422, 'Dá um nome ao pipeline'); $desc = ai_pj_text($P['description'] ?? '', 1000, true); $note = ai_pj_text($P['note'] ?? '', 300) ?: null;
        $ins = $pdo->prepare('INSERT INTO aiimg_pl_versions (pipeline_id, number, doc_json, sha256, note, created_by, created_at) VALUES (?,?,?,?,?,?,?)');
        if (empty($P['uuid'])) {
            $c = $proj('run'); $u = ai_io_uuid(); $pdo->beginTransaction();
            try { $pdo->prepare("INSERT INTO aiimg_pipelines (uuid, project_id, name, description, number, status, created_by, created_at, updated_at) VALUES (?,?,?,?,1,'active',?,?,?)")->execute([$u, $c['id'], $name, $desc, $uid, $now, $now]); $ins->execute([(int)$pdo->lastInsertId(), 1, ai_ds_json($d), $sha, $note, $uid, $now]); $pdo->commit(); }
            catch (Throwable $x) { $pdo->rollBack(); throw $x; }
            ai_pj_audit($pdo, $uid, $c['id'], 'pipeline.create', "pipeline:$u", ['name' => $name, 'sha256' => $sha]);
            return ['uuid' => $u, 'number' => 1, 'sha256' => $sha, 'document' => $d, 'problems' => $e, 'unchanged' => false];
        }
        [$pl] = ai_pl_row($pdo, $P['uuid'], $uid, $adm, 'run'); if ($pl['status'] !== 'active') ai_pj_fail(409, 'O pipeline está arquivado'); $n = (int)$pl['number'];
        if ((int)($P['base'] ?? 0) !== $n) ai_pj_fail(409, "Entretanto alguém gravou a versão $n: abre-a antes de gravares por cima");
        $same = ai_pl_version($pdo, (int)$pl['id'], $n)['sha256'] === $sha; $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('UPDATE aiimg_pipelines SET name=?, description=?, number=?, updated_at=? WHERE id=? AND number=?'); $st->execute([$name, $desc, $same ? $n : $n + 1, $now, $pl['id'], $n]);
            if (!$same) { if ($st->rowCount() !== 1) ai_pj_fail(409, 'Entretanto alguém gravou outra versão: abre-a antes de gravares'); $ins->execute([$pl['id'], $n + 1, ai_ds_json($d), $sha, $note, $uid, $now]); }
            $pdo->commit();
        } catch (Throwable $x) { $pdo->rollBack(); throw $x; }
        if (!$same) ai_pj_audit($pdo, $uid, (int)$pl['project_id'], 'pipeline.save', "pipeline:{$pl['uuid']}", ['version' => $n + 1, 'sha256' => $sha]);
        return ['uuid' => $pl['uuid'], 'number' => $same ? $n : $n + 1, 'sha256' => $sha, 'document' => $d, 'problems' => $e, 'unchanged' => $same];
    }
    case 'pl_archive': {   // {uuid, restore?}: nada se apaga; os disparos automáticos desligam-se
        [$pl] = ai_pl_row($pdo, $P['uuid'] ?? '', $uid, $adm, 'run'); $r = !empty($P['restore']);
        $pdo->prepare('UPDATE aiimg_pipelines SET status=?, updated_at=? WHERE id=?')->execute([$r ? 'active' : 'archived', $now, $pl['id']]); if (!$r) $pdo->prepare('UPDATE aiimg_pl_triggers SET enabled=0, updated_at=? WHERE pipeline_id=?')->execute([$now, $pl['id']]);
        ai_pj_audit($pdo, $uid, (int)$pl['project_id'], $r ? 'pipeline.restore' : 'pipeline.archive', "pipeline:{$pl['uuid']}"); return ['ok' => true];
    }
    case 'pl_check': case 'pl_run': {   // {uuid, number?, version_id? (o dataset do contexto)} e, para lançar, {confirm: token, no_cache?}
        [$pl] = ai_pl_row($pdo, $P['uuid'] ?? '', $uid, $adm, 'run'); if ($pl['status'] !== 'active') ai_pj_fail(409, 'O pipeline está arquivado'); $v = $ver($pl); $d = $did(); $doc = json_decode($v['doc_json'], true);
        $ck = ai_pl_check($pdo, $doc, ai_pl_doc($doc)[1], (int)$pl['project_id'], $d, $uid, $adm); if ($action === 'pl_check') return $ck + ['number' => (int)$v['number'], 'dataset_id' => $d, 'can_data' => (bool)ai_pl_new_nodes($doc, $d)];
        if ($ck['problems']) ai_pj_fail(422, $ck['problems'][0]['msg']); if ($ck['needs'] && !hash_equals($ck['token'], (string)($P['confirm'] ?? ''))) ai_pj_fail(409, 'Confirma o que este pipeline vai fazer: ' . $ck['needs'][0]['text']);
        $u = ai_pl_launch($pdo, $pl, $v, $d, 'manual', null, $ck['needs'] ? ['by' => $uid, 'name' => $names[$uid] ?? null, 'at' => $now, 'needs' => $ck['needs'], 'token' => $ck['token']] : null, !empty($P['no_cache']), $uid);
        ai_pl_advance($pdo, (int)ai_pj_row($pdo, 'SELECT id FROM aiimg_pl_runs WHERE uuid=?', [$u])['id'], $depsFor, $isAdm, $names, 3); return ['uuid' => $u, 'warnings' => $ck['warnings']];
    }
    case 'pl_runs': {   // ?uuid (pipeline) | ?version_id
        if (!empty($P['uuid'])) { [$pl] = ai_pl_row($pdo, $P['uuid'], $uid, $adm); $q = $pdo->prepare('SELECT * FROM aiimg_pl_runs WHERE pipeline_id=? ORDER BY id DESC LIMIT 100'); $q->execute([$pl['id']]); } else { $c = $proj(); $q = $pdo->prepare('SELECT * FROM aiimg_pl_runs WHERE project_id=? ORDER BY id DESC LIMIT 100'); $q->execute([$c['id']]); }
        ai_pl_sync($pdo, $depsFor, $isAdm, $names, 1, 1); return ['runs' => array_map(fn($r) => ai_pl_run_public($pdo, $r, $names), $q->fetchAll(PDO::FETCH_ASSOC))];
    }
    case 'pl_run_get': {   // ?uuid → estado de cada nó, com o progresso das tarefas
        [$r, $c] = ai_pl_run_row($pdo, $P['uuid'] ?? '', $uid, $adm); if ($r['status'] === 'running') { ai_pl_advance($pdo, (int)$r['id'], $depsFor, $isAdm, $names, 3); $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_pl_runs WHERE id=?', [$r['id']]); }
        $pl = ai_pj_row($pdo, 'SELECT * FROM aiimg_pipelines WHERE id=?', [$r['pipeline_id']]); $q = $pdo->prepare('SELECT * FROM aiimg_pl_nodes WHERE run_id=? ORDER BY pos'); $q->execute([$r['id']]); $N = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $pdo->prepare('SELECT node, kind, ref FROM aiimg_pl_refs WHERE run_id=? ORDER BY id'); $q->execute([$r['id']]); $R = []; foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) $R[$x['node']][] = $x;
        $J = []; foreach ($N as $n) $J[$n['node']] = $n['cached_from'] ? [] : ai_pl_node_jobs($pdo, json_decode((string)$n['state_json'], true) ?: [], $R[$n['node']] ?? []); $all = array_merge(...array_values($J)); $D = $depsFor($uid); $info = []; foreach (array_chunk($all, 200) as $ch) $info += ($D['job_info'])($ch);
        $q = $pdo->prepare('SELECT node, level, msg, created_at FROM aiimg_pl_events WHERE run_id=? ORDER BY id DESC LIMIT 200'); $q->execute([$r['id']]); $own = ($adm || (int)$r['created_by'] === $uid) && ai_pj_can($c, 'run'); $ds = $r['dataset_id'] ? ai_pj_row($pdo, 'SELECT name FROM aiimg_datasets WHERE id=?', [$r['dataset_id']]) : null;
        return ['run' => ai_pl_run_public($pdo, $r, $names) + ['confirmed' => json_decode((string)$r['confirm_json'], true), 'dataset' => $ds['name'] ?? null], 'pipeline' => ['uuid' => $pl['uuid'], 'name' => $pl['name'], 'number' => (int)$pl['number'], 'project_id' => (int)$pl['project_id']], 'document' => json_decode(ai_pl_version($pdo, (int)$pl['id'], (int)$r['number'])['doc_json'], true),
            'nodes' => array_map(function ($n) use ($J, $R, $info, $pdo) { $s = json_decode((string)$n['state_json'], true) ?: []; $from = $n['cached_from'] ? ai_pj_row($pdo, 'SELECT r.uuid FROM aiimg_pl_nodes n JOIN aiimg_pl_runs r ON r.id=n.run_id WHERE n.id=?', [$n['cached_from']])['uuid'] ?? null : null;
                return ['node' => $n['node'], 'op' => $n['op'], 'label' => $n['label'], 'status' => $n['status'], 'attempt' => (int)$n['attempt'], 'error' => $n['error'], 'stop' => $n['stop'], 'cached' => $from, 'progress' => $s['progress'] ?? null, 'wait' => $s['wait'] ?? null, 'retry_at' => $n['status'] === 'pending' && (int)$n['next_at'] > time() ? date('Y-m-d H:i:s', (int)$n['next_at']) : null,
                    'output' => json_decode((string)$n['output_json'], true), 'result' => array_filter(array_intersect_key($s, array_flip(['n', 'saved', 'images', 'added', 'vectors', 'left', 'number'])), 'is_int'), 'refs' => array_values(array_filter($R[$n['node']] ?? [], fn($x) => $x['kind'] !== 'job')),
                    'jobs' => array_map(fn($j) => ['uuid' => $j] + array_intersect_key($info[$j] ?? [], ['status' => 1, 'progress' => 1, 'server' => 1, 'error' => 1]), $J[$n['node']]), 'started_at' => $n['started_at'], 'ended_at' => $n['ended_at']]; }, $N),
            'events' => $q->fetchAll(PDO::FETCH_ASSOC), 'can' => ['cancel' => $own && $r['status'] === 'running', 'resume' => $own && in_array($r['status'], ['failed', 'cancelled'], true)]];
    }
    case 'pl_cancel': {
        [$r] = ai_pl_run_row($pdo, $P['uuid'] ?? '', $uid, $adm, true); $st = $pdo->prepare("UPDATE aiimg_pl_runs SET status='cancelled', ended_at=?, updated_at=? WHERE id=? AND status='running'"); $st->execute([$now, $now, $r['id']]); if ($st->rowCount() !== 1) ai_pj_fail(409, 'A execução já terminou');   // primeiro o estado: a partir daqui nada mais se lança
        $own = (int)$r['created_by']; $doc = json_decode(ai_pl_version($pdo, (int)$r['pipeline_id'], (int)$r['number'])['doc_json'], true); $q = $pdo->prepare('SELECT * FROM aiimg_pl_nodes WHERE run_id=?'); $q->execute([$r['id']]); $rows = array_column($q->fetchAll(PDO::FETCH_ASSOC), null, 'node'); $k = 0;
        foreach ($rows as $id => $n) if (in_array($n['status'], ['pending', 'starting', 'running', 'waiting'], true)) {
            if (!ai_pl_set($pdo, (int)$n['id'], [$n['status']], ['status' => 'cancelled', 'ended_at' => $now]) || !in_array($n['status'], ['running', 'waiting'], true)) continue;
            ai_pl_stop(['pdo' => $pdo, 'uid' => $own, 'adm' => (bool)$isAdm($own), 'names' => $names, 'deps' => $depsFor($own), 'depsFor' => $depsFor, 'isAdm' => $isAdm, 'op' => $n['op'], 'node' => $n, 'run' => $r, 'in' => ai_pl_inputs($doc, $rows, $id), 'state' => json_decode((string)$n['state_json'], true) ?: []]); $k++;
        }
        $pdo->prepare("UPDATE aiimg_pl_nodes SET status='cancelled', ended_at=? WHERE run_id=? AND status='pending'")->execute([$now, $r['id']]);
        ai_pl_event($pdo, (int)$r['id'], null, 'warn', 'Cancelada por ' . ($names[$uid] ?? "user$uid") . ". O que já estava feito fica guardado."); ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'pipeline.cancel', "run:{$r['uuid']}", ['nodes' => $k]); return ['ok' => true, 'stopped' => $k];
    }
    case 'pl_resume': {   // {uuid}: repete só o que não acabou. O que está feito não se volta a fazer.
        [$r] = ai_pl_run_row($pdo, $P['uuid'] ?? '', $uid, $adm, true); if (!in_array($r['status'], ['failed', 'cancelled'], true)) ai_pj_fail(409, 'Só se retoma uma execução que falhou ou foi cancelada');
        $st = $pdo->prepare("UPDATE aiimg_pl_runs SET status='running', error=NULL, ended_at=NULL, resumed=resumed+1, updated_at=?, checked_at=0 WHERE id=? AND status=?"); $st->execute([$now, $r['id'], $r['status']]); if ($st->rowCount() !== 1) ai_pj_fail(409, 'A execução mudou de estado entretanto');
        $st = $pdo->prepare("UPDATE aiimg_pl_nodes SET status='pending', attempt=0, next_at=0, error=NULL, ended_at=NULL, updated_at=? WHERE run_id=? AND status IN ('failed','cancelled','skipped')"); $st->execute([$now, $r['id']]);
        ai_pl_event($pdo, (int)$r['id'], null, 'info', 'Retomada por ' . ($names[$uid] ?? "user$uid") . ': ' . $st->rowCount() . ' nós por fazer'); ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'pipeline.resume', "run:{$r['uuid']}"); ai_pl_advance($pdo, (int)$r['id'], $depsFor, $isAdm, $names, 3); return ['ok' => true];
    }
    case 'pl_provenance': { [$r] = ai_pl_run_row($pdo, $P['uuid'] ?? '', $uid, $adm); return ai_pl_prov($pdo, $r, $names, $depsFor($uid)); }
    case 'pl_origin': {   // ?ref (tarefa, lote, treino, exportação, …) → execuções de pipelines que o produziram
        $q = $pdo->prepare('SELECT f.node, f.kind, r.* FROM aiimg_pl_refs f JOIN aiimg_pl_runs r ON r.id=f.run_id WHERE f.ref=? ORDER BY f.id DESC LIMIT 20'); $q->execute([(string)($P['ref'] ?? '')]); $o = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) if (($c = ai_pj_ctx_or_null($pdo, (int)$r['project_id'], $uid, $adm)) && ai_pj_can($c, 'view')) $o[] = ['run' => $r['uuid'], 'pipeline' => $r['name'], 'number' => (int)$r['number'], 'node' => $r['node'], 'kind' => $r['kind'], 'created_at' => $r['created_at']]; return ['origin' => $o];
    }
    case 'pl_trigger_save': {   // {uuid (pipeline), number?, version_id?, kind, config, confirm, trigger? (substitui), existing?: tratar também as imagens que já lá estão}
        [$pl] = ai_pl_row($pdo, $P['uuid'] ?? '', $uid, $adm, 'run'); if ($pl['status'] !== 'active') ai_pj_fail(409, 'O pipeline está arquivado'); $v = $ver($pl); $doc = json_decode($v['doc_json'], true); $d = $did(); $kind = (string)($P['kind'] ?? ''); $cfg = ai_pl_trigger_config($kind, $P['config'] ?? null);
        $ck = ai_pl_check($pdo, $doc, ai_pl_doc($doc)[1], (int)$pl['project_id'], $d, $uid, $adm); if ($ck['problems']) ai_pj_fail(422, $ck['problems'][0]['msg']); if ($ck['needs'] && !hash_equals($ck['token'], (string)($P['confirm'] ?? ''))) ai_pj_fail(409, 'Confirma o que este pipeline vai fazer sozinho: ' . $ck['needs'][0]['text']);
        if ($kind === 'data') {
            $nn = ai_pl_new_nodes($doc, $d); if (!$nn || array_filter($nn, fn($p) => $p['which'] !== 'draft')) ai_pj_fail(422, 'Para se lançar com a chegada de dados, o nó Dataset tem de usar a versão em trabalho e «só as que este pipeline ainda não tratou»');
            if ($cfg['collection_id']) { $cc = ai_ds_coll_ctx($pdo, $cfg['collection_id'], $uid, $adm); if (!$d) ai_pj_fail(422, 'Escolhe no topo o dataset que recebe as imagens da colecção'); if ((int)$cc['p']['id'] !== (int)$pl['project_id']) ai_pj_fail(422, 'A colecção tem de ser deste projecto'); if (!in_array('edit_refs', ai_ds_ctx($pdo, $d, $uid, $adm)['caps'], true)) ai_pj_fail(403, 'O teu papel não permite juntar imagens ao dataset'); }
            if (empty($P['existing'])) foreach ($nn as $id => $p) if ($p['dataset_id'] && ($dv = ai_pl_draft($pdo, (int)$p['dataset_id']))) $pdo->prepare(ai_ds_ignore($pdo) . ' INTO aiimg_pl_seen (scope, sha256) SELECT DISTINCT ' . $pdo->quote("p:{$pl['id']}:$id:{$p['dataset_id']}") . ', i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?')->execute([$dv]);
        }
        $c = ['by' => $uid, 'name' => $names[$uid] ?? null, 'at' => $now, 'needs' => $ck['needs'], 'token' => $ck['token']]; $n = $kind === 'schedule' ? ai_pl_when($cfg, time()) : time();
        if (!empty($P['trigger'])) { $o = ai_pj_row($pdo, 'SELECT * FROM aiimg_pl_triggers WHERE uuid=? AND pipeline_id=?', [(string)$P['trigger'], $pl['id']]); if (!$o) ai_pj_fail(404, 'Disparo não encontrado'); $pdo->prepare('UPDATE aiimg_pl_triggers SET enabled=0, updated_at=? WHERE id=?')->execute([$now, $o['id']]); }
        $u = ai_io_uuid(); $pdo->prepare('INSERT INTO aiimg_pl_triggers (uuid, pipeline_id, number, dataset_id, kind, config_json, confirm_json, enabled, next_at, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,1,?,?,?,?)')->execute([$u, $pl['id'], $v['number'], $d, $kind, ai_ds_json($cfg), ai_ds_json($c), $n, $uid, $now, $now]);
        ai_pj_audit($pdo, $uid, (int)$pl['project_id'], 'pipeline.trigger', "pipeline:{$pl['uuid']}", ['kind' => $kind, 'version' => (int)$v['number'], 'config' => $cfg, 'confirmed' => count($ck['needs'])]); return ['uuid' => $u, 'next_at' => $kind === 'schedule' ? date('Y-m-d H:i:s', $n) : null, 'warnings' => $ck['warnings']];
    }
    case 'pl_trigger_off': {   // {trigger}
        $t = ai_pj_row($pdo, 'SELECT t.*, p.uuid AS puuid, p.project_id FROM aiimg_pl_triggers t JOIN aiimg_pipelines p ON p.id=t.pipeline_id WHERE t.uuid=?', [(string)($P['trigger'] ?? '')]); if (!$t) ai_pj_fail(404, 'Disparo não encontrado'); ai_pl_row($pdo, $t['puuid'], $uid, $adm, 'run');
        $pdo->prepare('UPDATE aiimg_pl_triggers SET enabled=0, updated_at=? WHERE id=?')->execute([$now, $t['id']]); ai_pj_audit($pdo, $uid, (int)$t['project_id'], 'pipeline.trigger_off', "pipeline:{$t['puuid']}", ['trigger' => $t['uuid']]); return ['ok' => true];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
    return [];
}
