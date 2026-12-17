// AI Image → Annotation Studio (1.ª versão): edição gráfica com Konva.js (carregado do jsdelivr, como o Bootstrap do PK), uma imagem de cada vez.
// Fila: uma selecção enviada do Data Explorer ou uma versão de dataset (com o filtro do Explorer). Ferramentas: seleccionar/mover (V), caixa (B),
// mão (H, ou espaço/botão do meio); zoom com a roda à volta do cursor; classificação da imagem; classes e atributos da ontologia; undo/redo;
// gravação automática; cópia local (localStorage) para recuperar trabalho não guardado; histórico; aviso de quem mais está a editar.
// Coordenadas: a imagem é desenhada com as dimensões da imagem ORIGINAL (a pré-visualização é esticada), por isso as caixas ficam em píxeis originais.
// Concorrência: cada gravação leva o estado da imagem; se alguém gravou entretanto o servidor devolve o conflito (api/aiimage_studio.php).
// Imagem sem objectos: «Sem objectos» grava a cobertura «verificada sem objectos» — sem modelos de IA.
// Rotas: #/annotation · #/annotation?selection=3 · #/annotation?version=7[&f=<filtro>][&sha=<sha256>]
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  const KONVA = 'https://cdn.jsdelivr.net/npm/konva@9/konva.min.js';
  const PAL = ['#e6194b', '#3cb44b', '#4363d8', '#f58231', '#911eb4', '#42d4f4', '#f032e6', '#bfef45', '#fabed4', '#469990', '#dcbeff', '#9a6324'];
  const COV = {unlabeled: 'não anotada', partial: 'parcial', complete: 'completa', empty: 'verificada sem objectos'};
  const HIST_MAX = 200, SAVE_MS = 1500, LOCK_MS = 30000;
  let el = null, params = {}, Q = null, cur = null, K = null, timer = null, lockT = null, gen = 0;
  // estado da imagem aberta
  let img = null, server = null, doc = null, undo = [], redo = [], selId = null, tool = 'select', activeClass = null, saving = null, status = 'saved', conflict = null;

  const clone = x => JSON.parse(JSON.stringify(x));
  const classes = () => img?.dataset.classes || [];
  const clsColor = id => classes().find(c => c.id === id)?.color || PAL[((id % PAL.length) + PAL.length) % PAL.length];
  const clsName = id => classes().find(c => c.id === id)?.name ?? (id == null ? '—' : '#' + id);
  const can = c => (img?.caps || []).includes(c);
  const lsKey = () => `aiAS:${img.dataset.version_id}:${img.image.sha256}`;
  const uid8 = () => 'a' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);

  function css() {
    if (document.getElementById('aiAsCss')) return;
    const s = document.createElement('style');
    s.id = 'aiAsCss';
    s.textContent = `.ai-as{display:flex;gap:8px;height:calc(100vh - 170px);min-height:480px}
      .ai-as-q{width:210px;flex:none;overflow:auto;font-size:.78rem;border-right:1px solid var(--bs-border-color);padding-right:6px}
      .ai-as-q .it{display:flex;gap:6px;align-items:center;padding:3px 4px;border-radius:4px;cursor:pointer}.ai-as-q .it:hover{background:var(--bs-tertiary-bg)}
      .ai-as-q .it.on{background:#e7f1ff;outline:1px solid #b6d4fe}.ai-as-q .it img{width:36px;height:36px;object-fit:cover;border-radius:3px;background:#1112}
      .ai-as-q .dot{width:8px;height:8px;border-radius:50%;flex:none}
      .ai-as-c{flex:1;min-width:0;display:flex;flex-direction:column}
      .ai-as-tb{display:flex;flex-wrap:wrap;gap:4px;align-items:center;margin-bottom:4px;font-size:.82rem}
      .ai-as-tb .btn.active{background:#0d6efd;color:#fff}
      .ai-as-st{flex:1;position:relative;background:#222;border-radius:6px;overflow:hidden}
      .ai-as-st.t-box{cursor:crosshair}.ai-as-st.t-pan{cursor:grab}
      .ai-as-r{width:280px;flex:none;overflow:auto;font-size:.8rem;border-left:1px solid var(--bs-border-color);padding-left:8px}
      .ai-as-r h6{font-size:.7rem;letter-spacing:.06em;text-transform:uppercase;color:var(--bs-secondary-color);margin:.6rem 0 .25rem}
      .ai-as-cls{display:flex;align-items:center;gap:6px;padding:2px 4px;border-radius:4px;cursor:pointer}.ai-as-cls.on{background:#e7f1ff;outline:1px solid #b6d4fe}
      .ai-as-cls .sw{width:12px;height:12px;border-radius:3px;flex:none}.ai-as-cls kbd{font-size:.65rem;margin-left:auto}
      .ai-as-ann{display:flex;gap:6px;align-items:center;padding:2px 4px;border-radius:4px;cursor:pointer}.ai-as-ann.on{background:#fff3cd}
      .ai-as-save{font-size:.78rem}.ai-as-msg{position:absolute;left:8px;top:8px;right:8px;z-index:3}.ai-as-msg:empty{display:none}`;
    document.head.appendChild(s);
  }
  function loadKonva() {
    if (window.Konva) return Promise.resolve();
    if (loadKonva.p) return loadKonva.p;
    return (loadKonva.p = new Promise((res, rej) => {
      const s = document.createElement('script');
      s.src = KONVA; s.async = true;
      s.onload = () => res(); s.onerror = () => { loadKonva.p = null; rej(new Error('Não foi possível carregar o Konva.js (' + KONVA + ')')); };
      document.head.appendChild(s);
    }));
  }

  function render(container, d, p) {
    css();
    el = container.appendChild(document.createElement('div'));
    params = p || {};
    document.addEventListener('keydown', onKey);
    window.addEventListener('beforeunload', onUnload);
    route();
  }
  function destroy() {
    flush();
    release();
    document.removeEventListener('keydown', onKey);
    window.removeEventListener('beforeunload', onUnload);
    clearTimeout(timer); clearInterval(lockT);
    if (K?.stage) K.stage.destroy();
    K = null; el = null; img = null; gen++;
  }
  function onUnload(ev) { if (status === 'dirty' || status === 'saving') { ev.preventDefault(); ev.returnValue = ''; } }

  // ── fila ──
  async function route() {
    if (params.list) return landing();
    if (params.selection) {
      let r;
      try { r = await A.api('ex_selection', null, {id: params.selection}); } catch (e) { el.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
      if (r.selection.scope.kind !== 'version') { el.innerHTML = '<div class="alert alert-warning">Esta selecção é de uma colecção: as anotações pertencem a datasets. Abre-a numa versão de dataset.</div>'; return; }
      Q = {version: r.selection.scope.id, f: {selection: r.selection.id}, title: r.selection.name, note: r.selection.note, purpose: r.selection.purpose};
    } else if (params.version || A.ctx?.version_id) {
      let f = {};
      try { f = params.f ? JSON.parse(params.f) : {}; } catch (e) {}
      Q = {version: +(params.version || A.ctx.version_id), f, title: null};
    } else return landing();
    Q.items = []; Q.next = 0; Q.total = null;
    el.innerHTML = `<div class="d-flex flex-wrap align-items-center gap-2 mb-1"><a href="#/annotation?list=1" class="small"><i class="bi bi-arrow-left"></i> selecções</a>
        <h5 class="m-0"><i class="bi bi-bounding-box"></i> <span id="asTitle">Annotation Studio</span></h5><span class="ai-meta small" id="asSub"></span>
        <span class="ms-auto ai-as-save" id="asSave"></span></div>
      <div class="ai-as"><aside class="ai-as-q" id="asQ"><div class="ai-meta">A carregar…</div></aside>
        <section class="ai-as-c"><div class="ai-as-tb" id="asTb"></div><div class="ai-as-st" id="asSt"><div class="ai-as-msg" id="asMsg"></div><div id="asCv" style="position:absolute;inset:0"></div></div></section>
        <aside class="ai-as-r" id="asR"></aside></div>`;
    el.querySelector('#asQ').addEventListener('click', ev => { const x = ev.target.closest('[data-qi]'); if (x) go(+x.dataset.qi); else if (ev.target.closest('[data-more]')) more(); });
    el.querySelector('#asTb').addEventListener('click', onTb);
    el.querySelector('#asR').addEventListener('click', onRight);
    el.querySelector('#asR').addEventListener('change', onRightChange);
    try { await loadKonva(); } catch (e) { el.querySelector('#asMsg').innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    await more();
    if (!el) return;
    const start = params.sha ? Q.items.findIndex(x => x.sha256 === params.sha) : 0;
    if (Q.items.length) go(Math.max(0, start));
    else el.querySelector('#asMsg').innerHTML = '<div class="alert alert-info">Sem imagens nesta fila.</div>';
  }
  async function landing() {
    el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    const pid = A.ctxInfo?.project?.id;
    let sels = [];
    if (pid) try { sels = (await A.api('ex_selections', null, {project_id: pid})).selections.filter(s => s.purpose !== 'batch'); } catch (e) {}
    const hl = +params.hl || 0, P = {annotate: 'anotar', review: 'rever'};
    el.innerHTML = `<h4><i class="bi bi-bounding-box"></i> Annotation Studio</h4>
      <div class="ai-meta mb-3">Anota imagens de uma versão de dataset: caixas, classificação da imagem, atributos e imagens sem objectos. As coordenadas ficam em píxeis da imagem original;
        grava sozinho e guarda uma cópia local até o servidor confirmar. Escolhe uma selecção enviada do <a href="#/explorer">Data Explorer</a> ou a versão do contexto.</div>
      ${A.ctxInfo?.version ? `<a class="btn btn-primary btn-sm mb-3" href="#/annotation?version=${A.ctxInfo.version.id}"><i class="bi bi-play"></i> Anotar ${esc(A.ctxInfo.dataset.name)} ${A.ctxInfo.version.number ? 'v' + A.ctxInfo.version.number : '(em trabalho)'}</a>` : '<div class="ai-meta mb-3">Escolhe um dataset e uma versão no topo.</div>'}
      <h6>Selecções enviadas do Data Explorer</h6>
      ${sels.length ? `<div class="list-group small">${sels.map(s => `<a class="list-group-item list-group-item-action${s.id === hl ? ' active' : ''}" href="#/annotation?selection=${s.id}"><b>${esc(s.name)}</b>
        <span class="badge bg-light text-dark border">${P[s.purpose] || esc(s.purpose)}</span> <span class="ai-meta">${s.count} imagens · ${esc(s.created_by)} · ${esc(s.created_at)}</span>${s.note ? `<div>${esc(s.note)}</div>` : ''}</a>`).join('')}</div>`
        : '<div class="ai-meta">Nenhuma selecção para anotar ou rever neste projecto.</div>'}`;
  }
  async function more() {
    if (!Q || Q.next === null) return;
    try {
      const r = await A.api('ex_query', null, {version_id: Q.version, f: JSON.stringify(Q.f), after: Q.next, limit: 200});
      if (!el) return;
      if (r.scope) { Q.scope = r.scope; Q.total = r.total; if (r.scope.dataset_id) A.ctxFollow({dataset_id: r.scope.dataset_id, version_id: Q.version}); }   // o contexto acompanha
      Q.items = Q.items.concat(r.items); Q.next = r.next;
      el.querySelector('#asTitle').textContent = Q.title || `${r.scope?.name || Q.scope?.name || ''}`;
      el.querySelector('#asSub').textContent = `${Q.total} imagens${Q.note ? ' · ' + Q.note : ''}`;
      drawQueue();
    } catch (e) { el.querySelector('#asQ').innerHTML = `<div class="text-danger">${esc(e.message)}</div>`; }
  }
  const covDot = c => ({unlabeled: '#adb5bd', partial: '#fd7e14', complete: '#198754', empty: '#0dcaf0'})[c] || '#adb5bd';
  function drawQueue() {
    const box = el?.querySelector('#asQ');
    if (!box) return;
    box.innerHTML = Q.items.map((it, i) => `<div class="it${i === cur ? ' on' : ''}" data-qi="${i}" title="${esc(it.name)}">
        ${it.v.thumb?.status === 'ready' ? `<img src="${esc(it.v.thumb.url)}" loading="lazy" alt="">` : '<img alt="">'}
        <span class="text-truncate flex-grow-1">${i + 1}. ${esc((it.name || it.sha256).split('/').pop())}</span>
        <span class="dot" style="background:${covDot(it.ann?.cov)}" title="${esc(COV[it.ann?.cov] || '')}"></span></div>`).join('')
      + (Q.next !== null ? '<button class="btn btn-sm btn-link" data-more="1">mais…</button>' : '');
    box.querySelector('.on')?.scrollIntoView({block: 'nearest'});
  }

  // ── abrir uma imagem ──
  async function go(i) {
    if (!Q || i < 0) return;
    if (i >= Q.items.length) { if (Q.next !== null) { await more(); if (i >= Q.items.length) return; } else return; }
    await flush();   // grava o que está pendente antes de mudar
    if (status === 'conflict' || status === 'error') { if (!confirm('Esta imagem tem alterações por gravar (conflito ou erro). Mudar de imagem? A cópia local fica guardada.')) return; }
    release();
    cur = i; const my = ++gen;
    drawQueue();
    const it = Q.items[i];
    msg('<div class="ai-meta text-white-50 p-2">A carregar…</div>');
    let r;
    try { r = await A.api('as_image', null, {version_id: Q.version, sha256: it.sha256}); } catch (e) { msg(`<div class="alert alert-danger">${esc(e.message)}</div>`); return; }
    if (my !== gen || !el) return;
    img = r; server = {anns: clone(r.annotations), cov: r.coverage?.status || null};
    doc = {anns: clone(r.annotations), cov: server.cov};
    undo = []; redo = []; selId = null; conflict = null; status = 'saved';
    if (activeClass === null || !classes().some(c => c.id === activeClass)) activeClass = classes()[0]?.id ?? null;
    const [h0, h1] = location.hash.split('?'), hp = new URLSearchParams(h1 || '');   // link directo para esta imagem
    hp.set('sha', it.sha256);
    history.replaceState(null, '', location.pathname + location.search + h0 + '?' + hp);
    if (!(await dims(my))) return;
    if (!can('annotate')) tool = 'pan';
    drawTb(); drawRight(); buildStage(); setSave();
    recover();
    lock();
  }
  // dimensões ORIGINAIS: do PK (anotações ou metadados preparados) ou lidas do próprio original
  async function dims(my) {
    if (img.image.width && img.image.height) return true;
    if (!img.image.browser_native) { msg('<div class="alert alert-warning">Dimensões da imagem original desconhecidas e o formato não abre no browser: prepara os «metadados» no Data Explorer (Preparar imagens).</div>'); return false; }
    try {
      const o = await new Promise((res, rej) => { const x = new Image(); x.onload = () => res(x); x.onerror = () => rej(new Error('original')); x.src = img.image.original; });
      if (my !== gen) return false;
      img.image.width = o.naturalWidth; img.image.height = o.naturalHeight; img.image.dims_from = 'original';
      return true;
    } catch (e) { msg('<div class="alert alert-danger">Não foi possível ler o original para saber as dimensões.</div>'); return false; }
  }
  function msg(html) { const m = el?.querySelector('#asMsg'); if (m) m.innerHTML = html; }

  // ── Konva ──
  function buildStage() {
    const host = el.querySelector('#asSt'), cv = el.querySelector('#asCv');   // o Konva limpa o seu contentor: as mensagens ficam fora dele
    if (K?.ro) K.ro.disconnect();
    if (K?.stage) K.stage.destroy();
    msg('');
    const W = img.image.width, H = img.image.height;
    const stage = new Konva.Stage({container: cv, width: host.clientWidth, height: host.clientHeight});
    const base = new Konva.Layer({listening: false}), lay = new Konva.Layer();
    const bg = new Konva.Rect({x: 0, y: 0, width: W, height: H, fill: '#444'});
    const pic = new Konva.Image({x: 0, y: 0, width: W, height: H});
    base.add(bg, pic);
    const tr = new Konva.Transformer({rotateEnabled: false, keepRatio: false, ignoreStroke: true, flipEnabled: false, anchorSize: 9, borderStroke: '#fff',
      boundBoxFunc: (o, n) => (Math.abs(n.width) < 3 || Math.abs(n.height) < 3 ? o : n)});
    const draft = new Konva.Rect({visible: false, stroke: '#fff', dash: [6, 4], strokeWidth: 1.5, strokeScaleEnabled: false, listening: false});
    lay.add(tr, draft);
    stage.add(base, lay);
    K = {stage, base, lay, pic, tr, draft, W, H, nodes: new Map()};
    host.classList.toggle('t-box', tool === 'box'); host.classList.toggle('t-pan', tool === 'pan');
    // imagem: pré-visualização esticada às dimensões originais → resolução total quando houver
    const V = img.image.v, srcs = [V.preview?.status === 'ready' && V.preview.url, V.webp?.status === 'ready' && V.webp.url || (img.image.browser_native && img.image.size < 40e6 && img.image.original)].filter(Boolean);
    if (!srcs.length && V.thumb?.status === 'ready') srcs.push(V.thumb.url);
    if (!srcs.length) msg('<div class="alert alert-warning py-1 small">Sem pré-visualização (prepara-a no Data Explorer): podes anotar sobre o fundo, mas não vês a imagem.</div>');
    const k = K;
    srcs.forEach((u, n) => { const x = new Image(); x.decoding = 'async'; x.onload = () => { if (K === k && (n === srcs.length - 1 || !k.hiDone)) { pic.image(x); base.batchDraw(); if (n === srcs.length - 1) k.hiDone = true; } }; x.src = u; });
    fit();
    draw();
    // zoom à volta do cursor
    stage.on('wheel', e => {
      e.evt.preventDefault();
      const old = stage.scaleX(), p = stage.getPointerPosition(), f = Math.exp(-e.evt.deltaY * 0.0015);
      const ns = Math.max(0.01, Math.min(40, old * f));
      zoomAt(ns, p);
    });
    let pan = null, start = null;
    stage.on('pointerdown', e => {   // só eventos pointer (rato, toque e caneta): o browser também emite mousedown, que se ignora
      const btn = e.evt.button ?? 0;
      if (tool === 'pan' || K.space || btn === 1) { pan = {x: e.evt.clientX, y: e.evt.clientY, sx: stage.x(), sy: stage.y()}; host.style.cursor = 'grabbing'; return; }
      if (btn !== 0) return;
      if (tool === 'box' && can('annotate')) {
        const p = lay.getRelativePointerPosition();
        start = {x: clampX(p.x), y: clampY(p.y)};
        draft.setAttrs({x: start.x, y: start.y, width: 0, height: 0, visible: true});
        return;
      }
      if (e.target === stage || e.target.getLayer() === base) select(null);
    });
    stage.on('pointermove', e => {
      if (pan) { stage.position({x: pan.sx + e.evt.clientX - pan.x, y: pan.sy + e.evt.clientY - pan.y}); stage.batchDraw(); return; }
      if (start) { const p = lay.getRelativePointerPosition(), x = clampX(p.x), y = clampY(p.y); draft.setAttrs({x: Math.min(x, start.x), y: Math.min(y, start.y), width: Math.abs(x - start.x), height: Math.abs(y - start.y)}); lay.batchDraw(); }
    });
    const up = () => {
      if (pan) { pan = null; host.style.cursor = ''; return; }
      if (!start) return;
      const b = {x: draft.x(), y: draft.y(), w: draft.width(), h: draft.height()};
      start = null; draft.visible(false); lay.batchDraw();
      if (b.w < 2 || b.h < 2) return;   // clique sem arrastar
      if (activeClass === null) { msg('<div class="alert alert-warning py-1 small">A ontologia do dataset não tem classes.</div>'); return; }
      const id = uid8();
      change(d => d.anns.push({id, type: 'bbox', class: {id: activeClass}, bbox: rnd(b)}), id);
    };
    stage.on('pointerup', up);
    stage.on('pointerleave', up);
    K.ro = new ResizeObserver(() => requestAnimationFrame(() => { if (!K || K.stage !== stage) return; stage.size({width: host.clientWidth, height: host.clientHeight}); stage.batchDraw(); }));
    K.ro.observe(host);
  }
  const clampX = x => Math.max(0, Math.min(K.W, x)), clampY = y => Math.max(0, Math.min(K.H, y));
  const r2 = v => Math.round(v * 100) / 100;
  const rnd = b => ({x: r2(b.x), y: r2(b.y), w: r2(b.w), h: r2(b.h)});
  function zoomAt(ns, p) {
    const s = K.stage, old = s.scaleX(), pt = {x: (p.x - s.x()) / old, y: (p.y - s.y()) / old};
    s.scale({x: ns, y: ns}); s.position({x: p.x - pt.x * ns, y: p.y - pt.y * ns}); s.batchDraw();
    zoomLabel();
  }
  function fit() {
    const s = K.stage, sc = Math.min(s.width() / K.W, s.height() / K.H) * 0.98;
    s.scale({x: sc, y: sc}); s.position({x: (s.width() - K.W * sc) / 2, y: (s.height() - K.H * sc) / 2}); s.batchDraw();
    zoomLabel();
  }
  function zoomLabel() { const z = el?.querySelector('#asZoom'); if (z && K) z.textContent = Math.round(K.stage.scaleX() * 100) + '%'; }

  // desenha as anotações do doc actual (as de tipos que o estúdio ainda não edita ficam só visíveis)
  function draw() {
    if (!K) return;
    K.nodes.forEach(n => n.destroy()); K.nodes.clear();
    for (const a of doc.anns) {
      const col = clsColor(a.class?.id ?? -1), g = new Konva.Group({id: a.id, name: 'ann'});
      let shape = null;
      if (a.type === 'bbox' && a.bbox) {
        shape = new Konva.Rect({x: a.bbox.x, y: a.bbox.y, width: a.bbox.w, height: a.bbox.h, stroke: col, strokeWidth: 2, strokeScaleEnabled: false, fill: col + '22', name: 'box'});
        g.add(shape, new Konva.Text({x: a.bbox.x, y: a.bbox.y, text: ' ' + clsName(a.class?.id) + (a.attributes ? ' *' : '') + ' ', fill: '#fff', fontSize: 13, fontStyle: 'bold', padding: 2, listening: false, name: 'lbl'}));
      } else if (a.type === 'obbox' && a.obbox) {
        const o = a.obbox;
        g.add(new Konva.Rect({x: o.cx, y: o.cy, offsetX: o.w / 2, offsetY: o.h / 2, width: o.w, height: o.h, rotation: o.angle, stroke: col, strokeWidth: 2, strokeScaleEnabled: false, dash: [8, 4]}));
      } else if (a.type === 'polygon' && a.polygons) {
        a.polygons.forEach(p => [p.outer, ...(p.holes || [])].forEach((ring, k) => g.add(new Konva.Line({points: ring.flat(), closed: true, stroke: col, strokeWidth: k ? 1 : 2, strokeScaleEnabled: false, dash: k ? [4, 4] : [], fill: k ? null : col + '22'}))));
      } else if (a.type === 'keypoints' && a.keypoints) {
        a.keypoints.filter(p => p.v > 0 && p.x != null).forEach(p => g.add(new Konva.Circle({x: p.x, y: p.y, radius: 4, fill: col, stroke: '#fff', strokeWidth: 1, strokeScaleEnabled: false})));
      } else continue;
      if (shape && can('annotate')) {
        shape.draggable(true);
        shape.on('pointerdown', ev => { if (tool === 'select') { ev.cancelBubble = true; select(a.id); } });
        shape.on('dragmove', () => { const t = g.findOne('.lbl'); t.position({x: shape.x(), y: shape.y()}); });
        shape.on('dragend transformend', () => {
          const b = {x: shape.x(), y: shape.y(), w: shape.width() * shape.scaleX(), h: shape.height() * shape.scaleY()};
          shape.scale({x: 1, y: 1});
          const x0 = clampX(Math.min(b.x, b.x + b.w)), y0 = clampY(Math.min(b.y, b.y + b.h)), x1 = clampX(Math.max(b.x, b.x + b.w)), y1 = clampY(Math.max(b.y, b.y + b.h));
          change(d => { const t = d.anns.find(x => x.id === a.id); if (t) t.bbox = rnd({x: x0, y: y0, w: Math.max(1, x1 - x0), h: Math.max(1, y1 - y0)}); }, a.id);
        });
        shape.listening(tool === 'select');
      } else g.listening(false);
      K.lay.add(g);
      K.nodes.set(a.id, g);
    }
    K.tr.moveToTop();
    attachTr();
    K.lay.draw();   // já (não no frame seguinte): os nós foram recriados e o próximo clique tem de os encontrar
  }
  function attachTr() {
    const g = selId && K?.nodes.get(selId), box = g?.findOne('.box');
    K.tr.nodes(box && can('annotate') && tool === 'select' ? [box] : []);
    K.lay.batchDraw();
  }
  function select(id) {
    selId = id;
    if (K) attachTr();
    drawRight();
  }
  function setTool(t) {
    if (t !== 'pan' && !can('annotate')) return;
    tool = t;
    const host = el.querySelector('#asSt');
    host.classList.toggle('t-box', t === 'box'); host.classList.toggle('t-pan', t === 'pan');
    K?.nodes.forEach(g => g.findOne('.box')?.listening(t === 'select'));
    if (K) { attachTr(); K.lay.draw(); }   // já, não no frame seguinte: o canvas de detecção tem de reflectir a ferramenta antes do próximo clique
    drawTb();
  }

  // ── alterações, undo/redo, gravação ──
  function change(fn, sel) {
    if (!can('annotate')) return;
    undo.push(clone(doc)); if (undo.length > HIST_MAX) undo.shift();
    redo = [];
    fn(doc);
    if (sel !== undefined) selId = sel;
    afterChange();
  }
  function afterChange() {
    if (selId && !doc.anns.some(a => a.id === selId)) selId = null;
    draw(); drawRight(); drawTb();
    const d = diff();
    status = d.n ? 'dirty' : 'saved';
    try { if (d.n) localStorage.setItem(lsKey(), JSON.stringify({base: img.state, doc, at: new Date().toISOString()})); else localStorage.removeItem(lsKey()); } catch (e) {}
    setSave();
    clearTimeout(timer);
    if (d.n && !conflict) timer = setTimeout(save, SAVE_MS);
  }
  function doUndo() { if (!undo.length) return; redo.push(clone(doc)); doc = undo.pop(); afterChange(); }
  function doRedo() { if (!redo.length) return; undo.push(clone(doc)); doc = redo.pop(); afterChange(); }
  const strip = a => { const x = clone(a); ['revision', 'author', 'created_at', 'review', 'status', 'origin', 'model', 'confidence', 'derived_from', 'image'].forEach(k => delete x[k]); return x; };
  function diff() {   // o que mudou em relação ao último estado do servidor
    const S = new Map(server.anns.map(a => [a.id, a])), up = [], rm = [];
    for (const a of doc.anns) {
      const o = S.get(a.id);
      if (!o) up.push(strip(a));
      else if (JSON.stringify(strip(o)) !== JSON.stringify(strip(a))) up.push(Object.assign(strip(a), {revision: o.revision + 1}));
    }
    for (const o of server.anns) if (!doc.anns.some(a => a.id === o.id)) rm.push({id: o.id, revision: o.revision});
    const cov = doc.cov !== server.cov && doc.cov ? {status: doc.cov} : null;
    return {up, rm, cov, n: up.length + rm.length + (cov ? 1 : 0)};
  }
  async function save(force) {
    clearTimeout(timer);
    if (!img || saving) return saving;
    const d = diff();
    if (!d.n) { status = 'saved'; setSave(); return; }
    const my = img, snap = clone(doc);
    status = 'saving'; setSave();
    saving = (async () => {
      let r;
      try {
        r = await A.api('as_save', {version_id: my.dataset.version_id, sha256: my.image.sha256, base: my.state, width: my.image.width, height: my.image.height,
                                    upsert: d.up, remove: d.rm, coverage: d.cov, force: !!force});
      } catch (e) { if (img === my) { status = 'error'; setSave(e.message); } return; }
      if (img !== my) return;
      if (r.ok === false && r.conflict) { conflict = r; status = 'conflict'; setSave(r.message); drawRight(); return; }
      // o servidor é a verdade; o que se alterou durante a gravação volta a ser aplicado por cima
      const during = JSON.stringify(doc) !== JSON.stringify(snap);
      img = Object.assign(img, {state: r.state, coverage: r.coverage, editors: r.editors, annotations: r.annotations});
      server = {anns: clone(r.annotations), cov: r.coverage?.status || null};
      const byId = new Map(r.annotations.map(a => [a.id, a]));
      doc.anns = doc.anns.map(a => { const s = byId.get(a.id); return s && JSON.stringify(strip(s)) === JSON.stringify(strip(a)) ? clone(s) : Object.assign(clone(a), s ? {revision: s.revision} : {}); });
      if (!during) doc = {anns: clone(r.annotations), cov: server.cov};
      conflict = null;
      const it = Q?.items[cur];
      if (it?.sha256 === my.image.sha256 && it.ann) { it.ann.cov = server.cov || (server.anns.length ? 'partial' : 'unlabeled'); it.ann.n = server.anns.length; drawQueue(); }
      afterChange();
    })();
    try { await saving; } finally { saving = null; }
  }
  async function flush() { clearTimeout(timer); if (saving) await saving; if (img && status === 'dirty') await save(); }
  function setSave(detail) {
    const b = el?.querySelector('#asSave');
    if (!b) return;
    const S = {saved: ['text-success', 'bi-cloud-check', 'Guardado'], dirty: ['text-warning', 'bi-cloud-arrow-up', 'Por guardar…'], saving: ['text-info', 'bi-arrow-repeat', 'A guardar…'],
               conflict: ['text-danger', 'bi-exclamation-triangle', 'Conflito'], error: ['text-danger', 'bi-wifi-off', 'Erro ao gravar (cópia local guardada)']}[status];
    b.className = 'ms-auto ai-as-save ' + S[0];
    b.innerHTML = `<i class="bi ${S[1]}"></i> ${S[2]}${detail && status !== 'conflict' ? ` <span class="ai-meta">${esc(detail)}</span>` : ''}${status === 'error' ? ' <button class="btn btn-sm btn-link p-0" data-retry="1">tentar de novo</button>' : ''}`;
    b.dataset.status = status;
    const rt = b.querySelector('[data-retry]');
    if (rt) rt.onclick = () => save();
  }
  // trabalho não guardado (cópia local) de uma sessão anterior
  function recover() {
    let L = null;
    try { L = JSON.parse(localStorage.getItem(lsKey()) || 'null'); } catch (e) {}
    if (!L || !L.doc) return;
    if (JSON.stringify(L.doc) === JSON.stringify(doc)) { localStorage.removeItem(lsKey()); return; }
    const when = new Date(L.at).toLocaleString();
    msg(`<div class="alert alert-warning py-2 small d-flex flex-wrap gap-2 align-items-center" id="asRec"><i class="bi bi-life-preserver"></i> Há alterações desta imagem não guardadas (${esc(when)})${L.base !== img.state ? ' — <b>a imagem mudou no servidor entretanto</b>: ao gravar verás o conflito' : ''}.
      <button class="btn btn-sm btn-warning" data-rec="1">Recuperar</button><button class="btn btn-sm btn-outline-secondary" data-rec="0">Descartar</button></div>`);
    el.querySelector('#asRec').onclick = ev => {
      const b = ev.target.closest('[data-rec]');
      if (!b) return;
      msg('');
      if (b.dataset.rec === '1') { undo.push(clone(doc)); doc = L.doc; if (L.base !== img.state) img.state = L.base; afterChange(); }
      else { try { localStorage.removeItem(lsKey()); } catch (e) {} }
    };
  }
  // "estou a editar": informativo; renova enquanto a imagem está aberta
  function lock() {
    clearInterval(lockT);
    if (!can('annotate')) return;
    const my = img, beat = async () => {
      try { const r = await A.api('as_lock', {version_id: my.dataset.version_id, sha256: my.image.sha256}); if (img === my) { img.editors = r.editors; drawEditors(); } } catch (e) {}
    };
    beat(); lockT = setInterval(beat, LOCK_MS);
  }
  function release() {
    clearInterval(lockT);
    if (img && can('annotate')) A.api('as_lock', {version_id: img.dataset.version_id, sha256: img.image.sha256, release: true}).catch(() => {});
  }

  // ── barra de ferramentas e painel ──
  function drawTb() {
    const tb = el?.querySelector('#asTb');
    if (!tb || !img) return;
    const ed = can('annotate'), n = Q.items.length;
    tb.innerHTML = `<div class="btn-group btn-group-sm">
        <button class="btn btn-outline-secondary" data-nav="-1" ${cur ? '' : 'disabled'} title="anterior (A / PageUp)"><i class="bi bi-chevron-left"></i></button>
        <span class="btn btn-outline-secondary disabled">${cur + 1} / ${Q.total ?? n}</span>
        <button class="btn btn-outline-secondary" data-nav="1" ${cur < (Q.total ?? n) - 1 ? '' : 'disabled'} title="seguinte (D / PageDown)"><i class="bi bi-chevron-right"></i></button></div>
      <div class="btn-group btn-group-sm ms-2">
        <button class="btn btn-outline-secondary ${tool === 'select' ? 'active' : ''}" data-tool="select" ${ed ? '' : 'disabled'} title="seleccionar e editar (V)"><i class="bi bi-cursor"></i></button>
        <button class="btn btn-outline-secondary ${tool === 'box' ? 'active' : ''}" data-tool="box" ${ed ? '' : 'disabled'} title="caixa (B)"><i class="bi bi-bounding-box-circles"></i></button>
        <button class="btn btn-outline-secondary ${tool === 'pan' ? 'active' : ''}" data-tool="pan" title="mão (H; ou espaço + arrastar)"><i class="bi bi-hand-index"></i></button></div>
      <div class="btn-group btn-group-sm ms-2">
        <button class="btn btn-outline-secondary" data-z="out" title="afastar (-)"><i class="bi bi-zoom-out"></i></button>
        <button class="btn btn-outline-secondary" data-z="fit" title="ajustar (F)" id="asZoom">${K ? Math.round(K.stage.scaleX() * 100) : 100}%</button>
        <button class="btn btn-outline-secondary" data-z="in" title="aproximar (+)"><i class="bi bi-zoom-in"></i></button>
        <button class="btn btn-outline-secondary" data-z="1" title="100% (0)">1:1</button></div>
      <div class="btn-group btn-group-sm ms-2">
        <button class="btn btn-outline-secondary" data-act="undo" ${undo.length ? '' : 'disabled'} title="desfazer (Ctrl+Z)"><i class="bi bi-arrow-counterclockwise"></i></button>
        <button class="btn btn-outline-secondary" data-act="redo" ${redo.length ? '' : 'disabled'} title="refazer (Ctrl+Y / Ctrl+Shift+Z)"><i class="bi bi-arrow-clockwise"></i></button></div>
      <button class="btn btn-sm btn-outline-secondary ms-2" data-act="save" title="gravar já (Ctrl+S)"><i class="bi bi-save"></i></button>
      <button class="btn btn-sm btn-outline-secondary" data-act="hist" title="histórico"><i class="bi bi-clock-history"></i></button>
      <button class="btn btn-sm btn-outline-secondary" data-act="help" title="atalhos (?)"><i class="bi bi-keyboard"></i></button>
      <span class="ai-meta ms-2 text-truncate" style="max-width:320px" title="${esc(img.image.name)}">${esc(img.image.name)} · ${img.image.width}×${img.image.height}${img.image.dims_from === 'original' ? ' (lidas do original)' : ''}</span>`;
  }
  function drawEditors() {
    const b = el?.querySelector('#asEd');
    if (!b || !img) return;
    b.innerHTML = img.editors?.length ? `<div class="alert alert-info py-1 px-2 small mb-1"><i class="bi bi-people"></i> Também a editar: ${img.editors.map(x => esc(x.name)).join(', ')} — as gravações não se sobrescrevem (avisamos se houver conflito).</div>` : '';
  }
  function drawRight() {
    const R = el?.querySelector('#asR');
    if (!R || !img) return;
    const ed = can('annotate'), sel = doc.anns.find(a => a.id === selId), cls = classes();
    const imgCls = new Set(doc.anns.filter(a => a.type === 'classification').map(a => a.class?.id));
    const objs = doc.anns.filter(a => !['classification', 'attributes'].includes(a.type));
    const selCls = sel && cls.find(c => c.id === sel.class?.id);
    R.innerHTML = `<div id="asEd"></div>
      ${conflict ? `<div class="alert alert-danger py-2 small"><b>Conflito:</b> ${esc(conflict.message)}.<div class="d-flex flex-wrap gap-1 mt-1">
          <button class="btn btn-sm btn-outline-danger" data-cf="reload">Recarregar (descarta as minhas)</button>
          <button class="btn btn-sm btn-danger" data-cf="force">Gravar as minhas por cima</button></div>
          <div class="ai-meta mt-1">«Por cima» mantém o que a outra pessoa acrescentou; só as anotações que tu mudaste ficam com a tua versão.</div></div>` : ''}
      ${ed ? '' : '<div class="alert alert-secondary py-1 small">Só consulta: o teu papel não permite anotar neste projecto.</div>'}
      <h6>Estado da imagem</h6>
      <div class="btn-group btn-group-sm w-100" role="group">
        ${['partial', 'complete', 'empty'].map(s => `<button class="btn btn-outline-${s === 'empty' ? 'info' : s === 'complete' ? 'success' : 'warning'} ${doc.cov === s ? 'active' : ''}" data-cov="${s}" ${ed ? '' : 'disabled'}
          title="${s === 'empty' ? 'sem objectos de nenhuma classe (E)' : s === 'complete' ? 'todos os objectos anotados (C)' : 'faltam objectos'}">${s === 'empty' ? 'Sem objectos' : s === 'complete' ? 'Completa' : 'Parcial'}</button>`).join('')}</div>
      <div class="ai-meta mt-1">${doc.cov ? esc(COV[doc.cov]) : 'Sem estado: conta como «não anotada» (nunca como «sem objectos»).'}</div>
      <h6>Classes <span class="ai-meta">(a activa desenha)</span></h6>
      ${cls.length ? cls.map((c, i) => `<div class="ai-as-cls${c.id === activeClass ? ' on' : ''}" data-cls="${c.id}"><span class="sw" style="background:${esc(clsColor(c.id))}"></span>${esc(c.name)}${i < 9 ? `<kbd>${i + 1}</kbd>` : ''}</div>`).join('') : '<div class="ai-meta">A ontologia não tem classes.</div>'}
      <h6>Classificação da imagem</h6>
      <div>${cls.map(c => `<label class="form-check form-check-inline small me-2"><input class="form-check-input" type="checkbox" data-icls="${c.id}" ${imgCls.has(c.id) ? 'checked' : ''} ${ed ? '' : 'disabled'}><span class="form-check-label">${esc(c.name)}</span></label>`).join('')}</div>
      ${sel ? `<h6>Anotação seleccionada</h6>
        <div class="border rounded p-2"><div class="mb-1"><b>${esc(sel.type)}</b> ${sel.bbox ? `<span class="ai-meta">${Math.round(sel.bbox.x)}, ${Math.round(sel.bbox.y)} · ${Math.round(sel.bbox.w)}×${Math.round(sel.bbox.h)} px</span>` : ''}</div>
          <select class="form-select form-select-sm" data-sel="class" ${ed ? '' : 'disabled'}>${cls.map(c => `<option value="${c.id}" ${c.id === sel.class?.id ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select>
          ${(selCls?.attributes || []).map(at => attrInput(at, sel.attributes?.[at.name], ed)).join('')}
          ${sel.origin === 'model' ? `<div class="ai-meta mt-1">Proposta de ${esc(sel.model?.name || 'modelo')}${sel.confidence != null ? ' (' + Math.round(sel.confidence * 100) + '%)' : ''}: ao alterar passa a humana (corrigida).</div>` : ''}
          ${ed ? '<button class="btn btn-sm btn-outline-danger mt-2" data-act="del"><i class="bi bi-trash"></i> Retirar (Del)</button>' : ''}</div>` : ''}
      <h6>Anotações (${objs.length})</h6>
      ${objs.map(a => `<div class="ai-as-ann${a.id === selId ? ' on' : ''}" data-ann="${esc(a.id)}"><span class="ai-as-cls p-0"><span class="sw" style="background:${esc(clsColor(a.class?.id ?? -1))}"></span></span>
        <span class="text-truncate">${esc(clsName(a.class?.id))} <span class="ai-meta">${esc(a.type)}${a.origin === 'model' ? ' · modelo' : ''}${a.status && a.status !== 'pending' ? ' · ' + esc(a.status) : ''}${a.revision ? '' : ' · nova'}</span></span></div>`).join('') || '<div class="ai-meta">Nenhuma. Ferramenta caixa (B) e arrasta sobre a imagem.</div>'}`;
    drawEditors();
  }
  function attrInput(at, v, ed) {
    const dis = ed ? '' : 'disabled', id = `data-attr="${esc(at.name)}" data-atype="${esc(at.type)}"`;
    const lab = `<label class="form-label small mb-0 mt-1">${esc(at.name)}${at.required ? ' *' : ''}</label>`;
    if (at.type === 'bool') return `<label class="form-check mt-1"><input class="form-check-input" type="checkbox" ${id} ${v ? 'checked' : ''} ${dis}><span class="form-check-label small">${esc(at.name)}</span></label>`;
    if (at.type === 'enum') return lab + `<select class="form-select form-select-sm" ${id} ${dis}><option value="">—</option>${(at.values || []).map(x => `<option ${x === v ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select>`;
    return lab + `<input class="form-control form-control-sm" ${id} ${at.type === 'int' || at.type === 'float' ? `type="number" step="${at.type === 'int' ? 1 : 'any'}"` : ''} value="${esc(v ?? '')}" ${dis}>`;
  }
  function setCov(s, toggle) { if (doc.cov === s && !toggle) return; change(d => { d.cov = d.cov === s && toggle ? null : s; }); }   // os botões alternam; os atalhos fixam
  function setClassOfSel(cid) { if (selId) change(d => { const a = d.anns.find(x => x.id === selId); if (a) { a.class = {id: cid}; delete a.attributes; } }); }
  function del() { if (selId && can('annotate')) change(d => { d.anns = d.anns.filter(a => a.id !== selId); }, null); }
  function onTb(ev) {
    const b = ev.target.closest('button');
    if (!b || b.disabled) return;
    if (b.dataset.nav) return go(cur + +b.dataset.nav);
    if (b.dataset.tool) return setTool(b.dataset.tool);
    if (b.dataset.z) return zoomCmd(b.dataset.z);
    const a = b.dataset.act;
    if (a === 'undo') doUndo(); else if (a === 'redo') doRedo(); else if (a === 'save') save(); else if (a === 'hist') hist(); else if (a === 'help') help();
  }
  function zoomCmd(z) {
    if (!K) return;
    const c = {x: K.stage.width() / 2, y: K.stage.height() / 2};
    if (z === 'fit') fit(); else if (z === '1') zoomAt(1, c); else zoomAt(K.stage.scaleX() * (z === 'in' ? 1.25 : 0.8), c);
  }
  function onRight(ev) {
    const t = ev.target;
    const cf = t.closest('[data-cf]');
    if (cf) { if (cf.dataset.cf === 'force') { conflict = null; save(true); } else { conflict = null; try { localStorage.removeItem(lsKey()); } catch (e) {} status = 'saved'; const i = cur; cur = null; img = null; go(i); } return; }
    const cv = t.closest('[data-cov]');
    if (cv && !cv.disabled) {
      if (cv.dataset.cov === 'empty' && doc.cov !== 'empty' && doc.anns.some(a => !['classification', 'attributes'].includes(a.type))) {
        if (!confirm('A imagem tem anotações de objectos. Retirá-las e marcar «sem objectos»?')) return;
        return change(d => { d.anns = d.anns.filter(a => ['classification', 'attributes'].includes(a.type)); d.cov = 'empty'; }, null);
      }
      return setCov(cv.dataset.cov, true);
    }
    const c = t.closest('[data-cls]');
    if (c) { activeClass = +c.dataset.cls; if (selId) setClassOfSel(activeClass); else drawRight(); return; }
    const a = t.closest('[data-ann]');
    if (a) { select(a.dataset.ann); return; }
    if (t.closest('[data-act="del"]')) del();
  }
  function onRightChange(ev) {
    const t = ev.target;
    if (t.dataset.icls !== undefined) {
      const cid = +t.dataset.icls;
      return change(d => {
        if (t.checked) { if (!d.anns.some(a => a.type === 'classification' && a.class?.id === cid)) d.anns.push({id: uid8(), type: 'classification', class: {id: cid}}); }
        else d.anns = d.anns.filter(a => !(a.type === 'classification' && a.class?.id === cid));
        if (d.cov === 'empty' && t.checked) {}   // a classificação da imagem não contradiz «sem objectos»
      });
    }
    if (t.dataset.sel === 'class') return setClassOfSel(+t.value);
    if (t.dataset.attr) {
      const n = t.dataset.attr, ty = t.dataset.atype;
      let v = ty === 'bool' ? t.checked : t.value;
      if ((ty === 'int' || ty === 'float') && v !== '') v = ty === 'int' ? parseInt(v, 10) : parseFloat(v);
      return change(d => {
        const a = d.anns.find(x => x.id === selId);
        if (!a) return;
        const at = Object.assign({}, a.attributes || {});
        if (v === '' || v === false || (typeof v === 'number' && isNaN(v))) delete at[n]; else at[n] = v;
        if (Object.keys(at).length) a.attributes = at; else delete a.attributes;
      });
    }
  }

  // ── atalhos ──
  function onKey(ev) {
    if (!el || !img || A.modalOpen()) return;
    const tag = ev.target.tagName;
    if (['INPUT', 'TEXTAREA', 'SELECT'].includes(tag) && ev.key !== 'Escape') return;
    const k = ev.key, ctrl = ev.ctrlKey || ev.metaKey;
    const stop = () => { ev.preventDefault(); ev.stopPropagation(); };
    if (ctrl && (k === 'z' || k === 'Z')) { stop(); return ev.shiftKey ? doRedo() : doUndo(); }
    if (ctrl && (k === 'y' || k === 'Y')) { stop(); return doRedo(); }
    if (ctrl && (k === 's' || k === 'S')) { stop(); return save(); }
    if (ctrl || ev.altKey) return;
    if (k === ' ') { stop(); if (K && !K.space) { K.space = true; el.querySelector('#asSt').classList.add('t-pan'); } return; }
    if (k === 'v' || k === 'V') return setTool('select');
    if (k === 'b' || k === 'B') return setTool('box');
    if (k === 'h' || k === 'H') return setTool('pan');
    if (k === 'f' || k === 'F') return zoomCmd('fit');
    if (k === '0') return zoomCmd('1');
    if (k === '+' || k === '=') return zoomCmd('in');
    if (k === '-') return zoomCmd('out');
    if (k === 'a' || k === 'A' || k === 'PageUp') { stop(); return go(cur - 1); }
    if (k === 'd' || k === 'D' || k === 'PageDown') { stop(); return go(cur + 1); }
    if (k === 'e' || k === 'E') {
      if (!can('annotate') || doc.cov === 'empty') return;
      if (doc.anns.some(a => !['classification', 'attributes'].includes(a.type))) return el.querySelector('[data-cov="empty"]')?.click();   // pergunta antes de retirar objectos
      return setCov('empty');
    }
    if (k === 'c' || k === 'C') return setCov('complete');
    if (k === 'Delete' || k === 'Backspace') { stop(); return del(); }
    if (k === 'Escape') { if (K?.draft.visible()) { K.draft.visible(false); K.lay.batchDraw(); } return select(null); }
    if (k === '?') return help();
    if (/^[1-9]$/.test(k)) { const c = classes()[+k - 1]; if (c) { activeClass = c.id; if (selId) setClassOfSel(c.id); else drawRight(); } return; }
    if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(k)) {
      stop();
      const s = doc.anns.find(a => a.id === selId);
      if (!s?.bbox || !can('annotate')) { if (k === 'ArrowLeft') go(cur - 1); else if (k === 'ArrowRight') go(cur + 1); return; }
      const st = (ev.shiftKey ? 10 : 1);
      const dx = k === 'ArrowLeft' ? -st : k === 'ArrowRight' ? st : 0, dy = k === 'ArrowUp' ? -st : k === 'ArrowDown' ? st : 0;
      return change(d => { const a = d.anns.find(x => x.id === selId); a.bbox = rnd({x: Math.max(0, Math.min(K.W - a.bbox.w, a.bbox.x + dx)), y: Math.max(0, Math.min(K.H - a.bbox.h, a.bbox.y + dy)), w: a.bbox.w, h: a.bbox.h}); });
    }
  }
  document.addEventListener('keyup', ev => { if (ev.key === ' ' && K?.space) { K.space = false; el?.querySelector('#asSt')?.classList.toggle('t-pan', tool === 'pan'); } });
  function help() {
    A.modal('Atalhos do Annotation Studio', `<table class="table table-sm small mb-0"><tbody>
      ${[['V / B / H', 'seleccionar · caixa · mão'], ['espaço + arrastar, botão do meio', 'mover a imagem'], ['roda', 'zoom à volta do cursor'], ['F · 0 · + · −', 'ajustar · 100% · aproximar · afastar'],
         ['1 … 9', 'classe activa (e da anotação seleccionada)'], ['Del / Backspace', 'retirar a anotação seleccionada'], ['setas (Shift = 10 px)', 'mover a caixa seleccionada; sem selecção: imagem anterior/seguinte'],
         ['A / D · PageUp / PageDown', 'imagem anterior / seguinte (grava antes)'], ['Ctrl+Z · Ctrl+Y / Ctrl+Shift+Z', 'desfazer · refazer'], ['Ctrl+S', 'gravar já'],
         ['E · C', 'sem objectos · completa'], ['Esc', 'cancelar / tirar a selecção']].map(([a, b]) => `<tr><td><kbd>${esc(a)}</kbd></td><td>${esc(b)}</td></tr>`).join('')}</tbody></table>`, 'sm');
  }
  async function hist() {
    const mb = A.modal('Histórico — ' + (img.image.name || img.image.sha256.slice(0, 12)), '<div class="ai-meta">A carregar…</div>');
    let r;
    try { r = await A.api('as_history', null, {version_id: img.dataset.version_id, sha256: img.image.sha256}); } catch (e) { mb.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    const sm = s => [s.created && `${s.created} nova(s)`, s.revised && `${s.revised} alterada(s)`, s.removed && `${s.removed} retirada(s)`, s.coverage && `estado: ${COV[s.coverage] || s.coverage}`].filter(Boolean).join(' · ');
    mb.innerHTML = `<h6 class="small">Gravações</h6>${r.saves.length ? `<table class="table table-sm small"><tbody>${r.saves.map(s => `<tr><td>${esc(s.at)}</td><td>${esc(s.by)}</td><td>${esc(sm(s))}${s.forced ? ' <span class="badge bg-danger">por cima</span>' : ''}</td></tr>`).join('')}</tbody></table>` : '<div class="ai-meta">Ainda não há gravações do estúdio.</div>'}
      <h6 class="small">Revisões das anotações</h6><table class="table table-sm small"><tbody>${r.revisions.map(x => `<tr class="${x.current ? '' : 'text-secondary'}"><td><code>${esc(x.id)}</code> r${x.revision}${x.current ? '' : ' (antiga)'}</td>
        <td>${esc(x.type)} ${esc(clsName(x.class_id))}</td><td>${esc(x.origin)} · ${esc(x.status)}</td><td>${esc(x.by || '')}</td><td>${esc(x.at)}</td></tr>`).join('') || '<tr><td class="ai-meta">—</td></tr>'}</tbody></table>
      ${r.coverage.length ? `<h6 class="small">Estado da imagem</h6><table class="table table-sm small"><tbody>${r.coverage.map(c => `<tr><td>r${c.revision}</td><td>${esc(COV[c.status] || c.status)}</td><td>${esc(c.by || '')}</td><td>${esc(c.at)}</td></tr>`).join('')}</tbody></table>` : ''}`;
  }

  // interface para os testes automáticos (tests/aiimage/ui/annotation.test.js); não altera nada sozinha
  const T = {state: () => ({cur, status, tool, selId, activeClass, undo: undo.length, redo: redo.length, doc: doc && clone(doc), server: server && clone(server), conflict: !!conflict,
                            W: K?.W, H: K?.H, scale: K?.stage.scaleX(), pos: K && K.stage.position(), sha: img?.image.sha256, editors: img?.editors}),
             stage: () => K?.stage, toScreen: (x, y) => { const s = K.stage, r = s.container().getBoundingClientRect(); return {x: r.left + s.x() + x * s.scaleX(), y: r.top + s.y() + y * s.scaleY()}; },
             flush, idle: () => saving || Promise.resolve()};
  A.register('annotation', {render, destroy, __test: T});
})();
