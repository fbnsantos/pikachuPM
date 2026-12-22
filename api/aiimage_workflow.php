<?php
// AI Image — Workflow colaborativo de anotação e revisão (PK schema 20).
//   Tarefas        wf_tasks · wf_task_get · wf_task_create · wf_task_update · wf_assign · wf_assignees
//   Estados        wf_submit (anotador → revisão) · wf_decide (revisor: approve | reject | reopen)
//   Imagem         wf_image (estado + quem + comentários) · wf_comments · wf_comment · wf_comment_resolve · wf_provenance
//   Propostas      wf_compare (humanas vs automáticas) · wf_proposals (aceitar/rejeitar uma a uma ou em lote)
//   Indicadores    wf_metrics (progresso e qualidade) · wf_publish_check · wf_publish (publica a versão depois da revisão)
//
// Estados de uma imagem numa tarefa (aiimg_wf_items.state):
//   unlabelled   sem anotações (nem cobertura) — ninguém começou
//   in_progress  há anotações humanas (ou a imagem foi verificada sem objectos) e ainda não foi submetida
//   proposed     há propostas automáticas (modelos/importações) por decidir
//   review       submetida pelo anotador, à espera de um revisor
//   approved     aprovada: o revisor validou as anotações pendentes da imagem
//   rejected     devolvida pelo revisor (com comentário) — volta a in_progress quando o anotador a altera
// unlabelled/in_progress/proposed são calculados a partir das anotações (ai_wf_auto) a cada gravação e quando se abre a tarefa;
// review/approved/rejected só mudam por decisão explícita de uma pessoa (ou quando o anotador volta a editar a imagem).
//
// Regras a manter:
//   • Nada se apaga: anotações continuam a ser revisões imutáveis (aiimage_annotations.php); os eventos e comentários só se acrescentam.
//   • Quem criou, corrigiu e validou uma anotação sai das próprias revisões (ai_wf_provenance), não de campos duplicados.
//   • Criar/atribuir/decidir precisa da capacidade «review» do projecto; anotar/submeter/comentar a de «annotate». Tudo verificado aqui.
//   • Uma imagem está, no máximo, numa tarefa aberta de cada dataset.
//   • As propostas automáticas nunca se aceitam sozinhas: aceitar/rejeitar é sempre uma decisão de uma pessoa (lote incluído).
//   • Aprovar nunca valida propostas por decidir (a não ser que o revisor peça explicitamente para as rejeitar).
//   • Publicar (wf_publish) exige tudo aprovado nas tarefas abertas e nenhuma proposta por decidir; só um gestor (capacidade publish)
//     pode forçar, e a publicação regista no manifesto o resumo da revisão (ai_wf_publish_header).

const AI_WF_ACTIONS = ['wf_tasks', 'wf_task_get', 'wf_task_create', 'wf_task_update', 'wf_assign', 'wf_assignees', 'wf_submit', 'wf_decide', 'wf_image',
                       'wf_comments', 'wf_comment', 'wf_comment_resolve', 'wf_provenance', 'wf_compare', 'wf_proposals', 'wf_metrics', 'wf_publish_check', 'wf_publish'];
const AI_WF_GET = ['wf_tasks', 'wf_task_get', 'wf_assignees', 'wf_image', 'wf_comments', 'wf_provenance', 'wf_compare', 'wf_metrics', 'wf_publish_check'];
const AI_WF_STATES = ['unlabelled' => 'por anotar', 'in_progress' => 'em curso', 'proposed' => 'propostas por decidir', 'review' => 'em revisão', 'approved' => 'aprovada', 'rejected' => 'devolvida'];
const AI_WF_AUTO = ['unlabelled', 'in_progress', 'proposed'];            // estados calculados a partir das anotações
const AI_WF_PRIORITIES = [0 => 'baixa', 1 => 'normal', 2 => 'alta', 3 => 'urgente'];
const AI_WF_BATCH = 500;           // imagens por decisão/proposta em lote
const AI_WF_PROPOSALS_MAX = 1000;  // propostas num pedido
const AI_WF_IOU = 0.5;

function ai_wf_schema(PDO $pdo): void {
    if (ai_ds_sqlite($pdo)) {
        foreach ([
            "CREATE TABLE IF NOT EXISTS aiimg_wf_tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, dataset_id INT NOT NULL, version_id INT NOT NULL, name TEXT NOT NULL, description TEXT NULL,
                priority INT NOT NULL DEFAULT 1, status TEXT NOT NULL DEFAULT 'open', due_date TEXT NULL, reviewer_id INT NULL, four_eyes INT NOT NULL DEFAULT 0,
                created_by INT NULL, created_at TEXT NOT NULL, closed_at TEXT NULL, closed_by INT NULL)",
            "CREATE INDEX IF NOT EXISTS idx_wf_t ON aiimg_wf_tasks (dataset_id, status)",
            "CREATE TABLE IF NOT EXISTS aiimg_wf_items (task_id INT NOT NULL, dataset_id INT NOT NULL, sha256 TEXT NOT NULL, assignee_id INT NULL, reviewer_id INT NULL, priority INT NULL,
                state TEXT NOT NULL, pos INT NOT NULL DEFAULT 0, updated_by INT NULL, updated_at TEXT NOT NULL, submitted_at TEXT NULL, decided_at TEXT NULL, PRIMARY KEY (task_id, sha256))",
            "CREATE INDEX IF NOT EXISTS idx_wf_i1 ON aiimg_wf_items (dataset_id, sha256)",
            "CREATE INDEX IF NOT EXISTS idx_wf_i2 ON aiimg_wf_items (task_id, state)",
            "CREATE INDEX IF NOT EXISTS idx_wf_i3 ON aiimg_wf_items (assignee_id)",
            "CREATE TABLE IF NOT EXISTS aiimg_wf_events (id INTEGER PRIMARY KEY AUTOINCREMENT, dataset_id INT NOT NULL, task_id INT NULL, sha256 TEXT NULL, user_id INT NULL,
                kind TEXT NOT NULL, from_state TEXT NULL, to_state TEXT NULL, note TEXT NULL, created_at TEXT NOT NULL)",
            "CREATE INDEX IF NOT EXISTS idx_wf_e1 ON aiimg_wf_events (dataset_id, id)",
            "CREATE INDEX IF NOT EXISTS idx_wf_e2 ON aiimg_wf_events (task_id, sha256, id)",
            "CREATE TABLE IF NOT EXISTS aiimg_wf_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, dataset_id INT NOT NULL, sha256 TEXT NOT NULL, annotation_uid TEXT NULL, task_id INT NULL,
                user_id INT NULL, body TEXT NOT NULL, resolved INT NOT NULL DEFAULT 0, resolved_by INT NULL, resolved_at TEXT NULL, created_at TEXT NOT NULL)",
            "CREATE INDEX IF NOT EXISTS idx_wf_c ON aiimg_wf_comments (dataset_id, sha256, id)",
        ] as $q) $pdo->exec($q);
        return;
    }
    $o = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_wf_tasks (id INT AUTO_INCREMENT PRIMARY KEY, dataset_id INT NOT NULL, version_id INT NOT NULL, name VARCHAR(120) NOT NULL, description VARCHAR(1000) NULL,
        priority TINYINT NOT NULL DEFAULT 1, status VARCHAR(8) NOT NULL DEFAULT 'open', due_date DATE NULL, reviewer_id INT NULL, four_eyes TINYINT NOT NULL DEFAULT 0,
        created_by INT NULL, created_at DATETIME NOT NULL, closed_at DATETIME NULL, closed_by INT NULL, INDEX idx_ds (dataset_id, status)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_wf_items (task_id INT NOT NULL, dataset_id INT NOT NULL, sha256 CHAR(64) NOT NULL, assignee_id INT NULL, reviewer_id INT NULL, priority TINYINT NULL,
        state VARCHAR(16) NOT NULL, pos BIGINT NOT NULL DEFAULT 0, updated_by INT NULL, updated_at DATETIME NOT NULL, submitted_at DATETIME NULL, decided_at DATETIME NULL,
        PRIMARY KEY (task_id, sha256), INDEX idx_img (dataset_id, sha256), INDEX idx_state (task_id, state), INDEX idx_asg (assignee_id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_wf_events (id BIGINT AUTO_INCREMENT PRIMARY KEY, dataset_id INT NOT NULL, task_id INT NULL, sha256 CHAR(64) NULL, user_id INT NULL,
        kind VARCHAR(16) NOT NULL, from_state VARCHAR(16) NULL, to_state VARCHAR(16) NULL, note VARCHAR(1000) NULL, created_at DATETIME NOT NULL,
        INDEX idx_ds (dataset_id, id), INDEX idx_img (task_id, sha256, id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_wf_comments (id BIGINT AUTO_INCREMENT PRIMARY KEY, dataset_id INT NOT NULL, sha256 CHAR(64) NOT NULL,
        annotation_uid VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL, task_id INT NULL, user_id INT NULL, body TEXT NOT NULL, resolved TINYINT NOT NULL DEFAULT 0,
        resolved_by INT NULL, resolved_at DATETIME NULL, created_at DATETIME NOT NULL, INDEX idx_img (dataset_id, sha256, id)) $o");
}

// ───────────────────────── regras puras (testadas sem BD) ─────────────────────────
// $f = ['human' => pendentes humanas, 'proposals' => propostas automáticas pendentes, 'validated' => validadas, 'rejected' => retiradas, 'cov' => estado da cobertura|null]
function ai_wf_auto(string $state, array $f): string {
    if (!in_array($state, AI_WF_AUTO, true)) return $state;
    if (($f['proposals'] ?? 0) > 0) return 'proposed';
    if (($f['human'] ?? 0) > 0 || ($f['validated'] ?? 0) > 0 || in_array($f['cov'] ?? null, ['complete', 'empty', 'partial'], true)) return 'in_progress';
    return 'unlabelled';
}
// Porque é que uma imagem não pode ser submetida (null = pode)
function ai_wf_submit_block(string $state, array $f): ?string {
    if (in_array($state, ['review', 'approved'], true)) return $state === 'review' ? 'já está em revisão' : 'já está aprovada';
    if (($f['proposals'] ?? 0) > 0) return $f['proposals'] . ' proposta(s) automática(s) por decidir (aceita ou rejeita-as primeiro)';
    if (($f['human'] ?? 0) === 0 && ($f['validated'] ?? 0) === 0 && !in_array($f['cov'] ?? null, ['complete', 'empty'], true)) return 'sem anotações: anota-a ou marca-a como «verificada sem objectos»';
    return null;
}
function ai_wf_bbox(array $a): ?array {   // [x1, y1, x2, y2] em píxeis da imagem original
    switch ($a['type'] ?? '') {
    case 'bbox': $b = $a['bbox'] ?? null; return is_array($b) ? [$b['x'], $b['y'], $b['x'] + $b['w'], $b['y'] + $b['h']] : null;
    case 'obbox':
        $b = $a['obbox'] ?? null;
        if (!is_array($b)) return null;
        $t = deg2rad((float)$b['angle']); $c = cos($t); $s = sin($t); $xs = $ys = [];
        foreach ([[-1, -1], [1, -1], [1, 1], [-1, 1]] as [$ux, $uy]) { $dx = $ux * $b['w'] / 2; $dy = $uy * $b['h'] / 2; $xs[] = $b['cx'] + $dx * $c - $dy * $s; $ys[] = $b['cy'] + $dx * $s + $dy * $c; }
        return [min($xs), min($ys), max($xs), max($ys)];
    case 'polygon':
        $xs = $ys = [];
        foreach ($a['polygons'] ?? [] as $p) foreach ($p['outer'] ?? [] as $pt) { $xs[] = $pt[0]; $ys[] = $pt[1]; }
        return $xs ? [min($xs), min($ys), max($xs), max($ys)] : null;
    case 'keypoints':
        if (isset($a['bbox']) && is_array($a['bbox'])) return [$a['bbox']['x'], $a['bbox']['y'], $a['bbox']['x'] + $a['bbox']['w'], $a['bbox']['y'] + $a['bbox']['h']];
        $xs = $ys = [];
        foreach ($a['keypoints'] ?? [] as $k) if (($k['v'] ?? 2) > 0) { $xs[] = $k['x']; $ys[] = $k['y']; }
        return $xs ? [min($xs), min($ys), max($xs), max($ys)] : null;
    case 'mask':
        $b = $a['bbox'] ?? null; return is_array($b) ? [$b['x'], $b['y'], $b['x'] + $b['w'], $b['y'] + $b['h']] : null;
    }
    return null;
}
function ai_wf_iou(array $a, array $b): float {
    $w = min($a[2], $b[2]) - max($a[0], $b[0]); $h = min($a[3], $b[3]) - max($a[1], $b[1]);
    if ($w <= 0 || $h <= 0) return 0.0;
    $i = $w * $h; $u = ($a[2] - $a[0]) * ($a[3] - $a[1]) + ($b[2] - $b[0]) * ($b[3] - $b[1]) - $i;
    return $u > 0 ? $i / $u : 0.0;
}
// Anotações humanas e automáticas de uma imagem (documentos já descodificados: ['a' => anotação, 'orig' => anotação original da proposta|null]).
// Devolve pares (IoU ≥ limiar, mais sobrepostos primeiro, cada anotação só uma vez), correcções (proposta → versão humana) e as que ficam sem par.
function ai_wf_match(array $humans, array $autos, array $corrected, float $thr = AI_WF_IOU): array {
    $cand = [];
    foreach ($humans as $hi => $h) foreach ($autos as $ai => $a) {
        if (($h['type'] ?? '') !== ($a['type'] ?? '') && !(ai_wf_bbox($h) && ai_wf_bbox($a))) continue;
        $bh = ai_wf_bbox($h); $ba = ai_wf_bbox($a);
        if ($bh && $ba) { $v = ai_wf_iou($bh, $ba); if ($v >= $thr) $cand[] = [$v, $hi, $ai]; }
        elseif (!$bh && !$ba && in_array($h['type'], ['classification', 'attributes'], true)) $cand[] = [1.0, $hi, $ai];
    }
    usort($cand, fn($x, $y) => $y[0] <=> $x[0] ?: $x[1] <=> $y[1] ?: $x[2] <=> $y[2]);
    $uh = $ua = $pairs = [];
    foreach ($cand as [$v, $hi, $ai]) {
        if (isset($uh[$hi]) || isset($ua[$ai])) continue;
        $uh[$hi] = $ua[$ai] = true;
        $pairs[] = ['human' => $hi, 'auto' => $ai, 'iou' => round($v, 3), 'same_class' => ($humans[$hi]['class']['id'] ?? null) === ($autos[$ai]['class']['id'] ?? null)];
    }
    $cor = [];
    foreach ($corrected as $ci => $c) {
        $bo = ai_wf_bbox($c['orig']); $bn = ai_wf_bbox($c['a']);
        $cor[] = ['index' => $ci, 'iou' => $bo && $bn ? round(ai_wf_iou($bo, $bn), 3) : null,
                  'class_changed' => ($c['orig']['class']['id'] ?? null) !== ($c['a']['class']['id'] ?? null)];
    }
    return ['pairs' => $pairs, 'corrected' => $cor, 'only_human' => array_values(array_diff(array_keys($humans), array_keys($uh))), 'only_auto' => array_values(array_diff(array_keys($autos), array_keys($ua)))];
}
// Quem criou, corrigiu e validou: a partir das revisões de UMA anotação (ordem crescente). $by(row) → nome de quem gravou a revisão.
function ai_wf_provenance(array $revs, callable $by): array {
    $out = ['created' => null, 'corrected' => [], 'validated' => null, 'rejected' => null, 'status' => null, 'revisions' => count($revs)];
    $prev = null;
    foreach ($revs as $r) {
        $d = is_array($r['data']) ? $r['data'] : (json_decode($r['data_json'] ?? '', true) ?: []);
        $who = $by($r);
        $rev = ['by' => $who, 'at' => $r['created_at'], 'revision' => (int)$r['revision']];
        if ($prev === null) {
            $out['created'] = $rev + ['origin' => $d['origin'] ?? null, 'model' => $d['model']['name'] ?? null, 'model_version' => $d['model']['version'] ?? null,
                                      'confidence' => $d['confidence'] ?? null, 'author' => $d['author']['name'] ?? null];
        } else {
            $st = $d['status'] ?? 'pending'; $ps = $prev['status'] ?? 'pending';
            if ($st !== $ps) {
                $rv = ['by' => $d['review']['by']['name'] ?? $who, 'at' => $d['review']['at'] ?? $r['created_at'], 'revision' => (int)$r['revision'], 'note' => $d['review']['note'] ?? null];
                if ($st === 'validated') { $out['validated'] = $rv; $out['rejected'] = null; }
                elseif ($st === 'rejected') { $out['rejected'] = $rv; $out['validated'] = null; }
                else { $out['validated'] = $out['rejected'] = null; $out['corrected'][] = $rev + ['what' => 'reaberta']; }
            } else {
                $what = !empty($d['derived_from']) && empty($prev['derived_from']) ? 'proposta adoptada/corrigida' : 'editada';
                $out['corrected'][] = $rev + ['what' => $what];
                if ($out['validated']) $out['validated'] = null;   // alterada depois de validada: a validação deixou de valer
            }
        }
        $out['status'] = $d['status'] ?? 'pending';
        $prev = $d;
    }
    return $out;
}

// ───────────────────────── acesso a dados ─────────────────────────
function ai_wf_user_cap(PDO $pdo, int $pid, int $u, string $cap): bool {
    $c = $u > 0 ? ai_pj_ctx_or_null($pdo, $pid, $u, false) : null;
    return $c !== null && ai_pj_can($c, $cap);
}
function ai_wf_in(array $v): string { return implode(',', array_fill(0, count($v), '?')); }
// Factos das anotações por imagem (anotações actuais): contagens de pendentes humanas, propostas pendentes, validadas e retiradas + cobertura
function ai_wf_facts(PDO $pdo, int $did, array $shas): array {
    $o = [];
    foreach ($shas as $s) $o[$s] = ['human' => 0, 'proposals' => 0, 'validated' => 0, 'rejected' => 0, 'cov' => null];
    foreach (array_chunk(array_values($shas), 400) as $ch) {
        $st = $pdo->prepare("SELECT image_sha256 AS s, CASE WHEN origin='human' THEN 1 ELSE 0 END AS h, status, COUNT(*) AS n FROM aiimg_annotations
                             WHERE dataset_id=? AND is_current=1 AND image_sha256 IN (" . ai_wf_in($ch) . ") GROUP BY image_sha256, CASE WHEN origin='human' THEN 1 ELSE 0 END, status");
        $st->execute(array_merge([$did], $ch));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $n = (int)$r['n'];
            if ($r['status'] === 'validated') $o[$r['s']]['validated'] += $n;
            elseif ($r['status'] === 'rejected') $o[$r['s']]['rejected'] += $n;
            elseif ((int)$r['h'] === 1) $o[$r['s']]['human'] += $n;
            else $o[$r['s']]['proposals'] += $n;
        }
        $st = $pdo->prepare("SELECT image_sha256 AS s, status FROM aiimg_an_coverage WHERE dataset_id=? AND is_current=1 AND image_sha256 IN (" . ai_wf_in($ch) . ")");
        $st->execute(array_merge([$did], $ch));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['s']]['cov'] = $r['status'];
    }
    return $o;
}
function ai_wf_log(PDO $pdo, int $did, ?int $task, ?string $sha, int $uid, string $kind, ?string $from = null, ?string $to = null, ?string $note = null): void {
    $pdo->prepare("INSERT INTO aiimg_wf_events (dataset_id, task_id, sha256, user_id, kind, from_state, to_state, note, created_at) VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute([$did, $task, $sha, $uid ?: null, mb_substr($kind, 0, 16), $from, $to, $note !== null && $note !== '' ? mb_substr($note, 0, 1000) : null, ai_pj_now()]);
}
// Mudança de estado condicional (outra pessoa pode ter mudado a imagem entretanto) + evento. Devolve true se mudou.
function ai_wf_set_state(PDO $pdo, array $it, string $to, int $uid, string $kind = 'state', ?string $note = null): bool {
    $now = ai_pj_now();
    $set = 'state=?, updated_by=?, updated_at=?'; $args = [$to, $uid ?: null, $now];
    if ($to === 'review') { $set .= ', submitted_at=?'; $args[] = $now; }
    if (in_array($to, ['approved', 'rejected'], true)) { $set .= ', decided_at=?'; $args[] = $now; }
    $st = $pdo->prepare("UPDATE aiimg_wf_items SET $set WHERE task_id=? AND sha256=? AND state=?");
    $st->execute(array_merge($args, [(int)$it['task_id'], $it['sha256'], $it['state']]));
    if ($st->rowCount() !== 1) return false;
    ai_wf_log($pdo, (int)$it['dataset_id'], (int)$it['task_id'], $it['sha256'], $uid, $kind, $it['state'], $to, $note);
    return true;
}
// Recalcula os estados automáticos das imagens de uma tarefa (anotações novas/propostas decididas por outros caminhos)
function ai_wf_refresh(PDO $pdo, int $taskId): int {
    $t = ai_pj_row($pdo, "SELECT dataset_id FROM aiimg_wf_tasks WHERE id=?", [$taskId]);
    if (!$t) return 0;
    $st = $pdo->prepare("SELECT * FROM aiimg_wf_items WHERE task_id=? AND state IN ('unlabelled','in_progress','proposed')");
    $st->execute([$taskId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $n = 0;
    foreach (array_chunk($rows, 400) as $ch) {
        $f = ai_wf_facts($pdo, (int)$t['dataset_id'], array_column($ch, 'sha256'));
        foreach ($ch as $r) { $to = ai_wf_auto($r['state'], $f[$r['sha256']]); if ($to !== $r['state'] && ai_wf_set_state($pdo, $r, $to, 0, 'auto')) $n++; }
    }
    return $n;
}
// Linha da imagem na tarefa aberta do dataset (ou null)
function ai_wf_item_for(PDO $pdo, int $did, string $sha): ?array {
    return ai_pj_row($pdo, "SELECT i.*, t.name AS task_name, t.four_eyes, t.priority AS task_priority, t.due_date, t.version_id, t.reviewer_id AS task_reviewer
                            FROM aiimg_wf_items i JOIN aiimg_wf_tasks t ON t.id=i.task_id WHERE i.dataset_id=? AND i.sha256=? AND t.status='open' LIMIT 1", [$did, $sha]);
}
// Chamado depois de alguém gravar anotações da imagem (Annotation Studio, propostas): reabre o que estava em revisão/aprovado/devolvido,
// reclama a imagem se ninguém a tinha e recalcula o estado automático.
function ai_wf_touch(PDO $pdo, int $did, string $sha, int $uid): void {
    $it = ai_wf_item_for($pdo, $did, $sha);
    if (!$it) return;
    if ($uid && $it['assignee_id'] === null) { $pdo->prepare("UPDATE aiimg_wf_items SET assignee_id=? WHERE task_id=? AND sha256=? AND assignee_id IS NULL")->execute([$uid, (int)$it['task_id'], $sha]); ai_wf_log($pdo, $did, (int)$it['task_id'], $sha, $uid, 'assign', null, null, 'reclamada ao anotar'); }
    if (in_array($it['state'], ['review', 'approved', 'rejected'], true)) {
        if (ai_wf_set_state($pdo, $it, 'in_progress', $uid, 'state', 'alterada depois de ' . AI_WF_STATES[$it['state']])) $it['state'] = 'in_progress';
        else return;
    }
    $f = ai_wf_facts($pdo, $did, [$sha])[$sha];
    $to = ai_wf_auto($it['state'], $f);
    if ($to !== $it['state']) ai_wf_set_state($pdo, $it, $to, $uid, 'auto');
}
function ai_wf_counts(PDO $pdo, array $taskIds): array {
    $o = [];
    foreach ($taskIds as $id) $o[$id] = array_fill_keys(array_keys(AI_WF_STATES), 0);
    if (!$taskIds) return $o;
    $st = $pdo->prepare("SELECT task_id, state, COUNT(*) AS n FROM aiimg_wf_items WHERE task_id IN (" . ai_wf_in($taskIds) . ") GROUP BY task_id, state");
    $st->execute(array_values($taskIds));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['task_id']][$r['state']] = (int)$r['n'];
    return $o;
}
function ai_wf_task_public(array $t, array $counts, callable $uname, array $mine = []): array {
    $total = array_sum($counts);
    return ['id' => (int)$t['id'], 'dataset_id' => (int)$t['dataset_id'], 'version_id' => (int)$t['version_id'], 'name' => $t['name'], 'description' => (string)$t['description'],
            'priority' => (int)$t['priority'], 'priority_label' => AI_WF_PRIORITIES[(int)$t['priority']] ?? 'normal', 'status' => $t['status'], 'due_date' => $t['due_date'],
            'overdue' => $t['status'] === 'open' && $t['due_date'] && substr((string)$t['due_date'], 0, 10) < date('Y-m-d') && $counts['approved'] < $total,
            'reviewer_id' => $t['reviewer_id'] !== null ? (int)$t['reviewer_id'] : null, 'reviewer' => $t['reviewer_id'] !== null ? $uname((int)$t['reviewer_id']) : null,
            'four_eyes' => (bool)$t['four_eyes'], 'created_by' => $uname((int)$t['created_by']), 'created_at' => $t['created_at'], 'closed_at' => $t['closed_at'],
            'counts' => $counts, 'total' => $total, 'done_pct' => $total ? round(100 * $counts['approved'] / $total, 1) : 0, 'mine' => $mine];
}
// Tarefa + âmbito (a versão onde foi criada; se já não existe, a mais recente do dataset)
function ai_wf_task_ctx(PDO $pdo, int $id, int $uid, bool $isAdmin, ?string $need = null): array {
    $t = $id > 0 ? ai_pj_row($pdo, "SELECT * FROM aiimg_wf_tasks WHERE id=?", [$id]) : null;
    if (!$t) ai_pj_fail(404, 'Tarefa não encontrada');
    if (!ai_pj_row($pdo, "SELECT 1 AS x FROM aiimg_ds_versions WHERE id=?", [(int)$t['version_id']])) {
        $nv = ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? ORDER BY id DESC LIMIT 1", [(int)$t['dataset_id']]);
        if (!$nv) ai_pj_fail(404, 'O dataset da tarefa já não tem versões');
        $pdo->prepare("UPDATE aiimg_wf_tasks SET version_id=? WHERE id=?")->execute([(int)$nv['id'], $id]);
        $t['version_id'] = (int)$nv['id'];
    }
    $S = ai_md_scope($pdo, ['version_id' => (int)$t['version_id']], $uid, $isAdmin);
    if ($need) ai_md_need($pdo, $S, $need, $uid, 'wf_' . $need);
    return [$t, $S];
}
function ai_wf_prio($v, int $def = 1): int {
    if ($v === null || $v === '') return $def;
    if (is_string($v) && ($k = array_search($v, AI_WF_PRIORITIES, true)) !== false) return (int)$k;
    $v = (int)$v;
    if (!isset(AI_WF_PRIORITIES[$v])) ai_pj_fail(422, 'priority: 0 (baixa) a 3 (urgente)');
    return $v;
}
function ai_wf_date($v): ?string {
    if ($v === null || $v === '') return null;
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))) ai_pj_fail(422, 'due_date: AAAA-MM-DD');
    return $v;
}
// Imagens de uma tarefa: lista explícita (shas) ou "todas" com filtro por estado/atribuição
function ai_wf_pick(PDO $pdo, array $t, array $P, int $uid): array {
    $w = ['task_id=?']; $a = [(int)$t['id']];
    if (isset($P['shas'])) {
        $sh = ai_ex_shas($P['shas'], AI_EX_IDS_MAX);
        if (!$sh) return [];
        $w[] = 'sha256 IN (' . ai_wf_in($sh) . ')'; $a = array_merge($a, $sh);
    } elseif (empty($P['all'])) ai_pj_fail(422, 'Indica as imagens (shas) ou all = true');
    $f = is_array($P['filter'] ?? null) ? $P['filter'] : [];
    if ($states = ai_ex_list($f['state'] ?? null, array_keys(AI_WF_STATES))) { $w[] = 'state IN (' . ai_wf_in($states) . ')'; $a = array_merge($a, $states); }
    if (isset($f['assignee'])) {
        if ($f['assignee'] === 'none') $w[] = 'assignee_id IS NULL';
        else { $w[] = 'assignee_id=?'; $a[] = $f['assignee'] === 'me' ? $uid : (int)$f['assignee']; }
    }
    $st = $pdo->prepare("SELECT * FROM aiimg_wf_items WHERE " . implode(' AND ', $w) . " ORDER BY pos, sha256 LIMIT " . (AI_EX_IDS_MAX + 1));
    $st->execute($a);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) > AI_EX_IDS_MAX) ai_pj_fail(422, 'Demasiadas imagens: restringe o filtro');
    return $rows;
}
function ai_wf_comment_public(array $r, callable $uname): array {
    return ['id' => (int)$r['id'], 'sha256' => $r['sha256'], 'annotation_id' => $r['annotation_uid'], 'task_id' => $r['task_id'] !== null ? (int)$r['task_id'] : null,
            'user_id' => (int)$r['user_id'], 'by' => $uname((int)$r['user_id']), 'body' => $r['body'], 'resolved' => (bool)$r['resolved'],
            'resolved_by' => $r['resolved_by'] !== null ? $uname((int)$r['resolved_by']) : null, 'resolved_at' => $r['resolved_at'], 'at' => $r['created_at']];
}
function ai_wf_add_comment(PDO $pdo, int $did, string $sha, ?string $annId, ?int $taskId, int $uid, string $body): int {
    $pdo->prepare("INSERT INTO aiimg_wf_comments (dataset_id, sha256, annotation_uid, task_id, user_id, body, created_at) VALUES (?,?,?,?,?,?,?)")
        ->execute([$did, $sha, $annId, $taskId, $uid ?: null, $body, ai_pj_now()]);
    return (int)$pdo->lastInsertId();
}
// Informação do fluxo para uma imagem (Annotation Studio, Data Explorer): null se não está em nenhuma tarefa aberta
function ai_wf_image_info(PDO $pdo, array $S, string $sha, int $uid, callable $uname): ?array {
    $did = (int)$S['dataset_id'];
    $it = ai_wf_item_for($pdo, $did, $sha);
    $cm = ai_pj_row($pdo, "SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN resolved=0 THEN 1 ELSE 0 END),0) AS o FROM aiimg_wf_comments WHERE dataset_id=? AND sha256=?", [$did, $sha]);
    $comments = ['total' => (int)($cm['n'] ?? 0), 'open' => (int)($cm['o'] ?? 0)];
    if (!$it) return ['task' => null, 'comments' => $comments];
    $f = ai_wf_facts($pdo, $did, [$sha])[$sha];
    $caps = $S['caps'];
    $mine = $it['assignee_id'] !== null && (int)$it['assignee_id'] === $uid;
    $canSubmit = in_array('annotate', $caps, true) && ($mine || in_array('review', $caps, true)) && ai_wf_submit_block($it['state'], $f) === null;
    $self = $it['four_eyes'] && $it['assignee_id'] !== null && (int)$it['assignee_id'] === $uid;
    return ['task' => ['id' => (int)$it['task_id'], 'name' => $it['task_name'], 'four_eyes' => (bool)$it['four_eyes'], 'due_date' => $it['due_date'], 'version_id' => (int)$it['version_id']],
            'state' => $it['state'], 'state_label' => AI_WF_STATES[$it['state']] ?? $it['state'],
            'assignee' => $it['assignee_id'] !== null ? ['id' => (int)$it['assignee_id'], 'name' => $uname((int)$it['assignee_id'])] : null,
            'reviewer' => ($it['reviewer_id'] ?? $it['task_reviewer']) !== null ? ['id' => (int)($it['reviewer_id'] ?? $it['task_reviewer']), 'name' => $uname((int)($it['reviewer_id'] ?? $it['task_reviewer']))] : null,
            'priority' => (int)($it['priority'] ?? $it['task_priority']), 'facts' => $f, 'comments' => $comments,
            'why' => function_exists('ai_al_why') ? ai_al_why($pdo, $S, $sha, (int)$it['task_id']) : [],
            'submit_block' => ai_wf_submit_block($it['state'], $f),
            'can' => ['submit' => $canSubmit, 'decide' => in_array('review', $caps, true) && $it['state'] === 'review' && !$self,
                      'reopen' => in_array('review', $caps, true) && in_array($it['state'], ['approved', 'rejected'], true), 'comment' => in_array('annotate', $caps, true)]];
}
// Mapa sha → {state, task_id, assignee} para os cartões do Data Explorer / fila do Annotation Studio
function ai_wf_item_map(PDO $pdo, int $did, array $shas, callable $uname): array {
    $o = [];
    foreach (array_chunk(array_values($shas), 400) as $ch) {
        $st = $pdo->prepare("SELECT i.sha256, i.state, i.task_id, i.assignee_id FROM aiimg_wf_items i JOIN aiimg_wf_tasks t ON t.id=i.task_id
                             WHERE i.dataset_id=? AND t.status='open' AND i.sha256 IN (" . ai_wf_in($ch) . ")");
        $st->execute(array_merge([$did], $ch));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['sha256']] = ['state' => $r['state'], 'task_id' => (int)$r['task_id'], 'assignee' => $r['assignee_id'] !== null ? $uname((int)$r['assignee_id']) : null];
    }
    return $o;
}
function ai_wf_facet(PDO $pdo, string $fw, array $a, int $did): array {   // contagens por estado no conjunto filtrado do Explorer
    $st = $pdo->prepare("SELECT w.state AS k, COUNT(*) AS n FROM aiimg_wf_items w JOIN aiimg_wf_tasks t ON t.id=w.task_id
                         WHERE w.dataset_id=? AND t.status='open' AND w.sha256 IN (SELECT i.sha256 FROM $fw) GROUP BY w.state");
    $st->execute(array_merge([$did], $a));
    return array_column($st->fetchAll(PDO::FETCH_ASSOC), 'n', 'k');
}

// ───────────────────────── propostas (decisões individuais ou em lote) ─────────────────────────
// Rows (anotações actuais, pendentes, não humanas) → {sha => [linhas]}
function ai_wf_proposal_rows(PDO $pdo, int $did, array $shas, array $opt = []): array {
    $o = [];
    foreach (array_chunk(array_values($shas), 300) as $ch) {
        $w = "dataset_id=? AND is_current=1 AND status='pending' AND origin<>'human' AND image_sha256 IN (" . ai_wf_in($ch) . ')'; $a = array_merge([$did], $ch);
        if (isset($opt['min_confidence'])) { $w .= ' AND confidence>=?'; $a[] = (float)$opt['min_confidence']; }
        if (isset($opt['max_confidence'])) { $w .= ' AND confidence<?'; $a[] = (float)$opt['max_confidence']; }
        if (!empty($opt['class_ids'])) { $w .= ' AND class_id IN (' . ai_wf_in($opt['class_ids']) . ')'; $a = array_merge($a, $opt['class_ids']); }
        if (!empty($opt['model'])) { $w .= ' AND model_name=?'; $a[] = $opt['model']; }
        $st = $pdo->prepare("SELECT * FROM aiimg_annotations WHERE $w ORDER BY image_sha256, id");
        $st->execute($a);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['image_sha256']][] = $r;
    }
    return $o;
}
// Decide as propostas de uma imagem. Quem pode rever valida/rejeita directamente; quem só anota adopta a proposta como anotação sua
// (humana, derivada da proposta) ou retira-a — o revisor valida depois. $rows: linhas de aiimg_annotations.
function ai_wf_decide_proposals(PDO $pdo, array $S, string $sha, array $rows, string $decision, int $uid, bool $isAdmin, array $names, array $deps, string $note = ''): array {
    $did = (int)$S['dataset_id'];
    $canReview = in_array('review', $S['caps'], true);
    $store = $deps['store'] ?? [];
    if ($canReview) {
        $items = array_map(fn($r) => ['id' => $r['uid'], 'revision' => (int)$r['revision'], 'decision' => $decision === 'accept' ? 'validate' : 'reject'] + ($note !== '' ? ['note' => $note] : []), $rows);
        ai_an_api($pdo, 'an_review', 'POST', $uid, $isAdmin, $names, ['dataset_id' => $did, 'items' => $items], [], $store);
        return ['mode' => 'review', 'n' => count($rows)];
    }
    $dim = ai_pj_row($pdo, "SELECT width, height FROM aiimg_an_images WHERE sha256=?", [$sha]);
    if (!$dim) ai_pj_fail(409, 'Dimensões da imagem desconhecidas: abre-a no Annotation Studio primeiro');
    $anns = [];
    foreach ($rows as $r) {
        $a = json_decode($r['data_json'], true);
        unset($a['revision'], $a['created_at'], $a['review'], $a['author']);
        if ($decision === 'accept') { $a['origin'] = 'human'; unset($a['model'], $a['confidence']); $a['status'] = 'pending'; }   // derived_from fica a cargo do servidor
        else $a['status'] = 'rejected';
        $anns[] = $a;
    }
    ai_an_api($pdo, 'an_put', 'POST', $uid, $isAdmin, $names, ['dataset_id' => $did, 'document' => ['format' => AI_AN_FORMAT, 'schema_version' => '1.0',
              'image' => ['sha256' => $sha, 'width' => (int)$dim['width'], 'height' => (int)$dim['height']], 'annotations' => $anns]], [], $store, ['retract_proposals' => true]);
    return ['mode' => 'annotate', 'n' => count($rows)];
}

// ───────────────────────── indicadores ─────────────────────────
function ai_wf_metrics(PDO $pdo, int $did, ?int $vid, callable $uname): array {
    $q = function (string $sql, array $a = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($a); return $st->fetchAll(PDO::FETCH_ASSOC); };
    foreach ($q("SELECT id FROM aiimg_wf_tasks WHERE dataset_id=? AND status='open'", [$did]) as $t) ai_wf_refresh($pdo, (int)$t['id']);
    $images = $vid ? (int)($q("SELECT COUNT(DISTINCT i.sha256) AS n FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?", [$vid])[0]['n'] ?? 0) : null;
    $tasks = array_column($q("SELECT status, COUNT(*) AS n FROM aiimg_wf_tasks WHERE dataset_id=? GROUP BY status", [$did]), 'n', 'status');
    $overdue = (int)($q("SELECT COUNT(*) AS n FROM aiimg_wf_tasks t WHERE t.dataset_id=? AND t.status='open' AND t.due_date IS NOT NULL AND t.due_date<? AND EXISTS
                         (SELECT 1 FROM aiimg_wf_items w WHERE w.task_id=t.id AND w.state<>'approved')", [$did, date('Y-m-d')])[0]['n'] ?? 0);
    $states = array_fill_keys(array_keys(AI_WF_STATES), 0);
    foreach ($q("SELECT w.state, COUNT(*) AS n FROM aiimg_wf_items w JOIN aiimg_wf_tasks t ON t.id=w.task_id WHERE w.dataset_id=? AND t.status='open' GROUP BY w.state", [$did]) as $r) $states[$r['state']] = (int)$r['n'];
    $tasked = array_sum($states);
    $unassigned = (int)($q("SELECT COUNT(*) AS n FROM aiimg_wf_items w JOIN aiimg_wf_tasks t ON t.id=w.task_id WHERE w.dataset_id=? AND t.status='open' AND w.assignee_id IS NULL AND w.state<>'approved'", [$did])[0]['n'] ?? 0);
    // anotações (actuais) por categoria
    $cat = array_fill_keys(array_keys(AI_AN_CATEGORIES), 0);
    foreach ($q("SELECT category, COUNT(*) AS n FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 GROUP BY category", [$did]) as $r) $cat[$r['category']] = (int)$r['n'];
    // propostas automáticas: aceites (validadas ou adoptadas/corrigidas), rejeitadas e por decidir
    $auto = ['pending' => 0, 'accepted' => 0, 'corrected' => 0, 'rejected' => 0];
    foreach ($q("SELECT status, category, COUNT(*) AS n FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND (origin<>'human' OR category='corrected') GROUP BY status, category", [$did]) as $r) {
        $n = (int)$r['n'];
        if ($r['category'] === 'corrected') $auto['corrected'] += $n;
        elseif ($r['status'] === 'pending') $auto['pending'] += $n;
        elseif ($r['status'] === 'validated') $auto['accepted'] += $n;
        else $auto['rejected'] += $n;
    }
    $decided = $auto['accepted'] + $auto['corrected'] + $auto['rejected'];
    // revisão: das anotações humanas/validadas, quantas já foram validadas
    $val = $cat['validated']; $pend = (int)($q("SELECT COUNT(*) AS n FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND status='pending'", [$did])[0]['n'] ?? 0);
    // eventos: aprovação à primeira, devoluções, tempo de revisão, por pessoa
    $ev = $q("SELECT task_id, sha256, user_id, to_state, created_at FROM aiimg_wf_events WHERE dataset_id=? AND kind='state' AND to_state IN ('review','approved','rejected') ORDER BY id LIMIT 50000", [$did]);
    $asg = [];
    foreach ($q("SELECT task_id, sha256, assignee_id FROM aiimg_wf_items WHERE dataset_id=?", [$did]) as $r) $asg[$r['task_id'] . ':' . $r['sha256']] = $r['assignee_id'] !== null ? (int)$r['assignee_id'] : null;
    $first = []; $subAt = []; $turn = []; $users = [];
    $U = function (int $u) use (&$users, $uname): int { if (!isset($users[$u])) $users[$u] = ['id' => $u, 'name' => $uname($u), 'assigned' => 0, 'approved' => 0, 'returned' => 0, 'submitted' => 0, 'decisions' => 0, 'annotations' => 0, 'validated' => 0]; return $u; };
    foreach ($ev as $e) {
        $k = $e['task_id'] . ':' . $e['sha256']; $a = $asg[$k] ?? null; $t = strtotime($e['created_at']);
        if ($e['to_state'] === 'review') { $subAt[$k] = $t; if ($a) $users[$U($a)]['submitted']++; continue; }
        if (!isset($first[$k])) $first[$k] = $e['to_state'];
        if (isset($subAt[$k])) { $turn[] = max(0, $t - $subAt[$k]); unset($subAt[$k]); }
        if ($e['user_id']) $users[$U((int)$e['user_id'])]['decisions']++;
        if ($a) $users[$U($a)][$e['to_state'] === 'approved' ? 'approved' : 'returned']++;
    }
    foreach ($q("SELECT assignee_id AS u, COUNT(*) AS n FROM aiimg_wf_items w WHERE dataset_id=? AND assignee_id IS NOT NULL GROUP BY assignee_id", [$did]) as $r) $users[$U((int)$r['u'])]['assigned'] = (int)$r['n'];
    foreach ($q("SELECT author_id AS u, status, COUNT(*) AS n FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND origin='human' AND author_id IS NOT NULL AND status<>'rejected' GROUP BY author_id, status", [$did]) as $r) {
        $users[$U((int)$r['u'])]['annotations'] += (int)$r['n'];
        if ($r['status'] === 'validated') $users[$U((int)$r['u'])]['validated'] += (int)$r['n'];
    }
    $pass = count(array_filter($first, fn($s) => $s === 'approved')); $fail = count($first) - $pass;
    foreach ($users as &$u) { $d = $u['approved'] + $u['returned']; $u['first_pass_pct'] = $d ? round(100 * $u['approved'] / $d, 1) : null; $u['validated_pct'] = $u['annotations'] ? round(100 * $u['validated'] / $u['annotations'], 1) : null; }
    unset($u);
    uasort($users, fn($a, $b) => $b['annotations'] <=> $a['annotations'] ?: $a['id'] <=> $b['id']);
    return ['images' => $images, 'tasks' => ['open' => (int)($tasks['open'] ?? 0), 'closed' => (int)($tasks['closed'] ?? 0), 'overdue' => $overdue],
            'states' => $states, 'tasked' => $tasked, 'unassigned' => $unassigned,
            'progress' => ['approved_pct' => $tasked ? round(100 * $states['approved'] / $tasked, 1) : null, 'review_pct' => $tasked ? round(100 * $states['review'] / $tasked, 1) : null,
                           'started_pct' => $tasked ? round(100 * ($tasked - $states['unlabelled']) / $tasked, 1) : null, 'tasked_pct' => $images ? round(100 * min($tasked, $images) / $images, 1) : null],
            'annotations' => ['categories' => $cat, 'pending' => $pend, 'validated' => $val, 'validated_pct' => ($pend + $val) ? round(100 * $val / ($pend + $val), 1) : null],
            'quality' => ['first_pass_pct' => ($pass + $fail) ? round(100 * $pass / ($pass + $fail), 1) : null, 'returned_images' => $fail, 'decided_images' => $pass + $fail,
                          'proposals' => $auto + ['accept_pct' => $decided ? round(100 * ($auto['accepted'] + $auto['corrected']) / $decided, 1) : null, 'correct_pct' => $decided ? round(100 * $auto['corrected'] / $decided, 1) : null],
                          'review_turnaround_s' => $turn ? (int)round(array_sum($turn) / count($turn)) : null, 'reviews' => count($turn)],
            'users' => array_values($users)];
}
// Prontidão para publicar uma versão de trabalho
function ai_wf_ready(PDO $pdo, int $did, int $vid, bool $strict = false): array {
    $q = function (string $sql, array $a = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($a); return $st->fetchAll(PDO::FETCH_ASSOC); };
    foreach ($q("SELECT id FROM aiimg_wf_tasks WHERE dataset_id=? AND status='open'", [$did]) as $t) ai_wf_refresh($pdo, (int)$t['id']);
    $mem = "SELECT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?";
    $images = (int)($q("SELECT COUNT(DISTINCT i.sha256) AS n FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?", [$vid])[0]['n'] ?? 0);
    $states = array_fill_keys(array_keys(AI_WF_STATES), 0);
    foreach ($q("SELECT w.state, COUNT(*) AS n FROM aiimg_wf_items w JOIN aiimg_wf_tasks t ON t.id=w.task_id WHERE w.dataset_id=? AND t.status='open' AND w.sha256 IN ($mem) GROUP BY w.state", [$did, $vid]) as $r) $states[$r['state']] = (int)$r['n'];
    $tasked = array_sum($states);
    $ann = ['pending_human' => 0, 'proposals' => 0, 'validated' => 0];
    foreach ($q("SELECT CASE WHEN origin='human' THEN 1 ELSE 0 END AS h, status, COUNT(*) AS n FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND status<>'rejected' AND image_sha256 IN ($mem)
                 GROUP BY CASE WHEN origin='human' THEN 1 ELSE 0 END, status", [$did, $vid]) as $r) {
        if ($r['status'] === 'validated') $ann['validated'] += (int)$r['n'];
        elseif ((int)$r['h']) $ann['pending_human'] += (int)$r['n'];
        else $ann['proposals'] += (int)$r['n'];
    }
    $unlab = (int)($q("SELECT COUNT(DISTINCT i.sha256) AS n FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?
                       AND i.sha256 NOT IN (SELECT image_sha256 FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND status<>'rejected')
                       AND i.sha256 NOT IN (SELECT image_sha256 FROM aiimg_an_coverage WHERE dataset_id=? AND is_current=1 AND status IN ('complete','empty'))", [$vid, $did, $did])[0]['n'] ?? 0);
    $blockers = []; $warnings = [];
    $open = $tasked - $states['approved'];
    if ($open > 0) $blockers[] = ['code' => 'not_approved', 'n' => $open, 'msg' => "$open imagem(ns) em tarefas abertas ainda não aprovadas (" . implode(', ', array_map(fn($k) => "{$states[$k]} " . AI_WF_STATES[$k], array_values(array_filter(array_keys($states), fn($k) => $k !== 'approved' && $states[$k] > 0)))) . ')'];
    if ($ann['proposals'] > 0) $blockers[] = ['code' => 'proposals', 'n' => $ann['proposals'], 'msg' => "{$ann['proposals']} proposta(s) automática(s) por decidir"];
    $outside = $images - min($images, $tasked);
    if ($ann['pending_human'] > 0) { $x = ['code' => 'unvalidated', 'n' => $ann['pending_human'], 'msg' => "{$ann['pending_human']} anotação(ões) humana(s) por validar"]; if ($strict) $blockers[] = $x; else $warnings[] = $x; }
    if ($unlab > 0) { $x = ['code' => 'unlabelled', 'n' => $unlab, 'msg' => "$unlab imagem(ns) sem anotações nem verificação"]; if ($strict) $blockers[] = $x; else $warnings[] = $x; }
    if ($outside > 0 && $tasked > 0) $warnings[] = ['code' => 'outside', 'n' => $outside, 'msg' => "$outside imagem(ns) da versão não estão em nenhuma tarefa de revisão"];
    if (!$tasked) $warnings[] = ['code' => 'no_tasks', 'n' => 0, 'msg' => 'Nenhuma imagem desta versão está numa tarefa de anotação/revisão'];
    return ['ready' => !$blockers, 'blockers' => $blockers, 'warnings' => $warnings, 'images' => $images, 'tasked' => $tasked, 'states' => $states, 'annotations' => $ann, 'unlabelled' => $unlab, 'strict' => $strict];
}
// Resumo da revisão que fica no manifesto da versão publicada (ds_publish chama-o se existir): só para datasets com tarefas
function ai_wf_publish_header(PDO $pdo, array $c, array $in, callable $uname): ?array {
    $did = (int)$c['id'];
    if (!ai_pj_row($pdo, "SELECT 1 AS x FROM aiimg_wf_tasks WHERE dataset_id=? LIMIT 1", [$did])) return null;
    $r = ai_wf_ready($pdo, $did, (int)$c['v']['id'], false);
    $st = $pdo->prepare("SELECT DISTINCT user_id FROM aiimg_wf_events WHERE dataset_id=? AND kind='state' AND to_state='approved' AND user_id IS NOT NULL ORDER BY user_id LIMIT 50");
    $st->execute([$did]);
    $names = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) $names[] = $uname((int)$u);
    return ['workflow' => 1, 'images' => $r['images'], 'tasked' => $r['tasked'], 'states' => $r['states'], 'annotations' => $r['annotations'], 'unlabelled' => $r['unlabelled'],
            'reviewers' => $names, 'complete' => $r['ready'], 'checked_at' => ai_pj_now()];
}

// ───────────────────────── API ─────────────────────────
function ai_wf_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps = []): array {
    if (!in_array($action, AI_WF_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = in_array($action, AI_WF_GET, true) ? $get : $in;
    $uname = fn(int $u) => $names[$u] ?? ($u ? "user$u" : '');
    $store = $deps['store'] ?? [];
    // imagem de uma versão (não agregada) com a capacidade pedida
    $image = function (?string $need) use ($pdo, $P, $uid, $isAdmin): array {
        [$S, $it] = ai_as_scope($pdo, $P, $uid, $isAdmin, $need);
        return [$S, $it];
    };
    switch ($action) {
    case 'wf_assignees': {   // ?version_id → quem pode ser escolhido (membros do projecto com anotar/rever)
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        $pid = (int)$S['project_id'];
        $pj = ai_pj_row($pdo, "SELECT owner_id, public_role FROM aiimg_projects WHERE id=?", [$pid]);
        $ids = array_merge([(int)$pj['owner_id']], ai_pj_is_public($pj) ? array_keys($names) : []);   // público: qualquer utilizador do PK
        $st = $pdo->prepare("SELECT user_id FROM aiimg_project_members WHERE project_id=?");
        $st->execute([$pid]);
        $ids = array_values(array_unique(array_merge($ids, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)))));
        $out = [];
        foreach ($ids as $u) {
            $c = ai_pj_ctx_or_null($pdo, $pid, $u, false);
            if ($c && (ai_pj_can($c, 'annotate') || ai_pj_can($c, 'review'))) $out[] = ['id' => $u, 'name' => $uname($u), 'annotate' => ai_pj_can($c, 'annotate'), 'review' => ai_pj_can($c, 'review'), 'role' => $c['role']];
        }
        usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return ['users' => $out, 'me' => $uid];
    }

    case 'wf_tasks': {   // ?dataset_id|version_id&status → tarefas do dataset (com as minhas contagens)
        $did = (int)($P['dataset_id'] ?? 0);
        if (!$did && !empty($P['version_id'])) $did = (int)(ai_pj_row($pdo, "SELECT dataset_id FROM aiimg_ds_versions WHERE id=?", [(int)$P['version_id']])['dataset_id'] ?? 0);
        $c = ai_ds_ctx($pdo, $did, $uid, $isAdmin);
        $w = 'dataset_id=?'; $a = [$did];
        $status = $P['status'] ?? 'open';
        if (in_array($status, ['open', 'closed'], true)) { $w .= ' AND status=?'; $a[] = $status; }
        $st = $pdo->prepare("SELECT * FROM aiimg_wf_tasks WHERE $w ORDER BY status DESC, priority DESC, id DESC LIMIT 300");
        $st->execute($a);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        foreach ($rows as $r) if ($r['status'] === 'open') ai_wf_refresh($pdo, (int)$r['id']);
        $counts = ai_wf_counts($pdo, $ids);
        $mine = [];
        if ($ids) {
            $st = $pdo->prepare("SELECT task_id, state, COUNT(*) AS n FROM aiimg_wf_items WHERE assignee_id=? AND task_id IN (" . ai_wf_in($ids) . ") GROUP BY task_id, state");
            $st->execute(array_merge([$uid], $ids));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mine[(int)$r['task_id']]['assigned'][$r['state']] = (int)$r['n'];
            if ($c['home'] && ai_pj_can($c['home'], 'review')) {
                $st = $pdo->prepare("SELECT task_id, COUNT(*) AS n FROM aiimg_wf_items WHERE state='review' AND (reviewer_id=? OR reviewer_id IS NULL) AND task_id IN (" . ai_wf_in($ids) . ") GROUP BY task_id");
                $st->execute(array_merge([$uid], $ids));
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $mine[(int)$r['task_id']]['to_review'] = (int)$r['n'];
            }
        }
        return ['tasks' => array_map(fn($r) => ai_wf_task_public($r, $counts[(int)$r['id']], $uname, $mine[(int)$r['id']] ?? []), $rows),
                'dataset' => ['id' => $did, 'name' => $c['d']['name']], 'states' => AI_WF_STATES, 'priorities' => AI_WF_PRIORITIES,
                'caps' => $c['home'] ? array_values(array_intersect(['annotate', 'review', 'publish'], $c['caps'])) : []];
    }

    case 'wf_task_get': {   // ?task_id&state&assignee(me|none|id)&page → tarefa, indicadores e uma página de imagens (por prioridade)
        [$t, $S] = ai_wf_task_ctx($pdo, (int)($P['task_id'] ?? 0), $uid, $isAdmin);
        if ($t['status'] === 'open') ai_wf_refresh($pdo, (int)$t['id']);
        $tid = (int)$t['id'];
        $counts = ai_wf_counts($pdo, [$tid])[$tid];
        $w = ['w.task_id=?']; $a = [$tid];
        if ($states = ai_ex_list(isset($P['state']) && $P['state'] !== '' ? explode(',', (string)$P['state']) : null, array_keys(AI_WF_STATES))) { $w[] = 'w.state IN (' . ai_wf_in($states) . ')'; $a = array_merge($a, $states); }
        if (isset($P['assignee']) && $P['assignee'] !== '') {
            if ($P['assignee'] === 'none') $w[] = 'w.assignee_id IS NULL';
            else { $w[] = 'w.assignee_id=?'; $a[] = $P['assignee'] === 'me' ? $uid : (int)$P['assignee']; }
        }
        $page = max(0, min(100000, (int)($P['page'] ?? 0))); $lim = 60;
        $st = $pdo->prepare("SELECT w.* FROM aiimg_wf_items w WHERE " . implode(' AND ', $w) . " ORDER BY COALESCE(w.priority, ?) DESC, w.pos, w.sha256 LIMIT " . ($lim + 1) . " OFFSET " . ($page * $lim));
        $st->execute(array_merge($a, [(int)$t['priority']]));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows) > $lim; $rows = array_slice($rows, 0, $lim);
        $shas = array_column($rows, 'sha256');
        $imgs = [];
        if ($shas) {
            [$fw, $fa] = ai_ex_from($pdo, $S, ['shas' => $shas], $uid, $isAdmin);
            $st = $pdo->prepare("SELECT i.id, i.sha256, i.size, i.name, i.collection_id, m.split FROM $fw ORDER BY i.id");
            $st->execute($fa);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $imgs[$r['sha256']] ??= $r;
        }
        $pub = $imgs ? ai_md_items_public($pdo, $S, array_values($imgs), $deps, ['thumb']) : [];
        $pubBy = array_column($pub, null, 'sha256');
        $facts = ai_wf_facts($pdo, (int)$t['dataset_id'], $shas);
        $cm = [];
        foreach (array_chunk($shas, 400) as $ch) {
            $st = $pdo->prepare("SELECT sha256, COUNT(*) AS n, SUM(CASE WHEN resolved=0 THEN 1 ELSE 0 END) AS o FROM aiimg_wf_comments WHERE dataset_id=? AND sha256 IN (" . ai_wf_in($ch) . ") GROUP BY sha256");
            $st->execute(array_merge([(int)$t['dataset_id']], $ch));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $cm[$r['sha256']] = [(int)$r['n'], (int)$r['o']];
        }
        $items = array_map(fn($r) => ['sha256' => $r['sha256'], 'name' => $imgs[$r['sha256']]['name'] ?? $r['sha256'], 'state' => $r['state'], 'priority' => (int)($r['priority'] ?? $t['priority']),
                                      'assignee' => $r['assignee_id'] !== null ? ['id' => (int)$r['assignee_id'], 'name' => $uname((int)$r['assignee_id'])] : null,
                                      'reviewer' => $r['reviewer_id'] !== null ? ['id' => (int)$r['reviewer_id'], 'name' => $uname((int)$r['reviewer_id'])] : null,
                                      'updated_at' => $r['updated_at'], 'facts' => $facts[$r['sha256']], 'comments' => $cm[$r['sha256']] ?? [0, 0],
                                      'v' => $pubBy[$r['sha256']]['v'] ?? null], $rows);
        $by = [];
        $st = $pdo->prepare("SELECT assignee_id AS u, state, COUNT(*) AS n FROM aiimg_wf_items WHERE task_id=? GROUP BY assignee_id, state");
        $st->execute([$tid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $k = $r['u'] === null ? 0 : (int)$r['u']; $by[$k]['id'] = $k; $by[$k]['name'] = $k ? $uname($k) : 'sem atribuição'; $by[$k]['counts'][$r['state']] = (int)$r['n']; }
        return ['task' => ai_wf_task_public($t, $counts, $uname), 'items' => $items, 'more' => $more, 'page' => $page, 'by_user' => array_values($by),
                'scope' => ['version_id' => $S['id'], 'dataset_id' => $S['dataset_id'], 'name' => $S['name'], 'caps' => array_values(array_intersect(['annotate', 'review', 'publish'], $S['caps']))],
                'me' => ['id' => $uid, 'name' => $uname($uid)]];
    }

    case 'wf_task_create': {   // {version_id, name, shas | all+filter, assignees[], reviewer_id?, priority?, due_date?, description?, four_eyes?}
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        if ($S['kind'] !== 'version' || ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'As tarefas são de versões de dataset (os agregados anotam-se nas versões de origem)');
        ai_md_need($pdo, $S, 'review', $uid, 'wf_task_create');
        $name = ai_pj_text($P['name'] ?? '', 120);
        if ($name === '') ai_pj_fail(422, 'name: dá um nome à tarefa');
        $rows = ai_ex_pick($pdo, $S, $P, $uid, $isAdmin, AI_EX_IDS_MAX);
        if (!$rows) ai_pj_fail(422, 'Nenhuma imagem seleccionada');
        $did = (int)$S['dataset_id']; $pid = (int)$S['project_id'];
        $asg = [];
        foreach ((array)($P['assignees'] ?? []) as $u) { $u = (int)$u; if ($u && !in_array($u, $asg, true)) $asg[] = $u; }
        foreach ($asg as $u) if (!ai_wf_user_cap($pdo, $pid, $u, 'annotate')) ai_pj_fail(422, 'O utilizador ' . $uname($u) . ' não pode anotar neste projecto');
        $rev = !empty($P['reviewer_id']) ? (int)$P['reviewer_id'] : null;
        if ($rev && !ai_wf_user_cap($pdo, $pid, $rev, 'review')) ai_pj_fail(422, 'O revisor ' . $uname($rev) . ' não pode rever neste projecto');
        // uma imagem só está numa tarefa aberta de cada dataset
        $busy = [];
        foreach (array_chunk(array_column($rows, 'sha256'), 400) as $ch) {
            $st = $pdo->prepare("SELECT DISTINCT w.sha256 FROM aiimg_wf_items w JOIN aiimg_wf_tasks t ON t.id=w.task_id WHERE w.dataset_id=? AND t.status='open' AND w.sha256 IN (" . ai_wf_in($ch) . ")");
            $st->execute(array_merge([$did], $ch));
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $s) $busy[$s] = true;
        }
        $rows = array_values(array_filter($rows, fn($r) => !isset($busy[$r['sha256']])));
        $skipped = count($busy);
        if (!$rows) ai_pj_fail(409, 'Todas as imagens já estão noutra tarefa aberta deste dataset');
        $now = ai_pj_now();
        $desc = ai_pj_text($P['description'] ?? '', 1000, true);
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO aiimg_wf_tasks (dataset_id, version_id, name, description, priority, status, due_date, reviewer_id, four_eyes, created_by, created_at) VALUES (?,?,?,?,?,'open',?,?,?,?,?)")
                ->execute([$did, $S['id'], $name, $desc !== '' ? $desc : null, ai_wf_prio($P['priority'] ?? null), ai_wf_date($P['due_date'] ?? null), $rev, !empty($P['four_eyes']) ? 1 : 0, $uid, $now]);
            $tid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare("INSERT INTO aiimg_wf_items (task_id, dataset_id, sha256, assignee_id, state, pos, updated_by, updated_at) VALUES (?,?,?,?,'unlabelled',?,?,?)");
            foreach ($rows as $k => $r) $ins->execute([$tid, $did, $r['sha256'], $asg ? $asg[$k % count($asg)] : null, (int)$r['id'], $uid, $now]);
            ai_wf_log($pdo, $did, $tid, null, $uid, 'created', null, null, count($rows) . ' imagens');
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        ai_wf_refresh($pdo, $tid);   // imagens que já tinham anotações/propostas entram no estado certo
        ai_pj_audit($pdo, $uid, $pid, 'workflow.task_create', "task:$tid", ['name' => $name, 'images' => count($rows), 'assignees' => count($asg), 'skipped' => $skipped]);
        $t = ai_pj_row($pdo, "SELECT * FROM aiimg_wf_tasks WHERE id=?", [$tid]);
        return ['ok' => true, 'task' => ai_wf_task_public($t, ai_wf_counts($pdo, [$tid])[$tid], $uname), 'skipped' => $skipped];
    }

    case 'wf_task_update': {   // {task_id, name?, description?, priority?, due_date?, reviewer_id?, four_eyes?, status?: open|closed}
        [$t, $S] = ai_wf_task_ctx($pdo, (int)($P['task_id'] ?? 0), $uid, $isAdmin, 'review');
        $set = []; $args = [];
        if (array_key_exists('name', $P)) { $n = ai_pj_text($P['name'], 120); if ($n === '') ai_pj_fail(422, 'name'); $set[] = 'name=?'; $args[] = $n; }
        if (array_key_exists('description', $P)) { $d = ai_pj_text($P['description'], 1000, true); $set[] = 'description=?'; $args[] = $d !== '' ? $d : null; }
        if (array_key_exists('priority', $P)) { $set[] = 'priority=?'; $args[] = ai_wf_prio($P['priority']); }
        if (array_key_exists('due_date', $P)) { $set[] = 'due_date=?'; $args[] = ai_wf_date($P['due_date']); }
        if (array_key_exists('four_eyes', $P)) { $set[] = 'four_eyes=?'; $args[] = !empty($P['four_eyes']) ? 1 : 0; }
        if (array_key_exists('reviewer_id', $P)) {
            $r = !empty($P['reviewer_id']) ? (int)$P['reviewer_id'] : null;
            if ($r && !ai_wf_user_cap($pdo, (int)$S['project_id'], $r, 'review')) ai_pj_fail(422, 'O revisor ' . $uname($r) . ' não pode rever neste projecto');
            $set[] = 'reviewer_id=?'; $args[] = $r;
        }
        if (isset($P['status'])) {
            if (!in_array($P['status'], ['open', 'closed'], true)) ai_pj_fail(422, 'status: open ou closed');
            if ($P['status'] === 'open' && $t['status'] === 'closed') {
                $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_wf_items w WHERE w.task_id=? AND w.sha256 IN (SELECT w2.sha256 FROM aiimg_wf_items w2 JOIN aiimg_wf_tasks t2 ON t2.id=w2.task_id WHERE w2.dataset_id=? AND t2.status='open')");
                $st->execute([(int)$t['id'], (int)$t['dataset_id']]);
                if ((int)$st->fetchColumn() > 0) ai_pj_fail(409, 'Há imagens desta tarefa que entretanto entraram noutra tarefa aberta');
            }
            $set[] = 'status=?'; $args[] = $P['status'];
            $set[] = 'closed_at=?'; $args[] = $P['status'] === 'closed' ? ai_pj_now() : null;
            $set[] = 'closed_by=?'; $args[] = $P['status'] === 'closed' ? $uid : null;
        }
        if (!$set) ai_pj_fail(422, 'Nada para alterar');
        $pdo->prepare("UPDATE aiimg_wf_tasks SET " . implode(', ', $set) . " WHERE id=?")->execute(array_merge($args, [(int)$t['id']]));
        if (isset($P['status']) && $P['status'] !== $t['status']) ai_wf_log($pdo, (int)$t['dataset_id'], (int)$t['id'], null, $uid, $P['status'] === 'closed' ? 'closed' : 'reopened');
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'workflow.task_update', "task:{$t['id']}", array_intersect_key($P, array_flip(['name', 'priority', 'due_date', 'reviewer_id', 'four_eyes', 'status'])));
        $t = ai_pj_row($pdo, "SELECT * FROM aiimg_wf_tasks WHERE id=?", [(int)$t['id']]);
        return ['ok' => true, 'task' => ai_wf_task_public($t, ai_wf_counts($pdo, [(int)$t['id']])[(int)$t['id']], $uname)];
    }

    case 'wf_assign': {   // {task_id, shas | all+filter{state[],assignee}, assignee_id | assignees[] (distribui) | unassign, reviewer_id?, priority?}
        [$t, $S] = ai_wf_task_ctx($pdo, (int)($P['task_id'] ?? 0), $uid, $isAdmin, 'review');
        if ($t['status'] !== 'open') ai_pj_fail(409, 'A tarefa está fechada');
        $rows = ai_wf_pick($pdo, $t, $P, $uid);
        if (!$rows) ai_pj_fail(422, 'Nenhuma imagem seleccionada');
        $pid = (int)$S['project_id'];
        $asg = null;
        if (!empty($P['assignees'])) $asg = array_values(array_unique(array_map('intval', (array)$P['assignees'])));
        elseif (!empty($P['assignee_id'])) $asg = [(int)$P['assignee_id']];
        elseif (!empty($P['unassign'])) $asg = [];
        if ($asg) foreach ($asg as $u) if (!ai_wf_user_cap($pdo, $pid, $u, 'annotate')) ai_pj_fail(422, 'O utilizador ' . $uname($u) . ' não pode anotar neste projecto');
        $rev = array_key_exists('reviewer_id', $P) ? (!empty($P['reviewer_id']) ? (int)$P['reviewer_id'] : null) : false;
        if ($rev && !ai_wf_user_cap($pdo, $pid, $rev, 'review')) ai_pj_fail(422, 'O revisor ' . $uname($rev) . ' não pode rever neste projecto');
        $prio = array_key_exists('priority', $P) ? ($P['priority'] === null ? null : ai_wf_prio($P['priority'])) : false;
        $now = ai_pj_now();
        $pdo->beginTransaction();
        try {
            foreach ($rows as $k => $r) {
                $set = ['updated_by=?', 'updated_at=?']; $args = [$uid, $now];
                if ($asg !== null) { $to = $asg ? $asg[$k % count($asg)] : null; $set[] = 'assignee_id=?'; $args[] = $to; if ($to !== ($r['assignee_id'] !== null ? (int)$r['assignee_id'] : null)) ai_wf_log($pdo, (int)$t['dataset_id'], (int)$t['id'], $r['sha256'], $uid, 'assign', null, null, $to ? $uname($to) : 'sem atribuição'); }
                if ($rev !== false) { $set[] = 'reviewer_id=?'; $args[] = $rev; }
                if ($prio !== false) { $set[] = 'priority=?'; $args[] = $prio; }
                $pdo->prepare("UPDATE aiimg_wf_items SET " . implode(', ', $set) . " WHERE task_id=? AND sha256=?")->execute(array_merge($args, [(int)$t['id'], $r['sha256']]));
            }
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        ai_pj_audit($pdo, $uid, $pid, 'workflow.assign', "task:{$t['id']}", ['images' => count($rows), 'assignees' => $asg === null ? null : array_map($uname, $asg), 'reviewer' => $rev === false ? null : ($rev ? $uname($rev) : '-'), 'priority' => $prio === false ? null : $prio]);
        return ['ok' => true, 'images' => count($rows), 'counts' => ai_wf_counts($pdo, [(int)$t['id']])[(int)$t['id']]];
    }

    case 'wf_submit': {   // {task_id, shas | all+filter, note?} — o anotador entrega as imagens para revisão
        [$t, $S] = ai_wf_task_ctx($pdo, (int)($P['task_id'] ?? 0), $uid, $isAdmin, 'annotate');
        if ($t['status'] !== 'open') ai_pj_fail(409, 'A tarefa está fechada');
        $rows = ai_wf_pick($pdo, $t, $P, $uid);
        if (!$rows) ai_pj_fail(422, 'Nenhuma imagem seleccionada');
        if (count($rows) > AI_WF_BATCH) ai_pj_fail(422, 'Até ' . AI_WF_BATCH . ' imagens de cada vez');
        $canReview = in_array('review', $S['caps'], true);
        $note = ai_pj_text($P['note'] ?? '', 1000, true);
        $facts = ai_wf_facts($pdo, (int)$t['dataset_id'], array_column($rows, 'sha256'));
        $ok = []; $blocked = [];
        foreach ($rows as $r) {
            $why = null;
            if (!$canReview && (int)$r['assignee_id'] !== $uid) $why = 'não está atribuída a ti';
            else {
                $cur = ai_wf_auto($r['state'], $facts[$r['sha256']]);
                if ($cur !== $r['state'] && ai_wf_set_state($pdo, $r, $cur, 0, 'auto')) $r['state'] = $cur;
                $why = ai_wf_submit_block($r['state'], $facts[$r['sha256']]);
            }
            if ($why === null && ai_wf_set_state($pdo, $r, 'review', $uid, 'state', $note)) { $ok[] = $r['sha256']; if ($r['assignee_id'] === null) $pdo->prepare("UPDATE aiimg_wf_items SET assignee_id=? WHERE task_id=? AND sha256=?")->execute([$uid, (int)$t['id'], $r['sha256']]); }
            else $blocked[] = ['sha256' => $r['sha256'], 'reason' => $why ?? 'mudou entretanto'];
        }
        if ($note !== '' && $ok) foreach ($ok as $s) ai_wf_add_comment($pdo, (int)$t['dataset_id'], $s, null, (int)$t['id'], $uid, $note);
        return ['ok' => true, 'submitted' => count($ok), 'blocked' => $blocked, 'counts' => ai_wf_counts($pdo, [(int)$t['id']])[(int)$t['id']]];
    }

    case 'wf_decide': {   // {task_id, shas | all+filter, decision: approve|reject|reopen, note?, reject_proposals?}
        [$t, $S] = ai_wf_task_ctx($pdo, (int)($P['task_id'] ?? 0), $uid, $isAdmin, 'review');
        if ($t['status'] !== 'open') ai_pj_fail(409, 'A tarefa está fechada');
        $dec = (string)($P['decision'] ?? '');
        if (!in_array($dec, ['approve', 'reject', 'reopen'], true)) ai_pj_fail(422, 'decision: approve, reject ou reopen');
        $note = ai_pj_text($P['note'] ?? '', 1000, true);
        if ($dec === 'reject' && $note === '') ai_pj_fail(422, 'note: diz ao anotador o que corrigir');
        $rows = ai_wf_pick($pdo, $t, $P, $uid);
        if (!$rows) ai_pj_fail(422, 'Nenhuma imagem seleccionada');
        if (count($rows) > AI_WF_BATCH) ai_pj_fail(422, 'Até ' . AI_WF_BATCH . ' imagens de cada vez');
        $did = (int)$t['dataset_id'];
        $facts = ai_wf_facts($pdo, $did, array_column($rows, 'sha256'));
        $rejProp = !empty($P['reject_proposals']);
        $ok = []; $blocked = [];
        foreach ($rows as $r) {
            $s = $r['sha256']; $f = $facts[$s]; $why = null;
            if ($dec === 'reopen') { if (!in_array($r['state'], ['approved', 'rejected'], true)) $why = 'só se reabrem imagens aprovadas ou devolvidas'; }
            elseif ($r['state'] !== 'review') $why = 'não está em revisão';
            elseif ($t['four_eyes'] && $r['assignee_id'] !== null && (int)$r['assignee_id'] === $uid) $why = 'tarefa com dupla verificação: não podes decidir sobre as tuas imagens';
            elseif ($dec === 'approve' && $f['proposals'] > 0 && !$rejProp) $why = $f['proposals'] . ' proposta(s) automática(s) por decidir';
            if ($why !== null) { $blocked[] = ['sha256' => $s, 'reason' => $why]; continue; }
            try {
                if ($dec === 'approve') {
                    if ($f['proposals'] > 0) ai_wf_decide_proposals($pdo, $S, $s, array_merge(...array_values(ai_wf_proposal_rows($pdo, $did, [$s]))), 'reject', $uid, $isAdmin, $names, $deps, 'rejeitada ao aprovar a imagem');
                    $st = $pdo->prepare("SELECT uid, revision FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND image_sha256=? AND status='pending'");
                    $st->execute([$did, $s]);
                    $items = array_map(fn($x) => ['id' => $x['uid'], 'revision' => (int)$x['revision'], 'decision' => 'validate'], $st->fetchAll(PDO::FETCH_ASSOC));
                    if ($items) ai_an_api($pdo, 'an_review', 'POST', $uid, $isAdmin, $names, ['dataset_id' => $did, 'items' => $items], [], $store);
                }
                $to = ['approve' => 'approved', 'reject' => 'rejected', 'reopen' => 'in_progress'][$dec];
                if (!ai_wf_set_state($pdo, $r, $to, $uid, 'state', $note)) throw new AiPjError('mudou entretanto', 409);
                if ($dec === 'reject') ai_wf_add_comment($pdo, $did, $s, null, (int)$t['id'], $uid, '↩ Devolvida: ' . $note);
                elseif ($note !== '') ai_wf_add_comment($pdo, $did, $s, null, (int)$t['id'], $uid, ($dec === 'approve' ? '✔ Aprovada: ' : '↻ Reaberta: ') . $note);
                $ok[] = $s;
            } catch (AiPjError $e) { $blocked[] = ['sha256' => $s, 'reason' => $e->getMessage()]; }
        }
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'workflow.' . $dec, "task:{$t['id']}", ['images' => count($ok), 'blocked' => count($blocked)]);
        if ($dec === 'reopen') foreach ($ok as $s) ai_wf_touch($pdo, $did, $s, 0);
        return ['ok' => true, 'decided' => count($ok), 'blocked' => $blocked, 'counts' => ai_wf_counts($pdo, [(int)$t['id']])[(int)$t['id']]];
    }

    case 'wf_image': {   // ?version_id&sha256 → estado, quem, factos e comentários (Annotation Studio / Data Explorer)
        [$S, $it] = $image(null);
        return ['workflow' => ai_wf_image_info($pdo, $S, $it['sha256'], $uid, $uname)];
    }

    case 'wf_comments': {   // ?version_id&sha256[&annotation_id]
        [$S, $it] = $image(null);
        $w = 'dataset_id=? AND sha256=?'; $a = [(int)$S['dataset_id'], $it['sha256']];
        if (!empty($P['annotation_id'])) { $w .= ' AND annotation_uid=?'; $a[] = (string)$P['annotation_id']; }
        $st = $pdo->prepare("SELECT * FROM aiimg_wf_comments WHERE $w ORDER BY id LIMIT 500");
        $st->execute($a);
        return ['comments' => array_map(fn($r) => ai_wf_comment_public($r, $uname), $st->fetchAll(PDO::FETCH_ASSOC)), 'can_comment' => in_array('annotate', $S['caps'], true)];
    }
    case 'wf_comment': {   // {version_id, sha256, body, annotation_id?}
        [$S, $it] = $image('annotate');
        $body = ai_pj_text($P['body'] ?? '', 2000, true);
        if ($body === '') ai_pj_fail(422, 'body: escreve o comentário');
        $ann = isset($P['annotation_id']) && $P['annotation_id'] !== '' ? (string)$P['annotation_id'] : null;
        if ($ann !== null && !ai_pj_row($pdo, "SELECT 1 AS x FROM aiimg_annotations WHERE dataset_id=? AND uid=? AND image_sha256=? LIMIT 1", [(int)$S['dataset_id'], $ann, $it['sha256']])) ai_pj_fail(404, 'Anotação não encontrada nesta imagem');
        $f = ai_wf_item_for($pdo, (int)$S['dataset_id'], $it['sha256']);
        $id = ai_wf_add_comment($pdo, (int)$S['dataset_id'], $it['sha256'], $ann, $f ? (int)$f['task_id'] : null, $uid, $body);
        return ['ok' => true, 'comment' => ai_wf_comment_public(ai_pj_row($pdo, "SELECT * FROM aiimg_wf_comments WHERE id=?", [$id]), $uname)];
    }
    case 'wf_comment_resolve': {   // {id, resolved} — o autor do comentário ou quem pode rever
        $c = ai_pj_row($pdo, "SELECT * FROM aiimg_wf_comments WHERE id=?", [(int)($P['id'] ?? 0)]);
        if (!$c) ai_pj_fail(404, 'Comentário não encontrado');
        $dc = ai_ds_ctx($pdo, (int)$c['dataset_id'], $uid, $isAdmin);
        if (!$dc['home'] || !(ai_pj_can($dc['home'], 'review') || (int)$c['user_id'] === $uid && ai_pj_can($dc['home'], 'annotate'))) ai_pj_fail(403, 'Só o autor ou quem pode rever resolve um comentário');
        $res = !empty($P['resolved']) ? 1 : 0;
        $pdo->prepare("UPDATE aiimg_wf_comments SET resolved=?, resolved_by=?, resolved_at=? WHERE id=?")->execute([$res, $res ? $uid : null, $res ? ai_pj_now() : null, (int)$c['id']]);
        return ['ok' => true, 'comment' => ai_wf_comment_public(ai_pj_row($pdo, "SELECT * FROM aiimg_wf_comments WHERE id=?", [(int)$c['id']]), $uname)];
    }

    case 'wf_provenance': {   // ?version_id&sha256[&annotation_id] → criou / corrigiu / validou, por anotação
        [$S, $it] = $image(null);
        $w = 'dataset_id=? AND image_sha256=?'; $a = [(int)$S['dataset_id'], $it['sha256']];
        if (!empty($P['annotation_id'])) { $w .= ' AND uid=?'; $a[] = (string)$P['annotation_id']; }
        $st = $pdo->prepare("SELECT uid, revision, is_current, type, class_id, origin, status, created_by, created_at, data_json FROM aiimg_annotations WHERE $w ORDER BY uid, revision LIMIT 5000");
        $st->execute($a);
        $by = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $by[$r['uid']][] = $r + ['data' => null];
        $out = [];
        foreach ($by as $uidA => $revs) {
            $p = ai_wf_provenance($revs, fn($r) => $r['created_by'] ? $uname((int)$r['created_by']) : null);
            $cur = end($revs);
            $out[] = ['id' => $uidA, 'type' => $cur['type'], 'class_id' => $cur['class_id'] !== null ? (int)$cur['class_id'] : null, 'revision' => (int)$cur['revision']] + $p;
        }
        return ['annotations' => $out];
    }

    case 'wf_compare': {   // ?version_id&sha256[&iou] → humanas vs automáticas: pares, correcções, só humanas, só automáticas
        [$S, $it] = $image(null);
        $did = (int)$S['dataset_id'];
        $thr = isset($P['iou']) ? max(0.05, min(0.95, (float)$P['iou'])) : AI_WF_IOU;
        $cur = ai_an_current($pdo, $did, $it['sha256']);
        $pub = function (array $a, ?array $row = null) use ($uname) {
            $b = ai_wf_bbox($a);
            return ['id' => $a['id'], 'revision' => $a['revision'] ?? null, 'type' => $a['type'], 'class_id' => $a['class']['id'] ?? null, 'origin' => $a['origin'], 'status' => $a['status'] ?? 'pending',
                    'confidence' => $a['confidence'] ?? null, 'model' => $a['model']['name'] ?? null, 'author' => $a['author']['name'] ?? null,
                    'box' => $b ? array_map(fn($v) => round($v, 1), $b) : null, 'derived_from' => $a['derived_from'] ?? null];
        };
        $humans = $autos = $corr = [];
        foreach ($cur as $r) {
            $a = json_decode($r['data_json'], true);
            if ($a['origin'] === 'human' && !empty($a['derived_from'])) {
                $o = ai_pj_row($pdo, "SELECT data_json FROM aiimg_annotations WHERE dataset_id=? AND uid=? AND revision=?", [$did, $r['uid'], (int)$a['derived_from']['revision']]);
                if ($o) { $corr[] = ['a' => $a, 'orig' => json_decode($o['data_json'], true)]; continue; }
            }
            if ($a['origin'] === 'human') { if ($a['status'] !== 'rejected') $humans[] = $a; }
            else $autos[] = $a;
        }
        // rejeitadas (automáticas) ficam de fora do emparelhamento: só se mostram
        $autosLive = array_values(array_filter($autos, fn($a) => $a['status'] !== 'rejected'));
        $autosDone = array_values(array_filter($autos, fn($a) => $a['status'] === 'rejected'));
        $m = ai_wf_match($humans, $autosLive, $corr, $thr);
        $view = ai_as_view($pdo, $S, $it, $uid, $uname, $deps);
        $classes = array_column($view['dataset']['classes'], 'name', 'id');
        return ['image' => ['sha256' => $it['sha256'], 'name' => $it['name'], 'width' => $view['image']['width'], 'height' => $view['image']['height'], 'v' => $view['image']['v'], 'original' => $view['image']['original']],
                'classes' => $classes ?: (object)[], 'iou' => $thr,
                'pairs' => array_map(fn($p) => ['human' => $pub($humans[$p['human']]), 'auto' => $pub($autosLive[$p['auto']]), 'iou' => $p['iou'], 'same_class' => $p['same_class']], $m['pairs']),
                'corrected' => array_map(fn($c) => ['human' => $pub($corr[$c['index']]['a']), 'auto' => $pub($corr[$c['index']]['orig']), 'iou' => $c['iou'], 'class_changed' => $c['class_changed']], $m['corrected']),
                'only_human' => array_map(fn($i) => $pub($humans[$i]), $m['only_human']), 'only_auto' => array_map(fn($i) => $pub($autosLive[$i]), $m['only_auto']),
                'rejected_auto' => array_map($pub, $autosDone),
                'summary' => ['agree' => count(array_filter($m['pairs'], fn($p) => $p['same_class'])), 'class_conflict' => count(array_filter($m['pairs'], fn($p) => !$p['same_class'])),
                              'corrected' => count($m['corrected']), 'only_human' => count($m['only_human']), 'only_auto' => count($m['only_auto']), 'rejected_auto' => count($autosDone)],
                'caps' => array_values(array_intersect(['annotate', 'review'], $S['caps']))];
    }

    case 'wf_proposals': {   // {version_id, decision: accept|reject, items:[{sha256,id,revision}] | shas | task_id+all, filter:{min_confidence,max_confidence,class_ids[],model}, note?}
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        if ($S['kind'] !== 'version' || ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'Escolhe uma versão de dataset (os agregados decidem-se nas versões de origem)');
        ai_md_need($pdo, $S, 'annotate', $uid, 'wf_proposals');
        $dec = (string)($P['decision'] ?? '');
        if (!in_array($dec, ['accept', 'reject'], true)) ai_pj_fail(422, 'decision: accept ou reject');
        $did = (int)$S['dataset_id'];
        $note = ai_pj_text($P['note'] ?? '', 1000, true);
        $byImg = [];
        if (isset($P['items'])) {   // uma a uma: {sha256, id, revision}
            if (!is_array($P['items']) || !$P['items'] || count($P['items']) > AI_WF_PROPOSALS_MAX) ai_pj_fail(422, 'items: 1–' . AI_WF_PROPOSALS_MAX);
            foreach ($P['items'] as $k => $x) {
                $sha = is_array($x) ? (string)($x['sha256'] ?? '') : '';
                if (!ai_an_sha($sha) || !ai_an_id_ok($x['id'] ?? null) || !is_int($x['revision'] ?? null)) ai_pj_fail(422, "items[$k]: {sha256, id, revision}");
                $r = ai_pj_row($pdo, "SELECT * FROM aiimg_annotations WHERE dataset_id=? AND uid=? AND image_sha256=? AND is_current=1", [$did, $x['id'], $sha]);
                if (!$r) ai_pj_fail(404, "items[$k]: a anotação {$x['id']} não existe nesta imagem");
                if ((int)$r['revision'] !== $x['revision']) ai_pj_fail(409, "items[$k]: a anotação {$x['id']} está na revisão {$r['revision']} (alterada entretanto)");
                if ($r['status'] !== 'pending' || $r['origin'] === 'human') ai_pj_fail(409, "items[$k]: {$x['id']} não é uma proposta automática por decidir");
                $byImg[$sha][] = $r;
            }
        } else {   // em lote: imagens (shas | todas as de uma tarefa com filtro) e filtro das propostas
            if (!empty($P['task_id'])) {
                [$t] = ai_wf_task_ctx($pdo, (int)$P['task_id'], $uid, $isAdmin);
                if ((int)$t['dataset_id'] !== $did) ai_pj_fail(422, 'A tarefa é de outro dataset');
                $shas = array_column(ai_wf_pick($pdo, $t, $P, $uid), 'sha256');
            } else $shas = ai_ex_shas($P['shas'] ?? null, AI_WF_BATCH);
            if (!$shas) ai_pj_fail(422, 'Nenhuma imagem seleccionada');
            if (count($shas) > AI_WF_BATCH) ai_pj_fail(422, 'Até ' . AI_WF_BATCH . ' imagens de cada vez');
            $f = is_array($P['filter'] ?? null) ? $P['filter'] : [];
            $opt = [];
            foreach (['min_confidence', 'max_confidence'] as $k) if (isset($f[$k]) && is_numeric($f[$k])) $opt[$k] = max(0, min(1, (float)$f[$k]));
            if ($ci = array_map('intval', ai_ex_list($f['class_ids'] ?? null))) $opt['class_ids'] = $ci;
            if (!empty($f['model']) && is_string($f['model'])) $opt['model'] = mb_substr($f['model'], 0, 200);
            $byImg = ai_wf_proposal_rows($pdo, $did, $shas, $opt);
            if (array_sum(array_map('count', $byImg)) > AI_WF_PROPOSALS_MAX) ai_pj_fail(422, 'Mais de ' . AI_WF_PROPOSALS_MAX . ' propostas: restringe as imagens ou o filtro');
        }
        $n = 0; $images = 0; $failed = []; $mode = null;
        foreach ($byImg as $sha => $rows) {
            try { $r = ai_wf_decide_proposals($pdo, $S, $sha, $rows, $dec, $uid, $isAdmin, $names, $deps, $note); $n += $r['n']; $images++; $mode = $r['mode']; ai_wf_touch($pdo, $did, $sha, $uid);
                  ai_wf_log($pdo, $did, null, $sha, $uid, $dec === 'accept' ? 'prop_accept' : 'prop_reject', null, null, count($rows) . ' proposta(s)'); }
            catch (AiPjError $e) { $failed[] = ['sha256' => $sha, 'reason' => $e->getMessage()]; }
        }
        ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'workflow.proposals_' . $dec, "dataset:$did", ['proposals' => $n, 'images' => $images, 'failed' => count($failed), 'mode' => $mode]);
        return ['ok' => true, 'decided' => $n, 'images' => $images, 'failed' => $failed, 'mode' => $mode];
    }

    case 'wf_metrics': {   // ?dataset_id|version_id
        $vid = !empty($P['version_id']) ? (int)$P['version_id'] : null;
        $did = (int)($P['dataset_id'] ?? 0);
        if ($vid) { $v = ai_pj_row($pdo, "SELECT dataset_id FROM aiimg_ds_versions WHERE id=?", [$vid]); if (!$v) ai_pj_fail(404, 'Versão não encontrada'); $did = (int)$v['dataset_id']; }
        $c = ai_ds_ctx($pdo, $did, $uid, $isAdmin);
        if (!$vid) $vid = (int)(ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? ORDER BY CASE WHEN status='draft' THEN 0 ELSE 1 END, id DESC LIMIT 1", [$did])['id'] ?? 0) ?: null;
        return ['dataset' => ['id' => $did, 'name' => $c['d']['name']], 'version_id' => $vid] + ai_wf_metrics($pdo, $did, $vid, $uname);
    }

    case 'wf_publish_check': {   // ?version_id[&strict=1]
        $c = ai_ds_version_ctx($pdo, (int)($P['version_id'] ?? 0), $uid, $isAdmin);
        return ['version' => ['id' => (int)$c['v']['id'], 'status' => $c['v']['status'], 'number' => $c['v']['number']], 'can_publish' => $c['home'] && ai_pj_can($c['home'], 'publish')] + ai_wf_ready($pdo, $c['id'], (int)$c['v']['id'], !empty($P['strict']));
    }

    case 'wf_publish': {   // {version_id, notes?, override?, strict?, accept_leakage?, accept_conflicts?} → publica depois de verificar a revisão
        $c = ai_ds_version_ctx($pdo, (int)($P['version_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'publish', $uid, 'wf_publish');
        ai_ds_draft($c);
        $r = ai_wf_ready($pdo, $c['id'], (int)$c['v']['id'], !empty($P['strict']));
        $override = !empty($P['override']);
        if (!$r['ready'] && !$override) { $e = new AiPjError('A revisão não está concluída: ' . implode('; ', array_column($r['blockers'], 'msg')) . '. Aprova/decide primeiro, ou publica explicitamente sem a revisão completa.', 409); throw $e; }
        $res = ai_ds_api($pdo, 'ds_publish', 'POST', $uid, $isAdmin, $names, array_intersect_key($P, array_flip(['version_id', 'notes', 'accept_leakage', 'accept_conflicts'])), [], $store);
        $closed = 0;
        $st = $pdo->prepare("SELECT t.id FROM aiimg_wf_tasks t WHERE t.dataset_id=? AND t.status='open' AND NOT EXISTS (SELECT 1 FROM aiimg_wf_items w WHERE w.task_id=t.id AND w.state<>'approved')");
        $st->execute([$c['id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            $pdo->prepare("UPDATE aiimg_wf_tasks SET status='closed', closed_at=?, closed_by=? WHERE id=?")->execute([ai_pj_now(), $uid, (int)$tid]);
            ai_wf_log($pdo, $c['id'], (int)$tid, null, $uid, 'closed', null, null, 'publicada a versão v' . $res['number']);
            $closed++;
        }
        ai_wf_log($pdo, $c['id'], null, null, $uid, 'published', null, null, 'v' . $res['number'] . ($r['ready'] ? '' : ' (sem a revisão completa)'));
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'workflow.publish', "dataset:{$c['id']}", ['version' => $res['number'], 'ready' => $r['ready'], 'closed_tasks' => $closed, 'blockers' => array_column($r['blockers'], 'code')]);
        return $res + ['review' => $r, 'closed_tasks' => $closed];
    }
    }
    ai_pj_fail(400, 'Acção desconhecida');
    return [];
}
