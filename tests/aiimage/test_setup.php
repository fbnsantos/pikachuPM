<?php
// Testes da activação de modelos (api/aiimage_setup.php) sobre SQLite em memória: php tests/aiimage/test_setup.php
// Dos pesos no MinIO até «disponível»: versão, permissões, licença, ordem das receitas (dry-run → instalação), espera pelo agente/pacote, falhas, repetir e cancelar.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
foreach (['projects', 'datasets', 'models', 'setup'] as $f) require __DIR__ . "/../../api/aiimage_$f.php";
function ai_n($v, ?float $min = null, ?float $max = null): ?float { return is_numeric($v) && ($min === null || $v >= $min) && ($max === null || $v <= $max) ? (float)$v : null; }
function ai_s($v, int $n, string $re = '/[\x00-\x1f<>]/u'): ?string { return is_string($v) ? mb_substr(preg_replace($re, '', $v), 0, $n) : null; }
function ai_sign(string $m): string { return base64_encode('sig:' . hash('sha256', $m)); }
$HIST = [];
function ai_history($pdo, $sid, $type, $ver, $from, $detail) { global $HIST; $HIST[] = $detail; return true; }

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }
function fails(callable $f, int $code, string $msg) { try { $f(); ok(false, $msg . ' (não falhou)'); } catch (AiPjError $e) { ok($e->getCode() === $code, $msg . " [{$e->getCode()}: {$e->getMessage()}]"); } }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
ai_pj_schema($pdo); ai_ds_schema($pdo); ai_mr_schema($pdo); ai_su_schema($pdo);
$pdo->exec("CREATE TABLE aiimg_servers (id INTEGER PRIMARY KEY, owner_id INT, name TEXT, token_hash TEXT, last_seen TEXT, runtime_json TEXT, agent_version TEXT, updates_paused INT DEFAULT 0, maintenance INT DEFAULT 0)");
$pdo->exec("CREATE TABLE aiimg_installs (id INTEGER PRIMARY KEY AUTOINCREMENT, server_id INT, recipe_id INT, rid TEXT, version TEXT, mode TEXT, params_json TEXT, status TEXT, requested_by INT NOT NULL,
    approved_by INT, approved_at TEXT, dry_run_id INT, progress_json TEXT, error TEXT, ended_at TEXT)");
function runtime(int $sid, array $rt, string $ver = '2.8.1') { global $pdo; $pdo->prepare("REPLACE INTO aiimg_servers (id, owner_id, name, token_hash, runtime_json, agent_version) VALUES (?,2,?,'h',?,?)")->execute([$sid, "gpu$sid", json_encode($rt), $ver]); }
$FEAT = ['modelrt', 'recipes', 'packages'];
$PKG = ['version' => '1.0.0', 'sha' => str_repeat('p', 64)];
$ready = ['features' => $FEAT, 'packages' => ['pkgrounding' => ['version' => '1.0.0', 'active' => true, 'sha' => $PKG['sha'], 'failed' => []],
                                            'pkdino' => ['version' => '1.0.0', 'active' => true, 'sha' => $PKG['sha'], 'failed' => []]]];
runtime(1, ['features' => $FEAT], '2.8.0'); runtime(2, $ready); runtime(3, $ready); runtime(4, $ready);

// receitas e manifestos REAIS do repositório
$A = __DIR__ . '/../../assets/aiimage/';
$PUB = []; $PKGS = [];
$recipe = function (string $rid) use ($A) { return json_decode(file_get_contents($A . "recipes/$rid.json"), true); };
$S = ['paused' => false, 'pkg' => function ($n) use ($PKG) { return $PKG; },
      'recipe' => function ($rid) use (&$PUB, $recipe) { return in_array($rid, $PUB, true) ? ['id' => crc32($rid), 'version' => $recipe($rid)['version'], 'manifest' => json_encode(['recipe' => $recipe($rid)])] : null; }];
$OBJ = [];
$deps = ['S' => $S, 'head' => function ($b, $k) use (&$OBJ) { return $OBJ["$b/$k"] ?? ['size' => -1, 'sha256' => null]; },
         'publish_package' => function ($n) use (&$PKGS) { $PKGS[] = $n; },
         'publish_recipe' => function ($rid) use (&$PUB, $recipe) { if (!in_array($rid, $PUB, true)) $PUB[] = $rid; return $recipe($rid); }];
const ADMIN = 1, OWNER = 2;
$names = [1 => 'alice', 2 => 'bruno'];
function su(int $uid, string $a, array $in = []): array { global $pdo, $deps, $names; return ai_su_api($pdo, $a, $a === 'ms_list' ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $deps); }
function one(int $id): array { foreach (su(ADMIN, 'ms_list')['setups'] as $s) if ($s['id'] === $id) return $s; return []; }
// agente simulado: um contacto = avançar + executar o que estiver em fila; devolve o que executou
function beat(int $sid, ?string $failOn = null): array {
    global $pdo, $S;
    ai_su_advance($pdo, $sid, $S);
    $did = [];
    foreach ($pdo->query("SELECT * FROM aiimg_installs WHERE server_id=$sid AND status='queued' ORDER BY id")->fetchAll() as $i) {
        $bad = $failOn === "{$i['mode']}:{$i['rid']}";
        $pdo->prepare("UPDATE aiimg_installs SET status=?, error=? WHERE id=?")->execute([$bad ? 'failed' : 'done', $bad ? 'pip falhou' : null, $i['id']]);
        $did[] = "{$i['mode']}:{$i['rid']}";
    }
    foreach ($pdo->query("SELECT * FROM aiimg_mr_cmds WHERE server_id=$sid AND status='queued' ORDER BY id")->fetchAll() as $c) {
        $bad = $failOn === $c['op'];
        $pdo->prepare("UPDATE aiimg_mr_cmds SET status=?, error=? WHERE id=?")->execute([$bad ? 'failed' : 'done', $bad ? 'sem VRAM' : null, $c['id']]);
        $did[] = $c['op'];
    }
    return $did;
}
function run(int $sid, ?string $failOn = null): array { $d = []; for ($i = 0; $i < 30; $i++) $d = array_merge($d, beat($sid, $failOn)); return $d; }

$gd = json_decode(file_get_contents($A . 'packages/pkgrounding/models/grounding-dino-tiny.json'), true);
$w = []; foreach (['config.json', 'model.safetensors', 'tokenizer.json'] as $i => $n) $w[] = ['name' => $n, 'sha256' => str_repeat(dechex($i + 1), 64), 'size' => 100 + $i];
$put = function (string $ver, array $ws, ?string $mid = null) use (&$OBJ, $gd) { foreach ($ws as $x) $OBJ['ai-models/models/' . ($mid ?? $gd['id']) . "/$ver/{$x['name']}"] = ['size' => $x['size'], 'sha256' => null]; };
$withW = function (array $m, string $ver, array $ws) { $m['version'] = $ver; $m['weights'] = array_map(fn($x) => $x + ['ref' => "ai-models/models/{$m['id']}/$ver/{$x['name']}"], $ws); return $m; };

// ── escolha da versão e retoma do envio ──
fails(fn() => su(OWNER, 'ms_version', ['model_id' => $gd['id'], 'weights' => $w]), 403, 'só administradores');
ok(su(ADMIN, 'ms_version', ['model_id' => $gd['id'], 'weights' => $w]) === ['version' => '1.0', 'approved' => false, 'have' => []], 'primeira vez: versão 1.0, nada no MinIO');
$put('1.0', [$w[0]]);
ok(su(ADMIN, 'ms_version', ['model_id' => $gd['id'], 'weights' => $w])['have'] === ['config.json'], 'envio interrompido: retoma na mesma versão, sem reenviar o que já lá está');
$w2 = $w; $w2[0]['size'] = 999;
ok(su(ADMIN, 'ms_version', ['model_id' => $gd['id'], 'weights' => $w2])['version'] === '1.1', 'ficheiro diferente do que está no MinIO: versão nova (nunca se substitui)');
fails(fn() => su(ADMIN, 'ms_version', ['model_id' => $gd['id'], 'weights' => [['name' => '../x', 'sha256' => str_repeat('a', 64), 'size' => 1]]]), 422, 'nome de ficheiro perigoso recusado');

// ── arranque: condições ──
$m = $withW($gd, '1.0', $w);
$go = ['manifest' => $m, 'server_ids' => [2], 'load' => true, 'accept_license' => true];
fails(fn() => su(OWNER, 'ms_start', $go), 403, 'dono do servidor sem ser admin não activa');
fails(fn() => su(ADMIN, 'ms_start', ['accept_license' => false] + $go), 422, 'sem aceitar a licença não arranca');
fails(fn() => su(ADMIN, 'ms_start', $go), 409, 'pesos em falta no MinIO');
$put('1.0', $w);
fails(fn() => su(ADMIN, 'ms_start', ['server_ids' => []] + $go), 422, 'sem servidores');
fails(fn() => su(ADMIN, 'ms_start', ['server_ids' => [99]] + $go), 404, 'servidor inexistente');
ok(ai_mr_version($pdo, $gd['id'], '1.0') === null && !$PUB, 'nada foi aprovado nem publicado pelas tentativas recusadas');
$bad = $deps; $deps['publish_recipe'] = function ($rid) { ai_pj_fail(422, 'verificações'); };
fails(fn() => su(ADMIN, 'ms_start', $go), 422, 'receita que não passa as verificações pára tudo');
ok(ai_mr_version($pdo, $gd['id'], '1.0') === null, '… e o modelo não chega a ser aprovado');
$deps = $bad;

// ── caminho completo (Grounding DINO) ──
$r = su(ADMIN, 'ms_start', $go);
$v = ai_mr_version($pdo, $gd['id'], '1.0');
ok($v['status'] === 'approved' && $v['signature'] && array_unique($PKGS) === ['pkgrounding'], 'pacote publicado, manifesto aprovado e assinado');
$pos = array_flip($r['recipes']);
ok(isset($pos['pytorch-cuda']) && end($r['recipes']) === 'groundingdino' && $pos['python-venv'] === 0 && $pos['pillow'] < $pos['groundingdino'] && $pos['hf-transformers'] < $pos['groundingdino'], 'receitas por ordem de dependência: ' . implode(' → ', $r['recipes']));
ok(su(ADMIN, 'ms_start', $go)['ids'] === $r['ids'], 'carregar duas vezes no botão não duplica a activação');
$did = run(2);
$want = []; foreach ($r['recipes'] as $x) { $want[] = "dry_run:$x"; $want[] = "apply:$x"; } $want[] = 'install'; $want[] = 'load';
ok($did === $want, 'cada receita: simulação e só depois instalação; no fim instala e carrega o modelo, sem pedidos repetidos');
$s = one($r['ids'][0]);
ok($s['status'] === 'done' && !array_filter($s['steps'], fn($x) => $x['state'] !== 'done') && $s['requested_by'] === 'alice', 'disponível, com todos os passos feitos');
$ap = $pdo->query("SELECT * FROM aiimg_installs WHERE mode='apply' LIMIT 1")->fetch();
ok((int)$ap['approved_by'] === ADMIN && $ap['dry_run_id'] && json_decode($ap['params_json'], true) === ['venv' => 'pk-ai'], 'instalação com quem aprovou, a simulação correspondente e o ambiente do modelo');

// ── pesos de outro tipo de modelo (ex.: CHMv2 enviado como DINOv3) ──
$dl = ['id' => 'dinov3-vitl16'] + json_decode(file_get_contents($A . 'packages/pkdino/models/dinov3-vits16.json'), true);
$put('1.0', $w, 'dinov3-vitl16');
$CFG = '{"model_type":"chmv2","backbone_config":{"model_type":"dinov3_vit"}}';
$deps['get'] = function ($b, $k) use (&$CFG) { return $CFG; };
$gl = ['manifest' => $withW($dl, '1.0', $w), 'server_ids' => [4], 'load' => true, 'accept_license' => true];
fails(fn() => su(ADMIN, 'ms_start', $gl), 422, 'CHMv2 como DINOv3: recusado');
ok(ai_mr_version($pdo, 'dinov3-vitl16', '1.0') === null, '… sem aprovar o modelo');
$CFG = '{"model_type":"dinov3_vit"}';
$idl = su(ADMIN, 'ms_start', $gl)['ids'][0]; run(4, 'load');
ok(one($idl)['status'] === 'failed', 'DINOv3 verdadeiro aceite');
$CFG = '{"model_type":"chmv2"}';
fails(fn() => su(ADMIN, 'ms_retry', ['id' => $idl]), 422, 'repetir com pesos incompatíveis explica o problema em vez de falhar outra vez');
unset($deps['get']);
$pdo->exec("DELETE FROM aiimg_mr_setups WHERE server_id=4"); $pdo->exec("DELETE FROM aiimg_mr_cmds WHERE server_id=4"); $pdo->exec("DELETE FROM aiimg_installs WHERE server_id=4");

// ── segundo modelo no mesmo servidor: só o que falta ──
$dino = ['id' => 'dinov3-vits16', 'version' => '1.0', 'entry' => ['package' => 'pkdino', 'module' => 'adapters', 'class' => 'Dinov3']] + json_decode(file_get_contents($A . 'packages/pkdino/models/dinov3-vits16.json'), true);
$put('1.0', $w, 'dinov3-vits16');
$r2 = su(ADMIN, 'ms_start', ['manifest' => $withW($dino, '1.0', $w), 'server_ids' => [2], 'accept_license' => true]);
ok(run(2) === ['dry_run:dinov3', 'apply:dinov3', 'install'], 'as receitas já instaladas não se repetem; sem «carregar» se não foi pedido');
ok(one($r2['ids'][0])['status'] === 'done', 'DINOv3 disponível');

// ── à espera do agente e do pacote ──
$r3 = su(ADMIN, 'ms_start', ['model_id' => $gd['id'], 'version' => '1.0', 'server_ids' => [1], 'accept_license' => true]);
ok(run(1) === [] && one($r3['ids'][0])['status'] === 'running' && str_contains(one($r3['ids'][0])['note'], '2.8.1'), 'agente antigo: espera e diz o que falta (não falha)');
runtime(1, ['features' => $FEAT]); run(1);
ok(str_contains(one($r3['ids'][0])['note'], 'pacote pkgrounding'), 'agente actualizado: continua sozinha e espera pelo pacote');
runtime(1, ['packages' => ['pkgrounding' => ['active' => false, 'sha' => null, 'failed' => ['1.0.0']]]] + $ready); run(1);
ok(one($r3['ids'][0])['status'] === 'failed' && str_contains(one($r3['ids'][0])['error'], 'pkgrounding'), 'pacote que o agente não conseguiu instalar: falha explicada');

// ── falha a meio e repetir ──
$r4 = su(ADMIN, 'ms_start', ['model_id' => $gd['id'], 'version' => '1.0', 'server_ids' => [3], 'load' => true, 'accept_license' => true]);
$d = run(3, 'apply:pytorch-cuda');
ok(end($d) === 'apply:pytorch-cuda' && one($r4['ids'][0])['status'] === 'failed' && str_contains(one($r4['ids'][0])['error'], 'pip falhou'), 'receita falhada pára a activação com o erro real');
fails(fn() => su(OWNER, 'ms_retry', ['id' => $r4['ids'][0]]), 403, 'repetir é só para administradores');
su(ADMIN, 'ms_retry', ['id' => $r4['ids'][0]]);
$d = run(3, 'load');
ok(array_slice($d, 0, 2) === ['dry_run:pytorch-cuda', 'apply:pytorch-cuda'] && !in_array('apply:python-venv', $d, true), 'repetir recomeça no passo que falhou, com nova simulação');
ok(one($r4['ids'][0])['status'] === 'failed' && str_contains(one($r4['ids'][0])['error'], 'sem VRAM'), 'falha ao carregar mostrada');
su(ADMIN, 'ms_retry', ['id' => $r4['ids'][0]]);
ok(run(3) === ['load'] && one($r4['ids'][0])['status'] === 'done', 'repetir só o carregamento');

// ── outra operação em curso e cancelar ──
$pdo->exec("INSERT INTO aiimg_installs (server_id, recipe_id, rid, version, mode, params_json, status, requested_by) VALUES (4, 1, 'python-venv', '1.0.0', 'dry_run', '{}', 'awaiting', 2)");
$r5 = su(ADMIN, 'ms_start', ['model_id' => $gd['id'], 'version' => '1.0', 'server_ids' => [4], 'accept_license' => true]);
ok(str_contains(one($r5['ids'][0])['note'], 'outra operação'), 'não atropela uma operação manual da mesma receita');
$pdo->exec("UPDATE aiimg_installs SET status='rejected' WHERE server_id=4");
ai_su_advance($pdo, 4, $S);
su(ADMIN, 'ms_cancel', ['id' => $r5['ids'][0]]);
ok(run(4) === [] && one($r5['ids'][0])['status'] === 'cancelled', 'cancelar retira o pedido em fila e nada mais se pede');
fails(fn() => su(ADMIN, 'ms_cancel', ['id' => $r5['ids'][0]]), 409, 'cancelar duas vezes');

// ── segurança ──
fails(fn() => ai_su_recipes($gd, fn($rid) => ['privileged' => $rid === 'python-venv'] + $recipe($rid)), 409, 'receita privilegiada nunca entra na activação automática');
$PUBx = $PUB; $PUB = [];
su(ADMIN, 'ms_retry', ['id' => $r5['ids'][0]]);
ok(one($r5['ids'][0])['status'] === 'failed', 'receita retirada a meio: pára');
$PUB = $PUBx;
ai_mr_api($pdo, 'mr_retire', 'POST', ADMIN, true, ['model_id' => $gd['id'], 'version' => '1.0'], [], $names);
su(ADMIN, 'ms_retry', ['id' => $r5['ids'][0]]); run(4);
ok(str_contains(one($r5['ids'][0])['error'], 'aprovado'), 'versão retirada a meio não se instala');
fails(fn() => su(ADMIN, 'ms_start', ['model_id' => $gd['id'], 'version' => '1.0', 'server_ids' => [4], 'accept_license' => true]), 409, 'versão retirada não se activa');
ok(su(ADMIN, 'ms_version', ['model_id' => $gd['id'], 'weights' => $w])['version'] === '1.1', 'depois de retirada, os mesmos pesos entram numa versão nova');
$put('1.0', $w, 'dinov3-vits16');
ok(su(ADMIN, 'ms_version', ['model_id' => 'dinov3-vits16', 'weights' => $w])['approved'] === true, 'mesmos pesos já aprovados: reutiliza a versão, sem reenviar');
ok(su(OWNER, 'ms_list')['setups'] !== [], 'todos vêem o andamento');
echo "$fails falha(s)\n";
exit($fails ? 1 : 0);
