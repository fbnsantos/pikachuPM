<?php
// Assina com o código REAL de api/aiimage.php (ai_keypair/ai_sign/ai_build_manifest), sem BD.
// php sign_helper.php <api/aiimage.php> release <dir-com-ficheiros>   → manifesto como em release_create
// php sign_helper.php <api/aiimage.php> raw < texto                   → assina o texto tal como está
// Chave: variável de ambiente SK (base64 de 64 bytes).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só para testes na linha de comandos
define('PK_AIIMAGE_SIGNING_KEY', getenv('SK'));
const AI_ENTRY = 'pk_aiimage_agent.py';
const AI_PRODUCT = 'pk-aiimage-agent';
function ai_err($c, $m) { fwrite(STDERR, $m . "\n"); exit(1); }
$src = file_get_contents($argv[1]);
if (!preg_match('/(function ai_keypair.*?)\nrequire_once/s', $src, $m)) ai_err(1, 'funções de assinatura não encontradas');
eval($m[1]);
if ($argv[2] === 'raw') {
    $manifest = stream_get_contents(STDIN);
    $ver = json_decode($manifest, true)['version'] ?? '';
} else {
    $dir = $argv[3];
    $files = [];
    foreach (['pk_aiimage_agent.py', 'pk_aiimage_worker.py'] as $n) $files[$n] = file_get_contents("$dir/$n");
    $manifest = ai_build_manifest($files);   // a mesma função que release_create
    $ver = json_decode($manifest, true)['version'];
}
echo json_encode(['manifest' => $manifest, 'signature' => ai_sign($manifest), 'pubkey' => ai_pubkey(), 'version' => $ver]);
