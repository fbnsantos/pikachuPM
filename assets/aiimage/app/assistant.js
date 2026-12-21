// AI Image → AI Assistant (Agentic Labeling): uma instrução em texto → plano → aprovação → execução → propostas por validar (api/aiimage_agentic.php).
//   #/assistant              execuções do dataset do contexto
//   #/assistant?new=1        nova execução: instrução, modelos, ferramentas, aprovação, limites
//   #/assistant?run=<uuid>   uma execução: planos (aprovar/rejeitar), passos com as tarefas, limites, registo e proveniência
// A página só pede; permissões, limites, plano e ferramentas são validados no PK. O agente nunca valida anotações: o que grava é proposta.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, P = {}, gen = 0, timer = null, O = null, D = null, logs = [], prov = null, armed = false;
  const ST = {queued: ['em fila', 'secondary'], running: ['a correr', 'primary'], awaiting: ['à espera de aprovação', 'warning text-dark'], done: ['concluída', 'success'], partial: ['parcial', 'info text-dark'], failed: ['falhada', 'danger'], cancelled: ['cancelada', 'dark'],
    pending: ['por decidir', 'warning text-dark'], approved: ['aprovado', 'success'], rejected: ['rejeitado', 'danger'], superseded: ['substituído', 'secondary'], starting: ['a preparar', 'secondary'], validated: ['validadas', 'success'], corrected: ['corrigidas', 'info text-dark']};
  const TOOL = {dataset_info: ['bi-info-circle', 'Resumo do dataset'], dataset_query: ['bi-funnel', 'Escolher imagens'], dino_index: ['bi-database-gear', 'Índice DINOv3'], similar_search: ['bi-images', 'Imagens semelhantes (DINOv3)'], detect: ['bi-binoculars', 'Detectar (Grounding DINO)'],
    segment: ['bi-stars', 'Segmentar (SAM 3)'], vlm_filter: ['bi-question-circle', 'Escolher por pergunta (VLM)'], vlm_classify: ['bi-tags', 'Classificar (VLM)'], vlm_verify: ['bi-patch-question', 'Verificar candidatas (VLM)'],
    propose: ['bi-plus-square-dotted', 'Gravar propostas'], request_review: ['bi-person-check', 'Pedir revisão'], planner: ['bi-diagram-3', 'Planeamento (VLM)']};
  const RES = {images: 'imagens', candidates: 'candidatas', saved: 'propostas gravadas', duplicates: 'repetidas', dropped: 'descartadas', rejected: 'rejeitadas', failed: 'falhadas', no: 'não', unsure: 'incertas', outside_version: 'fora da versão', truncated: 'cortado pelo limite'};
  const EX = ['Detecta as «{c}» nas imagens por anotar.', 'Detecta «{c}», verifica cada caixa e segmenta.', 'Procura imagens semelhantes às de «{c}» e propõe caixas.', 'Classifica as imagens por anotar em todas as classes.'];
  const final = s => ['done', 'partial', 'failed', 'cancelled'].includes(s);
  const badge = s => { const [t, c] = ST[s] || [s, 'secondary']; return `<span class="badge bg-${c}">${esc(t)}</span>`; };
  const tool = t => { const [i, n] = TOOL[t] || ['bi-gear', t]; return `<i class="bi ${i}"></i> ${esc(n)}`; };
  const ver = () => A.ctx?.version_id || null;
  const fail = e => { if (el) el.innerHTML = `<div class="alert alert-danger">${esc(e.message)} <a href="#/assistant">voltar</a></div>`; };
  const head = x => `<h4><i class="bi bi-chat-dots"></i> AI Assistant <span class="ai-meta fs-6">Agentic Labeling${x ? ' · ' + esc(x) : ''}</span></h4>`;

  async function render(container, data, params) {
    el = container.appendChild(document.createElement('div'));
    clearTimeout(timer);   // a mesma página com outros parâmetros não passa por destroy()
    P = params || {}; gen++; logs = []; prov = null; D = null; armed = false;
    el.addEventListener('click', onClick);
    if (P.run) return detail(true);
    if (!ver()) { el.innerHTML = head() + '<div class="ai-empty">Escolhe um dataset e uma versão no topo.</div>'; return; }
    return P.new ? form() : list();
  }
  function destroy() { gen++; clearTimeout(timer); el = null; }

  // ── execuções ──
  async function list() {
    const my = gen;
    el.innerHTML = head() + '<div class="ai-meta">A carregar…</div>';
    let r;
    try { r = await A.api('ag_runs', null, {version_id: ver()}); } catch (e) { return fail(e); }
    if (my !== gen) return;
    const can = r.caps.includes('run') && r.caps.includes('annotate');
    el.innerHTML = `${head()}
      <div class="ai-meta mb-3">Descreve o que queres anotar. O agente faz um plano, combina os modelos disponíveis (Grounding DINO, SAM 3, DINOv3, VLM) como tarefas nos servidores e grava <b>propostas por validar</b>: a decisão final é sempre de uma pessoa.</div>
      ${can ? '<a class="btn btn-primary mb-3" href="#/assistant?new=1"><i class="bi bi-plus-lg"></i> Nova execução</a>' : '<div class="ai-meta mb-3">O teu papel neste projecto permite ver as execuções, mas não lançá-las.</div>'}
      ${r.runs.length ? `<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Execução</th><th>Estado</th><th class="text-end">Propostas</th><th class="text-end">Tarefas</th><th>Quem</th><th>Quando</th></tr></thead><tbody>
        ${r.runs.map(x => `<tr><td><a href="#/assistant?run=${esc(x.uuid)}">${esc(x.name)}</a></td><td>${badge(x.status)}</td><td class="text-end">${x.usage.max_proposals}</td><td class="text-end">${x.usage.max_jobs}</td><td>${esc(x.created_by)}</td><td class="ai-meta">${esc(A.ago(x.created_at))}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="ai-empty">Ainda não há execuções neste dataset.</div>'}`;
  }

  // ── nova execução ──
  async function form() {
    const my = gen;
    el.innerHTML = head('nova execução') + '<div class="ai-meta">A carregar…</div>';
    try { O = await A.api('ag_options', null, {version_id: ver()}); } catch (e) { return fail(e); }
    if (my !== gen) return;
    if (O.agg) { el.innerHTML = head('nova execução') + '<div class="alert alert-warning">Um dataset agregado anota-se nas versões de origem. Escolhe uma delas no topo.</div>'; return; }
    if (!O.classes.length) { el.innerHTML = head('nova execução') + '<div class="alert alert-warning">Este dataset não tem classes: define primeiro a ontologia em Datasets.</div>'; return; }
    const sel = (k, label, none) => `<div class="col-md-6"><label class="form-label small mb-0">${label}</label><select class="form-select form-select-sm" name="${k}"><option value="">${none}</option>
      ${O.models[k].map((m, i) => `<option value="${i}" ${i === O.models[k].length - 1 ? 'selected' : ''}>${esc(m.name)} ${esc(m.version)}</option>`).join('')}</select></div>`;
    const nomod = !Object.values(O.models).some(m => m.length);
    el.innerHTML = `${head('nova execução')}<div class="mb-2"><a href="#/assistant"><i class="bi bi-arrow-left"></i> execuções</a></div>
      ${nomod ? '<div class="alert alert-warning">Nenhum modelo aprovado. Um administrador aprova-os em <a href="#/models">Models</a>.</div>' : ''}
      ${O.servers.some(s => s.builtin) ? '' : '<div class="alert alert-info">Nenhum dos teus servidores tem o pacote <b>pkagentic</b>: a execução fica em fila até um ter.</div>'}
      <form id="agF" style="max-width:900px">
        <label class="form-label fw-semibold mb-1">O que deve o agente fazer?</label>
        <textarea class="form-control" name="instruction" rows="3" maxlength="4000" placeholder="Ex.: ${esc(EX[1].replace('{c}', O.classes[0].name))}"></textarea>
        <div class="d-flex flex-wrap gap-1 my-2">${EX.map((x, i) => `<button type="button" class="btn btn-sm btn-outline-secondary py-0" data-a="ex" data-i="${i}">${esc(x.replace('{c}', O.classes[0].name))}</button>`).join('')}</div>
        <div class="ai-meta mb-3">Refere as classes pelo nome: ${O.classes.slice(0, 20).map(c => `<code>${esc(c.name)}</code>`).join(' ')}${O.classes.length > 20 ? ' …' : ''}. Podes dizer «por anotar», «até 100 imagens», «confiança mínima 40%», «sem revisão». A versão tem ${O.images} imagens.</div>
        <div class="row g-2 mb-3">${sel('detect', 'Detecção por texto (Grounding DINO)', 'não usar')}${sel('segment', 'Segmentação (SAM 3)', 'não usar')}${sel('vlm', 'Modelo visão-linguagem (verificar, classificar, planear)', 'não usar')}${sel('embed', 'Semelhança (DINOv3)', 'não usar')}</div>
        <div class="mb-3"><div class="form-check"><input class="form-check-input" type="radio" name="approve" value="plan" id="agP" checked><label class="form-check-label" for="agP">Mostrar-me o plano antes de executar</label></div>
          <div class="form-check"><input class="form-check-input" type="radio" name="approve" value="auto" id="agA"><label class="form-check-label" for="agA">Executar sem esperar por mim (dentro dos limites)</label></div></div>
        <details class="mb-3"><summary>Opções avançadas</summary><div class="border rounded p-3 mt-2">
          <div class="row g-2 mb-3"><div class="col-md-6"><label class="form-label small mb-0">Quem escreve o plano</label><select class="form-select form-select-sm" name="planner"><option value="auto">automático (VLM se houver, senão regras)</option><option value="rules">regras fixas</option><option value="vlm">só o VLM</option></select></div>
            <div class="col-md-6"><label class="form-label small mb-0">Motor</label><select class="form-select form-select-sm" name="engine"><option value="builtin">próprio (sem instalar nada)</option><option value="langgraph">LangGraph (receita «langgraph»)</option></select></div>
            <div class="col-md-6"><label class="form-label small mb-0">Servidor</label><select class="form-select form-select-sm" name="server_id"><option value="">automático</option>${O.servers.map(s => `<option value="${s.id}">${esc(s.name)}</option>`).join('')}</select></div>
            <div class="col-md-6"><label class="form-label small mb-0">Índice de semelhança</label><select class="form-select form-select-sm" name="index_version_id"><option value="">construir se for preciso</option>${O.indexes.map(x => `<option value="${x.id}">${esc(x.name)} v${esc(x.version)} (${x.count})</option>`).join('')}</select></div></div>
          <div class="small fw-semibold">Frase para os modelos, por classe <span class="ai-meta">(em inglês costuma resultar melhor)</span></div>
          <div class="row g-1 mb-3">${O.classes.slice(0, 40).map(c => `<div class="col-md-6 d-flex gap-1 align-items-center"><span class="small text-truncate" style="width:40%" title="${esc(c.name)}">${esc(c.name)}</span><input class="form-control form-control-sm" data-prompt="${c.id}" maxlength="100" placeholder="${esc(c.name)}"></div>`).join('')}</div>
          <div class="small fw-semibold">Ferramentas autorizadas</div>
          <div class="row g-1 mb-3">${O.tools.map(t => `<div class="col-md-6"><label class="small" title="${esc(t.description)}"><input type="checkbox" class="form-check-input me-1" data-tool="${esc(t.name)}" checked>${tool(t.name)}</label></div>`).join('')}</div>
          <div class="small fw-semibold">Limites</div>
          <div class="row g-2">${Object.entries(O.limits).map(([k, [mn, mx, df, l]]) => `<div class="col-md-6"><label class="form-label small mb-0">${esc(l)}</label><input type="number" class="form-control form-control-sm" data-lim="${k}" min="${mn}" max="${mx}" value="${df}"></div>`).join('')}</div></div></details>
        <button type="button" class="btn btn-primary" data-a="create"><i class="bi bi-play-fill"></i> Começar</button> <span id="agMsg" class="small text-danger"></span></form>`;
  }
  async function create(btn) {
    const f = el.querySelector('#agF'), m = el.querySelector('#agMsg'), cfg = {prompts: {}, tools: [...f.querySelectorAll('[data-tool]:checked')].map(x => x.dataset.tool)}, lim = {};
    for (const k of ['detect', 'segment', 'vlm', 'embed']) { const v = f[k].value, x = v === '' ? null : O.models[k][+v]; cfg[k] = x && {id: x.id, version: x.version}; }
    for (const k of ['planner', 'engine', 'approve', 'server_id', 'index_version_id']) cfg[k] = f[k].value || null;
    f.querySelectorAll('[data-prompt]').forEach(x => { if (x.value.trim()) cfg.prompts[x.dataset.prompt] = x.value.trim(); });
    f.querySelectorAll('[data-lim]').forEach(x => { lim[x.dataset.lim] = +x.value; });
    if (f.instruction.value.trim().length < 5) { m.textContent = 'Escreve a instrução.'; return; }
    btn.disabled = true; m.textContent = '';
    try { const r = await A.api('ag_create', {version_id: ver(), instruction: f.instruction.value, config: cfg, limits: lim}); A.go('assistant', {run: r.uuid}); }
    catch (e) { m.textContent = e.message; btn.disabled = false; }
  }

  // ── uma execução ──
  async function detail(first) {
    const my = gen;
    clearTimeout(timer);
    if (first) el.innerHTML = head() + '<div class="ai-meta">A carregar…</div>';
    try {
      const old = D && JSON.stringify(D);
      const [d, l] = await Promise.all([A.api('ag_get', null, {uuid: P.run}), A.api('ag_log', null, {uuid: P.run, after: logs.length ? logs[logs.length - 1].id : 0})]);
      if (my !== gen) return;
      logs = logs.concat(l.events); D = d;
      if (first && d.run.version_id !== ver()) A.ctxFollow({dataset_id: d.run.dataset_id, version_id: d.run.version_id});
      if (final(d.run.status) && d.run.usage.max_proposals && !prov) prov = await A.api('ag_provenance', null, {uuid: P.run});
      if (my !== gen) return;
      if (JSON.stringify(d) !== old || l.events.length) draw();
    } catch (e) { if (my !== gen) return; if (first) return fail(e); }
    if (D && !final(D.run.status)) timer = setTimeout(() => (document.hidden ? (timer = setTimeout(detail, 15000)) : detail()), D.run.status === 'awaiting' ? 10000 : 4000);
  }
  const cname = id => D.classes[id] || '#' + id;
  function arg(k, v) {
    const t = k === 'classes' ? v.map(cname).join(', ') : k === 'prompts' ? v.map(p => `«${p.text}» → ${cname(p.class_id)}`).join('; ') : Array.isArray(v) ? v.join(', ') : typeof v === 'boolean' ? (v ? 'sim' : 'não') : v;
    return `<span class="badge text-bg-light border fw-normal text-wrap text-start">${esc(k)}: ${esc(t)}</span>`;
  }
  const result = r => Object.entries(r || {}).filter(([k, v]) => RES[k] && v !== false && v !== null && (typeof v === 'number' || v === true)).map(([k, v]) => v === true ? RES[k] : `<b>${v}</b> ${RES[k]}`).join(' · ');
  const studio = (sha) => `#/annotation?version=${D.run.version_id}${sha ? '&sha=' + sha : ''}`;

  function planCard(p) {
    const calls = Object.fromEntries(D.calls.filter(c => c.plan === p.rev).map(c => [c.step, c])), can = D.caps.includes('run');
    return `<div class="border rounded p-3 mb-3 ${p.status === 'pending' ? 'border-warning border-2' : ''}" data-plan="${p.rev}">
      <div class="d-flex flex-wrap gap-2 align-items-center"><b>Plano ${p.rev}</b> ${badge(p.status)} <span class="ai-meta">${p.planner === 'rules' ? 'regras' : esc(p.planner)}${p.decided_by ? ' · decidido por ' + esc(p.decided_by) : ''}</span></div>
      <div class="small mb-2">${esc(p.plan.summary)}</div>
      <ol class="list-unstyled m-0">${p.plan.steps.map(s => { const c = calls[s.id]; return `<li class="border-top py-2" data-step="${s.id}"><div class="d-flex flex-wrap gap-2 align-items-center"><code>${s.id}</code><b class="small">${tool(s.tool)}</b> ${c ? badge(c.status) : ''}
          ${c?.job_uuid ? `<a class="small" href="#/jobs?job=${esc(c.job_uuid)}">tarefa</a>` : ''}${c?.result?.task_id ? `<a class="small" href="#/tasks?task=${+c.result.task_id}"><i class="bi bi-kanban"></i> abrir a revisão</a>` : ''}<span class="small ms-auto">${c ? result(c.result) : ''}</span></div>
        <div class="ai-meta">${esc(s.why)}</div><div class="d-flex flex-wrap gap-1">${Object.entries(s.args || {}).map(([k, v]) => arg(k, v)).join('')}</div>${c?.error ? `<div class="small text-danger">${esc(c.error)}</div>` : ''}</li>`; }).join('')}</ol>
      ${p.note ? `<div class="small mt-1"><i class="bi bi-chat-left-text"></i> ${esc(p.note)}</div>` : ''}
      ${p.status === 'pending' && D.run.status === 'awaiting' ? (can ? `<div class="mt-2 pt-2 border-top"><textarea class="form-control form-control-sm mb-2" id="agNote" rows="2" maxlength="1000" placeholder="Para pedir alterações, diz o que deve mudar"></textarea>
        <button class="btn btn-sm btn-success" data-a="approve" data-rev="${p.rev}"><i class="bi bi-check2"></i> Aprovar e executar</button> <button class="btn btn-sm btn-outline-danger" data-a="reject" data-rev="${p.rev}">Pedir outro plano</button></div>` : '<div class="ai-meta mt-2">À espera de alguém com permissão para executar.</div>') : ''}</div>`;
  }
  function draw() {
    const r = D.run, can = D.caps.includes('run'), note = el.querySelector('#agNote')?.value || '', open = el.querySelector('#agLogD')?.open;
    const planning = D.calls.filter(c => c.tool === 'planner');
    el.innerHTML = `${head(D.dataset)}<div class="mb-2"><a href="#/assistant"><i class="bi bi-arrow-left"></i> execuções</a></div>
      <div class="d-flex flex-wrap gap-2 align-items-center mb-1"><h5 class="m-0">${esc(r.name)}</h5><span id="agSt">${badge(r.status)}</span><span class="ms-auto d-flex gap-2">
        ${r.status === 'failed' && can ? '<button class="btn btn-sm btn-primary" data-a="resume"><i class="bi bi-arrow-clockwise"></i> Retomar</button>' : ''}
        ${!final(r.status) && can ? `<button class="btn btn-sm btn-outline-danger" data-a="cancel">${armed ? 'Confirmar: parar tudo' : 'Cancelar'}</button>` : ''}
        ${r.usage.max_proposals ? `<a class="btn btn-sm btn-primary" href="${studio()}"><i class="bi bi-bounding-box"></i> Rever no Annotation Studio</a>` : ''}</span></div>
      <blockquote class="border-start border-3 ps-2 my-2" style="white-space:pre-wrap">${esc(r.instruction)}</blockquote>
      <div class="ai-meta mb-2">Lançada por ${esc(r.created_by)} · ${esc(A.ago(r.created_at))} · motor ${esc(r.config.engine)} · <a href="#/jobs?job=${esc(r.job_uuid)}">tarefa do motor</a>${['detect', 'segment', 'vlm', 'embed'].filter(k => r.config[k]).map(k => ' · ' + esc(r.config[k].id)).join('')}</div>
      <div id="agMsg" class="small text-danger"></div>
      ${r.error ? `<div class="alert alert-${r.status === 'partial' ? 'warning' : 'danger'} py-2">${esc(r.error)}</div>` : ''}
      ${r.summary ? `<div class="alert alert-light border py-2 small" style="white-space:pre-wrap">${esc(r.summary.split('\n')[0])}</div>` : ''}
      ${D.plans.length ? [...D.plans].reverse().map(planCard).join('') : `<div class="ai-empty">${final(r.status) ? 'Sem plano.' : 'O motor está a preparar o plano…'}</div>`}
      ${planning.length ? `<div class="ai-meta mb-2">Planeamento por VLM: ${planning.map(c => `${badge(c.status)}${c.job_uuid ? ` <a href="#/jobs?job=${esc(c.job_uuid)}">tarefa</a>` : ''}`).join(' ')}</div>` : ''}
      <div class="border rounded p-3 mb-3"><b>Limites</b>${Object.entries(r.limits).map(([k, m]) => k === 'max_images' ? '' : A.row(esc((LBL[k] || k)), 100 * (r.usage[k] || 0) / m, `${Math.round(r.usage[k] || 0)} / ${m}`)).join('')}</div>
      ${prov ? `<div class="border rounded p-3 mb-3" id="agProv"><b>Proveniência</b> <span class="ai-meta">${prov.total} anotações · estado actual: ${Object.entries(prov.by_status).map(([k, n]) => `${badge(k)} ${n}`).join(' ')}</span>
        <div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr><th>Imagem</th><th>Classe</th><th>Tipo</th><th>Modelo</th><th class="text-end">Confiança</th><th>Origem</th><th>Agora</th></tr></thead><tbody>${prov.items.map(x => `<tr><td><a href="${studio(x.image)}"><code>${esc(x.image.slice(0, 10))}</code></a></td><td>${esc(cname(x.class_id))}</td><td>${esc(x.type)}</td>
          <td>${esc(x.model)} ${esc(x.model_version)}</td><td class="text-end">${x.confidence == null ? '' : x.confidence.toFixed(2)}</td><td>plano ${x.plan}, ${esc(x.step)}${x.job_uuid ? ` · <a href="#/jobs?job=${esc(x.job_uuid)}">tarefa</a>` : ''}</td><td>${x.status ? badge(x.status) : '—'}</td></tr>`).join('')}</tbody></table></div>
        ${prov.page ? '<button class="btn btn-sm btn-outline-secondary" data-a="pprev">« anteriores</button> ' : ''}${(prov.page + 1) * 50 < prov.total ? '<button class="btn btn-sm btn-outline-secondary" data-a="pnext">seguintes »</button>' : ''}</div>` : ''}
      <details id="agLogD" ${open ?? !final(r.status) ? 'open' : ''}><summary>Registo (${logs.length})</summary><div class="small border rounded p-2 mt-1" id="agLog" style="max-height:320px;overflow:auto;font-family:monospace">${logs.slice(-500).map(e => `<div class="${e.level === 'error' ? 'text-danger' : e.level === 'warn' ? 'text-warning-emphasis' : ''}"><span class="ai-meta">${esc(e.at)}</span> [${esc(e.kind)}] ${esc(e.message)}</div>`).join('')}</div></details>`;
    const n = el.querySelector('#agNote'), g = el.querySelector('#agLog');
    if (n) n.value = note;
    g.scrollTop = g.scrollHeight;
  }
  const LBL = {max_iterations: 'planos', max_calls: 'chamadas de ferramentas', max_jobs: 'tarefas', max_image_ops: 'imagens processadas', max_proposals: 'propostas', max_minutes: 'minutos do motor'};

  async function post(action, body, btn) {
    btn.disabled = true;
    try { await A.api(action, Object.assign({uuid: P.run}, body)); prov = null; await detail(); }
    catch (e) { const m = el?.querySelector('#agMsg'); if (m) m.textContent = e.message; btn.disabled = false; }
  }
  async function onClick(ev) {
    const b = ev.target.closest('[data-a]');
    if (!b) return;
    const a = b.dataset.a;
    if (a === 'ex') el.querySelector('[name="instruction"]').value = b.textContent;
    else if (a === 'create') create(b);
    else if (a === 'approve') post('ag_plan_decide', {rev: +b.dataset.rev, decision: 'approve', note: el.querySelector('#agNote').value}, b);
    else if (a === 'reject') post('ag_plan_decide', {rev: +b.dataset.rev, decision: 'reject', note: el.querySelector('#agNote').value}, b);
    else if (a === 'resume') post('ag_resume', {}, b);
    else if (a === 'cancel') { if (!armed) { armed = true; b.textContent = 'Confirmar: parar tudo'; } else { armed = false; post('ag_cancel', {}, b); } }
    else if (a === 'pnext' || a === 'pprev') { try { prov = await A.api('ag_provenance', null, {uuid: P.run, page: prov.page + (a === 'pnext' ? 1 : -1)}); draw(); } catch (e) {} }
  }
  A.register('assistant', {render, destroy});
})();
