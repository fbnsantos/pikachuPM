// AI Image → Installations: Installation Manager (receitas versionadas e assinadas, executadas pelos agentes)
// + o que está instalado em cada servidor (agente, release, serviço, pacotes).
// Fluxo: publicar receita (admin) → dry-run → pedir instalação → aprovação de um admin → o agente executa →
// verificação após instalação. Dry-run e verificação não alteram nada e não precisam de aprovação.
(function () {
  const A = window.AIIMG, esc = A.esc;
  let el = null, timer = null;
  const MODE = {dry_run: 'dry-run', apply: 'instalação', verify: 'verificação', recover: 'recuperação'};
  const ST = {awaiting: ['warning text-dark', 'aguarda aprovação'], queued: ['secondary', 'em fila'], sent: ['info', 'enviada'],
              running: ['primary', 'a correr'], done: ['success', 'concluída'], failed: ['danger', 'falhou'],
              cancelled: ['dark', 'cancelada'], rejected: ['dark', 'rejeitada']};
  const STEP = {ok: ['success', 'já feito'], done: ['success', 'feito'], planned: ['info', 'a fazer'], skipped: ['secondary', 'saltado'],
                blocked: ['danger', 'bloqueado']};
  const OPS = {apt_repo: 'repositório apt', apt_install: 'pacotes apt', systemd_enable: 'activar serviço', service_restart: 'reiniciar serviço',
               group_add: 'grupo do utilizador', nvidia_ctk_runtime: 'runtime NVIDIA no Docker', venv_create: 'ambiente Python', pip_install: 'pacotes pip', pk_shell_agent: 'agente da Shell remota'};
  const ACTIVE = ['awaiting', 'queued', 'sent', 'running'];
  const badge = st => { const [c, t] = ST[st] || ['secondary', st]; return `<span class="badge bg-${c}">${esc(t)}</span>`; };

  // ── agente (o que já existia) ──
  function svc(s) {
    const i = s.runtime?.install;
    if (!i) return s.proto >= 2 ? '<span class="ai-meta">—</span>' : '';
    const mode = {user: 'systemd (utilizador)', system: 'systemd (sistema)', none: 'sem serviço'}[i.mode] || '?';
    return esc(mode) + (i.kill_mode === 'control-group' ? ' <span class="badge bg-warning text-dark" title="Parar/reiniciar o serviço termina também os trabalhos. Reinstala com sudo … --install --user … para usar KillMode=process.">trabalhos param com o serviço</span>' : '');
  }
  function pkgs(s) {
    const p = Object.entries(s.runtime?.packages || {}).filter(([, e]) => e.active);
    const pl = s.runtime?.plugins || [];
    if (!p.length && !pl.length) return '<span class="ai-meta">—</span>';
    return p.map(([n, e]) => `${esc(n)} v${esc(e.version || '?')}`).join(', ') + (pl.length ? `<div class="ai-meta">${pl.map(x => `<code title="${esc(x.description)}">${esc(x.id)}</code>`).join(' ')}</div>` : '');
  }
  const supports = s => (s.runtime?.features || []).includes('recipes');

  // ── receitas ──
  function latest(d) {   // rid → versão activa mais recente (a lista vem ordenada por versão descendente)
    const out = {};
    for (const r of d.recipes || []) if (r.status === 'active' && !out[r.rid]) out[r.rid] = r;
    return out;
  }
  function recipesHtml(d) {
    const L = Object.values(latest(d));
    const disk = (d.disk_recipes || []).filter(r => r.is_new);
    return `
      <div class="d-flex align-items-center gap-2 mb-2 flex-wrap"><h5 class="mb-0">Receitas</h5>
        <span class="ai-meta">operações autorizadas e verificações declaradas; nenhuma executa comandos livres; drivers NVIDIA e kernel nunca são alterados</span></div>
      ${d.is_admin && disk.length ? `<div class="alert alert-info py-2 small">Receitas novas no disco (<code>assets/aiimage/recipes/</code>):
        ${disk.map(r => `<span class="me-3 text-nowrap">${esc(r.title || r.rid)} v${esc(r.version)}${r.published ? ` <span class="ai-meta">(publicada v${esc(r.published)})</span>` : ''}
          ${r.valid ? `<button class="btn btn-sm btn-primary ms-1" data-act="publish" data-rid="${esc(r.rid)}">Publicar</button>` : '<span class="badge bg-danger">inválida</span>'}</span>`).join('')}</div>` : ''}
      ${L.length ? `<div class="row g-2 mb-3">${L.map(r => `<div class="col-md-6 col-xl-4"><div class="ai-stat h-100">
          <div class="d-flex justify-content-between"><b>${esc(r.title)}</b><span class="ai-meta">v${esc(r.version)}</span></div>
          <div class="small">${esc(r.description)}</div>
          <div class="ai-meta mt-1">${r.privileged ? '<span class="badge bg-warning text-dark" title="Precisa de root: o agente usa sudo -n (sem password) ou corre como root">root</span> ' : '<span class="badge bg-light text-dark">sem root</span> '}
            ${(r.operations || []).map(o => esc(OPS[o] || o)).join(' · ')}</div>
          ${r.depends?.length ? `<div class="ai-meta">depende de: ${r.depends.map(esc).join(', ')}</div>` : ''}
          ${d.is_admin ? `<div class="mt-1"><button class="btn btn-link btn-sm p-0 text-danger" data-act="retire" data-id="${r.id}">retirar v${esc(r.version)}</button></div>` : ''}
        </div></div>`).join('')}</div>` : `<div class="ai-empty mb-3">Sem receitas publicadas.${d.is_admin ? ' Publica as do disco acima.' : ' Um administrador tem de as publicar.'}</div>`}`;
  }

  function cell(d, s, r) {
    const st = d.install_state?.[s.id]?.[r.rid];
    const act = (d.installs || []).find(i => i.server_id === s.id && i.rid === r.rid && ACTIVE.includes(i.status));
    let h = '<span class="ai-meta">—</span>';
    if (st && st.ok && st.mode === 'recover') h = '<span class="ai-meta">desfeita</span>';
    else if (st && st.ok) h = `<span class="text-success" title="${esc(MODE[st.mode])} ${esc(st.at)}"><i class="bi bi-check-circle-fill"></i> v${esc(st.version)}</span>`;
    else if (st) h = `<span class="text-danger" title="${esc(st.error || '')}"><i class="bi bi-x-circle-fill"></i> ${esc(MODE[st.mode])}</span>`;
    if (act) h += ` <span class="d-block">${badge(act.status)}${act.status === 'running' && act.progress ? ` <span class="ai-meta">${Math.round(act.progress.pct || 0)}%</span>` : ''}</span>`;
    return `<td class="small text-center" style="cursor:pointer" data-act="open" data-sid="${s.id}" data-rid="${esc(r.rid)}">${h}</td>`;
  }
  function matrixHtml(d, P) {
    const L = Object.values(latest(d));
    if (!L.length || !P.length) return '';
    return `<h5>Estado nos servidores</h5>
      <div class="ai-meta mb-1">Clica numa célula para dry-run, verificação ou pedir a instalação.</div>
      <div class="table-responsive mb-3"><table class="table table-sm table-bordered align-middle">
        <thead><tr><th>Servidor</th>${L.map(r => `<th class="small text-center">${esc(r.title)}</th>`).join('')}</tr></thead><tbody>
        ${P.map(s => `<tr><td class="text-nowrap"><span class="ai-dot ${A.stateOf(s)[0]}"></span> ${esc(s.name)}
            ${s.maintenance ? ' <span class="badge bg-warning text-dark">manutenção</span>' : ''}
            ${supports(s) ? '' : ' <span class="badge bg-secondary" title="Actualiza o agente para 2.3 ou superior">agente sem receitas</span>'}</td>
          ${supports(s) && s.can_manage ? L.map(r => cell(d, s, r)).join('') : `<td colspan="${L.length}" class="ai-meta small">${supports(s) ? 'só o dono ou um administrador' : '—'}</td>`}</tr>`).join('')}
        </tbody></table></div>`;
  }

  function opsHtml(d) {
    const I = d.installs || [];
    if (!I.length) return '';
    const name = id => A.server(id)?.name || ('#' + id);
    const row = i => `<tr class="${i.status === 'awaiting' ? 'table-warning' : ''}">
        <td class="small">#${i.id}</td><td>${esc(name(i.server_id))}</td><td>${esc(i.rid)} <span class="ai-meta">v${esc(i.version)}</span></td>
        <td class="small">${esc(MODE[i.mode] || i.mode)}${i.recover_of ? ` de #${i.recover_of}` : ''}</td>
        <td>${badge(i.status)}${i.status === 'running' && i.progress ? `<div style="min-width:120px">${A.bar(i.progress.pct)}<span class="ai-meta">${esc(i.progress.msg || '')}</span></div>` : ''}
          ${i.error ? `<div class="small text-danger text-truncate" style="max-width:320px" title="${esc(i.error)}">${esc(i.error)}</div>` : ''}</td>
        <td class="small">${esc(i.requested_by)} <span class="ai-meta">${esc(A.ago(i.requested_at))}</span>${i.approved_by ? `<div class="ai-meta">${i.status === 'rejected' ? 'rejeitada' : 'aprovada'} por ${esc(i.approved_by)}</div>` : ''}</td>
        <td class="text-nowrap"><button class="btn btn-sm btn-outline-secondary" data-act="view" data-id="${i.id}">${i.status === 'awaiting' && d.is_admin ? 'Rever e aprovar' : 'Ver'}</button>
          ${['awaiting', 'queued'].includes(i.status) && A.server(i.server_id)?.can_manage ? `<button class="btn btn-sm btn-outline-danger" data-act="cancel" data-id="${i.id}">Cancelar</button>` : ''}</td></tr>`;
    const wait = I.filter(i => i.status === 'awaiting');
    return `<h5>Operações</h5>
      ${wait.length ? `<div class="alert alert-warning py-2 small mb-2"><b>${wait.length}</b> pedido(s) de instalação/recuperação aguardam aprovação de um administrador.</div>` : ''}
      <div class="table-responsive mb-3"><table class="table table-sm align-middle">
        <thead><tr><th>#</th><th>Servidor</th><th>Receita</th><th>Modo</th><th>Estado</th><th>Pedido</th><th></th></tr></thead>
        <tbody>${I.slice(0, 40).map(row).join('')}</tbody></table></div>`;
  }

  function agentHtml(P) {
    return `<h5 class="mt-2">Agente</h5>
      <div class="ai-meta mb-2">Agente instalado em cada servidor. Para emparelhar um servidor novo vai a <a href="#/servers">Servers</a>; versões e actualizações em <a href="#/updates">Agent Updates</a>.</div>
      ${P.length ? `<div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th>Servidor</th><th>Agente</th><th>Release</th><th>Serviço</th><th>Pacotes / plugins</th><th>Sistema</th><th>Python</th><th>Utilizador</th><th>Emparelhado</th></tr></thead><tbody>
        ${P.map(s => `<tr>
          <td><span class="ai-dot ${A.stateOf(s)[0]}"></span> ${esc(s.name)}<div class="ai-meta">${esc(s.hostname || '')}</div></td>
          <td>v${esc(s.agent_version || '?')}${s.proto < 2 ? ' <span class="badge bg-secondary">antigo</span>' : ''}</td>
          <td>${s.release_version ? 'v' + esc(s.release_version) : '—'} ${s.proto >= 2 ? (s.signed ? '<i class="bi bi-patch-check text-success" title="Release assinada"></i>' : '<span class="ai-meta">sem assinatura</span>') : ''}</td>
          <td class="small">${svc(s)}</td>
          <td class="small">${pkgs(s)}</td>
          <td class="small">${esc(s.os || '')}</td>
          <td class="small">${esc(s.metrics?.python || '')}</td>
          <td class="small">${esc(s.agent_user || '')}</td>
          <td class="small">${esc(s.paired_at || '')}</td></tr>`).join('')}</tbody></table></div>` : '<div class="ai-empty">Sem servidores emparelhados.</div>'}
      <div class="ai-stat mt-3 small">
        <div class="fw-semibold mb-1">Estrutura no servidor</div>
        <div><code>~/.local/share/pk-aiimage/pk_aiimage_agent.py</code> — bootstrap/supervisor (o que o serviço <code>pk-aiimage-agent</code> arranca; traz os módulos embebidos para se reconstruir)</div>
        <div><code>~/.local/share/pk-aiimage/releases/&lt;versão&gt;/</code> — releases (bootstrap + módulos <code>pkagent_*.py</code> + worker; actual + anterior, para rollback); <code>current</code> aponta para a actual</div>
        <div><code>~/.local/share/pk-aiimage/packages/&lt;nome&gt;/&lt;versão&gt;/</code> — pacotes do PK (plugins); <code>current</code> aponta para a activa</div>
        <div><code>~/.local/share/pk-aiimage/data/</code> — datasets, models (registo local), results (saída dos plugins), cache · <code>data/envs/&lt;nome&gt;/</code> — ambientes Python das receitas</div>
        <div><code>~/.local/share/pk-aiimage/installs/</code> — pedidos, diário (para recuperação) e resultado das receitas</div>
        <div><code>~/.local/share/pk-aiimage/jobs/</code> — registo dos trabalhos, plugins e receitas</div>
        <div><code>~/.config/pk-aiimage/agent.json</code> — token e chave pública fixada · <code>state.json</code> — estado das releases</div>
        <div class="mt-1">Estado local: <code>python3 ~/.local/share/pk-aiimage/pk_aiimage_agent.py --status</code></div>
      </div>`;
  }

  // ── formulário de parâmetros (a mesma ordem gera o mesmo JSON que o dry-run) ──
  function paramsForm(r) {
    const ps = Object.entries(r.params || {});
    if (!ps.length) return '<div class="ai-meta">Sem parâmetros.</div>';
    return ps.map(([k, p]) => {
      const id = 'aiP_' + k, def = p.default;
      if (p.type === 'bool') return `<div class="form-check"><input class="form-check-input" type="checkbox" id="${id}" data-p="${esc(k)}" data-t="bool" ${def ? 'checked' : ''}><label class="form-check-label small" for="${id}">${esc(k)}</label></div>`;
      const opts = p.type === 'choice' ? p.choices : p.type === 'cuda' ? ['auto', 'cpu', 'cu118', 'cu121', 'cu124', 'cu126', 'cu128'] : null;
      return `<div class="row g-1 align-items-center mb-1"><label class="col-4 small" for="${id}">${esc(k)} <span class="ai-meta">(${esc(p.type)})</span></label><div class="col-8">
        ${opts ? `<select class="form-select form-select-sm" id="${id}" data-p="${esc(k)}">${opts.map(o => `<option ${o === def ? 'selected' : ''}>${esc(o)}</option>`).join('')}</select>`
               : `<input class="form-control form-control-sm" id="${id}" data-p="${esc(k)}" value="${esc(def ?? '')}">`}</div></div>`;
    }).join('') + (r.params.cuda ? '<div class="ai-meta">auto: a variante CUDA é escolhida pela versão CUDA máxima do driver instalado (sem GPU → cpu).</div>' : '');
  }
  function readParams(root, r) {
    const out = {};
    for (const k of Object.keys(r.params || {})) {
      const i = root.querySelector(`[data-p="${CSS.escape(k)}"]`);
      out[k] = i.dataset.t === 'bool' ? i.checked : i.value.trim();
    }
    return out;
  }
  const same = (a, b) => JSON.stringify(a || {}) === JSON.stringify(b || {});

  function openCell(sid, rid) {
    const s = A.server(sid), r = latest(A.data)[rid];
    if (!s || !r) return;
    const body = A.modal(`${r.title} — ${s.name}`, `
      <div class="small mb-2">${esc(r.description)}</div>
      <div class="row g-3">
        <div class="col-md-6">
          <div class="fw-semibold small">Passos (v${esc(r.version)})</div>
          <ol class="small mb-2">${r.steps.map(x => `<li>${esc(x.title)} <span class="ai-meta">${esc(OPS[x.op] || x.op)}</span></li>`).join('')}</ol>
          <div class="fw-semibold small">Verificação após instalação</div>
          <ul class="small mb-2">${r.verify.map(v => `<li>${esc(v)}</li>`).join('')}</ul>
          <div class="fw-semibold small">Recuperação</div>
          <div class="small mb-2">${r.recover?.undo?.length ? 'desfaz: ' + r.recover.undo.map(o => esc(OPS[o] || o)).join(', ') + (r.recover.auto ? ' (automática se falhar)' : ' (a pedido)') : 'sem passos de recuperação'}
            ${r.recover?.notes ? `<div class="ai-meta">${esc(r.recover.notes)}</div>` : ''}</div>
          <div class="ai-meta">Requisitos: <code>${esc(JSON.stringify(r.requires))}</code>${r.depends?.length ? ' · depende de ' + r.depends.map(esc).join(', ') : ''}</div>
          ${r.privileged ? '<div class="alert alert-warning small py-1 mt-2">Precisa de root no servidor: o agente usa <code>sudo -n</code> (sem password) ou corre como root. Sem isso o dry-run indica-o e nada é alterado.</div>' : ''}
        </div>
        <div class="col-md-6">
          <div class="fw-semibold small mb-1">Parâmetros</div><div id="aiParams">${paramsForm(r)}</div>
          <div class="d-flex flex-wrap gap-2 mt-3">
            <button class="btn btn-outline-primary btn-sm" data-m="dry_run"><i class="bi bi-eye"></i> Dry-run</button>
            <button class="btn btn-outline-secondary btn-sm" data-m="verify"><i class="bi bi-clipboard-check"></i> Verificar</button>
            <button class="btn btn-primary btn-sm" data-m="apply"><i class="bi bi-download"></i> Pedir instalação</button>
          </div>
          <div class="ai-meta mt-1">Dry-run e verificação não alteram nada. A instalação exige um dry-run bem sucedido com os mesmos parâmetros (24 h) e a aprovação de um administrador.</div>
          <div id="aiCellMsg" class="small mt-2"></div>
          <div id="aiLastDry" class="mt-2"></div>
        </div>
      </div>`);
    const dry = (A.data.installs || []).find(i => i.server_id === sid && i.rid === rid && i.mode === 'dry_run' && i.version === r.version);
    if (dry) body.querySelector('#aiLastDry').innerHTML = `<div class="small">Último dry-run: #${dry.id} ${badge(dry.status)} <span class="ai-meta">${esc(A.ago(dry.ended_at || dry.requested_at))}</span>
      ${same(dry.params, readParams(body, r)) ? '' : '<span class="ai-meta">(outros parâmetros)</span>'} <button class="btn btn-link btn-sm p-0" data-view="${dry.id}">ver plano</button></div>`;
    body.onclick = async ev => {
      const v = ev.target.closest('[data-view]');
      if (v) return view(+v.dataset.view);
      const b = ev.target.closest('[data-m]');
      if (!b) return;
      const msg = body.querySelector('#aiCellMsg');
      b.disabled = true;
      try {
        const j = await A.api('install_create', {server_id: sid, rid, mode: b.dataset.m, params: readParams(body, r)});
        await A.refresh();
        if (b.dataset.m === 'apply') msg.innerHTML = `<span class="text-success">Pedido #${j.id} criado: aguarda aprovação de um administrador (em Operações).</span>`;
        else return view(j.id);
      } catch (e) { msg.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; }
      b.disabled = false;
    };
  }

  // ── detalhe de uma operação (com a confirmação administrativa) ──
  function resultHtml(res) {
    if (!res) return '';
    const li = (ok, t, d) => `<li class="${ok ? '' : 'text-danger'}"><i class="bi bi-${ok ? 'check' : 'x'}-lg"></i> <b>${esc(t)}</b> <span class="ai-meta">${esc(d)}</span></li>`;
    return `
      ${res.requirements?.length ? `<div class="fw-semibold small">Requisitos</div><ul class="list-unstyled small mb-2">${res.requirements.map(q => li(q.ok, q.check, q.detail)).join('')}</ul>` : ''}
      ${res.deps?.length ? `<div class="fw-semibold small">Dependências</div><ul class="list-unstyled small mb-2">${res.deps.map(q => li(q.ok, q.recipe, q.detail)).join('')}</ul>` : ''}
      ${res.steps?.length ? `<div class="fw-semibold small">Passos</div><table class="table table-sm small mb-2"><tbody>${res.steps.map(x => {
          const [c, t] = STEP[x.status] || ['secondary', x.status || '—'];
          return `<tr><td>${esc(x.title)}</td><td><span class="badge bg-${c}">${esc(t)}</span></td><td class="ai-meta">${esc(x.detail)}</td></tr>`; }).join('')}</tbody></table>` : ''}
      ${res.verify?.length ? `<div class="fw-semibold small">Verificação</div><ul class="list-unstyled small mb-2">${res.verify.map(q => li(q.ok, q.title, q.detail)).join('')}</ul>` : ''}
      ${res.recovered?.length ? `<div class="fw-semibold small">Recuperação</div><ul class="list-unstyled small mb-2">${res.recovered.map(q => li(q.ok, q.op, q.detail)).join('')}</ul>` : ''}
      ${res.notes?.length ? `<div class="alert alert-info small py-1">${res.notes.map(esc).join('<br>')}</div>` : ''}
      ${res.mode === 'dry_run' && res.ok ? `<div class="small mb-2">${res.would_change?.length ? 'Alteraria: <b>' + res.would_change.map(esc).join(', ') + '</b>' : '<b>Nada a fazer</b>: já está instalado.'}</div>` : ''}`;
  }
  let logKeep = {};
  async function view(id) {
    clearTimeout(timer);
    let i;
    try { i = (await A.api('install_get', null, {id})).install; } catch (e) { return alert(e.message); }
    const d = A.data, s = A.server(i.server_id);
    const rec = (d.recipes || []).find(r => r.rid === i.rid && r.version === i.version);
    let dry = null;
    if (i.status === 'awaiting' && i.dry_run_id) try { dry = (await A.api('install_get', null, {id: i.dry_run_id})).install; } catch (e) {}
    const body = A.modal(`#${i.id} · ${MODE[i.mode]} de ${i.rid} v${i.version} — ${s?.name || ''}`, `
      <div class="mb-2">${badge(i.status)} <span class="ai-meta">pedido por ${esc(i.requested_by)} ${esc(i.requested_at)}${i.approved_by ? ` · ${i.status === 'rejected' ? 'rejeitado' : 'aprovado'} por ${esc(i.approved_by)} ${esc(i.approved_at)}` : ''}
        ${i.started_at ? ` · início ${esc(i.started_at)}` : ''}${i.ended_at ? ` · fim ${esc(i.ended_at)}` : ''}</span>
        ${Object.keys(i.params || {}).length ? `<div class="ai-meta">parâmetros: <code>${esc(JSON.stringify(i.params))}</code></div>` : ''}</div>
      ${i.status === 'running' && i.progress ? `<div class="mb-2">${A.bar(i.progress.pct)}<span class="ai-meta">${Math.round(i.progress.pct || 0)}% · ${esc(i.progress.msg || '')}</span></div>` : ''}
      ${i.error ? `<div class="alert alert-danger small py-1">${esc(i.error)}</div>` : ''}
      ${i.status === 'awaiting' && d.is_admin ? `<div class="alert alert-warning small">
          <div class="fw-semibold mb-1">Confirmação administrativa</div>
          ${i.rid === 'remote-shell' && i.mode === 'apply' ? `<div>Abre acesso por terminal a este servidor, com o utilizador <b>${esc(s?.agent_user || '?')}</b>, a partir do PK. Quem o pode usar: <b>${i.params?.shared ? 'todos os utilizadores do PK' : 'só o dono do servidor (' + esc(s?.owner || '?') + ')'}</b>.</div>` : dry ? `<div class="mb-1">Plano do dry-run #${dry.id} (${esc(dry.ended_at)}):</div>${resultHtml(dry.result)}` : `<div>Recuperação: desfaz o que a instalação #${i.recover_of} registou no diário do servidor.</div>`}
          <div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="aiConfirm"><label class="form-check-label" for="aiConfirm">
            Revi o plano e autorizo a ${esc(MODE[i.mode])} de <b>${esc(i.rid)} v${esc(i.version)}</b> em <b>${esc(s?.name || '')}</b>${rec?.privileged ? ' (com root)' : ''}.</label></div>
          <div class="mt-2 d-flex gap-2"><button class="btn btn-success btn-sm" data-a="approve" disabled>Aprovar</button>
            <input class="form-control form-control-sm" style="max-width:260px" id="aiReason" placeholder="motivo (se rejeitar)">
            <button class="btn btn-outline-danger btn-sm" data-a="reject">Rejeitar</button></div></div>` : ''}
      ${resultHtml(i.result)}
      ${i.mode === 'apply' && ['done', 'failed'].includes(i.status) && i.result?.changed && s?.can_manage ? `<div class="mb-2"><button class="btn btn-outline-warning btn-sm" data-a="recover">Pedir recuperação (desfazer)</button>
        <span class="ai-meta">desfaz, pela ordem inversa, o que esta instalação registou e a receita autoriza; precisa de aprovação</span></div>` : ''}
      <div class="fw-semibold small">Log</div>
      <div id="aiInstLog"></div>
      <div class="small" id="aiViewMsg"></div>`);
    // registo incremental: só o texto novo, a cada 3 s enquanto corre (agentes antigos: o fim, guardado no PK)
    if (i.log_inc || !i.log) logKeep = A.keepLog(logKeep, 'inst:' + i.id, body.querySelector('#aiInstLog'), el => A.logView(el, from => A.api('install_log', null, {id: i.id, from})));
    else body.querySelector('#aiInstLog').innerHTML = `<pre class="small bg-light border p-2" style="max-height:360px;overflow:auto;white-space:pre-wrap">${esc(i.log)}</pre>`;
    const cb = body.querySelector('#aiConfirm');
    if (cb) cb.onchange = () => { body.querySelector('[data-a="approve"]').disabled = !cb.checked; };
    body.onclick = async ev => {
      const b = ev.target.closest('[data-a]');
      if (!b) return;
      const msg = body.querySelector('#aiViewMsg');
      try {
        if (b.dataset.a === 'approve') await A.api('install_approve', {id: i.id, confirm: true});
        if (b.dataset.a === 'reject') await A.api('install_reject', {id: i.id, reason: body.querySelector('#aiReason').value || 'rejeitada'});
        if (b.dataset.a === 'recover') {
          const j2 = await A.api('install_create', {server_id: i.server_id, rid: i.rid, mode: 'recover', recover_of: i.id, params: i.params || {}});
          msg.innerHTML = `<span class="text-success">Pedido de recuperação #${j2.id} criado: aguarda aprovação.</span>`;
          await A.refresh();
          return;
        }
        await A.refresh();
        view(i.id);
      } catch (e) { msg.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; }
    };
    if (ACTIVE.includes(i.status) && i.status !== 'awaiting') timer = setTimeout(() => { if (A.modalOpen()) view(i.id); }, 3000);
  }

  function render(container, data) {
    el = container.appendChild(document.createElement('div'));
    el.addEventListener('click', async ev => {
      const b = ev.target.closest('[data-act]');
      if (!b) return;
      const a = b.dataset.act;
      try {
        if (a === 'open') return openCell(+b.dataset.sid, b.dataset.rid);
        if (a === 'view') return view(+b.dataset.id);
        if (a === 'publish') {
          b.disabled = true;
          const j = await A.api('recipe_publish', {rid: b.dataset.rid});
          alert(`Receita ${j.rid} v${j.version} publicada e assinada.`);
        }
        if (a === 'retire' && !confirm('Retirar esta versão da receita? Pedidos novos passam a usar a versão anterior (se houver).')) return;
        if (a === 'retire') await A.api('recipe_retire', {id: +b.dataset.id});
        if (a === 'cancel' && !confirm('Cancelar esta operação?')) return;
        if (a === 'cancel') await A.api('install_cancel', {id: +b.dataset.id});
        await A.refresh();
      } catch (e) { alert(e.message); b.disabled = false; }
    });
    onData(data);
  }
  function onData(d) {
    if (!el) return;
    const P = d.servers.filter(s => s.paired);
    el.innerHTML = `
      <h4><i class="bi bi-box-seam"></i> Installations</h4>
      <div class="ai-meta mb-3">Installation Manager: receitas versionadas e assinadas pelo PK, executadas pelo agente de cada servidor com dry-run, progresso, logs, aprovação de um administrador e verificação após instalação. São idempotentes: o que já está feito é saltado.</div>
      ${recipesHtml(d)}${matrixHtml(d, P)}${opsHtml(d)}${agentHtml(P)}`;
  }

  A.register('installations', {render, onData, destroy() { el = null; clearTimeout(timer); }});
})();
