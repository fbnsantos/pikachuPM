<?php
// Verificações obrigatórias antes de distribuir (ai_release_checks / ai_package_checks / ai_stored_problem / ai_compat_problem),
// com o código REAL de api/aiimage.php e cópias dos ficheiros do agente. Não precisa de MySQL.
// Uso: php tests/aiimage/test_release_checks.php   (código 0 = tudo ok)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$REPO = realpath(__DIR__ . '/../..');
$T = sys_get_temp_dir() . '/aiimg-checks-' . bin2hex(random_bytes(4));
mkdir("$T/a/packages", 0700, true);
define('PK_AIIMAGE_SIGNING_KEY', base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
define('AI_ASSETS', "$T/a/");
const AI_ENTRY = 'pk_aiimage_agent.py';
const AI_PRODUCT = 'pk-aiimage-agent';
const AI_PKG_PRODUCT = 'pk-aiimage-package';
const AI_PKG_NAME = '/^[a-z][a-z0-9_]{1,39}$/';
function ai_err($c, $m) { throw new RuntimeException($m); }
$src = file_get_contents("$REPO/api/aiimage.php");
if (!preg_match('/(function ai_keypair.*?)\nrequire_once/s', $src, $m)) { fwrite(STDERR, "bloco não encontrado\n"); exit(1); }
eval($m[1]);
if (!preg_match('/\n(\/\/ ── Executor genérico.*?)\nfunction ai_job_spec/s', $src, $m)) { fwrite(STDERR, "bloco do executor não encontrado\n"); exit(1); }
eval($m[1]);   // validação dos plugins (runtime, esquema dos parâmetros, recursos)

$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }
function failed(array $ck): array { return array_column(array_filter($ck, fn($c) => !$c['ok']), 'check'); }
function old(string $dir) { foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) touch($f->getPathname(), time() - 60); }
function cp($src, $dst) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $f) {
        $rel = substr($f->getPathname(), strlen($src) + 1);
        if (strpos($rel, '__pycache__') !== false || strpos($rel, 'app' . DIRECTORY_SEPARATOR) === 0) continue;
        @mkdir(dirname("$dst/$rel"), 0700, true);
        copy($f->getPathname(), "$dst/$rel");
    }
}
cp("$REPO/assets/aiimage", "$T/a");
old("$T/a");
$A = "$T/a/";

// ── release do agente ──
$files = ai_agent_files();
$ck = ai_release_checks($files, $A);
$py = ai_python();
ok(!failed($ck), 'ficheiros actuais passam em todas as verificações: ' . implode(', ', array_column($ck, 'check')));
$st = array_values(array_filter($ck, fn($c) => $c['check'] === 'selftest'))[0] ?? null;
ok($st && ($py ? strpos($st['detail'], 'selftest ok') !== false : true), '--selftest ' . ($py ? "executado com $py: " : 'não executado (sem python3): ') . ($st['detail'] ?? ''));

touch($A . 'pkagent_comm.py');   // acabou de ser gravado
ok(failed(ai_release_checks(ai_agent_files(), $A)) === ['stable'], 'ficheiro alterado há < 10 s → recusado (edição em curso)');
ok(!failed(ai_release_checks(ai_agent_files())), 'sem pasta (release já guardada) não verifica idade');
old("$T/a");

$bad = function (string $name, callable $f, array $expect, string $msg) use ($files) {
    $x = $files; $f($x);
    $got = failed(ai_release_checks($x));
    ok($got === $expect, "$msg → " . (implode(', ', $got) ?: 'nenhuma falha'));
};
$bad('cut', function (&$x) { $x['pkagent_tasks.py'] = substr($x['pkagent_tasks.py'], 0, (int)(strlen($x['pkagent_tasks.py']) / 2)); }, ['text'], 'ficheiro cortado a meio');
$bad('conf', function (&$x) { $x['pkagent_models.py'] .= "<<<<<<< HEAD\nx = 1\n=======\nx = 2\n>>>>>>> branch\n"; }, ['text'], 'marcas de conflito de merge');
$bad('empty', function (&$x) { $x['pkagent_storage.py'] = ''; }, ['text'], 'ficheiro vazio');
$bad('miss', function (&$x) { unset($x['pkagent_updates.py']); }, ['files'], 'módulo obrigatório em falta');
$bad('slash', function (&$x) { $x['sub/x.py'] = "x = 1\n"; }, ['names'], 'nome com / (a 2.0 recusa)');
$bad('ver', function (&$x) { $x[AI_ENTRY] = preg_replace('/^VERSION = .*$/m', 'VERSION = "2.x"', $x[AI_ENTRY]); }, ['version'], 'VERSION inválida');
$bad('ph', function (&$x) { $x[AI_ENTRY] = str_replace('BUNDLE = "__PK_BUNDLE__"', 'BUNDLE = ""', $x[AI_ENTRY]); }, ['placeholders'], 'instalador sem placeholder BUNDLE');
if ($py) {
    $bad('syn', function (&$x) { $x['pkagent_monitor.py'] .= "def partido(:\n"; }, ['selftest'], 'erro de sintaxe num módulo → --selftest falha');
    $bad('imp', function (&$x) { $x['pkagent_comm.py'] = "import modulo_que_nao_existe\n" . $x['pkagent_comm.py']; }, ['selftest'], 'import partido → --selftest falha');
    $bad('st', function (&$x) { $x['pkagent_storage.py'] .= "\ndef selftest():\n    raise AssertionError('falha de propósito')\n"; }, ['selftest'], 'selftest de um módulo falha');
}

// ── integridade do que fica na BD ──
$man = ai_build_manifest($files);
$sig = ai_sign($man);
ok(ai_stored_problem($man, $sig, $files) === null, 'release guardada íntegra (assinatura + sha256 + tamanhos)');
$x = $files; $x['pkagent_comm.py'] .= "# alterado\n";
ok(strpos((string)ai_stored_problem($man, $sig, $x), 'pkagent_comm.py') !== false, 'ficheiro alterado na BD → recusado');
ok(strpos((string)ai_stored_problem(str_replace('"2.', '"9.', $man), $sig, $files), 'assinatura') !== false, 'manifesto alterado → assinatura recusada');
$x = $files; $x['extra.py'] = "x = 1\n";
ok(ai_stored_problem($man, $sig, $x) !== null, 'ficheiro a mais na BD → recusado');

// ── pacotes ──
[$meta, $pf] = ai_disk_package('imgtools');
ok(!failed(ai_package_checks($meta, $pf, $A . 'packages/imgtools/')), 'pacote imgtools passa nas verificações');
$m2 = $meta; $m2['plugins']['image_stats']['function'] = 'nao_existe';
ok(failed(ai_package_checks($m2, $pf)) === ['plugins'], 'plugin com função inexistente → recusado');
$m2 = $meta; $m2['plugins']['image_stats']['module'] = 'outro';
ok(failed(ai_package_checks($m2, $pf)) === ['plugins'], 'plugin com módulo fora do pacote → recusado');
if ($py) {
    $x = $pf; $x['imgtools.py'] .= "def x(:\n";
    ok(failed(ai_package_checks($meta, $x)) === ['compile'], 'erro de sintaxe no pacote → recusado');
}
touch($A . 'packages/imgtools/package.json');
ok(failed(ai_package_checks($meta, $pf, $A . 'packages/imgtools/')) === ['stable'], 'package.json acabado de gravar → recusado');

[$meta, $pf] = ai_disk_package('pkdemo');
ok(!failed(ai_package_checks($meta, $pf, $A . 'packages/pkdemo/')), 'pacote de demonstração pkdemo passa nas verificações');
$mf = json_decode(ai_build_package_manifest($meta, $pf), true);
ok($mf['plugins']['file_process']['runtime'] === 'venv' && $mf['plugins']['file_process']['params']['input']['area'] === 'datasets'
   && $mf['plugins']['cpu_burn_docker']['docker']['image'] === 'python:3.12-slim' && $mf['plugins']['gpu_check']['resources']['gpus'] === 1
   && $mf['plugins']['long_run']['timeout'] === 2592000, 'manifesto assinado leva runtime, esquema, recursos e timeout');
[$meta, $pf] = ai_disk_package('pkio');
$ck = ai_package_checks($meta, $pf, $A . 'packages/pkio/');
ok(!failed($ck), 'pacote pkio (importação/exportação de datasets) passa nas verificações' . (failed($ck) ? ' ' . json_encode($ck, JSON_UNESCAPED_UNICODE) : ''));
$mf = json_decode(ai_build_package_manifest($meta, $pf), true);
ok($mf['plugins']['ds_import']['params']['path']['area'] === 'datasets' && $mf['plugins']['ds_export']['runtime'] === 'python', 'manifesto pkio: caminho na área datasets, runtime python');
[$meta, $pf] = ai_disk_package('pkdemo');
$m2 = $meta; $m2['plugins']['cpu_burn']['runtime'] = 'shell';
ok(failed(ai_package_checks($m2, $pf)) === ['plugins'], 'runtime desconhecido → pacote recusado');
$m2 = $meta; $m2['plugins']['cpu_burn']['params']['seconds']['type'] = 'code';
ok(failed(ai_package_checks($m2, $pf)) === ['plugins'], 'esquema de parâmetros inválido → pacote recusado');

// ── compatibilidade ──
ok(ai_compat_problem(['python' => '3.6'], ['python' => '3.5.2'], null) === 'Python 3.5.2 < 3.6', 'Python antigo → incompatível');
ok(ai_compat_problem(['python' => '3.6'], ['python' => '3.12.3'], null) === null, 'Python recente → compatível');
ok(ai_compat_problem(['python' => '3.6'], null, null) === null, 'Python desconhecido → não bloqueia no PK (o agente verifica)');
ok(ai_compat_problem(['agent' => '2.1.0'], [], '2.0.0') === 'agente 2.0.0 < 2.1.0', 'pacote exige agente mais recente → não oferecido');

// ── activação de modelos (ai_su_deps): o código real publica os pacotes e as receitas REAIS do disco, assinados, e só uma vez ──
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'));
$pdo->exec("CREATE TABLE aiimg_packages (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, version TEXT, manifest TEXT, manifest_sha TEXT, signature TEXT, notes TEXT, created_by INT, checks_json TEXT, status TEXT DEFAULT 'draft', approved_by INT, approved_at TEXT)");
$pdo->exec("CREATE TABLE aiimg_package_files (package_id INT, name TEXT, sha256 TEXT, content BLOB)");
$pdo->exec("CREATE TABLE aiimg_recipes (id INTEGER PRIMARY KEY AUTOINCREMENT, rid TEXT, version TEXT, title TEXT, manifest TEXT, manifest_sha TEXT, signature TEXT, created_by INT, checks_json TEXT, status TEXT DEFAULT 'active')");
if (!function_exists('ai_json')) { function ai_json($o, int $c = 200) { throw new RuntimeException($o['error'] ?? 'resposta'); } }
if (!function_exists('ai_str')) { function ai_str($v, int $n): string { return mb_substr((string)$v, 0, $n); } }
function ai_md_deps($pdo, $uid, $adm) { return ['store' => []]; }
function ai_setting($pdo, $k) { return null; }
function ai_pj_row(PDO $pdo, string $sql, array $a): ?array { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetch() ?: null; }
foreach (['/\n(function ai_pkg_targets.*?\n\})/s', '/\n(function ai_recipe_latest.*?)\nfunction ai_recipes_public/s'] as $re) { if (!preg_match($re, $src, $m)) { fwrite(STDERR, "bloco da activação não encontrado\n"); exit(1); } eval($m[1]); }
old("$T/a");
$d = ai_su_deps($pdo, 1, true);
$pub = '';
try {
    foreach (['pkdino', 'pksam3', 'pkgrounding', 'pkyolo', 'pkrtdetr', 'pklibre', 'pkh2detr', 'pkactive', 'pkedge', 'pkgenimg'] as $p) { $d['publish_package']($p); $d['publish_package']($p); }
    foreach (['python-venv', 'pillow', 'hf-transformers', 'pytorch-cuda', 'dinov3', 'sam3', 'groundingdino', 'ultralytics', 'rtdetr', 'lwdetr', 'effdet', 'h2detr', 'libreyolo', 'edge-export', 'edge-runtime', 'genimg'] as $r) { $d['publish_recipe']($r); $x = $d['publish_recipe']($r); if ($x['id'] !== $r) $pub = "$r trocada"; }
} catch (Throwable $e) { $pub = $e->getMessage(); }
ok($pub === '', 'pacotes e receitas do DINOv3, SAM 3, Grounding DINO, YOLO, RT-DETR, LibreYOLO, H2-DETR, Teacher–Student e imagens sintéticas passam em todas as verificações' . ($pub ? ": $pub" : ''));
ok((int)$pdo->query("SELECT COUNT(*) FROM aiimg_packages WHERE status='approved' AND approved_by=1")->fetchColumn() === 10 && (int)$pdo->query("SELECT COUNT(*) FROM aiimg_recipes")->fetchColumn() === 16, 'publicados uma só vez, os pacotes já aprovados');
$bad = array_filter($pdo->query("SELECT manifest, signature FROM aiimg_recipes UNION ALL SELECT manifest, signature FROM aiimg_packages")->fetchAll(), fn($r) => !sodium_crypto_sign_verify_detached(base64_decode($r['signature']), $r['manifest'], sodium_crypto_sign_publickey_from_secretkey(substr(ai_keypair(), 0, 64))));
ok(!$bad, 'todos com assinatura válida');
$t = $d['S']['pkg']('pksam3');
ok($t && strlen($t['sha']) === 64 && ($d['S']['recipe']('sam3')['rid'] ?? '') === 'sam3' && $d['S']['recipe']('nao-ha') === null, 'contexto do heartbeat devolve o pacote e a receita publicados');
$pdo->exec("UPDATE aiimg_packages SET status='retired' WHERE name='pksam3'"); $pdo->exec("UPDATE aiimg_recipes SET status='retired' WHERE rid='sam3'");
foreach (['publish_package' => 'pksam3', 'publish_recipe' => 'sam3'] as $f => $n) { $e = ''; try { $d[$f]($n); } catch (Throwable $x) { $e = $x->getMessage(); } ok(str_contains($e, 'retirad'), "$n retirado de propósito não é reposto sozinho"); }

// limpeza
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($T, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
rmdir($T);
echo "\n$fails falha(s)\n";
exit($fails ? 1 : 0);
