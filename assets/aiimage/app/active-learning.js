// AI Image → Active Learning: escolher o que anotar ou rever a seguir, com os motivos, e medir os modelos antes e depois (api/aiimage_active.php).
//   #/active-learning                ciclos do dataset do contexto
//   #/active-learning?new=1          ciclo novo: estratégias, pesos, previsões, tarefas e medição
//   #/active-learning?cycle=<uuid>   um ciclo: progresso, resultado por estratégia, antes/depois, imagens escolhidas com os motivos
// O conjunto de teste fica sempre de fora: quem garante isso é o PK, esta página só o mostra.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, P = {}, gen = 0, timer = null, O = null, D = null, I = null, F = {strategy: '', purpose: '', page: 0}, who = null, armed = false;
  const ST = {scoring: ['a calcular', 'primary'], importing: ['a importar', 'primary'], tasking: ['a criar tarefas', 'primary'], ready: ['à espera de tarefas', 'warning text-dark'], tasked: ['em revisão humana', 'info text-dark'], closed: ['fechado', 'success'],
    failed: ['falhado', 'danger'], cancelled: ['cancelado', 'dark'], predicting: ['o modelo está a processar', 'primary'], launching: ['a lançar', 'primary'], measuring: ['a medir', 'primary']};
  const EST = Object.assign({}, ST, {ready: ['pronta', 'success']});
  const PRE = {start: ['Começar a anotar', {diversity: 2, rare_classes: 1, uncertainty: 1}, 'unannotated'], improve: ['Melhorar um modelo', {uncertainty: 2, disagreement: 2, rare_classes: 1, diversity: 1}, 'all'],
    quality: ['Controlar a qualidade', {label_errors: 2, missing_objects: 2, outliers: 1}, 'annotated']};
  const NEED = {preds: 'previsões de um modelo', preds2: 'previsões de dois modelos', index: 'um índice de embeddings'};
  const PH = {before: 'Antes', after: 'Depois'};
  const badge = (s, m = ST) => { const [t, c] = m[s] || [s, 'secondary']; return `<span class="badge bg-${c}">${esc(t)}</span>`; };
  const ver = () => A.ctx?.version_id || null;
  const pc = v => v === null || v === undefined ? '—' : (100 * v).toFixed(1).replace('.', ',') + '%';
  const fail = e => { if (el) el.innerHTML = `<div class="alert alert-danger">${esc(e.message)} <a href="#/active-learning">voltar</a></div>`; };
  const head = x => `<h4><i class="bi bi-arrow-repeat"></i> Active Learning${x ? ` <span class="ai-meta fs-6">${esc(x)}</span>` : ''}</h4>`;
  const back = '<div class="mb-2"><a href="#/active-learning"><i class="bi bi-arrow-left"></i> ciclos</a></div>';
  const delta = (a, b) => { if (a === null || b === null || a === undefined || b === undefined) return ''; const d = 100 * (b - a), z = Math.abs(d) < .05;
    return `<span class="badge ${z ? 'text-bg-light border' : d > 0 ? 'bg-success' : 'bg-danger'}">${z ? '= 0' : (d > 0 ? '▲ +' : '▼ −') + Math.abs(d).toFixed(1).replace('.', ',')}</span>`; };

  async function render(container, data, params) {
    el = container.appendChild(document.createElement('div'));
    clearTimeout(timer);   // a mesma página com outros parâmetros não passa por destroy()
    P = params || {}; gen++; D = I = who = null; armed = false; F = {strategy: '', purpose: '', page: 0};
    el.addEventListener('click', onClick);
    el.addEventListener('change', onChange);
    if (P.cycle) return detail(true);
    if (!ver()) { el.innerHTML = head() + '<div class="ai-empty">Escolhe um dataset e uma versão no topo.</div>'; return; }
    return P.new ? form() : list();
  }
  function destroy() { gen++; clearTimeout(timer); el = null; }

  // ── ciclos ──
  async function list() {
    const my = gen;
    el.innerHTML = head() + '<div class="ai-meta">A carregar…</div>';
    let r;
    try { r = await A.api('al_cycles', null, {version_id: ver()}); } catch (e) { return fail(e); }
    if (my !== gen) return;
    el.innerHTML = `${head()}
      <div class="ai-meta mb-3" style="max-width:900px">Cada ciclo escolhe as imagens onde o trabalho humano rende mais, diz porque escolheu cada uma e cria as tarefas de revisão. No fim, mede-se se os modelos melhoraram. As imagens de teste nunca entram.</div>
      ${r.agg ? '<div class="alert alert-warning">Um dataset agregado anota-se nas versões de origem. Escolhe uma delas no topo.</div>' : r.caps.includes('run') ? '<a class="btn btn-primary mb-3" href="#/active-learning?new=1"><i class="bi bi-plus-lg"></i> Novo ciclo</a>'
        : '<div class="ai-meta mb-3">O teu papel neste projecto permite ver os ciclos, mas não criá-los.</div>'}
      ${r.cycles.length ? `<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th class="text-end">N.º</th><th>Ciclo</th><th>Estado</th><th class="text-end">Escolhidas</th><th class="text-end">Revistas</th><th class="text-end">Com alterações</th><th>mAP50 antes → depois</th><th>Quem</th><th>Quando</th></tr></thead><tbody>
        ${r.cycles.map(c => `<tr><td class="text-end">${c.number}</td><td><a href="#/active-learning?cycle=${esc(c.uuid)}">${esc(c.name)}</a></td><td>${badge(c.status)}</td><td class="text-end">${c.summary?.selected ?? '—'}</td><td class="text-end">${c.outcome.reviewed}</td><td class="text-end">${c.outcome.changed}</td>
          <td>${c.compare ? `${pc(c.compare.before.ap50)} → ${pc(c.compare.after.ap50)} ${delta(c.compare.before.ap50, c.compare.after.ap50)}` : '<span class="ai-meta">por medir</span>'}</td><td>${esc(c.created_by)}</td><td class="ai-meta">${esc(A.ago(c.created_at))}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="ai-empty">Ainda não há ciclos neste dataset.</div>'}`;
  }

  // ── novo ciclo ──
  const people = async v => { try { return (await A.api('wf_assignees', null, {version_id: v})).users || []; } catch (e) { return []; } };
  const taskFields = () => `<div class="row g-2">
      <div class="col-md-6"><div class="small mb-1">Anotadores <span class="ai-meta">(as imagens são repartidas; ninguém escolhido = ficam livres)</span></div>${who.filter(u => u.annotate).map(u => `<label class="small me-3"><input type="checkbox" class="form-check-input me-1" data-as="${u.id}">${esc(u.name)}</label>`).join('') || '<span class="ai-meta">ninguém pode anotar neste projecto</span>'}</div>
      <div class="col-md-3"><label class="form-label small mb-0">Revisor</label><select class="form-select form-select-sm" name="reviewer_id"><option value="">qualquer revisor</option>${who.filter(u => u.review).map(u => `<option value="${u.id}">${esc(u.name)}</option>`).join('')}</select></div>
      <div class="col-md-3"><label class="form-label small mb-0">Prazo</label><input type="date" class="form-control form-control-sm" name="due_date"></div></div>
      <label class="small mt-2"><input type="checkbox" class="form-check-input me-1" name="four_eyes">Quem anota não pode aprovar o próprio trabalho</label>`;
  const readTask = f => ({assignees: [...f.querySelectorAll('[data-as]:checked')].map(x => +x.dataset.as), reviewer_id: +f.querySelector('[name="reviewer_id"]').value || null, due_date: f.querySelector('[name="due_date"]').value || null, four_eyes: f.querySelector('[name="four_eyes"]').checked});
  const modelOpts = () => O.models.map((m, i) => `<option value="m${i}">${esc(m.name)} ${esc(m.version)}</option>`).join('');

  async function form() {
    const my = gen;
    el.innerHTML = head('novo ciclo') + '<div class="ai-meta">A carregar…</div>';
    try { [O, who] = await Promise.all([A.api('al_options', null, {version_id: ver()}), people(ver())]); } catch (e) { return fail(e); }
    if (my !== gen) return;
    if (O.agg) { el.innerHTML = head('novo ciclo') + back + '<div class="alert alert-warning">Um dataset agregado anota-se nas versões de origem. Escolhe uma delas no topo.</div>'; return; }
    if (!O.classes.length) { el.innerHTML = head('novo ciclo') + back + '<div class="alert alert-warning">Este dataset não tem classes: define primeiro a ontologia em Datasets.</div>'; return; }
    const im = O.images, rare = [...O.classes].sort((a, b) => a.count - b.count), auto = O.caps.includes('review');
    el.innerHTML = `${head('novo ciclo')}${back}
      <div class="small mb-2" id="alPool"><b>${im.pool}</b> imagens candidatas, ${im.seen} já vistas por alguém. Ficam de fora <b>${im.test}</b> de teste e <b>${im.val}</b> de validação.</div>
      ${im.test + im.val === 0 ? '<div class="alert alert-warning py-2">Este dataset não tem imagens de teste nem de validação. Sem essa divisão, imagens que mais tarde venham a ser de teste podem ser escolhidas agora. Convém dividir o dataset primeiro, em <a href="#/datasets">Datasets</a>.</div>' : ''}
      ${O.servers.some(s => s.ready) ? '' : '<div class="alert alert-info py-2">Nenhum dos teus servidores tem o pacote <b>pkactive</b>: o cálculo fica em fila até um ter (Servers → instalar pacotes).</div>'}
      <form id="alF" style="max-width:980px">
        <div class="mb-3"><label class="form-label small mb-0">Nome</label><input class="form-control form-control-sm" name="name" maxlength="80" placeholder="opcional"></div>
        <fieldset class="border rounded p-3 mb-3"><b>1. De onde vêm os sinais</b>
          <div class="small mt-2">Previsões de modelos</div>
          ${O.sources.map((s, i) => `<div><label class="small"><input type="checkbox" class="form-check-input me-1" data-src="${esc(s.id)}" ${i < 2 ? 'checked' : ''}><b>${esc(s.label)}</b> · ${esc(s.name)}${s.images ? ` · ${s.images} imagens` : ''}</label></div>`).join('')
            || '<div class="ai-meta">Nenhuma. Processa o dataset com um modelo, em <a href="#/models">Models</a>, para usar as estratégias que comparam com modelos.</div>'}
          <label class="form-label small mb-0 mt-2">Embeddings</label><select class="form-select form-select-sm" name="index" style="max-width:420px"><option value="">não usar</option>${O.indexes.map((x, i) => `<option value="${x.id}" ${i ? '' : 'selected'}>${esc(x.name)} v${esc(x.version)} · ${x.count} vectores</option>`).join('')}</select></fieldset>
        <fieldset class="border rounded p-3 mb-3"><b>2. O que procurar</b>
          <div class="d-flex flex-wrap gap-1 my-2">${Object.entries(PRE).map(([k, [t]]) => `<button type="button" class="btn btn-sm btn-outline-primary" data-a="preset" data-k="${k}">${t}</button>`).join('')}</div>
          ${Object.entries(O.strategies).map(([k, s]) => `<div class="border-top py-2" data-st="${k}"><div class="d-flex flex-wrap gap-2 align-items-center">
              <label class="flex-grow-1"><input type="checkbox" class="form-check-input me-1" data-on><b class="small">${esc(s.label)}</b> <span class="ai-meta">${esc(s.desc)}</span></label>
              <label class="small d-flex align-items-center gap-1">peso <input type="number" class="form-control form-control-sm" style="width:72px" data-w min="0.1" max="10" step="0.1" value="1"></label></div>
            <div class="small text-danger-emphasis" data-need hidden>Precisa de ${s.needs.map(n => NEED[n]).join(' ou de ')}.</div>
            ${Object.keys(s.params).length ? `<details class="small"><summary class="ai-meta">ajustar</summary><div class="row g-2 mt-1">${Object.entries(s.params).map(([p, [mn, mx, df, int, l]]) => `<div class="col-md-4"><label class="form-label small mb-0">${esc(l)}</label><input type="number" class="form-control form-control-sm" data-p="${p}" min="${mn}" max="${mx}" step="${int ? 1 : .01}" value="${df}"></div>`).join('')}</div></details>` : ''}</div>`).join('')}
          <div class="ai-meta mt-1">Classes com menos anotações: ${rare.slice(0, 5).map(c => `${esc(c.name)} (${c.count})`).join(', ')}</div></fieldset>
        <fieldset class="border rounded p-3 mb-3"><b>3. Quantas e quais</b><div class="row g-2 mt-1">
          <div class="col-md-3"><label class="form-label small mb-0">Imagens a escolher</label><input type="number" class="form-control form-control-sm" name="budget" min="1" max="${O.budget_max}" value="${Math.min(100, Math.max(1, im.pool))}"></div>
          <div class="col-md-4"><label class="form-label small mb-0">Escolher entre</label><select class="form-select form-select-sm" name="pool"><option value="all">todas as candidatas</option><option value="unannotated">só as que ninguém viu</option><option value="annotated">só as já anotadas</option></select></div>
          <div class="col-md-5"><label class="form-label small mb-0">Juntar as estratégias por</label><select class="form-select form-select-sm" name="combine">${Object.entries(O.combine).map(([k, t]) => `<option value="${k}">${esc(t)}</option>`).join('')}</select></div></div>
          <label class="small mt-2"><input type="checkbox" class="form-check-input me-1" name="repeat">Voltar a considerar imagens de ciclos anteriores</label></fieldset>
        <fieldset class="border rounded p-3 mb-3"><label><input type="checkbox" class="form-check-input me-1" name="auto" ${auto ? 'checked' : 'disabled'}><b>4. Criar as tarefas de revisão humana automaticamente</b></label>
          ${auto ? `<div class="mt-2">${taskFields()}</div>` : '<div class="ai-meta">Criar tarefas exige o papel de revisor. A selecção fica pronta para um revisor as criar.</div><div hidden>' + taskFields() + '</div>'}</fieldset>
        <fieldset class="border rounded p-3 mb-3"><b>5. Medir antes e depois</b>
          <div class="small mt-1" id="alVal"></div>
          <label class="small mt-2"><input type="checkbox" class="form-check-input me-1" name="assume" ${im.val_annotated > im.val_verified ? '' : 'disabled'}>As imagens de validação anotadas estão completas: tudo o que não está anotado não existe nelas</label>
          <div class="row g-2 mt-1"><div class="col-md-6"><label class="form-label small mb-0">Medir já o modelo de partida</label><select class="form-select form-select-sm" name="before"><option value="">agora não</option>${modelOpts()}</select></div></div></fieldset>
        <div class="mb-3" style="max-width:320px"><label class="form-label small mb-0">Servidor</label><select class="form-select form-select-sm" name="server_id"><option value="">automático</option>${O.servers.map(s => `<option value="${s.id}">${esc(s.name)}${s.ready ? '' : ' (sem pkactive)'}</option>`).join('')}</select></div>
        <button type="button" class="btn btn-primary" data-a="create"><i class="bi bi-play-fill"></i> Criar ciclo</button> <span id="alMsg" class="small text-danger"></span></form>`;
    preset('improve'); val();
  }
  const sources = f => [...f.querySelectorAll('[data-src]:checked')].map(x => x.dataset.src);
  function sync() {   // que estratégias são possíveis com os sinais escolhidos
    const f = el.querySelector('#alF'), ids = sources(f), models = new Set(O.sources.filter(s => ids.includes(s.id)).map(s => s.model.id + '@' + s.model.version));
    const have = {preds: models.size > 0, preds2: models.size > 1, index: !!f.index.value};
    f.querySelectorAll('[data-st]').forEach(d => { const can = O.strategies[d.dataset.st].needs.some(n => have[n]), c = d.querySelector('[data-on]');
      c.disabled = !can; if (!can) c.checked = false; d.querySelector('[data-need]').hidden = can; d.style.opacity = can ? '' : .65; });
  }
  function preset(k) {
    const f = el.querySelector('#alF'), [, w, pool] = PRE[k];
    f.querySelectorAll('[data-st]').forEach(d => { const v = w[d.dataset.st]; d.querySelector('[data-on]').checked = !!v; d.querySelector('[data-w]').value = v || 1; });
    f.pool.value = pool; sync();
  }
  function val() {
    const f = el.querySelector('#alF'), im = O.images, n = f.assume.checked ? im.val_annotated : im.val_verified;
    el.querySelector('#alVal').innerHTML = !im.val ? 'O dataset não tem imagens de validação, por isso não há como medir os modelos neste ciclo.'
      : `Referência: <b>${n}</b> de ${im.val} imagens de validação. ${n ? (n < 50 ? '<span class="text-danger-emphasis">São poucas: diferenças pequenas podem ser acaso.</span>' : '') : 'Marca nelas quais as classes completas (Annotation Studio → cobertura) ou assinala a opção abaixo.'} O conjunto de teste não é usado.`;
    f.before.disabled = !n; if (!n) f.before.value = '';
  }
  async function create(btn) {
    const f = el.querySelector('#alF'), m = el.querySelector('#alMsg'), st = {};
    f.querySelectorAll('[data-st]').forEach(d => { if (!d.querySelector('[data-on]').checked) return; const p = {}; d.querySelectorAll('[data-p]').forEach(x => { p[x.dataset.p] = +x.value; }); st[d.dataset.st] = {weight: +d.querySelector('[data-w]').value, params: p}; });
    if (!Object.keys(st).length) { m.textContent = 'Escolhe pelo menos uma estratégia.'; return; }
    const cfg = {strategies: st, sources: sources(f), index_version_id: +f.index.value || null, budget: +f.budget.value, pool: f.pool.value, combine: f.combine.value, repeat: f.repeat.checked, server_id: +f.server_id.value || null,
      task: Object.assign({auto: f.auto.checked}, readTask(f)), eval: {assume_complete: f.assume.checked}};
    if (f.before.value) { const x = O.models[+f.before.value.slice(1)]; cfg.eval.model = {id: x.id, version: x.version}; }
    btn.disabled = true; m.textContent = '';
    try { const r = await A.api('al_create', {version_id: ver(), name: f.name.value, config: cfg}); if (r.warning) alert(r.warning); A.go('active-learning', {cycle: r.uuid}); }
    catch (e) { m.textContent = e.message; btn.disabled = false; }
  }

  // ── um ciclo ──
  const busy = () => D && (['scoring', 'importing', 'tasking'].includes(D.cycle.status) || D.evals.some(e => ['predicting', 'launching', 'measuring'].includes(e.status)));
  async function detail(first) {
    const my = gen;
    clearTimeout(timer);
    if (first) el.innerHTML = head() + '<div class="ai-meta">A carregar…</div>';
    try {
      const old = D && JSON.stringify(D), was = D?.cycle.status, d = await A.api('al_get', null, {uuid: P.cycle});
      if (my !== gen) return;
      D = d;
      if (first && d.cycle.version_id !== ver()) A.ctxFollow({dataset_id: d.cycle.dataset_id, version_id: d.cycle.version_id});
      if (d.cycle.summary?.selected && (!I || was !== d.cycle.status)) I = await A.api('al_items', null, Object.assign({uuid: P.cycle}, F));
      if (my !== gen) return;
      if (JSON.stringify(d) !== old && !el.querySelector('.al-edit')) draw();   // não apagar um formulário a meio
    } catch (e) { if (my !== gen) return; if (first) return fail(e); }
    if (busy()) timer = setTimeout(() => (document.hidden ? (timer = setTimeout(detail, 20000)) : detail()), 5000);
  }
  const box = it => {   // miniatura com os sítios apontados pelos motivos
    const u = it.v?.thumb?.status === 'ready' ? it.v.thumb.url : null, mt = it.v?.meta?.meta, d = it.dims || (mt?.width ? [mt.width, mt.height] : null);
    if (!d) return u ? `<img src="${esc(u)}" loading="lazy" alt="">` : '<div class="al-no"><i class="bi bi-image"></i></div>';
    const b = it.reasons.filter(r => r.box).slice(0, 12);
    return `<svg viewBox="0 0 ${+d[0]} ${+d[1]}" role="img" aria-label="${esc(it.name)}: ${b.length} sítios assinalados">${u ? `<image href="${esc(u)}" width="${+d[0]}" height="${+d[1]}" preserveAspectRatio="none"/>` : ''}
      ${b.map(r => `<rect x="${+r.box[0]}" y="${+r.box[1]}" width="${r.box[2] - r.box[0]}" height="${r.box[3] - r.box[1]}" fill="none" stroke="#fff" stroke-width="4" vector-effect="non-scaling-stroke"/><rect x="${+r.box[0]}" y="${+r.box[1]}" width="${r.box[2] - r.box[0]}" height="${r.box[3] - r.box[1]}" fill="none" stroke="#d6336c" stroke-width="2" vector-effect="non-scaling-stroke"><title>${esc(r.text)}</title></rect>`).join('')}</svg>`;
  };
  function items() {
    if (!I) return '';
    const S = D.strategies;
    return `<div class="d-flex flex-wrap gap-2 align-items-center mb-2"><b>Imagens escolhidas</b> <span class="ai-meta">${I.total}, por prioridade</span>
        <select class="form-select form-select-sm w-auto ms-auto" data-f="strategy" aria-label="Estratégia"><option value="">todas as estratégias</option>${D.by_strategy.map(s => `<option value="${s.id}" ${F.strategy === s.id ? 'selected' : ''}>${esc(S[s.id].label)} (${s.images})</option>`).join('')}</select>
        <select class="form-select form-select-sm w-auto" data-f="purpose" aria-label="Finalidade"><option value="">anotar e rever</option><option value="annotate" ${F.purpose === 'annotate' ? 'selected' : ''}>para anotar</option><option value="review" ${F.purpose === 'review' ? 'selected' : ''}>para rever</option></select></div>
      <div class="al-grid">${I.items.map(it => `<div class="al-card" data-sha="${esc(it.sha256)}"><a href="#/annotation?version=${D.cycle.version_id}&sha=${esc(it.sha256)}" title="Abrir no Annotation Studio">${box(it)}</a>
        <div class="p-2"><div class="d-flex gap-1 align-items-center small"><b>${it.rank}.</b><span class="text-truncate flex-grow-1" title="${esc(it.name)}">${esc(it.name)}</span><span class="badge ${it.purpose === 'review' ? 'text-bg-warning' : 'text-bg-light border'}">${it.purpose === 'review' ? 'rever' : 'anotar'}</span></div>
          <ul class="al-why">${it.reasons.map(r => `<li><span class="ai-meta">${esc(r.label)}:</span> ${esc(r.text)}</li>`).join('')}</ul>
          ${it.in_version ? '' : '<div class="ai-meta">já não está nesta versão</div>'}</div></div>`).join('')}</div>
      ${I.pages > 1 ? `<div class="d-flex justify-content-center gap-2 align-items-center mt-2"><button class="btn btn-sm btn-outline-secondary" data-a="page" data-n="${I.page - 1}" ${I.page ? '' : 'disabled'}>‹ anteriores</button><span class="small">${I.page + 1} de ${I.pages}</span><button class="btn btn-sm btn-outline-secondary" data-a="page" data-n="${I.page + 1}" ${I.page + 1 < I.pages ? '' : 'disabled'}>seguintes ›</button></div>` : ''}`;
  }
  // Antes → depois por classe: círculo vazio = antes, cheio = depois (nunca só pela cor); os números estão sempre na tabela.
  function dumb(a, b) {
    const x = v => 8 + 184 * v, t = `Antes ${pc(a)}, depois ${pc(b)}`;
    return `<svg width="200" height="22" viewBox="0 0 200 22" role="img" aria-label="${t}"><title>${t}</title><line x1="8" x2="192" y1="11" y2="11" stroke="#dee2e6"/>${[0, .5, 1].map(v => `<line x1="${x(v)}" x2="${x(v)}" y1="7" y2="15" stroke="#ced4da"/>`).join('')}
      ${a !== null && b !== null ? `<line x1="${x(a)}" x2="${x(b)}" y1="11" y2="11" stroke="#2a78d6" stroke-width="2"/>` : ''}${a !== null ? `<circle cx="${x(a)}" cy="11" r="5" fill="#fff" stroke="#6c757d" stroke-width="2"/>` : ''}${b !== null ? `<circle cx="${x(b)}" cy="11" r="5" fill="#2a78d6" stroke="#fff" stroke-width="2"/>` : ''}</svg>`;
  }
  function measures() {
    const e = D.cycle.eval, c = D.compare, can = D.caps.includes('run'), M = [['ap50', 'mAP50', 'Precisão média com sobreposição de 50%'], ['ap', 'mAP50-95', 'Média de vários graus de sobreposição'], ['precision', 'Precisão', 'Do que o modelo aponta, quanto está certo'], ['recall', 'Recall', 'Do que existe, quanto o modelo encontra'], ['f1', 'F1', 'Equilíbrio entre precisão e recall']];
    return `<div class="border rounded p-3 mb-3" id="alEval"><div class="d-flex flex-wrap gap-2 align-items-center"><b>Modelos antes e depois</b> <span class="ai-meta">${e ? `${e.images} imagens de validação, congeladas na criação do ciclo${e.assumed ? ' · anotações declaradas completas' : ''}` : ''}</span>
        ${e && can ? `<span class="ms-auto d-flex gap-2"><button class="btn btn-sm btn-outline-primary" data-a="ev" data-k="before">Medir antes</button><button class="btn btn-sm btn-outline-primary" data-a="ev" data-k="after">Medir depois</button></span>` : ''}</div>
      ${e ? (e.images < 50 ? '<div class="small text-danger-emphasis">Com menos de 50 imagens, diferenças pequenas podem ser acaso.</div>' : '') : '<div class="ai-meta">Este ciclo não tem imagens de validação verificadas, por isso não se podem medir modelos.</div>'}
      <div id="alEvF"></div>
      ${c ? `<div class="d-flex flex-wrap gap-2 my-2">${M.map(([k, l, t]) => `<div class="border rounded px-3 py-2" title="${t}"><div class="ai-meta">${l}</div><div class="fs-5">${pc(c.after[k])} ${delta(c.before[k], c.after[k])}</div><div class="ai-meta">antes ${pc(c.before[k])}</div></div>`).join('')}</div>
        <div class="ai-meta mb-1">Precisão e recall com confiança ≥ ${String(c.conf).replace('.', ',')}.${c.partial ? ' Só entram as classes medidas nos dois lados.' : ''}</div>
        <div class="table-responsive"><table class="table table-sm align-middle w-auto"><thead><tr><th>Classe</th><th class="text-end">Objectos</th><th>AP50 <svg width="150" height="12" aria-hidden="true"><circle cx="6" cy="6" r="4" fill="#fff" stroke="#6c757d" stroke-width="2"/><text x="14" y="10" font-size="11" fill="currentColor">antes</text><circle cx="66" cy="6" r="4.5" fill="#2a78d6"/><text x="74" y="10" font-size="11" fill="currentColor">depois</text></svg></th><th class="text-end">Antes</th><th class="text-end">Depois</th><th></th></tr></thead><tbody>
          ${c.classes.map(x => `<tr><td>${esc(D.classes[x.id] || '#' + x.id)}</td><td class="text-end">${x.gt}</td><td>${dumb(x.before, x.after)}</td><td class="text-end">${pc(x.before)}</td><td class="text-end">${pc(x.after)}</td><td>${delta(x.before, x.after)}</td></tr>`).join('')}</tbody></table></div>` : e ? '<div class="ai-meta my-2">A comparação aparece quando houver uma medição de cada lado.</div>' : ''}
      ${D.evals.length ? `<table class="table table-sm small mb-0"><thead><tr><th>Fase</th><th>Modelo</th><th>Estado</th><th class="text-end">mAP50</th><th>Quem</th><th>Quando</th></tr></thead><tbody>${D.evals.map(x => `<tr><td>${PH[x.phase]}</td><td>${esc(x.model)}</td><td>${badge(x.status, EST)} ${x.job_uuid ? `<a href="#/jobs?job=${esc(x.job_uuid)}">tarefa</a>` : `<a href="#/jobs?job=${esc(x.batch)}">lote</a>`}${x.error ? `<div class="text-danger">${esc(x.error)}</div>` : ''}${x.missing ? `<div class="ai-meta">${x.missing} imagens sem previsões</div>` : ''}</td>
        <td class="text-end">${pc(x.total?.ap50)}</td><td>${esc(x.created_by)}</td><td class="ai-meta">${esc(A.ago(x.created_at))}</td></tr>`).join('')}</tbody></table>` : ''}</div>`;
  }
  function draw() {
    const c = D.cycle, s = c.summary || {}, o = D.outcome, can = D.caps.includes('run'), rev = D.caps.includes('review'), max = Math.max(1, ...D.by_strategy.map(x => x.images));
    el.innerHTML = `<style>.al-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:10px}.al-card{border:1px solid var(--bs-border-color,#dee2e6);border-radius:8px;overflow:hidden}.al-card svg,.al-card img,.al-no{display:block;width:100%;height:170px;object-fit:contain;background:#1112}
        .al-no{display:flex;align-items:center;justify-content:center;color:#868e96;font-size:1.6rem}.al-why{font-size:.78rem;margin:.35rem 0 0;padding-left:1rem;max-height:9.5rem;overflow:auto}</style>
      ${head(D.dataset)}${back}
      <div class="d-flex flex-wrap gap-2 align-items-center mb-1"><h5 class="m-0">${c.number}. ${esc(c.name)}</h5><span id="alSt">${badge(c.status)}</span><span class="ms-auto d-flex gap-2">
        ${c.status === 'ready' && s.selected && rev ? '<button class="btn btn-sm btn-primary" data-a="tasks"><i class="bi bi-kanban"></i> Criar tarefas</button>' : ''}
        ${['ready', 'tasked'].includes(c.status) && can ? '<button class="btn btn-sm btn-outline-secondary" data-a="close">Fechar ciclo</button>' : ''}
        ${c.status === 'scoring' && can ? `<button class="btn btn-sm btn-outline-danger" data-a="cancel">${armed ? 'Confirmar: cancelar' : 'Cancelar'}</button>` : ''}</span></div>
      <div class="ai-meta mb-2">Criado por ${esc(c.created_by)} · ${esc(A.ago(c.created_at))} · <a href="#/jobs?job=${esc(c.job_uuid)}">tarefa de cálculo</a> · ${s.selectable} de ${s.pool} candidatas livres · fora: ${s.test_excluded} de teste e ${s.val_excluded} de validação</div>
      <div id="alMsg" class="small text-danger"></div><div id="alTF"></div>
      ${c.error ? `<div class="alert alert-${c.status === 'failed' ? 'danger' : 'warning'} py-2">${esc(c.error)}</div>` : ''}
      ${['scoring', 'importing'].includes(c.status) ? '<div class="ai-empty">O servidor está a calcular as prioridades…</div>' : c.status === 'ready' && !s.selected ? '<div class="alert alert-info py-2">Nenhuma imagem deu sinais nas estratégias escolhidas.</div>' : ''}
      ${D.tasks.length ? `<div class="border rounded p-3 mb-3"><b>Tarefas de revisão</b>${D.tasks.map(t => { const n = Object.values(t.counts || {}).reduce((a, b) => a + b, 0), d = (t.counts?.review || 0) + (t.counts?.approved || 0); return `<div class="mt-1"><a href="#/tasks?task=${t.id}">${esc(t.name)}</a>${t.status !== 'open' ? ' <span class="badge bg-secondary">fechada</span>' : ''}</div>` + A.row('entregues', n ? 100 * d / n : 0, `${d} / ${n}`); }).join('')}</div>` : ''}
      ${D.by_strategy.length ? `<div class="border rounded p-3 mb-3"><b>Resultado por estratégia</b> <span class="ai-meta">quanto do que cada uma apontou levou a alterações nas anotações</span><table class="table table-sm mb-0 mt-1"><thead><tr><th>Estratégia</th><th class="text-end">Peso</th><th style="width:28%">Imagens</th><th class="text-end">Revistas</th><th class="text-end">Com alterações</th></tr></thead><tbody>
        ${D.by_strategy.map(x => { const y = o.strategies[x.id] || {reviewed: 0, changed: 0}; return `<tr title="${esc(D.strategies[x.id].desc)}"><td>${esc(D.strategies[x.id].label)}</td><td class="text-end">${c.config.strategies[x.id]?.weight ?? ''}</td><td><div class="d-flex align-items-center gap-2"><div class="flex-grow-1"><div style="height:10px;border-radius:0 4px 4px 0;background:#2a78d6;width:${100 * x.images / max}%"></div></div><span class="small">${x.images}</span></div></td><td class="text-end">${y.reviewed}</td><td class="text-end">${y.changed}${y.reviewed ? ` (${Math.round(100 * y.changed / y.reviewed)}%)` : ''}</td></tr>`; }).join('')}</tbody></table>
        <div class="ai-meta mt-1">Uma imagem pode ter motivos de várias estratégias.</div></div>` : ''}
      ${measures()}<div id="alItems">${items()}</div>`;
  }
  async function evalForm(ph) {
    const h = el.querySelector('#alEvF'), my = gen;
    try { O = O || await A.api('al_options', null, {version_id: D.cycle.version_id}); } catch (e) { h.textContent = e.message; return; }
    if (my !== gen) return;
    const e = D.cycle.eval, other = D.evals.find(x => x.phase !== ph && x.status !== 'failed'), b = O.sources.filter(s => s.kind !== 'db');
    h.innerHTML = `<div class="al-edit border rounded p-2 my-2 bg-body-tertiary" data-ph="${ph}"><b class="small">${PH[ph]}</b>
      <div class="row g-2"><div class="col-md-6"><label class="form-label small mb-0">Modelo</label><select class="form-select form-select-sm" name="m"><optgroup label="Processar agora as imagens de validação">${modelOpts()}</optgroup>${b.length ? `<optgroup label="Usar um lote já feito">${b.map(s => `<option value="${esc(s.id)}">${esc(s.label)} · ${esc(s.name)}</option>`).join('')}</optgroup>` : ''}</select></div>
      <div class="col-md-6"><label class="form-label small mb-0">Confiança mínima para precisão e recall</label><input type="number" class="form-control form-control-sm" name="conf" min="0.05" max="0.95" step="0.05" value="${other ? other.conf : .4}" ${other ? 'disabled' : ''}></div></div>
      <div class="small mt-2" data-pr>Frase por classe <span class="ai-meta">${other ? '(em branco = as mesmas do outro lado)' : '(em inglês costuma resultar melhor)'}</span><div class="row g-1">${e.classes.slice(0, 16).map(i => `<div class="col-md-6 d-flex gap-1 align-items-center"><span class="text-truncate" style="width:40%">${esc(D.classes[i])}</span><input class="form-control form-control-sm" data-pp="${i}" maxlength="100" placeholder="${other ? '' : esc(D.classes[i])}"></div>`).join('')}</div></div>
      <div class="mt-2"><button class="btn btn-sm btn-primary" data-a="evgo">Medir</button> <button class="btn btn-sm btn-link" data-a="evno">cancelar</button> <span class="small text-danger" data-err></span></div></div>`;
  }
  async function onClick(ev) {
    const b = ev.target.closest('[data-a]');
    if (!b || b.disabled) return;
    const k = b.dataset.a, msg = t => { const m = el && el.querySelector('#alMsg'); if (m) m.textContent = t; };
    if (k === 'preset') return preset(b.dataset.k);
    if (k === 'create') return create(b);
    if (k === 'ev') return evalForm(b.dataset.k);
    if (k === 'evno') { el.querySelector('#alEvF').innerHTML = ''; return; }
    if (k === 'tkno') { el.querySelector('#alTF').innerHTML = ''; return; }
    if (k === 'cancel' && !armed) { armed = true; b.textContent = 'Confirmar: cancelar'; return; }
    const my = gen;
    b.disabled = true; msg('');
    try {
      if (k === 'page') { F.page = +b.dataset.n; return await loadItems(); }
      if (k === 'tasks') {
        who = who || await people(D.cycle.version_id);
        if (my !== gen) return;
        el.querySelector('#alTF').innerHTML = `<div class="al-edit border rounded p-3 my-2">${taskFields()}<div class="mt-2"><button class="btn btn-sm btn-primary" data-a="tkgo">Criar tarefas</button> <button class="btn btn-sm btn-link" data-a="tkno">cancelar</button></div></div>`;
        b.disabled = false; return;
      }
      if (k === 'tkgo') await A.api('al_tasks', {uuid: P.cycle, task: readTask(b.closest('.al-edit'))});
      else if (k === 'evgo') {
        const f = b.closest('.al-edit'), v = f.querySelector('[name="m"]').value, q = {uuid: P.cycle, phase: f.dataset.ph, conf: +f.querySelector('[name="conf"]').value, prompts: {}};
        if (!v) throw new Error('Não há modelos aprovados: vê em Models.');
        if (/^m\d+$/.test(v)) { const m = O.models[+v.slice(1)]; q.model = {id: m.id, version: m.version}; } else q.source = v;
        f.querySelectorAll('[data-pp]').forEach(x => { if (x.value.trim()) q.prompts[x.dataset.pp] = x.value.trim(); });
        await A.api('al_eval_create', q);
      } else if (k === 'cancel' || k === 'close') await A.api('al_' + k, {uuid: P.cycle});
      else return;
      if (my !== gen) return;
      el.querySelectorAll('.al-edit').forEach(x => x.remove());
      armed = false; D = null; await detail();
    } catch (e) { if (my !== gen) return; const x = b.closest('.al-edit')?.querySelector('[data-err]'); if (x) x.textContent = e.message; else msg(e.message); b.disabled = false; }
  }
  async function loadItems() {
    const my = gen, r = await A.api('al_items', null, Object.assign({uuid: P.cycle}, F));
    if (my !== gen) return;
    I = r; el.querySelector('#alItems').innerHTML = items();
  }
  async function onChange(ev) {
    const t = ev.target;
    if (t.dataset.f) { F[t.dataset.f] = t.value; F.page = 0; try { await loadItems(); } catch (e) { el.querySelector('#alMsg').textContent = e.message; } return; }
    if (t.name === 'm') { t.closest('.al-edit').querySelector('[data-pr]').hidden = !/^m\d+$/.test(t.value); return; }
    if (t.dataset.src || t.name === 'index') sync();
    if (t.name === 'assume') val();
  }
  A.register('active-learning', {render, destroy});
})();
