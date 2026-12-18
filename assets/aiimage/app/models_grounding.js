// AI Image → Grounding DINO: diálogos partilhados (Models e Annotation Studio): manifesto, desempenho por servidor (+ medição) e detecção em lote.
// Toda a computação corre nos servidores GPU (Model Runtime / Job Manager); aqui só há pedidos à API gd_*. Tudo o que o modelo produz são propostas por validar.
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  const ms = v => v == null ? '—' : v >= 1000 ? (v / 1000).toFixed(2) + ' s' : Math.round(v) + ' ms';
  const mb = v => v == null ? '—' : v >= 1024 ? (v / 1024).toFixed(1) + ' GB' : Math.round(v) + ' MB';
  const sleep = t => new Promise(r => setTimeout(r, t));

  async function manifest() {
    const base = window.AIIMG_CFG?.base || 'assets/aiimage/app/';
    const r = await fetch(base + '../packages/pkgrounding/models/grounding-dino-tiny.json?_=' + Date.now(), {credentials: 'same-origin'});
    if (!r.ok) throw new Error('Não foi possível ler o manifesto de exemplo (' + r.status + ')');
    return r.json();
  }

  async function metrics() {
    const body = A.modal('Grounding DINO — latência e recursos por servidor', '<div class="ai-meta">A carregar…</div>', 'xl');
    let r;
    try { r = await A.api('gd_metrics'); } catch (e) { body.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    const t = o => o && o.p50 != null ? `${ms(o.p50)} <span class="ai-meta">p95 ${ms(o.p95)}</span>` : '—';
    body.innerHTML = `<p class="small ai-meta">Tempo medido no agente (total) e ponta a ponta (inclui a fila e o heartbeat, ~5 s de granularidade). «Arranque a frio» = pedidos que tiveram de carregar o modelo. A VRAM é sempre por GPU de cada servidor.</p>
      <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr class="ai-meta"><th>Servidor</th><th>Modelo</th><th>Tipo</th><th>N</th><th>Total (agente)</th><th>Ponta a ponta</th><th>Frio</th><th>VRAM pico</th><th>Agora</th></tr></thead><tbody>
      ${r.metrics.map(m => `<tr><td>${esc(m.server)}<div class="ai-meta">${esc((m.gpu_names || []).filter(Boolean).join(', '))}</div></td><td>${esc(m.model_id)} ${esc(m.version)}</td><td><span class="badge bg-${m.kind === 'bench' ? 'info text-dark' : 'secondary'}">${m.kind}</span></td>
        <td>${m.n}${m.failed ? ` <span class="text-danger">(${m.failed} falhas)</span>` : ''}</td><td>${t(m.total_ms)}</td><td>${t(m.e2e_ms)}</td><td>${m.cold_starts}${m.cold_e2e_ms ? ` <span class="ai-meta">${ms(m.cold_e2e_ms)}</span>` : ''}</td><td>${mb(m.peak_vram_mb)}</td>
        <td>${m.now ? `${esc(m.now.state)}<div class="ai-meta">${mb(m.now.vram_mb)}${m.now.load_s ? ' · carga ' + m.now.load_s + ' s' : ''}</div>` : '—'}</td></tr>`).join('') || '<tr><td colspan="9" class="ai-meta">Ainda não há execuções do Grounding DINO.</td></tr>'}
      </tbody></table></div>`;
  }

  async function bench(c) {   // c = {version_id, sha256, class_id, text}
    const mm = await A.api('gd_models', null, {});
    const body = A.modal('Grounding DINO — medir servidores', '', 'lg');
    if (!mm.servers.length) { body.innerHTML = '<div class="alert alert-warning">Nenhum servidor GPU com o Model Runtime pode correr o Grounding DINO.</div>'; return; }
    body.innerHTML = `<p class="small ai-meta">Repete o mesmo pedido («${esc(c.text)}») sobre a imagem aberta, um servidor de cada vez. O 1.º pedido pode incluir o carregamento do modelo (arranque a frio).</p>
      ${mm.servers.map(s => `<label class="d-block"><input type="checkbox" class="bs" value="${s.id}" checked> ${esc(s.name)} <span class="ai-meta">${Object.values(s.models).map(m => m.state).join(', ') || 'modelo não instalado'}</span></label>`).join('')}
      <label class="mt-2">Pedidos por servidor <input type="number" id="bn" class="form-control form-control-sm d-inline-block" style="width:80px" value="6" min="2" max="30"></label>
      <div class="mt-2"><button class="btn btn-primary" id="bgo">Medir</button></div><pre id="blog" class="small mt-2 mb-0" style="max-height:260px;overflow:auto"></pre>`;
    const log = t => { const p = body.querySelector('#blog'); p.textContent += t + '\n'; p.scrollTop = 1e9; };
    body.querySelector('#bgo').onclick = async ev => {
      ev.target.disabled = true;
      const n = Math.max(2, Math.min(30, +body.querySelector('#bn').value || 6));
      for (const cb of body.querySelectorAll('.bs:checked')) {
        const sid = +cb.value, name = mm.servers.find(s => s.id === sid).name;
        log(`== ${name}`);
        for (let i = 0; i < n; i++) {
          try {
            const r = await A.api('gd_detect', {version_id: c.version_id, sha256: c.sha256, server_id: sid, prompts: [{text: c.text, class_id: c.class_id}], bench: true});
            let p;
            for (let k = 0; k < 400; k++) { await sleep(700); p = await A.api('gd_poll', null, {run_id: r.run_id}); if (p.status !== 'queued') break; }
            if (p.status !== 'done') { log(`  #${i + 1}: ${p.status} ${p.error || ''}`); break; }
            log(`  #${i + 1}: ${ms(p.timing.total_ms)} · ponta a ponta ${ms(p.timing.e2e_ms)}${p.timing.cold_start ? ' · ARRANQUE A FRIO' : ''} · VRAM ${mb(p.timing.vram_mb)} · ${p.annotations.length} caixas`);
          } catch (e) { log('  erro: ' + e.message); break; }
        }
      }
      log('Concluído: vê o resumo em Models → Grounding DINO → Desempenho.');
      ev.target.disabled = false;
    };
  }

  async function batch(ctx) {   // ctx = {version_id, dataset_id, classes: [{id,name}], prompts?: [{text,class_id}]}
    const body = A.modal('Grounding DINO — detecção em lote', '<div class="ai-meta">A carregar…</div>', 'xl');
    let mm, bl;
    try { [mm, bl] = [await A.api('gd_models', null, {}), await A.api('gd_batches')]; } catch (e) { body.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`; return; }
    const mine = bl.batches.filter(b => b.version_id === ctx.version_id);
    const rows = (ctx.prompts && ctx.prompts.length ? ctx.prompts : [{text: '', class_id: ctx.classes[0]?.id}]).map(p => ({...p}));
    const draw = () => {
      body.innerHTML = `<div class="alert alert-info small">Corre num servidor GPU como trabalho do Job Manager (milhares de imagens, com retoma). As caixas ficam em <code>ai-derived</code> e só entram no dataset quando as importas;
          entram sempre como <b>propostas automáticas por validar</b> (nunca se validam sozinhas).</div>
        <div class="row g-2"><div class="col-md-6"><label class="small">Modelo</label><select id="bm" class="form-select form-select-sm">${mm.models.map(m => `<option value="${esc(m.model_id)}|${esc(m.version)}">${esc(m.name)} ${esc(m.version)}</option>`).join('')}</select>
          <label class="small mt-2">Servidor (vazio = o escalonador escolhe)</label><select id="bs" class="form-select form-select-sm"><option value="">automático</option>${mm.servers.map(s => `<option value="${s.id}">${esc(s.name)}</option>`).join('')}</select>
          <label class="small mt-2">Frases a localizar (uma classe por frase)</label>
          ${rows.map((r, i) => `<div class="input-group input-group-sm mb-1"><input class="form-control bt" data-i="${i}" maxlength="100" placeholder="ex.: cacho de uvas" value="${esc(r.text)}">
            <select class="form-select bc" data-i="${i}" style="max-width:40%">${ctx.classes.map(c => `<option value="${c.id}" ${c.id === r.class_id ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select>
            <button class="btn btn-outline-secondary" data-rm="${i}" ${rows.length < 2 ? 'disabled' : ''}>×</button></div>`).join('')}
          <button class="btn btn-sm btn-link p-0" id="badd">+ frase</button>
          <label class="form-check mt-2"><input type="checkbox" id="bu" class="form-check-input" checked> só imagens sem anotações</label>
          <div class="d-flex gap-2 mt-2"><label class="small">Limiar das caixas <input id="bth" type="number" min="0.05" max="0.95" step="0.05" value="0.35" class="form-control form-control-sm" style="width:80px"></label>
            <label class="small">Limiar do texto <input id="btt" type="number" min="0.05" max="0.95" step="0.05" value="0.25" class="form-control form-control-sm" style="width:80px"></label></div>
          <div class="mt-2"><button class="btn btn-primary" id="bgo" ${mm.models.length ? '' : 'disabled'}>Criar lote</button> <span id="bmsg" class="small"></span></div></div>
        <div class="col-md-6"><h6>Lotes deste dataset</h6><table class="table table-sm"><tbody>${mine.map(b => `<tr><td>${esc(b.name)}<div class="ai-meta">${esc(b.model)} · ${esc(b.created_at)} · ${esc(b.by || '')}</div></td>
          <td><span class="badge bg-${b.status === 'ready' ? 'success' : b.status === 'failed' ? 'danger' : 'secondary'}">${b.status}</span>${b.error ? `<div class="small text-danger">${esc(b.error)}</div>` : ''}</td>
          <td class="small">${b.summary ? `${b.summary.images} imagens, ${b.summary.proposals} caixas${b.summary.failed ? ', ' + b.summary.failed + ' falhas' : ''}` : ''}${b.imported ? `<div>importadas: ${b.imported.saved}${b.imported.skipped ? ', ' + b.imported.skipped + ' imagens sem novas caixas' : ''}</div>` : ''}</td>
          <td class="text-end">${b.status === 'ready' ? `<button class="btn btn-sm btn-outline-primary" data-imp="${b.uuid}">Importar propostas</button>` : ''}</td></tr>`).join('') || '<tr><td class="ai-meta">Ainda não há lotes.</td></tr>'}</tbody></table><div id="bimp" class="small"></div></div></div>`;
      const sync = () => { body.querySelectorAll('.bt').forEach(i => rows[+i.dataset.i].text = i.value); body.querySelectorAll('.bc').forEach(i => rows[+i.dataset.i].class_id = +i.value); };
      body.querySelector('#badd').onclick = () => { sync(); rows.push({text: '', class_id: ctx.classes[0]?.id}); draw(); };
      body.querySelectorAll('[data-rm]').forEach(b => b.onclick = () => { sync(); rows.splice(+b.dataset.rm, 1); draw(); });
      body.querySelector('#bgo').onclick = async () => {
        sync();
        const [mid, ver] = body.querySelector('#bm').value.split('|'), prompts = rows.filter(r => r.text.trim()).map(r => ({text: r.text.trim(), class_id: r.class_id}));
        if (!prompts.length) { body.querySelector('#bmsg').innerHTML = '<span class="text-danger">Indica pelo menos uma frase.</span>'; return; }
        try {
          const r = await A.api('gd_batch_create', {version_id: ctx.version_id, model_id: mid, model_version: ver, server_id: +body.querySelector('#bs').value || null, only_unannotated: body.querySelector('#bu').checked,
            box_threshold: +body.querySelector('#bth').value, text_threshold: +body.querySelector('#btt').value, prompts});
          body.querySelector('#bmsg').innerHTML = `<span class="text-success">Lote criado (${r.images} imagens).</span>${r.warning ? ' ' + esc(r.warning) : ''}`;
          bl = await A.api('gd_batches'); mine.splice(0, mine.length, ...bl.batches.filter(b => b.version_id === ctx.version_id)); setTimeout(draw, 800);
        } catch (e) { body.querySelector('#bmsg').innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; }
      };
      body.querySelectorAll('[data-imp]').forEach(b => b.onclick = async () => {
        const bt = mine.find(x => x.uuid === b.dataset.imp), out = body.querySelector('#bimp');
        b.disabled = true;
        for (const sh of bt.summary.shards) {
          if ((bt.imported?.shards || []).includes(sh)) continue;
          try { const r = await A.api('gd_batch_import', {uuid: bt.uuid, shard: sh}); bt.imported = r.imported; out.textContent = `fragmento ${sh}: ${r.imported.saved} propostas importadas…`; }
          catch (e) { out.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; b.disabled = false; return; }
        }
        out.innerHTML = '<span class="text-success">Importação concluída.</span>'; setTimeout(draw, 800);
      });
    };
    draw();
  }

  window.AIIMG_GD = {manifest, metrics, bench, batch};
})();
