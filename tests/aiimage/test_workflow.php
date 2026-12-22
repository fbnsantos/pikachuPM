<?php
// Testes do fluxo colaborativo de anotação e revisão (api/aiimage_workflow.php) sobre SQLite em memória: php tests/aiimage/test_workflow.php
// Regras: as tarefas distribuem imagens; os estados por anotar/em curso/propostas são calculados das anotações; em revisão/aprovada/devolvida são
// decisões de pessoas; aprovar nunca valida propostas automáticas em silêncio; quem só anota nunca valida; dupla verificação; nada se apaga;
// a publicação verifica a prontidão e os indicadores vêm do registo de eventos.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_media.php';
require __DIR__ . '/../../api/aiimage_explorer.php';
require __DIR__ . '/../../api/aiimage_studio.php';
require __DIR__ . '/../../api/aiimage_workflow.php';

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach (['ai_pj_schema', 'ai_ds_schema', 'ai_an_schema', 'ai_io_schema', 'ai_on_schema', 'ai_md_schema', 'ai_ex_schema', 'ai_as_schema', 'ai_wf_schema'] as $fn) $fn($pdo);
$pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT, name TEXT)");
$names = [1 => 'alice', 2 => 'bruno', 3 => 'carla', 4 => 'dani', 5 => 'eva', 6 => 'filipe', 7 => 'gil'];
const ADMIN = 1, OWNER = 2, MGR = 3, RES = 4, ANN = 5, VIEW = 6, OUT = 7;
$S3 = [];
$store = [
    'put' => function ($b, $k, $body, $sha, $ctype = '') use (&$S3) {
        if (hash('sha256', $body) !== $sha) return 'checksum';
        if (isset($S3["$b/$k"])) return hash('sha256', $S3["$b/$k"]) === $sha ? null : 'exists';
        $S3["$b/$k"] = $body;
        return null;
    },
    // por referência (uma arrow function copiaria o $S3 vazio do momento em que foi criada)
    'head' => function ($b, $k) use (&$S3) { return isset($S3["$b/$k"]) ? ['sha256' => hash('sha256', $S3["$b/$k"]), 'size' => strlen($S3["$b/$k"])] : ['sha256' => null, 'size' => -1]; },
    'get' => function ($b, $k) use (&$S3) { return $S3["$b/$k"] ?? null; },
];
$jobs = $jobStatus = [];
$deps = ['store' => $store, 'job' => function (array $spec) use (&$jobs, &$jobStatus) { $jobs[] = $spec; $jobStatus[$spec['uuid']] = 'queued'; return ['ok' => true, 'uuid' => $spec['uuid']]; },
         'job_status' => function ($u) use (&$jobStatus) { return $jobStatus[$u] ?? null; },
         'lines' => function ($b, $k, callable $fn) use (&$S3) {
             if (!isset($S3["$b/$k"])) return false;
             foreach (explode("\n", $S3["$b/$k"]) as $l) if (trim($l) !== '' && is_array($d = json_decode($l, true))) $fn($d);
             return true;
         }];
function call(int $uid, string $action, array $in = [], array $get = []): array {
    global $pdo, $names, $store, $deps;
    try {
        if (in_array($action, AI_WF_ACTIONS, true)) $r = ai_wf_api($pdo, $action, in_array($action, AI_WF_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $deps + ['store' => $store]);
        elseif (in_array($action, AI_AS_ACTIONS, true)) $r = ai_as_api($pdo, $action, in_array($action, AI_AS_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $deps);
        elseif (in_array($action, AI_EX_ACTIONS, true)) $r = ai_ex_api($pdo, $action, in_array($action, AI_EX_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $deps);
        elseif (in_array($action, AI_PJ_ACTIONS, true)) $r = ai_pj_api($pdo, $action, in_array($action, AI_PJ_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get);
        elseif (in_array($action, AI_DS_ACTIONS, true)) $r = ai_ds_api($pdo, $action, in_array($action, AI_DS_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $store);
        elseif (in_array($action, AI_AN_ACTIONS, true)) $r = ai_an_api($pdo, $action, in_array($action, AI_AN_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get, $store);
        elseif (in_array($action, AI_MD_ACTIONS, true)) $r = ai_md_api($pdo, $action, in_array($action, AI_MD_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $in, $get, $deps);
        else $r = ai_on_api($pdo, $action, in_array($action, AI_ON_GET, true) ? 'GET' : 'POST', $uid, $uid === ADMIN, $names, $in, $get);
        return [200, $r];
    } catch (AiAnInvalid $e) { return [$e->getCode(), $e->errors]; }
    catch (AiPjError $e) { return [$e->getCode(), $e->getMessage()]; }
}
$n = fn($sql) => (int)$pdo->query($sql)->fetchColumn();
$q = fn(int $uid, array $scope, array $f = [], array $more = []) => call($uid, 'ex_query', [], $scope + ['f' => json_encode((object)$f)] + $more);
$shasOf = fn(array $r) => array_column($r['items'] ?? [], 'sha256');

// ── dados: 10 imagens num dataset de 2 classes; anotadora (ANN), investigador (RES), gestor (MGR), leitor (VIEW) ──
$P1 = call(OWNER, 'project_save', ['name' => 'Vinhas'])[1]['id'];
call(OUT, 'project_save', ['name' => 'Outro']);
foreach ([[MGR, 'manager'], [RES, 'researcher'], [ANN, 'annotator'], [VIEW, 'viewer']] as [$u, $role]) call(OWNER, 'project_member', ['id' => $P1, 'user_id' => $u, 'role' => $role]);
$sha = fn($i) => hash('sha256', "img$i");
$raw = $pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-raw', ?, ?, ?, ?, ?)");
foreach (range(1, 10) as $i) { $k = ai_st_cas_key($sha($i)); $raw->execute([$k, hash('sha256', $k), $sha($i), 1000 + $i, sprintf('voo/%02d.jpg', $i)]); }
$C = call(RES, 'collection_save', ['project_id' => $P1, 'name' => 'Voo', 'modality' => 'rgb'])[1]['id'];
call(RES, 'collection_import', ['id' => $C, 'mode' => 'store', 'prefix' => 'voo/']);
$item = fn($i) => $n("SELECT id FROM aiimg_items WHERE sha256='" . $sha($i) . "'");
$D = call(RES, 'dataset_save', ['project_id' => $P1, 'name' => 'Folhas', 'ontology' => ['classes' => [['id' => 0, 'name' => 'folha'], ['id' => 1, 'name' => 'mancha']]]])[1]['id'];
$V = $n("SELECT id FROM aiimg_ds_versions WHERE dataset_id=$D");
call(RES, 'ds_members_add', ['version_id' => $V, 'split' => 'train', 'filter' => ['collection_id' => $C, 'item_ids' => array_map($item, range(1, 10))]]);
$doc = fn(string $img, array $anns) => ['format' => AI_AN_FORMAT, 'schema_version' => '1.0', 'image' => ['sha256' => $img, 'width' => 200, 'height' => 150], 'annotations' => $anns];
$bb = fn(string $id, string $img, int $cid, array $b, string $origin = 'human', float $conf = 0.8) => ['id' => $id, 'image' => $img, 'type' => 'bbox', 'class' => ['id' => $cid], 'origin' => $origin,
    'bbox' => ['x' => $b[0], 'y' => $b[1], 'w' => $b[2], 'h' => $b[3]]] + ($origin === 'model' ? ['model' => ['name' => 'yolo', 'version' => '8'], 'confidence' => $conf] : []);
$put = fn(int $u, int $i, array $anns) => call($u, 'an_put', ['dataset_id' => $D, 'document' => $doc($sha($i), $anns)]);
$VQ = ['version_id' => $V];
$state = fn(int $tid, int $i) => $pdo->query("SELECT state FROM aiimg_wf_items WHERE task_id=$tid AND sha256='" . $sha($i) . "'")->fetchColumn();

// ── criar tarefa e distribuir ──
[$c] = call(ANN, 'wf_task_create', $VQ + ['name' => 'x', 'shas' => [$sha(1)]]);
ok($c === 403, 'quem só anota não cria tarefas (403 no servidor)');
[$c] = call(OUT, 'wf_task_create', $VQ + ['name' => 'x', 'shas' => [$sha(1)]]);
ok($c === 404, 'quem não pertence ao projecto recebe 404');
[$c] = call(RES, 'wf_task_create', $VQ + ['name' => '', 'shas' => [$sha(1)]]);
ok($c === 422, 'a tarefa precisa de nome');
[$c] = call(RES, 'wf_task_create', $VQ + ['name' => 'x', 'shas' => [$sha(1)], 'assignees' => [VIEW]]);
ok($c === 422, 'não se atribui a quem não pode anotar (leitor)');
[$c, $r] = call(RES, 'wf_task_create', $VQ + ['name' => 'Voo norte', 'shas' => array_map($sha, range(1, 6)), 'assignees' => [ANN, RES], 'priority' => 2, 'due_date' => '2099-01-01', 'reviewer_id' => MGR]);
ok($c === 200 && $r['task']['total'] === 6 && $r['task']['counts']['unlabelled'] === 6 && $r['task']['priority'] === 2, 'tarefa criada com 6 imagens por anotar ' . ($c === 200 ? '' : json_encode($r)));
$T = $r['task']['id'];
ok($n("SELECT COUNT(*) FROM aiimg_wf_items WHERE task_id=$T AND assignee_id=" . ANN) === 3 && $n("SELECT COUNT(*) FROM aiimg_wf_items WHERE task_id=$T AND assignee_id=" . RES) === 3, 'as imagens repartem-se igualmente pelos anotadores');
[$c] = call(RES, 'wf_task_create', $VQ + ['name' => 'Repetida', 'shas' => [$sha(1), $sha(2)]]);
ok($c === 409, 'uma imagem só está numa tarefa aberta de cada dataset');
[$c, $r] = call(RES, 'wf_task_create', $VQ + ['name' => 'Resto', 'shas' => array_map($sha, range(5, 8))]);
ok($c === 200 && $r['task']['total'] === 2 && $r['skipped'] === 2, 'imagens já em tarefa abertas ficam de fora (2 acrescentadas, 2 saltadas)');
$T2 = $r['task']['id'];

// ── estados automáticos ──
$mine = $pdo->query("SELECT sha256 FROM aiimg_wf_items WHERE task_id=$T AND assignee_id=" . ANN . " ORDER BY pos")->fetchAll(PDO::FETCH_COLUMN);
$iOf = fn(string $s) => (int)array_search($s, array_map($sha, range(1, 10)), true) + 1;
$I = array_map($iOf, $mine);   // imagens da ANN na tarefa
[$c, $r] = call(ANN, 'as_image', [], $VQ + ['sha256' => $sha($I[0])]);
ok($c === 200 && $r['workflow']['task']['id'] === $T && $r['workflow']['state'] === 'unlabelled' && $r['workflow']['assignee']['id'] === ANN, 'o Annotation Studio devolve o estado da imagem na tarefa');
$sv = call(ANN, 'as_save', $VQ + ['sha256' => $sha($I[0]), 'base' => $r['state'], 'width' => 200, 'height' => 150, 'upsert' => [['id' => 'a1', 'type' => 'bbox', 'class' => ['id' => 0], 'bbox' => ['x' => 10, 'y' => 10, 'w' => 50, 'h' => 40]]]]);
ok($sv[0] === 200 && $state($T, $I[0]) === 'in_progress' && $sv[1]['workflow']['state'] === 'in_progress', 'gravar uma anotação passa a imagem a «em curso»');
[$c, $r] = call(ANN, 'wf_submit', ['task_id' => $T, 'shas' => [$sha($I[1])]]);
ok($c === 200 && $r['submitted'] === 0 && count($r['blocked']) === 1, 'não se submete uma imagem sem anotações nem verificação');
[$c, $r] = call(ANN, 'wf_submit', ['task_id' => $T, 'shas' => [$sha($I[0])]]);
ok($c === 200 && $r['submitted'] === 1 && $state($T, $I[0]) === 'review', 'submeter: a imagem vai para revisão');
$other = array_values(array_diff(array_map($iOf, $pdo->query("SELECT sha256 FROM aiimg_wf_items WHERE task_id=$T AND assignee_id=" . RES)->fetchAll(PDO::FETCH_COLUMN)), []))[0];
[$c, $r] = call(ANN, 'wf_submit', ['task_id' => $T, 'shas' => [$sha($other)]]);
ok($r['submitted'] === 0 && str_contains($r['blocked'][0]['reason'], 'atribu'), 'o anotador não submete imagens atribuídas a outra pessoa');

// ── propostas automáticas: nunca se aceitam sem decisão ──
$P3 = $I[2];
ok($put(RES, $P3, [$bb('h1', $sha($P3), 0, [10, 10, 40, 40])])[0] === 200 && $put(RES, $P3, [$bb('h1', $sha($P3), 0, [10, 10, 40, 40]), $bb('m1', $sha($P3), 0, [12, 12, 40, 40], 'model', 0.9), $bb('m2', $sha($P3), 1, [120, 80, 20, 20], 'model', 0.3)])[0] === 200,
   'uma humana e duas propostas de modelo na mesma imagem');
call(ANN, 'as_image', [], $VQ + ['sha256' => $sha($P3)]);
$pdo->exec("UPDATE aiimg_wf_items SET state='review' WHERE task_id=$T AND sha256='" . $sha($P3) . "'");
[$c, $r] = call(RES, 'wf_compare', [], $VQ + ['sha256' => $sha($P3)]);
ok($c === 200 && count($r['pairs']) === 1 && $r['pairs'][0]['same_class'] === true && count($r['only_auto']) === 1 && $r['summary']['agree'] === 1, 'comparar: a proposta m1 coincide com a humana h1 (IoU), m2 só automática');
[$c, $r] = call(MGR, 'wf_decide', ['task_id' => $T, 'shas' => [$sha($P3)], 'decision' => 'approve']);
ok($r['decided'] === 0 && str_contains($r['blocked'][0]['reason'], 'proposta'), 'aprovar uma imagem com propostas por decidir é bloqueado (nada é aceite em silêncio)');
[$c, $r] = call(ANN, 'wf_proposals', $VQ + ['decision' => 'accept', 'items' => [['sha256' => $sha($P3), 'id' => 'm1', 'revision' => 1]]]);
ok($c === 200 && $r['decided'] === 1 && $r['mode'] === 'annotate', 'quem só anota adopta a proposta como anotação sua (não valida)');
ok($n("SELECT COUNT(*) FROM aiimg_annotations WHERE uid='m1' AND is_current=1 AND status='validated'") === 0, 'a adopção não valida nada');
[$c, $r] = call(MGR, 'wf_proposals', $VQ + ['decision' => 'reject', 'items' => [['sha256' => $sha($P3), 'id' => 'm2', 'revision' => 1]]]);
ok($c === 200 && $r['decided'] === 1 && $n("SELECT COUNT(*) FROM aiimg_annotations WHERE uid='m2' AND is_current=1 AND status='rejected'") === 1 && $n("SELECT COUNT(*) FROM aiimg_annotations WHERE uid='m2'") === 2, 'o revisor rejeita a proposta: nova revisão «rejected», nada apagado');
[$c] = call(MGR, 'wf_proposals', $VQ + ['decision' => 'reject', 'items' => [['sha256' => $sha($P3), 'id' => 'm2', 'revision' => 1]]]);
ok($c === 409, 'decidir duas vezes a mesma proposta → 409');
[$c] = call(VIEW, 'wf_proposals', $VQ + ['decision' => 'accept', 'shas' => [$sha($P3)]]);
ok($c === 403, 'o leitor não decide propostas');

// ── revisão: aprovar/devolver ──
[$c] = call(ANN, 'wf_decide', ['task_id' => $T, 'shas' => [$sha($I[0])], 'decision' => 'approve']);
ok($c === 403, 'quem só anota não aprova (403)');
[$c] = call(MGR, 'wf_decide', ['task_id' => $T, 'shas' => [$sha($I[0])], 'decision' => 'reject']);
ok($c === 422, 'devolver exige uma nota');
[$c, $r] = call(MGR, 'wf_decide', ['task_id' => $T, 'shas' => [$sha($I[0])], 'decision' => 'reject', 'note' => 'falta uma folha']);
ok($c === 200 && $r['decided'] === 1 && $state($T, $I[0]) === 'rejected', 'devolvida com nota');
ok($n("SELECT COUNT(*) FROM aiimg_wf_comments WHERE sha256='" . $sha($I[0]) . "' AND body LIKE '%falta uma folha%'") === 1, 'a nota fica como comentário da imagem');
[$c, $r] = call(ANN, 'as_image', [], $VQ + ['sha256' => $sha($I[0])]);
$sv = call(ANN, 'as_save', $VQ + ['sha256' => $sha($I[0]), 'base' => $r['state'], 'width' => 200, 'height' => 150, 'upsert' => [['id' => 'a2', 'type' => 'bbox', 'class' => ['id' => 1], 'bbox' => ['x' => 90, 'y' => 90, 'w' => 20, 'h' => 20]]]]);
ok($sv[0] === 200 && $state($T, $I[0]) === 'in_progress', 'corrigir uma imagem devolvida volta a «em curso»');
ok(call(ANN, 'wf_submit', ['task_id' => $T, 'shas' => [$sha($I[0])]])[1]['submitted'] === 1, 'e pode ser submetida de novo');
[$c, $r] = call(MGR, 'wf_decide', ['task_id' => $T, 'shas' => [$sha($I[0])], 'decision' => 'approve']);
ok($c === 200 && $r['decided'] === 1 && $state($T, $I[0]) === 'approved', 'aprovada');
ok($n("SELECT COUNT(*) FROM aiimg_annotations WHERE image_sha256='" . $sha($I[0]) . "' AND is_current=1 AND origin='human' AND status='validated'") === 2, 'aprovar valida as anotações humanas da imagem (quem validou fica registado)');
$v = $pdo->query("SELECT data_json FROM aiimg_annotations WHERE uid='a1' AND is_current=1")->fetchColumn();
ok(json_decode($v, true)['review']['by']['id'] === MGR, 'a revisão regista o validador');
$sv = call(ANN, 'as_save', $VQ + ['sha256' => $sha($I[0]), 'base' => call(ANN, 'as_image', [], $VQ + ['sha256' => $sha($I[0])])[1]['state'], 'width' => 200, 'height' => 150, 'upsert' => [['id' => 'a3', 'type' => 'bbox', 'class' => ['id' => 1], 'bbox' => ['x' => 5, 'y' => 5, 'w' => 9, 'h' => 9]]]]);
ok($sv[0] === 200 && $state($T, $I[0]) === 'in_progress', 'alterar uma imagem aprovada reabre-a (a aprovação deixa de valer)');

// ── dupla verificação ──
[$c, $r] = call(RES, 'wf_task_update', ['task_id' => $T, 'four_eyes' => true]);
ok($c === 200 && $r['task']['four_eyes'] === true, 'dupla verificação activada');
$mineR = $iOf($pdo->query("SELECT sha256 FROM aiimg_wf_items WHERE task_id=$T AND assignee_id=" . RES . " LIMIT 1")->fetchColumn());
$pdo->exec("UPDATE aiimg_wf_items SET state='review' WHERE task_id=$T AND sha256='" . $sha($mineR) . "'");
[$c, $r] = call(RES, 'wf_decide', ['task_id' => $T, 'shas' => [$sha($mineR)], 'decision' => 'reject', 'note' => 'x']);
ok($r['decided'] === 0 && str_contains($r['blocked'][0]['reason'], 'dupla'), 'dupla verificação: ninguém decide sobre as suas próprias imagens');
[$c, $r] = call(MGR, 'wf_decide', ['task_id' => $T, 'shas' => [$sha($mineR)], 'decision' => 'reject', 'note' => 'ok']);
ok($r['decided'] === 1, 'outra pessoa pode decidir');

// ── atribuir, prioridade, comentários ──
[$c, $r] = call(MGR, 'wf_assign', ['task_id' => $T2, 'all' => true, 'assignee_id' => ANN, 'priority' => 3]);
ok($c === 200 && $r['images'] === 2 && $n("SELECT COUNT(*) FROM aiimg_wf_items WHERE task_id=$T2 AND assignee_id=" . ANN . " AND priority=3") === 2, 'atribuir e priorizar em lote');
[$c] = call(ANN, 'wf_assign', ['task_id' => $T2, 'all' => true, 'assignee_id' => ANN]);
ok($c === 403, 'só quem pode rever atribui');
[$c, $r] = call(ANN, 'wf_comment', $VQ + ['sha256' => $sha($I[0]), 'body' => 'Dúvida sobre a mancha']);
ok($c === 200 && $r['comment']['by'] === 'eva', 'comentar');
[$c] = call(VIEW, 'wf_comment', $VQ + ['sha256' => $sha($I[0]), 'body' => 'x']);
ok($c === 403, 'o leitor não comenta');
[$c, $r] = call(MGR, 'wf_comment_resolve', ['id' => $r['comment']['id'], 'resolved' => true]);
ok($c === 200 && $r['comment']['resolved'] === true && $r['comment']['resolved_by'] === 'carla', 'resolver comentário regista quem');
[$c, $r] = call(VIEW, 'wf_comments', [], $VQ + ['sha256' => $sha($I[0])]);
ok($c === 200 && count($r['comments']) >= 2 && $r['can_comment'] === false, 'o leitor vê os comentários');

// ── origem das anotações (criou / corrigiu / validou) ──
[$c, $r] = call(VIEW, 'wf_provenance', [], $VQ + ['sha256' => $sha($P3)]);
$m1 = array_values(array_filter($r['annotations'], fn($a) => $a['id'] === 'm1'))[0];
ok($c === 200 && $m1['created']['origin'] === 'model' && $m1['created']['model'] === 'yolo' && $m1['corrected'] !== [] && $m1['corrected'][0]['by'] === 'eva', 'origem: criada pelo modelo, adoptada/corrigida por eva');
$a2 = fn() => array_values(array_filter(call(VIEW, 'wf_provenance', [], $VQ + ['sha256' => $sha($I[0])])[1]['annotations'], fn($a) => $a['id'] === 'a2'))[0];
ok($a2()['validated']['by'] === 'carla', 'origem: acrescentar outra anotação à imagem não tira a validação da a2');
$sv = call(ANN, 'as_save', $VQ + ['sha256' => $sha($I[0]), 'base' => call(ANN, 'as_image', [], $VQ + ['sha256' => $sha($I[0])])[1]['state'], 'width' => 200, 'height' => 150, 'upsert' => [['id' => 'a2', 'type' => 'bbox', 'class' => ['id' => 1], 'bbox' => ['x' => 80, 'y' => 90, 'w' => 30, 'h' => 20]]]]);
$a1p = $a2();
ok($sv[0] === 200 && $a1p['created']['by'] === 'eva' && $a1p['corrected'] !== [] && $a1p['validated'] === null, 'origem: a2 criada por eva e a validação anterior perdeu-se com a edição posterior');

// ── indicadores ──
[$c, $r] = call(VIEW, 'wf_metrics', [], $VQ);
ok($c === 200 && $r['images'] === 10 && $r['tasked'] === 8 && $r['tasks']['open'] === 2 && array_sum($r['states']) === 8, 'indicadores: imagens, em tarefas, tarefas abertas');
$st = array_map('intval', $pdo->query("SELECT w.state, COUNT(*) FROM aiimg_wf_items w JOIN aiimg_wf_tasks t ON t.id=w.task_id WHERE w.dataset_id=$D AND t.status='open' GROUP BY w.state")->fetchAll(PDO::FETCH_KEY_PAIR));
ok(array_keys($r['states']) === array_keys(AI_WF_STATES) && array_filter($r['states']) == $st && !array_filter($r['states'], 'is_string'), 'indicadores: contagem por estado (números, não os nomes dos estados)');
ok($r['quality']['decided_images'] >= 1 && $r['quality']['returned_images'] >= 1 && $r['quality']['proposals']['rejected'] === 1, 'indicadores: qualidade (devolvidas, propostas rejeitadas)');
ok(call(OUT, 'wf_metrics', [], $VQ)[0] === 404, 'indicadores: fora do projecto 404');

// ── publicar depois da revisão ──
[$c, $r] = call(VIEW, 'wf_publish_check', [], $VQ);
ok($c === 200 && $r['ready'] === false && $r['blockers'] !== [], 'prontidão: há imagens por aprovar');
[$c] = call(ANN, 'wf_publish', $VQ + ['notes' => 'x']);
ok($c === 403, 'quem não tem «publicar» não publica');
[$c] = call(RES, 'wf_publish', $VQ + ['notes' => 'x']);
ok($c === 403, 'um investigador também não, por omissão');
[$c, $r] = call(MGR, 'wf_publish', $VQ + ['notes' => 'x']);
ok($c === 409 && str_contains(json_encode($r), 'revis'), 'publicar sem a revisão completa é recusado (409)');
$before = $n("SELECT COUNT(*) FROM aiimg_ds_versions WHERE dataset_id=$D AND status='published'");
ok($before === 0, 'nenhuma versão publicada ainda');

// projecto público: qualquer utilizador do PK pode ser escolhido para uma tarefa
$asg = fn() => array_column(call(MGR, 'wf_assignees', [], $VQ)[1]['users'], 'role', 'name');
$a0 = $asg();
$pdo->exec("UPDATE aiimg_projects SET public_role='researcher'");
$a1 = $asg();
$pdo->exec("UPDATE aiimg_projects SET public_role=NULL");
ok(!isset($a0['gil']) && ($a1['gil'] ?? '') === 'researcher' && count($a1) === count($names), 'tarefas: num projecto público a lista de pessoas tem todos os utilizadores do PK');

echo $fails ? "\n$fails FALHA(S)\n" : "\nTudo ok\n";
exit($fails ? 1 : 0);
