// AI Image → Agent Updates: releases assinadas, teste num servidor, aprovação, pausas e histórico por servidor.
(function () {
  const A = window.AIIMG, esc = A.esc;
  let el = null;
  const ST = {draft: ['secondary', 'rascunho'], testing: ['info', 'em teste'], approved: ['success', 'aprovada'], retired: ['dark', 'retirada']};
  const EV = {installed: 'instalada', healthy: 'saudável', rollback: 'rollback', failed: 'falhou', deferred: 'adiada', adopted: 'registada',
              paired: 'emparelhado', test: 'em teste', paused: 'suspenso', resumed: 'retomado', retry: 'nova tentativa', forced: 'instalação forçada', revoked: 'revogado', crash: 'terminou',
              pkginstalled: 'pacote instalado', pkgfailed: 'pacote falhou', pkgremoved: 'pacote desactivado',
              maintenance: 'manutenção', maint_off: 'fim da manutenção',
              install: 'receita ok', installfail: 'receita falhou', instreq: 'instalação pedida', instok: 'instalação aprovada'};
  const EVC = {healthy: 'success', rollback: 'danger', failed: 'danger', deferred: 'warning', installed: 'info', crash: 'danger',
               pkginstalled: 'info', pkgfailed: 'danger', pkgremoved: 'secondary', install: 'success', installfail: 'danger', instreq: 'warning', instok: 'info'};
  const PST = {draft: ['secondary', 'rascunho'], approved: ['success', 'aprovado'], retired: ['dark', 'retirado']};

  function srvState(s) {
    if (!s.paired) return '<span class="ai-meta">por emparelhar</span>';
    if (s.maintenance) return '<span class="badge bg-warning text-dark"><i class="bi bi-cone-striped"></i> em manutenção</span>';
    if (s.updates_paused) return '<span class="badge bg-secondary"><i class="bi bi-pause-fill"></i> suspenso</span>';
    if (s.proto < 2) return `<span class="badge bg-secondary" title="O agente 1.x migra para a release alvo pelo canal antigo (mantém o emparelhamento)">agente antigo</span> <span class="ai-meta">${s.target_version ? 'migra para v' + esc(s.target_version) + ' quando ligar' : esc(s.target_why)}</span>`;
    if (s.failed_version) return `<span class="badge bg-danger">v${esc(s.failed_version)} falhou</span>`;
    const rt = s.runtime?.release || {};
    if (rt.pending) return `<span class="badge bg-info text-dark">a verificar v${esc(rt.pending)}</span>`;
    if (rt.deferred && rt.deferred === s.target_version) return `<span class="badge bg-warning text-dark" title="Há treino/inferência em curso">adiada (ocupado)</span>`;
    if (s.up_to_date) return '<span class="badge bg-light text-success border">actualizado</span>';
    if (s.target_version) return `<span class="badge bg-info text-dark">a actualizar → v${esc(s.target_version)}</span>`;
    return `<span class="ai-meta">${esc(s.target_why)}</span>`;
  }

  function render(container, data, params) {
    el = container.appendChild(document.createElement('div'));
    el.addEventListener('click', onClick);
    el.addEventListener('change', onChange);
    onData(data);
    if (params.server) history(+params.server);
  }
  function onData(d) {
    if (!el) return;
    const admin = d.is_admin;
    const srvName = id => esc(A.server(id)?.name || ('#' + id));
    const paired = d.servers.filter(s => s.paired);
    el.innerHTML = `
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
        <div><h4><i class="bi bi-cloud-arrow-down"></i> Agent Updates</h4>
          <div class="ai-meta">Releases do agente assinadas (Ed25519). Uma release aprovada chega sozinha a todos os servidores; cada agente valida, instala, verifica a saúde e volta à versão anterior se falhar.</div></div>
        ${admin ? `<div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="aiGlobalPause" ${d.paused ? 'checked' : ''}>
          <label class="form-check-label" for="aiGlobalPause">Suspender todas as actualizações</label></div>` : (d.paused ? '<span class="badge bg-secondary">actualizações suspensas</span>' : '')}
      </div>
      ${d.paused ? '<div class="alert alert-secondary py-2 small"><i class="bi bi-pause-circle"></i> Actualizações suspensas: nenhum servidor recebe releases até retomares.</div>' : ''}
      <div class="ai-meta mb-3">Chave de assinatura: ${d.pubkey ? `<code>${esc(d.pubkey)}…</code>` : '<span class="text-danger">extensão sodium em falta</span>'} · ficheiros do agente no PK: <strong>v${esc(d.disk_version)}</strong>
        ${admin && d.disk_is_new ? ` <button class="btn btn-sm btn-primary ms-2" data-act="create"><i class="bi bi-plus-lg"></i> Criar release v${esc(d.disk_version)}</button>` : ''}
        ${admin && !d.disk_is_new ? ' <span class="ai-meta">(para uma release nova, sobe <code>VERSION</code> em assets/aiimage/pk_aiimage_agent.py)</span>' : ''}</div>

      <h6>Releases</h6>
      ${d.releases.length ? `<div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th>Versão</th><th>Estado</th><th>Verificações</th><th>Teste</th><th>Criada</th><th>Notas</th><th></th></tr></thead><tbody>
        ${d.releases.map(r => {
          const [c, t] = ST[r.status] || ['light', r.status];
          return `<tr>
            <td><strong>v${esc(r.version)}</strong>${r.urgent ? ' <span class="badge bg-danger" title="Instala mesmo com treino/inferência em curso (os processos não são terminados)">urgente</span>' : ''}<div class="ai-meta"><code title="sha256 do manifesto">${esc(r.sha.slice(0, 12))}</code></div></td>
            <td><span class="badge bg-${c}">${t}</span>${r.approved_at ? `<div class="ai-meta">${esc(r.approved_at)} · ${esc(r.approved_by || '')}</div>` : ''}</td>
            <td class="small">${checksHtml(r.checks)}</td>
            <td class="small">${r.canary_server_id ? srvName(r.canary_server_id) + ': ' : ''}${r.test_ok === true ? '<i class="bi bi-check-circle text-success"></i> ' : r.test_ok === false ? '<i class="bi bi-x-circle text-danger"></i> ' : ''}${esc(r.test_result || (r.status === 'draft' ? 'por testar' : ''))}</td>
            <td class="small">${esc(r.created_at)}<div class="ai-meta">${esc(r.created_by)}</div></td>
            <td class="small" style="max-width:260px">${esc(r.notes)}</td>
            <td class="text-end text-nowrap">${admin ? actions(r, paired) : ''}</td></tr>`;
        }).join('')}</tbody></table></div>` : '<div class="ai-empty mb-3">Ainda não há releases. Os agentes só se actualizam a partir de releases aprovadas.</div>'}

      ${packagesHtml(d, admin)}

      <h6 class="mt-3">Servidores</h6>
      ${paired.length ? `<div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th>Servidor</th><th>Instalada</th><th>Disponível</th><th>Estado</th><th>Última actualização / erro</th><th></th></tr></thead><tbody>
        ${paired.map(s => `<tr>
          <td><span class="ai-dot ${A.stateOf(s)[0]}"></span> ${esc(s.name)}</td>
          <td>v${esc(s.release_version || s.agent_version || '?')}${s.proto >= 2 && !s.signed ? ' <span class="ai-meta" title="Instalada pelo instalador/migração; o PK envia a versão assinada">(sem assinatura)</span>' : ''}</td>
          <td>${s.target_version ? 'v' + esc(s.target_version) + (s.target_version !== s.available_version ? ` <span class="ai-meta">(${esc(s.target_why)})</span>` : '')
                : s.available_version ? `<span class="ai-meta">v${esc(s.available_version)}</span>` : '—'}</td>
          <td>${srvState(s)}${pkgState(s)}</td>
          <td class="small">${lastHtml(s)}</td>
          <td class="text-end text-nowrap">
            <button class="btn btn-sm btn-link" data-act="history" data-id="${s.id}"><i class="bi bi-clock-history"></i> Histórico</button>
            ${s.can_manage && s.runtime?.release?.deferred && s.runtime.release.deferred === s.target_version ? `<button class="btn btn-sm btn-outline-danger" data-act="force" data-id="${s.id}" title="Instala já, sem esperar pelos trabalhos/GPU. Os processos em curso não são terminados; só o agente de comunicação reinicia.">Forçar instalação</button>` : ''}
            ${s.can_manage && s.failed_version ? `<button class="btn btn-sm btn-outline-warning" data-act="retry" data-id="${s.id}">Tentar de novo</button>` : ''}
            ${s.can_manage && pkgFailed(s).length ? `<button class="btn btn-sm btn-outline-warning" data-act="retrypkg" data-id="${s.id}">Repetir pacotes</button>` : ''}
            ${s.can_manage ? `<button class="btn btn-sm btn-outline-secondary" data-act="pause" data-id="${s.id}" data-p="${s.updates_paused ? 0 : 1}">${s.updates_paused ? '<i class="bi bi-play-fill"></i> Retomar' : '<i class="bi bi-pause-fill"></i> Suspender'}</button>` : ''}
          </td></tr>`).join('')}</tbody></table></div>` : '<div class="ai-meta">Sem servidores emparelhados.</div>'}
      <div class="ai-meta mt-2">Uma actualização normal espera que terminem os trabalhos do worker e os processos na GPU; uma release <em>urgente</em> instala na mesma, sem terminar esses processos (só o agente de comunicação reinicia).</div>`;
  }
  // Verificações obrigatórias feitas pelo PK ao criar (ficheiros completos e estáveis, nomes, placeholders, --selftest)
  function checksHtml(ck) {
    if (!ck) return '<span class="ai-meta" title="Criada antes das verificações obrigatórias">—</span>';
    const bad = ck.filter(c => !c.ok), skip = ck.filter(c => c.ok && /^não executado/.test(c.detail));
    const tip = esc(ck.map(c => (c.ok ? '✓ ' : '✗ ') + c.check + ': ' + c.detail).join('\n'));
    if (bad.length) return `<span class="badge bg-danger" title="${tip}">${bad.length} falharam</span>`;
    return `<span class="badge bg-light text-success border" title="${tip}"><i class="bi bi-shield-check"></i> ${ck.length - skip.length}/${ck.length}</span>${skip.length ? ` <span class="ai-meta" title="${tip}">(${skip.map(c => esc(c.check)).join(', ')} no agente)</span>` : ''}`;
  }
  function lastHtml(s) {
    const ok = s.last_ok, er = s.last_error;
    const recent = er && (!ok || er.at >= ok.at);
    return (ok ? `<div><span class="text-success">${esc(EV[ok.type] || ok.type)}</span>${ok.version ? ' v' + esc(ok.version) : ''} <span class="ai-meta">${esc(ok.at)}</span></div>` : '')
      + (er ? `<div class="${recent ? 'text-danger' : 'ai-meta'}" title="${esc(er.detail)}"><i class="bi bi-exclamation-triangle"></i> ${esc(EV[er.type] || er.type)}${er.version ? ' v' + esc(er.version) : ''}: ${esc(er.detail.slice(0, 90))}${er.detail.length > 90 ? '…' : ''} <span class="ai-meta">${esc(er.at)}</span></div>` : '')
      || '<span class="ai-meta">—</span>';
  }
  const pkgFailed = s => Object.entries(s.runtime?.packages || {}).filter(([, e]) => e.failed?.length).map(([n, e]) => n + ' ' + e.failed.join(', '));
  function pkgState(s) {
    const p = s.runtime?.packages;
    if (s.proto < 2 || !(s.runtime?.features || []).includes('packages')) return '';
    const act = Object.entries(p || {}).filter(([, e]) => e.active).map(([n, e]) => `${esc(n)} ${esc(e.version || '')}`);
    const f = pkgFailed(s);
    return `<div class="ai-meta">pacotes: ${act.length ? act.join(', ') : 'nenhum'}${f.length ? ` · <span class="text-danger">falharam: ${esc(f.join('; '))}</span>` : ''}</div>`;
  }
  function packagesHtml(d, admin) {
    const P = d.packages || [], disk = d.disk_packages || [];
    const newDisk = disk.filter(p => p.valid && p.is_new);
    return `<h6 class="mt-3">Pacotes <span class="ai-meta fw-normal">— módulos Python adicionais (plugins de processamento) para agentes 2.1+, assinados com a mesma chave; instalam-se sem reiniciar o agente</span></h6>
      ${admin && newDisk.length ? `<div class="mb-2">${newDisk.map(p => `<button class="btn btn-sm btn-primary me-1" data-act="pkgcreate" data-name="${esc(p.name)}"><i class="bi bi-plus-lg"></i> Criar pacote ${esc(p.name)} v${esc(p.version)}</button>`).join('')}</div>` : ''}
      ${disk.filter(p => !p.valid).map(p => `<div class="text-danger small">assets/aiimage/packages/${esc(p.name)}/package.json inválido</div>`).join('')}
      ${P.length ? `<div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th>Pacote</th><th>Estado</th><th>Plugins</th><th>Requisitos</th><th>Criado</th><th></th></tr></thead><tbody>
        ${P.map(p => { const [c, t] = PST[p.status] || ['light', p.status]; return `<tr>
          <td><strong>${esc(p.name)}</strong> v${esc(p.version)}<div class="ai-meta">${esc(p.description)} · ${p.files} ficheiro(s), ${(p.size / 1024).toFixed(0)} KB · <code title="sha256 do manifesto">${esc(p.sha.slice(0, 12))}</code></div></td>
          <td><span class="badge bg-${c}">${t}</span>${p.approved_at ? `<div class="ai-meta">${esc(p.approved_at)} · ${esc(p.approved_by || '')}</div>` : ''}<div>${checksHtml(p.checks)}</div></td>
          <td class="small">${p.plugins.map(x => `<code>${esc(p.name)}.${esc(x)}</code>`).join('<br>') || '—'}</td>
          <td class="small">${Object.entries(p.requires || {}).map(([k, v]) => `${esc(k)} ${esc(Array.isArray(v) ? v.join(' ') : v)}`).join('<br>')}</td>
          <td class="small">${esc(p.created_at)}<div class="ai-meta">${esc(p.created_by)}</div></td>
          <td class="text-end text-nowrap">${admin ? (p.status === 'draft' ? `<button class="btn btn-sm btn-success" data-act="pkgapprove" data-id="${p.id}"><i class="bi bi-check2"></i> Aprovar</button> ` : '')
            + (p.status !== 'retired' ? `<button class="btn btn-sm btn-outline-dark" data-act="pkgretire" data-id="${p.id}">Retirar</button>`
              : `<button class="btn btn-sm btn-outline-primary" data-act="pkgreactivate" data-id="${p.id}" title="Volta a rascunho: aprovar de novo"><i class="bi bi-arrow-counterclockwise"></i> Reactivar</button>`) : ''}</td></tr>`; }).join('')}
        </tbody></table></div>` : `<div class="ai-meta mb-2">Sem pacotes. Um pacote é uma pasta <code>assets/aiimage/packages/&lt;nome&gt;/</code> com <code>package.json</code> (ver AIIMAGE_ARCHITECTURE.md).</div>`}`;
  }
  function actions(r, paired) {
    const out = [];
    if (r.status === 'draft' || r.status === 'testing') {
      out.push(`<select class="form-select form-select-sm d-inline-block w-auto" data-test="${r.id}"><option value="">Testar em…</option>
        ${paired.map(s => `<option value="${s.id}" ${r.canary_server_id === s.id && r.status === 'testing' ? 'selected' : ''}>${esc(s.name)}${s.online ? '' : ' (offline)'}</option>`).join('')}</select>`);
      out.push(`<button class="btn btn-sm btn-success" data-act="approve" data-id="${r.id}" data-ok="${r.test_ok ? 1 : 0}"><i class="bi bi-check2"></i> Aprovar</button>`);
    }
    if (r.status !== 'retired') out.push(`<button class="btn btn-sm btn-outline-dark" data-act="retire" data-id="${r.id}" title="Os servidores voltam à aprovada anterior">Retirar</button>`);
    else out.push(`<button class="btn btn-sm btn-outline-primary" data-act="reactivate" data-id="${r.id}" title="Volta a rascunho: testar e aprovar de novo"><i class="bi bi-arrow-counterclockwise"></i> Reactivar</button>`);
    return out.join(' ');
  }

  async function history(id) {
    const s = A.server(id);
    const body = A.modal('Histórico de versões · ' + (s ? s.name : '#' + id), '<div class="ai-meta">A carregar…</div>');
    try {
      const h = (await A.api('history', null, {id})).history;
      const rt = s?.runtime?.release || {};
      body.innerHTML = `<div class="small mb-2">Em uso: <strong>v${esc(s?.release_version || '?')}</strong>${rt.previous ? ` · anterior (para rollback): v${esc(rt.previous)}` : ''}${rt.failed?.length ? ` · falhadas: ${rt.failed.map(esc).join(', ')}` : ''}</div>` +
        (h.length ? `<table class="table table-sm"><thead><tr><th>Quando</th><th>Evento</th><th>Versão</th><th>Detalhe</th></tr></thead><tbody>${h.map(e => `<tr>
          <td class="text-nowrap small">${esc(e.at)}</td><td><span class="badge bg-${EVC[e.type] || 'light text-dark border'}">${esc(EV[e.type] || e.type)}</span></td>
          <td class="small">${e.from_version && e.version && e.from_version !== e.version ? `v${esc(e.from_version)} → ` : ''}${e.version ? 'v' + esc(e.version) : ''}</td>
          <td class="small">${esc(e.detail)}</td></tr>`).join('')}</tbody></table>` : '<div class="ai-meta">Sem eventos.</div>');
    } catch (e) { body.innerHTML = '<div class="alert alert-danger">' + esc(e.message) + '</div>'; }
  }

  async function onChange(ev) {
    try {
      if (ev.target.id === 'aiGlobalPause') {
        await A.api('set_paused', {paused: ev.target.checked}); await A.refresh();
      } else if (ev.target.dataset.test && ev.target.value) {
        const s = A.server(ev.target.value);
        if (!confirm(`Instalar esta release em "${s.name}" para teste? Os outros servidores não a recebem até ser aprovada.`)) { ev.target.value = ''; return; }
        await A.api('release_test', {id: +ev.target.dataset.test, server_id: +ev.target.value}); await A.refresh();
      }
    } catch (e) { alert(e.message); A.refresh(); }
  }
  async function onClick(ev) {
    const b = ev.target.closest('[data-act]');
    if (!b) return;
    const id = +b.dataset.id;
    try {
      switch (b.dataset.act) {
        case 'create': {
          const notes = prompt('Notas da release v' + A.data.disk_version + ' (o que muda):', '');
          if (notes === null) return;
          await A.api('release_create', {notes}); break;
        }
        case 'approve': {
          const r = A.data.releases.find(x => x.id === id), tested = b.dataset.ok === '1';
          const body = A.modal('Aprovar v' + r.version, `<p>A release passa a ser distribuída automaticamente a <strong>todos</strong> os servidores (excepto os suspensos).</p>
            ${tested ? '' : '<div class="alert alert-warning py-2 small"><i class="bi bi-exclamation-triangle"></i> Ainda não passou o teste num servidor.</div>'}
            <div class="form-check"><input class="form-check-input" type="checkbox" id="aiUrgent"><label class="form-check-label" for="aiUrgent">Urgente: instalar mesmo com treino/inferência em curso (os processos não são terminados; só o agente de comunicação reinicia)</label></div>
            <div class="text-end mt-3"><button class="btn btn-success" id="aiApproveGo">${tested ? 'Aprovar' : 'Aprovar sem teste'}</button></div>`, 'sm');
          body.querySelector('#aiApproveGo').onclick = async () => {
            try {
              await A.api('release_approve', {id, force: !tested, urgent: body.querySelector('#aiUrgent').checked});
              A.closeModal(); await A.refresh();
            } catch (e) { alert(e.message); }
          };
          return;
        }
        case 'retire':
          if (!confirm('Retirar esta release? Os servidores que a têm voltam à release aprovada anterior.')) return;
          await A.api('release_retire', {id}); break;
        case 'reactivate':
          if (!confirm('Reactivar esta release? Volta a rascunho (o mesmo conteúdo assinado): depois testa-a num servidor ou aprova-a para voltar a ser distribuída.')) return;
          await A.api('release_reactivate', {id}); break;
        case 'pkgreactivate':
          if (!confirm('Reactivar este pacote? Volta a rascunho: depois aprova-o para voltar a ser instalado nos servidores.')) return;
          await A.api('package_reactivate', {id}); break;
        case 'history': history(id); return;
        case 'force': if (!confirm('Instalar já a release neste servidor, mesmo com trabalhos ou processos na GPU em curso?\n\nOs processos não são terminados; só o agente de comunicação reinicia.')) return; await A.api('force_update', {id}); break;
        case 'retry': await A.api('retry_update', {id}); break;
        case 'retrypkg': await A.api('retry_update', {id, packages: true}); break;
        case 'pkgcreate': {
          const notes = prompt('Notas do pacote ' + b.dataset.name + ' (o que muda):', '');
          if (notes === null) return;
          await A.api('package_create', {name: b.dataset.name, notes}); break;
        }
        case 'pkgapprove':
          if (!confirm('Aprovar este pacote? É instalado em todos os servidores com agente 2.1+ (excepto os suspensos). A versão anterior do mesmo pacote deixa de ser oferecida.')) return;
          await A.api('package_approve', {id}); break;
        case 'pkgretire':
          if (!confirm('Retirar este pacote? Se for a única versão aprovada, o pacote é desactivado nos servidores (os trabalhos em curso continuam).')) return;
          await A.api('package_retire', {id}); break;
        case 'pause': await A.api('server_pause', {id, paused: b.dataset.p === '1'}); break;
        default: return;
      }
      await A.refresh();
    } catch (e) { alert(e.message); }
  }

  A.register('updates', {render, onData, destroy() { el = null; }});
})();
