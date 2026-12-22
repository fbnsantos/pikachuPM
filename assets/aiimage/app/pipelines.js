// AI Image → Pipelines: editor visual, execuções e disparos automáticos (api/aiimage_pipelines.php).
//   #/pipelines                        pipelines do projecto e últimas execuções
//   #/pipelines?new=1[&t=<modelo>]     pipeline novo, vazio ou a partir de um modelo
//   #/pipelines?edit=<uuid>[&number=]  editor (uma versão antiga abre-se para consulta ou para voltar a gravar)
//   #/pipelines?run=<uuid>             uma execução
// O documento JSON é a única fonte: a tela (pipelines_canvas.js) e a lista mostram o mesmo, e tudo se faz também sem rato, no painel do nó.
// O PK valida tudo outra vez: o que aqui se impede é só para ajudar.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, P = {}, gen = 0, timer = null, O = null, OPS = {}, W = null, cv = null, armed = '', vt = null, R = null, probs = [], sel = null, selE = null, asList = false, conns = null, vseq = 0;
  // W = o que se está a editar; sobrevive a mudar de página ou de dataset: {uuid, base, number, name, description, doc, clean, undo[], redo[], versions, triggers, status}
  const ST = {pending: ['por correr', 'secondary'], starting: ['a lançar', 'primary'], running: ['a correr', 'primary'], waiting: ['à espera', 'warning text-dark'], done: ['feito', 'success'], skipped: ['saltado', 'light text-dark border'], failed: ['falhou', 'danger'], cancelled: ['cancelado', 'dark']};
  const SRC = {manual: 'à mão', schedule: 'horário', data: 'dados novos'}, COL = {'Dados': '#0d6efd', 'Modelos': '#6f42c1', 'Anotação': '#d6336c', 'Treino': '#198754'}, DAYS = ['seg', 'ter', 'qua', 'qui', 'sex', 'sáb', 'dom'];
  const badge = s => { const [t, c] = ST[s] || [s, 'secondary']; return `<span class="badge bg-${c}">${esc(t)}</span>`; };
  const ver = () => A.ctx?.version_id || null, clone = x => JSON.parse(JSON.stringify(x)), dirty = () => !!W && JSON.stringify([W.name, W.description, W.doc]) !== W.clean;
  const btn = (a, l, cls = 'outline-secondary', d = '') => `<button type="button" class="btn btn-sm btn-${cls}" data-a="${a}" ${d}>${armed === a ? 'Confirmar: ' + l.toLowerCase() : l}</button>`;
  const head = x => `<h4><i class="bi bi-diagram-3"></i> Pipelines${x ? ` <span class="ai-meta fs-6">${esc(x)}</span>` : ''}</h4>`, back = '<div class="mb-2"><a href="#/pipelines"><i class="bi bi-arrow-left"></i> pipelines</a></div>';
  const fail = e => { if (el) el.innerHTML = `<div class="alert alert-danger">${esc(e.message)} <a href="#/pipelines">voltar</a></div>`; };
  const msg = (t, good, box = el) => { const m = box?.querySelector('.plMsg'); if (m) { m.className = 'plMsg small ' + (good ? 'text-success' : 'text-danger'); m.textContent = t; } };
  const N = id => W.doc.nodes.find(n => n.id === id), ek = e => `${e.from.node}.${e.from.port}>${e.to.node}.${e.to.port}`;
  const outs = n => Object.fromEntries(Object.entries(OPS[n.op].out).map(([k, t]) => { const b = (OPS[n.op].out_by || {})[k]; return [k, b ? b[1][n.params[b[0]]] : t]; }));
  const shown = (sp, p) => Object.entries(sp.show || {}).every(([k, v]) => v.includes(p[k]));
  const save_ = (name, text) => { const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([text], {type: 'application/json'})); a.download = name; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 5000); };

  async function render(container, data, params) {
    el = container.appendChild(document.createElement('div')); clearTimeout(timer); P = params || {}; gen++; armed = ''; R = null; sel = selE = null; probs = []; O = null;
    el.addEventListener('click', onClick); el.addEventListener('change', onChange); el.addEventListener('keydown', onKey);
    el.addEventListener('dragstart', e => { const b = e.target.closest?.('[data-add]'); if (b) e.dataTransfer.setData('text/pk-op', b.dataset.add); });
    if (P.run) return run(true);
    if (!ver()) { el.innerHTML = head() + '<div class="ai-empty">Escolhe um projecto e um dataset no topo.</div>'; return; }
    return P.new || P.edit ? edit() : list();
  }
  function destroy() { gen++; clearTimeout(timer); clearTimeout(vt); cv?.destroy(); cv = null; el = null; }
  const later = (f, ms) => { const my = gen; clearTimeout(timer); timer = setTimeout(() => { if (my === gen) f(); }, ms); };
  window.addEventListener('beforeunload', e => { if (dirty()) { e.preventDefault(); e.returnValue = ''; } });

  // ── lista ──
  const runRow = r => { const c = r.counts, tot = Object.values(c).reduce((a, b) => a + b, 0); return `<tr><td><a href="#/pipelines?run=${esc(r.uuid)}">${esc(r.name)}</a> <span class="ai-meta">v${r.number}</span></td><td>${badge(r.status)}${r.status === 'running' && c.waiting ? ' <span class="ai-meta">à espera de pessoas</span>' : ''}</td><td>${(c.done || 0)} de ${tot} nós</td><td>${esc(SRC[r.source] || r.source)}</td><td>${esc(r.by || '—')}</td><td class="ai-meta">há ${esc(A.ago(r.created_at))}</td></tr>`; };
  async function list() {
    const my = gen; if (!el.innerHTML) el.innerHTML = head() + '<div class="ai-meta">A carregar…</div>';
    let l, r, o;
    try { [l, r, o] = await Promise.all([A.api('pl_list', null, {version_id: ver(), ...(P.archived ? {archived: 1} : {})}), A.api('pl_runs', null, {version_id: ver()}), O || A.api('pl_options', null, {version_id: ver()})]); } catch (e) { if (my === gen) fail(e); return; }
    if (my !== gen) return;
    options(o); const can = l.caps.includes('run');
    el.innerHTML = `${head(l.project)}<div class="ai-meta mb-3" style="max-width:900px">Um pipeline encadeia operações da plataforma. As tarefas correm nos servidores, pelo Job Manager, e cada resultado fica com a sua origem.</div>
      ${dirty() ? `<div class="alert alert-warning py-2">Tens alterações por gravar em «${esc(W.name || 'pipeline novo')}». <a href="#/pipelines?${W.uuid ? 'edit=' + esc(W.uuid) : 'new=1'}">Continuar</a></div>` : ''}
      ${can && !P.archived ? `<div class="d-flex flex-wrap gap-2 mb-3"><a class="btn btn-primary" href="#/pipelines?new=1&amp;t=blank"><i class="bi bi-plus-lg"></i> Novo pipeline</a>${btn('import', '<i class="bi bi-upload"></i> Importar JSON')}</div><div class="plMsg small"></div>` : ''}
      ${l.pipelines.length ? `<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Pipeline</th><th>Operações</th><th>Última execução</th><th>Automático</th><th>Alterado</th></tr></thead><tbody>${l.pipelines.map(p => `<tr><td><a href="#/pipelines?edit=${esc(p.uuid)}">${esc(p.name)}</a> <span class="ai-meta">v${p.number}</span>${p.problems ? ' <span class="badge bg-warning text-dark">incompleto</span>' : ''}${p.description ? `<div class="ai-meta">${esc(p.description)}</div>` : ''}</td>
        <td>${p.ops.slice(0, 12).map(x => `<i class="bi bi-${esc(OPS[x]?.icon || 'square')}" title="${esc(OPS[x]?.label || x)}"></i>`).join(' ')}${p.ops.length > 12 ? ' …' : ''}</td><td>${p.last_run ? `<a href="#/pipelines?run=${esc(p.last_run.uuid)}">${badge(p.last_run.status)}</a>` : '—'}</td><td>${p.triggers || '—'}</td><td class="ai-meta">há ${esc(A.ago(p.updated_at))}</td></tr>`).join('')}</tbody></table></div>`
        : P.archived ? '<div class="ai-empty">Não há pipelines arquivados.</div>' : '<div class="ai-empty">Ainda não há pipelines neste projecto.</div>'}
      ${can && !P.archived ? `<h6 class="mt-4">Começar por um modelo</h6><div class="ai-grid">${o.templates.map((t, i) => `<div class="ai-card"><h6>${esc(t.name)}</h6><div class="small">${esc(t.desc)}</div><div class="ai-actions"><a class="btn btn-sm btn-outline-primary" href="#/pipelines?new=1&amp;t=${i}">Usar</a></div></div>`).join('')}</div>` : ''}
      ${r.runs.length && !P.archived ? `<h6 class="mt-4">Execuções</h6><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Pipeline</th><th>Estado</th><th>Progresso</th><th>Lançada</th><th>Quem</th><th></th></tr></thead><tbody>${r.runs.slice(0, 30).map(runRow).join('')}</tbody></table></div>` : ''}
      <div class="mt-3">${P.archived ? '<a href="#/pipelines">ver os activos</a>' : '<a href="#/pipelines?archived=1">ver os arquivados</a>'}</div>`;
    if (r.runs.some(x => x.status === 'running')) later(list, 8000);
  }
  function options(o) { O = o; OPS = Object.fromEntries(o.ops.map(x => [x.id, {...x, in: Object.fromEntries(Object.entries(x.in).filter(([k]) => k !== 'after')),   /* «só depois de» existe em todos: trata-se à parte */ out: Array.isArray(x.out) ? {} : x.out}])); }

  // ── editor ──
  const mk = (r, extra) => { const w = {uuid: null, base: 0, number: 0, name: '', description: '', versions: [], triggers: [], status: 'active', undo: [], redo: [], ...r, ...extra}; w.clean = JSON.stringify([w.name, w.description, w.doc]); return w; };
  function filled(d) {   // completa um documento com os valores por omissão, para o editor não ter de adivinhar
    const nodes = (d.nodes || []).filter(n => OPS[n.op]).map(n => ({id: String(n.id), op: n.op, v: OPS[n.op].v, label: n.label || OPS[n.op].label, params: {...Object.fromEntries(Object.entries(OPS[n.op].params).map(([k, s]) => [k, clone(s.def)])), ...(n.params || {})}, position: {x: +n.position?.x || 0, y: +n.position?.y || 0}}));
    return {format: O.format, nodes, edges: (d.edges || []).map(e => ({from: {...e.from}, to: {...e.to}})), settings: {max_parallel: 3, retries: 1, cache: true, on_fail: 'continue', server_id: 0, ...(d.settings || {})}};
  }
  async function edit() {
    const my = gen; el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    try {
      const g = P.edit ? await A.api('pl_get', null, {uuid: P.edit, ...(P.number ? {number: P.number} : {})}) : null;   // um pipeline pode ser de outro projecto que não o do topo
      const o = await A.api('pl_options', null, {version_id: ver(), ...(g ? {project_id: g.pipeline.project_id} : {})}); if (my !== gen) return; options(o);
      const same = W && dirty() && (P.new ? !W.uuid && !imported && (P.t === undefined || P.t === W.t) : W.uuid === P.edit && !P.number);
      if (!same) {
        if (dirty()) { el.innerHTML = `${back}<div class="alert alert-warning">Tens alterações por gravar em «${esc(W.name || 'pipeline novo')}».<div class="d-flex gap-2 mt-2"><a class="btn btn-sm btn-primary" href="#/pipelines?${W.uuid ? 'edit=' + esc(W.uuid) : 'new=1'}">Continuar a editar</a>${btn('drop', 'Perder essas alterações', 'outline-danger')}</div></div>`; return; }
        if (P.new) { const t = P.t === 'import' ? imported : O.templates[P.t]; W = mk({name: t?.name || '', description: t?.desc || '', doc: filled(t?.doc || t || {})}); W.t = P.t; if (t) W.clean = ''; imported = null; }   // um modelo ou um ficheiro ainda não está gravado
        else { const r = g; W = mk({uuid: r.pipeline.uuid, base: r.pipeline.number, number: r.number, name: r.pipeline.name, description: r.pipeline.description || '', doc: filled(r.document), versions: r.versions, triggers: r.triggers, status: r.pipeline.status}); }
      }
    } catch (e) { if (my === gen) fail(e); return; }
    if (my !== gen) return;
    if (P.new && P.t !== undefined) history.replaceState(null, '', location.hash.replace(/([?&])t=[^&]*&?/, '$1').replace(/[?&]$/, ''));   // recarregar a página não volta a perguntar
    const groups = {}; O.ops.forEach(o => (groups[o.group] ||= []).push(o)); const can = editable();
    el.innerHTML = `${back}<style>.pl-ed{display:grid;grid-template-columns:172px minmax(0,1fr) 330px;gap:10px}.pl-cv{height:560px}.pl-pal button{display:flex;gap:7px;align-items:center;width:100%;text-align:left;border:1px solid #dee2e6;border-left:4px solid var(--g);background:#fff;border-radius:6px;padding:4px 7px;margin-bottom:4px;font-size:.82em}.pl-side{max-height:560px;overflow:auto}
      @media (max-width:1100px){.pl-ed{grid-template-columns:minmax(0,1fr)}.pl-pal{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:4px}.pl-pal h6{grid-column:1/-1}.pl-cv{height:420px}.pl-side{max-height:none}}</style>
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2"><input class="form-control form-control-sm" style="max-width:320px" data-w="name" maxlength="120" placeholder="Nome do pipeline" aria-label="Nome do pipeline" value="${esc(W.name)}" ${can ? '' : 'disabled'}><span id="plTop"></span></div>
      <div class="plMsg small mb-1"></div><div id="plProb"></div>
      <div class="pl-ed"><div class="pl-pal">${can ? Object.entries(groups).map(([g, l]) => `<h6 class="ai-meta mb-1">${esc(g)}</h6>${l.map(o => `<button type="button" draggable="true" data-add="${o.id}" style="--g:${COL[g] || '#6c757d'}" title="${esc(o.desc)}"><i class="bi bi-${esc(o.icon)}"></i> ${esc(o.label)}</button>`).join('')}`).join('') : ''}</div>
      <div><div class="pl-cv" id="plCv" tabindex="0" aria-label="Tela do pipeline"></div><div id="plList"></div></div><div class="pl-side" id="plSide"></div></div>`;
    draw(); validate(0);
    try { const c = await tela(el.querySelector('#plCv'), can); if (my !== gen) { c?.destroy(); return; } cv = c; paint(); }
    catch (e) { if (my !== gen) return; asList = true; draw(); msg(e.message + '. Podes continuar em lista.'); }
  }
  let imported = null;
  const editable = () => O.caps.includes('run') && W.status === 'active';
  const tela = async (host, ed) => { await A.lib('pipelines_canvas', 'pipelines'); return window.AIIMG_PLC.mount(host, {edit: ed, ops: OPS, types: O.types, valid: c => !why(c.source, c.sourceHandle, c.target, c.targetHandle), on: {
    connect: c => link(c.source, c.sourceHandle, c.target, c.targetHandle), move: l => { if (!l.some(m => { const n = N(m.id); return n && (n.position.x !== m.x || n.position.y !== m.y); })) return; mark(); l.forEach(m => { const n = N(m.id); if (n) n.position = {x: m.x, y: m.y}; }); draw(); }, select: id => { sel = id; selE = null; draw(); }, edge: id => { selE = id; sel = null; draw(); }, drop: (op, x, y) => add(op, x, y)}}); };
  // Porque é que uma ligação não se pode fazer ('' = pode)
  function why(a, ap, b, bp) {
    const x = N(a), y = N(b); if (!x || !y) return 'nó desconhecido'; if (a === b) return 'um nó não se liga a si próprio';
    const t = outs(x)[ap], i = bp === 'after' ? ['after'] : OPS[y.op].in[bp]; if (!t || !i) return 'porta desconhecida';
    if (!O.accepts[i[0]].includes(t)) return `sai «${O.types[t]}» e a entrada precisa de «${O.types[i[0]]}»`;
    const st = [b], seen = new Set(); while (st.length) { const n = st.pop(); if (n === a) return 'fazia um ciclo'; if (!seen.has(n)) { seen.add(n); W.doc.edges.forEach(e => { if (e.from.node === n) st.push(e.to.node); }); } }
    return '';
  }
  function mark() { W.undo.push(JSON.stringify(W.doc)); if (W.undo.length > 60) W.undo.shift(); W.redo = []; armed = ''; }
  const changed = () => { draw(); validate(); };
  function link(a, ap, b, bp) {
    const w = why(a, ap, b, bp); if (w) return msg('Ligação recusada: ' + w);
    const e = {from: {node: a, port: ap}, to: {node: b, port: bp}}; if (W.doc.edges.some(x => ek(x) === ek(e))) return;
    mark(); if (bp !== 'after' && !OPS[N(b).op].in[bp][2]) W.doc.edges = W.doc.edges.filter(x => !(x.to.node === b && x.to.port === bp));   // só cabe uma: a nova substitui
    W.doc.edges.push(e); msg('', true); changed();
  }
  function add(op, x, y) {
    if (W.doc.nodes.length >= 40) return msg('Até 40 nós');
    let k = 1; while (N(op + (k > 1 ? k : ''))) k++; const id = op + (k > 1 ? k : ''), prev = N(sel); mark();
    if (x === undefined) { if (prev) { x = prev.position.x + 270; y = prev.position.y; } else { const m = Math.max(-270, ...W.doc.nodes.map(n => n.position.x)); x = m + 270; y = 40; } while (W.doc.nodes.some(n => Math.abs(n.position.x - x) < 200 && Math.abs(n.position.y - y) < 110)) y += 130; }
    W.doc.nodes.push({id, op, v: OPS[op].v, label: OPS[op].label + (k > 1 ? ' ' + k : ''), params: Object.fromEntries(Object.entries(OPS[op].params).map(([q, s]) => [q, clone(s.def)])), position: {x, y}});
    if (prev) {   // liga-se ao nó escolhido, se servir: primeiro pela porta mais específica (um lote antes de uma lista de imagens)
      const gen_ = t => ['images', 'version'].includes(t), l = Object.entries(OPS[op].in).filter(([ip, i]) => i[1] || (OPS[op].need_one || []).includes(ip)).flatMap(([ip, i]) => Object.entries(outs(prev)).filter(([, t]) => O.accepts[i[0]].includes(t)).map(([p, t]) => [p, ip, (t === i[0] ? 2 : 0) + (gen_(t) ? 0 : 1)])).sort((a, b) => b[2] - a[2]);
      if (l.length) W.doc.edges.push({from: {node: prev.id, port: l[0][0]}, to: {node: id, port: l[0][1]}});
    }
    sel = id; selE = null; changed(); if (cv && !prev) requestAnimationFrame(() => cv?.fit());
  }
  function layout() {   // colunas por profundidade
    const d = {}; const dep = id => d[id] ?? (d[id] = 0, d[id] = Math.max(0, ...W.doc.edges.filter(e => e.to.node === id).map(e => dep(e.from.node) + 1))); W.doc.nodes.forEach(n => dep(n.id)); const row = {};
    mark(); W.doc.nodes.forEach(n => { const c = d[n.id], y = row[c] || 0; n.position = {x: c * 270, y}; row[c] = y + 90 + 22 * (Object.keys(OPS[n.op].in).length + Object.keys(OPS[n.op].out).length); }); draw(); setTimeout(() => cv?.fit(), 60);
  }
  function validate(ms = 500) {
    clearTimeout(vt); const my = gen, q = ++vseq;
    vt = setTimeout(async () => { try { const r = await A.api('pl_validate', {version_id: ver(), document: W.doc}); if (my !== gen || q !== vseq) return; probs = r.problems; } catch (e) { if (my !== gen || q !== vseq) return; probs = [{msg: e.message}]; } problems(); paint(); }, ms);
  }
  const sum = n => { const p = n.params; return p.model ? p.model.id : p.base ? p.base.id : p.student ? p.student.id : n.op === 'dataset' ? OPS.dataset.params.images.values.find(v => v[0] === p.images)?.[1] : n.op === 'import' ? p.collection : ''; };
  function paint() {
    if (!cv || !W) return; const bad = new Set(probs.map(p => p.node)), be = new Set(probs.map(p => p.edge));
    cv.set(W.doc.nodes.map(n => ({id: n.id, op: n.op, label: n.label, x: n.position.x, y: n.position.y, out: outs(n), color: COL[OPS[n.op].group], sub: sum(n), bad: bad.has(n.id), selected: n.id === sel})), W.doc.edges.map(e => ({id: ek(e), a: e.from.node, ap: e.from.port, b: e.to.node, bp: e.to.port, bad: be.has(ek(e)), selected: ek(e) === selE})));
  }
  function problems() { const b = el?.querySelector('#plProb'); if (b) b.innerHTML = probs.length ? `<details class="alert alert-warning py-1 px-2 small mb-2" ${probs.length < 4 ? 'open' : ''}><summary>Falta resolver ${probs.length} ${probs.length === 1 ? 'ponto' : 'pontos'} para se poder executar</summary><ul class="mb-0 ps-3">${probs.map(p => `<li>${p.node ? `<a href="#" data-pick="${esc(p.node)}">${esc(p.msg)}</a>` : esc(p.msg)}</li>`).join('')}</ul></details>` : ''; }
  function draw() {
    if (!el || !W || R || !el.querySelector('#plTop')) return; const can = editable(), d = dirty(), act = document.activeElement, fk = act?.dataset?.k;
    el.querySelector('#plTop').innerHTML = `<span class="d-flex flex-wrap gap-1 align-items-center">${W.number ? `<span class="ai-meta">versão ${W.number}${W.number !== W.base ? ` (a actual é a ${W.base})` : ''}</span>` : ''}${d ? '<span class="badge bg-warning text-dark">por gravar</span>' : ''}
      ${can ? btn('save', '<i class="bi bi-save"></i> Gravar', d || !W.uuid ? 'primary' : 'outline-secondary') + btn('exec', '<i class="bi bi-play-fill"></i> Executar', 'success') + btn('auto', '<i class="bi bi-clock"></i> Automático') + btn('undo', '<i class="bi bi-arrow-counterclockwise"></i>', 'outline-secondary', `title="Anular" aria-label="Anular" ${W.undo.length ? '' : 'disabled'}`) + btn('redo', '<i class="bi bi-arrow-clockwise"></i>', 'outline-secondary', `title="Refazer" aria-label="Refazer" ${W.redo.length ? '' : 'disabled'}`) + btn('layout', 'Arrumar') : ''}
      ${btn('view', asList ? 'Ver tela' : 'Ver lista')}${btn('export', '<i class="bi bi-download"></i> JSON')}</span>`;
    el.querySelector('#plCv').hidden = asList;
    el.querySelector('#plList').innerHTML = asList ? W.doc.nodes.length ? `<div class="list-group">${W.doc.nodes.map(n => `<button type="button" class="list-group-item list-group-item-action ${n.id === sel ? 'active' : ''}" data-pick="${esc(n.id)}" data-k="l:${esc(n.id)}"><i class="bi bi-${esc(OPS[n.op].icon)}"></i> <b>${esc(n.label)}</b><div class="small">${W.doc.edges.filter(e => e.to.node === n.id).map(e => `← ${esc(N(e.from.node)?.label)} (${e.to.port === 'after' ? 'só depois' : esc(O.types[outs(N(e.from.node))[e.from.port]])})`).join(' · ') || 'princípio'}</div></button>`).join('')}</div>` : '<div class="ai-empty">Escolhe uma operação para começar.</div>' : '';
    const s = el.querySelector('#plSide'), top = s.scrollTop; s.innerHTML = selE ? sideEdge(can) : N(sel) ? sideNode(N(sel), can) : sideDoc(can); s.scrollTop = top;
    if (fk) [...el.querySelectorAll('[data-k]')].find(x => x.dataset.k === fk)?.focus();
    problems(); paint();
  }
  function sideEdge(can) { const e = W.doc.edges.find(x => ek(x) === selE); if (!e) { selE = null; return sideDoc(can); } return `<h6>Ligação</h6><div class="small mb-2">${esc(N(e.from.node).label)} → ${esc(N(e.to.node).label)}<br><span class="ai-meta">${e.to.port === 'after' ? 'só depois de acabar, sem passar dados' : esc(O.types[outs(N(e.from.node))[e.from.port]])}</span></div>${can ? btn('unlink', 'Retirar ligação', 'outline-danger') : ''}`; }
  function sideDoc(can) {
    const s = W.doc.settings, dis = can ? '' : 'disabled';
    return `<h6>Pipeline</h6><label class="form-label small mb-0" for="plDesc">Descrição</label><textarea id="plDesc" class="form-control form-control-sm mb-2" rows="2" maxlength="1000" data-w="description" ${dis}>${esc(W.description)}</textarea>
      <div class="row g-2"><div class="col-6"><label class="form-label small mb-0" for="plMp">Nós ao mesmo tempo</label><input id="plMp" type="number" min="1" max="8" class="form-control form-control-sm" data-s="max_parallel" value="${s.max_parallel}" ${dis}></div><div class="col-6"><label class="form-label small mb-0" for="plRt">Repetições automáticas</label><input id="plRt" type="number" min="0" max="5" class="form-control form-control-sm" data-s="retries" value="${s.retries}" ${dis}></div>
      <div class="col-12"><label class="form-label small mb-0" for="plOf">Quando um nó falha</label><select id="plOf" class="form-select form-select-sm" data-s="on_fail" ${dis}><option value="continue">continuar os ramos que não dependem dele</option><option value="stop" ${s.on_fail === 'stop' ? 'selected' : ''}>não começar mais nada</option></select></div>
      <div class="col-12"><label class="form-label small mb-0" for="plSv">Servidor</label><select id="plSv" class="form-select form-select-sm" data-s="server_id" ${dis}><option value="0">o Job Manager escolhe</option>${O.servers.map(v => `<option value="${v.id}" ${v.id === s.server_id ? 'selected' : ''}>${esc(v.name)}</option>`).join('')}</select></div></div>
      <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="plCa" data-s="cache" ${s.cache ? 'checked' : ''} ${dis}><label class="form-check-label small" for="plCa">Aproveitar resultados já calculados com as mesmas entradas</label></div>
      ${W.versions.length ? `<h6 class="mt-3">Versões</h6><div class="small" style="max-height:150px;overflow:auto">${W.versions.map(v => `<div><a href="#/pipelines?edit=${esc(W.uuid)}&amp;number=${v.number}">${v.number === W.number ? '<b>' : ''}v${v.number}${v.number === W.number ? '</b>' : ''}</a> <span class="ai-meta">${esc(v.by || '')}, há ${esc(A.ago(v.created_at))}</span></div>`).join('')}</div>` : ''}
      ${can && W.uuid ? `<div class="mt-3">${btn('archive', 'Arquivar', 'outline-danger')}</div>` : W.status === 'archived' && O.caps.includes('run') ? `<div class="mt-3">${btn('restore', 'Voltar a activar')}</div>` : ''}<div class="ai-meta mt-3">Escolhe um nó para o configurar. Arrasta de uma porta à direita para outra à esquerda, ou liga no painel do nó.</div>`;
  }
  function sideNode(n, can) {
    const o = OPS[n.op], dis = can ? '' : 'disabled', b = probs.filter(p => p.node === n.id);
    const ins = [...Object.entries(o.in), ['after', ['after', false, true]]].map(([port, i]) => {
      const on = W.doc.edges.filter(e => e.to.node === n.id && e.to.port === port), opts = []; W.doc.nodes.forEach(x => { if (x.id !== n.id) Object.entries(outs(x)).forEach(([p, t], k) => { if (port === 'after' && k) return; if (!why(x.id, p, n.id, port) && !on.some(e => e.from.node === x.id && (port === 'after' || e.from.port === p))) opts.push([x.id + '.' + p, x.label + (port === 'after' ? '' : ' — ' + O.types[t])]); }); });
      return `<div class="mb-2"><div class="small">${port === 'after' ? 'Só depois de' : esc(O.types[i[0]])}${i[1] ? ' *' : ''}</div>${on.map(e => `<div class="d-flex small align-items-center gap-1"><span class="flex-grow-1">← ${esc(N(e.from.node)?.label)}</span>${can ? `<button type="button" class="btn btn-sm btn-link p-0" data-cut="${esc(ek(e))}" aria-label="Retirar ligação de ${esc(N(e.from.node)?.label)}">retirar</button>` : ''}</div>`).join('')}
        ${can && opts.length && (i[2] || !on.length) ? `<select class="form-select form-select-sm" data-link="${port}" data-k="i:${port}" aria-label="Ligar a entrada ${port === 'after' ? 'só depois de' : esc(O.types[i[0]])}"><option value="">ligar a…</option>${opts.map(([v, l]) => `<option value="${esc(v)}">${esc(l)}</option>`).join('')}</select>` : !on.length && !opts.length && port !== 'after' ? '<div class="ai-meta">nenhum nó dá isto</div>' : ''}</div>`;
    }).join('');
    return `<div class="d-flex align-items-center gap-2"><h6 class="mb-0 flex-grow-1"><i class="bi bi-${esc(o.icon)}"></i> ${esc(o.label)}</h6>${can ? btn('copy', 'Duplicar') + btn('del', 'Retirar', 'outline-danger') : ''}</div><div class="ai-meta mb-2">${esc(o.desc)}</div>
      ${b.length ? `<div class="small text-danger mb-2">${b.map(p => esc(p.msg.replace(n.label + ' — ', '').replace(n.label + ': ', ''))).join('<br>')}</div>` : ''}
      <label class="form-label small mb-0" for="plLb">Nome do nó</label><input id="plLb" class="form-control form-control-sm mb-2" data-lab maxlength="80" value="${esc(n.label)}" ${dis}>
      ${Object.keys(o.in).length ? '<h6 class="mt-2 mb-1">Entradas</h6>' : '<h6 class="mt-2 mb-1">Dependências</h6>'}${ins}
      <h6 class="mt-2 mb-1">Parâmetros</h6><fieldset ${dis}>${Object.entries(o.params).filter(([, s]) => shown(s, n.params)).map(([k, s]) => field(k, s, n)).join('') || '<div class="ai-meta">Não tem.</div>'}</fieldset>`;
  }
  const classes = () => [...new Set(O.datasets.filter(d => !O.dataset_id || d.id === O.dataset_id).flatMap(d => d.classes))];
  function field(k, s, n) {
    const v = n.params[k], id = 'plP_' + k, at = `id="${id}" data-p="${k}" data-k="p:${k}"`, lab = `<label class="form-label small mb-0" for="${id}">${esc(s.label)}${s.req ? ' *' : ''}</label>`, help = s.help ? `<div class="ai-meta">${esc(s.help)}</div>` : '', o = (val, l, on) => `<option value="${esc(val)}" ${on ? 'selected' : ''}>${esc(l)}</option>`;
    const pick = (list, none) => `<select class="form-select form-select-sm" ${at}>${o('', none, !v)}${list.map(x => o(x.id, x.name, x.id === v)).join('')}${v && !list.some(x => x.id === v) ? o(v, `n.º ${v} (não está ao teu alcance)`, true) : ''}</select>`;
    let h;
    switch (s.t) {
    case 'int': case 'num': h = lab + `<input type="number" class="form-control form-control-sm" ${at} min="${s.min}" max="${s.max}" step="${s.step || (s.t === 'int' ? 1 : 'any')}" value="${v}">`; break;
    case 'bool': return `<div class="form-check mb-2"><input type="checkbox" class="form-check-input" ${at} ${v ? 'checked' : ''}><label class="form-check-label small" for="${id}">${esc(s.label)}</label>${help}</div>`;
    case 'enum': h = lab + `<select class="form-select form-select-sm" ${at}>${s.values.map(([a, l]) => o(a, l, a === String(v))).join('')}</select>`; break;
    case 'multi': h = `<div class="small">${esc(s.label)}</div>` + s.values.map(([a, l]) => `<div class="form-check"><input type="checkbox" class="form-check-input" data-pm="${k}" data-k="p:${k}:${esc(a)}" value="${esc(a)}" id="${id}_${esc(a)}" ${v.includes(a) ? 'checked' : ''}><label class="form-check-label small" for="${id}_${esc(a)}">${esc(l)}</label></div>`).join(''); break;
    case 'long': h = lab + `<textarea class="form-control form-control-sm" rows="3" ${at} maxlength="${s.max}">${esc(v)}</textarea>`; break;
    case 'model': { const l = O.models[s.kind] || [], cur = v ? v.id + '@' + v.version : ''; h = lab + (l.length || v ? `<select class="form-select form-select-sm" ${at}>${o('', 'escolher…', !v)}${l.map(m => o(m.id + '@' + m.version, `${m.name} ${m.version}`, cur === m.id + '@' + m.version)).join('')}${v && !l.some(m => m.id === v.id && m.version === v.version) ? o(cur, `${v.id} ${v.version} (não aprovado)`, true) : ''}</select>` : '<div class="small">Nenhum modelo aprovado serve. Regista um em <a href="#/models">Models</a>.</div>'); break; }
    case 'prompts': h = `<div class="small">${esc(s.label)}${s.req ? ' *' : ''}</div><datalist id="plCl">${classes().map(c => `<option value="${esc(c)}">`).join('')}</datalist>` + [...v, {class: '', text: ''}].map((q, i) => `<div class="input-group input-group-sm mb-1"><input class="form-control" list="plCl" data-pr="${k}" data-i="${i}" data-f="class" data-k="p:${k}:${i}c" aria-label="Classe ${i + 1}" placeholder="classe" value="${esc(q.class)}"><input class="form-control" data-pr="${k}" data-i="${i}" data-f="text" data-k="p:${k}:${i}t" aria-label="Frase ${i + 1}" placeholder="frase em inglês" maxlength="200" value="${esc(q.text)}">${i < v.length ? `<button type="button" class="btn btn-outline-secondary" data-prx="${i}" data-pk="${k}" aria-label="Retirar frase ${i + 1}">×</button>` : ''}</div>`).join(''); break;
    case 'classes': { const l = [...new Set([...classes(), ...v])]; h = `<div class="small">${esc(s.label)}</div>` + (l.length ? l.map((c, i) => `<div class="form-check form-check-inline"><input type="checkbox" class="form-check-input" data-pm="${k}" data-k="p:${k}:${i}" value="${esc(c)}" id="${id}_${i}" ${v.includes(c) ? 'checked' : ''}><label class="form-check-label small" for="${id}_${i}">${esc(c)}</label></div>`).join('') : '<div class="ai-meta">O dataset ainda não tem classes.</div>'); break; }
    case 'users': h = `<div class="small">${esc(s.label)}</div>` + O.users.filter(u => u.annotate || v.includes(u.id)).map(u => `<div class="form-check form-check-inline"><input type="checkbox" class="form-check-input" data-pm="${k}" data-num data-k="p:${k}:${u.id}" value="${u.id}" id="${id}_${u.id}" ${v.includes(u.id) ? 'checked' : ''}><label class="form-check-label small" for="${id}_${u.id}">${esc(u.name)}</label></div>`).join(''); break;
    case 'user': h = lab + pick(O.users.filter(u => u.review), 'ninguém em especial'); break;
    case 'dataset': h = lab + pick(O.datasets, 'o do lançamento'); break;
    case 'server': h = lab + pick(O.servers, 'o do pipeline'); break;
    case 'connection': if (conns === null) { conns = []; fetch('api/s3.php?action=list', {credentials: 'same-origin'}).then(r => r.json()).then(r => { conns = (r.connections || []).map(c => ({id: c.id, name: c.name})); if (el && W && sel) draw(); }).catch(() => {}); } h = lab + pick(conns, 'escolher…'); break;
    default: h = lab + `<input class="form-control form-control-sm" ${at} maxlength="${s.max}" placeholder="${esc(s.ph || '')}" value="${esc(v)}">`;
    }
    return `<div class="mb-2">${h}${help}</div>`;
  }
  function onChange(e) {
    const t = e.target; if (!W || P.run) return;
    if (t.dataset.w) { W[t.dataset.w] = t.value; return draw(); }
    if (t.dataset.s) { const s = t.dataset.s; mark(); W.doc.settings[s] = t.type === 'checkbox' ? t.checked : s === 'on_fail' ? t.value : Math.max(+t.min || 0, t.max ? Math.min(+t.max, Math.round(+t.value) || 0) : +t.value); return changed(); }
    const n = N(sel); if (!n) return;
    if (t.dataset.link !== undefined) { if (t.value) { const i = t.value.indexOf('.'); link(t.value.slice(0, i), t.value.slice(i + 1), n.id, t.dataset.link); } return; }
    if (t.dataset.lab !== undefined) { mark(); n.label = t.value.trim() || OPS[n.op].label; return changed(); }
    if (t.dataset.pm) { const k = t.dataset.pm, x = t.dataset.num !== undefined ? +t.value : t.value; mark(); n.params[k] = t.checked ? [...n.params[k], x] : n.params[k].filter(y => y !== x); return changed(); }
    if (t.dataset.pr) { const k = t.dataset.pr, i = +t.dataset.i, l = n.params[k]; if (!l[i] && !t.value.trim()) return; mark(); l[i] = {...(l[i] || {class: '', text: ''}), [t.dataset.f]: t.value.trim()}; n.params[k] = l.filter(q => q.class || q.text); return changed(); }
    if (!t.dataset.p) return;
    const k = t.dataset.p, s = OPS[n.op].params[k]; let v = t.type === 'checkbox' ? t.checked : t.value;
    if (s.t === 'int' || s.t === 'num') { v = parseFloat(v); if (!isFinite(v)) v = s.def; v = Math.min(s.max, Math.max(s.min, v)); if (s.t === 'int') v = Math.round(v / (s.step || 1)) * (s.step || 1); }
    else if (s.t === 'model') { const i = v.lastIndexOf('@'); v = v ? {id: v.slice(0, i), version: v.slice(i + 1)} : null; } else if (['user', 'dataset', 'server', 'connection'].includes(s.t)) v = +v || 0;
    mark(); n.params[k] = v; changed();
  }
  function onKey(e) {
    if (!W || P.run || !editable() || /^(INPUT|SELECT|TEXTAREA)$/.test(e.target.tagName)) return;
    if ((e.key === 'Delete' || e.key === 'Backspace') && (sel || selE) && e.target.closest('#plCv')) { e.preventDefault(); act(selE ? 'unlink' : 'del'); }
    else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') { e.preventDefault(); act(e.shiftKey ? 'redo' : 'undo'); }
  }
  async function onClick(e) {
    const t = e.target.closest('[data-pick],[data-add],[data-cut],[data-prx],[data-a]'); if (!t || t.disabled) return;
    if (t.dataset.pick) { e.preventDefault(); sel = t.dataset.pick; selE = null; return draw(); }
    if (t.dataset.add) return add(t.dataset.add);
    if (t.dataset.cut) { mark(); W.doc.edges = W.doc.edges.filter(x => ek(x) !== t.dataset.cut); return changed(); }
    if (t.dataset.prx) { mark(); N(sel).params[t.dataset.pk].splice(+t.dataset.prx, 1); return changed(); }
    t.disabled = true; try { await act(t.dataset.a); } catch (x) { msg(x.message); } finally { t.disabled = false; }
  }
  async function store() {
    if (!W.name.trim()) { el.querySelector('[data-w="name"]').focus(); throw new Error('Dá um nome ao pipeline'); }
    const r = await A.api('pl_save', {version_id: ver(), name: W.name, description: W.description, document: W.doc, ...(W.uuid ? {uuid: W.uuid, base: W.base} : {})}), fresh = !W.uuid;
    W.uuid = r.uuid; W.base = W.number = r.number; W.clean = JSON.stringify([W.name, W.description, W.doc]);
    if (fresh) { P = {edit: r.uuid}; history.replaceState(null, '', '#/pipelines?edit=' + r.uuid); }
    const g = await A.api('pl_get', null, {uuid: r.uuid}); W.versions = g.versions; W.triggers = g.triggers; probs = r.problems; if (el) draw(); return r;
  }
  const arm = a => { if (armed === a) { armed = ''; return true; } armed = a; if (R) drawRun(); else draw(); setTimeout(() => { if (armed === a && el) { armed = ''; if (R) drawRun(); else draw(); } }, 5000); return false; };
  async function act(a) {
    switch (a) {
    case 'drop': W = null; return edit();
    case 'save': { const r = await store(); return msg(r.unchanged ? 'Já estava gravado: nada mudou' : `Gravado como versão ${r.number}`, true); }
    case 'undo': case 'redo': { const f = a === 'undo' ? W.undo : W.redo, g = a === 'undo' ? W.redo : W.undo; if (!f.length) return; g.push(JSON.stringify(W.doc)); W.doc = JSON.parse(f.pop()); if (!N(sel)) sel = null; selE = null; return changed(); }
    case 'layout': return layout();
    case 'view': asList = !asList; draw(); if (!asList && !cv) return edit(); return;
    case 'del': { const id = sel; if (!id) return; mark(); W.doc.nodes = W.doc.nodes.filter(n => n.id !== id); W.doc.edges = W.doc.edges.filter(x => x.from.node !== id && x.to.node !== id); sel = null; return changed(); }
    case 'copy': { const n = clone(N(sel)); sel = null; add(n.op, n.position.x + 30, n.position.y + 150); N(sel).params = n.params; N(sel).label = (n.label + ' (cópia)').slice(0, 80); return changed(); }
    case 'unlink': mark(); W.doc.edges = W.doc.edges.filter(x => ek(x) !== selE); selE = null; return changed();
    case 'export': return save_((W.name || 'pipeline').replace(/[^\w-]+/g, '_') + '.json', JSON.stringify({...W.doc, name: W.name, description: W.description}, null, 2));
    case 'import': { const i = document.createElement('input'); i.type = 'file'; i.accept = '.json,application/json'; i.id = 'plFile'; i.hidden = true; el.appendChild(i); i.onchange = async () => { try { if (i.files[0].size > 2e6) throw new Error('Ficheiro demasiado grande'); await bring(await i.files[0].text()); } catch (x) { msg(x.message); } }; i.click(); return; }
    case 'archive': if (!arm(a)) return; await A.api('pl_archive', {uuid: W.uuid}); W = null; location.hash = '#/pipelines'; return;
    case 'restore': await A.api('pl_archive', {uuid: W.uuid, restore: true}); W.status = 'active'; W.clean = JSON.stringify([W.name, W.description, W.doc]); return edit();
    case 'exec': return exec();
    case 'auto': return auto();
    case 'cancel': if (!arm(a)) return; await A.api('pl_cancel', {uuid: P.run}); return run();
    case 'resume': await A.api('pl_resume', {uuid: P.run}); return run();
    case 'prov': return save_(`proveniencia-${P.run.slice(0, 8)}.json`, JSON.stringify(await A.api('pl_provenance', null, {uuid: P.run}), null, 2));
    }
  }
  async function bring(text) {   // um JSON de fora passa primeiro pela validação do PK
    let d; try { d = JSON.parse(text); } catch (x) { throw new Error('O ficheiro não é JSON válido'); }
    const r = await A.api('pl_validate', {version_id: ver(), document: d}); imported = {doc: r.document, name: typeof d.name === 'string' ? d.name.slice(0, 120) : '', desc: typeof d.description === 'string' ? d.description.slice(0, 1000) : ''}; location.hash = '#/pipelines?new=1&t=import';
  }

  // ── lançar ──
  const needsHtml = c => `${c.warnings.length ? `<div class="alert alert-info small py-2">${c.warnings.map(esc).join('<br>')}</div>` : ''}${c.needs.length ? `<div class="small mb-1"><b>Confirma o que vai acontecer:</b></div>${c.needs.map((n, i) => `<div class="form-check"><input class="form-check-input" type="checkbox" id="plN${i}" data-need><label class="form-check-label small" for="plN${i}">${esc(n.text)}</label></div>`).join('')}` : ''}`;
  const agreed = b => [...b.querySelectorAll('[data-need]')].every(x => x.checked);
  const blocked = c => `<div class="small">Ainda não se pode executar:</div><ul class="small">${c.problems.map(p => `<li>${esc(p.msg)}</li>`).join('')}</ul>`;
  async function ready() { if (dirty() || !W.uuid) await store(); return A.api('pl_check', {uuid: W.uuid, number: W.number, version_id: ver()}); }
  async function exec() {
    const c = await ready(), ds = O.datasets.find(d => d.id === c.dataset_id);
    const b = A.modal('Executar pipeline', c.problems.length ? blocked(c) : `<div class="small mb-2">«${esc(W.name)}», versão ${c.number}${ds ? `, sobre <b>${esc(ds.name)}</b>` : ''}.</div>${needsHtml(c)}<div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="plNc"><label class="form-check-label small" for="plNc">Calcular tudo de novo, sem aproveitar resultados anteriores</label></div><div class="plMsg small my-2"></div><button type="button" class="btn btn-success" id="plGo">Executar</button>`);
    const g = b.querySelector('#plGo'); if (g) g.onclick = async () => { if (!agreed(b)) return msg('Falta confirmar cada ponto', false, b); g.disabled = true; try { const r = await A.api('pl_run', {uuid: W.uuid, number: W.number, version_id: ver(), confirm: c.token, no_cache: b.querySelector('#plNc').checked}); A.closeModal(); location.hash = '#/pipelines?run=' + r.uuid; } catch (x) { g.disabled = false; msg(x.message, false, b); } };
  }
  const when = c => c.every === 'hours' ? `de ${c.hours} em ${c.hours} horas` : c.every === 'day' ? `todos os dias às ${c.at}` : c.every === 'week' ? `${c.days.map(d => DAYS[d - 1]).join(', ')} às ${c.at}` : `quando houver ${c.min_images} ${c.min_images === 1 ? 'imagem nova' : 'imagens novas'}`;
  async function auto() {
    const c = await ready();
    const tr = W.triggers.map(t => `<tr><td>${esc(when(t.config))} <span class="ai-meta">v${t.number}${t.dataset ? ', ' + esc(t.dataset) : ''}</span>${t.error ? `<div class="small text-danger">${esc(t.error)}</div>` : ''}</td><td>${t.enabled ? '<span class="badge bg-success">ligado</span>' : '<span class="badge bg-secondary">desligado</span>'}</td><td class="ai-meta">${t.enabled ? t.next_at ? 'próxima: ' + esc(t.next_at.slice(0, 16)) : t.waiting !== null ? `${t.waiting} à espera` : '' : ''}${t.last_run ? ` <a href="#/pipelines?run=${esc(t.last_run.uuid)}" data-bs-dismiss="modal">última</a>` : ''}</td><td>${t.enabled ? `<button type="button" class="btn btn-sm btn-outline-danger" data-off="${esc(t.uuid)}">Desligar</button>` : ''}</td></tr>`).join('');
    const b = A.modal('Lançar automaticamente', `${tr ? `<table class="table table-sm align-middle"><tbody>${tr}</tbody></table>` : ''}${c.problems.length ? blocked(c) : `<h6>Novo</h6><form id="plTf" onsubmit="return false"><div class="mb-2"><select class="form-select form-select-sm" name="kind" aria-label="Quando"><option value="schedule">Num horário</option><option value="data" ${c.can_data ? '' : 'disabled'}>Quando chegarem dados novos${c.can_data ? '' : ' (o nó Dataset tem de usar «só as que este pipeline ainda não tratou»)'}</option></select></div>
      <div data-kd="schedule" class="d-flex flex-wrap gap-2 align-items-center mb-2"><select class="form-select form-select-sm w-auto" name="every" aria-label="Frequência"><option value="day">todos os dias</option><option value="week">em dias da semana</option><option value="hours">de tantas em tantas horas</option></select><span data-ev="day week">às <input type="time" name="at" value="03:00" class="form-control form-control-sm d-inline-block w-auto" aria-label="Hora"></span><span data-ev="hours" hidden><input type="number" name="hours" min="1" max="720" value="24" class="form-control form-control-sm d-inline-block" style="width:80px" aria-label="Horas"> horas</span><span data-ev="week" hidden>${DAYS.map((d, i) => `<label class="small me-1"><input type="checkbox" name="day" value="${i + 1}" ${i ? '' : 'checked'}> ${d}</label>`).join('')}</span><span class="ai-meta">hora de ${esc(O.timezone)}</span></div>
      <div data-kd="data" hidden><div class="row g-2 mb-2"><div class="col-6"><label class="form-label small mb-0" for="plMi">Imagens novas, no mínimo</label><input id="plMi" type="number" name="min_images" min="1" max="5000" value="1" class="form-control form-control-sm"></div><div class="col-6"><label class="form-label small mb-0" for="plQm">Minutos sem chegarem mais</label><input id="plQm" type="number" name="quiet_min" min="0" max="1440" value="10" class="form-control form-control-sm"></div><div class="col-12"><label class="form-label small mb-0" for="plCo">Juntar ao dataset as imagens que chegarem à colecção</label><select id="plCo" name="collection_id" class="form-select form-select-sm"><option value="0">nenhuma: só as que alguém juntar ao dataset</option>${O.collections.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select></div></div><label class="small mb-2"><input type="checkbox" name="existing"> Tratar também as imagens que já lá estão</label></div>
      ${needsHtml(c)}<div class="ai-meta my-2">Corre em teu nome, com as tuas permissões, sempre com a versão ${c.number}. Desliga-se sozinho ao fim de 3 falhas seguidas.</div><button type="button" class="btn btn-primary" id="plTs">Ligar</button></form>`}<div class="plMsg small mt-2"></div>`);
    const f = b.querySelector('#plTf'); const upd = () => { b.querySelectorAll('[data-kd]').forEach(x => { x.classList.toggle('d-none', x.dataset.kd !== f.kind.value); x.hidden = false; }); b.querySelectorAll('[data-ev]').forEach(x => { x.hidden = !x.dataset.ev.split(' ').includes(f.every.value); }); };
    const again = async () => { const g = await A.api('pl_get', null, {uuid: W.uuid}); W.triggers = g.triggers; if (el) await auto(); };
    if (f) { upd(); f.onchange = upd; b.querySelector('#plTs').onclick = async ev => { if (!agreed(b)) return msg('Falta confirmar cada ponto', false, b); ev.target.disabled = true; const k = f.kind.value, cfg = k === 'data' ? {min_images: +f.min_images.value, quiet_min: +f.quiet_min.value, collection_id: +f.collection_id.value} : f.every.value === 'hours' ? {every: 'hours', hours: +f.hours.value} : {every: f.every.value, at: f.at.value, days: [...f.querySelectorAll('[name=day]:checked')].map(x => +x.value)};
      try { await A.api('pl_trigger_save', {uuid: W.uuid, number: W.number, version_id: ver(), kind: k, config: cfg, confirm: c.token, existing: f.existing.checked}); await again(); } catch (x) { ev.target.disabled = false; msg(x.message, false, b); } }; }
    b.querySelectorAll('[data-off]').forEach(x => { x.onclick = async () => { x.disabled = true; try { await A.api('pl_trigger_off', {trigger: x.dataset.off}); await again(); } catch (z) { x.disabled = false; msg(z.message, false, b); } }; });
  }

  // ── execução ──
  const LINK = {task: r => ['#/tasks?task=' + r, 'tarefa de revisão'], training: r => ['#/training?run=' + r, 'treino'], cycle: r => ['#/active-learning?cycle=' + r, 'ciclo'], study: r => ['#/teacher-student?study=' + r, 'estudo'], export: () => ['#/teacher-student?edge=1', 'exportação']};
  const outv = o => Object.values(o || {}).map(v => v.n !== undefined ? `${v.n} imagens` : v.model_id ? `${v.model_id} ${v.model_version}` : v.variants ? v.variants.join(', ') : v.val ? `AP50 ${(100 * (v.val.ap50 ?? 0)).toFixed(1).replace('.', ',')} %` : '').filter(Boolean).join(' · ');
  async function run(first) {
    const my = gen; if (first) el.innerHTML = '<div class="ai-meta">A carregar…</div>'; let r;
    try { r = await A.api('pl_run_get', null, {uuid: P.run}); if (!O) { const o = await A.api('pl_options', null, {project_id: r.pipeline.project_id}).catch(() => null); if (my !== gen) return; if (o) options(o); } } catch (e) { if (my !== gen) return; if (first) return fail(e); msg(e.message); return later(run, 8000); }
    if (my !== gen) return; R = r; if (first) { el.innerHTML = `${back}<div id="plRh"></div><div class="plMsg small"></div><div id="plCv" style="height:380px" class="mb-3"></div><div id="plRb"></div>`; }
    drawRun();
    if (first && O) { try { const c = await tela(el.querySelector('#plCv'), false); if (my !== gen) { c?.destroy(); return; } cv = c; drawRun(); } catch (e) { if (my === gen) el.querySelector('#plCv').hidden = true; } } else if (!O) el.querySelector('#plCv').hidden = true;
    if (R.run.status === 'running') later(run, R.nodes.some(n => ['running', 'starting', 'pending'].includes(n.status) && !n.retry_at) ? 5000 : 15000);
  }
  function drawRun() {
    const r = R.run, by = Object.fromEntries(R.nodes.map(n => [n.node, n]));
    el.querySelector('#plRh').innerHTML = `${head(r.name)}<div class="d-flex flex-wrap gap-2 align-items-center mb-2">${badge(r.status)}<span class="ai-meta"><a href="#/pipelines?edit=${esc(R.pipeline.uuid)}&amp;number=${r.number}">versão ${r.number}</a>${r.dataset ? ' · ' + esc(r.dataset) : ''} · lançada por ${esc(r.by || '—')} (${esc(SRC[r.source])}) há ${esc(A.ago(r.created_at))}</span>${R.can.cancel ? btn('cancel', 'Cancelar', 'outline-danger') : ''}${R.can.resume ? btn('resume', '<i class="bi bi-arrow-repeat"></i> Retomar o que falta', 'primary') : ''}${btn('prov', '<i class="bi bi-download"></i> Proveniência')}</div>${r.error ? `<div class="alert alert-danger py-2 small">${esc(r.error)}</div>` : ''}`;
    const pr = n => { const p = n.progress; if (p && p.total !== undefined) return `${p.done} de ${p.total}`; const j = n.jobs.filter(x => ['running', 'queued'].includes(x.status)).pop(); return j ? j.status === 'queued' ? 'em fila' : j.progress?.pct !== undefined ? `${Math.round(j.progress.pct)} %` : 'a correr' : ''; };
    const op = new Set([...el.querySelectorAll('#plRb details[open]')].map(d => d.dataset.o));
    el.querySelector('#plRb').innerHTML = `<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Nó</th><th>Estado</th><th>Resultado</th><th>Ver</th></tr></thead><tbody>${R.nodes.map(n => `<tr data-n="${esc(n.node)}"><td><i class="bi bi-${esc(OPS[n.op]?.icon || 'square')}"></i> ${esc(n.label)}${n.attempt > 1 ? ` <span class="ai-meta">tentativa ${n.attempt}</span>` : ''}</td><td>${badge(n.status)} <span class="ai-meta">${esc(pr(n))}</span>${n.wait ? `<div class="small">${esc(n.wait)}</div>` : ''}${n.retry_at ? `<div class="small">volta a tentar às ${esc(n.retry_at.slice(11, 16))}</div>` : ''}${n.error ? `<div class="small ${n.status === 'failed' ? 'text-danger' : 'text-muted'}">${esc(n.error)}</div>` : ''}</td>
      <td class="small">${esc(outv(n.output))}${n.stop ? `<div>${esc(n.stop)}</div>` : ''}${n.cached ? `<div class="ai-meta">aproveitado de <a href="#/pipelines?run=${esc(n.cached)}">outra execução</a></div>` : ''}</td><td class="small">${[...n.refs.filter(x => LINK[x.kind]).map(x => { const [h, l] = LINK[x.kind](encodeURIComponent(x.ref)); return `<a href="${h}">${l}</a>`; }), ...n.jobs.map((j, i) => `<a href="#/jobs?uuid=${esc(j.uuid)}" title="${esc(j.server || '')}">job${n.jobs.length > 1 ? ' ' + (i + 1) : ''}</a>`)].join(' · ')}</td></tr>`).join('')}</tbody></table></div>
      ${r.confirmed?.needs?.length ? `<details class="mb-2" data-o="c" ${op.has('c') ? 'open' : ''}><summary>Confirmado por ${esc(r.confirmed.name || '')}</summary><ul class="small mb-0">${r.confirmed.needs.map(x => `<li>${esc(x.text)}</li>`).join('')}</ul></details>` : ''}
      <details data-o="e" ${op.has('e') ? 'open' : ''}><summary>Registo</summary><div class="small mt-1">${R.events.map(e => `<div class="${e.level === 'error' ? 'text-danger' : ''}"><span class="ai-meta">${esc(e.created_at.slice(5, 16))}</span> ${esc(e.msg)}</div>`).join('')}</div></details>`;
    if (cv) { const d = R.document, o = n => { const x = OPS[n.op]; return Object.fromEntries(Object.entries(x.out).map(([k, t]) => { const b = (x.out_by || {})[k]; return [k, b ? b[1][n.params[b[0]]] : t]; })); }; cv.set(d.nodes.map(n => ({id: n.id, op: n.op, label: n.label, x: n.position.x, y: n.position.y, out: o(n), status: by[n.id]?.status, badge: (ST[by[n.id]?.status] || [''])[0], sub: outv(by[n.id]?.output)})), d.edges.map(e => ({id: ek(e), a: e.from.node, ap: e.from.port, b: e.to.node, bp: e.to.port}))); }
  }
  A.register('pipelines', {render, destroy, _test: {bring: t => bring(t), doc: () => W?.doc, canvas: () => cv}});
})();
