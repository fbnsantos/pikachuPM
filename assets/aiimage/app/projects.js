// AI Image → Projects: projectos com proprietário, colaboradores e papéis, permissões por projecto, etiquetas e
// referências para datasets, modelos, pipelines e experiências (api/aiimage.php → api/aiimage_projects.php).
// Tudo é verificado no servidor; aqui só se escondem os botões que o papel não permite.
// Lista: #/projects   ·   Projecto: #/projects?id=3&tab=refs|members|perms|audit
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, meta = null, cur = null, tab = 'refs', filt = {q: '', archived: false}, audit = null;
  const KIND_ICON = {dataset: 'collection', model: 'boxes', pipeline: 'diagram-3', experiment: 'graph-up'};
  const KIND_ONE = {dataset: 'dataset', model: 'modelo', pipeline: 'pipeline', experiment: 'experiência'};
  const ROLE_BADGE = {admin: 'dark', owner: 'primary', manager: 'success', researcher: 'info text-dark', annotator: 'warning text-dark', viewer: 'secondary'};
  const ACT = {'project.create': 'criou o projecto', 'project.update': 'alterou o projecto', 'project.archive': 'arquivou o projecto', 'project.unarchive': 'reactivou o projecto',
    'project.delete': 'apagou o projecto', 'project.owner': 'transferiu o projecto', 'member.add': 'acrescentou um colaborador', 'member.role': 'mudou um papel',
    'member.remove': 'retirou um colaborador', 'perms.update': 'alterou as permissões', 'asset.create': 'registou', 'asset.update': 'alterou', 'asset.share': 'partilhou com outro projecto',
    'asset.share_in': 'recebeu uma partilha', 'asset.unshare': 'retirou uma partilha', 'asset.delete': 'apagou o registo', 'denied': 'pedido recusado', 'store.perms': 'alterou as permissões do Storage',
    'collection.create': 'criou a colecção', 'collection.update': 'alterou a colecção', 'collection.import': 'importou originais para a colecção', 'collection.meta': 'alterou o agrupamento na colecção',
    'collection.remove': 'retirou imagens da colecção', 'collection.delete': 'apagou a colecção', 'dataset.create': 'criou o dataset', 'dataset.update': 'alterou o dataset', 'dataset.draft': 'criou uma versão de trabalho de',
    'dataset.discard': 'descartou a versão de trabalho de', 'dataset.add': 'acrescentou imagens a', 'dataset.remove': 'retirou imagens de', 'dataset.split': 'mudou splits em',
    'genimg.run': 'pediu imagens sintéticas para', 'genimg.accept': 'acrescentou imagens sintéticas a', 'dataset.autosplit': 'dividiu automaticamente', 'dataset.publish': 'publicou uma versão de', 'dataset.delete': 'apagou o dataset',
    'annotation.put': 'gravou anotações em', 'annotation.review': 'reviu anotações de',
    'io.import': 'criou uma importação', 'io.apply': 'aplicou uma importação', 'io.export': 'criou uma exportação de',
    'ontology.create': 'criou a ontologia', 'ontology.update': 'alterou a ontologia', 'mapping.create': 'criou a correspondência', 'mapping.decide': 'decidiu correspondências em',
    'coverage.set': 'marcou a cobertura das anotações em', 'aggregate.create': 'criou o dataset agregado', 'aggregate.add': 'acrescentou uma origem a', 'aggregate.remove': 'retirou uma origem de'};
  const can = c => !!cur && cur.project.caps.includes(c);
  const roleBadge = (r, label) => `<span class="badge bg-${ROLE_BADGE[r] || 'secondary'}">${esc(label || meta?.role_labels?.[r] || r)}</span>`;
  const pubBadge = p => p.public ? ' <span class="badge bg-info text-dark" title="Todos os membros do PK são investigadores neste projecto"><i class="bi bi-globe"></i> público</span>' : '';
  const fmtB = b => b == null ? '' : b < 1048576 ? (b / 1024).toFixed(1) + ' KB' : b < 1073741824 ? (b / 1048576).toFixed(1) + ' MB' : A.gb(b);

  async function ensureMeta() { if (!meta) meta = await A.api('projects'); return meta; }

  function render(container, data, params) {
    el = container.appendChild(document.createElement('div'));
    el.addEventListener('click', onClick);
    el.addEventListener('change', onChange);
    el.addEventListener('input', ev => { if (ev.target.id === 'pjQ') { filt.q = ev.target.value; drawRows(); } });
    el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    if (params.id) openProject(+params.id, params.tab); else loadList();
  }

  // ── lista ──
  // ── manual: das imagens no computador até à anotação ──
  function manual() {
    const step = (n, t, html) => `<div class="d-flex gap-3 mb-3"><div class="flex-shrink-0 rounded-circle bg-primary text-white d-flex align-items-center justify-content-center fw-semibold" style="width:28px;height:28px">${n}</div>
      <div class="flex-grow-1"><div class="fw-semibold mb-1">${t}</div><div class="small">${html}</div></div></div>`;
    const mb = A.modal('Manual — das imagens do computador até à anotação', `
      <div class="small text-muted mb-3">Os originais nunca são alterados: ficam no MinIO (<code>ai-raw</code>) identificados pelo SHA-256, e o mesmo ficheiro enviado duas vezes só se guarda uma vez.
        O processamento (importar, miniaturas) corre nos servidores emparelhados; o browser só envia e mostra.</div>
      <div class="alert alert-light border small py-2 mb-3"><b>Antes (uma vez, administrador):</b> um servidor emparelhado e online (<a href="#/servers">Servers</a>), o MinIO ligado (<a href="#/storage">Storage</a>)
        e o pacote <b>pkio</b> instalado nesse servidor (<a href="#/updates">Agent Updates → Pacotes</a>; o <b>pkmedia</b> também, para as miniaturas).
        Para usar uma ligação S3 externa, uma ligação no menu <b>S3</b> do PK com o bucket onde estão as imagens.</div>
      ${step(1, 'Criar o projecto', `<b>Novo projecto</b> (nesta página) e, no separador <b>Colaboradores</b>, quem vai anotar com o papel <b>annotator</b> (ou superior). Se ligares <b>Público</b>, todos os membros do PK entram como investigadores e não precisas de os acrescentar. As permissões são verificadas no servidor.`)}
      ${step(2, 'Criar o dataset e as classes', `<a href="#/datasets">Datasets</a> → <b>Novo dataset</b>: escolhe o projecto, dá-lhe um nome e escreve as classes em
        <b>Ontologia — uma classe por linha</b> (ex.: <code>folha sã</code>, <code>míldio</code>). Atributos por classe (oclusão, etc.) editam-se em <a href="#/ontologies">Ontologies</a>.`)}
      ${step(3, 'Levar as imagens do computador para fora dele — escolhe um caminho', `
        <div class="mb-2"><b>a) Num ZIP, pelo browser</b> (o mais simples, sem instalar nada): comprime a pasta (botão direito → <i>Comprimir para ZIP</i>) e envia-o no passo 4
          (<b>Origem</b> <i>ZIP/TAR</i> → <b>Do teu computador</b>). O PK envia-o em partes para o MinIO, com verificação de cada parte, até 50 GB; nada é substituído nem apagado. Se a ligação falhar, carrega outra vez sem fechar a página: continua do ponto onde parou.</div>
        <div class="mb-2"><b>b) Num bucket S3</b>: no menu principal do PK abre <b>S3</b>, escolhe a ligação e o bucket, cria uma pasta (ex.: <code>vindima-2025/</code>) e carrega em <b>Ficheiros</b>
          (há um limite de tamanho por ficheiro). Se as imagens já estão num S3 (NAS, outro MinIO), basta a ligação. Pelo PK não se apagam nem substituem ficheiros.</div>
        <div class="mb-2"><b>c) Copiar a pasta para o servidor</b> (dezenas de GB ou mais): para dentro de <code>data/datasets</code> do agente, por exemplo
          ${A.cmdBlock('', 'scp -r C:\\Fotos\\vindima-2025 utilizador@servidor:~/.local/share/pk-aiimage/data/datasets/')}
          (ou <code>rsync -av</code>, ou uma pasta de rede ligada lá pelo administrador do servidor).</div>
        <div>Um <code>.zip</code>/<code>.tar</code> copiado para <code>data/datasets</code> ou já no MinIO também serve.</div>`)}
      ${step(4, 'Importar para o dataset', `No dataset, <b>Importar</b> → <b>Origem</b>: <i>ZIP/TAR</i> (do teu computador, do servidor ou do MinIO), <i>ligação S3</i> ou <i>pasta do servidor</i>
        (ex.: <code>vindima-2025</code>) · <b>Formato</b>: <i>reconhecer</i> (ou <i>só imagens</i>, COCO/YOLO/VOC/LabelMe) · <b>Criar tarefa de importação</b>.
        <div class="mt-1">Na <i>ligação S3</i> o bucket e as pastas aparecem como sugestões; com um prefixo terminado em <code>/</code> (ex.: <code>voos/</code>) vês as subpastas e o que cada uma tem.
          Com várias pastas do mesmo tipo (ex.: <code>lote1/images</code> + <code>lote1/annotations</code> + <code>_Manifest.csv</code>, <code>lote2/…</code>) marca-as: cria-se
          <b>uma importação por pasta</b>, cada uma com o seu relatório (os nomes iguais em lotes diferentes não se misturam).</div>
        A tarefa corre no servidor; quando terminar abre o <b>Relatório</b> (duplicados, ficheiros inválidos) e carrega em <b>Aplicar</b>.
        As imagens ficam numa colecção de originais e entram na <b>versão de trabalho</b> do dataset. Se a origem tiver pastas <code>train</code>/<code>valid</code>/<code>test</code>, o split vem delas (podes escolher outro). Nada muda antes de Aplicar.`)}
      ${step(5, 'Preparar as imagens (recomendado)', `<a href="#/explorer">Data Explorer</a> com o dataset no contexto (barra do topo) → <b>Preparar imagens</b>: o servidor gera miniaturas e pré-visualizações,
        e lê as dimensões. Sem isto também se anota, mas cada imagem abre mais devagar (o browser carrega o original).`)}
      ${step(6, 'Anotar', `<b>Ou</b> no Data Explorer filtra/selecciona as imagens e carrega em <b>Annotation Studio</b> (cria uma fila só com essas), <b>ou</b> abre directamente
        <a href="#/annotation">Annotation Studio</a> e carrega em <b>Anotar</b> (todas as imagens da versão de trabalho do contexto).
        <div class="mt-1">No estúdio: <kbd>B</kbd> caixa (arrastar), <kbd>O</kbd> caixa orientada, <kbd>P</kbd> polígono (cliques; <kbd>Enter</kbd> fecha; <kbd>Shift</kbd>+<kbd>P</kbd> buraco),
          <kbd>K</kbd> pontos-chave, <kbd>R</kbd> pincel e <kbd>X</kbd> borracha (máscaras; <kbd>M</kbd> alterna instância/semântica; <kbd>[</kbd> <kbd>]</kbd> tamanho),
          <kbd>U</kbd> unir e <kbd>Shift</kbd>+<kbd>U</kbd> separar máscaras, <kbd>V</kbd> seleccionar/mover/redimensionar/editar vértices, camadas no painel da direita,
          <kbd>1</kbd>–<kbd>9</kbd> classe, roda = zoom (imagens grandes carregam por tiles), <kbd>H</kbd>/espaço = mão,
          <kbd>A</kbd>/<kbd>D</kbd> imagem anterior/seguinte, <kbd>Ctrl</kbd>+<kbd>Z</kbd>/<kbd>Y</kbd> desfazer/refazer, <kbd>Del</kbd> retirar,
          <kbd>C</kbd> «completa» (todos os objectos marcados), <kbd>E</kbd> «sem objectos» (imagem vazia verificada), <kbd>?</kbd> todos os atalhos.
          Grava sozinho; se a rede falhar fica uma cópia no browser para recuperar. Se outra pessoa gravou a mesma imagem entretanto, aparece um aviso em vez de se sobrepor.</div>`)}
      ${step(7, 'Rever e publicar', `Quem tem o papel de revisão valida ou rejeita as anotações; quando a versão estiver pronta, no dataset → <b>Publicar</b> (fica imutável e pode ser exportada ou usada em treino).
        Para continuar a anotar depois, cria uma nova versão de trabalho a partir da publicada.`)}
      ${step(8, 'Mais variedade no treino (opcional)', `<a href="#/synthetic">Imagens sintéticas</a>: escreve o que mudar (chuva, outra luz, nevoeiro) e <b>Experimentar em 4 imagens</b>. Se o resultado servir, gera o lote, escolhe as boas e
        <b>Acrescentar ao treino</b>. Só podem ser usadas em treino e entram por anotar. Um administrador activa antes o modelo em <a href="#/models">Models</a> → <b>Enviar pesos e activar</b> → <b>Edição de imagens</b> (corre nos vossos servidores, sem custos por imagem).`)}`, 'lg');
    mb.onclick = ev => { if (ev.target.closest('a[href^="#/"]')) A.closeModal(); };
  }

  async function loadList() {
    try { meta = await A.api('projects'); } catch (e) { el.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    cur = null;
    el.innerHTML = `
      <h4 class="d-flex align-items-center gap-2"><i class="bi bi-folder2-open"></i> Projects
        <span class="ms-auto d-flex gap-2"><button class="btn btn-sm btn-outline-info" data-act="manual" title="Como levar imagens do teu computador até à anotação"><i class="bi bi-book"></i> Manual</button>
          ${meta.is_admin ? '<button class="btn btn-sm btn-outline-secondary" data-act="gaudit"><i class="bi bi-journal-text"></i> Auditoria global</button>' : ''}
          <button class="btn btn-sm btn-primary" data-act="new"><i class="bi bi-plus-lg"></i> Novo projecto</button></span></h4>
      <div class="ai-meta mb-3">Cada projecto agrupa datasets, modelos, pipelines e experiências e define quem colabora e com que papel.
        Datasets e modelos podem ser partilhados com outros projectos sem copiar ficheiros: é o mesmo registo, a apontar para os mesmos objectos no MinIO.
        Só vês os projectos públicos e aqueles de que és proprietário ou colaborador${meta.is_admin ? ' (como administrador vês todos)' : ''}.</div>
      <div class="d-flex flex-wrap gap-3 mb-2 align-items-center">
        <input id="pjQ" class="form-control form-control-sm" style="max-width:320px" placeholder="procurar nome, etiqueta ou proprietário" value="${esc(filt.q)}">
        <div class="form-check form-switch small mb-0"><input class="form-check-input" type="checkbox" id="pjArch"${filt.archived ? ' checked' : ''}><label class="form-check-label" for="pjArch">mostrar arquivados</label></div>
      </div>
      <div id="pjRows"></div>`;
    drawRows();
  }
  function drawRows() {
    const box = el?.querySelector('#pjRows');
    if (!box || !meta) return;
    const q = filt.q.trim().toLowerCase();
    const rows = meta.projects.filter(p => (filt.archived || p.status === 'active')
      && (!q || p.name.toLowerCase().includes(q) || p.owner.toLowerCase().includes(q) || p.tags.some(t => t.toLowerCase().includes(q))));
    const hidden = meta.projects.filter(p => p.status === 'archived').length;
    if (!meta.projects.length) { box.innerHTML = '<div class="ai-stat text-center py-4"><div class="mb-2">Ainda não tens projectos.</div><button class="btn btn-primary btn-sm" data-act="new"><i class="bi bi-plus-lg"></i> Criar o primeiro</button></div>'; return; }
    const kinds = Object.keys(meta.kinds);
    box.innerHTML = rows.length ? `<div class="table-responsive"><table class="table table-sm table-hover align-middle small">
      <thead><tr><th>Projecto</th><th>Etiquetas</th><th>Proprietário</th><th>O meu papel</th>
        ${kinds.map(k => `<th class="text-end" title="${esc(meta.kinds[k].label)}"><i class="bi bi-${KIND_ICON[k]}"></i></th>`).join('')}
        <th class="text-end" title="Colaboradores (com o proprietário)"><i class="bi bi-people"></i></th><th>Actualizado</th></tr></thead>
      <tbody>${rows.map(p => `<tr role="button" data-open="${p.id}" class="${p.status === 'archived' ? 'opacity-75' : ''}">
        <td><b>${esc(p.name)}</b>${pubBadge(p)}${p.status === 'archived' ? ' <span class="badge bg-light text-dark border">arquivado</span>' : ''}
          ${p.description ? `<div class="ai-meta text-truncate" style="max-width:340px">${esc(p.description.split('\n')[0])}</div>` : ''}</td>
        <td style="max-width:220px">${p.tags.map(t => `<span class="badge bg-light text-dark border me-1">${esc(t)}</span>`).join('')}</td>
        <td>${esc(p.owner)}</td><td>${roleBadge(p.role, p.role_label)}</td>
        ${kinds.map(k => `<td class="text-end">${p.counts[k] || '<span class="ai-meta">0</span>'}</td>`).join('')}
        <td class="text-end">${p.public ? 'todos' : p.counts.members}</td><td class="ai-meta">${esc(A.ago(p.updated_at))}</td></tr>`).join('')}</tbody></table></div>`
      : `<div class="ai-meta">Nenhum projecto corresponde${!filt.archived && hidden ? ` (há ${hidden} arquivado(s) escondido(s))` : ''}.</div>`;
  }

  // ── projecto ──
  async function openProject(id, t) {
    tab = t || 'refs';
    audit = null;
    try { await ensureMeta(); cur = await A.api('project_get', null, {id}); }
    catch (e) { el.innerHTML = `<a href="#/projects"><i class="bi bi-arrow-left"></i> Projects</a><div class="alert alert-danger mt-2">${esc(e.message)}</div>`; return; }
    if (tab === 'audit' && !can('view_audit')) tab = 'refs';
    drawProject();
  }
  async function reload() {
    try { cur = await A.api('project_get', null, {id: cur.project.id}); meta = null; await ensureMeta(); } catch (e) { return flash(e.message); }
    if (tab === 'audit') audit = null;
    drawProject();
  }
  function drawProject() {
    const p = cur.project, arch = p.status === 'archived';
    const n = {refs: cur.assets.length, members: cur.members.length + 1};
    const tabs = [['refs', 'Referências', 'link-45deg'], ['members', 'Colaboradores', 'people'], ['perms', 'Permissões', 'shield-lock']].concat(can('view_audit') ? [['audit', 'Histórico', 'journal-text']] : []);
    el.innerHTML = `
      <a href="#/projects" class="small"><i class="bi bi-arrow-left"></i> Projects</a>
      <div class="d-flex flex-wrap align-items-center gap-2 mt-1">
        <h4 class="mb-0"><i class="bi bi-folder2-open"></i> ${esc(p.name)}</h4>
        ${arch ? '<span class="badge bg-light text-dark border">arquivado</span>' : ''}${pubBadge(p)} ${roleBadge(p.role, p.role_label)}
        <span class="ms-auto d-flex flex-wrap gap-2">
          ${can('edit_meta') ? '<button class="btn btn-sm btn-outline-primary" data-act="edit"><i class="bi bi-pencil"></i> Editar</button>' : ''}
          ${can('archive') ? `<button class="btn btn-sm btn-outline-secondary" data-act="archive">${arch ? '<i class="bi bi-arrow-counterclockwise"></i> Reactivar' : '<i class="bi bi-archive"></i> Arquivar'}</button>` : ''}
          ${can('transfer') ? '<button class="btn btn-sm btn-outline-secondary" data-act="transfer"><i class="bi bi-person-check"></i> Transferir</button>' : ''}
          ${can('delete') && arch ? '<button class="btn btn-sm btn-outline-danger" data-act="delete"><i class="bi bi-trash"></i> Apagar</button>' : ''}</span></div>
      <div class="ai-meta mb-1">proprietário <b>${esc(p.owner)}</b> · criado ${esc(p.created_at)} · actualizado ${esc(A.ago(p.updated_at))}</div>
      ${p.tags.length ? `<div class="mb-1">${p.tags.map(t => `<span class="badge bg-light text-dark border me-1">${esc(t)}</span>`).join('')}</div>` : ''}
      ${p.description ? `<div class="small mb-2" style="white-space:pre-wrap">${esc(p.description)}</div>` : ''}
      ${arch ? '<div class="alert alert-secondary small py-2">Projecto arquivado: só leitura. Reactiva-o para voltar a alterar.</div>' : ''}
      <div id="pjMsg"></div>
      <ul class="nav nav-tabs small mt-2">${tabs.map(([id, label, ic]) => `<li class="nav-item"><a class="nav-link${tab === id ? ' active' : ''}" href="#" data-tab="${id}">
        <i class="bi bi-${ic}"></i> ${label}${n[id] != null ? ` <span class="badge bg-light text-dark border">${n[id]}</span>` : ''}</a></li>`).join('')}</ul>
      <div id="pjBody" class="pt-3"></div>`;
    drawTab();
  }
  function drawTab() {
    const b = el.querySelector('#pjBody');
    if (!b) return;
    if (tab === 'refs') b.innerHTML = refsHtml();
    else if (tab === 'members') b.innerHTML = membersHtml();
    else if (tab === 'perms') b.innerHTML = permsHtml();
    else { b.innerHTML = auditHtml(); if (!audit) loadAudit(); }
  }
  function flash(m, kind) {
    const box = el?.querySelector('#pjMsg');
    if (box) box.innerHTML = m ? `<div class="alert alert-${kind || 'danger'} small py-2">${esc(m)}</div>` : '';
    else if (m) alert(m);
  }

  // ── referências ──
  function refsHtml() {
    return Object.entries(meta.kinds).map(([k, kd]) => {
      const rows = cur.assets.filter(a => a.kind === k);
      return `<div class="ai-stat mb-3"><div class="d-flex align-items-center mb-2"><span class="fw-semibold"><i class="bi bi-${KIND_ICON[k]}"></i> ${esc(kd.label)}</span>
          <span class="ai-meta ms-2">ficheiros em <code>${esc(kd.bucket)}</code>${kd.shareable ? ' · partilháveis entre projectos' : ''}</span>
          ${can('edit_refs') ? `<button class="btn btn-sm btn-outline-primary ms-auto" data-act="asset-new" data-kind="${k}"><i class="bi bi-plus-lg"></i> Registar ${KIND_ONE[k]}</button>` : ''}</div>
        ${rows.length ? `<div class="table-responsive"><table class="table table-sm align-middle small mb-0"><thead><tr><th>Nome</th><th>Versão</th><th>Localização no MinIO</th><th>Origem</th><th></th></tr></thead>
          <tbody>${rows.map(assetRow).join('')}</tbody></table></div>` : '<div class="ai-meta">Nenhum.</div>'}</div>`;
    }).join('');
  }
  function assetRow(a) {
    const home = a.mode === 'home', kd = meta.kinds[a.kind];
    const origin = home
      ? (a.shared_count ? `este projecto · <span title="${esc((a.shared_with || []).map(x => x.name).join(', '))}"><i class="bi bi-share"></i> partilhado com ${a.shared_with ? a.shared_with.map(x => esc(x.name)).join(', ') : a.shared_count + ' projecto(s)'}</span>` : 'este projecto')
      : `<span class="badge bg-info text-dark"><i class="bi bi-share"></i> partilhado de ${esc(a.home)}</span>`;
    const acts = [];
    if (home && can('edit_refs')) acts.push(`<button class="btn btn-sm btn-link p-0" data-act="asset-edit" data-id="${a.id}" title="Alterar"><i class="bi bi-pencil"></i></button>`);
    if (home && kd.shareable && can('share')) acts.push(`<button class="btn btn-sm btn-link p-0" data-act="asset-share" data-id="${a.id}" title="Partilhar com outro projecto (sem copiar ficheiros)"><i class="bi bi-share"></i></button>`);
    if (can('edit_refs')) acts.push(`<button class="btn btn-sm btn-link p-0 text-danger" data-act="asset-unlink" data-id="${a.id}" title="${home ? 'Apagar o registo (os ficheiros ficam no MinIO)' : 'Retirar a partilha deste projecto'}"><i class="bi bi-${home ? 'trash' : 'x-lg'}"></i></button>`);
    return `<tr><td><b>${esc(a.name)}</b>${a.description ? `<div class="ai-meta">${esc(a.description.split('\n')[0])}</div>` : ''}</td>
      <td>${a.version ? esc(a.version) : '<span class="ai-meta">—</span>'}</td>
      <td class="text-break">${a.key ? `<code>${esc(a.bucket)}/${esc(a.key)}</code>${a.key.endsWith('/') ? ' <span class="ai-meta">(prefixo)</span>' : ''}
          ${a.sha256 ? `<div class="ai-meta" title="${esc(a.sha256)}">SHA-256 ${esc(a.sha256.slice(0, 12))}… · ${esc(fmtB(a.size))}</div>` : ''}` : '<span class="ai-meta">sem ficheiros</span>'}</td>
      <td>${origin}<div class="ai-meta">${esc(home ? 'registado por ' + a.created_by : 'acrescentado por ' + a.linked_by)} · ${esc(A.ago(home ? a.created_at : a.linked_at))}</div></td>
      <td class="text-end text-nowrap">${acts.join(' ')}</td></tr>`;
  }
  function assetForm(kind, a) {
    const kd = meta.kinds[kind];
    const body = A.modal(a ? `Alterar ${KIND_ONE[kind]}` : `Registar ${KIND_ONE[kind]}`, `
      <form id="pjAsset" class="row g-2" onsubmit="return false">
        <div class="col-md-8"><label class="form-label small mb-0">Nome</label><input class="form-control form-control-sm" name="name" maxlength="120" value="${esc(a?.name || '')}" required></div>
        <div class="col-md-4"><label class="form-label small mb-0">Versão</label><input class="form-control form-control-sm" name="version" maxlength="40" value="${esc(a?.version || '')}" placeholder="ex.: 1.0, v3"></div>
        <div class="col-12"><label class="form-label small mb-0">Localização no MinIO${kd.location_required ? '' : ' (opcional)'}</label>
          <div class="input-group input-group-sm"><span class="input-group-text">${esc(kd.bucket)}/</span>
            <input class="form-control" name="key" value="${esc(a?.key || '')}" placeholder="${kind === 'dataset' ? 'vinhas/1/manifest.jsonl ou vinhas/1/' : kind === 'model' ? 'yolo/vinhas/3/best.pt' : 'resultados/lr-sweep/'}"></div>
          <div class="ai-meta">chave de um objecto ou prefixo terminado em <code>/</code>. Só se guarda a referência: nada é copiado nem apagado.
            ${a && a.shared_count ? `<b>Está partilhado com ${a.shared_count} projecto(s): verão a alteração.</b>` : ''}</div></div>
        <div class="col-12"><label class="form-label small mb-0">Descrição</label><textarea class="form-control form-control-sm" name="description" rows="3" maxlength="2000">${esc(a?.description || '')}</textarea></div>
        <div class="col-12 d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" data-a="save">Guardar</button><span class="small text-danger" id="pjFormMsg"></span></div>
      </form>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="save"]')) return;
      const f = body.querySelector('#pjAsset');
      try {
        await A.api('asset_save', {project_id: cur.project.id, id: a?.id || 0, kind, name: f.name.value, version: f.version.value, key: f.key.value, bucket: kd.bucket, description: f.description.value});
        A.closeModal(); reload();
      } catch (e) { body.querySelector('#pjFormMsg').textContent = e.message; }
    };
  }
  function shareForm(a) {
    const targets = cur.share_targets.filter(t => !(a.shared_with || []).some(x => x.id === t.id));
    const body = A.modal(`Partilhar ${KIND_ONE[a.kind]} ${a.name}`, targets.length ? `
      <div class="small mb-2">O projecto escolhido passa a ver este ${KIND_ONE[a.kind]} (o mesmo registo e os mesmos ficheiros no MinIO, sem cópias).
        Só se altera aqui, no projecto de origem; quem gere o projecto de destino pode retirar a partilha.</div>
      <select class="form-select form-select-sm mb-2" id="pjTarget">${targets.map(t => `<option value="${t.id}">${esc(t.name)}${t.public ? ' (público: todos os membros do PK)' : ''}</option>`).join('')}</select>
      <button class="btn btn-primary btn-sm" data-a="share">Partilhar</button> <span class="small text-danger" id="pjFormMsg"></span>`
      : '<div class="ai-meta">Não há projectos onde possas acrescentar referências (precisas de ser proprietário, gestor ou investigador do projecto de destino).</div>', 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="share"]')) return;
      try { await A.api('asset_share', {asset_id: a.id, project_id: +body.querySelector('#pjTarget').value}); A.closeModal(); reload(); }
      catch (e) { body.querySelector('#pjFormMsg').textContent = e.message; }
    };
  }

  // ── colaboradores ──
  function membersHtml() {
    const p = cur.project, mm = can('manage_members'), boss = ['admin', 'owner'].includes(p.role);
    const mine = m => m.user_id === cur.me && !boss;   // o servidor recusa alterar o próprio papel
    const taken = new Set([p.owner_id, ...cur.members.map(m => m.user_id)]);
    const free = cur.users.filter(u => !taken.has(u.id));
    const roleSel = (m) => `<select class="form-select form-select-sm d-inline-block w-auto" data-member="${m.user_id}">${Object.entries(meta.roles).map(([r, l]) =>
      `<option value="${r}"${r === m.role ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select>`;
    return `${p.public ? '<div class="alert alert-info small py-2"><i class="bi bi-globe"></i> Projecto público: todos os membros do PK são aqui pelo menos <b>investigadores</b>. Na lista ficam o proprietário e quem foi acrescentado; só o papel de gestor dá mais do que isso.</div>' : ''}<div class="table-responsive"><table class="table table-sm align-middle small"><thead><tr><th>Utilizador</th><th>Papel</th><th>Desde</th><th></th></tr></thead><tbody>
      <tr><td><b>${esc(p.owner)}</b></td><td>${roleBadge('owner')}</td><td class="ai-meta">${esc(p.created_at)}</td><td></td></tr>
      ${cur.members.map(m => `<tr><td>${esc(m.user)}${m.user_id === cur.me ? ' <span class="ai-meta">(tu)</span>' : ''}</td><td>${mm && !mine(m) ? roleSel(m) : roleBadge(m.role, m.role_label)}</td>
        <td class="ai-meta">${esc(m.added_at)}${m.added_by ? ' · por ' + esc(m.added_by) : ''}</td>
        <td class="text-end">${mm && !mine(m) ? `<button class="btn btn-sm btn-link p-0 text-danger" data-act="member-rm" data-id="${m.user_id}" title="Retirar do projecto"><i class="bi bi-person-dash"></i></button>` : ''}</td></tr>`).join('')}
      </tbody></table></div>
      ${mm ? (free.length ? `<div class="d-flex flex-wrap gap-2 align-items-center"><select class="form-select form-select-sm w-auto" id="pjNewUser">${free.map(u => `<option value="${u.id}">${esc(u.name)}</option>`).join('')}</select>
          <select class="form-select form-select-sm w-auto" id="pjNewRole">${Object.entries(meta.roles).map(([r, l]) => `<option value="${r}"${r === 'researcher' ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select>
          <button class="btn btn-sm btn-primary" data-act="member-add"><i class="bi bi-person-plus"></i> Acrescentar</button></div>`
        : '<div class="ai-meta">Todos os utilizadores do PK já estão no projecto.</div>') : ''}
      <div class="ai-meta mt-3">Utilizadores e sessões são os do PK. Os administradores do PK têm acesso a todos os projectos. Ver o separador <b>Permissões</b> para o que cada papel pode fazer.</div>`;
  }

  // ── permissões ──
  function permsHtml() {
    const edit = can('manage_perms'), tun = cur.tunable;
    const cols = ['owner', 'manager', 'researcher', 'annotator', 'viewer'];
    const cell = (r, c) => {
      if (r === 'owner') return '<i class="bi bi-check-lg text-success"></i>';
      const on = cur.perms[r].includes(c);
      if (tun.roles.includes(r) && tun.caps.includes(c))
        return `<input class="form-check-input" type="checkbox" data-perm="${r}.${c}"${on ? ' checked' : ''}${edit ? '' : ' disabled'}>`;
      return on ? '<i class="bi bi-check-lg text-success"></i>' : '<i class="bi bi-dash ai-meta"></i>';
    };
    return `<div class="table-responsive"><table class="table table-sm align-middle small"><thead><tr><th>Capacidade</th>${cols.map(r => `<th class="text-center">${roleBadge(r)}</th>`).join('')}</tr></thead>
      <tbody>${Object.entries(meta.caps).map(([c, d]) => `<tr><td>${esc(d)}</td>${cols.map(r => `<td class="text-center">${cell(r, c)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>
      ${edit ? '<button class="btn btn-sm btn-primary" data-act="perms-save">Guardar permissões</button> <span class="small" id="pjPermMsg"></span>' : ''}
      <div class="ai-meta mt-2">As caixas são as capacidades que ${edit ? 'podes' : 'os gestores podem'} ajustar neste projecto (investigador, anotador e consulta).
        Gerir colaboradores e permissões fica sempre com gestores e proprietário; apagar e transferir só com o proprietário. Os administradores do PK têm todos os direitos.
        As permissões são verificadas no servidor em cada pedido. O acesso aos ficheiros no MinIO continua a seguir as permissões por bucket da página Storage.</div>`;
  }

  // ── histórico ──
  async function loadAudit(more) {
    try {
      const r = await A.api('project_audit', null, Object.assign({id: cur.project.id}, more && audit?.entries.length ? {before: audit.entries[audit.entries.length - 1].id} : {}));
      audit = more && audit ? {entries: audit.entries.concat(r.entries), more: r.more} : r;
    } catch (e) { audit = {entries: [], more: false, error: e.message}; }
    if (tab === 'audit') drawTab();
  }
  function detailTxt(e) {
    const d = e.detail || {};
    if (e.action === 'denied') return `${e.target || ''}${d.cap ? ' — sem "' + (meta.caps[d.cap] || d.cap) + '"' : ''}${d.role ? ' (' + (meta.role_labels[d.role] || d.role) + ')' : ''}${d.why ? ' — ' + d.why : ''}`;
    if (e.action.startsWith('member.')) return `${d.user || ''} ${d.role ? '· ' + (meta.role_labels[d.role] || d.role) : ''}${d.from ? (meta.role_labels[d.from] || d.from) + ' → ' + (meta.role_labels[d.to] || d.to) : ''}`;
    if (e.action === 'project.owner') return `${d.from} → ${d.to}`;
    if (e.action === 'perms.update') return (d.changes || []).join(', ');
    if (e.action === 'project.update') return Object.keys(d).map(k => k === 'public' ? (d.public[1] ? 'tornado público' : 'tornado privado') : k).join(', ');
    if (e.action.startsWith('asset.')) return `${KIND_ONE[d.kind] || ''} ${d.name || ''}${d.version ? ' ' + d.version : ''}${d.to_project ? ' → ' + d.to_project : ''}${d.from_project ? ' ← ' + d.from_project : ''}${typeof d.location === 'string' ? ' · ' + d.location : ''}`;
    if (e.action === 'dataset.publish') return `${d.name} v${d.version} · ${d.items} imagens${d.leakage_accepted ? ' · fugas aceites' : ''}`;
    if (e.action === 'annotation.put') return `${d.name} · ${d.saved} anotação(ões) em ${d.images} imagem(ns)${d.categories ? ' · ' + Object.entries(d.categories).map(([k, v]) => v + ' ' + ({human: 'humana(s)', proposal: 'proposta(s)', corrected: 'corrigida(s)', rejected: 'rejeitada(s)', validated: 'validada(s)'}[k] || k)).join(', ') : ''}`;
    if (e.action === 'annotation.review') return `${d.name}${d.validate ? ' · ' + d.validate + ' validada(s)' : ''}${d.reject ? ' · ' + d.reject + ' rejeitada(s)' : ''}${d.reopen ? ' · ' + d.reopen + ' reaberta(s)' : ''}`;
    if (e.action === 'io.import') return `${d.name || ''} · ${d.source || ''} · ${d.format || ''} · tarefa ${d.job || ''}`;
    if (e.action === 'io.apply') return `${d.name} · ${d.images} imagens (${d.added} novas) · ${d.annotations?.created || 0} anotações criadas, ${d.annotations?.revised || 0} revistas${d.annotations?.failed ? ', ' + d.annotations.failed + ' recusadas' : ''}`;
    if (e.action === 'mapping.decide') return `${d.name} · ${['accept', 'set', 'reject', 'reset'].filter(k => d[k]).map(k => `${d[k]} ${({accept: 'aceites', set: 'escolhidas', reject: 'rejeitadas', reset: 'repostas'})[k]}`).join(', ')}`;
    if (e.action === 'coverage.set') return `${d.name} · ${d.status} · ${d.images} imagem(ns)${d.refused ? ` · ${d.refused} recusada(s)` : ''}`;
    if (e.action === 'aggregate.add') return `${d.name} · ${d.from} · ${d.items} nova(s), ${d.linked} já lá`;
    if (e.action === 'aggregate.remove') return `${d.name} · ${d.source} · ${d.items} imagem(ns) retirada(s)`;
    if (e.action === 'mapping.create') return `${d.name} · ${d.proposals} proposta(s) para ${d.classes} classe(s)`;
    if (e.action === 'io.export') return `${d.name} v${d.version} · ${d.format} · ${d.annotations} anotações · tarefa ${d.job}`;
    if (e.action === 'collection.import') return `${d.name} · +${d.added}${d.rejected ? ', ' + d.rejected + ' recusadas' : ''}`;
    if (d.items != null) return `${d.name || ''} · ${d.items} imagem(ns)${d.from ? ' de ' + d.from : d.collection ? ' de ' + d.collection : ''}${d.to ? ' → ' + d.to : ''}`;
    return d.name || '';
  }
  function auditRows(list, withProject) {
    return list.map(e => `<tr class="${e.ok ? '' : 'table-danger'}"><td class="text-nowrap ai-meta">${esc(e.at)}</td><td>${esc(e.user)}</td>
      ${withProject ? `<td>${esc(e.project || (e.project_id ? '#' + e.project_id : '—'))}</td>` : ''}
      <td>${e.ok ? '' : '<i class="bi bi-shield-exclamation text-danger"></i> '}${esc(ACT[e.action] || e.action)}</td><td>${esc(detailTxt(e))}</td>${withProject ? `<td class="ai-meta">${esc(e.ip || '')}</td>` : ''}</tr>`).join('');
  }
  function auditHtml() {
    if (!audit) return '<div class="ai-meta">A carregar…</div>';
    if (audit.error) return `<div class="alert alert-danger small">${esc(audit.error)}</div>`;
    return audit.entries.length ? `<div class="table-responsive"><table class="table table-sm small align-middle"><thead><tr><th>Quando</th><th>Quem</th><th>Operação</th><th>Detalhe</th></tr></thead>
      <tbody>${auditRows(audit.entries, false)}</tbody></table></div>${audit.more ? '<button class="btn btn-sm btn-outline-secondary" data-act="audit-more">Mais antigos</button>' : ''}`
      : '<div class="ai-meta">Sem registos.</div>';
  }
  async function globalAudit(denied) {
    let r;
    try { r = await A.api('audit', null, denied ? {denied: 1} : {}); } catch (e) { return alert(e.message); }
    const body = A.modal('Auditoria global', `<div class="form-check form-switch small mb-2"><input class="form-check-input" type="checkbox" id="pjDenied"${denied ? ' checked' : ''}>
        <label class="form-check-label" for="pjDenied">só pedidos recusados</label></div>
      ${r.entries.length ? `<div class="table-responsive"><table class="table table-sm small align-middle"><thead><tr><th>Quando</th><th>Quem</th><th>Projecto</th><th>Operação</th><th>Detalhe</th><th>IP</th></tr></thead>
        <tbody>${auditRows(r.entries, true)}</tbody></table></div>${r.more ? '<div class="ai-meta">(mostra os 200 mais recentes)</div>' : ''}` : '<div class="ai-meta">Sem registos.</div>'}`);
    body.querySelector('#pjDenied').onchange = ev => globalAudit(ev.target.checked);
  }

  // ── projecto: criar, editar, arquivar, transferir, apagar ──
  function projectForm(p) {
    const body = A.modal(p ? 'Editar projecto' : 'Novo projecto', `
      <form id="pjForm" class="row g-2" onsubmit="return false">
        <div class="col-12"><label class="form-label small mb-0">Nome</label><input class="form-control form-control-sm" name="name" maxlength="100" value="${esc(p?.name || '')}" required></div>
        <div class="col-12"><label class="form-label small mb-0">Descrição</label><textarea class="form-control form-control-sm" name="description" rows="4" maxlength="4000">${esc(p?.description || '')}</textarea></div>
        <div class="col-12"><label class="form-label small mb-0">Etiquetas</label><input class="form-control form-control-sm" name="tags" value="${esc((p?.tags || []).join(', '))}" placeholder="separadas por vírgulas, ex.: visão, agricultura">
          <div class="ai-meta">até 20; letras, números, espaço e _ . + # -</div></div>
        <div class="col-12"><div class="form-check form-switch small mb-0"><input class="form-check-input" type="checkbox" name="public" id="pjPublic"${p?.public ? ' checked' : ''}>
          <label class="form-check-label" for="pjPublic"><b>Público</b>: todos os membros do PK entram como investigadores</label></div>
          <div class="ai-meta">Vêem tudo o que está no projecto, anotam, revêem, acrescentam e alteram datasets e lançam tarefas. Não gerem colaboradores nem apagam o projecto. O proprietário ou um gestor pode mudar isto depois.</div></div>
        ${p ? '' : '<div class="col-12 ai-meta">Ficas como proprietário: depois acrescentas colaboradores e escolhes o papel de cada um.</div>'}
        <div class="col-12 d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" data-a="save">${p ? 'Guardar' : 'Criar'}</button><span class="small text-danger" id="pjFormMsg"></span></div>
      </form>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="save"]')) return;
      const f = body.querySelector('#pjForm');
      try {
        const r = await A.api('project_save', {id: p?.id || 0, name: f.name.value, description: f.description.value, tags: f.tags.value, public: f.public.checked});
        A.closeModal(); meta = null;
        if (p) reload(); else A.go('projects', {id: r.id});
      } catch (e) { body.querySelector('#pjFormMsg').textContent = e.message; }
    };
  }
  function transferForm() {
    const p = cur.project, users = cur.users.filter(u => u.id !== p.owner_id);
    const body = A.modal('Transferir projecto', `<div class="small mb-2">O novo proprietário fica com todos os direitos; <b>${esc(p.owner)}</b> passa a gestor.</div>
      <select class="form-select form-select-sm mb-2" id="pjOwner">${users.map(u => `<option value="${u.id}">${esc(u.name)}</option>`).join('')}</select>
      <button class="btn btn-warning btn-sm" data-a="go">Transferir</button> <span class="small text-danger" id="pjFormMsg"></span>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      try { await A.api('project_owner', {id: p.id, user_id: +body.querySelector('#pjOwner').value}); A.closeModal(); reload(); }
      catch (e) { body.querySelector('#pjFormMsg').textContent = e.message; }
    };
  }
  function deleteForm() {
    const p = cur.project;
    const body = A.modal('Apagar projecto', `<div class="small mb-2">Apaga o projecto, os colaboradores e os registos de datasets, modelos, pipelines e experiências deste projecto.
        <b>Os ficheiros no MinIO não são apagados.</b> O histórico de auditoria fica. Não é possível desfazer.</div>
      <label class="form-label small mb-0">Escreve <b>${esc(p.name)}</b> para confirmar</label><input class="form-control form-control-sm mb-2" id="pjConfirm" autocomplete="off">
      <button class="btn btn-danger btn-sm" data-a="go">Apagar</button> <span class="small text-danger" id="pjFormMsg"></span>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      try { await A.api('project_delete', {id: p.id, confirm: body.querySelector('#pjConfirm').value}); A.closeModal(); meta = null; A.go('projects'); }
      catch (e) { body.querySelector('#pjFormMsg').textContent = e.message; }
    };
  }

  // ── eventos ──
  async function onClick(ev) {
    const t = ev.target.closest('[data-tab]');
    if (t) {
      ev.preventDefault();
      tab = t.dataset.tab;
      history.replaceState(null, '', '#/projects?' + new URLSearchParams({id: cur.project.id, tab}));
      el.querySelectorAll('[data-tab]').forEach(x => x.classList.toggle('active', x === t));
      return drawTab();
    }
    const o = ev.target.closest('[data-open]');
    if (o && !ev.target.closest('button, a')) return A.go('projects', {id: o.dataset.open});
    const b = ev.target.closest('[data-act]');
    if (!b) return;
    const act = b.dataset.act, aid = +b.dataset.id, asset = cur?.assets.find(x => x.id === aid);
    flash('');
    try {
      if (act === 'new') return projectForm(null);
      if (act === 'gaudit') return globalAudit(false);
      if (act === 'manual') return manual();
      if (act === 'edit') return projectForm(cur.project);
      if (act === 'transfer') return transferForm();
      if (act === 'delete') return deleteForm();
      if (act === 'archive') {
        const arch = cur.project.status !== 'archived';
        if (arch && !confirm('Arquivar o projecto? Fica só de leitura até ser reactivado.')) return;
        await A.api('project_archive', {id: cur.project.id, archived: arch});
        return reload();
      }
      if (act === 'asset-new') return assetForm(b.dataset.kind, null);
      if (act === 'asset-edit') return assetForm(asset.kind, asset);
      if (act === 'asset-share') return shareForm(asset);
      if (act === 'asset-unlink') {
        const home = asset.mode === 'home';
        if (!confirm(home ? `Apagar o registo "${asset.name}"? Os ficheiros no MinIO ficam intactos.` : `Retirar "${asset.name}" (partilhado de ${asset.home}) deste projecto?`)) return;
        await A.api('asset_unlink', {asset_id: asset.id, project_id: cur.project.id});
        return reload();
      }
      if (act === 'member-add') {
        await A.api('project_member', {id: cur.project.id, user_id: +el.querySelector('#pjNewUser').value, role: el.querySelector('#pjNewRole').value});
        return reload();
      }
      if (act === 'member-rm') {
        const m = cur.members.find(x => x.user_id === aid);
        if (!confirm(`Retirar ${m.user} do projecto?`)) return;
        await A.api('project_member', {id: cur.project.id, user_id: aid, role: ''});
        return reload();
      }
      if (act === 'perms-save') {
        const perms = {};
        el.querySelectorAll('[data-perm]').forEach(x => { const [r, c] = x.dataset.perm.split('.'); (perms[r] = perms[r] || {})[c] = x.checked; });
        const r = await A.api('project_perms', {id: cur.project.id, perms});
        await reload();
        return flash(r.changes.length ? 'Permissões guardadas: ' + r.changes.length + ' alteração(ões).' : 'Sem alterações.', 'success');
      }
      if (act === 'audit-more') return loadAudit(true);
    } catch (e) { flash(e.message); }
  }
  async function onChange(ev) {
    if (ev.target.id === 'pjArch') { filt.archived = ev.target.checked; return drawRows(); }
    const m = ev.target.closest('[data-member]');
    if (m) {
      flash('');
      try { await A.api('project_member', {id: cur.project.id, user_id: +m.dataset.member, role: m.value}); await reload(); }
      catch (e) { await reload(); flash(e.message); }
    }
  }

  A.register('projects', {render, destroy() { el = null; cur = null; }});
})();
