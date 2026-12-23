<?php
// tabs/aiimage.php — AI Image (Infraestrutura → AI Image): aplicação modular dentro do PK.
// Barra lateral própria + área de trabalho; cada módulo é um ficheiro JS em assets/aiimage/app/<id>.js
// carregado a pedido (sem recarregar o PK). Navegação por hash: index.php?tab=aiimage#/servers
// Para acrescentar um módulo: ver CLAUDE.md ("AI Image — como adicionar módulos").
// Dados/acções: api/aiimage.php. Agente: assets/aiimage/pk_aiimage_agent.py (+ worker).

// Registo dos módulos: id => [rótulo, ícone bootstrap-icons, opções]
//   'file' => true          → assets/aiimage/app/<id>.js existe (senão é placeholder "em desenvolvimento")
//   'collapse' => true      → recolhe a barra lateral ao entrar (áreas de trabalho largas)
//   'desc' => '…'           → texto do placeholder / subtítulo
//   'ctx' => true           → mostra a barra de contexto (projecto, dataset, versão, servidor) e preserva-o (core.js, api/aiimage_context.php)
$AIIMG_NAV = [
    'WORKSPACE' => [
        'overview'   => ['Overview', 'speedometer2', ['file' => true]],
        'projects'   => ['Projects', 'folder2-open', ['file' => true, 'desc' => 'Projectos de visão/IA: datasets, modelos e experiências agrupados.']],
        'datasets'   => ['Datasets', 'collection', ['file' => true, 'ctx' => true, 'desc' => 'Conjuntos de imagens, versões e divisões treino/validação/teste.']],
        'ontologies' => ['Ontologies', 'diagram-2', ['file' => true, 'desc' => 'Ontologias, correspondências entre classes e datasets agregados.']],
        'explorer'   => ['Data Explorer', 'grid-3x3-gap', ['file' => true, 'ctx' => true, 'collapse' => true, 'desc' => 'Explorar imagens: pesquisa, filtros, selecção, anotações, comparação de versões, subconjuntos e semelhança.']],
        'annotation' => ['Annotation Studio', 'bounding-box', ['file' => true, 'collapse' => true, 'ctx' => true, 'desc' => 'Anotação de imagens: caixas, classificação, atributos, imagens sem objectos.']],
        'tasks'      => ['Tasks & Review', 'kanban', ['file' => true, 'ctx' => true, 'desc' => 'Tarefas de anotação: distribuir imagens, estados, revisão, propostas automáticas, progresso e qualidade, publicar a versão revista.']],
    ],
    'INTELLIGENCE' => [
        'models'          => ['Models', 'boxes', ['file' => true, 'desc' => 'Registo de modelos, versões, métricas e pesos.']],
        'assistant'       => ['AI Assistant', 'chat-dots', ['file' => true, 'ctx' => true, 'desc' => 'Conversa com os agentes: procurar, anotar, segmentar, classificar, agrupar e treinar, com plano, confirmação e histórico por projecto.']],
        'active-learning' => ['Active Learning', 'arrow-repeat', ['file' => true, 'ctx' => true, 'desc' => 'Escolher o que anotar ou rever a seguir, com os motivos, e medir os modelos antes e depois de cada ciclo.']],
        'synthetic' => ['Imagens sintéticas', 'images', ['file' => true, 'ctx' => true, 'desc' => 'Criar variações de imagens de treino com uma instrução escrita, em modelos que correm nos vossos servidores, sem custos nem serviços externos.']],
        'pipelines'       => ['Pipelines', 'diagram-3', ['file' => true, 'ctx' => true, 'collapse' => true, 'desc' => 'Pipeline Builder: encadear operações da plataforma, lançá-las à mão, num horário ou com dados novos, e seguir cada resultado até à origem.']],
        'training'        => ['Training', 'cpu', ['file' => true, 'ctx' => true, 'desc' => 'Treinar detectores (YOLO, RT-DETR) nos servidores emparelhados: métricas, checkpoints, retoma, avaliação e registo do modelo.']],
        'teacher-student' => ['Teacher–Student', 'mortarboard', ['file' => true, 'ctx' => true, 'desc' => 'Modelos professores a treinar um estudante mais leve: pseudo-labels, destilação, exportação para dispositivos edge e comparação entre precisão e custo.']],
        'experiments'     => ['Experiments', 'graph-up', ['file' => true, 'ctx' => true, 'desc' => 'Consultar e comparar treinos e inferências: métricas, confusão, hiperparâmetros, erros e origem de cada resultado.']],
    ],
    'INFRASTRUCTURE' => [
        'servers'       => ['Servers', 'hdd-rack', ['file' => true]],
        'installations' => ['Installations', 'box-seam', ['file' => true]],
        'jobs'          => ['Jobs', 'list-task', ['file' => true]],
        'storage'       => ['Storage', 'database', ['file' => true]],
        'updates'       => ['Agent Updates', 'cloud-arrow-down', ['file' => true]],
        'settings'      => ['Settings', 'gear', ['desc' => 'Preferências da aplicação AI Image.']],
    ],
];
$aiDir = __DIR__ . '/../assets/aiimage/app/';
$aiMods = [];
foreach ($AIIMG_NAV as $sec => $items) {
    foreach ($items as $id => [$label, $icon, $opt]) {
        $hasFile = !empty($opt['file']) && is_file($aiDir . $id . '.js');
        $aiMods[] = ['id' => $id, 'label' => $label, 'icon' => $icon, 'section' => $sec, 'desc' => $opt['desc'] ?? '',
                     'collapse' => !empty($opt['collapse']), 'ctx' => !empty($opt['ctx']), 'file' => $hasFile, 'v' => $hasFile ? max(array_map('filemtime', array_merge([$aiDir . $id . '.js'], glob($aiDir . $id . '_*.js') ?: []))) : 0];
    }
}
$aiCoreV = @filemtime($aiDir . 'core.js') ?: 1;
?>
<style>
.aiimg { display:flex; gap:0; min-height:calc(100vh - 220px); border:1px solid #dee2e6; border-radius:10px; background:#fff; overflow:hidden; }
.aiimg-side { width:220px; flex:none; background:#f8f9fa; border-right:1px solid #dee2e6; display:flex; flex-direction:column; transition:width .15s; }
.aiimg-side .aiimg-head { display:flex; align-items:center; gap:8px; padding:10px 12px; font-weight:600; border-bottom:1px solid #dee2e6; white-space:nowrap; overflow:hidden; }
.aiimg-side .aiimg-head button { margin-left:auto; border:0; background:none; color:#6c757d; padding:2px 6px; border-radius:4px; }
.aiimg-side .aiimg-head button:hover { background:#e9ecef; }
.aiimg-nav { overflow-y:auto; padding:6px 0 12px; }
.aiimg-sec { font-size:.7em; letter-spacing:.08em; color:#868e96; font-weight:700; padding:12px 14px 4px; white-space:nowrap; }
.aiimg-nav a { display:flex; align-items:center; gap:10px; padding:6px 14px; color:#343a40; text-decoration:none; font-size:.9em; white-space:nowrap; border-left:3px solid transparent; }
.aiimg-nav a:hover { background:#e9ecef; }
.aiimg-nav a.active { background:#e7f1ff; color:#0a58ca; border-left-color:#0d6efd; font-weight:600; }
.aiimg-nav a i { font-size:1.05em; width:18px; text-align:center; flex:none; }
.aiimg-nav a .aiimg-dev { margin-left:auto; font-size:.65em; color:#adb5bd; }
.aiimg.collapsed .aiimg-side { width:52px; }
.aiimg.collapsed .aiimg-side .aiimg-title, .aiimg.collapsed .aiimg-nav a span, .aiimg.collapsed .aiimg-nav a .aiimg-dev { display:none; }
.aiimg.collapsed .aiimg-sec { font-size:0; padding:6px 0; border-top:1px solid #e9ecef; margin:4px 8px 0; }
.aiimg.collapsed .aiimg-nav a { justify-content:center; padding:8px 0; }
.aiimg.collapsed .aiimg-head { justify-content:center; padding:10px 0; }
.aiimg.collapsed .aiimg-head button { margin:0; }
.aiimg-main { flex:1; min-width:0; padding:16px 18px; overflow:auto; }
.aiimg-main h4 { margin-bottom:2px; }
.ai-meta { color:#6c757d; font-size:.85em; }
.ai-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(320px, 1fr)); gap:12px; }
.ai-card { border:1px solid #dee2e6; border-radius:10px; padding:14px; background:#fff; display:flex; flex-direction:column; gap:6px; }
.ai-card h6 { margin:0; font-weight:600; display:flex; align-items:center; gap:8px; }
.ai-dot { width:10px; height:10px; border-radius:50%; display:inline-block; flex:none; }
.ai-dot.on { background:#198754; box-shadow:0 0 0 3px rgba(25,135,84,.2); }
.ai-dot.off { background:#adb5bd; }
.ai-dot.wait { background:#ffc107; }
.ai-chart-box { border:1px solid #e9ecef; border-radius:6px; padding:6px 8px; background:#fff; }
.ai-chart { width:100%; height:auto; display:block; cursor:crosshair; }
.ai-tick { font-size:9px; fill:#6c757d; }
.ai-tip { position:fixed; z-index:2000; background:#fff; border:1px solid #dee2e6; border-radius:4px; padding:3px 7px; font-size:12px; pointer-events:none; box-shadow:0 2px 6px rgba(0,0,0,.12); }
.ai-charts { display:grid; grid-template-columns:repeat(auto-fill,minmax(230px,1fr)); gap:8px; }
.ai-bar { height:6px; background:#e9ecef; border-radius:3px; overflow:hidden; }
.ai-bar > div { height:100%; background:#0d6efd; }
.ai-bar > div.warn { background:#fd7e14; }
.ai-bar > div.bad { background:#dc3545; }
.ai-bar > div.res { background:#6f42c1; opacity:.6; }
.text-purple { color:#6f42c1; }
.ai-row { display:grid; grid-template-columns:70px 1fr 100px; gap:8px; align-items:center; font-size:.85em; }
.ai-actions { margin-top:auto; display:flex; gap:6px; flex-wrap:wrap; }
.ai-empty { padding:40px; text-align:center; color:#6c757d; border:1px dashed #ced4da; border-radius:10px; }
.ai-cmd { display:flex; gap:6px; }
.ai-cmd code { flex:1; display:block; background:#1e1e1e; color:#d4d4d4; padding:8px 10px; border-radius:6px; font-size:.82em; word-break:break-all; white-space:pre-wrap; }
.ai-stat { border:1px solid #dee2e6; border-radius:10px; padding:12px 14px; background:#fff; }
.ai-stat .ai-big { font-size:1.6em; font-weight:600; line-height:1.2; }
.ai-ctx { position:sticky; top:-16px; z-index:20; margin:-16px -18px 12px; padding:8px 18px; background:#f8fbff; border-bottom:1px solid #dee2e6; display:flex; flex-wrap:wrap; gap:8px 14px; align-items:center; font-size:.85em; }
.ai-ctx label { display:flex; align-items:center; gap:6px; margin:0; color:#495057; }
.ai-ctx select { width:auto; max-width:230px; }
.ai-ctx-issues { margin:-6px 0 10px; font-size:.82em; }
.ai-placeholder { max-width:640px; margin:40px auto; text-align:center; color:#6c757d; }
.ai-placeholder i.bi { font-size:2.6em; color:#adb5bd; }
@media (max-width: 768px) { .aiimg-side { width:52px; } .aiimg .aiimg-side .aiimg-title, .aiimg .aiimg-nav a span, .aiimg .aiimg-nav a .aiimg-dev { display:none; } .aiimg-nav a { justify-content:center; padding:8px 0; } .aiimg-sec { font-size:0; padding:6px 0; } }
</style>

<div class="aiimg" id="aiimg">
  <aside class="aiimg-side">
    <div class="aiimg-head"><i class="bi bi-image"></i><span class="aiimg-title">AI Image</span>
      <button type="button" id="aiimgToggle" title="Recolher/expandir a barra lateral"><i class="bi bi-layout-sidebar-inset"></i></button></div>
    <nav class="aiimg-nav">
      <?php $last = null; foreach ($aiMods as $m): if ($m['section'] !== $last): $last = $m['section']; ?>
        <div class="aiimg-sec"><?= htmlspecialchars($last) ?></div>
      <?php endif; ?>
        <a href="#/<?= htmlspecialchars($m['id']) ?>" data-mod="<?= htmlspecialchars($m['id']) ?>" title="<?= htmlspecialchars($m['label']) ?>">
          <i class="bi bi-<?= htmlspecialchars($m['icon']) ?>"></i><span><?= htmlspecialchars($m['label']) ?></span><?= $m['file'] ? '' : '<small class="aiimg-dev">em breve</small>' ?></a>
      <?php endforeach; ?>
    </nav>
  </aside>
  <section class="aiimg-main" id="aiimgMain"><div class="ai-meta">A carregar…</div></section>
</div>

<div class="modal fade" id="aiModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header"><h5 class="modal-title" id="aiModalTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body" id="aiModalBody"></div>
    </div>
  </div>
</div>

<script>window.AIIMG_CFG = <?= json_encode(['modules' => $aiMods, 'base' => 'assets/aiimage/app/', 'shell_v' => @filemtime(__DIR__ . '/../assets/shell/pk_shell_term.js') ?: 1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;</script>
<script src="assets/aiimage/app/core.js?v=<?= $aiCoreV ?>"></script>
