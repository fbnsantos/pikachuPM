<?php
// tabs/broker.php — Infraestrutura → MQTT & WebRTC. Lógica em api/broker.php, agente em assets/broker/pk_broker_agent.py.
?>
<style>
.bk-wrap { max-width: 1400px; }
.bk-meta { color:#6c757d; font-size:.85em; }
.bk-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(320px, 1fr)); gap:12px; }
.bk-card { border:1px solid #dee2e6; border-radius:10px; padding:14px; background:#fff; display:flex; flex-direction:column; gap:6px; cursor:pointer; }
.bk-card:hover { border-color:#86b7fe; box-shadow:0 2px 8px rgba(13,110,253,.08); }
.bk-card h6 { margin:0; font-weight:600; display:flex; gap:8px; align-items:center; }
.bk-dot { width:10px; height:10px; border-radius:50%; display:inline-block; flex:none; }
.bk-dot.on { background:#198754; box-shadow:0 0 0 3px rgba(25,135,84,.2); } .bk-dot.off { background:#adb5bd; } .bk-dot.wait { background:#ffc107; } .bk-dot.bad { background:#dc3545; }
.bk-svc { display:inline-flex; align-items:center; gap:4px; font-size:.8em; padding:1px 8px; border-radius:999px; background:#f1f3f5; margin:0 4px 4px 0; }
.bk-empty { padding:40px; text-align:center; color:#6c757d; border:1px dashed #ced4da; border-radius:10px; }
.bk-head { display:flex; flex-wrap:wrap; align-items:center; gap:10px; margin-bottom:10px; }
.bk-head h4 { margin:0; }
.bk-apply { margin-left:auto; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.bk-pane { display:none; } .bk-pane.active { display:block; }
.bk-table td, .bk-table th { vertical-align:middle; font-size:.9em; }
.bk-code { background:#1e1e1e; color:#d4d4d4; padding:10px; border-radius:6px; font-size:.8em; max-height:420px; overflow:auto; white-space:pre-wrap; word-break:break-all; }
.bk-cmd { display:flex; gap:6px; } .bk-cmd code { flex:1; display:block; background:#1e1e1e; color:#d4d4d4; padding:8px 10px; border-radius:6px; font-size:.82em; word-break:break-all; white-space:pre-wrap; }
.bk-topic { font-family: Menlo, Consolas, monospace; font-size:.88em; }
.bk-tree li { list-style:none; } .bk-tree ul { padding-left:18px; border-left:1px dashed #ced4da; margin-left:6px; }
.bk-tree .bk-node { display:flex; gap:8px; align-items:center; padding:2px 0; }
.bk-tree .bk-node:hover .bk-node-act { visibility:visible; } .bk-node-act { visibility:hidden; }
.bk-form .form-label { font-size:.82em; margin-bottom:0; }
.bk-badge-dirty { background:#fff3cd; color:#664d03; border:1px solid #ffe69c; }
.bk-bar { height:8px; border-radius:4px; background:#e9ecef; overflow:hidden; min-width:120px; }
.bk-bar > div { height:100%; background:#198754; } .bk-bar > div.warn { background:#ffc107; } .bk-bar > div.bad { background:#dc3545; }
.bk-certbox { border:1px solid #dee2e6; border-radius:8px; padding:10px 12px; background:#f8f9fa; }
</style>

<div class="bk-wrap" id="bkApp"><div class="bk-meta">A carregar…</div></div>

<!-- modal genérico -->
<div class="modal fade" id="bkModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <form class="modal-content bk-form" id="bkModalForm" autocomplete="off">
      <div class="modal-header"><h5 class="modal-title" id="bkModalTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body" id="bkModalBody"></div>
      <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="bkModalOk">Guardar</button></div>
    </form>
  </div>
</div>

<script>
(function () {
  const API = 'api/broker.php';
  const $ = (s, r = document) => r.querySelector(s);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const app = $('#bkApp');
  let LIST = [], LATEST = '', D = null, TAB = 'estado', pollT = 0;

  async function api(action, body, params) {
    const q = new URLSearchParams(Object.assign({action}, params || {}));
    const opt = body ? {method:'POST', headers:{'Content-Type':'application/json','X-PK-Broker':'1'}, body: JSON.stringify(body)} : {};
    opt.credentials = 'same-origin';
    const r = await fetch(API + '?' + q, opt);
    let j = {}; try { j = await r.json(); } catch (e) {}
    if (!r.ok) throw new Error(j.error || ('HTTP ' + r.status));
    return j;
  }
  const toastErr = e => alert(e.message || e);
  function ago(dt) {
    if (!dt) return 'nunca';
    const s = Math.max(0, (Date.now() - new Date(dt.replace(' ', 'T')).getTime()) / 1000);
    return s < 60 ? 'agora' : s < 3600 ? Math.round(s / 60) + ' min' : s < 86400 ? Math.round(s / 3600) + ' h' : Math.round(s / 86400) + ' dias';
  }
  function stateOf(s) {
    if (!s.paired) return ['wait', 'À espera de emparelhamento'];
    return s.online ? ['on', 'Online'] : ['off', 'Offline · visto há ' + ago(s.last_seen)];
  }
  function svcBadges(s) {
    const st = s.status && s.status.services || {};
    return (s.services || []).map(n => {
      const x = st[n];
      const cls = !x ? 'off' : !x.loaded ? 'wait' : x.active === 'active' ? 'on' : 'bad';
      const t = !x ? 'sem informação' : !x.loaded ? 'não instalado' : x.active + (x.sub ? ' (' + x.sub + ')' : '');
      return `<span class="bk-svc" title="${esc(t)}"><span class="bk-dot ${cls}"></span>${esc(n)}</span>`;
    }).join('');
  }
  function applyBadge(s) {
    if (!s.paired) return '';
    if (s.dirty) return '<span class="badge bk-badge-dirty">Alterações por aplicar</span>';
    if (s.config_rev > s.applied_rev) return '<span class="badge bg-info text-dark">A aplicar…</span>';
    if (s.apply_ok === false) return '<span class="badge bg-danger">Última aplicação falhou</span>';
    if (s.config_rev && s.apply_ok) return '<span class="badge bg-light text-success border">Configuração aplicada</span>';
    return '';
  }

  const fmtB = n => n == null ? '—' : n >= 1099511627776 ? (n / 1099511627776).toFixed(1) + ' TB' : n >= 1073741824 ? (n / 1073741824).toFixed(1) + ' GB' : n >= 1048576 ? (n / 1048576).toFixed(0) + ' MB' : (n / 1024).toFixed(0) + ' KB';
  const diskPct = d => d.used + d.free ? Math.round(d.used * 100 / (d.used + d.free)) : 0;
  const diskCls = d => (d.free < 500 * 1048576 || diskPct(d) >= 95) ? 'bad' : diskPct(d) >= 85 ? 'warn' : '';
  const daysLeft = t => Math.floor((t * 1000 - Date.now()) / 86400000);
  const dateOf = t => t ? new Date(t * 1000).toISOString().slice(0, 10) : '—';
  function diskBadge(s) {
    const worst = ((s.status || {}).disk || []).filter(diskCls).sort((a, b) => diskPct(b) - diskPct(a))[0];
    return worst ? `<span class="badge ${diskCls(worst) === 'bad' ? 'bg-danger' : 'bg-warning text-dark'}" title="${esc(worst.mount)}: ${fmtB(worst.free)} livres"><i class="bi bi-hdd"></i> ${esc(worst.mount)} ${diskPct(worst)}%</span>` : '';
  }
  function certBadge(s) {
    const cs = ((s.status || {}).certs || []).filter(c => c.not_after);
    const t = cs.length ? Math.min(...cs.map(c => c.not_after)) : s.cert ? s.cert.valid_to : 0;  // o instalado conta mais que o guardado
    if (!t) return '';
    const d = daysLeft(t);
    return d < 0 ? '<span class="badge bg-danger"><i class="bi bi-shield-x"></i> Certificado expirado</span>'
      : d < 21 ? `<span class="badge bg-warning text-dark"><i class="bi bi-shield-exclamation"></i> Certificado expira em ${d} dias</span>` : '';
  }

  // ── Lista ─────────────────────────────────────────────────────
  async function showList() {
    D = null; clearTimeout(pollT);
    try {
      const j = await api('servers');
      LIST = j.servers; LATEST = j.latest_version;
    } catch (e) { app.innerHTML = '<div class="alert alert-danger">' + esc(e.message) + '</div>'; return; }
    app.innerHTML = `
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div><h4 class="mb-0"><i class="bi bi-broadcast"></i> MQTT &amp; WebRTC</h4>
          <div class="bk-meta">Servidores Mosquitto (MQTT) e MediaMTX (WebRTC) geridos pelo PK através de um agente Python instalado como serviço.</div></div>
        <button class="btn btn-primary" data-act="new"><i class="bi bi-plus-lg"></i> Novo servidor</button>
      </div>
      ${LIST.length ? '<div class="bk-grid">' + LIST.map(s => {
        const [c, t] = stateOf(s);
        return `<div class="bk-card" data-open="${s.id}">
          <h6><span class="bk-dot ${c}"></span>${esc(s.name)}</h6>
          <div class="bk-meta">${esc(t)}${s.hostname ? ' · ' + esc(s.hostname) : ''}</div>
          <div>${svcBadges(s)}</div>
          <div class="bk-meta"><i class="bi bi-people"></i> ${s.u} utilizadores · <i class="bi bi-camera-video"></i> ${s.p} caminhos WebRTC</div>
          <div>${applyBadge(s)} ${diskBadge(s)} ${certBadge(s)} ${s.outdated ? '<span class="badge bg-warning text-dark">Agente v' + esc(s.agent_version) + ' → v' + esc(LATEST) + '</span>' : ''}</div>
          ${s.notes ? `<div class="bk-meta text-truncate">${esc(s.notes)}</div>` : ''}
        </div>`;
      }).join('') + '</div>' : '<div class="bk-empty">Ainda não há servidores.<br><button class="btn btn-outline-primary btn-sm mt-2" data-act="new">Adicionar o primeiro</button></div>'}`;
    clearTimeout(pollT);
    pollT = setTimeout(() => { if (!D && !document.hidden) showList(); }, 20000);
  }

  // ── Detalhe ───────────────────────────────────────────────────
  async function openServer(id, keepTab) {
    try { D = await api('server', null, {id}); LATEST = D.latest_version; }
    catch (e) { toastErr(e); return showList(); }
    if (!keepTab) TAB = D.server.paired ? 'estado' : 'instalacao';
    history.replaceState(null, '', '#server=' + id);
    render();
    schedule();
  }
  function schedule() {
    clearTimeout(pollT);
    pollT = setTimeout(async () => {
      if (!D) return;
      if (document.hidden || $('#bkModal').classList.contains('show')) return schedule();
      const id = D.server.id;
      try { const n = await api('server', null, {id}); if (D && D.server.id === id) { const prev = TAB; D = n; if (prev === 'estado' || prev === 'instalacao') render(); else renderHeader(); } } catch (e) {}
      schedule();
    }, 8000);
  }
  const TABS = [['estado', 'Estado', 'activity'], ['mqtt', 'MQTT', 'diagram-3'], ['users', 'Utilizadores', 'people'], ['topics', 'Tópicos', 'list-nested'],
                ['acls', 'Acessos', 'shield-lock'], ['webrtc', 'WebRTC', 'camera-video'], ['turn', 'TURN', 'globe2'], ['instalacao', 'Instalação e notas', 'gear']];
  function headerHtml() {
    const s = D.server, [c, t] = stateOf(s);
    return `<div class="bk-head" id="bkHead">
        <button class="btn btn-sm btn-outline-secondary" data-act="back"><i class="bi bi-arrow-left"></i></button>
        <h4><span class="bk-dot ${c}"></span> ${esc(s.name)}</h4>
        <span class="bk-meta">${esc(t)}${s.hostname ? ' · ' + esc(s.hostname) + ' · ' + esc(s.os || '') : ''}</span>
        <div class="bk-apply">
          ${applyBadge(s)}
          ${s.paired ? `<button class="btn btn-sm ${s.dirty ? 'btn-warning' : 'btn-outline-primary'}" data-act="apply"><i class="bi bi-cloud-upload"></i> Aplicar configuração</button>` : ''}
        </div>
      </div>`;
  }
  function renderHeader() { const h = $('#bkHead'); if (h) h.outerHTML = headerHtml(); }
  function render() {
    app.innerHTML = headerHtml() + `
      <ul class="nav nav-tabs mb-3">${TABS.map(([k, l, i]) => `<li class="nav-item"><a class="nav-link ${TAB === k ? 'active' : ''}" href="#" data-tab="${k}"><i class="bi bi-${i}"></i> ${l}</a></li>`).join('')}</ul>
      <div id="bkPane"></div>`;
    $('#bkPane').innerHTML = ({estado: paneEstado, mqtt: paneMqtt, users: paneUsers, topics: paneTopics, acls: paneAcls, webrtc: paneWebrtc, turn: paneTurn, instalacao: paneInstall})[TAB]();
  }

  // Estado
  function paneEstado() {
    const s = D.server, st = s.status || {};
    if (!s.paired) return '<div class="alert alert-info">Este servidor ainda não está emparelhado. Vai a <a href="#" data-tab="instalacao">Instalação e notas</a>.</div>';
    const svc = st.services || {};
    return `<div class="row g-3">
      <div class="col-lg-7">
        <h6>Serviços</h6>
        <table class="table table-sm bk-table"><thead><tr><th>Serviço</th><th>Estado</th><th>Desde</th><th></th></tr></thead><tbody>
        ${(s.services || []).map(n => { const x = svc[n] || {}; const ok = x.active === 'active';
          return `<tr><td><strong>${esc(n)}</strong></td>
            <td><span class="bk-dot ${!x.active ? 'off' : x.loaded === false ? 'wait' : ok ? 'on' : 'bad'}"></span> ${esc(x.loaded === false ? 'não instalado' : (x.active || '?') + (x.sub ? ' (' + x.sub + ')' : ''))}</td>
            <td class="bk-meta">${esc(x.since || '')}</td>
            <td class="text-end text-nowrap">
              <button class="btn btn-sm btn-outline-danger" data-act="restart" data-svc="${esc(n)}" ${s.online ? '' : 'disabled'}><i class="bi bi-arrow-clockwise"></i> Reiniciar</button>
              <button class="btn btn-sm btn-outline-secondary" data-act="logs" data-svc="${esc(n)}" ${s.online ? '' : 'disabled'}><i class="bi bi-journal-text"></i> Logs</button>
            </td></tr>`; }).join('')}
        </tbody></table>
        <div id="bkOut"></div>
        <h6 class="mt-3">Última aplicação de configuração</h6>
        ${s.applied_at ? `<div class="bk-meta mb-1">rev ${s.applied_rev} · ${esc(s.applied_at)} ${s.apply_ok ? '<span class="text-success">✔</span>' : '<span class="text-danger">✘</span>'}</div>
          <pre class="bk-code">${esc(s.apply_msg || '')}</pre>` : '<div class="bk-meta">Ainda não foi aplicada nenhuma configuração.</div>'}
        ${diskHtml(st)}
      </div>
      <div class="col-lg-5">
        <h6>Servidor</h6>
        <table class="table table-sm bk-table"><tbody>
          <tr><td class="bk-meta">Agente</td><td>v${esc(s.agent_version || '?')} ${s.outdated ? `<span class="badge bg-warning text-dark">v${esc(LATEST)} disponível</span>` : ''}</td></tr>
          <tr><td class="bk-meta">Mosquitto</td><td>${esc((st.tools || {}).mosquitto || '—')}</td></tr>
          <tr><td class="bk-meta">MediaMTX</td><td>${esc((st.tools || {}).mediamtx || '—')}</td></tr>
          ${s.turn.enabled || (st.tools || {}).coturn ? `<tr><td class="bk-meta">coturn</td><td>${esc((st.tools || {}).coturn || '—')}</td></tr>` : ''}
          <tr><td class="bk-meta">IP</td><td>${esc(s.last_ip || '—')}</td></tr>
          <tr><td class="bk-meta">Uptime</td><td>${st.uptime ? Math.floor(st.uptime / 86400) + ' d ' + Math.floor(st.uptime % 86400 / 3600) + ' h' : '—'}</td></tr>
          <tr><td class="bk-meta">Pastas permitidas</td><td class="bk-topic">${esc((st.allowed_dirs || []).join(', '))}</td></tr>
          <tr><td class="bk-meta">Serviços permitidos</td><td class="bk-topic">${esc((st.allowed_services || []).join(', '))}</td></tr>
        </tbody></table>
        ${installedCertsHtml(s)}
        <div class="d-flex flex-wrap gap-2 align-items-center">
          ${s.update_requested ? `<span class="small">⏳ Actualização pedida</span> <button class="btn btn-sm btn-link p-0" data-act="update-cancel">cancelar</button>`
            : `<button class="btn btn-sm ${s.outdated ? 'btn-warning' : 'btn-outline-secondary'}" data-act="update"><i class="bi bi-arrow-up-circle"></i> ${s.outdated ? 'Atualizar agente para v' + esc(LATEST) : 'Reinstalar agente v' + esc(LATEST)}</button>`}
          <button class="btn btn-sm btn-outline-secondary" data-act="reapply" ${s.online ? '' : 'disabled'}><i class="bi bi-arrow-repeat"></i> Reaplicar configuração</button>
        </div>
        ${s.update_msg ? `<div class="bk-meta mt-1">${esc(s.update_msg)}</div>` : ''}
        <h6 class="mt-3">Comandos recentes</h6>
        <div class="small">${D.commands.length ? D.commands.map(c => `<div class="d-flex gap-2"><span class="bk-meta">${esc(c.created_at)}</span><span>${esc(c.type)} ${esc(c.arg || '')}</span><span class="bk-meta">${esc(c.user)}</span><span class="${c.status === 'error' ? 'text-danger' : c.status === 'done' ? 'text-success' : 'text-muted'}">${esc(c.status)}</span></div>`).join('') : '<span class="bk-meta">Nenhum.</span>'}</div>
      </div></div>`;
  }

  function diskHtml(st) {
    if (!st.disk) return `<h6 class="mt-3">Espaço em disco</h6><div class="bk-meta">${st.disk_error ? esc(st.disk_error) : 'O agente v' + esc(st.agent || '?') + ' não envia esta informação — atualiza o agente (botão à direita).'}</div>`;
    return `<h6 class="mt-3">Espaço em disco</h6>
      <table class="table table-sm bk-table"><thead><tr><th>Sistema de ficheiros</th><th>Ocupado</th><th class="text-end">Livre</th><th class="text-end">Total</th></tr></thead><tbody>
      ${st.disk.map(d => `<tr><td><strong class="bk-topic">${esc(d.mount)}</strong><div class="bk-meta">${esc(d.paths.filter(p => p !== d.mount).join(', '))}</div></td>
        <td><div class="d-flex align-items-center gap-2"><div class="bk-bar flex-grow-1"><div class="${diskCls(d)}" style="width:${diskPct(d)}%"></div></div><span class="small">${diskPct(d)}%</span></div>
          ${d.inodes && d.inodes_free * 100 < d.inodes * 5 ? `<div class="small text-danger">inodes: só ${d.inodes_free} livres</div>` : ''}</td>
        <td class="text-end ${diskCls(d) === 'bad' ? 'text-danger fw-semibold' : ''}">${fmtB(d.free)}</td><td class="text-end bk-meta">${fmtB(d.total)}</td></tr>`).join('')}
      </tbody></table>
      ${(st.big_files || []).length ? `<div class="bk-meta">Ficheiros do broker: ${st.big_files.map(f => `<span class="bk-topic">${esc(f.path)}</span> ${f.human ? esc(f.human) : fmtB(f.size)}`).join(' · ')}</div>` : ''}
      ${st.disk.some(d => diskCls(d) === 'bad') ? `<div class="alert alert-danger small mt-2 mb-0">Disco quase cheio: o mosquitto pode falhar ao gravar a base de dados (<code>Couldn't open database</code>). No servidor:
        <code>sudo truncate -s 0 /var/log/mosquitto/mosquitto.log; sudo journalctl --vacuum-size=200M; sudo du -xh / --max-depth=2 | sort -h | tail</code></div>` : ''}`;
  }
  function installedCertsHtml(s) {
    const certs = (s.status || {}).certs;
    if (!certs || !certs.length) return '';
    return `<h6>Certificados TLS no servidor</h6>` + certs.map(c => {
      if (!c.exists) return `<div class="small text-danger mb-2"><span class="bk-topic">${esc(c.path)}</span>: ficheiro não existe</div>`;
      const d = c.not_after ? daysLeft(c.not_after) : null;
      const same = s.cert && c.sha256 === s.cert.sha256;
      return `<div class="small mb-2"><span class="bk-topic">${esc(c.path)}</span> ${s.cert ? (same ? '<span class="badge bg-light text-success border">= PK</span>' : '<span class="badge bg-warning text-dark" title="Aplica a configuração para instalar o certificado guardado no PK">≠ PK</span>') : ''}
        <div class="bk-meta">${esc(c.subject || c.error || '')}${c.issuer ? ' · emitido por ' + esc(c.issuer) : ''}</div>
        ${d !== null ? `<div class="${d < 0 ? 'text-danger fw-semibold' : d < 21 ? 'text-warning-emphasis fw-semibold' : 'bk-meta'}">${d < 0 ? 'Expirou' : 'Válido até'} ${dateOf(c.not_after)}${d >= 0 ? ' (' + d + ' dias)' : ''}</div>` : ''}</div>`;
    }).join('');
  }

  async function runCommand(type, arg) {
    const out = $('#bkOut');
    if (out) out.innerHTML = `<div class="bk-meta">⏳ ${esc(type)} ${esc(arg || '')}…</div>`;
    try {
      const {command_id} = await api('command', {id: D.server.id, type, arg});
      for (let i = 0; i < 60; i++) {
        await new Promise(r => setTimeout(r, 1000));
        const r = await api('command_result', null, {cid: command_id});
        if (r.status === 'done' || r.status === 'error') {
          if ($('#bkOut')) $('#bkOut').innerHTML = `<div class="small mb-1 ${r.status === 'error' ? 'text-danger' : 'text-success'}">${esc(type)} ${esc(arg || '')}: ${r.status === 'error' ? 'erro' : 'ok'}</div><pre class="bk-code">${esc(r.result || '')}</pre>`;
          return;
        }
      }
      if ($('#bkOut')) $('#bkOut').innerHTML = '<div class="text-warning small">Sem resposta do agente ainda — o resultado aparece em "Comandos recentes".</div>';
    } catch (e) { if ($('#bkOut')) $('#bkOut').innerHTML = `<div class="text-danger small">${esc(e.message)}</div>`; }
  }

  // Formulários de configuração (MQTT / WebRTC)
  function fld(sec, k, label, type = 'text', opt = {}) {
    const v = D.server[sec][k];
    const id = `f_${sec}_${k}`;
    if (type === 'bool') return `<div class="${opt.col || 'col-12'}"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="${id}" data-sec="${sec}" data-k="${k}" ${v ? 'checked' : ''}><label class="form-check-label small" for="${id}">${label}</label></div>${opt.help ? `<div class="form-text">${opt.help}</div>` : ''}</div>`;
    if (type === 'select') return `<div class="${opt.col || 'col-sm-4'}"><label class="form-label" for="${id}">${label}</label><select class="form-select form-select-sm" id="${id}" data-sec="${sec}" data-k="${k}">${opt.options.map(([ov, ol]) => `<option value="${esc(ov)}" ${String(v) === String(ov) ? 'selected' : ''}>${esc(ol)}</option>`).join('')}</select>${opt.help ? `<div class="form-text">${opt.help}</div>` : ''}</div>`;
    if (type === 'area') return `<div class="${opt.col || 'col-12'}"><label class="form-label" for="${id}">${label}</label><textarea class="form-control font-monospace small" rows="${opt.rows || 4}" id="${id}" data-sec="${sec}" data-k="${k}" placeholder="${esc(opt.ph || '')}">${esc(v)}</textarea>${opt.help ? `<div class="form-text">${opt.help}</div>` : ''}</div>`;
    return `<div class="${opt.col || 'col-sm-4'}"><label class="form-label" for="${id}">${label}</label><input class="form-control form-control-sm" type="${type}" id="${id}" data-sec="${sec}" data-k="${k}" value="${esc(v)}" placeholder="${esc(opt.ph || '')}">${opt.help ? `<div class="form-text">${opt.help}</div>` : ''}</div>`;
  }
  function saveBar() { return `<div class="mt-3 d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" data-act="save-cfg">Guardar</button><span class="bk-meta">Depois de guardar, usa <strong>Aplicar configuração</strong> para enviar ao servidor.</span></div>`; }
  function paneMqtt() {
    return `<div class="row g-2">
      ${fld('mqtt', 'enabled', 'Gerir o Mosquitto neste servidor', 'bool')}
      <div class="col-12"><h6 class="mt-2 mb-0">Listeners</h6></div>
      ${fld('mqtt', 'port', 'Porta MQTT', 'number', {col: 'col-sm-3'})}
      ${fld('mqtt', 'bind', 'Endereço (bind)', 'text', {col: 'col-sm-3', ph: 'vazio = todos'})}
      ${fld('mqtt', 'ws_port', 'Porta WebSockets', 'number', {col: 'col-sm-3'})}
      <div class="col-sm-3 d-flex align-items-end">${fld('mqtt', 'ws_enabled', 'WebSockets activo', 'bool', {col: ''})}</div>
      ${fld('mqtt', 'allow_anonymous', 'Permitir clientes anónimos (sem utilizador)', 'bool', {help: 'Os anónimos só acedem aos tópicos com regra "Anónimos" em Acessos.'})}
      <div class="col-12"><h6 class="mt-2 mb-0">TLS (opcional)</h6></div>
      <div class="col-12">${certBox()}</div>
      ${fld('mqtt', 'port_tls', `Cifrar a porta MQTT principal (${esc(D.server.mqtt.port)}) com TLS`, 'bool', {help: 'Precisa de certificado. Esta porta deixa de aceitar ligações sem cifra: os clientes passam a usar <code>mqtts://</code> na mesma porta, com o nome que está no certificado. O ShellMQ só usa TLS na 8883 (troca a 1883 por ela): mantém também a porta MQTT/TLS 8883.'})}
      ${fld('mqtt', 'ws_tls', `Cifrar a porta WebSockets (${esc(D.server.mqtt.ws_port)}) com TLS`, 'bool', {help: 'Precisa de certificado. Os clientes passam a usar <code>wss://</code> na mesma porta; é o que os browsers exigem em páginas https (ex: ShellMQ).'})}
      ${fld('mqtt', 'tls_port', 'Porta MQTT/TLS (mqtts)', 'number', {col: 'col-sm-3', help: '0 = desligado (ex: 8883)'})}
      ${fld('mqtt', 'wss_port', 'Porta WebSockets/TLS (wss)', 'number', {col: 'col-sm-3', help: '0 = desligado (ex: 8084). Necessária para browsers em páginas https (ex: ShellMQ).'})}
      ${fld('mqtt', 'cafile', 'cafile', 'text', {col: 'col-sm-6', help: 'Só para exigir certificados de cliente; normalmente vazio.'})}
      ${fld('mqtt', 'certfile', 'certfile', 'text', {col: 'col-sm-6', ph: D.server.mqtt.conf_dir + '/certs/server.crt'})}
      ${fld('mqtt', 'keyfile', 'keyfile', 'text', {col: 'col-sm-6', ph: D.server.mqtt.conf_dir + '/certs/server.key'})}
      <div class="col-12"><h6 class="mt-2 mb-0">Avançado</h6></div>
      ${fld('mqtt', 'conf_dir', 'Pasta do Mosquitto', 'text', {col: 'col-sm-4'})}
      ${fld('mqtt', 'service', 'Serviço systemd', 'text', {col: 'col-sm-4'})}
      ${fld('mqtt', 'extra', 'Opções extra (linhas do mosquitto.conf)', 'area', {ph: 'max_inflight_messages 20\nmessage_size_limit 1048576'})}
    </div>${saveBar()}`;
  }
  function acmeBox() {
    const m = D.server.mqtt, st = D.server.status || {}, a = st.acme;
    const certfile = m.certfile || m.conf_dir + '/certs/server.crt';
    const inst = (st.certs || []).find(x => x.path === certfile) || (a && a.live && a.live.exists ? a.live : null);
    const d = inst && inst.not_after ? daysLeft(inst.not_after) : null;
    const old = st.agent && st.agent.localeCompare('1.3', undefined, {numeric: true}) < 0;
    const state = !D.server.paired ? 'O servidor ainda não está emparelhado.'
      : old ? `<span class="text-warning-emphasis">O agente v${esc(st.agent)} não sabe pedir certificados — atualiza-o para v${esc(LATEST)} (separador Estado).</span>`
      : !a ? (D.server.dirty || D.server.config_rev > D.server.applied_rev ? 'Ainda não pedido — carrega em <strong>Aplicar configuração</strong>.' : D.server.apply_ok === false ? '<span class="text-danger">O último pedido falhou — vê a mensagem em Estado → Última aplicação.</span>' : 'À espera do agente…')
      : `Renovação automática: ${a.timer === 'inactive' ? '<span class="text-danger">sem timer do certbot activo!</span>' : '<span class="text-success">' + esc(a.timer) + ' ✔</span>'}`;
    return `<div class="bk-certbox"><div class="d-flex flex-wrap align-items-start gap-2">
        <div class="flex-grow-1 small">
          <div><i class="bi bi-shield-lock"></i> <strong>Let's Encrypt</strong> ${m.acme_staging ? '<span class="badge bg-warning text-dark" title="Certificados de teste, não reconhecidos pelos browsers">staging</span>' : ''}
            <span class="bk-topic">${esc(m.acme_domains)}</span></div>
          <div class="bk-meta">Método: ${m.acme_method === 'webroot' ? 'webroot (' + esc(m.acme_webroot) + ')' : 'standalone (porta 80)'} · instalado em <span class="bk-topic">${esc(certfile)}</span></div>
          ${inst && inst.exists ? `<div class="bk-meta">${esc(inst.subject || '')}${inst.issuer ? ' · emitido por ' + esc(inst.issuer) : ''}</div>
            ${d !== null ? `<div class="${d < 0 ? 'text-danger fw-semibold' : d < 21 ? 'text-warning-emphasis fw-semibold' : 'bk-meta'}">${d < 0 ? 'Expirou' : 'Válido até'} ${dateOf(inst.not_after)}${d >= 0 ? ' (' + d + ' dias)' : ''}</div>` : ''}` : ''}
          <div class="mt-1">${state}</div>
        </div>
        <button type="button" class="btn btn-sm btn-outline-primary" data-act="acme-form"><i class="bi bi-pencil"></i> Alterar</button>
        ${a ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-act="acme-renew" ${D.server.online ? '' : 'disabled'} title="certbot renew (só renova se faltarem menos de 30 dias)"><i class="bi bi-arrow-repeat"></i> Renovar</button>` : ''}
        <button type="button" class="btn btn-sm btn-outline-secondary" data-act="acme-off" title="Deixar de usar o Let's Encrypt"><i class="bi bi-x-lg"></i></button>
      </div>
      ${!m.tls_port && !m.wss_port && !m.port_tls && !m.ws_tls ? '<div class="small text-warning-emphasis mt-1">Nenhuma porta TLS activa — cifra a porta MQTT ou define a porta mqtts e/ou wss.</div>' : ''}
      <div id="bkOut" class="mt-2"></div></div>`;
  }
  function acmeForm() {
    const m = D.server.mqtt;
    modal("Certificado Let's Encrypt", `
      <div class="alert alert-light border small">O agente instala o <code>certbot</code> no servidor, pede o certificado e copia-o para o mosquitto.
        O certbot renova-o sozinho (~60 dias) e reinicia o mosquitto. <strong>Requisitos:</strong> o domínio tem de apontar (DNS público) para este servidor e a
        <strong>porta 80</strong> tem de estar acessível da internet durante a validação.</div>
      <div class="row g-2">
        <div class="col-12"><label class="form-label">Domínios *</label><input class="form-control font-monospace" name="domains" value="${esc(m.acme_domains || (D.server.hostname && D.server.hostname.includes('.') ? D.server.hostname : ''))}" required placeholder="broker.exemplo.pt mqtt.exemplo.pt">
          <div class="form-text">Separados por espaço. O primeiro é o nome principal. Os clientes têm de ligar por um destes nomes (não pelo IP).</div></div>
        <div class="col-sm-6"><label class="form-label">Email para avisos (opcional)</label><input class="form-control" type="email" name="email" value="${esc(m.acme_email)}" placeholder="avisos de expiração">
        </div>
        <div class="col-sm-6"><label class="form-label">Método de validação</label><select class="form-select" name="method">
          <option value="standalone" ${m.acme_method !== 'webroot' ? 'selected' : ''}>standalone — o certbot usa a porta 80</option>
          <option value="webroot" ${m.acme_method === 'webroot' ? 'selected' : ''}>webroot — já há um site (nginx/apache) na porta 80</option></select></div>
        <div class="col-12" id="aWr"><label class="form-label">Pasta do site servido na porta 80</label><input class="form-control font-monospace" name="webroot" value="${esc(m.acme_webroot)}" placeholder="/var/www/html">
          <div class="form-text">O certbot escreve aí <code>.well-known/acme-challenge/…</code>; o site tem de servir essa pasta em http://domínio/.</div></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="staging" id="aStg" ${m.acme_staging ? 'checked' : ''}><label class="form-check-label small" for="aStg">Ambiente de teste (staging) — para experimentar sem gastar os limites do Let's Encrypt; o certificado não é reconhecido pelos browsers</label></div></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="agree" id="aTos" required><label class="form-check-label small" for="aTos">Aceito os <a href="https://letsencrypt.org/repository/" target="_blank" rel="noopener">termos do Let's Encrypt</a> (Subscriber Agreement)</label></div></div>
      </div>`, async f => {
        const r = await api('acme_save', {id: D.server.id, domains: f.domains.value, email: f.email.value, method: f.method.value, webroot: f.webroot.value, staging: f.staging.checked, agree: f.agree.checked});
        flash(r.msg);
      });
    const f = $('#bkModalForm'), t = () => { $('#aWr').style.display = f.method.value === 'webroot' ? '' : 'none'; f.webroot.required = f.method.value === 'webroot'; };
    f.method.onchange = t; t();
  }
  function certBox() {
    const c = D.server.cert, m = D.server.mqtt;
    if (m.acme_domains) return acmeBox();
    if (!c) return `<div class="bk-certbox d-flex flex-wrap align-items-center gap-2">
        <div class="flex-grow-1 small">${m.certfile && m.keyfile ? `O mosquitto usa <span class="bk-topic">${esc(m.certfile)}</span>, que não é gerido pelo PK (ex: certbot).` : 'Sem certificado.'}
          <div class="bk-meta"><strong>Let's Encrypt</strong>: o agente pede um certificado gratuito e o certbot renova-o sozinho (precisa de DNS público e porta 80 aberta).
            Ou carrega um certificado teu (.crt/.pem + .key; a chave fica cifrada no PK). Em ambos os casos fica em <span class="bk-topic">${esc((m.certfile || m.conf_dir + '/certs/server.crt'))}</span> / <span class="bk-topic">${esc((m.keyfile || m.conf_dir + '/certs/server.key'))}</span> ao aplicar.</div></div>
        <button type="button" class="btn btn-sm btn-primary" data-act="acme-form"><i class="bi bi-magic"></i> Gerar com Let's Encrypt</button>
        <button type="button" class="btn btn-sm btn-outline-primary" data-act="cert-upload"><i class="bi bi-upload"></i> Carregar certificado</button></div>`;
    if (c.invalid) return `<div class="bk-certbox text-danger small">Certificado guardado inválido. <button type="button" class="btn btn-sm btn-outline-primary ms-2" data-act="cert-upload">Substituir</button></div>`;
    const d = daysLeft(c.valid_to);
    const inst = ((D.server.status || {}).certs || []).find(x => x.path === c.paths[0]);
    return `<div class="bk-certbox"><div class="d-flex flex-wrap align-items-start gap-2">
        <div class="flex-grow-1 small">
          <div><i class="bi bi-shield-lock"></i> <strong>${esc(c.cn || c.subject)}</strong> ${c.self_signed ? '<span class="badge bg-secondary">auto-assinado</span>' : ''} ${c.chain > 1 ? `<span class="badge bg-light text-dark border">cadeia de ${c.chain}</span>` : ''}</div>
          ${c.san.length ? `<div class="bk-meta">Nomes: ${c.san.map(esc).join(', ')}</div>` : ''}
          <div class="bk-meta">Emitido por ${esc(c.issuer_cn || c.issuer)} · ${dateOf(c.valid_from)} → <span class="${d < 0 ? 'text-danger fw-semibold' : d < 21 ? 'text-warning-emphasis fw-semibold' : ''}">${dateOf(c.valid_to)} (${d < 0 ? 'expirado' : d + ' dias'})</span></div>
          <div class="bk-meta">Instalado em <span class="bk-topic">${esc(c.paths[0])}</span> e <span class="bk-topic">${esc(c.paths[1])}</span> ·
            ${!inst ? 'ainda não reportado pelo servidor' : inst.sha256 === c.sha256 ? '<span class="text-success">instalado ✔</span>' : '<span class="text-warning-emphasis">por instalar — aplica a configuração</span>'} · carregado ${esc((c.set_at || '').slice(0, 16))}</div>
        </div>
        <button type="button" class="btn btn-sm btn-outline-primary" data-act="cert-upload"><i class="bi bi-arrow-repeat"></i> Actualizar</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-act="cert-del" title="O PK deixa de gerir o certificado (os ficheiros ficam no servidor)"><i class="bi bi-x-lg"></i></button>
      </div>
      ${!m.tls_port && !m.wss_port && !m.port_tls && !m.ws_tls ? '<div class="small text-warning-emphasis mt-1">Nenhuma porta TLS activa — cifra a porta MQTT ou define a porta mqtts e/ou wss.</div>' : ''}</div>`;
  }
  function certForm() {
    const c = D.server.cert;
    modal(c ? 'Actualizar certificado TLS' : 'Carregar certificado TLS', `
      <div class="small mb-2">Formato PEM. No certificado põe a <strong>cadeia completa</strong> (ex: <code>fullchain.pem</code> do Let's Encrypt: certificado do servidor seguido dos intermédios).</div>
      <label class="form-label">Certificado (server.crt / fullchain.pem) *</label>
      <input type="file" class="form-control form-control-sm mb-1" data-load="cert" accept=".crt,.pem,.cer,.txt">
      <textarea class="form-control font-monospace small" name="cert" rows="6" required placeholder="-----BEGIN CERTIFICATE-----"></textarea>
      <label class="form-label mt-2">Chave privada (server.key / privkey.pem) ${c && c.has_key ? '<span class="bk-meta">— vazio = mantém a actual</span>' : '*'}</label>
      <input type="file" class="form-control form-control-sm mb-1" data-load="key" accept=".key,.pem,.txt">
      <textarea class="form-control font-monospace small" name="key" rows="5" ${c && c.has_key ? '' : 'required'} placeholder="-----BEGIN PRIVATE KEY-----" spellcheck="false"></textarea>
      <div class="form-text">A chave fica cifrada no PK e só é enviada ao agente. Antes de guardar verifica-se que a chave corresponde ao certificado e que este não expirou.
        Depois carrega em <strong>Aplicar configuração</strong> — se o mosquitto não arrancar com o certificado novo, o agente repõe o anterior.</div>`,
      async f => { const r = await api('cert_save', {id: D.server.id, cert: f.cert.value, key: f.key.value}); flash(r.msg); });
    const f = $('#bkModalForm');
    f.querySelectorAll('[data-load]').forEach(inp => inp.onchange = () => {
      const file = inp.files[0]; if (!file) return;
      if (file.size > 65536) { alert('Ficheiro demasiado grande'); return; }
      file.text().then(t => { f[inp.dataset.load].value = t; });
    });
  }
  function paneWebrtc() {
    const w = D.server.webrtc;
    return `${webrtcUsers()}<hr><div class="row g-2">
      ${fld('webrtc', 'enabled', 'Gerir o MediaMTX (WebRTC) neste servidor', 'bool')}
      <div class="col-12"><h6 class="mt-2 mb-0">WebRTC</h6></div>
      ${fld('webrtc', 'http_port', 'Porta HTTP WebRTC', 'number', {col: 'col-sm-3', help: 'Páginas/WHEP: http://servidor:porta/caminho'})}
      ${fld('webrtc', 'udp_port', 'Porta UDP (ICE)', 'number', {col: 'col-sm-3'})}
      ${fld('webrtc', 'additional_hosts', 'IPs/hosts públicos anunciados', 'text', {col: 'col-sm-6', ph: '193.136.1.10, broker.exemplo.pt'})}
      ${fld('webrtc', 'stun', 'Servidores STUN', 'text', {col: 'col-sm-6'})}
      ${fld('webrtc', 'turn_url', 'Servidor TURN', 'text', {col: 'col-sm-6', ph: 'turn:turn.exemplo.pt:3478'})}
      ${fld('webrtc', 'turn_user', 'Utilizador TURN', 'text', {col: 'col-sm-3'})}
      ${fld('webrtc', 'turn_pass', 'Password TURN', 'text', {col: 'col-sm-3'})}
      <div class="col-12"><h6 class="mt-2 mb-0">Outros protocolos</h6></div>
      <div class="col-sm-3 d-flex align-items-end">${fld('webrtc', 'rtsp', 'RTSP', 'bool', {col: ''})}</div>
      ${fld('webrtc', 'rtsp_port', 'Porta RTSP', 'number', {col: 'col-sm-3'})}
      <div class="col-sm-3 d-flex align-items-end">${fld('webrtc', 'hls', 'HLS', 'bool', {col: ''})}</div>
      ${fld('webrtc', 'hls_port', 'Porta HLS', 'number', {col: 'col-sm-3'})}
      ${fld('webrtc', 'record_path', 'Pasta de gravações', 'text', {col: 'col-sm-6', ph: '/var/lib/mediamtx/recordings'})}
      ${fld('webrtc', 'config_path', 'Ficheiro de configuração', 'text', {col: 'col-sm-3'})}
      ${fld('webrtc', 'service', 'Serviço systemd', 'text', {col: 'col-sm-3'})}
      ${fld('webrtc', 'raw_mode', 'Modo avançado: usar o YAML abaixo em vez do gerado', 'bool', {help: 'Os utilizadores e acessos do PK deixam de ser aplicados ao MediaMTX neste modo.'})}
      ${w.raw_mode ? fld('webrtc', 'raw_yaml', 'mediamtx.yml', 'area', {rows: 14}) : ''}
    </div>${saveBar()}
    <hr><div class="d-flex align-items-center justify-content-between"><h6 class="mb-0">Caminhos (streams)</h6><button class="btn btn-sm btn-outline-primary" data-act="path-new"><i class="bi bi-plus"></i> Caminho</button></div>
    <table class="table table-sm bk-table mt-2"><thead><tr><th>Caminho</th><th>Fonte</th><th></th><th>Notas</th><th></th></tr></thead><tbody>
      ${D.paths.map(p => `<tr><td class="bk-topic">${esc(p.name)}</td><td class="bk-topic small">${esc(p.source)}</td>
        <td>${+p.on_demand ? '<span class="badge bg-light text-dark border">on demand</span>' : ''} ${+p.record ? '<span class="badge bg-danger">REC</span>' : ''}</td>
        <td class="bk-meta">${esc(p.notes || '')}</td>
        <td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-secondary" data-act="path-edit" data-id="${p.id}"><i class="bi bi-pencil"></i></button> <button class="btn btn-sm btn-outline-danger" data-act="path-del" data-id="${p.id}"><i class="bi bi-trash"></i></button></td></tr>`).join('') || '<tr><td colspan="5" class="bk-meta">Sem caminhos definidos — qualquer caminho é aceite (all_others), sujeito aos acessos.</td></tr>'}
    </tbody></table>
    <div class="bk-meta">Fonte <code>publisher</code> = alguém publica (WHIP/RTSP/OBS); ou um URL (ex: <code>rtsp://user:pass@camera:554/stream</code>).</div>`;
  }
  function paneTurn() {
    const t = D.server.turn, st = D.server.status || {}, m = D.server.mqtt;
    const allowed = (st.allowed_services || []).includes(t.service);
    const old = st.agent && st.agent.localeCompare('1.4', undefined, {numeric: true}) < 0;
    const users = D.users.filter(u => u.services.includes('turn'));
    const pkCert = m.enabled && (m.acme_domains || D.server.cert);
    const ice = JSON.stringify([{urls: D.server.turn_urls, username: t.auth === 'secret' ? '<gerado>' : '<utilizador>', credential: t.auth === 'secret' ? '<gerado>' : '<password>'}], null, 2);
    const warn = !D.server.paired ? '' : old ? `<div class="alert alert-warning small">O agente v${esc(st.agent)} não sabe gerir o coturn — atualiza-o para v${esc(LATEST)} (separador Estado).</div>`
      : st.allowed_services && !allowed ? `<div class="alert alert-warning small">O agente ainda não está autorizado a gerir o <code>${esc(t.service)}</code> (regra local do servidor). Corre uma vez no servidor — instala o coturn se faltar e autoriza o PK:
          ${cmdBlock('', 'sudo python3 /opt/pk-broker/pk_broker_agent.py --enable-coturn')}</div>` : '';
    return `${warn}<div class="alert alert-light border small">O <strong>TURN</strong> retransmite o tráfego WebRTC quando os dois lados não se conseguem ligar directamente (NAT simétrico, firewalls de empresas, redes móveis).
        O coturn também serve de STUN. <strong>Firewall:</strong> abre ${esc(t.port)} udp+tcp${t.tls_port ? ', ' + esc(t.tls_port) + ' tcp' : ''} e o intervalo ${esc(t.min_port)}–${esc(t.max_port)} udp.</div>
      <div class="row g-2">
      ${fld('turn', 'enabled', 'Gerir o coturn (TURN/STUN) neste servidor', 'bool')}
      <div class="col-12"><h6 class="mt-2 mb-0">Rede</h6></div>
      ${fld('turn', 'realm', 'Domínio público (realm)', 'text', {col: 'col-sm-4', ph: D.server.hostname || 'turn.exemplo.pt', help: 'Nome pelo qual os clientes chegam ao TURN. Vazio = IP externo ou hostname.'})}
      ${fld('turn', 'external_ip', 'IP externo', 'text', {col: 'col-sm-4', ph: '193.136.1.10 ou 193.136.1.10/10.0.0.5', help: 'Obrigatório atrás de NAT (ex: cloud): <code>público/privado</code>.'})}
      ${fld('turn', 'listen_ip', 'IP de escuta', 'text', {col: 'col-sm-4', ph: 'vazio = todos'})}
      ${fld('turn', 'port', 'Porta TURN/STUN', 'number', {col: 'col-sm-3', help: 'udp + tcp (normal: 3478)'})}
      ${fld('turn', 'min_port', 'Relay: porta mínima', 'number', {col: 'col-sm-3'})}
      ${fld('turn', 'max_port', 'Relay: porta máxima', 'number', {col: 'col-sm-3', help: 'Cada sessão usa uma porta udp deste intervalo.'})}
      <div class="col-sm-3 d-flex align-items-end">${fld('turn', 'allow_private', 'Permitir relay para redes privadas', 'bool', {col: '', help: 'Desligado = protege a rede interna (recomendado).'})}</div>
      <div class="col-12"><h6 class="mt-2 mb-0">Autenticação</h6></div>
      ${fld('turn', 'auth', 'Modo', 'select', {col: 'col-sm-6', options: [['users', 'Utilizadores do PK (utilizador + password fixos)'], ['secret', 'Segredo partilhado (credenciais temporárias, REST API)']]})}
      <div class="col-sm-6 d-flex align-items-end">${fld('turn', 'mtx_ice', 'Anunciar este TURN ao MediaMTX (WebRTC deste servidor)', 'bool', {col: ''})}</div>
      <div class="col-12">${t.auth === 'secret' ? `<div class="bk-certbox small">
          <div><strong>Segredo partilhado</strong> (<code>static-auth-secret</code>): <code class="user-select-all" id="bkTurnSecret">••••••••</code>
            <button type="button" class="btn btn-sm btn-link p-0 ms-1" data-act="turn-secret"><i class="bi bi-eye"></i></button>
            <button type="button" class="btn btn-sm btn-link p-0 ms-1" data-copy="${esc(t.secret)}"><i class="bi bi-clipboard"></i></button>
            <button type="button" class="btn btn-sm btn-link p-0 ms-2" data-act="turn-regen">gerar novo</button></div>
          <div class="bk-meta mt-1">A tua aplicação (servidor) gera credenciais válidas por pouco tempo: <code>username = &lt;expira em unix time&gt;:&lt;nome&gt;</code>,
            <code>credential = base64(HMAC-SHA1(segredo, username))</code>. O segredo nunca vai para o browser. Os utilizadores TURN abaixo não são usados neste modo.</div></div>`
        : `<div class="d-flex align-items-center justify-content-between"><div><strong class="small">Utilizadores TURN</strong> <span class="bk-meta">— a password é a do utilizador; no coturn fica só a chave derivada (md5 user:realm:pass).</span></div>
            <button type="button" class="btn btn-sm btn-outline-primary" data-act="tuser-new"><i class="bi bi-person-plus"></i> Utilizador TURN</button></div>
          <table class="table table-sm bk-table mt-1"><tbody>${users.map(u => `<tr class="${+u.enabled ? '' : 'text-muted'}"><td><strong>${esc(u.username)}</strong> ${+u.enabled ? '' : '<span class="badge bg-secondary">desactivado</span>'} <span class="bk-meta">${esc(u.description || '')}</span></td>
            <td>${u.can_view_pass ? `<span class="bk-pw" data-uid="${u.id}">••••••••</span><button type="button" class="btn btn-sm btn-link p-0 ms-1" data-act="pw-show" data-id="${u.id}"><i class="bi bi-eye"></i></button><button type="button" class="btn btn-sm btn-link p-0 ms-1" data-act="pw-copy" data-id="${u.id}"><i class="bi bi-clipboard"></i></button>`
              : '<span class="text-warning-emphasis small">password antiga não guardada no PK — define uma nova para entrar no coturn</span>'}</td>
            <td class="text-end"><button type="button" class="btn btn-sm btn-outline-secondary" data-act="user-edit" data-id="${u.id}"><i class="bi bi-pencil"></i></button></td></tr>`).join('')
            || '<tr><td class="bk-meta">Nenhum utilizador com TURN. Marca "TURN" no utilizador ou cria um novo.</td></tr>'}</tbody></table>`}</div>
      <div class="col-12"><h6 class="mt-2 mb-0">TLS (turns:, opcional)</h6></div>
      ${fld('turn', 'tls_port', 'Porta TLS', 'number', {col: 'col-sm-3', help: '0 = desligado (normal: 5349)'})}
      ${fld('turn', 'tls_source', 'Certificado', 'select', {col: 'col-sm-5', options: [['none', '— sem TLS —'], ['mqtt', 'O mesmo do MQTT (gerido pelo PK)'], ['files', 'Ficheiros no servidor (caminhos)']],
        help: t.tls_source === 'mqtt' && !pkCert ? '<span class="text-warning-emphasis">O MQTT não tem certificado gerido pelo PK (Let\'s Encrypt ou carregado).</span>' : t.tls_source === 'mqtt' ? 'Copiado para /etc/coturn/certs/ (e em cada renovação Let\'s Encrypt).' : ''})}
      <div class="col-sm-4"></div>
      ${t.tls_source === 'files' ? fld('turn', 'cert', 'cert', 'text', {col: 'col-sm-6', ph: '/etc/letsencrypt/live/…/fullchain.pem'}) + fld('turn', 'pkey', 'pkey', 'text', {col: 'col-sm-6', ph: '/etc/letsencrypt/live/…/privkey.pem'}) : ''}
      <div class="col-12"><h6 class="mt-2 mb-0">Avançado</h6></div>
      ${fld('turn', 'config_path', 'Ficheiro de configuração', 'text', {col: 'col-sm-4'})}
      ${fld('turn', 'service', 'Serviço systemd', 'text', {col: 'col-sm-4'})}
      ${fld('turn', 'extra', 'Opções extra (linhas do turnserver.conf)', 'area', {ph: 'total-quota=100\nuser-quota=12\nno-tcp-relay'})}
    </div>${saveBar()}
    ${t.enabled ? `<hr><h6>Usar nos clientes</h6>
      <div class="bk-meta mb-1">${t.mtx_ice && D.server.webrtc.enabled ? (D.server.webrtc.turn_url ? 'O MediaMTX usa o TURN definido manualmente no separador WebRTC (limpa-o para usar este).' : 'O MediaMTX deste servidor anuncia este TURN aos browsers automaticamente.') : ''} Para outras aplicações (RTCPeerConnection):</div>
      <pre class="bk-code">${esc('new RTCPeerConnection({ iceServers: ' + ice + ' })')}</pre>
      <div class="bk-meta">Teste: <a href="https://webrtc.github.io/samples/src/content/peerconnection/trickle-ice/" target="_blank" rel="noopener">Trickle ICE</a> — tem de aparecer um candidato <code>relay</code>.</div>` : ''}`;
  }
  function webrtcUsers() {
    const users = D.users.filter(u => u.services.includes('webrtc'));
    const rulesOf = u => D.acls.filter(a => a.service === 'webrtc' && (a.subject_type === 'all' || (a.subject_type === 'user' && +a.subject_id === +u.id) || (a.subject_type === 'group' && u.groups.includes(+a.subject_id))));
    const anon = D.acls.filter(a => a.service === 'webrtc' && a.subject_type === 'anon');
    return `<div class="d-flex align-items-center justify-content-between"><div><h6 class="mb-0">Utilizadores WebRTC</h6>
        <div class="bk-meta">Quem pode ver (WHEP / RTSP / HLS) ou publicar (WHIP / RTSP / OBS) streams neste MediaMTX. A password é a do utilizador.</div></div>
        <button class="btn btn-sm btn-outline-primary" data-act="wuser-new"><i class="bi bi-person-plus"></i> Utilizador WebRTC</button></div>
      <table class="table table-sm bk-table mt-2"><thead><tr><th>Utilizador</th><th>Acessos</th><th>Password</th><th></th></tr></thead><tbody>
      ${users.map(u => { const r = rulesOf(u);
        return `<tr class="${+u.enabled ? '' : 'text-muted'}"><td><strong>${esc(u.username)}</strong> ${+u.is_admin ? '<span class="badge bg-danger">admin</span>' : ''} ${+u.enabled ? '' : '<span class="badge bg-secondary">desactivado</span>'}<div class="bk-meta">${esc(u.description || '')}</div></td>
        <td>${+u.is_admin ? '<span class="bk-meta">tudo (admin)</span>' : r.length ? r.map(a => `<span class="badge ${a.access === 'read' ? 'bg-success' : 'bg-primary'} me-1" title="${a.subject_type === 'user' ? 'regra do utilizador' : a.subject_type === 'group' ? 'via grupo ' + esc(gname(a.subject_id)) : 'regra para todos'}">${esc(ACC.webrtc[a.access] || a.access)}: ${a.target === '*' ? 'todos' : esc(a.target) + (+a.subtree ? '/…' : '')}</span>`).join('')
          : '<span class="text-warning-emphasis small">sem acessos — não entra no MediaMTX</span>'}</td>
        <td>${u.can_view_pass ? `<span class="bk-pw" data-uid="${u.id}">••••••••</span><button class="btn btn-sm btn-link p-0 ms-1" data-act="pw-show" data-id="${u.id}"><i class="bi bi-eye"></i></button><button class="btn btn-sm btn-link p-0 ms-1" data-act="pw-copy" data-id="${u.id}"><i class="bi bi-clipboard"></i></button>` : u.pass_set_at ? '🔒' : '<span class="text-danger small">sem password</span>'}</td>
        <td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-primary" data-act="acl-new" data-svc="webrtc" data-subject="user:${u.id}" title="Dar acesso"><i class="bi bi-shield-plus"></i></button>
          <button class="btn btn-sm btn-outline-secondary" data-act="user-edit" data-id="${u.id}"><i class="bi bi-pencil"></i></button></td></tr>`; }).join('') || '<tr><td colspan="4" class="bk-meta">Nenhum utilizador com WebRTC.</td></tr>'}
      ${anon.length ? `<tr><td><i class="bi bi-incognito"></i> <em>Anónimos</em></td><td colspan="3">${anon.map(a => `<span class="badge bg-success me-1">${esc(ACC.webrtc[a.access])}: ${a.target === '*' ? 'todos' : esc(a.target)}</span>`).join('')}</td></tr>` : ''}
      </tbody></table>
      ${D.server.webrtc.raw_mode ? '<div class="small text-warning-emphasis">Modo avançado activo: estes utilizadores não são aplicados (usa o YAML).</div>' : ''}`;
  }
  async function saveCfg() {
    const s = D.server, cfg = {mqtt: Object.assign({}, s.mqtt), webrtc: Object.assign({}, s.webrtc), turn: Object.assign({}, s.turn)};
    document.querySelectorAll('#bkPane [data-sec]').forEach(el => {
      cfg[el.dataset.sec][el.dataset.k] = el.type === 'checkbox' ? el.checked : el.type === 'number' ? +el.value : el.value;
    });
    const m = cfg.mqtt;
    const enc = [m.port_tls && !s.mqtt.port_tls && `${m.port} (mqtts://)`, m.ws_enabled && m.ws_tls && !s.mqtt.ws_tls && `${m.ws_port} (wss://)`].filter(Boolean);
    if (m.enabled && enc.length && !confirm(`Cifrar ${enc.length > 1 ? 'as portas' : 'a porta'} ${enc.join(' e ')}? Depois de aplicar, os clientes que ligam sem TLS deixam de conseguir ligar até serem reconfigurados.`)) return;
    try { await api('save_server', Object.assign({id: s.id}, cfg)); await openServer(s.id, true); flash('Guardado. Falta aplicar no servidor.'); } catch (e) { toastErr(e); }
  }
  function flash(t) {
    const d = document.createElement('div');
    d.className = 'alert alert-success py-1 px-2 small position-fixed'; d.style.cssText = 'right:16px;bottom:16px;z-index:2000';
    d.textContent = t; document.body.appendChild(d); setTimeout(() => d.remove(), 2500);
  }

  // Utilizadores e grupos
  const gname = id => (D.groups.find(g => +g.id === +id) || {}).name || '?';
  const uname = id => (D.users.find(u => +u.id === +id) || {}).username || '?';
  function paneUsers() {
    return `<div class="d-flex align-items-center justify-content-between"><h6 class="mb-0">Utilizadores <span class="bk-meta">(cada um pode existir no MQTT, no WebRTC e/ou no TURN)</span></h6>
        <button class="btn btn-sm btn-outline-primary" data-act="user-new"><i class="bi bi-person-plus"></i> Utilizador</button></div>
      <table class="table table-sm bk-table mt-2"><thead><tr><th>Utilizador</th><th>Descrição</th><th>Grupos</th><th>Password</th><th></th></tr></thead><tbody>
      ${D.users.map(u => `<tr class="${+u.enabled ? '' : 'text-muted'}"><td><strong>${esc(u.username)}</strong> ${svcBadge(u)} ${+u.is_admin ? '<span class="badge bg-danger">admin</span>' : ''} ${+u.enabled ? '' : '<span class="badge bg-secondary">desactivado</span>'}</td>
        <td class="bk-meta">${esc(u.description || '')}</td><td>${u.groups.map(g => `<span class="badge bg-light text-dark border">${esc(gname(g))}</span>`).join(' ')}</td>
        <td class="bk-meta">${u.pass_set_at ? `<span class="bk-pw" data-uid="${u.id}">${u.can_view_pass ? '••••••••' : 'definida ' + esc(u.pass_set_at.slice(0, 10))}</span>
          ${u.can_view_pass ? `<button class="btn btn-sm btn-link p-0 ms-1" data-act="pw-show" data-id="${u.id}" title="Ver password"><i class="bi bi-eye"></i></button><button class="btn btn-sm btn-link p-0 ms-1" data-act="pw-copy" data-id="${u.id}" title="Copiar password"><i class="bi bi-clipboard"></i></button>` : '<span class="ms-1" title="Definida antes de o PK guardar passwords — define uma nova para a poderes ver">🔒</span>'}` : '<span class="text-danger">sem password</span>'}</td>
        <td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-secondary" data-act="user-edit" data-id="${u.id}"><i class="bi bi-pencil"></i></button> <button class="btn btn-sm btn-outline-danger" data-act="user-del" data-id="${u.id}"><i class="bi bi-trash"></i></button></td></tr>`).join('') || '<tr><td colspan="5" class="bk-meta">Sem utilizadores.</td></tr>'}
      </tbody></table>
      <div class="d-flex align-items-center justify-content-between mt-4"><h6 class="mb-0">Grupos <span class="bk-meta">(para dar os mesmos acessos a vários utilizadores)</span></h6>
        <button class="btn btn-sm btn-outline-primary" data-act="group-new"><i class="bi bi-plus"></i> Grupo</button></div>
      <table class="table table-sm bk-table mt-2"><thead><tr><th>Grupo</th><th>Descrição</th><th>Membros</th><th></th></tr></thead><tbody>
      ${D.groups.map(g => `<tr><td><strong>${esc(g.name)}</strong></td><td class="bk-meta">${esc(g.description || '')}</td>
        <td>${D.users.filter(u => u.groups.includes(+g.id)).map(u => esc(u.username)).join(', ') || '<span class="bk-meta">—</span>'}</td>
        <td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-secondary" data-act="group-edit" data-id="${g.id}"><i class="bi bi-pencil"></i></button> <button class="btn btn-sm btn-outline-danger" data-act="group-del" data-id="${g.id}"><i class="bi bi-trash"></i></button></td></tr>`).join('') || '<tr><td colspan="4" class="bk-meta">Sem grupos.</td></tr>'}
      </tbody></table>`;
  }
  const SVC_LBL = {mqtt: ['diagram-3', 'MQTT'], webrtc: ['camera-video', 'WebRTC'], turn: ['globe2', 'TURN']};
  const svcBadge = u => u.services.map(x => `<span class="badge bg-light text-dark border"><i class="bi bi-${(SVC_LBL[x] || [])[0]}"></i> ${esc((SVC_LBL[x] || [, x])[1])}</span>`).join(' ');
  function genPass() {
    const a = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789', b = new Uint32Array(20);
    crypto.getRandomValues(b); return Array.from(b, x => a[x % a.length]).join('');
  }
  function userForm(u, preset) {
    u = u || Object.assign({enabled: 1, groups: [], services: ['mqtt', 'webrtc']}, preset || {});
    modal(u.id ? 'Editar utilizador' : 'Novo utilizador', `
      <div class="row g-2">
        <div class="col-sm-5"><label class="form-label">Utilizador *</label><input class="form-control" name="username" value="${esc(u.username || '')}" required pattern="[A-Za-z0-9_.@-]+" autocapitalize="off" spellcheck="false"></div>
        <div class="col-sm-7"><label class="form-label">Descrição</label><input class="form-control" name="description" value="${esc(u.description || '')}" placeholder="ex: robot AgRob, dashboard, câmara 1"></div>
        <div class="col-12"><label class="form-label">${u.id ? 'Nova password (vazio = mantém)' : 'Password *'}</label>
          <div class="input-group"><input class="form-control font-monospace" name="password" minlength="8" ${u.id ? '' : 'required'} autocomplete="new-password">
          <button type="button" class="btn btn-outline-secondary" data-gen>Gerar</button><button type="button" class="btn btn-outline-secondary" data-copypw title="Copiar"><i class="bi bi-clipboard"></i></button></div>
          <div class="form-text">${u.can_view_pass ? '<a href="#" data-pwform>Ver a password actual</a> · ' : ''}Fica guardada cifrada no PK e pode ser vista depois na lista de utilizadores.</div></div>
        <div class="col-12"><label class="form-label">Serviços</label><div>
          <label class="me-3 small"><input type="checkbox" name="svc" value="mqtt" ${u.services.includes('mqtt') ? 'checked' : ''}> <i class="bi bi-diagram-3"></i> MQTT (mosquitto)</label>
          <label class="me-3 small"><input type="checkbox" name="svc" value="webrtc" ${u.services.includes('webrtc') ? 'checked' : ''}> <i class="bi bi-camera-video"></i> WebRTC (MediaMTX)</label>
          <label class="me-3 small"><input type="checkbox" name="svc" value="turn" ${u.services.includes('turn') ? 'checked' : ''}> <i class="bi bi-globe2"></i> TURN (coturn)</label></div></div>
        ${u.id ? '' : `<div class="col-12" id="uQuick"><label class="form-label">Acesso WebRTC inicial <span class="bk-meta">(opcional — mais regras em Acessos)</span></label>
          <div class="input-group input-group-sm"><select class="form-select" name="webrtc_access" style="max-width:200px"><option value="">— nenhum —</option>
            <option value="read" ${u.quick === 'read' ? 'selected' : ''}>Ver</option><option value="publish" ${u.quick === 'publish' ? 'selected' : ''}>Publicar</option><option value="readpublish" ${u.quick === 'readpublish' ? 'selected' : ''}>Ver e publicar</option></select>
            <input class="form-control font-monospace" name="webrtc_path" list="bkPathsU" placeholder="caminho (vazio = todos), ex: robots/agrob">
            <datalist id="bkPathsU">${D.paths.map(p => `<option value="${esc(p.name)}">`).join('')}</datalist></div></div>`}
        <div class="col-12"><label class="form-label">Grupos</label><div>${D.groups.map(g => `<label class="me-3 small"><input type="checkbox" name="groups" value="${g.id}" ${u.groups.includes(+g.id) ? 'checked' : ''}> ${esc(g.name)}</label>`).join('') || '<span class="bk-meta">Sem grupos (cria em Utilizadores → Grupos).</span>'}</div></div>
        <div class="col-sm-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="enabled" id="uEn" ${+u.enabled ? 'checked' : ''}><label class="form-check-label small" for="uEn">Activo</label></div></div>
        <div class="col-sm-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="is_admin" id="uAd" ${+u.is_admin ? 'checked' : ''}><label class="form-check-label small" for="uAd">Administrador (acesso a tudo)</label></div></div>
      </div>`, async f => {
        await api('user_save', {server_id: D.server.id, id: u.id || 0, username: f.username.value, description: f.description.value, password: f.password.value,
          enabled: f.enabled.checked, is_admin: f.is_admin.checked, groups: [...f.querySelectorAll('[name=groups]:checked')].map(x => +x.value),
          services: [...f.querySelectorAll('[name=svc]:checked')].map(x => x.value),
          webrtc_access: f.webrtc_access && f.querySelector('[name=svc][value=webrtc]').checked ? f.webrtc_access.value : '', webrtc_path: f.webrtc_path ? f.webrtc_path.value : ''});
      });
    const f = $('#bkModalForm');
    const q = f.querySelector('#uQuick'), wb = f.querySelector('[name=svc][value=webrtc]');
    if (q) { const t = () => q.style.display = wb.checked ? '' : 'none'; wb.onchange = t; t(); }
    f.querySelector('[data-gen]').onclick = () => { f.password.value = genPass(); f.password.type = 'text'; };
    f.querySelector('[data-copypw]').onclick = () => navigator.clipboard?.writeText(f.password.value);
    const pf = f.querySelector('[data-pwform]');
    if (pf) pf.onclick = async e => { e.preventDefault(); try { pf.outerHTML = `<code class="user-select-all">${esc(await getPass(u.id))}</code>`; } catch (er) { toastErr(er); } };
  }
  const getPass = async id => (await api('user_password', {server_id: D.server.id, id})).password;
  function groupForm(g) {
    g = g || {};
    modal(g.id ? 'Editar grupo' : 'Novo grupo', `
      <div class="row g-2">
        <div class="col-sm-5"><label class="form-label">Nome *</label><input class="form-control" name="name" value="${esc(g.name || '')}" required pattern="[A-Za-z0-9_.@-]+"></div>
        <div class="col-sm-7"><label class="form-label">Descrição</label><input class="form-control" name="description" value="${esc(g.description || '')}"></div>
        <div class="col-12"><label class="form-label">Membros</label><div>${D.users.map(u => `<label class="me-3 small"><input type="checkbox" name="members" value="${u.id}" ${u.groups.includes(+g.id) ? 'checked' : ''}> ${esc(u.username)}</label>`).join('') || '<span class="bk-meta">Sem utilizadores.</span>'}</div></div>
      </div>`, async f => {
        await api('group_save', {server_id: D.server.id, id: g.id || 0, name: f.name.value, description: f.description.value,
          members: [...f.querySelectorAll('[name=members]:checked')].map(x => +x.value)});
      });
  }

  // Tópicos (árvore)
  function paneTopics() {
    const tree = {};
    D.topics.forEach(t => { let n = tree; t.path.split('/').forEach(p => { n[p] = n[p] || {_: {}}; n = n[p]._; }); });
    const byPath = Object.fromEntries(D.topics.map(t => [t.path, t]));
    const aclCount = p => D.acls.filter(a => a.service === 'mqtt' && (a.target === p || (+a.subtree && (p + '/').startsWith(a.target.replace(/\/?#$/, '') + '/')))).length;
    const walk = (node, prefix) => '<ul>' + Object.keys(node).sort().map(k => {
      const p = prefix ? prefix + '/' + k : k, t = byPath[p];
      return `<li><div class="bk-node"><span class="bk-topic">${esc(k)}</span>${t ? `<span class="bk-meta">${esc(t.description || '')}</span>` : '<span class="bk-meta fst-italic">(nível)</span>'}
        ${aclCount(p) ? `<span class="badge bg-light text-dark border" title="regras de acesso que cobrem este tópico">${aclCount(p)} acesso(s)</span>` : ''}
        <span class="bk-node-act">
          <button class="btn btn-sm btn-link p-0" data-act="topic-new" data-parent="${esc(p)}" title="Subtópico"><i class="bi bi-plus-circle"></i></button>
          <button class="btn btn-sm btn-link p-0" data-act="acl-new" data-target="${esc(p)}" title="Dar acesso"><i class="bi bi-shield-plus"></i></button>
          ${t ? `<button class="btn btn-sm btn-link p-0" data-act="topic-edit" data-id="${t.id}"><i class="bi bi-pencil"></i></button><button class="btn btn-sm btn-link p-0 text-danger" data-act="topic-del" data-id="${t.id}"><i class="bi bi-trash"></i></button>` : ''}
        </span></div>${walk(node[k]._, p)}</li>`;
    }).join('') + '</ul>';
    return `<div class="d-flex align-items-center justify-content-between"><div><h6 class="mb-0">Árvore de tópicos</h6>
        <div class="bk-meta">Documenta os tópicos e subtópicos usados neste broker. Os acessos dão-se em <a href="#" data-tab="acls">Acessos</a> (com <code>+</code> e <code>#</code>).</div></div>
        <button class="btn btn-sm btn-outline-primary" data-act="topic-new"><i class="bi bi-plus"></i> Tópico</button></div>
      <div class="bk-tree mt-2">${D.topics.length ? walk(tree, '') : '<div class="bk-meta">Ainda sem tópicos. Ex: <code>robots/agrob/telemetria</code>.</div>'}</div>`;
  }
  function topicForm(t, parent) {
    t = t || {path: parent ? parent + '/' : ''};
    modal(t.id ? 'Editar tópico' : 'Novo tópico', `
      <label class="form-label">Tópico *</label><input class="form-control font-monospace" name="path" value="${esc(t.path)}" required placeholder="robots/agrob/telemetria">
      <div class="form-text">Os níveis intermédios aparecem automaticamente na árvore.</div>
      <label class="form-label mt-2">Descrição</label><input class="form-control" name="description" value="${esc(t.description || '')}" placeholder="formato da mensagem, frequência, quem publica…">`,
      async f => { await api('topic_save', {server_id: D.server.id, id: t.id || 0, path: f.path.value, description: f.description.value}); });
  }

  // Acessos
  function subjLabel(a) {
    return a.subject_type === 'all' ? '<i class="bi bi-people-fill"></i> Todos os utilizadores'
      : a.subject_type === 'anon' ? '<i class="bi bi-incognito"></i> Anónimos'
      : a.subject_type === 'group' ? '<i class="bi bi-collection"></i> ' + esc(gname(a.subject_id))
      : '<i class="bi bi-person"></i> ' + esc(uname(a.subject_id));
  }
  const ACC = {mqtt: {read: 'Ler (subscrever)', write: 'Escrever (publicar)', readwrite: 'Ler e escrever', deny: 'Negar'}, webrtc: {read: 'Ver', publish: 'Publicar', readpublish: 'Ver e publicar'}};
  function aclTarget(a) {
    if (a.service === 'mqtt') return esc(a.target) + (+a.subtree && a.target !== '#' && !a.target.endsWith('/#') ? '<span class="text-primary">/#</span>' : '');
    return a.target === '*' ? '<em>todos os caminhos</em>' : esc(a.target) + (+a.subtree ? '<span class="text-primary">/…</span>' : '');
  }
  function paneAcls() {
    const tbl = svc => {
      const rows = D.acls.filter(a => a.service === svc);
      return `<table class="table table-sm bk-table"><thead><tr><th>Quem</th><th>${svc === 'mqtt' ? 'Tópico' : 'Caminho'}</th><th>Acesso</th><th></th></tr></thead><tbody>
        ${rows.map(a => `<tr><td>${subjLabel(a)}</td><td class="bk-topic">${aclTarget(a)}</td>
          <td><span class="badge ${a.access === 'deny' ? 'bg-danger' : a.access.includes('write') || a.access.includes('publish') ? 'bg-primary' : 'bg-success'}">${esc(ACC[svc][a.access] || a.access)}</span></td>
          <td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-secondary" data-act="acl-edit" data-id="${a.id}"><i class="bi bi-pencil"></i></button> <button class="btn btn-sm btn-outline-danger" data-act="acl-del" data-id="${a.id}"><i class="bi bi-trash"></i></button></td></tr>`).join('') || `<tr><td colspan="4" class="bk-meta">Sem regras.</td></tr>`}
        </tbody></table>`;
    };
    return `<div class="alert alert-light border small mb-3">Sem regra, um utilizador não tem acesso (excepto os marcados como <strong>admin</strong>).
        Nos tópicos MQTT: <code>+</code> = um nível, <code>#</code> = tudo abaixo; "incluir subtópicos" acrescenta <code>/#</code>.
        <code>%u</code> = nome do utilizador (ex: <code>robots/%u/#</code> dá a cada robot só o seu ramo); <code>%c</code> = client id, só em regras para "Todos".</div>
      <div class="d-flex align-items-center justify-content-between"><h6 class="mb-0"><i class="bi bi-diagram-3"></i> MQTT</h6><button class="btn btn-sm btn-outline-primary" data-act="acl-new" data-svc="mqtt"><i class="bi bi-plus"></i> Regra MQTT</button></div>
      ${tbl('mqtt')}
      <div class="d-flex align-items-center justify-content-between mt-3"><h6 class="mb-0"><i class="bi bi-camera-video"></i> WebRTC / streams</h6><button class="btn btn-sm btn-outline-primary" data-act="acl-new" data-svc="webrtc"><i class="bi bi-plus"></i> Regra WebRTC</button></div>
      ${tbl('webrtc')}
      <button class="btn btn-sm btn-outline-secondary mt-2" data-act="preview"><i class="bi bi-file-earmark-code"></i> Ver ficheiros que vão ser gerados</button>
      <div id="bkPreview" class="mt-2"></div>`;
  }
  function aclForm(a, svc, target, subject) {
    const [pst, psid] = (subject || 'user:').split(':');
    a = a || {service: svc || 'mqtt', subject_type: pst, subject_id: psid ? +psid : null, subtree: 1, access: 'read', target: target || ''};
    const opts = (svcName) => Object.entries(ACC[svcName]).map(([k, l]) => `<option value="${k}" ${a.access === k ? 'selected' : ''}>${l}</option>`).join('');
    modal(a.id ? 'Editar acesso' : 'Novo acesso', `
      <div class="row g-2">
        <div class="col-sm-4"><label class="form-label">Serviço</label><select class="form-select" name="service"><option value="mqtt" ${a.service === 'mqtt' ? 'selected' : ''}>MQTT</option><option value="webrtc" ${a.service === 'webrtc' ? 'selected' : ''}>WebRTC</option></select></div>
        <div class="col-sm-8"><label class="form-label">Quem</label><select class="form-select" name="subject">
          <optgroup label="Utilizadores">${D.users.map(u => `<option value="user:${u.id}" ${a.subject_type === 'user' && +a.subject_id === +u.id ? 'selected' : ''}>${esc(u.username)}</option>`).join('')}</optgroup>
          <optgroup label="Grupos">${D.groups.map(g => `<option value="group:${g.id}" ${a.subject_type === 'group' && +a.subject_id === +g.id ? 'selected' : ''}>${esc(g.name)}</option>`).join('')}</optgroup>
          <optgroup label="Especiais"><option value="all:" ${a.subject_type === 'all' ? 'selected' : ''}>Todos os utilizadores</option><option value="anon:" ${a.subject_type === 'anon' ? 'selected' : ''}>Anónimos (sem autenticação)</option></optgroup>
        </select></div>
        <div class="col-sm-8"><label class="form-label" id="aTgtL">Tópico</label><input class="form-control font-monospace" name="target" value="${esc(a.target === '*' ? '' : a.target)}" list="bkTargets" required>
          <datalist id="bkTargets"></datalist></div>
        <div class="col-sm-4"><label class="form-label">Acesso</label><select class="form-select" name="access"></select></div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="subtree" id="aSub" ${+a.subtree ? 'checked' : ''}><label class="form-check-label small" for="aSub">Incluir subtópicos / sub-caminhos</label></div></div>
      </div>`, async f => {
        const [st, sid] = f.subject.value.split(':');
        await api('acl_save', {server_id: D.server.id, id: a.id || 0, service: f.service.value, subject_type: st, subject_id: sid ? +sid : null,
          target: f.target.value, subtree: f.subtree.checked, access: f.access.value});
      });
    const f = $('#bkModalForm');
    const sync = () => {
      const s = f.service.value;
      f.access.innerHTML = opts(s);
      $('#aTgtL').textContent = s === 'mqtt' ? 'Tópico (ex: robots/+/estado, sensores/#)' : 'Caminho (vazio = todos)';
      f.target.required = s === 'mqtt';
      $('#bkTargets').innerHTML = (s === 'mqtt' ? D.topics.map(t => t.path) : D.paths.map(p => p.name)).map(x => `<option value="${esc(x)}">`).join('');
    };
    f.service.onchange = sync; sync();
    if (!a.id && !D.users.length && !D.groups.length) f.subject.value = 'all:';
  }

  // Caminhos WebRTC
  function pathForm(p) {
    p = p || {source: 'publisher'};
    modal(p.id ? 'Editar caminho' : 'Novo caminho', `
      <div class="row g-2">
        <div class="col-sm-5"><label class="form-label">Caminho *</label><input class="form-control font-monospace" name="name" value="${esc(p.name || '')}" required placeholder="robots/agrob/cam1"></div>
        <div class="col-sm-7"><label class="form-label">Fonte</label><input class="form-control font-monospace" name="source" value="${esc(p.source)}" placeholder="publisher ou rtsp://…"></div>
        <div class="col-sm-6"><div class="form-check"><input class="form-check-input" type="checkbox" name="on_demand" id="pOd" ${+p.on_demand ? 'checked' : ''}><label class="form-check-label small" for="pOd">Ligar à fonte só quando alguém está a ver</label></div></div>
        <div class="col-sm-6"><div class="form-check"><input class="form-check-input" type="checkbox" name="record" id="pRec" ${+p.record ? 'checked' : ''}><label class="form-check-label small" for="pRec">Gravar (usa a pasta de gravações)</label></div></div>
        <div class="col-12"><label class="form-label">Notas</label><input class="form-control" name="notes" value="${esc(p.notes || '')}"></div>
      </div>`, async f => {
        await api('path_save', {server_id: D.server.id, id: p.id || 0, name: f.name.value, source: f.source.value, on_demand: f.on_demand.checked, record: f.record.checked, notes: f.notes.value});
      });
  }

  // Instalação e notas
  function cmdBlock(label, cmd) { return `<div class="small fw-semibold mt-2">${label}</div><div class="bk-cmd"><code>${esc(cmd)}</code><button class="btn btn-sm btn-outline-secondary" data-copy="${esc(cmd)}"><i class="bi bi-clipboard"></i></button></div>`; }
  function paneInstall() {
    const s = D.server;
    return `<div class="row g-3"><div class="col-lg-7">
      ${s.installer_url ? `<div class="border rounded p-3 bg-light mb-3">
        <h6><i class="bi bi-link-45deg"></i> Emparelhar o servidor</h6>
        <ol class="small mb-1">
          <li>Instalador Python (código de uso único, válido até <strong>${esc(s.pair_expires)}</strong>):
            <a class="btn btn-sm btn-primary ms-1" href="${esc(s.installer_url)}" download="pk_broker_agent.py"><i class="bi bi-download"></i> pk_broker_agent.py</a></li>
          <li>No servidor (Linux com systemd, precisa de <code>sudo</code>):
            ${cmdBlock('Mosquitto e MediaMTX já instalados', s.cmd_install)}
            ${cmdBlock('Instalar também mosquitto (apt) e MediaMTX (GitHub)', s.cmd_install_deps)}</li>
          <li>Quando ficar <span class="bk-dot on"></span> Online, define utilizadores e acessos e carrega em <strong>Aplicar configuração</strong>.</li>
        </ol>
        <div class="bk-meta">O agente corre como serviço <code>pk-broker-agent</code> e arranca com a máquina. Só escreve nas pastas e só reinicia os serviços listados em <code>/etc/pk-broker/agent.json</code> (definido no servidor, não no PK).</div>
      </div>` : ''}
      <form id="bkInfoForm">
        <label class="form-label small mb-0">Nome</label><input class="form-control mb-2" name="name" value="${esc(s.name)}" maxlength="120">
        <label class="form-label small mb-0">Notas</label><textarea class="form-control mb-2" name="notes" rows="7" placeholder="Onde está, IP/DNS, portas abertas na firewall, quem usa…">${esc(s.notes)}</textarea>
        <label class="form-label small mb-0">Outros serviços a gerir (reiniciar / logs)</label><input class="form-control mb-1 font-monospace" name="extra_services" value="${esc(s.extra_services)}" placeholder="nginx">
        <div class="form-text">Também têm de estar em <code>allowed_services</code> no servidor.</div>
        <button class="btn btn-primary btn-sm mt-2">Guardar</button>
      </form>
    </div><div class="col-lg-5">
      <h6>Agente</h6>
      <div class="small">${s.paired ? `Emparelhado em ${esc(s.paired_at)} · v${esc(s.agent_version || '?')}` : 'Não emparelhado'}</div>
      <div class="d-flex flex-wrap gap-2 mt-2">
        ${s.paired ? (s.update_requested ? '<span class="small">⏳ Actualização pedida</span>' : `<button class="btn btn-sm ${s.outdated ? 'btn-warning' : 'btn-outline-secondary'}" data-act="update"><i class="bi bi-arrow-up-circle"></i> Atualizar agente (v${esc(LATEST)})</button>`) : ''}
        ${s.can_manage ? `<button class="btn btn-sm btn-outline-primary" data-act="repair"><i class="bi bi-arrow-repeat"></i> ${s.paired ? 'Re-emparelhar' : 'Novo código'}</button>` : ''}
        ${s.can_manage && s.paired ? '<button class="btn btn-sm btn-outline-warning" data-act="revoke"><i class="bi bi-slash-circle"></i> Revogar</button>' : ''}
        ${s.can_manage ? '<button class="btn btn-sm btn-outline-danger" data-act="delete"><i class="bi bi-trash"></i> Apagar servidor</button>' : ''}
      </div>
      ${s.update_msg ? `<div class="bk-meta mt-1">${esc(s.update_msg)}</div>` : ''}
      <div class="bk-meta mt-3">Dono: ${esc(s.owner)}</div>
    </div></div>`;
  }

  // ── Modal genérico ────────────────────────────────────────────
  let modalSubmit = null;
  function modal(title, html, onSubmit) {
    $('#bkModalTitle').textContent = title;
    $('#bkModalBody').innerHTML = html;
    modalSubmit = onSubmit;
    bootstrap.Modal.getOrCreateInstance($('#bkModal')).show();
  }
  $('#bkModalForm').addEventListener('submit', async ev => {
    ev.preventDefault();
    const btn = $('#bkModalOk'); btn.disabled = true;
    try { await modalSubmit(ev.target); bootstrap.Modal.getInstance($('#bkModal')).hide(); await openServer(D.server.id, true); }
    catch (e) { toastErr(e); } finally { btn.disabled = false; }
  });

  // ── Eventos ───────────────────────────────────────────────────
  app.addEventListener('submit', async ev => {
    if (ev.target.id !== 'bkInfoForm') return;
    ev.preventDefault();
    const f = ev.target;
    try { await api('save_server', {id: D.server.id, name: f.name.value, notes: f.notes.value, extra_services: f.extra_services.value}); await openServer(D.server.id, true); flash('Guardado.'); } catch (e) { toastErr(e); }
  });
  document.addEventListener('click', async ev => {
    const cp = ev.target.closest('[data-copy]');
    if (cp) { navigator.clipboard?.writeText(cp.dataset.copy); cp.innerHTML = '<i class="bi bi-check2"></i>'; setTimeout(() => cp.innerHTML = '<i class="bi bi-clipboard"></i>', 1500); return; }
    if (!ev.target.closest('#bkApp')) return;
    const tab = ev.target.closest('[data-tab]');
    if (tab) { ev.preventDefault(); TAB = tab.dataset.tab; render(); return; }
    const card = ev.target.closest('[data-open]');
    if (card && !ev.target.closest('[data-act]')) return openServer(+card.dataset.open);
    const b = ev.target.closest('[data-act]');
    if (!b) return;
    const s = D && D.server, id = +b.dataset.id;
    const find = (arr) => arr.find(x => +x.id === id);
    try {
      switch (b.dataset.act) {
        case 'new':
          modal('Novo servidor MQTT / WebRTC', `<label class="form-label">Nome *</label><input class="form-control" name="name" required placeholder="ex: Broker laboratório">
            <label class="form-label mt-2">Notas</label><textarea class="form-control" name="notes" rows="3" placeholder="Onde está, IP/DNS, para que serve…"></textarea>`,
            async f => { const r = await api('create', {name: f.name.value, notes: f.notes.value}); D = {server: {id: r.id}}; TAB = 'instalacao'; });
          break;
        case 'back': history.replaceState(null, '', location.pathname + location.search); showList(); break;
        case 'apply':
          await api('apply', {id: s.id}); await openServer(s.id, true); flash('Configuração enviada — o agente aplica em segundos.'); break;
        case 'restart':
          if (!confirm(`Reiniciar ${b.dataset.svc}? Os clientes ligados vão perder a ligação momentaneamente.`)) return;
          runCommand('restart', b.dataset.svc); break;
        case 'logs': runCommand('logs', b.dataset.svc); break;
        case 'reapply': runCommand('reapply', ''); break;
        case 'update': case 'update-cancel':
          await api('update_agent', {id: s.id, cancel: b.dataset.act === 'update-cancel'}); await openServer(s.id, true); break;
        case 'save-cfg': saveCfg(); break;
        case 'cert-upload': certForm(); break;
        case 'acme-form': acmeForm(); break;
        case 'acme-renew': runCommand('acme_renew', ''); break;
        case 'acme-off':
          if (!confirm("Deixar de usar o Let's Encrypt? O certificado instalado fica no servidor, mas o PK deixa de o actualizar.")) return;
          await api('acme_save', {id: s.id, disable: true}); await openServer(s.id, true); break;
        case 'cert-del':
          if (!confirm('Deixar de gerir o certificado no PK? Os ficheiros já instalados no servidor ficam como estão.')) return;
          await api('cert_delete', {id: s.id}); await openServer(s.id, true); break;
        case 'user-new': userForm(); break;
        case 'user-edit': userForm(find(D.users)); break;
        case 'pw-show': {
          const el = document.querySelector(`.bk-pw[data-uid="${id}"]`);
          if (el.dataset.shown) { el.textContent = '••••••••'; delete el.dataset.shown; b.innerHTML = '<i class="bi bi-eye"></i>'; break; }
          el.innerHTML = `<code class="user-select-all">${esc(await getPass(id))}</code>`; el.dataset.shown = 1; b.innerHTML = '<i class="bi bi-eye-slash"></i>';
          break;
        }
        case 'pw-copy':
          await navigator.clipboard.writeText(await getPass(id)); b.innerHTML = '<i class="bi bi-check2"></i>'; setTimeout(() => b.innerHTML = '<i class="bi bi-clipboard"></i>', 1500); break;
        case 'user-del': if (confirm('Apagar o utilizador e os seus acessos?')) { await api('user_delete', {server_id: s.id, id}); await openServer(s.id, true); } break;
        case 'group-new': groupForm(); break;
        case 'group-edit': groupForm(find(D.groups)); break;
        case 'group-del': if (confirm('Apagar o grupo e os acessos dados ao grupo?')) { await api('group_delete', {server_id: s.id, id}); await openServer(s.id, true); } break;
        case 'topic-new': topicForm(null, b.dataset.parent); break;
        case 'topic-edit': topicForm(find(D.topics)); break;
        case 'topic-del': if (confirm('Remover o tópico da árvore? (os acessos mantêm-se)')) { await api('topic_delete', {server_id: s.id, id}); await openServer(s.id, true); } break;
        case 'acl-new': aclForm(null, b.dataset.svc || 'mqtt', b.dataset.target, b.dataset.subject); break;
        case 'wuser-new': userForm(null, {services: ['webrtc'], quick: 'read'}); break;
        case 'tuser-new': userForm(null, {services: ['turn']}); break;
        case 'turn-secret': {
          const el = $('#bkTurnSecret');
          el.textContent = el.dataset.shown ? '••••••••' : s.turn.secret; el.dataset.shown = el.dataset.shown ? '' : 1; break;
        }
        case 'turn-regen':
          if (!confirm('Gerar um segredo novo? As aplicações que usam o segredo actual deixam de conseguir credenciais até serem actualizadas.')) return;
          await api('save_server', {id: s.id, turn: Object.assign({}, s.turn, {secret: ''})}); await openServer(s.id, true); flash('Segredo novo guardado. Falta aplicar no servidor.'); break;
        case 'acl-edit': aclForm(find(D.acls)); break;
        case 'acl-del': if (confirm('Apagar esta regra?')) { await api('acl_delete', {server_id: s.id, id}); await openServer(s.id, true); } break;
        case 'path-new': pathForm(); break;
        case 'path-edit': pathForm(find(D.paths)); break;
        case 'path-del': if (confirm('Apagar este caminho?')) { await api('path_delete', {server_id: s.id, id}); await openServer(s.id, true); } break;
        case 'preview': {
          const p = await api('preview', null, {id: s.id});
          const files = Object.assign({}, p.mosquitto ? p.mosquitto.files : {}, p.mediamtx ? p.mediamtx.files : {}, p.coturn ? p.coturn.files : {});
          $('#bkPreview').innerHTML = Object.entries(files).map(([n, t]) => `<div class="small fw-semibold mt-2">${esc(n)}</div><pre class="bk-code">${esc(t)}</pre>`).join('');
          break;
        }
        case 'repair':
          if (!confirm('Gerar um novo instalador? O agente actual deixa de conseguir ligar até ser emparelhado de novo.')) return;
          await api('repair', {id: s.id}); TAB = 'instalacao'; await openServer(s.id, true); break;
        case 'revoke':
          if (!confirm('Revogar o acesso deste servidor ao PK? O agente pára.')) return;
          await api('revoke', {id: s.id}); await openServer(s.id, true); break;
        case 'delete':
          if (!confirm('Apagar este servidor do PK (utilizadores, acessos, tópicos)? A configuração já escrita no servidor mantém-se.')) return;
          await api('delete', {id: s.id}); showList(); break;
      }
    } catch (e) { toastErr(e); }
  });
  const m = location.hash.match(/server=(\d+)/);
  if (m) openServer(+m[1]); else showList();
})();
</script>
