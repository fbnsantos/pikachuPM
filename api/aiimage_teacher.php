<?php
// api/aiimage_teacher.php — Teacher–Student (página Teacher–Student): um ou vários modelos professores ajudam a treinar um modelo estudante mais leve.
// Duas técnicas diferentes, que se podem usar em separado ou juntas:
//   pseudo-labeling         os professores escrevem ANOTAÇÕES em imagens por anotar; o estudante treina com elas como se fossem dados. Serve qualquer professor que devolva caixas.
//   knowledge distillation  o professor corre DURANTE o treino e o estudante imita as saídas (logits) ou as características (features) dele. Não escreve anotações; exige modelos compatíveis.
//   ts_options / ts_create / ts_list / ts_get      estudos: classes, professores, estudante e regras
//   ts_round       ciclo: cada professor prevê as mesmas imagens, comparam-se na validação e juntam-se em pseudo-labels (pkactive.pseudo)
//   ts_items       imagens de um ciclo, com o que se propõe
//   ts_review      grava as propostas (por validar) e cria uma tarefa de revisão humana
//   ts_train       treina um estudante (Training Manager) com anotações humanas, pseudo-labels aceites e/ou destilação
//   ts_export / ts_measure / ts_download           ONNX, NCNN e INT8; medir em servidores ou num Raspberry Pi emparelhado
//   ts_compare     estudantes e variantes: precisão contra latência, memória e dimensão, com limites
//   ts_cancel / ts_close
// Regras:
//   • O teste nunca entra: nem para comparar professores, nem para escolher limiares, nem para receber pseudo-labels, nem para calibrar ou medir variantes.
//   • Pseudo-labels não são anotações validadas: as aceites ficam só no pedido de treino, com a origem; as que vão para revisão entram como propostas pendentes.
//   • O que uma pessoa anotou, verificou ou rejeitou ganha sempre. Uma imagem sem detecções não se trata como vazia. Uma com dúvidas espera por uma pessoa.
//   • Nada corre no PK. Só se carregam pesos aprovados, ou produzidos por um treino da própria pessoa.
// Funções testadas sobre SQLite em tests/aiimage/test_teacher.py.

require_once __DIR__ . '/aiimage_training.php';

const AI_TS_ACTIONS = ['ts_options', 'ts_create', 'ts_list', 'ts_get', 'ts_round', 'ts_items', 'ts_review', 'ts_train', 'ts_cancel', 'ts_close', 'ts_exports', 'ts_export', 'ts_measure', 'ts_compare'];
const AI_TS_GET = ['ts_options', 'ts_list', 'ts_get', 'ts_items', 'ts_exports', 'ts_compare'];
const AI_TS_PSEUDO = 'pkteacher-pseudo/1';
const AI_TS_EXPORT = 'pktrain-export/1';
const AI_TS_MEASURE = 'pkedge-measure/1';
const AI_TS_IMAGES_MAX = 5000;       // por ciclo, com a validação (limite de uma lista explícita nos lotes)
const AI_TS_VAL_MAX = 2000;
const AI_TS_REVIEW_MAX = 500;
const AI_TS_TEACHERS_MAX = 5;
const AI_TS_STALE_MIN = 10;
const AI_TS_KINDS = ['gd' => ['label' => 'Grounding DINO', 'pkg' => 'pkgrounding', 'dir' => 'grounding'], 'sam' => ['label' => 'SAM 3', 'pkg' => 'pksam3', 'dir' => 'sam3'], 'tr' => ['label' => 'Modelo treinado no PK', 'pkg' => null, 'dir' => null]];
const AI_TS_VARIANTS = ['yolo' => ['onnx', 'onnx-int8', 'ncnn', 'ncnn-fp16'], 'rtdetr' => ['onnx', 'onnx-int8'], 'libre' => ['onnx', 'onnx-int8'], 'h2detr' => ['onnx', 'onnx-int8']];
const AI_TS_VARIANT_TXT = [
    'onnx' => ['ONNX (32 bits)', 'Corre em quase tudo (ONNX Runtime): PC, servidor, Raspberry Pi.'],
    'onnx-int8' => ['ONNX INT8', 'Convoluções em 8 bits: ficheiro mais pequeno e, em geral, mais rápido em ARM. Pode perder precisão: mede antes de usar.'],
    'ncnn' => ['NCNN (32 bits)', 'Motor optimizado para ARM; adequado ao Raspberry Pi 4.'],
    'ncnn-fp16' => ['NCNN FP16', 'Metade do tamanho; adequado ao Raspberry Pi 5.'],
];
const AI_TS_METHODS = ['features' => 'características (features)', 'logits' => 'saídas (logits)', 'both' => 'logits e features'];

function ai_ts_schema(PDO $pdo): void {
    $lite = ai_ds_sqlite($pdo);
    $id = $lite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $dt = $lite ? 'TEXT' : 'DATETIME'; $big = $lite ? 'TEXT' : 'MEDIUMTEXT';
    $o = $lite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $ix = fn(string $s) => $lite ? '' : ", $s";
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ts_studies (id $id, uuid CHAR(36) NOT NULL UNIQUE, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, name VARCHAR(120) NOT NULL, config_json $big NOT NULL, status VARCHAR(12) NOT NULL,
        created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL" . $ix('INDEX idx_ds (dataset_id, id)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ts_rounds (id $id, uuid CHAR(36) NOT NULL UNIQUE, study_id INT NOT NULL, number INT NOT NULL, status VARCHAR(12) NOT NULL, config_json $big NOT NULL, result_json $big NULL, job_uuid CHAR(36) NULL, task_id INT NULL,
        error VARCHAR(500) NULL, created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL" . $ix('UNIQUE KEY uq_num (study_id, number), INDEX idx_st (status)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ts_items (round_id INT NOT NULL, sha256 CHAR(64) NOT NULL, state VARCHAR(8) NOT NULL, score DOUBLE NOT NULL DEFAULT 0, w INT NULL, h INT NULL, labels_json $big NULL, task_id INT NULL, PRIMARY KEY (round_id, sha256)" . $ix('INDEX idx_state (round_id, state, score)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ts_trains (study_id INT NOT NULL, round_id INT NULL, train_uuid CHAR(36) NOT NULL PRIMARY KEY)$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ts_exports (id $id, uuid CHAR(36) NOT NULL UNIQUE, train_uuid CHAR(36) NOT NULL, project_id INT NOT NULL, dataset_id INT NOT NULL, status VARCHAR(12) NOT NULL, config_json $big NOT NULL, result_json $big NULL, job_uuid CHAR(36) NULL, run_key VARCHAR(40) NULL,
        error VARCHAR(500) NULL, created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL" . $ix('INDEX idx_train (train_uuid), INDEX idx_st (status), INDEX idx_ds (dataset_id)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ts_measures (id $id, uuid CHAR(36) NOT NULL UNIQUE, export_id INT NOT NULL, variant VARCHAR(16) NOT NULL, status VARCHAR(12) NOT NULL, config_json $big NOT NULL, result_json $big NULL, error VARCHAR(500) NULL,
        created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL" . $ix('INDEX idx_ex (export_id), INDEX idx_st (status)') . ")$o");
}

// ───────────────────────── regras puras ─────────────────────────
function ai_ts_num($v, float $lo, float $hi, ?float $def, string $k): ?float {
    if ($v === null || $v === '') return $def;
    if ((!is_int($v) && !is_float($v)) || !is_finite((float)$v) || $v < $lo || $v > $hi) ai_pj_fail(422, "$k: número entre $lo e $hi");
    return (float)$v;
}
function ai_ts_policy($p): array {
    $p = is_array($p) ? $p : [];
    if ($x = array_diff(array_keys($p), ['mode', 'precision', 'accept', 'doubt', 'iou', 'agree', 'assume_complete', 'max_images'])) ai_pj_fail(422, 'Regra desconhecida: ' . mb_substr(implode(', ', $x), 0, 80));
    $mode = $p['mode'] ?? 'fixed';
    if (!in_array($mode, ['fixed', 'precision'], true)) ai_pj_fail(422, 'mode: fixed (limiar de confiança) ou precision (precisão pretendida)');
    $o = ['mode' => $mode, 'precision' => $mode === 'precision' ? ai_ts_num($p['precision'] ?? null, 0.5, 1, 0.9, 'precision') : null, 'accept' => ai_ts_num($p['accept'] ?? null, 0.05, 1, 0.6, 'accept'), 'doubt' => ai_ts_num($p['doubt'] ?? null, 0.01, 1, 0.3, 'doubt'),
          'iou' => ai_ts_num($p['iou'] ?? null, 0.3, 0.95, 0.55, 'iou'), 'agree' => (int)ai_ts_num($p['agree'] ?? null, 1, AI_TS_TEACHERS_MAX, 1, 'agree'), 'assume_complete' => !empty($p['assume_complete']), 'max_images' => (int)ai_ts_num($p['max_images'] ?? null, 1, AI_TS_IMAGES_MAX, 2000, 'max_images')];
    if ($mode === 'fixed' && $o['doubt'] > $o['accept']) ai_pj_fail(422, 'O limiar de dúvida não pode ser maior do que o de aceitação');
    return $o;
}
function ai_ts_iou(array $a, array $b): float {
    $w = min($a[2], $b[2]) - max($a[0], $b[0]); $h = min($a[3], $b[3]) - max($a[1], $b[1]);
    if ($w <= 0 || $h <= 0) return 0.0;
    $u = ($a[2] - $a[0]) * ($a[3] - $a[1]) + ($b[2] - $b[0]) * ($b[3] - $b[1]) - $w * $h;
    return $u > 0 ? $w * $h / $u : 0.0;
}
// Família YOLO do modelo de onde partiu tudo (yolo11, yolov8…); null = não se sabe (o plugin confirma ao arrancar)
function ai_ts_family(PDO $pdo, string $id, string $ver): ?string {
    [$id, $m] = ai_ts_root($pdo, $id, $ver);
    foreach (array_merge([$id], array_column($m['weights'] ?? [], 'name')) as $s) if (preg_match('/yolo(v?\d+)/i', (string)$s, $x)) return 'yolo' . strtolower($x[1]);
    return null;
}
// Modelo de onde partiu tudo (o primeiro que não foi treinado no PK) → [id, manifesto]
function ai_ts_root(PDO $pdo, string $id, string $ver): array {
    for ($k = 0; $k < 20; $k++) {
        $r = ai_pj_row($pdo, 'SELECT config_json FROM aiimg_tr_runs WHERE model_id=? AND model_version=?', [$id, $ver]);
        if (!$r) break;
        $b = json_decode($r['config_json'], true)['base']; $id = $b['id']; $ver = $b['version'];
    }
    return [$id, json_decode(ai_mr_version($pdo, $id, $ver)['manifest'] ?? '', true) ?: []];
}
// Que destilação é possível entre este professor e este estudante → {methods[], reason}. $t: professor (ai_ts_teacher); $sel: classes do estudante por ordem de índice.
function ai_ts_kd(PDO $pdo, array $t, string $fw, ?array $base, array $sel): array {
    $no = fn(string $m) => ['methods' => [], 'reason' => $m];
    if ($t['kind'] !== 'tr') return $no("O {$t['label']} é um modelo de vocabulário aberto: as saídas e a arquitectura dele não correspondem às do estudante. Usa-o para pseudo-labels.");
    if ($t['framework'] !== $fw) return $no('O professor é ' . AI_TR_FW[$t['framework']]['label'] . ' e o estudante ' . AI_TR_FW[$fw]['label'] . ': as arquitecturas não são compatíveis. Usa-o para pseudo-labels.');
    if (!in_array($fw, ['yolo', 'rtdetr'], true)) return $no('Com ' . AI_TR_FW[$fw]['label'] . ' ainda não há destilação. Usa o professor para pseudo-labels.');
    if ($t['classes'] !== $sel) return $no('O professor não foi treinado exactamente com as mesmas classes. Usa-o para pseudo-labels.');
    if ($fw === 'yolo') {
        $a = ai_ts_family($pdo, $t['model_id'], $t['model_version']); $b = $base ? ai_ts_family($pdo, (string)($base['id'] ?? ''), (string)($base['version'] ?? '')) : null;
        if ($a && $b && $a !== $b) return $no("Professor ($a) e estudante ($b) têm de ser da mesma família YOLO.");
        return ['methods' => ['features'], 'reason' => 'Em YOLO destilam-se características (a implementação da própria Ultralytics); por logits não está disponível.'];
    }
    foreach ([[$t['model_id'], $t['model_version']], $base ? [(string)($base['id'] ?? ''), (string)($base['version'] ?? '')] : null] as $x) if ($x) {   // o pacote confirma ao arrancar
        [$id, $m] = ai_ts_root($pdo, $x[0], $x[1]);
        if (preg_match('/lw-?detr|efficientdet/i', implode(' ', array_merge([$id, $m['source']['ref'] ?? ''], array_column($m['weights'] ?? [], 'name'))))) return $no('Só há destilação entre modelos RT-DETR; LW-DETR e EfficientDet ficam de fora. Usa o professor para pseudo-labels.');
    }
    return ['methods' => ['logits', 'features', 'both'], 'reason' => null];
}
// Frente de Pareto (mAP maior, latência menor) e a melhor opção dentro dos limites. $rows: [{ap, ms, size, rss}] já comparáveis (mesma referência, mesmo dispositivo).
function ai_ts_pareto(array $rows, array $lim = []): array {
    $fit = fn($r) => (!isset($lim['ms']) || $r['ms'] <= $lim['ms']) && (!isset($lim['size']) || $r['size'] <= $lim['size']) && (!isset($lim['rss']) || ($r['rss'] !== null && $r['rss'] <= $lim['rss'])) && (!isset($lim['ap']) || $r['ap'] >= $lim['ap']);
    $best = null;
    foreach ($rows as $i => &$r) {
        $r['front'] = true;
        foreach ($rows as $j => $q) if ($i !== $j && $q['ap'] >= $r['ap'] && $q['ms'] <= $r['ms'] && ($q['ap'] > $r['ap'] || $q['ms'] < $r['ms'])) { $r['front'] = false; break; }
        $r['fits'] = $fit($r);
        if ($r['fits'] && ($best === null || [$r['ap'], -$r['ms'], -$r['size']] > [$rows[$best]['ap'], -$rows[$best]['ms'], -$rows[$best]['size']])) $best = $i;
    }
    return [$rows, $best];
}

// ───────────────────────── dados ─────────────────────────
// O que uma pessoa já decidiu numa imagem → {known, anns, rejected}; 'full' = tudo verificado (vai como anotação humana); null = não se pode completar com caixas (há máscaras sem objectos separados)
function ai_ts_human(?array $x, array $sel, bool $assume) {
    if (!$x) return ['known' => [], 'anns' => [], 'rejected' => []];
    if (in_array(null, $x['nobox'], true) || array_intersect($sel, $x['nobox'])) return null;
    $known = in_array($x['cov']['status'] ?? null, ['partial', 'complete', 'empty'], true) ? $x['cov']['known'] : ($assume && $x['n'] > 0 && !$x['cov'] ? $sel : []);
    $known = array_values(array_intersect($sel, array_map('intval', $known)));
    if (count($known) === count($sel)) return 'full';
    $f = fn(array $l, bool $any) => array_values(array_map(fn($a) => ['class' => $a['class'], 'box' => $a['box']], array_filter($l, fn($a) => in_array($a['class'], $sel, true) || ($any && $a['class'] === null))));
    return ['known' => $known, 'anns' => $f($x['anns'], false), 'rejected' => $f($x['rejected'], true)];
}
// Linhas de treino com pseudo-labels de um ciclo, com o estado de AGORA das anotações humanas
function ai_ts_pseudo_rows(PDO $pdo, int $round, int $did, array $all, array $sel, bool $assume): Generator {
    $st = $pdo->prepare("SELECT sha256, labels_json FROM aiimg_ts_items WHERE round_id=? AND state='auto' ORDER BY sha256"); $st->execute([$round]);
    foreach (array_chunk($st->fetchAll(PDO::FETCH_ASSOC), 1000) as $ch) {
        [$A] = ai_al_annotations($pdo, $did, array_column($ch, 'sha256'), $all);
        foreach ($ch as $r) {
            $h = ai_ts_human($A[$r['sha256']] ?? null, $sel, $assume);
            if (!is_array($h)) continue;
            $o = [];
            foreach (json_decode((string)$r['labels_json'], true) ?: [] as $l) {
                if ($l['state'] !== 'accept' || !in_array($l['class'], $sel, true) || in_array($l['class'], $h['known'], true)) continue;
                foreach ($h['anns'] as $a) if (ai_ts_iou($a['box'], $l['box']) >= 0.5) continue 2;
                foreach ($h['rejected'] as $a) if (($a['class'] === null || $a['class'] === $l['class']) && ai_ts_iou($a['box'], $l['box']) >= 0.5) continue 3;   // rejeitado depois de o ciclo correr: a imagem já não está completa
                $o[] = ['class' => $l['class'], 'box' => $l['box'], 'source' => 'pseudo', 'conf' => $l['conf']];
            }
            if ($o) yield ['sha256' => $r['sha256'], 'anns' => array_merge(array_map(fn($a) => $a + ['source' => 'human'], $h['anns']), $o)];
        }
    }
}
// Modelos que podem ser professores neste dataset
function ai_ts_candidates(PDO $pdo, int $did, int $uid, bool $isAdmin): array {
    $o = []; $runs = [];
    $st = $pdo->prepare('SELECT * FROM aiimg_tr_runs WHERE dataset_id=? AND model_version IS NOT NULL ORDER BY id DESC'); $st->execute([$did]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $runs[$r['model_id'] . '@' . $r['model_version']] = $r;
    foreach ($pdo->query("SELECT * FROM aiimg_mr_versions WHERE status IN ('approved','draft') ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $m = json_decode($v['manifest'], true) ?: []; $pkg = $m['entry']['package'] ?? ''; $r = $runs[$v['model_id'] . '@' . $v['version']] ?? null;
        $k = $pkg === 'pkgrounding' ? 'gd' : ($pkg === 'pksam3' ? 'sam' : ($r && in_array($pkg, array_column(AI_TR_FW, 'pkg'), true) ? 'tr' : null));
        if (!$k || ($v['status'] !== 'approved' && !($k === 'tr' && ($isAdmin || (int)$r['created_by'] === $uid)))) continue;   // um rascunho só serve a quem o treinou: os pesos correm código no servidor dele
        $c = $r ? json_decode($r['config_json'], true) : null;
        $o[] = ['kind' => $k, 'model_id' => $v['model_id'], 'model_version' => $v['version'], 'label' => $k === 'tr' ? ($m['name'] ?? $v['model_id']) : AI_TS_KINDS[$k]['label'], 'name' => $m['name'] ?? $v['model_id'], 'status' => $v['status'], 'license' => $m['license']['spdx'] ?? null,
            'framework' => $r['framework'] ?? null, 'classes' => $c ? array_map(fn($x) => (int)$x['id'], $c['classes']) : null, 'imgsz' => $c['params']['imgsz'] ?? null, 'train_uuid' => $r['uuid'] ?? null, 'version_id' => $r ? (int)$r['version_id'] : null,
            'ap50' => $r ? (ai_tr_evals($pdo, (int)$r['id'])['val']['total']['ap50'] ?? null) : null];
    }
    return $o;
}
function ai_ts_teachers(PDO $pdo, $L, int $did, array $sel, array $all, int $uid, bool $isAdmin): array {
    if (!is_array($L) || !$L || count($L) > AI_TS_TEACHERS_MAX) ai_pj_fail(422, 'Escolhe entre 1 e ' . AI_TS_TEACHERS_MAX . ' professores');
    $have = []; $o = []; $seen = [];
    foreach (ai_ts_candidates($pdo, $did, $uid, $isAdmin) as $c) $have[$c['model_id'] . '@' . $c['model_version']] = $c;
    foreach (array_values($L) as $i => $t) {
        $key = is_array($t) ? ($t['model_id'] ?? '') . '@' . ($t['model_version'] ?? '') : ''; $c = $have[$key] ?? null;
        if (!$c) ai_pj_fail(422, 'Professor ' . ($i + 1) . ': escolhe um modelo aprovado (Grounding DINO, SAM 3) ou treinado neste dataset');
        if (isset($seen[$key])) ai_pj_fail(422, "O professor {$c['name']} aparece duas vezes");
        $seen[$key] = 1;
        $n = array_intersect_key($c, array_flip(['kind', 'model_id', 'model_version', 'label', 'name', 'license', 'framework', 'imgsz', 'version_id'])) + ['conf' => ai_ts_num($t['conf'] ?? null, 0.01, 0.95, $c['kind'] === 'tr' ? 0.05 : 0.2, 'conf')];
        if ($c['kind'] === 'tr') $n['classes'] = $c['classes'];
        else {
            $n['prompts'] = $c['kind'] === 'gd' ? ai_gd_clean_prompts($t['prompts'] ?? null, $all) : ai_sam_clean_prompts(is_array($t['prompts'] ?? null) ? array_map(fn($p) => is_array($p) ? ['kind' => 'text'] + $p : $p, $t['prompts']) : null, $all, ['text']);
            foreach ($n['prompts'] as $p) if (($p['text'] ?? '') === '') ai_pj_fail(422, "{$c['name']}: falta a frase de uma classe");
            $n['classes'] = array_values(array_unique(array_column($n['prompts'], 'class_id'))); sort($n['classes']);
        }
        if (!array_intersect($n['classes'], $sel)) ai_pj_fail(422, "O professor {$c['name']} não conhece nenhuma das classes do estudo");
        $o[] = $n;
    }
    if ($m = array_diff($sel, array_merge(...array_column($o, 'classes')))) ai_pj_fail(422, 'Nenhum professor reconhece: ' . implode(', ', array_map(fn($i) => $all[$i] ?? "#$i", $m)));
    return $o;
}
function ai_ts_seen(PDO $pdo, array $t, array $val): int {   // imagens da validação com que o professor treinou: a medida dele fica optimista
    if ($t['kind'] !== 'tr' || empty($t['version_id'])) return 0;
    $st = $pdo->prepare("SELECT DISTINCT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND m.split='train'"); $st->execute([$t['version_id']]);
    return count(array_intersect_key(array_flip($st->fetchAll(PDO::FETCH_COLUMN)), $val));
}
function ai_ts_study(PDO $pdo, string $uuid, int $uid, bool $isAdmin, string $cap = 'view'): array {
    $s = ai_pj_row($pdo, 'SELECT * FROM aiimg_ts_studies WHERE uuid=?', [$uuid]);
    if (!$s) ai_pj_fail(404, 'Estudo não encontrado');
    $S = ai_md_scope($pdo, ['version_id' => (int)$s['version_id']], $uid, $isAdmin);
    ai_md_need($pdo, $S, $cap, $uid, 'teacher');
    return [$s, $S, json_decode($s['config_json'], true)];
}
function ai_ts_round(PDO $pdo, string $uuid, int $uid, bool $isAdmin, string $cap = 'view'): array {
    $r = ai_pj_row($pdo, 'SELECT r.*, s.uuid AS study_uuid FROM aiimg_ts_rounds r JOIN aiimg_ts_studies s ON s.id=r.study_id WHERE r.uuid=?', [$uuid]);
    if (!$r) ai_pj_fail(404, 'Ciclo não encontrado');
    return array_merge([$r], ai_ts_study($pdo, $r['study_uuid'], $uid, $isAdmin, $cap));
}
function ai_ts_export_ctx(PDO $pdo, string $uuid, int $uid, bool $isAdmin, string $cap = 'view'): array {   // [exportação, treino, âmbito]
    $e = ai_pj_row($pdo, 'SELECT * FROM aiimg_ts_exports WHERE uuid=?', [$uuid]);
    if (!$e) ai_pj_fail(404, 'Exportação não encontrada');
    return array_merge([$e], ai_tr_ctx($pdo, $e['train_uuid'], $uid, $isAdmin, $cap));
}
function ai_ts_mine(array $r, int $uid, bool $isAdmin): void { if (!$isAdmin && (int)$r['created_by'] !== $uid) ai_pj_fail(403, 'Só quem criou isto (ou um administrador) o pode fazer: as tarefas correm nos servidores dessa pessoa'); }
function ai_ts_server(PDO $pdo, $id, string $plugin, int $uid, bool $isAdmin): ?int {
    if (!$id) return null;
    foreach (ai_ts_servers($pdo, $uid, $isAdmin) as $s) if ($s['id'] === (int)$id) { if (!in_array($plugin, $s['plugins'], true)) ai_pj_fail(409, "{$s['name']}: sem o plugin $plugin (instala ou actualiza o pacote)"); return $s['id']; }
    ai_pj_fail(404, 'Servidor não encontrado entre os teus');
}
function ai_ts_servers(PDO $pdo, int $uid, bool $isAdmin): array {
    $o = [];
    foreach ($pdo->query('SELECT * FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $s) {
        if (!$isAdmin && (int)$s['owner_id'] !== $uid) continue;
        $p = [];
        foreach ((json_decode((string)$s['runtime_json'], true) ?: [])['plugins'] ?? [] as $x) if (empty($x['unavailable']) && preg_match('/^(pkactive\.pseudo|pkedge\.measure|pkgrounding\.batch|pksam3\.batch|(pkyolo|pkrtdetr|pklibre|pkh2detr)\.(predict|export|train))$/D', (string)($x['id'] ?? ''))) $p[] = $x['id'];
        $o[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'plugins' => $p];
    }
    return $o;
}

// ───────────────────────── ciclos ─────────────────────────
function ai_ts_round_start(PDO $pdo, array $s, array $S, array $c, array $P, array $deps, int $uid, bool $isAdmin, array $names): array {
    $did = (int)$S['dataset_id']; $all = ai_an_classes($S['c']['d']) ?? []; $sel = $c['classes']; $pol = $c['policy'];
    if (ai_pj_row($pdo, "SELECT id FROM aiimg_ts_rounds WHERE study_id=? AND status IN ('launching','predicting','fusing','importing')", [$s['id']])) ai_pj_fail(409, 'Já há um ciclo a decorrer neste estudo');
    $R = ai_tr_splits($pdo, $did, (int)$S['id']); $truth = ''; $val = []; $gt = 0;
    foreach (ai_tr_rows($pdo, $did, array_keys($R['val']), $all, $sel, $pol['assume_complete'], false) as $x) { if (count($val) >= AI_TS_VAL_MAX) break; $val[$x['sha256']] = $R['val'][$x['sha256']]; $gt += count($x['anns']); $truth .= ai_ds_json($x) . "\n"; }
    if (!$gt) { $val = []; $truth = ''; }
    if ($pol['mode'] === 'precision' && !$gt) ai_pj_fail(422, 'Para pedir uma precisão é preciso uma validação com objectos verificados: verifica-a, ou usa um limiar de confiança fixo');
    $uuid = ai_io_uuid(); $items = []; $n = ['verified' => 0, 'unusable' => 0];
    $q = array_map('strval', array_keys($R['train'])); usort($q, fn($a, $b) => strcmp(md5($uuid . $a), md5($uuid . $b)));   // amostra diferente em cada ciclo
    $max = min($pol['max_images'], AI_TS_IMAGES_MAX - count($val));
    foreach (array_chunk($q, 1000) as $ch) {
        [$A] = ai_al_annotations($pdo, $did, $ch, $all);
        foreach ($ch as $sha) {
            $h = ai_ts_human($A[$sha] ?? null, $sel, $pol['assume_complete']);
            if (!is_array($h)) { $n[$h === 'full' ? 'verified' : 'unusable']++; continue; }
            if (count($items) < $max) $items[$sha] = $h; else $n['left'] = ($n['left'] ?? 0) + 1;
        }
    }
    if (!$items) ai_pj_fail(422, 'Todas as imagens de treino já estão verificadas: não há nada para receber pseudo-labels. Podes treinar o estudante só com anotações humanas, com ou sem destilação');
    $sid = !empty($P['server_id']) ? (int)$P['server_id'] : null;
    if ($sid && !in_array($sid, array_column(ai_ts_servers($pdo, $uid, $isAdmin), 'id'), true)) ai_pj_fail(404, 'Servidor não encontrado entre os teus');
    $T = [];
    foreach ($c['teachers'] as $t) $T[] = $t + ['seen_val' => ai_ts_seen($pdo, $t, $val)];
    $num = (int)ai_pj_row($pdo, 'SELECT COALESCE(MAX(number),0) AS n FROM aiimg_ts_rounds WHERE study_id=?', [$s['id']])['n'] + 1; $now = ai_pj_now();
    $cfg = ['classes' => $sel, 'teachers' => $T, 'policy' => $pol, 'server_id' => $sid, 'images' => ['pool' => count($items), 'val' => count($val), 'val_objects' => $gt] + $n, 'truth_sha' => hash('sha256', $truth)];
    $pdo->prepare("INSERT INTO aiimg_ts_rounds (uuid, study_id, number, status, config_json, created_by, created_at, updated_at) VALUES (?,?,?,'launching',?,?,?,?)")->execute([$uuid, $s['id'], $num, ai_ds_json($cfg), $uid, $now, $now]);
    $rid = (int)$pdo->lastInsertId(); $made = [];
    try {
        $b = '';
        foreach ($items as $sha => $h) $b .= ai_ds_json(['sha256' => (string)$sha] + $h) . "\n";
        $p = "teacher/$uuid"; $names_ = array_map(fn($i) => ['id' => $i, 'name' => $all[$i] ?? "#$i"], $sel);
        ai_emb_put($deps, AI_TR_BUCKET, "$p/pseudo/request/spec.json", ai_ds_json(['format' => AI_TS_PSEUDO, 'round' => $uuid, 'classes' => $names_, 'truth_sha' => $cfg['truth_sha'], 'config' => ['precision' => $pol['precision'], 'accept' => $pol['accept'], 'doubt' => $pol['doubt'], 'iou' => $pol['iou'], 'agree' => $pol['agree']],
            'teachers' => array_map(fn($t) => ['label' => "{$t['name']} {$t['model_version']}", 'classes' => $t['classes']], $T)]), 'application/json');
        ai_emb_put($deps, AI_TR_BUCKET, "$p/pseudo/request/truth.jsonl", $truth, 'application/x-ndjson');
        ai_emb_put($deps, AI_TR_BUCKET, "$p/pseudo/request/items.jsonl", $b, 'application/x-ndjson');
        $pdo->beginTransaction();
        $ins = $pdo->prepare("INSERT INTO aiimg_ts_items (round_id, sha256, state) VALUES (?,?,'queued')");
        foreach ($items as $sha => $_) $ins->execute([$rid, $sha]);
        $pdo->commit();
        $sizes = array_intersect_key($R['train'], $items) + $val; $shas = array_map('strval', array_keys($sizes)); $mf = $il = '';
        foreach ($sizes as $sha => $z) { $mf .= ai_ds_json(['sha256' => (string)$sha, 'size' => $z]) . "\n"; $il .= ai_ds_json(['sha256' => (string)$sha]) . "\n"; }
        foreach ($T as $k => &$t) {
            $com = ['version_id' => (int)$S['id'], 'model_id' => $t['model_id'], 'model_version' => $t['model_version'], 'prompts' => $t['prompts'] ?? null, 'shas' => $shas, 'server_id' => $sid, 'name' => "Teacher–Student {$s['name']} · ciclo $num"];
            if ($t['kind'] === 'gd') $t['job'] = $t['batch'] = ai_gd_api($pdo, 'gd_batch_create', 'POST', $uid, $isAdmin, $names, $com + ['box_threshold' => $t['conf'], 'text_threshold' => $t['conf']], [], $deps)['uuid'];
            elseif ($t['kind'] === 'sam') $t['job'] = $t['batch'] = ai_sam_api($pdo, 'sam_batch_create', 'POST', $uid, $isAdmin, $names, $com + ['threshold' => $t['conf']], [], $deps)['uuid'];
            else {
                if ($k === array_search('tr', array_column($T, 'kind'), true)) ai_emb_put($deps, 'ai-datasets', "$p/images.jsonl", $mf, 'application/x-ndjson');
                $fwp = AI_TR_FW[$t['framework']]['pkg']; $tc = [];
                foreach ($t['classes'] as $i) if (in_array($i, $sel, true)) $tc[] = ['index' => count($tc), 'id' => $i, 'name' => $all[$i] ?? "#$i"];
                ai_emb_put($deps, AI_TR_BUCKET, "$p/t$k/request/spec.json", ai_ds_json(['format' => 'pktrain-predict/1', 'run' => $uuid, 'framework' => $t['framework'], 'classes' => $tc, 'imgsz' => $t['imgsz'] ?: 640, 'conf' => $t['conf'], 'items_sha256' => hash('sha256', $il)]), 'application/json');
                ai_emb_put($deps, AI_TR_BUCKET, "$p/t$k/request/items.jsonl", $il, 'application/x-ndjson');
                $t['job'] = ai_io_uuid();
                ($deps['job'])(['uuid' => $t['job'], 'type' => "$fwp.predict", 'name' => mb_substr("Professor {$t['name']}: {$s['name']}", 0, 80), 'params' => (object)[],
                    'inputs' => [['kind' => 's3', 'ref' => AI_TR_BUCKET . "/$p/t$k/request/", 'name' => 'pedido'], ['kind' => 's3', 'ref' => "ai-datasets/$p/images.jsonl", 'name' => 'imagens'], ['kind' => 's3', 'ref' => "ai-models/models/{$t['model_id']}/{$t['model_version']}/", 'name' => 'modelo']],
                    'outputs' => [['kind' => 's3', 'ref' => AI_TR_BUCKET . "/$p/t$k/{run_id}/", 'name' => 'previsões']], 'server_id' => $sid, 'category' => 'batch', 'timeout' => 172800, 'requirements' => ['gpus' => 1]]);
            }
            $made[] = $t['job'];
        }
        unset($t);
        $cfg['teachers'] = $T;
        ai_al_move($pdo, 'aiimg_ts_rounds', $rid, ['launching'], 'predicting', ['config_json' => ai_ds_json($cfg)]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        foreach ($made as $j) ($deps['job_cancel'])($j);
        ai_al_move($pdo, 'aiimg_ts_rounds', $rid, ['launching'], 'failed', ['error' => ai_al_err($e)]);
        throw $e;
    }
    ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'teacher.round', "study:{$s['uuid']}", ['round' => $num, 'teachers' => count($T), 'images' => count($items)]);
    return ['uuid' => $uuid, 'number' => $num, 'images' => $cfg['images']];
}
function ai_ts_fuse(PDO $pdo, array $r, array $c, array $info, array $deps): void {
    $p = AI_TR_BUCKET . "/teacher/{$r['uuid']}"; $in = [['kind' => 's3', 'ref' => "$p/pseudo/request/", 'name' => 'pedido']];
    foreach ($c['teachers'] as $k => $t) {
        if ($t['kind'] === 'tr') { $run = (string)($info[$t['job']]['run_id'] ?? ''); if (!preg_match('/^\w{1,40}$/D', $run)) ai_pj_fail(502, "Não se sabe que execução produziu as previsões de {$t['name']}"); $ref = "$p/t$k/$run/"; }
        else $ref = 'ai-derived/' . AI_TS_KINDS[$t['kind']]['dir'] . "/batches/{$t['batch']}/out/";
        $in[] = ['kind' => 's3', 'ref' => $ref, 'name' => "p$k"];
    }
    $u = ai_io_uuid();
    ($deps['job'])(['uuid' => $u, 'type' => 'pkactive.pseudo', 'name' => "Pseudo-labels: ciclo {$r['number']}", 'params' => (object)[], 'inputs' => $in, 'outputs' => [['kind' => 's3', 'ref' => "$p/pseudo/{run_id}/", 'name' => 'pseudo-labels']],
        'server_id' => null, 'category' => 'batch', 'timeout' => 43200]);
    ai_al_move($pdo, 'aiimg_ts_rounds', (int)$r['id'], ['fusing'], 'fusing', ['job_uuid' => $u]);
}
function ai_ts_metrics($m, array $names): ?array {
    if (!is_array($m) || !is_array($m['total'] ?? null)) return null;
    $row = function ($r) { $o = []; foreach (['ap50', 'ap', 'precision', 'recall', 'f1'] as $k) $o[$k] = is_numeric($r[$k] ?? null) ? max(0.0, min(1.0, (float)$r[$k])) : null; foreach (['images', 'gt', 'tp', 'fp', 'fn'] as $k) $o[$k] = max(0, (int)($r[$k] ?? 0)); return $o; };
    $cl = [];
    foreach (is_array($m['classes'] ?? null) ? $m['classes'] : [] as $i => $r) if (isset($names[$i]) && is_array($r)) $cl[] = ['id' => (int)$i, 'name' => $names[$i]] + $row($r);
    return ['conf' => max(0.0, min(1.0, (float)($m['conf'] ?? 0))), 'total' => $row($m['total']), 'classes' => $cl];
}
function ai_ts_import(PDO $pdo, array $r, array $c, string $run, array $deps): void {
    $p = "teacher/{$r['uuid']}/pseudo/$run"; $x = ai_tr_json($deps, "$p/result.json");
    if (!$x || ($x['format'] ?? '') !== AI_TS_PSEUDO || ($x['round'] ?? '') !== $r['uuid'] || ($x['truth_sha'] ?? '') !== $c['truth_sha'] || count($x['teachers'] ?? []) !== count($c['teachers'])) ai_pj_fail(502, 'A tarefa terminou sem um resultado válido');
    $s = ai_pj_row($pdo, 'SELECT * FROM aiimg_ts_studies WHERE id=?', [$r['study_id']]); $d = ai_pj_row($pdo, 'SELECT * FROM aiimg_datasets WHERE id=?', [$s['dataset_id']]); $all = ai_an_classes($d) ?? [];
    $names = array_intersect_key($all, array_flip($c['classes'])); $nt = count($c['teachers']); $num = fn($v) => is_numeric($v) ? max(0.0, min(1.0, (float)$v)) : null; $int = fn($v) => max(0, (int)(is_numeric($v) ? $v : 0));
    $st = $pdo->prepare('SELECT sha256 FROM aiimg_ts_items WHERE round_id=?'); $st->execute([$r['id']]); $ok = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    $up = $pdo->prepare('UPDATE aiimg_ts_items SET state=?, score=?, w=?, h=?, labels_json=? WHERE round_id=? AND sha256=?'); $n = ['auto' => 0, 'review' => 0, 'empty' => 0]; $box = array_fill_keys($c['classes'], ['accept' => 0, 'doubt' => 0]);
    $pdo->beginTransaction();
    try {
        $rc = ($deps['lines'])(AI_TR_BUCKET, "$p/labels.jsonl", function (array $l) use (&$ok, &$n, &$box, $up, $r, $names, $nt) {
            $sha = $l['sha256'] ?? null; $z = $l['size'] ?? null;
            if (!is_string($sha) || !isset($ok[$sha]) || !is_array($z) || !is_int($z[0] ?? null) || !is_int($z[1] ?? null) || $z[0] < 1 || $z[1] < 1 || $z[0] > 200000 || $z[1] > 200000) return;
            $o = [];
            foreach (array_slice(is_array($l['labels'] ?? null) ? $l['labels'] : [], 0, 1000) as $a) {
                if (!is_array($a) || ($a['source'] ?? '') !== 'pseudo' || !is_int($a['class'] ?? null) || !isset($names[$a['class']]) || !is_array($a['box'] ?? null) || count($a['box']) !== 4 || !is_numeric($a['conf'] ?? null)) continue;
                foreach ($a['box'] as $v) if (!is_int($v) && !is_float($v)) continue 2;
                [$x1, $y1, $x2, $y2] = array_values($a['box']);
                $b = [round(max(0, min($z[0], $x1)), 1), round(max(0, min($z[1], $y1)), 1), round(max(0, min($z[0], $x2)), 1), round(max(0, min($z[1], $y2)), 1)];
                if ($b[2] - $b[0] < 1 || $b[3] - $b[1] < 1) continue;
                $o[] = ['class' => $a['class'], 'box' => $b, 'conf' => round(max(0.0, min(1.0, (float)$a['conf'])), 4), 'by' => array_values(array_filter((array)($a['by'] ?? []), fn($k) => is_int($k) && $k >= 0 && $k < $nt)), 'state' => ($a['state'] ?? '') === 'accept' ? 'accept' : 'doubt'];
            }
            $state = !$o ? 'empty' : (in_array('doubt', array_column($o, 'state'), true) ? 'review' : 'auto');   // decide-se aqui, não se acredita no ficheiro
            foreach ($o as $a) $box[$a['class']][$a['state']]++;
            $up->execute([$state, is_numeric($l['score'] ?? null) ? max(0.0, min(1e6, (float)$l['score'])) : 0, $z[0], $z[1], ai_ds_json($o), $r['id'], $sha]);
            $n[$state]++; unset($ok[$sha]);
        });
        if ($rc !== true) ai_pj_fail(502, 'Os pseudo-labels não se conseguem ler' . (is_string($rc) ? ": $rc" : ''));
        $pdo->prepare("UPDATE aiimg_ts_items SET state='missing' WHERE round_id=? AND state='queued'")->execute([$r['id']]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    $T = $pairs = $cl = [];
    foreach ($c['teachers'] as $k => $t) $T[] = ['metrics' => ai_ts_metrics($x['teachers'][$k]['metrics'] ?? null, $names), 'detections' => $int($x['teachers'][$k]['detections'] ?? 0), 'missing' => $int($x['teachers'][$k]['missing'] ?? 0)];
    foreach (is_array($x['pairs'] ?? null) ? $x['pairs'] : [] as $q) if (is_int($q['a'] ?? null) && is_int($q['b'] ?? null) && $q['a'] >= 0 && $q['b'] < $nt && count($pairs) < 10) $pairs[] = ['a' => $q['a'], 'b' => $q['b'], 'agreement' => $num($q['agreement'] ?? null)];
    foreach ($c['classes'] as $i) { $q = $x['classes'][$i] ?? []; $cl[] = ['id' => $i, 'name' => $names[$i] ?? "#$i", 'threshold' => $num($q['threshold'] ?? null), 'precision' => $num($q['precision'] ?? null)] + $box[$i]; }
    $res = ['teachers' => $T, 'consensus' => ai_ts_metrics($x['consensus'] ?? null, $names), 'pairs' => $pairs, 'classes' => $cl, 'images' => $n + ['missing' => count($ok)]];
    ai_al_move($pdo, 'aiimg_ts_rounds', (int)$r['id'], ['importing'], 'ready', ['result_json' => ai_ds_json($res)]);
}
function ai_ts_review(PDO $pdo, array $r, array $s, array $S, array $c, array $P, array $deps, int $uid, bool $isAdmin, array $names): array {
    if ($r['status'] !== 'ready') ai_pj_fail(409, 'O ciclo ainda não tem pseudo-labels');
    $what = is_array($P['states'] ?? null) ? array_values(array_intersect(['review', 'auto', 'empty'], $P['states'])) : ['review'];
    if (!$what) ai_pj_fail(422, 'states: review, auto e/ou empty');
    foreach (['review', 'annotate'] as $cap) ai_md_need($pdo, $S, $cap, $uid, 'teacher.review');
    $lim = (int)ai_ts_num($P['limit'] ?? null, 1, AI_TS_REVIEW_MAX, 100, 'limit'); $did = (int)$S['dataset_id'];
    $sel = $c['classes']; $all = ai_an_classes($S['c']['d']) ?? []; $R = ai_tr_splits($pdo, $did, (int)$S['id']);
    $busy = $pdo->prepare("SELECT 1 FROM aiimg_wf_items w JOIN aiimg_wf_tasks t ON t.id=w.task_id WHERE w.dataset_id=? AND t.status='open' AND w.sha256=?");
    $st = $pdo->prepare('SELECT * FROM aiimg_ts_items WHERE round_id=? AND task_id IS NULL AND state IN (' . ai_wf_in($what) . ") ORDER BY CASE state WHEN 'review' THEN 0 WHEN 'auto' THEN 1 ELSE 2 END, score DESC, sha256"); $st->execute(array_merge([$r['id']], $what));
    $L = []; $dim = $pdo->prepare('SELECT width, height FROM aiimg_an_images WHERE sha256=?'); $bad = 0;
    foreach (array_chunk($st->fetchAll(PDO::FETCH_ASSOC), 500) as $ch) {
        [$A] = ai_al_annotations($pdo, $did, array_column($ch, 'sha256'), $all);
        foreach ($ch as $i) {
            if (count($L) >= $lim) break 2;
            $h = ai_ts_human($A[$i['sha256']] ?? null, $sel, false);
            if (!is_array($h) || !isset($R['train'][$i['sha256']])) continue;   // entretanto verificada, ou mudou de conjunto
            $busy->execute([$did, $i['sha256']]); if ($busy->fetchColumn()) continue;
            $dim->execute([$i['sha256']]); $d = $dim->fetch(PDO::FETCH_ASSOC);
            if ($d && ((int)$d['width'] !== (int)$i['w'] || (int)$d['height'] !== (int)$i['h'])) { $bad++; continue; }
            $L[$i['sha256']] = $i + ['known' => $h['known']];
        }
    }
    if (!$L) ai_pj_fail(409, 'Não há imagens deste ciclo por rever (as que faltam estão noutra tarefa aberta ou já foram verificadas)');
    $docs = []; $saved = 0; $short = str_replace('-', '', $r['uuid']);
    foreach ($L as $sha => $i) {
        $cur = ai_an_current($pdo, $did, (string)$sha); $an = [];
        foreach (json_decode((string)$i['labels_json'], true) ?: [] as $k => $l) {
            $id = 'ts-' . substr($short, 0, 12) . '-' . substr((string)$sha, 0, 16) . "-$k";
            if (isset($cur[$id]) || in_array($l['class'], $i['known'], true)) continue;
            $an[] = ['id' => $id, 'image' => (string)$sha, 'type' => 'bbox', 'class' => ['id' => $l['class']], 'bbox' => ['x' => $l['box'][0], 'y' => $l['box'][1], 'w' => round($l['box'][2] - $l['box'][0], 1), 'h' => round($l['box'][3] - $l['box'][1], 1)], 'origin' => 'model', 'status' => 'pending',
                     'model' => ['name' => 'teacher-consensus', 'version' => substr($short, 0, 12), 'ref' => mb_substr(implode(' + ', array_map(fn($b) => $c['teachers'][$b]['model_id'] . ' ' . $c['teachers'][$b]['model_version'], $l['by'])), 0, 200), 'run_id' => $r['uuid']], 'confidence' => $l['conf']];
        }
        if ($an) $docs[] = ['format' => 'pk-aiimage-annotation', 'schema_version' => '1.0', 'image' => ['sha256' => (string)$sha, 'width' => (int)$i['w'], 'height' => (int)$i['h']], 'annotations' => $an];
    }
    foreach (array_chunk($docs, AI_AN_PUT_MAX_DOCS) as $ch) $saved += count(ai_an_api($pdo, 'an_put', 'POST', $uid, $isAdmin, $names, ['dataset_id' => $did, 'documents' => $ch], [], $deps['store'])['annotations'] ?? []);
    $t = ai_wf_api($pdo, 'wf_task_create', 'POST', $uid, $isAdmin, $names, ['version_id' => (int)$S['id'], 'name' => mb_substr("Rever pseudo-labels: {$s['name']}, ciclo {$r['number']}", 0, 120), 'shas' => array_map('strval', array_keys($L)),
        'description' => 'Propostas de modelos professores, por ordem de incerteza. Confirma, corrige ou rejeita cada uma e acrescenta o que falta; marca a cobertura no fim, para a imagem contar como verificada.',
        'assignees' => $P['assignees'] ?? [], 'reviewer_id' => $P['reviewer_id'] ?? null, 'priority' => 1], [], $deps);
    $tid = (int)$t['task']['id']; $up = $pdo->prepare('UPDATE aiimg_ts_items SET task_id=? WHERE round_id=? AND sha256=?'); $u2 = $pdo->prepare('UPDATE aiimg_wf_items SET pos=? WHERE task_id=? AND sha256=?'); $pos = 0;
    foreach ($L as $sha => $_) { $up->execute([$tid, $r['id'], $sha]); $u2->execute([++$pos, $tid, $sha]); }
    $pdo->prepare('UPDATE aiimg_ts_rounds SET task_id=? WHERE id=?')->execute([$tid, $r['id']]);
    return ['ok' => true, 'task_id' => $tid, 'images' => count($L), 'proposals' => $saved, 'skipped' => $bad];
}

// ───────────────────────── exportação e medição ─────────────────────────
function ai_ts_export_import(array $e, string $run, array $deps): array {
    $c = json_decode($e['config_json'], true); $x = ai_tr_json($deps, "exports/{$e['uuid']}/$run/export.json");
    if (!$x || ($x['format'] ?? '') !== AI_TS_EXPORT || ($x['request_sha'] ?? '') !== $c['request_sha'] || !is_array($x['variants'] ?? null)) ai_pj_fail(502, 'A exportação terminou sem um resultado válido');
    $file = fn($f) => is_array($f) && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}$/D', (string)($f['name'] ?? '')) && preg_match('/^[0-9a-f]{64}$/D', (string)($f['sha256'] ?? '')) && is_int($f['size'] ?? null) && $f['size'] >= 0 ? ['name' => $f['name'], 'sha256' => $f['sha256'], 'size' => $f['size']] : null;
    $o = [];
    foreach ($x['variants'] as $v) {
        $id = $v['id'] ?? null;
        if (!is_string($id) || !in_array($id, $c['variants'], true) || isset($o[$id])) continue;
        if (isset($v['error'])) { $o[$id] = ['id' => $id, 'error' => mb_substr((string)$v['error'], 0, 400)]; continue; }
        $f = array_map($file, is_array($v['files'] ?? null) ? array_slice($v['files'], 0, 20) : []); $z = $file($v['zip'] ?? null);
        if (!$f || in_array(null, $f, true) || !$z || $z['name'] !== "$id.zip") { $o[$id] = ['id' => $id, 'error' => 'ficheiros inválidos no resultado']; continue; }
        $p = $v['parity'] ?? null; $i = fn($k) => max(0, (int)(is_numeric($p[$k] ?? null) ? $p[$k] : 0));
        $o[$id] = ['id' => $id, 'files' => $f, 'zip' => $z, 'size' => array_sum(array_map(fn($q) => str_starts_with($q['name'], 'model.') ? $q['size'] : 0, $f)), 'calibration_images' => is_int($v['calibration_images'] ?? null) ? $v['calibration_images'] : null, 'note' => isset($v['note']) ? mb_substr((string)$v['note'], 0, 300) : null,
                   'parity' => is_array($p) ? ['images' => $i('images'), 'reference' => $i('reference'), 'variant' => $i('variant'), 'common' => $i('common'), 'iou' => is_numeric($p['iou'] ?? null) ? round((float)$p['iou'], 4) : null] : null];
    }
    if (!array_filter($o, fn($v) => empty($v['error']))) ai_pj_fail(502, 'Nenhuma variante se conseguiu exportar: ' . implode('; ', array_map(fn($v) => $v['id'] . ': ' . $v['error'], $o)));
    $env = [];
    foreach (is_array($x['environment'] ?? null) ? $x['environment'] : [] as $k => $v) if (is_scalar($v) && count($env) < 30) $env[mb_substr((string)$k, 0, 40)] = is_string($v) ? mb_substr($v, 0, 200) : $v;
    return ['variants' => array_values($o), 'environment' => $env, 'package' => mb_substr((string)($x['package']['version'] ?? ''), 0, 20)];
}
function ai_ts_measure_import(array $m, string $run, array $deps): array {
    $c = json_decode($m['config_json'], true); $x = ai_tr_json($deps, "exports/{$c['export']}/measures/{$m['uuid']}/$run/measure.json");
    if (!$x || ($x['format'] ?? '') !== AI_TS_MEASURE || ($x['run'] ?? '') !== $m['uuid'] || ($x['variant'] ?? '') !== $m['variant'] || ($x['truth_sha'] ?? '') !== $c['truth_sha'] || !is_numeric($x['ms']['p50'] ?? null) || !is_array($x['device'] ?? null)) ai_pj_fail(502, 'A medição terminou sem um resultado válido');
    $n = fn($v, $d = 1) => is_numeric($v) ? round(max(0.0, min(1e9, (float)$v)), $d) : null; $t = fn($v) => mb_substr(trim(preg_replace('/[^\P{C}]/u', '', (string)$v)), 0, 120);
    $ms = []; foreach (['p50', 'p95', 'mean', 'pre', 'infer', 'post'] as $k) $ms[$k] = $n($x['ms'][$k] ?? null, 2);
    $d = $x['device'];
    return ['images' => (int)$n($x['images'] ?? 0, 0), 'threads' => (int)$n($x['threads'] ?? 0, 0), 'engine' => $t($x['engine'] ?? ''), 'load_ms' => $n($x['load_ms'] ?? null), 'ms' => $ms, 'rss_peak_mb' => $n($x['rss_peak_mb'] ?? null), 'rss_model_mb' => $n($x['rss_model_mb'] ?? null),
        'device' => ['model' => $t($d['model'] ?? '') ?: '?', 'arch' => $t($d['arch'] ?? ''), 'cores' => (int)$n($d['cores'] ?? 0, 0), 'mem_mb' => (int)$n($d['mem_mb'] ?? 0, 0), 'governor' => $t($d['governor'] ?? '')], 'temperature' => ['start' => $n($x['temperature']['start'] ?? null), 'end' => $n($x['temperature']['end'] ?? null)],
        'metrics' => $c['full'] ? ai_ts_metrics($x['metrics'] ?? null, array_column($c['classes'], 'name', 'id')) : null];
}

// ───────────────────────── avanço (página aberta ou contacto de um agente) ─────────────────────────
function ai_ts_sync(PDO $pdo, array $base, callable $depsFor, int $max = 3): int {
    $n = 0; $old = date('Y-m-d H:i:s', time() - 60 * AI_TS_STALE_MIN);
    if (empty($base['job_info'])) return 0;
    foreach (['launching' => 'O lançamento foi interrompido: cria outro ciclo', 'importing' => 'A leitura do resultado foi interrompida: cria outro ciclo'] as $k => $t) $pdo->prepare("UPDATE aiimg_ts_rounds SET status='failed', error=? WHERE status=? AND updated_at<?")->execute([$t, $k, $old]);
    foreach (['exports', 'measures'] as $t) $pdo->prepare("UPDATE aiimg_ts_$t SET status='failed', error='A leitura do resultado foi interrompida: repete' WHERE status='importing' AND updated_at<?")->execute([$old]);
    $err = fn(array $i, string $d) => mb_substr(($i['error'] ?? '') ?: $d, 0, 500);
    foreach ($pdo->query("SELECT * FROM aiimg_ts_rounds WHERE status IN ('predicting','fusing') ORDER BY id LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($n >= $max) break;
        $id = (int)$r['id']; $c = json_decode($r['config_json'], true); $from = $r['status'];
        try {
            if ($from === 'predicting') {
                $jobs = array_column($c['teachers'], 'job'); $I = ($base['job_info'])($jobs); $wait = false;
                foreach ($c['teachers'] as $t) {
                    $d = ai_emb_done($I[$t['job']]['status'] ?? null);
                    if ($d === false) { $D = $depsFor((int)$r['created_by']); foreach ($jobs as $j) if ($j !== $t['job']) ($D['job_cancel'])($j); $n++; ai_pj_fail(409, "O professor {$t['name']} não terminou: " . $err($I[$t['job']] ?? [], 'vê o registo em Jobs')); }
                    $wait = $wait || $d === null;
                }
                if ($wait) continue;
                $n++;
                if (!ai_al_move($pdo, 'aiimg_ts_rounds', $id, ['predicting'], 'fusing')) continue;
                $from = 'fusing';
                ai_ts_fuse($pdo, $r, $c, $I, $depsFor((int)$r['created_by']));
            } else {
                if (!$r['job_uuid']) { if ($r['updated_at'] < $old) ai_pj_fail(409, 'O lançamento foi interrompido: cria outro ciclo'); continue; }
                $i = ($base['job_info'])([$r['job_uuid']])[$r['job_uuid']] ?? []; $d = ai_emb_done($i['status'] ?? null);
                if ($d === null) continue;
                $n++;
                if (!$d) ai_pj_fail(409, 'Os pseudo-labels não se conseguiram calcular: ' . $err($i, 'vê o registo em Jobs'));
                if (!preg_match('/^\w{1,40}$/D', (string)($i['run_id'] ?? ''))) ai_pj_fail(502, 'Não se sabe que execução produziu o resultado');
                if (!ai_al_move($pdo, 'aiimg_ts_rounds', $id, ['fusing'], 'importing')) continue;
                $from = 'importing';
                ai_ts_import($pdo, $r, $c, $i['run_id'], $depsFor((int)$r['created_by']));
            }
        } catch (Throwable $e) {
            if (!($e instanceof AiPjError)) error_log('aiimage teacher: ' . $e->getMessage());
            ai_al_move($pdo, 'aiimg_ts_rounds', $id, [$from], 'failed', ['error' => ai_al_err($e)]);
        }
    }
    foreach (['exports' => 'job_uuid', 'measures' => 'uuid'] as $t => $jk) {
        $L = $pdo->query("SELECT * FROM aiimg_ts_$t WHERE status='running' ORDER BY id LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
        $I = $L ? ($base['job_info'])(array_column($L, $jk)) : [];
        foreach ($L as $x) {
            if ($n >= $max) break;
            $i = $I[$x[$jk]] ?? []; $d = ai_emb_done($i['status'] ?? null);
            if ($d === null) continue;
            $n++;
            if (!$d) { ai_al_move($pdo, "aiimg_ts_$t", (int)$x['id'], ['running'], ($i['status'] ?? '') === 'cancelled' ? 'cancelled' : 'failed', ['error' => $err($i, 'A tarefa não terminou: vê o registo em Jobs')]); continue; }
            if (!ai_al_move($pdo, "aiimg_ts_$t", (int)$x['id'], ['running'], 'importing')) continue;
            try {
                if (!preg_match('/^\w{1,40}$/D', (string)($i['run_id'] ?? ''))) ai_pj_fail(502, 'Não se sabe que execução produziu o resultado');
                $D = $depsFor((int)$x['created_by']);
                $res = $t === 'exports' ? ai_ts_export_import($x, $i['run_id'], $D) : ai_ts_measure_import($x, $i['run_id'], $D) + ['server' => $i['server'] ?? null];
                ai_al_move($pdo, "aiimg_ts_$t", (int)$x['id'], ['importing'], 'ready', ['result_json' => ai_ds_json($res)] + ($t === 'exports' ? ['run_key' => $i['run_id']] : []));
            } catch (Throwable $e) {
                if (!($e instanceof AiPjError)) error_log('aiimage teacher: ' . $e->getMessage());
                ai_al_move($pdo, "aiimg_ts_$t", (int)$x['id'], ['importing'], 'failed', ['error' => ai_al_err($e)]);
            }
        }
    }
    return $n;
}

// ───────────────────────── leitura ─────────────────────────
function ai_ts_round_public(PDO $pdo, array $r, array $names, array $base): array {
    $c = json_decode($r['config_json'], true); $jobs = array_values(array_filter(array_merge(array_column($c['teachers'], 'job'), [$r['job_uuid']])));
    $I = in_array($r['status'], ['predicting', 'fusing'], true) && $jobs && !empty($base['job_info']) ? ($base['job_info'])($jobs) : [];
    $rev = null;
    if ($r['task_id']) {
        $st = $pdo->prepare('SELECT DISTINCT task_id FROM aiimg_ts_items WHERE round_id=? AND task_id IS NOT NULL'); $st->execute([$r['id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) foreach (ai_wf_counts($pdo, [(int)$t])[(int)$t] ?? [] as $k => $v) if (is_int($v)) $rev[$k] = ($rev[$k] ?? 0) + $v;
    }
    return ['uuid' => $r['uuid'], 'number' => (int)$r['number'], 'status' => $r['status'], 'error' => $r['error'], 'images' => $c['images'], 'policy' => $c['policy'], 'classes' => $c['classes'], 'result' => $r['result_json'] ? json_decode($r['result_json'], true) : null, 'task_id' => $r['task_id'] ? (int)$r['task_id'] : null, 'review' => $rev,
            'teachers' => array_map(fn($t) => array_intersect_key($t, array_flip(['kind', 'name', 'label', 'model_id', 'model_version', 'conf', 'seen_val', 'job', 'classes'])) + ['live' => $I[$t['job'] ?? ''] ?? null], $c['teachers']), 'job_uuid' => $r['job_uuid'], 'live' => $I[$r['job_uuid'] ?? ''] ?? null,
            'created_by' => $names[$r['created_by']] ?? null, 'created_at' => $r['created_at']];
}
function ai_ts_study_public(array $s, array $names): array {
    $c = json_decode($s['config_json'], true);
    return ['uuid' => $s['uuid'], 'name' => $s['name'], 'status' => $s['status'], 'version_id' => (int)$s['version_id'], 'created_by' => $names[$s['created_by']] ?? null, 'created_at' => $s['created_at'], 'teachers' => $c['teachers'], 'student' => $c['student'], 'classes' => $c['classes'], 'policy' => $c['policy']];
}
function ai_ts_export_public(PDO $pdo, array $e, array $names, array $base): array {
    $c = json_decode($e['config_json'], true); $st = $pdo->prepare('SELECT * FROM aiimg_ts_measures WHERE export_id=? ORDER BY id DESC'); $st->execute([$e['id']]);
    $I = $e['status'] === 'running' && !empty($base['job_info']) ? ($base['job_info'])([$e['job_uuid']]) : [];
    return ['uuid' => $e['uuid'], 'train_uuid' => $e['train_uuid'], 'status' => $e['status'], 'error' => $e['error'], 'variants' => $c['variants'], 'imgsz' => $c['imgsz'], 'calibration' => $c['calibration'], 'model' => $c['model'], 'result' => $e['result_json'] ? json_decode($e['result_json'], true) : null, 'job_uuid' => $e['job_uuid'], 'live' => $I[$e['job_uuid']] ?? null, 'created_by' => $names[$e['created_by']] ?? null, 'created_at' => $e['created_at'],
        'measures' => array_map(function ($m) { $c = json_decode($m['config_json'], true); return ['uuid' => $m['uuid'], 'variant' => $m['variant'], 'status' => $m['status'], 'error' => $m['error'], 'full' => $c['full'], 'result' => $m['result_json'] ? json_decode($m['result_json'], true) : null, 'created_at' => $m['created_at']]; }, $st->fetchAll(PDO::FETCH_ASSOC))];
}
// Todas as medições completas (com precisão) dos estudantes deste dataset, agrupadas pelo que se pode comparar: mesma referência, mesmo dispositivo, mesmo nº de threads
function ai_ts_points(PDO $pdo, int $did): array {
    $st = $pdo->prepare("SELECT m.*, e.uuid AS export_uuid, e.train_uuid, e.result_json AS ex, e.config_json AS ec, t.name, t.framework, t.model_id, t.model_version, t.id AS tid, t.config_json AS tc FROM aiimg_ts_measures m JOIN aiimg_ts_exports e ON e.id=m.export_id JOIN aiimg_tr_runs t ON t.uuid=e.train_uuid WHERE e.dataset_id=? AND m.status='ready' ORDER BY m.id"); $st->execute([$did]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $m = json_decode($r['result_json'], true); $c = json_decode($r['config_json'], true); $tc = json_decode($r['tc'], true);
        $v = array_column(json_decode($r['ex'], true)['variants'], null, 'id')[$r['variant']] ?? [];
        $dev = "{$m['device']['model']} ({$m['device']['arch']})"; $k = implode('|', [$dev, $m['threads'], $c['truth_sha']]);
        $o[$k . '|' . $r['train_uuid'] . '|' . $r['variant'] . '|' . json_decode($r['ec'], true)['imgsz'] . '|' . (int)$c['full']] = ['group' => substr(hash('sha256', $k), 0, 12), 'device' => $dev, 'threads' => $m['threads'], 'truth' => substr($c['truth_sha'], 0, 12), 'val_images' => $c['truth_images'], 'train_uuid' => $r['train_uuid'], 'export' => $r['export_uuid'], 'name' => $r['name'], 'model' => $r['model_id'] . ' ' . $r['model_version'],
            'base' => $tc['base']['id'], 'framework' => $r['framework'], 'variant' => $r['variant'], 'imgsz' => json_decode($r['ec'], true)['imgsz'], 'engine' => $m['engine'], 'ms' => $m['ms']['p50'], 'p95' => $m['ms']['p95'], 'rss' => $m['rss_peak_mb'], 'size' => (int)($v['size'] ?? 0), 'load_ms' => $m['load_ms'],
            'ap' => $m['metrics']['total']['ap'] ?? null, 'ap50' => $m['metrics']['total']['ap50'] ?? null, 'ref_ap' => ai_tr_evals($pdo, (int)$r['tid'])['val']['total']['ap'] ?? null, 'kd' => $tc['distill']['method'] ?? null, 'pseudo' => $tc['sources']['pseudo'] ?? 0, 'at' => $r['created_at']];   // a mais recente ganha
    }
    return array_values($o);
}
// Ficheiro .zip de uma variante, para descarregar → {bucket, key, size, filename}
function ai_ts_file(PDO $pdo, array $P, int $uid, bool $isAdmin): array {
    [$e] = ai_ts_export_ctx($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin); $v = null;
    foreach ($e['status'] === 'ready' ? json_decode($e['result_json'], true)['variants'] : [] as $x) if ($x['id'] === ($P['variant'] ?? '') && empty($x['error'])) $v = $x;
    if (!$v) ai_pj_fail(404, 'Variante não encontrada');
    $c = json_decode($e['config_json'], true);
    return ['bucket' => AI_TR_BUCKET, 'key' => "exports/{$e['uuid']}/{$e['run_key']}/{$v['zip']['name']}", 'size' => $v['zip']['size'], 'filename' => "{$c['model']['id']}-{$c['model']['version']}-{$v['id']}.zip"];
}

function ai_ts_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps, callable $depsFor, callable $isAdm): array {
    $rd = in_array($action, AI_TS_GET, true);
    if (!$rd && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = $rd ? $get : $in; $now = ai_pj_now();
    if (!$rd && (empty($deps['store']['put']) || empty($deps['job']))) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
    $sync = fn() => ai_ts_sync($pdo, $deps, $depsFor, 10);
    $scope = function (string $cap) use ($pdo, $P, $uid, $isAdmin) {
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        ai_md_need($pdo, $S, $cap, $uid, 'teacher');
        return $S;
    };
    switch ($action) {
    case 'ts_options': {   // ?version_id[&classes=1,2&framework=&base=id@versão] → professores possíveis, e que destilação cada um permite com este estudante
        $S = $scope('view'); $agg = ai_ex_is_agg($pdo, $S);
        $o = ['agg' => $agg, 'status' => $S['c']['v']['status'], 'caps' => $S['caps'], 'servers' => ai_ts_servers($pdo, $uid, $isAdmin), 'methods' => AI_TS_METHODS, 'variants' => AI_TS_VARIANTS, 'variant_text' => AI_TS_VARIANT_TXT, 'limits' => ['images' => AI_TS_IMAGES_MAX, 'review' => AI_TS_REVIEW_MAX, 'teachers' => AI_TS_TEACHERS_MAX]];
        if ($agg) return $o;
        $all = ai_an_classes($S['c']['d']) ?? []; $obj = ai_on_objects(ai_on_classes(ai_on_doc_of($S['c']['d'])));
        $sel = isset($P['classes']) && $P['classes'] !== '' ? array_values(array_intersect($obj, array_map('intval', explode(',', (string)$P['classes'])))) : $obj; sort($sel);
        $fw = (string)($P['framework'] ?? ''); $b = array_pad(explode('@', (string)($P['base'] ?? ''), 2), 2, '');
        $T = ai_ts_candidates($pdo, (int)$S['dataset_id'], $uid, $isAdmin);
        if (isset(AI_TR_FW[$fw])) foreach ($T as &$t) $t['kd'] = ai_ts_kd($pdo, $t, $fw, $b[0] !== '' ? ['id' => $b[0], 'version' => $b[1]] : null, $sel);
        unset($t);
        return $o + ['teachers' => $T, 'classes' => array_map(fn($i) => ['id' => $i, 'name' => $all[$i] ?? "#$i"], $obj)];
    }
    case 'ts_create': {   // {version_id, name, classes[], teachers[{model_id, model_version, prompts?[{text, class_id}], conf?}], student{framework, base{id,version}}, policy{}, accept_teachers}
        $S = $scope('run'); $d = $S['c']['d'];
        if (ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'Um estudo é de uma versão de dataset (não de agregados)');
        if ($S['c']['v']['status'] !== 'published') ai_pj_fail(422, 'Usa uma versão publicada (imutável): publica primeiro esta versão em Datasets');
        $all = ai_an_classes($d) ?? []; $obj = ai_on_objects(ai_on_classes(ai_on_doc_of($d)));
        $sel = is_array($P['classes'] ?? null) ? array_values(array_unique(array_filter($P['classes'], 'is_int'))) : [];
        if (!$sel || array_diff($sel, $obj)) ai_pj_fail(422, 'classes: escolhe pelo menos uma classe de objectos da ontologia');
        sort($sel);
        $T = ai_ts_teachers($pdo, $P['teachers'] ?? null, (int)$S['dataset_id'], $sel, $all, $uid, $isAdmin);
        if (($P['accept_teachers'] ?? null) !== true) ai_pj_fail(422, 'Confirma que as licenças dos professores permitem usar os resultados deles para treinar outro modelo');
        $pol = ai_ts_policy($P['policy'] ?? null); $fw = (string)($P['student']['framework'] ?? ''); $b = $P['student']['base'] ?? null;
        if (!isset(AI_TR_FW[$fw]) || !is_array($b)) ai_pj_fail(422, 'Escolhe o modelo estudante');
        $ok = false; foreach (ai_tr_bases($pdo, $fw) as $x) if ($x['id'] === ($b['id'] ?? null) && $x['version'] === ($b['version'] ?? null)) $ok = true;
        if (!$ok) ai_pj_fail(422, 'Escolhe para estudante um modelo ' . AI_TR_FW[$fw]['label'] . ' aprovado no Model Registry');
        $name = ai_pj_text($P['name'] ?? '', 120) ?: 'Estudo · ' . $d['name']; $u = ai_io_uuid();
        $cfg = ['classes' => $sel, 'teachers' => $T, 'student' => ['framework' => $fw, 'base' => ['id' => $b['id'], 'version' => $b['version']]], 'policy' => $pol, 'licenses' => ['teachers' => array_values(array_unique(array_filter(array_column($T, 'license')))), 'accepted_by' => $uid, 'accepted_at' => $now]];
        $pdo->prepare("INSERT INTO aiimg_ts_studies (uuid, project_id, dataset_id, version_id, name, config_json, status, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,'open',?,?,?)")->execute([$u, $S['project_id'], $S['dataset_id'], $S['id'], $name, ai_ds_json($cfg), $uid, $now, $now]);
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'teacher.create', "study:$u", ['teachers' => array_map(fn($t) => "{$t['model_id']} {$t['model_version']}", $T), 'student' => $b['id'], 'licenses' => $cfg['licenses']['teachers']]);
        return ['uuid' => $u];
    }
    case 'ts_list': {   // ?version_id → estudos de todas as versões deste dataset
        $S = $scope('view'); $sync();
        $st = $pdo->prepare('SELECT * FROM aiimg_ts_studies WHERE dataset_id=? ORDER BY id DESC LIMIT 100'); $st->execute([$S['dataset_id']]); $L = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $r = ai_pj_row($pdo, 'SELECT number, status FROM aiimg_ts_rounds WHERE study_id=? ORDER BY id DESC LIMIT 1', [$s['id']]);
            $L[] = ai_ts_study_public($s, $names) + ['round' => $r ? ['number' => (int)$r['number'], 'status' => $r['status']] : null, 'trainings' => (int)ai_pj_row($pdo, 'SELECT COUNT(*) AS n FROM aiimg_ts_trains WHERE study_id=?', [$s['id']])['n']];
        }
        return ['studies' => $L, 'caps' => $S['caps'], 'status' => $S['c']['v']['status'], 'agg' => ai_ex_is_agg($pdo, $S)];
    }
    case 'ts_get': {   // ?uuid
        [$s, $S, $c] = ai_ts_study($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        ai_tr_sync($pdo, $deps, $depsFor, $isAdm, $names); $sync();
        $st = $pdo->prepare('SELECT * FROM aiimg_ts_rounds WHERE study_id=? ORDER BY id DESC'); $st->execute([$s['id']]);
        $R = array_map(fn($r) => ai_ts_round_public($pdo, $r, $names, $deps), $st->fetchAll(PDO::FETCH_ASSOC)); $all = ai_an_classes($S['c']['d']) ?? [];
        $st = $pdo->prepare('SELECT t.*, r.number AS round_no FROM aiimg_ts_trains l JOIN aiimg_tr_runs t ON t.uuid=l.train_uuid LEFT JOIN aiimg_ts_rounds r ON r.id=l.round_id WHERE l.study_id=? ORDER BY t.id'); $st->execute([$s['id']]);
        $T = array_map(fn($t) => ['round' => $t['round_no'] !== null ? (int)$t['round_no'] : null, 'truth' => substr((string)(json_decode($t['config_json'], true)['truth']['val']['sha256'] ?? ''), 0, 12), 'live' => $t['status'] === 'training' ? (ai_tr_info($deps, $t['job_uuid'])['progress'] ?? null) : null] + ai_tr_public($pdo, $t, $names), $st->fetchAll(PDO::FETCH_ASSOC));
        $own = $isAdmin || (int)$s['created_by'] === $uid; $run = in_array('run', $S['caps'], true); $live = $R && in_array($R[0]['status'], ['launching', 'predicting', 'fusing', 'importing'], true);
        return ['study' => ai_ts_study_public($s, $names) + ['class_names' => array_map(fn($i) => ['id' => $i, 'name' => $all[$i] ?? "#$i"], $c['classes'])], 'rounds' => $R, 'trainings' => $T, 'caps' => $S['caps'],
                'can' => ['round' => $run && $own && $s['status'] === 'open' && !$live, 'train' => $run && $s['status'] === 'open', 'cancel' => $run && $own && $live, 'close' => $run && $own && $s['status'] === 'open' && !$live, 'review' => in_array('review', $S['caps'], true) && in_array('annotate', $S['caps'], true)]];
    }
    case 'ts_round': {   // {uuid, teachers?, policy?, server_id?} → novo ciclo; os professores e as regras podem mudar de ciclo para ciclo (ex.: o estudante anterior passa a professor)
        [$s, $S, $c] = ai_ts_study($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run'); ai_ts_mine($s, $uid, $isAdmin); ai_md_need($pdo, $S, 'annotate', $uid, 'teacher.round');
        if ($s['status'] !== 'open') ai_pj_fail(409, 'O estudo está fechado');
        $all = ai_an_classes($S['c']['d']) ?? [];
        $given = $P['teachers'] ?? $c['teachers'];   // sempre outra vez: um modelo pode ter sido retirado entretanto
        $T = ai_ts_teachers($pdo, $given, (int)$S['dataset_id'], $c['classes'], $all, $uid, $isAdmin); $key = fn($t) => $t['model_id'] . '@' . $t['model_version'];
        if (array_diff(array_map($key, array_filter($T, fn($t) => $t['kind'] !== 'tr')), array_map($key, $c['teachers'])) && ($P['accept_teachers'] ?? null) !== true) ai_pj_fail(422, 'Há professores novos: confirma que as licenças deles permitem usar os resultados para treinar outro modelo');
        $c['teachers'] = $T;
        if (isset($P['policy'])) $c['policy'] = ai_ts_policy($P['policy']);
        $o = ai_ts_round_start($pdo, $s, $S, $c, $P, $deps, $uid, $isAdmin, $names);
        $pdo->prepare('UPDATE aiimg_ts_studies SET config_json=?, updated_at=? WHERE id=?')->execute([ai_ds_json($c), $now, $s['id']]);
        return $o;
    }
    case 'ts_items': {   // ?uuid (ciclo) &state= &offset=
        [$r, , $S] = ai_ts_round($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin); $f = (string)($P['state'] ?? 'review');
        if (!in_array($f, ['auto', 'review', 'empty', 'missing'], true)) ai_pj_fail(422, 'state: auto, review, empty ou missing');
        $st = $pdo->prepare('SELECT * FROM aiimg_ts_items WHERE round_id=? AND state=? ORDER BY score DESC, sha256 LIMIT 24 OFFSET ' . max(0, min(100000, (int)($P['offset'] ?? 0)))); $st->execute([$r['id'], $f]);
        $n = (int)ai_pj_row($pdo, 'SELECT COUNT(*) AS n FROM aiimg_ts_items WHERE round_id=? AND state=?', [$r['id'], $f])['n'];
        $L = $st->fetchAll(PDO::FETCH_ASSOC); $im = [];
        if ($L) { $q = $pdo->prepare('SELECT * FROM aiimg_items WHERE sha256 IN (' . ai_wf_in($L) . ') AND id IN (SELECT item_id FROM aiimg_ds_members WHERE version_id=?)'); $q->execute(array_merge(array_column($L, 'sha256'), [$S['id']])); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $i) $im[$i['sha256']] = $i; }
        $pub = $im ? array_column(ai_md_items_public($pdo, $S, array_values($im), $deps, ['thumb']), null, 'sha256') : [];
        return ['total' => $n, 'items' => array_map(fn($i) => ['v' => $pub[$i['sha256']]['v'] ?? null, 'sha256' => $i['sha256'], 'state' => $i['state'], 'w' => (int)$i['w'], 'h' => (int)$i['h'], 'task_id' => $i['task_id'] ? (int)$i['task_id'] : null, 'labels' => json_decode((string)$i['labels_json'], true) ?: []], $L)];
    }
    case 'ts_review': {   // {uuid (ciclo), limit?, states?, assignees?, reviewer_id?}
        [$r, $s, $S] = ai_ts_round($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        $o = ai_ts_review($pdo, $r, $s, $S, json_decode($r['config_json'], true), $P, $deps, $uid, $isAdmin, $names);
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'teacher.review', "study:{$s['uuid']}", ['round' => (int)$r['number'], 'task' => $o['task_id'], 'images' => $o['images']]);
        return $o;
    }
    case 'ts_train': {   // {uuid (estudo), round? (uuid: usa os pseudo-labels aceites desse ciclo), distill?{model_id, model_version, method, weight?, temperature?}, + campos de tr_create}
        [$s, $S, $c] = ai_ts_study($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run'); $did = (int)$S['dataset_id']; $all = ai_an_classes($S['c']['d']) ?? []; $r = null;
        if ($s['status'] !== 'open') ai_pj_fail(409, 'O estudo está fechado');
        if (!empty($P['round'])) {
            $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_ts_rounds WHERE uuid=? AND study_id=?', [(string)$P['round'], $s['id']]);
            if (!$r || $r['status'] !== 'ready') ai_pj_fail(409, 'Esse ciclo não tem pseudo-labels prontos');
        }
        $D = is_array($P['distill'] ?? null) ? $P['distill'] : null; $kd = null;
        if ($D) {
            $t = null; foreach (ai_ts_candidates($pdo, $did, $uid, $isAdmin) as $x) if ($x['model_id'] === ($D['model_id'] ?? null) && $x['model_version'] === ($D['model_version'] ?? null)) $t = $x;
            if (!$t) ai_pj_fail(422, 'O professor da destilação tem de ser um modelo aprovado ou treinado por ti neste dataset');
            $kd = function (string $fw, array $base, array $classes) use ($pdo, $t, $D): array {
                $k = ai_ts_kd($pdo, $t, $fw, $base, array_column($classes, 'id'));
                if (!$k['methods']) ai_pj_fail(422, 'Knowledge distillation: ' . $k['reason']);
                if (!in_array($D['method'] ?? null, $k['methods'], true)) ai_pj_fail(422, 'Knowledge distillation: métodos possíveis com este par: ' . implode(', ', $k['methods']));
                $m = json_decode(ai_mr_version($pdo, $t['model_id'], $t['model_version'])['manifest'], true);
                return ['method' => $D['method'], 'weight' => ai_ts_num($D['weight'] ?? null, 0.01, 100, $fw === 'yolo' ? 6.0 : 1.0, 'weight'), 'temperature' => ai_ts_num($D['temperature'] ?? null, 0.5, 20, 1.0, 'temperature'),
                        'teacher' => ['id' => $t['model_id'], 'version' => $t['model_version'], 'license' => $t['license'], 'weights' => array_map(fn($w) => array_intersect_key($w, ['name' => 1, 'sha256' => 1, 'size' => 1]), $m['weights'])]];
            };
        }
        $X = ['study' => ['uuid' => $s['uuid'], 'name' => $s['name'], 'round' => $r ? (int)$r['number'] : null], 'distill' => $kd,
              'rows' => $r ? fn(array $sel, bool $assume) => array_diff($sel, json_decode($r['config_json'], true)['classes']) ? ai_pj_fail(422, 'O ciclo não procurou todas estas classes') : ai_ts_pseudo_rows($pdo, (int)$r['id'], $did, $all, $sel, $assume) : null];
        $o = ai_tr_api($pdo, 'tr_create', 'POST', $uid, $isAdmin, $names, ['version_id' => (int)$s['version_id']] + array_intersect_key($P, array_flip(['name', 'params', 'server_id', 'vram_mb', 'model_id', 'eval_test', 'accept_license']))
            + ['framework' => $P['framework'] ?? $c['student']['framework'], 'base' => $P['base'] ?? $c['student']['base'], 'classes' => $P['classes'] ?? $c['classes'], 'assume_complete' => $c['policy']['assume_complete']], [], ['tr_ext' => $X] + $deps, $depsFor, $isAdm);
        $pdo->prepare('INSERT INTO aiimg_ts_trains (study_id, round_id, train_uuid) VALUES (?,?,?)')->execute([$s['id'], $r['id'] ?? null, $o['uuid']]);
        return $o + ['sources' => json_decode(ai_pj_row($pdo, 'SELECT config_json FROM aiimg_tr_runs WHERE uuid=?', [$o['uuid']])['config_json'], true)['sources']];
    }
    case 'ts_cancel': {   // {uuid: estudo} → pára o ciclo em curso
        [$s, $S] = ai_ts_study($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run'); ai_ts_mine($s, $uid, $isAdmin);
        $r = ai_pj_row($pdo, "SELECT * FROM aiimg_ts_rounds WHERE study_id=? AND status IN ('predicting','fusing') ORDER BY id DESC LIMIT 1", [$s['id']]);
        if (!$r || !ai_al_move($pdo, 'aiimg_ts_rounds', (int)$r['id'], ['predicting', 'fusing'], 'cancelled')) ai_pj_fail(409, 'Não há nada a decorrer');
        $D = $depsFor((int)$r['created_by']);
        foreach (array_filter(array_merge(array_column(json_decode($r['config_json'], true)['teachers'], 'job'), [$r['job_uuid']])) as $j) ($D['job_cancel'])($j);
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'teacher.cancel', "study:{$s['uuid']}", ['round' => (int)$r['number']]);
        return ['ok' => true];
    }
    case 'ts_close': {
        [$s, $S] = ai_ts_study($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run'); ai_ts_mine($s, $uid, $isAdmin);
        if (ai_pj_row($pdo, "SELECT id FROM aiimg_ts_rounds WHERE study_id=? AND status IN ('launching','predicting','fusing','importing')", [$s['id']])) ai_pj_fail(409, 'Há um ciclo a decorrer: cancela-o primeiro');
        if (!ai_al_move($pdo, 'aiimg_ts_studies', (int)$s['id'], ['open'], 'closed')) ai_pj_fail(409, 'O estudo já está fechado');
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'teacher.close', "study:{$s['uuid']}");
        return ['ok' => true];
    }
    case 'ts_exports': {   // ?version_id → modelos treinados neste dataset e as exportações de cada um
        $S = $scope('view'); $sync();
        $st = $pdo->prepare("SELECT * FROM aiimg_tr_runs WHERE dataset_id=? AND status='done' AND model_version IS NOT NULL ORDER BY id DESC LIMIT 100"); $st->execute([$S['dataset_id']]); $o = [];
        $q = $pdo->prepare('SELECT * FROM aiimg_ts_exports WHERE train_uuid=? ORDER BY id DESC');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $q->execute([$r['uuid']]); $o[] = ai_tr_public($pdo, $r, $names) + ['imgsz' => json_decode($r['config_json'], true)['params']['imgsz'], 'own' => $isAdmin || (int)$r['created_by'] === $uid, 'exports' => array_map(fn($e) => ai_ts_export_public($pdo, $e, $names, $deps), $q->fetchAll(PDO::FETCH_ASSOC))]; }
        return ['models' => $o, 'caps' => $S['caps'], 'servers' => ai_ts_servers($pdo, $uid, $isAdmin), 'variants' => AI_TS_VARIANTS, 'variant_text' => AI_TS_VARIANT_TXT, 'agg' => ai_ex_is_agg($pdo, $S)];
    }
    case 'ts_export': {   // {uuid (treino), variants[], imgsz?, calibration?, server_id?}
        [$r, $S] = ai_tr_ctx($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run'); $c = json_decode($r['config_json'], true); $fw = $r['framework']; $pkg = AI_TR_FW[$fw]['pkg'];
        if ($r['status'] !== 'done' || !$r['model_version']) ai_pj_fail(409, 'Só se exporta um treino terminado');
        $mv = ai_mr_version($pdo, $r['model_id'], $r['model_version']); if (!$mv || $mv['status'] === 'retired') ai_pj_fail(409, 'O modelo já não está no Model Registry');
        if ($mv['status'] !== 'approved') ai_ts_mine($r, $uid, $isAdmin);   // um rascunho só corre nos servidores de quem o treinou
        $V = is_array($P['variants'] ?? null) ? array_values(array_intersect(AI_TS_VARIANTS[$fw], $P['variants'])) : [];
        if (!$V || count($V) !== count(array_unique($P['variants'], SORT_REGULAR))) ai_pj_fail(422, 'variants: ' . implode(', ', AI_TS_VARIANTS[$fw]));
        $z = $P['imgsz'] ?? $c['params']['imgsz']; if (!is_int($z) || $z < 64 || $z > 2048 || $z % 32) ai_pj_fail(422, 'imgsz: múltiplo de 32 entre 64 e 2048');
        $nc = (int)ai_ts_num($P['calibration'] ?? null, 16, 1000, 200, 'calibration'); $sid = ai_ts_server($pdo, $P['server_id'] ?? null, "$pkg.export", $uid, $isAdmin);
        $tr = $size = []; $u = ai_io_uuid(); $b = $mf = '';   // calibração: só imagens com que o modelo treinou
        if (($deps['lines'])(AI_TR_BUCKET, "training/{$r['uuid']}/request/items.jsonl", function ($d) use (&$tr) { if (($d['split'] ?? '') === 'train') $tr[] = $d['sha256']; }) !== true) ai_pj_fail(502, 'O pedido do treino não está legível no MinIO');
        ($deps['lines'])('ai-datasets', "training/{$r['uuid']}/train-val.jsonl", function ($d) use (&$size) { $size[$d['sha256']] = (int)$d['size']; });
        usort($tr, fn($a, $b) => strcmp(md5($u . $a), md5($u . $b))); $tr = array_slice($tr, 0, $nc);
        foreach ($tr as $sha) { $b .= ai_ds_json(['sha256' => $sha]) . "\n"; $mf .= ai_ds_json(['sha256' => $sha, 'size' => $size[$sha] ?? 0]) . "\n"; }
        $lic = json_decode($mv['manifest'], true)['license']['spdx'] ?? null; $p = "exports/$u"; $mod = ['id' => $r['model_id'], 'version' => $r['model_version']]; $conf = ai_tr_evals($pdo, (int)$r['id'])['val']['conf'] ?? null;
        $spec = ai_ds_json(['format' => AI_TS_EXPORT, 'run' => $u, 'framework' => $fw, 'classes' => $c['classes'], 'imgsz' => $z, 'conf' => $conf ?: 0.25, 'variants' => $V, 'model' => $mod, 'license' => $lic, 'items_sha256' => hash('sha256', $b)]);
        ai_emb_put($deps, AI_TR_BUCKET, "$p/request/spec.json", $spec, 'application/json');
        ai_emb_put($deps, AI_TR_BUCKET, "$p/request/items.jsonl", $b, 'application/x-ndjson');
        ai_emb_put($deps, 'ai-datasets', "$p/calibration.jsonl", $mf, 'application/x-ndjson');
        $j = ai_io_uuid();
        ($deps['job'])(['uuid' => $j, 'type' => "$pkg.export", 'name' => mb_substr('Exportar: ' . $r['name'], 0, 80), 'params' => (object)[],
            'inputs' => [['kind' => 's3', 'ref' => AI_TR_BUCKET . "/$p/request/", 'name' => 'pedido'], ['kind' => 's3', 'ref' => "ai-datasets/$p/calibration.jsonl", 'name' => 'imagens'], ['kind' => 's3', 'ref' => "ai-models/models/{$mod['id']}/{$mod['version']}/", 'name' => 'modelo']],
            'outputs' => [['kind' => 's3', 'ref' => AI_TR_BUCKET . "/$p/{run_id}/", 'name' => 'exportação']], 'server_id' => $sid, 'category' => 'batch', 'timeout' => 43200]);
        $pdo->prepare("INSERT INTO aiimg_ts_exports (uuid, train_uuid, project_id, dataset_id, status, config_json, job_uuid, created_by, created_at, updated_at) VALUES (?,?,?,?,'running',?,?,?,?,?)")
            ->execute([$u, $r['uuid'], $r['project_id'], $r['dataset_id'], ai_ds_json(['variants' => $V, 'imgsz' => $z, 'calibration' => count($tr), 'model' => $mod, 'license' => $lic, 'request_sha' => hash('sha256', $spec)]), $j, $uid, $now, $now]);
        ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'teacher.export', "model:{$mod['id']}", ['version' => $mod['version'], 'variants' => $V]);
        return ['uuid' => $u, 'job_uuid' => $j];
    }
    case 'ts_measure': {   // {uuid (exportação), variant, server_id, full?, images?, threads?} → no servidor ou Raspberry Pi escolhido. Usa a validação congelada do treino, nunca o teste.
        [$e, $r, $S] = ai_ts_export_ctx($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run'); $c = json_decode($r['config_json'], true); $v = null;
        foreach ($e['status'] === 'ready' ? json_decode($e['result_json'], true)['variants'] : [] as $x) if ($x['id'] === ($P['variant'] ?? '') && empty($x['error'])) $v = $x;
        if (!$v) ai_pj_fail(409, 'Esta variante não está exportada');
        if (empty($P['server_id'])) ai_pj_fail(422, 'Escolhe em que dispositivo se mede');
        $sid = ai_ts_server($pdo, $P['server_id'], 'pkedge.measure', $uid, $isAdmin); $full = ($P['full'] ?? true) !== false; $th = (int)ai_ts_num($P['threads'] ?? null, 0, 256, 0, 'threads'); $n = (int)ai_ts_num($P['images'] ?? null, 5, 1000, 50, 'images');
        $tk = "training/{$r['uuid']}/eval-val/request/truth.jsonl"; $truth = ($deps['store']['get'])(AI_TR_BUCKET, $tk); $sha = $c['truth']['val']['sha256'] ?? '';
        if (!is_string($truth) || hash('sha256', $truth) !== $sha) ai_pj_fail(502, 'A referência de validação deste treino não está legível no MinIO');
        $u = ai_io_uuid(); $p = "exports/{$e['uuid']}/measures/$u"; $size = $mf = []; $tot = $c['truth']['val']['images'];
        ($deps['lines'])('ai-datasets', "training/{$r['uuid']}/val.jsonl", function ($d) use (&$size) { $size[$d['sha256']] = (int)$d['size']; });
        foreach (array_slice(explode("\n", trim($truth)), 0, $full ? null : $n) as $l) { $s = json_decode($l, true)['sha256']; $mf[] = ai_ds_json(['sha256' => $s, 'size' => $size[$s] ?? 0]); }
        ai_emb_put($deps, AI_TR_BUCKET, "$p/request/spec.json", ai_ds_json(['format' => AI_TS_MEASURE, 'run' => $u, 'variant' => $v['id'], 'truth_sha' => $sha, 'classes' => array_map(fn($x) => ['id' => $x['id'], 'name' => $x['name']], $c['classes']), 'files' => array_map(fn($f) => ['name' => $f['name'], 'sha256' => $f['sha256']], $v['files']), 'full' => $full, 'images' => count($mf), 'threads' => $th]), 'application/json');
        ai_emb_put($deps, AI_TR_BUCKET, "$p/request/truth.jsonl", $truth, 'application/x-ndjson');
        ai_emb_put($deps, 'ai-datasets', "$p/images.jsonl", implode("\n", $mf) . "\n", 'application/x-ndjson');
        ($deps['job'])(['uuid' => $u, 'type' => 'pkedge.measure', 'name' => mb_substr("Medir {$v['id']}: {$r['name']}", 0, 80), 'params' => (object)[],
            'inputs' => [['kind' => 's3', 'ref' => AI_TR_BUCKET . "/$p/request/", 'name' => 'pedido'], ['kind' => 's3', 'ref' => "ai-datasets/$p/images.jsonl", 'name' => 'imagens'], ['kind' => 's3', 'ref' => AI_TR_BUCKET . "/exports/{$e['uuid']}/{$e['run_key']}/{$v['id']}/", 'name' => 'modelo']],
            'outputs' => [['kind' => 's3', 'ref' => AI_TR_BUCKET . "/$p/{run_id}/", 'name' => 'medição']], 'server_id' => $sid, 'category' => 'batch', 'timeout' => 86400]);
        $pdo->prepare("INSERT INTO aiimg_ts_measures (uuid, export_id, variant, status, config_json, created_by, created_at, updated_at) VALUES (?,?,?,'running',?,?,?,?)")
            ->execute([$u, $e['id'], $v['id'], ai_ds_json(['export' => $e['uuid'], 'truth_sha' => $sha, 'truth_images' => $tot, 'full' => $full, 'threads' => $th, 'server_id' => $sid, 'classes' => array_map(fn($x) => ['id' => $x['id'], 'name' => $x['name']], $c['classes'])]), $uid, $now, $now]);
        return ['uuid' => $u, 'images' => count($mf)];
    }
    case 'ts_compare': {   // ?version_id[&group=&ms=&size=&rss=&ap=] → pontos comparáveis, frente de Pareto e a melhor opção dentro dos limites (ms; MB; MB; 0–1)
        $S = $scope('view'); $sync(); $all = ai_ts_points($pdo, (int)$S['dataset_id']); $G = [];
        foreach ($all as $x) if ($x['ap'] !== null) { $G[$x['group']] ??= ['id' => $x['group'], 'device' => $x['device'], 'threads' => $x['threads'], 'truth' => $x['truth'], 'val_images' => $x['val_images'], 'n' => 0]; $G[$x['group']]['n']++; }
        usort($G, fn($a, $b) => $b['n'] <=> $a['n'] ?: strcmp($a['id'], $b['id']));
        $g = (string)($P['group'] ?? ''); if (!in_array($g, array_column($G, 'id'), true)) $g = $G[0]['id'] ?? null;
        $lim = [];
        foreach (['ms' => 1, 'size' => 1048576, 'rss' => 1, 'ap' => 1] as $k => $f) if (isset($P[$k]) && is_numeric($P[$k]) && $P[$k] > 0) $lim[$k] = (float)$P[$k] * $f;
        [$rows, $best] = ai_ts_pareto(array_values(array_filter($all, fn($x) => $x['group'] === $g && $x['ap'] !== null)), $lim);
        return ['groups' => $G, 'group' => $g, 'rows' => $rows, 'best' => $best, 'partial' => array_values(array_filter($all, fn($x) => $x['ap'] === null)), 'caps' => $S['caps'], 'agg' => ai_ex_is_agg($pdo, $S)];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
    return [];
}
