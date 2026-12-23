// Testes da interface: Imagens sintéticas sobre o backend real (SQLite). O teste faz de servidor GPU (test_gi).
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
  const $ = s => document.querySelector(s), $$ = s => [...document.querySelectorAll(s)], main = () => $('#aiimgMain').textContent;
  const go = async (h, sel) => { location.hash = '#/overview'; await until(() => !$('#gi')); location.hash = h; return until(() => $(sel)); };
  const put = (s, v, ev = 'change') => { const x = $(s); x.value = v; x.dispatchEvent(new Event(ev, {bubbles: true})); };
  try {
    await until(() => window.AIIMG && window.AIIMG.modules && window.AIIMG.ctxInfo !== undefined);
    const A = window.AIIMG, srv = b => A.api('test_gi', b);
    window.__uid = 4;   // marta: investigadora
    const lst = async v => { let a = 0, o = []; while (a !== null) { const r = await A.api('md_list', null, {version_id: v, after: a, limit: 200}); o.push(...r.items); a = r.next; } return o; };
    let vid = null, all = [];
    for (const v of [2, 1, 3]) { const m = await A.api('gi_models', null, {version_id: v}).catch(() => null); if (m && m.draft_id === v && m.sources) { vid = v; all = await lst(v); break; } }
    ok(vid, 'versão em trabalho com imagens de partida');
    await A.ctxFollow({project_id: 1, dataset_id: 1, version_id: vid});
    ok(await go('#/synthetic', '#giRuns') && /nenhum modelo/.test(main()) && !$('#giForm') && $('a[href="#/synthetic"]'), 'na barra do AI Image; sem modelo diz onde se activa', main().slice(0, 300));
    await srv({approve: true}); await go('#/synthetic', '#giRuns');
    ok(/nenhum servidor o tem instalado/.test(main()) && !$('#giForm'), 'aprovado mas por instalar', main().slice(0, 300));
    await srv({install: true});
    ok(await go('#/synthetic', '#giForm') && !$('#giForm b') && /gpu-<b>x/.test($('#giServer').textContent), 'formulário; nome do servidor sem HTML');
    const n = all.filter(i => ['train', 'none', null].includes(i.split ?? null)).length;
    ok(new RegExp(n + ' possíveis').test($('#giForm').textContent), 'diz quantas imagens podem servir', $('#giForm').textContent.slice(0, 900) + n);
    const b = a => $(`#gi [data-a="${a}"]`);
    b('test').click();
    ok(/Escreve primeiro/.test($('#giMsg').textContent), 'exige a instrução');
    $('[data-idea="0"]').click();
    ok(/raining/.test($('#giPrompt').value), 'os exemplos preenchem a instrução');
    put('#giPrompt', 'chuva <img src=x onerror=alert(1)>', 'input'); put('#giN', '30', 'input'); put('#giVar', '2');
    ok(b('batch').textContent === 'Gerar 60 imagens', 'o botão diz quantas vai gerar', b('batch').textContent);
    let asked = ''; window.confirm = t => { asked = t; return false; };
    b('batch').click(); await sleep(300);
    ok(/60 imagens/.test(asked) && $('#giForm') && !(await A.api('gi_runs', null, {version_id: vid})).runs.length, 'um lote pede confirmação; recusar não faz nada', asked);
    // experiência: não pede confirmação
    asked = ''; b('test').click();
    ok(await until(() => /run=/.test(location.hash) && /À espera de um servidor/.test(main())) && !asked, 'experimentar vai directo ao resultado', $('#giMsg')?.textContent);
    const uuid = new URLSearchParams(location.hash.split('?')[1]).get('run');
    ok(!$('#gi strong img') && /chuva <img/.test(main()), 'a instrução aparece como texto');
    const q = await srv({uuid, job: {status: 'running', progress: {pct: 50, msg: 'imagem 2 de 4'}, server: 'gpu-1', error: null}});
    const bad = new Set(all.filter(i => ['val', 'test'].includes(i.split)).map(i => i.sha256));
    ok(q.items.length === 4 && q.spec.variants === 1 && !q.items.some(s => bad.has(s)), 'pedido com 4 imagens, nenhuma de validação ou teste');
    ok(await until(() => /a gerar 50%/.test(main()) && /imagem 2 de 4/.test(main())), 'mostra o andamento', main().slice(0, 400));
    await srv({uuid, make: true, job: {status: 'completed'}});
    ok(await until(() => $$('.gi-card').length === 4) && /1 falhou/.test(main()), 'resultado ao lado do original, com as falhas', main().slice(0, 500));
    ok($$('.gi-card').every(c => /v=before/.test(c.querySelectorAll('img')[0].src) && /v=thumb/.test(c.querySelectorAll('img')[1].src)), 'antes e depois');
    ok(b('accept').disabled, 'nada escolhido à partida');
    $$('[data-pic]')[0].click(); $$('[data-pic]')[1].click();
    ok(/\(2\)/.test(b('accept').textContent) && !b('accept').disabled, 'escolher duas', b('accept').textContent);
    b('accept').click();
    ok(await until(() => /2 imagens acrescentadas/.test(main())) && $$('[data-pic]').length === 2 && /anotações do original não são copiadas/.test(main()), 'entram no treino e deixam de se poder escolher', main().slice(0, 500));
    const now = (await lst(vid)).filter(i => !all.some(o => o.sha256 === i.sha256));
    ok(now.length === 2 && now.every(i => ['train', 'none'].includes(i.split || 'none')), 'no dataset: mais duas, fora de validação e teste', JSON.stringify(now).slice(0, 300));
    b('reuse').click();
    ok(await until(() => $('#giPrompt')) && /chuva/.test($('#giPrompt').value) && $('#giModel').value === 'flux2-klein-4b:1.0', 'usar a instrução num pedido novo');
    ok($$('#giRuns tbody tr').length === 1 && /pronto/.test($('#giRuns').textContent), 'pedido na lista');
    // escolher as imagens
    $('[name="giMode"][value="pick"]').click();
    ok(await until(() => $$('#giPick [data-src]').length > 3) && !$$('#giPick [data-src]').some(x => bad.has(x.dataset.src)) && b('batch').disabled, 'galeria só com imagens possíveis');
    const p = $$('#giPick [data-src]').filter(x => !now.some(i => i.sha256 === x.dataset.src)).slice(0, 2); p.forEach(x => x.click());
    ok(p[0].getAttribute('aria-pressed') === 'true' && b('batch').textContent === 'Gerar 2 imagens' && b('test').hidden, 'duas escolhidas', b('batch').textContent);
    // conflito: o original de uma sintética passa a validação
    const src = (await A.api('gi_results', null, {uuid})).items.find(i => i.accepted).src;
    await A.api('test_tr', {version_id: vid, split: {[src]: 'val'}});
    await go('#/synthetic', '[data-a="fix"]');
    ok(b('fix') && /validação ou teste/.test(main()), 'avisa do conflito', main().slice(0, 300));
    b('fix').click();
    ok(await until(() => /1 imagem retirada/.test(main())) && !b('fix'), 'e resolve-o', main().slice(0, 300));
    // leitora
    window.__uid = 6;
    await go('#/synthetic', '#giRuns');
    ok(!$('#giForm') && /mas não gerar/.test(main()), 'sem permissão: só vê os resultados', main().slice(0, 300));
    // telemóvel: sem deslocamento horizontal
    window.__uid = 4; await go('#/synthetic', '#giForm');
    const bx = $('#gi').parentElement; bx.style.width = '340px';
    ok($('#giForm').scrollWidth <= $('#giForm').clientWidth + 1, 'formulário cabe em 340 px', $('#giForm').scrollWidth + ' > ' + $('#giForm').clientWidth);
    await go('#/projects', '[data-act="manual"]'); $('[data-act="manual"]').click();
    ok(await until(() => $('#aiModalBody a[href="#/synthetic"]')) && /Mais variedade no treino/.test($('#aiModalBody').textContent), 'explicado no Manual');
  } catch (e) { ok(false, 'excepção no teste', String(e && e.stack || e)); }
  finish();
})();
