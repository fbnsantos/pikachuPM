// AI Image → Installations: o que está instalado em cada servidor (agente, release, Python, sistema).
(function () {
  const A = window.AIIMG, esc = A.esc;
  let el = null;

  function render(container, data) {
    el = container.appendChild(document.createElement('div'));
    onData(data);
  }
  function onData(d) {
    if (!el) return;
    const P = d.servers.filter(s => s.paired);
    el.innerHTML = `
      <h4><i class="bi bi-box-seam"></i> Installations</h4>
      <div class="ai-meta mb-3">Agente instalado em cada servidor. Para emparelhar um servidor novo vai a <a href="#/servers">Servers</a>; versões e actualizações em <a href="#/updates">Agent Updates</a>.</div>
      ${P.length ? `<div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th>Servidor</th><th>Agente</th><th>Release</th><th>Sistema</th><th>Python</th><th>Utilizador</th><th>Emparelhado</th></tr></thead><tbody>
        ${P.map(s => `<tr>
          <td><span class="ai-dot ${A.stateOf(s)[0]}"></span> ${esc(s.name)}<div class="ai-meta">${esc(s.hostname || '')}</div></td>
          <td>v${esc(s.agent_version || '?')}${s.proto < 2 ? ' <span class="badge bg-secondary">antigo</span>' : ''}</td>
          <td>${s.release_version ? 'v' + esc(s.release_version) : '—'} ${s.proto >= 2 ? (s.signed ? '<i class="bi bi-patch-check text-success" title="Release assinada"></i>' : '<span class="ai-meta">sem assinatura</span>') : ''}</td>
          <td class="small">${esc(s.os || '')}</td>
          <td class="small">${esc(s.metrics?.python || '')}</td>
          <td class="small">${esc(s.agent_user || '')}</td>
          <td class="small">${esc(s.paired_at || '')}</td></tr>`).join('')}</tbody></table></div>` : '<div class="ai-empty">Sem servidores emparelhados.</div>'}
      <div class="ai-stat mt-3 small">
        <div class="fw-semibold mb-1">Estrutura no servidor</div>
        <div><code>~/.local/share/pk-aiimage/pk_aiimage_agent.py</code> — supervisor (o que o serviço <code>pk-aiimage-agent</code> arranca)</div>
        <div><code>~/.local/share/pk-aiimage/releases/&lt;versão&gt;/</code> — releases instaladas (actual + anterior, para rollback); <code>current</code> aponta para a actual</div>
        <div><code>~/.local/share/pk-aiimage/jobs/</code> — registo dos trabalhos do worker</div>
        <div><code>~/.config/pk-aiimage/agent.json</code> — token e chave pública fixada · <code>state.json</code> — estado das releases</div>
        <div class="mt-1">Estado local: <code>python3 ~/.local/share/pk-aiimage/pk_aiimage_agent.py --status</code></div>
      </div>`;
  }

  A.register('installations', {render, onData, destroy() { el = null; }});
})();
