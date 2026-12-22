// AI Image → Teacher–Student: modelos professores ajudam a treinar um estudante mais leve (api/aiimage_teacher.php).
//   #/teacher-student                estudos do dataset do contexto
//   #/teacher-student?new=1          estudo novo: classes, professores, estudante e regras
//   #/teacher-student?study=<uuid>   ciclos (prever, juntar, rever, treinar) e estudantes
//   #/teacher-student?edge=1         exportar (ONNX, INT8, NCNN), medir num dispositivo e comparar estudantes
// Pseudo-labels (os professores escrevem anotações) e knowledge distillation (o professor corre durante o treino) aparecem sempre separados.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, P = {}, gen = 0, timer = null, D = null, O = null, TO = null, who = null, armed = '', open = {}, seq = 0, lim = {}, items = {};
  const RS = {launching: ['a lançar', 'primary'], predicting: ['professores a prever', 'primary'], fusing: ['a juntar previsões', 'primary'], importing: ['a ler o resultado', 'primary'], ready: ['pronto', 'success'], failed: ['falhou', 'danger'], cancelled: ['cancelado', 'dark']};
  const TS = {training: ['a treinar', 'primary'], launching: ['a lançar', 'primary'], registering: ['a registar', 'primary'], evaluating: ['a avaliar', 'info text-dark'], done: ['concluído', 'success'], failed: ['falhou', 'danger'], cancelled: ['cancelado', 'dark'], running: ['a decorrer', 'primary'], importing: ['a ler o resultado', 'primary'], ready: ['pronto', 'success']};
  const busy = s => ['launching', 'predicting', 'fusing', 'importing', 'training', 'registering', 'evaluating', 'running'].includes(s);
  const badge = (s, m = TS) => { const [t, c] = m[s] || [s, 'secondary']; return `<span class="badge bg-${c}">${esc(t)}</span>`; };
  const ver = () => A.ctx?.version_id || null;
  const num = (v, d = 1) => v === null || v === undefined ? '—' : (+v).toFixed(d).replace('.', ',');
  const pc = v => v === null || v === undefined ? '—' : num(100 * v) + ' %';
  const mb = b => num(b / 1048576) + ' MB';
  const MET = {features: 'características (features)', logits: 'saídas (logits)', both: 'logits e características'};
  const head = x => `<h4><i class="bi bi-mortarboard"></i> Teacher–Student${x ? ` <span class="ai-meta fs-6">${esc(x)}</span>` : ''}</h4>`;
  const back = '<div class="mb-2"><a href="#/teacher-student"><i class="bi bi-arrow-left"></i> estudos</a></div>';
  const fail = e => { if (el) el.innerHTML = `<div class="alert alert-danger">${esc(e.message)} <a href="#/teacher-student">voltar</a></div>`; };
  const msg = (t, good) => { const m = el?.querySelector('#tsMsg'); if (m) { m.className = 'small ' + (good ? 'text-success' : 'text-danger'); m.innerHTML = good ? t : esc(t); } };
  const btn = (a, l, cls = 'outline-secondary', d = '') => `<button type="button" class="btn btn-sm btn-${cls}" data-a="${a}" ${d}>${armed === a ? 'Confirmar: ' + l.toLowerCase() : l}</button>`;
  const keep = () => el.querySelectorAll('details[data-o]').forEach(d => { open[d.dataset.o] = d.open; });
  const det = (k, t, b, def) => `<details class="mt-2" data-o="${k}" ${(open[k] ?? def) ? 'open' : ''}><summary>${t}</summary><div class="mt-2">${b}</div></details>`;
  const nf = (n, l, v, a) => `<div class="col-md-3 col-6"><label class="form-label small mb-0" for="ts_${n}">${l}</label><input type="number" class="form-control form-control-sm" id="ts_${n}" name="${n}" value="${v}" ${a}></div>`;

  async function render(container, data, params) {
    el = container.appendChild(document.createElement('div'));
    clearTimeout(timer);
    P = params || {}; gen++; D = O = TO = who = null; armed = ''; open = {}; items = {}; lim = {};
    el.addEventListener('click', onClick);
    el.addEventListener('change', onChange);
    el.addEventListener('mouseover', tip); el.addEventListener('focusin', tip);
    if (P.study) return study(true);
    if (!ver()) { el.innerHTML = head() + '<div class="ai-empty">Escolhe um dataset e uma versão no topo.</div>'; return; }
    return P.new ? form() : P.edge ? edge(true) : list();
  }
  function destroy() { gen++; clearTimeout(timer); el = null; }
  const later = (f, ms) => { const my = gen; clearTimeout(timer); timer = setTimeout(() => { if (my === gen) { if (el.contains(document.activeElement) && /^(INPUT|SELECT)$/.test(document.activeElement.tagName)) later(f, 4000); else f(); } }, ms); };   // não apaga o que se está a escrever

  // ── estudos ──
  async function list() {
    const my = gen;
    if (!el.innerHTML) el.innerHTML = head() + '<div class="ai-meta">A carregar…</div>';
    let r;
    try { r = await A.api('ts_list', null, {version_id: ver()}); } catch (e) { if (my === gen) fail(e); return; }
    if (my !== gen) return;
    el.innerHTML = `${head()}
      <div class="ai-meta mb-2" style="max-width:900px">Modelos grandes (professores) ajudam a treinar um modelo leve (estudante), por duas vias que se podem combinar:</div>
      <div class="row g-2 mb-3" style="max-width:980px"><div class="col-md-6"><div class="ai-stat h-100"><b>Pseudo-labels</b><div class="small">Os professores anotam imagens por anotar. O estudante treina com essas anotações, que ficam marcadas como automáticas.</div></div></div>
        <div class="col-md-6"><div class="ai-stat h-100"><b>Knowledge distillation</b><div class="small">O professor corre durante o treino e o estudante aprende a imitá-lo. Não cria anotações e exige modelos compatíveis.</div></div></div></div>
      <div class="d-flex flex-wrap gap-2 mb-3">${r.agg ? '' : r.status !== 'published' ? '' : r.caps.includes('run') ? '<a class="btn btn-primary" href="#/teacher-student?new=1"><i class="bi bi-plus-lg"></i> Novo estudo</a>' : ''}<a class="btn btn-outline-secondary" href="#/teacher-student?edge=1"><i class="bi bi-speedometer2"></i> Exportar e comparar estudantes</a></div>
      ${r.agg ? '<div class="alert alert-warning">Um estudo é de uma versão de origem, não de um dataset agregado. Escolhe uma no topo.</div>' : r.status !== 'published' ? '<div class="alert alert-info">Esta versão ainda está em trabalho. Publica-a em <a href="#/datasets">Datasets</a> ou escolhe outra no topo.</div>' : !r.caps.includes('run') ? '<div class="ai-meta mb-3">O teu papel neste projecto permite ver os estudos, mas não criá-los.</div>' : ''}
      ${r.studies.length ? `<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Estudo</th><th>Professores</th><th>Estudante</th><th>Último ciclo</th><th class="text-end">Treinos</th><th>Quem</th><th></th></tr></thead><tbody>${r.studies.map(s => `<tr><td><a href="#/teacher-student?study=${esc(s.uuid)}">${esc(s.name)}</a>${s.status === 'closed' ? ' <span class="badge bg-secondary">fechado</span>' : ''}</td><td>${s.teachers.map(t => esc(t.name)).join(', ')}</td><td>${esc(s.student.base.id)}</td><td>${s.round ? `${s.round.number} ${badge(s.round.status, RS)}` : '—'}</td><td class="text-end">${s.trainings}</td><td>${esc(s.created_by)}</td><td class="ai-meta">${esc(A.ago(s.created_at))}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="ai-empty">Ainda não há estudos neste dataset.</div>'}`;
    if (r.studies.some(s => s.round && busy(s.round.status))) later(list, 15000);
  }

  // ── professores (estudo novo e ciclo novo) ──
  function teachers(T, cls, on) {   // on: {modelo@versão: professor já escolhido}
    if (!T.length) return '<div class="alert alert-info py-2 mb-0">Ainda não há modelos que possam ser professores. Aprova o Grounding DINO ou o SAM 3 em <a href="#/models">Models</a>, ou treina um detector em <a href="#/training">Training</a>.</div>';
    return T.map((t, i) => {
      const s = on[t.model_id + '@' + t.model_version], pr = s?.prompts || [];
      return `<div class="border rounded p-2 mb-2" data-t="${i}"><label><input type="checkbox" class="form-check-input me-1" data-tc="${i}" ${s ? 'checked' : ''}><b>${esc(t.name)}</b> ${esc(t.model_version)}</label> <span class="badge text-bg-light border">${esc(t.license || 'licença por verificar')}</span>${t.status === 'draft' ? ' <span class="badge text-bg-light border">por aprovar, só para ti</span>' : ''}
        <div class="ai-meta">${t.kind === 'tr' ? `Treinado no PK com: ${t.classes.map(c => esc(cls.find(x => x.id === c)?.name || '#' + c)).join(', ')}${t.ap50 !== null ? ` · mAP50 ${pc(t.ap50)} na validação do treino dele` : ''}` : 'Reconhece objectos a partir de uma frase, de preferência em inglês.'}</div>
        <div data-tb="${i}" ${s ? '' : 'hidden'} class="mt-2"><div class="row g-2">${t.kind === 'tr' ? '' : cls.map(c => `<div class="col-md-4 col-6"><label class="form-label small mb-0" for="tsp_${i}_${c.id}">Frase para ${esc(c.name)}</label><input class="form-control form-control-sm" id="tsp_${i}_${c.id}" data-tp="${c.id}" maxlength="100" value="${esc(pr.find(p => p.class_id === c.id)?.text || '')}"></div>`).join('')}
          <div class="col-md-4 col-6"><label class="form-label small mb-0" for="tsc_${i}">Confiança mínima a guardar</label><input type="number" class="form-control form-control-sm" id="tsc_${i}" data-tcf min="0.01" max="0.95" step="0.01" value="${s?.conf ?? (t.kind === 'tr' ? .05 : .2)}"></div></div></div></div>`;
    }).join('');
  }
  const readTeachers = (T, box) => [...box.querySelectorAll('[data-tc]:checked')].map(x => {
    const t = T[+x.dataset.tc], b = box.querySelector(`[data-tb="${x.dataset.tc}"]`), o = {model_id: t.model_id, model_version: t.model_version, conf: +b.querySelector('[data-tcf]').value};
    if (t.kind !== 'tr') { o.prompts = [...b.querySelectorAll('[data-tp]')].filter(p => p.value.trim() && !p.closest('.col-6').hidden).map(p => ({text: p.value.trim(), class_id: +p.dataset.tp})); if (!o.prompts.length) throw new Error(`${t.name}: escreve pelo menos uma frase.`); }
    return o;
  });
  const PKG = {yolo: 'pkyolo', rtdetr: 'pkrtdetr', libre: 'pklibre', h2detr: 'pkh2detr'};   // implementação do treino → pacote
  const LIC = 'Confirmei que as licenças dos professores escolhidos permitem usar os resultados deles para treinar outro modelo.';
  const policy = p => `<div class="row g-2 mt-1"><div class="col-md-6"><label class="form-label small mb-0" for="ts_mode">Aceitar sem revisão</label><select class="form-select form-select-sm" id="ts_mode" name="mode"><option value="fixed">acima de uma confiança fixa</option><option value="precision" ${p.mode === 'precision' ? 'selected' : ''}>com a precisão pedida, medida na validação</option></select></div>
      <div class="col-md-3 col-6" data-m="fixed" ${p.mode === 'precision' ? 'hidden' : ''}><label class="form-label small mb-0" for="ts_accept">Confiança mínima</label><input type="number" class="form-control form-control-sm" id="ts_accept" name="accept" value="${p.accept}" min="0.05" max="1" step="0.01"></div>
      <div class="col-md-3 col-6" data-m="precision" ${p.mode === 'precision' ? '' : 'hidden'}><label class="form-label small mb-0" for="ts_precision">Precisão mínima</label><input type="number" class="form-control form-control-sm" id="ts_precision" name="precision" value="${p.precision ?? .9}" min="0.5" max="1" step="0.01"></div>
      ${nf('doubt', 'Ignorar abaixo de', p.doubt, 'min="0.01" max="1" step="0.01"')}${nf('agree', 'Professores de acordo', p.agree, 'min="1" max="5" step="1"')}${nf('iou', 'IoU para ser o mesmo objecto', p.iou, 'min="0.3" max="0.95" step="0.05"')}${nf('max_images', 'Imagens por ciclo', p.max_images, 'min="1" max="5000" step="1"')}</div>
      <label class="small mt-2 d-block"><input type="checkbox" class="form-check-input me-1" name="assume" ${p.assume_complete ? 'checked' : ''}>As imagens já anotadas estão completas: o que não está anotado nelas não existe</label>
      <div class="ai-meta mt-1">Entre os dois limiares fica a dúvida: basta um objecto duvidoso para a imagem inteira esperar por uma pessoa. Uma imagem sem detecções nunca se trata como vazia.</div>`;
  const readPolicy = F => { for (const n of ['accept', 'precision', 'doubt', 'agree', 'iou', 'max_images']) if (!F[n].checkValidity() && !F[n].closest('[hidden]')) throw new Error(`${F[n].closest('div').querySelector('label').textContent}: valor fora dos limites`); return {mode: F.mode.value, precision: +F.precision.value, accept: +F.accept.value, doubt: +F.doubt.value, agree: +F.agree.value, iou: +F.iou.value, max_images: +F.max_images.value, assume_complete: F.assume.checked}; };
  const DEF = {mode: 'fixed', accept: .6, precision: .9, doubt: .3, agree: 1, iou: .55, max_images: 2000, assume_complete: false};

  // ── estudo novo ──
  const students = sel => TO.frameworks.flatMap(f => f.bases.map(b => `<option value="${esc(f.id + '|' + b.id + '|' + b.version)}" ${sel === b.id + '@' + b.version ? 'selected' : ''}>${esc(f.label)}: ${esc(b.name)} ${esc(b.version)}</option>`)).join('');
  const stu = F => { const [framework, id, version] = (F.student.value || '||').split('|'); return {framework, base: {id, version}}; };
  async function form() {
    const my = gen;
    el.innerHTML = head('estudo novo') + '<div class="ai-meta">A carregar…</div>';
    try { [O, TO] = await Promise.all([A.api('ts_options', null, {version_id: ver()}), A.api('tr_options', null, {version_id: ver()})]); } catch (e) { if (my === gen) fail(e); return; }
    if (my !== gen) return;
    const stop = O.agg ? 'Escolhe uma versão de origem no topo: um dataset agregado não serve.' : O.status !== 'published' ? 'Publica primeiro esta versão em Datasets.' : !O.classes.length ? 'Este dataset não tem classes de objectos.' : '';
    if (stop) { el.innerHTML = head('estudo novo') + back + `<div class="alert alert-warning">${stop}</div>`; return; }
    const st = students();
    el.innerHTML = `${head('estudo novo')}${back}<form id="tsF" style="max-width:980px">
      <fieldset class="border rounded p-3 mb-3"><b>1. Classes</b><div class="d-flex flex-wrap gap-3 mt-2">${O.classes.map(c => `<label class="small"><input type="checkbox" class="form-check-input me-1" data-cl="${c.id}" ${!TO.selected.length || TO.selected.includes(c.id) ? 'checked' : ''}>${esc(c.name)}</label>`).join('')}</div></fieldset>
      <fieldset class="border rounded p-3 mb-3"><b>2. Professores</b><div class="ai-meta mb-2">Um ou vários. Com vários, comparam-se na validação e contam os objectos em que concordam.</div><div id="tsT">${teachers(O.teachers, O.classes, {})}</div></fieldset>
      <fieldset class="border rounded p-3 mb-3"><b>3. Estudante</b>${st ? `<label class="form-label small mb-0 mt-2" for="tsStu">Modelo de partida</label><select class="form-select form-select-sm" id="tsStu" name="student">${st}</select><div class="ai-meta">Podes treinar outros estudantes no mesmo estudo, para os comparar.</div>` : '<div class="alert alert-info py-2 mt-2 mb-0">Falta um modelo base YOLO ou RT-DETR aprovado em <a href="#/models">Models</a>.</div>'}</fieldset>
      <fieldset class="border rounded p-3 mb-3"><b>4. Que pseudo-labels aceitar</b>${policy(DEF)}</fieldset>
      <label class="form-label small mb-0" for="tsN">Nome</label><input class="form-control form-control-sm mb-3" id="tsN" name="name" maxlength="120" placeholder="opcional" style="max-width:480px">
      <label class="mb-3 d-block small"><input type="checkbox" class="form-check-input me-1" name="lic">${LIC}</label>
      <button type="button" class="btn btn-primary" data-a="create">Criar estudo</button> <span id="tsMsg" class="small text-danger" role="alert"></span></form>`;
    phrases();
  }
  function phrases() { const on = new Set([...el.querySelectorAll('[data-cl]:checked')].map(x => x.dataset.cl)); el.querySelectorAll('#tsT [data-tp]').forEach(p => { p.closest('.col-6').hidden = !on.has(p.dataset.tp); }); }
  async function create() {
    const F = el.querySelector('#tsF'), classes = [...F.querySelectorAll('[data-cl]:checked')].map(x => +x.dataset.cl), T = readTeachers(O.teachers, F), my = gen;
    if (!classes.length) throw new Error('Escolhe pelo menos uma classe.');
    if (!T.length) throw new Error('Escolhe pelo menos um professor.');
    if (!F.student) throw new Error('Falta um modelo base aprovado para o estudante.');
    if (!F.lic.checked) throw new Error('Falta confirmar as licenças dos professores.');
    const r = await A.api('ts_create', {version_id: ver(), name: F.name.value, classes, teachers: T, student: stu(F), policy: readPolicy(F), accept_teachers: true});
    if (my === gen) location.hash = '#/teacher-student?study=' + r.uuid;
  }

  // ── um estudo ──
  async function study(first) {
    const my = gen;
    clearTimeout(timer);
    if (first) el.innerHTML = head() + '<div class="ai-meta">A carregar…</div>';
    let r;
    try { r = await A.api('ts_get', null, {uuid: P.study}); } catch (e) { if (my !== gen) return; if (first) return fail(e); later(study, 20000); return; }
    if (my !== gen) return;
    D = r; draw();
    if (r.rounds.some(x => busy(x.status)) || r.trainings.some(x => busy(x.status))) later(study, 8000);
  }
  const cn = id => D.study.class_names.find(c => c.id === id)?.name || '#' + id;
  function draw() {
    keep();
    const s = D.study, R = D.rounds, can = D.can;
    el.innerHTML = `${head()}${back}<div class="d-flex flex-wrap gap-2 align-items-center"><h5 class="mb-0">${esc(s.name)}</h5>${s.status === 'closed' ? '<span class="badge bg-secondary">fechado</span>' : ''}<span class="ms-auto d-flex gap-2">${can.cancel ? btn('cancel', 'Cancelar ciclo', 'outline-danger') : ''}${can.close ? btn('close', 'Fechar estudo') : ''}</span></div>
      <div class="ai-meta">Classes: ${s.class_names.map(c => esc(c.name)).join(', ')} · criado por ${esc(s.created_by)}</div><div id="tsMsg" class="small text-danger" role="alert"></div>
      <h6 class="mt-4">Ciclos de pseudo-labels</h6>
      ${can.round ? det('new', R.length ? 'Novo ciclo' : 'Lançar o primeiro ciclo', '<div id="tsRound"><div class="ai-meta">A carregar…</div></div>', !R.length) : ''}
      ${R.length ? R.map((r, i) => round(r, i === 0)).join('') : '<div class="ai-meta mt-2">Num ciclo, os professores prevêem as mesmas imagens por anotar; o que for claro serve de pseudo-label e o que for duvidoso vai para revisão.</div>'}
      <h6 class="mt-4">Estudantes</h6>${trainings()}
      ${can.train ? det('train', 'Treinar um estudante', '<div id="tsTrain"><div class="ai-meta">A carregar…</div></div>') : ''}`;
    for (const k in items) showItems(k);
    if (can.round || can.train) forms();
  }
  function round(r, first) {
    const z = r.result, L = r.live || r.teachers.map(t => t.live).find(l => l && l.status !== 'completed'), im = z?.images;
    return `<div class="ai-stat mt-2" data-r="${esc(r.uuid)}"><div class="d-flex flex-wrap gap-2 align-items-center"><b>Ciclo ${r.number}</b> ${badge(r.status, RS)}<span class="ai-meta">${r.images.pool} imagens por anotar, ${r.images.val} de validação · ${esc(A.ago(r.created_at))}</span></div>
      ${r.error ? `<div class="alert alert-danger py-2 mt-2 mb-0">${esc(r.error)}</div>` : ''}
      ${busy(r.status) ? `<div class="small mt-2">${r.teachers.map(t => `<div>${esc(t.name)}: ${t.live ? (t.live.status === 'completed' ? 'terminou' : t.live.status === 'queued' ? 'em fila' : esc(t.live.progress?.msg || 'a decorrer')) : '…'}</div>`).join('')}${L ? `<div class="progress mt-1" style="height:6px"><div class="progress-bar" style="width:${Math.max(0, Math.min(100, +L.progress?.pct || 0))}%"></div></div>` : ''}</div>` : ''}
      ${z ? `<div class="d-flex flex-wrap gap-4 mt-2">${[['auto', 'Aceites', im.auto], ['review', 'Para rever', im.review], ['empty', 'Sem detecções', im.empty]].map(([k, l, n]) => `<div data-n="${k}"><div class="ai-meta">${l}</div><b class="fs-5">${n}</b>${n ? ` <a href="#" class="small" data-a="items" data-k="${k}" data-u="${esc(r.uuid)}">ver</a>` : ''}</div>`).join('')}${im.missing ? `<div><div class="ai-meta">Não processadas</div><b class="fs-5">${im.missing}</b></div>` : ''}</div>
        <div data-items="${esc(r.uuid)}"></div>
        ${D.can.review && (im.review || im.empty || im.auto) ? `<div class="d-flex flex-wrap gap-2 align-items-center mt-2">${btn('review', 'Criar tarefa de revisão…', im.review && !r.task_id ? 'primary' : 'outline-secondary', `data-u="${esc(r.uuid)}"`)}${r.task_id ? `<a href="#/tasks?task=${r.task_id}" class="small">última tarefa criada</a>` : ''}</div>` : ''}
        ${det('t' + r.uuid, 'Comparação dos professores', compare(r), first)}${det('c' + r.uuid, 'Pseudo-labels por classe', perClass(r))}` : ''}</div>`;
  }
  function compare(r) {
    const z = r.result, row = (n, m, x) => `<tr><td>${n}</td><td class="text-end">${pc(m?.total.ap50)}</td><td class="text-end">${pc(m?.total.ap)}</td><td class="text-end">${pc(m?.total.precision)}</td><td class="text-end">${pc(m?.total.recall)}</td><td class="text-end">${m ? num(m.conf, 2) : '—'}</td><td class="text-end">${x ?? ''}</td></tr>`;
    return `${r.images.val ? '' : '<div class="ai-meta">Sem validação verificada não há como medir os professores.</div>'}<div class="table-responsive"><table class="table table-sm small mb-1"><thead><tr><th>Professor</th><th class="text-end">mAP50</th><th class="text-end">mAP50-95</th><th class="text-end">Precisão</th><th class="text-end">Recall</th><th class="text-end">Melhor limiar</th><th class="text-end">Objectos nas imagens novas</th></tr></thead><tbody>
      ${r.teachers.map((t, i) => row(`${esc(t.name)} ${esc(t.model_version)}${t.seen_val ? `<div class="text-warning-emphasis">treinou com ${t.seen_val} das imagens de validação: a medida é optimista</div>` : ''}`, z.teachers[i].metrics, z.teachers[i].detections)).join('')}${r.teachers.length > 1 ? row('<b>Consenso</b>', z.consensus) : ''}</tbody></table></div>
      ${z.pairs.length ? `<div class="small">${z.pairs.map(p => `${esc(r.teachers[p.a].name)} e ${esc(r.teachers[p.b].name)} concordam em ${pc(p.agreement)} dos objectos`).join('; ')}.</div>` : ''}<div class="ai-meta">Medido na validação, cada professor só nas classes que conhece. O teste não se usa.</div>`;
  }
  const perClass = r => `<div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr><th>Classe</th><th class="text-end">Limiar</th><th class="text-end">Precisão na validação</th><th class="text-end">Aceites</th><th class="text-end">Duvidosos</th></tr></thead><tbody>${r.result.classes.map(c => `<tr><td>${esc(c.name)}</td><td class="text-end">${c.threshold === null ? 'nenhum serve' : num(c.threshold, 2)}</td><td class="text-end">${pc(c.precision)}</td><td class="text-end">${c.accept}</td><td class="text-end">${c.doubt}</td></tr>`).join('')}</tbody></table></div>${r.result.classes.some(c => c.threshold === null) ? '<div class="ai-meta">Sem limiar: a validação não chega para garantir a precisão pedida, por isso esta classe vai toda para revisão.</div>' : ''}`;
  function trainings() {
    const T = D.trainings;
    if (!T.length) return '<div class="ai-meta">Ainda não há estudantes treinados neste estudo.</div>';
    const same = new Set(T.map(t => t.truth)).size === 1;
    return `<div class="table-responsive"><table class="table table-sm align-middle" id="tsTr"><thead><tr><th>Estudante</th><th>Estado</th><th>Anotações de treino</th><th>Knowledge distillation</th><th class="text-end">mAP50-95 validação</th><th class="text-end">mAP50-95 teste</th></tr></thead><tbody>${T.map(t => `<tr><td><a href="#/training?run=${esc(t.uuid)}">${esc(t.name)}</a><div class="ai-meta">${esc(t.base.id)}</div></td><td>${badge(t.status)}${t.live?.msg ? `<div class="ai-meta">${esc(t.live.msg)}</div>` : ''}</td>
      <td>${t.sources.human} imagens humanas${t.sources.pseudo ? `<br>${t.sources.pseudo} com pseudo-labels (ciclo ${t.round})` : ''}</td><td>${t.distill ? `${esc(MET[t.distill.method])}<div class="ai-meta">professor ${esc(t.distill.teacher.id)}</div>` : 'não'}</td><td class="text-end">${pc(t.evals.val?.total.ap)}</td><td class="text-end">${pc(t.evals.test?.total.ap)}</td></tr>`).join('')}</tbody></table></div>
      ${same ? '' : '<div class="ai-meta">A validação mudou entre treinos: estes números não se comparam directamente.</div>'}<div class="ai-meta"><a href="#/teacher-student?edge=1">Exportar, medir e comparar estes estudantes</a></div>`;
  }
  async function showItems(u) {
    const q = items[u], my = gen; let r;
    try { r = q.r || (q.r = await A.api('ts_items', null, {uuid: u, state: q.k, offset: q.o})); } catch (e) { if (my === gen) msg(e.message); return; }
    const b = my === gen && el.querySelector(`[data-items="${u}"]`);
    if (!b) return;
    b.innerHTML = `<div class="mt-2" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:8px">${r.items.map(i => { const t = i.v?.thumb?.status === 'ready' ? i.v.thumb.url : null; return `<a href="#/annotation?version=${D.study.version_id}&sha=${esc(i.sha256)}" class="border rounded overflow-hidden d-block text-decoration-none">${i.w ? `<svg viewBox="0 0 ${i.w} ${i.h}" width="100%" style="display:block;background:#e9ecef" role="img" aria-label="${i.labels.length} objectos propostos">${t ? `<image href="${esc(t)}" width="${i.w}" height="${i.h}" preserveAspectRatio="none"/>` : ''}${i.labels.map(l => { const g = `x="${+l.box[0]}" y="${+l.box[1]}" width="${l.box[2] - l.box[0]}" height="${l.box[3] - l.box[1]}" fill="none" vector-effect="non-scaling-stroke"`; return `<rect ${g} stroke="#fff" stroke-width="4"/><rect ${g} stroke="${l.state === 'accept' ? '#257de0' : '#f47230'}" stroke-width="2" ${l.state === 'accept' ? '' : 'stroke-dasharray="5 3"'}><title>${esc(cn(l.class))} ${num(l.conf, 2)}${l.other !== undefined ? ' ou ' + esc(cn(l.other)) : ''}</title></rect>`; }).join('')}</svg>` : ''}</a>`; }).join('')}</div>
      <div class="d-flex flex-wrap gap-3 align-items-center small mt-1"><span>Contínuo: aceite. Tracejado: em dúvida.</span><span class="ms-auto">${r.total ? `${q.o + 1}–${q.o + r.items.length} de ${r.total}` : 'nenhuma'}</span>${q.o ? btn('pg', 'Anteriores', 'outline-secondary', `data-u="${u}" data-d="-24"`) : ''}${q.o + r.items.length < r.total ? btn('pg', 'Seguintes', 'outline-secondary', `data-u="${u}" data-d="24"`) : ''}<a href="#" data-a="hide" data-u="${u}">fechar</a></div>`;
  }
  async function forms() {   // professores e estudantes possíveis: pedem-se uma vez por página
    const my = gen, v = D.study.version_id;
    try { if (!O) [O, TO] = await Promise.all([A.api('ts_options', null, {version_id: v}), A.api('tr_options', null, {version_id: v, classes: D.study.classes.join(',')})]); } catch (e) { if (my === gen) msg(e.message); return; }
    if (my !== gen) return;
    const s = D.study, a = el.querySelector('#tsRound'), b = el.querySelector('#tsTrain'), cls = s.class_names, on = {};
    s.teachers.forEach(t => { on[t.model_id + '@' + t.model_version] = t; });
    const srv = p => `<option value="">automático</option>${O.servers.map(x => `<option value="${x.id}" ${p.some(q => x.plugins.includes(q)) ? '' : 'disabled'}>${esc(x.name)}${p.some(q => x.plugins.includes(q)) ? '' : ' · sem os pacotes'}</option>`).join('')}`;
    if (a) a.innerHTML = `<form id="tsRF" style="max-width:980px">${teachers(O.teachers, cls, on)}${policy(s.policy)}<label class="form-label small mb-0 mt-2" for="tsRS">Servidor</label><select class="form-select form-select-sm" id="tsRS" name="server_id" style="max-width:360px">${srv([...Object.values(PKG).map(p => p + '.predict'), 'pkgrounding.batch', 'pksam3.batch'])}</select>
      <label class="my-2 d-block small"><input type="checkbox" class="form-check-input me-1" name="lic">Só se acrescentares professores: ${LIC}</label>${btn('round', 'Lançar ciclo', 'primary')}</form>`;
    if (b) {
      const R = D.rounds.filter(r => r.status === 'ready' && r.result.images.auto);
      b.innerHTML = `<form id="tsTF" style="max-width:980px"><div class="row g-2"><div class="col-md-6"><label class="form-label small mb-0" for="tsS2">Estudante</label><select class="form-select form-select-sm" id="tsS2" name="student">${students(s.student.base.id + '@' + s.student.base.version)}</select></div>
        <div class="col-md-6"><label class="form-label small mb-0" for="tsTS">Servidor</label><select class="form-select form-select-sm" id="tsTS" name="server_id">${srv(Object.values(PKG).map(p => p + '.train'))}</select></div></div>
        <div class="row g-2 mt-1"><div class="col-md-6"><div class="border rounded p-2 h-100"><b class="small">Pseudo-labels</b><label class="form-label small mb-0 d-block" for="tsPR">Juntar às anotações humanas</label><select class="form-select form-select-sm" id="tsPR" name="round"><option value="">nada: só anotações humanas</option>${R.map((r, i) => `<option value="${esc(r.uuid)}" ${i ? '' : 'selected'}>as ${r.result.images.auto} imagens aceites no ciclo ${r.number}</option>`).join('')}</select></div></div>
          <div class="col-md-6"><div class="border rounded p-2 h-100"><b class="small">Knowledge distillation</b><div id="tsKD"></div></div></div></div>
        <div class="row g-2 mt-1" id="tsPar"></div>
        <div class="row g-2 mt-1"><div class="col-md-6"><label class="form-label small mb-0" for="tsTN">Nome</label><input class="form-control form-control-sm" id="tsTN" name="name" maxlength="120" placeholder="opcional"></div><div class="col-md-6"><label class="form-label small mb-0" for="tsTM">Identificador do modelo</label><input class="form-control form-control-sm" id="tsTM" name="model_id" maxlength="64" placeholder="automático"></div></div>
        <label class="mt-2 d-block small"><input type="checkbox" class="form-check-input me-1" name="evt">Medir no teste quando acabar <span class="ai-meta">(só para o estudante final: escolher entre estudantes faz-se com a validação)</span></label>
        <label class="my-2 d-block small"><input type="checkbox" class="form-check-input me-1" name="lic"><span id="tsL"></span></label>${btn('train', 'Treinar estudante', 'primary')}</form>`;
      student();
    }
  }
  async function student() {   // o que muda com o estudante: destilação possível, hiperparâmetros e licença
    const F = el.querySelector('#tsTF'), my = gen, q = ++seq;
    if (!F || !F.student.value) { if (F) F.innerHTML = '<div class="alert alert-info py-2">Falta um modelo base aprovado em <a href="#/models">Models</a>.</div>'; return; }
    const s = stu(F), f = TO.frameworks.find(x => x.id === s.framework);
    F.querySelector('#tsPar').innerHTML = ['epochs', 'imgsz', 'batch', 'seed'].filter(k => f.params[k]).map(k => { const d = f.params[k]; return `<div class="col-md-3 col-6"><label class="form-label small mb-0" for="tq_${k}">${esc(d.description)}</label><input type="number" class="form-control form-control-sm" id="tq_${k}" data-p="${k}" min="${d.min}" max="${d.max}" step="1" value="${d.default}"></div>`; }).join('');
    F.lic.checked = false;
    F.querySelector('#tsL').textContent = `Li e aceito as condições de licença do estudante (${f.license.spdx}): ${f.license.summary}`;
    F.querySelector('#tsKD').innerHTML = '<div class="ai-meta">A verificar…</div>';
    let r;
    try { r = await A.api('ts_options', null, {version_id: D.study.version_id, classes: D.study.classes.join(','), framework: s.framework, base: s.base.id + '@' + s.base.version}); } catch (e) { if (my === gen) msg(e.message); return; }
    const k = my === gen && q === seq && F.querySelector('#tsKD');
    if (!k) return;
    const ok = r.teachers.filter(t => t.kd.methods.length), no = r.teachers.filter(t => !t.kd.methods.length);
    k.innerHTML = `<label class="form-label small mb-0 d-block" for="tsKT">Professor durante o treino</label><select class="form-select form-select-sm" id="tsKT" name="kd"><option value="">nenhum</option>${ok.flatMap(t => t.kd.methods.map(m => `<option value="${esc(t.model_id + '|' + t.model_version + '|' + m)}">${esc(t.name)} ${esc(t.model_version)}: ${esc(MET[m])}</option>`)).join('')}</select>
      <div class="row g-2 mt-0" data-kw hidden><div class="col-6"><label class="form-label small mb-0" for="tsKW">Peso</label><input type="number" class="form-control form-control-sm" id="tsKW" name="kw" min="0.01" max="100" step="any" value="${s.framework === 'yolo' ? 6 : 1}"></div>${s.framework === 'yolo' ? '' : '<div class="col-6"><label class="form-label small mb-0" for="tsKTe">Temperatura</label><input type="number" class="form-control form-control-sm" id="tsKTe" name="kt" min="0.5" max="20" step="any" value="1"></div>'}</div>
      ${no.length ? `<details class="small mt-1"><summary class="ai-meta">${ok.length ? 'Porque não aparecem outros' : 'Nenhum professor é compatível: porquê'}</summary>${no.map(t => `<div><b>${esc(t.name)}</b>: ${esc(t.kd.reason)}</div>`).join('')}</details>` : ''}`;
  }

  // ── exportar, medir e comparar ──
  async function edge(first) {
    const my = gen;
    clearTimeout(timer);
    if (first) el.innerHTML = head('exportar e comparar') + '<div class="ai-meta">A carregar…</div>';
    let x, c;
    try { [x, c] = await Promise.all([A.api('ts_exports', null, {version_id: ver()}), A.api('ts_compare', null, Object.assign({version_id: ver()}, lim))]); } catch (e) { if (my === gen) (first ? fail(e) : msg(e.message)); return; }
    if (my !== gen) return;
    D = {x, c}; edgeDraw();
    if (x.models.some(m => m.exports.some(e => busy(e.status) || e.measures.some(q => busy(q.status))))) later(edge, 8000);
  }
  function edgeDraw() {
    keep();
    const {x, c} = D, run = x.caps.includes('run');
    el.innerHTML = `${head('exportar e comparar')}${back}<div id="tsMsg" class="small text-danger" role="alert"></div>
      <h6 class="mt-3">Que estudante escolher</h6>${choose(c)}
      <h6 class="mt-4">Modelos treinados</h6>
      ${x.models.length ? x.models.map(m => `<div class="ai-stat mt-2" data-m="${esc(m.uuid)}"><div class="d-flex flex-wrap gap-2 align-items-center"><b><a href="#/training?run=${esc(m.uuid)}">${esc(m.name)}</a></b><span class="ai-meta">${esc(m.framework_label)}, ${esc(m.base.id)} · mAP50-95 ${pc(m.evals.val?.total.ap)} na validação${m.distill ? ' · com destilação' : ''}${m.sources?.pseudo ? ` · ${m.sources.pseudo} imagens com pseudo-labels` : ''}</span></div>
        ${m.exports.map(e => exp(m, e, run)).join('')}
        ${run && (m.own || m.model.status === 'approved') ? det('x' + m.uuid, 'Exportar', `<form data-xf="${esc(m.uuid)}">${x.variants[m.framework].map(v => `<label class="d-block small"><input type="checkbox" class="form-check-input me-1" value="${v}" ${v === 'onnx' || v === 'onnx-int8' ? 'checked' : ''}><b>${esc(x.variant_text[v][0])}</b> <span class="ai-meta">${esc(x.variant_text[v][1])}</span></label>`).join('')}
          <div class="row g-2 mt-1" style="max-width:620px"><div class="col-4"><label class="form-label small mb-0">Tamanho da imagem<input type="number" class="form-control form-control-sm" name="imgsz" min="64" max="2048" step="32" value="${+m.imgsz}"></label></div><div class="col-4"><label class="form-label small mb-0">Imagens de calibração<input type="number" class="form-control form-control-sm" name="calibration" min="16" max="1000" value="200"></label></div>
          <div class="col-4"><label class="form-label small mb-0 w-100">Servidor<select class="form-select form-select-sm" name="server_id"><option value="">automático</option>${x.servers.map(s => { const ok = s.plugins.includes(PKG[m.framework] + '.export'); return `<option value="${s.id}" ${ok ? '' : 'disabled'}>${esc(s.name)}${ok ? '' : ' · sem o pacote'}</option>`; }).join('')}</select></label></div></div>
          <div class="ai-meta my-1">Um tamanho menor é mais rápido e costuma perder objectos pequenos. A calibração do INT8 usa só imagens de treino.</div>${btn('export', 'Exportar', 'primary', `data-u="${esc(m.uuid)}"`)}</form>`) : ''}</div>`).join('') : '<div class="ai-empty">Ainda não há modelos treinados neste dataset.</div>'}`;
  }
  function exp(m, e, run) {
    const V = e.result?.variants || [], dev = D.x.servers.filter(s => s.plugins.includes('pkedge.measure'));
    return `<div class="border-top mt-2 pt-2" data-e="${esc(e.uuid)}"><div class="small">Exportação a ${e.imgsz} px ${badge(e.status)} <span class="ai-meta">${esc(e.live?.progress?.msg || '')} ${esc(A.ago(e.created_at))}</span></div>${e.error ? `<div class="small text-danger">${esc(e.error)}</div>` : ''}
      ${V.length ? `<div class="table-responsive"><table class="table table-sm small align-middle mb-1"><thead><tr><th>Variante</th><th class="text-end">Dimensão</th><th>Igual ao original</th><th>Medições</th><th></th></tr></thead><tbody>${V.map(v => { const ms = e.measures.filter(q => q.variant === v.id); return `<tr data-v="${esc(v.id)}"><td>${esc(D.x.variant_text[v.id][0])}</td>${v.error ? `<td colspan="4" class="text-danger">${esc(v.error)}</td>` : `<td class="text-end">${mb(v.size)}</td><td>${v.parity ? `${v.parity.common} de ${v.parity.reference} detecções` : `<span class="ai-meta">${esc(v.note || 'por comparar')}</span>`}</td>
        <td>${ms.map(q => q.status === 'ready' ? `<div>${esc(q.result.device.model)}: ${num(q.result.ms.p50)} ms, ${num(q.result.rss_peak_mb, 0)} MB de RAM${q.result.metrics ? `, mAP50-95 ${pc(q.result.metrics.total.ap)}` : ' (só latência)'}</div>` : `<div>${badge(q.status)} ${esc(q.error || '')}</div>`).join('') || '<span class="ai-meta">nenhuma</span>'}</td><td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="api/aiimage.php?action=ts_download&uuid=${encodeURIComponent(e.uuid)}&variant=${encodeURIComponent(v.id)}" title="Modelo, exemplo e instruções"><i class="bi bi-download"></i> .zip</a> ${run && dev.length ? btn('measure', 'Medir…', 'outline-primary', `data-u="${esc(e.uuid)}" data-v="${esc(v.id)}"`) : ''}</td>`}</tr>`; }).join('')}</tbody></table></div>
        ${run && !dev.length ? '<div class="ai-meta">Para medir, instala o pacote pkedge e a receita «edge-runtime» num servidor ou num Raspberry Pi de 64 bits emparelhado em <a href="#/servers">Servers</a>.</div>' : ''}` : ''}</div>`;
  }
  const L4 = [['ms', 'Latência máxima (ms)', 'any'], ['size', 'Dimensão máxima (MB)', 'any'], ['rss', 'Memória máxima (MB)', 'any']];
  function choose(c) {
    if (!c.rows.length && !Object.keys(lim).length) return '<div class="ai-meta">Exporta um modelo e mede-o com a validação completa num dispositivo: a comparação entre precisão e custo aparece aqui.</div>';
    const g = c.groups.find(x => x.id === c.group), b = c.best !== null ? c.rows[c.best] : null, nm = r => `${esc(r.name)}, ${esc(D.x.variant_text[r.variant][0])} a ${r.imgsz} px`;
    return `<div class="d-flex flex-wrap gap-2 align-items-end mb-2"><div><label class="form-label small mb-0" for="tsG">Medido em</label><select class="form-select form-select-sm" id="tsG" data-lim="group">${c.groups.map(x => `<option value="${esc(x.id)}" ${x.id === c.group ? 'selected' : ''}>${esc(x.device)}, ${x.threads} threads, ${x.val_images} imagens (${x.n})</option>`).join('')}</select></div>${L4.map(([k, l, s]) => `<div><label class="form-label small mb-0" for="tsl_${k}">${l}</label><input type="number" class="form-control form-control-sm" id="tsl_${k}" data-lim="${k}" min="0" step="${s}" value="${esc(lim[k] || '')}" style="width:160px"></div>`).join('')}</div>
      <div class="alert alert-${b ? 'success' : 'warning'} py-2" id="tsBest">${b ? `Mais preciso dentro destes limites: <b>${nm(b)}</b>, com mAP50-95 ${pc(b.ap)}, ${num(b.ms)} ms por imagem, ${mb(b.size)} e ${num(b.rss, 0)} MB de RAM.` : 'Nenhum estudante medido cumpre estes limites.'}</div>
      <div class="row g-3"><div class="col-lg-6">${scatter(c, nm)}</div><div class="col-lg-6"><div class="table-responsive"><table class="table table-sm small mb-1" id="tsCmp"><thead><tr><th>Estudante</th><th class="text-end">mAP50-95</th><th class="text-end">p50 / p95</th><th class="text-end">Dimensão</th><th class="text-end">RAM</th></tr></thead><tbody>${c.rows.map((r, i) => `<tr class="${r.fits ? '' : 'text-body-tertiary'}"><td>${i === c.best ? '<i class="bi bi-check-circle-fill text-success" title="escolha dentro dos limites"></i> ' : ''}${nm(r)}${r.front ? ' <span class="badge text-bg-light border">na frente</span>' : ''}</td><td class="text-end">${pc(r.ap)}${r.ref_ap !== null ? `<div class="ai-meta">${r.ap - r.ref_ap >= 0 ? '+' : '−'}${num(100 * Math.abs(r.ap - r.ref_ap))} p.p. face ao original</div>` : ''}</td><td class="text-end">${num(r.ms)} / ${num(r.p95)} ms</td><td class="text-end">${mb(r.size)}</td><td class="text-end">${num(r.rss, 0)} MB</td></tr>`).join('')}</tbody></table></div>
      <div class="ai-meta">«Na frente»: nenhum outro é ao mesmo tempo mais preciso e mais rápido. Só se comparam medições do mesmo dispositivo, com os mesmos threads e a mesma validação${g ? '' : ''}.</div></div></div>`;
  }
  function scatter(c, nm) {   // uma só cor para a frente e cinzento para o resto; os valores todos estão na tabela
    const R = c.rows;
    if (!R.length) return '';
    const W = 460, H = 260, l = 46, bt = 34, mx = Math.max(...R.map(r => r.ms)) * 1.15 || 1, lo = Math.max(0, Math.floor(20 * (Math.min(...R.map(r => r.ap)) - .02)) / 20), hi = Math.min(1, Math.ceil(20 * (Math.max(...R.map(r => r.ap)) + .02)) / 20), dy = hi - lo || 1;
    const X = v => l + (W - l - 14) * v / mx, Y = v => 12 + (H - bt - 12) * (1 - (v - lo) / dy), F = R.filter(r => r.front).sort((a, b) => a.ms - b.ms);
    return `<div class="ai-stat position-relative" id="tsSc"><b class="small">Precisão e latência</b> <span class="small ms-2"><span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#257de0"></span> na frente <span class="ms-2" style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#868e96"></span> os outros</span>
      <svg viewBox="0 0 ${W} ${H}" width="100%" role="img" aria-label="mAP50-95 por latência, em milissegundos">${[0, .5, 1].map(f => `<line x1="${l}" x2="${W - 14}" y1="${Y(lo + dy * f)}" y2="${Y(lo + dy * f)}" stroke="#e9ecef"/><text x="${l - 6}" y="${Y(lo + dy * f) + 4}" font-size="11" text-anchor="end" fill="#6c757d">${num(100 * (lo + dy * f), dy < .1 ? 1 : 0)}%</text>`).join('')}
        ${[0, .5, 1].map(f => `<text x="${X(mx * f)}" y="${H - 18}" font-size="11" text-anchor="${f === 1 ? 'end' : 'middle'}" fill="#6c757d">${num(mx * f, mx < 20 ? 1 : 0)}</text>`).join('')}<text x="${(l + W) / 2}" y="${H - 3}" font-size="11" text-anchor="middle" fill="#6c757d">ms por imagem (menos é melhor)</text>
        ${+lim.ms > 0 && lim.ms < mx ? `<line x1="${X(+lim.ms)}" x2="${X(+lim.ms)}" y1="12" y2="${H - bt}" stroke="#6c757d" stroke-dasharray="4 3"/>` : ''}
        ${F.length > 1 ? `<polyline fill="none" stroke="#257de0" stroke-width="2" stroke-opacity=".45" points="${F.map(r => `${X(r.ms).toFixed(1)},${Y(r.ap).toFixed(1)}`).join(' ')}"/>` : ''}
        ${R.map((r, i) => `<g data-pt="${i}" tabindex="0" role="img" aria-label="${nm(r)}: ${pc(r.ap)}, ${num(r.ms)} ms"><circle cx="${X(r.ms)}" cy="${Y(r.ap)}" r="16" fill="transparent"/>${i === c.best ? `<circle cx="${X(r.ms)}" cy="${Y(r.ap)}" r="9" fill="none" stroke="#212529" stroke-width="1.5"/>` : ''}<circle cx="${X(r.ms)}" cy="${Y(r.ap)}" r="5" fill="${r.front ? '#257de0' : '#868e96'}" stroke="#fff" stroke-width="2"/></g>`).join('')}</svg>
      <div data-tip class="border rounded bg-white shadow-sm small px-2 py-1" style="position:absolute;top:34px;right:10px;pointer-events:none;max-width:75%" hidden></div></div>`;
  }
  function tip(ev) {
    const b = el?.querySelector('#tsSc [data-tip]'), p = ev.target.closest?.('[data-pt]');
    if (!b) return;
    b.hidden = !p;
    if (p) { const r = D.c.rows[+p.dataset.pt]; b.innerHTML = `<b>${esc(r.name)}</b><div class="ai-meta">${esc(D.x.variant_text[r.variant][0])}, ${r.imgsz} px, ${esc(r.engine)}</div>${pc(r.ap)} · ${num(r.ms)} ms · ${mb(r.size)} · ${num(r.rss, 0)} MB de RAM`; }
  }

  // ── acções ──
  async function reviewModal(u) {
    const r = D.rounds.find(x => x.uuid === u), im = r.result.images, my = gen;
    if (!who) { try { who = (await A.api('wf_assignees', null, {version_id: D.study.version_id})).users || []; } catch (e) { who = []; } }
    if (my !== gen) return;
    const b = A.modal(`Rever pseudo-labels do ciclo ${r.number}`, `<form><div class="small mb-2">As propostas entram como pendentes no Annotation Studio, das mais duvidosas para as menos.</div>${[['review', 'Imagens com dúvidas', im.review], ['auto', 'Imagens aceites (para conferir)', im.auto], ['empty', 'Imagens sem detecções (confirmar que estão vazias)', im.empty]].map(([k, l, n]) => `<label class="d-block small"><input type="checkbox" class="form-check-input me-1" data-st="${k}" ${k === 'review' && n ? 'checked' : ''} ${n ? '' : 'disabled'}>${l}: ${n}</label>`).join('')}
      <label class="form-label small mb-0 mt-2" for="tsLi">No máximo</label><input type="number" class="form-control form-control-sm" id="tsLi" name="limit" min="1" max="500" value="100" style="width:120px">
      <div class="small mt-2">Quem anota</div><div class="d-flex flex-wrap gap-3">${who.map(w => `<label class="small"><input type="checkbox" class="form-check-input me-1" data-as="${w.id}">${esc(w.name)}</label>`).join('') || '<span class="ai-meta">qualquer anotador</span>'}</div>
      <label class="form-label small mb-0 mt-2" for="tsRv">Revisor</label><select class="form-select form-select-sm" id="tsRv" name="rev"><option value="">qualquer revisor</option>${who.filter(w => w.review).map(w => `<option value="${w.id}">${esc(w.name)}</option>`).join('')}</select>
      <div class="d-flex gap-2 align-items-center mt-3"><button type="button" class="btn btn-primary btn-sm" data-go>Criar tarefa</button><span class="small text-danger" role="alert" data-er></span></div></form>`);
    b.querySelector('[data-go]').addEventListener('click', async ev => {
      const F = b.querySelector('form'), t = ev.currentTarget; t.disabled = true;
      try {
        const q = await A.api('ts_review', {uuid: u, states: [...F.querySelectorAll('[data-st]:checked')].map(x => x.dataset.st), limit: +F.limit.value, assignees: [...F.querySelectorAll('[data-as]:checked')].map(x => +x.dataset.as), reviewer_id: +F.rev.value || null});
        b.innerHTML = `<div class="alert alert-success mb-0">Tarefa criada com ${q.images} imagens e ${q.proposals} propostas. <a href="#/tasks?task=${+q.task_id}" data-bs-dismiss="modal">Abrir a tarefa</a></div>`;
        if (my === gen) study();
      } catch (e) { F.querySelector('[data-er]').textContent = e.message; t.disabled = false; }
    });
  }
  function measureModal(u, v) {
    const dev = D.x.servers.filter(s => s.plugins.includes('pkedge.measure')), my = gen;
    const b = A.modal('Medir ' + D.x.variant_text[v][0], `<form><label class="form-label small mb-0" for="tsMd">Dispositivo</label><select class="form-select form-select-sm" id="tsMd" name="srv">${dev.map(s => `<option value="${s.id}">${esc(s.name)}</option>`).join('')}</select>
      <label class="d-block small mt-2"><input type="radio" class="form-check-input me-1" name="full" value="1" checked>Validação completa: precisão, latência e memória</label><label class="d-block small"><input type="radio" class="form-check-input me-1" name="full" value="0">Só latência e memória, com 50 imagens</label>
      <label class="form-label small mb-0 mt-2" for="tsTh">Threads</label><input type="number" class="form-control form-control-sm" id="tsTh" name="threads" min="0" max="256" value="0" style="width:120px"><div class="ai-meta">0 usa todos os núcleos. Para medidas fiáveis, o dispositivo não deve estar a fazer mais nada.</div>
      <div class="d-flex gap-2 align-items-center mt-3"><button type="button" class="btn btn-primary btn-sm" data-go>Medir</button><span class="small text-danger" role="alert" data-er></span></div></form>`);
    b.querySelector('[data-go]').addEventListener('click', async ev => {
      const F = b.querySelector('form'), t = ev.currentTarget; t.disabled = true;
      try { await A.api('ts_measure', {uuid: u, variant: v, server_id: +F.srv.value, full: F.full.value === '1', threads: +F.threads.value}); A.closeModal(); if (my === gen) edge(); }
      catch (e) { F.querySelector('[data-er]').textContent = e.message; t.disabled = false; }
    });
  }
  async function onClick(ev) {
    const b = ev.target.closest('[data-a]');
    if (!b) return;
    ev.preventDefault();
    const k = b.dataset.a, u = b.dataset.u, my = gen;
    msg('');
    if (k === 'items') { items[u] = {k: b.dataset.k, o: 0}; return showItems(u); }
    if (k === 'pg') { items[u] = {k: items[u].k, o: Math.max(0, items[u].o + +b.dataset.d)}; return showItems(u); }
    if (k === 'hide') { delete items[u]; el.querySelector(`[data-items="${u}"]`).innerHTML = ''; return; }
    if (k === 'review') return reviewModal(u);
    if (k === 'measure') return measureModal(u, b.dataset.v);
    if ((k === 'cancel' || k === 'close') && armed !== k) { armed = k; draw(); return; }
    b.disabled = true;
    try {
      if (k === 'create') return await create();
      if (k === 'cancel') await A.api('ts_cancel', {uuid: P.study});
      if (k === 'close') await A.api('ts_close', {uuid: P.study});
      if (k === 'round') {
        const F = el.querySelector('#tsRF'), T = readTeachers(O.teachers, F);
        if (!T.length) throw new Error('Escolhe pelo menos um professor.');
        await A.api('ts_round', {uuid: P.study, teachers: T, policy: readPolicy(F), server_id: +F.server_id.value || null, accept_teachers: F.lic.checked});
        open.new = false;
      }
      if (k === 'train') {
        const F = el.querySelector('#tsTF'), params = {}, [id, vr, method] = (F.kd?.value || '').split('|');
        if (!F.lic.checked) throw new Error('Falta aceitar as condições de licença do estudante.');
        for (const x of F.querySelectorAll('[data-p]')) { if (!x.checkValidity()) throw new Error(`${x.closest('div').querySelector('label').textContent}: valor fora dos limites`); if (x.value !== '') params[x.dataset.p] = +x.value; }
        await A.api('ts_train', Object.assign({uuid: P.study, round: F.round.value || null, params, name: F.name.value, model_id: F.model_id.value.trim(), server_id: +F.server_id.value || null, accept_license: true, eval_test: F.evt.checked, distill: id ? {model_id: id, model_version: vr, method, weight: +F.kw.value, temperature: F.kt ? +F.kt.value : null} : null}, stu(F)));
        open.train = false;
      }
      if (k === 'export') {
        const F = el.querySelector(`[data-xf="${u}"]`), V = [...F.querySelectorAll('[type="checkbox"]:checked')].map(x => x.value);
        if (!V.length) throw new Error('Escolhe pelo menos uma variante.');
        await A.api('ts_export', {uuid: u, variants: V, imgsz: +F.imgsz.value, calibration: +F.calibration.value, server_id: +F.server_id.value || null});
        open['x' + u] = false;
      }
      if (my !== gen) return;
      armed = '';
      el.querySelectorAll('details[data-o]').forEach(d => { if (open[d.dataset.o] === false) d.open = false; });
      await (P.study ? study() : edge());
    } catch (e) { if (my === gen) { msg(e.message); el.querySelector('#tsMsg')?.scrollIntoView({block: 'nearest'}); } }
    finally { if (my === gen) b.disabled = false; }
  }
  function onChange(ev) {
    const t = ev.target;
    if (t.dataset.tc !== undefined) t.closest('[data-t]').querySelector('[data-tb]').hidden = !t.checked;
    else if (t.dataset.cl !== undefined) phrases();
    else if (t.name === 'mode') t.form.querySelectorAll('[data-m]').forEach(x => { x.hidden = x.dataset.m !== t.value; });
    else if (t.name === 'student' && t.form.id === 'tsTF') student();
    else if (t.name === 'kd') t.form.querySelector('[data-kw]').hidden = !t.value;
    else if (t.dataset.lim) { if (t.value) lim[t.dataset.lim] = t.value; else delete lim[t.dataset.lim]; edge(); }
  }
  A.register('teacher-student', {render, onData() {}, destroy});
})();
