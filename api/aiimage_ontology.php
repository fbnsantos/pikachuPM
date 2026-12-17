<?php
// api/aiimage_ontology.php — gestor de ontologias, correspondências entre ontologias, cobertura das anotações e datasets
// agregados do AI Image. Chamado por api/aiimage.php através de ai_on_api(); SQL portável (MySQL e SQLite) para
// tests/aiimage/test_ontology.php correr sem MySQL.
//
// Conceitos:
//   • Ontologia: classes com hierarquia, aliases, sinónimos, atributos, papel e relações (validador ai_ds_ontology em
//     aiimage_datasets.php). Cada dataset tem a sua (as classes ORIGINAIS: nunca se retiram classes com anotações ou
//     correspondências). A biblioteca do projecto (aiimg_ontologies + aiimg_onto_revs) guarda ontologias de referência
//     com revisões imutáveis; um dataset pode adoptar uma (cópia, só se não retirar nem renomear classes que já tem).
//   • Correspondência (aiimg_onto_maps): da ontologia de um dataset (origem) para a de outro dataset ou de uma ontologia
//     da biblioteca (destino). O PK propõe (nomes, aliases, sinónimos, palavras, hierarquia — nunca pelo id) e uma
//     pessoa aceita, corrige ou rejeita cada classe. Só as aceites se usam. Conflitos (classe mudou de nome ou
//     desapareceu, hierarquia incoerente, exclusões, ambiguidade) aparecem para decisão humana.
//   • Cobertura (aiimg_an_coverage, revisões imutáveis): o que se sabe de cada imagem num dataset — não anotada,
//     anotação parcial, completa (todas as ocorrências das classes indicadas) ou verificada sem objectos, e por classe:
//     completa, ausente (verificada), parcial. Sem registo explícito, uma imagem sem anotações é "não anotada", nunca
//     "sem objectos": a ausência de anotação não é ausência de objectos.
//   • Dataset agregado (aiimg_aggregates + aiimg_agg_members): um dataset cujas imagens vêm de versões publicadas de
//     outros datasets (ou de colecções, sem anotação) por referência — uma imagem por SHA-256, nunca copiada — e cujas
//     anotações são as das origens, lidas através das correspondências aceites, sem alterar as originais. Para cada
//     imagem e classe de destino o PK calcula: completa, parcial, ausente, não anotada ou em conflito; as anotações de
//     classes sem correspondência ficam como "classe desconhecida". Ao publicar, a fotografia das origens e das
//     correspondências vai no cabeçalho do manifesto e as anotações lêem-se como estavam nesse instante.

require_once __DIR__ . '/aiimage_datasets.php';
require_once __DIR__ . '/aiimage_annotations.php';

const AI_ON_ACTIONS = ['ont_list', 'ont_get', 'ont_save', 'ont_from_dataset', 'ont_adopt', 'map_list', 'map_get', 'map_create', 'map_propose', 'map_decide',
                       'cov_get', 'cov_items', 'cov_set', 'cov_summary', 'agg_create', 'agg_get', 'agg_source_add', 'agg_source_remove', 'agg_image'];
const AI_ON_GET = ['ont_list', 'ont_get', 'map_list', 'map_get', 'cov_get', 'cov_items', 'cov_summary', 'agg_get', 'agg_image'];
const AI_ON_MAP_REL = ['exact' => 'a mesma classe', 'narrower' => 'mais específica (é um caso da classe de destino)', 'broader' => 'mais geral (inclui a de destino e outras)',
                       'related' => 'relacionada, não equivalente', 'unknown' => 'sem correspondência (fica como classe desconhecida)', 'ignore' => 'ignorar no agregado'];
const AI_ON_MAP_USE = ['exact', 'narrower'];   // relações em que uma anotação da origem passa a ser da classe de destino
const AI_COV_STATUS = ['unlabeled' => 'não anotada', 'partial' => 'anotação parcial', 'complete' => 'anotação completa', 'empty' => 'verificada sem objectos'];
const AI_COV_STATES = ['complete' => 'completa', 'partial' => 'parcial', 'absent' => 'verificada ausente', 'not_annotated' => 'não anotada', 'conflict' => 'em conflito'];
const AI_COV_MAX = 20000;

function ai_on_schema(PDO $pdo): void {
    if (ai_ds_sqlite($pdo)) {
        foreach ([
            "CREATE TABLE IF NOT EXISTS aiimg_ontologies (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INT NOT NULL, name TEXT NOT NULL COLLATE NOCASE, description TEXT NULL,
                revision INT NOT NULL, doc_json TEXT NOT NULL, sha256 TEXT NOT NULL, created_by INT NULL, created_at TEXT NOT NULL, updated_by INT NULL, updated_at TEXT NOT NULL,
                UNIQUE (project_id, name))",
            "CREATE TABLE IF NOT EXISTS aiimg_onto_revs (ontology_id INT NOT NULL, revision INT NOT NULL, doc_json TEXT NOT NULL, sha256 TEXT NOT NULL, note TEXT NULL,
                created_by INT NULL, created_at TEXT NOT NULL, PRIMARY KEY (ontology_id, revision))",
            "CREATE TABLE IF NOT EXISTS aiimg_onto_maps (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INT NOT NULL, source_dataset_id INT NOT NULL, target_kind TEXT NOT NULL,
                target_id INT NOT NULL, entries_json TEXT NOT NULL, revision INT NOT NULL, created_by INT NULL, created_at TEXT NOT NULL, updated_by INT NULL, updated_at TEXT NOT NULL,
                UNIQUE (source_dataset_id, target_kind, target_id))",
            "CREATE TABLE IF NOT EXISTS aiimg_an_coverage (id INTEGER PRIMARY KEY AUTOINCREMENT, dataset_id INT NOT NULL, image_sha256 TEXT NOT NULL, revision INT NOT NULL,
                is_current INT NOT NULL DEFAULT 1, status TEXT NOT NULL, data_json TEXT NOT NULL, origin TEXT NOT NULL, set_by INT NULL, set_at TEXT NOT NULL,
                UNIQUE (dataset_id, image_sha256, revision))",
            "CREATE INDEX IF NOT EXISTS idx_cov_img ON aiimg_an_coverage (dataset_id, image_sha256, is_current)",
            "CREATE TABLE IF NOT EXISTS aiimg_aggregates (dataset_id INT PRIMARY KEY, created_by INT NULL, created_at TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS aiimg_agg_members (version_id INT NOT NULL, sha256 TEXT NOT NULL, src_dataset_id INT NOT NULL, src_collection_id INT NOT NULL,
                src_version_id INT NOT NULL, item_id INT NOT NULL, PRIMARY KEY (version_id, sha256, src_dataset_id, src_collection_id))",
        ] as $q) $pdo->exec($q);
        return;
    }
    $o = "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ontologies (
        id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, name VARCHAR(120) NOT NULL, description TEXT NULL, revision INT NOT NULL, doc_json MEDIUMTEXT NOT NULL,
        sha256 CHAR(64) NOT NULL, created_by INT NULL, created_at DATETIME NOT NULL, updated_by INT NULL, updated_at DATETIME NOT NULL, UNIQUE KEY uk_name (project_id, name)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_onto_revs (
        ontology_id INT NOT NULL, revision INT NOT NULL, doc_json MEDIUMTEXT NOT NULL, sha256 CHAR(64) NOT NULL, note TEXT NULL, created_by INT NULL, created_at DATETIME NOT NULL,
        PRIMARY KEY (ontology_id, revision)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_onto_maps (
        id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, source_dataset_id INT NOT NULL, target_kind ENUM('dataset','ontology') NOT NULL, target_id INT NOT NULL,
        entries_json MEDIUMTEXT NOT NULL, revision INT NOT NULL, created_by INT NULL, created_at DATETIME NOT NULL, updated_by INT NULL, updated_at DATETIME NOT NULL,
        UNIQUE KEY uk_map (source_dataset_id, target_kind, target_id), INDEX idx_target (target_kind, target_id), INDEX idx_project (project_id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_an_coverage (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, dataset_id INT NOT NULL, image_sha256 CHAR(64) NOT NULL, revision INT NOT NULL, is_current TINYINT NOT NULL DEFAULT 1,
        status ENUM('unlabeled','partial','complete','empty') NOT NULL, data_json TEXT NOT NULL, origin ENUM('human','import') NOT NULL, set_by INT NULL, set_at DATETIME NOT NULL,
        UNIQUE KEY uk_rev (dataset_id, image_sha256, revision), INDEX idx_img (dataset_id, image_sha256, is_current), INDEX idx_status (dataset_id, is_current, status)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_aggregates (dataset_id INT PRIMARY KEY, created_by INT NULL, created_at DATETIME NOT NULL) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_agg_members (
        version_id INT NOT NULL, sha256 CHAR(64) NOT NULL, src_dataset_id INT NOT NULL, src_collection_id INT NOT NULL, src_version_id INT NOT NULL, item_id BIGINT NOT NULL,
        PRIMARY KEY (version_id, sha256, src_dataset_id, src_collection_id), INDEX idx_src (version_id, src_dataset_id)) $o");
}

// ───────────────────────── ontologias ─────────────────────────
function ai_on_classes($doc): array {
    $m = [];
    foreach ((is_array($doc) ? ($doc['classes'] ?? []) : []) as $c) $m[(int)$c['id']] = $c;
    return $m;
}
function ai_on_doc_of(array $d): array { return json_decode((string)$d['ontology_json'], true) ?: ['classes' => []]; }
function ai_on_ancestors(array $cls, int $id): array {
    $o = [];
    for ($x = $cls[$id]['parent'] ?? null; $x !== null && !in_array($x, $o, true) && count($o) < 100; $x = $cls[$x]['parent'] ?? null) $o[] = (int)$x;
    return $o;
}
function ai_on_path(array $cls, int $id): string {
    $p = array_reverse(ai_on_ancestors($cls, $id));
    return implode(' › ', array_map(fn($x) => $cls[$x]['name'] ?? "#$x", array_merge($p, [$id])));
}
function ai_on_objects(array $cls): array { return array_values(array_map('intval', array_keys(array_filter($cls, fn($c) => ($c['role'] ?? 'object') === 'object')))); }
// Forma normalizada para comparar nomes: minúsculas, sem acentos nem pontuação, singular aproximado (pt/en)
function ai_on_norm(string $s): string {
    $s = strtr(mb_strtolower(trim($s)), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i',
        'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
        'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe']);
    $t = [];
    foreach (preg_split('/[^\p{L}\p{N}]+/u', $s) as $w) if ($w !== '') $t[] = ai_on_singular($w);
    return implode(' ', $t);
}
function ai_on_singular(string $w): string {
    if (strlen($w) <= 3 || preg_match('/\d/', $w)) return $w;
    foreach (['oes' => 'ao', 'aes' => 'ao', 'ais' => 'al', 'eis' => 'el', 'ies' => 'y', 'ns' => 'm'] as $suf => $rep) if (str_ends_with($w, $suf)) return substr($w, 0, -strlen($suf)) . $rep;
    if (str_ends_with($w, 's') && !preg_match('/(ss|us|is)$/', $w)) return substr($w, 0, -1);
    return $w;
}
const AI_ON_STOP = ['de', 'da', 'do', 'das', 'dos', 'd', 'e', 'em', 'com', 'sem', 'para', 'por', 'na', 'no', 'nas', 'nos', 'um', 'uma', 'a', 'o', 'os', 'as',
                    'of', 'the', 'an', 'and', 'with', 'without', 'in', 'on', 'for'];
function ai_on_tokens(string $norm): array { return array_values(array_unique(array_diff(explode(' ', $norm), AI_ON_STOP, ['']))); }
function ai_on_terms(array $c): array {
    $n = [ai_on_norm((string)$c['name'])];
    foreach ($c['aliases'] ?? [] as $a) $n[] = ai_on_norm($a);
    $y = [];
    foreach ($c['synonyms'] ?? [] as $a) $y[] = ai_on_norm($a);
    return [array_values(array_unique(array_filter($n, 'strlen'))), array_values(array_unique(array_filter($y, 'strlen')))];
}
// [pontuação 0–1, razões, relação proposta]
function ai_on_score(array $ts, array $tt): array {
    [$ns, $ys] = $ts;
    [$nt, $yt] = $tt;
    if ($ns && $nt && $ns[0] === $nt[0]) return [1.0, ['mesmo nome'], 'exact'];
    if (array_intersect($ns, $nt)) return [0.95, ['nome ou alias igual'], 'exact'];
    if (array_intersect($ns, $yt) || array_intersect($ys, $nt) || array_intersect($ys, $yt)) return [0.9, ['sinónimo'], 'exact'];
    $best = [0.0, [], 'related'];
    foreach (array_merge($ns, $ys) as $a) foreach (array_merge($nt, $yt) as $b) {
        $A = ai_on_tokens($a);
        $B = ai_on_tokens($b);
        if (!$A || !$B) continue;
        $inter = count(array_intersect($A, $B));
        $j = $inter / count(array_unique(array_merge($A, $B)));
        $sc = 0.0;
        $why = [];
        $rel = 'related';
        if ($inter && $inter === count($B) && count($A) > count($B)) { $sc = 0.55 + 0.25 * $j; $why = ['contém o nome de destino (mais específica)']; $rel = 'narrower'; }
        elseif ($inter && $inter === count($A) && count($B) > count($A)) { $sc = 0.5 + 0.2 * $j; $why = ['contida no nome de destino (mais geral)']; $rel = 'broader'; }
        elseif ($inter) { $sc = 0.35 + 0.4 * $j; $why = ['palavras em comum']; }
        $l = max(strlen($a), strlen($b));
        if ($l && $l <= 255) {
            $r = 1 - levenshtein($a, $b) / $l;
            $s2 = 0.55 + 0.35 * ($r - 0.75) / 0.25;
            if ($r >= 0.75 && $s2 > $sc) { $sc = $s2; $why = ['nome parecido']; $rel = 'exact'; }
        }
        if ($sc > $best[0]) $best = [round($sc, 3), $why, $rel];
    }
    return $best;
}
// Propostas de correspondência (origem → destino), para validação humana. $fixed: sid => tid já aceites (hierarquia).
function ai_on_propose(array $src, array $tgt, array $fixed = []): array {
    $tt = [];
    foreach ($tgt as $id => $c) $tt[$id] = ai_on_terms($c);
    $raw = [];
    foreach ($src as $sid => $s) {
        $ts = ai_on_terms($s);
        $cand = [];
        foreach ($tgt as $tid => $t) {
            [$sc, $why, $rel] = ai_on_score($ts, $tt[$tid]);
            if ($sc >= 0.35) $cand[] = ['id' => (int)$tid, 'name' => $t['name'], 'score' => $sc, 'reasons' => $why, 'relation' => $rel];
        }
        usort($cand, fn($a, $b) => $b['score'] <=> $a['score'] ?: $a['id'] <=> $b['id']);
        $raw[$sid] = $cand;
    }
    $best = $fixed;
    foreach ($raw as $sid => $cand) if (!isset($best[$sid]) && $cand && $cand[0]['score'] >= 0.5) $best[$sid] = $cand[0]['id'];
    $out = [];
    foreach ($raw as $sid => $cand) {
        $p = $src[$sid]['parent'] ?? null;
        if ($p !== null && isset($best[$p])) {
            $tp = (int)$best[$p];
            foreach ($cand as &$x) {
                if ($x['id'] === $tp || in_array($tp, ai_on_ancestors($tgt, $x['id']), true)) { $x['score'] = min(1.0, round($x['score'] + 0.1, 3)); $x['reasons'][] = 'hierarquia coerente'; }
                else { if ($x['score'] < 1.0) $x['score'] = round(max(0, $x['score'] - 0.1), 3); $x['reasons'][] = 'hierarquia diferente'; }
            }
            unset($x);
            usort($cand, fn($a, $b) => $b['score'] <=> $a['score'] ?: $a['id'] <=> $b['id']);
        }
        $cand = array_slice($cand, 0, 4);
        $top = $cand[0] ?? null;
        $out[$sid] = $top && $top['score'] >= 0.5
            ? ['target' => $top['id'], 'relation' => $top['relation'], 'score' => $top['score'], 'reasons' => $top['reasons'], 'candidates' => $cand]
            : ['target' => null, 'relation' => 'unknown', 'score' => $top['score'] ?? 0, 'reasons' => ['sem correspondência provável'], 'candidates' => $cand];
    }
    return $out;
}
function ai_on_row(PDO $pdo, int $id, int $uid, bool $isAdmin): array {
    $o = $id > 0 ? ai_pj_row($pdo, "SELECT * FROM aiimg_ontologies WHERE id=?", [$id]) : null;
    $p = $o ? ai_pj_ctx_or_null($pdo, (int)$o['project_id'], $uid, $isAdmin) : null;
    if (!$p) ai_pj_fail(404, 'Ontologia não encontrada');
    return ['o' => $o, 'p' => $p];
}
function ai_on_rev_doc(PDO $pdo, array $o, ?int $rev): array {
    if (!$rev || $rev === (int)$o['revision']) return [json_decode($o['doc_json'], true), (int)$o['revision']];
    $r = ai_pj_row($pdo, "SELECT doc_json FROM aiimg_onto_revs WHERE ontology_id=? AND revision=?", [(int)$o['id'], $rev]);
    if (!$r) ai_pj_fail(404, 'Revisão da ontologia não encontrada');
    return [json_decode($r['doc_json'], true), $rev];
}
// Classes usadas (anotações de qualquer revisão, correspondências aceites) — não se retiram de um dataset
function ai_on_used_classes(PDO $pdo, int $did, array $ids): array {
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT class_id, COUNT(*) AS n FROM aiimg_annotations WHERE dataset_id=? AND class_id IN ($in) GROUP BY class_id");
    $st->execute(array_merge([$did], $ids));
    $why = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $why[(int)$r['class_id']][] = "{$r['n']} anotação(ões)";
    $st = $pdo->prepare("SELECT * FROM aiimg_onto_maps WHERE source_dataset_id=? OR (target_kind='dataset' AND target_id=?)");
    $st->execute([$did, $did]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) foreach (json_decode($m['entries_json'], true) ?: [] as $sid => $e) {
        if (($e['status'] ?? '') !== 'accepted') continue;
        if ((int)$m['source_dataset_id'] === $did && in_array((int)$sid, $ids, true)) $why[(int)$sid][] = "correspondência aceite (mapeamento {$m['id']})";
        if ($m['target_kind'] === 'dataset' && (int)$m['target_id'] === $did && $e['target'] !== null && in_array((int)$e['target'], $ids, true)) $why[(int)$e['target']][] = "destino de uma correspondência aceite (mapeamento {$m['id']})";
    }
    return $why;
}
// dataset_save: mantém a ligação à ontologia adoptada e recusa retirar classes usadas (as classes originais preservam-se)
function ai_on_guard_dataset_ontology(PDO $pdo, ?array $c, array $ont): array {
    if (!$c) return $ont;
    $old = ai_on_doc_of($c['d']);
    if (isset($old['adopted'])) $ont['adopted'] = $old['adopted'];
    $gone = array_values(array_diff(array_keys(ai_on_classes($old)), array_keys(ai_on_classes($ont))));
    $why = ai_on_used_classes($pdo, $c['id'], array_map('intval', $gone));
    if ($why) {
        $oc = ai_on_classes($old);
        ai_pj_fail(409, 'Não se retiram classes com anotações ou correspondências (as anotações e classes originais preservam-se): '
            . implode('; ', array_map(fn($id) => ($oc[$id]['name'] ?? "#$id") . ' — ' . implode(', ', $why[$id]), array_slice(array_keys($why), 0, 10))));
    }
    return $ont;
}
function ai_on_adopt(PDO $pdo, array $c, array $o, ?int $rev, int $uid): array {
    [$doc, $rev] = ai_on_rev_doc($pdo, $o, $rev);
    $cur = ai_on_classes(ai_on_doc_of($c['d']));
    $new = ai_on_classes($doc);
    $bad = [];
    foreach ($cur as $id => $k) {
        if (!isset($new[$id])) $bad[] = "{$k['name']} (id $id) não existe na ontologia";
        elseif (mb_strtolower($new[$id]['name']) !== mb_strtolower($k['name'])) $bad[] = "id $id é \"{$k['name']}\" no dataset e \"{$new[$id]['name']}\" na ontologia";
    }
    if ($bad) ai_pj_fail(409, 'Adoptar mudaria classes que o dataset já tem (as classes originais não se alteram): ' . implode('; ', array_slice($bad, 0, 10))
                             . '. Usa uma correspondência entre as duas ontologias.');
    $changed = [];
    foreach ($cur as $id => $k) if (ai_ds_json($k) !== ai_ds_json($new[$id])) $changed[] = $k['name'];
    $out = $doc + ['adopted' => ['ontology_id' => (int)$o['id'], 'revision' => $rev, 'name' => $o['name'], 'at' => ai_pj_now()]];
    $pdo->prepare("UPDATE aiimg_datasets SET ontology_json=?, updated_at=? WHERE id=?")->execute([ai_ds_json($out), ai_pj_now(), $c['id']]);
    ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'dataset.update', "dataset:{$c['id']}", ['name' => $c['d']['name'], 'changed' => ['ontology_json'],
                'adopted' => $o['name'] . ' r' . $rev, 'added_classes' => array_values(array_map(fn($k) => $k['name'], array_diff_key($new, $cur)))]);
    return ['ok' => true, 'revision' => $rev, 'added' => count(array_diff_key($new, $cur)), 'changed' => $changed];
}

// ───────────────────────── correspondências ─────────────────────────
function ai_on_target_doc(PDO $pdo, string $kind, int $id): ?array {
    if ($kind === 'dataset') { $d = ai_pj_row($pdo, "SELECT * FROM aiimg_datasets WHERE id=?", [$id]); return $d ? ['name' => $d['name'], 'doc' => ai_on_doc_of($d), 'revision' => null, 'project_id' => (int)$d['project_id']] : null; }
    $o = ai_pj_row($pdo, "SELECT * FROM aiimg_ontologies WHERE id=?", [$id]);
    return $o ? ['name' => $o['name'], 'doc' => json_decode($o['doc_json'], true), 'revision' => (int)$o['revision'], 'project_id' => (int)$o['project_id']] : null;
}
// Classes da origem (ontologia do dataset) com o número de anotações; classes usadas sem estarem na ontologia também
function ai_on_src_classes(PDO $pdo, array $d): array {
    $cls = ai_on_classes(ai_on_doc_of($d));
    $st = $pdo->prepare("SELECT class_id, COUNT(*) AS n FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND status<>'rejected' AND class_id IS NOT NULL GROUP BY class_id");
    $st->execute([(int)$d['id']]);
    foreach ($cls as $id => $c) $cls[$id]['annotations'] = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = (int)$r['class_id'];
        $cls[$id] ??= ['id' => $id, 'name' => "classe $id", 'missing' => true];
        $cls[$id]['annotations'] = (int)$r['n'];
    }
    ksort($cls);
    return $cls;
}
function ai_on_map_ctx(PDO $pdo, int $id, int $uid, bool $isAdmin): array {
    $m = $id > 0 ? ai_pj_row($pdo, "SELECT * FROM aiimg_onto_maps WHERE id=?", [$id]) : null;
    $p = $m ? ai_pj_ctx_or_null($pdo, (int)$m['project_id'], $uid, $isAdmin) : null;
    if (!$p) ai_pj_fail(404, 'Correspondência não encontrada');
    $src = ai_pj_row($pdo, "SELECT * FROM aiimg_datasets WHERE id=?", [(int)$m['source_dataset_id']]);
    $tgt = ai_on_target_doc($pdo, $m['target_kind'], (int)$m['target_id']);
    if (!$src || !$tgt) ai_pj_fail(404, 'A origem ou o destino da correspondência já não existe');
    return ['m' => $m, 'p' => $p, 'src' => $src, 'tgt' => $tgt, 'entries' => json_decode($m['entries_json'], true) ?: []];
}
function ai_on_map_conflicts(array $entries, array $src, array $tgt, array $tgtRels): array {
    $out = [];
    $acc = [];
    foreach ($entries as $sid => $e) if (($e['status'] ?? '') === 'accepted') $acc[(int)$sid] = $e;
    foreach ($acc as $sid => $e) {
        if (!isset($src[$sid])) $out[] = ['code' => 'stale_source', 'severity' => 'error', 'source' => [$sid], 'msg' => "a classe de origem \"{$e['source_name']}\" (id $sid) já não existe na origem"];
        elseif (mb_strtolower($src[$sid]['name']) !== mb_strtolower((string)$e['source_name']))
            $out[] = ['code' => 'stale_source', 'severity' => 'error', 'source' => [$sid], 'msg' => "a classe de origem id $sid mudou de nome (\"{$e['source_name']}\" → \"{$src[$sid]['name']}\"): confirma a correspondência"];
        if ($e['target'] !== null) {
            $t = (int)$e['target'];
            if (!isset($tgt[$t])) $out[] = ['code' => 'stale_target', 'severity' => 'error', 'source' => [$sid], 'target' => [$t], 'msg' => "a classe de destino \"{$e['target_name']}\" (id $t) já não existe"];
            elseif (mb_strtolower($tgt[$t]['name']) !== mb_strtolower((string)$e['target_name']))
                $out[] = ['code' => 'stale_target', 'severity' => 'error', 'source' => [$sid], 'target' => [$t], 'msg' => "a classe de destino id $t mudou de nome (\"{$e['target_name']}\" → \"{$tgt[$t]['name']}\"): confirma a correspondência"];
        }
    }
    $use = fn($e) => in_array($e['relation'], AI_ON_MAP_USE, true) && $e['target'] !== null;
    foreach ($acc as $sid => $e) {   // hierarquia: se a mãe na origem corresponde a X, a filha tem de corresponder a X ou a uma classe debaixo de X
        if (!$use($e) || !isset($src[$sid], $tgt[(int)$e['target']])) continue;
        $p = $src[$sid]['parent'] ?? null;
        if ($p === null || !isset($acc[$p]) || !$use($acc[$p])) continue;
        $tp = (int)$acc[$p]['target'];
        $t = (int)$e['target'];
        if ($tp !== $t && !in_array($tp, ai_on_ancestors($tgt, $t), true))
            $out[] = ['code' => 'hierarchy', 'severity' => 'error', 'source' => [$sid, (int)$p], 'target' => [$t, $tp],
                      'msg' => "na origem \"{$src[$sid]['name']}\" está debaixo de \"" . ($src[$p]['name'] ?? $p) . "\", mas no destino \"" . ($tgt[$t]['name'] ?? $t) . "\" não está debaixo de \"" . ($tgt[$tp]['name'] ?? $tp) . '"'];
    }
    $ex = [];
    foreach ($tgtRels as $r) if ($r['type'] === 'excludes') $ex["{$r['from']}|{$r['to']}"] = $ex["{$r['to']}|{$r['from']}"] = true;
    if ($ex) foreach ($acc as $s2 => $e2) {   // exclusões: uma instância da filha é também da mãe; no destino as duas classes excluem-se
        if (!$use($e2) || !isset($src[$s2])) continue;
        foreach (ai_on_ancestors($src, $s2) as $s1) if (isset($acc[$s1]) && $use($acc[$s1]) && isset($ex[$acc[$s1]['target'] . '|' . $e2['target']]))
            $out[] = ['code' => 'excludes', 'severity' => 'error', 'source' => [$s2, $s1], 'target' => [(int)$e2['target'], (int)$acc[$s1]['target']],
                      'msg' => "\"{$src[$s2]['name']}\" é um caso de \"{$src[$s1]['name']}\" na origem, mas no destino \"" . ($tgt[(int)$e2['target']]['name'] ?? '') . '" e "' . ($tgt[(int)$acc[$s1]['target']]['name'] ?? '') . '" excluem-se'];
    }
    $byT = [];
    foreach ($acc as $sid => $e) if ($e['relation'] === 'exact' && $e['target'] !== null) $byT[(int)$e['target']][] = $sid;
    foreach ($byT as $t => $ss) if (count($ss) > 1)
        $out[] = ['code' => 'merge', 'severity' => 'info', 'source' => $ss, 'target' => [$t], 'msg' => count($ss) . ' classes da origem (' . implode(', ', array_map(fn($s) => $src[$s]['name'] ?? $s, $ss)) . ') juntam-se em "' . ($tgt[$t]['name'] ?? $t) . '"'];
    foreach ($acc as $sid => $e) {
        if (!$use($e) || !isset($src[$sid], $tgt[(int)$e['target']])) continue;
        $miss = array_diff(array_column($src[$sid]['attributes'] ?? [], 'name'), array_column($tgt[(int)$e['target']]['attributes'] ?? [], 'name'));
        if ($miss) $out[] = ['code' => 'attributes', 'severity' => 'info', 'source' => [$sid], 'target' => [(int)$e['target']],
                             'msg' => "atributos de \"{$src[$sid]['name']}\" sem equivalente no destino: " . implode(', ', $miss) . ' (ficam nas anotações originais)'];
    }
    foreach ($entries as $sid => $e) {
        $c = $e['candidates'] ?? [];
        if (($e['status'] ?? '') === 'proposed' && count($c) > 1 && $c[0]['score'] >= 0.5 && $c[0]['score'] - $c[1]['score'] < 0.05 && isset($src[(int)$sid]))
            $out[] = ['code' => 'ambiguous', 'severity' => 'warning', 'source' => [(int)$sid], 'target' => [$c[0]['id'], $c[1]['id']],
                      'msg' => "\"{$src[(int)$sid]['name']}\" pode ser \"{$c[0]['name']}\" ou \"{$c[1]['name']}\": escolhe"];
    }
    return $out;
}
// Correspondências aceites e ainda válidas: sid => [tid|null, relação]
function ai_on_map_effective(array $entries, array $src, array $tgt): array {
    $o = [];
    foreach ($entries as $sid => $e) {
        if (($e['status'] ?? '') !== 'accepted' || !isset($src[(int)$sid]) || mb_strtolower($src[(int)$sid]['name']) !== mb_strtolower((string)$e['source_name'])) continue;
        $t = $e['target'] === null ? null : (int)$e['target'];
        if ($t !== null && (!isset($tgt[$t]) || mb_strtolower($tgt[$t]['name']) !== mb_strtolower((string)$e['target_name']))) continue;
        $o[(int)$sid] = [$t, $e['relation']];
    }
    return $o;
}
function ai_on_entry_new(array $src, array $prop): array {
    return ['source_name' => $src['name'], 'target' => $prop['target'], 'target_name' => null, 'relation' => $prop['relation'], 'status' => 'proposed',
            'score' => $prop['score'], 'reasons' => $prop['reasons'], 'candidates' => $prop['candidates']];
}
function ai_on_map_stats(array $entries, array $src): array {
    $s = ['accepted' => 0, 'rejected' => 0, 'proposed' => 0, 'new' => 0];
    foreach ($src as $sid => $c) $s[isset($entries[$sid]) ? $entries[$sid]['status'] : 'new']++;
    return $s;
}
function ai_on_map_public(PDO $pdo, array $m, ?array $tgt = null, ?array $src = null): array {
    $tgt ??= ai_on_target_doc($pdo, $m['target_kind'], (int)$m['target_id']);
    $src ??= ai_pj_row($pdo, "SELECT id, name, project_id, ontology_json FROM aiimg_datasets WHERE id=?", [(int)$m['source_dataset_id']]);
    $e = json_decode($m['entries_json'], true) ?: [];
    $sc = $src ? ai_on_classes(ai_on_doc_of($src)) : [];
    $tc = $tgt ? ai_on_classes($tgt['doc']) : [];
    $cf = ai_on_map_conflicts($e, $sc, $tc, $tgt['doc']['relations'] ?? []);
    return ['id' => (int)$m['id'], 'revision' => (int)$m['revision'], 'project_id' => (int)$m['project_id'],
            'source' => ['dataset_id' => (int)$m['source_dataset_id'], 'name' => $src['name'] ?? '?'],
            'target' => ['kind' => $m['target_kind'], 'id' => (int)$m['target_id'], 'name' => $tgt['name'] ?? '?', 'revision' => $tgt['revision'] ?? null],
            'stats' => ai_on_map_stats($e, $sc), 'errors' => count(array_filter($cf, fn($x) => $x['severity'] === 'error')),
            'warnings' => count(array_filter($cf, fn($x) => $x['severity'] === 'warning')), 'updated_at' => $m['updated_at']];
}

// ───────────────────────── cobertura ─────────────────────────
function ai_cov_input($in, array $ont): array {
    if (!is_array($in)) return [null, 'Cobertura: objecto em falta'];
    $st = (string)($in['status'] ?? '');
    if (!isset(AI_COV_STATUS[$st])) return [null, 'Cobertura: estado ' . implode(', ', array_keys(AI_COV_STATUS))];
    $L = [];
    foreach (['complete', 'absent', 'partial'] as $k) {
        $v = $in[$k] ?? [];
        if (!is_array($v) || count($v) > 2000) return [null, "Cobertura: $k tem de ser uma lista de ids de classes"];
        $L[$k] = [];
        foreach ($v as $id) {
            if (!is_int($id) || ($ont && !isset($ont[$id]))) return [null, "Cobertura: classe $k inexistente na ontologia: " . json_encode($id)];
            $L[$k][$id] = true;
        }
        $L[$k] = array_keys($L[$k]);
        sort($L[$k]);
    }
    if (array_intersect($L['complete'], $L['absent']) || array_intersect($L['complete'], $L['partial']) || array_intersect($L['absent'], $L['partial']))
        return [null, 'Cobertura: uma classe não pode estar em mais de uma lista (completa, ausente, parcial)'];
    $types = $in['types'] ?? null;
    if ($types !== null) {
        if (!is_array($types) || array_diff($types, array_keys(AI_AN_TYPES))) return [null, 'Cobertura: tipos de anotação: ' . implode(', ', array_keys(AI_AN_TYPES))];
        $types = array_values(array_unique($types));
        sort($types);
    }
    $obj = ai_on_objects($ont);
    if ($st === 'unlabeled' && ($L['complete'] || $L['absent'] || $L['partial'])) return [null, 'Cobertura: uma imagem não anotada não tem classes completas nem ausentes'];
    if ($st === 'empty') {
        if ($L['complete'] || $L['partial']) return [null, 'Cobertura: uma imagem sem objectos não tem classes completas nem parciais'];
        $L['absent'] = $obj;
    }
    if ($st === 'complete') {
        if ($L['partial']) return [null, 'Cobertura: numa anotação completa nenhuma classe é parcial'];
        if (!$L['complete']) $L['complete'] = array_values(array_diff($obj, $L['absent']));
        $miss = array_diff($obj, $L['complete'], $L['absent']);
        if ($miss) return [null, 'Cobertura: numa anotação completa todas as classes de objectos estão completas ou ausentes (faltam ' . implode(', ', array_map(fn($i) => $ont[$i]['name'], array_slice($miss, 0, 5))) . ')'];
    }
    $note = ai_pj_text($in['note'] ?? '', 300);
    return [['status' => $st, 'complete' => $L['complete'], 'absent' => $L['absent'], 'partial' => $L['partial'], 'types' => $types] + ($note !== '' ? ['note' => $note] : []), null];
}
// Anotações (actuais, ou como estavam num instante) de imagens de um dataset: sha => [linhas]
function ai_agg_ann_rows(PDO $pdo, int $did, array $shas, ?string $asOf, array $sts): array {
    $out = [];
    $sts = array_values($sts);
    foreach (array_chunk(array_values($shas), 400) as $ch) {
        $in = implode(',', array_fill(0, count($ch), '?'));
        $si = implode(',', array_fill(0, count($sts), '?'));
        $sql = "SELECT a.image_sha256, a.uid, a.class_id, a.type, a.status, a.revision, a.schema_minor, a.data_json, im.width, im.height
                FROM aiimg_annotations a LEFT JOIN aiimg_an_images im ON im.sha256=a.image_sha256 WHERE a.dataset_id=? AND a.image_sha256 IN ($in) AND a.status IN ($si) AND "
             . ($asOf === null ? "a.is_current=1" : "a.created_at<=? AND a.revision=(SELECT MAX(b.revision) FROM aiimg_annotations b WHERE b.dataset_id=a.dataset_id AND b.uid=a.uid AND b.created_at<=?)")
             . " ORDER BY a.image_sha256, a.uid";
        $st = $pdo->prepare($sql);
        $st->execute(array_merge([$did], $ch, $sts, $asOf === null ? [] : [$asOf, $asOf]));
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) $out[$r['image_sha256']][] = $r;
    }
    return $out;
}
function ai_cov_records(PDO $pdo, int $did, array $shas, ?string $asOf): array {
    $out = [];
    foreach (array_chunk(array_values($shas), 400) as $ch) {
        $in = implode(',', array_fill(0, count($ch), '?'));
        $sql = "SELECT c.* FROM aiimg_an_coverage c WHERE c.dataset_id=? AND c.image_sha256 IN ($in) AND "
             . ($asOf === null ? "c.is_current=1" : "c.set_at<=? AND c.revision=(SELECT MAX(b.revision) FROM aiimg_an_coverage b WHERE b.dataset_id=c.dataset_id AND b.image_sha256=c.image_sha256 AND b.set_at<=?)");
        $st = $pdo->prepare($sql);
        $st->execute(array_merge([$did], $ch, $asOf === null ? [] : [$asOf, $asOf]));
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) $out[$r['image_sha256']] = $r;
    }
    return $out;
}
// Cobertura efectiva de uma imagem num dataset: o registo explícito, ou o que as anotações dizem (nunca "sem objectos")
function ai_cov_eff_one(?array $rec, array $anns): array {
    $annotated = $types = [];
    foreach ($anns as $a) {
        $types[$a['type']] = true;
        if ($a['class_id'] !== null) $annotated[(int)$a['class_id']][$a['type']] = true;
        if ($a['type'] === 'semantic') foreach ((json_decode($a['data_json'], true)['labels'] ?? []) as $cid) if ($cid !== null) $annotated[(int)$cid]['semantic'] = true;
    }
    $annotated = array_map('array_keys', $annotated);
    $base = ['annotated' => $annotated, 'ann_types' => array_keys($types)];
    if ($rec) {
        $d = json_decode($rec['data_json'], true);
        $part = array_values(array_unique(array_merge($d['partial'], array_diff(array_keys($annotated), $d['complete'], $d['absent']))));
        sort($part);
        $contra = array_values(array_intersect(array_keys($annotated), $d['absent']));   // anotada depois de verificada ausente: fica à vista
        sort($contra);
        return ['status' => $d['status'], 'explicit' => true, 'complete' => $d['complete'], 'absent' => $d['absent'], 'partial' => $part, 'contradicts' => $contra, 'types' => $d['types'] ?? null,
                'note' => $d['note'] ?? null, 'revision' => (int)$rec['revision'], 'origin' => $rec['origin'], 'set_by' => $rec['set_by'], 'set_at' => $rec['set_at']] + $base;
    }
    return ['status' => $annotated || $types ? 'partial' : 'unlabeled', 'explicit' => false, 'complete' => [], 'absent' => [], 'partial' => array_keys($annotated), 'contradicts' => [], 'types' => null] + $base;
}
// Grava cobertura (revisão nova se mudou). $checkAnns: sha => linhas de anotações (para recusar contradições)
function ai_cov_write(PDO $pdo, int $did, array $shas, array $data, string $origin, int $uid, array $anns, array $ont): array {
    $cur = ai_cov_records($pdo, $did, $shas, null);
    $now = ai_pj_now();
    $res = ['set' => 0, 'unchanged' => 0, 'refused' => []];
    foreach ($shas as $sha) {
        $cls = ai_cov_eff_one(null, $anns[$sha] ?? [])['annotated'];
        $objAnn = array_filter(array_keys($cls), fn($id) => ($ont[$id]['role'] ?? 'object') === 'object');
        if ($data['status'] === 'empty' && $objAnn) { $res['refused'][] = ['image' => $sha, 'why' => 'tem anotações de objectos: não pode ser "sem objectos"']; continue; }
        if (($bad = array_intersect($data['absent'], array_keys($cls)))) { $res['refused'][] = ['image' => $sha, 'why' => 'classe marcada ausente mas anotada: ' . implode(', ', array_map(fn($i) => $ont[$i]['name'] ?? $i, $bad))]; continue; }
        $j = ai_ds_json($data);
        $r = $cur[$sha] ?? null;
        if ($r && $r['data_json'] === $j) { $res['unchanged']++; continue; }
        if ($r) $pdo->prepare("UPDATE aiimg_an_coverage SET is_current=0 WHERE id=?")->execute([(int)$r['id']]);
        $pdo->prepare("INSERT INTO aiimg_an_coverage (dataset_id, image_sha256, revision, is_current, status, data_json, origin, set_by, set_at) VALUES (?,?,?,1,?,?,?,?,?)")
            ->execute([$did, $sha, $r ? (int)$r['revision'] + 1 : 1, $data['status'], $j, $origin, $uid, $now]);
        $res['set']++;
    }
    return $res;
}

// ───────────────────────── agregados ─────────────────────────
// Um dataset só se lê a partir de um projecto se for dele ou estiver partilhado com ele: um agregado ou uma correspondência
// noutro projecto mostrariam aos membros desse projecto anotações e classes que eles não podem ver.
function ai_on_visible_from(PDO $pdo, array $d, int $pid): bool {
    if ((int)$d['project_id'] === $pid) return true;
    return $d['asset_id'] && (bool)ai_pj_row($pdo, "SELECT 1 FROM aiimg_project_refs WHERE asset_id=? AND project_id=? AND mode='shared'", [(int)$d['asset_id'], $pid]);
}
function ai_agg_is(PDO $pdo, int $did): bool { return (bool)ai_pj_row($pdo, "SELECT dataset_id FROM aiimg_aggregates WHERE dataset_id=?", [$did]); }
function ai_agg_copy_members(PDO $pdo, int $from, int $to): void {
    $pdo->prepare("INSERT INTO aiimg_agg_members (version_id, sha256, src_dataset_id, src_collection_id, src_version_id, item_id)
                   SELECT ?, sha256, src_dataset_id, src_collection_id, src_version_id, item_id FROM aiimg_agg_members WHERE version_id=?")->execute([$to, $from]);
}
// Correspondência usada por uma origem num agregado: para o próprio agregado ou para a ontologia que ele adoptou
function ai_agg_find_map(PDO $pdo, array $aggD, int $srcDid): ?array {
    $m = ai_pj_row($pdo, "SELECT * FROM aiimg_onto_maps WHERE source_dataset_id=? AND target_kind='dataset' AND target_id=?", [$srcDid, (int)$aggD['id']]);
    $ad = ai_on_doc_of($aggD)['adopted']['ontology_id'] ?? null;
    if (!$m && $ad) $m = ai_pj_row($pdo, "SELECT * FROM aiimg_onto_maps WHERE source_dataset_id=? AND target_kind='ontology' AND target_id=?", [$srcDid, (int)$ad]);
    return $m;
}
// Origens de uma versão de um agregado: did => [name, map (sid => [tid, rel]), mapping, conflicts]
function ai_agg_sources(PDO $pdo, array $aggD, int $vid, ?array $snap): array {
    $out = [];
    if ($snap) {
        foreach ($snap['sources'] ?? [] as $s) $out[(int)$s['dataset_id']] = ['name' => $s['name'], 'map' => array_map(fn($x) => [$x[0] === null ? null : (int)$x[0], $x[1]], $s['map'] ?? []),
                                                                          'mapping_id' => $s['mapping_id'] ?? null, 'mapping_revision' => $s['mapping_revision'] ?? null, 'conflicts' => []];
        return $out;
    }
    $tgt = ai_on_classes(ai_on_doc_of($aggD));
    $st = $pdo->prepare("SELECT DISTINCT src_dataset_id FROM aiimg_agg_members WHERE version_id=? AND src_dataset_id>0");
    $st->execute([$vid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $did) {
        $d = ai_pj_row($pdo, "SELECT * FROM aiimg_datasets WHERE id=?", [(int)$did]);
        if (!$d) continue;
        $m = ai_agg_find_map($pdo, $aggD, (int)$did);
        $src = ai_on_classes(ai_on_doc_of($d));
        $e = $m ? (json_decode($m['entries_json'], true) ?: []) : [];
        $out[(int)$did] = ['name' => $d['name'], 'map' => $m ? ai_on_map_effective($e, $src, $tgt) : [], 'mapping_id' => $m ? (int)$m['id'] : null,
                           'mapping_revision' => $m ? (int)$m['revision'] : null, 'conflicts' => $m ? ai_on_map_conflicts($e, $src, $tgt, ai_on_doc_of($aggD)['relations'] ?? []) : [],
                           'pending' => $m ? count(array_diff_key($src, ai_on_map_effective($e, $src, $tgt))) : count($src)];
    }
    return $out;
}
function ai_agg_publish_header(PDO $pdo, array $c, array $in, string $now): ?array {
    if (!ai_agg_is($pdo, $c['id'])) return null;
    $src = ai_agg_sources($pdo, $c['d'], (int)$c['v']['id'], null);
    $err = [];
    foreach ($src as $s) {
        $e = array_filter($s['conflicts'], fn($x) => $x['severity'] === 'error');
        if ($e) $err[] = "{$s['name']}: " . count($e) . ' conflito(s) (' . $e[array_key_first($e)]['msg'] . ')';
    }
    if ($err && empty($in['accept_conflicts']))
        ai_pj_fail(409, 'Correspondências com conflitos por resolver — ' . implode('; ', $err) . '. Resolve-os na página Ontologies ou publica aceitando explicitamente (as classes em conflito ficam como desconhecidas).');
    $st = $pdo->prepare("SELECT src_dataset_id, src_collection_id, src_version_id, COUNT(*) AS n FROM aiimg_agg_members WHERE version_id=? GROUP BY src_dataset_id, src_collection_id, src_version_id");
    $st->execute([(int)$c['v']['id']]);
    $vers = $cols = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((int)$r['src_dataset_id']) $vers[(int)$r['src_dataset_id']][] = (int)$r['src_version_id'];
        else $cols[] = ['collection_id' => (int)$r['src_collection_id'], 'images' => (int)$r['n']];
    }
    $out = [];
    foreach ($src as $did => $s) $out[] = ['dataset_id' => $did, 'name' => $s['name'], 'versions' => array_values(array_unique($vers[$did] ?? [])), 'mapping_id' => $s['mapping_id'],
                                           'mapping_revision' => $s['mapping_revision'], 'pending_classes' => $s['pending'],
                                           'map' => (object)array_map(fn($x) => [$x[0], $x[1]], $s['map'])];
    return ['as_of' => $now, 'sources' => $out, 'collections' => $cols, 'conflicts_accepted' => (bool)$err];
}
// Linhas de cobertura (e documentos de anotação no referencial do dataset) das imagens de uma versão. Para um dataset
// normal são as suas anotações e cobertura; para um agregado, as das origens através das correspondências.
// Cada linha: {sha256, classes: {tid: {state, types}} (as não anotadas omitem-se), unknown: [...], sources: [...], ignored}
function ai_cov_lines(PDO $pdo, array $c, array $sts, bool $docs, ?array $only = null): Generator {
    $d = $c['d'];
    $v = $c['v'];
    $vid = (int)$v['id'];
    $tgt = ai_on_classes(ai_on_doc_of($d));
    $obj = ai_on_objects($tgt);
    $agg = ai_agg_is($pdo, $c['id']);
    $snap = $agg && $v['status'] === 'published' ? (json_decode((string)$v['header_json'], true)['aggregate'] ?? null) : null;
    $asOf = $snap['as_of'] ?? null;
    $sources = $agg ? ai_agg_sources($pdo, $d, $vid, $snap) : [];
    $sources[$c['id']] = ['name' => $d['name'], 'map' => null];   // as anotações do próprio dataset (num agregado: as que se fizeram nele)
    $srcCls = [];
    foreach ($sources as $sd => $s) if ($s['map'] !== null) $srcCls[$sd] = ai_on_classes(ai_on_doc_of(ai_pj_row($pdo, "SELECT ontology_json FROM aiimg_datasets WHERE id=?", [$sd]) ?? ['ontology_json' => '']));
    $st = $pdo->prepare("SELECT DISTINCT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? ORDER BY i.sha256");
    $st->execute([$vid]);
    $shas = $st->fetchAll(PDO::FETCH_COLUMN);
    if ($only !== null) $shas = array_values(array_intersect($shas, $only));
    $from = [];
    if ($agg) {
        $st = $pdo->prepare("SELECT sha256, src_dataset_id FROM aiimg_agg_members WHERE version_id=? AND src_dataset_id>0");
        $st->execute([$vid]);
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) $from[$r['sha256']][] = (int)$r['src_dataset_id'];
    }
    $rid = fn(int $sd, string $id) => strlen("s$sd.$id") <= 64 ? "s$sd.$id" : "s$sd." . substr(sha1($id), 0, 20);
    foreach (array_chunk($shas, 300) as $ch) {
        $A = $R = [];
        foreach ($sources as $sd => $s) {
            $mine = $s['map'] === null ? $ch : array_values(array_filter($ch, fn($x) => in_array($sd, $from[$x] ?? [], true)));
            if (!$mine) continue;
            $A[$sd] = ai_agg_ann_rows($pdo, $sd, $mine, $asOf, $sts);
            $R[$sd] = ai_cov_records($pdo, $sd, $mine, $asOf);
        }
        foreach ($ch as $sha) {
            $line = ['sha256' => $sha, 'classes' => [], 'unknown' => [], 'sources' => [], 'ignored' => 0];
            $doc = null;
            $minor = 0;
            $hasAnn = $annT = $absent = $complete = [];
            foreach ($sources as $sd => $s) {
                if ($s['map'] !== null && !in_array($sd, $from[$sha] ?? [], true)) continue;
                if ($s['map'] === null && !isset($A[$sd])) continue;
                $rows = $A[$sd][$sha] ?? [];
                $eff = ai_cov_eff_one($R[$sd][$sha] ?? null, $rows);
                if ($s['map'] !== null || $rows || $eff['explicit'] || !$agg) $line['sources'][] = ['dataset_id' => $sd, 'name' => $s['name'], 'coverage' => $eff['status'], 'explicit' => $eff['explicit']];
                $map = $s['map'];
                foreach ($rows as $r) {
                    $a = json_decode($r['data_json'], true);
                    $doc ??= ['format' => AI_AN_FORMAT, 'schema_version' => AI_AN_MAJOR . '.' . AI_AN_MINOR, 'image' => ['sha256' => $sha, 'width' => (int)$r['width'], 'height' => (int)$r['height']], 'annotations' => []];
                    $minor = max($minor, (int)$r['schema_minor']);
                    $sid = $r['class_id'] === null ? null : (int)$r['class_id'];
                    $t = $sid;
                    $rel = 'exact';
                    if ($map !== null && $sid !== null) [$t, $rel] = $map[$sid] ?? [null, 'unmapped'];
                    if ($rel === 'ignore') { $line['ignored']++; continue; }
                    if ($agg) {
                        $a['id'] = $rid($sd, $a['id']);
                        if (isset($a['relation'])) foreach (['subject', 'object'] as $k) if (isset($a['relation'][$k])) $a['relation'][$k] = $rid($sd, $a['relation'][$k]);
                        $a['ext'] = (array)($a['ext'] ?? []) + ['pk_aggregate' => ['dataset_id' => $sd, 'dataset' => $s['name'], 'id' => $r['uid'], 'revision' => (int)$r['revision'],
                            'class' => $sid === null ? null : ['id' => $sid, 'name' => $map === null ? ($tgt[$sid]['name'] ?? null) : ($srcCls[$sd][$sid]['name'] ?? null)], 'relation' => $rel]];
                    }
                    if ($a['type'] === 'semantic' && $map !== null) {
                        $lost = [];
                        foreach ($a['labels'] as $pv => $cid) if ($cid !== null) {
                            [$tt, $rr] = $map[(int)$cid] ?? [null, 'unmapped'];
                            $a['labels'][$pv] = $tt !== null && in_array($rr, AI_ON_MAP_USE, true) ? $tt : null;
                            if ($a['labels'][$pv] === null) $lost[] = (int)$cid;
                            else { $hasAnn[$tt] = true; $annT[$tt]['semantic'] = true; }
                        }
                        if ($lost) $line['unknown'][] = ['id' => $a['id'], 'type' => 'semantic', 'dataset_id' => $sd, 'classes' => $lost, 'note' => 'valores do mapa semântico sem correspondência (ficam como fundo/ignorar)'];
                        $doc['annotations'][] = $a;
                        continue;
                    }
                    if ($sid === null || ($t !== null && in_array($rel, AI_ON_MAP_USE, true))) {
                        if ($sid !== null) {
                            $a['class'] = ['id' => $t, 'name' => $tgt[$t]['name'] ?? ($a['class']['name'] ?? null)];
                            if ($a['class']['name'] === null) unset($a['class']['name']);
                            $hasAnn[$t] = true;
                            $annT[$t][$a['type']] = true;
                        } elseif ($a['type'] === 'semantic') foreach ($a['labels'] as $cid) if ($cid !== null) { $hasAnn[(int)$cid] = true; $annT[(int)$cid]['semantic'] = true; }
                        $doc['annotations'][] = $a;
                        continue;
                    }
                    $line['unknown'][] = ['annotation' => $a, 'dataset_id' => $sd, 'source_class' => ['id' => $sid, 'name' => $srcCls[$sd][$sid]['name'] ?? null], 'relation' => $rel,
                                          'candidates' => $t !== null ? [['id' => $t, 'name' => $tgt[$t]['name'] ?? null]] : []];
                }
                // cobertura: só uma correspondência "a mesma classe" transfere completa/ausente para o destino
                foreach ($obj as $t) {
                    $E = $map === null ? [$t] : array_keys(array_filter($map, fn($x) => $x[0] === $t && $x[1] === 'exact'));
                    foreach ($E as $e) {
                        if ($eff['status'] === 'empty' || in_array($e, $eff['absent'], true)) $absent[$t] = true;
                        if (in_array($e, $eff['complete'], true)) {
                            $ty = $eff['types'] ?? ($eff['ann_types'] ?: null);
                            $complete[$t] = array_key_exists($t, $complete) && ($complete[$t] === null || $ty === null) ? null : array_values(array_unique(array_merge($complete[$t] ?? [], $ty ?? [])));
                        }
                    }
                }
            }
            foreach ($obj as $t) {
                $types = isset($annT[$t]) ? array_keys($annT[$t]) : [];
                if (isset($absent[$t]) && isset($hasAnn[$t])) $line['classes'][$t] = ['state' => 'conflict', 'types' => $types];
                elseif (array_key_exists($t, $complete)) $line['classes'][$t] = ['state' => 'complete', 'types' => $complete[$t]];
                elseif (isset($absent[$t])) $line['classes'][$t] = ['state' => 'absent', 'types' => null];
                elseif (isset($hasAnn[$t])) $line['classes'][$t] = ['state' => 'partial', 'types' => $types];
            }
            foreach ($hasAnn as $t => $_) if (!in_array($t, $obj, true) && isset($tgt[$t])) $line['classes'][$t] ??= ['state' => 'partial', 'types' => array_keys($annT[$t] ?? [])];
            if ($doc && !$doc['annotations']) $doc = null;   // só anotações de classes desconhecidas ou ignoradas
            if ($doc && $minor > AI_AN_MINOR) $doc['schema_version'] = AI_AN_MAJOR . '.' . $minor;
            yield [$sha, $docs ? $doc : null, $line];
        }
    }
}
function ai_cov_known(array $line, array $obj): bool {
    foreach ($obj as $t) if (!in_array($line['classes'][$t]['state'] ?? 'not_annotated', ['complete', 'absent'], true)) return false;
    return !$line['unknown'];
}
function ai_cov_summary(PDO $pdo, array $c, array $sts): array {
    $tgt = ai_on_classes(ai_on_doc_of($c['d']));
    $obj = ai_on_objects($tgt);
    $per = [];
    foreach ($tgt as $id => $k) $per[$id] = array_fill_keys(array_keys(AI_COV_STATES), 0);
    $img = ['total' => 0, 'known' => 0, 'unlabeled' => 0, 'with_annotations' => 0, 'with_unknown' => 0, 'with_conflict' => 0, 'multi_source' => 0];
    $cov = array_fill_keys(array_keys(AI_COV_STATUS), 0);
    $explicit = 0;
    foreach (ai_cov_lines($pdo, $c, $sts, false) as [$sha, , $l]) {
        $img['total']++;
        foreach ($tgt as $id => $k) $per[$id][$l['classes'][$id]['state'] ?? 'not_annotated']++;
        $known = ai_cov_known($l, $obj);
        if ($known) $img['known']++;
        if (!$l['classes'] && !$l['unknown']) $img['unlabeled']++;
        if (array_filter($l['classes'], fn($x) => $x['state'] !== 'absent')) $img['with_annotations']++;
        if ($l['unknown']) $img['with_unknown']++;
        if (array_filter($l['classes'], fn($x) => $x['state'] === 'conflict')) $img['with_conflict']++;
        if (count(array_filter($l['sources'], fn($s) => $s['dataset_id'] !== $c['id'])) > 1) $img['multi_source']++;
        foreach ($l['sources'] as $s) if ($s['dataset_id'] === $c['id']) { $cov[$s['coverage']]++; if ($s['explicit']) $explicit++; }
    }
    return ['images' => $img, 'classes' => array_map(fn($id) => ['id' => $id, 'name' => $tgt[$id]['name'], 'role' => $tgt[$id]['role'] ?? 'object', 'states' => $per[$id]], array_keys($tgt)),
            'own_coverage' => $cov, 'own_explicit' => $explicit, 'export_preview' => ['strict' => $img['known'], 'annotated' => $img['total'] - $img['unlabeled'], 'all' => $img['total']]];
}

// ───────────────────────── API ─────────────────────────
function ai_on_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get): array {
    if (!in_array($action, AI_ON_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $uname = fn($id) => $id === null ? '' : ($names[(int)$id] ?? ('user' . (int)$id));
    $now = ai_pj_now();
    $hex = fn($s) => is_string($s) && preg_match('/^[0-9a-f]{64}$/', $s);
    switch ($action) {
    case 'ont_list': {   // biblioteca de ontologias, datasets (com as suas ontologias) e correspondências dos projectos visíveis
        $vis = ai_pj_visible($pdo, $uid, $isAdmin);
        $ctx = [];
        foreach ($vis as $pid => [$p]) $ctx[$pid] = ai_pj_ctx_or_null($pdo, $pid, $uid, $isAdmin);
        $ctx = array_filter($ctx);
        $onts = [];
        if ($ctx) {
            $st = $pdo->query("SELECT id, project_id, name, description, revision, doc_json, updated_by, updated_at FROM aiimg_ontologies WHERE project_id IN (" . implode(',', array_map('intval', array_keys($ctx))) . ") ORDER BY name");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) $onts[] = ['id' => (int)$o['id'], 'project_id' => (int)$o['project_id'], 'project' => $ctx[(int)$o['project_id']]['p']['name'],
                'name' => $o['name'], 'description' => (string)$o['description'], 'revision' => (int)$o['revision'], 'classes' => count(json_decode($o['doc_json'], true)['classes'] ?? []),
                'updated_by' => $uname($o['updated_by']), 'updated_at' => $o['updated_at'], 'can_edit' => ai_pj_can($ctx[(int)$o['project_id']], 'edit_meta')];
        }
        $ds = [];
        if ($ctx) {
            $st = $pdo->query("SELECT id, project_id, name, ontology_json, updated_at FROM aiimg_datasets WHERE project_id IN (" . implode(',', array_map('intval', array_keys($ctx))) . ") ORDER BY name");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
                $o = ai_on_doc_of($d);
                $ds[] = ['id' => (int)$d['id'], 'project_id' => (int)$d['project_id'], 'project' => $ctx[(int)$d['project_id']]['p']['name'], 'name' => $d['name'],
                         'classes' => count($o['classes'] ?? []), 'relations' => count($o['relations'] ?? []), 'adopted' => $o['adopted'] ?? null,
                         'aggregate' => ai_agg_is($pdo, (int)$d['id']), 'can_edit' => ai_pj_can($ctx[(int)$d['project_id']], 'edit_refs'),
                         'can_map' => ai_pj_can($ctx[(int)$d['project_id']], 'edit_meta')];
            }
        }
        $maps = [];
        if ($ctx) foreach ($pdo->query("SELECT * FROM aiimg_onto_maps WHERE project_id IN (" . implode(',', array_map('intval', array_keys($ctx))) . ") ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $m)
            $maps[] = ai_on_map_public($pdo, $m) + ['project' => $ctx[(int)$m['project_id']]['p']['name']];
        return ['ontologies' => $onts, 'datasets' => $ds, 'mappings' => $maps, 'roles' => AI_ON_ROLES, 'attr_types' => AI_ON_ATTR_TYPES, 'relations' => AI_ON_RELATIONS,
                'map_relations' => AI_ON_MAP_REL, 'coverage_status' => AI_COV_STATUS, 'coverage_states' => AI_COV_STATES,
                'projects' => array_values(array_map(fn($x) => ['id' => (int)$x['p']['id'], 'name' => $x['p']['name'], 'can_edit' => ai_pj_can($x, 'edit_meta'), 'can_refs' => ai_pj_can($x, 'edit_refs')], $ctx))];
    }
    case 'ont_get': {   // ?id[&revision]
        $x = ai_on_row($pdo, (int)($get['id'] ?? 0), $uid, $isAdmin);
        $o = $x['o'];
        [$doc, $rev] = ai_on_rev_doc($pdo, $o, isset($get['revision']) ? (int)$get['revision'] : null);
        $st = $pdo->prepare("SELECT revision, sha256, note, created_by, created_at FROM aiimg_onto_revs WHERE ontology_id=? ORDER BY revision DESC");
        $st->execute([(int)$o['id']]);
        $revs = array_map(fn($r) => ['revision' => (int)$r['revision'], 'sha256' => $r['sha256'], 'note' => (string)$r['note'], 'by' => $uname($r['created_by']), 'at' => $r['created_at']], $st->fetchAll(PDO::FETCH_ASSOC));
        $used = [];
        foreach ($pdo->query("SELECT id, name, ontology_json FROM aiimg_datasets")->fetchAll(PDO::FETCH_ASSOC) as $d)
            if ((int)(ai_on_doc_of($d)['adopted']['ontology_id'] ?? 0) === (int)$o['id']) $used[] = ['id' => (int)$d['id'], 'name' => $d['name'], 'revision' => (int)ai_on_doc_of($d)['adopted']['revision']];
        $st = $pdo->prepare("SELECT * FROM aiimg_onto_maps WHERE target_kind='ontology' AND target_id=?");
        $st->execute([(int)$o['id']]);
        return ['ontology' => ['id' => (int)$o['id'], 'project_id' => (int)$o['project_id'], 'project' => $x['p']['p']['name'], 'name' => $o['name'], 'description' => (string)$o['description'],
                               'revision' => (int)$o['revision'], 'updated_by' => $uname($o['updated_by']), 'updated_at' => $o['updated_at']],
                'doc' => $doc, 'shown_revision' => $rev, 'revisions' => $revs, 'adopted_by' => $used, 'mappings' => array_map(fn($m) => ai_on_map_public($pdo, $m), $st->fetchAll(PDO::FETCH_ASSOC)),
                'can_edit' => ai_pj_can($x['p'], 'edit_meta')];
    }
    case 'ont_save': {   // {id?, project_id, name, description, ontology, base_revision, note}
        $id = (int)($in['id'] ?? 0);
        $x = $id ? ai_on_row($pdo, $id, $uid, $isAdmin) : null;
        $p = $x ? $x['p'] : ai_pj_ctx($pdo, (int)($in['project_id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $p, 'edit_meta', $uid, 'ont_save');
        [$name, $e] = ai_pj_name($in['name'] ?? '', 120);
        if ($e) ai_pj_fail(422, $e);
        [$doc, $e] = ai_ds_ontology($in['ontology'] ?? null);
        if ($e) ai_pj_fail(422, $e);
        $desc = ai_pj_text($in['description'] ?? '', 2000, true);
        if (ai_pj_row($pdo, "SELECT id FROM aiimg_ontologies WHERE project_id=? AND LOWER(name)=LOWER(?) AND id<>?", [$p['id'], $name, $id])) ai_pj_fail(409, 'Já existe uma ontologia com esse nome no projecto');
        $j = ai_ds_json($doc);
        $sha = hash('sha256', $j);
        $note = ai_pj_text($in['note'] ?? '', 300);
        $pdo->beginTransaction();
        if ($x) {
            $o = $x['o'];
            if ((int)($in['base_revision'] ?? -1) !== (int)$o['revision']) { $pdo->rollBack(); ai_pj_fail(409, 'A ontologia foi alterada entretanto (revisão ' . $o['revision'] . '): recarrega'); }
            $gone = array_diff(array_keys(ai_on_classes(json_decode($o['doc_json'], true))), array_keys(ai_on_classes($doc)));
            if ($gone) {
                $st = $pdo->prepare("SELECT * FROM aiimg_onto_maps WHERE target_kind='ontology' AND target_id=?");
                $st->execute([$id]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) foreach (json_decode($m['entries_json'], true) ?: [] as $en)
                    if (($en['status'] ?? '') === 'accepted' && $en['target'] !== null && in_array((int)$en['target'], $gone, true)) { $pdo->rollBack(); ai_pj_fail(409, "Não se retira a classe \"{$en['target_name']}\": é destino de correspondências aceites (mapeamento {$m['id']})"); }
            }
            $rev = (int)$o['revision'];
            if ($sha !== $o['sha256']) {
                $rev++;
                $pdo->prepare("INSERT INTO aiimg_onto_revs (ontology_id, revision, doc_json, sha256, note, created_by, created_at) VALUES (?,?,?,?,?,?,?)")->execute([$id, $rev, $j, $sha, $note ?: null, $uid, $now]);
            }
            $pdo->prepare("UPDATE aiimg_ontologies SET name=?, description=?, revision=?, doc_json=?, sha256=?, updated_by=?, updated_at=? WHERE id=?")->execute([$name, $desc, $rev, $j, $sha, $uid, $now, $id]);
            if ($rev !== (int)$o['revision'] || $name !== $o['name'] || $desc !== (string)$o['description'])
                ai_pj_audit($pdo, $uid, (int)$p['id'], 'ontology.update', "ontology:$id", ['name' => $name, 'revision' => $rev, 'classes' => count($doc['classes'])]);
        } else {
            $pdo->prepare("INSERT INTO aiimg_ontologies (project_id, name, description, revision, doc_json, sha256, created_by, created_at, updated_by, updated_at) VALUES (?,?,?,1,?,?,?,?,?,?)")
                ->execute([$p['id'], $name, $desc, $j, $sha, $uid, $now, $uid, $now]);
            $id = (int)$pdo->lastInsertId();
            $rev = 1;
            $pdo->prepare("INSERT INTO aiimg_onto_revs (ontology_id, revision, doc_json, sha256, note, created_by, created_at) VALUES (?,1,?,?,?,?,?)")->execute([$id, $j, $sha, $note ?: null, $uid, $now]);
            ai_pj_audit($pdo, $uid, (int)$p['id'], 'ontology.create', "ontology:$id", ['name' => $name, 'classes' => count($doc['classes'])]);
        }
        $pdo->commit();
        return ['ok' => true, 'id' => $id, 'revision' => $rev];
    }
    case 'ont_from_dataset': {   // {dataset_id, project_id, name} → nova ontologia da biblioteca com uma cópia das classes do dataset
        $c = ai_ds_ctx($pdo, (int)($in['dataset_id'] ?? 0), $uid, $isAdmin);
        $doc = ai_on_doc_of($c['d']);
        unset($doc['adopted']);
        return ai_on_api($pdo, 'ont_save', 'POST', $uid, $isAdmin, $names, ['project_id' => (int)($in['project_id'] ?? $c['d']['project_id']), 'name' => $in['name'] ?? $c['d']['name'],
                         'description' => 'A partir do dataset ' . $c['d']['name'], 'ontology' => $doc, 'note' => 'a partir do dataset ' . $c['d']['name']], []);
    }
    case 'ont_adopt': {   // {dataset_id, ontology_id, revision?}
        $c = ai_ds_ctx($pdo, (int)($in['dataset_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'edit_refs', $uid, 'ont_adopt');
        $x = ai_on_row($pdo, (int)($in['ontology_id'] ?? 0), $uid, $isAdmin);
        return ai_on_adopt($pdo, $c, $x['o'], isset($in['revision']) ? (int)$in['revision'] : null, $uid);
    }
    case 'map_list': {   // ?dataset_id (como origem ou destino) | ?ontology_id
        $did = (int)($get['dataset_id'] ?? 0);
        if ($did) { ai_ds_ctx($pdo, $did, $uid, $isAdmin); $st = $pdo->prepare("SELECT * FROM aiimg_onto_maps WHERE source_dataset_id=? OR (target_kind='dataset' AND target_id=?) ORDER BY id"); $st->execute([$did, $did]); }
        else { $x = ai_on_row($pdo, (int)($get['ontology_id'] ?? 0), $uid, $isAdmin); $st = $pdo->prepare("SELECT * FROM aiimg_onto_maps WHERE target_kind='ontology' AND target_id=? ORDER BY id"); $st->execute([(int)$x['o']['id']]); }
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) if (ai_pj_ctx_or_null($pdo, (int)$m['project_id'], $uid, $isAdmin)) $out[] = ai_on_map_public($pdo, $m);
        return ['mappings' => $out];
    }
    case 'map_create': {   // {source_dataset_id, target_kind: dataset|ontology, target_id}
        $s = ai_ds_ctx($pdo, (int)($in['source_dataset_id'] ?? 0), $uid, $isAdmin);
        $kind = (string)($in['target_kind'] ?? '');
        if (!in_array($kind, ['dataset', 'ontology'], true)) ai_pj_fail(422, 'Destino: dataset ou ontology');
        $tid = (int)($in['target_id'] ?? 0);
        if ($kind === 'dataset') {
            $t = ai_ds_ctx($pdo, $tid, $uid, $isAdmin);
            if (!$t['home']) ai_pj_fail(403, 'O destino tem de ser um dataset do teu projecto (um partilhado só se lê)');
            if ($t['id'] === $s['id']) ai_pj_fail(422, 'A origem e o destino são o mesmo dataset');
            $p = $t['home'];
        } else $p = ai_on_row($pdo, $tid, $uid, $isAdmin)['p'];
        ai_pj_need($pdo, $p, 'edit_meta', $uid, 'map_create');
        if (!ai_on_visible_from($pdo, $s['d'], (int)$p['id'])) ai_pj_fail(403, 'A origem não é do projecto do destino nem está partilhada com ele: partilha-a primeiro (página Projects)');
        if ($m = ai_pj_row($pdo, "SELECT id FROM aiimg_onto_maps WHERE source_dataset_id=? AND target_kind=? AND target_id=?", [$s['id'], $kind, $tid])) return ['ok' => true, 'id' => (int)$m['id'], 'exists' => true];
        $tg = ai_on_target_doc($pdo, $kind, $tid);
        $src = ai_on_src_classes($pdo, $s['d']);
        $tc = ai_on_classes($tg['doc']);
        $entries = [];
        foreach (ai_on_propose($src, $tc) as $sid => $pr) $entries[$sid] = ai_on_entry_new($src[$sid], $pr);
        $pdo->prepare("INSERT INTO aiimg_onto_maps (project_id, source_dataset_id, target_kind, target_id, entries_json, revision, created_by, created_at, updated_by, updated_at) VALUES (?,?,?,?,?,1,?,?,?,?)")
            ->execute([$p['id'], $s['id'], $kind, $tid, ai_ds_json((object)$entries), $uid, $now, $uid, $now]);
        $id = (int)$pdo->lastInsertId();
        ai_pj_audit($pdo, $uid, (int)$p['id'], 'mapping.create', "mapping:$id", ['name' => $s['d']['name'] . ' → ' . $tg['name'],
                    'proposals' => count(array_filter($entries, fn($e) => $e['target'] !== null)), 'classes' => count($entries)]);
        return ['ok' => true, 'id' => $id];
    }
    case 'map_get': {   // ?id
        $x = ai_on_map_ctx($pdo, (int)($get['id'] ?? 0), $uid, $isAdmin);
        $src = ai_on_src_classes($pdo, $x['src']);
        $tc = ai_on_classes($x['tgt']['doc']);
        $e = $x['entries'];
        $fresh = ai_on_propose(array_diff_key($src, $e), $tc);
        $rows = [];
        foreach ($src as $sid => $s) {
            $en = $e[$sid] ?? (ai_on_entry_new($s, $fresh[$sid]) + ['new' => true]);
            if (!isset($e[$sid])) $en['status'] = 'new';
            $rows[] = ['source' => ['id' => $sid, 'name' => $s['name'], 'path' => ai_on_path($src, $sid), 'role' => $s['role'] ?? 'object', 'annotations' => $s['annotations'] ?? 0,
                                    'aliases' => $s['aliases'] ?? [], 'synonyms' => $s['synonyms'] ?? [], 'missing' => !empty($s['missing'])]] + $en
                    + ['decided_by_name' => isset($en['decided_by']) ? $uname($en['decided_by']) : null];
        }
        foreach ($e as $sid => $en) if (!isset($src[(int)$sid])) $rows[] = ['source' => ['id' => (int)$sid, 'name' => $en['source_name'], 'path' => $en['source_name'], 'removed' => true]] + $en;
        return ['mapping' => ai_on_map_public($pdo, $x['m'], $x['tgt'], $x['src']), 'rows' => $rows,
                'target_classes' => array_values(array_map(fn($k) => ['id' => (int)$k['id'], 'name' => $k['name'], 'path' => ai_on_path($tc, (int)$k['id']), 'role' => $k['role'] ?? 'object'], $tc)),
                'conflicts' => ai_on_map_conflicts($e, $src, $tc, $x['tgt']['doc']['relations'] ?? []), 'can_edit' => ai_pj_can($x['p'], 'edit_meta'), 'relations' => AI_ON_MAP_REL];
    }
    case 'map_propose': {   // {id, revision} — recalcula as propostas das classes ainda por decidir (as decisões humanas ficam)
        $x = ai_on_map_ctx($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $x['p'], 'edit_meta', $uid, 'map_propose');
        if ((int)($in['revision'] ?? -1) !== (int)$x['m']['revision']) ai_pj_fail(409, 'A correspondência foi alterada entretanto: recarrega');
        $src = ai_on_src_classes($pdo, $x['src']);
        $tc = ai_on_classes($x['tgt']['doc']);
        $e = $x['entries'];
        $fixed = [];
        foreach ($e as $sid => $en) if ($en['status'] === 'accepted' && $en['target'] !== null) $fixed[(int)$sid] = (int)$en['target'];
        $n = 0;
        foreach (ai_on_propose($src, $tc, $fixed) as $sid => $pr) if (!isset($e[$sid]) || $e[$sid]['status'] === 'proposed') { $e[$sid] = ai_on_entry_new($src[$sid], $pr); $n++; }
        $rev = (int)$x['m']['revision'] + 1;
        $pdo->prepare("UPDATE aiimg_onto_maps SET entries_json=?, revision=?, updated_by=?, updated_at=? WHERE id=?")->execute([ai_ds_json((object)$e), $rev, $uid, $now, (int)$x['m']['id']]);
        return ['ok' => true, 'revision' => $rev, 'proposed' => $n];
    }
    case 'map_decide': {   // {id, revision, items: [{source_id, decision: accept|reject|set|reset, target?, relation?, note?}]}
        $x = ai_on_map_ctx($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $x['p'], 'edit_meta', $uid, 'map_decide');
        if ((int)($in['revision'] ?? -1) !== (int)$x['m']['revision']) ai_pj_fail(409, 'A correspondência foi alterada entretanto: recarrega');
        $items = $in['items'] ?? null;
        if (!is_array($items) || !$items || count($items) > 5000) ai_pj_fail(422, 'items: lista de decisões (até 5000)');
        $src = ai_on_src_classes($pdo, $x['src']);
        $tc = ai_on_classes($x['tgt']['doc']);
        $e = $x['entries'];
        $cnt = ['accept' => 0, 'reject' => 0, 'set' => 0, 'reset' => 0];
        foreach ($items as $it) {
            $sid = $it['source_id'] ?? null;
            $dec = (string)($it['decision'] ?? '');
            if (!is_int($sid) || !isset($cnt[$dec])) ai_pj_fail(422, 'Cada decisão: source_id e decision (accept, reject, set, reset)');
            if (!isset($src[$sid]) && $dec !== 'reset') ai_pj_fail(422, "A classe de origem $sid não existe");
            $en = $e[$sid] ?? (isset($src[$sid]) ? ai_on_entry_new($src[$sid], ai_on_propose([$sid => $src[$sid]], $tc)[$sid]) : null);
            if ($dec === 'reset') {
                if (!isset($src[$sid])) unset($e[$sid]);
                else $e[$sid] = ai_on_entry_new($src[$sid], ai_on_propose([$sid => $src[$sid]], $tc)[$sid]);
                $cnt['reset']++;
                continue;
            }
            if ($dec === 'set') {
                $rel = (string)($it['relation'] ?? '');
                if (!isset(AI_ON_MAP_REL[$rel])) ai_pj_fail(422, 'Relação: ' . implode(', ', array_keys(AI_ON_MAP_REL)));
                $t = $it['target'] ?? null;
                if (in_array($rel, ['unknown', 'ignore'], true)) $t = null;
                elseif (!is_int($t) || !isset($tc[$t])) ai_pj_fail(422, "Classe de destino inexistente para {$src[$sid]['name']}");
                $en['target'] = $t;
                $en['relation'] = $rel;
                $en['reasons'] = ['escolhida por uma pessoa'];
            } elseif ($dec === 'accept' && $en['target'] === null && !in_array($en['relation'], ['unknown', 'ignore'], true))
                ai_pj_fail(422, "\"{$src[$sid]['name']}\" não tem proposta: escolhe a classe de destino");
            $en['status'] = $dec === 'reject' ? 'rejected' : 'accepted';
            if ($dec === 'reject') { $en['target'] = null; $en['relation'] = 'unknown'; }
            $en['source_name'] = $src[$sid]['name'];
            $en['target_name'] = $en['target'] !== null ? $tc[$en['target']]['name'] : null;
            $en['decided_by'] = $uid;
            $en['decided_at'] = $now;
            $note = ai_pj_text($it['note'] ?? '', 300);
            if ($note !== '') $en['note'] = $note; else unset($en['note']);
            $e[$sid] = $en;
            $cnt[$dec]++;
        }
        $rev = (int)$x['m']['revision'] + 1;
        $pdo->prepare("UPDATE aiimg_onto_maps SET entries_json=?, revision=?, updated_by=?, updated_at=? WHERE id=?")->execute([ai_ds_json((object)$e), $rev, $uid, $now, (int)$x['m']['id']]);
        ai_pj_audit($pdo, $uid, (int)$x['p']['id'], 'mapping.decide', "mapping:{$x['m']['id']}", ['name' => $x['src']['name'] . ' → ' . $x['tgt']['name']] + array_filter($cnt));
        return ['ok' => true, 'revision' => $rev, 'conflicts' => ai_on_map_conflicts($e, $src, $tc, $x['tgt']['doc']['relations'] ?? [])];
    }
    case 'cov_get': {   // ?dataset_id&image → cobertura efectiva e histórico
        $c = ai_ds_ctx($pdo, (int)($get['dataset_id'] ?? 0), $uid, $isAdmin);
        $sha = (string)($get['image'] ?? '');
        if (!$hex($sha)) ai_pj_fail(422, 'image: SHA-256');
        $eff = ai_cov_eff_one(ai_cov_records($pdo, $c['id'], [$sha], null)[$sha] ?? null, ai_agg_ann_rows($pdo, $c['id'], [$sha], null, ['pending', 'validated'])[$sha] ?? []);
        $st = $pdo->prepare("SELECT revision, status, data_json, origin, set_by, set_at FROM aiimg_an_coverage WHERE dataset_id=? AND image_sha256=? ORDER BY revision DESC");
        $st->execute([$c['id'], $sha]);
        $eff['set_by'] = isset($eff['set_by']) ? $uname($eff['set_by']) : null;
        return ['coverage' => $eff, 'history' => array_map(fn($r) => ['revision' => (int)$r['revision'], 'status' => $r['status'], 'data' => json_decode($r['data_json'], true),
                                                                       'origin' => $r['origin'], 'by' => $uname($r['set_by']), 'at' => $r['set_at']], $st->fetchAll(PDO::FETCH_ASSOC))];
    }
    case 'cov_items': {   // ?dataset_id&images=sha,sha… (até 200) → estado por imagem (para as listas)
        $c = ai_ds_ctx($pdo, (int)($get['dataset_id'] ?? 0), $uid, $isAdmin);
        $shas = array_values(array_filter(explode(',', (string)($get['images'] ?? '')), $hex));
        if (count($shas) > 200) ai_pj_fail(422, 'Até 200 imagens');
        $rec = ai_cov_records($pdo, $c['id'], $shas, null);
        $ann = ai_agg_ann_rows($pdo, $c['id'], $shas, null, ['pending', 'validated']);
        $out = [];
        foreach ($shas as $s) { $e = ai_cov_eff_one($rec[$s] ?? null, $ann[$s] ?? []); $out[$s] = ['status' => $e['status'], 'explicit' => $e['explicit'], 'complete' => count($e['complete']), 'absent' => count($e['absent']), 'partial' => count($e['partial'])]; }
        return ['items' => (object)$out];
    }
    case 'cov_set': {   // {dataset_id, images: [sha…] | version_id + filter, coverage: {status, complete, absent, partial, types, note}}
        $c = ai_ds_ctx($pdo, (int)($in['dataset_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'annotate', $uid, 'cov_set');
        $ont = ai_on_classes(ai_on_doc_of($c['d']));
        [$data, $e] = ai_cov_input($in['coverage'] ?? null, $ont);
        if ($e) ai_pj_fail(422, $e);
        if (isset($in['images'])) {
            if (!is_array($in['images']) || count($in['images']) > AI_COV_MAX || array_filter($in['images'], fn($s) => !$hex($s))) ai_pj_fail(422, 'images: lista de SHA-256 (até ' . AI_COV_MAX . ')');
            $shas = array_values(array_unique($in['images']));
        } else {
            $v = ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE id=? AND dataset_id=?", [(int)($in['version_id'] ?? 0), $c['id']]);
            if (!$v) ai_pj_fail(404, 'Versão não encontrada neste dataset');
            $f = is_array($in['filter'] ?? null) ? $in['filter'] : [];
            [$w, $args] = ai_ds_where($f);
            if (isset($f['split']) && isset(AI_DS_SPLITS[$f['split']])) { $w[] = 'm.split=?'; $args[] = $f['split']; }
            $st = $pdo->prepare("SELECT DISTINCT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?" . ($w ? ' AND ' . implode(' AND ', $w) : ''));
            $st->execute(array_merge([(int)$v['id']], $args));
            $shas = $st->fetchAll(PDO::FETCH_COLUMN);
            if (count($shas) > AI_COV_MAX) ai_pj_fail(422, 'Demasiadas imagens no filtro (até ' . AI_COV_MAX . ' por pedido)');
        }
        if (!$shas) ai_pj_fail(422, 'Nenhuma imagem');
        $inDs = [];
        foreach (array_chunk($shas, 400) as $ch) {
            $st = $pdo->prepare("SELECT DISTINCT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id JOIN aiimg_ds_versions v ON v.id=m.version_id WHERE v.dataset_id=? AND i.sha256 IN (" . implode(',', array_fill(0, count($ch), '?')) . ")");
            $st->execute(array_merge([$c['id']], $ch));
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $s) $inDs[$s] = true;
        }
        $out = array_values(array_filter($shas, fn($s) => !isset($inDs[$s])));
        $ok = array_values(array_filter($shas, fn($s) => isset($inDs[$s])));
        $pdo->beginTransaction();
        $r = ai_cov_write($pdo, $c['id'], $ok, $data, 'human', $uid, ai_agg_ann_rows($pdo, $c['id'], $ok, null, ['pending', 'validated']), $ont);
        foreach ($out as $s) $r['refused'][] = ['image' => $s, 'why' => 'a imagem não faz parte do dataset'];
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'coverage.set', "dataset:{$c['id']}", ['name' => $c['d']['name'], 'status' => $data['status'], 'images' => $r['set'], 'refused' => count($r['refused'])]);
        $pdo->commit();
        return ['ok' => true, 'set' => $r['set'], 'unchanged' => $r['unchanged'], 'refused_total' => count($r['refused']), 'refused' => array_slice($r['refused'], 0, 100)];
    }
    case 'cov_summary': {   // ?version_id[&statuses=pending,validated]
        $c = ai_ds_version_ctx($pdo, (int)($get['version_id'] ?? 0), $uid, $isAdmin);
        $sts = array_values(array_intersect(explode(',', (string)($get['statuses'] ?? 'pending,validated')), ['pending', 'validated', 'rejected'])) ?: ['pending', 'validated'];
        return ai_cov_summary($pdo, $c, $sts) + ['aggregate' => ai_agg_is($pdo, $c['id']), 'states' => AI_COV_STATES, 'status' => AI_COV_STATUS];
    }
    case 'agg_create': {   // {project_id, name, description, modality, ontology?, ontology_id?, revision?}
        $r = ai_ds_api($pdo, 'dataset_save', 'POST', $uid, $isAdmin, $names, ['project_id' => (int)($in['project_id'] ?? 0), 'name' => $in['name'] ?? '', 'description' => $in['description'] ?? '',
                                                                               'modality' => $in['modality'] ?? 'rgb', 'ontology' => $in['ontology'] ?? null,
                                                                               'provenance' => ['source' => 'agregação de datasets', 'method' => 'referências (sem cópias)']], []);
        $did = (int)$r['id'];
        $pdo->prepare("INSERT INTO aiimg_aggregates (dataset_id, created_by, created_at) VALUES (?,?,?)")->execute([$did, $uid, $now]);
        $c = ai_ds_ctx($pdo, $did, $uid, $isAdmin);
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'aggregate.create', "dataset:$did", ['name' => $c['d']['name']]);
        if (!empty($in['ontology_id'])) ai_on_adopt($pdo, $c, ai_on_row($pdo, (int)$in['ontology_id'], $uid, $isAdmin)['o'], isset($in['revision']) ? (int)$in['revision'] : null, $uid);
        return ['ok' => true, 'id' => $did];
    }
    case 'agg_get': {   // ?dataset_id[&version_id]
        $c = ai_ds_ctx($pdo, (int)($get['dataset_id'] ?? 0), $uid, $isAdmin);
        if (!ai_agg_is($pdo, $c['id'])) ai_pj_fail(404, 'Não é um dataset agregado');
        $v = !empty($get['version_id']) ? ai_pj_row($pdo, "SELECT * FROM aiimg_ds_versions WHERE id=? AND dataset_id=?", [(int)$get['version_id'], $c['id']])
                                        : ai_pj_row($pdo, "SELECT * FROM aiimg_ds_versions WHERE dataset_id=? ORDER BY (status='draft') DESC, id DESC LIMIT 1", [$c['id']]);
        if (!$v) ai_pj_fail(404, 'Versão não encontrada');
        $vid = (int)$v['id'];
        $snap = $v['status'] === 'published' ? (json_decode((string)$v['header_json'], true)['aggregate'] ?? null) : null;
        $srcs = ai_agg_sources($pdo, $c['d'], $vid, $snap);
        $st = $pdo->prepare("SELECT src_dataset_id, src_collection_id, COUNT(*) AS n FROM aiimg_agg_members WHERE version_id=? GROUP BY src_dataset_id, src_collection_id");
        $st->execute([$vid]);
        $cnt = $st->fetchAll(PDO::FETCH_ASSOC);
        $st = $pdo->prepare("SELECT a.dataset_id, a.type, COUNT(*) AS n FROM aiimg_annotations a JOIN aiimg_agg_members g ON g.sha256=a.image_sha256 AND g.src_dataset_id=a.dataset_id
                             WHERE g.version_id=? AND a.is_current=1 AND a.status<>'rejected' GROUP BY a.dataset_id, a.type");
        $st->execute([$vid]);
        $types = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $types[(int)$r['dataset_id']][$r['type']] = (int)$r['n'];
        $out = [];
        foreach ($cnt as $r) {
            $sd = (int)$r['src_dataset_id'];
            if ($sd) {
                $s = $srcs[$sd] ?? ['name' => '?', 'mapping_id' => null, 'conflicts' => [], 'pending' => null];
                $m = $s['mapping_id'] ? ai_pj_row($pdo, "SELECT * FROM aiimg_onto_maps WHERE id=?", [$s['mapping_id']]) : null;
                $vers = $pdo->prepare("SELECT DISTINCT v.number FROM aiimg_agg_members g JOIN aiimg_ds_versions v ON v.id=g.src_version_id WHERE g.version_id=? AND g.src_dataset_id=?");
                $vers->execute([$vid, $sd]);
                $out[] = ['kind' => 'dataset', 'dataset_id' => $sd, 'name' => $s['name'], 'versions' => array_map('intval', $vers->fetchAll(PDO::FETCH_COLUMN)), 'images' => (int)$r['n'],
                          'annotation_types' => (object)($types[$sd] ?? []), 'mapping' => $m ? ai_on_map_public($pdo, $m) : null, 'mapping_revision_used' => $s['mapping_revision'],
                          'pending_classes' => $s['pending'] ?? null, 'errors' => count(array_filter($s['conflicts'], fn($x) => $x['severity'] === 'error'))];
            } else {
                $col = ai_pj_row($pdo, "SELECT name FROM aiimg_collections WHERE id=?", [(int)$r['src_collection_id']]);
                $out[] = ['kind' => 'collection', 'collection_id' => (int)$r['src_collection_id'], 'name' => $col['name'] ?? '?', 'images' => (int)$r['n']];
            }
        }
        $st = $pdo->prepare("SELECT COUNT(*) FROM (SELECT sha256 FROM aiimg_agg_members WHERE version_id=? GROUP BY sha256 HAVING COUNT(*)>1) x");
        $st->execute([$vid]);
        return ['version' => ['id' => $vid, 'status' => $v['status'], 'number' => $v['number'] === null ? null : (int)$v['number']], 'snapshot' => $snap ? ['as_of' => $snap['as_of'], 'conflicts_accepted' => $snap['conflicts_accepted'] ?? false] : null,
                'sources' => $out, 'multi_source_images' => (int)$st->fetchColumn(), 'adopted' => ai_on_doc_of($c['d'])['adopted'] ?? null,
                'can_edit' => (bool)$c['home'] && ai_pj_can($c['home'], 'edit_refs') && $v['status'] === 'draft', 'can_map' => (bool)$c['home'] && ai_pj_can($c['home'], 'edit_meta')];
    }
    case 'agg_source_add': {   // {dataset_id, source_version_id | collection_id, filter?, split: keep|none|train|val|test}
        $c = ai_ds_ctx($pdo, (int)($in['dataset_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'edit_refs', $uid, 'agg_source_add');
        if (!ai_agg_is($pdo, $c['id'])) ai_pj_fail(409, 'Não é um dataset agregado');
        $dv = ai_pj_row($pdo, "SELECT * FROM aiimg_ds_versions WHERE dataset_id=? AND status='draft'", [$c['id']]);
        if (!$dv) ai_pj_fail(409, 'Cria primeiro uma versão de trabalho do agregado');
        $vid = (int)$dv['id'];
        $split = (string)($in['split'] ?? 'keep');
        if ($split !== 'keep' && !isset(AI_DS_SPLITS[$split])) ai_pj_fail(422, 'Split: keep ou ' . implode(', ', array_keys(AI_DS_SPLITS)));
        $f = is_array($in['filter'] ?? null) ? $in['filter'] : [];
        unset($f['collection_id']);
        $sd = $sv = $sc = 0;
        if (!empty($in['source_version_id'])) {
            $s = ai_ds_version_ctx($pdo, (int)$in['source_version_id'], $uid, $isAdmin);
            if ($s['v']['status'] !== 'published') ai_pj_fail(409, 'Só se agregam versões publicadas (imutáveis)');
            if ($s['id'] === $c['id']) ai_pj_fail(422, 'Um agregado não é origem de si próprio');
            if (ai_agg_is($pdo, $s['id'])) ai_pj_fail(409, 'A origem é um agregado: acrescenta as origens dele directamente (as anotações estão nelas)');
            if (!ai_on_visible_from($pdo, $s['d'], (int)$c['d']['project_id'])) ai_pj_fail(403, 'A origem não é deste projecto nem está partilhada com ele: partilha-a primeiro (página Projects), para que os membros do projecto possam ver as imagens e anotações');
            [$sd, $sv] = [$s['id'], (int)$s['v']['id']];
            [$w, $args] = ai_ds_where($f);
            $st = $pdo->prepare("SELECT i.id, i.sha256, m.split FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?" . ($w ? ' AND ' . implode(' AND ', $w) : '') . " ORDER BY i.id");
            $st->execute(array_merge([$sv], $args));
            $what = $s['d']['name'] . ' v' . $s['v']['number'];
        } else {
            $cc = ai_ds_coll_ctx($pdo, (int)($in['collection_id'] ?? 0), $uid, $isAdmin);
            if ((int)$cc['c']['project_id'] !== (int)$c['d']['project_id']) ai_pj_fail(403, 'A colecção não é deste projecto');
            $sc = (int)$cc['c']['id'];
            [$w, $args] = ai_ds_where($f + ['collection_id' => $sc]);
            $st = $pdo->prepare("SELECT i.id, i.sha256, 'none' AS split FROM aiimg_items i WHERE " . implode(' AND ', $w) . " ORDER BY i.id");
            $st->execute($args);
            $what = 'colecção ' . $cc['c']['name'] . ' (sem anotações)';
        }
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 200000) ai_pj_fail(422, 'Demasiadas imagens de uma vez (até 200 000): usa um filtro');
        $st = $pdo->prepare("SELECT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?");
        $st->execute([$vid]);
        $have = array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
        $insM = $pdo->prepare(ai_ds_ignore($pdo) . " INTO aiimg_ds_members (version_id, item_id, split) VALUES (?,?,?)");
        $insA = $pdo->prepare(ai_ds_ignore($pdo) . " INTO aiimg_agg_members (version_id, sha256, src_dataset_id, src_collection_id, src_version_id, item_id) VALUES (?,?,?,?,?,?)");
        $added = $linked = 0;
        $pdo->beginTransaction();
        foreach ($rows as $r) {
            if (!isset($have[$r['sha256']])) { $insM->execute([$vid, (int)$r['id'], $split === 'keep' ? $r['split'] : $split]); $have[$r['sha256']] = true; $added++; }
            $insA->execute([$vid, $r['sha256'], $sd, $sc, $sv, (int)$r['id']]);
            if ($insA->rowCount() && !$added) $linked++;
        }
        $linked = count($rows) - $added;
        $mid = null;
        if ($sd) {
            $m = ai_agg_find_map($pdo, $c['d'], $sd);
            if ($m) $mid = (int)$m['id'];
            elseif ($c['home'] && ai_pj_can($c['home'], 'edit_meta')) $mid = ai_on_api($pdo, 'map_create', 'POST', $uid, $isAdmin, $names, ['source_dataset_id' => $sd, 'target_kind' => 'dataset', 'target_id' => $c['id']], [])['id'];
        }
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'aggregate.add', "dataset:{$c['id']}", ['name' => $c['d']['name'], 'from' => $what, 'items' => $added, 'linked' => $linked]);
        $pdo->commit();
        return ['ok' => true, 'added' => $added, 'already' => $linked, 'mapping_id' => $mid, 'counts' => ai_ds_counts($pdo, $vid)];
    }
    case 'agg_source_remove': {   // {dataset_id, source_dataset_id | collection_id} — só a versão de trabalho; as imagens que nenhuma outra origem tem saem
        $c = ai_ds_ctx($pdo, (int)($in['dataset_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'edit_refs', $uid, 'agg_source_remove');
        $dv = ai_pj_row($pdo, "SELECT * FROM aiimg_ds_versions WHERE dataset_id=? AND status='draft'", [$c['id']]);
        if (!$dv || !ai_agg_is($pdo, $c['id'])) ai_pj_fail(409, 'Sem versão de trabalho de um agregado');
        $vid = (int)$dv['id'];
        $sd = (int)($in['source_dataset_id'] ?? 0);
        $sc = (int)($in['collection_id'] ?? 0);
        $pdo->beginTransaction();
        $st = $pdo->prepare("DELETE FROM aiimg_agg_members WHERE version_id=? AND src_dataset_id=? AND src_collection_id=?");
        $st->execute([$vid, $sd, $sd ? 0 : $sc]);
        $gone = $st->rowCount();
        $st = $pdo->prepare("SELECT m.item_id FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND NOT EXISTS (SELECT 1 FROM aiimg_agg_members g WHERE g.version_id=? AND g.sha256=i.sha256)");
        $st->execute([$vid, $vid]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_chunk($ids, 500) as $ch) $pdo->prepare("DELETE FROM aiimg_ds_members WHERE version_id=? AND item_id IN (" . implode(',', array_fill(0, count($ch), '?')) . ")")->execute(array_merge([$vid], $ch));
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'aggregate.remove', "dataset:{$c['id']}", ['name' => $c['d']['name'], 'source' => $sd ?: "colecção $sc", 'items' => count($ids)]);
        $pdo->commit();
        return ['ok' => true, 'unlinked' => $gone, 'removed' => count($ids), 'counts' => ai_ds_counts($pdo, $vid)];
    }
    case 'agg_image': {   // ?version_id&image[&statuses] — o que um agregado (ou um dataset) tem para uma imagem
        $c = ai_ds_version_ctx($pdo, (int)($get['version_id'] ?? 0), $uid, $isAdmin);
        $sha = (string)($get['image'] ?? '');
        if (!$hex($sha)) ai_pj_fail(422, 'image: SHA-256');
        $sts = array_values(array_intersect(explode(',', (string)($get['statuses'] ?? 'pending,validated')), ['pending', 'validated', 'rejected'])) ?: ['pending', 'validated'];
        foreach (ai_cov_lines($pdo, $c, $sts, true, [$sha]) as [, $doc, $line]) return ['document' => $doc, 'coverage' => $line, 'classes' => array_values(ai_on_classes(ai_on_doc_of($c['d'])))];
        ai_pj_fail(404, 'A imagem não faz parte desta versão');
    }
    }
    ai_pj_fail(400, 'Acção desconhecida');
}
