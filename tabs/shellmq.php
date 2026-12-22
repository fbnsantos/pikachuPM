<?php
// tabs/shellmq.php — Infraestrutura → ShellMQ: shells remotas sobre MQTT (https://github.com/fbnsantos/ShellMQ).
// O browser liga-se directamente aos brokers (mqtt.js por WebSocket); api/shellmq.php só guarda as ligações.
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/xterm@5.3.0/css/xterm.min.css">
<script src="https://cdn.jsdelivr.net/npm/xterm@5.3.0/lib/xterm.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/xterm-addon-fit@0.8.0/lib/xterm-addon-fit.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/mqtt@5.3.4/dist/mqtt.min.js"></script>
<style>
.smq { display:grid; grid-template-columns: 300px 1fr; gap:12px; height: calc(100vh - 170px); min-height: 480px; }
@media (max-width: 900px) { .smq { grid-template-columns: 1fr; height:auto; } .smq-main { height: 70vh; } }
.smq-side { border:1px solid #dee2e6; border-radius:10px; background:#fff; overflow:auto; display:flex; flex-direction:column; }
.smq-side-head { padding:10px 12px; border-bottom:1px solid #eee; display:flex; align-items:center; gap:8px; }
.smq-broker { border-bottom:1px solid #f1f3f5; }
.smq-bhead { display:flex; align-items:center; gap:6px; padding:8px 12px; background:#f8f9fa; font-weight:600; font-size:.9em; }
.smq-bhead .smq-bact { margin-left:auto; display:flex; gap:2px; }
.smq-bstat { font-weight:normal; font-size:.75em; color:#6c757d; }
.smq-dev { display:flex; align-items:center; gap:8px; padding:6px 12px 6px 22px; cursor:pointer; font-size:.88em; }
.smq-dev:hover { background:#f1f5ff; } .smq-dev.sel { background:#e7f0ff; }
.smq-dev .meta { color:#6c757d; font-size:.8em; }
.smq-dev .badge { margin-left:auto; }
.smq-dot { width:9px; height:9px; border-radius:50%; flex:none; background:#adb5bd; display:inline-block; }
.smq-dot.on { background:#198754; } .smq-dot.wait { background:#ffc107; } .smq-dot.bad { background:#dc3545; }
.smq-empty { padding:8px 22px; color:#6c757d; font-size:.82em; }
.smq-main { display:flex; flex-direction:column; border:1px solid #dee2e6; border-radius:10px; overflow:hidden; background:#0d0f14; min-height:0; }
.smq-bar { display:flex; flex-wrap:wrap; align-items:center; gap:6px; padding:6px 10px; background:#161a23; color:#cbd5e1; font-size:.85em; }
.smq-bar .title { font-weight:600; color:#fff; margin-right:6px; }
.smq-bar .sid { font-family: Menlo, Consolas, monospace; color:#94a3b8; }
.smq-bar .btn { --bs-btn-padding-y:.1rem; --bs-btn-font-size:.8rem; }
.smq-terms { flex:1; position:relative; min-height:0; }
.smq-term { position:absolute; inset:0; padding:6px; display:none; } .smq-term.visible { display:block; }
.smq-splash { position:absolute; inset:0; display:flex; align-items:center; justify-content:center; flex-direction:column; gap:10px; color:#94a3b8; text-align:center; padding:20px; }
.smq-splash .row-s { display:flex; gap:8px; align-items:center; background:#1a1f2e; padding:6px 10px; border-radius:6px; font-family:Menlo,Consolas,monospace; font-size:.85em; }
.smq-log { max-height:110px; overflow:auto; background:#0a0c10; color:#94a3b8; font: 11px/1.4 Menlo, Consolas, monospace; padding:4px 8px; border-top:1px solid #222; display:none; }
.smq-log.show { display:block; } .smq-log .ok { color:#4af2a1; } .smq-log .warn { color:#f6e05e; } .smq-log .err { color:#fc8181; }
.smq-cmd { display:flex; gap:6px; } .smq-cmd code { flex:1; display:block; background:#1e1e1e; color:#d4d4d4; padding:8px 10px; border-radius:6px; font-size:.8em; word-break:break-all; white-space:pre-wrap; }
</style>

<div id="smqWrap">
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
  <div><h4 class="mb-0"><i class="bi bi-terminal-split"></i> ShellMQ</h4>
    <div class="text-muted small">Shells remotas sobre MQTT em dispositivos com o <a href="https://github.com/fbnsantos/ShellMQ" target="_blank" rel="noopener">ShellMQ</a>. O browser liga-se directamente aos brokers por WebSocket.</div></div>
  <div class="d-flex gap-2">
    <button class="btn btn-outline-secondary btn-sm" id="smqLogBtn"><i class="bi bi-list-ul"></i> Log</button>
    <button class="btn btn-primary btn-sm" data-act="broker-new"><i class="bi bi-plus-lg"></i> Broker</button>
    <button class="btn btn-success btn-sm" data-act="quick-install" title="Gerar um comando para instalar ou actualizar o ShellMQ num dispositivo"><i class="bi bi-terminal-plus"></i> Comando de instalação</button>
  </div>
</div>

<div class="smq">
  <div class="smq-side" id="smqSide"><div class="smq-empty">A carregar…</div></div>
  <div class="smq-main">
    <div class="smq-bar" id="smqBar"><span class="title">—</span></div>
    <div class="smq-terms" id="smqTerms"><div class="smq-splash" id="smqSplash">Escolhe um dispositivo à esquerda.</div></div>
    <div class="smq-log" id="smqLog"></div>
  </div>
</div>
</div>

<div class="modal fade" id="smqModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <form class="modal-content" id="smqForm" autocomplete="off">
      <div class="modal-header"><h5 class="modal-title" id="smqModalTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body" id="smqModalBody"></div>
      <div class="modal-footer" id="smqModalFoot"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary">Guardar</button></div>
    </form>
  </div>
</div>

<script>
(function () {
  const API = 'api/shellmq.php';
  const $ = s => document.querySelector(s);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const rid = n => Array.from(crypto.getRandomValues(new Uint8Array(n)), b => 'abcdefghijklmnopqrstuvwxyz0123456789'[b % 36]).join('');

  let BROKERS = [], META = {};           // META["bid|dev"] = {alias, notes}
  const conns = {};                       // bid -> {client, state, text, devices:{dev: presence}}
  const sessions = {};                    // "bid|dev" -> sessão
  let sel = null;                         // {bid, dev}

  async function api(action, body) {
    const opt = {credentials: 'same-origin'};
    if (body) Object.assign(opt, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-PK-ShellMQ': '1'}, body: JSON.stringify(body)});
    const r = await fetch(API + '?action=' + action, opt);
    let j = {}; try { j = await r.json(); } catch (e) {}
    if (!r.ok) throw new Error(j.error || 'HTTP ' + r.status);
    return j;
  }
  function log(msg, cls = '') {
    const d = document.createElement('div'); d.className = cls;
    d.textContent = `[${new Date().toLocaleTimeString('pt-PT', {hour12: false})}] ${msg}`;
    const p = $('#smqLog'); p.appendChild(d); p.scrollTop = p.scrollHeight;
    if (cls === 'err') p.classList.add('show');
  }
  $('#smqLogBtn').onclick = () => $('#smqLog').classList.toggle('show');
  const key = (bid, dev) => bid + '|' + dev;
  const label = (bid, dev) => (META[key(bid, dev)] || {}).alias || dev;

  // ── Ligações aos brokers ────────────────────────────────────────
  async function load() {
    const j = await api('list');
    BROKERS = j.brokers; META = {};
    j.devices.forEach(d => META[key(d.broker_id, d.device_id)] = d);
    for (const bid of Object.keys(conns)) if (!BROKERS.some(b => b.id === +bid)) disconnect(+bid, true);
    renderSide();
    BROKERS.forEach(b => { if (!conns[b.id]) connect(b); });
  }

  async function connect(b) {
    const c = conns[b.id] = {client: null, state: 'wait', text: 'a ligar…', devices: {}};
    renderSide();
    if (location.protocol === 'https:' && b.ws_url.startsWith('ws://')) {
      c.state = 'bad'; c.text = 'precisa de wss:// (o PK está em https)';
      log(`${b.name}: o browser bloqueia ws:// numa página https — configura um listener WebSocket com TLS e usa wss://`, 'err');
      return renderSide();
    }
    let cred;
    try { cred = await api('creds', {id: b.id}); } catch (e) { c.state = 'bad'; c.text = e.message; return renderSide(); }
    const opts = {clientId: 'pk-shellmq-' + rid(8), reconnectPeriod: 3000, connectTimeout: 10000};
    if (cred.username) { opts.username = cred.username; opts.password = cred.password; }
    log(`${b.name}: a ligar a ${cred.ws_url}…`);
    const client = mqtt.connect(cred.ws_url, opts);
    c.client = client;
    let attempts = 0, ever = false;
    client.on('connect', () => {
      c.state = 'on'; c.text = 'ligado'; attempts = 0;
      log(`${b.name}: ${ever ? 'religado' : 'ligado'}`, 'ok');
      if (!ever) client.subscribe('shell/+/presence', {qos: 1});
      ever = true;
      renderSide(); renderBar();
    });
    client.on('message', (topic, payload) => onMessage(b.id, topic, payload));
    client.on('error', err => { c.state = 'bad'; c.text = err.message; log(`${b.name}: ${err.message}`, 'err'); renderSide(); });
    client.on('offline', () => { c.state = 'wait'; c.text = 'sem ligação, a tentar…'; renderSide(); });
    client.on('reconnect', () => { attempts++; if (attempts <= 3 || attempts % 10 === 0) log(`${b.name}: nova tentativa (${attempts})`, 'warn'); });
    client.on('end', () => { if (conns[b.id] === c) { c.state = 'off'; c.text = 'desligado'; renderSide(); } });
  }
  function disconnect(bid, forget) {
    const c = conns[bid]; if (!c) return;
    Object.keys(sessions).filter(k => k.startsWith(bid + '|')).forEach(k => detach(k));
    if (c.client) c.client.end(true);
    if (forget) delete conns[bid]; else { c.state = 'off'; c.text = 'desligado'; c.devices = {}; }
    if (sel && sel.bid === bid && forget) sel = null;
    renderSide(); show();
  }

  function onMessage(bid, topic, payload) {
    let m = topic.match(/^shell\/([^/]+)\/presence$/);
    if (m) return onPresence(bid, m[1], payload);
    m = topic.match(/^shell\/([^/]+)\/control\/announce\/([^/]+)$/);
    if (m) { const s = sessions[key(bid, m[1])]; if (s && s.id === m[2]) onAnnounce(s, payload); return; }
    m = topic.match(/^shell\/([^/]+)\/session\/([^/]+)\/out$/);
    if (m) { const s = sessions[key(bid, m[1])]; if (s && s.id === m[2] && !s.attaching) s.term.write(payload); return; }
    m = topic.match(/^shell\/([^/]+)\/session\/([^/]+)\/replay\/([^/]+)$/);
    if (m) { const s = sessions[key(bid, m[1])]; if (s && s.id === m[2] && s.replyId === m[3]) onReplay(s, payload); }
  }
  function onPresence(bid, dev, payload) {
    let d; try { d = JSON.parse(payload.toString()); } catch (e) { return; }
    const c = conns[bid]; if (!c) return;
    const was = c.devices[dev] && c.devices[dev].online;
    c.devices[dev] = d;
    const s = sessions[key(bid, dev)];
    if (d.online) {
      if (was === false) log(`${label(bid, dev)} online`, 'ok');
      if (s && s.active && Array.isArray(d.sessions) && !d.sessions.some(x => x.session_id === s.id)) ended(s, 'a sessão já não existe no dispositivo');
    } else {
      if (was) log(`${label(bid, dev)} offline`, 'warn');
      if (s && s.active) s.term.write('\r\n\x1b[33m[dispositivo offline — à espera que volte]\x1b[0m\r\n');
    }
    renderSide();
    if (sel && sel.bid === bid && sel.dev === dev && !s) show();
  }

  // ── Sessões (protocolo ShellMQ) ─────────────────────────────────
  function topics(dev, id) {
    return {in: `shell/${dev}/session/${id}/in`, out: `shell/${dev}/session/${id}/out`,
            resize: `shell/${dev}/session/${id}/resize`, announce: `shell/${dev}/control/announce/${id}`};
  }
  function makeSession(bid, dev, id) {
    const s = {bid, dev, id, k: key(bid, dev), t: topics(dev, id), active: false, ended: false, attaching: false, replyId: null};
    s.el = document.createElement('div'); s.el.className = 'smq-term';
    $('#smqTerms').appendChild(s.el);
    s.term = new Terminal({fontFamily: "Menlo, Consolas, 'DejaVu Sans Mono', monospace", fontSize: 14, cursorBlink: true, scrollback: 5000,
      theme: {background: '#0d0f14', foreground: '#e2e8f0', cursor: '#4af2a1'}});
    s.fit = new (window.FitAddon.FitAddon || window.FitAddon)();
    s.term.loadAddon(s.fit);
    s.term.open(s.el);
    s.term.onData(data => { const c = conns[bid]; if (s.active && c && c.client) c.client.publish(s.t.in, data, {qos: 0}); });
    sessions[s.k] = s;
    return s;
  }
  function client(bid) { const c = conns[bid]; return c && c.client && c.client.connected ? c.client : null; }
  function openNew() {
    const {bid, dev} = sel, cl = client(bid); if (!cl) return;
    if (sessions[key(bid, dev)]) detach(key(bid, dev));
    const s = makeSession(bid, dev, rid(8));
    cl.subscribe(s.t.out, {qos: 0}); cl.subscribe(s.t.announce, {qos: 1});
    setTimeout(() => cl.publish(`shell/${dev}/control/new`, JSON.stringify({session_id: s.id}), {qos: 1}), 300);
    setTimeout(() => { if (!s.active && !s.ended && sessions[s.k] === s) s.term.write('\x1b[33mSem resposta do dispositivo. Confirma que o serviço mole está a correr e que o utilizador MQTT tem acesso a shell/#.\x1b[0m\r\n'); }, 8000);
    s.term.write(`\x1b[90mA ligar a ${dev}…\x1b[0m\r\n`);
    log(`Nova sessão ${s.id} em ${label(bid, dev)}`);
    show(); renderSide();
  }
  function attach(id) {
    const {bid, dev} = sel, cl = client(bid); if (!cl) return;
    if (sessions[key(bid, dev)]) detach(key(bid, dev));
    const s = makeSession(bid, dev, id);
    s.attaching = true; s.replyId = rid(10);
    s.t.replay = `shell/${dev}/session/${id}/replay/${s.replyId}`;
    cl.subscribe(s.t.replay, {qos: 1}); cl.subscribe(s.t.out, {qos: 0}); cl.subscribe(s.t.announce, {qos: 1});
    setTimeout(() => cl.publish(`shell/${dev}/control/attach`, JSON.stringify({session_id: id, reply_id: s.replyId}), {qos: 1}), 300);
    setTimeout(() => { if (s.attaching && sessions[s.k] === s) ended(s, 'sessão não encontrada no dispositivo'); }, 6000);
    show(); renderSide();
  }
  function onReplay(s, payload) {
    if (!s.attaching) return;
    s.attaching = false; s.active = true;
    const cl = client(s.bid); if (cl) cl.unsubscribe(s.t.replay);
    s.term.reset(); s.term.write(payload);
    s.term.write('\r\n\x1b[90m[sessão retomada — carrega Enter se não vires o prompt]\x1b[0m\r\n');
    log(`Sessão ${s.id} retomada em ${label(s.bid, s.dev)}`, 'ok');
    resize(s); focus(s); renderBar(); renderSide();
  }
  function onAnnounce(s, payload) {
    if (payload.length === 0) { if (s.active) ended(s, 'sessão fechada'); return; }
    let d; try { d = JSON.parse(payload.toString()); } catch (e) { return; }
    if (d.session_id !== s.id || s.active || s.ended || s.attaching) return;
    s.active = true;
    s.term.write(`\x1b[1;32m● ligado a ${s.dev}\x1b[0m\r\n`);
    log(`Sessão ${s.id} activa`, 'ok');
    resize(s); focus(s); renderBar(); renderSide();
  }
  function ended(s, why) {
    if (s.ended) return;
    s.active = false; s.attaching = false; s.ended = true;
    const cl = client(s.bid); if (cl) cl.unsubscribe(s.t.out);
    s.term.write(`\r\n\x1b[90m[${why} — "Nova sessão" para abrir outra]\x1b[0m\r\n`);
    log(`Sessão ${s.id} terminou (${why})`, 'warn');
    renderBar(); renderSide();
  }
  // deixa de mostrar a sessão; a shell continua no dispositivo e pode ser retomada
  function detach(k) {
    const s = sessions[k]; if (!s) return;
    const cl = client(s.bid);
    if (cl) { cl.unsubscribe(s.t.out); cl.unsubscribe(s.t.announce); if (s.t.replay) cl.unsubscribe(s.t.replay); }
    s.term.dispose(); s.el.remove(); delete sessions[k];
    show(); renderSide();
  }
  function closeSess() {
    const s = cur(); if (!s) return;
    const cl = client(s.bid);
    if (cl && !s.ended) cl.publish(`shell/${s.dev}/control/close`, JSON.stringify({session_id: s.id}), {qos: 1});
    s.ended = true; detach(s.k);
  }
  function resize(s) { const cl = client(s.bid); if (s && s.active && cl) cl.publish(s.t.resize, JSON.stringify({rows: s.term.rows, cols: s.term.cols}), {qos: 0}); }
  function focus(s) { if (cur() === s) setTimeout(() => s.term.focus(), 80); }
  const cur = () => sel ? sessions[key(sel.bid, sel.dev)] : null;
  setInterval(() => Object.values(sessions).forEach(s => {
    const cl = client(s.bid);
    if (cl && !s.ended) cl.publish(`shell/${s.dev}/control/keepalive`, JSON.stringify({session_ids: [s.id]}), {qos: 0});
  }), 30000);
  window.addEventListener('resize', () => { const s = cur(); if (s) { s.fit.fit(); resize(s); } });

  // ── Interface ───────────────────────────────────────────────────
  function age(t) {
    if (!t) return '';
    const m = Math.max(0, Math.round((Date.now() / 1000 - t) / 60));
    return m < 1 ? 'agora' : m < 60 ? `há ${m} min` : `há ${Math.floor(m / 60)} h ${m % 60} min`;
  }
  function renderSide() {
    if (!BROKERS.length) {
      $('#smqSide').innerHTML = `<div class="p-3 small text-muted">Ainda não há brokers.<br>Adiciona o broker MQTT onde os dispositivos ShellMQ se ligam (listener WebSocket, normalmente porta 9001).
        <div class="mt-2"><button class="btn btn-sm btn-outline-primary" data-act="broker-new">Adicionar broker</button></div></div>`;
      return;
    }
    $('#smqSide').innerHTML = BROKERS.map(b => {
      const c = conns[b.id] || {state: 'off', text: 'desligado', devices: {}};
      const devs = Object.keys(c.devices).sort((x, y) => (c.devices[y].online ? 1 : 0) - (c.devices[x].online ? 1 : 0) || label(b.id, x).localeCompare(label(b.id, y)));
      Object.keys(sessions).filter(k => k.startsWith(b.id + '|')).map(k => k.slice(String(b.id).length + 1)).forEach(d => { if (!devs.includes(d)) devs.push(d); });
      return `<div class="smq-broker">
        <div class="smq-bhead"><span class="smq-dot ${c.state}"></span><span class="text-truncate" title="${esc(b.ws_url)}">${esc(b.name)}</span>${b.shared ? '' : ' <i class="bi bi-lock" title="Privado"></i>'}
          <span class="smq-bact">
            ${c.state === 'off' || c.state === 'bad' ? `<button class="btn btn-sm btn-link p-0" data-act="reconnect" data-bid="${b.id}" title="Ligar"><i class="bi bi-plug"></i></button>` : `<button class="btn btn-sm btn-link p-0" data-act="disconnect" data-bid="${b.id}" title="Desligar"><i class="bi bi-plug-fill"></i></button>`}
            <button class="btn btn-sm btn-link p-0" data-act="install" data-bid="${b.id}" title="Instalar ShellMQ num dispositivo"><i class="bi bi-download"></i></button>
            ${b.can_manage ? `<button class="btn btn-sm btn-link p-0" data-act="broker-edit" data-bid="${b.id}" title="Editar"><i class="bi bi-pencil"></i></button>` : ''}
          </span></div>
        <div class="smq-bstat px-3">${esc(c.text)}</div>
        ${devs.length ? devs.map(d => {
          const p = c.devices[d], s = sessions[key(b.id, d)], on = p && p.online;
          const isSel = sel && sel.bid === b.id && sel.dev === d;
          const al = (META[key(b.id, d)] || {}).alias;
          return `<div class="smq-dev ${isSel ? 'sel' : ''}" data-dev="${esc(d)}" data-bid="${b.id}" title="${esc(d)}">
            <span class="smq-dot ${on ? 'on' : ''}"></span>
            <div class="text-truncate"><div class="text-truncate">${esc(al || d)}</div><div class="meta">${al ? esc(d) + ' · ' : ''}${on ? `${p.active_sessions || 0} sessões` : 'offline'}</div></div>
            ${s ? `<span class="badge ${s.ended ? 'bg-secondary' : s.active ? 'bg-success' : 'bg-warning text-dark'}">${s.ended ? 'terminada' : s.active ? 'aberta' : '…'}</span>` : ''}
          </div>`;
        }).join('') : `<div class="smq-empty">${c.state === 'on' ? 'Nenhum dispositivo ShellMQ neste broker.' : ''}</div>`}
      </div>`;
    }).join('');
  }
  function renderBar() {
    const bar = $('#smqBar');
    if (!sel) { bar.innerHTML = '<span class="title">—</span>'; return; }
    const s = cur(), p = (conns[sel.bid] || {devices: {}}).devices[sel.dev], ok = !!client(sel.bid);
    const b = BROKERS.find(x => x.id === sel.bid) || {};
    bar.innerHTML = `<span class="smq-dot ${p && p.online ? 'on' : ''}"></span><span class="title">${esc(label(sel.bid, sel.dev))}</span>
      <span class="text-secondary">${esc(b.name || '')}</span>
      ${s ? `<span class="sid">${esc(s.id)}${s.ended ? ' (terminada)' : ''}</span>` : ''}
      <span class="ms-auto d-flex gap-1">
        <button class="btn btn-sm btn-outline-light" data-act="dev-edit" title="Nome e notas"><i class="bi bi-pencil"></i></button>
        ${ok ? '<button class="btn btn-sm btn-success" data-act="new"><i class="bi bi-plus"></i> Nova sessão</button>' : ''}
        ${s ? '<button class="btn btn-sm btn-outline-light" data-act="detach" title="A shell continua a correr no dispositivo">Sessões</button><button class="btn btn-sm btn-outline-danger" data-act="close">Fechar sessão</button>' : ''}
      </span>`;
  }
  function show() {
    document.querySelectorAll('.smq-term').forEach(e => e.classList.remove('visible'));
    const splash = $('#smqSplash'), s = cur();
    renderBar();
    if (s) { splash.style.display = 'none'; s.el.classList.add('visible'); s.fit.fit(); resize(s); s.term.focus(); return; }
    splash.style.display = '';
    if (!sel) { splash.innerHTML = 'Escolhe um dispositivo à esquerda.'; return; }
    const c = conns[sel.bid], p = c && c.devices[sel.dev], meta = META[key(sel.bid, sel.dev)];
    const notes = meta && meta.notes ? `<div class="small text-start" style="max-width:600px;white-space:pre-wrap;color:#cbd5e1">${esc(meta.notes)}</div>` : '';
    if (!c || c.state !== 'on') { splash.innerHTML = `Sem ligação ao broker.${notes}`; return; }
    if (!p || !p.online) { splash.innerHTML = `<div><strong>${esc(label(sel.bid, sel.dev))}</strong> está offline.</div>${notes}`; return; }
    const open = p.sessions || [];
    splash.innerHTML = `<div>${open.length ? `Sessões abertas em <strong>${esc(label(sel.bid, sel.dev))}</strong>` : `Sem sessões abertas em <strong>${esc(label(sel.bid, sel.dev))}</strong>`}</div>
      ${open.map(x => `<div class="row-s"><span>${esc(x.session_id)}</span><span class="text-secondary">${age(x.created_at)}</span><button class="btn btn-sm btn-primary py-0" data-act="attach" data-sid="${esc(x.session_id)}">Retomar</button></div>`).join('')}
      <button class="btn btn-success btn-sm" data-act="new"><i class="bi bi-plus"></i> Nova sessão</button>${notes}`;
  }
  function select(bid, dev) { sel = {bid, dev}; renderSide(); show(); }

  // ── Modais ──────────────────────────────────────────────────────
  let onSubmit = null;
  function modal(title, html, submit, footHtml) {
    $('#smqModalTitle').textContent = title; $('#smqModalBody').innerHTML = html; onSubmit = submit;
    $('#smqModalFoot').style.display = submit ? '' : 'none';
    bootstrap.Modal.getOrCreateInstance($('#smqModal')).show();
  }
  $('#smqForm').addEventListener('submit', async ev => {
    ev.preventDefault();
    try { await onSubmit(ev.target); bootstrap.Modal.getInstance($('#smqModal')).hide(); } catch (e) { alert(e.message); }
  });
  function brokerForm(b) {
    b = b || {mqtt_port: 1883, shared: true};
    modal(b.id ? 'Editar broker' : 'Novo broker', `
      <div class="row g-2">
        <div class="col-sm-5"><label class="form-label small mb-0">Nome *</label><input class="form-control" name="name" required value="${esc(b.name || '')}" placeholder="ex: Broker laboratório"></div>
        <div class="col-sm-7"><label class="form-label small mb-0">URL WebSocket *</label><input class="form-control font-monospace" name="ws_url" required value="${esc(b.ws_url || '')}" placeholder="wss://broker.exemplo.pt:9001/mqtt">
          <div class="form-text">${location.protocol === 'https:' ? 'O PK está em https: tem de ser <code>wss://</code> (listener websockets com certificado).' : 'Listener <code>protocol websockets</code> do mosquitto.'}</div></div>
        <div class="col-sm-6"><label class="form-label small mb-0">Utilizador MQTT</label><input class="form-control" name="username" value="${esc(b.username || '')}" autocomplete="off"></div>
        <div class="col-sm-6"><label class="form-label small mb-0">Password MQTT ${b.has_pass ? '(vazio = mantém)' : ''}</label><input class="form-control" type="password" name="password" autocomplete="new-password">
          ${b.has_pass ? '<div class="form-check small mt-1"><input class="form-check-input" type="checkbox" name="clear_password" id="smqClr"><label class="form-check-label" for="smqClr">Remover password</label></div>' : ''}</div>
        <div class="col-12"><div class="form-text">Este utilizador precisa de acesso <strong>ler e escrever</strong> a <code>shell/#</code> (em MQTT &amp; WebRTC → Acessos, se o broker for gerido pelo PK). A password fica cifrada no PK e é enviada ao browser de quem abre esta página para se ligar ao broker.</div></div>
        <div class="col-12"><h6 class="mt-2 mb-0 small fw-bold">Para o instalador nos dispositivos (MQTT TCP)</h6></div>
        <div class="col-sm-6"><label class="form-label small mb-0">Host</label><input class="form-control" name="mqtt_host" value="${esc(b.mqtt_host || '')}" placeholder="por omissão, o host do URL"></div>
        <div class="col-sm-3"><label class="form-label small mb-0">Porta</label><input class="form-control" type="number" name="mqtt_port" value="${esc(b.mqtt_port)}"></div>
        <div class="col-sm-3 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" name="mqtt_tls" id="smqTls" ${b.mqtt_tls ? 'checked' : ''}><label class="form-check-label small" for="smqTls">TLS</label></div></div>
        <div class="col-12"><label class="form-label small mb-0">Notas</label><textarea class="form-control" name="notes" rows="3">${esc(b.notes || '')}</textarea></div>
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="shared" id="smqSh" ${b.shared ? 'checked' : ''}><label class="form-check-label small" for="smqSh">Partilhado com todos os utilizadores com acesso a esta página</label></div></div>
        ${b.id ? `<div class="col-12 text-end"><button type="button" class="btn btn-sm btn-outline-danger" data-act="broker-del" data-bid="${b.id}"><i class="bi bi-trash"></i> Apagar broker</button></div>` : ''}
      </div>`, async f => {
        const r = await api('save', {id: b.id || 0, name: f.name.value, ws_url: f.ws_url.value, username: f.username.value, password: f.password.value,
          clear_password: f.clear_password ? f.clear_password.checked : false, mqtt_host: f.mqtt_host.value, mqtt_port: +f.mqtt_port.value,
          mqtt_tls: f.mqtt_tls.checked, notes: f.notes.value, shared: f.shared.checked});
        if (b.id) disconnect(b.id, true);
        await load();
        return r;
      });
  }
  async function installInfo(b) {
    let cred = {};
    try { cred = await api('creds', {id: b.id}); } catch (e) {}
    const host = b.mqtt_host || (b.ws_url.match(/^wss?:\/\/([^/:]+|\[[^\]]+\])/) || [])[1] || 'BROKER';
    const q = s => "'" + String(s).replace(/'/g, "'\\''") + "'";
    const cmd = dev => `git clone https://github.com/fbnsantos/ShellMQ && cd ShellMQ/Python && sudo bash install.sh --broker ${host} --port ${b.mqtt_port}${b.mqtt_tls ? ' --tls' : ''} --device-id ${q(dev || 'NOME-UNICO')}${cred.username ? ' --username ' + q(cred.username) : ''}${cred.password ? ' --password ' + q(cred.password) : ''}`;
    modal('Instalar ShellMQ num dispositivo — ' + b.name, `
      <label class="form-label small mb-0">Device id (único por dispositivo)</label>
      <input class="form-control mb-2" id="smqDevId" placeholder="ex: robot-agrob-1">
      <div class="small mb-1">No dispositivo (Linux com systemd, Python 3):</div>
      <div class="smq-cmd"><code id="smqInstCmd">${esc(cmd(''))}</code><button type="button" class="btn btn-sm btn-outline-secondary" id="smqInstCopy"><i class="bi bi-clipboard"></i></button></div>
      <ul class="small text-muted mt-2 mb-0">
        <li>Fica como serviço <code>mole</code> (arranca com a máquina): <code>systemctl status mole</code>, <code>journalctl -u mole -f</code>.</li>
        <li>Opções: <code>--user NOME</code> (utilizador Linux da shell), <code>--shell /bin/zsh</code>, <code>--uninstall</code>.</li>
        <li>Dois dispositivos com o mesmo device id expulsam-se mutuamente do broker.</li>
        ${cred.password ? '<li>O comando inclui a password do broker: não o partilhes fora da equipa.</li>' : ''}
      </ul>`, null);
    const upd = () => $('#smqInstCmd').textContent = cmd($('#smqDevId').value.trim());
    $('#smqDevId').oninput = upd;
    $('#smqInstCopy').onclick = () => navigator.clipboard?.writeText($('#smqInstCmd').textContent);
  }
  async function quickInstall() {
    const r = await api('install_new', {});
    const q = s => "'" + String(s).replace(/'/g, "'\\''") + "'";
    modal('Instalar ou actualizar o ShellMQ', `
      <div class="small mb-2">Broker <strong>${esc(r.host)}</strong>, utilizador <strong>${esc(r.user)}</strong> (password de ${esc(r.source)}).</div>
      <div class="row g-2 mb-2">
        <div class="col-sm-6"><label class="form-label small mb-0" for="smqQDev">Nome do dispositivo (opcional)</label><input class="form-control" id="smqQDev" maxlength="128" placeholder="vazio = nome da máquina">
          <div class="invalid-feedback">Sem espaços, aspas, /, + nem #.</div></div>
        <div class="col-sm-3"><label class="form-label small mb-0" for="smqQPort">Porta</label><input class="form-control" type="number" min="1" max="65535" id="smqQPort" value="${esc(r.port)}"></div>
        <div class="col-sm-3 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" id="smqQTls" ${r.tls ? 'checked' : ''}><label class="form-check-label small" for="smqQTls">Cifrar (TLS)</label></div></div>
      </div>
      <div class="small mb-1">No dispositivo (Linux com systemd e Python 3):</div>
      <div class="smq-cmd"><code id="smqQCmd"></code><button type="button" class="btn btn-sm btn-outline-secondary" id="smqQCopy" title="Copiar"><i class="bi bi-clipboard"></i></button></div>
      <div class="small mt-2" id="smqQWarn"></div>
      <ul class="small text-muted mt-2 mb-0">
        <li>O comando é válido durante ${esc(r.hours)} hora e serve em vários dispositivos. Quem o tiver nesse período consegue obter a password do broker: não o partilhes.</li>
        <li>Instala a última versão do GitHub como serviço <code>mole</code>. Se já existir, actualiza-a e mantém o nome do dispositivo.</li>
        <li>A shell corre com o utilizador Linux que fizer <code>sudo</code>; para outro, acrescenta <code>--user NOME</code> no fim.</li>
        <li>Dois dispositivos com o mesmo nome expulsam-se mutuamente do broker.</li>
      </ul>`, null);
    const upd = () => {
      const dev = $('#smqQDev').value.trim(), port = Math.min(65535, Math.max(1, parseInt($('#smqQPort').value, 10) || 1883)), tls = $('#smqQTls').checked;
      const bad = /[\s/+#'"\\$`%]/.test(dev);
      $('#smqQDev').classList.toggle('is-invalid', bad);
      $('#smqQCopy').disabled = bad;
      $('#smqQCmd').textContent = bad ? '' : `curl -fsSL ${q(r.url)} | sudo bash -s -- --broker ${r.host} --port ${port}${tls ? ' --tls' : ''}${dev ? ' --device-id ' + q(dev) : ''}`;
      $('#smqQWarn').innerHTML = !tls ? '<span class="text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> Sem TLS, a password e tudo o que passar na shell seguem em claro na rede.</span>'
        : port === 1883 ? '<span class="text-danger"><i class="bi bi-exclamation-triangle"></i> Com TLS, o ShellMQ troca a porta 1883 pela 8883: o broker tem de ter a 8883 aberta com TLS.</span>' : '';
    };
    ['#smqQDev', '#smqQPort', '#smqQTls'].forEach(s => $(s).oninput = upd);
    $('#smqQCopy').onclick = () => navigator.clipboard?.writeText($('#smqQCmd').textContent);
    upd();
  }
  function devForm() {
    const m = META[key(sel.bid, sel.dev)] || {}, {bid, dev} = sel;
    modal('Dispositivo ' + dev, `
      <label class="form-label small mb-0">Nome a mostrar</label><input class="form-control mb-2" name="alias" value="${esc(m.alias || '')}" placeholder="${esc(dev)}">
      <label class="form-label small mb-0">Notas</label><textarea class="form-control" name="notes" rows="6" placeholder="Onde está, para que serve, utilizador, cuidados…">${esc(m.notes || '')}</textarea>`,
      async f => {
        await api('device_save', {broker_id: bid, device_id: dev, alias: f.alias.value, notes: f.notes.value});
        META[key(bid, dev)] = {broker_id: bid, device_id: dev, alias: f.alias.value.trim(), notes: f.notes.value};
        renderSide(); show();
      });
  }

  // ── Eventos ─────────────────────────────────────────────────────
  document.addEventListener('click', async ev => {
    const d = ev.target.closest('.smq-dev');
    if (d) return select(+d.dataset.bid, d.dataset.dev);
    const b = ev.target.closest('[data-act]');
    if (!b || !b.closest('#smqWrap, #smqModal')) return;
    const bid = +b.dataset.bid, br = BROKERS.find(x => x.id === bid);
    try {
      switch (b.dataset.act) {
        case 'broker-new': brokerForm(); break;
        case 'broker-edit': brokerForm(br); break;
        case 'broker-del':
          if (!confirm('Apagar este broker do PK? As shells nos dispositivos não são afectadas.')) return;
          await api('delete', {id: bid}); bootstrap.Modal.getInstance($('#smqModal')).hide(); disconnect(bid, true); await load(); break;
        case 'install': installInfo(br); break;
        case 'quick-install': b.disabled = true; try { await quickInstall(); } finally { b.disabled = false; } break;
        case 'reconnect': disconnect(bid, true); connect(br); break;
        case 'disconnect': disconnect(bid, false); break;
        case 'new': openNew(); break;
        case 'attach': attach(b.dataset.sid); break;
        case 'detach': { const s = cur(); if (s) detach(s.k); break; }
        case 'close': if (confirm('Fechar a sessão? A shell e os processos dela terminam no dispositivo.')) closeSess(); break;
        case 'dev-edit': devForm(); break;
      }
    } catch (e) { alert(e.message); }
  });
  $('#smqTerms').addEventListener('click', () => { const s = cur(); if (s) s.term.focus(); });

  load().catch(e => { $('#smqSide').innerHTML = `<div class="p-3 text-danger small">${esc(e.message)}</div>`; });
})();
</script>
