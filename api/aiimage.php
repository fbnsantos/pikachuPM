<?php
// api/aiimage.php — AI image (Infraestrutura): servidores emparelhados com um agente Python + releases do agente.
//
// Emparelhamento (igual à Shell remota): pair_code de uso único (24 h) → token `pka_…` (só o sha256 fica na BD).
//
// Releases (substitui a actualização "sempre que o ficheiro muda" da 1.0):
//   • "Criar release" lê assets/aiimage/*.py, exige VERSION nova (maior que todas), guarda o conteúdo na BD
//     (imutável) e um manifesto JSON {product, version, files[{name,sha256,size}], entry, requires} assinado
//     com Ed25519 (sodium). Chave privada: constante PK_AIIMAGE_SIGNING_KEY (config.php) ou files/aiimage/signing.php
//     (gerada na 1.ª utilização, fora do git). A chave pública vai no instalador e no `pair`; o agente fixa-a.
//   • Estados: draft → testing (num servidor escolhido = canário) → approved (todos) → retired.
//     Aprovar exige teste ok no canário (ou "aprovar sem teste", admin). Retirar faz os servidores voltarem à
//     aprovada anterior. Pausa global (aiimg_settings.updates_paused) e por servidor (updates_paused).
//   • O agente valida assinatura, requisitos, sha256, sintaxe e --selftest; instala atómico, verifica saúde e faz
//     rollback sozinho. Reporta eventos (installed/healthy/rollback/failed/deferred/adopted) → aiimg_history.
//   • Compatibilidade: agentes 1.0 (sem `proto`) recebem a release alvo pelo canal antigo (sha256 do script
//     gerado); ao arrancar, a 2.x regista-se e o PK reenvia-lhe a release assinada.
//   • Agente modular (2.1+): a release tem o bootstrap pk_aiimage_agent.py + pkagent_*.py + o worker (nomes sem
//     "/", que a 2.0 aceita). O instalador e o script da migração 1.0 levam os módulos embebidos (__PK_BUNDLE__).
//
// Pacotes (agente 2.1+, feature "packages"): assets/aiimage/packages/<nome>/package.json + ficheiros →
// "Criar pacote" (versão nova, manifesto assinado com a mesma chave) → aprovado → oferecido a todos os
// servidores não suspensos; o agente instala em packages/<nome>/<versão>/ sem reiniciar. Retirado → desactivado.
//
// Installation Manager (agente 2.3+, feature "recipes"): assets/aiimage/recipes/<id>.json → "Publicar" (versão nova,
// verificada e assinada, imutável) → dry-run (em fila) → pedido de instalação (exige dry-run ok, aguarda aprovação de um
// admin) → um pedido de cada vez no heartbeat → o agente executa só operações implementadas em pkagent_recipes.py (sem
// shell; nunca drivers NVIDIA/kernel) e reporta progresso, log e resultado (install_ack). Ver AIIMAGE_ARCHITECTURE.md §4.9.
//
// Autenticação: web só com sessão PHP; POST exige header X-PK-AIImage: 1. Agente: Bearer <token>.
// Servidores: todos vêem; gerir = dono ou admin. Releases e pausa global: só admins.

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
date_default_timezone_set('Europe/Lisbon');

const AI_ONLINE_SECS = 90;
const AI_BEAT_SECS   = 30;
const AI_PAIR_HOURS  = 24;
const AI_ASSETS      = __DIR__ . '/../assets/aiimage/';
const AI_ENTRY       = 'pk_aiimage_agent.py';
const AI_PRODUCT     = 'pk-aiimage-agent';
const AI_PKG_PRODUCT = 'pk-aiimage-package';
const AI_PKG_NAME    = '/^[a-z][a-z0-9_]{1,39}$/';

require_once __DIR__ . '/broker_lib.php';      // bk_encrypt / bk_decrypt (secret do MinIO cifrada)
require_once __DIR__ . '/aiimage_store.php';   // armazenamento MinIO do AI Image (funções puras; inclui s3_lib.php)
require_once __DIR__ . '/aiimage_projects.php';   // Projects: papéis, permissões por projecto, referências partilhadas, auditoria
require_once __DIR__ . '/aiimage_datasets.php';      // Dataset Manager: colecções de originais, datasets, versões, splits, manifestos
require_once __DIR__ . '/aiimage_annotations.php';
require_once __DIR__ . '/aiimage_io.php';            // importação/exportação de datasets (tarefas pkio.ds_import / pkio.ds_export)
require_once __DIR__ . '/aiimage_ontology.php';      // ontologias, correspondências, cobertura das anotações, datasets agregados
require_once __DIR__ . '/aiimage_media.php';         // derivados de imagens (pkmedia.prepare) e entrega autenticada ao browser
require_once __DIR__ . '/aiimage_context.php';       // contexto de trabalho (projecto, dataset, versão, servidor) por utilizador
require_once __DIR__ . '/aiimage_explorer.php';      // Data Explorer: pesquisa, facetas, tags, selecções, comparação, subconjuntos, semelhança
require_once __DIR__ . '/aiimage_studio.php';        // Annotation Studio: edição por imagem, concorrência, histórico
require_once __DIR__ . '/aiimage_embeddings.php';    // Embeddings DINOv3, índices FAISS versionados e pesquisa por semelhança (os cálculos correm nos servidores)
require_once __DIR__ . '/aiimage_models.php';        // Model Registry: modelos assinados, comandos para os agentes (Model Runtime)
require_once __DIR__ . '/aiimage_setup.php';         // Activação de modelos: pacote, receitas, aprovação e instalação encadeadas
require_once __DIR__ . '/aiimage_sam3.php';          // SAM 3: segmentação assistida (propostas por validar), política explícita, lotes e métricas
require_once __DIR__ . '/aiimage_grounding.php';     // Grounding DINO: detecção open-vocabulary (propostas por validar, sem política automática), lotes, caixas → SAM 3
require_once __DIR__ . '/aiimage_shell.php';         // Shell remota instalada pelo Installation Manager (com aprovação)
require_once __DIR__ . '/aiimage_workflow.php';      // Workflow colaborativo: tarefas, estados, revisão, propostas, indicadores, publicação
require_once __DIR__ . '/aiimage_training.php';
require_once __DIR__ . '/aiimage_pipelines.php';        // Pipelines: documentos versionados, motor de execução, disparos automáticos e proveniência
require_once __DIR__ . '/aiimage_teacher.php';          // Teacher–Student: pseudo-labels, destilação, exportação para edge e comparação de estudantes
require_once __DIR__ . '/aiimage_genimg.php';           // Imagens sintéticas: edição por instrução com modelos locais, só para treino
require_once __DIR__ . '/aiimage_detect.php';           // Annotation Studio: anotar com um detector guardado no Model Registry (propostas por validar)
require_once __DIR__ . '/aiimage_experiments.php';      // Training Manager: treinos YOLO e RT-DETR nos servidores, checkpoints, avaliação e registo do modelo
require_once __DIR__ . '/aiimage_active.php';        // Active Learning: escolher o que anotar/rever (nunca o conjunto de teste), motivos, tarefas e medição antes/depois
require_once __DIR__ . '/aiimage_agentic.php';       // Agentic Labeling: planos, ferramentas autorizadas, limites e proveniência (o motor corre nos servidores)

function ai_err(int $code, string $msg): void {
    if (!empty($GLOBALS['ai_err_throw'])) throw new AiPjError($msg, $code);   // tarefas criadas por um módulo: a recusa é dele, e não pode cortar a resposta ao contacto de um agente
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}
// Erro não previsto (ex.: SQL): fica no log do PHP e a resposta diz qual foi — sem isto um agente só via "HTTP 500" sem texto.
set_exception_handler(function (Throwable $e) {
    error_log('aiimage.php ' . ($_GET['action'] ?? '') . ': ' . $e);
    if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); }
    echo json_encode(['error' => 'Erro interno do PK (' . ($_GET['action'] ?? '?') . '): ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300)
                                 . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
});
function ai_json($data, int $code = 200): void {
    if ($code !== 200) http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function ai_body(): array {
    $b = json_decode(file_get_contents('php://input'), true);
    return is_array($b) ? $b : [];
}
function ai_hash(string $t): string { return hash('sha256', $t); }
function ai_ini_bytes(string $k): int {   // "8M" → bytes (0 = sem limite)
    $v = trim((string)ini_get($k));
    $n = (int)$v;
    switch (strtolower(substr($v, -1))) { case 'g': $n *= 1024; case 'm': $n *= 1024; case 'k': $n *= 1024; }
    return $n;
}
function ai_rand(int $bytes): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }
function ai_str($v, int $n): string { return mb_substr((string)$v, 0, $n); }

// ── Recursos do servidor do PK ───────────────────────────────────
// Barato: lê /proc (sem comandos shell, sem processos permanentes). As amostras de /proc/stat e /proc/net/dev ficam
// num ficheiro JSON pequeno no tmp (≤ 1 escrita / 10 s, ≤ ~120 amostras, sem MySQL). Os heartbeats dos agentes
// também acrescentam amostras (no máx. 1 / 30 s, só um stat() quando não é preciso), para as médias de 5/15 min
// existirem mesmo sem a página aberta. Médias = diferença entre a leitura actual e a amostra mais próxima de há
// 1/5/15 min (os contadores do kernel são cumulativos, por isso é a média exacta do intervalo).
const AI_STAT_GAP = 10;          // s mínimos entre amostras guardadas
const AI_STAT_KEEP = 1200;       // s de amostras guardadas
const AI_STAT_TICK = 30;         // s entre amostras vindas dos heartbeats
const AI_STAT_WINDOWS = [60, 300, 900];
const AI_NET_SKIP = '/^(lo|veth|docker|br-|virbr|vnet|cni|flannel|cali|vxlan|kube|tunl|dummy|ifb)/';

function ai_cpu_count(): int {
    static $n = null;
    if ($n !== null) return $n;
    $n = 0;
    $on = @file_get_contents('/sys/devices/system/cpu/online');
    if ($on !== false) {
        foreach (explode(',', trim($on)) as $r) {
            $p = explode('-', $r);
            $n += count($p) === 2 ? ((int)$p[1] - (int)$p[0] + 1) : 1;
        }
    }
    if ($n < 1) {
        $ci = @file_get_contents('/proc/cpuinfo');
        $n = $ci ? preg_match_all('/^processor\s*:/m', $ci) : 0;
    }
    return $n = max(1, $n);
}
function ai_stat_file(): string {
    return rtrim(sys_get_temp_dir(), '/\\') . '/pk-aiimage-pkstats-' . substr(md5(__FILE__), 0, 10) . '.json';
}
function ai_proc_cpu(string $proc): ?array {   // [total, idle+iowait, iowait, steal] em jiffies
    $f = @fopen("$proc/stat", 'r');
    if (!$f) return null;
    $l = fgets($f);
    fclose($f);
    if (!$l || strncmp($l, 'cpu ', 4) !== 0) return null;
    // user nice system idle iowait irq softirq steal (guest já está contado em user)
    $v = array_pad(array_map('intval', preg_split('/\s+/', trim(substr($l, 4)))), 8, 0);
    return [array_sum(array_slice($v, 0, 8)), $v[3] + $v[4], $v[4], $v[7]];
}
function ai_proc_net(string $proc): ?array {   // [rx, tx, interfaces] em bytes, sem lo/bridges/veth
    $s = @file_get_contents("$proc/net/dev");
    if ($s === false) return null;
    $rx = $tx = 0;
    $ifs = [];
    foreach (explode("\n", $s) as $l) {
        if (!preg_match('/^\s*([^:\s]+):\s*(.*)$/', $l, $m) || preg_match(AI_NET_SKIP, $m[1])) continue;
        $f = preg_split('/\s+/', trim($m[2]));
        if (count($f) < 9) continue;
        $rx += (int)$f[0];
        $tx += (int)$f[8];
        $ifs[] = $m[1];
    }
    return [$rx, $tx, $ifs];
}
// Devolve as amostras guardadas (antigas → recentes) e acrescenta $cur se a última tiver ≥ $gap s.
function ai_stat_samples(string $file, array $cur, int $gap): array {
    $fh = @fopen($file, 'c+');
    if (!$fh) return [];
    if (!flock($fh, LOCK_EX)) { fclose($fh); return []; }
    $all = json_decode((string)stream_get_contents($fh), true);
    $now = $cur['t'];
    $keep = [];
    foreach (is_array($all) ? $all : [] as $x) {
        if (!is_array($x) || !isset($x['t']) || $x['t'] >= $now || $now - $x['t'] > AI_STAT_KEEP) continue;
        // contadores que descem = reinício do servidor → amostras anteriores deixam de servir
        if ($cur['c'] && !empty($x['c']) && $x['c'][0] > $cur['c'][0]) { $keep = []; continue; }
        elseif ($cur['n'] && !empty($x['n']) && ($x['n'][0] > $cur['n'][0] || $x['n'][1] > $cur['n'][1])) unset($x['n']);
        $keep[] = $x;
    }
    $last = $keep ? end($keep) : null;
    if ((!$last || $now - $last['t'] >= $gap) && ($cur['c'] || $cur['n'])) {
        $save = array_merge($keep, [$cur]);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($save));
        fflush($fh);
        @chmod($file, 0600);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $keep;
}
// Amostra vinda de um heartbeat: só um stat() quando a última amostra é recente.
function ai_pk_tick(): void {
    $file = ai_stat_file();
    $m = @filemtime($file);
    if ($m !== false && time() - $m < AI_STAT_TICK) return;
    $n = ai_proc_net('/proc');
    $cur = ['t' => microtime(true), 'c' => ai_proc_cpu('/proc'), 'n' => $n ? [$n[0], $n[1]] : null];
    ai_stat_samples($file, $cur, AI_STAT_TICK);
}
function ai_pk_stats(string $proc = '/proc', ?string $file = null, ?float $now = null, bool $coldWait = true): array {
    $file = $file ?? ai_stat_file();
    $read = function (float $t) use ($proc) {
        $n = ai_proc_net($proc);
        return ['t' => $t, 'c' => ai_proc_cpu($proc), 'n' => $n ? [$n[0], $n[1]] : null, 'if' => $n[2] ?? []];
    };
    $cur = $read($now ?? microtime(true));
    $ifs = $cur['if'];
    unset($cur['if']);
    $samples = ai_stat_samples($file, $cur, AI_STAT_GAP);
    // arranque a frio (nenhuma amostra no último minuto): uma leitura extra 0,25 s depois, uma só vez
    if ($coldWait && $cur['c'] && (!$samples || $cur['t'] - end($samples)['t'] > 60)) {
        usleep(250000);
        $samples[] = $cur;
        $cur = $read(microtime(true));
        unset($cur['if']);
    }
    $pick = function (float $target, float $min, float $max, string $k) use ($samples, $cur) {
        $best = null;
        foreach ($samples as $x) {
            $age = $cur['t'] - $x['t'];
            if (empty($x[$k]) || $age < $min || $age > $max) continue;
            if (!$best || abs($age - $target) < abs($cur['t'] - $best['t'] - $target)) $best = $x;
        }
        return $best;
    };
    $cpuDiff = function (?array $ref) use ($cur) {
        if (!$ref || !$cur['c']) return null;
        $dt = $cur['c'][0] - $ref['c'][0];
        if ($dt <= 0) return null;
        $p = fn($v) => round(max(0, min(100, $v / $dt * 100)), 1);
        return ['pct' => $p($dt - ($cur['c'][1] - $ref['c'][1])), 'iowait' => $p($cur['c'][2] - $ref['c'][2]),
                'steal' => $p($cur['c'][3] - $ref['c'][3]), 'span' => (int)round($cur['t'] - $ref['t'])];
    };
    $netDiff = function (?array $ref) use ($cur) {
        if (!$ref || !$cur['n'] || ($dt = $cur['t'] - $ref['t']) <= 0) return null;
        return ['rx' => (int)round(($cur['n'][0] - $ref['n'][0]) / $dt), 'tx' => (int)round(($cur['n'][1] - $ref['n'][1]) / $dt),
                'span' => (int)round($dt)];
    };
    $lastOf = function (string $k) use ($samples, $cur) {   // amostra mais recente com ≥ 0,2 s e ≤ 2 min
        for ($i = count($samples) - 1; $i >= 0; $i--) {
            $age = $cur['t'] - $samples[$i]['t'];
            if (!empty($samples[$i][$k]) && $age >= 0.2 && $age <= 120) return $samples[$i];
        }
        return null;
    };
    $n = ai_cpu_count();
    $la = null;
    $procs = null;
    $l = @file_get_contents("$proc/loadavg");
    if ($l && preg_match('/^([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+(\d+)\/(\d+)/', $l, $m)) {
        $la = [(float)$m[1], (float)$m[2], (float)$m[3]];
        $procs = ['running' => (int)$m[4], 'total' => (int)$m[5]];
    } elseif ($proc === '/proc' && function_exists('sys_getloadavg') && ($g = @sys_getloadavg())) $la = $g;
    $mem = $swap = null;
    $mi = @file_get_contents("$proc/meminfo");
    if ($mi) {
        $kb = fn($k) => preg_match('/^' . $k . ':\s+(\d+)/m', $mi, $mm) ? (int)$mm[1] * 1024 : null;
        if ($kb('MemTotal') && $kb('MemAvailable') !== null) $mem = ['total' => $kb('MemTotal'), 'available' => $kb('MemAvailable')];
        if ($kb('SwapTotal')) $swap = ['total' => $kb('SwapTotal'), 'free' => (int)$kb('SwapFree')];
    }
    $root = dirname(__DIR__);
    $dt = @disk_total_space($root);
    $df = @disk_free_space($root);
    $avg = [];
    foreach (AI_STAT_WINDOWS as $w) $avg[] = $cpuDiff($pick($w, $w * 0.75, $w * 1.3, 'c'));
    $netNow = $netDiff($lastOf('n'));
    return [
        'cores' => $n,
        'load' => $la ? array_map(fn($v) => round($v, 2), $la) : null,
        'load_per_cpu' => $la ? array_map(fn($v) => round($v / $n, 2), $la) : null,
        'procs' => $procs,
        'cpu' => ['now' => $cpuDiff($lastOf('c')), 'avg' => $avg, 'windows' => AI_STAT_WINDOWS],
        'mem' => $mem, 'swap' => $swap,
        'disk' => $dt ? ['total' => (int)$dt, 'free' => (int)$df] : null,
        'net' => $cur['n'] ? ['now' => $netNow, 'avg5' => $netDiff($pick(300, 225, 390, 'n')), 'ifaces' => $ifs] : null,
        'samples' => count($samples),
        'at' => date('Y-m-d H:i:s'),
    ];
}

// ── Assinatura das releases (Ed25519 / sodium) ───────────────────
function ai_keypair(): string {   // 96 bytes (sk 64 + pk 32)
    static $kp = null;
    if ($kp !== null) return $kp;
    if (!function_exists('sodium_crypto_sign_detached')) ai_err(500, 'A extensão sodium do PHP é necessária para assinar releases');
    if (defined('PK_AIIMAGE_SIGNING_KEY') && PK_AIIMAGE_SIGNING_KEY) {
        $sk = base64_decode(PK_AIIMAGE_SIGNING_KEY, true);
        if (!$sk || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) ai_err(500, 'PK_AIIMAGE_SIGNING_KEY inválida (base64 de 64 bytes)');
        return $kp = $sk . sodium_crypto_sign_publickey_from_secretkey($sk);
    }
    $f = __DIR__ . '/../files/aiimage/signing.php';
    if (!is_file($f)) {
        @mkdir(dirname($f), 0700, true);
        $k = base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
        if (@file_put_contents($f, "<?php\n// Chave privada Ed25519 das releases do agente AI image. Guarda uma cópia: se se perder,\n// os agentes só aceitam releases novas depois de re-emparelhados.\nreturn '$k';\n", LOCK_EX) === false)
            ai_err(500, 'Não foi possível criar ' . $f);
        @chmod($f, 0600);
    }
    $sk = base64_decode((string)(include $f), true);
    if (!$sk || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) ai_err(500, 'Chave inválida em ' . $f);
    return $kp = $sk . sodium_crypto_sign_publickey_from_secretkey($sk);
}
function ai_pubkey(): string { return base64_encode(substr(ai_keypair(), 64)); }
function ai_sign(string $msg): string { return base64_encode(sodium_crypto_sign_detached($msg, substr(ai_keypair(), 0, 64))); }

function ai_file_const(string $src, string $name, string $def = ''): string {
    return preg_match('/^' . $name . '\s*=\s*"?([^"\n]*?)"?\s*(#.*)?$/m', $src, $m) ? trim($m[1]) : $def;
}
// Manifesto da release (o texto exacto é o que se assina; o agente valida-o campo a campo)
function ai_build_manifest(array $files): string {
    $src = $files[AI_ENTRY];
    return json_encode([
        'product' => AI_PRODUCT, 'schema' => 1, 'version' => ai_file_const($src, 'VERSION'), 'entry' => AI_ENTRY,
        'created_at' => date('c'),
        'files' => array_map(fn($n) => ['name' => $n, 'sha256' => hash('sha256', $files[$n]), 'size' => strlen($files[$n])], array_keys($files)),
        'requires' => ['python' => ai_file_const($src, 'REQUIRES_PYTHON', '3.6'), 'platform' => ai_file_const($src, 'REQUIRES_PLATFORM', 'linux'),
                       'min_free_mb' => (int)ai_file_const($src, 'REQUIRES_FREE_MB', '50')],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
// Ficheiros do agente no disco: bootstrap, worker e módulos pkagent_*.py (nomes planos, aceites pela 2.0)
function ai_agent_files(): array {
    $names = [AI_ENTRY, 'pk_aiimage_worker.py', 'pkmodel.py'];   // pkmodel.py: SDK dos modelos (importado pelo Model Runtime e pelos adaptadores)
    foreach (glob(AI_ASSETS . 'pkagent_*.py') ?: [] as $f) $names[] = basename($f);
    $files = [];
    foreach (array_unique($names) as $n) {
        if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$/', $n)) continue;
        $c = @file_get_contents(AI_ASSETS . $n);
        if ($c === false) ai_err(500, "Ficheiro em falta: assets/aiimage/$n");
        $files[$n] = $c;
    }
    return $files;
}
// Módulos embebidos no instalador / script de migração (tudo menos o bootstrap): base64 de JSON {nome: base64}
function ai_bundle(array $files): string {
    unset($files[AI_ENTRY]);
    ksort($files);
    return $files ? base64_encode(json_encode(array_map('base64_encode', $files), JSON_UNESCAPED_SLASHES)) : '';
}
// Pacotes no disco: assets/aiimage/packages/<nome>/package.json + ficheiros (sem __pycache__, .pyc, ocultos)
function ai_disk_package(string $name): array {
    if (!preg_match(AI_PKG_NAME, $name)) ai_err(400, 'Nome de pacote inválido');
    $dir = AI_ASSETS . "packages/$name";
    $meta = json_decode((string)@file_get_contents("$dir/package.json"), true);
    if (!is_array($meta)) ai_err(400, "packages/$name/package.json em falta ou inválido");
    if (($meta['name'] ?? '') !== $name) ai_err(400, "package.json: name tem de ser \"$name\"");
    if (!preg_match('/^\d+(\.\d+){1,3}$/', (string)($meta['version'] ?? ''))) ai_err(400, 'package.json: version inválida');
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
        if ($rel === 'package.json' || preg_match('#(^|/)(\.|__pycache__/)|\.pyc$#', $rel)) continue;
        if (!preg_match('#^(?:[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}/){0,4}[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$#', $rel)) ai_err(400, "Nome de ficheiro não permitido no pacote: $rel");
        if ($f->getSize() > 16000000) ai_err(400, "Ficheiro grande demais (máx. 16 MB): $rel");
        $files[$rel] = file_get_contents($f->getPathname());
    }
    if (!$files) ai_err(400, "O pacote $name não tem ficheiros");
    ksort($files);
    return [$meta, $files];
}
function ai_build_package_manifest(array $meta, array $files): string {
    $req = is_array($meta['requires'] ?? null) ? $meta['requires'] : [];
    $plugins = [];
    foreach (is_array($meta['plugins'] ?? null) ? $meta['plugins'] : [] as $id => $p) {
        if (!is_array($p) || !preg_match('/^[A-Za-z_]\w{0,63}$/', (string)$id)) continue;
        [$ex] = ai_plugin_spec($p);   // (as verificações obrigatórias já recusaram os inválidos)
        $plugins[$id] = ['module' => (string)($p['module'] ?? ''), 'function' => (string)($p['function'] ?? ''),
                         'kind' => in_array($p['kind'] ?? '', ['train', 'infer'], true) ? $p['kind'] : 'plugin',
                         'description' => mb_substr((string)($p['description'] ?? ''), 0, 200)] + ($ex ?? []);
    }
    return json_encode([
        'product' => AI_PKG_PRODUCT, 'schema' => 1, 'name' => $meta['name'], 'version' => $meta['version'],
        'description' => mb_substr((string)($meta['description'] ?? ''), 0, 500), 'created_at' => date('c'),
        'files' => array_map(fn($n) => ['name' => $n, 'sha256' => hash('sha256', $files[$n]), 'size' => strlen($files[$n])], array_keys($files)),
        'requires' => array_filter(['python' => (string)($req['python'] ?? ''), 'agent' => (string)($req['agent'] ?? ''),
                                    'platform' => (string)($req['platform'] ?? ''), 'min_free_mb' => (int)($req['min_free_mb'] ?? 0),
                                    'commands' => array_values(array_filter((array)($req['commands'] ?? []), 'is_string'))]),
        'plugins' => (object)$plugins,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
// ── Verificações obrigatórias (release/pacote só é criada, testada, aprovada ou instalada se todas passarem) ──
const AI_STABLE_SECS = 10;   // ficheiros alterados há menos do que isto contam como "em edição"
const AI_REQUIRED = ['pk_aiimage_agent.py', 'pk_aiimage_worker.py', 'pkagent_comm.py', 'pkagent_updates.py', 'pkagent_install.py', 'pkagent_tasks.py', 'pkagent_recipes.py', 'pkagent_djobs.py', 'pkagent_executor.py', 'pkagent_runner.py', 'pkagent_services.py', 'pkagent_objstore.py', 'pkagent_modelrt.py', 'pkagent_modelserver.py', 'pkmodel.py'];
function ai_check(array &$out, string $id, bool $ok, string $detail): bool {
    $out[] = ['check' => $id, 'ok' => $ok, 'detail' => mb_substr($detail, 0, 300)];
    return $ok;
}
// Problemas de texto num ficheiro (vazio, binário, conflitos de merge, cortado a meio)
function ai_text_problem(string $name, string $c): ?string {
    if ($c === '') return "$name está vazio";
    if (strpos($c, "\0") !== false || !mb_check_encoding($c, 'UTF-8')) return "$name não é texto UTF-8";
    if (preg_match('/^(<{7}|>{7}) |^={7}$/m', $c)) return "$name tem marcas de conflito de merge";
    if (substr($c, -1) !== "\n") return "$name não termina com uma linha completa (gravação a meio?)";
    return null;
}
// Directório de onde vieram os ficheiros (para a idade), se vierem do disco
function ai_stable_problem(string $dir, array $names): ?string {
    clearstatcache();
    foreach ($names as $n) {
        $t = @filemtime($dir . $n);
        if ($t !== false && time() - $t < AI_STABLE_SECS) return "$n foi alterado há " . (time() - $t) . " s (espera " . AI_STABLE_SECS . " s depois de gravar)";
    }
    return null;
}
function ai_python(): ?string {
    if (defined('PK_AIIMAGE_PYTHON')) return is_executable(PK_AIIMAGE_PYTHON) ? PK_AIIMAGE_PYTHON : null;
    if (DIRECTORY_SEPARATOR !== '/' || !function_exists('proc_open')) return null;
    foreach (array_merge(explode(':', (string)getenv('PATH')), ['/usr/bin', '/usr/local/bin', '/bin']) as $d)
        if ($d !== '' && is_executable("$d/python3")) return "$d/python3";
    return null;
}
// Corre um comando com tempo limite; devolve [código, saída] (código null = não terminou a tempo)
function ai_run(array $cmd, array $env, string $cwd, int $timeout): array {
    $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env);
    if (!is_resource($p)) return [null, 'proc_open falhou'];
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    $out = ''; $t0 = microtime(true); $code = null;
    while (true) {
        $out .= (string)stream_get_contents($pipes[1]);
        $st = proc_get_status($p);
        if (!$st['running']) { $code = $st['exitcode']; $out .= (string)stream_get_contents($pipes[1]); break; }
        if (microtime(true) - $t0 > $timeout) { proc_terminate($p, 9); break; }
        usleep(50000);
    }
    fclose($pipes[1]);
    proc_close($p);
    return [$code, substr($out, -1500)];
}
function ai_rmtree(string $d): void {
    if (!is_dir($d) || is_link($d)) { @unlink($d); return; }
    foreach (scandir($d) ?: [] as $n) if ($n !== '.' && $n !== '..') ai_rmtree("$d/$n");
    @rmdir($d);
}
// Release do agente: $dir = pasta de onde os ficheiros foram lidos (verifica que não estão a ser editados)
function ai_release_checks(array $files, ?string $dir = null): array {
    $out = [];
    $miss = array_values(array_diff(AI_REQUIRED, array_keys($files)));
    ai_check($out, 'files', !$miss, $miss ? 'em falta: ' . implode(', ', $miss) : count($files) . ' ficheiros');
    $bad = array_filter(array_keys($files), fn($n) => !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$/', $n));
    ai_check($out, 'names', !$bad, $bad ? 'nomes não aceites pelos agentes 2.0: ' . implode(', ', $bad) : 'nomes planos');
    $probs = array_filter(array_map(fn($n) => ai_text_problem($n, $files[$n]), array_keys($files)));
    ai_check($out, 'text', !$probs, $probs ? implode('; ', $probs) : 'texto completo, sem conflitos');
    if ($dir !== null) {
        $pr = ai_stable_problem($dir, array_keys($files));
        ai_check($out, 'stable', !$pr, $pr ?? 'nenhum ficheiro alterado nos últimos ' . AI_STABLE_SECS . ' s');
    }
    $src = (string)($files[AI_ENTRY] ?? '');
    $v = ai_file_const($src, 'VERSION');
    $vok = (bool)preg_match('/^\d+(\.\d+){1,3}$/', $v) && preg_match('/^\d+(\.\d+){0,2}$/', ai_file_const($src, 'REQUIRES_PYTHON', '3.6'));
    ai_check($out, 'version', $vok, $vok ? "VERSION $v, Python ≥ " . ai_file_const($src, 'REQUIRES_PYTHON', '3.6') : "VERSION ou REQUIRES_PYTHON inválidos ($v)");
    $ph = [];
    foreach (['__PK_API_URL__', '__PK_PAIR_CODE__', '__PK_DEVICE__', '__PK_RUN_AS__', '__PK_PUBKEY__'] as $t)
        if (strpos($src, $t) === false) $ph[] = $t;
    if (!preg_match('/^BUNDLE = "__PK_BUNDLE__"/m', $src) || substr_count($src, '__PK_BUNDLE__') !== 1) $ph[] = 'BUNDLE = "__PK_BUNDLE__" (uma vez)';
    ai_check($out, 'placeholders', !$ph, $ph ? 'em falta: ' . implode(', ', $ph) : 'instalador preenchível');
    // Execução real: --selftest do bootstrap (importa e verifica todos os módulos) numa pasta temporária isolada
    $py = ai_python();
    if (!$py) {
        ai_check($out, 'selftest', true, 'não executado: sem python3/proc_open no servidor do PK (o agente faz o --selftest antes de instalar)');
        return $out;
    }
    if (array_filter($out, fn($c) => !$c['ok'])) return $out;
    $tmp = sys_get_temp_dir() . '/pk-aiimg-check-' . bin2hex(random_bytes(6));
    @mkdir("$tmp/rel", 0700, true);
    foreach ($files as $n => $c) file_put_contents("$tmp/rel/$n", $c);
    $env = ['HOME' => $tmp, 'PATH' => '/usr/bin:/bin:/usr/local/bin', 'PYTHONDONTWRITEBYTECODE' => '1', 'LANG' => 'C.UTF-8',
            'PK_AIIMAGE_CONFIG_DIR' => "$tmp/config", 'PK_AIIMAGE_INSTALL_DIR' => "$tmp/install"];
    [$code, $log] = ai_run([$py, '-I', '-B', "$tmp/rel/" . AI_ENTRY, '--selftest'], $env, "$tmp/rel", 30);
    ai_rmtree($tmp);
    $line = trim((string)preg_replace('/\s+/', ' ', $log));
    ai_check($out, 'selftest', $code === 0, $code === 0 ? ($line ?: 'ok') : ($code === null ? '--selftest não terminou em 30 s' : "--selftest falhou ($code): " . substr($line, -280)));
    return $out;
}
function ai_package_checks(array $meta, array $files, ?string $dir = null): array {
    $out = [];
    $probs = [];
    foreach ($files as $n => $c) if (preg_match('/\.(py|json|txt|md|cfg|ini|ya?ml)$/', $n) && ($e = ai_text_problem($n, $c))) $probs[] = $e;
    ai_check($out, 'text', !$probs, $probs ? implode('; ', $probs) : count($files) . ' ficheiros, texto completo');
    if ($dir !== null) {
        $pr = ai_stable_problem($dir, array_merge(['package.json'], array_keys($files)));
        ai_check($out, 'stable', !$pr, $pr ?? 'nenhum ficheiro alterado nos últimos ' . AI_STABLE_SECS . ' s');
    }
    $bad = [];
    foreach (is_array($meta['plugins'] ?? null) ? $meta['plugins'] : [] as $id => $p) {
        $mod = is_array($p) ? (string)($p['module'] ?? '') : '';
        $fn = is_array($p) ? (string)($p['function'] ?? '') : '';
        $file = str_replace('.', '/', $mod) . '.py';
        if (!preg_match('/^[A-Za-z_][\w.]{0,127}$/', $mod) || !isset($files[$file])) $bad[] = "$id: módulo $mod não está no pacote";
        elseif (!preg_match('/^[A-Za-z_]\w*$/', $fn) || !preg_match('/^def ' . preg_quote($fn, '/') . '\s*\(/m', $files[$file])) $bad[] = "$id: função $fn não existe em $file";
        elseif ($err = ai_plugin_spec($p)[1]) $bad[] = "$id: $err";
    }
    ai_check($out, 'plugins', !$bad, $bad ? implode('; ', $bad) : count((array)($meta['plugins'] ?? [])) . ' plugins declarados e encontrados');
    $py = ai_python();
    $pyfiles = array_filter(array_keys($files), fn($n) => substr($n, -3) === '.py');
    if (!$py || !$pyfiles || array_filter($out, fn($c) => !$c['ok'])) {
        if (!$py) ai_check($out, 'compile', true, 'não executado: sem python3/proc_open no servidor do PK (o agente compila antes de instalar)');
        return $out;
    }
    $tmp = sys_get_temp_dir() . '/pk-aiimg-check-' . bin2hex(random_bytes(6));
    foreach ($files as $n => $c) { @mkdir(dirname("$tmp/$n"), 0700, true); file_put_contents("$tmp/$n", $c); }
    $code = "import sys\nfor f in sys.argv[1:]:\n    compile(open(f, 'rb').read(), f, 'exec')\nprint('ok')\n";
    [$rc, $log] = ai_run(array_merge([$py, '-I', '-B', '-c', $code], array_values($pyfiles)), ['PATH' => '/usr/bin:/bin', 'PYTHONDONTWRITEBYTECODE' => '1'], $tmp, 20);
    ai_rmtree($tmp);
    ai_check($out, 'compile', $rc === 0, $rc === 0 ? count($pyfiles) . ' ficheiros Python compilam' : 'erro de sintaxe: ' . substr(trim((string)preg_replace('/\s+/', ' ', $log)), -280));
    return $out;
}
function ai_checks_failed(array $checks): array {
    return array_values(array_map(fn($c) => $c['check'] . ': ' . $c['detail'], array_filter($checks, fn($c) => !$c['ok'])));
}
// Integridade do que está na BD (antes de testar/aprovar/servir): assinatura válida e ficheiros = manifesto
function ai_stored_problem(string $manifest, string $sig, array $files): ?string {
    if (!@sodium_crypto_sign_verify_detached((string)base64_decode($sig), $manifest, (string)base64_decode(ai_pubkey()))) return 'assinatura não confere com a chave actual';
    $m = json_decode($manifest, true);
    if (!is_array($m) || !is_array($m['files'] ?? null)) return 'manifesto ilegível';
    $names = [];
    foreach ($m['files'] as $f) {
        $n = (string)($f['name'] ?? '');
        $names[] = $n;
        if (!isset($files[$n]) || hash('sha256', $files[$n]) !== ($f['sha256'] ?? '') || strlen($files[$n]) !== (int)($f['size'] ?? -1)) return "ficheiro $n não confere com o manifesto";
    }
    if (array_diff(array_keys($files), $names)) return 'ficheiros a mais na BD';
    return null;
}
// Compatibilidade conhecida no PK (o agente volta a verificar): Python e versão do agente reportados
function ai_compat_problem(array $req, ?array $metrics, ?string $agentVersion): ?string {
    $py = is_array($metrics) ? (string)($metrics['python'] ?? '') : '';
    if (!empty($req['python']) && $py !== '' && version_compare($py, (string)$req['python'], '<')) return "Python $py < {$req['python']}";
    if (!empty($req['agent']) && $agentVersion && preg_match('/^\d+(\.\d+)*$/', $agentVersion) && version_compare($agentVersion, (string)$req['agent'], '<'))
        return "agente $agentVersion < {$req['agent']}";
    return null;
}
// ── Installation Manager: receitas (assets/aiimage/recipes/<id>.json) ──
// Declarativas: só operações e verificações implementadas em pkagent_recipes.py (sem shell). O PK valida a estrutura
// aqui (e com pkagent_recipes.py validate, se houver python3), assina-as e guarda cada versão (imutável).
const AI_RECIPE_PRODUCT = 'pk-aiimage-recipe';
const AI_RECIPE_ID = '/^[a-z][a-z0-9\-]{1,39}$/';
const AI_RECIPE_OPS = ['apt_repo' => true, 'apt_install' => true, 'systemd_enable' => true, 'service_restart' => true, 'group_add' => true,
                       'nvidia_ctk_runtime' => true, 'venv_create' => false, 'pip_install' => false, 'pk_shell_agent' => false];   // nome → privilegiada
const AI_RECIPE_CHECKS = ['dpkg_installed', 'dpkg_absent', 'command', 'service_active', 'group_member', 'docker_runtime', 'venv_ok', 'pip_installed', 'python_probe', 'shell_agent_active'];
const AI_RECIPE_MODES = ['dry_run', 'apply', 'verify', 'recover'];
// nunca: drivers NVIDIA, kernel (o agente volta a filtrar e simula a transacção apt antes de instalar)
const AI_FORBIDDEN_APT = '/^(linux-(image|headers|modules|generic|signed|kernel|firmware|lowlatency|hwe)|nvidia-(driver|dkms|kernel|headless|utils|compute-utils|firmware|fabricmanager|settings|prime|[0-9])|libnvidia-(gl|compute|extra|decode|encode|fbc|cfg|common|ifr)|cuda-drivers|xserver-xorg-video-nvidia|firmware-nvidia|dkms$)/';
function ai_recipe_problems($r): array {
    if (!is_array($r) || !$r || isset($r[0])) return ['a receita tem de ser um objecto JSON'];
    $e = [];
    $extra = array_diff(array_keys($r), ['id', 'version', 'title', 'description', 'requires', 'params', 'depends', 'privileged', 'operations', 'steps', 'verify', 'recover', 'notes']);
    if ($extra) $e[] = 'campos desconhecidos: ' . implode(', ', $extra);
    if (!preg_match(AI_RECIPE_ID, (string)($r['id'] ?? ''))) $e[] = 'id inválido';
    if (!preg_match('/^\d+(\.\d+){1,3}$/', (string)($r['version'] ?? ''))) $e[] = 'version inválida';
    if (!is_string($r['title'] ?? null) || trim($r['title']) === '') $e[] = 'falta title';
    $ops = is_array($r['operations'] ?? null) ? $r['operations'] : [];
    $unk = array_filter($ops, fn($o) => !is_string($o) || !array_key_exists($o, AI_RECIPE_OPS));
    if (!$ops || $unk) $e[] = 'operations: só ' . implode(', ', array_keys(AI_RECIPE_OPS));
    $priv = (bool)array_filter($ops, fn($o) => is_string($o) && (AI_RECIPE_OPS[$o] ?? false));
    if ((bool)($r['privileged'] ?? false) !== $priv) $e[] = 'privileged tem de ser ' . ($priv ? 'true' : 'false');
    $steps = is_array($r['steps'] ?? null) ? $r['steps'] : [];
    if (!$steps || count($steps) > 30) $e[] = 'steps: 1 a 30 passos';
    foreach ($steps as $i => $st) {
        if (!is_array($st) || !in_array($st['op'] ?? null, $ops, true)) { $e[] = 'passo ' . ($i + 1) . ': operação fora de operations'; continue; }
        foreach ((array)($st['args']['packages'] ?? []) as $pk)
            if (is_string($pk) && preg_match(AI_FORBIDDEN_APT, $pk)) $e[] = "passo " . ($i + 1) . ": pacote proibido $pk (drivers NVIDIA/kernel)";
    }
    $ver = is_array($r['verify'] ?? null) ? $r['verify'] : [];
    if (!$ver) $e[] = 'verify: pelo menos uma verificação';
    foreach ($ver as $i => $c) if (!is_array($c) || !in_array($c['check'] ?? null, AI_RECIPE_CHECKS, true)) $e[] = 'verificação ' . ($i + 1) . ': check desconhecido';
    foreach ((array)($r['recover']['undo'] ?? []) as $o) if (!in_array($o, $ops, true)) $e[] = "recover.undo: $o não está em operations";
    foreach ((array)($r['depends'] ?? []) as $d) if (!is_array($d) || !preg_match(AI_RECIPE_ID, (string)($d['recipe'] ?? ''))) $e[] = 'depends: [{recipe, params}]';
    foreach ((array)($r['params'] ?? []) as $k => $pp)
        if (!preg_match('/^[a-z][a-z0-9_\-]{0,39}$/', (string)$k) || !is_array($pp) || !in_array($pp['type'] ?? null, ['name', 'choice', 'bool', 'python', 'cuda'], true)) $e[] = "parâmetro $k inválido";
    return $e;
}
function ai_build_recipe_manifest(array $r): string {
    return json_encode(['product' => AI_RECIPE_PRODUCT, 'recipe' => $r], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
// Parâmetros de um pedido, validados contra a receita (o agente volta a validar). Devolve [params, erro].
function ai_recipe_params(array $r, $given): array {
    $given = is_array($given) ? $given : [];
    $defs = is_array($r['params'] ?? null) ? $r['params'] : [];
    if ($x = array_diff(array_keys($given), array_keys($defs))) return [null, 'parâmetros desconhecidos: ' . implode(', ', $x)];
    $out = [];
    foreach ($given as $k => $v) {
        $t = $defs[$k]['type'];
        if ($t === 'bool') { $out[$k] = (bool)$v; continue; }
        $v = (string)$v;
        $ok = match ($t) {
            'name' => (bool)preg_match('/^[a-z][a-z0-9_\-]{0,39}$/', $v),
            'choice' => in_array($v, (array)($defs[$k]['choices'] ?? []), true),
            'python' => (bool)preg_match('/^python3(\.\d{1,2})?$/', $v),
            'cuda' => in_array($v, ['auto', 'cpu', 'cu118', 'cu121', 'cu124', 'cu126', 'cu128'], true),
            default => false,
        };
        if (!$ok) return [null, "valor inválido para $k"];
        $out[$k] = $v;
    }
    return [$out, null];
}
function ai_recipe_checks(string $text, ?string $file = null): array {
    $out = [];
    $p = ai_text_problem($file ? basename($file) : 'receita', $text);
    ai_check($out, 'text', !$p, $p ?? 'texto completo');
    if ($file !== null) {
        $pr = ai_stable_problem(dirname($file) . '/', [basename($file)]);
        ai_check($out, 'stable', !$pr, $pr ?? 'não alterada nos últimos ' . AI_STABLE_SECS . ' s');
    }
    $r = json_decode($text, true);
    $probs = is_array($r) ? ai_recipe_problems($r) : ['JSON inválido'];
    if ($file !== null && is_array($r) && ($r['id'] ?? '') . '.json' !== basename($file)) $probs[] = 'o id tem de ser igual ao nome do ficheiro';
    ai_check($out, 'structure', !$probs, $probs ? implode('; ', $probs) : 'estrutura, operações autorizadas, sem drivers/kernel');
    $py = ai_python();
    if (!$py) { ai_check($out, 'agent_validate', true, 'não executado: sem python3 no servidor do PK (o agente valida antes de executar)'); return $out; }
    if (array_filter($out, fn($c) => !$c['ok'])) return $out;
    $tmp = sys_get_temp_dir() . '/pk-aiimg-recipe-' . bin2hex(random_bytes(6));
    @mkdir($tmp, 0700, true);
    file_put_contents("$tmp/r.json", $text);
    [$code, $log] = ai_run([$py, '-I', '-B', AI_ASSETS . 'pkagent_recipes.py', 'validate', "$tmp/r.json"],
                           ['HOME' => $tmp, 'PATH' => '/usr/bin:/bin:/usr/local/bin', 'PYTHONDONTWRITEBYTECODE' => '1', 'LANG' => 'C.UTF-8',
                            'PK_AIIMAGE_CONFIG_DIR' => "$tmp/c", 'PK_AIIMAGE_INSTALL_DIR' => "$tmp/i"], $tmp, 20);
    ai_rmtree($tmp);
    $j = json_decode(trim((string)preg_replace('/^.*\n(?=\{)/s', '', $log)), true);
    $ok = $code === 0 && is_array($j) && !empty($j['ok']);
    ai_check($out, 'agent_validate', $ok, $ok ? 'validada pelo motor do agente' : ($code === null ? 'validação não terminou' : 'motor do agente: ' . (is_array($j) ? implode('; ', array_slice($j['errors'] ?? [], 0, 6)) : substr(trim($log), -280))));
    return $out;
}
function ai_disk_version(): string {
    return ai_file_const((string)@file_get_contents(AI_ASSETS . AI_ENTRY), 'VERSION', '0');
}

require_once __DIR__ . '/../config.php';
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    ai_err(500, 'Erro de ligação à base de dados');
}

// ── Schema ───────────────────────────────────────────────────────
// Só corre quando AI_SCHEMA muda (sobe-o ao alterar tabelas/colunas abaixo); o normal é uma consulta por pedido.
const AI_SCHEMA = '39';
$aiSchemaOk = false;
try { $aiSchemaOk = $pdo->query("SELECT v FROM aiimg_settings WHERE k='schema'")->fetchColumn() === AI_SCHEMA; } catch (PDOException $e) {}
if (!$aiSchemaOk) {
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_servers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    owner_id INT NOT NULL,
    name VARCHAR(120) NOT NULL,
    notes TEXT NULL,
    run_as VARCHAR(64) NULL,
    pair_code VARCHAR(64) NULL,
    pair_expires DATETIME NULL,
    token_hash CHAR(64) NULL,
    hostname VARCHAR(255) NULL,
    os_info VARCHAR(255) NULL,
    agent_user VARCHAR(100) NULL,
    agent_version VARCHAR(20) NULL,
    agent_sha CHAR(64) NULL,
    update_fail_sha CHAR(64) NULL,
    update_msg VARCHAR(255) NULL,
    metrics_json TEXT NULL,
    last_ip VARCHAR(64) NULL,
    last_seen DATETIME NULL,
    paired_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_token (token_hash),
    UNIQUE KEY uk_pair (pair_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
foreach ([
    'proto'           => "TINYINT NOT NULL DEFAULT 1",
    'release_version' => "VARCHAR(32) NULL",          // release em uso reportada pelo agente
    'release_sha'     => "CHAR(64) NULL",             // sha256 do manifesto em uso (NULL = sem assinatura)
    'runtime_json'    => "TEXT NULL",                 // ocupação, trabalhos, estado das releases no agente
    'updates_paused'  => "TINYINT(1) NOT NULL DEFAULT 0",
    'failed_version'  => "VARCHAR(32) NULL",          // não oferecer esta versão (falhou neste servidor)
    'clear_failed'    => "VARCHAR(32) NULL",          // "Tentar de novo": diz ao agente para esquecer a falha
    'clear_pkg_failed'=> "TINYINT(1) NOT NULL DEFAULT 0",   // idem para pacotes
    'force_update'    => "VARCHAR(32) NULL",          // «Forçar actualização»: versão a instalar mesmo com trabalhos/GPU em curso (só neste servidor)
    'tags'            => "VARCHAR(700) NULL",         // JSON ["gpu", "lab"]
    'maintenance'     => "TINYINT(1) NOT NULL DEFAULT 0",   // modo de manutenção: sem trabalhos novos nem actualizações automáticas
    'maintenance_note'=> "VARCHAR(200) NULL",
    'maintenance_since'=> "DATETIME NULL",
    'inventory_json'  => "MEDIUMTEXT NULL",           // inventário completo (normalizado), só reenviado quando muda
    'inventory_sha'   => "CHAR(64) NULL",             // digest calculado pelo agente
    'inventory_at'    => "DATETIME NULL",
    'inventory_refresh'=> "TINYINT(1) NOT NULL DEFAULT 0",  // pedir ao agente que recolha de novo
    'digests_json'    => "TEXT NULL",                 // digests das partes lentas do runtime que o PK tem
    'sched_json'      => "MEDIUMTEXT NULL",           // visão do escalonador no último heartbeat (livre, cache, modelos)
] as $col => $def) {
    $st = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='aiimg_servers' AND COLUMN_NAME=?");
    $st->execute([$col]);
    if (!$st->fetchColumn()) $pdo->exec("ALTER TABLE aiimg_servers ADD COLUMN `$col` $def");
}
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_releases (
    id INT AUTO_INCREMENT PRIMARY KEY,
    version VARCHAR(32) NOT NULL,
    manifest MEDIUMTEXT NOT NULL,
    manifest_sha CHAR(64) NOT NULL,
    signature VARCHAR(200) NOT NULL,
    status ENUM('draft','testing','approved','retired') NOT NULL DEFAULT 'draft',
    urgent TINYINT(1) NOT NULL DEFAULT 0,
    notes TEXT NULL,
    canary_server_id INT NULL,
    test_ok TINYINT NULL,
    test_result VARCHAR(255) NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    approved_by INT NULL,
    approved_at DATETIME NULL,
    UNIQUE KEY uk_version (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_release_files (
    release_id INT NOT NULL,
    name VARCHAR(64) NOT NULL,
    sha256 CHAR(64) NOT NULL,
    content MEDIUMBLOB NOT NULL,
    PRIMARY KEY (release_id, name)
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_history (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    eid VARCHAR(40) NOT NULL,
    at DATETIME NOT NULL,
    type VARCHAR(20) NOT NULL,
    version VARCHAR(32) NULL,
    from_version VARCHAR(32) NULL,
    detail VARCHAR(255) NULL,
    UNIQUE KEY uk_ev (server_id, eid),
    INDEX idx_srv (server_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_packages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(40) NOT NULL,
    version VARCHAR(32) NOT NULL,
    manifest MEDIUMTEXT NOT NULL,
    manifest_sha CHAR(64) NOT NULL,
    signature VARCHAR(200) NOT NULL,
    status ENUM('draft','approved','retired') NOT NULL DEFAULT 'draft',
    notes TEXT NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    approved_by INT NULL,
    approved_at DATETIME NULL,
    UNIQUE KEY uk_pkg (name, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_package_files (
    package_id INT NOT NULL,
    name VARCHAR(330) NOT NULL,
    sha256 CHAR(64) NOT NULL,
    content MEDIUMBLOB NOT NULL,
    PRIMARY KEY (package_id, name(190))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_recipes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    rid VARCHAR(40) NOT NULL,
    version VARCHAR(32) NOT NULL,
    title VARCHAR(120) NOT NULL,
    manifest MEDIUMTEXT NOT NULL,
    manifest_sha CHAR(64) NOT NULL,
    signature VARCHAR(200) NOT NULL,
    status ENUM('active','retired') NOT NULL DEFAULT 'active',
    checks_json TEXT NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_recipe (rid, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_installs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    recipe_id INT NOT NULL,
    rid VARCHAR(40) NOT NULL,
    version VARCHAR(32) NOT NULL,
    mode ENUM('dry_run','apply','verify','recover') NOT NULL,
    params_json TEXT NULL,
    status ENUM('awaiting','queued','sent','running','done','failed','cancelled','rejected') NOT NULL,
    requested_by INT NOT NULL,
    requested_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    approved_by INT NULL,
    approved_at DATETIME NULL,
    dry_run_id INT NULL,
    recover_of INT NULL,
    sent_at DATETIME NULL,
    started_at DATETIME NULL,
    ended_at DATETIME NULL,
    progress_json TEXT NULL,
    log MEDIUMTEXT NULL,
    result_json MEDIUMTEXT NULL,
    error VARCHAR(500) NULL,
    INDEX idx_srv (server_id, id),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_jobs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    type VARCHAR(110) NOT NULL,
    name VARCHAR(80) NOT NULL,
    params_json MEDIUMTEXT NULL,
    priority TINYINT NOT NULL DEFAULT 5,
    req_json TEXT NULL,
    pin_server_id INT NULL,
    server_id INT NULL,
    status ENUM('queued','assigned','running','completed','failed','cancelled','interrupted') NOT NULL DEFAULT 'queued',
    run_id CHAR(32) NULL,
    last_run CHAR(32) NULL,
    recover_of CHAR(32) NULL,
    cancel_requested TINYINT(1) NOT NULL DEFAULT 0,
    timeout_s INT NOT NULL DEFAULT 86400,
    inputs_json TEXT NULL,
    outputs_json TEXT NULL,
    max_attempts TINYINT NOT NULL DEFAULT 1,
    auto_recover TINYINT(1) NOT NULL DEFAULT 0,
    attempts INT NOT NULL DEFAULT 0,
    failures INT NOT NULL DEFAULT 0,
    progress_json TEXT NULL,
    log MEDIUMTEXT NULL,
    result_json MEDIUMTEXT NULL,
    error VARCHAR(500) NULL,
    exit_code INT NULL,
    created_by INT NOT NULL,
    creator_admin TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    assigned_at DATETIME NULL,
    started_at DATETIME NULL,
    ended_at DATETIME NULL,
    lease_expires DATETIME NULL,
    last_report DATETIME NULL,
    UNIQUE KEY uk_uuid (uuid),
    INDEX idx_queue (status, priority, id),
    INDEX idx_srv (server_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
foreach ([   // escalonador (schema 8)
    'category'          => "ENUM('interactive','batch','training') NOT NULL DEFAULT 'batch'",
    'preemptible'       => "TINYINT(1) NOT NULL DEFAULT 0",       // lote que pode ser suspenso para uma interactiva
    'preempt_requested' => "TINYINT(1) NOT NULL DEFAULT 0",
    'preemptions'       => "INT NOT NULL DEFAULT 0",
    'planned_server_id' => "INT NULL",                            // reserva do plano global (ainda não atribuída)
    'planned_gpus'      => "VARCHAR(100) NULL",                   // JSON [0,1] — GPUs reservadas no plano / na atribuição
    'planned_at'        => "DATETIME NULL",
    'sched_note'        => "VARCHAR(255) NULL",                   // porquê este servidor, ou porque ainda espera
] as $col => $def) {
    $st = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='aiimg_jobs' AND COLUMN_NAME=?");
    $st->execute([$col]);
    if (!$st->fetchColumn()) $pdo->exec("ALTER TABLE aiimg_jobs ADD COLUMN `$col` $def");
}
foreach (['aiimg_jobs' => ['log_ack' => 'BIGINT NULL', 'log_total' => 'BIGINT NULL', 'err_log' => 'MEDIUMTEXT NULL', 'err_ack' => 'BIGINT NULL', 'err_total' => 'BIGINT NULL'],
          'aiimg_installs' => ['log_ack' => 'BIGINT NULL', 'log_total' => 'BIGINT NULL', 'shell_device_id' => 'INT NULL']] as $tbl => $cols)   // registos incrementais (schema 9)
    foreach ($cols as $col => $def) {
        $st = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
        $st->execute([$tbl, $col]);
        if (!$st->fetchColumn()) $pdo->exec("ALTER TABLE $tbl ADD COLUMN `$col` $def");
    }
// métricas agregadas: res 0 = baldes de 5 min (2 dias), 1 = de 1 h (90 dias); gpu -1 = o servidor (CPU, RAM, disco)
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_metrics (
    server_id INT NOT NULL,
    res TINYINT NOT NULL,
    bucket INT UNSIGNED NOT NULL,
    gpu TINYINT NOT NULL,
    n SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    util_sum FLOAT NOT NULL DEFAULT 0,
    util_max FLOAT NULL,
    mem_used_max INT NULL,
    mem_total INT NULL,
    temp_max FLOAT NULL,
    disk_free_min INT UNSIGNED NULL,
    procs_max SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (server_id, res, bucket, gpu),
    INDEX idx_res (res, bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_alerts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    open_key VARCHAR(80) NULL,
    akey VARCHAR(80) NOT NULL,
    server_id INT NULL,
    kind VARCHAR(20) NOT NULL,
    severity ENUM('warning','critical') NOT NULL,
    message VARCHAR(255) NOT NULL,
    first_at DATETIME NOT NULL,
    last_at DATETIME NOT NULL,
    resolved_at DATETIME NULL,
    ack_by INT NULL,
    ack_at DATETIME NULL,
    UNIQUE KEY uk_open (open_key),
    INDEX idx_res (resolved_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_service_actions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    server_id INT NOT NULL,
    service VARCHAR(40) NOT NULL,
    force_restart TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('queued','sent','done','failed','refused','unknown') NOT NULL DEFAULT 'queued',
    requested_by INT NOT NULL,
    requested_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL,
    ended_at DATETIME NULL,
    detail VARCHAR(300) NULL,
    INDEX idx_srv (server_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_job_runs (
    run_id CHAR(32) PRIMARY KEY,
    job_id INT NOT NULL,
    server_id INT NOT NULL,
    attempt INT NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'assigned',
    recover_of CHAR(32) NULL,
    local_id VARCHAR(40) NULL,
    assigned_at DATETIME NOT NULL,
    started_at DATETIME NULL,
    ended_at DATETIME NULL,
    last_report DATETIME NULL,
    detail VARCHAR(255) NULL,
    INDEX idx_job (job_id),
    INDEX idx_srv (server_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_settings (k VARCHAR(40) PRIMARY KEY, v TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
foreach (['aiimg_releases', 'aiimg_packages'] as $tb) {   // resultado das verificações obrigatórias (JSON)
    $st = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='checks_json'");
    $st->execute([$tb]);
    if (!$st->fetchColumn()) $pdo->exec("ALTER TABLE `$tb` ADD COLUMN checks_json TEXT NULL");
}
// Armazenamento MinIO (schema 10): índice dos objectos guardados pelo PK/agentes (SHA-256 → duplicados) e permissões por bucket
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_store_objects (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    bucket VARCHAR(63) NOT NULL,
    okey VARCHAR(1024) NOT NULL,
    key_hash CHAR(64) NOT NULL,
    sha256 CHAR(64) NOT NULL,
    size BIGINT NOT NULL,
    name VARCHAR(255) NULL,
    content_type VARCHAR(100) NULL,
    created_by INT NULL,
    server_id INT NULL,
    run_id CHAR(32) NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uk_key (bucket, key_hash),
    INDEX idx_sha (sha256),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_store_perms (
    user_id INT NOT NULL,
    bucket VARCHAR(63) NOT NULL,
    level ENUM('none','read','write') NOT NULL,
    updated_by INT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (user_id, bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
ai_pj_schema($pdo);   // Projects (schema 11): projectos, membros, registos de datasets/modelos/…, referências, auditoria; projecto público (schema 35)
ai_ds_schema($pdo);   // Dataset Manager (schema 12): colecções, itens, datasets, versões, membros (splits)
ai_io_schema($pdo);   // importações/exportações (schema 14)
ai_an_schema($pdo);   // anotações (schema 13): revisões no formato pk-aiimage-annotation 1.x, dimensões das imagens
ai_on_schema($pdo);   // ontologias, correspondências, cobertura, agregados (schema 15)
ai_md_schema($pdo);   // derivados de imagens (schema 16)
ai_cx_schema($pdo);   // preferências por utilizador: contexto de trabalho (schema 17)
ai_ex_schema($pdo);   // Data Explorer: tags, selecções, índices de semelhança (schema 18)
ai_as_schema($pdo);   // Annotation Studio: quem está a editar, gravações (schema 19)
ai_emb_schema($pdo);  // Embeddings/índices/análises de semelhança (schema 23)
ai_sam_schema($pdo);  // SAM 3: pedidos, política de validação, lotes (schema 25)
ai_gd_schema($pdo);   // Grounding DINO: pedidos e lotes (schema 26)
ai_mr_schema($pdo);   // Model Registry: modelos, versões assinadas, pedidos aos agentes (schema 22)
ai_su_schema($pdo);   // Activação de modelos: dos pesos no MinIO até disponível nos servidores (schema 28)
ai_wf_schema($pdo);   // Workflow de anotação e revisão: tarefas, itens, eventos, comentários (schema 20)
ai_ag_schema($pdo);   // Agentic Labeling: execuções, planos, chamadas de ferramentas, registo, proveniência (schema 27), conversas do AI Assistant (schema 30)
ai_tr_schema($pdo);   // Training Manager: treinos, tarefas de treino e avaliação, métricas por época (schema 31)
ai_xp_schema($pdo);   // Experiments: análises de erros e exemplos (schema 32)
ai_gi_schema($pdo);   // Imagens sintéticas: pedidos e imagens geradas (schema 39)
ai_dt_schema($pdo);   // Anotar com um modelo guardado: pedidos do Annotation Studio (schema 37)
ai_ts_schema($pdo);   // Teacher–Student: estudos, ciclos, pseudo-labels, exportações e medições (schema 33)
ai_pl_schema($pdo);   // Pipelines: versões, execuções, nós, disparos e proveniência (schema 34)
ai_al_schema($pdo);   // Active Learning: ciclos, imagens escolhidas, motivos, medições antes/depois (schema 29)
$pdo->prepare("REPLACE INTO aiimg_settings (k, v) VALUES ('schema', ?)")->execute([AI_SCHEMA]);
}

function ai_setting(PDO $pdo, string $k, ?string $def = null): ?string {
    $st = $pdo->prepare("SELECT v FROM aiimg_settings WHERE k=?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? $def : $v;
}
function ai_set_setting(PDO $pdo, string $k, ?string $v): void {
    $pdo->prepare("REPLACE INTO aiimg_settings (k, v) VALUES (?, ?)")->execute([$k, $v]);
}
// ── armazenamento MinIO (lógica em aiimage_store.php) ──
class AiStPdoRepo implements AiStRepo {
    private PDO $pdo;
    public function __construct(PDO $pdo) { $this->pdo = $pdo; }
    public function obj(string $bucket, string $key): ?array {
        $st = $this->pdo->prepare("SELECT bucket, okey AS `key`, sha256, size, name FROM aiimg_store_objects WHERE bucket=? AND key_hash=?");
        $st->execute([$bucket, hash('sha256', $key)]);
        return $st->fetch() ?: null;
    }
    public function by_sha(string $sha): ?array {
        $st = $this->pdo->prepare("SELECT bucket, okey AS `key`, sha256, size, name FROM aiimg_store_objects WHERE sha256=? ORDER BY bucket='ai-raw' DESC, id LIMIT 1");
        $st->execute([$sha]);
        return $st->fetch() ?: null;
    }
    public function add(array $r): void {
        $this->pdo->prepare("INSERT IGNORE INTO aiimg_store_objects (bucket, okey, key_hash, sha256, size, name, content_type, created_by, server_id, run_id, created_at)
                             VALUES (?,?,?,?,?,?,?,?,?,?,NOW())")
            ->execute([$r['bucket'], $r['key'], hash('sha256', $r['key']), $r['sha256'], $r['size'], ($r['name'] ?? '') !== '' ? mb_substr($r['name'], 0, 255) : null,
                       ($r['ctype'] ?? '') !== '' ? substr($r['ctype'], 0, 100) : null, $r['user_id'] ?? null, $r['server_id'] ?? null, $r['run_id'] ?? null]);
    }
}
// [configuração normalizada, secret em claro ou '']
function ai_st_load(PDO $pdo): array {
    $secret = (string)(bk_decrypt(ai_setting($pdo, 'store_secret')) ?? '');
    return [ai_st_config(json_decode((string)ai_setting($pdo, 'store_config', '{}'), true), $secret !== ''), $secret];
}
function ai_st_rules(PDO $pdo): array {
    return $pdo->query("SELECT user_id, bucket, level FROM aiimg_store_perms")->fetchAll();
}
function ai_st_is_admin(PDO $pdo, int $uid): bool {
    $st = $pdo->prepare('SELECT 1 FROM admin_users WHERE user_id=? LIMIT 1');
    $st->execute([$uid]);
    return (bool)$st->fetchColumn();
}
function ai_st_levels(array $rules, int $uid, bool $admin): array {
    $o = [];
    foreach (array_keys(AI_ST_BUCKETS) as $b) $o[$b] = ai_st_level($rules, $uid, $admin, $b);
    return $o;
}

// devolve true se o evento é novo (os agentes reenviam eventos cujo ack se perdeu)
function ai_history(PDO $pdo, int $sid, string $type, ?string $ver, ?string $from, string $detail, ?string $eid = null, ?int $at = null): bool {
    $at = ($at && $at > 946684800 && $at < time() + 86400) ? $at : time();
    $st = $pdo->prepare("INSERT IGNORE INTO aiimg_history (server_id, eid, at, type, version, from_version, detail) VALUES (?,?,?,?,?,?,?)");
    $st->execute([$sid, $eid ?? ('pk-' . bin2hex(random_bytes(6))), date('Y-m-d H:i:s', $at), ai_str($type, 20),
                  $ver !== null ? ai_str($ver, 32) : null, $from !== null ? ai_str($from, 32) : null, ai_str($detail, 255)]);
    return $st->rowCount() > 0;
}
const AI_HISTORY_KEEP = 500;   // eventos por servidor
function ai_prune_history(PDO $pdo, int $sid): void {
    $st = $pdo->prepare("SELECT id FROM aiimg_history WHERE server_id=? ORDER BY id DESC LIMIT 1 OFFSET " . AI_HISTORY_KEEP);
    $st->execute([$sid]);
    if ($cut = $st->fetchColumn()) $pdo->prepare("DELETE FROM aiimg_history WHERE server_id=? AND id<=?")->execute([$sid, $cut]);
}

function ai_base_url(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host . $_SERVER['SCRIPT_NAME'];
}
function ai_release_file(PDO $pdo, int $rid, string $name): ?string {
    $st = $pdo->prepare("SELECT content FROM aiimg_release_files WHERE release_id=? AND name=?");
    $st->execute([$rid, $name]);
    $c = $st->fetchColumn();
    return $c === false ? null : $c;
}
function ai_release_files(PDO $pdo, int $rid): array {
    $st = $pdo->prepare("SELECT name, content FROM aiimg_release_files WHERE release_id=?");
    $st->execute([$rid]);
    return $st->fetchAll(PDO::FETCH_KEY_PAIR);
}
function ai_releases(PDO $pdo, ?array $status = null): array {
    $rows = $pdo->query("SELECT id, version, manifest_sha, signature, status, urgent, notes, canary_server_id, test_ok, test_result, checks_json,
                                created_by, created_at, approved_by, approved_at FROM aiimg_releases")->fetchAll();
    if ($status) $rows = array_values(array_filter($rows, fn($r) => in_array($r['status'], $status, true)));
    usort($rows, fn($a, $b) => version_compare($b['version'], $a['version']));   // mais recente primeiro
    return $rows;
}
// Release que este servidor deve ter (ou null) e porquê
function ai_target(PDO $pdo, array $s): array {
    if (ai_setting($pdo, 'updates_paused') === '1') return [null, 'actualizações suspensas (global)'];
    if ((int)$s['updates_paused']) return [null, 'actualizações suspensas neste servidor'];
    if ((int)($s['maintenance'] ?? 0)) return [null, 'servidor em manutenção'];
    $st = $pdo->prepare("SELECT * FROM aiimg_releases WHERE status='testing' AND canary_server_id=? LIMIT 1");
    $st->execute([$s['id']]);
    $r = $st->fetch();
    $why = 'em teste neste servidor';
    if (!$r) {
        $ap = ai_releases($pdo, ['approved']);
        if (!$ap) return [null, 'sem release aprovada'];
        $st = $pdo->prepare("SELECT * FROM aiimg_releases WHERE id=?");
        $st->execute([$ap[0]['id']]);
        $r = $st->fetch();
        $why = 'aprovada';
    }
    if ($s['failed_version'] && $s['failed_version'] === $r['version']) return [null, 'v' . $r['version'] . ' falhou neste servidor'];
    $m = json_decode((string)$r['manifest'], true);
    $met = $s['metrics_json'] ? json_decode($s['metrics_json'], true) : null;
    if ($p = ai_compat_problem(is_array($m['requires'] ?? null) ? $m['requires'] : [], $met, null)) return [null, 'v' . $r['version'] . ' incompatível: ' . $p];
    return [$r, $why];
}
// Script para instalar/migrar: placeholders preenchidos (o conteúdo assinado fica intacto na BD)
function ai_fill(array $files, array $s, string $pairCode): string {
    return strtr((string)($files[AI_ENTRY] ?? ''), [
        '__PK_BUNDLE__'    => ai_bundle($files),
        '__PK_API_URL__'   => ai_base_url(),
        '__PK_PAIR_CODE__' => $pairCode,
        '__PK_DEVICE__'    => preg_replace('/[^\w .\-]/u', '', $s['name']),
        '__PK_RUN_AS__'    => (string)($s['run_as'] ?? ''),
        '__PK_PUBKEY__'    => ai_pubkey(),
    ]);
}
// Última release aprovada; sem nenhuma, os ficheiros do disco só se passarem nas verificações (nunca ficheiros a meio de uma edição)
function ai_installer_files(PDO $pdo): array {
    $ap = ai_releases($pdo, ['approved']);
    if ($ap && ($f = ai_release_files($pdo, (int)$ap[0]['id'])) && isset($f[AI_ENTRY])) return $f;
    $f = ai_agent_files();
    if ($bad = ai_checks_failed(ai_release_checks($f, AI_ASSETS)))
        ai_err(503, "Ainda não há release aprovada e os ficheiros do agente no PK não passam nas verificações:\n- " . implode("\n- ", $bad));
    return $f;
}
function ai_release_problem(PDO $pdo, array $r): ?string {   // a release guardada continua íntegra e verificada?
    $ck = $r['checks_json'] ? json_decode($r['checks_json'], true) : null;
    if (is_array($ck) && ($bad = ai_checks_failed($ck))) return 'falhou nas verificações: ' . implode('; ', $bad);
    $st = $pdo->prepare("SELECT manifest, signature FROM aiimg_releases WHERE id=?");
    $st->execute([$r['id']]);
    $row = $st->fetch();
    return ai_stored_problem((string)$row['manifest'], (string)$row['signature'], ai_release_files($pdo, (int)$r['id']));
}
// Pacotes: última versão aprovada de cada nome
function ai_pkg_targets(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT id, name, version, manifest, manifest_sha, signature FROM aiimg_packages WHERE status='approved'")->fetchAll() as $p)
        if (!isset($out[$p['name']]) || version_compare($p['version'], $out[$p['name']]['version'], '>')) $out[$p['name']] = $p;
    ksort($out);
    return $out;
}
function ai_tags($t): ?string {   // "gpu, lab" ou ["gpu","lab"] → JSON (máx. 20, 30 caracteres cada)
    if ($t === null) return null;
    $list = is_array($t) ? $t : preg_split('/[,;]+/', (string)$t);
    $out = [];
    foreach ($list as $x) {
        $x = trim(preg_replace('/\s+/u', ' ', (string)$x));
        if ($x === '') continue;
        if (!preg_match('/^[\p{L}\p{N} _.:\/+#-]{1,30}$/u', $x)) ai_err(400, "Tag inválida: $x (letras, números, espaço e _ . : / + # -; máx. 30)");
        $out[mb_strtolower($x)] = $x;
    }
    if (count($out) > 20) ai_err(400, 'No máximo 20 tags');
    return json_encode(array_values($out), JSON_UNESCAPED_UNICODE);
}
function ai_valid_user(?string $u): ?string {
    $u = trim((string)$u);
    if ($u === '') return null;
    if (!preg_match('/^[a-z_][a-z0-9_.-]{0,31}$/', $u)) ai_err(400, 'Nome de utilizador Linux inválido (minúsculas, números, _ . -)');
    return $u;
}
function ai_n($v, ?float $min = null, ?float $max = null): ?float {
    if (!is_numeric($v)) return null;
    $v = (float)$v;
    if (!is_finite($v)) return null;
    if ($min !== null) $v = max($min, $v);
    if ($max !== null) $v = min($max, $v);
    return round($v, 2);
}
function ai_s($v, int $n, string $re = '/[\x00-\x1f<>]/u'): ?string {
    return is_scalar($v) && (string)$v !== '' ? ai_str(preg_replace($re, '', (string)$v), $n) : null;
}
function ai_ver($v): ?string { return is_string($v) && preg_match('/^\d+(\.\d+){0,3}$/', $v) ? $v : null; }
function ai_norm_metrics($m): ?array {
    if (!is_array($m)) return null;
    $kv = fn($x, $keys) => is_array($x) ? array_map(fn($k) => ai_n($x[$k] ?? null, 0), array_combine($keys, $keys)) : null;
    return [
        'cpu_pct' => ai_n($m['cpu_pct'] ?? null, 0, 100),
        'load'    => is_array($m['load'] ?? null) ? array_map(fn($x) => ai_n($x, 0), array_slice(array_values($m['load']), 0, 3)) : null,
        'cores'   => ai_n($m['cores'] ?? null, 1, 4096),
        'mem'     => $kv($m['mem'] ?? null, ['total', 'available']),
        'disk'    => $kv($m['disk'] ?? null, ['total', 'free']),
        'gpus'    => is_array($m['gpus'] ?? null) ? array_map(fn($g) => is_array($g) ? ['name' => ai_s($g['name'] ?? '', 80),
                        'util' => ai_n($g['util'] ?? null, 0, 100), 'mem_used' => ai_n($g['mem_used'] ?? null, 0),
                        'mem_total' => ai_n($g['mem_total'] ?? null, 0), 'temp' => ai_n($g['temp'] ?? null, -50, 200),
                        'power_w' => ai_n($g['power_w'] ?? null, 0, 5000)] : null,
                        array_slice(array_values($m['gpus']), 0, 16)) : null,
        'python'  => ai_ver($m['python'] ?? null),
        'uptime'  => ai_n($m['uptime'] ?? null, 0),
        'cpu_temp'=> ai_n($m['cpu_temp'] ?? null, -40, 150),
        'gpu_procs' => is_array($m['gpu_procs'] ?? null) ? array_values(array_filter(array_map(fn($p) => is_array($p) ? ['pid' => (int)ai_n($p['pid'] ?? 0, 0),
                        'name' => ai_s($p['name'] ?? '', 60), 'mem' => ai_n($p['mem'] ?? null, 0), 'gpu' => isset($p['gpu']) && is_numeric($p['gpu']) ? (int)$p['gpu'] : null] : null,
                        array_slice(array_values($m['gpu_procs']), 0, 30)))) : null,
    ];
}
const AI_FEATURES = ['packages', 'plugins', 'delta', 'inventory', 'maintenance', 'reserve', 'recipes', 'jobs', 'executor', 'log_inc', 'services', 'objstore', 'modelrt'];
const AI_SLOW = ['packages', 'plugins', 'storage', 'models', 'install', 'services', 'objstore'];   // + inventory (coluna própria)
function ai_norm_reserve($r): ?array {
    if (!is_array($r) || !$r) return null;
    $g = is_array($r['gpus'] ?? null) ? array_values(array_unique(array_map('intval', array_filter(array_slice($r['gpus'], 0, 64), fn($x) => is_numeric($x) && $x >= 0 && $x < 64)))) : [];
    $out = array_filter(['gpus' => $g, 'cpus' => ai_n($r['cpus'] ?? null, 0, 100000), 'mem_mb' => ai_n($r['mem_mb'] ?? null, 0), 'vram_mb' => ai_n($r['vram_mb'] ?? null, 0)],
                        fn($v) => $v !== null && $v !== []);
    return $out ?: null;
}
// Inventário: árvore genérica com limites (chaves simples, textos curtos sem <> nem controlo, listas curtas, profundidade 6)
// $text: resultados de instalações/tarefas, mostrados só com escape no browser — mantêm < > (ex.: "transformers>=4.40,<6")
// e quebras de linha; o resto (inventário…) continua sem < > nem caracteres de controlo.
function ai_norm_tree($v, int $depth = 0, bool $text = false) {
    if (is_bool($v) || $v === null) return $v;
    if (is_int($v) || is_float($v)) return is_finite((float)$v) ? $v : null;
    if (is_string($v)) return ($text ? ai_s($v, 2000, '/[\x00-\x08\x0b-\x1f\x7f]/u') : ai_s($v, 200)) ?? '';
    if (!is_array($v) || $depth > 6) return null;
    $out = [];
    $list = array_keys($v) === range(0, count($v) - 1);
    foreach (array_slice($v, 0, $list ? 64 : 80, true) as $k => $x) {
        if (!$list && !preg_match('/^[A-Za-z0-9_.\-]{1,40}$/', (string)$k)) continue;
        $out[$k] = ai_norm_tree($x, $depth + 1, $text);
    }
    return $list ? array_values($out) : $out;
}
// Progresso estruturado (pkagent_tasks.norm_progress): pct, msg, step, total, eta (s), metrics {nome: número}
function ai_norm_progress($p): ?array {
    if (!is_array($p)) return null;
    $o = ['pct' => ai_n($p['pct'] ?? null, 0, 100), 'msg' => ai_s($p['msg'] ?? '', 120)];
    foreach (['step', 'total', 'eta'] as $k) if (isset($p[$k]) && ($v = ai_n($p[$k], 0)) !== null) $o[$k] = (int)$v;
    if (is_array($p['metrics'] ?? null)) {
        $m = [];
        foreach (array_slice($p['metrics'], 0, 10, true) as $k => $v)
            if (is_string($k) && preg_match('/^[\w.\- ]{1,30}$/u', $k) && ($v = ai_n($v)) !== null) $m[$k] = round($v, 4);
        if ($m) $o['metrics'] = $m;
    }
    return $o;
}
function ai_norm_runtime(array $in): array {
    $b = is_array($in['busy'] ?? null) ? $in['busy'] : [];
    $r = is_array($in['release'] ?? null) ? $in['release'] : [];
    $jobs = [];
    foreach (array_slice(is_array($in['jobs'] ?? null) ? array_values($in['jobs']) : [], 0, 20) as $j) {
        if (!is_array($j)) continue;
        $jobs[] = ['id' => ai_s($j['id'] ?? '', 40, '/[^\w.\-]/'), 'name' => ai_s($j['name'] ?? '', 80),
                   'kind' => in_array($j['kind'] ?? '', ['train', 'infer', 'plugin', 'install', 'other'], true) ? $j['kind'] : 'other',
                   'plugin' => is_string($j['plugin'] ?? null) && preg_match('/^[a-z][a-z0-9_]{1,39}\.[A-Za-z_]\w{0,63}$/', $j['plugin']) ? $j['plugin'] : null,
                   'progress' => ai_norm_progress($j['progress'] ?? null),
                   'status' => in_array($j['status'] ?? '', ['starting', 'running', 'done', 'failed', 'lost'], true) ? $j['status'] : 'lost',
                   'pid' => ai_n($j['pid'] ?? null, 0), 'started' => ai_n($j['started'] ?? null, 0), 'ended' => ai_n($j['ended'] ?? null, 0),
                   'exit_code' => ai_n($j['exit_code'] ?? null, -1000, 1000), 'reserve' => ai_norm_reserve($j['reserve'] ?? null),
                   'uuid' => is_string($j['uuid'] ?? null) && preg_match(AI_JOB_UUID, $j['uuid']) ? $j['uuid'] : null,
                   'runtime' => in_array($j['runtime'] ?? '', ['process', 'docker'], true) ? $j['runtime'] : 'process',
                   'stop_reason' => in_array($j['stop_reason'] ?? '', ['cancelled', 'timeout', 'memory', 'output'], true) ? $j['stop_reason'] : null,
                   'adopted' => !empty($j['adopted'])];
    }
    $pk = [];
    foreach (array_slice(is_array($in['packages'] ?? null) ? $in['packages'] : [], 0, 50, true) as $n => $e) {
        if (!is_string($n) || !preg_match(AI_PKG_NAME, $n) || !is_array($e)) continue;
        $pk[$n] = ['version' => ai_ver($e['version'] ?? null), 'active' => !empty($e['active']),
                   'sha' => preg_match('/^[0-9a-f]{64}$/', (string)($e['sha'] ?? '')) ? $e['sha'] : null,
                   'failed' => array_values(array_filter(array_map('ai_ver', array_slice(is_array($e['failed'] ?? null) ? $e['failed'] : [], 0, 10))))];
    }
    $plugins = [];
    foreach (array_slice(is_array($in['plugins'] ?? null) ? array_values($in['plugins']) : [], 0, 100) as $p) {
        if (!is_array($p) || !preg_match('/^[a-z][a-z0-9_]{1,39}\.[A-Za-z_]\w{0,63}$/', (string)($p['id'] ?? ''))) continue;
        if (!empty($p['invalid'])) continue;   // manifesto inválido no agente: não conta como instalado
        [$ex] = ai_plugin_spec(['runtime' => $p['runtime'] ?? 'python', 'params' => $p['params'] ?? null, 'additional_params' => $p['additional_params'] ?? false,
                                'resources' => $p['resources'] ?? [], 'timeout' => $p['timeout'] ?? null,
                                'venv' => ($p['runtime'] ?? '') === 'venv' ? ['name' => 'x'] : null, 'docker' => ($p['runtime'] ?? '') === 'docker' ? ['image' => 'x'] : null]);
        if (!isset($p['params'])) unset($ex['params']);
        $plugins[] = ['id' => $p['id'], 'version' => ai_ver($p['version'] ?? null), 'kind' => ai_s($p['kind'] ?? '', 10, '/[^a-z]/'),
                      'description' => ai_s($p['description'] ?? '', 200), 'runtime' => $ex['runtime'] ?? 'python',
                      'params' => $ex['params'] ?? null, 'additional_params' => !empty($ex['additional_params']), 'resources' => $ex['resources'] ?? null,
                      'timeout' => $ex['timeout'] ?? null, 'image' => is_string($p['image'] ?? null) ? ai_s($p['image'], 200) : null,
                      'unavailable' => is_string($p['unavailable'] ?? null) && $p['unavailable'] !== '' ? ai_s($p['unavailable'], 200) : null];
    }
    $sto = is_array($in['storage'] ?? null) ? $in['storage'] : [];
    $areas = [];
    foreach (['datasets', 'models', 'results', 'cache'] as $a)
        if (is_array($sto['areas'][$a] ?? null)) $areas[$a] = ['bytes' => ai_n($sto['areas'][$a]['bytes'] ?? null, 0), 'files' => ai_n($sto['areas'][$a]['files'] ?? null, 0),
                                                           'complete' => !empty($sto['areas'][$a]['complete'])];
    $mo = is_array($in['models'] ?? null) ? $in['models'] : [];
    $models = [];
    foreach (array_slice(is_array($mo['items'] ?? null) ? $mo['items'] : [], 0, 50) as $m)
        if (is_array($m)) $models[] = ['name' => ai_s($m['name'] ?? '', 64, '/[^\w.\-]/'), 'version' => ai_s($m['version'] ?? '', 64, '/[^\w.\-]/'),
                                       'framework' => ai_s($m['framework'] ?? '', 40), 'size' => ai_n($m['size'] ?? null, 0), 'created' => ai_n($m['created'] ?? null, 0)];
    $ins = is_array($in['install'] ?? null) ? $in['install'] : [];
    $perGpu = [];
    foreach (array_slice(is_array($b['per_gpu'] ?? null) ? $b['per_gpu'] : [], 0, 16, true) as $i => $g)
        if (is_numeric($i) && is_array($g)) $perGpu[(string)(int)$i] = ['procs' => (int)ai_n($g['procs'] ?? 0, 0), 'mem' => ai_n($g['mem'] ?? null, 0)];
    return [
        'features' => array_values(array_intersect(AI_FEATURES, is_array($in['features'] ?? null) ? $in['features'] : [])),
        'packages' => $pk ?: null, 'plugins' => $plugins,
        'storage' => $sto ? ['disk' => is_array($sto['disk'] ?? null) ? ['total' => ai_n($sto['disk']['total'] ?? null, 0), 'free' => ai_n($sto['disk']['free'] ?? null, 0)] : null,
                             'areas' => $areas, 'cached' => ai_sched_norm_cached($sto['cached'] ?? null)] : null,
        'models' => $mo ? ['count' => (int)ai_n($mo['count'] ?? 0, 0), 'items' => $models] : null,
        'install' => $ins ? ['mode' => in_array($ins['mode'] ?? '', ['user', 'system', 'none'], true) ? $ins['mode'] : null,
                             'kill_mode' => in_array($ins['kill_mode'] ?? '', ['process', 'control-group'], true) ? $ins['kill_mode'] : null,
                             'systemd' => !empty($ins['systemd'])] : null,
        'busy' => ['busy' => !empty($b['busy']), 'jobs' => (int)ai_n($b['jobs'] ?? 0, 0), 'gpu_procs' => (int)ai_n($b['gpu_procs'] ?? 0, 0),
                   'per_gpu' => $perGpu ?: null, 'reserved' => is_array($b['reserved'] ?? null) ? (ai_norm_reserve($b['reserved']) ?? []) + ['jobs' => (int)ai_n($b['reserved']['jobs'] ?? 0, 0)] : null],
        'jobs' => $jobs,
        'services' => is_array($in['services'] ?? null) ? array_values(array_filter(array_map(fn($x) => is_array($x) && isset(AI_SERVICES[$x['id'] ?? ''])
                        ? ['id' => $x['id'], 'title' => AI_SERVICES[$x['id']], 'allowed' => !empty($x['allowed']), 'state' => ai_s($x['state'] ?? '', 20, '/[^a-z\-]/')] : null,
                        array_slice($in['services'], 0, 10)))) : null,
        // ligação deste agente ao MinIO (verificada pelo agente; endereço /minio/health/live)
        'objstore' => is_array($in['objstore'] ?? null) ? ['ok' => !empty($in['objstore']['ok']), 'error' => ai_str($in['objstore']['error'] ?? '', 200),
                       'ms' => ai_n($in['objstore']['ms'] ?? null, 0, 600000), 'at' => ai_n($in['objstore']['at'] ?? null, 0),
                       'cache' => is_array($in['objstore']['cache'] ?? null) ? ['bytes' => ai_n($in['objstore']['cache']['bytes'] ?? null, 0), 'files' => ai_n($in['objstore']['cache']['files'] ?? null, 0),
                                                                                 'max' => ai_n($in['objstore']['cache']['max'] ?? null, 0)] : null] : null,
        'modelrt' => ai_mr_norm_report($in['modelrt'] ?? null),
        'release' => ['current' => ai_ver($r['current'] ?? null), 'previous' => ai_ver($r['previous'] ?? null), 'pending' => ai_ver($r['pending'] ?? null),
                      'deferred' => ai_ver($r['deferred'] ?? null),
                      'failed' => array_values(array_filter(array_map('ai_ver', array_slice(is_array($r['failed'] ?? null) ? $r['failed'] : [], 0, 20))))],
    ];
}
function ai_clean_json($m, int $max = 16000): ?string {
    if (!is_array($m)) return null;
    $j = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return ($j !== false && strlen($j) <= $max) ? $j : null;
}

// ── Job Manager distribuído: funções puras (testadas sem MySQL em tests/aiimage/test_jobs.php) ──
// Uma tarefa (aiimg_jobs, identificada por UUID) tem execuções (aiimg_job_runs, run_id de 32 hex). O PK atribui
// uma execução a um servidor no heartbeat do agente e dá-lhe um lease; cada relatório da execução actual renova-o.
// Sem notícias durante o lease → "interrupted" (o agente não a pára: continua a correr e é reconciliada quando a
// ligação voltar). Relatórios de execuções que já não são a actual recebem job_abort. O tipo é um plugin de um
// pacote assinado ("pacote.plugin"): o Job Manager nunca executa comandos livres.
const AI_JOB_STATES = ['queued', 'assigned', 'running', 'completed', 'failed', 'cancelled', 'interrupted'];
const AI_JOB_FINAL = ['completed', 'failed', 'cancelled'];
const AI_JOB_REP = ['accepted', 'running', 'completed', 'failed', 'cancelled', 'interrupted', 'rejected'];
const AI_JOB_REP_FINAL = ['completed', 'failed', 'cancelled', 'interrupted', 'rejected'];
const AI_JOB_LEASE = 300;          // s sem relatórios até uma execução em curso passar a "interrupted"
const AI_JOB_ASSIGN_LEASE = 120;   // s para o agente confirmar uma atribuição antes de a tarefa voltar à fila
const AI_JOB_TYPE = '/^[a-z][a-z0-9_]{1,39}\.[A-Za-z_]\w{0,63}$/';
const AI_JOB_UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
const AI_JOB_RUN = '/^[0-9a-f]{32}$/';
const AI_JOB_REF_KINDS = ['s3', 'path', 'model', 'dataset', 'job', 'url'];
const AI_JOB_TAG = '/^[\w.\-]{1,30}$/u';
// colunas lidas pela API (top-level: uma const só existe depois de a execução passar por ela — os pedidos agent_* saem antes do fim do ficheiro)
const AI_INSTALL_COLS = "id, shell_device_id, server_id, rid, version, mode, params_json, status, requested_by, requested_at, approved_by, approved_at, dry_run_id, recover_of,
                         sent_at, started_at, ended_at, progress_json, error";
const AI_JOB_COLS = 'id, uuid, type, name, params_json, priority, req_json, pin_server_id, server_id, status, run_id, last_run, recover_of, cancel_requested,
                     timeout_s, inputs_json, outputs_json, max_attempts, auto_recover, attempts, failures, progress_json, error, exit_code, created_by,
                     created_at, assigned_at, started_at, ended_at, lease_expires, last_report,
                     category, preemptible, preempt_requested, preemptions, planned_server_id, planned_gpus, planned_at, sched_note';

function ai_uuid4(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
}
function ai_job_int($v, int $min, int $max, int $def): ?int {   // null = inválido
    if ($v === null || $v === '') return $def;
    if (!is_numeric($v) || (float)$v != (int)$v) return null;
    $v = (int)$v;
    return $v < $min || $v > $max ? null : $v;
}
// Referências para entradas/resultados: [{"kind": "s3", "ref": "bucket/chave", "name": "…"}] ou "s3:bucket/chave" (máx. 20)
function ai_job_refs($v, string $what): array {   // [refs, erro]
    if ($v === null || $v === '' || $v === []) return [[], null];
    if (is_string($v)) $v = preg_split('/\r?\n/', trim($v));
    if (!is_array($v) || count($v) > 20) return [null, "$what: lista de no máximo 20 referências"];
    $out = [];
    foreach (array_values($v) as $i => $x) {
        if (is_string($x)) {
            if (trim($x) === '') continue;
            if (!preg_match('/^([a-z0-9]+):(.+)$/s', trim($x), $m)) return [null, "$what #" . ($i + 1) . ": usa tipo:referência (ex.: s3:bucket/chave)"];
            $x = ['kind' => $m[1], 'ref' => $m[2]];
        }
        if (!is_array($x) || !in_array($x['kind'] ?? '', AI_JOB_REF_KINDS, true)) return [null, "$what #" . ($i + 1) . ': tipo inválido (' . implode(', ', AI_JOB_REF_KINDS) . ')'];
        $ref = (string)($x['ref'] ?? '');
        if ($ref === '' || mb_strlen($ref) > 500 || preg_match('/[\x00-\x1f]/', $ref)) return [null, "$what #" . ($i + 1) . ': referência vazia, longa ou com caracteres de controlo'];
        if ($x['kind'] === 'job' && !preg_match(AI_JOB_UUID, $ref)) return [null, "$what #" . ($i + 1) . ': job:<UUID de outra tarefa>'];
        if ($x['kind'] === 'url' && !preg_match('#^https?://#i', $ref)) return [null, "$what #" . ($i + 1) . ': url tem de começar por http(s)://'];
        $out[] = ['kind' => $x['kind'], 'ref' => $ref, 'name' => mb_substr(preg_replace('/[\x00-\x1f<>]/u', '', (string)($x['name'] ?? '')), 0, 60)];
    }
    return [$out, null];
}
// Pedido de lançamento → especificação normalizada. [spec, erro]
// ── Executor genérico (agente 2.5+): o que um plugin declara no package.json, validado aqui (verificação
// obrigatória do pacote, manifesto assinado) e no agente (pkagent_executor.norm_plugin — mesmas regras).
// runtime python | venv | docker; params = esquema dos parâmetros; resources = reserva mínima; timeout (s).
const AI_PLUGIN_RUNTIMES = ['python', 'venv', 'docker'];
const AI_PARAM_TYPES = ['str', 'int', 'float', 'bool', 'enum', 'list', 'path'];
const AI_PARAM_AREAS = ['datasets', 'results', 'models', 'cache'];
function ai_is_num($v): bool { return (is_int($v) || is_float($v)) && is_finite((float)$v); }
// Esquema de um parâmetro → [normalizado, erro]
function ai_param_def(string $name, $d): array {
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,39}$/', $name) || !is_array($d)) return [null, "parâmetro $name inválido"];
    $t = $d['type'] ?? null;
    if (!in_array($t, AI_PARAM_TYPES, true)) return [null, "parâmetro $name: tipo " . json_encode($t) . ' desconhecido'];
    $e = ['type' => $t, 'required' => !empty($d['required']), 'description' => mb_substr((string)($d['description'] ?? ''), 0, 200)];
    foreach (['min', 'max'] as $k) if (isset($d[$k])) {
        if (!ai_is_num($d[$k])) return [null, "parâmetro $name: $k tem de ser número"];
        $e[$k] = $d[$k];
    }
    if ($t === 'str') {
        $e['max_len'] = (int)($d['max_len'] ?? 1000);
        if (!empty($d['pattern'])) {
            if (!is_string($d['pattern']) || @preg_match('/' . str_replace('/', '\/', $d['pattern']) . '/u', '') === false) return [null, "parâmetro $name: pattern inválido"];
            $e['pattern'] = $d['pattern'];
        }
    }
    if ($t === 'enum') {
        $v = $d['values'] ?? null;
        if (!is_array($v) || !$v || array_filter($v, fn($x) => !is_string($x))) return [null, "parâmetro $name: enum sem values"];
        $e['values'] = array_slice(array_values($v), 0, 100);
    }
    if ($t === 'list') {
        $it = $d['items'] ?? 'str';
        if (!in_array($it, ['str', 'int', 'float'], true)) return [null, "parâmetro $name: items tem de ser str, int ou float"];
        $e['items'] = $it;
        $e['max_items'] = (int)($d['max_items'] ?? 100);
    }
    if ($t === 'path') {
        $a = $d['area'] ?? 'datasets';
        $m = $d['must'] ?? 'any';
        if (!in_array($a, AI_PARAM_AREAS, true)) return [null, "parâmetro $name: área " . json_encode($a) . ' desconhecida'];
        if (!in_array($m, ['file', 'dir', 'any'], true)) return [null, "parâmetro $name: must inválido"];
        $e['area'] = $a;
        $e['must'] = $m;
    }
    if (array_key_exists('default', $d)) {
        if (($err = ai_param_value($name, $e, $d['default'], $v)) !== null) return [null, "default de $err"];
        $e['default'] = $v;
    }
    return [$e, null];
}
// Valida um valor (sem resolver caminhos: o agente confirma que existem). null = ok ($out = valor limpo); senão o erro.
function ai_param_value(string $name, array $d, $v, &$out): ?string {
    $out = $v;
    switch ($d['type']) {
        case 'str':
            if (!is_string($v) || mb_strlen($v) > ($d['max_len'] ?? 1000)) return "$name: texto até " . ($d['max_len'] ?? 1000) . ' caracteres';
            if (!empty($d['pattern']) && !preg_match('/^(?:' . str_replace('/', '\/', $d['pattern']) . ')$/u', $v)) return "$name: não corresponde ao padrão {$d['pattern']}";
            return null;
        case 'int': case 'float':
            if (is_string($v) && preg_match('/^-?\d+(\.\d+)?$/', trim($v))) $v = (float)$v;
            if (!ai_is_num($v)) return "$name: não é número";
            if ($d['type'] === 'int' && floor((float)$v) != $v) return "$name: não é inteiro";
            if ((isset($d['min']) && $v < $d['min']) || (isset($d['max']) && $v > $d['max'])) return "$name: fora dos limites";
            $out = $d['type'] === 'int' ? (int)$v : (float)$v;
            return null;
        case 'bool':
            if (is_bool($v)) return null;
            if (in_array($v, ['true', 'false', 0, 1], true)) { $out = $v === 'true' || $v === 1; return null; }
            return "$name: tem de ser true/false";
        case 'enum':
            return in_array($v, $d['values'], true) ? null : "$name: um de: " . implode(', ', $d['values']);
        case 'list':
            if (!is_array($v) || ($v && array_keys($v) !== range(0, count($v) - 1)) || count($v) > $d['max_items']) return "$name: lista até {$d['max_items']} elementos";
            $it = array_filter(['type' => $d['items'], 'min' => $d['min'] ?? null, 'max' => $d['max'] ?? null], fn($x) => $x !== null);
            $o = [];
            foreach ($v as $x) { if (($e = ai_param_value($name, $it, $x, $c)) !== null) return $e; $o[] = $c; }
            $out = $o;
            return null;
        case 'path':
            if (!is_string($v) || trim($v) === '' || strlen($v) > 500 || strpos($v, "\0") !== false) return "$name: caminho inválido";
            $parts = [];
            foreach (explode('/', str_replace('\\', '/', trim($v))) as $seg) {
                if ($seg === '' || $seg === '.') continue;
                if ($seg === '..') { if (!$parts) return "$name: o caminho tem de ficar dentro da área {$d['area']}"; array_pop($parts); continue; }
                $parts[] = $seg;
            }
            $out = $parts ? implode('/', $parts) : '.';
            return null;
    }
    return "$name: tipo desconhecido";
}
// Entrada "plugins.<id>" do package.json → [especificação do executor, erro]
function ai_plugin_spec($p): array {
    if (!is_array($p)) return [null, 'tem de ser um objecto'];
    $rt = $p['runtime'] ?? 'python';
    if (!in_array($rt, AI_PLUGIN_RUNTIMES, true)) return [null, 'runtime ' . json_encode($rt) . ' desconhecido (python, venv ou docker)'];
    $o = ['runtime' => $rt];
    if (isset($p['params'])) {
        if (!is_array($p['params']) || count($p['params']) > 40 || ($p['params'] && array_keys($p['params']) === range(0, count($p['params']) - 1)))
            return [null, 'params tem de ser um objecto (máx. 40 parâmetros)'];
        $sc = [];
        foreach ($p['params'] as $n => $d) { [$e, $err] = ai_param_def((string)$n, $d); if ($err) return [null, $err]; $sc[$n] = $e; }
        $o['params'] = (object)$sc;
    }
    if (!empty($p['additional_params'])) $o['additional_params'] = true;
    $res = $p['resources'] ?? [];
    if (!is_array($res)) return [null, 'resources tem de ser um objecto'];
    $r = [];
    foreach (['cpus' => [0, 1024], 'mem_mb' => [0, 16777216], 'gpus' => [0, 16], 'vram_mb' => [0, 4194304]] as $k => [$lo, $hi]) {
        if (!isset($res[$k]) || $res[$k] === 0) continue;
        $v = $res[$k];
        if (!ai_is_num($v) || $v < $lo || $v > $hi || ($k !== 'cpus' && floor((float)$v) != $v)) return [null, "resources.$k inválido"];
        $r[$k] = $k === 'cpus' ? (float)$v : (int)$v;
    }
    if ($r) $o['resources'] = $r;
    if (isset($p['timeout'])) {
        if (!is_int($p['timeout']) || $p['timeout'] < 10 || $p['timeout'] > 30 * 86400) return [null, 'timeout: inteiro entre 10 s e 30 dias'];
        $o['timeout'] = $p['timeout'];
    }
    if ($rt === 'venv') {
        $v = $p['venv'] ?? [];
        if (is_string($v)) $v = ['name' => $v];
        if (!is_array($v) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/', (string)($v['name'] ?? ''))) return [null, 'venv: nome inválido'];
        $o['venv'] = ['name' => $v['name'], 'create' => !empty($v['create']), 'system_site' => !empty($v['system_site'])];
    }
    if ($rt === 'docker') {
        $d = $p['docker'] ?? [];
        if (!is_array($d) || !preg_match('#^[a-z0-9][a-z0-9._/-]{0,199}(:[A-Za-z0-9._-]{1,128})?(@sha256:[a-f0-9]{64})?$#', (string)($d['image'] ?? ''))) return [null, 'docker: imagem inválida'];
        $py = $d['python'] ?? 'python3';
        if (!is_string($py) || !preg_match('/^python3?(\.\d{1,2})?$/', $py)) return [null, 'docker: python tem de ser python3 ou python3.X'];
        if (!in_array($d['pull'] ?? 'missing', ['missing', 'never'], true)) return [null, 'docker: pull tem de ser missing ou never'];
        $o['docker'] = ['image' => $d['image'], 'python' => $py, 'network' => !empty($d['network']), 'gpu' => !empty($d['gpu']), 'pull' => $d['pull'] ?? 'missing'];
    }
    return [$o, null];
}
// Parâmetros de uma tarefa contra o esquema do plugin (null = plugin sem esquema). [limpos, erro]
function ai_param_check($schema, array $params, bool $additional = false): array {
    if ($schema === null) return [$params, null];
    $schema = (array)$schema;
    $unknown = array_diff(array_keys($params), array_keys($schema));
    if ($unknown && !$additional) return [null, 'parâmetro(s) desconhecido(s): ' . implode(', ', $unknown)];
    $out = array_intersect_key($params, array_flip($unknown));
    foreach ($schema as $n => $d) {
        $d = (array)$d;
        if (!isset($params[$n])) {
            if (!empty($d['required'])) return [null, "$n: obrigatório"];
            if (array_key_exists('default', $d)) $out[$n] = $d['default'];
            continue;
        }
        if (($e = ai_param_value((string)$n, $d, $params[$n], $v)) !== null) return [null, $e];
        $out[$n] = $v;
    }
    return [$out, null];
}
// Requisitos efectivos de uma tarefa: o máximo entre os pedidos e a reserva mínima declarada pelo plugin
function ai_plugin_need(array $req, ?array $plugin): array {
    foreach ((array)($plugin['resources'] ?? []) as $k => $v)
        if (in_array($k, ['cpus', 'mem_mb', 'gpus', 'vram_mb'], true) && (float)$v > (float)($req[$k] ?? 0)) $req[$k] = $k === 'cpus' ? (int)ceil((float)$v) : (int)$v;
    if (!empty($req['vram_mb']) && empty($req['gpus'])) $req['gpus'] = 1;
    return $req;
}
function ai_job_spec(array $in): array {
    $type = (string)($in['type'] ?? '');
    if (!preg_match(AI_JOB_TYPE, $type)) return [null, 'Tipo inválido: tem de ser um plugin instalado (pacote.plugin).'];
    if (isset($in['uuid']) && $in['uuid'] !== '' && !preg_match(AI_JOB_UUID, (string)$in['uuid'])) return [null, 'UUID inválido (tem de ser UUID v4 em minúsculas).'];
    $p = $in['params'] ?? [];
    if (is_object($p)) $p = (array)$p;   // chamadas internas (Explorer, Preparar imagens, embeddings) passam (object)[] para serializar como {}
    if (is_string($p)) { $p = trim($p) === '' ? [] : json_decode($p, true); if (!is_array($p)) return [null, 'Parâmetros: JSON inválido.']; }
    if (!is_array($p) || ($p && array_keys($p) === range(0, count($p) - 1))) return [null, 'Parâmetros: tem de ser um objecto JSON.'];
    $pj = json_encode((object)$p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 16);
    if ($pj === false || strlen($pj) > 65536) return [null, 'Parâmetros: JSON demasiado grande (máx. 64 KB) ou profundo.'];
    $prio = ai_job_int($in['priority'] ?? null, 0, 9, 5);
    if ($prio === null) return [null, 'Prioridade: inteiro de 0 (baixa) a 9 (alta).'];
    $timeout = ai_job_int($in['timeout'] ?? null, 60, 30 * 86400, 86400);
    if ($timeout === null) return [null, 'Timeout: entre 60 s e 30 dias.'];
    $att = ai_job_int($in['max_attempts'] ?? null, 1, 10, 1);
    if ($att === null) return [null, 'Tentativas: entre 1 e 10.'];
    $r = is_array($in['requirements'] ?? null) ? $in['requirements'] : [];
    $req = [];
    foreach (['gpus' => [0, 16], 'vram_mb' => [0, 1048576], 'mem_mb' => [0, 67108864], 'cpus' => [0, 4096], 'disk_mb' => [0, 1073741824]] as $k => [$lo, $hi]) {
        $v = ai_job_int($r[$k] ?? null, $lo, $hi, 0);
        if ($v === null) return [null, "Requisito $k: inteiro entre $lo e $hi."];
        if ($v) $req[$k] = $v;
    }
    if (!empty($req['vram_mb']) && empty($req['gpus'])) $req['gpus'] = 1;
    $tags = $r['tags'] ?? [];
    if (is_string($tags)) $tags = preg_split('/[\s,]+/', trim($tags), -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($tags) || count($tags) > 10) return [null, 'Etiquetas: no máximo 10.'];
    foreach ($tags as $t) if (!is_string($t) || !preg_match(AI_JOB_TAG, $t)) return [null, 'Etiqueta inválida: ' . (is_string($t) ? $t : '?')];
    if ($tags) $req['tags'] = array_values(array_unique(array_map('mb_strtolower', $tags)));
    $models = $r['models'] ?? [];
    if (is_string($models)) $models = preg_split('/[\s,]+/', trim($models), -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($models) || count($models) > 10) return [null, 'Modelos: no máximo 10.'];
    foreach ($models as $mv) if (!is_string($mv) || !preg_match('/^[\w.\-]{1,64}(:[\w.\-]{1,64})?$/', $mv)) return [null, 'Modelo inválido (nome ou nome:versão): ' . (is_string($mv) ? $mv : '?')];
    if ($models) $req['models'] = array_values(array_unique($models));
    $cat = $in['category'] ?? null;
    if ($cat !== null && $cat !== '' && !in_array($cat, AI_JOB_CATS, true)) return [null, 'Categoria: interactive, batch ou training.'];
    [$inputs, $e] = ai_job_refs($in['inputs'] ?? null, 'Entradas');
    if ($e) return [null, $e];
    [$outputs, $e] = ai_job_refs($in['outputs'] ?? null, 'Resultados');
    if ($e) return [null, $e];
    $sid = $in['server_id'] ?? null;
    if ($sid !== null && $sid !== '' && $sid !== 0 && (!is_numeric($sid) || (int)$sid <= 0)) return [null, 'Servidor inválido.'];
    $name = trim(preg_replace('/[\x00-\x1f<>]/u', '', (string)($in['name'] ?? '')));
    return [['uuid' => isset($in['uuid']) && $in['uuid'] !== '' ? (string)$in['uuid'] : null, 'type' => $type,
             'name' => mb_substr($name !== '' ? $name : $type, 0, 80), 'params' => $pj, 'priority' => $prio, 'req' => $req,
             'server_id' => $sid ? (int)$sid : null, 'timeout' => $timeout, 'inputs' => $inputs, 'outputs' => $outputs,
             'max_attempts' => $att, 'auto_recover' => !empty($in['auto_recover']),
             'category' => $cat ?: null, 'preemptible' => !empty($in['preemptible']) && ($cat ?: 'batch') === 'batch'], null];
}
// Criar uma tarefa (job_create e as importações/exportações de datasets). Idempotente pelo UUID.
function ai_job_create(PDO $pdo, array $in, int $uid, bool $isAdmin): array {
    [$spec, $e] = ai_job_spec($in);
    if ($e) ai_err(422, $e);
    if ($spec['server_id']) {
        $srvRow = ai_server($pdo, $spec['server_id'], $uid, $isAdmin);
        if (!$srvRow['token_hash']) ai_err(409, 'Esse servidor ainda não está emparelhado.');
    }
    $uuid = $spec['uuid'] ?? ai_uuid4();
    $st = $pdo->prepare("SELECT id, created_by, type FROM aiimg_jobs WHERE uuid=?");
    $st->execute([$uuid]);
    if ($ex = $st->fetch()) {
        if ((int)$ex['created_by'] !== $uid || $ex['type'] !== $spec['type']) ai_err(409, 'Já existe outra tarefa com este UUID.');
        return ['ok' => true, 'uuid' => $uuid, 'id' => (int)$ex['id'], 'existing' => true];
    }
    $have = false;   // algum servidor tem o tipo instalado? (só aviso: um pacote pode ser instalado depois)
    $plugin = null;  // esquema dos parâmetros reportado pelo agente (o agente valida de novo antes de executar)
    $pinfo = null;
    foreach ($pdo->query("SELECT runtime_json FROM aiimg_servers WHERE token_hash IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $rj) {
        $p = $rj ? (array_column((json_decode($rj, true) ?: [])['plugins'] ?? [], null, 'id')[$spec['type']] ?? null) : null;
        if ($p) { $have = true; $pinfo = $pinfo ?? $p; if (isset($p['params']) && !$plugin) $plugin = $p; }
    }
    $stRules = ai_st_rules($pdo);   // entradas/resultados nos buckets do AI Image: permissões de quem cria
    if ($e = ai_st_refs_problem($spec['inputs'], $spec['outputs'], fn($b) => ai_st_level($stRules, $uid, $isAdmin, $b))) ai_err(422, $e);
    $cat = ai_sched_category($spec['category'], $pinfo ?? null);   // sem categoria: plugin de treino → training; resto → batch
    if ($plugin) {
        [$clean, $e] = ai_param_check($plugin['params'], json_decode($spec['params'], true) ?: [], !empty($plugin['additional_params']));
        if ($e) ai_err(422, "Parâmetros de {$spec['type']}: $e");
        $spec['params'] = json_encode((object)$clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $pdo->prepare("INSERT INTO aiimg_jobs (uuid, type, name, params_json, priority, req_json, pin_server_id, timeout_s, inputs_json, outputs_json,
                   max_attempts, auto_recover, created_by, creator_admin, category, preemptible) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$uuid, $spec['type'], $spec['name'], $spec['params'], $spec['priority'], json_encode((object)$spec['req']), $spec['server_id'],
                   $spec['timeout'], json_encode($spec['inputs'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                   json_encode($spec['outputs'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $spec['max_attempts'], (int)$spec['auto_recover'], $uid, (int)$isAdmin,
                   $cat, (int)($spec['preemptible'] && $cat === 'batch')]);
    if ($cat === 'interactive') ai_set_setting($pdo, 'sched_interactive_at', (string)time());   // heartbeats de 5 s durante 10 min
    return ['ok' => true, 'uuid' => $uuid, 'id' => (int)$pdo->lastInsertId(),
             'warning' => $have ? null : "Nenhum servidor emparelhado tem o plugin {$spec['type']}: a tarefa fica em fila até um ter."];
}
// O servidor pode receber a tarefa? null = sim; senão o motivo. $srv: id, owner_id, maintenance, plugins (ids),
// gpus ([{mem_total MiB}]), mem_kb, cores, tags, cap (do agente: max, running, free_gpus, accepting)
function ai_job_match(array $job, array $srv): ?string {
    $req = $job['req'] ?? [];
    if (!empty($job['server_id']) && (int)$job['server_id'] !== (int)$srv['id']) return 'fixada noutro servidor';
    if (empty($job['creator_admin']) && (int)($srv['owner_id'] ?? 0) !== (int)($job['created_by'] ?? -1)) return 'sem permissão neste servidor';
    if (!empty($srv['maintenance'])) return 'servidor em manutenção';
    $cap = $srv['cap'] ?? null;
    if (!is_array($cap) || empty($cap['accepting'])) return 'servidor sem capacidade';
    if ((int)($cap['running'] ?? 0) >= (int)($cap['max'] ?? 0)) return 'servidor sem capacidade';
    if (!in_array($job['type'], $srv['plugins'] ?? [], true)) return 'tipo não instalado no servidor';
    $pl = $srv['pinfo'][$job['type']] ?? null;
    if (!empty($pl['unavailable'])) return 'plugin indisponível: ' . $pl['unavailable'];
    $req = ai_plugin_need($req, $pl);
    if ($want = (int)($req['gpus'] ?? 0)) {
        $gpus = $srv['gpus'] ?? [];
        $vram = (int)($req['vram_mb'] ?? 0);
        $ok = array_filter((array)($cap['free_gpus'] ?? []), fn($i) => isset($gpus[$i]) && (!$vram || (float)($gpus[$i]['mem_total'] ?? 0) >= $vram));
        if (count($ok) < $want) return $vram ? "menos de $want GPU(s) livres com $vram MiB cada (a VRAM não se soma entre GPUs nem entre servidores)" : "menos de $want GPU(s) livres";
    }
    if (!empty($req['mem_mb']) && (float)($srv['mem_kb'] ?? 0) / 1024 < $req['mem_mb']) return 'memória insuficiente';
    if (!empty($req['cpus']) && (int)($srv['cores'] ?? 0) < $req['cpus']) return 'CPUs insuficientes';
    // agente 2.5+: recursos livres agora (os outros trabalhos reservam CPUs e memória)
    if (!empty($req['mem_mb']) && isset($cap['mem_free_mb']) && (float)$cap['mem_free_mb'] < $req['mem_mb']) return 'memória livre insuficiente agora';
    if (!empty($req['cpus']) && isset($cap['cpus_free']) && (float)$cap['cpus_free'] < $req['cpus']) return 'CPUs livres insuficientes agora';
    if (!empty($req['disk_mb']) && isset($srv['disk_free_mb']) && (float)$srv['disk_free_mb'] < $req['disk_mb']) return 'espaço em disco insuficiente';
    foreach ((array)($req['models'] ?? []) as $mv) {   // "nome" ou "nome:versão" registados no servidor (pkagent_models)
        [$mn, $mver] = array_pad(explode(':', $mv, 2), 2, null);
        $have = $srv['models'][$mn] ?? null;
        if ($have === null || ($mver !== null && !in_array($mver, $have, true))) return "modelo $mv não instalado";
    }
    if (!empty($req['tags']) && array_diff($req['tags'], array_map('mb_strtolower', $srv['tags'] ?? []))) return 'etiquetas em falta: ' . implode(', ', array_diff($req['tags'], array_map('mb_strtolower', $srv['tags'] ?? [])));
    return null;
}
// ── Supervisão (schema 9): métricas agregadas, alertas, registos incrementais, serviços ─────────────────────────
// Custo baixo no PK: cada heartbeat faz UM upsert multi-linha das métricas (balde de 5 min por servidor e GPU, somas e
// máximos — nunca uma linha por amostra) e UMA leitura dos alertas abertos desse servidor; o resto (offline, tarefas
// interrompidas, instalações falhadas, agregação horária e retenção) corre no máximo uma vez por minuto / 10 min,
// disparado por quem chegar primeiro (heartbeat ou página), com um "compare-and-set" em aiimg_settings.
const AI_MON_DEFAULTS = [
    'offline_on' => 1, 'offline_min' => 5,                // servidor sem heartbeat há N min (fora de manutenção)
    'disk_on' => 1, 'disk_pct' => 10, 'disk_gb' => 20,    // espaço livre abaixo de N % ou de N GB
    'gpu_temp_on' => 1, 'gpu_temp_c' => 85,               // temperatura de uma GPU ≥ N °C (crítico a +10)
    'cpu_temp_on' => 1, 'cpu_temp_c' => 90,
    'install_on' => 1,                                    // instalação falhada (até ser repetida com sucesso ou 7 dias)
    'job_on' => 1,                                        // tarefa interrompida
    'm5_days' => 2, 'h1_days' => 90, 'alerts_days' => 30, // retenção: baldes de 5 min, de 1 h, alertas resolvidos
];
const AI_MON_LIMITS = ['offline_min' => [1, 1440], 'disk_pct' => [1, 50], 'disk_gb' => [0, 10000], 'gpu_temp_c' => [50, 110], 'cpu_temp_c' => [50, 110],
                       'm5_days' => [1, 14], 'h1_days' => [7, 730], 'alerts_days' => [1, 365]];
const AI_LOG_KEEP = 262144;   // caracteres guardados por registo (os mais recentes)
const AI_SERVICES = ['agent' => 'Agente PK', 'docker' => 'Docker', 'containerd' => 'containerd', 'nvidia-persistenced' => 'NVIDIA Persistence Daemon'];
function ai_mon_config($json): array {
    $in = is_array($json) ? $json : (json_decode((string)$json, true) ?: []);
    $c = AI_MON_DEFAULTS;
    foreach ($c as $k => $v) {
        if (!isset($in[$k]) || !is_numeric($in[$k]) && !is_bool($in[$k])) continue;
        if (substr($k, -3) === '_on') { $c[$k] = $in[$k] ? 1 : 0; continue; }
        [$lo, $hi] = AI_MON_LIMITS[$k];
        $c[$k] = max($lo, min($hi, (int)$in[$k]));
    }
    return $c;
}
// Linhas de métricas de um heartbeat: gpu = -1 (o servidor) e 0..n (cada GPU)
function ai_metric_rows(array $m, int $jobsRunning): array {
    $rows = [];
    $mem = $m['mem'] ?? null;
    $disk = $m['disk'] ?? null;
    $rows[] = ['gpu' => -1, 'util' => $m['cpu_pct'] ?? null,
               'mem_used' => $mem && $mem['total'] ? (int)round(($mem['total'] - $mem['available']) / 1048576) : null,
               'mem_total' => $mem && $mem['total'] ? (int)round($mem['total'] / 1048576) : null,
               'temp' => $m['cpu_temp'] ?? null, 'disk_free' => $disk && $disk['total'] ? (int)round($disk['free'] / 1048576) : null, 'procs' => $jobsRunning];
    $per = [];
    foreach ((array)($m['gpu_procs'] ?? []) as $p) if (isset($p['gpu'])) $per[(int)$p['gpu']] = ($per[(int)$p['gpu']] ?? 0) + 1;
    foreach (array_values((array)($m['gpus'] ?? [])) as $i => $g) {
        if (!is_array($g) || $i > 63) continue;
        $rows[] = ['gpu' => $i, 'util' => $g['util'] ?? null, 'mem_used' => isset($g['mem_used']) ? (int)$g['mem_used'] : null,
                   'mem_total' => isset($g['mem_total']) ? (int)$g['mem_total'] : null, 'temp' => $g['temp'] ?? null, 'disk_free' => null, 'procs' => $per[$i] ?? 0];
    }
    return $rows;
}
function ai_metrics_record(PDO $pdo, int $sid, array $m, int $jobsRunning, int $now): void {
    $rows = ai_metric_rows($m, $jobsRunning);
    $b = intdiv($now, 300) * 300;
    $sql = [];
    $v = [];
    foreach ($rows as $r) {
        $sql[] = '(?,0,?,?,?,?,?,?,?,?,?,?)';
        array_push($v, $sid, $b, $r['gpu'], $r['util'] === null ? 0 : 1, (float)($r['util'] ?? 0), $r['util'], $r['mem_used'], $r['mem_total'], $r['temp'], $r['disk_free'], $r['procs']);
    }
    $pdo->prepare("INSERT INTO aiimg_metrics (server_id, res, bucket, gpu, n, util_sum, util_max, mem_used_max, mem_total, temp_max, disk_free_min, procs_max) VALUES "
                  . implode(',', $sql) . " ON DUPLICATE KEY UPDATE n=n+VALUES(n), util_sum=util_sum+VALUES(util_sum),
                  util_max=GREATEST(COALESCE(util_max, VALUES(util_max)), COALESCE(VALUES(util_max), util_max)),
                  mem_used_max=GREATEST(COALESCE(mem_used_max, VALUES(mem_used_max)), COALESCE(VALUES(mem_used_max), mem_used_max)),
                  mem_total=COALESCE(VALUES(mem_total), mem_total),
                  temp_max=GREATEST(COALESCE(temp_max, VALUES(temp_max)), COALESCE(VALUES(temp_max), temp_max)),
                  disk_free_min=LEAST(COALESCE(disk_free_min, VALUES(disk_free_min)), COALESCE(VALUES(disk_free_min), disk_free_min)),
                  procs_max=GREATEST(procs_max, VALUES(procs_max))")->execute($v);
}
// Agregação horária (baldes de 5 min completos → 1 h) e retenção. Idempotente: refaz a hora inteira.
function ai_metrics_rollup(PDO $pdo, array $cfg, int $now): void {
    $to = intdiv($now, 3600) * 3600;
    $from = (int)ai_setting($pdo, 'metrics_rolled_to', '0');
    if (!$from) $from = (int)$pdo->query("SELECT COALESCE(MIN(bucket), 0) FROM aiimg_metrics WHERE res=0")->fetchColumn();
    $from = intdiv(max($from, $now - 7 * 86400), 3600) * 3600;
    if ($from < $to) {
        $pdo->prepare("INSERT INTO aiimg_metrics (server_id, res, bucket, gpu, n, util_sum, util_max, mem_used_max, mem_total, temp_max, disk_free_min, procs_max)
                       SELECT server_id, 1, bucket DIV 3600 * 3600 AS h, gpu, SUM(n), SUM(util_sum), MAX(util_max), MAX(mem_used_max), MAX(mem_total), MAX(temp_max),
                              MIN(disk_free_min), MAX(procs_max) FROM aiimg_metrics WHERE res=0 AND bucket >= ? AND bucket < ? GROUP BY server_id, h, gpu
                       ON DUPLICATE KEY UPDATE n=VALUES(n), util_sum=VALUES(util_sum), util_max=VALUES(util_max), mem_used_max=VALUES(mem_used_max),
                              mem_total=VALUES(mem_total), temp_max=VALUES(temp_max), disk_free_min=VALUES(disk_free_min), procs_max=VALUES(procs_max)")->execute([$from, $to]);
        ai_set_setting($pdo, 'metrics_rolled_to', (string)$to);
    }
    $pdo->prepare("DELETE FROM aiimg_metrics WHERE res=0 AND bucket < ?")->execute([$now - $cfg['m5_days'] * 86400]);
    $pdo->prepare("DELETE FROM aiimg_metrics WHERE res=1 AND bucket < ?")->execute([$now - $cfg['h1_days'] * 86400]);
    $pdo->prepare("DELETE FROM aiimg_metrics WHERE server_id NOT IN (SELECT id FROM aiimg_servers)")->execute();
    $pdo->prepare("DELETE FROM aiimg_alerts WHERE open_key IS NULL AND resolved_at < NOW() - INTERVAL ? DAY")->execute([$cfg['alerts_days']]);
    $pdo->prepare("DELETE FROM aiimg_service_actions WHERE requested_at < NOW() - INTERVAL 30 DAY")->execute();
}
// Série para os gráficos: 6h/24h com baldes de 5 min, 7d/30d/90d com baldes de 1 h
const AI_METRIC_RANGES = ['6h' => [0, 21600], '24h' => [0, 86400], '7d' => [1, 604800], '30d' => [1, 2592000], '90d' => [1, 7776000]];
function ai_metric_points(array $rows): array {
    $out = [];
    foreach ($rows as $r) {
        $out[(string)(int)$r['gpu']][] = ['t' => (int)$r['bucket'], 'util' => (int)$r['n'] ? round($r['util_sum'] / $r['n'], 1) : null,
            'util_max' => $r['util_max'] === null ? null : (float)$r['util_max'], 'mem' => $r['mem_used_max'] === null ? null : (int)$r['mem_used_max'],
            'mem_total' => $r['mem_total'] === null ? null : (int)$r['mem_total'], 'temp' => $r['temp_max'] === null ? null : (float)$r['temp_max'],
            'disk_free' => $r['disk_free_min'] === null ? null : (int)$r['disk_free_min'], 'procs' => (int)$r['procs_max']];
    }
    return $out;
}

// ── alertas ──
// Condições de um servidor a partir das métricas do heartbeat. $open = chaves já abertas (histerese: um alerta
// aberto só fecha 5 °C abaixo do limite / 2 pontos acima do espaço mínimo, para não piscar).
function ai_alert_server(array $m, int $sid, string $name, array $cfg, array $open): array {
    $a = [];
    $d = $m['disk'] ?? null;
    if ($cfg['disk_on'] && $d && !empty($d['total'])) {
        $k = "srv:$sid:disk";
        $pct = $d['free'] / $d['total'] * 100;
        $gb = $d['free'] / 1073741824;
        $hy = isset($open[$k]) ? 2 : 0;
        if ($pct < $cfg['disk_pct'] + $hy || ($cfg['disk_gb'] && $gb < $cfg['disk_gb'] + $hy))
            $a[$k] = ['disk', ($pct < $cfg['disk_pct'] / 2 || ($cfg['disk_gb'] && $gb < $cfg['disk_gb'] / 2)) ? 'critical' : 'warning',
                      sprintf('%s: pouco espaço em disco — %.1f GB livres (%.0f %%)', $name, $gb, $pct)];
    }
    if ($cfg['gpu_temp_on'])
        foreach (array_values((array)($m['gpus'] ?? [])) as $i => $g) {
            $t = $g['temp'] ?? null;
            $k = "srv:$sid:gpu$i";
            if ($t !== null && $t >= $cfg['gpu_temp_c'] - (isset($open[$k]) ? 5 : 0))
                $a[$k] = ['gpu_temp', $t >= $cfg['gpu_temp_c'] + 10 ? 'critical' : 'warning', sprintf('%s: GPU %d a %d °C (limite %d °C)', $name, $i, $t, $cfg['gpu_temp_c'])];
        }
    $t = $m['cpu_temp'] ?? null;
    $k = "srv:$sid:cpu";
    if ($cfg['cpu_temp_on'] && $t !== null && $t >= $cfg['cpu_temp_c'] - (isset($open[$k]) ? 5 : 0))
        $a[$k] = ['cpu_temp', $t >= $cfg['cpu_temp_c'] + 10 ? 'critical' : 'warning', sprintf('%s: CPU a %d °C (limite %d °C)', $name, $t, $cfg['cpu_temp_c'])];
    return $a;
}
// Sincroniza os alertas abertos com o prefixo dado: abre os novos, actualiza a gravidade, resolve os que passaram.
// Escreve só quando algo muda (um alerta que continua igual não custa uma escrita por heartbeat).
function ai_alerts_open(PDO $pdo, string $prefix): array {
    $st = $pdo->prepare("SELECT id, open_key, severity FROM aiimg_alerts WHERE open_key LIKE ?");
    $st->execute([addcslashes($prefix, '%_\\') . '%']);
    return array_column($st->fetchAll(), null, 'open_key');
}
function ai_alerts_sync(PDO $pdo, string $prefix, array $active, ?int $sid = null, ?array $open = null): array {
    $open = $open ?? ai_alerts_open($pdo, $prefix);
    $new = [];
    foreach ($active as $k => [$kind, $sev, $msg, $srv]) {
        if (!isset($open[$k])) {
            $pdo->prepare("INSERT IGNORE INTO aiimg_alerts (open_key, akey, server_id, kind, severity, message, first_at, last_at) VALUES (?,?,?,?,?,?,NOW(),NOW())")
                ->execute([$k, $k, $srv ?? $sid, $kind, $sev, ai_str($msg, 255)]);
            $new[] = $k;
        } elseif ($open[$k]['severity'] !== $sev) {
            $pdo->prepare("UPDATE aiimg_alerts SET severity=?, message=?, last_at=NOW(), ack_by=IF(?='critical', NULL, ack_by) WHERE id=?")
                ->execute([$sev, ai_str($msg, 255), $sev, $open[$k]['id']]);   // piorou → volta a aparecer
        }
    }
    foreach (array_diff_key($open, $active) as $o)
        $pdo->prepare("UPDATE aiimg_alerts SET open_key=NULL, resolved_at=NOW() WHERE id=?")->execute([$o['id']]);
    return $new;
}
function ai_alert_public(array $a, array $names): array {
    return ['id' => (int)$a['id'], 'key' => $a['akey'], 'server_id' => $a['server_id'] ? (int)$a['server_id'] : null, 'server' => $a['server'] ?? null,
            'kind' => $a['kind'], 'severity' => $a['severity'], 'message' => $a['message'], 'first_at' => $a['first_at'], 'last_at' => $a['last_at'],
            'open' => $a['open_key'] !== null, 'resolved_at' => $a['resolved_at'], 'ack_by' => $a['ack_by'] ? ($names[(int)$a['ack_by']] ?? '') : null, 'ack_at' => $a['ack_at']];
}
// No máximo uma vez a cada $every s (entre todos os pedidos): true para quem ganhou a vez
function ai_mon_turn(PDO $pdo, string $k, int $every, int $now): bool {
    $pdo->prepare("INSERT IGNORE INTO aiimg_settings (k, v) VALUES (?, '0')")->execute([$k]);
    $u = $pdo->prepare("UPDATE aiimg_settings SET v=? WHERE k=? AND CAST(v AS UNSIGNED) <= ?");
    $u->execute([(string)$now, $k, $now - $every]);
    return $u->rowCount() > 0;
}
// Varrimento (≤ 1/min): servidores offline, tarefas interrompidas, instalações falhadas; agregação (≤ 1/10 min)
function ai_mon_sweep(PDO $pdo, int $now): void {
    if (!ai_mon_turn($pdo, 'mon_sweep_at', 60, $now)) return;
    $cfg = ai_mon_config(ai_setting($pdo, 'mon_config'));
    $a = [];
    if ($cfg['offline_on']) {
        $st = $pdo->prepare("SELECT id, name, TIMESTAMPDIFF(MINUTE, last_seen, NOW()) AS m FROM aiimg_servers
                             WHERE token_hash IS NOT NULL AND maintenance=0 AND last_seen IS NOT NULL AND last_seen < NOW() - INTERVAL ? MINUTE");
        $st->execute([$cfg['offline_min']]);
        foreach ($st->fetchAll() as $r)
            $a['off:' . $r['id']] = ['offline', (int)$r['m'] >= 60 ? 'critical' : 'warning', $r['name'] . ': sem comunicação com o PK', (int)$r['id']];
    }
    ai_alerts_sync($pdo, 'off:', $a);
    $a = [];
    if ($cfg['job_on'])
        foreach ($pdo->query("SELECT uuid, name, server_id, error FROM aiimg_jobs WHERE status='interrupted' LIMIT 200")->fetchAll() as $j)
            $a['job:' . $j['uuid']] = ['job_interrupted', 'warning', 'Tarefa interrompida: ' . $j['name'] . ($j['error'] ? ' — ' . $j['error'] : ''), $j['server_id'] ? (int)$j['server_id'] : null];
    ai_alerts_sync($pdo, 'job:', $a);
    $a = [];
    if ($cfg['install_on'])
        foreach ($pdo->query("SELECT i.id, i.server_id, i.rid, i.mode, i.error, s.name FROM aiimg_installs i JOIN aiimg_servers s ON s.id=i.server_id
                              WHERE i.status='failed' AND i.ended_at > NOW() - INTERVAL 7 DAY AND i.mode IN ('apply','recover','verify')
                              AND NOT EXISTS (SELECT 1 FROM aiimg_installs d WHERE d.server_id=i.server_id AND d.rid=i.rid AND d.status='done' AND d.mode<>'dry_run' AND d.id > i.id)
                              LIMIT 200")->fetchAll() as $i)
            $a['inst:' . $i['id']] = ['install_failed', 'warning', "{$i['name']}: falhou {$i['rid']} ({$i['mode']})" . ($i['error'] ? ' — ' . $i['error'] : ''), (int)$i['server_id']];
    ai_alerts_sync($pdo, 'inst:', $a);
    // pedidos de serviço sem resposta
    $pdo->exec("UPDATE aiimg_service_actions SET status='unknown', ended_at=NOW(), detail='o agente não respondeu em 15 min'
                WHERE status='sent' AND sent_at < NOW() - INTERVAL 15 MINUTE");
    if (ai_mon_turn($pdo, 'metrics_rollup_at', 600, $now)) ai_metrics_rollup($pdo, $cfg, $now);
}

// ── registos incrementais ──
// Um pedaço do agente: {off, len (bytes do ficheiro), text}. $have = até onde o PK tem o ficheiro (null = nada).
// Devolve [texto a acrescentar ao que está guardado, novo $have] ou null (nada de novo: pedaço repetido).
function ai_log_merge(?int $have, $c, bool $dropProgress): ?array {
    if (!is_array($c) || !is_string($c['text'] ?? null)) return null;
    $off = $c['off'] ?? null;
    $len = $c['len'] ?? null;
    if (!is_int($off) || !is_int($len) || $off < 0 || $len < 0 || $len > 4194304) return null;
    $have = $have ?? 0;
    $text = $c['text'];
    if ($off + $len <= $have) return null;   // já o tem (a resposta com o ack perdeu-se)
    $pre = '';
    if ($off > $have) $pre = ($have ? "\n" : '') . '[… ' . round(($off - $have) / 1024) . " KB do registo não transferidos …]\n";
    elseif ($off < $have) $text = (string)substr($text, $have - $off);   // sobreposição: o agente reenviou de trás
    $text = str_replace("\0", '', mb_scrub($text, 'UTF-8'));
    if ($dropProgress) $text = preg_replace('/^##pk-progress [^\n]*(\n|$)/m', '', $text);
    return [$pre . $text, $off + $len];
}
// Colunas SQL para juntar um pedaço: $col (log | err_log) com $col_total (posição no texto guardado) e $col_ack
function ai_log_sql(string $col, string $pfx, array $merged, array &$cols, array &$vals): void {
    [$text, $have] = $merged;
    $cols[] = "{$pfx}_ack=?"; $vals[] = $have;
    if ($text === '') return;
    // o 1.º pedaço substitui o fim "antigo" (o agente ainda não sabia do log_inc); a ordem do SET importa: $col antes de _total
    $cols[] = "$col=IF({$pfx}_total IS NULL, RIGHT(?, " . AI_LOG_KEEP . "), RIGHT(CONCAT(COALESCE($col, ''), ?), " . AI_LOG_KEEP . "))"; $vals[] = $text; $vals[] = $text;
    $cols[] = "{$pfx}_total=COALESCE({$pfx}_total, 0)+?"; $vals[] = strlen($text);
}
// Leitura incremental para o browser: posições no texto guardado (bytes). Devolve só o que vem depois de $from.
function ai_log_read(PDO $pdo, string $table, string $col, string $pfx, int $id, int $from): array {
    $st = $pdo->prepare("SELECT {$pfx}_total AS total, LENGTH($col) AS n, IF({$pfx}_total IS NULL, $col, NULL) AS legacy,
                         SUBSTRING(CAST($col AS BINARY), GREATEST(1, ? - (COALESCE({$pfx}_total, 0) - COALESCE(LENGTH($col), 0)) + 1), 131072) AS part
                         FROM $table WHERE id=?");
    $st->execute([$from, $id]);
    $r = $st->fetch();
    if (!$r) return ['total' => 0, 'base' => 0, 'text' => ''];
    if ($r['total'] === null) return ['legacy' => true, 'total' => 0, 'base' => 0, 'text' => mb_scrub((string)$r['legacy'], 'UTF-8')];   // agentes antigos: o fim, substituído a cada relatório
    $total = (int)$r['total'];
    $base = $total - (int)$r['n'];
    if ($from > $total) return ['reset' => true, 'total' => 0, 'base' => $base, 'text' => ''];   // o registo foi reposto: o browser recomeça
    $part = ai_utf8_cut((string)$r['part']);
    $start = max($from, $base);
    return ['total' => $start + strlen($part), 'base' => $base, 'gap' => $from < $base, 'text' => mb_scrub($part, 'UTF-8'), 'more' => $start + strlen($part) < $total];
}
// Tira do fim os bytes de um carácter UTF-8 incompleto (corte a meio de um pedaço)
function ai_utf8_cut(string $s): string {
    for ($k = 1; $k <= min(4, strlen($s)); $k++) {
        $b = ord($s[strlen($s) - $k]);
        if ($b < 0x80) return $s;
        if ($b >= 0xC0) { $n = $b < 0xE0 ? 2 : ($b < 0xF0 ? 3 : 4); return $k >= $n ? $s : substr($s, 0, -$k); }
    }
    return $s;
}

// ── Escalonador leve (PK) ──────────────────────────────────────────────────────────────────────────────
// Visão global: em cada heartbeat o PK planeia TODAS as tarefas em fila contra o último estado de todos os
// servidores (ai_sched_plan) e reserva cada uma para o melhor servidor; a reserva desconta CPUs, memória, disco e
// GPUs concretas da visão desse servidor, por isso duas tarefas nunca contam com o mesmo recurso. O servidor só
// recebe (no seu heartbeat) as tarefas reservadas para ele. A VRAM é sempre por GPU de UM servidor: nunca se soma
// memória de GPUs de servidores diferentes (nem de GPUs diferentes para um requisito "vram por GPU").
// Categorias: interactive (inferência interactiva: passa à frente, heartbeat de 5 s nos servidores candidatos,
// pode suspender um lote marcado como interrompível), batch (processamento em lote), training (treino prolongado:
// nunca é interrompido pelo escalonador).
const AI_JOB_CATS = ['interactive', 'batch', 'training'];
const AI_SCHED_DEFAULTS = [
    'limits'      => ['interactive' => 0, 'batch' => 0, 'training' => 0],   // máx. em execução no total (0 = sem limite)
    'per_user'    => ['interactive' => 4, 'batch' => 0, 'training' => 2],   // máx. em execução por utilizador
    'per_server'  => ['interactive' => 0, 'batch' => 0, 'training' => 1],   // máx. em execução por servidor
    'reserve_gpus'=> 0,      // GPUs livres por servidor guardadas para interactivas (lote/treino não as ocupam)
    'preempt_after' => 30,   // s que uma interactiva espera sem lugar antes de suspender um lote interrompível
    'handoff'     => ['interactive' => 10, 'batch' => 90, 'training' => 180],   // s à espera do servidor escolhido
    'aging_min'   => 15,     // +1 de prioridade por cada N min em fila (máx. +3)
    'stale_s'     => 120,    // servidor sem heartbeat há mais do que isto não entra no plano
];
function ai_sched_config($json): array {
    $c = AI_SCHED_DEFAULTS;
    $in = is_array($json) ? $json : (json_decode((string)$json, true) ?: []);
    foreach (['limits', 'per_user', 'per_server', 'handoff'] as $k)
        foreach (AI_JOB_CATS as $cat)
            if (isset($in[$k][$cat]) && is_numeric($in[$k][$cat])) $c[$k][$cat] = max(0, min($k === 'handoff' ? 3600 : 1000, (int)$in[$k][$cat]));
    foreach (['reserve_gpus' => [0, 16], 'preempt_after' => [5, 3600], 'aging_min' => [1, 1440], 'stale_s' => [30, 3600]] as $k => [$lo, $hi])
        if (isset($in[$k]) && is_numeric($in[$k])) $c[$k] = max($lo, min($hi, (int)$in[$k]));
    return $c;
}
// Categoria por omissão: plugin de treino → training; o resto → batch (interactiva só quando pedida)
function ai_sched_category(?string $asked, ?array $plugin): string {
    if ($asked && in_array($asked, AI_JOB_CATS, true)) return $asked;
    return ($plugin['kind'] ?? '') === 'train' ? 'training' : 'batch';
}
// Dados que o servidor já tem (relatório do armazenamento do agente): dataset:<nome>, model:<nome>:<versão>, s3/url/path:<ref>
function ai_sched_norm_cached($c): array {
    $out = [];
    $n = 0;
    foreach (is_array($c) ? array_slice(array_values($c), 0, 600) : [] as $k) {
        if (!is_string($k) || !preg_match('#^(dataset|model|s3|url|path):[^\x00-\x1f]{1,300}$#u', $k)) continue;
        if (($n += strlen($k)) > 14000) break;
        $out[] = $k;
    }
    return array_values(array_unique($out));
}
// Visão de um servidor para o plano: [cached => [chave => 1], models => [nome => [versões]]]
function ai_sched_cache_view(array $cached): array {
    $c = $mo = [];
    foreach ($cached as $k) {
        if (strncmp($k, 'model:', 6) === 0) {
            [$n, $v] = array_pad(explode(':', substr($k, 6), 2), 2, '');
            $mo[$n][] = $v;
            $c["model:$n"] = 1;
        } else $c[$k] = 1;
    }
    return ['cached' => $c, 'models' => $mo];
}
// Visão de um servidor a partir do heartbeat (o que é guardado em aiimg_servers.sched_json para os planos seguintes)
function ai_sched_server_view(array $s, array $rt, array $m, array $cap, int $pending, int $now): array {
    $free = array_values(array_unique(array_map('intval', array_filter(array_slice(is_array($cap['free_gpus'] ?? null) ? $cap['free_gpus'] : [], 0, 64), 'is_numeric'))));
    $cv = ai_sched_cache_view(ai_sched_norm_cached($rt['storage']['cached'] ?? null));
    foreach ((array)($rt['models']['items'] ?? []) as $mo) if (!empty($mo['name'])) $cv['models'][$mo['name']][] = (string)($mo['version'] ?? '');
    $disk = $rt['storage']['disk']['free'] ?? ($m['disk']['free'] ?? null);   // pasta de dados do agente (arredondado a 256 MiB)
    $max = (int)ai_n($cap['max'] ?? 0, 0, 64);
    $run = (int)ai_n($cap['running'] ?? 0, 0, 1000) + $pending;
    return ['id' => (int)$s['id'], 'name' => (string)($s['name'] ?? ''), 'owner_id' => (int)$s['owner_id'], 'maintenance' => !empty($s['maintenance']),
            'plugins' => array_column($rt['plugins'] ?? [], 'id'), 'pinfo' => array_column($rt['plugins'] ?? [], null, 'id'),
            'gpus' => $m['gpus'] ?? [], 'mem_kb' => $m['mem']['total'] ?? 0, 'cores' => $m['cores'] ?? 0,
            'tags' => !empty($s['tags']) ? (json_decode($s['tags'], true) ?: []) : [],
            'cap' => ['max' => $max, 'running' => $run, 'accepting' => !empty($cap['accepting']) && $run < $max, 'free_gpus' => $free]
                    + (isset($cap['cpus_free']) ? ['cpus_free' => (float)ai_n($cap['cpus_free'], 0, 4096)] : [])
                    + (isset($cap['mem_free_mb']) ? ['mem_free_mb' => (float)ai_n($cap['mem_free_mb'], 0)] : []),
            'seen_ts' => $now, 'cpu_pct' => (float)($m['cpu_pct'] ?? 0),
            'disk_free_mb' => $disk === null ? null : round($disk / 1048576),
            'cached' => $cv['cached'], 'models' => array_map(fn($v) => array_values(array_unique($v)), $cv['models'])];
}
// Ordem da fila: interactivas primeiro; depois prioridade + envelhecimento (+1 por aging_min em fila, máx. +3)
function ai_sched_rank(array $j, int $now, array $cfg): float {
    $wait = max(0, $now - (int)($j['queued_ts'] ?? $now));
    $age = min(3.0, $wait / 60 / max(1, $cfg['aging_min']));
    return (($j['category'] ?? 'batch') === 'interactive' ? 100 : 0) + (int)($j['priority'] ?? 5) + $age - (int)($j['id'] ?? 0) * 1e-9;
}
// Chaves de cache de uma referência (para a afinidade com dados que o servidor já tem)
function ai_sched_ref_keys(array $ref): array {
    $k = $ref['kind'] ?? '';
    $r = trim((string)($ref['ref'] ?? ''), '/');
    if ($k === 'dataset') return ['dataset:' . explode('/', $r)[0]];
    if ($k === 'model') return ['model:' . explode(':', $r)[0]];
    if (in_array($k, ['s3', 'url', 'path'], true)) return ["$k:$r"];
    return [];
}
// O servidor tem a referência em cache? (s3/url/path: a fonte em cache é igual ou um prefixo da referência)
function ai_sched_cached(array $ref, array $cached): bool {
    foreach (ai_sched_ref_keys($ref) as $key) {
        if (isset($cached[$key])) return true;
        if (preg_match('#^(s3|url|path):#', $key))
            foreach ($cached as $c => $_) if (strncmp($key, $c, strlen($c)) === 0 && in_array($key[strlen($c)] ?? '/', ['/', ''], true) && strpos($c, ':') !== false) return true;
    }
    return false;
}
// Escolha de GPUs num servidor: livres (não reservadas) com VRAM livre real ≥ pedida (memória total menos a usada
// por processos alheios); interactivas: as menos ocupadas; lote/treino: as mais pequenas que chegam (guarda as
// grandes para tarefas grandes). null = não cabe.
function ai_sched_pick_gpus(array $view, int $want, int $vram, string $cat): ?array {
    $c = [];
    foreach ((array)($view['cap']['free_gpus'] ?? []) as $i) {
        $g = $view['gpus'][$i] ?? null;
        if (!$g) continue;
        $free = (float)($g['mem_total'] ?? 0) - (float)($g['mem_used'] ?? 0);
        if ($vram && ((float)($g['mem_total'] ?? 0) < $vram || $free < $vram)) continue;
        $c[] = ['i' => (int)$i, 'total' => (float)($g['mem_total'] ?? 0), 'util' => (float)($g['util'] ?? 0)];
    }
    usort($c, $cat === 'interactive' ? fn($a, $b) => [$a['util'], $a['total'], $a['i']] <=> [$b['util'], $b['total'], $b['i']]
                                     : fn($a, $b) => [$a['total'], $a['util'], $a['i']] <=> [$b['total'], $b['util'], $b['i']]);
    if (count($c) < $want) return null;
    return array_slice($c, 0, $want);
}
// Um servidor pode correr a tarefa? Devolve [motivo|null, gpus escolhidas, pontuação, porquê[]]
function ai_sched_fit(array $job, array $view, array $cfg, int $now): array {
    if (($why = ai_job_match($job, $view)) !== null) return [$why, [], 0.0, []];
    if (in_array((int)$view['id'], (array)($job['avoid'] ?? []), true)) return ['recusada há pouco por este servidor', [], 0.0, []];
    $cat = $job['category'] ?? 'batch';
    if ($now - (int)($view['seen_ts'] ?? 0) > $cfg['stale_s']) return ['sem heartbeat recente', [], 0.0, []];
    $lim = (int)($cfg['per_server'][$cat] ?? 0);
    if ($lim && (int)($view['cat_running'][$cat] ?? 0) >= $lim) return ["limite de $lim tarefa(s) $cat por servidor", [], 0.0, []];
    $req = ai_plugin_need($job['req'] ?? [], $view['pinfo'][$job['type']] ?? null);
    $want = (int)($req['gpus'] ?? 0);
    $pick = [];
    $why = [];
    $score = 0.0;
    if ($want) {
        $pick = ai_sched_pick_gpus($view, $want, (int)($req['vram_mb'] ?? 0), $cat);
        if ($pick === null) return [($req['vram_mb'] ?? 0) ? "sem $want GPU(s) com {$req['vram_mb']} MiB livres (a VRAM não se soma entre GPUs nem entre servidores)" : "sem $want GPU(s) livres", [], 0.0, []];
        $left = count($view['cap']['free_gpus'] ?? []) - $want;
        if ($cat !== 'interactive' && $cfg['reserve_gpus'] && count($view['gpus'] ?? []) > $cfg['reserve_gpus'] && $left < $cfg['reserve_gpus'])
            return ["{$cfg['reserve_gpus']} GPU(s) guardadas para tarefas interactivas", [], 0.0, []];
        $waste = array_sum(array_column($pick, 'total')) - $want * (float)($req['vram_mb'] ?? 0);
        if ($cat !== 'interactive') $score -= $waste / 4096;   // encaixe: menos VRAM desperdiçada
        $score -= array_sum(array_column($pick, 'util')) / max(1, $want) / 10;
        $why[] = 'GPU ' . implode(',', array_column($pick, 'i')) . ' (' . implode(' + ', array_map(fn($g) => round($g['total'] / 1024) . ' GB', $pick)) . ')';
    }
    $aff = 0;
    foreach ((array)($job['inputs'] ?? []) as $ref) if (is_array($ref) && ai_sched_cached($ref, $view['cached'] ?? [])) { $aff++; $why[] = 'em cache: ' . $ref['kind'] . ':' . $ref['ref']; }
    if (in_array((int)$view['id'], (array)($job['affinity_servers'] ?? []), true)) { $aff += 2; $why[] = 'checkpoint da execução anterior aqui'; }
    foreach ((array)($req['models'] ?? []) as $mv) $why[] = "modelo $mv instalado";
    $score += 30 * min(3, $aff);
    $load = (float)($view['cpu_pct'] ?? 0);
    $score -= $load / 10;
    if ($load) $why[] = 'CPU ' . round($load) . '%';
    $busy = (int)($view['cap']['running'] ?? 0);
    if ($cat === 'interactive') { $score -= ($now - (int)($view['seen_ts'] ?? $now)) / 5 + 3 * $busy; }   // latência: ouvido há pouco e livre
    elseif ($cat === 'training') { $score -= 5 * (int)($view['cat_running']['training'] ?? 0) + 2 * $busy; }  // espalha os treinos
    else { $score -= $busy; }
    if (!empty($job['planned_server_id']) && (int)$job['planned_server_id'] === (int)$view['id']) {
        if ($now - (int)($job['planned_ts'] ?? $now) > ($cfg['handoff'][$cat] ?? 60)) { $score -= 50; $why[] = 'não a recebeu a tempo'; }
        else $score += 2;   // estabilidade do plano
    }
    return [null, $pick, round($score, 2), $why];
}
// Desconta a reserva de uma tarefa da visão do servidor
function ai_sched_reserve(array &$v, array $job, array $pick): void {
    $req = ai_plugin_need($job['req'] ?? [], $v['pinfo'][$job['type']] ?? null);
    $cat = $job['category'] ?? 'batch';
    $v['cap']['running'] = (int)($v['cap']['running'] ?? 0) + 1;
    $v['cat_running'][$cat] = (int)($v['cat_running'][$cat] ?? 0) + 1;
    if (isset($v['cap']['cpus_free'])) $v['cap']['cpus_free'] -= (float)($req['cpus'] ?? 0);
    if (isset($v['cap']['mem_free_mb'])) $v['cap']['mem_free_mb'] -= (float)($req['mem_mb'] ?? 0);
    if (isset($v['disk_free_mb'])) $v['disk_free_mb'] -= (float)($req['disk_mb'] ?? 0);
    if ($pick) $v['cap']['free_gpus'] = array_values(array_diff((array)$v['cap']['free_gpus'], array_column($pick, 'i')));
    $v['cap']['accepting'] = (int)$v['cap']['running'] < (int)($v['cap']['max'] ?? 0);
}
// Plano: $jobs = em fila (com category, priority, queued_ts, req, inputs, pin, planned_server_id/ts, created_by…),
// $views = servidores (ai_job_match + seen_ts, cpu_pct, disk_free_mb, models, cached, cat_running, running_jobs),
// $counts = em execução por categoria (global) e por utilizador/categoria. Devolve:
//   place[job_id] = [server_id, gpus, score, why[]]; wait[job_id] = motivo; preempt = [[job_id interactiva, uuid do lote]]
function ai_sched_plan(array $jobs, array $views, array $cfg, int $now, array $counts): array {
    usort($jobs, fn($a, $b) => ai_sched_rank($b, $now, $cfg) <=> ai_sched_rank($a, $now, $cfg));
    $views = array_column($views, null, 'id');
    $place = $wait = $preempt = [];
    $preempted = [];
    $g = $counts['global'] ?? [];
    $u = $counts['user'] ?? [];
    foreach ($jobs as $j) {
        $cat = $j['category'] ?? 'batch';
        $uid = (int)($j['created_by'] ?? 0);
        if (($l = (int)$cfg['limits'][$cat]) && (int)($g[$cat] ?? 0) >= $l) { $wait[$j['id']] = "limite global: $l tarefa(s) $cat em execução"; continue; }
        if (($l = (int)$cfg['per_user'][$cat]) && (int)($u[$uid][$cat] ?? 0) >= $l) { $wait[$j['id']] = "limite por utilizador: $l tarefa(s) $cat em execução"; continue; }
        $best = null;
        $why0 = [];
        foreach ($views as $sid => $v) {
            [$no, $pick, $score, $why] = ai_sched_fit($j, $v, $cfg, $now);
            if ($no !== null) { $why0[$no] = ($why0[$no] ?? 0) + 1; continue; }
            if ($best === null || $score > $best[2]) $best = [$sid, $pick, $score, $why];
        }
        if ($best) {
            ai_sched_reserve($views[$best[0]], $j, $best[1]);
            $g[$cat] = (int)($g[$cat] ?? 0) + 1;
            $u[$uid][$cat] = (int)($u[$uid][$cat] ?? 0) + 1;
            $place[$j['id']] = [$best[0], array_column($best[1], 'i'), $best[2], $best[3]];
            continue;
        }
        arsort($why0);
        $wait[$j['id']] = $views ? (array_key_first($why0) ?? 'nenhum servidor compatível') . (count($why0) > 1 ? ' (+' . (count($why0) - 1) . ' outro(s) motivo(s))' : '') : 'nenhum servidor disponível';
        // interactiva à espera há tempo demais: suspende UM lote interrompível se isso lhe der lugar (treinos nunca)
        if ($cat !== 'interactive' || $now - (int)($j['queued_ts'] ?? $now) < $cfg['preempt_after']) continue;
        foreach ($views as $sid => $v) {
            foreach ((array)($v['running_jobs'] ?? []) as $rj) {
                if (($rj['category'] ?? '') !== 'batch' || empty($rj['preemptible']) || isset($preempted[$rj['uuid']]) || (int)($rj['preemptions'] ?? 0) >= 3) continue;
                $v2 = $v;   // o que fica livre se o lote parar
                $rq = ai_plugin_need($rj['req'] ?? [], $v['pinfo'][$rj['type'] ?? ''] ?? null);
                $v2['cap']['running'] = max(0, (int)$v2['cap']['running'] - 1);
                $v2['cap']['accepting'] = true;
                $v2['cat_running']['batch'] = max(0, (int)($v2['cat_running']['batch'] ?? 0) - 1);
                if (isset($v2['cap']['cpus_free'])) $v2['cap']['cpus_free'] += (float)($rq['cpus'] ?? 0);
                if (isset($v2['cap']['mem_free_mb'])) $v2['cap']['mem_free_mb'] += (float)($rq['mem_mb'] ?? 0);
                foreach ((array)($rj['gpus'] ?? []) as $gi) {
                    $v2['cap']['free_gpus'][] = (int)$gi;
                    if (isset($v2['gpus'][$gi]['mem_used'])) $v2['gpus'][$gi]['mem_used'] = max(0, $v2['gpus'][$gi]['mem_used'] - (float)($rq['vram_mb'] ?? $v2['gpus'][$gi]['mem_used']));
                }
                if (ai_sched_fit($j, $v2, $cfg, $now)[0] === null) {
                    $preempt[] = [$j['id'], $rj['uuid'], $sid];
                    $preempted[$rj['uuid']] = true;
                    $wait[$j['id']] .= ' — a suspender um lote interrompível em ' . ($v['name'] ?? "#$sid");
                    break 2;
                }
            }
        }
    }
    return ['place' => $place, 'wait' => $wait, 'preempt' => $preempt, 'views' => $views];
}
// Reconciliação de um relatório do agente com o que o PK sabe (tarefa por UUID, execução por run_id).
// Devolve: set (colunas da tarefa a alterar; 'run_id' => null limpa), lease (renovar), run (estado da execução),
// reply ('ack' | 'abort' | null), reason, event ([tipo, texto] para o histórico), stat (contagem da reconciliação).
function ai_job_decide(?array $job, ?array $run, array $rep, int $sid): array {
    $D = ['set' => null, 'lease' => false, 'run' => null, 'reply' => null, 'reason' => '', 'event' => null, 'stat' => null];
    $st = (string)($rep['status'] ?? '');
    if (!in_array($st, AI_JOB_REP, true)) return $D;
    $fin = in_array($st, AI_JOB_REP_FINAL, true);
    $rid = (string)($rep['run_id'] ?? '');
    $abort = function (string $why) use (&$D, $fin) {
        $D['reply'] = $fin ? 'ack' : 'abort';
        $D['reason'] = $why;
        if (!$fin) $D['stat'] = 'aborted';
        return $D;
    };
    if (!$job || !$run || (int)$run['job_id'] !== (int)$job['id'] || (int)$run['server_id'] !== $sid) return $abort('execução desconhecida no PK');
    if (($job['run_id'] ?? null) !== $rid) {
        // a tarefa voltou à fila (lease expirado / recuperação) e ninguém a recebeu ainda: a execução antiga
        // continua viva → retoma-a em vez de arrancar outra (evita a execução duplicada)
        if ($job['status'] === 'queued' && ($job['run_id'] ?? null) === null && ($job['last_run'] ?? null) === $rid && !$fin && empty($job['cancel_requested'])) {
            $D['set'] = ['status' => 'running', 'run_id' => $rid, 'server_id' => $sid, 'last_run' => null, 'recover_of' => null];
            $D['lease'] = true;
            $D['run'] = 'running';
            $D['event'] = ['jobreadopt', 'execução ' . substr($rid, 0, 8) . ' retomada (continuava a correr)'];
            $D['stat'] = 'readopted';
            return $D;
        }
        $D['run'] = $fin ? $st : 'superseded';
        return $abort(in_array($job['status'], AI_JOB_FINAL, true) ? 'a tarefa já terminou' : 'a tarefa passou para outra execução');
    }
    if (in_array($job['status'], AI_JOB_FINAL, true)) {   // execução actual, mas a tarefa já fechou (p.ex. cancelada enquanto estava offline)
        $D['run'] = $fin ? $st : 'superseded';
        return $abort('a tarefa já terminou (' . $job['status'] . ')');
    }
    // execução actual de uma tarefa assigned / running / interrupted
    $D['run'] = $st === 'accepted' ? 'running' : $st;
    $was = $job['status'];
    if (!$fin) {
        $D['set'] = ['status' => 'running'];
        $D['lease'] = true;
        if ($was === 'interrupted') {
            $D['event'] = ['jobreconcile', 'execução ' . substr($rid, 0, 8) . ' reencontrada após perda de comunicação'];
            $D['stat'] = 'reconciled';
        }
        return $D;
    }
    $D['reply'] = 'ack';
    $err = mb_substr((string)($rep['error'] ?? ''), 0, 500);
    $cancel = !empty($job['cancel_requested']);
    $requeue = ['status' => 'queued', 'run_id' => null, 'last_run' => null];
    if ($st === 'completed') {
        $D['set'] = ['status' => 'completed', 'error' => null];
        $D['event'] = ['jobdone', 'concluída'];
    } elseif (!$cancel && !empty($job['preempt_requested']) && $st !== 'rejected') {
        // suspensa pelo escalonador para dar lugar a uma tarefa interactiva: volta à fila e retoma do checkpoint
        $D['set'] = $requeue + ['recover_of' => $rid, 'preempt_requested' => 0, 'preemptions' => (int)($job['preemptions'] ?? 0) + 1,
                                'error' => 'suspensa para uma tarefa interactiva (retoma do checkpoint)'];
        $D['event'] = ['jobpreempt', 'suspensa para uma tarefa interactiva — volta à fila'];
    } elseif ($st === 'cancelled' || ($cancel && $st !== 'rejected')) {
        $D['set'] = ['status' => 'cancelled', 'error' => $err ?: 'cancelada'];
        $D['event'] = ['jobcancel', 'cancelada'];
    } elseif ($st === 'rejected') {   // o agente não a pôde aceitar: volta à fila (a correspondência evita repetir este servidor 2 min)
        $D['set'] = $cancel ? ['status' => 'cancelled', 'error' => 'cancelada'] : $requeue + ['error' => 'recusada: ' . $err];
        $D['run'] = 'rejected';
    } elseif ($st === 'failed') {
        $n = (int)($job['failures'] ?? 0) + 1;
        if ($n < (int)($job['max_attempts'] ?? 1) && empty($rep['no_retry'])) {
            $D['set'] = $requeue + ['failures' => $n, 'error' => $err];
            $D['event'] = ['jobretry', "falhou ($err) — nova tentativa automática ($n/{$job['max_attempts']})"];
        } else {
            $D['set'] = ['status' => 'failed', 'failures' => $n, 'error' => $err ?: 'falhou'];
            $D['event'] = ['jobfail', $err ?: 'falhou'];
        }
    } else {   // interrupted: o agente perdeu o processo (reinício do servidor, …)
        $D['stat'] = 'interrupted';
        if (!empty($job['auto_recover'])) {
            $D['set'] = $requeue + ['recover_of' => $rid, 'error' => $err];
            $D['event'] = ['jobrecover', "interrompida ($err) — recuperação automática"];
        } else {
            $D['set'] = ['status' => 'interrupted', 'error' => $err ?: 'interrompida'];
            $D['event'] = ['jobinterrupt', $err ?: 'interrompida'];
        }
    }
    return $D;
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ══════════════════════════════════════════════════════════════════
//  Instalador e emparelhamento (autenticados pelo pair_code)
// ══════════════════════════════════════════════════════════════════
if ($action === 'installer') {
    $code = (string)($_GET['code'] ?? '');
    $st = $pdo->prepare("SELECT * FROM aiimg_servers WHERE pair_code=? AND pair_expires > NOW()");
    $st->execute([$code]);
    $s = $code !== '' ? $st->fetch() : null;
    if (!$s) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "Código de emparelhamento inválido ou expirado.\n"; exit; }
    header('Content-Type: text/x-python; charset=utf-8');
    header('Content-Disposition: attachment; filename="pk_aiimage_agent.py"');
    echo ai_fill(ai_installer_files($pdo), $s, $code);
    exit;
}

if ($action === 'pair') {
    if ($method !== 'POST') ai_err(405, 'POST');
    $in = ai_body();
    $code = (string)($in['code'] ?? '');
    $st = $pdo->prepare("SELECT id, name FROM aiimg_servers WHERE pair_code=? AND pair_expires > NOW()");
    $st->execute([$code]);
    $s = $code !== '' ? $st->fetch() : null;
    if (!$s) ai_err(404, 'Código de emparelhamento inválido, já usado ou expirado. Cria um novo no PK.');
    $token = 'pka_' . ai_rand(32);
    $pdo->prepare("UPDATE aiimg_servers SET token_hash=?, pair_code=NULL, pair_expires=NULL, paired_at=NOW(), last_seen=NOW(),
                   hostname=?, os_info=?, agent_user=?, agent_version=?, last_ip=?, proto=?, failed_version=NULL, release_sha=NULL WHERE id=?")
        ->execute([ai_hash($token), ai_str($in['hostname'] ?? '', 255), ai_str($in['os'] ?? '', 255), ai_str($in['user'] ?? '', 100),
                   ai_str($in['version'] ?? '', 20), $_SERVER['REMOTE_ADDR'] ?? null, (int)($in['proto'] ?? 1), $s['id']]);
    ai_history($pdo, (int)$s['id'], 'paired', ai_str($in['version'] ?? '', 32), null, 'emparelhado (' . ai_str($in['hostname'] ?? '', 100) . ')');
    ai_json(['token' => $token, 'server_id' => (int)$s['id'], 'name' => $s['name'], 'release_pubkey' => ai_pubkey()]);
}

// ══════════════════════════════════════════════════════════════════
//  Agente (token)
// ══════════════════════════════════════════════════════════════════
if (str_starts_with($action, 'agent_')) {
    $tok = $_SERVER['HTTP_X_PK_AGENT_TOKEN'] ?? '';
    if ($tok === '' && preg_match('/Bearer\s+(\S+)/', $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), $m)) $tok = $m[1];
    if ($tok === '') ai_err(401, 'Token em falta');
    $st = $pdo->prepare("SELECT * FROM aiimg_servers WHERE token_hash=?");
    $st->execute([ai_hash($tok)]);
    $s = $st->fetch();
    if (!$s) ai_err(401, 'Servidor revogado ou desconhecido');
    if ($method !== 'POST') ai_err(405, 'POST');
    $in = ai_body();
    $sid = (int)$s['id'];

    // ficheiro de uma release (agente 2.x; confere sha256 com o manifesto assinado)
    if ($action === 'agent_release_file') {
        $st = $pdo->prepare("SELECT id FROM aiimg_releases WHERE version=? AND status IN ('testing','approved')");
        $st->execute([ai_str($in['version'] ?? '', 32)]);
        $rid = $st->fetchColumn();
        $c = $rid ? ai_release_file($pdo, (int)$rid, ai_str($in['name'] ?? '', 64)) : null;
        if ($c === null) ai_err(404, 'Ficheiro da release não encontrado');
        header('Content-Type: application/octet-stream');
        echo $c;
        exit;
    }

    // ficheiro de um pacote aprovado (agente 2.1+; confere sha256 com o manifesto assinado)
    if ($action === 'agent_package_file') {
        $st = $pdo->prepare("SELECT f.content FROM aiimg_packages p JOIN aiimg_package_files f ON f.package_id=p.id
                             WHERE p.name=? AND p.version=? AND p.status='approved' AND f.name=?");
        $st->execute([ai_str($in['name'] ?? '', 40), ai_str($in['version'] ?? '', 32), ai_str($in['file'] ?? '', 330)]);
        $c = $st->fetchColumn();
        if ($c === false) ai_err(404, 'Ficheiro do pacote não encontrado');
        header('Content-Type: application/octet-stream');
        echo $c;
        exit;
    }

    // via rápida do Model Runtime (agente 2.9.3+): só pedidos e resultados de modelos, sem o resto do heartbeat
    if ($action === 'agent_models') {
        $res = ['ok' => true];
        ai_mr_poll($pdo, $s, ai_mr_norm_report(['cmds' => $in['cmds'] ?? null]), $res);
        ai_json(array_intersect_key($res, ['ok' => 1, 'model_ack' => 1, 'model_cmds' => 1, 'model_fast' => 1]));
    }

    [$target, $why] = ai_target($pdo, $s);

    // agente 1.0: descarrega o script que lhe foi oferecido (a release alvo, com placeholders preenchidos)
    // Agentic Labeling: o motor (tarefa pkagentic.*) só pede ao PK passos do plano aprovado. O run_id tem de estar activo neste servidor;
    // as permissões são as actuais de quem lançou a execução, revistas em cada pedido.
    if ($action === 'agent_agentic') {
        $st = $pdo->prepare("SELECT r.server_id, r.status, j.uuid, j.created_by FROM aiimg_job_runs r JOIN aiimg_jobs j ON j.id=r.job_id WHERE r.run_id=?");
        $st->execute([ai_str($in['run_id'] ?? '', 64)]);
        $run = $st->fetch();
        if (!$run || (int)$run['server_id'] !== $sid || !in_array($run['status'], ['assigned', 'running'], true)) ai_err(403, 'Execução desconhecida, de outro servidor ou já terminada');
        $actUid = (int)$run['created_by'];
        $actAdmin = ai_st_is_admin($pdo, $actUid);
        try { ai_json(ai_ag_engine($pdo, $run['uuid'], $actUid, $actAdmin, ai_names($pdo), $in, ai_md_deps($pdo, $actUid, $actAdmin))); }
        catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
    }

    // armazenamento MinIO: o agente (ou o monitor de uma tarefa) pede URLs pré-assinados e o PK verifica/indexa.
    // Permissões: as de quem criou a tarefa (run_id activo neste servidor) ou, sem tarefa, as do dono do servidor.
    if ($action === 'agent_store') {
        [$scfg, $secret] = ai_st_load($pdo);
        $runId = (string)($in['run_id'] ?? '');
        if ($runId !== '') {
            $st = $pdo->prepare("SELECT r.server_id, r.status, j.created_by, j.creator_admin FROM aiimg_job_runs r JOIN aiimg_jobs j ON j.id=r.job_id WHERE r.run_id=?");
            $st->execute([$runId]);
            $run = $st->fetch();
            if (!$run || (int)$run['server_id'] !== $sid || !in_array($run['status'], ['assigned', 'running'], true)) ai_err(403, 'Execução desconhecida, de outro servidor ou já terminada');
            [$actUid, $actAdmin] = [(int)$run['created_by'], (bool)(int)$run['creator_admin']];
        } else {
            [$actUid, $actAdmin] = [(int)$s['owner_id'], ai_st_is_admin($pdo, (int)$s['owner_id'])];
        }
        $rules = ai_st_rules($pdo);
        $r = ai_st_op(['repo' => new AiStPdoRepo($pdo), 'cfg' => $scfg, 'secret' => $secret,
                       'level' => fn($b) => ai_st_level($rules, $actUid, $actAdmin, $b),
                       'actor' => ['user_id' => $actUid, 'server_id' => $sid, 'run_id' => $runId !== '' ? $runId : null]],
                      (string)($in['op'] ?? ''), $in);
        if (isset($r['error'])) ai_err($r['code'], $r['error']);
        ai_json($r);
    }

    if ($action === 'agent_update') {
        if (!$target) ai_err(409, 'Sem actualização disponível');
        $script = ai_fill(ai_release_files($pdo, (int)$target['id']), $s, '');
        header('Content-Type: text/x-python; charset=utf-8');
        header('X-PK-Agent-Sha256: ' . hash('sha256', $script));
        echo $script;
        exit;
    }

    if ($action !== 'agent_poll') ai_err(400, 'Acção desconhecida');
    $proto = (int)($in['proto'] ?? 1);
    $ver = ai_str($in['version'] ?? '', 20);
    $rel = is_array($in['release'] ?? null) ? $in['release'] : [];
    $relSha = preg_match('/^[0-9a-f]{64}$/', (string)($rel['current_sha'] ?? '')) ? $rel['current_sha'] : null;
    $relVer = $proto >= 2 ? (ai_ver($rel['current'] ?? null) ?? $ver) : $ver;
    if (!empty($in['status_only'])) { $relSha = $s['release_sha']; $relVer = $s['release_version'] ?? $relVer; }   // --status não altera o estado
    $failed = $s['failed_version'];
    $ack = [];

    // eventos do agente → histórico (+ resultado do teste no canário)
    $canary = $pdo->prepare("UPDATE aiimg_releases SET test_ok=?, test_result=? WHERE version=? AND status='testing' AND canary_server_id=?");
    foreach (array_slice(is_array($in['events'] ?? null) ? $in['events'] : [], 0, 100) as $e) {
        if (!is_array($e) || !preg_match('/^[0-9a-f]{8,32}$/', (string)($e['id'] ?? ''))) continue;
        $type = ai_str($e['type'] ?? '', 20);
        $ev = ai_ver($e['version'] ?? null);
        $fr = ai_ver($e['from'] ?? null);
        $det = ai_str($e['detail'] ?? '', 255);
        $ack[] = $e['id'];
        if (!preg_match('/^[a-z]{2,20}$/', $type) || !ai_history($pdo, $sid, $type, $ev, $fr, $det, $e['id'], (int)($e['at'] ?? 0))) continue;   // repetido: já tratado
        $when = date('Y-m-d H:i');
        if ($type === 'healthy') {
            if ($failed === $ev) $failed = null;
            $canary->execute([1, "ok em $when", $ev, $sid]);
        } elseif ($type === 'failed' || $type === 'rollback') {
            $bad = $type === 'rollback' ? $fr : $ev;
            if ($bad) { $failed = $bad; $canary->execute([0, "falhou em $when: $det", $bad, $sid]); }
        } elseif ($type === 'deferred') {
            $canary->execute([null, "adiada ($when): $det", $ev, $sid]);
        }
    }
    // agente 1.0: falha da actualização pelo canal antigo
    if ($proto < 2 && !empty($in['update_error']) && $target) {
        $failed = $target['version'];
        ai_history($pdo, $sid, 'failed', $target['version'], $ver, 'agente ' . $ver . ': ' . ai_str($in['update_error'], 200));
        $canary->execute([0, 'falhou: ' . ai_str($in['update_error'], 200), $target['version'], $sid]);
    }
    $feat = is_array($in['features'] ?? null) ? $in['features'] : [];
    $delta = in_array('delta', $feat, true) && empty($in['status_only']);
    $dig = [];
    foreach (is_array($in['digests'] ?? null) ? $in['digests'] : [] as $k => $v)
        if (in_array($k, array_merge(AI_SLOW, ['inventory']), true) && is_string($v) && preg_match('/^[0-9a-f]{64}$/', $v)) $dig[$k] = $v;
    $have = $s['digests_json'] ? (json_decode($s['digests_json'], true) ?: []) : [];
    $resend = [];
    $runtime = null;
    if (empty($in['status_only'])) {
        $rt = ai_norm_runtime($in);
        if ($delta) {   // partes lentas que não vieram: mantém as guardadas (o digest diz se ainda são as actuais)
            $old = $s['runtime_json'] ? (json_decode($s['runtime_json'], true) ?: []) : [];
            foreach (AI_SLOW as $k) {
                if (array_key_exists($k, $in)) { if (isset($dig[$k])) $have[$k] = $dig[$k]; continue; }
                $rt[$k] = $old[$k] ?? null;
                if (isset($dig[$k]) && ($have[$k] ?? null) !== $dig[$k]) $resend[] = $k;
            }
        }
        $runtime = ai_clean_json($rt, 60000);
        if ($runtime === null) { $resend = array_values(array_unique(array_merge($resend, AI_SLOW))); $have = array_diff_key($have, array_flip(AI_SLOW)); }
    }
    // inventário: só vem quando muda (ou a pedido); guarda-se à parte
    if (is_array($in['inventory'] ?? null) && empty($in['status_only'])) {
        $inv = ai_clean_json(ai_norm_tree($in['inventory']), 120000);
        if ($inv !== null) {
            $isha = $dig['inventory'] ?? hash('sha256', $inv);
            $pdo->prepare("UPDATE aiimg_servers SET inventory_json=?, inventory_sha=?, inventory_at=NOW() WHERE id=?")->execute([$inv, $isha, $sid]);
            $s['inventory_sha'] = $isha;
        }
    } elseif ($delta && isset($dig['inventory']) && $dig['inventory'] !== $s['inventory_sha']) {
        $resend[] = 'inventory';
    }
    if (random_int(1, 50) === 1) ai_prune_history($pdo, $sid);
    $pdo->prepare("UPDATE aiimg_servers SET last_seen=NOW(), last_ip=?, proto=?, agent_version=COALESCE(NULLIF(?,''), agent_version),
                   release_version=?, release_sha=?, metrics_json=COALESCE(?, metrics_json), runtime_json=COALESCE(?, runtime_json), failed_version=?,
                   digests_json=COALESCE(?, digests_json),
                   hostname=COALESCE(NULLIF(?,''), hostname), os_info=COALESCE(NULLIF(?,''), os_info), agent_user=COALESCE(NULLIF(?,''), agent_user) WHERE id=?")
        ->execute([$_SERVER['REMOTE_ADDR'] ?? null, $proto, $ver, $relVer, $relSha,
                   ai_clean_json(ai_norm_metrics($in['metrics'] ?? null)), $runtime, $failed, $delta ? json_encode((object)$have) : null,
                   ai_str($in['hostname'] ?? '', 255), ai_str($in['os'] ?? '', 255), ai_str($in['user'] ?? '', 100), $sid]);

    $res = ['ok' => true, 'interval' => AI_BEAT_SECS, 'ack_events' => $ack];
    if ($delta) { $res['delta'] = true; if ($resend) $res['resend'] = array_values(array_unique($resend)); }
    if (in_array('maintenance', $feat, true))
        $res['maintenance'] = ['on' => (bool)(int)$s['maintenance'], 'note' => (string)($s['maintenance_note'] ?? '')];
    if ((int)$s['inventory_refresh'] && in_array('inventory', $feat, true)) {
        $res['inventory_refresh'] = true;
        $pdo->prepare("UPDATE aiimg_servers SET inventory_refresh=0 WHERE id=?")->execute([$sid]);
    }
    if ($s['clear_failed']) {
        $res['clear_failed'] = $s['clear_failed'];
        $pdo->prepare("UPDATE aiimg_servers SET clear_failed=NULL WHERE id=?")->execute([$sid]);
    }
    if ($target && $target['version'] === $failed) $target = null;
    if ($target && empty($in['status_only'])) {
        if ($proto >= 2) {
            if ($target['manifest_sha'] !== $relSha && ($rel['pending'] ?? null) !== $target['version'])
                $res['release'] = ['version' => $target['version'], 'manifest' => $target['manifest'],
                                   'signature' => $target['signature'], 'urgent' => (bool)$target['urgent'] || ($s['force_update'] ?? null) === $target['version']];
        } elseif ($ver !== $target['version']) {   // 1.0 → migra pelo canal antigo (sha256 + compile)
            $script = ai_fill(ai_release_files($pdo, (int)$target['id']), $s, '');
            $res['update'] = ['version' => $target['version'], 'sha256' => hash('sha256', $script)];
        }
    }
    // pacotes (só para agentes que os conhecem; suspensões e manutenção aplicam-se também)
    if (in_array('packages', $feat, true) && empty($in['status_only']) && ai_setting($pdo, 'updates_paused') !== '1' && !(int)$s['updates_paused'] && !(int)$s['maintenance']) {
        if ((int)$s['clear_pkg_failed']) {
            $res['clear_pkg_failed'] = true;
            $pdo->prepare("UPDATE aiimg_servers SET clear_pkg_failed=0 WHERE id=?")->execute([$sid]);
        }
        $have = is_array($in['packages'] ?? null) ? $in['packages'] : null;
        if ($have === null) {   // modo delta: o agente não reenviou os pacotes → os guardados (com sha)
            $rtp = $runtime ? json_decode($runtime, true) : ($s['runtime_json'] ? json_decode($s['runtime_json'], true) : []);
            $have = is_array($rtp['packages'] ?? null) ? $rtp['packages'] : [];
        }
        $res['packages'] = [];
        $res['packages_wanted'] = [];
        foreach (ai_pkg_targets($pdo) as $name => $p) {
            $res['packages_wanted'][] = $name;
            $h = is_array($have[$name] ?? null) ? $have[$name] : [];
            $failedP = is_array($h['failed'] ?? null) ? $h['failed'] : [];
            if ((($h['sha'] ?? null) === $p['manifest_sha'] && !empty($h['active'])) || (in_array($p['version'], $failedP, true) && empty($res['clear_pkg_failed']))) continue;
            $pm = json_decode($p['manifest'], true);
            if (ai_compat_problem(is_array($pm['requires'] ?? null) ? $pm['requires'] : [], ai_norm_metrics($in['metrics'] ?? null), $ver)) continue;   // incompatível: não oferecer
            $res['packages'][] = ['name' => $name, 'version' => $p['version'], 'manifest' => $p['manifest'], 'signature' => $p['signature']];
        }
    }
    // Installation Manager: relatórios das operações e o próximo pedido aprovado (um de cada vez por servidor)
    if (in_array('recipes', $feat, true) && empty($in['status_only'])) {
        $res['install_ack'] = [];
        $get = $pdo->prepare("SELECT id, status, mode, rid, version, log_ack, server_id, recover_of, shell_device_id FROM aiimg_installs WHERE id=? AND server_id=?");
        foreach (array_slice(is_array($in['installs'] ?? null) ? $in['installs'] : [], 0, 20) as $r) {
            if (!is_array($r) || !($iid = (int)($r['id'] ?? 0))) continue;
            $get->execute([$iid, $sid]);
            $row = $get->fetch();
            $st = in_array($r['status'] ?? '', ['running', 'done', 'failed'], true) ? $r['status'] : null;
            if (!$row || !$st) continue;
            if (!in_array($row['status'], ['sent', 'running'], true)) { $res['install_ack'][] = $iid; continue; }   // já fechado
            $pg = is_array($r['progress'] ?? null) ? ['pct' => ai_n($r['progress']['pct'] ?? null, 0, 100), 'msg' => ai_s($r['progress']['msg'] ?? '', 120)] : null;
            $log = is_string($r['log'] ?? null) ? mb_substr($r['log'], -60000) : null;
            $fin = $st !== 'running';
            $lc = $lv = [];
            if (is_array($r['logs'] ?? null)) {   // log_inc: só o que falta
                $log = null;
                $have = $row['log_ack'] === null ? null : (int)$row['log_ack'];
                if ($mg = ai_log_merge($have, $r['logs']['out'] ?? null, false)) { ai_log_sql('log', 'log', $mg, $lc, $lv); $have = $mg[1]; }
                if ($have !== null) $res['log_ack']["inst:$iid"] = ['out' => $have];
                if ($lc) $pdo->prepare("UPDATE aiimg_installs SET " . implode(', ', $lc) . " WHERE id=?")->execute(array_merge($lv, [$iid]));
            }
            $result = $fin && is_array($r['result'] ?? null) ? ai_clean_json(ai_norm_tree($r['result'], 0, true), 200000) : null;
            $err = $fin && $st === 'failed' ? ai_str(is_array($r['result'] ?? null) ? ($r['result']['error'] ?? 'falhou') : 'falhou', 500) : null;
            $pdo->prepare("UPDATE aiimg_installs SET status=?, progress_json=COALESCE(?, progress_json), log=COALESCE(?, log), result_json=COALESCE(?, result_json),
                           error=?, started_at=COALESCE(started_at, NOW()), ended_at=IF(?, NOW(), NULL) WHERE id=?")
                ->execute([$st, $pg ? json_encode($pg, JSON_UNESCAPED_UNICODE) : null, $log, $result, $err, $fin ? 1 : 0, $iid]);
            if ($fin) {
                $res['install_ack'][] = $iid;
                try { ai_shell_finish($pdo, $row, $st === 'done'); } catch (Throwable $e) { error_log('aiimage shell: ' . $e->getMessage()); }
                $lbl = ['dry_run' => 'dry-run', 'apply' => 'instalação', 'verify' => 'verificação', 'recover' => 'recuperação'][$row['mode']];
                ai_history($pdo, $sid, $st === 'done' ? 'install' : 'installfail', $row['version'], null,
                           ai_str("{$row['rid']} ($lbl): " . ($st === 'done' ? 'ok' : $err), 255));
            }
        }
        if (!$res['install_ack']) unset($res['install_ack']);
        // activação de modelos: o passo seguinte (os pedidos criados aqui seguem já nesta resposta)
        try { if (ai_su_advance($pdo, $sid, ai_su_ctx($pdo))) $res['interval'] = min($res['interval'], 10); }
        catch (Throwable $e) { error_log('aiimage setup: ' . $e->getMessage()); }
        $busy = $pdo->prepare("SELECT COUNT(*) FROM aiimg_installs WHERE server_id=? AND (status='running' OR (status='sent' AND sent_at > NOW() - INTERVAL 2 MINUTE))");
        $busy->execute([$sid]);
        if (!(int)$busy->fetchColumn()) {
            $q = $pdo->prepare("SELECT i.*, r.manifest, r.signature FROM aiimg_installs i JOIN aiimg_recipes r ON r.id=i.recipe_id
                                WHERE i.server_id=? AND i.status IN ('queued','sent') ORDER BY i.id LIMIT 1");
            $q->execute([$sid]);
            if ($o = $q->fetch()) {
                $deps = [];
                $rm = json_decode($o['manifest'], true);
                foreach ((array)($rm['recipe']['depends'] ?? []) as $d) {
                    $dr = ai_recipe_latest($pdo, (string)($d['recipe'] ?? ''));
                    if ($dr) $deps[] = ['recipe' => $dr['manifest'], 'signature' => $dr['signature']];
                }
                $res['installs'] = [['id' => (int)$o['id'], 'mode' => $o['mode'], 'recipe' => $o['manifest'], 'signature' => $o['signature'], 'deps' => $deps,
                                     'params' => $o['params_json'] ? (json_decode($o['params_json'], true) ?: (object)[]) : (object)[],
                                     'recover_of' => $o['recover_of'] ? (int)$o['recover_of'] : null]];
                try {
                    $sh = ai_shell_offer($pdo, $o, (array)($rm['recipe'] ?? []), $s, dirname(ai_base_url()) . '/shell.php', 'ai_sign', fn(int $u) => ai_st_is_admin($pdo, $u));
                    if ($sh) $res['installs'][0]['shell'] = $sh;
                } catch (Throwable $e) { error_log('aiimage shell: ' . $e->getMessage()); }
                $pdo->prepare("UPDATE aiimg_installs SET status='sent', sent_at=NOW() WHERE id=?")->execute([$o['id']]);
            }
        }
    }
    // Model Runtime: pedidos do Registry e relatórios (só agentes 2.8+)
    if (in_array('modelrt', $feat, true) && empty($in['status_only'])) ai_mr_poll($pdo, $s, ai_mr_norm_report($in['modelrt'] ?? null), $res);
    // Job Manager distribuído: reconciliação dos relatórios, cancelamentos e atribuições (só agentes 2.4+)
    if (in_array('jobs', $feat, true) && empty($in['status_only'])) {
        ai_jobs_expire($pdo);
        $jp = ai_jobs_poll($pdo, $s, $in, $runtime ? (json_decode($runtime, true) ?: []) : ($s['runtime_json'] ? (json_decode($s['runtime_json'], true) ?: []) : []));
        if (isset($jp['log_ack'])) { $res['log_ack'] = ($res['log_ack'] ?? []) + $jp['log_ack']; unset($jp['log_ack']); }
        $res += $jp;
        // Active Learning: importa selecções e medições que acabaram, sem ninguém ter a página aberta
        try {
            $js = $pdo->prepare('SELECT status FROM aiimg_jobs WHERE uuid=?');
            ai_al_sync($pdo, function (string $u) use ($js) { $js->execute([$u]); return $js->fetchColumn() ?: null; }, fn(int $u) => ai_md_deps($pdo, $u, ai_st_is_admin($pdo, $u)), fn(int $u) => ai_st_is_admin($pdo, $u), ai_names($pdo), null, 1);
        } catch (Throwable $e) { error_log('aiimage active: ' . $e->getMessage()); }
        // Training Manager: métricas por época, registo do modelo e avaliações
        try { ai_tr_sync($pdo, ai_md_deps($pdo, (int)$s['owner_id'], false), fn(int $u) => ai_md_deps($pdo, $u, ai_st_is_admin($pdo, $u)), fn(int $u) => ai_st_is_admin($pdo, $u), ai_names($pdo), null, 1); }
        catch (Throwable $e) { error_log('aiimage training: ' . $e->getMessage()); }
        // Experiments: importa as análises de erros que acabaram
        try { ai_xp_sync($pdo, ai_md_deps($pdo, (int)$s['owner_id'], false), fn(int $u) => ai_md_deps($pdo, $u, ai_st_is_admin($pdo, $u)), null, 1); }
        catch (Throwable $e) { error_log('aiimage experiments: ' . $e->getMessage()); }
        // Teacher–Student: junta as previsões dos professores e importa pseudo-labels, exportações e medições
        try { ai_ts_sync($pdo, ai_md_deps($pdo, (int)$s['owner_id'], false), fn(int $u) => ai_md_deps($pdo, $u, ai_st_is_admin($pdo, $u)), 1); }
        catch (Throwable $e) { error_log('aiimage teacher: ' . $e->getMessage()); }
        // Pipelines: disparos que chegaram à hora e o passo seguinte de uma execução em curso
        try { ai_pl_sync($pdo, fn(int $u) => ai_pl_deps($pdo, $u, ai_st_is_admin($pdo, $u)), fn(int $u) => ai_st_is_admin($pdo, $u), ai_names($pdo)); }
        catch (Throwable $e) { error_log('aiimage pipelines: ' . $e->getMessage()); }
        if (!empty($res['sched_fast'])) $res['interval'] = min($res['interval'], 5);   // baixa latência das tarefas interactivas (agente 2.5+: mínimo 5 s)
        unset($res['sched_fast']);
    }
    // Supervisão: métricas agregadas (1 upsert), alertas deste servidor, serviços, registos incrementais
    if (empty($in['status_only'])) {
        $now = time();
        $nm = ai_norm_metrics($in['metrics'] ?? null);
        if ($nm) {
            $running = count(array_filter((array)($in['jobs'] ?? []), fn($j) => is_array($j) && ($j['status'] ?? '') === 'running'));
            ai_metrics_record($pdo, $sid, $nm, $running, $now);
            $mc = ai_mon_config(ai_setting($pdo, 'mon_config'));
            $open = ai_alerts_open($pdo, "srv:$sid:");
            $act = [];
            foreach (ai_alert_server($nm, $sid, (string)$s['name'], $mc, $open) as $k => [$kind, $sev, $msg]) $act[$k] = [$kind, $sev, $msg, $sid];
            ai_alerts_sync($pdo, "srv:$sid:", $act, $sid, $open);
        }
        if (in_array('services', $feat, true)) {
            $done = [];
            $up = $pdo->prepare("UPDATE aiimg_service_actions SET status=?, detail=?, ended_at=NOW() WHERE id=? AND server_id=? AND status IN ('queued','sent')");
            foreach (array_slice(is_array($in['service_results'] ?? null) ? $in['service_results'] : [], 0, 20) as $x) {
                if (!is_array($x) || !($id = (int)($x['id'] ?? 0))) continue;
                $st = in_array($x['status'] ?? '', ['done', 'failed', 'refused'], true) ? $x['status'] : 'failed';
                $up->execute([$st, ai_str($x['detail'] ?? '', 300), $id, $sid]);
                if ($up->rowCount()) ai_history($pdo, $sid, 'service', null, null, ai_str("reinício de " . ($x['service'] ?? '?') . ": $st — " . ($x['detail'] ?? ''), 255));
                $done[] = $id;
            }
            if ($done) $res['service_ack'] = $done;
            $q = $pdo->prepare("SELECT id, service, force_restart FROM aiimg_service_actions WHERE server_id=? AND status IN ('queued','sent') ORDER BY id LIMIT 5");
            $q->execute([$sid]);
            foreach ($q->fetchAll() as $a) $res['service_actions'][] = ['id' => (int)$a['id'], 'service' => $a['service'], 'force' => (bool)(int)$a['force_restart']];
            if (!empty($res['service_actions']))
                $pdo->prepare("UPDATE aiimg_service_actions SET status='sent', sent_at=COALESCE(sent_at, NOW()) WHERE server_id=? AND status='queued'")->execute([$sid]);
        }
        ai_mon_sweep($pdo, $now);
    }
    if (in_array('log_inc', $feat, true)) $res['log_inc'] = 1;
    if (in_array('objstore', $feat, true) && empty($in['status_only'])) {   // MinIO: só o endereço de saúde e parâmetros (nunca credenciais)
        [$scfg] = ai_st_load($pdo);
        $res['objstore'] = $scfg['enabled'] ? ['enabled' => true, 'health' => ($scfg['agent_endpoint'] ?: $scfg['endpoint']) . '/minio/health/live',
                                               'part_mb' => $scfg['part_mb'], 'cache_gb' => $scfg['cache_gb'], 'verify_tls' => $scfg['verify_tls']]
                                            : ['enabled' => false];
    }
    ai_pk_tick();
    ai_json($res);
}

// ══════════════════════════════════════════════════════════════════
//  Web (sessão PHP)
// ══════════════════════════════════════════════════════════════════
if (session_status() === PHP_SESSION_NONE) session_start();
$uid = (int)($_SESSION['user_id'] ?? 0);
session_write_close();
if (!$uid) ai_err(401, 'Sessão expirada');
if ($method === 'POST' && ($_SERVER['HTTP_X_PK_AIIMAGE'] ?? '') !== '1') ai_err(403, 'Pedido recusado');

$isAdmin = false;
try {
    $st = $pdo->prepare('SELECT 1 FROM admin_users WHERE user_id=? LIMIT 1');
    $st->execute([$uid]);
    $isAdmin = (bool)$st->fetchColumn();
} catch (PDOException $e) {}

function ai_need_admin(bool $isAdmin): void { if (!$isAdmin) ai_err(403, 'Só administradores gerem releases'); }
function ai_server(PDO $pdo, int $id, int $uid, bool $isAdmin, bool $manage = true): array {
    $st = $pdo->prepare("SELECT * FROM aiimg_servers WHERE id=?");
    $st->execute([$id]);
    $s = $st->fetch();
    if (!$s) ai_err(404, 'Servidor não encontrado');
    if ($manage && (int)$s['owner_id'] !== $uid && !$isAdmin) ai_err(403, 'Só o dono ou um administrador pode fazer isto');
    return $s;
}
function ai_release(PDO $pdo, int $id): array {
    $st = $pdo->prepare("SELECT * FROM aiimg_releases WHERE id=?");
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) ai_err(404, 'Release não encontrada');
    return $r;
}
function ai_names(PDO $pdo): array {
    try { return $pdo->query("SELECT user_id, username FROM user_tokens")->fetchAll(PDO::FETCH_KEY_PAIR); }
    catch (PDOException $e) { return []; }
}
// Último evento de sucesso e último erro de actualização de cada servidor (2 consultas para todos)
function ai_last_events(PDO $pdo, ?int $sid = null): array {
    $out = [];
    $w = $sid ? ' AND server_id=' . (int)$sid : '';
    foreach (['ok' => "'healthy','installed','adopted','pkginstalled'", 'error' => "'failed','rollback','pkgfailed','crash'"] as $k => $types)
        foreach ($pdo->query("SELECT h.server_id, h.at, h.type, h.version, h.from_version, h.detail FROM aiimg_history h
                              JOIN (SELECT MAX(id) id FROM aiimg_history WHERE type IN ($types)$w GROUP BY server_id) m ON m.id = h.id")->fetchAll() as $e)
            $out[(int)$e['server_id']][$k] = ['at' => $e['at'], 'type' => $e['type'], 'version' => $e['version'], 'from' => $e['from_version'], 'detail' => (string)$e['detail']];
    return $out;
}
function ai_public(PDO $pdo, array $s, int $uid, array $names, bool $isAdmin, ?array $last = null): array {
    $manage = (int)$s['owner_id'] === $uid || $isAdmin;
    [$t, $why] = ai_target($pdo, $s);
    $rt = $s['runtime_json'] ? json_decode($s['runtime_json'], true) : null;
    $last = $last ?? (ai_last_events($pdo, (int)$s['id'])[(int)$s['id']] ?? []);
    $ap = ai_releases($pdo, ['approved']);
    $out = [
        'id' => (int)$s['id'], 'name' => $s['name'], 'notes' => (string)$s['notes'], 'run_as' => (string)($s['run_as'] ?? ''),
        'owner' => $names[(int)$s['owner_id']] ?? ('user' . $s['owner_id']), 'mine' => (int)$s['owner_id'] === $uid, 'can_manage' => $manage,
        'paired' => (bool)$s['token_hash'],
        'online' => $s['token_hash'] && $s['last_seen'] && (time() - strtotime($s['last_seen'])) < AI_ONLINE_SECS,
        'hostname' => $s['hostname'], 'os' => $s['os_info'], 'agent_user' => $s['agent_user'], 'agent_version' => $s['agent_version'],
        'proto' => (int)$s['proto'], 'release_version' => $s['release_version'], 'signed' => (bool)$s['release_sha'],
        'target_version' => $t['version'] ?? null, 'target_why' => $why, 'available_version' => $ap[0]['version'] ?? null,
        'last_ok' => $last['ok'] ?? null, 'last_error' => $last['error'] ?? null,
        'up_to_date' => $t ? ($t['manifest_sha'] === $s['release_sha']) : null,
        'updates_paused' => (bool)$s['updates_paused'], 'failed_version' => $s['failed_version'], 'force_update' => $s['force_update'] ?? null,
        'metrics' => $s['metrics_json'] ? json_decode($s['metrics_json'], true) : null, 'runtime' => $rt,
        'last_ip' => $s['last_ip'], 'last_seen' => $s['last_seen'], 'paired_at' => $s['paired_at'],
        'tags' => $s['tags'] ? (json_decode($s['tags'], true) ?: []) : [],
        'maintenance' => (bool)(int)$s['maintenance'], 'maintenance_note' => (string)($s['maintenance_note'] ?? ''), 'maintenance_since' => $s['maintenance_since'],
        'inventory' => $s['inventory_json'] ? json_decode($s['inventory_json'], true) : null, 'inventory_at' => $s['inventory_at'],
        'inventory_pending' => (bool)(int)$s['inventory_refresh'],
    ];
    if ($manage && $s['pair_code']) {
        $url = ai_base_url() . '?action=installer&code=' . rawurlencode($s['pair_code']);
        $dl = "curl -fsSL '$url' -o pk_aiimage_agent.py";
        $u = (string)($s['run_as'] ?? '');
        $out += [
            'installer_url' => $url, 'pair_expires' => $s['pair_expires'],
            'cmd_install' => $u !== '' ? "$dl && sudo python3 pk_aiimage_agent.py --install --user $u" : "$dl && python3 pk_aiimage_agent.py --install",
            'cmd_run' => "$dl && python3 pk_aiimage_agent.py",
        ];
    }
    return $out;
}
function ai_packages_public(PDO $pdo, array $names): array {
    $rows = $pdo->query("SELECT p.id, p.name, p.version, p.manifest, p.manifest_sha, p.status, p.notes, p.created_by, p.created_at, p.approved_by, p.approved_at, p.checks_json
                         FROM aiimg_packages p")->fetchAll();
    usort($rows, fn($a, $b) => strcmp($a['name'], $b['name']) ?: version_compare($b['version'], $a['version']));
    return array_map(function ($p) use ($names) {
        $m = json_decode($p['manifest'], true) ?: [];
        return ['id' => (int)$p['id'], 'name' => $p['name'], 'version' => $p['version'], 'status' => $p['status'], 'notes' => (string)$p['notes'],
                'sha' => $p['manifest_sha'], 'description' => (string)($m['description'] ?? ''), 'files' => count($m['files'] ?? []),
                'size' => array_sum(array_map(fn($f) => (int)($f['size'] ?? 0), $m['files'] ?? [])),
                'plugins' => array_keys((array)($m['plugins'] ?? [])), 'requires' => $m['requires'] ?? (object)[],
                'checks' => $p['checks_json'] ? json_decode($p['checks_json'], true) : null,
                'created_at' => $p['created_at'], 'created_by' => $names[(int)$p['created_by']] ?? '',
                'approved_at' => $p['approved_at'], 'approved_by' => $p['approved_by'] ? ($names[(int)$p['approved_by']] ?? '') : null];
    }, $rows);
}
function ai_disk_packages(PDO $pdo): array {
    $have = [];
    foreach ($pdo->query("SELECT name, version FROM aiimg_packages")->fetchAll() as $r)
        if (!isset($have[$r['name']]) || version_compare($r['version'], $have[$r['name']], '>')) $have[$r['name']] = $r['version'];
    $out = [];
    foreach (glob(AI_ASSETS . 'packages/*/package.json') ?: [] as $f) {
        $name = basename(dirname($f));
        $m = json_decode((string)@file_get_contents($f), true);
        $v = is_array($m) ? (string)($m['version'] ?? '') : '';
        $out[] = ['name' => $name, 'version' => $v, 'description' => is_array($m) ? mb_substr((string)($m['description'] ?? ''), 0, 300) : '',
                  'valid' => preg_match(AI_PKG_NAME, $name) && preg_match('/^\d+(\.\d+){1,3}$/', $v) && ($m['name'] ?? '') === $name,
                  'is_new' => !isset($have[$name]) || version_compare($v, $have[$name], '>')];
    }
    return $out;
}
function ai_recipe_latest(PDO $pdo, string $rid): ?array {
    $st = $pdo->prepare("SELECT * FROM aiimg_recipes WHERE rid=? AND status='active'");
    $st->execute([$rid]);
    $rows = $st->fetchAll();
    usort($rows, fn($a, $b) => version_compare($b['version'], $a['version']));
    return $rows[0] ?? null;
}
// Criar/aprovar pacotes e publicar receitas (Agent Updates, Installations e activação de modelos). Só depois de ai_need_admin; param o pedido com ai_err.
function ai_package_create(PDO $pdo, string $name, string $notes, int $uid): array {
    [$meta, $files] = ai_disk_package($name);
    $name = $meta['name'];
    $ver = $meta['version'];
    $st = $pdo->prepare("SELECT version FROM aiimg_packages WHERE name=?");
    $st->execute([$name]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v)
        if (version_compare($ver, $v, '<=')) ai_err(409, "A versão no disco (v$ver) não é maior que a v$v do pacote $name. Sobe version em packages/$name/package.json.");
    $checks = ai_package_checks($meta, $files, AI_ASSETS . "packages/$name/");
    if ($bad = ai_checks_failed($checks)) ai_json(['error' => "O pacote $name v$ver não foi criado: falhou nas verificações.\n- " . implode("\n- ", $bad), 'checks' => $checks], 422);
    if (ai_disk_package($name)[1] !== $files) ai_err(409, 'Os ficheiros do pacote mudaram durante as verificações. Tenta de novo.');
    $manifest = ai_build_package_manifest($meta, $files);
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO aiimg_packages (name, version, manifest, manifest_sha, signature, notes, created_by, checks_json) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$name, $ver, $manifest, hash('sha256', $manifest), ai_sign($manifest), ai_str($notes, 5000), $uid, json_encode($checks, JSON_UNESCAPED_UNICODE)]);
    $pid = (int)$pdo->lastInsertId();
    $ins = $pdo->prepare("INSERT INTO aiimg_package_files (package_id, name, sha256, content) VALUES (?,?,?,?)");
    foreach ($files as $n => $c) {
        $ins->bindValue(1, $pid, PDO::PARAM_INT); $ins->bindValue(2, $n); $ins->bindValue(3, hash('sha256', $c)); $ins->bindValue(4, $c, PDO::PARAM_LOB);
        $ins->execute();
    }
    $pdo->commit();
    return ['ok' => true, 'id' => $pid, 'name' => $name, 'version' => $ver];
}
function ai_package_approve(PDO $pdo, array $p, int $uid): void {
    if ($p['status'] !== 'draft') ai_err(409, 'Só pacotes em rascunho podem ser aprovados');
    $ck = $p['checks_json'] ? json_decode($p['checks_json'], true) : null;
    if (is_array($ck) && ($bad = ai_checks_failed($ck))) ai_err(409, 'O pacote falhou nas verificações: ' . implode('; ', $bad));
    $pf = [];
    $st = $pdo->prepare("SELECT name, content FROM aiimg_package_files WHERE package_id=?");
    $st->execute([$p['id']]);
    foreach ($st->fetchAll() as $f) $pf[$f['name']] = $f['content'];
    if ($e = ai_stored_problem($p['manifest'], $p['signature'], $pf)) ai_err(409, "O pacote não pode ser aprovado: $e");
    $pdo->prepare("UPDATE aiimg_packages SET status='approved', approved_by=?, approved_at=NOW() WHERE id=?")->execute([$uid, $p['id']]);
}
function ai_recipe_publish(PDO $pdo, string $rid, int $uid): array {
    if (!preg_match(AI_RECIPE_ID, $rid) || !is_file($f = AI_ASSETS . "recipes/$rid.json")) ai_err(404, 'Receita não encontrada em assets/aiimage/recipes/');
    $text = (string)file_get_contents($f);
    $r = json_decode($text, true);
    $ver = is_array($r) ? (string)($r['version'] ?? '') : '';
    $st = $pdo->prepare("SELECT version FROM aiimg_recipes WHERE rid=?");
    $st->execute([$rid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v)
        if (version_compare($ver, $v, '<=')) ai_err(409, "A versão no disco (v$ver) não é maior que a v$v já publicada. Sobe version em recipes/$rid.json.");
    $checks = ai_recipe_checks($text, $f);
    if ($bad = ai_checks_failed($checks)) ai_json(['error' => "A receita $rid v$ver não foi publicada: falhou nas verificações.\n- " . implode("\n- ", $bad), 'checks' => $checks], 422);
    if ((string)file_get_contents($f) !== $text) ai_err(409, 'A receita mudou durante as verificações. Tenta de novo.');
    $manifest = ai_build_recipe_manifest($r);
    $pdo->prepare("INSERT INTO aiimg_recipes (rid, version, title, manifest, manifest_sha, signature, created_by, checks_json) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$rid, $ver, ai_str($r['title'], 120), $manifest, hash('sha256', $manifest), ai_sign($manifest), $uid, json_encode($checks, JSON_UNESCAPED_UNICODE)]);
    return ['ok' => true, 'id' => (int)$pdo->lastInsertId(), 'rid' => $rid, 'version' => $ver];
}
// Activação de modelos (aiimage_setup.php): garante um pacote aprovado / uma receita publicada com a versão do disco
function ai_su_deps(PDO $pdo, int $uid, bool $isAdmin): array {
    $st = ai_md_deps($pdo, $uid, $isAdmin)['store'];
    return ['head' => $st['head'] ?? null, 'get' => $st['get'] ?? null, 'S' => ai_su_ctx($pdo),
        'publish_package' => function (string $name) use ($pdo, $uid) {
            [$meta] = ai_disk_package($name);
            $row = fn() => ai_pj_row($pdo, "SELECT * FROM aiimg_packages WHERE name=? AND version=?", [$name, $meta['version']]);
            $have = ai_pkg_targets($pdo)[$name] ?? null;
            if ($have && version_compare($have['version'], $meta['version'], '>=')) return;
            if (!$row()) ai_package_create($pdo, $name, 'Criado pela activação de um modelo', $uid);
            $p = $row();
            if ($p['status'] === 'retired') ai_err(409, "O pacote $name {$meta['version']} foi retirado: reactiva-o em Agent Updates → Pacotes");
            if ($p['status'] === 'draft') ai_package_approve($pdo, $p, $uid);
        },
        'publish_recipe' => function (string $rid) use ($pdo, $uid) {
            $disk = json_decode((string)@file_get_contents(AI_ASSETS . "recipes/$rid.json"), true);
            $r = ai_recipe_latest($pdo, $rid);
            if (!$r || version_compare((string)($disk['version'] ?? '0'), $r['version'], '>')) {
                if (ai_pj_row($pdo, "SELECT id FROM aiimg_recipes WHERE rid=? AND version=?", [$rid, (string)($disk['version'] ?? '')])) ai_err(409, "A receita $rid foi retirada: publica uma versão nova");
                ai_recipe_publish($pdo, $rid, $uid);
                $r = ai_recipe_latest($pdo, $rid);
            }
            return json_decode($r['manifest'], true)['recipe'];
        }];
}
function ai_su_ctx(PDO $pdo): array {
    return ['paused' => ai_setting($pdo, 'updates_paused') === '1', 'recipe' => fn(string $rid) => ai_recipe_latest($pdo, $rid),
            'pkg' => function (string $n) use ($pdo) { $p = ai_pkg_targets($pdo)[$n] ?? null; return $p ? ['version' => $p['version'], 'sha' => $p['manifest_sha']] : null; }];
}
function ai_recipes_public(PDO $pdo, array $names): array {
    $rows = $pdo->query("SELECT id, rid, version, title, manifest, manifest_sha, status, checks_json, created_by, created_at FROM aiimg_recipes")->fetchAll();
    usort($rows, fn($a, $b) => strcmp($a['rid'], $b['rid']) ?: version_compare($b['version'], $a['version']));
    return array_map(function ($r) use ($names) {
        $m = (json_decode($r['manifest'], true) ?: [])['recipe'] ?? [];
        return ['id' => (int)$r['id'], 'rid' => $r['rid'], 'version' => $r['version'], 'title' => $r['title'], 'status' => $r['status'], 'sha' => $r['manifest_sha'],
                'description' => (string)($m['description'] ?? ''), 'privileged' => !empty($m['privileged']), 'operations' => $m['operations'] ?? [],
                'requires' => $m['requires'] ?? (object)[], 'params' => $m['params'] ?? (object)[], 'depends' => array_map(fn($d) => $d['recipe'] ?? '', $m['depends'] ?? []),
                'steps' => array_map(fn($x) => ['id' => $x['id'] ?? '', 'title' => $x['title'] ?? ($x['id'] ?? ''), 'op' => $x['op'] ?? ''], $m['steps'] ?? []),
                'verify' => array_map(fn($x) => $x['title'] ?? ($x['check'] ?? ''), $m['verify'] ?? []), 'recover' => $m['recover'] ?? (object)[],
                'checks' => $r['checks_json'] ? json_decode($r['checks_json'], true) : null,
                'created_at' => $r['created_at'], 'created_by' => $names[(int)$r['created_by']] ?? ''];
    }, $rows);
}
function ai_disk_recipes(PDO $pdo): array {
    $have = [];
    foreach ($pdo->query("SELECT rid, version FROM aiimg_recipes")->fetchAll() as $r)
        if (!isset($have[$r['rid']]) || version_compare($r['version'], $have[$r['rid']], '>')) $have[$r['rid']] = $r['version'];
    $out = [];
    foreach (glob(AI_ASSETS . 'recipes/*.json') ?: [] as $f) {
        $m = json_decode((string)@file_get_contents($f), true);
        $id = basename($f, '.json');
        $v = is_array($m) ? (string)($m['version'] ?? '') : '';
        $out[] = ['rid' => $id, 'version' => $v, 'title' => is_array($m) ? mb_substr((string)($m['title'] ?? ''), 0, 120) : '',
                  'valid' => preg_match(AI_RECIPE_ID, $id) && is_array($m) && ($m['id'] ?? '') === $id && preg_match('/^\d+(\.\d+){1,3}$/', $v),
                  'is_new' => !isset($have[$id]) || version_compare($v, $have[$id], '>'), 'published' => $have[$id] ?? null];
    }
    return $out;
}
function ai_install_public(array $i, array $names): array {
    return ['id' => (int)$i['id'], 'server_id' => (int)$i['server_id'], 'rid' => $i['rid'], 'version' => $i['version'], 'mode' => $i['mode'],
            'params' => $i['params_json'] ? json_decode($i['params_json'], true) : (object)[], 'status' => $i['status'],
            'requested_by' => $names[(int)$i['requested_by']] ?? '', 'requested_at' => $i['requested_at'],
            'approved_by' => $i['approved_by'] ? ($names[(int)$i['approved_by']] ?? '') : null, 'approved_at' => $i['approved_at'],
            'dry_run_id' => $i['dry_run_id'] ? (int)$i['dry_run_id'] : null, 'recover_of' => $i['recover_of'] ? (int)$i['recover_of'] : null,
            'shell_device_id' => !empty($i['shell_device_id']) ? (int)$i['shell_device_id'] : null, 'sent_at' => $i['sent_at'], 'started_at' => $i['started_at'], 'ended_at' => $i['ended_at'],
            'progress' => $i['progress_json'] ? json_decode($i['progress_json'], true) : null, 'error' => $i['error']];
}
// Estado de cada receita em cada servidor: a última verificação/instalação/recuperação terminada
function ai_install_state(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT i.server_id, i.rid, i.version, i.mode, i.status, i.ended_at, i.error FROM aiimg_installs i
                          JOIN (SELECT MAX(id) id FROM aiimg_installs WHERE status IN ('done','failed') AND mode IN ('apply','verify','recover') GROUP BY server_id, rid) m ON m.id=i.id")->fetchAll() as $r)
        $out[(int)$r['server_id']][$r['rid']] = ['version' => $r['version'], 'mode' => $r['mode'], 'ok' => $r['status'] === 'done', 'at' => $r['ended_at'], 'error' => $r['error']];
    return $out;
}
function ai_install_row(PDO $pdo, int $id): array {
    $st = $pdo->prepare("SELECT * FROM aiimg_installs WHERE id=?");
    $st->execute([$id]);
    $i = $st->fetch();
    if (!$i) ai_err(404, 'Operação não encontrada');
    return $i;
}
// ── Job Manager: base de dados (lease, heartbeat do agente, atribuição) ──
function ai_job_json(?string $j, bool $obj = false) {
    $v = $j ? json_decode($j, true) : null;
    return $obj ? ($v ?: (object)[]) : ($v ?? []);
}
function ai_job_offer(array $j): array {
    return ['uuid' => $j['uuid'], 'run_id' => $j['run_id'], 'type' => $j['type'], 'name' => $j['name'],
            'params' => ai_job_json($j['params_json'], true), 'priority' => (int)$j['priority'],
            'requirements' => ai_job_json($j['req_json'], true), 'timeout' => (int)$j['timeout_s'],
            'inputs' => ai_job_json($j['inputs_json']), 'outputs' => ai_job_json($j['outputs_json']),
            'recover_of' => $j['recover_of'], 'attempt' => (int)$j['attempts'], 'lease' => AI_JOB_LEASE,
            'category' => $j['category'] ?? 'batch', 'gpus' => json_decode((string)($j['planned_gpus'] ?? ''), true) ?: []];   // GPUs escolhidas pelo escalonador
}
function ai_job_label(array $j): string { return $j['name'] . ' [' . substr($j['uuid'], 0, 8) . ']'; }
// Leases expirados (corre em cada heartbeat e em cada "list"; consultas pelo índice de estado)
function ai_jobs_expire(PDO $pdo): void {
    $rows = $pdo->query("SELECT * FROM aiimg_jobs WHERE status IN ('assigned','running') AND lease_expires < NOW() LIMIT 200")->fetchAll();
    $run = $pdo->prepare("UPDATE aiimg_job_runs SET status=?, detail=? WHERE run_id=? AND status IN ('assigned','running')");
    foreach ($rows as $j) {
        $cancel = (int)$j['cancel_requested'];
        if ($j['status'] === 'assigned') {   // o agente nunca confirmou: volta à fila (se a execução aparecer depois, é retomada)
            $set = $cancel ? "status='cancelled', ended_at=NOW(), error='cancelada'" : "status='queued', last_run=run_id, run_id=NULL, server_id=NULL";
            $why = 'o agente não confirmou a atribuição';
        } else {
            $set = $cancel ? "status='cancelled', ended_at=NOW(), error='cancelada (servidor sem comunicação)'"
                           : "status='interrupted', error='sem notícias do servidor há mais de " . AI_JOB_LEASE . " s (a execução pode continuar; é reconciliada quando o agente voltar)'";
            $why = 'sem notícias do servidor (lease expirado)';
        }
        $u = $pdo->prepare("UPDATE aiimg_jobs SET $set WHERE id=? AND status=? AND run_id=?");
        $u->execute([$j['id'], $j['status'], $j['run_id']]);
        if (!$u->rowCount()) continue;
        $run->execute([$j['status'] === 'assigned' ? 'expired' : 'unreachable', $why, $j['run_id']]);
        if ($j['status'] === 'running' && $j['server_id'])
            ai_history($pdo, (int)$j['server_id'], $cancel ? 'jobcancel' : 'jobinterrupt', null, null, ai_job_label($j) . ': ' . $why);
    }
    // recuperação automática: interrompida por falta de notícias há mais de um lease → volta à fila; se a execução
    // antiga reaparecer antes de outra ser atribuída, é retomada (last_run) em vez de se arrancar outra
    $st = $pdo->query("SELECT id, run_id FROM aiimg_jobs WHERE status='interrupted' AND auto_recover=1 AND cancel_requested=0 AND run_id IS NOT NULL
                       AND lease_expires < NOW() - INTERVAL " . AI_JOB_LEASE . " SECOND LIMIT 100");
    $u = $pdo->prepare("UPDATE aiimg_jobs SET status='queued', last_run=run_id, recover_of=run_id, run_id=NULL, lease_expires=NULL WHERE id=? AND status='interrupted' AND run_id=?");
    foreach ($st->fetchAll() as $j) $u->execute([$j['id'], $j['run_id']]);
}
// Aplica a decisão da reconciliação de um relatório (ai_job_decide) e prepara a resposta ao agente
function ai_job_apply(PDO $pdo, int $sid, ?array $job, ?array $run, array $r, array &$out, array &$stats): void {
    $d = ai_job_decide($job, $run, $r, $sid);
    $rid = (string)$r['run_id'];
    if ($d['reply'] === 'ack') $out['job_ack'][] = $rid;
    if ($d['reply'] === 'abort') $out['job_abort'][] = ['run_id' => $rid, 'reason' => $d['reason']];
    if ($d['stat']) $stats[$d['stat']] = ($stats[$d['stat']] ?? 0) + 1;
    $fin = in_array($r['status'] ?? '', AI_JOB_REP_FINAL, true);
    $err = ai_s($r['error'] ?? '', 255);
    if ($run && $d['run'])
        $pdo->prepare("UPDATE aiimg_job_runs SET status=?, last_report=NOW(), started_at=COALESCE(started_at, IF(?, NOW(), NULL)),
                       ended_at=IF(?, COALESCE(ended_at, NOW()), ended_at), local_id=COALESCE(?, local_id), detail=COALESCE(?, detail) WHERE run_id=?")
            ->execute([$d['run'], in_array($r['status'], ['accepted', 'running'], true) ? 1 : 0, $fin || $d['run'] === 'superseded' ? 1 : 0,
                       ai_s($r['local_id'] ?? null, 40, '/[^\w.\-]/'), $err ?: ($d['reason'] ?: null), $rid]);
    if ($d['set'] === null || !$job) return;
    $cols = [];
    $vals = [];
    foreach ($d['set'] as $k => $v) { $cols[] = "$k=?"; $vals[] = $v; }
    $pg = ai_norm_progress($r['progress'] ?? null);   // pct, msg, step/total, eta, métricas
    if ($pg) { $cols[] = 'progress_json=?'; $vals[] = json_encode($pg, JSON_UNESCAPED_UNICODE); }
    if (is_array($r['logs'] ?? null)) {   // agente com log_inc: só o que falta, por offsets; o PK confirma até onde tem
        $ack = [];
        foreach (['out' => ['log', 'log', true], 'err' => ['err_log', 'err', false]] as $stream => [$col, $pfx, $drop]) {
            $have = isset($job["{$pfx}_ack"]) ? (int)$job["{$pfx}_ack"] : null;
            $mg = isset($r['logs'][$stream]) ? ai_log_merge($have, $r['logs'][$stream], $drop) : null;
            if ($mg) { ai_log_sql($col, $pfx, $mg, $cols, $vals); $have = $mg[1]; }
            if ($have !== null) $ack[$stream] = $have;
        }
        if ($ack) $out['log_ack']["job:$rid"] = $ack;
    } elseif (is_string($r['log'] ?? null)) { $cols[] = 'log=?'; $vals[] = mb_substr($r['log'], -60000); }   // agentes antigos: o fim, substituído
    if ($fin && is_array($r['result'] ?? null) && ($res = ai_clean_json(ai_norm_tree($r['result'], 0, true), 200000)) !== null) { $cols[] = 'result_json=?'; $vals[] = $res; }
    if (isset($r['exit_code']) && is_numeric($r['exit_code'])) { $cols[] = 'exit_code=?'; $vals[] = (int)$r['exit_code']; }
    if (is_array($r['gpus'] ?? null) && !$fin && ($g = array_values(array_unique(array_map('intval', array_filter(array_slice($r['gpus'], 0, 16), fn($x) => is_numeric($x) && $x >= 0 && $x < 64)))))) {
        $cols[] = 'planned_gpus=?'; $vals[] = json_encode($g);   // as GPUs que o agente usou de facto
    }
    $cols[] = 'last_report=NOW()';
    $new = $d['set']['status'] ?? $job['status'];
    if ($d['lease']) $cols[] = 'lease_expires=NOW() + INTERVAL ' . AI_JOB_LEASE . ' SECOND, started_at=COALESCE(started_at, NOW())';
    if (in_array($new, ['completed', 'failed', 'cancelled', 'interrupted'], true)) $cols[] = 'ended_at=NOW()';
    if ($new === 'queued') $cols[] = 'ended_at=NULL, started_at=NULL, lease_expires=NULL, server_id=NULL';
    if ($new === 'running') $cols[] = 'ended_at=NULL';
    $vals[] = $job['id'];
    $vals[] = $job['status'];
    $vals[] = $job['run_id'];
    $u = $pdo->prepare("UPDATE aiimg_jobs SET " . implode(', ', $cols) . " WHERE id=? AND status=? AND run_id <=> ?");   // só se ninguém a mudou entretanto
    $u->execute($vals);
    if ($u->rowCount() && $d['event']) ai_history($pdo, $sid, $d['event'][0], null, null, ai_job_label($job) . ': ' . $d['event'][1]);
}
// Heartbeat de um agente com "jobs": relatórios → reconciliação → paragens → atribuições novas
function ai_jobs_poll(PDO $pdo, array $s, array $in, array $rt): array {
    $sid = (int)$s['id'];
    $out = ['job_ack' => [], 'job_abort' => [], 'job_cancel' => [], 'job_offers' => []];
    $stats = [];
    $reps = [];
    foreach (array_slice(is_array($in['djobs'] ?? null) ? array_values($in['djobs']) : [], 0, 50) as $r)
        if (is_array($r) && preg_match(AI_JOB_RUN, (string)($r['run_id'] ?? ''))) $reps[$r['run_id']] = $r;
    $gJob = $pdo->prepare("SELECT " . AI_JOB_COLS . ", log_ack, err_ack FROM aiimg_jobs WHERE uuid=?");   // sem os registos (até 256 KB cada)
    $gRun = $pdo->prepare("SELECT * FROM aiimg_job_runs WHERE run_id=?");
    foreach ($reps as $rid => $r) {
        $gJob->execute([(string)($r['uuid'] ?? '')]);
        $gRun->execute([(string)$rid]);
        ai_job_apply($pdo, $sid, $gJob->fetch() ?: null, $gRun->fetch() ?: null, $r, $out, $stats);
    }
    // execuções actuais deste servidor que o agente não reportou
    $q = $pdo->prepare("SELECT " . AI_JOB_COLS . ", log_ack, err_ack FROM aiimg_jobs WHERE server_id=? AND status IN ('assigned','running') AND run_id IS NOT NULL");
    $q->execute([$sid]);
    $pending = 0;
    foreach ($q->fetchAll() as $j) {
        if (isset($reps[$j['run_id']])) continue;
        if ($j['status'] === 'assigned') {   // a resposta com a oferta perdeu-se: reenvia (o agente ignora run_ids que já conhece)
            if (!(int)$j['cancel_requested']) { $out['job_offers'][] = ai_job_offer($j); $pending++; }
            continue;
        }
        $gRun->execute([$j['run_id']]);   // running mas o agente já não a conhece (dados apagados, outro HOME…)
        ai_job_apply($pdo, $sid, $j, $gRun->fetch() ?: null, ['run_id' => $j['run_id'], 'uuid' => $j['uuid'], 'status' => 'interrupted',
                     'error' => 'o agente já não conhece esta execução'], $out, $stats);
    }
    if (is_array($in['djobs_reconnect'] ?? null) && ($reps || $stats)) {
        $t = [];
        foreach (['reconciled' => 'reencontradas', 'readopted' => 'retomadas', 'aborted' => 'paradas', 'interrupted' => 'perdidas'] as $k => $l)
            if (!empty($stats[$k])) $t[] = "$stats[$k] $l";
        ai_history($pdo, $sid, 'jobreconcile', null, null, 'ligação restabelecida após ' . (int)ai_n($in['djobs_reconnect']['offline_secs'] ?? 0, 0) . ' s: '
                   . count($reps) . ' execução(ões) reportada(s)' . ($t ? ' — ' . implode(', ', $t) : ''));
    }
    // ── escalonador: visão deste servidor → plano global (todas as tarefas em fila × todos os servidores) → este
    //    servidor recebe só as tarefas planeadas para ele; as outras ficam reservadas para o servidor escolhido
    $cap = is_array($in['djobs_cap'] ?? null) ? $in['djobs_cap'] : null;
    $now = time();
    $view = $cap ? ai_sched_server_view($s, $rt, ai_norm_metrics($in['metrics'] ?? null) ?? [], $cap, $pending, $now) : null;
    if ($view && (int)$s['maintenance']) $view['maintenance'] = true;
    $stored = $view;
    $queued = $pdo->query("SELECT id, uuid, type, category, priority, preemptible, req_json, inputs_json, pin_server_id, created_by, creator_admin, recover_of,
                           planned_server_id, planned_gpus, sched_note, UNIX_TIMESTAMP(created_at) AS created_ts, UNIX_TIMESTAMP(planned_at) AS planned_ts
                           FROM aiimg_jobs WHERE status='queued' AND run_id IS NULL AND cancel_requested=0 ORDER BY priority DESC, id LIMIT 300")->fetchAll();
    if ($queued) {
        $cfg = ai_sched_config(ai_setting($pdo, 'sched_config'));
        $views = [];
        foreach ($pdo->query("SELECT id, name, owner_id, maintenance, tags, sched_json, UNIX_TIMESTAMP(last_seen) AS seen FROM aiimg_servers
                              WHERE token_hash IS NOT NULL AND sched_json IS NOT NULL AND id<>" . $sid)->fetchAll() as $r) {
            $v = json_decode($r['sched_json'], true);
            if (!is_array($v)) continue;
            $views[(int)$r['id']] = array_merge($v, ['id' => (int)$r['id'], 'name' => $r['name'], 'owner_id' => (int)$r['owner_id'], 'maintenance' => (bool)(int)$r['maintenance'],
                                    'tags' => $r['tags'] ? (json_decode($r['tags'], true) ?: []) : [], 'seen_ts' => (int)$r['seen']]);
        }
        if ($view) $views[$sid] = $view;
        $counts = ['global' => [], 'user' => []];
        foreach ($pdo->query("SELECT category, created_by, server_id, COUNT(*) AS n FROM aiimg_jobs WHERE status IN ('assigned','running') GROUP BY category, created_by, server_id")->fetchAll() as $r) {
            $counts['global'][$r['category']] = ($counts['global'][$r['category']] ?? 0) + (int)$r['n'];
            $counts['user'][(int)$r['created_by']][$r['category']] = ($counts['user'][(int)$r['created_by']][$r['category']] ?? 0) + (int)$r['n'];
            if (isset($views[(int)$r['server_id']])) $views[(int)$r['server_id']]['cat_running'][$r['category']] = ($views[(int)$r['server_id']]['cat_running'][$r['category']] ?? 0) + (int)$r['n'];
        }
        foreach ($pdo->query("SELECT uuid, type, category, preemptible, preemptions, req_json, planned_gpus, server_id FROM aiimg_jobs
                              WHERE status='running' AND category='batch' AND preemptible=1 AND preempt_requested=0 AND cancel_requested=0")->fetchAll() as $r)
            if (isset($views[(int)$r['server_id']])) $views[(int)$r['server_id']]['running_jobs'][] = ['uuid' => $r['uuid'], 'type' => $r['type'], 'category' => 'batch',
                'preemptible' => true, 'preemptions' => (int)$r['preemptions'], 'req' => ai_job_json($r['req_json']), 'gpus' => json_decode((string)$r['planned_gpus'], true) ?: []];
        $avoid = [];
        foreach ($pdo->query("SELECT DISTINCT job_id, server_id FROM aiimg_job_runs WHERE status='rejected' AND ended_at > NOW() - INTERVAL 120 SECOND")->fetchAll() as $r)
            $avoid[(int)$r['job_id']][] = (int)$r['server_id'];
        $prevSrv = [];
        $ofs = array_values(array_filter(array_column($queued, 'recover_of')));
        if ($ofs) {
            $st = $pdo->prepare("SELECT run_id, server_id FROM aiimg_job_runs WHERE run_id IN (" . implode(',', array_fill(0, count($ofs), '?')) . ")");
            $st->execute($ofs);
            $prevSrv = array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
        }
        $jobs = [];
        foreach ($queued as $q) $jobs[] = ['id' => (int)$q['id'], 'uuid' => $q['uuid'], 'type' => $q['type'], 'category' => $q['category'], 'priority' => (int)$q['priority'],
            'req' => ai_job_json($q['req_json']), 'inputs' => ai_job_json($q['inputs_json']), 'server_id' => $q['pin_server_id'], 'created_by' => (int)$q['created_by'],
            'creator_admin' => (int)$q['creator_admin'], 'queued_ts' => (int)$q['created_ts'], 'avoid' => $avoid[(int)$q['id']] ?? [],
            'affinity_servers' => isset($prevSrv[$q['recover_of']]) ? [$prevSrv[$q['recover_of']]] : [],
            'planned_server_id' => $q['planned_server_id'] ? (int)$q['planned_server_id'] : null, 'planned_ts' => (int)$q['planned_ts']];
        $plan = ai_sched_plan($jobs, array_values($views), $cfg, $now, $counts);
        $byId = array_column($queued, null, 'id');
        $upd = $pdo->prepare("UPDATE aiimg_jobs SET status='assigned', server_id=?, run_id=?, attempts=attempts+1, assigned_at=NOW(), last_report=NULL, planned_server_id=NULL,
                              planned_at=NULL, planned_gpus=?, sched_note=?, lease_expires=NOW() + INTERVAL " . AI_JOB_ASSIGN_LEASE . " SECOND, progress_json=NULL, error=NULL
                              WHERE id=? AND status='queued' AND run_id IS NULL");
        $ins = $pdo->prepare("INSERT INTO aiimg_job_runs (run_id, job_id, server_id, attempt, status, recover_of, assigned_at) VALUES (?,?,?,?,'assigned',?,NOW())");
        // planned_at antes de planned_server_id: o MySQL aplica o SET da esquerda para a direita
        $note = $pdo->prepare("UPDATE aiimg_jobs SET planned_at=IF(planned_server_id <=> ?, COALESCE(planned_at, NOW()), IF(? IS NULL, NULL, NOW())), planned_server_id=?, planned_gpus=?,
                               sched_note=? WHERE id=? AND status='queued' AND run_id IS NULL");
        $n = 0;
        foreach ($plan['place'] as $jid => [$psid, $gp, $score, $why]) {
            $txt = ai_str((($psid === $sid || !isset($views[$psid])) ? '' : 'reservada para ' . ($views[$psid]['name'] ?? "#$psid") . ': ') . ($why ? implode('; ', $why) : 'compatível') . " (pontuação $score)", 255);
            $q = $byId[$jid];
            if ($psid === $sid && $n < 5 && $view && $view['cap']['accepting'] && !$view['maintenance']) {
                $runId = bin2hex(random_bytes(16));
                $upd->execute([$sid, $runId, $gp ? json_encode($gp) : null, ai_str('atribuída: ' . ($why ? implode('; ', $why) : 'compatível'), 255), $jid]);
                if (!$upd->rowCount()) continue;   // outro servidor ficou com ela no mesmo instante
                $full = $pdo->prepare("SELECT * FROM aiimg_jobs WHERE id=?");
                $full->execute([$jid]);
                $j = $full->fetch();
                $ins->execute([$runId, $jid, $sid, (int)$j['attempts'], $j['recover_of']]);
                $out['job_offers'][] = ai_job_offer($j);
                ai_sched_reserve($stored, ['type' => $q['type'], 'category' => $q['category'], 'req' => ai_job_json($q['req_json'])], array_map(fn($i) => ['i' => $i], $gp));
                $n++;
                continue;
            }
            $gj = $gp ? json_encode($gp) : null;
            if ((int)$q['planned_server_id'] !== $psid || $q['sched_note'] !== $txt || $q['planned_gpus'] !== $gj) $note->execute([$psid, $psid, $psid, $gj, $txt, $jid]);
        }
        foreach ($plan['wait'] as $jid => $why) {
            $txt = ai_str('à espera: ' . $why, 255);
            if ($byId[$jid]['sched_note'] !== $txt || $byId[$jid]['planned_server_id'] !== null) $note->execute([null, null, null, null, $txt, $jid]);
        }
        foreach ($plan['preempt'] as [$jid, $buuid, $bsid]) {
            $pp = $pdo->prepare("UPDATE aiimg_jobs SET preempt_requested=1 WHERE uuid=? AND status='running' AND category='batch' AND preemptible=1 AND cancel_requested=0 AND preempt_requested=0");
            $pp->execute([$buuid]);
            if ($pp->rowCount()) ai_history($pdo, (int)$bsid, 'jobpreempt', null, null, ai_str('lote ' . substr($buuid, 0, 8) . ' a suspender para a tarefa interactiva #' . $jid, 255));
        }
        foreach ($plan['place'] + $plan['wait'] as $jid => $_) if (($byId[$jid]['category'] ?? '') === 'interactive') $out['sched_fast'] = true;
    }
    if ((int)ai_setting($pdo, 'sched_interactive_at', '0') > $now - 600) $out['sched_fast'] = true;   // interactivas recentes: heartbeats mais curtos
    $pdo->prepare("UPDATE aiimg_servers SET sched_json=? WHERE id=?")->execute([$stored ? json_encode(array_diff_key($stored, array_flip(['cat_running', 'running_jobs'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, $sid]);
    // paragens pedidas (cancelamento no PK ou suspensão de um lote pelo escalonador)
    $c = $pdo->prepare("SELECT uuid, run_id, cancel_requested FROM aiimg_jobs WHERE server_id=? AND (cancel_requested=1 OR preempt_requested=1) AND status IN ('assigned','running') AND run_id IS NOT NULL");
    $c->execute([$sid]);
    foreach ($c->fetchAll() as $j) $out['job_cancel'][] = ['uuid' => $j['uuid'], 'run_id' => $j['run_id'],
                                                           'reason' => (int)$j['cancel_requested'] ? 'cancelada no PK' : 'suspensa pelo escalonador (tarefa interactiva)'];
    return array_filter($out);
}
function ai_job_public(array $j, array $names, int $uid, bool $isAdmin, array $owners): array {
    return ['id' => (int)$j['id'], 'uuid' => $j['uuid'], 'type' => $j['type'], 'name' => $j['name'], 'params' => ai_job_json($j['params_json'], true),
            'priority' => (int)$j['priority'], 'requirements' => ai_job_json($j['req_json'], true),
            'pin_server_id' => $j['pin_server_id'] ? (int)$j['pin_server_id'] : null, 'server_id' => $j['server_id'] ? (int)$j['server_id'] : null,
            'status' => $j['status'], 'run_id' => $j['run_id'], 'last_run' => $j['last_run'], 'recover_of' => $j['recover_of'],
            'cancel_requested' => (bool)(int)$j['cancel_requested'], 'timeout' => (int)$j['timeout_s'],
            'inputs' => ai_job_json($j['inputs_json']), 'outputs' => ai_job_json($j['outputs_json']),
            'max_attempts' => (int)$j['max_attempts'], 'auto_recover' => (bool)(int)$j['auto_recover'], 'attempts' => (int)$j['attempts'], 'failures' => (int)$j['failures'],
            'progress' => $j['progress_json'] ? json_decode($j['progress_json'], true) : null, 'error' => $j['error'],
            'exit_code' => $j['exit_code'] === null ? null : (int)$j['exit_code'],
            'created_by' => $names[(int)$j['created_by']] ?? ('user' . $j['created_by']), 'created_at' => $j['created_at'],
            'assigned_at' => $j['assigned_at'], 'started_at' => $j['started_at'], 'ended_at' => $j['ended_at'],
            'lease_expires' => $j['lease_expires'], 'last_report' => $j['last_report'],
            'category' => $j['category'] ?? 'batch', 'preemptible' => (bool)(int)($j['preemptible'] ?? 0), 'preempt_requested' => (bool)(int)($j['preempt_requested'] ?? 0),
            'preemptions' => (int)($j['preemptions'] ?? 0), 'planned_server_id' => !empty($j['planned_server_id']) ? (int)$j['planned_server_id'] : null,
            'gpus' => json_decode((string)($j['planned_gpus'] ?? ''), true) ?: [], 'sched_note' => $j['sched_note'] ?? null,
            'can_manage' => $isAdmin || (int)$j['created_by'] === $uid || ($j['server_id'] && ($owners[(int)$j['server_id']] ?? -1) === $uid)];
}
function ai_job_row(PDO $pdo, string $uuid, int $uid, bool $isAdmin): array {
    $st = $pdo->prepare("SELECT * FROM aiimg_jobs WHERE uuid=?");
    $st->execute([$uuid]);
    $j = $st->fetch();
    if (!$j) ai_err(404, 'Tarefa não encontrada');
    return $j;
}
function ai_job_need_manage(PDO $pdo, array $j, int $uid, bool $isAdmin): void {
    if ($isAdmin || (int)$j['created_by'] === $uid) return;
    if ($j['server_id']) {
        $st = $pdo->prepare("SELECT owner_id FROM aiimg_servers WHERE id=?");
        $st->execute([$j['server_id']]);
        if ((int)$st->fetchColumn() === $uid) return;
    }
    ai_err(403, 'Só quem lançou a tarefa, o dono do servidor ou um administrador pode fazer isto');
}
// Cancelar (permissões já verificadas por quem chama): em fila → já; atribuída ou a correr → o agente pára-a no próximo heartbeat
function ai_job_cancel(PDO $pdo, array $j): array {
    if (in_array($j['status'], AI_JOB_FINAL, true)) return ['ok' => true, 'status' => $j['status']];
    if (in_array($j['status'], ['queued', 'interrupted'], true)) {
        $pdo->prepare("UPDATE aiimg_jobs SET status='cancelled', cancel_requested=1, ended_at=NOW(), error='cancelada', last_run=NULL WHERE id=? AND status=?")
            ->execute([$j['id'], $j['status']]);
        if ($j['run_id']) $pdo->prepare("UPDATE aiimg_job_runs SET status='cancelled', ended_at=COALESCE(ended_at, NOW()), detail='cancelada no PK' WHERE run_id=?")->execute([$j['run_id']]);
        return ['ok' => true, 'status' => 'cancelled'];
    }
    $pdo->prepare("UPDATE aiimg_jobs SET cancel_requested=1 WHERE id=?")->execute([$j['id']]);
    return ['ok' => true, 'status' => $j['status'], 'pending' => true];
}
function ai_new_pair_code(PDO $pdo, int $id): void {
    $pdo->prepare("UPDATE aiimg_servers SET pair_code=?, pair_expires=NOW() + INTERVAL " . AI_PAIR_HOURS . " HOUR WHERE id=?")
        ->execute([ai_rand(24), $id]);
}

$in = $method === 'POST' ? ai_body() : [];
$POST = fn() => $method === 'POST' || ai_err(405, 'POST');

// Projects (api/aiimage_projects.php): permissões verificadas lá, por projecto e por acção
if (in_array($action, AI_PJ_ACTIONS, true)) {
    try { ai_json(ai_pj_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET)); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
// Dataset Manager (api/aiimage_datasets.php): permissões do projecto verificadas lá. O manifesto publicado é gravado
// pelo PK (credenciais só no servidor) com If-None-Match e checksum; nunca substitui um objecto existente.
if (in_array($action, AI_DS_ACTIONS, true) || in_array($action, AI_AN_ACTIONS, true) || $action === 'wf_publish') {   // wf_publish = ds_publish depois de verificar a revisão (mesmo armazenamento)
    $store = [];
    if (in_array($action, ['ds_publish', 'ds_verify', 'an_put', 'wf_publish'], true)) {
        [$scfg, $secret] = ai_st_load($pdo);
        if ($scfg['enabled']) {
            $cpk = ai_st_client($scfg, $secret);
            $store['head'] = function (string $b, string $k) use ($cpk) {
                $h = ai_st_head($cpk, $b, $k);
                return is_array($h) && !isset($h['error']) ? $h : ($h === null ? ['sha256' => null, 'size' => -1] : null);
            };
            $store['put'] = function (string $b, string $k, string $body, string $sha, string $ctype = 'application/x-ndjson') use ($cpk, $scfg, $pdo, $uid) {
                if ($p = ai_st_key_problem($b, $k)) return $p;
                $h = ai_st_head($cpk, $b, $k);
                if (is_array($h) && isset($h['error'])) return $h['error'];
                if ($h !== null) return $h['sha256'] === $sha ? null : 'exists';
                $hd = ai_st_meta_headers($sha, basename($k), $ctype) + ['x-amz-checksum-sha256' => ai_st_b64($sha)]
                    + ($scfg['cond_put'] ? ['if-none-match' => '*'] : []);
                $r = ai_st_s3($cpk, 'PUT', $b, $k, [], ['body' => $body, 'headers' => $hd, 'timeout' => 120]);
                if ($r['status'] === 412) return 'exists';
                if ($r['status'] !== 200) return s3_error_msg($r);
                (new AiStPdoRepo($pdo))->add(['bucket' => $b, 'key' => $k, 'sha256' => $sha, 'size' => strlen($body), 'name' => basename($k), 'ctype' => $ctype, 'user_id' => $uid]);
                return null;
            };
        }
    }
    try {
        $r = $action === 'wf_publish'
            ? ai_wf_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ['store' => $store])
            : (in_array($action, AI_AN_ACTIONS, true)
            ? ai_an_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, $store)
            : ai_ds_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, $store));
    }
    catch (AiAnInvalid $e) { http_response_code(422); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['error' => $e->getMessage(), 'errors' => $e->errors], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
    if (isset($r['__raw'])) {
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $r['filename'] . '"');
        header('X-Content-Type-Options: nosniff');
        echo $r['__raw'];
        exit;
    }
    ai_json($r);
}

// Importação/exportação de datasets (api/aiimage_io.php): as tarefas correm nos servidores (pacote pkio); o PK cria-as,
// lê os relatórios no MinIO e aplica. Ligações S3 externas: o PK lista e pré-assina (24 h) — o segredo nunca sai daqui.
// Ontologias, correspondências, cobertura e datasets agregados (api/aiimage_ontology.php): permissões do projecto verificadas lá
if (in_array($action, AI_ON_ACTIONS, true)) {
    try { ai_json(ai_on_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET)); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
// ── imagens para o browser (api/aiimage_media.php) ──
// Dependências do módulo: MinIO (escrita de pedidos, leitura de índices, URLs assinados), Job Manager e definições
// Objectos de uma ligação S3 da página S3, com URLs temporários (importações, também as lançadas por um pipeline)
function ai_s3list(PDO $pdo, int $uid, bool $isAdmin): Closure {
    return function (int $cid, string $bucket, string $prefix, int $max) use ($pdo, $uid, $isAdmin) {
        try { $st = $pdo->prepare("SELECT * FROM s3_connections WHERE id=?"); $st->execute([$cid]); $c = $st->fetch(); }
        catch (PDOException $e) { return ['error' => 'Sem ligações S3 (página S3)', 'code' => 409]; }
        if (!$c || (!$c['shared'] && (int)$c['owner_id'] !== $uid && !$isAdmin)) return ['error' => 'Ligação S3 não encontrada', 'code' => 404];
        $c['secret'] = bk_decrypt($c['secret_enc']) ?? '';
        $c['root_prefix'] = (string)$c['root_prefix'];
        $b = !empty($c['bucket']) ? $c['bucket'] : $bucket;
        if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $b)) return ['error' => 'Bucket inválido', 'code' => 422];
        $prefix = ltrim($prefix, '/');
        if ($c['root_prefix'] !== '' && !str_starts_with($prefix, $c['root_prefix'])) $prefix = rtrim($c['root_prefix'], '/') . '/' . $prefix;
        $objs = []; $token = null;
        do {
            $r = s3_request($c, 'GET', $b, '', ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => '1000'] + ($token ? ['continuation-token' => $token] : []), ['timeout' => 60]);
            if ($r['status'] !== 200) return ['error' => 'S3: ' . s3_error_msg($r), 'code' => 502];
            $l = s3_parse_list($r['body']);
            foreach ($l['files'] as $f) {
                if (str_ends_with($f['key'], '/')) continue;
                if (count($objs) >= $max) return ['error' => "Mais de $max objectos nesse prefixo: usa um prefixo mais estreito", 'code' => 413];
                $objs[] = ['key' => ai_io_s3_rel($prefix, $f['key']), 'size' => $f['size'], 'etag' => $f['etag'],
                           'url' => s3_presign($c, 'GET', $b, $f['key'], 86400)];
            }
            $token = $l['truncated'] ? $l['next'] : null;
        } while ($token);
        return ['connection' => $c['name'], 'bucket' => $b, 'prefix' => $prefix, 'verify_tls' => (bool)$c['verify_tls'], 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400), 'objects' => $objs];
    };
}
function ai_pl_deps(PDO $pdo, int $uid, bool $isAdmin): array { return ['s3list' => ai_s3list($pdo, $uid, $isAdmin)] + ai_md_deps($pdo, $uid, $isAdmin); }
function ai_md_deps(PDO $pdo, int $uid, bool $isAdmin): array {
    [$scfg, $secret] = ai_st_load($pdo);
    $deps = ['admin' => $isAdmin, 'store' => [], 'job' => function (array $spec) use ($pdo, $uid, $isAdmin) { $GLOBALS['ai_err_throw'] = true; try { return ai_job_create($pdo, $spec, $uid, $isAdmin); } finally { $GLOBALS['ai_err_throw'] = false; } },
             'job_status' => function (string $u) use ($pdo) { $st = $pdo->prepare("SELECT status FROM aiimg_jobs WHERE uuid=?"); $st->execute([$u]); return $st->fetchColumn() ?: null; },
             'job_info' => function (array $uu) use ($pdo): array {   // progresso das tarefas de uma execução do AI Assistant
                 $st = $pdo->prepare("SELECT j.uuid, j.status, j.run_id, j.error, j.progress_json, j.started_at, s.name AS server FROM aiimg_jobs j LEFT JOIN aiimg_servers s ON s.id=j.server_id WHERE j.uuid IN (" . implode(',', array_fill(0, count($uu), '?')) . ")");
                 $st->execute(array_values($uu));
                 $o = [];
                 foreach ($st->fetchAll() as $j) $o[$j['uuid']] = ['status' => $j['status'], 'progress' => $j['progress_json'] ? json_decode($j['progress_json'], true) : null, 'server' => $j['server'], 'started_at' => $j['started_at'], 'run_id' => $j['run_id'], 'error' => $j['error']];
                 return $o;
             },
             'job_cancel' => function (string $u) use ($pdo, $uid) {   // só trabalhos criados pelo próprio utilizador (Agentic Labeling)
                 $j = ai_pj_row($pdo, "SELECT * FROM aiimg_jobs WHERE uuid=? AND created_by=?", [$u, $uid]);
                 if ($j) ai_job_cancel($pdo, $j);
             },
             'setting' => fn(string $k) => ai_setting($pdo, $k), 'set_setting' => fn(string $k, ?string $v) => ai_set_setting($pdo, $k, $v),
             'encrypt' => fn(string $v) => bk_encrypt($v), 'pk_access_key' => $scfg['access_key']];
    if (!$scfg['enabled']) return $deps;
    $cpk = ai_st_client($scfg, $secret);
    // máscaras de anotações (Annotation Studio): confirmar uma referência e ler o ficheiro (no máximo 64 MB, como na entrada)
    $deps['store']['head'] = function (string $b, string $k) use ($cpk) {
        $h = ai_st_head($cpk, $b, $k);
        return is_array($h) && !isset($h['error']) ? $h : ($h === null ? ['sha256' => null, 'size' => -1] : null);
    };
    $deps['store']['get'] = function (string $b, string $k) use ($cpk) {
        if (ai_st_key_problem($b, $k)) return null;
        $r = ai_st_s3($cpk, 'GET', $b, $k, [], ['timeout' => 120]);
        return $r['status'] === 200 && strlen((string)$r['body']) <= 64 * 1048576 ? $r['body'] : null;
    };
    $deps['store']['put'] = function (string $b, string $k, string $body, string $sha, string $ctype = 'application/json') use ($cpk, $scfg, $pdo, $uid) {
        if ($p = ai_st_key_problem($b, $k)) return $p;
        $h = ai_st_head($cpk, $b, $k);
        if (is_array($h) && isset($h['error'])) return $h['error'];
        if ($h !== null) return $h['sha256'] === $sha ? null : 'exists';
        $hd = ai_st_meta_headers($sha, basename($k), $ctype) + ['x-amz-checksum-sha256' => ai_st_b64($sha)] + ($scfg['cond_put'] ? ['if-none-match' => '*'] : []);
        $r = ai_st_s3($cpk, 'PUT', $b, $k, [], ['body' => $body, 'headers' => $hd, 'timeout' => 120]);
        if ($r['status'] === 412) return null;   // outro pedido gravou-o entretanto (o conteúdo é o mesmo: chave por uuid)
        if ($r['status'] !== 200) return s3_error_msg($r);
        (new AiStPdoRepo($pdo))->add(['bucket' => $b, 'key' => $k, 'sha256' => $sha, 'size' => strlen($body), 'name' => basename($k), 'ctype' => $ctype, 'user_id' => $uid]);
        return null;
    };
    // cópia dentro do MinIO (sem transferir): o modelo treinado passa de ai-experiments para ai-models. null = feita ou já lá estava igual
    $deps['store']['copy'] = function (string $sb, string $sk, string $b, string $k, string $sha, int $size) use ($cpk, $pdo, $uid) {
        if ($p = ai_st_key_problem($b, $k) ?? ai_st_key_problem($sb, $sk)) return $p;
        if ($size > AI_ST_COPY_MAX) return 'ficheiro maior do que 5 GB';
        $src = ai_st_head($cpk, $sb, $sk);
        if (!is_array($src) || isset($src['error']) || $src['size'] !== $size || ($src['sha256'] ?? null) !== $sha) return 'a origem não existe ou não corresponde ao SHA-256 indicado';
        $h = ai_st_head($cpk, $b, $k);
        if (is_array($h) && isset($h['error'])) return $h['error'];
        if ($h === null) {
            $r = ai_st_s3($cpk, 'PUT', $b, $k, [], ['timeout' => 600, 'headers' => ['x-amz-copy-source' => '/' . $sb . '/' . s3_uri_encode($sk, false), 'x-amz-metadata-directive' => 'REPLACE'] + ai_st_meta_headers($sha, basename($k), 'application/octet-stream')]);
            if ($r['status'] !== 200 || preg_match('~<Error>~', $r['body'])) return s3_error_msg($r);
            $h = ai_st_head($cpk, $b, $k);
        }
        if (!is_array($h) || isset($h['error']) || $h['size'] !== $size || ($h['sha256'] ?? null) !== $sha) return 'já existe outro ficheiro com esta chave (nada se substitui)';
        (new AiStPdoRepo($pdo))->add(['bucket' => $b, 'key' => $k, 'sha256' => $sha, 'size' => $size, 'name' => basename($k), 'ctype' => 'application/octet-stream', 'user_id' => $uid]);
        return null;
    };
    // índice JSONL de uma tarefa, linha a linha (em stream: nunca o ficheiro inteiro em memória)
    $deps['lines'] = function (string $b, string $k, callable $fn) use ($cpk) {
        $buf = '';
        $tot = 0;
        $eat = function (bool $all) use (&$buf, $fn) {
            while (($p = strpos($buf, "\n")) !== false || ($all && $buf !== '')) {
                if ($p === false) $p = strlen($buf);
                $line = substr($buf, 0, $p);
                $buf = (string)substr($buf, $p + 1);
                if (trim($line) !== '' && is_array($d = json_decode($line, true))) $fn($d);
            }
        };
        $r = ai_st_s3($cpk, 'GET', $b, $k, [], ['timeout' => 300, 'sink' => function ($chunk) use (&$buf, &$tot, $eat) {
            $tot += strlen($chunk);
            if ($tot > 512 << 20) return false;
            $buf .= $chunk;
            $eat(false);
            return true;
        }]);
        if ($r['status'] === 404) return false;
        if ($r['status'] !== 200) return s3_error_msg($r);
        $eat(true);
        return true;
    };
    $deps['browser_presign'] = function (string $b, string $k, int $ttl) use ($pdo, $scfg) {
        $bc = ai_md_browser_client($scfg, ai_md_config(json_decode((string)ai_setting($pdo, 'media_config', '{}'), true)), (string)(bk_decrypt(ai_setting($pdo, 'media_ro_secret')) ?? ''));
        return $bc ? ai_st_presign($bc, 'GET', $b, $k, $ttl) : null;
    };
    return $deps;
}
// Envia um objecto ao browser segundo o plano de ai_md_plan: stream em blocos (Range), X-Accel-Redirect ou URL assinado
function ai_md_deliver(PDO $pdo, array $plan, array $scfg, string $secret, array $mcfg): void {
    $mode = $plan['mode'] ?? 'stream';
    if (!empty($plan['slice'])) $mode = 'stream';
    if ($mode === 'presign') {
        $bc = ai_md_browser_client($scfg, $mcfg, (string)(bk_decrypt(ai_setting($pdo, 'media_ro_secret')) ?? ''));
        if ($bc) {
            foreach ($plan['headers'] as $k => $v) if (!in_array($k, ['Content-Type', 'Accept-Ranges', 'Content-Disposition'], true)) header("$k: $v");
            header('Cache-Control: private, max-age=' . intdiv($mcfg['presign_ttl'], 2));   // o URL expira: o redireccionamento não é imutável
            header('Location: ' . ai_st_presign($bc, 'GET', $plan['bucket'], $plan['key'], $mcfg['presign_ttl']), true, 302);
            exit;
        }
        $mode = 'stream';   // sem chave só de leitura configurada: pelo PK
    }
    $cpk = ai_st_client($scfg, $secret);
    if ($mode === 'accel') {   // o nginx vai buscar ao MinIO (location interna); o browser só vê o PK
        $u = parse_url(ai_st_presign($cpk, 'GET', $plan['bucket'], $plan['key'], 300));
        foreach ($plan['headers'] as $k => $v) header("$k: $v");
        header('X-Accel-Redirect: ' . $mcfg['accel_prefix'] . ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : ''));
        header('X-Accel-Buffering: no');
        exit;
    }
    @set_time_limit(0);
    while (ob_get_level()) ob_end_clean();
    $sent = false;
    $emit = function (int $st, array $up) use (&$sent, $plan) {
        $sent = true;
        $code = !empty($plan['slice']) ? 200 : ($st === 206 ? 206 : 200);
        http_response_code($code);
        foreach ($plan['headers'] as $k => $v) header("$k: $v");
        if (!empty($plan['slice'])) header('Content-Length: ' . $plan['size']);
        else {
            if (isset($up['content-length'])) header('Content-Length: ' . (int)$up['content-length']);
            if ($code === 206 && isset($up['content-range'])) header('Content-Range: ' . $up['content-range']);
        }
    };
    $r = ai_st_s3($cpk, 'GET', $plan['bucket'], $plan['key'], [], ['timeout' => 900, 'headers' => $plan['range'] ? ['range' => $plan['range']] : [],
        'sink' => function ($chunk, $st, $up) use (&$sent, $emit) {
            if (!$sent) $emit($st, $up);
            echo $chunk;
            flush();
            return connection_aborted() ? false : true;   // o browser desistiu (ex.: saiu da página): pára a transferência
        }]);
    if ($sent) exit;
    if ($r['status'] === 200 || $r['status'] === 206) { $emit($r['status'], $r['headers']); exit; }   // objecto vazio
    if ($r['status'] === 416) { http_response_code(416); header('Content-Range: bytes */' . (int)($plan['size'] ?? 0)); exit; }
    ai_err($r['status'] === 404 ? 404 : 502, $r['status'] === 404 ? 'O objecto não existe no MinIO' : s3_error_msg($r));
}
if (in_array($action, AI_CX_ACTIONS, true)) {
    try { ai_json(ai_cx_api($pdo, $action, $method, $uid, $isAdmin, $method === 'POST' ? ai_body() : [], $_GET)); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if ($action === 'md_get') {   // GET ?s=<sha256>&v=orig|thumb|preview|webp|tiles|meta|msi|mask[&r=<receita>][&z&x&y][&o=1] · ?probe=stream|accel (admin)
    [$scfg, $secret] = ai_st_load($pdo);
    $mcfg = ai_md_config(json_decode((string)ai_setting($pdo, 'media_config', '{}'), true));
    if (isset($_GET['probe'])) {
        ai_need_admin($isAdmin);
        $plan = ['code' => 200, 'headers' => ['Content-Type' => 'image/png', 'Cache-Control' => 'no-store'], 'bucket' => 'ai-derived', 'key' => AI_MD_PROBE_KEY, 'range' => null,
                 'mode' => $_GET['probe'] === 'accel' ? 'accel' : 'stream', 'size' => null];
    } else {
        try { $plan = ai_md_plan($pdo, $_GET, $_SERVER, $uid, $isAdmin, $mcfg); }
        catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
    }
    if (isset($plan['error'])) { foreach ($plan['headers'] as $k => $v) header("$k: $v"); ai_err($plan['code'], $plan['error']); }
    if ($plan['code'] === 304) { http_response_code(304); foreach ($plan['headers'] as $k => $v) header("$k: $v"); exit; }
    if (!$scfg['enabled']) ai_err(409, 'Armazenamento não configurado.');
    ai_md_deliver($pdo, $plan, $scfg, $secret, $mcfg);
    exit;
}
if (in_array($action, AI_EMB_ACTIONS, true)) {
    try {
        $r = ai_emb_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin));
        if (isset($r['_raw'])) { header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: private, no-store'); echo $r['_raw']; exit; }   // projecção: transmitida tal como está
        ai_json($r);
    }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if (in_array($action, AI_SAM_ACTIONS, true)) {
    try { ai_json(ai_sam_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if (in_array($action, AI_AG_ACTIONS, true)) {
    try { ai_json(ai_ag_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin), fn(int $u) => ai_md_deps($pdo, $u, ai_st_is_admin($pdo, $u)))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if (in_array($action, AI_TR_ACTIONS, true)) {
    try { ai_json(ai_tr_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin), fn(int $u) => ai_md_deps($pdo, $u, ai_st_is_admin($pdo, $u)), fn(int $u) => ai_st_is_admin($pdo, $u))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if (in_array($action, AI_TS_ACTIONS, true)) {
    try { ai_json(ai_ts_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin), fn(int $u) => ai_md_deps($pdo, $u, ai_st_is_admin($pdo, $u)), fn(int $u) => ai_st_is_admin($pdo, $u))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if (in_array($action, AI_PL_ACTIONS, true)) {
    try { ai_json(ai_pl_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, fn(int $u) => ai_pl_deps($pdo, $u, $u === $uid ? $isAdmin : ai_st_is_admin($pdo, $u)), fn(int $u) => $u === $uid ? $isAdmin : ai_st_is_admin($pdo, $u))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if ($action === 'ts_download') {   // GET ?uuid&variant → .zip com o modelo exportado, o exemplo e as instruções
    try { $f = ai_ts_file($pdo, $_GET, $uid, $isAdmin); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
    [$scfg, $secret] = ai_st_load($pdo);
    if (!$scfg['enabled']) ai_err(409, 'Armazenamento não configurado.');
    ai_md_deliver($pdo, ['code' => 200, 'mode' => 'stream', 'bucket' => $f['bucket'], 'key' => $f['key'], 'size' => $f['size'], 'range' => null, 'headers' => ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        'Content-Disposition' => 'attachment; filename="' . $f['filename'] . '"']], $scfg, $secret, ai_md_config(json_decode((string)ai_setting($pdo, 'media_config', '{}'), true)));
    exit;
}
if (in_array($action, AI_XP_ACTIONS, true)) {
    try { ai_json(ai_xp_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin), fn(int $u) => ai_md_deps($pdo, $u, ai_st_is_admin($pdo, $u)))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if (in_array($action, AI_AL_ACTIONS, true)) {
    try { ai_json(ai_al_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin), fn(int $u) => ai_md_deps($pdo, $u, ai_st_is_admin($pdo, $u)), fn(int $u) => ai_st_is_admin($pdo, $u))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if (in_array($action, AI_GD_ACTIONS, true)) {
    try { ai_json(ai_gd_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if ($action === 'gi_image') {   // GET ?uuid&sha&v=thumb|full|before → JPEG gerado (ou a miniatura do original)
    try { $f = ai_gi_file($pdo, $_GET, $uid, $isAdmin); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
    [$scfg, $secret] = ai_st_load($pdo);
    if (!$scfg['enabled']) ai_err(409, 'Armazenamento não configurado.');
    ai_md_deliver($pdo, ['code' => 200, 'mode' => 'stream', 'bucket' => $f['bucket'], 'key' => $f['key'], 'size' => $f['size'], 'range' => null,
        'headers' => ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff']], $scfg, $secret, ai_md_config(json_decode((string)ai_setting($pdo, 'media_config', '{}'), true)));
    exit;
}
if (in_array($action, AI_GI_ACTIONS, true)) {
    try { ai_json(ai_gi_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if (in_array($action, AI_DT_ACTIONS, true)) {
    try { ai_json(ai_dt_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if (in_array($action, AI_SU_ACTIONS, true)) {
    try { ai_json(ai_su_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], ai_su_deps($pdo, $uid, $isAdmin))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if (in_array($action, AI_MR_ACTIONS, true)) {
    try { ai_json(ai_mr_api($pdo, $action, $method, $uid, $isAdmin, $method === 'POST' ? ai_body() : [], $_GET, ai_names($pdo))); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
}
if (in_array($action, AI_MD_ACTIONS, true) || in_array($action, AI_EX_ACTIONS, true) || in_array($action, AI_AS_ACTIONS, true) || in_array($action, AI_WF_ACTIONS, true)) {
    try {
        $res = in_array($action, AI_WF_ACTIONS, true)
             ? ai_wf_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin))
             : (in_array($action, AI_AS_ACTIONS, true)
             ? ai_as_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin))
             : (in_array($action, AI_EX_ACTIONS, true)
             ? ai_ex_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin))
             : ai_md_api($pdo, $action, $method, $uid, $isAdmin, $method === 'POST' ? ai_body() : [], $_GET, ai_md_deps($pdo, $uid, $isAdmin))));
    } catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
    if ($method === 'GET') {   // listagens: ETag do conteúdo; o browser revalida (304 sem corpo)
        $body = json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $etag = '"' . substr(hash('sha256', $body), 0, 32) . '"';
        header('Cache-Control: private, no-cache');
        header('ETag: ' . $etag);
        if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
        header('Content-Type: application/json; charset=utf-8');
        echo $body;
        exit;
    }
    ai_json($res);
}
if ($action === 'io_download') {   // GET ?id — arquivo de uma exportação (até 256 MB pelo PK; maiores pelos agentes)
    try { [$b, $k, $fname] = ai_io_download_target($pdo, (int)($_GET['id'] ?? 0), $uid, $isAdmin); }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
    [$scfg, $secret] = ai_st_load($pdo);
    if (!$scfg['enabled']) ai_err(409, 'Armazenamento não configurado.');
    $c = ai_st_client($scfg, $secret);
    $h = ai_st_head($c, $b, $k);
    if (!$h) ai_err(404, 'Não existe');
    if (isset($h['error'])) ai_err(502, $h['error']);
    if ($h['size'] > 256 << 20) ai_err(413, 'Ficheiro grande (> 256 MB): transfere-o num servidor com o agente — pk_aiimage_worker.py store get ' . "$b/$k <destino>");
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . $h['size']);
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($fname));
    header("Content-Security-Policy: sandbox");
    ai_st_s3($c, 'GET', $b, $k, [], ['timeout' => 600, 'sink' => function ($chunk) { echo $chunk; flush(); return true; }]);
    exit;
}
if (in_array($action, AI_IO_ACTIONS, true)) {
    $deps = ['store' => [], 'job' => fn(array $spec) => ai_job_create($pdo, $spec, $uid, $isAdmin)];
    [$scfg, $secret] = ai_st_load($pdo);
    if ($scfg['enabled']) {
        $cpk = ai_st_client($scfg, $secret);
        $deps['store']['get'] = function (string $b, string $k) use ($cpk) {
            $r = ai_st_s3($cpk, 'GET', $b, $k, [], ['timeout' => 120]);
            return $r['status'] === 200 ? $r['body'] : null;
        };
        $deps['store']['head'] = function (string $b, string $k) use ($cpk) {
            $h = ai_st_head($cpk, $b, $k);
            return is_array($h) && !isset($h['error']) ? $h : ($h === null ? ['sha256' => null, 'size' => -1] : null);
        };
        $deps['store']['put'] = function (string $b, string $k, string $body, string $sha, string $ctype = 'application/json') use ($cpk, $scfg, $pdo, $uid) {
            if ($p = ai_st_key_problem($b, $k)) return $p;
            $h = ai_st_head($cpk, $b, $k);
            if (is_array($h) && isset($h['error'])) return $h['error'];
            if ($h !== null) return $h['sha256'] === $sha ? null : 'exists';
            $hd = ai_st_meta_headers($sha, basename($k), $ctype) + ['x-amz-checksum-sha256' => ai_st_b64($sha)] + ($scfg['cond_put'] ? ['if-none-match' => '*'] : []);
            $r = ai_st_s3($cpk, 'PUT', $b, $k, [], ['body' => $body, 'headers' => $hd, 'timeout' => 120]);
            if ($r['status'] === 412) return 'exists';
            if ($r['status'] !== 200) return s3_error_msg($r);
            (new AiStPdoRepo($pdo))->add(['bucket' => $b, 'key' => $k, 'sha256' => $sha, 'size' => strlen($body), 'name' => basename($k), 'ctype' => $ctype, 'user_id' => $uid]);
            return null;
        };
    }
    $deps['s3list'] = ai_s3list($pdo, $uid, $isAdmin);
    if ($scfg['enabled']) {   // envio de arquivos do browser: multipart no MinIO feito pelo PK (o browser só fala com o PK)
        $deps['upload'] = [
            'key' => ai_st_ticket_key($secret),
            'part_max' => max(0, min(ai_ini_bytes('post_max_size') ?: PHP_INT_MAX, 64 << 20) - (64 << 10)),
            'start' => function (string $b, string $k, string $name) use ($cpk) {
                $r = ai_st_s3($cpk, 'POST', $b, $k, ['uploads' => ''], ['headers' => ['x-amz-meta-name' => rawurlencode(mb_substr($name, 0, 200)), 'x-amz-checksum-algorithm' => 'SHA256'], 'timeout' => 30]);
                $x = $r['status'] === 200 ? s3_xml($r['body']) : null;
                $u = $x ? (string)$x->UploadId : '';
                return $u !== '' ? $u : ['error' => s3_error_msg($r)];
            },
            'part' => function (string $b, string $k, string $u, int $n, string $body, string $b64) use ($cpk) {
                $r = ai_st_s3($cpk, 'PUT', $b, $k, ['partNumber' => (string)$n, 'uploadId' => $u], ['body' => $body, 'headers' => ['x-amz-checksum-sha256' => $b64], 'timeout' => 90]);
                if ($r['status'] !== 200) return ['error' => s3_error_msg($r)];
                $et = trim((string)($r['headers']['etag'] ?? ''), '"');
                return $et !== '' ? $et : ['error' => 'o MinIO não devolveu o ETag'];
            },
            'done' => function (string $b, string $k, string $u, array $parts) use ($cpk) {
                $r = ai_st_s3($cpk, 'POST', $b, $k, ['uploadId' => $u], ['body' => ai_st_complete_xml($parts), 'headers' => ['content-type' => 'application/xml'], 'timeout' => 600]);
                return $r['status'] === 200 && !preg_match('~<Error>~', $r['body']) ? null : s3_error_msg($r);
            },
        ];
    }
    $ioIn = $method !== 'POST' ? [] : ($action === 'io_upload_part' ? ['_raw' => file_get_contents('php://input')] : ai_body());
    try { $r = ai_io_api($pdo, $action, $method, $uid, $isAdmin, ai_names($pdo), $ioIn, $_GET, $deps); }
    catch (AiIoConflict $e) { http_response_code(409); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['error' => $e->getMessage(), 'conflicts' => $e->conflicts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
    catch (AiAnInvalid $e) { http_response_code(422); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['error' => $e->getMessage(), 'errors' => $e->errors], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
    catch (AiPjError $e) { ai_err($e->getCode(), $e->getMessage()); }
    ai_json($r);
}

switch ($action) {
    case 'list': {
        $names = ai_names($pdo);
        $rows = $pdo->query("SELECT * FROM aiimg_servers ORDER BY owner_id=$uid DESC, name")->fetchAll();
        $rels = array_map(function ($r) use ($names) {
            return ['id' => (int)$r['id'], 'version' => $r['version'], 'status' => $r['status'], 'urgent' => (bool)$r['urgent'],
                    'notes' => (string)$r['notes'], 'sha' => $r['manifest_sha'], 'canary_server_id' => $r['canary_server_id'] ? (int)$r['canary_server_id'] : null,
                    'test_ok' => $r['test_ok'] === null ? null : (bool)$r['test_ok'], 'test_result' => $r['test_result'],
                    'checks' => $r['checks_json'] ? json_decode($r['checks_json'], true) : null,
                    'created_at' => $r['created_at'], 'created_by' => $names[(int)$r['created_by']] ?? '',
                    'approved_at' => $r['approved_at'], 'approved_by' => $r['approved_by'] ? ($names[(int)$r['approved_by']] ?? '') : null];
        }, ai_releases($pdo));
        $disk = ai_disk_version();
        $last = ai_last_events($pdo);
        ai_jobs_expire($pdo);
        ai_mon_sweep($pdo, time());   // offline / interrompidas / instalações falhadas (no máximo 1×/min)
        $owners = array_map('intval', array_column($rows, 'owner_id', 'id'));
        $jobs = array_map(fn($j) => ai_job_public($j, $names, $uid, $isAdmin, $owners),
                          $pdo->query("SELECT " . AI_JOB_COLS . " FROM aiimg_jobs WHERE status IN ('queued','assigned','running','interrupted') OR id > (SELECT COALESCE(MAX(id), 0) - 300 FROM aiimg_jobs) ORDER BY id DESC LIMIT 500")->fetchAll());
        ai_json(['servers' => array_map(fn($s) => ai_public($pdo, $s, $uid, $names, $isAdmin, $last[(int)$s['id']] ?? []), $rows),
                 'releases' => $rels, 'disk_version' => $disk,
                 'disk_is_new' => !array_filter($rels, fn($r) => version_compare($r['version'], $disk, '>=')),
                 'paused' => ai_setting($pdo, 'updates_paused') === '1',
                 'pubkey' => function_exists('sodium_crypto_sign_detached') ? substr(hash('sha256', ai_pubkey()), 0, 16) : null,
                 'packages' => ai_packages_public($pdo, $names), 'disk_packages' => ai_disk_packages($pdo),
                 'recipes' => ai_recipes_public($pdo, $names), 'disk_recipes' => ai_disk_recipes($pdo), 'install_state' => (object)ai_install_state($pdo),
                 'installs' => array_map(fn($i) => ai_install_public($i, $names), $pdo->query("SELECT " . AI_INSTALL_COLS . " FROM aiimg_installs ORDER BY id DESC LIMIT 150")->fetchAll()),
                 'jobs' => $jobs, 'job_lease' => AI_JOB_LEASE, 'sched' => ai_sched_config(ai_setting($pdo, 'sched_config')),
                 'mon_config' => ai_mon_config(ai_setting($pdo, 'mon_config')),
                 'alerts' => array_map(fn($a) => ai_alert_public($a, $names), $pdo->query("SELECT a.*, s.name AS server FROM aiimg_alerts a LEFT JOIN aiimg_servers s ON s.id=a.server_id
                              WHERE a.open_key IS NOT NULL ORDER BY a.severity='warning', a.first_at DESC LIMIT 100")->fetchAll()),
                 'service_actions' => array_map(fn($x) => ['id' => (int)$x['id'], 'server_id' => (int)$x['server_id'], 'service' => $x['service'], 'status' => $x['status'],
                              'requested_by' => $names[(int)$x['requested_by']] ?? '', 'requested_at' => $x['requested_at'], 'ended_at' => $x['ended_at'], 'detail' => $x['detail']],
                              $pdo->query("SELECT * FROM aiimg_service_actions WHERE requested_at > NOW() - INTERVAL 1 DAY OR status IN ('queued','sent') ORDER BY id DESC LIMIT 50")->fetchAll()),
                 'pk_cpu' => ai_pk_stats(), 'is_admin' => $isAdmin]);
    }
    case 'pk_cpu':
        ai_json(['pk_cpu' => ai_pk_stats()]);
    case 'history': {
        $s = ai_server($pdo, (int)($_GET['id'] ?? 0), $uid, $isAdmin, false);
        $st = $pdo->prepare("SELECT at, type, version, from_version, detail FROM aiimg_history WHERE server_id=? ORDER BY id DESC LIMIT 60");
        $st->execute([$s['id']]);
        ai_json(['history' => $st->fetchAll()]);
    }

    // ── releases (admins) ──
    case 'release_create': {
        $POST(); ai_need_admin($isAdmin);
        $files = ai_agent_files();
        $src = $files[AI_ENTRY];
        $ver = ai_file_const($src, 'VERSION');
        if (!preg_match('/^\d+(\.\d+){1,3}$/', $ver)) ai_err(400, "VERSION inválida em " . AI_ENTRY . " ($ver)");
        foreach (ai_releases($pdo) as $r)
            if (version_compare($ver, $r['version'], '<=')) ai_err(409, "A versão do ficheiro (v$ver) não é maior que a release v{$r['version']}. Sobe VERSION em assets/aiimage/" . AI_ENTRY . '.');
        $checks = ai_release_checks($files, AI_ASSETS);
        if ($bad = ai_checks_failed($checks)) ai_json(['error' => "A release v$ver não foi criada: falhou nas verificações.\n- " . implode("\n- ", $bad), 'checks' => $checks], 422);
        if (ai_agent_files() !== $files) ai_err(409, 'Os ficheiros mudaram durante as verificações. Espera que a edição termine e tenta de novo.');
        $manifest = ai_build_manifest($files);
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO aiimg_releases (version, manifest, manifest_sha, signature, notes, created_by, checks_json) VALUES (?,?,?,?,?,?,?)")
            ->execute([$ver, $manifest, hash('sha256', $manifest), ai_sign($manifest), ai_str($in['notes'] ?? '', 5000), $uid, json_encode($checks, JSON_UNESCAPED_UNICODE)]);
        $rid = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare("INSERT INTO aiimg_release_files (release_id, name, sha256, content) VALUES (?,?,?,?)");
        foreach ($files as $n => $c) {
            $ins->bindValue(1, $rid, PDO::PARAM_INT); $ins->bindValue(2, $n); $ins->bindValue(3, hash('sha256', $c)); $ins->bindValue(4, $c, PDO::PARAM_LOB);
            $ins->execute();
        }
        $pdo->commit();
        ai_json(['ok' => true, 'id' => $rid, 'version' => $ver, 'checks' => $checks]);
    }
    case 'release_test': {   // experimentar num servidor antes de aprovar
        $POST(); ai_need_admin($isAdmin);
        $r = ai_release($pdo, (int)($in['id'] ?? 0));
        $s = ai_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        if (!in_array($r['status'], ['draft', 'testing'], true)) ai_err(409, 'Só releases em rascunho ou em teste');
        if (!$s['token_hash']) ai_err(409, 'O servidor não está emparelhado');
        if ($p = ai_release_problem($pdo, $r)) ai_err(409, "A release v{$r['version']} não pode ser distribuída: $p");
        $m = json_decode((string)$r['manifest'], true);
        if ($p = ai_compat_problem(is_array($m['requires'] ?? null) ? $m['requires'] : [], $s['metrics_json'] ? json_decode($s['metrics_json'], true) : null, null))
            ai_err(409, "Servidor incompatível com a v{$r['version']}: $p");
        $pdo->prepare("UPDATE aiimg_releases SET status='draft' WHERE status='testing' AND id<>? AND canary_server_id=?")->execute([$r['id'], $s['id']]);
        $pdo->prepare("UPDATE aiimg_releases SET status='testing', canary_server_id=?, test_ok=NULL, test_result=? WHERE id=?")
            ->execute([$s['id'], 'a aguardar o agente (' . date('Y-m-d H:i') . ')', $r['id']]);
        if ($s['failed_version'] === $r['version']) $pdo->prepare("UPDATE aiimg_servers SET failed_version=NULL, clear_failed=? WHERE id=?")->execute([$r['version'], $s['id']]);
        ai_history($pdo, (int)$s['id'], 'test', $r['version'], null, 'release em teste neste servidor');
        ai_json(['ok' => true]);
    }
    case 'release_approve': {
        $POST(); ai_need_admin($isAdmin);
        $r = ai_release($pdo, (int)($in['id'] ?? 0));
        if (!in_array($r['status'], ['draft', 'testing'], true)) ai_err(409, 'Esta release não pode ser aprovada');
        if ($p = ai_release_problem($pdo, $r)) ai_err(409, "A release v{$r['version']} não pode ser aprovada: $p");
        if ((int)$r['test_ok'] !== 1 && empty($in['force'])) ai_err(409, 'A release ainda não passou o teste num servidor. Testa primeiro ou aprova sem teste.');
        $pdo->prepare("UPDATE aiimg_releases SET status='approved', urgent=?, approved_by=?, approved_at=NOW() WHERE id=?")
            ->execute([!empty($in['urgent']) ? 1 : 0, $uid, $r['id']]);
        ai_json(['ok' => true]);
    }
    case 'release_retire': {
        $POST(); ai_need_admin($isAdmin);
        $r = ai_release($pdo, (int)($in['id'] ?? 0));
        $pdo->prepare("UPDATE aiimg_releases SET status='retired' WHERE id=?")->execute([$r['id']]);
        ai_json(['ok' => true]);
    }
    case 'release_reactivate': {   // retirada → rascunho (o conteúdo assinado não muda; volta a precisar de teste/aprovação)
        $POST(); ai_need_admin($isAdmin);
        $r = ai_release($pdo, (int)($in['id'] ?? 0));
        if ($r['status'] !== 'retired') ai_err(409, 'Só releases retiradas podem ser reactivadas');
        if ($p = ai_release_problem($pdo, $r)) ai_err(409, "A release v{$r['version']} não pode ser reactivada: $p");
        $pdo->prepare("UPDATE aiimg_releases SET status='draft', test_ok=NULL, test_result=NULL, canary_server_id=NULL, urgent=0, approved_by=NULL, approved_at=NULL WHERE id=? AND status='retired'")
            ->execute([$r['id']]);
        ai_json(['ok' => true]);
    }
    // ── pacotes (admins) ──
    case 'package_create':
        $POST(); ai_need_admin($isAdmin);
        ai_json(ai_package_create($pdo, (string)($in['name'] ?? ''), (string)($in['notes'] ?? ''), $uid));
    case 'package_approve':
    case 'package_reactivate':
    case 'package_retire': {
        $POST(); ai_need_admin($isAdmin);
        $st = $pdo->prepare("SELECT * FROM aiimg_packages WHERE id=?");
        $st->execute([(int)($in['id'] ?? 0)]);
        $p = $st->fetch();
        if (!$p) ai_err(404, 'Pacote não encontrado');
        if ($action === 'package_approve') {
            ai_package_approve($pdo, $p, $uid);
        } elseif ($action === 'package_reactivate') {   // retirado → rascunho (volta a precisar de aprovação)
            if ($p['status'] !== 'retired') ai_err(409, 'Só pacotes retirados podem ser reactivados');
            $pdo->prepare("UPDATE aiimg_packages SET status='draft', approved_by=NULL, approved_at=NULL WHERE id=? AND status='retired'")->execute([$p['id']]);
        } else {
            $pdo->prepare("UPDATE aiimg_packages SET status='retired' WHERE id=?")->execute([$p['id']]);
        }
        ai_json(['ok' => true]);
    }
    case 'set_paused': {
        $POST(); ai_need_admin($isAdmin);
        ai_set_setting($pdo, 'updates_paused', !empty($in['paused']) ? '1' : '0');
        ai_json(['ok' => true]);
    }

    // ── Installation Manager ──
    case 'recipe_publish':   // receita do disco → versão assinada e imutável
        $POST(); ai_need_admin($isAdmin);
        ai_json(ai_recipe_publish($pdo, (string)($in['rid'] ?? ''), $uid));
    case 'recipe_retire': {
        $POST(); ai_need_admin($isAdmin);
        $pdo->prepare("UPDATE aiimg_recipes SET status='retired' WHERE id=?")->execute([(int)($in['id'] ?? 0)]);
        ai_json(['ok' => true]);
    }
    case 'install_create': {   // dry-run e verificação: logo em fila; instalação e recuperação: aguardam aprovação de um admin
        $POST();
        $s = ai_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $mode = (string)($in['mode'] ?? '');
        if (!in_array($mode, AI_RECIPE_MODES, true)) ai_err(400, 'Modo inválido');
        if (!$s['token_hash']) ai_err(409, 'Servidor não emparelhado');
        $rt = $s['runtime_json'] ? json_decode($s['runtime_json'], true) : [];
        if (!in_array('recipes', (array)($rt['features'] ?? []), true)) ai_err(409, 'O agente deste servidor não suporta o Installation Manager (precisa da versão 2.3 ou superior).');
        $rec = ai_recipe_latest($pdo, (string)($in['rid'] ?? ''));
        if (!$rec) ai_err(404, 'Receita não publicada');
        $r = (json_decode($rec['manifest'], true) ?: [])['recipe'] ?? [];
        [$params, $perr] = ai_recipe_params($r, $in['params'] ?? []);
        if ($perr) ai_err(400, $perr);
        $isShell = ai_shell_recipe($r);
        if ($isShell && version_compare((string)$s['agent_version'], (string)($r['requires']['agent'] ?? '0'), '<'))
            ai_err(409, 'O agente deste servidor (' . ($s['agent_version'] ?: '?') . ") tem de ser actualizado para {$r['requires']['agent']} ou superior em Agent Updates.");
        $pj = json_encode((object)$params, JSON_UNESCAPED_UNICODE);
        $st = $pdo->prepare("SELECT id FROM aiimg_installs WHERE server_id=? AND rid=? AND status IN ('awaiting','queued','sent','running')");
        $st->execute([$s['id'], $rec['rid']]);
        if ($st->fetchColumn()) ai_err(409, 'Já há uma operação desta receita pendente ou em curso neste servidor.');
        $dry = null; $of = null;
        if ($mode === 'apply' && !$isShell) {   // (a shell é um passo só, que se verifica a si próprio e não mexe no sistema) exige um dry-run bem sucedido da mesma versão e parâmetros, nas últimas 24 h
            $st = $pdo->prepare("SELECT id FROM aiimg_installs WHERE server_id=? AND recipe_id=? AND mode='dry_run' AND status='done' AND params_json=?
                                 AND ended_at > NOW() - INTERVAL 24 HOUR ORDER BY id DESC LIMIT 1");
            $st->execute([$s['id'], $rec['id'], $pj]);
            if (!($dry = $st->fetchColumn())) ai_err(409, 'Faz primeiro um dry-run bem sucedido (mesma versão da receita e mesmos parâmetros, nas últimas 24 h).');
        }
        if ($mode === 'recover') {
            $o = ai_install_row($pdo, (int)($in['recover_of'] ?? 0));
            if ((int)$o['server_id'] !== (int)$s['id'] || $o['rid'] !== $rec['rid'] || $o['mode'] !== 'apply' || !in_array($o['status'], ['done', 'failed'], true))
                ai_err(409, 'Só se recupera uma instalação terminada desta receita neste servidor.');
            if (!(json_decode($o['result_json'] ?? 'null', true)['changed'] ?? true) && $o['status'] === 'done') ai_err(409, 'Essa instalação não alterou nada: não há o que desfazer.');
            $of = (int)$o['id'];
            $rec = ai_recipe_latest($pdo, $o['rid']);
        }
        $status = in_array($mode, ['dry_run', 'verify'], true) ? 'queued' : 'awaiting';
        $pdo->prepare("INSERT INTO aiimg_installs (server_id, recipe_id, rid, version, mode, params_json, status, requested_by, dry_run_id, recover_of) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([$s['id'], $rec['id'], $rec['rid'], $rec['version'], $mode, $pj, $status, $uid, $dry ?: null, $of]);
        $iid = (int)$pdo->lastInsertId();
        if ($status === 'awaiting') ai_history($pdo, (int)$s['id'], 'instreq', $rec['version'], null, ai_str("{$rec['rid']} ($mode) pedido por " . (ai_names($pdo)[$uid] ?? "user$uid"), 255));
        ai_json(['ok' => true, 'id' => $iid, 'status' => $status]);
    }
    case 'install_approve':
    case 'install_reject': {   // confirmação administrativa
        $POST(); ai_need_admin($isAdmin);
        $i = ai_install_row($pdo, (int)($in['id'] ?? 0));
        if ($i['status'] !== 'awaiting') ai_err(409, 'Esta operação já não aguarda aprovação');
        if ($action === 'install_reject') {
            $pdo->prepare("UPDATE aiimg_installs SET status='rejected', approved_by=?, approved_at=NOW(), ended_at=NOW(), error=? WHERE id=?")
                ->execute([$uid, ai_str($in['reason'] ?? 'rejeitada', 500), $i['id']]);
            ai_json(['ok' => true]);
        }
        $rec = ai_recipe_latest($pdo, $i['rid']);
        if (!$rec || (int)$rec['id'] !== (int)$i['recipe_id']) ai_err(409, 'A receita foi actualizada ou retirada desde o pedido: faz um dry-run novo.');
        if ($i['mode'] === 'apply' && !ai_shell_recipe((json_decode($rec['manifest'], true) ?: [])['recipe'] ?? [])) {
            $st = $pdo->prepare("SELECT 1 FROM aiimg_installs WHERE id=? AND status='done' AND ended_at > NOW() - INTERVAL 24 HOUR");
            $st->execute([$i['dry_run_id']]);
            if (!$st->fetchColumn()) ai_err(409, 'O dry-run deste pedido tem mais de 24 h: faz um novo.');
        }
        if (empty($in['confirm'])) ai_err(400, 'Falta a confirmação');
        $pdo->prepare("UPDATE aiimg_installs SET status='queued', approved_by=?, approved_at=NOW() WHERE id=?")->execute([$uid, $i['id']]);
        ai_history($pdo, (int)$i['server_id'], 'instok', $i['version'], null, ai_str("{$i['rid']} ({$i['mode']}) aprovado por " . (ai_names($pdo)[$uid] ?? "user$uid"), 255));
        ai_json(['ok' => true]);
    }
    case 'install_cancel': {   // só antes de o agente a receber
        $POST();
        $i = ai_install_row($pdo, (int)($in['id'] ?? 0));
        ai_server($pdo, (int)$i['server_id'], $uid, $isAdmin);
        $n = $pdo->prepare("UPDATE aiimg_installs SET status='cancelled', ended_at=NOW() WHERE id=? AND status IN ('awaiting','queued')");
        $n->execute([$i['id']]);
        if (!$n->rowCount()) ai_err(409, 'Já foi enviada ao servidor: não pode ser cancelada');
        ai_json(['ok' => true]);
    }
    case 'install_get': {
        $i = ai_install_row($pdo, (int)($_GET['id'] ?? 0));
        ai_server($pdo, (int)$i['server_id'], $uid, $isAdmin, false);
        ai_json(['install' => ai_install_public($i, ai_names($pdo)) + ['log' => $i['log_total'] === null ? (string)$i['log'] : null, 'log_inc' => $i['log_total'] !== null, 'result' => $i['result_json'] ? json_decode($i['result_json'], true) : null]]);
    }

    // ── servidores ──
    // ── Job Manager distribuído ──
    // ── Supervisão ──
    // ── Storage (MinIO partilhado). A secret nunca sai do PK: o browser só vê se está definida. ──
    case 'store_info': {
        [$scfg] = ai_st_load($pdo);
        $rules = ai_st_rules($pdo);
        $agents = [];
        foreach ($pdo->query("SELECT id, name, runtime_json, UNIX_TIMESTAMP(last_seen) AS seen FROM aiimg_servers WHERE token_hash IS NOT NULL ORDER BY name") as $r) {
            $rt = $r['runtime_json'] ? (json_decode($r['runtime_json'], true) ?: []) : [];
            $agents[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'online' => $r['seen'] && time() - (int)$r['seen'] < AI_ONLINE_SECS,
                         'supported' => in_array('objstore', (array)($rt['features'] ?? []), true), 'objstore' => $rt['objstore'] ?? null];
        }
        $cfgOut = $scfg;
        if (!$isAdmin) $cfgOut = array_intersect_key($scfg, array_flip(['enabled', 'part_mb', 'cache_gb']));   // endpoint/access key só para admins
        $u = json_decode((string)ai_setting($pdo, 'store_usage', 'null'), true);
        ai_json(['config' => $cfgOut, 'buckets' => AI_ST_BUCKETS, 'defaults' => AI_ST_DEFAULT_PERMS, 'mine' => ai_st_levels($rules, $uid, $isAdmin),
                 'rules' => $isAdmin ? $rules : [], 'users' => $isAdmin ? ai_names($pdo) : (object)[], 'agents' => $agents,
                 'usage' => $u, 'is_admin' => $isAdmin, 'objects' => (int)$pdo->query("SELECT COUNT(*) FROM aiimg_store_objects")->fetchColumn()]);
    }
    case 'store_config': {   // admin: ligação. secret vazia = mantém a guardada; clear_secret = remove
        if ($method !== 'POST') ai_err(405, 'POST');
        ai_need_admin($isAdmin);
        $in = ai_body();
        $c = ai_st_config((array)($in['config'] ?? []));
        $raw = (array)($in['config'] ?? []);
        foreach (['endpoint', 'agent_endpoint'] as $k) if (trim((string)($raw[$k] ?? '')) !== '' && $c[$k] === '') ai_err(422, "$k inválido (http(s)://servidor:porta)");
        if (trim((string)($raw['access_key'] ?? '')) !== '' && $c['access_key'] === '') ai_err(422, 'access key inválida');
        if (trim((string)($raw['bucket'] ?? '')) !== '' && $c['bucket'] === '') ai_err(422, 'nome de bucket inválido (3–63 caracteres: minúsculas, dígitos, "." e "-")');
        if (trim((string)($raw['prefix'] ?? ''), " /") !== '' && $c['bucket'] !== '' && $c['prefix'] === '') ai_err(422, 'pasta inválida (ex.: pk ou lab/pk — letras, dígitos, ".", "_" e "-")');
        [$old] = ai_st_load($pdo);
        $moved = $old['bucket'] !== $c['bucket'] || $old['prefix'] !== $c['prefix'];
        if ($moved && empty($in['confirm_layout'])
            && (int)$pdo->query("SELECT COUNT(*) FROM aiimg_store_objects")->fetchColumn() > 0)
            ai_err(409, 'Já há objectos no índice: mudar o bucket/pasta faz o PK procurá-los noutro sítio (não os move). Confirma para continuar.');
        unset($c['has_secret'], $c['enabled']);
        ai_set_setting($pdo, 'store_config', json_encode($c, JSON_UNESCAPED_SLASHES));
        if ($moved) ai_set_setting($pdo, 'store_usage', null);   // o uso calculado era do sítio anterior
        $sec = (string)($in['secret'] ?? '');
        if ($sec !== '') {
            if (strlen($sec) > 256 || preg_match('/[\x00-\x1f]/', $sec)) ai_err(422, 'secret key inválida');
            $enc = bk_encrypt($sec);
            if ($enc === null) ai_err(500, 'Não foi possível cifrar a secret (extensão openssl em falta)');
            ai_set_setting($pdo, 'store_secret', $enc);
        } elseif (!empty($in['clear_secret'])) ai_set_setting($pdo, 'store_secret', null);
        [$scfg] = ai_st_load($pdo);
        ai_json(['ok' => true, 'config' => $scfg]);
    }
    case 'store_test': {
        if ($method !== 'POST') ai_err(405, 'POST');
        ai_need_admin($isAdmin);
        [$scfg, $secret] = ai_st_load($pdo);
        if ($scfg['endpoint'] === '' || $scfg['access_key'] === '' || $secret === '') ai_err(409, 'Configura o endpoint, a access key e a secret key primeiro.');
        $r = ai_st_test($scfg, $secret);
        if (isset($r['cond_put']) && (bool)$r['cond_put'] !== (bool)$scfg['cond_put']) {   // usa If-None-Match só se o MinIO o respeitar
            $raw = json_decode((string)ai_setting($pdo, 'store_config', '{}'), true) ?: [];
            $raw['cond_put'] = $r['cond_put'] ? 1 : 0;
            ai_set_setting($pdo, 'store_config', json_encode($raw, JSON_UNESCAPED_SLASHES));
        }
        ai_json($r);
    }
    case 'store_buckets': {   // admin: cria os buckets em falta (nunca apaga nem esvazia)
        if ($method !== 'POST') ai_err(405, 'POST');
        ai_need_admin($isAdmin);
        [$scfg, $secret] = ai_st_load($pdo);
        if (!$scfg['enabled']) ai_err(409, 'Configura a ligação primeiro.');
        ai_json(['buckets' => ai_st_create_buckets($scfg, $secret)]);
    }
    case 'store_usage': {   // capacidade e uso por bucket (cache 1 h; refresh=1 recalcula — só administradores)
        [$scfg, $secret] = ai_st_load($pdo);
        if (!$scfg['enabled']) ai_err(409, 'Armazenamento não configurado.');
        $u = json_decode((string)ai_setting($pdo, 'store_usage', 'null'), true);
        if (is_array($u) && empty($_GET['refresh']) && time() - (int)($u['at'] ?? 0) < 3600) ai_json($u);
        if (!empty($_GET['refresh']) && !$isAdmin) ai_err(403, 'Só administradores recalculam');
        if (is_array($u) && empty($_GET['refresh']) && !$isAdmin) ai_json($u + ['stale' => true]);
        $u = ai_st_usage($scfg, $secret, microtime(true) + 8) + ['at' => time()];
        ai_set_setting($pdo, 'store_usage', json_encode($u, JSON_UNESCAPED_SLASHES));
        ai_json($u);
    }
    case 'store_perms': {   // admin: substitui as regras. [{user_id (0 = todos), bucket (nome ou *), level}]
        if ($method !== 'POST') ai_err(405, 'POST');
        ai_need_admin($isAdmin);
        $rows = (array)(ai_body()['rules'] ?? []);
        if (count($rows) > 2000) ai_err(422, 'Regras a mais');
        $names = ai_names($pdo);
        $ok = [];
        foreach ($rows as $r) {
            $u = (int)($r['user_id'] ?? -1);
            $b = (string)($r['bucket'] ?? '');
            $l = (string)($r['level'] ?? '');
            if (($u !== 0 && !isset($names[$u])) || ($b !== '*' && !ai_st_bucket_ok($b)) || !isset(AI_ST_LEVELS[$l])) ai_err(422, 'Regra inválida: ' . json_encode($r));
            $ok["$u|$b"] = [$u, $b, $l];
        }
        $pdo->beginTransaction();
        $pdo->exec("DELETE FROM aiimg_store_perms");
        $ins = $pdo->prepare("INSERT INTO aiimg_store_perms (user_id, bucket, level, updated_by, updated_at) VALUES (?,?,?,?,NOW())");
        foreach ($ok as [$u, $b, $l]) $ins->execute([$u, $b, $l, $uid]);
        ai_pj_audit($pdo, $uid, null, 'store.perms', 'storage', ['rules' => count($ok)]);
        $pdo->commit();
        ai_json(['ok' => true, 'rules' => ai_st_rules($pdo)]);
    }
    case 'store_ls': {   // listagem com pastas (para navegar), com o SHA-256 do índice quando conhecido
        [$scfg, $secret] = ai_st_load($pdo);
        if (!$scfg['enabled']) ai_err(409, 'Armazenamento não configurado.');
        $b = (string)($_GET['bucket'] ?? '');
        $pre = (string)($_GET['prefix'] ?? '');
        if (!ai_st_bucket_ok($b) || strlen($pre) > 900 || preg_match('/[\x00-\x1f]/', $pre)) ai_err(400, 'bucket/prefixo inválidos');
        if (!ai_st_can(ai_st_level(ai_st_rules($pdo), $uid, $isAdmin, $b), 'read')) ai_err(403, "Sem permissão de leitura em $b");
        $q = ['list-type' => '2', 'delimiter' => '/', 'max-keys' => '500'] + ($pre !== '' ? ['prefix' => $pre] : []) + (!empty($_GET['token']) ? ['continuation-token' => (string)$_GET['token']] : []);
        [$r, $l] = ai_st_list(ai_st_client($scfg, $secret), $b, $q);
        if (!$l) ai_err(502, s3_error_msg($r));
        $l['files'] = array_values(array_filter($l['files'], fn($f) => !str_starts_with($f['key'], '_pk/')));
        $l['folders'] = array_values(array_filter($l['folders'], fn($f) => $f !== '_pk/'));
        if ($l['files']) {
            $hs = array_map(fn($f) => hash('sha256', $f['key']), $l['files']);
            $st = $pdo->prepare("SELECT key_hash, sha256, name, created_by, created_at FROM aiimg_store_objects WHERE bucket=? AND key_hash IN (" . implode(',', array_fill(0, count($hs), '?')) . ")");
            $st->execute(array_merge([$b], $hs));
            $idx = array_column($st->fetchAll(), null, 'key_hash');
            $names = ai_names($pdo);
            foreach ($l['files'] as $i => $f) if ($x = $idx[$hs[$i]] ?? null)
                $l['files'][$i] += ['sha256' => $x['sha256'], 'name' => $x['name'], 'by' => $x['created_by'] ? ($names[(int)$x['created_by']] ?? null) : null, 'indexed_at' => $x['created_at']];
        }
        ai_json($l + ['bucket' => $b, 'prefix' => $pre]);
    }
    case 'store_find': {   // pelo SHA-256 (ou parte do nome original) no índice
        $q = trim((string)($_GET['q'] ?? ''));
        $levels = ai_st_levels(ai_st_rules($pdo), $uid, $isAdmin);
        $ok = array_keys(array_filter($levels, fn($l) => $l !== 'none'));
        if (!$ok || strlen($q) < 3) ai_json(['objects' => []]);
        $in = implode(',', array_fill(0, count($ok), '?'));
        if (preg_match('/^[0-9a-f]{6,64}$/', $q)) { $st = $pdo->prepare("SELECT bucket, okey AS `key`, sha256, size, name, created_at FROM aiimg_store_objects WHERE sha256 LIKE ? AND bucket IN ($in) ORDER BY id DESC LIMIT 100"); $st->execute(array_merge([$q . '%'], $ok)); }
        else { $st = $pdo->prepare("SELECT bucket, okey AS `key`, sha256, size, name, created_at FROM aiimg_store_objects WHERE name LIKE ? AND bucket IN ($in) ORDER BY id DESC LIMIT 100"); $st->execute(array_merge(['%' . addcslashes($q, '%_\\') . '%'], $ok)); }
        ai_json(['objects' => $st->fetchAll()]);
    }
    case 'store_download': {   // ficheiros pequenos pelo PK (os grandes transferem-se pelos agentes: pk_aiimage_worker.py store get)
        [$scfg, $secret] = ai_st_load($pdo);
        if (!$scfg['enabled']) ai_err(409, 'Armazenamento não configurado.');
        $b = (string)($_GET['bucket'] ?? '');
        $k = (string)($_GET['key'] ?? '');
        if ($p = ai_st_key_problem($b, $k)) ai_err(400, $p);
        if (!ai_st_can(ai_st_level(ai_st_rules($pdo), $uid, $isAdmin, $b), 'read')) ai_err(403, "Sem permissão de leitura em $b");
        $c = ai_st_client($scfg, $secret);
        $h = ai_st_head($c, $b, $k);
        if (!$h) ai_err(404, 'Não existe');
        if (isset($h['error'])) ai_err(502, $h['error']);
        if ($h['size'] > 256 << 20) ai_err(413, 'Ficheiro grande (> 256 MB): transfere-o num servidor com o agente — pk_aiimage_worker.py store get ' . "$b/$k <destino>");
        $fname = $h['name'] !== '' ? $h['name'] : basename($k);
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . $h['size']);
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($fname));
        header("Content-Security-Policy: sandbox");
        $r = ai_st_s3($c, 'GET', $b, $k, [], ['timeout' => 600, 'sink' => function ($chunk) { echo $chunk; flush(); return true; }]);
        exit;
    }
    case 'monitor': {   // alertas (abertos + resolvidos nas últimas 48 h) e configuração
        ai_mon_sweep($pdo, time());
        $names = ai_names($pdo);
        $al = $pdo->query("SELECT a.*, s.name AS server FROM aiimg_alerts a LEFT JOIN aiimg_servers s ON s.id=a.server_id
                           WHERE a.open_key IS NOT NULL OR a.resolved_at > NOW() - INTERVAL 48 HOUR ORDER BY a.open_key IS NULL, a.severity='warning', a.first_at DESC LIMIT 300")->fetchAll();
        ai_json(['alerts' => array_map(fn($a) => ai_alert_public($a, $names), $al), 'config' => ai_mon_config(ai_setting($pdo, 'mon_config')),
                 'defaults' => AI_MON_DEFAULTS, 'is_admin' => $isAdmin]);
    }
    case 'monitor_config': {
        if ($method !== 'POST') ai_err(405, 'POST');
        ai_need_admin($isAdmin);
        $c = ai_mon_config(ai_body()['config'] ?? []);
        ai_set_setting($pdo, 'mon_config', json_encode($c));
        ai_set_setting($pdo, 'mon_sweep_at', '0');   // reavalia já
        ai_json(['ok' => true, 'config' => $c]);
    }
    case 'alert_ack': {   // "visto": deixa de contar como novo; continua aberto até a condição passar
        if ($method !== 'POST') ai_err(405, 'POST');
        $in = ai_body();
        $st = $pdo->prepare("SELECT id, server_id FROM aiimg_alerts WHERE id=? AND open_key IS NOT NULL");
        $st->execute([(int)($in['id'] ?? 0)]);
        $a = $st->fetch();
        if (!$a) ai_err(404, 'Alerta não encontrado ou já resolvido');
        if ($a['server_id']) ai_server($pdo, (int)$a['server_id'], $uid, $isAdmin); else ai_need_admin($isAdmin);
        $pdo->prepare("UPDATE aiimg_alerts SET ack_by=?, ack_at=NOW() WHERE id=?")->execute([$uid, $a['id']]);
        ai_json(['ok' => true]);
    }
    case 'metrics': {   // série de um servidor: ?server_id=&range=6h|24h|7d|30d|90d
        $s = ai_server($pdo, (int)($_GET['server_id'] ?? 0), $uid, $isAdmin, false);
        $rg = AI_METRIC_RANGES[$_GET['range'] ?? '24h'] ?? AI_METRIC_RANGES['24h'];
        $st = $pdo->prepare("SELECT bucket, gpu, n, util_sum, util_max, mem_used_max, mem_total, temp_max, disk_free_min, procs_max FROM aiimg_metrics
                             WHERE server_id=? AND res=? AND bucket >= ? ORDER BY gpu, bucket");
        $st->execute([$s['id'], $rg[0], time() - $rg[1]]);
        ai_json(['server_id' => (int)$s['id'], 'res' => $rg[0] ? 3600 : 300, 'from' => time() - $rg[1], 'series' => (object)ai_metric_points($st->fetchAll())]);
    }
    case 'job_log': {   // incremental: ?uuid=&stream=out|err&from=<posição> → só o texto novo
        $j = ai_job_row($pdo, (string)($_GET['uuid'] ?? ''), $uid, $isAdmin);
        $err = ($_GET['stream'] ?? 'out') === 'err';
        $r = ai_log_read($pdo, 'aiimg_jobs', $err ? 'err_log' : 'log', $err ? 'err' : 'log', (int)$j['id'], max(0, (int)($_GET['from'] ?? 0)));
        ai_json($r + ['live' => in_array($j['status'], ['assigned', 'running'], true)]);
    }
    case 'install_log': {
        $i = ai_install_row($pdo, (int)($_GET['id'] ?? 0));
        ai_server($pdo, (int)$i['server_id'], $uid, $isAdmin, false);
        $r = ai_log_read($pdo, 'aiimg_installs', 'log', 'log', (int)$i['id'], max(0, (int)($_GET['from'] ?? 0)));
        ai_json($r + ['live' => in_array($i['status'], ['queued', 'sent', 'running'], true)]);
    }
    case 'service_request': {   // reiniciar um serviço autorizado pelo próprio servidor (o agente valida de novo)
        if ($method !== 'POST') ai_err(405, 'POST');
        $in = ai_body();
        $s = ai_server($pdo, (int)($in['server_id'] ?? 0), $uid, $isAdmin);
        $svc = (string)($in['service'] ?? '');
        if (!isset(AI_SERVICES[$svc])) ai_err(422, 'Serviço desconhecido');
        if ($svc !== 'agent') ai_need_admin($isAdmin);   // serviços do sistema: só administradores
        $rt = $s['runtime_json'] ? (json_decode($s['runtime_json'], true) ?: []) : [];
        $known = array_column($rt['services'] ?? [], null, 'id');
        if (empty($known[$svc]['allowed'])) ai_err(409, 'Este servidor não autoriza reiniciar ' . AI_SERVICES[$svc] . ' (no servidor: agent.json → allow_services).');
        $st = $pdo->prepare("SELECT 1 FROM aiimg_service_actions WHERE server_id=? AND service=? AND status IN ('queued','sent')");
        $st->execute([$s['id'], $svc]);
        if ($st->fetchColumn()) ai_err(409, 'Já há um pedido pendente para este serviço.');
        $pdo->prepare("INSERT INTO aiimg_service_actions (server_id, service, force_restart, requested_by) VALUES (?,?,?,?)")
            ->execute([$s['id'], $svc, (int)(!empty($in['force']) && $svc === 'docker'), $uid]);
        ai_history($pdo, (int)$s['id'], 'service', null, null, ai_str('reinício de ' . AI_SERVICES[$svc] . ' pedido por ' . (ai_names($pdo)[$uid] ?? "user$uid"), 255));
        ai_json(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
    }
    case 'sched_config': {   // configuração do escalonador (limites de concorrência, reservas para interactivas…)
        if ($method === 'POST') {
            ai_need_admin($isAdmin);
            $c = ai_sched_config(ai_body()['config'] ?? []);
            ai_set_setting($pdo, 'sched_config', json_encode($c));
            ai_json(['ok' => true, 'config' => $c]);
        }
        $q = [];
        foreach ($pdo->query("SELECT category, status, COUNT(*) AS n FROM aiimg_jobs WHERE status IN ('queued','assigned','running') GROUP BY category, status")->fetchAll() as $r)
            $q[$r['category']][$r['status']] = (int)$r['n'];
        ai_json(['config' => ai_sched_config(ai_setting($pdo, 'sched_config')), 'defaults' => AI_SCHED_DEFAULTS, 'categories' => AI_JOB_CATS, 'queues' => (object)$q]);
    }
    case 'job_create': {   // idempotente: o cliente envia um UUID; repetir o pedido devolve a mesma tarefa
        if ($method !== 'POST') ai_err(405, 'POST');
        ai_json(ai_job_create($pdo, ai_body(), $uid, $isAdmin));
    }
    case 'job_cancel': {   // em fila: cancela já; atribuída / a correr: o agente pára-a no próximo heartbeat
        if ($method !== 'POST') ai_err(405, 'POST');
        $in = ai_body();
        $j = ai_job_row($pdo, (string)($in['uuid'] ?? ''), $uid, $isAdmin);
        ai_job_need_manage($pdo, $j, $uid, $isAdmin);
        if (in_array($j['status'], AI_JOB_FINAL, true)) ai_err(409, 'A tarefa já terminou (' . $j['status'] . ').');
        ai_json(ai_job_cancel($pdo, $j));
    }
    case 'job_retry':     // nova execução do zero (qualquer servidor compatível, ou o indicado)
    case 'job_recover': { // retoma: a mesma execução se ainda estiver viva, senão uma nova no mesmo servidor com ctx.resume
        if ($method !== 'POST') ai_err(405, 'POST');
        $in = ai_body();
        $j = ai_job_row($pdo, (string)($in['uuid'] ?? ''), $uid, $isAdmin);
        ai_job_need_manage($pdo, $j, $uid, $isAdmin);
        $prevRun = $j['run_id'] ?: $j['last_run'];
        if (!$prevRun) {
            $st = $pdo->prepare("SELECT run_id FROM aiimg_job_runs WHERE job_id=? ORDER BY assigned_at DESC LIMIT 1");
            $st->execute([$j['id']]);
            $prevRun = $st->fetchColumn() ?: null;
        }
        if ($action === 'job_retry') {
            if (!in_array($j['status'], ['failed', 'cancelled', 'interrupted'], true)) ai_err(409, 'Só se repetem tarefas falhadas, canceladas ou interrompidas.');
            $pin = $j['pin_server_id'];
            if (array_key_exists('server_id', $in)) {
                $pin = $in['server_id'] ? (int)$in['server_id'] : null;
                if ($pin) ai_server($pdo, $pin, $uid, $isAdmin);
            }
            $u = $pdo->prepare("UPDATE aiimg_jobs SET status='queued', run_id=NULL, last_run=NULL, recover_of=NULL, cancel_requested=0, failures=0, error=NULL,
                                progress_json=NULL, exit_code=NULL, started_at=NULL, ended_at=NULL, lease_expires=NULL, server_id=NULL, pin_server_id=?, preempt_requested=0, planned_server_id=NULL, planned_at=NULL WHERE id=? AND status=?");
            $u->execute([$pin, $j['id'], $j['status']]);
            $label = 'repetida';
        } else {
            if (!in_array($j['status'], ['interrupted', 'failed'], true)) ai_err(409, 'Só se recuperam tarefas interrompidas ou falhadas.');
            $srvId = (int)$j['server_id'];
            if (!$srvId && $prevRun) {
                $st = $pdo->prepare("SELECT server_id FROM aiimg_job_runs WHERE run_id=?");
                $st->execute([$prevRun]);
                $srvId = (int)$st->fetchColumn();
            }
            if (!$srvId) ai_err(409, 'Não se sabe em que servidor correu: usa Repetir.');
            ai_server($pdo, $srvId, $uid, $isAdmin, false);
            $alive = $j['status'] === 'interrupted' ? $prevRun : null;   // se a execução antiga reaparecer, é retomada em vez de duplicada
            $u = $pdo->prepare("UPDATE aiimg_jobs SET status='queued', run_id=NULL, last_run=?, recover_of=?, cancel_requested=0, failures=0, error=NULL,
                                exit_code=NULL, ended_at=NULL, lease_expires=NULL, pin_server_id=?, preempt_requested=0, planned_server_id=NULL, planned_at=NULL WHERE id=? AND status=?");
            $u->execute([$alive, $prevRun, $srvId, $j['id'], $j['status']]);
            $label = 'em recuperação';
        }
        if (!$u->rowCount()) ai_err(409, 'A tarefa mudou de estado entretanto: actualiza a página.');
        if ($j['status'] === 'interrupted' && $j['run_id'] && $action === 'job_retry')
            $pdo->prepare("UPDATE aiimg_job_runs SET status='superseded', detail='substituída por uma nova execução (retry)' WHERE run_id=?")->execute([$j['run_id']]);
        ai_json(['ok' => true, 'status' => 'queued', 'label' => $label]);
    }
    case 'job_priority': {
        if ($method !== 'POST') ai_err(405, 'POST');
        $in = ai_body();
        $j = ai_job_row($pdo, (string)($in['uuid'] ?? ''), $uid, $isAdmin);
        ai_job_need_manage($pdo, $j, $uid, $isAdmin);
        $p = ai_job_int($in['priority'] ?? null, 0, 9, -1);
        if ($p === null || $p < 0) ai_err(422, 'Prioridade: inteiro de 0 a 9.');
        if ($j['status'] !== 'queued') ai_err(409, 'Só se muda a prioridade de tarefas em fila.');
        $pdo->prepare("UPDATE aiimg_jobs SET priority=? WHERE id=? AND status='queued'")->execute([$p, $j['id']]);
        ai_json(['ok' => true]);
    }
    case 'job_get': {
        ai_jobs_expire($pdo);
        $j = ai_job_row($pdo, (string)($_GET['uuid'] ?? ''), $uid, $isAdmin);
        $owners = $pdo->query("SELECT id, owner_id FROM aiimg_servers")->fetchAll(PDO::FETCH_KEY_PAIR);
        $owners = array_map('intval', $owners);
        $out = ai_job_public($j, ai_names($pdo), $uid, $isAdmin, $owners);
        $out['log'] = $j['log_total'] === null ? $j['log'] : null;   // incremental: job_log (agentes antigos: o fim, aqui)
        $out['log_inc'] = $j['log_total'] !== null || $j['err_total'] !== null;
        $out['result'] = $j['result_json'] ? json_decode($j['result_json'], true) : null;
        $st = $pdo->prepare("SELECT * FROM aiimg_job_runs WHERE job_id=? ORDER BY assigned_at, attempt");
        $st->execute([$j['id']]);
        $out['runs'] = array_map(fn($r) => ['run_id' => $r['run_id'], 'server_id' => (int)$r['server_id'], 'attempt' => (int)$r['attempt'], 'status' => $r['status'],
                                            'recover_of' => $r['recover_of'], 'local_id' => $r['local_id'], 'assigned_at' => $r['assigned_at'],
                                            'started_at' => $r['started_at'], 'ended_at' => $r['ended_at'], 'last_report' => $r['last_report'],
                                            'detail' => $r['detail'], 'current' => $r['run_id'] === $j['run_id']], $st->fetchAll());
        ai_json(['job' => $out]);
    }
    case 'server_pause': {
        $POST();
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $p = !empty($in['paused']) ? 1 : 0;
        $pdo->prepare("UPDATE aiimg_servers SET updates_paused=? WHERE id=?")->execute([$p, $s['id']]);
        ai_history($pdo, (int)$s['id'], $p ? 'paused' : 'resumed', null, null, $p ? 'actualizações suspensas no PK' : 'actualizações retomadas no PK');
        ai_json(['ok' => true]);
    }
    case 'force_update': {   // instala já a release alvo neste servidor, mesmo ocupado (os processos em curso não são terminados; só o agente de comunicação reinicia)
        $POST();
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        [$t, $why] = ai_target($pdo, $s);
        if (!$t || $t['manifest_sha'] === $s['release_sha']) ai_json(['error' => $t ? 'Este servidor já está na versão alvo' : (string)$why], 409);
        $pdo->prepare("UPDATE aiimg_servers SET force_update=? WHERE id=?")->execute([$t['version'], $s['id']]);
        ai_history($pdo, (int)$s['id'], 'forced', $t['version'], null, 'instalação forçada pedida no PK (com trabalhos em curso)');
        ai_json(['ok' => true, 'version' => $t['version']]);
    }
    case 'retry_update': {
        $POST();
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        if ($s['failed_version']) {
            $pdo->prepare("UPDATE aiimg_servers SET failed_version=NULL, clear_failed=? WHERE id=?")->execute([$s['failed_version'], $s['id']]);
            ai_history($pdo, (int)$s['id'], 'retry', $s['failed_version'], null, 'nova tentativa pedida no PK');
        }
        if (!empty($in['packages'])) {
            $pdo->prepare("UPDATE aiimg_servers SET clear_pkg_failed=1 WHERE id=?")->execute([$s['id']]);
            ai_history($pdo, (int)$s['id'], 'retry', null, null, 'nova tentativa dos pacotes pedida no PK');
        }
        ai_json(['ok' => true]);
    }
    case 'create': {
        $POST();
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') ai_err(400, 'Dá um nome ao servidor');
        $pdo->prepare("INSERT INTO aiimg_servers (owner_id, name, notes, run_as, tags) VALUES (?, ?, ?, ?, ?)")
            ->execute([$uid, ai_str($name, 120), ai_str($in['notes'] ?? '', 20000), ai_valid_user($in['run_as'] ?? ''), ai_tags($in['tags'] ?? null)]);
        $id = (int)$pdo->lastInsertId();
        ai_new_pair_code($pdo, $id);
        ai_json(['server' => ai_public($pdo, ai_server($pdo, $id, $uid, $isAdmin), $uid, ai_names($pdo), $isAdmin)]);
    }
    case 'update': {
        $POST();
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $name = trim((string)($in['name'] ?? $s['name']));
        if ($name === '') ai_err(400, 'Nome vazio');
        $pdo->prepare("UPDATE aiimg_servers SET name=?, notes=?, run_as=?, tags=? WHERE id=?")
            ->execute([ai_str($name, 120), ai_str($in['notes'] ?? $s['notes'], 20000),
                       array_key_exists('run_as', $in) ? ai_valid_user($in['run_as']) : $s['run_as'],
                       array_key_exists('tags', $in) ? ai_tags($in['tags']) : $s['tags'], $s['id']]);
        ai_json(['ok' => true]);
    }
    case 'server_maintenance': {   // sem trabalhos novos no servidor nem actualizações automáticas
        $POST();
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $on = !empty($in['on']) ? 1 : 0;
        $note = ai_str(preg_replace('/[\x00-\x1f<>]/u', '', (string)($in['note'] ?? '')), 200);
        $pdo->prepare("UPDATE aiimg_servers SET maintenance=?, maintenance_note=?, maintenance_since=" . ($on ? "COALESCE(IF(maintenance=1, maintenance_since, NULL), NOW())" : "NULL") . " WHERE id=?")
            ->execute([$on, $on ? $note : null, $s['id']]);
        if ($on !== (int)$s['maintenance'] || $on)
            ai_history($pdo, (int)$s['id'], $on ? 'maintenance' : 'maint_off', null, null, $on ? 'modo de manutenção' . ($note !== '' ? ": $note" : '') : 'fim da manutenção');
        ai_json(['ok' => true]);
    }
    case 'inventory_refresh': {
        $POST();
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pdo->prepare("UPDATE aiimg_servers SET inventory_refresh=1 WHERE id=?")->execute([$s['id']]);
        ai_json(['ok' => true]);
    }
    case 'repair': {
        $POST();
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pdo->prepare("UPDATE aiimg_servers SET token_hash=NULL WHERE id=?")->execute([$s['id']]);
        ai_new_pair_code($pdo, (int)$s['id']);
        ai_json(['server' => ai_public($pdo, ai_server($pdo, (int)$s['id'], $uid, $isAdmin), $uid, ai_names($pdo), $isAdmin)]);
    }
    case 'revoke': {
        $POST();
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pdo->prepare("UPDATE aiimg_servers SET token_hash=NULL, pair_code=NULL, pair_expires=NULL WHERE id=?")->execute([$s['id']]);
        ai_history($pdo, (int)$s['id'], 'revoked', null, null, 'acesso revogado no PK');
        ai_json(['ok' => true]);
    }
    case 'delete': {
        $POST();
        $s = ai_server($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        $pdo->prepare("DELETE FROM aiimg_history WHERE server_id=?")->execute([$s['id']]);
        $pdo->prepare("DELETE FROM aiimg_installs WHERE server_id=?")->execute([$s['id']]);
        $pdo->prepare("UPDATE aiimg_jobs SET status='interrupted', error='servidor removido do PK', ended_at=NOW() WHERE server_id=? AND status IN ('assigned','running')")->execute([$s['id']]);
        $pdo->prepare("UPDATE aiimg_jobs SET status='failed', error='o servidor fixado foi removido do PK', ended_at=NOW() WHERE pin_server_id=? AND status='queued'")->execute([$s['id']]);
        $pdo->prepare("UPDATE aiimg_releases SET canary_server_id=NULL, status=IF(status='testing','draft',status) WHERE canary_server_id=?")->execute([$s['id']]);
        $pdo->prepare("DELETE FROM aiimg_servers WHERE id=?")->execute([$s['id']]);
        ai_json(['ok' => true]);
    }
}
ai_err(400, 'Acção desconhecida');
