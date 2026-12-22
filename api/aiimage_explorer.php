<?php
// api/aiimage_explorer.php — Data Explorer (PK schema 18): pesquisa, filtros, facetas, tags, selecções, comparação de versões,
// subconjuntos e pesquisa por semelhança (embeddings). Inspirado no FiftyOne, sem depender dele.
//
// Regras:
//  - O PK só consulta a base de dados e lê/grava pequenos manifestos no MinIO: nada de imagens nem de cálculo pesado em PHP.
//    Embeddings, índices de semelhança, derivados e processamento em lote correm nos servidores emparelhados (plugins assinados).
//  - Permissões no servidor em cada pedido: ver = `view` no âmbito; tags = `annotate`; enviar para anotação = `annotate`,
//    para revisão = `review`, processamento em lote e índices = `run`; subconjuntos = `edit_refs` no projecto de destino.
//  - As anotações e classes originais nunca se alteram aqui. Um subconjunto é um dataset agregado que lê a origem por
//    referência (sem copiar imagens nem anotações); só de versões publicadas (imutáveis) ou de colecções.
//  - Tags de imagem são etiquetas de trabalho (como as "sample tags" do FiftyOne): do dataset (seguem a imagem em todas as
//    versões) ou da colecção; não fazem parte do manifesto de uma versão publicada.

const AI_EX_ACTIONS = ['ex_query', 'ex_ids', 'ex_item', 'ex_tag', 'ex_compare', 'ex_subset', 'ex_send', 'ex_selections', 'ex_selection',
                       'ex_embed_list', 'ex_embed_create', 'ex_similar'];
const AI_EX_GET = ['ex_query', 'ex_ids', 'ex_item', 'ex_compare', 'ex_selections', 'ex_selection', 'ex_embed_list', 'ex_similar'];
const AI_EX_PAGE = 120;
const AI_EX_PAGE_MAX = 500;
const AI_EX_IDS_MAX = 20000;      // "seleccionar todas as que correspondem"
const AI_EX_SHAS_MAX = 5000;      // lista explícita de imagens num pedido
const AI_EX_SUBSET_MAX = 200000;
const AI_EX_COMPARE_ANN_MAX = 5000;   // acima disto a comparação de anotações fica por fazer (só membros e splits)
const AI_EX_TAG = '/^[\p{L}\p{N}][\p{L}\p{N} _.:\/-]{0,39}$/u';
const AI_EX_COV = ['unlabeled', 'partial', 'complete', 'empty'];
const AI_EX_WF_STATES = ['unlabelled', 'in_progress', 'proposed', 'review', 'approved', 'rejected'];   // = AI_WF_STATES (aiimage_workflow.php)
const AI_EX_REVIEW = ['pending', 'validated', 'rejected'];
const AI_EX_ORIGINS = ['human', 'model', 'import'];
const AI_EX_PURPOSES = ['annotate' => 'annotate', 'review' => 'review', 'batch' => 'run'];
const AI_EX_EMBED_FORMAT = 'pkembed/1';
const AI_EX_EMBED_PLUGIN = 'pkembed.index';
const AI_EX_EMBED_MODEL = '/^[A-Za-z0-9][A-Za-z0-9._\/:-]{0,119}$/';

function ai_ex_schema(PDO $pdo): void {
    if (ai_ds_sqlite($pdo)) {
        foreach ([
            "CREATE TABLE IF NOT EXISTS aiimg_ex_tags (owner_kind TEXT NOT NULL, owner_id INT NOT NULL, sha256 TEXT NOT NULL, tag TEXT NOT NULL, created_by INT NULL, created_at TEXT NOT NULL,
                PRIMARY KEY (owner_kind, owner_id, sha256, tag))",
            "CREATE INDEX IF NOT EXISTS idx_ex_tag ON aiimg_ex_tags (owner_kind, owner_id, tag)",
            "CREATE TABLE IF NOT EXISTS aiimg_ex_selections (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, project_id INT NOT NULL, scope_kind TEXT NOT NULL, scope_id INT NOT NULL,
                dataset_id INT NULL, purpose TEXT NOT NULL, name TEXT NOT NULL, note TEXT NULL, count INT NOT NULL, manifest_key TEXT NULL, job_uuid TEXT NULL, status TEXT NOT NULL,
                created_by INT NULL, created_at TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS aiimg_ex_sel_items (selection_id INT NOT NULL, sha256 TEXT NOT NULL, item_id INT NOT NULL, PRIMARY KEY (selection_id, sha256))",
            "CREATE TABLE IF NOT EXISTS aiimg_ex_embed (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL UNIQUE, project_id INT NOT NULL, scope_kind TEXT NOT NULL, scope_id INT NOT NULL,
                model TEXT NOT NULL, status TEXT NOT NULL, job_uuid TEXT NULL, dims INT NULL, count INT NULL, error TEXT NULL, created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS aiimg_ex_neighbors (embed_id INT NOT NULL, sha256 TEXT NOT NULL, nn_json TEXT NOT NULL, PRIMARY KEY (embed_id, sha256))",
        ] as $q) $pdo->exec($q);
        return;
    }
    $o = "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ex_tags (owner_kind ENUM('dataset','collection') NOT NULL, owner_id INT NOT NULL, sha256 CHAR(64) NOT NULL, tag VARCHAR(40) NOT NULL,
        created_by INT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (owner_kind, owner_id, sha256, tag), INDEX idx_tag (owner_kind, owner_id, tag)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ex_selections (id INT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, project_id INT NOT NULL,
        scope_kind ENUM('version','collection') NOT NULL, scope_id INT NOT NULL, dataset_id INT NULL, purpose ENUM('annotate','review','batch') NOT NULL, name VARCHAR(120) NOT NULL,
        note VARCHAR(500) NULL, count INT NOT NULL, manifest_key VARCHAR(400) NULL, job_uuid CHAR(36) NULL, status ENUM('open','done','cancelled') NOT NULL,
        created_by INT NULL, created_at DATETIME NOT NULL, UNIQUE KEY uk_uuid (uuid), INDEX idx_proj (project_id, purpose, status)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ex_sel_items (selection_id INT NOT NULL, sha256 CHAR(64) NOT NULL, item_id BIGINT NOT NULL, PRIMARY KEY (selection_id, sha256)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ex_embed (id INT AUTO_INCREMENT PRIMARY KEY, uuid CHAR(36) NOT NULL, project_id INT NOT NULL,
        scope_kind ENUM('version','collection') NOT NULL, scope_id INT NOT NULL, model VARCHAR(120) NOT NULL, status ENUM('queued','ready','failed') NOT NULL, job_uuid CHAR(36) NULL,
        dims INT NULL, count INT NULL, error VARCHAR(400) NULL, created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
        UNIQUE KEY uk_uuid (uuid), INDEX idx_scope (scope_kind, scope_id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ex_neighbors (embed_id INT NOT NULL, sha256 CHAR(64) NOT NULL, nn_json TEXT NOT NULL, PRIMARY KEY (embed_id, sha256)) $o");
}

// ── âmbito e filtros ──
function ai_ex_owner(array $S): array { return $S['kind'] === 'version' ? ['dataset', (int)$S['dataset_id']] : ['collection', (int)$S['id']]; }
function ai_ex_is_agg(PDO $pdo, array $S): bool { return $S['kind'] === 'version' && ai_agg_is($pdo, (int)$S['dataset_id']); }
function ai_ex_in(array $v): string { return implode(',', array_fill(0, count($v), '?')); }
function ai_ex_list($v, array $allowed = null, int $max = 200): array {
    if (!is_array($v)) return [];
    $o = [];
    foreach (array_slice($v, 0, $max) as $x) {
        if (is_int($x) || is_string($x)) { $x = is_string($x) ? trim($x) : $x; if ($x !== '' && ($allowed === null || in_array($x, $allowed, true))) $o[] = $x; }
    }
    return array_values(array_unique($o, SORT_REGULAR));
}
function ai_ex_shas($v, int $max = AI_EX_SHAS_MAX): array {
    if (!is_array($v)) return [];
    if (count($v) > $max) ai_pj_fail(422, "Demasiadas imagens num pedido (até $max): usa um filtro");
    $o = [];
    foreach ($v as $s) if (is_string($s) && preg_match('/^[0-9a-f]{64}$/', $s)) $o[$s] = true;
    return array_keys($o);
}
// Filtro do Data Explorer → [FROM … WHERE (alias i = item, m = membro quando é uma versão), argumentos]
function ai_ex_from(PDO $pdo, array $S, array $f, int $uid, bool $isAdmin): array {
    if ($S['kind'] === 'version') { $from = "aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id"; $w = ['m.version_id=?']; $a = [$S['id']]; }
    else { $from = "aiimg_items i"; $w = ['i.collection_id=?']; $a = [$S['id']]; }
    // texto, origem (colecção, campanha, local, datas): o filtro dos datasets
    [$dw, $da] = ai_ds_where(array_intersect_key($f, array_flip(['q', 'campaign', 'site', 'video', 'sequence', 'acq_date', 'date_from', 'date_to'])));
    $w = array_merge($w, $dw); $a = array_merge($a, $da);
    if ($cols = array_map('intval', ai_ex_list($f['collections'] ?? null))) { $w[] = 'i.collection_id IN (' . ai_ex_in($cols) . ')'; $a = array_merge($a, $cols); }
    if ($S['kind'] === 'version' && ($sp = ai_ex_list($f['split'] ?? null, array_keys(AI_DS_SPLITS)))) { $w[] = 'm.split IN (' . ai_ex_in($sp) . ')'; $a = array_merge($a, $sp); }
    if (isset($f['shas'])) { $sh = ai_ex_shas($f['shas']); $w[] = $sh ? 'i.sha256 IN (' . ai_ex_in($sh) . ')' : '1=0'; $a = array_merge($a, $sh); }
    // selecção gravada (enviada para anotação, revisão ou lote): só se o utilizador vê o projecto dela
    if (isset($f['selection'])) {
        $sr = ai_pj_row($pdo, "SELECT project_id FROM aiimg_ex_selections WHERE id=?", [(int)$f['selection']]);
        $spc = $sr ? ai_pj_ctx_or_null($pdo, (int)$sr['project_id'], $uid, $isAdmin) : null;
        if (!$spc || !ai_pj_can($spc, 'view')) ai_pj_fail(404, 'Selecção não encontrada');
        $w[] = 'i.sha256 IN (SELECT x.sha256 FROM aiimg_ex_sel_items x WHERE x.selection_id=?)'; $a[] = (int)$f['selection'];
    }
    // erros de um modelo (página Experiments): {analysis: uuid, kind: any|fp|fn|hard}; só análises da validação deste dataset
    if (isset($f['errors'])) {
        $x = is_array($f['errors']) ? ai_pj_row($pdo, "SELECT id, dataset_id FROM aiimg_xp_analyses WHERE uuid=? AND status='ready' AND split='val'", [(string)($f['errors']['analysis'] ?? '')]) : null;
        if (!$x || $S['kind'] !== 'version' || (int)$x['dataset_id'] !== (int)$S['dataset_id']) ai_pj_fail(404, 'Análise não encontrada neste dataset');
        $k = in_array($f['errors']['kind'] ?? '', ['fp', 'fn', 'hard'], true) ? " AND x.{$f['errors']['kind']}>0" : '';
        $w[] = "i.sha256 IN (SELECT x.sha256 FROM aiimg_xp_items x WHERE x.analysis_id=?$k) AND i.sha256 NOT IN (SELECT ti.sha256 FROM aiimg_ds_members tm JOIN aiimg_items ti ON ti.id=tm.item_id JOIN aiimg_ds_versions tv ON tv.id=tm.version_id WHERE tv.dataset_id=? AND tm.split='test')"; array_push($a, (int)$x['id'], (int)$S['dataset_id']);
    }
    // tags (qualquer das indicadas) / sem tags
    [$ok, $oid] = ai_ex_owner($S);
    if ($tags = ai_ex_list($f['tags'] ?? null)) { $w[] = 'i.sha256 IN (SELECT t.sha256 FROM aiimg_ex_tags t WHERE t.owner_kind=? AND t.owner_id=? AND t.tag IN (' . ai_ex_in($tags) . '))'; $a = array_merge($a, [$ok, $oid], $tags); }
    if (!empty($f['untagged'])) { $w[] = 'i.sha256 NOT IN (SELECT t.sha256 FROM aiimg_ex_tags t WHERE t.owner_kind=? AND t.owner_id=?)'; $a = array_merge($a, [$ok, $oid]); }
    // metadados (variante meta preparada nos servidores): dimensões e formato
    $mw = []; $ma = [];
    foreach (['min_w' => 'width>=?', 'max_w' => 'width<=?', 'min_h' => 'height>=?', 'max_h' => 'height<=?'] as $k => $sql) if (isset($f[$k]) && is_numeric($f[$k])) { $mw[] = "md.$sql"; $ma[] = (int)$f[$k]; }
    if ($fmts = ai_ex_list($f['format'] ?? null)) {
        $or = [];
        foreach ($fmts as $x) if (preg_match('/^[A-Za-z0-9]{2,10}$/', (string)$x)) { $or[] = 'md.info_json LIKE ?'; $ma[] = '%"format":"' . strtoupper((string)$x) . '"%'; }
        if ($or) $mw[] = '(' . implode(' OR ', $or) . ')';
    }
    if ($mw) { $w[] = "i.sha256 IN (SELECT md.src_sha256 FROM aiimg_media md WHERE md.variant='meta' AND md.status='ready' AND " . implode(' AND ', $mw) . ')'; $a = array_merge($a, $ma); }
    // anotações e cobertura (só versões; num agregado as anotações vêm das origens: abrir a versão de origem)
    $annF = array_filter([ai_ex_list($f['classes'] ?? null), ai_ex_list($f['review'] ?? null, AI_EX_REVIEW), ai_ex_list($f['origin'] ?? null, AI_EX_ORIGINS),
                          ai_ex_list($f['cov'] ?? null, AI_EX_COV), ai_ex_list($f['types'] ?? null, array_keys(AI_AN_TYPES))]) || isset($f['annotated']);
    if ($annF) {
        if ($S['kind'] !== 'version') ai_pj_fail(422, 'As colecções não têm anotações: os filtros por anotação são para versões de dataset');
        if (ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'Filtros por anotação ainda não disponíveis em datasets agregados (as anotações estão nas origens): abre a versão de origem');
        $did = (int)$S['dataset_id'];
        $live = "SELECT a.image_sha256 FROM aiimg_annotations a WHERE a.dataset_id=? AND a.is_current=1 AND a.status<>'rejected'";
        if ($cls = array_map('intval', ai_ex_list($f['classes'] ?? null))) { $w[] = "i.sha256 IN ($live AND a.class_id IN (" . ai_ex_in($cls) . '))'; $a = array_merge($a, [$did], $cls); }
        if ($ty = ai_ex_list($f['types'] ?? null, array_keys(AI_AN_TYPES))) { $w[] = "i.sha256 IN ($live AND a.type IN (" . ai_ex_in($ty) . '))'; $a = array_merge($a, [$did], $ty); }
        if ($or = ai_ex_list($f['origin'] ?? null, AI_EX_ORIGINS)) { $w[] = "i.sha256 IN ($live AND a.origin IN (" . ai_ex_in($or) . '))'; $a = array_merge($a, [$did], $or); }
        if ($rv = ai_ex_list($f['review'] ?? null, AI_EX_REVIEW)) {
            $w[] = 'i.sha256 IN (SELECT a.image_sha256 FROM aiimg_annotations a WHERE a.dataset_id=? AND a.is_current=1 AND a.status IN (' . ai_ex_in($rv) . '))'; $a = array_merge($a, [$did], $rv);
        }
        if (isset($f['annotated'])) { $w[] = 'i.sha256 ' . ($f['annotated'] ? '' : 'NOT ') . "IN ($live)"; $a[] = $did; }
        if ($cov = ai_ex_list($f['cov'] ?? null, AI_EX_COV)) {
            // explícita (registo de cobertura) ou implícita: sem registo, "não anotada" sem anotações, "parcial" com anotações — nunca "sem objectos"
            $rec = "SELECT c.image_sha256 FROM aiimg_an_coverage c WHERE c.dataset_id=? AND c.is_current=1";
            $or = []; $oa = [];
            if ($exp = array_values(array_intersect($cov, AI_EX_COV))) { $or[] = "i.sha256 IN ($rec AND c.status IN (" . ai_ex_in($exp) . '))'; $oa = array_merge($oa, [$did], $exp); }
            if (in_array('unlabeled', $cov, true)) { $or[] = "(i.sha256 NOT IN ($rec) AND i.sha256 NOT IN ($live))"; $oa = array_merge($oa, [$did, $did]); }
            if (in_array('partial', $cov, true)) { $or[] = "(i.sha256 NOT IN ($rec) AND i.sha256 IN ($live))"; $oa = array_merge($oa, [$did, $did]); }
            $w[] = '(' . implode(' OR ', $or) . ')'; $a = array_merge($a, $oa);
        }
    }
    // fluxo de anotação/revisão (aiimage_workflow.php): tarefa, estado e quem tem a imagem — só tarefas abertas do dataset
    $wfS = ai_ex_list($f['wf_state'] ?? null, AI_EX_WF_STATES);
    if (isset($f['wf_task']) || $wfS || isset($f['wf_assignee'])) {
        if ($S['kind'] !== 'version') ai_pj_fail(422, 'As colecções não têm tarefas: os filtros do fluxo são para versões de dataset');
        $sub = "SELECT w.sha256 FROM aiimg_wf_items w JOIN aiimg_wf_tasks wt ON wt.id=w.task_id WHERE w.dataset_id=? AND wt.status='open'"; $sa = [(int)$S['dataset_id']];
        if (isset($f['wf_task'])) { $sub .= ' AND w.task_id=?'; $sa[] = (int)$f['wf_task']; }
        if ($wfS) { $sub .= ' AND w.state IN (' . ai_ex_in($wfS) . ')'; $sa = array_merge($sa, $wfS); }
        if (isset($f['wf_assignee'])) {
            if ($f['wf_assignee'] === 'none') $sub .= ' AND w.assignee_id IS NULL';
            else { $sub .= ' AND w.assignee_id=?'; $sa[] = $f['wf_assignee'] === 'me' ? $uid : (int)$f['wf_assignee']; }
        }
        $w[] = "i.sha256 IN ($sub)"; $a = array_merge($a, $sa);
    }
    if (isset($f['wf_none'])) {   // imagens que não estão em nenhuma tarefa aberta
        if ($S['kind'] !== 'version') ai_pj_fail(422, 'As colecções não têm tarefas');
        $w[] = "i.sha256 NOT IN (SELECT w.sha256 FROM aiimg_wf_items w JOIN aiimg_wf_tasks wt ON wt.id=w.task_id WHERE w.dataset_id=? AND wt.status='open')"; $a[] = (int)$S['dataset_id'];
    }
    // presença noutra versão (comparação): a outra versão também tem de ser visível
    foreach (['in_version' => 'IN', 'not_in_version' => 'NOT IN'] as $k => $op) {
        if (empty($f[$k])) continue;
        $o = ai_ds_version_ctx($pdo, (int)$f[$k], $uid, $isAdmin);
        $w[] = "i.sha256 $op (SELECT i2.sha256 FROM aiimg_ds_members m2 JOIN aiimg_items i2 ON i2.id=m2.item_id WHERE m2.version_id=?)"; $a[] = (int)$o['v']['id'];
    }
    // semelhança: vizinhos pré-calculados num servidor (índice de embeddings pronto)
    if (!empty($f['similar']) && is_array($f['similar'])) {
        $nn = ai_ex_neighbors($pdo, $S, (int)($f['similar']['index_id'] ?? 0), (string)($f['similar']['sha256'] ?? ''), (int)($f['similar']['k'] ?? 50), $uid, $isAdmin);
        $sh = array_column($nn, 'sha256');
        $w[] = $sh ? 'i.sha256 IN (' . ai_ex_in($sh) . ')' : '1=0'; $a = array_merge($a, $sh);
    }
    return ["$from WHERE " . implode(' AND ', $w), $a];
}
function ai_ex_count(PDO $pdo, string $fw, array $a): int { $st = $pdo->prepare("SELECT COUNT(*) FROM $fw"); $st->execute($a); return (int)$st->fetchColumn(); }
// Facetas (contagens no conjunto filtrado), como a barra lateral do FiftyOne
function ai_ex_facets(PDO $pdo, array $S, string $fw, array $a): array {
    $q = function (string $sql, array $args) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($args); return $st->fetchAll(PDO::FETCH_ASSOC); };
    $o = ['total' => ai_ex_count($pdo, $fw, $a)];
    $o['collections'] = array_map(fn($r) => ['id' => (int)$r['k'], 'name' => $r['name'], 'n' => (int)$r['n']],
        $q("SELECT i.collection_id AS k, c.name, COUNT(*) AS n FROM $fw GROUP BY i.collection_id, c.name ORDER BY n DESC LIMIT 50",
           $a) ?: []);
    if ($S['kind'] === 'version') $o['split'] = array_column($q("SELECT m.split AS k, COUNT(*) AS n FROM $fw GROUP BY m.split", $a), 'n', 'k');
    [$ok, $oid] = ai_ex_owner($S);
    $o['tags'] = array_column($q("SELECT t.tag AS k, COUNT(*) AS n FROM aiimg_ex_tags t WHERE t.owner_kind=? AND t.owner_id=? AND t.sha256 IN (SELECT i.sha256 FROM $fw) GROUP BY t.tag ORDER BY n DESC LIMIT 100",
                                    array_merge([$ok, $oid], $a)), 'n', 'k');
    foreach (['campaign', 'site'] as $k) $o[$k] = array_column($q("SELECT i.$k AS k, COUNT(*) AS n FROM $fw AND i.$k IS NOT NULL GROUP BY i.$k ORDER BY n DESC LIMIT 30", $a), 'n', 'k');
    if ($S['kind'] === 'version' && !ai_ex_is_agg($pdo, $S)) {
        $did = (int)$S['dataset_id'];
        $sub = "SELECT i.sha256 FROM $fw";
        $live = "a.dataset_id=? AND a.is_current=1 AND a.status<>'rejected' AND a.image_sha256 IN ($sub)";
        $o['classes'] = array_map(fn($r) => ['id' => $r['k'] === null ? null : (int)$r['k'], 'images' => (int)$r['n'], 'objects' => (int)$r['o']],
                                  $q("SELECT a.class_id AS k, COUNT(DISTINCT a.image_sha256) AS n, COUNT(*) AS o FROM aiimg_annotations a WHERE $live AND a.class_id IS NOT NULL GROUP BY a.class_id ORDER BY n DESC", array_merge([$did], $a)));
        $o['types'] = array_column($q("SELECT a.type AS k, COUNT(*) AS n FROM aiimg_annotations a WHERE $live GROUP BY a.type", array_merge([$did], $a)), 'n', 'k');
        $o['origin'] = array_column($q("SELECT a.origin AS k, COUNT(DISTINCT a.image_sha256) AS n FROM aiimg_annotations a WHERE $live GROUP BY a.origin", array_merge([$did], $a)), 'n', 'k');
        $o['review'] = array_column($q("SELECT a.status AS k, COUNT(DISTINCT a.image_sha256) AS n FROM aiimg_annotations a WHERE a.dataset_id=? AND a.is_current=1 AND a.image_sha256 IN ($sub) GROUP BY a.status", array_merge([$did], $a)), 'n', 'k');
        $exp = array_column($q("SELECT c.status AS k, COUNT(*) AS n FROM aiimg_an_coverage c WHERE c.dataset_id=? AND c.is_current=1 AND c.image_sha256 IN ($sub) GROUP BY c.status", array_merge([$did], $a)), 'n', 'k');
        $withRec = array_sum($exp);
        $annNoRec = (int)($q("SELECT COUNT(DISTINCT a.image_sha256) AS n FROM aiimg_annotations a WHERE $live AND a.image_sha256 NOT IN (SELECT c.image_sha256 FROM aiimg_an_coverage c WHERE c.dataset_id=? AND c.is_current=1)",
                             array_merge([$did], $a, [$did]))[0]['n'] ?? 0);
        $distinct = (int)($q("SELECT COUNT(DISTINCT i.sha256) AS n FROM $fw", $a)[0]['n'] ?? 0);
        $o['cov'] = ['unlabeled' => max(0, $distinct - $withRec - $annNoRec) + (int)($exp['unlabeled'] ?? 0), 'partial' => $annNoRec + (int)($exp['partial'] ?? 0),
                     'complete' => (int)($exp['complete'] ?? 0), 'empty' => (int)($exp['empty'] ?? 0)];
    }
    return $o;
}
function ai_ex_fw_coll(string $fw): string {   // as facetas por colecção precisam do nome: junta a colecção
    return preg_replace('/^(aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id|aiimg_items i)/', '$1 JOIN aiimg_collections c ON c.id=i.collection_id', $fw, 1);
}

// ── tags, classes e cobertura por imagem (para os cartões da grelha) ──
function ai_ex_tags_of(PDO $pdo, array $S, array $shas): array {
    if (!$shas) return [];
    [$ok, $oid] = ai_ex_owner($S);
    $o = [];
    foreach (array_chunk($shas, 400) as $ch) {
        $st = $pdo->prepare("SELECT sha256, tag FROM aiimg_ex_tags WHERE owner_kind=? AND owner_id=? AND sha256 IN (" . ai_ex_in($ch) . ") ORDER BY tag");
        $st->execute(array_merge([$ok, $oid], $ch));
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) $o[$r['sha256']][] = $r['tag'];
    }
    return $o;
}
function ai_ex_ann_summary(PDO $pdo, array $S, array $shas): array {
    if ($S['kind'] !== 'version' || !$shas || ai_ex_is_agg($pdo, $S)) return [];
    $did = (int)$S['dataset_id'];
    $o = [];
    foreach (array_chunk($shas, 400) as $ch) {
        $st = $pdo->prepare("SELECT image_sha256 AS s, class_id, type, status, COUNT(*) AS n FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND image_sha256 IN (" . ai_ex_in($ch) . ") GROUP BY image_sha256, class_id, type, status");
        $st->execute(array_merge([$did], $ch));
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $x = &$o[$r['s']];
            $x['n'] = ($x['n'] ?? 0) + ($r['status'] !== 'rejected' ? (int)$r['n'] : 0);
            if ($r['status'] !== 'rejected' && $r['class_id'] !== null) $x['classes'][(int)$r['class_id']] = ($x['classes'][(int)$r['class_id']] ?? 0) + (int)$r['n'];
            $x['review'][$r['status']] = ($x['review'][$r['status']] ?? 0) + (int)$r['n'];
            $x['types'][$r['type']] = true;
            unset($x);
        }
        $st = $pdo->prepare("SELECT image_sha256 AS s, status FROM aiimg_an_coverage WHERE dataset_id=? AND is_current=1 AND image_sha256 IN (" . ai_ex_in($ch) . ")");
        $st->execute(array_merge([$did], $ch));
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) $o[$r['s']]['cov'] = $r['status'];
    }
    foreach ($o as $s => $x) $o[$s] = ['n' => $x['n'] ?? 0, 'classes' => (object)($x['classes'] ?? []), 'review' => (object)($x['review'] ?? []), 'types' => array_keys($x['types'] ?? []),
                                      'cov' => $x['cov'] ?? (($x['n'] ?? 0) ? 'partial' : 'unlabeled'), 'cov_explicit' => isset($x['cov'])];
    return $o;
}
// Selecção do pedido: lista explícita (shas) ou "todas as que correspondem ao filtro" → [linhas {id, sha256}]
function ai_ex_pick(PDO $pdo, array $S, array $in, int $uid, bool $isAdmin, int $max): array {
    $f = is_array($in['filter'] ?? null) ? $in['filter'] : [];
    if (isset($in['shas'])) $f['shas'] = $in['shas'];
    elseif (empty($in['all'])) ai_pj_fail(422, 'Indica as imagens (shas) ou all = true com o filtro');
    [$fw, $a] = ai_ex_from($pdo, $S, $f, $uid, $isAdmin);
    $st = $pdo->prepare("SELECT i.id, i.sha256, i.size, i.name FROM $fw ORDER BY i.id LIMIT " . ($max + 1));
    $st->execute($a);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) > $max) ai_pj_fail(422, "Demasiadas imagens (até $max): restringe o filtro");
    $seen = [];
    return array_values(array_filter($rows, function ($r) use (&$seen) { if (isset($seen[$r['sha256']])) return false; return $seen[$r['sha256']] = true; }));
}
function ai_ex_sel_public(array $r, callable $uname): array {
    return ['id' => (int)$r['id'], 'uuid' => $r['uuid'], 'project_id' => (int)$r['project_id'], 'scope' => ['kind' => $r['scope_kind'], 'id' => (int)$r['scope_id']],
            'dataset_id' => $r['dataset_id'] !== null ? (int)$r['dataset_id'] : null, 'purpose' => $r['purpose'], 'name' => $r['name'], 'note' => $r['note'], 'count' => (int)$r['count'],
            'manifest' => $r['manifest_key'], 'job_uuid' => $r['job_uuid'], 'status' => $r['status'], 'created_by' => $uname((int)$r['created_by']), 'created_at' => $r['created_at']];
}

// ── comparação entre versões ──
function ai_ex_members(PDO $pdo, int $vid): array {
    $st = $pdo->prepare("SELECT i.sha256, MIN(m.split) AS split FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? GROUP BY i.sha256");
    $st->execute([$vid]);
    return array_column($st->fetchAll(PDO::FETCH_ASSOC), 'split', 'sha256');
}
// Impressão digital das anotações de cada imagem numa versão (como a versão as vê: actuais, ou o instante de um agregado publicado)
function ai_ex_ann_prints(PDO $pdo, array $c, array $shas): array {
    $o = [];
    if (!$shas) return $o;
    foreach (ai_cov_lines($pdo, $c, ['pending', 'validated'], true, $shas) as [$sha, $doc, $line]) {
        $L = [];
        foreach ($doc['annotations'] ?? [] as $an) { $x = $an; unset($x['id'], $x['review'], $x['created_at'], $x['updated_at'], $x['author'], $x['ext']); $L[] = ai_ds_json($x); }
        sort($L);
        $o[$sha] = [hash('sha256', implode("\n", $L)), count($L)];
    }
    return $o;
}

// ── embeddings e semelhança (o cálculo é dos servidores; o PK guarda só os vizinhos já calculados) ──
function ai_ex_embed_row(PDO $pdo, int $id): ?array { return ai_pj_row($pdo, "SELECT * FROM aiimg_ex_embed WHERE id=?", [$id]); }
function ai_ex_embed_public(array $r): array {
    return ['id' => (int)$r['id'], 'model' => $r['model'], 'status' => $r['status'], 'job_uuid' => $r['job_uuid'], 'dims' => $r['dims'] !== null ? (int)$r['dims'] : null,
            'count' => $r['count'] !== null ? (int)$r['count'] : null, 'error' => $r['error'], 'created_at' => $r['created_at'], 'updated_at' => $r['updated_at']];
}
// Tarefas de índice que terminaram: importa out/index.json + out/neighbors.jsonl (em stream) → aiimg_ex_neighbors
function ai_ex_embed_sync(PDO $pdo, array $deps, array $rows): void {
    if (empty($deps['job_status']) || empty($deps['lines'])) return;
    $now = ai_pj_now();
    foreach ($rows as $r) {
        if ($r['status'] !== 'queued' || !$r['job_uuid']) continue;
        $js = ($deps['job_status'])($r['job_uuid']);
        if (in_array($js, ['queued', 'assigned', 'running', 'interrupted'], true)) continue;
        $u = $r['uuid'];
        $meta = null;
        $ins = $pdo->prepare((ai_ds_sqlite($pdo) ? 'INSERT OR REPLACE' : 'REPLACE') . " INTO aiimg_ex_neighbors (embed_id, sha256, nn_json) VALUES (?,?,?)");
        $n = 0;
        $res = $js === 'completed' ? ($deps['lines'])('ai-derived', "embeddings/$u/out/neighbors.jsonl", function (array $l) use ($ins, $r, &$n, &$meta) {
            if (isset($l['format'])) { $meta = $l; return; }   // 1.ª linha: {format, model, dims, count}
            if (!is_string($l['sha256'] ?? null) || !preg_match('/^[0-9a-f]{64}$/', $l['sha256']) || !is_array($l['nn'] ?? null)) return;
            $nn = [];
            foreach (array_slice($l['nn'], 0, 100) as $x) if (is_array($x) && is_string($x[0] ?? null) && preg_match('/^[0-9a-f]{64}$/', $x[0]) && is_numeric($x[1] ?? null)) $nn[] = [$x[0], round((float)$x[1], 5)];
            $ins->execute([(int)$r['id'], $l['sha256'], ai_ds_json($nn)]);
            $n++;
        }) : false;
        $ok = $res === true && $n > 0 && ($meta['format'] ?? '') === AI_EX_EMBED_FORMAT;
        $pdo->prepare("UPDATE aiimg_ex_embed SET status=?, dims=?, count=?, error=?, updated_at=? WHERE id=?")
            ->execute([$ok ? 'ready' : 'failed', $ok ? (int)($meta['dims'] ?? 0) : null, $ok ? $n : null,
                       $ok ? null : mb_substr($js === null ? 'a tarefa já não existe' : ($js !== 'completed' ? "a tarefa terminou ($js)" : (is_string($res) ? 'resultado ilegível: ' . $res : 'resultado sem vizinhos ou noutro formato')), 0, 400),
                       $now, (int)$r['id']]);
    }
}
function ai_ex_neighbors(PDO $pdo, array $S, int $eid, string $sha, int $k, int $uid, bool $isAdmin): array {
    $e = ai_ex_embed_row($pdo, $eid);
    if (!$e || $e['scope_kind'] !== $S['kind'] || (int)$e['scope_id'] !== (int)$S['id']) ai_pj_fail(404, 'Índice de semelhança não encontrado neste âmbito');
    if ($e['status'] !== 'ready') ai_pj_fail(409, 'O índice de semelhança ainda não está pronto');
    if (!preg_match('/^[0-9a-f]{64}$/', $sha)) ai_pj_fail(422, 'sha256 da imagem de referência');
    $r = ai_pj_row($pdo, "SELECT nn_json FROM aiimg_ex_neighbors WHERE embed_id=? AND sha256=?", [$eid, $sha]);
    if (!$r) ai_pj_fail(404, 'Esta imagem não está no índice (índice anterior a ela?): recalcula o índice');
    $nn = json_decode($r['nn_json'], true) ?: [];
    return array_map(fn($x) => ['sha256' => $x[0], 'score' => $x[1]], array_slice($nn, 0, max(1, min(100, $k))));
}

function ai_ex_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps = []): array {
    if (!in_array($action, AI_EX_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = in_array($action, AI_EX_GET, true) ? $get : $in;
    $uname = fn(int $u) => $names[$u] ?? ($u ? "user$u" : '');
    $filter = function (array $P): array {
        $f = $P['filter'] ?? ($P['f'] ?? []);
        if (is_string($f)) $f = $f === '' ? [] : json_decode($f, true);
        if (!is_array($f)) ai_pj_fail(422, 'filter: objecto JSON');
        return $f;
    };
    switch ($action) {
    case 'ex_query': {   // ?version_id|collection_id&f=<json>&after&limit&facets=1
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        $f = $filter($P);
        [$fw, $a] = ai_ex_from($pdo, $S, $f, $uid, $isAdmin);
        $limit = max(1, min(AI_EX_PAGE_MAX, (int)($P['limit'] ?? AI_EX_PAGE)));
        $after = max(0, (int)($P['after'] ?? 0));
        $st = $pdo->prepare("SELECT i.id, i.sha256, i.size, i.name, i.collection_id, i.campaign, i.site, i.acq_date, " . ($S['kind'] === 'version' ? 'm.split' : 'NULL AS split')
                          . " FROM $fw AND i.id>? ORDER BY i.id LIMIT " . ($limit + 1));
        $st->execute(array_merge($a, [$after]));
        $items = $st->fetchAll(PDO::FETCH_ASSOC);
        $next = null;
        if (count($items) > $limit) { array_pop($items); $next = (int)end($items)['id']; }
        $shas = array_values(array_unique(array_column($items, 'sha256')));
        $pub = ai_md_items_public($pdo, $S, $items, $deps, ['thumb', 'preview', 'meta']);   // a máscara (ler anotações) só no visualizador
        $tags = ai_ex_tags_of($pdo, $S, $shas);
        $ann = ai_ex_ann_summary($pdo, $S, $shas);
        $wf = $S['kind'] === 'version' && !ai_ex_is_agg($pdo, $S) && function_exists('ai_wf_item_map') ? ai_wf_item_map($pdo, (int)$S['dataset_id'], $shas, $uname) : [];
        foreach ($pub as $k => $it) {
            $src = $items[$k];
            $pub[$k] += ['collection_id' => (int)$src['collection_id'], 'campaign' => $src['campaign'], 'site' => $src['site'], 'acq_date' => $src['acq_date'],
                         'tags' => $tags[$it['sha256']] ?? [], 'wf' => $wf[$it['sha256']] ?? null, 'ann' => $ann[$it['sha256']] ?? ($S['kind'] === 'version' && !ai_ex_is_agg($pdo, $S) ? ['n' => 0, 'classes' => (object)[], 'review' => (object)[], 'types' => [], 'cov' => 'unlabeled', 'cov_explicit' => false] : null)];
        }
        $out = ['items' => $pub, 'next' => $next, 'limit' => $limit];
        if ($after === 0 || !empty($P['facets'])) {
            $out['facets'] = ai_ex_facets($pdo, $S, ai_ex_fw_coll($fw), $a);
            if ($S['kind'] === 'version' && !ai_ex_is_agg($pdo, $S) && function_exists('ai_wf_facet')) $out['facets']['wf'] = ai_wf_facet($pdo, $fw, $a, (int)$S['dataset_id']);
            $out['total'] = $out['facets']['total'];
            $classes = $S['kind'] === 'version' ? (ai_an_classes($S['c']['d']) ?? []) : [];
            $ont = json_decode((string)($S['kind'] === 'version' ? $S['c']['d']['ontology_json'] : ''), true);
            $out['scope'] = ['kind' => $S['kind'], 'id' => $S['id'], 'name' => $S['name'], 'modality' => $S['modality'], 'dataset_id' => $S['dataset_id'], 'project_id' => $S['project_id'],
                             'aggregate' => ai_ex_is_agg($pdo, $S), 'status' => $S['kind'] === 'version' ? $S['c']['v']['status'] : null,
                             'caps' => array_values(array_intersect(['annotate', 'review', 'run', 'edit_refs'], $S['caps'])),
                             'classes' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'color' => $c['color'] ?? null], is_array($ont['classes'] ?? null) ? $ont['classes'] : []),
                             'class_names' => $classes ?: (object)[]];
            if ($S['kind'] === 'version') {
                $st = $pdo->prepare("SELECT id, number, status, item_count FROM aiimg_ds_versions WHERE dataset_id=? ORDER BY number IS NULL, number DESC");
                $st->execute([(int)$S['dataset_id']]);
                $out['scope']['versions'] = array_map(fn($v) => ['id' => (int)$v['id'], 'number' => $v['number'] === null ? null : (int)$v['number'], 'status' => $v['status'],
                                                                 'items' => $v['item_count'] === null ? null : (int)$v['item_count']], $st->fetchAll(PDO::FETCH_ASSOC));
            }
        }
        return $out;
    }
    case 'ex_ids': {   // "seleccionar todas": ids e sha256 do conjunto filtrado (até AI_EX_IDS_MAX)
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        $rows = ai_ex_pick($pdo, $S, ['filter' => $filter($P), 'all' => true], $uid, $isAdmin, AI_EX_IDS_MAX);
        return ['ids' => array_map('intval', array_column($rows, 'id')), 'shas' => array_column($rows, 'sha256'), 'count' => count($rows)];
    }
    case 'ex_item': {   // ?version_id|collection_id&sha256 → anotações (como a versão as vê), cobertura, metadados, tags, variantes
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        $sha = (string)($P['sha256'] ?? '');
        if (!preg_match('/^[0-9a-f]{64}$/', $sha)) ai_pj_fail(422, 'sha256');
        [$fw, $a] = ai_ex_from($pdo, $S, ['shas' => [$sha]], $uid, $isAdmin);
        $st = $pdo->prepare("SELECT i.id, i.sha256, i.size, i.name, i.collection_id, i.campaign, i.site, i.acq_date, i.video, i.sequence, i.frame, i.meta_json, "
                          . ($S['kind'] === 'version' ? 'm.split' : 'NULL AS split') . " FROM $fw ORDER BY i.id LIMIT 1");
        $st->execute($a);
        $it = $st->fetch(PDO::FETCH_ASSOC);
        if (!$it) ai_pj_fail(404, 'Imagem não encontrada neste âmbito');
        $pub = ai_md_items_public($pdo, $S, [$it], $deps, array_keys(AI_MD_VARIANTS))[0];
        $doc = $line = null;
        if ($S['kind'] === 'version') foreach (ai_cov_lines($pdo, $S['c'], ['pending', 'validated'], true, [$sha]) as [$s, $d, $l]) { $doc = $d; $line = $l; }
        $cname = ai_pj_row($pdo, "SELECT name FROM aiimg_collections WHERE id=?", [(int)$it['collection_id']])['name'] ?? '';
        return $pub + ['collection' => ['id' => (int)$it['collection_id'], 'name' => $cname], 'campaign' => $it['campaign'], 'site' => $it['site'], 'acq_date' => $it['acq_date'],
                       'video' => $it['video'], 'sequence' => $it['sequence'], 'frame' => $it['frame'] !== null ? (int)$it['frame'] : null,
                       'item_meta' => json_decode((string)$it['meta_json'], true) ?: (object)[], 'tags' => ai_ex_tags_of($pdo, $S, [$sha])[$sha] ?? [],
                       'annotations' => $doc['annotations'] ?? [], 'coverage' => $line['coverage'] ?? ($line ? array_diff_key($line, ['sha256' => 1]) : null)];
    }
    case 'ex_tag': {   // {scope, shas | all+filter, add[], remove[]}
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        ai_md_need($pdo, $S, 'annotate', $uid, 'ex_tag');
        $add = []; $rem = [];
        foreach ([['add', &$add], ['remove', &$rem]] as [$k, &$dst]) foreach ((array)($P[$k] ?? []) as $t) {
            $t = is_string($t) ? trim($t) : '';
            if (!preg_match(AI_EX_TAG, $t)) ai_pj_fail(422, 'Tag inválida: letras, números, espaço, _ . : / - (até 40)');
            $dst[$t] = true;
        }
        unset($dst);
        if (!$add && !$rem) ai_pj_fail(422, 'Indica tags a acrescentar (add) ou a retirar (remove)');
        $rows = ai_ex_pick($pdo, $S, $P, $uid, $isAdmin, AI_EX_IDS_MAX);
        [$ok, $oid] = ai_ex_owner($S);
        $now = ai_pj_now();
        $ins = $pdo->prepare(ai_ds_ignore($pdo) . " INTO aiimg_ex_tags (owner_kind, owner_id, sha256, tag, created_by, created_at) VALUES (?,?,?,?,?,?)");
        $del = $pdo->prepare("DELETE FROM aiimg_ex_tags WHERE owner_kind=? AND owner_id=? AND sha256=? AND tag=?");
        $na = $nr = 0;
        $pdo->beginTransaction();
        foreach ($rows as $r) {
            foreach (array_keys($add) as $t) { $ins->execute([$ok, $oid, $r['sha256'], $t, $uid, $now]); $na += $ins->rowCount(); }
            foreach (array_keys($rem) as $t) { $del->execute([$ok, $oid, $r['sha256'], $t]); $nr += $del->rowCount(); }
        }
        $pdo->commit();
        ai_pj_audit($pdo, $uid, $S['project_id'], 'explorer.tag', $S['kind'] . ':' . $S['id'], ['images' => count($rows), 'add' => array_keys($add), 'remove' => array_keys($rem)]);
        return ['ok' => true, 'images' => count($rows), 'added' => $na, 'removed' => $nr];
    }
    case 'ex_compare': {   // ?a=<versão>&b=<versão> (qualquer par de versões que o utilizador veja; imagens pelo SHA-256)
        $A = ai_ds_version_ctx($pdo, (int)($P['a'] ?? 0), $uid, $isAdmin);
        $B = ai_ds_version_ctx($pdo, (int)($P['b'] ?? 0), $uid, $isAdmin);
        $ma = ai_ex_members($pdo, (int)$A['v']['id']); $mb = ai_ex_members($pdo, (int)$B['v']['id']);
        $added = array_keys(array_diff_key($mb, $ma)); $removed = array_keys(array_diff_key($ma, $mb));
        $common = array_keys(array_intersect_key($ma, $mb));
        $split = [];
        foreach ($common as $s) if ($ma[$s] !== $mb[$s]) $split[] = $s;
        $moves = [];
        foreach ($split as $s) $moves[$ma[$s] . '→' . $mb[$s]] = ($moves[$ma[$s] . '→' . $mb[$s]] ?? 0) + 1;
        $sameAnn = $A['id'] === $B['id'] && !ai_agg_is($pdo, $A['id']);
        $ann = null; $annNote = null;
        if ($sameAnn) $annNote = 'As anotações pertencem ao dataset (não à versão): as duas versões vêem as mesmas.';
        elseif (count($common) > AI_EX_COMPARE_ANN_MAX) $annNote = 'Demasiadas imagens em comum para comparar anotações aqui (até ' . AI_EX_COMPARE_ANN_MAX . '): filtra e compara um subconjunto.';
        else {
            $pa = ai_ex_ann_prints($pdo, $A, $common); $pb = ai_ex_ann_prints($pdo, $B, $common);
            $ann = [];
            foreach ($common as $s) if (($pa[$s][0] ?? null) !== ($pb[$s][0] ?? null)) $ann[] = $s;
        }
        $lab = fn($c) => $c['d']['name'] . ($c['v']['number'] !== null ? ' v' . $c['v']['number'] : ' (trabalho)');
        $cut = fn(array $x) => array_slice($x, 0, AI_EX_SHAS_MAX);
        return ['a' => ['id' => (int)$A['v']['id'], 'name' => $lab($A), 'items' => count($ma)], 'b' => ['id' => (int)$B['v']['id'], 'name' => $lab($B), 'items' => count($mb)],
                'counts' => ['added' => count($added), 'removed' => count($removed), 'common' => count($common), 'split_changed' => count($split), 'ann_changed' => $ann === null ? null : count($ann)],
                'split_moves' => $moves, 'ann_note' => $annNote,
                'shas' => ['added' => $cut($added), 'removed' => $cut($removed), 'split_changed' => $cut($split), 'ann_changed' => $ann === null ? null : $cut($ann)]];
    }
    case 'ex_subset': {   // {version_id (publicada)|collection_id, shas | all+filter, name, description?, project_id?, split?: keep|none|train|val|test}
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        if ($S['kind'] === 'version' && $S['c']['v']['status'] !== 'published')
            ai_pj_fail(409, 'Subconjuntos só de versões publicadas (imutáveis) ou de colecções: o subconjunto lê a origem por referência, com as anotações dela. Publica primeiro a versão.');
        if (ai_ex_is_agg($pdo, $S)) ai_pj_fail(409, 'A origem é um agregado: cria o subconjunto a partir das versões de origem');
        $rows = ai_ex_pick($pdo, $S, $P, $uid, $isAdmin, AI_EX_SUBSET_MAX);
        if (!$rows) ai_pj_fail(422, 'Nenhuma imagem seleccionada');
        $pid = (int)($P['project_id'] ?? 0) ?: $S['project_id'];
        $ont = $S['kind'] === 'version' ? (json_decode((string)$S['c']['d']['ontology_json'], true) ?: null) : null;
        $mod = $S['modality'];
        $r = ai_on_api($pdo, 'agg_create', 'POST', $uid, $isAdmin, $names, ['project_id' => $pid, 'name' => (string)($P['name'] ?? ''), 'modality' => $mod,
                       'description' => trim((string)($P['description'] ?? '')) ?: ('Subconjunto de ' . $S['name'] . ' (' . count($rows) . ' imagens), criado no Data Explorer')] + ($ont ? ['ontology' => $ont] : []), []);
        $did = (int)$r['id'];
        $added = 0;
        foreach (array_chunk(array_map('intval', array_column($rows, 'id')), 5000) as $ids) {
            $x = ai_on_api($pdo, 'agg_source_add', 'POST', $uid, $isAdmin, $names, ['dataset_id' => $did, 'split' => (string)($P['split'] ?? 'keep'), 'filter' => ['item_ids' => $ids]]
                           + ($S['kind'] === 'version' ? ['source_version_id' => $S['id']] : ['collection_id' => $S['id']]), []);
            $added += (int)($x['added'] ?? 0);
        }
        ai_pj_audit($pdo, $uid, $pid, 'explorer.subset', "dataset:$did", ['from' => $S['kind'] . ':' . $S['id'], 'images' => count($rows)]);
        $dv = ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? AND status='draft'", [$did]);
        return ['ok' => true, 'dataset_id' => $did, 'version_id' => $dv ? (int)$dv['id'] : null, 'images' => count($rows), 'added' => $added];
    }
    case 'ex_send': {   // {scope, shas | all+filter, purpose: annotate|review|batch, name, note?, plugin?, params?, server_id?}
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        $purpose = (string)($P['purpose'] ?? '');
        if (!isset(AI_EX_PURPOSES[$purpose])) ai_pj_fail(422, 'purpose: annotate, review ou batch');
        if ($purpose !== 'batch' && $S['kind'] !== 'version') ai_pj_fail(422, 'Anotação e revisão são de versões de dataset (as anotações pertencem a um dataset)');
        ai_md_need($pdo, $S, AI_EX_PURPOSES[$purpose], $uid, 'ex_send');
        $rows = ai_ex_pick($pdo, $S, $P, $uid, $isAdmin, AI_EX_IDS_MAX);
        if (!$rows) ai_pj_fail(422, 'Nenhuma imagem seleccionada');
        if ($purpose === 'batch' && ($P['plugin'] ?? '') === 'pkmedia.prepare' && count($rows) > 1000) ai_pj_fail(422, 'Preparar imagens: até 1000 de cada vez (para todo o âmbito usa «Preparar imagens»)');
        $name = ai_pj_text($P['name'] ?? '', 120) ?: (['annotate' => 'Anotar', 'review' => 'Rever', 'batch' => 'Lote'][$purpose] . ': ' . count($rows) . ' imagens de ' . $S['name']);
        $note = ai_pj_text($P['note'] ?? '', 500);
        $uuid = ai_io_uuid();
        $now = ai_pj_now();
        // manifesto da selecção no MinIO (o mesmo formato dos outros pedidos: o agente transfere os originais com a cache local)
        $man = '';
        foreach ($rows as $r) $man .= ai_ds_json(['path' => $r['sha256'], 'sha256' => $r['sha256'], 'size' => (int)$r['size'], 'name' => $r['name']]) . "\n";
        $key = "selections/$uuid.jsonl";
        if (empty($deps['store']['put'])) ai_pj_fail(409, 'Armazenamento (MinIO) não configurado: não se pode gravar a selecção');
        if ($e = ($deps['store']['put'])('ai-datasets', $key, $man, hash('sha256', $man), 'application/x-ndjson')) ai_pj_fail(502, "MinIO (ai-datasets/$key): $e");
        $job = null; $warning = null;
        if ($purpose === 'batch') {
            $plugin = (string)($P['plugin'] ?? '');
            if ($plugin === 'pkmedia.prepare') {   // derivados: pelo caminho próprio (cache, receitas)
                $r = ai_md_api($pdo, 'md_prepare', 'POST', $uid, $isAdmin, [($S['kind'] === 'version' ? 'version_id' : 'collection_id') => $S['id'], 'only' => array_column($rows, 'sha256'),
                               'variants' => (array)($P['params']['variants'] ?? ['thumb', 'preview', 'meta']), 'server_id' => $P['server_id'] ?? null], [], $deps);
                $job = $r['job_uuid']; $warning = $r['warning'] ?? null;
            } elseif ($plugin !== '') {   // qualquer plugin assinado: a validação (existe, parâmetros, servidor) é a do Job Manager
                if (!preg_match('/^[a-z][a-z0-9_-]{0,39}\.[a-z][a-z0-9_]{0,39}$/', $plugin)) ai_pj_fail(422, 'plugin: <pacote>.<plugin>');
                $jr = ($deps['job'])(['uuid' => ai_io_uuid(), 'type' => $plugin, 'name' => mb_substr($name, 0, 80), 'params' => (object)(is_array($P['params'] ?? null) ? $P['params'] : []),
                                      'inputs' => [['kind' => 's3', 'ref' => "ai-datasets/$key", 'name' => 'imagens']], 'outputs' => [['kind' => 's3', 'ref' => "ai-derived/batch/$uuid/", 'name' => 'resultados']],
                                      'server_id' => !empty($P['server_id']) ? (int)$P['server_id'] : null, 'category' => 'batch']);
                $job = $jr['uuid'] ?? null; $warning = $jr['warning'] ?? null;
            }
        }
        $pdo->prepare("INSERT INTO aiimg_ex_selections (uuid, project_id, scope_kind, scope_id, dataset_id, purpose, name, note, count, manifest_key, job_uuid, status, created_by, created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,'open',?,?)")
            ->execute([$uuid, $S['project_id'], $S['kind'], $S['id'], $S['dataset_id'], $purpose, $name, $note !== '' ? $note : null, count($rows), "ai-datasets/$key", $job, $uid, $now]);
        $sid = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare(ai_ds_ignore($pdo) . " INTO aiimg_ex_sel_items (selection_id, sha256, item_id) VALUES (?,?,?)");
        $pdo->beginTransaction();
        foreach ($rows as $r) $ins->execute([$sid, $r['sha256'], (int)$r['id']]);
        $pdo->commit();
        ai_pj_audit($pdo, $uid, $S['project_id'], 'explorer.send', "selection:$sid", ['purpose' => $purpose, 'images' => count($rows), 'job' => $job ? substr($job, 0, 8) : null]);
        return ['ok' => true, 'selection' => ai_ex_sel_public(ai_pj_row($pdo, "SELECT * FROM aiimg_ex_selections WHERE id=?", [$sid]), $uname), 'job_uuid' => $job, 'warning' => $warning];
    }
    case 'ex_selections': {   // ?project_id&purpose → selecções abertas do projecto (para o Annotation Studio e a revisão)
        $pc = ai_pj_ctx_or_null($pdo, (int)($P['project_id'] ?? 0), $uid, $isAdmin);
        if (!$pc || !ai_pj_can($pc, 'view')) ai_pj_fail(404, 'Projecto não encontrado');
        $w = 'project_id=?'; $a = [(int)$pc['id']];
        if (isset($P['purpose']) && isset(AI_EX_PURPOSES[$P['purpose']])) { $w .= ' AND purpose=?'; $a[] = $P['purpose']; }
        $st = $pdo->prepare("SELECT * FROM aiimg_ex_selections WHERE $w ORDER BY id DESC LIMIT 200");
        $st->execute($a);
        return ['selections' => array_map(fn($r) => ai_ex_sel_public($r, $uname), $st->fetchAll(PDO::FETCH_ASSOC))];
    }
    case 'ex_selection': {   // ?id → selecção e as imagens (o âmbito tem de continuar visível)
        $r = ai_pj_row($pdo, "SELECT * FROM aiimg_ex_selections WHERE id=?", [(int)($P['id'] ?? 0)]);
        if (!$r) ai_pj_fail(404, 'Selecção não encontrada');
        ai_md_scope($pdo, [($r['scope_kind'] === 'version' ? 'version_id' : 'collection_id') => (int)$r['scope_id']], $uid, $isAdmin);
        $st = $pdo->prepare("SELECT sha256 FROM aiimg_ex_sel_items WHERE selection_id=? ORDER BY item_id LIMIT " . AI_EX_IDS_MAX);
        $st->execute([(int)$r['id']]);
        return ['selection' => ai_ex_sel_public($r, $uname), 'shas' => $st->fetchAll(PDO::FETCH_COLUMN)];
    }
    case 'ex_embed_list': {   // ?scope → índices de semelhança do âmbito (sincroniza os que terminaram)
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        $st = $pdo->prepare("SELECT * FROM aiimg_ex_embed WHERE scope_kind=? AND scope_id=? ORDER BY id DESC LIMIT 20");
        $st->execute([$S['kind'], $S['id']]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (array_filter($rows, fn($r) => $r['status'] === 'queued')) { ai_ex_embed_sync($pdo, $deps, $rows); $st->execute([$S['kind'], $S['id']]); $rows = $st->fetchAll(PDO::FETCH_ASSOC); }
        return ['indexes' => array_map('ai_ex_embed_public', $rows), 'plugin' => AI_EX_EMBED_PLUGIN, 'format' => AI_EX_EMBED_FORMAT,
                'can_run' => in_array('run', $S['caps'], true)];
    }
    case 'ex_embed_create': {   // {scope, model, k?, server_id?} → tarefa pkembed.index num servidor (embeddings + vizinhos mais próximos)
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        ai_md_need($pdo, $S, 'run', $uid, 'ex_embed_create');
        $model = (string)($P['model'] ?? '');
        if (!preg_match(AI_EX_EMBED_MODEL, $model)) ai_pj_fail(422, 'model: nome do modelo de embeddings (ex.: clip-vit-b32, dinov2-small)');
        $k = max(5, min(100, (int)($P['k'] ?? 50)));
        if (empty($deps['store']['put']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
        $uuid = ai_io_uuid();
        $man = ''; $n = 0; $after = 0;
        do {
            [$items, $after] = ai_md_items($pdo, $S, $after, 2000);
            foreach ($items as $r) { $man .= ai_ds_json(['path' => $r['sha256'], 'sha256' => $r['sha256'], 'size' => (int)$r['size']]) . "\n"; $n++; }
        } while ($after !== null && $n < AI_EX_SUBSET_MAX);
        if (!$n) ai_pj_fail(422, 'Âmbito sem imagens');
        $spec = ai_ds_json(['format' => AI_EX_EMBED_FORMAT, 'model' => $model, 'k' => $k, 'images' => $n, 'scope' => ['kind' => $S['kind'], 'id' => $S['id'], 'name' => $S['name']]]);
        foreach ([['ai-datasets', "embeddings/requests/$uuid.jsonl", $man, 'application/x-ndjson'], ['ai-derived', "embeddings/$uuid/request/spec.json", $spec, 'application/json']] as [$b, $key, $body, $ct])
            if ($e = ($deps['store']['put'])($b, $key, $body, hash('sha256', $body), $ct)) ai_pj_fail(502, "MinIO ($b/$key): $e");
        $jr = ($deps['job'])(['uuid' => $uuid, 'type' => AI_EX_EMBED_PLUGIN, 'name' => mb_substr('Semelhança: ' . $S['name'] . " ($model)", 0, 80), 'params' => (object)['model' => $model, 'k' => $k],
                              'inputs' => [['kind' => 's3', 'ref' => "ai-datasets/embeddings/requests/$uuid.jsonl", 'name' => 'imagens'], ['kind' => 's3', 'ref' => "ai-derived/embeddings/$uuid/request/", 'name' => 'pedido']],
                              'outputs' => [['kind' => 's3', 'ref' => "ai-derived/embeddings/$uuid/out/", 'name' => 'índice']],
                              'server_id' => !empty($P['server_id']) ? (int)$P['server_id'] : null, 'category' => 'batch', 'timeout' => 2 * 86400]);
        $now = ai_pj_now();
        $pdo->prepare("INSERT INTO aiimg_ex_embed (uuid, project_id, scope_kind, scope_id, model, status, job_uuid, created_by, created_at, updated_at) VALUES (?,?,?,?,?,'queued',?,?,?,?)")
            ->execute([$uuid, $S['project_id'], $S['kind'], $S['id'], $model, $uuid, $uid, $now, $now]);
        $eid = (int)$pdo->lastInsertId();
        ai_pj_audit($pdo, $uid, $S['project_id'], 'explorer.embed', $S['kind'] . ':' . $S['id'], ['model' => $model, 'images' => $n]);
        return ['ok' => true, 'index' => ai_ex_embed_public(ai_ex_embed_row($pdo, $eid)), 'images' => $n, 'warning' => $jr['warning'] ?? null];
    }
    case 'ex_similar': {   // ?scope&index_id&sha256&k → vizinhos mais próximos (pré-calculados no servidor)
        $S = ai_md_scope($pdo, $P, $uid, $isAdmin);
        return ['neighbors' => ai_ex_neighbors($pdo, $S, (int)($P['index_id'] ?? 0), (string)($P['sha256'] ?? ''), (int)($P['k'] ?? 50), $uid, $isAdmin)];
    }
    }
    ai_pj_fail(400, 'Acção desconhecida');
    return [];
}
