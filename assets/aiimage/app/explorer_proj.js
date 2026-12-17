// AI Image → Data Explorer → mapa de embeddings (projecção 2D interactiva).
// Biblioteca do módulo explorer (A.lib('explorer_proj', 'explorer')); API em api/aiimage_embeddings.php (emb_project, emb_projections, emb_projection_data).
// A projecção (PCA ou UMAP), os clusters, os outliers, as suspeitas de classe errada e a semelhança entre classes são calculados num servidor de
// processamento (plugin pkdino.project) e guardados como resultado derivado versionado no MinIO; o PK só transmite o ficheiro e o browser desenha-o
// com Apache ECharts (jsDelivr). Os atributos de origem/estado/confiança/modelo são o instantâneo do momento em que os embeddings foram calculados.
//   AIIMG_PROJ.open(ctx)   ctx = {scope, dataset_id, server_id, canRun, classes:[{id,name,color}], open(sha), useSelection(shas, 'subset'|'task'|null), version_id?}
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  const ECH = 'https://cdn.jsdelivr.net/npm/echarts@5.5.1/dist/echarts.min.js';
  const PAL = ['#4363d8', '#e6194b', '#3cb44b', '#f58231', '#911eb4', '#46a3a3', '#f032e6', '#9a6324', '#808000', '#000075', '#e6a700', '#008080', '#800000', '#6b8e23', '#c0392b', '#2980b9'];
  const GREY = '#b0b5bb';
  const thumb = sha => `api/aiimage.php?action=md_get&s=${encodeURIComponent(sha)}&v=thumb`;
  const KIND = {image: 'imagem', object: 'objecto', roi: 'região'};
  const ST = {ready: ['success', 'pronta'], queued: ['info text-dark', 'em curso'], failed: ['danger', 'falhou']};
  const badge = s => { const [c, t] = ST[s] || ['secondary', s]; return `<span class="badge bg-${c}">${t}</span>`; };
  let echartsP = null;
  const loadEcharts = () => window.echarts ? Promise.resolve() : echartsP || (echartsP = new Promise((ok, ko) => {
    const s = document.createElement('script');
    s.src = ECH; s.crossOrigin = 'anonymous'; s.onload = ok;
    s.onerror = () => { echartsP = null; ko(new Error('Não foi possível carregar o Apache ECharts (jsDelivr). Verifica a ligação à Internet do browser.')); };
    document.head.appendChild(s);
  }));

  function modes(P, ctx) {
    const C = P.columns, cn = id => (ctx.classes || []).find(c => c.id === id)?.name ?? ('#' + id);
    const cat = (name, f, colorOf) => ({name, type: 'cat', f, colorOf});
    const num = (name, f, lo, hi) => ({name, type: 'num', f, lo, hi});
    const tab = (col, key) => i => (C[col][i] >= 0 ? P.categories[key][C[col][i]] : null);
    const M = {
      class: cat('classe', i => C.cls[i] == null ? null : cn(C.cls[i]), lab => { const c = (ctx.classes || []).find(x => cn(x.id) === lab); return c?.color; }),
      dataset: cat('dataset', i => C.ds[i] == null ? null : 'dataset ' + C.ds[i]),
      origin: cat('origem', tab('origin', 'origin')),
      model: cat('modelo', tab('model', 'model')),
      status: cat('estado de validação', tab('status', 'status')),
      kind: cat('tipo', i => KIND[P.kinds[C.kind[i]]] || P.kinds[C.kind[i]]),
      run: cat('execução de embeddings', i => 'execução ' + String(P.runs[C.run[i]]).slice(0, 8)),
      suspect: cat('suspeita de classe errada', i => C.sus[i] ? 'suspeita' : 'normal', lab => lab === 'suspeita' ? '#e6194b' : GREY)
    };
    if (P.clusters.length) M.cluster = cat('cluster', i => C.clu[i] >= 0 ? 'cluster ' + C.clu[i] : null);
    M.confidence = num('confiança', i => C.confidence[i], 0, 1);
    M.outlier = num('outlier (z robusto)', i => C.oz[i], 0, Math.max(4, ...C.oz.filter(v => isFinite(v))));
    return M;
  }

  async function open(ctx) {
    ctx = ctx || {};
    const mb = A.modal('Mapa de embeddings', '<div class="ai-meta">A carregar…</div>', 'xl');
    mb.parentElement?.classList?.add('ai-proj-modal');
    const state = {stop: false, chart: null, P: null, sel: [], vid: null};
    let S;
    try {
      const ix = await A.api('emb_indexes', null, {});
      const vs = ix.indexes.flatMap(i => i.versions.filter(v => v.status === 'ready').map(v => Object.assign({index: i}, v)));
      S = {vs};
    } catch (e) { mb.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    if (!S.vs.length) { mb.innerHTML = '<div class="alert alert-warning small">Ainda não há nenhum índice de embeddings pronto. Cria embeddings e um índice em «Pesquisa visual».</div>'; return; }
    mb.innerHTML = `
      <div class="d-flex flex-wrap gap-2 align-items-end small mb-2">
        <div><label class="form-label mb-0">Índice</label><select class="form-select form-select-sm" id="pjV">${S.vs.map(v => `<option value="${v.id}">${esc(v.index.name)} v${v.version} · ${esc(v.model.id)} · ${v.count ?? '?'} vectores</option>`).join('')}</select></div>
        <div><label class="form-label mb-0">Projecção</label><select class="form-select form-select-sm" id="pjP"></select></div>
        <div><label class="form-label mb-0">Colorir por</label><select class="form-select form-select-sm" id="pjC"></select></div>
        <details class="ms-auto"><summary class="btn btn-sm btn-outline-primary">Nova projecção…</summary>
          <div class="border rounded bg-body p-2 position-absolute shadow" style="z-index:5;width:480px;right:1rem"><div class="row g-2">
            <div class="col-4"><label class="form-label">Método</label><select class="form-select form-select-sm" id="npM"><option value="pca">PCA</option><option value="umap">UMAP</option></select></div>
            <div class="col-4"><label class="form-label">Pontos (máx.)</label><input type="number" id="npN" class="form-control form-control-sm" value="50000" min="10" max="200000"></div>
            <div class="col-4"><label class="form-label">Clusters (k-means)</label><input type="number" id="npK" class="form-control form-control-sm" value="8" min="0" max="200"></div>
            <div class="col-4"><label class="form-label">Vizinhos (k)</label><input type="number" id="npV" class="form-control form-control-sm" value="10" min="2" max="100"></div>
            <div class="col-4"><label class="form-label">Outlier z</label><input type="number" id="npZ" class="form-control form-control-sm" value="3" step="0.5" min="0.5" max="20"></div>
            <div class="col-4"><label class="form-label">Tipos</label><select class="form-select form-select-sm" id="npT"><option value="">todos</option><option value="image">imagens</option><option value="object">objectos</option></select></div>
            <div class="col-4 um"><label class="form-label">UMAP: vizinhos</label><input type="number" id="npUN" class="form-control form-control-sm" value="15" min="2" max="200"></div>
            <div class="col-4 um"><label class="form-label">UMAP: dist. mín.</label><input type="number" id="npUD" class="form-control form-control-sm" value="0.1" step="0.05" min="0" max="1"></div>
            <div class="col-12 d-flex gap-2 align-items-center"><button class="btn btn-sm btn-primary" id="npGo" ${ctx.canRun ? '' : 'disabled title="precisa da capacidade «run»"'}>Calcular num servidor</button><span id="npMsg" class="small"></span></div>
            <div class="col-12 ai-meta">Corre num servidor emparelhado (nunca no PK) e fica guardada como versão imutável no MinIO. O UMAP precisa de <code>umap-learn</code> no servidor (receita «dinov3»); o PCA não.</div>
          </div></div></details>
      </div>
      <div id="pjBody"><div class="ai-meta p-4">Escolhe ou calcula uma projecção.</div></div>`;
    const $ = s => mb.querySelector(s);
    const um = () => mb.querySelectorAll('.um').forEach(x => x.style.display = $('#npM').value === 'umap' ? '' : 'none');
    $('#npM').onchange = um; um();
    let plist = [];
    const loadList = async (pick) => {
      state.vid = +$('#pjV').value;
      try { plist = (await A.api('emb_projections', null, {version_id: state.vid})).projections; } catch (e) { $('#pjBody').innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
      $('#pjP').innerHTML = plist.map(p => `<option value="${esc(p.uuid)}">p${p.rev} · ${p.method.toUpperCase()}${p.params.clusters ? ' · ' + p.params.clusters + ' clusters' : ''} · ${p.status === 'ready' ? 'pronta' : p.status === 'queued' ? 'em curso' : 'falhou'} · ${esc(p.created_at)}</option>`).join('') || '<option value="">(nenhuma)</option>';
      if (pick) $('#pjP').value = pick;
      show();
      if (plist.some(p => p.status === 'queued')) setTimeout(() => { if (mb.isConnected && !state.stop && $('#pjV')) loadList($('#pjP').value); }, 6000);
    };
    $('#pjV').onchange = () => loadList();
    $('#pjP').onchange = () => show();
    $('#npGo').onclick = async () => {
      const b = {version_id: +$('#pjV').value, params: {method: $('#npM').value, max_points: +$('#npN').value, clusters: +$('#npK').value, k: +$('#npV').value, z: +$('#npZ').value}};
      if ($('#npT').value) b.params.kinds = [$('#npT').value];
      if (b.params.method === 'umap') { b.params.n_neighbors = +$('#npUN').value; b.params.min_dist = +$('#npUD').value; }
      if (ctx.server_id) b.server_id = ctx.server_id;
      try { const r = await A.api('emb_project', b); const m = $('#npMsg'); m.className = 'small text-success'; m.textContent = `Projecção p${r.rev} em curso${r.warning ? ' — ' + r.warning : ''}`; $('#npGo').closest('details').open = false; loadList(r.uuid); }
      catch (e) { const m = $('#npMsg'); m.className = 'small text-danger'; m.textContent = e.message; }
    };
    state.stop = false;
    const show = async () => {
      const body = $('#pjBody'), uuid = $('#pjP').value, p = plist.find(x => x.uuid === uuid);
      if (state.chart) { state.chart.dispose(); state.chart = null; }
      if (!p) { body.innerHTML = '<div class="ai-meta p-4">Ainda não há projecções deste índice. Usa «Nova projecção…».</div>'; return; }
      if (p.status === 'queued') { body.innerHTML = `<div class="p-4"><span class="spinner-border spinner-border-sm"></span> A calcular num servidor… <a href="#/jobs?uuid=${esc(p.job_uuid)}">tarefa</a></div>`; return; }
      if (p.status === 'failed') { body.innerHTML = `<div class="alert alert-danger">${esc(p.error || 'falhou')} <a href="#/jobs?uuid=${esc(p.job_uuid)}">ver tarefa</a></div>`; return; }
      body.innerHTML = '<div class="p-4"><span class="spinner-border spinner-border-sm"></span> A carregar a projecção…</div>';
      try {
        const [P] = await Promise.all([A.api('emb_projection_data', null, {uuid}), loadEcharts()]);
        if (!body.isConnected || $('#pjP').value !== uuid) return;
        state.P = P; state.sel = [];
        view(body, P, ctx, state, p);
      } catch (e) { body.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; }
    };
    loadList();
    const obs = new MutationObserver(() => { if (!mb.isConnected) { state.stop = true; state.chart?.dispose(); obs.disconnect(); } });
    obs.observe(document.body, {childList: true, subtree: true});
  }

  function view(body, P, ctx, state, meta) {
    const C = P.columns, M = modes(P, ctx), N = P.n;
    const inScope = i => !ctx.dataset_id || C.ds[i] === ctx.dataset_id;
    const mb = body.closest('.modal-body') || body.parentElement;
    const mode0 = localStorage.getItem('aiPjColor');
    const sel0 = document.querySelector('#pjC');
    sel0.innerHTML = Object.entries(M).map(([k, m]) => `<option value="${k}">${esc(m.name)}</option>`).join('');
    sel0.value = M[mode0] ? mode0 : 'class';
    body.innerHTML = `
      <div class="ai-meta mb-1">${meta.method.toUpperCase()} · ${P.n}${P.sampled ? ' de ' + P.n_total : ''} pontos · modelo ${esc(P.index.model.id)} ${esc(P.index.model.version)} · ${esc(P.index.params.pooling)} · ${P.index.params.size}px
        ${P.explained ? ' · variância explicada ' + P.explained.map(v => (v * 100).toFixed(1) + '%').join(' + ') : ''} · ${P.elapsed_s} s no servidor · versão imutável p${meta.rev}${P.sampled ? ' · <b>amostra</b> (aumenta «Pontos» para ver tudo)' : ''}
        <br>Origem, estado, confiança e modelo são o instantâneo do momento do cálculo dos embeddings.</div>
      <div class="row g-2">
        <div class="col-lg-8"><div id="pjChart" style="height:560px;border:1px solid var(--bs-border-color);border-radius:6px"></div>
          <div class="ai-meta mt-1">Roda do rato = zoom · arrastar com a ferramenta de selecção (rectângulo ou laço, no canto) = escolher um grupo · clicar numa lista à direita = escolher esse grupo.</div></div>
        <div class="col-lg-4 small">
          <ul class="nav nav-tabs nav-sm" id="pjTabs">${['sel:Selecção', 'clu:Clusters', 'out:Outliers', 'sus:Classes suspeitas', 'cls:Classes parecidas'].map((t, i) => { const [k, n] = t.split(':'); return `<li class="nav-item"><a href="#" class="nav-link py-1 px-2 ${i ? '' : 'active'}" data-tab="${k}">${n}</a></li>`; }).join('')}</ul>
          <div id="pjPanel" class="pt-2" style="max-height:520px;overflow:auto"></div></div></div>`;
    const el = body.querySelector('#pjChart'), panel = body.querySelector('#pjPanel');
    const chart = state.chart = echarts.init(el);
    let tab = 'sel', shown = 48, seriesIdx = [];
    const modeSel = document.querySelector('#pjC');
    const tipHtml = i => {
      const m = [`<b>${esc(M.class.f(i) || '—')}</b> · ${KIND[P.kinds[C.kind[i]]] || ''}`, `dataset ${C.ds[i] ?? '—'}`];
      if (M.origin && M.origin.f(i)) m.push('origem ' + esc(M.origin.f(i)));
      if (M.status && M.status.f(i)) m.push(esc(M.status.f(i)));
      if (M.model && M.model.f(i)) m.push('modelo ' + esc(M.model.f(i)));
      if (C.confidence[i] != null) m.push('conf. ' + (C.confidence[i] * 100).toFixed(0) + '%');
      m.push('outlier z ' + C.oz[i]);
      if (C.clu[i] >= 0) m.push('cluster ' + C.clu[i]);
      if (C.sus[i]) m.push(`<span style="color:#e6194b">suspeita: parece «${esc(ctxClass(C.sug[i]))}» (${Math.round(C.sus[i] * 100)}% dos vizinhos)</span>`);
      return `<div style="max-width:230px"><img src="${thumb(C.sha[i])}" style="width:210px;max-height:150px;object-fit:contain;background:#222"><br>${m.join('<br>')}</div>`;
    };
    const ctxClass = id => (ctx.classes || []).find(c => c.id === id)?.name ?? ('#' + id);
    const selSeries = () => ({id: '__sel', name: 'selecção', type: 'scatter', z: 10, silent: true, symbolSize: 11, itemStyle: {color: 'rgba(0,0,0,0)', borderColor: '#000', borderWidth: 1.5}, data: state.sel.map(i => [C.x[i], C.y[i], i]), tooltip: {show: false}});
    const draw = () => {
      const key = modeSel.value, m = M[key];
      localStorage.setItem('aiPjColor', key);
      const base = {type: 'scatter', symbolSize: N > 20000 ? 4 : 6, large: N > 5000, largeThreshold: 5000, itemStyle: {opacity: 0.8}, emphasis: {focus: 'none'}};
      let series = [], extra = {};
      seriesIdx = [];
      if (m.type === 'cat') {
        const groups = new Map();
        for (let i = 0; i < N; i++) { const l = m.f(i) ?? '—'; (groups.get(l) || groups.set(l, []).get(l)).push(i); }
        const labels = [...groups.keys()].sort((a, b) => groups.get(b).length - groups.get(a).length);
        series = labels.map((l, n) => Object.assign({}, base, {name: l + ' (' + groups.get(l).length + ')', data: groups.get(l).map(i => [C.x[i], C.y[i], i]),
          itemStyle: {opacity: 0.8, color: l === '—' ? GREY : (m.colorOf && m.colorOf(l)) || PAL[n % PAL.length]}}));
        extra.legend = {type: 'scroll', top: 0, textStyle: {fontSize: 11}};
      } else {
        const have = [], none = [];
        for (let i = 0; i < N; i++) { const v = m.f(i); (v == null ? none : have).push([C.x[i], C.y[i], i, v]); }
        series = [Object.assign({}, base, {name: m.name, data: have}), Object.assign({}, base, {name: 'sem valor', data: none, itemStyle: {color: GREY, opacity: 0.5}})];
        extra.visualMap = {dimension: 3, min: m.lo, max: m.hi, seriesIndex: 0, right: 0, top: 30, calculable: true, inRange: {color: key === 'outlier' ? ['#3b8bd6', '#f2c14e', '#d7263d'] : ['#d7263d', '#f2c14e', '#2e9e5b']}, textStyle: {fontSize: 10}};
        extra.legend = {show: false};
      }
      series.forEach((s, n) => { seriesIdx.push(s.data); });
      chart.setOption(Object.assign({animation: false, grid: {left: 30, right: m.type === 'num' ? 70 : 12, top: 34, bottom: 24}, tooltip: {trigger: 'item', confine: true, formatter: p => p.data && p.data[2] != null ? tipHtml(p.data[2]) : ''},
        toolbox: {right: m.type === 'num' ? 70 : 10, top: 0, feature: {brush: {type: ['rect', 'polygon', 'clear'], title: {rect: 'Seleccionar (rectângulo)', polygon: 'Seleccionar (laço)', clear: 'Limpar selecção'}}, restore: {title: 'repor zoom'}}},
        brush: {toolbox: ['rect', 'polygon', 'clear'], throttleType: 'debounce', throttleDelay: 150, brushStyle: {borderWidth: 1, color: 'rgba(60,100,220,.12)', borderColor: '#3c64dc'}, outOfBrush: {colorAlpha: 0.35}},
        dataZoom: [{type: 'inside', xAxisIndex: 0, filterMode: 'none'}, {type: 'inside', yAxisIndex: 0, filterMode: 'none'}],
        xAxis: {type: 'value', scale: true, splitLine: {show: false}, axisLabel: {show: false}}, yAxis: {type: 'value', scale: true, splitLine: {show: false}, axisLabel: {show: false}},
        series: series.concat([selSeries()])}, extra), {notMerge: true});
    };
    const setSel = (idxs, keepTab) => {
      state.sel = idxs;
      shown = 48;
      chart.setOption({series: [{id: '__sel', data: idxs.map(i => [C.x[i], C.y[i], i])}]});
      if (!keepTab) tab = 'sel';
      body.querySelectorAll('#pjTabs .nav-link').forEach(a => a.classList.toggle('active', a.dataset.tab === tab));
      drawPanel();
    };
    chart.on('brushSelected', ev => {
      const b = ev.batch && ev.batch[0];
      if (!b) return;
      const out = [];
      (b.selected || []).forEach(s => { const sd = chart.getOption().series[s.seriesIndex]; if (!sd || sd.id === '__sel') return; s.dataIndex.forEach(di => { const d = sd.data[di]; if (d) out.push(d[2]); }); });
      if (out.length || (b.areas || []).length === 0) setSel(out);
    });
    chart.on('click', p => { if (p.data && p.data[2] != null && p.seriesId !== '__sel') { setSel([p.data[2]]); } });
    const thumbs = (idxs, n) => `<div class="d-flex flex-wrap gap-1">${idxs.slice(0, n).map(i => `<a href="#" data-i="${i}" title="${esc(M.class.f(i) || '')} · ${KIND[P.kinds[C.kind[i]]] || ''}${C.box[i] ? ' · caixa ' + C.box[i].map(v => Math.round(v)).join(',') : ''}"><img src="${thumb(C.sha[i])}" loading="lazy" style="width:64px;height:64px;object-fit:cover;border:2px solid ${C.sus[i] ? '#e6194b' : '#ccc'}"></a>`).join('')}</div>`;
    const selIdx = () => state.sel;
    const drawPanel = () => {
      if (tab === 'sel') {
        const s = selIdx(), shas = [...new Set(s.filter(inScope).map(i => C.sha[i]))];
        if (!s.length) { panel.innerHTML = '<div class="ai-meta">Selecciona pontos no mapa (rectângulo/laço) ou escolhe um cluster, outlier ou suspeita nas outras abas.</div>'; return; }
        const comp = (f) => { const c = {}; s.forEach(i => { const l = f(i) ?? '—'; c[l] = (c[l] || 0) + 1; }); return Object.entries(c).sort((a, b) => b[1] - a[1]).slice(0, 6).map(([l, n]) => `${esc(l)} <b>${n}</b>`).join(' · '); };
        panel.innerHTML = `<div class="mb-1"><b>${s.length}</b> ponto(s) · ${new Set(s.map(i => C.sha[i])).size} imagem(ns)${ctx.dataset_id ? ` · <b>${shas.length}</b> neste dataset` : ''}</div>
          <div class="ai-meta">classes: ${comp(i => M.class.f(i))}</div><div class="ai-meta">datasets: ${comp(i => M.dataset.f(i))}</div>
          ${M.origin.f && P.categories.origin?.length ? `<div class="ai-meta">origem: ${comp(i => M.origin.f(i))}</div>` : ''}
          <div class="d-flex flex-wrap gap-1 my-2">
            <button class="btn btn-sm btn-outline-secondary" data-do="use" ${shas.length ? '' : 'disabled'} title="Passa estas imagens para a selecção da grelha do Explorer">Usar na grelha</button>
            <button class="btn btn-sm btn-outline-primary" data-do="subset" ${shas.length ? '' : 'disabled'}>Criar subconjunto</button>
            <button class="btn btn-sm btn-outline-primary" data-do="task" ${shas.length && ctx.version_id != null ? '' : 'disabled'}>Criar tarefa de revisão</button>
            <button class="btn btn-sm btn-outline-secondary" data-do="clear">Limpar</button></div>
          ${thumbs(s, shown)}${s.length > shown ? `<button class="btn btn-sm btn-link" data-do="more">mostrar mais (${s.length - shown})</button>` : ''}`;
      } else if (tab === 'clu') {
        panel.innerHTML = P.clusters.length ? `<table class="table table-sm"><thead><tr><th>cluster</th><th>n</th><th>classes dominantes</th><th>pureza</th></tr></thead><tbody>${P.clusters.map(c => `<tr style="cursor:pointer" data-clu="${c.cluster}"><td>${c.cluster}</td><td>${c.size}</td><td>${c.top_classes.map(t => esc(ctxClass(t.class)) + ' ' + t.n).join(', ') || '—'}</td><td>${c.purity ?? '—'}</td></tr>`).join('')}</tbody></table>
          <div class="ai-meta">Pureza baixa = o cluster mistura classes (possíveis erros de classificação ou classes visualmente semelhantes).</div>` : '<div class="ai-meta">Esta projecção foi calculada sem clusters. Cria outra com «Clusters (k-means)» &gt; 0.</div>';
      } else if (tab === 'out') {
        const z = P.outlier.threshold_z, l = [...Array(N).keys()].filter(i => C.oz[i] > z).sort((a, b) => C.oz[b] - C.oz[a]);
        panel.innerHTML = `<div class="mb-1"><b>${l.length}</b> outlier(s) (z &gt; ${z}) <button class="btn btn-sm btn-outline-secondary py-0" data-do="selout">seleccionar todos</button></div>${l.slice(0, 60).map(i => `<a href="#" data-pick="${i}" class="d-inline-block text-center me-1 mb-1"><img src="${thumb(C.sha[i])}" style="width:64px;height:64px;object-fit:cover;border:2px solid #ccc"><br><span class="ai-meta">z ${C.oz[i]}</span></a>`).join('')}`;
      } else if (tab === 'sus') {
        const l = [...Array(N).keys()].filter(i => C.sus[i]).sort((a, b) => C.sus[b] - C.sus[a]);
        panel.innerHTML = `<div class="mb-1"><b>${l.length}</b> ponto(s) cuja classe difere da dos vizinhos visuais (≥ ${Math.round(P.suspects.share * 100)}%) <button class="btn btn-sm btn-outline-secondary py-0" data-do="selsus">seleccionar todos</button></div>
          <div class="ai-meta mb-1">São indícios para rever, não correcções: nada é alterado nas anotações.</div>
          ${l.slice(0, 60).map(i => `<div class="d-flex gap-2 align-items-center border-bottom py-1" style="cursor:pointer" data-pick="${i}"><img src="${thumb(C.sha[i])}" style="width:48px;height:48px;object-fit:cover"><span><b>${esc(ctxClass(C.cls[i]))}</b> → parece «${esc(ctxClass(C.sug[i]))}»<br><span class="ai-meta">${Math.round(C.sus[i] * 100)}% dos vizinhos · ${KIND[P.kinds[C.kind[i]]] || ''}</span></span></div>`).join('') || '<div class="ai-meta">Nenhuma suspeita.</div>'}`;
      } else {
        const K = P.classes;
        panel.innerHTML = K.pairs.length ? `<div class="ai-meta mb-1">Semelhança coseno entre centróides de classe: valores altos = classes visualmente parecidas (candidatas a confusão ou a fusão na ontologia — nada se altera automaticamente).</div>
          <table class="table table-sm"><tbody>${K.pairs.slice(0, 30).map(p => `<tr style="cursor:pointer" data-pair="${p.a}|${p.b}"><td>${esc(ctxClass(p.a))}</td><td>${esc(ctxClass(p.b))}</td><td><b>${p.sim.toFixed(3)}</b></td></tr>`).join('')}</tbody></table>` : '<div class="ai-meta">Sem pelo menos duas classes com pontos.</div>';
      }
    };
    modeSel.onchange = draw;
    body.querySelector('#pjTabs').onclick = ev => { const a = ev.target.closest('[data-tab]'); if (!a) return; ev.preventDefault(); tab = a.dataset.tab; body.querySelectorAll('#pjTabs .nav-link').forEach(x => x.classList.toggle('active', x === a)); drawPanel(); };
    const idxWhere = f => { const o = []; for (let i = 0; i < N; i++) if (f(i)) o.push(i); return o; };
    panel.onclick = ev => {
      const t = ev.target.closest('[data-i],[data-pick],[data-clu],[data-pair],[data-do]');
      if (!t) return;
      ev.preventDefault();
      if (t.dataset.i != null) { const i = +t.dataset.i; if (ctx.open) { state.stop = true; A.closeModal(); ctx.open(C.sha[i]); } return; }
      if (t.dataset.pick != null) return setSel([+t.dataset.pick]);
      if (t.dataset.clu != null) return setSel(idxWhere(i => C.clu[i] === +t.dataset.clu));
      if (t.dataset.pair) { const [a, b] = t.dataset.pair.split('|').map(Number); return setSel(idxWhere(i => C.cls[i] === a || C.cls[i] === b)); }
      const d = t.dataset.do;
      if (d === 'more') { shown += 96; return drawPanel(); }
      if (d === 'clear') return setSel([]);
      if (d === 'selout') return setSel(idxWhere(i => C.oz[i] > P.outlier.threshold_z), true);
      if (d === 'selsus') return setSel(idxWhere(i => C.sus[i]), true);
      if (['use', 'subset', 'task'].includes(d)) {
        const shas = [...new Set(state.sel.filter(inScope).map(i => C.sha[i]))];
        if (!shas.length || !ctx.useSelection) return;
        state.stop = true; A.closeModal();
        ctx.useSelection(shas, d === 'use' ? null : d);
      }
    };
    draw();
    drawPanel();
    new ResizeObserver(() => { if (el.isConnected) chart.resize(); }).observe(el);
  }

  window.AIIMG_PROJ = {open};
})();
