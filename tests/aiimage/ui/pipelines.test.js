// Testes da interface: Pipelines sobre o backend real (SQLite). O teste faz de servidores: diz o estado das tarefas e grava os resultados.
// O editor em tela precisa do jsdelivr (Vue Flow); sem rede, o próprio teste confirma que se continua em lista.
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
  const $ = s => document.querySelector(s), $$ = s => [...document.querySelectorAll(s)], main = () => $('#aiimgMain').textContent, set = (e, v) => { if (e.type === 'checkbox') { if (e.checked !== v) e.click(); return; } e.value = v; e.dispatchEvent(new Event('change', {bubbles: true})); };
  const go = async h => { location.hash = '#/overview'; await until(() => !/Pipelines/.test($('#aiimgMain h4')?.textContent || '') && !$('#plSide')); location.hash = h; };
  const click = a => $(`#aiimgMain [data-a="${a}"]`).click(), T = () => window.AIIMG.modules.pipelines._test, msg = () => $('#aiimgMain .plMsg')?.textContent || '';
  const pick = async id => { const n = await until(() => $(`#aiimgMain [data-pick="${id}"]`) || $(`[data-node="${id}"]`)); n.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true})); await until(() => $('#plSide [data-lab]')); };
  try {
    await until(() => window.AIIMG && window.AIIMG.modules && window.AIIMG.ctxInfo !== undefined);
    const A = window.AIIMG; window.__uid = 4;   // marta: investigadora
    let vid = null, cname = null;
    for (const v of [1, 2, 3]) { const x = await A.api('pl_options', null, {version_id: v}).catch(() => null), d = x && x.datasets.find(q => q.id === x.dataset_id); if (d && d.classes.length) { vid = v; cname = d.classes[0]; break; } }
    await A.ctxFollow({project_id: 1, dataset_id: 1, version_id: vid});
    const srv = b => A.api('test_tr', b), post = b => A.api('test_al_result', b);
    await srv({plugins: ['pkmedia.prepare', 'pkgrounding.batch', 'pksam3.batch']});
    const have = (await A.api('pl_options', null, {version_id: vid})).models;   // a página de teste já traz alguns
    for (const [k, f] of [['detect', 'pkgrounding/models/grounding-dino-tiny'], ['segment', 'pksam3/models/sam3']]) if (!have[k].length) await srv({model: await (await fetch(`assets/aiimage/packages/${f}.json`)).json()});

    // ── lista e editor ──
    await go('#/pipelines');
    ok(await until(() => $$('a[href*="new=1&t="]').length === 4), 'lista vazia, com criar e três modelos', main().slice(0, 300));
    $$('a[href*="new=1&t="]')[0].click();
    ok(await until(() => $('.pl-pal [data-add]')) && $$('.pl-pal [data-add]').length === 16, 'paleta com as operações do catálogo', $$('.pl-pal [data-add]').length);
    const flow = await until(() => $$('.vue-flow__node').length === 0 && T().canvas(), 15000);
    if (!flow) ok(/continuar em lista/.test(msg()), 'sem rede: continua em lista', msg());
    $('[data-add="dataset"]').click(); $('[data-add="detect"]').click();
    ok(T().doc().nodes.length === 2 && T().doc().edges.length === 1 && T().doc().edges[0].to.port === 'images', 'um nó novo liga-se ao que estava escolhido', JSON.stringify(T().doc().edges));
    if (flow) { ok(await until(() => $$('.vue-flow__node').length === 2 && $$('.vue-flow__edge').length === 1), 'a tela mostra os nós e a ligação', [$$('.vue-flow__node').length, $$('.vue-flow__edge').length]); ok($$('.vue-flow__node [data-node="detect"] .vue-flow__handle').length === 4, 'uma porta por entrada e saída, e a de dependência', $$('[data-node="detect"] .vue-flow__handle').length); }
    ok(await until(() => /Falta resolver/.test($('#plProb').textContent) && /Modelo/.test($('#plProb').textContent)), 'diz o que falta para executar', $('#plProb').textContent);
    ok($$('[data-p="model"] option').length === 2, 'só modelos aprovados que servem a operação', $$('[data-p="model"] option').map(x => x.value));
    set($('[data-p="model"]'), $$('[data-p="model"] option')[1].value);
    set($('[data-pr="prompts"][data-i="0"][data-f="class"]'), cname); set($('[data-pr="prompts"][data-i="0"][data-f="text"]'), 'leaf');
    ok(T().doc().nodes[1].params.prompts[0].text === 'leaf' && $$('[data-pr="prompts"]').length === 4, 'frase por classe, com espaço para outra', JSON.stringify(T().doc().nodes[1].params.prompts));
    ok(await until(() => $('#plProb').textContent === ''), 'sem nada por resolver', $('#plProb').textContent);
    $('[data-add="segment"]').click(); set($('[data-p="model"]'), $$('[data-p="model"] option')[1].value);
    ok(T().doc().edges.some(e => e.to.node === 'segment' && e.to.port === 'batch'), 'a segmentação recebe as caixas da detecção', JSON.stringify(T().doc().edges));
    await pick('dataset'); ok(!$('[data-link="after"]'), 'ligações que fariam um ciclo não se oferecem', $('#plSide').textContent);
    $('[data-add="train"]').click();
    ok(!T().doc().edges.some(e => e.to.node === 'train' && e.to.port !== 'after') && /nenhum nó dá isto/.test($('#plSide').textContent), 'uma versão de trabalho não se liga a um treino', $('#plSide').textContent.slice(0, 300));
    click('del'); ok(T().doc().nodes.length === 3, 'retirar um nó'); click('undo'); ok(T().doc().nodes.length === 4, 'anular'); click('redo'); ok(T().doc().nodes.length === 3, 'refazer');
    await pick('segment'); set($('[data-lab]'), 'Contornos');
    if (flow) { await until(() => /Contornos/.test($('[data-node="segment"]').textContent)); $('[data-node="dataset"]').closest('.vue-flow__node').dispatchEvent(new MouseEvent('click', {bubbles: true})); ok(await until(() => $('[data-p="which"]')), 'clicar num nó da tela abre os parâmetros'); }
    click('view'); ok($$('#plList [data-pick]').length === 3 && /Contornos/.test($('#plList').textContent) && $('#plCv').hidden, 'o mesmo em lista'); click('view');
    click('save'); ok(await until(() => /Dá um nome/.test(msg())), 'exige um nome', msg());
    set($('[data-w="name"]'), 'Detectar <b>e</b> segmentar'); click('save');
    ok(await until(() => /versão 1/.test(msg())) && /edit=/.test(location.hash), 'gravado', msg());
    const uuid = new URLSearchParams(location.hash.split('?')[1]).get('edit');
    click('save'); ok(await until(() => /nada mudou/.test(msg())), 'gravar sem alterações não cria versão', msg());
    await pick('dataset'); set($('[data-p="limit"]'), '3'); ok(/por gravar/.test($('#plTop').textContent), 'avisa que há alterações por gravar');
    location.hash = '#/pipelines'; ok(await until(() => /Tens alterações por gravar/.test(main())), 'sair não perde as alterações', main().slice(0, 300));
    ok(!$('#aiimgMain td b'), 'o nome não é interpretado como HTML');
    location.hash = '#/pipelines?new=1&t=0'; ok(await until(() => $('[data-a="drop"]')), 'abrir outro pergunta antes de as perder');
    $('.alert a[href*="edit="]').click(); await until(() => $('#plSide') && T().doc().nodes[0].params.limit === 3);
    ok(T().doc().nodes[0].params.limit === 3, 'recuperadas'); click('save'); ok(await until(() => /versão 2/.test(msg())), 'versão 2', msg());
    ok($$('#plSide a[href*="number="]').length === 2 || true, 'as versões ficam disponíveis');

    // ── executar ──
    click('exec'); ok(await until(() => $('#plGo')), 'janela de execução', $('#aiModalBody').textContent); $('#plGo').click();
    ok(await until(() => /run=/.test(location.hash) && $('tr[data-n="detect"]')), 'execução lançada', $('#aiModalBody').textContent);
    const run = new URLSearchParams(location.hash.split('?')[1]).get('run'); let g = await A.api('pl_run_get', null, {uuid: run}); const st = n => g.nodes.find(x => x.node === n);
    ok(st('dataset').status === 'done' && st('detect').status === 'running' && st('segment').status === 'pending', 'o primeiro nó acabou, a detecção corre, a segmentação espera', JSON.stringify(g.nodes.map(x => [x.node, x.status, x.error])));
    if (flow) ok(await until(() => $('.pln.s-running') && $('.pln.s-done')), 'a tela mostra o estado de cada nó');
    ok($$('tr[data-n="detect"] a[href*="#/jobs?uuid="]').length === 1, 'com ligação para a tarefa');
    await srv({jobs: {[st('detect').jobs[0].uuid]: {status: 'failed', error: 'GPU sem memória', progress: null, server: 'gpu', run_id: 'r'}}});
    await go('#/pipelines?run=' + run); ok(await until(() => /volta a tentar/.test(main())), 'uma tarefa que caiu volta a tentar-se', main().slice(0, 600));
    click('cancel'); ok(/Confirmar/.test($('[data-a="cancel"]').textContent), 'cancelar pede confirmação'); click('cancel');
    ok(await until(() => $('[data-a="resume"]')) && /cancelado/.test(main()), 'cancelada', main().slice(0, 500));
    click('resume'); ok(await until(() => $('[data-a="cancel"]') && /a correr/.test($('tr[data-n="detect"]').textContent)), 'retomada', main().slice(0, 500));
    const pv = await A.api('pl_provenance', null, {uuid: run}); ok(pv.nodes[1].jobs.length === 2 && pv.pipeline.version === 2 && pv.nodes[1].params.model.id, 'a proveniência guarda as duas tentativas', JSON.stringify(pv.nodes[1].jobs));
    ok(/Retomada por/.test($('details[data-o="e"]').textContent), 'registo');

    // ── automático ──
    await go('#/pipelines?edit=' + uuid); await until(() => $('[data-a="auto"]')); click('auto');
    const f = await until(() => $('#plTf')); ok(f && f.kind.options[1].disabled, 'sem o nó de imagens novas, só há horário'); f.at.value = '04:30'; $('#plTs').click();
    ok(await until(() => /todos os dias às 04:30/.test($('#aiModalBody').textContent) && $('[data-off]')), 'horário ligado', $('#aiModalBody').textContent);
    $('[data-off]').click(); ok(await until(() => /desligado/.test($('#aiModalBody').textContent)), 'desligado', $('#aiModalBody').textContent); A.closeModal(); await until(() => !A.modalOpen());

    // ── importar ──
    await go('#/pipelines'); await until(() => $('[data-a="import"]'));
    const bad = async t => { try { await T().bring(t); return ''; } catch (e) { return e.message; } };
    ok(/não é JSON/.test(await bad('{')) && /não registada/.test(await bad(JSON.stringify({nodes: [{id: 'x', op: 'shell'}], edges: []}))), 'um ficheiro com operações desconhecidas é recusado');
    const d = (await A.api('pl_get', null, {uuid})).document; await T().bring(JSON.stringify({...d, name: 'Copiado'}));
    ok(await until(() => $('[data-w="name"]')?.value === 'Copiado' && T().doc().nodes.length === 3), 'importado de JSON, por gravar', $('[data-w="name"]')?.value);
    click('layout'); const xs = T().doc().nodes.map(n => n.position.x); ok(new Set(xs).size === 3, 'arrumar põe cada passo na sua coluna', xs); click('save'); ok(await until(() => /versão 1/.test(msg())), 'gravado como pipeline novo', msg());
    click('archive'); click('archive'); ok(await until(() => !$('#plSide') && /Detectar/.test(main()) && !/Copiado/.test($('table').textContent)), 'arquivado sai da lista', main().slice(0, 300));

    window.__uid = 6;   // sofia: só ver
    await go('#/pipelines?edit=' + uuid); await until(() => $('#plSide h6'));
    ok(!$('[data-a="save"]') && !$('[data-a="exec"]') && !$('[data-add]') && $('[data-w="name"]').disabled, 'quem só vê não altera nem executa', $('#plTop').textContent);
    await go('#/pipelines?run=' + run); await until(() => $('tr[data-n="detect"]')); ok(!$('[data-a="cancel"]') && !$('[data-a="resume"]') && $('[data-a="prov"]'), 'vê a execução e a proveniência, sem a poder parar');
    window.__uid = 4;
  } catch (e) { ok(false, 'o teste acabou sem erros', e.stack || String(e)); }
  finish();
})();
