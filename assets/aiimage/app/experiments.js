// AI Image → Experiments: consultar, pesquisar e comparar treinos e inferências (api/aiimage_experiments.php).
//   #/experiments                    lista do dataset do contexto; escolher 2 a 6 para comparar
//   #/experiments?ref=tr:<uuid>      uma experiência: métricas, confusão, evolução, exemplos de erros, origem e configuração
//   #/experiments?compare=a,b,…      lado a lado: métricas, evolução, matrizes e hiperparâmetros (CSV)
// Os exemplos de erros são sempre da validação. As cores das séries e a leitura dos gráficos estão em experiments_lib.js.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, P = {}, gen = 0, timer = null, qt = null, seq = 0, L = null, D = null, X = null, I = null, CH = null, sel = new Set(), slot = new Map(), open = {}, onlyDiff = true;
  let F = {q: '', kind: '', scope: 'dataset', by: 'created_at', desc: true}, E = {kind: '', type: '', class: '', page: 0}, pick = new Set(), split = 'val';
  const ST = {running: ['a decorrer', 'primary'], importing: ['a ler', 'primary'], ready: ['pronta', 'success'], done: ['concluída', 'success'], failed: ['falhou', 'danger'], cancelled: ['cancelada', 'dark']};
  const KIND = {train: 'Treino', infer: 'Inferência'}, EK = {fp: 'Falsos positivos', fn: 'Falsos negativos', hard: 'Certos por pouco'}, SP = {val: 'Validação', test: 'Teste'};
  const badge = s => { const [t, c] = ST[s] || [s, 'secondary']; return `<span class="badge bg-${c}">${esc(t)}</span>`; };
  const nil = v => v === null || v === undefined, ver = () => A.ctx?.version_id || null;
  const num = (v, d = 1) => nil(v) ? '—' : (+v).toFixed(d).replace('.', ',');
  const pc = v => nil(v) ? '—' : num(100 * v) + ' %';
  const sg = v => nil(v) ? '—' : (v > 0 ? '+' : v < 0 ? '−' : '') + num(Math.abs(v), 2);
  const size = b => nil(b) ? '—' : b >= 1073741824 ? num(b / 1073741824, 2) + ' GB' : b >= 1048576 ? num(b / 1048576) + ' MB' : b >= 1024 ? Math.round(b / 1024) + ' KB' : b + ' B';
  const mb = v => v ? size(v * 1048576) : '—', ms = v => nil(v) ? '—' : num(v, v < 10 ? 1 : 0) + ' ms';
  const dur = s => nil(s) ? '—' : s >= 3600 ? `${Math.floor(s / 3600)} h ${Math.round(s % 3600 / 60)} min` : s >= 60 ? `${Math.round(s / 60)} min` : `${Math.round(s)} s`;
  const ago = t => A.ago(t).replace(/^(?=\d)/, 'há '), wait = '<div class="ai-meta">A carregar…</div>';
  const head = x => `<style>.xp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:10px}.xp-card{border:1px solid var(--bs-border-color,#dee2e6);border-radius:8px;overflow:hidden;position:relative}.xp-card svg,.xp-card img,.xp-no{display:block;width:100%;height:170px;object-fit:contain;background:#1112}
      .xp-no{display:flex;align-items:center;justify-content:center;color:#868e96;font-size:1.6rem}.xp-card ul{font-size:.78rem;margin:.35rem 0 0;padding-left:1rem;max-height:8rem;overflow:auto}.xp-card input{position:absolute;top:8px;left:8px;width:1.15rem;height:1.15rem}
      .xp-cm td,.xp-cm th{text-align:center;min-width:56px;border:2px solid #fff;padding:.3rem .4rem;font-size:.8rem}.xp-cm th{font-weight:400;color:#6c757d;border:0}.xp-cm th.r{text-align:right;white-space:nowrap}.xp-t th[data-s]{cursor:pointer;white-space:nowrap}.xp-t td{vertical-align:middle}</style>
    <h4><i class="bi bi-graph-up"></i> Experiments${x ? ` <span class="ai-meta fs-6">${esc(x)}</span>` : ''}</h4>`;
  const back = '<div class="mb-2"><a href="#/experiments"><i class="bi bi-arrow-left"></i> experiências</a></div>';
  const fail = e => { if (el) el.innerHTML = head() + `<div class="alert alert-danger">${esc(e.message)} <a href="#/experiments">voltar</a></div>`; };
  const det = (k, t, b) => `<details class="mt-3" data-o="${k}" ${open[k] ? 'open' : ''}><summary>${t}</summary><div class="mt-2">${b}</div></details>`;
  const say = m => { const x = el?.querySelector('#xpMsg'); if (x) x.innerHTML = m; };
  const err = e => say(`<span class="text-danger">${esc(e.message)}</span>`);
  // chave, nome, valor na validação, formato, melhor (1 maior, -1 menor), explicação
  const T = k => x => x.evals.val?.total[k];
  const M = [['f1', 'F1', T('f1'), pc, 1, 'Equilíbrio entre precisão e recall'], ['ap', 'mAP50-95', T('ap'), pc, 1, 'Precisão média com vários graus de sobreposição'], ['ap50', 'mAP50', T('ap50'), pc, 1, 'Precisão média com sobreposição de 50%'],
    ['precision', 'Precisão', T('precision'), pc, 1, 'Do que o modelo aponta, quanto está certo'], ['recall', 'Recall', T('recall'), pc, 1, 'Do que existe, quanto o modelo encontra'], ['iou', 'IoU', T('iou'), v => num(v, 2), 1, 'Sobreposição média das detecções certas com a anotação'],
    ['count_mae', 'Erro de contagem', T('count_mae'), v => num(v, 2), -1, 'Diferença média, por imagem, entre objectos contados e anotados'], ['ms', 'Latência', x => x.ms, ms, -1, 'Tempo por imagem no servidor onde correu'], ['vram_mb', 'Memória da GPU', x => x.vram_mb, mb, -1, 'Pico durante a inferência'], ['size', 'Pesos', x => x.model.size, size, -1, 'Dimensão dos ficheiros de pesos']];

  async function render(container, data, params) {
    el = container.appendChild(document.createElement('div'));
    clearTimeout(timer); clearTimeout(qt);   // a mesma página com outros parâmetros não passa por destroy()
    P = params || {}; const my = ++gen; L = D = X = I = null; open = {}; pick = new Set(); split = 'val'; E = {kind: '', type: '', class: '', page: 0};
    el.addEventListener('click', onClick); el.addEventListener('change', onChange); el.addEventListener('input', onInput);
    el.addEventListener('keydown', ev => { if ((ev.key === 'Enter' || ev.key === ' ') && ev.target.matches('th[data-s]')) { ev.preventDefault(); ev.target.click(); } });
    el.innerHTML = head() + wait;
    try { await A.lib('experiments_lib', 'experiments'); } catch (e) { if (my === gen) fail(e); return; }
    if (my !== gen) return;
    CH = window.AIIMG_CH(); CH.bind(el);
    if (P.ref) return detail(true);
    if (P.compare) return compare();
    if (!ver()) { el.innerHTML = head() + '<div class="ai-empty">Escolhe um dataset e uma versão no topo.</div>'; return; }
    return list();
  }
  function destroy() { gen++; clearTimeout(timer); clearTimeout(qt); el = null; }

  const top = () => { if (el.getBoundingClientRect().top < 0) el.scrollIntoView(); };   // vir de uma lista comprida não abre a página a meio

  // ── lista ──
  async function list() {
    const my = gen, n = ++seq;
    clearTimeout(timer);
    let r;
    try { r = await A.api('xp_list', null, {version_id: ver(), scope: F.scope, q: F.q, kind: F.kind}); } catch (e) { if (my === gen && n === seq) (L ? err(e) : fail(e)); return; }
    if (my !== gen || n !== seq) return;
    const first = !L; L = r;
    if (first) shell();
    rows();
    if (r.experiments.some(x => x.status === 'running' || Object.values(x.analyses).some(a => ['running', 'importing'].includes(a.status)))) timer = setTimeout(list, document.hidden ? 60000 : 15000);
  }
  function shell() {
    const o = (v, t, c) => `<option value="${v}" ${v === c ? 'selected' : ''}>${t}</option>`;
    el.innerHTML = `${head()}<div class="ai-meta mb-2">Treinos e lotes de inferência deste dataset, medidos na validação. Escolhe duas ou mais para comparar.</div>
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2"><input class="form-control form-control-sm" style="max-width:340px" type="search" id="xpQ" value="${esc(F.q)}" placeholder="nome, modelo, classe ou epochs=100" aria-label="Pesquisar">
        <select class="form-select form-select-sm w-auto" data-f="kind" aria-label="Tipo">${o('', 'treinos e inferências', F.kind)}${o('train', 'só treinos', F.kind)}${o('infer', 'só inferências', F.kind)}</select>
        <select class="form-select form-select-sm w-auto" data-f="scope" aria-label="Âmbito">${o('dataset', 'este dataset', F.scope)}${o('project', 'todo o projecto', F.scope)}</select>
        <button class="btn btn-sm btn-primary ms-auto" data-a="compare" id="xpCmp"></button></div><div id="xpMsg" class="small" role="status"></div><div id="xpRows"></div>`;
  }
  function rows() {
    const box = el.querySelector('#xpRows'), xs = L.experiments, m = M.find(k => k[0] === F.by), val = m ? m[2] : x => x[F.by];
    const o = [...xs].sort((a, b) => { const p = val(a), q = val(b); if (nil(p) || nil(q)) return nil(p) - nil(q); return (p < q ? -1 : p > q ? 1 : 0) * (F.desc ? -1 : 1); });
    for (const r of [...sel]) if (!xs.some(x => x.ref === r) && !F.q && !F.kind) sel.delete(r);
    const th = (k, t, tip, c = 'text-end') => `<th class="${c}" data-s="${k}" tabindex="0" title="${esc(tip || '')}" aria-sort="${F.by === k ? (F.desc ? 'descending' : 'ascending') : 'none'}">${t}${F.by === k ? ` <i class="bi bi-arrow-${F.desc ? 'down' : 'up'}"></i>` : ''}</th>`;
    box.innerHTML = o.length ? `<div class="table-responsive"><table class="table table-sm table-hover small xp-t"><thead><tr><th></th>${th('name', 'Experiência', '', '')}${M.map(k => th(k[0], k[1], k[5])).join('')}${th('created_at', 'Quando')}</tr></thead><tbody>
        ${o.map(x => `<tr data-ref="${esc(x.ref)}"><td><input type="checkbox" class="form-check-input" data-pick="${esc(x.ref)}" ${sel.has(x.ref) ? 'checked' : ''} aria-label="Comparar ${esc(x.name)}"></td><td style="min-width:200px"><a href="#/experiments?ref=${esc(x.ref)}"><b>${esc(x.name)}</b></a> ${x.status === 'done' ? '' : badge(x.status)}<div class="ai-meta">${KIND[x.kind]} · ${esc(x.tool)} · ${esc(x.model.id)} ${esc(x.model.version || '')}${F.scope === 'project' ? ' · ' + esc(x.dataset.name) : ''} · v${esc(x.dataset.number ?? '?')}</div></td>
          ${M.map(k => `<td class="text-end text-nowrap">${k[3](k[2](x))}</td>`).join('')}<td class="text-end text-nowrap ai-meta">${esc(ago(x.created_at))}</td></tr>`).join('')}</tbody></table></div>
        <div class="ai-meta">«—» quer dizer que ainda não foi medido: abre a experiência para a analisar.${L.more ? ' Só aparecem as mais recentes: usa a pesquisa.' : ''}</div>`
      : `<div class="ai-empty">${F.q || F.kind ? 'Nada corresponde à pesquisa.' : 'Ainda não há experiências neste dataset. <a href="#/training">Treina um modelo</a> ou corre um lote no Data Explorer.'}</div>`;
    bar();
  }
  function bar() { const b = el.querySelector('#xpCmp'); if (b) { b.textContent = sel.size > 6 ? `Comparar (até 6; escolheste ${sel.size})` : sel.size ? `Comparar ${sel.size}` : 'Comparar'; b.disabled = sel.size < 2 || sel.size > 6; } }

  // ── uma experiência ──
  const pending = () => D && (D.experiment.status === 'running' || Object.values(D.experiment.analyses).some(a => ['running', 'importing'].includes(a.status)));
  async function detail(first) {
    const my = gen;
    clearTimeout(timer);
    try {
      const old = JSON.stringify(D), d = await A.api('xp_get', null, {ref: P.ref});
      if (my !== gen) return;
      const had = !!D?.analysis.val; D = d;
      if (first && d.experiment.dataset.version_id !== ver()) A.ctxFollow({dataset_id: d.experiment.dataset.id, version_id: d.experiment.dataset.version_id});
      if (JSON.stringify(d) !== old) draw();
      if (first) top();
      if (d.analysis.val && !had) items();
    } catch (e) { if (my !== gen) return; if (first) return fail(e); }
    if (pending()) timer = setTimeout(detail, document.hidden ? 30000 : 6000);
  }
  function matrix(c, names, small) {   // linha = anotado; a cor diz que parte dos objectos dessa linha foi parar a cada coluna
    const R = ['#ffffff', '#cce3fd', '#9dc8f7', '#6aabf1', '#338ced', '#2370cd', '#1757ac'], n = c.ids.length, lab = i => i < n ? names[c.ids[i]] ?? '#' + c.ids[i] : null;
    return `<div class="table-responsive"><table class="xp-cm"><thead><tr><th class="r">anotado ↓ · previsto →</th>${c.m.map((_, i) => `<th>${esc(lab(i) ?? 'não visto')}</th>`).join('')}</tr></thead><tbody>${c.m.map((r, i) => { const t = r.reduce((a, b) => a + b, 0); return `<tr><th class="r">${esc(lab(i) ?? 'sem objecto')}</th>${r.map((v, j) => {
      if (i === n && j === n) return '<td></td>';
      const f = t ? v / t : 0, k = v && i < n ? Math.min(6, 1 + Math.floor(f * 5.999)) : 0, tip = i === n ? `${v} detecções de «${lab(j)}» onde não há objecto` : j === n ? `${v} de ${t} «${lab(i)}» não vistos` : `${v} de ${t} «${lab(i)}» vistos como «${lab(j)}»`;
      return `<td style="background:${R[k]};color:${k > 4 ? '#fff' : '#191919'};${i === j ? 'outline:1px solid #6c757d;outline-offset:-1px;' : ''}" title="${esc(tip)}">${v}${!small && v && i < n ? `<div style="font-size:.68rem">${Math.round(100 * f)} %</div>` : ''}</td>`; }).join('')}</tr>`; }).join('')}</tbody></table></div>`;
  }
  const mtab = (rows) => `<div class="table-responsive"><table class="table table-sm small mb-0">${rows}</table></div>`;
  function metrics(x) {
    const V = x.evals.val, Q = x.evals.test, K = M.slice(0, 7), t = (V || Q);
    if (!t) return '';
    const row = (l, f, tip) => `<tr><td title="${esc(tip || '')}">${l}</td>${[V, Q].map((e, i) => i && !Q ? '' : `<td class="text-end">${e ? f(e) : '—'}</td>`).join('')}</tr>`;
    return `<div class="row g-3 mt-0"><div class="col-lg-5"><div class="ai-stat h-100" id="xpM"><b>Métricas</b>${mtab(`<thead><tr><th></th><th class="text-end">Validação</th>${Q ? '<th class="text-end">Teste</th>' : ''}</tr></thead><tbody>${K.map(k => row(k[1], e => k[3](e.total[k[0]]), k[5])).join('')}
        ${row('Contagem a mais ou a menos', e => sg(e.total.count_bias), 'Média por imagem: positivo quer dizer que o modelo conta a mais')}${row('Imagens com a contagem exacta', e => pc(e.total.count_exact))}${row('Certos / a mais / em falta', e => `${e.total.tp} / ${e.total.fp} / ${e.total.fn}`)}${row('Imagens', e => e.images)}${row('Limiar de confiança', e => num(e.conf, 2) + (e.conf_from === 'best_f1' ? ' *' : ''))}</tbody>`)}
        ${V?.conf_from === 'best_f1' ? '<div class="ai-meta">* o que dá o melhor F1 na validação</div>' : ''}${x.assumed ? '<div class="ai-meta">Inclui imagens sem cobertura registada, declaradas completas.</div>' : ''}</div></div>
      <div class="col-lg-7"><div class="ai-stat h-100"><b>Por classe</b> <span class="ai-meta">${V ? 'na validação' : 'no teste'}</span>${mtab(`<thead><tr><th>Classe</th><th class="text-end">Objectos</th>${K.map(k => `<th class="text-end" title="${esc(k[5])}">${k[1]}</th>`).join('')}</tr></thead><tbody>${t.classes.map(c => `<tr><td>${esc(c.name)}</td><td class="text-end">${c.gt}</td>${K.map(k => `<td class="text-end text-nowrap">${k[3](c[k[0]])}</td>`).join('')}</tr>`).join('')}</tbody>`)}</div></div></div>`;
  }
  function draw() {
    const x = D.experiment, a = D.analysis, can = D.can, an = x.analyses, busy = Object.values(an).some(v => ['running', 'importing'].includes(v.status)), bad = Object.values(an).find(v => v.status === 'failed'), sp = a[split] ? split : Object.keys(a)[0];
    const ass = el.querySelector('#xpAss')?.checked;
    CH.reset();
    el.innerHTML = `${head()}${back}<div class="d-flex flex-wrap gap-2 align-items-center"><h5 class="mb-0">${esc(x.name)}</h5>${badge(x.status)}<span class="ms-auto d-flex flex-wrap gap-2">${x.source === 'tr' ? `<a class="btn btn-sm btn-outline-secondary" href="#/training?run=${esc(x.uuid)}">Abrir em Training</a>` : ''}</span></div>
      <div class="ai-meta">${KIND[x.kind]} · ${esc(x.tool)} · modelo ${esc(x.model.id)} ${esc(x.model.version || 'por registar')} · «${esc(x.dataset.name)}» v${esc(x.dataset.number ?? '?')} · ${esc(x.created_by || '')} ${esc(ago(x.created_at))}</div>
      ${x.error ? `<div class="alert alert-danger py-2 mt-2">${esc(x.error)}</div>` : ''}<div id="xpMsg" class="small mt-1" role="status"></div>
      <div class="d-flex flex-wrap gap-2 mt-2" id="xpRes">${[['Latência', ms(x.ms), 'Tempo por imagem no servidor onde correu'], ['Memória da GPU', mb(x.vram_mb), 'Pico durante a inferência'], ...(x.kind === 'train' ? [['Memória no treino', mb(x.train_vram_mb), 'Pico durante o treino']] : []), ['Pesos do modelo', size(x.model.size), ''], ['Duração', dur(x.seconds), '']].map(([l, v, t]) => `<div class="ai-stat py-2" title="${t}"><div class="ai-meta">${l}</div><b>${v}</b></div>`).join('')}</div>
      ${metrics(x)}
      ${busy ? '<div class="alert alert-info py-2 mt-3"><span class="spinner-border spinner-border-sm"></span> A analisar os erros num servidor. A página actualiza-se sozinha.</div>' : ''}
      ${bad && !busy ? `<div class="alert alert-danger py-2 mt-3">A análise falhou: ${esc(bad.error)}</div>` : ''}
      ${can.analyze ? `<div class="ai-stat mt-3" id="xpAn"><b>Analisar os erros</b><div class="ai-meta">Compara as previsões já guardadas com as anotações: matriz de confusão, IoU, erros de contagem e imagens onde o modelo falha. Não volta a correr o modelo nem usa GPU.</div>
        ${D.ask_complete ? `<div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="xpAss" ${ass ? 'checked' : ''}><label class="form-check-label small" for="xpAss">As imagens de validação já anotadas têm todos os objectos destas classes, mesmo as que não têm cobertura registada</label></div>` : ''}<button class="btn btn-sm btn-primary mt-2" data-a="analyze">Analisar</button></div>`
        : !busy && !Object.keys(a).length && x.status === 'done' ? '<div class="ai-meta mt-3">Os erros desta experiência ainda não foram analisados. Tem de ser alguém com permissão para executar tarefas.</div>' : ''}
      ${sp ? `<h6 class="mt-4">Matriz de confusão ${a.val && a.test ? `<select class="form-select form-select-sm d-inline-block w-auto ms-2" data-split aria-label="Conjunto">${Object.keys(SP).map(k => `<option value="${k}" ${k === sp ? 'selected' : ''}>${SP[k]}</option>`).join('')}</select>` : `<span class="ai-meta">${SP[sp].toLowerCase()}</span>`}</h6><div id="xpCm">${matrix(a[sp].confusion, a[sp].names)}</div><div class="ai-meta mt-1">Na diagonal estão os acertos. A percentagem é a parte dos objectos anotados dessa classe.</div>` : ''}
      ${a.val ? '<h6 class="mt-4">Onde o modelo falha</h6><div id="xpEx"></div>' : ''}
      ${D.epochs.length ? `<h6 class="mt-4">Evolução no treino</h6><div class="row g-3">${CH.line('Qualidade na validação', ser(D.epochs, [['map50', 'mAP50'], ['map', 'mAP50-95']]), pc, 1)}${CH.line('Perda', ser(D.epochs, [['train_loss', 'treino'], ['val_loss', 'validação']]), v => num(v, 3))}</div>
        ${det('ep', 'Ver em tabela', epochs(D.epochs))}` : ''}
      ${origin(D.origin, x)}
      ${det('cfg', 'Configuração', kv(Object.entries(x.params)))}`;
    if (I) drawItems(); else if (a.val) el.querySelector('#xpEx').innerHTML = wait;
  }
  const ser = (rows, ks) => ks.map(([k, l], i) => ({l, c: window.AIIMG_CH.SLOTS[i], pts: rows.filter(r => typeof r[k] === 'number').map(r => [r.epoch, r[k]])}));
  const epochs = m => `<div style="max-height:320px;overflow:auto">${mtab(`<thead><tr><th>Época</th>${['mAP50', 'mAP50-95', 'Precisão', 'Recall', 'Perda treino', 'Perda validação'].map(t => `<th class="text-end">${t}</th>`).join('')}</tr></thead><tbody>${m.map(r => `<tr><td>${r.epoch}</td>${['map50', 'map', 'precision', 'recall'].map(k => `<td class="text-end">${pc(r[k])}</td>`).join('')}${['train_loss', 'val_loss'].map(k => `<td class="text-end">${num(r[k], 4)}</td>`).join('')}</tr>`).join('')}</tbody>`)}</div>`;
  const kv = r => `<table class="table table-sm small"><tbody>${r.map(([k, v]) => `<tr><th class="fw-normal ai-meta" style="width:230px">${esc(k)}</th><td style="word-break:break-word">${esc(v)}</td></tr>`).join('')}</tbody></table>`;
  function origin(o, x) {
    const xl = r => `<a href="#/experiments?ref=${esc(r.ref)}">${esc(r.name)}</a>`, h = v => v ? `<code title="${esc(v)}">${esc(String(v).slice(0, 16))}…</code>` : '—', ic = {true: ['check-circle-fill text-success', 'confirmado'], false: ['exclamation-triangle-fill text-danger', 'não confere'], null: ['dash-circle text-secondary', 'por confirmar']};
    const r = [['Dataset', `${esc(o.dataset.name)} v${esc(o.dataset.number ?? '?')} ${o.dataset.manifest_sha256 ? '· manifesto ' + h(o.dataset.manifest_sha256) : ''} <a href="#/explorer?version=${+o.dataset.version_id}">ver imagens</a>`],
      ['Modelo', o.model.version ? `<a href="#/models">${esc(o.model.id)}</a> ${esc(o.model.version)}${o.model.license ? ' · ' + esc(o.model.license) : ''}${o.model.weights.map(w => `<div>${esc(w.name)} ${size(w.size)} ${h(w.sha256)}</div>`).join('')}` : 'por registar'],
      ['Código', o.code.package ? `${esc(o.code.package)} ${esc(o.code.version || '')} · ${h(o.code.sha256)}` : '—'], ...(o.base ? [['Modelo de partida', `${esc(o.base.id)} ${esc(o.base.version)}${o.from ? ' · do treino ' + xl(o.from) : ''}`]] : o.from ? [['Treino de origem', xl(o.from)]] : []),
      ...(o.used_by.length ? [['Treinos a partir deste', o.used_by.map(xl).join(', ')]] : []), ...(o.request_sha ? [['Configuração do treino', h(o.request_sha) + (nil(o.seed) ? '' : ` · semente ${esc(o.seed)}`)]] : []), ['Tarefas', o.jobs.map(j => `<a href="#/jobs?job=${esc(j.job_uuid)}">${{train: 'treino', val: 'validação', test: 'teste', infer: 'inferência'}[j.kind]}${j.attempt > 1 ? ' ' + +j.attempt : ''}</a>`).join(', ') || '—']];
    return `<h6 class="mt-4">Origem</h6><div class="ai-stat" id="xpOr"><ul class="list-unstyled small mb-2">${o.checks.map(c => `<li><i class="bi bi-${ic[c.ok][0]}" title="${ic[c.ok][1]}" aria-label="${ic[c.ok][1]}"></i> ${esc(c.text)}${c.ok === false ? ': <b>não confere</b>' : ''}</li>`).join('')}</ul>
      <table class="table table-sm small mb-0"><tbody>${r.map(([k, v]) => `<tr><th class="fw-normal ai-meta" style="width:180px">${k}</th><td style="word-break:break-word">${v}</td></tr>`).join('')}</tbody></table>${o.environment ? `<details class="small mt-1" data-o="env" ${open.env ? 'open' : ''}><summary>Ambiente</summary>${kv(Object.entries(o.environment).map(([k, v]) => [k, typeof v === 'object' ? JSON.stringify(v) : v]))}</details>` : ''}</div>`;
  }

  // ── exemplos ──
  async function items() {
    const my = gen, n = ++seq;
    try { const r = await A.api('xp_items', null, {ref: P.ref, kind: E.kind, type: E.type, class: E.class, page: E.page}); if (my !== gen || n !== seq) return; I = r; drawItems(); }
    catch (e) { if (my === gen && n === seq) err(e); }
  }
  const COL = {fp: ['#dc3c3d', ''], fn: ['#257de0', '6 4'], hard: ['#f2a600', '2 3']};   // cor e traço: nunca só a cor
  const box = it => {
    const u = it.v?.thumb?.status === 'ready' ? it.v.thumb.url : null, mt = it.v?.meta?.meta, d = it.dims || (mt?.width ? [mt.width, mt.height] : null);
    if (!d) return u ? `<img src="${esc(u)}" loading="lazy" alt="">` : '<div class="xp-no"><i class="bi bi-image"></i></div>';
    return `<svg viewBox="0 0 ${+d[0]} ${+d[1]}" role="img" aria-label="${esc(it.name)}: ${it.errors.length} sítios assinalados">${u ? `<image href="${esc(u)}" width="${+d[0]}" height="${+d[1]}" preserveAspectRatio="none"/>` : ''}${it.errors.slice(0, 30).map(e => { const b = e.box.map(Number), g = `x="${b[0]}" y="${b[1]}" width="${b[2] - b[0]}" height="${b[3] - b[1]}" fill="none" vector-effect="non-scaling-stroke"`;
      return `<rect ${g} stroke="#fff" stroke-width="4"/><rect ${g} stroke="${COL[e.kind][0]}" stroke-width="2" stroke-dasharray="${COL[e.kind][1]}"><title>${esc(e.text)}</title></rect>`; }).join('')}</svg>`;
  };
  function drawItems() {
    const h = el?.querySelector('#xpEx'), a = D.analysis.val;
    if (!h || !I) return;
    const tot = k => Object.values(a.types[k] || {}).reduce((s, v) => s + v, 0), n = pick.size, v = I.version_id, vis = I.items.filter(i => i.in_version);
    const f = pick.size ? {shas: [...pick]} : {errors: Object.assign({analysis: I.analysis}, E.kind ? {kind: E.kind} : {})};
    h.innerHTML = `<div class="ai-meta mb-2">Imagens da validação, as piores primeiro. O erro pode ser do modelo ou da anotação: confirma antes de corrigir. O teste não aparece aqui, para continuar a servir de medida.</div>
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2"><div class="btn-group btn-group-sm" role="group" aria-label="Tipo de erro">${[['', 'Todos'], ...Object.entries(EK)].map(([k, t]) => `<button class="btn btn-outline-secondary ${E.kind === k ? 'active' : ''}" aria-pressed="${E.kind === k}" data-a="kind" data-k="${k}">${k ? `<svg width="18" height="8" aria-hidden="true"><line x1="0" x2="18" y1="4" y2="4" stroke="${COL[k][0]}" stroke-width="3" stroke-dasharray="${COL[k][1]}"/></svg> ` : ''}${t}${k ? ` (${tot(k)})` : ''}</button>`).join('')}</div>
        ${E.kind ? `<select class="form-select form-select-sm w-auto" data-e="type" aria-label="Motivo"><option value="">todos os motivos</option>${Object.entries(D.types[E.kind]).map(([k, t]) => `<option value="${k}" ${E.type === k ? 'selected' : ''}>${esc(t)} (${(a.types[E.kind] || {})[k] || 0})</option>`).join('')}</select>` : ''}
        <select class="form-select form-select-sm w-auto" data-e="class" aria-label="Classe"><option value="">todas as classes</option>${Object.entries(a.names).map(([k, t]) => `<option value="${esc(k)}" ${E.class === k ? 'selected' : ''}>${esc(t)}</option>`).join('')}</select></div>
      ${I.total ? `<div class="d-flex flex-wrap gap-2 align-items-center mb-2"><span class="small"><b>${n || I.total}</b> ${n ? 'escolhidas' : 'imagens'}</span>${n ? '<button class="btn btn-sm btn-link p-0" data-a="none">limpar</button>' : '<span class="ai-meta">escolhe algumas, ou usa todas</span>'}
          <span class="ms-auto d-flex flex-wrap gap-2">${D.can.review ? '<button class="btn btn-sm btn-primary" data-a="send" data-k="review">Rever no Annotation Studio</button>' : ''}${D.can.annotate ? `<button class="btn btn-sm btn-${D.can.review ? 'outline-' : ''}primary" data-a="send" data-k="annotate">Enviar para anotar</button>` : ''}${E.type || E.class ? (n ? `<a class="btn btn-sm btn-outline-secondary" href="${ex(v, f)}">Abrir no Data Explorer</a>` : '') : `<a class="btn btn-sm btn-outline-secondary" href="${ex(v, f)}">Abrir no Data Explorer</a>`}</span></div>
        <div class="xp-grid">${I.items.map(it => `<div class="xp-card" data-sha="${esc(it.sha256)}">${it.in_version ? `<input type="checkbox" class="form-check-input" data-img="${esc(it.sha256)}" ${pick.has(it.sha256) ? 'checked' : ''} aria-label="Escolher ${esc(it.name)}">` : ''}<a href="#/annotation?version=${+v}&sha=${esc(it.sha256)}" title="Abrir no Annotation Studio">${box(it)}</a>
          <div class="p-2"><div class="small text-truncate" title="${esc(it.name)}">${esc(it.name)}</div><div class="ai-meta">${it.gt} anotados, ${it.pred} previstos</div><ul>${it.errors.slice(0, 12).map(e => `<li>${esc(e.text)}</li>`).join('')}${it.errors.length > 12 ? `<li class="ai-meta">e mais ${it.errors.length - 12}</li>` : ''}</ul></div></div>`).join('')}</div>
        ${I.pages > 1 ? `<div class="d-flex justify-content-center gap-2 align-items-center mt-2"><button class="btn btn-sm btn-outline-secondary" data-a="page" data-n="${I.page - 1}" ${I.page ? '' : 'disabled'}>‹ anteriores</button><span class="small">${I.page + 1} de ${I.pages}</span><button class="btn btn-sm btn-outline-secondary" data-a="page" data-n="${I.page + 1}" ${I.page + 1 < I.pages ? '' : 'disabled'}>seguintes ›</button></div>` : ''}` : '<div class="ai-empty">Nenhuma imagem com estes erros.</div>'}`;
  }
  const ex = (v, f) => `#/explorer?version=${+v}&f=${esc(encodeURIComponent(JSON.stringify(f)))}`;

  // ── comparar ──
  async function compare() {
    const my = gen;
    try { const r = await A.api('xp_compare', null, {refs: P.compare}); if (my !== gen) return; X = r; } catch (e) { if (my === gen) fail(e); return; }
    const used = new Set(), S = window.AIIMG_CH.SLOTS;   // cada experiência mantém a cor enquanto a página está aberta
    for (const x of X.experiments) if (slot.has(x.ref) && !used.has(slot.get(x.ref))) used.add(slot.get(x.ref)); else slot.delete(x.ref);
    for (const x of X.experiments) if (!slot.has(x.ref)) { const c = S.find(c => !used.has(c)); slot.set(x.ref, c); used.add(c); }
    drawCompare(); top();
  }
  function hyper() {   // [nome, [valores]], as diferenças primeiro
    const xs = X.experiments, G = [['Implementação', x => x.tool], ['Modelo de partida', x => x.base ? `${x.base.id} ${x.base.version}` : '—'], ['Versão do dataset', x => `${x.dataset.name} v${x.dataset.number ?? '?'}`], ['Classes', x => x.classes.map(c => c.name).sort().join(', ')], ['Imagens', x => x.images]], ks = [...new Set(xs.flatMap(x => Object.keys(x.params)))];
    const r = [...G.map(([k, f]) => [k, xs.map(f)]), ...ks.map(k => [k, xs.map(x => x.params[k])])].map(([k, v]) => [k, v, new Set(v.map(String)).size > 1]);
    return [...r.filter(x => x[2]), ...r.filter(x => !x[2])];
  }
  function drawCompare() {
    const xs = X.experiments, same = new Set(xs.map(x => x.evals.val?.truth_sha)).size === 1, n = x => `<span class="d-inline-block" style="width:10px;height:10px;border-radius:50%;background:${slot.get(x.ref)}"></span> <a href="#/experiments?ref=${esc(x.ref)}">${esc(x.name)}</a>`;
    const hd = `<thead><tr><th></th>${xs.map(x => `<th class="text-end" style="min-width:130px">${n(x)}</th>`).join('')}</tr></thead>`, H = hyper(), df = H.filter(h => h[2]).length;
    const row = ([k, l, f, fmt, dir, tip], i) => { const v = xs.map(f), ok = v.filter(z => !nil(z)), best = (i > 6 || same) && ok.length > 1 && new Set(ok).size > 1 ? (dir > 0 ? Math.max(...ok) : Math.min(...ok)) : null; return `<tr><td title="${esc(tip)}">${l}</td>${v.map(z => `<td class="text-end">${z === best && best !== null ? `<b>${fmt(z)}</b> <i class="bi bi-star-fill ai-meta" title="melhor" aria-label="melhor"></i>` : fmt(z)}</td>`).join('')}</tr>`; };
    const sr = k => xs.map(x => ({l: x.name, c: slot.get(x.ref), pts: x.series.filter(r => typeof r[k] === 'number').map(r => [r.epoch, r[k]])}));
    CH.reset();
    el.innerHTML = `${head('comparação')}${back}<div id="xpMsg" class="small" role="status"></div>${X.notes.length ? `<div class="alert alert-warning py-2 small"><ul class="mb-0 ps-3">${X.notes.map(t => `<li>${esc(t)}</li>`).join('')}</ul></div>` : ''}
      <div class="d-flex align-items-center"><h6 class="mb-0">Na validação</h6><button class="btn btn-sm btn-outline-secondary ms-auto" data-a="csv"><i class="bi bi-download"></i> CSV</button></div>
      <div id="xpCt">${mtab(hd + `<tbody>${M.map(row).join('')}${xs.some(x => x.evals.test) ? `<tr><td colspan="${xs.length + 1}" class="ai-meta pt-3">No teste</td></tr>${[M[0], M[1], M[2]].map(k => `<tr><td>${k[1]}</td>${xs.map(x => `<td class="text-end">${pc(x.evals.test?.total[k[0]])}</td>`).join('')}</tr>`).join('')}` : ''}</tbody>`)}</div>
      ${xs.some(x => x.series.length) ? `<h6 class="mt-4">Evolução no treino</h6><div class="row g-3">${CH.line('mAP50-95 na validação', sr('map'), pc, 1)}${CH.line('Perda na validação', sr('val_loss'), v => num(v, 3))}${CH.line('Perda no treino', sr('train_loss'), v => num(v, 3))}</div><div class="ai-meta mt-1">As perdas de implementações diferentes não se comparam entre si. Os valores por época estão na página de cada treino.</div>` : ''}
      <h6 class="mt-4">Hiperparâmetros <label class="small fw-normal ms-2"><input type="checkbox" id="xpDf" class="form-check-input" ${onlyDiff ? 'checked' : ''}> só as diferenças (${df})</label></h6>
      <div id="xpHy">${H.some(h => h[2] || !onlyDiff) ? mtab(hd + `<tbody>${H.filter(h => h[2] || !onlyDiff).map(([k, v, d]) => `<tr><td>${d ? `<b>${esc(k)}</b>` : esc(k)}</td>${v.map(z => `<td class="text-end" style="word-break:break-word">${nil(z) ? '—' : esc(z)}</td>`).join('')}</tr>`).join('')}</tbody>`) : '<div class="ai-meta">A configuração é a mesma.</div>'}</div>
      <h6 class="mt-4">Matrizes de confusão</h6><div class="row g-3">${xs.map(x => `<div class="col-lg-6"><div class="ai-stat h-100"><div class="small mb-1">${n(x)}</div>${x.confusion ? matrix(x.confusion, x.confusion.names, true) : `<div class="ai-meta">Por analisar. <a href="#/experiments?ref=${esc(x.ref)}">Abrir</a></div>`}</div></div>`).join('')}</div>`;
  }
  function csv() {
    const xs = X.experiments, q = v => { let s = nil(v) ? '' : String(v); if (/^[=+\-@\t\r]/.test(s) && isNaN(+s)) s = "'" + s; return /[",\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s; };   // nomes que pareçam fórmulas não correm na folha de cálculo
    const T = [['', ...xs.map(x => x.name)], ['referência', ...xs.map(x => x.ref)], ['modelo', ...xs.map(x => `${x.model.id} ${x.model.version || ''}`)], ...['val', 'test'].flatMap(s => ['f1', 'ap', 'ap50', 'precision', 'recall', 'iou', 'count_mae', 'count_bias', 'count_exact', 'gt', 'tp', 'fp', 'fn'].map(k => [`${s}.${k}`, ...xs.map(x => x.evals[s]?.total[k])])),
      ['latencia_ms', ...xs.map(x => x.ms)], ['vram_mb', ...xs.map(x => x.vram_mb)], ['pesos_bytes', ...xs.map(x => x.model.size)], ...hyper().map(([k, v]) => [k, ...v])];
    return '\ufeff' + T.map(r => r.map(q).join(',')).join('\r\n');
  }

  async function onClick(ev) {
    const s = ev.target.closest('th[data-s]');
    if (s) { const k = s.dataset.s; F.desc = F.by === k ? !F.desc : !(k === 'name' || M.some(m => m[0] === k && m[4] < 0)); F.by = k; rows(); return el.querySelector(`th[data-s="${k}"]`)?.focus(); }
    const b = ev.target.closest('[data-a]');
    if (!b) return;
    ev.preventDefault();
    const k = b.dataset.a, my = gen;
    if (k === 'compare') return A.go('experiments', {compare: [...sel].join(',')});
    if (k === 'kind') { E = {kind: b.dataset.k, type: '', class: E.class, page: 0}; pick.clear(); return items(); }
    if (k === 'page') { E.page = +b.dataset.n; return items(); }
    if (k === 'none') { pick.clear(); return drawItems(); }
    if (k === 'csv') { const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([csv()], {type: 'text/csv;charset=utf-8'})); a.download = 'experiencias.csv'; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 5000); return; }
    b.disabled = true; say('');
    try {
      if (k === 'analyze') { await A.api('xp_analyze', Object.assign({ref: P.ref}, el.querySelector('#xpAss')?.checked ? {assume_complete: true} : {})); if (my === gen) await detail(); }
      else if (k === 'send') {
        const q = Object.assign({ref: P.ref, purpose: b.dataset.k}, E.kind ? {kind: E.kind} : {}, E.type ? {type: E.type} : {}, E.class !== '' ? {class: +E.class} : {}, pick.size ? {shas: [...pick]} : {});
        const r = await A.api('xp_select', q);
        if (my !== gen) return;
        say(`<span class="text-success">Selecção com ${r.selection.count} imagens criada.</span> <a href="#/annotation?selection=${+r.selection.id}">Abrir no Annotation Studio</a> · <a href="${ex(r.version_id, {selection: r.selection.id})}">ver no Data Explorer</a>`);
        el.querySelector('#xpMsg').scrollIntoView({block: 'center'});
      }
    } catch (e) { if (my === gen) err(e); }
    if (my === gen && b.isConnected) b.disabled = false;
  }
  function onChange(ev) {
    const t = ev.target, d = t.dataset;
    if (d.pick) { t.checked ? sel.add(d.pick) : sel.delete(d.pick); bar(); }
    else if (d.img) { t.checked ? pick.add(d.img) : pick.delete(d.img); const y = d.img; drawItems(); el.querySelector(`[data-img="${y}"]`)?.focus(); }
    else if (d.f) { F[d.f] = t.value; list(); }
    else if (d.e) { E[d.e] = t.value; E.page = 0; pick.clear(); items(); }
    else if ('split' in d) { split = t.value; const a = D.analysis[split]; el.querySelector('#xpCm').innerHTML = matrix(a.confusion, a.names); }
    else if (t.id === 'xpDf') { onlyDiff = t.checked; drawCompare(); }
  }
  function onInput(ev) { if (ev.target.id === 'xpQ') { F.q = ev.target.value; clearTimeout(qt); qt = setTimeout(list, 300); } }
  document.addEventListener('toggle', ev => { if (el && el.contains(ev.target) && ev.target.dataset?.o) open[ev.target.dataset.o] = ev.target.open; }, true);
  A.register('experiments', {render, onData() {}, destroy});
})();
