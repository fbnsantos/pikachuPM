// AI Image → AI Assistant: conversa com os agentes de anotação e processamento (api/aiimage_agentic.php).
//   #/assistant               conversa nova no contexto actual (projecto, dataset, versão), com o histórico do projecto ao lado
//   #/assistant?chat=<uuid>   uma conversa: cada instrução é uma execução com plano, recursos, progresso, resultados e propostas para decidir
//   #/assistant?run=<uuid>    uma execução lançada antes de haver conversas
// A página só pede: permissões, limites, plano e confirmações são validados no PK, e os modelos correm sempre nos servidores remotos.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, P = {}, gen = 0, timer = null, O = null, C = null, H = null, arch = false, q = '', G = {}, E = null, L = {}, armed = '', conf = {}, open = {}, busy = false, last = '';
  const ST = {queued: ['em fila', 'secondary'], running: ['a correr', 'primary'], awaiting: ['à espera de ti', 'warning text-dark'], done: ['concluída', 'success'], partial: ['parcial', 'info text-dark'], failed: ['falhada', 'danger'], cancelled: ['interrompida', 'dark'],
    pending: ['por decidir', 'warning text-dark'], approved: ['aprovado', 'success'], rejected: ['rejeitada', 'secondary'], replan: ['corrigido', 'secondary'], superseded: ['substituído', 'secondary'], starting: ['a preparar', 'secondary'], validated: ['validada', 'success'], accepted: ['aceite', 'success'], candidate: ['candidata', 'secondary'],
    completed: ['terminada', 'success'], assigned: ['atribuída', 'secondary'], interrupted: ['interrompida', 'warning text-dark'], corrected: ['corrigida', 'info text-dark']};
  const TOOL = {dataset_info: ['bi-info-circle', 'Resumo do dataset'], dataset_query: ['bi-funnel', 'Escolher imagens'], previous_images: ['bi-arrow-return-right', 'Imagens do resultado anterior'], dino_index: ['bi-database-gear', 'Índice DINOv3'], similar_search: ['bi-images', 'Imagens semelhantes (DINOv3)'],
    cluster: ['bi-grid-3x3-gap', 'Agrupar (DINOv3)'], detect: ['bi-binoculars', 'Detectar (Grounding DINO)'], segment: ['bi-stars', 'Segmentar (SAM 3)'], vlm_filter: ['bi-question-circle', 'Escolher por pergunta (VLM)'], vlm_classify: ['bi-tags', 'Classificar (VLM)'], vlm_verify: ['bi-patch-question', 'Verificar candidatas (VLM)'],
    propose: ['bi-plus-square-dotted', 'Gravar propostas'], request_review: ['bi-person-check', 'Pedir revisão'], publish_dataset: ['bi-lock', 'Publicar a versão'], train: ['bi-cpu', 'Treinar'], planner: ['bi-diagram-3', 'Planeamento (VLM)']};
  const RES = {images: 'imagens', candidates: 'candidatas', saved: 'propostas gravadas', groups: 'grupos', duplicates: 'repetidas', failed: 'falhadas', no: 'não', unsure: 'incertas', outside_version: 'fora da versão', truncated: 'cortado pelo limite', already_in_task: 'já em revisão', annotated_images: 'com anotações', launched: 'treino lançado'};
  const EX = [['Procurar', 'Mostra as imagens com {c}'], ['Procurar', 'Procura imagens semelhantes às de {c}', 'embed'], ['Anotar', 'Detecta {c} nas imagens por anotar', 'detect'], ['Segmentar', 'Detecta {c}, verifica cada caixa e segmenta', 'segment'],
    ['Classificar', 'Classifica as imagens por anotar em todas as classes', 'vlm'], ['Agrupar', 'Agrupa as imagens parecidas em 10 grupos', 'embed'], ['Treinar', 'Treina um modelo com esta versão', 'train'], ['Consultar', 'Quantas imagens tem o dataset?']];
  const NEED = {embed: 'um modelo DINOv3 ou um índice', detect: 'o Grounding DINO', segment: 'o SAM 3', vlm: 'um modelo visão-linguagem', train: 'um modelo base aprovado e um servidor com o pacote de treino'};
  const LBL = {max_iterations: 'planos', max_calls: 'chamadas de ferramentas', max_jobs: 'tarefas', max_image_ops: 'imagens processadas', max_proposals: 'propostas', max_minutes: 'minutos do motor'};
  const CSS = `<style>.as-wrap{display:grid;grid-template-columns:230px minmax(0,1fr);gap:18px}.as-hist{font-size:.86rem}.as-hist a.as-c{display:block;padding:6px 8px;border-radius:8px;color:inherit;text-decoration:none}.as-hist a.as-c:hover{background:#0d6efd14}.as-hist a.as-c.on{background:#0d6efd22}
    .as-me{margin:14px 0 6px auto;max-width:78%;width:fit-content;background:#0d6efd;color:#fff;border-radius:14px 14px 4px 14px;padding:8px 13px;white-space:pre-wrap;overflow-wrap:anywhere}.as-by{text-align:right;font-size:.75rem;color:#868e96}.as-ev{text-align:center;font-size:.78rem;color:#868e96;margin:6px 0}
    .as-bot{border:1px solid var(--bs-border-color,#dee2e6);border-radius:14px;padding:12px 14px;margin:8px 0}.as-plan{border-top:1px solid var(--bs-border-color,#dee2e6);margin-top:10px;padding-top:10px}.as-step{padding:7px 0;border-top:1px dashed var(--bs-border-color,#dee2e6)}
    .as-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:8px;margin:8px 0}.as-card{border:1px solid var(--bs-border-color,#dee2e6);border-radius:8px;overflow:hidden;font-size:.8rem}.as-card svg,.as-card img,.as-no{display:block;width:100%;height:115px;object-fit:contain;background:#1112}.as-no{display:flex;align-items:center;justify-content:center;color:#868e96;font-size:1.4rem}
    .as-comp{position:sticky;bottom:0;background:var(--bs-body-bg,#fff);border-top:1px solid var(--bs-border-color,#dee2e6);padding:10px 0 6px;z-index:5}.as-ann{display:flex;align-items:center;gap:4px}.as-ann button{padding:0 5px;line-height:1.3}
    @media(max-width:900px){.as-wrap{grid-template-columns:minmax(0,1fr)}.as-me{max-width:92%}}</style>`;
  const final = s => ['done', 'partial', 'failed', 'cancelled'].includes(s);
  const badge = s => { const [t, c] = ST[s] || [s, 'secondary']; return `<span class="badge bg-${c}">${esc(t)}</span>`; };
  const tool = t => { const [i, n] = TOOL[t] || ['bi-gear', t]; return `<i class="bi ${i}"></i> ${esc(n)}`; };
  const ver = () => A.ctx?.version_id || null, can = c => !!O && O.caps.includes(c);
  const gbv = mb => (mb / 1024).toFixed(mb % 1024 ? 1 : 0) + ' GB';
  const cfgKey = () => 'pkAssistant:' + (A.ctx?.dataset_id || 0);
  const say = m => { const e = el?.querySelector('#agMsg'); if (e) e.textContent = m || ''; };

  async function render(container, data, params) {
    el = container.appendChild(document.createElement('div'));
    clearTimeout(timer);   // a mesma página com outros parâmetros não passa por destroy()
    P = params || {}; gen++; C = null; G = {}; E = null; L = {}; armed = ''; conf = {}; open = {}; busy = false; last = ''; O = null; H = null; q = ''; arch = false;
    el.addEventListener('click', onClick);
    el.addEventListener('change', onChange);
    el.addEventListener('keydown', ev => { if (ev.target.id === 'agText' && ev.key === 'Enter' && !ev.shiftKey && !ev.isComposing) { ev.preventDefault(); send(false); } });
    el.addEventListener('toggle', onToggle, true);
    const my = gen;
    el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    try {
      if (P.chat || P.run) {
        await load(my);
        if (my !== gen) return;
        const v = C.chat || C.runs[P.run]?.run;   // a conversa é de outro projecto (ligação directa): o contexto acompanha-a
        if (v && v.project_id !== A.ctx?.project_id) await A.ctxFollow({project_id: v.project_id, dataset_id: v.dataset_id, version_id: v.version_id});
      }
      const [o, h] = await Promise.all([ver() ? A.api('ag_options', null, {version_id: ver()}) : null, history()]);
      if (my !== gen) return;
      O = o; H = h;
    } catch (e) { if (my === gen) el.innerHTML = `<div class="alert alert-danger">${esc(e.message)} <a href="#/assistant">nova conversa</a></div>`; return; }
    shell();
    poll();
  }
  function destroy() { gen++; clearTimeout(timer); el = null; }
  const history = () => ver() || A.ctx?.project_id ? A.api('ag_chats', null, Object.assign(ver() ? {version_id: ver()} : {project_id: A.ctx.project_id}, arch ? {archived: 1} : {}, q ? {q} : {})) : {chats: [], runs: []};
  // C = {chat, messages, runs{uuid: execução}}; uma execução antiga apresenta-se como uma conversa de uma só mensagem
  async function load(my) {
    let c;
    if (P.chat) c = await A.api('ag_chat_get', null, {uuid: P.chat});
    else {
      const d = await A.api('ag_get', null, {uuid: P.run});
      if (d.chat) { if (my === gen) A.go('assistant', {chat: d.chat}); }
      c = {chat: null, caps: d.caps, messages: [{id: 0, kind: 'ask', text: d.run.instruction, run: d.run.uuid, user: d.run.created_by, at: d.run.created_at}], runs: {[d.run.uuid]: d}};
    }
    if (my === gen) C = c;
  }
  const uuids = () => C ? [...new Set(C.messages.map(m => m.run))] : [];
  const cur = () => C ? C.runs[uuids().pop()] || null : null;
  const trainOn = d => d.calls.some(c => c.tool === 'train' && c.status === 'done' && ['queued', 'assigned', 'running'].includes(c.job?.status));
  function poll() {
    clearTimeout(timer);
    const act = C ? uuids().filter(u => C.runs[u] && (!final(C.runs[u].run.status) || trainOn(C.runs[u]))) : [];
    if (!act.length) return;
    const my = gen, d = cur(), slow = !d || final(d.run.status) || d.run.status === 'awaiting';
    timer = setTimeout(async () => {
      if (!document.hidden) {
        try {
          const r = await Promise.all(act.map(u => A.api('ag_get', null, {uuid: u})));
          if (my !== gen) return;
          r.forEach(x => { C.runs[x.run.uuid] = x; });
          await logs();
          if (my !== gen) return;
          thread();
        } catch (e) {}
      }
      if (my === gen) poll();
    }, slow ? 8000 : 3500);
  }
  async function logs() {
    for (const u of Object.keys(L)) if (open['log' + u]) { const l = await A.api('ag_log', null, {uuid: u, after: L[u].length ? L[u][L[u].length - 1].id : 0}); if (L[u]) L[u].push(...l.events); }
  }
  async function reload() { const my = gen; await load(my); if (my !== gen) return; thread(true); poll(); }

  // ── moldura: histórico, conversa, composição ──
  function shell() {
    const c = C?.chat, ct = A.ctxInfo;
    el.innerHTML = `${CSS}<div class="as-wrap"><aside class="as-hist"><a class="btn btn-sm btn-primary w-100 mb-2" href="#/assistant" data-a="new"><i class="bi bi-plus-lg"></i> Nova conversa</a>
        <input class="form-control form-control-sm mb-2" id="agQ" type="search" placeholder="Procurar nas conversas" aria-label="Procurar nas conversas" value="${esc(q)}"><div id="agHist"></div></aside>
      <section><div class="d-flex flex-wrap gap-2 align-items-center"><h4 class="m-0"><i class="bi bi-chat-dots"></i> <span id="agTitle">${esc(c ? c.title : C ? cur()?.run.name : 'AI Assistant')}</span></h4>
          ${c && can('run') ? `<span class="ms-auto d-flex gap-1"><button class="btn btn-sm btn-outline-secondary" data-a="rename" title="Mudar o nome"><i class="bi bi-pencil"></i></button><button class="btn btn-sm btn-outline-secondary" data-a="archive">${c.archived ? 'Reactivar' : 'Arquivar'}</button></span>` : ''}</div>
        <div id="agThread" aria-live="polite"></div>
        <div class="as-comp">${composer(ct)}</div></section></div>`;
    hist(); thread(true); settingsLoad();
  }
  function hist() {
    const e = el.querySelector('#agHist');
    if (!e) return;
    e.innerHTML = `${H.chats.map(c => `<a class="as-c ${c.uuid === P.chat ? 'on' : ''}" href="#/assistant?chat=${esc(c.uuid)}"><div class="text-truncate" title="${esc(c.title)}">${esc(c.title)}</div><div class="ai-meta text-truncate">${esc(c.dataset || '')} · ${esc(c.created_by || '')} · ${esc(A.ago(c.updated_at))}</div>${c.status ? badge(c.status) : ''}</a>`).join('') || `<div class="ai-meta p-2">${q ? 'Nada encontrado.' : arch ? 'Nenhuma conversa arquivada.' : 'Ainda não há conversas neste projecto.'}</div>`}
      <button class="btn btn-sm btn-link px-2" data-a="arch">${arch ? '« conversas activas' : 'ver arquivadas'}</button>
      ${H.runs.length ? `<details class="mt-1" ${P.run ? 'open' : ''}><summary class="ai-meta px-2">Execuções sem conversa (${H.runs.length})</summary>${H.runs.map(r => `<a class="as-c ${r.uuid === P.run ? 'on' : ''}" href="#/assistant?run=${esc(r.uuid)}"><div class="text-truncate">${esc(r.name)}</div>${badge(r.status)}</a>`).join('')}</details>` : ''}`;
  }
  function composer(ct) {
    if (!ver()) return '<div class="ai-empty">Escolhe um dataset e uma versão no topo para dar instruções ao agente.</div>';
    if (O.agg) return '<div class="alert alert-warning m-0">Um dataset agregado anota-se nas versões de origem. Escolhe uma delas no topo.</div>';
    if (!can('run')) return '<div class="ai-meta">O teu papel neste projecto permite ver as conversas, mas não dar instruções.</div>';
    if (P.run && !C?.chat) return '<div class="ai-meta">Esta execução foi lançada antes de haver conversas. <a href="#/assistant">Começar uma conversa</a></div>';
    if (C?.chat?.archived) return '<div class="ai-meta">Conversa arquivada: reactiva-a para continuar.</div>';
    const sel = (k, label) => `<div class="col-md-6"><label class="form-label small mb-0">${label}</label><select class="form-select form-select-sm" name="${k}"><option value="">não usar</option>${O.models[k].map((m, i) => `<option value="${esc(m.id + '|' + m.version)}" ${i === O.models[k].length - 1 ? 'selected' : ''}>${esc(m.name)} ${esc(m.version)}</option>`).join('')}</select></div>`;
    return `${O.servers.some(s => s.builtin) ? '' : '<div class="alert alert-info py-1 px-2 small mb-2">Nenhum dos teus servidores tem o pacote <b>pkagentic</b> (1.1 ou posterior): as instruções ficam em fila até um ter.</div>'}
      <form id="agF"><div class="d-flex gap-2 align-items-end"><textarea class="form-control" id="agText" rows="2" maxlength="4000" aria-label="Instrução para o agente"></textarea><div class="d-flex flex-column gap-1" id="agBtns"></div></div>
        <div id="agMsg" class="small text-danger" role="alert"></div>
        <div class="d-flex flex-wrap gap-2 align-items-center ai-meta mt-1"><span>Em <b>${esc(ct?.dataset?.name || '')}</b>${ct?.version ? (ct.version.number ? ' v' + ct.version.number : ' (em trabalho)') : ''}, ${O.images} imagens</span>
          <button type="button" class="btn btn-sm btn-link p-0" data-a="settings"><i class="bi bi-sliders"></i> Modelos e limites</button></div>
        <div id="agSet" class="border rounded p-3 mt-2" style="max-height:46vh;overflow:auto" hidden>
          <div class="row g-2 mb-3">${sel('detect', 'Detecção por texto (Grounding DINO)')}${sel('segment', 'Segmentação (SAM 3)')}${sel('vlm', 'Modelo visão-linguagem (classificar, verificar, planear)')}${sel('embed', 'Semelhança (DINOv3)')}
            <div class="col-md-6"><label class="form-label small mb-0">Índice de semelhança</label><select class="form-select form-select-sm" name="index_version_id"><option value="">construir se for preciso</option>${O.indexes.map(x => `<option value="${x.id}">${esc(x.name)} v${esc(x.version)} (${x.count})</option>`).join('')}</select></div>
            <div class="col-md-6"><label class="form-label small mb-0">Modelo a treinar</label><select class="form-select form-select-sm" name="train"><option value="">${O.trainers.length ? 'não usar' : 'nenhum disponível: ver Training'}</option>${O.trainers.map((t, i) => `<option value="${esc(t.id)}" ${i === 0 ? 'selected' : ''}>${esc(t.label)} (${esc(t.license)})</option>`).join('')}</select></div>
            <div class="col-md-6"><label class="form-label small mb-0">Servidor</label><select class="form-select form-select-sm" name="server_id"><option value="">automático</option>${O.servers.map(s => `<option value="${s.id}">${esc(s.name)}</option>`).join('')}</select></div>
            <div class="col-md-6"><label class="form-label small mb-0">Planos</label><select class="form-select form-select-sm" name="approve"><option value="plan">mostrar-mos antes de executar</option><option value="auto">executar sem esperar por mim</option></select></div>
            <div class="col-md-6"><label class="form-label small mb-0">Quem escreve o plano</label><select class="form-select form-select-sm" name="planner"><option value="auto">automático (VLM se houver, senão regras)</option><option value="rules">regras fixas</option><option value="vlm">só o VLM</option></select></div>
            <div class="col-md-6"><label class="form-label small mb-0">Motor</label><select class="form-select form-select-sm" name="engine"><option value="builtin">próprio (sem instalar nada)</option><option value="langgraph">LangGraph (receita «langgraph»)</option></select></div></div>
          <div class="ai-meta mb-2">Publicar, treinar e tarefas a partir de ${O.heavy.image_ops} imagens ou ${O.heavy.jobs} tarefas pedem sempre a tua confirmação.</div>
          ${O.classes.length ? `<div class="small fw-semibold">Frase para os modelos, por classe <span class="ai-meta">(em inglês costuma resultar melhor)</span></div><div class="row g-1 mb-3">${O.classes.slice(0, 40).map(c => `<div class="col-md-6 d-flex gap-1 align-items-center"><span class="small text-truncate" style="width:40%" title="${esc(c.name)}">${esc(c.name)}</span><input class="form-control form-control-sm" data-prompt="${c.id}" maxlength="100" placeholder="${esc(c.name)}" aria-label="Frase para ${esc(c.name)}"></div>`).join('')}</div>` : ''}
          <div class="small fw-semibold">Ferramentas autorizadas</div><div class="row g-1 mb-3">${O.tools.map(t => `<div class="col-md-6"><label class="small" title="${esc(t.description)}"><input type="checkbox" class="form-check-input me-1" data-tool="${esc(t.name)}" checked>${tool(t.name)}</label></div>`).join('')}</div>
          <div class="small fw-semibold">Limites por instrução</div><div class="row g-2">${Object.entries(O.limits).map(([k, [mn, mx, df, l]]) => `<div class="col-md-6"><label class="form-label small mb-0">${esc(l)}</label><input type="number" class="form-control form-control-sm" data-lim="${k}" min="${mn}" max="${mx}" value="${df}" aria-label="${esc(l)}"></div>`).join('')}</div></div></form>`;
  }
  // o que se escolheu fica neste browser, por dataset; o PK volta a validar tudo
  function settings() {
    const f = el.querySelector('#agF'), cfg = {prompts: {}, tools: [...f.querySelectorAll('[data-tool]:checked')].map(x => x.dataset.tool)}, limits = {};
    for (const k of ['detect', 'segment', 'vlm', 'embed']) { const [id, version] = f[k].value.split('|'); cfg[k] = id ? {id, version} : null; }
    for (const k of ['planner', 'engine', 'approve', 'server_id', 'index_version_id']) cfg[k] = f[k].value || null;
    cfg.train = f.train.value ? {id: f.train.value} : null;
    f.querySelectorAll('[data-prompt]').forEach(x => { if (x.value.trim()) cfg.prompts[x.dataset.prompt] = x.value.trim(); });
    f.querySelectorAll('[data-lim]').forEach(x => { limits[x.dataset.lim] = +x.value; });
    return {config: cfg, limits};
  }
  function settingsSave() {
    const f = el.querySelector('#agF'), o = {sel: {}, prompts: {}, off: [...f.querySelectorAll('[data-tool]:not(:checked)')].map(x => x.dataset.tool), lim: {}};
    f.querySelectorAll('select[name]').forEach(x => { o.sel[x.name] = x.value; });
    f.querySelectorAll('[data-prompt]').forEach(x => { if (x.value.trim()) o.prompts[x.dataset.prompt] = x.value; });
    f.querySelectorAll('[data-lim]').forEach(x => { o.lim[x.dataset.lim] = x.value; });
    try { localStorage.setItem(cfgKey(), JSON.stringify(o)); } catch (e) {}
  }
  function settingsLoad() {
    const f = el.querySelector('#agF');
    let o = null;
    try { o = JSON.parse(localStorage.getItem(cfgKey())); } catch (e) {}
    if (!f || !o || !o.sel) return;
    f.querySelectorAll('select[name]').forEach(x => { if (x.name in o.sel && [...x.options].some(p => p.value === o.sel[x.name])) x.value = o.sel[x.name]; });
    f.querySelectorAll('[data-prompt]').forEach(x => { x.value = o.prompts?.[x.dataset.prompt] || ''; });
    f.querySelectorAll('[data-tool]').forEach(x => { x.checked = !(o.off || []).includes(x.dataset.tool); });
    f.querySelectorAll('[data-lim]').forEach(x => { if (o.lim?.[x.dataset.lim]) x.value = o.lim[x.dataset.lim]; });
  }
  function buttons() {
    const b = el.querySelector('#agBtns'), t = el.querySelector('#agText');
    if (!b) return;
    const s = cur()?.run.status, w = s === 'queued' || s === 'running';
    b.innerHTML = w ? `<button type="button" class="btn btn-outline-danger btn-sm" data-a="sendstop" ${busy ? 'disabled' : ''}>Interromper e enviar</button>` : `<button type="button" class="btn btn-primary" data-a="send" ${busy ? 'disabled' : ''}>${s === 'awaiting' ? 'Corrigir o plano' : 'Enviar'}</button>`;
    t.placeholder = w ? 'O agente está a trabalhar. Para mudar de ideias, escreve a nova instrução e interrompe.' : s === 'awaiting' ? 'Para mudar o plano, diz o que deve ser diferente. Ex.: só as folhas, sem segmentar' : C ? 'Continua a conversa. Ex.: agora segmenta-as' : 'O que queres fazer com as imagens?';
  }

  // ── a conversa ──
  function thread(force) {
    const e = el?.querySelector('#agThread');
    if (!e) return;
    buttons();
    const mine = P.chat && H.chats.find(c => c.uuid === P.chat), now = cur()?.run.status;
    if (mine && now && mine.status !== now) { mine.status = now; hist(); }   // o histórico acompanha a conversa aberta
    if (E && !force) return;   // não apagar um formulário a meio
    const html = C ? conversation() : welcome();
    if (html === last && !force) return;
    last = html;
    const end = window.innerHeight + window.scrollY >= document.body.scrollHeight - 160;
    e.innerHTML = html;
    e.querySelectorAll('.as-log').forEach(x => { x.scrollTop = x.scrollHeight; });
    if (end && C) el.querySelector('.as-comp')?.scrollIntoView({block: 'end'});
  }
  function welcome() {
    if (!ver() || !O || O.agg || !can('run')) return '<p class="ai-meta mt-3">O agente recebe instruções em texto, propõe um plano e executa-o nos servidores emparelhados.</p>';
    const c = O.classes[0]?.name || 'objecto', has = k => !k || (k === 'embed' ? O.models.embed.length || O.indexes.length : k === 'train' ? O.trainers.length : O.models[k].length);
    return `<p class="mt-3 mb-2">Diz por palavras tuas o que queres fazer. O agente propõe um plano, mostra os recursos de que precisa e só avança depois de o aprovares. Os modelos correm nos servidores e o que anotam são <b>propostas por validar</b>.</p>
      ${O.classes.length ? `<p class="ai-meta">Classes deste dataset: ${O.classes.slice(0, 20).map(x => `<code>${esc(x.name)}</code>`).join(' ')}${O.classes.length > 20 ? ' …' : ''}</p>` : '<div class="alert alert-warning py-2">Este dataset não tem classes. Podes procurar, agrupar e consultar; para anotar, define primeiro a ontologia em <a href="#/datasets">Datasets</a>.</div>'}
      <div class="d-flex flex-column gap-1 align-items-start mb-3">${EX.map(([g, t, n]) => { const x = t.replace('{c}', c), y = has(n); return `<button class="btn btn-sm btn-outline-secondary text-start" data-a="ex" data-t="${esc(x)}" ${y ? '' : 'disabled'}><b>${g}</b> ${esc(x)}${y ? '' : ` <span class="ai-meta">precisa de ${NEED[n]}</span>`}</button>`; }).join('')}</div>`;
  }
  function conversation() {
    let h = '';
    for (const u of uuids()) {
      const ms = C.messages.filter(m => m.run === u), d = C.runs[u];
      h += ms.map(m => m.kind === 'event' ? `<div class="as-ev">${esc(m.user)} · ${esc(m.text)} · ${esc(A.ago(m.at))}</div>` : `<div class="as-me" data-kind="${m.kind}">${esc(m.text)}</div><div class="as-by">${m.kind === 'fix' ? 'correcção de ' : ''}${esc(m.user)} · ${esc(A.ago(m.at))}</div>`).join('');
      h += d ? run(d) : '<div class="as-bot ai-meta">Execução antiga ou de um dataset a que não tens acesso.</div>';
    }
    return h;
  }
  const cname = (d, id) => d.classes[id] || '#' + id;
  function arg(d, k, v) {
    const t = k === 'classes' ? v.map(x => cname(d, x)).join(', ') : k === 'prompts' ? v.map(p => `«${p.text}» → ${cname(d, p.class_id)}`).join('; ') : Array.isArray(v) ? v.join(', ') : typeof v === 'boolean' ? (v ? 'sim' : 'não') : v;
    return `<span class="badge text-bg-light border fw-normal text-wrap text-start">${esc(k)}: ${esc(t)}</span>`;
  }
  const result = r => Object.entries(r || {}).filter(([k, v]) => RES[k] && v !== false && v !== null && (v !== 0 || k === 'images') && (typeof v === 'number' || v === true)).map(([k, v]) => v === true ? RES[k] : `<b>${v}</b> ${RES[k]}`).join(' · ');
  function doing(d) {   // o que está a acontecer agora, numa frase
    const r = d.run, c = d.calls.filter(x => ['starting', 'queued', 'running'].includes(x.status)).pop();
    if (r.status === 'queued') return 'À espera de um servidor para começar.';
    if (c) return `${TOOL[c.tool]?.[1] || c.tool}…`;
    if (r.status === 'running') return d.plans.length ? 'A continuar…' : 'A preparar o plano…';
    if (r.status === 'awaiting') return 'Tenho um plano. Aprova-o, ou escreve em baixo o que deve mudar.';
    return (r.summary || '').split('\n')[0] || (r.status === 'cancelled' ? 'Interrompida. O que já foi proposto fica por validar.' : '');
  }
  function run(d) {
    const r = d.run, ok = d.caps.includes('run'), n = d.plans.length, u = r.uuid, ak = 'cancel' + u;
    const old = d.plans.slice(0, -1), lp = d.plans[n - 1], res = d.calls.filter(c => c.tool === 'propose' && c.status === 'done' && c.result?.saved).pop();
    return `<div class="as-bot" data-run="${esc(u)}"><div class="d-flex flex-wrap gap-2 align-items-center"><i class="bi bi-robot"></i><span class="as-st">${badge(r.status)}</span><span class="flex-grow-1">${esc(doing(d))}</span>
        ${!final(r.status) && ok ? `<button class="btn btn-sm btn-outline-danger" data-a="cancel" data-u="${esc(u)}">${armed === ak ? 'Confirmar: parar tudo' : 'Interromper'}</button>` : ''}${r.status === 'failed' && ok && n ? `<button class="btn btn-sm btn-outline-primary" data-a="resume" data-u="${esc(u)}">Retomar</button>` : ''}</div>
      ${r.error ? `<div class="alert alert-${r.status === 'partial' ? 'warning' : 'danger'} py-1 px-2 small mt-2 mb-0">${esc(r.error)}</div>` : ''}
      ${old.length ? `<details class="mt-2" data-o="old${esc(u)}" ${open['old' + u] ? 'open' : ''}><summary class="ai-meta">Planos anteriores (${old.length})</summary>${old.map(p => plan(d, p)).join('')}</details>` : ''}
      ${lp ? plan(d, lp) : ''}
      ${res ? gallery(d, res, true) : ''}
      <details class="mt-2" data-o="det${esc(u)}" ${open['det' + u] ? 'open' : ''}><summary class="ai-meta">Detalhes técnicos</summary>${details(d)}</details></div>`;
  }
  function details(d) {
    const r = d.run, u = r.uuid;
    return `<div class="small mt-2">Lançada por ${esc(r.created_by)} · motor ${esc(r.config.engine)} · <a href="#/jobs?job=${esc(r.job_uuid)}">tarefa do motor</a>${['detect', 'segment', 'vlm', 'embed', 'train'].filter(k => r.config[k]).map(k => ' · ' + esc(r.config[k].id)).join('')}
        ${d.calls.filter(c => c.tool === 'planner').map(c => ` · planeamento por VLM ${badge(c.status)}${c.job_uuid ? ` <a href="#/jobs?job=${esc(c.job_uuid)}">tarefa</a>` : ''}`).join('')}</div>
      ${Object.entries(r.limits).map(([k, m]) => LBL[k] ? A.row(esc(LBL[k]), 100 * (r.usage[k] || 0) / m, `${Math.round(r.usage[k] || 0)} / ${m}`) : '').join('')}
      <details class="mt-1" data-o="log${esc(u)}" ${open['log' + u] ? 'open' : ''}><summary class="small">Registo do agente</summary><div class="small border rounded p-2 mt-1 as-log" style="max-height:260px;overflow:auto;font-family:monospace">${(L[u] || []).slice(-400).map(e => `<div class="${e.level === 'error' ? 'text-danger' : e.level === 'warn' ? 'text-warning-emphasis' : ''}"><span class="ai-meta">${esc(e.at)}</span> [${esc(e.kind)}] ${esc(e.message)}</div>`).join('') || 'A carregar…'}</div></details>`;
  }
  function plan(d, p) {
    const u = d.run.uuid, calls = Object.fromEntries(d.calls.filter(c => c.plan === p.rev).map(c => [c.step, c])), ok = d.caps.includes('run'), es = p.estimate, by = Object.fromEntries((es?.steps || []).map(s => [s.id, s]));
    const wait = p.status === 'pending' && d.run.status === 'awaiting', cf = es?.confirm || [], T = es?.total, all = cf.every(c => conf[`${u}/${p.rev}/${c.code}`]);
    return `<div class="as-plan" data-plan="${p.rev}"><div class="d-flex flex-wrap gap-2 align-items-center"><b>Plano ${p.rev}</b> ${badge(p.status === 'rejected' ? 'replan' : p.status)} <span class="ai-meta">${p.planner === 'rules' ? 'escrito por regras' : p.planner === 'person' ? 'repetição pedida por uma pessoa' : 'escrito por ' + esc(p.planner)}${p.decided_by ? ' · decidido por ' + esc(p.decided_by) : ''}</span></div>
      ${p.plan.steps.map(s => step(d, p, s, calls[s.id], by[s.id])).join('')}
      ${T ? `<div class="small border-top pt-2" data-res><i class="bi bi-hdd-rack"></i> <b>Recursos:</b> ${T.jobs ? `${T.jobs} tarefa${T.jobs > 1 ? 's' : ''} · até ${T.image_ops} imagens a passar por modelos${T.vram_mb ? ` · 1 GPU com ${gbv(T.vram_mb)} livres (o passo maior)` : ''}` : 'nenhuma tarefa nos servidores além do próprio agente'}</div>` : ''}
      ${es?.without_server?.length && !final(d.run.status) ? `<div class="small text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> Nenhum dos teus servidores consegue correr agora ${esc(es.without_server.join(', '))}: falta o pacote ou uma GPU com memória suficiente. A tarefa fica em fila até haver.</div>` : ''}
      ${es?.confirmed?.length ? `<div class="small"><i class="bi bi-shield-check"></i> Confirmado por ${esc(es.confirmed_by)}</div>` : ''}
      ${wait ? (ok ? `<div class="mt-2">${cf.map(c => `<label class="alert alert-warning py-2 px-3 small d-flex gap-2 mb-2"><input type="checkbox" class="form-check-input" data-cf="${esc(u)}/${p.rev}/${esc(c.code)}" ${conf[`${u}/${p.rev}/${c.code}`] ? 'checked' : ''}> <span>${esc(c.msg)}. Confirmo.</span></label>`).join('')}
        <button class="btn btn-success btn-sm" data-a="approve" data-u="${esc(u)}" data-rev="${p.rev}" ${all ? '' : 'disabled'}><i class="bi bi-check2"></i> Aprovar e executar</button></div>` : '<div class="ai-meta mt-2">À espera de alguém com permissão para executar.</div>') : ''}</div>`;
  }
  function step(d, p, s, c, es) {
    const u = d.run.uuid, k = `${u}/${p.rev}/${s.id}`, ok = d.caps.includes('run'), j = c?.job, trainRun = c?.tool === 'train' && ['queued', 'assigned', 'running'].includes(j?.status);
    const runs = c && (['queued', 'running'].includes(c.status) && c.job_uuid || trainRun), see = c?.status === 'done' && (c.has_items || c.tool === 'cluster');
    const isLast = d.run.usage.max_proposals && c?.tool === 'propose';
    return `<div class="as-step" data-step="${s.id}"><div class="d-flex flex-wrap gap-2 align-items-center"><b class="small">${tool(s.tool)}</b> ${c ? badge(trainRun ? j.status : c.status) : final(d.run.status) && p.status === 'approved' ? '<span class="ai-meta">não correu</span>' : ''}<span class="small">${c ? result(c.result) : ''}</span>
        <span class="ms-auto d-flex flex-wrap gap-1 align-items-center">${c?.job_uuid ? `<a class="small" href="#/jobs?job=${esc(c.job_uuid)}">tarefa</a>` : ''}${/^[0-9a-f-]{36}$/.test(c?.result?.training || '') ? `<a class="small" href="#/training?run=${c.result.training}">ver o treino</a>` : ''}${c?.result?.task_id ? `<a class="small" href="#/tasks?task=${+c.result.task_id}">abrir a revisão</a>` : ''}
        ${see && !isLast ? `<button class="btn btn-sm btn-outline-secondary py-0" data-a="see" data-k="${esc(k)}">${G[k] ? 'Esconder' : 'Ver resultados'}</button>` : ''}
        ${runs && ok ? `<button class="btn btn-sm btn-outline-danger py-0" data-a="stop" data-k="${esc(k)}">${armed === 'stop' + k ? 'Confirmar' : 'Parar esta etapa'}</button>` : ''}
        ${final(d.run.status) && ok && p.status === 'approved' && !trainRun ? `<button class="btn btn-sm btn-outline-secondary py-0" data-a="edit" data-k="${esc(k)}">Repetir</button>` : ''}</span></div>
      <div class="ai-meta">${esc(s.why)}</div><div class="d-flex flex-wrap gap-1">${Object.entries(s.args || {}).filter(([n]) => !['images', 'from', 'index'].includes(n)).map(([n, v]) => arg(d, n, v)).join('')}</div>
      ${!c && es && es.jobs ? `<div class="ai-meta">até ${es.image_ops} imagens${es.vram_mb ? ` · GPU ${gbv(es.vram_mb)}` : ''}${es.model ? ' · ' + esc(es.model) : ''}${es.servers?.length ? ' · em ' + esc(es.servers.join(', ')) : ''}</div>` : ''}
      ${runs && j ? `<div class="ai-meta">${j.server ? esc(j.server) + ' · ' : ''}${esc(j.progress?.msg || (j.status === 'running' ? 'a correr' : 'em fila'))}</div>${j.progress?.pct != null ? A.bar(j.progress.pct) : ''}` : ''}
      ${c?.metrics && Object.keys(c.metrics).length ? `<div class="small">${Object.entries(c.metrics).map(([n, v]) => `${esc(n)} <b>${esc(v)}</b>`).join(' · ')}</div>` : ''}${c?.result?.ignored ? `<div class="small text-warning-emphasis">${esc(c.result.ignored)}</div>` : ''}
      ${c?.error ? `<div class="small text-danger">${esc(c.error)}</div>` : ''}${E === k ? editor(d, s, k) : ''}${G[k] && !isLast ? gallery(d, c, false) : ''}</div>`;
  }
  // repetir uma etapa com outros valores: só os argumentos simples; as ligações entre etapas mantêm-se
  function editor(d, s, k) {
    const spec = (O?.tools || []).find(t => t.name === s.tool)?.args || {}, v = s.args || {};
    const f = Object.entries(spec).map(([n, a]) => {
      const id = `agE_${n}`, l = `<label class="form-label small mb-0" for="${id}">${esc(a.d || n)}</label>`, w = x => `<div class="col-md-6">${l}${x}</div>`;
      if (a.t === 'int' || a.t === 'num') return w(`<input type="number" class="form-control form-control-sm" id="${id}" data-e="${n}" data-t="${a.t}" min="${a.min}" max="${a.max}" step="${a.t === 'int' ? 1 : 0.01}" value="${esc(v[n] ?? '')}" placeholder="por omissão">`);
      if (a.t === 'text') return w(`<input class="form-control form-control-sm" id="${id}" data-e="${n}" data-t="text" maxlength="${a.max}" value="${esc(v[n] ?? '')}">`);
      if (a.t === 'bool') return w(`<select class="form-select form-select-sm" id="${id}" data-e="${n}" data-t="bool"><option value="">indiferente</option><option value="1" ${v[n] === true ? 'selected' : ''}>sim</option><option value="0" ${v[n] === false ? 'selected' : ''}>não</option></select>`);
      if (a.t === 'prompts' && v[n]) return v[n].map((p, i) => `<div class="col-md-6"><label class="form-label small mb-0">Frase para ${esc(cname(d, p.class_id))}</label><input class="form-control form-control-sm" data-ep="${i}" data-c="${p.class_id}" maxlength="100" value="${esc(p.text)}"></div>`).join('');
      return '';
    }).join('');
    return `<div class="border rounded p-2 my-2" id="agEdit"><div class="small mb-2">Repete esta etapa e as que dependem dela. O resto dos resultados reaproveita-se.</div><div class="row g-2">${f}</div><div class="mt-2"><button class="btn btn-sm btn-primary" data-a="retry" data-k="${esc(k)}">Repetir a partir daqui</button> <button class="btn btn-sm btn-link" data-a="noedit">Cancelar</button> <span class="small text-danger" id="agEMsg"></span></div></div>`;
  }

  // ── resultados: imagens, candidatas, grupos e propostas para decidir ──
  const pic = (it, sh) => {
    const u = it.v?.thumb?.status === 'ready' ? it.v.thumb.url : null, mt = it.v?.meta?.meta, d = it.dims || (mt?.width ? [mt.width, mt.height] : null), col = {validated: '#198754', accepted: '#198754', rejected: '#adb5bd'};
    if (!d) return u ? `<img src="${esc(u)}" loading="lazy" alt="${esc(it.name)}">` : '<div class="as-no"><i class="bi bi-image"></i></div>';
    return `<svg viewBox="0 0 ${+d[0]} ${+d[1]}" role="img" aria-label="${esc(it.name)}: ${it.anns.length} anotações">${u ? `<image href="${esc(u)}" width="${+d[0]}" height="${+d[1]}" preserveAspectRatio="none"/>` : ''}
      ${it.anns.filter(a => a.box).slice(0, 60).map(a => `<rect x="${+a.box[0]}" y="${+a.box[1]}" width="${a.box[2] - a.box[0]}" height="${a.box[3] - a.box[1]}" fill="none" stroke="${col[a.status] || '#fd7e14'}" stroke-width="2" vector-effect="non-scaling-stroke" ${a.status === 'rejected' ? 'stroke-dasharray="4"' : ''}/>`).join('')}</svg>`;
  };
  function gallery(d, c, auto) {
    const u = d.run.uuid, k = `${u}/${c.plan}/${c.step}`, g = G[k];
    if (!g) { if (auto) see(k); return `<div class="mt-2" data-gal="${esc(k)}"><span class="ai-meta">A carregar os resultados…</span></div>`; }
    if (g.error) return `<div class="mt-2 small text-danger" data-gal="${esc(k)}">${esc(g.error)}</div>`;
    const prop = g.kind === 'proposals', dec = prop && (d.caps.includes('annotate') || d.caps.includes('review')), left = g.counts?.pending || 0, st = sha => `#/annotation?version=${d.run.version_id}&sha=${esc(sha)}`;
    const nm = a => `${esc(cname(d, a.class_id))}${a.confidence != null ? ' ' + a.confidence.toFixed(2).replace('.', ',') : ''}`;
    const card = it => { const pd = it.anns.filter(a => a.status === 'pending'); return `<div class="as-card" data-sha="${esc(it.sha256)}"><a href="${st(it.sha256)}" title="Abrir no Annotation Studio">${pic(it)}</a><div class="p-1"><div class="text-truncate" title="${esc(it.name)}">${esc(it.name)}</div>
        ${it.anns.slice(0, 5).map(a => `<div class="as-ann"><span class="text-truncate flex-grow-1" title="${nm(a)}">${nm(a)}</span>${a.status === 'pending' && dec ? `<button class="btn btn-sm btn-outline-success" data-a="dec" data-k="${esc(k)}" data-d="accept" data-s="${esc(it.sha256)}" data-id="${esc(a.id)}" aria-label="Aceitar ${nm(a)}">✓</button><button class="btn btn-sm btn-outline-danger" data-a="dec" data-k="${esc(k)}" data-d="reject" data-s="${esc(it.sha256)}" data-id="${esc(a.id)}" aria-label="Rejeitar ${nm(a)}">✗</button>` : prop ? badge(a.status) : ''}</div>`).join('')}
        ${it.anns.length > 5 ? `<div class="ai-meta">e mais ${it.anns.length - 5}</div>` : ''}${dec && pd.length > 1 ? `<div class="d-flex gap-1 mt-1"><button class="btn btn-sm btn-success py-0 flex-grow-1" data-a="dec" data-k="${esc(k)}" data-d="accept" data-s="${esc(it.sha256)}">Aceitar ${pd.length}</button><button class="btn btn-sm btn-outline-danger py-0" data-a="dec" data-k="${esc(k)}" data-d="reject" data-s="${esc(it.sha256)}">Rejeitar</button></div>` : ''}</div></div>`; };
    const by = Object.fromEntries(g.items.map(i => [i.sha256, i])), pages = Math.ceil(g.total / g.limit);
    const all = d => armed === d + k ? `Confirmar: ${d === 'accept' ? 'aceitar' : 'rejeitar'} ${left}` : d === 'accept' ? 'Aceitar todas' : 'Rejeitar todas';
    return `<div class="mt-2" data-gal="${esc(k)}">${prop ? `<div class="d-flex flex-wrap gap-2 align-items-center"><b>Propostas</b> <span class="small">${Object.entries(g.counts || {}).map(([s, n]) => `${badge(s)} ${n}`).join(' ')}</span>
        ${dec && left ? `<span class="ms-auto d-flex gap-1"><button class="btn btn-sm btn-success" data-a="decall" data-k="${esc(k)}" data-d="accept">${all('accept')}</button><button class="btn btn-sm btn-outline-danger" data-a="decall" data-k="${esc(k)}" data-d="reject">${all('reject')}</button></span>` : ''}</div>
        ${dec && left && !d.caps.includes('review') ? '<div class="ai-meta">O teu papel não valida anotações: as que aceitares ficam em teu nome, à espera de revisão.</div>' : ''}` : ''}<div class="small text-danger" data-gmsg>${esc(g.msg || '')}</div>
      ${g.groups ? g.groups.slice(0, 40).map((x, i) => `<div class="mt-2 small"><b>Grupo ${i + 1}</b> · ${x.size} imagens${x.cohesion != null ? ` · semelhança média ${x.cohesion.toFixed(2).replace('.', ',')}` : ''}<div class="as-grid">${x.shas.slice(0, 6).map(s => by[s] ? card(by[s]) : '').join('') || '<span class="ai-meta">sem exemplos nesta versão ou nesta página</span>'}</div></div>`).join('') : `<div class="as-grid">${g.items.map(card).join('') || '<span class="ai-meta">Sem imagens.</span>'}</div>`}
      ${pages > 1 ? `<div class="d-flex gap-2 align-items-center small"><button class="btn btn-sm btn-outline-secondary" data-a="page" data-k="${esc(k)}" data-n="-1" ${g.page ? '' : 'disabled'}>«</button> ${g.page + 1} de ${pages} (${g.total} imagens) <button class="btn btn-sm btn-outline-secondary" data-a="page" data-k="${esc(k)}" data-n="1" ${g.page + 1 < pages ? '' : 'disabled'}>»</button></div>` : ''}</div>`;
  }
  const kp = k => { const [uuid, p, s] = k.split('/'); return {uuid, plan: +p, step: s}; };
  const loading = {};
  async function see(k, page) {
    if (loading[k]) return;
    loading[k] = true;
    const my = gen, d = C.runs[kp(k).uuid], cl = d?.calls.find(c => c.plan === kp(k).plan && c.step === kp(k).step)?.tool === 'cluster';
    let g;
    try { g = await A.api('ag_items', null, Object.assign(kp(k), {page: page ?? G[k]?.page ?? 0, limit: cl ? 60 : 24})); } catch (e) { g = {error: e.message}; }
    delete loading[k];
    if (my !== gen) return;
    G[k] = g;
    thread(true);
  }
  async function decide(k, d, sha, id) {
    const g = G[k], run = C.runs[kp(k).uuid].run, it = g.items.find(i => i.sha256 === sha);
    const items = it.anns.filter(a => a.status === 'pending' && (!id || a.id === id)).map(a => ({sha256: sha, id: a.id, revision: a.revision}));
    let msg = '';
    try { const r = await A.api('wf_proposals', {version_id: run.version_id, decision: d, items}); if (r.failed?.length) msg = r.failed[0].reason; } catch (e) { msg = e.message; }
    await see(k);
    if (msg && G[k]) { G[k].msg = msg; thread(true); }
  }
  async function decideAll(k, d) {
    const run = C.runs[kp(k).uuid].run, my = gen;
    let msg = '', n = 0, prev = Infinity;
    try {
      for (;;) {   // em lotes; pára se um lote não avançar (ex.: alguém alterou as anotações entretanto)
        const g = await A.api('ag_items', null, Object.assign(kp(k), {pending: 1, limit: 60})), left = g.counts?.pending || 0;
        if (my !== gen || !left || left >= prev) { if (left && left >= prev && !msg) msg = `${left} propostas não puderam ser decididas`; break; }
        prev = left;
        const items = g.items.flatMap(i => i.anns.filter(a => a.status === 'pending').map(a => ({sha256: i.sha256, id: a.id, revision: a.revision}))).slice(0, 1000);
        const r = await A.api('wf_proposals', {version_id: run.version_id, decision: d, items});
        n += r.decided; if (r.failed?.length) msg = r.failed[0].reason;
        if (my === gen && G[k]) { G[k].msg = `${n} decididas…`; thread(true); }
      }
    } catch (e) { msg = e.message; }
    if (my !== gen) return;
    await see(k);
    if (msg && G[k]) { G[k].msg = msg; thread(true); }
  }

  // ── acções ──
  async function send(stop) {
    const t = el.querySelector('#agText'), s = cur()?.run.status;
    if (!t || busy) return;
    if (t.value.trim().length < 3) { say('Escreve o que queres fazer.'); return; }
    if (!stop && (s === 'queued' || s === 'running')) { say('O agente ainda está a trabalhar: espera, ou usa «Interromper e enviar».'); return; }
    const my = gen;
    busy = true; say(''); buttons();
    try {
      const r = await A.api('ag_chat_send', Object.assign({version_id: ver(), text: t.value, interrupt: !!stop}, P.chat ? {chat: P.chat} : {}, settings()));
      busy = false;
      if (my !== gen) return;
      t.value = '';
      if (!P.chat) { A.go('assistant', {chat: r.chat}); return; }
      await reload();
      H = await history(); if (my === gen) hist();
      if (my === gen && r.warning) say(r.warning);
    } catch (e) { busy = false; if (my === gen) { say(e.message); buttons(); } }
  }
  async function post(btn, action, body, msg) {
    const my = gen;
    if (btn) btn.disabled = true;
    try { await A.api(action, body); armed = ''; E = null; if (my === gen) await reload(); return true; }
    catch (e) { if (my !== gen) return; if (btn) btn.disabled = false; if (msg) msg.textContent = e.message; else say(e.message); }
  }
  const arm = (key, b, t) => { if (armed === key) { armed = ''; return true; } armed = key; b.textContent = t; return false; };
  async function onClick(ev) {
    const b = ev.target.closest('[data-a]');
    if (!b) return;
    const a = b.dataset.a, k = b.dataset.k, u = b.dataset.u;
    if (a === 'ex') { const t = el.querySelector('#agText'); t.value = b.dataset.t; t.focus(); }
    else if (a === 'new') { if (!P.chat && !P.run) { ev.preventDefault(); el.querySelector('#agText')?.focus(); } }
    else if (a === 'settings') { const s = el.querySelector('#agSet'); s.hidden = !s.hidden; }
    else if (a === 'send') send(false);
    else if (a === 'sendstop') send(true);
    else if (a === 'arch') { arch = !arch; H = await history(); if (el) hist(); }
    else if (a === 'archive') { if (await post(b, 'ag_chat_update', {uuid: P.chat, archived: !C.chat.archived})) { H = await history(); if (el) shell(); } }
    else if (a === 'rename') A.modal('Nome da conversa', `<input class="form-control mb-2" id="agName" maxlength="120" value="${esc(C.chat.title)}"><div class="small text-danger mb-2" id="agNMsg"></div><button class="btn btn-primary" id="agNSave">Guardar</button>`), document.getElementById('agNSave').onclick = async () => {
      try { await A.api('ag_chat_update', {uuid: P.chat, title: document.getElementById('agName').value}); A.closeModal(); await load(gen); H = await history(); if (el) shell(); } catch (e) { const m = document.getElementById('agNMsg'); if (m) m.textContent = e.message; } };
    else if (a === 'approve') { const rev = +b.dataset.rev; post(b, 'ag_plan_decide', {uuid: u, rev, decision: 'approve', confirm: Object.keys(conf).filter(x => conf[x] && x.startsWith(`${u}/${rev}/`)).map(x => x.split('/')[2])}); }
    else if (a === 'resume') post(b, 'ag_resume', {uuid: u});
    else if (a === 'cancel') { if (arm('cancel' + u, b, 'Confirmar: parar tudo')) post(b, 'ag_cancel', {uuid: u}); }
    else if (a === 'stop') { if (arm('stop' + k, b, 'Confirmar')) post(b, 'ag_step_stop', kp(k)); }
    else if (a === 'see') { if (G[k]) { delete G[k]; thread(true); } else { b.disabled = true; see(k); } }
    else if (a === 'page') { b.disabled = true; see(k, G[k].page + +b.dataset.n); }
    else if (a === 'edit') { E = E === k ? null : k; thread(true); }
    else if (a === 'noedit') { E = null; thread(true); }
    else if (a === 'retry') {
      const x = el.querySelector('#agEdit'), args = {};
      x.querySelectorAll('[data-e]').forEach(i => { args[i.dataset.e] = i.value === '' ? null : i.dataset.t === 'text' ? i.value : i.dataset.t === 'bool' ? i.value === '1' : +i.value; });
      const ps = [...x.querySelectorAll('[data-ep]')].filter(i => i.value.trim()).map(i => ({text: i.value.trim(), class_id: +i.dataset.c}));
      if (ps.length) args.prompts = ps;
      post(b, 'ag_step_retry', Object.assign(kp(k), {args}), x.querySelector('#agEMsg'));
    }
    else if (a === 'dec') { b.closest('.as-card').querySelectorAll('button').forEach(x => { x.disabled = true; }); decide(k, b.dataset.d, b.dataset.s, b.dataset.id); }
    else if (a === 'decall') { if (arm(b.dataset.d + k, b, `Confirmar: ${b.dataset.d === 'accept' ? 'aceitar' : 'rejeitar'} ${G[k].counts.pending}`)) { b.disabled = true; decideAll(k, b.dataset.d); } }
  }
  let qt = null;
  function onChange(ev) {
    const t = ev.target;
    if (t.dataset.cf) { conf[t.dataset.cf] = t.checked; const p = t.closest('[data-plan]'); p.querySelector('[data-a="approve"]').disabled = [...p.querySelectorAll('[data-cf]')].some(x => !x.checked); last = ''; }
    else if (t.id === 'agQ') { clearTimeout(qt); q = t.value.trim(); const my = gen; qt = setTimeout(async () => { const h = await history(); if (my === gen) { H = h; hist(); } }, 50); }
    else if (t.closest('#agSet')) settingsSave();
  }
  function onToggle(ev) {
    const o = ev.target.dataset?.o;
    if (!o || open[o] === ev.target.open) return;
    open[o] = ev.target.open;
    if (o.startsWith('log') && ev.target.open && !L[o.slice(3)]) { L[o.slice(3)] = []; logs().then(() => thread()).catch(() => {}); }
  }
  A.register('assistant', {render, destroy});
})();
