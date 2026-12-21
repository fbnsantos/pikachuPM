// Testes da interface: Active Learning sobre o backend real (SQLite). O teste faz de servidor (test_al_result): lê o pedido e grava a selecção.
(async function () {
  'use strict';
  const R = [], out = document.createElement('pre');
  out.id = 'uitest-out'; out.style.display = 'none'; document.body.appendChild(out);
  const ok = (c, name, detail) => R.push({ok: !!c, name, detail: c ? undefined : detail});
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  const until = async (fn, ms = 12000) => { const t0 = Date.now(); while (Date.now() - t0 < ms) { try { const v = fn(); if (v) return v; } catch (e) {} await sleep(50); } return null; };
  const finish = () => { out.textContent = JSON.stringify({done: true, results: R}); window.__uitest = {done: true, results: R}; document.title = 'UITEST DONE'; };
  window.addEventListener('error', e => R.push({ok: false, name: 'erro JavaScript', detail: e.message + ' @' + e.filename + ':' + e.lineno}));
  window.addEventListener('unhandledrejection', e => R.push({ok: false, name: 'promessa rejeitada', detail: String(e.reason && e.reason.stack || e.reason)}));
  const $ = s => document.querySelector(s), main = () => $('#aiimgMain').textContent;
  const srv = b => window.AIIMG.api('test_al_result', b);
  try {
    await until(() => window.AIIMG && window.AIIMG.modules && window.AIIMG.ctxInfo !== undefined);
    const A = window.AIIMG;
    window.__uid = 4;   // marta: investigadora
    let vid = null, did = null, o = null;
    for (const v of [2, 1, 3]) { const x = await A.api('al_options', null, {version_id: v}).catch(() => null); if (x && x.classes && x.classes.length && x.images.pool) { vid = v; o = x; break; } }
    ok(vid, 'versão com classes e candidatas', JSON.stringify(o));
    did = (await A.api('al_cycles', null, {version_id: vid})) && 1;
    await A.ctxFollow({project_id: 1, dataset_id: did, version_id: vid});
    location.hash = '#/active-learning';
    ok(await until(() => $('a[href="#/active-learning?new=1"]')), 'página carregada, com «Novo ciclo»', main().slice(0, 300));
    location.hash = '#/active-learning?new=1';
    const f = await until(() => $('#alF'));
    ok(f && f.querySelectorAll('[data-st]').length === 7, 'formulário com as 7 estratégias', main().slice(0, 300));
    ok(new RegExp(o.images.test + ' de teste').test($('#alPool').textContent), 'diz quantas imagens de teste ficam de fora', $('#alPool').textContent);
    const st = k => f.querySelector(`[data-st="${k}"]`), on = k => st(k).querySelector('[data-on]');
    ok(on('disagreement').disabled && !st('disagreement').querySelector('[data-need]').hidden, 'divergência indisponível sem dois modelos, com a explicação');
    f.querySelectorAll('[data-on]').forEach(x => { x.checked = false; });
    f.querySelector('[data-a="create"]').click();
    ok(/pelo menos uma estratégia/.test($('#alMsg').textContent), 'exige uma estratégia');
    // sem previsões no exemplo: grava propostas de um modelo e volta a abrir
    const docs = await A.api('ex_query', null, {version_id: vid, limit: 500}).catch(() => null);
    const shas = o.images.pool && docs && (docs.items || []).filter(i => ['train', 'none'].includes(i.split || 'none')).map(i => i.sha256);
    ok(shas && shas.length > 1, 'imagens candidatas do exemplo', JSON.stringify(docs).slice(0, 300));
    const cls = o.classes[0];
    window.__uid = 5;   // joão: anotador — propostas de modelo gravadas como proposta
    await A.api('an_put', {dataset_id: did, document: {format: 'pk-aiimage-annotation', schema_version: '1.0', image: {sha256: shas[0], width: 6000, height: 4000}, annotations: [
      {id: 'al-ui-1', image: shas[0], type: 'bbox', class: {id: cls.id}, origin: 'model', model: {name: 'yolo-<b>x</b>', version: '1'}, confidence: .5, bbox: {x: 100, y: 100, w: 3000, h: 2000}}]}}).catch(e => ok(false, 'gravar proposta', e.message));
    const vs = (docs.items || []).find(i => i.split === 'val')?.sha256;   // uma imagem de validação anotada: serve de referência
    if (vs) await A.api('an_put', {dataset_id: did, document: {format: 'pk-aiimage-annotation', schema_version: '1.0', image: {sha256: vs, width: 6000, height: 4000}, annotations: [{id: 'al-ui-v', image: vs, type: 'bbox', class: {id: cls.id}, origin: 'human', bbox: {x: 100, y: 100, w: 3000, h: 2000}}]}}).catch(e => ok(false, 'anotar validação', e.message));
    window.__uid = 4;
    location.hash = '#/active-learning'; await until(() => $('a[href="#/active-learning?new=1"]')); location.hash = '#/active-learning?new=1';
    const g = await until(() => $('#alF [data-src^="db:"]') && $('#alF'));
    ok(g && !$('#aiimgMain #alF b b') && /yolo-<b>x/.test($('#alF').textContent), 'previsões gravadas aparecem como fonte (nome sem HTML)');
    ok(g.querySelector('[data-st="uncertainty"] [data-on]').checked && !g.querySelector('[data-st="uncertainty"] [data-on]').disabled, 'a incerteza passa a estar disponível');
    g.querySelector('[data-a="preset"][data-k="quality"]').click();
    ok(g.pool.value === 'annotated' && g.querySelector('[data-st="missing_objects"] [data-on]').checked && !g.querySelector('[data-st="uncertainty"] [data-on]').checked, 'objectivo «qualidade» escolhe as estratégias certas');
    g.querySelector('[data-a="preset"][data-k="improve"]').click();
    g.querySelector('[data-as="5"]').checked = true;
    if (!g.assume.disabled) { g.assume.checked = true; g.assume.dispatchEvent(new Event('change', {bubbles: true})); }
    g.name.value = 'Ciclo <img src=x>'; g.budget.value = 5;
    window.alert = () => {};
    g.querySelector('[data-a="create"]').click();
    ok(await until(() => /cycle=/.test(location.hash)), 'ciclo criado', $('#alMsg')?.textContent);
    const uuid = new URLSearchParams(location.hash.split('?')[1]).get('cycle');
    ok(await until(() => /a calcular as prioridades/.test(main())), 'à espera do servidor', main().slice(0, 300));
    const rf = window.fetch; let stale = 0;   // sair para a lista a meio do cálculo: o temporizador do ciclo tem de parar
    window.fetch = (u, x) => { if (/action=al_get/.test(String(u))) stale++; return rf(u, x); };
    location.hash = '#/active-learning'; await until(() => $('table')); stale = 0; await sleep(5600);
    ok(stale === 0, 'na lista, o ciclo anterior já não é consultado', stale);
    window.fetch = rf; location.hash = '#/active-learning?cycle=' + uuid; await until(() => /a calcular as prioridades/.test(main()));
    const req = (await srv({read: `active/${uuid}/request/candidates.jsonl`})).request.trim().split('\n').map(l => JSON.parse(l));
    const spec = JSON.parse((await srv({read: `active/${uuid}/request/spec.json`})).request), pick = req.map(x => x.sha256).filter(s => !spec.blocked.includes(s)).slice(0, 3);
    if (!pick.includes(shas[0]) && !spec.blocked.includes(shas[0])) pick[0] = shas[0];
    const src = 0, rs = c => ({strategy: 'uncertainty', code: 'uncertain_object', score: 1, src, class: cls.id, box: [100, 100, 3100, 2100], conf: c});
    await srv({jobs: [uuid], files: {[`active/${uuid}/out/selection.json`]: JSON.stringify({format: 'pkactive-select/1', cycle: uuid, stats: {}, items: pick.map((s, i) => ({sha256: s, score: 1 - i / 10, scores: {uncertainty: 1 - i / 10}, reasons: [rs(.5 - i / 100)]}))})}});
    ok(await until(() => document.querySelectorAll('.al-card').length === pick.length, 20000), 'a selecção aparece sozinha', main().slice(0, 600));
    ok(/hesita em/.test($('.al-why').textContent) && $('.al-card').textContent.includes('1.'), 'cada imagem mostra o motivo e a prioridade', $('.al-card')?.textContent);
    ok(!$('#aiimgMain img[src="x"]') && main().includes('<img src=x>'), 'o nome é mostrado como texto');
    const card = document.querySelector(`.al-card[data-sha="${shas[0]}"]`);
    ok(!card || card.querySelector('svg rect'), 'o sítio do motivo é assinalado na miniatura');
    const tl = $('a[href^="#/tasks?task="]');
    ok(tl && /em revisão humana/.test($('#alSt').textContent), 'tarefas criadas automaticamente', main().slice(0, 700));
    const sel = $('[data-f="purpose"]'); sel.value = 'review'; sel.dispatchEvent(new Event('change', {bubbles: true}));
    ok(await until(() => document.querySelectorAll('.al-card').length < pick.length || /^\s*3,/.test($('#alItems .ai-meta').textContent)), 'filtrar por finalidade');
    // antes e depois
    const cy = await A.api('al_get', null, {uuid});
    if (cy.cycle.eval) {
      $('[data-a="ev"][data-k="before"]').click();
      ok(await until(() => $('#alEvF .al-edit [name="m"]')), 'formulário para medir');
      const real = window.fetch, n = cy.cycle.eval.classes, met = d => ({truth_sha: 't', images: 6, missing: 0, conf: .4, total: {}, classes: {}});
      const side = v => Object.assign({ap50: v, ap: v / 2, precision: v, recall: v, f1: v, tp: 1, fp: 1, fn: 1});
      window.fetch = async (u, x) => { const r = await real(u, x); if (!String(u).includes('action=al_get')) return r; const j = await r.json(); j.compare = {before: side(.4), after: side(.625), classes: n.map(id => ({id, gt: 9, before: .4, after: .625})), partial: false, images: 6, conf: .4}; return new Response(JSON.stringify(j), {status: 200, headers: {'Content-Type': 'application/json'}}); };
      $('[data-a="evno"]').click();
      location.hash = '#/active-learning'; await until(() => $('table')); location.hash = '#/active-learning?cycle=' + uuid;
      ok(await until(() => /62,5%/.test($('#alEval').textContent) && /▲ \+22,5/.test($('#alEval').textContent)) && $('#alEval svg[role="img"]').getAttribute('aria-label') === 'Antes 40,0%, depois 62,5%', 'comparação antes/depois por classe, com números', $('#alEval')?.textContent);
      window.fetch = real;
    } else ok(true, 'o exemplo não tem validação anotada: sem medição (explicado na página)');
    // Annotation Studio: o motivo está à vista
    location.hash = `#/annotation?version=${vid}&sha=${pick[0]}`;
    ok(await until(() => $('[data-why]') && /hesita em/.test($('[data-why]').textContent), 20000), 'o Annotation Studio diz porque a imagem foi escolhida', main().slice(0, 400));
    window.__uid = 6;   // sofia: leitora
    location.hash = '#/active-learning';
    ok(await until(() => /não criá-los/.test(main())) && !$('a[href="#/active-learning?new=1"]') && /em revisão humana/.test($('table').textContent), 'leitora: vê os ciclos, sem botão para criar', main().slice(0, 300));
    location.hash = '#/active-learning?cycle=' + uuid;
    ok(await until(() => $('.al-card')) && !$('[data-a="close"]') && !$('[data-a="ev"]'), 'leitora: vê o ciclo sem acções');
  } catch (e) { R.push({ok: false, name: 'excepção no teste', detail: String(e && e.stack || e)}); }
  finish();
})();
