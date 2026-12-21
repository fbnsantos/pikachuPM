<?php
// Agentic Labeling (PK): um agente interpreta uma instrução, constrói um plano e executa-o nos servidores emparelhados.
//
// Divisão de responsabilidades
//   • O MOTOR (pacote assinado pkagentic, tarefa do Job Manager) interpreta, planeia e decide o passo seguinte. Não tem credenciais, terminal nem
//     acesso à BD: só pede ao PK, por agent_agentic, «executa o passo s3».
//   • O PK (este ficheiro) é a autoridade: valida o plano contra o catálogo AI_AG_TOOLS, guarda-o, espera pela aprovação de uma pessoa e só executa
//     passos do plano APROVADO, com os argumentos desse plano (os que o motor enviasse seriam ignorados), as permissões actuais de quem lançou
//     (revistas em cada pedido) e os limites da execução. Os modelos correm sempre como tarefas do Job Manager (pkgrounding, pksam3, pkdino, pkvlm).
//   • Tudo o que o agente grava são propostas (origin model, status pending). Só pessoas validam; não há validação automática aqui, nem pela política do SAM 3.
//   • Conversas (AI Assistant): cada instrução de uma conversa é uma execução; a conversa guarda as mensagens e as decisões das pessoas, por projecto.
//   • Publicar, treinar e tarefas pesadas (AI_AG_HEAVY) pedem sempre a confirmação explícita de uma pessoa, mesmo com aprovação automática. Não há
//     nenhuma ferramenta que apague.
// Proveniência: cada anotação leva ext.agentic (execução, plano, passo, chamada, ferramentas) e uma linha em aiimg_ag_anns.
require_once __DIR__ . '/aiimage_projects.php';

const AI_AG_PKG = 'pkagentic';
const AI_AG_VLM_PKG = 'pkvlm';
const AI_AG_VLM_FORMAT = 'pkvlm-batch/1';
const AI_AG_ACTIONS = ['ag_options', 'ag_create', 'ag_runs', 'ag_get', 'ag_log', 'ag_plan_decide', 'ag_cancel', 'ag_resume', 'ag_provenance',
                       'ag_items', 'ag_step_stop', 'ag_step_retry', 'ag_chats', 'ag_chat_get', 'ag_chat_send', 'ag_chat_update'];
const AI_AG_GET = ['ag_options', 'ag_runs', 'ag_get', 'ag_log', 'ag_provenance', 'ag_items', 'ag_chats', 'ag_chat_get'];
const AI_AG_HEAVY = ['image_ops' => 1000, 'jobs' => 6];   // a partir daqui o plano pede confirmação explícita
const AI_AG_MAX_REV = 60;
const AI_AG_FINAL = ['done', 'partial', 'failed', 'cancelled'];
const AI_AG_OPEN_PER_USER = 5;
const AI_AG_MAX_STEPS = 12;
const AI_AG_MAX_EVENTS = 20000;
const AI_AG_CKPT_MAX = 262144;
const AI_AG_REGIONS = 32;   // regiões por imagem enviadas a um VLM para verificar
// limite => [mínimo, máximo, por omissão, descrição]
const AI_AG_LIMITS = [
    'max_iterations' => [1, 10, 3, 'planos (o inicial e os revistos)'],
    'max_calls'      => [1, 60, 20, 'chamadas de ferramentas'],
    'max_jobs'       => [1, 30, 10, 'tarefas do Job Manager'],
    'max_images'     => [1, 5000, 500, 'imagens por conjunto'],
    'max_image_ops'  => [1, 100000, 3000, 'imagens processadas por modelos (soma de todos os passos)'],
    'max_proposals'  => [1, 50000, 5000, 'propostas gravadas'],
    'max_minutes'    => [5, 2880, 360, 'minutos com o motor activo'],
];
// Catálogo fechado de ferramentas. out = tipo do resultado; job = usa o Job Manager; need = modelo da configuração necessário; cap = capacidade no projecto.
// args: t = ref (resultado de outro passo: "$s1", ou "$r1.s2" de um plano anterior) | refs | text | int | num | bool | enum | enums | classes | prompts
const AI_AG_TOOLS = [
    'dataset_info'   => ['d' => 'Número de imagens da versão e anotações por classe, origem e estado.', 'out' => 'info', 'cap' => 'view', 'args' => []],
    'dataset_query'  => ['d' => 'Escolhe imagens da versão por filtros.', 'out' => 'images', 'cap' => 'view', 'args' => [
        'q' => ['t' => 'text', 'max' => 100, 'd' => 'texto no nome'], 'split' => ['t' => 'enums', 'v' => ['train', 'val', 'test', 'none']],
        'classes' => ['t' => 'classes', 'd' => 'com anotações destas classes'], 'annotated' => ['t' => 'bool', 'd' => 'false = só imagens sem anotações'],
        'limit' => ['t' => 'int', 'min' => 1, 'max' => 5000]]],
    'dino_index'     => ['d' => 'Calcula embeddings DINOv3 da versão inteira e constrói o índice de semelhança.', 'out' => 'index', 'cap' => 'run', 'job' => 1, 'need' => 'embed', 'args' => []],
    'similar_search' => ['d' => 'Procura na versão as imagens mais parecidas com as de referência (índice DINOv3).', 'out' => 'images', 'cap' => 'view', 'job' => 1, 'need' => 'index', 'args' => [
        'images' => ['t' => 'ref', 'of' => ['images'], 'req' => 1, 'd' => 'referências (usa as primeiras 20)'], 'index' => ['t' => 'ref', 'of' => ['index']],
        'k' => ['t' => 'int', 'min' => 1, 'max' => 200], 'min_sim' => ['t' => 'num', 'min' => -1, 'max' => 1]]],
    'detect'         => ['d' => 'Grounding DINO: frases → caixas candidatas.', 'out' => 'candidates', 'cap' => 'annotate', 'job' => 1, 'need' => 'detect', 'args' => [
        'images' => ['t' => 'ref', 'of' => ['images', 'candidates'], 'req' => 1], 'prompts' => ['t' => 'prompts', 'req' => 1],
        'box_threshold' => ['t' => 'num', 'min' => 0.05, 'max' => 0.95], 'text_threshold' => ['t' => 'num', 'min' => 0.05, 'max' => 0.95]]],
    'segment'        => ['d' => 'SAM 3: máscaras candidatas a partir das caixas de outro passo (from) ou de frases (images + prompts).', 'out' => 'candidates', 'cap' => 'annotate', 'job' => 1, 'need' => 'segment', 'args' => [
        'from' => ['t' => 'ref', 'of' => ['candidates']], 'images' => ['t' => 'ref', 'of' => ['images', 'candidates']], 'prompts' => ['t' => 'prompts'],
        'threshold' => ['t' => 'num', 'min' => 0.05, 'max' => 0.95]]],
    'vlm_filter'     => ['d' => 'VLM: fica só com as imagens em que a resposta à pergunta é «sim».', 'out' => 'images', 'cap' => 'run', 'job' => 1, 'need' => 'vlm', 'args' => [
        'images' => ['t' => 'ref', 'of' => ['images', 'candidates'], 'req' => 1], 'question' => ['t' => 'text', 'max' => 500, 'req' => 1]]],
    'vlm_classify'   => ['d' => 'VLM: classes presentes em cada imagem (candidatas a classificação).', 'out' => 'candidates', 'cap' => 'annotate', 'job' => 1, 'need' => 'vlm', 'args' => [
        'images' => ['t' => 'ref', 'of' => ['images', 'candidates'], 'req' => 1], 'classes' => ['t' => 'classes', 'req' => 1]]],
    'vlm_verify'     => ['d' => 'VLM: confirma cada candidata e descarta as que não correspondem à classe.', 'out' => 'candidates', 'cap' => 'annotate', 'job' => 1, 'need' => 'vlm', 'args' => [
        'from' => ['t' => 'ref', 'of' => ['candidates'], 'req' => 1], 'question' => ['t' => 'text', 'max' => 500]]],
    'propose'        => ['d' => 'Grava candidatas como propostas por validar (nunca validadas).', 'out' => 'proposals', 'cap' => 'annotate', 'args' => [
        'from' => ['t' => 'refs', 'of' => ['candidates'], 'req' => 1], 'min_confidence' => ['t' => 'num', 'min' => 0, 'max' => 1],
        'dedupe_iou' => ['t' => 'num', 'min' => 0.3, 'max' => 1, 'd' => 'salta candidatas iguais a anotações existentes ou já rejeitadas da mesma classe e tipo']]],
    'previous_images' => ['d' => 'As imagens do último resultado desta conversa.', 'out' => 'images', 'cap' => 'view', 'args' => ['limit' => ['t' => 'int', 'min' => 1, 'max' => 5000]]],
    'cluster'        => ['d' => 'Agrupa as imagens parecidas de um índice DINOv3 (não anota nada).', 'out' => 'groups', 'cap' => 'run', 'job' => 1, 'need' => 'index', 'args' => [
        'index' => ['t' => 'ref', 'of' => ['index']], 'k' => ['t' => 'int', 'min' => 1, 'max' => 200, 'd' => 'número de grupos (vazio = automático)']]],
    'publish_dataset' => ['d' => 'Publica a versão em trabalho (fica imutável). Só se a pessoa o pedir; precisa sempre de confirmação.', 'out' => 'version', 'cap' => 'publish', 'args' => ['notes' => ['t' => 'text', 'max' => 500]]],
    'train'          => ['d' => 'Lança um treino num servidor com a versão publicada (só treino e validação). Só se a pessoa o pedir; precisa sempre de confirmação.', 'out' => 'training', 'cap' => 'run', 'job' => 1, 'need' => 'train', 'args' => [
        'epochs' => ['t' => 'int', 'min' => 1, 'max' => 10000]]],
    'request_review' => ['d' => 'Cria uma tarefa de revisão humana com as imagens indicadas.', 'out' => 'task', 'cap' => 'review', 'args' => [
        'from' => ['t' => 'ref', 'of' => ['proposals', 'candidates', 'images'], 'req' => 1], 'name' => ['t' => 'text', 'max' => 120], 'note' => ['t' => 'text', 'max' => 500]]],
];

function ai_ag_schema(PDO $pdo): void {
    $lite = ai_ds_sqlite($pdo);
    $id = $lite ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : 'id INT AUTO_INCREMENT PRIMARY KEY';
    $big = $lite ? 'TEXT' : 'MEDIUMTEXT';
    $dt = $lite ? 'TEXT' : 'DATETIME';
    $o = $lite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $k = fn(string $s) => $lite ? '' : ", $s";
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ag_runs ($id, uuid CHAR(36) NOT NULL UNIQUE, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, name VARCHAR(160) NOT NULL,
        instruction TEXT NOT NULL, config_json TEXT NOT NULL, limits_json VARCHAR(500) NOT NULL, status VARCHAR(12) NOT NULL, job_uuid CHAR(36) NULL, checkpoint_json $big NULL, node VARCHAR(24) NULL,
        active_s INT NOT NULL DEFAULT 0, seen_at $dt NULL, summary TEXT NULL, error VARCHAR(600) NULL, created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL, ended_at $dt NULL"
        . $k('INDEX idx_job (job_uuid), INDEX idx_proj (project_id, id), INDEX idx_user (created_by, status)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ag_plans ($id, run_id INT NOT NULL, rev INT NOT NULL, status VARCHAR(10) NOT NULL, planner VARCHAR(80) NOT NULL, plan_json $big NOT NULL, sha CHAR(64) NOT NULL,
        note TEXT NULL, decided_by INT NULL, decided_at $dt NULL, created_at $dt NOT NULL, UNIQUE (run_id, rev))$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ag_calls ($id, run_id INT NOT NULL, plan_rev INT NOT NULL, step VARCHAR(12) NOT NULL, tool VARCHAR(20) NOT NULL, args_json TEXT NOT NULL, status VARCHAR(10) NOT NULL,
        job_uuid CHAR(36) NULL, jobs INT NOT NULL DEFAULT 0, image_ops INT NOT NULL DEFAULT 0, data_json $big NULL, shas_json $big NULL, result_json $big NULL, error VARCHAR(600) NULL,
        created_at $dt NOT NULL, ended_at $dt NULL, UNIQUE (run_id, plan_rev, step))$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ag_events ($id, run_id INT NOT NULL, at $dt NOT NULL, level VARCHAR(5) NOT NULL, kind VARCHAR(20) NOT NULL, message VARCHAR(1000) NOT NULL, data_json TEXT NULL"
        . $k('INDEX idx_run (run_id, id)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ag_anns ($id, run_id INT NOT NULL, call_id INT NOT NULL, source_call_id INT NOT NULL, dataset_id INT NOT NULL, image_sha256 CHAR(64) NOT NULL, ann_uid VARCHAR(64) NOT NULL,
        type VARCHAR(16) NOT NULL, class_id INT NULL, model VARCHAR(80) NOT NULL, model_version VARCHAR(32) NOT NULL, confidence FLOAT NULL, created_at $dt NOT NULL,
        UNIQUE (run_id, dataset_id, image_sha256, ann_uid)" . $k('INDEX idx_ann (dataset_id, image_sha256, ann_uid)') . ")$o");
    // schema 30: conversas do AI Assistant e estimativa de recursos de cada plano (o que a pessoa viu e confirmou)
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ag_chats ($id, uuid CHAR(36) NOT NULL UNIQUE, project_id INT NOT NULL, dataset_id INT NOT NULL, version_id INT NOT NULL, title VARCHAR(160) NOT NULL, archived INT NOT NULL DEFAULT 0,
        created_by INT NOT NULL, created_at $dt NOT NULL, updated_at $dt NOT NULL" . $k('INDEX idx_proj (project_id, archived, updated_at)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ag_msgs ($id, chat_id INT NOT NULL, run_id INT NOT NULL, kind VARCHAR(8) NOT NULL, text TEXT NOT NULL, user_id INT NOT NULL, created_at $dt NOT NULL"
        . $k('INDEX idx_chat (chat_id, id), INDEX idx_run (run_id, kind)') . ")$o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ag_estimates ($id, run_id INT NOT NULL, rev INT NOT NULL, est_json TEXT NOT NULL, confirmed_json VARCHAR(200) NULL, confirmed_by INT NULL, UNIQUE (run_id, rev))$o");
}

// ───────────────────────── regras puras ─────────────────────────
function ai_ag_limits($in): array {
    $in = is_array($in) ? $in : [];
    $o = [];
    foreach (AI_AG_LIMITS as $k => [$lo, $hi, $def]) {
        $v = $in[$k] ?? $def;
        if (!is_int($v) && !(is_string($v) && ctype_digit($v))) ai_pj_fail(422, "$k: inteiro entre $lo e $hi");
        if ((int)$v < $lo || (int)$v > $hi) ai_pj_fail(422, "$k: entre $lo e $hi");
        $o[$k] = (int)$v;
    }
    return $o;
}
// Catálogo na forma que o motor e o browser recebem
function ai_ag_tools_public(array $ids): array {
    $o = [];
    foreach ($ids as $t) {
        $s = AI_AG_TOOLS[$t];
        $o[] = ['name' => $t, 'description' => $s['d'], 'out' => $s['out'], 'job' => !empty($s['job']), 'args' => (object)$s['args']];
    }
    return $o;
}
// Plano do motor → [plano limpo, erros]. $tools = ferramentas autorizadas; $prior = fn(rev, passo) → tipo do resultado de um passo já concluído, ou null.
function ai_ag_check_plan($plan, array $tools, ?array $classes, callable $prior): array {
    $errs = [];
    if (!is_array($plan) || !is_array($plan['steps'] ?? null) || !array_is_list($plan['steps']) || !$plan['steps']) return [null, ['plano sem passos']];
    if (count($plan['steps']) > AI_AG_MAX_STEPS) return [null, ['no máximo ' . AI_AG_MAX_STEPS . ' passos']];
    $outs = []; $steps = [];
    foreach ($plan['steps'] as $i => $s) {
        $id = is_array($s) ? (string)($s['id'] ?? '') : '';
        if (!preg_match('/^s\d{1,2}$/D', $id) || isset($outs[$id])) { $errs[] = "passo $i: id s1, s2, … sem repetir"; continue; }
        $tool = is_string($s['tool'] ?? null) ? $s['tool'] : '';
        $outs[$id] = AI_AG_TOOLS[$tool]['out'] ?? '?';
        if (!isset(AI_AG_TOOLS[$tool]) || !in_array($tool, $tools, true)) { $errs[] = "$id: ferramenta não autorizada nesta execução"; continue; }
        $spec = AI_AG_TOOLS[$tool]['args'];
        $in = $s['args'] ?? [];
        if (!is_array($in)) { $errs[] = "$id: args tem de ser um objecto"; continue; }
        foreach (array_diff(array_keys($in), array_keys($spec)) as $x) $errs[] = "$id: argumento desconhecido «" . mb_substr((string)$x, 0, 40) . '»';
        $ref = function ($v, array $of) use (&$outs, $id, $prior): ?string {   // null = válida
            if (!is_string($v) || !preg_match('/^\$(?:r(\d{1,2})\.)?(s\d{1,2})$/D', $v, $m)) return 'referência no formato $s1 ou $r1.s1';
            $out = $m[1] !== '' ? $prior((int)$m[1], $m[2]) : ($m[2] === $id ? null : ($outs[$m[2]] ?? null));
            if ($out === null) return "$v não é um passo anterior com resultado";
            return in_array($out, $of, true) ? null : "$v devolve $out (esperado: " . implode(' ou ', $of) . ')';
        };
        $a = [];
        foreach ($spec as $k => $p) {
            if (!array_key_exists($k, $in) || $in[$k] === null) { if (!empty($p['req'])) $errs[] = "$id: falta $k"; continue; }
            $v = $in[$k]; $bad = null;
            switch ($p['t']) {
            case 'ref': $bad = $ref($v, $p['of']); break;
            case 'refs':
                if (is_string($v)) $v = [$v];
                if (!is_array($v) || !array_is_list($v) || !$v || count($v) > 6) $bad = 'lista de 1 a 6 referências';
                else foreach ($v as $x) $bad = $bad ?? $ref($x, $p['of']);
                break;
            case 'text': $v = ai_pj_text($v, $p['max']); if ($v === '') $bad = 'texto vazio'; break;
            case 'int': if (!is_int($v) || $v < $p['min'] || $v > $p['max']) $bad = "inteiro entre {$p['min']} e {$p['max']}"; break;
            case 'num': if ((!is_int($v) && !is_float($v)) || $v < $p['min'] || $v > $p['max']) $bad = "número entre {$p['min']} e {$p['max']}"; else $v = (float)$v; break;
            case 'bool': if (!is_bool($v)) $bad = 'true ou false'; break;
            case 'enums': if (!is_array($v) || !array_is_list($v) || !$v || array_filter($v, fn($x) => !in_array($x, $p['v'], true))) $bad = 'lista de ' . implode(', ', $p['v']); break;
            case 'classes':
                if (!is_array($v) || !array_is_list($v) || !$v || count($v) > 100 || array_filter($v, fn($x) => !is_int($x) || !isset($classes[$x]))) $bad = 'ids de classes da ontologia do dataset';
                break;
            case 'prompts':
                if ($classes === null) { $bad = 'o dataset não tem ontologia'; break; }
                try { $v = ai_gd_clean_prompts($v, $classes); } catch (AiPjError $e) { $bad = $e->getMessage(); }
                break;
            }
            if ($bad !== null) $errs[] = "$id.$k: $bad"; else $a[$k] = $v;
        }
        if ($tool === 'segment') {
            if (isset($a['from']) === isset($a['images'])) $errs[] = "$id: segment leva from OU images + prompts";
            elseif (isset($a['images']) && !isset($a['prompts'])) $errs[] = "$id: falta prompts";
            elseif (isset($a['images']) && count($a['prompts']) > 16) $errs[] = "$id: no máximo 16 frases para o SAM 3";
        }
        $steps[] = ['id' => $id, 'tool' => $tool, 'args' => (object)$a, 'why' => ai_pj_text($s['why'] ?? '', 300)];
    }
    if ($errs) return [null, array_slice($errs, 0, 20)];
    return [['format' => 'pkagentic-plan/1', 'summary' => ai_pj_text($plan['summary'] ?? '', 500), 'steps' => $steps], []];
}
function ai_ag_iou(array $a, array $b): float {
    $w = min($a[2], $b[2]) - max($a[0], $b[0]); $h = min($a[3], $b[3]) - max($a[1], $b[1]);
    if ($w <= 0 || $h <= 0) return 0.0;
    $u = ($a[2] - $a[0]) * ($a[3] - $a[1]) + ($b[2] - $b[0]) * ($b[3] - $b[1]) - $w * $h;
    return $u > 0 ? $w * $h / $u : 0.0;
}
// A candidata repete uma anotação actual da imagem? Conta também as rejeitadas: o que uma pessoa recusou não volta a ser proposto.
function ai_ag_is_dup(array $ann, array $current, float $iou): bool {
    $box = ai_wf_bbox($ann);
    foreach ($current as $c) {
        if (($c['type'] ?? '') !== $ann['type'] || (int)($c['class']['id'] ?? -1) !== (int)$ann['class']['id']) continue;
        if ($ann['type'] === 'classification') return true;
        $b = ai_wf_bbox($c);
        if ($box && $b && ai_ag_iou($box, $b) >= $iou) return true;
    }
    return false;
}

// ───────────────────────── acesso e estado ─────────────────────────
function ai_ag_run(PDO $pdo, string $uuid, int $uid, bool $isAdmin, string $cap = 'view'): array {   // [execução, âmbito]
    $r = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_runs WHERE uuid=?", [$uuid]);
    if (!$r) ai_pj_fail(404, 'Execução não encontrada');
    $S = ai_md_scope($pdo, ['version_id' => (int)$r['version_id']], $uid, $isAdmin);   // 404 se não vê o dataset
    if ($cap !== 'view') ai_md_need($pdo, $S, $cap, $uid, 'agentic');
    return [$r, $S];
}
function ai_ag_usage(PDO $pdo, array $r): array {
    $c = ai_pj_row($pdo, "SELECT COUNT(*) AS calls, COALESCE(SUM(jobs),0) AS jobs, COALESCE(SUM(image_ops),0) AS ops FROM aiimg_ag_calls WHERE run_id=?", [$r['id']]);
    $p = ai_pj_row($pdo, "SELECT COUNT(*) AS n FROM aiimg_ag_anns WHERE run_id=?", [$r['id']]);
    $i = ai_pj_row($pdo, "SELECT COUNT(*) AS n FROM aiimg_ag_plans WHERE run_id=? AND status<>'rejected'", [$r['id']]);
    return ['max_iterations' => (int)$i['n'], 'max_calls' => (int)$c['calls'], 'max_jobs' => (int)$c['jobs'], 'max_image_ops' => (int)$c['ops'], 'max_proposals' => (int)$p['n'],
            'max_minutes' => (int)floor((int)$r['active_s'] / 60)];
}
function ai_ag_event(PDO $pdo, int $rid, string $level, string $kind, string $msg, ?array $data = null): void {
    $pdo->prepare("INSERT INTO aiimg_ag_events (run_id, at, level, kind, message, data_json) VALUES (?,?,?,?,?,?)")
        ->execute([$rid, ai_pj_now(), $level, $kind, ai_pj_text($msg, 1000), $data ? mb_substr(ai_ds_json($data), 0, 4000) : null]);
}
function ai_ag_set(PDO $pdo, int $rid, array $f): void {
    $f['updated_at'] = ai_pj_now();
    $pdo->prepare('UPDATE aiimg_ag_runs SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($f))) . ' WHERE id=?')->execute(array_merge(array_values($f), [$rid]));
}
// Ferramentas realmente disponíveis: escolhidas, com o modelo configurado e com a capacidade no projecto
function ai_ag_allowed_tools(array $cfg, array $caps, bool $draft = false, bool $prev = false): array {
    $o = [];
    foreach (AI_AG_TOOLS as $t => $s) {
        if (!in_array($t, $cfg['tools'], true) || !in_array($s['cap'], $caps, true)) continue;
        $n = $s['need'] ?? null;
        if (($t === 'publish_dataset' && !$draft) || ($t === 'previous_images' && !$prev)) continue;
        if ($n === 'index' ? (empty($cfg['index_version_id']) && empty($cfg['embed'])) : ($n && empty($cfg[$n]))) continue;
        $o[] = $t;
    }
    return $o;
}
function ai_ag_vlm_model(PDO $pdo, string $mid, string $ver): array {
    $v = ai_mr_version($pdo, $mid, $ver);
    if (!$v) ai_pj_fail(404, 'VLM não registado');
    if ($v['status'] !== 'approved') ai_pj_fail(409, 'A versão do VLM não está aprovada (aprovar = aceitar a licença)');
    $m = json_decode($v['manifest'], true) ?: [];
    if (($m['entry']['package'] ?? '') !== AI_AG_VLM_PKG) ai_pj_fail(422, 'O modelo não é um adaptador VLM (pacote ' . AI_AG_VLM_PKG . ')');
    return $m;
}
function ai_ag_launch(array $r, array $cfg, array $deps): array {   // tarefa do motor (sem GPU); devolve [uuid, aviso]
    if (empty($deps['job'])) ai_pj_fail(409, 'Job Manager indisponível');
    $lim = json_decode($r['limits_json'], true);
    $u = ai_io_uuid();
    $jr = ($deps['job'])(['uuid' => $u, 'type' => AI_AG_PKG . ($cfg['engine'] === 'langgraph' ? '.run_langgraph' : '.run'), 'name' => mb_substr('Agente: ' . $r['name'], 0, 80), 'params' => (object)[],
                          'server_id' => $cfg['server_id'] ?: null, 'category' => 'batch', 'auto_recover' => true, 'max_attempts' => 3, 'timeout' => $lim['max_minutes'] * 60 + 1800]);
    return [$u, $jr['warning'] ?? null];
}

// ───────────────────────── ferramentas ─────────────────────────
// $x: pdo, run, cfg, lim, uid, adm, names, deps, S (âmbito), classes
function ai_ag_ref_call(array $x, int $rev, string $ref): array {
    preg_match('/^\$(?:r(\d+)\.)?(s\d+)$/D', $ref, $m);
    $c = ai_pj_row($x['pdo'], "SELECT * FROM aiimg_ag_calls WHERE run_id=? AND plan_rev=? AND step=?", [$x['run']['id'], $m[1] !== '' ? (int)$m[1] : $rev, $m[2]]);
    if (!$c || $c['status'] !== 'done') ai_pj_fail(409, "O passo $ref ainda não tem resultado");
    return $c;
}
function ai_ag_images(array $x, int $rev, string $ref): array {
    $s = json_decode((string)ai_ag_ref_call($x, $rev, $ref)['shas_json'], true) ?: [];
    if (!$s) ai_pj_fail(422, "$ref não tem imagens");
    if (count($s) > $x['lim']['max_images']) ai_pj_fail(422, "$ref tem " . count($s) . ' imagens (limite por conjunto: ' . $x['lim']['max_images'] . ')');
    return $s;
}
// Documentos de um fragmento de candidatas, já saneados e filtrados pelo veredicto do VLM: $fn(sha, [w, h], anotações)
function ai_ag_cand_docs(array $x, array $cand, int $shard, callable $fn): void {
    $docs = [];
    $rc = ($x['deps']['lines'])('ai-derived', sprintf('%s/%s-%05d.jsonl', $cand['prefix'], $cand['kind'] === 'vlm' ? 'results' : 'proposals', $shard), function (array $d) use (&$docs) { if (count($docs) < 5000) $docs[] = $d; });
    if ($rc !== true) ai_pj_fail(502, 'Fragmento ilegível: ' . (is_string($rc) ? $rc : 'em falta'));
    $ver = [];
    foreach ($cand['verdicts'] ?? [] as $i => $v) $ver[] = ai_ag_verdicts($x, $v);
    foreach ($docs as $d) {
        $sha = (string)($d['sha256'] ?? ''); $w = (int)($d['width'] ?? 0); $h = (int)($d['height'] ?? 0);
        if (!preg_match('/^[0-9a-f]{64}$/D', $sha) || $w < 1 || $h < 1) continue;
        $anns = [];
        if ($cand['kind'] === 'vlm') {
            foreach ((array)($d['classes'] ?? []) as $k) if (is_array($k) && is_int($k['id'] ?? null) && isset($x['classes'][$k['id']]) && in_array($k['id'], $cand['class_ids'], true)) {
                $a = ['id' => 'vlm-' . substr(hash('sha256', $cand['run'] . '|' . $sha . '|' . $k['id']), 0, 20), 'image' => $sha, 'type' => 'classification', 'class' => ['id' => $k['id']], 'origin' => 'model', 'status' => 'pending',
                      'model' => ['name' => $cand['model'][0], 'version' => $cand['model'][1], 'run_id' => $cand['run']]];
                if (($n = ai_sam_num($k['confidence'] ?? null)) !== null) $a['confidence'] = max(0.0, min(1.0, $n));
                $anns[$k['id']] = $a;
            }
            $anns = array_values($anns);
        } else foreach ((array)($d['annotations'] ?? []) as $a) {
            $s = is_array($a) ? ($cand['kind'] === 'gd' ? ai_gd_sanitize($a, $sha, $x['classes'], [$w, $h]) : ai_sam_sanitize($a, $sha, $x['classes'])) : null;
            if (!$s) continue;
            foreach ($ver as $j => $vm) {
                $v = $vm[$sha][$s['id']] ?? null;
                if (!$v || $v['ok'] !== true) continue 2;   // sem resposta também não passa: não foi verificada
                $s['_verified'][] = ['step' => $cand['verdicts'][$j]['step'], 'model' => implode(' ', $cand['verdicts'][$j]['model'])] + ($v['confidence'] !== null ? ['confidence' => $v['confidence']] : []);
            }
            $anns[] = $s;
        }
        $fn($sha, [$w, $h], $anns);
    }
}
function ai_ag_verdicts(array $x, array $v): array {   // [sha][id da candidata] => {ok, confidence}
    static $memo = [];
    if (isset($memo[$v['prefix']])) return $memo[$v['prefix']];
    $o = [];
    foreach ($v['shards'] as $s) ($x['deps']['lines'])('ai-derived', sprintf('%s/results-%05d.jsonl', $v['prefix'], $s), function (array $d) use (&$o) {
        foreach ((array)($d['regions'] ?? []) as $r) if (is_array($r) && isset($d['sha256'], $r['id'])) $o[(string)$d['sha256']][(string)$r['id']] = ['ok' => ($r['ok'] ?? null) === true, 'confidence' => ai_sam_num($r['confidence'] ?? null)];
    });
    return $memo[$v['prefix']] = $o;
}
// Totais das candidatas (o que o agente observa) e as imagens que as têm
function ai_ag_cand_stats(array $x, array $cand): array {
    $n = 0; $by = []; $shas = []; $sum = 0.0; $nc = 0;
    foreach ($cand['shards'] as $s) ai_ag_cand_docs($x, $cand, $s, function ($sha, $dim, $anns) use (&$n, &$by, &$shas, &$sum, &$nc) {
        if ($anns) $shas[] = $sha;
        foreach ($anns as $a) { $n++; $by[$a['class']['id']] = ($by[$a['class']['id']] ?? 0) + 1; if (isset($a['confidence'])) { $sum += $a['confidence']; $nc++; } }
    });
    return [['candidates' => $n, 'images_with' => count($shas), 'by_class' => (object)$by, 'mean_confidence' => $nc ? round($sum / $nc, 3) : null], $shas];
}
// Lote pkvlm.batch: $items = linhas do pedido; $shas = imagens a transferir (vazio no modo think)
function ai_ag_vlm_job(array $x, string $label, array $spec, array $items, array $shas): array {
    $m = $x['cfg']['vlm'];
    $man = ai_ag_vlm_model($x['pdo'], $m['id'], $m['version']);
    if (empty($x['deps']['store']['put']) || empty($x['deps']['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
    $u = ai_io_uuid();
    $pre = "agentic/{$x['run']['uuid']}/$u";
    $size = [];
    foreach (array_chunk($shas, 400) as $ch) {
        $st = $x['pdo']->prepare('SELECT sha256, MAX(size) AS size FROM aiimg_items WHERE sha256 IN (' . ai_wf_in($ch) . ') GROUP BY sha256');
        $st->execute($ch);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $size[$r['sha256']] = (int)$r['size'];
    }
    $mf = '';
    foreach ($shas as $s) $mf .= ai_ds_json(['path' => $s, 'sha256' => $s, 'size' => $size[$s] ?? 0]) . "\n";
    $in = [['kind' => 's3', 'ref' => "ai-derived/$pre/request/", 'name' => 'pedido']];
    ai_emb_put($x['deps'], 'ai-derived', "$pre/request/spec.json", ai_ds_json(['format' => AI_AG_VLM_FORMAT, 'run' => $u, 'model' => $m] + $spec), 'application/json');
    ai_emb_put($x['deps'], 'ai-derived', "$pre/request/items.jsonl", implode("\n", array_map('ai_ds_json', $items)) . "\n", 'application/x-ndjson');
    if ($shas) {
        ai_emb_put($x['deps'], 'ai-datasets', "$pre/images.jsonl", $mf, 'application/x-ndjson');
        $in[] = ['kind' => 's3', 'ref' => "ai-datasets/$pre/images.jsonl", 'name' => 'imagens'];
    }
    ($x['deps']['job'])(['uuid' => $u, 'type' => AI_AG_VLM_PKG . '.batch', 'name' => mb_substr("VLM ($label): " . $x['run']['name'], 0, 80), 'params' => (object)[], 'inputs' => $in,
                         'outputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/out/", 'name' => 'respostas']], 'server_id' => $x['cfg']['server_id'] ?: null, 'category' => 'batch', 'timeout' => 86400,
                         'requirements' => ['gpus' => 1, 'vram_mb' => (int)($man['requirements']['vram_mb'] ?? 0)]]);
    return ['job_uuid' => $u, 'prefix' => "$pre/out"];
}

// Imagens que um passo vai fazer passar por modelos (para o limite max_image_ops), antes de o executar
function ai_ag_cost(array $x, int $rev, string $tool, array $a): int {
    switch ($tool) {
    case 'dino_index': return ai_md_count($x['pdo'], $x['S']);
    case 'similar_search': return min(20, count(ai_ag_images($x, $rev, $a['images'])));
    case 'train': return array_sum(ai_ag_train_counts($x['pdo'], (int)$x['S']['id']));
    case 'detect': case 'vlm_filter': case 'vlm_classify': return count(ai_ag_images($x, $rev, $a['images']));
    case 'segment': case 'vlm_verify': return count(ai_ag_images($x, $rev, $a['from'] ?? $a['images']));
    }
    return 0;
}
// Começa um passo → campos a gravar na chamada: status (queued | running | done), job_uuid?, data?, result?, shas?
function ai_ag_start(array $x, array $call, array $a): array {
    ['pdo' => $pdo, 'uid' => $uid, 'adm' => $adm, 'names' => $names, 'deps' => $deps, 'S' => $S, 'cfg' => $cfg, 'lim' => $lim, 'classes' => $classes] = $x;
    $rev = (int)$call['plan_rev']; $did = (int)$S['dataset_id']; $vid = (int)$S['id'];
    $common = ['version_id' => $vid, 'server_id' => $cfg['server_id'] ?: null, 'name' => mb_substr($x['run']['name'], 0, 100) . " · agente r$rev." . $call['step']];
    switch ($call['tool']) {
    case 'dataset_info': {
        $by = fn(string $col) => array_column($pdo->query("SELECT $col AS k, COUNT(*) AS n FROM aiimg_annotations WHERE dataset_id=$did AND is_current=1 AND status<>'rejected' GROUP BY $col")->fetchAll(PDO::FETCH_ASSOC), 'n', 'k');
        $ann = ai_pj_row($pdo, "SELECT COUNT(DISTINCT image_sha256) AS n FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND status<>'rejected'", [$did]);
        return ['status' => 'done', 'result' => ['images' => ai_md_count($pdo, $S), 'annotated_images' => (int)$ann['n'], 'by_class' => (object)$by('class_id'), 'by_origin' => (object)$by('origin'), 'by_status' => (object)$by('status')]];
    }
    case 'dataset_query': {
        $f = array_intersect_key($a, ['q' => 1, 'split' => 1, 'classes' => 1, 'annotated' => 1]);
        [$fw, $args] = ai_ex_from($pdo, $S, $f, $uid, $adm);
        $st = $pdo->prepare("SELECT COUNT(DISTINCT i.sha256) FROM $fw"); $st->execute($args);
        $total = (int)$st->fetchColumn();
        $lm = min($a['limit'] ?? $lim['max_images'], $lim['max_images']);
        $st = $pdo->prepare("SELECT i.sha256, MIN(i.id) AS o FROM $fw GROUP BY i.sha256 ORDER BY o LIMIT $lm"); $st->execute($args);
        $shas = $st->fetchAll(PDO::FETCH_COLUMN);
        return ['status' => 'done', 'shas' => $shas, 'result' => ['images' => count($shas), 'matching' => $total, 'truncated' => $total > count($shas)]];
    }
    case 'dino_index': {
        $r = ai_emb_api($pdo, 'emb_run_create', 'POST', $uid, $adm, $names, $common + ['model_id' => $cfg['embed']['id'], 'model_version' => $cfg['embed']['version'], 'kinds' => ['image']], [], $deps);
        return ['status' => 'queued', 'job_uuid' => $r['uuid'], 'jobs' => 2, 'data' => ['phase' => 'embed', 'emb_run' => $r['uuid']]];
    }
    case 'similar_search': {
        $q = array_slice(ai_ag_images($x, $rev, $a['images']), 0, 20);
        $ix = ai_ag_index_id($x, $rev, $a);
        $r = ai_emb_api($pdo, 'emb_analyze', 'POST', $uid, $adm, $names, ['version_id' => $ix, 'op' => 'search', 'server_id' => $common['server_id'], 'params' => ['k' => $a['k'] ?? 50, 'kinds' => ['image'], 'exclude_same_image' => true] + (isset($a['min_sim']) ? ['min_sim' => $a['min_sim']] : []),
                         'queries' => array_map(fn($s) => ['dataset_id' => $did, 'sha256' => $s], $q)], [], $deps);
        return ['status' => 'queued', 'job_uuid' => $r['uuid'], 'data' => ['analysis' => $r['uuid'], 'index' => $ix, 'queries' => $q]];
    }
    case 'detect': {
        $r = ai_gd_api($pdo, 'gd_batch_create', 'POST', $uid, $adm, $names, $common + ['model_id' => $cfg['detect']['id'], 'model_version' => $cfg['detect']['version'], 'prompts' => $a['prompts'], 'shas' => ai_ag_images($x, $rev, $a['images'])]
                       + array_intersect_key($a, ['box_threshold' => 1, 'text_threshold' => 1]), [], $deps);
        return ['status' => 'queued', 'job_uuid' => $r['uuid'], 'data' => ['cand' => ['kind' => 'gd', 'prefix' => "grounding/batches/{$r['uuid']}/out", 'format' => 'pkgrounding-batch/1']]];
    }
    case 'segment': {
        $in = $common + ['model_id' => $cfg['segment']['id'], 'model_version' => $cfg['segment']['version']] + array_intersect_key($a, ['threshold' => 1]);
        if (isset($a['from'])) {   // caixas de cada imagem → prompts box do SAM 3 (as 16 mais confiantes)
            $cand = json_decode((string)ai_ag_ref_call($x, $rev, $a['from'])['data_json'], true)['cand'];
            $in['per_image'] = [];
            foreach ($cand['shards'] as $s) ai_ag_cand_docs($x, $cand, $s, function ($sha, $dim, $anns) use (&$in) {
                $anns = array_values(array_filter($anns, 'ai_wf_bbox'));
                usort($anns, fn($p, $q) => ($q['confidence'] ?? 0) <=> ($p['confidence'] ?? 0));
                foreach (array_slice($anns, 0, 16) as $n) $in['per_image'][$sha][] = ['kind' => 'box', 'class_id' => $n['class']['id'], 'boxes' => [['box' => ai_wf_bbox($n), 'label' => 1]]];
            });
            if (!$in['per_image']) ai_pj_fail(422, $a['from'] . ' não tem caixas para segmentar');
        } else $in += ['shas' => ai_ag_images($x, $rev, $a['images']), 'prompts' => array_map(fn($p) => ['kind' => 'text'] + $p, $a['prompts'])];
        $r = ai_sam_api($pdo, 'sam_batch_create', 'POST', $uid, $adm, $names, $in, [], $deps);
        return ['status' => 'queued', 'job_uuid' => $r['uuid'], 'data' => ['cand' => ['kind' => 'sam', 'prefix' => "sam3/batches/{$r['uuid']}/out", 'format' => 'pksam3-batch/1'], 'from' => $a['from'] ?? null]];
    }
    case 'vlm_filter': {
        $shas = ai_ag_images($x, $rev, $a['images']);
        $j = ai_ag_vlm_job($x, 'filtrar', ['mode' => 'filter', 'question' => $a['question']], array_map(fn($s) => ['id' => $s, 'sha256' => $s], $shas), $shas);
        return ['status' => 'queued', 'job_uuid' => $j['job_uuid'], 'data' => ['vlm' => $j['prefix']]];
    }
    case 'vlm_classify': {
        $shas = ai_ag_images($x, $rev, $a['images']);
        $j = ai_ag_vlm_job($x, 'classificar', ['mode' => 'classify', 'classes' => array_map(fn($c) => ['id' => $c, 'name' => $cfg['prompts'][$c] ?? $classes[$c]], $a['classes'])], array_map(fn($s) => ['id' => $s, 'sha256' => $s], $shas), $shas);
        return ['status' => 'queued', 'job_uuid' => $j['job_uuid'], 'data' => ['cand' => ['kind' => 'vlm', 'prefix' => $j['prefix'], 'format' => AI_AG_VLM_FORMAT, 'run' => $j['job_uuid'], 'model' => array_values($cfg['vlm']), 'class_ids' => $a['classes']]]];
    }
    case 'vlm_verify': {
        $src = json_decode((string)ai_ag_ref_call($x, $rev, $a['from'])['data_json'], true)['cand'];
        if ($src['kind'] === 'vlm') ai_pj_fail(422, 'vlm_verify precisa de candidatas com região (detect ou segment)');
        $items = []; $over = 0;
        foreach ($src['shards'] as $s) ai_ag_cand_docs($x, $src, $s, function ($sha, $dim, $anns) use (&$items, &$over, $cfg, $classes) {
            $anns = array_values(array_filter($anns, 'ai_wf_bbox'));
            usort($anns, fn($p, $q) => ($q['confidence'] ?? 0) <=> ($p['confidence'] ?? 0));
            $over += max(0, count($anns) - AI_AG_REGIONS);
            $reg = array_map(fn($n) => ['id' => $n['id'], 'box' => ai_wf_bbox($n), 'label' => $cfg['prompts'][$n['class']['id']] ?? $classes[$n['class']['id']]], array_slice($anns, 0, AI_AG_REGIONS));
            if ($reg) $items[] = ['id' => $sha, 'sha256' => $sha, 'regions' => $reg];
        });
        if (!$items) ai_pj_fail(422, $a['from'] . ' não tem candidatas para verificar');
        $j = ai_ag_vlm_job($x, 'verificar', ['mode' => 'verify', 'question' => $a['question'] ?? ''], $items, array_column($items, 'sha256'));
        $src['verdicts'][] = ['prefix' => $j['prefix'], 'step' => "r$rev.{$call['step']}", 'model' => array_values($cfg['vlm'])];
        return ['status' => 'queued', 'job_uuid' => $j['job_uuid'], 'data' => ['vlm' => $j['prefix'], 'cand' => $src, 'verify' => true, 'not_checked' => $over]];
    }
    case 'propose': {
        $q = [];
        foreach ((array)$a['from'] as $i => $ref) {   // com várias origens, as que falharam ficam de fora
            try { $c = ai_ag_ref_call($x, $rev, $ref); } catch (AiPjError $e) { if (count((array)$a['from']) < 2 || (!$q && $i === count((array)$a['from']) - 1)) throw $e; continue; }
            foreach (json_decode((string)$c['data_json'], true)['cand']['shards'] as $s) $q[] = [(int)$c['id'], $s];
        }
        return ['status' => 'running', 'data' => ['queue' => $q, 'done' => 0, 'saved' => 0, 'duplicates' => 0, 'low_confidence' => 0, 'errors' => [], 'images' => []]];
    }
    case 'previous_images': {
        $p = ai_ag_previous($pdo, $x['run'], (int)$S['id']);
        if (!$p) ai_pj_fail(422, 'Ainda não há nenhum resultado com imagens nesta conversa');
        $shas = array_slice($p, 0, min($a['limit'] ?? $lim['max_images'], $lim['max_images']));
        return ['status' => 'done', 'shas' => $shas, 'result' => ['images' => count($shas), 'matching' => count($p), 'truncated' => count($p) > count($shas)]];
    }
    case 'cluster': {
        $ix = ai_ag_index_id($x, $rev, $a);
        $r = ai_emb_api($pdo, 'emb_analyze', 'POST', $uid, $adm, $names, ['version_id' => $ix, 'op' => 'cluster', 'server_id' => $common['server_id'], 'params' => ['reps' => 12, 'max_members' => 0] + (isset($a['k']) ? ['k' => $a['k']] : [])], [], $deps);
        return ['status' => 'queued', 'job_uuid' => $r['uuid'], 'data' => ['analysis' => $r['uuid'], 'index' => $ix]];
    }
    case 'publish_dataset': {
        $v = ai_pj_row($pdo, "SELECT * FROM aiimg_ds_versions WHERE id=?", [$vid]);
        if ($v['status'] === 'published' && $v['published_at'] >= $call['created_at'])   // publicou-se e a resposta perdeu-se
            return ['status' => 'done', 'result' => ['number' => (int)$v['number'], 'manifest_sha256' => $v['manifest_sha256']]];
        $r = ai_wf_api($pdo, 'wf_publish', 'POST', $uid, $adm, $names, ['version_id' => $vid, 'notes' => $a['notes'] ?? ('AI Assistant: ' . $x['run']['name'])], [], $deps);   // sem override: a revisão tem de estar concluída
        return ['status' => 'done', 'result' => ['number' => $r['number'], 'manifest_sha256' => $r['manifest_sha256'], 'draft_id' => $r['draft_id']]];
    }
    case 'train': return ai_ag_train($x, $call, $a);
    case 'request_review': {
        $shas = ai_ag_images($x, $rev, $a['from']);
        $in = [];   // numa conversa é normal que as imagens já estejam numa tarefa de revisão aberta: não é uma falha
        foreach (array_chunk($shas, 400) as $ch) {
            $st = $pdo->prepare("SELECT w.sha256, MIN(w.task_id) AS t FROM aiimg_wf_items w JOIN aiimg_wf_tasks t ON t.id=w.task_id WHERE w.dataset_id=? AND t.status='open' AND w.sha256 IN (" . ai_wf_in($ch) . ') GROUP BY w.sha256');
            $st->execute(array_merge([$did], $ch));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) $in[$w['sha256']] = (int)$w['t'];
        }
        if (count($in) === count($shas)) return ['status' => 'done', 'shas' => $shas, 'result' => ['task_id' => min($in), 'images' => count($shas), 'already_in_task' => count($shas)]];
        $r = ai_wf_api($pdo, 'wf_task_create', 'POST', $uid, $adm, $names, ['version_id' => $vid, 'shas' => $shas, 'name' => $a['name'] ?? mb_substr('Rever: ' . $x['run']['name'], 0, 120),
                       'description' => trim(($a['note'] ?? '') . "\nPropostas do Agentic Labeling, execução {$x['run']['uuid']}.")], [], $deps);
        return ['status' => 'done', 'shas' => $shas, 'result' => ['task_id' => $r['task']['id'], 'images' => $r['task']['total'], 'already_in_task' => $r['skipped']]];
    }
    }
    ai_pj_fail(422, 'Ferramenta desconhecida');
    return [];
}
function ai_ag_run_json(array $x, string $prefix, string $format): array {
    $run = ai_emb_get_json($x['deps'], "$prefix/run.json");
    if (!$run || ($run['format'] ?? '') !== $format) ai_pj_fail(422, 'A tarefa terminou sem um resultado válido');
    if (empty($run['complete'])) ai_pj_fail(422, 'A tarefa terminou a meio (resultado incompleto)');
    $run['shards'] = array_values(array_map('intval', array_slice((array)($run['shards'] ?? []), 0, 5000)));
    return $run;
}
// Avança um passo em curso; mesmo formato de ai_ag_start, ou null se ainda não há novidades
function ai_ag_step(array $x, array $call, array $a): ?array {
    ['pdo' => $pdo, 'uid' => $uid, 'adm' => $adm, 'names' => $names, 'deps' => $deps, 'S' => $S, 'cfg' => $cfg] = $x;
    $d = json_decode((string)$call['data_json'], true) ?: [];
    if ($call['tool'] === 'propose') return ai_ag_propose($x, $call, $a, $d);
    $done = ai_emb_done(($deps['job_status'])((string)$call['job_uuid']));
    if ($done === null) return null;
    if (!$done) ai_pj_fail(422, 'A tarefa não terminou com sucesso (ver Jobs)');
    switch ($call['tool']) {
    case 'planner': {
        $run = ai_ag_run_json($x, $d['vlm'], AI_AG_VLM_FORMAT);
        $txt = '';
        foreach ($run['shards'] as $s) ($deps['lines'])('ai-derived', sprintf('%s/results-%05d.jsonl', $d['vlm'], $s), function (array $l) use (&$txt) { if (is_string($l['text'] ?? null)) $txt = mb_substr($l['text'], 0, 20000); });
        return ['status' => 'done', 'result' => ['text' => $txt]];
    }
    case 'dino_index': {
        if ($d['phase'] === 'embed') {
            $r = ai_emb_api($pdo, 'emb_index_create', 'POST', $uid, $adm, $names, ['project_id' => (int)$S['project_id'], 'name' => mb_substr($x['run']['name'], 0, 120) . ' · agente', 'run_uuids' => [$d['emb_run']], 'server_id' => $cfg['server_id'] ?: null], [], $deps);
            return ['status' => 'queued', 'job_uuid' => $r['job_uuid'], 'data' => ['phase' => 'index'] + $d];
        }
        $v = ai_pj_row($pdo, "SELECT id FROM aiimg_emb_versions WHERE job_uuid=?", [$call['job_uuid']]);
        $v = ai_emb_version_for($pdo, (int)($v['id'] ?? 0), $uid, $adm, $deps);
        return ['status' => 'done', 'result' => ['index_version_id' => (int)$v['id'], 'vectors' => (int)$v['count']]];
    }
    case 'similar_search': {
        $v = ai_emb_version_for($pdo, (int)$d['index'], $uid, $adm, $deps);
        [$allowed] = ai_emb_allowed_for_version($pdo, $v, $uid, $adm);
        $res = ai_emb_get_json($deps, ai_emb_prefix_analysis($d['analysis']) . '/out/result.json');
        if (!$res || ($res['format'] ?? '') !== 'pkdino-result/1') ai_pj_fail(422, 'Resultado da pesquisa ilegível');
        $res = ai_emb_filter_result($res, $allowed);
        $sim = []; $q = array_flip($d['queries']);
        foreach ($res['result']['results'] ?? [] as $r) foreach ($r['hits'] as $h) {
            $s = (string)($h['sha256'] ?? '');
            if (preg_match('/^[0-9a-f]{64}$/D', $s) && !isset($q[$s])) $sim[$s] = max($sim[$s] ?? -1.0, (float)($h['sim'] ?? $h['score'] ?? 0));
        }
        arsort($sim);
        $in = [];   // o índice pode cobrir outros datasets: ficam só as imagens desta versão
        foreach (array_chunk(array_keys($sim), 400) as $ch) {
            $st = $pdo->prepare('SELECT DISTINCT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND i.sha256 IN (' . ai_wf_in($ch) . ')');
            $st->execute(array_merge([$S['id']], $ch));
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $s) $in[$s] = 1;
        }
        $shas = array_slice(array_values(array_filter(array_keys($sim), fn($s) => isset($in[$s]))), 0, $x['lim']['max_images']);
        return ['status' => 'done', 'shas' => $shas, 'result' => ['images' => count($shas), 'outside_version' => count($sim) - count($in), 'best' => $shas ? round($sim[$shas[0]], 3) : null, 'worst' => $shas ? round($sim[end($shas)], 3) : null]];
    }
    case 'cluster': {
        $v = ai_emb_version_for($pdo, (int)$d['index'], $uid, $adm, $deps);
        [$allowed] = ai_emb_allowed_for_version($pdo, $v, $uid, $adm);
        $res = ai_emb_get_json($deps, ai_emb_prefix_analysis($d['analysis']) . '/out/result.json');
        if (!$res || ($res['format'] ?? '') !== 'pkdino-result/1') ai_pj_fail(422, 'Resultado do agrupamento ilegível');
        $cl = array_slice(ai_emb_filter_result($res, $allowed)['result']['clusters'] ?? [], 0, 200);
        $reps = [];
        foreach ($cl as $c) foreach ($c['representatives'] ?? [] as $m) if (preg_match('/^[0-9a-f]{64}$/D', (string)($m['sha256'] ?? ''))) $reps[$m['sha256']] = 1;
        $in = array_flip(ai_ag_in_version($pdo, (int)$S['id'], array_map('strval', array_keys($reps))));
        $g = []; $shas = [];
        foreach ($cl as $c) {
            $s = array_values(array_unique(array_filter(array_column($c['representatives'] ?? [], 'sha256'), fn($s) => isset($in[$s]))));
            $g[] = ['cluster' => (int)$c['cluster'], 'size' => (int)$c['size'], 'cohesion' => ai_sam_num($c['cohesion'] ?? null), 'shas' => $s];
            array_push($shas, ...$s);
        }
        $n = array_column($g, 'size');
        return ['status' => 'done', 'data' => $d + ['groups' => $g], 'shas' => array_values(array_unique($shas)), 'result' => ['groups' => count($g), 'vectors' => array_sum($n), 'largest' => $n ? max($n) : 0, 'smallest' => $n ? min($n) : 0]];
    }
    case 'vlm_filter': {
        $run = ai_ag_run_json($x, $d['vlm'], AI_AG_VLM_FORMAT);
        $ask = array_flip(ai_ag_images($x, (int)$call['plan_rev'], $a['images']));
        $yes = []; $n = ['yes' => 0, 'no' => 0, 'unsure' => 0];
        foreach ($run['shards'] as $s) ($deps['lines'])('ai-derived', sprintf('%s/results-%05d.jsonl', $d['vlm'], $s), function (array $l) use (&$yes, &$n, $ask) {
            $sha = (string)($l['sha256'] ?? '');
            $v = in_array($l['answer'] ?? '', ['yes', 'no'], true) ? $l['answer'] : 'unsure';
            if (isset($ask[$sha])) { $n[$v]++; if ($v === 'yes') $yes[$sha] = 1; }
        });
        return ['status' => 'done', 'shas' => array_keys($yes), 'result' => ['images' => count($yes)] + $n + ['failed' => (int)($run['failed'] ?? 0)]];
    }
    default: {   // detect, segment, vlm_classify, vlm_verify → candidatas
        if (!empty($d['verify'])) {
            $run = ai_ag_run_json($x, $d['vlm'], AI_AG_VLM_FORMAT);
            $d['cand']['verdicts'][count($d['cand']['verdicts']) - 1]['shards'] = $run['shards'];
        } else {
            $run = ai_ag_run_json($x, $d['cand']['prefix'], $d['cand']['format']);
            $d['cand']['shards'] = $run['shards'];
        }
        [$st, $shas] = ai_ag_cand_stats($x, $d['cand']);
        return ['status' => 'done', 'data' => $d, 'shas' => $shas, 'result' => $st + ['images' => (int)($run['images'] ?? 0), 'failed' => (int)($run['failed'] ?? 0)] + (!empty($d['verify']) ? ['not_checked' => (int)$d['not_checked']] : [])];
    }
    }
}
// Grava UM fragmento de candidatas por pedido (idempotente: ids já existentes saltam-se)
function ai_ag_propose(array $x, array $call, array $a, array $d): array {
    ['pdo' => $pdo, 'run' => $run, 'S' => $S, 'uid' => $uid] = $x;
    $fin = function (array $d, bool $trunc) {
        $im = array_keys($d['images']);
        return ['status' => 'done', 'data' => ['queue' => []], 'shas' => $im, 'result' => ['saved' => $d['saved'], 'images' => count($im), 'duplicates' => $d['duplicates'], 'low_confidence' => $d['low_confidence'], 'truncated' => $trunc, 'errors' => $d['errors']]];
    };
    if ($d['done'] >= count($d['queue'])) return $fin($d, false);
    [$cid, $shard] = $d['queue'][$d['done']];
    $src = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_calls WHERE id=? AND run_id=?", [$cid, $run['id']]);
    $cand = json_decode((string)$src['data_json'], true)['cand'];
    $plan = ai_pj_row($pdo, "SELECT sha, planner FROM aiimg_ag_plans WHERE run_id=? AND rev=?", [$run['id'], $call['plan_rev']]);
    $left = $x['lim']['max_proposals'] - ai_ag_usage($pdo, $run)['max_proposals'];
    $minC = $a['min_confidence'] ?? 0.0; $iou = $a['dedupe_iou'] ?? 0.85;
    $ins = $pdo->prepare("INSERT INTO aiimg_ag_anns (run_id, call_id, source_call_id, dataset_id, image_sha256, ann_uid, type, class_id, model, model_version, confidence, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
    ai_ag_cand_docs($x, $cand, $shard, function ($sha, $dim, $anns) use (&$d, &$left, $x, $pdo, $run, $S, $uid, $src, $call, $plan, $minC, $iou, $ins) {
        $rows = ai_an_current($pdo, (int)$S['dataset_id'], $sha);
        $cur = array_map(fn($r) => (json_decode($r['data_json'], true) ?: []) + ['type' => $r['type'], 'class' => ['id' => (int)$r['class_id']]], $rows);
        $new = [];
        foreach ($anns as $n) {
            if ($left <= 0) break;
            if (isset($n['confidence']) && $n['confidence'] < $minC) { $d['low_confidence']++; continue; }
            if (isset($rows[$n['id']])) {   // gravada por este agente e a resposta perdeu-se: completa só o registo da proveniência
                $mine = (array)($cur[$n['id']]['ext']['agentic'] ?? []);
                if (($mine['run'] ?? null) !== $run['uuid']) { $d['duplicates']++; continue; }
                $new[$n['id']] = [$n, true]; continue;
            }
            if (ai_ag_is_dup($n, $cur, $iou)) { $d['duplicates']++; continue; }
            $ver = $n['_verified'] ?? null; unset($n['_verified']);
            $n['ext'] = ($n['ext'] ?? []) + ['agentic' => ['run' => $run['uuid'], 'plan' => (int)$call['plan_rev'], 'plan_sha256' => $plan['sha'], 'planner' => $plan['planner'], 'step' => $src['step'], 'tool' => $src['tool'],
                'source_plan' => (int)$src['plan_rev'], 'job' => $src['job_uuid'], 'proposed_by' => $call['step'], 'instruction_sha256' => hash('sha256', $run['instruction'])] + ($ver ? ['verified' => $ver] : [])];
            $new[$n['id']] = [$n, false];
            $cur[$n['id']] = $n;
            $left--;
        }
        $put = array_column(array_filter($new, fn($p) => !$p[1]), 0);
        if ($put) try { ai_gd_put($pdo, $S, $sha, $put, $dim, $uid, $x['adm'], $x['names'], $x['deps']['store']); }   // ai_gd_put só grava: nenhuma política de validação automática se aplica
        catch (AiPjError $e) {
            if ($e->getCode() === 403 || $e->getCode() >= 500) throw $e;
            if (count($d['errors']) < 5) $d['errors'][] = substr($sha, 0, 8) . ': ' . mb_substr($e->getMessage(), 0, 160);
            return;
        }
        foreach ($new as [$n, $old]) {
            if (ai_pj_row($pdo, "SELECT id FROM aiimg_ag_anns WHERE run_id=? AND dataset_id=? AND image_sha256=? AND ann_uid=?", [$run['id'], $S['dataset_id'], $sha, $n['id']])) continue;
            $ins->execute([$run['id'], $call['id'], $src['id'], $S['dataset_id'], $sha, $n['id'], $n['type'], $n['class']['id'], $n['model']['name'], $n['model']['version'], $n['confidence'] ?? null, ai_pj_now()]);
            $d['saved']++;
            $d['images'][$sha] = 1;
        }
    });
    $d['done']++;
    if ($left <= 0) return $fin($d, true);
    return $d['done'] >= count($d['queue']) ? $fin($d, false) : ['status' => 'running', 'data' => $d];
}
function ai_ag_store(PDO $pdo, array $call, array $u): array {
    $f = ['status' => $u['status']];
    foreach (['job_uuid', 'jobs', 'error'] as $k) if (array_key_exists($k, $u)) $f[$k] = $u[$k];
    foreach (['data' => 'data_json', 'shas' => 'shas_json', 'result' => 'result_json'] as $k => $c) if (array_key_exists($k, $u)) $f[$c] = ai_ds_json($u[$k]);
    if (in_array($u['status'], ['done', 'failed', 'cancelled'], true)) $f['ended_at'] = ai_pj_now();
    $pdo->prepare('UPDATE aiimg_ag_calls SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($f))) . " WHERE id=? AND status<>'cancelled'")->execute(array_merge(array_values($f), [$call['id']]));
    return ai_pj_row($pdo, "SELECT * FROM aiimg_ag_calls WHERE id=?", [$call['id']]);
}
function ai_ag_call_public(array $c): array {
    return ['id' => (int)$c['id'], 'plan' => (int)$c['plan_rev'], 'step' => $c['step'], 'tool' => $c['tool'], 'status' => $c['status'], 'job_uuid' => $c['job_uuid'], 'error' => $c['error'],
            'result' => $c['result_json'] !== null ? json_decode($c['result_json'], true) : null, 'created_at' => $c['created_at'], 'ended_at' => $c['ended_at']];
}
// Executa ou avança a chamada (rev, passo). Repetir o pedido devolve a mesma chamada: retomar nunca repete trabalho feito.
function ai_ag_call(array $x, int $rev, string $step, string $tool, array $a, ?callable $start = null): array {
    $pdo = $x['pdo']; $r = $x['run'];
    $sel = fn() => ai_pj_row($pdo, "SELECT * FROM aiimg_ag_calls WHERE run_id=? AND plan_rev=? AND step=?", [$r['id'], $rev, $step]);
    $c = $sel();
    try {
        if (!$c) {
            $u = ai_ag_usage($pdo, $r); $L = $x['lim'];
            $jobs = !empty(AI_AG_TOOLS[$tool]['job']) || $tool === 'planner' ? ($tool === 'dino_index' ? 2 : 1) : 0;
            $ops = ai_ag_cost($x, $rev, $tool, $a);
            foreach (['max_calls' => 1, 'max_jobs' => $jobs, 'max_image_ops' => $ops] as $k => $n)
                if ($u[$k] + $n > $L[$k]) return ['limit' => $k, 'error' => 'Limite atingido: ' . AI_AG_LIMITS[$k][3] . " ({$u[$k]} + $n > {$L[$k]})"];
            $pdo->prepare("INSERT INTO aiimg_ag_calls (run_id, plan_rev, step, tool, args_json, status, jobs, image_ops, created_at) VALUES (?,?,?,?,?,'starting',?,?,?)")
                ->execute([$r['id'], $rev, $step, $tool, ai_ds_json((object)$a), $jobs, $ops, ai_pj_now()]);
            $c = $sel();
        }
        if ($c['status'] === 'starting') {
            $u = $start ? $start() : ai_ag_start($x, $c, $a);
            $c = ai_ag_store($pdo, $c, $u);
            if ($c['status'] === 'cancelled' && !empty($u['job_uuid']) && !empty($x['deps']['job_cancel'])) ($x['deps']['job_cancel'])($u['job_uuid']);   // interrompida enquanto a tarefa era lançada
        }
        elseif (in_array($c['status'], ['queued', 'running'], true) && ($u = ai_ag_step($x, $c, $a))) $c = ai_ag_store($pdo, $c, $u);
    } catch (AiPjError $e) {   // 429 e 5xx são passageiros: o motor repete; o resto é o resultado do passo
        if ($e->getCode() === 429 || $e->getCode() >= 500) throw $e;
        if (!$c) return ['failed' => true, 'error' => mb_substr($e->getMessage(), 0, 600)];
        $c = ai_ag_store($pdo, $c, ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 600)]);
    }
    return ['call' => ai_ag_call_public($c)];
}

// ───────────────────────── canal do motor (agent_agentic) ─────────────────────────
function ai_ag_engine(PDO $pdo, string $jobUuid, int $uid, bool $adm, array $names, array $in, array $deps): array {
    $r = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_runs WHERE job_uuid=?", [$jobUuid]);
    if (!$r || (int)$r['created_by'] !== $uid) ai_pj_fail(404, 'Esta tarefa não é (ou já não é) o motor de uma execução do Agentic Labeling');
    if (in_array($r['status'], AI_AG_FINAL, true)) return ['cancel' => true, 'status' => $r['status']];
    $rid = (int)$r['id']; $op = (string)($in['op'] ?? '');
    $lim = json_decode($r['limits_json'], true); $cfg = json_decode($r['config_json'], true);
    // tempo activo: soma dos intervalos entre contactos do motor (esperar por uma pessoa não conta)
    $gap = $r['seen_at'] && $op !== 'start' ? max(0, min(120, time() - strtotime($r['seen_at']))) : 0;
    $r['active_s'] = (int)$r['active_s'] + $gap;
    ai_ag_set($pdo, $rid, ['active_s' => $r['active_s'], 'seen_at' => ai_pj_now()]);
    $S = ai_md_scope($pdo, ['version_id' => (int)$r['version_id']], $uid, $adm);
    ai_md_need($pdo, $S, 'run', $uid, 'agentic');
    $c = ai_ds_ctx($pdo, (int)$r['dataset_id'], $uid, $adm);
    $classes = ai_an_classes($c['d']);
    $x = ['pdo' => $pdo, 'run' => $r, 'cfg' => $cfg, 'lim' => $lim, 'uid' => $uid, 'adm' => $adm, 'names' => $names, 'deps' => $deps, 'S' => $S, 'classes' => $classes];
    $tools = ai_ag_allowed_tools($cfg, $S['caps'], $S['c']['v']['status'] === 'draft', (bool)ai_ag_previous($pdo, $r, (int)$S['id']));
    $last = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_plans WHERE run_id=? ORDER BY rev DESC LIMIT 1", [$rid]);
    $planPub = fn(?array $p) => $p ? ['rev' => (int)$p['rev'], 'status' => $p['status'], 'plan' => json_decode($p['plan_json'], true), 'note' => $p['note']] : null;
    $out = function (array $o) use ($pdo, $r) { return $o + ['cancel' => false, 'usage' => ai_ag_usage($pdo, $r)]; };
    $late = $r['active_s'] > $lim['max_minutes'] * 60 ? ['limit' => 'max_minutes', 'error' => 'Limite atingido: ' . $lim['max_minutes'] . ' ' . AI_AG_LIMITS['max_minutes'][3]] : null;
    switch ($op) {
    case 'start': {
        if ($r['status'] !== 'running') ai_ag_set($pdo, $rid, ['status' => 'running']);
        $notes = array_column($pdo->query("SELECT note FROM aiimg_ag_plans WHERE run_id=$rid AND status='rejected' AND note IS NOT NULL ORDER BY rev")->fetchAll(PDO::FETCH_ASSOC), 'note');
        return $out(['run' => $r['uuid'], 'instruction' => $r['instruction'], 'feedback' => $notes, 'history' => ai_ag_history($pdo, $r), 'classes' => array_map(fn($k, $n) => ['id' => $k, 'name' => $n, 'prompt' => $cfg['prompts'][$k] ?? null], array_keys($classes ?? []), array_values($classes ?? [])),
                     'tools' => ai_ag_tools_public($tools), 'limits' => $lim, 'planner' => $cfg['planner'], 'approve' => $cfg['approve'], 'has_index' => !empty($cfg['index_version_id']), 'has_vlm' => !empty($cfg['vlm']), 'plan' => $planPub($last),
                     'checkpoint' => $r['checkpoint_json'] ? json_decode($r['checkpoint_json'], true) : null]);
    }
    case 'plan': {
        [$plan, $errs] = ai_ag_check_plan($in['plan'] ?? null, $tools, $classes, function (int $rv, string $s) use ($pdo, $rid) {
            $c = ai_pj_row($pdo, "SELECT tool FROM aiimg_ag_calls WHERE run_id=? AND plan_rev=? AND step=? AND status='done'", [$rid, $rv, $s]);
            return $c ? (AI_AG_TOOLS[$c['tool']]['out'] ?? null) : null;
        });
        if (!$errs) {   // um plano que não cabe nos limites recusa-se já, antes de gastar GPU
            $u = ai_ag_usage($pdo, $r); $nj = 0;
            foreach ($plan['steps'] as $s) $nj += !empty(AI_AG_TOOLS[$s['tool']]['job']) ? ($s['tool'] === 'dino_index' ? 2 : 1) : 0;
            foreach (['max_calls' => count($plan['steps']), 'max_jobs' => $nj] as $k => $n)
                if ($u[$k] + $n > $lim[$k]) $errs[] = 'o plano não cabe no limite de ' . AI_AG_LIMITS[$k][3] . " ({$u[$k]} + $n > {$lim[$k]})";
        }
        if ($errs) return $out(['errors' => $errs]);
        $js = ai_ds_json($plan); $sha = hash('sha256', $js);
        if ($last && $last['sha'] === $sha && in_array($last['status'], ['pending', 'approved'], true)) return $out(['plan' => $planPub($last)]);   // pedido repetido
        if ($last && $last['status'] === 'pending') ai_pj_fail(409, 'Já há um plano à espera de decisão');
        if ($late) return $out($late);
        if (ai_ag_usage($pdo, $r)['max_iterations'] >= $lim['max_iterations'] || ($last && (int)$last['rev'] >= 25)) return $out(['limit' => 'max_iterations', 'error' => 'Limite atingido: ' . $lim['max_iterations'] . ' ' . AI_AG_LIMITS['max_iterations'][3]]);
        $est = ai_ag_estimate($x, $plan);
        $auto = $cfg['approve'] === 'auto' && !$est['confirm'];   // publicar, treinar e tarefas pesadas nunca se aprovam sozinhas
        $rev = $last ? (int)$last['rev'] + 1 : 1;
        $pdo->prepare("INSERT INTO aiimg_ag_plans (run_id, rev, status, planner, plan_json, sha, decided_at, created_at) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$rid, $rev, $auto ? 'approved' : 'pending', ($in['planner'] ?? '') === 'vlm' && $cfg['vlm'] ? mb_substr("vlm:{$cfg['vlm']['id']} {$cfg['vlm']['version']}", 0, 80) : 'rules', $js, $sha, $auto ? ai_pj_now() : null, ai_pj_now()]);
        ai_ag_save_estimate($pdo, $rid, $rev, $est);
        if (!$auto) ai_ag_set($pdo, $rid, ['status' => 'awaiting']);
        ai_ag_event($pdo, $rid, 'info', 'plan', "Plano $rev com " . count($plan['steps']) . ' passos: ' . ($auto ? 'aprovação automática' : 'à espera de aprovação'));
        return $out(['plan' => $planPub(ai_pj_row($pdo, "SELECT * FROM aiimg_ag_plans WHERE run_id=? AND rev=?", [$rid, $rev]))]);
    }
    case 'think': {   // o plano escrito por um VLM/LLM local: também é uma tarefa do Job Manager
        if (empty($cfg['vlm'])) ai_pj_fail(422, 'Sem VLM configurado para planear');
        $p = (string)($in['prompt'] ?? '');
        if ($p === '' || strlen($p) > 32768 || !mb_check_encoding($p, 'UTF-8')) ai_pj_fail(422, 'prompt: 1 a 32 KB');
        $rev = ($last ? (int)$last['rev'] : 0) + 1; $n = max(1, min(3, (int)($in['n'] ?? 1)));
        if ($late) return $out($late);
        return $out(ai_ag_call($x, $rev, "think$n", 'planner', ['prompt_sha256' => hash('sha256', $p)], function () use ($x, $p) {
            $j = ai_ag_vlm_job($x, 'planear', ['mode' => 'think'], [['id' => 'plan', 'text' => $p]], []);
            return ['status' => 'queued', 'job_uuid' => $j['job_uuid'], 'data' => ['vlm' => $j['prefix']]];
        }));
    }
    case 'tool': {
        if (!$last || $last['status'] !== 'approved') ai_pj_fail(409, 'Sem plano aprovado');
        $step = (string)($in['step'] ?? '');
        $s = null;
        foreach (json_decode($last['plan_json'], true)['steps'] as $p) if ($p['id'] === $step) $s = $p;
        if (!$s) ai_pj_fail(403, 'Esse passo não faz parte do plano aprovado');
        $old = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_calls WHERE run_id=? AND plan_rev=? AND step=?", [$rid, $last['rev'], $step]);
        if ($old && in_array($old['status'], ['done', 'cancelled'], true)) return $out(['call' => ai_ag_call_public($old)]);
        if (!in_array($s['tool'], $tools, true) && !($old && $s['tool'] === 'publish_dataset')) return $out(['failed' => true, 'error' => "Já não há autorização para {$s['tool']}"]);
        if ($late && !$old) return $out($late);
        return $out(ai_ag_call($x, (int)$last['rev'], $step, $s['tool'], $s['args']));
    }
    case 'checkpoint': {
        $js = ai_ds_json($in['state'] ?? null);
        if (!is_array($in['state'] ?? null) || strlen($js) > AI_AG_CKPT_MAX) ai_pj_fail(422, 'checkpoint: objecto até 256 KB');
        ai_ag_set($pdo, $rid, ['checkpoint_json' => $js, 'node' => ai_pj_text($in['node'] ?? '', 24)]);
        return $out(['ok' => true]);
    }
    case 'log': {
        $n = (int)ai_pj_row($pdo, "SELECT COUNT(*) AS n FROM aiimg_ag_events WHERE run_id=?", [$rid])['n'];
        foreach (array_slice(is_array($in['events'] ?? null) ? array_values($in['events']) : [], 0, 200) as $e) {
            if (!is_array($e) || $n++ >= AI_AG_MAX_EVENTS) continue;
            ai_ag_event($pdo, $rid, in_array($e['level'] ?? '', ['info', 'warn', 'error'], true) ? $e['level'] : 'info', ai_pj_text($e['kind'] ?? 'log', 20) ?: 'log', (string)($e['message'] ?? ''), is_array($e['data'] ?? null) ? $e['data'] : null);
        }
        return $out(['ok' => true]);
    }
    case 'finish': {
        $st = in_array($in['status'] ?? '', ['done', 'partial', 'failed'], true) ? $in['status'] : 'failed';
        ai_ag_set($pdo, $rid, ['status' => $st, 'summary' => ai_pj_text($in['summary'] ?? '', 4000, true), 'error' => $st === 'done' ? null : (ai_pj_text($in['error'] ?? '', 600) ?: null), 'ended_at' => ai_pj_now()]);
        ai_ag_event($pdo, $rid, $st === 'failed' ? 'error' : 'info', 'finish', "Execução terminada: $st");
        ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'agentic.finish', 'run:' . $r['uuid'], ['status' => $st] + ai_ag_usage($pdo, $r));
        return $out(['ok' => true]);
    }
    }
    ai_pj_fail(422, 'Operação desconhecida');
    return [];
}

// ───────────────────────── API do browser ─────────────────────────
function ai_ag_public(PDO $pdo, array $r, array $names): array {
    return ['uuid' => $r['uuid'], 'name' => $r['name'], 'project_id' => (int)$r['project_id'], 'dataset_id' => (int)$r['dataset_id'], 'version_id' => (int)$r['version_id'], 'instruction' => $r['instruction'], 'status' => $r['status'],
            'node' => $r['node'], 'job_uuid' => $r['job_uuid'], 'config' => json_decode($r['config_json'], true), 'limits' => json_decode($r['limits_json'], true), 'usage' => ai_ag_usage($pdo, $r), 'summary' => $r['summary'], 'error' => $r['error'],
            'has_checkpoint' => $r['checkpoint_json'] !== null, 'created_by' => $names[$r['created_by']] ?? null, 'created_at' => $r['created_at'], 'ended_at' => $r['ended_at']];
}
// O motor morreu sem avisar (tarefa falhada, cancelada em Jobs, …)? A execução fica «falhada» e pode retomar-se do checkpoint.
function ai_ag_sync(PDO $pdo, array $r, array $deps): array {
    if (!in_array($r['status'], ['queued', 'running'], true) || !$r['job_uuid'] || empty($deps['job_status'])) return $r;
    $done = ai_emb_done(($deps['job_status'])($r['job_uuid']));
    if ($done === null) return $r;
    ai_ag_set($pdo, (int)$r['id'], ['status' => 'failed', 'error' => $done ? 'O motor terminou sem concluir a execução' : 'A tarefa do motor não terminou com sucesso (ver Jobs)', 'ended_at' => ai_pj_now()]);
    return ai_pj_row($pdo, "SELECT * FROM aiimg_ag_runs WHERE id=?", [$r['id']]);
}
// ───────────────────────── recursos e confirmações ─────────────────────────
const AI_AG_CONFIRM = ['publish' => 'publicar a versão do dataset', 'train' => 'lançar um treino', 'heavy' => 'tarefa com elevado consumo de recursos'];
// Pacotes de treino (kind train) instalados nos servidores que a pessoa pode usar → [id do plugin => plugin]
function ai_ag_trainers(PDO $pdo, int $uid, bool $adm): array {
    $o = [];
    foreach (ai_ag_servers($pdo, $uid, $adm) as $s) foreach ($s['plugins'] as $id => $p) if (($p['kind'] ?? '') === 'train' && empty($p['unavailable'])) $o[$id] = $o[$id] ?? $p;
    return $o;
}
function ai_ag_servers(PDO $pdo, int $uid, bool $adm): array {
    $o = [];
    foreach ($pdo->query("SELECT * FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $s) {
        if (!$adm && (int)$s['owner_id'] !== $uid) continue;   // a mesma regra do Job Manager
        $m = json_decode((string)($s['metrics_json'] ?? ''), true);
        $o[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'plugins' => array_column((json_decode((string)$s['runtime_json'], true) ?: [])['plugins'] ?? [], null, 'id'),
                'gpus' => is_array($m['gpus'] ?? null) ? array_map(fn($g) => (int)($g['mem_total'] ?? 0), $m['gpus']) : null];
    }
    return $o;
}
// Quanto custa um plano, antes de o aprovar: por passo, tarefas, imagens (limite superior), GPU e servidores capazes. A VRAM é a do passo maior: nunca se soma.
function ai_ag_estimate(array $x, array $plan): array {
    ['pdo' => $pdo, 'cfg' => $cfg, 'lim' => $lim, 'S' => $S, 'run' => $run] = $x;
    $srv = ai_ag_servers($pdo, $x['uid'], $x['adm']);
    if ($cfg['server_id']) $srv = array_values(array_filter($srv, fn($s) => $s['id'] === (int)$cfg['server_id']));
    $all = ai_md_count($pdo, $S);
    $n = []; $steps = []; $tot = ['jobs' => 0, 'image_ops' => 0, 'vram_mb' => 0]; $cf = []; $none = [];
    $plug = ['detect' => AI_GD_PKG . '.batch', 'segment' => AI_SAM_PKG . '.batch', 'vlm' => AI_AG_VLM_PKG . '.batch', 'embed' => AI_EMB_PKG . '.embed', 'index' => AI_EMB_PKG . '.analyze'];
    foreach ($plan['steps'] as $s) {
        $a = (array)$s['args']; $t = $s['tool']; $spec = AI_AG_TOOLS[$t];
        $in = 0;
        foreach (['images', 'from'] as $k) foreach ((array)($a[$k] ?? []) as $ref) {
            if (isset($n[substr($ref, 1)])) $in = max($in, $n[substr($ref, 1)]);
            elseif (preg_match('/^\$r(\d+)\.(s\d+)$/D', $ref, $m) && ($c = ai_pj_row($pdo, "SELECT shas_json FROM aiimg_ag_calls WHERE run_id=? AND plan_rev=? AND step=?", [$run['id'], (int)$m[1], $m[2]]))) $in = max($in, count(json_decode((string)$c['shas_json'], true) ?: []));
        }
        $img = $in; $ops = 0;
        switch ($t) {
        case 'dataset_info': case 'publish_dataset': $img = $all; break;
        case 'dataset_query':
            [$fw, $args] = ai_ex_from($pdo, $S, array_intersect_key($a, ['q' => 1, 'split' => 1, 'classes' => 1, 'annotated' => 1]), $x['uid'], $x['adm']);
            $st = $pdo->prepare("SELECT COUNT(DISTINCT i.sha256) FROM $fw"); $st->execute($args);
            $img = min((int)$st->fetchColumn(), $a['limit'] ?? $lim['max_images'], $lim['max_images']); break;
        case 'previous_images': $img = min(count(ai_ag_previous($pdo, $run, (int)$S['id'])), $a['limit'] ?? $lim['max_images'], $lim['max_images']); break;
        case 'dino_index': $img = $ops = $all; break;
        case 'similar_search': $ops = min(20, $in); $img = min($all, $a['k'] ?? 50); break;
        case 'train': $img = $ops = array_sum(ai_ag_train_counts($pdo, (int)$S['id'])); break;
        case 'detect': case 'segment': case 'vlm_filter': case 'vlm_classify': case 'vlm_verify': $ops = $in; break;
        }
        $n[$s['id']] = $img;
        $e = ['id' => $s['id'], 'tool' => $t, 'images' => $img, 'jobs' => empty($spec['job']) ? 0 : ($t === 'dino_index' ? 2 : 1), 'image_ops' => $ops];
        if ($e['jobs']) {
            $need = $spec['need']; $pid = $need === 'train' ? $cfg['train']['id'] : $plug[$need];
            $vram = 0;
            if (isset($cfg[$need]['version']) && ($v = ai_mr_version($pdo, $cfg[$need]['id'], $cfg[$need]['version']))) { $vram = (int)((json_decode($v['manifest'], true) ?: [])['requirements']['vram_mb'] ?? 0); $e['model'] = $cfg[$need]['id']; }
            if ($need === 'train') { $e['model'] = $pid; $vram = (int)max(array_merge([0], array_map(fn($q) => (int)($q['plugins'][$pid]['resources']['vram_mb'] ?? 0), $srv))); }
            $e['vram_mb'] = $vram;
            $can = array_filter($srv, fn($q) => isset($q['plugins'][$pid]) && empty($q['plugins'][$pid]['unavailable']) && (!$vram || $q['gpus'] === null || array_filter($q['gpus'], fn($g) => $g >= $vram)));
            $e['servers'] = array_values(array_column($can, 'name'));
            if (!$can) $none[] = $s['id'];
            $tot['jobs'] += $e['jobs']; $tot['image_ops'] += $ops; $tot['vram_mb'] = max($tot['vram_mb'], $vram);
        }
        if ($t === 'publish_dataset') $cf[] = ['code' => 'publish', 'msg' => "Publicar «{$S['name']}» ($all imagens): a versão fica imutável e não se pode desfazer"];
        if ($t === 'train') $cf[] = ['code' => 'train', 'msg' => "Treinar com {$e['model']} em $img imagens: pode ocupar uma GPU durante horas"];
        $steps[] = $e;
    }
    if ($tot['image_ops'] >= AI_AG_HEAVY['image_ops'] || $tot['jobs'] >= AI_AG_HEAVY['jobs']) $cf[] = ['code' => 'heavy', 'msg' => "Até {$tot['image_ops']} imagens a passar por modelos, em {$tot['jobs']} tarefas"];
    return ['steps' => $steps, 'total' => $tot, 'confirm' => $cf, 'without_server' => $none];
}
function ai_ag_save_estimate(PDO $pdo, int $rid, int $rev, array $est): void {
    $pdo->prepare("INSERT INTO aiimg_ag_estimates (run_id, rev, est_json) VALUES (?,?,?)")->execute([$rid, $rev, ai_ds_json($est)]);
}
// O que este plano pede para confirmar foi mesmo confirmado por quem aprova? → códigos confirmados
function ai_ag_confirm(PDO $pdo, array $r, array $S, int $rev, $given, int $uid): array {
    $e = ai_pj_row($pdo, "SELECT est_json FROM aiimg_ag_estimates WHERE run_id=? AND rev=?", [$r['id'], $rev]);
    $need = $e ? (json_decode($e['est_json'], true)['confirm'] ?? []) : [];
    $given = is_array($given) ? $given : [];
    if ($miss = array_filter($need, fn($c) => !in_array($c['code'], $given, true))) ai_pj_fail(409, 'Este plano precisa de confirmação explícita: ' . implode('; ', array_column($miss, 'msg')));
    $codes = array_values(array_unique(array_column($need, 'code')));
    if (in_array('publish', $codes, true)) ai_md_need($pdo, $S, 'publish', $uid, 'agentic.publish');
    return $codes;
}

// ───────────────────────── conversas ─────────────────────────
function ai_ag_chat_of(PDO $pdo, int $rid): ?array {
    return ai_pj_row($pdo, "SELECT c.*, m.id AS msg_id FROM aiimg_ag_msgs m JOIN aiimg_ag_chats c ON c.id=m.chat_id WHERE m.run_id=? AND m.kind='ask' LIMIT 1", [$rid]) ?: null;
}
function ai_ag_msg(PDO $pdo, array $run, int $uid, string $kind, string $text, ?int $chat = null): void {   // ask | fix | event; execuções sem conversa não guardam mensagens
    $chat = $chat ?? (ai_ag_chat_of($pdo, (int)$run['id'])['id'] ?? null);
    if (!$chat) return;
    $pdo->prepare("INSERT INTO aiimg_ag_msgs (chat_id, run_id, kind, text, user_id, created_at) VALUES (?,?,?,?,?,?)")->execute([$chat, $run['id'], $kind, $text, $uid, ai_pj_now()]);
    $pdo->prepare("UPDATE aiimg_ag_chats SET updated_at=? WHERE id=?")->execute([ai_pj_now(), $chat]);
}
function ai_ag_earlier(PDO $pdo, array $run): array {   // execuções anteriores da mesma conversa, da mais recente para a mais antiga
    if (!($c = ai_ag_chat_of($pdo, (int)$run['id']))) return [];
    $st = $pdo->prepare("SELECT r.* FROM aiimg_ag_msgs m JOIN aiimg_ag_runs r ON r.id=m.run_id WHERE m.chat_id=? AND m.kind='ask' AND r.id<? ORDER BY r.id DESC LIMIT 8");
    $st->execute([$c['id'], $run['id']]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function ai_ag_history(PDO $pdo, array $run): array {
    $o = [];
    foreach (array_reverse(ai_ag_earlier($pdo, $run)) as $r) {
        $st = $pdo->prepare("SELECT note FROM aiimg_ag_plans WHERE run_id=? AND status='rejected' AND note IS NOT NULL ORDER BY rev"); $st->execute([$r['id']]);
        $o[] = ['instruction' => mb_substr($r['instruction'], 0, 1000), 'feedback' => array_map(fn($n) => mb_substr($n, 0, 500), $st->fetchAll(PDO::FETCH_COLUMN)), 'status' => $r['status'], 'summary' => mb_substr((string)strtok((string)$r['summary'], "\n"), 0, 300)];
    }
    return $o;
}
function ai_ag_in_version(PDO $pdo, int $vid, array $shas): array {   // mantém a ordem
    $in = [];
    foreach (array_chunk($shas, 400) as $ch) {
        $st = $pdo->prepare('SELECT DISTINCT i.sha256 FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND i.sha256 IN (' . ai_wf_in($ch) . ')');
        $st->execute(array_merge([$vid], $ch));
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $s) $in[$s] = 1;
    }
    return array_values(array_filter($shas, fn($s) => isset($in[$s])));
}
// Imagens do último resultado da conversa que ainda pertencem a esta versão
function ai_ag_previous(PDO $pdo, array $run, int $vid): array {
    foreach (ai_ag_earlier($pdo, $run) as $r) {
        $c = ai_pj_row($pdo, "SELECT shas_json FROM aiimg_ag_calls WHERE run_id=? AND status='done' AND shas_json IS NOT NULL AND shas_json<>'[]' ORDER BY id DESC LIMIT 1", [$r['id']]);
        if ($c) return ai_ag_in_version($pdo, $vid, json_decode($c['shas_json'], true) ?: []);
    }
    return [];
}
function ai_ag_chat(PDO $pdo, string $uuid, int $uid, bool $isAdmin): array {   // [conversa, âmbito]: vê-a quem vê o dataset em que começou
    $c = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_chats WHERE uuid=?", [$uuid]);
    if (!$c) ai_pj_fail(404, 'Conversa não encontrada');
    try { return [$c, ai_md_scope($pdo, ['version_id' => (int)$c['version_id']], $uid, $isAdmin)]; }
    catch (AiPjError $e) { ai_pj_fail(404, 'Conversa não encontrada'); }
    return [];
}
function ai_ag_chat_public(PDO $pdo, array $c, array $names): array {
    $l = ai_pj_row($pdo, "SELECT r.status, d.name FROM aiimg_ag_msgs m JOIN aiimg_ag_runs r ON r.id=m.run_id LEFT JOIN aiimg_datasets d ON d.id=r.dataset_id WHERE m.chat_id=? AND m.kind='ask' ORDER BY m.id DESC LIMIT 1", [$c['id']]);
    return ['uuid' => $c['uuid'], 'title' => $c['title'], 'project_id' => (int)$c['project_id'], 'dataset_id' => (int)$c['dataset_id'], 'version_id' => (int)$c['version_id'], 'archived' => (bool)(int)$c['archived'], 'status' => $l['status'] ?? null, 'dataset' => $l['name'] ?? null,
            'created_by' => $names[$c['created_by']] ?? null, 'created_at' => $c['created_at'], 'updated_at' => $c['updated_at']];
}

// ───────────────────────── agrupar e treinar ─────────────────────────
function ai_ag_index_id(array $x, int $rev, array $a): int {
    $ix = isset($a['index']) ? (int)(json_decode((string)ai_ag_ref_call($x, $rev, $a['index'])['result_json'], true)['index_version_id'] ?? 0) : (int)($x['cfg']['index_version_id'] ?? 0);
    if (!$ix) ai_pj_fail(422, 'Sem índice de semelhança: escolhe um na configuração ou usa dino_index antes');
    return $ix;
}
function ai_ag_train_counts(PDO $pdo, int $vid): array {
    $st = $pdo->prepare("SELECT split, COUNT(*) AS n FROM aiimg_ds_members WHERE version_id=? AND split IN ('train','val') GROUP BY split"); $st->execute([$vid]);
    return array_map('intval', array_column($st->fetchAll(PDO::FETCH_ASSOC), 'n', 'split')) + ['train' => 0, 'val' => 0];
}
// Treino: tarefa do Job Manager com o pacote de treino escolhido. Recebe só o conjunto de treino e o de validação (o de teste nunca sai do PK) e as
// anotações validadas. O passo termina ao lançar a tarefa: um treino pode durar mais do que o motor; o estado vê-se na conversa e em Jobs.
// Contrato (pktrain-request/1): entradas pedido/{spec.json, annotations.jsonl} e imagens (manifesto); saída out/result.json {"metrics": {nome: número}} e o que o pacote quiser.
function ai_ag_train(array $x, array $call, array $a): array {
    ['pdo' => $pdo, 'S' => $S, 'deps' => $deps, 'cfg' => $cfg, 'classes' => $classes] = $x;
    $vid = (int)$S['id']; $v = $S['c']['v'];
    if ($v['status'] !== 'published') ai_pj_fail(422, 'Treina-se com uma versão publicada (imutável): publica primeiro esta versão');
    $n = ai_ag_train_counts($pdo, $vid);
    if (!$n['train'] || !$n['val']) ai_pj_fail(422, 'A versão precisa de imagens de treino e de validação: divide-a em Datasets antes de publicar');
    $plug = ai_ag_trainers($pdo, $x['uid'], $x['adm'])[$cfg['train']['id']] ?? null;
    if (!$plug) ai_pj_fail(422, 'O pacote de treino já não está instalado em nenhum dos teus servidores');
    if (empty($deps['store']['put']) || empty($deps['job'])) ai_pj_fail(409, 'Armazenamento (MinIO) ou Job Manager indisponível');
    $st = $pdo->prepare("SELECT i.*, m.split FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND m.split IN ('train','val') ORDER BY m.item_id"); $st->execute([$vid]);
    $mf = ''; $split = [];
    while ($i = $st->fetch(PDO::FETCH_ASSOC)) { $mf .= ai_ds_manifest_line($i); $split[$i['sha256']] = $i['split']; }
    $an = ''; $boxes = 0;
    foreach (array_chunk(array_keys($split), 400) as $ch) foreach (ai_cov_lines($pdo, $S['c'], ['validated'], true, array_map('strval', $ch)) as [$sha, $doc]) if (!empty($doc['annotations']) && isset($split[$sha])) {
        $an .= ai_ds_json(['sha256' => $sha, 'split' => $split[$sha]] + $doc) . "\n"; $boxes += count($doc['annotations']);
    }
    if (!$boxes) ai_pj_fail(422, 'Nenhuma anotação validada no treino e na validação: as propostas por validar não servem para treinar');
    $u = ai_io_uuid(); $pre = "agentic/{$x['run']['uuid']}/$u";
    ai_emb_put($deps, 'ai-derived', "$pre/request/spec.json", ai_ds_json(['format' => 'pktrain-request/1', 'run' => $u, 'dataset' => ['id' => (int)$S['dataset_id'], 'version_id' => $vid, 'number' => (int)$v['number'], 'manifest_sha256' => $v['manifest_sha256']],
        'classes' => array_map(fn($k, $c) => ['id' => $k, 'name' => $c], array_keys($classes ?? []), array_values($classes ?? [])), 'images' => $n, 'annotations' => $boxes, 'test_excluded' => true]), 'application/json');
    ai_emb_put($deps, 'ai-derived', "$pre/request/annotations.jsonl", $an, 'application/x-ndjson');
    ai_emb_put($deps, 'ai-datasets', "$pre/train-val.jsonl", $mf, 'application/x-ndjson');
    ($deps['job'])(['uuid' => $u, 'type' => $cfg['train']['id'], 'name' => mb_substr('Treino: ' . $x['run']['name'], 0, 80), 'params' => (object)(isset($a['epochs'], $plug['params']['epochs']) ? ['epochs' => $a['epochs']] : []),
        'inputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/request/", 'name' => 'pedido'], ['kind' => 's3', 'ref' => "ai-datasets/$pre/train-val.jsonl", 'name' => 'imagens']], 'outputs' => [['kind' => 's3', 'ref' => "ai-derived/$pre/out/", 'name' => 'modelo']],
        'server_id' => $cfg['server_id'] ?: null, 'category' => 'training', 'timeout' => 604800]);
    return ['status' => 'done', 'job_uuid' => $u, 'data' => ['train' => "$pre/out"], 'result' => ['launched' => true, 'images' => $n, 'annotations' => $boxes] + (isset($a['epochs']) && !isset($plug['params']['epochs']) ? ['ignored' => 'epochs: o pacote não aceita este parâmetro'] : [])];
}
// Chamadas com o estado da tarefa no servidor: progresso das que correm e, nos treinos, as métricas no fim
function ai_ag_calls_live(array $run, array $calls, array $deps): array {
    $live = array_values(array_filter(array_map(fn($c) => $c['job_uuid'] && (in_array($c['status'], ['queued', 'running'], true) || $c['tool'] === 'train') ? $c['job_uuid'] : null, $calls)));
    $ji = $live && !empty($deps['job_info']) ? ($deps['job_info'])($live) : [];
    return array_map(function ($c) use ($deps, $ji, $live) {
        $o = ai_ag_call_public($c) + ['has_items' => $c['shas_json'] !== null && $c['shas_json'] !== '[]'];
        if (!in_array($c['job_uuid'], $live, true)) return $o;
        $o['job'] = $ji[$c['job_uuid']] ?? ['status' => !empty($deps['job_status']) ? ($deps['job_status'])($c['job_uuid']) : null];
        if ($c['tool'] === 'train' && $o['job']['status'] === 'completed') {
            $m = ai_emb_get_json($deps, json_decode((string)$c['data_json'], true)['train'] . '/result.json')['metrics'] ?? null;
            $o['metrics'] = (object)array_slice(array_filter(is_array($m) ? $m : [], fn($v) => is_int($v) || is_float($v)), 0, 20, true);
        }
        return $o;
    }, $calls);
}
// Repetir a partir de um passo, com outros argumentos se for preciso: plano novo só com ele e o que depende dele; o resto reaproveita-se por referência ($rN.sM)
function ai_ag_repeat_plan(array $plan, int $rev, string $step, array $args): ?array {
    $ids = []; $out = [];
    $ref = function ($v) use (&$ids, $rev) { return is_string($v) && preg_match('/^\$(s\d+)$/D', $v, $m) ? (isset($ids[$m[1]]) ? '$' . $ids[$m[1]] : "\$r$rev.{$m[1]}") : $v; };
    foreach ($plan['steps'] as $s) {
        $refs = [];
        foreach (['images', 'from', 'index'] as $k) foreach ((array)($s['args'][$k] ?? []) as $v) if (is_string($v)) $refs[] = substr($v, 1);
        if ($s['id'] !== $step && !array_intersect($refs, array_keys($ids))) continue;
        $a = $s['id'] === $step ? array_filter($args + $s['args'], fn($v) => $v !== null) : $s['args'];
        foreach (['images', 'from', 'index'] as $k) if (isset($a[$k])) $a[$k] = is_array($a[$k]) ? array_map($ref, $a[$k]) : $ref($a[$k]);
        $ids[$s['id']] = 's' . (count($out) + 1);
        $out[] = ['id' => $ids[$s['id']], 'tool' => $s['tool'], 'args' => $a, 'why' => $s['id'] === $step ? "repetir $step do plano $rev a pedido de uma pessoa" : ($s['why'] ?? '')];
    }
    return $out ? ['summary' => "Repetir a partir de $step do plano $rev.", 'steps' => $out] : null;
}
// Imagens de um passo com o que se encontrou nelas: propostas gravadas (com a revisão actual, para decidir) ou candidatas ainda não gravadas
function ai_ag_items(PDO $pdo, array $r, array $S, array $call, array $P, array $x): array {
    $did = (int)$S['dataset_id']; $data = json_decode((string)$call['data_json'], true) ?: [];
    $all = json_decode((string)$call['shas_json'], true) ?: [];
    $lim = max(1, min(60, (int)($P['limit'] ?? 24))); $pg = max(0, (int)($P['page'] ?? 0));
    $anns = []; $dims = [];
    if ($call['tool'] === 'propose') {
        $st = $pdo->prepare("SELECT p.image_sha256 AS s, a.uid, a.revision, a.status, a.origin, a.data_json, p.model, p.confidence FROM aiimg_ag_anns p JOIN aiimg_annotations a ON a.dataset_id=p.dataset_id AND a.image_sha256=p.image_sha256 AND a.uid=p.ann_uid AND a.is_current=1 WHERE p.call_id=? ORDER BY p.id");
        $st->execute([$call['id']]);
        $cnt = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $d = json_decode($p['data_json'], true) ?: [];
            $k = $p['status'] === 'pending' && $p['origin'] === 'human' ? 'accepted' : $p['status'];   // aceite por quem só anota: fica humana, por validar
            $cnt[$k] = ($cnt[$k] ?? 0) + 1;
            $anns[$p['s']][] = ['id' => $p['uid'], 'revision' => (int)$p['revision'], 'status' => $k, 'type' => $d['type'] ?? null, 'class_id' => $d['class']['id'] ?? null, 'box' => ai_wf_bbox($d), 'model' => $p['model'], 'confidence' => $p['confidence'] !== null ? (float)$p['confidence'] : null];
        }
        if (!empty($P['pending'])) $all = array_values(array_filter($all, fn($s) => array_filter($anns[$s] ?? [], fn($a) => $a['status'] === 'pending')));
    }
    $shas = array_slice($all, $pg * $lim, $lim);
    if (isset($data['cand']) && $shas) {
        $want = array_flip($shas); $left = count($shas);
        foreach ($data['cand']['shards'] as $sh) {
            if ($left <= 0) break;
            ai_ag_cand_docs($x, $data['cand'], $sh, function ($sha, $dim, $as) use (&$anns, &$dims, &$left, $want) {
                if (!isset($want[$sha])) return;
                $dims[$sha] = $dim; $left--;
                $anns[$sha] = array_map(fn($a) => ['id' => $a['id'], 'status' => 'candidate', 'type' => $a['type'], 'class_id' => $a['class']['id'], 'box' => ai_wf_bbox($a), 'confidence' => $a['confidence'] ?? null], array_slice($as, 0, 100));
            });
        }
    }
    $items = [];
    if ($shas) {
        $st = $pdo->prepare('SELECT sha256, MIN(name) AS name FROM aiimg_items WHERE sha256 IN (' . ai_wf_in($shas) . ') GROUP BY sha256'); $st->execute($shas);
        $nm = array_column($st->fetchAll(PDO::FETCH_ASSOC), 'name', 'sha256');
        $st = $pdo->prepare('SELECT * FROM aiimg_an_images WHERE sha256 IN (' . ai_wf_in($shas) . ')'); $st->execute($shas);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) $dims[$i['sha256']] = [(int)$i['width'], (int)$i['height']];
        $st = $pdo->prepare('SELECT i.id, i.sha256, i.size, i.name, i.collection_id, m.split FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND i.sha256 IN (' . ai_wf_in($shas) . ') ORDER BY i.id');
        $st->execute(array_merge([$S['id']], $shas));
        $im = array_column($st->fetchAll(PDO::FETCH_ASSOC), null, 'sha256');
        $pub = $im ? array_column(ai_md_items_public($pdo, $S, array_values($im), $x['deps'], ['thumb', 'meta']), null, 'sha256') : [];
        foreach ($shas as $s) $items[] = ['sha256' => $s, 'name' => $nm[$s] ?? '', 'dims' => $dims[$s] ?? null, 'v' => $pub[$s]['v'] ?? null, 'anns' => $anns[$s] ?? []];
    }
    return ['total' => count($all), 'page' => $pg, 'limit' => $lim, 'items' => $items, 'groups' => $data['groups'] ?? null, 'counts' => (object)($cnt ?? []), 'kind' => $call['tool'] === 'propose' ? 'proposals' : (isset($data['cand']) ? 'candidates' : 'images')];
}

// Cria uma execução e lança o motor. $strict: pedido directo do Agentic Labeling (precisa de ontologia, anotação e modelos); numa conversa basta poder executar
function ai_ag_new_run(PDO $pdo, array $P, int $uid, bool $isAdmin, array $deps, bool $strict): array {
    $now = ai_pj_now();
    $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
    if (ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'O agente grava propostas numa versão de dataset (os agregados anotam-se nas versões de origem)');
    ai_md_need($pdo, $S, 'run', $uid, 'ag_create');
    if ($strict) ai_md_need($pdo, $S, 'annotate', $uid, 'ag_create');
    $c = ai_ds_ctx($pdo, (int)$S['dataset_id'], $uid, $isAdmin);
    $classes = ai_an_classes($c['d']);
    if (!$classes && $strict) ai_pj_fail(422, 'O dataset precisa de uma ontologia com classes');
    $txt = ai_pj_text($P['instruction'] ?? '', 4000, true);
    if (mb_strlen($txt) < 3) ai_pj_fail(422, 'instruction: diz o que o agente deve fazer');
    $k = is_array($P['config'] ?? null) ? $P['config'] : [];
    $cfg = [];
    foreach (['detect' => 'ai_gd_model', 'segment' => 'ai_sam_model', 'embed' => 'ai_emb_model', 'vlm' => 'ai_ag_vlm_model'] as $m => $fn) {
        $cfg[$m] = null;
        if (empty($k[$m])) continue;
        $mid = (string)($k[$m]['id'] ?? ''); $ver = (string)($k[$m]['version'] ?? '');
        $fn($pdo, $mid, $ver);
        $cfg[$m] = ['id' => $mid, 'version' => $ver];
    }
    $cfg['index_version_id'] = null;
    if (!empty($k['index_version_id'])) $cfg['index_version_id'] = (int)ai_emb_version_for($pdo, (int)$k['index_version_id'], $uid, $isAdmin, $deps)['id'];
    $cfg['train'] = null;
    if (!empty($k['train'])) {
        $tid = (string)(is_array($k['train']) ? ($k['train']['id'] ?? '') : $k['train']);
        if (!isset(ai_ag_trainers($pdo, $uid, $isAdmin)[$tid])) ai_pj_fail(422, 'Esse pacote de treino não está instalado em nenhum dos teus servidores');
        $cfg['train'] = ['id' => $tid];
    }
    $cfg['prompts'] = [];
    foreach (is_array($k['prompts'] ?? null) ? $k['prompts'] : [] as $cid => $t) {
        if (trim((string)$t) === '') continue;
        $cfg['prompts'][(int)$cid] = ai_gd_clean_prompts([['text' => $t, 'class_id' => (int)$cid]], $classes ?? [])[0]['text'];
    }
    $want = is_array($k['tools'] ?? null) ? $k['tools'] : array_keys(AI_AG_TOOLS);
    if (array_filter($want, fn($t) => !is_string($t) || !isset(AI_AG_TOOLS[$t]))) ai_pj_fail(422, 'tools: ferramenta desconhecida');
    $cfg['tools'] = array_values(array_unique($want));
    foreach (['planner' => ['auto', 'rules', 'vlm'], 'engine' => ['builtin', 'langgraph'], 'approve' => ['plan', 'auto']] as $f => $vals) {
        $cfg[$f] = $k[$f] ?? $vals[0];
        if (!in_array($cfg[$f], $vals, true)) ai_pj_fail(422, "$f: " . implode(', ', $vals));
    }
    if ($cfg['planner'] === 'vlm' && !$cfg['vlm']) ai_pj_fail(422, 'O planeamento por VLM precisa de um VLM escolhido');
    $cfg['server_id'] = !empty($k['server_id']) ? (int)$k['server_id'] : null;
    $lim = ai_ag_limits($P['limits'] ?? []);
    if ($strict && !array_intersect(ai_ag_allowed_tools($cfg, $S['caps']), ['detect', 'segment', 'vlm_classify', 'vlm_filter', 'similar_search'])) ai_pj_fail(422, 'Escolhe pelo menos um modelo: sem modelos o agente só consegue consultar o dataset');
    $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_ag_runs WHERE created_by=? AND status IN ('queued','running','awaiting')");
    $st->execute([$uid]);
    if ((int)$st->fetchColumn() >= AI_AG_OPEN_PER_USER) ai_pj_fail(429, 'Tens ' . AI_AG_OPEN_PER_USER . ' execuções abertas: espera que terminem ou cancela uma');
    $r = ['uuid' => ai_io_uuid(), 'name' => ai_pj_text($P['name'] ?? '', 120) ?: mb_substr(strtok($txt, "\n"), 0, 80), 'limits_json' => ai_ds_json($lim)];
    [$ju, $warn] = ai_ag_launch($r, $cfg, $deps);
    $pdo->prepare("INSERT INTO aiimg_ag_runs (uuid, project_id, dataset_id, version_id, name, instruction, config_json, limits_json, status, job_uuid, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,'queued',?,?,?,?)")
        ->execute([$r['uuid'], $S['project_id'], $S['dataset_id'], $S['id'], $r['name'], $txt, ai_ds_json(['prompts' => (object)$cfg['prompts']] + $cfg), $r['limits_json'], $ju, $uid, $now, $now]);
    ai_pj_audit($pdo, $uid, (int)$S['project_id'], 'agentic.create', 'run:' . $r['uuid'], ['dataset' => $S['name'], 'engine' => $cfg['engine'], 'approve' => $cfg['approve']]);
    return ['ok' => true, 'uuid' => $r['uuid'], 'job_uuid' => $ju, 'warning' => $warn];
}
function ai_ag_full(PDO $pdo, string $uuid, int $uid, bool $isAdmin, array $names, array $deps): array {
    [$r, $S] = ai_ag_run($pdo, $uuid, $uid, $isAdmin);
    $r = ai_ag_sync($pdo, $r, $deps);
    $c = ai_ds_ctx($pdo, (int)$r['dataset_id'], $uid, $isAdmin);
    $rid = (int)$r['id'];
    $est = [];
    foreach ($pdo->query("SELECT * FROM aiimg_ag_estimates WHERE run_id=$rid")->fetchAll(PDO::FETCH_ASSOC) as $e) $est[(int)$e['rev']] = json_decode($e['est_json'], true) + ['confirmed' => json_decode((string)$e['confirmed_json'], true) ?: [], 'confirmed_by' => $names[$e['confirmed_by']] ?? null];
    $calls = $pdo->query("SELECT * FROM aiimg_ag_calls WHERE run_id=$rid ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    return ['run' => ai_ag_public($pdo, $r, $names), 'chat' => ai_ag_chat_of($pdo, $rid)['uuid'] ?? null, 'caps' => $S['caps'], 'dataset' => $S['name'], 'classes' => (object)(ai_an_classes($c['d']) ?? []),
            'plans' => array_map(fn($p) => ['rev' => (int)$p['rev'], 'status' => $p['status'], 'planner' => $p['planner'], 'plan' => json_decode($p['plan_json'], true), 'sha256' => $p['sha'], 'note' => $p['note'],
                'decided_by' => $p['decided_by'] ? ($names[$p['decided_by']] ?? null) : null, 'created_at' => $p['created_at'], 'estimate' => $est[(int)$p['rev']] ?? null], $pdo->query("SELECT * FROM aiimg_ag_plans WHERE run_id=$rid ORDER BY rev")->fetchAll(PDO::FETCH_ASSOC)),
            'calls' => ai_ag_calls_live($r, $calls, $deps)];
}
function ai_ag_cancel(PDO $pdo, array $r, int $uid, array $names, callable $depsFor): void {
    $now = ai_pj_now();
    if (in_array($r['status'], AI_AG_FINAL, true)) ai_pj_fail(409, 'A execução já terminou');
    ai_ag_set($pdo, (int)$r['id'], ['status' => 'cancelled', 'ended_at' => $now]);   // primeiro o estado: a partir daqui o motor já não consegue pedir nada
    $own = $depsFor((int)$r['created_by']);
    $jobs = $pdo->query("SELECT job_uuid FROM aiimg_ag_calls WHERE run_id=" . (int)$r['id'] . " AND status IN ('queued','running') AND job_uuid IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_filter(array_merge([$r['job_uuid']], $jobs)) as $j) if (!empty($own['job_cancel'])) ($own['job_cancel'])($j);
    $pdo->prepare("UPDATE aiimg_ag_calls SET status='cancelled', ended_at=? WHERE run_id=? AND status IN ('starting','queued','running')")->execute([$now, $r['id']]);
    ai_ag_event($pdo, (int)$r['id'], 'warn', 'cancel', 'Cancelada por ' . ($names[$uid] ?? "user$uid") . ' (' . count($jobs) . ' tarefa(s) de modelos paradas)');
    ai_ag_msg($pdo, $r, $uid, 'event', 'Interrompeu a execução');
    ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'agentic.cancel', 'run:' . $r['uuid'], ['jobs' => count($jobs)]);
}
function ai_ag_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $deps, callable $depsFor): array {
    if (!in_array($action, AI_AG_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $P = in_array($action, AI_AG_GET, true) ? $get : $in;
    $now = ai_pj_now();
    switch ($action) {
    case 'ag_options': {   // {version_id}: o que se pode usar neste dataset
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        $c = ai_ds_ctx($pdo, (int)$S['dataset_id'], $uid, $isAdmin);
        $models = ['detect' => [], 'segment' => [], 'embed' => [], 'vlm' => []];
        $kind = [AI_GD_PKG => 'detect', AI_SAM_PKG => 'segment', AI_EMB_PKG => 'embed', AI_AG_VLM_PKG => 'vlm'];
        foreach ($pdo->query("SELECT * FROM aiimg_mr_versions WHERE status='approved' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $m = json_decode($v['manifest'], true) ?: [];
            if ($k = $kind[$m['entry']['package'] ?? ''] ?? null) $models[$k][] = ['id' => $v['model_id'], 'version' => $v['version'], 'name' => $m['name'] ?? $v['model_id']];
        }
        $ix = $pdo->prepare("SELECT v.id, v.version, v.count, v.model_id, i.name FROM aiimg_emb_versions v JOIN aiimg_emb_indexes i ON i.id=v.index_id WHERE i.project_id=? AND v.status='ready' ORDER BY v.id DESC LIMIT 50");
        $ix->execute([$S['project_id']]);
        $srv = [];
        foreach ($pdo->query("SELECT id, name, owner_id, runtime_json FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $s) {
            if (!$isAdmin && (int)$s['owner_id'] !== $uid) continue;   // a mesma regra do Job Manager
            $pl = array_column((json_decode((string)$s['runtime_json'], true) ?: [])['plugins'] ?? [], null, 'id');
            $has = fn($p) => isset($pl[$p]) && empty($pl[$p]['unavailable']);
            $srv[] = ['id' => (int)$s['id'], 'name' => $s['name'], 'builtin' => $has(AI_AG_PKG . '.run'), 'langgraph' => $has(AI_AG_PKG . '.run_langgraph'), 'tools' => array_values(array_filter(array_keys($kind), fn($k) => $has($k . ($k === AI_EMB_PKG ? '.embed' : '.batch'))))];
        }
        return ['caps' => $S['caps'], 'agg' => ai_ex_is_agg($pdo, $S), 'classes' => array_map(fn($k, $n) => ['id' => $k, 'name' => $n], array_keys(ai_an_classes($c['d']) ?? []), array_values(ai_an_classes($c['d']) ?? [])), 'images' => ai_md_count($pdo, $S),
                'models' => $models, 'version_status' => $S['c']['v']['status'], 'heavy' => AI_AG_HEAVY, 'trainers' => array_values(array_map(fn($p) => ['id' => $p['id'], 'description' => $p['description'] ?? ''], ai_ag_trainers($pdo, $uid, $isAdmin))), 'indexes' => $ix->fetchAll(PDO::FETCH_ASSOC), 'servers' => $srv, 'tools' => ai_ag_tools_public(array_keys(AI_AG_TOOLS)),
                'tool_needs' => array_map(fn($t) => ['cap' => $t['cap'], 'need' => $t['need'] ?? null], AI_AG_TOOLS), 'limits' => AI_AG_LIMITS];
    }
    case 'ag_create': {   // {version_id, instruction, name?, config{detect,segment,embed,vlm: {id,version}, index_version_id, prompts{class_id: texto}, tools[], planner, engine, approve, server_id}, limits}
        return ai_ag_new_run($pdo, $P, $uid, $isAdmin, $deps, true);
    }
    case 'ag_runs': {
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        $st = $pdo->prepare("SELECT * FROM aiimg_ag_runs WHERE dataset_id=? ORDER BY id DESC LIMIT 50");
        $st->execute([$S['dataset_id']]);
        return ['runs' => array_map(fn($r) => ai_ag_public($pdo, ai_ag_sync($pdo, $r, $deps), $names), $st->fetchAll(PDO::FETCH_ASSOC)), 'caps' => $S['caps']];
    }
    case 'ag_get': {
        return ai_ag_full($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, $names, $deps);
    }
    case 'ag_log': {   // {uuid, after?}: só os eventos novos
        [$r] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        $st = $pdo->prepare("SELECT id, at, level, kind, message, data_json FROM aiimg_ag_events WHERE run_id=? AND id>? ORDER BY id LIMIT 500");
        $st->execute([$r['id'], (int)($P['after'] ?? 0)]);
        return ['events' => array_map(fn($e) => ['id' => (int)$e['id'], 'data' => $e['data_json'] ? json_decode($e['data_json'], true) : null] + array_diff_key($e, ['data_json' => 1, 'id' => 1]), $st->fetchAll(PDO::FETCH_ASSOC))];
    }
    case 'ag_plan_decide': {   // {uuid, rev, decision: approve|reject, note?, confirm?[]}: rejeitar com nota pede um plano novo; confirm: o que a estimativa diz que precisa de confirmação
        [$r, $S] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run');
        $dec = $P['decision'] ?? '';
        if (!in_array($dec, ['approve', 'reject'], true)) ai_pj_fail(422, 'decision: approve ou reject');
        $note = ai_pj_text($P['note'] ?? '', 1000, true);
        if ($dec === 'reject' && $note === '') ai_pj_fail(422, 'note: diz o que o plano deve mudar (ou cancela a execução)');
        if ($r['status'] !== 'awaiting') ai_pj_fail(409, 'Não há nenhum plano à espera de decisão');
        $cf = $dec === 'approve' ? ai_ag_confirm($pdo, $r, $S, (int)($P['rev'] ?? 0), $P['confirm'] ?? [], $uid) : [];
        $q = $pdo->prepare("UPDATE aiimg_ag_plans SET status=?, note=?, decided_by=?, decided_at=? WHERE run_id=? AND rev=? AND status='pending'");
        $q->execute([$dec === 'approve' ? 'approved' : 'rejected', $note !== '' ? $note : null, $uid, $now, $r['id'], (int)($P['rev'] ?? 0)]);
        if (!$q->rowCount()) ai_pj_fail(409, 'Esse plano já foi decidido ou não é o actual');
        ai_ag_event($pdo, (int)$r['id'], 'info', 'plan', 'Plano ' . (int)$P['rev'] . ($dec === 'approve' ? ' aprovado' : ' rejeitado') . ' por ' . ($names[$uid] ?? "user$uid"));
        if ($cf) $pdo->prepare("UPDATE aiimg_ag_estimates SET confirmed_json=?, confirmed_by=? WHERE run_id=? AND rev=?")->execute([ai_ds_json($cf), $uid, $r['id'], (int)$P['rev']]);
        ai_ag_msg($pdo, $r, $uid, $dec === 'approve' ? 'event' : 'fix', $dec === 'approve' ? 'Aprovou o plano ' . (int)$P['rev'] . ($cf ? ' e confirmou: ' . implode(', ', array_map(fn($c) => AI_AG_CONFIRM[$c], $cf)) : '') : $note);
        ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'agentic.plan_' . $dec, 'run:' . $r['uuid'], ['rev' => (int)$P['rev']] + ($cf ? ['confirmed' => $cf] : []));
        return ['ok' => true] + ai_ag_relaunch($pdo, $r, $depsFor((int)$r['created_by']));
    }
    case 'ag_resume': {   // recomeça do checkpoint; os passos já feitos não se repetem
        [$r] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run');
        $r = ai_ag_sync($pdo, $r, $deps);
        if ($r['status'] !== 'failed') ai_pj_fail(409, 'Só se retoma uma execução falhada');
        $pdo->prepare("UPDATE aiimg_ag_calls SET status='starting', error=NULL, ended_at=NULL WHERE run_id=? AND status='failed'")->execute([$r['id']]);   // os passos falhados tentam-se de novo
        ai_ag_event($pdo, (int)$r['id'], 'info', 'resume', 'Retomada por ' . ($names[$uid] ?? "user$uid"));
        ai_ag_msg($pdo, $r, $uid, 'event', 'Retomou a execução');
        ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'agentic.resume', 'run:' . $r['uuid'], []);
        return ['ok' => true] + ai_ag_relaunch($pdo, $r, $depsFor((int)$r['created_by']));
    }
    case 'ag_cancel': {   // pára o motor e todas as tarefas que lançou; o que já foi proposto fica (por validar)
        [$r] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run');
        ai_ag_cancel($pdo, $r, $uid, $names, $depsFor);
        return ['ok' => true];
    }
    case 'ag_items': {   // {uuid, plan, step, page?, limit?, pending?}: resultado intermédio de um passo
        [$r, $S] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        $call = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_calls WHERE run_id=? AND plan_rev=? AND step=?", [$r['id'], (int)($P['plan'] ?? 0), (string)($P['step'] ?? '')]);
        if (!$call) ai_pj_fail(404, 'Passo não encontrado');
        if ($call['status'] !== 'done') ai_pj_fail(409, 'Este passo ainda não tem resultado');
        $c = ai_ds_ctx($pdo, (int)$r['dataset_id'], $uid, $isAdmin);
        return ai_ag_items($pdo, $r, $S, $call, $P, ['deps' => $deps, 'classes' => ai_an_classes($c['d'])]);
    }
    case 'ag_step_stop': {   // {uuid, plan, step}: pára só esta tarefa; o que depende dela não corre e a execução fecha com o que tem
        [$r] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run');
        $call = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_calls WHERE run_id=? AND plan_rev=? AND step=?", [$r['id'], (int)($P['plan'] ?? 0), (string)($P['step'] ?? '')]);
        $open = $call && in_array($call['status'], ['queued', 'running'], true);
        if ($call && $call['tool'] === 'train' && $call['status'] === 'done') $open = ai_emb_done(($deps['job_status'])((string)$call['job_uuid'])) === null;   // o passo já terminou, o treino não
        if (!$open) ai_pj_fail(409, 'Este passo não está a correr');
        $pdo->prepare("UPDATE aiimg_ag_calls SET status='cancelled', error=?, ended_at=? WHERE id=?")->execute(['Interrompida por ' . ($names[$uid] ?? "user$uid"), $now, $call['id']]);
        $own = $depsFor((int)$r['created_by']);
        if ($call['job_uuid'] && !empty($own['job_cancel'])) ($own['job_cancel'])($call['job_uuid']);
        ai_ag_event($pdo, (int)$r['id'], 'warn', 'cancel', "Plano {$call['plan_rev']}, {$call['step']} ({$call['tool']}) interrompido por " . ($names[$uid] ?? "user$uid"));
        ai_ag_msg($pdo, $r, $uid, 'event', "Interrompeu a etapa {$call['step']} do plano {$call['plan_rev']}");
        ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'agentic.step_stop', 'run:' . $r['uuid'], ['plan' => (int)$call['plan_rev'], 'step' => $call['step'], 'tool' => $call['tool']]);
        return ['ok' => true];
    }
    case 'ag_step_retry': {   // {uuid, plan, step, args?}: repete a etapa e as que dependem dela; é a pessoa que pede, por isso o plano nasce aprovado (excepto o que precisa de confirmação)
        [$r, $S] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run');
        $r = ai_ag_sync($pdo, $r, $deps);
        if (!in_array($r['status'], AI_AG_FINAL, true)) ai_pj_fail(409, 'Espera que a execução termine, ou interrompe-a, antes de repetir uma etapa');
        $pl = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_plans WHERE run_id=? AND rev=?", [$r['id'], (int)($P['plan'] ?? 0)]);
        if (!$pl) ai_pj_fail(404, 'Plano não encontrado');
        $plan = ai_ag_repeat_plan(json_decode($pl['plan_json'], true), (int)$pl['rev'], (string)($P['step'] ?? ''), is_array($P['args'] ?? null) ? $P['args'] : []);
        if (!$plan) ai_pj_fail(404, 'Passo não encontrado nesse plano');
        $own = $depsFor((int)$r['created_by']); $cuid = (int)$r['created_by']; $cadm = !empty($own['admin']);
        $cS = ai_md_scope($pdo, ['version_id' => (int)$r['version_id']], $cuid, $cadm);   // corre em nome de quem criou a execução, com as permissões dessa pessoa
        $cfg = json_decode($r['config_json'], true); $lim = json_decode($r['limits_json'], true);
        $c = ai_ds_ctx($pdo, (int)$r['dataset_id'], $uid, $isAdmin); $classes = ai_an_classes($c['d']); $rid = (int)$r['id'];
        [$plan, $errs] = ai_ag_check_plan($plan, ai_ag_allowed_tools($cfg, $cS['caps'], $cS['c']['v']['status'] === 'draft', (bool)ai_ag_previous($pdo, $r, (int)$S['id'])), $classes, function (int $rv, string $s) use ($pdo, $rid) {
            $q = ai_pj_row($pdo, "SELECT tool FROM aiimg_ag_calls WHERE run_id=? AND plan_rev=? AND step=? AND status='done'", [$rid, $rv, $s]);
            return $q ? (AI_AG_TOOLS[$q['tool']]['out'] ?? null) : null;
        });
        if ($errs) ai_pj_fail(422, 'Não se pode repetir esta etapa: ' . implode('; ', $errs));
        $rev = (int)ai_pj_row($pdo, "SELECT MAX(rev) AS n FROM aiimg_ag_plans WHERE run_id=?", [$rid])['n'] + 1;
        if ($rev > AI_AG_MAX_REV) ai_pj_fail(409, 'Esta execução já foi repetida demasiadas vezes: manda uma instrução nova');
        $est = ai_ag_estimate(['pdo' => $pdo, 'run' => $r, 'cfg' => $cfg, 'lim' => $lim, 'uid' => $cuid, 'adm' => $cadm, 'S' => $cS], $plan);
        // a pessoa pediu mais trabalho: os limites desta execução sobem o necessário, nunca acima do máximo permitido
        $u = ai_ag_usage($pdo, $r);
        foreach (['max_iterations' => 1, 'max_calls' => count($plan['steps']), 'max_jobs' => $est['total']['jobs'], 'max_image_ops' => $est['total']['image_ops'], 'max_minutes' => 60] as $k => $n) {
            if ($u[$k] + $n <= $lim[$k]) continue;
            if ($u[$k] + $n > AI_AG_LIMITS[$k][1]) ai_pj_fail(409, 'Repetir esta etapa passa o máximo de ' . AI_AG_LIMITS[$k][3] . ': manda uma instrução nova');
            $lim[$k] = $u[$k] + $n;
        }
        $auto = !$est['confirm'];
        $js = ai_ds_json($plan);
        $pdo->prepare("UPDATE aiimg_ag_plans SET status='superseded' WHERE run_id=? AND status='pending'")->execute([$rid]);
        $pdo->prepare("INSERT INTO aiimg_ag_plans (run_id, rev, status, planner, plan_json, sha, decided_by, decided_at, created_at) VALUES (?,?,?,'person',?,?,?,?,?)")
            ->execute([$rid, $rev, $auto ? 'approved' : 'pending', $js, hash('sha256', $js), $auto ? $uid : null, $auto ? $now : null, $now]);
        ai_ag_save_estimate($pdo, $rid, $rev, $est);
        ai_ag_set($pdo, $rid, ['limits_json' => ai_ds_json($lim)]); $r['limits_json'] = ai_ds_json($lim);
        ai_ag_event($pdo, $rid, 'info', 'plan', "Plano $rev: repetir {$P['step']} do plano {$pl['rev']}, a pedido de " . ($names[$uid] ?? "user$uid"));
        ai_ag_msg($pdo, $r, $uid, 'event', "Pediu para repetir a etapa {$P['step']} do plano {$pl['rev']}" . (!empty($P['args']) ? ' com outros valores' : ''));
        ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'agentic.step_retry', 'run:' . $r['uuid'], ['plan' => (int)$pl['rev'], 'step' => (string)$P['step'], 'rev' => $rev]);
        if (!$auto) { ai_ag_set($pdo, $rid, ['status' => 'awaiting', 'ended_at' => null, 'error' => null]); return ['ok' => true, 'rev' => $rev, 'awaiting' => true]; }
        return ['ok' => true, 'rev' => $rev] + ai_ag_relaunch($pdo, $r, $own);
    }
    case 'ag_chats': {   // {project_id | version_id, archived?, q?}: histórico do projecto
        $pid = !empty($P['version_id']) ? (int)ai_md_scope($pdo, ['version_id' => (int)$P['version_id']], $uid, $isAdmin)['project_id'] : (int)($P['project_id'] ?? 0);
        $see = [];
        $can = function (int $vid) use (&$see, $pdo, $uid, $isAdmin): bool {
            if (!isset($see[$vid])) try { ai_md_scope($pdo, ['version_id' => $vid], $uid, $isAdmin); $see[$vid] = true; } catch (AiPjError $e) { $see[$vid] = false; }
            return $see[$vid];
        };
        $q = ai_pj_text($P['q'] ?? '', 100);
        $st = $pdo->prepare("SELECT c.* FROM aiimg_ag_chats c WHERE c.project_id=? AND c.archived=?" . ($q !== '' ? " AND (c.title LIKE ? OR EXISTS (SELECT 1 FROM aiimg_ag_msgs m WHERE m.chat_id=c.id AND m.kind<>'event' AND m.text LIKE ?))" : '') . " ORDER BY c.updated_at DESC, c.id DESC LIMIT 100");
        $st->execute(array_merge([$pid, empty($P['archived']) ? 0 : 1], $q !== '' ? array_fill(0, 2, '%' . $q . '%') : []));
        $chats = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($c) => $can((int)$c['version_id'])));
        $loose = [];
        if ($q === '' && empty($P['archived'])) {   // execuções lançadas antes de haver conversas
            $st = $pdo->prepare("SELECT * FROM aiimg_ag_runs r WHERE r.project_id=? AND NOT EXISTS (SELECT 1 FROM aiimg_ag_msgs m WHERE m.run_id=r.id) ORDER BY r.id DESC LIMIT 50"); $st->execute([$pid]);
            $loose = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($r) => $can((int)$r['version_id'])));
        }
        return ['chats' => array_map(fn($c) => ai_ag_chat_public($pdo, $c, $names), $chats), 'runs' => array_map(fn($r) => ['uuid' => $r['uuid'], 'name' => $r['name'], 'status' => $r['status'], 'created_at' => $r['created_at'], 'created_by' => $names[$r['created_by']] ?? null], $loose)];
    }
    case 'ag_chat_get': {   // {uuid}: mensagens e execuções (as 20 mais recentes, completas)
        [$c, $S] = ai_ag_chat($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        $st = $pdo->prepare("SELECT m.*, r.uuid AS run FROM aiimg_ag_msgs m JOIN aiimg_ag_runs r ON r.id=m.run_id WHERE m.chat_id=? ORDER BY m.id"); $st->execute([$c['id']]);
        $ms = $st->fetchAll(PDO::FETCH_ASSOC);
        $runs = [];
        foreach (array_slice(array_values(array_unique(array_column($ms, 'run'))), -20) as $u) try { $runs[$u] = ai_ag_full($pdo, $u, $uid, $isAdmin, $names, $deps); } catch (AiPjError $e) {}   // sem acesso ao dataset dessa execução
        return ['chat' => ai_ag_chat_public($pdo, $c, $names), 'caps' => $S['caps'], 'messages' => array_map(fn($m) => ['id' => (int)$m['id'], 'kind' => $m['kind'], 'text' => $m['text'], 'run' => $m['run'], 'user' => $names[$m['user_id']] ?? null, 'at' => $m['created_at']], $ms), 'runs' => (object)$runs];
    }
    case 'ag_chat_send': {   // {chat?, version_id, text, config, limits, interrupt?}: instrução nova; com um plano por aprovar, é uma correcção desse plano
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        ai_md_need($pdo, $S, 'run', $uid, 'ag_chat_send');
        $txt = ai_pj_text($P['text'] ?? '', 4000, true);
        if (mb_strlen($txt) < 3) ai_pj_fail(422, 'Escreve o que queres fazer');
        $c = null;
        if (!empty($P['chat'])) {
            [$c] = ai_ag_chat($pdo, (string)$P['chat'], $uid, $isAdmin);
            if ((int)$c['archived']) ai_pj_fail(409, 'Conversa arquivada: reactiva-a para continuar');
            if ((int)$c['project_id'] !== (int)$S['project_id']) ai_pj_fail(409, 'Esta conversa é de outro projecto: começa uma nova');
            $r = ai_pj_row($pdo, "SELECT r.* FROM aiimg_ag_msgs m JOIN aiimg_ag_runs r ON r.id=m.run_id WHERE m.chat_id=? AND m.kind='ask' ORDER BY m.id DESC LIMIT 1", [$c['id']]);
            if ($r) $r = ai_ag_sync($pdo, $r, $deps);
            if ($r && !in_array($r['status'], AI_AG_FINAL, true)) {
                if (!empty($P['interrupt'])) { ai_ag_run($pdo, $r['uuid'], $uid, $isAdmin, 'run'); ai_ag_cancel($pdo, $r, $uid, $names, $depsFor); }
                elseif ($r['status'] === 'awaiting') {
                    $rev = (int)ai_pj_row($pdo, "SELECT MAX(rev) AS n FROM aiimg_ag_plans WHERE run_id=? AND status='pending'", [$r['id']])['n'];
                    return ai_ag_api($pdo, 'ag_plan_decide', 'POST', $uid, $isAdmin, $names, ['uuid' => $r['uuid'], 'rev' => $rev, 'decision' => 'reject', 'note' => mb_substr($txt, 0, 1000)], [], $deps, $depsFor) + ['chat' => $c['uuid'], 'run' => $r['uuid'], 'correction' => true];
                } else ai_pj_fail(409, 'O agente ainda está a trabalhar na instrução anterior: espera que termine ou interrompe-o');
            }
        }
        $n = ai_ag_new_run($pdo, ['instruction' => $txt, 'version_id' => $S['id'], 'config' => $P['config'] ?? [], 'limits' => $P['limits'] ?? []], $uid, $isAdmin, $deps, false);
        $run = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_runs WHERE uuid=?", [$n['uuid']]);
        if (!$c) {
            $cu = ai_io_uuid();
            $pdo->prepare("INSERT INTO aiimg_ag_chats (uuid, project_id, dataset_id, version_id, title, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)")->execute([$cu, $S['project_id'], $S['dataset_id'], $S['id'], $run['name'], $uid, $now, $now]);
            $c = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_chats WHERE uuid=?", [$cu]);
        }
        ai_ag_msg($pdo, $run, $uid, 'ask', $txt, (int)$c['id']);
        return ['ok' => true, 'chat' => $c['uuid'], 'run' => $n['uuid'], 'warning' => $n['warning']];
    }
    case 'ag_chat_update': {   // {uuid, title?, archived?}: não se apagam conversas
        [$c, $S] = ai_ag_chat($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        ai_md_need($pdo, $S, 'run', $uid, 'ag_chat_update');
        $f = [];
        if (array_key_exists('title', $P)) { $f['title'] = ai_pj_text($P['title'], 120); if ($f['title'] === '') ai_pj_fail(422, 'title: 1 a 120 caracteres'); }
        if (array_key_exists('archived', $P)) $f['archived'] = $P['archived'] ? 1 : 0;
        if (!$f) ai_pj_fail(422, 'title ou archived');
        $pdo->prepare('UPDATE aiimg_ag_chats SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($f))) . ' WHERE id=?')->execute(array_merge(array_values($f), [$c['id']]));
        ai_pj_audit($pdo, $uid, (int)$c['project_id'], 'agentic.chat_update', 'chat:' . $c['uuid'], $f);
        return ['ok' => true];
    }
    case 'ag_provenance': {   // {uuid, page?} anotações da execução · {dataset_id, sha256, ann_id} de onde veio uma anotação
        $sel = "SELECT p.*, r.uuid, r.name, s.step, s.tool, s.plan_rev, s.job_uuid, s.args_json, a.status AS now_status, a.origin AS now_origin, a.revision AS now_revision FROM aiimg_ag_anns p JOIN aiimg_ag_runs r ON r.id=p.run_id JOIN aiimg_ag_calls s ON s.id=p.source_call_id
                LEFT JOIN aiimg_annotations a ON a.dataset_id=p.dataset_id AND a.image_sha256=p.image_sha256 AND a.uid=p.ann_uid AND a.is_current=1";
        $pub = fn($p) => ['run' => $p['uuid'], 'run_name' => $p['name'], 'image' => $p['image_sha256'], 'id' => $p['ann_uid'], 'type' => $p['type'], 'class_id' => (int)$p['class_id'], 'model' => $p['model'], 'model_version' => $p['model_version'],
                          'confidence' => $p['confidence'] !== null ? (float)$p['confidence'] : null, 'plan' => (int)$p['plan_rev'], 'step' => $p['step'], 'tool' => $p['tool'], 'args' => json_decode($p['args_json'], true), 'job_uuid' => $p['job_uuid'],
                          'status' => $p['now_status'], 'origin' => $p['now_origin'], 'revision' => (int)$p['now_revision'], 'created_at' => $p['created_at']];
        if (!empty($P['uuid'])) {
            [$r] = ai_ag_run($pdo, (string)$P['uuid'], $uid, $isAdmin);
            $rid = (int)$r['id']; $pg = max(0, (int)($P['page'] ?? 0));
            $by = $pdo->query("SELECT COALESCE(a.status,'?') AS k, COUNT(*) AS n FROM aiimg_ag_anns p LEFT JOIN aiimg_annotations a ON a.dataset_id=p.dataset_id AND a.image_sha256=p.image_sha256 AND a.uid=p.ann_uid AND a.is_current=1 WHERE p.run_id=$rid GROUP BY k")->fetchAll(PDO::FETCH_ASSOC);
            return ['total' => array_sum(array_column($by, 'n')), 'by_status' => (object)array_column($by, 'n', 'k'), 'page' => $pg, 'items' => array_map($pub, $pdo->query("$sel WHERE p.run_id=$rid ORDER BY p.id LIMIT 50 OFFSET " . $pg * 50)->fetchAll(PDO::FETCH_ASSOC))];
        }
        $d = ai_ds_ctx($pdo, (int)($P['dataset_id'] ?? 0), $uid, $isAdmin);
        $st = $pdo->prepare("$sel WHERE p.dataset_id=? AND p.image_sha256=? AND p.ann_uid=? ORDER BY p.id");
        $st->execute([$d['id'], (string)($P['sha256'] ?? ''), (string)($P['ann_id'] ?? '')]);
        return ['items' => array_map($pub, $st->fetchAll(PDO::FETCH_ASSOC))];
    }
    }
    ai_pj_fail(404, 'Acção desconhecida');
    return [];
}
function ai_ag_relaunch(PDO $pdo, array $r, array $deps): array {   // tarefa nova do motor, sempre em nome de quem criou a execução
    ai_ag_set($pdo, (int)$r['id'], ['status' => 'failed', 'error' => 'Não foi possível lançar o motor: usa «Retomar»']);   // se o lançamento falhar, a execução não fica presa
    [$ju, $warn] = ai_ag_launch($r, json_decode($r['config_json'], true), $deps);
    ai_ag_set($pdo, (int)$r['id'], ['status' => 'queued', 'job_uuid' => $ju, 'error' => null, 'ended_at' => null, 'seen_at' => null]);
    return ['job_uuid' => $ju, 'warning' => $warn];
}
