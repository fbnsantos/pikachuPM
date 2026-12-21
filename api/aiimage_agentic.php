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
// Proveniência: cada anotação leva ext.agentic (execução, plano, passo, chamada, ferramentas) e uma linha em aiimg_ag_anns.
require_once __DIR__ . '/aiimage_projects.php';

const AI_AG_PKG = 'pkagentic';
const AI_AG_VLM_PKG = 'pkvlm';
const AI_AG_VLM_FORMAT = 'pkvlm-batch/1';
const AI_AG_ACTIONS = ['ag_options', 'ag_create', 'ag_runs', 'ag_get', 'ag_log', 'ag_plan_decide', 'ag_cancel', 'ag_resume', 'ag_provenance'];
const AI_AG_GET = ['ag_options', 'ag_runs', 'ag_get', 'ag_log', 'ag_provenance'];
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
function ai_ag_allowed_tools(array $cfg, array $caps): array {
    $o = [];
    foreach (AI_AG_TOOLS as $t => $s) {
        if (!in_array($t, $cfg['tools'], true) || !in_array($s['cap'], $caps, true)) continue;
        $n = $s['need'] ?? null;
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
        $ix = isset($a['index']) ? (int)(json_decode((string)ai_ag_ref_call($x, $rev, $a['index'])['result_json'], true)['index_version_id'] ?? 0) : (int)($cfg['index_version_id'] ?? 0);
        if (!$ix) ai_pj_fail(422, 'Sem índice de semelhança: escolhe um na configuração ou usa dino_index antes');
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
    case 'request_review': {
        $shas = ai_ag_images($x, $rev, $a['from']);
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
    $pdo->prepare('UPDATE aiimg_ag_calls SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($f))) . ' WHERE id=?')->execute(array_merge(array_values($f), [$call['id']]));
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
        if ($c['status'] === 'starting') $c = ai_ag_store($pdo, $c, $start ? $start() : ai_ag_start($x, $c, $a));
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
    $tools = ai_ag_allowed_tools($cfg, $S['caps']);
    $last = ai_pj_row($pdo, "SELECT * FROM aiimg_ag_plans WHERE run_id=? ORDER BY rev DESC LIMIT 1", [$rid]);
    $planPub = fn(?array $p) => $p ? ['rev' => (int)$p['rev'], 'status' => $p['status'], 'plan' => json_decode($p['plan_json'], true), 'note' => $p['note']] : null;
    $out = function (array $o) use ($pdo, $r) { return $o + ['cancel' => false, 'usage' => ai_ag_usage($pdo, $r)]; };
    $late = $r['active_s'] > $lim['max_minutes'] * 60 ? ['limit' => 'max_minutes', 'error' => 'Limite atingido: ' . $lim['max_minutes'] . ' ' . AI_AG_LIMITS['max_minutes'][3]] : null;
    switch ($op) {
    case 'start': {
        if ($r['status'] !== 'running') ai_ag_set($pdo, $rid, ['status' => 'running']);
        $notes = array_column($pdo->query("SELECT note FROM aiimg_ag_plans WHERE run_id=$rid AND status='rejected' AND note IS NOT NULL ORDER BY rev")->fetchAll(PDO::FETCH_ASSOC), 'note');
        return $out(['run' => $r['uuid'], 'instruction' => $r['instruction'], 'feedback' => $notes, 'classes' => array_map(fn($k, $n) => ['id' => $k, 'name' => $n, 'prompt' => $cfg['prompts'][$k] ?? null], array_keys($classes ?? []), array_values($classes ?? [])),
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
        $auto = $cfg['approve'] === 'auto';
        $rev = $last ? (int)$last['rev'] + 1 : 1;
        $pdo->prepare("INSERT INTO aiimg_ag_plans (run_id, rev, status, planner, plan_json, sha, decided_at, created_at) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$rid, $rev, $auto ? 'approved' : 'pending', ($in['planner'] ?? '') === 'vlm' && $cfg['vlm'] ? mb_substr("vlm:{$cfg['vlm']['id']} {$cfg['vlm']['version']}", 0, 80) : 'rules', $js, $sha, $auto ? ai_pj_now() : null, ai_pj_now()]);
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
        if (!in_array($s['tool'], $tools, true)) return $out(['failed' => true, 'error' => "Já não há autorização para {$s['tool']}"]);
        if ($late && !ai_pj_row($pdo, "SELECT id FROM aiimg_ag_calls WHERE run_id=? AND plan_rev=? AND step=?", [$rid, $last['rev'], $step])) return $out($late);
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
                'models' => $models, 'indexes' => $ix->fetchAll(PDO::FETCH_ASSOC), 'servers' => $srv, 'tools' => ai_ag_tools_public(array_keys(AI_AG_TOOLS)),
                'tool_needs' => array_map(fn($t) => ['cap' => $t['cap'], 'need' => $t['need'] ?? null], AI_AG_TOOLS), 'limits' => AI_AG_LIMITS];
    }
    case 'ag_create': {   // {version_id, instruction, name?, config{detect,segment,embed,vlm: {id,version}, index_version_id, prompts{class_id: texto}, tools[], planner, engine, approve, server_id}, limits}
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        if (ai_ex_is_agg($pdo, $S)) ai_pj_fail(422, 'O agente grava propostas numa versão de dataset (os agregados anotam-se nas versões de origem)');
        ai_md_need($pdo, $S, 'run', $uid, 'ag_create');
        ai_md_need($pdo, $S, 'annotate', $uid, 'ag_create');
        $c = ai_ds_ctx($pdo, (int)$S['dataset_id'], $uid, $isAdmin);
        $classes = ai_an_classes($c['d']);
        if (!$classes) ai_pj_fail(422, 'O dataset precisa de uma ontologia com classes');
        $txt = ai_pj_text($P['instruction'] ?? '', 4000, true);
        if (mb_strlen($txt) < 5) ai_pj_fail(422, 'instruction: diz o que o agente deve fazer');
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
        $cfg['prompts'] = [];
        foreach (is_array($k['prompts'] ?? null) ? $k['prompts'] : [] as $cid => $t) {
            if (trim((string)$t) === '') continue;
            $cfg['prompts'][(int)$cid] = ai_gd_clean_prompts([['text' => $t, 'class_id' => (int)$cid]], $classes)[0]['text'];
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
        if (!array_intersect(ai_ag_allowed_tools($cfg, $S['caps']), ['detect', 'segment', 'vlm_classify', 'vlm_filter', 'similar_search'])) ai_pj_fail(422, 'Escolhe pelo menos um modelo: sem modelos o agente só consegue consultar o dataset');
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
    case 'ag_runs': {
        $S = ai_md_scope($pdo, ['version_id' => (int)($P['version_id'] ?? 0)], $uid, $isAdmin);
        $st = $pdo->prepare("SELECT * FROM aiimg_ag_runs WHERE dataset_id=? ORDER BY id DESC LIMIT 50");
        $st->execute([$S['dataset_id']]);
        return ['runs' => array_map(fn($r) => ai_ag_public($pdo, ai_ag_sync($pdo, $r, $deps), $names), $st->fetchAll(PDO::FETCH_ASSOC)), 'caps' => $S['caps']];
    }
    case 'ag_get': {
        [$r, $S] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        $r = ai_ag_sync($pdo, $r, $deps);
        $c = ai_ds_ctx($pdo, (int)$r['dataset_id'], $uid, $isAdmin);
        $rid = (int)$r['id'];
        return ['run' => ai_ag_public($pdo, $r, $names), 'caps' => $S['caps'], 'dataset' => $S['name'], 'classes' => (object)(ai_an_classes($c['d']) ?? []),
                'plans' => array_map(fn($p) => ['rev' => (int)$p['rev'], 'status' => $p['status'], 'planner' => $p['planner'], 'plan' => json_decode($p['plan_json'], true), 'sha256' => $p['sha'], 'note' => $p['note'],
                    'decided_by' => $p['decided_by'] ? ($names[$p['decided_by']] ?? null) : null, 'created_at' => $p['created_at']], $pdo->query("SELECT * FROM aiimg_ag_plans WHERE run_id=$rid ORDER BY rev")->fetchAll(PDO::FETCH_ASSOC)),
                'calls' => array_map('ai_ag_call_public', $pdo->query("SELECT * FROM aiimg_ag_calls WHERE run_id=$rid ORDER BY id")->fetchAll(PDO::FETCH_ASSOC))];
    }
    case 'ag_log': {   // {uuid, after?}: só os eventos novos
        [$r] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin);
        $st = $pdo->prepare("SELECT id, at, level, kind, message, data_json FROM aiimg_ag_events WHERE run_id=? AND id>? ORDER BY id LIMIT 500");
        $st->execute([$r['id'], (int)($P['after'] ?? 0)]);
        return ['events' => array_map(fn($e) => ['id' => (int)$e['id'], 'data' => $e['data_json'] ? json_decode($e['data_json'], true) : null] + array_diff_key($e, ['data_json' => 1, 'id' => 1]), $st->fetchAll(PDO::FETCH_ASSOC))];
    }
    case 'ag_plan_decide': {   // {uuid, rev, decision: approve|reject, note?}: rejeitar com nota pede um plano novo
        [$r, $S] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run');
        $dec = $P['decision'] ?? '';
        if (!in_array($dec, ['approve', 'reject'], true)) ai_pj_fail(422, 'decision: approve ou reject');
        $note = ai_pj_text($P['note'] ?? '', 1000, true);
        if ($dec === 'reject' && $note === '') ai_pj_fail(422, 'note: diz o que o plano deve mudar (ou cancela a execução)');
        if ($r['status'] !== 'awaiting') ai_pj_fail(409, 'Não há nenhum plano à espera de decisão');
        $q = $pdo->prepare("UPDATE aiimg_ag_plans SET status=?, note=?, decided_by=?, decided_at=? WHERE run_id=? AND rev=? AND status='pending'");
        $q->execute([$dec === 'approve' ? 'approved' : 'rejected', $note !== '' ? $note : null, $uid, $now, $r['id'], (int)($P['rev'] ?? 0)]);
        if (!$q->rowCount()) ai_pj_fail(409, 'Esse plano já foi decidido ou não é o actual');
        ai_ag_event($pdo, (int)$r['id'], 'info', 'plan', 'Plano ' . (int)$P['rev'] . ($dec === 'approve' ? ' aprovado' : ' rejeitado') . ' por ' . ($names[$uid] ?? "user$uid"));
        ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'agentic.plan_' . $dec, 'run:' . $r['uuid'], ['rev' => (int)$P['rev']]);
        return ['ok' => true] + ai_ag_relaunch($pdo, $r, $depsFor((int)$r['created_by']));
    }
    case 'ag_resume': {   // recomeça do checkpoint; os passos já feitos não se repetem
        [$r] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run');
        $r = ai_ag_sync($pdo, $r, $deps);
        if ($r['status'] !== 'failed') ai_pj_fail(409, 'Só se retoma uma execução falhada');
        $pdo->prepare("UPDATE aiimg_ag_calls SET status='starting', error=NULL, ended_at=NULL WHERE run_id=? AND status='failed'")->execute([$r['id']]);   // os passos falhados tentam-se de novo
        ai_ag_event($pdo, (int)$r['id'], 'info', 'resume', 'Retomada por ' . ($names[$uid] ?? "user$uid"));
        ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'agentic.resume', 'run:' . $r['uuid'], []);
        return ['ok' => true] + ai_ag_relaunch($pdo, $r, $depsFor((int)$r['created_by']));
    }
    case 'ag_cancel': {   // pára o motor e todas as tarefas que lançou; o que já foi proposto fica (por validar)
        [$r] = ai_ag_run($pdo, (string)($P['uuid'] ?? ''), $uid, $isAdmin, 'run');
        if (in_array($r['status'], AI_AG_FINAL, true)) ai_pj_fail(409, 'A execução já terminou');
        ai_ag_set($pdo, (int)$r['id'], ['status' => 'cancelled', 'ended_at' => $now]);   // primeiro o estado: a partir daqui o motor já não consegue pedir nada
        $own = $depsFor((int)$r['created_by']);
        $jobs = $pdo->query("SELECT job_uuid FROM aiimg_ag_calls WHERE run_id=" . (int)$r['id'] . " AND status IN ('queued','running') AND job_uuid IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_filter(array_merge([$r['job_uuid']], $jobs)) as $j) if (!empty($own['job_cancel'])) ($own['job_cancel'])($j);
        $pdo->prepare("UPDATE aiimg_ag_calls SET status='cancelled', ended_at=? WHERE run_id=? AND status IN ('starting','queued','running')")->execute([$now, $r['id']]);
        ai_ag_event($pdo, (int)$r['id'], 'warn', 'cancel', 'Cancelada por ' . ($names[$uid] ?? "user$uid") . ' (' . count($jobs) . ' tarefa(s) de modelos paradas)');
        ai_pj_audit($pdo, $uid, (int)$r['project_id'], 'agentic.cancel', 'run:' . $r['uuid'], ['jobs' => count($jobs)]);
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
