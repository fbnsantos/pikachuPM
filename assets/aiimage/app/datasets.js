// AI Image → Datasets (Dataset Manager): colecções de originais (no ai-raw, endereçados por SHA-256) e datasets lógicos
// com versões de trabalho editáveis e versões publicadas imutáveis (manifesto JSONL no MinIO). Splits treino/validação/
// teste são atributos das referências: nenhuma imagem é copiada. Permissões do projecto (Projects), verificadas no servidor.
// Rotas: #/datasets · #/datasets?collection=5 · #/datasets?id=3&v=12 · #/datasets?list=1[&all=1]
// Contexto de trabalho (core.js): sem parâmetros abre o dataset/versão do contexto; abrir um dataset muda o contexto.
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
    if (!params.list && A.ctx?.dataset_id) { view = {t: 'ds', id: A.ctx.dataset_id, v: A.ctx.version_id || 0}; return loadDs(); }
    view = {t: 'list', all: !!params.all}; drawList();
  }
  const back = `<a href="#/datasets?list=1" class="small"><i class="bi bi-arrow-left"></i> Datasets</a>`;

  // ── vista geral ──
  function drawList() {
    const editable = ov.projects.filter(p => p.can_edit);
    // filtrado pelo projecto do contexto (as opções vêm do PK: os do projecto e os partilhados com ele)
    const cp = A.ctxInfo?.project, inCtx = !view.all && cp ? new Set((A.ctxInfo.options.datasets || []).map(x => x.id)) : null;
    const L = inCtx ? {datasets: ov.datasets.filter(x => inCtx.has(x.id)), collections: ov.collections.filter(c => c.project_id === cp.id)} : ov;
    el.innerHTML = `
      <h4 class="d-flex align-items-center gap-2"><i class="bi bi-collection"></i> Datasets
        <span class="ms-auto d-flex gap-2">${editable.length ? `<button class="btn btn-sm btn-outline-primary" data-act="ioImport"><i class="bi bi-box-arrow-in-down"></i> Importar</button>
          <button class="btn btn-sm btn-outline-primary" data-act="newColl"><i class="bi bi-images"></i> Nova colecção</button>
          <button class="btn btn-sm btn-primary" data-act="newDs"><i class="bi bi-plus-lg"></i> Novo dataset</button>` : ''}</span></h4>
      <div class="ai-meta mb-3">As <b>colecções</b> registam os dados originais de uma aquisição, tal como estão no MinIO (bucket ai-raw, nunca alterados), com a campanha, o local, a data, o vídeo e a sequência.
        Os <b>datasets</b> são selecções lógicas dessas imagens, com ontologia e versões: edita-se uma versão de trabalho e publica-se uma versão imutável, cujo manifesto fica no MinIO.
        A mesma imagem pode entrar em vários datasets e os splits treino/validação/teste não copiam ficheiros.</div>
      ${!ov.projects.length ? `<div class="alert alert-info small">Os datasets pertencem a projectos. Cria ou pede acesso a um projecto na página <a href="#/projects">Projects</a>.</div>` : ''}
      ${cp ? `<div class="small mb-2">${inCtx ? `Do projecto <b>${esc(cp.name)}</b> (contexto) · <a href="#/datasets?list=1&all=1">todos os projectos</a>` : `Todos os projectos · <a href="#/datasets?list=1">só ${esc(cp.name)}</a>`}</div>` : ''}
      <div id="dsMsg" class="small"></div>
      <h6 class="mt-2">Datasets</h6>
      ${L.datasets.length ? `<div class="table-responsive"><table class="table table-sm table-hover align-middle small">
        <thead><tr><th>Dataset</th><th>Projecto</th><th>Modalidade</th><th>Etiquetas</th><th>Proprietário</th><th>Última versão</th><th class="text-end">Imagens</th><th>Actualizado</th></tr></thead>
        <tbody>${L.datasets.map(d => `<tr role="button" data-open-ds="${d.id}">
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
      ${L.collections.length ? `<div class="table-responsive"><table class="table table-sm table-hover align-middle small">
        <thead><tr><th>Colecção</th><th>Projecto</th><th>Modalidade</th><th>Origem</th><th class="text-end">Imagens</th><th class="text-end">Tamanho</th><th>Actualizada</th></tr></thead>
        <tbody>${L.collections.map(c => `<tr role="button" data-open-coll="${c.id}">
          <td><b>${esc(c.name)}</b>${c.description ? `<div class="ai-meta text-truncate" style="max-width:300px">${esc(c.description.split('\n')[0])}</div>` : ''}</td>
          <td>${esc(c.project)}</td><td>${esc(ov.modalities[c.modality] || c.modality)}</td><td class="ai-meta">${esc(c.provenance.source || '')}</td>
          <td class="text-end">${c.items}</td><td class="text-end">${fmtB(c.bytes)}</td><td class="ai-meta">${esc(A.ago(c.updated_at))}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="ai-meta">Ainda não há colecções. Usa "Importar" (pasta de um servidor, MinIO, S3, ZIP/TAR ou Git, com ou sem anotações) ou envia os originais para o ai-raw (<code>pk_aiimage_worker store ingest</code>) e regista-os numa colecção.</div>'}
      <div id="dsIo" class="mt-3"></div>`;
    loadIo({projects: editable.map(p => p.id)});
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
        ${opts.split ? '<th>Split</th>' : ''}${opts.cov ? '<th title="Cobertura das anotações neste dataset">Cobertura</th>' : ''}${opts.usage ? '<th title="Datasets em que está">Uso</th>' : ''}</tr></thead>
      <tbody>${items.map(i => `<tr><td class="text-truncate" style="max-width:260px" title="${esc(i.name)}">${esc(i.name || '—')}</td>${opts.coll ? `<td>${esc(i.collection)}</td>` : ''}
        ${GF.map(k => `<td>${i[k] == null ? '<span class="ai-meta">—</span>' : esc(i[k])}</td>`).join('')}<td>${i.frame ?? ''}</td>
        <td><code title="${esc(i.sha256)}">${short(i.sha256)}</code></td><td class="text-end">${fmtB(i.size)}</td>
        ${opts.split ? `<td>${opts.edit ? `<select class="form-select form-select-sm py-0" style="width:auto" data-item-split="${i.id}">${Object.entries(ov.splits).map(([k, l]) => `<option value="${k}"${i.split === k ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select>` : splitBadge(i.split)}</td>` : ''}
        ${opts.cov ? `<td data-cov="${esc(i.sha256)}"><span class="ai-meta">…</span></td>` : ''}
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
          <button class="btn btn-sm btn-primary" data-act="import"><i class="bi bi-box-arrow-in-down"></i> Importar originais</button>` : ''}${c.can_delete ? ' <button class="btn btn-sm btn-outline-danger" data-act="delColl"><i class="bi bi-trash"></i> Apagar colecção</button>' : ''}</span></h4>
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
    A.ctxFollow({dataset_id: view.id, version_id: view.v || null});   // o contexto acompanha o dataset aberto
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
        <span class="ms-auto d-flex gap-2">${!d.via && dcan('edit_refs') && dcan('run') ? '<button class="btn btn-sm btn-outline-primary" data-act="ioImport"><i class="bi bi-box-arrow-in-down"></i> Importar</button>' : ''}
          ${dcan('edit_refs') ? '<button class="btn btn-sm btn-outline-secondary" data-act="editDs"><i class="bi bi-pencil"></i> Editar</button>' : ''}
          ${dcan('edit_meta') && !ds.versions.some(x => x.status === 'published') ? '<button class="btn btn-sm btn-outline-danger" data-act="delDs"><i class="bi bi-trash"></i></button>' : ''}</span></h4>
      <div class="ai-meta mb-1">Projecto <b>${esc(d.project)}</b> · ${esc(ov.modalities[d.modality] || d.modality)} · proprietário ${esc(d.owner)}
        ${d.shared_with.length ? ` · partilhado com ${d.shared_with.map(esc).join(', ')}` : ''}</div>
      ${d.tags.length ? `<div class="mb-1">${d.tags.map(t => `<span class="badge bg-light text-dark border me-1">${esc(t)}</span>`).join('')}</div>` : ''}
      ${d.description ? `<div class="small mb-1" style="white-space:pre-wrap">${esc(d.description)}</div>` : ''}${prov ? `<div class="small mb-1">${prov}</div>` : ''}
      <div class="small mb-2"><span class="ai-meta">Ontologia:</span> ${ont.length ? ont.map(c => `<span class="badge border text-dark me-1" style="background:${c.color ? esc(c.color) + '22' : 'transparent'}">
        ${c.color ? `<i class="bi bi-circle-fill" style="color:${esc(c.color)}"></i> ` : ''}${c.id}: ${esc(c.name)}${c.parent != null ? ` <span class="ai-meta">⊂ ${esc(ont.find(p => p.id === c.parent)?.name || c.parent)}</span>` : ''}</span>`).join('') : '<span class="ai-meta">sem classes</span>'}</div>
      <div class="small mb-2"><a href="#/ontologies?dataset=${d.id}"><i class="bi bi-diagram-2"></i> hierarquia, aliases, sinónimos, atributos e correspondências</a></div>
      ${d.aggregate ? '<div id="dsAgg" class="mb-3"><div class="ai-meta">A carregar as origens…</div></div>' : ''}
      <ul class="nav nav-tabs small">${ds.versions.map(x => `<li class="nav-item"><a class="nav-link${x.id === view.v ? ' active' : ''}" href="#/datasets?id=${d.id}&v=${x.id}">
        ${x.status === 'draft' ? '<i class="bi bi-pencil-square"></i> trabalho' : `<i class="bi bi-lock"></i> v${x.number}`}</a></li>`).join('')}
        ${!hasDraft && dcan('edit_refs') ? '<li class="nav-item ms-2"><button class="btn btn-sm btn-link" data-act="newDraft"><i class="bi bi-plus"></i> versão de trabalho</button></li>' : ''}</ul>
      <div class="pt-2">${v ? versionPanel(v, draft, ed) : '<div class="ai-meta">Sem versões.</div>'}</div>
      <div id="dsCov" class="mt-2"></div>
      <div id="dsIo" class="mt-3"></div>`;
    loadIo({dataset_id: d.id});
    if (d.aggregate) loadAgg();
    if (data?.items?.length && !d.aggregate) loadCovBadges();
  }
  // ── cobertura das anotações: o que se sabe de cada imagem (não anotada ≠ sem objectos) ──
  const COVB = {unlabeled: ['light text-dark border', 'não anotada'], partial: ['warning text-dark', 'parcial'], complete: ['success', 'completa'], empty: ['secondary', 'sem objectos']};
  async function loadCovBadges() {
    const shas = data.items.map(i => i.sha256);
    let r;
    try { r = await A.api('cov_items', null, {dataset_id: ds.dataset.id, images: shas.join(',')}); } catch (e) { return; }
    el?.querySelectorAll('[data-cov]').forEach(td => {
      const c = r.items[td.dataset.cov];
      if (!c) return;
      const b = COVB[c.status] || COVB.unlabeled;
      td.innerHTML = `<span class="badge bg-${b[0]}" title="${c.explicit ? 'marcada por uma pessoa ou numa importação exaustiva' : 'implícita: só se sabe que há anotações'}">${b[1]}${c.explicit || c.status === 'unlabeled' ? '' : ' ?'}</span>`
        + (c.absent ? ` <span class="ai-meta" title="classes verificadas ausentes">−${c.absent}</span>` : '');
    });
  }
  async function covSummary() {
    const box = el.querySelector('#dsCov');
    box.innerHTML = '<div class="ai-meta">A calcular…</div>';
    let s;
    try { s = await A.api('cov_summary', null, {version_id: data.version.id}); } catch (e) { box.innerHTML = `<div class="text-danger small">${esc(e.message)}</div>`; return; }
    const K = ['complete', 'partial', 'absent', 'not_annotated', 'conflict'];
    const im = s.images;
    box.innerHTML = `<div class="card card-body py-2 small"><b class="mb-1">Cobertura das anotações${s.aggregate ? ' (lida das origens pelas correspondências aceites)' : ''}</b>
      <div class="mb-1">${im.total} imagem(ns): <b>${im.known}</b> com todas as classes completas ou verificadas ausentes · ${im.unlabeled} sem nenhuma anotação nem verificação
        · ${im.with_unknown} com objectos de classe desconhecida · ${im.with_conflict} com conflitos${s.aggregate ? ` · ${im.multi_source} em várias origens` : ''}</div>
      <div class="ai-meta mb-1">Uma imagem sem anotações <b>não</b> é uma imagem sem objectos: só conta como negativa para uma classe quando alguém a verificou ("ausente").
        Na exportação: <b>strict</b> leva ${s.export_preview.strict}, <b>annotated</b> ${s.export_preview.annotated}, <b>all</b> ${s.export_preview.all}.</div>
      <table class="table table-sm mb-0"><thead><tr><th>Classe</th>${K.map(k => `<th class="text-end">${esc(s.states[k])}</th>`).join('')}</tr></thead>
        <tbody>${s.classes.map(c => `<tr><td>${esc(c.name)}${c.role !== 'object' ? ` <span class="ai-meta">(${esc(c.role)})</span>` : ''}</td>${K.map(k => `<td class="text-end${k === 'conflict' && c.states[k] ? ' text-danger fw-bold' : ''}">${c.states[k] || '<span class="ai-meta">0</span>'}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
  }
  function covForm() {
    const ont = (ds.dataset.ontology.classes || []).filter(c => (c.role || 'object') === 'object');
    const n = data.total;
    const body = A.modal('Marcar cobertura das anotações', `
      <div class="small mb-2">Para ${esc(filterDesc())} (<b>${n}</b>) — declara o que foi verificado. Isto distingue "ninguém anotou" de "não há": só uma classe marcada
        <b>ausente</b> (ou uma imagem <b>sem objectos</b>) conta como negativa. O servidor recusa contradições (ex.: "sem objectos" numa imagem com anotações).</div>
      <select class="form-select form-select-sm mb-2" id="cfS">${Object.entries({partial: 'anotação parcial (indica as classes abaixo)', complete: 'anotação completa (todas as ocorrências de todas as classes)',
        empty: 'verificada sem objectos', unlabeled: 'não anotada (repor)'}).map(([k, l]) => `<option value="${k}">${l}</option>`).join('')}</select>
      <div id="cfC"><table class="table table-sm small mb-2"><thead><tr><th>Classe</th><th>completa</th><th>ausente</th><th>parcial</th><th>por saber</th></tr></thead>
        <tbody>${ont.map(c => `<tr><td>${esc(c.name)}</td>${['complete', 'absent', 'partial', ''].map(k => `<td><input type="radio" name="cf${c.id}" value="${k}"${k === '' ? ' checked' : ''}></td>`).join('')}</tr>`).join('')}</tbody></table></div>
      <div class="small mb-2">Tipos verificados: ${['bbox', 'polygon', 'mask', 'keypoints', 'classification'].map(t => `<label class="me-2"><input type="checkbox" data-ty="${t}"> ${t}</label>`).join('')}
        <span class="ai-meta">(nenhum = todos)</span></div>
      <input class="form-control form-control-sm mb-2" id="cfN" maxlength="300" placeholder="nota (opcional)">
      <button class="btn btn-primary btn-sm" data-a="go">Marcar ${n} imagem(ns)</button> <span class="small" id="cfM"></span>`);
    const sync = () => { body.querySelector('#cfC').classList.toggle('d-none', ['empty', 'unlabeled'].includes(body.querySelector('#cfS').value)); };
    body.querySelector('#cfS').onchange = sync;
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const st = body.querySelector('#cfS').value, cov = {status: st, complete: [], absent: [], partial: []};
      if (!['empty', 'unlabeled'].includes(st)) ont.forEach(c => { const v = body.querySelector(`[name="cf${c.id}"]:checked`)?.value; if (v) cov[v].push(c.id); });
      const ty = [...body.querySelectorAll('[data-ty]')].filter(i => i.checked).map(i => i.dataset.ty);
      if (ty.length) cov.types = ty;
      if (body.querySelector('#cfN').value.trim()) cov.note = body.querySelector('#cfN').value.trim();
      const out = body.querySelector('#cfM');
      try {
        const r = await A.api('cov_set', {dataset_id: ds.dataset.id, version_id: data.version.id, filter: filt, coverage: cov});
        out.className = r.refused_total ? 'small text-warning' : 'small text-success';
        out.innerHTML = `${r.set} marcada(s), ${r.unchanged} sem alterações${r.refused_total ? `, <b>${r.refused_total} recusada(s)</b>: ${r.refused.slice(0, 5).map(x => esc(x.why)).join('; ')}` : ''}`;
        loadCovBadges();
      } catch (e) { out.className = 'small text-danger'; out.textContent = e.message; }
    };
  }
  // ── dataset agregado: origens e correspondências ──
  let agg = null;
  async function loadAgg() {
    const box = el.querySelector('#dsAgg');
    try { agg = await A.api('agg_get', null, {dataset_id: ds.dataset.id, version_id: view.v}); } catch (e) { box.innerHTML = `<div class="text-danger small">${esc(e.message)}</div>`; return; }
    const ed = agg.can_edit;
    box.innerHTML = `<div class="card card-body py-2 small"><div class="d-flex align-items-center mb-1"><b><i class="bi bi-intersect"></i> Dataset agregado</b>
        <span class="ai-meta ms-2">imagens por referência às origens (sem cópias); anotações lidas das origens pelas correspondências aceites — as originais não mudam</span>
        ${ed ? '<button class="btn btn-sm btn-outline-primary ms-auto" data-act="aggAdd"><i class="bi bi-plus"></i> Acrescentar origem</button>' : ''}</div>
      ${agg.snapshot ? `<div class="ai-meta mb-1">Versão publicada: origens, correspondências e anotações como estavam em ${esc(agg.snapshot.as_of)}${agg.snapshot.conflicts_accepted ? ' · <span class="text-danger">publicada com conflitos aceites</span>' : ''}.</div>` : ''}
      ${agg.adopted ? `<div class="ai-meta mb-1">Ontologia: <a href="#/ontologies?id=${agg.adopted.ontology_id}">${esc(agg.adopted.name)}</a> r${agg.adopted.revision}</div>` : ''}
      ${agg.sources.length ? `<table class="table table-sm align-middle mb-1"><thead><tr><th>Origem</th><th>Versões</th><th class="text-end">Imagens</th><th>Anotações</th><th>Correspondência</th>${ed ? '<th></th>' : ''}</tr></thead>
        <tbody>${agg.sources.map(s => `<tr><td>${s.kind === 'collection' ? `<i class="bi bi-images"></i> ${esc(s.name)} <span class="ai-meta">colecção, sem anotações</span>` : `<a href="#/datasets?id=${s.dataset_id}">${esc(s.name)}</a>`}</td>
          <td>${s.versions ? s.versions.map(x => 'v' + x).join(', ') : ''}</td><td class="text-end">${s.images}</td>
          <td>${s.annotation_types ? Object.entries(s.annotation_types).map(([k, x]) => `${esc(k)} ${x}`).join(', ') || '<span class="ai-meta">nenhuma</span>' : ''}</td>
          <td>${s.kind === 'collection' ? '' : s.mapping ? `<a href="#/ontologies?map=${s.mapping.id}">${s.mapping.stats.accepted} aceites</a>${s.pending_classes ? ` · <span class="text-warning">${s.pending_classes} por decidir (ficam desconhecidas)</span>` : ''}${s.errors ? ` · <span class="text-danger">${s.errors} conflito(s)</span>` : ''}`
            : `<span class="text-warning">sem correspondência — tudo como classe desconhecida</span>${agg.can_map ? ` <button class="btn btn-sm btn-link p-0" data-act="aggMap" data-id="${s.dataset_id}">criar</button>` : ''}`}</td>
          ${ed ? `<td><button class="btn btn-sm btn-link text-danger p-0" data-act="aggRm" data-src="${s.kind === 'collection' ? 'c' + s.collection_id : 'd' + s.dataset_id}" title="Retirar a origem desta versão de trabalho"><i class="bi bi-x-lg"></i></button></td>` : ''}</tr>`).join('')}</tbody></table>
        ${agg.multi_source_images ? `<div class="ai-meta">${agg.multi_source_images} imagem(ns) em mais de uma origem: uma só entrada; as anotações de todas as origens juntam-se.</div>` : ''}`
        : '<div class="ai-meta">Sem origens. Acrescenta versões publicadas de datasets ou colecções.</div>'}</div>`;
  }
  async function aggAddForm() {
    const dss = ov.datasets.filter(x => x.id !== ds.dataset.id && x.latest && !x.aggregate);
    const body = A.modal('Acrescentar origem ao agregado', `
      <div class="small mb-2">As imagens entram por referência (uma por SHA-256, mesmo que venham de várias origens). Uma origem dataset tem de ser uma versão <b>publicada</b> (imutável);
        uma colecção traz imagens sem anotação (ficam "não anotadas", não negativas).</div>
      <div class="row g-2"><div class="col-12"><select class="form-select form-select-sm" id="agS">${dss.map(x => `<option value="d${x.id}">${esc(x.name)} (dataset, ${esc(x.project)})</option>`).join('')}
        ${ov.collections.map(c => `<option value="c${c.id}">${esc(c.name)} (colecção)</option>`).join('')}</select></div>
        <div class="col-md-6" id="agVw"><label class="form-label small mb-0">Versão</label><select class="form-select form-select-sm" id="agV"></select></div>
        <div class="col-md-6"><label class="form-label small mb-0">Split no agregado</label><select class="form-select form-select-sm" id="agSp"><option value="keep">manter o da origem</option>
          ${Object.entries(ov.splits).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join('')}</select></div>
        <div class="col-12"><button class="btn btn-primary btn-sm" data-a="go">Acrescentar</button> <span class="small" id="agM"></span></div></div>`);
    const sel = body.querySelector('#agS'), vs = body.querySelector('#agV');
    const sync = async () => {
      const v = sel.value;
      body.querySelector('#agVw').classList.toggle('d-none', v[0] !== 'd');
      if (v[0] !== 'd') return;
      vs.innerHTML = '<option>…</option>';
      try { const g = await A.api('dataset_get', null, {id: +v.slice(1)}); vs.innerHTML = g.versions.filter(x => x.status === 'published').map(x => `<option value="${x.id}">v${x.number}</option>`).join(''); }
      catch (e) { vs.innerHTML = ''; }
    };
    sel.onchange = sync; sync();
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const v = sel.value, out = body.querySelector('#agM'), split = body.querySelector('#agSp').value;
      const req = v[0] === 'd' ? {source_version_id: +vs.value} : {collection_id: +v.slice(1), split: split === 'keep' ? 'none' : split};
      try {
        const r = await A.api('agg_source_add', Object.assign({dataset_id: ds.dataset.id, split}, req));
        A.closeModal(); await loadDs();
        msg(`${r.added} imagem(ns) nova(s), ${r.already} já no agregado` + (v[0] === 'd' && !r.mapping_id ? ' · falta a correspondência das classes (pede a um gestor)' : ''), 'ok');
      } catch (e) { out.className = 'small text-danger'; out.textContent = e.message; }
    };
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
    const covBtn = `<button class="btn btn-sm btn-outline-secondary" data-act="covSum" title="Por classe: completa, parcial, verificada ausente, não anotada, em conflito"><i class="bi bi-ui-checks-grid"></i> Cobertura</button>
        ${!ds.dataset.aggregate && dcan('annotate') && !ds.dataset.via && data.total ? `<button class="btn btn-sm btn-outline-secondary" data-act="covSet"><i class="bi bi-check2-square"></i> Marcar cobertura</button>` : ''}`;
    // fluxo de anotação e revisão (Tasks & Review): progresso e qualidade do dataset; as tarefas criam-se no Data Explorer
    const wfBtn = ds.dataset.aggregate ? '' : `<button class="btn btn-sm btn-outline-secondary" data-act="wfMetrics" title="Progresso da anotação e da revisão, qualidade, propostas automáticas"><i class="bi bi-speedometer2"></i> Progresso e qualidade</button>
        <a class="btn btn-sm btn-outline-secondary" href="#/tasks" title="Tarefas de anotação e revisão deste dataset"><i class="bi bi-kanban"></i> Tarefas</a>`;
    const acts = draft ? (ed ? `${ds.dataset.aggregate ? '' : '<button class="btn btn-sm btn-outline-primary" data-act="addFrom"><i class="bi bi-plus"></i> Acrescentar imagens</button>'}
        <button class="btn btn-sm btn-outline-primary" data-act="autoSplit"><i class="bi bi-diagram-3"></i> Divisão automática</button>
        ${data.total ? `<button class="btn btn-sm btn-outline-secondary" data-act="setSplit"><i class="bi bi-arrow-left-right"></i> Mudar split</button>
        <button class="btn btn-sm btn-outline-danger" data-act="rmMembers"><i class="bi bi-x-lg"></i> Retirar</button>` : ''}
        ${dcan('publish') ? `<button class="btn btn-sm btn-success" data-act="publish"${data.counts.total ? '' : ' disabled'}><i class="bi bi-lock"></i> Publicar</button>` : '<span class="ai-meta">publicar: pede a um gestor do projecto</span>'}
        <button class="btn btn-sm btn-outline-secondary" data-act="discard" title="Descartar a versão de trabalho"><i class="bi bi-trash"></i></button>` : '') + covBtn + wfBtn
      : `<button class="btn btn-sm btn-outline-primary" data-act="ioExport"><i class="bi bi-box-arrow-up"></i> Exportar</button>
        <a class="btn btn-sm btn-outline-secondary" href="api/aiimage.php?action=ds_manifest&version_id=${v.id}"><i class="bi bi-download"></i> Manifesto</a>
        <button class="btn btn-sm btn-outline-secondary" data-act="verify"><i class="bi bi-patch-check"></i> Verificar</button>
        ${!ds.versions.some(x => x.status === 'draft') && dcan('edit_refs') ? `<button class="btn btn-sm btn-outline-primary" data-act="draftFrom"><i class="bi bi-pencil-square"></i> Nova versão de trabalho a partir desta</button>` : ''}${covBtn}${wfBtn}`;
    return `${head}${countsBar(data.counts)}<div class="mt-2">${leakBox(data.leakage, v)}</div>
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2">${acts}<span id="dsMsg" class="small"></span></div>
      ${filterBar(data.facets, true, data.collections)}
      <div class="d-flex align-items-center mb-1"><b class="small">${data.total} imagem(ns)${Object.keys(filt).length ? ' no filtro' : ''}</b><span class="ms-auto">${pager(data.total)}</span></div>
      ${data.items.length ? itemRows(data.items, {split: true, coll: data.collections.length > 1, edit: ed, cov: !ds.dataset.aggregate}) : `<div class="ai-meta">${draft ? 'Sem imagens. Usa "Acrescentar imagens" (de uma colecção ou de uma versão publicada) ou, numa colecção, "Acrescentar a um dataset".' : 'Sem imagens.'}</div>`}`;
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
          <div class="ai-meta">os ids são os índices das classes nas anotações; não os mudes depois de anotar. Hierarquia, aliases, sinónimos, atributos e relações: página <a href="#/ontologies${d ? '?dataset=' + d.id : ''}">Ontologies</a> (mantêm-se ao guardar aqui)</div></div>
        <div class="col-12 small fw-semibold mt-1">Proveniência</div>
        ${Object.entries(ov.provenance_fields).map(([k, l]) => `<div class="${k === 'notes' || k === 'citation' ? 'col-12' : 'col-md-6'}"><label class="form-label small mb-0">${esc(l)}</label>
          <input class="form-control form-control-sm" data-prov="${k}" value="${esc(pv[k] || '')}"></div>`).join('')}
        <div class="col-12 d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" data-a="save">${d ? 'Guardar' : 'Criar'}</button><span class="small text-danger" id="dsFMsg"></span></div>
      </form>`);
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="save"]')) return;
      const f = body.querySelector('#dsF'), provenance = {};
      body.querySelectorAll('[data-prov]').forEach(i => { if (i.value.trim()) provenance[i.dataset.prov] = i.value; });
      const oldC = Object.fromEntries((d?.ontology?.classes || []).map(c => [c.id, c]));
      const classes = f.ontology.value.split('\n').map(l => l.trim()).filter(Boolean).map(l => {
        const p = l.split(';').map(s => s.trim());
        if (p.length === 1) return {name: p[0]};
        const c = {name: p[1]};
        if (p[0] !== '') c.id = /^\d+$/.test(p[0]) ? +p[0] : p[0];
        if (p[2]) c.color = p[2];
        if (p[3] !== undefined && p[3] !== '') c.parent = /^\d+$/.test(p[3]) ? +p[3] : p[3];
        const o = oldC[c.id];   // aliases, sinónimos, atributos, papel e descrição editam-se na página Ontologies: mantêm-se
        if (o) ['aliases', 'synonyms', 'attributes', 'role', 'description'].forEach(k => { if (o[k] !== undefined) c[k] = o[k]; });
        return c;
      });
      const ids = new Set(classes.map(c => c.id));
      const relations = (d?.ontology?.relations || []).filter(r => ids.has(r.from) && ids.has(r.to));
      try {
        const r = await A.api('dataset_save', Object.assign({id: d?.id || 0, project_id: d ? 0 : +f.project_id.value, name: f.name.value, modality: f.modality.value,
          tags: f.tags.value, description: f.description.value, provenance, ontology: relations.length ? {classes, relations} : {classes}}, f.owner_id ? {owner_id: +f.owner_id.value} : {}));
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
      ${ds.dataset.aggregate ? `<div class="alert alert-info small py-2">Agregado: o manifesto regista as origens, as versões e as correspondências usadas; a versão publicada lê as anotações como estão agora.
        Se houver conflitos de correspondência por resolver a publicação é recusada.
        <div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="dsAcceptC"><label class="form-check-label" for="dsAcceptC">publicar mesmo com conflitos (as classes em conflito ficam como desconhecidas; fica registado)</label></div></div>` : ''}
      ${ds.dataset.aggregate ? '' : '<div class="border rounded p-2 mb-2" id="dsWfR"><span class="ai-meta">A verificar a revisão…</span></div>'}
      <label class="form-label small mb-0">Notas da versão</label><textarea class="form-control form-control-sm mb-2" id="dsNotes" rows="3" maxlength="2000"></textarea>
      <button class="btn btn-success btn-sm" data-a="go"${c.none ? ' disabled' : ''}><i class="bi bi-lock"></i> Publicar</button> <span class="small text-danger" id="dsPMsg"></span>`, 'sm');
    // revisão antes de publicar (Tasks & Review): tarefas abertas aprovadas e nenhuma proposta automática por decidir; sem isso só com confirmação explícita
    let wfOn = false;
    if (!ds.dataset.aggregate) A.wf().then(WF => WF.readiness(body.querySelector('#dsWfR'), v.id)).then(r => {
      const box = body.querySelector('#dsWfR');
      if (!box || !r) return;
      wfOn = true;
      if (!r.ready) {
        box.insertAdjacentHTML('beforeend', `<div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="dsOverride"><label class="form-check-label small" for="dsOverride">publicar mesmo sem a revisão completa (fica registado no manifesto e na auditoria)</label></div>`);
        const go = body.querySelector('[data-a="go"]');
        if (go) go.disabled = true;
        body.querySelector('#dsOverride').onchange = e => { go.disabled = !e.target.checked || !!c.none; };
      }
    }).catch(() => { const box = body.querySelector('#dsWfR'); if (box) box.innerHTML = '<span class="ai-meta">Revisão indisponível.</span>'; });
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const b = ev.target.closest('button'); b.disabled = true;
      try {
        const r = await A.api(wfOn ? 'wf_publish' : 'ds_publish', {version_id: v.id, notes: body.querySelector('#dsNotes').value, accept_leakage: !!body.querySelector('#dsAccept')?.checked, accept_conflicts: !!body.querySelector('#dsAcceptC')?.checked,
                                                                    override: !!body.querySelector('#dsOverride')?.checked});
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
  async function delCollForm() {
    const c = data.collection;
    let u;
    try { u = await A.api('collection_delete', {id: c.id, check: true}); } catch (e) { return msg(e.message); }
    const body = A.modal('Apagar colecção', u.blocks.length ? `<div class="small">A colecção <b>${esc(c.name)}</b> não se pode apagar:</div><ul class="small mb-0" id="dsBlk">${u.blocks.map(b => `<li>${esc(b)}</li>`).join('')}</ul>`
      : `<div class="small mb-2">Apaga a colecção <b>${esc(c.name)}</b> e a lista das suas ${u.items} imagens. Os ficheiros no MinIO e as anotações já gravadas ficam.</div>
      ${u.drafts.length ? `<div class="alert alert-warning small py-2" id="dsDrf">As imagens saem também das versões de trabalho de ${u.drafts.map(d => `<b>${esc(d.name)}</b> (${d.items})`).join(', ')}, e perde-se o split que lá tinham.</div>` : ''}
      <input class="form-control form-control-sm mb-2" id="dsConf" placeholder="escreve o nome para confirmar" autocomplete="off">
      <button class="btn btn-danger btn-sm" data-a="go">Apagar</button> <span class="small text-danger" id="dsDMsg"></span>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      try { await A.api('collection_delete', {id: c.id, confirm: body.querySelector('#dsConf').value}); A.closeModal(); A.go('datasets', {list: 1}); }
      catch (e) { body.querySelector('#dsDMsg').textContent = e.message; }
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
      try { await A.api('dataset_delete', {id: d.id, confirm: body.querySelector('#dsConf').value}); A.closeModal(); A.go('datasets', {list: 1}); }
      catch (e) { body.querySelector('#dsDMsg').textContent = e.message; }
    };
  }

  // ── eventos ──

  // ── importar / exportar (tarefas pkio.ds_import / pkio.ds_export no Job Manager) ──
  const JOB_ST = {queued: ['secondary', 'em fila'], assigned: ['info text-dark', 'atribuída'], running: ['primary', 'a correr'], completed: ['success', 'concluída'],
                  failed: ['danger', 'falhou'], cancelled: ['secondary', 'cancelada'], interrupted: ['warning text-dark', 'interrompida']};
  const FMT = {auto: 'reconhecer', coco: 'COCO', yolo: 'YOLO', voc: 'Pascal VOC', labelme: 'LabelMe', images: 'só imagens', pk: 'formato interno'};
  const SRC = {path: 'pasta do servidor', minio: 'MinIO', s3: 'ligação S3', archive: 'ZIP/TAR', git: 'Git'};
  const PCODE = {manifest_missing: 'em falta (manifesto)', manifest_mismatch: 'diferente do manifesto', manifest_unreadable: 'manifesto ilegível', unsafe_member: 'caminho inseguro', download_failed: 'falha a ler do S3', duplicate: 'duplicado', invalid_image: 'ficheiro inválido', missing_image: 'imagem em falta', orphan_annotation: 'anotação sem imagem', orphan_label: 'etiquetas sem imagem',
                 unknown_class: 'classe desconhecida', class_unnamed: 'classe sem nome', class_conflict: 'classe com dois nomes', class_name: 'nome de classe inválido', duplicate_ann_id: 'anotação repetida',
                 bad_geometry: 'geometria inválida', bad_line: 'linha inválida', invalid_annotation: 'anotação inválida', clipped: 'encostada à margem', dims_mismatch: 'dimensões diferentes',
                 exif_rotated: 'rodada pelo EXIF', unsupported_shape: 'forma não suportada', obb_not_rect: 'caixa orientada irregular', parse_error: 'ficheiro ilegível', too_large: 'ficheiro grande demais',
                 bad_class: 'categoria inválida', bad_image_entry: 'imagem mal descrita', unsafe_member: 'entrada insegura no arquivo', lfs_pointer: 'Git LFS por transferir', lfs_failed: 'Git LFS falhou',
                 download_failed: 'falha a ler do S3', no_annotations: 'sem anotações'};
  const servers = plugin => (A.data?.servers || []).filter(s => s.paired && (s.runtime?.plugins || []).some(p => p.id === plugin));
  const srcTxt = x => x?.path || x?.ref || x?.url || (x?.connection ? `${x.connection} ${x.bucket || ''}/${x.prefix || ''}` : '');
  let ioTimer = null, ioWhere = null;
  async function loadIo(where) {
    ioWhere = where;
    clearTimeout(ioTimer);
    const box = el?.querySelector('#dsIo');
    if (!box) return;
    let items = [];
    try {
      if (where.dataset_id) items = (await A.api('io_list', null, {dataset_id: where.dataset_id})).items;
      else for (const pid of where.projects) items = items.concat((await A.api('io_list', null, {project_id: pid})).items);
    } catch (e) { box.innerHTML = `<div class="small text-danger">${esc(e.message)}</div>`; return; }
    if (!where.dataset_id) items = items.filter(x => x.kind === 'import' && x.status !== 'applied').slice(0, 30);
    if (!el || ioWhere !== where) return;
    if (!items.length) { box.innerHTML = ''; return; }
    box.innerHTML = `<h6>${where.dataset_id ? 'Importações e exportações' : 'Importações por aplicar'}</h6>
      <div class="table-responsive"><table class="table table-sm align-middle small"><thead><tr><th></th><th>Formato</th><th>Origem / destino</th><th>Tarefa</th><th>Resultado</th><th>Por</th><th></th></tr></thead>
      <tbody>${items.map(ioRowHtml).join('')}</tbody></table></div>`;
    if (items.some(x => x.job && ['queued', 'assigned', 'running'].includes(x.job.status))) ioTimer = setTimeout(() => el && ioWhere === where && loadIo(where), 5000);
  }
  function ioRowHtml(x) {
    const [cls, lab] = JOB_ST[x.job?.status] || ['secondary', x.job?.status || '?'];
    const pr = x.job?.progress, s = x.summary;
    const src = x.kind === 'import'
      ? `${esc(SRC[x.source?.kind] || x.source?.kind)} <span class="ai-meta font-monospace">${esc(srcTxt(x.source))}</span> → ${esc(x.collection_name || ('colecção ' + (x.collection_id || '')))}`
      : `v${esc(x.source?.version)} · anotações ${esc((x.source?.statuses || []).map(k => ({pending: 'por rever', validated: 'validadas', rejected: 'rejeitadas'})[k] || k).join(', '))}`;
    let res = '';
    if (x.kind === 'import' && s) res = `${s.images} imagens · ${s.annotations} anotações${s.errors ? ` · <span class="text-danger">${s.errors} erro(s)</span>` : ''}${s.warnings ? ` · ${s.warnings} aviso(s)` : ''}`;
    if (x.kind === 'export' && x.result?.file) res = `${x.result.images} imagens · ${x.result.annotations} anotações · ${fmtB(x.result.size)}`;
    const big = (x.result?.size || 0) > 256 * 1048576;
    const act = x.kind === 'import'
      ? (x.job?.status === 'completed' ? `<button class="btn btn-sm ${x.status === 'applied' ? 'btn-outline-secondary' : 'btn-primary'}" data-act="ioReport" data-id="${x.id}">${x.status === 'applied' ? 'Relatório' : x.status === 'applying' ? 'Continuar' : 'Relatório e aplicar'}</button>` : '')
      : (x.output ? (!big ? `<a class="btn btn-sm btn-outline-primary" href="api/aiimage.php?action=io_download&id=${x.id}"><i class="bi bi-download"></i> ${esc(x.result.file)}</a>`
                          : `<code title="Ficheiro grande: transfere-o num servidor com o agente">pk_aiimage_worker.py store get ${esc(x.output)} .</code>`) : '');
    return `<tr><td><i class="bi bi-${x.kind === 'import' ? 'box-arrow-in-down' : 'box-arrow-up'}" title="${x.kind === 'import' ? 'importação' : 'exportação'}"></i></td>
      <td>${esc(FMT[x.format] || x.format)}${s?.format && x.format === 'auto' ? ` → ${esc(FMT[s.format] || s.format)}` : ''}</td><td>${src}</td>
      <td><span class="badge bg-${cls}">${esc(lab)}</span>${pr?.msg && x.job?.status === 'running' ? ` <span class="ai-meta">${esc(pr.msg)}</span>` : ''}${x.job?.error ? `<div class="text-danger">${esc(x.job.error)}</div>` : ''}
        <a class="ai-meta ms-1" href="#/jobs" title="Tarefa ${esc(x.job_uuid)} no Job Manager">${esc(x.job_uuid.slice(0, 8))}</a></td>
      <td>${res}${x.status === 'applied' ? ' <span class="badge bg-success">aplicada</span>' : ''}</td><td class="ai-meta">${esc(x.created_by)} ${esc(A.ago(x.created_at))}</td><td class="text-end">${act}</td></tr>`;
  }
  async function ioImportForm() {
    const projects = ov.projects.filter(p => p.can_edit && p.status === 'active');
    const curDs = view.t === 'ds' ? ds.dataset : null;
    let conns = [];
    try { const r = await fetch('api/s3.php?action=list', {credentials: 'same-origin'}); if (r.ok) conns = (await r.json()).connections || []; } catch (e) {}
    const srv = servers('pkio.ds_import');
    const body = A.modal('Importar dataset', `
      <div class="small mb-2">Corre como tarefa do Job Manager num servidor emparelhado (pacote <b>pkio</b>). Os originais vão para o <b>ai-raw</b> (nunca alterados; duplicados enviados uma vez)
        e o relatório mostra duplicados, ficheiros inválidos e anotações inconsistentes. <b>Nada muda no dataset até carregares em Aplicar</b>, e as classes da origem nunca são alteradas sozinhas.</div>
      ${srv.length ? '' : '<div class="alert alert-warning small py-1">Nenhum servidor tem o pacote <b>pkio</b> instalado: a tarefa fica em fila até um ter (Agent Updates → Pacotes).</div>'}
      <form id="ioF" class="row g-2" onsubmit="return false">
        ${curDs ? `<input type="hidden" name="project_id" value="${curDs.project_id}">` : `<div class="col-md-6"><label class="form-label small mb-0">Projecto</label><select class="form-select form-select-sm" name="project_id">${projects.map(p => `<option value="${p.id}">${esc(p.name)}</option>`).join('')}</select></div>`}
        <div class="col-md-6"><label class="form-label small mb-0">Dataset que recebe as anotações</label><select class="form-select form-select-sm" name="dataset_id">
          <option value="">— nenhum (só os originais numa colecção)</option>${ov.datasets.filter(d => !d.shared).map(d => `<option value="${d.id}" data-p="${d.project_id}"${curDs?.id === d.id ? ' selected' : ''}>${esc(d.name)}</option>`).join('')}</select></div>
        <div class="col-md-6"><label class="form-label small mb-0">Colecção de originais</label><select class="form-select form-select-sm" name="collection_id">
          <option value="">— nova colecção</option>${ov.collections.map(c => `<option value="${c.id}" data-p="${c.project_id}">${esc(c.name)}</option>`).join('')}</select></div>
        <div class="col-md-6" data-new-coll><label class="form-label small mb-0">Nome da nova colecção</label><input class="form-control form-control-sm" name="collection_name" maxlength="120" placeholder="ex.: Vindima 2025 — COCO da equipa"></div>
        <div class="col-md-6"><label class="form-label small mb-0">Origem</label><select class="form-select form-select-sm" name="kind">${Object.entries(SRC).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join('')}</select></div>
        <div class="col-md-6"><label class="form-label small mb-0">Formato</label><select class="form-select form-select-sm" name="format">${['auto', 'coco', 'yolo', 'voc', 'labelme', 'images'].map(k => `<option value="${k}">${esc(FMT[k])}</option>`).join('')}</select></div>
        <div class="col-12" data-src="path archive"><label class="form-label small mb-0">Caminho no servidor (dentro de <code>data/datasets</code>)</label><input class="form-control form-control-sm font-monospace" name="path" placeholder="ex.: equipa/vinha-coco  ou  entregas/lote3.zip">
          <div class="ai-meta">outras pastas (NAS, discos) ligam-se dentro de data/datasets pelo administrador do servidor${''}</div></div>
        <div class="col-12 d-none" data-src="minio archive"><label class="form-label small mb-0">Referência no MinIO</label><input class="form-control form-control-sm font-monospace" name="ref" placeholder="ai-experiments/entregas/lote3/  ou  ai-experiments/entregas/lote3.zip">
          <div class="ai-meta">para ZIP/TAR: um caminho no servidor, um ficheiro no MinIO <i>ou</i> um ficheiro do teu computador</div></div>
        <div class="col-12 d-none" data-src="archive"><label class="form-label small mb-0">Do teu computador</label>
          <input class="form-control form-control-sm" type="file" name="file" accept=".zip,.tar,.tgz,.gz,.bz2,.tbz2,.xz,.txz">
          <div class="ai-meta">enviado em partes pelo PK para o MinIO (<code>ai-derived/uploads/</code>; nada é substituído nem apagado), depois importado como os outros; se a ligação falhar a meio, a parte repete-se</div>
          <div class="progress mt-1 d-none" style="height:6px" id="ioUpBar"><div class="progress-bar" style="width:0"></div></div></div>
        <div class="col-md-4 d-none" data-src="s3"><label class="form-label small mb-0">Ligação S3</label><select class="form-select form-select-sm" name="connection_id">${conns.map(c => `<option value="${c.id}">${esc(c.name)}${c.bucket ? ' (' + esc(c.bucket) + ')' : ''}</option>`).join('') || '<option value="">sem ligações (página S3)</option>'}</select></div>
        <div class="col-md-4 d-none" data-src="s3"><label class="form-label small mb-0">Bucket</label><input class="form-control form-control-sm" name="bucket" list="ioBk" autocomplete="off" placeholder="(o da ligação, se fixo)"><datalist id="ioBk"></datalist></div>
        <div class="col-md-4 d-none" data-src="s3"><label class="form-label small mb-0">Prefixo</label><input class="form-control form-control-sm font-monospace" name="prefix" list="ioPx" autocomplete="off" placeholder="voos/2025/"><datalist id="ioPx"></datalist></div>
        <div class="col-12 d-none small" data-src="s3" id="ioS3"></div>
        <div class="col-12 d-none ai-meta" data-src="s3">O PK lista o prefixo e pré-assina URLs de leitura válidos por 24 h, guardados no MinIO para a tarefa: as credenciais da ligação nunca saem do PK.</div>
        <div class="col-md-8 d-none" data-src="git"><label class="form-label small mb-0">Repositório Git (https, público)</label><input class="form-control form-control-sm font-monospace" name="url" placeholder="https://github.com/org/dataset.git"></div>
        <div class="col-md-4 d-none" data-src="git"><label class="form-label small mb-0">Ramo ou etiqueta</label><input class="form-control form-control-sm" name="git_ref" placeholder="main"></div>
        <div class="col-12 d-none" data-src="git"><label class="small"><input type="checkbox" name="lfs" checked> transferir ficheiros Git LFS (precisa de git-lfs no servidor)</label></div>
        <div class="col-md-6"><label class="form-label small mb-0">Prefixo do nome original (opcional)</label><input class="form-control form-control-sm" name="name_prefix" placeholder="ex.: 2025-vindima"></div>
        <div class="col-md-3"><label class="form-label small mb-0">Tolerância (px)</label><input class="form-control form-control-sm" name="clip_px" type="number" min="0" max="5" step="0.1" value="0.5" title="coordenadas até este valor fora da imagem são encostadas à margem (os valores originais ficam guardados)"></div>
        <div class="col-md-3"><label class="form-label small mb-0">Servidor</label><select class="form-select form-select-sm" name="server_id"><option value="">qualquer com pkio</option>${srv.map(s => `<option value="${s.id}" ${s.id === A.ctxServer() ? 'selected' : ''}>${esc(s.name)}${s.online ? '' : ' (offline)'}</option>`).join('')}</select></div>
        <div class="col-12"><label class="small"><input type="checkbox" name="analyse"> só analisar (relatório sem enviar para o ai-raw; não se aplica)</label></div>
        <div class="col-12 d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" data-a="go">Criar tarefa de importação</button><span class="small" id="ioMsg"></span></div>
      </form>`);
    const f = body.querySelector('#ioF');
    const sync = () => {
      const k = f.kind.value, pid = +f.project_id.value;
      body.querySelectorAll('[data-src]').forEach(x => x.classList.toggle('d-none', !x.dataset.src.split(' ').includes(k)));
      body.querySelector('[data-new-coll]').classList.toggle('d-none', !!f.collection_id.value);
      for (const sel of [f.dataset_id, f.collection_id]) for (const o of sel.options) if (o.dataset.p) o.hidden = +o.dataset.p !== pid;
    };
    f.addEventListener('change', sync);
    sync();
    // ── S3: sugestões de bucket e de pastas (o PK lista com as credenciais da ligação; nada vai para o browser) ──
    const s3 = async (action, q) => {
      const r = await fetch('api/s3.php?' + new URLSearchParams(Object.assign({action, id: f.connection_id.value}, q)), {credentials: 'same-origin'});
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(j.error || 'HTTP ' + r.status);
      return j;
    };
    const ls = (prefix, token) => s3('ls', Object.assign({bucket: f.bucket.value.trim(), prefix}, token ? {token} : {}));
    // o que uma pasta parece ser, pelo que tem dentro (sem descarregar nada)
    const looks = l => {
      const sub = l.folders.map(x => x.slice(l.prefix.length).replace(/\/$/, '').toLowerCase()), fs = l.files.map(x => x.key.slice(l.prefix.length).toLowerCase());
      const has = n => sub.includes(n), t = [];
      if (has('images') || has('imgs') || has('img')) t.push('images/');
      for (const n of ['annotations', 'labels', 'masks']) if (has(n)) t.push(n + '/');
      for (const x of fs) if (/(^_?manifest\.(csv|jsonl?)$)|(\.(json|xml|yaml|yml|csv)$)|^classes\.txt$/.test(x)) t.push(x);
      const imgs = fs.filter(x => /\.(jpe?g|png|tiff?|webp|bmp)$/.test(x)).length;
      if (imgs) t.push(imgs + (l.truncated ? '+' : '') + ' imagens');
      return {ds: t.length > 0 && (has('images') || imgs > 0 || t.some(x => /\.(json|xml)$/.test(x))), txt: t.slice(0, 8).join(' · ') || 'vazia'};
    };
    let lsT = 0, lsSeq = 0;
    const s3Load = async () => {
      if (f.kind.value !== 's3' || !f.connection_id.value) return;
      const seq = ++lsSeq, box = body.querySelector('#ioS3'), px = f.prefix.value, dir = px.slice(0, px.lastIndexOf('/') + 1);
      try {
        const l = await ls(dir);
        if (seq !== lsSeq) return;
        body.querySelector('#ioPx').innerHTML = l.folders.map(x => `<option value="${esc(x)}">`).join('');
        if (!px.endsWith('/') && px !== '') { box.innerHTML = ''; return; }
        const me = looks(l), subs = l.folders.slice(0, 60);
        box.innerHTML = `<div class="ai-meta">${esc(l.bucket)}/${esc(l.prefix)} — ${l.folders.length} pasta(s), ${l.files.length}${l.truncated ? '+' : ''} ficheiro(s)${me.ds ? ': ' + esc(me.txt) : ''}</div>
          ${subs.length ? `<div class="border rounded p-1 mt-1" style="max-height:180px;overflow:auto" id="ioSubs">${subs.map(x => `<label class="d-block"><input type="checkbox" data-sub="${esc(x)}"> <code>${esc(x.slice(l.prefix.length))}</code> <span class="ai-meta" data-look></span></label>`).join('')}</div>
            <div class="ai-meta">marca várias pastas para criar <b>uma importação por pasta</b> (cada uma com o seu relatório; cada pasta com images/ e anotações é lida como um dataset); sem nenhuma marcada importa-se o prefixo inteiro</div>` : ''}`;
        const rows = [...box.querySelectorAll('[data-sub]')];
        for (let i = 0; i < rows.length; i += 6) await Promise.all(rows.slice(i, i + 6).map(async r => {
          try { const lk = looks(await ls(r.dataset.sub)); if (seq === lsSeq) { r.parentNode.querySelector('[data-look]').textContent = lk.txt; if (lk.ds) r.dataset.ds = '1'; } } catch (e) {}
        }));
        if (seq === lsSeq && rows.length > 1 && rows.filter(r => r.dataset.ds).length > 1 && !me.ds) rows.forEach(r => { if (r.dataset.ds) r.checked = true; });
      } catch (e) { if (seq === lsSeq) box.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; }
    };
    const s3Conn = async () => {
      if (f.kind.value !== 's3' || !f.connection_id.value) return;
      try {
        const b = await s3('buckets', {});
        body.querySelector('#ioBk').innerHTML = b.buckets.map(x => `<option value="${esc(x.name)}">`).join('');
        f.bucket.readOnly = !!b.fixed;
        if (b.fixed || (b.buckets.length === 1 && !f.bucket.value)) f.bucket.value = b.buckets[0]?.name || '';
        if (f.bucket.value) s3Load();
      } catch (e) { body.querySelector('#ioS3').innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; }
    };
    f.kind.addEventListener('change', s3Conn);
    f.connection_id.addEventListener('change', () => { f.bucket.value = ''; f.prefix.value = ''; s3Conn(); });
    f.bucket.addEventListener('change', () => { f.prefix.value = ''; s3Load(); });
    f.prefix.addEventListener('input', () => { clearTimeout(lsT); lsT = setTimeout(s3Load, 300); });
    s3Conn();
    // ── envio de um arquivo do computador (A.upload: por partes, repete as que ficam presas e retoma) ──
    const upload = async (file, pid, out) => {
      const bar = body.querySelector('#ioUpBar'); bar.classList.remove('d-none');
      return (await A.upload('ds:' + pid, file, () => A.api('io_upload_start', {project_id: pid, name: file.name, size: file.size}), (n, note) => {
        bar.firstElementChild.style.width = (100 * n / file.size).toFixed(1) + '%';
        out.textContent = note === 'a concluir' ? 'A concluir o envio…' : `A enviar ${file.name}: ${fmtB(n)} de ${fmtB(file.size)}${note ? ' (' + note + ')' : '…'}`;
      })).ref;
    };
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const k = f.kind.value, out = body.querySelector('#ioMsg');
      const source = {kind: k};
      if (k === 'path' || (k === 'archive' && f.path.value.trim())) source.path = f.path.value.trim();
      if (k === 'minio' || (k === 'archive' && !f.path.value.trim())) source.ref = f.ref.value.trim();
      if (k === 's3') Object.assign(source, {connection_id: +f.connection_id.value, bucket: f.bucket.value.trim(), prefix: f.prefix.value.trim()});
      if (k === 'git') Object.assign(source, {url: f.url.value.trim(), git_ref: f.git_ref.value.trim(), lfs: f.lfs.checked});
      const subs = k === 's3' ? [...body.querySelectorAll('[data-sub]:checked')].map(x => x.dataset.sub) : [];
      const file = k === 'archive' && f.file.files[0];
      if (file && (f.path.value.trim() || f.ref.value.trim())) { out.className = 'small text-danger'; out.textContent = 'Escolhe só uma origem: caminho, MinIO ou ficheiro do computador'; return; }
      const btn = ev.target.closest('[data-a="go"]');
      btn.disabled = true;
      out.className = 'small'; out.textContent = 'A criar…';
      const base = {project_id: +f.project_id.value, dataset_id: +f.dataset_id.value || 0, collection_id: +f.collection_id.value || 0, collection_name: f.collection_name.value,
                    format: f.format.value, name_prefix: f.name_prefix.value, clip_px: +f.clip_px.value, server_id: +f.server_id.value || 0, upload: !f.analyse.checked};
      const made = [], fails = [];
      try {
        if (file) { delete source.path; source.ref = await upload(file, base.project_id, out); }
        if (!subs.length) made.push(await A.api('io_import', Object.assign({}, base, {source})));
        else for (const [i, px] of subs.entries()) {   // uma importação por pasta; numa colecção nova, uma colecção por pasta («nome — pasta»)
          const nm = px.replace(/\/$/, '').split('/').pop();
          out.textContent = `A criar ${i + 1} de ${subs.length}…`;
          try {
            made.push(await A.api('io_import', Object.assign({}, base, {source: Object.assign({}, source, {prefix: px}), name_prefix: [base.name_prefix, nm].filter(Boolean).join('/'),
                                                                        collection_name: base.collection_id ? '' : ((base.collection_name.trim() ? base.collection_name.trim() + ' — ' : '') + nm).slice(0, 120)})));
          } catch (e) { fails.push(`${nm}: ${e.message}`); }
        }
        if (fails.length && !made.length) throw new Error(fails.join(' · '));
        A.closeModal();
        msg((made.length > 1 ? `${made.length} tarefas de importação criadas` : 'Tarefa de importação criada') + (made[0]?.warning ? ' — ' + made[0].warning : '')
            + (fails.length ? `; falharam: ${fails.join(' · ')}` : '') + '. Os relatórios aparecem aqui quando terminarem.', fails.length ? 'warn' : 'ok');
        loadIo(ioWhere || {projects: [+f.project_id.value]});
      } catch (e) { btn.disabled = false; out.className = 'small text-danger'; out.textContent = e.message; }
    };
  }
  async function ioReport(id) {
    let x;
    try { x = await A.api('io_get', null, {id}); } catch (e) { return msg(e.message); }
    const rp = x.report, s = rp?.summary || {}, plan = x.class_plan, st = x.apply;
    const tile = (n, l, cls) => `<div class="border rounded px-2 py-1 text-center" style="min-width:92px"><div class="fw-semibold ${cls || ''}">${n ?? 0}</div><div class="ai-meta">${esc(l)}</div></div>`;
    const ont = plan?.ontology || [];
    const confIds = new Set((plan?.conflicts || []).map(c => c.id)), missIds = new Set((plan?.missing || []).map(c => c.id));
    const analyse = rp?.params && rp.params.upload === false;
    const clsRow = c => {
      const where = !x.dataset_id ? '' : confIds.has(c.id) ? `<span class="text-danger">${esc(plan.conflicts.find(k => k.id === c.id).why)}</span>
          ${x.status !== 'applied' ? `<select class="form-select form-select-sm d-inline-block w-auto ms-1" data-map="${c.id}"><option value="">corresponde a…</option>${ont.map(o => `<option value="${o.id}">${o.id}: ${esc(o.name)}</option>`).join('')}</select>` : ''}`
        : missIds.has(c.id) ? '<span class="text-warning">não existe no dataset</span>' : '<span class="text-success">coincide</span>';
      return `<tr><td>${c.id}</td><td>${c.name == null ? '<i class="text-danger">sem nome</i>' : esc(c.name)}</td><td class="ai-meta">${esc(String(c.source_id))}</td><td class="text-end">${c.annotations}</td><td>${where}</td></tr>`;
    };
    let applyHtml = '';
    if (x.status === 'applied') applyHtml = `<hr><div class="small text-success">Aplicada por ${esc(x.applied_by)} ${esc(A.ago(x.applied_at))}: ${st.added} originais novos (${st.existing} já existiam), ${st.members} na versão de trabalho${st.split === 'folders' ? `, split pelas pastas${st.split_filled ? ` (${st.split_filled} já lá estavam sem split)` : ''}${st.split_kept ? `; ${st.split_kept} mantiveram o split que tinham` : ''}` : ''};
        anotações: ${st.annotations.created || 0} criadas, ${st.annotations.revised || 0} revistas, ${st.annotations.unchanged || 0} iguais, ${st.annotations.failed || 0} recusadas.</div>
        ${st.errors?.length ? `<div class="small text-danger" style="white-space:pre-wrap">${st.errors.map(esc).join('\n')}</div>` : ''}`;
    else if (analyse) applyHtml = '<hr><div class="small ai-meta">Importação só de análise: para aplicar, cria outra com envio para o ai-raw.</div>';
    else if (x.can_apply && rp) applyHtml = `<hr><h6>Aplicar</h6>
        <div class="small mb-1">Regista ${s.images} originais na colecção <b>${esc(x.collection_name || 'escolhida')}</b>${x.dataset_id ? `, acrescenta-os à versão de trabalho do dataset e grava ${s.annotations} anotações (origem importação, por rever)` : ''}.</div>
        ${x.dataset_id && plan?.missing.length ? `<label class="small d-block"><input type="checkbox" id="ioAdd"> acrescentar à ontologia do dataset as classes que não existem: ${plan.missing.map(c => `<b>${c.id}: ${esc(c.name)}</b>`).join(', ')}</label>` : ''}
        ${x.dataset_id ? `<label class="small">split das imagens na versão de trabalho <select class="form-select form-select-sm d-inline-block w-auto" id="ioSplit">${x.folder_splits ? '<option value="folders" selected>pelas pastas da origem</option>' : ''}${Object.entries(ov.splits).map(([k, l]) => `<option value="${k}"${k === 'none' && !x.folder_splits ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
          ${x.folder_splits ? `<div class="ai-meta" id="ioFold">Pelas pastas: ${Object.entries(ov.splits).filter(([k]) => x.folder_splits[k]).map(([k, l]) => `${esc(l)} ${x.folder_splits[k]}`).join(' · ')}${x.folder_splits.conflicts
            ? ` · <span class="text-warning">${x.folder_splits.conflicts} com conteúdo igual em pastas diferentes (ficam em teste, ou em validação, e não no treino)</span>` : ''}. Imagens que já estavam na versão de trabalho com split mantêm-no.</div>` : ''}` : ''}
        <div class="d-flex gap-2 align-items-center mt-2"><button class="btn btn-primary btn-sm" data-a="apply">${x.status === 'applying' ? 'Continuar a aplicar' : 'Aplicar'}</button><span class="small" id="ioAMsg"></span></div>
        <div class="small text-danger" id="ioAErr" style="white-space:pre-wrap"></div>`;
    const body = A.modal('Relatório da importação', !rp ? `<div class="small">A tarefa ainda não terminou (${esc(JOB_ST[x.job?.status]?.[1] || x.job?.status)}).</div>` : `
      <div class="small mb-2">${esc(SRC[rp.source?.kind] || rp.source?.kind)}: <code>${esc(srcTxt(rp.source))}</code>${rp.source?.commit ? ` @ <code>${esc(rp.source.commit.slice(0, 10))}</code>` : ''}${rp.source?.sha256 ? ` · SHA-256 <code>${short(rp.source.sha256)}</code>` : ''}
        · formato <b>${esc(FMT[s.format] || s.format)}</b>${s.detected_from ? ` <span class="ai-meta">(reconhecido por ${esc(s.detected_from)})</span>` : ''} · ${esc(A.ago(rp.created_at))}</div>
      <div class="d-flex flex-wrap gap-2 mb-2">${tile(s.images, 'imagens')}${tile(s.duplicates, 'duplicados', s.duplicates ? 'text-warning' : '')}${tile(s.invalid_files, 'ficheiros inválidos', s.invalid_files ? 'text-danger' : '')}
        ${tile(s.annotations, 'anotações')}${tile(s.annotations_rejected, 'anotações recusadas', s.annotations_rejected ? 'text-danger' : '')}${tile(s.annotations_clipped, 'encostadas à margem', s.annotations_clipped ? 'text-warning' : '')}
        ${tile(s.classes, 'classes')}${s.manifests?.length ? tile(s.manifest_verified, 'confirmados pelo manifesto', 'text-success') : ''}${tile(s.errors, 'erros', s.errors ? 'text-danger' : '')}${tile(s.warnings, 'avisos', s.warnings ? 'text-warning' : '')}</div>
      <h6 class="mt-2">Classes da origem <span class="ai-meta fw-normal">(tal como estão — o PK não as renomeia, funde nem renumera)</span></h6>
      ${rp.classes.length ? `<div class="table-responsive" style="max-height:220px"><table class="table table-sm small align-middle"><thead><tr><th>id</th><th>nome</th><th>na origem</th><th class="text-end">anotações</th><th>${x.dataset_id ? 'no dataset' : ''}</th></tr></thead>
        <tbody>${rp.classes.map(clsRow).join('')}</tbody></table></div>` : '<div class="ai-meta">Sem classes (só imagens).</div>'}
      <h6 class="mt-2">Problemas <span class="ai-meta fw-normal">${rp.problems_total}</span></h6>
      <div class="d-flex gap-2 mb-1"><select class="form-select form-select-sm w-auto" id="ioSev"><option value="">todos</option><option value="error">erros</option><option value="warning">avisos</option></select>
        <select class="form-select form-select-sm w-auto" id="ioCode"><option value="">todos os tipos</option>${Object.entries(s.problems_by_code || {}).map(([k, n]) => `<option value="${esc(k)}">${esc(PCODE[k] || k)} (${n})</option>`).join('')}</select></div>
      <div id="ioProbs" class="small"></div>${applyHtml}`);
    const loadP = async (pg = 0) => {
      const box = body.querySelector('#ioProbs');
      if (!box) return;
      try {
        const r = await A.api('io_problems', null, {id, page: pg, severity: body.querySelector('#ioSev').value, code: body.querySelector('#ioCode').value});
        box.innerHTML = r.problems.length ? `<div class="table-responsive" style="max-height:260px"><table class="table table-sm small"><tbody>${r.problems.map(p => `<tr>
          <td><span class="badge bg-${p.severity === 'error' ? 'danger' : 'warning text-dark'}">${esc(PCODE[p.code] || p.code)}</span></td><td class="font-monospace">${esc(p.file)}${p.ref != null ? ` <span class="ai-meta">#${esc(String(p.ref))}</span>` : ''}</td><td>${esc(p.msg)}</td></tr>`).join('')}</tbody></table></div>
          <div class="d-flex gap-2 align-items-center">${pg ? `<button class="btn btn-sm btn-link" data-pp="${pg - 1}">anteriores</button>` : ''}<span class="ai-meta">${pg * 100 + 1}–${pg * 100 + r.problems.length} de ${r.total}${r.truncated ? ` (+${r.truncated} não guardados)` : ''}</span>
          ${(pg + 1) * 100 < r.total ? `<button class="btn btn-sm btn-link" data-pp="${pg + 1}">seguintes</button>` : ''}</div>` : '<span class="ai-meta">Nenhum.</span>';
      } catch (e) { box.textContent = e.message; }
    };
    if (rp) { loadP(); body.querySelector('#ioSev').onchange = body.querySelector('#ioCode').onchange = () => loadP(0); }
    body.onclick = async ev => {
      const pp = ev.target.closest('[data-pp]');
      if (pp) return loadP(+pp.dataset.pp);
      const btn = ev.target.closest('[data-a="apply"]');
      if (!btn) return;
      const out = body.querySelector('#ioAMsg'), err = body.querySelector('#ioAErr');
      const class_map = {};
      body.querySelectorAll('[data-map]').forEach(s2 => { if (s2.value !== '') class_map[s2.dataset.map] = +s2.value; });
      btn.disabled = true; err.textContent = '';
      try {
        let r;
        do {
          r = await A.api('io_apply', {id, add_missing_classes: !!body.querySelector('#ioAdd')?.checked, class_map, split: body.querySelector('#ioSplit')?.value || 'none'});
          out.className = 'small'; out.textContent = `${r.offset} / ${r.total} imagens…`;
        } while (!r.done);
        out.className = 'small text-success'; out.textContent = 'Aplicada.';
        if (view.t === 'ds') loadDs(); else { ov = await A.api('ds_overview'); drawList(); }
        setTimeout(() => ioReport(id), 300);
      } catch (e) {
        btn.disabled = false;
        out.className = 'small text-danger'; out.textContent = e.message;
        if (e.data?.conflicts) err.textContent = e.data.conflicts.map(c => `classe ${c.id} (${c.name ?? 'sem nome'}): ${c.why}`).join('\n');
      }
    };
  }
  function ioExportForm(v) {
    const srv = servers('pkio.ds_export');
    const body = A.modal(`Exportar ${ds.dataset.name} v${v.number}`, `
      <div class="small mb-2">Converte a versão publicada (manifesto imutável) e as anotações actuais das suas imagens para um formato de treino, num servidor com o pacote <b>pkio</b>.
        O arquivo fica no MinIO (<code>ai-derived/exports/…</code>). As classes são as da ontologia do dataset.</div>
      ${srv.length ? '' : '<div class="alert alert-warning small py-1">Nenhum servidor tem o pacote <b>pkio</b>: a tarefa fica em fila até um ter.</div>'}
      <form id="exF" class="row g-2" onsubmit="return false">
        <div class="col-md-4"><label class="form-label small mb-0">Formato</label><select class="form-select form-select-sm" name="format">${['coco', 'yolo', 'voc', 'labelme', 'images', 'pk'].map(k => `<option value="${k}">${esc(FMT[k])}</option>`).join('')}</select></div>
        <div class="col-md-4"><label class="form-label small mb-0">Arquivo</label><select class="form-select form-select-sm" name="archive"><option value="zip">ZIP</option><option value="tar.gz">TAR.GZ</option><option value="none">pasta (sem arquivo)</option></select></div>
        <div class="col-md-4"><label class="form-label small mb-0">Servidor</label><select class="form-select form-select-sm" name="server_id"><option value="">qualquer com pkio</option>${srv.map(s => `<option value="${s.id}" ${s.id === A.ctxServer() ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select></div>
        <div class="col-md-6"><label class="form-label small mb-0">Imagens a incluir</label><select class="form-select form-select-sm" name="completeness">
          <option value="auto">automático (strict em YOLO/VOC/LabelMe, annotated em COCO)</option><option value="strict">strict — só as totalmente conhecidas (todas as classes completas ou verificadas ausentes)</option>
          <option value="annotated">annotated — as que têm alguma anotação ou verificação</option><option value="all">all — todas</option></select></div>
        <div class="col-md-6"><label class="form-label small mb-0">Tarefa</label><select class="form-select form-select-sm" name="task"><option value="any">qualquer</option><option value="detect">detecção (caixas; polígonos convertidos)</option>
          <option value="segment">segmentação (polígonos e máscaras)</option><option value="classify">classificação</option></select></div>
        <div class="col-12 ai-meta">Formatos como YOLO e VOC não sabem dizer "não anotada": uma imagem sem anotações seria lida como sem objectos. Por isso, por omissão, só entram as imagens totalmente conhecidas;
          no COCO vão os campos neg_category_ids / not_exhaustive_category_ids e as regiões de classe desconhecida como <code>_desconhecida</code> (iscrowd).</div>
        <div class="col-12 small">Anotações: ${['pending', 'validated', 'rejected'].map(k => `<label class="me-3"><input type="checkbox" data-st="${k}"${k !== 'rejected' ? ' checked' : ''}> ${({pending: 'por rever', validated: 'validadas', rejected: 'rejeitadas'})[k]}</label>`).join('')}</div>
        <div class="col-12 small"><label class="me-3"><input type="checkbox" name="include_images" checked> incluir as imagens</label>
          <label data-yolo class="d-none"><input type="checkbox" name="yolo_remap"> renumerar as classes 0…n-1 só no ficheiro YOLO (com tabela de correspondência)</label></div>
        <div class="col-12 ai-meta" data-yolo-note></div>
        <div class="col-12 d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" data-a="go">Criar tarefa de exportação</button><span class="small" id="exMsg"></span></div>
      </form>`);
    const f = body.querySelector('#exF');
    const ids = (ds.dataset.ontology.classes || []).map(c => c.id);
    const contiguous = ids.every((x, i) => x === i);
    const sync = () => {
      const y = f.format.value === 'yolo';
      body.querySelector('[data-yolo]').classList.toggle('d-none', !y || contiguous);
      body.querySelector('[data-yolo-note]').textContent = y && !contiguous ? `O YOLO precisa de classes 0…n-1 e este dataset tem ${ids.join(', ')}: sem renumerar, a exportação falha (as classes não mudam sozinhas).` : '';
    };
    f.addEventListener('change', sync);
    sync();
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const out = body.querySelector('#exMsg');
      const statuses = [...body.querySelectorAll('[data-st]')].filter(i => i.checked).map(i => i.dataset.st);
      try {
        const r = await A.api('io_export', {version_id: v.id, format: f.format.value, archive: f.archive.value, include_images: f.include_images.checked, yolo_remap: f.yolo_remap.checked, statuses, server_id: +f.server_id.value || 0, completeness: f.completeness.value, task: f.task.value});
        A.closeModal();
        msg(`Exportação criada (${r.annotations} anotações; ${r.coverage ? `${r.coverage.known} imagens totalmente conhecidas, ${r.coverage.partial} parciais, ${r.coverage.unlabeled} não anotadas` : ''}${r.unknown_annotations ? `, ${r.unknown_annotations} de classe desconhecida` : ''})` + (r.warning ? ' — ' + r.warning : ''), 'ok');
        loadIo({dataset_id: ds.dataset.id});
      } catch (e) { out.className = 'small text-danger'; out.textContent = e.message; }
    };
  }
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
      case 'covSum': return covSummary();
      case 'covSet': return covForm();
      case 'aggAdd': return aggAddForm();
      case 'aggMap':
        try { const r = await post('map_create', {source_dataset_id: +b.dataset.id, target_kind: 'dataset', target_id: ds.dataset.id}); A.go('ontologies', {map: r.id}); } catch (e) {}
        return;
      case 'aggRm': {
        const s = b.dataset.src;
        if (!confirm('Retirar esta origem da versão de trabalho do agregado? As imagens que só ela tinha saem do agregado (as origens não mudam).')) return;
        try { await post('agg_source_remove', Object.assign({dataset_id: ds.dataset.id}, s[0] === 'd' ? {source_dataset_id: +s.slice(1)} : {collection_id: +s.slice(1)})); await loadDs(); } catch (e) {}
        return;
      }
      case 'ioImport': return ioImportForm();
      case 'ioExport': return ioExportForm(v);
      case 'ioReport': return ioReport(+b.dataset.id);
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
      case 'delColl': return delCollForm();
      case 'newDraft': case 'draftFrom':
        try { const r = await post('ds_draft_create', {dataset_id: ds.dataset.id, from_version_id: b.dataset.act === 'draftFrom' ? v.id : 0}); view.v = r.id; filt = {}; page = 0; A.go('datasets', {id: ds.dataset.id, v: r.id}); } catch (e) {}
        return;
      case 'addFrom': return addForm();
      case 'autoSplit': return autoSplitForm();
      case 'setSplit': return setSplitForm();
      case 'publish': return publishForm();
      case 'wfMetrics': { const WF = await A.wf(); const mb = A.modal('Progresso e qualidade — ' + ds.dataset.name, '<div id="dsWfM"></div>', 'xl'); return WF.metrics(mb.querySelector('#dsWfM'), {version_id: data.version.id}); }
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
  A.register('datasets', {render, destroy() { clearTimeout(ioTimer); el = null; ds = null; data = null; }});
})();
