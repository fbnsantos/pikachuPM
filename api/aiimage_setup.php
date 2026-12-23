<?php
// api/aiimage_setup.php — Models → «Enviar pesos e activar»: leva um modelo dos pesos no MinIO até ficar disponível nos servidores escolhidos.
//   • ms_version: escolhe a versão (reutiliza a que tem os mesmos pesos; nunca se substitui um objecto do MinIO nem uma versão aprovada).
//   • ms_start (administrador, com a licença aceite): publica o pacote e as receitas em falta (as verificações e assinaturas são as de sempre),
//     aprova o manifesto e cria uma activação por servidor. Esta confirmação vale como aprovação das receitas listadas, só das NÃO privilegiadas.
//   • ai_su_advance: corre no heartbeat do servidor (e quando a página está aberta) e dá o passo seguinte: agente → pacote → receitas (dry-run e depois
//     instalação) → instalar o modelo → carregar (opcional). Continua com o browser fechado. Nunca toca em drivers, kernel, sudo nem na versão do agente.
// Funções testadas sobre SQLite em tests/aiimage/test_setup.php.

// model_type do config.json que cada adaptador sabe carregar (sem entrada = não se verifica)
const AI_SU_MODEL_TYPES = ['pkdino' => '/^dinov3_vit$/', 'pksam3' => '/^sam3/', 'pkgrounding' => '/^(mm-)?grounding-dino$/', 'pkrtdetr' => '/^(rt_detr|lw_detr)/'];
const AI_SU_ACTIONS = ['ms_version', 'ms_start', 'ms_list', 'ms_retry', 'ms_cancel'];
const AI_SU_GET = ['ms_list'];
const AI_SU_MIN_AGENT = '2.8.0';
const AI_SU_TASKS_281 = ['detect_batch', 'segment_batch', 'session'];   // o Model Runtime anterior à 2.8.1 recusa manifestos com estas tarefas

function ai_su_schema(PDO $pdo): void {
    $lite = ai_ds_sqlite($pdo);
    $dt = $lite ? 'TEXT' : 'DATETIME';
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_mr_setups (" . ($lite ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : 'id INT AUTO_INCREMENT PRIMARY KEY') . ", server_id INT NOT NULL, model_id VARCHAR(64) NOT NULL, version VARCHAR(32) NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'running', step INT NOT NULL DEFAULT 0, steps_json TEXT NOT NULL, note VARCHAR(300) NULL, error VARCHAR(800) NULL, requested_by INT NULL,
        created_at $dt NOT NULL, updated_at $dt NOT NULL, ended_at $dt NULL" . ($lite ? '' : ', INDEX idx_srv (server_id, status)') . ')' . ($lite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'));
}

// Pesos da lista: os mesmos nomes, tamanhos e SHA-256?
function ai_su_same_weights(array $a, array $b): bool {
    $k = function (array $w) { $o = []; foreach ($w as $x) $o[(string)($x['name'] ?? '')] = ($x['sha256'] ?? '') . ':' . ($x['size'] ?? ''); ksort($o); return $o; };
    return $k($a) === $k($b);
}
// Ordem de instalação das receitas: dependências primeiro. $get = fn(rid): receita (assinada) → [[rid, params], …]
function ai_su_recipes(array $man, callable $get): array {
    $venv = ($man['runtime']['type'] ?? '') === 'venv' ? $man['runtime']['venv']['name'] : null;
    $out = [];
    $visit = function (string $rid, array $path) use (&$visit, &$out, $get, $venv) {
        if (isset($out[$rid])) return;
        if (in_array($rid, $path, true) || count($path) > 8) ai_pj_fail(422, "Dependências circulares na receita $rid");
        $r = $get($rid);
        foreach ($r['depends'] ?? [] as $d) $visit((string)$d['recipe'], array_merge($path, [$rid]));
        if (!empty($r['privileged'])) ai_pj_fail(409, "A receita $rid precisa de privilégios de administração: instala-a primeiro em Installations");
        $out[$rid] = ['rid' => $rid, 'params' => $venv !== null && isset($r['params']['venv']) ? ['venv' => $venv] : []];
    };
    $pk = array_map(fn($p) => preg_split('/[<>=!~\[ ]/', strtolower((string)$p))[0], $man['dependencies']['packages'] ?? []);
    if ($venv !== null && in_array('torch', $pk, true)) $visit('pytorch-cuda', []);
    if (!empty($man['dependencies']['recipe'])) $visit((string)$man['dependencies']['recipe'], []);
    return array_values($out);
}
function ai_su_params(array $recipe, array $given): array {   // com os valores por omissão, para comparar pedidos
    $o = [];
    foreach ($recipe['params'] ?? [] as $k => $d) $o[$k] = $given[$k] ?? ($d['default'] ?? null);
    ksort($o);
    return $o;
}
function ai_su_public(PDO $pdo, array $s, array $names): array {
    $steps = json_decode($s['steps_json'], true) ?: [];
    $sv = ai_pj_row($pdo, "SELECT name FROM aiimg_servers WHERE id=?", [$s['server_id']]);
    foreach ($steps as $i => &$x) $x = ['k' => $x['k'], 'label' => $x['label'], 'rid' => $x['rid'] ?? null, 'install_id' => $x['iid'] ?? null,
        'state' => $s['status'] === 'done' || $i < (int)$s['step'] ? 'done' : ($i > (int)$s['step'] ? 'todo' : ($s['status'] === 'failed' ? 'failed' : ($s['status'] === 'running' ? 'now' : 'todo')))];
    return ['id' => (int)$s['id'], 'server_id' => (int)$s['server_id'], 'server' => $sv['name'] ?? '?', 'model_id' => $s['model_id'], 'version' => $s['version'], 'status' => $s['status'], 'steps' => $steps,
            'note' => $s['note'], 'error' => $s['error'], 'requested_by' => $names[$s['requested_by']] ?? null, 'recent' => $s['status'] === 'running' || (string)$s['ended_at'] > date('Y-m-d H:i:s', time() - ($s['status'] === 'failed' ? 7 : 1) * 86400), 'created_at' => $s['created_at'], 'ended_at' => $s['ended_at']];
}

// ───────────────────────── avançar ─────────────────────────
// $S = ['pkg' => fn(nome): ?{version, sha}, 'recipe' => fn(rid): ?linha de aiimg_recipes, 'paused' => bool]. Devolve true se há activações a decorrer neste servidor.
function ai_su_advance(PDO $pdo, int $serverId, array $S): bool {
    $lock = !ai_ds_sqlite($pdo);   // heartbeat e página ao mesmo tempo: só um avança (senão criavam-se pedidos repetidos)
    if ($lock && !(int)(ai_pj_row($pdo, "SELECT GET_LOCK(?, 0) AS l", ["aiimg_su_$serverId"])['l'] ?? 0)) return true;
    try { return ai_su_advance_locked($pdo, $serverId, $S); }
    finally { if ($lock) $pdo->prepare("DO RELEASE_LOCK(?)")->execute(["aiimg_su_$serverId"]); }
}
function ai_su_advance_locked(PDO $pdo, int $serverId, array $S): bool {
    $srv = ai_pj_row($pdo, "SELECT * FROM aiimg_servers WHERE id=?", [$serverId]);
    $st = $pdo->prepare("SELECT * FROM aiimg_mr_setups WHERE server_id=? AND status='running' ORDER BY id");
    $st->execute([$serverId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $s) {
        $steps = json_decode($s['steps_json'], true) ?: [];
        $i = (int)$s['step']; $note = null; $err = null;
        try {
            if (!$srv || !$srv['token_hash']) throw new AiPjError('O servidor deixou de estar emparelhado', 409);
            for (; $i < count($steps); $i++) {
                $note = ai_su_step($pdo, $srv, $s, $steps[$i], $S);
                if ($note !== null) break;   // à espera
            }
        } catch (AiPjError $e) { $err = $e->getMessage(); }
        $status = $err !== null ? 'failed' : ($i >= count($steps) ? 'done' : 'running');
        $now = date('Y-m-d H:i:s');
        // condicional: o heartbeat e a página podem avançar ao mesmo tempo, e um cancelamento a meio ganha
        $pdo->prepare("UPDATE aiimg_mr_setups SET step=?, steps_json=?, status=?, note=?, error=?, updated_at=?, ended_at=? WHERE id=? AND status='running'")
            ->execute([$i, ai_mr_json($steps), $status, $note !== null ? mb_substr($note, 0, 300) : null, $err !== null ? mb_substr($err, 0, 800) : null, $now, $status === 'running' ? null : $now, $s['id']]);
        if ($status !== 'running' && function_exists('ai_history')) ai_history($pdo, $serverId, 'model', null, null, mb_substr("activação de {$s['model_id']} {$s['version']}: " . ($status === 'done' ? 'concluída' : $err), 0, 250));
    }
    return (bool)$rows;
}
// Um passo: null = feito; texto = à espera (o que falta); AiPjError = falhou. Pode criar pedidos (guarda os ids em $x).
function ai_su_step(PDO $pdo, array $srv, array $s, array &$x, array $S): ?string {
    $rt = json_decode((string)$srv['runtime_json'], true) ?: [];
    $sid = (int)$srv['id'];
    $now = date('Y-m-d H:i:s');
    switch ($x['k']) {
    case 'agent':
        if (version_compare((string)$srv['agent_version'], $x['min'], '<') || array_diff(['modelrt', 'recipes', 'packages'], (array)($rt['features'] ?? [])))
            return 'O agente deste servidor (' . ($srv['agent_version'] ?: '?') . ") tem de ser actualizado para {$x['min']} ou superior em Agent Updates; a activação continua sozinha depois disso";
        return null;
    case 'package': {
        $t = ($S['pkg'])($x['name']);
        if (!$t) throw new AiPjError("O pacote {$x['name']} deixou de estar aprovado", 409);
        $h = $rt['packages'][$x['name']] ?? [];
        if (!empty($h['active']) && ($h['sha'] ?? null) === $t['sha']) return null;
        if (in_array($t['version'], $h['failed'] ?? [], true)) throw new AiPjError("O servidor não conseguiu instalar o pacote {$x['name']} {$t['version']} (ver Agent Updates → Pacotes, «Tentar de novo»)", 409);
        if ($S['paused'] || !empty($srv['updates_paused'])) return 'As actualizações estão suspensas: retoma-as em Agent Updates';
        if (!empty($srv['maintenance'])) return 'O servidor está em manutenção';
        return "O servidor vai buscar o pacote {$x['name']} {$t['version']}";
    }
    case 'recipe': {
        $rec = ($S['recipe'])($x['rid']);
        if (!$rec) throw new AiPjError("A receita {$x['rid']} deixou de estar publicada", 409);
        $def = (json_decode($rec['manifest'], true) ?: [])['recipe'] ?? [];
        if (!empty($def['privileged']) || in_array('pk_shell_agent', (array)($def['operations'] ?? []), true)) throw new AiPjError("A receita {$x['rid']} precisa de aprovação em Installations", 409);
        $want = ai_su_params($def, $x['params']);
        $same = fn($i) => ai_su_params($def, json_decode((string)$i['params_json'], true) ?: []) === $want;
        if (empty($x['iid'])) {   // já instalada (à mão ou por outro modelo) com esta versão e este ambiente?
            $q = $pdo->prepare("SELECT * FROM aiimg_installs WHERE server_id=? AND rid=? AND mode IN ('apply','verify','recover') AND status IN ('done','failed') ORDER BY id DESC");
            $q->execute([$sid, $x['rid']]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) if ($same($l)) {
                if ($l['status'] === 'done' && $l['mode'] !== 'recover' && $l['version'] === $rec['version']) return null;
                break;
            }
        }
        $mine = !empty($x['iid']) ? ai_pj_row($pdo, "SELECT * FROM aiimg_installs WHERE id=?", [$x['iid']]) : null;
        if ($mine && in_array($mine['status'], ['queued', 'sent', 'running'], true)) {
            $p = json_decode((string)$mine['progress_json'], true) ?: [];
            return ($mine['mode'] === 'dry_run' ? 'Simulação' : 'Instalação') . " de {$x['rid']}" . ($mine['status'] === 'queued' ? ' em fila' : (isset($p['pct']) ? ' · ' . (int)$p['pct'] . '% ' . ($p['msg'] ?? '') : ' a correr'));
        }
        if ($mine && $mine['status'] !== 'done') throw new AiPjError(($mine['mode'] === 'dry_run' ? 'A simulação' : 'A instalação') . " de {$x['rid']} não terminou bem: " . ($mine['error'] ?: $mine['status']) . ' (registo em Installations)', 409);
        if ($mine && $mine['mode'] === 'apply') return null;
        // outra operação da mesma receita neste servidor (outra activação ou alguém em Installations): espera por ela
        if (ai_pj_row($pdo, "SELECT id FROM aiimg_installs WHERE server_id=? AND rid=? AND status IN ('awaiting','queued','sent','running')", [$sid, $x['rid']])) return "À espera de outra operação de {$x['rid']} neste servidor (Installations)";
        $mode = $mine && (int)$mine['recipe_id'] === (int)$rec['id'] ? 'apply' : 'dry_run';
        $pdo->prepare("INSERT INTO aiimg_installs (server_id, recipe_id, rid, version, mode, params_json, status, requested_by, dry_run_id" . ($mode === 'apply' ? ', approved_by, approved_at' : '') . ") VALUES (?,?,?,?,?,?,'queued',?,?" . ($mode === 'apply' ? ',?,?' : '') . ')')
            ->execute(array_merge([$sid, $rec['id'], $x['rid'], $rec['version'], $mode, json_encode((object)$x['params'], JSON_UNESCAPED_UNICODE), $s['requested_by'], $mode === 'apply' ? $mine['id'] : null], $mode === 'apply' ? [$s['requested_by'], $now] : []));
        $x['iid'] = (int)$pdo->lastInsertId();
        return ($mode === 'dry_run' ? 'Simulação' : 'Instalação') . " de {$x['rid']} em fila";
    }
    case 'install': case 'load': {
        $v = ai_mr_version($pdo, $s['model_id'], $s['version']);
        if (!$v || $v['status'] !== 'approved') throw new AiPjError('O modelo deixou de estar aprovado', 409);
        if (!empty($x['cid'])) {
            $c = ai_pj_row($pdo, "SELECT * FROM aiimg_mr_cmds WHERE id=?", [$x['cid']]);
            if ($c && $c['status'] === 'done') return null;
            if (!$c || $c['status'] === 'failed') throw new AiPjError(($x['k'] === 'install' ? 'Instalar' : 'Carregar') . ' o modelo falhou: ' . ($c['error'] ?? 'pedido desaparecido'), 409);
            return ($x['k'] === 'install' ? 'A instalar os pesos no servidor' : 'A carregar em memória') . ($c['progress'] ? ' · ' . $c['progress'] : '');
        }
        foreach ($rt['modelrt']['models'] ?? [] as $m)
            if (($m['id'] ?? '') === $s['model_id'] && ($m['version'] ?? '') === $s['version'] && ($m['state'] === 'loaded' || ($x['k'] === 'install' && $m['state'] === 'installed'))) return null;
        $c = ai_pj_row($pdo, "SELECT id FROM aiimg_mr_cmds WHERE server_id=? AND model_id=? AND version=? AND op=? AND status IN ('queued','sent','running')", [$sid, $s['model_id'], $s['version'], $x['k']]);
        if (!$c) {
            $par = $x['k'] === 'load' ? ['load_params' => new stdClass(), 'remove_old' => false, 'load' => false] : new stdClass();
            $pdo->prepare("INSERT INTO aiimg_mr_cmds (server_id, model_id, version, op, params_json, status, requested_by, created_at) VALUES (?,?,?,?,?,'queued',?,?)")
                ->execute([$sid, $s['model_id'], $s['version'], $x['k'], ai_mr_json($par), $s['requested_by'], $now]);
            $c = ['id' => $pdo->lastInsertId()];
        }
        $x['cid'] = (int)$c['id'];
        return $x['k'] === 'install' ? 'Pedido de instalação do modelo em fila' : 'Pedido para carregar em fila';
    }
    }
    throw new AiPjError('Passo desconhecido', 500);
}

// ───────────────────────── API web ─────────────────────────
// $deps = ['head' => fn(bucket, chave): ?{size, sha256}, 'publish_package' => fn(nome), 'publish_recipe' => fn(rid): receita, 'S' => ver ai_su_advance]
// Os pesos são do tipo de modelo que o adaptador carrega? (ex.: CHMv2 usa o DINOv3 por dentro, mas é outro modelo.) Só recusa quando tem a certeza.
function ai_su_check_config(array $m, array $deps): void {
    $re = AI_SU_MODEL_TYPES[$m['entry']['package'] ?? ''] ?? null;
    if (!$re || empty($deps['get'])) return;
    foreach ($m['weights'] ?? [] as $w) {
        if ($w['name'] !== 'config.json' || (int)$w['size'] > 1048576) continue;
        $c = json_decode((string)($deps['get'])('ai-models', substr($w['ref'], 10)), true);
        $t = is_array($c) && is_string($c['model_type'] ?? null) ? $c['model_type'] : null;
        if ($t !== null && !preg_match($re, $t))
            ai_pj_fail(422, 'Estes pesos são de outro tipo de modelo («' . mb_substr($t, 0, 60) . "») e não funcionam como {$m['id']}: descarrega os ficheiros de "
                . (($m['source']['url'] ?? '') ?: 'o modelo certo') . ' e envia-os de novo (o PK cria uma versão nova)');
    }
}
function ai_su_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $deps): array {
    if (!in_array($action, AI_SU_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $now = date('Y-m-d H:i:s');
    if ($action === 'ms_list') {
        $rows = $pdo->query("SELECT * FROM aiimg_mr_setups ORDER BY id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
        foreach (array_unique(array_column(array_filter($rows, fn($r) => $r['status'] === 'running'), 'server_id')) as $sid) ai_su_advance($pdo, (int)$sid, $deps['S']);
        return ['setups' => array_map(fn($r) => ai_su_public($pdo, $r, $names), $pdo->query("SELECT * FROM aiimg_mr_setups ORDER BY id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC))];
    }
    if (!$isAdmin) ai_pj_fail(403, 'Só administradores activam modelos');
    $head = $deps['head'] ?? null;
    switch ($action) {
    case 'ms_version': {   // {model_id, weights: [{name, sha256, size}]} → {version, approved, have: [nomes já no MinIO]}
        if (!$head) ai_pj_fail(409, 'O armazenamento MinIO não está configurado (página Storage)');
        $mid = (string)($in['model_id'] ?? '');
        $w = is_array($in['weights'] ?? null) ? $in['weights'] : [];
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/', $mid)) ai_pj_fail(422, 'model_id inválido');
        if (!$w || count($w) > 200) ai_pj_fail(422, 'weights: 1 a 200 ficheiros');
        foreach ($w as $x) if (!is_array($x) || !preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}(/[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}){0,3}$~D', (string)($x['name'] ?? '')) || str_contains((string)$x['name'], '..') || !preg_match('/^[0-9a-f]{64}$/', (string)($x['sha256'] ?? '')) || !is_int($x['size'] ?? null) || $x['size'] < 1) ai_pj_fail(422, 'weights: nome, sha256 e size');
        for ($n = 0; $n < 50; $n++) {
            $v = ai_mr_version($pdo, $mid, "1.$n");
            if ($v && $v['status'] === 'retired') continue;
            if ($v && $v['status'] === 'approved') {
                if (ai_su_same_weights(json_decode($v['manifest'], true)['weights'] ?? [], $w)) return ['version' => "1.$n", 'approved' => true, 'have' => array_column($w, 'name')];
                continue;
            }
            $have = [];
            foreach ($w as $x) {
                $h = $head('ai-models', "models/$mid/1.$n/{$x['name']}");
                if (!is_array($h)) ai_pj_fail(502, 'Não foi possível consultar o MinIO');
                if ($h['size'] < 0) continue;
                // sem SHA-256 guardado (envio por partes) aceita-se pelo tamanho: o servidor confere o SHA-256 ao instalar e nunca aceita bytes diferentes
                if ($h['size'] !== $x['size'] || ($h['sha256'] !== null && $h['sha256'] !== $x['sha256'])) continue 2;
                $have[] = $x['name'];
            }
            return ['version' => "1.$n", 'approved' => false, 'have' => $have];
        }
        ai_pj_fail(409, 'Demasiadas versões deste modelo');
    }
    case 'ms_start': {   // {manifest} ou {model_id, version} já registados · {server_ids[], load, accept_license}
        if (empty($in['accept_license'])) ai_pj_fail(422, 'Confirma que leste e aceitas a licença do modelo');
        if (!$head) ai_pj_fail(409, 'O armazenamento MinIO não está configurado (página Storage)');
        if (isset($in['manifest'])) [$m, $e] = ai_mr_norm_manifest($in['manifest']);
        else {
            $v = ai_mr_version($pdo, (string)($in['model_id'] ?? ''), (string)($in['version'] ?? ''));
            if (!$v) ai_pj_fail(404, 'Versão não encontrada');
            [$m, $e] = ai_mr_norm_manifest(json_decode($v['manifest'], true));
        }
        if ($e) ai_pj_fail(422, 'Manifesto inválido: ' . implode('; ', array_slice($e, 0, 6)));
        $m = json_decode(ai_mr_json($m), true);
        $v = ai_mr_version($pdo, $m['id'], $m['version']);
        if ($v && $v['status'] === 'retired') ai_pj_fail(409, 'Esta versão foi retirada: reactiva-a ou usa outra');
        if ($v && $v['status'] === 'approved') {
            $old = json_decode($v['manifest'], true);
            if (!ai_su_same_weights($old['weights'] ?? [], $m['weights'])) ai_pj_fail(409, "A versão {$m['version']} já está aprovada com outros pesos: usa uma versão nova");
            $m = $old;   // o manifesto assinado é o que conta
        }
        $ids = array_values(array_unique(array_map('intval', is_array($in['server_ids'] ?? null) ? $in['server_ids'] : [])));
        if (!$ids || count($ids) > 20) ai_pj_fail(422, 'Escolhe pelo menos um servidor');
        foreach ($ids as $sid) ai_mr_server($pdo, $sid, $uid, $isAdmin, true);
        foreach ($m['weights'] as $w) {
            $h = $head('ai-models', substr($w['ref'], 10));
            if (!is_array($h)) ai_pj_fail(502, 'Não foi possível consultar o MinIO');
            if ($h['size'] !== $w['size']) ai_pj_fail(409, "O ficheiro {$w['name']} " . ($h['size'] < 0 ? 'não está' : 'está incompleto ou é outro') . ' no MinIO: envia os pesos primeiro');
        }
        ai_su_check_config($m, $deps);
        // pacote e receitas primeiro: se uma verificação falhar, o modelo não chega a ser aprovado
        ($deps['publish_package'])($m['entry']['package']);
        $rec = ai_su_recipes($m, $deps['publish_recipe']);
        if (!$v || $v['status'] === 'draft') {
            ai_mr_api($pdo, 'mr_save', 'POST', $uid, $isAdmin, ['manifest' => $m], [], $names);
            ai_mr_api($pdo, 'mr_approve', 'POST', $uid, $isAdmin, ['model_id' => $m['id'], 'version' => $m['version']], [], $names);
        }
        $steps = [['k' => 'agent', 'label' => 'Agente compatível', 'min' => array_intersect(AI_SU_TASKS_281, $m['tasks']) ? '2.8.1' : AI_SU_MIN_AGENT],
                  ['k' => 'package', 'label' => 'Pacote ' . $m['entry']['package'], 'name' => $m['entry']['package']]];
        foreach ($rec as $r) $steps[] = ['k' => 'recipe', 'label' => 'Receita ' . $r['rid']] + $r;
        $steps[] = ['k' => 'install', 'label' => 'Pesos no servidor'];
        if (!empty($in['load'])) $steps[] = ['k' => 'load', 'label' => 'Carregar em memória'];
        $out = [];
        foreach ($ids as $sid) {
            $o = ai_pj_row($pdo, "SELECT id FROM aiimg_mr_setups WHERE server_id=? AND model_id=? AND version=? AND status='running'", [$sid, $m['id'], $m['version']]);
            if (!$o) {
                $pdo->prepare("INSERT INTO aiimg_mr_setups (server_id, model_id, version, status, step, steps_json, requested_by, created_at, updated_at) VALUES (?,?,?,'running',0,?,?,?,?)")
                    ->execute([$sid, $m['id'], $m['version'], ai_mr_json($steps), $uid, $now, $now]);
                $o = ['id' => $pdo->lastInsertId()];
            }
            $out[] = (int)$o['id'];
            ai_su_advance($pdo, $sid, $deps['S']);
        }
        return ['ok' => true, 'ids' => $out, 'model_id' => $m['id'], 'version' => $m['version'], 'recipes' => array_column($rec, 'rid')];
    }
    case 'ms_retry': case 'ms_cancel': {
        $s = ai_pj_row($pdo, "SELECT * FROM aiimg_mr_setups WHERE id=?", [(int)($in['id'] ?? 0)]);
        if (!$s) ai_pj_fail(404, 'Activação não encontrada');
        if ($action === 'ms_cancel') {   // pára aqui; um pedido já entregue ao agente termina, mas nada mais se pede
            if ($s['status'] !== 'running') ai_pj_fail(409, 'Já terminou');
            $pdo->prepare("UPDATE aiimg_mr_setups SET status='cancelled', note=NULL, updated_at=?, ended_at=? WHERE id=? AND status='running'")->execute([$now, $now, $s['id']]);
            $x = (json_decode($s['steps_json'], true) ?: [])[(int)$s['step']] ?? [];
            if (!empty($x['iid'])) $pdo->prepare("UPDATE aiimg_installs SET status='cancelled', ended_at=? WHERE id=? AND status='queued'")->execute([$now, $x['iid']]);
            if (!empty($x['cid'])) $pdo->prepare("UPDATE aiimg_mr_cmds SET status='failed', error='cancelado', ended_at=? WHERE id=? AND status='queued'")->execute([$now, $x['cid']]);
            return ['ok' => true];
        }
        if (!in_array($s['status'], ['failed', 'cancelled'], true)) ai_pj_fail(409, 'Só se repete uma activação falhada ou cancelada');
        if (ai_pj_row($pdo, "SELECT id FROM aiimg_mr_setups WHERE server_id=? AND model_id=? AND version=? AND status='running'", [$s['server_id'], $s['model_id'], $s['version']])) ai_pj_fail(409, 'Já há uma activação deste modelo em curso neste servidor');
        $v = ai_mr_version($pdo, $s['model_id'], $s['version']);
        if ($v) ai_su_check_config(json_decode($v['manifest'], true) ?: [], $deps);   // com estes pesos nunca vai carregar: não vale a pena repetir
        $steps = json_decode($s['steps_json'], true) ?: [];
        if (isset($steps[(int)$s['step']])) unset($steps[(int)$s['step']]['iid'], $steps[(int)$s['step']]['cid']);   // o passo que falhou recomeça; os feitos não se repetem
        $pdo->prepare("UPDATE aiimg_mr_setups SET status='running', steps_json=?, error=NULL, note=NULL, updated_at=?, ended_at=NULL WHERE id=?")->execute([ai_mr_json($steps), $now, $s['id']]);
        ai_su_advance($pdo, (int)$s['server_id'], $deps['S']);
        return ['ok' => true];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
    return [];
}
