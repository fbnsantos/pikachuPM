<?php
// AI Image → Pipelines: catálogo FECHADO de operações e a ligação de cada uma aos módulos que já existem.
// Um nó de um pipeline só pode ser uma destas operações: não há comandos, código nem tipos de tarefa livres no documento.
// Cada operação chama a API do módulo dela (ai_io_api, ai_gd_api, ai_tr_api…) com as permissões de quem lançou, por isso valem as mesmas
// regras, licenças e limites que na página do módulo. O trabalho pesado corre sempre em tarefas do Job Manager, nos servidores remotos;
// aqui só se lançam, se vê se acabaram e se lêem resultados aos bocados.
//
// ai_pl_start($x) e ai_pl_poll($x) devolvem ['s' => running|waiting|done, 'state' => […], 'out' => [porta => valor], 'stop' => ?motivo, 'refs' => [[tipo, id]]].
//   waiting = à espera de pessoas; stop = terminou bem mas não há com que continuar (os nós seguintes ficam «saltados», não falhados).
if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) { http_response_code(404); exit; }
require_once __DIR__ . '/aiimage_io.php';
require_once __DIR__ . '/aiimage_teacher.php';
require_once __DIR__ . '/aiimage_agentic.php';

const AI_PL_IMAGES_MAX = 5000;   // imagens num conjunto que passa de um nó para outro (o limite de uma lista explícita nos lotes)
const AI_PL_QUERIES = 20;        // imagens de partida de uma pesquisa por semelhança

// Tipos que circulam nas ligações, e o que cada entrada aceita
const AI_PL_TYPES = ['version' => 'versão de trabalho', 'published' => 'versão publicada', 'images' => 'imagens', 'index' => 'índice de embeddings', 'batch' => 'previsões', 'model' => 'modelo treinado', 'export' => 'modelo exportado', 'report' => 'métricas', 'after' => 'depois de'];
const AI_PL_ACCEPTS = ['version' => ['version', 'published', 'images'], 'published' => ['published'], 'images' => ['images', 'version', 'published'], 'index' => ['index'], 'batch' => ['batch'], 'model' => ['model'],
                       'after' => ['version', 'published', 'images', 'index', 'batch', 'model', 'export', 'report']];

// op → v (versão da operação: entra na cache e na proveniência), in [porta => [tipo, obrigatória, várias?]], out [porta => tipo], params, cache, heavy, cap (o que a pessoa precisa no projecto)
function ai_pl_ops(): array {
    static $o = null;
    if ($o !== null) return $o;
    $int = fn($l, $lo, $hi, $def, $m = []) => ['t' => 'int', 'label' => $l, 'min' => $lo, 'max' => $hi, 'def' => $def] + $m;
    $num = fn($l, $lo, $hi, $def, $m = []) => ['t' => 'num', 'label' => $l, 'min' => $lo, 'max' => $hi, 'def' => $def] + $m;
    $bool = fn($l, $def, $m = []) => ['t' => 'bool', 'label' => $l, 'def' => $def] + $m;
    $enum = fn($l, $v, $def, $m = []) => ['t' => 'enum', 'label' => $l, 'values' => $v, 'def' => $def] + $m;
    $multi = fn($l, $v, $def, $m = []) => ['t' => 'multi', 'label' => $l, 'values' => $v, 'def' => $def] + $m;
    $text = fn($l, $max, $m = []) => ['t' => 'text', 'label' => $l, 'max' => $max, 'def' => ''] + $m;
    $model = fn($l, $k, $m = []) => $m + ['t' => 'model', 'label' => $l, 'kind' => $k, 'def' => null, 'req' => true];
    $prompts = ['t' => 'prompts', 'label' => 'O que procurar: uma frase por classe', 'def' => [], 'req' => true, 'help' => 'A classe é indicada pelo nome, para o pipeline servir noutros datasets com a mesma classe. As frases dão melhores resultados em inglês.'];
    $ds = ['t' => 'dataset', 'label' => 'Dataset', 'def' => 0, 'help' => 'Vazio: o dataset em que o pipeline é lançado. Assim o mesmo pipeline serve para vários.'];
    $after = $enum('Imagens que seguem para os nós seguintes', ['found' => 'só as que têm resultados', 'all' => 'todas as que entraram'], 'found');
    $save = $bool('Gravar como propostas por validar', true, ['help' => 'Nunca são aceites sozinhas: ficam à espera de uma pessoa.']);
    $o = [
        'import' => ['v' => 1, 'label' => 'Importação de dados', 'icon' => 'cloud-download', 'group' => 'Dados', 'server' => true, 'cap' => 'edit_refs', 'desc' => 'Traz imagens (e anotações, se as houver) para um dataset. Só seguem as imagens novas.',
            'in' => [], 'out' => ['images' => 'images', 'version' => 'version'], 'params' => ['dataset_id' => $ds,
                'collection' => $text('Colecção', 120, ['req' => true, 'help' => 'Se já existir no projecto, acrescenta-se a ela.']),
                'source' => $enum('Origem', ['minio' => 'MinIO do AI Image', 's3' => 'Ligação S3', 'path' => 'Pasta no servidor', 'archive' => 'Arquivo no MinIO (.zip, .tar)', 'git' => 'Repositório Git'], 'minio'),
                'ref' => $text('Bucket e prefixo (ou ficheiro)', 500, ['show' => ['source' => ['minio', 'archive']], 'req' => true, 'ph' => 'ai-raw/campanha-2026/']),
                'connection_id' => ['t' => 'connection', 'label' => 'Ligação S3', 'def' => 0, 'show' => ['source' => ['s3']], 'req' => true],
                'bucket' => $text('Bucket', 100, ['show' => ['source' => ['s3']]]), 'prefix' => $text('Prefixo', 400, ['show' => ['source' => ['s3']]]),
                'path' => $text('Pasta em data/datasets', 400, ['show' => ['source' => ['path']], 'req' => true]),
                'url' => $text('Endereço https do repositório', 400, ['show' => ['source' => ['git']], 'req' => true]), 'git_ref' => $text('Ramo ou etiqueta', 100, ['show' => ['source' => ['git']]]),
                'format' => $enum('Formato', array_combine(AI_IO_IN_FORMATS, ['detectar', 'COCO', 'YOLO', 'Pascal VOC', 'LabelMe', 'só imagens']), 'auto'),
                'split' => $enum('Conjunto', ['none' => 'por atribuir', 'train' => 'treino'], 'none'), 'add_classes' => $bool('Acrescentar à ontologia as classes que faltarem', false)]],
        'dataset' => ['v' => 1, 'label' => 'Dataset', 'icon' => 'collection', 'group' => 'Dados', 'cap' => 'view', 'desc' => 'Ponto de partida: as imagens de um dataset. As de teste nunca seguem.',
            'in' => [], 'out' => ['images' => 'images', 'version' => 'version'], 'out_by' => ['version' => ['which', ['draft' => 'version', 'published' => 'published']]], 'params' => ['dataset_id' => $ds,
                'which' => $enum('Versão', ['draft' => 'a versão em trabalho', 'published' => 'a última publicada'], 'draft'),
                'images' => $enum('Imagens', ['all' => 'todas', 'new' => 'só as que este pipeline ainda não tratou', 'unannotated' => 'só as que não têm anotações'], 'all'),
                'splits' => $multi('Conjuntos', ['train' => 'treino', 'val' => 'validação', 'none' => 'por atribuir'], ['train', 'val', 'none']),
                'limit' => $int('Imagens por execução', 1, AI_PL_IMAGES_MAX, 1000)]],
        'prepare' => ['v' => 1, 'label' => 'Preparação de imagens', 'icon' => 'sliders', 'group' => 'Dados', 'server' => true, 'cap' => 'run', 'desc' => 'Miniaturas, pré-visualizações, metadados e mosaicos. Os originais não mudam.',
            'in' => ['images' => ['images', true]], 'out' => ['images' => 'images'], 'params' => ['variants' => $multi('O que gerar', ['thumb' => 'miniaturas', 'preview' => 'pré-visualizações', 'meta' => 'metadados', 'tiles' => 'mosaicos (imagens grandes)'], ['thumb', 'preview', 'meta'], ['req' => true])]],
        'publish' => ['v' => 1, 'label' => 'Publicar versão', 'icon' => 'bookmark-check', 'group' => 'Dados', 'cap' => 'publish', 'confirm' => 'publish', 'desc' => 'Fecha a versão de trabalho, que fica imutável. Exige a revisão concluída.',
            'in' => ['version' => ['version', true]], 'out' => ['version' => 'published'], 'params' => ['notes' => $text('Notas da versão', 1000)]],
        'embed' => ['v' => 1, 'label' => 'Extração de embeddings', 'icon' => 'grid-3x3-gap', 'group' => 'Modelos', 'server' => true, 'cap' => 'run', 'cache' => true, 'heavy' => 'gpu', 'desc' => 'Vectores DINOv3 de todas as imagens da versão e o índice de pesquisa.',
            'in' => ['version' => ['version', true]], 'out' => ['index' => 'index', 'images' => 'images'], 'params' => ['model' => $model('Modelo', 'embed')]],
        'similar' => ['v' => 1, 'label' => 'Pesquisa por similaridade', 'icon' => 'search-heart', 'group' => 'Modelos', 'server' => true, 'cap' => 'run', 'cache' => true, 'desc' => 'Imagens da mesma versão parecidas com as que entram (usa até ' . AI_PL_QUERIES . ' como exemplo).',
            'in' => ['images' => ['images', true], 'index' => ['index', true]], 'out' => ['images' => 'images'], 'params' => ['k' => $int('Parecidas por imagem', 1, 200, 50), 'min_sim' => $num('Semelhança mínima', 0, 1, 0.5)]],
        'detect' => ['v' => 1, 'label' => 'Deteção', 'icon' => 'bounding-box', 'group' => 'Modelos', 'server' => true, 'cap' => 'annotate', 'cache' => true, 'heavy' => 'gpu', 'desc' => 'Caixas a partir de frases, com o Grounding DINO.',
            'in' => ['images' => ['images', true]], 'out' => ['images' => 'images', 'batch' => 'batch'], 'params' => ['model' => $model('Modelo', 'detect'), 'prompts' => $prompts, 'box_threshold' => $num('Confiança mínima da caixa', 0.05, 0.95, 0.35), 'text_threshold' => $num('Confiança mínima do texto', 0.05, 0.95, 0.25), 'save' => $save, 'follow' => $after]],
        'segment' => ['v' => 1, 'label' => 'Segmentação', 'icon' => 'bezier2', 'group' => 'Modelos', 'server' => true, 'cap' => 'annotate', 'cache' => true, 'heavy' => 'gpu', 'desc' => 'Máscaras com o SAM 3: a partir das caixas de uma deteção, ou de frases.',
            'in' => ['images' => ['images', false], 'batch' => ['batch', false]], 'need_one' => ['images', 'batch'], 'out' => ['images' => 'images', 'batch' => 'batch'],
            'params' => ['model' => $model('Modelo', 'segment'), 'prompts' => ['req' => false, 'help' => 'Só quando não há uma deteção ligada: com ela, segmentam-se as caixas detectadas.'] + $prompts, 'threshold' => $num('Confiança mínima', 0.05, 0.95, 0.5), 'save' => $save, 'follow' => $after]],
        'classify' => ['v' => 1, 'label' => 'Classificação', 'icon' => 'tags', 'group' => 'Modelos', 'server' => true, 'cap' => 'annotate', 'cache' => true, 'heavy' => 'gpu', 'desc' => 'Um VLM diz que classes estão em cada imagem.',
            'in' => ['images' => ['images', true]], 'out' => ['images' => 'images'], 'params' => ['model' => $model('VLM', 'vlm'), 'prompts' => ['label' => 'Classes e como as descrever ao modelo'] + $prompts, 'save' => $save, 'follow' => $after]],
        'agentic' => ['v' => 1, 'label' => 'Agentic Labeling', 'icon' => 'robot', 'group' => 'Anotação', 'server' => true, 'cap' => 'annotate', 'heavy' => 'agentic', 'desc' => 'Um agente planeia e propõe anotações a partir de uma instrução.',
            'in' => ['version' => ['version', true]], 'out' => ['images' => 'images'], 'params' => ['instruction' => ['t' => 'long', 'label' => 'Instrução', 'max' => 4000, 'def' => '', 'req' => true], 'detect' => $model('Deteção', 'detect', ['req' => false]), 'segment' => $model('Segmentação', 'segment', ['req' => false]), 'vlm' => $model('VLM', 'vlm', ['req' => false]),
                'approve' => $enum('Plano do agente', ['plan' => 'espera por aprovação no AI Assistant', 'auto' => 'corre sem esperar'], 'plan'), 'max_images' => $int('Imagens, no máximo', 1, 2000, 200)]],
        'active' => ['v' => 1, 'label' => 'Active Learning', 'icon' => 'arrow-repeat', 'group' => 'Anotação', 'server' => true, 'cap' => 'run', 'desc' => 'Escolhe as imagens que mais vale a pena anotar ou rever. Validação e teste ficam sempre de fora.',
            'in' => ['version' => ['version', true], 'index' => ['index', false], 'batch' => ['batch', false, true]], 'need_one' => ['index', 'batch'], 'out' => ['images' => 'images'],
            'params' => ['strategies' => $multi('Estratégias', array_map(fn($s) => $s['label'], AI_AL_STRATEGIES), ['diversity'], ['req' => true, 'help' => 'Diversidade e outliers precisam de um índice; incerteza e objectos não anotados, de previsões; divergência, das de dois modelos.']),
                'budget' => $int('Imagens a escolher', 1, AI_PL_IMAGES_MAX, 100), 'pool' => $enum('Escolher entre', ['all' => 'todas', 'unannotated' => 'por anotar', 'annotated' => 'já anotadas'], 'all')]],
        'review' => ['v' => 1, 'label' => 'Revisão humana', 'icon' => 'person-check', 'group' => 'Anotação', 'cap' => 'review', 'human' => true, 'desc' => 'Cria uma tarefa e espera que as pessoas a acabem. Seguem as imagens aprovadas.',
            'in' => ['images' => ['images', true]], 'out' => ['images' => 'images', 'version' => 'version'], 'params' => ['name' => $text('Nome da tarefa', 100), 'assignees' => ['t' => 'users', 'label' => 'Quem anota', 'def' => []], 'reviewer_id' => ['t' => 'user', 'label' => 'Quem revê', 'def' => 0],
                'priority' => ['t' => 'enum', 'label' => 'Prioridade', 'values' => ['0' => 'baixa', '1' => 'normal', '2' => 'alta', '3' => 'urgente'], 'def' => '1'], 'four_eyes' => $bool('Quem anota não pode aprovar', false), 'notes' => ['t' => 'long', 'label' => 'Indicações', 'max' => 800, 'def' => '']]],
        'train' => ['v' => 1, 'label' => 'Treino', 'icon' => 'cpu', 'group' => 'Treino', 'server' => true, 'cap' => 'run', 'cache' => true, 'heavy' => 'train', 'confirm' => 'train', 'desc' => 'Treina um detector (YOLO, LibreYOLO, RT-DETR…) com as anotações validadas de uma versão publicada.',
            'in' => ['dataset' => ['published', true]], 'out' => ['model' => 'model'], 'params' => ['base' => $model('Modelo de partida', 'base'), 'classes' => ['t' => 'classes', 'label' => 'Classes', 'def' => [], 'help' => 'Vazio: todas as que têm anotações validadas.'],
                'epochs' => $int('Épocas', 1, 1000, 100), 'imgsz' => $int('Dimensão da imagem', 64, 2048, 640, ['step' => 32]), 'batch' => $int('Imagens por passo', 1, 256, 8), 'assume_complete' => $bool('As imagens anotadas estão completas', false, ['help' => 'Sem isto, só contam as imagens com a cobertura verificada.'])]],
        'distill' => ['v' => 1, 'label' => 'Distillation', 'icon' => 'mortarboard', 'group' => 'Treino', 'server' => true, 'cap' => 'annotate', 'cache' => true, 'heavy' => 'train', 'confirm' => 'train', 'desc' => 'Um modelo professor ajuda a treinar um estudante mais leve: pseudo-labels, destilação, ou as duas.',
            'in' => ['dataset' => ['published', true], 'teacher' => ['model', false]], 'out' => ['model' => 'model'], 'params' => ['teacher' => $model('Professor por frases', 'teacher', ['req' => false, 'help' => 'Ou liga um modelo treinado à entrada «professor».']), 'prompts' => ['req' => false, 'label' => 'Frases do professor'] + $prompts,
                'student' => $model('Estudante', 'base'), 'classes' => ['t' => 'classes', 'label' => 'Classes', 'def' => [], 'help' => 'Vazio: as das frases, ou as do modelo professor.'], 'pseudo' => $bool('Pseudo-labels: o professor anota imagens de treino por anotar', true), 'accept' => $num('Confiança para aceitar um pseudo-label', 0.05, 1, 0.6, ['show' => ['pseudo' => [true]]]),
                'max_images' => $int('Imagens a anotar pelo professor', 1, AI_TS_IMAGES_MAX, 1000, ['show' => ['pseudo' => [true]]]), 'method' => $enum('Destilação durante o treino', ['none' => 'não'] + AI_TS_METHODS, 'none', ['help' => 'Só com um modelo treinado ligado à entrada «professor», e compatível com o estudante.']),
                'epochs' => $int('Épocas', 1, 1000, 100), 'imgsz' => $int('Dimensão da imagem', 64, 2048, 640, ['step' => 32]), 'batch' => $int('Imagens por passo', 1, 256, 8), 'assume_complete' => $bool('As imagens anotadas estão completas', false)]],
        'evaluate' => ['v' => 1, 'label' => 'Avaliação', 'icon' => 'clipboard-data', 'group' => 'Treino', 'server' => true, 'cap' => 'run', 'cache' => true, 'desc' => 'Métricas e erros do modelo. Pode parar aqui os que não chegam ao mínimo.',
            'in' => ['model' => ['model', true]], 'out' => ['model' => 'model', 'report' => 'report'], 'params' => ['min_ap50' => $num('AP50 mínimo na validação para continuar', 0, 1, 0, ['help' => '0: continua sempre. A decisão usa a validação, nunca o teste.']), 'errors' => $bool('Analisar os erros (página Experiments)', true),
                'test' => $bool('Medir também no teste', false, ['help' => 'Mede-se uma só vez por treino, e só para relatar: não influencia o que o pipeline faz.'])]],
        'export' => ['v' => 1, 'label' => 'Exportação de modelos', 'icon' => 'box-arrow-up', 'group' => 'Treino', 'server' => true, 'cap' => 'run', 'cache' => true, 'desc' => 'Converte o modelo para ONNX ou NCNN, com as variantes INT8 e FP16.',
            'in' => ['model' => ['model', true]], 'out' => ['export' => 'export'], 'params' => ['variants' => $multi('Variantes', ['onnx' => 'ONNX', 'onnx-int8' => 'ONNX INT8', 'ncnn' => 'NCNN (só YOLO)', 'ncnn-fp16' => 'NCNN FP16 (só YOLO)'], ['onnx'], ['req' => true]), 'calibration' => $int('Imagens de calibração (INT8)', 16, 1000, 200)]],
    ];
    foreach ($o as &$d) {
        if (!empty($d['server'])) $d['params']['server_id'] = ['t' => 'server', 'label' => 'Servidor', 'def' => 0, 'help' => 'Vazio: o do pipeline, ou o Job Manager escolhe.'];
        $d['in']['after'] = ['after', false, true];   // ordem sem dados: «só depois de»
    }
    return $o;
}
const AI_PL_MODEL_PKG = ['detect' => [AI_GD_PKG], 'segment' => [AI_SAM_PKG], 'embed' => [AI_EMB_PKG], 'vlm' => [AI_AG_VLM_PKG], 'teacher' => [AI_GD_PKG, AI_SAM_PKG], 'base' => ['pkyolo', 'pkrtdetr', 'pklibre', 'pkh2detr']];
function ai_pl_model_kind(PDO $pdo, array $m): ?string {   // pacote do modelo, ou null se não existe ou não está aprovado
    $v = ai_mr_version($pdo, (string)$m['id'], (string)$m['version']);
    return $v && $v['status'] === 'approved' ? (json_decode($v['manifest'], true)['entry']['package'] ?? '') : null;
}
class AiPlJobFail extends AiPjError {}   // a tarefa correu e falhou: conta para as tentativas automáticas
function ai_pl_jobfail(array $deps, ?string $j, string $what): void {
    $e = $j && !empty($deps['job_info']) ? (($deps['job_info'])([$j])[$j] ?? []) : [];
    if (($e['status'] ?? '') === 'cancelled') ai_pj_fail(409, "$what: a tarefa foi cancelada em Jobs");
    throw new AiPlJobFail("$what: " . (mb_substr((string)($e['error'] ?? ''), 0, 300) ?: 'a tarefa não terminou com sucesso (ver Jobs)'), 424);
}

// ───────────────────────── auxiliares das operações ─────────────────────────
// $x: pdo, uid, adm, names, deps, depsFor, isAdm, run (linha), node (linha), op, p (parâmetros resolvidos), in [porta => valor | lista], state, budget (time() em que tem de parar)
function ai_pl_scope(array $x, int $vid): array { return ai_md_scope($x['pdo'], ['version_id' => $vid], $x['uid'], $x['adm']); }
function ai_pl_name(array $x, int $max = 100): string { return mb_substr($x['run']['name'] . ' · ' . $x['node']['label'], 0, $max); }
function ai_pl_prompts(array $x, array $S, array $L): array {   // nomes das classes → ids da ontologia deste dataset
    $ids = []; foreach (ai_an_classes($S['c']['d']) ?? [] as $i => $n) $ids[mb_strtolower($n)] = $i;
    return array_map(fn($q) => isset($ids[mb_strtolower($q['class'])]) ? ['text' => $q['text'], 'class_id' => $ids[mb_strtolower($q['class'])]] : ai_pj_fail(422, "O dataset {$S['c']['d']['name']} não tem a classe «{$q['class']}»"), $L);
}
function ai_pl_classes(array $x, array $S, array $L): array { return array_values(array_unique(array_column(ai_pl_prompts($x, $S, array_map(fn($c) => ['class' => $c, 'text' => ''], $L)), 'class_id'))); }
function ai_pl_images(array $x, array $v): array {   // valor de uma porta de imagens → sha256 (uma versão inteira: todas menos as de teste)
    if (isset($v['shas'])) return $v['shas'];
    $S = ai_pl_scope($x, (int)$v['version_id']);
    return ai_pl_pick($x, $S, ['splits' => ['train', 'val', 'none'], 'images' => 'all', 'limit' => AI_PL_IMAGES_MAX])[0];
}
// Imagens de uma versão, sem as de teste (em qualquer versão do dataset) → [sha256[], quantas ficaram de fora por causa do limite]
function ai_pl_pick(array $x, array $S, array $p): array {
    $pdo = $x['pdo']; $test = ai_xp_test($pdo, (int)$S['dataset_id']); $skip = [];
    if ($p['images'] === 'unannotated') { $st = $pdo->prepare("SELECT DISTINCT image_sha256 FROM aiimg_annotations WHERE dataset_id=? AND is_current=1 AND status<>'rejected'"); $st->execute([$S['dataset_id']]); $skip = array_flip($st->fetchAll(PDO::FETCH_COLUMN)); }
    if ($p['images'] === 'new') {   // já tratadas por uma execução deste pipeline que terminou bem
        $st = $pdo->prepare('SELECT sha256 FROM aiimg_pl_seen WHERE scope=?'); $st->execute([ai_pl_seen_scope($x, $S)]); $skip = array_flip($st->fetchAll(PDO::FETCH_COLUMN)); }
    $o = []; $left = 0;
    $st = $pdo->prepare('SELECT i.sha256, MIN(i.id) AS o FROM aiimg_ds_members m JOIN aiimg_items i ON i.id=m.item_id WHERE m.version_id=? AND m.split IN (' . ai_wf_in($p['splits']) . ') GROUP BY i.sha256 ORDER BY o');
    $st->execute(array_merge([$S['id']], $p['splits']));
    while ($s = $st->fetchColumn()) if (!isset($test[$s]) && !isset($skip[$s])) { if (count($o) < $p['limit']) $o[] = $s; else $left++; }
    return [$o, $left];
}
function ai_pl_seen_scope(array $x, array $S): string { return "p:{$x['run']['pipeline_id']}:{$x['node']['node']}:{$S['dataset_id']}"; }
function ai_pl_imgs(int $vid, array $shas): array { return ['version_id' => $vid, 'shas' => array_values($shas)]; }
function ai_pl_ax(array $x, array $S): array {   // o contexto que as funções do Agentic Labeling esperam (ler candidatas, pesquisas e respostas do VLM)
    return ['pdo' => $x['pdo'], 'uid' => $x['uid'], 'adm' => $x['adm'], 'names' => $x['names'], 'deps' => $x['deps'], 'S' => $S, 'lim' => ['max_images' => AI_PL_IMAGES_MAX], 'classes' => ai_an_classes($S['c']['d']) ?? [],
            'run' => ['uuid' => $x['run']['uuid'], 'name' => ai_pl_name($x), 'id' => 0], 'cfg' => ['server_id' => $x['p']['server_id'] ?? null, 'vlm' => $x['p']['model'] ?? null, 'prompts' => []]];
}
function ai_pl_draft(PDO $pdo, int $did): ?int { return (int)(ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? AND status='draft'", [$did])['id'] ?? 0) ?: null; }
function ai_pl_train_params(array $x): array { return array_intersect_key($x['p'], ['epochs' => 1, 'imgsz' => 1, 'batch' => 1]); }
function ai_pl_fw(PDO $pdo, array $m): string { return array_search(ai_pl_model_kind($pdo, $m), array_map(fn($f) => $f['pkg'], AI_TR_FW), true) ?: ai_pj_fail(422, "O modelo {$m['id']} {$m['version']} não está aprovado para treinar"); }

// ───────────────────────── começar ─────────────────────────
function ai_pl_start(array $x): array {
    ['pdo' => $pdo, 'uid' => $uid, 'adm' => $adm, 'names' => $names, 'deps' => $deps, 'p' => $p, 'in' => $in] = $x;
    $sid = $p['server_id'] ?? null; $nm = ai_pl_name($x);
    switch ($x['op']) {
    case 'import': {
        $did = (int)$p['dataset_id']; $d = ai_ds_ctx($pdo, $did, $uid, $adm)['d']; $pid = (int)$d['project_id'];
        $c = ai_pj_row($pdo, 'SELECT id FROM aiimg_collections WHERE project_id=? AND LOWER(name)=LOWER(?)', [$pid, $p['collection']]);
        $src = ['kind' => $p['source']] + ['minio' => ['ref' => $p['ref']], 'archive' => ['ref' => $p['ref']], 's3' => ['connection_id' => $p['connection_id'], 'bucket' => $p['bucket'], 'prefix' => $p['prefix']], 'path' => ['path' => $p['path']], 'git' => ['url' => $p['url'], 'git_ref' => $p['git_ref']]][$p['source']];
        $r = ai_io_api($pdo, 'io_import', 'POST', $uid, $adm, $names, ['project_id' => $pid, 'dataset_id' => $did, 'format' => $p['format'], 'source' => $src, 'server_id' => $sid] + ($c ? ['collection_id' => (int)$c['id']] : ['collection_name' => $p['collection']]), [], $deps);
        return ['s' => 'running', 'state' => ['io' => (int)$r['id'], 'job' => $r['job_uuid']], 'refs' => [['import', (string)$r['id']], ['job', $r['job_uuid']]]];
    }
    case 'dataset': {
        $did = (int)$p['dataset_id']; ai_ds_ctx($pdo, $did, $uid, $adm);
        $vid = $p['which'] === 'draft' ? ai_pl_draft($pdo, $did) : (int)(ai_pj_row($pdo, "SELECT id FROM aiimg_ds_versions WHERE dataset_id=? AND status='published' ORDER BY number DESC LIMIT 1", [$did])['id'] ?? 0);
        if (!$vid) ai_pj_fail(409, $p['which'] === 'draft' ? 'O dataset não tem uma versão em trabalho' : 'O dataset ainda não tem nenhuma versão publicada');
        $S = ai_pl_scope($x, $vid); [$shas, $left] = ai_pl_pick($x, $S, $p); $v = $S['c']['v'];
        return ['s' => 'done', 'state' => ['left' => $left], 'out' => ['images' => ai_pl_imgs($vid, $shas), 'version' => ['version_id' => $vid, 'number' => $v['number'] !== null ? (int)$v['number'] : null, 'manifest_sha256' => $v['manifest_sha256']]],
                'msg' => $left ? "$left imagens ficaram para outra execução (limite por execução)" : null, 'stop' => $shas ? null : ($p['images'] === 'new' ? 'Não há imagens novas' : 'Não há imagens nas condições pedidas')];
    }
    case 'prepare': return ai_pl_prepare($x, ['pos' => 0, 'jobs' => [], 'images' => 0]);
    case 'publish': {
        $r = ai_wf_api($pdo, 'wf_publish', 'POST', $uid, $adm, $names, ['version_id' => (int)$in['version']['version_id'], 'notes' => $p['notes'] !== '' ? $p['notes'] : "Pipeline: {$x['run']['name']} ({$x['run']['uuid']})"], [], $deps);   // sem override: a revisão tem de estar concluída
        return ['s' => 'done', 'state' => ['number' => (int)$r['number']], 'out' => ['version' => ['version_id' => (int)$in['version']['version_id'], 'number' => (int)$r['number'], 'manifest_sha256' => $r['manifest_sha256']]], 'refs' => [['version', (string)$in['version']['version_id']]]];
    }
    case 'embed': {
        $r = ai_emb_api($pdo, 'emb_run_create', 'POST', $uid, $adm, $names, ['version_id' => (int)$in['version']['version_id'], 'model_id' => $p['model']['id'], 'model_version' => $p['model']['version'], 'kinds' => ['image'], 'server_id' => $sid, 'name' => $nm], [], $deps);
        return ['s' => 'running', 'state' => ['phase' => 'embed', 'emb_run' => $r['uuid'], 'job' => $r['uuid']], 'refs' => [['embeddings', $r['uuid']], ['job', $r['uuid']]]];
    }
    case 'similar': {
        $vid = (int)$in['images']['version_id']; $S = ai_pl_scope($x, $vid); $all = ai_pl_images($x, $in['images']); $q = array_slice($all, 0, AI_PL_QUERIES);
        if (!$q) return ['s' => 'done', 'state' => [], 'out' => ['images' => ai_pl_imgs($vid, [])], 'stop' => 'Não entraram imagens'];
        $ix = (int)$in['index']['index_version_id'];
        $r = ai_emb_api($pdo, 'emb_analyze', 'POST', $uid, $adm, $names, ['version_id' => $ix, 'op' => 'search', 'server_id' => $sid, 'params' => ['k' => $p['k'], 'kinds' => ['image'], 'exclude_same_image' => true, 'min_sim' => $p['min_sim']],
            'queries' => array_map(fn($s) => ['dataset_id' => (int)$S['dataset_id'], 'sha256' => $s], $q)], [], $deps);
        return ['s' => 'running', 'state' => ['analysis' => $r['uuid'], 'index' => $ix, 'queries' => $q, 'job' => $r['uuid']], 'refs' => [['search', $r['uuid']], ['job', $r['uuid']]], 'msg' => count($all) > count($q) ? 'Entraram ' . count($all) . ' imagens: usaram-se as primeiras ' . count($q) . ' como exemplo' : null];
    }
    case 'detect': case 'segment': return ai_pl_batch($x, $sid, $nm);
    case 'classify': {
        $vid = (int)$in['images']['version_id']; $S = ai_pl_scope($x, $vid); ai_md_need($pdo, $S, 'run', $uid, 'pipeline.classify'); ai_md_need($pdo, $S, 'annotate', $uid, 'pipeline.classify');
        $shas = ai_pl_images($x, $in['images']); if (!$shas) return ['s' => 'done', 'state' => [], 'out' => ['images' => ai_pl_imgs($vid, [])], 'stop' => 'Não entraram imagens'];
        $q = ai_pl_prompts($x, $S, $p['prompts']);
        $j = ai_ag_vlm_job(ai_pl_ax($x, $S), 'classificar', ['mode' => 'classify', 'classes' => array_map(fn($c) => ['id' => $c['class_id'], 'name' => $c['text']], $q)], array_map(fn($s) => ['id' => $s, 'sha256' => $s], $shas), $shas);
        return ['s' => 'running', 'state' => ['version_id' => $vid, 'job' => $j['job_uuid'], 'done' => 0, 'n' => 0, 'saved' => 0, 'cand' => ['kind' => 'vlm', 'prefix' => $j['prefix'], 'format' => AI_AG_VLM_FORMAT, 'run' => $j['job_uuid'], 'model' => [$p['model']['id'], $p['model']['version']], 'class_ids' => array_column($q, 'class_id')]],
                'refs' => [['vlm', $j['job_uuid']], ['job', $j['job_uuid']]]];
    }
    case 'agentic': {
        $cfg = array_filter(['detect' => $p['detect'], 'segment' => $p['segment'], 'vlm' => $p['vlm']]) + ['approve' => $p['approve'], 'planner' => 'auto', 'server_id' => $sid, 'tools' => array_values(array_diff(array_keys(AI_AG_TOOLS), ['train', 'publish_dataset', 'request_review', 'previous_images']))];   // treinar, publicar e pedir revisão são nós próprios
        $r = ai_ag_api($pdo, 'ag_create', 'POST', $uid, $adm, $names, ['version_id' => (int)$in['version']['version_id'], 'name' => $nm, 'instruction' => $p['instruction'], 'config' => $cfg, 'limits' => ['max_images' => $p['max_images']]], [], $deps, $x['depsFor']);
        return ['s' => 'running', 'state' => ['agent' => $r['uuid'], 'version_id' => (int)$in['version']['version_id'], 'job' => $r['job_uuid']], 'refs' => [['agentic', $r['uuid']], ['job', $r['job_uuid']]]];
    }
    case 'active': {
        $src = array_map(fn($b) => "{$b['kind']}:{$b['uuid']}", $in['batch'] ?? []);
        $r = ai_al_api($pdo, 'al_create', 'POST', $uid, $adm, $names, ['version_id' => (int)$in['version']['version_id'], 'name' => $nm, 'config' => ['strategies' => array_fill_keys($p['strategies'], ['weight' => 1]), 'combine' => 'weighted', 'budget' => $p['budget'], 'pool' => $p['pool'],
            'sources' => $src, 'index_version_id' => $in['index']['index_version_id'] ?? null, 'server_id' => $sid, 'task' => ['auto' => false]]], [], $deps);
        $c = ai_pj_row($pdo, 'SELECT id, job_uuid FROM aiimg_al_cycles WHERE uuid=?', [$r['uuid']]);
        return ['s' => 'running', 'state' => ['cycle' => $r['uuid'], 'version_id' => (int)$in['version']['version_id'], 'job' => $c['job_uuid']], 'refs' => [['active', $r['uuid']], ['job', $c['job_uuid']]]];
    }
    case 'review': {
        $vid = (int)$in['images']['version_id']; $shas = ai_pl_images($x, $in['images']); $o = ['version_id' => $vid];
        if (!$shas) return ['s' => 'done', 'state' => [], 'out' => ['images' => ai_pl_imgs($vid, []), 'version' => $o], 'stop' => 'Não há imagens para rever'];
        try { $r = ai_wf_api($pdo, 'wf_task_create', 'POST', $uid, $adm, $names, ['version_id' => $vid, 'name' => $p['name'] !== '' ? $p['name'] : $nm, 'shas' => $shas, 'assignees' => $p['assignees'], 'reviewer_id' => $p['reviewer_id'] ?: null, 'priority' => (int)$p['priority'], 'four_eyes' => $p['four_eyes'],
            'description' => trim($p['notes'] . "\nCriada pelo pipeline «{$x['run']['name']}».")], [], $deps); }
        catch (AiPjError $e) { if ($e->getCode() !== 409) throw $e; return ['s' => 'done', 'state' => [], 'out' => ['images' => ai_pl_imgs($vid, []), 'version' => $o], 'stop' => $e->getMessage()]; }   // já há quem as esteja a rever: não é uma falha
        return ['s' => 'waiting', 'state' => ['task' => (int)$r['task']['id'], 'version_id' => $vid], 'refs' => [['task', (string)$r['task']['id']]], 'msg' => $r['skipped'] ? "{$r['skipped']} imagens já estavam noutra tarefa aberta e ficaram de fora" : null];
    }
    case 'train': {
        $vid = (int)$in['dataset']['version_id']; $S = ai_pl_scope($x, $vid); $fw = ai_pl_fw($pdo, $p['base']);
        $cl = $p['classes'] ? ai_pl_classes($x, $S, $p['classes']) : (ai_tr_api($pdo, 'tr_options', 'GET', $uid, $adm, $names, [], ['version_id' => $vid], $deps, $x['depsFor'], $x['isAdm'])['selected'] ?? []);
        $r = ai_tr_api($pdo, 'tr_create', 'POST', $uid, $adm, $names, ['version_id' => $vid, 'name' => $nm, 'framework' => $fw, 'base' => $p['base'], 'classes' => $cl, 'params' => ai_pl_train_params($x), 'assume_complete' => $p['assume_complete'], 'server_id' => $sid,
            'eval_test' => false, 'accept_license' => true], [], $deps, $x['depsFor'], $x['isAdm']);   // a licença foi aceite por quem confirmou o lançamento (confirm_json da execução)
        return ['s' => 'running', 'state' => ['training' => $r['uuid']], 'refs' => [['training', $r['uuid']]]];
    }
    case 'distill': return ai_pl_distill($x, $sid, $nm);
    case 'evaluate': return ai_pl_evaluate($x, ['phase' => $p['test'] ? 'test' : 'errors']);
    case 'export': {
        $r = ai_ts_api($pdo, 'ts_export', 'POST', $uid, $adm, $names, ['uuid' => $in['model']['training'], 'variants' => $p['variants'], 'calibration' => $p['calibration'], 'server_id' => $sid ?: ai_pl_server_for($x, $in['model']['training'])], [], $deps, $x['depsFor'], $x['isAdm']);
        return ['s' => 'running', 'state' => ['export' => $r['uuid'], 'job' => $r['job_uuid']], 'refs' => [['export', $r['uuid']], ['job', $r['job_uuid']]]];
    }
    }
    ai_pj_fail(500, 'Operação desconhecida');
    return [];
}
function ai_pl_server_for(array $x, string $train): ?int { return json_decode(ai_pj_row($x['pdo'], 'SELECT config_json FROM aiimg_tr_runs WHERE uuid=?', [$train])['config_json'] ?? '{}', true)['server_id'] ?? null; }

function ai_pl_prepare(array $x, array $s): array {   // md_prepare aceita até 1000 imagens de cada vez: um bloco por volta, sem esperar pelos anteriores
    $v = $x['in']['images']; $all = ai_pl_images($x, $v); $vid = (int)$v['version_id'];
    if (!$all) return ['s' => 'done', 'state' => $s, 'out' => ['images' => ai_pl_imgs($vid, [])], 'stop' => 'Não entraram imagens'];
    $refs = [];
    if ($s['pos'] < count($all)) {
        $r = ai_md_api($x['pdo'], 'md_prepare', 'POST', $x['uid'], $x['adm'], ['version_id' => $vid, 'variants' => $x['p']['variants'], 'only' => array_slice($all, $s['pos'], 1000), 'retry' => (int)$x['node']['attempt'] > 1, 'server_id' => $x['p']['server_id'] ?? null], [], $x['deps']);
        if ($r['job_uuid']) { $s['jobs'][] = $r['job_uuid']; $refs[] = ['job', $r['job_uuid']]; $s['images'] += (int)$r['images']; }
        if (!$r['more']) $s['pos'] += 1000;
        return ['s' => 'running', 'state' => $s, 'refs' => $refs];
    }
    $bad = 0;
    foreach ($s['jobs'] as $j) { $d = ai_emb_done(($x['deps']['job_status'])($j)); if ($d === null) return ['s' => 'running', 'state' => $s]; if (!$d) $bad++; }
    ai_md_sync($x['pdo'], $x['deps'], $s['jobs']);
    if ($bad) ai_pl_jobfail($x['deps'], end($s['jobs']), "$bad de " . count($s['jobs']) . ' tarefas falharam');
    return ['s' => 'done', 'state' => $s, 'out' => ['images' => ai_pl_imgs($vid, $all)]];
}
function ai_pl_batch(array $x, ?int $sid, string $nm): array {   // detecção e segmentação: um lote do módulo, com as imagens que entraram
    ['pdo' => $pdo, 'p' => $p, 'in' => $in] = $x; $k = $x['op'] === 'detect' ? 'gd' : 'sam'; $b = $in['batch'] ?? null;
    $vid = (int)($in['images']['version_id'] ?? $b['version_id']); $S = ai_pl_scope($x, $vid);
    $q = ['version_id' => $vid, 'server_id' => $sid, 'name' => $nm, 'model_id' => $p['model']['id'], 'model_version' => $p['model']['version']];
    $shas = isset($in['images']) ? ai_pl_images($x, $in['images']) : null;
    $none = fn($t) => ['s' => 'done', 'state' => [], 'out' => ['images' => ai_pl_imgs($vid, [])], 'stop' => $t];
    if ($shas === []) return $none('Não entraram imagens');
    if ($b) {   // caixas da detecção → prompts de caixa do SAM 3 (as 16 mais confiantes por imagem, como na página do módulo)
        if ($b['kind'] !== 'gd') ai_pj_fail(422, 'A segmentação parte das caixas de uma deteção');
        $c = ai_pl_cand($pdo, $b); $ax = ai_pl_ax($x, $S); $per = []; $keep = $shas !== null ? array_flip($shas) : null;
        foreach ($c['shards'] as $i) ai_ag_cand_docs($ax, $c, $i, function ($sha, $dim, $anns) use (&$per, $keep) {
            if ($keep !== null && !isset($keep[$sha])) return;
            $anns = array_values(array_filter($anns, 'ai_wf_bbox')); usort($anns, fn($m, $n) => ($n['confidence'] ?? 0) <=> ($m['confidence'] ?? 0));
            foreach (array_slice($anns, 0, AI_GD_TO_SAM_MAX) as $n) $per[$sha][] = ['kind' => 'box', 'class_id' => $n['class']['id'], 'boxes' => [['box' => ai_wf_bbox($n), 'label' => 1]]];
        });
        if (!$per) return $none('A deteção não encontrou caixas para segmentar');
        $q['per_image'] = $per; $asked = array_keys($per);
    } else {
        if (!$p['prompts']) ai_pj_fail(422, 'Indica o que procurar, ou liga uma deteção');
        $pr = ai_pl_prompts($x, $S, $p['prompts']); $q += ['shas' => $shas, 'prompts' => $k === 'gd' ? $pr : array_map(fn($t) => ['kind' => 'text'] + $t, $pr)]; $asked = $shas;
    }
    $q += $k === 'gd' ? ['box_threshold' => $p['box_threshold'], 'text_threshold' => $p['text_threshold']] : ['threshold' => $p['threshold']];
    $r = $k === 'gd' ? ai_gd_api($pdo, 'gd_batch_create', 'POST', $x['uid'], $x['adm'], $x['names'], $q, [], $x['deps']) : ai_sam_api($pdo, 'sam_batch_create', 'POST', $x['uid'], $x['adm'], $x['names'], $q, [], $x['deps']);
    return ['s' => 'running', 'state' => ['kind' => $k, 'batch' => $r['uuid'], 'version_id' => $vid, 'job' => $r['uuid'], 'done' => 0, 'n' => 0, 'saved' => 0, 'asked' => $asked], 'refs' => [[$k === 'gd' ? 'grounding' : 'sam3', $r['uuid']], ['job', $r['uuid']]]];
}
function ai_pl_cand(PDO $pdo, array $b): array {   // lote pronto → onde estão as candidatas
    $r = ai_pj_row($pdo, 'SELECT status, error, summary_json FROM aiimg_' . ($b['kind'] === 'gd' ? 'gd' : 'sam') . '_batches WHERE uuid=?', [$b['uuid']]);
    if (!$r || $r['status'] !== 'ready') ai_pj_fail(409, 'As previsões já não estão disponíveis' . (!empty($r['error']) ? ": {$r['error']}" : ''));
    return ['kind' => $b['kind'], 'prefix' => ($b['kind'] === 'gd' ? 'grounding' : 'sam3') . "/batches/{$b['uuid']}/out", 'shards' => array_map('intval', (json_decode($r['summary_json'], true) ?: [])['shards'] ?? [])];
}
function ai_pl_distill(array $x, ?int $sid, string $nm): array {
    ['pdo' => $pdo, 'uid' => $uid, 'adm' => $adm, 'names' => $names, 'deps' => $deps, 'p' => $p, 'in' => $in] = $x;
    $vid = (int)$in['dataset']['version_id']; $S = ai_pl_scope($x, $vid); $T = []; $pr = $p['prompts'] ? ai_pl_prompts($x, $S, $p['prompts']) : [];
    if ($p['teacher']) { if (!$pr) ai_pj_fail(422, 'Faltam as frases do professor'); $T[] = ['model_id' => $p['teacher']['id'], 'model_version' => $p['teacher']['version'], 'prompts' => $pr]; }
    if (!empty($in['teacher'])) $T[] = ['model_id' => $in['teacher']['model_id'], 'model_version' => $in['teacher']['model_version']];
    if (!$T) ai_pj_fail(422, 'Escolhe um professor por frases ou liga um modelo treinado à entrada «professor»');
    if (!$p['pseudo'] && $p['method'] === 'none') ai_pj_fail(422, 'Liga os pseudo-labels, a destilação, ou os dois: sem nenhum, usa a operação Treino');
    if ($p['method'] !== 'none' && empty($in['teacher'])) ai_pj_fail(422, 'A destilação precisa de um modelo treinado ligado à entrada «professor»');
    $cl = $p['classes'] ? ai_pl_classes($x, $S, $p['classes']) : array_values(array_unique(array_merge(array_column($pr, 'class_id'), !empty($in['teacher']) ? array_column(json_decode(ai_pj_row($pdo, 'SELECT config_json FROM aiimg_tr_runs WHERE uuid=?', [$in['teacher']['training']])['config_json'], true)['classes'], 'id') : [])));
    $api = fn(string $a, array $b) => ai_ts_api($pdo, $a, 'POST', $uid, $adm, $names, $b, [], $deps, $x['depsFor'], $x['isAdm']);
    $s = $api('ts_create', ['version_id' => $vid, 'name' => $nm, 'classes' => $cl, 'teachers' => $T, 'student' => ['framework' => ai_pl_fw($pdo, $p['student']), 'base' => $p['student']], 'accept_teachers' => true,   // confirmado por quem lançou (confirm_json)
        'policy' => ['mode' => 'fixed', 'accept' => $p['accept'], 'doubt' => min(0.3, $p['accept']), 'assume_complete' => $p['assume_complete'], 'max_images' => $p['max_images']]]);
    $st = ['study' => $s['uuid'], 'phase' => 'round', 'round' => null];
    if ($p['pseudo']) { $api('ts_round', ['uuid' => $s['uuid'], 'server_id' => $sid]); $st['round'] = ai_pj_row($pdo, 'SELECT r.uuid FROM aiimg_ts_rounds r JOIN aiimg_ts_studies t ON t.id=r.study_id WHERE t.uuid=? ORDER BY r.id DESC LIMIT 1', [$s['uuid']])['uuid']; }
    $o = ['s' => 'running', 'state' => $st, 'refs' => [['study', $s['uuid']]]];
    return $p['pseudo'] ? $o : ai_pl_distill_train($x, $o['state'], $o['refs']);
}
function ai_pl_distill_train(array $x, array $s, array $refs = []): array {
    $p = $x['p']; $t = $x['in']['teacher'] ?? null;
    $r = ai_ts_api($x['pdo'], 'ts_train', 'POST', $x['uid'], $x['adm'], $x['names'], ['uuid' => $s['study'], 'round' => $s['round'], 'name' => ai_pl_name($x), 'params' => ai_pl_train_params($x), 'server_id' => $p['server_id'] ?? null, 'eval_test' => false, 'accept_license' => true,
        'distill' => $p['method'] !== 'none' ? ['model_id' => $t['model_id'], 'model_version' => $t['model_version'], 'method' => $p['method']] : null], [], $x['deps'], $x['depsFor'], $x['isAdm']);
    return ['s' => 'running', 'state' => ['phase' => 'train', 'training' => $r['uuid']] + $s, 'refs' => array_merge($refs, [['training', $r['uuid']]])];
}
// Medir no teste (se pedido) → analisar erros → decidir se o modelo segue (só pela validação)
function ai_pl_evaluate(array $x, array $s): array {
    ['pdo' => $pdo, 'uid' => $uid, 'adm' => $adm, 'names' => $names, 'deps' => $deps, 'p' => $p] = $x; $u = $x['in']['model']['training']; $ref = "tr:$u"; $refs = [];
    $row = fn() => ai_pj_row($pdo, 'SELECT * FROM aiimg_tr_runs WHERE uuid=?', [$u]) ?: ai_pj_fail(404, 'O treino já não existe');
    $r = $row(); $e = ai_tr_evals($pdo, (int)$r['id']);
    if ($s['phase'] === 'test') {
        if (!$e['test'] && empty($s['asked'])) { ai_tr_api($pdo, 'tr_eval', 'POST', $uid, $adm, $names, ['uuid' => $u, 'split' => 'test'], [], $deps, $x['depsFor'], $x['isAdm']); return ['s' => 'running', 'state' => ['asked' => true] + $s]; }
        ai_tr_sync($pdo, $deps, $x['depsFor'], $x['isAdm'], $names, (int)$r['id']); $r = $row(); $e = ai_tr_evals($pdo, (int)$r['id']);
        if (!$e['test']) { if ($r['status'] === 'evaluating') return ['s' => 'running', 'state' => $s]; ai_pj_fail(422, 'A medição no teste falhou: ' . ($r['error'] ?: 'ver a página Training')); }
        $s['phase'] = 'errors';
    }
    if (!$e['val']) ai_pj_fail(422, 'Este treino não tem a validação medida');
    if ($s['phase'] === 'errors' && $p['errors']) {
        $an = ai_xp_analyses($pdo, $ref);
        if (empty($s['analysis'])) {
            if (!in_array($an['val']['status'] ?? '', ['running', 'importing', 'ready'], true)) { ai_xp_api($pdo, 'xp_analyze', 'POST', $uid, $adm, $names, ['ref' => $ref, 'server_id' => $p['server_id'] ?? null], [], $deps, $x['depsFor']); $an = ai_xp_analyses($pdo, $ref); }
            $s['analysis'] = $an['val']['uuid']; $refs = [['analysis', $s['analysis']], ['job', $s['analysis']]]; $s['job'] = $s['analysis'];
        }
        ai_xp_sync($pdo, $deps, $x['depsFor'], $ref); $a = ai_pj_row($pdo, 'SELECT status, error FROM aiimg_xp_analyses WHERE uuid=?', [$s['analysis']]);
        if (in_array($a['status'], ['running', 'importing'], true)) return ['s' => 'running', 'state' => $s, 'refs' => $refs];
        if ($a['status'] !== 'ready') throw new AiPlJobFail('A análise dos erros falhou: ' . ($a['error'] ?: 'ver a página Experiments'), 424);
    }
    $m = $e['val']['total']['ap50'] ?? null; $rep = ['ref' => $ref, 'analysis' => $s['analysis'] ?? null, 'val' => array_intersect_key($e['val']['total'], ['ap50' => 1, 'ap' => 1, 'precision' => 1, 'recall' => 1, 'f1' => 1]), 'test' => $p['test'] && $e['test'] ? array_intersect_key($e['test']['total'], ['ap50' => 1, 'ap' => 1, 'f1' => 1]) : null];
    $f = fn($v) => str_replace('.', ',', (string)round(100 * $v, 1)) . ' %';
    return ['s' => 'done', 'state' => ['phase' => 'done'] + $s, 'refs' => $refs, 'out' => ['model' => $x['in']['model'], 'report' => $rep], 'stop' => $p['min_ap50'] > 0 && ($m === null || $m < $p['min_ap50']) ? 'AP50 na validação de ' . ($m === null ? 'valor desconhecido' : $f($m)) . ', abaixo do mínimo de ' . $f($p['min_ap50']) : null];
}

// ───────────────────────── ver se já acabou ─────────────────────────
function ai_pl_poll(array $x): array {
    ['pdo' => $pdo, 'uid' => $uid, 'adm' => $adm, 'names' => $names, 'deps' => $deps, 'p' => $p, 'in' => $in, 'state' => $s] = $x;
    $run = ['s' => 'running', 'state' => $s];
    $job = function (string $what) use ($deps, $s): bool { $d = ai_emb_done(($deps['job_status'])((string)$s['job'])); if ($d === false) ai_pl_jobfail($deps, $s['job'], $what); return $d === true; };
    switch ($x['op']) {
    case 'import': {
        if (!$job('Importação')) return $run;
        $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_io WHERE id=?', [$s['io']]);
        if (!isset($s['before'])) { $s['before'] = $r['collection_id'] ? (int)(ai_pj_row($pdo, 'SELECT MAX(id) AS m FROM aiimg_items WHERE collection_id=?', [$r['collection_id']])['m'] ?? 0) : 0; return ['s' => 'running', 'state' => $s]; }   // guarda-se antes de aplicar: daqui se sabe o que é novo
        if ($r['status'] !== 'applied') { $q = ai_io_api($pdo, 'io_apply', 'POST', $uid, $adm, $names, ['id' => $s['io'], 'split' => $p['split'], 'add_missing_classes' => $p['add_classes']], [], $deps); if (!$q['done']) return $run; $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_io WHERE id=?', [$s['io']]); }
        $a = json_decode($r['apply_json'], true); $vid = (int)$a['version_id'];
        $st = $pdo->prepare('SELECT i.sha256 FROM aiimg_items i JOIN aiimg_ds_members m ON m.item_id=i.id AND m.version_id=? WHERE i.collection_id=? AND i.id>? ORDER BY i.id LIMIT ' . (AI_PL_IMAGES_MAX + 1)); $st->execute([$vid, $r['collection_id'], $s['before']]);
        $n = array_values(array_unique($st->fetchAll(PDO::FETCH_COLUMN))); $over = count($n) > AI_PL_IMAGES_MAX; $n = array_slice($n, 0, AI_PL_IMAGES_MAX);
        return ['s' => 'done', 'state' => $s + ['added' => (int)$a['added'], 'annotations' => $a['annotations']], 'out' => ['images' => ai_pl_imgs($vid, $n), 'version' => ['version_id' => $vid]], 'stop' => $n ? null : 'Nenhuma imagem nova na origem', 'msg' => $over ? 'Entraram mais de ' . AI_PL_IMAGES_MAX . ' imagens: seguem as primeiras' : null];
    }
    case 'prepare': return ai_pl_prepare($x, $s);
    case 'embed': case 'similar': {
        if (!$job($x['op'] === 'embed' ? 'Embeddings' : 'Pesquisa')) return $run;
        $S = ai_pl_scope($x, (int)$in[$x['op'] === 'embed' ? 'version' : 'images']['version_id']);
        $r = ai_ag_step(ai_pl_ax($x, $S), ['tool' => $x['op'] === 'embed' ? 'dino_index' : 'similar_search', 'job_uuid' => $s['job'], 'data_json' => ai_ds_json($s)], []);
        if (!$r) return $run;
        if ($r['status'] === 'queued') return ['s' => 'running', 'state' => ['job' => $r['job_uuid']] + $r['data'] + $s, 'refs' => [['job', $r['job_uuid']]]];
        if ($x['op'] === 'embed') return ['s' => 'done', 'state' => $s + $r['result'], 'out' => ['index' => ['index_version_id' => $r['result']['index_version_id']], 'images' => isset($in['version']['shas']) ? $in['version'] : ['version_id' => (int)$S['id']]]];
        $test = ai_xp_test($pdo, (int)$S['dataset_id']); $sh = array_values(array_filter($r['shas'], fn($h) => !isset($test[$h])));
        return ['s' => 'done', 'state' => array_diff_key($s, ['queries' => 1]) + $r['result'], 'out' => ['images' => ai_pl_imgs((int)$S['id'], $sh)], 'stop' => $sh ? null : 'Nenhuma imagem com essa semelhança'];
    }
    case 'detect': case 'segment': case 'classify': return ai_pl_candidates($x, $s, $job);
    case 'agentic': {
        $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_ag_runs WHERE uuid=?', [$s['agent']]); if (!$r) ai_pj_fail(404, 'A execução do agente já não existe');
        $r = ai_ag_sync($pdo, $r, $deps);
        if ($r['status'] === 'awaiting') return ['s' => 'waiting', 'state' => ['wait' => 'O plano do agente espera aprovação no AI Assistant'] + $s];
        if (!in_array($r['status'], AI_AG_FINAL, true)) return ['s' => 'running', 'state' => array_diff_key($s, ['wait' => 1])];
        if (in_array($r['status'], ['failed', 'cancelled'], true)) ai_pj_fail(422, 'O agente ' . ($r['status'] === 'failed' ? 'falhou' : 'foi interrompido') . (!empty($r['error']) ? ": {$r['error']}" : ''));
        $st = $pdo->prepare('SELECT DISTINCT image_sha256 FROM aiimg_ag_anns WHERE run_id=? LIMIT ' . AI_PL_IMAGES_MAX); $st->execute([$r['id']]); $sh = $st->fetchAll(PDO::FETCH_COLUMN);
        return ['s' => 'done', 'state' => $s, 'out' => ['images' => ai_pl_imgs($s['version_id'], $sh)], 'stop' => $sh ? null : 'O agente não propôs anotações'];
    }
    case 'active': {
        $c = ai_pj_row($pdo, 'SELECT * FROM aiimg_al_cycles WHERE uuid=?', [$s['cycle']]); if (!$c) ai_pj_fail(404, 'O ciclo já não existe');
        if (in_array($c['status'], AI_AL_OPEN, true)) { ai_al_sync($pdo, $deps['job_status'], $x['depsFor'], $x['isAdm'], $names, (int)$c['id'], 1); $c = ai_pj_row($pdo, 'SELECT * FROM aiimg_al_cycles WHERE id=?', [$c['id']]); }
        if (in_array($c['status'], AI_AL_OPEN, true)) return $run;
        if ($c['status'] === 'failed') throw new AiPlJobFail('Active Learning: ' . ($c['error'] ?: 'a selecção falhou'), 424);
        if ($c['status'] === 'cancelled') ai_pj_fail(409, 'O ciclo de Active Learning foi cancelado');
        $st = $pdo->prepare('SELECT sha256 FROM aiimg_al_items WHERE cycle_id=? ORDER BY pos'); $st->execute([$c['id']]); $sh = $st->fetchAll(PDO::FETCH_COLUMN);
        return ['s' => 'done', 'state' => $s, 'out' => ['images' => ai_pl_imgs($s['version_id'], $sh)], 'stop' => $sh ? null : 'Nenhuma imagem escolhida'];
    }
    case 'review': {
        $t = ai_pj_row($pdo, 'SELECT * FROM aiimg_wf_tasks WHERE id=?', [$s['task']]); if (!$t) ai_pj_fail(404, 'A tarefa de revisão já não existe');
        if ($t['status'] === 'open') ai_wf_refresh($pdo, (int)$t['id']);
        $n = ai_wf_counts($pdo, [(int)$t['id']])[(int)$t['id']]; $tot = array_sum(array_intersect_key($n, AI_WF_STATES)); $s['progress'] = ['done' => $n['approved'], 'total' => $tot];
        if ($t['status'] === 'open' && $n['approved'] < $tot) return ['s' => 'waiting', 'state' => $s];
        $st = $pdo->prepare("SELECT sha256 FROM aiimg_wf_items WHERE task_id=? AND state='approved' ORDER BY pos"); $st->execute([$t['id']]); $sh = $st->fetchAll(PDO::FETCH_COLUMN);
        return ['s' => 'done', 'state' => $s, 'out' => ['images' => ai_pl_imgs($s['version_id'], $sh), 'version' => ['version_id' => $s['version_id']]], 'stop' => $sh ? null : 'A tarefa foi fechada sem imagens aprovadas'];
    }
    case 'distill':
        if ($s['phase'] === 'round') {
            ai_ts_sync($pdo, $deps, $x['depsFor'], 5);
            $r = ai_pj_row($pdo, 'SELECT status, error FROM aiimg_ts_rounds WHERE uuid=?', [$s['round']]); if (!$r) ai_pj_fail(404, 'O ciclo já não existe');
            if ($r['status'] === 'failed') throw new AiPlJobFail('Pseudo-labels: ' . ($r['error'] ?: 'o ciclo falhou'), 424);
            if ($r['status'] === 'cancelled') ai_pj_fail(409, 'O ciclo de pseudo-labels foi cancelado');
            return $r['status'] === 'ready' ? ai_pl_distill_train($x, $s) : $run;
        }
        // sem break: a segunda metade é um treino igual aos outros
    case 'train': {
        $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_tr_runs WHERE uuid=?', [$s['training']]); if (!$r) ai_pj_fail(404, 'O treino já não existe');
        if (!in_array($r['status'], ['done', 'failed', 'cancelled'], true)) { ai_tr_sync($pdo, $deps, $x['depsFor'], $x['isAdm'], $names, (int)$r['id']); $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_tr_runs WHERE id=?', [$r['id']]); }
        if ($r['status'] === 'failed') throw new AiPlJobFail('Treino: ' . ($r['error'] ?: 'falhou'), 424);
        if ($r['status'] === 'cancelled') ai_pj_fail(409, 'O treino foi cancelado');
        if ($r['status'] !== 'done') return $run;
        return ['s' => 'done', 'state' => $s, 'out' => ['model' => ['training' => $r['uuid'], 'model_id' => $r['model_id'], 'model_version' => $r['model_version']]], 'refs' => [['model', "{$r['model_id']}@{$r['model_version']}"]]];
    }
    case 'evaluate': return ai_pl_evaluate($x, $s);
    case 'export': {
        ai_ts_sync($pdo, $deps, $x['depsFor'], 5);
        $r = ai_pj_row($pdo, 'SELECT * FROM aiimg_ts_exports WHERE uuid=?', [$s['export']]); if (!$r) ai_pj_fail(404, 'A exportação já não existe');
        if ($r['status'] === 'failed') throw new AiPlJobFail('Exportação: ' . ($r['error'] ?: 'falhou'), 424);
        if ($r['status'] !== 'ready') return $run;
        $V = json_decode($r['result_json'], true)['variants'] ?? []; $ok = array_values(array_column(array_filter($V, fn($v) => empty($v['error'])), 'id'));
        if (!$ok) ai_pj_fail(422, 'Nenhuma variante foi convertida: ' . mb_substr((string)($V[0]['error'] ?? ''), 0, 300));
        return ['s' => 'done', 'state' => $s, 'out' => ['export' => ['export' => $r['uuid'], 'variants' => $ok, 'training' => $r['train_uuid']]], 'msg' => count($ok) < count($V) ? count($V) - count($ok) . ' variantes não se conseguiram converter (ver Teacher–Student)' : null];
    }
    }
    ai_pj_fail(500, 'Operação desconhecida');
    return [];
}
// Lê o resultado de um lote um fragmento de cada vez: conta, regista em que imagens há resultados e, se pedido, grava as propostas (sempre por validar)
function ai_pl_candidates(array $x, array $s, callable $job): array {
    ['pdo' => $pdo, 'uid' => $uid, 'adm' => $adm, 'names' => $names, 'deps' => $deps, 'p' => $p] = $x; $vlm = $x['op'] === 'classify'; $run = fn($s) => ['s' => 'running', 'state' => $s];
    if (!$job($x['node']['label'])) return $run($s);
    $S = ai_pl_scope($x, (int)$s['version_id']); $ax = ai_pl_ax($x, $S);
    if ($vlm) { if (!isset($s['cand']['shards'])) $s['cand']['shards'] = ai_ag_run_json($ax, $s['cand']['prefix'], $s['cand']['format'])['shards']; $c = $s['cand']; }
    else {
        $t = $s['kind'] === 'gd' ? 'gd' : 'sam'; $row = ai_pj_row($pdo, "SELECT status, error FROM aiimg_{$t}_batches WHERE uuid=?", [$s['batch']]);
        if (($row['status'] ?? '') === 'queued') { $t === 'gd' ? ai_gd_api($pdo, 'gd_batches', 'GET', $uid, $adm, $names, [], [], $deps) : ai_sam_api($pdo, 'sam_batches', 'GET', $uid, $adm, $names, [], [], $deps); $row = ai_pj_row($pdo, "SELECT status, error FROM aiimg_{$t}_batches WHERE uuid=?", [$s['batch']]); }
        if (($row['status'] ?? '') !== 'ready') throw new AiPlJobFail($x['node']['label'] . ': ' . (($row['error'] ?? '') ?: 'o lote não ficou pronto'), 424);
        $c = ai_pl_cand($pdo, ['kind' => $t, 'uuid' => $s['batch']]);
    }
    $hit = $s['hit'] ?? [];
    while ($s['done'] < count($c['shards'])) {
        $i = $c['shards'][$s['done']];
        ai_ag_cand_docs($ax, $c, $i, function ($sha, $dim, $anns) use (&$s, &$hit, $x, $S, $vlm, $p, $pdo, $uid, $adm, $names, $deps) {
            if (!$anns) return;
            $hit[] = $sha; $s['n'] += count($anns);
            if (!$vlm || !$p['save']) return;
            $cur = ai_an_current($pdo, (int)$S['dataset_id'], $sha);
            $new = array_values(array_filter($anns, fn($a) => !isset($cur[$a['id']])));
            foreach ($new as &$a) $a['ext'] = ['pipeline' => ['run' => $x['run']['uuid'], 'node' => $x['node']['node'], 'pipeline_sha256' => $x['run']['version_sha']]]; unset($a);
            if ($new) try { ai_gd_put($pdo, $S, $sha, $new, $dim, $uid, $adm, $names, $deps['store']); $s['saved'] += count($new); }
            catch (AiPjError $e) { if ($e->getCode() === 403 || $e->getCode() >= 500) throw $e; $s['errors'] = ($s['errors'] ?? 0) + 1; }
        });
        if (!$vlm && $p['save']) { $q = ['uuid' => $s['batch'], 'shard' => $i]; $r = $s['kind'] === 'gd' ? ai_gd_api($pdo, 'gd_batch_import', 'POST', $uid, $adm, $names, $q, [], $deps) : ai_sam_api($pdo, 'sam_batch_import', 'POST', $uid, $adm, $names, $q, [], $deps); $s['saved'] = (int)$r['imported']['saved']; }
        $s['done']++; $s['hit'] = $hit; $s['progress'] = ['done' => $s['done'], 'total' => count($c['shards'])];
        if ($s['done'] < count($c['shards']) && time() >= $x['budget']) return $run($s);
    }
    $vid = (int)$s['version_id']; $all = $p['follow'] === 'all' ? ($vlm ? ai_pl_images($x, $x['in']['images']) : $s['asked']) : array_values(array_unique($hit));
    $o = ['images' => ai_pl_imgs($vid, $all)] + ($vlm ? [] : ['batch' => ['kind' => $s['kind'], 'uuid' => $s['batch'], 'version_id' => $vid]]);
    return ['s' => 'done', 'state' => array_diff_key($s, ['hit' => 1, 'asked' => 1]) + ['images' => count(array_unique($hit))], 'out' => $o, 'stop' => $all ? null : 'Não se encontrou nada nestas imagens', 'msg' => !empty($s['errors']) ? "{$s['errors']} imagens recusaram as propostas" : null];
}

// ───────────────────────── parar, retomar e origem ─────────────────────────
function ai_pl_stop(array $x): void {   // pára as tarefas do nó. O que já está gravado fica.
    ['pdo' => $pdo, 'uid' => $uid, 'adm' => $adm, 'names' => $names, 'deps' => $deps, 'state' => $s] = $x;
    $try = function (callable $f) { try { $f(); } catch (AiPjError $e) {} };   // já tinha acabado: não há nada a parar
    if (!empty($s['agent'])) $try(fn() => ai_ag_api($pdo, 'ag_cancel', 'POST', $uid, $adm, $names, ['uuid' => $s['agent']], [], $deps, $x['depsFor']));
    if (!empty($s['cycle'])) $try(fn() => ai_al_api($pdo, 'al_cancel', 'POST', $uid, $adm, $names, ['uuid' => $s['cycle']], [], $deps));
    if (!empty($s['training'])) $try(fn() => ai_tr_api($pdo, 'tr_cancel', 'POST', $uid, $adm, $names, ['uuid' => $s['training']], [], $deps, $x['depsFor'], $x['isAdm']));
    elseif (!empty($s['study'])) $try(fn() => ai_ts_api($pdo, 'ts_cancel', 'POST', $uid, $adm, $names, ['uuid' => $s['study']], [], $deps, $x['depsFor'], $x['isAdm']));
    if ($x['op'] === 'evaluate' && ($s['phase'] ?? '') === 'test') $try(fn() => ai_tr_api($pdo, 'tr_cancel', 'POST', $uid, $adm, $names, ['uuid' => $x['in']['model']['training']], [], $deps, $x['depsFor'], $x['isAdm']));
    foreach (array_filter(array_merge([$s['job'] ?? null], $s['jobs'] ?? [])) as $j) $try(fn() => ($deps['job_cancel'])($j));
}
// Uma nova tentativa aproveita o que o módulo já guardou: um treino continua do último checkpoint em vez de recomeçar → resultado como ai_pl_start, ou null (começar de novo)
function ai_pl_resume_node(array $x): ?array {
    $s = $x['state'];
    if (in_array($x['op'], ['import', 'embed', 'similar', 'detect', 'segment', 'classify', 'export'], true) && !empty($s['job']) && ($s['reused'] ?? '') !== $s['job'] && ai_emb_done(($x['deps']['job_status'])($s['job'])) === true)
        return ['s' => 'running', 'state' => ['reused' => $s['job']] + $s, 'msg' => 'A tarefa já tinha terminado: continua da leitura do resultado'];   // só uma vez: se voltar a falhar, começa de novo
    if (empty($s['training']) || !in_array($x['op'], ['train', 'distill'], true)) return null;
    $r = ai_pj_row($x['pdo'], 'SELECT status FROM aiimg_tr_runs WHERE uuid=?', [$s['training']]);
    if (($r['status'] ?? '') === 'done') return ['s' => 'running', 'state' => $s];
    if (!in_array($r['status'] ?? '', ['failed', 'cancelled'], true) || !ai_tr_checkpoints($x['pdo'], $s['training'])) return null;
    $o = ai_tr_api($x['pdo'], 'tr_resume', 'POST', $x['uid'], $x['adm'], $x['names'], ['uuid' => $s['training']], [], $x['deps'], $x['depsFor'], $x['isAdm']);
    return ['s' => 'running', 'state' => $s, 'msg' => "Retomado do checkpoint da época {$o['epoch']}"];
}
// Estado das anotações validadas e da cobertura de um dataset: um treino com as mesmas entradas mas outras anotações não é o mesmo treino
function ai_pl_ann_fp(PDO $pdo, int $did): string {
    $a = ai_pj_row($pdo, 'SELECT MAX(id) AS m, COUNT(*) AS n FROM aiimg_annotations WHERE dataset_id=? AND is_current=1', [$did]); $c = ai_pj_row($pdo, 'SELECT MAX(id) AS m, COUNT(*) AS n FROM aiimg_an_coverage WHERE dataset_id=? AND is_current=1', [$did]);
    return "{$a['m']}/{$a['n']}/{$c['m']}/{$c['n']}";
}
function ai_pl_fp(array $x, array $v): array {   // valor de uma porta → o que o identifica, sem listas longas
    $o = array_diff_key($v, ['shas' => 1]);
    if (isset($v['shas'])) { $l = $v['shas']; sort($l); $o['images'] = hash('sha256', implode("\n", $l)); }
    elseif (isset($v['version_id']) && empty($v['manifest_sha256']) && !isset($v['uuid'])) { $m = ai_pj_row($x['pdo'], 'SELECT COUNT(*) AS n, MAX(item_id) AS m, SUM(item_id) AS s FROM aiimg_ds_members WHERE version_id=?', [(int)$v['version_id']]); $o['members'] = "{$m['n']}/{$m['m']}/{$m['s']}"; }
    return $o;
}
// Tarefas do Job Manager que fizeram o resultado de um nó (os treinos e estudos criam as suas)
function ai_pl_node_jobs(PDO $pdo, array $s, array $refs): array {
    $j = array_column(array_filter($refs, fn($r) => $r['kind'] === 'job'), 'ref');
    foreach (array_filter($refs, fn($r) => $r['kind'] === 'training') as $r) { $st = $pdo->prepare('SELECT j.job_uuid FROM aiimg_tr_jobs j JOIN aiimg_tr_runs t ON t.id=j.train_id WHERE t.uuid=? ORDER BY j.id'); $st->execute([$r['ref']]); $j = array_merge($j, $st->fetchAll(PDO::FETCH_COLUMN)); }
    if (!empty($s['round']) && ($r = ai_pj_row($pdo, 'SELECT config_json, job_uuid FROM aiimg_ts_rounds WHERE uuid=?', [$s['round']]))) $j = array_merge($j, array_column(json_decode($r['config_json'], true)['teachers'], 'job'), [$r['job_uuid']]);
    return array_values(array_unique(array_filter($j)));
}
