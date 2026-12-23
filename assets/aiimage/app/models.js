// AI Image → Models: Model Registry (api/aiimage_models.php, mr_*) + Model Runtime dos agentes (assets/aiimage/pkagent_modelrt.py).
// Separadores: Registo (manifestos assinados) · Servidores (instalar, verificar, actualizar, carregar, descarregar, remover, políticas) ·
// Testar (inferência com os esquemas de entrada/saída) · Pedidos. Os pesos vivem no MinIO (ai-models) e o código dos modelos vem de pacotes assinados.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, D = null, tab = 'registry', sel = null, timer = null, msg = null, test = {cmd: null, last: null}, cmds = null, busy = false, SU = [];
  const ST = {absent: ['secondary', 'não instalado'], installing: ['info text-dark', 'a instalar…'], installed: ['secondary', 'instalado'], loading: ['warning text-dark', 'a carregar…'],
              loaded: ['success', 'carregado'], unloading: ['warning text-dark', 'a descarregar…'], failed: ['danger', 'falhou']};
  const VS = {draft: ['secondary', 'rascunho'], approved: ['success', 'aprovada'], retired: ['dark', 'retirada']};
  const mb = v => v == null ? '—' : v >= 1024 ? (v / 1024).toFixed(1) + ' GB' : Math.round(v) + ' MB';
  const bytes = b => b == null ? '—' : b < 1048576 ? (b / 1024).toFixed(0) + ' KB' : b < 1073741824 ? (b / 1048576).toFixed(1) + ' MB' : (b / 1073741824).toFixed(2) + ' GB';
  const key = (id, v) => id + '@' + v;
  const ago = t => t ? A.ago(+t) : '—';
  // Variantes DINOv3 (Meta, «DINOv3 License»): gera o manifesto de um rascunho para o pacote pkdino. Os pesos não são distribuídos pelo PK:
  // obtém-nos aceitando a licença (Meta ou Hugging Face), usa «Importar pesos» e cola o resultado em `weights`. O nome do repositório segue o padrão
  // oficial facebook/dinov3-<variante>-pretrain-<dados>; confirma-o na página do modelo antes de descarregar.
  const DINO = [
    {k: 'vits16', name: 'ViT-S/16 (LVD-1689M)', dims: 384, vram: 2048, d: 'lvd1689m'}, {k: 'vits16plus', name: 'ViT-S+/16 (LVD-1689M)', dims: 384, vram: 2048, d: 'lvd1689m'},
    {k: 'vitb16', name: 'ViT-B/16 (LVD-1689M)', dims: 768, vram: 3072, d: 'lvd1689m'}, {k: 'vitl16', name: 'ViT-L/16 (LVD-1689M)', dims: 1024, vram: 6144, d: 'lvd1689m'},
    {k: 'vith16plus', name: 'ViT-H+/16 (LVD-1689M)', dims: 1280, vram: 10240, d: 'lvd1689m'}, {k: 'vitl16', name: 'ViT-L/16 satélite (SAT-493M)', dims: 1024, vram: 6144, d: 'sat493m', sat: true}];
  const DINO_HINT = 'Os <code>sha256</code> <code>&lt;sha256&gt;</code> e <code>size: 0</code> são <b>marcadores</b>: o PK só aceita manifestos com os pesos reais. Mais simples: fecha isto e usa <b>«Enviar pesos e activar»</b> (envia os ficheiros, preenche o manifesto e instala tudo). Alternativa: ficheiros já numa pasta do servidor GPU → Servidores → <b>Importar pesos</b> e cola aqui o bloco <code>weights</code>.';
  function dinoManifest(d) {
    const id = 'dinov3-' + d.k + (d.sat ? '-sat' : ''), repo = `facebook/dinov3-${d.k}-pretrain-${d.d}`, ref = f => `ai-models/models/${id}/1.0/${f}`;
    return {id, version: '1.0', name: 'DINOv3 ' + d.name,
      description: `Embeddings visuais de uso geral (${d.dims}-d, patch 16, 4 registos). Pesos: ${repo} — obter aceitando a licença da Meta e importar com «Importar pesos»; substituir em weights os sha256/size/ref pelos do resultado.`,
      license: {spdx: 'dinov3-license', url: 'https://github.com/facebookresearch/dinov3/blob/main/LICENSE.md', commercial: null},
      source: {kind: 'huggingface', url: 'https://huggingface.co/' + repo, ref: repo, citation: 'Siméoni et al., DINOv3, Meta AI, 2025'},
      weights: ['config.json', 'preprocessor_config.json', 'model.safetensors'].map(f => ({name: f, sha256: '<sha256>', size: 0, ref: ref(f)})),
      entry: {package: 'pkdino', module: 'adapters', class: 'Dinov3'}, runtime: {type: 'venv', venv: {name: 'pk-ai'}},
      dependencies: {python: '>=3.9', packages: ['torch>=2.1', 'transformers>=4.56', 'Pillow>=9.1', 'faiss-cpu>=1.8', 'numpy>=1.22'], recipe: 'dinov3'},
      requirements: {gpu: true, gpu_count: 1, vram_mb: d.vram, ram_mb: 4096}, tasks: ['embed'],
      io: {embed: {input: {type: 'object', required: ['items'], properties: {items: {type: 'array', max_items: 256, items: {type: 'object', required: ['image'], properties: {image: {type: 'image'}, box: {type: 'array', max_items: 4, items: {type: 'number'}}}}}}},
        output: {type: 'object', additional: true, properties: {embeddings: {type: 'array', items: {type: 'array', items: {type: 'number'}}}, dims: {type: 'integer'}}}}},
      params: {type: 'object', properties: {size: {type: 'integer', min: 64, max: 1024, default: 224}, pooling: {type: 'enum', values: ['cls', 'mean', 'cls_mean'], default: 'cls'},
        norm: {type: 'enum', values: ['lvd', 'sat'], default: d.sat ? 'sat' : 'lvd'}, crop_mode: {type: 'enum', values: ['square_pad', 'stretch'], default: 'square_pad'}}},
      policy: {idle_unload_s: 900, keep_loaded: false, max_concurrency: 1}};
  }
  const TEMPLATE = {
    id: 'meu-modelo', version: '1.0', name: 'O meu modelo', description: '',
    license: {spdx: 'Apache-2.0', url: '', commercial: true},
    source: {kind: 'huggingface', url: 'https://huggingface.co/org/modelo', ref: ''},
    weights: [{name: 'model.bin', sha256: '<sha256>', size: 0, ref: 'ai-models/models/meu-modelo/1.0/model.bin'}],
    entry: {package: 'meu_pacote', module: 'adapters', class: 'MeuModelo'},
    runtime: {type: 'venv', venv: {name: 'pk-ai'}},
    dependencies: {python: '>=3.10', packages: ['torch>=2.1'], recipe: ''},
    requirements: {gpu: true, gpu_count: 1, vram_mb: 4096, ram_mb: 8192},
    tasks: ['detect'],
    io: {detect: {input: {type: 'object', required: ['image'], properties: {image: {type: 'image'}, threshold: {type: 'number', min: 0, max: 1, default: 0.25}}},
                  output: {type: 'object', properties: {boxes: {type: 'array', items: {type: 'object', additional: true}}}}}},
    params: {type: 'object', properties: {half: {type: 'boolean', default: true}}},
    policy: {idle_unload_s: 900, keep_loaded: false, max_requests: 0, max_rss_mb: 0, restart_on_crash: true}
  };

  async function load(quiet) {
    try { await A.lib('models_setup', 'models'); [D, SU] = await Promise.all([A.api('mr_list'), A.api('ms_list').then(r => r.setups || [])]); if (!sel || !D.servers.some(s => s.id === sel)) sel = (D.servers.find(s => s.supported) || D.servers[0] || {}).id || null; }
    catch (e) { if (!quiet) { el.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; } return; }
    if (!document.querySelector('#aiModal.show') && !busy && (tab !== 'test' || !el.querySelector('#tModel'))) draw();
  }
  function tick() {
    if (!el || document.hidden || document.querySelector('#aiModal.show')) return;
    load(true);
    if (tab === 'cmds') loadCmds();
  }
  async function loadCmds() { try { cmds = (await A.api('mr_cmds', null, sel ? {server_id: sel} : {})).cmds; if (tab === 'cmds' && !document.querySelector('#aiModal.show')) drawBody(); } catch (e) { /* mantém */ } }

  function render(container) {
    el = container.appendChild(document.createElement('div'));
    el.addEventListener('click', onClick);
    el.addEventListener('change', onChange);
    el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    load().then(() => { timer = setInterval(tick, 5000); });
  }
  function destroy() { clearInterval(timer); timer = null; el = null; }

  const server = () => D && D.servers.find(s => s.id === sel);
  const report = (s, id, v) => s && s.modelrt && (s.modelrt.models || []).find(m => m.id === id && m.version === v);
  const versionsAll = () => D.models.flatMap(m => m.versions.map(v => Object.assign({name: m.name}, v)));

  function draw() {
    if (!el || !D) return;
    el.innerHTML = `
      <h4><i class="bi bi-boxes"></i> Models</h4>
      <div class="ai-meta mb-3">Registo de modelos com manifesto assinado (licença, origem, pesos no MinIO, dependências, requisitos de GPU/VRAM, tarefas e esquemas de entrada e saída).
        Cada servidor instala, verifica e executa-os num ambiente isolado (venv ou Docker), com o modelo residente em memória e políticas de libertação.
        O código de cada modelo é um <i>adaptador</i> (<code>pkmodel.ModelPlugin</code>) num pacote assinado — o agente base não leva dependências de IA.</div>
      <ul class="nav nav-tabs mb-3">${[['registry', 'Registo'], ['servers', 'Servidores'], ['test', 'Testar'], ['cmds', 'Pedidos']].map(([k, l]) =>
        `<li class="nav-item"><a class="nav-link ${tab === k ? 'active' : ''}" href="#" data-tab="${k}">${l}</a></li>`).join('')}</ul>
      ${msg ? `<div class="alert alert-${msg.ok ? 'success' : 'danger'} small py-2">${esc(msg.t)}</div>` : ''}
      ${tab === 'registry' || tab === 'servers' ? window.AIIMG_MS.cards(SU, D.is_admin) : ''}
      <div id="mrBody"></div>`;
    drawBody();
  }
  function drawBody() {
    const b = el && el.querySelector('#mrBody');
    if (!b) return;
    b.innerHTML = tab === 'registry' ? registryHtml() : tab === 'servers' ? serversHtml() : tab === 'test' ? testHtml() : cmdsHtml();
  }
  function serverPicker() {
    return `<div class="d-flex align-items-center gap-2 mb-3"><label class="ai-meta mb-0">Servidor</label>
      <select class="form-select form-select-sm" style="max-width:320px" id="mrServer">${D.servers.map(s =>
        `<option value="${s.id}" ${s.id === sel ? 'selected' : ''}>${esc(s.name)}${s.supported ? '' : ' (agente sem Model Runtime)'}</option>`).join('')}</select></div>`;
  }

  // ── Registo ──
  function registryHtml() {
    const rows = D.models.map(m => `<div class="ai-stat mb-2"><div class="d-flex align-items-center"><div><strong>${esc(m.name)}</strong> <code class="ms-1">${esc(m.model_id)}</code></div>
        ${D.is_admin ? `<button class="btn btn-sm btn-outline-secondary ms-auto" data-newver="${esc(m.model_id)}"><i class="bi bi-plus"></i> Nova versão</button>` : ''}</div>
        <table class="table table-sm align-middle mb-0 mt-2"><thead><tr class="ai-meta"><th>Versão</th><th>Estado</th><th>Tarefas</th><th>Licença</th><th>Ambiente</th><th>GPU / VRAM</th><th>Pesos</th><th></th></tr></thead><tbody>
        ${m.versions.slice().reverse().map(v => `<tr><td><b>${esc(v.version)}</b></td><td><span class="badge bg-${VS[v.status][0]}">${VS[v.status][1]}</span></td>
          <td>${(v.tasks || []).map(t => `<span class="badge bg-light text-dark border">${esc(t)}</span>`).join(' ')}</td><td>${esc(v.license || '—')}</td><td>${esc(v.runtime)}</td>
          <td>${v.gpu ? 'GPU · ' + mb(v.vram_mb) : 'CPU'}</td><td>${bytes(v.size)}</td>
          <td class="text-end text-nowrap">${D.is_admin && v.status !== 'retired' ? `<button class="btn btn-sm btn-success" data-act="${esc(v.model_id)}|${esc(v.version)}">Activar…</button> ` : ''}<button class="btn btn-sm btn-outline-secondary" data-view="${esc(v.model_id)}|${esc(v.version)}">Manifesto</button>
          ${D.is_admin && v.status === 'draft' ? `<button class="btn btn-sm btn-outline-primary" data-edit="${esc(v.model_id)}|${esc(v.version)}">Editar</button> <button class="btn btn-sm btn-success" data-approve="${esc(v.model_id)}|${esc(v.version)}">Aprovar</button>` : ''}
          ${D.is_admin && v.status === 'approved' ? `<button class="btn btn-sm btn-outline-danger" data-retire="${esc(v.model_id)}|${esc(v.version)}">Retirar</button>` : ''}
          ${D.is_admin && v.status === 'retired' ? `<button class="btn btn-sm btn-outline-success" data-react="${esc(v.model_id)}|${esc(v.version)}">Reactivar</button>` : ''}</td></tr>`).join('')}
        </tbody></table></div>`).join('');
    return `${D.is_admin ? `<div class="mb-3"><div class="btn-group btn-group-sm me-1"><button class="btn btn-success dropdown-toggle" data-bs-toggle="dropdown" id="mrUp"><i class="bi bi-cloud-upload"></i> Enviar pesos e activar</button>
          <ul class="dropdown-menu" style="max-height:70vh;overflow-y:auto">${DINO.map((d, i) => `<li><a class="dropdown-item" href="#" data-upw="${i}">DINOv3 ${esc(d.name)}</a></li>`).join('')}<li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="#" data-sam="up">SAM 3</a></li><li><a class="dropdown-item" href="#" data-gd="up">Grounding DINO</a></li><li><hr class="dropdown-divider"></li>
            ${BASES.map((b, i) => `${i && BASES[i - 1][3] === b[3] ? '' : `<li><h6 class="dropdown-header">${b[0] === 'pkgenimg' ? '' : 'Modelos base para treinar: '}${esc(b[3])}</h6></li>`}<li><a class="dropdown-item" href="#" data-trb="${i}">${esc(b[2])}</a></li>`).join('')}<li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="#" data-upw="x">Outro modelo (só envia os pesos)</a></li></ul></div>
        <button class="btn btn-sm btn-outline-primary" id="mrNew"><i class="bi bi-plus-lg"></i> Novo modelo</button>
        <div class="btn-group btn-group-sm ms-1"><button class="btn btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-stars"></i> Novo modelo DINOv3</button>
          <ul class="dropdown-menu">${DINO.map((d, i) => `<li><a class="dropdown-item" href="#" data-dino="${i}">${esc(d.name)} <span class="ai-meta">${d.dims} dim.</span></a></li>`).join('')}</ul></div>
        <div class="btn-group btn-group-sm ms-1"><button class="btn btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-scissors"></i> SAM 3</button>
          <ul class="dropdown-menu"><li><a class="dropdown-item" href="#" data-sam="new">Novo modelo SAM 3</a></li><li><a class="dropdown-item" href="#" data-sam="up">Enviar pesos e activar</a></li><li><a class="dropdown-item" href="#" data-sam="lic">Licença e requisitos</a></li></ul></div>
        <button class="btn btn-sm btn-outline-secondary ms-1" data-sam="perf"><i class="bi bi-speedometer2"></i> Desempenho SAM 3</button>
        <div class="btn-group btn-group-sm ms-1"><button class="btn btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-binoculars"></i> Grounding DINO</button>
          <ul class="dropdown-menu"><li><a class="dropdown-item" href="#" data-gd="new">Novo modelo Grounding DINO</a></li><li><a class="dropdown-item" href="#" data-gd="up">Enviar pesos e activar</a></li><li><a class="dropdown-item" href="#" data-gd="lic">Licença e requisitos</a></li></ul></div>
        <button class="btn btn-sm btn-outline-secondary ms-1" data-gd="perf"><i class="bi bi-speedometer2"></i> Desempenho Grounding DINO</button>
        <button class="btn btn-sm btn-outline-secondary ms-1" id="mrGuide"><i class="bi bi-signpost-split"></i> Guia passo a passo DINOv3</button>
        <span class="ai-meta ms-2">Aprovar assina o manifesto (imutável); mudanças = versão nova.</span></div>` : '<div class="ai-meta mb-3">Só os administradores definem e aprovam modelos.</div>'}
      ${rows || '<div class="ai-stat ai-meta">Ainda não há modelos registados.</div>'}`;
  }
  // Guia passo a passo para pôr o DINOv3 a funcionar (licença → pesos → pacote/receita → importar → manifesto → aprovar → instalar → usar)
  // envio dos pesos do computador para o MinIO (models_upload.js) e abertura do editor com o bloco `weights` já preenchido
  const activate = o => window.AIIMG_MS.dialog(Object.assign({servers: D.servers, sel, onDone: t => { msg = {ok: true, t}; tab = 'registry'; load(); }}, o));
  async function uploadWeights(i) {
    if (i != null) return activate({manifest: dinoManifest(DINO[i]), title: 'DINOv3 ' + DINO[i].name});
    try { await A.lib('models_upload', 'models'); } catch (e) { msg = {ok: false, t: e.message}; return draw(); }
    window.AIIMG_MU.dialog({model_id: '', version: '1.0', onDone: (weights, mid, ver) => {
      const m = JSON.parse(JSON.stringify(TEMPLATE));
      m.id = mid; m.version = ver; m.weights = weights;
      editor(m, 'Novo modelo', 'Pesos enviados para o MinIO e SHA-256 já calculados. Confirma o resto do manifesto, valida e guarda o rascunho; depois aprova e instala no servidor GPU (separador Servidores): ele descarrega os pesos do MinIO sozinho.');
    }});
  }
  function dinoGuide() {
    const lnk = (u, t) => `<a href="${u}" target="_blank" rel="noopener noreferrer">${t} <i class="bi bi-box-arrow-up-right"></i></a>`;
    const cmd = c => `<div class="ai-cmd my-1"><code>${esc(c)}</code><button class="btn btn-sm btn-outline-secondary" data-copy="${esc(c)}" title="Copiar"><i class="bi bi-clipboard"></i></button></div>`;
    const step = (n, t, body) => `<div class="d-flex gap-3 mb-3"><div class="badge rounded-pill bg-primary align-self-start" style="min-width:1.9rem">${n}</div><div class="flex-grow-1"><div class="fw-semibold">${t}</div><div class="small">${body}</div></div></div>`;
    const mb = A.modal('Guia: pôr o DINOv3 a funcionar', `
      <div class="ai-meta mb-3">Passo a passo, do zero até à pesquisa visual. Os pesos do DINOv3 têm licença própria da Meta e não são distribuídos pelo PK: tens de os obter tu.</div>
      ${step(1, 'Aceitar a licença e obter os pesos', `Lê a ${lnk('https://github.com/facebookresearch/dinov3/blob/main/LICENSE.md', 'DINOv3 License')} (confirma se o teu uso é permitido; o texto não fala explicitamente de uso comercial) e pede acesso ao modelo:
        ${lnk('https://github.com/facebookresearch/dinov3', 'repositório oficial (README com o formulário de download da Meta)')} · ${DINO.filter(d => !d.sat).map(d => lnk('https://huggingface.co/facebook/dinov3-' + d.k + '-pretrain-' + d.d, d.k)).join(' · ')}.<br>No Hugging Face tens de estar autenticado e aceitar as condições na página do modelo.`)}
      ${step(2, 'Descarregar os ficheiros do modelo', `Pelo Hugging Face (depois de aceitares as condições) ou pelo link da Meta, para <b>o teu computador</b>. Precisas de pelo menos <code>config.json</code>, <code>preprocessor_config.json</code> e <code>model.safetensors</code>. (Alternativa em linha de comandos, em qualquer máquina: ${cmd('huggingface-cli download facebook/dinov3-vitb16-pretrain-lvd1689m --local-dir ~/dinov3-vitb16')})`)}
      ${step(3, 'Enviar os pesos e activar', `Escolhe a variante, os ficheiros e os servidores, e aceita a licença. O PK envia os pesos para o MinIO, publica o pacote e as receitas, aprova o modelo e instala tudo nos servidores; acompanhas cada etapa nesta página.
        <div class="mt-1 d-flex flex-wrap gap-1">${DINO.map((d, i) => `<button class="btn btn-sm btn-success" data-g="upw" data-i="${i}"><i class="bi bi-cloud-upload"></i> ${esc(d.name)}</button>`).join('')}</div>
        <div class="ai-meta mt-1">Alternativa: se os ficheiros já estão numa pasta do servidor GPU, usa <a href="#" data-g="import">Importar pesos…</a> (Servidores), cria o modelo com <a href="#" data-g="new" data-i="0">o manifesto</a> e carrega em «Activar…».</div>`)}
      ${step(4, 'Usar no Data Explorer', `Em «Pesquisa visual» calcula embeddings do dataset e cria um índice; depois pesquisa por exemplos, procura duplicados e clusters, ou abre o «Mapa de embeddings».
        <div class="mt-1"><a class="btn btn-sm btn-primary" href="#/explorer" data-close>Abrir o Data Explorer</a></div>`)}`, 'lg');
    mb.onclick = ev => {
      if (ev.target.closest('a[data-close]')) { A.closeModal(); return; }
      const g = ev.target.closest('[data-g]');
      if (!g) return;
      const k = g.dataset.g;
      if (k === 'import') { ev.preventDefault(); A.closeModal(); importDialog(); }
      else if (k === 'upw') { A.closeModal(); uploadWeights(+g.dataset.i); }
      else if (k === 'new') { ev.preventDefault(); A.closeModal(); editor(dinoManifest(DINO[+g.dataset.i]), 'Novo modelo DINOv3', DINO_HINT); }
      else if (k === 'tab') { A.closeModal(); tab = g.dataset.t; draw(); }
    };
  }
  function editor(manifest, title, hint) {
    const body = A.modal(title, `${hint ? `<div class="alert alert-warning small">${hint}</div>` : ''}<div class="ai-meta mb-2">Manifesto JSON. Os pesos têm de estar no MinIO (<code>ai-models/…</code>): num servidor, <b>Importar pesos</b> envia uma pasta local do agente e devolve o bloco <code>weights</code>.</div>
      <textarea id="mrJson" class="form-control font-monospace" rows="22" spellcheck="false">${esc(JSON.stringify(manifest, null, 2))}</textarea>
      <div id="mrVal" class="small mt-2"></div>
      <div class="mt-3 d-flex gap-2"><button class="btn btn-outline-secondary" id="mrValidate">Validar</button><button class="btn btn-primary" id="mrSave">Guardar rascunho</button></div>`, 'lg');
    const parse = () => { try { return [JSON.parse(body.querySelector('#mrJson').value), null]; } catch (e) { return [null, 'JSON inválido: ' + e.message]; } };
    const show = r => { body.querySelector('#mrVal').innerHTML = r.ok ? '<span class="text-success"><i class="bi bi-check-circle"></i> Manifesto válido.</span>'
      : '<ul class="text-danger mb-0">' + (r.errors || [r.error]).map(e => `<li>${esc(e)}</li>`).join('') + '</ul>'; };
    body.querySelector('#mrValidate').onclick = async () => { const [m, e] = parse(); if (e) return show({ok: false, error: e}); try { show(await A.api('mr_validate', {manifest: m})); } catch (x) { show({ok: false, error: x.message}); } };
    body.querySelector('#mrSave').onclick = async () => {
      const [m, e] = parse(); if (e) return show({ok: false, error: e});
      try { await A.api('mr_save', {manifest: m}); A.closeModal(); msg = {ok: true, t: 'Rascunho guardado: ' + m.id + ' ' + m.version}; await load(); }
      catch (x) { show({ok: false, error: x.message}); }
    };
  }

  // ── Servidores ──
  function serversHtml() {
    if (!D.servers.length) return '<div class="ai-stat ai-meta">Ainda não há servidores emparelhados (Servers).</div>';
    const s = server();
    if (!s) return serverPicker();
    if (!s.supported) return serverPicker() + `<div class="alert alert-warning small">O agente deste servidor ainda não tem o Model Runtime. Cria e aprova uma release do agente 2.8 ou superior em Agent Updates.</div>`;
    const rt = s.modelrt || {models: [], gpus: [], cmds: []};
    const gpus = (rt.gpus || []).map(g => `<div class="ai-meta">GPU ${g.i}: ${A.bar(g.total ? 100 * (g.used || 0) / g.total : 0)} ${mb(g.used)} / ${mb(g.total)}</div>`).join('');
    const known = new Map();
    versionsAll().forEach(v => known.set(key(v.model_id, v.version), v));
    (rt.models || []).forEach(m => { if (!known.has(key(m.id, m.version))) known.set(key(m.id, m.version), {model_id: m.id, version: m.version, name: m.id, status: 'unregistered', size: m.size}); });
    const rows = [...known.values()].sort((a, b) => (a.model_id + a.version).localeCompare(b.model_id + b.version)).map(v => rowHtml(s, v, report(s, v.model_id, v.version))).join('');
    return `${serverPicker()}
      <div class="ai-stat mb-3"><div class="d-flex flex-wrap gap-4 align-items-start">
        <div style="min-width:260px">${gpus || '<div class="ai-meta">Sem GPU reportada.</div>'}<div class="ai-meta">Docker: ${rt.docker ? 'disponível' : 'indisponível'}</div></div>
        ${s.can_manage ? `<div><label class="ai-meta d-block">Orçamento de VRAM para modelos (MB, vazio = sem limite)</label>
          <div class="input-group input-group-sm" style="width:240px"><input class="form-control" id="mrBudget" value="${s.budget_mb || ''}" placeholder="sem limite"><button class="btn btn-outline-secondary" id="mrBudgetSave">Guardar</button></div>
          <div class="ai-meta">Acima do orçamento descarrega o modelo inactivo menos usado.</div></div>
          <div class="ms-auto"><button class="btn btn-sm btn-outline-secondary" id="mrImport"><i class="bi bi-cloud-upload"></i> Importar pesos para o MinIO</button></div>` : ''}
      </div></div>
      <table class="table table-sm align-middle"><thead><tr class="ai-meta"><th>Modelo</th><th>Estado neste servidor</th><th>Memória</th><th>Utilização</th><th>Política</th><th></th></tr></thead><tbody>${rows || '<tr><td colspan="6" class="ai-meta">Sem modelos registados.</td></tr>'}</tbody></table>`;
  }
  function rowHtml(s, v, r) {
    const id = esc(v.model_id) + '|' + esc(v.version), st = r ? r.state : 'absent', ok = v.status === 'approved', mg = s.can_manage;
    const act = (op, label, cls, extra) => `<button class="btn btn-sm btn-outline-${cls || 'secondary'}" data-op="${op}" data-m="${id}" ${extra || ''}>${label}</button>`;
    const b = [];
    if (mg) {
      if (!r || !r.installed) { if (ok) b.push(act('install', 'Instalar', 'primary')); }
      else {
        b.push(act('verify', 'Verificar'));
        if (st === 'loaded' || st === 'loading') b.push(act('unload', 'Descarregar'));
        else if (ok) b.push(act('load', 'Carregar', 'success'));
        if (ok) b.push(act('policy', 'Política'));
        b.push(act('remove', 'Remover', 'danger'));
      }
      const newer = D.models.find(m => m.model_id === v.model_id);
      const nv = newer && newer.versions.filter(x => x.status === 'approved' && x.version !== v.version && cmpVer(x.version, v.version) > 0).pop();
      if (r && r.installed && nv) b.push(act('update', 'Actualizar → ' + esc(nv.version), 'warning', `data-to="${esc(nv.version)}"`));
    }
    const pol = r && r.policy ? (r.policy.keep_loaded || r.pinned ? '<i class="bi bi-pin-angle-fill" title="mantido em memória"></i> ' : '') + (r.policy.idle_unload_s ? 'inactivo ' + Math.round(r.policy.idle_unload_s / 60) + ' min' : 'sem limite') : '—';
    return `<tr><td><strong>${esc(v.name || v.model_id)}</strong> <code>${esc(v.version)}</code><div class="ai-meta">${v.status === 'unregistered' ? 'não registado' : `<span class="badge bg-${VS[v.status][0]}">${VS[v.status][1]}</span>`}</div></td>
      <td><span class="badge bg-${ST[st][0]}">${ST[st][1]}</span>${r && r.error ? `<div class="small text-danger">${esc(r.error)}</div>` : ''}
        ${r && r.verified_at ? `<div class="ai-meta">${r.verify_ok ? '✔ verificado' : '✖ verificação falhou'} ${ago(r.verified_at)}</div>` : ''}</td>
      <td>${r && st === 'loaded' ? `VRAM ${mb(r.vram_mb != null ? r.vram_mb : r.vram_decl)} · RAM ${mb(r.ram_mb)}${r.load_s != null ? `<div class="ai-meta">carregou em ${(+r.load_s).toFixed(1)} s</div>` : ''}` : (r && r.installed ? bytes(r.size) + ' em disco' : '—')}</td>
      <td>${r && r.requests != null ? `${r.requests} pedidos${r.errors ? ` · <span class="text-danger">${r.errors} erros</span>` : ''}<div class="ai-meta">último uso ${ago(r.last_used)}</div>` : '—'}</td>
      <td class="small">${pol}${r && r.stop_reason && st !== 'loaded' ? `<div class="ai-meta">parou: ${esc(r.stop_reason)}</div>` : ''}</td>
      <td class="text-end text-nowrap">${b.join(' ')}</td></tr>`;
  }
  function cmpVer(a, b) {
    const x = a.split(/[.\-+]/).map(n => parseInt(n, 10) || 0), y = b.split(/[.\-+]/).map(n => parseInt(n, 10) || 0);
    for (let i = 0; i < Math.max(x.length, y.length); i++) { const d = (x[i] || 0) - (y[i] || 0); if (d) return d; }
    return 0;
  }
  async function send(op, mid, ver, params, policy, label) {
    msg = null;
    try {
      const r = await A.api('mr_cmd', {server_id: sel, op, model_id: mid, version: ver, params: params || {}, policy: policy || undefined});
      msg = {ok: true, t: (label || op) + ': pedido #' + r.id + ' enviado ao servidor (executa no próximo contacto do agente, ~5 s).'};
      await load();
      return r.id;
    } catch (e) { msg = {ok: false, t: e.message}; draw(); }
  }
  function policyDialog(mid, ver) {
    const s = server(), r = report(s, mid, ver), p = Object.assign({}, D.policy_default, (r && r.policy) || {});
    const body = A.modal('Política de memória · ' + mid + ' ' + ver, `
      <div class="row g-2">
        <div class="col-6"><label class="ai-meta">Descarregar após inactividade (s, 0 = nunca)</label><input class="form-control form-control-sm" id="p_idle" value="${p.idle_unload_s}"></div>
        <div class="col-6"><label class="ai-meta">Reciclar após N pedidos (0 = nunca)</label><input class="form-control form-control-sm" id="p_req" value="${p.max_requests}"></div>
        <div class="col-6"><label class="ai-meta">Limite de RAM do processo (MB, 0 = sem)</label><input class="form-control form-control-sm" id="p_rss" value="${p.max_rss_mb}"></div>
        <div class="col-6"><label class="ai-meta">Recarregar após N erros seguidos</label><input class="form-control form-control-sm" id="p_err" value="${p.max_consecutive_errors}"></div>
        <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="p_keep" ${p.keep_loaded || (r && r.pinned) ? 'checked' : ''}><label class="form-check-label" for="p_keep">Manter sempre carregado (fixar na VRAM; nunca despejado por inactividade nem por falta de memória)</label></div>
          <div class="form-check"><input type="checkbox" class="form-check-input" id="p_crash" ${p.restart_on_crash ? 'checked' : ''}><label class="form-check-label" for="p_crash">Reiniciar automaticamente se o processo falhar (máx. 3 em 10 min)</label></div></div>
      </div><button class="btn btn-primary mt-3" id="p_save">Guardar</button>`, 'sm');
    body.querySelector('#p_save').onclick = async () => {
      const n = id => parseInt(body.querySelector(id).value, 10) || 0, keep = body.querySelector('#p_keep').checked;
      A.closeModal();
      await send('policy', mid, ver, {pinned: keep}, {idle_unload_s: n('#p_idle'), max_requests: n('#p_req'), max_rss_mb: n('#p_rss'), max_consecutive_errors: Math.max(1, n('#p_err')), keep_loaded: keep,
        restart_on_crash: body.querySelector('#p_crash').checked}, 'Política');
    };
  }
  function importDialog() {
    const body = A.modal('Importar pesos para o MinIO', `<p class="small">Envia os ficheiros de uma pasta <b>da área de modelos do agente</b> (<code>~/…/data/models/&lt;pasta&gt;</code>) para <code>ai-models/models/&lt;id&gt;/&lt;versão&gt;/</code>.
      Nunca substitui objectos existentes. O resultado traz o bloco <code>weights</code> (sha256, tamanho, ref) para colar no manifesto. Exige permissão de escrita no bucket ai-models para o dono do servidor (Storage).</p>
      <div class="row g-2"><div class="col-12"><label class="ai-meta">Pasta no agente</label><input class="form-control form-control-sm" id="i_dir" placeholder="_import/meu-modelo"></div>
      <div class="col-7"><label class="ai-meta">Id do modelo</label><input class="form-control form-control-sm" id="i_id" placeholder="meu-modelo"></div>
      <div class="col-5"><label class="ai-meta">Versão</label><input class="form-control form-control-sm" id="i_ver" placeholder="1.0"></div></div>
      <button class="btn btn-primary mt-3" id="i_go">Importar</button><div id="i_out" class="mt-3"></div>`);
    body.querySelector('#i_go').onclick = async () => {
      const out = body.querySelector('#i_out'); out.innerHTML = '<div class="ai-meta">A enviar o pedido…</div>';
      try {
        const id = await A.api('mr_cmd', {server_id: sel, op: 'import', model_id: body.querySelector('#i_id').value.trim(), version: body.querySelector('#i_ver').value.trim(), params: {dir: body.querySelector('#i_dir').value.trim()}});
        poll(id.id, out, c => `<div class="text-success small mb-1">Concluído. Cola em <code>weights</code>:</div><textarea class="form-control font-monospace" rows="10" readonly>${esc(JSON.stringify(c.result.weights, null, 2))}</textarea>`);
      } catch (e) { out.innerHTML = `<div class="text-danger small">${esc(e.message)}</div>`; }
    };
  }
  async function poll(id, node, okHtml, tries) {
    tries = tries || 0;
    try {
      const c = (await A.api('mr_cmd_get', null, {id})).cmd;
      if (!node.isConnected) return;
      if (c.status === 'done') { node.innerHTML = okHtml(c); return; }
      if (c.status === 'failed') { node.innerHTML = `<div class="text-danger small"><i class="bi bi-x-circle"></i> ${esc(c.error || 'falhou')}</div>`; return; }
      node.innerHTML = `<div class="ai-meta"><span class="spinner-border spinner-border-sm"></span> ${c.status === 'queued' ? 'à espera do agente' : c.status === 'sent' ? 'enviado ao agente' : 'a executar'} ${esc(c.progress || '')}</div>`;
    } catch (e) { if (node.isConnected) node.innerHTML = `<div class="text-danger small">${esc(e.message)}</div>`; return; }
    if (tries < 1200) setTimeout(() => poll(id, node, okHtml, tries + 1), tries < 20 ? 500 : 1500);
  }

  // ── Testar ──
  function sample(sc) {
    if (!sc) return null;
    if (sc.default !== undefined) return sc.default;
    switch (sc.type) {
      case 'object': { const o = {}; Object.entries(sc.properties || {}).forEach(([k, v]) => { if ((sc.required || []).includes(k) || v.default !== undefined) o[k] = sample(v); }); return o; }
      case 'string': return ''; case 'number': case 'integer': return sc.min != null ? sc.min : 0; case 'boolean': return false;
      case 'enum': return (sc.values || [])[0]; case 'array': return []; case 'image': return {sha256: '<sha256 de uma imagem do ai-raw>'};
      default: return null;
    }
  }
  const manifests = {};
  async function manifestOf(id, v) { const k = key(id, v); if (!manifests[k]) manifests[k] = (await A.api('mr_get', null, {model_id: id, version: v})).manifest; return manifests[k]; }
  function testHtml() {
    const s = server(), opts = versionsAll().filter(v => v.status === 'approved');
    return serverPicker() + (!s || !s.supported ? '<div class="alert alert-warning small">Escolhe um servidor com Model Runtime.</div>' : !s.can_infer ? '<div class="alert alert-warning small">Precisas de pertencer a um projecto (gestor ou investigador) para executar modelos.</div>' : `
      <div class="ai-stat"><div class="row g-2 mb-2"><div class="col-md-5"><label class="ai-meta">Modelo</label><select class="form-select form-select-sm" id="tModel">
        ${opts.map(v => `<option value="${esc(v.model_id)}|${esc(v.version)}" ${test.last === v.model_id + '|' + v.version ? 'selected' : ''}>${esc(v.name)} ${esc(v.version)}</option>`).join('')}</select></div>
        <div class="col-md-3"><label class="ai-meta">Tarefa</label><select class="form-select form-select-sm" id="tTask"></select></div></div>
        <label class="ai-meta">Entrada (JSON, validada contra o esquema; imagens por <code>{"sha256": …}</code> do ai-raw)</label>
        <textarea id="tIn" class="form-control font-monospace" rows="8" spellcheck="false"></textarea>
        <div class="mt-2 d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" id="tRun"><i class="bi bi-play-fill"></i> Executar</button>
          <span class="ai-meta" id="tState">Se o modelo não estiver carregado, é carregado primeiro (arranque a frio).</span></div>
        <div id="tOut" class="mt-3"></div></div>`);
  }
  async function testPrepare() {
    const m = el.querySelector('#tModel'); if (!m) return;
    const [id, v] = m.value.split('|'); test.last = m.value;
    const man = await manifestOf(id, v), t = el.querySelector('#tTask');
    t.innerHTML = man.tasks.map(x => `<option>${esc(x)}</option>`).join('');
    t.onchange = () => { el.querySelector('#tIn').value = JSON.stringify(sample(man.io[t.value].input), null, 2); };
    t.onchange();
  }
  async function testRun() {
    const m = el.querySelector('#tModel').value.split('|'), task = el.querySelector('#tTask').value, out = el.querySelector('#tOut');
    let inputs; try { inputs = JSON.parse(el.querySelector('#tIn').value); } catch (e) { out.innerHTML = `<div class="text-danger small">JSON inválido: ${esc(e.message)}</div>`; return; }
    out.innerHTML = '<div class="ai-meta">A enviar…</div>';
    try {
      const r = await A.api('mr_cmd', {server_id: sel, op: 'infer', model_id: m[0], version: m[1], params: {task, inputs}});
      poll(r.id, out, c => `<div class="small mb-1"><span class="badge bg-${c.result.cold_start ? 'warning text-dark' : 'success'}">${c.result.cold_start ? 'arranque a frio' : 'modelo residente'}</span>
        modelo ${c.result.model_ms != null ? (+c.result.model_ms).toFixed(0) : '—'} ms · total ${(+c.result.total_ms).toFixed(0)} ms</div>
        <pre class="p-2 border rounded bg-light small" style="max-height:360px;overflow:auto">${esc(JSON.stringify(c.result.output, null, 2))}</pre>`);
    } catch (e) { out.innerHTML = `<div class="text-danger small">${esc(e.message)}</div>`; }
  }

  // ── Pedidos ──
  function cmdsHtml() {
    if (cmds == null) { loadCmds(); return serverPicker() + '<div class="ai-meta">A carregar…</div>'; }
    const C = {queued: 'secondary', sent: 'info text-dark', running: 'primary', done: 'success', failed: 'danger'};
    return serverPicker() + `<table class="table table-sm align-middle"><thead><tr class="ai-meta"><th>#</th><th>Operação</th><th>Modelo</th><th>Estado</th><th>Pedido por</th><th>Quando</th></tr></thead><tbody>
      ${cmds.map(c => `<tr><td>${c.id}</td><td>${esc(c.op)}</td><td>${esc(c.model_id || '')} ${esc(c.version || '')}</td><td><span class="badge bg-${C[c.status]}">${c.status}</span> ${esc(c.progress || '')}
        ${c.error ? `<div class="small text-danger">${esc(c.error)}</div>` : ''}${c.result && c.op === 'verify' ? verifyHtml(c.result) : ''}</td><td>${esc(c.requested_by || '—')}</td><td class="ai-meta">${esc(c.created_at)}</td></tr>`).join('') ||
        '<tr><td colspan="6" class="ai-meta">Sem pedidos.</td></tr>'}</tbody></table>`;
  }
  function verifyHtml(r) { return `<ul class="small mb-0 list-unstyled">${(r.checks || []).map(c => `<li class="${c.ok ? 'text-success' : 'text-danger'}">${c.ok ? '✔' : '✖'} ${esc(c.name)}: ${esc(c.msg)}</li>`).join('')}</ul>`; }

  // SAM 3 (pacote pksam3): manifesto de exemplo, envio de pesos, licença e desempenho (models_sam3.js)
  const SAM_HINT = 'Pesos do SAM 3 (<code>facebook/sam3</code>): acesso com aprovação no Hugging Face e <b>SAM License</b> (uso comercial não referido: <code>commercial: null</code>). A lista de <code>weights</code> tem de reflectir a pasta descarregada; os <code>sha256</code> são marcadores: usa «Enviar pesos e activar» para os preencher. <b>Aprovar o manifesto = aceitar a licença.</b>';
  async function samAction(k) {
    try { await A.lib('models_sam3', 'models'); } catch (e) { msg = {ok: false, t: e.message}; return draw(); }
    const S = window.AIIMG_SAM3;
    try {
      if (k === 'perf') return S.metrics();
      const m = await S.manifest();
      if (k === 'new') return editor(m, 'Novo modelo SAM 3', SAM_HINT);
      if (k === 'lic') return A.modal('SAM 3 — licença e requisitos', `<div class="small">${SAM_HINT}<ul class="mt-2"><li>Licença: «SAM License» (Meta, actualizada em 19/11/2025): uso, cópia, distribuição e obras derivadas permitidos sob o acordo; sem engenharia inversa; usos proibidos (militar, nuclear, espionagem, armas, ITAR); citar em publicações; sem garantias.</li>
        <li>Requisitos oficiais: Python ≥ 3.12, PyTorch ≥ 2.7, GPU CUDA ≥ 12.6 (backend «official»); o backend «transformers» (por omissão) usa <code>Sam3Model</code>/<code>Sam3TrackerModel</code>.</li><li>VRAM, versão mínima do transformers e ficheiros de pesos não vêm indicados nas páginas oficiais: mede-se em Desempenho e acerta-se o manifesto. Modelo com ~848 M de parâmetros.</li>
        <li>Instala a receita <b>sam3</b> (Installations) e o pacote <b>pksam3</b> (Agent Updates → Criar pacote → Aprovar).</li></ul></div>`);
      if (k === 'up') return activate({manifest: m, title: 'SAM 3'});
    } catch (e) { msg = {ok: false, t: e.message}; draw(); }
  }

  // Grounding DINO (pacote pkgrounding): manifesto de exemplo, envio de pesos, licença e desempenho (models_grounding.js)
  const GD_HINT = 'Pesos do Grounding DINO (<code>IDEA-Research/grounding-dino-tiny</code>, Apache-2.0 no cartão do modelo; o README do GitHub não indica licença separada para os checkpoints: <code>commercial: null</code>). A lista de <code>weights</code> tem de reflectir a pasta descarregada (modelo, config, tokenizer); os <code>sha256</code> são marcadores: usa «Enviar pesos e activar» para os preencher. <b>Aprovar o manifesto = aceitar a licença.</b>';
  async function gdAction(k) {
    try { await A.lib('models_grounding', 'models'); } catch (e) { msg = {ok: false, t: e.message}; return draw(); }
    const S = window.AIIMG_GD;
    try {
      if (k === 'perf') return S.metrics();
      const m = await S.manifest();
      if (k === 'new') return editor(m, 'Novo modelo Grounding DINO', GD_HINT);
      if (k === 'lic') return A.modal('Grounding DINO — licença e requisitos', `<div class="small">${GD_HINT}<ul class="mt-2"><li>Código: Apache-2.0 (© IDEA Research). Pesos: <code>grounding-dino-tiny</code> declara apache-2.0; <code>groundingdino_swint_ogc.pth</code> / <code>groundingdino_swinb_cogcoor.pth</code> (repositório oficial) sem licença separada indicada.</li>
        <li>Backend «transformers» (por omissão): <code>AutoModelForZeroShotObjectDetection</code>; backend «official»: repositório <code>IDEA-Research/GroundingDINO</code> (compilação com CUDA_HOME; <code>params.config</code> e <code>params.checkpoint</code> dentro da pasta do modelo).</li>
        <li>O prompt tem no máximo 256 tokens (o PK limita a 32 frases / 800 caracteres). VRAM e versões mínimas não vêm indicadas: mede-se em Desempenho (~0,2 B de parâmetros no tiny).</li>
        <li>Instala a receita <b>groundingdino</b> (Installations) e o pacote <b>pkgrounding</b> (Agent Updates → Criar pacote → Aprovar). As detecções são sempre propostas por validar.</li></ul></div>`);
      if (k === 'up') return activate({manifest: m, title: 'Grounding DINO'});
    } catch (e) { msg = {ok: false, t: e.message}; draw(); }
  }

  // modelos base do Training
  const BASES = [   // pacote, manifesto, nome e grupo no menu
    ['pkyolo', 'yolo11n', 'YOLO11 nano (AGPL-3.0)', 'YOLO (Ultralytics)'],
    ['pkyolo', 'yolo11m', 'YOLO11 médio (AGPL-3.0)', 'YOLO (Ultralytics)'],
    ['pklibre', 'yolov9-t', 'YOLOv9 tiny (MIT)', 'LibreYOLO'],
    ['pklibre', 'yolov9-s', 'YOLOv9 small (MIT)', 'LibreYOLO'],
    ['pklibre', 'yolox-nano', 'YOLOX nano (Apache-2.0)', 'LibreYOLO'],
    ['pklibre', 'yolox-tiny', 'YOLOX tiny (Apache-2.0)', 'LibreYOLO'],
    ['pklibre', 'yolox-s', 'YOLOX small (Apache-2.0)', 'LibreYOLO'],
    ['pklibre', 'rtmdet-tiny', 'RTMDet tiny (Apache-2.0)', 'LibreYOLO'],
    ['pklibre', 'picodet-s', 'PP-PicoDet S (Apache-2.0)', 'LibreYOLO'],
    ['pklibre', 'picodet-m', 'PP-PicoDet M (Apache-2.0)', 'LibreYOLO'],
    ['pklibre', 'd-fine-n', 'D-FINE nano (Apache-2.0)', 'LibreYOLO'],
    ['pklibre', 'd-fine-s', 'D-FINE small (Apache-2.0)', 'LibreYOLO'],
    ['pklibre', 'rf-detr-nano', 'RF-DETR nano (Apache-2.0)', 'LibreYOLO'],
    ['pklibre', 'deimv2-pico', 'DEIMv2 pico (Apache-2.0)', 'LibreYOLO'],
    ['pklibre', 'deimv2-n', 'DEIMv2 nano (Apache-2.0)', 'LibreYOLO'],
    ['pklibre', 'deimv2-s', 'DEIMv2 small (licença DINOv3)', 'LibreYOLO'],
    ['pklibre', 'edgecrafter-s', 'EdgeCrafter small (Apache-2.0)', 'LibreYOLO'],
    ['pkrtdetr', 'rtdetr-r50vd', 'RT-DETR R50vd (Apache-2.0)', 'RT-DETR, LW-DETR e EfficientDet'],
    ['pkrtdetr', 'rtdetr-v2-r18vd', 'RT-DETRv2 R18vd (Apache-2.0)', 'RT-DETR, LW-DETR e EfficientDet'],
    ['pkrtdetr', 'lw-detr-tiny', 'LW-DETR tiny (Apache-2.0)', 'RT-DETR, LW-DETR e EfficientDet'],
    ['pkrtdetr', 'efficientdet-lite0', 'EfficientDet-Lite0 (Apache-2.0)', 'RT-DETR, LW-DETR e EfficientDet'],
    ['pkh2detr', 'h2-detr-s', 'H2-DETR small (uso não comercial)', 'H2-DETR'],
    ['pkgenimg', 'flux2-klein-4b', 'FLUX.2 klein 4B (Apache-2.0)', 'Edição de imagens (Imagens sintéticas)'],
    ['pkgenimg', 'qwen-image-edit-2511', 'Qwen-Image-Edit 2511 (Apache-2.0)', 'Edição de imagens (Imagens sintéticas)']
  ];
  async function trainBase(i) {
    const [p, f, t] = BASES[i];
    try {
      const r = await fetch(`${window.AIIMG_CFG?.base || 'assets/aiimage/app/'}../packages/${p}/models/${f}.json?_=${Date.now()}`, {credentials: 'same-origin'});
      if (!r.ok) throw new Error('Não foi possível ler o manifesto de exemplo (' + r.status + ')');
      return activate({manifest: await r.json(), title: t});
    } catch (e) { msg = {ok: false, t: e.message}; draw(); }
  }

  // ── eventos ──
  async function onClick(ev) {
    const gm = ev.target.closest('[data-gd]');
    if (gm) { ev.preventDefault(); return gdAction(gm.dataset.gd); }
    const tb = ev.target.closest('[data-trb]');
    if (tb) { ev.preventDefault(); return trainBase(+tb.dataset.trb); }
    const uw = ev.target.closest('[data-upw]');
    if (uw) { ev.preventDefault(); return uploadWeights(uw.dataset.upw === 'x' ? null : +uw.dataset.upw); }
    const sm = ev.target.closest('[data-sam]');
    if (sm) { ev.preventDefault(); return samAction(sm.dataset.sam); }
    const dn = ev.target.closest('[data-dino]');
    if (dn) { ev.preventDefault(); return editor(dinoManifest(DINO[+dn.dataset.dino]), 'Novo modelo DINOv3', DINO_HINT); }
    const t = ev.target.closest('a[data-tab],button'); if (!t) return;
    if (t.dataset.tab) { ev.preventDefault(); tab = t.dataset.tab; msg = null; if (tab === 'cmds') cmds = null; draw(); if (tab === 'test') testPrepare(); return; }
    const sp = s => s.split('|');
    if (t.dataset.ms) { try { await A.api(t.dataset.ms, {id: +t.dataset.id}); msg = null; } catch (e) { msg = {ok: false, t: e.message}; } return load(); }
    if (t.dataset.act) { const [i, v] = sp(t.dataset.act), m = await manifestOf(i, v); return activate({model_id: i, version: v, title: `${m.name} ${v}`, license: m.license}); }
    if (t.id === 'mrNew') return editor(TEMPLATE, 'Novo modelo');
    if (t.dataset.newver) { const m = D.models.find(x => x.model_id === t.dataset.newver), v = m.versions[m.versions.length - 1];
      const man = JSON.parse(JSON.stringify(await manifestOf(v.model_id, v.version))); man.version = ''; return editor(man, 'Nova versão de ' + m.name); }
    if (t.dataset.edit) { const [i, v] = sp(t.dataset.edit); return editor(await manifestOf(i, v).then(m => (delete manifests[key(i, v)], m)), 'Editar rascunho ' + i + ' ' + v); }
    if (t.dataset.view) { const [i, v] = sp(t.dataset.view); const man = await A.api('mr_get', null, {model_id: i, version: v});
      return void A.modal('Manifesto · ' + i + ' ' + v, `<div class="ai-meta mb-2">${man.signed ? 'Assinado (Ed25519) — imutável.' : 'Rascunho (não assinado).'}</div><pre class="p-2 border rounded bg-light small" style="max-height:60vh;overflow:auto">${esc(JSON.stringify(man.manifest, null, 2))}</pre>`, 'lg'); }
    for (const [attr, act, ok] of [['approve', 'mr_approve', 'Versão aprovada e assinada.'], ['retire', 'mr_retire', 'Versão retirada: deixa de se poder instalar/carregar.'], ['react', 'mr_reactivate', 'Versão reactivada.']])
      if (t.dataset[attr]) {
        const [i, v] = sp(t.dataset[attr]);
        if (attr !== 'react' && !confirm(attr === 'approve' ? `Aprovar ${i} ${v}? O manifesto fica assinado e imutável.` : `Retirar ${i} ${v}?`)) return;
        try { await A.api(act, {model_id: i, version: v}); msg = {ok: true, t: ok}; } catch (e) { msg = {ok: false, t: e.message}; }
        return load();
      }
    if (t.id === 'mrBudgetSave') { try { await A.api('mr_server_set', {server_id: sel, vram_budget_mb: el.querySelector('#mrBudget').value.trim() || null}); msg = {ok: true, t: 'Orçamento guardado (aplica-se no próximo contacto do agente).'}; } catch (e) { msg = {ok: false, t: e.message}; } return load(); }
    if (t.id === 'mrImport') return importDialog();
    if (t.id === 'mrGuide') return dinoGuide();
    if (t.id === 'tRun') return testRun();
    if (t.dataset.op) {
      const [i, v] = sp(t.dataset.m), op = t.dataset.op;
      if (op === 'policy') return policyDialog(i, v);
      if (op === 'remove' && !confirm(`Remover ${i} ${v} deste servidor? Os ficheiros locais são apagados; os pesos continuam no MinIO.`)) return;
      if (op === 'update') return send('update', i, t.dataset.to, {load: false}, null, 'Actualizar para ' + t.dataset.to);
      if (op === 'load') return send('load', i, v, {}, null, 'Carregar');
      return send(op, i, v, {}, null, op);
    }
  }
  async function onChange(ev) {
    if (ev.target.id === 'mrServer') { sel = +ev.target.value; cmds = null; draw(); if (tab === 'test') testPrepare(); }
    if (ev.target.id === 'tModel') testPrepare();
  }

  A.register('models', {render, onData() {}, destroy});
})();
