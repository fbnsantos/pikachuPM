// Testes da interface: AI Assistant (conversa com o agente) sobre o backend real (SQLite). O teste faz de motor (test_ag_engine) com o protocolo verdadeiro.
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
  const $ = s => document.querySelector(s), main = () => $('#aiimgMain').textContent;   // $: o primeiro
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
    localStorage.clear();
    // o teste faz de motor e de servidor de processamento, com o protocolo verdadeiro
    const last = () => $('.as-bot:last-of-type') && [...document.querySelectorAll('.as-bot')].pop(), runId = () => last()?.dataset.run;
    const type = (t, stop) => { $('#agText').value = t; $(stop ? '[data-a="sendstop"]' : '[data-a="send"]').click(); };
    const detectDone = async (job, shas) => {
      const base = `grounding/batches/${job}/out/`;
      await A.api('test_al_result', {jobs: [job], files: {[base + 'run.json']: JSON.stringify({format: 'pkgrounding-batch/1', complete: true, shards: [0], images: shas.length, failed: 0}),
        [base + 'proposals-00000.jsonl']: shas.map((s, i) => JSON.stringify({sha256: s, width: 6000, height: 4000, annotations: [0, 1].map(k => ({id: `gd-${job.slice(0, 8)}-${i}-${k}`, type: 'bbox', class: {id: 1}, bbox: {x: 4000 + 900 * k, y: 200, w: 700, h: 500}, confidence: .9 - k / 10, model: {name: 'grounding-dino', version: '1.0', run_id: job}}))})).join('\n')}});
    };
    const q = (limit, th) => ({summary: 'Detectar míldio', steps: [{id: 's1', tool: 'dataset_query', args: {limit}, why: 'poucas imagens'}, {id: 's2', tool: 'detect', args: {images: '$s1', prompts: [{text: 'mildew spot', class_id: 1}], ...(th ? {box_threshold: th} : {})}, why: 'localizar'}, {id: 's3', tool: 'propose', args: {from: ['$s2']}, why: 'gravar'}]});
    const work = async (u, n) => {   // corre o plano aprovado até ao fim
      await eng(u, {op: 'start'});
      const c = [];
      for (const st of n) {
        let x = await eng(u, {op: 'tool', step: st.id});
        if (st.tool === 'detect') { await detectDone(x.call.job_uuid, st.shas); x = await eng(u, {op: 'tool', step: st.id}); }
        while (['running', 'queued'].includes(x.call.status)) x = await eng(u, {op: 'tool', step: st.id});
        c.push(x.call);
      }
      return c;
    };

    location.hash = '#/assistant';
    const f = await until(() => $('#agF'));
    ok(f && !$('.aiimg-dev[data-x]') && document.querySelectorAll('[data-a="ex"]').length === 8, 'conversa nova com exemplos de cada operação', main().slice(0, 300));
    ok(['Procurar', 'Anotar', 'Segmentar', 'Classificar', 'Agrupar', 'Treinar'].every(x => $('#agThread').textContent.includes(x)) && [...document.querySelectorAll('[data-a="ex"]')].find(b => /Treina/.test(b.textContent)).disabled, 'o que não está disponível (treino) aparece desligado, com o motivo');
    ok($('.as-comp').textContent.includes('imagens') && f.querySelectorAll('[data-tool]').length === 15 && f.querySelectorAll('[data-lim]').length === 7, 'contexto visível; 15 ferramentas e 7 limites nas definições', $('.as-comp').textContent.slice(0, 200));
    $('[data-a="send"]').click();
    ok(/Escreve o que queres/.test($('#agMsg').textContent), 'mensagem vazia não se envia');
    $('[data-a="settings"]').click();
    const pr = $('[data-prompt="1"]'); pr.value = 'mildew spot'; pr.dispatchEvent(new Event('change', {bubbles: true}));
    ok(!$('#agSet').hidden && /mildew spot/.test(localStorage.getItem('pkAssistant:' + did) || ''), 'definições guardadas neste browser, por dataset');
    type('Detecta míldio <img src=x onerror=alert(1)> nas imagens por anotar');
    ok(await until(() => /chat=/.test(location.hash) && $('.as-me')), 'instrução enviada: abre a conversa', $('#agMsg')?.textContent);
    ok(!$('#aiimgMain img[src="x"]') && $('.as-me').textContent.includes('<img src=x'), 'a mensagem é mostrada como texto (sem HTML)');
    ok(await until(() => $('.as-hist .as-c.on')), 'a conversa entra no histórico do projecto');
    const chat = location.hash, u1 = runId();
    ok(/Interromper e enviar/.test($('#agBtns').textContent) && $('[data-a="cancel"]'), 'com o agente ocupado, só se pode interromper');
    const s = await eng(u1, {op: 'start'});
    ok(s.classes.find(c => c.id === 1).prompt === 'mildew spot' && s.approve === 'plan', 'o motor recebe a frase da classe e o modo de aprovação', JSON.stringify(s.classes));
    const bad = await eng(u1, {op: 'plan', planner: 'rules', plan: {summary: 'x', steps: [{id: 's1', tool: 'shell', args: {}}]}});
    ok(bad.errors && bad.errors.length, 'plano com ferramenta inexistente recusado');
    await eng(u1, {op: 'plan', planner: 'rules', plan: q(5)});
    const ap = await until(() => $('[data-a="approve"]'), 20000);
    ok(ap && !ap.disabled && $('[data-step="s2"]').textContent.includes('«mildew spot» → míldio'), 'o plano aparece sozinho, com as classes pelo nome', main().slice(0, 600));
    ok(/1 tarefa · até 5 imagens.*4 GB/.test($('[data-res]').textContent) && /Nenhum dos teus servidores/.test(last().textContent), 'recursos: tarefas, imagens, GPU e aviso de servidor em falta', $('[data-plan]').textContent);
    // corrigir pela conversa
    ok(await until(() => /Corrigir o plano/.test($('#agBtns').textContent)), 'com um plano à espera, a mensagem é uma correcção');
    type('só 3 imagens');
    ok(await until(() => $('.as-me[data-kind="fix"]')?.textContent === 'só 3 imagens'), 'a correcção fica na conversa', $('#agMsg')?.textContent);
    ok((await eng(u1, {op: 'start'})).feedback.includes('só 3 imagens'), 'o motor recebe a correcção');
    await eng(u1, {op: 'plan', planner: 'rules', plan: q(3)});
    (await until(() => $('[data-plan="2"] [data-a="approve"]'), 20000)).click();
    ok(await until(() => !$('[data-a="approve"]') && /Aprovou o plano 2/.test(main())), 'plano aprovado e registado', $('#agMsg')?.textContent);
    // progresso
    await eng(u1, {op: 'start'});
    const c1 = await eng(u1, {op: 'tool', step: 's1'}), c2 = await eng(u1, {op: 'tool', step: 's2'});
    ok(c1.call.result.images === 3 && c2.call.job_uuid, 'a detecção é uma tarefa do Job Manager', JSON.stringify(c2));
    ok(await until(() => /2 de 5 imagens/.test($('[data-plan="2"] [data-step="s2"]').textContent) && $('[data-step="s2"] .ai-bar') && $('[data-step="s2"] a[href^="#/jobs?job="]'), 20000), 'progresso da tarefa no servidor', $('[data-plan="2"]')?.textContent);
    // resultado intermédio
    ($('[data-plan="2"] [data-step="s1"] [data-a="see"]')).click();
    ok(await until(() => $('[data-step="s1"] .as-card')?.dataset.sha && document.querySelectorAll('[data-step="s1"] .as-card').length === 3), 'imagens escolhidas, antes de acabar');
    const shas = [...document.querySelectorAll('[data-step="s1"] .as-card')].map(x => x.dataset.sha);
    const cs = await work(u1, [{id: 's2', tool: 'detect', shas}, {id: 's3'}]);
    ok(cs[1].result.saved === 6, 'o motor grava 6 propostas', JSON.stringify(cs));
    await eng(u1, {op: 'finish', status: 'done', summary: '6 propostas por validar em 3 imagens.'});
    ok(await until(() => document.querySelectorAll('[data-gal$="/s3"] .as-card svg rect').length === 6, 20000), 'propostas com as caixas desenhadas', last().textContent.slice(0, 900));
    // aprovar resultados
    ok(await until(() => /concluída/.test($('.as-hist .as-c.on').textContent)), 'o estado no histórico acompanha a conversa', $('.as-hist .as-c.on').textContent);
    const gal = () => $('[data-gal$="/s3"]');
    gal().querySelector('.as-ann [data-d="accept"]').click();
    ok(await until(() => gal().querySelectorAll('.as-ann [data-d="accept"]').length === 5 && !gal().querySelector('[data-a="decall"][disabled]')), 'aceitar uma proposta', gal().textContent);
    let ra = gal().querySelector('[data-a="decall"][data-d="reject"]');
    ra.click();
    ok(/Confirmar: rejeitar 5/.test(ra.textContent) && gal().querySelectorAll('.as-ann [data-d="accept"]').length === 5, 'decidir todas pede confirmação');
    ra.click();
    ok(await until(() => !gal().querySelector('[data-a="decall"]') && /rejeitada 5/.test(gal().textContent)), 'as outras rejeitadas', gal().textContent);
    // repetir uma etapa
    $('[data-plan="2"] [data-step="s2"] [data-a="edit"]').click();
    const th = await until(() => $('#agE_box_threshold'));
    ok(th && $('[data-ep="0"]').value === 'mildew spot', 'repetir uma etapa: valores e frases editáveis');
    th.value = '3'; $('[data-a="retry"]').click();
    ok(await until(() => /box_threshold/.test($('#agEMsg').textContent)), 'valor inválido: mostra o erro do PK');
    th.value = '0.5'; $('[data-a="retry"]').click();
    ok(await until(() => $('[data-plan="3"]')) && !$('[data-plan="3"] [data-step="s3"]') && /box_threshold: 0.5/.test($('[data-plan="3"]').textContent), 'plano 3: só a etapa e o que depende dela', last().textContent.slice(0, 500));
    // interromper
    const cb = await until(() => $('[data-a="cancel"]'));
    cb.click();
    ok(/Confirmar/.test(cb.textContent), 'interromper pede confirmação');
    cb.click();
    ok(await until(() => /interrompida/.test(last().querySelector('.as-st').textContent)), 'execução interrompida', $('#agMsg')?.textContent);
    ok((await eng(u1, {op: 'tool', step: 's1'})).cancel === true, 'o motor é avisado no pedido seguinte');
    // continuar a conversa; tarefa pesada
    await until(() => $('[data-a="send"]'));
    type('Agora detecta míldio em tudo');
    ok(await until(() => runId() !== u1 && document.querySelectorAll('.as-me').length === 3), 'a conversa continua com outra instrução', $('#agMsg')?.textContent);
    const u2 = runId(), hs = await eng(u2, {op: 'start'});
    ok(hs.history.length === 1 && hs.history[0].feedback[0] === 'só 3 imagens' && hs.tools.some(t => t.name === 'previous_images'), 'o motor recebe a conversa anterior', JSON.stringify(hs.history));
    const hv = {summary: 'pesado', steps: [{id: 's1', tool: 'dataset_query', args: {limit: 5}}].concat([2, 3, 4, 5, 6, 7].map(i => ({id: 's' + i, tool: 'detect', args: {images: '$s1', prompts: [{text: 'spot', class_id: 1}]}})))};
    await eng(u2, {op: 'plan', planner: 'rules', plan: hv});
    const hb = await until(() => $('[data-a="approve"]'), 20000);
    ok(hb.disabled && $('[data-cf]'), 'tarefa pesada: não se aprova sem confirmar', last().textContent.slice(0, 600));
    $('[data-cf]').click();
    ok(!hb.disabled, 'a confirmação liga o botão');
    hb.click();
    ok(await until(() => /Confirmado por marta/i.test(last().textContent) || /confirmou/.test(main())), 'fica escrito quem confirmou', $('#agMsg')?.textContent);
    (await until(() => $('[data-a="cancel"]'))).click(); $('[data-a="cancel"]').click();
    await until(() => /interrompida/.test(last().querySelector('.as-st').textContent));
    // leitora: vê mas não dá instruções
    window.__uid = 6;
    location.hash = '#/assistant';
    ok(await until(() => /não dar instruções/.test(main())) && !$('#agF'), 'leitora: sem caixa de instruções', main().slice(0, 300));
    location.hash = chat;
    ok(await until(() => $('.as-me')) && !$('[data-a="cancel"], [data-a="edit"], [data-a="dec"], [data-a="archive"]'), 'leitora: vê a conversa, sem botões de acção');
  } catch (e) { R.push({ok: false, name: 'excepção no teste', detail: String(e && e.stack || e)}); }
  finish();
})();
