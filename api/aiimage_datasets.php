<?php
// api/aiimage_datasets.php — Dataset Manager do AI Image: metadados em MySQL, ficheiros no MinIO.
// Chamado por api/aiimage.php (depois da sessão do PK) através de ai_ds_api(); SQL portável (MySQL e SQLite) para
// tests/aiimage/test_datasets.php correr sem MySQL. O MinIO entra por duas funções injectadas ($store: put/head).
//
// Conceitos:
//   • Colecção (aiimg_collections + aiimg_items): os dados ORIGINAIS de uma aquisição, tal como estão no ai-raw
//     (endereçados pelo SHA-256). Cada item tem o nome original e o agrupamento da aquisição: campanha, local, data,
//     vídeo, sequência (e frame). Os ficheiros nunca são copiados nem apagados; um item é só uma referência.
//   • Dataset lógico (aiimg_datasets): nome, descrição, projecto, proprietário, modalidade, etiquetas, proveniência,
//     ontologia (classes) e versões. Fica registado no Projects (aiimg_assets, kind dataset) — por isso partilha-se
//     com outros projectos pela página Projects (só leitura no destino).
//   • Versões (aiimg_ds_versions + aiimg_ds_members): uma versão de trabalho editável por dataset (acrescentar/retirar
//     imagens de qualquer colecção visível ou de versões publicadas, definir splits) e versões publicadas imutáveis.
//     Um membro é (versão, item, split): os splits treino/validação/teste são um atributo da referência, nunca uma
//     cópia; a mesma imagem pode estar em vários datasets e versões.
//   • Publicar: gera o manifesto JSONL (1.ª linha = cabeçalho sem sha256; depois uma linha por imagem, ordenada por
//     SHA-256, com path "<split>/<sha256>.<ext>" — o formato que o agente já usa para preparar tarefas), envia-o para
//     ai-datasets/datasets/<id>/v<n>/manifest.jsonl com If-None-Match (nunca substitui) e guarda o SHA-256. Depois a
//     versão não muda: as acções recusam-na (409) e os metadados de aquisição dos itens que estão numa versão
//     publicada ficam fixos, por isso o manifesto pode ser regenerado da BD e conferido (ds_verify).
//   • Fugas de dados: divisão automática por grupos (campanha, local, data, vídeo, sequência ou combinações) — um
//     grupo inteiro vai para o mesmo split; o relatório mostra grupos (e imagens iguais) em mais de um split e a
//     publicação recusa-os quando a versão foi dividida por esse agrupamento (salvo aceitação explícita, registada).
//   • Permissões: as do projecto (Projects): ver = view; colecções, versões de trabalho e datasets = edit_refs;
//     publicar = publish; apagar dataset sem versões publicadas = edit_meta. Auditoria em aiimg_audit.

require_once __DIR__ . '/aiimage_projects.php';

const AI_DS_MODALITIES = ['rgb' => 'Imagem RGB', 'multispectral' => 'Multiespectral', 'hyperspectral' => 'Hiperespectral', 'thermal' => 'Térmica',
                          'depth' => 'Profundidade', 'video' => 'Vídeo (frames)', 'medical' => 'Imagem médica', 'aerial' => 'Aérea / satélite', 'other' => 'Outra'];
const AI_DS_SPLITS = ['train' => 'treino', 'val' => 'validação', 'test' => 'teste', 'none' => 'sem split'];
const AI_DS_GROUPS = ['campaign' => 'campanha', 'site' => 'local', 'acq_date' => 'data', 'video' => 'vídeo', 'sequence' => 'sequência'];
const AI_DS_PROV = ['source' => 'origem', 'license' => 'licença', 'acquired_by' => 'adquirido por', 'method' => 'método de aquisição', 'url' => 'URL', 'citation' => 'citação', 'notes' => 'notas'];
const AI_DS_IMPORT_MAX = 20000;
const AI_DS_PAGE = 100;
const AI_DS_ACTIONS = ['ds_overview', 'collection_get', 'collection_save', 'collection_import', 'collection_items_meta', 'collection_items_remove', 'collection_delete',
                       'dataset_get', 'dataset_save', 'dataset_delete', 'ds_draft_create', 'ds_draft_discard', 'ds_version_get', 'ds_members_add',
                       'ds_members_remove', 'ds_split_set', 'ds_split_auto', 'ds_publish', 'ds_verify', 'ds_manifest'];
const AI_DS_GET = ['ds_overview', 'collection_get', 'dataset_get', 'ds_version_get', 'ds_manifest'];

// ── validação (puras) ──
function ai_ds_modality($v): ?string { return is_string($v) && isset(AI_DS_MODALITIES[$v]) ? $v : null; }
function ai_ds_prov($v): array {
    $o = [];
    if (is_array($v)) foreach (AI_DS_PROV as $k => $_) {
        $t = ai_pj_text($v[$k] ?? '', $k === 'notes' || $k === 'citation' ? 2000 : 500, $k === 'notes' || $k === 'citation');
        if ($t !== '') $o[$k] = $t;
    }
    return $o;
}
// {classes: [{id, name, color, parent, description}]} — ids inteiros únicos (atribuídos se faltarem), nomes únicos
// Ontologia (dataset ou biblioteca do projecto): classes com hierarquia (parent, sem ciclos), aliases (outros nomes
// ou códigos da mesma classe), sinónimos (termos de outras línguas/áreas), atributos tipados, papel e relações entre
// classes. Os ids são estáveis (as anotações guardam o id) e nunca se reutilizam para outra coisa.
const AI_ON_ROLES = ['object' => 'objecto', 'unknown' => 'objecto de classe desconhecida', 'ignore' => 'região a ignorar'];
const AI_ON_ATTR_TYPES = ['bool' => 'sim/não', 'int' => 'inteiro', 'float' => 'número', 'enum' => 'lista de valores', 'text' => 'texto'];
const AI_ON_RELATIONS = ['part_of' => 'é parte de', 'has_part' => 'tem como parte', 'co_occurs' => 'aparece com', 'similar_to' => 'parecido com',
                         'confused_with' => 'confunde-se com', 'excludes' => 'exclui (nunca é também)'];
function ai_ds_strlist($v, string $what, string $cn, int $max = 30): array {
    if ($v === null || $v === '' || $v === []) return [[], null];
    if (is_string($v)) $v = preg_split('/\s*[,;\n]\s*/u', $v);
    if (!is_array($v) || count($v) > $max) return [null, "Ontologia: $what de $cn: lista de até $max"];
    $o = $seen = [];
    foreach ($v as $s) {
        if (!is_string($s)) return [null, "Ontologia: $what de $cn: só texto"];
        $s = trim((string)preg_replace('/\s+/u', ' ', $s));
        if ($s === '') continue;
        if (mb_strlen($s) > 100) return [null, "Ontologia: $what de $cn: \"" . mb_substr($s, 0, 30) . '…" é longo (máx. 100)'];
        if (isset($seen[mb_strtolower($s)])) continue;
        $seen[mb_strtolower($s)] = true;
        $o[] = $s;
    }
    return [$o, null];
}
function ai_ds_attrs($v, string $cn): array {
    if ($v === null || $v === []) return [[], null];
    if (!is_array($v) || count($v) > 50) return [null, "Ontologia: atributos de $cn: lista de até 50"];
    $o = $seen = [];
    foreach ($v as $a) {
        if (is_string($a)) $a = ['name' => $a];
        $n = is_array($a) ? (string)($a['name'] ?? '') : '';
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,63}$/', $n)) return [null, "Ontologia: atributo inválido em $cn (nome: letras, números, _ . -)"];
        if (isset($seen[$n])) return [null, "Ontologia: atributo repetido em $cn: $n"];
        $t = (string)($a['type'] ?? 'text');
        if (!isset(AI_ON_ATTR_TYPES[$t])) return [null, "Ontologia: tipo do atributo $n em $cn: " . implode(', ', array_keys(AI_ON_ATTR_TYPES))];
        $x = ['name' => $n, 'type' => $t];
        if ($t === 'enum') {
            [$vals, $e] = ai_ds_strlist($a['values'] ?? null, "valores de $n", $cn, 100);
            if ($e) return [null, $e];
            if (!$vals) return [null, "Ontologia: o atributo $n em $cn é uma lista: indica os valores"];
            $x['values'] = $vals;
        }
        if (!empty($a['required'])) $x['required'] = true;
        if (($d = ai_pj_text($a['description'] ?? '', 200)) !== '') $x['description'] = $d;
        $seen[$n] = true;
        $o[] = $x;
    }
    return [$o, null];
}
function ai_ds_ontology($v): array {
    $list = is_array($v) ? ($v['classes'] ?? (array_keys($v) === range(0, count($v) - 1) ? $v : null)) : null;
    if ($v === null || $v === '' || $v === []) return [['classes' => []], null];
    if (!is_array($list)) return [null, 'Ontologia: lista de classes em falta'];
    if (count($list) > 2000) return [null, 'Ontologia: no máximo 2000 classes'];
    $out = $names = $ids = $terms = [];
    $next = 0;
    foreach ($list as $c) if (is_array($c) && isset($c['id']) && is_int($c['id'])) $next = max($next, $c['id'] + 1);
    foreach ($list as $i => $c) {
        if (is_string($c)) $c = ['name' => $c];
        if (!is_array($c)) return [null, 'Ontologia: classe ' . ($i + 1) . ' inválida'];
        [$n, $e] = ai_pj_name($c['name'] ?? '', 100);
        if ($e) return [null, 'Ontologia: classe ' . ($i + 1) . ': ' . $e];
        if (isset($names[mb_strtolower($n)])) return [null, "Ontologia: classe repetida: $n"];
        $id = $c['id'] ?? $next++;
        if (!is_int($id) || $id < 0 || $id > 1000000 || isset($ids[$id])) return [null, "Ontologia: id inválido ou repetido em $n"];
        $col = (string)($c['color'] ?? '');
        if ($col !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $col)) return [null, "Ontologia: cor inválida em $n (#rrggbb)"];
        $role = (string)($c['role'] ?? 'object');
        if (!isset(AI_ON_ROLES[$role])) return [null, "Ontologia: papel de $n: " . implode(', ', array_keys(AI_ON_ROLES))];
        [$al, $e] = ai_ds_strlist($c['aliases'] ?? null, 'aliases', $n);
        if ($e) return [null, $e];
        [$sy, $e] = ai_ds_strlist($c['synonyms'] ?? null, 'sinónimos', $n);
        if ($e) return [null, $e];
        [$at, $e] = ai_ds_attrs($c['attributes'] ?? null, $n);
        if ($e) return [null, $e];
        $names[mb_strtolower($n)] = $ids[$id] = true;
        $terms[] = [$id, $n, $al, $sy];
        $out[] = array_filter(['id' => $id, 'name' => $n, 'color' => $col !== '' ? strtolower($col) : null, 'parent' => $c['parent'] ?? null,
                               'description' => ai_pj_text($c['description'] ?? '', 300) ?: null, 'role' => $role !== 'object' ? $role : null,
                               'aliases' => $al ?: null, 'synonyms' => $sy ?: null, 'attributes' => $at ?: null], fn($x) => $x !== null);
    }
    $par = [];
    foreach ($out as $c) {
        if (isset($c['parent']) && (!is_int($c['parent']) || !isset($ids[$c['parent']]) || $c['parent'] === $c['id']))
            return [null, 'Ontologia: classe-mãe inexistente em ' . $c['name']];
        if (isset($c['parent'])) $par[$c['id']] = $c['parent'];
    }
    foreach ($out as $c) {   // hierarquia sem ciclos
        $seen = [$c['id'] => true];
        for ($x = $par[$c['id']] ?? null; $x !== null; $x = $par[$x] ?? null) {
            if (isset($seen[$x])) return [null, 'Ontologia: ciclo na hierarquia em ' . $c['name']];
            $seen[$x] = true;
        }
    }
    // nomes e aliases identificam uma só classe; um sinónimo não pode ser o nome/alias de outra
    $own = [];
    foreach ($terms as [$id, $n, $al]) foreach (array_merge([$n], $al) as $t) {
        $k = mb_strtolower($t);
        if (isset($own[$k]) && $own[$k][0] !== $id) return [null, "Ontologia: \"$t\" é nome ou alias de duas classes ({$own[$k][1]} e $n)"];
        $own[$k] = [$id, $n];
    }
    foreach ($terms as [$id, $n, , $sy]) foreach ($sy as $t)
        if (isset($own[mb_strtolower($t)]) && $own[mb_strtolower($t)][0] !== $id) return [null, "Ontologia: o sinónimo \"$t\" de $n é o nome ou alias de " . $own[mb_strtolower($t)][1]];
    $rels = [];
    $rl = is_array($v) && isset($v['classes']) ? ($v['relations'] ?? []) : [];
    if (!is_array($rl) || count($rl) > 5000) return [null, 'Ontologia: relações: lista de até 5000'];
    $seenR = [];
    foreach ($rl as $r) {
        if (!is_array($r) || !is_int($r['from'] ?? null) || !is_int($r['to'] ?? null) || !isset($ids[$r['from']]) || !isset($ids[$r['to']]))
            return [null, 'Ontologia: relação com uma classe inexistente'];
        $t = (string)($r['type'] ?? '');
        if (!isset(AI_ON_RELATIONS[$t])) return [null, 'Ontologia: tipo de relação: ' . implode(', ', array_keys(AI_ON_RELATIONS))];
        if ($r['from'] === $r['to']) return [null, 'Ontologia: uma relação liga duas classes diferentes'];
        $k = "{$r['from']}|$t|{$r['to']}";
        if (isset($seenR[$k])) continue;
        $seenR[$k] = true;
        $rels[] = array_filter(['from' => $r['from'], 'type' => $t, 'to' => $r['to'], 'note' => ai_pj_text($r['note'] ?? '', 200) ?: null], fn($x) => $x !== null);
    }
    return [$rels ? ['classes' => $out, 'relations' => $rels] : ['classes' => $out], null];
}
function ai_ds_date($v): array {
    $s = trim(is_scalar($v) ? (string)$v : '');
    if ($s === '') return [null, null];
    if (preg_match('/^(\d{4})[-\/]?(\d{2})[-\/]?(\d{2})$/', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return ["$m[1]-$m[2]-$m[3]", null];
    return [null, 'data inválida (AAAA-MM-DD): ' . mb_substr($s, 0, 20)];
}
// Campos de agrupamento de um item (campanha, local, data, vídeo, sequência, frame) → [valores, erro]
function ai_ds_group_fields(array $e): array {
    $o = [];
    foreach (['campaign', 'site', 'video', 'sequence'] as $k) { $t = ai_pj_text($e[$k] ?? '', 160); $o[$k] = $t === '' ? null : $t; }
    [$o['acq_date'], $err] = ai_ds_date($e['acq_date'] ?? ($e['date'] ?? ''));
    if ($err) return [null, $err];
    $f = $e['frame'] ?? null;
    if ($f === null || $f === '') $o['frame'] = null;
    elseif (is_numeric($f) && (int)$f == $f && $f >= 0 && $f < 2147483647) $o['frame'] = (int)$f;
    else return [null, 'frame inválido'];
    return [$o, null];
}
// Linha de importação: {sha256, name|path, campaign, site, date|acq_date, video, sequence, frame, meta}
function ai_ds_item_line($e): array {
    if (!is_array($e)) return [null, 'não é um objecto JSON'];
    $sha = strtolower(trim((string)($e['sha256'] ?? '')));
    if (!ai_st_sha_ok($sha)) return [null, 'sha256 em falta ou inválido'];
    [$g, $err] = ai_ds_group_fields($e);
    if ($err) return [null, $err];
    $meta = $e['meta'] ?? null;
    $mj = is_array($meta) && $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null;
    if ($mj !== null && strlen($mj) > 4000) return [null, 'meta com mais de 4 KB'];
    return [['sha256' => $sha, 'name' => ai_pj_text($e['name'] ?? ($e['path'] ?? ''), 512)] + $g + ['meta_json' => $mj], null];
}
// Modelo de caminho → campos: "{campaign}/{site}/{date}/{*}" aplicado ao nome original ("2025-vindima/quinta-a/20250912/IMG_1.jpg")
function ai_ds_template(string $tpl, string $name): array {
    $tpl = trim($tpl, " /");
    if ($tpl === '') return [];
    $parts = explode('/', $tpl);
    $segs = explode('/', trim($name, '/'));
    $o = [];
    foreach ($parts as $i => $p) {
        if (!isset($segs[$i])) break;
        if (preg_match('/^\{(campaign|site|date|video|sequence|frame)\}$/', $p, $m)) $o[$m[1] === 'date' ? 'acq_date' : $m[1]] = $segs[$i];
    }
    return $o;
}
function ai_ds_template_ok(string $tpl): bool {
    foreach (explode('/', trim($tpl, " /")) as $p) if ($p !== '' && !preg_match('/^\{(campaign|site|date|video|sequence|frame|\*)\}$/', $p)) return false;
    return true;
}
function ai_ds_ratios($r): array {
    $o = [];
    foreach (['train', 'val', 'test'] as $s) {
        $v = is_array($r) ? ($r[$s] ?? 0) : 0;
        if (!is_numeric($v) || $v < 0 || $v > 100) return [null, 'Proporções inválidas'];
        $o[$s] = (float)$v;
    }
    $t = array_sum($o);
    if ($t <= 0) return [null, 'Proporções: pelo menos um split com valor > 0'];
    return [array_map(fn($x) => $x / $t, $o), null];
}
function ai_ds_group_by($v): array {
    $list = is_array($v) ? $v : ($v === null || $v === '' ? [] : explode(',', (string)$v));
    $o = [];
    foreach ($list as $f) { $f = trim((string)$f); if ($f === '') continue; if (!isset(AI_DS_GROUPS[$f])) return [null, "Agrupamento desconhecido: $f"]; $o[$f] = true; }
    if (count($o) > 3) return [null, 'No máximo 3 campos de agrupamento'];
    return [array_keys($o), null];
}
// Divisão determinística por grupos. $items: [item_id => chave do grupo (null = sem grupo: fica sozinho)],
// $fixed: [chave => split] (grupos já com split, na divisão só dos que faltam). Devolve [item_id => split].
function ai_ds_auto_split(array $items, array $ratios, string $seed, array $fixed = []): array {
    $groups = [];
    foreach ($items as $id => $k) $groups[$k === null ? "\0#$id" : $k][] = $id;
    $n = count($items);
    $target = array_map(fn($r) => $r * $n, $ratios);
    $have = array_fill_keys(array_keys($ratios), 0);
    $out = [];
    foreach ($groups as $k => $ids) if (isset($fixed[$k])) { foreach ($ids as $id) $out[$id] = $fixed[$k]; $have[$fixed[$k]] = ($have[$fixed[$k]] ?? 0) + count($ids); unset($groups[$k]); }
    $keys = array_keys($groups);
    // grupos grandes primeiro (encaixam melhor), empates pela ordem pseudo-aleatória da semente
    usort($keys, fn($a, $b) => count($groups[$b]) <=> count($groups[$a]) ?: strcmp(hash('sha256', "$seed|$a"), hash('sha256', "$seed|$b")));
    foreach ($keys as $k) {
        $best = null;
        foreach ($ratios as $s => $r) {
            if ($r <= 0) continue;
            $def = ($target[$s] - $have[$s]) / max(1, $target[$s]);
            if ($best === null || $def > $bestDef) { $best = $s; $bestDef = $def; }
        }
        foreach ($groups[$k] as $id) $out[$id] = $best;
        $have[$best] += count($groups[$k]);
    }
    return $out;
}
function ai_ds_json($v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); }
// Linha do manifesto (ordem de campos fixa → o manifesto regenera-se igual, byte a byte)
function ai_ds_manifest_line(array $r): string {
    $ext = strtolower((string)pathinfo((string)$r['name'], PATHINFO_EXTENSION));
    $ext = preg_match('/^[a-z0-9]{1,8}$/', $ext) ? '.' . $ext : '';
    $o = ['sha256' => $r['sha256'], 'path' => $r['split'] . '/' . $r['sha256'] . $ext, 'size' => (int)$r['size'], 'split' => $r['split'],
          'name' => (string)$r['name'], 'collection' => (int)$r['collection_id']];
    foreach (['campaign', 'site', 'acq_date', 'video', 'sequence'] as $k) if ($r[$k] !== null && $r[$k] !== '') $o[$k] = (string)$r[$k];
    if ($r['frame'] !== null) $o['frame'] = (int)$r['frame'];
    return ai_ds_json($o) . "\n";
}

// ── base de dados ──
function ai_ds_sqlite(PDO $pdo): bool { return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'; }
function ai_ds_ignore(PDO $pdo): string { return ai_ds_sqlite($pdo) ? 'INSERT OR IGNORE' : 'INSERT IGNORE'; }
function ai_ds_schema(PDO $pdo): void {
    if (ai_ds_sqlite($pdo)) {
        foreach ([
            "CREATE TABLE IF NOT EXISTS aiimg_collections (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INT NOT NULL, name TEXT NOT NULL COLLATE NOCASE, description TEXT NULL,
                modality TEXT NOT NULL DEFAULT 'rgb', provenance_json TEXT NULL, created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (project_id, name))",
            "CREATE TABLE IF NOT EXISTS aiimg_items (id INTEGER PRIMARY KEY AUTOINCREMENT, collection_id INT NOT NULL, sha256 TEXT NOT NULL, size INT NOT NULL, name TEXT NOT NULL DEFAULT '',
                campaign TEXT NULL, site TEXT NULL, acq_date TEXT NULL, video TEXT NULL, sequence TEXT NULL, frame INT NULL, meta_json TEXT NULL,
                created_by INT NULL, created_at TEXT NOT NULL, UNIQUE (collection_id, sha256))",
            "CREATE INDEX IF NOT EXISTS idx_items_sha ON aiimg_items (sha256)",
            "CREATE TABLE IF NOT EXISTS aiimg_datasets (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INT NOT NULL, name TEXT NOT NULL COLLATE NOCASE, description TEXT NULL,
                owner_id INT NOT NULL, modality TEXT NOT NULL DEFAULT 'rgb', tags_json TEXT NULL, provenance_json TEXT NULL, ontology_json TEXT NULL, asset_id INT NULL,
                created_by INT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (project_id, name))",
            "CREATE TABLE IF NOT EXISTS aiimg_ds_versions (id INTEGER PRIMARY KEY AUTOINCREMENT, dataset_id INT NOT NULL, number INT NULL, status TEXT NOT NULL DEFAULT 'draft',
                base_version_id INT NULL, notes TEXT NULL, group_by TEXT NULL, split_json TEXT NULL, header_json TEXT NULL, manifest_key TEXT NULL, manifest_sha256 TEXT NULL,
                manifest_size INT NULL, item_count INT NULL, counts_json TEXT NULL, leakage_json TEXT NULL, created_by INT NULL, created_at TEXT NOT NULL,
                published_by INT NULL, published_at TEXT NULL, UNIQUE (dataset_id, number))",
            "CREATE TABLE IF NOT EXISTS aiimg_ds_members (version_id INT NOT NULL, item_id INT NOT NULL, split TEXT NOT NULL DEFAULT 'none', PRIMARY KEY (version_id, item_id))",
            "CREATE INDEX IF NOT EXISTS idx_members_item ON aiimg_ds_members (item_id)",
        ] as $q) $pdo->exec($q);
        return;
    }
    $o = "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    $mods = "'" . implode("','", array_keys(AI_DS_MODALITIES)) . "'";
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_collections (
        id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, name VARCHAR(120) NOT NULL, description TEXT NULL, modality ENUM($mods) NOT NULL DEFAULT 'rgb',
        provenance_json TEXT NULL, created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE KEY uk_name (project_id, name)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_items (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, collection_id INT NOT NULL, sha256 CHAR(64) NOT NULL, size BIGINT NOT NULL, name VARCHAR(512) NOT NULL DEFAULT '',
        campaign VARCHAR(160) NULL, site VARCHAR(160) NULL, acq_date VARCHAR(10) NULL, video VARCHAR(160) NULL, sequence VARCHAR(160) NULL, frame INT NULL, meta_json TEXT NULL,
        created_by INT NULL, created_at DATETIME NOT NULL, UNIQUE KEY uk_item (collection_id, sha256), INDEX idx_sha (sha256),
        INDEX idx_grp (collection_id, campaign, site, acq_date)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_datasets (
        id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, name VARCHAR(120) NOT NULL, description TEXT NULL, owner_id INT NOT NULL,
        modality ENUM($mods) NOT NULL DEFAULT 'rgb', tags_json TEXT NULL, provenance_json TEXT NULL, ontology_json MEDIUMTEXT NULL, asset_id INT NULL,
        created_by INT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE KEY uk_name (project_id, name), INDEX idx_asset (asset_id)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ds_versions (
        id INT AUTO_INCREMENT PRIMARY KEY, dataset_id INT NOT NULL, number INT NULL, status ENUM('draft','published') NOT NULL DEFAULT 'draft',
        base_version_id INT NULL, notes TEXT NULL, group_by VARCHAR(60) NULL, split_json TEXT NULL, header_json MEDIUMTEXT NULL, manifest_key VARCHAR(255) NULL,
        manifest_sha256 CHAR(64) NULL, manifest_size BIGINT NULL, item_count INT NULL, counts_json TEXT NULL, leakage_json TEXT NULL,
        created_by INT NULL, created_at DATETIME NOT NULL, published_by INT NULL, published_at DATETIME NULL,
        UNIQUE KEY uk_number (dataset_id, number), INDEX idx_ds (dataset_id, status)) $o");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aiimg_ds_members (
        version_id INT NOT NULL, item_id BIGINT NOT NULL, split ENUM('train','val','test','none') NOT NULL DEFAULT 'none',
        PRIMARY KEY (version_id, item_id), INDEX idx_item (item_id), INDEX idx_split (version_id, split)) $o");
}
// Filtro de itens (alias i) → [condições SQL, argumentos]
function ai_ds_where(array $f, string $a = 'i'): array {
    $w = $args = [];
    if (!empty($f['collection_id'])) { $w[] = "$a.collection_id=?"; $args[] = (int)$f['collection_id']; }
    foreach (['campaign', 'site', 'video', 'sequence', 'acq_date'] as $k) {
        if (!array_key_exists($k, $f) || $f[$k] === null) continue;
        $v = ai_pj_text($f[$k], 160);
        if ($v === '' && $f[$k] !== '') continue;
        if ($f[$k] === '') $w[] = "$a.$k IS NULL";   // "" = sem valor
        else { $w[] = "$a.$k=?"; $args[] = $v; }
    }
    if (!empty($f['date_from'])) { [$d] = ai_ds_date($f['date_from']); if ($d) { $w[] = "$a.acq_date>=?"; $args[] = $d; } }
    if (!empty($f['date_to'])) { [$d] = ai_ds_date($f['date_to']); if ($d) { $w[] = "$a.acq_date<=?"; $args[] = $d; } }
    if (($q = ai_pj_text($f['q'] ?? '', 200)) !== '') {
        if (ai_st_sha_ok(strtolower($q)) || preg_match('/^[0-9a-f]{8,63}$/', strtolower($q))) { $w[] = "$a.sha256 LIKE ?"; $args[] = strtolower($q) . '%'; }
        else { $w[] = "$a.name LIKE ? ESCAPE '!'"; $args[] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%'; }
    }
    if (isset($f['item_ids']) && is_array($f['item_ids'])) {
        $ids = array_slice(array_values(array_unique(array_map('intval', $f['item_ids']))), 0, 5000);
        $w[] = $ids ? "$a.id IN (" . implode(',', $ids) . ")" : '1=0';
    }
    return [$w, $args];
}
function ai_ds_published_lock(string $a = 'i'): string {   // itens numa versão publicada: metadados fixos
    return "$a.id IN (SELECT m.item_id FROM aiimg_ds_members m JOIN aiimg_ds_versions v ON v.id=m.version_id WHERE v.status='published')";
}
function ai_ds_coll_ctx(PDO $pdo, int $cid, int $uid, bool $isAdmin): array {
    $c = $cid > 0 ? ai_pj_row($pdo, "SELECT * FROM aiimg_collections WHERE id=?", [$cid]) : null;
    $p = $c ? ai_pj_ctx_or_null($pdo, (int)$c['project_id'], $uid, $isAdmin) : null;
    if (!$p) ai_pj_fail(404, 'Colecção não encontrada');
    return ['c' => $c, 'p' => $p];
}
/** O que impede apagar uma colecção e em que versões de trabalho estão as imagens dela.
 *  Devolve ['blocks' => [motivos], 'drafts' => [[nome, imagens]], 'items' => n]. Datasets que a pessoa não vê aparecem sem nome. */
function ai_ds_coll_usage(PDO $pdo, int $cid, int $uid, bool $isAdmin): array {
    $q = function (string $sql, array $a) use ($pdo): array { $st = $pdo->prepare($sql); $st->execute($a); return $st->fetchAll(PDO::FETCH_ASSOC); };
    $name = function (int $did) use ($pdo, $uid, $isAdmin): string {
        try { return '«' . ai_ds_ctx($pdo, $did, $uid, $isAdmin)['d']['name'] . '»'; } catch (AiPjError $e) { return 'um dataset de outro projecto'; }
    };
    $blocks = $drafts = $pub = [];
    foreach ($q("SELECT v.dataset_id, v.number, v.status, COUNT(*) AS n FROM aiimg_items i JOIN aiimg_ds_members m ON m.item_id=i.id JOIN aiimg_ds_versions v ON v.id=m.version_id
                 WHERE i.collection_id=? GROUP BY v.id, v.dataset_id, v.number, v.status ORDER BY v.dataset_id, v.number", [$cid]) as $r) {
        if ($r['status'] === 'published') $pub[(int)$r['dataset_id']][] = 'v' . $r['number'];
        else $drafts[] = ['name' => $name((int)$r['dataset_id']), 'items' => (int)$r['n']];
    }
    foreach ($pub as $did => $vs) $blocks[] = 'há imagens em versões publicadas de ' . $name($did) . ' (' . implode(', ', $vs) . '), que são imutáveis';
    if (function_exists('ai_agg_is')) foreach ($q("SELECT DISTINCT v.dataset_id FROM aiimg_agg_members g JOIN aiimg_ds_versions v ON v.id=g.version_id
                 WHERE v.status='draft' AND (g.src_collection_id=? OR g.item_id IN (SELECT id FROM aiimg_items WHERE collection_id=?))", [$cid, $cid]) as $r)
        $blocks[] = 'é usada na versão de trabalho do agregado ' . $name((int)$r['dataset_id']) . ': retira lá a origem primeiro';
    if (function_exists('ai_io_schema') && $q("SELECT o.id FROM aiimg_io o LEFT JOIN aiimg_jobs j ON j.uuid=o.job_uuid
                 WHERE o.kind='import' AND o.collection_id=? AND (o.status='applying' OR (o.status='created' AND j.status IN ('queued','assigned','running'))) LIMIT 1", [$cid]))
        $blocks[] = 'há uma importação a decorrer ou por acabar de aplicar para esta colecção';
    if (function_exists('ai_pl_schema')) foreach ($q("SELECT t.config_json, p.name FROM aiimg_pl_triggers t JOIN aiimg_pipelines p ON p.id=t.pipeline_id WHERE t.kind='data' AND t.enabled=1", []) as $r)
        if ((int)(json_decode($r['config_json'], true)['collection_id'] ?? 0) === $cid) $blocks[] = 'um disparo activo de um pipeline espera por imagens desta colecção: desliga-o primeiro';
    return ['blocks' => array_values(array_unique($blocks)), 'drafts' => $drafts, 'items' => (int)$q("SELECT COUNT(*) AS n FROM aiimg_items WHERE collection_id=?", [$cid])[0]['n']];
}
// Dataset + acesso: projecto de origem (todas as capacidades do papel) ou projecto com que foi partilhado (só ver)
function ai_ds_ctx(PDO $pdo, int $did, int $uid, bool $isAdmin): array {
    $d = $did > 0 ? ai_pj_row($pdo, "SELECT * FROM aiimg_datasets WHERE id=?", [$did]) : null;
    if (!$d) ai_pj_fail(404, 'Dataset não encontrado');
    $home = ai_pj_ctx_or_null($pdo, (int)$d['project_id'], $uid, $isAdmin);
    $via = null;
    if (!$home && $d['asset_id']) {
        $st = $pdo->prepare("SELECT project_id FROM aiimg_project_refs WHERE asset_id=? AND mode='shared'");
        $st->execute([(int)$d['asset_id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pid) if (($c = ai_pj_ctx_or_null($pdo, (int)$pid, $uid, $isAdmin)) && ai_pj_can($c, 'view')) { $via = $c; break; }
    }
    if (!$home && !$via) ai_pj_fail(404, 'Dataset não encontrado');
    return ['d' => $d, 'id' => (int)$d['id'], 'home' => $home, 'via' => $via, 'caps' => $home ? $home['caps'] : ['view']];
}
function ai_ds_need(PDO $pdo, array $c, string $cap, int $uid, string $action): void {
    if ($c['home']) { ai_pj_need($pdo, $c['home'], $cap, $uid, $action); return; }
    if ($cap === 'view') return;
    ai_pj_audit($pdo, $uid, $c['via']['id'], 'denied', $action, ['cap' => $cap, 'dataset' => $c['d']['name'], 'why' => 'partilhado (só leitura)'], false);
    ai_pj_fail(403, 'Sem permissão: este dataset é partilhado com o teu projecto (só leitura); altera-se no projecto de origem');
}
function ai_ds_version_ctx(PDO $pdo, int $vid, int $uid, bool $isAdmin): array {
    $v = $vid > 0 ? ai_pj_row($pdo, "SELECT * FROM aiimg_ds_versions WHERE id=?", [$vid]) : null;
    if (!$v) ai_pj_fail(404, 'Versão não encontrada');
    return ai_ds_ctx($pdo, (int)$v['dataset_id'], $uid, $isAdmin) + ['v' => $v];
}
function ai_ds_draft(array $c): void {
    if ($c['v']['status'] !== 'draft') ai_pj_fail(409, 'Versão publicada: é imutável. Cria uma versão de trabalho a partir dela para alterar.');
}
function ai_ds_counts(PDO $pdo, int $vid): array {
    $o = array_fill_keys(array_keys(AI_DS_SPLITS), 0);
    $st = $pdo->prepare("SELECT split, COUNT(*) AS n FROM aiimg_ds_members WHERE version_id=? GROUP BY split");
    $st->execute([$vid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['split']] = (int)$r['n'];
    return $o + ['total' => array_sum($o)];
}
// Grupos (por campo e pela combinação usada na divisão) e imagens iguais em mais de um split
function ai_ds_leakage(PDO $pdo, int $vid, array $groupBy): array {
    $out = ['fields' => [], 'combo' => null, 'same_image' => 0, 'missing' => []];
    $j = "FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND m.split<>'none'";
    foreach (array_keys(AI_DS_GROUPS) as $k) {
        $st = $pdo->prepare("SELECT i.$k AS g, COUNT(DISTINCT m.split) AS ns, COUNT(*) AS n $j AND i.$k IS NOT NULL GROUP BY i.$k HAVING COUNT(DISTINCT m.split) > 1 ORDER BY COUNT(*) DESC");
        $st->execute([$vid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND i.$k IS NULL");
        $st->execute([$vid]);
        $out['missing'][$k] = (int)$st->fetchColumn();
        $out['fields'][$k] = ['groups' => count($rows), 'items' => array_sum(array_column($rows, 'n')), 'examples' => array_slice(array_column($rows, 'g'), 0, 5)];
    }
    if ($groupBy) {   // os NULL agrupam-se entre si (GROUP BY); só as imagens sem nenhum valor ficam de fora
        $cols = implode(', ', array_map(fn($k) => "i.$k", $groupBy));
        $any = '(' . implode(' OR ', array_map(fn($k) => "i.$k IS NOT NULL", $groupBy)) . ')';
        $st = $pdo->prepare("SELECT COUNT(*) FROM (SELECT $cols $j AND $any GROUP BY $cols HAVING COUNT(DISTINCT m.split) > 1) t");
        $st->execute([$vid]);
        $none = $pdo->prepare("SELECT COUNT(*) FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND NOT $any");
        $none->execute([$vid]);
        $out['combo'] = ['by' => $groupBy, 'groups' => (int)$st->fetchColumn(), 'ungrouped' => (int)$none->fetchColumn()];
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM (SELECT i.sha256 $j GROUP BY i.sha256 HAVING COUNT(DISTINCT m.split) > 1) t");
    $st->execute([$vid]);
    $out['same_image'] = (int)$st->fetchColumn();
    $out['blocking'] = ($out['combo']['groups'] ?? 0) > 0 || $out['same_image'] > 0;
    return $out;
}
function ai_ds_manifest_lines(PDO $pdo, int $vid): Generator {
    $st = $pdo->prepare("SELECT i.sha256, i.size, i.name, i.collection_id, i.campaign, i.site, i.acq_date, i.video, i.sequence, i.frame, m.split
                         FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? ORDER BY i.sha256, i.id");
    $st->execute([$vid]);
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) yield ai_ds_manifest_line($r);
}
function ai_ds_manifest_body(PDO $pdo, array $v): string {
    $b = $v['header_json'] . "\n";
    foreach (ai_ds_manifest_lines($pdo, (int)$v['id']) as $l) $b .= $l;
    return $b;
}
function ai_ds_version_public(array $v, callable $uname): array {
    return ['id' => (int)$v['id'], 'number' => $v['number'] === null ? null : (int)$v['number'], 'status' => $v['status'], 'notes' => (string)$v['notes'],
            'base_version_id' => $v['base_version_id'] === null ? null : (int)$v['base_version_id'],
            'group_by' => $v['group_by'] ? explode(',', $v['group_by']) : [], 'split' => json_decode((string)$v['split_json'], true),
            'manifest_key' => $v['manifest_key'], 'manifest_sha256' => $v['manifest_sha256'], 'manifest_size' => $v['manifest_size'] === null ? null : (int)$v['manifest_size'],
            'item_count' => $v['item_count'] === null ? null : (int)$v['item_count'], 'counts' => json_decode((string)$v['counts_json'], true),
            'leakage' => json_decode((string)$v['leakage_json'], true), 'created_by' => $v['created_by'] === null ? '' : $uname($v['created_by']), 'created_at' => $v['created_at'],
            'published_by' => $v['published_by'] === null ? null : $uname($v['published_by']), 'published_at' => $v['published_at']];
}
function ai_ds_item_public(array $r): array {
    return ['id' => (int)$r['id'], 'collection_id' => (int)$r['collection_id'], 'sha256' => $r['sha256'], 'size' => (int)$r['size'], 'name' => $r['name'],
            'campaign' => $r['campaign'], 'site' => $r['site'], 'acq_date' => $r['acq_date'], 'video' => $r['video'], 'sequence' => $r['sequence'],
            'frame' => $r['frame'] === null ? null : (int)$r['frame'], 'meta' => $r['meta_json'] ? json_decode($r['meta_json'], true) : null]
         + (array_key_exists('split', $r) ? ['split' => $r['split']] : []) + (array_key_exists('collection_name', $r) ? ['collection' => $r['collection_name']] : []);
}
// Valores distintos (com contagens) dos campos de agrupamento, para os filtros
function ai_ds_facets(PDO $pdo, string $from, array $args): array {
    $o = [];
    foreach (array_keys(AI_DS_GROUPS) as $k) {
        $st = $pdo->prepare("SELECT i.$k AS v, COUNT(*) AS n $from GROUP BY i.$k ORDER BY COUNT(*) DESC LIMIT 200");
        $st->execute($args);
        $o[$k] = array_map(fn($r) => ['v' => $r['v'], 'n' => (int)$r['n']], $st->fetchAll(PDO::FETCH_ASSOC));
    }
    return $o;
}
function ai_ds_page(array $get): int { return max(0, min(100000, (int)($get['page'] ?? 0))); }

// ── API (web; sessão já verificada). $store = ['put' => fn(bucket, key, body, sha256): ?erro, 'head' => fn(bucket, key): ?{sha256,size}] ──
function ai_ds_api(PDO $pdo, string $action, string $method, int $uid, bool $isAdmin, array $names, array $in, array $get, array $store = []): array {
    if (!in_array($action, AI_DS_GET, true) && $method !== 'POST') ai_pj_fail(405, 'POST');
    $uname = fn($id) => $names[(int)$id] ?? ('user' . (int)$id);
    $now = ai_pj_now();
    $filter = fn($src) => is_array($src['filter'] ?? null) ? $src['filter'] : $src;
    switch ($action) {
    case 'ds_overview': {
        $vis = ai_pj_visible($pdo, $uid, $isAdmin);
        $projects = [];
        foreach ($vis as $id => [$p, $role]) {
            $caps = ai_pj_caps($role, ai_pj_perms($p['perms_json']), $p['status'] === 'archived');
            $projects[] = ['id' => $id, 'name' => $p['name'], 'status' => $p['status'], 'role' => $role, 'can_edit' => in_array('edit_refs', $caps, true), 'can_publish' => in_array('publish', $caps, true)];
        }
        $pc = array_column($projects, null, 'id');
        $ids = array_keys($vis) ?: [0];
        $in_ = implode(',', array_map('intval', $ids));
        $cols = $pdo->query("SELECT c.*, (SELECT COUNT(*) FROM aiimg_items i WHERE i.collection_id=c.id) AS n, (SELECT COALESCE(SUM(size), 0) FROM aiimg_items i WHERE i.collection_id=c.id) AS bytes
                             FROM aiimg_collections c WHERE c.project_id IN ($in_) ORDER BY c.name")->fetchAll(PDO::FETCH_ASSOC);
        $ds = $pdo->query("SELECT d.*, 'home' AS via_mode, NULL AS via_project FROM aiimg_datasets d WHERE d.project_id IN ($in_)
                           UNION SELECT d.*, 'shared' AS via_mode, r.project_id AS via_project FROM aiimg_datasets d JOIN aiimg_project_refs r ON r.asset_id=d.asset_id
                           WHERE r.mode='shared' AND r.project_id IN ($in_) AND d.project_id NOT IN ($in_)")->fetchAll(PDO::FETCH_ASSOC);
        $seen = [];
        $dsOut = [];
        foreach ($ds as $d) {
            if (isset($seen[$d['id']])) continue;
            $seen[$d['id']] = true;
            $last = ai_pj_row($pdo, "SELECT number, item_count, published_at FROM aiimg_ds_versions WHERE dataset_id=? AND status='published' ORDER BY number DESC LIMIT 1", [(int)$d['id']]);
            $draft = ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? AND status='draft'", [(int)$d['id']]);
            $home = ai_pj_row($pdo, "SELECT name FROM aiimg_projects WHERE id=?", [(int)$d['project_id']]);
            $dsOut[] = ['id' => (int)$d['id'], 'name' => $d['name'], 'description' => (string)$d['description'], 'project_id' => (int)$d['project_id'], 'project' => $home['name'] ?? '',
                        'shared' => $d['via_mode'] === 'shared', 'via' => $d['via_project'] ? ($pc[(int)$d['via_project']]['name'] ?? '') : null,
                        'owner' => $uname($d['owner_id']), 'modality' => $d['modality'], 'tags' => json_decode((string)$d['tags_json'], true) ?: [],
                        'latest' => $last ? ['number' => (int)$last['number'], 'items' => (int)$last['item_count'], 'at' => $last['published_at']] : null,
                        'draft_id' => $draft ? (int)$draft['id'] : null, 'updated_at' => $d['updated_at'], 'aggregate' => function_exists('ai_agg_is') && ai_agg_is($pdo, (int)$d['id'])];
        }
        usort($dsOut, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return ['projects' => $projects, 'collections' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'description' => (string)$c['description'],
                    'project_id' => (int)$c['project_id'], 'project' => $pc[(int)$c['project_id']]['name'] ?? '', 'modality' => $c['modality'],
                    'provenance' => json_decode((string)$c['provenance_json'], true) ?: (object)[], 'items' => (int)$c['n'], 'bytes' => (int)$c['bytes'],
                    'can_edit' => $pc[(int)$c['project_id']]['can_edit'] ?? false, 'created_by' => $c['created_by'] === null ? '' : $uname($c['created_by']), 'updated_at' => $c['updated_at']], $cols),
                'datasets' => $dsOut, 'modalities' => AI_DS_MODALITIES, 'splits' => AI_DS_SPLITS, 'groups' => AI_DS_GROUPS, 'provenance_fields' => AI_DS_PROV];
    }
    case 'collection_save': {
        $cid = (int)($in['id'] ?? 0);
        if ($cid) { $cc = ai_ds_coll_ctx($pdo, $cid, $uid, $isAdmin); $p = $cc['p']; }
        else { $p = ai_pj_ctx($pdo, (int)($in['project_id'] ?? 0), $uid, $isAdmin); $cc = null; }
        ai_pj_need($pdo, $p, 'edit_refs', $uid, 'collection_save');
        [$name, $e] = ai_pj_name($in['name'] ?? '', 120);
        if ($e) ai_pj_fail(422, $e);
        $mod = ai_ds_modality($in['modality'] ?? 'rgb');
        if (!$mod) ai_pj_fail(422, 'Modalidade desconhecida');
        if (ai_pj_row($pdo, "SELECT id FROM aiimg_collections WHERE project_id=? AND LOWER(name)=LOWER(?) AND id<>?", [$p['id'], $name, $cid])) ai_pj_fail(409, 'Já existe uma colecção com esse nome no projecto');
        $prov = ai_ds_prov($in['provenance'] ?? []);
        $vals = [$name, ai_pj_text($in['description'] ?? '', 4000, true), $mod, $prov ? ai_ds_json($prov) : null];
        if ($cc) {
            $pdo->prepare("UPDATE aiimg_collections SET name=?, description=?, modality=?, provenance_json=?, updated_at=? WHERE id=?")->execute(array_merge($vals, [$now, $cid]));
            ai_pj_audit($pdo, $uid, $p['id'], 'collection.update', "collection:$cid", ['name' => $name]);
        } else {
            $pdo->prepare("INSERT INTO aiimg_collections (name, description, modality, provenance_json, project_id, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)")
                ->execute(array_merge($vals, [$p['id'], $uid, $now, $now]));
            $cid = (int)$pdo->lastInsertId();
            ai_pj_audit($pdo, $uid, $p['id'], 'collection.create', "collection:$cid", ['name' => $name, 'modality' => $mod]);
        }
        return ['ok' => true, 'id' => $cid];
    }
    case 'collection_get': {
        $cc = ai_ds_coll_ctx($pdo, (int)($get['id'] ?? 0), $uid, $isAdmin);
        $c = $cc['c'];
        $f = json_decode((string)($get['filter'] ?? ''), true) ?: [];
        $f['collection_id'] = (int)$c['id'];
        [$w, $args] = ai_ds_where($f);
        $from = "FROM aiimg_items i WHERE " . implode(' AND ', $w);
        $st = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(i.size), 0) $from");
        $st->execute($args);
        [$total, $bytes] = $st->fetch(PDO::FETCH_NUM);
        $page = ai_ds_page($get);
        $st = $pdo->prepare("SELECT i.* $from ORDER BY i.id LIMIT " . AI_DS_PAGE . " OFFSET " . ($page * AI_DS_PAGE));
        $st->execute($args);
        $items = $st->fetchAll(PDO::FETCH_ASSOC);
        $use = [];
        if ($items) {
            $ids = implode(',', array_map(fn($r) => (int)$r['id'], $items));
            foreach ($pdo->query("SELECT m.item_id, COUNT(DISTINCT v.dataset_id) AS d, MAX(CASE WHEN v.status='published' THEN 1 ELSE 0 END) AS locked
                                  FROM aiimg_ds_members m JOIN aiimg_ds_versions v ON v.id=m.version_id WHERE m.item_id IN ($ids) GROUP BY m.item_id")->fetchAll(PDO::FETCH_ASSOC) as $r)
                $use[(int)$r['item_id']] = ['datasets' => (int)$r['d'], 'locked' => (bool)(int)$r['locked']];
        }
        $all = ai_ds_facets($pdo, "FROM aiimg_items i WHERE i.collection_id=?", [(int)$c['id']]);
        $dr = ai_pj_row($pdo, "SELECT MIN(acq_date) AS a, MAX(acq_date) AS b FROM aiimg_items WHERE collection_id=?", [(int)$c['id']]);
        return ['collection' => ['id' => (int)$c['id'], 'name' => $c['name'], 'description' => (string)$c['description'], 'modality' => $c['modality'],
                    'provenance' => json_decode((string)$c['provenance_json'], true) ?: (object)[], 'project_id' => (int)$c['project_id'], 'project' => $cc['p']['p']['name'],
                    'can_edit' => ai_pj_can($cc['p'], 'edit_refs'), 'can_delete' => ai_pj_can($cc['p'], 'edit_meta'), 'created_by' => $c['created_by'] === null ? '' : $uname($c['created_by']), 'created_at' => $c['created_at']],
                'total' => (int)$total, 'bytes' => (int)$bytes, 'page' => $page, 'page_size' => AI_DS_PAGE,
                'items' => array_map(fn($r) => ai_ds_item_public($r) + ['datasets' => $use[(int)$r['id']]['datasets'] ?? 0, 'locked' => $use[(int)$r['id']]['locked'] ?? false], $items),
                'facets' => $all, 'dates' => ['from' => $dr['a'] ?? null, 'to' => $dr['b'] ?? null]];
    }
    case 'collection_import': {   // originais já no ai-raw (índice do Storage): linhas JSONL ou um prefixo do nome original
        $cc = ai_ds_coll_ctx($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $cc['p'], 'edit_refs', $uid, 'collection_import');
        $cid = (int)$cc['c']['id'];
        [$def, $e] = ai_ds_group_fields(is_array($in['defaults'] ?? null) ? $in['defaults'] : []);
        if ($e) ai_pj_fail(422, 'Valores por omissão: ' . $e);
        $tpl = (string)($in['template'] ?? '');
        if (!ai_ds_template_ok($tpl)) ai_pj_fail(422, 'Modelo de caminho inválido (use {campaign}, {site}, {date}, {video}, {sequence}, {frame} ou {*} separados por /)');
        $rows = $errors = [];
        $rejected = 0;
        if (($in['mode'] ?? 'lines') === 'store') {
            $pre = ai_pj_text($in['prefix'] ?? '', 400);
            $st = $pdo->prepare("SELECT sha256, size, name FROM aiimg_store_objects WHERE bucket='ai-raw' AND COALESCE(name, '') LIKE ? ESCAPE '!' ORDER BY name LIMIT " . (AI_DS_IMPORT_MAX + 1));
            $st->execute([str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $pre) . '%']);
            $found = $st->fetchAll(PDO::FETCH_ASSOC);
            if (count($found) > AI_DS_IMPORT_MAX) ai_pj_fail(413, 'Mais de ' . AI_DS_IMPORT_MAX . ' originais com esse prefixo: usa um prefixo mais estreito');
            foreach ($found as $o) {
                [$r, $e] = ai_ds_item_line(['sha256' => $o['sha256'], 'name' => (string)$o['name']] + ai_ds_template($tpl, (string)$o['name']));
                if ($e) { $rejected++; if (count($errors) < 20) $errors[] = $o['name'] . ': ' . $e; continue; }
                $rows[$r['sha256']] = $r + ['size' => (int)$o['size']];
            }
        } else {
            $lines = $in['lines'] ?? null;
            if (is_string($lines)) $lines = preg_split('/\r?\n/', $lines);
            if (!is_array($lines)) ai_pj_fail(422, 'Linhas em falta');
            $lines = array_values(array_filter($lines, fn($l) => !(is_string($l) && trim($l) === '')));
            if (count($lines) > AI_DS_IMPORT_MAX) ai_pj_fail(413, 'No máximo ' . AI_DS_IMPORT_MAX . ' linhas por importação');
            $cand = [];
            foreach ($lines as $n => $l) {
                $e = is_string($l) ? json_decode($l, true) : $l;
                if (is_array($e) && !isset($e['sha256']) && isset($e['type'])) continue;   // cabeçalho de um manifesto
                if (is_array($e) && $tpl !== '') $e += ai_ds_template($tpl, (string)($e['name'] ?? ($e['path'] ?? '')));
                [$r, $err] = ai_ds_item_line($e);
                if ($err) { $rejected++; if (count($errors) < 20) $errors[] = 'linha ' . ($n + 1) . ': ' . $err; continue; }
                $cand[$r['sha256']] = $r;
            }
            foreach (array_chunk(array_keys($cand), 500) as $chunk) {   // só originais que existem no ai-raw (tamanho e nome do índice)
                $st = $pdo->prepare("SELECT sha256, MAX(size) AS size, MAX(name) AS name FROM aiimg_store_objects WHERE bucket='ai-raw' AND sha256 IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") GROUP BY sha256");
                $st->execute($chunk);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) $rows[$o['sha256']] = $cand[$o['sha256']] + ['size' => (int)$o['size']] + ($cand[$o['sha256']]['name'] === '' ? ['_name' => (string)$o['name']] : []);
            }
            foreach (array_diff_key($cand, $rows) as $sha => $_) { $rejected++; if (count($errors) < 20) $errors[] = substr($sha, 0, 12) . '…: não está no ai-raw (envia primeiro os originais, ex.: pk_aiimage_worker store ingest)'; }
        }
        $ins = $pdo->prepare(ai_ds_ignore($pdo) . " INTO aiimg_items (collection_id, sha256, size, name, campaign, site, acq_date, video, sequence, frame, meta_json, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $added = 0;
        $pdo->beginTransaction();
        foreach ($rows as $r) {
            if (isset($r['_name'])) $r['name'] = ai_pj_text($r['_name'], 512);
            foreach (['campaign', 'site', 'acq_date', 'video', 'sequence', 'frame'] as $k) if ($r[$k] === null) $r[$k] = $def[$k];
            $ins->execute([$cid, $r['sha256'], $r['size'], $r['name'], $r['campaign'], $r['site'], $r['acq_date'], $r['video'], $r['sequence'], $r['frame'], $r['meta_json'], $uid, $now]);
            $added += $ins->rowCount();
        }
        $pdo->prepare("UPDATE aiimg_collections SET updated_at=? WHERE id=?")->execute([$now, $cid]);
        ai_pj_audit($pdo, $uid, $cc['p']['id'], 'collection.import', "collection:$cid", ['name' => $cc['c']['name'], 'added' => $added, 'existing' => count($rows) - $added, 'rejected' => $rejected]);
        $pdo->commit();
        return ['ok' => true, 'added' => $added, 'existing' => count($rows) - $added, 'rejected' => $rejected, 'errors' => $errors];
    }
    case 'collection_items_meta':
    case 'collection_items_remove': {
        $cc = ai_ds_coll_ctx($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $cc['p'], 'edit_refs', $uid, $action);
        $f = $filter($in);
        $f['collection_id'] = (int)$cc['c']['id'];
        [$w, $args] = ai_ds_where($f);
        $wl = implode(' AND ', $w);
        $st = $pdo->prepare("SELECT COUNT(*) FROM aiimg_items i WHERE $wl AND " . ai_ds_published_lock());
        $st->execute($args);
        $locked = (int)$st->fetchColumn();
        $sel = "SELECT i.id FROM aiimg_items i WHERE $wl AND NOT " . ai_ds_published_lock();
        if ($action === 'collection_items_meta') {
            $set = is_array($in['set'] ?? null) ? $in['set'] : [];
            $set = array_intersect_key($set, AI_DS_GROUPS + ['frame' => 1]);
            if (!$set) ai_pj_fail(422, 'Nada para alterar');
            [$g, $e] = ai_ds_group_fields($set);
            if ($e) ai_pj_fail(422, $e);
            $cols = array_keys($set);
            $st = $pdo->prepare("UPDATE aiimg_items SET " . implode(', ', array_map(fn($k) => "$k=?", $cols)) . " WHERE id IN (SELECT id FROM ($sel) t)");
            $st->execute(array_merge(array_map(fn($k) => $g[$k], $cols), $args));
            $n = $st->rowCount();
            ai_pj_audit($pdo, $uid, $cc['p']['id'], 'collection.meta', "collection:{$cc['c']['id']}", ['name' => $cc['c']['name'], 'items' => $n, 'set' => array_intersect_key($g, $set), 'locked' => $locked]);
            return ['ok' => true, 'updated' => $n, 'locked' => $locked];
        }
        $ids = $pdo->prepare($sel);
        $ids->execute($args);
        $ids = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
        $pdo->beginTransaction();
        foreach (array_chunk($ids, 1000) as $ch) {
            $l = implode(',', $ch);
            $pdo->exec("DELETE FROM aiimg_ds_members WHERE item_id IN ($l)");   // só versões de trabalho (as publicadas bloqueiam acima)
            $pdo->exec("DELETE FROM aiimg_items WHERE id IN ($l)");
        }
        ai_pj_audit($pdo, $uid, $cc['p']['id'], 'collection.remove', "collection:{$cc['c']['id']}", ['name' => $cc['c']['name'], 'items' => count($ids), 'locked' => $locked, 'files' => 'ficheiros no MinIO intactos']);
        $pdo->commit();
        return ['ok' => true, 'removed' => count($ids), 'locked' => $locked];
    }
    case 'collection_delete': {   // {id, check: true} → o que implica; {id, confirm: nome} → apaga só registos: os ficheiros no MinIO e as anotações ficam
        $cc = ai_ds_coll_ctx($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        ai_pj_need($pdo, $cc['p'], 'edit_meta', $uid, 'collection_delete');
        $cid = (int)$cc['c']['id'];
        if (!empty($in['check'])) return ai_ds_coll_usage($pdo, $cid, $uid, $isAdmin);
        if ((string)($in['confirm'] ?? '') !== $cc['c']['name']) ai_pj_fail(422, 'Escreve o nome da colecção para confirmar');
        $pdo->beginTransaction();
        try {
            $u = ai_ds_coll_usage($pdo, $cid, $uid, $isAdmin);
            if ($u['blocks']) ai_pj_fail(409, 'Não se pode apagar: ' . implode('; ', $u['blocks']));
            $pdo->prepare("DELETE FROM aiimg_ds_members WHERE item_id IN (SELECT id FROM aiimg_items WHERE collection_id=?)")->execute([$cid]);   // só versões de trabalho (as publicadas impedem acima)
            $pdo->prepare("DELETE FROM aiimg_items WHERE collection_id=?")->execute([$cid]);
            if (function_exists('ai_ex_schema')) $pdo->prepare("DELETE FROM aiimg_ex_tags WHERE owner_kind='collection' AND owner_id=?")->execute([$cid]);
            if (function_exists('ai_io_schema')) $pdo->prepare("UPDATE aiimg_io SET collection_name=COALESCE(collection_name, ?), collection_id=NULL WHERE collection_id=?")->execute([$cc['c']['name'], $cid]);   // o relatório fica; uma importação por aplicar cria a colecção de novo
            $pdo->prepare("DELETE FROM aiimg_collections WHERE id=?")->execute([$cid]);
            ai_pj_audit($pdo, $uid, $cc['p']['id'], 'collection.delete', "collection:$cid", ['name' => $cc['c']['name'], 'items' => $u['items'], 'drafts' => count($u['drafts']), 'files' => 'ficheiros no MinIO intactos']);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        return ['ok' => true, 'items' => $u['items']];
    }
    case 'dataset_save': {
        $did = (int)($in['id'] ?? 0);
        $c = $did ? ai_ds_ctx($pdo, $did, $uid, $isAdmin) : null;
        if ($c) ai_ds_need($pdo, $c, 'edit_refs', $uid, 'dataset_save');
        $p = $c ? $c['home'] : ai_pj_ctx($pdo, (int)($in['project_id'] ?? 0), $uid, $isAdmin);
        if (!$c) ai_pj_need($pdo, $p, 'edit_refs', $uid, 'dataset_save');
        [$name, $e] = ai_pj_name($in['name'] ?? '', 120);
        if ($e) ai_pj_fail(422, $e);
        $mod = ai_ds_modality($in['modality'] ?? 'rgb');
        if (!$mod) ai_pj_fail(422, 'Modalidade desconhecida');
        [$tags, $e] = ai_pj_tags($in['tags'] ?? []);
        if ($e) ai_pj_fail(422, $e);
        [$ont, $e] = ai_ds_ontology($in['ontology'] ?? null);
        if ($e) ai_pj_fail(422, $e);
        if (function_exists('ai_on_guard_dataset_ontology')) $ont = ai_on_guard_dataset_ontology($pdo, $c, $ont);
        $prov = ai_ds_prov($in['provenance'] ?? []);
        $owner = $c ? (int)$c['d']['owner_id'] : $uid;
        if (isset($in['owner_id']) && (int)$in['owner_id'] !== $owner) {
            if (!isset($names[(int)$in['owner_id']])) ai_pj_fail(404, 'Utilizador do PK desconhecido');
            ai_pj_need($pdo, $p, 'edit_meta', $uid, 'dataset_owner');
            $owner = (int)$in['owner_id'];
        }
        if (ai_pj_row($pdo, "SELECT id FROM aiimg_datasets WHERE project_id=? AND LOWER(name)=LOWER(?) AND id<>?", [$p['id'], $name, $did])) ai_pj_fail(409, 'Já existe um dataset com esse nome no projecto');
        if (ai_pj_row($pdo, "SELECT id FROM aiimg_assets WHERE home_project_id=? AND kind='dataset' AND name=? AND id<>?", [$p['id'], $name, (int)($c['d']['asset_id'] ?? 0)]))
            ai_pj_fail(409, 'Já existe no projecto um registo de dataset com esse nome (página Projects)');
        $vals = [$name, ai_pj_text($in['description'] ?? '', 4000, true), $owner, $mod, $tags ? ai_ds_json($tags) : null, $prov ? ai_ds_json($prov) : null, ai_ds_json($ont)];
        $pdo->beginTransaction();
        if ($c) {
            $d = $c['d'];
            $pdo->prepare("UPDATE aiimg_datasets SET name=?, description=?, owner_id=?, modality=?, tags_json=?, provenance_json=?, ontology_json=?, updated_at=? WHERE id=?")->execute(array_merge($vals, [$now, $did]));
            if ($d['asset_id']) $pdo->prepare("UPDATE aiimg_assets SET name=?, description=?, updated_at=? WHERE id=?")->execute([$name, $vals[1], $now, (int)$d['asset_id']]);
            $chg = [];
            foreach (['name' => 0, 'description' => 1, 'owner_id' => 2, 'modality' => 3, 'tags_json' => 4, 'provenance_json' => 5, 'ontology_json' => 6] as $k => $i) if ((string)$d[$k] !== (string)$vals[$i]) $chg[] = $k;
            if ($chg) ai_pj_audit($pdo, $uid, $p['id'], 'dataset.update', "dataset:$did", ['name' => $name, 'changed' => $chg] + (in_array('owner_id', $chg, true) ? ['owner' => $uname($owner)] : []));
        } else {
            $pdo->prepare("INSERT INTO aiimg_datasets (name, description, owner_id, modality, tags_json, provenance_json, ontology_json, project_id, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                ->execute(array_merge($vals, [$p['id'], $uid, $now, $now]));
            $did = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO aiimg_assets (kind, name, version, description, bucket, okey, home_project_id, created_by, created_at, updated_at) VALUES ('dataset',?,'',?,'ai-datasets',?,?,?,?,?)")
                ->execute([$name, $vals[1], "datasets/$did/", $p['id'], $uid, $now, $now]);
            $aid = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO aiimg_project_refs (project_id, asset_id, mode, added_by, added_at) VALUES (?,?,'home',?,?)")->execute([$p['id'], $aid, $uid, $now]);
            $pdo->prepare("UPDATE aiimg_datasets SET asset_id=? WHERE id=?")->execute([$aid, $did]);
            $pdo->prepare("INSERT INTO aiimg_ds_versions (dataset_id, status, created_by, created_at) VALUES (?,'draft',?,?)")->execute([$did, $uid, $now]);
            ai_pj_audit($pdo, $uid, $p['id'], 'dataset.create', "dataset:$did", ['name' => $name, 'modality' => $mod]);
        }
        ai_pj_touch($pdo, $p['id']);
        $pdo->commit();
        return ['ok' => true, 'id' => $did];
    }
    case 'dataset_get': {
        $c = ai_ds_ctx($pdo, (int)($get['id'] ?? 0), $uid, $isAdmin);
        $d = $c['d'];
        $st = $pdo->prepare("SELECT * FROM aiimg_ds_versions WHERE dataset_id=? ORDER BY status='draft' DESC, number DESC");
        $st->execute([$c['id']]);
        $vers = array_map(fn($v) => ai_ds_version_public($v, $uname) + ($v['status'] === 'draft' ? ['counts' => ai_ds_counts($pdo, (int)$v['id'])] : []), $st->fetchAll(PDO::FETCH_ASSOC));
        $shared = [];
        if ($d['asset_id']) {
            $st = $pdo->prepare("SELECT p.name FROM aiimg_project_refs r JOIN aiimg_projects p ON p.id=r.project_id WHERE r.asset_id=? AND r.mode='shared' ORDER BY p.name");
            $st->execute([(int)$d['asset_id']]);
            $shared = $st->fetchAll(PDO::FETCH_COLUMN);
        }
        $users = [];
        if ($c['home'] && ai_pj_can($c['home'], 'edit_meta')) { foreach ($names as $id => $n) $users[] = ['id' => (int)$id, 'name' => $n]; usort($users, fn($a, $b) => strcasecmp($a['name'], $b['name'])); }
        $hp = ai_pj_row($pdo, "SELECT name FROM aiimg_projects WHERE id=?", [(int)$d['project_id']]);
        return ['dataset' => ['id' => $c['id'], 'name' => $d['name'], 'description' => (string)$d['description'], 'project_id' => (int)$d['project_id'], 'project' => $hp['name'] ?? '',
                    'owner_id' => (int)$d['owner_id'], 'owner' => $uname($d['owner_id']), 'modality' => $d['modality'], 'tags' => json_decode((string)$d['tags_json'], true) ?: [],
                    'provenance' => json_decode((string)$d['provenance_json'], true) ?: (object)[], 'ontology' => json_decode((string)$d['ontology_json'], true) ?: ['classes' => []],
                    'created_by' => $d['created_by'] === null ? '' : $uname($d['created_by']), 'created_at' => $d['created_at'], 'updated_at' => $d['updated_at'],
                    'shared_with' => $shared, 'via' => $c['via'] ? $c['via']['p']['name'] : null, 'caps' => $c['caps'],
                    'aggregate' => function_exists('ai_agg_is') && ai_agg_is($pdo, $c['id'])],
                'versions' => $vers, 'users' => $users];
    }
    case 'dataset_delete': {   // só sem versões publicadas (essas são imutáveis); ficheiros nunca se apagam
        $c = ai_ds_ctx($pdo, (int)($in['id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'edit_meta', $uid, 'dataset_delete');
        $d = $c['d'];
        if ((string)($in['confirm'] ?? '') !== $d['name']) ai_pj_fail(422, 'Escreve o nome do dataset para confirmar');
        if (ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? AND status='published' LIMIT 1", [$c['id']])) ai_pj_fail(409, 'O dataset tem versões publicadas: são imutáveis e não se apagam');
        if ($d['asset_id'] && ai_pj_row($pdo, "SELECT 1 FROM aiimg_project_refs WHERE asset_id=? AND mode='shared' LIMIT 1", [(int)$d['asset_id']])) ai_pj_fail(409, 'Está partilhado com outros projectos: retira primeiro as partilhas (página Projects)');
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM aiimg_ds_members WHERE version_id IN (SELECT id FROM aiimg_ds_versions WHERE dataset_id=?)")->execute([$c['id']]);
        $pdo->prepare("DELETE FROM aiimg_ds_versions WHERE dataset_id=?")->execute([$c['id']]);
        $pdo->prepare("DELETE FROM aiimg_datasets WHERE id=?")->execute([$c['id']]);
        if ($d['asset_id']) { $pdo->prepare("DELETE FROM aiimg_project_refs WHERE asset_id=?")->execute([(int)$d['asset_id']]); $pdo->prepare("DELETE FROM aiimg_assets WHERE id=?")->execute([(int)$d['asset_id']]); }
        ai_pj_audit($pdo, $uid, (int)$d['project_id'], 'dataset.delete', "dataset:{$c['id']}", ['name' => $d['name'], 'files' => 'originais no MinIO intactos']);
        $pdo->commit();
        return ['ok' => true];
    }
    case 'ds_draft_create': {
        $c = ai_ds_ctx($pdo, (int)($in['dataset_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'edit_refs', $uid, 'ds_draft_create');
        if (ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? AND status='draft'", [$c['id']])) ai_pj_fail(409, 'Já existe uma versão de trabalho deste dataset');
        $from = (int)($in['from_version_id'] ?? 0);
        $base = $from ? ai_pj_row($pdo, "SELECT * FROM aiimg_ds_versions WHERE id=? AND dataset_id=? AND status='published'", [$from, $c['id']]) : null;
        if ($from && !$base) ai_pj_fail(404, 'Versão publicada de origem não encontrada neste dataset');
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO aiimg_ds_versions (dataset_id, status, base_version_id, group_by, split_json, created_by, created_at) VALUES (?,'draft',?,?,?,?,?)")
            ->execute([$c['id'], $base ? $from : null, $base['group_by'] ?? null, $base['split_json'] ?? null, $uid, $now]);
        $vid = (int)$pdo->lastInsertId();
        if ($base) $pdo->prepare("INSERT INTO aiimg_ds_members (version_id, item_id, split) SELECT ?, item_id, split FROM aiimg_ds_members WHERE version_id=?")->execute([$vid, $from]);
        if ($base && function_exists('ai_agg_copy_members')) ai_agg_copy_members($pdo, $from, $vid);
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'dataset.draft', "dataset:{$c['id']}", ['name' => $c['d']['name'], 'from' => $base ? 'v' . $base['number'] : null]);
        $pdo->commit();
        return ['ok' => true, 'id' => $vid];
    }
    case 'ds_draft_discard': {
        $c = ai_ds_version_ctx($pdo, (int)($in['version_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'edit_refs', $uid, 'ds_draft_discard');
        ai_ds_draft($c);
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM aiimg_ds_members WHERE version_id=?")->execute([(int)$c['v']['id']]);
        $pdo->prepare("DELETE FROM aiimg_ds_versions WHERE id=?")->execute([(int)$c['v']['id']]);
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'dataset.discard', "dataset:{$c['id']}", ['name' => $c['d']['name']]);
        $pdo->commit();
        return ['ok' => true];
    }
    case 'ds_version_get': {
        $c = ai_ds_version_ctx($pdo, (int)($get['id'] ?? 0), $uid, $isAdmin);
        $vid = (int)$c['v']['id'];
        $f = json_decode((string)($get['filter'] ?? ''), true) ?: [];
        [$w, $args] = ai_ds_where($f);
        if (isset($f['split']) && isset(AI_DS_SPLITS[$f['split']])) { $w[] = 'm.split=?'; $args[] = $f['split']; }
        $from = "FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id JOIN aiimg_collections c ON c.id=i.collection_id WHERE m.version_id=?" . ($w ? ' AND ' . implode(' AND ', $w) : '');
        $args = array_merge([$vid], $args);
        $st = $pdo->prepare("SELECT COUNT(*) $from");
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $page = ai_ds_page($get);
        $st = $pdo->prepare("SELECT i.*, m.split, c.name AS collection_name $from ORDER BY i.collection_id, i.campaign, i.site, i.acq_date, i.video, i.sequence, i.frame, i.id
                             LIMIT " . AI_DS_PAGE . " OFFSET " . ($page * AI_DS_PAGE));
        $st->execute($args);
        $gb = $c['v']['group_by'] ? explode(',', $c['v']['group_by']) : [];
        $colls = $pdo->prepare("SELECT c.id, c.name, COUNT(*) AS n FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id JOIN aiimg_collections c ON c.id=i.collection_id WHERE m.version_id=? GROUP BY c.id, c.name ORDER BY c.name");
        $colls->execute([$vid]);
        return ['version' => ai_ds_version_public($c['v'], $uname), 'dataset' => ['id' => $c['id'], 'name' => $c['d']['name'], 'caps' => $c['caps']],
                'counts' => ai_ds_counts($pdo, $vid), 'leakage' => ai_ds_leakage($pdo, $vid, $gb), 'total' => $total, 'page' => $page, 'page_size' => AI_DS_PAGE,
                'items' => array_map('ai_ds_item_public', $st->fetchAll(PDO::FETCH_ASSOC)),
                'facets' => ai_ds_facets($pdo, "FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?", [$vid]),
                'collections' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'items' => (int)$r['n']], $colls->fetchAll(PDO::FETCH_ASSOC))];
    }
    case 'ds_members_add': {   // de uma colecção (com filtro) ou de uma versão publicada que o utilizador vê — referências, sem cópias
        $c = ai_ds_version_ctx($pdo, (int)($in['version_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'edit_refs', $uid, 'ds_members_add');
        ai_ds_draft($c);
        if (function_exists('ai_agg_is') && ai_agg_is($pdo, $c['id'])) ai_pj_fail(409, 'Num dataset agregado as imagens entram pelas origens (Acrescentar origem), para se saber de onde vêm as anotações');
        $vid = (int)$c['v']['id'];
        $split = (string)($in['split'] ?? 'none');
        if (!isset(AI_DS_SPLITS[$split])) ai_pj_fail(422, 'Split desconhecido');
        $f = $filter($in);
        if (!empty($in['from_version_id'])) {
            $src = ai_ds_version_ctx($pdo, (int)$in['from_version_id'], $uid, $isAdmin);
            if ($src['v']['status'] !== 'published') ai_pj_fail(409, 'Só se reutilizam imagens de versões publicadas');
            unset($f['collection_id']);
            [$w, $args] = ai_ds_where($f);
            $keep = !empty($in['keep_split']);
            $sql = ai_ds_ignore($pdo) . " INTO aiimg_ds_members (version_id, item_id, split) SELECT ?, i.id, " . ($keep ? 'm.split' : '?') . "
                    FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?" . ($w ? ' AND ' . implode(' AND ', $w) : '');
            $args = array_merge($keep ? [$vid] : [$vid, $split], [(int)$src['v']['id']], $args);
            $what = ['from' => $src['d']['name'] . ' v' . $src['v']['number']];
        } else {
            $cc = ai_ds_coll_ctx($pdo, (int)($f['collection_id'] ?? ($in['collection_id'] ?? 0)), $uid, $isAdmin);
            $f['collection_id'] = (int)$cc['c']['id'];
            [$w, $args] = ai_ds_where($f);
            $sql = ai_ds_ignore($pdo) . " INTO aiimg_ds_members (version_id, item_id, split) SELECT ?, i.id, ? FROM aiimg_items i WHERE " . implode(' AND ', $w);
            $args = array_merge([$vid, $split], $args);
            $what = ['collection' => $cc['c']['name']];
        }
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $n = $st->rowCount();
        if (function_exists('ai_gi_guard')) ai_gi_guard($pdo, $vid);   // imagens sintéticas: só em treino
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'dataset.add', "dataset:{$c['id']}", ['name' => $c['d']['name'], 'items' => $n] + $what);
        return ['ok' => true, 'added' => $n, 'counts' => ai_ds_counts($pdo, $vid)];
    }
    case 'ds_members_remove':
    case 'ds_split_set': {
        $c = ai_ds_version_ctx($pdo, (int)($in['version_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'edit_refs', $uid, $action);
        ai_ds_draft($c);
        $vid = (int)$c['v']['id'];
        $f = $filter($in);
        [$w, $args] = ai_ds_where($f);
        if (isset($f['split']) && isset(AI_DS_SPLITS[$f['split']])) { $sw = ' AND split=?'; $sa = [$f['split']]; } else { $sw = ''; $sa = []; }
        $sub = $w ? " AND item_id IN (SELECT i.id FROM aiimg_items i WHERE " . implode(' AND ', $w) . ")" : '';
        if ($action === 'ds_split_set') {
            $to = (string)($in['to'] ?? '');
            if (!isset(AI_DS_SPLITS[$to])) ai_pj_fail(422, 'Split desconhecido');
            $st = $pdo->prepare("UPDATE aiimg_ds_members SET split=? WHERE version_id=?$sw$sub");
            $st->execute(array_merge([$to, $vid], $sa, $args));
        } else {
            $st = $pdo->prepare("DELETE FROM aiimg_ds_members WHERE version_id=?$sw$sub");
            $st->execute(array_merge([$vid], $sa, $args));
        }
        $n = $st->rowCount();
        $syn = function_exists('ai_gi_guard') ? ai_gi_guard($pdo, $vid) : 0;
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], $action === 'ds_split_set' ? 'dataset.split' : 'dataset.remove', "dataset:{$c['id']}",
                    ['name' => $c['d']['name'], 'items' => $n] + ($action === 'ds_split_set' ? ['to' => $in['to']] : []));
        return ['ok' => true, 'changed' => $n, 'synthetic' => $syn, 'counts' => ai_ds_counts($pdo, $vid)];
    }
    case 'ds_split_auto': {   // grupos inteiros no mesmo split (evita fugas entre treino/validação/teste)
        $c = ai_ds_version_ctx($pdo, (int)($in['version_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'edit_refs', $uid, 'ds_split_auto');
        ai_ds_draft($c);
        $vid = (int)$c['v']['id'];
        [$ratios, $e] = ai_ds_ratios($in['ratios'] ?? null);
        if ($e) ai_pj_fail(422, $e);
        [$gb, $e] = ai_ds_group_by($in['group_by'] ?? []);
        if ($e) ai_pj_fail(422, $e);
        $seed = ai_pj_text($in['seed'] ?? '', 40) ?: 'pk';
        $only = !empty($in['only_unassigned']);
        $cols = $gb ? ', ' . implode(', ', array_map(fn($k) => "i.$k", $gb)) : '';
        $st = $pdo->prepare("SELECT m.item_id, m.split, i.sha256$cols FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=?");
        $st->execute([$vid]);
        $items = $fixed = [];
        $syn = function_exists('ai_gi_members') ? ai_gi_members($pdo, $vid) : [];   // as sintéticas não entram na divisão: seguem o original (ai_gi_guard)
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($syn[(int)$r['item_id']])) continue;
            $parts = array_map(fn($k) => $r[$k], $gb);
            // um campo vazio é mais um valor da combinação; sem nenhum valor (ou sem agrupamento) a chave é a própria
            // imagem — imagens iguais (mesmo SHA-256) ficam sempre juntas
            $key = $gb && array_filter($parts, fn($x) => $x !== null) ? implode("\x1f", array_map(fn($x) => $x ?? "\0", $parts)) : 'sha:' . $r['sha256'];
            if ($only && $r['split'] !== 'none') { $fixed[$key] = $fixed[$key] ?? $r['split']; continue; }
            $items[(int)$r['item_id']] = $key;
        }
        $plan = ai_ds_auto_split($items, $ratios, $seed, $fixed);
        foreach ($syn as $id => $m) if ($m['src'] === null) $plan[$id] = 'train';
        $by = [];
        foreach ($plan as $id => $s) $by[$s][] = $id;
        $pdo->beginTransaction();
        foreach ($by as $s => $ids) foreach (array_chunk($ids, 1000) as $ch)
            $pdo->prepare("UPDATE aiimg_ds_members SET split=? WHERE version_id=? AND item_id IN (" . implode(',', $ch) . ")")->execute([$s, $vid]);
        $cfg = ['ratios' => array_map(fn($x) => round($x, 4), $ratios), 'seed' => $seed, 'only_unassigned' => $only];
        $pdo->prepare("UPDATE aiimg_ds_versions SET group_by=?, split_json=? WHERE id=?")->execute([$gb ? implode(',', $gb) : null, ai_ds_json($cfg), $vid]);
        $missing = 0;
        if ($gb) foreach ($items as $k) if (str_starts_with($k, 'sha:')) $missing++;
        ai_pj_audit($pdo, $uid, (int)$c['d']['project_id'], 'dataset.autosplit', "dataset:{$c['id']}", ['name' => $c['d']['name'], 'items' => count($plan), 'group_by' => $gb] + $cfg);
        if ($syn) ai_gi_guard($pdo, $vid);
        $pdo->commit();
        return ['ok' => true, 'assigned' => count($plan), 'without_group' => $missing, 'counts' => ai_ds_counts($pdo, $vid), 'leakage' => ai_ds_leakage($pdo, $vid, $gb)];
    }
    case 'ds_publish': {
        $c = ai_ds_version_ctx($pdo, (int)($in['version_id'] ?? 0), $uid, $isAdmin);
        ai_ds_need($pdo, $c, 'publish', $uid, 'ds_publish');
        ai_ds_draft($c);
        $v = $c['v'];
        $vid = (int)$v['id'];
        $d = $c['d'];
        $cnt = ai_ds_counts($pdo, $vid);
        if (!$cnt['total']) ai_pj_fail(409, 'A versão não tem imagens');
        if (function_exists('ai_gi_gate')) ai_gi_gate($pdo, $vid);   // imagens sintéticas nunca em validação/teste, nem feitas a partir delas
        if ($cnt['none']) ai_pj_fail(409, "Há {$cnt['none']} imagem(ns) sem split: atribui treino/validação/teste (ou retira-as) antes de publicar");
        $gb = $v['group_by'] ? explode(',', $v['group_by']) : [];
        $leak = ai_ds_leakage($pdo, $vid, $gb);
        $accept = !empty($in['accept_leakage']);
        if ($leak['blocking'] && !$accept)
            ai_pj_fail(409, 'Fuga de dados entre splits: ' . ($leak['same_image'] ? "{$leak['same_image']} imagem(ns) iguais em splits diferentes; " : '')
                           . (($leak['combo']['groups'] ?? 0) ? "{$leak['combo']['groups']} grupo(s) de " . implode('+', array_map(fn($k) => AI_DS_GROUPS[$k], $gb)) . ' em mais de um split' : '')
                           . '. Corrige (divisão automática) ou publica aceitando explicitamente.');
        $aggHdr = function_exists('ai_agg_publish_header') ? ai_agg_publish_header($pdo, $c, $in, $now) : null;
        $wfHdr = function_exists('ai_wf_publish_header') ? ai_wf_publish_header($pdo, $c, $in, $uname) : null;   // resumo da revisão (só datasets com tarefas)
        if (empty($store['put'])) ai_pj_fail(409, 'O armazenamento MinIO não está configurado (página Storage): o manifesto tem de ficar no MinIO');
        $n0 = 1 + (int)(ai_pj_row($pdo, "SELECT MAX(number) AS n FROM aiimg_ds_versions WHERE dataset_id=?", [$c['id']])['n'] ?? 0);
        $proj = ai_pj_row($pdo, "SELECT id, name FROM aiimg_projects WHERE id=?", [(int)$d['project_id']]);
        $base = $v['base_version_id'] ? ai_pj_row($pdo, "SELECT number FROM aiimg_ds_versions WHERE id=?", [(int)$v['base_version_id']]) : null;
        $notes = ai_pj_text($in['notes'] ?? '', 2000, true);
        $lines = '';
        foreach (ai_ds_manifest_lines($pdo, $vid) as $l) $lines .= $l;
        // If-None-Match: um manifesto nunca é substituído. Se a chave já existir com outro conteúdo (ex.: publicação
        // anterior interrompida depois do envio), avança para o número seguinte.
        for ($n = $n0; ; $n++) {
            $header = ['type' => 'pk-aiimage-dataset', 'schema' => 1,
                       'dataset' => ['id' => $c['id'], 'name' => $d['name'], 'description' => (string)$d['description'], 'modality' => $d['modality'],
                                     'project' => ['id' => (int)$proj['id'], 'name' => $proj['name']], 'owner' => $uname($d['owner_id']),
                                     'tags' => json_decode((string)$d['tags_json'], true) ?: [], 'provenance' => json_decode((string)$d['provenance_json'], true) ?: (object)[]],
                       'version' => $n, 'base_version' => $base ? (int)$base['number'] : null, 'notes' => $notes,
                       'ontology' => json_decode((string)$d['ontology_json'], true) ?: ['classes' => []],
                       'items' => $cnt['total'], 'splits' => array_intersect_key($cnt, ['train' => 1, 'val' => 1, 'test' => 1]),
                       'group_by' => $gb, 'split' => json_decode((string)$v['split_json'], true), 'leakage_accepted' => $leak['blocking'] && $accept,
                       'raw_bucket' => 'ai-raw', 'raw_key' => 'sha256/<aa>/<bb>/<sha256>', 'published_by' => $uname($uid), 'published_at' => $now];
            if ($aggHdr) $header['aggregate'] = $aggHdr;
            if ($wfHdr) $header['review'] = $wfHdr;
            $hj = ai_ds_json($header);
            $body = $hj . "\n" . $lines;
            $sha = hash('sha256', $body);
            $key = "datasets/{$c['id']}/v$n/manifest.jsonl";
            $err = ($store['put'])('ai-datasets', $key, $body, $sha);
            if ($err === null) break;
            if ($err !== 'exists' || $n >= $n0 + 5) ai_pj_fail(502, 'Não foi possível gravar o manifesto no MinIO: ' . ($err === 'exists' ? 'a chave já existe com outro conteúdo' : $err));
        }
        $pdo->beginTransaction();
        $st = $pdo->prepare("UPDATE aiimg_ds_versions SET status='published', number=?, notes=?, header_json=?, manifest_key=?, manifest_sha256=?, manifest_size=?, item_count=?,
                             counts_json=?, leakage_json=?, published_by=?, published_at=? WHERE id=? AND status='draft'");
        $st->execute([$n, $notes, $hj, $key, $sha, strlen($body), $cnt['total'], ai_ds_json($cnt), ai_ds_json($leak), $uid, $now, $vid]);
        if ($st->rowCount() !== 1) { $pdo->rollBack(); ai_pj_fail(409, 'A versão mudou entretanto'); }
        if ($d['asset_id']) $pdo->prepare("UPDATE aiimg_assets SET version=?, okey=?, sha256=?, size=?, updated_at=? WHERE id=?")->execute(["v$n", $key, $sha, strlen($body), $now, (int)$d['asset_id']]);
        // nova versão de trabalho a partir da publicada (para continuar a editar)
        $pdo->prepare("INSERT INTO aiimg_ds_versions (dataset_id, status, base_version_id, group_by, split_json, created_by, created_at) VALUES (?,'draft',?,?,?,?,?)")
            ->execute([$c['id'], $vid, $v['group_by'], $v['split_json'], $uid, $now]);
        $nd = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO aiimg_ds_members (version_id, item_id, split) SELECT ?, item_id, split FROM aiimg_ds_members WHERE version_id=?")->execute([$nd, $vid]);
        if ($aggHdr) ai_agg_copy_members($pdo, $vid, $nd);
        $pdo->prepare("UPDATE aiimg_datasets SET updated_at=? WHERE id=?")->execute([$now, $c['id']]);
        ai_pj_audit($pdo, $uid, (int)$d['project_id'], 'dataset.publish', "dataset:{$c['id']}", ['name' => $d['name'], 'version' => $n, 'items' => $cnt['total'],
                    'manifest' => "ai-datasets/$key", 'sha256' => $sha] + ($leak['blocking'] ? ['leakage_accepted' => true] : []));
        $pdo->commit();
        return ['ok' => true, 'number' => $n, 'manifest_key' => $key, 'manifest_sha256' => $sha, 'ref' => "s3:ai-datasets/$key", 'draft_id' => $nd];
    }
    case 'ds_verify':
    case 'ds_manifest': {   // o manifesto regenera-se da BD (dados fixos) e confere-se com o SHA-256 publicado e com o MinIO
        $src = $action === 'ds_verify' ? $in : $get;
        $c = ai_ds_version_ctx($pdo, (int)($src['version_id'] ?? 0), $uid, $isAdmin);
        $v = $c['v'];
        if ($v['status'] !== 'published') ai_pj_fail(409, 'Só as versões publicadas têm manifesto');
        $body = ai_ds_manifest_body($pdo, $v);
        $dbOk = hash('sha256', $body) === $v['manifest_sha256'];
        if ($action === 'ds_manifest') {
            if (!$dbOk) ai_pj_fail(409, 'O manifesto regenerado não corresponde ao publicado (a BD foi alterada fora do PK?)');
            return ['__raw' => $body, 'filename' => preg_replace('/[^A-Za-z0-9._-]+/', '_', $c['d']['name']) . "-v{$v['number']}-manifest.jsonl"];
        }
        $h = !empty($store['head']) ? ($store['head'])('ai-datasets', (string)$v['manifest_key']) : null;
        $stOk = $h === null ? null : (($h['sha256'] ?? null) === $v['manifest_sha256']);
        return ['ok' => $dbOk && $stOk !== false, 'db' => $dbOk, 'store' => $stOk, 'sha256' => $v['manifest_sha256'], 'key' => $v['manifest_key'],
                'detail' => ($dbOk ? 'BD: as referências correspondem ao manifesto publicado' : 'BD: as referências NÃO correspondem ao manifesto publicado')
                          . ' · ' . ($stOk === null ? 'MinIO: não verificado (armazenamento indisponível)' : ($stOk ? 'MinIO: objecto presente com o mesmo SHA-256' : 'MinIO: objecto em falta ou com outro conteúdo'))];
    }
    }
    ai_pj_fail(400, 'Acção desconhecida');
    return [];
}
