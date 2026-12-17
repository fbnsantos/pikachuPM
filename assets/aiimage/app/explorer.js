// AI Image → Data Explorer: galeria das imagens de uma colecção ou versão de dataset, com miniaturas e pré-visualizações
// preparadas nos servidores emparelhados (plugin pkmedia.prepare) e servidas pelo PK (api/aiimage_media.php).
// Páginas por cursor com carregamento progressivo (scroll infinito), imagens com loading="lazy" e cache HTTP do browser
// (URLs por conteúdo, imutáveis). Visualizador: miniatura → 1024 px → tiles (imagens grandes) ou WebP/original;
// composição multiespectral, sobreposição das máscaras rasterizadas e metadados.
// Rotas: #/explorer · #/explorer?collection=3 · #/explorer?version=7[&split=train] · #/explorer?pick=1
// Contexto de trabalho (core.js): sem parâmetros abre a versão do contexto; abrir uma versão muda o contexto; o servidor do contexto é o pré-escolhido.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, S = null, io = null, next = null, busy = false, items = [], timer = null, last = null, params = {};
  const VAR = ['thumb', 'preview', 'webp', 'tiles', 'meta', 'msi', 'mask'];
  const ST = {ready: ['success', 'pronto'], queued: ['info text-dark', 'em preparação'], failed: ['danger', 'falhou'], skipped: ['secondary', 'não aplicável'], missing: ['light text-dark border', 'por preparar']};
  const badge = s => { const [c, t] = ST[s] || ['light text-dark border', s]; return `<span class="badge bg-${c}">${t}</span>`; };
  const kb = b => b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
  const qs = () => S.kind === 'version' ? {version_id: S.id} : {collection_id: S.id};

  function css() {
    if (document.getElementById('aiMdCss')) return;
    const s = document.createElement('style');
    s.id = 'aiMdCss';
    s.textContent = `.ai-md-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px}
      .ai-md-card{margin:0;cursor:pointer;border:1px solid var(--bs-border-color);border-radius:6px;overflow:hidden;background:var(--bs-tertiary-bg)}
      .ai-md-card:hover{outline:2px solid var(--bs-primary)}
      .ai-md-thumb{aspect-ratio:1/1;display:flex;align-items:center;justify-content:center;background:#1112;overflow:hidden}
      .ai-md-thumb img{width:100%;height:100%;object-fit:contain}
      .ai-md-ph{font-size:.75rem;text-align:center;color:var(--bs-secondary-color);padding:.5rem}
      .ai-md-cap{font-size:.72rem;padding:2px 6px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
      .ai-md-view{position:relative;background:#111;min-height:200px;display:flex;align-items:center;justify-content:center;overflow:hidden}
      .ai-md-view img.base{max-width:100%;max-height:70vh;display:block;transition:filter .2s}
      .ai-md-view img.lo{filter:blur(6px)}
      .ai-md-view .ovl{position:absolute;pointer-events:none;image-rendering:pixelated}
      .ai-md-view canvas{width:100%;height:70vh;display:block;cursor:grab;touch-action:none}`;
    document.head.appendChild(s);
  }

  function render(container, d, p) {
    css();
    el = container.appendChild(document.createElement('div'));
    el.addEventListener('click', onClick);
    el.addEventListener('change', onChange);
    params = p || {};
    route();
  }
  function destroy() { if (io) io.disconnect(); clearTimeout(timer); io = el = S = null; items = []; }

  async function route() {
    clearTimeout(timer);
    if (io) io.disconnect();
    S = null; items = []; next = null;
    if (params.collection || params.version) {
      S = params.version ? {kind: 'version', id: +params.version, split: params.split || ''} : {kind: 'collection', id: +params.collection};
      return openScope();
    }
    if (!params.pick && A.ctx?.version_id) { S = {kind: 'version', id: A.ctx.version_id, split: ''}; return openScope(); }
    return pick();
  }

  // ── escolher colecção ou versão ──
  async function pick() {
    el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    let ov;
    try { ov = await A.api('ds_overview'); } catch (e) { el.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    const cp = A.ctxInfo?.project;   // só o projecto do contexto
    if (cp) { const ids = new Set((A.ctxInfo.options.datasets || []).map(x => x.id)); ov = Object.assign({}, ov, {datasets: ov.datasets.filter(x => ids.has(x.id)), collections: ov.collections.filter(c => c.project_id === cp.id)}); }
    const mod = m => ov.modalities?.[m] || m;
    el.innerHTML = `<h4><i class="bi bi-grid-3x3-gap"></i> Data Explorer</h4>
      <div class="ai-meta mb-3">Galeria das imagens de uma colecção (originais) ou de uma versão de dataset. As miniaturas, pré-visualizações, tiles, máscaras e metadados
        são preparados nos servidores emparelhados e guardados no MinIO (ai-derived); o PK reutiliza o que já existe e serve-os ao browser com a tua sessão.</div>
      ${A.data?.is_admin ? '<div class="mb-3"><button class="btn btn-sm btn-outline-secondary" data-act="cfg"><i class="bi bi-hdd-network"></i> Entrega de imagens ao browser</button></div>' : ''}
      <div class="row g-3"><div class="col-lg-6"><h6>Colecções</h6>
        ${ov.collections.length ? `<div class="list-group">${ov.collections.map(c => `<a class="list-group-item list-group-item-action" href="#/explorer?collection=${c.id}">
          <b>${esc(c.name)}</b> <span class="ai-meta">· ${esc(c.project)} · ${c.items} imagens · ${esc(mod(c.modality))}</span></a>`).join('')}</div>` : '<div class="ai-meta">Sem colecções.</div>'}</div>
      <div class="col-lg-6"><h6>Datasets</h6>
        ${ov.datasets.length ? `<div class="list-group">${ov.datasets.map(d => `<div class="list-group-item"><b>${esc(d.name)}</b> <span class="ai-meta">· ${esc(d.project || '')}${d.aggregate ? ' · agregado' : ''}</span>
          <span class="float-end"><button class="btn btn-sm btn-outline-primary" data-act="vers" data-id="${d.id}">versões</button></span><div class="small" data-vers="${d.id}"></div></div>`).join('')}</div>` : '<div class="ai-meta">Sem datasets.</div>'}</div></div>`;
  }

  // ── galeria ──
  async function openScope() {
    el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    try { last = await A.api('md_list', null, Object.assign(qs(), S.split ? {split: S.split} : {}, {limit: 60})); }
    catch (e) { el.innerHTML = `<a href="#/explorer?pick=1" class="small"><i class="bi bi-arrow-left"></i> Data Explorer</a><div class="alert alert-danger mt-2">${esc(e.message)}</div>`; return; }
    Object.assign(S, last.scope);
    if (S.kind === 'version' && S.dataset_id) A.ctxFollow({dataset_id: S.dataset_id, version_id: S.id});
    items = last.items; next = last.next;
    el.innerHTML = `<a href="#/explorer?pick=1" class="small"><i class="bi bi-arrow-left"></i> Data Explorer</a>
      <h4 class="d-flex align-items-center gap-2 mt-1"><i class="bi bi-grid-3x3-gap"></i> ${esc(S.name)}
        <span class="badge bg-light text-dark border">${S.kind === 'version' ? 'versão de dataset' : 'colecção'}</span>
        <span class="ai-meta">${last.total} imagens</span>
        <span class="ms-auto d-flex gap-2">${S.kind === 'version' ? `<select class="form-select form-select-sm" data-k="split" style="width:auto">
          ${[['', 'todos os splits'], ['train', 'treino'], ['val', 'validação'], ['test', 'teste'], ['none', 'sem split']].map(([v, t]) => `<option value="${v}" ${S.split === v ? 'selected' : ''}>${t}</option>`).join('')}</select>` : ''}
          ${S.can_run ? '<button class="btn btn-sm btn-primary" data-act="prep"><i class="bi bi-magic"></i> Preparar imagens</button>' : ''}
          <button class="btn btn-sm btn-outline-secondary" data-act="reload" title="Recarregar"><i class="bi bi-arrow-clockwise"></i></button></span></h4>
      <div id="mdStatus" class="mb-2"></div><div id="mdMsg" class="small mb-2"></div>
      <div class="ai-md-grid" id="mdGrid"></div><div id="mdMore" class="ai-meta text-center py-3"></div>`;
    drawCards(items, 0);
    watch();
    status();
  }
  function thumbHtml(it) {
    const t = it.v.thumb;
    if (t.status === 'ready') return `<img src="${esc(t.url)}" loading="lazy" decoding="async" alt="" width="${t.width || ''}" height="${t.height || ''}">`;
    const why = t.status === 'queued' ? '<i class="bi bi-hourglass-split"></i><br>em preparação' : t.status === 'failed' ? `<i class="bi bi-exclamation-triangle text-danger"></i><br>${esc(t.error || 'falhou')}` : '<i class="bi bi-image"></i><br>miniatura por preparar';
    return `<div class="ai-md-ph">${why}</div>`;
  }
  function drawCards(list, from) {
    const g = el.querySelector('#mdGrid');
    g.insertAdjacentHTML('beforeend', list.map((it, k) => `<figure class="ai-md-card" data-i="${from + k}" title="${esc(it.name)}">
      <div class="ai-md-thumb">${thumbHtml(it)}</div><figcaption class="ai-md-cap">${esc(it.name || it.sha256.slice(0, 12))}
      ${it.split && it.split !== 'none' ? `<span class="badge bg-light text-dark border">${esc(it.split)}</span>` : ''}${it.v.mask?.status === 'ready' ? ' <i class="bi bi-layers" title="máscara"></i>' : ''}</figcaption></figure>`).join(''));
    el.querySelector('#mdMore').textContent = next ? 'a carregar mais…' : (items.length ? `${items.length} imagens` : 'Sem imagens.');
  }
  function watch() {   // carregamento progressivo: a página seguinte quando o fim da grelha fica visível
    if (io) io.disconnect();
    io = new IntersectionObserver(es => { if (es.some(e => e.isIntersecting)) more(); }, {rootMargin: '600px'});
    io.observe(el.querySelector('#mdMore'));
  }
  async function more() {
    if (busy || next === null || !el) return;
    busy = true;
    try {
      const r = await A.api('md_list', null, Object.assign(qs(), S.split ? {split: S.split} : {}, {after: next, limit: 60}));
      const from = items.length;
      items = items.concat(r.items); next = r.next;
      drawCards(r.items, from);
    } catch (e) { el.querySelector('#mdMore').textContent = e.message; }
    busy = false;
  }
  async function status() {
    clearTimeout(timer);
    if (!el || !S) return;
    let r;
    try { r = await A.api('md_status', null, qs()); } catch (e) { return; }
    const box = el.querySelector('#mdStatus');
    if (!box) return;
    const q = Object.values(r.counts).reduce((s, c) => s + c.queued, 0);
    box.innerHTML = `<div class="d-flex flex-wrap gap-2 small">${Object.entries(r.counts).map(([v, c]) => `<span class="border rounded px-2 py-1" title="${esc(r.labels[v])}">
      <b>${esc(r.labels[v])}</b>: ${c.ready}/${r.images}${c.queued ? ` · <span class="text-info">${c.queued} em preparação</span>` : ''}${c.failed ? ` · <span class="text-danger">${c.failed} falhas</span>` : ''}${c.skipped ? ` · ${c.skipped} n/a` : ''}</span>`).join('')}
      ${q ? `<span class="ai-meta">tarefas: ${r.jobs.map(j => `<a href="#/jobs?uuid=${esc(j)}">${esc(j.slice(0, 8))}</a>`).join(', ')}</span>` : ''}</div>`;
    if (q) timer = setTimeout(async () => { const before = q; await status(); if (el && S) refreshCards(); }, 10000);   // enquanto houver trabalho em curso
  }
  async function refreshCards() {   // actualiza as miniaturas já mostradas (sem perder o scroll)
    const ids = items.length;
    if (!ids) return;
    try {
      let after = 0, got = [];
      while (got.length < ids) {
        const r = await A.api('md_list', null, Object.assign(qs(), S.split ? {split: S.split} : {}, {after, limit: 200}));
        got = got.concat(r.items);
        if (r.next === null) break;
        after = r.next;
      }
      got.slice(0, ids).forEach((it, i) => {
        if (JSON.stringify(it.v.thumb) === JSON.stringify(items[i]?.v.thumb) && JSON.stringify(it.v.mask) === JSON.stringify(items[i]?.v.mask)) { items[i] = it; return; }
        items[i] = it;
        const c = el?.querySelector(`.ai-md-card[data-i="${i}"] .ai-md-thumb`);
        if (c) c.innerHTML = thumbHtml(it);
      });
    } catch (e) {}
  }

  // ── preparar derivados ──
  function prepForm() {
    const srv = (A.data?.servers || []).filter(s => s.paired);
    const isMsi = ['multispectral', 'hyperspectral', 'thermal', 'aerial', 'medical'].includes(S.modality);
    const def = {thumb: 1, preview: 1, meta: 1, tiles: 1, msi: isMsi, mask: S.kind === 'version'};
    const mb = A.modal('Preparar imagens — ' + S.name, `
      <div class="ai-meta mb-2">Corre o plugin <code>pkmedia.prepare</code> num servidor emparelhado: lê os originais do ai-raw, grava os derivados no ai-derived e o PK regista-os.
        O que já existe com os mesmos parâmetros <b>não</b> se refaz. Pacote <code>pkmedia</code> e receita <code>pillow</code> (ambiente <code>pk-media</code>) instalados no servidor.</div>
      <div class="row g-2">${VAR.map(v => `<div class="col-md-6"><label class="form-check"><input class="form-check-input" type="checkbox" data-v="${v}" ${def[v] ? 'checked' : ''} ${v === 'mask' && S.kind !== 'version' ? 'disabled' : ''}>
        <span class="form-check-label">${esc(last.variants[v])}${v === 'tiles' ? ' <span class="ai-meta">(só acima de 4096 px)</span>' : v === 'mask' && S.kind !== 'version' ? ' <span class="ai-meta">(só em versões de dataset)</span>' : v === 'webp' ? ' <span class="ai-meta">(até 16383 px)</span>' : ''}</span></label></div>`).join('')}</div>
      <div class="row g-2 mt-1"><div class="col-md-6"><label class="form-label small">Bandas da composição (msi)</label><input class="form-control form-control-sm" id="mdBands" placeholder="ex.: 4,3,2 (vazio = as 3 primeiras)"></div>
        <div class="col-md-6"><label class="form-label small">Servidor</label><select class="form-select form-select-sm" id="mdSrv"><option value="">qualquer um com o pacote</option>
          ${srv.map(s => `<option value="${s.id}" ${s.id === A.ctxServer() ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select></div></div>
      <label class="form-check mt-2"><input class="form-check-input" type="checkbox" id="mdRetry"><span class="form-check-label">tentar de novo as que falharam</span></label>
      <div class="d-flex gap-2 mt-3"><button class="btn btn-primary btn-sm" id="mdGo">Preparar</button><span class="small" id="mdPrepMsg"></span></div>`);
    mb.querySelector('#mdGo').onclick = async () => {
      const vars = [...mb.querySelectorAll('[data-v]:checked')].map(x => x.dataset.v);
      const m = mb.querySelector('#mdPrepMsg');
      if (!vars.length) { m.className = 'small text-danger'; m.textContent = 'Escolhe pelo menos uma variante'; return; }
      const body = Object.assign(qs(), {variants: vars, retry: mb.querySelector('#mdRetry').checked});
      const b = mb.querySelector('#mdBands').value.trim(), sv = mb.querySelector('#mdSrv').value;
      if (b) body.bands = b;
      if (sv) body.server_id = +sv;
      try {
        const r = await A.api('md_prepare', body);
        A.closeModal();
        const msg = el.querySelector('#mdMsg');
        msg.className = 'small text-success';
        msg.innerHTML = r.job_uuid ? `Tarefa <a href="#/jobs?uuid=${esc(r.job_uuid)}">${esc(r.job_uuid.slice(0, 8))}</a>: ${r.images} imagens, ${r.items} derivados${r.existing ? ` (${r.existing} já existiam)` : ''}.${r.more ? ' Há mais imagens: volta a preparar quando esta terminar.' : ''}${r.warning ? ' ' + esc(r.warning) : ''}`
          : `Nada a fazer: ${r.existing} derivados já existem (ou estão em preparação).`;
        status(); refreshCards();
      } catch (e) { m.className = 'small text-danger'; m.textContent = e.message; }
    };
  }

  // ── visualizador ──
  function viewer(i) {
    const it = items[i];
    if (!it) return;
    const V = it.v, th = V.thumb, pv = V.preview, ms = V.msi, mk = V.mask, ti = V.tiles;
    const meta = V.meta?.meta;
    const base = pv.status === 'ready' ? pv.url : th.status === 'ready' ? th.url : it.browser_native && it.size < 30e6 ? it.original : null;
    const mb = A.modal(it.name || it.sha256, `
      <div class="d-flex flex-wrap gap-2 mb-2 small">
        <button class="btn btn-sm btn-outline-secondary" data-nav="-1" ${i ? '' : 'disabled'}><i class="bi bi-chevron-left"></i></button>
        <button class="btn btn-sm btn-outline-secondary" data-nav="1" ${i < items.length - 1 ? '' : 'disabled'}><i class="bi bi-chevron-right"></i></button>
        ${ti.status === 'ready' ? '<button class="btn btn-sm btn-outline-primary" data-mode="tiles"><i class="bi bi-zoom-in"></i> resolução total (tiles)</button>' : ''}
        ${ti.status !== 'ready' && V.webp.status === 'ready' ? '<button class="btn btn-sm btn-outline-primary" data-mode="full"><i class="bi bi-arrows-fullscreen"></i> resolução total</button>' : ''}
        ${ti.status !== 'ready' && V.webp.status !== 'ready' && it.browser_native ? '<button class="btn btn-sm btn-outline-primary" data-mode="orig"><i class="bi bi-arrows-fullscreen"></i> original</button>' : ''}
        ${ms.status === 'ready' ? '<button class="btn btn-sm btn-outline-secondary" data-mode="msi"><i class="bi bi-palette"></i> composição multiespectral</button>' : ''}
        ${mk?.status === 'ready' && mk.overlay ? '<label class="form-check form-check-inline ms-1"><input class="form-check-input" type="checkbox" id="mdOvl"><span class="form-check-label">máscaras</span></label>' : ''}
        <a class="btn btn-sm btn-outline-secondary ms-auto" href="${esc(it.original)}" target="_blank" rel="noopener"><i class="bi bi-download"></i> original (${kb(it.size)})</a></div>
      <div class="ai-md-view" id="mdView">${base ? `<img class="base ${pv.status === 'ready' ? '' : 'lo'}" src="${esc(th.status === 'ready' ? th.url : base)}" alt="">` : '<div class="ai-md-ph p-5">Sem pré-visualização: prepara as imagens (miniatura/pré-visualização) ou abre o original.</div>'}</div>
      <div class="row g-2 mt-2 small"><div class="col-md-6">
        <div><span class="ai-meta">sha256</span> <code>${esc(it.sha256)}</code></div>
        <div><span class="ai-meta">dimensões</span> ${it.width ? `${it.width} × ${it.height}` : '?'} · ${kb(it.size)} · ${esc(it.ctype)}</div>
        ${ms.status === 'ready' && ms.bands ? `<div><span class="ai-meta">bandas</span> ${ms.bands.bands} ${esc(ms.bands.dtype || '')} · composição ${esc((ms.bands.used_bands || []).join(', '))}</div>` : ''}
        ${mk?.status === 'ready' ? `<div><span class="ai-meta">máscaras</span> ${Object.entries(mk.pixels || {}).map(([c, n]) => `${esc(c)}: ${n} px`).join(' · ') || 'sem píxeis pintados (isto <b>não</b> quer dizer sem objectos)'}${mk.skipped?.length ? ` · <span class="text-warning">${mk.skipped.length} anotação(ões) por rasterizar</span>` : ''}</div>` : ''}
        <div class="mt-1">${VAR.map(v => `<span class="me-1" title="${esc(V[v]?.error || '')}">${esc(v)} ${badge(V[v]?.status === 'none' || V[v]?.status === 'n/a' ? 'skipped' : V[v]?.status)}</span>`).join('')}</div></div>
        <div class="col-md-6">${meta ? `<details ${meta.exif ? 'open' : ''}><summary>Metadados</summary><pre class="small mb-0" style="max-height:220px;overflow:auto">${esc(JSON.stringify(meta, null, 1))}</pre></details>` : '<span class="ai-meta">Sem metadados preparados.</span>'}</div></div>`);
    const view = mb.querySelector('#mdView');
    const img = view.querySelector('img.base');
    if (img && pv.status === 'ready' && th.status === 'ready') {   // progressivo: miniatura (já em cache) → 1024 px
      const hi = new Image();
      hi.decoding = 'async';
      hi.onload = () => { if (img.isConnected) { img.src = pv.url; img.classList.remove('lo'); } };
      hi.src = pv.url;
    }
    mb.onclick = ev => {
      const n = ev.target.closest('[data-nav]');
      if (n) { viewer(i + +n.dataset.nav); return; }
      const m = ev.target.closest('[data-mode]');
      if (!m) return;
      const mode = m.dataset.mode;
      if (mode === 'tiles') return tileView(view, ti.tiles, ti.url);
      const src = mode === 'full' ? V.webp.url : mode === 'orig' ? it.original : ms.url;
      view.innerHTML = `<img class="base lo" src="${esc(view.querySelector('img')?.src || base || '')}" alt="">`;
      const b = view.querySelector('img'), hi = new Image();
      hi.decoding = 'async';
      hi.onload = () => { if (b.isConnected) { b.src = src; b.classList.remove('lo'); } };
      hi.src = src;
    };
    const ov = mb.querySelector('#mdOvl');
    if (ov) ov.onchange = () => {
      view.querySelector('.ovl')?.remove();
      const b = view.querySelector('img.base');
      if (!ov.checked || !b) return;
      const o = document.createElement('img');
      o.className = 'ovl';
      o.src = mk.overlay;
      const place = () => { const r = b.getBoundingClientRect(), p = view.getBoundingClientRect(); Object.assign(o.style, {left: (r.left - p.left) + 'px', top: (r.top - p.top) + 'px', width: r.width + 'px', height: r.height + 'px'}); };
      place();
      view.appendChild(o);
      b.addEventListener('load', place);
    };
  }

  // Visualizador de tiles: nível escolhido pela escala; só se pedem os tiles visíveis (cache do browser + memória)
  function tileView(view, T, url) {
    if (!T) return;
    view.innerHTML = '<canvas></canvas><div class="position-absolute top-0 start-0 m-2 small text-white-50">roda: zoom · arrastar: mover · duplo clique: ajustar</div>';
    const cv = view.querySelector('canvas'), cx = cv.getContext('2d'), cache = new Map();
    let sc = 1, ox = 0, oy = 0, drag = null;
    const size = () => { const r = cv.getBoundingClientRect(); cv.width = r.width * devicePixelRatio; cv.height = r.height * devicePixelRatio; };
    const fit = () => { size(); sc = Math.min(cv.width / T.width, cv.height / T.height); ox = (cv.width - T.width * sc) / 2; oy = (cv.height - T.height * sc) / 2; };
    const draw = () => {
      if (!cv.isConnected) return;
      cx.fillStyle = '#111'; cx.fillRect(0, 0, cv.width, cv.height);
      let z = T.levels.length - 1;   // o nível mais pequeno que ainda tem resolução suficiente
      while (z > 0 && T.levels[z - 1].w >= T.width * sc) z--;
      const L = T.levels[z], f = L.w / T.width, ts = T.tile;
      const x0 = Math.max(0, Math.floor((-ox / sc) * f / ts)), y0 = Math.max(0, Math.floor((-oy / sc) * f / ts));
      const x1 = Math.min(L.cols - 1, Math.floor(((cv.width - ox) / sc) * f / ts)), y1 = Math.min(L.rows - 1, Math.floor(((cv.height - oy) / sc) * f / ts));
      for (let y = y0; y <= y1; y++) for (let x = x0; x <= x1; x++) {
        const k = `${z}/${x}/${y}`;
        let im = cache.get(k);
        if (!im) { im = new Image(); im.decoding = 'async'; im.onload = draw; im.src = `${url}&z=${z}&x=${x}&y=${y}`; cache.set(k, im); if (cache.size > 600) cache.delete(cache.keys().next().value); }
        if (im.complete && im.naturalWidth) cx.drawImage(im, ox + x * ts / f * sc, oy + y * ts / f * sc, im.naturalWidth / f * sc, im.naturalHeight / f * sc);
      }
    };
    fit(); draw();
    cv.onwheel = e => { e.preventDefault(); const r = cv.getBoundingClientRect(), mx = (e.clientX - r.left) * devicePixelRatio, my = (e.clientY - r.top) * devicePixelRatio;
      const k = Math.exp(-e.deltaY * 0.0015), ns = Math.max(0.01, Math.min(8, sc * k)); ox = mx - (mx - ox) * ns / sc; oy = my - (my - oy) * ns / sc; sc = ns; draw(); };
    cv.onpointerdown = e => { drag = [e.clientX, e.clientY, ox, oy]; cv.setPointerCapture(e.pointerId); cv.style.cursor = 'grabbing'; };
    cv.onpointermove = e => { if (!drag) return; ox = drag[2] + (e.clientX - drag[0]) * devicePixelRatio; oy = drag[3] + (e.clientY - drag[1]) * devicePixelRatio; draw(); };
    cv.onpointerup = () => { drag = null; cv.style.cursor = 'grab'; };
    cv.ondblclick = () => { fit(); draw(); };
  }

  // ── entrega de imagens ao browser (administradores) ──
  async function cfgForm() {
    let c;
    try { c = await A.api('md_config'); } catch (e) { A.modal('Entrega de imagens', `<div class="alert alert-danger">${esc(e.message)}</div>`); return; }
    const k = c.config;
    const mb = A.modal('Entrega de imagens ao browser', `
      <div class="ai-meta mb-2">O browser pede sempre as imagens ao PK, que verifica a sessão e as permissões do projecto. Depois:</div>
      <div class="list-group mb-2 small">
        <label class="list-group-item"><input class="form-check-input me-2" type="radio" name="mdDel" value="stream" ${k.delivery === 'stream' ? 'checked' : ''}><b>PK em stream</b> (omissão) — o PHP lê o MinIO em blocos de 64 KB, com Range; funciona com o MinIO fechado ao browser.</label>
        <label class="list-group-item"><input class="form-check-input me-2" type="radio" name="mdDel" value="accel" ${k.delivery === 'accel' ? 'checked' : ''}><b>Reverse proxy nginx</b> (X-Accel-Redirect) — o PK autoriza, o nginx transmite do MinIO; o PHP não fica ocupado. Precisa da location interna <code>${esc(k.accel_prefix)}/</code> (AIIMAGE_ARCHITECTURE.md).</label>
        <label class="list-group-item"><input class="form-check-input me-2" type="radio" name="mdDel" value="presign" ${k.delivery === 'presign' ? 'checked' : ''}><b>URL assinado</b> (302) — o browser vai directamente ao MinIO durante ${k.presign_ttl} s. Só se o MinIO for acessível ao browser, e com uma chave <b>só de leitura</b> própria (a chave do PK nunca sai do servidor).</label></div>
      <div class="row g-2 small"><div class="col-md-4"><label class="form-label">Prefixo interno (nginx)</label><input class="form-control form-control-sm" id="mdAp" value="${esc(k.accel_prefix)}"></div>
        <div class="col-md-8"><label class="form-label">Endereço do MinIO visto pelo browser</label><input class="form-control form-control-sm" id="mdBe" value="${esc(k.browser_endpoint)}" placeholder="https://minio.exemplo.pt"></div>
        <div class="col-md-4"><label class="form-label">Chave só de leitura</label><input class="form-control form-control-sm" id="mdRk" value="${esc(k.ro_access_key)}"></div>
        <div class="col-md-5"><label class="form-label">Segredo ${c.has_ro_secret ? '(guardado; vazio = manter)' : ''}</label><input type="password" class="form-control form-control-sm" id="mdRs" autocomplete="new-password"></div>
        <div class="col-md-3"><label class="form-label">Validade (s)</label><input type="number" class="form-control form-control-sm" id="mdTtl" value="${k.presign_ttl}" min="60" max="3600"></div></div>
      <div class="d-flex flex-wrap gap-2 mt-3 align-items-center"><button class="btn btn-primary btn-sm" id="mdSave">Guardar</button>
        <button class="btn btn-outline-secondary btn-sm" id="mdTest"><i class="bi bi-activity"></i> Testar acessibilidade</button><span class="small" id="mdCfgMsg"></span></div>
      <div class="small mt-2" id="mdProbe"></div>`);
    const m = mb.querySelector('#mdCfgMsg');
    mb.querySelector('#mdSave').onclick = async () => {
      const body = {config: {delivery: mb.querySelector('[name="mdDel"]:checked').value, accel_prefix: mb.querySelector('#mdAp').value.trim(), browser_endpoint: mb.querySelector('#mdBe').value.trim(),
                             ro_access_key: mb.querySelector('#mdRk').value.trim(), presign_ttl: +mb.querySelector('#mdTtl').value}};
      const sec = mb.querySelector('#mdRs').value;
      if (sec) body.ro_secret = sec;
      try { await A.api('md_config_save', body); m.className = 'small text-success'; m.textContent = 'Guardado'; mb.querySelector('#mdRs').value = ''; }
      catch (e) { m.className = 'small text-danger'; m.textContent = e.message; }
    };
    mb.querySelector('#mdTest').onclick = async () => {
      const out = mb.querySelector('#mdProbe');
      out.textContent = 'A testar…';
      let r;
      try { r = await A.api('md_probe', {}); } catch (e) { out.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; return; }
      const test = u => new Promise(res => { if (!u) return res(null); const im = new Image(), t0 = performance.now(), to = setTimeout(() => res(false), 8000);
        im.onload = () => { clearTimeout(to); res(Math.round(performance.now() - t0)); }; im.onerror = () => { clearTimeout(to); res(false); }; im.src = u; });
      const [a, b, d] = await Promise.all([test(r.pk), test(r.accel), test(r.presign)]);
      const fmt = (x, ok, bad) => x === null ? `<span class="ai-meta">não testado</span>` : x === false ? `<span class="text-danger">${bad}</span>` : `<span class="text-success">ok (${x} ms)</span> ${ok}`;
      out.innerHTML = `<div>PK em stream: ${fmt(a, '', 'falhou (o PK não chega ao MinIO?)')}</div>
        <div>Reverse proxy nginx: ${fmt(b, '— pode usar-se', 'falhou (falta a location interna no nginx, ou o servidor não é nginx)')}</div>
        <div>MinIO directo do browser: ${fmt(d, '— o browser chega ao MinIO', 'não acessível (firewall, CORS/TLS ou endereço errado): usa stream ou nginx')}${r.note ? ` <span class="ai-meta">${esc(r.note)}</span>` : ''}</div>
        <div class="ai-meta mt-1">Recomendação: ${d ? 'URL assinado (menos carga no PK)' : b ? 'reverse proxy nginx' : 'PK em stream'}.</div>`;
    };
  }

  async function onClick(ev) {
    const c = ev.target.closest('.ai-md-card');
    if (c) return viewer(+c.dataset.i);
    const b = ev.target.closest('[data-act]');
    if (!b) return;
    const a = b.dataset.act;
    if (a === 'prep') return prepForm();
    if (a === 'reload') return openScope();
    if (a === 'cfg') return cfgForm();
    if (a === 'vers') {
      const box = el.querySelector(`[data-vers="${b.dataset.id}"]`);
      box.textContent = 'A carregar…';
      try {
        const r = await A.api('dataset_get', null, {id: b.dataset.id});
        box.innerHTML = r.versions.length ? r.versions.map(v => `<a class="me-2" href="#/explorer?version=${v.id}">${v.number ? 'v' + v.number : 'em trabalho'}${v.item_count != null ? ` (${v.item_count})` : ''}</a>`).join('') : '<span class="ai-meta">sem versões</span>';
      } catch (e) { box.textContent = e.message; }
    }
  }
  function onChange(ev) {
    if (ev.target.dataset.k === 'split') { A.go('explorer', Object.assign({version: S.id}, ev.target.value ? {split: ev.target.value} : {})); }
  }

  A.register('explorer', {render, destroy});
})();
