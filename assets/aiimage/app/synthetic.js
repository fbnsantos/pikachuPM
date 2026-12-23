// AI Image → Imagens sintéticas: alterar imagens de treino com uma instrução, em modelos que correm nos servidores próprios (api/aiimage_genimg.php).
//   #/synthetic             pedido novo e pedidos anteriores do dataset do contexto
//   #/synthetic?run=<uuid>  resultado de um pedido: antes/depois, escolher o que entra no treino
// Quem garante que nada disto chega à validação ou ao teste é o PK; esta página só o mostra.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, P = {}, gen = 0, timer = null, O = null, R = null, runs = [], pics = [], G = null, sel = new Set(), msg = null, form = null, busy = false;
  const ST = {queued: ['em espera', 'secondary'], ready: ['pronto', 'success'], failed: ['falhou', 'danger'], cancelled: ['cancelado', 'dark']};
  const IDEAS = [['Chuva', 'Make it look like it is raining, with wet leaves and overcast light. Keep every plant and object in exactly the same place.'],
    ['Fim do dia', 'Change the lighting to low golden sunset light with long shadows. Keep every plant and object in exactly the same place.'],
    ['Nevoeiro', 'Add light morning fog. Keep every plant and object in exactly the same place.'], ['Noite com foco', 'Make it night, lit only by a lamp mounted on a robot. Keep every plant and object in exactly the same place.']];
  const ver = () => A.ctx?.version_id || null;
  const img = (u, s, v) => `api/aiimage.php?action=gi_image&uuid=${encodeURIComponent(u)}&sha=${encodeURIComponent(s)}&v=${v}`;
  const gb = m => (m / 1024).toFixed(0) + ' GB', num = (n, a, b) => `${n} ${n === 1 ? a : b}`;
  const head = '<h4><i class="bi bi-images"></i> Imagens sintéticas</h4>';
  const fail = e => { if (el) el.innerHTML = `${head}<div class="alert alert-danger">${esc(e.message)}</div>`; };
  const note = () => msg ? `<div class="alert alert-${msg.ok ? 'success' : 'danger'} py-2 small" role="status">${esc(msg.t)}</div>` : '';
  const badge = r => {
    const j = r.status === 'queued' && r.job, p = j && j.progress, pct = p && (p.pct ?? p.percent);
    const [t, c] = j && j.status === 'running' ? ['a gerar' + (pct != null ? ' ' + Math.round(pct) + '%' : ''), 'primary'] : ST[r.status] || [r.status, 'secondary'];
    return `<span class="badge bg-${c}">${esc(t)}</span>`;
  };

  function render(container, data, params) {
    el = container.appendChild(document.createElement('div'));
    clearTimeout(timer); gen++; P = params || {}; O = R = G = null; runs = []; pics = []; sel = new Set(); msg = null; busy = false;
    el.innerHTML = `<style>.gi-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:.75rem}.gi-card{border:1px solid var(--bs-border-color);border-radius:.5rem;overflow:hidden}.gi-card.on{outline:3px solid var(--bs-primary)}
      .gi-pair{display:grid;grid-template-columns:1fr 1fr;gap:2px}.gi-pair img{width:100%;height:150px;object-fit:cover;background:var(--bs-secondary-bg)}.gi-pick{display:grid;grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:.4rem;max-height:340px;overflow:auto}
      .gi-pick button{border:2px solid transparent;border-radius:.4rem;padding:0;overflow:hidden;height:84px;background:var(--bs-secondary-bg);font-size:.7rem}.gi-pick button[aria-pressed=true]{border-color:var(--bs-primary)}.gi-pick img{width:100%;height:100%;object-fit:cover}</style><div id="gi"><div class="ai-meta">A carregar…</div></div>`;
    el.addEventListener('click', onClick); el.addEventListener('change', onChange); el.addEventListener('input', onInput);
    el = el.querySelector('#gi');
    if (P.run) return result(true);
    form = form && form.v === ver() ? form : {v: ver(), prompt: '', model: '', server: '', mode: 'sample', n: 50, variants: 1, seed: '', mp: 1, low: false, shas: new Set()};
    if (!ver()) { el.innerHTML = head + '<div class="ai-empty">Escolhe um dataset e uma versão no topo.</div>'; return; }
    return start();
  }
  function destroy() { gen++; clearTimeout(timer); el = null; }

  // ── pedido novo ──
  async function start() {
    const my = gen;
    try { [O, {runs}] = await Promise.all([A.api('gi_models', null, {version_id: ver()}), A.api('gi_runs', null, {version_id: ver()})]); } catch (e) { return my === gen && fail(e); }
    if (my !== gen) return;
    draw(); again();
  }
  function again() {
    clearTimeout(timer);
    const my = gen;
    if (runs.some(r => r.status === 'queued')) timer = setTimeout(async () => {
      try { if (!document.hidden) { const r = await A.api('gi_runs', null, {version_id: ver()}); if (my !== gen) return; runs = r.runs; const b = el.querySelector('#giRuns'); if (b) b.innerHTML = runsHtml(); } } catch (e) { /* tenta na próxima */ }
      if (my === gen) again();
    }, 5000);
  }
  const model = () => O.models.find(m => m.model_id + ':' + m.version === form.model) || O.models[0];
  function draw() {
    const m = O.models.length ? model() : null, f = form, on = O.models.some(x => x.servers.length);
    if (m) f.model = m.model_id + ':' + m.version;
    el.innerHTML = `${head}
      <div class="ai-meta mb-3" style="max-width:900px">Cria variações de imagens de treino a partir de uma instrução escrita (outra luz, chuva, outro fundo). O modelo corre nos vossos servidores: sem custos por imagem e sem enviar nada para fora.
        Só se parte de imagens de treino ou ainda sem split, e o resultado só pode ser usado em treino.</div>${note()}
      ${O.conflicts ? `<div class="alert alert-warning d-flex flex-wrap gap-2 align-items-center"><span>${num(O.conflicts, 'imagem sintética vem', 'imagens sintéticas vêm')} de originais que são agora de validação ou teste. Enquanto lá estiverem, a versão não se pode publicar.</span>
        ${O.can_accept ? '<button class="btn btn-sm btn-warning ms-auto" data-a="fix">Retirar as que estão em conflito</button>' : ''}</div>` : ''}
      ${O.blocked ? `<div class="alert alert-warning">${esc(O.blocked)}</div>` : !O.can_run ? '<div class="ai-meta mb-3">O teu papel neste projecto permite ver os resultados, mas não gerar imagens.</div>'
        : !O.models.length ? '<div class="alert alert-info">Ainda não há nenhum modelo para isto. Um administrador activa-o em <a href="#/models">Models</a> → «Enviar pesos e activar» → «Edição de imagens».</div>'
        : !on ? `<div class="alert alert-info">O modelo ${esc(O.models[0].name)} está aprovado, mas nenhum servidor o tem instalado. Um administrador activa-o em <a href="#/models">Models</a>.</div>` : formHtml(m)}
      <h6 class="mt-4">Pedidos deste dataset</h6><div id="giRuns">${runsHtml()}</div>`;
    if (G === null && f.mode === 'pick' && el.querySelector('#giPick')) gallery();
    count();
  }
  function formHtml(m) {
    const f = form, srv = m.servers.filter(s => s.can_pick);
    return `<div class="ai-stat" id="giForm" style="max-width:900px">
      <label class="form-label fw-semibold mb-1" for="giPrompt">O que mudar nas imagens</label>
      <textarea class="form-control" id="giPrompt" rows="3" maxlength="1500" data-f="prompt" placeholder="Descreve a alteração. Em inglês costuma resultar melhor.">${esc(f.prompt)}</textarea>
      <div class="d-flex flex-wrap gap-1 mt-1 mb-3"><span class="ai-meta me-1">Exemplos:</span>${IDEAS.map((x, i) => `<button type="button" class="btn btn-sm btn-outline-secondary py-0" data-idea="${i}">${esc(x[0])}</button>`).join('')}</div>
      <div class="row g-2 mb-2"><div class="col-md-5"><label class="form-label small mb-0" for="giModel">Modelo</label><select class="form-select form-select-sm" id="giModel" data-f="model">${O.models.map(x => `<option value="${esc(x.model_id + ':' + x.version)}" ${x === m ? 'selected' : ''} ${x.servers.length ? '' : 'disabled'}>${esc(x.name)} ${esc(x.version)}${x.servers.length ? '' : ' (não instalado)'}</option>`).join('')}</select></div>
        <div class="col-md-4"><label class="form-label small mb-0" for="giServer">Servidor</label><select class="form-select form-select-sm" id="giServer" data-f="server"><option value="">automático (${esc(m.servers.map(s => s.name).join(', '))})</option>${srv.map(s => `<option value="${s.id}" ${String(s.id) === String(f.server) ? 'selected' : ''}>${esc(s.name)}${s.online ? '' : ' (offline)'}</option>`).join('')}</select></div>
        <div class="col-md-3"><label class="form-label small mb-0" for="giVar">Variantes por imagem</label><select class="form-select form-select-sm" id="giVar" data-f="variants">${[1, 2, 3, 4].map(n => `<option ${n === +f.variants ? 'selected' : ''}>${n}</option>`).join('')}</select></div></div>
      <div class="ai-meta mb-2">${esc(m.description)}</div>
      <div class="mb-2"><div class="small fw-semibold">Imagens de partida <span class="ai-meta fw-normal">(${O.sources} possíveis nesta versão)</span></div>
        <label class="small me-3"><input type="radio" class="form-check-input me-1" name="giMode" data-f="mode" value="sample" ${f.mode === 'sample' ? 'checked' : ''}>ao acaso</label>
        <label class="small me-3"><input type="radio" class="form-check-input me-1" name="giMode" data-f="mode" value="pick" ${f.mode === 'pick' ? 'checked' : ''}>escolhidas por mim</label>
        ${f.mode === 'sample' ? `<span class="d-inline-flex align-items-center gap-1 small"><label for="giN">no lote:</label><input type="number" class="form-control form-control-sm" style="width:100px" id="giN" min="1" max="${Math.min(O.max_sources, O.sources)}" value="${+f.n}" data-f="n"></span>`
          : '<div class="gi-pick mt-2" id="giPick"><div class="ai-meta">A carregar…</div></div>'}</div>
      <details class="small mb-3" ${f.adv ? 'open' : ''}><summary>Mais opções</summary><div class="row g-2 mt-1"><div class="col-md-4"><label class="form-label small mb-0" for="giMp">Tamanho máximo</label><select class="form-select form-select-sm" id="giMp" data-f="mp">${[[.5, '0,5 MP (rápido)'], [1, '1 MP'], [2, '2 MP (lento)']].map(([v, t]) => `<option value="${v}" ${v === +f.mp ? 'selected' : ''}>${t}</option>`).join('')}</select></div>
        <div class="col-md-4"><label class="form-label small mb-0" for="giSeed">Semente</label><input type="number" class="form-control form-control-sm" id="giSeed" min="0" value="${esc(f.seed)}" data-f="seed" placeholder="ao acaso"></div>
        <div class="col-md-4 d-flex align-items-end"><label><input type="checkbox" class="form-check-input me-1" data-f="low" ${f.low ? 'checked' : ''}>Poupar memória da GPU: ${gb(m.vram_low_mb)} em vez de ${gb(m.vram_mb)}, mais lento</label></div></div></details>
      <div class="d-flex flex-wrap gap-2 align-items-center"><button class="btn btn-primary btn-sm" data-a="test"><i class="bi bi-eye"></i> Experimentar em 4 imagens</button><button class="btn btn-outline-primary btn-sm" data-a="batch"></button><span class="small text-danger" id="giMsg" role="status"></span></div></div>`;
  }
  const total = () => (form.mode === 'pick' ? form.shas.size : Math.min(O.sources, Math.max(0, +form.n || 0))) * +form.variants;
  function count() {
    const b = el && el.querySelector('[data-a="batch"]'), t = el && el.querySelector('[data-a="test"]');
    if (!b) return;
    const n = total(), pick = form.mode === 'pick';
    b.textContent = `Gerar ${num(n, 'imagem', 'imagens')}`; b.disabled = busy || !n || n > O.max_images;
    t.hidden = pick; t.disabled = busy || !O.sources;
  }
  async function gallery() {
    const my = gen; let after = 0, first = true;
    G = [];
    try {
      for (const split of ['train', 'none']) for (after = 0; after !== null && G.length < 300;) {
        const r = await A.api('md_list', null, {version_id: ver(), split, after, limit: 100});
        if (my !== gen) return;
        G.push(...r.items); after = r.next;
        const b = el.querySelector('#giPick'); if (b) { b.innerHTML = G.map(pickHtml).join('') || '<div class="ai-meta">Sem imagens.</div>'; first = false; }
      }
      if (first && el.querySelector('#giPick')) el.querySelector('#giPick').innerHTML = '<div class="ai-meta">Sem imagens.</div>';
    } catch (e) { G = null; const b = el && el.querySelector('#giPick'); if (b) b.innerHTML = `<div class="text-danger small">${esc(e.message)}</div>`; }
  }
  const pickHtml = i => `<button type="button" data-src="${esc(i.sha256)}" aria-pressed="${form.shas.has(i.sha256)}" title="${esc(i.name)}">${i.v?.thumb?.status === 'ready' ? `<img src="${esc(i.v.thumb.url)}" loading="lazy" alt="${esc(i.name)}">` : esc(String(i.name).split('/').pop())}</button>`;
  function runsHtml() {
    return runs.length ? `<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr class="ai-meta"><th>Instrução</th><th>Modelo</th><th>Estado</th><th class="text-end">Geradas</th><th class="text-end">No treino</th><th>Quem</th><th>Quando</th></tr></thead><tbody>
      ${runs.map(r => `<tr><td style="max-width:420px"><a class="d-block text-truncate" href="#/synthetic?run=${esc(r.uuid)}" title="${esc(r.prompt)}">${esc(r.prompt)}</a></td><td class="small">${esc(r.model)}</td><td>${badge(r)}</td><td class="text-end">${r.images}</td><td class="text-end">${r.accepted}</td><td>${esc(r.by || '—')}</td><td class="ai-meta">${esc(A.ago(r.created_at))}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="ai-empty">Ainda não há pedidos neste dataset.</div>';
  }
  async function send(test) {
    const f = form, m = model(), say = t => { const x = el && el.querySelector('#giMsg'); if (x) x.textContent = t; }, n = total();
    if (f.prompt.trim().length < 3) { say('Escreve primeiro o que mudar.'); return el.querySelector('#giPrompt').focus(); }
    const b = {version_id: ver(), model_id: m.model_id, model_version: m.version, prompt: f.prompt.trim(), variants: test ? 1 : +f.variants, max_mp: +f.mp, low_vram: f.low};
    if (f.server) b.server_id = +f.server;
    if (f.seed !== '') b.seed = +f.seed;
    if (f.mode === 'pick') b.shas = [...f.shas]; else b.sample = test ? Math.min(4, O.sources) : Math.min(+f.n, O.sources);
    if (!test && n > O.test_max) { if (!confirm(`Gerar ${n} imagens com ${m.name}? A GPU fica ocupada durante bastante tempo. Nada entra no dataset sem tu escolheres.`)) return; b.confirm = true; }
    busy = true; count(); say('');
    const my = gen;
    try { const r = await A.api('gi_run', b); if (my !== gen) return; location.hash = '#/synthetic?run=' + r.uuid; }
    catch (e) { if (my === gen) { busy = false; count(); say(e.message); } }
  }

  // ── resultado ──
  async function result(first) {
    const my = gen;
    try { const r = await A.api('gi_results', null, {uuid: P.run}); if (my !== gen) return; R = r; pics = r.items; } catch (e) { return my === gen && first && fail(e); }
    drawResult();
    if (R.run.status === 'queued') timer = setTimeout(() => my === gen && result(false), document.hidden ? 20000 : 4000);
  }
  function drawResult() {
    const r = R.run, s = r.summary, can = pics.some(x => !x.accepted);
    el.innerHTML = `${head}<div class="mb-2"><a href="#/synthetic"><i class="bi bi-arrow-left"></i> pedidos</a></div>${note()}
      <div class="ai-stat mb-3"><div class="d-flex flex-wrap gap-2 align-items-center">${badge(r)}<strong style="overflow-wrap:anywhere">${esc(r.prompt)}</strong></div>
        <div class="ai-meta mt-1">${esc(r.model)} · ${num(r.sources, 'imagem de partida', 'imagens de partida')} · semente ${esc(r.params.seed)}${r.job && r.job.server ? ' · em ' + esc(r.job.server) : ''}${s ? ` · ${num(r.images, 'gerada', 'geradas')} em ${Math.round(s.seconds || 0)} s${s.failed ? `, <span class="text-danger">${num(s.failed, 'falhou', 'falharam')}</span>` : ''}` : ''}</div>
        ${r.error ? `<div class="text-danger small mt-1">${esc(r.error)}</div>` : ''}
        ${r.status === 'queued' ? `<div class="small mt-2">${r.job && r.job.progress && r.job.progress.msg ? esc(r.job.progress.msg) : 'À espera de um servidor com GPU livre.'} Podes sair desta página. ${r.mine ? '<button class="btn btn-sm btn-outline-secondary ms-2" data-a="cancel">Cancelar</button>' : ''}</div>`
          : '<button class="btn btn-sm btn-outline-primary mt-2" data-a="reuse"><i class="bi bi-arrow-repeat"></i> Usar esta instrução num pedido novo</button>'}</div>
      ${pics.length ? `<div class="d-flex flex-wrap gap-2 align-items-center mb-2"><span class="small">À esquerda o original, à direita o resultado. Escolhe só as que parecem reais e mantêm os objectos no sítio.</span>
        ${can ? `<span class="ms-auto d-flex gap-2"><button class="btn btn-sm btn-outline-secondary" data-a="all">Escolher todas</button><button class="btn btn-sm btn-success" data-a="accept" ${sel.size && !busy ? '' : 'disabled'}>Acrescentar ao treino (${sel.size})</button></span>` : ''}</div>
        <div class="gi-grid">${pics.map(card).join('')}</div>${R.next ? '<button class="btn btn-sm btn-outline-secondary mt-3" data-a="more">Mostrar mais</button>' : ''}
        <div class="ai-meta mt-3">As anotações do original não são copiadas: confirma-as ou anota as novas no <a href="#/annotation">Annotation Studio</a>.</div>` : ''}`;
  }
  const card = x => `<div class="gi-card ${sel.has(x.sha256) ? 'on' : ''}" data-card="${esc(x.sha256)}"><div class="gi-pair"><img src="${img(P.run, x.src, 'before')}" loading="lazy" alt="original"><a href="${img(P.run, x.sha256, 'full')}" target="_blank" rel="noopener" title="Abrir em tamanho real"><img src="${img(P.run, x.sha256, 'thumb')}" loading="lazy" alt="imagem gerada"></a></div>
      <div class="p-2 small d-flex align-items-center">${x.accepted ? '<span class="text-success"><i class="bi bi-check-circle"></i> no treino</span>' : `<label><input type="checkbox" class="form-check-input me-1" data-pic="${esc(x.sha256)}" ${sel.has(x.sha256) ? 'checked' : ''}>usar no treino</label>`}<span class="ai-meta ms-auto">${x.width}×${x.height}</span></div></div>`;
  async function accept() {
    const my = gen, all = [...sel]; let n = 0, skip = 0, bad = '';
    busy = true; drawResult();
    try {
      for (let i = 0; i < all.length; i += 20) {
        const r = await A.api('gi_accept', {uuid: P.run, shas: all.slice(i, i + 20)});
        n += r.added; skip += r.skipped; bad = r.error || bad;
        for (const s of r.accepted) { sel.delete(s); const x = pics.find(p => p.sha256 === s); if (x) x.accepted = true; }
      }
      msg = {ok: !bad, t: `${num(n, 'imagem acrescentada', 'imagens acrescentadas')} à versão em trabalho.${skip ? ` ${skip} ficaram de fora porque o original é agora de validação ou teste.` : ''}${bad ? ' Algumas falharam: ' + bad : ''}`};
      sel.clear();
    } catch (e) { msg = {ok: false, t: e.message}; }
    if (my !== gen) return;
    busy = false; drawResult();
  }

  // ── eventos ──
  function onInput(ev) { const k = ev.target.dataset.f; if (k === 'prompt' || k === 'n' || k === 'seed') { form[k] = ev.target.value; count(); } }
  function onChange(ev) {
    const t = ev.target, k = t.dataset.f;
    if (t.dataset.pic) { sel[t.checked ? 'add' : 'delete'](t.dataset.pic); return drawResult(); }
    if (!k || k === 'prompt' || k === 'n' || k === 'seed') return;
    form[k] = k === 'low' ? t.checked : t.value;
    form.adv = !!el.querySelector('#giForm details[open]');
    if (k === 'model') form.server = '';
    if (k === 'model' || k === 'mode') { G = null; draw(); } else count();
  }
  async function onClick(ev) {
    const s = ev.target.closest('[data-src]'), i = ev.target.closest('[data-idea]'), b = ev.target.closest('[data-a]');
    if (s) { const k = s.dataset.src, on = !form.shas.has(k); form.shas[on ? 'add' : 'delete'](k); s.setAttribute('aria-pressed', on); return count(); }
    if (i) { form.prompt = el.querySelector('#giPrompt').value = IDEAS[+i.dataset.idea][1]; return; }
    if (!b || busy) return;
    const a = b.dataset.a, my = gen;
    if (a === 'test' || a === 'batch') return send(a === 'test');
    if (a === 'all') { pics.forEach(x => !x.accepted && sel.add(x.sha256)); return drawResult(); }
    if (a === 'accept') return accept();
    if (a === 'reuse') { form = {v: R.run.version_id, prompt: R.run.prompt, model: R.run.model.replace(/ (?=[^ ]*$)/, ':'), server: '', mode: 'sample', n: 50, variants: R.run.params.variants, seed: '', mp: R.run.params.max_mp, low: R.run.params.low_vram, shas: new Set()};
      location.hash = '#/synthetic'; return; }
    b.disabled = true;
    try {
      if (a === 'more') { const r = await A.api('gi_results', null, {uuid: P.run, after: R.next}); if (my !== gen) return; pics.push(...r.items); R.next = r.next; return drawResult(); }
      if (a === 'cancel') { await A.api('gi_cancel', {uuid: P.run}); if (my !== gen) return; clearTimeout(timer); return result(false); }
      if (a === 'fix') { const r = await A.api('gi_fix', {version_id: O.draft_id}); if (my !== gen) return; msg = {ok: true, t: num(r.removed, 'imagem retirada', 'imagens retiradas') + ' da versão em trabalho.'}; return start(); }
    } catch (e) { if (my !== gen) return; msg = {ok: false, t: e.message}; P.run ? drawResult() : draw(); }
  }

  A.register('synthetic', {render, onData() {}, destroy});
})();
