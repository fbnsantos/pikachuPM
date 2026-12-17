// AI Image → Ontologies: biblioteca de ontologias do projecto (hierarquias, aliases, sinónimos, atributos, papéis e relações,
// com revisões imutáveis), ontologias dos datasets, correspondências entre ontologias (propostas pelo PK, decididas por uma
// pessoa) e criação de datasets agregados. Permissões verificadas no servidor (api/aiimage_ontology.php).
// Rotas: #/ontologies · #/ontologies?id=4[&rev=2] (biblioteca) · #/ontologies?dataset=3 (ontologia de um dataset) · #/ontologies?map=7
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, L = null, view = null, cur = null;
  const ROLE = {object: 'objecto', unknown: 'classe desconhecida', ignore: 'ignorar'};
  const STATUS = {accepted: ['success', 'aceite'], rejected: ['secondary', 'rejeitada'], proposed: ['warning text-dark', 'proposta'], new: ['light text-dark border', 'nova']};
  const SEV = {error: 'danger', warning: 'warning', info: 'info'};
  const msg = (t, kind) => { const m = el?.querySelector('#onMsg'); if (m) { m.className = 'small ' + (kind === 'ok' ? 'text-success' : 'text-danger'); m.textContent = t; } };
  const back = '<a href="#/ontologies" class="small"><i class="bi bi-arrow-left"></i> Ontologies</a>';
  const list = s => String(s || '').split(',').map(x => x.trim()).filter(Boolean);

  function render(container, d, params) {
    el = container.appendChild(document.createElement('div'));
    el.addEventListener('click', onClick);
    el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    route(params);
  }
  async function route(p) {
    try { L = await A.api('ont_list'); } catch (e) { el.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    if (p.map) { view = {t: 'map', id: +p.map}; return loadMap(); }
    if (p.id) { view = {t: 'ont', id: +p.id, rev: p.rev ? +p.rev : 0}; return loadOnt(); }
    if (p.dataset) { view = {t: 'dsont', id: +p.dataset}; return loadDsOnt(); }
    view = {t: 'list'}; drawList();
  }

  // ── vista geral ──
  function drawList() {
    const ed = L.projects.filter(p => p.can_edit), refs = L.projects.filter(p => p.can_refs);
    const mapStat = m => `<span class="badge bg-success">${m.stats.accepted} aceites</span> <span class="badge bg-warning text-dark">${m.stats.proposed + m.stats.new} por decidir</span>
      ${m.stats.rejected ? `<span class="badge bg-secondary">${m.stats.rejected} rejeitadas</span>` : ''} ${m.errors ? `<span class="badge bg-danger">${m.errors} conflito(s)</span>` : ''}${m.warnings ? ` <span class="badge bg-warning text-dark">${m.warnings} aviso(s)</span>` : ''}`;
    el.innerHTML = `
      <h4 class="d-flex align-items-center gap-2"><i class="bi bi-diagram-2"></i> Ontologies
        <span class="ms-auto d-flex gap-2">${refs.length ? '<button class="btn btn-sm btn-outline-primary" data-act="newAgg"><i class="bi bi-intersect"></i> Novo dataset agregado</button>' : ''}
          ${ed.length ? '<button class="btn btn-sm btn-primary" data-act="newOnt"><i class="bi bi-plus-lg"></i> Nova ontologia</button>' : ''}</span></h4>
      <div class="ai-meta mb-3">Cada dataset tem a sua ontologia (as classes <b>originais</b>, que nunca mudam sozinhas). A <b>biblioteca</b> guarda ontologias de referência do projecto, com hierarquia,
        aliases, sinónimos, atributos e relações. As <b>correspondências</b> dizem como as classes de um dataset se lêem noutra ontologia: o PK propõe, uma pessoa aceita ou corrige,
        e só as aceites se usam. Um <b>dataset agregado</b> junta versões publicadas de vários datasets (e colecções sem anotação) por referência, sem copiar imagens nem anotações.</div>
      <div id="onMsg" class="small"></div>
      <h6 class="mt-2">Biblioteca</h6>
      ${L.ontologies.length ? `<div class="table-responsive"><table class="table table-sm table-hover align-middle small">
        <thead><tr><th>Ontologia</th><th>Projecto</th><th class="text-end">Classes</th><th>Revisão</th><th>Actualizada</th></tr></thead>
        <tbody>${L.ontologies.map(o => `<tr role="button" data-go="id=${o.id}"><td><b>${esc(o.name)}</b>${o.description ? `<div class="ai-meta text-truncate" style="max-width:320px">${esc(o.description)}</div>` : ''}</td>
          <td>${esc(o.project)}</td><td class="text-end">${o.classes}</td><td>r${o.revision}</td><td>${esc(o.updated_by)} <span class="ai-meta">${esc(A.ago(o.updated_at))}</span></td></tr>`).join('')}</tbody></table></div>`
        : '<div class="ai-meta mb-2">Sem ontologias na biblioteca. Cria uma ou copia a de um dataset.</div>'}
      <h6 class="mt-3">Ontologias dos datasets</h6>
      ${L.datasets.length ? `<div class="table-responsive"><table class="table table-sm align-middle small">
        <thead><tr><th>Dataset</th><th>Projecto</th><th class="text-end">Classes</th><th class="text-end">Relações</th><th>Adoptada</th><th></th></tr></thead>
        <tbody>${L.datasets.map(d => `<tr><td><a href="#/ontologies?dataset=${d.id}"><b>${esc(d.name)}</b></a>${d.aggregate ? ' <span class="badge bg-info text-dark">agregado</span>' : ''}</td>
          <td>${esc(d.project)}</td><td class="text-end">${d.classes}</td><td class="text-end">${d.relations}</td>
          <td>${d.adopted ? `<a href="#/ontologies?id=${d.adopted.ontology_id}">${esc(d.adopted.name)}</a> r${d.adopted.revision}` : '<span class="ai-meta">—</span>'}</td>
          <td class="text-end text-nowrap">${d.can_map ? `<button class="btn btn-sm btn-outline-primary py-0" data-act="newMap" data-id="${d.id}" title="Correspondência das classes deste dataset para outra ontologia">Correspondência…</button>` : ''}
            ${ed.length && d.classes ? `<button class="btn btn-sm btn-outline-secondary py-0" data-act="toLib" data-id="${d.id}" title="Copiar para a biblioteca">Copiar</button>` : ''}
            ${d.can_edit && L.ontologies.length ? `<button class="btn btn-sm btn-outline-secondary py-0" data-act="adopt" data-id="${d.id}">Adoptar…</button>` : ''}</td></tr>`).join('')}</tbody></table></div>`
        : '<div class="ai-meta">Sem datasets visíveis.</div>'}
      <h6 class="mt-3">Correspondências</h6>
      ${L.mappings.length ? `<div class="table-responsive"><table class="table table-sm table-hover align-middle small">
        <thead><tr><th>Origem</th><th></th><th>Destino</th><th>Estado</th><th>Actualizada</th></tr></thead>
        <tbody>${L.mappings.map(m => `<tr role="button" data-go="map=${m.id}"><td><b>${esc(m.source.name)}</b></td><td><i class="bi bi-arrow-right"></i></td>
          <td>${esc(m.target.name)} <span class="ai-meta">(${m.target.kind === 'ontology' ? 'biblioteca' : 'dataset'})</span></td><td>${mapStat(m)}</td><td class="ai-meta">${esc(A.ago(m.updated_at))}</td></tr>`).join('')}</tbody></table></div>`
        : '<div class="ai-meta">Sem correspondências.</div>'}`;
  }

  // ── editor de ontologia (biblioteca ou dataset) ──
  const attrTxt = a => (a || []).map(x => x.name + (x.type && x.type !== 'text' ? ':' + x.type : '') + (x.values ? '=' + x.values.join('|') : '') + (x.required ? '!' : '')).join(', ');
  const attrParse = s => list(s).map(t => {
    const m = t.match(/^([^:=!]+)(?::([a-z]+))?(?:=([^!]*))?(!)?$/);
    if (!m) return {name: t};
    const o = {name: m[1].trim(), type: m[2] || (m[3] ? 'enum' : 'text')};
    if (m[3]) o.values = m[3].split('|').map(x => x.trim()).filter(Boolean);
    if (m[4]) o.required = true;
    return o;
  });
  function editorHtml(doc, ro) {
    const cls = doc.classes || [], rels = doc.relations || [];
    const opt = (sel, none) => `${none ? `<option value="">${none}</option>` : ''}${cls.map(c => `<option value="${c.id}"${sel === c.id ? ' selected' : ''}>${c.id}: ${esc(c.name)}</option>`).join('')}`;
    const dis = ro ? ' disabled' : '';
    return `<div class="table-responsive"><table class="table table-sm align-middle small mb-1" id="onCls">
        <thead><tr><th style="width:60px">Id</th><th>Nome</th><th>Mãe</th><th>Papel</th><th>Aliases <span class="ai-meta">(vírgulas)</span></th><th>Sinónimos</th>
          <th title="nome:tipo=v1|v2, com ! = obrigatório; tipos: ${Object.keys(L.attr_types).join(', ')}">Atributos</th><th style="width:70px">Cor</th>${ro ? '' : '<th></th>'}</tr></thead>
        <tbody>${cls.map(c => `<tr data-cls>
          <td><input class="form-control form-control-sm" data-k="id" value="${c.id}"${dis}></td>
          <td><input class="form-control form-control-sm" data-k="name" value="${esc(c.name)}"${dis}></td>
          <td><select class="form-select form-select-sm" data-k="parent"${dis}>${opt(c.parent ?? null, '—')}</select></td>
          <td><select class="form-select form-select-sm" data-k="role"${dis}>${Object.entries(ROLE).map(([k, l]) => `<option value="${k}"${(c.role || 'object') === k ? ' selected' : ''}>${l}</option>`).join('')}</select></td>
          <td><input class="form-control form-control-sm" data-k="aliases" value="${esc((c.aliases || []).join(', '))}"${dis}></td>
          <td><input class="form-control form-control-sm" data-k="synonyms" value="${esc((c.synonyms || []).join(', '))}"${dis}></td>
          <td><input class="form-control form-control-sm" data-k="attributes" value="${esc(attrTxt(c.attributes))}"${dis}></td>
          <td><input class="form-control form-control-sm" data-k="color" value="${esc(c.color || '')}" placeholder="#rrggbb"${dis}></td>
          ${ro ? '' : '<td><button class="btn btn-sm btn-link text-danger p-0" data-act="rmRow" title="Retirar (recusado se tiver anotações ou correspondências)"><i class="bi bi-x-lg"></i></button></td>'}</tr>`).join('')}</tbody></table></div>
      ${ro ? '' : '<button class="btn btn-sm btn-outline-secondary mb-3" data-act="addCls"><i class="bi bi-plus"></i> Classe</button>'}
      <h6>Relações entre classes</h6>
      <table class="table table-sm align-middle small mb-1" id="onRel"><thead><tr><th>De</th><th>Relação</th><th>Para</th><th>Nota</th>${ro ? '' : '<th></th>'}</tr></thead>
        <tbody>${rels.map(r => `<tr data-rel><td><select class="form-select form-select-sm" data-k="from"${dis}>${opt(r.from)}</select></td>
          <td><select class="form-select form-select-sm" data-k="type"${dis}>${Object.entries(L.relations).map(([k, l]) => `<option value="${k}"${r.type === k ? ' selected' : ''}>${esc(l)}</option>`).join('')}</select></td>
          <td><select class="form-select form-select-sm" data-k="to"${dis}>${opt(r.to)}</select></td>
          <td><input class="form-control form-control-sm" data-k="note" value="${esc(r.note || '')}"${dis}></td>
          ${ro ? '' : '<td><button class="btn btn-sm btn-link text-danger p-0" data-act="rmRow"><i class="bi bi-x-lg"></i></button></td>'}</tr>`).join('')}</tbody></table>
      ${ro ? '' : '<button class="btn btn-sm btn-outline-secondary" data-act="addRel"><i class="bi bi-plus"></i> Relação</button>'}`;
  }
  function editorRead() {
    const num = v => /^\d+$/.test(v) ? +v : v;
    const classes = [...el.querySelectorAll('[data-cls]')].map(tr => {
      const g = k => tr.querySelector(`[data-k="${k}"]`).value.trim();
      const c = {name: g('name')};
      if (g('id') !== '') c.id = num(g('id'));
      if (g('parent') !== '') c.parent = +g('parent');
      if (g('role') !== 'object') c.role = g('role');
      if (g('color')) c.color = g('color');
      if (list(g('aliases')).length) c.aliases = list(g('aliases'));
      if (list(g('synonyms')).length) c.synonyms = list(g('synonyms'));
      if (g('attributes')) c.attributes = attrParse(g('attributes'));
      const old = (cur.doc.classes || []).find(o => o.id === c.id);
      if (old?.description) c.description = old.description;
      return c;
    }).filter(c => c.name);
    const relations = [...el.querySelectorAll('[data-rel]')].map(tr => {
      const g = k => tr.querySelector(`[data-k="${k}"]`).value;
      const r = {from: +g('from'), type: g('type'), to: +g('to')};
      if (g('note').trim()) r.note = g('note').trim();
      return r;
    });
    return {classes, relations};
  }
  function addRow(kind) {   // linha nova a partir do estado actual do editor (não se perde o que já foi escrito)
    const doc = editorRead();
    if (kind === 'cls') doc.classes.push({id: Math.max(-1, ...doc.classes.map(c => typeof c.id === 'number' ? c.id : -1)) + 1, name: 'nova classe'});
    else if (doc.classes.length) doc.relations.push({from: doc.classes[0].id, type: 'part_of', to: doc.classes[0].id});
    cur.doc = doc;
    el.querySelector('#onEd').innerHTML = editorHtml(doc, false);
  }

  async function loadOnt() {
    try { cur = await A.api('ont_get', null, view.rev ? {id: view.id, revision: view.rev} : {id: view.id}); } catch (e) { el.innerHTML = `${back}<div class="alert alert-danger mt-2">${esc(e.message)}</div>`; return; }
    cur.kind = 'library';
    const o = cur.ontology, old = cur.shown_revision !== o.revision, ed = cur.can_edit && !old;
    el.innerHTML = `${back}
      <h4 class="d-flex align-items-center gap-2 mt-1"><i class="bi bi-diagram-2"></i> ${esc(o.name)} <span class="badge bg-light text-dark border">r${cur.shown_revision}</span>
        ${old ? `<span class="badge bg-warning text-dark">revisão antiga (actual r${o.revision})</span>` : ''}</h4>
      <div class="ai-meta mb-2">Biblioteca do projecto <b>${esc(o.project)}</b> · actualizada por ${esc(o.updated_by)} ${esc(A.ago(o.updated_at))}
        ${cur.adopted_by.length ? ` · adoptada por ${cur.adopted_by.map(d => `<a href="#/datasets?id=${d.id}">${esc(d.name)}</a> (r${d.revision})`).join(', ')}` : ''}</div>
      ${ed ? `<div class="row g-2 mb-2"><div class="col-md-4"><input class="form-control form-control-sm" id="onName" value="${esc(o.name)}"></div>
        <div class="col-md-8"><input class="form-control form-control-sm" id="onDesc" value="${esc(o.description)}" placeholder="descrição"></div></div>` : (o.description ? `<div class="small mb-2">${esc(o.description)}</div>` : '')}
      <div id="onEd">${editorHtml(cur.doc, !ed)}</div>
      ${ed ? `<div class="d-flex gap-2 align-items-center mt-3"><input class="form-control form-control-sm" style="max-width:320px" id="onNote" placeholder="nota da revisão (opcional)">
        <button class="btn btn-primary btn-sm" data-act="saveOnt">Guardar nova revisão</button></div>` : ''}
      <div id="onMsg" class="small mt-1"></div>
      <h6 class="mt-3">Revisões</h6>
      <div class="small">${cur.revisions.map(r => `<div><a href="#/ontologies?id=${o.id}&rev=${r.revision}">r${r.revision}</a> · ${esc(r.by)} ${esc(A.ago(r.at))}${r.note ? ' · ' + esc(r.note) : ''}</div>`).join('')}</div>
      ${cur.mappings.length ? `<h6 class="mt-3">Correspondências para esta ontologia</h6><div class="small">${cur.mappings.map(m => `<div><a href="#/ontologies?map=${m.id}">${esc(m.source.name)} → ${esc(o.name)}</a>
        · ${m.stats.accepted} aceites${m.errors ? ` · <span class="text-danger">${m.errors} conflito(s)</span>` : ''}</div>`).join('')}</div>` : ''}`;
  }
  async function loadDsOnt() {
    let d;
    try { d = await A.api('dataset_get', null, {id: view.id}); } catch (e) { el.innerHTML = `${back}<div class="alert alert-danger mt-2">${esc(e.message)}</div>`; return; }
    cur = {kind: 'dataset', ds: d.dataset, doc: d.dataset.ontology || {classes: []}};
    const ed = d.dataset.caps.includes('edit_refs') && !d.dataset.via;
    const maps = L.mappings.filter(m => m.source.dataset_id === d.dataset.id || (m.target.kind === 'dataset' && m.target.id === d.dataset.id));
    el.innerHTML = `${back}
      <h4 class="d-flex align-items-center gap-2 mt-1"><i class="bi bi-diagram-2"></i> Ontologia de ${esc(d.dataset.name)}
        <a class="btn btn-sm btn-outline-secondary ms-auto" href="#/datasets?id=${d.dataset.id}">Abrir o dataset</a></h4>
      <div class="ai-meta mb-2">As classes originais do dataset: os ids são os das anotações. Podes acrescentar classes, aliases, sinónimos, atributos e relações;
        o servidor recusa retirar classes que tenham anotações ou correspondências aceites.
        ${cur.doc.adopted ? ` Adoptou <a href="#/ontologies?id=${cur.doc.adopted.ontology_id}">${esc(cur.doc.adopted.name)}</a> r${cur.doc.adopted.revision}.` : ''}</div>
      <div id="onEd">${editorHtml(cur.doc, !ed)}</div>
      ${ed ? '<button class="btn btn-primary btn-sm mt-3" data-act="saveDsOnt">Guardar a ontologia do dataset</button>' : ''}
      <div id="onMsg" class="small mt-1"></div>
      ${maps.length ? `<h6 class="mt-3">Correspondências</h6><div class="small">${maps.map(m => `<div><a href="#/ontologies?map=${m.id}">${esc(m.source.name)} → ${esc(m.target.name)}</a> · ${m.stats.accepted} aceites, ${m.stats.proposed + m.stats.new} por decidir</div>`).join('')}</div>` : ''}`;
  }

  // ── correspondência ──
  async function loadMap() {
    try { cur = await A.api('map_get', null, {id: view.id}); } catch (e) { el.innerHTML = `${back}<div class="alert alert-danger mt-2">${esc(e.message)}</div>`; return; }
    const m = cur.mapping, ed = cur.can_edit, tc = cur.target_classes;
    const conf = cur.conflicts;
    const bySrc = {};
    conf.forEach(c => (c.source || []).forEach(s => (bySrc[s] = bySrc[s] || []).push(c)));
    const sure = cur.rows.filter(r => (r.status === 'proposed' || r.status === 'new') && r.target != null && r.score >= 0.9 && !(bySrc[r.source.id] || []).some(c => c.code === 'ambiguous'));
    el.innerHTML = `${back}
      <h4 class="d-flex align-items-center gap-2 mt-1 flex-wrap"><i class="bi bi-arrow-left-right"></i> ${esc(m.source.name)} <i class="bi bi-arrow-right"></i> ${esc(m.target.name)}
        <span class="badge bg-light text-dark border">${m.target.kind === 'ontology' ? 'ontologia da biblioteca' : 'dataset'}</span></h4>
      <div class="ai-meta mb-2">O PK propõe correspondências por nome, alias, sinónimo, palavras em comum e hierarquia — nunca por ids iguais — e <b>nenhuma se usa até ser aceite</b>.
        As classes sem correspondência aceite ficam como <b>classe desconhecida</b> no agregado (as anotações originais não mudam).
        Relações: ${Object.entries(cur.relations).map(([k, l]) => `<b>${k}</b> = ${esc(l)}`).join('; ')}.</div>
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
        <span class="badge bg-success">${m.stats.accepted} aceites</span><span class="badge bg-warning text-dark">${m.stats.proposed} propostas</span>
        ${m.stats.new ? `<span class="badge bg-light text-dark border">${m.stats.new} classes novas na origem</span>` : ''}<span class="badge bg-secondary">${m.stats.rejected} rejeitadas</span>
        ${ed ? `<button class="btn btn-sm btn-outline-secondary ms-auto" data-act="propose" title="Recalcula as propostas das classes por decidir (as decisões ficam)"><i class="bi bi-arrow-repeat"></i> Recalcular propostas</button>
          ${sure.length ? `<button class="btn btn-sm btn-outline-success" data-act="acceptSure">Aceitar ${sure.length} proposta(s) com confiança ≥ 0,9…</button>` : ''}` : ''}</div>
      <div id="onMsg" class="small"></div>
      ${conf.length ? `<div class="mb-2">${conf.map(c => `<div class="alert alert-${SEV[c.severity]} small py-1 mb-1"><b>${esc(c.code)}</b> — ${esc(c.msg)}</div>`).join('')}</div>` : '<div class="small text-success mb-2"><i class="bi bi-check2"></i> Sem conflitos nas correspondências aceites.</div>'}
      <div class="table-responsive"><table class="table table-sm align-middle small">
        <thead><tr><th>Classe de origem</th><th class="text-end">Anot.</th><th>Estado</th><th>Classe de destino</th><th>Relação</th><th>Proposta</th>${ed ? '<th></th>' : ''}</tr></thead>
        <tbody>${cur.rows.map(r => {
          const s = STATUS[r.status] || STATUS.new, sid = r.source.id;
          return `<tr data-row="${sid}" class="${(bySrc[sid] || []).some(c => c.severity === 'error') ? 'table-danger' : ''}">
            <td><b>${esc(r.source.name)}</b> <span class="ai-meta">id ${sid}</span>${r.source.path !== r.source.name ? `<div class="ai-meta">${esc(r.source.path)}</div>` : ''}
              ${(r.source.aliases || []).length || (r.source.synonyms || []).length ? `<div class="ai-meta">${esc([...(r.source.aliases || []), ...(r.source.synonyms || [])].join(', '))}</div>` : ''}
              ${r.source.removed ? '<span class="badge bg-danger">já não existe na origem</span>' : ''}${r.source.missing ? '<span class="badge bg-warning text-dark">anotada mas fora da ontologia</span>' : ''}</td>
            <td class="text-end">${r.source.annotations ?? ''}</td>
            <td><span class="badge bg-${s[0]}">${s[1]}</span>${r.decided_by_name ? `<div class="ai-meta">${esc(r.decided_by_name)} ${esc(A.ago(r.decided_at))}</div>` : ''}${r.note ? `<div class="ai-meta">${esc(r.note)}</div>` : ''}</td>
            <td>${ed && !r.source.removed ? `<select class="form-select form-select-sm" data-k="target"><option value="">— nenhuma —</option>${tc.map(t => `<option value="${t.id}"${r.target === t.id ? ' selected' : ''}>${esc(t.path)}</option>`).join('')}</select>`
              : esc(tc.find(t => t.id === r.target)?.path || '—')}</td>
            <td>${ed && !r.source.removed ? `<select class="form-select form-select-sm" data-k="relation">${Object.keys(cur.relations).map(k => `<option value="${k}"${r.relation === k ? ' selected' : ''}>${k}</option>`).join('')}</select>` : esc(r.relation)}</td>
            <td>${r.score ? `<b>${Math.round(r.score * 100)}%</b> ` : ''}<span class="ai-meta">${esc((r.reasons || []).join(', '))}</span>
              ${(r.candidates || []).length > 1 ? `<div class="ai-meta">outras: ${r.candidates.slice(1).map(c => `${esc(c.name)} ${Math.round(c.score * 100)}%`).join(', ')}</div>` : ''}</td>
            ${ed ? `<td class="text-nowrap">${r.source.removed ? `<button class="btn btn-sm btn-outline-secondary py-0" data-act="decide" data-d="reset">Retirar</button>` : `
              <button class="btn btn-sm btn-outline-success py-0" data-act="decide" data-d="set" title="Aceitar a classe e a relação escolhidas"><i class="bi bi-check-lg"></i></button>
              <button class="btn btn-sm btn-outline-secondary py-0" data-act="decide" data-d="reject" title="Rejeitar: fica sem correspondência (classe desconhecida)"><i class="bi bi-x-lg"></i></button>
              ${r.status === 'accepted' || r.status === 'rejected' ? '<button class="btn btn-sm btn-link py-0" data-act="decide" data-d="reset" title="Voltar à proposta">repor</button>' : ''}`}</td>` : ''}</tr>`;
        }).join('')}</tbody></table></div>`;
    cur.sure = sure;
  }
  async function decide(items) {
    try { await A.api('map_decide', {id: cur.mapping.id, revision: cur.mapping.revision, items}); await loadMap(); msg('decisão gravada', 'ok'); }
    catch (e) { msg(e.message); }
  }

  // ── formulários ──
  function ontForm(fromDs) {
    const ps = L.projects.filter(p => p.can_edit);
    const body = A.modal(fromDs ? 'Copiar a ontologia para a biblioteca' : 'Nova ontologia', `
      <div class="row g-2"><div class="col-md-6"><label class="form-label small mb-0">Projecto</label><select class="form-select form-select-sm" id="nfP">${ps.map(p => `<option value="${p.id}"${fromDs && fromDs.project_id === p.id ? ' selected' : ''}>${esc(p.name)}</option>`).join('')}</select></div>
        <div class="col-md-6"><label class="form-label small mb-0">Nome</label><input class="form-control form-control-sm" id="nfN" value="${esc(fromDs?.name || '')}" maxlength="120"></div>
        ${fromDs ? '<div class="col-12 ai-meta">Fica uma cópia das classes e relações do dataset; o dataset não muda.</div>' : ''}
        <div class="col-12"><button class="btn btn-primary btn-sm" data-a="go">Criar</button> <span class="small text-danger" id="nfM"></span></div></div>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const p = +body.querySelector('#nfP').value, n = body.querySelector('#nfN').value;
      try {
        const r = fromDs ? await A.api('ont_from_dataset', {dataset_id: fromDs.id, project_id: p, name: n})
                         : await A.api('ont_save', {project_id: p, name: n, ontology: {classes: []}});
        A.closeModal(); A.go('ontologies', {id: r.id});
      } catch (e) { body.querySelector('#nfM').textContent = e.message; }
    };
  }
  function mapForm(ds) {
    const others = L.datasets.filter(d => d.id !== ds.id && d.project_id === ds.project_id);
    const onts = L.ontologies;
    const body = A.modal(`Correspondência de ${ds.name}`, `
      <div class="small mb-2">Para que ontologia se lêem as classes de <b>${esc(ds.name)}</b>? O PK propõe; nada se aplica sem a tua decisão, classe a classe.</div>
      <select class="form-select form-select-sm mb-2" id="mfT">${others.map(d => `<option value="dataset:${d.id}">${esc(d.name)} (dataset${d.aggregate ? ' agregado' : ''})</option>`).join('')}
        ${onts.map(o => `<option value="ontology:${o.id}">${esc(o.name)} (biblioteca)</option>`).join('')}</select>
      <button class="btn btn-primary btn-sm" data-a="go"${others.length + onts.length ? '' : ' disabled'}>Criar e ver as propostas</button> <span class="small text-danger" id="mfM"></span>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const [kind, id] = body.querySelector('#mfT').value.split(':');
      try { const r = await A.api('map_create', {source_dataset_id: ds.id, target_kind: kind, target_id: +id}); A.closeModal(); A.go('ontologies', {map: r.id}); }
      catch (e) { body.querySelector('#mfM').textContent = e.message; }
    };
  }
  function adoptForm(ds) {
    const body = A.modal(`Adoptar uma ontologia em ${ds.name}`, `
      <div class="small mb-2">Copia a ontologia da biblioteca para o dataset. Só é possível se a ontologia contiver todas as classes que o dataset já tem, com os mesmos ids e nomes
        (as classes originais nunca mudam); caso contrário usa uma correspondência.</div>
      <select class="form-select form-select-sm mb-2" id="afO">${L.ontologies.map(o => `<option value="${o.id}">${esc(o.name)} r${o.revision}</option>`).join('')}</select>
      <button class="btn btn-primary btn-sm" data-a="go">Adoptar</button> <span class="small text-danger" id="afM"></span>`, 'sm');
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      try { const r = await A.api('ont_adopt', {dataset_id: ds.id, ontology_id: +body.querySelector('#afO').value}); A.closeModal(); L = await A.api('ont_list'); drawList(); msg(`adoptada: ${r.added} classe(s) nova(s)`, 'ok'); }
      catch (e) { body.querySelector('#afM').textContent = e.message; }
    };
  }
  function aggForm() {
    const ps = L.projects.filter(p => p.can_refs);
    const body = A.modal('Novo dataset agregado', `
      <div class="small mb-2">Um agregado junta versões publicadas de outros datasets e colecções (imagens sem anotação) <b>por referência</b>: nenhuma imagem é copiada e as anotações
        são lidas das origens através das correspondências aceites. Para cada imagem e classe o PK distingue: completa, parcial, verificada ausente, não anotada e em conflito.</div>
      <div class="row g-2"><div class="col-md-6"><label class="form-label small mb-0">Projecto</label><select class="form-select form-select-sm" id="gfP">${ps.map(p => `<option value="${p.id}">${esc(p.name)}</option>`).join('')}</select></div>
        <div class="col-md-6"><label class="form-label small mb-0">Nome</label><input class="form-control form-control-sm" id="gfN" maxlength="120"></div>
        <div class="col-12"><label class="form-label small mb-0">Ontologia do agregado</label><select class="form-select form-select-sm" id="gfO"><option value="">vazia (define-a depois)</option>
          ${L.ontologies.map(o => `<option value="${o.id}">${esc(o.name)} r${o.revision} (biblioteca, ${esc(o.project)})</option>`).join('')}</select></div>
        <div class="col-12"><label class="form-label small mb-0">Descrição</label><textarea class="form-control form-control-sm" id="gfD" rows="2"></textarea></div>
        <div class="col-12"><button class="btn btn-primary btn-sm" data-a="go">Criar</button> <span class="small text-danger" id="gfM"></span></div></div>`);
    body.onclick = async ev => {
      if (!ev.target.closest('[data-a="go"]')) return;
      const o = body.querySelector('#gfO').value;
      try {
        const r = await A.api('agg_create', Object.assign({project_id: +body.querySelector('#gfP').value, name: body.querySelector('#gfN').value, description: body.querySelector('#gfD').value}, o ? {ontology_id: +o} : {}));
        A.closeModal(); A.go('datasets', {id: r.id});
      } catch (e) { body.querySelector('#gfM').textContent = e.message; }
    };
  }

  async function onClick(ev) {
    const t = ev.target;
    const g = t.closest('[data-go]');
    if (g) { const [k, v] = g.dataset.go.split('='); return A.go('ontologies', {[k]: v}); }
    const b = t.closest('[data-act]');
    if (!b) return;
    const ds = b.dataset.id ? L.datasets.find(d => d.id === +b.dataset.id) : null;
    switch (b.dataset.act) {
      case 'newOnt': return ontForm(null);
      case 'toLib': return ontForm(ds);
      case 'newMap': return mapForm(ds);
      case 'adopt': return adoptForm(ds);
      case 'newAgg': return aggForm();
      case 'addCls': return addRow('cls');
      case 'addRel': return addRow('rel');
      case 'rmRow': b.closest('tr').remove(); cur.doc = editorRead(); return;
      case 'saveOnt':
        try {
          const o = cur.ontology;
          const r = await A.api('ont_save', {id: o.id, name: el.querySelector('#onName').value, description: el.querySelector('#onDesc').value, ontology: editorRead(), base_revision: o.revision, note: el.querySelector('#onNote').value});
          view.rev = 0; await loadOnt(); msg(`guardada (r${r.revision})`, 'ok');
        } catch (e) { msg(e.message); }
        return;
      case 'saveDsOnt': {
        const d = cur.ds;
        try {
          await A.api('dataset_save', {id: d.id, name: d.name, modality: d.modality, tags: d.tags.join(', '), description: d.description, provenance: d.provenance, owner_id: d.owner_id, ontology: editorRead()});
          L = await A.api('ont_list'); await loadDsOnt(); msg('ontologia guardada', 'ok');
        } catch (e) { msg(e.message); }
        return;
      }
      case 'propose':
        try { const r = await A.api('map_propose', {id: cur.mapping.id, revision: cur.mapping.revision}); await loadMap(); msg(`${r.proposed} proposta(s) recalculada(s)`, 'ok'); } catch (e) { msg(e.message); }
        return;
      case 'acceptSure':
        if (!confirm(`Aceitar ${cur.sure.length} proposta(s) com confiança ≥ 90%?\n\n${cur.sure.map(r => `${r.source.name} → ${cur.target_classes.find(c => c.id === r.target)?.name} (${r.relation})`).join('\n')}`)) return;
        return decide(cur.sure.map(r => ({source_id: r.source.id, decision: 'set', target: r.target, relation: r.relation})));
      case 'decide': {
        const tr = b.closest('[data-row]'), sid = +tr.dataset.row, d = b.dataset.d;
        if (d !== 'set') return decide([{source_id: sid, decision: d}]);
        const tv = tr.querySelector('[data-k="target"]').value, rel = tr.querySelector('[data-k="relation"]').value;
        return decide([{source_id: sid, decision: 'set', relation: rel, target: tv === '' ? null : +tv}]);
      }
    }
  }
  A.register('ontologies', {render, destroy() { el = null; cur = null; L = null; }});
})();
