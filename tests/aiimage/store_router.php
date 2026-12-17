<?php
// PK mínimo para tests/aiimage/test_store_e2e.py: serve agent_store (e acções de administração) com o código real de
// api/aiimage_store.php, sem MySQL (índice num ficheiro JSON). Uso: ST_DIR=<pasta> php -S 127.0.0.1:<porta> store_router.php
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_store.php';
$dir = getenv('ST_DIR');
$conf = json_decode((string)file_get_contents("$dir/pk.json"), true);

class FileRepo implements AiStRepo {
    public function __construct(private string $f) {}
    private function all(): array { return json_decode((string)@file_get_contents($this->f), true) ?: []; }
    public function obj(string $bucket, string $key): ?array { return $this->all()["$bucket/$key"] ?? null; }
    public function by_sha(string $sha): ?array { foreach ($this->all() as $r) if ($r['sha256'] === $sha) return $r; return null; }
    public function add(array $row): void {
        $fh = fopen($this->f . '.lock', 'c');
        flock($fh, LOCK_EX);
        $a = $this->all();
        $a["{$row['bucket']}/{$row['key']}"] = $a["{$row['bucket']}/{$row['key']}"] ?? $row;
        file_put_contents($this->f, json_encode($a));
        flock($fh, LOCK_UN);
    }
}
function out($d, int $code = 200) { http_response_code($code); header('Content-Type: application/json'); echo json_encode($d, JSON_UNESCAPED_SLASHES); exit; }
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$action = $_GET['action'] ?? '';
file_put_contents("$dir/pk.log", json_encode(['action' => $action, 'op' => $in['op'] ?? null, 'run_id' => $in['run_id'] ?? null]) . "\n", FILE_APPEND);
$cfg = ai_st_config($conf['cfg'], true);
if ($action === 'admin_test') out(ai_st_test($cfg, $conf['secret']));
if ($action === 'admin_buckets') out(ai_st_create_buckets($cfg, $conf['secret']));
if ($action === 'admin_usage') out(ai_st_usage($cfg, $conf['secret'], microtime(true) + 5));
if ($action !== 'agent_store') out(['error' => 'acção'], 404);
if (($_SERVER['HTTP_X_PK_AGENT_TOKEN'] ?? '') !== 'pka_test') out(['error' => 'token'], 401);
$levels = $conf['levels'][$in['run_id'] ?? ''] ?? $conf['levels'][''];
$r = ai_st_op(['repo' => new FileRepo("$dir/index.json"), 'cfg' => $cfg, 'secret' => $conf['secret'],
               'level' => fn($b) => $levels[$b] ?? 'none', 'actor' => ['user_id' => 1, 'server_id' => 1, 'run_id' => $in['run_id'] ?? null]],
              (string)($in['op'] ?? ''), $in);
if (isset($r['error'])) out(['error' => $r['error']], $r['code']);
out($r);
