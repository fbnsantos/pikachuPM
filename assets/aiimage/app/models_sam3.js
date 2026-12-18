// AI Image → SAM 3: diálogos partilhados (Models e Annotation Studio): manifesto, desempenho por servidor (+ medição), política explícita de validação
// automática e segmentação em lote. Toda a computação corre nos servidores GPU (Model Runtime / Job Manager); aqui só há pedidos à API sam_*.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  const ms = v => v == null ? '—' : v >= 1000 ? (v / 1000).toFixed(2) + ' s' : Math.round(v) + ' ms';
  const mb = v => v == null ? '—' : v >= 1024 ? (v / 1024).toFixed(1) + ' GB' : Math.round(v) + ' MB';
  const sleep = t => new Promise(r => setTimeout(r, t));

  async function manifest() {
    const base = window.AIIMG_CFG?.base || 'assets/aiimage/app/';
    const r = await fetch(base + '../packages/pksam3/models/sam3.json?_=' + Date.now(), {credentials: 'same-origin'});
    if (!r.ok) throw new Error('Não foi possível ler o manifesto de exemplo (' + r.status + ')');
    return r.json();
  }

  // ── desempenho ──
  async function metrics() {
    const body = A.modal('SAM 3 — latência e recursos por servidor', '<div class="ai-meta">A carregar…</div>', 'xl');
    let r;
    try { r = await A.api('sam_metrics'); } catch (e) { body.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    const t = (o) => o && o.p50 != null ? `${ms(o.p50)} <span class="ai-meta">p95 ${ms(o.p95)}</span>` : '—';
    body.innerHTML = `<p class="small ai-meta">Tempos medidos no agente (embedding da imagem, prompt, total) e ponta a ponta (inclui a fila e o heartbeat do agente, ~5 s de granularidade). «Arranque a frio» = pedidos que tiveram de carregar o modelo.
        Medições <b>bench</b> repetem o mesmo pedido (Annotation Studio → SAM 3 → Medir). A VRAM é sempre por GPU de cada servidor.</p>
      <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr class="ai-meta"><th>Servidor</th><th>Modelo</th><th>Tipo</th><th>N</th><th>Total (agente)</th><th>Embedding</th><th>Prompt</th><th>Ponta a ponta</th>
        <th>Cache</th><th>Frio</th><th>VRAM pico</th><th>Agora</th></tr></thead><tbody>
      ${r.metrics.map(m => `<tr><td>${esc(m.server)}<div class="ai-meta">${esc((m.gpu_names || []).filter(Boolean).join(', '))}</div></td><td>${esc(m.model_id)} ${esc(m.version)}</td><td><span class="badge bg-${m.kind === 'bench' ? 'info text-dark' : 'secondary'}">${m.kind}</span></td>
        <td>${m.n}${m.failed ? ` <span class="text-danger">(${m.failed} falhas)</span>` : ''}</td><td>${t(m.total_ms)}</td><td>${t(m.embed_ms)}</td><td>${t(m.prompt_ms)}</td><td>${t(m.e2e_ms)}</td>
        <td>${m.cache_hit_rate == null ? '—' : Math.round(m.cache_hit_rate * 100) + '%'}</td><td>${m.cold_starts}${m.cold_e2e_ms ? ` <span class="ai-meta">${ms(m.cold_e2e_ms)}</span>` : ''}</td><td>${mb(m.peak_vram_mb)}</td>
        <td>${m.now ? `${esc(m.now.state)}<div class="ai-meta">${mb(m.now.vram_mb)}${m.now.load_s ? ' · carga ' + m.now.load_s + ' s' : ''}</div>` : '—'}</td></tr>`).join('') || '<tr><td colspan="12" class="ai-meta">Ainda não há execuções do SAM 3.</td></tr>'}
      </tbody></table></div>`;
  }

  // Medição: repete o mesmo pedido N vezes em cada servidor escolhido (sequencial, para não distorcer a latência)
  async function bench(c) {   // c = {version_id, sha256, class_id, text?}
    const [mm, body] = [await A.api('sam_models', null, {}), A.modal('SAM 3 — medir servidores', '', 'lg')];
    if (!mm.servers.length) { body.innerHTML = '<div class="alert alert-warning">Nenhum servidor GPU com o Model Runtime pode correr o SAM 3.</div>'; return; }
    body.innerHTML = `<p class="small ai-meta">Repete o mesmo pedido (${c.text ? 'texto «' + esc(c.text) + '»' : 'caixa central'}) sobre a imagem aberta, um servidor de cada vez. O 1.º pedido pode incluir o carregamento do modelo (arranque a frio); os seguintes medem a cache de embeddings (mesma imagem) e o cálculo.</p>
      ${mm.servers.map(s => `<label class="d-block"><input type="checkbox" class="bs" value="${s.id}" checked> ${esc(s.name)} <span class="ai-meta">${Object.values(s.models).map(m => m.state).join(', ') || 'modelo não instalado'}</span></label>`).join('')}
      <label class="mt-2">Pedidos por servidor <input type="number" id="bn" class="form-control form-control-sm d-inline-block" style="width:80px" value="6" min="2" max="30"></label>
      <div class="mt-2"><button class="btn btn-primary" id="bgo">Medir</button></div><pre id="blog" class="small mt-2 mb-0" style="max-height:260px;overflow:auto"></pre>`;
    const log = t => { const p = body.querySelector('#blog'); p.textContent += t + '\n'; p.scrollTop = 1e9; };
    body.querySelector('#bgo').onclick = async ev => {
      ev.target.disabled = true;
      const n = Math.max(2, Math.min(30, +body.querySelector('#bn').value || 6));
      for (const cb of body.querySelectorAll('.bs:checked')) {
        const sid = +cb.value, name = mm.servers.find(s => s.id === sid).name, tms = [];
        log(`== ${name}`);
        for (let i = 0; i < n; i++) {
          try {
            const prompt = c.text ? {kind: 'text', text: c.text, class_id: c.class_id} : {kind: 'box', class_id: c.class_id, boxes: [{box: c.box || [0, 0, 64, 64], label: 1}]};
            const r = await A.api('sam_segment', {version_id: c.version_id, sha256: c.sha256, server_id: sid, prompts: [prompt], session: 'bench' + Date.now().toString(36), bench: true});
            let p;
            for (let k = 0; k < 400; k++) { await sleep(700); p = await A.api('sam_poll', null, {run_id: r.run_id}); if (p.status !== 'queued') break; }
            if (p.status !== 'done') { log(`  #${i + 1}: ${p.status} ${p.error || ''}`); break; }
            tms.push(p.timing.e2e_ms);
            log(`  #${i + 1}: ${ms(p.timing.total_ms)} (embedding ${ms(p.timing.embed_ms)}, prompt ${ms(p.timing.prompt_ms)}) · ponta a ponta ${ms(p.timing.e2e_ms)}${p.timing.cold_start ? ' · ARRANQUE A FRIO' : ''}${p.timing.cache_hit ? '' : ' · embedding novo'} · VRAM ${mb(p.timing.vram_mb)}`);
          } catch (e) { log('  erro: ' + e.message); break; }
        }
      }
      log('Concluído: vê o resumo em Models → SAM 3 → Desempenho.');
      ev.target.disabled = false;
    };
  }

  // ── política explícita ──
  async function policy(datasetId, onDone) {
    const body = A.modal('SAM 3 — política de validação', '<div class="ai-meta">A carregar…</div>');
    let r;
    try { r = await A.api('sam_policy_get', null, {dataset_id: datasetId}); } catch (e) { body.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    const p = r.policy || {auto_validate: false, min_conf: 0.9, class_ids: null, note: ''}, cl = Object.entries(r.classes || {});
    body.innerHTML = `<div class="alert alert-info small">Por omissão, tudo o que o SAM 3 propõe fica como <b>proposta por validar</b>: só uma pessoa a valida. Esta política é uma <b>decisão explícita e registada</b> de quem tem a capacidade
        «rever» neste projecto: as propostas com confiança suficiente passam a validadas no momento em que se gravam, em nome de quem define a política (e só enquanto essa pessoa puder rever). O histórico mantém o modelo, a confiança e a nota da política.</div>
      ${p.approver ? `<div class="small ai-meta mb-2">Política actual definida por <b>${esc(p.approver)}</b> em ${esc(p.updated_at)}.</div>` : ''}
      <fieldset ${r.can_set ? '' : 'disabled'}><label class="form-check"><input type="checkbox" id="pa" class="form-check-input" ${p.auto_validate ? 'checked' : ''}> Validar automaticamente propostas do SAM 3</label>
      <label class="mt-2">Confiança mínima <input type="number" id="pm" step="0.01" min="0.5" max="1" class="form-control form-control-sm d-inline-block" style="width:90px" value="${p.min_conf}"></label>
      <div class="mt-2 small">Só nestas classes (vazio = todas):</div>${cl.map(([id, n]) => `<label class="me-3"><input type="checkbox" class="pc" value="${id}" ${(p.class_ids || []).includes(+id) ? 'checked' : ''}> ${esc(n)}</label>`).join('') || '<span class="ai-meta">sem classes</span>'}
      <input id="pn" class="form-control form-control-sm mt-2" maxlength="300" placeholder="Nota (porquê, validada contra que critério…)" value="${esc(p.note || '')}">
      <div class="mt-3"><button class="btn btn-primary" id="ps">Guardar política</button> <span id="pm2" class="small"></span></div></fieldset>
      ${r.can_set ? '' : '<div class="ai-meta">Só quem tem a capacidade «rever» pode alterar a política.</div>'}`;
    const s = body.querySelector('#ps');
    if (s) s.onclick = async () => {
      try {
        await A.api('sam_policy_set', {dataset_id: datasetId, auto_validate: body.querySelector('#pa').checked, min_conf: +body.querySelector('#pm').value,
          class_ids: [...body.querySelectorAll('.pc:checked')].map(x => +x.value), note: body.querySelector('#pn').value});
        body.querySelector('#pm2').innerHTML = '<span class="text-success">Guardada.</span>'; if (onDone) onDone();
      } catch (e) { body.querySelector('#pm2').innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; }
    };
  }

  // ── lote ──
  async function batch(ctx) {   // ctx = {version_id, dataset_id, classes: [{id,name}]}
    const body = A.modal('SAM 3 — segmentação em lote', '<div class="ai-meta">A carregar…</div>', 'xl');
    let mm, bl;
    try { [mm, bl] = [await A.api('sam_models', null, {dataset_id: ctx.dataset_id}), await A.api('sam_batches')]; } catch (e) { body.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    const mine = bl.batches.filter(b => b.version_id === ctx.version_id);
    const draw = () => {
      body.innerHTML = `<div class="alert alert-info small">Corre num servidor GPU como trabalho do Job Manager (milhares de imagens, com retoma). As propostas ficam em <code>ai-derived</code> e só entram no dataset quando as importas;
          entram como <b>propostas por validar</b>${mm.policy?.auto_validate ? ` (a política deste dataset valida as de confiança ≥ ${mm.policy.min_conf})` : ''}.</div>
        <div class="row g-2"><div class="col-md-5"><label class="small">Modelo</label><select id="bm" class="form-select form-select-sm">${mm.models.map(m => `<option value="${esc(m.model_id)}|${esc(m.version)}">${esc(m.name)} ${esc(m.version)}</option>`).join('')}</select>
          <label class="small mt-2">Servidor (vazio = o escalonador escolhe)</label><select id="bs" class="form-select form-select-sm"><option value="">automático</option>${mm.servers.map(s => `<option value="${s.id}">${esc(s.name)}</option>`).join('')}</select>
          <label class="small mt-2">Classe</label><select id="bc" class="form-select form-select-sm">${ctx.classes.map(c => `<option value="${c.id}">${esc(c.name)}</option>`).join('')}</select>
          <label class="small mt-2">Texto (conceito, ex.: «cacho de uvas»)</label><input id="bt" class="form-control form-control-sm" maxlength="200">
          <label class="form-check mt-2"><input type="checkbox" id="bu" class="form-check-input" checked> só imagens sem anotações</label>
          <label class="small mt-2">Limiar de confiança <input id="bth" type="number" min="0" max="1" step="0.05" value="0.5" class="form-control form-control-sm d-inline-block" style="width:80px"></label>
          <div class="mt-2"><button class="btn btn-primary" id="bgo" ${mm.models.length ? '' : 'disabled'}>Criar lote</button> <span id="bmsg" class="small"></span></div></div>
        <div class="col-md-7"><h6>Lotes deste dataset</h6><table class="table table-sm"><tbody>${mine.map(b => `<tr><td>${esc(b.name)}<div class="ai-meta">${esc(b.model)} · ${esc(b.created_at)} · ${esc(b.by || '')}</div></td>
          <td><span class="badge bg-${b.status === 'ready' ? 'success' : b.status === 'failed' ? 'danger' : 'secondary'}">${b.status}</span>${b.error ? `<div class="small text-danger">${esc(b.error)}</div>` : ''}</td>
          <td class="small">${b.summary ? `${b.summary.images} imagens, ${b.summary.proposals} propostas${b.summary.failed ? ', ' + b.summary.failed + ' falhas' : ''}` : ''}${b.imported ? `<div>importadas: ${b.imported.saved}${b.imported.auto_validated ? ' (' + b.imported.auto_validated + ' validadas pela política)' : ''}, ${b.imported.shards.length}/${b.summary?.shards?.length || '?'} fragmentos</div>` : ''}</td>
          <td class="text-end">${b.status === 'ready' ? `<button class="btn btn-sm btn-outline-primary" data-imp="${b.uuid}">Importar propostas</button>` : ''}</td></tr>`).join('') || '<tr><td class="ai-meta">Ainda não há lotes.</td></tr>'}</tbody></table><div id="bimp" class="small"></div></div></div>`;
      body.querySelector('#bgo').onclick = async () => {
        const [mid, ver] = body.querySelector('#bm').value.split('|'), txt = body.querySelector('#bt').value.trim();
        if (!txt) { body.querySelector('#bmsg').innerHTML = '<span class="text-danger">Indica o texto do conceito.</span>'; return; }
        try {
          const r = await A.api('sam_batch_create', {version_id: ctx.version_id, model_id: mid, model_version: ver, server_id: +body.querySelector('#bs').value || null, only_unannotated: body.querySelector('#bu').checked,
            threshold: +body.querySelector('#bth').value, prompts: [{kind: 'text', text: txt, class_id: +body.querySelector('#bc').value}]});
          body.querySelector('#bmsg').innerHTML = `<span class="text-success">Lote criado (${r.images} imagens).</span>${r.warning ? ' ' + esc(r.warning) : ''}`;
          bl = await A.api('sam_batches'); mine.splice(0, mine.length, ...bl.batches.filter(b => b.version_id === ctx.version_id)); setTimeout(draw, 800);
        } catch (e) { body.querySelector('#bmsg').innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; }
      };
      body.querySelectorAll('[data-imp]').forEach(b => b.onclick = async () => {
        const bt = mine.find(x => x.uuid === b.dataset.imp), out = body.querySelector('#bimp');
        b.disabled = true;
        for (const sh of bt.summary.shards) {
          if ((bt.imported?.shards || []).includes(sh)) continue;
          try { const r = await A.api('sam_batch_import', {uuid: bt.uuid, shard: sh}); bt.imported = r.imported; out.textContent = `fragmento ${sh}: ${r.imported.saved} propostas importadas…`; }
          catch (e) { out.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; b.disabled = false; return; }
        }
        out.innerHTML = '<span class="text-success">Importação concluída.</span>'; setTimeout(draw, 800);
      });
    };
    draw();
  }

  window.AIIMG_SAM3 = {manifest, metrics, bench, policy, batch};
})();
