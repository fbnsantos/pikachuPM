// Testes da interface: Teacher–Student sobre o backend real (SQLite). O teste faz de servidores (test_tr): diz o estado das tarefas e grava os resultados.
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
  const go = async h => { location.hash = '#/overview'; await until(() => !/Teacher–Student/.test($('#aiimgMain h4')?.textContent || '')); location.hash = h; };
  const err = () => $('#tsMsg')?.textContent || '';
  try {
    await until(() => window.AIIMG && window.AIIMG.modules && window.AIIMG.ctxInfo !== undefined);
    const A = window.AIIMG;
    window.__uid = 4;   // marta: investigadora
    let vid = null, o = null;
    for (const v of [1, 2, 3]) { const x = await A.api('tr_options', null, {version_id: v}).catch(() => null); if (x && x.classes && x.classes.length && x.images.train.total > 6) { vid = v; o = x; break; } }
    await A.ctxFollow({project_id: 1, dataset_id: 1, version_id: vid});
    await srv({publish: vid, plugins: ['pkmedia.prepare', 'pkactive.pseudo', 'pkgrounding.batch', 'pkyolo.train', 'pkyolo.export', 'pkedge.measure']});
    for (const [p, m] of [['pkyolo', 'yolo11n'], ['pkrtdetr', 'rtdetr-r50vd']]) await srv({model: await (await fetch(`assets/aiimage/packages/${p}/models/${m}.json`)).json()});
    const docs = await A.api('ex_query', null, {version_id: vid, limit: 500}), by = s => docs.items.filter(i => i.split === s).map(i => i.sha256), cls = o.classes[0].id, cname = o.classes[0].name;
    const tr = by('train').slice(0, 4), va = by('val').slice(0, 2), te = [];
    window.__uid = 5;
    for (const s of [...tr, ...va, ...te]) await A.api('an_put', {dataset_id: 1, document: {format: 'pk-aiimage-annotation', schema_version: '1.0', image: {sha256: s, width: 6000, height: 4000}, annotations: [{id: 'trui-' + s.slice(0, 8), image: s, type: 'bbox', class: {id: cls}, origin: 'human', bbox: {x: 100, y: 100, w: 3000, h: 2000}}]}}).catch(e => ok(false, 'anotar', e.message));
    await A.api('cov_set', {dataset_id: 1, images: [...tr, ...va], coverage: {status: 'complete'}});
    window.__uid = 4;

    await go('#/teacher-student');
    ok(await until(() => $('a[href="#/teacher-student?new=1"]')), 'lista vazia com o botão de criar', main().slice(0, 300));
    ok(/Pseudo-labels/.test(main()) && /Knowledge distillation/.test(main()) && /Não cria anotações/.test(main()), 'as duas técnicas explicadas em separado');
    await go('#/teacher-student?new=1');
    const f = await until(() => $('#tsF'));
    ok(f && /Grounding DINO/.test(f.textContent) && /SAM 3/.test(f.textContent), 'professores disponíveis', main().slice(0, 400));
    f.querySelectorAll('[data-cl]').forEach(x => { if (x.checked !== (+x.dataset.cl === cls)) x.click(); });
    const create = () => f.querySelector('[data-a="create"]').click();
    create(); ok(await until(() => /um professor/.test(err())), 'exige um professor', err());
    const gd = [...f.querySelectorAll('[data-t]')].find(x => /Grounding DINO/.test(x.textContent));
    gd.querySelector('[data-tc]').click();
    ok(!gd.querySelector('[data-tb]').hidden && [...gd.querySelectorAll('[data-tp]')].filter(x => !x.closest('.col-6').hidden).length === 1, 'só pede frases para as classes escolhidas');
    create(); ok(await until(() => /uma frase/.test(err())), 'exige uma frase', err());
    gd.querySelector(`[data-tp="${cls}"]`).value = 'leaf';
    create(); ok(await until(() => /licenças/.test(err())), 'exige confirmar as licenças', err());
    f.lic.checked = true;
    f.mode.value = 'precision'; f.mode.dispatchEvent(new Event('change', {bubbles: true}));
    ok(!f.querySelector('[data-m="precision"]').hidden && f.querySelector('[data-m="fixed"]').hidden, 'a precisão pedida substitui a confiança fixa');
    f.mode.value = 'fixed'; f.mode.dispatchEvent(new Event('change', {bubbles: true}));
    f.name.value = 'Folhas <img src=x>';
    create();
    ok(await until(() => /study=/.test(location.hash) && $('#aiimgMain h5')), 'estudo criado', err());
    const uuid = new URLSearchParams(location.hash.split('?')[1]).get('study'), page = '#/teacher-student?study=' + uuid;
    ok(!$('#aiimgMain h5 img') && /<img src=x>/.test($('#aiimgMain h5').textContent), 'nome mostrado sem HTML');
    let rf = await until(() => $('#tsRF [data-tp]') && $('#tsRF'));
    ok(rf && [...rf.querySelectorAll('[data-tp]')].some(x => x.value === 'leaf'), 'o ciclo novo parte dos professores do estudo', main().slice(0, 500));
    rf.querySelector('[data-a="round"]').click();
    ok(await until(() => /professores a prever/.test(main()) && $('[data-a="cancel"]')), 'ciclo lançado', err() || main().slice(0, 500));
    let d = await A.api('ts_get', null, {uuid}), r = d.rounds[0];
    // cancelar pede confirmação
    $('[data-a="cancel"]').click(); ok(await until(() => /Confirmar/.test($('[data-a="cancel"]').textContent)), 'cancelar pede confirmação');
    $('[data-a="cancel"]').click(); ok(await until(() => /cancelado/.test(main()) && !$('[data-a="cancel"]')), 'ciclo cancelado', main().slice(0, 400));
    if (!$('[data-o="new"]').open) $('[data-o="new"] summary').click();
    (await until(() => $('#tsRF [data-a="round"]'))).click();
    ok(await until(() => /Ciclo 2/.test(main())), 'segundo ciclo', err());
    // o Grounding DINO termina; a junção corre
    const live = async () => (d = await A.api('ts_get', null, {uuid})).rounds[0];
    r = await live();
    const all = {}; for (const j of [r.teachers[0].job, r.teachers[0].batch, r.task_id].filter(Boolean)) all[j] = {status: 'completed', run_id: 'g1'};
    ok(Object.keys(all).length, 'a tarefa do professor é conhecida', JSON.stringify(r).slice(0, 500));
    await srv({jobs: all});
    r = await live(); ok(r.status === 'fusing' && r.job_uuid, 'terminado o professor, junta as previsões', JSON.stringify([r.status, r.error, r.job_uuid]));
    const pr = `teacher/${r.uuid}/pseudo/`, spec = JSON.parse((await srv({read: pr + 'request/spec.json'})).text), its = (await srv({read: pr + 'request/items.jsonl'})).text.trim().split('\n').map(x => JSON.parse(x).sha256);
    const lab = (c, s) => ({class: cls, box: [1000, 800, 2600, 2400], conf: c, by: [0], source: 'pseudo', state: s}), row = {images: 2, gt: 4, tp: 3, fp: 1, fn: 1, ap50: .8, ap: .5, precision: .75, recall: .75, f1: .75};
    const L = its.map((s, i) => JSON.stringify({sha256: s, size: [6000, 4000], score: i, labels: i < 5 ? [lab(.8, 'accept')] : i < 8 ? [lab(.45, 'doubt')] : []})).join('\n');
    await srv({jobs: {[r.job_uuid]: {status: 'completed', run_id: 'f1'}}, files: {[pr + 'f1/labels.jsonl']: L, [pr + 'f1/result.json']: JSON.stringify({format: 'pkteacher-pseudo/1', round: r.uuid, truth_sha: spec.truth_sha, teachers: [{metrics: {conf: .4, total: row, classes: {[cls]: row}}, detections: 8, missing: 0}], consensus: null, pairs: [], classes: {[cls]: {threshold: .6, precision: .9}}})}});
    await go(page);
    ok(await until(() => $('[data-n="auto"] b')?.textContent === '5' && $('[data-n="review"] b').textContent === '3'), 'aceites e duvidosas contadas', main().slice(0, 600));
    ok(/50,0 %/.test($(`[data-o="t${r.uuid}"]`).textContent) && /O teste não se usa/.test($(`[data-o="t${r.uuid}"]`).textContent), 'professores medidos na validação', $(`[data-o="t${r.uuid}"]`).textContent);
    $('[data-n="review"] [data-a="items"]').click();
    const it = await until(() => $$('[data-items] svg').length === 3 && $('[data-items] a'));
    ok(it && it.getAttribute('href').includes('version=' + vid + '&sha=') && $$('[data-items] rect[stroke-dasharray]').length === 3, 'imagens duvidosas com as caixas e ligação ao Annotation Studio', it?.outerHTML.slice(0, 300));
    $('[data-a="review"]').click();
    const go1 = await until(() => $('.modal [data-go]'));
    ok($('.modal [data-st="review"]').checked && !$('.modal [data-st="auto"]').checked, 'por omissão, revê só as duvidosas');
    go1.click();
    ok(await until(() => /3 imagens e 3 propostas/.test($('.modal').textContent)), 'tarefa de revisão criada', $('.modal')?.textContent);
    A.closeModal();
    // treinar o estudante com pseudo-labels
    await go(page);
    const tf = await until(() => $('#tsKD details') && $('#tsTF'));
    $('[data-o="train"]').open = true;
    ok(/Grounding DINO/.test($('#tsKD').textContent) && !$('#tsKT option[value*="grounding"]'), 'o Grounding DINO não serve para destilar, e diz porquê', $('#tsKD')?.textContent);
    ok(tf && tf.round.selectedOptions[0].textContent.includes('5 imagens') && tf.student.value.startsWith('yolo|'), 'propõe os pseudo-labels aceites', tf?.textContent.slice(0, 300));
    tf.querySelector('[data-a="train"]').click(); ok(await until(() => /licença/.test(err())), 'exige aceitar a licença', err());
    tf.lic.checked = true; tf.name.value = 'Leve'; tf.querySelector('[data-p="epochs"]').value = '4';
    tf.querySelector('[data-a="train"]').click();
    ok(await until(() => $('#tsTr') && /5 com pseudo-labels \(ciclo 2\)/.test($('#tsTr').textContent)), 'estudante a treinar com a origem das anotações à vista', err() || main().slice(-600));
    d = await A.api('ts_get', null, {uuid});
    const T = d.trainings[0].uuid;
    const trainDone = async (t, ap) => {
      const x = await A.api('tr_get', null, {uuid: t}), info = await srv({uuid: t}), files = {'model.pt': 'modelo ' + t, 'classes.json': '[]'}, base = `training/${t}/runb/out/`, fl = [];
      for (const [n, q] of Object.entries(files)) fl.push({name: n, sha256: await hex(q), size: q.length});
      await srv({jobs: {[x.jobs[0].job_uuid]: {status: 'completed', run_id: 'runb'}}, files: Object.assign(Object.fromEntries(Object.entries(files).map(([n, q]) => [base + 'model/' + n, q])), {
        [base + 'metrics.jsonl']: JSON.stringify({epoch: 1, map50: .8, map: .4, train_loss: 1}), [base + 'result.json']: JSON.stringify({format: 'pktrain-result/1', request_sha: info.request_sha, files: fl, best: {map50: .8, map: .4}, best_epoch: 1, epochs: 1, seconds: 7, package: {name: 'pkyolo', version: '1.1.0'}, environment: {}})})});
      for (const k of ['val', 'test']) {
        const j = (await A.api('tr_get', null, {uuid: t})).jobs.filter(y => y.kind === k).pop();
        if (!j) continue;
        const w = Object.assign({}, row, {ap});
        await srv({files: {[`training/${t}/eval-${k}/e${k}/metrics.json`]: JSON.stringify({format: 'pktrain-eval/1', truth_sha: info.truth[k].sha256, images: 2, conf: .37, conf_from: k === 'val' ? 'best_f1' : 'given', ms_per_image: 12, total: w, classes: {[cls]: w}})}, jobs: {[j.job_uuid]: {status: 'completed', run_id: 'e' + k}}});
      }
      return (await A.api('tr_get', null, {uuid: t})).training.status;
    };
    ok(await trainDone(T, .5) === 'done', 'treino terminado');
    await go('#/training?run=' + T);
    ok(await until(() => /com pseudo-labels/.test(main())), 'o Training mostra a origem das anotações', main().slice(0, 600));
    await go(page);
    ok(await until(() => $('#tsKT') && /Leve/.test($('#tsKT').textContent)), 'o estudante treinado já pode ser professor na destilação', $('#tsKD')?.textContent);

    // exportar, medir e comparar
    await go('#/teacher-student?edge=1');
    const xf = await until(() => $(`[data-xf="${T}"]`));
    ok(xf && /NCNN/.test(xf.textContent), 'variantes para exportar', main().slice(0, 400));
    $(`[data-o="x${T}"]`).open = true;
    xf.querySelector('[data-a="export"]').click();
    ok(await until(() => $('[data-e]') && /a decorrer/.test($('[data-e]').textContent)), 'exportação lançada', err());
    let ex = (await A.api('ts_exports', null, {version_id: vid})).models.find(m => m.uuid === T).exports[0];
    const H = 'd'.repeat(64), V = (id, size, common) => ({id, files: [{name: 'model.onnx', sha256: H, size}, {name: 'edge.json', sha256: H, size: 10}], zip: {name: id + '.zip', sha256: H, size}, parity: {images: 8, reference: 40, variant: 40, common, iou: .97}});
    await srv({jobs: {[ex.job_uuid]: {status: 'completed', run_id: 'x1'}}, files: {[`exports/${ex.uuid}/x1/export.json`]: JSON.stringify({format: 'pktrain-export/1', request_sha: await hex((await srv({read: `exports/${ex.uuid}/request/spec.json`})).text), variants: [V('onnx', 10485760, 40), V('onnx-int8', 3145728, 37)], package: {version: '1.1.0'}, environment: {}})}});
    await go('#/teacher-student?edge=1');
    const q8 = await until(() => $('tr[data-v="onnx-int8"]'));
    ok(q8 && /3,0 MB/.test(q8.textContent) && /37 de 40/.test(q8.textContent) && q8.querySelector('a[href*="ts_download"]'), 'dimensão, fidelidade ao original e transferência', main().slice(0, 700));
    const measure = async (v, p50, ap, rss, uu) => {
      await A.api('ts_measure', {uuid: uu, variant: v, server_id: 6, full: true});
      const m = (await A.api('ts_exports', null, {version_id: vid})).models.flatMap(x => x.exports).find(x => x.uuid === uu).measures.filter(x => x.status === 'running').pop(), b = `exports/${uu}/measures/${m.uuid}/`;
      const sp = JSON.parse((await srv({read: b + 'request/spec.json'})).text), w = Object.assign({}, row, {ap});
      await srv({jobs: {[m.uuid]: {status: 'completed', run_id: 'm1', server: 'pi-vinha'}}, files: {[b + 'm1/measure.json']: JSON.stringify({format: 'pkedge-measure/1', run: m.uuid, variant: v, truth_sha: sp.truth_sha, images: 2, threads: 4, engine: 'ONNX Runtime 1.32', load_ms: 120, ms: {p50, p95: p50 * 1.2, mean: p50, pre: 3, infer: p50 - 5, post: 2}, rss_peak_mb: rss, rss_model_mb: 80, device: {model: 'Raspberry Pi 5', arch: 'aarch64', cores: 4, mem_mb: 8000, governor: 'ondemand'}, temperature: {start: 45, end: 61}, metrics: {conf: .37, total: w, classes: {[cls]: w}}})}});
    };
    $('tr[data-v="onnx"] [data-a="measure"]').click();
    ok(await until(() => $('.modal #tsMd option')), 'escolhe o dispositivo onde medir');
    A.closeModal();
    await measure('onnx', 180, .5, 420, ex.uuid); await measure('onnx-int8', 95, .47, 260, ex.uuid);
    await go('#/teacher-student?edge=1');
    ok(await until(() => $$('#tsSc [data-pt]').length === 2 && /Raspberry Pi 5/.test($('#tsG').textContent)), 'gráfico com os estudantes medidos no mesmo dispositivo', main().slice(0, 600));
    ok(/ONNX a/.test($('#tsBest').textContent) || /50,0 %/.test($('#tsBest').textContent), 'sem limites, propõe o mais preciso', $('#tsBest').textContent);
    $('#tsl_ms').value = '100'; $('#tsl_ms').dispatchEvent(new Event('change', {bubbles: true}));
    ok(await until(() => /47,0 %/.test($('#tsBest').textContent) && /95,0 ms/.test($('#tsBest').textContent)), 'com um limite de latência, propõe a variante INT8', $('#tsBest').textContent);
    $('#tsl_ms').value = '10'; $('#tsl_ms').dispatchEvent(new Event('change', {bubbles: true}));
    ok(await until(() => /Nenhum estudante/.test($('#tsBest').textContent)), 'limites impossíveis: diz que nenhum serve');
    $('[data-pt="0"]').dispatchEvent(new FocusEvent('focusin', {bubbles: true}));
    ok(!$('#tsSc [data-tip]').hidden && /MB de RAM/.test($('#tsSc [data-tip]').textContent), 'detalhe do ponto ao passar ou focar');
    ok(/−3,0 p\.p\./.test($('#tsCmp').textContent), 'perda face ao modelo original', $('#tsCmp').textContent);
    ok(document.documentElement.scrollWidth <= window.innerWidth + 1, 'sem deslocação horizontal da página');
    window.__tsPage = page;
    window.__uid = 6;
    await go(page);
    ok(await until(() => $('#aiimgMain h5')) && !$('[data-a="round"]') && !$('[data-a="train"]') && !$('[data-a="close"]'), 'quem só vê não tem botões', main().slice(0, 300));
    window.__uid = 4;
  } catch (e) { ok(false, 'o teste acabou sem erros', e.stack || String(e)); }
  finish();
})();
