// Annotation Studio → SAM 3: segmentação assistida (cliques, caixa, texto, exemplos). Os pedidos vão para um servidor GPU (Model Runtime) através do PK
// (sam_segment / sam_poll); o resultado é uma PRÉ-VISUALIZAÇÃO. «Aceitar» grava-o como proposta por validar (sam_commit → an_put, origin model, pending) e,
// se o dataset tiver uma política explícita de validação automática, o PK aplica-a. Corrigir = as ferramentas normais (pincel, borracha, polígono…) sobre a proposta.
// Coordenadas sempre em píxeis da imagem original. Sessão por imagem: o servidor guarda o embedding da imagem, por isso os cliques seguintes são rápidos.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let H = null, S = null;   // hooks do annotation.js e estado
  const sleep = t => new Promise(r => setTimeout(r, t));
  const rgb = hex => { const m = /^#?([0-9a-f]{6})$/i.exec(hex || ''); const n = m ? parseInt(m[1], 16) : 0x00aaff; return [n >> 16, (n >> 8) & 255, n & 255]; };
  const ms = v => v == null ? '—' : v >= 1000 ? (v / 1000).toFixed(2) + ' s' : Math.round(v) + ' ms';

  function rleCanvas(counts, Hh, W, col) {
    const s = Math.min(1, 2048 / Math.max(W, Hh)), cw = Math.max(1, Math.round(W * s)), ch = Math.max(1, Math.round(Hh * s));
    const flat = new Uint8Array(Hh * W);
    let pos = 0, v = 0;
    for (const c of counts) { if (v) flat.fill(1, pos, Math.min(flat.length, pos + c)); pos += c; v ^= 1; }
    const cv = document.createElement('canvas'); cv.width = cw; cv.height = ch;
    const cx = cv.getContext('2d'), id = cx.createImageData(cw, ch), d = id.data;
    for (let y = 0; y < ch; y++) {
      const sy = Math.min(Hh - 1, Math.floor(y / s));
      for (let x = 0; x < cw; x++) if (flat[sy * W + Math.min(W - 1, Math.floor(x / s))]) { const i = (y * cw + x) * 4; d[i] = col[0]; d[i + 1] = col[1]; d[i + 2] = col[2]; d[i + 3] = 255; }
    }
    cx.putImageData(id, 0, 0);
    return cv;
  }

  function fresh() {
    return {open: false, mode: 'obj', models: null, server: null, text: '', thr: 0.5, pts: [], box: null, boxes: [], ghosts: [], run: null, seq: 0, sess: Math.random().toString(36).slice(2, 10), busy: false, info: '', drag: null, panel: null, last: null};
  }

  function layer() {
    const K = H.K();
    if (!K) return null;
    if (!K.sam) { K.sam = new Konva.Layer({listening: false}); K.stage.add(K.sam); }
    return K.sam;
  }

  async function ensureModels() {
    if (S.models) return;
    try { S.models = await A.api('sam_models', null, {dataset_id: H.img().dataset.id}); } catch (e) { S.models = {models: [], servers: [], error: e.message}; }
    const ok = S.models.servers.find(s => Object.values(s.models).some(m => m.state === 'loaded')) || S.models.servers[0];
    S.server = S.server && S.models.servers.some(s => s.id === S.server) ? S.server : (ok ? ok.id : null);
  }

  // ── painel ──
  function panel() {
    const host = H.el()?.querySelector('#asSt');
    if (!host) return null;
    if (!S.panel || !host.contains(S.panel)) {
      S.panel = document.createElement('div');
      S.panel.className = 'ai-as-sam';
      S.panel.style.cssText = 'position:absolute;right:8px;top:8px;width:268px;z-index:4;background:var(--bs-body-bg);border:1px solid var(--bs-border-color);border-radius:6px;padding:8px;font-size:.78rem;box-shadow:0 2px 10px #0004;max-height:calc(100% - 16px);overflow:auto';
      S.panel.addEventListener('click', onPanel);
      S.panel.addEventListener('change', onPanelChange);
      S.panel.addEventListener('input', ev => { if (ev.target.id === 'samT') S.text = ev.target.value; if (ev.target.id === 'samTh') { S.thr = +ev.target.value; const o = S.panel.querySelector('#samThv'); if (o) o.textContent = S.thr.toFixed(2); } });
      S.panel.addEventListener('keydown', ev => { if (ev.target.id === 'samT' && ev.key === 'Enter') { ev.preventDefault(); ev.stopPropagation(); runText(); } ev.stopPropagation(); });
      host.appendChild(S.panel);
    }
    return S.panel;
  }
  function draw() {
    const P = panel();
    if (!P) return;
    const cls = H.classes(), mm = S.models, srv = mm?.servers || [];
    const cur = srv.find(s => s.id === S.server), st = cur ? Object.values(cur.models)[0] : null;
    const modeBtn = (m, ic, t, tt) => `<button class="btn btn-outline-secondary ${S.mode === m ? 'active' : ''}" data-mode="${m}" title="${tt}"><i class="bi ${ic}"></i> ${t}</button>`;
    P.innerHTML = `<div class="d-flex align-items-center gap-1 mb-1"><b><i class="bi bi-stars"></i> SAM 3</b><span class="ai-meta ms-auto">propostas por validar</span>
        <button class="btn btn-sm btn-link p-0" data-a="close" title="fechar (Esc)"><i class="bi bi-x-lg"></i></button></div>
      ${mm?.error ? `<div class="alert alert-warning py-1 small mb-1">${esc(mm.error)}</div>` : !mm ? '<div class="ai-meta">A carregar…</div>' : !mm.models.length ? '<div class="alert alert-warning py-1 small mb-1">Não há nenhum modelo SAM 3 aprovado (Models → SAM 3).</div>' : !srv.length ? '<div class="alert alert-warning py-1 small mb-1">Nenhum servidor GPU disponível para ti (precisas de ser gestor/investigador).</div>' : ''}
      <div class="btn-group btn-group-sm w-100 mb-1">${modeBtn('obj', 'bi-cursor', 'Objecto', 'clica o objecto (+; Shift = −) ou desenha uma caixa à volta (um objecto, estilo SAM 2)')}${modeBtn('text', 'bi-fonts', 'Texto', 'conceito em texto → todas as instâncias')}${modeBtn('ex', 'bi-bounding-box', 'Exemplo', 'caixa(s) de exemplo (Shift = negativa) → todas as instâncias parecidas')}</div>
      <select id="samSrv" class="form-select form-select-sm mb-1" title="servidor GPU">${srv.map(s => `<option value="${s.id}" ${s.id === S.server ? 'selected' : ''}>${esc(s.name)}${Object.values(s.models)[0] ? ' · ' + esc(Object.values(s.models)[0].state) : ''}</option>`).join('')}</select>
      <select id="samCls" class="form-select form-select-sm mb-1" title="classe das propostas">${cls.map(c => `<option value="${c.id}" ${c.id === H.activeClass() ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select>
      ${S.mode !== 'obj' ? `<div class="input-group input-group-sm mb-1"><input id="samT" class="form-control" maxlength="200" placeholder="${S.mode === 'text' ? 'conceito: «cacho de uvas»' : 'texto opcional'}" value="${esc(S.text)}"><button class="btn btn-primary" data-a="run">Segmentar</button></div>` : ''}
      ${S.mode !== 'obj' ? `<label class="d-flex align-items-center gap-1 mb-1">limiar <input id="samTh" type="range" min="0.05" max="0.95" step="0.05" value="${S.thr}" class="form-range"> <span id="samThv">${S.thr.toFixed(2)}</span></label>` : ''}
      <div class="ai-meta mb-1">${S.mode === 'obj' ? `Clica no objecto (Shift = fundo) ou arrasta uma caixa. ${S.pts.length ? S.pts.length + ' ponto(s)' : ''}${S.box ? ' + caixa' : ''}` : S.mode === 'ex' ? `Arrasta caixas de exemplo (${S.boxes.length}).` : 'Escreve o conceito e carrega em Segmentar.'}</div>
      <div class="small mb-1" id="samStat">${S.busy ? '<span class="spinner-border spinner-border-sm"></span> ' : ''}${S.info}</div>
      ${S.ghosts.length ? `<div class="border rounded p-1 mb-1" style="max-height:140px;overflow:auto">${S.ghosts.map((g, i) => `<label class="d-flex align-items-center gap-1"><input type="checkbox" data-g="${i}" ${g.on ? 'checked' : ''}><span style="width:10px;height:10px;background:${esc(H.color(g.ann.class.id))};display:inline-block;border-radius:2px"></span> ${esc(H.className(g.ann.class.id))} <span class="ai-meta ms-auto">${g.ann.confidence != null ? Math.round(g.ann.confidence * 100) + '%' : ''}</span></label>`).join('')}</div>
        <div class="d-grid gap-1"><button class="btn btn-sm btn-success" data-a="accept" title="Enter">Aceitar como proposta</button><button class="btn btn-sm btn-outline-success" data-a="fix" title="grava e abre o pincel para corrigir">Aceitar e corrigir</button></div>` : ''}
      <div class="d-flex gap-1 mt-1"><button class="btn btn-sm btn-outline-secondary" data-a="clear" ${S.ghosts.length || S.pts.length || S.box || S.boxes.length || S.busy ? '' : 'disabled'}>${S.busy ? 'Cancelar' : 'Limpar'}</button>
        <button class="btn btn-sm btn-outline-secondary ms-auto" data-a="policy" title="política de validação automática do dataset"><i class="bi bi-shield-check"></i></button>
        <button class="btn btn-sm btn-outline-secondary" data-a="batch" title="segmentação em lote"><i class="bi bi-collection"></i></button>
        <button class="btn btn-sm btn-outline-secondary" data-a="bench" title="medir latência nos servidores"><i class="bi bi-speedometer2"></i></button>
        <button class="btn btn-sm btn-outline-secondary" data-a="perf" title="desempenho por servidor"><i class="bi bi-graph-up"></i></button></div>
      ${mm?.policy?.auto_validate ? `<div class="ai-meta mt-1"><i class="bi bi-exclamation-triangle"></i> Política activa: confiança ≥ ${mm.policy.min_conf} valida-se automaticamente ao aceitar (definida por ${esc(mm.policy.approver || '?')}).</div>` : ''}
      ${st && st.state !== 'loaded' ? '<div class="ai-meta mt-1">O modelo não está carregado: o 1.º pedido carrega-o (pode demorar).</div>' : ''}`;
  }
  async function onPanelChange(ev) {
    const t = ev.target;
    if (t.id === 'samSrv') { S.server = +t.value; }
    else if (t.id === 'samCls') { H.setActiveClass(+t.value); }
    else if (t.dataset.g != null) { const g = S.ghosts[+t.dataset.g]; g.on = t.checked; g.node.visible(g.on); layer().batchDraw(); }
  }
  async function onPanel(ev) {
    const b = ev.target.closest('button[data-a],button[data-mode]');
    if (!b) return;
    if (b.dataset.mode) { S.mode = b.dataset.mode; clearInputs(); return draw(); }
    const a = b.dataset.a;
    if (a === 'close') return H.setTool('select');
    if (a === 'run') return runText();
    if (a === 'clear') return S.busy ? cancel() : (clearAll(), draw());
    if (a === 'accept') return accept(false);
    if (a === 'fix') return accept(true);
    try { await A.lib('models_sam3', 'models'); } catch (e) { S.info = esc(e.message); return draw(); }
    const X = window.AIIMG_SAM3, img = H.img();
    if (a === 'policy') return X.policy(img.dataset.id, () => { S.models = null; ensureModels().then(draw); });
    if (a === 'perf') return X.metrics();
    if (a === 'batch') return X.batch({version_id: img.dataset.version_id, dataset_id: img.dataset.id, classes: H.classes()});
    if (a === 'bench') { const W = img.image.width, Hh = img.image.height; return X.bench({version_id: img.dataset.version_id, sha256: img.image.sha256, class_id: H.activeClass(), text: S.text || null, box: [W * .25, Hh * .25, W * .75, Hh * .75]}); }
  }

  // ── pedidos ──
  function prompt(kind, extra) { return Object.assign({kind, class_id: H.activeClass()}, extra); }
  function runText() {
    if (S.mode === 'text') { if (!S.text.trim()) return flash('Escreve o conceito (ex.: «cacho de uvas»).'); return run(prompt('text', {text: S.text.trim()})); }
    if (S.mode === 'ex') { if (!S.boxes.some(b => b.label) && !S.text.trim()) return flash('Desenha uma caixa de exemplo ou escreve um texto.'); return run(prompt('exemplar', Object.assign({boxes: S.boxes}, S.text.trim() ? {text: S.text.trim()} : {}))); }
  }
  function flash(t) { S.info = `<span class="text-danger">${esc(t)}</span>`; draw(); }
  async function run(p) {
    if (H.activeClass() == null) return flash('A ontologia do dataset não tem classes.');
    if (S.server == null) return flash('Escolhe um servidor GPU.');
    const my = ++S.seq, img = H.img();
    if (S.busy && S.run) { A.api('sam_cancel', {run_id: S.run}).catch(() => {}); }
    S.busy = true; S.info = 'a pedir ao servidor…'; draw();
    let r;
    try {
      r = await A.api('sam_segment', {version_id: img.dataset.version_id, sha256: img.image.sha256, server_id: S.server, prompts: [p], session: S.sess, threshold: S.thr, mask_threshold: 0.5, multimask: false});
    } catch (e) { if (my === S.seq) { S.busy = false; S.info = `<span class="text-danger">${esc(e.message)}</span>`; draw(); } return; }
    return poll(my, r.run_id);
  }
  async function poll(my, rid) {
    S.run = rid; S.last = rid;
    const t0 = Date.now();
    for (let i = 0; i < 600 && my === S.seq; i++) {
      await sleep(i < 4 ? 500 : 900);
      let q;
      try { q = await A.api('sam_poll', null, {run_id: rid}); } catch (e) { if (my === S.seq) { S.busy = false; S.info = `<span class="text-danger">${esc(e.message)}</span>`; draw(); } return; }
      if (my !== S.seq) return;
      if (q.status === 'queued') { S.info = `${q.cmd?.status === 'running' ? 'a segmentar…' : 'na fila do agente…'} ${Math.round((Date.now() - t0) / 1000)} s (o 1.º pedido carrega o modelo)`; const st = S.panel?.querySelector('#samStat'); if (st) st.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ' + esc(S.info); continue; }
      S.busy = false; S.run = null;
      if (q.status === 'failed') { S.info = `<span class="text-danger">${esc(q.error || 'falhou')}</span>`; return draw(); }
      if (q.status === 'cancelled') { S.info = 'cancelado'; return draw(); }
      showGhosts(q);
      const tm = q.timing || {};
      S.info = q.annotations.length ? `${q.annotations.length} proposta(s) em ${ms(tm.total_ms)} · embedding ${tm.cache_hit ? 'em cache' : ms(tm.embed_ms)}${tm.cold_start ? ' · arranque a frio' : ''}${q.dropped ? ` · ${q.dropped} descartada(s)` : ''}` : 'sem resultados (tenta outro prompt ou baixa o limiar)';
      return draw();
    }
  }
  async function cancel() {
    S.seq++;
    const id = S.run; S.busy = false; S.run = null; S.info = 'cancelado';
    if (id) A.api('sam_cancel', {run_id: id}).catch(() => {});
    draw();
  }

  // ── pré-visualização ──
  function clearGhosts() { for (const g of S.ghosts) g.node.destroy(); S.ghosts = []; layer()?.batchDraw(); }
  function showGhosts(q) {
    clearGhosts();
    const L = layer(), K = H.K();
    if (!L || !K) return;
    const W = K.W, Hh = K.H;
    for (const a of q.annotations) {
      if (a.mask.size[0] !== Hh || a.mask.size[1] !== W) continue;
      const cv = rleCanvas(a.mask.counts, Hh, W, rgb(H.color(a.class.id)));
      const node = new Konva.Image({image: cv, x: 0, y: 0, width: W, height: Hh, opacity: 0.55, listening: false});
      L.add(node);
      S.ghosts.push({ann: a, node, on: true});
    }
    L.batchDraw();
  }
  function drawPrompts() {
    const L = layer(), K = H.K();
    if (!L || !K) return;
    L.find('.sp').forEach(n => n.destroy());
    const s = 1 / K.stage.scaleX();
    for (const p of S.pts) L.add(new Konva.Circle({name: 'sp', x: p.x, y: p.y, radius: 6 * s, fill: p.label ? '#2ecc40' : '#ff4136', stroke: '#fff', strokeWidth: 1.5 * s, listening: false}));
    const boxes = S.mode === 'ex' ? S.boxes : S.box ? [{box: S.box, label: 1}] : [];
    for (const b of boxes) L.add(new Konva.Rect({name: 'sp', x: b.box[0], y: b.box[1], width: b.box[2] - b.box[0], height: b.box[3] - b.box[1], stroke: b.label ? '#2ecc40' : '#ff4136', strokeWidth: 2 * s, dash: [6 * s, 4 * s], listening: false}));
    L.batchDraw();
  }
  function clearInputs() { S.pts = []; S.box = null; S.boxes = []; clearGhosts(); drawPrompts(); S.info = ''; }
  function clearAll() { clearInputs(); S.text = ''; }

  // ── aceitar ──
  async function accept(fix) {
    const ids = S.ghosts.filter(g => g.on).map(g => g.ann.id);
    if (!ids.length || !S.last) return;
    S.busy = true; S.info = 'a gravar…'; draw();
    try {
      await H.flush();
      const r = await A.api('sam_commit', {run_id: S.last, ids});
      const first = r.saved?.[0]?.id, auto = (r.auto_validated || []).length;
      const n = r.saved.length;
      clearAll(); S.busy = false;
      await H.reload();
      S.info = `${n} proposta(s) gravada(s)${auto ? ` · ${auto} validada(s) pela política` : ' · por validar'}`;
      if (first) H.select(first);
      if (fix && first) { H.setTarget('mask'); H.setTool('brush'); } else draw();
    } catch (e) { S.busy = false; S.info = `<span class="text-danger">${esc(e.message)}</span>`; draw(); }
  }

  // ── ponteiro (chamado pelo annotation.js com coordenadas da imagem) ──
  function down(p, ev) {
    if (!S.open) return;
    if (S.mode === 'text') return;
    S.drag = {x: p.x, y: p.y, neg: !!ev.evt?.shiftKey, moved: false};
    const L = layer(); if (!L) return;
    S.rect = new Konva.Rect({x: p.x, y: p.y, width: 0, height: 0, stroke: '#fff', dash: [4, 3], strokeWidth: 1.5 / H.K().stage.scaleX(), listening: false});
    L.add(S.rect);
  }
  function move(p) {
    if (!S.drag || !S.rect) return;
    const d = S.drag;
    if (Math.hypot(p.x - d.x, p.y - d.y) * H.K().stage.scaleX() > 4) d.moved = true;
    S.rect.setAttrs({x: Math.min(d.x, p.x), y: Math.min(d.y, p.y), width: Math.abs(p.x - d.x), height: Math.abs(p.y - d.y)});
    layer().batchDraw();
  }
  function up(p) {
    const d = S.drag; S.drag = null;
    if (S.rect) { S.rect.destroy(); S.rect = null; }
    if (!d) return;
    const K = H.K(), cx = v => Math.max(0, Math.min(K.W, v)), cy = v => Math.max(0, Math.min(K.H, v));
    if (d.moved && S.mode === 'ex') { S.boxes.push({box: [cx(Math.min(d.x, p.x)), cy(Math.min(d.y, p.y)), cx(Math.max(d.x, p.x)), cy(Math.max(d.y, p.y))].map(v => Math.round(v * 100) / 100), label: d.neg ? 0 : 1}); drawPrompts(); draw(); return; }
    if (S.mode === 'ex') return;
    if (d.moved) S.box = [cx(Math.min(d.x, p.x)), cy(Math.min(d.y, p.y)), cx(Math.max(d.x, p.x)), cy(Math.max(d.y, p.y))].map(v => Math.round(v * 100) / 100);
    else S.pts.push({x: Math.round(cx(d.x) * 100) / 100, y: Math.round(cy(d.y) * 100) / 100, label: d.neg ? 0 : 1});
    drawPrompts();
    if (!S.box && !S.pts.some(q => q.label)) { draw(); return; }
    run(S.box ? prompt('box', {boxes: [{box: S.box, label: 1}], points: S.pts}) : prompt('points', {points: S.pts}));
  }
  function key(ev) {
    if (!S.open || ev.target.tagName === 'INPUT' || ev.target.tagName === 'SELECT') return false;
    if (ev.key === 'Enter' && S.ghosts.length) { accept(false); return true; }
    if (ev.key === 'Escape') { if (S.busy) cancel(); else if (S.ghosts.length || S.pts.length || S.box || S.boxes.length) { clearAll(); draw(); } else H.setTool('select'); return true; }
    return false;
  }

  async function start() {
    S.open = true;
    panel(); draw();
    await ensureModels();
    if (S.open) draw();
  }
  function stop() {
    if (!S) return;
    S.open = false;
    if (S.busy) cancel();
    clearInputs();
    S.panel?.remove(); S.panel = null;
    if (S.last) { A.api('sam_session_close', {run_id: S.last}).catch(() => {}); S.last = null; }
  }
  async function adopt(rid) {   // pedido SAM 3 criado noutra ferramenta (Grounding DINO → caixas como prompts): segue-o aqui como pré-visualização
    S.open = true; panel();
    await ensureModels();
    const my = ++S.seq; S.busy = true; S.info = 'SAM 3 a segmentar as caixas detectadas…'; draw();
    return poll(my, rid);
  }
  function rebuilt() {   // outra imagem / palco novo: o estado das propostas e a sessão não se transportam
    if (!S) return;
    S.ghosts = []; S.pts = []; S.box = null; S.boxes = []; S.run = null; S.busy = false; S.info = ''; S.sess = Math.random().toString(36).slice(2, 10); S.last = null; S.seq++;
    if (S.open) { S.panel = null; panel(); draw(); }
  }
  function install(hooks) {
    H = hooks; S = fresh();
    return {start, stop, down, move, up, key, rebuilt, adopt, redraw: () => S.open && draw(), destroy: () => { stop(); S = null; }};
  }
  window.AIIMG_ASSIST = {install};
})();
