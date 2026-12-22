// AI Image → Training: treinar detectores (YOLO, LibreYOLO, RT-DETR…) nos servidores emparelhados com uma versão publicada do dataset (api/aiimage_training.php).
//   #/training              treinos do dataset do contexto
//   #/training?new=1        treino novo: implementação e licença, modelo base, classes, imagens utilizáveis, hiperparâmetros, servidor
//   #/training?run=<uuid>   um treino: progresso, métricas por época, avaliação na validação e no teste, checkpoints, tarefas, ficheiros
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, P = {}, gen = 0, timer = null, O = null, D = null, CH = null, armed = '', open = {}, optSeq = 0;
  const ST = {training: ['a treinar', 'primary'], launching: ['a lançar', 'primary'], registering: ['a registar o modelo', 'primary'], evaluating: ['a avaliar', 'info text-dark'], done: ['concluído', 'success'], failed: ['falhou', 'danger'], cancelled: ['cancelado', 'dark']};
  const JS = {running: ['a decorrer', 'primary'], completed: ['concluída', 'success'], failed: ['falhou', 'danger'], cancelled: ['cancelada', 'dark'], queued: ['em fila', 'secondary'], assigned: ['atribuída', 'primary'], interrupted: ['interrompida', 'warning text-dark']};
  const KIND = {train: 'Treino', val: 'Validação', test: 'Teste'}, SER = ['#257de0', '#f47230'];
  const busy = s => ['training', 'launching', 'registering', 'evaluating'].includes(s);
  const badge = (s, m = ST) => { const [t, c] = m[s] || [s, 'secondary']; return `<span class="badge bg-${c}">${esc(t)}</span>`; };
  const ver = () => A.ctx?.version_id || null;
  const num = (v, d = 1) => v === null || v === undefined ? '—' : (+v).toFixed(d).replace('.', ',');
  const pc = v => v === null || v === undefined ? '—' : num(100 * v) + ' %';
  const size = b => b >= 1073741824 ? num(b / 1073741824, 2) + ' GB' : b >= 1048576 ? num(b / 1048576) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
  const dur = s => s === null || s === undefined ? '—' : s >= 3600 ? `${Math.floor(s / 3600)} h ${Math.round(s % 3600 / 60)} min` : s >= 60 ? `${Math.round(s / 60)} min` : `${Math.round(s)} s`;
  const fail = e => { if (el) el.innerHTML = `<div class="alert alert-danger">${esc(e.message)} <a href="#/training">voltar</a></div>`; };
  const head = x => `<h4><i class="bi bi-cpu"></i> Training${x ? ` <span class="ai-meta fs-6">${esc(x)}</span>` : ''}</h4>`;
  const back = '<div class="mb-2"><a href="#/training"><i class="bi bi-arrow-left"></i> treinos</a></div>';
  const link = (u, t) => /^https:\/\//.test(u || '') ? `<a href="${esc(u)}" target="_blank" rel="noopener noreferrer">${esc(t)}</a>` : esc(t);

  async function render(container, data, params) {
    el = container.appendChild(document.createElement('div'));
    clearTimeout(timer);   // a mesma página com outros parâmetros não passa por destroy()
    P = params || {}; gen++; O = D = null; armed = ''; open = {};
    el.addEventListener('click', onClick);
    el.addEventListener('change', onChange);
    if (P.run) {
      const my = gen;
      try { await A.lib('experiments_lib', 'experiments'); } catch (e) { if (my === gen) fail(e); return; }
      if (my !== gen) return;
      CH = window.AIIMG_CH(); CH.bind(el);
      return detail(true);
    }
    if (!ver()) { el.innerHTML = head() + '<div class="ai-empty">Escolhe um dataset e uma versão no topo.</div>'; return; }
    return P.new ? form() : list();
  }
  function destroy() { gen++; clearTimeout(timer); el = null; }

  // ── treinos ──
  async function list() {
    const my = gen;
    if (!el.innerHTML) el.innerHTML = head() + '<div class="ai-meta">A carregar…</div>';
    let r;
    try { r = await A.api('tr_list', null, {version_id: ver()}); } catch (e) { if (my === gen) fail(e); return; }
    if (my !== gen) return;
    el.innerHTML = `${head()}
      <div class="ai-meta mb-3" style="max-width:900px">Treina um detector com uma versão publicada deste dataset. O modelo é escolhido pela validação e medido no fim com o conjunto de teste, que nunca entra no treino. Fica depois em <a href="#/models">Models</a>, à espera de aprovação.</div>
      ${r.agg ? '<div class="alert alert-warning">Um dataset agregado treina-se a partir das versões de origem. Escolhe uma delas no topo.</div>'
        : r.status !== 'published' ? '<div class="alert alert-info">Esta versão ainda está em trabalho. Só se treina com versões publicadas, que já não mudam: publica-a em <a href="#/datasets">Datasets</a> ou escolhe outra no topo.</div>'
        : r.caps.includes('run') ? '<a class="btn btn-primary mb-3" href="#/training?new=1"><i class="bi bi-plus-lg"></i> Novo treino</a>' : '<div class="ai-meta mb-3">O teu papel neste projecto permite ver os treinos, mas não lançá-los.</div>'}
      ${r.trainings.length ? `<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Treino</th><th>Estado</th><th>Implementação</th><th>Dados</th><th class="text-end">mAP50-95 validação</th><th class="text-end">mAP50-95 teste</th><th>Modelo</th><th>Quem</th><th></th></tr></thead><tbody>
        ${r.trainings.map(t => `<tr data-run="${esc(t.uuid)}"><td><a href="#/training?run=${esc(t.uuid)}">${esc(t.name)}</a></td><td>${badge(t.status)}</td><td>${esc(t.framework_label)}<div class="ai-meta">${esc(t.base.id)}</div></td><td>v${t.dataset.number}<div class="ai-meta">${t.images.train} treino, ${t.images.val} validação</div></td>
          <td class="text-end">${pc(t.evals.val?.total.ap)}</td><td class="text-end">${pc(t.evals.test?.total.ap)}</td><td>${t.model.version ? `<code>${esc(t.model.id)}</code> ${esc(t.model.version)}<div class="ai-meta">${mstate(t.model.status)}</div>` : '—'}</td><td>${esc(t.created_by)}</td><td class="ai-meta">${esc(A.ago(t.created_at))}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="ai-empty">Ainda não há treinos neste dataset.</div>'}`;
    if (r.trainings.some(t => busy(t.status))) timer = setTimeout(() => { if (my === gen) list(); }, 15000);
  }
  const mstate = s => s === 'approved' ? 'aprovado' : s === 'draft' ? 'por aprovar' : s === 'retired' ? 'retirado' : '';

  // ── treino novo ──
  const fw = () => O.frameworks.find(f => f.id === el.querySelector('[name="framework"]:checked')?.value) || O.frameworks[0];
  const classes = () => [...el.querySelectorAll('[data-cl]:checked')].map(x => +x.dataset.cl);
  async function form() {
    const my = gen;
    el.innerHTML = head('treino novo') + '<div class="ai-meta">A carregar…</div>';
    try { O = await A.api('tr_options', null, {version_id: ver()}); } catch (e) { if (my === gen) fail(e); return; }
    if (my !== gen) return;
    const stop = O.agg ? 'Um dataset agregado treina-se a partir das versões de origem. Escolhe uma delas no topo.' : O.status !== 'published' ? 'Só se treina com uma versão publicada, que já não muda. Publica esta em Datasets ou escolhe outra no topo.' : !O.classes.length ? 'Este dataset não tem classes de objectos: define primeiro a ontologia em Datasets.' : '';
    if (stop) { el.innerHTML = head('treino novo') + back + `<div class="alert alert-warning">${stop}</div>`; return; }
    const first = O.frameworks.find(f => f.bases.length) || O.frameworks[0];
    el.innerHTML = `${head('treino novo')}${back}
      <form id="trF" style="max-width:980px">
        <fieldset class="border rounded p-3 mb-3"><b>1. Implementação e modelo base</b>
          <div class="row g-2 mt-1">${O.frameworks.map(f => `<div class="col-md-6"><label class="border rounded p-2 d-block h-100"><input type="radio" class="form-check-input me-1" name="framework" value="${f.id}" ${f === first ? 'checked' : ''}><b>${esc(f.label)}</b> <span class="badge text-bg-light border">${esc(f.license.spdx)}</span><div class="ai-meta mt-1">${esc(f.license.summary)}</div></label></div>`).join('')}</div>
          <label class="form-label small mb-0 mt-3">Modelo base</label><div id="trBase"></div></fieldset>
        <fieldset class="border rounded p-3 mb-3"><b>2. Classes e imagens</b>
          <div class="d-flex flex-wrap gap-3 mt-2">${O.classes.map(c => `<label class="small"><input type="checkbox" class="form-check-input me-1" data-cl="${c.id}" ${O.selected.includes(c.id) ? 'checked' : ''}>${esc(c.name)} <span class="ai-meta">${c.train} no treino, ${c.val} na validação</span></label>`).join('')}</div>
          <div id="trImg" class="mt-3"></div></fieldset>
        <fieldset class="border rounded p-3 mb-3"><b>3. Hiperparâmetros</b><div id="trPar"></div></fieldset>
        <fieldset class="border rounded p-3 mb-3"><b>4. Onde e como fica</b><div class="row g-2 mt-1">
          <div class="col-md-6"><label class="form-label small mb-0" for="trName">Nome</label><input class="form-control form-control-sm" id="trName" name="name" maxlength="120" placeholder="opcional"></div>
          <div class="col-md-6"><label class="form-label small mb-0" for="trMid">Identificador do modelo</label><input class="form-control form-control-sm" id="trMid" name="model_id" maxlength="64" pattern="[a-z0-9][a-z0-9._\\-]{1,63}"><div class="ai-meta">Repetir um identificador deste projecto cria a versão seguinte desse modelo.</div></div>
          <div class="col-md-6"><label class="form-label small mb-0" for="trSrv">Servidor</label><select class="form-select form-select-sm" id="trSrv" name="server_id"></select></div>
          <div class="col-md-6"><label class="form-label small mb-0" for="trVram">VRAM livre exigida (MB)</label><input type="number" class="form-control form-control-sm" id="trVram" name="vram_mb" min="1024" step="1024"><div class="ai-meta">Numa só GPU. Sobe com o tamanho da imagem e do lote.</div></div></div></fieldset>
        <label class="mb-3 d-block"><input type="checkbox" class="form-check-input me-1" name="license"><span id="trLic" class="small"></span></label>
        <button type="button" class="btn btn-primary" data-a="create"><i class="bi bi-play-fill"></i> Treinar</button> <span id="trMsg" class="small text-danger" role="alert"></span></form>`;
    framework(); images();
  }
  function framework() {   // o que depende da implementação escolhida
    const f = fw(), F = el.querySelector('#trF');
    el.querySelector('#trBase').innerHTML = f.bases.length ? `<select class="form-select form-select-sm" name="base" aria-label="Modelo base">${f.bases.map((b, i) => `<option value="${i}">${esc(b.name)} ${esc(b.version)}${b.trained ? ' (treinado no PK)' : ''}${b.license?.spdx ? ' · ' + esc(b.license.spdx) : ''}</option>`).join('')}</select>`
      : `<div class="alert alert-info py-2 mb-0">Ainda não há um modelo base ${esc(f.label)} aprovado. Um administrador envia os pesos em <a href="#/models">Models</a> → «Enviar pesos e activar».</div>`;
    el.querySelector('#trPar').innerHTML = `<div class="row g-2 mt-1">${Object.entries(f.params).map(([k, d]) => `<div class="col-md-4 col-6">${d.type === 'bool' ? `<label class="small mt-4"><input type="checkbox" class="form-check-input me-1" data-p="${esc(k)}" ${d.default ? 'checked' : ''}>${esc(d.description)}</label>`
      : `<label class="form-label small mb-0" for="tp_${esc(k)}">${esc(d.description)}</label>${d.type === 'enum' ? `<select class="form-select form-select-sm" id="tp_${esc(k)}" data-p="${esc(k)}">${d.values.map(v => `<option ${v === d.default ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select>`
        : `<input type="number" class="form-control form-control-sm" id="tp_${esc(k)}" data-p="${esc(k)}" min="${d.min}" max="${d.max}" step="${d.type === 'int' ? 1 : 'any'}" value="${d.default}">`}`}</div>`).join('')}</div>`;
    size0();
    F.server_id.innerHTML = `<option value="">automático (o primeiro com GPU livre)</option>${O.servers.map(s => `<option value="${s.id}" ${s.missing[f.id] ? 'disabled' : ''}>${esc(s.name)}${s.vram_mb ? ` · GPU ${size(s.vram_mb * 1048576)}` : ''}${s.missing[f.id] ? ' · ' + esc(s.missing[f.id]) : ''}</option>`).join('')}`;
    F.vram_mb.value = f.vram_mb || '';
    F.model_id.placeholder = `${O.model_id}-${f.id}`;
    F.license.checked = false;
    el.querySelector('#trLic').innerHTML = `Li e aceito as condições de licença desta implementação (${link(f.license.url, f.license.spdx)}). Fica registado quem aceitou e quando.`;
    const bad = O.servers.every(s => s.missing[f.id]);
    el.querySelector('#trMsg').textContent = bad ? `Nenhum dos teus servidores tem o pacote ${f.package}: o treino fica em fila até um ter.` : '';
  }
  function size0() {   // cada modelo base tem o seu tamanho de imagem
    const F = el.querySelector('#trF'), z = fw().bases[+F.base?.value || 0]?.imgsz, i = F.querySelector('[data-p="imgsz"]');
    if (z && i) i.value = z;
  }
  function images() {
    const I = O.images, as = el.querySelector('[name="assume"]')?.checked || false, k = as ? 'assumed' : 'verified', extra = ['train', 'val', 'test'].some(s => I[s].assumed > I[s].verified);
    el.querySelector('#trImg').innerHTML = `<div class="d-flex flex-wrap gap-4 small">${[['train', 'Treino'], ['val', 'Validação'], ['test', 'Teste']].map(([s, l]) => `<div data-im="${s}"><div class="ai-meta">${l}</div><b class="fs-5">${I[s][k]}</b> de ${I[s].total}</div>`).join('')}</div>
      <div class="ai-meta mt-1">Só contam as imagens em que as classes escolhidas foram verificadas: não estar anotado não quer dizer que o objecto não exista.${I.excluded ? ` ${I.excluded} imagens ficam de fora por também estarem no teste.` : ''}</div>
      ${extra ? `<label class="small mt-2"><input type="checkbox" class="form-check-input me-1" name="assume" ${as ? 'checked' : ''}>As imagens já anotadas estão completas: o que não está anotado nelas não existe</label>` : ''}
      ${I.test.total ? `<div class="mt-2"><label class="small"><input type="checkbox" class="form-check-input me-1" name="eval_test" ${el.querySelector('[name="eval_test"]')?.checked === false ? '' : 'checked'}>Medir no teste quando acabar</label>${O.test_uses ? `<div class="ai-meta">O teste desta versão já mediu ${O.test_uses} ${O.test_uses > 1 ? 'modelos' : 'modelo'}. Escolher um modelo por estes números torna a medida optimista.</div>` : ''}</div>`
        : '<div class="small text-warning-emphasis mt-2">Esta versão não tem imagens de teste: só haverá métricas de validação, que tendem a ser optimistas.</div>'}`;
  }
  async function reclass() {
    const my = gen, q = ++optSeq, c = classes();
    if (!c.length) return;
    try { const r = await A.api('tr_options', null, {version_id: ver(), classes: c.join(',')}); if (my !== gen || q !== optSeq) return; O.images = r.images; images(); } catch (e) { if (my === gen) msg(e.message); }
  }
  const msg = t => { const m = el.querySelector('#trMsg'); if (m) m.textContent = t; };
  async function create(b) {
    const F = el.querySelector('#trF'), f = fw(), params = {};
    if (!f.bases.length) throw new Error('Falta um modelo base aprovado.');
    if (!classes().length) throw new Error('Escolhe pelo menos uma classe.');
    if (!F.license.checked) throw new Error('Falta aceitar as condições de licença.');
    for (const x of F.querySelectorAll('[data-p]')) {
      if (x.type === 'number' && !x.checkValidity()) throw new Error(`${x.closest('div').querySelector('label').textContent}: valor fora dos limites`);
      params[x.dataset.p] = x.type === 'checkbox' ? x.checked : x.type === 'number' ? (x.value === '' ? null : +x.value) : x.value;
    }
    const bs = f.bases[+F.base.value], my = gen;
    b.innerHTML = 'A preparar os dados…';
    try {
      const r = await A.api('tr_create', {version_id: ver(), framework: f.id, base: {id: bs.id, version: bs.version}, params, classes: classes(), assume_complete: F.assume?.checked || false, eval_test: F.eval_test ? F.eval_test.checked : false,
        name: F.name.value, model_id: F.model_id.value.trim(), server_id: +F.server_id.value || null, vram_mb: +F.vram_mb.value || null, accept_license: true});
      if (my === gen) location.hash = '#/training?run=' + r.uuid;
    } finally { b.innerHTML = '<i class="bi bi-play-fill"></i> Treinar'; }
  }

  // ── um treino ──
  async function detail(first) {
    const my = gen;
    clearTimeout(timer);
    if (first) el.innerHTML = head() + '<div class="ai-meta">A carregar…</div>';
    let r;
    try { r = await A.api('tr_get', null, {uuid: P.run}); }
    catch (e) { if (my !== gen) return; if (first) return fail(e); timer = setTimeout(() => { if (my === gen) detail(); }, 20000); return; }
    if (my !== gen) return;
    D = r; draw();
    if (busy(r.training.status)) timer = setTimeout(() => { if (my === gen) detail(); }, 8000);
  }
  const det = (k, t, body) => `<details class="mt-3" data-o="${k}" ${open[k] ? 'open' : ''}><summary>${t}</summary><div class="mt-2">${body}</div></details>`;
  function draw() {
    const t = D.training, c = t.config, s = t.summary, L = D.jobs.filter(j => j.live && j.status === 'running').pop(), p = L?.live.progress, can = D.can;
    el.querySelectorAll('details[data-o]').forEach(d => { open[d.dataset.o] = d.open; });
    CH.reset();
    const m = D.metrics, last = m[m.length - 1];
    const btn = (a, l, cls = 'outline-secondary') => `<button class="btn btn-sm btn-${cls}" data-a="${a}">${armed === a ? 'Confirmar: ' + l.toLowerCase() : l}</button>`;
    el.innerHTML = `${head()}${back}
      <div class="d-flex flex-wrap gap-2 align-items-center"><h5 class="mb-0">${esc(t.name)}</h5>${badge(t.status)}<span class="ms-auto d-flex flex-wrap gap-2">${t.model.version ? `<a class="btn btn-sm btn-outline-secondary" href="#/experiments?ref=tr:${esc(t.uuid)}"><i class="bi bi-graph-up"></i> Erros e comparação</a>` : ''}${can.resume ? btn('resume', `Retomar da época ${D.checkpoints[0].epoch}`, 'primary') : ''}${can.restart ? btn('restart', 'Recomeçar do zero') : ''}${can.cancel ? btn('cancel', 'Cancelar', 'outline-danger') : ''}</span></div>
      <div class="ai-meta">${esc(t.framework_label)} a partir de ${esc(t.base.id)} ${esc(t.base.version)} · «${esc(t.dataset.name)}» v${t.dataset.number} · lançado por ${esc(t.created_by)} ${esc(A.ago(t.created_at).replace(/^(?=\d)/, 'há '))}</div>
      <div id="trMsg" class="small text-danger" role="alert"></div>
      ${t.error ? `<div class="alert alert-${t.status === 'cancelled' ? 'secondary' : 'danger'} py-2 mt-2">${esc(t.error)}${can.resume ? ' O treino pode continuar do último checkpoint.' : ''}</div>` : ''}
      ${L ? `<div class="ai-stat mt-3" id="trLive"><div class="d-flex flex-wrap gap-2 small"><b>${KIND[L.kind]}</b> ${badge(L.live.status, JS)} <span>${esc(p?.msg || '')}</span><span class="ms-auto ai-meta">${L.live.server ? 'em ' + esc(L.live.server) : 'à espera de um servidor com GPU livre'}${p?.eta ? ' · faltam cerca de ' + dur(p.eta) : ''}</span></div>
        <div class="progress mt-2" style="height:6px" role="progressbar" aria-valuenow="${Math.round(p?.pct || 0)}" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width:${Math.max(0, Math.min(100, +p?.pct || 0))}%"></div></div></div>` : ''}
      ${t.model.version ? `<div class="alert alert-${t.model.status === 'approved' ? 'success' : 'info'} py-2 mt-3" id="trModel"><i class="bi bi-boxes"></i> Registado em <a href="#/models">Models</a> como <code>${esc(t.model.id)}</code> ${esc(t.model.version)}${t.model.status === 'draft' ? ': por aprovar. Um administrador tem de o aprovar antes de se poder usar.' : ` (${mstate(t.model.status) || 'já não existe'})`}</div>` : ''}
      ${evals(t)}
      ${m.length ? `<h6 class="mt-4">Durante o treino</h6><div class="ai-meta">Medidas da validação em cada época${s ? `; melhor época: ${s.best_epoch} de ${s.epochs}${s.stopped_early ? ' (parou por deixar de melhorar)' : ''}` : last ? `, até à ${last.epoch}.ª de ${t.epochs}` : ''}.</div>
        <div class="row g-3 mt-0">${chart('Qualidade na validação', [['map50', 'mAP50'], ['map', 'mAP50-95']], m, v => pc(v), 1)}${chart(m.some(r => r.val_loss !== undefined) ? 'Perda' : 'Perda no treino', [['train_loss', 'treino'], ['val_loss', 'validação']], m, v => num(v, 3))}</div>
        ${det('tab', 'Ver em tabela', table(m))}` : busy(t.status) ? '<div class="ai-meta mt-3">As métricas aparecem no fim da primeira época.</div>' : ''}
      ${det('cfg', 'Configuração e reprodutibilidade', config(t, c, s))}
      ${det('job', `Tarefas (${D.jobs.length})`, `<table class="table table-sm small"><thead><tr><th>Tarefa</th><th>Estado</th><th>Começou de</th><th></th><th></th></tr></thead><tbody>${D.jobs.map(j => `<tr><td>${KIND[j.kind]} ${j.attempt > 1 ? `(${j.attempt}.ª tentativa)` : ''}</td><td>${badge(j.live?.status || j.status, JS)}</td><td>${j.resumed_from ? 'checkpoint da época ' + +(j.resumed_from.match(/e(\d+)$/) || [])[1] : j.kind === 'train' ? 'modelo base' : ''}</td><td>${j.error ? `<span class="text-danger">${esc(j.error)}</span>` : ''}</td><td><a href="#/jobs?job=${esc(j.job_uuid)}">registo</a></td></tr>`).join('')}</tbody></table>`)}
      ${det('ck', `Checkpoints no MinIO (${D.checkpoints.length})`, `${D.checkpoints.length ? `<div class="small">${D.checkpoints.map(k => `<div>Época ${k.epoch} <span class="ai-meta">${esc(k.key)}</span></div>`).join('')}</div>` : ''}<div class="ai-meta">${c.params.checkpoint_every ? `Guarda-se um a cada ${c.params.checkpoint_every} épocas.` : 'Guardar no MinIO está desligado neste treino.'} Os checkpoints ficam guardados: o PK não apaga ficheiros.</div>`)}
      ${det('art', `Ficheiros (${D.artifacts.length})`, files())}`;
  }
  function evals(t) {
    const V = t.evals.val, T = t.evals.test, has = t.config.truth, box = (k, e) => {
      const fj = D.jobs.filter(j => j.kind === k).pop();
      if (!e) return `<div class="col-md-6"><div class="ai-stat h-100" data-ev="${k}"><b>${KIND[k]}</b><div class="ai-meta">${!has[k] ? 'Este treino não tem imagens de teste verificadas.' : fj?.status === 'running' ? 'A medir…' : fj?.error ? esc(fj.error) : k === 'test' ? 'Ainda não medido.' : 'Por medir.'}</div>${D.can.eval && has[k] && (k === 'val' || V) ? `<button class="btn btn-sm btn-outline-primary mt-2" data-a="eval" data-k="${k}">${armed === 'eval' + k ? 'Confirmar: medir uma única vez' : 'Medir agora'}</button>` : ''}</div></div>`;
      return `<div class="col-md-6"><div class="ai-stat h-100" data-ev="${k}"><b>${KIND[k]}</b> <span class="ai-meta">${e.images} imagens, ${e.total.gt} objectos</span><div class="d-flex flex-wrap gap-4 mt-1">${[['ap', 'mAP50-95'], ['ap50', 'mAP50'], ['precision', 'Precisão'], ['recall', 'Recall']].map(([m, l]) => `<div><div class="ai-meta">${l}</div><b class="fs-5">${pc(e.total[m])}</b></div>`).join('')}</div>
        <div class="ai-meta">Limiar de confiança ${num(e.conf, 2)}, ${k === 'val' ? 'o que dá o melhor F1 nestas imagens' : 'escolhido na validação'}${e.ms_per_image ? ` · ${num(e.ms_per_image, 0)} ms por imagem` : ''}</div>
        <details class="mt-1" data-o="ev${k}" ${open['ev' + k] ? 'open' : ''}><summary class="small">Por classe</summary><div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr><th>Classe</th><th class="text-end">Objectos</th><th class="text-end">mAP50-95</th><th class="text-end">mAP50</th><th class="text-end">Precisão</th><th class="text-end">Recall</th></tr></thead><tbody>${e.classes.map(c => `<tr><td>${esc(c.name)}</td><td class="text-end">${c.gt}</td><td class="text-end">${pc(c.ap)}</td><td class="text-end">${pc(c.ap50)}</td><td class="text-end">${pc(c.precision)}</td><td class="text-end">${pc(c.recall)}</td></tr>`).join('')}</tbody></table></div></details></div></div>`;
    };
    if (!t.model.version) return '';
    return `<h6 class="mt-4">Avaliação do modelo final</h6><div class="row g-3">${box('val', V)}${box('test', T)}</div>${T && D.test_uses > 1 ? `<div class="ai-meta mt-1">O teste desta versão já mediu ${D.test_uses} modelos: escolher entre eles por estes números torna a medida optimista.</div>` : ''}`;
  }
  const chart = (title, series, rows, fmt, top) => CH.line(title, series.map(([k, l], i) => ({l, c: SER[i], pts: rows.filter(r => typeof r[k] === 'number').map(r => [r.epoch, r[k]])})), fmt, top);
  const table = m => `<div class="table-responsive" style="max-height:320px"><table class="table table-sm small"><thead><tr><th>Época</th><th class="text-end">mAP50</th><th class="text-end">mAP50-95</th><th class="text-end">Precisão</th><th class="text-end">Recall</th><th class="text-end">Perda treino</th><th class="text-end">Perda validação</th><th class="text-end">Taxa</th><th class="text-end">Tempo</th></tr></thead><tbody>${m.map(r => `<tr><td>${r.epoch}</td><td class="text-end">${pc(r.map50)}</td><td class="text-end">${pc(r.map)}</td><td class="text-end">${pc(r.precision)}</td><td class="text-end">${pc(r.recall)}</td><td class="text-end">${num(r.train_loss, 4)}</td><td class="text-end">${num(r.val_loss, 4)}</td><td class="text-end">${r.lr === undefined ? '—' : (+r.lr).toExponential(1)}</td><td class="text-end">${dur(r.seconds)}</td></tr>`).join('')}</tbody></table></div>`;
  function config(t, c, s) {
    const kv = (k, v) => `<tr><th class="fw-normal ai-meta" style="width:240px">${esc(k)}</th><td style="word-break:break-word">${esc(v)}</td></tr>`;
    return `<table class="table table-sm small"><tbody>${kv('Versão do dataset', `${t.dataset.name} v${t.dataset.number} (manifesto ${String(t.dataset.manifest_sha256).slice(0, 16)}…)`)}${kv('Imagens', `${c.images.train} de treino, ${c.images.val} de validação, ${c.images.test} de teste; ${c.boxes} objectos no treino`)}${c.excluded ? kv('Excluídas por estarem no teste', c.excluded) : ''}
      ${c.sources ? kv('Origem das anotações de treino', `${c.sources.human} imagens anotadas por pessoas, ${c.sources.pseudo} com pseudo-labels (${c.sources.pseudo_boxes} objectos automáticos, por confirmar)`) : ''}${c.distill ? kv('Knowledge distillation', `${c.distill.method}, professor ${c.distill.teacher.id} ${c.distill.teacher.version}, peso ${c.distill.weight}`) : ''}
      ${kv('Imagens sem cobertura registada', c.assume_complete ? 'aceites como completas, por declaração de quem lançou' : 'não usadas')}${kv('Classes (índice no modelo)', c.classes.map(x => `${x.index} ${x.name}`).join(', '))}${kv('Licença da implementação', `${c.license.spdx}, aceite em ${c.license.accepted_at}`)}${kv('Pedido (SHA-256)', t.request_sha)}
      ${Object.entries(c.params).map(([k, v]) => kv(k, v)).join('')}${s ? kv('Pacote', `${s.package.name} ${s.package.version}`) + kv('Duração', dur(s.seconds)) + (s.peak_vram_mb ? kv('Pico de VRAM', size(s.peak_vram_mb * 1048576)) : '') + Object.entries(s.environment).map(([k, v]) => kv(k, v)).join('') : ''}</tbody></table>`;
  }
  const files = () => D.artifacts.length ? `<div class="table-responsive" style="max-height:360px"><table class="table table-sm small"><tbody>${D.artifacts.map((a, i) => `<tr><td style="word-break:break-all">${/\.(json|jsonl|txt|log|csv|yaml)$/.test(a.key) && a.size <= 1048576 ? `<a href="#" data-a="file" data-i="${i}">${esc(a.key)}</a>` : esc(a.key)}</td><td class="text-end text-nowrap">${size(a.size)}</td><td class="ai-meta"><code title="${esc(a.sha256)}">${esc(String(a.sha256).slice(0, 12))}</code></td></tr>`).join('')}</tbody></table></div>` : '<div class="ai-meta">Nada por agora.</div>';

  async function onClick(ev) {
    const b = ev.target.closest('[data-a]');
    if (!b) return;
    ev.preventDefault();
    const k = b.dataset.a, my = gen;
    try {
      if (k === 'file') {
        const a = D.artifacts[+b.dataset.i], bd = A.modal(a.key.split('/').pop(), '<div class="ai-meta">A carregar…</div>', 'xl');
        try { bd.innerHTML = `<pre class="small mb-0" style="max-height:70vh;overflow:auto">${esc((await A.api('tr_file', null, {uuid: P.run, key: a.key})).text)}</pre>`; } catch (e) { bd.innerHTML = `<div class="alert alert-danger mb-0">${esc(e.message)}</div>`; }
        return;
      }
      msg('');
      if (k === 'create') { b.disabled = true; await create(b); return; }
      const arm = k + (b.dataset.k || '');
      if ((k === 'cancel' || k === 'restart' || (k === 'eval' && b.dataset.k === 'test')) && armed !== arm) { armed = arm; draw(); return; }
      b.disabled = true;
      if (k === 'cancel') await A.api('tr_cancel', {uuid: P.run});
      else if (k === 'eval') await A.api('tr_eval', {uuid: P.run, split: b.dataset.k});
      else await A.api('tr_resume', {uuid: P.run, restart: k === 'restart'});
      if (my !== gen) return;
      armed = ''; await detail();
    } catch (e) { if (my !== gen) return; msg(e.message); b.disabled = false; }
    finally { if (k === 'create' && my === gen) b.disabled = false; }
  }
  function onChange(ev) {
    const t = ev.target;
    if (t.name === 'framework') framework();
    if (t.name === 'base') size0();
    else if (t.name === 'assume') images();
    else if (t.dataset.cl) reclass();
  }
  A.register('training', {render, onData() {}, destroy});
})();
