// AI Image → Data Explorer (inspirado no FiftyOne, sem depender dele): grelha virtualizada das imagens de uma colecção ou
// versão de dataset, com filtros e facetas calculados no PK (api/aiimage_explorer.php), selecção individual/múltipla, tags,
// visualização das anotações (caixas, caixas orientadas, polígonos, pontos-chave, máscaras), comparação entre versões,
// subconjuntos (datasets agregados por referência), envio para Annotation Studio, revisão ou processamento em lote, e
// pesquisa por semelhança (índices de embeddings calculados nos servidores emparelhados).
// Todo o trabalho pesado (miniaturas, tiles, máscaras, embeddings, lotes) corre nos servidores; o browser só desenha.
// Rotas: #/explorer · #/explorer?collection=3 · #/explorer?version=7[&f=<filtro JSON>] · #/explorer?pick=1
// Contexto de trabalho (core.js): sem parâmetros abre a versão do contexto; abrir uma versão muda o contexto; o servidor do contexto é o pré-escolhido.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, S = null, F = {}, facets = null, total = 0, items = [], next = 0, loading = false, timer = null, last = null, params = {}, gen = 0;
  let sel = new Set(), selAll = null, lastClick = -1, cell = +(localStorage.getItem('aiExCell') || 170), cards = new Map(), ro = null, indexes = [];
  const VAR = ['thumb', 'preview', 'webp', 'tiles', 'meta', 'msi', 'mask'];
  const ST = {ready: ['success', 'pronto'], queued: ['info text-dark', 'em preparação'], failed: ['danger', 'falhou'], skipped: ['secondary', 'não aplicável'], missing: ['light text-dark border', 'por preparar']};
  const COV = {unlabeled: ['não anotada', '#adb5bd'], partial: ['parcial', '#fd7e14'], complete: ['completa', '#198754'], empty: ['verificada sem objectos', '#0dcaf0']};
  const REV = {pending: 'por rever', validated: 'validada', rejected: 'rejeitada'};
  const WFS = {unlabelled: ['por anotar', '#adb5bd'], in_progress: ['em curso', '#0d6efd'], proposed: ['propostas por decidir', '#ffc107'], review: ['em revisão', '#0dcaf0'], approved: ['aprovada', '#198754'], rejected: ['devolvida', '#dc3545']};   // fluxo de tarefas (tasks_lib.js)
  const ORIG = {human: 'humana', model: 'modelo', import: 'importada'};
  const SPL = {train: 'treino', val: 'validação', test: 'teste', none: 'sem split'};
  const TYPES = {classification: 'classificação', bbox: 'caixa', obbox: 'caixa orientada', polygon: 'polígono', mask: 'máscara', semantic: 'semântica', keypoints: 'pontos-chave', attributes: 'atributos', relation: 'relação', count: 'contagem'};
  const PAL = ['#e6194b', '#3cb44b', '#4363d8', '#f58231', '#911eb4', '#46f0f0', '#f032e6', '#bcf60c', '#fabebe', '#008080', '#e6beff', '#9a6324', '#800000', '#aaffc3', '#808000', '#000075'];
  const badge = s => { const [c, t] = ST[s] || ['light text-dark border', s]; return `<span class="badge bg-${c}">${t}</span>`; };
  const kb = b => b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
  const qs = () => S.kind === 'version' ? {version_id: S.id} : {collection_id: S.id};
  const clsColor = id => (S?.classes || []).find(c => c.id === id)?.color || PAL[((id % PAL.length) + PAL.length) % PAL.length];
  const clsName = id => (S?.classes || []).find(c => c.id === id)?.name ?? (id == null ? '—' : '#' + id);
  const can = c => (S?.caps || []).includes(c);
  const nF = () => Object.keys(F).filter(k => !(Array.isArray(F[k]) && !F[k].length) && F[k] !== '' && F[k] != null).length;

  function css() {
    if (document.getElementById('aiExCss')) return;
    const s = document.createElement('style');
    s.id = 'aiExCss';
    s.textContent = `.ai-ex{display:flex;gap:12px;align-items:flex-start}
      .ai-ex-side{width:250px;flex:none;font-size:.82rem;max-height:calc(100vh - 230px);overflow:auto;position:sticky;top:40px;border-right:1px solid var(--bs-border-color);padding-right:8px}
      .ai-ex-side h6{font-size:.72rem;letter-spacing:.06em;text-transform:uppercase;color:var(--bs-secondary-color);margin:.7rem 0 .25rem}
      .ai-ex-fv{display:flex;align-items:center;gap:6px;padding:1px 0;cursor:pointer}.ai-ex-fv input{margin:0}.ai-ex-fv .n{margin-left:auto;color:var(--bs-secondary-color);font-variant-numeric:tabular-nums}
      .ai-ex-fv .dot{width:9px;height:9px;border-radius:50%;flex:none}
      .ai-ex-main{flex:1;min-width:0}
      .ai-ex-bar{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:6px;font-size:.85rem}
      .ai-ex-selbar{position:sticky;top:40px;z-index:5;background:#e7f1ff;border:1px solid #b6d4fe;border-radius:6px;padding:4px 8px;display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:.85rem;margin-bottom:6px}
      .ai-ex-scroll{height:calc(100vh - 300px);min-height:320px;overflow:auto;position:relative;border:1px solid var(--bs-border-color);border-radius:6px;background:var(--bs-tertiary-bg)}
      .ai-ex-spacer{position:relative;width:100%}
      .ai-ex-card{position:absolute;border:1px solid var(--bs-border-color);border-radius:6px;overflow:hidden;background:var(--bs-body-bg);cursor:pointer;user-select:none}
      .ai-ex-card:hover{outline:2px solid var(--bs-primary)}.ai-ex-card.sel{outline:3px solid #0d6efd;background:#e7f1ff}
      .ai-ex-card .th{position:absolute;inset:0 0 20px 0;display:flex;align-items:center;justify-content:center;background:#1111}
      .ai-ex-card .th img{max-width:100%;max-height:100%;object-fit:contain}
      .ai-ex-card .cap{position:absolute;left:0;right:0;bottom:0;height:20px;font-size:.7rem;padding:2px 5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
      .ai-ex-card .chk{position:absolute;top:4px;left:4px;width:18px;height:18px;z-index:2;opacity:.25}.ai-ex-card:hover .chk,.ai-ex-card.sel .chk{opacity:1}
      .ai-ex-card .tl{position:absolute;top:4px;left:26px;right:4px;display:flex;gap:3px;flex-wrap:wrap;font-size:.62rem}
      .ai-ex-card .tl span{background:#000a;color:#fff;border-radius:3px;padding:0 4px}
      .ai-ex-card .br{position:absolute;right:4px;bottom:24px;display:flex;gap:2px}
      .ai-ex-card .br i{width:8px;height:8px;border-radius:50%;display:inline-block;border:1px solid #fff}
      .ai-ex-card .ph{font-size:.7rem;color:var(--bs-secondary-color);text-align:center;padding:4px}
      .ai-ex-chip{display:inline-flex;align-items:center;gap:4px;background:#e9ecef;border-radius:10px;padding:0 8px;font-size:.75rem}
      .ai-ex-chip button{border:0;background:none;padding:0;line-height:1}
      .ai-ex-view{position:relative;background:#111;min-height:220px;display:flex;align-items:center;justify-content:center;overflow:hidden}
      .ai-ex-stage{position:relative;display:inline-block;max-width:100%}
      .ai-ex-stage img.base{max-width:100%;max-height:68vh;display:block;transition:filter .2s}.ai-ex-stage img.lo{filter:blur(6px)}
      .ai-ex-stage svg,.ai-ex-stage .ovl{position:absolute;inset:0;width:100%;height:100%;pointer-events:none}.ai-ex-stage .ovl{image-rendering:pixelated}
      .ai-ex-stage svg text{font:600 13px sans-serif;paint-order:stroke;stroke:#000;stroke-width:3px;fill:#fff}
      .ai-ex-view canvas{width:100%;height:68vh;display:block;cursor:grab;touch-action:none}
      .ai-ex-anns{max-height:68vh;overflow:auto;font-size:.8rem}`;
    document.head.appendChild(s);
  }

  function render(container, d, p) {
    css();
    el = container.appendChild(document.createElement('div'));
    el.addEventListener('click', onClick);
    el.addEventListener('change', onChange);
    el.addEventListener('input', onInput);
    params = p || {};
    route();
  }
  function destroy() { clearTimeout(timer); if (ro) ro.disconnect(); ro = null; el = S = null; items = []; cards.clear(); gen++; }

  async function route() {
    clearTimeout(timer);
    S = null; items = []; sel = new Set(); selAll = null; cards.clear();
    try { F = params.f ? JSON.parse(params.f) : {}; } catch (e) { F = {}; }
    if (typeof F !== 'object' || Array.isArray(F) || !F) F = {};
    if (params.collection || params.version) { S = params.version ? {kind: 'version', id: +params.version} : {kind: 'collection', id: +params.collection}; return openScope(); }
    if (!params.pick && A.ctx?.version_id) { S = {kind: 'version', id: A.ctx.version_id}; return openScope(); }
    return pick();
  }

  // ── galeria ──
  function saveF() {   // o filtro vai no URL (link partilhável) sem redesenhar a página; as chaves do contexto ficam
    const cur = new URLSearchParams(location.hash.split('?')[1] || ''), p = new URLSearchParams();
    for (const [k, v] of cur) if (['p', 'ds', 'dv', 'srv'].includes(k)) p.set(k, v);
    for (const [k, v] of Object.entries(A.params || {})) if (k !== 'f') p.set(k, v);
    if (nF()) p.set('f', JSON.stringify(F));
    A.params = Object.fromEntries([...p].filter(([k]) => !['p', 'ds', 'dv', 'srv'].includes(k)));
    const q = p.toString();
    history.replaceState(null, '', location.pathname + location.search + '#/explorer' + (q ? '?' + q : ''));
  }
  async function openScope() {
    el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    const my = ++gen;
    let r;
    try { r = await A.api('ex_query', null, Object.assign(qs(), {f: JSON.stringify(F), limit: 120})); }
    catch (e) {
      if (F && nF() && /filtro|anotaç|422/i.test(e.message)) { F = {}; saveF(); return openScope(); }   // filtro de um link que já não se aplica
      el.innerHTML = `<a href="#/explorer?pick=1" class="small"><i class="bi bi-arrow-left"></i> Data Explorer</a><div class="alert alert-danger mt-2">${esc(e.message)}</div>`; return;
    }
    if (my !== gen) return;
    S = Object.assign(S, r.scope);
    if (S.kind === 'version' && S.dataset_id) A.ctxFollow({dataset_id: S.dataset_id, version_id: S.id});
    facets = r.facets; total = r.total; items = r.items; next = r.next;
    el.innerHTML = `<a href="#/explorer?pick=1" class="small"><i class="bi bi-arrow-left"></i> Data Explorer</a>
      <h4 class="d-flex flex-wrap align-items-center gap-2 mt-1"><i class="bi bi-grid-3x3-gap"></i> ${esc(S.name)}
        <span class="badge bg-light text-dark border">${S.kind === 'version' ? (S.aggregate ? 'dataset agregado' : 'versão de dataset') : 'colecção'}</span>
        ${S.kind === 'version' && S.versions?.length > 1 ? `<select class="form-select form-select-sm" data-k="version" style="width:auto">${S.versions.map(v => `<option value="${v.id}" ${v.id === S.id ? 'selected' : ''}>${v.number ? 'v' + v.number : 'em trabalho'}${v.items != null ? ` (${v.items})` : ''}</option>`).join('')}</select>` : ''}
        <span class="ms-auto d-flex flex-wrap gap-2">
          ${S.kind === 'version' && S.versions?.length > 1 ? '<button class="btn btn-sm btn-outline-secondary" data-act="compare"><i class="bi bi-arrow-left-right"></i> Comparar versões</button>' : ''}
          <button class="btn btn-sm btn-outline-secondary" data-act="sim"><i class="bi bi-stars"></i> Semelhança</button>
          <button class="btn btn-sm btn-outline-secondary" data-act="vis" title="Embeddings DINOv3, índices FAISS, pesquisa por exemplos, quase duplicados, clusters e outliers (calculados nos servidores)"><i class="bi bi-image-alt"></i> Pesquisa visual</button>
          <button class="btn btn-sm btn-outline-secondary" data-act="proj" title="Mapa 2D dos embeddings (PCA/UMAP calculado num servidor): colorir, seleccionar grupos, clusters, outliers e classes suspeitas"><i class="bi bi-diagram-2"></i> Mapa de embeddings</button>
          ${can('run') ? '<button class="btn btn-sm btn-outline-primary" data-act="prep"><i class="bi bi-magic"></i> Preparar imagens</button>' : ''}
          <button class="btn btn-sm btn-outline-secondary" data-act="reload" title="Recarregar"><i class="bi bi-arrow-clockwise"></i></button></span></h4>
      <details class="mb-2"><summary class="small ai-meta">Derivados preparados nos servidores</summary><div id="mdStatus" class="mt-1"></div></details>
      <div id="mdMsg" class="small mb-1"></div>
      <div class="ai-ex"><aside class="ai-ex-side" id="exSide"></aside>
        <section class="ai-ex-main"><div class="ai-ex-bar" id="exBar"></div><div id="exSel"></div>
          <div class="ai-ex-scroll" id="exScroll"><div class="ai-ex-spacer" id="exSpacer"></div></div></section></div>`;
    drawSide(); drawBar(); drawSel();
    const sc = el.querySelector('#exScroll');
    sc.addEventListener('scroll', () => requestAnimationFrame(drawGrid), {passive: true});
    if (ro) ro.disconnect();
    let lw = 0;   // só a largura muda as posições; adiado para o frame seguinte (evita o ciclo do ResizeObserver)
    ro = new ResizeObserver(() => requestAnimationFrame(() => { if (!el || sc.clientWidth === lw) return; lw = sc.clientWidth; cards.forEach(c => c.remove()); cards.clear(); drawGrid(); }));
    ro.observe(sc);
    drawGrid();
    status();
    A.api('ex_embed_list', null, qs()).then(x => { indexes = x.indexes || []; }).catch(() => { indexes = []; });
  }
  // filtros e facetas (contagens no conjunto filtrado, calculadas no PK)
  function fv(key, val, label, n, extra = '') {
    const on = (F[key] || []).map(String).includes(String(val));
    return `<label class="ai-ex-fv"><input type="checkbox" data-fk="${esc(key)}" data-fv="${esc(val)}" ${on ? 'checked' : ''}>${extra}<span class="text-truncate">${esc(label)}</span><span class="n">${n ?? ''}</span></label>`;
  }
  function drawSide() {
    const f = facets || {}, box = el.querySelector('#exSide'), ver = S.kind === 'version', annOk = ver && !S.aggregate;
    const grp = (t, html) => html ? `<h6>${t}</h6>${html}` : '';
    const sortN = o => Object.entries(o || {}).sort((a, b) => b[1] - a[1]);
    box.innerHTML = `<div class="input-group input-group-sm"><span class="input-group-text"><i class="bi bi-search"></i></span>
        <input class="form-control" id="exQ" placeholder="nome ou sha256" value="${esc(F.q || '')}"></div>
      <div class="input-group input-group-sm mt-1" title="Pesquisa por texto com embeddings (modelo de texto-imagem num servidor): a interface está preparada; precisa de um índice com o plugin pkembed.index que aceite texto">
        <span class="input-group-text"><i class="bi bi-stars"></i></span><input class="form-control" placeholder="pesquisa por texto (em breve)" disabled></div>
      ${nF() ? `<div class="mt-2"><button class="btn btn-sm btn-link p-0" data-act="clearF"><i class="bi bi-x-circle"></i> limpar filtros (${nF()})</button></div>` : ''}
      ${ver ? grp('Split', Object.keys(SPL).map(k => fv('split', k, SPL[k], f.split?.[k] || 0)).join('')) : ''}
      ${grp('Tags', sortN(f.tags).map(([k, n]) => fv('tags', k, k, n)).join('') + `<label class="ai-ex-fv"><input type="checkbox" data-fb="untagged" ${F.untagged ? 'checked' : ''}><span class="ai-meta">sem tags</span></label>`)}
      ${annOk ? grp('Classes', (S.classes || []).map(c => fv('classes', c.id, c.name, (f.classes || []).find(x => x.id === c.id)?.images || 0, `<span class="dot" style="background:${esc(clsColor(c.id))}"></span>`)).join('')
                + ((f.classes || []).filter(x => x.id != null && !(S.classes || []).some(c => c.id === x.id)).map(x => fv('classes', x.id, '#' + x.id + ' (fora da ontologia)', x.images)).join(''))) : ''}
      ${annOk ? grp('Estado da anotação', Object.keys(COV).map(k => fv('cov', k, COV[k][0], f.cov?.[k] || 0, `<span class="dot" style="background:${COV[k][1]}"></span>`)).join('')
                + `<label class="ai-ex-fv"><input type="checkbox" data-fb="annotated" data-val="0" ${F.annotated === false ? 'checked' : ''}><span>sem anotações</span></label>`) : ''}
      ${annOk ? grp('Revisão', Object.keys(REV).map(k => fv('review', k, REV[k], f.review?.[k] || 0)).join('')) : ''}
      ${annOk ? grp('Fluxo de revisão (tarefas abertas)', Object.keys(WFS).map(k => fv('wf_state', k, WFS[k][0], f.wf?.[k] || 0, `<span class="dot" style="background:${WFS[k][1]}"></span>`)).join('')
                + `<label class="ai-ex-fv"><input type="checkbox" data-fb="wf_none" ${F.wf_none ? 'checked' : ''}><span class="ai-meta">fora de tarefas</span></label>`
                + `<label class="ai-ex-fv"><input type="checkbox" data-fb="wf_me" ${F.wf_assignee === 'me' ? 'checked' : ''}><span class="ai-meta">atribuídas a mim</span></label>`) : ''}
      ${annOk ? grp('Origem das anotações', Object.keys(ORIG).map(k => fv('origin', k, ORIG[k], f.origin?.[k] || 0)).join('')) : ''}
      ${annOk && f.types && Object.keys(f.types).length ? grp('Tipos', sortN(f.types).map(([k, n]) => fv('types', k, TYPES[k] || k, n)).join('')) : ''}
      ${S.aggregate ? '<div class="ai-meta mt-2">Agregado: as anotações estão nas versões de origem (filtros por anotação: abre a origem).</div>' : ''}
      ${grp('Colecção (origem)', (f.collections || []).map(c => fv('collections', c.id, c.name, c.n)).join(''))}
      ${grp('Campanha', sortN(f.campaign).map(([k, n]) => `<label class="ai-ex-fv"><input type="radio" name="exCamp" data-fs="campaign" value="${esc(k)}" ${F.campaign === k ? 'checked' : ''}><span class="text-truncate">${esc(k)}</span><span class="n">${n}</span></label>`).join(''))}
      ${grp('Local', sortN(f.site).map(([k, n]) => `<label class="ai-ex-fv"><input type="radio" name="exSite" data-fs="site" value="${esc(k)}" ${F.site === k ? 'checked' : ''}><span class="text-truncate">${esc(k)}</span><span class="n">${n}</span></label>`).join(''))}
      <h6>Metadados</h6><div class="row g-1">
        <div class="col-6"><input class="form-control form-control-sm" type="number" min="0" data-fn="min_w" placeholder="largura ≥" value="${esc(F.min_w ?? '')}"></div>
        <div class="col-6"><input class="form-control form-control-sm" type="number" min="0" data-fn="min_h" placeholder="altura ≥" value="${esc(F.min_h ?? '')}"></div>
        <div class="col-12"><input class="form-control form-control-sm" data-fl="format" placeholder="formato (JPEG, PNG, TIFF…)" value="${esc((F.format || []).join(', '))}"></div>
        <div class="col-6"><input class="form-control form-control-sm" type="date" data-fd="date_from" value="${esc(F.date_from || '')}" title="aquisição desde"></div>
        <div class="col-6"><input class="form-control form-control-sm" type="date" data-fd="date_to" value="${esc(F.date_to || '')}" title="aquisição até"></div></div>
      <div class="ai-meta" style="font-size:.7rem">dimensões e formato: da variante «metadados» preparada nos servidores</div>
      ${ver && S.versions?.length > 1 ? `<h6>Noutra versão</h6><select class="form-select form-select-sm" data-k="presence"><option value="">—</option>
        ${S.versions.filter(v => v.id !== S.id).map(v => { const nm = v.number ? 'v' + v.number : 'em trabalho'; return `<option value="in:${v.id}" ${+F.in_version === v.id ? 'selected' : ''}>também em ${nm}</option><option value="out:${v.id}" ${+F.not_in_version === v.id ? 'selected' : ''}>não está em ${nm}</option>`; }).join('')}</select>` : ''}`;
  }
  function chips() {
    const c = [];
    if (F.shas) c.push(['shas', `${F.shas.length} imagens indicadas`]);
    if (F.selection) c.push(['selection', 'selecção #' + F.selection]);
    if (F.in_version) c.push(['in_version', 'também noutra versão']);
    if (F.not_in_version) c.push(['not_in_version', 'ausentes noutra versão']);
    if (F.similar) c.push(['similar', 'semelhantes a ' + (F.similar.name || F.similar.sha256.slice(0, 10))]);
    if (F.errors) c.push(['errors', ({fp: 'falsos positivos', fn: 'objectos falhados', hard: 'certos por pouco'}[F.errors.kind] || 'erros') + ' do modelo']);
    if (F.wf_task) c.push(['wf_task', 'tarefa #' + F.wf_task]);
    if (F.wf_assignee && F.wf_assignee !== 'me') c.push(['wf_assignee', 'atribuídas a #' + F.wf_assignee]);
    if (F.q) c.push(['q', '«' + F.q + '»']);
    return c.map(([k, t]) => `<span class="ai-ex-chip">${esc(t)} <button data-unf="${k}" title="retirar"><i class="bi bi-x"></i></button></span>`).join(' ');
  }
  function drawBar() {
    const b = el.querySelector('#exBar');
    b.innerHTML = `<b>${total}</b> <span class="ai-meta">imagens${nF() ? ' (filtradas)' : ''}</span> ${chips()}
      <span class="ms-auto d-flex align-items-center gap-2"><button class="btn btn-sm btn-outline-secondary" data-act="selall" ${total ? '' : 'disabled'}><i class="bi bi-check2-all"></i> seleccionar as ${total}</button>
        <i class="bi bi-grid" title="tamanho das miniaturas"></i><input type="range" min="100" max="320" step="10" value="${cell}" data-k="cell" style="width:90px"></span>`;
  }
  function drawSel() {
    const b = el.querySelector('#exSel');
    if (!b) return;
    if (!sel.size) { b.innerHTML = ''; return; }
    const v = S.kind === 'version';
    b.innerHTML = `<div class="ai-ex-selbar"><b>${sel.size}</b> seleccionada(s)${selAll ? ' <span class="ai-meta">(todas as do filtro)</span>' : ''}
      ${can('annotate') ? '<button class="btn btn-sm btn-light border" data-act="tags"><i class="bi bi-tags"></i> Tags</button>' : ''}
      ${v && can('annotate') && !S.aggregate ? '<button class="btn btn-sm btn-light border" data-act="send" data-p="annotate"><i class="bi bi-bounding-box"></i> Annotation Studio</button>' : ''}
      ${v && can('review') && !S.aggregate ? '<button class="btn btn-sm btn-light border" data-act="send" data-p="review"><i class="bi bi-check2-square"></i> Revisão</button>' : ''}
      ${v && can('review') && !S.aggregate ? '<button class="btn btn-sm btn-primary" data-act="mktask" title="Cria uma tarefa de anotação/revisão: distribui as imagens por anotadores, com prioridade, prazo e revisor"><i class="bi bi-kanban"></i> Criar tarefa</button>' : ''}
      ${can('run') ? '<button class="btn btn-sm btn-light border" data-act="batch"><i class="bi bi-cpu"></i> Processamento em lote</button>' : ''}
      ${can('edit_refs') ? '<button class="btn btn-sm btn-light border" data-act="subset"><i class="bi bi-diagram-2"></i> Criar subconjunto</button>' : ''}
      <button class="btn btn-sm btn-light border" data-act="onlysel" title="mostrar só as seleccionadas"><i class="bi bi-funnel"></i> só estas</button>
      <button class="btn btn-sm btn-link ms-auto" data-act="clearsel">limpar selecção</button></div>`;
  }
  // grelha virtualizada: só se desenham os cartões visíveis (± 2 linhas); as páginas chegam por cursor à medida do scroll
  function geom() {
    const sc = el.querySelector('#exScroll'), w = sc.clientWidth - 8, gap = 6;
    const cols = Math.max(1, Math.floor((w + gap) / (cell + gap))), cw = Math.floor((w - gap * (cols - 1)) / cols), rh = cw + 20 + gap;
    return {sc, cols, cw, rh, gap};
  }
  function cardHtml(it, i, g) {
    const t = it.v.thumb, a = it.ann;
    const img = t?.status === 'ready' ? `<img src="${esc(t.url)}" loading="lazy" decoding="async" alt="">`
      : `<div class="ph">${t?.status === 'queued' ? '<i class="bi bi-hourglass-split"></i><br>em preparação' : t?.status === 'failed' ? '<i class="bi bi-exclamation-triangle text-danger"></i><br>falhou' : '<i class="bi bi-image"></i><br>miniatura por preparar'}</div>`;
    const cls = a ? Object.keys(a.classes || {}).slice(0, 6).map(c => `<i style="background:${esc(clsColor(+c))}" title="${esc(clsName(+c))}: ${a.classes[c]}"></i>`).join('') : '';
    const tl = [it.split && it.split !== 'none' ? SPL[it.split] : '', a ? (a.n ? a.n + ' anot.' : '') : '', a && (a.review?.pending) ? 'por rever' : '', it.wf ? (WFS[it.wf.state]?.[0] || it.wf.state) : ''].filter(Boolean).map(x => `<span>${esc(x)}</span>`).join('')
      + (it.tags || []).slice(0, 3).map(x => `<span style="background:#0d6efdcc">${esc(x)}</span>`).join('');
    const cov = a ? `<i style="background:${COV[a.cov]?.[1] || '#adb5bd'};border-radius:2px" title="${esc(COV[a.cov]?.[0] || a.cov)}${a.cov_explicit ? '' : ' (implícita)'}"></i>` : '';
    return `<div class="ai-ex-card${sel.has(it.sha256) ? ' sel' : ''}" data-i="${i}" title="${esc(it.name || it.sha256)}" style="left:${(i % g.cols) * (g.cw + g.gap) + 4}px;top:${Math.floor(i / g.cols) * g.rh + 4}px;width:${g.cw}px;height:${g.cw + 20}px">
      <input type="checkbox" class="form-check-input chk" ${sel.has(it.sha256) ? 'checked' : ''} tabindex="-1"><div class="tl">${tl}</div>
      <div class="th">${img}</div><div class="br">${cls}${cov}</div><div class="cap">${esc(it.name || it.sha256.slice(0, 12))}</div></div>`;
  }
  function drawGrid() {
    if (!el || !S || !el.querySelector('#exScroll')) return;
    const g = geom(), sp = el.querySelector('#exSpacer');
    sp.style.height = (Math.ceil(total / g.cols) * g.rh + 8) + 'px';
    const r0 = Math.max(0, Math.floor(g.sc.scrollTop / g.rh) - 2), r1 = Math.ceil((g.sc.scrollTop + g.sc.clientHeight) / g.rh) + 2;
    const i0 = r0 * g.cols, i1 = Math.min(total, r1 * g.cols);
    if (i1 > items.length && next !== null) more(i1);
    for (const [i, c] of cards) if (i < i0 || i >= i1 || !items[i]) { c.remove(); cards.delete(i); }
    const frag = [];
    for (let i = i0; i < Math.min(i1, items.length); i++) if (!cards.has(i)) frag.push(i);
    if (frag.length) {
      const tmp = document.createElement('div');
      tmp.innerHTML = frag.map(i => cardHtml(items[i], i, g)).join('');
      [...tmp.children].forEach(c => { cards.set(+c.dataset.i, c); sp.appendChild(c); });
    }
    if (!total) sp.innerHTML = `<div class="ai-meta text-center p-5">${nF() ? 'Nenhuma imagem com estes filtros.' : 'Sem imagens.'}</div>`;
  }
  async function more(need) {   // páginas seguintes até cobrir o que está visível (o scroll pode saltar)
    if (loading || next === null || !el) return;
    loading = true;
    const my = gen;
    try {
      while (next !== null && items.length < need && my === gen) {
        const r = await A.api('ex_query', null, Object.assign(qs(), {f: JSON.stringify(F), after: next, limit: Math.min(500, Math.max(120, need - items.length))}));
        if (my !== gen) break;
        items = items.concat(r.items); next = r.next;
      }
    } catch (e) { const m = el?.querySelector('#mdMsg'); if (m) { m.className = 'small text-danger'; m.textContent = e.message; } }
    loading = false;
    if (my === gen) drawGrid();
  }
  async function reload(keepScroll) {   // filtros mudaram: nova consulta (facetas incluídas)
    const my = ++gen;
    const sc = el.querySelector('#exScroll'), top = keepScroll ? sc.scrollTop : 0;
    let r;
    try { r = await A.api('ex_query', null, Object.assign(qs(), {f: JSON.stringify(F), limit: 120})); }
    catch (e) { const m = el.querySelector('#mdMsg'); m.className = 'small text-danger'; m.textContent = e.message; return; }
    if (my !== gen || !el) return;
    facets = r.facets; total = r.total; items = r.items; next = r.next;
    cards.forEach(c => c.remove()); cards.clear();
    el.querySelector('#exSpacer').innerHTML = '';
    sc.scrollTop = top;
    drawSide(); drawBar(); drawSel(); drawGrid();
  }
  let reT = null;
  const setF = (k, v) => { if (v === undefined || v === null || v === '' || (Array.isArray(v) && !v.length)) delete F[k]; else F[k] = v; saveF(); clearTimeout(reT); reT = setTimeout(() => reload(false), 250); };

  // selecção: clique na caixa ou Ctrl/⌘-clique alterna; Shift-clique selecciona o intervalo; clique abre o visualizador
  function toggle(i, on) {
    const it = items[i];
    if (!it) return;
    if (on === undefined) on = !sel.has(it.sha256);
    if (on) sel.add(it.sha256); else sel.delete(it.sha256);
    selAll = null;
    const c = cards.get(i);
    if (c) { c.classList.toggle('sel', on); c.querySelector('.chk').checked = on; }
  }
  function onCard(ev, c) {
    const i = +c.dataset.i;
    if (ev.shiftKey && lastClick >= 0) { const [a, b] = [Math.min(lastClick, i), Math.max(lastClick, i)]; for (let k = a; k <= b; k++) toggle(k, true); }
    else if (ev.target.classList.contains('chk') || ev.ctrlKey || ev.metaKey) toggle(i);
    else { viewer(i); return; }
    lastClick = i;
    drawSel();
  }
  // o pedido leva a lista (até 5000) ou, se foi "seleccionar todas" sem alterações, o filtro
  const pickBody = () => selAll && selAll.f === JSON.stringify(F) && selAll.n === sel.size ? {all: true, filter: F} : {shas: [...sel]};

  let LBL = {};
  async function status() {   // derivados preparados no âmbito; enquanto houver tarefas, actualiza (e redesenha as miniaturas quando acabam)
    clearTimeout(timer);
    if (!el || !S) return;
    let r;
    try { r = await A.api('md_status', null, qs()); } catch (e) { return; }
    LBL = r.labels || {};
    const box = el?.querySelector('#mdStatus');
    if (!box) return;
    const q = Object.values(r.counts).reduce((s, c) => s + c.queued, 0);
    box.innerHTML = `<div class="d-flex flex-wrap gap-2 small">${Object.entries(r.counts).map(([v, c]) => `<span class="border rounded px-2 py-1" title="${esc(r.labels[v])}">
      <b>${esc(r.labels[v])}</b>: ${c.ready}/${r.images}${c.queued ? ` · <span class="text-info">${c.queued} em preparação</span>` : ''}${c.failed ? ` · <span class="text-danger">${c.failed} falhas</span>` : ''}${c.skipped ? ` · ${c.skipped} n/a` : ''}</span>`).join('')}
      ${q ? `<span class="ai-meta">tarefas: ${r.jobs.map(j => `<a href="#/jobs?uuid=${esc(j)}">${esc(j.slice(0, 8))}</a>`).join(', ')}</span>` : ''}</div>`;
    if (q) { box.closest('details').open = true; timer = setTimeout(async () => { await status(); if (el && S) reload(true); }, 10000); }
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
      <div class="ai-meta mb-3">Explora as imagens de uma colecção (originais) ou de uma versão de dataset: pesquisa, filtros e facetas (tags, classes, estado da anotação, revisão, origem,
        metadados, versão), selecção, anotações sobrepostas, comparação de versões, subconjuntos e envio para anotação, revisão ou lote. As miniaturas, tiles, máscaras,
        metadados e embeddings são calculados nos servidores emparelhados e guardados no MinIO (ai-derived); o PK só filtra, regista e serve, com a tua sessão.</div>
      ${A.data?.is_admin ? '<div class="mb-3"><button class="btn btn-sm btn-outline-secondary" data-act="cfg"><i class="bi bi-hdd-network"></i> Entrega de imagens ao browser</button></div>' : ''}
      <div class="row g-3"><div class="col-lg-6"><h6>Colecções</h6>
        ${ov.collections.length ? `<div class="list-group">${ov.collections.map(c => `<a class="list-group-item list-group-item-action" href="#/explorer?collection=${c.id}">
          <b>${esc(c.name)}</b> <span class="ai-meta">· ${esc(c.project)} · ${c.items} imagens · ${esc(mod(c.modality))}</span></a>`).join('')}</div>` : '<div class="ai-meta">Sem colecções.</div>'}</div>
      <div class="col-lg-6"><h6>Datasets</h6>
        ${ov.datasets.length ? `<div class="list-group">${ov.datasets.map(d => `<div class="list-group-item"><b>${esc(d.name)}</b> <span class="ai-meta">· ${esc(d.project || '')}${d.aggregate ? ' · agregado' : ''}</span>
          <span class="float-end"><button class="btn btn-sm btn-outline-primary" data-act="vers" data-id="${d.id}">versões</button></span><div class="small" data-vers="${d.id}"></div></div>`).join('')}</div>` : '<div class="ai-meta">Sem datasets.</div>'}</div></div>`;
  }

  // ── preparar derivados ──
  function prepForm() {
    const srv = (A.data?.servers || []).filter(s => s.paired);
    const isMsi = ['multispectral', 'hyperspectral', 'thermal', 'aerial', 'medical'].includes(S.modality);
    const def = {thumb: 1, preview: 1, meta: 1, tiles: 1, msi: isMsi, mask: S.kind === 'version'};
    const mb = A.modal('Preparar imagens — ' + S.name, `
      <div class="ai-meta mb-2">Corre o plugin <code>pkmedia.prepare</code> num servidor emparelhado: lê os originais do ai-raw, grava os derivados no ai-derived e o PK regista-os.
        O que já existe com os mesmos parâmetros <b>não</b> se refaz. Pacote <code>pkmedia</code> e receita <code>pillow</code> (ambiente <code>pk-ai</code>) instalados no servidor.</div>
      <div class="row g-2">${VAR.map(v => `<div class="col-md-6"><label class="form-check"><input class="form-check-input" type="checkbox" data-v="${v}" ${def[v] ? 'checked' : ''} ${v === 'mask' && S.kind !== 'version' ? 'disabled' : ''}>
        <span class="form-check-label">${esc(LBL[v] || v)}${v === 'tiles' ? ' <span class="ai-meta">(só acima de 4096 px)</span>' : v === 'mask' && S.kind !== 'version' ? ' <span class="ai-meta">(só em versões de dataset)</span>' : v === 'webp' ? ' <span class="ai-meta">(até 16383 px)</span>' : ''}</span></label></div>`).join('')}</div>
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
        status();
      } catch (e) { m.className = 'small text-danger'; m.textContent = e.message; }
    };
  }


  // ── acções sobre a selecção ──
  const msgOk = (box, html) => { box.className = 'small text-success'; box.innerHTML = html; };
  const msgErr = (box, e) => { box.className = 'small text-danger'; box.textContent = e.message || e; };
  async function selectAll() {
    const b = el.querySelector('[data-act="selall"]');
    b.disabled = true;
    try {
      const r = await A.api('ex_ids', null, Object.assign(qs(), {f: JSON.stringify(F)}));
      sel = new Set(r.shas);
      selAll = {f: JSON.stringify(F), n: sel.size};
      cards.forEach((c, i) => { const on = sel.has(items[i]?.sha256); c.classList.toggle('sel', on); c.querySelector('.chk').checked = on; });
      drawSel();
      if (r.count >= 20000) msgErr(el.querySelector('#mdMsg'), 'Só se seleccionaram as primeiras 20000: as acções com "todas" usam o filtro no servidor.');
    } catch (e) { msgErr(el.querySelector('#mdMsg'), e); }
    b.disabled = false;
  }
  function tagsForm() {
    const known = Object.keys(facets?.tags || {});
    const mb = A.modal(`Tags — ${sel.size} imagem(ns)`, `
      <div class="ai-meta mb-2">As tags são etiquetas de trabalho ${S.kind === 'version' ? 'do dataset (valem em todas as versões)' : 'da colecção'}; não alteram as anotações nem as classes, e não entram nas versões publicadas.</div>
      <label class="form-label small">Acrescentar (separadas por vírgulas)</label><input class="form-control form-control-sm" id="exTA" list="exTL" placeholder="ex.: rever, noite, desfocada">
      <datalist id="exTL">${known.map(t => `<option value="${esc(t)}">`).join('')}</datalist>
      <label class="form-label small mt-2">Retirar</label><div>${known.length ? known.map(t => `<label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" data-rm="${esc(t)}"><span class="form-check-label">${esc(t)}</span></label>`).join('') : '<span class="ai-meta">sem tags neste filtro</span>'}</div>
      <div class="d-flex gap-2 mt-3"><button class="btn btn-primary btn-sm" id="exTGo">Aplicar</button><span class="small" id="exTMsg"></span></div>`, 'sm');
    mb.querySelector('#exTGo').onclick = async () => {
      const add = mb.querySelector('#exTA').value.split(',').map(x => x.trim()).filter(Boolean), remove = [...mb.querySelectorAll('[data-rm]:checked')].map(x => x.dataset.rm);
      const m = mb.querySelector('#exTMsg');
      try { const r = await A.api('ex_tag', Object.assign(qs(), pickBody(), {add, remove})); A.closeModal(); msgOk(el.querySelector('#mdMsg'), `Tags: ${r.added} acrescentadas, ${r.removed} retiradas em ${r.images} imagens.`); reload(true); }
      catch (e) { msgErr(m, e); }
    };
  }
  function sendForm(purpose) {
    const T = {annotate: ['Enviar para o Annotation Studio', 'Grava a selecção (imagens e manifesto no MinIO) para anotar no Annotation Studio. As anotações existentes e as classes não mudam.'],
               review: ['Enviar para revisão', 'Grava a selecção para rever as anotações (validar ou rejeitar) no Annotation Studio.']}[purpose];
    const mb = A.modal(`${T[0]} — ${sel.size} imagem(ns)`, `<div class="ai-meta mb-2">${T[1]}</div>
      <label class="form-label small">Nome</label><input class="form-control form-control-sm" id="exSN" placeholder="(automático)">
      <label class="form-label small mt-2">Nota para quem vai ${purpose === 'review' ? 'rever' : 'anotar'}</label><textarea class="form-control form-control-sm" id="exSNote" rows="2" maxlength="500"></textarea>
      <div class="d-flex gap-2 mt-3"><button class="btn btn-primary btn-sm" id="exSGo">Enviar</button><span class="small" id="exSMsg"></span></div>`, 'sm');
    mb.querySelector('#exSGo').onclick = async () => {
      try {
        const r = await A.api('ex_send', Object.assign(qs(), pickBody(), {purpose, name: mb.querySelector('#exSN').value.trim(), note: mb.querySelector('#exSNote').value.trim()}));
        A.closeModal();
        msgOk(el.querySelector('#mdMsg'), `Selecção «${esc(r.selection.name)}» (${r.selection.count} imagens) enviada: <a href="#/annotation?selection=${r.selection.id}">abrir no Annotation Studio</a>.`);
      } catch (e) { msgErr(mb.querySelector('#exSMsg'), e); }
    };
  }
  function batchForm() {
    const srv = (A.data?.servers || []).filter(s => s.paired);
    const mb = A.modal(`Processamento em lote — ${sel.size} imagem(ns)`, `
      <div class="ai-meta mb-2">Corre um plugin <b>assinado</b> num servidor emparelhado com o manifesto da selecção (o agente transfere os originais, com cache local). Nunca comandos livres.</div>
      <div class="list-group small mb-2">
        <label class="list-group-item"><input class="form-check-input me-2" type="radio" name="exBP" value="pkmedia.prepare" checked><b>Preparar derivados</b> (pkmedia.prepare: miniaturas, pré-visualizações, metadados…) — até 1000 imagens</label>
        <label class="list-group-item"><input class="form-check-input me-2" type="radio" name="exBP" value="other"><b>Outro plugin</b> <input class="form-control form-control-sm d-inline-block ms-2" id="exBO" style="width:220px" placeholder="pacote.plugin"></label></div>
      <div id="exBVars">${VAR.map(v => `<label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" data-bv="${v}" ${['thumb', 'preview', 'meta'].includes(v) ? 'checked' : ''} ${v === 'mask' && S.kind !== 'version' ? 'disabled' : ''}><span class="form-check-label small">${esc(LBL[v] || v)}</span></label>`).join('')}</div>
      <label class="form-label small mt-2">Parâmetros do plugin (JSON, opcional)</label><textarea class="form-control form-control-sm font-monospace" id="exBJ" rows="2" placeholder='{"chave": "valor"}'></textarea>
      <label class="form-label small mt-2">Servidor</label><select class="form-select form-select-sm" id="exBS"><option value="">automático (o escalonador escolhe)</option>
        ${srv.map(s => `<option value="${s.id}" ${s.id === A.ctxServer() ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select>
      <div class="d-flex gap-2 mt-3"><button class="btn btn-primary btn-sm" id="exBGo">Lançar</button><span class="small" id="exBMsg"></span></div>`);
    mb.querySelector('#exBGo').onclick = async () => {
      const m = mb.querySelector('#exBMsg');
      const kind = mb.querySelector('[name="exBP"]:checked').value, plugin = kind === 'other' ? mb.querySelector('#exBO').value.trim() : kind;
      let params = {};
      const j = mb.querySelector('#exBJ').value.trim();
      if (j) { try { params = JSON.parse(j); } catch (e) { msgErr(m, 'Parâmetros: JSON inválido'); return; } }
      if (plugin === 'pkmedia.prepare') params.variants = [...mb.querySelectorAll('[data-bv]:checked')].map(x => x.dataset.bv);
      const body = Object.assign(qs(), pickBody(), {purpose: 'batch', plugin, params});
      const sv = mb.querySelector('#exBS').value;
      if (sv) body.server_id = +sv;
      try {
        const r = await A.api('ex_send', body);
        A.closeModal();
        msgOk(el.querySelector('#mdMsg'), r.job_uuid ? `Tarefa <a href="#/jobs?uuid=${esc(r.job_uuid)}">${esc(r.job_uuid.slice(0, 8))}</a> (${esc(plugin)}, ${r.selection.count} imagens).${r.warning ? ' ' + esc(r.warning) : ''}` : 'Nada a fazer: os derivados já existem.');
        status();
      } catch (e) { msgErr(m, e); }
    };
  }
  function subsetForm() {
    const pub = S.kind === 'collection' || S.status === 'published';
    const mb = A.modal(`Criar subconjunto — ${sel.size} imagem(ns)`, pub ? `
      <div class="ai-meta mb-2">Cria um <b>dataset agregado</b> que referencia estas imagens ${S.kind === 'version' ? 'desta versão publicada (com as anotações dela, sem as copiar)' : 'desta colecção'}. A origem não muda.</div>
      <label class="form-label small">Nome</label><input class="form-control form-control-sm" id="exNN" value="${esc(S.name)} — subconjunto">
      <label class="form-label small mt-2">Descrição</label><input class="form-control form-control-sm" id="exND">
      ${S.kind === 'version' ? `<label class="form-label small mt-2">Splits</label><select class="form-select form-select-sm" id="exNS"><option value="keep">manter os da origem</option><option value="none">sem split</option><option value="train">todas em treino</option><option value="val">todas em validação</option><option value="test">todas em teste</option></select>` : ''}
      <div class="d-flex gap-2 mt-3"><button class="btn btn-primary btn-sm" id="exNGo">Criar</button><span class="small" id="exNMsg"></span></div>`
      : `<div class="alert alert-warning small mb-0">Os subconjuntos lêem a origem por referência, por isso só se criam a partir de <b>versões publicadas</b> (imutáveis) ou de colecções. Publica esta versão no <a href="#/datasets?id=${S.dataset_id}">Dataset Manager</a> e volta aqui.</div>`, 'sm');
    const go = mb.querySelector('#exNGo');
    if (go) go.onclick = async () => {
      const body = Object.assign(qs(), pickBody(), {name: mb.querySelector('#exNN').value.trim(), description: mb.querySelector('#exND').value.trim()});
      const sp = mb.querySelector('#exNS');
      if (sp) body.split = sp.value;
      try { const r = await A.api('ex_subset', body); A.closeModal(); msgOk(el.querySelector('#mdMsg'), `Subconjunto criado (${r.images} imagens): <a href="#/datasets?id=${r.dataset_id}">abrir no Dataset Manager</a>${r.version_id ? ` · <a href="#/explorer?version=${r.version_id}">explorar</a>` : ''}.`); }
      catch (e) { msgErr(mb.querySelector('#exNMsg'), e); }
    };
  }

  // ── comparação entre versões ──
  function compareForm() {
    const V = S.versions || [], nm = v => v.number ? 'v' + v.number : 'em trabalho', rank = v => v.number ?? Infinity;
    const cur = V.find(v => v.id === S.id), other = V.filter(v => v.id !== S.id).sort((a, b) => Math.abs(rank(a) - rank(cur)) - Math.abs(rank(b) - rank(cur)))[0];
    const [va, vb] = other && rank(other) > rank(cur) ? [cur, other] : [other, cur];   // por omissão: a mais antiga → a mais recente
    const mb = A.modal('Comparar versões — ' + S.name, `<div class="d-flex flex-wrap gap-2 align-items-center small">
        <select class="form-select form-select-sm" id="exCA" style="width:auto">${V.map(v => `<option value="${v.id}" ${v.id === va?.id ? 'selected' : ''}>${nm(v)}</option>`).join('')}</select>
        <i class="bi bi-arrow-right"></i>
        <select class="form-select form-select-sm" id="exCB" style="width:auto">${V.map(v => `<option value="${v.id}" ${v.id === vb?.id ? 'selected' : ''}>${nm(v)}</option>`).join('')}</select>
        <button class="btn btn-sm btn-primary" id="exCGo">Comparar</button></div><div id="exCOut" class="mt-3 small"></div>`);
    const run = async () => {
      const a = +mb.querySelector('#exCA').value, b = +mb.querySelector('#exCB').value, out = mb.querySelector('#exCOut');
      if (a === b) { out.innerHTML = '<span class="ai-meta">Escolhe duas versões diferentes.</span>'; return; }
      out.textContent = 'A comparar…';
      let r;
      try { r = await A.api('ex_compare', null, {a, b}); } catch (e) { out.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; return; }
      const row = (k, t, n, how) => `<tr><td>${t}</td><td class="text-end"><b>${n ?? '—'}</b></td><td>${n ? how : ''}</td></tr>`;
      const see = (ver, f) => `<button class="btn btn-sm btn-link p-0" data-go='${esc(JSON.stringify({version: ver, f}))}'>ver na grelha</button>`;
      const lst = (ver, shas) => shas && shas.length <= 300 ? see(ver, {shas}) : shas ? '<span class="ai-meta">(muitas: filtra primeiro)</span>' : '';
      out.innerHTML = `<div class="mb-2"><b>${esc(r.a.name)}</b> (${r.a.items} imagens) → <b>${esc(r.b.name)}</b> (${r.b.items} imagens)</div>
        <table class="table table-sm mb-2"><tbody>
          ${row('added', 'acrescentadas', r.counts.added, see(r.b.id, {not_in_version: r.a.id}))}
          ${row('removed', 'retiradas', r.counts.removed, see(r.a.id, {not_in_version: r.b.id}))}
          ${row('common', 'em comum', r.counts.common, see(r.b.id, {in_version: r.a.id}))}
          ${row('split', 'mudaram de split', r.counts.split_changed, lst(r.b.id, r.shas.split_changed) + ' ' + Object.entries(r.split_moves).map(([k, n]) => `<span class="badge bg-light text-dark border">${esc(k)}: ${n}</span>`).join(' '))}
          ${row('ann', 'anotações diferentes', r.counts.ann_changed, lst(r.b.id, r.shas.ann_changed))}
        </tbody></table>${r.ann_note ? `<div class="ai-meta">${esc(r.ann_note)}</div>` : ''}`;
    };
    mb.querySelector('#exCGo').onclick = run;
    mb.onclick = ev => { const g = ev.target.closest('[data-go]'); if (!g) return; const x = JSON.parse(g.dataset.go); A.closeModal(); A.go('explorer', {version: x.version, f: JSON.stringify(x.f)}); };
    if (other) run();
  }

  // ── semelhança (embeddings calculados nos servidores) ──
  async function simForm(fromSha) {
    let r;
    try { r = await A.api('ex_embed_list', null, qs()); } catch (e) { A.modal('Semelhança', `<div class="alert alert-danger">${esc(e.message)}</div>`, 'sm'); return; }
    indexes = r.indexes;
    const ready = indexes.filter(x => x.status === 'ready');
    const srv = (A.data?.servers || []).filter(s => s.paired);
    const mb = A.modal('Pesquisa por semelhança', `
      <div class="ai-meta mb-2">Os embeddings e os vizinhos mais próximos são calculados num servidor emparelhado (plugin <code>${esc(r.plugin)}</code>, formato <code>${esc(r.format)}</code>);
        o PK só guarda os vizinhos e responde às pesquisas. Não é preciso FiftyOne nem GPU no PK.</div>
      ${indexes.length ? `<table class="table table-sm small"><thead><tr><th>modelo</th><th>estado</th><th>imagens</th><th>criado</th></tr></thead><tbody>
        ${indexes.map(x => `<tr><td>${esc(x.model)}${x.dims ? ` <span class="ai-meta">(${x.dims} dim.)</span>` : ''}</td><td>${badge(x.status === 'ready' ? 'ready' : x.status === 'queued' ? 'queued' : 'failed')}${x.error ? ` <span class="text-danger">${esc(x.error)}</span>` : ''}${x.job_uuid ? ` <a href="#/jobs?uuid=${esc(x.job_uuid)}">tarefa</a>` : ''}</td><td>${x.count ?? '—'}</td><td>${esc(A.ago ? A.ago(x.created_at) : x.created_at)}</td></tr>`).join('')}</tbody></table>`
        : '<div class="ai-meta mb-2">Ainda não há índices de semelhança para este âmbito.</div>'}
      ${fromSha && ready.length ? `<div class="mb-2"><button class="btn btn-sm btn-primary" id="exSimGo"><i class="bi bi-stars"></i> Mostrar as semelhantes a esta imagem</button> <span class="small" id="exSimMsg"></span></div>`
        : ready.length ? '<div class="ai-meta mb-2">Abre uma imagem e escolhe «semelhantes» para filtrar a grelha pelas mais parecidas.</div>' : ''}
      ${r.can_run ? `<details ${indexes.length ? '' : 'open'}><summary class="small">Calcular um índice novo</summary><div class="row g-2 mt-1 small">
        <div class="col-md-5"><label class="form-label">Modelo de embeddings</label><input class="form-control form-control-sm" id="exEM" value="clip-vit-b32" list="exEML"><datalist id="exEML"><option value="clip-vit-b32"><option value="dinov2-small"><option value="dinov2-base"></datalist></div>
        <div class="col-md-2"><label class="form-label">Vizinhos</label><input type="number" class="form-control form-control-sm" id="exEK" value="50" min="5" max="100"></div>
        <div class="col-md-5"><label class="form-label">Servidor</label><select class="form-select form-select-sm" id="exES"><option value="">automático</option>${srv.map(s => `<option value="${s.id}" ${s.id === A.ctxServer() ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select></div></div>
        <div class="ai-meta mt-1">Precisa do pacote com o plugin <code>${esc(r.plugin)}</code> instalado no servidor (Installation Manager).</div>
        <div class="d-flex gap-2 mt-2"><button class="btn btn-sm btn-outline-primary" id="exEGo">Calcular</button><span class="small" id="exEMsg"></span></div></details>` : ''}`);
    const g = mb.querySelector('#exEGo');
    if (g) g.onclick = async () => {
      const body = Object.assign(qs(), {model: mb.querySelector('#exEM').value.trim(), k: +mb.querySelector('#exEK').value});
      const sv = mb.querySelector('#exES').value;
      if (sv) body.server_id = +sv;
      try { const x = await A.api('ex_embed_create', body); msgOk(mb.querySelector('#exEMsg'), `Tarefa <a href="#/jobs?uuid=${esc(x.index.job_uuid)}">${esc(x.index.job_uuid.slice(0, 8))}</a> (${x.images} imagens).${x.warning ? ' ' + esc(x.warning) : ''}`); }
      catch (e) { msgErr(mb.querySelector('#exEMsg'), e); }
    };
    const s = mb.querySelector('#exSimGo');
    if (s) s.onclick = () => { const it = items.find(x => x.sha256 === fromSha); A.closeModal(); setF('similar', {index_id: ready[0].id, sha256: fromSha, name: it?.name || ''}); };
  }

  // ── visualizador: imagem progressiva + anotações (SVG por cima; máscaras RLE descodificadas no browser) ──
  const hidden = new Set();   // anotações escondidas (por id), entre imagens
  let vOpts = {ann: true, labels: true, mask: false, alpha: 0.35};
  let vTok = 0;
  function rleCanvas(m, color) {   // RLE do formato PK (fundo/objecto alternados, linha a linha) → canvas reduzido (≤ 4 Mpx)
    const [h, w] = m.size || [0, 0];
    if (!h || !w || !Array.isArray(m.counts)) return null;
    const f = Math.min(1, Math.sqrt(4e6 / (w * h))), tw = Math.max(1, Math.round(w * f)), th = Math.max(1, Math.round(h * f));
    const cv = document.createElement('canvas');
    cv.width = tw; cv.height = th; cv.className = 'ovl';
    const cx = cv.getContext('2d'), im = cx.createImageData(tw, th), d = im.data;
    const c = parseInt(color.slice(1), 16), R = c >> 16 & 255, G = c >> 8 & 255, B = c & 255;
    let p = 0;
    m.counts.forEach((len, k) => {
      if (k % 2) {   // objecto: pinta os segmentos por linha
        let q = p;
        const end = p + len;
        while (q < end) {
          const y = Math.floor(q / w), x0 = q % w, x1 = Math.min(w, x0 + (end - q));
          const ty = Math.min(th - 1, Math.floor(y * f));
          for (let tx = Math.floor(x0 * f); tx < Math.max(Math.floor(x0 * f) + 1, Math.ceil(x1 * f)) && tx < tw; tx++) { const o = (ty * tw + tx) * 4; d[o] = R; d[o + 1] = G; d[o + 2] = B; d[o + 3] = 255; }
          q += x1 - x0;
        }
      }
      p += len;
    });
    cx.putImageData(im, 0, 0);
    return cv;
  }
  function annSvg(anns, W, H) {
    const lw = Math.max(1.5, Math.max(W, H) / 500), fs = Math.max(12, Math.max(W, H) / 60);
    const lab = (a, x, y) => vOpts.labels ? `<text x="${x}" y="${y}" style="font-size:${fs}px">${esc(clsName(a.class?.id))}${a.confidence != null ? ' ' + Math.round(a.confidence * 100) + '%' : ''}</text>` : '';
    const out = anns.filter(a => !hidden.has(a.id)).map(a => {
      const col = esc(clsColor(a.class?.id ?? -1)), dash = a.origin === 'model' && a.status !== 'validated' ? ` stroke-dasharray="${lw * 4} ${lw * 2}"` : '';
      const st = `fill="${col}" fill-opacity="${vOpts.alpha * 0.5}" stroke="${col}" stroke-width="${lw}"${dash}`;
      if (a.type === 'bbox' && a.bbox) { const b = a.bbox; return `<rect x="${b.x}" y="${b.y}" width="${b.w}" height="${b.h}" ${st}/>` + lab(a, b.x + lw, b.y - lw); }
      if (a.type === 'obbox' && a.obbox) { const o = a.obbox; return `<rect x="${o.cx - o.w / 2}" y="${o.cy - o.h / 2}" width="${o.w}" height="${o.h}" transform="rotate(${o.angle} ${o.cx} ${o.cy})" ${st}/>` + lab(a, o.cx - o.w / 2, o.cy - o.h / 2 - lw); }
      if (a.type === 'polygon' && a.polygons) {
        const d = a.polygons.map(p => [p.outer, ...(p.holes || [])].map(r => 'M' + r.map(q => q.join(',')).join('L') + 'Z').join(' ')).join(' ');
        const q = a.polygons[0].outer[0];
        return `<path d="${d}" fill-rule="evenodd" ${st}/>` + lab(a, q[0], q[1] - lw);
      }
      if (a.type === 'keypoints' && a.keypoints) {
        const pts = a.keypoints.filter(k => k.v > 0 && k.x != null);
        return pts.map(k => `<circle cx="${k.x}" cy="${k.y}" r="${lw * 2.5}" fill="${col}" stroke="#fff" stroke-width="${lw / 2}" ${k.v === 1 ? 'fill-opacity="0.4"' : ''}><title>${esc(k.name)}</title></circle>`).join('') + (pts[0] ? lab(a, pts[0].x, pts[0].y - lw * 3) : '');
      }
      return '';
    }).join('');
    return `<svg viewBox="0 0 ${W} ${H}" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">${out}</svg>`;
  }
  function annRow(a) {
    const g = a.bbox ? `${Math.round(a.bbox.w)}×${Math.round(a.bbox.h)}` : a.obbox ? `${Math.round(a.obbox.w)}×${Math.round(a.obbox.h)} ∠${a.obbox.angle}°` : a.polygons ? `${a.polygons.reduce((s, p) => s + p.outer.length, 0)} vértices${a.polygons.some(p => p.holes?.length) ? ' + buracos' : ''}`
      : a.keypoints ? `${a.keypoints.length} pontos` : a.mask ? (a.mask.counts ? 'RLE' : 'ficheiro ' + (a.mask.encoding || '')) : a.count != null ? `contagem ${esc(JSON.stringify(a.count))}` : a.attributes ? esc(Object.entries(a.attributes).map(([k, v]) => k + '=' + v).join(', ')).slice(0, 80) : a.relation ? 'relação' : '';
    const drawable = ['bbox', 'obbox', 'polygon', 'keypoints', 'mask'].includes(a.type);
    return `<label class="d-flex gap-1 align-items-start border-bottom py-1">${drawable ? `<input type="checkbox" class="form-check-input mt-1" data-ann="${esc(a.id)}" ${hidden.has(a.id) ? '' : 'checked'}>` : '<span style="width:1em"></span>'}
      <span class="dot mt-1" style="width:10px;height:10px;border-radius:50%;flex:none;background:${esc(clsColor(a.class?.id ?? -1))}"></span>
      <span>${annBox(a) ? `<a href="#" class="float-end ms-1" data-vis-ann="${esc(a.id)}" title="Encontrar objectos visualmente semelhantes (inclui outros datasets)"><i class="bi bi-image-alt"></i></a>` : ''}<b>${esc(a.class ? clsName(a.class.id) : (TYPES[a.type] || a.type))}</b> <span class="ai-meta">${esc(TYPES[a.type] || a.type)}</span> ${g}<br>
        <span class="ai-meta">${esc(ORIG[a.origin] || a.origin)}${a.model ? ' ' + esc(a.model.name + (a.model.version ? ' ' + a.model.version : '')) : ''}${a.confidence != null ? ' · ' + Math.round(a.confidence * 100) + '%' : ''} · ${esc(REV[a.status] || a.status || '')}${a.author?.name ? ' · ' + esc(a.author.name) : ''}</span></span></label>`;
  }
  // pesquisa visual (DINOv3 + FAISS nos servidores): biblioteca carregada a pedido
  const annBox = a => {
    if (!a) return null;
    if (a.bbox) return [a.bbox.x, a.bbox.y, a.bbox.x + a.bbox.w, a.bbox.y + a.bbox.h];
    const pts = a.polygons ? a.polygons.flatMap(p => p.outer || []) : a.obbox?.corners || [];
    if (!pts.length) return null;
    const xs = pts.map(p => p[0] ?? p.x), ys = pts.map(p => p[1] ?? p.y);
    return [Math.min(...xs), Math.min(...ys), Math.max(...xs), Math.max(...ys)];
  };
  const visCtx = () => ({scope: qs(), dataset_id: S.dataset_id || null, server_id: A.ctxServer(), canRun: can('run'), open: sha => { const j = items.findIndex(x => x.sha256 === sha); if (j >= 0) viewer(j); else setF('q', sha); }});
  async function visSearch(q) { try { await A.lib('explorer_vis', 'explorer'); } catch (e) { return A.toast ? A.toast(e.message) : alert(e.message); } window.AIIMG_VIS.open(q, visCtx()); }
  // tarefa de anotação e revisão (Tasks & Review): distribui as imagens e acompanha o estado de cada uma
  async function mkTask() {
    const WF = await A.wf();
    return WF.createTask({version_id: S.id, body: pickBody(), count: selAll ? total : sel.size, done: r => msgOk(el.querySelector('#mdMsg'),
      `Tarefa «${esc(r.task.name)}» criada com ${r.task.total} imagens${r.skipped ? ` (${r.skipped} já estavam noutra tarefa aberta)` : ''}: <a href="#/tasks?task=${r.task.id}">abrir em Tasks &amp; Review</a>.`)});
  }
  // mapa de embeddings (ECharts): a selecção de pontos passa para a selecção da grelha e daí para subconjunto/tarefa de revisão
  const projCtx = () => Object.assign(visCtx(), {version_id: S.kind === 'version' ? S.id : null, classes: S.classes || [], useSelection: (shas, then) => {
    sel = new Set(shas.slice(0, 5000)); selAll = null;
    cards.forEach((c, i) => { const on = sel.has(items[i]?.sha256); c.classList.toggle('sel', on); const k = c.querySelector('.chk'); if (k) k.checked = on; });
    drawSel();
    if (then === 'subset') subsetForm(); else if (then === 'task') mkTask();
  }});
  async function projOpen() { try { await A.lib('explorer_proj', 'explorer'); } catch (e) { return A.toast ? A.toast(e.message) : alert(e.message); } window.AIIMG_PROJ.open(projCtx()); }
  async function visManage() { try { await A.lib('explorer_vis', 'explorer'); } catch (e) { return A.toast ? A.toast(e.message) : alert(e.message); } window.AIIMG_VIS.manage(visCtx()); }
  async function viewer(i) {
    const it0 = items[i];
    if (!it0) return;
    const mb = A.modal(it0.name || it0.sha256, '<div class="ai-meta">A carregar…</div>', 'xl'), tok = String(++vTok);
    mb.dataset.vtok = tok;
    let it;
    try { it = await A.api('ex_item', null, Object.assign(qs(), {sha256: it0.sha256})); } catch (e) { if (mb.dataset.vtok === tok) mb.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    if (mb.dataset.vtok !== tok) return;   // entretanto abriu-se outra imagem (ou outro modal)
    const V = it.v, th = V.thumb, pv = V.preview, ms = V.msi, mk = V.mask, ti = V.tiles, meta = V.meta?.meta;
    const anns = it.annotations || [], W = it.width || meta?.width, H = it.height || meta?.height;
    const base = pv.status === 'ready' ? pv.url : th.status === 'ready' ? th.url : it.browser_native && it.size < 30e6 ? it.original : null;
    const cov = it0.ann ? `<span class="badge" style="background:${COV[it0.ann.cov]?.[1]}">${esc(COV[it0.ann.cov]?.[0] || it0.ann.cov)}</span>${it0.ann.cov_explicit ? '' : ' <span class="ai-meta">(implícita: sem registo de cobertura — não quer dizer sem objectos)</span>'}` : '';
    const ready = indexes.some(x => x.status === 'ready');
    mb.innerHTML = `<div class="d-flex flex-wrap gap-2 mb-2 small align-items-center">
        <button class="btn btn-sm btn-outline-secondary" data-nav="-1" ${i ? '' : 'disabled'} title="anterior (←)"><i class="bi bi-chevron-left"></i></button>
        <button class="btn btn-sm btn-outline-secondary" data-nav="1" ${i < total - 1 ? '' : 'disabled'} title="seguinte (→)"><i class="bi bi-chevron-right"></i></button>
        <span class="ai-meta">${i + 1} / ${total}</span>
        <label class="form-check form-check-inline ms-2"><input class="form-check-input" type="checkbox" data-vo="sel" ${sel.has(it.sha256) ? 'checked' : ''}><span class="form-check-label">seleccionada</span></label>
        ${anns.length && W ? `<label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" data-vo="ann" ${vOpts.ann ? 'checked' : ''}><span class="form-check-label">anotações</span></label>
          <label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" data-vo="labels" ${vOpts.labels ? 'checked' : ''}><span class="form-check-label">rótulos</span></label>
          <input type="range" min="0" max="1" step="0.05" value="${vOpts.alpha}" data-vo="alpha" title="opacidade" style="width:70px">` : ''}
        ${mk?.status === 'ready' && mk.overlay ? `<label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" data-vo="mask" ${vOpts.mask ? 'checked' : ''}><span class="form-check-label">máscara rasterizada</span></label>` : ''}
        <span class="ms-auto d-flex flex-wrap gap-1">
        ${ti.status === 'ready' ? '<button class="btn btn-sm btn-outline-primary" data-mode="tiles"><i class="bi bi-zoom-in"></i> resolução total</button>' : ''}
        ${ti.status !== 'ready' && V.webp.status === 'ready' ? '<button class="btn btn-sm btn-outline-primary" data-mode="full"><i class="bi bi-arrows-fullscreen"></i> resolução total</button>' : ''}
        ${ms.status === 'ready' ? '<button class="btn btn-sm btn-outline-secondary" data-mode="msi"><i class="bi bi-palette"></i> multiespectral</button>' : ''}
        <button class="btn btn-sm btn-outline-secondary" data-act="simv" ${ready ? '' : 'title="sem índice de semelhança pronto"'}><i class="bi bi-stars"></i> semelhantes</button>
        <button class="btn btn-sm btn-outline-secondary" data-act="visv" title="Pesquisa visual por exemplos (DINOv3), também noutros datasets"><i class="bi bi-image-alt"></i> visual</button>
        <a class="btn btn-sm btn-outline-secondary" href="${esc(it.original)}" target="_blank" rel="noopener"><i class="bi bi-download"></i> original (${kb(it.size)})</a></span></div>
      <div class="row g-2"><div class="col-lg-9"><div class="ai-ex-view" id="exView">${base ? `<div class="ai-ex-stage" id="exStage"><img class="base ${pv.status === 'ready' ? '' : 'lo'}" src="${esc(th.status === 'ready' ? th.url : base)}" alt=""></div>`
          : '<div class="ai-meta p-5 text-white-50">Sem pré-visualização: prepara as imagens (miniatura/pré-visualização) ou abre o original.</div>'}</div></div>
        <div class="col-lg-3 small"><div class="ai-ex-anns">
          <div class="mb-1">${cov}</div>
          ${anns.length ? `<div class="ai-meta mb-1">${anns.length} anotação(ões)${anns.some(a => a.origin === 'model' && a.status !== 'validated') ? ' · tracejado: propostas de modelo por validar' : ''}</div>${anns.map(annRow).join('')}`
            : S.kind === 'version' && !S.aggregate ? '<div class="ai-meta">Sem anotações nesta imagem (o que <b>não</b> quer dizer que não tenha objectos, salvo cobertura «verificada sem objectos»).</div>' : S.aggregate ? '<div class="ai-meta">Agregado: as anotações vêem-se na versão de origem.</div>' : '<div class="ai-meta">Colecção: as anotações pertencem aos datasets.</div>'}
          <h6 class="mt-3 mb-1 small text-uppercase ai-meta">Tags</h6><div id="exVT">${(it.tags || []).map(t => `<span class="ai-ex-chip me-1">${esc(t)}${can('annotate') ? ` <button data-vtrm="${esc(t)}"><i class="bi bi-x"></i></button>` : ''}</span>`).join('') || '<span class="ai-meta">—</span>'}</div>
          ${can('annotate') ? '<div class="input-group input-group-sm mt-1"><input class="form-control" id="exVTA" placeholder="nova tag"><button class="btn btn-outline-secondary" data-act="vtadd">+</button></div>' : ''}
          ${S.kind === 'version' && !S.aggregate ? '<h6 class="mt-3 mb-1 small text-uppercase ai-meta">Fluxo de revisão</h6><div id="exWf"><span class="ai-meta">…</span></div>' : ''}
          <h6 class="mt-3 mb-1 small text-uppercase ai-meta">Imagem</h6>
          <div><span class="ai-meta">sha256</span> <code style="word-break:break-all">${esc(it.sha256)}</code></div>
          <div><span class="ai-meta">dimensões</span> ${W ? `${W} × ${H}` : '?'} · ${kb(it.size)} · ${esc(it.ctype)}</div>
          ${it.split && it.split !== 'none' ? `<div><span class="ai-meta">split</span> ${esc(SPL[it.split] || it.split)}</div>` : ''}
          <div><span class="ai-meta">origem</span> colecção <a href="#/explorer?collection=${it.collection.id}">${esc(it.collection.name)}</a>${it.campaign ? ' · ' + esc(it.campaign) : ''}${it.site ? ' · ' + esc(it.site) : ''}${it.acq_date ? ' · ' + esc(it.acq_date) : ''}</div>
          ${it.video ? `<div><span class="ai-meta">vídeo</span> ${esc(it.video)}${it.frame != null ? ' #' + it.frame : ''}</div>` : ''}
          ${mk?.status === 'ready' ? `<div><span class="ai-meta">máscara</span> ${Object.entries(mk.pixels || {}).map(([c, n]) => `${esc(c)}: ${n} px`).join(' · ') || 'sem píxeis pintados'}</div>` : ''}
          <div class="mt-1">${VAR.map(v => `<span class="me-1 d-inline-block" title="${esc(V[v]?.error || '')}">${esc(v)} ${badge(V[v]?.status === 'none' || V[v]?.status === 'n/a' ? 'skipped' : V[v]?.status)}</span>`).join('')}</div>
          ${meta || Object.keys(it.item_meta || {}).length ? `<details class="mt-2"><summary>Metadados</summary><pre class="small mb-0" style="max-height:220px;overflow:auto">${esc(JSON.stringify(Object.assign({}, it.item_meta, meta ? {preparados: meta} : {}), null, 1))}</pre></details>` : ''}
        </div></div></div>`;
    const view = mb.querySelector('#exView'), stage = mb.querySelector('#exStage'), img = stage?.querySelector('img.base');
    const overlays = () => {   // as anotações acompanham a imagem (o stage tem o tamanho dela)
      if (!stage) return;
      stage.querySelectorAll('svg,.ovl').forEach(x => x.remove());
      if (vOpts.mask && mk?.overlay) { const o = document.createElement('img'); o.className = 'ovl'; o.src = mk.overlay; o.style.opacity = Math.max(0.3, vOpts.alpha + 0.3); stage.appendChild(o); }
      if (!vOpts.ann || !W || !H) return;
      anns.filter(a => a.type === 'mask' && a.mask?.counts && !hidden.has(a.id)).forEach(a => { const c = rleCanvas(a.mask, clsColor(a.class?.id ?? -1)); if (c) { c.style.opacity = vOpts.alpha + 0.15; stage.appendChild(c); } });
      stage.insertAdjacentHTML('beforeend', annSvg(anns, W, H));
    };
    if (img && pv.status === 'ready' && th.status === 'ready') {   // progressivo: miniatura (já em cache) → 1024 px
      const hi = new Image();
      hi.decoding = 'async';
      hi.onload = () => { if (img.isConnected) { img.src = pv.url; img.classList.remove('lo'); } };
      hi.src = pv.url;
    }
    overlays();
    if (S.kind === 'version' && !S.aggregate) {   // estado na tarefa, propostas, comentários e origem das anotações (tasks_lib.js)
      const wfBox = mb.querySelector('#exWf'), cm = Object.fromEntries((S.classes || []).map(c => [c.id, c.name]));
      Promise.all([A.wf(), A.api('wf_image', null, {version_id: S.id, sha256: it.sha256})]).then(([WF, r]) => {
        if (wfBox?.isConnected) WF.studioBar(wfBox, {version_id: S.id, sha256: it.sha256, workflow: r.workflow, classes: cm, reload: () => { viewer(i); reload(true); }});
      }).catch(() => { if (wfBox) wfBox.textContent = '—'; });
    }
    const tagReq = async (add, remove) => {
      try { await A.api('ex_tag', Object.assign(qs(), {shas: [it.sha256], add, remove})); viewer(i); reload(true); }
      catch (e) { A.toast ? A.toast(e.message) : alert(e.message); }
    };
    mb.onchange = mb.oninput = ev => {
      const t = ev.target;
      if (t.dataset.ann) { if (t.checked) hidden.delete(t.dataset.ann); else hidden.add(t.dataset.ann); overlays(); return; }
      const o = t.dataset.vo;
      if (!o) return;
      if (o === 'sel') { toggle(i, t.checked); lastClick = i; drawSel(); return; }
      vOpts[o] = o === 'alpha' ? +t.value : t.checked;
      overlays();
    };
    mb.onclick = ev => {
      const n = ev.target.closest('[data-nav]');
      if (n) { const j = i + +n.dataset.nav; if (j >= items.length && next !== null) more(j + 1).then(() => viewer(j)); else viewer(j); return; }
      const r = ev.target.closest('[data-vtrm]');
      if (r) return tagReq([], [r.dataset.vtrm]);
      const b = ev.target.closest('[data-act]');
      if (b?.dataset.act === 'vtadd') { const v = mb.querySelector('#exVTA').value.trim(); if (v) tagReq([v], []); return; }
      if (b?.dataset.act === 'simv') return simForm(it.sha256);
      if (b?.dataset.act === 'visv') return visSearch({sha256: it.sha256, dataset_id: S.dataset_id || null});
      const vb = ev.target.closest('[data-vis-ann]');
      if (vb) { ev.preventDefault(); ev.stopPropagation(); const a = anns.find(x => x.id === vb.dataset.visAnn); const bx = annBox(a); if (bx) visSearch({sha256: it.sha256, dataset_id: S.dataset_id || null, box: bx, ann_uid: a.uid || a.id}); return; }
      const m = ev.target.closest('[data-mode]');
      if (!m) return;
      const mode = m.dataset.mode;
      if (mode === 'tiles') return tileView(view, ti.tiles, ti.url);
      const src = mode === 'full' ? V.webp.url : ms.url;
      if (!img) return;
      img.classList.add('lo');
      const hi = new Image();
      hi.decoding = 'async';
      hi.onload = () => { if (img.isConnected) { img.src = src; img.classList.remove('lo'); } };
      hi.src = src;
    };
  }
  document.addEventListener('keydown', ev => {   // ← → no visualizador
    if (!el || !A.modalOpen() || !document.getElementById('exView') || ['INPUT', 'TEXTAREA', 'SELECT'].includes(ev.target.tagName)) return;
    const b = document.querySelector(`#aiModalBody [data-nav="${ev.key === 'ArrowLeft' ? -1 : ev.key === 'ArrowRight' ? 1 : 0}"]`);
    if (b && !b.disabled) { ev.preventDefault(); b.click(); }
  });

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
    const c = ev.target.closest('.ai-ex-card');
    if (c) return onCard(ev, c);
    const u = ev.target.closest('[data-unf]');
    if (u) return setF(u.dataset.unf, null);
    const b = ev.target.closest('[data-act]');
    if (!b) return;
    const a = b.dataset.act;
    if (a === 'prep') return prepForm();
    if (a === 'reload') return reload(true);
    if (a === 'cfg') return cfgForm();
    if (a === 'clearF') { F = {}; saveF(); return reload(false); }
    if (a === 'selall') return selectAll();
    if (a === 'clearsel') { sel = new Set(); selAll = null; cards.forEach(x => { x.classList.remove('sel'); x.querySelector('.chk').checked = false; }); return drawSel(); }
    if (a === 'onlysel') { if (sel.size > 300) { msgErr(el.querySelector('#mdMsg'), 'Mais de 300 seleccionadas: usa tags («Tags») e filtra por elas.'); return; } return setF('shas', [...sel]); }
    if (a === 'tags') return tagsForm();
    if (a === 'send') return sendForm(b.dataset.p);
    if (a === 'mktask') return mkTask();
    if (a === 'batch') return batchForm();
    if (a === 'subset') return subsetForm();
    if (a === 'compare') return compareForm();
    if (a === 'sim') return simForm(null);
    if (a === 'vis') return visManage();
    if (a === 'proj') return projOpen();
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
    const t = ev.target, d = t.dataset;
    if (d.k === 'version') return A.go('explorer', Object.assign({version: t.value}, nF() ? {f: JSON.stringify(F)} : {}));
    if (d.k === 'cell') { cell = +t.value; localStorage.setItem('aiExCell', cell); cards.forEach(x => x.remove()); cards.clear(); return drawGrid(); }
    if (d.k === 'presence') { delete F.in_version; delete F.not_in_version; const [k, v] = t.value.split(':'); return setF(k === 'in' ? 'in_version' : 'not_in_version', v ? +v : null); }
    if (d.fk) { const cur = new Set((F[d.fk] || []).map(String)); if (t.checked) cur.add(d.fv); else cur.delete(d.fv); return setF(d.fk, [...cur].map(x => d.fk === 'classes' || d.fk === 'collections' ? +x : x)); }
    if (d.fb === 'untagged') return setF('untagged', t.checked || null);
    if (d.fb === 'annotated') return setF('annotated', t.checked ? false : null);
    if (d.fb === 'wf_none') return setF('wf_none', t.checked || null);
    if (d.fb === 'wf_me') return setF('wf_assignee', t.checked ? 'me' : null);
    if (d.fs) return setF(d.fs, F[d.fs] === t.value ? null : t.value);
    if (d.fn) return setF(d.fn, t.value === '' ? null : +t.value);
    if (d.fd) return setF(d.fd, t.value || null);
    if (d.fl) return setF('format', t.value.split(',').map(x => x.trim()).filter(Boolean));
  }
  function onInput(ev) {
    if (ev.target.id === 'exQ') setF('q', ev.target.value.trim() || null);
  }

  A.register('explorer', {render, destroy});
})();
