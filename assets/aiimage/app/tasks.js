// AI Image → Tasks & Review: fluxo colaborativo de anotação e revisão de um dataset (api/aiimage_workflow.php).
//   #/tasks                    tarefas do dataset do contexto (abertas/fechadas), as minhas contagens e o progresso
//   #/tasks?task=7             uma tarefa: imagens por estado/pessoa, atribuir, submeter, aprovar/devolver, abrir no Annotation Studio
//   #/tasks?view=metrics       indicadores de progresso e qualidade do dataset
// As tarefas criam-se no Data Explorer (selecção → «Criar tarefa») ou aqui com as imagens da versão que ainda não estão em nenhuma tarefa.
// Todas as regras são do servidor; esta página só mostra e pede.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, WF = null, P = {}, gen = 0, T = null, sel = new Set(), selAll = false, who = null;
  const dsId = () => A.ctx?.dataset_id || null, verId = () => A.ctx?.version_id || null;

  async function render(container, data, params) {
    el = container.appendChild(document.createElement('div'));
    P = params || {};
    const my = ++gen;
    try { WF = await A.wf(); } catch (e) { el.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    if (my !== gen) return;
    WF.css();
    el.addEventListener('click', onClick);
    if (P.task) return detail(+P.task);
    if (!dsId()) { el.innerHTML = '<h4><i class="bi bi-kanban"></i> Tasks & Review</h4><div class="ai-empty">Escolhe um dataset e uma versão no topo.</div>'; return; }
    return P.view === 'metrics' ? metrics() : list();
  }
  function destroy() { gen++; el = null; T = null; sel = new Set(); }
  const tabs = on => `<ul class="nav nav-tabs mb-3"><li class="nav-item"><a class="nav-link${on === 'list' ? ' active' : ''}" href="#/tasks">Tarefas</a></li>
    <li class="nav-item"><a class="nav-link${on === 'metrics' ? ' active' : ''}" href="#/tasks?view=metrics">Progresso e qualidade</a></li></ul>`;

  // ── lista ──
  async function list() {
    el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    const st = P.status === 'closed' ? 'closed' : 'open';
    let r;
    try { r = await A.api('wf_tasks', null, {dataset_id: dsId(), status: st}); } catch (e) { el.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    if (!el) return;
    const canReview = r.caps.includes('review');
    el.innerHTML = `<h4><i class="bi bi-kanban"></i> Tasks & Review <span class="ai-meta fs-6">${esc(r.dataset.name)}</span></h4>
      <div class="ai-meta mb-2">Distribui imagens por anotadores, acompanha o estado de cada uma (por anotar → em curso → propostas → em revisão → aprovada/devolvida) e publica a versão depois da revisão.</div>
      ${tabs('list')}
      <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
        <div class="btn-group btn-group-sm"><a class="btn btn-${st === 'open' ? 'primary' : 'outline-primary'}" href="#/tasks">abertas</a><a class="btn btn-${st === 'closed' ? 'primary' : 'outline-primary'}" href="#/tasks?status=closed">fechadas</a></div>
        ${canReview && verId() ? '<button class="btn btn-sm btn-outline-primary ms-auto" data-a="newAll"><i class="bi bi-plus-lg"></i> Tarefa com as imagens da versão sem tarefa</button>' : ''}
        <a class="btn btn-sm btn-outline-secondary${canReview && verId() ? '' : ' ms-auto'}" href="#/explorer" title="Selecciona imagens no Data Explorer e usa «Criar tarefa»"><i class="bi bi-grid-3x3-gap"></i> Escolher imagens no Data Explorer</a></div>
      ${r.tasks.length ? `<div class="ai-grid">${r.tasks.map(card).join('')}</div>` : `<div class="ai-empty">Nenhuma tarefa ${st === 'open' ? 'aberta' : 'fechada'} neste dataset.</div>`}`;
  }
  function card(t) {
    const m = t.mine || {}, a = m.assigned || {};
    const todo = (a.unlabelled || 0) + (a.in_progress || 0) + (a.proposed || 0) + (a.rejected || 0);
    return `<div class="ai-card"><h6><i class="bi bi-kanban"></i> <a href="#/tasks?task=${t.id}">${esc(t.name)}</a> ${WF.prio(t.priority)}${t.status === 'closed' ? ' <span class="badge bg-secondary">fechada</span>' : ''}</h6>
      <div class="ai-meta">${t.total} imagens · ${t.done_pct}% aprovadas${t.due_date ? ` · prazo <span class="${t.overdue ? 'text-danger fw-semibold' : ''}">${esc(String(t.due_date).slice(0, 10))}</span>` : ''}${t.reviewer ? ' · revisor ' + esc(t.reviewer) : ''}${t.four_eyes ? ' · dupla verificação' : ''}</div>
      ${WF.bar(t.counts, {legend: true})}
      ${t.description ? `<div class="small">${esc(t.description)}</div>` : ''}
      <div class="ai-meta">Criada por ${esc(t.created_by)} · ${esc(A.ago(t.created_at))}</div>
      <div class="ai-actions">
        <a class="btn btn-sm btn-primary" href="#/tasks?task=${t.id}">Abrir</a>
        ${todo ? `<a class="btn btn-sm btn-outline-primary" href="${studio(t, {wf_assignee: 'me', wf_state: ['unlabelled', 'in_progress', 'proposed', 'rejected']})}"><i class="bi bi-bounding-box"></i> Anotar as minhas (${todo})</a>` : ''}
        ${m.to_review ? `<a class="btn btn-sm btn-outline-success" href="${studio(t, {wf_state: ['review']})}"><i class="bi bi-check2-square"></i> Rever (${m.to_review})</a>` : ''}</div></div>`;
  }
  const studio = (t, f, sha) => `#/annotation?version=${t.version_id}&f=${encodeURIComponent(JSON.stringify(Object.assign({wf_task: t.id}, f || {})))}${sha ? '&sha=' + sha : ''}`;

  // ── indicadores ──
  async function metrics() {
    el.innerHTML = `<h4><i class="bi bi-kanban"></i> Tasks & Review</h4>${tabs('metrics')}<div id="tkM"></div>`;
    await WF.metrics(el.querySelector('#tkM'), verId() ? {version_id: verId()} : {dataset_id: dsId()});
  }

  // ── uma tarefa ──
  async function detail(id, keep) {
    const q = {task_id: id, page: keep?.page || 0};
    if (keep?.state) q.state = keep.state;
    if (keep?.assignee) q.assignee = keep.assignee;
    let r;
    try { r = await A.api('wf_task_get', null, q); } catch (e) { el.innerHTML = `<div class="alert alert-danger">${esc(e.message)} <a href="#/tasks">voltar</a></div>`; return; }
    if (!el) return;
    T = {r, id, state: keep?.state || '', assignee: keep?.assignee || '', page: keep?.page || 0};
    if (r.scope.dataset_id && r.scope.dataset_id !== dsId()) A.ctxFollow({dataset_id: r.scope.dataset_id, version_id: r.scope.version_id});
    draw();
  }
  function draw() {
    const {r} = T, t = r.task, canReview = r.scope.caps.includes('review'), canAnn = r.scope.caps.includes('annotate');
    const stateChips = ['', ...WF.ORDER].map(k => `<button class="btn btn-sm btn-${T.state === k ? 'dark' : 'outline-secondary'} py-0" data-a="fstate" data-v="${k}">${k ? esc(WF.STATES[k][0]) + ` <b>${t.counts[k]}</b>` : 'todas ' + `<b>${t.total}</b>`}</button>`).join(' ');
    const people = r.by_user.map(u => `<button class="btn btn-sm btn-${T.assignee === (u.id ? String(u.id) : 'none') ? 'dark' : 'outline-secondary'} py-0" data-a="fasg" data-v="${u.id || 'none'}">${esc(u.name)} <b>${Object.values(u.counts).reduce((n, x) => n + x, 0)}</b></button>`).join(' ');
    el.innerHTML = `<div class="d-flex flex-wrap align-items-center gap-2 mb-1"><a href="#/tasks"><i class="bi bi-arrow-left"></i> tarefas</a>
        <h4 class="m-0"><i class="bi bi-kanban"></i> ${esc(t.name)}</h4> ${WF.prio(t.priority)} ${t.status === 'closed' ? '<span class="badge bg-secondary">fechada</span>' : ''}
        <span class="ms-auto d-flex gap-2">${canReview ? `<button class="btn btn-sm btn-outline-secondary" data-a="edit"><i class="bi bi-pencil"></i> Editar</button>
          <button class="btn btn-sm btn-outline-${t.status === 'open' ? 'danger' : 'success'}" data-a="${t.status === 'open' ? 'close' : 'open'}">${t.status === 'open' ? 'Fechar tarefa' : 'Reabrir tarefa'}</button>` : ''}
          <a class="btn btn-sm btn-primary" href="${studio({id: t.id, version_id: r.scope.version_id}, {})}"><i class="bi bi-bounding-box"></i> Abrir no Annotation Studio</a></span></div>
      <div class="ai-meta mb-2">${esc(t.description)}${t.due_date ? ` · prazo <span class="${t.overdue ? 'text-danger fw-semibold' : ''}">${esc(String(t.due_date).slice(0, 10))}</span>` : ''}${t.reviewer ? ' · revisor ' + esc(t.reviewer) : ''}${t.four_eyes ? ' · dupla verificação' : ''} · criada por ${esc(t.created_by)}</div>
      ${WF.bar(t.counts, {legend: true})}
      <div class="d-flex flex-wrap gap-1 mt-3 mb-1">${stateChips}</div><div class="d-flex flex-wrap gap-1 mb-2">${people}</div>
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2 p-2 border rounded bg-light" id="tkSel">
        <label class="small mb-0"><input type="checkbox" class="form-check-input me-1" data-a="selpage"> esta página</label>
        <button class="btn btn-sm btn-outline-secondary py-0" data-a="selall" title="Todas as imagens do filtro actual (estado/pessoa)">todas as ${T.state || T.assignee ? 'do filtro' : t.total}</button>
        <span class="small" id="tkSelN"></span><span class="vr"></span>
        ${canReview && t.status === 'open' ? '<button class="btn btn-sm btn-outline-primary" data-a="assign"><i class="bi bi-people"></i> Atribuir…</button><button class="btn btn-sm btn-outline-secondary" data-a="prio"><i class="bi bi-flag"></i> Prioridade</button>' : ''}
        ${canAnn && t.status === 'open' ? '<button class="btn btn-sm btn-primary" data-a="submit"><i class="bi bi-send-check"></i> Submeter para revisão</button>' : ''}
        ${canReview && t.status === 'open' ? `<button class="btn btn-sm btn-success" data-a="approve"><i class="bi bi-check2-circle"></i> Aprovar</button><button class="btn btn-sm btn-outline-danger" data-a="reject"><i class="bi bi-arrow-return-left"></i> Devolver</button>
          <button class="btn btn-sm btn-outline-secondary" data-a="reopen">Reabrir imagens</button><button class="btn btn-sm btn-outline-warning" data-a="props" title="Aceitar ou rejeitar em lote as propostas automáticas das imagens seleccionadas"><i class="bi bi-intersect"></i> Propostas…</button>` : ''}
        <span class="small" id="tkMsg"></span></div>
      ${r.items.length ? `<div class="d-grid gap-2" style="grid-template-columns:repeat(auto-fill,minmax(230px,1fr))">${r.items.map(itemCard).join('')}</div>` : '<div class="ai-empty">Nenhuma imagem com este filtro.</div>'}
      <div class="d-flex gap-2 mt-3">${T.page ? '<button class="btn btn-sm btn-outline-secondary" data-a="prev">« anteriores</button>' : ''}${r.more ? '<button class="btn btn-sm btn-outline-secondary" data-a="more">seguintes »</button>' : ''}</div>`;
    selUi();
  }
  function itemCard(it) {
    const th = it.v?.thumb?.status === 'ready' ? `<img src="${esc(it.v.thumb.url)}" loading="lazy" alt="" style="width:100%;height:110px;object-fit:contain;background:#1112;border-radius:4px">` : '<div style="height:110px;background:#1112;border-radius:4px"></div>';
    const f = it.facts;
    return `<div class="border rounded p-2 small ${sel.has(it.sha256) ? 'bg-primary-subtle' : 'bg-white'}" data-sha="${it.sha256}">
      <div class="d-flex align-items-start gap-1"><input type="checkbox" class="form-check-input mt-1" data-a="pick" ${sel.has(it.sha256) ? 'checked' : ''}><div class="flex-grow-1" style="min-width:0">${th}</div></div>
      <div class="text-truncate mt-1" title="${esc(it.name)}">${esc(String(it.name).split('/').pop())}</div>
      <div class="d-flex flex-wrap gap-1 align-items-center">${WF.badge(it.state)} ${it.priority > 1 ? WF.prio(it.priority) : ''}${it.comments[1] ? `<span class="badge bg-warning text-dark" title="comentários por resolver">${it.comments[1]} <i class="bi bi-chat-left-text"></i></span>` : it.comments[0] ? `<span class="ai-meta"><i class="bi bi-chat-left-text"></i> ${it.comments[0]}</span>` : ''}</div>
      <div class="ai-meta">${it.assignee ? esc(it.assignee.name) : 'sem atribuição'} · ${f.human} por rever · ${f.validated} validadas${f.proposals ? ` · <b class="text-warning">${f.proposals} propostas</b>` : ''}</div>
      <a class="small" href="${studio({id: T.id, version_id: T.r.scope.version_id}, {}, it.sha256)}">abrir no Studio</a></div>`;
  }
  function selUi() {
    const n = selAll ? T.r.task.total : sel.size, b = el?.querySelector('#tkSelN');
    if (b) b.textContent = n ? `${selAll ? 'todas as do filtro' : n + ' seleccionada(s)'}` : '';
  }
  const body = () => selAll ? {task_id: T.id, all: true, filter: Object.assign({}, T.state ? {state: [T.state]} : {}, T.assignee ? {assignee: T.assignee} : {})} : {task_id: T.id, shas: [...sel]};
  const msg = (h, ok) => { const m = el?.querySelector('#tkMsg'); if (m) { m.className = 'small ' + (ok ? 'text-success' : 'text-danger'); m.innerHTML = h; } };
  const reload = () => { sel = new Set(); selAll = false; return detail(T.id, {state: T.state, assignee: T.assignee, page: T.page}); };

  async function act(action, extra, done) {
    if (!selAll && !sel.size) { msg('Selecciona imagens primeiro.'); return; }
    try {
      const r = await A.api(action, Object.assign(body(), extra || {}));
      const bl = r.blocked || [];
      await reload();
      msg(`${esc(done(r))}${bl.length ? ` <span class="text-warning">· ${bl.length} não ${bl.length === 1 ? 'foi' : 'foram'}: ${esc(bl[0].reason)}${bl.length > 1 ? '…' : ''}</span>` : ''}`, true);
    } catch (e) { msg(esc(e.message)); }
  }

  async function people(role) {
    who = who || await A.api('wf_assignees', null, {version_id: T.r.scope.version_id});
    return who.users.filter(u => u[role]);
  }
  async function assignForm() {
    const us = await people('annotate'), rv = await people('review');
    const mb = A.modal('Atribuir imagens', `<div class="small mb-2">${selAll ? 'Todas as imagens do filtro' : sel.size + ' imagem(ns)'}. Com várias pessoas, as imagens repartem-se igualmente.</div>
      <div class="border rounded p-2 mb-2" style="max-height:160px;overflow:auto">${us.map(u => `<label class="d-block small"><input type="checkbox" class="form-check-input me-1" data-u="${u.id}">${esc(u.name)}</label>`).join('')}</div>
      <label class="form-label small mb-0">Revisor</label><select class="form-select form-select-sm mb-2" id="tkR"><option value="">— não alterar —</option><option value="0">qualquer pessoa que possa rever</option>${rv.map(u => `<option value="${u.id}">${esc(u.name)}</option>`).join('')}</select>
      <div class="d-flex gap-2"><button class="btn btn-primary btn-sm" id="tkAsg">Atribuir</button><button class="btn btn-outline-secondary btn-sm" id="tkUn">Tirar atribuição</button><span class="small" id="tkAm"></span></div>`, 'sm');
    const go = async (un) => {
      const ids = [...mb.querySelectorAll('[data-u]:checked')].map(x => +x.dataset.u), rev = mb.querySelector('#tkR').value;
      const ex = {};
      if (un) ex.unassign = true; else if (ids.length) ex.assignees = ids;
      if (rev !== '') ex.reviewer_id = +rev || null;
      if (!Object.keys(ex).length) { mb.querySelector('#tkAm').textContent = 'Escolhe pessoas ou um revisor.'; return; }
      try { await A.api('wf_assign', Object.assign(body(), ex)); A.closeModal(); await reload(); msg('Atribuição guardada.', true); } catch (e) { const m = mb.querySelector('#tkAm'); m.className = 'small text-danger'; m.textContent = e.message; }
    };
    mb.querySelector('#tkAsg').onclick = () => go(false);
    mb.querySelector('#tkUn').onclick = () => go(true);
  }
  function prioForm() {
    const mb = A.modal('Prioridade', `<select class="form-select form-select-sm mb-2" id="tkP">${WF.PRIO.map((p, i) => `<option value="${i}"${i === 1 ? ' selected' : ''}>${p}</option>`).join('')}<option value="">igual à da tarefa</option></select>
      <button class="btn btn-primary btn-sm" id="tkPg">Aplicar</button> <span class="small text-danger" id="tkPm"></span>`, 'sm');
    mb.querySelector('#tkPg').onclick = async () => {
      const v = mb.querySelector('#tkP').value;
      try { await A.api('wf_assign', Object.assign(body(), {priority: v === '' ? null : +v})); A.closeModal(); await reload(); msg('Prioridade guardada.', true); } catch (e) { mb.querySelector('#tkPm').textContent = e.message; }
    };
  }
  function propsForm() {
    const mb = A.modal('Propostas automáticas', `<div class="small mb-2">Decide as propostas por decidir das imagens seleccionadas. <b>Nada é aceite automaticamente</b>: isto é a tua decisão.
      ${T.r.scope.caps.includes('review') ? 'Aceitar valida as propostas.' : 'Aceitar adopta-as como anotações tuas.'}</div>
      <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small mb-0">confiança mínima</label><input type="number" class="form-control form-control-sm" id="tkMin" min="0" max="1" step="0.05" value="0.5"></div>
      <div class="col-6"><label class="form-label small mb-0">confiança máxima (exclusiva)</label><input type="number" class="form-control form-control-sm" id="tkMax" min="0" max="1.01" step="0.05" placeholder="sem limite"></div></div>
      <div class="d-flex gap-2"><button class="btn btn-success btn-sm" data-d="accept">Aceitar</button><button class="btn btn-outline-danger btn-sm" data-d="reject">Rejeitar</button><span class="small" id="tkPrm"></span></div>`, 'sm');
    mb.onclick = async ev => {
      const b = ev.target.closest('[data-d]');
      if (!b) return;
      const f = {}, mn = mb.querySelector('#tkMin').value, mx = mb.querySelector('#tkMax').value;
      if (mn !== '') f.min_confidence = +mn;
      if (mx !== '') f.max_confidence = +mx;
      const m = mb.querySelector('#tkPrm');
      try {
        const b0 = body(), req = {version_id: T.r.scope.version_id, decision: b.dataset.d, task_id: T.id};
        if (b0.all) { req.all = true; req.filter = Object.assign({}, b0.filter, f); } else { req.shas = b0.shas; req.filter = f; }   // o mesmo `filter` serve para escolher imagens (estado/pessoa) e propostas (confiança)
        const r = await A.api('wf_proposals', req);
        m.className = 'small text-success'; m.textContent = `${r.decided} proposta(s) em ${r.images} imagem(ns)${r.failed.length ? ' · ' + r.failed.length + ' falharam' : ''}.`;
        await reload();
      } catch (e) { m.className = 'small text-danger'; m.textContent = e.message; }
    };
  }
  function editForm() {
    const t = T.r.task;
    const mb = A.modal('Editar tarefa', `<label class="form-label small mb-0">Nome</label><input class="form-control form-control-sm mb-2" id="teN" value="${esc(t.name)}" maxlength="120">
      <label class="form-label small mb-0">Descrição</label><textarea class="form-control form-control-sm mb-2" id="teD" rows="2" maxlength="1000">${esc(t.description)}</textarea>
      <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small mb-0">Prioridade</label><select class="form-select form-select-sm" id="teP">${WF.PRIO.map((p, i) => `<option value="${i}"${i === t.priority ? ' selected' : ''}>${p}</option>`).join('')}</select></div>
      <div class="col-6"><label class="form-label small mb-0">Prazo</label><input type="date" class="form-control form-control-sm" id="teDue" value="${esc(String(t.due_date || '').slice(0, 10))}"></div></div>
      <label class="form-check small"><input type="checkbox" class="form-check-input" id="teF"${t.four_eyes ? ' checked' : ''}> dupla verificação</label>
      <button class="btn btn-primary btn-sm mt-2" id="teGo">Guardar</button> <span class="small text-danger" id="teM"></span>`, 'sm');
    mb.querySelector('#teGo').onclick = async () => {
      try {
        await A.api('wf_task_update', {task_id: T.id, name: mb.querySelector('#teN').value, description: mb.querySelector('#teD').value, priority: +mb.querySelector('#teP').value,
                                       due_date: mb.querySelector('#teDue').value || null, four_eyes: mb.querySelector('#teF').checked});
        A.closeModal(); await reload();
      } catch (e) { mb.querySelector('#teM').textContent = e.message; }
    };
  }

  async function onClick(ev) {
    const b = ev.target.closest('[data-a]');
    if (!b || !el) return;
    const a = b.dataset.a;
    if (a === 'newAll') {   // as imagens da versão que ainda não estão em nenhuma tarefa aberta
      return WF.createTask({version_id: verId(), body: {all: true, filter: {wf_none: true}}, count: null, done: r => { location.hash = '#/tasks?task=' + r.task.id; }});
    }
    if (!T) return;
    if (a === 'fstate') { return detail(T.id, {state: b.dataset.v, assignee: T.assignee}); }
    if (a === 'fasg') { return detail(T.id, {state: T.state, assignee: T.assignee === b.dataset.v ? '' : b.dataset.v}); }
    if (a === 'prev') return detail(T.id, {state: T.state, assignee: T.assignee, page: T.page - 1});
    if (a === 'more') return detail(T.id, {state: T.state, assignee: T.assignee, page: T.page + 1});
    if (a === 'pick') {
      const sha = b.closest('[data-sha]').dataset.sha;
      selAll = false;
      if (b.checked) sel.add(sha); else sel.delete(sha);
      b.closest('[data-sha]').classList.toggle('bg-primary-subtle', b.checked);
      return selUi();
    }
    if (a === 'selpage') { selAll = false; el.querySelectorAll('[data-sha]').forEach(c => { const on = b.checked; if (on) sel.add(c.dataset.sha); else sel.delete(c.dataset.sha); c.querySelector('[data-a="pick"]').checked = on; c.classList.toggle('bg-primary-subtle', on); }); return selUi(); }
    if (a === 'selall') { selAll = true; sel = new Set(); el.querySelectorAll('[data-a="pick"]').forEach(c => { c.checked = true; }); return selUi(); }
    if (a === 'assign') { if (!selAll && !sel.size) return msg('Selecciona imagens primeiro.'); return assignForm(); }
    if (a === 'prio') { if (!selAll && !sel.size) return msg('Selecciona imagens primeiro.'); return prioForm(); }
    if (a === 'props') { if (!selAll && !sel.size) return msg('Selecciona imagens primeiro.'); return propsForm(); }
    if (a === 'edit') return editForm();
    if (a === 'close' || a === 'open') {
      if (a === 'close' && !confirm('Fechar a tarefa? As imagens e o histórico mantêm-se; deixam de contar como «em tarefa».')) return;
      try { await A.api('wf_task_update', {task_id: T.id, status: a === 'close' ? 'closed' : 'open'}); await reload(); } catch (e) { msg(esc(e.message)); }
      return;
    }
    if (a === 'submit') return act('wf_submit', {}, r => `${r.submitted} imagem(ns) submetida(s) para revisão`);
    if (a === 'approve') {
      if (!selAll && !sel.size) return msg('Selecciona imagens primeiro.');
      return act('wf_decide', {decision: 'approve'}, r => `${r.decided} imagem(ns) aprovada(s)`);
    }
    if (a === 'reject') {
      if (!selAll && !sel.size) return msg('Selecciona imagens primeiro.');
      const note = prompt('O que deve o anotador corrigir? (obrigatório)');
      if (!note) return;
      return act('wf_decide', {decision: 'reject', note}, r => `${r.decided} imagem(ns) devolvida(s)`);
    }
    if (a === 'reopen') return act('wf_decide', {decision: 'reopen'}, r => `${r.decided} imagem(ns) reaberta(s)`);
  }

  A.register('tasks', {render, destroy});
})();
