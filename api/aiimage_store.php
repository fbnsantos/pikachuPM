<?php
// api/aiimage_store.php — armazenamento de objectos do AI Image numa única instância MinIO (S3) partilhada pelos
// servidores emparelhados. Funções puras (sem MySQL nem sessão) — usadas por api/aiimage.php e testadas por
// tests/aiimage/test_store.php e tests/aiimage/test_store_e2e.py (MinIO simulado).
//
// Princípios:
//   • As credenciais do MinIO ficam só no PK (secret cifrada). O browser nunca as vê; os agentes também não:
//     recebem URLs pré-assinados de curta duração, um por objecto/parte, com o checksum SHA-256 e o
//     "If-None-Match: *" assinados (o MinIO recusa conteúdo diferente do declarado e não substitui objectos).
//   • Os dados grandes vão directamente agente ↔ MinIO; o PK só assina e faz pedidos pequenos de controlo
//     (HEAD, iniciar/concluir multipart, cópia no servidor, listagens).
//   • ai-raw é imutável e endereçado por conteúdo: a chave é sha256/<aa>/<bb>/<sha256> (o mesmo conteúdo = o mesmo
//     objecto; duplicados não se enviam). Nos outros buckets as chaves são livres mas só se criam: uma chave
//     existente com outro conteúdo é recusada (409). O PK nunca apaga nem substitui objectos.
//   • Duplicados por SHA-256: no ai-raw pela própria chave; nos outros buckets, se o mesmo conteúdo já existir
//     noutro objecto, o PK faz uma cópia no servidor (CopyObject, ≤ 5 GiB) em vez de o agente o enviar.
//   • Disposição física: 5 buckets (ai-raw, …) ou, com "bucket" na configuração, um só bucket existente com 5 pastas
//     (<bucket>/[<pasta>/]ai-raw/…). O resto do PK, o índice, as permissões, os agentes e as refs "ai-raw/…" usam
//     sempre os nomes lógicos; a tradução para o bucket/chave físicos faz-se só aqui (ai_st_phys).

require_once __DIR__ . '/s3_lib.php';

const AI_ST_BUCKETS = [
    'ai-raw'         => 'Dados originais (imutáveis; chave = SHA-256 do conteúdo)',
    'ai-datasets'    => 'Manifestos e anotações dos datasets',
    'ai-derived'     => 'Thumbnails, embeddings e outros resultados derivados',
    'ai-models'      => 'Pesos dos modelos',
    'ai-experiments' => 'Resultados de experiências e treinos',
];
const AI_ST_LEVELS = ['none' => 0, 'read' => 1, 'write' => 2];
// Permissões por omissão (todos os utilizadores; administradores têm sempre escrita). Ajustáveis na página Storage.
const AI_ST_DEFAULT_PERMS = ['ai-raw' => 'read', 'ai-datasets' => 'read', 'ai-derived' => 'write', 'ai-models' => 'read', 'ai-experiments' => 'write'];
const AI_ST_MIN_PART = 5 << 20;          // mínimo do S3 para partes (excepto a última)
const AI_ST_MAX_PART = 5 << 30;
const AI_ST_MAX_PARTS = 10000;
const AI_ST_MAX_SIZE = 5 << 40;          // 5 TiB (máximo de um objecto S3)
const AI_ST_COPY_MAX = 5 << 30;          // CopyObject num só pedido
const AI_ST_URLS_PER_CALL = 200;         // URLs de partes por pedido do agente
const AI_ST_CFG_DEFAULTS = ['endpoint' => '', 'agent_endpoint' => '', 'region' => 'us-east-1', 'access_key' => '', 'path_style' => 1,
                            'verify_tls' => 1, 'part_mb' => 64, 'url_ttl' => 3600, 'cache_gb' => 50, 'cond_put' => 1,
                            'bucket' => '', 'prefix' => ''];

// ── configuração ──
function ai_st_config(?array $raw, bool $hasSecret = false): array {
    $c = AI_ST_CFG_DEFAULTS;
    foreach ((array)$raw as $k => $v) if (array_key_exists($k, $c)) $c[$k] = $v;
    foreach (['endpoint', 'agent_endpoint'] as $k) {
        $u = trim((string)$c[$k]);
        $c[$k] = preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+(/[A-Za-z0-9._~\-/]*)?$#', $u) ? rtrim($u, '/') : '';
    }
    $c['region'] = preg_match('/^[a-z0-9\-]{1,40}$/', (string)$c['region']) ? (string)$c['region'] : 'us-east-1';
    $c['access_key'] = preg_match('/^[\x21-\x7e]{1,128}$/', (string)$c['access_key']) ? (string)$c['access_key'] : '';
    foreach (['path_style', 'verify_tls', 'cond_put'] as $k) $c[$k] = empty($c[$k]) ? 0 : 1;
    $c['part_mb'] = max(8, min(512, (int)$c['part_mb']));
    $c['url_ttl'] = max(300, min(43200, (int)$c['url_ttl']));
    $c['cache_gb'] = max(0, min(100000, (int)$c['cache_gb']));
    $c['bucket'] = ai_st_bucket_name_ok($b = strtolower(trim((string)$c['bucket']))) ? $b : '';
    $c['prefix'] = ai_st_prefix_ok($p = trim(trim((string)$c['prefix']), '/')) ? $p : '';
    if ($c['bucket'] === '') $c['prefix'] = '';
    $c['has_secret'] = $hasSecret;
    $c['enabled'] = $c['endpoint'] !== '' && $c['access_key'] !== '' && $hasSecret;
    return $c;
}
// Nome de bucket S3 (3–63, minúsculas, dígitos, "." e "-"; não pode parecer um IP)
function ai_st_bucket_name_ok(string $b): bool {
    return preg_match('/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', $b) === 1 && !preg_match('/^\d+\.\d+\.\d+\.\d+$/', $b) && !str_contains($b, '..');
}
// Pasta base dentro do bucket ('' = raiz): segmentos simples, sem "." / ".." / "_pk"
function ai_st_prefix_ok(string $p): bool {
    if ($p === '') return true;
    if (strlen($p) > 200 || !preg_match('~^[A-Za-z0-9._\-]+(/[A-Za-z0-9._\-]+)*$~', $p)) return false;
    foreach (explode('/', $p) as $seg) if ($seg === '.' || $seg === '..') return false;
    return true;
}
// Cliente para s3_lib. $forAgents: assina para o endereço que os agentes usam (a assinatura inclui o host).
// pk_bucket/pk_prefix: disposição em pastas (vazio = um bucket por nome lógico).
function ai_st_client(array $cfg, string $secret, bool $forAgents = false): array {
    $b = (string)($cfg['bucket'] ?? '');
    return ['endpoint' => $forAgents && $cfg['agent_endpoint'] !== '' ? $cfg['agent_endpoint'] : $cfg['endpoint'], 'region' => $cfg['region'],
            'access_key' => $cfg['access_key'], 'secret' => $secret, 'path_style' => $cfg['path_style'], 'verify_tls' => $cfg['verify_tls'],
            'pk_bucket' => $b, 'pk_prefix' => $b !== '' && ($cfg['prefix'] ?? '') !== '' ? $cfg['prefix'] . '/' : ''];
}
// Bucket/chave lógicos → físicos. Com um só bucket: [<bucket>, '<pasta>/<bucket lógico>/<chave>'].
function ai_st_phys(array $c, string $b, string $k = ''): array {
    if (($c['pk_bucket'] ?? '') === '') return [$b, $k];
    return [$c['pk_bucket'], $c['pk_prefix'] . $b . '/' . $k];
}
// Onde ficam os dados, para mostrar ("ai-raw" ou "lab/pk/ai-raw/")
function ai_st_where(array $cfg, string $b): string {
    return ($cfg['bucket'] ?? '') === '' ? $b : $cfg['bucket'] . '/' . (($cfg['prefix'] ?? '') !== '' ? $cfg['prefix'] . '/' : '') . $b . '/';
}
// Pedidos a objectos (chave não vazia) com nomes lógicos
function ai_st_s3(array $c, string $method, string $b, string $k, array $q = [], array $opt = []): array {
    [$pb, $pk] = ai_st_phys($c, $b, $k);
    if (isset($opt['headers']['x-amz-copy-source'])) {   // "/<bucket lógico>/<chave codificada>"
        [$sb, $sk] = explode('/', ltrim($opt['headers']['x-amz-copy-source'], '/'), 2);
        [$psb, $psk] = ai_st_phys($c, $sb, rawurldecode($sk));
        $opt['headers']['x-amz-copy-source'] = '/' . $psb . '/' . s3_uri_encode($psk, false);
    }
    return s3_request($c, $method, $pb, $pk, $q, $opt);
}
function ai_st_presign(array $c, string $method, string $b, string $k, int $ttl, array $q = [], ?int $now = null): string {
    [$pb, $pk] = ai_st_phys($c, $b, $k);
    return s3_presign($c, $method, $pb, $pk, $ttl, $q, $now);
}
function ai_st_presign_h(array $c, string $method, string $b, string $k, int $ttl, array $q, array $h, ?int $now = null): array {
    [$pb, $pk] = ai_st_phys($c, $b, $k);
    return s3_presign_h($c, $method, $pb, $pk, $ttl, $q, $h, $now);
}
// ListObjectsV2 num bucket lógico → [resposta, s3_parse_list com chaves e pastas lógicas (sem a pasta base) ou null]
function ai_st_list(array $c, string $b, array $q, int $timeout = 30): array {
    [$pb, $base] = ai_st_phys($c, $b, '');
    if ($base !== '') $q['prefix'] = $base . ($q['prefix'] ?? '');
    $r = s3_request($c, 'GET', $pb, '', $q, ['timeout' => $timeout]);
    if ($r['status'] !== 200) return [$r, null];
    $l = s3_parse_list($r['body']);
    if ($base !== '') {
        $cut = fn($k) => str_starts_with($k, $base) ? substr($k, strlen($base)) : null;
        $l['files'] = array_values(array_filter(array_map(function ($f) use ($cut) { $k = $cut($f['key']); return $k === null || $k === '' ? null : ['key' => $k] + $f; }, $l['files'])));
        $l['folders'] = array_values(array_filter(array_map($cut, $l['folders']), fn($f) => $f !== null && $f !== ''));
    }
    return [$r, $l];
}

// ── chaves e conteúdo ──
function ai_st_sha_ok($s): bool { return is_string($s) && preg_match('/^[0-9a-f]{64}$/', $s) === 1; }
function ai_st_b64($hex): string { return base64_encode(hex2bin($hex)); }
function ai_st_b64_ok($s): bool { return is_string($s) && preg_match('~^[A-Za-z0-9+/]{43}=$~', $s) === 1; }
function ai_st_cas_key(string $sha): string { return 'sha256/' . substr($sha, 0, 2) . '/' . substr($sha, 2, 2) . '/' . $sha; }
function ai_st_bucket_ok($b): bool { return is_string($b) && isset(AI_ST_BUCKETS[$b]); }
// null = chave válida; senão o motivo
function ai_st_key_problem(string $bucket, string $key): ?string {
    if (!ai_st_bucket_ok($bucket)) return 'bucket desconhecido (só ' . implode(', ', array_keys(AI_ST_BUCKETS)) . ')';
    if ($key === '' || strlen($key) > 900) return 'chave vazia ou longa demais';
    if (preg_match('/[\x00-\x1f\x7f\\\\]/', $key) || $key[0] === '/' || substr($key, -1) === '/') return 'chave com caracteres de controlo, "\\" ou "/" no início/fim';
    foreach (explode('/', $key) as $seg) if ($seg === '' || $seg === '.' || $seg === '..') return 'chave com segmentos vazios, "." ou ".."';
    if (!mb_check_encoding($key, 'UTF-8')) return 'chave não é UTF-8';
    if ($bucket === 'ai-raw' && !preg_match('~^sha256/([0-9a-f]{2})/([0-9a-f]{2})/(\1\2[0-9a-f]{60})$~', $key)) return 'no ai-raw a chave é sempre sha256/<aa>/<bb>/<sha256> (dados originais endereçados pelo conteúdo)';
    if (str_starts_with($key, '_pk/')) return 'o prefixo _pk/ é reservado ao PK';
    return null;
}
// "bucket/chave" → [bucket, chave] (chave pode ser '' ou um prefixo terminado em /)
function ai_st_split_ref(string $ref): ?array {
    $ref = ltrim(trim($ref), '/');
    $i = strpos($ref, '/');
    $b = $i === false ? $ref : substr($ref, 0, $i);
    return ai_st_bucket_ok($b) ? [$b, $i === false ? '' : substr($ref, $i + 1)] : null;
}

// ── permissões ──
// $rules: [['user_id' => 0 (todos) | id, 'bucket' => nome | '*', 'level' => none|read|write], …]
function ai_st_level(array $rules, int $uid, bool $admin, string $bucket): string {
    if ($admin) return 'write';
    $best = [];
    foreach ($rules as $r) {
        $u = (int)($r['user_id'] ?? -1);
        $b = (string)($r['bucket'] ?? '');
        if (($u !== 0 && $u !== $uid) || ($b !== '*' && $b !== $bucket) || !isset(AI_ST_LEVELS[$r['level'] ?? ''])) continue;
        $rank = ($u === $uid && $uid !== 0 ? 2 : 0) + ($b === $bucket ? 1 : 0);   // utilizador > todos; bucket > '*'
        if (!isset($best[$rank])) $best[$rank] = $r['level'];
    }
    krsort($best);
    return $best ? reset($best) : (AI_ST_DEFAULT_PERMS[$bucket] ?? 'none');
}
function ai_st_can(string $have, string $need): bool { return (AI_ST_LEVELS[$have] ?? 0) >= (AI_ST_LEVELS[$need] ?? 9); }

// ── partes ──
// Tamanho da parte proposto pelo agente (ou a configuração) ajustado aos limites do S3: ≥ 5 MiB e ≤ 10 000 partes.
function ai_st_part_size(int $size, int $want): int {
    $p = max(AI_ST_MIN_PART, min(AI_ST_MAX_PART, $want));
    if ($size > $p * AI_ST_MAX_PARTS) $p = (int)ceil($size / AI_ST_MAX_PARTS / 1048576) * 1048576;
    return $p;
}
function ai_st_part_count(int $size, int $part): int { return max(1, (int)ceil($size / $part)); }
function ai_st_complete_xml(array $parts): string {
    $x = '<CompleteMultipartUpload>';
    foreach ($parts as $p) $x .= '<Part><PartNumber>' . (int)$p['n'] . '</PartNumber><ETag>' . htmlspecialchars('"' . trim((string)$p['etag'], '"') . '"', ENT_XML1)
        . '</ETag><ChecksumSHA256>' . htmlspecialchars((string)$p['sha'], ENT_XML1) . '</ChecksumSHA256></Part>';
    return $x . '</CompleteMultipartUpload>';
}
// Metadados gravados com o objecto (o SHA-256 do conteúdo inteiro e o nome original)
function ai_st_meta_headers(string $sha, string $name, string $ctype = ''): array {
    $h = ['x-amz-meta-sha256' => $sha];
    if ($name !== '') $h['x-amz-meta-name'] = rawurlencode(mb_substr($name, 0, 200));
    if ($ctype !== '' && preg_match('~^[\w.+\-]+/[\w.+\-]+$~', $ctype)) $h['content-type'] = $ctype;
    return $h;
}

// ── tickets (estado de um envio, assinado pelo PK; o agente guarda-o para retomar) ──
function ai_st_ticket(string $key, array $data): string {
    $p = rtrim(strtr(base64_encode(json_encode($data, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    return $p . '.' . hash_hmac('sha256', $p, $key);
}
function ai_st_ticket_read(string $key, $t, ?int $now = null): ?array {
    if (!is_string($t) || !preg_match('/^([A-Za-z0-9_\-]{10,4000})\.([0-9a-f]{64})$/', $t, $m)) return null;
    if (!hash_equals(hash_hmac('sha256', $m[1], $key), $m[2])) return null;
    $d = json_decode(base64_decode(strtr($m[1], '-_', '+/')), true);
    return is_array($d) && (int)($d['exp'] ?? 0) >= ($now ?? time()) ? $d : null;
}
function ai_st_ticket_key(string $secret): string { return hash('sha256', 'pk-aiimage-store-ticket|' . $secret); }

// ── índice (MySQL em produção; em memória nos testes) ──
interface AiStRepo {
    public function obj(string $bucket, string $key): ?array;          // ['sha256', 'size', …]
    public function by_sha(string $sha): ?array;                       // um objecto qualquer com este conteúdo
    public function add(array $row): void;                             // bucket, key, sha256, size, name, ctype, user_id, server_id, run_id
}

function ai_st_fail(int $code, string $msg): array { return ['error' => $msg, 'code' => $code]; }

// Estado de um objecto no MinIO (HEAD) → null se não existe; ['sha256' (dos metadados ou null), 'size'] ou erro
function ai_st_head(array $cpk, string $bucket, string $key): ?array {
    $r = ai_st_s3($cpk, 'HEAD', $bucket, $key, [], ['timeout' => 20]);
    if ($r['status'] === 404) return null;
    if ($r['status'] !== 200) return ai_st_fail(502, s3_error_msg($r));
    $sha = strtolower((string)($r['headers']['x-amz-meta-sha256'] ?? ''));
    return ['sha256' => ai_st_sha_ok($sha) ? $sha : null, 'size' => (int)($r['headers']['content-length'] ?? -1),
            'name' => rawurldecode((string)($r['headers']['x-amz-meta-name'] ?? ''))];
}

/**
 * Operação pedida por um agente (directamente ou pelo monitor de uma tarefa).
 * $S = ['repo' => AiStRepo, 'cfg' => ai_st_config, 'secret' => …, 'level' => fn(bucket): none|read|write,
 *       'actor' => ['user_id', 'server_id', 'run_id'], 'now' => time()]
 * Ops: put (iniciar envio: duplicado → exists/copied; senão URL único ou multipart), parts (mais URLs de partes),
 *      done (concluir e verificar), get (URL de leitura + SHA-256 esperado), stat, list (≤ 1000 por página), health.
 */
function ai_st_op(array $S, string $op, array $in): array {
    $cfg = $S['cfg'];
    if (!$cfg['enabled']) return ai_st_fail(503, 'O armazenamento MinIO do AI Image não está configurado no PK');
    $now = $S['now'] ?? time();
    $cpk = ai_st_client($cfg, $S['secret']);
    $cag = ai_st_client($cfg, $S['secret'], true);
    $tk = ai_st_ticket_key($S['secret']);
    $R = $S['repo'];
    $ttl = $cfg['url_ttl'];
    $need = function (string $b, string $lvl) use ($S): ?array {
        $have = ($S['level'])($b);
        return ai_st_can($have, $lvl) ? null : ai_st_fail(403, "sem permissão de " . ($lvl === 'write' ? 'escrita' : 'leitura') . " em $b");
    };
    $index = function (string $b, string $k, string $sha, int $size, string $name, string $ctype) use ($R, $S) {
        $R->add(['bucket' => $b, 'key' => $k, 'sha256' => $sha, 'size' => $size, 'name' => $name, 'ctype' => $ctype,
                 'user_id' => $S['actor']['user_id'] ?? null, 'server_id' => $S['actor']['server_id'] ?? null, 'run_id' => $S['actor']['run_id'] ?? null]);
    };

    if ($op === 'health') {
        $u = $cag['endpoint'];
        return ['health' => $u . '/minio/health/live', 'endpoint' => $u, 'part_mb' => $cfg['part_mb'], 'cache_gb' => $cfg['cache_gb']];
    }

    if ($op === 'put') {
        $b = (string)($in['bucket'] ?? '');
        $sha = strtolower((string)($in['sha256'] ?? ''));
        $size = is_int($in['size'] ?? null) ? $in['size'] : -1;
        if (!ai_st_sha_ok($sha) || $size < 0 || $size > AI_ST_MAX_SIZE) return ai_st_fail(400, 'sha256/size inválidos');
        $key = ($b === 'ai-raw' && empty($in['key'])) ? ai_st_cas_key($sha) : (string)($in['key'] ?? '');
        if ($p = ai_st_key_problem($b, $key)) return ai_st_fail(400, $p);
        if ($b === 'ai-raw' && $key !== ai_st_cas_key($sha)) return ai_st_fail(400, 'no ai-raw a chave tem de ser a do conteúdo: ' . ai_st_cas_key($sha));
        if ($e = $need($b, 'write')) return $e;
        $name = mb_substr((string)($in['name'] ?? ''), 0, 200);
        $ctype = (string)($in['content_type'] ?? '');
        // já existe esta chave?
        $have = $R->obj($b, $key);
        if (!$have) {
            $h = ai_st_head($cpk, $b, $key);
            if (isset($h['error'])) return $h;
            if ($h) {
                if ($h['sha256'] === $sha && $h['size'] === $size) $index($b, $key, $sha, $size, $h['name'], '');
                $have = $h + ['size' => $h['size']];
            }
        }
        if ($have) {
            if (($have['sha256'] ?? null) === $sha && (int)$have['size'] === $size) return ['status' => 'exists', 'bucket' => $b, 'key' => $key, 'size' => $size, 'sha256' => $sha];
            return ai_st_fail(409, "$b/$key já existe com outro conteúdo — os objectos não se substituem (usa outra chave)");
        }
        // o mesmo conteúdo noutro objecto → cópia no servidor (sem transferir os dados)
        $src = $R->by_sha($sha);
        if ($src && (int)$src['size'] === $size && $size <= AI_ST_COPY_MAX && !($src['bucket'] === $b && $src['key'] === $key)) {
            $hd = ['x-amz-copy-source' => '/' . $src['bucket'] . '/' . s3_uri_encode($src['key'], false), 'x-amz-metadata-directive' => 'REPLACE']
                + ai_st_meta_headers($sha, $name, $ctype);
            $r = ai_st_s3($cpk, 'PUT', $b, $key, [], ['headers' => $hd, 'timeout' => 600]);
            if ($r['status'] === 200 && !preg_match('~<Error>~', $r['body'])) {
                $h = ai_st_head($cpk, $b, $key);
                if (is_array($h) && !isset($h['error']) && $h['size'] === $size) {
                    $index($b, $key, $sha, $size, $name, $ctype);
                    return ['status' => 'copied', 'bucket' => $b, 'key' => $key, 'size' => $size, 'sha256' => $sha, 'from' => $src['bucket'] . '/' . $src['key']];
                }
            }
            // a cópia falhou (ex.: o original já não existe): segue com o envio normal
        }
        $part = ai_st_part_size($size, is_int($in['part_size'] ?? null) ? $in['part_size'] : $cfg['part_mb'] << 20);
        $meta = ai_st_meta_headers($sha, $name, $ctype);
        $cond = $cfg['cond_put'] ? ['if-none-match' => '*'] : [];
        if ($size <= $part) {
            [$url, $hdr] = ai_st_presign_h($cag, 'PUT', $b, $key, $ttl, [], $meta + $cond + ['x-amz-checksum-sha256' => ai_st_b64($sha)], $now);
            $t = ai_st_ticket($tk, ['m' => 's', 'b' => $b, 'k' => $key, 's' => $sha, 'z' => $size, 'n' => $name, 'c' => $ctype, 'exp' => $now + 86400]);
            return ['status' => 'upload', 'mode' => 'single', 'bucket' => $b, 'key' => $key, 'url' => $url, 'headers' => $hdr, 'ticket' => $t];
        }
        if ($part !== ($in['part_size'] ?? null)) return ['status' => 'part_size', 'part_size' => $part];   // o agente recalcula os SHA-256 das partes
        $r = ai_st_s3($cpk, 'POST', $b, $key, ['uploads' => ''], ['headers' => $meta + ['x-amz-checksum-algorithm' => 'SHA256'], 'timeout' => 30]);
        $x = $r['status'] === 200 ? s3_xml($r['body']) : null;
        $uid = $x ? (string)$x->UploadId : '';
        if ($uid === '') return ai_st_fail(502, 'iniciar o envio multipart falhou: ' . s3_error_msg($r));
        $t = ai_st_ticket($tk, ['m' => 'm', 'b' => $b, 'k' => $key, 's' => $sha, 'z' => $size, 'p' => $part, 'u' => $uid, 'n' => $name, 'c' => $ctype, 'exp' => $now + 7 * 86400]);
        $out = ['status' => 'upload', 'mode' => 'multipart', 'bucket' => $b, 'key' => $key, 'part_size' => $part,
                'parts' => ai_st_part_count($size, $part), 'ticket' => $t];
        if (!empty($in['part_sha'])) {
            $u = ai_st_op($S, 'parts', ['ticket' => $t, 'part_sha' => $in['part_sha']]);
            if (isset($u['error'])) return $u;
            $out['urls'] = $u['urls'];
        }
        return $out;
    }

    if ($op === 'parts') {   // {ticket, part_sha: {"1": b64, …}} (≤ 200) → URLs com o checksum de cada parte assinado
        $t = ai_st_ticket_read($tk, $in['ticket'] ?? null, $now);
        if (!$t || $t['m'] !== 'm') return ai_st_fail(400, 'ticket inválido ou expirado');
        if ($e = $need($t['b'], 'write')) return $e;
        $n = ai_st_part_count($t['z'], $t['p']);
        $urls = [];
        foreach (array_slice((array)($in['part_sha'] ?? []), 0, AI_ST_URLS_PER_CALL, true) as $i => $b64) {
            $i = (int)$i;
            if ($i < 1 || $i > $n || !ai_st_b64_ok($b64)) return ai_st_fail(400, "parte $i inválida");
            [$url, $hdr] = ai_st_presign_h($cag, 'PUT', $t['b'], $t['k'], $ttl, ['partNumber' => (string)$i, 'uploadId' => $t['u']], ['x-amz-checksum-sha256' => $b64], $now);
            $urls[(string)$i] = ['url' => $url, 'headers' => $hdr];
        }
        return ['urls' => $urls];
    }

    if ($op === 'done') {   // {ticket, parts: [{n, etag, sha}]} → concluir (multipart) e verificar tamanho + SHA-256 nos metadados
        $t = ai_st_ticket_read($tk, $in['ticket'] ?? null, $now);
        if (!$t) return ai_st_fail(400, 'ticket inválido ou expirado');
        if ($e = $need($t['b'], 'write')) return $e;
        if ($t['m'] === 'm') {
            $parts = [];
            $n = ai_st_part_count($t['z'], $t['p']);
            foreach ((array)($in['parts'] ?? []) as $p) {
                if (!is_array($p) || !is_int($p['n'] ?? null) || !preg_match('/^"?[0-9a-fA-F\-]{1,80}"?$/', (string)($p['etag'] ?? '')) || !ai_st_b64_ok($p['sha'] ?? null)) return ai_st_fail(400, 'lista de partes inválida');
                $parts[$p['n']] = $p;
            }
            ksort($parts);
            if (array_keys($parts) !== range(1, $n)) return ai_st_fail(400, "faltam partes (esperadas $n)");
            $r = ai_st_s3($cpk, 'POST', $t['b'], $t['k'], ['uploadId' => $t['u']], ['body' => ai_st_complete_xml(array_values($parts)), 'headers' => ['content-type' => 'application/xml'], 'timeout' => 600]);
            if ($r['status'] !== 200 || preg_match('~<Error>~', $r['body'])) {
                $h = ai_st_head($cpk, $t['b'], $t['k']);   // pedido repetido (a resposta anterior perdeu-se)?
                if (!is_array($h) || isset($h['error']) || $h['sha256'] !== $t['s']) return ai_st_fail(502, 'concluir o envio falhou: ' . s3_error_msg($r));
            }
        }
        $h = ai_st_head($cpk, $t['b'], $t['k']);
        if (!is_array($h) || isset($h['error'])) return ai_st_fail(502, 'o objecto não ficou no MinIO' . (isset($h['error']) ? ': ' . $h['error'] : ''));
        if ($h['size'] !== $t['z'] || $h['sha256'] !== $t['s']) return ai_st_fail(502, "verificação falhou: o MinIO tem {$h['size']} bytes / sha256 " . ($h['sha256'] ?? '?') . " (esperado {$t['z']} / {$t['s']})");
        $index($t['b'], $t['k'], $t['s'], $t['z'], $t['n'], $t['c']);
        return ['status' => 'stored', 'bucket' => $t['b'], 'key' => $t['k'], 'size' => $t['z'], 'sha256' => $t['s']];
    }

    if ($op === 'get' || $op === 'stat') {   // {bucket, key} ou {sha256} (procura no índice; no ai-raw pela chave do conteúdo)
        $b = (string)($in['bucket'] ?? '');
        $key = (string)($in['key'] ?? '');
        if ($key === '' && ai_st_sha_ok($in['sha256'] ?? null)) {
            if ($b === '' || $b === 'ai-raw') { $b = 'ai-raw'; $key = ai_st_cas_key($in['sha256']); }
            else { $o = $R->by_sha($in['sha256']); if (!$o) return ai_st_fail(404, 'conteúdo desconhecido'); [$b, $key] = [$o['bucket'], $o['key']]; }
        }
        if ($p = ai_st_key_problem($b, $key)) return ai_st_fail(400, $p);
        if ($e = $need($b, 'read')) return $e;
        $o = $R->obj($b, $key);
        if (!$o) {
            $h = ai_st_head($cpk, $b, $key);
            if (isset($h['error'])) return $h;
            if (!$h) return ai_st_fail(404, "$b/$key não existe");
            $o = $h;
            if ($h['sha256']) $index($b, $key, $h['sha256'], $h['size'], $h['name'], '');
        }
        $out = ['bucket' => $b, 'key' => $key, 'size' => (int)$o['size'], 'sha256' => $o['sha256'] ?? null];
        if ($op === 'get') $out['url'] = ai_st_presign($cag, 'GET', $b, $key, $ttl, [], $now);
        return $out;
    }

    if ($op === 'list') {   // {bucket, prefix, token} → objectos (até 1000) sem pastas
        $b = (string)($in['bucket'] ?? '');
        $pre = (string)($in['prefix'] ?? '');
        if (!ai_st_bucket_ok($b) || strlen($pre) > 900 || preg_match('/[\x00-\x1f]/', $pre)) return ai_st_fail(400, 'bucket/prefixo inválidos');
        if ($e = $need($b, 'read')) return $e;
        $q = ['list-type' => '2', 'max-keys' => '1000'] + ($pre !== '' ? ['prefix' => $pre] : []) + (!empty($in['token']) ? ['continuation-token' => (string)$in['token']] : []);
        [$r, $l] = ai_st_list($cpk, $b, $q);
        if (!$l) return ai_st_fail(502, s3_error_msg($r));
        return ['objects' => array_values(array_filter(array_map(fn($f) => ['key' => $f['key'], 'size' => $f['size']], $l['files']), fn($f) => !str_starts_with($f['key'], '_pk/'))),
                'next' => $l['truncated'] ? $l['next'] : null];
    }
    return ai_st_fail(400, 'operação desconhecida');
}

// ── administração (página Storage) ──
// Teste de conectividade: credenciais (ListBuckets), cada bucket (HEAD), escrita condicional, versões do ai-raw, API de administração
function ai_st_test(array $cfg, string $secret): array {
    $c = ai_st_client($cfg, $secret);
    $one = $c['pk_bucket'] !== '';
    $t0 = microtime(true);
    $out = ['ok' => false, 'steps' => [], 'layout' => $one ? 'folders' : 'buckets'];
    $step = function ($id, $ok, $msg) use (&$out) { $out['steps'][] = ['id' => $id, 'ok' => $ok, 'msg' => $msg]; return $ok; };
    if ($one) {   // um só bucket: basta poder listar a pasta base (ListBuckets e HEAD do bucket podem estar vedados)
        [$r] = ai_st_list($c, 'ai-raw', ['list-type' => '2', 'max-keys' => '1'], 15);
        $ms = (int)round((microtime(true) - $t0) * 1000);
        $where = $c['pk_bucket'] . '/' . $c['pk_prefix'];
        if (!$step('auth', $r['status'] === 200, $r['status'] === 200 ? "ligação e credenciais ok ($ms ms)"
            : s3_error_msg($r) . ($r['status'] === 404 ? " — o bucket {$c['pk_bucket']} não existe" : ($r['status'] === 403 ? " — a access key não pode listar $where" : '')))) return $out;
        $step('buckets', true, "um só bucket: pastas " . implode(', ', array_map(fn($b) => $where . $b . '/', array_keys(AI_ST_BUCKETS))) . ' (criam-se com o primeiro ficheiro)');
        $missing = [];
    } else {
        $r = s3_request($c, 'GET', '', '', [], ['timeout' => 15]);
        $ms = (int)round((microtime(true) - $t0) * 1000);
        if (!$step('auth', $r['status'] === 200, $r['status'] === 200 ? "ligação e credenciais ok ($ms ms)" : s3_error_msg($r))) return $out;
        $names = array_column(s3_parse_buckets($r['body']), 'name');
        $missing = array_values(array_diff(array_keys(AI_ST_BUCKETS), $names));
        $step('buckets', !$missing, $missing ? 'em falta: ' . implode(', ', $missing) . ' (botão "Criar buckets em falta" — ou, se só podes usar um bucket existente, indica-o em "Bucket único")' : 'os 5 buckets existem');
    }
    if (!in_array('ai-experiments', $missing, true)) {
        $hd = ['if-none-match' => '*', 'x-amz-checksum-sha256' => ai_st_b64(hash('sha256', 'pk'))];
        $w1 = ai_st_s3($c, 'PUT', 'ai-experiments', '_pk/probe', [], ['body' => 'pk', 'headers' => $hd]);
        $w2 = $w1['status'] === 200 || $w1['status'] === 412 ? ai_st_s3($c, 'PUT', 'ai-experiments', '_pk/probe', [], ['body' => 'pk', 'headers' => $hd]) : $w1;
        if ($w1['status'] !== 200 && $w1['status'] !== 412) $step('write', false, 'escrita: ' . s3_error_msg($w1));
        else $step('write', true, $w2['status'] === 412 ? 'escrita ok; "If-None-Match" respeitado (o MinIO não substitui objectos)'
                                                         : 'escrita ok; ATENÇÃO: este MinIO ignora "If-None-Match" — a protecção contra substituição fica só no PK (versões no ai-raw)');
        $out['cond_put'] = $w2['status'] === 412;
    }
    if (!in_array('ai-raw', $missing, true)) {
        $vb = $one ? $c['pk_bucket'] : 'ai-raw';
        $v = s3_request($c, 'GET', $vb, '', ['versioning' => ''], ['timeout' => 15]);
        $on = $v['status'] === 200 && str_contains($v['body'], '<Status>Enabled</Status>');
        $step('versioning', $on, $on ? "$vb com versões activas (nada se perde mesmo com acesso directo ao MinIO)"
            : "$vb sem versões activas" . ($v['status'] === 403 ? ' (a access key não pode consultar as versões — pede-o ao administrador do MinIO)' : ' (o botão "Criar buckets em falta" tenta activá-las)'));
    }
    $a = ai_st_admin($cfg, $secret, 'info');
    $step('admin', isset($a['json']), isset($a['json']) ? 'API de administração do MinIO acessível (capacidade dos discos)' : 'sem API de administração (' . ($a['error'] ?? '?') . ') — capacidade calculada pelas listagens');
    $out['ok'] = !array_filter($out['steps'], fn($s) => !$s['ok'] && in_array($s['id'], ['auth', 'buckets', 'write'], true));
    return $out;
}
// Cria os buckets em falta; activa versões no ai-raw; regra de ciclo de vida que limpa envios multipart abandonados
// (não apaga objectos). Nunca apaga nem esvazia buckets.
function ai_st_create_buckets(array $cfg, string $secret): array {
    $c = ai_st_client($cfg, $secret);
    $out = [];
    $lcx = fn(string $pre) => '<LifecycleConfiguration><Rule><ID>pk-abort-incomplete-multipart</ID><Status>Enabled</Status><Filter><Prefix>' . htmlspecialchars($pre, ENT_XML1) . '</Prefix></Filter>'
        . '<AbortIncompleteMultipartUpload><DaysAfterInitiation>7</DaysAfterInitiation></AbortIncompleteMultipartUpload></Rule></LifecycleConfiguration>';
    $one = $c['pk_bucket'] !== '';
    foreach ($one ? [$c['pk_bucket']] : array_keys(AI_ST_BUCKETS) as $b) {
        $h = s3_request($c, 'HEAD', $b, '', [], ['timeout' => 15]);
        $msg = [];
        if ($h['status'] === 404) {
            $body = $c['region'] !== 'us-east-1' ? '<CreateBucketConfiguration><LocationConstraint>' . $c['region'] . '</LocationConstraint></CreateBucketConfiguration>' : '';
            $r = s3_request($c, 'PUT', $b, '', [], ['body' => $body, 'timeout' => 30]);
            if ($r['status'] !== 200) { $out[$b] = ['ok' => false, 'msg' => 'criar: ' . s3_error_msg($r)]; continue; }
            $msg[] = 'criado';
        } elseif ($h['status'] === 403 && $one) $msg[] = 'existe (sem permissão para o consultar — normal numa access key limitada a pastas)';
        elseif ($h['status'] !== 200) { $out[$b] = ['ok' => false, 'msg' => s3_error_msg($h)]; continue; }
        else $msg[] = 'já existia';
        if ($b === 'ai-raw' || $one) {   // num bucket partilhado, as versões valem para o bucket inteiro (não apaga nada)
            $r = s3_request($c, 'PUT', $b, '', ['versioning' => ''], ['body' => '<VersioningConfiguration><Status>Enabled</Status></VersioningConfiguration>', 'timeout' => 15]);
            $msg[] = $r['status'] === 200 ? 'versões activas' : 'versões: ' . s3_error_msg($r);
        }
        if ($one) {   // não substitui regras de ciclo de vida que o bucket já tenha
            $g = s3_request($c, 'GET', $b, '', ['lifecycle' => ''], ['timeout' => 15]);
            if ($g['status'] === 200) { $msg[] = 'o bucket já tem regras de ciclo de vida (não alteradas)'; $out[$b] = ['ok' => true, 'msg' => implode('; ', $msg)]; continue; }
        }
        $lc = $lcx($one ? $c['pk_prefix'] : '');
        $r = s3_request($c, 'PUT', $b, '', ['lifecycle' => ''], ['body' => $lc, 'headers' => ['content-md5' => base64_encode(md5($lc, true))], 'timeout' => 15]);
        $msg[] = $r['status'] === 200 ? 'envios abandonados limpos ao fim de 7 dias' : 'ciclo de vida: ' . s3_error_msg($r);
        $out[$b] = ['ok' => true, 'msg' => implode('; ', $msg)];
    }
    if ($one) $out[$c['pk_bucket']]['msg'] .= '; as pastas ' . implode(', ', array_keys(AI_ST_BUCKETS)) . ' criam-se com o primeiro ficheiro';
    return $out;
}
// API de administração do MinIO (madmin, JSON simples): info (discos) e datausageinfo (uso por bucket)
function ai_st_admin(array $cfg, string $secret, string $what): array {
    $c = ai_st_client($cfg, $secret);
    $c['path_style'] = 1;
    $r = s3_request($c, 'GET', 'minio', 'admin/v3/' . $what, [], ['timeout' => 20]);
    $j = $r['status'] === 200 ? json_decode($r['body'], true) : null;
    return is_array($j) ? ['json' => $j] : ['error' => $r['error'] ?: ('HTTP ' . $r['status'] . ($r['status'] === 403 ? ' — a access key não tem permissões de administração' : ''))];
}
// Capacidade (discos do MinIO) e uso por bucket. Sem API de administração: soma das listagens (com prazo).
function ai_st_usage(array $cfg, string $secret, float $deadline): array {
    $out = ['disks' => null, 'buckets' => [], 'source' => 'admin', 'partial' => false];
    $i = ai_st_admin($cfg, $secret, 'info');
    if (isset($i['json'])) {
        $tot = $free = $used = 0; $n = $off = 0;
        foreach ((array)($i['json']['servers'] ?? []) as $s) foreach ((array)($s['drives'] ?? $s['disks'] ?? []) as $d) {
            $n++;
            if (($d['state'] ?? 'ok') !== 'ok') $off++;
            $tot += (int)($d['totalspace'] ?? 0); $free += (int)($d['availspace'] ?? 0); $used += (int)($d['usedspace'] ?? 0);
        }
        $out['disks'] = ['count' => $n, 'offline' => $off, 'total' => $tot, 'free' => $free, 'used' => $used,
                         'note' => 'espaço bruto dos discos (com erasure coding a capacidade útil é menor)'];
    }
    $u = ai_st_admin($cfg, $secret, 'datausageinfo');
    $bu = isset($u['json']) ? (array)($u['json']['bucketsUsageInfo'] ?? $u['json']['bucketsUsage'] ?? []) : null;
    $c = ai_st_client($cfg, $secret);
    foreach (array_keys(AI_ST_BUCKETS) as $b) {
        if ($c['pk_bucket'] === '' && $bu !== null && isset($bu[$b])) { $out['buckets'][$b] = ['bytes' => (int)($bu[$b]['size'] ?? 0), 'objects' => (int)($bu[$b]['objectsCount'] ?? 0), 'source' => 'admin']; continue; }
        $out['source'] = 'list';
        [$pb, $pp] = ai_st_phys($c, $b, '');
        $x = s3_bucket_usage($c, $pb, $pp, $deadline);
        $out['buckets'][$b] = ['bytes' => $x['bytes'], 'objects' => $x['objects'], 'source' => 'list', 'partial' => $x['partial'], 'error' => $x['error']];
        if ($x['partial']) $out['partial'] = true;
    }
    if (isset($u['json']['lastUpdate'])) $out['updated'] = (string)$u['json']['lastUpdate'];
    return $out;
}

// Entradas/resultados de tarefas que apontam para os buckets do AI Image (kind s3, "bucket/chave" ou "bucket/prefixo/").
// Entradas: leitura. Resultados: escrita, nunca no ai-raw (os dados originais entram só pelo carregamento explícito);
// o prefixo pode ter {uuid} e {run_id} (substituídos pelo agente) para cada execução escrever em chaves novas.
function ai_st_refs_problem(array $inputs, array $outputs, callable $level): ?string {
    foreach ([['Entradas', $inputs, 'read'], ['Resultados', $outputs, 'write']] as [$what, $refs, $lvl]) {
        foreach ($refs as $i => $r) {
            if (($r['kind'] ?? '') !== 's3') continue;
            $sp = ai_st_split_ref((string)$r['ref']);
            if (!$sp) continue;   // outro bucket S3 (fora do AI Image)
            [$b, $k] = $sp;
            $n = "$what #" . ($i + 1);
            if ($lvl === 'write' && $b === 'ai-raw') return "$n: os resultados não podem ir para o ai-raw (dados originais, imutáveis) — usa ai-derived ou ai-experiments";
            if ($k !== '') {
                if ($b === 'ai-raw') {   // um objecto (chave do conteúdo) ou um prefixo dela
                    if (!preg_match('~^sha256(/[0-9a-f]{2}(/[0-9a-f]{2}(/[0-9a-f]{64})?)?)?/?$~', $k)) return "$n: no ai-raw usa sha256/<aa>/<bb>/<sha256> (ou um prefixo)";
                } elseif ($p = ai_st_key_problem($b, rtrim(str_replace(['{uuid}', '{run_id}'], ['u', 'r'], $k), '/'))) return "$n: $p";
            }
            if (!ai_st_can($level($b), $lvl)) return "$n: sem permissão de " . ($lvl === 'write' ? 'escrita' : 'leitura') . " em $b";
        }
    }
    return null;
}
