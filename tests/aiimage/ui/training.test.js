// Testes da interface: Training sobre o backend real (SQLite). O teste faz de servidor de treino (test_tr): diz o estado das tarefas e grava os resultados.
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
  const $ = s => document.querySelector(s), main = () => $('#aiimgMain').textContent, srv = b => window.AIIMG.api('test_tr', b);
  const hex = async t => [...new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(t)))].map(b => b.toString(16).padStart(2, '0')).join('');
  const again = async () => { const h = location.hash; location.hash = '#/training'; await until(() => /Treina um detector/.test(main())); location.hash = h; };
  try {
    await until(() => window.AIIMG && window.AIIMG.modules && window.AIIMG.ctxInfo !== undefined);
    const A = window.AIIMG;
    window.__uid = 4;   // marta: investigadora
    let vid = null, o = null;
    for (const v of [1, 2, 3]) { const x = await A.api('tr_options', null, {version_id: v}).catch(() => null); if (x && x.classes && x.classes.length && x.images.train.total > 6) { vid = v; o = x; break; } }
    ok(vid, 'versão com classes e imagens de treino', JSON.stringify(o).slice(0, 300));
    await A.ctxFollow({project_id: 1, dataset_id: 1, version_id: vid});
    if (o.status !== 'published') {
      location.hash = '#/training';
      ok(await until(() => /publica-a em/.test(main())) && !$('a[href="#/training?new=1"]'), 'versão em trabalho: diz que é preciso publicar', main().slice(0, 300));
      await srv({publish: vid});
    }
    const docs = await A.api('ex_query', null, {version_id: vid, limit: 500}), by = s => docs.items.filter(i => i.split === s).map(i => i.sha256), cls = o.classes[0].id;
    let tr = by('train').slice(0, 4), va = by('val').slice(0, 2), te = by('test').slice(0, 2);
    window.__uid = 5;
    for (const s of [...tr, ...va, ...te]) await A.api('an_put', {dataset_id: 1, document: {format: 'pk-aiimage-annotation', schema_version: '1.0', image: {sha256: s, width: 6000, height: 4000}, annotations: [{id: 'trui-' + s.slice(0, 8), image: s, type: 'bbox', class: {id: cls}, origin: 'human', bbox: {x: 100, y: 100, w: 3000, h: 2000}}]}}).catch(e => ok(false, 'anotar', e.message));
    window.__uid = 4;
    location.hash = '#/overview'; await sleep(200);
    location.hash = '#/training?new=1';
    let f = await until(() => $('#trF'));
    ok(f && /Ainda não há um modelo base/.test(f.textContent) && f.framework.length === 4, 'sem modelo base aprovado, explica como o obter', main().slice(0, 300));
    ok(/AGPL-3\.0/.test(f.textContent) && /Apache-2\.0/.test(f.textContent), 'licenças à vista ao escolher');
    for (const [p, m] of [['pkyolo', 'yolo11n'], ['pkrtdetr', 'rtdetr-r50vd'], ['pkrtdetr', 'efficientdet-lite0'], ['pklibre', 'picodet-s']]) await srv({model: await (await fetch(`assets/aiimage/packages/${p}/models/${m}.json`)).json()});
    await again();
    f = await until(() => $('#trF [name="base"]') && $('#trF'));
    ok(f && f.querySelector('[data-p="mosaic"]') && !f.querySelector('[data-p="backbone_lr"]'), 'hiperparâmetros do YOLO');
    f.querySelector('[value="rtdetr"]').click();
    ok(f.querySelector('[data-p="backbone_lr"]') && !f.querySelector('[data-p="mosaic"]') && /Apache/.test($('#trLic').textContent) && f.querySelector('[data-p="epochs"]').value === '72', 'mudar para RT-DETR muda hiperparâmetros e licença');
    { const z = () => f.querySelector('[data-p="imgsz"]').value, b = f.base; b.value = [...b.options].findIndex(x => /EfficientDet/.test(x.textContent)); b.dispatchEvent(new Event('change', {bubbles: true}));
      ok(z() === '320', 'o tamanho da imagem acompanha o modelo base', z());
      f.querySelector('[value="libre"]').click();
      ok(z() === '320' && /MIT/.test($('#trLic').textContent) && /Apache-2\.0/.test(f.base.textContent), 'LibreYOLO: tamanho do modelo e licença dos pesos à vista', f.base.textContent);
      f.querySelector('[value="h2detr"]').click();
      ok(/NÃO COMERCIAL/.test(f.textContent) && /NonCommercial/.test($('#trLic').textContent), 'H2-DETR: aviso de uso não comercial'); }
    f.querySelector('[value="yolo"]').click();
    f.querySelectorAll('[data-cl]').forEach(x => { if (x.checked !== (+x.dataset.cl === cls)) x.click(); });
    const go = () => f.querySelector('[data-a="create"]').click(), err = () => ($('#trMsg') || {}).textContent || '';
    go(); ok(await until(() => /licença/.test(err())), 'exige aceitar a licença', err());
    f.license.checked = true;
    f.querySelector('[data-p="epochs"]').value = '0';
    go(); ok(await until(() => /Épocas: valor fora dos limites/.test(err())), 'valor fora dos limites, com o nome do campo', err());
    f.querySelector('[data-p="epochs"]').value = '4'; f.querySelector('[data-p="checkpoint_every"]').value = '2';
    await sleep(600);
    if (f.assume) { const v0 = +$('[data-im="train"] b').textContent; f.assume.click(); ok(+$('[data-im="train"] b').textContent > v0, 'declarar completas aumenta as imagens utilizáveis', v0); }
    else ok(false, 'opção «anotadas estão completas»', $('#trImg').textContent);
    f.name.value = 'Treino <img src=x>';
    go();
    ok(await until(() => /run=/.test(location.hash)), 'treino criado', err());
    const uuid = new URLSearchParams(location.hash.split('?')[1]).get('run');
    ok(await until(() => $('#trLive') && /à espera de um servidor/.test(main())), 'em fila, à espera de GPU', main().slice(0, 400));
    ok(!$('#aiimgMain h5 img') && /<img src=x>/.test($('#aiimgMain h5').textContent), 'nome mostrado sem HTML');
    let d = await A.api('tr_get', null, {uuid});
    const j = d.jobs[0].job_uuid;
    for (const e of [1, 2]) { await srv({jobs: {[j]: {status: 'running', server: 'gpu-lab-01', progress: {pct: 25 * e, msg: `época ${e} de 4`, eta: 600, metrics: {epoch: e, map50: .2 * e, map: .1 * e, train_loss: 2 / e, val_loss: 2.2 / e, lr: .01}}}}}); await A.api('tr_get', null, {uuid}); }
    await again();
    ok(await until(() => document.querySelectorAll('[data-ch]').length === 2) && /faltam cerca de 10 min/.test(main()), 'dois gráficos (qualidade e perda) e o tempo que falta', main().slice(0, 500));
    const ch = $('[data-ch="0"]'), q = ch.querySelector('svg').getBoundingClientRect();
    ch.querySelector('svg').dispatchEvent(new MouseEvent('mousemove', {bubbles: true, clientX: q.right - 12, clientY: q.top + 20}));
    ok(!ch.querySelector('[data-tip]').hidden && /Época 2/.test(ch.querySelector('[data-tip]').textContent) && /40,0 %/.test(ch.querySelector('[data-tip]').textContent), 'valores da época ao passar o rato', ch.querySelector('[data-tip]').textContent);
    // cai na época 2 com um checkpoint guardado
    const mj = [1, 2].map(e => JSON.stringify({epoch: e, map50: .2 * e, map: .1 * e, train_loss: 2 / e})).join('\n') + '\n', ck = `training/${uuid}/runa/checkpoints/e00002/`;
    await srv({files: {[ck + 'last.pt']: 'pesos', [ck + 'metrics.jsonl']: mj, [ck + 'meta.json']: '{}'}, jobs: {[j]: {status: 'failed', run_id: 'runa', error: 'servidor reiniciado <b>x</b>'}}});
    await again();
    const rb = await until(() => $('[data-a="resume"]'));
    ok(rb && /Retomar da época 2/.test(rb.textContent) && /servidor reiniciado/.test(main()) && !$('.alert b'), 'falhou: mostra o motivo e oferece retomar', main().slice(0, 400));
    window.__uid = 6;
    await again(); await until(() => $('#aiimgMain h5'));
    ok($('#aiimgMain h5') && !$('[data-a="resume"]') && !$('[data-a="restart"]'), 'quem só vê não tem botões');
    window.__uid = 4;
    await again();
    (await until(() => $('[data-a="resume"]'))).click();
    ok(await until(() => $('#trLive') && !$('[data-a="resume"]')), 'retomado', main().slice(0, 300));
    d = await A.api('tr_get', null, {uuid});
    const j2 = d.jobs[1].job_uuid, info = await srv({uuid}), files = {'model.pt': 'modelo', 'classes.json': '[]'}, base = `training/${uuid}/runb/out/`, fl = [];
    for (const [n, t] of Object.entries(files)) fl.push({name: n, sha256: await hex(t), size: t.length});
    await srv({jobs: {[j2]: {status: 'completed', run_id: 'runb'}}, files: Object.assign(Object.fromEntries(Object.entries(files).map(([n, t]) => [base + 'model/' + n, t])), {
      [base + 'metrics.jsonl']: [1, 2, 3, 4].map(e => JSON.stringify({epoch: e, map50: .2 * e, map: .1 * e, train_loss: 2 / e})).join('\n'), [base + 'train.log']: 'linha <b>1</b>',
      [base + 'result.json']: JSON.stringify({format: 'pktrain-result/1', request_sha: info.request_sha, files: fl, best: {map50: .8, map: .4}, best_epoch: 4, epochs: 4, resumed_from: 2, seconds: 700, peak_vram_mb: 5000, package: {name: 'pkyolo', version: '1.0.0'}, environment: {ultralytics: '8.4', gpu: 'RTX'}})})});
    await again();
    ok(await until(() => $('#trModel') && /por aprovar/.test($('#trModel').textContent)), 'modelo registado, por aprovar', main().slice(0, 500));
    const ev = async (k, ap) => {
      const x = (await A.api('tr_get', null, {uuid})).jobs.filter(y => y.kind === k).pop();
      const row = {gt: 4, tp: 3, fp: 1, fn: 1, ap50: ap, ap: ap / 2, precision: .75, recall: .75, f1: .75};
      await srv({files: {[`training/${uuid}/eval-${k}/e${k}/metrics.json`]: JSON.stringify({format: 'pktrain-eval/1', truth_sha: info.truth[k].sha256, images: 2, conf: .37, conf_from: k === 'val' ? 'best_f1' : 'given', ms_per_image: 12, total: row, classes: {[cls]: Object.assign({images: 2}, row)}})}, jobs: {[x.job_uuid]: {status: 'completed', run_id: 'e' + k}}});
      await again();
    };
    await ev('val', .8);
    ok(await until(() => /80,0 %/.test($('[data-ev="val"]').textContent)) && /0,37/.test($('[data-ev="val"]').textContent), 'validação medida, com o limiar escolhido', $('[data-ev="val"]')?.textContent);
    if (info.truth.test) {
      await ev('test', .6);
      ok(await until(() => /60,0 %/.test($('[data-ev="test"]').textContent)) && /escolhido na validação/.test($('[data-ev="test"]').textContent) && /concluído/.test(main()), 'teste medido e treino concluído', $('[data-ev="test"]')?.textContent);
    } else ok(false, 'referência de teste congelada', JSON.stringify(info));
    $('[data-o="art"] summary').click();
    [...document.querySelectorAll('[data-a="file"]')].find(x => /train\.log/.test(x.textContent)).click();
    ok(await until(() => [...document.querySelectorAll('.modal pre')].some(p => p.textContent === 'linha <b>1</b>')), 'registo aberto como texto');
    A.closeModal();
    ok(/8\.4/.test($('[data-o="cfg"]').textContent) && /AGPL-3\.0, aceite/.test($('[data-o="cfg"]').textContent), 'versões e aceitação da licença em «Configuração»');
    location.hash = '#/training';
    const row = await until(() => $(`tr[data-run="${uuid}"]`));
    ok(row && /40,0 %/.test(row.textContent) && /por aprovar/.test(row.textContent) && !row.querySelector('img'), 'a lista mostra resultado e modelo', row?.textContent);
    ok(document.documentElement.scrollWidth <= window.innerWidth + 1, 'sem deslocação horizontal da página');
  } catch (e) { ok(false, 'o teste acabou sem erros', e.stack || String(e)); }
  finish();
})();
