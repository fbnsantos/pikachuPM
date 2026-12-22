// Testes da interface: Annotation Studio → anotar com um modelo guardado, sobre o backend real (SQLite). O teste faz de servidor GPU (test_dt).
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
  const $ = s => document.querySelector(s), $$ = s => [...document.querySelectorAll(s)], P = () => $('.ai-as-dt'), txt = () => P()?.textContent || '';
  const btn = a => P()?.querySelector(`[data-a="${a}"]`), fire = (x, v) => { x.value = v; x.dispatchEvent(new Event('change', {bubbles: true})); };
  try {
    await until(() => window.AIIMG && window.AIIMG.modules);
    const A = window.AIIMG, srv = b => A.api('test_dt', b);
    window.__uid = 1;
    const base = await (await fetch('assets/aiimage/packages/pklibre/models/yolox-nano.json')).json();
    await A.api('test_tr', {model: base});
    await A.api('test_tr', {model: {...base, id: 'folhas-novo', name: 'Folhas <img src=x> novo'}});
    const rt = m => ({runtime: {features: ['modelrt'], modelrt: {models: m}}, owner: 4});
    await srv({...rt([]), draft: 'folhas-novo'});
    window.__uid = 4;   // marta: investigadora e dona do servidor
    // responde sozinho aos pedidos, como um servidor
    const seen = []; let answer = null, stop = false;
    (async () => { while (!stop) { if (answer) { const r = await srv(answer).catch(() => ({cmds: []})); seen.push(...r.cmds); } await sleep(250); } })();

    location.hash = '#/annotation?version=1';
    const M = await until(() => A.modules.annotation, 10000), T = M.__test, St = () => T.state();
    ok(await until(() => St().W, 25000), 'estúdio aberto');
    const open = async i => { $(`[data-qi="${i}"]`).click(); return until(() => St().cur === i && St().sha === T.queue()[i] && T.stage()?.container().isConnected && !$('#asMsg').textContent, 10000); };
    await open(20);
    $('[data-tool="dt"]').click();
    ok(await until(() => $('#dtModel') && $('#dtSrv')), 'botão «Anotar com modelo» abre o painel', txt());
    ok($$('#dtModel option').some(o => /por aprovar/.test(o.textContent) && o.disabled) && !$('#dtModel img') && $('#dtModel').value === 'yolox-nano@1.0', 'modelos guardados na lista; o por aprovar não se escolhe', $('#dtModel')?.innerHTML);
    ok($$('#dtModel option').some(o => o.value === 'tool:gd'), 'Grounding DINO e SAM 3 levam à ferramenta deles');
    ok(/não está instalado/.test(txt()) && btn('install') && btn('run').disabled, 'sem o modelo no servidor: oferece instalar e não deixa correr', txt());

    answer = {...rt([{id: 'yolox-nano', version: '1.0', state: 'loaded', installed: true}]), answer: []};
    btn('install').click();
    ok(await until(() => btn('run') && !btn('run').disabled, 20000) && seen.some(c => c.op === 'install' && c.model === 'yolox-nano'), 'instalar no servidor e ficar pronto', txt());
    answer = {answer: [{label: 'leaf', score: 0.91, box: [1000, 1000, 2000, 1800]}, {label: 'leaf', score: 0.31, box: [3000, 500, 3600, 900]}, {label: 'person', score: 0.8, box: [10, 10, 500, 900]}, {label: 'leaf', score: 0.1, box: [5000, 3000, 5200, 3300]}]};
    const n0 = St().doc.anns.length;
    btn('run').click();
    ok(await until(() => /4 detecção/.test(txt())), 'correr o modelo na imagem aberta', txt());
    const inf = seen.find(c => c.op === 'infer');
    ok(inf && inf.server === 7 && inf.params.inputs.image.sha256 === St().sha, 'o pedido foi para o servidor escolhido, com a imagem aberta', JSON.stringify(inf));
    ok(St().doc.anns.length === n0 && P().querySelectorAll('[data-g]').length === 3 && btn('accept').disabled, 'só pré-visualização; sem classe não se aceita', txt());
    const cls = [...P().querySelector('[data-map="leaf"]').options].map(o => o.value).filter(Boolean);
    fire(P().querySelector('[data-map="leaf"]'), cls[0]);
    ok(/Aceitar 2 /.test(btn('accept').textContent), 'dizer a que classe corresponde a etiqueta', btn('accept').textContent);
    const c = P().querySelector('#dtConf'); c.value = '0.5'; c.dispatchEvent(new Event('input', {bubbles: true})); c.dispatchEvent(new Event('change', {bubbles: true}));
    ok(/Aceitar 1 /.test(btn('accept').textContent), 'a confiança filtra sem voltar a correr', btn('accept').textContent);
    btn('accept').click();
    ok(await until(() => /1 proposta/.test(txt()) && St().doc.anns.length === n0 + 1), 'aceitar grava', txt());
    const a = St().doc.anns.find(x => x.model?.name === 'yolox-nano');
    ok(a && a.origin === 'model' && a.status === 'pending' && a.class.id === +cls[0] && a.bbox.x === 1000 && a.bbox.w === 1000 && a.attributes.dt_label === 'leaf', 'proposta por validar, com modelo e etiqueta', JSON.stringify(a));
    ok(St().status === 'saved' && $$('.ai-as-dt').length === 1, 'o estúdio continua gravado e com um só painel', St().status + ' ' + $$('.ai-as-dt').length);

    // tecla e memória da correspondência
    await open(21);
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'v', bubbles: true}));
    ok(await until(() => !P()), 'outra ferramenta fecha o painel');
    document.dispatchEvent(new KeyboardEvent('keydown', {key: 'i', bubbles: true}));
    ok(await until(() => P()?.querySelector('[data-map="leaf"]')?.value === cls[0] && !btn('run').disabled), 'I abre o painel e lembra a correspondência', txt());

    // série: 20 imagens a partir da aberta; a anotada no meio salta-se
    const q = T.queue(), s23 = q[23];
    window.__uid = 5;
    await A.api('an_put', {dataset_id: 1, document: {format: 'pk-aiimage-annotation', schema_version: '1.0', image: {sha256: s23, width: 6000, height: 4000}, annotations: [{id: 'mao', image: s23, type: 'bbox', class: {id: +cls[0]}, origin: 'human', bbox: {x: 5, y: 5, w: 50, h: 50}}]}});
    window.__uid = 4;
    location.hash = '#/annotation?list=1'; await until(() => !$('#asQ'));
    location.hash = '#/annotation?version=1'; await until(() => St().W && $('[data-qi="21"]'), 20000); await open(21);
    $('[data-tool="dt"]').click();
    await until(() => btn('multi') && !btn('multi').disabled);
    btn('multi').click();
    ok(await until(() => btn('stop')), 'série a correr, com botão de parar', txt());
    ok(await until(() => /terminado/.test($('#dtMulti').textContent), 90000), 'série terminada', $('#dtMulti')?.textContent);
    ok(/20 de 20 imagens · 20 propostas/.test($('#dtMulti').textContent) && /1 já anotadas/.test($('#dtMulti').textContent) && /person/.test($('#dtMulti').textContent), 'contagens: gravadas, saltadas e etiquetas sem classe', $('#dtMulti').textContent);
    ok(await until(() => St().doc.anns.some(x => x.model?.name === 'yolox-nano')), 'a imagem aberta mostra logo a proposta');
    const v = i => A.api('as_image', null, {version_id: 1, sha256: q[i]});
    ok((await v(23)).annotations.length === 1 && (await v(22)).annotations.length === 1 && (await v(41)).annotations.length === 1 && (await v(42)).annotations.length === 0, 'anotou a partir da aberta, sem tocar na que já tinha anotações nem passar do pedido');

    // erros do servidor: param a série
    await open(60); await until(() => btn('multi') && !btn('multi').disabled);
    answer = {fail: 'CUDA out of memory'};
    btn('multi').click();
    ok(await until(() => /5 erros seguidos/.test($('#dtMulti').textContent), 40000) && /CUDA/.test($('#dtMulti').textContent), 'erros seguidos param a série e dizem porquê', $('#dtMulti').textContent);

    fire($('#dtModel'), 'tool:gd');
    ok(await until(() => St().tool === 'gd' && !P() && $('.ai-as-gd')), 'escolher Grounding DINO abre essa ferramenta');
    await open(61); await sleep(200);
    ok($$('.ai-as-gd').length === 1, 'mudar de imagem não duplica o painel do Grounding DINO', $$('.ai-as-gd').length);
    stop = true;
    window.__uid = 6;   // sofia: só vê
    location.hash = '#/annotation?list=1'; await until(() => !$('#asQ')); location.hash = '#/annotation?version=1';
    ok(await until(() => $('[data-tool="dt"]')?.disabled, 20000), 'quem só vê não corre modelos');
  } catch (e) { R.push({ok: false, name: 'excepção no teste', detail: String(e && e.stack || e)}); }
  finish();
})();
