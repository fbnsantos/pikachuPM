// Annotation Studio → anotar com um modelo guardado: escolhe-se um detector do Model Registry (treinado no PK ou base) e um servidor GPU, e o modelo corre na imagem aberta
// (dt_run / dt_poll) ou numa série de imagens da fila. Na imagem aberta o resultado é uma PRÉ-VISUALIZAÇÃO; «Aceitar» grava as caixas como propostas por validar (dt_commit → an_put,
// origin model, pending). Numa série gravam-se logo, também como propostas: só uma pessoa as valida. O modelo devolve etiquetas; cada uma corresponde a uma classe do dataset ou ignora-se.
// Coordenadas sempre em píxeis da imagem original.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  const PAR = 20, GREY = '#adb5bd', TOOLS = {gd: 'Grounding DINO', sam: 'SAM 3'};
  let H = null, S = null;
  const sleep = t => new Promise(r => setTimeout(r, t));
  const lsKey = () => 'aiDT:' + (H.img()?.dataset?.id ?? '0');
  const bad = t => `<span class="text-danger">${esc(t)}</span>`;
  const secs = v => v == null ? '—' : v >= 1000 ? (v / 1000).toFixed(1) + ' s' : Math.round(v) + ' ms';

  const fresh = () => ({open: false, data: null, ds: null, model: null, server: null, conf: 0.25, maps: {}, n: '20', redo: false, ghosts: [], last: null, seq: 0, run: null, busy: false, info: '', panel: null, multi: null, inst: null});
  function loadPrefs() {
    let p = {};
    try { p = JSON.parse(localStorage.getItem(lsKey()) || '{}') || {}; } catch (e) {}
    S.model = typeof p.model === 'string' ? p.model : null; S.server = +p.server || null; S.maps = p.maps && typeof p.maps === 'object' ? p.maps : {};
    S.conf = p.conf >= 0.05 && p.conf <= 0.95 ? p.conf : 0.25;
  }
  const savePrefs = () => { try { localStorage.setItem(lsKey(), JSON.stringify({model: S.model, server: S.server, conf: S.conf, maps: S.maps})); } catch (e) {} };
  const cur = () => S.data?.models.find(m => m.model_id + '@' + m.version === S.model) || null;
  const srv = () => S.data?.servers.find(s => s.id === S.server) || null;
  const state = () => srv()?.models[S.model] || null;
  // etiqueta → classe: o que a pessoa escolheu ganha; senão, a sugestão do PK (nome igual ou a classe do treino)
  function mapOf(label) { const c = S.maps[S.model]?.[label]; return c != null && H.classes().some(x => x.id === c) ? c : null; }
  function learn(sug) {
    const m = S.maps[S.model] = S.maps[S.model] || {};
    for (const [l, c] of Object.entries(sug || {})) if (!(l in m)) m[l] = c;
  }

  function layer() {
    const K = H.K();
    if (!K) return null;
    if (!K.dt) { K.dt = new Konva.Layer({listening: false}); K.stage.add(K.dt); }
    return K.dt;
  }
  async function loadModels() {
    const v = H.img().dataset.version_id;
    let d;
    try { d = await A.api('dt_models', null, {version_id: v}); } catch (e) { d = {models: [], servers: [], tools: [], error: e.message}; }
    if (!S) return;
    S.data = d; S.ds = H.img()?.dataset.id;
    if (cur()?.status !== 'approved') S.model = (m => m ? m.model_id + '@' + m.version : null)(d.models.find(m => m.status === 'approved'));
    pickServer();
    if (cur()?.map) learn(cur().map);
  }
  function pickServer(keep = true) {   // o que já tem o modelo carregado; senão, instalado
    if (keep && srv()) return;
    const rank = s => (s.online ? 4 : 0) + (s.models[S.model]?.state === 'loaded' ? 2 : 0) + (s.models[S.model]?.installed ? 1 : 0);
    const l = [...(S.data?.servers || [])].sort((a, b) => (b.models[S.model]?.installed ? 8 : 0) + rank(b) - (a.models[S.model]?.installed ? 8 : 0) - rank(a));
    S.server = l[0]?.id ?? null;
  }

  // ── painel ──
  function panel() {
    const host = H.el()?.querySelector('#asSt');
    if (!host) return null;
    if (!S.panel || !host.contains(S.panel)) {
      S.panel = document.createElement('div');
      S.panel.className = 'ai-as-dt';
      S.panel.style.cssText = 'position:absolute;right:8px;top:8px;width:310px;z-index:4;background:var(--bs-body-bg);border:1px solid var(--bs-border-color);border-radius:6px;padding:8px;font-size:.78rem;box-shadow:0 2px 10px #0004;max-height:calc(100% - 16px);overflow:auto';
      S.panel.addEventListener('click', onPanel);
      S.panel.addEventListener('change', onChange);
      S.panel.addEventListener('input', ev => { if (ev.target.id === 'dtConf') { S.conf = +ev.target.value; S.panel.querySelector('#dtConfV').textContent = Math.round(S.conf * 100) + '%'; refreshGhosts(); } });
      S.panel.addEventListener('keydown', ev => ev.stopPropagation());
      host.appendChild(S.panel);
    }
    return S.panel;
  }
  function modelOptions() {
    const opt = m => { const k = m.model_id + '@' + m.version, off = m.status !== 'approved'; return `<option value="${esc(k)}" ${k === S.model ? 'selected' : ''} ${off ? 'disabled' : ''}>${esc(m.name)} · ${esc(m.version)}${off ? ' (por aprovar)' : ''}</option>`; };
    const grp = (t, l) => l.length ? `<optgroup label="${t}">${l.map(opt).join('')}</optgroup>` : '';
    const L = S.data.models;
    return grp('Treinados neste dataset', L.filter(m => m.here)) + grp('Treinados noutros datasets', L.filter(m => m.trained && !m.here)) + grp('Modelos base', L.filter(m => !m.trained))
      + (S.data.tools.length ? `<optgroup label="Procurar por texto (outra ferramenta)">${S.data.tools.map(t => `<option value="tool:${t}">${TOOLS[t]}…</option>`).join('')}</optgroup>` : '');
  }
  function serverNote() {
    const s = srv(), st = state();
    if (!s || !cur()) return '';
    if (S.inst) return `<div class="alert alert-info py-1 small mb-1"><span class="spinner-border spinner-border-sm"></span> A instalar o modelo em ${esc(s.name)}…</div>`;
    if (!s.online) return `<div class="alert alert-warning py-1 small mb-1">${esc(s.name)} está sem contacto com o PK.</div>`;
    if (!st?.installed) return `<div class="alert alert-warning py-1 small mb-1">O modelo não está instalado em ${esc(s.name)}. ${s.can_manage ? '<button class="btn btn-sm btn-primary py-0" data-a="install">Instalar</button>' : 'Pede ao dono do servidor para o instalar (Models).'}${st?.error ? `<div>${esc(st.error)}</div>` : ''}</div>`;
    return st.state !== 'loaded' ? '<div class="ai-meta mb-1">O modelo não está carregado: a 1.ª imagem demora mais.</div>' : '';
  }
  function mapRows() {
    const labels = [...new Set([...(cur()?.labels || []), ...S.ghosts.map(g => g.d.label), ...Object.keys(S.maps[S.model] || {})])];
    if (!labels.length) return '<div class="ai-meta mb-1">As etiquetas deste modelo aparecem depois da 1.ª imagem: dizes então a que classe corresponde cada uma.</div>';
    const cls = H.classes(), n = {};
    for (const g of S.ghosts) if (g.d.score >= S.conf) n[g.d.label] = (n[g.d.label] || 0) + 1;
    return `<div class="ai-meta">Etiqueta do modelo → classe do dataset</div><div class="mb-1" style="max-height:130px;overflow:auto">${labels.map(l => `<div class="d-flex align-items-center gap-1 mb-1"><span class="text-truncate" style="width:45%" title="${esc(l)}">${esc(l)}${n[l] ? ` <span class="ai-meta">${n[l]}</span>` : ''}</span>
      <select class="form-select form-select-sm py-0" data-map="${esc(l)}"><option value="">ignorar</option>${cls.map(c => `<option value="${c.id}" ${mapOf(l) === c.id ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select></div>`).join('')}</div>`;
  }
  const chosen = () => S.ghosts.filter(g => g.on && g.d.score >= S.conf && mapOf(g.d.label) !== null);
  function draw() {
    const P = panel();
    if (!P) return;
    const d = S.data, m = cur(), M = S.multi, top = P.scrollTop;
    const ready = m && srv()?.online && state()?.installed && !S.inst;
    const vis = S.ghosts.filter(g => g.d.score >= S.conf);
    P.innerHTML = `<div class="d-flex align-items-center gap-1 mb-1"><b><i class="bi bi-magic"></i> Anotar com um modelo</b>
        <button class="btn btn-sm btn-link p-0 ms-auto" data-a="close" title="fechar (Esc)"><i class="bi bi-x-lg"></i></button></div>
      ${!d ? '<div class="ai-meta">A carregar…</div>' : d.error ? `<div class="alert alert-warning py-1 small mb-1">${esc(d.error)}</div>` : `
      ${!m ? '<div class="alert alert-warning py-1 small mb-1">Não há detectores aprovados. Treina um em <a href="#/training">Training</a> ou activa um em <a href="#/models">Models</a>.</div>' : ''}
      ${d.models.length || d.tools.length ? `<select id="dtModel" class="form-select form-select-sm mb-1" title="modelo" ${S.busy || M?.on ? 'disabled' : ''}>${m ? '' : '<option value="">escolhe…</option>'}${modelOptions()}</select>` : ''}
      ${d.models.some(x => x.status !== 'approved') ? `<div class="ai-meta mb-1">Os modelos «por aprovar» ${d.is_admin ? 'aprovam-se em <a href="#/models">Models</a>' : 'têm de ser aprovados por um administrador'}.</div>` : ''}
      ${m ? `${m.commercial === false ? '<div class="alert alert-warning py-1 small mb-1">Licença só para uso não comercial.</div>' : ''}
      ${!d.servers.length ? '<div class="alert alert-warning py-1 small mb-1">Nenhum servidor disponível para ti (precisas de ser gestor ou investigador num projecto).</div>' : `
      <select id="dtSrv" class="form-select form-select-sm mb-1" title="servidor" ${S.busy || M?.on || S.inst ? 'disabled' : ''}>${d.servers.map(s => `<option value="${s.id}" ${s.id === S.server ? 'selected' : ''}>${esc(s.name)}${!s.online ? ' · sem contacto' : !s.models[S.model]?.installed ? ' · sem o modelo' : s.models[S.model].state === 'loaded' ? ' · pronto' : ''}</option>`).join('')}</select>`}
      ${serverNote()}
      <label class="d-flex align-items-center gap-1" title="só contam as detecções com pelo menos esta confiança">confiança <input id="dtConf" type="range" min="0.05" max="0.95" step="0.05" value="${S.conf}" class="form-range"> <span id="dtConfV">${Math.round(S.conf * 100)}%</span></label>
      ${mapRows()}
      <button class="btn btn-sm btn-primary w-100 mb-1" data-a="run" ${ready && !S.busy && !M?.on ? '' : 'disabled'}><i class="bi bi-magic"></i> Anotar esta imagem</button>
      <div class="small mb-1" id="dtStat">${S.busy ? '<span class="spinner-border spinner-border-sm"></span> ' : ''}${S.info}</div>
      ${S.busy ? '<button class="btn btn-sm btn-outline-secondary mb-1" data-a="cancel">Cancelar</button>' : ''}
      ${S.ghosts.length ? `<div class="border rounded p-1 mb-1" style="max-height:150px;overflow:auto">${vis.map(g => { const c = mapOf(g.d.label); return `<label class="d-flex align-items-center gap-1${c === null ? ' text-secondary' : ''}"><input type="checkbox" data-g="${esc(g.d.id)}" ${g.on && c !== null ? 'checked' : ''} ${c === null ? 'disabled' : ''}>
          <span style="width:10px;height:10px;background:${esc(c === null ? GREY : H.color(c))};display:inline-block;border-radius:2px"></span> <span class="text-truncate">${c === null ? esc(g.d.label) + ' (sem classe)' : esc(H.className(c))}</span><span class="ai-meta ms-auto">${Math.round(g.d.score * 100)}%</span></label>`; }).join('') || '<span class="ai-meta">nada acima desta confiança</span>'}</div>
        <div class="d-flex gap-1 mb-1"><button class="btn btn-sm btn-success flex-grow-1" data-a="accept" title="Enter" ${chosen().length && !S.busy ? '' : 'disabled'}>Aceitar ${chosen().length} como propostas</button><button class="btn btn-sm btn-outline-secondary" data-a="clear">Limpar</button></div>` : ''}
      <div class="border-top pt-1 mt-1"><div class="d-flex align-items-center gap-1"><select id="dtN" class="form-select form-select-sm" ${M?.on ? 'disabled' : ''} title="a partir da imagem aberta, pela ordem da fila">${[['20', 'as próximas 20'], ['100', 'as próximas 100'], ['500', 'as próximas 500'], ['all', 'todas daqui para a frente']].map(([v, t]) => `<option value="${v}" ${v === S.n ? 'selected' : ''}>${t}</option>`).join('')}</select>
          ${M?.on ? '<button class="btn btn-sm btn-outline-danger text-nowrap" data-a="stop">Parar</button>' : `<button class="btn btn-sm btn-outline-primary text-nowrap" data-a="multi" ${ready && !S.busy ? '' : 'disabled'}>Anotar várias</button>`}</div>
        <label class="d-flex align-items-center gap-1 mt-1"><input type="checkbox" id="dtRedo" ${S.redo ? 'checked' : ''} ${M?.on ? 'disabled' : ''}> incluir imagens que já têm anotações</label>
        <div class="small mt-1" id="dtMulti">${multiText()}</div></div>` : ''}
      <div class="ai-meta mt-1"><i class="bi bi-shield-exclamation"></i> Tudo o que o modelo produz entra como proposta: só uma pessoa a valida.</div>`}`;
    P.scrollTop = top;
  }
  function onChange(ev) {
    const t = ev.target;
    if (t.id === 'dtModel') {
      if (t.value.startsWith('tool:')) return H.setTool(t.value.slice(5));
      S.model = t.value; clearGhosts(); S.info = ''; pickServer(false); if (cur()?.map) learn(cur().map);
    } else if (t.id === 'dtSrv') { S.server = +t.value; warm(); }
    else if (t.id === 'dtN') { S.n = t.value; return; }
    else if (t.id === 'dtRedo') { S.redo = t.checked; return; }
    else if (t.dataset.map != null) { (S.maps[S.model] = S.maps[S.model] || {})[t.dataset.map] = t.value === '' ? null : +t.value; }
    else if (t.dataset.g != null) { const g = S.ghosts.find(x => x.d.id === t.dataset.g); if (g) g.on = t.checked; }
    savePrefs(); refreshGhosts(); draw();
  }
  function onPanel(ev) {
    const a = ev.target.closest('button[data-a]')?.dataset.a;
    if (a === 'close') return H.setTool('select');
    if (a === 'run') return detect();
    if (a === 'cancel') return cancel();
    if (a === 'accept') return accept();
    if (a === 'clear') { clearGhosts(); S.info = ''; return draw(); }
    if (a === 'install') return install_();
    if (a === 'multi') return multi();
    if (a === 'stop' && S.multi) { S.multi.on = false; S.multi.end = 'parado'; return draw(); }
  }

  // ── instalar no servidor escolhido (só o dono ou um administrador; o PK confirma) ──
  async function install_() {
    const s = S, m = cur(), id = S.server, k = S.model;
    s.inst = k; draw();
    try {
      const r = await A.api('mr_cmd', {op: 'install', server_id: id, model_id: m.model_id, version: m.version});
      for (let i = 0; i < 360 && S === s; i++) {
        await sleep(i < 3 ? 1500 : 5000);
        if (S !== s) return;
        const c = (await A.api('mr_cmd_get', null, {id: r.id})).cmd;
        if (c.status === 'failed') throw new Error(c.error || 'a instalação falhou');
        if (c.status !== 'done') continue;
        await loadModels();
        if (S !== s) return;
        const sv = s.data.servers.find(x => x.id === id);
        if (sv?.models[k]?.installed) { s.info = 'modelo instalado'; break; }
      }
    } catch (e) { if (S === s) s.info = bad(e.message); }
    if (S === s) { s.inst = null; if (s.open) draw(); }
  }

  // Uma só pergunta ao PK por todas as imagens à espera (uma série tem até PAR em simultâneo)
  const waiting = new Map();   // run_id → {res, rej}
  let polling = false;
  async function pollAll() {
    if (polling) return;
    polling = true;
    for (let i = 0, fails = 0; waiting.size; i++) {
      await sleep(i < 4 ? 400 : 900);
      const ids = [...waiting.keys()].slice(0, 24);
      if (!ids.length) break;
      try {
        const r = await A.api('dt_poll', null, {run_ids: ids.join(',')});
        fails = 0;
        for (const q of r.runs) { const w = waiting.get(q.run_id); if (w) { waiting.delete(q.run_id); w.res(q); } }
      } catch (e) { if (++fails >= 3) { for (const w of waiting.values()) w.rej(e); waiting.clear(); } }
      await sleep(0);   // quem ainda espera volta a inscrever-se antes da próxima volta
    }
    polling = false;
  }
  const ask = id => new Promise((res, rej) => { waiting.set(id, {res, rej}); pollAll(); });
  // grava poucas imagens de cada vez: a gravação é trabalho do PK, não do servidor GPU
  let saving = 0; const line = [];
  async function slot(fn) {
    if (saving >= 4) await new Promise(r => line.push(r)); else saving++;
    try { return await fn(); } finally { const n = line.shift(); if (n) n(); else saving--; }
  }

  // ── correr numa imagem: pede, espera e devolve o resultado (null = já não interessa) ──
  async function infer(sha, version, m, server, alive, tick) {
    let r;
    for (;;) {
      try { r = await A.api('dt_run', {version_id: version, sha256: sha, server_id: server, model_id: m.model_id, version: m.version}); break; }
      catch (e) { if (!tick.wait || !/Demasiados pedidos|cheia/.test(e.message)) throw e; await sleep(3000); if (!alive()) return null; }
    }
    tick.started?.(r.run_id);
    const t0 = Date.now();
    while (Date.now() - t0 < 1800e3) {
      if (!alive()) { A.api('dt_cancel', {run_id: r.run_id}).catch(() => {}); return null; }
      const q = await ask(r.run_id);
      if (q.status === 'queued') { tick.progress?.(q, Math.round((Date.now() - t0) / 1000)); continue; }
      if (q.status === 'failed') throw new Error(q.error || 'falhou');
      return q.status === 'done' ? q : null;
    }
    A.api('dt_cancel', {run_id: r.run_id}).catch(() => {});
    throw new Error('o servidor não respondeu a tempo');
  }
  async function detect() {
    const m = cur(), img = H.img();
    if (!m || !img || S.busy) return;
    const s = S, my = ++S.seq, alive = () => S === s && s.seq === my;
    savePrefs(); clearGhosts(); S.busy = true; S.info = 'a pedir ao servidor…'; draw();
    try {
      const q = await infer(img.image.sha256, img.dataset.version_id, m, S.server, alive, {started: id => { if (alive()) s.run = id; }, progress: (x, t) => {
        if (!alive()) return;
        s.info = `${x.cmd?.status === 'running' ? 'o modelo está a correr…' : 'à espera do servidor…'} ${t} s`;
        const st = s.panel?.querySelector('#dtStat'); if (st) st.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ' + esc(s.info);
      }});
      if (!alive()) return;
      S.busy = false; S.run = null;
      if (!q) { S.info = 'cancelado'; return draw(); }
      S.last = q.run_id; learn(q.map); savePrefs(); showGhosts(q.detections);
      S.info = q.detections.length ? `${q.detections.length} detecção(ões) em ${secs(q.total_ms)}` : 'O modelo não encontrou nada nesta imagem.';
    } catch (e) { if (!alive()) return; S.busy = false; S.run = null; S.info = bad(e.message); }
    draw();
  }
  function cancel() {
    if (S.run) A.api('dt_cancel', {run_id: S.run}).catch(() => {});
    S.seq++; S.busy = false; S.run = null; S.info = 'cancelado';
    if (S.open) draw();
  }

  // ── pré-visualização ──
  function clearGhosts() { for (const g of S.ghosts) g.node.destroy(); S.ghosts = []; S.last = null; H.K()?.dt?.batchDraw(); }
  function showGhosts(dets) {
    const L = layer();
    if (!L) return;
    for (const d of dets) {
      const node = new Konva.Rect({x: d.box[0], y: d.box[1], width: d.box[2] - d.box[0], height: d.box[3] - d.box[1], strokeWidth: 2, dash: [8, 5], strokeScaleEnabled: false, listening: false});
      L.add(node);
      S.ghosts.push({d, node, on: true});
    }
    refreshGhosts();
  }
  function refreshGhosts() {
    for (const g of S.ghosts) {
      const c = mapOf(g.d.label), col = c === null ? GREY : H.color(c);
      g.node.stroke(col); g.node.fill(col + '1a'); g.node.visible(g.d.score >= S.conf && (g.on || c === null));
    }
    H.K()?.dt?.batchDraw();
  }
  const skipText = k => [k.existing && `${k.existing} já existia(m)`, k.unmapped && `${k.unmapped} sem classe`, k.outside && `${k.outside} fora da imagem`].filter(Boolean).join(' · ');
  async function accept() {
    const ids = chosen().map(g => g.d.id), run = S.last, img = H.img(), s = S;
    if (!ids.length || !run || S.busy) return;
    S.busy = true; S.info = 'a gravar…'; draw();
    try {
      await H.flush();
      const r = await A.api('dt_commit', {run_id: run, ids, map: S.maps[S.model], min_conf: S.conf, width: img.image.width, height: img.image.height});
      if (S !== s) return;
      S.busy = false; clearGhosts();
      if (r.saved.length) { H.mark(img.image.sha256); await H.reload(); }
      if (S !== s) return;
      S.info = `${r.saved.length} proposta(s) gravada(s), por validar${skipText(r.skipped) ? ' · ' + skipText(r.skipped) : ''}`;
      if (r.saved[0]) H.select(r.saved[0].id);
    } catch (e) { if (S !== s) return; S.busy = false; S.info = bad(e.message); }
    draw();
  }

  // ── várias imagens da fila, a partir da aberta: gravam-se logo como propostas ──
  function multiText() {
    const M = S.multi;
    if (!M) return '<span class="ai-meta">Grava logo as propostas de cada imagem.</span>';
    return `${M.on ? '<span class="spinner-border spinner-border-sm"></span> ' : ''}${M.on ? '' : `<b>${esc(M.end || 'terminado')}</b>: `}${M.done}${M.want ? ' de ' + M.want : ''} imagens · ${M.saved} propostas${M.none ? ` · ${M.none} sem propostas novas` : ''}${M.skipped ? ` · ${M.skipped} já anotadas (saltadas)` : ''}${M.err ? ` · <span class="text-danger">${M.err} com erro${M.msg ? ': ' + esc(M.msg) : ''}</span>` : ''}
      ${M.secs ? ` · ${M.secs} s` : ''}
      ${M.unmapped.size ? `<div class="ai-meta">ignorado por não ter classe: ${esc([...M.unmapped].slice(0, 6).join(', '))}</div>` : ''}${M.on ? '<div class="ai-meta">Podes continuar a trabalhar, mas mantém esta página aberta.</div>' : ''}`;
  }
  const drawMulti = () => { const x = S?.panel?.querySelector('#dtMulti'); if (x) x.innerHTML = multiText(); };
  async function originalDims(q) {
    if (q.image) return q.image;
    if (!q.browser_native || !q.original) throw new Error('dimensões desconhecidas: prepara os metadados no Data Explorer');
    const o = await new Promise((res, rej) => { const x = new Image(); x.onload = () => res(x); x.onerror = () => rej(new Error('não foi possível ler o original')); x.src = q.original; });
    return {width: o.naturalWidth, height: o.naturalHeight};
  }
  async function multi() {
    const m = cur(), s = S, Q = H.queue();
    if (!m || !Q || S.multi?.on) return;
    if (!Object.keys(S.maps[S.model] || {}).some(l => mapOf(l) !== null)) { S.info = bad('Nenhuma etiqueta deste modelo tem classe. Anota primeiro esta imagem e escolhe a classe de cada etiqueta.'); return draw(); }
    const left = (Q.total ?? Q.items.length) - H.cur(), want = S.n === 'all' ? left : Math.min(+S.n, left);
    if (S.n === 'all' && !confirm(`Correr «${m.name}» em até ${left} imagens e gravar as detecções como propostas por validar?`)) return;
    savePrefs();
    // tudo o que decide fica fixo no arranque: mudar o painel a meio não altera a série
    const M = S.multi = {on: true, done: 0, saved: 0, none: 0, skipped: 0, err: 0, row: 0, msg: '', want, unmapped: new Set(), end: null};
    const cfg = {version: H.img().dataset.version_id, server: S.server, conf: S.conf, map: Object.fromEntries(Object.keys(S.maps[S.model]).map(l => [l, mapOf(l)])), redo: S.redo}, alive = () => S === s && M.on;
    let i = H.cur(), given = 0, chain = Promise.resolve();
    const next = () => (chain = chain.then(async () => {
      while (alive() && given < want) {
        if (i >= Q.items.length) { if (Q.next === null) return null; const n = Q.items.length; await H.more(); if (Q.items.length === n) return null; }
        const it = Q.items[i++];
        if (!it) return null;
        if (!cfg.redo && it.ann && (it.ann.n > 0 || (it.ann.cov && it.ann.cov !== 'unlabeled'))) { M.skipped++; if (S.n === 'all' || i % 20 === 0) drawMulti(); continue; }
        given++;
        return it;
      }
      return null;
    }));
    draw();
    const t0 = Date.now();
    const work = async () => {
      for (let it; alive() && (it = await next());) {
        try {
          const q = await infer(it.sha256, cfg.version, m, cfg.server, alive, {wait: true});
          if (!q) return;
          const map = {...q.map, ...cfg.map}, dim = await originalDims(q);
          if (!alive()) return;
          for (const d of q.detections) if (d.score >= cfg.conf && map[d.label] == null) M.unmapped.add(d.label);
          const open = H.img()?.image.sha256 === it.sha256;
          if (open) await H.flush();   // o que estiver por gravar nesta imagem vai primeiro
          const r = await slot(() => A.api('dt_commit', {run_id: q.run_id, map, min_conf: cfg.conf, width: dim.width, height: dim.height}));
          M.done++; M.row = 0; M.saved += r.saved.length;
          if (r.saved.length) { H.mark(it.sha256); if (S === s && open && H.img()?.image.sha256 === it.sha256) await H.reload(); } else M.none++;
        } catch (e) {
          M.err++; M.msg = e.message;
          if (++M.row >= 5 && M.on) { M.on = false; M.end = 'parado após 5 erros seguidos'; }
        }
        drawMulti();
      }
    };
    await Promise.all(Array.from({length: PAR}, work));
    M.on = false; M.secs = Math.round((Date.now() - t0) / 1000);
    if (S !== s) return;
    if (S.open) draw();
  }

  // ── ponteiro: esta ferramenta não desenha na imagem ──
  const nop = () => {};
  function key(ev) {
    if (!S.open || ['INPUT', 'SELECT', 'TEXTAREA'].includes(ev.target.tagName)) return false;
    if (ev.key === 'Enter') { if (chosen().length) accept(); else if (!S.busy && !S.multi?.on && srv()?.online && state()?.installed && !S.ghosts.length) detect(); return true; }
    if (ev.key === 'Escape') { if (S.busy) cancel(); else if (S.ghosts.length) { clearGhosts(); S.info = ''; draw(); } else H.setTool('select'); return true; }
    return false;
  }
  async function start() {
    S.open = true;
    if (S.ds !== H.img()?.dataset.id) { S.data = null; loadPrefs(); }
    draw();
    if (!S.inst) await loadModels();   // sempre: um modelo pode ter sido aprovado ou instalado entretanto
    if (S?.open) { draw(); warm(); }
  }
  // o servidor escolhido fica atento: o primeiro pedido não espera pelo heartbeat de 30 s
  const warm = () => { const v = H.img()?.dataset.version_id; if (v && S.server && srv()?.online) A.api('dt_warm', {version_id: v, server_id: S.server}).catch(() => {}); };
  function stop() {   // a série continua com o painel fechado
    if (!S) return;
    S.open = false;
    if (S.busy) cancel();
    clearGhosts();
    S.panel?.remove(); S.panel = null;
  }
  function rebuilt() {   // outra imagem / palco novo
    if (!S) return;
    if (S.run) A.api('dt_cancel', {run_id: S.run}).catch(() => {});
    S.ghosts = []; S.last = null; S.run = null; S.busy = false; S.info = ''; S.seq++;
    if (S.open) draw();
  }
  function install(hooks) {
    H = hooks; S = fresh();
    return {start, stop, down: nop, move: nop, up: nop, key, rebuilt, destroy: () => { if (S.multi) S.multi.on = false; stop(); S = null; }};
  }
  window.AIIMG_DETECT = {install};
})();
