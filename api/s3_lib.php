<?php
// api/s3_lib.php — cliente S3 mínimo (AWS Signature V4 + curl), sem SDK. Usado por api/s3.php.
// Funciona com AWS, Ceph RGW, MinIO, NetApp StorageGRID, etc. (path-style ou virtual-host).
// Separado para poder ser testado sem MySQL.

const S3_EMPTY_SHA = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

function s3_uri_encode(string $s, bool $slash = true): string {
    $e = rawurlencode($s);   // RFC 3986: deixa A-Z a-z 0-9 - _ . ~
    return $slash ? $e : str_replace('%2F', '/', $e);
}
// Canonical query string: chaves e valores codificados e ordenados
function s3_query(array $q): string {
    $p = [];
    foreach ($q as $k => $v) $p[s3_uri_encode((string)$k)] = s3_uri_encode((string)$v);
    ksort($p, SORT_STRING);
    $out = [];
    foreach ($p as $k => $v) $out[] = "$k=$v";
    return implode('&', $out);
}
// [url base sem query, host (com porta se não for a habitual), caminho canónico]
function s3_target(array $c, string $bucket, string $key): array {
    $u = parse_url(rtrim($c['endpoint'], '/'));
    $scheme = $u['scheme'] ?? 'https';
    $host = $u['host'] ?? '';
    if (!empty($u['port']) && !($scheme === 'https' && (int)$u['port'] === 443) && !($scheme === 'http' && (int)$u['port'] === 80)) $host .= ':' . $u['port'];
    $base = rtrim($u['path'] ?? '', '/');
    $keyPath = $key === '' ? '' : '/' . s3_uri_encode($key, false);
    if ($bucket === '') $path = $base . '/';
    elseif (!empty($c['path_style'])) $path = $base . '/' . s3_uri_encode($bucket) . ($keyPath ?: '/');
    else { $host = $bucket . '.' . $host; $path = $base . ($keyPath ?: '/'); }
    return ["$scheme://$host$path", $host, $path];
}
function s3_hmac(string $k, string $d, bool $raw = true): string { return hash_hmac('sha256', $d, $k, $raw); }
function s3_signing_key(string $secret, string $date, string $region): string {
    return s3_hmac(s3_hmac(s3_hmac(s3_hmac('AWS4' . $secret, $date), $region), 's3'), 'aws4_request');
}

// Cabeçalhos assinados para um pedido. $headers: nome => valor (minúsculas). Devolve a lista "Nome: valor" para o curl.
function s3_sign(array $c, string $method, string $host, string $path, array $query, array $headers, string $payloadHash, ?int $now = null): array {
    $now = $now ?? time();
    $amzDate = gmdate('Ymd\THis\Z', $now);
    $date = substr($amzDate, 0, 8);
    $region = $c['region'] ?: 'us-east-1';
    $headers = array_change_key_case($headers) + ['host' => $host, 'x-amz-date' => $amzDate, 'x-amz-content-sha256' => $payloadHash];
    ksort($headers, SORT_STRING);
    $canonH = '';
    foreach ($headers as $k => $v) $canonH .= $k . ':' . trim(preg_replace('/\s+/', ' ', (string)$v)) . "\n";
    $signed = implode(';', array_keys($headers));
    $creq = "$method\n$path\n" . s3_query($query) . "\n$canonH\n$signed\n$payloadHash";
    $scope = "$date/$region/s3/aws4_request";
    $sts = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $creq);
    $sig = s3_hmac(s3_signing_key($c['secret'], $date, $region), $sts, false);
    $out = [];
    foreach ($headers as $k => $v) if ($k !== 'host') $out[] = "$k: $v";
    $out[] = "Authorization: AWS4-HMAC-SHA256 Credential={$c['access_key']}/$scope, SignedHeaders=$signed, Signature=$sig";
    return $out;
}

// URL pré-assinado (GET/PUT), válido $expires segundos (máx. 7 dias)
function s3_presign(array $c, string $method, string $bucket, string $key, int $expires, array $extraQuery = [], ?int $now = null): string {
    $now = $now ?? time();
    [$url, $host, $path] = s3_target($c, $bucket, $key);
    $amzDate = gmdate('Ymd\THis\Z', $now);
    $date = substr($amzDate, 0, 8);
    $region = $c['region'] ?: 'us-east-1';
    $scope = "$date/$region/s3/aws4_request";
    $q = $extraQuery + ['X-Amz-Algorithm' => 'AWS4-HMAC-SHA256', 'X-Amz-Credential' => "{$c['access_key']}/$scope",
                        'X-Amz-Date' => $amzDate, 'X-Amz-Expires' => (string)max(1, min(604800, $expires)), 'X-Amz-SignedHeaders' => 'host'];
    $creq = "$method\n$path\n" . s3_query($q) . "\nhost:$host\n\nhost\nUNSIGNED-PAYLOAD";
    $sts = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $creq);
    $q['X-Amz-Signature'] = s3_hmac(s3_signing_key($c['secret'], $date, $region), $sts, false);
    return $url . '?' . s3_query($q);
}

// URL pré-assinado com cabeçalhos assinados (ex.: x-amz-checksum-sha256, if-none-match, x-amz-meta-*): quem usa o URL
// tem de enviar exactamente esses cabeçalhos, senão o S3 recusa a assinatura. Devolve [url, cabeçalhos a enviar].
function s3_presign_h(array $c, string $method, string $bucket, string $key, int $expires, array $extraQuery = [], array $headers = [], ?int $now = null): array {
    $now = $now ?? time();
    [$url, $host, $path] = s3_target($c, $bucket, $key);
    $amzDate = gmdate('Ymd\THis\Z', $now);
    $date = substr($amzDate, 0, 8);
    $region = $c['region'] ?: 'us-east-1';
    $scope = "$date/$region/s3/aws4_request";
    $h = ['host' => $host];
    foreach ($headers as $k => $v) $h[strtolower($k)] = trim(preg_replace('/\s+/', ' ', (string)$v));
    ksort($h, SORT_STRING);
    $signed = implode(';', array_keys($h));
    $q = $extraQuery + ['X-Amz-Algorithm' => 'AWS4-HMAC-SHA256', 'X-Amz-Credential' => "{$c['access_key']}/$scope",
                        'X-Amz-Date' => $amzDate, 'X-Amz-Expires' => (string)max(1, min(604800, $expires)), 'X-Amz-SignedHeaders' => $signed];
    $canon = '';
    foreach ($h as $k => $v) $canon .= "$k:$v\n";
    $creq = "$method\n$path\n" . s3_query($q) . "\n$canon\n$signed\nUNSIGNED-PAYLOAD";
    $sts = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $creq);
    $q['X-Amz-Signature'] = s3_hmac(s3_signing_key($c['secret'], $date, $region), $sts, false);
    unset($h['host']);
    return [$url . '?' . s3_query($q), $h];
}

/**
 * Pedido S3. $opt:
 *   body (string) | upload (caminho de ficheiro, enviado em stream)
 *   headers (array extra, assinados)
 *   sink (callable(string $chunk, int $status, array $hdrs)) → corpo em stream em vez de devolvido
 *   timeout (s)
 * Devolve ['status'=>int, 'headers'=>[lower=>v], 'body'=>string, 'error'=>string|null]
 */
function s3_request(array $c, string $method, string $bucket, string $key = '', array $query = [], array $opt = []): array {
    // política do PK: nunca apagar objectos (também bloqueia multi-delete POST ?delete)
    if ($method === 'DELETE' || array_key_exists('delete', $query)) return ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'apagar ficheiros está desactivado no PK'];
    [$url, $host, $path] = s3_target($c, $bucket, $key);
    $hdr = $opt['headers'] ?? [];
    if (isset($opt['upload'])) { $hash = hash_file('sha256', $opt['upload']); $size = filesize($opt['upload']); }
    else { $body = $opt['body'] ?? ''; $hash = $body === '' ? S3_EMPTY_SHA : hash('sha256', $body); $size = strlen($body); }
    if ($method === 'PUT' || $method === 'POST') $hdr['content-length'] = (string)$size;
    $signed = s3_sign($c, $method, $host, $path, $query, $hdr, $hash);
    $qs = s3_query($query);
    if (!function_exists('curl_init')) return s3_request_streams($c, $method, $url . ($qs !== '' ? '?' . $qs : ''), $signed, $opt);
    $ch = curl_init($url . ($qs !== '' ? '?' . $qs : ''));
    $res = ['status' => 0, 'headers' => [], 'body' => '', 'error' => null];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge($signed, ['Expect:']),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $opt['timeout'] ?? 60,
        CURLOPT_SSL_VERIFYPEER => !empty($c['verify_tls']),
        CURLOPT_SSL_VERIFYHOST => !empty($c['verify_tls']) ? 2 : 0,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$res) {
            if (preg_match('~^HTTP/\S+\s+(\d+)~', $line, $m)) { $res['status'] = (int)$m[1]; $res['headers'] = []; }
            elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $res['headers'][strtolower(trim($k))] = trim($v); }
            return strlen($line);
        },
    ]);
    if ($method === 'HEAD') curl_setopt($ch, CURLOPT_NOBODY, true);
    if (isset($opt['upload'])) {
        $fh = fopen($opt['upload'], 'rb');
        curl_setopt_array($ch, [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => $size]);
    } elseif (($opt['body'] ?? '') !== '' || $method === 'PUT') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opt['body'] ?? '');
    }
    if (isset($opt['sink'])) {
        $sink = $opt['sink'];
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$res, $sink) {
            if ($res['status'] >= 300) { $res['body'] .= $chunk; return strlen($chunk); }   // erro: guarda o XML
            return $sink($chunk, $res['status'], $res['headers']) === false ? 0 : strlen($chunk);
        });
    } else {
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    }
    $out = curl_exec($ch);
    if (!isset($opt['sink']) && is_string($out)) $res['body'] = $out;
    if ($out === false && !$res['status']) $res['error'] = curl_error($ch) ?: 'falha de ligação';
    curl_close($ch);
    if (isset($fh)) fclose($fh);
    return $res;
}

// Sem a extensão curl: o mesmo pedido com os streams do PHP (corpo em memória no envio de ficheiros).
function s3_request_streams(array $c, string $method, string $url, array $signed, array $opt): array {
    $res = ['status' => 0, 'headers' => [], 'body' => '', 'error' => null];
    $content = isset($opt['upload']) ? (string)file_get_contents($opt['upload']) : (string)($opt['body'] ?? '');
    $ctx = stream_context_create([
        'http' => ['method' => $method, 'header' => implode("\r\n", $signed), 'content' => $content, 'ignore_errors' => true,
                   'timeout' => $opt['timeout'] ?? 60, 'follow_location' => 0, 'protocol_version' => 1.1],
        'ssl' => ['verify_peer' => !empty($c['verify_tls']), 'verify_peer_name' => !empty($c['verify_tls'])],
    ]);
    $fh = @fopen($url, 'rb', false, $ctx);
    if (!$fh) { $e = error_get_last(); $res['error'] = $e ? preg_replace('/^fopen\([^)]*\): /', '', $e['message']) : 'falha de ligação'; return $res; }
    foreach ((array)(stream_get_meta_data($fh)['wrapper_data'] ?? []) as $line) {
        if (preg_match('~^HTTP/\S+\s+(\d+)~', $line, $m)) { $res['status'] = (int)$m[1]; $res['headers'] = []; }
        elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $res['headers'][strtolower(trim($k))] = trim($v); }
    }
    if ($method !== 'HEAD') {
        while (!feof($fh)) {
            $chunk = fread($fh, 1 << 16);
            if ($chunk === false || $chunk === '') { if (feof($fh)) break; continue; }
            if (isset($opt['sink']) && $res['status'] < 300) { if (($opt['sink'])($chunk, $res['status'], $res['headers']) === false) break; }
            else $res['body'] .= $chunk;
        }
    }
    fclose($fh);
    return $res;
}

// Mensagem de erro legível a partir da resposta S3 (XML <Error><Code>…)
function s3_error_msg(array $r): string {
    if ($r['error']) return 'Sem ligação ao Object Storage: ' . $r['error'];
    $code = $msg = '';
    if (preg_match('~<Code>([^<]+)</Code>~', $r['body'], $m)) $code = $m[1];
    if (preg_match('~<Message>([^<]+)</Message>~', $r['body'], $m)) $msg = html_entity_decode($m[1]);
    $hint = ['AccessDenied' => 'sem permissão para esta operação', 'SignatureDoesNotMatch' => 'secret key errada (ou região/endpoint)',
             'InvalidAccessKeyId' => 'access key desconhecida', 'NoSuchBucket' => 'o bucket não existe', 'NoSuchKey' => 'o ficheiro não existe',
             'AuthorizationHeaderMalformed' => 'região errada — confirma o campo Região', 'RequestTimeTooSkewed' => 'relógio do servidor PK desacertado'][$code] ?? '';
    return 'S3 ' . $r['status'] . ($code ? " $code" : '') . ($hint ? " — $hint" : '') . ($msg && !$hint ? ": $msg" : '');
}

// XML → array (sem depender de namespaces)
function s3_xml(string $body): ?SimpleXMLElement {
    if ($body === '') return null;
    $prev = libxml_use_internal_errors(true);
    $x = simplexml_load_string(preg_replace('/\sxmlns="[^"]*"/', '', $body, 1), 'SimpleXMLElement', LIBXML_NONET);
    libxml_use_internal_errors($prev);
    return $x ?: null;
}
function s3_parse_list(string $body): array {
    $x = s3_xml($body);
    $out = ['folders' => [], 'files' => [], 'truncated' => false, 'next' => null];
    if (!$x) return $out;
    foreach ($x->CommonPrefixes as $p) $out['folders'][] = (string)$p->Prefix;
    foreach ($x->Contents as $o) $out['files'][] = ['key' => (string)$o->Key, 'size' => (int)$o->Size,
        'modified' => (string)$o->LastModified, 'etag' => trim((string)$o->ETag, '"'), 'class' => (string)$o->StorageClass];
    $out['truncated'] = (string)$x->IsTruncated === 'true';
    $out['next'] = (string)$x->NextContinuationToken ?: null;
    return $out;
}
function s3_parse_buckets(string $body): array {
    $x = s3_xml($body);
    $out = [];
    if ($x && $x->Buckets) foreach ($x->Buckets->Bucket as $b) $out[] = ['name' => (string)$b->Name, 'created' => (string)$b->CreationDate];
    return $out;
}

// Validação de chaves de objecto e nomes de bucket
function s3_valid_key(string $k, bool $allowEmpty = false): string {
    if ($k === '' && $allowEmpty) return '';
    if ($k === '' || strlen($k) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $k) || str_starts_with($k, '/')) bk_err(400, 'Nome de ficheiro/pasta inválido');
    foreach (explode('/', rtrim($k, '/')) as $seg) if ($seg === '' || $seg === '.' || $seg === '..') bk_err(400, 'Caminho inválido (segmentos vazios, "." ou "..")');
    return $k;
}
function s3_valid_bucket(string $b): string {
    if (!preg_match('/^[a-z0-9][a-z0-9.\-_]{1,62}$/i', $b)) bk_err(400, 'Nome de bucket inválido');
    return $b;
}

// "2 TB", "500G", "1.5 tb", "123456" → bytes (base 1024); '' → null
function s3_parse_size(string $s): ?int {
    $s = trim(str_replace(',', '.', $s));
    if ($s === '') return null;
    if (!preg_match('/^(\d+(?:\.\d+)?)\s*([kmgtp]?)i?b?$/i', $s, $m)) bk_err(400, 'Quota inválida (ex: 2 TB, 500 GB)');
    $n = (float)$m[1] * (1024 ** (int)strpos(' kmgtp', strtolower($m[2] ?: ' ')));
    return $n > 0 ? (int)min($n, PHP_INT_MAX) : null;
}

/**
 * Espaço ocupado num bucket (ou só abaixo de $prefix).
 *  1) Ceph RGW: HEAD bucket?read-stats=true devolve X-RGW-Bytes-Used / X-RGW-Object-Count e as quotas
 *     (X-RGW-Quota-Bucket-Size, X-RGW-Quota-User-Size; -1 = sem limite) — instantâneo, só sem $prefix.
 *  2) Qualquer S3: soma dos tamanhos via ListObjectsV2 (1000 por pedido) até $deadline → partial=true + token para continuar.
 */
function s3_bucket_usage(array $c, string $bucket, string $prefix, float $deadline, ?array $resume = null): array {
    // $resume = ['bytes','objects','token'] de um cálculo parcial anterior → continua a listagem a partir daí
    $out = ['bytes' => 0, 'objects' => 0, 'bucket_quota' => null, 'user_quota' => null, 'source' => 'list', 'partial' => false, 'error' => null, 'token' => null];
    $h = $resume && !empty($resume['token']) ? ['status' => 0] : s3_request($c, 'HEAD', $bucket, '', ['read-stats' => 'true'], ['timeout' => 15]);
    if ($h['status'] === 200) {
        $q = fn($k) => isset($h['headers'][$k]) && (int)$h['headers'][$k] > 0 ? (int)$h['headers'][$k] : null;
        $out['bucket_quota'] = $q('x-rgw-quota-bucket-size');
        $out['user_quota'] = $q('x-rgw-quota-user-size');
        if ($prefix === '' && isset($h['headers']['x-rgw-bytes-used'])) {
            $out['bytes'] = (int)$h['headers']['x-rgw-bytes-used'];
            $out['objects'] = (int)($h['headers']['x-rgw-object-count'] ?? 0);
            $out['source'] = 'rgw';
            return $out;
        }
    }
    $token = null;
    if ($resume && !empty($resume['token'])) { $out['bytes'] = (int)$resume['bytes']; $out['objects'] = (int)$resume['objects']; $token = $resume['token']; }
    do {
        if (microtime(true) > $deadline) { $out['partial'] = true; $out['token'] = $token; break; }
        $q = ['list-type' => '2', 'max-keys' => '1000'] + ($prefix !== '' ? ['prefix' => $prefix] : []) + ($token ? ['continuation-token' => $token] : []);
        $r = s3_request($c, 'GET', $bucket, '', $q, ['timeout' => 20]);
        if ($r['status'] !== 200) { $out['error'] = s3_error_msg($r); $out['partial'] = true; $out['token'] = $token; break; }
        $l = s3_parse_list($r['body']);
        foreach ($l['files'] as $f) { $out['bytes'] += $f['size']; $out['objects']++; }
        $token = $l['truncated'] ? $l['next'] : null;
    } while ($token);
    return $out;
}

