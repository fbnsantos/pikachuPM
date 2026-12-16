// AI Image → Overview: resumo dos servidores, GPUs, trabalhos, actualizações e recursos do servidor do PK.
(function () {
  const A = window.AIIMG, esc = A.esc;
  let el = null;

  function stat(icon, label, big, sub, href) {
    return `<div class="col-sm-6 col-xl-3"><a class="text-reset text-decoration-none" href="${href}"><div class="ai-stat h-100">
      <div class="ai-meta"><i class="bi bi-${icon}"></i> ${label}</div><div class="ai-big">${big}</div><div class="ai-meta">${sub}</div></div></a></div>`;
  }
  function pkHtml(c) {
    if (!c) return '<div class="ai-meta">Média de CPU indisponível (só em Linux).</div>';
    const labels = ['1 min', '5 min', '15 min'];
    const mp = c.mem ? (1 - c.mem.available / c.mem.total) * 100 : null;
    return `<div class="row g-3">${c.pct.map((p, i) => `<div class="col-6 col-md-3"><div class="ai-meta">CPU ${labels[i]}</div><b>${p}%</b> <span class="ai-meta">(${c.load[i]})</span>${A.bar(p)}</div>`).join('')}
      ${mp != null ? `<div class="col-6 col-md-3"><div class="ai-meta">Memória</div><b>${Math.round(mp)}%</b> <span class="ai-meta">de ${A.gb(c.mem.total)}</span>${A.bar(mp)}</div>` : ''}</div>
      <div class="ai-meta mt-1" title="Média de processos a correr ou à espera de CPU (load average) ÷ ${c.cores} CPU">${c.cores} CPU · carga média do kernel · ${esc(c.at.slice(11))}</div>`;
  }

  function render(container, data) {
    el = container.appendChild(document.createElement('div'));
    onData(data);
  }
  function onData(d) {
    if (!el) return;
    const S = d.servers, paired = S.filter(s => s.paired), on = paired.filter(s => s.online);
    const gpus = on.flatMap(s => (s.metrics?.gpus || []).map(g => Object.assign({server: s.name}, g)));
    const util = gpus.filter(g => g.util != null);
    const avgUtil = util.length ? Math.round(util.reduce((a, g) => a + g.util, 0) / util.length) : null;
    const vUsed = gpus.reduce((a, g) => a + (g.mem_used || 0), 0), vTot = gpus.reduce((a, g) => a + (g.mem_total || 0), 0);
    const jobs = paired.flatMap(s => (s.runtime?.jobs || []).map(j => Object.assign({server: s.name}, j)));
    const running = jobs.filter(j => j.status === 'running');
    const failedJobs = jobs.filter(j => j.status === 'failed' || j.status === 'lost');
    const upd = paired.filter(s => s.proto >= 2);
    const okUpd = upd.filter(s => s.up_to_date).length, badUpd = paired.filter(s => s.failed_version).length;
    el.innerHTML = `
      <h4><i class="bi bi-speedometer2"></i> Overview</h4>
      <div class="ai-meta mb-3">Resumo da infraestrutura de IA de imagem ligada ao PK.</div>
      <div class="row g-3 mb-3">
        ${stat('hdd-rack', 'Servidores', `${on.length}<span class="ai-meta fs-6"> / ${paired.length} online</span>`,
          `${S.length - paired.length ? (S.length - paired.length) + ' por emparelhar · ' : ''}${paired.length - on.length} offline`, '#/servers')}
        ${stat('gpu-card', 'GPUs', gpus.length, gpus.length ? `uso médio ${avgUtil ?? '?'}% · VRAM ${(vUsed / 1024).toFixed(1)} / ${(vTot / 1024).toFixed(0)} GB` : 'nenhuma GPU NVIDIA reportada', '#/servers')}
        ${stat('list-task', 'Trabalhos', running.length + '<span class="ai-meta fs-6"> em curso</span>', failedJobs.length ? `${failedJobs.length} recente(s) com erro` : 'sem erros recentes', '#/jobs')}
        ${stat('cloud-arrow-down', 'Agentes', `${okUpd}<span class="ai-meta fs-6"> / ${paired.length} actualizados</span>`,
          d.paused ? 'actualizações suspensas' : badUpd ? `${badUpd} com actualização falhada` : (d.releases.find(r => r.status === 'approved') ? 'release aprovada: v' + esc(d.releases.find(r => r.status === 'approved').version) : 'sem release aprovada'), '#/updates')}
      </div>
      <div class="ai-stat mb-3"><div class="fw-semibold mb-2"><i class="bi bi-hdd-network"></i> Servidor do PK (Pikachu)</div>${pkHtml(d.pk_cpu)}</div>
      ${gpus.length ? `<div class="ai-stat mb-3"><div class="fw-semibold mb-2"><i class="bi bi-gpu-card"></i> GPUs</div>
        ${gpus.map(g => `<div class="ai-row" style="grid-template-columns:minmax(120px,1.2fr) 2fr 130px"><span class="small text-truncate" title="${esc(g.name)}">${esc(g.server)} · ${esc(g.name)}</span>${A.bar(g.util)}<span class="text-end small">${g.util ?? '?'}% · ${((g.mem_used || 0) / 1024).toFixed(1)} GB${g.temp != null ? ' · ' + g.temp + '°' : ''}</span></div>`).join('')}</div>` : ''}
      <div class="ai-stat"><div class="fw-semibold mb-2"><i class="bi bi-list-task"></i> Trabalhos em curso</div>
        ${running.length ? running.map(j => `<div class="small"><span class="badge bg-primary">${esc(j.kind || 'job')}</span> ${esc(j.name)} <span class="ai-meta">· ${esc(j.server)} · há ${A.dur(Date.now() / 1000 - j.started)}</span></div>`).join('')
          : '<div class="ai-meta">Nenhum. Os trabalhos lançados com o worker do agente aparecem aqui (ver <a href="#/jobs">Jobs</a>).</div>'}</div>`;
  }

  A.register('overview', {render, onData, destroy() { el = null; }});
})();
