// assets/aiimage/app/core.js — núcleo da aplicação AI Image (tabs/aiimage.php).
// Router por hash (#/<módulo>?a=b), carregamento a pedido de assets/aiimage/app/<módulo>.js, barra lateral
// recolhível, dados partilhados (api/aiimage.php?action=list) actualizados a cada 20 s com a página visível.
//
// Um módulo regista-se assim (ver CLAUDE.md):
//   AIIMG.register('jobs', {
//     render(el, data, params) { … },   // obrigatório: desenha o módulo em `el`
//     onData(data) { … },               // opcional: dados novos (polling) — actualizar sem perder estado
//     destroy() { … },                  // opcional: limpar timers/listeners ao sair
//   });
(function () {
  'use strict';
  const CFG = window.AIIMG_CFG;
  const root = document.getElementById('aiimg');
  const main = document.getElementById('aiimgMain');
  if (!root || !CFG) return;
  const MODS = Object.fromEntries(CFG.modules.map(m => [m.id, m]));
  const LS = 'aiimg.sidebar';

  const A = window.AIIMG = {
    modules: {}, data: null, current: null, params: {},
    // contexto de trabalho comum (projecto, dataset, versão, servidor): validado e guardado pelo PK (ctx_get/ctx_save)
    ctx: null, ctxInfo: null,
    ctxServer() { return A.ctx && A.ctx.server !== 'auto' && A.ctx.server ? +A.ctx.server : null; },
    // um módulo abriu outro dataset/versão: o contexto acompanha (sem redesenhar o módulo)
    ctxFollow(part) { return ctxSave(part, false); },
    // mudar o contexto e redesenhar o módulo actual (ou chamar onCtx)
    setCtx(part) { return ctxSave(part, true); },
    register(id, def) { A.modules[id] = def; },
    esc: s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])),
    async api(action, body, params) {
      const q = new URLSearchParams(Object.assign({action}, params || {}));
      const opt = body ? {method: 'POST', headers: {'Content-Type': 'application/json', 'X-PK-AIImage': '1'}, body: JSON.stringify(body)} : {};
      opt.credentials = 'same-origin';
      const r = await fetch('api/aiimage.php?' + q, opt);
      let j = {};
      try { j = await r.json(); } catch (e) {}
      if (!r.ok) { const e = new Error(j.error || ('HTTP ' + r.status)); e.status = r.status; e.data = j; throw e; }
      return j;
    },
    // ── envio de um ficheiro do computador por partes (io_upload_part / io_upload_done), 3 em paralelo, cada uma com SHA-256 ──
    // Uma parte sem progresso, ou sem resposta depois de enviada, é cortada e repetida: um pedido preso (proxy, Wi-Fi) não bloqueia o envio.
    // Se mesmo assim falhar, voltar a chamar com a mesma `key` e o mesmo ficheiro envia só as partes que faltam (enquanto a página estiver aberta).
    // start() → {ticket, part_size, parts}; on(bytes, nota) → progresso. Devolve a resposta de io_upload_done.
    uploadWait: {stall: 45000, reply: 120000, retry: 1000},
    async upload(key, file, start, on) {
      const id = JSON.stringify([key, file.name, file.size, file.lastModified]), mem = A._up || (A._up = {});
      const U = mem[id] || (mem[id] = {st: await start(), done: []}), {st, done} = U, W = A.uploadWait, fly = {}, open = new Set();
      const size = n => Math.min(file.size, n * st.part_size) - (n - 1) * st.part_size;
      let next = 0, dead = false, note = '';
      const say = () => on(Math.min(file.size, done.reduce((s, p) => s + (p ? size(p.n) : 0), 0) + Object.values(fly).reduce((a, b) => a + b, 0)), note);
      const send = (n, sha, buf) => new Promise((ok, ko) => {
        const x = new XMLHttpRequest(); let last = Date.now(), up = false, why = '';
        const t = setInterval(() => { if (Date.now() - last > (up ? W.reply : W.stall)) { why = up ? 'sem resposta do servidor' : 'a ligação parou'; x.abort(); } }, Math.min(1000, W.stall / 4));
        const end = f => { clearInterval(t); open.delete(x); f(); }, err = (m, s) => end(() => { const e = new Error(m); e.status = s; ko(e); });
        x.open('POST', 'api/aiimage.php?' + new URLSearchParams({action: 'io_upload_part', ticket: st.ticket, n, sha}));
        x.setRequestHeader('Content-Type', 'application/octet-stream'); x.setRequestHeader('X-PK-AIImage', '1');
        x.upload.onprogress = e => { last = Date.now(); fly[n] = Math.min(e.loaded, size(n)); say(); };
        x.upload.onload = () => { last = Date.now(); up = true; };
        x.onload = () => { let j = null; try { j = JSON.parse(x.responseText); } catch (e) {} if (x.status === 200 && j && j.etag) end(() => ok(j)); else err(j?.error || (x.status === 200 ? 'resposta inesperada do PK' : 'HTTP ' + x.status), x.status === 200 ? 0 : x.status); };
        x.onerror = () => err('a ligação falhou'); x.onabort = () => err(why || 'interrompido');
        open.add(x); x.send(buf);
      });
      const one = async n => {
        const buf = await file.slice((n - 1) * st.part_size, (n - 1) * st.part_size + size(n)).arrayBuffer();
        const sha = btoa(String.fromCharCode(...new Uint8Array(await crypto.subtle.digest('SHA-256', buf))));
        for (let k = 0; !dead; k++) {
          try { const j = await send(n, sha, buf); delete fly[n]; done[n - 1] = {n, etag: j.etag, sha: j.sha}; note = ''; say(); return; }
          catch (e) {
            delete fly[n]; if (dead) return;
            if (k >= 5 || (e.status && e.status < 500 && ![408, 422, 429].includes(e.status))) { if (e.status === 400) delete mem[id]; e.message = `Parte ${n} de ${st.parts}: ${e.message}. Carrega outra vez para continuar do ponto onde parou.`; throw e; }
            note = `parte ${n}: ${e.message}, a repetir (tentativa ${k + 2})`; say();
            await new Promise(r => setTimeout(r, Math.min(15000, W.retry * 2 ** k)));
          }
        }
      };
      say();
      try { await Promise.all([0, 1, 2].map(async () => { while (!dead && next < st.parts) { const n = ++next; if (!done[n - 1]) await one(n); } })); }
      catch (e) { dead = true; open.forEach(x => x.abort()); throw e; }
      on(file.size, 'a concluir');
      const r = await A.api('io_upload_done', {ticket: st.ticket, parts: done}); delete mem[id];
      return r;
    },
    ago(dt) {
      if (!dt) return 'nunca';
      const s = Math.max(0, (Date.now() - (typeof dt === 'number' ? dt * 1000 : new Date(String(dt).replace(' ', 'T')).getTime())) / 1000);
      if (s < 60) return 'agora';
      if (s < 3600) return Math.round(s / 60) + ' min';
      if (s < 86400) return Math.round(s / 3600) + ' h';
      return Math.round(s / 86400) + ' dias';
    },
    dur(secs) {
      secs = Math.max(0, Math.round(secs));
      const h = Math.floor(secs / 3600), m = Math.floor(secs % 3600 / 60);
      return h ? `${h} h ${m} min` : m ? `${m} min` : `${secs} s`;
    },
    gb: b => b == null ? '?' : b >= 1099511627776 * 2 ? (b / 1099511627776).toFixed(1) + ' TB' : (b / 1073741824).toFixed(b >= 107374182400 ? 0 : 1) + ' GB',
    lvl: p => p >= 90 ? 'bad' : p >= 70 ? 'warn' : '',
    bar: p => `<div class="ai-bar"><div class="${A.lvl(p)}" style="width:${Math.max(0, Math.min(100, p || 0))}%"></div></div>`,
    row: (label, pct, txt) => `<div class="ai-row"><span class="ai-meta">${label}</span>${A.bar(pct)}<span class="text-end">${txt}</span></div>`,
    stateOf(s) {
      if (!s.paired) return ['wait', 'À espera de emparelhamento'];
      return s.online ? ['on', 'Online'] : ['off', 'Offline · visto há ' + A.ago(s.last_seen)];
    },
    server: id => (A.data?.servers || []).find(s => s.id == id),
    // navegação: AIIMG.go('updates', {server: 3})
    go(id, params) {
      const q = params && Object.keys(params).length ? '?' + new URLSearchParams(params) : '';
      location.hash = '#/' + id + q;
    },
    // modal partilhado (um de cada vez)
    modal(title, html, size) {
      const md = document.getElementById('aiModal');
      if (!md.dataset.bound) {
        md.dataset.bound = 1;
        md.addEventListener('show.bs.modal', () => { md.dataset.opening = 1; });
        md.addEventListener('shown.bs.modal', () => { delete md.dataset.opening; if (md.dataset.close) { delete md.dataset.close; A.closeModal(); } });
      }
      delete md.dataset.close;   // conteúdo novo: esquece um fecho pedido para o anterior
      document.getElementById('aiModalTitle').textContent = title;
      const mb = document.getElementById('aiModalBody');
      mb.onclick = mb.onchange = mb.oninput = null;   // o modal é partilhado: um módulo não herda o handler de outro
      mb.innerHTML = html;
      delete mb.dataset.vtok;   // pedidos pendentes do modal anterior já não escrevem aqui
      const dlg = document.querySelector('#aiModal .modal-dialog');
      dlg.className = 'modal-dialog modal-dialog-scrollable ' + (size === 'sm' ? '' : size === 'xl' ? 'modal-xl' : 'modal-lg');
      bootstrap.Modal.getOrCreateInstance(document.getElementById('aiModal')).show();
      return document.getElementById('aiModalBody');
    },
    closeModal() {   // o Bootstrap ignora hide() durante a animação de abertura: nesse caso fecha quando ela acabar
      const m = document.getElementById('aiModal');
      if (m.dataset.opening) m.dataset.close = 1; else bootstrap.Modal.getInstance(m)?.hide();
    },
    modalOpen: () => document.getElementById('aiModal').classList.contains('show'),
    async refresh() {
      A.data = await A.api('list');
      const def = A.modules[A.current];
      if (def && def.onData) def.onData(A.data);
      return A.data;
    },
    // ── supervisão ──
    // Gráfico de linha de UMA série (pequenos múltiplos: um por métrica). pts = [{t, v}], v null = sem dados (falha
    // na linha). opts: {label, unit, max, limit (linha de referência), fmt}. Tooltip com cursor (ver chartHover).
    lineChart(pts, opts) {
      const W = 300, H = 90, L = 30, R = 6, T = 8, B = 16, o = opts || {};
      const vals = pts.map(p => p.v).filter(v => v != null);
      if (!vals.length) return `<div class="ai-chart-box"><div class="ai-meta small">${A.esc(o.label)}</div><div class="ai-meta small py-4 text-center">sem dados</div></div>`;
      const max = o.max || Math.max(1, ...vals, o.limit || 0) * 1.1, t0 = o.from || pts[0].t, t1 = o.to || pts[pts.length - 1].t || t0 + 1;
      const x = t => L + (W - L - R) * (t - t0) / Math.max(1, t1 - t0), y = v => T + (H - T - B) * (1 - Math.min(v, max) / max);
      const fmt = o.fmt || (v => (Math.round(v * 10) / 10) + (o.unit || ''));
      let d = '', pen = false;
      pts.forEach((p, i) => { if (p.v == null || (i && p.t - pts[i - 1].t > (o.gap || 900))) pen = false;
        if (p.v != null) { d += (pen ? 'L' : 'M') + x(p.t).toFixed(1) + ' ' + y(p.v).toFixed(1); pen = true; } });
      const tick = v => `<line x1="${L}" x2="${W - R}" y1="${y(v)}" y2="${y(v)}" stroke="#e7e7e7" stroke-width="1"/><text x="${L - 4}" y="${y(v) + 3}" text-anchor="end" class="ai-tick">${A.esc(fmt(v))}</text>`;
      const tl = ts => new Date(ts * 1000).toLocaleString('pt-PT', t1 - t0 > 172800 ? {day: '2-digit', month: '2-digit'} : t1 - t0 > 43200 ? {day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit'} : {hour: '2-digit', minute: '2-digit'});
      const last = [...pts].reverse().find(p => p.v != null);
      return `<div class="ai-chart-box"><div class="d-flex small"><span class="ai-meta">${A.esc(o.label)}</span><b class="ms-auto">${last ? A.esc(fmt(last.v)) : ''}</b></div>
        <svg class="ai-chart" viewBox="0 0 ${W} ${H}" data-pts='${A.esc(JSON.stringify(pts.map(p => [p.t, p.v])))}' data-x="${L},${W - R},${t0},${t1}" data-unit="${A.esc(o.unit || '')}" role="img" aria-label="${A.esc(o.label)}">
          ${tick(0)}${tick(max / 2)}
          ${o.limit ? `<line x1="${L}" x2="${W - R}" y1="${y(o.limit)}" y2="${y(o.limit)}" stroke="#c4314b" stroke-width="1" stroke-dasharray="3 3"/><text x="${W - R}" y="${y(o.limit) - 2}" text-anchor="end" class="ai-tick">limite</text>` : ''}
          <path d="${d}" fill="none" stroke="#257de0" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>
          <text x="${L}" y="${H - 3}" class="ai-tick">${tl(t0)}</text><text x="${W - R}" y="${H - 3}" text-anchor="end" class="ai-tick">${tl(t1)}</text>
          <line class="ai-xhair" x1="0" x2="0" y1="${T}" y2="${H - B}" stroke="#898989" stroke-width="1" visibility="hidden"/>
          <circle class="ai-xdot" r="4" fill="#257de0" stroke="#fff" stroke-width="2" visibility="hidden"/>
          <rect x="${L}" y="0" width="${W - L - R}" height="${H}" fill="transparent"/></svg></div>`;
    },
    // Visualizador de registo incremental: só pede o texto novo (from = posição já recebida); actualiza a cada 3 s
    // enquanto o trabalho corre e o elemento existir. fetch(from) → {total, base, text, gap, legacy, reset, more, live}.
    logView(box, fetch) {
      let from = 0, stop = false, dead = false, t = null;
      box.innerHTML = '<pre class="ai-log small bg-light border p-2 mb-0" style="max-height:360px;overflow:auto;white-space:pre-wrap"></pre><div class="ai-meta small ai-log-st"></div>';
      const pre = box.querySelector('pre'), st = box.querySelector('.ai-log-st');
      const tick = async () => {
        if (stop || !document.body.contains(box)) { dead = true; return; }
        let r;
        try { r = await fetch(from); } catch (e) { st.textContent = 'erro: ' + e.message; t = setTimeout(tick, 10000); return; }
        const atEnd = pre.scrollTop + pre.clientHeight >= pre.scrollHeight - 20;
        if (r.legacy) { pre.textContent = r.text || '(vazio)'; st.textContent = 'agente sem registos incrementais: mostra o fim, enviado a cada heartbeat'; }
        else {
          if (r.reset) { pre.textContent = ''; from = 0; return tick(); }
          if (r.gap && from === 0 && r.base > 0) pre.textContent = '[… ' + Math.round(r.base / 1024) + ' KB mais antigos já não estão guardados no PK …]\n';
          else if (r.gap) pre.textContent += '\n[… parte do registo já não está guardada no PK …]\n';
          if (r.text) pre.textContent += r.text;
          from = r.total;
          if (!pre.textContent) pre.textContent = '(vazio)';
          else if (pre.textContent.startsWith('(vazio)') && r.text) pre.textContent = pre.textContent.slice(7);
          st.textContent = `${Math.round(from / 1024)} KB recebidos${r.live ? ' · a acompanhar (só o texto novo)' : ''}`;
        }
        if (atEnd) pre.scrollTop = pre.scrollHeight;
        if (r.more) t = setTimeout(tick, 50);
        else if (r.live && !document.hidden) t = setTimeout(tick, 3000);
        else if (r.live) t = setTimeout(tick, 15000);
      };
      tick();
      return {stop() { stop = true; clearTimeout(t); }, get alive() { return !stop && !dead; }};
    },
    // Mantém o mesmo visor de registo quando a janela de detalhe é redesenhada (a cada 3 s): continua de onde ia.
    keepLog(keep, key, slot, make) {
      if (keep.key === key && keep.lv?.alive) {
        const pre = keep.box.querySelector('pre'), top = pre?.scrollTop;
        slot.replaceWith(keep.box);
        if (pre) pre.scrollTop = top;
        return keep;
      }
      keep.lv?.stop();
      return {key, box: slot, lv: make(slot)};
    },
    SEV: {critical: ['danger', 'crítico', 'exclamation-octagon'], warning: ['warning text-dark', 'aviso', 'exclamation-triangle']},
    alertsHtml(list, opts) {
      const o = opts || {};
      if (!list.length) return `<div class="ai-meta small">${o.empty || 'Sem alertas.'}</div>`;
      return list.map(a => { const [c, t, i] = A.SEV[a.severity] || A.SEV.warning; return `<div class="d-flex align-items-start gap-2 small py-1 border-bottom${a.ack_at || !a.open ? ' opacity-75' : ''}">
        <span class="badge bg-${c}"><i class="bi bi-${i}"></i> ${t}</span>
        <div class="flex-grow-1">${A.esc(a.message)}<div class="ai-meta">desde ${A.esc(a.first_at)}${a.open ? '' : ' · resolvido ' + A.esc(a.resolved_at)}${a.ack_by ? ' · visto por ' + A.esc(a.ack_by) : ''}</div></div>
        ${a.open && !a.ack_at && o.ack !== false ? `<button class="btn btn-sm btn-outline-secondary py-0" data-alert-ack="${a.id}" title="Marcar como visto (continua aberto até a condição passar)"><i class="bi bi-check2"></i></button>` : ''}</div>`; }).join('');
    },
    cmdBlock(label, cmd) {
      return `<div class="small fw-semibold mt-2">${label}</div>
        <div class="ai-cmd"><code>${A.esc(cmd)}</code><button class="btn btn-sm btn-outline-secondary" data-copy="${A.esc(cmd)}" title="Copiar"><i class="bi bi-clipboard"></i></button></div>`;
    },
  };

  // bibliotecas partilhadas entre módulos (ex.: tasks_lib.js = fluxo de anotação/revisão, usado por Datasets, Data Explorer e Annotation Studio);
  // a versão (?v=) é a do módulo indicado (o PK inclui os ficheiros <módulo>_*.js no v)
  const libs = {};
  A.lib = (file, mod) => libs[file] || (libs[file] = new Promise((ok, ko) => {
    const s = document.createElement('script');
    s.src = CFG.base + file + '.js?v=' + (MODS[mod]?.v || 1);
    s.onload = ok;
    s.onerror = () => { delete libs[file]; ko(new Error('Não foi possível carregar ' + file)); };
    document.head.appendChild(s);
  }));
  A.wf = async () => { await A.lib('tasks_lib', 'tasks'); return window.AIIMG_WF; };

  // ── barra lateral ──
  let userCollapsed = localStorage.getItem(LS) === 'collapsed';
  const setCollapsed = c => root.classList.toggle('collapsed', c);
  setCollapsed(userCollapsed);
  document.getElementById('aiimgToggle').addEventListener('click', () => {
    const c = !root.classList.contains('collapsed');
    setCollapsed(c);
    if (!MODS[A.current]?.collapse) { userCollapsed = c; localStorage.setItem(LS, c ? 'collapsed' : 'open'); }
  });

  // ── carregamento de módulos ──
  const loading = {};
  function loadModule(m) {
    if (A.modules[m.id] || !m.file) return Promise.resolve();
    if (!loading[m.id]) loading[m.id] = new Promise((ok, ko) => {
      const s = document.createElement('script');
      s.src = CFG.base + m.id + '.js?v=' + m.v;
      s.onload = ok;
      s.onerror = () => { delete loading[m.id]; ko(new Error('Não foi possível carregar o módulo ' + m.label)); };
      document.head.appendChild(s);
    });
    return loading[m.id];
  }
  function placeholder(m) {
    return `<div class="ai-placeholder"><i class="bi bi-${A.esc(m.icon)}"></i>
      <h4 class="mt-2">${A.esc(m.label)}</h4>
      <span class="badge bg-warning text-dark mb-3"><i class="bi bi-cone-striped"></i> Em desenvolvimento</span>
      <p>${A.esc(m.desc)}</p>
      <p class="ai-meta">Este módulo ainda não está implementado. Os servidores, os trabalhos e as actualizações do agente já estão disponíveis em <a href="#/servers">Servers</a>, <a href="#/jobs">Jobs</a> e <a href="#/updates">Agent Updates</a>.</p></div>`;
  }

  // ── contexto de trabalho (barra no topo dos módulos com 'ctx' em tabs/aiimage.php) ──
  // URL: #/<módulo>?…&p=<projecto>&ds=<dataset>&dv=<versão>&srv=<servidor|auto> — o PK valida tudo (permissões e disponibilidade)
  const CX = {p: 'project_id', ds: 'dataset_id', dv: 'version_id', srv: 'server'};
  const CXF = Object.values(CX);
  const sameCtx = (a, b) => !!a && !!b && CXF.every(f => String(a[f] ?? '') === String(b[f] ?? ''));
  let cxErr = '';
  function ctxQs() {
    const c = A.ctx || {}, q = {};
    if (c.project_id) q.p = c.project_id;
    if (c.dataset_id) q.ds = c.dataset_id;
    if (c.version_id) q.dv = c.version_id;
    if (c.server && c.server !== 'auto') q.srv = c.server;
    return q;
  }
  function syncUrl() {   // o URL mostra sempre o contexto (pode copiar-se e abrir noutro lado)
    if (!MODS[A.current]?.ctx) return;
    const q = new URLSearchParams(Object.assign({}, A.params, ctxQs())).toString();
    const h = '#/' + A.current + (q ? '?' + q : '');
    if (location.hash !== h) history.replaceState(null, '', location.pathname + location.search + h);
  }
  async function ctxLoad(params) {
    const q = {};
    for (const [k, f] of Object.entries(CX)) if (params[k] != null && params[k] !== '') q[f] = params[k];
    const fromUrl = Object.keys(q).length > 0;
    if (A.ctxInfo && (!fromUrl || Object.entries(q).every(([f, v]) => String(A.ctx[f] ?? '') === String(v)))) return;   // já carregado: preserva
    const r = await A.api('ctx_get', null, q);
    A.ctxInfo = r; A.ctx = r.context; cxErr = '';
    // um link válido passa a ser a preferência; um link com partes recusadas não apaga a preferência guardada
    if (fromUrl && !r.issues.some(x => x.level !== 'warning') && !sameCtx(r.saved, r.context)) A.api('ctx_save', {context: r.context}).catch(() => {});
  }
  async function ctxSave(part, notify) {
    const c = Object.assign({project_id: null, dataset_id: null, version_id: null, server: 'auto'}, A.ctx || {}, part);
    const was = A.ctx || {};
    if ('project_id' in part && +part.project_id !== +was.project_id) { if (!('dataset_id' in part)) c.dataset_id = null; if (!('version_id' in part)) c.version_id = null; }
    if ('dataset_id' in part && +part.dataset_id !== +was.dataset_id && !('version_id' in part)) c.version_id = null;
    if (part.dataset_id && !('project_id' in part) && !(A.ctxInfo?.options.datasets || []).some(d => d.id === +part.dataset_id)) c.project_id = null;   // o PK encontra o projecto
    if (sameCtx(was, c) && !notify) return;
    try { const r = await A.api('ctx_save', {context: c}); A.ctxInfo = r; A.ctx = r.context; cxErr = ''; }
    catch (e) { cxErr = e.message; drawCtxBar(); return; }
    drawCtxBar(); syncUrl();
    if (!notify) return;
    const def = A.modules[A.current];
    if (def && def.onCtx) { try { def.onCtx(A.ctx); } catch (e) {} return; }
    A.params = {};   // os parâmetros próprios do módulo eram do contexto anterior
    const q = new URLSearchParams(ctxQs()).toString(), h = '#/' + A.current + (q ? '?' + q : '');
    if (location.hash === h) route(); else location.hash = h;
  }
  function drawCtxBar() {
    const bar = main.querySelector('#aiCtxBar');
    if (!bar) return;
    const I = A.ctxInfo, c = A.ctx || {}, esc = A.esc;
    if (!I) { bar.innerHTML = `<div class="ai-ctx"><i class="bi bi-crosshair"></i><span class="text-danger">Contexto indisponível${cxErr ? ': ' + esc(cxErr) : ''}</span></div>`; return; }
    const o = I.options, opt = (v, t, sel) => `<option value="${esc(v)}" ${sel ? 'selected' : ''}>${esc(t)}</option>`;
    const vlab = v => v.number ? `v${v.number}${v.status === 'published' ? '' : ' (trabalho)'}` : 'em trabalho';
    bar.innerHTML = `<div class="ai-ctx" role="toolbar" aria-label="Contexto de trabalho">
      <i class="bi bi-crosshair text-primary" title="Contexto de trabalho: comum a Datasets, Data Explorer, Annotation Studio, Models, AI Assistant e Training"></i>
      <label>Projecto <select class="form-select form-select-sm" data-cx="project_id"><option value="">— escolher —</option>
        ${o.projects.map(p => opt(p.id, p.name + (p.archived ? ' (arquivado)' : ''), p.id === c.project_id)).join('')}</select></label>
      <label>Dataset <select class="form-select form-select-sm" data-cx="dataset_id" ${c.project_id ? '' : 'disabled'}><option value="">— nenhum —</option>
        ${o.datasets.map(d => opt(d.id, d.name + (d.shared ? ' (partilhado)' : '') + (d.aggregate ? ' (agregado)' : ''), d.id === c.dataset_id)).join('')}</select></label>
      <label>Versão <select class="form-select form-select-sm" data-cx="version_id" ${o.versions.length ? '' : 'disabled'}>
        ${o.versions.length ? o.versions.map(v => opt(v.id, vlab(v) + (v.items != null ? ` · ${v.items} imagens` : ''), v.id === c.version_id)).join('') : '<option value="">—</option>'}</select></label>
      <label>Servidor <select class="form-select form-select-sm" data-cx="server">${opt('auto', 'Automático (o escalonador escolhe)', c.server === 'auto')}
        ${o.servers.map(s => opt(s.id, s.name + (s.maintenance ? ' · manutenção' : s.online ? '' : ' · offline'), s.id === c.server)).join('')}</select></label>
      <button type="button" class="btn btn-sm btn-link p-0 ms-auto" data-copy="${esc(location.href)}" title="Copiar o link desta página com este contexto"><i class="bi bi-link-45deg"></i></button></div>
      ${I.issues.length || cxErr ? `<div class="ai-ctx-issues">${I.issues.map(x => `<div class="text-${x.level === 'warning' ? 'warning' : 'danger'}"><i class="bi bi-exclamation-triangle"></i> ${esc(x.msg)}</div>`).join('')}${cxErr ? `<div class="text-danger">${esc(cxErr)}</div>` : ''}</div>` : ''}`;
    const cp = bar.querySelector('[data-copy]');
    if (cp) setTimeout(() => { cp.dataset.copy = location.href; }, 0);
  }
  main.addEventListener('change', ev => {
    const s = ev.target.closest && ev.target.closest('#aiCtxBar [data-cx]');
    if (!s) return;
    const f = s.dataset.cx, v = s.value;
    A.setCtx({[f]: f === 'server' ? (v === 'auto' ? 'auto' : +v) : (v ? +v : null)});
  });
  function ctxSummary() {
    const I = A.ctxInfo;
    if (!I || !I.project) return '<p class="ai-meta text-center">Escolhe um projecto no topo: o contexto acompanha-te entre as páginas.</p>';
    return `<p class="ai-meta text-center">Contexto: <b>${A.esc(I.project.name)}</b>${I.dataset ? ` · ${A.esc(I.dataset.name)}${I.version ? (I.version.number ? ' v' + I.version.number : ' (em trabalho)') : ''}` : ''}
      · servidor ${I.server ? A.esc(I.server.name) : 'automático'}</p>`;
  }

  let seq = 0;
  async function route() {
    const h = location.hash.replace(/^#\/?/, '');
    const [id0, qs] = h.split('?');
    const m = MODS[id0] || MODS.overview;
    const all = Object.fromEntries(new URLSearchParams(qs || ''));
    const params = Object.fromEntries(Object.entries(all).filter(([k]) => !(m.ctx && k in CX)));   // os do contexto não são do módulo
    const my = ++seq;
    const prev = A.modules[A.current];
    if (prev && prev.destroy && A.current !== m.id) { try { prev.destroy(); } catch (e) {} }
    A.current = m.id; A.params = params;
    root.querySelectorAll('.aiimg-nav a').forEach(a => a.classList.toggle('active', a.dataset.mod === m.id));
    setCollapsed(m.collapse ? true : userCollapsed);
    document.title = 'AI Image · ' + m.label;
    if (m.ctx) {
      main.innerHTML = '<div id="aiCtxBar"></div><div id="aiModBody"><div class="ai-meta">A carregar…</div></div>';
      try { await ctxLoad(all); } catch (e) { cxErr = e.message; }
      if (my !== seq) return;
      drawCtxBar(); syncUrl();
    }
    const body = m.ctx ? main.querySelector('#aiModBody') : main;
    if (!m.file) { body.innerHTML = placeholder(m) + (m.ctx ? ctxSummary() : ''); return; }
    if (!m.ctx) main.innerHTML = '<div class="ai-meta">A carregar…</div>';
    try {
      await loadModule(m);
      if (!A.data) await A.refresh();
      if (my !== seq) return;   // entretanto mudou de secção
      body.innerHTML = '';
      A.modules[m.id].render(body, A.data, params);
    } catch (e) {
      if (my === seq) body.innerHTML = '<div class="alert alert-danger">' + A.esc(e.message) + '</div>';
    }
  }
  window.addEventListener('hashchange', route);

  document.addEventListener('click', ev => {
    const cp = ev.target.closest('[data-copy]');
    if (cp && cp.closest('#aiimg, #aiModal')) {
      navigator.clipboard?.writeText(cp.dataset.copy).then(() => { cp.innerHTML = '<i class="bi bi-check2"></i>'; setTimeout(() => cp.innerHTML = '<i class="bi bi-clipboard"></i>', 1500); });
    }
  });

  // tooltip dos gráficos (A.lineChart): cursor vertical + valor do ponto mais próximo
  document.addEventListener('mousemove', ev => {
    const svg = ev.target.closest && ev.target.closest('svg.ai-chart');
    document.querySelectorAll('svg.ai-chart.hov').forEach(g => { if (g !== svg) { g.classList.remove('hov'); g.querySelectorAll('.ai-xhair,.ai-xdot').forEach(e => e.setAttribute('visibility', 'hidden')); } });
    let tip = document.getElementById('aiTip');
    if (!svg) { if (tip) tip.style.display = 'none'; return; }
    const pts = JSON.parse(svg.dataset.pts || '[]'), [L, Rx, t0, t1] = svg.dataset.x.split(',').map(Number);
    const box = svg.getBoundingClientRect(), vb = svg.viewBox.baseVal, px = (ev.clientX - box.left) * vb.width / box.width;
    const tt = t0 + (px - L) / (Rx - L) * (t1 - t0);
    let best = null;
    pts.forEach(p => { if (p[1] != null && (!best || Math.abs(p[0] - tt) < Math.abs(best[0] - tt))) best = p; });
    if (!best) return;
    const xx = L + (Rx - L) * (best[0] - t0) / Math.max(1, t1 - t0), path = svg.querySelector('path');
    const ys = path.getAttribute('d').match(/[ML]([\d.]+) ([\d.]+)/g) || [];
    const seg = ys.map(s => s.slice(1).split(' ').map(Number)).reduce((a, b) => Math.abs(b[0] - xx) < Math.abs(a[0] - xx) ? b : a, [xx, 0]);
    svg.classList.add('hov');
    svg.querySelector('.ai-xhair').setAttribute('x1', xx); svg.querySelector('.ai-xhair').setAttribute('x2', xx); svg.querySelector('.ai-xhair').setAttribute('visibility', 'visible');
    const dot = svg.querySelector('.ai-xdot'); dot.setAttribute('cx', seg[0]); dot.setAttribute('cy', seg[1]); dot.setAttribute('visibility', 'visible');
    if (!tip) { tip = document.createElement('div'); tip.id = 'aiTip'; tip.className = 'ai-tip'; document.body.appendChild(tip); }
    tip.innerHTML = `<b>${A.esc((Math.round(best[1] * 10) / 10) + svg.dataset.unit)}</b><div class="ai-meta">${new Date(best[0] * 1000).toLocaleString('pt-PT')}</div>`;
    tip.style.display = 'block'; tip.style.left = (ev.clientX + 12) + 'px'; tip.style.top = (ev.clientY + 12) + 'px';
  });
  // "visto" num alerta (Overview, Servers)
  document.addEventListener('click', async ev => {
    const b = ev.target.closest && ev.target.closest('[data-alert-ack]');
    if (!b) return;
    b.disabled = true;
    try { await A.api('alert_ack', {id: +b.dataset.alertAck}); await A.refresh(); } catch (e) { alert(e.message); b.disabled = false; }
  });

  route();
  const timer = setInterval(() => {
    if (!document.body.contains(root)) return clearInterval(timer);
    if (document.hidden || A.modalOpen() || !A.modules[A.current]?.onData) return;
    A.refresh().catch(() => {});
  }, 20000);
  // ao voltar a ficar visível, actualiza logo se os dados tiverem mais de 20 s
  let last = Date.now();
  const onVis = () => {
    if (!document.body.contains(root)) return document.removeEventListener('visibilitychange', onVis);
    if (!document.hidden && Date.now() - last > 20000 && !A.modalOpen() && A.modules[A.current]?.onData) A.refresh().catch(() => {});
  };
  document.addEventListener('visibilitychange', onVis);
  const refresh0 = A.refresh;
  A.refresh = async () => { last = Date.now(); return refresh0(); };
})();
