// AI Image → Servers: servidores emparelhados, capacidades (inventário), disponibilidade, tags, manutenção e emparelhamento.
(function () {
  const A = window.AIIMG, esc = A.esc;
  let el = null, filter = '', tagSel = '';
  const MB = 1048576;

  const inv = s => s.inventory || {};
  const yes = (v, t, f) => v ? `<span class="text-success">${t}</span>` : `<span class="ai-meta">${f}</span>`;
  // barra com uso actual (azul) e reservado por trabalhos (roxo, por cima do livre)
  function bar2(label, used, res, total, txt) {
    const u = total ? Math.min(100, used / total * 100) : 0, r = total ? Math.min(100 - u, res / total * 100) : 0;
    return `<div class="ai-row"><span class="ai-meta">${label}</span><div class="ai-bar d-flex"><div class="${A.lvl(u + r)}" style="width:${u}%"></div><div class="res" style="width:${r}%" title="reservado por trabalhos"></div></div><span class="text-end">${txt}</span></div>`;
  }

  // ── estado operacional ──
  function opState(s) {
    if (!s.paired) return ['secondary', 'por emparelhar'];
    if (s.maintenance) return ['warning text-dark', 'manutenção'];
    if (!s.online) return ['secondary', 'offline'];
    const b = s.runtime?.busy;
    if (b?.busy) return ['primary', 'ocupado'];
    return ['success', 'disponível'];
  }

  // ── capacidades: resumo de uma linha + detalhe ──
  function capsLine(s) {
    const i = inv(s), g = i.gpu || {}, out = [];
    if (i.cpu) out.push(`<i class="bi bi-cpu"></i> ${i.cpu.physical || '?'}c/${i.cpu.logical}t`);
    if (i.memory?.total) out.push(`<i class="bi bi-memory"></i> ${A.gb(i.memory.total)}`);
    if (g.count) {
      const names = {};
      (g.devices || []).forEach(d => { const k = `${d.name} ${d.vram_mb ? Math.round(d.vram_mb / 1024) + ' GB' : ''}`; names[k] = (names[k] || 0) + 1; });
      out.push(`<i class="bi bi-gpu-card"></i> ${Object.entries(names).map(([n, c]) => (c > 1 ? c + '× ' : '') + esc(n)).join(', ')}`);
    }
    if (i.cuda?.driver_max) out.push(`CUDA ${esc(i.cuda.driver_max)}`);
    const c = i.containers || {};
    if (c.docker) out.push(`Docker${c.docker.gpu ? '+GPU' : ''}`);
    if (!out.length && s.metrics) {   // agente sem inventário (≤ 2.1): o que vem nas métricas
      const m = s.metrics;
      if (m.cores) out.push(`<i class="bi bi-cpu"></i> ${m.cores} CPU`);
      if (m.mem?.total) out.push(`<i class="bi bi-memory"></i> ${A.gb(m.mem.total)}`);
      if (m.gpus?.length) out.push(`<i class="bi bi-gpu-card"></i> ${m.gpus.map(g => esc(g.name)).join(', ')}`);
    }
    return out.length ? `<div class="small">${out.join(' · ')}</div>` : '';
  }

  // ── disponibilidade: físico / em uso / reservado ──
  function availHtml(s, full) {
    const m = s.metrics, rt = s.runtime || {}, i = inv(s);
    if (!m || !s.online) return '';
    const res = rt.busy?.reserved || {}, out = [];
    const cores = i.cpu?.logical || m.cores || 1;
    if (m.cpu_pct != null) out.push(bar2('CPU', m.cpu_pct, (res.cpus || 0) / cores * 100, 100, m.cpu_pct + '%' + (res.cpus ? ` · ${res.cpus} res.` : '')));
    if (full && m.load) out.push(`<div class="ai-meta" title="load average 1/5/15 min · ${cores} CPU">load 1/5/15 min: ${m.load.join(' · ')} (${cores} CPU)</div>`);
    if (m.mem) {
      const used = m.mem.total - m.mem.available;
      out.push(bar2('RAM', used, (res.mem_mb || 0) * MB, m.mem.total, `${A.gb(m.mem.available)} livres` + (res.mem_mb ? ` · ${A.gb(res.mem_mb * MB)} res.` : '')));
    }
    const per = rt.busy?.per_gpu || {}, rg = new Set(res.gpus || []);
    (m.gpus || []).forEach((g, k) => {
      const p = per[String(k)];
      out.push(A.row('GPU ' + k, g.util, (g.util ?? '?') + '%' + (g.temp != null ? ' · ' + g.temp + '°' : '') + (g.power_w != null && full ? ' · ' + g.power_w + ' W' : '')));
      if (g.mem_total) out.push(bar2('VRAM ' + k, g.mem_used, 0, g.mem_total, `${((g.mem_total - g.mem_used) / 1024).toFixed(1)} / ${(g.mem_total / 1024).toFixed(0)} GB livres`));
      if (full && (p || rg.has(k))) out.push(`<div class="ai-meta ms-5">${p ? `${p.procs} processo(s), ${(p.mem / 1024).toFixed(1)} GB` : ''}${rg.has(k) ? ' · <span class="text-purple">reservada por trabalho</span>' : ''}</div>`);
    });
    if (m.disk) out.push(`<div class="ai-meta"><i class="bi bi-device-hdd"></i> ${A.gb(m.disk.free)} livres de ${A.gb(m.disk.total)}</div>`);
    const b = rt.busy;
    if (b?.busy) out.push(`<div class="small"><span class="ai-meta">${b.jobs} trabalho(s) · ${b.gpu_procs} processo(s) na GPU${res.jobs ? ` · ${res.jobs} com reserva` : ''}${res.gpus?.length ? ` (GPU ${res.gpus.join(', ')})` : ''}${res.vram_mb ? ` · ${(res.vram_mb / 1024).toFixed(1)} GB VRAM res.` : ''}</span></div>`);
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
  const tagsHtml = s => (s.tags || []).map(t => `<span class="badge rounded-pill bg-light text-dark border" data-tag="${esc(t)}" role="button">${esc(t)}</span>`).join(' ');

  function render(container, data) {
    el = container.appendChild(document.createElement('div'));   // listeners presos a este div (o contentor é reutilizado)
    el.innerHTML = `
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
        <div><h4><i class="bi bi-hdd-rack"></i> Servers</h4>
          <div class="ai-meta">Servidores/computadores ligados ao PK pelo agente Python (heartbeat a cada 30 s; não abre portas). Capacidades vêm do inventário do agente, enviado só quando muda.</div></div>
        <button class="btn btn-primary" data-act="new"><i class="bi bi-link-45deg"></i> Emparelhar servidor</button>
      </div>
      <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
        <input class="form-control form-control-sm" style="max-width:260px" id="aiSrvFilter" placeholder="Procurar (nome, GPU, tag, SO…)" value="${esc(filter)}">
        <div id="aiSrvTags" class="d-flex flex-wrap gap-1"></div>
      </div>
      <div id="aiSrvList"></div>`;
    el.addEventListener('click', onClick);
    el.querySelector('#aiSrvFilter').addEventListener('input', ev => { filter = ev.target.value; onData(A.data); });
    onData(data);
  }
  function haystack(s) {
    const i = inv(s);
    return [s.name, s.notes, s.hostname, s.os, ...(s.tags || []), i.cpu?.model, i.os?.name, ...((i.gpu?.devices || []).map(d => d.name)),
            ...((s.metrics?.gpus || []).map(g => g.name)), opState(s)[1]].join(' ').toLowerCase();
  }
  function onData(data) {
    const box = el && el.querySelector('#aiSrvList');
    if (!box) return;
    const all = data.servers;
    const tags = [...new Set(all.flatMap(s => s.tags || []))].sort();
    if (tagSel && !tags.includes(tagSel)) tagSel = '';
    el.querySelector('#aiSrvTags').innerHTML = tags.map(t => `<span class="badge rounded-pill ${t === tagSel ? 'bg-primary' : 'bg-light text-dark border'}" data-tag="${esc(t)}" role="button">${esc(t)}</span>`).join('');
    if (!all.length) {
      box.innerHTML = '<div class="ai-empty">Ainda não há servidores emparelhados.<br><button class="btn btn-outline-primary btn-sm mt-2" data-act="new">Emparelhar o primeiro</button></div>';
      return;
    }
    const q = filter.trim().toLowerCase();
    const S = all.filter(s => (!tagSel || (s.tags || []).includes(tagSel)) && (!q || haystack(s).includes(q)));
    if (!S.length) { box.innerHTML = '<div class="ai-meta">Nenhum servidor corresponde ao filtro.</div>'; return; }
    box.innerHTML = '<div class="ai-grid">' + S.map(s => {
      const [cls, txt] = A.stateOf(s), [oc, ot] = opState(s);
      return `<div class="ai-card${s.maintenance ? ' border-warning' : ''}">
        <h6><span class="ai-dot ${cls}" title="${esc(txt)}"></span>${esc(s.name)} <span class="badge bg-${oc}">${ot}</span><span class="ms-auto">${verBadge(s)}</span></h6>
        <div class="ai-meta">${esc(txt)}${s.paired ? ` · ${esc(s.agent_user || '')}@${esc(s.hostname || '?')}` : ''}${!s.mine ? ' · dono: ' + esc(s.owner) : ''}</div>
        ${s.maintenance ? `<div class="small text-warning-emphasis"><i class="bi bi-cone-striped"></i> Em manutenção${s.maintenance_note ? ': ' + esc(s.maintenance_note) : ''}${s.maintenance_since ? ` <span class="ai-meta">desde ${esc(s.maintenance_since)}</span>` : ''}</div>` : ''}
        ${s.notes ? `<div class="small text-truncate" title="${esc(s.notes)}">${esc(s.notes.split('\n')[0])}</div>` : ''}
        ${s.tags?.length ? `<div>${tagsHtml(s)}</div>` : ''}
        ${capsLine(s)}
        ${s.online ? availHtml(s, false) : ''}
        ${alertsLine(s)}
        <div class="ai-actions"><button class="btn btn-sm btn-outline-secondary" data-act="details" data-id="${s.id}">${s.paired ? '<i class="bi bi-info-circle"></i> Detalhes' : '<i class="bi bi-download"></i> Instalador'}</button>
          ${s.paired ? `<a class="btn btn-sm btn-link" href="#/updates?server=${s.id}"><i class="bi bi-clock-history"></i> Versões</a>` : ''}</div>
      </div>`;
    }).join('') + '</div>';
  }

  // ── supervisão: alertas, gráficos, processos, serviços ──
  const alertsOf = s => (A.data.alerts || []).filter(a => a.server_id === s.id);
  function alertsLine(s) {
    const al = alertsOf(s);
    if (!al.length) return '';
    const crit = al.some(a => a.severity === 'critical');
    return `<div class="small ${crit ? 'text-danger' : 'text-warning-emphasis'}"><i class="bi bi-exclamation-triangle"></i> ${al.length} alerta(s): ${esc(al[0].message.replace(s.name + ': ', ''))}${al.length > 1 ? ' …' : ''}</div>`;
  }
  const RANGES = ['6h', '24h', '7d', '30d', '90d'];
  let range = '24h';
  function superHtml(s) {
    const m = s.metrics || {}, procs = m.gpu_procs || [], jobs = (s.runtime?.jobs || []).filter(j => j.status === 'running');
    const svcs = (s.runtime?.services || []).filter(x => x.allowed);
    const acts = (A.data.service_actions || []).filter(a => a.server_id === s.id).slice(0, 5);
    const ST = {queued: 'em fila', sent: 'enviado', done: 'feito', failed: 'falhou', refused: 'recusado', unknown: 'sem resposta'};
    return `<h6 class="mt-3 d-flex align-items-center">Supervisão
        <div class="btn-group btn-group-sm ms-auto" role="group">${RANGES.map(r => `<button class="btn btn-outline-secondary${r === range ? ' active' : ''}" data-act="range" data-id="${s.id}" data-range="${r}">${r}</button>`).join('')}</div></h6>
      <div class="ai-meta small mb-1">Agregado no PK em baldes de 5 min (até 2 dias) e de 1 h (até 90 dias): média do uso, máximos da memória e da temperatura, mínimo do disco livre.
        ${m.cpu_temp != null ? ` · CPU agora: <b>${m.cpu_temp} °C</b>` : ''}</div>
      <div id="aiCharts" class="ai-charts"><div class="ai-meta">A carregar…</div></div>
      <h6 class="mt-3">Alertas</h6>${A.alertsHtml(alertsOf(s), {empty: 'Sem alertas abertos.', ack: s.can_manage})}
      <h6 class="mt-3">Processos activos</h6>
      ${jobs.length ? `<table class="table table-sm small mb-2"><thead><tr><th>Trabalho</th><th>Tipo</th><th>Reserva</th><th>Há</th></tr></thead><tbody>${jobs.map(j => `<tr><td>${esc(j.name)} <code class="ai-meta">${esc(j.id)}</code></td>
        <td>${esc(j.kind || '')}${j.runtime === 'docker' ? ' · docker' : ''}</td><td>${[j.reserve?.gpus?.length ? 'GPU ' + j.reserve.gpus.join(',') : '', j.reserve?.cpus ? j.reserve.cpus + ' CPU' : '',
          j.reserve?.mem_mb ? (j.reserve.mem_mb >= 1024 ? (j.reserve.mem_mb / 1024).toFixed(1) + ' GB' : j.reserve.mem_mb + ' MB') : ''].filter(Boolean).join(' · ') || '—'}</td>
        <td>${j.started ? A.dur(Date.now() / 1000 - j.started) : ''}</td></tr>`).join('')}</tbody></table>` : '<div class="ai-meta small">Nenhum trabalho do agente a correr.</div>'}
      ${procs.length ? `<div class="small fw-semibold">Nas GPUs (inclui processos fora do agente)</div><table class="table table-sm small"><thead><tr><th>GPU</th><th>PID</th><th>Processo</th><th>VRAM</th></tr></thead><tbody>
        ${procs.map(p => `<tr><td>${p.gpu ?? '?'}</td><td>${p.pid}</td><td>${esc(p.name)}</td><td>${p.mem != null ? (p.mem / 1024).toFixed(1) + ' GB' : '—'}</td></tr>`).join('')}</tbody></table>` : ''}
      <h6 class="mt-3">Serviços</h6>
      ${s.runtime?.services ? `<div class="d-flex flex-wrap gap-2">${svcs.map(x => `<div class="border rounded px-2 py-1 small d-flex align-items-center gap-2">
          <span class="ai-dot ${x.state === 'active' ? 'on' : 'off'}"></span>${esc(x.title)} <span class="ai-meta">${esc(x.state || '?')}</span>
          ${s.can_manage && (x.id === 'agent' || A.data.is_admin) && s.online ? `<button class="btn btn-sm btn-outline-warning py-0" data-act="svc" data-id="${s.id}" data-svc="${esc(x.id)}"><i class="bi bi-arrow-clockwise"></i> Reiniciar</button>` : ''}</div>`).join('')}</div>
        <div class="ai-meta small mt-1">Só os serviços autorizados no próprio servidor (<code>agent.json → "allow_services": ["docker"]</code>); o agente pode sempre ser reiniciado (os trabalhos continuam). Serviços do sistema: só administradores.</div>`
        : '<div class="ai-meta small">O agente deste servidor não suporta reinício de serviços (agente 2.6+).</div>'}
      ${acts.length ? `<div class="small mt-2">${acts.map(a => `<div><span class="badge bg-light text-dark border">${esc(ST[a.status] || a.status)}</span> ${esc(a.service)} · ${esc(a.requested_by)} ${esc(a.requested_at)}${a.detail ? ' — ' + esc(a.detail) : ''}</div>`).join('')}</div>` : ''}`;
  }
  async function loadCharts(id) {
    const box = document.getElementById('aiCharts');
    if (!box) return;
    let r;
    try { r = await A.api('metrics', null, {server_id: id, range}); } catch (e) { box.innerHTML = `<div class="text-danger small">${esc(e.message)}</div>`; return; }
    const S = r.series || {}, host = S['-1'] || [], to = Math.floor(Date.now() / 1000), o = {from: r.from, to, gap: r.res * 3};
    const series = (rows, k, f) => rows.map(p => ({t: p.t, v: f ? f(p) : p[k]}));
    const cfg = A.data.mon_config || {};
    let h = A.lineChart(series(host, 'util'), Object.assign({label: 'CPU (média)', unit: '%', max: 100}, o))
      + A.lineChart(series(host, 0, p => p.mem != null && p.mem_total ? p.mem / p.mem_total * 100 : null), Object.assign({label: 'RAM (máx.)', unit: '%', max: 100}, o))
      + A.lineChart(series(host, 0, p => p.disk_free != null ? p.disk_free / 1024 : null), Object.assign({label: 'Disco livre (mín.)', unit: ' GB'}, o));
    if (host.some(p => p.temp != null)) h += A.lineChart(series(host, 'temp'), Object.assign({label: 'Temperatura CPU (máx.)', unit: ' °C', limit: cfg.cpu_temp_c}, o));
    h += A.lineChart(series(host, 'procs'), Object.assign({label: 'Trabalhos a correr (máx.)', unit: ''}, o));
    Object.keys(S).filter(k => k !== '-1').forEach(g => {
      const rows = S[g];
      h += A.lineChart(series(rows, 'util'), Object.assign({label: `GPU ${g} · uso (média)`, unit: '%', max: 100}, o))
        + A.lineChart(series(rows, 0, p => p.mem != null ? p.mem / 1024 : null), Object.assign({label: `GPU ${g} · VRAM (máx.)`, unit: ' GB', max: rows.find(p => p.mem_total)?.mem_total / 1024}, o))
        + A.lineChart(series(rows, 'temp'), Object.assign({label: `GPU ${g} · temperatura (máx.)`, unit: ' °C', limit: cfg.gpu_temp_c}, o));
    });
    box.innerHTML = h;
  }

  // ── detalhe: capacidades completas ──
  function capsHtml(s) {
    const i = inv(s);
    if (!s.inventory) return `<div class="ai-meta">${s.paired ? 'Sem inventário: o agente é anterior à 2.2 ou ainda não o enviou.' : ''}</div>`;
    const c = i.cpu || {}, me = i.memory || {}, o = i.os || {}, g = i.gpu || {}, cu = i.cuda || {}, ct = i.containers || {}, py = i.python || {};
    const tr = (k, v) => `<tr><th class="ai-meta fw-normal text-nowrap pe-3">${k}</th><td>${v}</td></tr>`;
    const gpus = (g.devices || []).map(d => `<tr><td>${d.index}</td><td>${esc(d.name)}</td><td>${d.vram_mb ? (d.vram_mb / 1024).toFixed(0) + ' GB' : '?'}</td>
      <td>${esc(d.compute_cap || '?')}</td><td>${d.power_limit_w ? d.power_limit_w + ' W' : ''}</td><td class="ai-meta small">${esc((d.uuid || '').slice(0, 16))}</td></tr>`).join('');
    const fss = (i.storage?.filesystems || []).map(f => `<tr><td><code>${esc(f.mount)}</code>${f.mount === i.storage.data_mount ? ' <span class="badge bg-light text-dark border">dados</span>' : ''}</td><td>${esc(f.fs)}</td><td>${esc(f.kind || '')}</td><td class="text-end">${A.gb(f.total)}</td></tr>`).join('');
    const envs = (py.envs || []).map(e => `${esc(e.type)}:${esc(e.name)}${e.python ? ' (' + esc(e.python) + ')' : ''}`).join(', ');
    const dk = ct.docker, tk = ct.nvidia_toolkit;
    return `<table class="table table-sm small mb-2"><tbody>
      ${tr('CPU', `${esc(c.model || '?')} · ${esc(c.arch || '')} · ${c.physical || '?'} núcleos / ${c.logical} threads${c.sockets > 1 ? ` · ${c.sockets} sockets` : ''}${c.allowed && c.allowed !== c.logical ? ` · ${c.allowed} disponíveis ao agente` : ''}${c.max_mhz ? ` · ${c.max_mhz} MHz` : ''}${c.flags?.length ? `<div class="ai-meta">${c.flags.map(esc).join(' ')}</div>` : ''}`)}
      ${tr('RAM', `${A.gb(me.total)}${me.swap ? ` · swap ${A.gb(me.swap)}` : ''}`)}
      ${tr('Sistema', `${esc(o.name || '?')} · kernel ${esc(o.kernel || '?')}${o.virtualization ? ` · <span class="badge bg-light text-dark border">${esc(o.virtualization)}</span>` : ''}${o.libc ? ` · ${esc(o.libc)}` : ''}`)}
      ${tr('Driver NVIDIA', g.count ? `${esc(g.driver || '?')} <span class="ai-meta">(lido por ${esc(g.source)}${g.nvml ? ', NVML ' + esc(g.nvml) : ''})</span>` : `<span class="ai-meta">${g.devices_present ? 'dispositivos /dev/nvidia presentes mas sem driver/NVML' : 'sem GPU NVIDIA'}</span>`)}
      ${tr('CUDA', g.count ? `driver suporta até <strong>${esc(cu.driver_max || '?')}</strong>${cu.toolkit ? ` · toolkit (nvcc) ${esc(cu.toolkit)}` : ' · sem toolkit (nvcc)'}${cu.runtime_libs?.length ? ` · libcudart ${cu.runtime_libs.map(esc).join(', ')}` : ''}${cu.cudnn?.length ? ` · cuDNN ${cu.cudnn.map(esc).join(', ')}` : ''}${cu.compute_caps?.length ? ` · compute ${cu.compute_caps.map(esc).join(', ')}` : ''}` : '—')}
      ${cu.notes?.filter(n => n !== 'sem GPU NVIDIA').length ? tr('', cu.notes.filter(n => n !== 'sem GPU NVIDIA').map(n => `<div class="text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> ${esc(n)}</div>`).join('')) : ''}
      ${tr('Docker', dk ? `${esc(dk.server_version || dk.version || '?')} · ${dk.daemon ? yes(true, 'daemon acessível', '') : `<span class="text-warning-emphasis">${esc(dk.note || 'daemon não acessível')}</span>`}${dk.runtimes?.length ? ` · runtimes: ${dk.runtimes.map(esc).join(', ')}` : ''}${dk.gpu ? ' · <span class="text-success">GPU em contentores</span>' : ''}` : '<span class="ai-meta">não instalado</span>')}
      ${ct.podman ? tr('Podman', esc(ct.podman.server_version || ct.podman.version || '?')) : ''}
      ${tr('NVIDIA Container Toolkit', tk ? `${tk.ctk ? 'nvidia-ctk ' + esc(tk.ctk) : ''}${tk.cli ? ' · libnvidia-container ' + esc(tk.cli) : ''}${tk.cdi ? ' · CDI' : ''}` : '<span class="ai-meta">não instalado</span>')}
      ${ct.apptainer || ct.singularity ? tr('Apptainer', esc((ct.apptainer || ct.singularity).version || '?')) : ''}
      ${tr('Python', `${esc(py.agent?.version || '?')} (agente)${py.interpreters?.length ? ` · instalados: ${py.interpreters.map(esc).join(', ')}` : ''} · pip ${py.agent?.pip ? 'sim' : 'não'} · venv ${py.agent?.venv ? 'sim' : 'não'}${py.conda ? ` · conda ${esc(py.conda)}` : ''}`)}
      ${tr('Ambientes', envs || '<span class="ai-meta">nenhum venv/conda encontrado</span>')}
      ${tr('Frameworks (Python do agente)', py.agent?.frameworks?.length ? py.agent.frameworks.map(f => `<code>${esc(f)}</code>`).join(' ') : '<span class="ai-meta">nenhuma</span>')}
      </tbody></table>
      ${gpus ? `<div class="table-responsive"><table class="table table-sm small"><thead><tr><th>#</th><th>GPU</th><th>VRAM</th><th>Compute</th><th>Potência</th><th>UUID</th></tr></thead><tbody>${gpus}</tbody></table></div>` : ''}
      ${fss ? `<div class="table-responsive"><table class="table table-sm small"><thead><tr><th>Armazenamento</th><th>FS</th><th>Tipo</th><th class="text-end">Total</th></tr></thead><tbody>${fss}</tbody></table></div>` : ''}
      <div class="ai-meta">Inventário recebido ${esc(s.inventory_at || '?')}${s.inventory_pending ? ' · <span class="text-info">actualização pedida</span>' : ''}</div>`;
  }

  function pairingHtml(s) {
    if (!s.installer_url) return '';
    return `<div class="border rounded p-3 mb-3 bg-light">
      <h6><i class="bi bi-link-45deg"></i> Emparelhar este servidor</h6>
      <div class="small">Num terminal do servidor Linux${s.run_as ? ` (com <code>sudo</code>; o serviço corre como <strong>${esc(s.run_as)}</strong>)` : ''}. O código é de uso único, válido até <strong>${esc(s.pair_expires)}</strong>.</div>
      ${A.cmdBlock('Instalar como serviço (recomendado)', s.cmd_install)}
      ${A.cmdBlock('Só experimentar, em primeiro plano (Ctrl+C para parar)', s.cmd_run)}
      <div class="mt-2"><a class="btn btn-sm btn-outline-primary" href="${esc(s.installer_url)}" download="pk_aiimage_agent.py"><i class="bi bi-download"></i> pk_aiimage_agent.py</a></div>
      <div class="ai-meta mt-2">Requisitos: Linux com Python 3.6+ (sem pacotes extra; GPUs NVIDIA lidas pela NVML ou <code>nvidia-smi</code>). Só faz pedidos HTTPS ao PK.</div>
    </div>`;
  }
  // ── Shell: é a da página Shell remota (api/shell.php), com o agente, as permissões e o histórico dela. O agente do AI Image não executa comandos. ──
  // Instala-se pelo Installation Manager (receita remote-shell, aprovada por um administrador) ou à mão.
  // Sem uma instalação feita por aqui, a ligação entre os dois é o nome da máquina, que não é único: mostra-se sempre utilizador, IP e dono antes de abrir.
  const shellLib = () => window.PKShell ? Promise.resolve() : new Promise((ok, ko) => {
    const x = document.createElement('script'); x.src = 'assets/shell/pk_shell_term.js?v=' + (window.AIIMG_CFG?.shell_v || 1);
    x.onload = ok; x.onerror = () => ko(new Error('Não foi possível carregar o terminal')); document.head.appendChild(x);
  });
  const SH_RID = 'remote-shell', SH_MIN = '2.9.0';
  const older = (a, b) => { const x = String(a || '0').split('.').map(Number), y = b.split('.').map(Number); for (let i = 0; i < 3; i++) if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) < (y[i] || 0); return false; };
  function installHtml(s, ops) {
    const d = A.data, i = ops[0], link = '<a href="#/installations" data-bs-dismiss="modal">Installations</a>';
    if (i && i.status === 'awaiting') return `<div class="mt-1"><span class="badge bg-warning text-dark">aguarda aprovação</span> pedido por ${esc(i.requested_by)}${i.params?.shared ? ', para todos os utilizadores do PK' : ''}.
      ${d.is_admin ? `<button class="btn btn-sm btn-success" data-sh="approve" data-id="${i.id}">Aprovar e instalar</button>` : 'Um administrador do PK tem de o aprovar.'} <button class="btn btn-sm btn-link" data-sh="cancel" data-id="${i.id}">Cancelar</button></div>`;
    if (i && ['queued', 'sent', 'running'].includes(i.status)) return `<div class="mt-1"><span class="spinner-border spinner-border-sm"></span> A instalar a shell… <span class="ai-meta">${esc(i.progress?.msg || 'à espera do servidor')}</span></div>`;
    const err = i && i.status === 'failed' ? `<div class="text-danger mt-1">A última operação da shell falhou: ${esc(i.error || '')} <span class="ai-meta">(registo em ${link})</span></div>` : '';
    if (older(s.agent_version, SH_MIN)) return err + `<div class="mt-1">Para a instalar daqui, actualiza primeiro o agente deste servidor para a versão ${SH_MIN} em <a href="#/updates" data-bs-dismiss="modal">Agent Updates</a> (tem a ${esc(s.agent_version || '?')}).</div>`;
    if (!d.is_admin && !(d.recipes || []).some(x => x.rid === SH_RID && x.status === 'active')) return err + `<div class="mt-1">Para a instalar daqui, um administrador tem de publicar primeiro a receita «Shell remota» em ${link}.</div>`;
    return err + `<div class="d-flex flex-wrap align-items-center gap-2 mt-1"><button class="btn btn-sm btn-primary" data-sh="install"><i class="bi bi-download"></i> Instalar shell</button>
      <label><input type="checkbox" id="aiShAll"> todos os utilizadores do PK podem abri-la</label></div>
      <div class="ai-meta">O agente do AI Image instala-a com o utilizador ${esc(s.agent_user || '?')}, sem sudo. ${d.is_admin ? '' : 'Precisa da aprovação de um administrador do PK.'}</div><div id="aiShMsg"></div>`;
  }
  async function installClick(s, b, box, again) {
    const a = b.dataset.sh, who = all => all ? 'Todos os utilizadores do PK a podem abrir.' : `Fica privada do dono do servidor (${s.owner}).`;
    const ask = all => confirm(`Instalar uma shell remota em ${s.name}, com o utilizador ${s.agent_user || '?'}?\n${who(all)}`);
    b.disabled = true;
    try {
      if (a === 'cancel') await A.api('install_cancel', {id: +b.dataset.id});
      if (a === 'approve') {
        if (!ask((A.data.installs || []).find(i => i.id === +b.dataset.id)?.params?.shared)) { b.disabled = false; return; }
        await A.api('install_approve', {id: +b.dataset.id, confirm: true});
      }
      if (a === 'install') {
        const shared = box.querySelector('#aiShAll').checked;
        if (A.data.is_admin) {
          if (!ask(shared)) { b.disabled = false; return; }
          if ((A.data.disk_recipes || []).some(x => x.rid === SH_RID && x.is_new && x.valid)) await A.api('recipe_publish', {rid: SH_RID});
        }
        const j = await A.api('install_create', {server_id: s.id, rid: SH_RID, mode: 'apply', params: {shared}});
        if (A.data.is_admin) await A.api('install_approve', {id: j.id, confirm: true});   // o administrador acabou de confirmar
      }
      await A.refresh();
      again();
    } catch (e) {
      try { await A.refresh(); } catch (x) {}
      if (!box.isConnected) return;
      await again();
      const m = box.querySelector('#aiShMsg') || box.appendChild(document.createElement('div'));
      m.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`;
    }
  }
  async function loadShell(s) {
    const box = document.getElementById('aiShell');
    const put = h => { if (box.isConnected) box.innerHTML = h; };
    const again = async () => { if (box.isConnected) await loadShell(A.server(s.id) || s); };
    let r;
    try { await shellLib(); r = await PKShell.api('devices'); } catch (e) { put(`<span class="text-danger">${esc(e.message)}</span>`); return; }
    if (!box.isConnected) return;
    const host = String(s.hostname || '').toLowerCase();
    const ops = (A.data.installs || []).filter(i => i.server_id === s.id && i.rid === 'remote-shell');
    const own = new Set(ops.map(i => i.shell_device_id).filter(Boolean));
    const L = r.devices.filter(d => d.paired && (own.has(d.id) || (host && String(d.hostname || '').toLowerCase() === host))).sort((a, b) => b.online - a.online || (b.last_ip === s.last_ip) - (a.last_ip === s.last_ip));
    put(L.map(d => `<div class="d-flex flex-wrap align-items-center gap-2 mb-1"><span class="ai-dot ${d.online ? 'on' : 'off'}"></span>
        <span><b>${esc(d.agent_user || '?')}@${esc(d.hostname)}</b> <span class="ai-meta">${esc(d.name)} · dono ${esc(d.owner)} · IP ${esc(d.last_ip || '?')}${d.online ? '' : ' · offline'}</span>
          ${d.last_ip && s.last_ip && d.last_ip !== s.last_ip ? '<span class="text-warning">IP diferente do deste servidor: confirma que é a mesma máquina</span>' : ''}</span>
        ${d.can_shell ? `<button class="btn btn-sm btn-dark ms-auto" data-shell="${d.id}" ${d.online ? '' : 'disabled'}><i class="bi bi-terminal"></i> Abrir shell</button>` : '<span class="ai-meta ms-auto">privada: só o dono a abre</span>'}</div>`).join('')
      || `<div>Esta máquina ainda não tem o agente da Shell remota, ou é privado de outra pessoa.</div>
        ${s.can_manage ? installHtml(s, ops) + `<details class="mt-2" id="aiShMan"><summary class="ai-meta">Instalar à mão (outro utilizador Linux, ou servidor onde a instalação automática não dá)</summary><form id="aiShNew" class="d-flex flex-wrap align-items-center gap-2 mt-1"><input class="form-control form-control-sm w-auto" name="run_as" maxlength="32" value="${esc(s.agent_user || '')}" title="Utilizador Linux com que a shell corre" autocapitalize="off" spellcheck="false">
          <label><input type="checkbox" name="shared"> todos os utilizadores do PK podem abri-la</label><button class="btn btn-sm btn-outline-primary">Preparar instalação</button></form><div id="aiShCmd"></div></details>`
        : '<div class="ai-meta">Pede ao dono do servidor que o instale.</div>'}`);
    const busy = !L.length && ops.find(i => ['awaiting', 'queued', 'sent', 'running'].includes(i.status));
    if (busy) setTimeout(async () => { if (box.isConnected && !box.querySelector('details[open]')) { try { await A.refresh(); } catch (e) {} } again(); }, busy.status === 'awaiting' ? 15000 : 4000);
    box.onclick = async ev => {
      const act = ev.target.closest('[data-sh]');
      if (act) return installClick(s, act, box, again);
      const b = ev.target.closest('[data-shell]');
      if (!b) return;
      ev.stopPropagation();
      A.closeModal();   // o modal prende o foco do teclado
      PKShell.open(L.find(d => d.id === +b.dataset.shell));
    };
    const f = box.querySelector('#aiShNew');
    if (f) f.onsubmit = async ev => {
      ev.preventDefault();
      const out = box.querySelector('#aiShCmd'), btn = f.querySelector('button');
      btn.disabled = true;
      try {
        const old = r.devices.find(d => !d.paired && d.mine && d.name === s.name), v = {name: s.name, notes: old?.notes || 'Servidor do AI Image', run_as: f.run_as.value, shared: f.shared.checked};
        if (old) await PKShell.api('update', Object.assign({id: old.id}, v));   // já preparado antes e por instalar: código novo, sem criar outro
        const d = (await PKShell.api(old ? 'repair' : 'create', old ? {id: old.id} : v)).device;
        out.innerHTML = `${A.cmdBlock('Corre isto uma vez no servidor' + (d.run_as ? ', com um utilizador que tenha sudo' : ''), d.cmd_install)}
          <div class="ai-meta mt-1">O código serve uma vez, até ${esc(d.pair_expires)}. O computador fica também na página <a href="index.php?tab=remote_shell">Shell remota</a>, onde se muda ou revoga o acesso.</div>
          <button type="button" class="btn btn-sm btn-link p-0" id="aiShAgain">Já instalei: procurar de novo</button>`;
        out.querySelector('#aiShAgain').onclick = again;
      } catch (e) { btn.disabled = false; out.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; }
    };
  }
  function openDetails(id) {
    const s = A.server(id);
    if (!s) return;
    const [cls, txt] = A.stateOf(s), [oc, ot] = opState(s);
    const dis = s.can_manage ? '' : 'disabled';
    const body = A.modal(s.name, `
      ${pairingHtml(s)}
      <div class="row g-2 mb-3">
        <div class="col-sm-6"><div class="ai-meta">Estado</div><div><span class="ai-dot ${cls}"></span> ${esc(txt)} <span class="badge bg-${oc}">${ot}</span></div></div>
        ${s.paired ? `<div class="col-sm-6"><div class="ai-meta">Máquina</div><div>${esc(s.agent_user || '')}@${esc(s.hostname || '?')}</div></div>
        <div class="col-sm-6"><div class="ai-meta">Sistema</div><div>${esc(inv(s).os?.name || s.os || '—')}</div></div>
        <div class="col-sm-6"><div class="ai-meta">Último IP</div><div>${esc(s.last_ip || '—')}</div></div>
        <div class="col-12"><div class="ai-meta">Agente</div><div class="d-flex flex-wrap gap-2 align-items-center">${verBadge(s)}
          <a href="#/updates?server=${s.id}" data-close="1" class="small">versões e histórico →</a></div></div>` : ''}
      </div>
      ${s.paired ? `<h6 class="d-flex align-items-center">Capacidades ${s.can_manage && (s.runtime?.features || []).includes('inventory') ? `<button class="btn btn-sm btn-link ms-auto" data-act="invrefresh" data-id="${s.id}"><i class="bi bi-arrow-clockwise"></i> Recolher de novo</button>` : ''}</h6>
      ${capsHtml(s)}
      <h6 class="mt-3">Disponibilidade <span class="ai-meta fw-normal">— em uso agora (azul) e reservado por trabalhos (roxo)</span></h6>
      ${s.online ? availHtml(s, true) || '<div class="ai-meta">Sem métricas.</div>' : '<div class="ai-meta">Offline.</div>'}
      ${superHtml(s)}
      <hr>` : ''}
      ${s.paired ? '<h6><i class="bi bi-terminal"></i> Shell</h6><div id="aiShell" class="small mb-3"><span class="ai-meta">A procurar…</span></div>' : ''}
      <h6>Manutenção</h6>
      <form id="aiMaintForm" class="mb-3">
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="on" id="aiMaintOn" ${s.maintenance ? 'checked' : ''} ${dis}>
          <label class="form-check-label" for="aiMaintOn">Modo de manutenção</label></div>
        <div class="form-text mt-0">O servidor não arranca trabalhos novos (o worker recusa sem <code>--force</code>) e não recebe actualizações automáticas; os trabalhos em curso continuam.</div>
        <div class="d-flex gap-2 mt-1"><input class="form-control form-control-sm" name="note" maxlength="200" placeholder="Motivo (opcional)" value="${esc(s.maintenance_note)}" ${dis}>
          ${s.can_manage ? '<button class="btn btn-sm btn-outline-warning text-nowrap">Aplicar</button>' : ''}</div>
      </form>
      <form id="aiEditForm">
        <label class="form-label small mb-0">Nome</label>
        <input class="form-control mb-2" name="name" value="${esc(s.name)}" maxlength="120" ${dis}>
        <label class="form-label small mb-0">Descrição</label>
        <textarea class="form-control mb-2" name="notes" rows="3" ${dis} placeholder="Onde está, para que serve, contactos…">${esc(s.notes)}</textarea>
        <label class="form-label small mb-0">Tags</label>
        <input class="form-control mb-2" name="tags" value="${esc((s.tags || []).join(', '))}" maxlength="700" ${dis} placeholder="ex: gpu, laboratório, produção (separadas por vírgulas)">
        <label class="form-label small mb-0">Utilizador Linux do serviço</label>
        <input class="form-control" name="run_as" value="${esc(s.run_as)}" maxlength="32" ${dis} placeholder="vazio = quem corre o instalador" autocapitalize="off" spellcheck="false">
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
    if (s.paired) { loadCharts(s.id); loadShell(s); }
    const f = body.querySelector('#aiEditForm');
    f.addEventListener('submit', async ev => {
      ev.preventDefault();
      try {
        await A.api('update', {id: s.id, name: f.name.value, notes: f.notes.value, tags: f.tags.value, run_as: f.run_as.value});
        body.querySelector('#aiSaved').classList.remove('d-none');
        setTimeout(() => body.querySelector('#aiSaved')?.classList.add('d-none'), 2000);
        document.getElementById('aiModalTitle').textContent = f.name.value;
        await A.refresh();
        if (!s.paired) openDetails(s.id);
      } catch (e) { alert(e.message); }
    });
    const mf = body.querySelector('#aiMaintForm');
    mf.addEventListener('submit', async ev => {
      ev.preventDefault();
      try {
        await A.api('server_maintenance', {id: s.id, on: mf.on.checked, note: mf.note.value});
        await A.refresh(); openDetails(s.id);
      } catch (e) { alert(e.message); }
    });
  }
  function openNew() {
    const body = A.modal('Emparelhar servidor', `<form id="aiNewForm">
        <label class="form-label small mb-0">Nome *</label>
        <input class="form-control mb-2" name="name" required maxlength="120" placeholder="ex: GPU do laboratório">
        <label class="form-label small mb-0">Descrição</label>
        <textarea class="form-control mb-2" name="notes" rows="3" placeholder="Onde está, para que serve…"></textarea>
        <label class="form-label small mb-0">Tags</label>
        <input class="form-control mb-2" name="tags" maxlength="700" placeholder="ex: gpu, laboratório">
        <label class="form-label small mb-0">Utilizador Linux do serviço (opcional)</label>
        <input class="form-control" name="run_as" maxlength="32" pattern="[a-z_][a-z0-9_.\\-]*" placeholder="vazio = quem corre o instalador" autocapitalize="off" spellcheck="false">
        <div class="form-text">Se definires, o instalador cria um serviço de sistema (com <code>sudo</code>) que corre como esse utilizador.</div>
        <div class="text-end mt-3"><button class="btn btn-primary">Criar e gerar instalador</button></div></form>`);
    const f = body.querySelector('#aiNewForm');
    f.addEventListener('submit', async ev => {
      ev.preventDefault();
      try {
        const r = await A.api('create', {name: f.name.value, notes: f.notes.value, tags: f.tags.value, run_as: f.run_as.value});
        await A.refresh();
        openDetails(r.server.id);
      } catch (e) { alert(e.message); }
    });
  }

  async function onClick(ev) {
    if (ev.target.closest('[data-close]')) { A.closeModal(); return; }
    const t = ev.target.closest('[data-tag]');
    if (t && el && el.contains(t)) { tagSel = tagSel === t.dataset.tag ? '' : t.dataset.tag; onData(A.data); return; }
    const b = ev.target.closest('[data-act]');
    if (!b) return;
    const id = +b.dataset.id;
    try {
      switch (b.dataset.act) {
        case 'new': openNew(); break;
        case 'details': openDetails(id); break;
        case 'range': range = b.dataset.range; b.parentNode.querySelectorAll('button').forEach(x => x.classList.toggle('active', x === b)); loadCharts(id); break;
        case 'svc': {
          const svc = b.dataset.svc;
          let force = false;
          if (!confirm(svc === 'agent' ? 'Reiniciar o agente? Os trabalhos em curso continuam (correm em processos próprios).' : `Reiniciar ${svc} no servidor?`)) return;
          if (svc === 'docker') force = confirm('Se houver contentores a correr (fora dos trabalhos do agente), interrompê-los? OK = forçar, Cancelar = recusar nesse caso.');
          await A.api('service_request', {server_id: id, service: svc, force}); await A.refresh(); openDetails(id); break;
        }
        case 'invrefresh':
          await A.api('inventory_refresh', {id}); await A.refresh(); openDetails(id); break;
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
