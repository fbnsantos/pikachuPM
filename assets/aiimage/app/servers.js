// AI Image → Servers: servidores emparelhados, emparelhamento e monitorização.
(function () {
  const A = window.AIIMG, esc = A.esc;
  let el = null;

  function metricsHtml(s) {
    const m = s.metrics;
    if (!m || !s.paired) return '';
    const n = m.cores || 1, out = [];
    if (m.cpu_pct != null) out.push(A.row('CPU', m.cpu_pct, m.cpu_pct + '%'));
    if (m.load) out.push(`<div class="ai-meta" title="load average 1/5/15 min · ${n} CPU">média 1/5/15 min: ${m.load.map(l => Math.round(Math.min(100, l / n * 100)) + '%').join(' · ')}</div>`);
    if (m.mem) { const p = (1 - m.mem.available / m.mem.total) * 100; out.push(A.row('Memória', p, A.gb(m.mem.total - m.mem.available) + ' / ' + A.gb(m.mem.total))); }
    (m.gpus || []).forEach((g, i) => {
      out.push(A.row('GPU ' + i, g.util, (g.util ?? '?') + '%' + (g.temp != null ? ' · ' + g.temp + '°' : '')));
      if (g.mem_total) out.push(A.row('VRAM ' + i, g.mem_used / g.mem_total * 100, (g.mem_used / 1024).toFixed(1) + ' / ' + (g.mem_total / 1024).toFixed(0) + ' GB'));
    });
    if (m.gpus && m.gpus.length) out.push(`<div class="ai-meta">${m.gpus.map(g => esc(g.name)).join(', ')}</div>`);
    if (m.disk) out.push(`<div class="ai-meta"><i class="bi bi-device-hdd"></i> ${A.gb(m.disk.free)} livres de ${A.gb(m.disk.total)}</div>`);
    const busy = s.runtime?.busy;
    if (busy?.busy) out.push(`<div class="small"><span class="badge bg-primary"><i class="bi bi-lightning-charge"></i> ocupado</span> <span class="ai-meta">${busy.jobs} trabalho(s) · ${busy.gpu_procs} processo(s) na GPU</span></div>`);
    return out.join('');
  }
  function verBadge(s) {
    if (!s.paired || !s.agent_version) return '';
    const v = s.release_version || s.agent_version;
    if (s.proto < 2) return `<span class="badge bg-secondary" title="Agente antigo (sem releases assinadas); migra quando houver uma release aprovada">v${esc(v)} · antigo</span>`;
    if (s.up_to_date) return `<span class="badge bg-light text-success border">v${esc(v)}</span>`;
    if (s.failed_version) return `<span class="badge bg-danger">v${esc(v)} · v${esc(s.failed_version)} falhou</span>`;
    if (s.target_version) return `<span class="badge bg-info text-dark">v${esc(v)} → v${esc(s.target_version)}</span>`;
    return `<span class="badge bg-light text-dark border">v${esc(v)}</span>`;
  }

  function render(container, data) {
    el = container.appendChild(document.createElement('div'));   // listeners presos a este div (o contentor é reutilizado)
    el.innerHTML = `
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div><h4><i class="bi bi-hdd-rack"></i> Servers</h4>
          <div class="ai-meta">Servidores/computadores ligados ao PK pelo agente Python (heartbeat a cada 30 s; não abre portas).</div></div>
        <button class="btn btn-primary" data-act="new"><i class="bi bi-link-45deg"></i> Emparelhar servidor</button>
      </div>
      <div id="aiSrvList"></div>`;
    el.addEventListener('click', onClick);
    onData(data);
  }
  function onData(data) {
    const box = el && el.querySelector('#aiSrvList');
    if (!box) return;
    const S = data.servers;
    if (!S.length) {
      box.innerHTML = '<div class="ai-empty">Ainda não há servidores emparelhados.<br><button class="btn btn-outline-primary btn-sm mt-2" data-act="new">Emparelhar o primeiro</button></div>';
      return;
    }
    box.innerHTML = '<div class="ai-grid">' + S.map(s => {
      const [cls, txt] = A.stateOf(s);
      return `<div class="ai-card">
        <h6><span class="ai-dot ${cls}" title="${esc(txt)}"></span>${esc(s.name)} <span class="ms-auto">${verBadge(s)}</span></h6>
        <div class="ai-meta">${esc(txt)}${s.paired ? ` · ${esc(s.agent_user || '')}@${esc(s.hostname || '?')}` : ''}${!s.mine ? ' · dono: ' + esc(s.owner) : ''}</div>
        ${s.online ? metricsHtml(s) : ''}
        <div class="ai-actions"><button class="btn btn-sm btn-outline-secondary" data-act="details" data-id="${s.id}">${s.paired ? '<i class="bi bi-info-circle"></i> Detalhes' : '<i class="bi bi-download"></i> Instalador'}</button>
          ${s.paired ? `<a class="btn btn-sm btn-link" href="#/updates?server=${s.id}"><i class="bi bi-clock-history"></i> Versões</a>` : ''}</div>
      </div>`;
    }).join('') + '</div>';
  }

  function pairingHtml(s) {
    if (!s.installer_url) return '';
    return `<div class="border rounded p-3 mb-3 bg-light">
      <h6><i class="bi bi-link-45deg"></i> Emparelhar este servidor</h6>
      <div class="small">Num terminal do servidor Linux${s.run_as ? ` (com <code>sudo</code>; o serviço corre como <strong>${esc(s.run_as)}</strong>)` : ''}. O código é de uso único, válido até <strong>${esc(s.pair_expires)}</strong>.</div>
      ${A.cmdBlock('Instalar como serviço (recomendado)', s.cmd_install)}
      ${A.cmdBlock('Só experimentar, em primeiro plano (Ctrl+C para parar)', s.cmd_run)}
      <div class="mt-2"><a class="btn btn-sm btn-outline-primary" href="${esc(s.installer_url)}" download="pk_aiimage_agent.py"><i class="bi bi-download"></i> pk_aiimage_agent.py</a></div>
      <div class="ai-meta mt-2">Requisitos: Linux com Python 3.6+ (sem pacotes extra; GPUs NVIDIA lidas com <code>nvidia-smi</code> se existir). Só faz pedidos HTTPS ao PK.</div>
    </div>`;
  }
  function openDetails(id) {
    const s = A.server(id);
    if (!s) return;
    const [cls, txt] = A.stateOf(s);
    const m = s.metrics || {};
    const body = A.modal(s.name, `
      ${pairingHtml(s)}
      <div class="row g-2 mb-3">
        <div class="col-sm-6"><div class="ai-meta">Estado</div><div><span class="ai-dot ${cls}"></span> ${esc(txt)}</div></div>
        ${s.paired ? `<div class="col-sm-6"><div class="ai-meta">Máquina</div><div>${esc(s.agent_user || '')}@${esc(s.hostname || '?')}</div></div>
        <div class="col-sm-6"><div class="ai-meta">Sistema</div><div>${esc(s.os || '—')}${m.python ? ' · Python ' + esc(m.python) : ''}</div></div>
        <div class="col-sm-6"><div class="ai-meta">Último IP</div><div>${esc(s.last_ip || '—')}</div></div>
        <div class="col-12"><div class="ai-meta">Agente</div><div class="d-flex flex-wrap gap-2 align-items-center">${verBadge(s)}
          <a href="#/updates?server=${s.id}" data-close="1" class="small">versões e histórico →</a></div></div>` : ''}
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
      <div class="ai-meta mt-2">Para desinstalar no servidor: <code>python3 ~/.local/share/pk-aiimage/pk_aiimage_agent.py --uninstall</code> (com <code>sudo … --user NOME</code> se foi instalado como serviço de sistema).</div>` : ''}`);
    body.onclick = onClick;
    const f = body.querySelector('#aiEditForm');
    f.addEventListener('submit', async ev => {
      ev.preventDefault();
      try {
        await A.api('update', {id: s.id, name: f.name.value, notes: f.notes.value, run_as: f.run_as.value});
        body.querySelector('#aiSaved').classList.remove('d-none');
        setTimeout(() => body.querySelector('#aiSaved')?.classList.add('d-none'), 2000);
        document.getElementById('aiModalTitle').textContent = f.name.value;
        await A.refresh();
        if (!s.paired) openDetails(s.id);
      } catch (e) { alert(e.message); }
    });
  }
  function openNew() {
    const body = A.modal('Emparelhar servidor', `<form id="aiNewForm">
        <label class="form-label small mb-0">Nome *</label>
        <input class="form-control mb-2" name="name" required maxlength="120" placeholder="ex: GPU do laboratório">
        <label class="form-label small mb-0">Notas</label>
        <textarea class="form-control mb-2" name="notes" rows="3" placeholder="Onde está, GPUs, para que serve…"></textarea>
        <label class="form-label small mb-0">Utilizador Linux do serviço (opcional)</label>
        <input class="form-control" name="run_as" maxlength="32" pattern="[a-z_][a-z0-9_.\\-]*" placeholder="vazio = quem corre o instalador" autocapitalize="off" spellcheck="false">
        <div class="form-text">Se definires, o instalador cria um serviço de sistema (com <code>sudo</code>) que corre como esse utilizador.</div>
        <div class="text-end mt-3"><button class="btn btn-primary">Criar e gerar instalador</button></div></form>`);
    const f = body.querySelector('#aiNewForm');
    f.addEventListener('submit', async ev => {
      ev.preventDefault();
      try {
        const r = await A.api('create', {name: f.name.value, notes: f.notes.value, run_as: f.run_as.value});
        await A.refresh();
        openDetails(r.server.id);
      } catch (e) { alert(e.message); }
    });
  }

  async function onClick(ev) {
    if (ev.target.closest('[data-close]')) { A.closeModal(); return; }
    const b = ev.target.closest('[data-act]');
    if (!b) return;
    const id = +b.dataset.id;
    try {
      switch (b.dataset.act) {
        case 'new': openNew(); break;
        case 'details': openDetails(id); break;
        case 'repair':
          if (!confirm('Gerar um novo instalador? Se o servidor já estiver ligado, o token actual deixa de funcionar.')) return;
          await A.api('repair', {id}); await A.refresh(); openDetails(id); break;
        case 'revoke':
          if (!confirm('Revogar o acesso deste servidor? O agente desliga-se e terá de ser emparelhado de novo.')) return;
          await A.api('revoke', {id}); await A.refresh(); openDetails(id); break;
        case 'delete':
          if (!confirm('Remover este servidor da lista do PK? O agente deixa de conseguir ligar (no servidor, desinstala-o com --uninstall).')) return;
          await A.api('delete', {id}); A.closeModal(); await A.refresh(); break;
      }
    } catch (e) { alert(e.message); }
  }

  A.register('servers', {render, onData, destroy() { el = null; }});
})();
