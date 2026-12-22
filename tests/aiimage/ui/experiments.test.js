// Testes da interface: Experiments sobre o backend real (SQLite). O teste faz de servidor (test_tr, test_al_result): diz o estado das tarefas e grava os resultados.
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
  const $ = s => document.querySelector(s), $$ = s => [...document.querySelectorAll(s)], main = () => $('#aiimgMain').textContent, srv = b => window.AIIMG.api('test_tr', b);
  const hex = async t => [...new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(t)))].map(b => b.toString(16).padStart(2, '0')).join('');
  const nav = async h => { location.hash = '#/overview'; await sleep(150); location.hash = h; };
  const change = (e, v) => { e.value = v; e.dispatchEvent(new Event('change', {bubbles: true})); };
  try {
    await until(() => window.AIIMG && window.AIIMG.modules && window.AIIMG.ctxInfo !== undefined);
    const A = window.AIIMG;
    window.__uid = 4;   // marta: investigadora
    let vid = null, o = null;
    for (const v of [1, 2, 3]) { const x = await A.api('tr_options', null, {version_id: v}).catch(() => null); if (x && x.classes && x.classes.length && x.images.train.total > 6) { vid = v; o = x; break; } }
    await A.ctxFollow({project_id: 1, dataset_id: 1, version_id: vid});
    if (o.status !== 'published') await srv({publish: vid});
    await nav('#/experiments');
    ok(await until(() => /Ainda não há experiências/.test(main())) && $('#xpCmp').disabled, 'sem experiências: diz por onde começar', main().slice(0, 300));
    // dois treinos concluídos, com avaliação
    const docs = await A.api('ex_query', null, {version_id: vid, limit: 500}), by = s => docs.items.filter(i => i.split === s).map(i => i.sha256), c1 = o.classes[0], c2 = o.classes[1];
    const tr = by('train').slice(0, 4), va = by('val').slice(0, 3), te = by('test').slice(0, 2), box = {x: 100, y: 100, w: 900, h: 700};
    window.__uid = 5;
    for (const s of [...tr, ...va, ...te]) await A.api('an_put', {dataset_id: 1, document: {format: 'pk-aiimage-annotation', schema_version: '1.0', image: {sha256: s, width: 6000, height: 4000}, annotations: [c1, c2].map((c, i) => ({id: `x${i}-` + s.slice(0, 8), image: s, type: 'bbox', class: {id: c.id}, origin: 'human', bbox: Object.assign({}, box, {x: 100 + 2000 * i})}))}});
    window.__uid = 4;
    await srv({model: await (await fetch('assets/aiimage/packages/pkyolo/models/yolo11n.json')).json()});
    const row = (f, x) => Object.assign({gt: 3, tp: 2, fp: 1, fn: 1, ap50: f, ap: f / 2, precision: f, recall: f, f1: f}, x);
    async function train(name, epochs, q) {
      const {uuid} = await A.api('tr_create', {version_id: vid, framework: 'yolo', base: {id: 'yolo11n', version: '1.0'}, params: {epochs, seed: 3}, classes: [c1.id, c2.id], accept_license: true, assume_complete: true, name});
      const info = await srv({uuid}), b = `training/${uuid}/runb/out/`, F = {'model.pt': 'modelo ' + name, 'classes.json': '[]'}, fl = [];
      for (const [n, t] of Object.entries(F)) fl.push({name: n, sha256: await hex(t), size: new TextEncoder().encode(t).length});
      const job = async k => (await A.api('tr_get', null, {uuid})).jobs.filter(j => j.kind === k).pop().job_uuid;
      await srv({jobs: {[await job('train')]: {status: 'completed', run_id: 'runb'}}, files: Object.assign(Object.fromEntries(Object.entries(F).map(([n, t]) => [b + 'model/' + n, t])), {
        [b + 'metrics.jsonl']: Array.from({length: epochs}, (_, i) => JSON.stringify({epoch: i + 1, map50: q * (i + 1) / epochs, map: q * (i + 1) / epochs / 2, train_loss: 2 / (i + 1), val_loss: 2.4 / (i + 1)})).join('\n'),
        [b + 'result.json']: JSON.stringify({format: 'pktrain-result/1', request_sha: info.request_sha, files: fl, best: {map50: q, map: q / 2}, best_epoch: epochs, epochs, resumed_from: null, seconds: 700, peak_vram_mb: 5000, package: {name: 'pkyolo', version: '1.0.0', code_sha256: 'e'.repeat(64)}, environment: {ultralytics: '8.4', gpu: 'RTX', code_sha256: 'e'.repeat(64)}})})});
      for (const k of ['val', 'test']) await srv({jobs: {[await job(k)]: {status: 'completed', run_id: 'e' + k}}, files: {[`training/${uuid}/eval-${k}/e${k}/metrics.json`]: JSON.stringify({format: 'pktrain-eval/1', truth_sha: info.truth[k].sha256, images: 3, conf: .37, conf_from: k === 'val' ? 'best_f1' : 'given', ms_per_image: 12, peak_vram_mb: 900, total: row(q), classes: {[c1.id]: row(q, {images: 3}), [c2.id]: row(q, {images: 3})}})}});
      await A.api('tr_get', null, {uuid});
      return uuid;
    }
    const u1 = await train('Base <img src=x>', 3, .6), u2 = await train('=Longo', 5, .8);
    await nav('#/experiments');
    const tr1 = await until(() => $(`tr[data-ref="tr:${u1}"]`));
    ok(tr1 && /60,0 %/.test(tr1.textContent) && /12 ms/.test(tr1.textContent) && /900,0 MB/.test(tr1.textContent) && !tr1.querySelector('img'), 'lista com qualidade, latência e memória; nomes sem HTML', tr1?.textContent);
    $('th[data-s="f1"]').click();
    ok($('#xpRows tbody tr').dataset.ref === 'tr:' + u2 && $('th[data-s="f1"]').getAttribute('aria-sort') === 'descending', 'ordenar por F1');
    $('#xpQ').value = 'epochs=3'; $('#xpQ').dispatchEvent(new Event('input', {bubbles: true}));
    ok(await until(() => $$('#xpRows tbody tr').length === 1 && $(`tr[data-ref="tr:${u1}"]`)), 'pesquisa por hiperparâmetro', main().slice(0, 300));
    $('#xpQ').value = ''; $('#xpQ').dispatchEvent(new Event('input', {bubbles: true}));
    await until(() => $$('#xpRows tbody tr').length === 2);
    $$('[data-pick]').forEach(x => x.click());
    ok(/Comparar 2/.test($('#xpCmp').textContent) && !$('#xpCmp').disabled, 'escolher para comparar');

    // detalhe e análise
    window.__uid = 6;
    await nav('#/experiments?ref=tr:' + u1);
    ok(await until(() => $('#xpM')) && !$('[data-a="analyze"]') && /permissão para executar/.test(main()), 'quem só vê consulta, mas não lança a análise');
    window.__uid = 4;
    await nav('#/experiments?ref=tr:' + u1);
    const bt = await until(() => $('[data-a="analyze"]'));
    ok(bt && $$('[data-ch]').length === 2 && !$('h5 img') && /pkyolo 1\.0\.0/.test($('#xpOr').textContent) && $$('#xpOr .bi-check-circle-fill').length === 3, 'métricas, evolução e origem verificada', $('#xpOr')?.textContent);
    bt.click();
    ok(await until(() => /A analisar os erros/.test(main())), 'análise em curso', main().slice(0, 400));
    const g = await A.api('xp_get', null, {ref: 'tr:' + u1}), info = await srv({uuid: u1}), T = (x) => Object.assign(row(.6), {iou: .82, count_mae: .5, count_bias: -.5, count_exact: .5, images: 3}, x);
    const files = {};
    for (const k of ['val', 'test']) { const a = g.experiment.analyses[k].uuid;
      files[`experiments/${a}/ra/analysis.json`] = JSON.stringify({format: 'pkexperiment-analysis/1', analysis: a, truth_sha: info.truth[k].sha256, split: k, images: 3, missing: 0, conf: .37, conf_from: 'given', total: T(), classes: {[c1.id]: T(), [c2.id]: T()}, confusion: {ids: [c1.id, c2.id], m: k === 'val' ? [[2, 1, 0], [0, 2, 1], [1, 0, 0]] : [[2, 0, 0], [0, 2, 0], [0, 0, 0]]}, types: {fp: {class: 1, background: 1}, fn: {class: 1, missed: 1}, hard: {weak: 1}}, items_total: 3});
      if (k === 'val') files[`experiments/${a}/ra/items.jsonl`] = [[va[0], [{k: 'fn', t: 'missed', c: c2.id, b: [2100, 100, 3000, 800]}]], [va[1], [{k: 'fp', t: 'class', c: c2.id, o: c1.id, b: [100, 100, 1000, 800], s: .8}, {k: 'fn', t: 'class', c: c1.id, o: c2.id, b: [100, 100, 1000, 800], s: .8}]], [va[2], [{k: 'hard', t: 'weak', c: c1.id, b: [100, 100, 1000, 800], s: .4}]], [te[0], [{k: 'fn', t: 'missed', c: c1.id, b: [1, 1, 9, 9]}]]].map(([s, e], i) => JSON.stringify({sha256: s, score: 5 - i, gt: 2, pred: 2, fp: 0, fn: 0, hard: 0, errors: e})).join('\n'); }
    await A.api('test_al_result', {files});
    await srv({jobs: Object.fromEntries(['val', 'test'].map(k => [g.experiment.analyses[k].uuid, {status: 'completed', run_id: 'ra'}]))});
    await nav('#/experiments?ref=tr:' + u1);
    ok(await until(() => $$('.xp-card').length === 3), 'exemplos da validação, sem a imagem do teste que o servidor devolveu', $('#xpEx')?.textContent.slice(0, 400));
    ok(!$(`.xp-card[data-sha="${te[0]}"]`) && $$('.xp-card svg rect').length >= 8, 'sítios assinalados na imagem');
    const cm = $('#xpCm');
    ok($$('#xpCm tbody tr').length === 3 && /não visto/.test(cm.textContent) && /67 %/.test(cm.textContent) && /0,82/.test($('#xpM').textContent) && /−0,50/.test($('#xpM').textContent), 'matriz de confusão, IoU e contagem', cm.textContent);
    change($('[data-split]'), 'test');
    ok(/100 %/.test($('#xpCm').textContent) && !/67 %/.test($('#xpCm').textContent), 'matriz do teste');
    $('[data-a="kind"][data-k="fp"]').click();
    ok(await until(() => $$('.xp-card').length === 1 && /o modelo diz|O modelo diz/.test($('.xp-card').textContent)) && $('[data-a="kind"][data-k="fp"]').classList.contains('active'), 'só falsos positivos', $('#xpEx').textContent.slice(0, 300));
    $('[data-a="kind"][data-k=""]').click();
    await until(() => $$('.xp-card').length === 3);
    $(`[data-img="${va[1]}"]`).click();
    ok(await until(() => /1 escolhidas/.test($('#xpEx').textContent)), 'escolher imagens');
    const lk = $$('#xpEx a').find(a => /Data Explorer/.test(a.textContent)).getAttribute('href');
    $('[data-a="send"][data-k="annotate"]')?.click();
    const go = await until(() => $('#xpMsg a[href^="#/annotation?selection="]'));
    ok(go && /1 imagens/.test($('#xpMsg').textContent), 'selecção enviada para anotar', $('#xpMsg')?.textContent);
    go.click();
    ok(await until(() => /discordam/.test(($('[data-errors]') || {}).textContent || '')), 'o Annotation Studio abre a selecção e mostra os erros do modelo', main().slice(0, 300));
    location.hash = lk;
    ok(await until(() => /^\s*1\s*imagens/.test(main().slice(main().search(/\d+\s+imagens \(filtradas\)/)))), 'o Data Explorer abre com as mesmas imagens', main().slice(0, 400));
    location.hash = '#/explorer?version=' + vid + '&f=' + encodeURIComponent(JSON.stringify({errors: {analysis: g.experiment.analyses.val.uuid, kind: 'fn'}}));
    ok(await until(() => /objectos falhados do modelo/.test(main()) && /2\s+imagens/.test(main())), 'o Data Explorer filtra por tipo de erro', main().slice(0, 400));

    // comparação
    await nav(`#/experiments?compare=tr:${u1},tr:${u2}`);
    ok(await until(() => $('#xpCt') && $$('[data-ch]').length === 3), 'comparação com três gráficos de evolução', main().slice(0, 300));
    ok(/80,0 %/.test($('#xpCt tbody tr').textContent) && $('#xpCt tbody tr .bi-star-fill') && /epochs/.test($('#xpHy').textContent) && !/imgsz/.test($('#xpHy').textContent), 'melhor valor assinalado; hiperparâmetros diferentes', $('#xpHy').textContent);
    $('#xpDf').click();
    ok(/imgsz/.test($('#xpHy').textContent), 'ver todos os hiperparâmetros');
    ok(/teste torna-os optimistas/.test(main()) && $$('.xp-cm').length === 1 && /Por analisar/.test(main()), 'avisos e matrizes lado a lado');
    const ch = $('[data-ch="0"]'), q = ch.querySelector('svg').getBoundingClientRect();
    ch.querySelector('svg').dispatchEvent(new MouseEvent('mousemove', {bubbles: true, clientX: q.left + q.width * .2, clientY: q.top + 20}));
    ok(!ch.querySelector('[data-tip]').hidden && ch.querySelectorAll('[data-tip] b').length === 2 && !ch.querySelector('[data-tip] img'), 'os dois valores da época ao passar o rato', ch.querySelector('[data-tip]').textContent);
    let blob = null; const cu = URL.createObjectURL; URL.createObjectURL = b => { blob = b; return cu.call(URL, b); };
    const clk = HTMLAnchorElement.prototype.click; HTMLAnchorElement.prototype.click = function () { if (!this.download) clk.call(this); };
    $('[data-a="csv"]').click();
    HTMLAnchorElement.prototype.click = clk; URL.createObjectURL = cu;
    const cs = blob ? await blob.text() : '';
    ok(/val\.f1,0\.6,0\.8/.test(cs) && /'=Longo/.test(cs) && /epochs,3,5/.test(cs), 'CSV com métricas e hiperparâmetros; um nome não vira fórmula', cs.slice(0, 300));
    ok(document.documentElement.scrollWidth <= window.innerWidth + 1, 'sem deslocação horizontal da página');
  } catch (e) { ok(false, 'o teste acabou sem erros', e.stack || String(e)); }
  finish();
})();
