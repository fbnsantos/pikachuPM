<?php
// tabs/remote_shell.php — Shell remota para PCs Linux (Infraestrutura → Shell remota).
// Toda a lógica está em api/shell.php; o agente Python em assets/shell/pk_shell_agent.py.
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/xterm@5.3.0/css/xterm.css">
<style>
.rs-wrap { max-width: 1400px; }
.rs-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(300px, 1fr)); gap:12px; }
.rs-card { border:1px solid #dee2e6; border-radius:10px; padding:14px; background:#fff; display:flex; flex-direction:column; gap:6px; }
.rs-card h6 { margin:0; font-weight:600; display:flex; align-items:center; gap:8px; }
.rs-dot { width:10px; height:10px; border-radius:50%; display:inline-block; flex:none; }
.rs-dot.on { background:#198754; box-shadow:0 0 0 3px rgba(25,135,84,.2); }
.rs-dot.off { background:#adb5bd; }
.rs-dot.wait { background:#ffc107; }
.rs-meta { color:#6c757d; font-size:.85em; }
.rs-notes { font-size:.88em; white-space:pre-wrap; background:#f8f9fa; border-radius:6px; padding:6px 8px; max-height:90px; overflow:hidden; }
.rs-card .rs-actions { margin-top:auto; display:flex; gap:6px; flex-wrap:wrap; }
.rs-empty { padding:40px; text-align:center; color:#6c757d; border:1px dashed #ced4da; border-radius:10px; }
.rs-cmd { display:flex; gap:6px; align-items:stretch; }
.rs-cmd code { flex:1; display:block; background:#1e1e1e; color:#d4d4d4; padding:8px 10px; border-radius:6px; font-size:.82em; word-break:break-all; white-space:pre-wrap; }
.rs-steps li { margin-bottom:10px; }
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
</style>

<div class="rs-wrap">
  <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
    <div>
      <h4 class="mb-0"><i class="bi bi-terminal"></i> Shell remota</h4>
      <div class="rs-meta">Acesso à shell de computadores Linux a partir do PK, através de um agente Python que se liga ao PK (não precisa de abrir portas).</div>
    </div>
    <button class="btn btn-primary" id="rsNewBtn"><i class="bi bi-link-45deg"></i> Novo emparelhamento</button>
  </div>
  <div class="alert alert-warning py-2 small">
    <i class="bi bi-shield-exclamation"></i>
    Quem abre a shell tem os mesmos poderes que o utilizador que corre o agente nesse PC — instala-o com um utilizador normal, não root.
    Por omissão cada computador é <strong>partilhado</strong>: todos os utilizadores do PK podem abrir a shell (com a conta Linux do agente) e cada sessão fica registada com o nome de quem a abriu. O dono pode torná-lo privado; os administradores podem revogar o acesso.
  </div>
  <div id="rsList"><div class="rs-meta">A carregar…</div></div>
</div>

<!-- Modal: novo emparelhamento -->
<div class="modal fade" id="rsNewModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content" id="rsNewForm">
      <div class="modal-header"><h5 class="modal-title">Novo emparelhamento</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <label class="form-label small mb-0">Nome do computador *</label>
        <input class="form-control mb-2" name="name" required maxlength="120" placeholder="ex: Jetson do laboratório, PC do robô AgRob">
        <label class="form-label small mb-0">Notas</label>
        <textarea class="form-control mb-2" name="notes" rows="4" placeholder="Onde está, para que serve, IP local, utilizador, cuidados…"></textarea>
        <label class="form-label small mb-0">Utilizador Linux do serviço (opcional)</label>
        <input class="form-control" name="run_as" maxlength="32" pattern="[a-z_][a-z0-9_.\-]*" placeholder="ex: robot — vazio = quem corre o instalador" autocapitalize="off" spellcheck="false">
        <div class="form-text">Se definires, o instalador cria um serviço de sistema (com <code>sudo</code>) que corre como esse utilizador — as shells abertas no PK são dele.</div>
        <div class="form-check form-switch mt-2">
          <input class="form-check-input" type="checkbox" name="shared" id="rsNewShared" checked>
          <label class="form-check-label small" for="rsNewShared">Partilhado: todos os utilizadores do PK podem abrir a shell</label>
        </div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary">Criar e gerar instalador</button></div>
    </form>
  </div>
</div>

<!-- Modal: detalhes / emparelhamento -->
<div class="modal fade" id="rsDevModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header"><h5 class="modal-title" id="rsDevTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body" id="rsDevBody"></div>
    </div>
  </div>
</div>

<!-- Terminal -->
<div class="rs-term-wrap" id="rsTermWrap">
  <div class="rs-term-box">
    <div class="rs-term-head">
      <i class="bi bi-terminal"></i>
      <span class="rs-title" id="rsTermTitle"></span>
      <span class="rs-state" id="rsTermState">a ligar…</span>
      <button id="rsTermFull" title="Ecrã inteiro"><i class="bi bi-arrows-fullscreen"></i></button>
      <button id="rsTermClose" title="Fechar sessão"><i class="bi bi-x-lg"></i></button>
    </div>
    <div class="rs-term" id="rsTerm"></div>
  </div>
</div>

<script>
(function () {
  const API = 'api/shell.php';
  const $ = s => document.querySelector(s);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  let DEVICES = [], ME = 0, IS_ADMIN = false, ONLINE_SECS = 45, LATEST = '';

  async function api(action, body, params) {
    const q = new URLSearchParams(Object.assign({action}, params || {}));
    const opt = body ? {method:'POST', headers:{'Content-Type':'application/json','X-PK-Shell':'1'}, body: JSON.stringify(body)} : {};
    opt.credentials = 'same-origin';
    const r = await fetch(API + '?' + q, opt);
    let j = {};
    try { j = await r.json(); } catch (e) {}
    if (!r.ok) throw new Error(j.error || ('HTTP ' + r.status));
    return j;
  }

  function ago(dt) {
    if (!dt) return 'nunca';
    const s = Math.max(0, (Date.now() - new Date(dt.replace(' ', 'T')).getTime()) / 1000);
    if (s < 60) return 'agora';
    if (s < 3600) return Math.round(s / 60) + ' min';
    if (s < 86400) return Math.round(s / 3600) + ' h';
    return Math.round(s / 86400) + ' dias';
  }
  function stateOf(d) {
    if (!d.paired) return ['wait', 'À espera de emparelhamento'];
    return d.online ? ['on', 'Online'] : ['off', 'Offline · visto há ' + ago(d.last_seen)];
  }

  async function load() {
    try {
      const j = await api('devices');
      DEVICES = j.devices; ME = j.me; IS_ADMIN = j.is_admin; ONLINE_SECS = j.online_secs; LATEST = j.latest_version;
      render();
    } catch (e) {
      $('#rsList').innerHTML = '<div class="alert alert-danger">' + esc(e.message) + '</div>';
    }
  }

  function render() {
    if (!DEVICES.length) {
      $('#rsList').innerHTML = '<div class="rs-empty">Ainda não há computadores emparelhados.<br><button class="btn btn-outline-primary btn-sm mt-2" data-act="new">Criar o primeiro emparelhamento</button></div>';
      return;
    }
    $('#rsList').innerHTML = '<div class="rs-grid">' + DEVICES.map(d => {
      const [cls, txt] = stateOf(d);
      return `<div class="rs-card">
        <h6><span class="rs-dot ${cls}" title="${esc(txt)}"></span>${esc(d.name)}</h6>
        <div class="rs-meta">${esc(txt)}${d.active_sessions ? ` · <strong>${d.active_sessions} sessão(ões) aberta(s)</strong>` : ''}</div>
        ${d.paired ? `<div class="rs-meta"><i class="bi bi-pc-display"></i> ${esc(d.agent_user || '')}@${esc(d.hostname || '?')} · ${esc(d.os || '')}</div>` : ''}
        ${d.paired ? `<div class="rs-meta">${d.shared ? '<i class="bi bi-people"></i> Partilhado com todos' : '<i class="bi bi-lock"></i> Privado'}${!d.mine ? ' · dono: ' + esc(d.owner) : ''}</div>` : (!d.mine ? `<div class="rs-meta"><i class="bi bi-person"></i> ${esc(d.owner)}</div>` : '')}
        ${updBadge(d)}
        ${d.notes ? `<div class="rs-notes">${esc(d.notes)}</div>` : ''}
        <div class="rs-actions">
          ${d.can_shell ? `<button class="btn btn-sm btn-dark" data-act="shell" data-id="${d.id}" ${d.online ? '' : 'disabled'}><i class="bi bi-terminal"></i> Abrir shell</button>` : ''}
          <button class="btn btn-sm btn-outline-secondary" data-act="details" data-id="${d.id}">${d.paired ? '<i class="bi bi-info-circle"></i> Detalhes e notas' : '<i class="bi bi-download"></i> Instalador e notas'}</button>
        </div>
      </div>`;
    }).join('') + '</div>';
  }

  function updBadge(d) {
    if (!d.paired) return '';
    if (d.update_requested) return `<div><span class="badge bg-info text-dark"><i class="bi bi-arrow-repeat"></i> Atualização pedida (v${esc(LATEST)})</span></div>`;
    if (d.outdated) return `<div><span class="badge bg-warning text-dark" title="Agente v${esc(d.agent_version)}"><i class="bi bi-arrow-up-circle"></i> Atualização disponível: v${esc(d.agent_version)} → v${esc(LATEST)}</span></div>`;
    return '';
  }

  // ── Emparelhamento / detalhes ─────────────────────────────────
  function cmdBlock(label, cmd) {
    return `<div class="small fw-semibold mt-2">${label}</div>
      <div class="rs-cmd"><code>${esc(cmd)}</code><button class="btn btn-sm btn-outline-secondary" data-copy="${esc(cmd)}" title="Copiar"><i class="bi bi-clipboard"></i></button></div>`;
  }
  function pairingHtml(d) {
    if (!d.installer_url) return '';
    return `<div class="border rounded p-3 mb-3 bg-light">
      <h6><i class="bi bi-link-45deg"></i> Emparelhar este computador</h6>
      <ol class="rs-steps small mb-1">
        <li>No computador Linux, descarrega o instalador Python (inclui um código de uso único, válido até <strong>${esc(d.pair_expires)}</strong>):<br>
          <a class="btn btn-sm btn-primary mt-1" href="${esc(d.installer_url)}" download="pk_shell_agent.py"><i class="bi bi-download"></i> pk_shell_agent.py</a></li>
        <li>Ou num terminal desse computador${d.run_as ? ` (com um utilizador que tenha <code>sudo</code>; o serviço vai correr como <strong>${esc(d.run_as)}</strong>)` : ', com o utilizador que queres usar'}:
          ${cmdBlock('Instalar como serviço (arranca sempre com o PC — recomendado)', d.cmd_install)}
          ${d.run_as ? `<div class="rs-meta">Se o utilizador ainda não existir, acrescenta <code>--create-user</code>.</div>` : `<div class="rs-meta">Para correr como outro utilizador: <code>sudo python3 pk_shell_agent.py --install --user NOME</code> (ou define o utilizador no campo abaixo).</div>`}
          ${cmdBlock('Só experimentar, em primeiro plano (Ctrl+C para parar)', d.cmd_run)}</li>
        <li>Quando o agente ligar, o estado passa a <span class="rs-dot on"></span> Online e aparece o botão <strong>Abrir shell</strong>.</li>
      </ol>
      <div class="rs-meta">Requisitos: Linux ou macOS com Python 3.6+ (sem pacotes extra). O agente só faz pedidos HTTPS ao PK; não abre portas.
      Para remover: <code>python3 ~/.local/share/pk-shell/pk_shell_agent.py --uninstall</code></div>
    </div>`;
  }
  async function openDetails(id) {
    const d = DEVICES.find(x => x.id == id);
    if (!d) return;
    $('#rsDevTitle').textContent = d.name;
    const [cls, txt] = stateOf(d);
    const canEdit = d.mine;
    $('#rsDevBody').innerHTML = `
      ${pairingHtml(d)}
      <div class="row g-2 mb-3">
        <div class="col-sm-6"><div class="rs-meta">Estado</div><div><span class="rs-dot ${cls}"></span> ${esc(txt)}</div></div>
        ${d.paired ? `<div class="col-sm-6"><div class="rs-meta">Máquina</div><div>${esc(d.agent_user || '')}@${esc(d.hostname || '?')}</div></div>
        <div class="col-sm-6"><div class="rs-meta">Sistema</div><div>${esc(d.os || '—')}</div></div>
        <div class="col-sm-6"><div class="rs-meta">Último IP · agente</div><div>${esc(d.last_ip || '—')} · v${esc(d.agent_version || '?')}
          ${d.outdated ? `<span class="badge bg-warning text-dark">v${esc(LATEST)} disponível</span>` : (d.agent_version === LATEST ? '<span class="badge bg-light text-success border">actual</span>' : '')}</div></div>
        ${d.agent_stats ? `<div class="col-12"><div class="rs-meta">Tráfego do agente (v1.2+, ${esc(d.agent_stats.at || '')})</div>
          <div class="small">${esc(d.agent_stats.state || '')} · ${Number(d.agent_stats.req_per_h || 0)} pedidos/h ·
            ${Number(d.agent_stats.connects || 0)} ligações · ${Number(d.agent_stats.dns || 0)} DNS · CPU ${Number(d.agent_stats.cpu_pct || 0)}% ·
            ${Number(d.agent_stats.threads || 0)} threads · ${Number(d.agent_stats.errors || 0)} erros</div></div>` : ''}
        ${d.can_manage ? `<div class="col-12">
          <div class="rs-meta">Actualização remota do agente</div>
          <div class="d-flex flex-wrap align-items-center gap-2">
            ${d.update_requested
              ? `<span class="small">⏳ Pedida — aplica-se no próximo contacto do agente${d.active_sessions ? ', depois de fechadas as shells abertas' : ''}.</span>
                 <button class="btn btn-sm btn-link p-0" data-act="update-cancel" data-id="${d.id}">cancelar</button>`
              : `<button class="btn btn-sm ${d.outdated ? 'btn-warning' : 'btn-outline-secondary'}" data-act="update" data-id="${d.id}"><i class="bi bi-arrow-up-circle"></i> ${d.outdated ? 'Atualizar agente para v' + esc(LATEST) : 'Reinstalar v' + esc(LATEST)}</button>`}
            ${d.update_msg ? `<span class="small rs-meta">${esc(d.update_msg)}</span>` : ''}
          </div>
        </div>` : ''}
        <div class="col-sm-6"><div class="rs-meta">Emparelhado em</div><div>${esc(d.paired_at || '')}</div></div>` : ''}
        ${!d.mine ? `<div class="col-sm-6"><div class="rs-meta">Dono</div><div>${esc(d.owner)}</div></div>` : ''}
      </div>
      <form id="rsEditForm">
        <label class="form-label small mb-0">Nome</label>
        <input class="form-control mb-2" name="name" value="${esc(d.name)}" maxlength="120" ${canEdit ? '' : 'disabled'}>
        <label class="form-label small mb-0">Notas</label>
        <textarea class="form-control mb-2" name="notes" rows="6" ${canEdit ? '' : 'disabled'} placeholder="Onde está, para que serve, IP local, cuidados…">${esc(d.notes)}</textarea>
        <label class="form-label small mb-0">Utilizador Linux do serviço</label>
        <input class="form-control" name="run_as" value="${esc(d.run_as)}" maxlength="32" ${canEdit ? '' : 'disabled'} placeholder="vazio = quem corre o instalador" autocapitalize="off" spellcheck="false">
        <div class="form-text">${d.paired ? 'Só afecta instalações novas (re-emparelhar). Agora corre como <strong>' + esc(d.agent_user || '?') + '</strong>.' : 'Muda os comandos do instalador acima depois de guardar.'}</div>
        <div class="form-check form-switch mt-2">
          <input class="form-check-input" type="checkbox" name="shared" id="rsShared" ${d.shared ? 'checked' : ''} ${canEdit ? '' : 'disabled'}>
          <label class="form-check-label small" for="rsShared">Partilhado: todos os utilizadores do PK podem abrir a shell</label>
        </div>
        ${canEdit ? '<button class="btn btn-primary btn-sm mt-2">Guardar</button> <span class="small text-success d-none" id="rsSaved">Guardado</span>' : ''}
      </form>
      <hr>
      <div class="d-flex flex-wrap gap-2">
        ${d.can_shell ? `<button class="btn btn-sm btn-dark" data-act="shell" data-id="${d.id}" ${d.online ? '' : 'disabled'}><i class="bi bi-terminal"></i> Abrir shell</button>` : ''}
        ${d.mine ? `<button class="btn btn-sm btn-outline-primary" data-act="repair" data-id="${d.id}"><i class="bi bi-arrow-repeat"></i> ${d.paired ? 'Re-emparelhar (novo instalador)' : 'Gerar novo código'}</button>` : ''}
        ${d.paired && d.can_manage ? `<button class="btn btn-sm btn-outline-warning" data-act="revoke" data-id="${d.id}"><i class="bi bi-slash-circle"></i> Revogar acesso</button>` : ''}
        ${d.can_manage ? `<button class="btn btn-sm btn-outline-danger" data-act="delete" data-id="${d.id}"><i class="bi bi-trash"></i> Apagar</button>` : ''}
      </div>
      <div class="mt-3"><div class="rs-meta mb-1">Sessões recentes</div><div id="rsHist" class="small rs-meta">…</div></div>`;
    bootstrap.Modal.getOrCreateInstance($('#rsDevModal')).show();
    const f = $('#rsEditForm');
    f.addEventListener('submit', async ev => {
      ev.preventDefault();
      try {
        const userChanged = f.run_as.value.trim() !== (d.run_as || '');
        await api('update', {id: d.id, name: f.name.value, notes: f.notes.value, run_as: f.run_as.value, shared: f.shared.checked});
        $('#rsSaved').classList.remove('d-none');
        setTimeout(() => $('#rsSaved')?.classList.add('d-none'), 2000);
        $('#rsDevTitle').textContent = f.name.value;
        await load();
        if (userChanged && !d.paired) openDetails(d.id);  // actualizar comandos do instalador
      } catch (e) { alert(e.message); }
    });
    try {
      const h = await api('history', null, {device_id: d.id});
      $('#rsHist').innerHTML = h.sessions.length ? '<table class="table table-sm mb-0"><tbody>' + h.sessions.map(s =>
        `<tr><td>${esc(s.created_at)}</td><td>${esc(s.user)}</td><td>${esc(s.status)}</td><td>${esc(s.exit_info || '')}</td></tr>`).join('') + '</tbody></table>' : 'Nenhuma.';
    } catch (e) { $('#rsHist').textContent = e.message; }
  }

  // ── Terminal ─────────────────────────────────────────────────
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

  async function openShell(id) {
    const d = DEVICES.find(x => x.id == id);
    if (!d) return;
    if (T) { if (!confirm('Já tens uma shell aberta. Fechá-la e abrir esta?')) return; await closeShell(); }
    bootstrap.Modal.getInstance($('#rsDevModal'))?.hide();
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
          load();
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
    load();
  }

  $('#rsTermClose').addEventListener('click', () => {
    if (T && T.alive && !confirm('Fechar a sessão? Os processos lançados nesta shell são terminados.')) return;
    closeShell();
  });
  $('#rsTermFull').addEventListener('click', () => {
    const box = document.querySelector('.rs-term-box');
    if (document.fullscreenElement) document.exitFullscreen(); else box.requestFullscreen?.();
  });

  // ── Eventos ──────────────────────────────────────────────────
  document.addEventListener('click', async ev => {
    const cp = ev.target.closest('[data-copy]');
    if (cp) {
      navigator.clipboard?.writeText(cp.dataset.copy).then(() => { cp.innerHTML = '<i class="bi bi-check2"></i>'; setTimeout(() => cp.innerHTML = '<i class="bi bi-clipboard"></i>', 1500); });
      return;
    }
    const b = ev.target.closest('[data-act]');
    if (!b || !b.closest('.rs-wrap, #rsDevModal')) return;
    const id = +b.dataset.id;
    try {
      switch (b.dataset.act) {
        case 'new': $('#rsNewBtn').click(); break;
        case 'details': openDetails(id); break;
        case 'shell': openShell(id); break;
        case 'repair':
          if (!confirm('Gerar um novo instalador? Se o computador já estiver ligado, o token actual deixa de funcionar e as sessões abertas fecham.')) return;
          await api('repair', {id}); await load(); openDetails(id); break;
        case 'update':
        case 'update-cancel':
          await api('update_agent', {id, cancel: b.dataset.act === 'update-cancel'}); await load(); openDetails(id); break;
        case 'revoke':
          if (!confirm('Revogar o acesso deste computador? O agente desliga-se e terá de ser emparelhado de novo.')) return;
          await api('revoke', {id}); await load(); openDetails(id); break;
        case 'delete':
          if (!confirm('Apagar este computador e o seu histórico? O agente deixa de conseguir ligar.')) return;
          await api('delete', {id}); bootstrap.Modal.getInstance($('#rsDevModal'))?.hide(); load(); break;
      }
    } catch (e) { alert(e.message); }
  });

  $('#rsNewBtn').addEventListener('click', () => { $('#rsNewForm').reset(); bootstrap.Modal.getOrCreateInstance($('#rsNewModal')).show(); });
  $('#rsNewForm').addEventListener('submit', async ev => {
    ev.preventDefault();
    const f = ev.target;
    try {
      const r = await api('create', {name: f.name.value, notes: f.notes.value, run_as: f.run_as.value, shared: f.shared.checked});
      bootstrap.Modal.getInstance($('#rsNewModal')).hide();
      await load();
      openDetails(r.device.id);
    } catch (e) { alert(e.message); }
  });

  load();
  setInterval(() => { if (!document.hidden && !$('#rsDevModal').classList.contains('show')) load(); }, 15000);
})();
</script>
