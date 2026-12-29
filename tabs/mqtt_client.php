<?php
// tabs/mqtt_client.php — Infraestrutura → Cliente MQTT.
// O browser liga-se directamente ao broker (mqtt.js por WebSocket). Servidores, utilizadores e passwords
// vêm de api/broker.php (os mesmos do separador MQTT & WebRTC); este separador não grava nada no PK.
?>
<script src="https://cdn.jsdelivr.net/npm/mqtt@5.3.4/dist/mqtt.min.js"></script>
<style>
.mc-wrap { max-width:1500px; }
.mc-meta { color:#6c757d; font-size:.85em; }
.mc-box { border:1px solid #dee2e6; border-radius:10px; padding:12px; background:#fff; }
.mc-dot { width:10px; height:10px; border-radius:50%; display:inline-block; background:#adb5bd; }
.mc-dot.on { background:#198754; } .mc-dot.wait { background:#ffc107; } .mc-dot.bad { background:#dc3545; }
.mc-mono { font-family:Menlo, Consolas, monospace; font-size:.83em; }
.mc-list { height:560px; overflow:auto; border:1px solid #e9ecef; border-radius:6px; }
.mc-row { display:flex; gap:8px; align-items:flex-start; padding:4px 8px; border-bottom:1px solid #f1f3f5; cursor:pointer; }
.mc-row:hover { background:#f8f9fa; } .mc-row.on { background:#e7f1ff; }
.mc-row .t { word-break:break-all; } .mc-row .v { color:#6c757d; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.mc-stream { height:380px; overflow:auto; background:#1e1e1e; color:#d4d4d4; border-radius:6px; padding:6px 10px; }
.mc-msg { border-bottom:1px solid #333; padding:3px 0; }
.mc-msg .h { color:#8ab4f8; word-break:break-all; } .mc-msg .h span { color:#8a8a8a; }
.mc-msg pre { margin:0; color:#d4d4d4; white-space:pre-wrap; word-break:break-all; font-size:1em; }
</style>

<div class="mc-wrap" id="mcApp">
  <h4 class="mb-0"><i class="bi bi-chat-square-dots"></i> Cliente MQTT</h4>
  <div class="mc-meta mb-3">Liga o teu browser a um broker do <a href="?tab=broker">MQTT &amp; WebRTC</a> com um dos utilizadores registados.</div>

  <form class="mc-box mb-3" id="mcConn" autocomplete="off">
    <div class="row g-2 align-items-end">
      <div class="col-md-3"><label class="form-label small mb-0" for="mcServer">Broker</label><select class="form-select form-select-sm" id="mcServer"></select></div>
      <div class="col-md-2"><label class="form-label small mb-0" for="mcUser">Utilizador</label><select class="form-select form-select-sm" id="mcUser"></select></div>
      <div class="col-md-2 d-none" id="mcPassCol"><label class="form-label small mb-0" for="mcPass">Password</label><input class="form-control form-control-sm" type="password" id="mcPass" autocomplete="new-password"></div>
      <div class="col-md"><label class="form-label small mb-0" for="mcUrl">URL WebSocket</label><input class="form-control form-control-sm mc-mono" id="mcUrl" placeholder="wss://broker.exemplo.pt:9001" required></div>
      <div class="col-auto"><button class="btn btn-sm btn-primary" id="mcBtn">Ligar</button></div>
    </div>
    <div class="d-flex flex-wrap gap-3 mt-2 align-items-center">
      <span class="small"><span class="mc-dot" id="mcDot"></span> <span id="mcState">desligado</span></span>
      <label class="small"><input type="checkbox" id="mcDisc" checked> Descobrir todos os tópicos (<code>#</code>)</label>
      <label class="small"><input type="checkbox" id="mcSys"> Incluir <code>$SYS</code> (estatísticas do broker)</label>
    </div>
    <div class="small text-warning-emphasis mt-1" id="mcWarn"></div>
  </form>

  <div class="row g-3">
    <div class="col-lg-5">
      <div class="mc-box">
        <div class="d-flex align-items-center justify-content-between mb-1"><h6 class="mb-0">Tópicos <span class="mc-meta" id="mcCount"></span></h6>
          <button type="button" class="btn btn-sm btn-link p-0" id="mcClearTopics">limpar</button></div>
        <input class="form-control form-control-sm mb-2" id="mcFilter" placeholder="filtrar…">
        <div class="mc-list mc-mono" id="mcTopics"></div>
        <div class="mc-meta mt-1">Aparecem os tópicos com mensagens retidas e os publicados enquanto estás ligado, dentro do que o utilizador pode ler. Clica num para subscrever.</div>
      </div>
    </div>
    <div class="col-lg-7">
      <div class="mc-box mb-3">
        <h6>Em tempo real</h6>
        <form class="input-group input-group-sm mb-2" id="mcSubForm">
          <input class="form-control mc-mono" id="mcSubTopic" placeholder="subscrever tópico, ex: robots/+/estado ou sensores/#">
          <button class="btn btn-outline-primary">Subscrever</button>
        </form>
        <div class="d-flex flex-wrap gap-1 mb-2" id="mcSubs"></div>
        <div class="mc-stream mc-mono" id="mcStream"></div>
        <div class="d-flex gap-3 mt-1">
          <button type="button" class="btn btn-sm btn-link p-0" id="mcPause">pausar</button>
          <button type="button" class="btn btn-sm btn-link p-0" id="mcClear">limpar mensagens</button>
        </div>
      </div>
      <form class="mc-box" id="mcPub">
        <h6>Publicar</h6>
        <input class="form-control form-control-sm mc-mono mb-2" id="mcPubTopic" placeholder="tópico" list="mcTopicList" required>
        <datalist id="mcTopicList"></datalist>
        <textarea class="form-control form-control-sm mc-mono mb-2" id="mcPubMsg" rows="3" placeholder='mensagem, ex: {"cmd":"start"}'></textarea>
        <div class="d-flex flex-wrap gap-3 align-items-center">
          <label class="small">QoS <select class="form-select form-select-sm d-inline-block w-auto" id="mcQos"><option>0</option><option selected>1</option><option>2</option></select></label>
          <label class="small" title="O broker guarda a última mensagem e entrega-a a quem subscrever depois"><input type="checkbox" id="mcRetain"> Retida</label>
          <button class="btn btn-sm btn-primary ms-auto" id="mcPubBtn" disabled><i class="bi bi-send"></i> Publicar</button>
        </div>
        <div class="small mt-1" id="mcPubOut"></div>
      </form>
    </div>
  </div>
</div>

<script>
(function () {
  const API = 'api/broker.php';
  const MAX_TOPICS = 5000, MAX_MSGS = 300, MAX_TEXT = 20000;
  const $ = id => document.getElementById(id);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const store = (k, v) => { try { if (v === undefined) return JSON.parse(localStorage.getItem('mqttc.' + k)); localStorage.setItem('mqttc.' + k, JSON.stringify(v)); } catch (e) { return null; } };

  let SERVERS = [], DATA = null, client = null, paused = false;
  let topics = new Map(), watched = [], active = new Set(), queue = [], dirty = true, dropped = 0;

  async function api(action, body, params) {
    const q = new URLSearchParams(Object.assign({action}, params || {}));
    const opt = body ? {method:'POST', headers:{'Content-Type':'application/json','X-PK-Broker':'1'}, body: JSON.stringify(body)} : {};
    opt.credentials = 'same-origin';
    const r = await fetch(API + '?' + q, opt);
    let j = {}; try { j = await r.json(); } catch (e) {}
    if (!r.ok) throw new Error(j.error || ('HTTP ' + r.status));
    return j;
  }
  function state(cls, text) { $('mcDot').className = 'mc-dot ' + cls; $('mcState').textContent = text; }

  // ── Escolha do broker e do utilizador ─────────────────────────
  // Endereços WebSocket possíveis, pela configuração do servidor no PK (os cifrados primeiro)
  function wsUrls(s) {
    const m = s.mqtt, c = s.cert || {};
    const host = (m.acme_domains || '').split(' ')[0] || (c.san || []).find(n => !n.includes('*')) ||
      (c.cn && !c.cn.includes('*') ? c.cn : '') || s.hostname || s.last_ip || '';
    if (!host) return [];
    const urls = [];
    if (m.wss_port) urls.push(`wss://${host}:${m.wss_port}`);
    if (m.ws_enabled) urls.push(`${m.ws_tls ? 'wss' : 'ws'}://${host}:${m.ws_port}`);
    return urls;
  }
  function checkUrl() {
    const url = $('mcUrl').value.trim();
    let w = '';
    if (location.protocol === 'https:' && url.startsWith('ws://'))
      w = 'O PK está em https e o browser bloqueia ws://. Activa WebSockets com TLS (wss) no separador MQTT & WebRTC → MQTT e aplica a configuração.';
    else if (DATA && !wsUrls(DATA.server).length) w = 'Este broker não tem WebSockets configurado ou ainda não tem endereço conhecido. Escreve o URL à mão.';
    else if (DATA && DATA.server.dirty) w = 'Este broker tem alterações por aplicar: utilizadores e acessos podem ainda não estar no servidor.';
    $('mcWarn').textContent = w;
  }
  async function loadServers() {
    try { SERVERS = (await api('servers')).servers; }
    catch (e) { state('bad', e.message); return; }
    $('mcServer').innerHTML = SERVERS.length ? SERVERS.map(s => `<option value="${s.id}">${esc(s.name)}${s.paired && !s.online ? ' (offline)' : ''}</option>`).join('') : '<option value="">— sem servidores —</option>';
    const last = store('server');
    if (SERVERS.some(s => s.id === last)) $('mcServer').value = last;
    await loadServer();
  }
  async function loadServer() {
    disconnect();
    DATA = null; topics = new Map(); queue = []; dirty = true; $('mcStream').innerHTML = '';
    const id = +$('mcServer').value;
    watched = store('subs.' + id) || [];
    renderSubs();
    $('mcUser').innerHTML = ''; $('mcUrl').value = '';
    if (!id) return;
    store('server', id);
    try {
      const d = await api('server', null, {id});
      if (+$('mcServer').value !== id) return;
      DATA = d;
    } catch (e) { state('bad', e.message); return; }
    const users = DATA.users.filter(u => +u.enabled && u.services.includes('mqtt'));
    $('mcUser').innerHTML = users.map(u => `<option value="${u.id}">${esc(u.username)}${+u.is_admin ? ' (admin)' : ''}</option>`).join('') +
      (DATA.server.mqtt.allow_anonymous ? '<option value="0">— anónimo —</option>' : '') || '<option value="">— sem utilizadores MQTT —</option>';
    const lastUser = String(store('user.' + id));
    if ([...$('mcUser').options].some(o => o.value === lastUser)) $('mcUser').value = lastUser;
    $('mcUrl').value = store('url.' + id) || wsUrls(DATA.server)[0] || '';
    userChanged(); checkUrl();
  }
  const selectedUser = () => DATA && DATA.users.find(u => +u.id === +$('mcUser').value);
  function userChanged() {
    const u = selectedUser();
    $('mcPass').value = '';
    $('mcPassCol').classList.toggle('d-none', !u || !!u.can_view_pass);
  }

  // ── Ligação ───────────────────────────────────────────────────
  function disconnect() {
    if (client) { const c = client; client = null; c.end(true); }
    active = new Set();
    state('', 'desligado'); $('mcBtn').textContent = 'Ligar'; $('mcPubBtn').disabled = true;
  }
  async function connect() {
    if (!DATA || $('mcUser').value === '') return;
    const sid = DATA.server.id, url = $('mcUrl').value.trim(), u = selectedUser();
    if (!/^wss?:\/\//.test(url)) return state('bad', 'O URL tem de começar por wss:// ou ws://');
    const opts = {clientId: 'pk-web-' + Math.random().toString(36).slice(2, 10), protocolVersion: 5, clean: true, reconnectPeriod: 3000, connectTimeout: 10000, resubscribe: false};
    if (u) {
      opts.username = u.username;
      try { opts.password = u.can_view_pass ? (await api('user_password', {server_id: sid, id: u.id})).password : $('mcPass').value; }
      catch (e) { return state('bad', e.message); }
      if (!DATA || DATA.server.id !== sid) return;
    }
    store('user.' + sid, +$('mcUser').value);
    store('url.' + sid, url === wsUrls(DATA.server)[0] ? '' : url);
    disconnect();
    state('wait', 'a ligar…'); $('mcBtn').textContent = 'Desligar';
    let c;
    try { c = client = mqtt.connect(url, opts); }
    catch (e) { disconnect(); return state('bad', e.message); }
    let error = '';
    c.on('connect', () => {
      if (c !== client) return;
      error = ''; active = new Set();
      state('on', 'ligado como ' + (u ? u.username : 'anónimo')); $('mcPubBtn').disabled = false;
      syncSubs();
    });
    c.on('message', (topic, payload, packet) => { if (c === client) onMessage(topic, payload, packet); });
    c.on('error', e => { if (c === client) { error = e.message; state('bad', error); } });
    c.on('close', () => {
      if (c !== client) return;
      $('mcPubBtn').disabled = true;
      state(error ? 'bad' : 'wait', (error || 'sem ligação') + ' — a tentar de novo…');
    });
  }

  // Subscrições no broker: com a descoberta ligada "#" já traz tudo (subscrever também o tópico duplicava mensagens)
  function syncSubs() {
    if (!client || !client.connected) return;
    const disc = $('mcDisc').checked;
    const want = new Set(disc ? ['#', ...watched.filter(f => f.startsWith('$'))] : watched);
    if ($('mcSys').checked) { want.add('$SYS/#'); [...want].forEach(f => { if (f.startsWith('$SYS/') && f !== '$SYS/#') want.delete(f); }); }
    [...active].filter(f => !want.has(f)).forEach(f => { active.delete(f); client.unsubscribe(f); });
    [...want].filter(f => !active.has(f)).forEach(f => {
      active.add(f);
      client.subscribe(f, {qos: 0}, (err, granted) => {
        if (err || (granted || []).some(g => g.qos >= 128)) note(`O broker recusou a subscrição de ${f}${err ? ': ' + err.message : ''}`);
      });
    });
  }

  // ── Mensagens ─────────────────────────────────────────────────
  function matches(filter, topic) {
    if (topic.startsWith('$') && (filter[0] === '#' || filter[0] === '+')) return false;
    const f = filter.split('/'), t = topic.split('/');
    for (let i = 0; i < f.length; i++) {
      if (f[i] === '#') return true;
      if (i >= t.length || (f[i] !== '+' && f[i] !== t[i])) return false;
    }
    return f.length === t.length;
  }
  function decode(payload) {
    try { return new TextDecoder('utf-8', {fatal: true}).decode(payload.subarray(0, MAX_TEXT)) + (payload.length > MAX_TEXT ? ' …' : ''); }
    catch (e) {
      if (payload.length > MAX_TEXT) return new TextDecoder().decode(payload.subarray(0, MAX_TEXT)) + ' …';
      return `[binário, ${payload.length} bytes] ` + Array.from(payload.subarray(0, 64), b => b.toString(16).padStart(2, '0')).join(' ');
    }
  }
  function onMessage(topic, payload, packet) {
    let t = topics.get(topic);
    if (!t) {
      if (topics.size >= MAX_TOPICS) { dropped++; return; }
      topics.set(topic, t = {n: 0});
    }
    t.n++; t.text = decode(payload); t.at = new Date(); t.retain = !!packet.retain;
    dirty = true;
    if (!paused && watched.some(f => matches(f, topic))) push(topic, t);
  }
  function push(topic, t) {
    queue.push({topic, text: t.text, at: t.at, retain: t.retain});
    if (queue.length > MAX_MSGS) queue.shift();
  }
  function note(text) { queue.push({topic: '⚠', text, at: new Date()}); }
  function pretty(s) {
    if (s[0] !== '{' && s[0] !== '[') return s;
    try { return JSON.stringify(JSON.parse(s), null, 2); } catch (e) { return s; }
  }

  // ── Desenho (em lotes, para aguentar muitas mensagens por segundo) ──
  function renderTopics() {
    const q = $('mcFilter').value.trim().toLowerCase();
    const all = [...topics.keys()].sort(), shown = q ? all.filter(k => k.toLowerCase().includes(q)) : all;
    $('mcCount').textContent = `${topics.size}${dropped ? ' (limite atingido)' : ''}`;
    $('mcTopics').innerHTML = shown.slice(0, 1000).map(k => {
      const t = topics.get(k), on = watched.some(f => matches(f, k));
      return `<div class="mc-row ${on ? 'on' : ''}" data-topic="${esc(k)}" title="${on ? 'Subscrito' : 'Subscrever'}">
        <i class="bi ${on ? 'bi-bookmark-fill text-primary' : 'bi-bookmark'}"></i>
        <div class="flex-grow-1" style="min-width:0"><div class="t">${esc(k)}</div><div class="v">${esc(t.text.slice(0, 200))}</div></div>
        <div class="text-end mc-meta">${t.n}${t.retain ? ' <span class="badge bg-light text-dark border">ret.</span>' : ''}<div>${t.at.toLocaleTimeString('pt-PT')}</div></div></div>`;
    }).join('') + (shown.length > 1000 ? `<div class="p-2 mc-meta">Mais ${shown.length - 1000} tópicos: usa o filtro.</div>` : '') ||
      `<div class="p-3 mc-meta">${client ? 'À espera de mensagens…' : 'Liga a um broker para ver os tópicos.'}</div>`;
    $('mcTopicList').innerHTML = all.slice(0, 500).map(k => `<option value="${esc(k)}">`).join('');
  }
  function flush() {
    if (queue.length) {
      const box = $('mcStream'), atEnd = box.scrollHeight - box.scrollTop - box.clientHeight < 30;
      box.insertAdjacentHTML('beforeend', queue.map(m => `<div class="mc-msg"><div class="h">${esc(m.topic)} <span>${m.at.toLocaleTimeString('pt-PT')}${m.retain ? ' · retida' : ''}</span></div><pre>${esc(pretty(m.text))}</pre></div>`).join(''));
      queue = [];
      while (box.children.length > MAX_MSGS) box.firstChild.remove();
      if (atEnd) box.scrollTop = box.scrollHeight;
    }
    if (dirty) { dirty = false; renderTopics(); }
  }

  // ── Subscrições escolhidas ────────────────────────────────────
  function renderSubs() {
    $('mcSubs').innerHTML = watched.map(f => `<span class="badge bg-primary mc-mono">${esc(f)} <a href="#" class="text-white ms-1" data-unsub="${esc(f)}" title="Deixar de subscrever">×</a></span>`).join('')
      || '<span class="mc-meta">Nada subscrito. Clica num tópico da lista ou escreve um acima.</span>';
  }
  function setWatched(list) {
    watched = list; dirty = true;
    if (DATA) store('subs.' + DATA.server.id, watched);
    renderSubs(); syncSubs();
  }
  function subscribe(filter) {
    if (watched.includes(filter)) return;
    topics.forEach((t, k) => { if (matches(filter, k) && !paused) push(k, t); });   // mostra já o último valor conhecido
    setWatched([...watched, filter]);
  }

  // ── Eventos ───────────────────────────────────────────────────
  $('mcServer').onchange = loadServer;
  $('mcUser').onchange = () => { disconnect(); userChanged(); };
  $('mcUrl').oninput = checkUrl;
  $('mcConn').onsubmit = e => { e.preventDefault(); if (client) disconnect(); else connect(); };
  $('mcDisc').onchange = $('mcSys').onchange = syncSubs;
  $('mcFilter').oninput = renderTopics;
  $('mcClearTopics').onclick = () => { topics = new Map(); dropped = 0; renderTopics(); };
  $('mcTopics').onclick = e => {
    const row = e.target.closest('[data-topic]'); if (!row) return;
    const k = row.dataset.topic;
    $('mcPubTopic').value = k.startsWith('$') ? '' : k;
    if (watched.includes(k)) setWatched(watched.filter(f => f !== k)); else subscribe(k);
  };
  $('mcSubs').onclick = e => {
    const a = e.target.closest('[data-unsub]'); if (!a) return;
    e.preventDefault(); setWatched(watched.filter(f => f !== a.dataset.unsub));
  };
  $('mcSubForm').onsubmit = e => {
    e.preventDefault();
    const f = $('mcSubTopic').value.trim(), levels = f.split('/');
    if (!f) return;
    if (levels.some((l, i) => (l.includes('+') && l !== '+') || (l.includes('#') && (l !== '#' || i !== levels.length - 1))))
      return alert('Filtro inválido: "+" ocupa um nível inteiro e "#" só pode ser o último nível.');
    subscribe(f); $('mcSubTopic').value = '';
  };
  $('mcPause').onclick = () => { paused = !paused; $('mcPause').textContent = paused ? 'retomar' : 'pausar'; };
  $('mcClear').onclick = () => { queue = []; $('mcStream').innerHTML = ''; };
  $('mcPub').onsubmit = e => {
    e.preventDefault();
    const topic = $('mcPubTopic').value, qos = +$('mcQos').value, out = $('mcPubOut');
    const say = (cls, text) => { out.className = 'small mt-1 ' + cls; out.textContent = text; };
    if (!client || !client.connected) return say('text-danger', 'Não estás ligado.');
    if (/[+#]/.test(topic)) return say('text-danger', 'Não se pode publicar num tópico com + ou #.');
    if ($('mcRetain').checked && !$('mcPubMsg').value && !confirm(`Publicar uma mensagem retida vazia apaga a mensagem retida de ${topic}. Continuar?`)) return;
    say('text-muted', 'a publicar…');
    client.publish(topic, $('mcPubMsg').value, {qos, retain: $('mcRetain').checked}, err => {
      if (err) say('text-danger', 'Recusado: ' + err.message);
      else say('text-success', `${qos ? 'Confirmado pelo broker' : 'Enviado (QoS 0 não confirma)'} em ${topic} às ${new Date().toLocaleTimeString('pt-PT')}`);
    });
  };

  setInterval(flush, 300);
  loadServers();
})();
</script>
