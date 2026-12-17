// Testes automáticos da interface do Annotation Studio — 2.ª versão: polígonos (vértices, buracos), caixas orientadas, pontos-chave,
// pincel/borracha (máscaras de instância e mapa semântico), unir/separar, camadas, tiles e uma imagem com centenas de objectos.
// Corridos por tests/aiimage/test_ui.py (Chrome/Edge sem janela sobre o ui_harness.py, depois de annotation.test.js). Eventos reais no canvas.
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
  try {
    await until(() => window.AIIMG && window.AIIMG.modules);
    location.hash = '#/annotation?version=1';
    const M = await until(() => window.AIIMG.modules.annotation, 10000);
    const T = M.__test, S = () => T.state();
    ok(await until(() => window.Konva && window.AIIMG_RASTER && S().W, 20000), 'estúdio aberto (Konva.js e annotation_raster.js carregados)');
    const content = () => T.stage().content;
    const ptr = (type, x, y, extra = {}) => {
      const o = Object.assign({bubbles: true, cancelable: true, view: window, clientX: x, clientY: y, button: 0, buttons: type === 'pointerup' ? 0 : 1}, extra);
      content().dispatchEvent(new PointerEvent(type, Object.assign({pointerId: 1, pointerType: 'mouse', isPrimary: true}, o)));
      content().dispatchEvent(new MouseEvent(type.replace('pointer', 'mouse'), o));
    };
    const click = async (p, extra) => { ptr('pointerdown', p.x, p.y, extra); ptr('pointerup', p.x, p.y, extra); await sleep(40); };
    const drag = async (p0, p1, extra, steps = 6) => { ptr('pointerdown', p0.x, p0.y, extra); await sleep(20); for (let k = 1; k <= steps; k++) { ptr('pointermove', p0.x + (p1.x - p0.x) * k / steps, p0.y + (p1.y - p0.y) * k / steps, extra); await sleep(10); } ptr('pointerup', p1.x, p1.y, extra); await sleep(60); };
    const key = (k, o = {}) => document.dispatchEvent(new KeyboardEvent('keydown', Object.assign({key: k, bubbles: true, cancelable: true}, o)));
    const at = (x, y) => T.toScreen(x, y);
    const saved = () => until(() => S().status === 'saved', 15000);
    // espera pela imagem certa (o estúdio muda «cur» logo, mas a imagem e o canvas chegam depois)
    const open = async i => { const sha = T.queue()[i]; document.querySelector(`[data-qi="${i}"]`).click(); return until(() => S().cur === i && S().sha === sha && S().W && T.stage()?.container().isConnected && !S().drafting, 10000); };
    const ann = id => S().doc.anns.find(a => a.id === id);
    const near = (a, b, tol) => Math.abs(a - b) <= tol;
    const cls = [...document.querySelectorAll('[data-cls]')].map(e => +e.dataset.cls);

    // ── polígono, buraco e vértices ──
    ok(await open(10), 'imagem 11 aberta');
    const tol = () => 2 / S().scale;
    key('p');
    ok(S().tool === 'poly', 'P: ferramenta polígono');
    for (const [x, y] of [[1000, 1000], [2000, 1000], [2000, 2000], [1000, 2000]]) await click(at(x, y));
    ok(S().drafting && !S().doc.anns.some(a => a.type === 'polygon'), 'cada clique é um vértice (ainda por fechar)');
    key('Enter');
    let pg = S().doc.anns.find(a => a.type === 'polygon');
    ok(pg && pg.polygons[0].outer.length === 4 && near(pg.polygons[0].outer[2][0], 2000, tol()) && near(pg.polygons[0].outer[2][1], 2000, tol()) && S().selId === pg.id,
       'Enter fecha o polígono, em píxeis originais, seleccionado', JSON.stringify(pg));
    key('P', {shiftKey: true});
    ok(S().tool === 'hole', 'Shift+P: buraco no polígono seleccionado');
    for (const [x, y] of [[1300, 1300], [1700, 1300], [1500, 1700], [1300, 1300]]) await click(at(x, y));
    pg = ann(pg.id);
    ok(pg.polygons[0].holes?.length === 1 && pg.polygons[0].holes[0].length === 3, 'clicar no 1.º ponto fecha o buraco', JSON.stringify(pg.polygons));
    key('v');
    await sleep(80);
    ok(T.handles().length === 7, 'V: pegas nos 4 vértices e nos 3 do buraco', T.handles().length);
    await drag(at(1000, 1000), at(900, 900));
    pg = ann(pg.id);
    ok(near(pg.polygons[0].outer[0][0], 900, 3 * tol()) && near(pg.polygons[0].outer[0][1], 900, 3 * tol()) && near(pg.polygons[0].outer[1][0], 2000, tol()), 'arrastar um vértice move só esse vértice', JSON.stringify(pg.polygons[0].outer));
    await click(at(1990, 1500)); await click(at(1990, 1500));
    pg = ann(pg.id);
    ok(pg.polygons[0].outer.length === 5 && near(pg.polygons[0].outer[2][0], 1990, 3 * tol()), 'duplo clique perto de uma aresta acrescenta um vértice nessa aresta', JSON.stringify(pg.polygons[0].outer));
    await sleep(80);
    await click(at(2000, 1000), {altKey: true});
    pg = ann(pg.id);
    ok(pg.polygons[0].outer.length === 4, 'Alt+clique num vértice retira-o', JSON.stringify(pg.polygons[0].outer));
    const before = JSON.stringify(pg.polygons);
    await drag(at(1150, 1800), at(1250, 1850));
    pg = ann(pg.id);
    const o0 = JSON.parse(before)[0].outer[0];
    ok(near(pg.polygons[0].outer[0][0], o0[0] + 100, 3 * tol()) && near(pg.polygons[0].holes[0][0][1], JSON.parse(before)[0].holes[0][0][1] + 50, 3 * tol()), 'arrastar o polígono move vértices e buraco', JSON.stringify(pg.polygons));
    key('ArrowRight', {shiftKey: true});
    ok(near(ann(pg.id).polygons[0].outer[0][0], pg.polygons[0].outer[0][0] + 10, 0.01), 'Shift+→ move o polígono 10 px');
    key('z', {ctrlKey: true});
    ok(JSON.stringify(ann(pg.id).polygons) === JSON.stringify(pg.polygons), 'Ctrl+Z desfaz o movimento');
    const pgId = pg.id;

    // ── caixa orientada: desenhar e rodar com a pega do Transformer ──
    key('Escape'); key('o');
    await drag(at(3000, 1000), at(4000, 1500));
    let ob = S().doc.anns.find(a => a.type === 'obbox');
    ok(ob && near(ob.obbox.cx, 3500, tol()) && near(ob.obbox.w, 1000, tol()) && near(ob.obbox.h, 500, tol()) && ob.obbox.angle === 0, 'O: caixa orientada (centro, largura, altura, 0°)', JSON.stringify(ob));
    key('v');
    await sleep(80);
    const rot = T.transformer().findOne('.rotater'), rect = content().getBoundingClientRect(), rp = rot.getAbsolutePosition(), c = at(3500, 1250);
    ok(T.transformer().nodes().length === 1 && T.transformer().rotateEnabled(), 'Transformer com rotação na caixa orientada');
    const r0 = {x: rect.left + rp.x, y: rect.top + rp.y}, dist = Math.hypot(r0.x - c.x, r0.y - c.y);
    await drag(r0, {x: c.x + dist, y: c.y}, {}, 10);
    ob = ann(ob.id);
    ok(near(Math.abs(ob.obbox.angle), 90, 4) && near(ob.obbox.cx, 3500, 5 * tol()) && near(ob.obbox.w, 1000, 5 * tol()), 'rodar 90° pela pega: ângulo em graus no sentido horário, centro e tamanho iguais', JSON.stringify(ob.obbox));

    // ── pontos-chave ──
    key('Escape'); key('k');
    for (const [x, y] of [[5000, 500], [5200, 600], [5400, 700]]) await click(at(x, y));
    let kp = S().doc.anns.find(a => a.type === 'keypoints');
    ok(kp && kp.keypoints.map(p => p.name).join() === 'p1,p2,p3' && kp.keypoints.every(p => p.v === 2) && near(kp.keypoints[2].x, 5400, tol()), 'K: cada clique marca um ponto (p1, p2, p3)', JSON.stringify(kp));
    key('Enter');
    await click(at(5000, 1500));
    const kp2 = S().doc.anns.filter(a => a.type === 'keypoints').find(a => a.id !== kp.id);
    ok(kp2 && kp2.keypoints.length === 3 && kp2.keypoints.map(p => p.v).join() === '2,0,0', 'nova anotação da mesma classe usa os nomes da anterior (os por marcar ficam v = 0)', JSON.stringify(kp2));
    await click(at(5200, 1600));
    ok(ann(kp2.id).keypoints[1].v === 2 && near(ann(kp2.id).keypoints[1].x, 5200, tol()), 'o clique seguinte marca o ponto seguinte (p2)');
    key('Enter');
    key('v');
    document.querySelector(`[data-ann="${kp.id}"]`).click();
    await sleep(50);
    const vs = document.querySelector('[data-kpv="1"]');
    vs.value = '1'; vs.dispatchEvent(new Event('change', {bubbles: true}));
    ok(ann(kp.id).keypoints[1].v === 1, 'painel: ponto p2 marcado como oculto (v = 1)');
    await sleep(80);
    const dbg = {sel: S().selId, tool: S().tool, handles: T.handles().map(h => [Math.round(h.x()), Math.round(h.y()), h.getLayer()?.name?.()]), hit: (() => { const r = content().getBoundingClientRect(), p = at(5000.12, 500.06); const n = T.stage().getIntersection({x: p.x - r.left, y: p.y - r.top}); return n && (n.className + ':' + n.getLayer().index); })()};
    await drag(at(5000, 500), at(5050, 520));
    ok(near(ann(kp.id).keypoints[0].x, 5050, 3 * tol()) && near(ann(kp.id).keypoints[1].x, 5200, tol()), 'arrastar a pega de um ponto move só esse ponto', JSON.stringify({k: ann(kp.id).keypoints, dbg}));

    // ── pincel, borracha, separar e unir (máscaras de instância) ──
    key('Escape'); key('r');
    ok(S().tool === 'brush' && S().view.target === 'mask', 'R: pincel em máscaras de instância');
    await drag(at(1000, 3000), at(2000, 3000));
    let mk = S().doc.anns.find(a => a.type === 'mask');
    let Rm = mk && T.raster(mk.id);
    ok(Rm && Rm.get(1500, 3000) === 1 && Rm.get(1500, 3400) === 0 && S().selId === mk.id && mk.bbox && near(mk.bbox.x, 1000 - 16 / S().scale, 6), 'traço do pincel → máscara nova (píxeis originais), seleccionada', JSON.stringify(mk));
    await drag(at(1000, 3500), at(2000, 3500));
    Rm = T.raster(mk.id);
    ok(S().doc.anns.filter(a => a.type === 'mask').length === 1 && Rm.get(1500, 3500) === 1 && Rm.get(1500, 3000) === 1, 'com a máscara seleccionada, o pincel acrescenta-lhe píxeis');
    key('U', {shiftKey: true});
    let masks = S().doc.anns.filter(a => a.type === 'mask');
    ok(masks.length === 2 && T.raster(masks[0].id).get(1500, 3000) !== T.raster(masks[1].id).get(1500, 3000), 'Shift+U separa as regiões ligadas em máscaras', masks.length);
    key('v');
    await click(at(1500, 3000)); await click(at(1500, 3500), {shiftKey: true});
    ok(S().sel.length === 2, 'clique e Shift+clique em máscaras: duas seleccionadas', JSON.stringify(S().sel));
    key('u');
    masks = S().doc.anns.filter(a => a.type === 'mask');
    ok(masks.length === 1 && T.raster(masks[0].id).get(1500, 3000) === 1 && T.raster(masks[0].id).get(1500, 3500) === 1, 'U une-as numa só máscara');
    mk = masks[0];
    const area0 = T.raster(mk.id).area();
    key('x');
    await drag(at(1500, 2700), at(1500, 3800));
    Rm = T.raster(mk.id);
    ok(Rm.get(1500, 3000) === 0 && Rm.get(1200, 3000) === 1 && Rm.area() < area0, 'X: a borracha apaga da máscara seleccionada');
    key('z', {ctrlKey: true});
    ok(T.raster(mk.id).get(1500, 3000) === 1 && T.raster(mk.id).area() === area0, 'Ctrl+Z repõe os píxeis apagados');
    key('y', {ctrlKey: true});
    ok(T.raster(mk.id).get(1500, 3000) === 0, 'Ctrl+Y volta a apagar');

    // ── mapa semântico ──
    key('Escape'); key('m'); key('r');
    ok(S().tool === 'brush' && S().view.target === 'sem', 'M: o pincel passa a pintar o mapa semântico');
    key('2');
    await drag(at(3000, 3000), at(4200, 3000));
    key('3');
    await drag(at(3000, 3500), at(4200, 3500));
    let sm = S().doc.anns.find(a => a.type === 'semantic'), Rs = sm && T.raster(sm.id);
    const v1 = Rs?.get(3500, 3000), v2 = Rs?.get(3500, 3500);
    ok(sm && v1 && v2 && v1 !== v2 && sm.labels[v1] === cls[1] && sm.labels[v2] === cls[2] && sm.labels['0'] === null && !sm.class, 'duas classes no mapa semântico (valor do píxel → classe em labels)', JSON.stringify(sm?.labels));
    key('x');
    await drag(at(3600, 2800), at(3600, 3700));
    Rs = T.raster(sm.id);
    ok(Rs.get(3600, 3000) === 0 && Rs.get(3200, 3000) === v1, 'borracha no mapa semântico: volta a «sem etiqueta»');
    ok(await saved(), 'tudo gravado (polígono, caixa orientada, pontos, máscara, mapa semântico)', S().status);
    let srv = S().server.anns;
    const smS = srv.find(a => a.type === 'semantic'), mkS = srv.find(a => a.type === 'mask');
    ok(smS?.mask?.ref && smS.mask.sha256 && !smS.mask.data && mkS?.mask?.counts && mkS.mask.counts.reduce((p, q) => p + q, 0) === 6000 * 4000,
       'no servidor: semântica em PNG no MinIO (ref) e a máscara em RLE do tamanho da imagem', JSON.stringify({sm: smS?.mask, mk: mkS && {n: mkS.mask.counts?.length, ref: mkS.mask.ref}}));
    ok(srv.find(a => a.type === 'polygon')?.polygons[0].holes?.length === 1 && srv.find(a => a.type === 'obbox') && srv.filter(a => a.type === 'keypoints').length === 2, 'polígono com buraco, caixa orientada e pontos-chave no servidor');
    ok(S().doc.anns.every(a => srv.includes(a) || srv.some(s => s.id === a.id)) && S().status === 'saved', 'depois de gravar não há nada pendente (sem gravações em ciclo)');
    await sleep(2000);
    ok(S().status === 'saved' && S().undo > 0, 'continua guardado 2 s depois');
    // reabrir: o RLE decodifica-se aqui e o PNG vem do MinIO pelo PK (as_mask)
    const mkArea = T.raster(mk.id).area();
    const q = T.queue();
    key('d'); await until(() => S().sha === q[11] && S().W, 10000);
    key('a'); await until(() => S().sha === q[10] && S().W, 10000);
    ok(await until(() => { const s = S().doc.anns.find(a => a.type === 'semantic'); return s && T.raster(s.id); }, 10000), 'reabrir: o mapa semântico volta do MinIO');
    sm = S().doc.anns.find(a => a.type === 'semantic'); Rs = T.raster(sm.id);
    ok(Rs.get(3200, 3000) === v1 && Rs.get(3200, 3500) === v2 && Rs.get(3600, 3000) === 0 && Rs.get(3500, 2000) === 0, 'mesmos valores píxel a píxel depois de PNG → MinIO → PNG');
    mk = S().doc.anns.find(a => a.type === 'mask');
    ok(T.raster(mk.id)?.area() === mkArea, 'a máscara de instância reabre com os mesmos píxeis');
    ok(S().status === 'saved', 'abrir não cria alterações');

    // ── camadas ──
    const lay = k => document.querySelector(`[data-layer="${k}"]`);
    lay('mask').checked = false; lay('mask').dispatchEvent(new Event('change', {bubbles: true}));
    ok(!T.layers().mask.visible() && T.layers().poly.visible(), 'esconder a camada das máscaras (as outras ficam)');
    key('v');
    await click(at(1200, 3000));
    ok(S().selId !== mk.id, 'camada escondida: clicar não selecciona a máscara');
    lay('mask').checked = true; lay('mask').dispatchEvent(new Event('change', {bubbles: true}));
    await click(at(1200, 3000));
    ok(S().selId === mk.id, 'camada visível de novo: o clique selecciona-a');
    const op = document.querySelector('[data-opacity="sem"]');
    op.value = '0.8'; op.dispatchEvent(new Event('input', {bubbles: true}));
    ok(near(T.layers().sem.opacity(), 0.8, 0.01) && S().view.opacity.sem === 0.8, 'opacidade do mapa semântico');
    lay('poly').checked = false; lay('poly').dispatchEvent(new Event('change', {bubbles: true}));
    key('p');
    ok(S().tool === 'poly' && T.layers().poly.visible(), 'escolher a ferramenta polígono mostra a camada dos polígonos');

    // ── polígono → máscara ──
    key('v');
    document.querySelector(`[data-ann="${pgId}"]`).click();
    await sleep(50);
    document.querySelector('[data-act="tomask"]').click();
    const cm = S().doc.anns.find(a => a.type === 'mask' && a.id !== mk.id);
    ok(!ann(pgId) && cm && T.raster(cm.id).get(1150, 1150) === 1 && T.raster(cm.id).get(1550, 1450) === 0, 'converter o polígono em máscara (o buraco fica vazio)');
    ok(await saved(), 'gravado');

    // ── tiles: só os visíveis, no nível do zoom ──
    ok(await open(2), 'imagem 3 (tem pirâmide de tiles)');
    await sleep(300);
    ok(!S().tiles?.on, 'ajustada à janela: chega a pré-visualização (sem tiles)', JSON.stringify(S().tiles));
    const cen = at(3000, 2000);
    for (let i = 0; i < 12 && S().scale < 1; i++) { content().dispatchEvent(new WheelEvent('wheel', {bubbles: true, cancelable: true, clientX: cen.x, clientY: cen.y, deltaY: -400})); await sleep(60); }
    await sleep(100);
    ok(await until(() => S().tiles?.on && S().tiles.scale === Math.round(S().scale * 100) / 100 && S().tiles.loaded === S().tiles.want && S().tiles.want > 0, 25000), 'ao aproximar: tiles do nível do zoom, todos os visíveis carregados', JSON.stringify(S().tiles));
    const ts = S().tiles;
    ok(ts.z === ts.levels - 1 && ts.want <= 12, `a 100%: o nível original e só os tiles visíveis (${ts.want} de ${12 * 8})`, JSON.stringify(ts));
    key('f');
    await sleep(150);
    content().dispatchEvent(new WheelEvent('wheel', {bubbles: true, cancelable: true, clientX: cen.x, clientY: cen.y, deltaY: -700}));
    ok(await until(() => S().tiles?.on && S().tiles.z < S().tiles.levels - 1, 4000), 'a meio zoom: um nível intermédio da pirâmide', JSON.stringify(S().tiles));
    key('f');

    // ── centenas de objectos ──
    const it12 = (await AIIMG.api('ex_query', null, {version_id: 1, f: '{}', after: 0, limit: 20})).items[12];
    const im = await AIIMG.api('as_image', null, {version_id: 1, sha256: it12.sha256});
    const up = [];
    for (let i = 0; i < 300; i++) up.push({id: 'mb' + i, type: 'bbox', class: {id: cls[i % 3]}, bbox: {x: 20 * (i % 25) * 10, y: 180 * Math.floor(i / 25) + 50, w: 150, h: 120}});
    for (let i = 0; i < 100; i++) { const x = 300 + 55 * (i % 100), y = 2400 + 300 * Math.floor(i / 20); up.push({id: 'mp' + i, type: 'polygon', class: {id: cls[1]}, polygons: [{outer: [[x, y], [x + 40, y], [x + 40, y + 200], [x, y + 200]]}]}); }
    for (let i = 0; i < 50; i++) { const x0 = 100 + 110 * i, y0 = 3800, W = 6000, counts = []; let pos = 0; for (let y = y0; y < y0 + 60; y++) { counts.push(y * W + x0 - pos, 80); pos = y * W + x0 + 80; } counts.push(W * 4000 - pos); up.push({id: 'mm' + i, type: 'mask', class: {id: cls[0]}, mask: {encoding: 'rle', size: [4000, 6000], counts}}); }
    const sv = await AIIMG.api('as_save', {version_id: 1, sha256: it12.sha256, base: im.state, width: 6000, height: 4000, upsert: up});
    ok(sv.ok && sv.summary.created === 450, '450 anotações gravadas pela API (300 caixas, 100 polígonos, 50 máscaras)', JSON.stringify(sv.summary));
    const t0 = performance.now();
    await open(12);
    await until(() => S().nodes >= 450 && S().doc.anns.filter(a => a.type === 'mask').every(a => a._r), 10000);
    const tOpen = performance.now() - t0;
    ok(S().nodes >= 450 && tOpen < 4000, `abrir com 450 objectos: ${Math.round(tOpen)} ms (máscaras incluídas)`, tOpen);
    const t1 = performance.now(); T.stage().draw(); const tDraw = performance.now() - t1;
    ok(tDraw < 250, `redesenhar tudo: ${Math.round(tDraw)} ms`, tDraw);
    key('v');
    await click(at(75, 110));
    ok(S().selId === 'mb0', 'clique selecciona uma das 300 caixas', S().selId);
    const rb = S().rebuilt, t2 = performance.now();
    key('ArrowRight', {shiftKey: true});
    const tKey = performance.now() - t2;
    ok(S().rebuilt - rb <= 2 && tKey < 120, `mover uma caixa: ${S().rebuilt - rb} nó(s) recriado(s) de 450, ${Math.round(tKey)} ms`, JSON.stringify({rb: S().rebuilt - rb, tKey}));
    const t3 = performance.now();
    for (let i = 0; i < 20; i++) key('z', {ctrlKey: true, shiftKey: i % 2 === 1});
    const tUndo = performance.now() - t3;
    ok(tUndo < 600, `20 desfazer/refazer: ${Math.round(tUndo)} ms`, tUndo);
    ok(await saved() && S().server.anns.length >= 450, 'gravado');
    ok(!document.querySelectorAll('#asR [data-ann]').length || document.querySelectorAll('#asR [data-ann]').length <= 400, 'a lista do painel fica limitada (o resto selecciona-se na imagem)');

    // ── leitor ──
    const me = window.__uid;
    window.__uid = 6;
    await open(10);
    key('r');
    ok(S().tool !== 'brush' && document.querySelector('[data-tool="brush"]').disabled && document.querySelector('[data-tool="poly"]').disabled, 'leitor: pincel e polígono desactivados');
    const n0 = S().doc.anns.length;
    await drag(at(500, 500), at(900, 900));
    ok(S().doc.anns.length === n0 && S().status === 'saved', 'leitor: nada muda');
    window.__uid = me;
  } catch (e) { R.push({ok: false, name: 'excepção no teste', detail: String(e && e.stack || e)}); }
  finish();
})();
