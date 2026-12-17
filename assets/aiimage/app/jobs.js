// AI Image → Jobs: Job Manager distribuído. As tarefas ficam no PK (UUID, tipo, parâmetros, prioridade, requisitos,
// timeout, entradas/resultados) e são entregues aos agentes no heartbeat que eles próprios iniciam. Cada atribuição
// é uma execução (run_id) com lease; sem notícias durante o lease a tarefa fica "interrompida" mas continua a correr
// no servidor e é reconciliada quando o agente voltar. O tipo é sempre um plugin de um pacote assinado (sem shell).
// Cada plugin declara (agente 2.5+) o ambiente — python, venv ou docker —, o esquema dos parâmetros (o formulário é
// gerado a partir dele e o PK e o agente validam-nos) e a reserva mínima de recursos.
// Escalonador (PK): o servidor é escolhido automaticamente (disponibilidade, VRAM por GPU, RAM, CPU, disco, modelos,
// dados em cache, prioridade) ou fixado à mão; categorias interactiva / lote / treino com filas e limites próprios.
// Em baixo: os processos locais de cada servidor (inclui os lançados à mão com pk_aiimage_worker.py).
(function () {
  const A = window.AIIMG, esc = A.esc;
  let el = null, timer = null, filter = 'active';
  const ST = {queued: ['secondary', 'em fila'], assigned: ['info', 'atribuída'], running: ['primary', 'a correr'], completed: ['success', 'concluída'],
              failed: ['danger', 'falhou'], cancelled: ['dark', 'cancelada'], interrupted: ['warning text-dark', 'interrompida']};
  const RUNST = Object.assign({}, ST, {superseded: ['light text-dark border', 'substituída'], rejected: ['secondary', 'recusada'],
              expired: ['secondary', 'não confirmada'], unreachable: ['warning text-dark', 'sem notícias']});
  const LOCAL = {running: ['primary', 'a correr'], done: ['success', 'terminado'], failed: ['danger', 'erro'], lost: ['warning', 'perdido'], starting: ['info', 'a arrancar']};
  const LIVE = ['queued', 'assigned', 'running'];
  const FILTERS = {active: ['Activas', j => LIVE.includes(j.status) || j.status === 'interrupted'], done: ['Terminadas', j => ['completed', 'failed', 'cancelled'].includes(j.status)],
                   all: ['Todas', () => true]};
  const REF_KINDS = ['s3', 'path', 'model', 'dataset', 'job', 'url'];
  const PRIOS = [9, 8, 7, 6, 5, 4, 3, 2, 1, 0];
  const CAT = {interactive: ['bi-lightning-charge', 'interactiva', 'warning text-dark'], batch: ['bi-stack', 'lote', 'light text-dark border'],
               training: ['bi-graph-up', 'treino', 'info text-dark']};
  const catBadge = j => { const [i, t, c] = CAT[j.category] || CAT.batch; return `<span class="badge bg-${c}"><i class="bi ${i}"></i> ${t}</span>`; };
  const badge = (st, map = ST) => { const [c, t] = map[st] || ['secondary', st]; return `<span class="badge bg-${c}">${esc(t)}</span>`; };
  const supports = s => (s.runtime?.features || []).includes('jobs');
  const srvName = id => A.server(id)?.name || ('#' + id);
  const uuid4 = () => {
    if (crypto.randomUUID) return crypto.randomUUID();
    const b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
    const h = [...b].map(x => x.toString(16).padStart(2, '0')).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
  };
  const refsTxt = refs => (refs || []).map(r => r.kind + ':' + r.ref).join('\n');
  const when = dt => dt ? esc(String(dt).slice(5, 16)) : '';
  const tm = dt => new Date(String(dt).replace(' ', 'T')).getTime();
  const durOf = j => j.started_at ? A.dur(((j.ended_at ? tm(j.ended_at) : Date.now()) - tm(j.started_at)) / 1000) : '';

  const RT = {python: ['bi-filetype-py', 'Python do agente'], venv: ['bi-box', 'ambiente virtual isolado'], docker: ['bi-boxes', 'contentor Docker']};
  const STOP = {timeout: 'tempo limite', memory: 'memória excedida', output: 'saída grande demais', cancelled: 'cancelado'};
  // tipos disponíveis = plugins dos servidores com agente 2.4+ (pacotes aprovados e assinados)
  function types(d) {
    const out = {};
    for (const s of d.servers.filter(s => s.paired && supports(s)))
      for (const p of s.runtime?.plugins || []) {
        const t = out[p.id] = out[p.id] || Object.assign({servers: [], unavailable: []}, p, {unavailable: []});
        t.servers.push(s.name);
        if (p.unavailable) t.unavailable.push(`${s.name}: ${p.unavailable}`);
        if (!t.params && p.params) Object.assign(t, {params: p.params, additional_params: p.additional_params});
      }
    return Object.values(out).sort((a, b) => a.id.localeCompare(b.id));
  }
  function resTxt(r) {
    r = r || {};
    return [r.gpus ? `${r.gpus} GPU` : '', r.vram_mb ? `${Math.round(r.vram_mb / 1024)} GB VRAM` : '', r.cpus ? `${r.cpus} CPU` : '',
            r.mem_mb ? (r.mem_mb >= 1024 ? `${+(r.mem_mb / 1024).toFixed(1)} GB` : `${r.mem_mb} MB`) + ' RAM' : ''].filter(Boolean).join(' · ');
  }
  function pluginInfo(t) {
    if (!t) return '';
    const [ic, lab] = RT[t.runtime] || RT.python;
    return `<div class="small border rounded p-2 bg-light"><i class="bi ${ic}"></i> <b>${esc(lab)}</b>${t.image ? ` <code>${esc(t.image)}</code>` : ''}
      ${resTxt(t.resources) ? ` · reserva mínima: ${esc(resTxt(t.resources))}` : ''}${t.timeout ? ` · tempo máx. ${A.dur(t.timeout)}` : ''}
      · em ${t.servers.length} servidor(es): ${esc(t.servers.join(', '))}
      ${t.unavailable.length ? `<div class="text-warning">indisponível — ${t.unavailable.map(esc).join('; ')}</div>` : ''}
      ${t.params ? '' : '<div class="ai-meta">plugin sem esquema de parâmetros: o objecto JSON é passado tal como está</div>'}</div>`;
  }
  // formulário a partir do esquema (pkagent_executor: str, int, float, bool, enum, list, path)
  function paramFields(schema, vals) {
    return Object.entries(schema).map(([k, d]) => {
      const id = 'jp_' + k, v = vals[k] ?? d.default, lab = `<label class="form-label small mb-0" for="${id}"><code>${esc(k)}</code>${d.required ? ' <span class="text-danger">*</span>' : ''}</label>`;
      const help = `<div class="ai-meta">${esc(d.description || '')}${d.type === 'path' ? ` (pasta/ficheiro em <code>data/${esc(d.area)}/</code>)` : ''}${d.min != null || d.max != null ? ` [${d.min ?? ''}…${d.max ?? ''}]` : ''}</div>`;
      let inp;
      if (d.type === 'bool') return `<div class="col-md-6"><div class="form-check mt-3"><input class="form-check-input" type="checkbox" id="${id}" data-p="${esc(k)}"${v ? ' checked' : ''}>
        <label class="form-check-label small" for="${id}"><code>${esc(k)}</code></label></div>${help}</div>`;
      if (d.type === 'enum') inp = `<select class="form-select form-select-sm" id="${id}" data-p="${esc(k)}">${d.required && v == null ? '<option value=""></option>' : ''}${d.values.map(x => `<option${x === v ? ' selected' : ''}>${esc(x)}</option>`).join('')}</select>`;
      else if (d.type === 'int' || d.type === 'float') inp = `<input class="form-control form-control-sm" type="number" id="${id}" data-p="${esc(k)}" value="${v ?? ''}"${d.min != null ? ` min="${d.min}"` : ''}${d.max != null ? ` max="${d.max}"` : ''} step="${d.type === 'int' ? 1 : 'any'}">`;
      else inp = `<input class="form-control form-control-sm" id="${id}" data-p="${esc(k)}" value="${esc(Array.isArray(v) ? v.join(', ') : v ?? '')}"${d.max_len ? ` maxlength="${d.max_len}"` : ''}${d.type === 'list' ? ' placeholder="a, b, c"' : ''}>`;
      return `<div class="col-md-6">${lab}${inp}${help}</div>`;
    }).join('');
  }
  function collectParams(box, schema) {
    const out = {};
    for (const [k, d] of Object.entries(schema)) {
      const e = box.querySelector(`[data-p="${CSS.escape(k)}"]`);
      if (!e) continue;
      if (d.type === 'bool') { if (e.checked !== !!d.default) out[k] = e.checked; continue; }
      const v = e.value.trim();
      if (v === '') continue;   // vazio → valor por omissão (ou erro de obrigatório no PK)
      if (d.type === 'int' || d.type === 'float') out[k] = Number(v);
      else if (d.type === 'list') out[k] = v.split(',').map(x => x.trim()).filter(Boolean).map(x => d.items === 'str' ? x : Number(x));
      else out[k] = v;
    }
    return out;
  }
  function progTxt(p) {
    if (!p) return '';
    const bits = [p.pct != null ? Math.round(p.pct) + '%' : '', p.total ? `${p.step ?? 0}/${p.total}` : '', p.eta ? 'faltam ' + A.dur(p.eta) : '', esc(p.msg || '')];
    return bits.filter(Boolean).join(' · ');
  }
  function metricsHtml(p) {
    const m = p?.metrics;
    return m ? Object.entries(m).map(([k, v]) => `<span class="badge bg-light text-dark border me-1">${esc(k)} ${esc(Math.abs(v) >= 1e6 ? (v / 1e6).toFixed(2) + 'M' : Math.abs(v) >= 100 ? Math.round(v) : +v.toFixed(2))}</span>`).join('') : '';
  }
  function reqTxt(r) {
    r = r || {};
    const p = [];
    if (r.gpus) p.push(`${r.gpus} GPU${r.gpus > 1 ? 's' : ''}${r.vram_mb ? ` ≥${Math.round(r.vram_mb / 1024)} GB` : ''}`);
    if (r.mem_mb) p.push(`${Math.round(r.mem_mb / 1024)} GB RAM`);
    if (r.cpus) p.push(`${r.cpus} CPUs`);
    if (r.disk_mb) p.push(`${Math.round(r.disk_mb / 1024)} GB disco`);
    if (r.models?.length) p.push('modelo ' + r.models.join(', '));
    if (r.tags?.length) p.push(r.tags.map(t => '#' + t).join(' '));
    return p.join(' · ');
  }
  function where(j) {
    if (j.server_id) return esc(srvName(j.server_id)) + (j.pin_server_id ? ' <i class="bi bi-pin-angle" title="fixada neste servidor"></i>' : '');
    if (j.pin_server_id) return `<span class="ai-meta"><i class="bi bi-pin-angle" title="escolhido à mão"></i> ${esc(srvName(j.pin_server_id))}</span>`;
    if (j.planned_server_id) return `<span class="ai-meta" title="${esc(j.sched_note || '')}"><i class="bi bi-magic"></i> → ${esc(srvName(j.planned_server_id))}${j.gpus?.length ? ' · GPU ' + j.gpus.join(',') : ''}</span>`;
    return '<span class="ai-meta"><i class="bi bi-magic"></i> automático</span>';
  }
  function stateCell(j) {
    let h = badge(j.status);
    if (j.cancel_requested && LIVE.includes(j.status)) h += ' <span class="badge bg-light text-dark border">a cancelar</span>';
    else if (j.preempt_requested && LIVE.includes(j.status)) h += ' <span class="badge bg-warning text-dark" title="o escalonador está a suspendê-la para uma tarefa interactiva; volta à fila e retoma do checkpoint">a suspender</span>';
    if (j.status === 'queued' && j.sched_note) h += `<div class="ai-meta text-truncate" style="max-width:240px" title="${esc(j.sched_note)}">${esc(j.sched_note)}</div>`;
    if (j.status === 'running' && j.progress?.pct != null) h += `<div class="ai-meta">${progTxt(j.progress)}</div>${A.bar(j.progress.pct)}`;
    if (j.status === 'interrupted') h += `<div class="ai-meta" title="${esc(j.error || '')}">pode continuar no servidor</div>`;
    else if (j.error && (j.status === 'failed' || (j.status === 'queued' && !j.sched_note))) h += `<div class="ai-meta text-truncate" style="max-width:220px" title="${esc(j.error)}">${esc(j.error)}</div>`;
    return h;
  }

  // filas por categoria: em fila / a correr e o limite global
  function queuesHtml(d) {
    const all = d.jobs || [], c = d.sched || {};
    if (!all.some(j => LIVE.includes(j.status))) return '';
    return `<div class="d-flex flex-wrap gap-3 small mb-2">${Object.keys(CAT).map(k => {
      const q = all.filter(j => j.category === k && j.status === 'queued').length, r = all.filter(j => j.category === k && ['assigned', 'running'].includes(j.status)).length;
      const lim = c.limits?.[k] ? ` / máx. ${c.limits[k]}` : '';
      return `<span>${catBadge({category: k})} <b>${q}</b> em fila · <b>${r}</b>${lim} a correr</span>`; }).join('')}</div>`;
  }
  async function schedConfig() {
    let r;
    try { r = await A.api('sched_config'); } catch (e) { return alert(e.message); }
    const c = r.config, cats = Object.keys(CAT);
    const cell = (k, cat) => `<td><input class="form-control form-control-sm" type="number" min="0" data-k="${k}" data-c="${cat}" value="${c[k][cat]}"></td>`;
    const one = (k, label, help, attrs) => `<div class="col-md-6"><label class="form-label small mb-0">${label}</label><input class="form-control form-control-sm" type="number" data-k="${k}" value="${c[k]}" ${attrs}><div class="ai-meta">${help}</div></div>`;
    const body = A.modal('Escalonador', `
      <div class="ai-meta mb-2">O PK planeia todas as tarefas em fila contra o último estado de todos os servidores e reserva cada uma para o melhor servidor
        (a VRAM conta sempre por GPU de um único servidor — nunca se soma entre GPUs ou servidores). Interactivas passam à frente; treinos nunca são interrompidos;
        só lotes marcados como <i>interrompíveis</i> podem ser suspensos (voltam à fila e retomam do checkpoint). 0 = sem limite.</div>
      <table class="table table-sm small align-middle"><thead><tr><th>Em execução, no máximo</th>${cats.map(k => `<th>${catBadge({category: k})}</th>`).join('')}</tr></thead><tbody>
        <tr><th class="fw-normal">no total</th>${cats.map(k => cell('limits', k)).join('')}</tr>
        <tr><th class="fw-normal">por utilizador</th>${cats.map(k => cell('per_user', k)).join('')}</tr>
        <tr><th class="fw-normal">por servidor</th>${cats.map(k => cell('per_server', k)).join('')}</tr>
        <tr><th class="fw-normal" title="segundos à espera de que o servidor escolhido a receba; depois o plano prefere outro">entrega (s)</th>${cats.map(k => cell('handoff', k)).join('')}</tr></tbody></table>
      <div class="row g-2">
        ${one('reserve_gpus', 'GPUs guardadas para interactivas (por servidor)', 'lote e treino não ocupam as últimas N GPUs livres de um servidor', 'min="0" max="16"')}
        ${one('preempt_after', 'Suspender lote após (s)', 'espera de uma interactiva sem lugar antes de suspender um lote interrompível', 'min="5" max="3600"')}
        ${one('aging_min', 'Envelhecimento (min)', '+1 de prioridade por cada N minutos em fila (máx. +3)', 'min="1" max="1440"')}
        ${one('stale_s', 'Servidor sem heartbeat há mais de (s)', 'não entra no plano', 'min="30" max="3600"')}
      </div>
      <div class="d-flex gap-2 align-items-center mt-3"><button class="btn btn-primary btn-sm" id="scSave">Guardar</button><span class="small" id="scMsg"></span></div>`);
    body.querySelector('#scSave').onclick = async () => {
      const out = {};
      body.querySelectorAll('[data-k]').forEach(i => { if (i.dataset.c) (out[i.dataset.k] = out[i.dataset.k] || {})[i.dataset.c] = +i.value; else out[i.dataset.k] = +i.value; });
      try { await A.api('sched_config', {config: out}); body.querySelector('#scMsg').innerHTML = '<span class="text-success">Guardado.</span>'; await A.refresh(); }
      catch (e) { body.querySelector('#scMsg').innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; }
    };
  }

  function tableHtml(d) {
    const all = d.jobs || [];
    const rows = all.filter(FILTERS[filter][1]);
    const n = k => all.filter(FILTERS[k][1]).length;
    return `
      <div class="d-flex align-items-center gap-2 flex-wrap mb-2">
        <button class="btn btn-primary btn-sm" data-act="new"><i class="bi bi-plus-lg"></i> Nova tarefa</button>
        <div class="btn-group btn-group-sm">${Object.entries(FILTERS).map(([k, [t]]) => `<button class="btn btn-outline-secondary${k === filter ? ' active' : ''}" data-filter="${k}">${t} <span class="badge bg-light text-dark">${n(k)}</span></button>`).join('')}</div>
        <span class="ai-meta ms-auto">${['queued', 'running', 'interrupted'].map(s => `${all.filter(j => j.status === s).length} ${ST[s][1]}`).join(' · ')}</span>
        ${d.is_admin ? '<button class="btn btn-outline-secondary btn-sm" data-act="sched" title="Limites e reservas do escalonador"><i class="bi bi-sliders"></i> Escalonador</button>' : ''}
      </div>
      ${queuesHtml(d)}
      ${rows.length ? `<div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th>Tarefa</th><th>Prior.</th><th>Servidor</th><th>Estado</th><th>Tentativas</th><th>Criada</th><th>Duração</th><th></th></tr></thead><tbody>
        ${rows.map(j => `<tr>
          <td>${catBadge(j)} <a href="#" data-act="view" data-uuid="${esc(j.uuid)}"><b>${esc(j.name)}</b></a>${j.preemptible ? ' <i class="bi bi-pause-circle ai-meta" title="lote interrompível"></i>' : ''}
            <div class="ai-meta"><code>${esc(j.type)}</code> · <code title="${esc(j.uuid)}">${esc(j.uuid.slice(0, 8))}</code>${reqTxt(j.requirements) ? ' · ' + esc(reqTxt(j.requirements)) : ''}</div></td>
          <td>${j.priority}</td>
          <td>${where(j)}</td>
          <td>${stateCell(j)}</td>
          <td class="small">${j.attempts}${j.max_attempts > 1 ? ` <span class="ai-meta">(máx. ${j.max_attempts})</span>` : ''}</td>
          <td class="small">${when(j.created_at)}<div class="ai-meta">${esc(j.created_by)}</div></td>
          <td class="small">${durOf(j)}</td>
          <td class="text-nowrap">${j.can_manage && (LIVE.includes(j.status) || j.status === 'interrupted') && !j.cancel_requested ? `<button class="btn btn-sm btn-outline-danger" data-act="cancel" data-uuid="${esc(j.uuid)}" title="Cancelar"><i class="bi bi-x-lg"></i></button>` : ''}
            ${j.can_manage && ['failed', 'cancelled'].includes(j.status) ? `<button class="btn btn-sm btn-outline-primary" data-act="retry" data-uuid="${esc(j.uuid)}" title="Repetir (nova execução)"><i class="bi bi-arrow-repeat"></i></button>` : ''}</td>
        </tr>`).join('')}</tbody></table></div>`
        : `<div class="ai-empty mb-3">${all.length ? 'Nenhuma tarefa neste filtro.' : 'Ainda não há tarefas. Usa <b>Nova tarefa</b> para lançar um plugin num servidor.'}</div>`}`;
  }

  function localHtml(d) {
    const jobs = d.servers.filter(s => s.paired).flatMap(s => (s.runtime?.jobs || []).map(j => Object.assign({server: s.name, online: s.online}, j)));
    jobs.sort((a, b) => (a.status === 'running' ? 0 : 1) - (b.status === 'running' ? 0 : 1) || (b.started || 0) - (a.started || 0));
    const worker = '~/.local/share/pk-aiimage/current/pk_aiimage_worker.py';
    return `<details class="mt-4"${jobs.some(j => j.status === 'running' && !j.uuid) ? ' open' : ''}><summary class="fw-semibold">Processos nos servidores (${jobs.length})</summary>
      <div class="ai-meta my-2">O que cada agente reporta: as execuções das tarefas acima e os trabalhos lançados à mão no servidor. Correm em processos próprios
        (identificados por pid + início + arranque do servidor): actualizar ou reiniciar o agente não os interrompe, e se o monitor de um trabalho terminar o agente retoma-o.</div>
      ${jobs.length ? `<div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th>Trabalho</th><th>Servidor</th><th>Ambiente</th><th>Estado</th><th>Início</th><th>Duração</th><th>Código</th></tr></thead><tbody>
        ${jobs.map(j => { const [c, t] = LOCAL[j.status] || ['light', j.status]; return `<tr>
          <td><span class="badge bg-light text-dark border">${esc(j.kind || 'other')}</span> ${esc(j.name)}<div class="ai-meta"><code>${esc(j.id)}</code>${j.plugin ? ` · plugin <code>${esc(j.plugin)}</code>` : ''}
            ${j.uuid ? ` · tarefa <a href="#" data-act="view" data-uuid="${esc(j.uuid)}"><code>${esc(j.uuid.slice(0, 8))}</code></a>` : ''}</div></td>
          <td>${esc(j.server)}${j.online ? '' : ' <span class="ai-meta">(offline)</span>'}</td>
          <td class="small">${j.runtime === 'docker' ? '<i class="bi bi-boxes"></i> docker' : '<i class="bi bi-cpu"></i> processo'}${resTxt(j.reserve) ? `<div class="ai-meta">${esc(resTxt(j.reserve))}${j.reserve?.gpus?.length ? ' · GPU ' + j.reserve.gpus.join(',') : ''}</div>` : ''}</td>
          <td><span class="badge bg-${c}">${t}</span>${j.adopted ? ' <span class="badge bg-light text-dark border" title="o monitor terminou e o agente retomou o processo">retomado</span>' : ''}
            ${j.stop_reason && j.status !== 'running' ? `<div class="ai-meta">${esc(STOP[j.stop_reason] || j.stop_reason)}</div>` : ''}
            ${j.status === 'running' && j.progress?.pct != null ? `<div class="ai-meta">${progTxt(j.progress)}</div>${A.bar(j.progress.pct)}` : ''}</td>
          <td class="small">${j.started ? new Date(j.started * 1000).toLocaleString('pt-PT') : ''}</td>
          <td class="small">${j.started ? A.dur((j.ended || Date.now() / 1000) - j.started) : ''}</td>
          <td class="small">${j.exit_code ?? ''}</td></tr>`; }).join('')}</tbody></table></div>` : '<div class="ai-empty">Nenhum processo reportado.</div>'}
      ${A.cmdBlock('Lançar à mão no servidor (fora do Job Manager)', `python3 ${worker} plugins ; python3 ${worker} plugin pkdemo.cpu_burn --params '{"seconds": 30}'`)}
      ${A.cmdBlock('Ver / saída / parar / recuperar', `python3 ${worker} list ; python3 ${worker} logs ID -f ; python3 ${worker} logs ID --err ; python3 ${worker} stop ID ; python3 ${worker} recover`)}</details>`;
  }

  // ── lançamento ──
  function launch(preset) {
    clearTimeout(timer);
    const d = A.data, T = types(d), p = preset || {};
    const srvs = d.servers.filter(s => s.paired && supports(s) && s.can_manage);
    const r = p.requirements || {};
    const num = (id, label, val, attrs = '') => `<div class="col-6 col-md-3"><label class="form-label small mb-0" for="${id}">${label}</label>
      <input class="form-control form-control-sm" type="number" id="${id}" value="${val ?? ''}" ${attrs}></div>`;
    const typeOpts = T.map(t => `<option value="${esc(t.id)}"${t.id === p.type ? ' selected' : ''}>${esc(t.id)} — ${esc(t.description || '')} (${t.servers.length} servidor${t.servers.length > 1 ? 'es' : ''})</option>`).join('');
    const known = !p.type || T.some(t => t.id === p.type);
    const body = A.modal(preset ? 'Nova tarefa (a partir de ' + (p.name || '') + ')' : 'Nova tarefa', `
      ${T.length ? '' : '<div class="alert alert-warning small">Nenhum servidor com agente 2.4+ tem plugins instalados. Os tipos de tarefa são os plugins dos pacotes aprovados em <a href="#/updates">Agent Updates → Pacotes</a>.</div>'}
      <div class="row g-2">
        <div class="col-md-8"><label class="form-label small mb-0" for="jType">Tipo (plugin)</label>
          <select class="form-select form-select-sm" id="jType">${typeOpts}${known ? '' : `<option value="${esc(p.type)}" selected>${esc(p.type)} (não instalado em nenhum servidor)</option>`}</select></div>
        <div class="col-md-4"><label class="form-label small mb-0" for="jName">Nome</label><input class="form-control form-control-sm" id="jName" maxlength="80" value="${esc(p.name || '')}" placeholder="(o tipo)"></div>
        <div class="col-12" id="jInfo"></div>
        <div class="col-12"><div class="d-flex align-items-center"><span class="form-label small mb-0 fw-semibold">Parâmetros</span>
          <div class="form-check form-switch ms-auto small mb-0"><input class="form-check-input" type="checkbox" id="jJson"><label class="form-check-label" for="jJson">editar em JSON</label></div></div>
          <div class="row g-2" id="jForm"></div>
          <textarea class="form-control form-control-sm font-monospace d-none" id="jParams" rows="4">${esc(JSON.stringify(p.params || {}, null, 1))}</textarea></div>
        <div class="col-6 col-md-4"><label class="form-label small mb-0" for="jCat">Categoria</label><select class="form-select form-select-sm" id="jCat">
          <option value="">automática (treino se o plugin for de treino, senão lote)</option>${Object.entries(CAT).map(([k, [, t]]) => `<option value="${k}"${k === p.category ? ' selected' : ''}>${t}</option>`).join('')}</select></div>
        <div class="col-6 col-md-8 d-flex align-items-end"><div class="form-check small"><input class="form-check-input" type="checkbox" id="jPre"${p.preemptible ? ' checked' : ''}>
          <label class="form-check-label" for="jPre">Lote interrompível: pode ser suspenso para dar lugar a uma tarefa interactiva (volta à fila e retoma do checkpoint)</label></div></div>
        <div class="col-6 col-md-3"><label class="form-label small mb-0" for="jPrio">Prioridade</label><select class="form-select form-select-sm" id="jPrio">
          ${PRIOS.map(n => `<option value="${n}"${n === (p.priority ?? 5) ? ' selected' : ''}>${n}${n === 9 ? ' (alta)' : n === 0 ? ' (baixa)' : ''}</option>`).join('')}</select></div>
        <div class="col-6 col-md-5"><label class="form-label small mb-0" for="jSrv">Servidor</label><select class="form-select form-select-sm" id="jSrv">
          <option value="">automático (o escalonador escolhe)</option>${srvs.map(s => `<option value="${s.id}"${s.id === p.pin_server_id ? ' selected' : ''}>${esc(s.name)}${s.online ? '' : ' (offline)'}${s.maintenance ? ' (manutenção)' : ''}</option>`).join('')}</select></div>
        ${num('jTimeout', 'Timeout (horas)', p.timeout ? +(p.timeout / 3600).toFixed(2) : 24, 'min="0.02" step="0.5"')}
        <div class="col-6 col-md-1"><label class="form-label small mb-0" for="jAtt" title="tentativas em caso de falha">Tent.</label><input class="form-control form-control-sm" type="number" id="jAtt" min="1" max="10" value="${p.max_attempts || 1}"></div>
        <div class="col-12 fw-semibold small mt-2">Requisitos de hardware</div>
        ${num('jGpus', 'GPUs', r.gpus || 0, 'min="0" max="16"')}${num('jVram', 'VRAM por GPU (GB)', r.vram_mb ? Math.round(r.vram_mb / 1024) : '', 'min="0"')}
        ${num('jMem', 'RAM (GB)', r.mem_mb ? Math.round(r.mem_mb / 1024) : '', 'min="0"')}${num('jCpus', 'CPUs', r.cpus || '', 'min="0"')}
        ${num('jDisk', 'Disco livre (GB)', r.disk_mb ? Math.round(r.disk_mb / 1024) : '', 'min="0"')}
        <div class="col-6 col-md-9"><label class="form-label small mb-0" for="jModels">Modelos instalados (nome ou nome:versão)</label><input class="form-control form-control-sm" id="jModels" value="${esc((r.models || []).join(', '))}" placeholder="yolo-v8, sam:1.0"></div>
        <div class="col-12 ai-meta">A VRAM é por GPU de um só servidor: um modelo nunca é repartido pela memória de GPUs de servidores diferentes.</div>
        <div class="col-12"><label class="form-label small mb-0" for="jTags">Etiquetas do servidor (todas obrigatórias)</label><input class="form-control form-control-sm" id="jTags" value="${esc((r.tags || []).join(', '))}" placeholder="gpu, laboratório"></div>
        <div class="col-md-6"><label class="form-label small mb-0" for="jIn">Entradas (uma por linha: tipo:referência)</label>
          <textarea class="form-control form-control-sm font-monospace" id="jIn" rows="3" placeholder="s3:bucket/dataset/&#10;path:/dados/imagens">${esc(refsTxt(p.inputs))}</textarea></div>
        <div class="col-md-6"><label class="form-label small mb-0" for="jOut">Resultados (destinos)</label>
          <textarea class="form-control form-control-sm font-monospace" id="jOut" rows="3" placeholder="s3:bucket/resultados/">${esc(refsTxt(p.outputs))}</textarea></div>
        <div class="col-12 ai-meta">Tipos de referência: ${REF_KINDS.join(', ')}. São passadas ao plugin (ctx.inputs / ctx.outputs); o PK não copia ficheiros.</div>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="jAuto"${p.auto_recover ? ' checked' : ''}><label class="form-check-label small" for="jAuto">
          Recuperação automática: se a execução se perder (reinício do servidor) ou o servidor ficar sem comunicação mais de ${Math.round((d.job_lease || 300) * 2 / 60)} min, volta à fila com <code>ctx.resume</code>
          (pode correr noutro servidor; se a execução antiga voltar antes, é retomada em vez de duplicada).</label></div></div>
      </div>
      <div class="d-flex gap-2 align-items-center mt-3"><button class="btn btn-primary btn-sm" id="jGo"${T.length || p.type ? '' : ' disabled'}>Lançar</button><span class="small" id="jMsg"></span></div>`);
    const uuid = uuid4();   // um UUID por formulário: clicar duas vezes (ou repetir o pedido) não cria duas tarefas
    const v = id => body.querySelector('#' + id).value.trim();
    const sel = body.querySelector('#jType'), form = body.querySelector('#jForm'), ta = body.querySelector('#jParams'), sw = body.querySelector('#jJson');
    const typ = () => T.find(t => t.id === sel.value);
    let vals = p.params || {};
    const draw = () => {   // esquema → campos; sem esquema (ou "editar em JSON") → objecto JSON
      const t = typ(), schema = t?.params;
      body.querySelector('#jInfo').innerHTML = pluginInfo(t);
      const json = sw.checked || !schema;
      sw.disabled = !schema;
      form.classList.toggle('d-none', json);
      ta.classList.toggle('d-none', !json);
      form.innerHTML = schema ? paramFields(schema, vals) : '';
      ta.value = JSON.stringify(vals, null, 1);
    };
    sel.onchange = () => { vals = {}; sw.checked = false; draw(); };
    sw.onchange = () => {
      const schema = typ()?.params;
      if (sw.checked && schema) vals = collectParams(form, schema);
      else { try { vals = ta.value.trim() ? JSON.parse(ta.value) : {}; } catch (e) { sw.checked = true; return alert('JSON inválido.'); } }
      draw();
    };
    draw();
    body.querySelector('#jGo').onclick = async ev => {
      const msg = body.querySelector('#jMsg'), gb = x => x === '' ? 0 : Math.round(parseFloat(x) * 1024);
      let params;
      const schema = typ()?.params;
      if (schema && !sw.checked) params = collectParams(form, schema);
      else try { params = v('jParams') ? JSON.parse(v('jParams')) : {}; } catch (e) { msg.innerHTML = '<span class="text-danger">Parâmetros: JSON inválido.</span>'; return; }
      ev.target.disabled = true;
      try {
        const j = await A.api('job_create', {uuid, type: v('jType'), name: v('jName'), params, priority: +v('jPrio'), server_id: v('jSrv') ? +v('jSrv') : null,
          category: v('jCat') || null, preemptible: body.querySelector('#jPre').checked && (v('jCat') || 'batch') === 'batch',
          timeout: Math.round(parseFloat(v('jTimeout') || '24') * 3600), max_attempts: +v('jAtt') || 1, auto_recover: body.querySelector('#jAuto').checked,
          requirements: {gpus: +v('jGpus') || 0, vram_mb: gb(v('jVram')), mem_mb: gb(v('jMem')), cpus: +v('jCpus') || 0, disk_mb: gb(v('jDisk')), models: v('jModels'), tags: v('jTags')},
          inputs: v('jIn'), outputs: v('jOut')});
        await A.refresh();
        if (j.warning) alert(j.warning);
        view(j.uuid);
      } catch (e) { msg.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; ev.target.disabled = false; }
    };
  }

  // ── detalhe ──
  function refsHtml(refs) {
    return refs?.length ? refs.map(r => `<div><span class="badge bg-light text-dark border">${esc(r.kind)}</span> <code>${esc(r.ref)}</code>${r.name ? ' ' + esc(r.name) : ''}</div>`).join('') : '<span class="ai-meta">—</span>';
  }
  let logKeep = {};
  async function view(uuid) {
    clearTimeout(timer);
    let j;
    try { j = (await A.api('job_get', null, {uuid})).job; } catch (e) { return alert(e.message); }
    const live = LIVE.includes(j.status);
    const srvs = A.data.servers.filter(s => s.paired && supports(s) && s.can_manage);
    const kv = (k, v) => `<tr><th class="ai-meta fw-normal text-nowrap pe-3">${k}</th><td>${v}</td></tr>`;
    const produced = Array.isArray(j.result?.outputs) ? j.result.outputs.filter(r => r && r.kind && r.ref) : [];
    const body = A.modal(`${j.name} — ${ST[j.status]?.[1] || j.status}`, `
      <div class="mb-2">${stateCell(j)}${live && j.progress ? `<div class="mt-1">${metricsHtml(j.progress)}</div>` : ''}</div>
      ${j.status === 'interrupted' ? `<div class="alert alert-warning small py-2">${esc(j.error || 'interrompida')}<br>
        A execução pode continuar no servidor: se o agente voltar a reportá-la, a tarefa é reconciliada sozinha. <b>Recuperar</b> retoma-a no mesmo servidor
        (ou arranca outra lá, com <code>ctx.resume</code> a apontar para os checkpoints desta); <b>Repetir</b> começa do zero e a execução antiga é parada quando reaparecer.</div>`
        : j.error && j.status !== 'completed' ? `<div class="alert alert-${j.status === 'cancelled' ? 'secondary' : j.status === 'queued' ? 'warning' : 'danger'} small py-1">${esc(j.error)}</div>` : ''}
      <div class="row">
        <div class="col-md-7"><table class="table table-sm small mb-2"><tbody>
          ${kv('UUID', `<code>${esc(j.uuid)}</code>`)}${kv('Tipo', `<code>${esc(j.type)}</code>${(() => { const t = types(A.data).find(t => t.id === j.type); return t ? ` · <i class="bi ${(RT[t.runtime] || RT.python)[0]}"></i> ${esc((RT[t.runtime] || RT.python)[1])}${resTxt(t.resources) ? ' · reserva ' + esc(resTxt(t.resources)) : ''}` : ''; })()}`)}
          ${kv('Prioridade', j.status === 'queued' && j.can_manage ? `<select class="form-select form-select-sm d-inline-block w-auto" id="jvPrio">${PRIOS.map(n => `<option${n === j.priority ? ' selected' : ''}>${n}</option>`).join('')}</select>` : j.priority)}
          ${kv('Categoria', catBadge(j) + (j.preemptible ? ' · interrompível' : '') + (j.preemptions ? ` · suspensa ${j.preemptions}×` : ''))}
          ${kv('Servidor', where(j) + (j.server_id && j.gpus?.length ? ` · GPU ${j.gpus.join(',')}` : ''))}${j.sched_note ? kv('Escalonador', esc(j.sched_note)) : ''}
          ${kv('Requisitos', esc(reqTxt(j.requirements)) || '<span class="ai-meta">nenhum</span>')}
          ${kv('Timeout', A.dur(j.timeout))}${kv('Tentativas', `${j.attempts} atribuição(ões) · ${j.failures} falha(s) · máx. ${j.max_attempts}${j.auto_recover ? ' · recuperação automática' : ''}`)}
          ${kv('Criada', `${esc(j.created_at)} por ${esc(j.created_by)}`)}
          ${j.started_at ? kv('Execução', `${esc(j.started_at)}${j.ended_at ? ' → ' + esc(j.ended_at) : ''} · ${durOf(j)}`) : ''}
          ${j.run_id ? kv('Execução actual', `<code>${esc(j.run_id)}</code>`) : ''}
          ${j.status === 'running' && j.lease_expires ? kv('Lease', `até ${when(j.lease_expires)} · último relatório há ${esc(A.ago(j.last_report))}`) : ''}
          ${j.recover_of ? kv('Recupera', `<code>${esc(j.recover_of.slice(0, 8))}</code>`) : ''}
        </tbody></table></div>
        <div class="col-md-5 small"><div class="fw-semibold">Parâmetros</div><pre class="small bg-light border p-1 mb-2" style="max-height:120px;overflow:auto">${esc(JSON.stringify(j.params, null, 1))}</pre>
          <div class="fw-semibold">Entradas</div>${refsHtml(j.inputs)}<div class="fw-semibold mt-1">Resultados</div>${refsHtml(j.outputs)}
          ${produced.length ? `<div class="fw-semibold mt-1">Produzidos pelo plugin</div>${refsHtml(produced)}` : ''}</div>
      </div>
      <div class="d-flex flex-wrap gap-2 mb-3">
        ${j.can_manage && (live || j.status === 'interrupted') && !j.cancel_requested ? '<button class="btn btn-outline-danger btn-sm" data-a="cancel"><i class="bi bi-x-lg"></i> Cancelar</button>' : ''}
        ${j.can_manage && ['interrupted', 'failed'].includes(j.status) && (j.server_id || j.runs.length) ? '<button class="btn btn-outline-warning btn-sm" data-a="recover"><i class="bi bi-bandaid"></i> Recuperar</button>' : ''}
        ${j.can_manage && ['failed', 'cancelled', 'interrupted'].includes(j.status) ? `<div class="input-group input-group-sm w-auto"><button class="btn btn-outline-primary" data-a="retry"><i class="bi bi-arrow-repeat"></i> Repetir</button>
          <select class="form-select form-select-sm" id="jvSrv"><option value="">qualquer servidor</option>${srvs.map(s => `<option value="${s.id}"${s.id === j.pin_server_id ? ' selected' : ''}>${esc(s.name)}</option>`).join('')}</select></div>` : ''}
        <button class="btn btn-outline-secondary btn-sm" data-a="dup"><i class="bi bi-files"></i> Duplicar</button>
        <span class="small" id="jvMsg"></span>
      </div>
      ${j.runs.length ? `<div class="fw-semibold small">Execuções</div><div class="table-responsive"><table class="table table-sm small">
        <thead><tr><th>run_id</th><th>#</th><th>Servidor</th><th>Estado</th><th>Atribuída</th><th>Início → fim</th><th>Detalhe</th></tr></thead><tbody>
        ${j.runs.map(r => `<tr${r.current ? ' class="table-active"' : ''}><td><code title="${esc(r.run_id)}">${esc(r.run_id.slice(0, 8))}</code>${r.current ? ' <span class="ai-meta">actual</span>' : ''}${r.recover_of ? ` <span class="ai-meta" title="recupera ${esc(r.recover_of)}">↺</span>` : ''}</td>
          <td>${r.attempt}</td><td>${esc(srvName(r.server_id))}</td><td>${badge(r.status, RUNST)}</td><td>${when(r.assigned_at)}</td>
          <td>${when(r.started_at)}${r.ended_at ? ' → ' + when(r.ended_at) : ''}</td><td class="ai-meta">${esc(r.detail || '')}${r.local_id ? ` <code>${esc(r.local_id)}</code>` : ''}</td></tr>`).join('')}</tbody></table></div>` : ''}
      ${j.result ? `<div class="fw-semibold small">Resultado</div><pre class="small bg-light border p-2" style="max-height:200px;overflow:auto">${esc(JSON.stringify(j.result, null, 1))}</pre>` : ''}
      ${!live && j.progress?.metrics ? `<div class="mb-2 small">Últimas métricas: ${metricsHtml(j.progress)}</div>` : ''}
      <div class="d-flex align-items-center"><span class="fw-semibold small">Log</span>
        <div class="btn-group btn-group-sm ms-2" role="group">${j.log_inc ? '<button class="btn btn-outline-secondary active" data-log="out">stdout</button><button class="btn btn-outline-secondary" data-log="err">stderr</button>' : ''}</div>
        <span class="ai-meta small ms-2">${j.log_inc ? 'incremental: só o texto novo, enquanto corre' : 'stdout e, depois de «── stderr ──», o stderr'}</span></div>
      <div id="jvLog"></div>`);
    const showLog = stream => {
      const box = body.querySelector('#jvLog');
      if (!j.log_inc && j.log) { box.innerHTML = `<pre class="small bg-light border p-2" style="max-height:320px;overflow:auto;white-space:pre-wrap">${esc(j.log)}</pre>`; return; }
      logKeep = A.keepLog(logKeep, j.uuid + ':' + stream, box, el => A.logView(el, from => A.api('job_log', null, {uuid: j.uuid, stream, from})));
      body.querySelectorAll('[data-log]').forEach(x => x.classList.toggle('active', x.dataset.log === stream));
    };
    showLog(logKeep.key === j.uuid + ':err' ? 'err' : 'out');
    body.querySelectorAll('[data-log]').forEach(b => b.onclick = () => showLog(b.dataset.log));
    const pr = body.querySelector('#jvPrio');
    if (pr) pr.onchange = async () => { try { await A.api('job_priority', {uuid: j.uuid, priority: +pr.value}); await A.refresh(); } catch (e) { alert(e.message); } };
    body.onclick = async ev => {
      const b = ev.target.closest('[data-a]');
      if (!b) return;
      const msg = body.querySelector('#jvMsg');
      if (b.dataset.a === 'dup') return launch(j);
      if (b.dataset.a === 'cancel' && !confirm('Cancelar esta tarefa?' + (j.status !== 'queued' ? ' O agente pára o processo no próximo heartbeat.' : ''))) return;
      if (b.dataset.a === 'retry' && j.status === 'interrupted' && !confirm('Repetir do zero? Se a execução actual ainda estiver a correr no servidor, é parada quando o agente voltar a comunicar.')) return;
      b.disabled = true;
      try {
        if (b.dataset.a === 'cancel') await A.api('job_cancel', {uuid: j.uuid});
        if (b.dataset.a === 'retry') { const sv = body.querySelector('#jvSrv').value; await A.api('job_retry', {uuid: j.uuid, server_id: sv ? +sv : null}); }
        if (b.dataset.a === 'recover') await A.api('job_recover', {uuid: j.uuid});
        await A.refresh();
        view(j.uuid);
      } catch (e) { msg.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; b.disabled = false; }
    };
    const title = document.getElementById('aiModalTitle').textContent;
    if (live) timer = setTimeout(() => { if (A.modalOpen() && document.getElementById('aiModalTitle').textContent === title) view(j.uuid); }, 3000);
  }

  function render(container, data, params) {
    el = container.appendChild(document.createElement('div'));
    el.addEventListener('click', async ev => {
      const f = ev.target.closest('[data-filter]');
      if (f) { filter = f.dataset.filter; return onData(A.data); }
      const b = ev.target.closest('[data-act]');
      if (!b) return;
      ev.preventDefault();
      const a = b.dataset.act, uuid = b.dataset.uuid;
      if (a === 'new') return launch();
      if (a === 'sched') return schedConfig();
      if (a === 'view') return view(uuid);
      try {
        if (a === 'cancel' && !confirm('Cancelar esta tarefa?')) return;
        if (a === 'cancel') await A.api('job_cancel', {uuid});
        if (a === 'retry') await A.api('job_retry', {uuid});
        await A.refresh();
      } catch (e) { alert(e.message); }
    });
    onData(data);
    if (params?.job) view(params.job);
  }
  function onData(d) {
    if (!el) return;
    const old = d.servers.filter(s => s.paired && !supports(s)).length;
    el.innerHTML = `
      <h4><i class="bi bi-list-task"></i> Jobs</h4>
      <div class="ai-meta mb-3">Job Manager distribuído: as tarefas ficam em fila no PK e cada agente vai buscá-las no seu heartbeat (a ligação parte sempre do servidor).
        Cada atribuição tem um identificador de execução e um lease de ${Math.round((d.job_lease || 300) / 60)} min; uma falha de comunicação não pára a tarefa — fica
        <i>interrompida</i> no PK e é reconciliada quando o agente voltar. Os tipos são plugins de pacotes assinados: não se executam comandos livres.
        ${old ? `<br><span class="text-warning">${old} servidor(es) com agente anterior à 2.4 não recebem tarefas.</span>` : ''}</div>
      ${tableHtml(d)}${localHtml(d)}`;
  }

  A.register('jobs', {render, onData, destroy() { el = null; clearTimeout(timer); }});
})();
