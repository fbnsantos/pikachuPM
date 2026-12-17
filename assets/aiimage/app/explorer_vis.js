// AI Image → Data Explorer → pesquisa visual por exemplos (DINOv3 + FAISS nos servidores de processamento).
// Biblioteca carregada a pedido pelo explorer.js (A.lib('explorer_vis', 'explorer')); API em api/aiimage_embeddings.php (emb_*).
// O PK só regista pedidos e mostra resultados: embeddings, índices e pesquisas correm em trabalhos do Job Manager (pkdino.embed|index|analyze).
// Uma pesquisa é um trabalho: demora o tempo de um heartbeat (≤ 30 s) mais o cálculo; a página consulta o estado até terminar.
//   AIIMG_VIS.open({sha256, dataset_id, box?, ann_uid?, name?}, ctx)   pesquisa por exemplos: uma imagem, região ou objecto anotado
//   AIIMG_VIS.manage(ctx)                                               embeddings, índices versionados e análises (duplicados, clusters, outliers)
// ctx = {scope: {version_id|collection_id}, dataset_id, server_id, canRun, open(sha)}
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  const KIND = {image: 'imagem', object: 'objecto', roi: 'região'};
  const thumb = sha => `api/aiimage.php?action=md_get&s=${encodeURIComponent(sha)}&v=thumb`;
  const ST = {ready: ['success', 'pronto'], queued: ['info text-dark', 'em curso'], failed: ['danger', 'falhou']};
  const badge = s => { const [c, t] = ST[s] || ['secondary', s]; return `<span class="badge bg-${c}">${t}</span>`; };
  const ok = (box, h) => { box.className = 'small text-success'; box.innerHTML = h; };
  const bad = (box, e) => { box.className = 'small text-danger'; box.textContent = e.message || e; };
  const pct = x => (x * 100).toFixed(1) + '%';

  async function loadState(ctxp) {
    const [m, ix, runs] = await Promise.all([A.api('emb_models', null, {}), A.api('emb_indexes', null, {}), A.api('emb_runs', null, ctxp || {})]);
    return {models: m.models, defaults: m.defaults, license: m.license_note, indexes: ix.indexes, runs: runs.runs};
  }
  const readyVersions = st => st.indexes.flatMap(i => i.versions.filter(v => v.status === 'ready').map(v => Object.assign({index: i}, v)));
  const vlabel = v => `${v.index.name} · v${v.version} · ${v.model.id} ${v.model.version} · ${v.count ?? '?'} vectores (${v.engine || v.type})`;

  // aguarda o resultado de uma análise (sondagem simples; o trabalho corre no servidor)
  async function waitFor(id, box, signal) {
    const t0 = Date.now();
    for (;;) {
      const r = await A.api('emb_analysis_get', null, {id});
      const a = r.analysis;
      if (a.status !== 'queued') return r;
      box.innerHTML = `<span class="spinner-border spinner-border-sm"></span> A calcular num servidor… <a href="#/jobs?uuid=${esc(a.job_uuid)}">${esc(a.job_uuid.slice(0, 8))}</a> (${Math.round((Date.now() - t0) / 1000)} s)`;
      if (signal.stop || !box.isConnected) return null;
      await new Promise(ok_ => setTimeout(ok_, Date.now() - t0 < 60000 ? 2500 : 6000));
    }
  }

  function hitCard(h, ctx) {
    const c = h.class != null ? ` · classe ${esc(h.class)}` : '';
    return `<div class="card" style="width:150px" title="${esc(h.id)}">
      <a href="#" data-hit="${esc(h.sha256)}"><img src="${thumb(h.sha256)}" class="card-img-top" style="height:110px;object-fit:cover" loading="lazy"></a>
      <div class="card-body p-1 small"><b>${pct(h.score)}</b> <span class="ai-meta">${KIND[h.kind] || h.kind}${c}</span><br>
        <span class="ai-meta">dataset ${esc(h.dataset_id ?? '—')}${h.box ? ' · caixa ' + h.box.map(v => Math.round(v)).join(',') : ''}</span>
        ${h.kind !== 'image' ? `<br><a href="#" data-q-sha="${esc(h.sha256)}" data-q-box="${esc(JSON.stringify(h.box || []))}" data-q-ds="${esc(h.dataset_id ?? '')}" data-q-uid="${esc(h.ann_uid || '')}">pesquisar a partir deste</a>` : ''}</div></div>`;
  }

  // ───────────── pesquisa por exemplos ─────────────
  async function open(q, ctx) {
    ctx = ctx || {};
    const st = {stop: false};
    const mb = A.modal('Pesquisa visual por exemplos', '<div class="ai-meta">A carregar…</div>', 'xl');
    let S;
    try { S = await loadState(); } catch (e) { mb.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    const vs = readyVersions(S);
    const what = q.ann_uid ? 'objecto anotado' : q.box ? 'região' : 'imagem completa';
    mb.innerHTML = `
      <div class="d-flex gap-3 mb-2 align-items-start">
        <div><img id="vsQ" src="${thumb(q.sha256)}" style="height:120px;border:1px solid #ccc"><div class="ai-meta small">${esc(what)}${q.box ? ' · ' + q.box.map(v => Math.round(v)).join(',') : ''}</div></div>
        <div class="flex-grow-1 small">
          ${vs.length ? `<div class="row g-2">
            <div class="col-md-7"><label class="form-label">Índice</label><select class="form-select form-select-sm" id="vsIx">${vs.map(v => `<option value="${v.id}">${esc(vlabel(v))}</option>`).join('')}</select></div>
            <div class="col-md-2"><label class="form-label">Resultados</label><input type="number" id="vsK" class="form-control form-control-sm" value="24" min="1" max="200"></div>
            <div class="col-md-3"><label class="form-label">Semelhança mín.</label><input type="number" id="vsMin" class="form-control form-control-sm" value="0" min="-1" max="1" step="0.05"></div>
            <div class="col-12 d-flex flex-wrap gap-3 align-items-center">
              ${['image', 'object', 'roi'].map(k => `<label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" data-k="${k}" ${k !== 'roi' ? 'checked' : ''}><span class="form-check-label">${KIND[k]}s</span></label>`).join('')}
              <label class="form-check form-check-inline" title="Só resultados de outros datasets (encontrar o mesmo objecto noutros conjuntos)"><input class="form-check-input" type="checkbox" id="vsOther" ${q.dataset_id ? 'checked' : ''}><span class="form-check-label">só de outros datasets</span></label>
              <label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" id="vsSame" checked><span class="form-check-label">excluir a mesma imagem</span></label>
              <button class="btn btn-sm btn-primary ms-auto" id="vsGo"><i class="bi bi-search"></i> Pesquisar</button></div></div>`
          : `<div class="alert alert-warning small mb-0">Ainda não há nenhum índice de embeddings pronto. ${ctx.canRun ? 'Cria embeddings e um índice em «Embeddings e índices».' : 'Pede a quem tem a capacidade «run» para os criar.'}</div>`}
          <div class="mt-2"><button class="btn btn-sm btn-outline-secondary" id="vsMan"><i class="bi bi-diagram-3"></i> Embeddings e índices…</button> <span class="small" id="vsMsg"></span></div>
        </div></div>
      <div id="vsRes"></div>`;
    const msg = mb.querySelector('#vsMsg'), res = mb.querySelector('#vsRes');
    mb.querySelector('#vsMan').onclick = () => { st.stop = true; manage(ctx); };
    mb.addEventListener('click', ev => {
      const h = ev.target.closest('[data-hit]');
      if (h) { ev.preventDefault(); if (ctx.open) { st.stop = true; A.closeModal(); ctx.open(h.dataset.hit); } return; }
      const n = ev.target.closest('[data-q-sha]');
      if (n) {
        ev.preventDefault(); st.stop = true;
        const box = JSON.parse(n.dataset.qBox || '[]');
        open({sha256: n.dataset.qSha, dataset_id: +n.dataset.qDs || null, box: box.length === 4 ? box : null, ann_uid: n.dataset.qUid || null}, ctx);
      }
    });
    const go = mb.querySelector('#vsGo');
    if (!go) return;
    go.onclick = async () => {
      const kinds = [...mb.querySelectorAll('[data-k]')].filter(x => x.checked).map(x => x.dataset.k);
      const params = {k: +mb.querySelector('#vsK').value || 24, min_sim: +mb.querySelector('#vsMin').value || 0, kinds, exclude_same_image: mb.querySelector('#vsSame').checked};
      if (q.dataset_id && mb.querySelector('#vsOther').checked) params.exclude_datasets = [q.dataset_id];
      const query = {sha256: q.sha256, dataset_id: q.dataset_id};
      if (q.box) query.box = q.box;
      if (q.ann_uid) query.ann_uid = q.ann_uid;
      go.disabled = true; res.innerHTML = '';
      try {
        const r = await A.api('emb_analyze', {version_id: +mb.querySelector('#vsIx').value, op: 'search', params, queries: [query], server_id: ctx.server_id || undefined});
        msg.textContent = r.warning || '';
        const out = await waitFor(r.id, res, st);
        if (!out) return;
        if (out.analysis.status === 'failed') { res.innerHTML = `<div class="alert alert-danger">${esc(out.analysis.error || 'falhou')} <a href="#/jobs?uuid=${esc(out.analysis.job_uuid)}">ver tarefa</a></div>`; return; }
        const hits = out.result.result.results?.[0]?.hits || [];
        const idx = out.result.index || {};
        res.innerHTML = `<div class="ai-meta mb-1">${hits.length} resultado(s) · modelo ${esc(idx.model?.id || '')} ${esc(idx.model?.version || '')} · motor ${esc(idx.engine || '')} ${out.analysis.summary?.elapsed_s != null ? '· ' + out.analysis.summary.elapsed_s + ' s no servidor' : ''}</div>
          <div class="d-flex flex-wrap gap-2">${hits.map(h => hitCard(h, ctx)).join('') || '<div class="ai-meta">Sem resultados com estes filtros.</div>'}</div>`;
      } catch (e) { bad(res, e); } finally { go.disabled = false; }
    };
  }

  // ───────────── gestão: embeddings, índices, análises ─────────────
  async function manage(ctx) {
    ctx = ctx || {};
    const st = {stop: false};
    const mb = A.modal('Embeddings e índices (DINOv3)', '<div class="ai-meta">A carregar…</div>', 'xl');
    const draw = async () => {
      let S;
      try { S = await loadState(ctx.scope); } catch (e) { mb.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
      const runsReady = S.runs.filter(r => r.status === 'ready');
      mb.innerHTML = `
        <div class="ai-meta mb-2">Todo o cálculo (embeddings, índices FAISS, pesquisas, duplicados, clusters, outliers) corre nos servidores emparelhados; os vectores e os índices
          ficam versionados no MinIO (ai-derived). O PK só regista o modelo, a versão, os parâmetros e a imagem de cada embedding.</div>
        ${S.models.length ? '' : `<div class="alert alert-warning small">Não há modelos de embeddings aprovados. Regista e aprova no <a href="#/models">Model Registry</a> um modelo do pacote <code>pkdino</code> (ex.: <code>dinov3-vits16</code>). ${esc(S.license)}</div>`}
        <h6>Embeddings calculados</h6>
        <table class="table table-sm small"><thead><tr><th>nome</th><th>modelo</th><th>âmbito</th><th>tipos</th><th>estado</th><th>vectores</th><th>criado</th><th></th></tr></thead><tbody>
          ${S.runs.map(r => `<tr><td>${esc(r.name)}</td><td>${esc(r.model.id)} ${esc(r.model.version)}<br><span class="ai-meta">${esc(r.config.backend)} · ${r.config.size}px · ${esc(r.config.pooling)}${r.dims ? ' · ' + r.dims + 'd' : ''}</span></td>
            <td>${esc(r.scope.kind)} ${r.scope.id}</td><td>${(r.kinds || []).map(k => KIND[k] || k).join(', ')}</td><td>${badge(r.status)}${r.error ? `<br><span class="text-danger">${esc(r.error)}</span>` : ''}</td>
            <td>${r.count ?? '—'}${r.failed ? ` <span class="text-warning" title="falharam">(${r.failed} falhas)</span>` : ''}</td><td class="ai-meta">${esc(r.created_at)}</td>
            <td><a href="#/jobs?uuid=${esc(r.job_uuid || '')}">tarefa</a></td></tr>`).join('') || '<tr><td colspan="8" class="ai-meta">Nenhum.</td></tr>'}</tbody></table>
        ${ctx.canRun && S.models.length && ctx.scope ? `<details class="mb-3"><summary class="small">Calcular embeddings deste âmbito</summary><div class="row g-2 small mt-1">
            <div class="col-md-4"><label class="form-label">Modelo</label><select class="form-select form-select-sm" id="mgM">${S.models.map(m => `<option value="${esc(m.id)}|${esc(m.version)}">${esc(m.id)} ${esc(m.version)}${m.servers.length ? '' : ' (não instalado em nenhum servidor)'}</option>`).join('')}</select></div>
            <div class="col-md-3"><label class="form-label">Tamanho (px)</label><input type="number" id="mgS" class="form-control form-control-sm" value="${S.defaults.size}" step="16" min="64" max="1024"></div>
            <div class="col-md-3"><label class="form-label">Pooling</label><select class="form-select form-select-sm" id="mgP">${['cls', 'mean', 'cls_mean'].map(p => `<option ${p === S.defaults.pooling ? 'selected' : ''}>${p}</option>`).join('')}</select></div>
            <div class="col-md-2"><label class="form-label">Contexto objectos</label><input type="number" id="mgC" class="form-control form-control-sm" value="${S.defaults.context}" step="0.05" min="0" max="1"></div>
            <div class="col-12"><label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" id="mgI" checked><span class="form-check-label">imagens completas</span></label>
              <label class="form-check form-check-inline"><input class="form-check-input" type="checkbox" id="mgO" ${ctx.scope.version_id ? 'checked' : 'disabled'}><span class="form-check-label">objectos anotados (caixas das anotações actuais)</span></label></div>
            <div class="col-12"><button class="btn btn-sm btn-primary" id="mgGo">Calcular</button> <span id="mgMsg"></span>
              <div class="ai-meta">${esc(S.license)} Precisa do pacote <code>pkdino</code> e do modelo instalados num servidor.</div></div></div></details>` : ''}
        <h6>Índices (versões imutáveis)</h6>
        <table class="table table-sm small"><thead><tr><th>índice</th><th>versão</th><th>modelo</th><th>vectores</th><th>motor</th><th>origens</th><th>estado</th><th></th></tr></thead><tbody>
          ${S.indexes.flatMap(i => i.versions.map(v => `<tr><td>${esc(i.name)}</td><td>v${v.version}</td><td>${esc(v.model.id)} ${esc(v.model.version)}</td><td>${v.count ?? '—'}${v.dims ? ' · ' + v.dims + 'd' : ''}</td><td>${esc(v.engine || v.type)}</td>
            <td>${v.runs.length} execução(ões)</td><td>${badge(v.status)}${v.error ? `<br><span class="text-danger">${esc(v.error)}</span>` : ''}</td>
            <td>${v.status === 'ready' ? `<button class="btn btn-sm btn-outline-secondary py-0" data-an="${v.id}">analisar</button>` : ''}</td></tr>`)).join('') || '<tr><td colspan="8" class="ai-meta">Nenhum.</td></tr>'}</tbody></table>
        ${ctx.canRun && runsReady.length ? `<details class="mb-3"><summary class="small">Criar índice (versão nova)</summary><div class="row g-2 small mt-1">
            <div class="col-md-5"><label class="form-label">Execuções a juntar (mesmo modelo e parâmetros)</label><select multiple size="4" class="form-select form-select-sm" id="ixR">${runsReady.map(r => `<option value="${esc(r.uuid)}">${esc(r.name)} · ${esc(r.model.id)} · ${r.count}</option>`).join('')}</select></div>
            <div class="col-md-3"><label class="form-label">Índice</label><select class="form-select form-select-sm" id="ixN"><option value="">novo…</option>${S.indexes.map(i => `<option value="${i.id}">versão nova de «${esc(i.name)}»</option>`).join('')}</select><input class="form-control form-control-sm mt-1" id="ixName" placeholder="nome do índice novo"></div>
            <div class="col-md-2"><label class="form-label">Tipo</label><select class="form-select form-select-sm" id="ixT"><option>auto</option><option>flat</option><option>hnsw</option><option>ivf</option></select></div>
            <div class="col-md-2 d-flex align-items-end"><button class="btn btn-sm btn-primary" id="ixGo">Criar</button></div>
            <div class="col-12"><span id="ixMsg"></span> <span class="ai-meta">O FAISS só é usado se estiver instalado no servidor (receita «dinov3»); senão a pesquisa é exacta.</span></div></div></details>` : ''}
        <div id="anBox"></div>`;
      const body = {};
      const g = mb.querySelector('#mgGo');
      if (g) g.onclick = async () => {
        const [id, ver] = mb.querySelector('#mgM').value.split('|'), kinds = [];
        if (mb.querySelector('#mgI').checked) kinds.push('image');
        if (mb.querySelector('#mgO').checked) kinds.push('object');
        const b = Object.assign({}, ctx.scope, {model_id: id, model_version: ver, kinds, embedding: {backend: 'transformers', size: +mb.querySelector('#mgS').value, pooling: mb.querySelector('#mgP').value, context: +mb.querySelector('#mgC').value}});
        if (ctx.server_id) b.server_id = ctx.server_id;
        try { const r = await A.api('emb_run_create', b); ok(mb.querySelector('#mgMsg'), `Tarefa criada (${r.images} imagens, ${r.objects} objectos).${r.warning ? ' ' + esc(r.warning) : ''}`); setTimeout(draw, 800); } catch (e) { bad(mb.querySelector('#mgMsg'), e); }
      };
      const x = mb.querySelector('#ixGo');
      if (x) x.onclick = async () => {
        const runs = [...mb.querySelector('#ixR').selectedOptions].map(o => o.value), ixid = mb.querySelector('#ixN').value;
        const b = {run_uuids: runs, type: mb.querySelector('#ixT').value};
        if (ixid) b.index_id = +ixid; else { b.name = mb.querySelector('#ixName').value.trim(); b.project_id = S.runs.find(r => r.uuid === runs[0])?.project_id; }
        if (ctx.server_id) b.server_id = ctx.server_id;
        try { const r = await A.api('emb_index_create', b); ok(mb.querySelector('#ixMsg'), `Versão ${r.version} em criação.${r.warning ? ' ' + esc(r.warning) : ''}`); setTimeout(draw, 800); } catch (e) { bad(mb.querySelector('#ixMsg'), e); }
      };
      mb.querySelectorAll('[data-an]').forEach(b => b.onclick = () => analyses(mb.querySelector('#anBox'), +b.dataset.an, ctx, st));
      if (S.runs.some(r => r.status === 'queued') || S.indexes.some(i => i.versions.some(v => v.status === 'queued'))) {   // acompanhar o que está em curso
        clearTimeout(manage._t);
        manage._t = setTimeout(() => { if (mb.isConnected && !st.stop && !mb.querySelector('#anBox').children.length) draw(); }, 8000);
      }
    };
    draw();
  }

  // duplicados / clusters / outliers de uma versão de índice
  function analyses(box, vid, ctx, st) {
    box.innerHTML = `<hr><h6>Análise do índice</h6>
      <div class="row g-2 small">
        <div class="col-md-3"><label class="form-label">Operação</label><select class="form-select form-select-sm" id="anOp"><option value="duplicates">quase duplicados</option><option value="cluster">clustering</option><option value="outliers">outliers</option></select></div>
        <div class="col-md-2"><label class="form-label" id="anPl">Limiar</label><input type="number" id="anP" class="form-control form-control-sm" value="0.95" step="0.01" min="0.5" max="1"></div>
        <div class="col-md-3"><label class="form-label">Tipos</label><select class="form-select form-select-sm" id="anK"><option value="">todos</option><option value="image">imagens</option><option value="object">objectos</option></select></div>
        <div class="col-md-2 d-flex align-items-end"><button class="btn btn-sm btn-primary" id="anGo">Executar</button></div></div>
      <div id="anRes" class="mt-2"></div>`;
    const op = box.querySelector('#anOp'), p = box.querySelector('#anP'), pl = box.querySelector('#anPl');
    op.onchange = () => {
      const o = op.value;
      pl.textContent = o === 'duplicates' ? 'Limiar de semelhança' : o === 'cluster' ? 'Nº de clusters' : 'z robusto';
      p.value = o === 'duplicates' ? 0.95 : o === 'cluster' ? 8 : 3; p.step = o === 'duplicates' ? 0.01 : 1; p.min = o === 'duplicates' ? 0.5 : 0.5; p.max = o === 'duplicates' ? 1 : o === 'cluster' ? 2000 : 20;
    };
    const res = box.querySelector('#anRes');
    box.querySelector('#anGo').onclick = async () => {
      const o = op.value, kinds = box.querySelector('#anK').value ? [box.querySelector('#anK').value] : undefined;
      const params = o === 'duplicates' ? {threshold: +p.value, kinds} : o === 'cluster' ? {k: Math.round(+p.value)} : {z: +p.value, kinds};
      if (o === 'duplicates' || o === 'outliers') { if (!kinds) delete params.kinds; }
      try {
        const r = await A.api('emb_analyze', {version_id: vid, op: o, params, server_id: ctx.server_id || undefined});
        const out = await waitFor(r.id, res, st);
        if (!out) return;
        if (out.analysis.status === 'failed') { res.innerHTML = `<div class="alert alert-danger">${esc(out.analysis.error || 'falhou')}</div>`; return; }
        const R = out.result.result;
        const card = (m, extra) => `<div class="card" style="width:110px"><a href="#" data-hit="${esc(m.sha256)}"><img src="${thumb(m.sha256)}" style="height:80px;width:100%;object-fit:cover"></a><div class="small p-1">${extra || ''}<span class="ai-meta">${KIND[m.kind] || ''}</span></div></div>`;
        if (o === 'duplicates') res.innerHTML = `<div class="ai-meta">${R.groups.length} grupo(s)</div>` + R.groups.map(g => `<div class="border rounded p-2 mb-2"><div class="small mb-1">${g.size} itens${g.members.length > 1 && g.members[g.members.length - 1].score != null ? ' · semelhança mínima ' + pct(g.members[g.members.length - 1].score) : ''}</div><div class="d-flex flex-wrap gap-1">${g.members.slice(0, 24).map(m => card(m)).join('')}</div></div>`).join('');
        else if (o === 'cluster') res.innerHTML = `<div class="ai-meta">${R.k} clusters · ${out.result.index?.count ?? ''} vectores</div>` + R.clusters.map(c => `<div class="border rounded p-2 mb-2"><div class="small mb-1">cluster ${c.cluster} · ${c.size} itens · coesão ${(c.cohesion ?? 0).toFixed(3)}</div><div class="d-flex flex-wrap gap-1">${(c.representatives || []).map(m => card(m)).join('')}</div></div>`).join('');
        else res.innerHTML = `<div class="ai-meta">${R.outliers.length} outlier(s) · limiar ${(R.threshold ?? 0).toFixed(3)}</div><div class="d-flex flex-wrap gap-1">${R.outliers.map(m => card(m, `<b>z ${(m.z ?? 0).toFixed(1)}</b> `)).join('')}</div>`;
        res.onclick = ev => { const h = ev.target.closest('[data-hit]'); if (h && ctx.open) { ev.preventDefault(); st.stop = true; A.closeModal(); ctx.open(h.dataset.hit); } };
      } catch (e) { bad(res, e); }
    };
  }

  window.AIIMG_VIS = {open, manage};
})();
