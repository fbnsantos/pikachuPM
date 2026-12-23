<?php
// Imagens sintéticas (api/aiimage_genimg.php) sobre SQLite em memória, com o plugin pkgenimg.batch real e um modelo simulado: php tests/aiimage/test_genimg.php
// O essencial: nunca se parte de validação/teste nem de outra sintética; uma sintética nunca fica em validação/teste, seja qual for o caminho; nada entra sem uma pessoa escolher; originais e anotações intactos.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
foreach (['media', 'explorer', 'studio', 'embeddings', 'models', 'sam3', 'grounding', 'workflow', 'active', 'training', 'teacher', 'setup', 'genimg'] as $f) require_once __DIR__ . "/../../api/aiimage_$f.php";
if (!function_exists('ai_history')) { function ai_history(...$a) {} }
$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach (['pj', 'ds', 'an', 'io', 'on', 'md', 'ex', 'as', 'emb', 'mr', 'sam', 'gd', 'wf', 'al', 'tr', 'ts', 'gi'] as $x) ("ai_{$x}_schema")($pdo);
$pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT, name TEXT)");
$pdo->exec("CREATE TABLE aiimg_servers (id INTEGER PRIMARY KEY, name TEXT, owner_id INT, token_hash TEXT, last_seen TEXT, maintenance INT DEFAULT 0, runtime_json TEXT)");
const OWNER = 2, RES = 4, ANN = 5, VIEW = 6, OUT = 7;
$names = [2 => 'bruno', 4 => 'dani', 5 => 'eva', 6 => 'filipe', 7 => 'gil'];
$S3 = []; $JOBS = []; $STATUS = []; $down = false;
$store = ['put' => function ($b, $k, $body) use (&$S3) { if (isset($S3["$b/$k"])) return $S3["$b/$k"] === $body ? null : 'exists'; $S3["$b/$k"] = $body; return null; },
    'head' => fn($b, $k) => isset($S3["$b/$k"]) ? ['sha256' => hash('sha256', $S3["$b/$k"]), 'size' => strlen($S3["$b/$k"])] : ['sha256' => null, 'size' => -1],
    'get' => function ($b, $k) use (&$S3) { return $S3["$b/$k"] ?? null; },
    'copy' => function ($sb, $sk, $b, $k, $sha, $size) use (&$S3, $pdo) {
        $t = $S3["$sb/$sk"] ?? null;
        if ($t === null || hash('sha256', $t) !== $sha || strlen($t) !== $size) return 'a origem não corresponde';
        $S3["$b/$k"] = $t;
        $pdo->prepare('INSERT INTO aiimg_store_objects VALUES (?,?,?,?,?,?)')->execute([$b, $k, hash('sha256', $k), $sha, $size, basename($k)]);
        return null;
    }];
$deps = ['store' => $store, 'job' => function ($s) use (&$JOBS, &$STATUS) { $JOBS[$s['uuid']] = $s; $STATUS[$s['uuid']] = 'queued'; return ['warning' => null]; }, 'job_status' => function ($u) use (&$STATUS) { return $STATUS[$u] ?? null; },
    'job_info' => function ($uu) use (&$STATUS) { $o = []; foreach ($uu as $u) $o[$u] = ['status' => $STATUS[$u], 'progress' => null, 'server' => 'gpu', 'error' => 'CUDA out of memory']; return $o; }, 'job_cancel' => function ($u) use (&$STATUS) { $STATUS[$u] = 'cancelled'; },
    'lines' => function ($b, $k, $fn) use (&$S3, &$down) { if ($down) return 'MinIO em baixo'; if (!isset($S3["$b/$k"])) return false; foreach (explode("\n", $S3["$b/$k"]) as $l) if (is_array($d = json_decode($l, true))) $fn($d); return true; }];
function call(int $u, string $a, array $p = []): array {
    global $pdo, $names, $deps, $store;
    try {
        if (in_array($a, AI_GI_ACTIONS, true)) { $g = in_array($a, AI_GI_GET, true); return [200, ai_gi_api($pdo, $a, $g ? 'GET' : 'POST', $u, false, $names, $g ? [] : $p, $g ? $p : [], $deps)]; }
        if (in_array($a, AI_PJ_ACTIONS, true)) return [200, ai_pj_api($pdo, $a, 'POST', $u, false, $names, $p, [])];
        return [200, ai_ds_api($pdo, $a, 'POST', $u, false, $names, $p, [], $store)];
    } catch (AiPjError $e) { return [$e->getCode(), $e->getMessage()]; }
}
$n = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
$sha = fn($i) => hash('sha256', "img$i");
// faz de servidor: põe as entradas em pastas, corre o plugin verdadeiro com o modelo simulado e devolve a saída ao MinIO
$server = function (string $u) use (&$S3, &$STATUS) {
    $t = sys_get_temp_dir() . "/pk-gi-$u";
    foreach (['man/files', 'req', 'out'] as $d) mkdir("$t/$d", 0700, true);
    foreach (explode("\n", trim($S3["ai-datasets/genimg/$u/images.jsonl"])) as $l) { $s = json_decode($l, true)['sha256']; file_put_contents("$t/man/files/$s", json_encode(['w' => 640, 'h' => 480, 'v' => substr($s, 0, 6)])); }
    foreach (['spec.json', 'items.jsonl'] as $f) file_put_contents("$t/req/$f", $S3["ai-derived/genimg/$u/request/$f"]);
    $py = 'import sys,types;sys.path.insert(0,sys.argv[2]);import genimg_core as c,genimg_batch as b;t=sys.argv[1];b.batch({"shard_rows":2},types.SimpleNamespace(data_dir=t,inputs=[{"path":t+"/man"},{"path":t+"/req"}],outputs=[{"path":t+"/out"}],stopping=False,progress=lambda *a:None),engine=c.Engine(c.FakeBackend({},"","cpu"),{}))';
    exec('python3 -B -I -c ' . escapeshellarg($py) . ' ' . escapeshellarg($t) . ' ' . escapeshellarg(realpath(__DIR__ . '/../../assets/aiimage/packages/pkgenimg')) . ' 2>&1', $o, $rc);
    if ($rc) echo implode("\n", $o), "\n";
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$t/out", FilesystemIterator::SKIP_DOTS)) as $f) $S3["ai-derived/genimg/$u/out/" . substr($f->getPathname(), strlen("$t/out/"))] = file_get_contents($f->getPathname());
    exec('rm -rf ' . escapeshellarg($t));
    $STATUS[$u] = $rc ? 'failed' : 'completed';
};

// ── manifestos: passam no validador do PK, com subpastas ──
$mans = [];
foreach (['flux2-klein-4b', 'qwen-image-edit-2511'] as $f) {
    $m = json_decode(file_get_contents(__DIR__ . "/../../assets/aiimage/packages/pkgenimg/models/$f.json"), true);
    foreach ($m['weights'] as &$w) $w = ['sha256' => str_repeat('a', 64), 'size' => 10] + $w;
    unset($w);
    [$mm, $e] = ai_mr_norm_manifest($m);
    ok(!$e && $mm && in_array('transformer/config.json', array_column($mm['weights'], 'name'), true), "$f: manifesto válido no PK" . ($e ? ': ' . implode('; ', $e) : ''));
    $mans[$f] = $mm;
}
// ── dados: 10 imagens; 1–6 treino, 7 validação, 8 teste, 9–10 sem split ──
$P1 = call(OWNER, 'project_save', ['name' => 'Vinhas'])[1]['id'];
foreach ([[RES, 'researcher'], [ANN, 'annotator'], [VIEW, 'viewer']] as [$u, $role]) call(OWNER, 'project_member', ['id' => $P1, 'user_id' => $u, 'role' => $role]);
foreach (range(1, 10) as $i) { $k = ai_st_cas_key($sha($i)); $pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-raw', ?, ?, ?, 1000, ?)")->execute([$k, hash('sha256', $k), $sha($i), sprintf('voo/%02d.jpg', $i)]); }
$C = call(RES, 'collection_save', ['project_id' => $P1, 'name' => 'Voo', 'modality' => 'rgb'])[1]['id'];
call(RES, 'collection_import', ['id' => $C, 'mode' => 'store', 'prefix' => 'voo/', 'defaults' => ['site' => 'quinta-a']]);
$DS = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Folhas', 'ontology' => ['classes' => [['id' => 0, 'name' => 'folha']]]])[1]['id'];
$V = $n("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$DS");
call(RES, 'ds_members_add', ['version_id' => $V, 'filter' => ['collection_id' => $C]]);
$item = fn($s) => $n("SELECT id FROM aiimg_items WHERE sha256='$s'");
$split = fn($s, $v = null) => (string)$pdo->query("SELECT m.split FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE i.sha256='$s' AND m.version_id=" . ($v ?? $V))->fetchColumn();
$set = fn(array $shas, string $to) => call(RES, 'ds_split_set', ['version_id' => $V, 'to' => $to, 'filter' => ['item_ids' => array_map($item, $shas)]]);
$set(array_map($sha, range(1, 6)), 'train'); $set([$sha(7)], 'val'); $set([$sha(8)], 'test');
ok($split($sha(1)) === 'train' && $split($sha(7)) === 'val' && $split($sha(9)) === 'none', 'dados de partida');

$F = ['model_id' => 'flux2-klein-4b', 'model_version' => '1.0'];
$run = fn(int $u, array $x = []) => call($u, 'gi_run', $x + $F + ['version_id' => $V, 'prompt' => 'make it rain', 'sample' => 2]);
ok(call(RES, 'gi_models', ['version_id' => $V])[1]['models'] === [] && $run(RES)[0] === 404, 'sem modelo registado');
foreach ($mans as $id => $m) $pdo->prepare("INSERT INTO aiimg_mr_versions (model_id, version, status, manifest, created_at) VALUES (?,'1.0',?,?,'x')")->execute([$id, $id[0] === 'f' ? 'approved' : 'draft', json_encode($m)]);
$other = $mans['flux2-klein-4b']; $other['entry']['package'] = 'pkdino'; $other['id'] = 'outro';
$pdo->prepare("INSERT INTO aiimg_mr_versions (model_id, version, status, manifest, created_at) VALUES ('outro','1.0','approved',?,'x')")->execute([json_encode($other)]);
[$h, $r] = $run(RES);
ok($h === 409 && str_contains($r, 'instalado'), 'aprovado mas não instalado: diz para activar');
$pdo->prepare("INSERT INTO aiimg_servers VALUES (1,'gpu',?,'h',?,0,?)")->execute([RES, date('Y-m-d H:i:s'), json_encode(['models' => ['items' => [['name' => 'flux2-klein-4b', 'version' => '1.0']]]])]);
[$h, $o] = call(RES, 'gi_models', ['version_id' => $V]);
ok($h === 200 && count($o['models']) === 1 && $o['models'][0]['servers'][0]['can_pick'] && $o['sources'] === 8 && $o['can_run'] && $o['can_accept'] && $o['blocked'] === null, 'modelo, servidor e só as 8 imagens de treino ou sem split');
ok(call(OUT, 'gi_models', ['version_id' => $V])[0] === 404 && call(VIEW, 'gi_models', ['version_id' => $V])[1]['can_run'] === false, 'quem está de fora não vê; o leitor vê mas não gera');

// ── recusas ──
ok($run(VIEW)[0] === 403 && $run(ANN)[0] === 403 && $run(OUT)[0] === 404, 'gerar exige a permissão de executar, no backend');
foreach ([[['prompt' => ' a '], 422, 'instrução vazia'], [['variants' => 5], 422, 'variantes a mais'], [['max_mp' => 9], 422, 'tamanho a mais'], [['sample' => 0], 422, 'sem imagens'], [['model_id' => 'outro'], 422, 'modelo de outro pacote'], [['model_id' => 'qwen-image-edit-2511'], 409, 'modelo por aprovar'],
    [['shas' => [$sha(7)]], 422, 'imagem de validação'], [['shas' => [$sha(1), $sha(8)]], 422, 'imagem de teste no meio das outras'], [['shas' => ['x']], 422, 'lista inválida'], [['server_id' => 9], 409, 'servidor sem o modelo'], [['sample' => 5, 'variants' => 2], 409, 'mais de 8 imagens sem confirmar']] as [$x, $code, $t])
    ok(($r = $run(RES, $x))[0] === $code, "recusado: $t" . ($r[0] === $code ? '' : ' → ' . json_encode($r)));
ok(!$JOBS && !$n('SELECT COUNT(*) FROM aiimg_gi_runs') && !array_filter(array_keys($S3), fn($k) => str_contains($k, 'genimg')), 'as recusas não deixam tarefas nem ficheiros');

// ── pedido, servidor, resultado ──
[$h, $r] = $run(RES, ['sample' => 8, 'variants' => 2, 'seed' => 11, 'confirm' => true, 'low_vram' => true]);
$U = $r['uuid'] ?? ''; $J = $JOBS[$U] ?? [];
ok($h === 200 && $r['images'] === 16 && $J['type'] === 'pkgenimg.batch' && $J['requirements']['models'] === ['flux2-klein-4b:1.0'] && $J['requirements']['vram_mb'] === 14336 && $J['server_id'] === null, 'tarefa criada com o modelo e a VRAM como requisito');
$spec = json_decode($S3["ai-derived/genimg/$U/request/spec.json"], true);
$asked = array_map(fn($l) => json_decode($l, true)['sha256'], explode("\n", trim($S3["ai-derived/genimg/$U/request/items.jsonl"])));
ok($spec['prompt'] === 'make it rain' && $spec['config'] === ['backend' => 'diffusers', 'max_mp' => 1, 'offload' => true] && !array_intersect($asked, [$sha(7), $sha(8)]) && count($asked) === 8, 'o pedido só leva imagens de treino ou sem split');
ok(call(RES, 'gi_results', ['uuid' => $U])[1]['run']['status'] === 'queued', 'à espera do servidor');
$server($U);
$down = true;
ok(call(RES, 'gi_results', ['uuid' => $U])[1]['run']['status'] === 'queued', 'MinIO em baixo ao ler o resultado: tenta mais tarde, não dá por falhado');
$down = false;
// um servidor comprometido acrescenta linhas: original que não foi pedido, SHA inválido, tamanhos absurdos
$S3["ai-derived/genimg/$U/out/results-00000.jsonl"] .= json_encode(['sha256' => $sha('x'), 'src' => $sha(8), 'seed' => 1, 'width' => 9, 'height' => 9, 'size' => 9]) . "\n" . json_encode(['sha256' => '../x', 'src' => $sha(1), 'seed' => 1, 'width' => 9, 'height' => 9, 'size' => 9]) . "\n"
    . json_encode(['sha256' => $sha('y'), 'src' => $sha(1), 'seed' => 1, 'width' => -9, 'height' => 9, 'size' => 9]) . "\n";
[$h, $r] = call(RES, 'gi_results', ['uuid' => $U]);
ok($r['run']['status'] === 'ready' && $r['run']['images'] === 16 && count($r['items']) === 16 && !array_diff(array_column($r['items'], 'src'), $asked), 'só entram os resultados válidos dos originais pedidos');
call(RES, 'gi_results', ['uuid' => $U]); call(RES, 'gi_runs', ['version_id' => $V]);
ok($n('SELECT COUNT(*) FROM aiimg_gi_images') === 16 && call(OUT, 'gi_results', ['uuid' => $U])[0] === 404, 'ler outra vez não duplica; quem está de fora não vê');
ok($n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$V") === 10, 'gerar não altera o dataset');
$im = []; foreach ($r['items'] as $x) $im[$x['src']][] = $x['sha256'];
$file = function ($u, $g) use ($pdo) { try { return ai_gi_file($pdo, $g, $u, false); } catch (AiPjError $e) { return $e->getCode(); } };
ok($file(VIEW, ['uuid' => $U, 'sha' => $im[$sha(1)][0], 'v' => 'full'])['key'] === "genimg/$U/out/images/{$im[$sha(1)][0]}.jpg" && isset($S3["ai-derived/genimg/$U/out/before/{$sha(1)}.jpg"])
   && $file(OUT, ['uuid' => $U, 'sha' => $im[$sha(1)][0]]) === 404 && $file(RES, ['uuid' => $U, 'sha' => $sha(8), 'v' => 'before']) === 404 && $file(RES, ['uuid' => $U, 'sha' => '../../x']) === 422, 'imagens só para quem vê o dataset, e só as deste pedido');

// ── aceitar ──
$acc = fn(int $u, array $s) => call($u, 'gi_accept', ['uuid' => $U, 'shas' => $s]);
ok($acc(VIEW, $im[$sha(1)])[0] === 403 && $acc(ANN, $im[$sha(1)])[0] === 403 && $acc(RES, [$sha(1)])[0] === 404 && $acc(RES, [])[0] === 422, 'aceitar exige permissão e imagens deste pedido');
[$h, $r] = $acc(RES, array_merge($im[$sha(1)], $im[$sha(2)], [$im[$sha(9)][0]]));
ok($h === 200 && $r['added'] === 5 && $split($im[$sha(1)][0]) === 'train' && $split($im[$sha(9)][0]) === 'none', 'no treino; a de um original sem split fica também sem split' . ($h === 200 ? '' : ': ' . json_encode($r)));
$it = $pdo->query("SELECT i.*, c.name AS coll FROM aiimg_items i JOIN aiimg_collections c ON c.id=i.collection_id WHERE i.sha256='{$im[$sha(1)][0]}'")->fetch();
$me = json_decode($it['meta_json'], true);
ok($it['coll'] === 'Sintéticas — Folhas' && $it['site'] === 'quinta-a' && $me['synthetic'] === true && $me['parent'] === $sha(1) && $me['model'] === 'flux2-klein-4b 1.0' && $me['prompt'] === 'make it rain' && $me['run'] === $U, 'colecção própria, grupo do original e proveniência completa');
ok(isset($S3['ai-raw/' . ai_st_cas_key($im[$sha(1)][0])]) && !$n('SELECT COUNT(*) FROM aiimg_annotations'), 'guardada como original novo; nenhuma anotação copiada');
[$h, $r] = $acc(RES, $im[$sha(1)]);
ok($h === 200 && $r['added'] === 0 && $n("SELECT COUNT(*) FROM aiimg_collections WHERE name LIKE 'Sint%'") === 1, 'aceitar outra vez não repete');
ok(call(RES, 'gi_models', ['version_id' => $V])[1]['sources'] === 8 && $run(RES, ['shas' => [$im[$sha(1)][0]]])[0] === 422, 'uma sintética não serve de partida para outra');

// ── nunca em validação/teste, por nenhum caminho ──
$s1 = $im[$sha(1)][0]; $s2 = $im[$sha(2)][0];
foreach (['val', 'test'] as $to) { [$h, $r] = $set([$s1, $s2], $to); ok($h === 200 && $r['synthetic'] === 2 && $split($s1) === 'train' && $split($s2) === 'train', "pôr à mão em «{$to}»: volta ao treino"); }
call(RES, 'ds_members_remove', ['version_id' => $V, 'filter' => ['item_ids' => [$item($s1)]]]);
call(RES, 'ds_members_add', ['version_id' => $V, 'split' => 'test', 'filter' => ['collection_id' => $it['collection_id']]]);
ok($split($s1) === 'train' && !$n("SELECT COUNT(*) FROM aiimg_ds_members m JOIN aiimg_gi_images g JOIN aiimg_items i ON i.id=m.item_id AND i.sha256=g.sha256 WHERE m.split IN ('val','test')"), 'acrescentar a colecção directamente ao teste também não resulta');
$bad = 0; $total = 0;
foreach (range(1, 25) as $seed) {
    [$h, $r] = call(RES, 'ds_split_auto', ['version_id' => $V, 'ratios' => ['train' => 40, 'val' => 30, 'test' => 30], 'seed' => "s$seed"]);
    foreach (ai_gi_members($pdo, $V) as $m) { $total++; if (in_array($m['split'], ['val', 'test'], true) || ($m['split'] === 'train') !== ($m['src'] === 'train')) $bad++; }
}
ok($h === 200 && $total === 125 && $bad === 0 && $r['assigned'] === 10, 'divisão automática (25 sementes): cada sintética só fica em treino se o original também lá está, e não conta para as proporções');

// ── publicar ──
$set(array_map($sha, [1, 3, 4, 5, 6, 9, 10]), 'train'); $set([$sha(2), $sha(7)], 'val'); $set([$sha(8)], 'test');
[$h, $r] = call(OWNER, 'ds_publish', ['version_id' => $V, 'accept_leakage' => true]);
ok($h === 409 && str_contains($r, 'sintética') && $split($s2) === 'none' && call(RES, 'gi_models', ['version_id' => $V])[1]['conflicts'] === 2, 'original passou a validação: não se publica, nem aceitando fugas');
$pdo->exec("UPDATE aiimg_ds_members SET split='val' WHERE version_id=$V AND item_id=" . $item($s1));
ok(call(OWNER, 'ds_publish', ['version_id' => $V, 'accept_leakage' => true])[0] === 409, 'mesmo escrito directamente na base de dados, não se publica');
$set([$sha(1)], 'train');
ok($split($s1) === 'train' && call(VIEW, 'gi_fix', ['version_id' => $V])[0] === 403 && call(RES, 'gi_fix', ['version_id' => $V])[1]['removed'] === 2 && $n("SELECT COUNT(*) FROM aiimg_ds_members WHERE version_id=$V") === 13, 'retirar as que estão em conflito: só essas');
[$h, $r] = $acc(RES, $im[$sha(2)]);
ok($h === 409, 'e já não se podem aceitar outra vez');
$x = $acc(RES, array_merge($im[$sha(2)], $im[$sha(3)]))[1];
ok($x['skipped'] === 2 && $x['added'] === 2, 'numa escolha misturada entram só as permitidas, e diz quantas ficaram de fora');
[$h, $r] = call(OWNER, 'ds_publish', ['version_id' => $V, 'accept_leakage' => true]);
ok($h === 200, 'publicada com sintéticas só no treino' . ($h === 200 ? '' : ': ' . json_encode($r)));
$V2 = $r['draft_id'] ?? 0;
ok($V2 && $split($s1, $V2) === 'train' && call(RES, 'gi_fix', ['version_id' => $V])[0] === 409, 'a versão publicada não muda');
[$h, $r] = $acc(RES, [$im[$sha(4)][0]]);
ok($h === 200 && $r['version_id'] === $V2 && $split($im[$sha(4)][0], $V2) === 'train' && $split($im[$sha(4)][0]) === '', 'aceitar depois de publicar: entra na versão em trabalho');
call(RES, 'ds_split_set', ['version_id' => $V2, 'to' => 'train', 'filter' => ['item_ids' => [$item($sha(8))]]]);
ok(call(RES, 'gi_run', $F + ['version_id' => $V2, 'prompt' => 'make it rain', 'shas' => [$sha(8)]])[0] === 422, 'uma imagem que já foi de teste noutra versão também não serve de partida');

// ── cancelar e falhar ──
$u2 = $run(RES)[1]['uuid'];
ok(call(OWNER, 'gi_cancel', ['uuid' => $u2])[0] === 403 && call(RES, 'gi_cancel', ['uuid' => $u2])[0] === 200 && call(RES, 'gi_results', ['uuid' => $u2])[1]['run']['status'] === 'cancelled', 'cancelar: só quem pediu');
$u3 = $run(RES)[1]['uuid']; $STATUS[$u3] = 'failed';
$r = call(RES, 'gi_results', ['uuid' => $u3])[1]['run'];
ok($r['status'] === 'failed' && $r['error'] === 'CUDA out of memory', 'uma falha mostra o motivo do servidor');

// ── envio de pesos em subpastas ──
$suDeps = ['head' => fn() => ['size' => -1, 'sha256' => null]];
$ver = function (string $name) use ($pdo, $names, $suDeps) { try { return ai_su_api($pdo, 'ms_version', 'POST', 1, true, $names, ['model_id' => 'novo', 'weights' => [['name' => $name, 'sha256' => str_repeat('a', 64), 'size' => 5]]], $suDeps)['version']; } catch (AiPjError $e) { return $e->getCode(); } };
ok($ver('transformer/config.json') === '1.0' && $ver('../x') === 422 && $ver('a/../x') === 422 && $ver('/x') === 422 && $ver('a/b/c/d/e') === 422, 'nomes com subpastas aceites; nada sai da pasta do modelo');
echo "\n" . ($fails ? "FALHAS: $fails" : 'Tudo ok') . "\n";
exit($fails ? 1 : 0);
