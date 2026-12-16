// AI Image → Overview: resumo dos servidores, GPUs, trabalhos, actualizações e recursos do servidor do PK.
(function () {
  const A = window.AIIMG, esc = A.esc;
  let el = null;

  function stat(icon, label, big, sub, href) {
    return `<div class="col-sm-6 col-xl-3"><a class="text-reset text-decoration-none" href="${href}"><div class="ai-stat h-100">
      <div class="ai-meta"><i class="bi bi-${icon}"></i> ${label}</div><div class="ai-big">${big}</div><div class="ai-meta">${sub}</div></div></a></div>`;
  }
  const W = ['1 min', '5 min', '15 min'];
  const rate = b => b == null ? '?' : b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB/s' : b >= 1024 ? (b / 1024).toFixed(0) + ' KB/s' : b + ' B/s';
  const tile = (label, big, bar, sub, title) => `<div class="col-6 col-lg-3"><div class="h-100"${title ? ` title="${esc(title)}"` : ''}>
      <div class="ai-meta">${label}</div><div><b class="fs-5">${big}</b></div>${bar ?? ''}<div class="ai-meta">${sub}</div></div></div>`;
  function pkHtml(c) {
    if (!c) return '<div class="ai-meta">Indisponível.</div>';
    const cpu = c.cpu || {}, now = cpu.now, mem = c.mem, disk = c.disk, net = c.net;
    const avg = (cpu.avg || []).map((a, i) => `<span class="me-3"><span class="ai-meta">${W[i]}</span> <b>${a ? a.pct + '%' : '—'}</b></span>`).join('');
    const memUsed = mem ? (1 - mem.available / mem.total) * 100 : null;
    const diskUsed = disk ? (1 - disk.free / disk.total) * 100 : null;
    const missing = (cpu.avg || []).some(a => !a);
    return `<div class="row g-3">
      ${tile('<i class="bi bi-cpu"></i> CPU utilizado (/proc/stat)', now ? now.pct + '%' : '—', now ? A.bar(now.pct) : A.bar(0),
        now ? `últimos ${A.dur(now.span)}${now.iowait >= 1 ? ' · à espera de disco ' + now.iowait + '%' : ''}${now.steal >= 1 ? ' · steal ' + now.steal + '%' : ''}` : 'a recolher amostras…',
        'Percentagem de tempo em que os CPU estiveram ocupados (diferença entre duas leituras de /proc/stat). Não inclui iowait.')}
      ${tile('<i class="bi bi-activity"></i> Load average', c.load ? c.load.map(v => v.toFixed(2)).join(' · ') : '—', null,
        c.load ? `1 / 5 / 15 min · ${c.cores} CPU (${c.load_per_cpu.map(v => v.toFixed(2)).join(' / ')} por CPU)${c.procs ? ` · ${c.procs.running} a correr de ${c.procs.total}` : ''}` : 'só em Linux',
        'Média de processos a correr ou à espera (CPU ou disco), calculada pelo kernel. Não é uma percentagem: acima de ' + c.cores + ' (nº de CPU) há fila de espera.')}
      ${tile('<i class="bi bi-memory"></i> Memória disponível', mem ? A.gb(mem.available) : '—', memUsed != null ? A.bar(memUsed) : '',
        mem ? `de ${A.gb(mem.total)} (${Math.round(memUsed)}% em uso)${c.swap ? ` · swap ${A.gb(c.swap.total - c.swap.free)} / ${A.gb(c.swap.total)}` : ''}` : 'indisponível',
        'MemAvailable do kernel: memória que pode ser usada sem recorrer a swap (inclui cache libertável).')}
      ${tile('<i class="bi bi-device-hdd"></i> Disco (pasta do PK)', disk ? A.gb(disk.free) + ' livres' : '—', diskUsed != null ? A.bar(diskUsed) : '',
        disk ? `de ${A.gb(disk.total)} (${Math.round(diskUsed)}% ocupado)` : 'indisponível')}
    </div>
    <div class="d-flex flex-wrap gap-3 mt-3 align-items-baseline">
      <span title="Média exacta do CPU utilizado em cada intervalo (diferença de /proc/stat). Precisa de amostras com essa idade: são recolhidas pelos pedidos à página e pelos heartbeats dos agentes."><span class="ai-meta">CPU utilizado, média:</span> ${avg}</span>
      ${net ? `<span title="Tráfego somado das interfaces ${esc((net.ifaces || []).join(', ') || '—')} (sem lo, bridges nem veth)"><i class="bi bi-arrow-down-up"></i>
        <span class="ai-meta">Rede:</span> ↓ <b>${net.now ? rate(net.now.rx) : '—'}</b> ↑ <b>${net.now ? rate(net.now.tx) : '—'}</b>
        ${net.avg5 ? `<span class="ai-meta">(5 min: ↓ ${rate(net.avg5.rx)} ↑ ${rate(net.avg5.tx)})</span>` : ''}</span>` : ''}
    </div>
    <div class="ai-meta mt-1">Actualizado ${esc((c.at || '').slice(11))}${missing ? ' · médias longas aparecem quando houver amostras com essa idade' : ''} · actualiza só com a página visível</div>`;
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
