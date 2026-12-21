// Testes da interface: AI Assistant (Agentic Labeling) sobre o backend real (SQLite). O teste faz de motor (test_ag_engine) com o protocolo verdadeiro.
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
  try {
    await until(() => window.AIIMG && window.AIIMG.modules && window.AIIMG.ctxInfo !== undefined);
    window.__uid = 4;   // marta: investigadora
    const ps = await window.AIIMG.api('datasets', null, {}).catch(() => null);
    const eng = (uuid, b) => window.AIIMG.api('test_ag_engine', Object.assign({uuid}, b));
    // contexto: o draft do dataset de exemplo
    let vid = null, did = null;
    for (let d = 1; d < 5 && !vid; d++) for (const v of [2, 1]) { const o = await window.AIIMG.api('ag_options', null, {version_id: v}).catch(() => null); if (o && o.classes.length) { vid = v; did = d; ok(o.models.detect.length === 1 && o.models.vlm.length === 1, 'opções: modelos aprovados', JSON.stringify(o.models)); break; } }
    await window.AIIMG.ctxFollow({project_id: 1, dataset_id: did, version_id: vid});
    location.hash = '#/assistant';
    const nw = await until(() => $('a[href="#/assistant?new=1"]'));
    ok(nw && !$('.aiimg-dev[data-x]'), 'módulo carregado, com «Nova execução»', main().slice(0, 300));
    location.hash = '#/assistant?new=1';
    const f = await until(() => $('#agF'));
    ok(f && f.querySelectorAll('[data-tool]').length === 11 && f.querySelectorAll('[data-lim]').length === 7, 'formulário com 11 ferramentas e 7 limites', main().slice(0, 300));
    f.querySelector('[data-a="create"]').click();
    ok(/Escreve a instrução/.test($('#agMsg').textContent), 'instrução obrigatória');
    f.instruction.value = 'Detecta míldio <img src=x onerror=alert(1)> nas imagens por anotar';
    f.querySelector('[data-prompt="1"]').value = 'mildew spot';
    f.querySelector('[data-a="create"]').click();
    ok(await until(() => /run=/.test(location.hash)), 'execução criada', $('#agMsg')?.textContent);
    const uuid = new URLSearchParams(location.hash.split('?')[1]).get('run');
    ok(await until(() => /a preparar o plano/.test(main())), 'à espera do plano', main().slice(0, 300));
    ok(!$('#aiimgMain img[src="x"]') && main().includes('<img src=x'), 'a instrução é mostrada como texto (sem HTML)');
    const s = await eng(uuid, {op: 'start'});
    ok(s.classes.find(c => c.id === 1).prompt === 'mildew spot' && s.approve === 'plan', 'o motor recebe a frase da classe e o modo de aprovação', JSON.stringify(s.classes));
    const plan = {summary: 'Detectar míldio', steps: [{id: 's1', tool: 'dataset_query', args: {limit: 5}, why: 'poucas imagens'}, {id: 's2', tool: 'detect', args: {images: '$s1', prompts: [{text: 'mildew spot', class_id: 1}]}, why: 'localizar'}, {id: 's3', tool: 'propose', args: {from: ['$s2']}, why: 'gravar'}]};
    const bad = await eng(uuid, {op: 'plan', planner: 'rules', plan: {summary: 'x', steps: [{id: 's1', tool: 'shell', args: {}}]}});
    ok(bad.errors && bad.errors.length, 'plano com ferramenta inexistente recusado');
    await eng(uuid, {op: 'plan', planner: 'rules', plan});
    const ap = await until(() => $('[data-a="approve"]'), 20000);
    ok(ap && $('[data-step="s2"]').textContent.includes('«mildew spot» → míldio') && /à espera de aprovação/.test($('#agSt').textContent), 'o plano aparece sozinho, com as classes pelo nome', main().slice(0, 600));
    $('[data-a="reject"]').click();
    ok(await until(() => /diz o que o plano deve mudar/.test($('#agMsg').textContent)), 'rejeitar sem nota: mostra o erro do PK', $('#agMsg')?.textContent);
    $('#agNote').value = 'só 3 imagens';
    $('[data-a="reject"]').click();
    ok(await until(() => /rejeitado/.test($('[data-plan="1"]').textContent) && /só 3 imagens/.test(main())), 'plano rejeitado com a nota');
    const s2 = await eng(uuid, {op: 'start'});
    ok(s2.feedback.includes('só 3 imagens'), 'o motor recebe a correcção');
    plan.steps[0].args.limit = 3;
    await eng(uuid, {op: 'plan', planner: 'rules', plan});
    const a2 = await until(() => $('[data-plan="2"] [data-a="approve"]'), 20000);
    a2.click();
    ok(await until(() => /aprovado/.test($('[data-plan="2"]').textContent) && !$('[data-a="approve"]')), 'plano 2 aprovado', $('#agMsg')?.textContent);
    await eng(uuid, {op: 'start'});
    const c = await eng(uuid, {op: 'tool', step: 's1'});
    ok(c.call.status === 'done' && c.call.result.images === 3, 'passo 1 executado', JSON.stringify(c));
    const c2 = await eng(uuid, {op: 'tool', step: 's2'});
    ok(['starting', 'queued', 'running'].includes(c2.call.status) && c2.call.job_uuid, 'a detecção é uma tarefa do Job Manager', JSON.stringify(c2));
    ok(await until(() => /3 imagens/.test($('[data-plan="2"] [data-step="s1"]').textContent) && $('[data-plan="2"] [data-step="s2"] a[href^="#/jobs?job="]'), 20000), 'resultado e ligação à tarefa', $('[data-plan="2"]')?.textContent);
    // leitor: vê mas não decide
    const cb = $('[data-a="cancel"]');
    cb.click();
    ok(/Confirmar/.test(cb.textContent), 'cancelar pede confirmação');
    cb.click();
    ok(await until(() => /cancelada/.test($('#agSt').textContent)), 'execução cancelada', $('#agMsg')?.textContent);
    ok((await eng(uuid, {op: 'tool', step: 's3'})).cancel === true, 'o motor é avisado do cancelamento no pedido seguinte');
    window.__uid = 6;   // sofia: leitora
    location.hash = '#/assistant';
    ok(await until(() => /não lançá-las/.test(main())) && !$('a[href="#/assistant?new=1"]'), 'leitora: vê as execuções, sem botão para lançar', main().slice(0, 300));
    ok($('table') && /cancelada/.test($('table').textContent), 'lista de execuções com o estado');
  } catch (e) { R.push({ok: false, name: 'excepção no teste', detail: String(e && e.stack || e)}); }
  finish();
})();
