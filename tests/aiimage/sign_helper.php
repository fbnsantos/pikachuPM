<?php
// Usa o código REAL de api/aiimage.php (ai_agent_files/ai_build_manifest/ai_bundle/ai_disk_package/ai_sign), sem BD.
// php sign_helper.php <api/aiimage.php> release <dir>          → manifesto + assinatura como em release_create (ficheiros do agente em <dir>)
// php sign_helper.php <api/aiimage.php> bundle <dir>           → {bundle}: módulos embebidos como no instalador
// php sign_helper.php <api/aiimage.php> package <dir> <nome>   → manifesto + assinatura como em package_create (<dir>/packages/<nome>)
// php sign_helper.php <api/aiimage.php> raw < texto            → assina o texto tal como está
// php sign_helper.php <api/aiimage.php> recipe <assets> <f>    → verificações + manifesto assinado de uma receita
// Chave: variável de ambiente SK (base64 de 64 bytes).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só para testes na linha de comandos
define('PK_AIIMAGE_SIGNING_KEY', getenv('SK'));
define('AI_ASSETS', rtrim($argv[3] ?? '.', '/') . '/');
const AI_ENTRY = 'pk_aiimage_agent.py';
const AI_PRODUCT = 'pk-aiimage-agent';
const AI_PKG_PRODUCT = 'pk-aiimage-package';
const AI_PKG_NAME = '/^[a-z][a-z0-9_]{1,39}$/';
function ai_err($c, $m) { fwrite(STDERR, $m . "\n"); exit(1); }
$src = file_get_contents($argv[1]);
if (!preg_match('/(function ai_keypair.*?)\nrequire_once/s', $src, $m)) ai_err(1, 'funções de assinatura não encontradas');
eval($m[1]);
if (!preg_match('/\n(\/\/ ── Executor genérico.*?)\nfunction ai_job_spec/s', $src, $m)) ai_err(1, 'bloco do executor não encontrado');
eval($m[1]);   // ai_plugin_spec (o manifesto dos pacotes leva runtime/esquema/recursos)
$out = ['pubkey' => ai_pubkey()];
switch ($argv[2]) {
    case 'raw':
        $manifest = stream_get_contents(STDIN);
        break;
    case 'bundle':
        echo json_encode(['bundle' => ai_bundle(ai_agent_files()), 'pubkey' => ai_pubkey()]);
        exit;
    case 'package':
        [$meta, $files] = ai_disk_package($argv[4]);
        $manifest = ai_build_package_manifest($meta, $files);
        $out['files'] = array_map('base64_encode', $files);
        break;
    case 'recipe':   // php sign_helper.php <api> recipe <assets> <receita.json> → verificações + manifesto como em recipe_publish
        $text = file_get_contents($argv[4]);
        $out['checks'] = ai_recipe_checks($text, null);
        $out['failed'] = ai_checks_failed($out['checks']);
        $manifest = ai_build_recipe_manifest(json_decode($text, true) ?: []);
        break;
    default:
        $files = ai_agent_files();
        $manifest = ai_build_manifest($files);   // a mesma função que release_create
        $out['names'] = array_keys($files);
}
$out += ['manifest' => $manifest, 'signature' => ai_sign($manifest), 'version' => json_decode($manifest, true)['version'] ?? ''];
echo json_encode($out);
