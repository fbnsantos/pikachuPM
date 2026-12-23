// Testes da interface: Models → «Enviar pesos e activar» (backend mr_*/ms_* simulado; o real é testado em test_setup.php; o envio por partes é o do harness).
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
  const A = window.AIIMG;
  const steps = (n, st) => ['Agente compatível', 'Pacote pkgrounding', 'Receita python-venv', 'Pesos no servidor'].map((label, i) => ({k: 'x', label, state: i < n ? 'done' : i === n ? st : 'todo'}));
  const srv = (id, name, supported, gpus) => ({id, name, supported, can_manage: true, can_infer: true, modelrt: {models: [], cmds: [], gpus}});
  const S = {setups: [], calls: [], partial: [], failUpload: false, admin: true, fail: 0,
    models: [{model_id: 'sam3', name: 'SAM 3', versions: [{model_id: 'sam3', version: '1.0', status: 'draft', tasks: ['segment'], license: 'x', runtime: 'venv', size: 5}, {model_id: 'sam3', version: '0.9', status: 'retired', tasks: [], runtime: 'venv'}]}]};
  const real = window.fetch;
  window.fetch = async (url, opt) => {
    const q = new URL(url, location.href).searchParams, a = q.get('action'), b = opt && typeof opt.body === 'string' ? JSON.parse(opt.body) : null;
    const j = (o, status = 200) => ({ok: status < 400, status, json: async () => o});
    if (!a || !/^(mr|ms)_|^io_upload_done/.test(a) || !String(url).includes('aiimage.php')) return real(url, opt);
    if (b) S.calls.push([a, b]);
    if (a === 'mr_list') return j({models: S.models, is_admin: S.admin, tasks: [], policy_default: {}, servers: [srv(1, 'gpu-1', true, [{i: 0, total: 8000, used: 10}]), srv(2, 'velho', false, [])]});
    if (a === 'mr_get') return j({manifest: {name: 'SAM 3', license: {spdx: 'sam-license', url: 'https://example.org/lic'}}});
    if (a === 'ms_list') return j({setups: S.setups});
    if (a === 'ms_version') return j({version: '1.0', approved: false, have: S.partial});
    if (a === 'mr_upload_start') { if (S.failUpload && b.name === 'model.safetensors') return j({error: 'MinIO em baixo'}, 502); window.__up = {start: b, parts: {}, tries: {}}; return j({ticket: 'tk', part_size: 100000, parts: Math.ceil(b.size / 100000), ref: 'x'}); }
    if (a === 'io_upload_done') { S.partial = S.partial.concat(window.__up.start.name); return j({ref: 'x', size: 1}); }
    if (a === 'ms_start') { S.setups = [{id: 7, server_id: 1, server: 'gpu-1', model_id: b.manifest ? b.manifest.id : b.model_id, version: '1.0', status: 'running', recent: true, steps: steps(1, 'now'), note: 'O servidor vai buscar o pacote pkgrounding 1.0.0'}]; return j({ok: true, ids: [7]}); }
    return j({ok: true});
  };
  const calls = a => S.calls.filter(c => c[0] === a).map(c => c[1]);
  const file = (n, size = 20) => new File([n === 'config.json' ? '{"model_type":"grounding-dino"}' : new Uint8Array(size).fill(n.length)], n);
  const choose = (...f) => { const d = new DataTransfer(); f.forEach(x => d.items.add(x)); const i = $('#msFiles'); i.files = d.files; i.dispatchEvent(new Event('change')); };
  const hex = async f => [...new Uint8Array(await crypto.subtle.digest('SHA-256', await f.arrayBuffer()))].map(x => x.toString(16).padStart(2, '0')).join('');
  const closed = () => until(() => !$('#aiModal.show'));
  const reload = async () => { location.hash = '#/overview'; await until(() => !$('#mrBody')); location.hash = '#/models'; return until(() => $('#mrBody')); };
  try {
    await until(() => window.AIIMG && window.AIIMG.modules);
    location.hash = '#/models';
    await until(() => $('#mrUp'));
    const menu = $('#mrUp').parentElement.textContent;
    ok(/DINOv3 ViT-B/.test(menu) && /SAM 3/.test(menu) && /Grounding DINO/.test(menu), 'um só botão com DINOv3, SAM 3 e Grounding DINO', menu);
    ok(!$('#msCards'), 'sem activações, sem cartões');

    // Grounding DINO: verificações antes de enviar
    $('#mrUp').parentElement.querySelector('[data-gd="up"]').click();
    await until(() => $('#msGo'));
    ok($('#msS1').checked && !$('#msS2').checked && /agente por actualizar/.test($('#aiModalBody').textContent), 'servidor com Model Runtime já escolhido; o antigo avisa');
    choose(file('groundingdino_swint_ogc.pth'));
    ok(/\.pth original não serve/.test($('#msPick').textContent) && /Falta config\.json/.test($('#msPick').textContent), 'checkpoint original: explica o que descarregar', $('#msPick').textContent);
    const big = file('model.safetensors', 250000), good = [file('config.json'), file('preprocessor_config.json'), file('tokenizer.json'), big];
    choose(...good, file('README.md'), file('pytorch_model.bin'));
    ok(/4 ficheiros/.test($('#msPick').textContent) && /README\.md, pytorch_model\.bin/.test($('#msPick').textContent), 'ficheiros desnecessários ficam de fora', $('#msPick').textContent);
    choose(new File(['{"model_type":"chmv2"}'], 'config.json'), file('preprocessor_config.json'), file('tokenizer.json'), big);
    ok(await until(() => /outro tipo de modelo \(«chmv2»\)/.test($('#msPick').textContent) && /huggingface\.co/.test($('#msPick').textContent)), 'config.json de outro modelo: recusado antes de enviar', $('#msPick').textContent);
    $('#msLic').checked = true; $('#msGo').click();
    ok(await until(() => /outro tipo de modelo/.test($('#msMsg').textContent)) && !calls('ms_version').length, 'nada é enviado com o modelo errado');
    $('#msLic').checked = false;
    choose(...good, file('README.md'), file('pytorch_model.bin'));
    $('#msGo').click();
    await until(() => /licença/.test($('#msMsg').textContent));
    ok(/licença/.test($('#msMsg').textContent) && !calls('ms_version').length, 'sem aceitar a licença nada é enviado');
    $('#msLic').checked = true;

    // falha a meio → repetir continua onde ficou
    S.failUpload = true;
    $('#msGo').click();
    await until(() => /MinIO em baixo/.test($('#msMsg').textContent));
    ok(!$('#msGo').disabled && !calls('ms_start').length && S.partial.length === 3, 'envio falhado: mostra o erro, não activa, e deixa repetir', $('#msMsg').textContent);
    S.failUpload = false; S.calls = [];
    $('#msGo').click();
    await closed();
    ok(calls('mr_upload_start').map(c => c.name).join() === 'model.safetensors', 'repetir só envia o que faltava', JSON.stringify(calls('mr_upload_start')));
    const st = calls('ms_start')[0], w = st && st.manifest.weights;
    ok(st && st.manifest.id === 'grounding-dino-tiny' && st.manifest.entry.package === 'pkgrounding' && w.length === 4 && st.server_ids.join() === '1' && st.load === true && st.accept_license === true, 'activação pedida com o manifesto preenchido', JSON.stringify(st));
    const x = w && w.find(f => f.name === 'model.safetensors');
    ok(x && x.sha256 === await hex(big) && x.size === 250000 && x.ref === 'ai-models/models/grounding-dino-tiny/1.0/model.safetensors', 'SHA-256, tamanho e referência reais', JSON.stringify(x));

    // andamento
    const card = await until(() => $('[data-setup="7"]'));
    ok(card && /a activar/.test(card.textContent) && /Receita python-venv/.test(card.textContent) && /vai buscar o pacote/.test(card.textContent), 'cartão com as etapas e o que está a acontecer', main().slice(0, 300));
    S.setups = [Object.assign({}, S.setups[0], {status: 'failed', steps: steps(2, 'failed'), error: 'A instalação de python-venv não terminou bem: sem espaço', note: null})];
    await reload();
    const rb = await until(() => $('[data-ms="ms_retry"]'));
    ok(rb && /sem espaço/.test($('[data-setup="7"]').textContent), 'falha com o erro real e «Tentar de novo»');
    S.setups = [Object.assign({}, S.setups[0], {id: 8, status: 'done', error: null}), S.setups[0]];
    rb.click();
    await until(() => $('[data-setup="8"]'));
    ok(calls('ms_retry')[0].id === 7 && /disponível/.test($('[data-setup="8"]').textContent) && !$('[data-setup="7"]'), 'repetir; só se mostra a activação mais recente');

    // versão já registada
    ok(document.querySelectorAll('[data-act]').length === 1, '«Activar…» nas versões registadas, menos nas retiradas');
    $('[data-act="sam3|1.0"]').click();
    await until(() => /SAM 3 1.0/.test($('#aiModalTitle').textContent));
    ok(!$('#msFiles') && /sam-license/.test($('#aiModalBody').textContent), 'sem pedir ficheiros; mostra a licença');
    $('#msS2').checked = true; $('#msLoad').checked = false; $('#msLic').checked = true; $('#msGo').click();
    await closed();
    const s2 = calls('ms_start').pop();
    ok(s2.model_id === 'sam3' && s2.version === '1.0' && !s2.manifest && s2.server_ids.join() === '1,2' && s2.load === false, 'activação da versão existente em dois servidores', JSON.stringify(s2));

    // DINOv3 não precisa de tokenizer; SAM 3 precisa
    ok(!window.AIIMG_MS.pick([file('config.json'), file('preprocessor_config.json'), big], 'pkdino').errors.length && /tokenizer/.test(window.AIIMG_MS.pick([file('config.json'), file('preprocessor_config.json'), big], 'pksam3').errors.join()), 'ficheiros exigidos por modelo');
    ok(/dividido|2 partes/.test(window.AIIMG_MS.pick([file('config.json'), file('preprocessor_config.json'), file('model-00001-of-00002.safetensors')], 'pkdino').errors.join()), 'pesos divididos incompletos são detectados');
    const P = window.AIIMG_MS.pick, h2 = ['h2detr_s.pth', 'H2-DETR-x.zip'];
    ok(!P([file('LibreYOLOXn.pt')], 'pklibre', ['LibreYOLOXn.pt']).errors.length && /LibreYOLOXn\.pt/.test(P([file('LibreDEIMv2s.pt')], 'pklibre', ['LibreYOLOXn.pt']).errors.join()), 'LibreYOLO: só o ficheiro daquele modelo');
    ok(P(h2.map(n => file(n)), 'pkh2detr', h2).use.length === 2 && /\.zip/.test(P([file(h2[0])], 'pkh2detr', h2).errors.join()), 'H2-DETR: pesos e código, os dois');
    const tb = re => until(() => [...document.querySelectorAll('[data-trb]')].find(x => re.test(x.textContent)));   // sempre o menu actual: a página redesenha-se a cada 5 s
    for (const [re, t] of [[/EfficientDet/, /tf_efficientdet_lite0/], [/H2-DETR/, /NÃO COMERCIAL[^]*h2detr_s\.pth/]]) {
      (await tb(re)).click();
      ok(await until(() => re.test($('#aiModalTitle').textContent) && $('#msFiles') && t.test($('#aiModalBody').textContent)), 'envio de ' + re.source, $('#aiModalBody')?.textContent.slice(0, 300));
      A.closeModal(); await closed();
    }
    // LibreYOLO: um só ficheiro, sem config.json — tem de chegar ao fim do envio
    const last = () => calls('ms_start').slice(-1)[0], nst = calls('ms_start').length;
    (await tb(/YOLOX nano/)).click();
    await until(() => /YOLOX nano/.test($('#aiModalTitle').textContent) && $('#msFiles'));
    S.partial = []; choose(file('LibreYOLOXn.pt')); $('#msLic').click(); $('#msGo').click();
    ok(await until(() => calls('ms_start').length > nst) && last().manifest.weights[0].name === 'LibreYOLOXn.pt', 'LibreYOLO: envio completo', $('#msMsg')?.textContent);
    await closed();
    // edição de imagens: uma pasta com subpastas; o nome de cada ficheiro é o caminho dentro dela
    const man = await (await real('assets/aiimage/packages/pkgenimg/models/flux2-klein-4b.json')).json(), n1 = calls('ms_start').length;
    const inDir = p => { const f = file(p.split('/').pop(), 5); Object.defineProperty(f, 'webkitRelativePath', {value: 'FLUX.2-klein-4B/' + p}); return f; };
    const pickDir = l => { const i = $('#msFiles'); Object.defineProperty(i, 'files', {value: l, configurable: true}); i.dispatchEvent(new Event('change')); };
    (await tb(/FLUX/)).click();
    await until(() => /FLUX/.test($('#aiModalTitle').textContent) && $('#msFiles'));
    ok($('#msFiles').webkitdirectory && /pasta do modelo/.test($('#aiModalBody').textContent) && /16 GB/.test($('#aiModalBody').textContent), 'FLUX: pede a pasta inteira');
    pickDir(['model_index.json', 'README.md'].map(inDir));
    ok(/Falta scheduler\/scheduler_config\.json.* e mais 14/.test($('#msPick').textContent), 'pasta incompleta: diz o que falta', $('#msPick').textContent);
    S.partial = []; pickDir(man.weights.map(w => inDir(w.name)).concat(['README.md', 'flux-2-klein-4b.safetensors'].map(inDir)));
    ok(/18 ficheiros/.test($('#msPick').textContent) && /não são precisos: README\.md, flux-2-klein-4b\.safetensors/.test($('#msPick').textContent), 'pasta completa; o que sobra não se envia', $('#msPick').textContent);
    $('#msLic').click(); $('#msGo').click();
    ok(await until(() => calls('ms_start').length > n1, 30000) && last().manifest.weights.length === 18 && last().manifest.weights.some(w => w.name === 'transformer/config.json' && w.ref === 'ai-models/models/flux2-klein-4b/1.0/transformer/config.json'), 'enviado com as subpastas', $('#msMsg')?.textContent);
    await closed();
    $('#mrUp').parentElement.querySelector('[data-upw="2"]').click();
    ok(await until(() => /DINOv3 ViT-B/.test($('#aiModalTitle').textContent) && $('#msFiles')), 'DINOv3 abre o mesmo diálogo');
    A.closeModal(); await closed();
    S.admin = false; await reload(); await until(() => $('[data-setup="8"]'));
    ok(!$('#mrUp') && !$('[data-act]') && !$('[data-ms]'), 'quem não é administrador só vê o andamento');
  } catch (e) { ok(false, 'excepção no teste', String(e.stack || e)); }
  finish();
})();
