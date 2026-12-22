// Terminal da Shell remota (xterm.js + long-poll a api/shell.php). Usado por tabs/remote_shell.php e por AI Image → Servers.
// PKShell.api(acção, corpo, parâmetros) · PKShell.open(dispositivo, aoMudar). Quem pode abrir o quê decide-o sempre api/shell.php.
window.PKShell = window.PKShell || (function () {
  'use strict';
  const API = 'api/shell.php';
  const $ = s => document.querySelector(s);
  let onChange = () => {};

  async function api(action, body, params) {
    const q = new URLSearchParams(Object.assign({action}, params || {}));
    const opt = body ? {method: 'POST', headers: {'Content-Type': 'application/json', 'X-PK-Shell': '1'}, body: JSON.stringify(body)} : {};
    opt.credentials = 'same-origin';
    const r = await fetch(API + '?' + q, opt);
    let j = {};
    try { j = await r.json(); } catch (e) {}
    if (!r.ok) throw new Error(j.error || ('HTTP ' + r.status));
    return j;
  }

  // janela do terminal (criada na primeira utilização)
  const CSS = `
.rs-term-wrap { position:fixed; inset:0; background:rgba(0,0,0,.55); z-index:1060; display:none; padding:24px; }
.rs-term-wrap.show { display:flex; }
.rs-term-box { background:#1e1e1e; border-radius:10px; flex:1; display:flex; flex-direction:column; overflow:hidden; box-shadow:0 10px 40px rgba(0,0,0,.5); }
.rs-term-head { display:flex; align-items:center; gap:10px; padding:6px 10px; background:#2d2d2d; color:#ddd; font-size:.9em; }
.rs-term-head .rs-title { flex:1; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.rs-term-head button { background:none; border:0; color:#ddd; padding:2px 8px; border-radius:4px; }
.rs-term-head button:hover { background:#444; }
.rs-term { flex:1; padding:6px; min-height:0; }
.rs-state { font-size:.8em; padding:1px 8px; border-radius:999px; background:#444; }
.rs-state.ok { background:#1f6f43; }
.rs-state.err { background:#842029; }
@media (max-width: 768px) { .rs-term-wrap { padding:0; } .rs-term-box { border-radius:0; } }
`;
  function build() {
    if ($('#rsTermWrap')) return;
    const l = document.createElement('link'); l.rel = 'stylesheet'; l.href = 'https://cdn.jsdelivr.net/npm/xterm@5.3.0/css/xterm.css'; document.head.appendChild(l);
    const st = document.createElement('style'); st.textContent = CSS; document.head.appendChild(st);
    const w = document.createElement('div'); w.className = 'rs-term-wrap'; w.id = 'rsTermWrap';
    w.innerHTML = `<div class="rs-term-box">
      <div class="rs-term-head">
        <i class="bi bi-terminal"></i>
        <span class="rs-title" id="rsTermTitle"></span>
        <span class="rs-state" id="rsTermState">a ligar…</span>
        <button id="rsTermFull" title="Ecrã inteiro"><i class="bi bi-arrows-fullscreen"></i></button>
        <button id="rsTermClose" title="Fechar sessão"><i class="bi bi-x-lg"></i></button>
      </div>
      <div class="rs-term" id="rsTerm"></div>
    </div>`;
    document.body.appendChild(w);
    $('#rsTermClose').addEventListener('click', () => {
      if (T && T.alive && !confirm('Fechar a sessão? Os processos lançados nesta shell são terminados.')) return;
      closeShell();
    });
    $('#rsTermFull').addEventListener('click', () => {
      const box = document.querySelector('.rs-term-box');
      if (document.fullscreenElement) document.exitFullscreen(); else box.requestFullscreen?.();
    });
  }

  let xtermReady = null;
  function loadXterm() {
    if (window.Terminal && window.FitAddon) return Promise.resolve();
    if (xtermReady) return xtermReady;
    const add = src => new Promise((ok, ko) => { const s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = () => ko(new Error('Falhou a carregar ' + src)); document.head.appendChild(s); });
    xtermReady = add('https://cdn.jsdelivr.net/npm/xterm@5.3.0/lib/xterm.js').then(() => add('https://cdn.jsdelivr.net/npm/xterm-addon-fit@0.8.0/lib/xterm-addon-fit.js'));
    return xtermReady;
  }
  const b64ToBytes = b => Uint8Array.from(atob(b), c => c.charCodeAt(0));
  const bytesToB64 = u => { let s = ''; for (let i = 0; i < u.length; i += 0x8000) s += String.fromCharCode.apply(null, u.subarray(i, i + 0x8000)); return btoa(s); };

  let T = null; // sessão activa
  function setState(txt, cls) { const el = $('#rsTermState'); el.textContent = txt; el.className = 'rs-state ' + (cls || ''); }

  // d: {id, name, agent_user, hostname} de api/shell.php?action=devices; changed(): chamado quando a sessão acaba ou se fecha
  async function open(d, changed) {
    build();
    if (T) { if (!confirm('Já tens uma shell aberta. Fechá-la e abrir esta?')) return; await closeShell(); }
    onChange = changed || (() => {});
    $('#rsTermTitle').textContent = `${d.name} — ${d.agent_user || ''}@${d.hostname || ''}`;
    $('#rsTermWrap').classList.add('show');
    setState('a ligar…');
    try { await loadXterm(); } catch (e) { setState(e.message, 'err'); return; }
    const term = new Terminal({cursorBlink: true, fontSize: 14, scrollback: 5000,
      fontFamily: 'Menlo, Consolas, "DejaVu Sans Mono", monospace', theme: {background: '#1e1e1e'}});
    const fit = new FitAddon.FitAddon();
    term.loadAddon(fit);
    $('#rsTerm').innerHTML = '';
    term.open($('#rsTerm'));
    fit.fit();
    const t = T = {term, fit, sid: 0, since: 0, alive: true, inBuf: '', sending: Promise.resolve(), timer: 0};
    term.writeln('\x1b[90mA pedir sessão ao agente…\x1b[0m');
    try {
      const r = await api('open', {device_id: d.id, cols: term.cols, rows: term.rows});
      t.sid = r.session_id;
    } catch (e) {
      term.writeln('\x1b[31m' + e.message + '\x1b[0m'); setState('erro', 'err'); t.alive = false; return;
    }
    const enc = new TextEncoder();
    term.onData(data => {
      if (!t.alive) return;
      t.inBuf += data;
      if (!t.timer) t.timer = setTimeout(() => {
        const chunk = t.inBuf; t.inBuf = ''; t.timer = 0;
        t.sending = t.sending.then(() => api('input', {session_id: t.sid, data: bytesToB64(enc.encode(chunk))})).catch(e => setState(e.message, 'err'));
      }, 15);
    });
    let rz = 0;
    term.onResize(({cols, rows}) => {
      clearTimeout(rz);
      rz = setTimeout(() => t.alive && api('resize', {session_id: t.sid, cols, rows}).catch(() => {}), 250);
    });
    t.ro = new ResizeObserver(() => { try { fit.fit(); } catch (e) {} });
    t.ro.observe($('#rsTerm'));
    term.focus();
    outputLoop(t);
  }

  async function outputLoop(t) {
    let fails = 0, started = false;
    while (t.alive && T === t) {
      try {
        const r = await api('output', null, {session_id: t.sid, since: t.since});
        fails = 0;
        if (r.chunks.length && !started) { started = true; t.term.write('\x1b[2K\r'); }
        for (const c of r.chunks) { t.term.write(b64ToBytes(c.data)); t.since = c.id; }
        if (r.status === 'open' || started) setState('ligado', 'ok');
        if (r.status === 'closed') {
          t.alive = false;
          t.term.writeln('\r\n\x1b[90m[' + (r.exit_info || 'sessão terminada') + ']\x1b[0m');
          setState('terminada');
          onChange();
        }
      } catch (e) {
        fails++;
        setState('sem ligação, a tentar…', 'err');
        await new Promise(r => setTimeout(r, Math.min(1000 * fails, 8000)));
        if (fails > 20) { t.alive = false; setState('ligação perdida', 'err'); }
      }
    }
  }

  async function closeShell() {
    const t = T;
    if (!t) return;
    T = null;
    if (t.alive && t.sid) { t.alive = false; try { await api('close', {session_id: t.sid}); } catch (e) {} }
    t.alive = false;
    t.ro?.disconnect();
    t.term.dispose();
    $('#rsTermWrap').classList.remove('show');
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    onChange();
  }

  return {api, open};
})();
