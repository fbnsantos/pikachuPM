// AI Image → Datasets (Dataset Manager): colecções de originais (no ai-raw, endereçados por SHA-256) e datasets lógicos
// com versões de trabalho editáveis e versões publicadas imutáveis (manifesto JSONL no MinIO). Splits treino/validação/
// teste são atributos das referências: nenhuma imagem é copiada. Permissões do projecto (Projects), verificadas no servidor.
// Rotas: #/datasets · #/datasets?collection=5 · #/datasets?id=3&v=12
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, ov = null, view = null, filt = {}, page = 0, data = null, sel = null;
  const SPLIT_CLS = {train: 'primary', val: 'warning text-dark', test: 'success', none: 'secondary'};
  const SPLIT_BAR = {train: 'var(--bs-primary)', val: 'var(--bs-warning)', test: 'var(--bs-success)', none: 'var(--bs-secondary-bg, #ccc)'};
  const GF = ['campaign', 'site', 'acq_date', 'video', 'sequence'];
  const fmtB = b => b == null ? '' : b < 1048576 ? (b / 1024).toFixed(1) + ' KB' : b < 1073741824 ? (b / 1048576).toFixed(1) + ' MB' : A.gb(b);
  const splitBadge = s => `<span class="badge bg-${SPLIT_CLS[s] || 'secondary'}">${esc(ov?.splits?.[s] || s)}</span>`;
  const short = s => s ? s.slice(0, 12) + '…' : '';
  const msg = (t, kind) => { const m = el?.querySelector('#dsMsg'); if (m) { m.className = 'small ' + (kind === 'ok' ? 'text-success' : 'text-danger'); m.textContent = t; } };
  const post = async (action, body, okText) => {
    try { const r = await A.api(action, body); if (okText) msg(typeof okText === 'function' ? okText(r) : okText, 'ok'); return r; }
    catch (e) { msg(e.message); throw e; }
  };

  function render(container, d, params) {
    el = container.appendChild(document.createElement('div'));
    el.addEventListener('click', onClick);
    el.addEventListener('change', onChange);
    el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    filt = {}; page = 0;
    route(params);
  }
  async function route(params) {
    try { ov = await A.api('ds_overview'); } catch (e) { el.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    if (params.collection) { view = {t: 'coll', id: +params.collection}; return loadColl(); }
    if (params.id) { view = {t: 'ds', id: +params.id, v: params.v ? +params.v : 0}; return loadDs(); }
    view = {t: 'list'}; drawList();
  }
  const back = `<a href="#/datasets" class="small"><i class="bi bi-arrow-left"></i> Datasets</a>`;

  // ── vista geral ──
  function drawList() {
    const editable = ov.projects.filter(p => p.can_edit);
    el.innerHTML = `
      <h4 class="d-flex align-items-center gap-2"><i class="bi bi-collection"></i> Datasets
        <span class="ms-auto d-flex gap-2">${editable.length ? `<button class="btn btn-sm btn-outline-primary" data-act="newColl"><i class="bi bi-images"></i> Nova colecção</button>
          <button class="btn btn-sm btn-primary" data-act="newDs"><i class="bi bi-plus-lg"></i> Novo dataset</button>` : ''}</span></h4>
      <div class="ai-meta mb-3">As <b>colecções</b> registam os dados originais de uma aquisição, tal como estão no MinIO (bucket ai-raw, nunca alterados), com a campanha, o local, a data, o vídeo e a sequência.
        Os <b>datasets</b> são selecções lógicas dessas imagens, com ontologia e versões: edita-se uma versão de trabalho e publica-se uma versão imutável, cujo manifesto fica no MinIO.
        A mesma imagem pode entrar em vários datasets e os splits treino/validação/teste não copiam ficheiros.</div>
      ${!ov.projects.length ? `<div class="alert alert-info small">Os datasets pertencem a projectos. Cria ou pede acesso a um projecto na página <a href="#/projects">Projects</a>.</div>` : ''}
      <h6 class="mt-2">Datasets</h6>
      ${ov.datasets.length ? `<div class="table-responsive"><table class="table table-sm table-hover align-middle small">
        <thead><tr><th>Dataset</th><th>Projecto</th><th>Modalidade</th><th>Etiquetas</th><th>Proprietário</th><th>Última versão</th><th class="text-end">Imagens</th><th>Actualizado</th></tr></thead>
        <tbody>${ov.datasets.map(d => `<tr role="button" data-open-ds="${d.id}">
          <td><b>${esc(d.name)}</b>${d.draft_id ? ' <span class="badge bg-light text-dark border" title="Tem uma versão de trabalho">rascunho</span>' : ''}
            ${d.description ? `<div class="ai-meta text-truncate" style="max-width:300px">${esc(d.description.split('\n')[0])}</div>` : ''}</td>
          <td>${esc(d.project)}${d.shared ? ` <span class="badge bg-info text-dark" title="Partilhado com ${esc(d.via)} (só leitura)">partilhado</span>` : ''}</td>
          <td>${esc(ov.modalities[d.modality] || d.modality)}</td>
          <td>${d.tags.map(t => `<span class="badge bg-light text-dark border me-1">${esc(t)}</span>`).join('')}</td>
          <td>${esc(d.owner)}</td>
          <td>${d.latest ? `<b>v${d.latest.number}</b> <span class="ai-meta">${esc(A.ago(d.latest.at))}</span>` : '<span class="ai-meta">nenhuma publicada</span>'}</td>
          <td class="text-end">${d.latest ? d.latest.items : ''}</td><td class="ai-meta">${esc(A.ago(d.updated_at))}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="ai-meta mb-3">Ainda não há datasets.</div>'}
      <h6 class="mt-3">Colecções de dados originais</h6>
      ${ov.collections.length ? `<div class="table-responsive"><table class="table table-sm table-hover align-middle small">
        <thead><tr><th>Colecção</th><th>Projecto</th><th>Modalidade</th><th>Origem</th><th class="text-end">Imagens</th><th class="text-end">Tamanho</th><th>Actualizada</th></tr></thead>
        <tbody>${ov.collections.map(c => `<tr role="button" data-open-coll="${c.id}">
          <td><b>${esc(c.name)}</b>${c.description ? `<div class="ai-meta text-truncate" style="max-width:300px">${esc(c.description.split('\n')[0])}</div>` : ''}</td>
          <td>${esc(c.project)}</td><td>${esc(ov.modalities[c.modality] || c.modality)}</td><td class="ai-meta">${esc(c.provenance.source || '')}</td>
          <td class="text-end">${c.items}</td><td class="text-end">${fmtB(c.bytes)}</td><td class="ai-meta">${esc(A.ago(c.updated_at))}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="ai-meta">Ainda não há colecções. Envia os originais para o ai-raw (ex.: <code>pk_aiimage_worker store ingest</code>) e regista-os aqui numa colecção.</div>'}`;
  }

  // ── filtros (comuns a colecções e versões) ──
  function filterBar(facets, withSplit, collections) {
    const opt = (k, list) => `<select class="form-select form-select-sm" style="max-width:170px" data-f="${k}" title="${esc(ov.groups[k] || k)}">
      <option value="">${esc(ov.groups[k] || k)}: todos</option>
      ${(list || []).map(x => x.v === null ? `<option value="\u0000"${filt[k] === '' ? ' selected' : ''}>(sem valor) · ${x.n}</option>`
        : `<option value="${esc(x.v)}"${filt[k] === x.v ? ' selected' : ''}>${esc(x.v)} · ${x.n}</option>`).join('')}</select>`;
    return `<div class="d-flex flex-wrap gap-2 mb-2 align-items-center">
      <input class="form-control form-control-sm" style="max-width:220px" data-f="q" placeholder="nome ou início do SHA-256" value="${esc(filt.q || '')}">
      ${GF.map(k => opt(k, facets[k])).join('')}
      ${withSplit ? `<select class="form-select form-select-sm" style="max-width:150px" data-f="split"><option value="">split: todos</option>
        ${Object.entries(ov.splits).map(([k, l]) => `<option value="${k}"${filt.split === k ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select>` : ''}
      ${collections && collections.length > 1 ? `<select class="form-select form-select-sm" style="max-width:190px" data-f="collection_id"><option value="">colecção: todas</option>
        ${collections.map(c => `<option value="${c.id}"${+filt.collection_id === c.id ? ' selected' : ''}>${esc(c.name)} · ${c.items}</option>`).join('')}</select>` : ''}
      ${Object.keys(filt).length ? '<button class="btn btn-sm btn-link" data-act="clearF">limpar filtros</button>' : ''}</div>`;
  }
  const filterJson = () => JSON.stringify(filt);
  const filterDesc = () => Object.keys(filt).length ? 'as imagens do filtro actual' : 'todas as imagens';
  function pager(total) {
    const pages = Math.ceil(total / (data.page_size || 100));
    if (pages <= 1) return '';
    return `<div class="d-flex gap-2 align-items-center small"><button class="btn btn-sm btn-outline-secondary" data-page="${page - 1}"${page ? '' : ' disabled'}>‹</button>
      página ${page + 1} de ${pages}<button class="btn btn-sm btn-outline-secondary" data-page="${page + 1}"${page + 1 < pages ? '' : ' disabled'}>›</button></div>`;
  }
  function itemRows(items, opts) {
    return `<div class="table-responsive"><table class="table table-sm align-middle small mb-1">
      <thead><tr><th>Nome original</th>${opts.coll ? '<th>Colecção</th>' : ''}${GF.map(k => `<th>${esc(ov.groups[k])}</th>`).join('')}<th>Frame</th><th>SHA-256</th><th class="text-end">Tamanho</th>
        ${opts.split ? '<th>Split</th>' : ''}${opts.usage ? '<th title="Datasets em que está">Uso</th>' : ''}</tr></thead>
      <tbody>${items.map(i => `<tr><td class="text-truncate" style="max-width:260px" title="${esc(i.name)}">${esc(i.name || '—')}</td>${opts.coll ? `<td>${esc(i.collection)}</td>` : ''}
        ${GF.map(k => `<td>${i[k] == null ? '<span class="ai-meta">—</span>' : esc(i[k])}</td>`).join('')}<td>${i.frame ?? ''}</td>
        <td><code title="${esc(i.sha256)}">${short(i.sha256)}</code></td><td class="text-end">${fmtB(i.size)}</td>
        ${opts.split ? `<td>${opts.edit ? `<select class="form-select form-select-sm py-0" style="width:auto" data-item-split="${i.id}">${Object.entries(ov.splits).map(([k, l]) => `<option value="${k}"${i.split === k ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select>` : splitBadge(i.split)}</td>` : ''}
        ${opts.usage ? `<td>${i.datasets ? `${i.datasets} ${i.locked ? '<i class="bi bi-lock" title="Numa versão publicada: agrupamento fixo"></i>' : ''}` : '<span class="ai-meta">0</span>'}</td>` : ''}</tr>`).join('')}</tbody></table></div>`;
  }

  // ── colecção ──
  async function loadColl() {
    try { data = await A.api('collection_get', null, {id: view.id, page, filter: filterJson()}); }
    catch (e) { el.innerHTML = `${back}<div class="alert alert-danger mt-2">${esc(e.message)}</div>`; return; }
    const c = data.collection, ed = c.can_edit;
    const prov = Object.entries(c.provenance || {}).map(([k, v]) => `<span class="me-3"><span class="ai-meta">${esc(ov.provenance_fields[k] || k)}:</span> ${esc(v)}</span>`).join('');
    el.innerHTML = `${back}
      <h4 class="d-flex align-items-center gap-2 mt-1"><i class="bi bi-images"></i> ${esc(c.name)} <span class="badge bg-light text-dark border">colecção de originais</span>
        <span class="ms-auto d-flex gap-2">${ed ? `<button class="btn btn-sm btn-outline-secondary" data-act="editColl"><i class="bi bi-pencil"></i> Editar</button>
          <button class="btn btn-sm btn-primary" data-act="import"><i class="bi bi-box-arrow-in-down"></i> Importar originais</button>` : ''}</span></h4>
      <div class="ai-meta mb-1">Projecto <b>${esc(c.project)}</b> · ${esc(ov.modalities[c.modality] || c.modality)} · criada por ${esc(c.created_by)} ${esc(A.ago(c.created_at))}
        ${data.dates.from ? ` · aquisição de ${esc(data.dates.from)} a ${esc(data.dates.to)}` : ''}</div>
      ${c.description ? `<div class="small mb-1" style="white-space:pre-wrap">${esc(c.description)}</div>` : ''}${prov ? `<div class="small mb-2">${prov}</div>` : ''}
      ${filterBar(data.facets, false)}
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2"><b class="small">${data.total} imagem(ns) · ${fmtB(data.bytes)}</b>
        ${data.total && ov.projects.some(p => p.can_edit) ? `<button class="btn btn-sm btn-outline-primary" data-act="toDataset"><i class="bi bi-plus"></i> Acrescentar a um dataset</button>` : ''}
        ${ed && data.total ? `<button class="btn btn-sm btn-outline-secondary" data-act="setMeta"><i class="bi bi-tags"></i> Definir agrupamento</button>
          <button class="btn btn-sm btn-outline-danger" data-act="rmItems"><i class="bi bi-x-lg"></i> Retirar da colecção</button>` : ''}
        <span id="dsMsg" class="small"></span><span class="ms-auto">${pager(data.total)}</span></div>
      ${data.items.length ? itemRows(data.items, {usage: true}) : '<div class="ai-meta">Sem imagens' + (Object.keys(filt).length ? ' com este filtro.' : '. Usa "Importar originais".') + '</div>'}`;
  }
  function collForm(c) {
    const projects = ov.projects.filter(p => p.can_edit && p.status === 'active');
    const pv = c?.provenance || {};
    const body = A.modal(c ? 'Editar colecção' : 'Nova colecção de originais', `
      <form id="dsF" class="row g-2" onsubmit="return false">
        ${c ? '' : `<div class="col-md-6"><label class="form-label small mb-0">Projecto</label><select class="form-select form-select-sm" name="project_id">${projects.map(p => `<option value="${p.id}">${esc(p.name)}</option>`).join('')}</select></div>`}
        <div class="col-md-6"><label class="form-label small mb-0">Nome</label><input class="form-control form-control-sm" name="name" maxlength="120" value="${esc(c?.name || '')}" placeholder="ex.: Vindima 2025 — drone"></div>
        <div class="col-md-6"><label class="form-label small mb-0">Modalidade</label><select class="form-select form-select-sm" name="modality">${Object.entries(ov.modalities).map(([k, l]) => `<option value="${k}"${(c?.modality || 'rgb') === k ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select></div>
        <div class="col-12"><label class="form-label small mb-0">Descrição</label><textarea class="form-control form-control-sm" name="description" rows="2" maxlength="4000">${esc(c?.description || '')}</textarea></div>
        <div class="col-12 small fw-semibold mt-2">Proveniência</div>
        ${Object.entries(ov.provenance_fields).map(([k, l]) => `<div class="${k === 'notes' || k === 'citation' ? 'col-12' : 'col-md-6'}"><label class="form-label small mb-0">${esc(l)}</label>
          <input class="form-control form-control-sm" data-prov="${k}" value="${esc(pv[k] || '')}"></div>`).join('')}
        <div class="col-12 d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" data-a="save">${c ? 'Guardar' : 'Criar'}</button><span class="small text-danger" id="dsFMsg"></span></div>
      </form>`);
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="save"]')) return;
      const f = body.querySelector('#dsF'), provenance = {};
      body.querySelectorAll('[data-prov]').forEach(i => { if (i.value.trim()) provenance[i.dataset.prov] = i.value; });
      try {
        const r = await A.api('collection_save', {id: c?.id || 0, project_id: c ? 0 : +f.project_id.value, name: f.name.value, modality: f.modality.value, description: f.description.value, provenance});
        A.closeModal(); A.go('datasets', {collection: r.id}); if (c) loadColl();
      } catch (e) { body.querySelector('#dsFMsg').textContent = e.message; }
    };
  }
  function importForm() {
    const body = A.modal('Importar originais para ' + data.collection.name, `
      <div class="small mb-2">Os ficheiros têm de estar já no bucket <b>ai-raw</b> (enviados pelo agente: <code>pk_aiimage_worker store ingest &lt;pasta&gt;</code>). Aqui só se registam as referências
        (SHA-256) e o agrupamento da aquisição. Nada é copiado.</div>
      <ul class="nav nav-tabs small mb-2"><li class="nav-item"><a class="nav-link active" href="#" data-mode="store">Do índice do Storage</a></li>
        <li class="nav-item"><a class="nav-link" href="#" data-mode="lines">Lista JSONL / manifesto</a></li></ul>
      <form id="dsI" class="row g-2" onsubmit="return false">
        <div class="col-12" data-show="store"><label class="form-label small mb-0">Prefixo do nome original</label><input class="form-control form-control-sm" name="prefix" placeholder="ex.: 2025-vindima/ (vazio = todos os originais)">
          <div class="ai-meta">o nome original é o caminho relativo enviado pelo agente</div></div>
        <div class="col-12 d-none" data-show="lines"><label class="form-label small mb-0">Uma linha JSON por imagem</label>
          <textarea class="form-control form-control-sm font-monospace" name="lines" rows="6" placeholder='{"sha256":"…","name":"voo1/IMG_0001.jpg","campaign":"2025-vindima","site":"quinta-a","date":"2025-09-12","video":"voo1","frame":1}'></textarea>
          <div class="ai-meta">aceita o manifest.jsonl do <code>store ingest</code> (path/sha256/size) e o de uma versão publicada; até 20 000 linhas</div></div>
        <div class="col-12"><label class="form-label small mb-0">Modelo do caminho (opcional)</label><input class="form-control form-control-sm font-monospace" name="template" placeholder="{campaign}/{site}/{date}/{*}">
          <div class="ai-meta">tira o agrupamento das pastas do nome: {campaign} {site} {date} {video} {sequence} {frame} ou {*} (ignorar)</div></div>
        <div class="col-12 small fw-semibold">Valores por omissão (para o que faltar)</div>
        ${GF.map(k => `<div class="col-md-4"><input class="form-control form-control-sm" data-def="${k}" placeholder="${esc(ov.groups[k])}${k === 'acq_date' ? ' (AAAA-MM-DD)' : ''}"></div>`).join('')}
        <div class="col-12 d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" data-a="go">Importar</button><span class="small" id="dsIMsg"></span></div>
        <div class="col-12 small text-danger" id="dsIErr" style="white-space:pre-wrap"></div>
      </form>`);
    let mode = 'store';
    body.onclick = async ev => {
      const m = ev.target.closest('[data-mode]');
      if (m) {
        ev.preventDefault(); mode = m.dataset.mode;
        body.querySelectorAll('[data-mode]').forEach(x => x.classList.toggle('active', x === m));
        body.querySelectorAll('[data-show]').forEach(x => x.classList.toggle('d-none', x.dataset.show !== mode));
        return;
      }
      if (!ev.target.closest('[data-a="go"]')) return;
      const f = body.querySelector('#dsI'), defaults = {}, out = body.querySelector('#dsIMsg');
      body.querySelectorAll('[data-def]').forEach(i => { if (i.value.trim()) defaults[i.dataset.def] = i.value.trim(); });
      out.className = 'small'; out.textContent = 'A importar…';
      try {
        const r = await A.api('collection_import', {id: data.collection.id, mode, prefix: f.prefix.value, lines: f.lines.value, template: f.template.value, defaults});
        out.className = 'small text-success';
        out.textContent = `${r.added} acrescentada(s), ${r.existing} já estavam, ${r.rejected} recusada(s)`;
        body.querySelector('#dsIErr').textContent = r.errors.join('\n');
        loadColl();
      } catch (e) { out.className = 'small text-danger'; out.textContent = e.message; }
    };
  }
  function metaForm() {
    const body = A.modal('Definir agrupamento', `<div class="small mb-2">Aplica-se a <b>${filterDesc()}</b> desta colecção (${data.total}). Só os campos preenchidos mudam;
      as imagens que já estão numa versão publicada ficam como estão (o manifesto é imutável).</div>
      <form id="dsM" class="row g-2" onsubmit="return false">${GF.map(k => `<div class="col-md-4"><label class="form-label small mb-0">${esc(ov.groups[k])}</label>
        <input class="form-control form-control-sm" data-set="${k}" placeholder="${k === 'acq_date' ? 'AAAA-MM-DD' : ''}"></div>`).join('')}
        <div class="col-md-4"><label class="form-label small mb-0">Frame</label><input class="form-control form-control-sm" data-set="frame" inputmode="numeric"></div>
        <div class="col-12 form-check small ms-2"><input class="form-check-input" type="checkbox" id="dsClear"><label class="form-check-label" for="dsClear">esvaziar os campos que deixei em branco</label></div>
        <div class="col-12 d-flex gap-2"><button class="btn btn-primary btn-sm" data-a="go">Aplicar</button><span class="small text-danger" id="dsMMsg"></span></div></form>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const set = {}, clear = body.querySelector('#dsClear').checked;
      body.querySelectorAll('[data-set]').forEach(i => { if (i.value.trim() || clear) set[i.dataset.set] = i.value.trim(); });
      try {
        const r = await A.api('collection_items_meta', {id: data.collection.id, filter: filt, set});
        A.closeModal(); await loadColl(); msg(`${r.updated} alterada(s)` + (r.locked ? ` · ${r.locked} fixa(s) por estarem publicadas` : ''), 'ok');
      } catch (e) { body.querySelector('#dsMMsg').textContent = e.message; }
    };
  }
  function toDatasetForm() {
    const drafts = ov.datasets.filter(d => d.draft_id && !d.shared && ov.projects.find(p => p.id === d.project_id)?.can_edit);
    const body = A.modal('Acrescentar a um dataset', drafts.length ? `<div class="small mb-2">Acrescenta <b>${filterDesc()}</b> desta colecção (${data.total}) à versão de trabalho do dataset.
      As imagens não são copiadas: o dataset passa a referenciá-las.</div>
      <div class="row g-2"><div class="col-md-7"><select class="form-select form-select-sm" id="dsTo">${drafts.map(d => `<option value="${d.draft_id}">${esc(d.name)} (${esc(d.project)})</option>`).join('')}</select></div>
        <div class="col-md-5"><select class="form-select form-select-sm" id="dsToSplit">${Object.entries(ov.splits).map(([k, l]) => `<option value="${k}"${k === 'none' ? ' selected' : ''}>split: ${esc(l)}</option>`).join('')}</select></div></div>
      <div class="mt-2"><button class="btn btn-primary btn-sm" data-a="go">Acrescentar</button> <span class="small text-danger" id="dsTMsg"></span></div>`
      : '<div class="small">Não tens nenhum dataset com versão de trabalho que possas editar. Cria um dataset primeiro.</div>', 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      try {
        const r = await A.api('ds_members_add', {version_id: +body.querySelector('#dsTo').value, split: body.querySelector('#dsToSplit').value, filter: Object.assign({}, filt, {collection_id: data.collection.id})});
        A.closeModal(); await loadColl(); msg(`${r.added} imagem(ns) acrescentada(s) ao dataset (as que já lá estavam não se repetem)`, 'ok');
      } catch (e) { body.querySelector('#dsTMsg').textContent = e.message; }
    };
  }

  // ── dataset ──
  let ds = null;
  async function loadDs() {
    try { ds = await A.api('dataset_get', null, {id: view.id}); }
    catch (e) { el.innerHTML = `${back}<div class="alert alert-danger mt-2">${esc(e.message)}</div>`; return; }
    if (!view.v || !ds.versions.some(v => v.id === view.v)) view.v = (ds.versions.find(v => v.status === 'published') || ds.versions[0])?.id || 0;
    try { data = view.v ? await A.api('ds_version_get', null, {id: view.v, page, filter: filterJson()}) : null; }
    catch (e) { data = null; }
    drawDs();
  }
  const dcan = c => ds.dataset.caps.includes(c);
  function countsBar(c) {
    const t = c.total || 1;
    return `<div class="d-flex" style="height:10px;gap:2px;border-radius:4px;overflow:hidden" role="img" aria-label="${Object.keys(ov.splits).map(k => `${ov.splits[k]} ${c[k]}`).join(', ')}">
      ${Object.keys(ov.splits).filter(k => c[k]).map(k => `<div style="width:${c[k] / t * 100}%;background:${SPLIT_BAR[k]}" title="${esc(ov.splits[k])}: ${c[k]}"></div>`).join('')}</div>
      <div class="d-flex flex-wrap gap-3 small mt-1">${Object.keys(ov.splits).map(k => `<span>${splitBadge(k)} ${c[k]} <span class="ai-meta">(${Math.round(c[k] / t * 100)}%)</span></span>`).join('')}<span class="ai-meta">total ${c.total}</span></div>`;
  }
  function leakBox(l, v) {
    if (!l) return '';
    const rows = GF.filter(k => l.fields[k].groups).map(k => `<li>${esc(ov.groups[k])}: <b>${l.fields[k].groups}</b> grupo(s) em mais de um split (${l.fields[k].items} imagens)
      <span class="ai-meta">ex.: ${l.fields[k].examples.map(esc).join(', ')}</span></li>`);
    const by = v.group_by.length ? v.group_by.map(k => ov.groups[k]).join(' + ') : null;
    const cls = l.blocking ? 'danger' : rows.length ? 'warning' : 'success';
    return `<div class="alert alert-${cls} small py-2 mb-2"><b><i class="bi bi-${l.blocking ? 'exclamation-octagon' : rows.length ? 'exclamation-triangle' : 'shield-check'}"></i> Fugas de dados entre splits</b>
      ${by ? ` · dividido por <b>${esc(by)}</b>: ${l.combo.groups ? `<b>${l.combo.groups} grupo(s) em mais de um split</b>` : 'nenhum grupo partido'}` : ' · sem agrupamento definido (usa a divisão automática por grupos)'}
      ${l.same_image ? ` · <b>${l.same_image} imagem(ns) iguais (mesmo SHA-256) em splits diferentes</b>` : ''}
      ${rows.length ? `<ul class="mb-0 mt-1">${rows.join('')}</ul>` : ''}${l.combo?.ungrouped ? `<div class="mt-1">${l.combo.ungrouped} imagem(ns) sem nenhum valor de ${esc(by)}: cada uma conta como grupo próprio.</div>` : ''}
      ${l.blocking ? '<div class="mt-1">A publicação é recusada enquanto houver fugas no agrupamento escolhido (a menos que as aceites explicitamente).</div>' : ''}</div>`;
  }
  function drawDs() {
    const d = ds.dataset, v = data?.version, draft = v?.status === 'draft', ed = draft && dcan('edit_refs');
    const ont = (d.ontology.classes || []);
    const prov = Object.entries(d.provenance || {}).map(([k, x]) => `<span class="me-3"><span class="ai-meta">${esc(ov.provenance_fields[k] || k)}:</span> ${esc(x)}</span>`).join('');
    const hasDraft = ds.versions.some(x => x.status === 'draft');
    el.innerHTML = `${back}
      <h4 class="d-flex align-items-center gap-2 mt-1 flex-wrap"><i class="bi bi-collection"></i> ${esc(d.name)}
        ${d.via ? `<span class="badge bg-info text-dark">partilhado com ${esc(d.via)} · só leitura</span>` : ''}
        <span class="ms-auto d-flex gap-2">${dcan('edit_refs') ? '<button class="btn btn-sm btn-outline-secondary" data-act="editDs"><i class="bi bi-pencil"></i> Editar</button>' : ''}
          ${dcan('edit_meta') && !ds.versions.some(x => x.status === 'published') ? '<button class="btn btn-sm btn-outline-danger" data-act="delDs"><i class="bi bi-trash"></i></button>' : ''}</span></h4>
      <div class="ai-meta mb-1">Projecto <b>${esc(d.project)}</b> · ${esc(ov.modalities[d.modality] || d.modality)} · proprietário ${esc(d.owner)}
        ${d.shared_with.length ? ` · partilhado com ${d.shared_with.map(esc).join(', ')}` : ''}</div>
      ${d.tags.length ? `<div class="mb-1">${d.tags.map(t => `<span class="badge bg-light text-dark border me-1">${esc(t)}</span>`).join('')}</div>` : ''}
      ${d.description ? `<div class="small mb-1" style="white-space:pre-wrap">${esc(d.description)}</div>` : ''}${prov ? `<div class="small mb-1">${prov}</div>` : ''}
      <div class="small mb-2"><span class="ai-meta">Ontologia:</span> ${ont.length ? ont.map(c => `<span class="badge border text-dark me-1" style="background:${c.color ? esc(c.color) + '22' : 'transparent'}">
        ${c.color ? `<i class="bi bi-circle-fill" style="color:${esc(c.color)}"></i> ` : ''}${c.id}: ${esc(c.name)}${c.parent != null ? ` <span class="ai-meta">⊂ ${esc(ont.find(p => p.id === c.parent)?.name || c.parent)}</span>` : ''}</span>`).join('') : '<span class="ai-meta">sem classes</span>'}</div>
      <ul class="nav nav-tabs small">${ds.versions.map(x => `<li class="nav-item"><a class="nav-link${x.id === view.v ? ' active' : ''}" href="#/datasets?id=${d.id}&v=${x.id}">
        ${x.status === 'draft' ? '<i class="bi bi-pencil-square"></i> trabalho' : `<i class="bi bi-lock"></i> v${x.number}`}</a></li>`).join('')}
        ${!hasDraft && dcan('edit_refs') ? '<li class="nav-item ms-2"><button class="btn btn-sm btn-link" data-act="newDraft"><i class="bi bi-plus"></i> versão de trabalho</button></li>' : ''}</ul>
      <div class="pt-2">${v ? versionPanel(v, draft, ed) : '<div class="ai-meta">Sem versões.</div>'}</div>`;
  }
  function versionPanel(v, draft, ed) {
    const base = v.base_version_id ? ds.versions.find(x => x.id === v.base_version_id) : null;
    const head = draft
      ? `<div class="small mb-2"><b>Versão de trabalho</b> — editável${base ? ` · a partir da v${base.number}` : ''} · criada por ${esc(v.created_by)} ${esc(A.ago(v.created_at))}</div>`
      : `<div class="small mb-2"><b>v${v.number}</b> — publicada por ${esc(v.published_by)} ${esc(A.ago(v.published_at))} (${esc(v.published_at)}) · imutável${base ? ` · a partir da v${base.number}` : ''}
          ${v.notes ? `<div style="white-space:pre-wrap">${esc(v.notes)}</div>` : ''}
          <div class="mt-1"><span class="ai-meta">Manifesto:</span> <code>s3:ai-datasets/${esc(v.manifest_key)}</code> <button class="btn btn-sm btn-link p-0" data-copy="s3:ai-datasets/${esc(v.manifest_key)}" title="Copiar a referência (entrada de uma tarefa)"><i class="bi bi-clipboard"></i></button>
            · ${fmtB(v.manifest_size)} · SHA-256 <code title="${esc(v.manifest_sha256)}">${short(v.manifest_sha256)}</code>
            ${v.leakage?.blocking ? ' · <span class="badge bg-danger">publicada com fugas aceites</span>' : ''}</div></div>`;
    const acts = draft ? (ed ? `<button class="btn btn-sm btn-outline-primary" data-act="addFrom"><i class="bi bi-plus"></i> Acrescentar imagens</button>
        <button class="btn btn-sm btn-outline-primary" data-act="autoSplit"><i class="bi bi-diagram-3"></i> Divisão automática</button>
        ${data.total ? `<button class="btn btn-sm btn-outline-secondary" data-act="setSplit"><i class="bi bi-arrow-left-right"></i> Mudar split</button>
        <button class="btn btn-sm btn-outline-danger" data-act="rmMembers"><i class="bi bi-x-lg"></i> Retirar</button>` : ''}
        ${dcan('publish') ? `<button class="btn btn-sm btn-success" data-act="publish"${data.counts.total ? '' : ' disabled'}><i class="bi bi-lock"></i> Publicar</button>` : '<span class="ai-meta">publicar: pede a um gestor do projecto</span>'}
        <button class="btn btn-sm btn-outline-secondary" data-act="discard" title="Descartar a versão de trabalho"><i class="bi bi-trash"></i></button>` : '')
      : `<a class="btn btn-sm btn-outline-secondary" href="api/aiimage.php?action=ds_manifest&version_id=${v.id}"><i class="bi bi-download"></i> Manifesto</a>
        <button class="btn btn-sm btn-outline-secondary" data-act="verify"><i class="bi bi-patch-check"></i> Verificar</button>
        ${!ds.versions.some(x => x.status === 'draft') && dcan('edit_refs') ? `<button class="btn btn-sm btn-outline-primary" data-act="draftFrom"><i class="bi bi-pencil-square"></i> Nova versão de trabalho a partir desta</button>` : ''}`;
    return `${head}${countsBar(data.counts)}<div class="mt-2">${leakBox(data.leakage, v)}</div>
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2">${acts}<span id="dsMsg" class="small"></span></div>
      ${filterBar(data.facets, true, data.collections)}
      <div class="d-flex align-items-center mb-1"><b class="small">${data.total} imagem(ns)${Object.keys(filt).length ? ' no filtro' : ''}</b><span class="ms-auto">${pager(data.total)}</span></div>
      ${data.items.length ? itemRows(data.items, {split: true, coll: data.collections.length > 1, edit: ed}) : `<div class="ai-meta">${draft ? 'Sem imagens. Usa "Acrescentar imagens" (de uma colecção ou de uma versão publicada) ou, numa colecção, "Acrescentar a um dataset".' : 'Sem imagens.'}</div>`}`;
  }
  function dsForm(d) {
    const projects = ov.projects.filter(p => p.can_edit && p.status === 'active');
    const pv = d?.provenance || {};
    const ontTxt = (d?.ontology?.classes || []).map(c => [c.id, c.name, c.color || '', c.parent ?? ''].join(';')).join('\n');
    const body = A.modal(d ? 'Editar dataset' : 'Novo dataset', `
      <form id="dsF" class="row g-2" onsubmit="return false">
        ${d ? '' : `<div class="col-md-6"><label class="form-label small mb-0">Projecto</label><select class="form-select form-select-sm" name="project_id">${projects.map(p => `<option value="${p.id}">${esc(p.name)}</option>`).join('')}</select></div>`}
        <div class="col-md-6"><label class="form-label small mb-0">Nome</label><input class="form-control form-control-sm" name="name" maxlength="120" value="${esc(d?.name || '')}"></div>
        <div class="col-md-6"><label class="form-label small mb-0">Modalidade</label><select class="form-select form-select-sm" name="modality">${Object.entries(ov.modalities).map(([k, l]) => `<option value="${k}"${(d?.modality || 'rgb') === k ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select></div>
        ${d && ds.users.length ? `<div class="col-md-6"><label class="form-label small mb-0">Proprietário</label><select class="form-select form-select-sm" name="owner_id">${ds.users.map(u => `<option value="${u.id}"${u.id === d.owner_id ? ' selected' : ''}>${esc(u.name)}</option>`).join('')}</select></div>` : ''}
        <div class="col-12"><label class="form-label small mb-0">Etiquetas</label><input class="form-control form-control-sm" name="tags" value="${esc((d?.tags || []).join(', '))}" placeholder="separadas por vírgulas"></div>
        <div class="col-12"><label class="form-label small mb-0">Descrição</label><textarea class="form-control form-control-sm" name="description" rows="2" maxlength="4000">${esc(d?.description || '')}</textarea></div>
        <div class="col-12"><label class="form-label small mb-0">Ontologia — uma classe por linha: <code>id;nome;#cor;id-da-mãe</code> (só o nome é obrigatório)</label>
          <textarea class="form-control form-control-sm font-monospace" name="ontology" rows="5" placeholder="0;videira;#22aa44&#10;1;cacho;#aa0044;0&#10;folha">${esc(ontTxt)}</textarea>
          <div class="ai-meta">os ids são os índices das classes nas anotações; não os mudes depois de anotar</div></div>
        <div class="col-12 small fw-semibold mt-1">Proveniência</div>
        ${Object.entries(ov.provenance_fields).map(([k, l]) => `<div class="${k === 'notes' || k === 'citation' ? 'col-12' : 'col-md-6'}"><label class="form-label small mb-0">${esc(l)}</label>
          <input class="form-control form-control-sm" data-prov="${k}" value="${esc(pv[k] || '')}"></div>`).join('')}
        <div class="col-12 d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" data-a="save">${d ? 'Guardar' : 'Criar'}</button><span class="small text-danger" id="dsFMsg"></span></div>
      </form>`);
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="save"]')) return;
      const f = body.querySelector('#dsF'), provenance = {};
      body.querySelectorAll('[data-prov]').forEach(i => { if (i.value.trim()) provenance[i.dataset.prov] = i.value; });
      const classes = f.ontology.value.split('\n').map(l => l.trim()).filter(Boolean).map(l => {
        const p = l.split(';').map(s => s.trim());
        if (p.length === 1) return {name: p[0]};
        const c = {name: p[1]};
        if (p[0] !== '') c.id = /^\d+$/.test(p[0]) ? +p[0] : p[0];
        if (p[2]) c.color = p[2];
        if (p[3] !== undefined && p[3] !== '') c.parent = /^\d+$/.test(p[3]) ? +p[3] : p[3];
        return c;
      });
      try {
        const r = await A.api('dataset_save', Object.assign({id: d?.id || 0, project_id: d ? 0 : +f.project_id.value, name: f.name.value, modality: f.modality.value,
          tags: f.tags.value, description: f.description.value, provenance, ontology: {classes}}, f.owner_id ? {owner_id: +f.owner_id.value} : {}));
        A.closeModal(); ov = await A.api('ds_overview');
        if (d) loadDs(); else A.go('datasets', {id: r.id});
      } catch (e) { body.querySelector('#dsFMsg').textContent = e.message; }
    };
  }
  function addForm() {
    const colls = ov.collections.filter(c => c.project_id === ds.dataset.project_id || ov.projects.some(p => p.id === c.project_id));
    const pubs = [];
    ov.datasets.forEach(d => { if (d.latest) pubs.push(d); });
    const body = A.modal('Acrescentar imagens à versão de trabalho', `
      <div class="small mb-2">As imagens são referências: entram no dataset sem cópia; as que já lá estão não se repetem.</div>
      <div class="row g-2">
        <div class="col-12"><label class="form-label small mb-0">Origem</label><select class="form-select form-select-sm" id="dsSrc">
          <optgroup label="Colecções de originais">${colls.map(c => `<option value="c${c.id}">${esc(c.name)} (${esc(c.project)}, ${c.items})</option>`).join('')}</optgroup>
          <optgroup label="Versões publicadas (reutilizar)">${pubs.map(d => `<option value="d${d.id}">${esc(d.name)} — última v${d.latest.number} (${d.latest.items})</option>`).join('')}</optgroup></select></div>
        <div class="col-12 ai-meta">Para filtrar por campanha/local/data, abre a colecção e usa "Acrescentar a um dataset" com o filtro.</div>
        <div class="col-md-6"><select class="form-select form-select-sm" id="dsAddSplit">${Object.entries(ov.splits).map(([k, l]) => `<option value="${k}"${k === 'none' ? ' selected' : ''}>split: ${esc(l)}</option>`).join('')}</select></div>
        <div class="col-md-6 form-check small pt-1 ps-4"><input class="form-check-input" type="checkbox" id="dsKeep"><label class="form-check-label" for="dsKeep">manter os splits da versão de origem</label></div>
        <div class="col-12"><button class="btn btn-primary btn-sm" data-a="go">Acrescentar</button> <span class="small text-danger" id="dsAMsg"></span></div></div>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const s = body.querySelector('#dsSrc').value, req = {version_id: data.version.id, split: body.querySelector('#dsAddSplit').value};
      try {
        if (s[0] === 'c') req.filter = {collection_id: +s.slice(1)};
        else {
          const g = await A.api('dataset_get', null, {id: +s.slice(1)});
          const pv = g.versions.find(x => x.status === 'published');
          req.from_version_id = pv.id; req.keep_split = body.querySelector('#dsKeep').checked;
        }
        const r = await A.api('ds_members_add', req);
        A.closeModal(); await loadDs(); msg(`${r.added} imagem(ns) acrescentada(s)`, 'ok');
      } catch (e) { body.querySelector('#dsAMsg').textContent = e.message; }
    };
  }
  function autoSplitForm() {
    const v = data.version, cfg = v.split || {ratios: {train: 0.7, val: 0.15, test: 0.15}, seed: 'pk'};
    const pct = k => Math.round((cfg.ratios?.[k] ?? 0) * 100);
    const fields = GF.map(k => ({k, distinct: (data.facets[k] || []).filter(x => x.v !== null).length}));
    const body = A.modal('Divisão automática por grupos', `
      <div class="small mb-2">Distribui as imagens pelos splits mantendo <b>cada grupo inteiro no mesmo split</b> — imagens da mesma campanha, local, data, vídeo ou sequência
        são muito parecidas e, separadas, inflacionam as métricas (fuga de dados). Imagens iguais (mesmo SHA-256) ficam sempre juntas. Determinística pela semente.</div>
      <div class="row g-2">${['train', 'val', 'test'].map(k => `<div class="col-4"><label class="form-label small mb-0">${esc(ov.splits[k])} %</label><input class="form-control form-control-sm" type="number" min="0" max="100" data-r="${k}" value="${pct(k)}"></div>`).join('')}
        <div class="col-12 small fw-semibold">Agrupar por (até 3; combinação)</div>
        <div class="col-12 d-flex flex-wrap gap-3">${fields.map(({k, distinct}) => `<div class="form-check small"><input class="form-check-input" type="checkbox" data-g="${k}" id="dsG${k}"${v.group_by.includes(k) ? ' checked' : ''}${distinct ? '' : ' disabled'}>
          <label class="form-check-label" for="dsG${k}">${esc(ov.groups[k])} <span class="ai-meta">(${distinct} valores)</span></label></div>`).join('')}</div>
        <div class="col-md-6"><label class="form-label small mb-0">Semente</label><input class="form-control form-control-sm" id="dsSeed" value="${esc(cfg.seed || 'pk')}" maxlength="40"></div>
        <div class="col-md-6 form-check small pt-4 ps-4"><input class="form-check-input" type="checkbox" id="dsOnly"><label class="form-check-label" for="dsOnly">só as imagens sem split</label></div>
        <div class="col-12"><button class="btn btn-primary btn-sm" data-a="go">Dividir</button> <span class="small text-danger" id="dsSMsg"></span></div></div>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const ratios = {}, group_by = [];
      body.querySelectorAll('[data-r]').forEach(i => ratios[i.dataset.r] = +i.value || 0);
      body.querySelectorAll('[data-g]:checked').forEach(i => group_by.push(i.dataset.g));
      try {
        const r = await A.api('ds_split_auto', {version_id: v.id, ratios, group_by, seed: body.querySelector('#dsSeed').value, only_unassigned: body.querySelector('#dsOnly').checked});
        A.closeModal(); await loadDs();
        msg(`${r.assigned} imagem(ns) distribuída(s)` + (r.without_group ? ` · ${r.without_group} sem valor de agrupamento (cada uma é um grupo)` : ''), 'ok');
      } catch (e) { body.querySelector('#dsSMsg').textContent = e.message; }
    };
  }
  function publishForm() {
    const v = data.version, l = data.leakage, c = data.counts;
    const body = A.modal('Publicar versão', `
      <div class="small mb-2">Cria a <b>v${Math.max(0, ...ds.versions.map(x => x.number || 0)) + 1}</b> com ${c.total} imagem(ns)
        (${['train', 'val', 'test'].map(k => `${esc(ov.splits[k])} ${c[k]}`).join(', ')}). O manifesto é gravado no MinIO (<code>ai-datasets/datasets/${ds.dataset.id}/v…/manifest.jsonl</code>)
        e <b>nunca mais muda</b>; para alterar, edita a versão de trabalho seguinte.</div>
      ${c.none ? `<div class="alert alert-warning small py-2">${c.none} imagem(ns) sem split: atribui-as ou retira-as antes de publicar.</div>` : ''}
      ${l.blocking ? `<div class="alert alert-danger small py-2">Há fugas de dados entre splits no agrupamento escolhido.
        <div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="dsAccept"><label class="form-check-label" for="dsAccept">publicar mesmo assim (fica registado no manifesto e na auditoria)</label></div></div>` : ''}
      <label class="form-label small mb-0">Notas da versão</label><textarea class="form-control form-control-sm mb-2" id="dsNotes" rows="3" maxlength="2000"></textarea>
      <button class="btn btn-success btn-sm" data-a="go"${c.none ? ' disabled' : ''}><i class="bi bi-lock"></i> Publicar</button> <span class="small text-danger" id="dsPMsg"></span>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const b = ev.target.closest('button'); b.disabled = true;
      try {
        const r = await A.api('ds_publish', {version_id: v.id, notes: body.querySelector('#dsNotes').value, accept_leakage: !!body.querySelector('#dsAccept')?.checked});
        A.closeModal(); ov = await A.api('ds_overview'); filt = {}; page = 0;
        view.v = v.id;   // a versão de trabalho passa a ser a publicada (mesmo id: o endereço não muda)
        await loadDs(); msg(`v${r.number} publicada · ${r.ref}`, 'ok');
      } catch (e) { b.disabled = false; body.querySelector('#dsPMsg').textContent = e.message; }
    };
  }
  function setSplitForm() {
    const body = A.modal('Mudar split', `<div class="small mb-2">Muda o split de <b>${filterDesc()}</b> (${data.total}) desta versão de trabalho.</div>
      <select class="form-select form-select-sm mb-2" id="dsTo2">${Object.entries(ov.splits).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join('')}</select>
      <button class="btn btn-primary btn-sm" data-a="go">Aplicar</button> <span class="small text-danger" id="dsXMsg"></span>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      try { const r = await A.api('ds_split_set', {version_id: data.version.id, filter: filt, to: body.querySelector('#dsTo2').value}); A.closeModal(); await loadDs(); msg(`${r.changed} alterada(s)`, 'ok'); }
      catch (e) { body.querySelector('#dsXMsg').textContent = e.message; }
    };
  }
  function delDsForm() {
    const d = ds.dataset;
    const body = A.modal('Apagar dataset', `<div class="small mb-2">Apaga o dataset <b>${esc(d.name)}</b> e a versão de trabalho. As imagens e as colecções ficam (nada é apagado no MinIO).
      Só é possível enquanto não houver versões publicadas.</div>
      <input class="form-control form-control-sm mb-2" id="dsConf" placeholder="escreve o nome para confirmar">
      <button class="btn btn-danger btn-sm" data-a="go">Apagar</button> <span class="small text-danger" id="dsDMsg"></span>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      try { await A.api('dataset_delete', {id: d.id, confirm: body.querySelector('#dsConf').value}); A.closeModal(); A.go('datasets'); }
      catch (e) { body.querySelector('#dsDMsg').textContent = e.message; }
    };
  }

  // ── eventos ──
  const reloadView = () => view.t === 'coll' ? loadColl() : view.t === 'ds' ? loadDs() : drawList();
  async function onClick(ev) {
    const t = ev.target;
    const od = t.closest('[data-open-ds]'), oc = t.closest('[data-open-coll]');
    if (od) return A.go('datasets', {id: od.dataset.openDs});
    if (oc) return A.go('datasets', {collection: oc.dataset.openColl});
    const pg = t.closest('[data-page]');
    if (pg && !pg.disabled) { page = +pg.dataset.page; return reloadView(); }
    const cp = t.closest('[data-copy]');
    if (cp) { try { await navigator.clipboard.writeText(cp.dataset.copy); msg('referência copiada', 'ok'); } catch (e) { msg(cp.dataset.copy); } return; }
    const b = t.closest('[data-act]');
    if (!b) return;
    const v = data?.version;
    switch (b.dataset.act) {
      case 'newColl': return collForm(null);
      case 'newDs': return dsForm(null);
      case 'editColl': return collForm(data.collection);
      case 'import': return importForm();
      case 'setMeta': return metaForm();
      case 'toDataset': return toDatasetForm();
      case 'clearF': filt = {}; page = 0; return reloadView();
      case 'rmItems':
        if (!confirm(`Retirar ${filterDesc()} (${data.total}) desta colecção?\n\nSó se retiram as referências (os ficheiros no MinIO ficam). As que estão em versões publicadas não se retiram; as das versões de trabalho saem também delas.`)) return;
        try { await post('collection_items_remove', {id: data.collection.id, filter: filt}); filt = {}; page = 0; await loadColl(); } catch (e) {}
        return;
      case 'editDs': return dsForm(ds.dataset);
      case 'delDs': return delDsForm();
      case 'newDraft': case 'draftFrom':
        try { const r = await post('ds_draft_create', {dataset_id: ds.dataset.id, from_version_id: b.dataset.act === 'draftFrom' ? v.id : 0}); view.v = r.id; filt = {}; page = 0; A.go('datasets', {id: ds.dataset.id, v: r.id}); } catch (e) {}
        return;
      case 'addFrom': return addForm();
      case 'autoSplit': return autoSplitForm();
      case 'setSplit': return setSplitForm();
      case 'publish': return publishForm();
      case 'rmMembers':
        if (!confirm(`Retirar ${filterDesc()} (${data.total}) desta versão de trabalho? As imagens continuam nas colecções.`)) return;
        try { await post('ds_members_remove', {version_id: v.id, filter: filt}); filt = {}; page = 0; await loadDs(); } catch (e) {}
        return;
      case 'discard':
        if (!confirm('Descartar a versão de trabalho? As versões publicadas não mudam.')) return;
        try { await post('ds_draft_discard', {version_id: v.id}); view.v = 0; A.go('datasets', {id: ds.dataset.id}); } catch (e) {}
        return;
      case 'verify':
        b.disabled = true;
        try { const r = await A.api('ds_verify', {version_id: v.id}); msg(r.detail, r.ok ? 'ok' : 'err'); } catch (e) { msg(e.message); }
        b.disabled = false;
        return;
    }
  }
  let fTimer = null;
  async function onChange(ev) {
    const t = ev.target;
    if (t.dataset.f) {
      const k = t.dataset.f, val = t.value;
      if (val === '') delete filt[k]; else filt[k] = val === '\u0000' ? '' : k === 'collection_id' ? +val : val;
      page = 0;
      clearTimeout(fTimer); fTimer = setTimeout(reloadView, 50);
      return;
    }
    if (t.dataset.itemSplit) {
      try { await post('ds_split_set', {version_id: data.version.id, filter: {item_ids: [+t.dataset.itemSplit]}, to: t.value}); await loadDs(); } catch (e) {}
    }
  }
  A.register('datasets', {render, destroy() { el = null; ds = null; data = null; }});
})();
