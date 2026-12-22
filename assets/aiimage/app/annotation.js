// AI Image → Annotation Studio: edição gráfica com Konva.js (carregado do jsdelivr, como o Bootstrap do PK), uma imagem de cada vez.
// Fila: uma selecção enviada do Data Explorer ou uma versão de dataset (com o filtro do Explorer).
// Ferramentas: seleccionar/editar (V), caixa (B), caixa orientada (O), polígono (P) e buraco (Shift+P), pontos-chave (K), pincel (R),
// borracha (X), mão (H, espaço ou botão do meio); edição de vértices; unir (U) e separar (Shift+U) máscaras e polígonos; classes e atributos
// da ontologia; classificação da imagem; undo/redo; gravação automática; cópia local para recuperar; histórico; quem mais está a editar.
// Camadas: caixas, polígonos, máscaras de instância, segmentação semântica e pontos-chave — cada uma num Konva.Layer (mostrar/esconder
// sem redesenhar o resto; a detecção de cliques só existe na ferramenta de selecção).
// Coordenadas: a imagem é desenhada com as dimensões da imagem ORIGINAL; tudo fica em píxeis originais. Máscaras em tiles esparsos
// (annotation_raster.js); imagens grandes por tiles da pirâmide do pkmedia (só os visíveis, no nível do zoom) por cima da pré-visualização.
// Desempenho: anotações imutáveis (copy-on-write) → undo/redo e comparação com o servidor por referência; só se recriam os nós que mudaram.
// Concorrência: cada gravação leva o estado da imagem; se alguém gravou entretanto o servidor devolve o conflito (api/aiimage_studio.php).
// Rotas: #/annotation · #/annotation?selection=3 · #/annotation?version=7[&f=<filtro>][&sha=<sha256>]
// Fluxo colaborativo (Tasks & Review): o filtro {wf_task, wf_state[], wf_assignee} abre a fila de uma tarefa; a barra #asWf (tasks_lib.js) mostra o estado
// da imagem na tarefa e permite submeter, aprovar/devolver, decidir propostas automáticas, comentar e ver quem criou/corrigiu/validou.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  const KONVA = 'https://cdn.jsdelivr.net/npm/konva@9/konva.min.js';
  const PAL = ['#e6194b', '#3cb44b', '#4363d8', '#f58231', '#911eb4', '#42d4f4', '#f032e6', '#bfef45', '#fabed4', '#469990', '#dcbeff', '#9a6324'];
  const COV = {unlabeled: 'não anotada', partial: 'parcial', complete: 'completa', empty: 'verificada sem objectos'};
  const HIST_MAX = 200, SAVE_MS = 1500, LOCK_MS = 30000, LABELS_AUTO = 150, TILE_CACHE = 600, TILE_PAR = 6;
  const LAYERS = [['box', 'Caixas', 'bi-bounding-box'], ['poly', 'Polígonos', 'bi-pentagon'], ['mask', 'Máscaras de instância', 'bi-brush'],
                  ['sem', 'Segmentação semântica', 'bi-grid-3x3-gap'], ['kp', 'Pontos-chave', 'bi-record-circle']];
  const LAYER_OF = {bbox: 'box', obbox: 'box', polygon: 'poly', mask: 'mask', semantic: 'sem', keypoints: 'kp'};
  const TOOL_LAYER = {box: 'box', obox: 'box', poly: 'poly', hole: 'poly', kp: 'kp'};
  const META = ['revision', 'author', 'created_at', 'review', 'status', 'origin', 'model', 'confidence', 'derived_from', 'image', 'category', '_r', '_err'];
  let el = null, params = {}, Q = null, cur = null, K = null, timer = null, lockT = null, gen = 0, lsT = null, RA = null;
  // estado da imagem aberta
  let img = null, server = null, doc = null, undo = [], redo = [], selId = null, sel = new Set(), tool = 'select', activeClass = null, saving = null, status = 'saved', conflict = null;
  let draft = null, live = null, kpNext = null, AS = null, GD = null, DT = null;   // AS = segmentação assistida SAM 3 (annotation_assist.js, carregado ao escolher a ferramenta)
  const VIEW_KEY = 'aiAS:view';
  let view = {layers: {box: true, poly: true, mask: true, sem: true, kp: true}, opacity: {mask: 0.5, sem: 0.45}, labels: 'auto', brush: 16, target: 'mask', src: 'all'};
  try { const v = JSON.parse(localStorage.getItem(VIEW_KEY) || 'null'); if (v) view = Object.assign(view, v, {layers: Object.assign({}, view.layers, v.layers), opacity: Object.assign({}, view.opacity, v.opacity)}); } catch (e) {}
  const saveView = () => { try { localStorage.setItem(VIEW_KEY, JSON.stringify(view)); } catch (e) {} };

  const clone = x => JSON.parse(JSON.stringify(x));
  const cloneAnn = a => { const c = {}; for (const k in a) if (k !== '_r') c[k] = a[k] !== null && typeof a[k] === 'object' ? clone(a[k]) : a[k]; if (a._r) c._r = a._r; return c; };
  const snap = d => ({anns: d.anns.slice(), cov: d.cov});
  const mut = (d, id) => { const i = d.anns.findIndex(a => a.id === id); if (i < 0) return null; const c = cloneAnn(d.anns[i]); d.anns[i] = c; return c; };   // copy-on-write
  const SIG = new WeakMap();
  const strip = a => { const x = {}; for (const k in a) if (!META.includes(k)) x[k] = a[k]; return x; };
  const sig = a => { let s = SIG.get(a); if (s === undefined) { s = JSON.stringify(strip(a)); SIG.set(a, s); } return s; };
  const classes = () => img?.dataset.classes || [];
  const clsColor = id => classes().find(c => c.id === id)?.color || PAL[((id % PAL.length) + PAL.length) % PAL.length];
  const clsName = id => classes().find(c => c.id === id)?.name ?? (id == null ? '—' : '#' + id);
  const can = c => (img?.caps || []).includes(c);
  const lsKey = () => `aiAS:${img.dataset.version_id}:${img.image.sha256}`;
  const uid8 = () => 'a' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
  const isObj = a => !['classification', 'attributes'].includes(a.type);
  // Origem: «auto» = propostas automáticas por validar (origin model + pending: SAM 3, Grounding DINO…); «human» = o resto (humanas e as validadas). Filtro só de vista.
  const isAuto = a => a.origin === 'model' && (a.status || 'pending') === 'pending';
  const srcHidden = a => (view.src === 'human' && isAuto(a)) || (view.src === 'auto' && !isAuto(a));
  const layerOf = a => srcHidden(a) ? null : LAYER_OF[a.type];
  const r2 = v => Math.round(v * 100) / 100;
  const rnd = b => ({x: r2(b.x), y: r2(b.y), w: r2(b.w), h: r2(b.h)});
  const clampX = x => Math.max(0, Math.min(K.W, x)), clampY = y => Math.max(0, Math.min(K.H, y));
  const P = (x, y) => [r2(clampX(x)), r2(clampY(y))];
  const ringArea = r => { let s = 0; for (let i = 0; i < r.length; i++) { const p = r[i], q = r[(i + 1) % r.length]; s += p[0] * q[1] - q[0] * p[1]; } return s / 2; };
  const inRing = (x, y, r) => { let c = false; for (let i = 0, j = r.length - 1; i < r.length; j = i++) { const [xi, yi] = r[i], [xj, yj] = r[j]; if ((yi > y) !== (yj > y) && x < (xj - xi) * (y - yi) / (yj - yi) + xi) c = !c; } return c; };

  function css() {
    if (document.getElementById('aiAsCss')) return;
    const s = document.createElement('style');
    s.id = 'aiAsCss';
    s.textContent = `.ai-as{display:flex;gap:8px;height:calc(100vh - 170px);min-height:480px}
      .ai-as-q{width:200px;flex:none;overflow:auto;font-size:.78rem;border-right:1px solid var(--bs-border-color);padding-right:6px}
      .ai-as-q .it{display:flex;gap:6px;align-items:center;padding:3px 4px;border-radius:4px;cursor:pointer}.ai-as-q .it:hover{background:var(--bs-tertiary-bg)}
      .ai-as-q .it.on{background:#e7f1ff;outline:1px solid #b6d4fe}.ai-as-q .it img{width:36px;height:36px;object-fit:cover;border-radius:3px;background:#1112}
      .ai-as-q .dot{width:8px;height:8px;border-radius:50%;flex:none}
      .ai-as-c{flex:1;min-width:0;display:flex;flex-direction:column}
      .ai-as-tb{display:flex;flex-wrap:wrap;gap:4px;align-items:center;margin-bottom:4px;font-size:.82rem}
      .ai-as-tb .btn.active{background:#0d6efd;color:#fff}
      .ai-as-st{flex:1;position:relative;background:#222;border-radius:6px;overflow:hidden}
      .ai-as-st.t-draw{cursor:crosshair}.ai-as-st.t-pan{cursor:grab}.ai-as-st.t-brush{cursor:none}
      .ai-as-r{width:290px;flex:none;overflow:auto;font-size:.8rem;border-left:1px solid var(--bs-border-color);padding-left:8px}
      .ai-as-r h6{font-size:.7rem;letter-spacing:.06em;text-transform:uppercase;color:var(--bs-secondary-color);margin:.6rem 0 .25rem}
      .ai-as-cls{display:flex;align-items:center;gap:6px;padding:2px 4px;border-radius:4px;cursor:pointer}.ai-as-cls.on{background:#e7f1ff;outline:1px solid #b6d4fe}
      .ai-as-cls .sw{width:12px;height:12px;border-radius:3px;flex:none}.ai-as-cls kbd{font-size:.65rem;margin-left:auto}
      .ai-as-ann{display:flex;gap:6px;align-items:center;padding:2px 4px;border-radius:4px;cursor:pointer}.ai-as-ann.on{background:#fff3cd}
      .ai-as-lay{display:flex;align-items:center;gap:6px;padding:1px 2px}.ai-as-lay input[type=range]{width:70px}
      .ai-as-save{font-size:.78rem}.ai-as-msg{position:absolute;left:8px;top:8px;right:8px;z-index:3}.ai-as-msg:empty{display:none}
      .ai-as-res{position:absolute;right:6px;bottom:4px;z-index:2;font-size:.7rem;color:#fff9;pointer-events:none}`;
    document.head.appendChild(s);
  }
  function loadScript(src) {
    return new Promise((res, rej) => { const s = document.createElement('script'); s.src = src; s.async = true; s.onload = () => res(); s.onerror = () => rej(new Error('Não foi possível carregar ' + src)); document.head.appendChild(s); });
  }
  function loadLibs() {
    if (window.Konva && window.AIIMG_RASTER) return Promise.resolve();
    if (loadLibs.p) return loadLibs.p;
    const m = (window.AIIMG_CFG?.modules || []).find(x => x.id === 'annotation'), base = window.AIIMG_CFG?.base || 'assets/aiimage/app/';
    return (loadLibs.p = Promise.all([window.Konva ? null : loadScript(KONVA), window.AIIMG_RASTER ? null : loadScript(base + 'annotation_raster.js?v=' + (m?.v || 1))]).catch(e => { loadLibs.p = null; throw e; }));
  }

  function render(container, d, p) {
    css();
    el = container.appendChild(document.createElement('div'));
    params = p || {};
    document.addEventListener('keydown', onKey);
    document.addEventListener('keyup', onKeyUp);
    window.addEventListener('beforeunload', onUnload);
    route();
  }
  function destroy() {
    flush();
    release();
    writeLocal();
    document.removeEventListener('keydown', onKey);
    document.removeEventListener('keyup', onKeyUp);
    window.removeEventListener('beforeunload', onUnload);
    clearTimeout(timer); clearInterval(lockT); clearTimeout(lsT);
    if (K?.ro) K.ro.disconnect();
    if (K?.stage) K.stage.destroy();
    AS?.destroy(); AS = null; GD?.destroy(); GD = null; DT?.destroy(); DT = null;
    K = null; el = null; img = null; gen++;
  }
  function onUnload(ev) { writeLocal(); if (status === 'dirty' || status === 'saving') { ev.preventDefault(); ev.returnValue = ''; } }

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
      <div id="asWf"></div>
      <div class="ai-as"><aside class="ai-as-q" id="asQ"><div class="ai-meta">A carregar…</div></aside>
        <section class="ai-as-c"><div class="ai-as-tb" id="asTb"></div><div class="ai-as-st" id="asSt"><div class="ai-as-msg" id="asMsg"></div><div id="asCv" style="position:absolute;inset:0"></div><div class="ai-as-res" id="asRes"></div></div></section>
        <aside class="ai-as-r" id="asR"></aside></div>`;
    el.querySelector('#asQ').addEventListener('click', ev => { const x = ev.target.closest('[data-qi]'); if (x) go(+x.dataset.qi); else if (ev.target.closest('[data-more]')) more(); });
    el.querySelector('#asTb').addEventListener('click', onTb);
    el.querySelector('#asR').addEventListener('click', onRight);
    el.querySelector('#asR').addEventListener('change', onRightChange);
    el.querySelector('#asR').addEventListener('input', onRightInput);
    try { await loadLibs(); RA = window.AIIMG_RASTER; } catch (e) { el.querySelector('#asMsg').innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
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
    const hl = +params.hl || 0, PU = {annotate: 'anotar', review: 'rever'};
    el.innerHTML = `<h4><i class="bi bi-bounding-box"></i> Annotation Studio</h4>
      <div class="ai-meta mb-3">Anota imagens de uma versão de dataset: caixas (também orientadas), polígonos com buracos, máscaras de instância e segmentação semântica (pincel e borracha),
        pontos-chave, classificação, atributos e imagens sem objectos — à mão ou com um modelo guardado («Anotar com modelo»). As coordenadas ficam em píxeis da imagem original; grava sozinho e guarda uma cópia local até o servidor confirmar.
        Escolhe uma selecção enviada do <a href="#/explorer">Data Explorer</a>, a versão do contexto ou uma tarefa em <a href="#/tasks">Tasks &amp; Review</a>.</div>
      ${A.ctxInfo?.version ? `<a class="btn btn-primary btn-sm mb-3" href="#/annotation?version=${A.ctxInfo.version.id}"><i class="bi bi-play"></i> Anotar ${esc(A.ctxInfo.dataset.name)} ${A.ctxInfo.version.number ? 'v' + A.ctxInfo.version.number : '(em trabalho)'}</a>` : '<div class="ai-meta mb-3">Escolhe um dataset e uma versão no topo.</div>'}
      <h6>Selecções enviadas do Data Explorer</h6>
      ${sels.length ? `<div class="list-group small">${sels.map(s => `<a class="list-group-item list-group-item-action${s.id === hl ? ' active' : ''}" href="#/annotation?selection=${s.id}"><b>${esc(s.name)}</b>
        <span class="badge bg-light text-dark border">${PU[s.purpose] || esc(s.purpose)}</span> <span class="ai-meta">${s.count} imagens · ${esc(s.created_by)} · ${esc(s.created_at)}</span>${s.note ? `<div>${esc(s.note)}</div>` : ''}</a>`).join('')}</div>`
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
  // ── fluxo de anotação e revisão (tasks_lib.js): estado da imagem na tarefa, submeter/aprovar/devolver, propostas, comentários, origem ──
  function wfQueue() {   // o estado na tarefa também aparece na fila
    const it = Q?.items[cur];
    if (!it || !img || it.sha256 !== img.image.sha256) return;
    it.wf = img.workflow?.task ? {state: img.workflow.state, task_id: img.workflow.task.id} : null;
    drawQueue();
  }
  async function wfBar() {
    const host = el?.querySelector('#asWf'), my = img;
    if (!host || !my) return;
    try {
      const WF = await A.wf();
      if (img !== my || !el) return;
      WF.studioBar(host, {version_id: my.dataset.version_id, sha256: my.image.sha256, workflow: my.workflow, errors: my.model_errors, classes: Object.fromEntries(classes().map(c => [c.id, c.name])),
        before: flush, reload: () => go(cur), next: wfNext, changed: w => { my.workflow = w; if (img === my) { wfQueue(); wfBar(); } }});
    } catch (e) { host.innerHTML = ''; }
  }
  async function wfNext() {   // depois de submeter/aprovar/devolver passa à imagem seguinte da fila (se houver)
    if (cur + 1 < Q.items.length || Q.next !== null) return go(cur + 1);
    try { img.workflow = (await A.api('wf_image', null, {version_id: img.dataset.version_id, sha256: img.image.sha256})).workflow; } catch (e) {}
    wfQueue(); wfBar();
  }
  const WF_DOT = {unlabelled: '#adb5bd', in_progress: '#0d6efd', proposed: '#ffc107', review: '#0dcaf0', approved: '#198754', rejected: '#dc3545'};
  const covDot = c => ({unlabeled: '#adb5bd', partial: '#fd7e14', complete: '#198754', empty: '#0dcaf0'})[c] || '#adb5bd';
  function drawQueue() {
    const box = el?.querySelector('#asQ');
    if (!box) return;
    box.innerHTML = Q.items.map((it, i) => `<div class="it${i === cur ? ' on' : ''}" data-qi="${i}" title="${esc(it.name)}">
        ${it.v.thumb?.status === 'ready' ? `<img src="${esc(it.v.thumb.url)}" loading="lazy" alt="">` : '<img alt="">'}
        <span class="text-truncate flex-grow-1">${i + 1}. ${esc((it.name || it.sha256).split('/').pop())}</span>
        ${it.wf ? `<span class="dot" style="background:${WF_DOT[it.wf.state] || '#adb5bd'};border-radius:2px" title="tarefa: ${esc(it.wf.state)}"></span>` : ''}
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
    writeLocal();
    release();
    cur = i; const my = ++gen;
    drawQueue();
    const it = Q.items[i];
    msg('<div class="ai-meta text-white-50 p-2">A carregar…</div>');
    let r;
    try { r = await A.api('as_image', null, {version_id: Q.version, sha256: it.sha256}); } catch (e) { msg(`<div class="alert alert-danger">${esc(e.message)}</div>`); return; }
    if (my !== gen || !el) return;
    img = r;
    server = {anns: r.annotations, cov: r.coverage?.status || null};
    doc = snap(server);   // as mesmas anotações (imutáveis): o que não mudar compara-se por referência
    undo = []; redo = []; selId = null; sel = new Set(); conflict = null; status = 'saved'; draft = null; live = null; kpNext = null;
    if (activeClass === null || !classes().some(c => c.id === activeClass)) activeClass = classes()[0]?.id ?? null;
    const [h0, h1] = location.hash.split('?'), hp = new URLSearchParams(h1 || '');   // link directo para esta imagem
    hp.set('sha', it.sha256);
    history.replaceState(null, '', location.pathname + location.search + h0 + '?' + hp);
    if (!(await dims(my))) return;
    if (!can('annotate')) tool = 'pan';
    drawTb(); drawRight(); buildStage(); setSave();
    wfQueue(); wfBar();
    loadRasters(my, server.anns);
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
  // máscaras: RLE do documento já aqui; as do MinIO pelo PK (as_mask), até 4 de cada vez
  async function loadRasters(my, anns) {
    const W = img.image.width, H = img.image.height, todo = [];
    for (const a of anns) {
      if (!['mask', 'semantic'].includes(a.type) || !a.mask || a._r) continue;
      if (a.mask.counts) { try { a._r = RA.Raster.fromRLE(W, H, a.mask.counts); a._r.base = true; } catch (e) { a._err = e.message; } }
      else if (a.mask.ref) todo.push(a);
    }
    syncNodes();
    let n = 0;
    const one = async a => {
      try {
        const r = await A.api('as_mask', null, {version_id: img.dataset.version_id, sha256: img.image.sha256, id: a.id});
        if (my !== gen) return;
        const R = r.counts ? RA.Raster.fromRLE(W, H, r.counts) : (await RA.decodePNG(RA.unb64(r.data), a.type === 'semantic' ? 'value' : 'mono')).raster;
        R.base = true;
        a._r = R;
        for (const d of [doc, ...undo, ...redo]) for (const b of d.anns) if (b.id === a.id && !b._r && JSON.stringify(b.mask) === JSON.stringify(a.mask)) b._r = R;
      } catch (e) { a._err = e.message; }
      if (my !== gen) return;
      if (++n % 4 === 0 || n === todo.length) { syncNodes(); drawRight(); }
    };
    for (let i = 0; i < todo.length; i += 4) await Promise.all(todo.slice(i, i + 4).map(one));
  }

  // ── Konva ──
  function buildStage() {
    const host = el.querySelector('#asSt'), cv = el.querySelector('#asCv');   // o Konva limpa o seu contentor: as mensagens ficam fora dele
    if (K?.ro) K.ro.disconnect();
    if (K?.stage) K.stage.destroy();
    msg('');
    const W = img.image.width, H = img.image.height;
    const stage = new Konva.Stage({container: cv, width: host.clientWidth, height: host.clientHeight});
    const base = new Konva.Layer({listening: false});
    const bg = new Konva.Rect({x: 0, y: 0, width: W, height: H, fill: '#444', perfectDrawEnabled: false});
    const pic = new Konva.Image({x: 0, y: 0, width: W, height: H}), tiles = new Konva.Group({visible: false});
    base.add(bg, pic, tiles);
    const L = {sem: new Konva.Layer({listening: false}), mask: new Konva.Layer({listening: false}), poly: new Konva.Layer(), box: new Konva.Layer(), kp: new Konva.Layer()};
    const ui = new Konva.Layer();
    const tr = new Konva.Transformer({rotateEnabled: false, keepRatio: false, ignoreStroke: true, flipEnabled: false, anchorSize: 9, borderStroke: '#fff',
      boundBoxFunc: (o, n) => (Math.abs(n.width) < 3 || Math.abs(n.height) < 3 ? o : n)});
    const rdraft = new Konva.Rect({visible: false, stroke: '#fff', dash: [6, 4], strokeWidth: 1.5, strokeScaleEnabled: false, listening: false});
    const pdraft = new Konva.Line({visible: false, stroke: '#fff', dash: [6, 4], strokeWidth: 1.5, strokeScaleEnabled: false, listening: false});
    const pfirst = new Konva.Circle({visible: false, radius: 6, stroke: '#fff', strokeWidth: 2, strokeScaleEnabled: false, listening: false});
    const cursor = new Konva.Circle({visible: false, stroke: '#fff', strokeWidth: 1.5, strokeScaleEnabled: false, dash: [3, 3], listening: false});
    const handles = new Konva.Group(), selBox = new Konva.Rect({visible: false, stroke: '#fff', dash: [4, 4], strokeWidth: 1, strokeScaleEnabled: false, listening: false});
    ui.add(tr, rdraft, pdraft, pfirst, cursor, handles, selBox);
    stage.add(base, L.sem, L.mask, L.poly, L.box, L.kp, ui);
    K = {stage, base, L, ui, pic, tiles, tr, rdraft, pdraft, pfirst, cursor, handles, selBox, W, H, nodes: new Map(), rebuilt: 0, tileImgs: new Map(), tileLoading: 0, tileQueue: [], tileStats: null};
    for (const k in L) L[k].visible(!!view.layers[k]);
    L.mask.opacity(view.opacity.mask); L.sem.opacity(view.opacity.sem);
    setHostCursor();
    // imagem: miniatura → pré-visualização (esticadas às dimensões originais) → tiles da pirâmide no nível do zoom, ou o original se não houver tiles
    const V = img.image.v, k = K, T = V.tiles?.status === 'ready' && V.tiles.tiles ? V.tiles : null;
    const srcs = [V.thumb?.status === 'ready' && V.thumb.url, V.preview?.status === 'ready' && V.preview.url].filter(Boolean);
    if (!T) { const full = V.webp?.status === 'ready' && V.webp.url || (img.image.browser_native && img.image.size < 40e6 && W * H <= 60e6 && img.image.original); if (full) srcs.push(full); }
    K.pyr = T;
    K.preW = V.preview?.status === 'ready' ? (V.preview.width || 1024) : V.thumb?.status === 'ready' ? (V.thumb.width || 256) : 0;   // a melhor resolução sem tiles (não a primeira que chega)
    if (!srcs.length) msg('<div class="alert alert-warning py-1 small">Sem pré-visualização (prepara-a no Data Explorer): podes anotar sobre o fundo, mas não vês a imagem.</div>');
    else if (!T && W * H > 60e6) msg('<div class="alert alert-info py-1 small">Imagem grande sem tiles: vês a pré-visualização. Para ver o detalhe, prepara os «tiles» no Data Explorer.</div>');
    let best = -1;
    srcs.forEach((u, n) => { const x = new Image(); x.decoding = 'async'; x.onload = () => { if (K !== k || n < best) return; best = n; K.preW = Math.max(K.preW || 0, x.naturalWidth); K.res = n === srcs.length - 1 && !T && srcs.length > 2 ? 'original' : 'pré-visualização ' + x.naturalWidth + ' px'; pic.image(x); base.batchDraw(); updateTiles(); resLabel(); }; x.src = u; });
    fit();
    syncNodes();
    stage.on('wheel', e => {   // zoom à volta do cursor
      e.evt.preventDefault();
      const old = stage.scaleX(), p = stage.getPointerPosition(), f = Math.exp(-e.evt.deltaY * 0.0015);
      zoomAt(Math.max(0.005, Math.min(64, old * f)), p);
    });
    let pan = null, start = null;
    stage.on('pointerdown', e => {   // eventos pointer (rato, toque e caneta)
      const btn = e.evt.button ?? 0;
      if (tool === 'pan' || K.space || btn === 1) { pan = {x: e.evt.clientX, y: e.evt.clientY, sx: stage.x(), sy: stage.y()}; host.style.cursor = 'grabbing'; return; }
      if (btn !== 0) return;
      const p = K.ui.getRelativePointerPosition();
      if (tool === 'sam') return AS?.down(p, e);
      if (tool === 'gd') return GD?.down(p, e);
      if (tool === 'dt') return;
      if ((tool === 'box' || tool === 'obox') && can('annotate')) { start = {x: clampX(p.x), y: clampY(p.y)}; rdraft.setAttrs({x: start.x, y: start.y, width: 0, height: 0, visible: true}); return; }
      if ((tool === 'poly' || tool === 'hole') && can('annotate')) return polyClick(p);
      if (tool === 'kp' && can('annotate')) return kpClick(p);
      if ((tool === 'brush' || tool === 'erase') && can('annotate')) return strokeStart(p, tool === 'erase' || e.evt.shiftKey);
      if (tool === 'select' && (e.target === stage || e.target.getLayer() === base || e.target.getLayer() === K.L.mask || e.target.getLayer() === K.L.sem)) {
        const m = pickMask(p.x, p.y);
        select(m, e.evt.shiftKey);
      }
    });
    stage.on('pointermove', e => {
      const p = K.ui.getRelativePointerPosition();
      if (pan) { stage.position({x: pan.sx + e.evt.clientX - pan.x, y: pan.sy + e.evt.clientY - pan.y}); stage.batchDraw(); viewChanged(); return; }
      if (tool === 'sam') { AS?.move(p); return; }
      if (tool === 'gd') { GD?.move(p); return; }
      if (tool === 'dt') return;
      if (tool === 'brush' || tool === 'erase') { cursor.setAttrs({x: p.x, y: p.y, radius: view.brush / stage.scaleX(), visible: true}); if (live) strokeMove(p); else ui.batchDraw(); return; }
      if (start) { const x = clampX(p.x), y = clampY(p.y); rdraft.setAttrs({x: Math.min(x, start.x), y: Math.min(y, start.y), width: Math.abs(x - start.x), height: Math.abs(y - start.y)}); ui.batchDraw(); return; }
      if (draft) { pdraft.points(draft.pts.flat().concat([clampX(p.x), clampY(p.y)])); ui.batchDraw(); }
    });
    const up = () => {
      if (pan) { pan = null; host.style.cursor = ''; return; }
      if (tool === 'sam') return AS?.up(K.ui.getRelativePointerPosition());
      if (tool === 'gd') return GD?.up(K.ui.getRelativePointerPosition());
      if (tool === 'dt') return;
      if (live) return strokeEnd();
      if (!start) return;
      const b = {x: rdraft.x(), y: rdraft.y(), w: rdraft.width(), h: rdraft.height()};
      start = null; rdraft.visible(false); ui.batchDraw();
      if (b.w < 2 || b.h < 2) return;   // clique sem arrastar
      if (activeClass === null) return noClass();
      const id = uid8();
      if (tool === 'obox') change(d => d.anns.push({id, type: 'obbox', class: {id: activeClass}, obbox: {cx: r2(b.x + b.w / 2), cy: r2(b.y + b.h / 2), w: r2(b.w), h: r2(b.h), angle: 0}}), id);
      else change(d => d.anns.push({id, type: 'bbox', class: {id: activeClass}, bbox: rnd(b)}), id);
    };
    stage.on('pointerup', up);
    stage.on('pointerleave', () => { cursor.visible(false); ui.batchDraw(); up(); });
    stage.on('dblclick', () => {   // o Konva dá duplo clique a dois cliques rápidos em qualquer sítio: só fecha se os dois foram no mesmo ponto
      if (!draft || draft.pts.length < 4) return;
      const [a, b] = draft.pts.slice(-2), s = stage.scaleX();
      if (Math.hypot((a[0] - b[0]) * s, (a[1] - b[1]) * s) <= 6) closePoly();
    });
    K.ro = new ResizeObserver(() => requestAnimationFrame(() => { if (!K || K.stage !== stage) return; stage.size({width: host.clientWidth, height: host.clientHeight}); stage.batchDraw(); viewChanged(); }));
    K.ro.observe(host);
    AS?.rebuilt(); GD?.rebuilt(); DT?.rebuilt();
  }
  function noClass() { msg('<div class="alert alert-warning py-1 small">A ontologia do dataset não tem classes.</div>'); }
  function zoomAt(ns, p) {
    const s = K.stage, old = s.scaleX(), pt = {x: (p.x - s.x()) / old, y: (p.y - s.y()) / old};
    s.scale({x: ns, y: ns}); s.position({x: p.x - pt.x * ns, y: p.y - pt.y * ns}); s.batchDraw();
    viewChanged();
  }
  function fit() {
    const s = K.stage, sc = Math.min(s.width() / K.W, s.height() / K.H) * 0.98;
    s.scale({x: sc, y: sc}); s.position({x: (s.width() - K.W * sc) / 2, y: (s.height() - K.H * sc) / 2}); s.batchDraw();
    viewChanged();
  }
  const visRect = () => { const s = K.stage, k = s.scaleX(); return {x: -s.x() / k, y: -s.y() / k, w: s.width() / k, h: s.height() / k}; };
  function viewChanged() {
    if (!K || K.vRaf) return;
    const k = K, run = () => {   // no frame seguinte, ou ao fim de 100 ms se o browser não der frames (separador em segundo plano)
      if (K !== k || !K.vRaf) return;
      cancelAnimationFrame(K.vRaf.r); clearTimeout(K.vRaf.t);
      K.vRaf = 0;
      const z = el?.querySelector('#asZoom'); if (z) z.textContent = Math.round(K.stage.scaleX() * 100) + '%';
      const inv = 1 / K.stage.scaleX();   // nomes e pegas com tamanho constante no ecrã
      for (const n of K.nodes.values()) n.lbl?.scale({x: inv, y: inv});
      K.handles.children.forEach(h => h.scale({x: inv, y: inv}));
      K.pfirst.scale({x: inv, y: inv});
      updateTiles();
      K.stage.batchDraw();
    };
    K.vRaf = {r: requestAnimationFrame(run), t: setTimeout(run, 100)};
  }
  function resLabel() {
    const r = el?.querySelector('#asRes');
    if (!r || !K) return;
    const s = K.tileStats;
    r.textContent = s && s.on ? `tiles nível ${s.z + 1}/${s.levels} · ${s.loaded}/${s.want}` : (K.res || '');
  }

  // ── tiles da pirâmide (pkmedia): só os visíveis, no nível em que 1 píxel do tile ≈ 1 píxel do ecrã ──
  function updateTiles() {
    const T = K.pyr;
    if (!T) return;
    const info = T.tiles, sc = K.stage.scaleX() * (window.devicePixelRatio || 1);
    if (sc * K.W <= (K.preW || 0) * 1.15) { if (K.tiles.visible()) { K.tiles.visible(false); K.tileStats = {on: false}; resLabel(); } return; }   // a pré-visualização chega
    let z = info.levels.findIndex(l => l.w >= K.W * sc);
    if (z < 0) z = info.levels.length - 1;
    const Lv = info.levels[z], f = K.W / Lv.w, step = info.tile * f, v = visRect();
    const x0 = Math.max(0, Math.floor(v.x / step)), y0 = Math.max(0, Math.floor(v.y / step));
    const x1 = Math.min(Lv.cols - 1, Math.floor((v.x + v.w) / step)), y1 = Math.min(Lv.rows - 1, Math.floor((v.y + v.h) / step));
    const want = new Set(), cx = (x0 + x1) / 2, cy = (y0 + y1) / 2, load = [];
    for (let y = y0; y <= y1; y++) for (let x = x0; x <= x1; x++) want.add(`${z}/${x}/${y}`);
    K.tiles.visible(true);
    for (const n of K.tiles.getChildren().slice()) if (!want.has(n.name())) n.destroy();
    const have = new Set(K.tiles.getChildren().map(n => n.name()));
    let loaded = 0;
    for (const key of want) {
      const [, x, y] = key.split('/').map(Number), c = K.tileImgs.get(key);
      if (c?.ok) {
        loaded++;
        if (!have.has(key)) {
          K.tiles.add(new Konva.Image({name: key, image: c.img, x: x * step, y: y * step, width: Math.min(info.tile, Lv.w - x * info.tile) * f, height: Math.min(info.tile, Lv.h - y * info.tile) * f, perfectDrawEnabled: false}));
        }
        K.tileImgs.delete(key); K.tileImgs.set(key, c);   // LRU
      } else if (!c) load.push([Math.hypot(x - cx, y - cy), key]);
    }
    K.tileQueue = load.sort((a, b) => a[0] - b[0]).map(x => x[1]);
    K.tileStats = {on: true, z, levels: info.levels.length, want: want.size, loaded, scale: r2(K.stage.scaleX())};
    pumpTiles();
    while (K.tileImgs.size > TILE_CACHE) K.tileImgs.delete(K.tileImgs.keys().next().value);
    resLabel();
  }
  function pumpTiles() {
    const k = K;
    while (K.tileLoading < TILE_PAR && K.tileQueue.length) {
      const key = K.tileQueue.shift(), [z, x, y] = key.split('/'), im = new Image(), c = {img: im, ok: false};
      K.tileImgs.set(key, c); K.tileLoading++;
      im.decoding = 'async';
      im.onload = im.onerror = ev => { if (K !== k) return; K.tileLoading--; c.ok = ev.type === 'load'; if (!c.ok) K.tileImgs.delete(key); K.tileDone = (K.tileDone || 0) + 1; updateTiles(); K.base.batchDraw(); };
      im.src = `${K.pyr.url}&z=${z}&x=${x}&y=${y}`;
    }
  }

  // ── nós: só se recriam as anotações que mudaram (são imutáveis: mudou ⇔ é outro objecto) ──
  function showLabels(n) { return view.labels === 'on' || (view.labels === 'auto' && n <= LABELS_AUTO); }
  function syncNodes() {
    if (!K) return;
    const nObj = doc.anns.filter(isObj).length, lab = showLabels(nObj), seen = new Set(), dirty = new Set();
    if (K.lab !== lab) { K.nodes.forEach(n => n.g.destroy()); K.nodes.clear(); K.lab = lab; }
    for (const a of doc.anns) {
      const L = layerOf(a);
      if (!L) continue;
      const lv = live && live.id === a.id ? live.r : null;
      seen.add(a.id);
      let n = K.nodes.get(a.id);
      if (n && n.ann === a && n.r === (lv || a._r)) continue;
      if (n) { n.g.destroy(); dirty.add(layerOf(n.ann)); }
      n = makeNode(a, lv, lab);
      K.nodes.set(a.id, n); K.L[L].add(n.g); K.rebuilt++; dirty.add(L);
    }
    for (const [id, n] of K.nodes) if (!seen.has(id)) { n.g.destroy(); K.nodes.delete(id); dirty.add(layerOf(n.ann)); }
    if (live?.isNew && !K.nodes.has(live.id)) { const n = makeNode(live.ann, live.r, false); K.nodes.set(live.id, n); K.L[layerOf(live.ann)].add(n.g); }
    styleSel();
    for (const k in K.L) { const on = k !== 'mask' && k !== 'sem' && tool === 'select' && can('annotate'); if (K.L[k].listening() !== on) { K.L[k].listening(on); dirty.add(k); } }
    for (const k of dirty) if (K.L[k]) K.L[k].draw();   // já (não no frame seguinte): o próximo clique tem de encontrar os nós novos no canvas de detecção
    viewChanged();
  }
  function makeNode(a, lv, lab) {
    const col = a.type === 'semantic' ? '#fff' : clsColor(a.class?.id ?? -1), g = new Konva.Group({id: a.id});
    const n = {ann: a, g, r: lv || a._r, col};
    const ed = can('annotate');
    const pick = ev => { if (tool === 'select') { ev.cancelBubble = true; select(a.id, ev.evt.shiftKey); } };
    if (a.type === 'bbox' && a.bbox) {
      const s = n.shape = new Konva.Rect({x: a.bbox.x, y: a.bbox.y, width: a.bbox.w, height: a.bbox.h, stroke: col, strokeWidth: 2, strokeScaleEnabled: false, fill: col + '22', name: 'box', perfectDrawEnabled: false});
      g.add(s);
      if (ed) {
        s.draggable(true);
        s.on('dragmove', () => n.lbl?.position({x: s.x(), y: s.y()}));
        s.on('dragend transformend', () => {
          const b = {x: s.x(), y: s.y(), w: s.width() * s.scaleX(), h: s.height() * s.scaleY()};
          s.scale({x: 1, y: 1});
          const x0 = clampX(Math.min(b.x, b.x + b.w)), y0 = clampY(Math.min(b.y, b.y + b.h)), x1 = clampX(Math.max(b.x, b.x + b.w)), y1 = clampY(Math.max(b.y, b.y + b.h));
          change(d => { const t = mut(d, a.id); if (t) t.bbox = rnd({x: x0, y: y0, w: Math.max(1, x1 - x0), h: Math.max(1, y1 - y0)}); }, a.id);
        });
      }
    } else if (a.type === 'obbox' && a.obbox) {
      const o = a.obbox, s = n.shape = new Konva.Rect({x: o.cx, y: o.cy, offsetX: o.w / 2, offsetY: o.h / 2, width: o.w, height: o.h, rotation: o.angle, stroke: col, strokeWidth: 2, strokeScaleEnabled: false, fill: col + '22', name: 'box', perfectDrawEnabled: false});
      g.add(s);
      if (ed) {
        s.draggable(true);
        s.on('dragend transformend', () => {
          const w = Math.max(1, s.width() * Math.abs(s.scaleX())), h = Math.max(1, s.height() * Math.abs(s.scaleY()));
          let ang = s.rotation() % 360; if (ang > 180) ang -= 360; if (ang <= -180) ang += 360;
          change(d => { const t = mut(d, a.id); if (t) t.obbox = {cx: r2(clampX(s.x())), cy: r2(clampY(s.y())), w: r2(w), h: r2(h), angle: r2(ang)}; }, a.id);
        });
      }
    } else if (a.type === 'polygon' && a.polygons) {
      const s = n.shape = new Konva.Shape({polys: a.polygons, stroke: col, strokeWidth: 2, strokeScaleEnabled: false, fill: col + '22', name: 'poly', perfectDrawEnabled: false,
        sceneFunc: (ctx, sh) => {   // buracos: anéis no sentido contrário ao exterior (regra nonzero)
          ctx.beginPath();
          for (const p of sh.getAttr('polys')) {
            const oa = ringArea(p.outer);
            [p.outer, ...(p.holes || [])].forEach((ring, k) => {
              const rev = k && Math.sign(ringArea(ring)) === Math.sign(oa), pts = rev ? ring.slice().reverse() : ring;
              pts.forEach(([x, y], i) => (i ? ctx.lineTo(x, y) : ctx.moveTo(x, y)));
              ctx.closePath();
            });
          }
          ctx.fillStrokeShape(sh);
        }});
      g.add(s);
      if (ed) {
        s.draggable(true);
        s.on('dragend', () => { const dx = s.x(), dy = s.y(); s.position({x: 0, y: 0}); change(d => { const t = mut(d, a.id); if (t) t.polygons = t.polygons.map(p => ({outer: p.outer.map(([x, y]) => P(x + dx, y + dy)), ...(p.holes ? {holes: p.holes.map(h => h.map(([x, y]) => P(x + dx, y + dy)))} : {})})); }, a.id); });
        s.on('dblclick', () => { if (tool === 'select' && selId === a.id) insertVertex(a.id, K.ui.getRelativePointerPosition()); });
      }
    } else if (a.type === 'keypoints' && a.keypoints) {
      const s = n.shape = new Konva.Shape({stroke: '#fff', strokeWidth: 1, strokeScaleEnabled: false, fill: col, name: 'kps', perfectDrawEnabled: false,
        sceneFunc: (ctx, sh) => {
          const rr = 5 / K.stage.scaleX();
          ctx.beginPath();
          for (const p of a.keypoints) if (p.v > 0 && p.x != null) { ctx.moveTo(p.x + rr, p.y); ctx.arc(p.x, p.y, p.v === 1 ? rr * 0.7 : rr, 0, Math.PI * 2); }
          ctx.fillStrokeShape(sh);
        }});
      g.add(s);
      if (ed) {
        s.draggable(true);
        s.on('dragend', () => { const dx = s.x(), dy = s.y(); s.position({x: 0, y: 0}); change(d => { const t = mut(d, a.id); if (t) t.keypoints = t.keypoints.map(p => p.v > 0 ? {...p, x: r2(clampX(p.x + dx)), y: r2(clampY(p.y + dy))} : p); }, a.id); });
      }
    } else if (a.type === 'mask' || a.type === 'semantic') {
      const R = n.r;
      if (R) {
        const sem = a.type === 'semantic', rgb = sem ? null : RA.hexRgb(col);
        const key = sem ? JSON.stringify(a.labels) + classes().map(c => c.color).join() : col;
        const colorOf = sem ? (v => { const cid = a.labels?.[v]; return cid == null ? null : RA.hexRgb(clsColor(cid)); }) : (() => rgb);
        n.shape = new Konva.Shape({listening: false, perfectDrawEnabled: false, sceneFunc: ctx => RA.drawRaster(ctx._context, n.r, visRect(), key, colorOf)});
        g.add(n.shape);
      } else if (a.bbox) g.add(new Konva.Rect({x: a.bbox.x, y: a.bbox.y, width: a.bbox.w, height: a.bbox.h, stroke: col, dash: [6, 6], strokeWidth: 1, strokeScaleEnabled: false, listening: false}));
      return n;
    }
    if (n.shape) {
      n.shape.on('pointerdown', pick);
      const lb = a.bbox || (a.obbox && {x: a.obbox.cx - a.obbox.w / 2, y: a.obbox.cy - a.obbox.h / 2}) || (a.polygons && {x: Math.min(...a.polygons[0].outer.map(p => p[0])), y: Math.min(...a.polygons[0].outer.map(p => p[1]))})
        || (a.keypoints && a.keypoints.find(p => p.v > 0 && p.x != null));
      if (lab && lb) {
        n.lbl = new Konva.Text({x: lb.x, y: lb.y, text: ' ' + clsName(a.class?.id) + (a.attributes ? ' *' : '') + ' ', fill: '#fff', fontSize: 12, fontStyle: 'bold', padding: 1, listening: false, name: 'lbl'});
        n.lbl.scale({x: 1 / K.stage.scaleX(), y: 1 / K.stage.scaleX()});
        g.add(n.lbl);
      }
    }
    return n;
  }
  function styleSel() {
    if (!K) return;
    for (const [id, n] of K.nodes) {
      const on = sel.has(id);
      if (n.shape?.strokeWidth) n.shape.strokeWidth(on ? 3 : 2);
      if (n.ann.type === 'mask') n.g.opacity(on ? 1 : sel.size ? 0.6 : 1);
    }
    attachTr();
    buildHandles();
    const s = selId && doc.anns.find(a => a.id === selId), bb = s && s.type === 'mask' && (s.bbox || null);
    if (bb) K.selBox.setAttrs({x: bb.x, y: bb.y, width: bb.w, height: bb.h, visible: true}); else K.selBox.visible(false);
    K.ui.draw();   // já: as pegas novas têm de estar no canvas de detecção antes do próximo clique
    K.stage.batchDraw();
  }
  function attachTr() {
    const n = sel.size === 1 && selId && K?.nodes.get(selId), s = n?.shape;
    const ok = s && can('annotate') && tool === 'select' && ['bbox', 'obbox'].includes(n.ann.type) && view.layers.box;
    K.tr.rotateEnabled(!!ok && n.ann.type === 'obbox');
    K.tr.nodes(ok ? [s] : []);
    K.tr.moveToTop();
  }
  // pegas dos vértices (polígono seleccionado) e dos pontos-chave
  function buildHandles() {
    K.handles.destroyChildren();
    const a = sel.size === 1 && doc.anns.find(x => x.id === selId);
    if (!a || !can('annotate') || !['select', 'kp'].includes(tool) || !view.layers[layerOf(a)]) return;
    const inv = 1 / K.stage.scaleX(), mk = (x, y, fill) => new Konva.Circle({x, y, radius: 5, fill, stroke: '#000', strokeWidth: 1, strokeScaleEnabled: false, draggable: true, scaleX: inv, scaleY: inv, hitStrokeWidth: 6});
    if (a.type === 'polygon' && tool === 'select') {
      const work = clone(a.polygons), shape = K.nodes.get(a.id)?.shape;
      work.forEach((p, pi) => [p.outer, ...(p.holes || [])].forEach((ring, ri) => ring.forEach((pt, vi) => {
        const h = mk(pt[0], pt[1], ri ? '#ffc107' : '#fff');
        h.on('pointerdown', ev => { ev.cancelBubble = true; if (ev.evt.altKey) { ev.evt.preventDefault(); delVertex(a.id, pi, ri, vi); } });
        h.on('dragmove', () => { pt[0] = r2(clampX(h.x())); pt[1] = r2(clampY(h.y())); shape?.setAttr('polys', work); K.L.poly.batchDraw(); });
        h.on('dragend', () => change(d => { const t = mut(d, a.id); if (t) t.polygons = work; }, a.id));
        K.handles.add(h);
      })));
    } else if (a.type === 'keypoints') {
      a.keypoints.forEach((p, i) => {
        if (!(p.v > 0) || p.x == null) return;
        const h = mk(p.x, p.y, p.v === 2 ? clsColor(a.class?.id) : '#888');
        h.on('pointerdown', ev => { ev.cancelBubble = true; });
        h.on('dragend', () => change(d => { const t = mut(d, a.id); if (t) t.keypoints[i] = {...t.keypoints[i], x: r2(clampX(h.x())), y: r2(clampY(h.y()))}; }, a.id));
        K.handles.add(h);
      });
    }
  }
  function pickMask(x, y) {
    if (!view.layers.mask) return null;
    for (let i = doc.anns.length - 1; i >= 0; i--) { const a = doc.anns[i]; if (a.type === 'mask' && a._r && a._r.get(x, y)) return a.id; }
    return null;
  }
  function select(id, add) {
    if (add && id) { if (sel.has(id)) sel.delete(id); else sel.add(id); selId = sel.has(id) ? id : [...sel].pop() || null; }
    else { sel = id ? new Set([id]) : new Set(); selId = id || null; }
    kpNext = null;
    if (K) styleSel();
    drawRight();
  }
  function setSel(id) { sel = id ? new Set([id]) : new Set(); selId = id || null; }
  function setHostCursor() {
    const host = el?.querySelector('#asSt');
    if (!host) return;
    host.classList.toggle('t-draw', ['box', 'obox', 'poly', 'hole', 'kp'].includes(tool));
    host.classList.toggle('t-pan', tool === 'pan');
    host.classList.toggle('t-brush', tool === 'brush' || tool === 'erase');
  }
  async function startAssist() {
    try { await A.lib('annotation_assist', 'annotation'); } catch (e) { flash(e.message); return setTool('select'); }
    if (!AS) AS = window.AIIMG_ASSIST.install({K: () => K, img: () => img, el: () => el, activeClass: () => activeClass, setActiveClass: c => { activeClass = c; drawRight(); }, classes,
      color: clsColor, className: clsName, flush, reload: () => go(cur), select, setTool, setTarget: t => { view.target = t; saveView(); }});
    if (tool === 'sam') AS.start();
  }
  async function startGround() {
    try { await A.lib('annotation_ground', 'annotation'); } catch (e) { flash(e.message); return setTool('select'); }
    if (!GD) GD = window.AIIMG_GROUND.install({K: () => K, img: () => img, el: () => el, activeClass: () => activeClass, setActiveClass: c => { activeClass = c; drawRight(); }, classes,
      color: clsColor, className: clsName, flush, reload: () => go(cur), select, setTool, sam: (r) => startSamFrom(r)});
    if (tool === 'gd') GD.start();
  }
  async function startDetect() {   // correr um modelo guardado (annotation_detect.js) nesta imagem ou numa série da fila
    try { await A.lib('annotation_detect', 'annotation'); } catch (e) { flash(e.message); return setTool('select'); }
    if (!DT) DT = window.AIIMG_DETECT.install({K: () => K, img: () => img, el: () => el, classes, color: clsColor, className: clsName, flush, reload: () => go(cur), select, setTool, queue: () => Q, cur: () => cur, more,
      mark: sha => { const i = Q?.items.findIndex(x => x.sha256 === sha) ?? -1, it = Q?.items[i]; if (!it) return;   // a fila mostra logo que a imagem já tem anotações
        it.ann = {...(it.ann || {}), n: (it.ann?.n || 0) + 1, cov: !it.ann?.cov || it.ann.cov === 'unlabeled' ? 'partial' : it.ann.cov};
        const d = [...(el?.querySelectorAll(`[data-qi="${i}"] .dot`) || [])].pop(); if (d) { d.style.background = covDot(it.ann.cov); d.title = COV[it.ann.cov] || ''; } }});
    if (tool === 'dt') DT.start();
  }
  async function startSamFrom(r) {   // Grounding DINO → SAM 3: abre a ferramenta SAM 3 já com o resultado do pedido (pré-visualização, por validar)
    setTool('sam');
    await startAssist();
    AS?.adopt?.(r);
  }
  function setTool(t) {
    if (t !== 'pan' && !can('annotate')) return;
    if (tool === 'sam' && t !== 'sam') AS?.stop();
    if (tool === 'gd' && t !== 'gd') GD?.stop();
    if (tool === 'dt' && t !== 'dt') DT?.stop();
    if (t === 'hole' && !(sel.size === 1 && doc.anns.find(a => a.id === selId)?.type === 'polygon')) { msg('<div class="alert alert-warning py-1 small">Selecciona primeiro o polígono onde abrir o buraco.</div>'); setTimeout(() => msg(''), 2500); return; }
    cancelDraft();
    tool = t;
    if (t === 'sam') startAssist();
    if (t === 'gd') startGround();
    if (t === 'dt') startDetect();
    const L = TOOL_LAYER[t] || (t === 'brush' || t === 'erase' ? (view.target === 'sem' ? 'sem' : 'mask') : null);
    if (L && !view.layers[L]) setLayer(L, true);   // desenhar numa camada escondida mostra-a
    setHostCursor();
    if (K) { K.cursor.visible(false); syncNodes(); K.stage.draw(); }   // já: o canvas de detecção tem de reflectir a ferramenta antes do próximo clique
    drawTb();
  }
  function setLayer(k, on) {
    view.layers[k] = on; saveView();
    if (K) { K.L[k].visible(on); if (!on) { for (const id of [...sel]) if (layerOf(doc.anns.find(a => a.id === id) || {}) === k) sel.delete(id); selId = sel.has(selId) ? selId : [...sel].pop() || null; } styleSel(); }
    drawRight();
  }
  function cancelDraft() { draft = null; if (K) { K.pdraft.visible(false); K.pfirst.visible(false); K.rdraft.visible(false); K.ui.batchDraw(); } }

  // ── polígonos ──
  function polyClick(p) {
    const x = clampX(p.x), y = clampY(p.y);
    if (!draft) draft = {kind: tool, pts: []};
    if (draft.pts.length >= 3) {   // clicar perto do primeiro ponto fecha
      const f = draft.pts[0], s = K.stage.scaleX();
      if (Math.hypot((f[0] - x) * s, (f[1] - y) * s) < 9) return closePoly();
    }
    draft.pts.push([r2(x), r2(y)]);
    K.pdraft.setAttrs({points: draft.pts.flat(), visible: true});
    K.pfirst.setAttrs({x: draft.pts[0][0], y: draft.pts[0][1], visible: true});
    K.pfirst.scale({x: 1 / K.stage.scaleX(), y: 1 / K.stage.scaleX()});
    K.ui.batchDraw();
  }
  function closePoly() {
    if (!draft) return;
    const s = K.stage.scaleX(), pts = draft.pts.filter((q, i, arr) => !i || Math.hypot((q[0] - arr[i - 1][0]) * s, (q[1] - arr[i - 1][1]) * s) > 2), kind = draft.kind;
    cancelDraft();
    if (pts.length < 3 || Math.abs(ringArea(pts)) < 1) return;
    if (kind === 'hole') {
      const a = doc.anns.find(x => x.id === selId && x.type === 'polygon');
      if (!a) return;
      let pi = a.polygons.findIndex(p => inRing(pts[0][0], pts[0][1], p.outer));
      if (pi < 0) pi = 0;
      return change(d => { const t = mut(d, a.id); t.polygons[pi] = {outer: t.polygons[pi].outer, holes: (t.polygons[pi].holes || []).concat([pts])}; }, a.id);
    }
    if (activeClass === null) return noClass();
    const id = uid8();
    change(d => d.anns.push({id, type: 'polygon', class: {id: activeClass}, polygons: [{outer: pts}]}), id);
  }
  function insertVertex(id, p) {
    const a = doc.anns.find(x => x.id === id);
    if (!a) return;
    let best = null;
    a.polygons.forEach((pg, pi) => [pg.outer, ...(pg.holes || [])].forEach((ring, ri) => ring.forEach((q, vi) => {
      const r = ring[(vi + 1) % ring.length], dx = r[0] - q[0], dy = r[1] - q[1], L2 = dx * dx + dy * dy || 1, t = Math.max(0, Math.min(1, ((p.x - q[0]) * dx + (p.y - q[1]) * dy) / L2));
      const d = Math.hypot(q[0] + t * dx - p.x, q[1] + t * dy - p.y);
      if (!best || d < best.d) best = {d, pi, ri, vi};
    })));
    if (!best) return;
    change(d => { const t = mut(d, id); const ring = best.ri ? t.polygons[best.pi].holes[best.ri - 1] : t.polygons[best.pi].outer; ring.splice(best.vi + 1, 0, P(p.x, p.y)); }, id);
  }
  function delVertex(id, pi, ri, vi) {
    const a = doc.anns.find(x => x.id === id), ring = ri ? a.polygons[pi].holes[ri - 1] : a.polygons[pi].outer;
    if (ring.length <= 3) { if (ri) change(d => { const t = mut(d, id); t.polygons[pi].holes.splice(ri - 1, 1); if (!t.polygons[pi].holes.length) delete t.polygons[pi].holes; }, id); return; }   // buraco com 3 pontos: sai o buraco
    change(d => { const t = mut(d, id); (ri ? t.polygons[pi].holes[ri - 1] : t.polygons[pi].outer).splice(vi, 1); }, id);
  }

  // ── pontos-chave: os nomes vêm das outras anotações da mesma classe nesta imagem (ou p1, p2, …) ──
  function kpTemplate(cid, except) {
    let best = [];
    for (const a of doc.anns) if (a.type === 'keypoints' && a.class?.id === cid && a.id !== except && a.keypoints.length > best.length) best = a.keypoints.map(p => p.name);
    return best;
  }
  function kpClick(p) {
    if (activeClass === null) return noClass();
    const x = r2(clampX(p.x)), y = r2(clampY(p.y));
    let a = sel.size === 1 && doc.anns.find(q => q.id === selId && q.type === 'keypoints');
    if (!a) {
      const id = uid8(), names = kpTemplate(activeClass);
      const kps = names.length ? names.map((n, i) => (i ? {name: n, x: null, y: null, v: 0} : {name: n, x, y, v: 2})) : [{name: 'p1', x, y, v: 2}];
      kpNext = null;
      return change(d => d.anns.push({id, type: 'keypoints', class: {id: activeClass}, keypoints: kps}), id);
    }
    const i = kpNext != null ? kpNext : a.keypoints.findIndex(q => q.v === 0);
    kpNext = null;
    change(d => {
      const t = mut(d, a.id);
      if (i >= 0 && i < t.keypoints.length) t.keypoints[i] = {...t.keypoints[i], x, y, v: t.keypoints[i].v || 2};
      else if (t.keypoints.length < 500) { let k = t.keypoints.length + 1; while (t.keypoints.some(q => q.name === 'p' + k)) k++; t.keypoints.push({name: 'p' + k, x, y, v: 2}); }
    }, a.id);
  }

  // ── pincel e borracha (máscaras de instância ou mapa semântico) ──
  function semVal(labels, cid) {
    for (const k in labels) if (k !== '0' && labels[k] === cid) return +k;
    for (let v = 1; v <= 255; v++) if (!(String(v) in labels)) return v;
    return 0;
  }
  function strokeStart(p, erase) {
    const W = K.W, H = K.H, rad = view.brush / K.stage.scaleX();
    if (view.target === 'sem') {
      const s = doc.anns.find(a => a.type === 'semantic');
      if (s && !s._r) return msg(`<div class="alert alert-warning py-1 small">${s._err ? 'Não foi possível ler a máscara semântica: ' + esc(s._err) : 'A máscara semântica ainda está a carregar.'}</div>`);
      if (!erase && activeClass === null) return noClass();
      const labels = Object.assign({0: null}, s?.labels || {}), v = erase ? 0 : semVal(labels, activeClass);
      if (!erase && !v) return msg('<div class="alert alert-warning py-1 small">O mapa semântico já tem 255 etiquetas.</div>');
      if (v) labels[v] = activeClass;
      const ann = s || {id: uid8(), type: 'semantic', labels, mask: {pending: 0}};
      live = {id: ann.id, ann: s ? Object.assign(cloneAnn(s), {labels}) : ann, isNew: !s, sem: true, r: s ? s._r.fork() : new RA.Raster(W, H), v, rad, last: [p.x, p.y]};
    } else {
      let a = sel.size === 1 && doc.anns.find(q => q.id === selId && q.type === 'mask');
      if (!a && erase) { const id = pickMask(p.x, p.y); a = id && doc.anns.find(q => q.id === id); }
      if (a && !a._r) return msg('<div class="alert alert-warning py-1 small">A máscara ainda está a carregar.</div>');
      if (!a && erase) return;
      if (!a && activeClass === null) return noClass();
      const ann = a || {id: uid8(), type: 'mask', class: {id: activeClass}, mask: {pending: 0}};
      live = {id: ann.id, ann, isNew: !a, sem: false, r: a ? a._r.fork() : new RA.Raster(W, H), v: erase ? 0 : 1, rad, last: [p.x, p.y]};
    }
    live.r.stroke(p.x, p.y, p.x, p.y, live.rad, live.v);
    syncNodes();
    redrawLive();
  }
  function strokeMove(p) {
    live.r.stroke(live.last[0], live.last[1], p.x, p.y, live.rad, live.v);
    live.last = [p.x, p.y];
    redrawLive();
  }
  function redrawLive() {
    if (K.lRaf) return;
    K.lRaf = requestAnimationFrame(() => { if (!K) return; K.lRaf = 0; K.L.mask.batchDraw(); K.L.sem.batchDraw(); K.ui.batchDraw(); });
  }
  function strokeEnd() {
    const L = live;
    live = null;
    const R = L.r.prune().seal(), empty = !R.tiles.size;
    if (L.sem) {
      const vals = R.values(), labels = {0: null};
      for (const v of vals) if (L.ann.labels[v] != null) labels[v] = L.ann.labels[v];
      if (empty) { if (L.isNew) { syncNodes(); return; } return change(d => { d.anns = d.anns.filter(a => a.id !== L.id); }, null); }
      if (L.isNew) return change(d => d.anns.push(Object.assign(L.ann, {labels, mask: {pending: R.id}, _r: R})), selId);
      return change(d => { const t = mut(d, L.id); t._r = R; t.labels = labels; t.mask = {pending: R.id}; }, selId);
    }
    if (empty) { if (L.isNew) { syncNodes(); return; } return change(d => { d.anns = d.anns.filter(a => a.id !== L.id); }, null); }
    const bb = R.bounds();
    if (L.isNew) return change(d => d.anns.push(Object.assign(L.ann, {mask: {pending: R.id}, bbox: rnd(bb), _r: R})), L.id);
    change(d => { const t = mut(d, L.id); t._r = R; t.mask = {pending: R.id}; t.bbox = rnd(bb); }, L.id);
  }

  // ── unir e separar ──
  function unite() {
    const items = [...sel].map(id => doc.anns.find(a => a.id === id)).filter(a => a && ['mask', 'polygon'].includes(a.type));
    if (items.length < 2) return flash('Unir: selecciona (Shift+clique) duas ou mais máscaras ou polígonos.');
    if (items.some(a => a.type === 'mask' && !a._r)) return flash('Há máscaras ainda a carregar.');
    const prim = items.find(a => a.id === selId) || items[0];
    if (items.every(a => a.type === 'polygon')) {
      return change(d => { const t = mut(d, prim.id); t.polygons = items.flatMap(a => (a.id === prim.id ? t.polygons : a.polygons)); d.anns = d.anns.filter(a => a.id === prim.id || !sel.has(a.id) || !items.includes(a)); }, prim.id);
    }
    const tgt = prim.type === 'mask' ? prim : items.find(a => a.type === 'mask');
    let R = tgt._r.fork();
    for (const a of items) {
      if (a === tgt) continue;
      if (a.type === 'mask') a._r.runs((y, x0, x1) => R.span(y, x0, x1, 1), true); else R.fill(a.polygons, 1);
    }
    R = R.seal();
    const gone = new Set(items.filter(a => a !== tgt).map(a => a.id));
    change(d => { const t = mut(d, tgt.id); t._r = R; t.mask = {pending: R.id}; t.bbox = rnd(R.bounds()); d.anns = d.anns.filter(a => !gone.has(a.id)); }, tgt.id);
  }
  function separate() {
    const a = sel.size === 1 && doc.anns.find(x => x.id === selId);
    if (!a || !['mask', 'polygon'].includes(a.type)) return flash('Separar: selecciona uma máscara (regiões ligadas) ou um polígono com várias partes.');
    if (a.type === 'polygon') {
      if (a.polygons.length < 2) return flash('O polígono só tem uma parte.');
      const ids = a.polygons.slice(1).map(() => uid8());
      return change(d => { const t = mut(d, a.id); const rest = t.polygons.slice(1); t.polygons = [t.polygons[0]]; rest.forEach((p, i) => d.anns.push({...strip(cloneAnn(t)), id: ids[i], polygons: [p]})); }, a.id);
    }
    if (!a._r) return flash('A máscara ainda está a carregar.');
    const comps = a._r.components();
    if (comps.length < 2) return flash('A máscara já é uma só região.');
    change(d => {
      const t = mut(d, a.id);
      t._r = comps[0]; t.mask = {pending: comps[0].id}; t.bbox = rnd(comps[0].bounds());
      comps.slice(1).forEach(R => d.anns.push(Object.assign(strip(cloneAnn(t)), {id: uid8(), mask: {pending: R.id}, bbox: rnd(R.bounds()), _r: R})));
    }, a.id);
  }
  function toMask() {
    const a = sel.size === 1 && doc.anns.find(x => x.id === selId && x.type === 'polygon');
    if (!a) return;
    const R = new RA.Raster(K.W, K.H); R.fill(a.polygons, 1); R.seal();
    if (!R.tiles.size) return flash('O polígono não cobre nenhum píxel.');
    const id = uid8();
    change(d => { d.anns = d.anns.filter(x => x.id !== a.id); d.anns.push(Object.assign(strip(cloneAnn(a)), {id, type: 'mask', mask: {pending: R.id}, bbox: rnd(R.bounds()), _r: R})); delete d.anns[d.anns.length - 1].polygons; }, id);
  }
  function flash(t) { msg(`<div class="alert alert-warning py-1 small">${esc(t)}</div>`); clearTimeout(flash.t); flash.t = setTimeout(() => msg(''), 3000); }

  // ── alterações, undo/redo, gravação ──
  function change(fn, selNew) {
    if (!can('annotate')) return;
    undo.push(snap(doc)); if (undo.length > HIST_MAX) undo.shift();
    redo = [];
    doc = snap(doc);
    fn(doc);
    if (selNew !== undefined) setSel(selNew);
    afterChange();
  }
  function afterChange() {
    for (const id of [...sel]) if (!doc.anns.some(a => a.id === id)) sel.delete(id);
    if (selId && !sel.has(selId)) selId = [...sel].pop() || null;
    syncNodes(); drawRight(); drawTb();
    const d = diff();
    status = d.n ? 'dirty' : 'saved';
    saveLocal();
    setSave();
    clearTimeout(timer);
    if (d.n && !conflict) timer = setTimeout(save, SAVE_MS);
  }
  function doUndo() { if (!undo.length) return; redo.push(snap(doc)); doc = undo.pop(); cancelDraft(); afterChange(); }
  function doRedo() { if (!redo.length) return; undo.push(snap(doc)); doc = redo.pop(); cancelDraft(); afterChange(); }
  function diff() {   // o que mudou em relação ao último estado do servidor (por referência; texto só quando o objecto é outro)
    const S = new Map(server.anns.map(a => [a.id, a])), up = [], rm = [];
    const D = new Set();
    for (const a of doc.anns) {
      D.add(a.id);
      const o = S.get(a.id);
      if (!o) up.push({a});
      else if (a !== o && sig(a) !== sig(o)) up.push({a, rev: o.revision + 1});
    }
    for (const o of server.anns) if (!D.has(o.id)) rm.push({id: o.id, revision: o.revision});
    const cov = doc.cov !== server.cov && doc.cov ? {status: doc.cov} : null;
    return {up, rm, cov, n: up.length + rm.length + (cov ? 1 : 0)};
  }
  async function payload(a, rev) {
    const x = strip(a);
    if (a._r && a.mask?.pending !== undefined) {
      const size = [K.H, K.W];
      if (a.type === 'semantic') x.mask = {encoding: 'png', size, data: RA.b64(await RA.encodePNG(a._r))};
      else { x.mask = {encoding: 'rle', size, counts: a._r.toRLE()}; const bb = a._r.bounds(); if (bb) x.bbox = rnd(bb); }
    }
    if (rev) x.revision = rev;
    return x;
  }
  async function save(force) {
    clearTimeout(timer);
    if (!img || saving) return saving;
    const d = diff();
    if (!d.n) { status = 'saved'; setSave(); return; }
    const my = img, sent = snap(doc), sentById = new Map(sent.anns.map(a => [a.id, a]));
    status = 'saving'; setSave();
    saving = (async () => {
      let r;
      try {
        const upsert = [];
        for (const u of d.up) upsert.push(await payload(u.a, u.rev));
        r = await A.api('as_save', {version_id: my.dataset.version_id, sha256: my.image.sha256, base: my.state, width: my.image.width, height: my.image.height,
                                    upsert, remove: d.rm, coverage: d.cov, force: !!force});
      } catch (e) { if (img === my) { status = 'error'; setSave(e.message); writeLocal(); } return; }
      if (img !== my) return;
      if (r.ok === false && r.conflict) { conflict = r; status = 'conflict'; setSave(r.message); drawRight(); return; }
      // o servidor é a verdade; as máscaras enviadas ficam (não se voltam a descarregar)
      const prev = new Map(server.anns.map(a => [a.id, a]));
      for (const s of r.annotations) {
        const mine = sentById.get(s.id), old = prev.get(s.id);
        if (mine?._r && (mine.mask?.pending !== undefined || JSON.stringify(mine.mask) === JSON.stringify(s.mask))) { s._r = mine._r; s._r.base = true; }
        else if (old?._r && JSON.stringify(old.mask) === JSON.stringify(s.mask)) s._r = old._r;
      }
      Object.assign(img, {state: r.state, coverage: r.coverage, editors: r.editors, annotations: r.annotations, workflow: r.workflow});
      wfQueue(); wfBar();   // gravar pode mudar o estado na tarefa (começar, reclamar a imagem, reabrir uma devolvida/aprovada)
      const byId = new Map(r.annotations.map(a => [a.id, a])), docIds = new Set(doc.anns.map(a => a.id));
      server = {anns: r.annotations, cov: r.coverage?.status || null};
      // o que não mudou durante a gravação passa a ser o objecto do servidor; o que mudou fica, com a revisão nova
      doc = {anns: doc.anns.map(a => { const s = byId.get(a.id); if (!s) return a; if (sentById.get(a.id) === a) return s; const c = cloneAnn(a); c.revision = s.revision; return c; })
                 .concat(r.annotations.filter(s => !docIds.has(s.id) && !sentById.has(s.id))),   // de outras pessoas (gravação «por cima»)
             cov: doc.cov === sent.cov ? server.cov : doc.cov};
      conflict = null;
      const it = Q?.items[cur];
      if (it?.sha256 === my.image.sha256 && it.ann) { it.ann.cov = server.cov || (server.anns.length ? 'partial' : 'unlabeled'); it.ann.n = server.anns.length; drawQueue(); }
      loadRasters(gen, r.annotations);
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
  // cópia local: as anotações iguais às do servidor vão só pelo id; as máscaras editadas em pares valor/comprimento por tile
  const LOCALC = new WeakMap();
  function saveLocal() { clearTimeout(lsT); lsT = setTimeout(writeLocal, 0); }
  function writeLocal() {
    clearTimeout(lsT);
    if (!img || !doc || !server) return;
    let key;
    try { key = lsKey(); } catch (e) { return; }
    const d = diff();
    if (!d.n) { try { localStorage.removeItem(key); } catch (e) {} return; }
    const S = new Map(server.anns.map(a => [a.id, a]));
    const enc = withMasks => doc.anns.map(a => {
      const o = S.get(a.id);
      if (o && (a === o || sig(a) === sig(o))) return {id: a.id, same: true};
      const x = strip(a);
      x.id = a.id; if (a.revision) x.revision = a.revision;
      if (a._r && a.mask?.pending !== undefined && withMasks) { let L = LOCALC.get(a._r); if (!L) { L = a._r.toLocal(); LOCALC.set(a._r, L); } x._local = L; }
      return x;
    });
    try { localStorage.setItem(key, JSON.stringify({base: img.state, doc: {anns: enc(true), cov: doc.cov}, at: new Date().toISOString()})); }
    catch (e) { try { localStorage.setItem(key, JSON.stringify({base: img.state, doc: {anns: enc(false), cov: doc.cov}, partial: true, at: new Date().toISOString()})); } catch (e2) {} }
  }
  // trabalho não guardado (cópia local) de uma sessão anterior
  function recover() {
    let L = null;
    try { L = JSON.parse(localStorage.getItem(lsKey()) || 'null'); } catch (e) {}
    if (!L || !L.doc) return;
    const S = new Map(server.anns.map(a => [a.id, a]));
    const anns = L.doc.anns.map(x => {
      if (x.same) return S.get(x.id) || null;
      const a = Object.assign({}, x);
      delete a._local;
      if (x._local) { a._r = RA.Raster.fromLocal(x._local); a.mask = {pending: a._r.id}; }
      else if (a.mask?.pending !== undefined) return null;   // máscara editada que não coube na cópia local
      return a;
    }).filter(Boolean);
    const same = anns.length === server.anns.length && anns.every(a => S.get(a.id) === a) && (L.doc.cov || null) === server.cov;
    if (same) { localStorage.removeItem(lsKey()); return; }
    const when = new Date(L.at).toLocaleString();
    msg(`<div class="alert alert-warning py-2 small d-flex flex-wrap gap-2 align-items-center" id="asRec"><i class="bi bi-life-preserver"></i> Há alterações desta imagem não guardadas (${esc(when)})${L.base !== img.state ? ' — <b>a imagem mudou no servidor entretanto</b>: ao gravar verás o conflito' : ''}${L.partial ? ' — <b>sem as máscaras editadas</b> (não couberam no browser)' : ''}.
      <button class="btn btn-sm btn-warning" data-rec="1">Recuperar</button><button class="btn btn-sm btn-outline-secondary" data-rec="0">Descartar</button></div>`);
    el.querySelector('#asRec').onclick = ev => {
      const b = ev.target.closest('[data-rec]');
      if (!b) return;
      msg('');
      if (b.dataset.rec === '1') { undo.push(snap(doc)); doc = {anns, cov: L.doc.cov || null}; if (L.base !== img.state) img.state = L.base; afterChange(); }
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
    const ed = can('annotate'), n = Q.items.length, dis = ed ? '' : 'disabled';
    const tb1 = (t, ic, tt) => `<button class="btn btn-outline-secondary ${tool === t ? 'active' : ''}" data-tool="${t}" ${t === 'pan' ? '' : dis} title="${tt}"><i class="bi ${ic}"></i></button>`;
    tb.innerHTML = `<div class="btn-group btn-group-sm">
        <button class="btn btn-outline-secondary" data-nav="-1" ${cur ? '' : 'disabled'} title="anterior (A / PageUp)"><i class="bi bi-chevron-left"></i></button>
        <span class="btn btn-outline-secondary disabled">${cur + 1} / ${Q.total ?? n}</span>
        <button class="btn btn-outline-secondary" data-nav="1" ${cur < (Q.total ?? n) - 1 ? '' : 'disabled'} title="seguinte (D / PageDown)"><i class="bi bi-chevron-right"></i></button></div>
      <div class="btn-group btn-group-sm ms-1">
        ${tb1('select', 'bi-cursor', 'seleccionar e editar: mover, redimensionar, rodar, vértices (V)')}${tb1('box', 'bi-bounding-box-circles', 'caixa (B)')}${tb1('obox', 'bi-aspect-ratio', 'caixa orientada (O): desenha e roda com a pega')}
        ${tb1('poly', 'bi-pentagon', 'polígono (P): clica os vértices; Enter, duplo clique ou o 1.º ponto fecham')}${tb1('hole', 'bi-circle-square', 'buraco no polígono seleccionado (Shift+P)')}
        ${tb1('kp', 'bi-record-circle', 'pontos-chave (K): clica cada ponto; Enter termina')}${tb1('gd', 'bi-binoculars', 'Grounding DINO (G): descreve em texto o que procurar → caixas propostas por validar')}${tb1('sam', 'bi-stars', 'SAM 3: segmentação assistida (S): cliques, caixa, texto ou exemplos; o resultado é uma proposta por validar')}${tb1('brush', 'bi-brush', 'pincel (R; Shift = apagar)')}${tb1('erase', 'bi-eraser', 'borracha (X)')}${tb1('pan', 'bi-hand-index', 'mão (H; ou espaço + arrastar)')}</div>
      <button class="btn btn-sm btn-outline-primary ms-1 ${tool === 'dt' ? 'active' : ''}" data-tool="dt" ${dis} title="correr um modelo guardado nesta imagem ou em várias (I): as caixas entram como propostas por validar"><i class="bi bi-magic"></i> Anotar com modelo</button>
      ${tool === 'brush' || tool === 'erase' ? `<div class="btn-group btn-group-sm ms-1"><button class="btn btn-outline-secondary ${view.target === 'mask' ? 'active' : ''}" data-target="mask" title="pintar máscaras de instância (M alterna)">instância</button>
        <button class="btn btn-outline-secondary ${view.target === 'sem' ? 'active' : ''}" data-target="sem" title="pintar o mapa semântico (M alterna)">semântica</button></div>
        <span class="small ms-1" title="tamanho do pincel no ecrã ([ e ])"><i class="bi bi-circle"></i> <span id="asBrush">${view.brush}</span> px</span>` : ''}
      <div class="btn-group btn-group-sm ms-1">
        <button class="btn btn-outline-secondary" data-z="out" title="afastar (-)"><i class="bi bi-zoom-out"></i></button>
        <button class="btn btn-outline-secondary" data-z="fit" title="ajustar (F)" id="asZoom">${K ? Math.round(K.stage.scaleX() * 100) : 100}%</button>
        <button class="btn btn-outline-secondary" data-z="in" title="aproximar (+)"><i class="bi bi-zoom-in"></i></button>
        <button class="btn btn-outline-secondary" data-z="1" title="100% (0)">1:1</button></div>
      <div class="btn-group btn-group-sm ms-1">
        <button class="btn btn-outline-secondary" data-act="undo" ${undo.length ? '' : 'disabled'} title="desfazer (Ctrl+Z)"><i class="bi bi-arrow-counterclockwise"></i></button>
        <button class="btn btn-outline-secondary" data-act="redo" ${redo.length ? '' : 'disabled'} title="refazer (Ctrl+Y / Ctrl+Shift+Z)"><i class="bi bi-arrow-clockwise"></i></button></div>
      <button class="btn btn-sm btn-outline-secondary ms-1" data-act="save" title="gravar já (Ctrl+S)"><i class="bi bi-save"></i></button>
      <button class="btn btn-sm btn-outline-secondary" data-act="hist" title="histórico"><i class="bi bi-clock-history"></i></button>
      <button class="btn btn-sm btn-outline-secondary" data-act="help" title="atalhos (?)"><i class="bi bi-keyboard"></i></button>
      <span class="ai-meta ms-1 text-truncate" style="max-width:260px" title="${esc(img.image.name)}">${esc(img.image.name)} · ${img.image.width}×${img.image.height}${img.image.dims_from === 'original' ? ' (lidas do original)' : ''}</span>`;
  }
  function drawEditors() {
    const b = el?.querySelector('#asEd');
    if (!b || !img) return;
    b.innerHTML = img.editors?.length ? `<div class="alert alert-info py-1 px-2 small mb-1"><i class="bi bi-people"></i> Também a editar: ${img.editors.map(x => esc(x.name)).join(', ')} — as gravações não se sobrescrevem (avisamos se houver conflito).</div>` : '';
  }
  function drawRight() {
    const R = el?.querySelector('#asR');
    if (!R || !img) return;
    const ed = can('annotate'), s = sel.size === 1 ? doc.anns.find(a => a.id === selId) : null, cls = classes();
    const imgCls = new Set(doc.anns.filter(a => a.type === 'classification').map(a => a.class?.id));
    const objs = doc.anns.filter(isObj), cnt = {};
    objs.forEach(a => { const L = layerOf(a); if (L) cnt[L] = (cnt[L] || 0) + 1; });
    const selCls = s && cls.find(c => c.id === s.class?.id), multi = sel.size > 1;
    const lst = objs.filter(a => !srcHidden(a)).slice(0, 400);
    R.innerHTML = `<div id="asEd"></div>
      ${conflict ? `<div class="alert alert-danger py-2 small"><b>Conflito:</b> ${esc(conflict.message)}.<div class="d-flex flex-wrap gap-1 mt-1">
          <button class="btn btn-sm btn-outline-danger" data-cf="reload">Recarregar (descarta as minhas)</button>
          <button class="btn btn-sm btn-danger" data-cf="force">Gravar as minhas por cima</button></div>
          <div class="ai-meta mt-1">«Por cima» mantém o que a outra pessoa acrescentou; só as anotações que tu mudaste ficam com a tua versão.</div></div>` : ''}
      ${ed ? '' : '<div class="alert alert-secondary py-1 small">Só consulta: o teu papel não permite anotar neste projecto.</div>'}
      <h6>Estado da imagem</h6>
      <div class="btn-group btn-group-sm w-100" role="group">
        ${['partial', 'complete', 'empty'].map(st => `<button class="btn btn-outline-${st === 'empty' ? 'info' : st === 'complete' ? 'success' : 'warning'} ${doc.cov === st ? 'active' : ''}" data-cov="${st}" ${ed ? '' : 'disabled'}
          title="${st === 'empty' ? 'sem objectos de nenhuma classe (E)' : st === 'complete' ? 'todos os objectos anotados (C)' : 'faltam objectos'}">${st === 'empty' ? 'Sem objectos' : st === 'complete' ? 'Completa' : 'Parcial'}</button>`).join('')}</div>
      <div class="ai-meta mt-1">${doc.cov ? esc(COV[doc.cov]) : 'Sem estado: conta como «não anotada» (nunca como «sem objectos»).'}</div>
      <h6>Camadas</h6>
      ${LAYERS.map(([k, l, ic]) => `<div class="ai-as-lay"><input class="form-check-input mt-0" type="checkbox" data-layer="${k}" ${view.layers[k] ? 'checked' : ''} title="mostrar/esconder">
        <i class="bi ${ic}"></i><span class="flex-grow-1">${l} <span class="ai-meta">${cnt[k] || 0}</span></span>
        ${k === 'mask' || k === 'sem' ? `<input type="range" min="0.1" max="1" step="0.05" value="${view.opacity[k]}" data-opacity="${k}" title="opacidade">` : ''}</div>`).join('')}
      <div class="ai-as-lay small"><span class="ai-meta" title="separa as propostas automáticas (por validar) das anotações humanas e validadas">origem</span><select class="form-select form-select-sm py-0" style="width:auto" data-src="1">${[['all', 'todas'], ['human', 'humanas / validadas'], ['auto', 'propostas automáticas']].map(([v, l]) => `<option value="${v}" ${view.src === v ? 'selected' : ''}>${l}</option>`).join('')}</select></div>
      <div class="ai-as-lay small"><span class="ai-meta">nomes</span><select class="form-select form-select-sm py-0" style="width:auto" data-labels="1">${[['auto', `automático (até ${LABELS_AUTO})`], ['on', 'sempre'], ['off', 'nunca']].map(([v, l]) => `<option value="${v}" ${view.labels === v ? 'selected' : ''}>${l}</option>`).join('')}</select></div>
      <h6>Classes <span class="ai-meta">(a activa desenha)</span></h6>
      ${cls.length ? cls.map((c, i) => `<div class="ai-as-cls${c.id === activeClass ? ' on' : ''}" data-cls="${c.id}"><span class="sw" style="background:${esc(clsColor(c.id))}"></span>${esc(c.name)}${i < 9 ? `<kbd>${i + 1}</kbd>` : ''}</div>`).join('') : '<div class="ai-meta">A ontologia não tem classes.</div>'}
      <h6>Classificação da imagem</h6>
      <div>${cls.map(c => `<label class="form-check form-check-inline small me-2"><input class="form-check-input" type="checkbox" data-icls="${c.id}" ${imgCls.has(c.id) ? 'checked' : ''} ${ed ? '' : 'disabled'}><span class="form-check-label">${esc(c.name)}</span></label>`).join('')}</div>
      ${multi ? `<h6>${sel.size} seleccionadas</h6><div class="border rounded p-2 d-flex flex-wrap gap-1">
          ${ed ? `<button class="btn btn-sm btn-outline-primary" data-act="unite" title="U"><i class="bi bi-union"></i> Unir</button>
          <select class="form-select form-select-sm w-auto" data-sel="classall"><option value="">classe…</option>${cls.map(c => `<option value="${c.id}">${esc(c.name)}</option>`).join('')}</select>
          <button class="btn btn-sm btn-outline-danger" data-act="del"><i class="bi bi-trash"></i> Retirar</button>` : ''}</div>` : ''}
      ${s ? selPanel(s, selCls, ed) : ''}
      <h6>Anotações (${objs.length})</h6>
      ${lst.map(a => `<div class="ai-as-ann${sel.has(a.id) ? ' on' : ''}" data-ann="${esc(a.id)}"><span class="ai-as-cls p-0"><span class="sw" style="background:${esc(a.type === 'semantic' ? '#888' : clsColor(a.class?.id ?? -1))}"></span></span>
        <span class="text-truncate">${esc(a.type === 'semantic' ? 'mapa semântico' : clsName(a.class?.id))} <span class="ai-meta">${esc(a.type)}${a.origin === 'model' ? ' · modelo' : ''}${a.status && a.status !== 'pending' ? ' · ' + esc(a.status) : ''}${a.revision ? '' : ' · nova'}${a._err ? ' · erro' : (['mask', 'semantic'].includes(a.type) && !a._r ? ' · a carregar' : '')}</span></span></div>`).join('')
        || '<div class="ai-meta">Nenhuma. Escolhe uma ferramenta (B, O, P, K, R) e desenha sobre a imagem.</div>'}
      ${objs.length > lst.length ? `<div class="ai-meta">… e mais ${objs.length - lst.length} (selecciona-as na imagem)</div>` : ''}`;
    drawEditors();
  }
  function selPanel(s, selCls, ed) {
    const cls = classes(), area = s.type === 'mask' && s._r ? s._r.area() : null;
    let geo = '';
    if (s.bbox && s.type === 'bbox') geo = `${Math.round(s.bbox.x)}, ${Math.round(s.bbox.y)} · ${Math.round(s.bbox.w)}×${Math.round(s.bbox.h)} px`;
    else if (s.obbox) geo = `centro ${Math.round(s.obbox.cx)}, ${Math.round(s.obbox.cy)} · ${Math.round(s.obbox.w)}×${Math.round(s.obbox.h)} px · ${s.obbox.angle}°`;
    else if (s.polygons) geo = `${s.polygons.length} parte(s) · ${s.polygons.reduce((n, p) => n + p.outer.length + (p.holes || []).reduce((m, h) => m + h.length, 0), 0)} vértices · ${s.polygons.reduce((n, p) => n + (p.holes || []).length, 0)} buraco(s)`;
    else if (area !== null) geo = `${area.toLocaleString()} píxeis${s.bbox ? ` · ${Math.round(s.bbox.w)}×${Math.round(s.bbox.h)}` : ''}`;
    const kps = s.type === 'keypoints' ? `<table class="table table-sm small mb-1 mt-1"><tbody>${s.keypoints.map((p, i) => `<tr${kpNext === i ? ' class="table-warning"' : ''}>
        <td><input class="form-control form-control-sm py-0" value="${esc(p.name)}" data-kpname="${i}" ${ed ? '' : 'disabled'}></td>
        <td><select class="form-select form-select-sm py-0" data-kpv="${i}" ${ed ? '' : 'disabled'}>${[[2, 'visível'], [1, 'oculto'], [0, 'não marcado']].map(([v, l]) => `<option value="${v}" ${p.v === v ? 'selected' : ''}>${l}</option>`).join('')}</select></td>
        <td>${ed ? `<button class="btn btn-sm btn-link p-0" data-kpput="${i}" title="o próximo clique (ferramenta K) põe este ponto"><i class="bi bi-crosshair"></i></button>` : ''}</td></tr>`).join('')}</tbody></table>
        ${ed ? '<button class="btn btn-sm btn-outline-secondary" data-act="kpadd"><i class="bi bi-plus"></i> ponto</button>' : ''}` : '';
    const sem = s.type === 'semantic' ? `<div class="mt-1">${Object.entries(s.labels || {}).filter(([v, c]) => c != null).map(([v, c]) => `<div class="ai-as-cls"><span class="sw" style="background:${esc(clsColor(c))}"></span>${esc(clsName(c))} <span class="ai-meta">valor ${esc(v)}</span></div>`).join('') || '<span class="ai-meta">sem etiquetas</span>'}
        <div class="ai-meta">Pincel (R) com «semântica»: pinta a classe activa; borracha (X) volta a «sem etiqueta».</div></div>` : '';
    return `<h6>Anotação seleccionada</h6>
      <div class="border rounded p-2"><div class="mb-1"><b>${esc(s.type)}</b> <span class="ai-meta">${esc(geo)}</span></div>
        ${s.type === 'semantic' ? '' : `<select class="form-select form-select-sm" data-sel="class" ${ed ? '' : 'disabled'}>${cls.map(c => `<option value="${c.id}" ${c.id === s.class?.id ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select>`}
        ${(selCls?.attributes || []).map(at => attrInput(at, s.attributes?.[at.name], ed)).join('')}
        ${kps}${sem}
        ${s._err ? `<div class="text-danger small mt-1">${esc(s._err)}</div>` : ''}
        ${s.origin === 'model' ? `<div class="ai-meta mt-1">Proposta de ${esc(s.model?.name || 'modelo')}${s.confidence != null ? ' (' + Math.round(s.confidence * 100) + '%)' : ''}: ao alterar passa a humana (corrigida).</div>` : ''}
        ${s.type === 'polygon' && ed ? `<div class="ai-meta mt-1">Arrasta os vértices; duplo clique numa aresta acrescenta um; Alt+clique num vértice retira-o.</div>
          <div class="d-flex flex-wrap gap-1 mt-1"><button class="btn btn-sm btn-outline-secondary" data-tool="hole"><i class="bi bi-circle-square"></i> Buraco</button>
          <button class="btn btn-sm btn-outline-secondary" data-act="tomask"><i class="bi bi-brush"></i> Converter em máscara</button>
          ${s.polygons.length > 1 ? '<button class="btn btn-sm btn-outline-secondary" data-act="separate"><i class="bi bi-scissors"></i> Separar partes</button>' : ''}</div>` : ''}
        ${s.type === 'mask' && ed ? `<div class="ai-meta mt-1">Pincel (R) acrescenta a esta máscara; borracha (X) apaga. Shift+clique noutra máscara e Unir (U) junta-as.</div>
          <button class="btn btn-sm btn-outline-secondary mt-1" data-act="separate" title="Shift+U"><i class="bi bi-scissors"></i> Separar regiões</button>` : ''}
        ${ed ? '<button class="btn btn-sm btn-outline-danger mt-2 d-block" data-act="del"><i class="bi bi-trash"></i> Retirar (Del)</button>' : ''}</div>`;
  }
  function attrInput(at, v, ed) {
    const dis = ed ? '' : 'disabled', id = `data-attr="${esc(at.name)}" data-atype="${esc(at.type)}"`;
    const lab = `<label class="form-label small mb-0 mt-1">${esc(at.name)}${at.required ? ' *' : ''}</label>`;
    if (at.type === 'bool') return `<label class="form-check mt-1"><input class="form-check-input" type="checkbox" ${id} ${v ? 'checked' : ''} ${dis}><span class="form-check-label small">${esc(at.name)}</span></label>`;
    if (at.type === 'enum') return lab + `<select class="form-select form-select-sm" ${id} ${dis}><option value="">—</option>${(at.values || []).map(x => `<option ${x === v ? 'selected' : ''}>${esc(x)}</option>`).join('')}</select>`;
    return lab + `<input class="form-control form-control-sm" ${id} ${at.type === 'int' || at.type === 'float' ? `type="number" step="${at.type === 'int' ? 1 : 'any'}"` : ''} value="${esc(v ?? '')}" ${dis}>`;
  }
  function setCov(st, toggle) { if (doc.cov === st && !toggle) return; change(d => { d.cov = d.cov === st && toggle ? null : st; }); }   // os botões alternam; os atalhos fixam
  function setClassOfSel(cid) {
    const ids = [...sel].filter(id => { const a = doc.anns.find(x => x.id === id); return a && a.type !== 'semantic'; });
    if (ids.length) change(d => { for (const id of ids) { const a = mut(d, id); if (a && a.class?.id !== cid) { a.class = {id: cid}; delete a.attributes; } } });
  }
  function del() {
    if (!sel.size || !can('annotate')) return;
    if ([...sel].some(id => doc.anns.find(a => a.id === id)?.type === 'semantic') && !confirm('Retirar o mapa semântico inteiro desta imagem?')) return;
    const gone = new Set(sel);
    change(d => { d.anns = d.anns.filter(a => !gone.has(a.id)); }, null);
  }
  function onTb(ev) {
    const b = ev.target.closest('button');
    if (!b || b.disabled) return;
    if (b.dataset.nav) return go(cur + +b.dataset.nav);
    if (b.dataset.tool) return setTool(b.dataset.tool);
    if (b.dataset.target) { view.target = b.dataset.target; saveView(); return setTool(tool); }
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
      if (cv.dataset.cov === 'empty' && doc.cov !== 'empty' && doc.anns.some(isObj)) {
        if (!confirm('A imagem tem anotações de objectos. Retirá-las e marcar «sem objectos»?')) return;
        return change(d => { d.anns = d.anns.filter(a => !isObj(a)); d.cov = 'empty'; }, null);
      }
      return setCov(cv.dataset.cov, true);
    }
    const c = t.closest('[data-cls]');
    if (c) { activeClass = +c.dataset.cls; if (sel.size) setClassOfSel(activeClass); else drawRight(); return; }
    const a = t.closest('[data-ann]');
    if (a) { select(a.dataset.ann, ev.shiftKey); return; }
    const tl = t.closest('[data-tool]');
    if (tl) return setTool(tl.dataset.tool);
    const kp = t.closest('[data-kpput]');
    if (kp) { kpNext = +kp.dataset.kpput; if (tool !== 'kp') { const k = kpNext; setTool('kp'); kpNext = k; } drawRight(); return; }
    const act = t.closest('[data-act]')?.dataset.act;
    if (act === 'del') del(); else if (act === 'unite') unite(); else if (act === 'separate') separate(); else if (act === 'tomask') toMask();
    else if (act === 'kpadd') { const s = doc.anns.find(x => x.id === selId); let k = s.keypoints.length + 1; while (s.keypoints.some(q => q.name === 'p' + k)) k++; change(d => { mut(d, s.id).keypoints.push({name: 'p' + k, x: null, y: null, v: 0}); }); }
  }
  function onRightInput(ev) {
    const t = ev.target;
    if (t.dataset.opacity) { view.opacity[t.dataset.opacity] = +t.value; saveView(); if (K) { K.L[t.dataset.opacity].opacity(+t.value); K.L[t.dataset.opacity].batchDraw(); } }
  }
  function onRightChange(ev) {
    const t = ev.target;
    if (t.dataset.layer) return setLayer(t.dataset.layer, t.checked);
    if (t.dataset.opacity) return;
    if (t.dataset.labels) { view.labels = t.value; saveView(); return syncNodes(); }
    if (t.dataset.src) { view.src = t.value; saveView(); for (const id of [...sel]) if (srcHidden(doc.anns.find(a => a.id === id) || {})) sel.delete(id); selId = sel.has(selId) ? selId : [...sel].pop() || null; syncNodes(); return drawRight(); }
    if (t.dataset.icls !== undefined) {
      const cid = +t.dataset.icls;
      return change(d => {
        if (t.checked) { if (!d.anns.some(a => a.type === 'classification' && a.class?.id === cid)) d.anns.push({id: uid8(), type: 'classification', class: {id: cid}}); }
        else d.anns = d.anns.filter(a => !(a.type === 'classification' && a.class?.id === cid));
      });
    }
    if (t.dataset.sel === 'class') return setClassOfSel(+t.value);
    if (t.dataset.sel === 'classall') { if (t.value !== '') setClassOfSel(+t.value); return; }
    if (t.dataset.kpname !== undefined) {
      const i = +t.dataset.kpname, v = t.value.trim(), s = doc.anns.find(x => x.id === selId);
      if (!v || v.length > 64 || s.keypoints.some((q, j) => j !== i && q.name === v)) { t.classList.add('is-invalid'); return; }
      return change(d => { const a = mut(d, selId); a.keypoints[i] = {...a.keypoints[i], name: v}; });
    }
    if (t.dataset.kpv !== undefined) {
      const i = +t.dataset.kpv, v = +t.value;
      const s = doc.anns.find(x => x.id === selId);
      if (v > 0 && s.keypoints[i].x == null) { kpNext = i; if (tool !== 'kp') { setTool('kp'); kpNext = i; } drawRight(); return; }   // sem posição: o próximo clique põe-no
      return change(d => { const a = mut(d, selId); a.keypoints[i] = v ? {...a.keypoints[i], v} : {name: a.keypoints[i].name, x: null, y: null, v: 0}; });
    }
    if (t.dataset.attr) {
      const n = t.dataset.attr, ty = t.dataset.atype;
      let v = ty === 'bool' ? t.checked : t.value;
      if ((ty === 'int' || ty === 'float') && v !== '') v = ty === 'int' ? parseInt(v, 10) : parseFloat(v);
      return change(d => {
        const a = mut(d, selId);
        if (!a) return;
        const at = Object.assign({}, a.attributes || {});
        if (v === '' || v === false || (typeof v === 'number' && isNaN(v))) delete at[n]; else at[n] = v;
        if (Object.keys(at).length) a.attributes = at; else delete a.attributes;
      });
    }
  }
  function translateSel(dx, dy) {
    const ids = [...sel].filter(id => ['bbox', 'obbox', 'polygon', 'keypoints'].includes(doc.anns.find(a => a.id === id)?.type));
    if (!ids.length) return false;
    change(d => {
      for (const id of ids) {
        const a = mut(d, id);
        if (a.bbox && a.type === 'bbox') a.bbox = rnd({x: Math.max(0, Math.min(K.W - a.bbox.w, a.bbox.x + dx)), y: Math.max(0, Math.min(K.H - a.bbox.h, a.bbox.y + dy)), w: a.bbox.w, h: a.bbox.h});
        else if (a.obbox) a.obbox = {...a.obbox, cx: r2(clampX(a.obbox.cx + dx)), cy: r2(clampY(a.obbox.cy + dy))};
        else if (a.polygons) a.polygons = a.polygons.map(p => ({outer: p.outer.map(([x, y]) => P(x + dx, y + dy)), ...(p.holes ? {holes: p.holes.map(h => h.map(([x, y]) => P(x + dx, y + dy)))} : {})}));
        else if (a.keypoints) a.keypoints = a.keypoints.map(p => (p.v > 0 ? {...p, x: r2(clampX(p.x + dx)), y: r2(clampY(p.y + dy))} : p));
      }
    });
    return true;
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
    if (tool === 'sam' && AS?.key(ev)) { stop(); return; }
    if (tool === 'gd' && GD?.key(ev)) { stop(); return; }
    if (tool === 'dt' && DT?.key(ev)) { stop(); return; }
    if (k === 's' || k === 'S') { stop(); return setTool('sam'); }
    if (k === 'i' || k === 'I') { stop(); return setTool('dt'); }
    if (k === 'g' || k === 'G') { stop(); return setTool('gd'); }
    if (k === ' ') { stop(); if (K && !K.space) { K.space = true; el.querySelector('#asSt').classList.add('t-pan'); } return; }
    if (k === 'Enter') { if (draft) { stop(); return closePoly(); } if (tool === 'kp') { stop(); finishKp(); } return; }
    if (k === 'Backspace' && draft) { stop(); draft.pts.pop(); if (!draft.pts.length) return cancelDraft(); K.pdraft.points(draft.pts.flat()); K.ui.batchDraw(); return; }
    if (k === 'v' || k === 'V') return setTool('select');
    if (k === 'b' || k === 'B') return setTool('box');
    if (k === 'o' || k === 'O') return setTool('obox');
    if (k === 'P') return setTool('hole');
    if (k === 'p') return setTool('poly');
    if (k === 'k' || k === 'K') return setTool('kp');
    if (k === 'r' || k === 'R') return setTool('brush');
    if (k === 'x' || k === 'X') return setTool('erase');
    if (k === 'm' || k === 'M') { view.target = view.target === 'sem' ? 'mask' : 'sem'; saveView(); return setTool(['brush', 'erase'].includes(tool) ? tool : 'brush'); }
    if (k === '[' || k === ']') { view.brush = Math.max(1, Math.min(400, Math.round(view.brush * (k === ']' ? 1.25 : 0.8)))); saveView(); const b = el.querySelector('#asBrush'); if (b) b.textContent = view.brush; if (K?.cursor.visible()) { K.cursor.radius(view.brush / K.stage.scaleX()); K.ui.batchDraw(); } return; }
    if (k === 'h' || k === 'H') return setTool('pan');
    if (k === 'u') return unite();
    if (k === 'U') return separate();
    if (k === 'f' || k === 'F') return zoomCmd('fit');
    if (k === '0') return zoomCmd('1');
    if (k === '+' || k === '=') return zoomCmd('in');
    if (k === '-') return zoomCmd('out');
    if (k === 'a' || k === 'A' || k === 'PageUp') { stop(); return go(cur - 1); }
    if (k === 'd' || k === 'D' || k === 'PageDown') { stop(); return go(cur + 1); }
    if (k === 'e' || k === 'E') {
      if (!can('annotate') || doc.cov === 'empty') return;
      if (doc.anns.some(isObj)) return el.querySelector('[data-cov="empty"]')?.click();   // pergunta antes de retirar objectos
      return setCov('empty');
    }
    if (k === 'c' || k === 'C') return setCov('complete');
    if (k === 'Delete' || k === 'Backspace') { stop(); return del(); }
    if (k === 'Escape') { if (draft) return cancelDraft(); if (K?.rdraft.visible()) { K.rdraft.visible(false); K.ui.batchDraw(); } if (tool === 'kp') finishKp(); return select(null); }
    if (k === '?') return help();
    if (/^[1-9]$/.test(k)) { const c = classes()[+k - 1]; if (c) { activeClass = c.id; if (sel.size) setClassOfSel(c.id); else drawRight(); } return; }
    if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(k)) {
      stop();
      const st = ev.shiftKey ? 10 : 1;
      const dx = k === 'ArrowLeft' ? -st : k === 'ArrowRight' ? st : 0, dy = k === 'ArrowUp' ? -st : k === 'ArrowDown' ? st : 0;
      if (can('annotate') && sel.size && translateSel(dx, dy)) return;
      if (!sel.size) { if (k === 'ArrowLeft') go(cur - 1); else if (k === 'ArrowRight') go(cur + 1); }
    }
  }
  function finishKp() {   // uma anotação sem nenhum ponto marcado não fica
    const a = doc.anns.find(x => x.id === selId && x.type === 'keypoints');
    if (a && !a.keypoints.some(p => p.v > 0)) change(d => { d.anns = d.anns.filter(x => x.id !== a.id); }, null);
    else select(null);
  }
  function onKeyUp(ev) { if (ev.key === ' ' && K?.space) { K.space = false; el?.querySelector('#asSt')?.classList.toggle('t-pan', tool === 'pan'); } }
  function help() {
    A.modal('Atalhos do Annotation Studio', `<table class="table table-sm small mb-0"><tbody>
      ${[['V', 'seleccionar e editar (mover, redimensionar, rodar, vértices); Shift+clique junta à selecção'], ['B · O', 'caixa · caixa orientada (roda com a pega)'],
         ['P · Shift+P', 'polígono (Enter, duplo clique ou o 1.º ponto fecham; Backspace tira o último) · buraco no polígono seleccionado'],
         ['duplo clique numa aresta · Alt+clique num vértice', 'acrescentar · retirar vértice'], ['K', 'pontos-chave (cada clique marca o ponto seguinte; Enter termina)'],
         ['R · X · M', 'pincel · borracha · alternar instância/semântica (Shift+pincel apaga)'], ['[ · ]', 'pincel menor · maior'],
         ['U · Shift+U', 'unir as seleccionadas · separar regiões/partes'], ['H, espaço + arrastar, botão do meio', 'mover a imagem'], ['roda', 'zoom à volta do cursor'], ['F · 0 · + · −', 'ajustar · 100% · aproximar · afastar'],
         ['1 … 9', 'classe activa (e das seleccionadas)'], ['Del / Backspace', 'retirar as seleccionadas'], ['setas (Shift = 10 px)', 'mover as seleccionadas; sem selecção: imagem anterior/seguinte'],
         ['A / D · PageUp / PageDown', 'imagem anterior / seguinte (grava antes)'], ['Ctrl+Z · Ctrl+Y / Ctrl+Shift+Z', 'desfazer · refazer'], ['Ctrl+S', 'gravar já'],
         ['I', 'anotar com um modelo guardado, nesta imagem ou em várias; Enter aceita as caixas como propostas por validar'],
         ['S', 'SAM 3: segmentação assistida (cliques, caixa, texto, exemplos); Enter aceita como proposta por validar'], ['E · C', 'sem objectos · completa'], ['Esc', 'cancelar / tirar a selecção']].map(([a, b]) => `<tr><td><kbd>${esc(a)}</kbd></td><td>${esc(b)}</td></tr>`).join('')}</tbody></table>`);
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

  // interface para os testes automáticos (tests/aiimage/ui/*.test.js); não altera nada sozinha
  const pub = a => { const x = Object.assign({}, a); if (a._r) x._r = {id: a._r.id, tiles: a._r.tiles.size}; delete x._err; if (a._err) x.err = a._err; return x; };
  const T = {state: () => ({cur, status, tool, selId, sel: [...sel], activeClass, undo: undo.length, redo: redo.length, doc: doc && {anns: doc.anns.map(pub), cov: doc.cov}, server: server && {anns: server.anns.map(pub), cov: server.cov},
                            conflict: !!conflict, W: K?.W, H: K?.H, scale: K?.stage.scaleX(), pos: K && K.stage.position(), sha: img?.image.sha256, editors: img?.editors, view: clone(view),
                            nodes: K?.nodes.size, rebuilt: K?.rebuilt, tiles: K?.tileStats, tileDone: K?.tileDone || 0, drafting: !!draft}),
             raster: id => doc?.anns.find(a => a.id === id)?._r || null, queue: () => (Q?.items || []).map(x => x.sha256),
             stage: () => K?.stage, layers: () => K?.L, toScreen: (x, y) => { const s = K.stage, r = s.container().getBoundingClientRect(); return {x: r.left + s.x() + x * s.scaleX(), y: r.top + s.y() + y * s.scaleY()}; },
             transformer: () => K?.tr, handles: () => K?.handles.getChildren(), flush, idle: () => saving || Promise.resolve()};
  A.register('annotation', {render, destroy, __test: T});
})();
