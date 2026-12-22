<?php
// AI Image — Annotation Studio (PK schema 19): edição de uma imagem de cada vez sobre a API de anotações (aiimage_annotations.php).
//   • as_image   GET  ?version_id&sha256 → imagem (dimensões originais, URLs), anotações actuais com revisões, cobertura, estado, outros editores
//   • as_save    POST {version_id, sha256, base, width, height, upsert[], remove[], coverage?, force?} → grava (revisões novas) ou devolve o conflito
//   • as_lock    POST {version_id, sha256, release?} → sinal "estou a editar" (90 s, renovado pelo browser); devolve os outros editores
//   • as_history GET  ?version_id&sha256 → gravações do estúdio e todas as revisões das anotações da imagem
//   • as_mask    GET  ?version_id&sha256&id → conteúdo da máscara (instância ou semântica) de uma anotação actual da imagem: RLE do documento
//                     ou o ficheiro do MinIO lido pelo PK (o browser nunca recebe credenciais nem escolhe a chave: só o id da anotação)
// Concorrência: o estado (revisões actuais + cobertura) vai em cada gravação; se alguém mudou a imagem entretanto → {ok:false, conflict}
// com o estado novo, e o browser decide (recarregar ou reaplicar por cima com force). Mesmo com force, o an_put verifica a revisão de cada
// anotação na transacção: duas pessoas nunca se sobrescrevem em silêncio.
// Coordenadas sempre em píxeis da imagem original (o an_put recusa outras dimensões quando a imagem já é conhecida).
// Retirar = revisão nova com estado "rejected" (nada se apaga): as próprias anotações humanas por rever retiram-se com a permissão
// de anotar; as dos outros (ou validadas, ou de modelos) precisam de "rever".
// Uma imagem sem objectos anota-se com a cobertura "verificada sem objectos" (empty): não é preciso nenhum modelo de IA.

const AI_AS_ACTIONS = ['as_image', 'as_save', 'as_lock', 'as_history', 'as_mask'];
const AI_AS_GET = ['as_image', 'as_history', 'as_mask'];
const AI_AS_LOCK_SECS = 90;
const AI_AS_MAX_CHANGES = 1000;

function ai_as_schema(PDO $pdo): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_as_locks (dataset_id INT NOT NULL, sha256 TEXT NOT NULL, user_id INT NOT NULL, until TEXT NOT NULL, PRIMARY KEY (dataset_id, sha256, user_id))");
        $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_as_saves (id INTEGER PRIMARY KEY AUTOINCREMENT, dataset_id INT NOT NULL, sha256 TEXT NOT NULL, user_id INT NOT NULL,
                    base TEXT NULL, state TEXT NOT NULL, forced INT NOT NULL DEFAULT 0, summary_json TEXT NOT NULL, created_at TEXT NOT NULL)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_as_saves ON aiimg_as_saves (dataset_id, sha256, id)");
        return;
    }
    $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_as_locks (dataset_id INT NOT NULL, sha256 CHAR(64) NOT NULL, user_id INT NOT NULL, until DATETIME NOT NULL, PRIMARY KEY (dataset_id, sha256, user_id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_as_saves (id BIGINT AUTO_INCREMENT PRIMARY KEY, dataset_id INT NOT NULL, sha256 CHAR(64) NOT NULL, user_id INT NOT NULL,
                base CHAR(64) NULL, state CHAR(64) NOT NULL, forced TINYINT NOT NULL DEFAULT 0, summary_json TEXT NOT NULL, created_at DATETIME NOT NULL,
                KEY idx_as_saves (dataset_id, sha256, id)) $o");
}

// Versão (não agregada) + imagem da versão; $need = capacidade exigida no dataset
function ai_as_scope(PDO $pdo, array $P, int $uid, bool $isAdmin, ?string $need = null): array {
    $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
    if ($S['kind'] !== 'version' || ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'Annotation Studio: escolhe uma versão de dataset (os agregados anotam-se nas versões de origem)');
    if ($need) ai_md_need($pdo, $S, $need, $uid, 'as_' . $need);
    $sha = (string)($P['sha256'] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $sha)) ai_pj_fail(422, 'sha256');
    [$fw, $a] = ai_ex_from($pdo, $S, ['shas' => [$sha]], $uid, $isAdmin);
    $st = $pdo->prepare("SELECT i.id, i.sha256, i.size, i.name, i.collection_id, i.campaign, i.site, i.acq_date, m.split FROM $fw ORDER BY i.id LIMIT 1");
    $st->execute($a);
    $it = $st->fetch(PDO::FETCH_ASSOC);
    if (!$it) ai_pj_fail(404, 'Imagem não encontrada nesta versão');
    return [$S, $it];
}
function ai_as_cov(PDO $pdo, int $did, string $sha): ?array {
    $r = ai_pj_row($pdo, "SELECT revision, status, data_json, set_by, set_at FROM aiimg_an_coverage WHERE dataset_id=? AND image_sha256=? AND is_current=1", [$did, $sha]);
    return $r ? ['revision' => (int)$r['revision'], 'status' => $r['status'], 'data' => json_decode($r['data_json'], true) ?: (object)[], 'set_by' => $r['set_by'] !== null ? (int)$r['set_by'] : null, 'set_at' => $r['set_at']] : null;
}
// Estado da imagem: revisões actuais (incluindo rejeitadas) + revisão da cobertura. Muda com qualquer gravação, de quem for.
function ai_as_state(array $cur, ?array $cov): string {
    $k = [];
    foreach ($cur as $uidA => $r) $k[] = $uidA . ':' . (int)$r['revision'];
    sort($k, SORT_STRING);
    return hash('sha256', implode(',', $k) . '|cov:' . ($cov['revision'] ?? 0));
}
function ai_as_dims(PDO $pdo, string $sha, array $pub): ?array {
    $d = ai_pj_row($pdo, "SELECT width, height FROM aiimg_an_images WHERE sha256=?", [$sha]);
    if ($d) return [(int)$d['width'], (int)$d['height'], 'annotations'];
    if (!empty($pub['width']) && !empty($pub['height'])) return [(int)$pub['width'], (int)$pub['height'], 'metadata'];
    $m = $pub['v']['meta'] ?? [];
    if (($m['status'] ?? '') === 'ready' && !empty($m['width']) && !empty($m['height'])) return [(int)$m['width'], (int)$m['height'], 'metadata'];
    return null;
}
function ai_as_locks(PDO $pdo, int $did, string $sha, int $uid, callable $uname): array {
    $st = $pdo->prepare("SELECT user_id, until FROM aiimg_as_locks WHERE dataset_id=? AND sha256=? AND user_id<>? AND until>? ORDER BY user_id");
    $st->execute([$did, $sha, $uid, ai_pj_now()]);
    return array_map(fn($r) => ['user_id' => (int)$r['user_id'], 'name' => $uname((int)$r['user_id']), 'until' => $r['until']], $st->fetchAll(PDO::FETCH_ASSOC));
}
function ai_as_view(PDO $pdo, array $S, array $it, int $uid, callable $uname, array $deps): array {
    $did = (int)$S['dataset_id'];
    $sha = $it['sha256'];
    $pub = ai_md_items_public($pdo, $S, [$it], $deps, ['thumb', 'preview', 'webp', 'tiles', 'meta'])[0];   // tiles: pirâmide para imagens grandes
    $cur = ai_an_current($pdo, $did, $sha);
    $cov = ai_as_cov($pdo, $did, $sha);
    $dims = ai_as_dims($pdo, $sha, $pub);
    $anns = [];
    foreach ($cur as $r) if ($r['status'] !== 'rejected') $anns[] = json_decode($r['data_json'], true);
    $ont = json_decode((string)$S['c']['d']['ontology_json'], true);
    return ['image' => ['sha256' => $sha, 'name' => $it['name'], 'size' => (int)$it['size'], 'split' => $it['split'], 'width' => $dims[0] ?? null, 'height' => $dims[1] ?? null,
                        'dims_from' => $dims[2] ?? null, 'ctype' => $pub['ctype'], 'browser_native' => $pub['browser_native'], 'original' => $pub['original'], 'v' => $pub['v']],
            'annotations' => $anns, 'rejected' => count($cur) - count($anns), 'coverage' => $cov, 'state' => ai_as_state($cur, $cov),
            'editors' => ai_as_locks($pdo, $did, $sha, $uid, $uname),
            'dataset' => ['id' => $did, 'name' => $S['c']['d']['name'], 'version_id' => $S['id'], 'version_status' => $S['c']['v']['status'],
                          'classes' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'color' => $c['color'] ?? null, 'parent' => $c['parent'] ?? null, 'attributes' => $c['attributes'] ?? []],
                                                 is_array($ont['classes'] ?? null) ? $ont['classes'] : [])],
            'caps' => array_values(array_intersect(['annotate', 'review'], $S['caps'])), 'me' => ['id' => $uid, 'name' => $uname($uid)],
            'model_errors' => function_exists('ai_xp_why') ? ai_xp_why($pdo, $S, $sha) : null,
            'workflow' => function_exists('ai_wf_image_info') ? ai_wf_image_info($pdo, $S, $sha, $uid, $uname) : null];   // tarefa, estado, quem, comentários (aiimage_workflow.php)
}

function ai_as_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps): array {
    if (!in_array($action, AI_AS_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = in_array($action, AI_AS_GET, true) ? $get : $in;
    $uname = fn(int $u) => $names[$u] ?? ($u ? "user$u" : '');
    $store = $deps['store'] ?? [];
    switch ($action) {
    case 'as_image': {
        [$S, $it] = ai_as_scope($pdo, $P, $uid, $isAdmin);
        return ai_as_view($pdo, $S, $it, $uid, $uname, $deps);
    }
    case 'as_lock': {   // "estou a editar" — só informativo (a garantia é o estado)
        [$S, $it] = ai_as_scope($pdo, $P, $uid, $isAdmin, 'annotate');
        $did = (int)$S['dataset_id'];
        $pdo->prepare("DELETE FROM aiimg_as_locks WHERE dataset_id=? AND sha256=? AND user_id=?")->execute([$did, $it['sha256'], $uid]);
        $pdo->prepare("DELETE FROM aiimg_as_locks WHERE until<?")->execute([ai_pj_now()]);
        if (empty($P['release'])) $pdo->prepare("INSERT INTO aiimg_as_locks (dataset_id, sha256, user_id, until) VALUES (?,?,?,?)")
                                      ->execute([$did, $it['sha256'], $uid, gmdate('Y-m-d H:i:s', time() + AI_AS_LOCK_SECS)]);
        return ['ok' => true, 'editors' => ai_as_locks($pdo, $did, $it['sha256'], $uid, $uname), 'ttl' => AI_AS_LOCK_SECS];
    }
    case 'as_history': {
        [$S, $it] = ai_as_scope($pdo, $P, $uid, $isAdmin);
        $did = (int)$S['dataset_id'];
        $st = $pdo->prepare("SELECT id, user_id, forced, summary_json, created_at FROM aiimg_as_saves WHERE dataset_id=? AND sha256=? ORDER BY id DESC LIMIT 200");
        $st->execute([$did, $it['sha256']]);
        $saves = array_map(fn($r) => ['id' => (int)$r['id'], 'by' => $uname((int)$r['user_id']), 'forced' => (bool)$r['forced'], 'at' => $r['created_at']] + (json_decode($r['summary_json'], true) ?: []),
                           $st->fetchAll(PDO::FETCH_ASSOC));
        $st = $pdo->prepare("SELECT uid, revision, is_current, type, class_id, origin, status, created_by, created_at, data_json FROM aiimg_annotations WHERE dataset_id=? AND image_sha256=? ORDER BY id DESC LIMIT 500");
        $st->execute([$did, $it['sha256']]);
        $revs = array_map(fn($r) => ['id' => $r['uid'], 'revision' => (int)$r['revision'], 'current' => (bool)$r['is_current'], 'type' => $r['type'], 'class_id' => $r['class_id'] !== null ? (int)$r['class_id'] : null,
                                     'origin' => $r['origin'], 'status' => $r['status'], 'by' => $r['created_by'] ? $uname((int)$r['created_by']) : null, 'at' => $r['created_at'],
                                     'annotation' => json_decode($r['data_json'], true)], $st->fetchAll(PDO::FETCH_ASSOC));
        $st = $pdo->prepare("SELECT revision, status, set_by, set_at FROM aiimg_an_coverage WHERE dataset_id=? AND image_sha256=? ORDER BY revision DESC LIMIT 100");
        $st->execute([$did, $it['sha256']]);
        $cov = array_map(fn($r) => ['revision' => (int)$r['revision'], 'status' => $r['status'], 'by' => $r['set_by'] ? $uname((int)$r['set_by']) : null, 'at' => $r['set_at']], $st->fetchAll(PDO::FETCH_ASSOC));
        return ['saves' => $saves, 'revisions' => $revs, 'coverage' => $cov];
    }
    case 'as_mask': {
        [$S, $it] = ai_as_scope($pdo, $P, $uid, $isAdmin);
        $id = (string)($P['id'] ?? '');
        $r = ai_an_current($pdo, (int)$S['dataset_id'], $it['sha256'])[$id] ?? null;
        $a = $r && $r['status'] !== 'rejected' ? json_decode($r['data_json'], true) : null;
        $m = is_array($a['mask'] ?? null) ? $a['mask'] : null;
        if (!$m) ai_pj_fail(404, 'Máscara não encontrada nesta imagem');
        $out = ['id' => $id, 'revision' => (int)$r['revision'], 'type' => $a['type'], 'encoding' => $m['encoding'], 'size' => $m['size']];
        if (isset($m['counts'])) return $out + ['counts' => $m['counts']];
        if (empty($store['get'])) ai_pj_fail(409, 'O armazenamento MinIO não está configurado (página Storage): não é possível ler a máscara');
        [$b, $k] = explode('/', (string)$m['ref'], 2) + [1 => ''];
        if (!in_array($b, AI_AN_MASK_BUCKETS, true) || $k === '') ai_pj_fail(422, 'Referência da máscara inválida');
        $body = ($store['get'])($b, $k);
        if (!is_string($body)) ai_pj_fail(404, 'A máscara não está no MinIO (' . $m['ref'] . ')');
        if (hash('sha256', $body) !== $m['sha256']) ai_pj_fail(409, 'O ficheiro da máscara no MinIO não corresponde ao SHA-256 da anotação');
        if ($m['encoding'] === 'rle') {
            $j = json_decode($body, true);
            if (!is_array($j['counts'] ?? null)) ai_pj_fail(422, 'Ficheiro RLE inválido');
            return $out + ['counts' => $j['counts']];
        }
        return $out + ['data' => base64_encode($body)];
    }
    case 'as_save': {
        [$S, $it] = ai_as_scope($pdo, $P, $uid, $isAdmin, 'annotate');
        $did = (int)$S['dataset_id'];
        $sha = $it['sha256'];
        $canReview = in_array('review', $S['caps'], true);
        $up = $P['upsert'] ?? []; $rm = $P['remove'] ?? [];
        if (!ai_an_list($up) || !ai_an_list($rm)) ai_pj_fail(422, 'upsert e remove: listas');
        if (count($up) + count($rm) > AI_AS_MAX_CHANGES) ai_pj_fail(422, 'Demasiadas alterações numa gravação (até ' . AI_AS_MAX_CHANGES . ')');
        $cov = $P['coverage'] ?? null;
        if (!$up && !$rm && $cov === null) ai_pj_fail(422, 'Nada para gravar');
        $force = !empty($P['force']);
        $cur = ai_an_current($pdo, $did, $sha);
        $curCov = ai_as_cov($pdo, $did, $sha);
        $state = ai_as_state($cur, $curCov);
        if (!$force && (string)($P['base'] ?? '') !== $state) {   // alguém gravou esta imagem depois de a abrires
            $view = ai_as_view($pdo, $S, $it, $uid, $uname, $deps);
            $st = $pdo->prepare("SELECT user_id, created_at FROM aiimg_as_saves WHERE dataset_id=? AND sha256=? AND user_id<>? ORDER BY id DESC LIMIT 1");
            $st->execute([$did, $sha, $uid]);
            $who = $st->fetch(PDO::FETCH_ASSOC);
            return ['ok' => false, 'conflict' => true, 'message' => 'A imagem foi alterada por ' . ($who ? $uname((int)$who['user_id']) . ' em ' . $who['created_at'] : 'outra pessoa') . ' depois de a abrires'] + $view;
        }
        $W = (int)($P['width'] ?? 0); $H = (int)($P['height'] ?? 0);
        if ($W < 1 || $H < 1) ai_pj_fail(422, 'width/height: dimensões da imagem original (as coordenadas são nesse referencial)');
        $anns = [];
        $sum = ['created' => 0, 'revised' => 0, 'removed' => 0, 'unchanged' => 0, 'coverage' => null];
        $ids = []; $rev = [];
        foreach ($up as $k => $a) {
            if (!is_array($a) || !is_string($a['id'] ?? null)) ai_pj_fail(422, "upsert[$k]: anotação com id");
            if (isset($ids[$a['id']])) ai_pj_fail(422, "upsert[$k]: id repetido");
            $ids[$a['id']] = true;
            $old = $cur[$a['id']] ?? null;
            if ($old && $old['status'] === 'rejected') ai_pj_fail(409, "upsert[$k]: a anotação {$a['id']} foi retirada entretanto");
            $a['image'] = $sha;
            $a['origin'] = 'human';   // o que se desenha no estúdio é humano (uma proposta corrigida fica com derived_from)
            unset($a['model'], $a['confidence'], $a['author'], $a['review'], $a['created_at']);
            $a['status'] = 'pending';
            if ($force) unset($a['revision']);
            $anns[] = $a;
        }
        foreach ($rm as $k => $x) {
            $id = is_array($x) ? ($x['id'] ?? null) : $x;
            if (!is_string($id) || isset($ids[$id])) ai_pj_fail(422, "remove[$k]: id");
            $old = $cur[$id] ?? null;
            if (!$old) ai_pj_fail(409, "remove[$k]: a anotação $id não existe nesta imagem");
            if ($old['status'] === 'rejected') { $sum['unchanged']++; continue; }
            $want = is_array($x) && isset($x['revision']) ? (int)$x['revision'] : null;
            if (!$force && $want !== null && $want !== (int)$old['revision']) ai_pj_fail(409, "remove[$k]: a anotação $id mudou entretanto (revisão {$old['revision']})");
            $data = json_decode($old['data_json'], true);
            $own = $data['origin'] === 'human' && (int)($data['author']['id'] ?? 0) === $uid && $data['status'] === 'pending';
            if (!$own && !$canReview) ai_pj_fail(403, "remove[$k]: só se retiram as próprias anotações por rever; para retirar as de outros é preciso a permissão de rever");
            $ids[$id] = true;
            if (!$own) { $rev[] = ['id' => $id, 'revision' => (int)$old['revision'], 'decision' => 'reject', 'note' => 'Retirada no Annotation Studio']; continue; }   // a autoria fica
            $data['status'] = 'rejected';
            $data['review'] = ['note' => 'Retirada pelo autor no Annotation Studio'];
            unset($data['revision'], $data['created_at']);
            $anns[] = $data;
        }
        if ($rev) { ai_an_api($pdo, 'an_review', 'POST', $uid, $isAdmin, $names, ['dataset_id' => $did, 'items' => $rev], [], $store); $sum['removed'] += count($rev); }
        if ($anns) {
            $r = ai_an_api($pdo, 'an_put', 'POST', $uid, $isAdmin, $names,
                           ['dataset_id' => $did, 'document' => ['format' => AI_AN_FORMAT, 'schema_version' => '1.0', 'image' => ['sha256' => $sha, 'width' => $W, 'height' => $H], 'annotations' => $anns]],
                           [], $store, ['retract_own' => true]);
            foreach ($r['annotations'] as $x) {
                $wasRm = ($cur[$x['id']] ?? null) && in_array($x['id'], array_map(fn($y) => is_array($y) ? ($y['id'] ?? null) : $y, $rm), true);
                if ($x['status'] === 'unchanged') $sum['unchanged']++;
                elseif ($wasRm) $sum['removed']++;
                else $sum[$x['status']]++;
            }
        }
        if ($cov !== null) {
            if (!is_array($cov)) ai_pj_fail(422, 'coverage: object');
            if (($cov['status'] ?? '') === 'empty') {   // "sem objectos" com objectos desenhados é contraditório
                $left = array_filter(ai_an_current($pdo, $did, $sha), fn($r) => $r['status'] !== 'rejected' && !in_array($r['type'], ['classification', 'attributes'], true));
                if ($left) ai_pj_fail(422, 'A imagem ainda tem ' . count($left) . ' anotação(ões) de objectos: retira-as antes de a marcar como «verificada sem objectos»');
            }
            [$norm] = ai_cov_input($cov, ai_on_classes(ai_on_doc_of($S['c']['d'])));   // compara já normalizada (igual à guardada → sem revisão nova)
            if (!$curCov || $norm === null || json_encode($curCov['data']) !== json_encode($norm)) {
                ai_on_api($pdo, 'cov_set', 'POST', $uid, $isAdmin, $names, ['dataset_id' => $did, 'images' => [$sha], 'coverage' => $cov], []);
                $sum['coverage'] = $cov['status'] ?? null;
            }
        }
        if (function_exists('ai_wf_touch') && $sum['created'] + $sum['revised'] + $sum['removed'] + (int)($sum['coverage'] !== null) > 0) ai_wf_touch($pdo, $did, $sha, $uid);   // estado da imagem na tarefa
        $view = ai_as_view($pdo, $S, $it, $uid, $uname, $deps);
        if ($sum['created'] + $sum['revised'] + $sum['removed'] === 0 && $sum['coverage'] === null) return ['ok' => true, 'summary' => $sum] + $view;   // nada mudou: não entra no histórico
        $pdo->prepare("INSERT INTO aiimg_as_saves (dataset_id, sha256, user_id, base, state, forced, summary_json, created_at) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$did, $sha, $uid, is_string($P['base'] ?? null) ? substr($P['base'], 0, 64) : null, $view['state'], $force ? 1 : 0, json_encode($sum), ai_pj_now()]);
        return ['ok' => true, 'summary' => $sum] + $view;
    }
    }
    ai_pj_fail(400, 'Acção desconhecida');
    return [];
}
