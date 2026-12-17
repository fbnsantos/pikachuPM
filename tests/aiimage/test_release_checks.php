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

// limpeza
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($T, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
rmdir($T);
echo "\n$fails falha(s)\n";
exit($fails ? 1 : 0);
