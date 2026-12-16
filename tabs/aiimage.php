<?php
// tabs/aiimage.php — AI image (Infraestrutura): servidores emparelhados + CPU do servidor do PK.
// Lógica em api/aiimage.php; agente em assets/aiimage/pk_aiimage_agent.py (actualiza-se sozinho quando muda).
?>
<style>
.ai-wrap { max-width: 1400px; }
.ai-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(320px, 1fr)); gap:12px; }
.ai-card { border:1px solid #dee2e6; border-radius:10px; padding:14px; background:#fff; display:flex; flex-direction:column; gap:6px; }
.ai-card h6 { margin:0; font-weight:600; display:flex; align-items:center; gap:8px; }
.ai-dot { width:10px; height:10px; border-radius:50%; display:inline-block; flex:none; }
.ai-dot.on { background:#198754; box-shadow:0 0 0 3px rgba(25,135,84,.2); }
.ai-dot.off { background:#adb5bd; }
.ai-dot.wait { background:#ffc107; }
.ai-meta { color:#6c757d; font-size:.85em; }
.ai-bar { height:6px; background:#e9ecef; border-radius:3px; overflow:hidden; }
.ai-bar > div { height:100%; background:#0d6efd; }
.ai-bar > div.warn { background:#fd7e14; }
.ai-bar > div.bad { background:#dc3545; }
.ai-row { display:grid; grid-template-columns:70px 1fr 90px; gap:8px; align-items:center; font-size:.85em; }
.ai-actions { margin-top:auto; display:flex; gap:6px; flex-wrap:wrap; }
.ai-empty { padding:40px; text-align:center; color:#6c757d; border:1px dashed #ced4da; border-radius:10px; }
.ai-cmd { display:flex; gap:6px; }
.ai-cmd code { flex:1; display:block; background:#1e1e1e; color:#d4d4d4; padding:8px 10px; border-radius:6px; font-size:.82em; word-break:break-all; white-space:pre-wrap; }
.ai-pk { border:1px solid #dee2e6; border-radius:10px; padding:10px 14px; background:#f8f9fa; display:flex; flex-wrap:wrap; gap:18px; align-items:center; }
.ai-pk .ai-avg { min-width:120px; }
.ai-pk .ai-avg b { font-size:1.15em; }
</style>

<div class="ai-wrap">
  <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
    <div>
      <h4 class="mb-0"><i class="bi bi-image"></i> AI image</h4>
      <div class="ai-meta">Servidores/computadores ligados ao PK por um agente Python. O agente actualiza-se sozinho sempre que o script muda no PK.</div>
    </div>
    <button class="btn btn-primary" id="aiNewBtn"><i class="bi bi-link-45deg"></i> Emparelhar servidor</button>
  </div>
  <div id="aiPk" class="ai-pk mb-3"><span class="ai-meta">Servidor do PK: a carregar…</span></div>
  <div id="aiList"><div class="ai-meta">A carregar…</div></div>
</div>

<div class="modal fade" id="aiNewModal" tabindex="-1">
  <div class="modal-dialog">
    <form class="modal-content" id="aiNewForm">
      <div class="modal-header"><h5 class="modal-title">Emparelhar servidor</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <label class="form-label small mb-0">Nome *</label>
        <input class="form-control mb-2" name="name" required maxlength="120" placeholder="ex: GPU do laboratório">
        <label class="form-label small mb-0">Notas</label>
        <textarea class="form-control mb-2" name="notes" rows="3" placeholder="Onde está, GPUs, para que serve…"></textarea>
        <label class="form-label small mb-0">Utilizador Linux do serviço (opcional)</label>
        <input class="form-control" name="run_as" maxlength="32" pattern="[a-z_][a-z0-9_.\-]*" placeholder="vazio = quem corre o instalador" autocapitalize="off" spellcheck="false">
        <div class="form-text">Se definires, o instalador cria um serviço de sistema (com <code>sudo</code>) que corre como esse utilizador.</div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary">Criar e gerar instalador</button></div>
    </form>
  </div>
</div>

<div class="modal fade" id="aiDevModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header"><h5 class="modal-title" id="aiDevTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body" id="aiDevBody"></div>
    </div>
  </div>
</div>

<script>
(function () {
  const API = 'api/aiimage.php';
  const $ = s => document.querySelector(s);
  const app = $('.ai-wrap');
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  let SERVERS = [], LATEST = '';

  async function api(action, body, params) {
    const q = new URLSearchParams(Object.assign({action}, params || {}));
    const opt = body ? {method:'POST', headers:{'Content-Type':'application/json','X-PK-AIImage':'1'}, body: JSON.stringify(body)} : {};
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
  const gb = b => b == null ? '?' : (b / 1073741824).toFixed(b >= 107374182400 ? 0 : 1) + ' GB';
  const lvl = p => p >= 90 ? 'bad' : p >= 70 ? 'warn' : '';
  const bar = p => `<div class="ai-bar"><div class="${lvl(p)}" style="width:${Math.max(0, Math.min(100, p || 0))}%"></div></div>`;
  const row = (label, pct, txt) => `<div class="ai-row"><span class="ai-meta">${label}</span>${bar(pct)}<span class="text-end">${txt}</span></div>`;

  function pkHtml(c) {
    if (!c) return '<span class="ai-meta"><i class="bi bi-hdd-rack"></i> Servidor do PK: média de CPU indisponível (só em Linux).</span>';
    const labels = ['1 min', '5 min', '15 min'];
    return `<div><i class="bi bi-hdd-rack"></i> <strong>Servidor do PK</strong><div class="ai-meta">${c.cores} CPU · carga média do kernel</div></div>
      ${c.pct.map((p, i) => `<div class="ai-avg"><div class="ai-meta">CPU ${labels[i]}</div><b>${p}%</b> <span class="ai-meta">(${c.load[i]})</span>${bar(p)}</div>`).join('')}
      ${c.mem ? `<div class="ai-avg"><div class="ai-meta">Memória</div><b>${Math.round((1 - c.mem.available / c.mem.total) * 100)}%</b> <span class="ai-meta">de ${gb(c.mem.total)}</span>${bar((1 - c.mem.available / c.mem.total) * 100)}</div>` : ''}
      <span class="ai-meta ms-auto" title="Média de processos a correr ou à espera de CPU (load average), dividida pelo número de CPUs">${esc(c.at.slice(11))}</span>`;
  }

  function stateOf(s) {
    if (!s.paired) return ['wait', 'À espera de emparelhamento'];
    return s.online ? ['on', 'Online'] : ['off', 'Offline · visto há ' + ago(s.last_seen)];
  }
  function verBadge(s) {
    if (!s.paired || !s.agent_version) return '';
    if (s.up_to_date) return `<span class="badge bg-light text-success border" title="${esc(s.update_msg || '')}">v${esc(s.agent_version)} · actualizado</span>`;
    if (s.update_failed) return `<span class="badge bg-danger" title="${esc(s.update_msg || '')}">actualização falhou</span>`;
    return `<span class="badge bg-info text-dark" title="Aplica-se no próximo heartbeat (≤30 s) quando estiver online">v${esc(s.agent_version)} → v${esc(LATEST)} a actualizar…</span>`;
  }
  function metricsHtml(s) {
    const m = s.metrics;
    if (!m || !s.paired) return '';
    const n = m.cores || 1, out = [];
    if (m.cpu_pct != null) out.push(row('CPU', m.cpu_pct, m.cpu_pct + '%'));
    if (m.load) out.push(`<div class="ai-meta" title="load average 1/5/15 min · ${n} CPU">média 1/5/15 min: ${m.load.map(l => Math.round(Math.min(100, l / n * 100)) + '%').join(' · ')}</div>`);
    if (m.mem) { const p = (1 - m.mem.available / m.mem.total) * 100; out.push(row('Memória', p, gb(m.mem.total - m.mem.available) + ' / ' + gb(m.mem.total))); }
    (m.gpus || []).forEach((g, i) => {
      out.push(row('GPU ' + i, g.util, (g.util ?? '?') + '%' + (g.temp != null ? ' · ' + g.temp + '°' : '')));
      if (g.mem_total) out.push(row('VRAM ' + i, g.mem_used / g.mem_total * 100, (g.mem_used / 1024).toFixed(1) + ' / ' + (g.mem_total / 1024).toFixed(0) + ' GB'));
    });
    if (m.gpus && m.gpus.length) out.push(`<div class="ai-meta">${m.gpus.map(g => esc(g.name)).join(', ')}</div>`);
    if (m.disk) out.push(`<div class="ai-meta"><i class="bi bi-device-hdd"></i> ${gb(m.disk.free)} livres de ${gb(m.disk.total)}</div>`);
    return out.join('');
  }

  async function load() {
    try {
      const j = await api('list');
      SERVERS = j.servers; LATEST = j.latest_version;
      $('#aiPk').innerHTML = pkHtml(j.pk_cpu);
      render();
    } catch (e) {
      $('#aiList').innerHTML = '<div class="alert alert-danger">' + esc(e.message) + '</div>';
    }
  }
  function render() {
    if (!SERVERS.length) {
      $('#aiList').innerHTML = '<div class="ai-empty">Ainda não há servidores emparelhados.<br><button class="btn btn-outline-primary btn-sm mt-2" data-act="new">Emparelhar o primeiro</button></div>';
      return;
    }
    $('#aiList').innerHTML = '<div class="ai-grid">' + SERVERS.map(s => {
      const [cls, txt] = stateOf(s);
      return `<div class="ai-card">
        <h6><span class="ai-dot ${cls}" title="${esc(txt)}"></span>${esc(s.name)} <span class="ms-auto">${verBadge(s)}</span></h6>
        <div class="ai-meta">${esc(txt)}${s.paired ? ` · ${esc(s.agent_user || '')}@${esc(s.hostname || '?')}` : ''}${!s.mine ? ' · dono: ' + esc(s.owner) : ''}</div>
        ${s.online ? metricsHtml(s) : ''}
        <div class="ai-actions"><button class="btn btn-sm btn-outline-secondary" data-act="details" data-id="${s.id}">${s.paired ? '<i class="bi bi-info-circle"></i> Detalhes' : '<i class="bi bi-download"></i> Instalador'}</button></div>
      </div>`;
    }).join('') + '</div>';
  }

  function cmdBlock(label, cmd) {
    return `<div class="small fw-semibold mt-2">${label}</div>
      <div class="ai-cmd"><code>${esc(cmd)}</code><button class="btn btn-sm btn-outline-secondary" data-copy="${esc(cmd)}" title="Copiar"><i class="bi bi-clipboard"></i></button></div>`;
  }
  function pairingHtml(s) {
    if (!s.installer_url) return '';
    return `<div class="border rounded p-3 mb-3 bg-light">
      <h6><i class="bi bi-link-45deg"></i> Emparelhar este servidor</h6>
      <div class="small">Num terminal do servidor Linux${s.run_as ? ` (com <code>sudo</code>; o serviço corre como <strong>${esc(s.run_as)}</strong>)` : ''}. O código é de uso único, válido até <strong>${esc(s.pair_expires)}</strong>.</div>
      ${cmdBlock('Instalar como serviço (recomendado)', s.cmd_install)}
      ${cmdBlock('Só experimentar, em primeiro plano (Ctrl+C para parar)', s.cmd_run)}
      <div class="mt-2"><a class="btn btn-sm btn-outline-primary" href="${esc(s.installer_url)}" download="pk_aiimage_agent.py"><i class="bi bi-download"></i> pk_aiimage_agent.py</a></div>
      <div class="ai-meta mt-2">Requisitos: Linux com Python 3.6+ (sem pacotes extra; GPUs NVIDIA lidas com <code>nvidia-smi</code> se existir). Só faz pedidos HTTPS ao PK.</div>
    </div>`;
  }
  function openDetails(id) {
    const s = SERVERS.find(x => x.id == id);
    if (!s) return;
    const [cls, txt] = stateOf(s);
    const m = s.metrics || {};
    $('#aiDevTitle').textContent = s.name;
    $('#aiDevBody').innerHTML = `
      ${pairingHtml(s)}
      <div class="row g-2 mb-3">
        <div class="col-sm-6"><div class="ai-meta">Estado</div><div><span class="ai-dot ${cls}"></span> ${esc(txt)}</div></div>
        ${s.paired ? `<div class="col-sm-6"><div class="ai-meta">Máquina</div><div>${esc(s.agent_user || '')}@${esc(s.hostname || '?')}</div></div>
        <div class="col-sm-6"><div class="ai-meta">Sistema</div><div>${esc(s.os || '—')}${m.python ? ' · Python ' + esc(m.python) : ''}</div></div>
        <div class="col-sm-6"><div class="ai-meta">Último IP</div><div>${esc(s.last_ip || '—')}</div></div>
        <div class="col-12"><div class="ai-meta">Agente</div><div class="d-flex flex-wrap gap-2 align-items-center">${verBadge(s)}
          ${s.update_msg ? `<span class="small ai-meta">${esc(s.update_msg)}</span>` : ''}
          ${s.update_failed && s.can_manage ? `<button class="btn btn-sm btn-outline-warning" data-act="retry" data-id="${s.id}"><i class="bi bi-arrow-repeat"></i> Tentar de novo</button>` : ''}</div></div>` : ''}
      </div>
      <form id="aiEditForm">
        <label class="form-label small mb-0">Nome</label>
        <input class="form-control mb-2" name="name" value="${esc(s.name)}" maxlength="120" ${s.can_manage ? '' : 'disabled'}>
        <label class="form-label small mb-0">Notas</label>
        <textarea class="form-control mb-2" name="notes" rows="4" ${s.can_manage ? '' : 'disabled'}>${esc(s.notes)}</textarea>
        <label class="form-label small mb-0">Utilizador Linux do serviço</label>
        <input class="form-control" name="run_as" value="${esc(s.run_as)}" maxlength="32" ${s.can_manage ? '' : 'disabled'} placeholder="vazio = quem corre o instalador" autocapitalize="off" spellcheck="false">
        <div class="form-text">Só afecta instalações novas (re-emparelhar).</div>
        ${s.can_manage ? '<button class="btn btn-primary btn-sm mt-2">Guardar</button> <span class="small text-success d-none" id="aiSaved">Guardado</span>' : ''}
      </form>
      ${s.can_manage ? `<hr><div class="d-flex flex-wrap gap-2">
        <button class="btn btn-sm btn-outline-primary" data-act="repair" data-id="${s.id}"><i class="bi bi-arrow-repeat"></i> ${s.paired ? 'Re-emparelhar (novo instalador)' : 'Gerar novo código'}</button>
        ${s.paired ? `<button class="btn btn-sm btn-outline-warning" data-act="revoke" data-id="${s.id}"><i class="bi bi-slash-circle"></i> Revogar acesso</button>` : ''}
        <button class="btn btn-sm btn-outline-danger" data-act="delete" data-id="${s.id}"><i class="bi bi-trash"></i> Remover da lista</button>
      </div>
      <div class="ai-meta mt-2">Para desinstalar no servidor: <code>python3 ~/.local/share/pk-aiimage/pk_aiimage_agent.py --uninstall</code> (com <code>sudo … --user NOME</code> se foi instalado como serviço de sistema).</div>` : ''}`;
    bootstrap.Modal.getOrCreateInstance($('#aiDevModal')).show();
    const f = $('#aiEditForm');
    f.addEventListener('submit', async ev => {
      ev.preventDefault();
      try {
        await api('update', {id: s.id, name: f.name.value, notes: f.notes.value, run_as: f.run_as.value});
        $('#aiSaved').classList.remove('d-none');
        setTimeout(() => $('#aiSaved')?.classList.add('d-none'), 2000);
        $('#aiDevTitle').textContent = f.name.value;
        await load();
        if (!s.paired) openDetails(s.id);
      } catch (e) { alert(e.message); }
    });
  }

  document.addEventListener('click', async ev => {
    const cp = ev.target.closest('[data-copy]');
    if (cp && cp.closest('#aiDevModal')) {
      navigator.clipboard?.writeText(cp.dataset.copy).then(() => { cp.innerHTML = '<i class="bi bi-check2"></i>'; setTimeout(() => cp.innerHTML = '<i class="bi bi-clipboard"></i>', 1500); });
      return;
    }
    const b = ev.target.closest('[data-act]');
    if (!b || !b.closest('.ai-wrap, #aiDevModal')) return;
    const id = +b.dataset.id;
    try {
      switch (b.dataset.act) {
        case 'new': $('#aiNewBtn').click(); break;
        case 'details': openDetails(id); break;
        case 'retry': await api('retry_update', {id}); await load(); openDetails(id); break;
        case 'repair':
          if (!confirm('Gerar um novo instalador? Se o servidor já estiver ligado, o token actual deixa de funcionar.')) return;
          await api('repair', {id}); await load(); openDetails(id); break;
        case 'revoke':
          if (!confirm('Revogar o acesso deste servidor? O agente desliga-se e terá de ser emparelhado de novo.')) return;
          await api('revoke', {id}); await load(); openDetails(id); break;
        case 'delete':
          if (!confirm('Remover este servidor da lista do PK? O agente deixa de conseguir ligar (no servidor, desinstala-o com --uninstall).')) return;
          await api('delete', {id}); bootstrap.Modal.getInstance($('#aiDevModal'))?.hide(); load(); break;
      }
    } catch (e) { alert(e.message); }
  });

  $('#aiNewBtn').addEventListener('click', () => { $('#aiNewForm').reset(); bootstrap.Modal.getOrCreateInstance($('#aiNewModal')).show(); });
  $('#aiNewForm').addEventListener('submit', async ev => {
    ev.preventDefault();
    const f = ev.target;
    try {
      const r = await api('create', {name: f.name.value, notes: f.notes.value, run_as: f.run_as.value});
      bootstrap.Modal.getInstance($('#aiNewModal')).hide();
      await load();
      openDetails(r.server.id);
    } catch (e) { alert(e.message); }
  });

  load();
  // só actualiza com o separador visível e sem o modal aberto (pedido leve: lê a BD + /proc/loadavg)
  const timer = setInterval(() => {
    if (!document.body.contains(app)) return clearInterval(timer);
    if (!document.hidden && !$('#aiDevModal').classList.contains('show')) load();
  }, 20000);
})();
</script>
