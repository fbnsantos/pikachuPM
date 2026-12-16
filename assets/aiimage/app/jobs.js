// AI Image → Jobs: trabalhos de treino/inferência reportados pelos agentes (lançados com pk_aiimage_worker.py).
(function () {
  const A = window.AIIMG, esc = A.esc;
  let el = null;
  const ST = {running: ['primary', 'a correr'], done: ['success', 'terminado'], failed: ['danger', 'erro'], lost: ['warning', 'perdido'], starting: ['info', 'a arrancar']};

  function render(container, data) {
    el = container.appendChild(document.createElement('div'));
    onData(data);
  }
  function onData(d) {
    if (!el) return;
    const jobs = d.servers.filter(s => s.paired).flatMap(s => (s.runtime?.jobs || []).map(j => Object.assign({server: s.name, online: s.online}, j)));
    jobs.sort((a, b) => (a.status === 'running' ? 0 : 1) - (b.status === 'running' ? 0 : 1) || (b.started || 0) - (a.started || 0));
    const worker = '~/.local/share/pk-aiimage/current/pk_aiimage_worker.py';
    el.innerHTML = `
      <h4><i class="bi bi-list-task"></i> Jobs</h4>
      <div class="ai-meta mb-3">Trabalhos de treino e inferência nos servidores. Correm em processos próprios, separados do agente: actualizar o agente não os interrompe, e uma actualização normal espera que terminem.</div>
      ${jobs.length ? `<div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th>Trabalho</th><th>Servidor</th><th>Estado</th><th>Início</th><th>Duração</th><th>Código</th></tr></thead><tbody>
        ${jobs.map(j => { const [c, t] = ST[j.status] || ['light', j.status]; return `<tr>
          <td><span class="badge bg-light text-dark border">${esc(j.kind || 'other')}</span> ${esc(j.name)}<div class="ai-meta"><code>${esc(j.id)}</code>${j.plugin ? ` · plugin <code>${esc(j.plugin)}</code>` : ''}</div></td>
          <td>${esc(j.server)}${j.online ? '' : ' <span class="ai-meta">(offline)</span>'}</td>
          <td><span class="badge bg-${c}">${t}</span>${j.status === 'running' && j.progress?.pct != null ? `<div class="ai-meta">${j.progress.pct}% ${esc(j.progress.msg || '')}</div>${A.bar(j.progress.pct)}` : ''}</td>
          <td class="small">${j.started ? new Date(j.started * 1000).toLocaleString('pt-PT') : ''}</td>
          <td class="small">${j.started ? A.dur((j.ended || Date.now() / 1000) - j.started) : ''}</td>
          <td class="small">${j.exit_code ?? ''}</td></tr>`; }).join('')}</tbody></table></div>`
        : '<div class="ai-empty mb-3">Nenhum trabalho reportado pelos servidores.</div>'}
      <div class="ai-stat mt-3"><div class="fw-semibold">Lançar um trabalho num servidor</div>
        <div class="ai-meta">Ainda não se lançam trabalhos a partir do PK (ver <a href="#/training">Training</a>). No servidor, com o utilizador do agente:</div>
        ${A.cmdBlock('Treino', `python3 ${worker} run --name treino-modelo --kind train --cwd ~/projecto -- python train.py`)}
        ${A.cmdBlock('Plugin de um pacote (ex.: imgtools)', `python3 ${worker} plugins ; python3 ${worker} plugin imgtools.image_stats --params '{"path": "/dados/imagens"}'`)}
        ${A.cmdBlock('Ver trabalhos / saída / resultado / parar', `python3 ${worker} list ; python3 ${worker} logs ID -f ; python3 ${worker} result ID ; python3 ${worker} stop ID`)}</div>`;
  }

  A.register('jobs', {render, onData, destroy() { el = null; }});
})();
