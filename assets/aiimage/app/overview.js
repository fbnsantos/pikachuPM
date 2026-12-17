// AI Image → Overview: alertas, resumo dos servidores, supervisão (GPU, VRAM, CPU, RAM, temperatura, disco, processos),
// trabalhos, actualizações e recursos do servidor do PK. Tudo vem do "list" (polling de 20 s com a página visível).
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
    el.addEventListener('click', ev => { if (ev.target.closest('[data-act="monconf"]')) monConfig(); });
    onData(data);
  }
  const pct = (a, b) => b ? Math.round(a / b * 100) : null;
  function superRows(on) {
    return on.map(s => {
      const m = s.metrics || {}, mem = m.mem, d = m.disk, gp = m.gpus || [];
      const memP = mem ? pct(mem.total - mem.available, mem.total) : null, diskP = d ? pct(d.total - d.free, d.total) : null;
      const running = (s.runtime?.jobs || []).filter(j => j.status === 'running').length, gprocs = (m.gpu_procs || []).length;
      const cell = (p, txt) => p == null ? '<td class="ai-meta">—</td>' : `<td style="min-width:90px">${A.bar(p)}<span class="small">${txt}</span></td>`;
      return `<tr><td><a href="#/servers" class="text-reset">${esc(s.name)}</a></td>
        ${cell(m.cpu_pct, (m.cpu_pct ?? '?') + '%' + (m.cpu_temp != null ? ` · ${m.cpu_temp}°` : ''))}
        ${cell(memP, mem ? `${A.gb(mem.total - mem.available)} / ${A.gb(mem.total)}` : '')}
        ${cell(diskP, d ? A.gb(d.free) + ' livres' : '')}
        <td class="small">${gp.length ? gp.map((g, i) => `<div title="${esc(g.name)}">GPU ${i}: ${g.util ?? '?'}% · ${((g.mem_used || 0) / 1024).toFixed(1)}/${((g.mem_total || 0) / 1024).toFixed(0)} GB${g.temp != null ? ` · <span class="${g.temp >= (A.data.mon_config?.gpu_temp_c || 85) ? 'text-danger fw-semibold' : ''}">${g.temp}°</span>` : ''}</div>`).join('') : '<span class="ai-meta">sem GPU</span>'}</td>
        <td class="small">${running} trabalho(s)${gprocs ? `<div class="ai-meta">${gprocs} processo(s) nas GPUs</div>` : ''}</td></tr>`;
    }).join('');
  }
  async function monConfig() {
    let r;
    try { r = await A.api('monitor'); } catch (e) { return alert(e.message); }
    const c = r.config, chk = (k, label) => `<div class="form-check form-switch"><input class="form-check-input" type="checkbox" data-k="${k}"${c[k] ? ' checked' : ''}><label class="form-check-label small">${label}</label></div>`;
    const num = (k, label, help) => `<div class="col-6 col-md-4"><label class="form-label small mb-0">${label}</label><input class="form-control form-control-sm" type="number" data-k="${k}" value="${c[k]}"><div class="ai-meta">${help || ''}</div></div>`;
    const body = A.modal('Alertas e retenção', `
      <div class="row g-2">
        <div class="col-12">${chk('offline_on', 'Servidor offline (sem heartbeat, fora de manutenção)')}</div>${num('offline_min', 'há mais de (min)')}
        <div class="col-12 mt-2">${chk('disk_on', 'Pouco espaço em disco')}</div>${num('disk_pct', 'livre abaixo de (%)')}${num('disk_gb', 'ou abaixo de (GB)', '0 = só a percentagem')}
        <div class="col-12 mt-2">${chk('gpu_temp_on', 'Temperatura de GPU elevada')}</div>${num('gpu_temp_c', 'a partir de (°C)', 'crítico a +10 °C')}
        <div class="col-12 mt-2">${chk('cpu_temp_on', 'Temperatura de CPU elevada')}</div>${num('cpu_temp_c', 'a partir de (°C)')}
        <div class="col-12 mt-2">${chk('install_on', 'Instalação falhada (até ser repetida com sucesso, máx. 7 dias)')}${chk('job_on', 'Tarefa interrompida')}</div>
        <div class="col-12 fw-semibold small mt-3">Retenção no MySQL</div>
        ${num('m5_days', 'Métricas de 5 min (dias)', 'depois só a média horária')}${num('h1_days', 'Métricas horárias (dias)')}${num('alerts_days', 'Alertas resolvidos (dias)')}
      </div>
      <div class="ai-meta small mt-2">Os alertas aparecem aqui e nas páginas dos servidores; fecham sozinhos quando a condição passa. "Visto" só os tira da contagem.</div>
      <div class="d-flex gap-2 align-items-center mt-3"><button class="btn btn-primary btn-sm" id="mcSave">Guardar</button><span class="small" id="mcMsg"></span></div>`);
    body.querySelector('#mcSave').onclick = async () => {
      const out = {};
      body.querySelectorAll('[data-k]').forEach(i => out[i.dataset.k] = i.type === 'checkbox' ? (i.checked ? 1 : 0) : +i.value);
      try { await A.api('monitor_config', {config: out}); body.querySelector('#mcMsg').innerHTML = '<span class="text-success">Guardado.</span>'; A.refresh(); }
      catch (e) { body.querySelector('#mcMsg').innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; }
    };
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
    const al = d.alerts || [], fresh = al.filter(a => !a.ack_at);
    el.innerHTML = `
      <h4><i class="bi bi-speedometer2"></i> Overview</h4>
      <div class="ai-meta mb-3">Resumo da infraestrutura de IA de imagem ligada ao PK.</div>
      <div class="ai-stat mb-3${fresh.some(a => a.severity === 'critical') ? ' border-danger' : fresh.length ? ' border-warning' : ''}">
        <div class="fw-semibold mb-1 d-flex align-items-center"><i class="bi bi-bell me-1"></i> Alertas
          <span class="badge bg-${fresh.length ? 'danger' : 'success'} ms-2">${fresh.length ? fresh.length + ' novo(s)' : 'nenhum novo'}</span>${al.length > fresh.length ? `<span class="ai-meta fw-normal ms-2">${al.length - fresh.length} visto(s)</span>` : ''}
          ${d.is_admin ? '<button class="btn btn-sm btn-link ms-auto" data-act="monconf"><i class="bi bi-sliders"></i> Configurar</button>' : ''}</div>
        <div style="max-height:220px;overflow:auto">${A.alertsHtml(al, {empty: 'Sem alertas abertos: servidores online, espaço e temperaturas dentro dos limites, sem tarefas interrompidas nem instalações falhadas.'})}</div></div>
      <div class="row g-3 mb-3">
        ${stat('hdd-rack', 'Servidores', `${on.length}<span class="ai-meta fs-6"> / ${paired.length} online</span>`,
          `${S.length - paired.length ? (S.length - paired.length) + ' por emparelhar · ' : ''}${paired.length - on.length} offline`, '#/servers')}
        ${stat('gpu-card', 'GPUs', gpus.length, gpus.length ? `uso médio ${avgUtil ?? '?'}% · VRAM ${(vUsed / 1024).toFixed(1)} / ${(vTot / 1024).toFixed(0)} GB` : 'nenhuma GPU NVIDIA reportada', '#/servers')}
        ${stat('list-task', 'Trabalhos', running.length + '<span class="ai-meta fs-6"> em curso</span>', failedJobs.length ? `${failedJobs.length} recente(s) com erro` : 'sem erros recentes', '#/jobs')}
        ${stat('cloud-arrow-down', 'Agentes', `${okUpd}<span class="ai-meta fs-6"> / ${paired.length} actualizados</span>`,
          d.paused ? 'actualizações suspensas' : badUpd ? `${badUpd} com actualização falhada` : (d.releases.find(r => r.status === 'approved') ? 'release aprovada: v' + esc(d.releases.find(r => r.status === 'approved').version) : 'sem release aprovada'), '#/updates')}
      </div>
      ${on.length ? `<div class="ai-stat mb-3"><div class="fw-semibold mb-2"><i class="bi bi-activity"></i> Supervisão dos servidores online <span class="ai-meta fw-normal">— histórico em Servers → Detalhes</span></div>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Servidor</th><th>CPU</th><th>RAM</th><th>Disco</th><th>GPUs (uso · VRAM · temp.)</th><th>Processos</th></tr></thead>
        <tbody>${superRows(on)}</tbody></table></div></div>` : ''}
      <div class="ai-stat mb-3"><div class="fw-semibold mb-2"><i class="bi bi-hdd-network"></i> Servidor do PK (Pikachu)</div>${pkHtml(d.pk_cpu)}</div>
      <div class="ai-stat"><div class="fw-semibold mb-2"><i class="bi bi-list-task"></i> Trabalhos em curso</div>
        ${running.length ? running.map(j => `<div class="small"><span class="badge bg-primary">${esc(j.kind || 'job')}</span> ${esc(j.name)} <span class="ai-meta">· ${esc(j.server)} · há ${A.dur(Date.now() / 1000 - j.started)}</span></div>`).join('')
          : '<div class="ai-meta">Nenhum. Os trabalhos lançados com o worker do agente aparecem aqui (ver <a href="#/jobs">Jobs</a>).</div>'}</div>`;
  }

  A.register('overview', {render, onData, destroy() { el = null; }});
})();
