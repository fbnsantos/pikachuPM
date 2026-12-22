<?php
// Projects do AI Image: papéis, permissões por projecto (verificadas no servidor), partilha de datasets/modelos sem
// duplicar ficheiros nem registos, arquivo, apagar e histórico de auditoria. Código real (api/aiimage_projects.php)
// sobre SQLite em memória — sem MySQL nem sessão.
// Uso: php tests/aiimage/test_projects.php   (código 0 = tudo ok)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_projects.php';

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
ai_pj_schema($pdo);
$pdo->exec("CREATE TABLE aiimg_store_objects (bucket TEXT, okey TEXT, key_hash TEXT, sha256 TEXT, size INT)");
$names = [1 => 'alice', 2 => 'bruno', 3 => 'carla', 4 => 'dani', 5 => 'eva', 6 => 'filipe', 7 => 'gil'];
const ADMIN = 1, OWNER = 2, MGR = 3, RES = 4, ANN = 5, VIEW = 6, OUT = 7;
// [código HTTP, resposta | mensagem de erro]
function call(int $uid, string $action, array $in = [], array $get = [], ?string $method = null): array {
    global $pdo, $names;
    try { return [200, ai_pj_api($pdo, $action, $method ?? (in_array($action, AI_PJ_GET, true) ? 'GET' : 'POST'), $uid, $uid === ADMIN, $names, $in, $get)]; }
    catch (AiPjError $e) { return [$e->getCode(), $e->getMessage()]; }
}
function audits(?int $pid, string $action): array {
    global $pdo;
    $st = $pdo->prepare("SELECT * FROM aiimg_audit WHERE " . ($pid === null ? "project_id IS NULL" : "project_id=" . (int)$pid) . " AND action=? ORDER BY id");
    $st->execute([$action]);
    return $st->fetchAll();
}
$n = fn($sql) => (int)$pdo->query($sql)->fetchColumn();

// ── funções puras ──
ok(ai_pj_tags('Visão, GPU ,visão;;lab') === [['visão', 'GPU', 'lab'], null][0] || ai_pj_tags('Visão, GPU ,visão;;lab')[0] === ['visão', 'GPU', 'lab'], 'etiquetas: separadores, espaços e repetidos (sem distinguir maiúsculas)');
ok(ai_pj_tags(['<script>'])[1] !== null && ai_pj_tags(array_fill(0, 21, 'x'))[0] === ['x'] && ai_pj_tags(array_map(fn($i) => "t$i", range(1, 21)))[1] !== null, 'etiquetas inválidas / mais de 20 recusadas');
ok(ai_pj_text("a\x07b\nc", 10) === 'abc' && ai_pj_text("a\x07b\nc", 10, true) === "ab\nc" && ai_pj_text("\xff\xfe", 10) === '', 'texto: caracteres de controlo e UTF-8 inválido');
$m = ai_pj_perms(null);
ok($m === AI_PJ_DEFAULT_PERMS, 'permissões por omissão');
ok(ai_pj_caps('owner', $m, false) === array_keys(AI_PJ_CAPS) && ai_pj_caps('admin', $m, true) === AI_PJ_ARCHIVED_CAPS, 'proprietário/admin: tudo; arquivado: só leitura');
ok(!in_array('delete', ai_pj_caps('manager', $m, false), true) && !in_array('transfer', ai_pj_caps('manager', $m, false), true), 'gestor não apaga nem transfere');
ok(ai_pj_caps(null, $m, false) === [] && ai_pj_role(['owner_id' => 2], 7, false, null) === null && ai_pj_role(['owner_id' => 2], 7, false, 'chefe') === null, 'sem papel (ou papel desconhecido) = nada');
[$ov, $e] = ai_pj_perms_input(['researcher' => ['share' => true, 'view' => true], 'viewer' => ['view_audit' => true]]);
ok($e === null && $ov === ['researcher' => ['share' => true], 'viewer' => ['view_audit' => true]], 'só as diferenças às permissões por omissão se guardam');
ok(ai_pj_perms(json_encode($ov))['researcher'] === ['view', 'annotate', 'review', 'run', 'edit_refs', 'share'], 'matriz com as diferenças aplicadas (ordem canónica)');
foreach ([[['viewer' => ['manage_members' => true]], 'consulta não pode gerir membros'], [['manager' => ['share' => false]], 'o papel gestor é fixo'],
          [['researcher' => ['view' => false]], 'ver é obrigatório'], [['annotator' => ['delete' => true]], 'apagar nunca'], [['root' => []], 'papel desconhecido'],
          [['viewer' => ['view_audit' => 'sim']], 'valor não booleano']] as [$in, $why])
    ok(ai_pj_perms_input($in)[1] !== null, "permissões recusadas: $why");
ok(ai_pj_location('dataset', '', 'ds/coco/v1/manifest.json') === ['ai-datasets', 'ds/coco/v1/manifest.json', null], 'localização: chave no bucket do tipo');
ok(ai_pj_location('dataset', '', 'ds/coco/v1/')[2] === null, 'localização: prefixo (terminado em /)');
foreach ([['dataset', 'ai-models', 'x'], ['dataset', '', ''], ['model', '', '../x'], ['model', '', '/abs'], ['dataset', '', "a\x01b"], ['model', '', '_pk/x']] as [$k, $b, $key])
    ok(ai_pj_location($k, $b, $key)[2] !== null, "localização recusada: $k " . json_encode([$b, $key]));
ok(ai_pj_location('pipeline', '', '') === [null, null, null], 'pipelines/experiências podem não ter ficheiros');

// ── criar ──
[$c, $r] = call(OWNER, 'project_save', ['name' => "Visão \x01Industrial", 'description' => "linha 1\nlinha 2", 'tags' => 'visão, inspecção']);
ok($c === 200 && $r['id'] > 0, 'qualquer utilizador do PK cria um projecto');
$P1 = $r['id'];
ok(call(OWNER, 'project_get', [], ['id' => $P1])[1]['project']['name'] === 'Visão Industrial', 'nome sem caracteres de controlo');
ok(call(MGR, 'project_save', ['name' => 'visão industrial'])[0] === 409, 'nome repetido (sem distinguir maiúsculas) recusado');
ok(call(OWNER, 'project_save', ['name' => ''])[0] === 422 && call(OWNER, 'project_save', ['name' => 'x', 'tags' => ['<b>']])[0] === 422, 'nome vazio / etiqueta inválida');
ok(call(OWNER, 'project_save', ['name' => 'y'], [], 'GET')[0] === 405 && call(OWNER, 'projects', [], [], 'GET')[0] === 200, 'alterações só por POST');
ok(count(audits($P1, 'project.create')) === 1, 'auditoria: project.create');

// ── quem não pertence não vê ──
ok(call(OUT, 'projects')[1]['projects'] === [], 'fora do projecto: a lista não o mostra');
foreach (['project_get' => [[], ['id' => $P1]], 'project_audit' => [[], ['id' => $P1]], 'project_save' => [['id' => $P1, 'name' => 'z'], []],
          'project_member' => [['id' => $P1, 'user_id' => OUT, 'role' => 'manager'], []], 'asset_save' => [['project_id' => $P1, 'kind' => 'pipeline', 'name' => 'p'], []]] as $act => [$in, $get])
    ok(call(OUT, $act, $in, $get)[0] === 404, "fora do projecto: $act → 404 (não revela que existe)");

// ── colaboradores ──
foreach ([MGR => 'manager', RES => 'researcher', ANN => 'annotator', VIEW => 'viewer'] as $u => $role)
    ok(call(OWNER, 'project_member', ['id' => $P1, 'user_id' => $u, 'role' => $role])[1]['changed'] === true, "proprietário acrescenta {$names[$u]} como $role");
ok(count(audits($P1, 'member.add')) === 4, 'auditoria: member.add');
ok(call(OWNER, 'project_member', ['id' => $P1, 'user_id' => 99, 'role' => 'viewer'])[0] === 404, 'utilizador que não existe no PK');
ok(call(OWNER, 'project_member', ['id' => $P1, 'user_id' => OWNER, 'role' => 'viewer'])[0] === 409, 'o proprietário não é membro');
ok(call(OWNER, 'project_member', ['id' => $P1, 'user_id' => VIEW, 'role' => 'deus'])[0] === 422, 'papel desconhecido');
[$c, $r] = call(MGR, 'project_member', ['id' => $P1, 'user_id' => MGR, 'role' => 'viewer']);
ok($c === 403 && count(audits($P1, 'denied')) === 1, 'gestor não altera o próprio papel (recusa no histórico)');
ok(call(MGR, 'project_member', ['id' => $P1, 'user_id' => OUT, 'role' => 'viewer'])[1]['changed'] && call(MGR, 'project_member', ['id' => $P1, 'user_id' => OUT, 'role' => ''])[1]['changed'],
   'gestor acrescenta e retira colaboradores');
ok(count(audits($P1, 'member.remove')) === 1, 'auditoria: member.remove');
foreach ([RES, ANN, VIEW] as $u) ok(call($u, 'project_member', ['id' => $P1, 'user_id' => OUT, 'role' => 'viewer'])[0] === 403, "{$names[$u]} não gere colaboradores");
$g = call(VIEW, 'project_get', [], ['id' => $P1])[1];
ok($g['project']['caps'] === ['view'] && $g['users'] === [] && count($g['members']) === 4, 'consulta: só ver (sem a lista de utilizadores do PK)');
ok(call(MGR, 'project_get', [], ['id' => $P1])[1]['users'] !== [], 'gestor recebe a lista de utilizadores para convidar');

// ── referências ──
$ds = ['project_id' => $P1, 'kind' => 'dataset', 'name' => 'peças-2026', 'version' => '1.0', 'key' => 'pecas/v1/manifest.json'];
$pdo->prepare("INSERT INTO aiimg_store_objects VALUES ('ai-datasets', ?, ?, ?, 123)")->execute(['pecas/v1/manifest.json', hash('sha256', 'pecas/v1/manifest.json'), str_repeat('ab', 32)]);
foreach ([ANN, VIEW] as $u) ok(call($u, 'asset_save', $ds)[0] === 403, "{$names[$u]} não acrescenta referências");
[$c, $r] = call(RES, 'asset_save', $ds);
ok($c === 200 && $r['sha256'] === str_repeat('ab', 32), 'investigador regista um dataset (SHA-256 do índice do Storage)');
$D1 = $r['id'];
ok(call(RES, 'asset_save', $ds)[0] === 409, 'mesmo nome e versão no projecto → 409');
ok(call(RES, 'asset_save', ['key' => 'x', 'bucket' => 'ai-models'] + $ds)[0] === 422, 'dataset fora do ai-datasets → 422');
ok(call(RES, 'asset_save', ['key' => ''] + $ds)[0] === 422, 'dataset sem localização → 422');
[$c, $r] = call(RES, 'asset_save', ['project_id' => $P1, 'kind' => 'model', 'name' => 'yolo-pecas', 'version' => '3', 'key' => 'yolo/pecas/3/']);
ok($c === 200, 'modelo com prefixo');
$M1 = $r['id'];
ok(call(RES, 'asset_save', ['project_id' => $P1, 'kind' => 'pipeline', 'name' => 'treino base'])[0] === 200
   && call(RES, 'asset_save', ['project_id' => $P1, 'kind' => 'experiment', 'name' => 'lr-sweep', 'version' => '2026-12'])[0] === 200, 'pipeline e experiência sem ficheiros');
ok(call(RES, 'asset_save', ['project_id' => $P1, 'kind' => 'job', 'name' => 'x'])[0] === 422, 'tipo desconhecido');
ok(count(audits($P1, 'asset.create')) === 4, 'auditoria: asset.create');
$cnt = array_column(call(VIEW, 'projects')[1]['projects'], 'counts', 'id')[$P1];
ok($cnt === ['members' => 5, 'dataset' => 1, 'model' => 1, 'pipeline' => 1, 'experiment' => 1], 'contagens na lista');

// ── permissões por projecto ──
ok(call(RES, 'asset_share', ['asset_id' => $D1, 'project_id' => $P1])[0] === 403, 'investigador não partilha (por omissão)');
ok(call(RES, 'project_perms', ['id' => $P1, 'perms' => ['researcher' => ['share' => true]]])[0] === 403, 'investigador não muda permissões');
ok(call(MGR, 'project_perms', ['id' => $P1, 'perms' => ['viewer' => ['manage_members' => true]]])[0] === 422, 'gestor não dá gestão de membros à consulta');
[$c, $r] = call(MGR, 'project_perms', ['id' => $P1, 'perms' => ['researcher' => ['share' => true], 'viewer' => ['view_audit' => true]]]);
ok($c === 200 && $r['changes'] === ['researcher.share: sim', 'viewer.view_audit: sim'], 'gestor ajusta as permissões do projecto');
ok(count(audits($P1, 'perms.update')) === 1, 'auditoria: perms.update (com as alterações)');
ok(call(VIEW, 'project_audit', [], ['id' => $P1])[0] === 200 && call(ANN, 'project_audit', [], ['id' => $P1])[0] === 403, 'histórico: consulta passou a ver; anotador não');

// ── partilha entre projectos (sem duplicar) ──
[$c, $r] = call(OUT, 'project_save', ['name' => 'Robótica']);
$P2 = $r['id'];
$assets0 = $n("SELECT COUNT(*) FROM aiimg_assets");
ok(call(RES, 'asset_share', ['asset_id' => $D1, 'project_id' => $P2])[0] === 404, 'partilhar para um projecto que não vê → 404');
call(OUT, 'project_member', ['id' => $P2, 'user_id' => RES, 'role' => 'viewer']);
ok(call(RES, 'asset_share', ['asset_id' => $D1, 'project_id' => $P2])[0] === 403, 'partilhar exige poder acrescentar referências no destino');
call(OUT, 'project_member', ['id' => $P2, 'user_id' => RES, 'role' => 'researcher']);
ok(call(RES, 'asset_share', ['asset_id' => $D1, 'project_id' => $P2])[0] === 200, 'investigador (com "partilhar") partilha o dataset');
ok(call(RES, 'asset_share', ['asset_id' => $D1, 'project_id' => $P2])[0] === 409, 'partilhar de novo → 409');
ok(call(MGR, 'asset_share', ['asset_id' => $M1, 'project_id' => $P2])[0] === 404, 'gestor de P1 sem acesso a P2 → 404');
ok(call(OUT, 'asset_share', ['asset_id' => $M1, 'project_id' => $P2])[0] === 404, 'dono de P2 não partilha o que é de P1');
$pl = array_values(array_filter(call(RES, 'project_get', [], ['id' => $P1])[1]['assets'], fn($a) => $a['kind'] === 'pipeline'))[0]['id'];
ok(call(RES, 'asset_share', ['asset_id' => $pl, 'project_id' => $P2])[0] === 422, 'pipelines não se partilham');
ok(call(RES, 'asset_share', ['asset_id' => $M1, 'project_id' => $P2])[0] === 200, 'modelo partilhado');
ok($n("SELECT COUNT(*) FROM aiimg_assets") === $assets0, 'partilhar não cria registos novos (nem copia ficheiros)');
$g2 = call(OUT, 'project_get', [], ['id' => $P2])[1];
$sd = array_column($g2['assets'], null, 'id')[$D1] ?? null;
ok($sd && $sd['mode'] === 'shared' && $sd['home'] === 'Visão Industrial' && $sd['key'] === 'pecas/v1/manifest.json' && $sd['shared_with'] === null, 'P2 vê o dataset partilhado, com a origem e a mesma localização');
$hd = array_column(call(MGR, 'project_get', [], ['id' => $P1])[1]['assets'], null, 'id')[$D1];
ok($hd['shared_count'] === 1 && $hd['shared_with'] === [['id' => $P2, 'name' => 'Robótica']], 'na origem: com quem está partilhado');
ok(count(audits($P1, 'asset.share')) === 2 && count(audits($P2, 'asset.share_in')) === 2, 'auditoria nos dois projectos');
ok(call(OUT, 'asset_save', ['project_id' => $P2, 'id' => $D1, 'name' => 'outro', 'key' => 'x/y'])[0] === 409, 'partilhado: só se altera na origem');
ok(call(RES, 'asset_save', ['project_id' => $P1, 'id' => $D1, 'name' => 'peças-2026', 'version' => '1.0', 'key' => 'pecas/v2/manifest.json'])[0] === 200, 'origem altera a localização');
ok((array_column(call(OUT, 'project_get', [], ['id' => $P2])[1]['assets'], null, 'id')[$D1]['key'] ?? '') === 'pecas/v2/manifest.json'
   && array_column(call(OUT, 'project_get', [], ['id' => $P2])[1]['assets'], null, 'id')[$D1]['sha256'] === null, 'P2 vê a alteração (um só registo)');
ok(call(RES, 'asset_unlink', ['asset_id' => $D1, 'project_id' => $P1])[0] === 409, 'apagar na origem enquanto partilhado → 409');
ok(call(MGR, 'project_get', [], ['id' => $P1])[1]['share_targets'] === [], 'destinos de partilha: só projectos onde se acrescentam referências');
ok(array_column(call(RES, 'project_get', [], ['id' => $P1])[1]['share_targets'], 'name') === ['Robótica'], 'investigador vê Robótica como destino');

// ── retirar partilhas ──
ok(call(MGR, 'asset_unlink', ['asset_id' => $M1, 'project_id' => $P2])[0] === 200, 'gestor da origem retira a partilha (sem acesso ao destino)');
call(OUT, 'project_member', ['id' => $P2, 'user_id' => VIEW, 'role' => 'viewer']);
ok(call(VIEW, 'asset_unlink', ['asset_id' => $D1, 'project_id' => $P2])[0] === 403, 'consulta não retira referências');
ok(call(OUT, 'asset_unlink', ['asset_id' => $D1, 'project_id' => $P2])[0] === 200, 'dono do destino retira a partilha');
ok(call(RES, 'asset_unlink', ['asset_id' => $D1, 'project_id' => $P1])[0] === 200 && $n("SELECT COUNT(*) FROM aiimg_assets WHERE id=$D1") === 0, 'sem partilhas: retirar na origem apaga o registo');
ok(count(audits($P1, 'asset.delete')) === 1 && strpos(audits($P1, 'asset.delete')[0]['detail'], 'intactos') !== false, 'auditoria: asset.delete (ficheiros intactos)');

// ── arquivar ──
ok(call(RES, 'project_archive', ['id' => $P1, 'archived' => true])[0] === 403, 'investigador não arquiva');
ok(call(MGR, 'project_archive', ['id' => $P1, 'archived' => true])[1]['status'] === 'archived', 'gestor arquiva');
[$c, $r] = call(RES, 'asset_save', ['project_id' => $P1, 'kind' => 'pipeline', 'name' => 'p2']);
ok($c === 403 && strpos($r, 'arquivado') !== false, 'arquivado: só leitura (a mensagem diz porquê)');
ok(call(MGR, 'project_save', ['id' => $P1, 'name' => 'Novo'])[0] === 403 && call(VIEW, 'project_get', [], ['id' => $P1])[0] === 200, 'arquivado: não se altera, vê-se');
ok(call(MGR, 'project_archive', ['id' => $P1, 'archived' => false])[1]['status'] === 'active' && count(audits($P1, 'project.unarchive')) === 1, 'reactivar');

// ── transferir ──
ok(call(MGR, 'project_owner', ['id' => $P2, 'user_id' => RES])[0] === 404 && call(RES, 'project_owner', ['id' => $P2, 'user_id' => RES])[0] === 403, 'só o proprietário/admin transfere');
ok(call(OUT, 'project_owner', ['id' => $P2, 'user_id' => RES])[0] === 200, 'transferência');
$g2 = call(RES, 'project_get', [], ['id' => $P2])[1];
ok($g2['project']['role'] === 'owner' && array_column($g2['members'], 'role', 'user')['gil'] === 'manager' && !isset(array_column($g2['members'], 'role', 'user')['dani']),
   'novo proprietário; o anterior fica gestor');

// ── apagar ──
call(RES, 'asset_save', ['project_id' => $P1, 'kind' => 'dataset', 'name' => 'd2', 'key' => 'd2/m.json']);
$D2 = (int)$pdo->query("SELECT id FROM aiimg_assets WHERE name='d2'")->fetchColumn();
call(RES, 'asset_share', ['asset_id' => $D2, 'project_id' => $P2]);
ok(call(MGR, 'project_delete', ['id' => $P1, 'confirm' => 'Visão Industrial'])[0] === 403, 'gestor não apaga');
ok(call(OWNER, 'project_delete', ['id' => $P1, 'confirm' => 'Visão Industrial'])[0] === 409, 'apagar exige arquivar primeiro');
call(OWNER, 'project_archive', ['id' => $P1, 'archived' => true]);
ok(call(OWNER, 'project_delete', ['id' => $P1, 'confirm' => 'visão'])[0] === 422, 'confirmação com o nome');
ok(call(OWNER, 'project_delete', ['id' => $P1, 'confirm' => 'Visão Industrial'])[0] === 409, 'há partilhas com outros projectos → 409');
call(RES, 'asset_unlink', ['asset_id' => $D2, 'project_id' => $P2]);
ok(call(OWNER, 'project_delete', ['id' => $P1, 'confirm' => 'Visão Industrial'])[0] === 200, 'proprietário apaga');
ok($n("SELECT COUNT(*) FROM aiimg_projects WHERE id=$P1") + $n("SELECT COUNT(*) FROM aiimg_project_members WHERE project_id=$P1")
   + $n("SELECT COUNT(*) FROM aiimg_assets WHERE home_project_id=$P1") + $n("SELECT COUNT(*) FROM aiimg_project_refs WHERE project_id=$P1") === 0, 'registos do projecto apagados');
ok(count(audits($P1, 'project.delete')) === 1 && $n("SELECT COUNT(*) FROM aiimg_audit WHERE project_id=$P1") > 10, 'o histórico do projecto apagado fica');

// ── administrador e histórico global ──
call(VIEW, 'project_save', ['name' => 'Privado']);
ok(count(call(ADMIN, 'projects')[1]['projects']) === 2 && call(ADMIN, 'project_get', [], ['id' => $P2])[1]['project']['role'] === 'admin', 'administrador vê todos os projectos');
ok(call(ADMIN, 'project_member', ['id' => $P2, 'user_id' => ANN, 'role' => 'annotator'])[0] === 200, 'administrador gere qualquer projecto');
[$c, $r] = call(ADMIN, 'audit', [], ['denied' => 1]);
ok($c === 200 && $r['entries'] && !array_filter($r['entries'], fn($e) => $e['ok']) && array_key_exists('ip', $r['entries'][0]), 'histórico global (só recusas, com IP)');
ok(in_array('Visão Industrial (apagado)', array_column(call(ADMIN, 'audit')[1]['entries'], 'project'), true), 'histórico global: projecto apagado aparece com o nome');
ok(call(MGR, 'audit')[0] === 403 && count(audits(null, 'denied')) === 1, 'histórico global só para administradores (recusa registada)');
$pa = call(OUT, 'project_audit', [], ['id' => $P2])[1];
ok($pa['entries'][0]['action'] === 'member.add' && $pa['entries'][0]['user'] === 'alice' && !array_key_exists('ip', $pa['entries'][0]), 'histórico do projecto: mais recente primeiro, sem IP para não-admins');
for ($i = 0; $i < 120; $i++) ai_pj_audit($pdo, OUT, $P2, 'x.test', '');
$p1 = call(OUT, 'project_audit', [], ['id' => $P2])[1];
$p2 = call(OUT, 'project_audit', [], ['id' => $P2, 'before' => end($p1['entries'])['id']])[1];
ok(count($p1['entries']) === 100 && $p1['more'] && $p2['entries'] && $p2['entries'][0]['id'] < end($p1['entries'])['id'], 'histórico paginado (100 de cada vez)');

// ── projecto público: todos os utilizadores do PK como investigadores ──
[$c, $r] = call(OWNER, 'project_save', ['name' => 'Aberto', 'public' => true]);
$PP = $r['id'];
$role = fn(int $u) => call($u, 'project_get', [], ['id' => $PP])[1]['project']['role'] ?? null;
$g = call(OUT, 'project_get', [], ['id' => $PP])[1];
ok($c === 200 && $g['project']['public'] === true && $g['project']['role'] === 'researcher' && $g['project']['caps'] === AI_PJ_DEFAULT_PERMS['researcher'] && $g['members'] === [] && $g['users'] === [],
   'público: quem não é colaborador entra como investigador, sem linha de membro');
ok(in_array('Aberto', array_column(call(OUT, 'projects')[1]['projects'], 'name'), true) && $role(OWNER) === 'owner' && $role(ADMIN) === 'admin' && ai_pj_ctx_or_null($pdo, $PP, 0, false) === null, 'público: aparece na lista de todos; dono e admin mantêm o papel; sem utilizador não entra');
ok(call(OUT, 'project_save', ['id' => $PP, 'name' => 'Aberto', 'public' => false])[0] === 403 && call(OUT, 'project_member', ['id' => $PP, 'user_id' => ANN, 'role' => 'manager'])[0] === 403
   && call(OUT, 'project_archive', ['id' => $PP, 'archived' => true])[0] === 403 && call(OUT, 'project_delete', ['id' => $PP])[0] === 403, 'público: o investigador não gere, não arquiva nem apaga');
call(OWNER, 'project_member', ['id' => $PP, 'user_id' => VIEW, 'role' => 'viewer']); call(OWNER, 'project_member', ['id' => $PP, 'user_id' => MGR, 'role' => 'manager']);
ok($role(VIEW) === 'researcher' && $role(MGR) === 'manager', 'público: papel inferior sobe a investigador, gestor mantém-se');
ok(call(OWNER, 'project_save', ['id' => $PP, 'name' => 'Aberto', 'public' => 1])[0] === 422 && call(OWNER, 'project_save', ['id' => $PP, 'name' => 'Aberto'])[1]['changed'] === [] && $role(OUT) === 'researcher', 'editar sem indicar o modo não o muda; valor inválido → 422');
call(OWNER, 'project_perms', ['id' => $PP, 'perms' => ['researcher' => ['run' => false]]]);
ok(!in_array('run', call(OUT, 'project_get', [], ['id' => $PP])[1]['project']['caps'], true), 'público: valem as permissões do projecto para investigador');
call(OWNER, 'project_archive', ['id' => $PP, 'archived' => true]);
ok(call(OUT, 'project_get', [], ['id' => $PP])[1]['project']['caps'] === ['view'], 'público arquivado: só ver');
call(OWNER, 'project_archive', ['id' => $PP, 'archived' => false]);
ok(call(MGR, 'project_save', ['id' => $PP, 'name' => 'Aberto', 'public' => false])[1]['changed'] === ['public'] && $role(OUT) === null && $role(VIEW) === 'viewer' && call(OUT, 'project_get', [], ['id' => $PP])[0] === 404
   && count(audits($PP, 'project.update')) === 1, 'gestor volta a privado: só ficam os colaboradores, com o papel que tinham; fica no histórico');
ok(call(OWNER, 'project_save', ['name' => 'Por omissão'])[0] === 200 && call(OUT, 'projects')[1]['projects'] && !in_array('Por omissão', array_column(call(OUT, 'projects')[1]['projects'], 'name'), true), 'por omissão um projecto novo é privado');

echo $fails ? "$fails falha(s)\n" : "Tudo ok\n";
exit($fails ? 1 : 0);
