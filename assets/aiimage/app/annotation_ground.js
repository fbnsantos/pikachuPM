// Annotation Studio → Grounding DINO: detecção open-vocabulary (frases em linguagem natural → caixas). O pedido vai para um servidor GPU (Model Runtime)
// através do PK (gd_detect / gd_poll); o resultado é uma PRÉ-VISUALIZAÇÃO. «Aceitar» grava as caixas como propostas automáticas por validar (gd_commit → an_put, origin model,
// pending): NÃO existe validação automática para o Grounding DINO — só uma pessoa as valida. As caixas escolhidas também podem servir de prompts ao SAM 3 («Segmentar com SAM 3»).
// Cada previsão regista modelo, versão, frase (prompt), limiares e confiança. Coordenadas sempre em píxeis da imagem original.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let H = null, S = null;
  const sleep = t => new Promise(r => setTimeout(r, t));
  const ms = v => v == null ? '—' : v >= 1000 ? (v / 1000).toFixed(2) + ' s' : Math.round(v) + ' ms';
  const lsKey = () => 'aiGD:' + (H.img()?.dataset?.id ?? '0');

  function fresh() {
    let rows = null;
    return {open: false, models: null, server: null, rows, box: 0.35, txt: 0.25, ghosts: [], last: null, seq: 0, run: null, busy: false, info: '', panel: null, meta: null};
  }
  function loadRows() {
    try { const r = JSON.parse(localStorage.getItem(lsKey()) || 'null'); if (Array.isArray(r) && r.length) return r.filter(x => x && typeof x.text === 'string').slice(0, 32); } catch (e) {}
    return [{text: '', class_id: H.activeClass()}];
  }
  const saveRows = () => { try { localStorage.setItem(lsKey(), JSON.stringify(S.rows)); } catch (e) {} };

  function layer() {
    const K = H.K();
    if (!K) return null;
    if (!K.gd) { K.gd = new Konva.Layer({listening: false}); K.stage.add(K.gd); }
    return K.gd;
  }
  async function ensureModels() {
    if (S.models) return;
    try { S.models = await A.api('gd_models', null, {}); } catch (e) { S.models = {models: [], sam_models: [], servers: [], error: e.message}; }
    const ok = S.models.servers.find(s => Object.values(s.models).some(m => m.state === 'loaded')) || S.models.servers[0];
    S.server = S.server && S.models.servers.some(s => s.id === S.server) ? S.server : (ok ? ok.id : null);
  }

  function panel() {
    const host = H.el()?.querySelector('#asSt');
    if (!host) return null;
    if (!S.panel || !host.contains(S.panel)) {
      S.panel = document.createElement('div');
      S.panel.className = 'ai-as-gd';
      S.panel.style.cssText = 'position:absolute;right:8px;top:8px;width:300px;z-index:4;background:var(--bs-body-bg);border:1px solid var(--bs-border-color);border-radius:6px;padding:8px;font-size:.78rem;box-shadow:0 2px 10px #0004;max-height:calc(100% - 16px);overflow:auto';
      S.panel.addEventListener('click', onPanel);
      S.panel.addEventListener('change', onChange);
      S.panel.addEventListener('input', ev => {
        const t = ev.target;
        if (t.dataset.t != null) { S.rows[+t.dataset.t].text = t.value; saveRows(); }
        else if (t.id === 'gdBt') { S.box = +t.value; const o = S.panel.querySelector('#gdBtv'); if (o) o.textContent = S.box.toFixed(2); }
        else if (t.id === 'gdTt') { S.txt = +t.value; const o = S.panel.querySelector('#gdTtv'); if (o) o.textContent = S.txt.toFixed(2); }
      });
      S.panel.addEventListener('keydown', ev => { if (ev.target.dataset.t != null && ev.key === 'Enter') { ev.preventDefault(); detect(); } ev.stopPropagation(); });
      host.appendChild(S.panel);
    }
    return S.panel;
  }
  function draw() {
    const P = panel();
    if (!P) return;
    const cls = H.classes(), mm = S.models, srv = mm?.servers || [];
    const cur = srv.find(s => s.id === S.server), st = cur ? Object.values(cur.models)[0] : null;
    const gh = S.ghosts;
    P.innerHTML = `<div class="d-flex align-items-center gap-1 mb-1"><b><i class="bi bi-binoculars"></i> Grounding DINO</b><span class="ai-meta ms-auto">propostas por validar</span>
        <button class="btn btn-sm btn-link p-0" data-a="close" title="fechar (Esc)"><i class="bi bi-x-lg"></i></button></div>
      ${mm?.error ? `<div class="alert alert-warning py-1 small mb-1">${esc(mm.error)}</div>` : !mm ? '<div class="ai-meta">A carregar…</div>' : !mm.models.length ? '<div class="alert alert-warning py-1 small mb-1">Não há nenhum modelo Grounding DINO aprovado (Models → Grounding DINO).</div>' : !srv.length ? '<div class="alert alert-warning py-1 small mb-1">Nenhum servidor GPU disponível para ti (precisas de ser gestor/investigador).</div>' : ''}
      <select id="gdSrv" class="form-select form-select-sm mb-1" title="servidor GPU">${srv.map(s => `<option value="${s.id}" ${s.id === S.server ? 'selected' : ''}>${esc(s.name)}${Object.values(s.models)[0] ? ' · ' + esc(Object.values(s.models)[0].state) : ''}</option>`).join('')}</select>
      <div class="ai-meta mb-1">Descreve o que procurar (uma frase por linha; minúsculas, sem pontos) e a classe que as caixas terão:</div>
      ${S.rows.map((r, i) => `<div class="input-group input-group-sm mb-1"><input class="form-control" data-t="${i}" maxlength="100" placeholder="ex.: cacho de uvas" value="${esc(r.text)}">
        <select class="form-select" data-c="${i}" style="max-width:38%">${cls.map(c => `<option value="${c.id}" ${c.id === r.class_id ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select>
        <button class="btn btn-outline-secondary" data-rm="${i}" ${S.rows.length < 2 ? 'disabled' : ''} title="remover">×</button></div>`).join('')}
      <div class="d-flex align-items-center gap-1 mb-1"><button class="btn btn-sm btn-link p-0" data-a="add">+ frase</button>
        <button class="btn btn-sm btn-primary ms-auto" data-a="run" ${S.busy ? 'disabled' : ''}>Detectar</button></div>
      <label class="d-flex align-items-center gap-1" title="confiança mínima da caixa (box_threshold)">caixa <input id="gdBt" type="range" min="0.05" max="0.95" step="0.05" value="${S.box}" class="form-range"> <span id="gdBtv">${S.box.toFixed(2)}</span></label>
      <label class="d-flex align-items-center gap-1 mb-1" title="confiança mínima da associação ao texto (text_threshold)">texto <input id="gdTt" type="range" min="0.05" max="0.95" step="0.05" value="${S.txt}" class="form-range"> <span id="gdTtv">${S.txt.toFixed(2)}</span></label>
      <div class="small mb-1" id="gdStat">${S.busy ? '<span class="spinner-border spinner-border-sm"></span> ' : ''}${S.info}</div>
      ${gh.length ? `<div class="border rounded p-1 mb-1" style="max-height:160px;overflow:auto">${gh.map((g, i) => `<label class="d-flex align-items-center gap-1"><input type="checkbox" data-g="${i}" ${g.on ? 'checked' : ''}>
          <span style="width:10px;height:10px;background:${esc(H.color(g.ann.class.id))};display:inline-block;border-radius:2px"></span> ${esc(H.className(g.ann.class.id))}
          <span class="ai-meta text-truncate" title="frase detectada">${esc(g.ann.attributes?.gd_phrase || '')}</span><span class="ai-meta ms-auto">${g.ann.confidence != null ? Math.round(g.ann.confidence * 100) + '%' : ''}</span></label>`).join('')}</div>
        <div class="d-grid gap-1"><button class="btn btn-sm btn-success" data-a="accept" title="Enter">Aceitar como propostas</button>
          <button class="btn btn-sm btn-outline-success" data-a="sam" ${mm?.sam_models?.length ? '' : 'disabled'} title="usa as caixas escolhidas (≤ 16) como prompts do SAM 3 → máscaras (também propostas)">Segmentar com SAM 3</button></div>` : ''}
      <div class="d-flex gap-1 mt-1"><button class="btn btn-sm btn-outline-secondary" data-a="clear" ${gh.length || S.busy ? '' : 'disabled'}>${S.busy ? 'Cancelar' : 'Limpar'}</button>
        <button class="btn btn-sm btn-outline-secondary ms-auto" data-a="batch" title="detecção em lote"><i class="bi bi-collection"></i></button>
        <button class="btn btn-sm btn-outline-secondary" data-a="bench" title="medir latência nos servidores"><i class="bi bi-speedometer2"></i></button>
        <button class="btn btn-sm btn-outline-secondary" data-a="perf" title="desempenho por servidor"><i class="bi bi-graph-up"></i></button></div>
      <div class="ai-meta mt-1"><i class="bi bi-shield-exclamation"></i> As detecções automáticas ficam separadas das anotações humanas: só uma pessoa as valida (filtro «origem» no painel de camadas).</div>
      ${st && st.state !== 'loaded' ? '<div class="ai-meta mt-1">O modelo não está carregado: o 1.º pedido carrega-o (pode demorar).</div>' : ''}`;
  }
  function onChange(ev) {
    const t = ev.target;
    if (t.id === 'gdSrv') S.server = +t.value;
    else if (t.dataset.c != null) { S.rows[+t.dataset.c].class_id = +t.value; saveRows(); }
    else if (t.dataset.g != null) { const g = S.ghosts[+t.dataset.g]; g.on = t.checked; g.node.visible(g.on); layer().batchDraw(); }
  }
  async function onPanel(ev) {
    const b = ev.target.closest('button[data-a],button[data-rm]');
    if (!b) return;
    if (b.dataset.rm != null) { S.rows.splice(+b.dataset.rm, 1); saveRows(); return draw(); }
    const a = b.dataset.a;
    if (a === 'close') return H.setTool('select');
    if (a === 'add') { S.rows.push({text: '', class_id: H.activeClass()}); saveRows(); draw(); return S.panel.querySelector(`[data-t="${S.rows.length - 1}"]`)?.focus(); }
    if (a === 'run') return detect();
    if (a === 'clear') return S.busy ? cancel() : (clearGhosts(), S.info = '', draw());
    if (a === 'accept') return accept();
    if (a === 'sam') return toSam();
    try { await A.lib('models_grounding', 'models'); } catch (e) { S.info = esc(e.message); return draw(); }
    const X = window.AIIMG_GD, img = H.img(), good = S.rows.filter(r => r.text.trim());
    if (a === 'perf') return X.metrics();
    if (a === 'batch') return X.batch({version_id: img.dataset.version_id, dataset_id: img.dataset.id, classes: H.classes(), prompts: good});
    if (a === 'bench') { if (!good.length) return flash('Escreve uma frase para medir.'); return X.bench({version_id: img.dataset.version_id, sha256: img.image.sha256, class_id: good[0].class_id, text: good[0].text.trim()}); }
  }
  function flash(t) { S.info = `<span class="text-danger">${esc(t)}</span>`; draw(); }

  // ── pedidos ──
  async function detect() {
    const prompts = S.rows.filter(r => r.text.trim()).map(r => ({text: r.text.trim().toLowerCase().replace(/\.+$/, ''), class_id: r.class_id}));
    if (!prompts.length) return flash('Escreve pelo menos uma frase (ex.: «cacho de uvas»).');
    if (prompts.some(p => p.class_id == null)) return flash('A ontologia do dataset não tem classes.');
    if (S.server == null) return flash('Escolhe um servidor GPU.');
    const my = ++S.seq, img = H.img();
    if (S.busy && S.run) A.api('gd_cancel', {run_id: S.run}).catch(() => {});
    S.busy = true; S.info = 'a pedir ao servidor…'; draw();
    let r;
    try { r = await A.api('gd_detect', {version_id: img.dataset.version_id, sha256: img.image.sha256, server_id: S.server, prompts, box_threshold: S.box, text_threshold: S.txt}); }
    catch (e) { if (my === S.seq) { S.busy = false; S.info = `<span class="text-danger">${esc(e.message)}</span>`; draw(); } return; }
    S.run = r.run_id; S.last = r.run_id;
    const t0 = Date.now();
    for (let i = 0; i < 600 && my === S.seq; i++) {
      await sleep(i < 4 ? 500 : 900);
      let q;
      try { q = await A.api('gd_poll', null, {run_id: r.run_id}); } catch (e) { if (my === S.seq) { S.busy = false; S.info = `<span class="text-danger">${esc(e.message)}</span>`; draw(); } return; }
      if (my !== S.seq) return;
      if (q.status === 'queued') { S.info = `${q.cmd?.status === 'running' ? 'a detectar…' : 'na fila do agente…'} ${Math.round((Date.now() - t0) / 1000)} s (o 1.º pedido carrega o modelo)`; const st = S.panel?.querySelector('#gdStat'); if (st) st.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ' + esc(S.info); continue; }
      S.busy = false; S.run = null;
      if (q.status === 'failed') { S.info = `<span class="text-danger">${esc(q.error || 'falhou')}</span>`; return draw(); }
      if (q.status === 'cancelled') { S.info = 'cancelado'; return draw(); }
      showGhosts(q);
      const tm = q.timing || {};
      S.info = q.annotations.length ? `${q.annotations.length} caixa(s) em ${ms(tm.total_ms)}${tm.cold_start ? ' · arranque a frio' : ''}${q.dropped ? ` · ${q.dropped} descartada(s)` : ''}${q.unmatched ? ` · ${q.unmatched} sem classe` : ''}` : 'sem resultados (baixa os limiares ou reformula a frase)';
      return draw();
    }
  }
  async function cancel() {
    S.seq++;
    const id = S.run; S.busy = false; S.run = null; S.info = 'cancelado';
    if (id) A.api('gd_cancel', {run_id: id}).catch(() => {});
    draw();
  }

  // ── pré-visualização ──
  function clearGhosts() { for (const g of S.ghosts) g.node.destroy(); S.ghosts = []; layer()?.batchDraw(); }
  function showGhosts(q) {
    clearGhosts();
    const L = layer(), K = H.K();
    if (!L || !K) return;
    for (const a of q.annotations) {
      const col = H.color(a.class.id);
      const node = new Konva.Rect({x: a.bbox.x, y: a.bbox.y, width: a.bbox.w, height: a.bbox.h, stroke: col, strokeWidth: 2, dash: [8, 5], strokeScaleEnabled: false, fill: col + '1a', listening: false});
      L.add(node);
      S.ghosts.push({ann: a, node, on: true});
    }
    L.batchDraw();
  }

  // ── aceitar / usar como prompts ──
  async function accept() {
    const ids = S.ghosts.filter(g => g.on).map(g => g.ann.id);
    if (!ids.length || !S.last) return;
    S.busy = true; S.info = 'a gravar…'; draw();
    try {
      await H.flush();
      const r = await A.api('gd_commit', {run_id: S.last, ids});
      const first = r.saved?.[0]?.id;
      clearGhosts(); S.busy = false;
      await H.reload();
      S.info = `${r.saved.length} proposta(s) gravada(s) · por validar`;
      if (first) H.select(first);
      draw();
    } catch (e) { S.busy = false; S.info = `<span class="text-danger">${esc(e.message)}</span>`; draw(); }
  }
  async function toSam() {
    const ids = S.ghosts.filter(g => g.on).map(g => g.ann.id);
    if (!ids.length || !S.last) return;
    if (ids.length > 16) return flash('Escolhe no máximo 16 caixas por pedido ao SAM 3.');
    S.busy = true; S.info = 'a pedir ao SAM 3…'; draw();
    try {
      const r = await A.api('gd_to_sam', {run_id: S.last, ids, server_id: S.server});
      S.busy = false; S.info = '';
      clearGhosts();
      H.sam(r.sam_run_id);   // o Studio muda para a ferramenta SAM 3 e segue o pedido
    } catch (e) { S.busy = false; S.info = `<span class="text-danger">${esc(e.message)}</span>`; draw(); }
  }

  // ── ponteiro: esta ferramenta não desenha na imagem ──
  const down = () => {}, move = () => {}, up = () => {};
  function key(ev) {
    if (!S.open || ['INPUT', 'SELECT', 'TEXTAREA'].includes(ev.target.tagName)) return false;
    if (ev.key === 'Enter' && S.ghosts.length) { accept(); return true; }
    if (ev.key === 'Escape') { if (S.busy) cancel(); else if (S.ghosts.length) { clearGhosts(); draw(); } else H.setTool('select'); return true; }
    return false;
  }
  async function start() {
    S.open = true;
    if (!S.rows) S.rows = loadRows();
    panel(); draw();
    await ensureModels();
    if (S.open) draw();
  }
  function stop() {
    if (!S) return;
    S.open = false;
    if (S.busy) cancel();
    clearGhosts();
    S.panel?.remove(); S.panel = null;
  }
  function rebuilt() {   // outra imagem / palco novo
    if (!S) return;
    S.ghosts = []; S.run = null; S.busy = false; S.info = ''; S.last = null; S.seq++; S.rows = null;
    if (S.open) { S.rows = loadRows(); S.panel = null; panel(); draw(); }
  }
  function install(hooks) {
    H = hooks; S = fresh();
    return {start, stop, down, move, up, key, rebuilt, destroy: () => { stop(); S = null; }};
  }
  window.AIIMG_GROUND = {install};
})();
