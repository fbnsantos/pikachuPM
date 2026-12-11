<?php
// tabs/s3.php — Infraestrutura → Object Storage (S3). Lógica em api/s3.php (assinatura SigV4 em api/s3_lib.php).
?>
<style>
.s3-wrap { max-width: 1400px; }
.s3-meta { color:#6c757d; font-size:.85em; }
.s3-bar { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-bottom:10px; }
.s3-crumb { font-family: Menlo, Consolas, monospace; font-size:.9em; display:flex; flex-wrap:wrap; align-items:center; gap:2px; }
.s3-crumb a { text-decoration:none; padding:1px 4px; border-radius:4px; } .s3-crumb a:hover { background:#e9ecef; }
.s3-table td, .s3-table th { vertical-align:middle; font-size:.9em; }
.s3-table tr.s3-dir td.s3-name { font-weight:600; }
.s3-name a { text-decoration:none; color:inherit; } .s3-name a:hover { text-decoration:underline; }
.s3-drop { position:relative; min-height:200px; border:2px dashed transparent; border-radius:10px; }
.s3-drop.over { border-color:#0d6efd; background:rgba(13,110,253,.04); }
.s3-drop.over::after { content:'Larga aqui para carregar'; position:absolute; inset:0; display:flex; align-items:center; justify-content:center; font-weight:600; color:#0d6efd; pointer-events:none; }
.s3-q { max-height:200px; overflow:auto; }
.s3-q .progress { height:6px; }
.s3-usage { display:grid; grid-template-columns:repeat(auto-fill, minmax(300px, 1fr)); gap:10px; margin-bottom:14px; }
.s3-ucard { border:1px solid #dee2e6; border-radius:10px; padding:10px 12px; background:#fff; }
.s3-ucard.cur { border-color:#86b7fe; box-shadow:0 0 0 2px rgba(13,110,253,.08); }
.s3-ubar { height:8px; border-radius:4px; background:#e9ecef; overflow:hidden; }
.s3-ubar > div { height:100%; background:#198754; } .s3-ubar > div.warn { background:#ffc107; } .s3-ubar > div.bad { background:#dc3545; }
.s3-ub { display:flex; gap:6px; align-items:center; font-size:.82em; padding:1px 0; }
.s3-ub a { text-decoration:none; font-family: Menlo, Consolas, monospace; }
.s3-empty { padding:40px; text-align:center; color:#6c757d; border:1px dashed #ced4da; border-radius:10px; }
</style>

<div class="s3-wrap" id="s3App"><div class="s3-meta">A carregar…</div></div>

<div class="modal fade" id="s3Modal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <form class="modal-content" id="s3Form" autocomplete="off">
      <div class="modal-header"><h5 class="modal-title" id="s3ModalTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body" id="s3ModalBody"></div>
      <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="s3ModalOk">Guardar</button></div>
    </form>
  </div>
</div>

<script>
(function () {
  const API = 'api/s3.php';
  const $ = (s, r = document) => r.querySelector(s);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const app = $('#s3App');
  let CONNS = [], MAXUP = 0, C = null, BUCKETS = [], BUCKET = '', PREFIX = '', LIST = null, FILTER = '', QUEUE = [], USAGE = {};

  async function api(action, body, params) {
    const q = new URLSearchParams(Object.assign({action}, params || {}));
    const opt = {credentials: 'same-origin'};
    if (body) Object.assign(opt, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-PK-S3': '1'}, body: JSON.stringify(body)});
    const r = await fetch(API + '?' + q, opt);
    let j = {}; try { j = await r.json(); } catch (e) {}
    if (!r.ok) throw new Error(j.error || ('HTTP ' + r.status));
    return j;
  }
  const err = e => alert(e.message || e);
  const fmtB = n => n == null ? '' : n >= 1099511627776 ? (n / 1099511627776).toFixed(1) + ' TB' : n >= 1073741824 ? (n / 1073741824).toFixed(1) + ' GB' : n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : n >= 1024 ? (n / 1024).toFixed(0) + ' KB' : n + ' B';
  const fmtD = s => s ? new Date(s).toLocaleString('pt-PT', {dateStyle: 'short', timeStyle: 'short'}) : '';
  const baseName = k => k.replace(/\/$/, '').split('/').pop();
  const PREVIEW = /\.(png|jpe?g|gif|webp|pdf|txt|log|csv|md|json|ya?ml|mp4|webm|mp3)$/i;
  function icon(k) {
    const e = (k.split('.').pop() || '').toLowerCase();
    return /^(png|jpe?g|gif|webp|svg|bmp|tiff?)$/.test(e) ? 'file-earmark-image' : /^(mp4|webm|mkv|avi|mov)$/.test(e) ? 'file-earmark-play'
      : /^(zip|gz|tgz|bz2|xz|7z|tar|rar)$/.test(e) ? 'file-earmark-zip' : e === 'pdf' ? 'file-earmark-pdf' : /^(csv|xlsx?|ods)$/.test(e) ? 'file-earmark-spreadsheet'
      : /^(py|js|php|c|cpp|h|java|sh|json|ya?ml|xml|ipynb)$/.test(e) ? 'file-earmark-code' : /^(txt|md|log)$/.test(e) ? 'file-earmark-text' : 'file-earmark';
  }
  function setHash() { history.replaceState(null, '', '#' + new URLSearchParams({s3: C ? C.id : '', b: BUCKET, p: PREFIX})); }
  const dlUrl = (k, inline) => API + '?' + new URLSearchParams({action: 'download', id: C.id, bucket: BUCKET, key: k, inline: inline ? 1 : 0});

  // ── Arranque / ligações ───────────────────────────────────────
  async function load(state) {
    try { const j = await api('list'); CONNS = j.connections; MAXUP = j.max_upload; }
    catch (e) { app.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    if (!CONNS.length) { C = null; return render(); }
    loadUsage();
    const id = +(state && state.s3) || +(localStorage.getItem('s3.conn') || 0);
    await choose(CONNS.find(c => c.id === id) || CONNS[0], state);
  }
  async function choose(c, state) {
    C = c; BUCKETS = []; BUCKET = ''; PREFIX = ''; LIST = null; FILTER = '';
    localStorage.setItem('s3.conn', c.id);
    render();
    try {
      const j = await api('buckets', null, {id: c.id});
      BUCKETS = j.buckets.map(b => b.name);
      BUCKET = state && state.b && BUCKETS.includes(state.b) ? state.b : (j.fixed || BUCKETS.length === 1 ? BUCKETS[0] : '');
      PREFIX = state && state.p && BUCKET ? state.p : '';
      if (BUCKET) return ls();
      render();
    } catch (e) { LIST = {error: e.message}; render(); }
  }
  async function ls(more) {
    if (!more) { LIST = null; render(); }
    try {
      const j = await api('ls', null, Object.assign({id: C.id, bucket: BUCKET, prefix: PREFIX}, more ? {token: LIST.next} : {}));
      PREFIX = j.prefix;
      if (more) { LIST.folders.push(...j.folders); LIST.files.push(...j.files); LIST.truncated = j.truncated; LIST.next = j.next; }
      else LIST = j;
    } catch (e) { LIST = {error: e.message}; }
    setHash(); render();
  }

  // ── Render ────────────────────────────────────────────────────
  function render() {
    if (!CONNS.length) {
      app.innerHTML = `${head()}<div class="s3-empty">Ainda não há ligações ao Object Storage.<br>
        <span class="s3-meta">Precisas do endpoint S3, de uma access key e da secret key (pede-as à equipa de IT / Object Storage do INESC TEC).</span><br>
        <button class="btn btn-outline-primary btn-sm mt-2" data-act="conn-new">Adicionar ligação</button></div>`;
      return;
    }
    app.innerHTML = head() + usageHtml() + body();
    const d = $('#s3Drop');
    if (d) bindDrop(d);
    const f = $('#s3Filter');
    if (f) { f.value = FILTER; f.oninput = () => { FILTER = f.value; $('#s3Rows').innerHTML = rows(); }; }
  }
  // ── Espaço ocupado / livre ────────────────────────────────────
  // Cada pedido dura ~8 s; enquanto o servidor disser "pending" (bucket grande a ser contado) volta a pedir e mostra o parcial.
  // As ligações são calculadas em paralelo para uma lenta não atrasar as outras.
  function loadUsage(only, refresh) {
    return Promise.all(CONNS.filter(c => !only || c.id === only).map(async c => {
      const run = Symbol();
      USAGE[c.id] = Object.assign(USAGE[c.id] || {}, {loading: true, run, stopped: false, since: Date.now()}); render();
      for (let i = 0; i < 1000; i++) {
        let r;
        try { r = await api('usage', null, Object.assign({id: c.id}, refresh && i === 0 ? {refresh: 1} : {})); }
        catch (e) { r = {error: e.message}; }
        const cur = USAGE[c.id];
        if (!cur || cur.run !== run) return;          // outro cálculo começou entretanto
        USAGE[c.id] = Object.assign(r, {loading: !!r.pending && !cur.stopped, run, since: cur.since, stopped: cur.stopped});
        render();
        if (!r.pending || cur.stopped || !document.body.contains(app)) break;
      }
      USAGE[c.id].loading = false; render();
    }));
  }
  const pctCls = p => p >= 95 ? 'bad' : p >= 85 ? 'warn' : '';
  function usageHtml() {
    if (!CONNS.length) return '';
    return `<div class="s3-usage">${CONNS.map(c => {
      const u = USAGE[c.id] || {loading: true};
      const pct = u.quota ? Math.min(100, Math.round(u.used * 100 / u.quota)) : null;
      const qsrc = {pk: 'quota definida no PK', 'rgw-user': 'quota da conta (Ceph RGW)', 'rgw-bucket': 'soma das quotas dos buckets'}[u.quota_source] || '';
      const bks = (u.buckets || []);
      return `<div class="s3-ucard ${C && C.id === c.id ? 'cur' : ''}">
        <div class="d-flex align-items-center gap-2"><strong class="small text-truncate">${esc(c.name)}</strong>${u.root ? `<span class="s3-meta small">/${esc(u.root)}</span>` : ''}
          <span class="ms-auto s3-meta small text-nowrap">${u.loading ? `<span class="spinner-border spinner-border-sm"></span> ${u.used != null ? 'a contar ficheiros' : 'a calcular'}… ${Math.round((Date.now() - (u.since || Date.now())) / 1000)} s` : u.stopped && u.pending ? 'parado' : ''}</span>
          ${u.loading ? `<button class="btn btn-sm btn-link p-0" data-act="usage-stop" data-id="${c.id}" title="Parar o cálculo (o que já foi contado fica guardado)"><i class="bi bi-stop-circle"></i></button>`
            : `<button class="btn btn-sm btn-link p-0" data-act="usage-refresh" data-id="${c.id}" title="${u.pending ? 'Continuar o cálculo' : 'Recalcular agora'}"><i class="bi bi-${u.pending ? 'play-circle' : 'arrow-clockwise'}"></i></button>`}</div>
        ${u.error ? `<div class="small text-danger">${esc(u.error)}</div>` : u.used == null ? '' : `
          ${u.quota ? `<div class="d-flex align-items-baseline gap-2 mt-1"><span class="fs-5 fw-semibold ${pctCls(pct) === 'bad' ? 'text-danger' : ''}">${fmtB(u.free)}</span><span class="s3-meta small">livres de ${fmtB(u.quota)}</span><span class="ms-auto small">${pct}%</span></div>
            <div class="s3-ubar my-1" title="${esc(qsrc)}"><div class="${pctCls(pct)}" style="width:${pct}%"></div></div>
            <div class="s3-meta small">${fmtB(u.used)} ocupados · ${esc(qsrc)}</div>`
          : `<div class="d-flex align-items-baseline gap-2 mt-1"><span class="fs-5 fw-semibold">${fmtB(u.used)}</span><span class="s3-meta small">ocupados</span></div>
            <div class="s3-meta small">Espaço livre desconhecido: o S3 não indica a quota${c.can_manage ? ' — <a href="#" data-act="conn-edit" data-id="' + c.id + '">define-a na ligação</a>' : ''}.</div>`}
          ${bks.length > 1 || (bks[0] && bks[0].bucket_quota) ? `<div class="mt-1">${bks.map(b => { const bp = b.bucket_quota ? Math.min(100, Math.round(b.bytes * 100 / b.bucket_quota)) : null;
            return `<div class="s3-ub"><a href="#" data-pick="${c.id}" data-bucket="${esc(b.bucket)}">${esc(b.bucket)}</a>
              ${bp !== null ? `<div class="s3-ubar flex-grow-1" style="height:5px" title="quota do bucket ${fmtB(b.bucket_quota)}"><div class="${pctCls(bp)}" style="width:${bp}%"></div></div>` : '<span class="flex-grow-1"></span>'}
              <span class="text-nowrap">${b.pending ? '…' : fmtB(b.bytes) + (b.partial ? '+' : '')}</span>${bp !== null ? `<span class="s3-meta text-nowrap">/ ${fmtB(b.bucket_quota)}</span>` : ''}</div>`; }).join('')}</div>` : ''}
          <div class="s3-meta" style="font-size:.75em">${bks.reduce((a, b) => a + (b.objects || 0), 0).toLocaleString('pt-PT')} objectos${u.pending ? ' · <span class="text-warning-emphasis">contagem incompleta — o servidor não dá estatísticas, por isso o PK soma ficheiro a ficheiro (1000 por pedido)</span>' : ''}${bks[0] && bks[0].computed_at ? ' · calculado ' + esc(bks[0].computed_at.slice(0, 16)) : ''}${bks.some(b => b.source === 'list') ? ' · somado pela listagem' : bks.length ? ' · estatística do servidor' : ''}</div>
          ${bks.filter(b => b.error).map(b => `<div class="small text-danger">${esc(b.bucket)}: ${esc(b.error)}</div>`).join('')}`}
      </div>`; }).join('')}</div>`;
  }
  function head() {
    return `<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div><h4 class="mb-0"><i class="bi bi-bucket"></i> Object Storage (S3)</h4>
          <div class="s3-meta">Ficheiros em buckets S3 (Object Storage on-premises do INESC TEC ou outro compatível). As credenciais ficam cifradas no PK.</div></div>
        <div class="d-flex gap-2 align-items-center">
          ${CONNS.length ? `<select class="form-select form-select-sm" id="s3Conn" style="min-width:220px">${CONNS.map(c => `<option value="${c.id}" ${C && c.id === C.id ? 'selected' : ''}>${esc(c.name)}${c.shared ? '' : ' (privada)'}</option>`).join('')}</select>` : ''}
          ${C && C.can_manage ? `<button class="btn btn-sm btn-outline-secondary" data-act="conn-edit" title="Editar ligação"><i class="bi bi-gear"></i></button>` : ''}
          ${C ? `<button class="btn btn-sm btn-outline-secondary" data-act="conn-test" title="Testar ligação"><i class="bi bi-plug"></i></button>` : ''}
          <button class="btn btn-sm btn-primary" data-act="conn-new"><i class="bi bi-plus-lg"></i> Ligação</button>
        </div></div>`;
  }
  function crumbs() {
    const root = (LIST && LIST.root) || (C.root_prefix || '');
    const parts = PREFIX.slice(root.length).split('/').filter(Boolean);
    let acc = root;
    const items = [`<a href="#" data-go="${esc(root)}"><i class="bi bi-hdd-network"></i> ${esc(BUCKET)}${root ? '/' + esc(root.replace(/\/$/, '')) : ''}</a>`];
    parts.forEach(p => { acc += p + '/'; items.push(`<span class="s3-meta">/</span><a href="#" data-go="${esc(acc)}">${esc(p)}</a>`); });
    return `<div class="s3-crumb">${items.join('')}</div>`;
  }
  function body() {
    const bucketSel = !C.bucket && BUCKETS.length ? `<select class="form-select form-select-sm" id="s3Bucket" style="max-width:260px"><option value="">— escolhe o bucket —</option>${BUCKETS.map(b => `<option ${b === BUCKET ? 'selected' : ''}>${esc(b)}</option>`).join('')}</select>` : '';
    if (LIST && LIST.error) return `<div class="s3-bar">${bucketSel}</div><div class="alert alert-danger">${esc(LIST.error)}</div>`;
    if (!BUCKET) return `<div class="s3-bar">${bucketSel}</div>${BUCKETS.length ? '<div class="s3-meta">Escolhe um bucket.</div>' : '<div class="s3-meta">A obter buckets…</div>'}`;
    const ro = C.readonly;
    return `<div class="s3-bar">${bucketSel}${crumbs()}
        <div class="ms-auto d-flex flex-wrap gap-2">
          <input class="form-control form-control-sm" id="s3Filter" placeholder="Filtrar nesta pasta" style="width:180px">
          <button class="btn btn-sm btn-outline-secondary" data-act="refresh" title="Actualizar"><i class="bi bi-arrow-clockwise"></i></button>
          ${ro ? '<span class="badge bg-secondary align-self-center">só leitura</span>' : `
          <button class="btn btn-sm btn-outline-secondary" data-act="mkdir"><i class="bi bi-folder-plus"></i> Pasta</button>
          <label class="btn btn-sm btn-outline-primary mb-0"><i class="bi bi-upload"></i> Ficheiros<input type="file" multiple hidden id="s3Up"></label>
          <label class="btn btn-sm btn-outline-primary mb-0"><i class="bi bi-folder-symlink"></i> Pasta inteira<input type="file" webkitdirectory hidden id="s3UpDir"></label>`}
        </div></div>
      ${QUEUE.length ? queueHtml() : ''}
      <div class="s3-drop" id="s3Drop">
      ${!LIST ? '<div class="s3-meta p-3">A listar…</div>' : `<table class="table table-sm table-hover s3-table"><thead><tr>
          <th>Nome</th><th class="text-end">Tamanho</th><th>Modificado</th><th></th></tr></thead>
        <tbody id="s3Rows">${rows()}</tbody></table>
        ${LIST.truncated ? '<button class="btn btn-sm btn-outline-secondary" data-act="more">Carregar mais…</button>' : ''}
        <div class="s3-meta">${LIST.folders.length} pasta(s) · ${LIST.files.length} ficheiro(s) · ${fmtB(LIST.files.reduce((a, f) => a + f.size, 0))}${ro ? '' : ' · arrasta ficheiros para aqui para carregar (nunca substitui nem apaga ficheiros)' + (MAXUP && MAXUP < 1e15 ? ' (máx. ' + fmtB(MAXUP) + ' por ficheiro)' : '')}</div>`}
      </div>`;
  }
  function rows() {
    const f = FILTER.toLowerCase(), m = k => !f || baseName(k).toLowerCase().includes(f);
    const root = (LIST.root || '');
    const up = PREFIX !== root ? `<tr class="s3-dir"><td class="s3-name" colspan="4"><a href="#" data-go="${esc(PREFIX.replace(/[^/]+\/$/, ''))}"><i class="bi bi-arrow-90deg-up"></i> ..</a></td></tr>` : '';
    const dirs = LIST.folders.filter(m).map(p => `<tr class="s3-dir">
      <td class="s3-name"><a href="#" data-go="${esc(p)}"><i class="bi bi-folder-fill text-warning"></i> ${esc(baseName(p))}</a></td><td></td><td></td><td></td></tr>`).join('');
    const files = LIST.files.filter(x => m(x.key)).map(x => `<tr>
      <td class="s3-name"><a href="${esc(dlUrl(x.key, PREVIEW.test(x.key)))}" target="_blank" rel="noopener"><i class="bi bi-${icon(x.key)}"></i> ${esc(baseName(x.key))}</a></td>
      <td class="text-end text-nowrap">${fmtB(x.size)}</td><td class="s3-meta text-nowrap">${fmtD(x.modified)}</td>
      <td class="text-end text-nowrap">
        <a class="btn btn-sm btn-link p-0" href="${esc(dlUrl(x.key))}" title="Descarregar"><i class="bi bi-download"></i></a>
        <button class="btn btn-sm btn-link p-0 ms-2" data-act="link" data-key="${esc(x.key)}" title="Link temporário (pré-assinado)"><i class="bi bi-link-45deg"></i></button></td></tr>`).join('');
    return up + dirs + files || `<tr><td colspan="4" class="s3-meta">${FILTER ? 'Nada corresponde ao filtro.' : 'Pasta vazia.'}</td></tr>`;
  }
  function queueHtml() {
    return `<div class="border rounded p-2 mb-2 s3-q small">${QUEUE.map(q => `<div class="d-flex gap-2 align-items-center mb-1">
        <span class="text-truncate" style="max-width:50%">${esc(q.rel)}</span><span class="s3-meta">${fmtB(q.file.size)}</span>
        <div class="progress flex-grow-1"><div class="progress-bar ${q.state === 'erro' ? 'bg-danger' : q.state === 'ok' ? 'bg-success' : ''}" style="width:${q.pct}%"></div></div>
        <span class="${q.state === 'erro' ? 'text-danger' : 's3-meta'}" style="max-width:35%">${esc(q.state === 'erro' ? q.msg : q.state === 'ok' ? '✔' : q.state === 'a enviar' ? q.pct + '%' : q.state)}</span></div>`).join('')}
      ${QUEUE.every(q => q.state === 'ok' || q.state === 'erro') ? '<button class="btn btn-sm btn-link p-0" data-act="q-clear">limpar lista</button>' : ''}</div>`;
  }

  // ── Upload ────────────────────────────────────────────────────
  function enqueue(items) {   // items: [{file, rel}]
    if (!items.length) return;
    const big = items.filter(i => MAXUP && i.file.size > MAXUP);
    if (big.length) alert(`${big.length} ficheiro(s) acima do limite de upload do PK (${fmtB(MAXUP)}) ficam de fora:\n` + big.map(i => i.rel).slice(0, 10).join('\n'));
    const prefix = PREFIX;
    items.filter(i => !big.includes(i)).forEach(i => QUEUE.push(Object.assign(i, {prefix, pct: 0, state: 'em espera'})));
    render(); pump();
  }
  let busy = false;
  async function pump() {
    if (busy) return;
    busy = true;
    for (let q; (q = QUEUE.find(x => x.state === 'em espera'));) {
      q.state = 'a enviar'; render();
      await send(q);
      render();
    }
    busy = false;
    if (LIST && !LIST.error) ls();
  }
  function send(q) {
    return new Promise(res => {
      const fd = new FormData();
      fd.append('id', C.id); fd.append('bucket', BUCKET); fd.append('prefix', q.prefix); fd.append('relpath', q.rel);
      fd.append('file', q.file);
      const x = new XMLHttpRequest();
      x.open('POST', API + '?action=upload'); x.setRequestHeader('X-PK-S3', '1');
      let last = 0;
      x.upload.onprogress = e => { if (e.lengthComputable) { q.pct = Math.round(e.loaded * 100 / e.total); if (Date.now() - last > 300) { last = Date.now(); render(); } } };
      x.onload = () => {
        let j = {}; try { j = JSON.parse(x.responseText); } catch (e) {}
        if (x.status >= 200 && x.status < 300) { q.state = 'ok'; q.pct = 100; }
        else { q.state = 'erro'; q.msg = j.error || 'HTTP ' + x.status; }
        res();
      };
      x.onerror = () => { q.state = 'erro'; q.msg = 'falha de rede'; res(); };
      x.send(fd);
    });
  }
  function bindDrop(d) {
    if (C.readonly) return;
    d.ondragover = e => { e.preventDefault(); d.classList.add('over'); };
    d.ondragleave = e => { if (!d.contains(e.relatedTarget)) d.classList.remove('over'); };
    d.ondrop = async e => {
      e.preventDefault(); d.classList.remove('over');
      const entries = [...(e.dataTransfer.items || [])].map(i => i.webkitGetAsEntry && i.webkitGetAsEntry()).filter(Boolean);
      if (!entries.length) return enqueue([...e.dataTransfer.files].map(f => ({file: f, rel: f.name})));
      const out = [];
      const walk = (en, path) => new Promise(res => {
        if (en.isFile) en.file(f => { out.push({file: f, rel: path + f.name}); res(); }, () => res());
        else { const r = en.createReader(), all = [];
          const read = () => r.readEntries(async b => { if (b.length) { all.push(...b); read(); } else { for (const c of all) await walk(c, path + en.name + '/'); res(); } }, () => res());
          read(); }
      });
      for (const en of entries) await walk(en, '');
      enqueue(out);
    };
  }

  // ── Formulário da ligação ─────────────────────────────────────
  let submit = null;
  function connForm(c) {
    c = c || {region: 'us-east-1', path_style: true, verify_tls: true, shared: true};
    $('#s3ModalTitle').textContent = c.id ? 'Editar ligação' : 'Nova ligação ao Object Storage';
    $('#s3ModalBody').innerHTML = `<div class="row g-2 small">
      <div class="col-sm-6"><label class="form-label mb-0">Nome *</label><input class="form-control" name="name" value="${esc(c.name || '')}" required placeholder="ex: INESC TEC — dados robots"></div>
      <div class="col-sm-6"><label class="form-label mb-0">Endpoint S3 *</label><input class="form-control font-monospace" name="endpoint" value="${esc(c.endpoint || '')}" required placeholder="https://endpoint-do-object-storage">
        <div class="form-text">URL do serviço S3 (fornecido pelo IT), sem o nome do bucket.</div></div>
      <div class="col-sm-4"><label class="form-label mb-0">Região</label><input class="form-control font-monospace" name="region" value="${esc(c.region || '')}" placeholder="us-east-1">
        <div class="form-text">Em armazenamento on-premises costuma ser <code>us-east-1</code> ou a indicada pelo IT.</div></div>
      <div class="col-sm-4"><label class="form-label mb-0">Bucket</label><input class="form-control font-monospace" name="bucket" value="${esc(c.bucket || '')}" placeholder="vazio = listar os buckets">
        <div class="form-text">Preenche se as credenciais só dão acesso a um bucket (não podem listar buckets).</div></div>
      <div class="col-sm-4"><label class="form-label mb-0">Pasta raiz (opcional)</label><input class="form-control font-monospace" name="root_prefix" value="${esc((c.root_prefix || '').replace(/\/$/, ''))}" placeholder="ex: projetos/agrob">
        <div class="form-text">Limita esta ligação a uma pasta do bucket.</div></div>
      <div class="col-sm-4"><label class="form-label mb-0">Quota (opcional)</label><input class="form-control font-monospace" name="quota" value="${c.quota_bytes ? esc(fmtB(c.quota_bytes)) : ''}" placeholder="ex: 2 TB">
        <div class="form-text">Espaço contratado (para mostrar o livre). Vazio = usar a quota do servidor, se ele a indicar (Ceph RGW).</div></div>
      <div class="col-sm-6"><label class="form-label mb-0">Access key *</label><input class="form-control font-monospace" name="access_key" value="${esc(c.access_key || '')}" required autocapitalize="off" spellcheck="false"></div>
      <div class="col-sm-6"><label class="form-label mb-0">Secret key ${c.id ? '<span class="s3-meta">(vazio = mantém)</span>' : '*'}</label><input class="form-control font-monospace" type="password" name="secret_key" ${c.id ? '' : 'required'} autocomplete="new-password">
        <div class="form-text">Fica cifrada no PK e nunca é enviada ao browser.</div></div>
      <div class="col-sm-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="path_style" id="s3Ps" ${c.path_style ? 'checked' : ''}><label class="form-check-label" for="s3Ps">Path-style (<code>endpoint/bucket/…</code>)</label></div>
        <div class="form-text">Ligado na maioria dos sistemas on-premises (Ceph, MinIO, StorageGRID). Desligado = <code>bucket.endpoint</code>.</div></div>
      <div class="col-sm-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="verify_tls" id="s3Tls" ${c.verify_tls ? 'checked' : ''}><label class="form-check-label" for="s3Tls">Verificar o certificado TLS</label></div>
        <div class="form-text">Só desligar se o endpoint usar um certificado interno que o servidor do PK não reconhece.</div></div>
      <div class="col-sm-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="readonly" id="s3Ro" ${c.readonly ? 'checked' : ''}><label class="form-check-label" for="s3Ro">Só leitura no PK (sem upload nem criar pastas)</label></div></div>
      <div class="col-sm-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="shared" id="s3Sh" ${c.shared ? 'checked' : ''}><label class="form-check-label" for="s3Sh">Partilhada com os utilizadores deste menu</label></div></div>
      <div class="col-12"><label class="form-label mb-0">Notas</label><textarea class="form-control" name="notes" rows="2">${esc(c.notes || '')}</textarea></div>
      ${c.id ? '<div class="col-12"><button type="button" class="btn btn-sm btn-outline-danger" data-act="conn-del">Apagar ligação</button> <span class="s3-meta">Os ficheiros no bucket não são tocados.</span></div>' : ''}
    </div>`;
    submit = async f => {
      const r = await api('save', {id: c.id || 0, name: f.name.value, endpoint: f.endpoint.value, region: f.region.value, bucket: f.bucket.value, root_prefix: f.root_prefix.value,
        access_key: f.access_key.value, secret_key: f.secret_key.value, path_style: f.path_style.checked, verify_tls: f.verify_tls.checked, readonly: f.readonly.checked,
        shared: f.shared.checked, notes: f.notes.value, quota: f.quota.value});
      delete USAGE[r.id];
      localStorage.setItem('s3.conn', r.id);
      await load({s3: r.id});
      try { const t = await api('test', null, {id: r.id}); alert(t.msg); } catch (e) { alert('Guardado, mas o teste falhou: ' + e.message); }
    };
    bootstrap.Modal.getOrCreateInstance($('#s3Modal')).show();
  }
  $('#s3Form').addEventListener('submit', async e => {
    e.preventDefault();
    const b = $('#s3ModalOk'); b.disabled = true;
    try { await submit(e.target); bootstrap.Modal.getInstance($('#s3Modal')).hide(); } catch (er) { err(er); } finally { b.disabled = false; }
  });

  // ── Eventos ───────────────────────────────────────────────────
  app.addEventListener('change', e => {
    if (e.target.id === 's3Conn') { const c = CONNS.find(x => x.id === +e.target.value); if (c) choose(c); }
    else if (e.target.id === 's3Bucket') { BUCKET = e.target.value; PREFIX = ''; if (BUCKET) ls(); else { setHash(); render(); } }
    else if (e.target.id === 's3Up' || e.target.id === 's3UpDir') enqueue([...e.target.files].map(f => ({file: f, rel: f.webkitRelativePath || f.name})));
  });
  document.addEventListener('click', async e => {
    const pick = e.target.closest('[data-pick]');
    if (pick && app.contains(pick)) { e.preventDefault(); const c = CONNS.find(x => x.id === +pick.dataset.pick); if (c) choose(c, {b: pick.dataset.bucket}); return; }
    const go = e.target.closest('[data-go]');
    if (go && app.contains(go)) { e.preventDefault(); PREFIX = go.dataset.go; FILTER = ''; return ls(); }
    const b = e.target.closest('[data-act]');
    if (!b || !(app.contains(b) || $('#s3Modal').contains(b))) return;
    try {
      switch (b.dataset.act) {
        case 'conn-new': connForm(); break;
        case 'conn-edit': e.preventDefault(); connForm(b.dataset.id ? CONNS.find(x => x.id === +b.dataset.id) : C); break;
        case 'conn-test': { const t = await api('test', null, {id: C.id}); alert(t.msg); break; }
        case 'conn-del':
          if (!confirm('Apagar esta ligação do PK? Os ficheiros no Object Storage ficam como estão.')) return;
          await api('delete', {id: C.id}); bootstrap.Modal.getInstance($('#s3Modal')).hide(); localStorage.removeItem('s3.conn'); load(); break;
        case 'refresh': ls(); break;
        case 'usage-refresh': { const u = USAGE[+b.dataset.id] || {}; loadUsage(+b.dataset.id, !u.pending); break; }   // parcial → continua; senão recalcula
        case 'usage-stop': { const u = USAGE[+b.dataset.id]; if (u) { u.stopped = true; } b.disabled = true; break; }
        case 'more': ls(true); break;
        case 'q-clear': QUEUE = []; render(); break;
        case 'mkdir': {
          const n = prompt('Nome da nova pasta:');
          if (!n) return;
          await api('mkdir', {id: C.id, bucket: BUCKET, prefix: PREFIX, name: n.trim()}); ls(); break;
        }
        case 'link': {
          const h = prompt('Validade do link (horas, máx. 168):', '24');
          if (!h) return;
          const r = await api('presign', null, {id: C.id, bucket: BUCKET, key: b.dataset.key, expires: Math.round(+h * 3600) || 3600});
          try { await navigator.clipboard.writeText(r.url); alert('Link copiado (válido até ' + r.expires + ').\nSó funciona para quem consegue chegar ao endpoint do Object Storage (pode ser só a rede interna/VPN).'); }
          catch (x) { prompt('Link temporário (válido até ' + r.expires + '):', r.url); }
          break;
        }
      }
    } catch (er) { err(er); }
  });

  const st = Object.fromEntries(new URLSearchParams(location.hash.slice(1)));
  load(st.s3 ? st : null);
})();
</script>
