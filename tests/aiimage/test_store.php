<?php
// Regras do armazenamento MinIO do AI Image (api/aiimage_store.php) sem MySQL nem MinIO.
// Uso: php tests/aiimage/test_store.php   (código 0 = tudo ok). O fluxo real (URLs assinados, multipart, agente) está em test_store_e2e.py.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/aiimage_store.php';
$fails = 0;
function ok($c, $msg) { global $fails; echo ($c ? 'OK   ' : 'FAIL ') . $msg . "\n"; if (!$c) $fails++; }

// configuração
$c = ai_st_config(['endpoint' => 'https://minio.lab:9000/', 'access_key' => 'pk', 'part_mb' => 2, 'url_ttl' => 10, 'cache_gb' => -1, 'x' => 1, 'region' => 'EU!'], true);
ok($c['endpoint'] === 'https://minio.lab:9000' && $c['part_mb'] === 8 && $c['url_ttl'] === 300 && $c['cache_gb'] === 0 && !isset($c['x']) && $c['region'] === 'us-east-1' && $c['enabled'],
   'configuração: endpoint sem / final, limites das partes/URLs/cache, região inválida → us-east-1, activa com secret');
ok(!ai_st_config(['endpoint' => 'ftp://x', 'access_key' => 'k'], true)['enabled'] && !ai_st_config(['endpoint' => 'http://x:9000', 'access_key' => 'k'], false)['enabled'], 'sem endpoint http(s) ou sem secret → desactivado');
$ca = ai_st_client(ai_st_config(['endpoint' => 'http://pk-side:9000', 'agent_endpoint' => 'http://10.0.0.5:9000', 'access_key' => 'k'], true), 's', true);
ok($ca['endpoint'] === 'http://10.0.0.5:9000' && ai_st_client(ai_st_config(['endpoint' => 'http://pk-side:9000', 'access_key' => 'k'], true), 's', true)['endpoint'] === 'http://pk-side:9000',
   'URLs para os agentes assinados com o endpoint dos agentes (quando definido)');
// disposição: um só bucket com pastas
$f = ai_st_config(['endpoint' => 'http://m:9000', 'access_key' => 'k', 'bucket' => ' Lab ', 'prefix' => '/pk/ai/'], true);
ok($f['bucket'] === 'lab' && $f['prefix'] === 'pk/ai', 'bucket único: minúsculas, pasta sem "/" nas pontas');
ok(ai_st_config(['bucket' => 'a_b'])['bucket'] === '' && ai_st_config(['bucket' => '1.2.3.4'])['bucket'] === '' && ai_st_config(['bucket' => 'x', 'prefix' => 'p'])['prefix'] === ''
   && ai_st_config(['bucket' => 'lab', 'prefix' => 'a/../b'])['prefix'] === '' && ai_st_config(['bucket' => 'lab', 'prefix' => 'a b'])['prefix'] === '', 'nomes de bucket/pasta inválidos → vazios');
$cf = ai_st_client($f, 's');
ok(ai_st_phys($cf, 'ai-raw', 'sha256/ba/78/' . hash('sha256', 'abc')) === ['lab', 'pk/ai/ai-raw/sha256/ba/78/' . hash('sha256', 'abc')] && ai_st_phys($cf, 'ai-models', '') === ['lab', 'pk/ai/ai-models/'],
   'chave lógica → lab/pk/ai/<bucket lógico>/<chave>');
$c5 = ai_st_client(ai_st_config(['endpoint' => 'http://m:9000', 'access_key' => 'k'], true), 's');
ok(ai_st_phys($c5, 'ai-raw', 'x') === ['ai-raw', 'x'] && ai_st_where($f, 'ai-raw') === 'lab/pk/ai/ai-raw/' && ai_st_where(ai_st_config([]), 'ai-raw') === 'ai-raw', 'sem bucket único: 5 buckets, como antes');
$u1 = ai_st_presign($cf, 'GET', 'ai-derived', 'a b.jpg', 60, [], 1700000000);
ok(str_starts_with($u1, 'http://m:9000/lab/pk/ai/ai-derived/a%20b.jpg?') && $u1 === s3_presign($cf, 'GET', 'lab', 'pk/ai/ai-derived/a b.jpg', 60, [], 1700000000), 'URL assinado aponta para a pasta');

// chaves
$sha = hash('sha256', 'abc');
ok(ai_st_cas_key($sha) === 'sha256/ba/78/' . $sha, 'chave do ai-raw = sha256/<aa>/<bb>/<sha256>');
ok(ai_st_key_problem('ai-raw', ai_st_cas_key($sha)) === null && ai_st_key_problem('ai-raw', 'fotos/a.jpg') !== null && ai_st_key_problem('ai-raw', 'sha256/00/78/' . $sha) !== null,
   'ai-raw só aceita a chave do conteúdo (prefixos coerentes com o SHA-256)');
ok(ai_st_key_problem('ai-derived', 'thumbs/a/b.jpg') === null && ai_st_key_problem('ai-derived', '../x') && ai_st_key_problem('ai-derived', 'a//b') && ai_st_key_problem('ai-derived', '/a')
   && ai_st_key_problem('ai-derived', 'a/') && ai_st_key_problem('ai-derived', "a\nb") && ai_st_key_problem('ai-derived', '_pk/probe') && ai_st_key_problem('outro', 'a'), 'chaves inválidas, prefixo reservado e bucket desconhecido recusados');
ok(ai_st_split_ref('ai-models/yolo/3/') === ['ai-models', 'yolo/3/'] && ai_st_split_ref('/ai-raw') === ['ai-raw', ''] && ai_st_split_ref('dados/a') === null, 'referência bucket/chave');

// permissões
$R = [['user_id' => 0, 'bucket' => '*', 'level' => 'read'], ['user_id' => 0, 'bucket' => 'ai-derived', 'level' => 'write'],
      ['user_id' => 7, 'bucket' => '*', 'level' => 'none'], ['user_id' => 7, 'bucket' => 'ai-models', 'level' => 'write'], ['user_id' => 9, 'bucket' => 'ai-raw', 'level' => 'write']];
ok(ai_st_level([], 5, false, 'ai-raw') === 'read' && ai_st_level([], 5, false, 'ai-experiments') === 'write' && ai_st_level([], 5, true, 'ai-raw') === 'write', 'omissões: leitura em todos, escrita em derived/experiments; admin escreve em tudo');
ok(ai_st_level($R, 5, false, 'ai-experiments') === 'read' && ai_st_level($R, 5, false, 'ai-derived') === 'write', 'todos + bucket vence todos + *');
ok(ai_st_level($R, 7, false, 'ai-derived') === 'none' && ai_st_level($R, 7, false, 'ai-models') === 'write', 'utilizador + * vence regras de todos; utilizador + bucket vence utilizador + *');
ok(ai_st_level($R, 9, false, 'ai-raw') === 'write' && ai_st_level($R, 9, false, 'ai-models') === 'read', 'regra só para um bucket');
ok(ai_st_can('write', 'read') && !ai_st_can('read', 'write') && !ai_st_can('none', 'read'), 'níveis');

// partes
ok(ai_st_part_size(100 << 20, 64 << 20) === 64 << 20 && ai_st_part_size(10, 1) === 5 << 20, 'parte: a pedida, com o mínimo de 5 MiB');
$big = 2 << 40;
$p = ai_st_part_size($big, 64 << 20);
ok($p % 1048576 === 0 && ai_st_part_count($big, $p) <= 10000 && $p > 64 << 20, '2 TiB: parte sobe para caber em 10 000 partes (' . ($p >> 20) . ' MiB)');
ok(ai_st_part_count(0, 5 << 20) === 1 && ai_st_part_count((5 << 20) + 1, 5 << 20) === 2, 'contagem de partes');
$x = ai_st_complete_xml([['n' => 1, 'etag' => '"abc"', 'sha' => 'q==']]);
ok(str_contains($x, '<PartNumber>1</PartNumber><ETag>"abc"</ETag><ChecksumSHA256>q==</ChecksumSHA256>'), 'XML de conclusão com ETag e checksum de cada parte');
ok(ai_st_b64($sha) === base64_encode(hash('sha256', 'abc', true)) && ai_st_b64_ok(ai_st_b64($sha)) && !ai_st_b64_ok('x'), 'checksum SHA-256 em base64 (formato do S3)');
$m = ai_st_meta_headers($sha, 'fotos/ç.jpg', 'image/jpeg; x');
ok($m['x-amz-meta-sha256'] === $sha && $m['x-amz-meta-name'] === rawurlencode('fotos/ç.jpg') && !isset($m['content-type']), 'metadados: SHA-256, nome codificado, content-type inválido ignorado');

// tickets
$k = ai_st_ticket_key('segredo');
$t = ai_st_ticket($k, ['m' => 's', 'b' => 'ai-raw', 'exp' => 2000]);
ok((ai_st_ticket_read($k, $t, 1000)['b'] ?? null) === 'ai-raw', 'ticket assinado: lê');
ok(ai_st_ticket_read($k, $t, 3000) === null && ai_st_ticket_read(ai_st_ticket_key('outro'), $t, 1000) === null, 'ticket expirado ou de outra secret → recusado');
[$pl, $sig] = explode('.', $t);
$forged = rtrim(strtr(base64_encode(json_encode(['m' => 's', 'b' => 'ai-models', 'exp' => 2000])), '+/', '-_'), '=') . '.' . $sig;
ok(ai_st_ticket_read($k, $forged, 1000) === null && ai_st_ticket_read($k, 'lixo', 1000) === null, 'ticket alterado → recusado');

// URL pré-assinado com cabeçalhos assinados
$cl = ['endpoint' => 'http://minio:9000', 'region' => 'us-east-1', 'access_key' => 'AK', 'secret' => 'SK', 'path_style' => 1];
[$u, $h] = s3_presign_h($cl, 'PUT', 'ai-raw', 'sha256/ba/78/' . $sha, 600, [], ['x-amz-checksum-sha256' => 'Q==', 'If-None-Match' => '*'], 1700000000);
parse_str(parse_url($u, PHP_URL_QUERY), $q);
ok(str_starts_with($u, 'http://minio:9000/ai-raw/sha256/ba/78/') && $q['X-Amz-SignedHeaders'] === 'host;if-none-match;x-amz-checksum-sha256' && $h === ['if-none-match' => '*', 'x-amz-checksum-sha256' => 'Q==']
   && preg_match('/^[0-9a-f]{64}$/', $q['X-Amz-Signature']), 'URL assinado: cabeçalhos assinados (por ordem) e devolvidos para o agente enviar');
[$u2] = s3_presign_h($cl, 'PUT', 'ai-raw', 'sha256/ba/78/' . $sha, 600, [], ['x-amz-checksum-sha256' => 'R==', 'If-None-Match' => '*'], 1700000000);
parse_str(parse_url($u2, PHP_URL_QUERY), $q2);
ok($q2['X-Amz-Signature'] !== $q['X-Amz-Signature'], 'outro checksum → outra assinatura (o conteúdo fica preso ao URL)');
ok(s3_presign($cl, 'GET', 'b', 'k', 60, [], 1700000000) === s3_presign_h($cl, 'GET', 'b', 'k', 60, [], [], 1700000000)[0], 'sem cabeçalhos: igual ao s3_presign (validado contra a AWS)');

// entradas/resultados das tarefas
$lv = fn($b) => ['ai-raw' => 'read', 'ai-datasets' => 'read', 'ai-derived' => 'write', 'ai-models' => 'none', 'ai-experiments' => 'write'][$b];
ok(ai_st_refs_problem([['kind' => 's3', 'ref' => 'ai-datasets/vinhas/1/manifest.jsonl'], ['kind' => 's3', 'ref' => 'ai-raw/sha256/ba/'], ['kind' => 's3', 'ref' => 'outro-bucket/x']],
                      [['kind' => 's3', 'ref' => 'ai-derived/thumbs/{uuid}/']], $lv) === null, 'entradas legíveis, resultado com {uuid}, buckets fora do AI Image ignorados');
ok(str_contains((string)ai_st_refs_problem([], [['kind' => 's3', 'ref' => 'ai-raw/x']], fn($b) => 'write'), 'ai-raw'), 'resultados nunca no ai-raw (imutável)');
ok(str_contains((string)ai_st_refs_problem([['kind' => 's3', 'ref' => 'ai-models/yolo/']], [], $lv), 'sem permissão'), 'entrada sem permissão de leitura');
ok(str_contains((string)ai_st_refs_problem([], [['kind' => 's3', 'ref' => 'ai-datasets/x/']], $lv), 'escrita'), 'resultado sem permissão de escrita');
ok(ai_st_refs_problem([['kind' => 's3', 'ref' => 'ai-raw/fotos/a.jpg']], [], $lv) !== null && ai_st_refs_problem([['kind' => 's3', 'ref' => 'ai-derived/../x']], [], $lv) !== null, 'referências inválidas');

echo $fails ? "$fails falha(s)\n" : "Tudo ok\n";
exit($fails ? 1 : 0);
