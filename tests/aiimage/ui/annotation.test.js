// Testes automáticos da interface do Annotation Studio (corridos por tests/aiimage/test_ui.py num Chrome/Edge sem janela, sobre o ui_harness.py).
// Usam eventos reais (pointer, roda, teclado) no canvas do Konva e a API real do PK (projects_cli.php sobre SQLite). Resultado em <pre id="uitest-out">.
(async function () {
  'use strict';
  const R = [], out = document.createElement('pre');
  out.id = 'uitest-out'; out.style.display = 'none'; document.body.appendChild(out);
  const ok = (c, name, detail) => R.push({ok: !!c, name, detail: c ? undefined : detail});
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  const until = async (fn, ms = 8000) => { const t0 = Date.now(); while (Date.now() - t0 < ms) { try { const v = fn(); if (v) return v; } catch (e) {} await sleep(50); } return null; };
  const finish = () => { out.textContent = JSON.stringify({done: true, results: R}); window.__uitest = {done: true, results: R}; document.title = 'UITEST DONE'; };
  window.addEventListener('error', e => R.push({ok: false, name: 'erro JavaScript', detail: e.message + ' @' + e.lineno}));
  try {
    const A = await until(() => window.AIIMG && window.AIIMG.modules);
    location.hash = '#/annotation?version=1';
    const M = await until(() => window.AIIMG.modules.annotation, 10000);
    ok(M, 'módulo carregado');
    const T = M.__test;
    const S = () => T.state();
    ok(await until(() => window.Konva, 15000), 'Konva.js carregado (jsdelivr)', 'sem rede para o CDN?');
    ok(await until(() => S().W && document.querySelector('#asSt canvas'), 15000), 'imagem aberta com o canvas');
    const st0 = S();
    ok(st0.W === 6000 && st0.H === 4000, 'referencial: dimensões da imagem original (6000×4000), não as da pré-visualização', JSON.stringify([st0.W, st0.H]));
    ok(st0.doc.anns.length === 5, 'anotações existentes carregadas (caixa, polígono, caixa orientada, máscara, pontos)', st0.doc.anns.length);
    const content = () => T.stage().content;
    // como um browser real: cada pointer* é seguido do mouse* correspondente
    const ptr = (type, x, y, extra = {}) => {
      const o = Object.assign({bubbles: true, cancelable: true, view: window, clientX: x, clientY: y, button: 0, buttons: type === 'pointerup' ? 0 : 1}, extra);
      content().dispatchEvent(new PointerEvent(type, Object.assign({pointerId: 1, pointerType: 'mouse', isPrimary: true}, o)));
      content().dispatchEvent(new MouseEvent(type.replace('pointer', 'mouse'), o));
    };
    const drag = async (p0, p1, extra) => { ptr('pointerdown', p0.x, p0.y, extra); await sleep(20); for (let k = 1; k <= 5; k++) { ptr('pointermove', p0.x + (p1.x - p0.x) * k / 5, p0.y + (p1.y - p0.y) * k / 5, extra); await sleep(10); } ptr('pointerup', p1.x, p1.y, extra); await sleep(50); };
    const key = (k, o = {}) => document.dispatchEvent(new KeyboardEvent('keydown', Object.assign({key: k, bubbles: true, cancelable: true}, o)));
    const closeModal = async () => {   // o Bootstrap ignora hide() durante a animação de abertura
      await until(() => document.getElementById('aiModal').classList.contains('show'), 3000); await sleep(400);
      AIIMG.closeModal(); await until(() => !document.getElementById('aiModal').classList.contains('show'), 3000); await sleep(400);
    };
    const saved = () => until(() => S().status === 'saved' && !document.querySelector('#asSave')?.textContent.includes('A guardar'), 10000);

    // ── zoom (roda) à volta do cursor e mão ──
    const s1 = S().scale, p = T.toScreen(3000, 2000);
    content().dispatchEvent(new WheelEvent('wheel', {bubbles: true, cancelable: true, clientX: p.x, clientY: p.y, deltaY: -300}));
    await sleep(100);
    const p2 = T.toScreen(3000, 2000);
    ok(S().scale > s1 * 1.3 && Math.abs(p2.x - p.x) < 1 && Math.abs(p2.y - p.y) < 1, 'zoom com a roda: aproxima e o ponto debaixo do cursor fica no sítio', JSON.stringify([s1, S().scale, p, p2]));
    key('h'); const pos0 = S().pos;
    await drag({x: p.x, y: p.y}, {x: p.x + 80, y: p.y + 40});
    ok(Math.abs(S().pos.x - pos0.x - 80) < 1 && Math.abs(S().pos.y - pos0.y - 40) < 1, 'mão (H): arrastar move a imagem', JSON.stringify([pos0, S().pos]));
    key('f');
    ok(Math.abs(S().scale - s1) < 1e-6, 'F ajusta à janela');

    // ── desenhar uma caixa: coordenadas em píxeis da imagem original ──
    key('b');
    ok(S().tool === 'box', 'B: ferramenta caixa');
    await drag(T.toScreen(1000, 1000), T.toScreen(2000, 1800));
    let s = S(), nb = s.doc.anns.find(a => a.type === 'bbox' && !a.revision);
    const tol = 1.5 / s.scale;
    ok(nb && Math.abs(nb.bbox.x - 1000) < tol && Math.abs(nb.bbox.y - 1000) < tol && Math.abs(nb.bbox.w - 1000) < tol && Math.abs(nb.bbox.h - 800) < tol,
       'caixa desenhada fica em píxeis originais (1000,1000 · 1000×800)', JSON.stringify(nb?.bbox));
    ok(nb && nb.class.id === 0 && s.selId === nb.id && s.status === 'dirty', 'caixa da classe activa, seleccionada, por guardar');
    ok(localStorage.getItem('aiAS:1:' + s.sha), 'cópia local gravada antes de o servidor confirmar');
    await drag(T.toScreen(100, 100), T.toScreen(100.2, 100.2));
    ok(S().doc.anns.length === 6, 'clique sem arrastar não cria caixa');
    // undo / redo
    key('z', {ctrlKey: true});
    ok(S().doc.anns.length === 5 && S().redo === 1, 'Ctrl+Z desfaz');
    key('y', {ctrlKey: true});
    ok(S().doc.anns.length === 6, 'Ctrl+Y refaz');
    key('z', {ctrlKey: true}); key('Z', {ctrlKey: true, shiftKey: true});
    ok(S().doc.anns.length === 6, 'Ctrl+Shift+Z refaz');
    // gravação automática
    ok(await saved(), 'gravação automática', S().status);
    s = S();
    const sv = s.server.anns.find(a => a.id === nb.id);
    ok(sv && sv.revision === 1 && sv.origin === 'human' && sv.author?.id === 5 && Math.abs(sv.bbox.x - 1000) < tol, 'no servidor: revisão 1, humana, do autor, mesmas coordenadas', JSON.stringify(sv));
    ok(!localStorage.getItem('aiAS:1:' + s.sha), 'cópia local apagada depois de o servidor confirmar');

    // ── seleccionar, mudar a classe, atributos, mover, retirar ──
    key('v');
    const c = T.toScreen(1500, 1400);
    ptr('pointerdown', c.x, c.y); ptr('pointerup', c.x, c.y); await sleep(50);
    ok(S().selId === nb.id, 'V + clique selecciona a caixa');
    key('2');
    ok(S().doc.anns.find(a => a.id === nb.id).class.id === 1 && S().activeClass === 1, '2: muda a classe da seleccionada (e a activa)');
    key('ArrowRight', {shiftKey: true});
    ok(Math.abs(S().doc.anns.find(a => a.id === nb.id).bbox.x - 1010) < tol, 'Shift+→ move a caixa 10 px (originais)');
    key('1');
    const sel = document.querySelector('[data-attr="oclusao"]');
    if (sel) { sel.value = 'parcial'; sel.dispatchEvent(new Event('change', {bubbles: true})); }
    ok(sel && S().doc.anns.find(a => a.id === nb.id).attributes?.oclusao === 'parcial', 'atributo da ontologia (lista de valores) editado no painel');
    await drag(T.toScreen(1500, 1400), T.toScreen(1700, 1500));
    const mv = S().doc.anns.find(a => a.id === nb.id).bbox;
    ok(Math.abs(mv.x - 1210) < 3 * tol && Math.abs(mv.y - 1100) < 3 * tol && Math.abs(mv.w - 1000) < tol, 'arrastar a caixa move-a (tamanho igual)', JSON.stringify(mv));
    ok(await saved(), 'alterações gravadas');
    ok(S().server.anns.find(a => a.id === nb.id)?.revision >= 2, 'cada gravação é uma revisão nova', JSON.stringify(S().server.anns.find(a => a.id === nb.id)));
    key('Delete');
    ok(!S().doc.anns.some(a => a.id === nb.id), 'Del retira a caixa', JSON.stringify({sel: S().selId, nb: nb.id}));
    ok(await saved() && !S().server.anns.some(a => a.id === nb.id), 'retirada gravada (revisão «rejected» no servidor)');

    // ── classificação da imagem ──
    const cb = document.querySelector('[data-icls="2"]');
    cb.checked = true; cb.dispatchEvent(new Event('change', {bubbles: true}));
    ok(S().doc.anns.some(a => a.type === 'classification' && a.class.id === 2), 'classificação da imagem (míldio inicial)');
    ok(await saved() && S().server.anns.some(a => a.type === 'classification' && a.class.id === 2), 'classificação gravada');

    // ── concorrência: outra pessoa grava a mesma imagem ──
    const me = window.__uid, base = (await AIIMG.api('as_image', null, {version_id: 1, sha256: S().sha})).state;
    window.__uid = 4;
    const other = await AIIMG.api('as_save', {version_id: 1, sha256: S().sha, base, width: 6000, height: 4000, upsert: [{id: 'outra1', type: 'bbox', class: {id: 0}, bbox: {x: 10, y: 10, w: 100, h: 100}}]});
    window.__uid = me;
    ok(other.ok, 'outra pessoa (marta) grava a mesma imagem');
    key('b');
    await drag(T.toScreen(4000, 3000), T.toScreen(4500, 3500));
    ok(await until(() => S().status === 'conflict', 8000), 'a minha gravação dá conflito (não sobrescreve a dela)', S().status);
    ok(/marta/.test(document.querySelector('#asR').textContent), 'o painel diz quem alterou');
    document.querySelector('[data-cf="force"]').click();
    ok(await saved(), 'gravar as minhas por cima');
    ok(S().server.anns.some(a => a.id === 'outra1') && S().server.anns.filter(a => a.type === 'bbox' && a.author?.id === 5).length >= 2, 'ficam as duas: a caixa dela e a minha');

    // ── recuperação de trabalho não guardado (servidor em baixo) ──
    const realApi = AIIMG.api;
    AIIMG.api = (a, ...r) => a === 'as_save' ? Promise.reject(new Error('rede em baixo (simulado)')) : realApi.call(AIIMG, a, ...r);
    key('v'); const n0 = S().doc.anns.length;
    key('b'); await drag(T.toScreen(300, 2500), T.toScreen(900, 3200));
    ok(await until(() => S().status === 'error', 8000), 'falha a gravar → estado «erro», cópia local guardada', S().status);
    const shaA = S().sha;
    ok(JSON.parse(localStorage.getItem('aiAS:1:' + shaA) || 'null')?.doc.anns.length === n0 + 1, 'a cópia local tem a caixa não gravada');
    window.confirm = () => true;
    key('d');
    ok(await until(() => S().sha !== shaA && S().W, 10000), 'D: imagem seguinte (aceitando sair com a cópia local)');
    AIIMG.api = realApi;
    key('a');
    ok(await until(() => S().sha === shaA && document.querySelector('#asRec'), 10000), 'ao voltar: aviso de alterações não guardadas', JSON.stringify({sha: S().sha, shaA, st: S().status, ls: !!localStorage.getItem('aiAS:1:' + shaA), msg: document.querySelector('#asMsg')?.textContent}));
    document.querySelector('[data-rec="1"]').click();
    ok(S().doc.anns.length === n0 + 1, 'Recuperar repõe a caixa');
    ok(await saved() && S().server.anns.length === n0 + 1, 'e grava-a');

    // ── imagem completamente vazia (sem modelos) ──
    let tries = 0;
    while ((S().doc.anns.length || S().doc.cov) && tries++ < 8) { key('d'); await until(() => !document.querySelector('#asSt .ai-as-msg')?.textContent.includes('A carregar') && S().W, 8000); await sleep(300); }
    ok(!S().doc.anns.length && !S().doc.cov, 'imagem sem anotações nem estado', JSON.stringify([S().doc.anns.length, S().doc.cov]));
    key('e');
    ok(S().doc.cov === 'empty', 'E: «sem objectos»');
    ok(await saved() && S().server.cov === 'empty', 'gravada como verificada sem objectos');
    const q = document.querySelector('#asQ .it.on .dot');
    ok(q && q.style.background.includes('13, 202, 240') || q?.getAttribute('style').includes('#0dcaf0'), 'a fila mostra o novo estado');

    // ── histórico e atalhos ──
    document.querySelector('[data-act="hist"]').click();
    ok(await until(() => /Gravações/.test(document.getElementById('aiModalBody').textContent) && /sem objectos/.test(document.getElementById('aiModalBody').textContent), 6000), 'histórico da imagem');
    await closeModal();
    key('?');
    ok(await until(() => /Ctrl\+Z/.test(document.getElementById('aiModalBody').textContent), 3000), '? mostra os atalhos');
    await closeModal();

    // ── leitor: só consulta (o servidor recusa, a interface não deixa desenhar) ──
    window.__uid = 6;
    key('a');
    await until(() => document.querySelector('[data-tool="box"]')?.disabled, 8000);
    ok(document.querySelector('[data-tool="box"]')?.disabled && /Só consulta/.test(document.querySelector('#asR').textContent), 'leitor: ferramentas de edição desactivadas',
       JSON.stringify({st: S(), right: document.querySelector('#asR')?.textContent.slice(0, 120), msg: document.querySelector('#asMsg')?.textContent}).slice(0, 900));
    const nr = S().doc.anns.length;
    key('b'); await drag(T.toScreen(100, 100), T.toScreen(900, 900));
    ok(S().doc.anns.length === nr && S().status === 'saved', 'leitor: arrastar não cria anotações');
    window.__uid = me;
  } catch (e) { R.push({ok: false, name: 'excepção no teste', detail: String(e && e.stack || e)}); }
  finish();
})();
