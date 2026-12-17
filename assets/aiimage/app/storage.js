// AI Image → Storage: instância MinIO partilhada pelos servidores emparelhados (api/aiimage.php: store_*).
// Ligação (admin; a secret nunca vem para o browser), teste, buckets, capacidade, ligação de cada agente, permissões
// por bucket e explorador (só leitura; ficheiros pequenos descarregam-se pelo PK, os grandes pelos agentes).
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  let el = null, info = null, usage = null, browse = {bucket: 'ai-raw', prefix: '', data: null, token: null}, msg = {};
  const LV = {none: 'sem acesso', read: 'leitura', write: 'leitura e escrita'};
  const LVB = {none: 'secondary', read: 'info text-dark', write: 'success'};
  const fmtB = b => b == null ? '—' : b < 1048576 ? (b / 1024).toFixed(1) + ' KB' : b < 1073741824 ? (b / 1048576).toFixed(1) + ' MB' : A.gb(b);

  async function load() {
    try { info = await A.api('store_info'); } catch (e) { el.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    usage = info.usage;
    draw();
    if (info.config.enabled && !usage) loadUsage(false);
    if (info.config.enabled && !browse.data) list(browse.bucket, '');
  }
  async function loadUsage(refresh) {
    try { usage = await A.api('store_usage', null, refresh ? {refresh: 1} : {}); } catch (e) { msg.usage = e.message; }
    draw();
  }
  async function list(bucket, prefix, token) {
    browse = {bucket, prefix, data: token ? browse.data : null, token: null};
    msg.browse = null;
    try {
      const r = await A.api('store_ls', null, Object.assign({bucket, prefix}, token ? {token} : {}));
      if (token && browse.data) { r.folders = browse.data.folders.concat(r.folders); r.files = browse.data.files.concat(r.files); }
      browse.data = r;
    } catch (e) { msg.browse = e.message; browse.data = {folders: [], files: []}; }
    drawBrowse();
  }

  function render(container) {
    el = container.appendChild(document.createElement('div'));
    el.addEventListener('click', onClick);
    el.addEventListener('submit', ev => { ev.preventDefault(); if (ev.target.id === 'stFind') find(ev.target.q.value); });
    el.innerHTML = '<div class="ai-meta">A carregar…</div>';
    load();
  }

  function draw() {
    if (!el || !info) return;
    const c = info.config, adm = info.is_admin;
    el.innerHTML = `
      <h4><i class="bi bi-database"></i> Storage</h4>
      <div class="ai-meta mb-3">Uma instância MinIO (S3) partilhada pelos servidores emparelhados. Os dados grandes transferem-se directamente entre os agentes e o MinIO;
        o PK só guarda as credenciais (cifradas) e assina URLs temporários. Os dados originais (<code>ai-raw</code>) são imutáveis e endereçados pelo SHA-256 do conteúdo.</div>
      ${c.enabled ? '' : `<div class="alert alert-warning small">O armazenamento ainda não está configurado${adm ? ': preenche a ligação abaixo e usa <b>Testar</b>.' : ' — pede a um administrador.'}</div>`}
      ${adm ? connHtml(c) : ''}
      <div id="stUsage">${usageHtml()}</div>
      <div class="ai-stat mb-3"><div class="fw-semibold mb-2"><i class="bi bi-hdd-network"></i> Ligação dos agentes ao MinIO</div>${agentsHtml()}</div>
      <div class="ai-stat mb-3" id="stBrowseBox"><div class="fw-semibold mb-2 d-flex align-items-center"><i class="bi bi-folder2-open me-1"></i> Explorar
          <form id="stFind" class="ms-auto d-flex gap-1"><input name="q" class="form-control form-control-sm" style="width:260px" placeholder="procurar SHA-256 ou nome original"><button class="btn btn-sm btn-outline-secondary">Procurar</button></form></div>
        <div id="stBrowse">${c.enabled ? '<div class="ai-meta">A carregar…</div>' : '<div class="ai-meta">—</div>'}</div></div>
      ${adm ? permsHtml() : myPermsHtml()}
      ${helpHtml()}`;
    if (browse.data) drawBrowse();
  }

  function connHtml(c) {
    const f = (k, label, help, attrs) => `<div class="col-md-6"><label class="form-label small mb-0">${label}</label>
      <input class="form-control form-control-sm" name="${k}" value="${esc(c[k] ?? '')}" ${attrs || ''}><div class="ai-meta">${help || ''}</div></div>`;
    const chk = (k, label) => `<div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="${k}"${c[k] ? ' checked' : ''}><label class="form-check-label small">${label}</label></div>`;
    const t = msg.test;
    return `<div class="ai-stat mb-3"><div class="fw-semibold mb-2"><i class="bi bi-plug"></i> Ligação ao MinIO <span class="badge bg-${c.enabled ? 'success' : 'secondary'} ms-1">${c.enabled ? 'configurado' : 'por configurar'}</span></div>
      <form id="stConn" class="row g-2" autocomplete="off" onsubmit="return false">
        ${f('endpoint', 'Endpoint (usado pelo PK)', 'ex.: https://minio.lab:9000')}
        ${f('agent_endpoint', 'Endpoint para os agentes (opcional)', 'se os servidores chegam ao MinIO por outro endereço (os URLs assinados incluem o endereço)')}
        ${f('region', 'Região', 'MinIO: us-east-1, salvo configuração própria')}
        ${f('bucket', 'Bucket único (opcional)', 'vazio = 5 buckets (ai-raw, ai-datasets, …). Se a access key só pode usar um bucket existente, indica-o: os 5 passam a pastas dentro dele')}
        ${f('prefix', 'Pasta dentro do bucket (opcional)', 'ex.: pk ou lab/aiimage → ' + esc((c.bucket || 'bucket') + '/') + '<i>pasta</i>/ai-raw/…')}
        ${f('access_key', 'Access key', c.bucket ? 'utilizador do MinIO com leitura e escrita nessa pasta do bucket' : 'utilizador do MinIO com acesso aos 5 buckets (e, opcional, admin:ServerInfo para a capacidade)')}
        <div class="col-md-6"><label class="form-label small mb-0">Secret key</label>
          <input class="form-control form-control-sm" name="secret" type="password" autocomplete="new-password" placeholder="${c.has_secret ? '•••••••• guardada (deixa vazio para manter)' : 'obrigatória'}">
          <div class="ai-meta">guardada cifrada no PK; nunca é enviada ao browser nem aos agentes</div></div>
        ${f('part_mb', 'Tamanho das partes (MB)', 'multipart acima deste tamanho (8–512)', 'type="number" min="8" max="512"')}
        ${f('url_ttl', 'Validade dos URLs assinados (s)', '300–43200; cada parte pede um URL novo se expirar', 'type="number" min="300" max="43200"')}
        ${f('cache_gb', 'Cache local em cada servidor (GB)', '0 = sem cache; sai o que foi usado há mais tempo', 'type="number" min="0"')}
        <div class="col-12 d-flex flex-wrap gap-3">${chk('path_style', 'path-style (MinIO: sim)')}${chk('verify_tls', 'verificar o certificado TLS')}</div>
        <div class="col-12 d-flex gap-2 align-items-center">
          <button class="btn btn-primary btn-sm" data-act="save">Guardar</button>
          <button class="btn btn-outline-secondary btn-sm" data-act="test"${c.has_secret ? '' : ' disabled'}><i class="bi bi-activity"></i> Testar</button>
          <button class="btn btn-outline-secondary btn-sm" data-act="buckets"${c.enabled ? '' : ' disabled'}><i class="bi bi-plus-square"></i> ${c.bucket ? 'Preparar bucket' : 'Criar buckets em falta'}</button>
          ${c.has_secret ? '<button class="btn btn-link btn-sm text-danger ms-auto" data-act="clear">Remover secret</button>' : ''}
          <span class="small" id="stConnMsg">${esc(msg.conn || '')}</span></div>
      </form>
      ${t ? `<div class="mt-2 small">${t.steps ? t.steps.map(s => `<div><i class="bi bi-${s.ok ? 'check-circle text-success' : 'x-circle text-danger'}"></i> ${esc(s.msg)}</div>`).join('') : esc(t)}</div>` : ''}
      ${msg.buckets ? `<div class="mt-2 small">${Object.entries(msg.buckets).map(([b, r]) => `<div><i class="bi bi-${r.ok ? 'check-circle text-success' : 'x-circle text-danger'}"></i> <code>${esc(b)}</code> ${esc(r.msg)}</div>`).join('')}</div>` : ''}
    </div>`;
  }

  function usageHtml() {
    const u = usage, mine = info.mine || {};
    const d = u?.disks;
    const rows = Object.entries(info.buckets).map(([b, desc]) => {
      const x = u?.buckets?.[b];
      return `<tr><td><a href="#" data-act="open" data-bucket="${esc(b)}"><code>${esc(b)}</code></a>${b === 'ai-raw' ? ' <i class="bi bi-lock" title="imutável"></i>' : ''}</td>
        <td class="small">${esc(desc)}${info.config.bucket ? `<div class="ai-meta">em <code>${esc(info.config.bucket + '/' + (info.config.prefix ? info.config.prefix + '/' : '') + b + '/')}</code></div>` : ''}</td><td class="text-end">${x ? fmtB(x.bytes) + (x.partial ? '+' : '') : '—'}</td><td class="text-end">${x ? x.objects.toLocaleString('pt-PT') + (x.partial ? '+' : '') : '—'}</td>
        <td><span class="badge bg-${LVB[mine[b]]}">${LV[mine[b]]}</span></td></tr>`;
    }).join('');
    return `<div class="ai-stat mb-3"><div class="fw-semibold mb-2 d-flex align-items-center"><i class="bi bi-pie-chart me-1"></i> Capacidade e buckets
        ${info.is_admin && info.config.enabled ? '<button class="btn btn-sm btn-link ms-auto" data-act="usage"><i class="bi bi-arrow-clockwise"></i> Recalcular</button>' : ''}</div>
      ${d ? `<div class="mb-2">${A.bar(d.total ? (d.total - d.free) / d.total * 100 : 0)}<span class="small">${A.gb(d.total - d.free)} usados de ${A.gb(d.total)} · <b>${A.gb(d.free)} livres</b> · ${d.count} disco(s)${d.offline ? ` · <span class="text-danger">${d.offline} offline</span>` : ''}</span>
        <div class="ai-meta">${esc(d.note)}</div></div>` : u ? '<div class="ai-meta small mb-2">Capacidade dos discos indisponível (a access key não tem permissões de administração do MinIO): só o ocupado por bucket.</div>' : ''}
      ${msg.usage ? `<div class="text-danger small">${esc(msg.usage)}</div>` : ''}
      <table class="table table-sm align-middle mb-1"><thead><tr><th>Bucket</th><th>Conteúdo</th><th class="text-end">Ocupado</th><th class="text-end">Objectos</th><th>A tua permissão</th></tr></thead><tbody>${rows}</tbody></table>
      <div class="ai-meta small">${u ? `calculado: ${A.ago(u.at)}${u.source === 'list' ? ' pela listagem dos objectos' + (u.partial ? ' (parcial: buckets grandes — volta a recalcular para continuar)' : '') : ' pela API do MinIO'}` : info.config.enabled ? 'a calcular…' : ''}
        · ${info.objects.toLocaleString('pt-PT')} objecto(s) no índice do PK (SHA-256)</div></div>`;
  }

  function agentsHtml() {
    const ag = info.agents || [];
    if (!ag.length) return '<div class="ai-meta small">Nenhum servidor emparelhado.</div>';
    return `<table class="table table-sm small mb-0"><thead><tr><th>Servidor</th><th>Ligação ao MinIO</th><th>Cache local</th></tr></thead><tbody>${ag.map(a => {
      const o = a.objstore;
      const st = !a.supported ? '<span class="ai-meta">agente sem suporte (2.7+)</span>' : !o ? '<span class="ai-meta">por verificar</span>'
        : o.ok ? '<span class="text-success"><i class="bi bi-check-circle"></i> acessível</span>' : `<span class="text-danger"><i class="bi bi-x-circle"></i> ${esc(o.error || 'inacessível')}</span>`;
      const c = o?.cache;
      return `<tr><td>${esc(a.name)} ${a.online ? '' : '<span class="ai-meta">(offline)</span>'}</td><td>${st}${o?.at ? ` <span class="ai-meta">· ${A.ago(o.at)}</span>` : ''}</td>
        <td>${c ? `${fmtB(c.bytes)} / ${c.max ? A.gb(c.max) : 'sem cache'} · ${c.files} ficheiro(s)` : '—'}</td></tr>`;
    }).join('')}</tbody></table>`;
  }

  function drawBrowse() {
    const box = el?.querySelector('#stBrowse');
    if (!box) return;
    const d = browse.data;
    if (!d) { box.innerHTML = '<div class="ai-meta">A carregar…</div>'; return; }
    const segs = browse.prefix.split('/').filter(Boolean);
    const crumbs = [`<a href="#" data-act="open" data-bucket="${esc(browse.bucket)}" data-prefix="">${esc(browse.bucket)}</a>`]
      .concat(segs.map((s, i) => `<a href="#" data-act="open" data-bucket="${esc(browse.bucket)}" data-prefix="${esc(segs.slice(0, i + 1).join('/') + '/')}">${esc(s)}</a>`));
    const buckets = Object.keys(info.buckets).filter(b => info.mine[b] !== 'none');
    box.innerHTML = `<div class="d-flex align-items-center gap-2 mb-2">
        <select class="form-select form-select-sm" style="width:auto" data-act="bucket">${buckets.map(b => `<option${b === browse.bucket ? ' selected' : ''}>${esc(b)}</option>`).join('')}</select>
        <span class="small">${crumbs.join(' / ')}</span></div>
      ${msg.browse ? `<div class="text-danger small">${esc(msg.browse)}</div>` : ''}
      <div style="max-height:420px;overflow:auto"><table class="table table-sm small mb-0"><thead><tr><th>Nome</th><th class="text-end">Tamanho</th><th>SHA-256</th><th>Origem</th><th></th></tr></thead><tbody>
      ${d.folders.map(f => `<tr><td colspan="5"><a href="#" data-act="open" data-bucket="${esc(browse.bucket)}" data-prefix="${esc(f)}"><i class="bi bi-folder"></i> ${esc(f.slice(browse.prefix.length))}</a></td></tr>`).join('')}
      ${d.files.map(f => `<tr><td class="text-break">${esc(f.key.slice(browse.prefix.length))}${f.name && browse.bucket === 'ai-raw' ? `<div class="ai-meta">${esc(f.name)}</div>` : ''}</td>
        <td class="text-end text-nowrap">${fmtB(f.size)}</td><td>${f.sha256 ? `<code title="${esc(f.sha256)}">${esc(f.sha256.slice(0, 12))}…</code>` : '<span class="ai-meta">fora do índice</span>'}</td>
        <td class="ai-meta">${esc(f.by || '')}${f.indexed_at ? ' ' + esc(f.indexed_at) : ''}</td>
        <td>${f.size <= 256 * 1048576 ? `<a class="btn btn-sm btn-outline-secondary py-0" href="api/aiimage.php?action=store_download&bucket=${encodeURIComponent(browse.bucket)}&key=${encodeURIComponent(f.key)}" title="Descarregar pelo PK"><i class="bi bi-download"></i></a>`
          : `<button class="btn btn-sm btn-outline-secondary py-0" data-act="cli" data-ref="${esc(browse.bucket + '/' + f.key)}" title="Grande: descarregar num servidor"><i class="bi bi-terminal"></i></button>`}</td></tr>`).join('')}
      ${!d.folders.length && !d.files.length ? '<tr><td colspan="5" class="ai-meta">Vazio.</td></tr>' : ''}
      </tbody></table></div>
      ${d.truncated ? `<button class="btn btn-sm btn-link" data-act="more">Mostrar mais</button>` : ''}`;
  }

  async function find(q) {
    const box = el.querySelector('#stBrowse');
    try {
      const r = await A.api('store_find', null, {q: q.trim()});
      box.innerHTML = `<div class="mb-2 small"><a href="#" data-act="open" data-bucket="${esc(browse.bucket)}" data-prefix="${esc(browse.prefix)}">← voltar ao explorador</a> · ${r.objects.length} resultado(s) para <code>${esc(q)}</code></div>
        <table class="table table-sm small"><thead><tr><th>Objecto</th><th>Nome original</th><th class="text-end">Tamanho</th><th>SHA-256</th></tr></thead><tbody>
        ${r.objects.map(o => `<tr><td class="text-break"><code>${esc(o.bucket)}/${esc(o.key)}</code></td><td>${esc(o.name || '')}</td><td class="text-end">${fmtB(+o.size)}</td><td><code>${esc(o.sha256.slice(0, 16))}…</code></td></tr>`).join('')
          || '<tr><td colspan="4" class="ai-meta">Nada no índice (procura por 6+ caracteres do SHA-256 ou parte do nome).</td></tr>'}</tbody></table>`;
    } catch (e) { box.innerHTML = `<div class="text-danger small">${esc(e.message)}</div>`; }
  }

  // ── permissões ──
  let rules = null;
  function permsHtml() {
    rules = rules || (info.rules || []).map(r => ({user_id: +r.user_id, bucket: r.bucket, level: r.level}));
    const users = [0].concat([...new Set(rules.map(r => r.user_id).filter(u => u))]);
    const get = (u, b) => rules.find(r => r.user_id === u && r.bucket === b)?.level || '';
    const B = Object.keys(info.buckets);
    const sel = (u, b) => `<select class="form-select form-select-sm" data-perm="${u}|${b}">
        <option value="">${u === 0 ? (b === '*' ? '—' : 'omissão: ' + LV[info.defaults[b]]) : 'herdado'}</option>
        ${Object.entries(LV).map(([k, v]) => `<option value="${k}"${get(u, b) === k ? ' selected' : ''}>${v}</option>`).join('')}</select>`;
    const others = Object.entries(info.users || {}).filter(([id]) => !users.includes(+id));
    return `<div class="ai-stat mb-3"><div class="fw-semibold mb-2"><i class="bi bi-shield-lock"></i> Permissões por bucket</div>
      <div class="ai-meta small mb-2">Valem para o explorador, para as entradas/resultados das tarefas (com as permissões de quem cria a tarefa) e para o
        <code>pk_aiimage_worker.py store</code> num servidor (com as do dono do servidor). Administradores têm sempre leitura e escrita. Ordem: utilizador + bucket › utilizador + todos › todos + bucket › todos + todos › omissão.
        Escrita no <code>ai-raw</code> cria objectos novos (nunca substitui nem apaga).</div>
      <div class="table-responsive"><table class="table table-sm align-middle small"><thead><tr><th>Quem</th><th>todos os buckets</th>${B.map(b => `<th><code>${esc(b)}</code></th>`).join('')}<th></th></tr></thead><tbody>
      ${users.map(u => `<tr><td class="text-nowrap">${u === 0 ? '<b>Todos os utilizadores</b>' : esc(info.users[u] || ('#' + u))}</td><td>${sel(u, '*')}</td>${B.map(b => `<td>${sel(u, b)}</td>`).join('')}
        <td>${u ? `<button class="btn btn-sm btn-link text-danger p-0" data-act="rmuser" data-user="${u}" title="Retirar regras"><i class="bi bi-x-lg"></i></button>` : ''}</td></tr>`).join('')}
      </tbody></table></div>
      <div class="d-flex gap-2 align-items-center">
        <select class="form-select form-select-sm" style="width:auto" id="stAddUser"><option value="">+ utilizador…</option>${others.map(([id, n]) => `<option value="${id}">${esc(n)}</option>`).join('')}</select>
        <button class="btn btn-primary btn-sm" data-act="perms">Guardar permissões</button><span class="small" id="stPermMsg">${esc(msg.perms || '')}</span></div></div>`;
  }
  function myPermsHtml() { return ''; }   // já na tabela dos buckets

  function helpHtml() {
    return `<div class="ai-stat"><div class="fw-semibold mb-2"><i class="bi bi-question-circle"></i> Como usar</div>
      <div class="small">
        <b>Carregar dados originais</b> (num servidor com o agente; os ficheiros vão directamente para o MinIO, duplicados não se enviam):
        ${A.cmdBlock('', 'python3 ~/.local/share/pk-aiimage/current/pk_aiimage_worker.py store ingest /dados/fotos --dataset vinhas --version 1')}
        <div class="mt-1">Fica <code>ai-raw/sha256/&lt;aa&gt;/&lt;bb&gt;/&lt;sha256&gt;</code> por ficheiro e o manifesto <code>ai-datasets/vinhas/1/manifest.jsonl</code> (caminho, SHA-256, tamanho).</div>
        <div class="mt-2"><b>Tarefas</b> (Jobs → Nova tarefa): entradas <code>s3:ai-datasets/vinhas/1/manifest.jsonl</code> (o manifesto e os originais), <code>s3:ai-models/yolo/3/</code> (um prefixo) ou um objecto;
          resultados <code>s3:ai-derived/thumbnails/{uuid}/</code>. O agente transfere as entradas para <code>ctx.inputs[i]["path"]</code> antes de o plugin arrancar
          (da cache local quando já as tem) e envia o que o plugin escrever em <code>ctx.outputs[i]["path"]</code> quando termina bem.</div>
        <div class="mt-2">Outros: <code>store put FICHEIRO bucket/chave</code>, <code>store get bucket/chave DESTINO</code>, <code>store ls bucket/prefixo</code>, <code>store cache --prune</code>.</div>
      </div></div>`;
  }

  async function onClick(ev) {
    const b = ev.target.closest('[data-act]');
    if (!b) return;
    const act = b.dataset.act;
    if (b.tagName === 'A' || act !== 'bucket') ev.preventDefault();
    try {
      if (act === 'save' || act === 'clear') {
        const f = el.querySelector('#stConn');
        const cfg = {};
        f.querySelectorAll('input[name]').forEach(i => { if (i.name !== 'secret') cfg[i.name] = i.type === 'checkbox' ? (i.checked ? 1 : 0) : i.value; });
        if (act === 'clear' && !confirm('Remover a secret? Os agentes deixam de conseguir transferir até a voltares a definir.')) return;
        const body = {config: cfg, secret: f.secret.value, clear_secret: act === 'clear'};
        try { await A.api('store_config', body); }
        catch (e) {
          if (!/Confirma para continuar/.test(e.message) || !confirm(e.message)) throw e;
          await A.api('store_config', Object.assign(body, {confirm_layout: 1}));
        }
        msg.conn = 'Guardado.'; msg.test = null;
        return load();
      }
      if (act === 'test') { b.disabled = true; msg.test = 'a testar…'; draw(); msg.test = await A.api('store_test', {}); info = await A.api('store_info'); return draw(); }
      if (act === 'buckets') { b.disabled = true; msg.buckets = (await A.api('store_buckets', {})).buckets; return draw(); }
      if (act === 'usage') { msg.usage = null; b.disabled = true; return loadUsage(true); }
      if (act === 'open') { el.querySelector('#stBrowseBox')?.scrollIntoView({block: 'nearest'}); return list(b.dataset.bucket, b.dataset.prefix || ''); }
      if (act === 'more') return list(browse.bucket, browse.prefix, browse.data.next);
      if (act === 'cli') return A.modal('Descarregar num servidor', `<div class="small mb-2">Ficheiros grandes não passam pelo PK: corre num servidor com o agente (a transferência é directa com o MinIO e verifica o SHA-256).</div>
          ${A.cmdBlock('', 'python3 ~/.local/share/pk-aiimage/current/pk_aiimage_worker.py store get ' + b.dataset.ref + ' .')}`);
      if (act === 'rmuser') { rules = rules.filter(r => r.user_id !== +b.dataset.user); return draw(); }
      if (act === 'perms') {
        const out = [];
        el.querySelectorAll('[data-perm]').forEach(s => { if (s.value) { const [u, bk] = s.dataset.perm.split('|'); out.push({user_id: +u, bucket: bk, level: s.value}); } });
        const r = await A.api('store_perms', {rules: out});
        rules = r.rules.map(x => ({user_id: +x.user_id, bucket: x.bucket, level: x.level}));
        msg.perms = 'Guardado.';
        info = await A.api('store_info');
        return draw();
      }
    } catch (e) {
      if (act === 'save' || act === 'clear') msg.conn = e.message;
      else if (act === 'perms') msg.perms = e.message;
      else if (act === 'test' || act === 'buckets') msg.test = e.message;
      else alert(e.message);
      draw();
    }
  }

  function onChange(ev) {
    const t = ev.target;
    if (t.dataset.act === 'bucket') list(t.value, '');
    if (t.id === 'stAddUser' && t.value) { rules.push({user_id: +t.value, bucket: '*', level: ''}); rules = rules.filter(r => r.level || r.user_id); draw(); }
    if (t.dataset.perm) {   // mantém as escolhas ao redesenhar
      const [u, bk] = t.dataset.perm.split('|');
      rules = rules.filter(r => !(r.user_id === +u && r.bucket === bk));
      rules.push({user_id: +u, bucket: bk, level: t.value});
    }
  }

  A.register('storage', {
    render(container) { render(container); el.addEventListener('change', onChange); },
    destroy() { el = null; info = null; rules = null; browse = {bucket: 'ai-raw', prefix: '', data: null, token: null}; msg = {}; },
  });
})();
