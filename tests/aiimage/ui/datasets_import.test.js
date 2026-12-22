// Testes da interface: Datasets → Importar. Ligação S3 com sugestões de bucket e de pastas, várias pastas (lote/images,
// lote/annotations, _Manifest.csv) → uma importação por pasta, e envio de um ZIP do computador em partes (com repetição).
// O S3 e o envio são simulados no ui_harness.py; o backend real está em test_io.php.
(async function () {
  'use strict';
  const R = [], out = document.createElement('pre');
  out.id = 'uitest-out'; out.style.display = 'none'; document.body.appendChild(out);
  const ok = (c, name, detail) => R.push({ok: !!c, name, detail: c ? undefined : detail});
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  const until = async (fn, ms = 8000) => { const t0 = Date.now(); while (Date.now() - t0 < ms) { try { const v = fn(); if (v) return v; } catch (e) {} await sleep(50); } return null; };
  const finish = () => { out.textContent = JSON.stringify({done: true, results: R}); window.__uitest = {done: true, results: R}; document.title = 'UITEST DONE'; };
  window.addEventListener('error', e => R.push({ok: false, name: 'erro JavaScript', detail: e.message + ' @' + e.filename + ':' + e.lineno}));
  window.addEventListener('unhandledrejection', e => R.push({ok: false, name: 'promessa rejeitada', detail: String(e.reason && e.reason.stack || e.reason)}));
  const set = (el, v, ev = 'change') => { el.value = v; el.dispatchEvent(new Event(ev, {bubbles: true})); };
  try {
    await until(() => window.AIIMG && window.AIIMG.modules);
    window.__uid = 4;   // marta: investigadora do projecto (pode importar)
    location.hash = '#/datasets';
    const btn = await until(() => document.querySelector('[data-act="ioImport"]'), 10000);
    ok(btn, 'Datasets: botão Importar');
    btn.click();
    let f = await until(() => document.querySelector('#ioF'));
    ok(f, 'diálogo de importação aberto');
    set(f.kind, 's3');
    ok(await until(() => document.querySelectorAll('#ioBk option').length === 2), 'ligação S3: sugere os buckets da ligação', document.querySelector('#ioBk')?.innerHTML);
    set(f.bucket, 'campo');
    ok(await until(() => [...document.querySelectorAll('#ioPx option')].map(o => o.value).join() === 'voos/'), 'bucket escolhido: sugere as pastas da raiz');
    set(f.prefix, 'voos/', 'input');
    const subs = await until(() => document.querySelectorAll('#ioSubs [data-sub]').length === 3 && [...document.querySelectorAll('#ioSubs [data-look]')].every(x => x.textContent) && document.querySelectorAll('#ioSubs [data-sub]'));
    ok(subs, 'prefixo voos/: lista as 3 subpastas e o que cada uma tem', document.querySelector('#ioS3')?.innerHTML);
    ok([...document.querySelectorAll('#ioPx option')].map(o => o.value).join() === 'voos/lote1/,voos/lote2/,voos/docs/', 'sugestões do prefixo: as subpastas');
    const look = n => [...document.querySelectorAll('#ioSubs label')].find(l => l.textContent.includes(n));
    ok(look('lote1').textContent.includes('images/') && look('lote1').textContent.includes('annotations/') && look('lote1').textContent.includes('_manifest.csv'),
       'lote1: images/ · annotations/ · _manifest.csv', look('lote1')?.textContent);
    ok(look('lote1').querySelector('input').checked && look('lote2').querySelector('input').checked && !look('docs').querySelector('input').checked,
       'as pastas com cara de dataset ficam marcadas; docs/ não');
    f.collection_name.value = 'Vindima';
    document.querySelector('[data-a="go"]').click();
    ok(await until(() => (window.__imports || []).length === 2) && await until(() => !document.querySelector('#ioF')?.offsetParent), 'criar: uma importação por pasta marcada e o diálogo fecha', JSON.stringify(window.__imports));
    const [i1, i2] = window.__imports;
    ok(i1.source.kind === 's3' && i1.source.connection_id === 5 && i1.source.bucket === 'campo' && i1.source.prefix === 'voos/lote1/' && i2.source.prefix === 'voos/lote2/',
       'cada importação com o seu prefixo', JSON.stringify(i1.source));
    ok(i1.collection_name === 'Vindima — lote1' && i2.collection_name === 'Vindima — lote2' && i1.name_prefix === 'lote1', 'colecção nova por pasta («Vindima — lote1») e nome original com a pasta');

    // ── ZIP do computador ──
    await sleep(400);
    document.querySelector('[data-act="ioImport"]').click();
    f = await until(() => document.querySelector('#ioF') && !document.querySelector('#ioF').closest('.modal')?.classList.contains('fade') || document.querySelector('#ioF'));
    await sleep(300);
    f = document.querySelector('#ioF');
    set(f.kind, 'archive');
    ok(!f.file.closest('[data-src]').classList.contains('d-none'), 'ZIP/TAR: campo «do teu computador» visível');
    const bytes = new Uint8Array(250000); for (let i = 0; i < bytes.length; i++) bytes[i] = (i * 7) & 255;
    const dt = new DataTransfer(); dt.items.add(new File([bytes], 'lote 3.zip', {type: 'application/zip'}));
    f.file.files = dt.files;
    f.path.value = 'x.zip';
    f.collection_name.value = 'Do computador';
    document.querySelector('[data-a="go"]').click();
    await sleep(100);
    ok(/só uma origem/.test(document.querySelector('#ioMsg').textContent) && !window.__up, 'ficheiro e caminho ao mesmo tempo → pede só uma origem');
    f.path.value = '';
    document.querySelector('[data-a="go"]').click();
    ok(await until(() => window.__up?.done && (window.__imports || []).length === 3, 15000), 'enviado e importação criada', JSON.stringify(window.__up));
    const up = window.__up, ps = up.parts;
    ok(up.start.name === 'lote 3.zip' && up.start.size === 250000 && up.start.project_id > 0, 'início: nome, tamanho e projecto');
    ok(Object.keys(ps).length === 3 && ps[1].size === 100000 && ps[3].size === 50000 && ps[1].ok && ps[2].ok && ps[3].ok && ps[2].first === ((100000 * 7) & 255),
       '3 partes com o tamanho e o SHA-256 certos (a parte 2 começa no byte 100 000)', JSON.stringify(ps));
    ok(up.tries[2] === 2, 'a parte que falhou (502) foi repetida');
    {   // um pedido que fica preso: é cortado e repetido; esgotadas as tentativas, volta-se a tentar só com o que falta
      const A = window.AIIMG, W = A.uploadWait, w0 = {...W}, F = new File([new Uint8Array(250000)], 'preso.zip'), st = () => A.api('io_upload_start', {project_id: 1, name: F.name, size: F.size}), notes = [];
      Object.assign(W, {stall: 200, reply: 200, retry: 1}); window.__hang = {3: 1};
      let r = await A.upload('t', F, st, (n, t) => notes.push(t)); ok(r.ref && notes.some(t => /parte 3: a ligação parou, a repetir/.test(t)), 'parte presa a meio: cortada e repetida', JSON.stringify([...new Set(notes)]));
      window.__hang = {1: 1}; window.__hangUp = true; notes.length = 0; r = await A.upload('t', F, st, (n, t) => notes.push(t)); ok(r.ref && notes.some(t => /sem resposta/.test(t)), 'parte enviada sem resposta: repetida', JSON.stringify([...new Set(notes)]));
      window.__hang = {3: 6}; let er = ''; try { await A.upload('t', F, st, () => {}); } catch (e) { er = e.message; }
      const t1 = window.__up; let first = null; r = await A.upload('t', F, () => { throw new Error('não devia recomeçar'); }, n => { first ??= n; });
      ok(/Parte 3 de 3/.test(er) && r.ref && window.__up === t1 && first === 200000 && t1.tries[1] === 1, 'ao repetir continua do ponto onde parou', JSON.stringify([er, first, t1.tries]));
      Object.assign(W, w0); window.__hang = null; window.__hangUp = false; window.__up = up;
    }
    ok(up.done.parts.length === 3 && up.done.parts.every((p, i) => p.n === i + 1 && p.etag === 'e' + (i + 1)), 'concluir com as 3 partes por ordem');
    const i3 = window.__imports[2];
    ok(i3.source.kind === 'archive' && i3.source.ref === 'ai-derived/uploads/u1/lote 3.zip' && !i3.source.path && i3.collection_name === 'Do computador', 'importa o arquivo enviado (referência no MinIO)', JSON.stringify(i3.source));
    // ── relatório: split pelas pastas da origem, pré-escolhido e enviado ao aplicar ──
    (await until(() => document.querySelector('[data-act="ioReport"]'), 10000)).click();
    const sp = await until(() => document.querySelector('#ioSplit'));
    ok(sp && sp.value === 'folders' && sp.options.length === 5 && /treino 100 · validação 12 · teste 8/.test(document.querySelector('#ioFold').textContent) && /2 com conteúdo igual/.test(document.querySelector('#ioFold').textContent),
       'relatório: split pelas pastas pré-escolhido, com as contagens', document.querySelector('#ioFold')?.textContent);
    document.querySelector('[data-a="apply"]').click();
    ok(await until(() => window.__ioB?.split === 'folders'), 'aplicar envia split=folders', JSON.stringify(window.__ioB));
    await until(() => /Aplicada/.test(document.querySelector('#ioAMsg')?.textContent)); await sleep(600);
    // ── Manual (Projects) actualizado ──
    await sleep(400);
    location.hash = '#/projects';
    const A2 = window.AIIMG, mbtn = await until(() => document.querySelector('[data-act="manual"]'), 10000);
    mbtn.click();
    const mt = await until(() => [...document.querySelectorAll('.modal')].map(m => m.textContent).find(t => t.includes('Manual')));
    ok(mt && mt.includes('Do teu computador') && mt.includes('uma importação por pasta') && mt.includes('_Manifest.csv') && mt.includes('pontos-chave') && mt.includes('pincel'),
       'Manual: ZIP pelo browser, várias pastas S3 e as ferramentas novas do estúdio');
    // ── projecto público: criar, ver o distintivo e ser visto por quem não é colaborador ──
    A2.closeModal(); await sleep(300);
    document.querySelector('[data-act="new"]').click();
    const pf = await until(() => document.querySelector('#pjForm'));
    ok(pf && !pf.public.checked, 'novo projecto: opção Público, desligada por omissão');
    pf.name.value = 'Aberto a todos'; pf.public.checked = true;
    document.querySelector('[data-a="save"]').click();
    ok(await until(() => /Aberto a todos/.test(document.querySelector('h4.mb-0')?.textContent) && document.querySelector('.bi-globe')), 'criado e marcado como público');
    // ── apagar uma colecção: pede o nome e diz o que implica ──
    const pid = (await A2.api('projects')).projects.find(p => p.name === 'Aberto a todos').id;
    const cid = (await A2.api('collection_save', {project_id: pid, name: 'Errada'})).id;
    location.hash = '#/datasets?collection=' + cid;
    (await until(() => document.querySelector('[data-act="delColl"]'))).click();
    const cf = await until(() => document.querySelector('.modal.show #dsConf'));
    document.querySelector('[data-a="go"]').click();
    ok(await until(() => /Escreve o nome/.test(document.querySelector('#dsDMsg').textContent)), 'apagar colecção: sem o nome não apaga');
    cf.value = 'Errada'; document.querySelector('[data-a="go"]').click();
    ok(await until(() => location.hash.includes('list')) && !(await A2.api('ds_overview')).collections.some(c => c.id === cid), 'colecção apagada e volta à lista');
    window.__uid = 6;   // sofia: não é colaboradora
    const seen = (await A2.api('projects')).projects.find(p => p.name === 'Aberto a todos');
    ok(seen && seen.role === 'researcher' && seen.public, 'quem não é colaborador vê-o como investigador', JSON.stringify(seen));
  } catch (e) { R.push({ok: false, name: 'excepção no teste', detail: String(e && e.stack || e)}); }
  finish();
})();
