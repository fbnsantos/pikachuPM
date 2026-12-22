// AI Image → biblioteca do fluxo de anotação e revisão (window.AIIMG_WF), partilhada por Tasks & Review, Datasets, Data Explorer e
// Annotation Studio (carregada a pedido com `await AIIMG.wf()`). Só desenha e chama a API wf_* (api/aiimage_workflow.php):
// todas as regras (estados, permissões, dupla verificação, propostas, publicação) são verificadas no servidor.
//   WF.STATES · WF.badge(state) · WF.prio(p) · WF.bar(counts)        peças visuais
//   WF.metrics(el, {dataset_id|version_id})                           progresso e qualidade de um dataset
//   WF.createTask({version_id, body, count, name?, done?})            criar tarefa a partir de uma selecção (Data Explorer)
//   WF.compare({version_id, sha256, onChange})                        humanas vs automáticas; aceitar/rejeitar propostas
//   WF.comments({version_id, sha256, annotation_id?, onChange})       conversa por imagem/anotação
//   WF.provenance({version_id, sha256, classes?})                     quem criou, corrigiu e validou cada anotação
//   WF.readiness(el, version_id)                                      prontidão para publicar (Datasets)
//   WF.studioBar(host, opts)                                          barra de estado no Annotation Studio
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  if (window.AIIMG_WF) return;
  const STATES = {
    unlabelled: ['por anotar', '#adb5bd', 'secondary'], in_progress: ['em curso', '#0d6efd', 'primary'], proposed: ['propostas por decidir', '#ffc107', 'warning text-dark'],
    review: ['em revisão', '#0dcaf0', 'info text-dark'], approved: ['aprovada', '#198754', 'success'], rejected: ['devolvida', '#dc3545', 'danger']};
  const ORDER = ['unlabelled', 'in_progress', 'proposed', 'review', 'approved', 'rejected'];
  const PRIO = ['baixa', 'normal', 'alta', 'urgente'], PCLS = ['secondary', 'light text-dark border', 'warning text-dark', 'danger'];
  const ORIG = {human: 'humana', model: 'modelo', import: 'importada'};
  const TYPES = {classification: 'classificação', bbox: 'caixa', obbox: 'caixa orientada', polygon: 'polígono', mask: 'máscara', semantic: 'semântica', keypoints: 'pontos-chave', attributes: 'atributos', relation: 'relação', count: 'contagem'};

  const badge = s => { const [t, , c] = STATES[s] || [s, '', 'secondary']; return `<span class="badge bg-${c}">${esc(t)}</span>`; };
  const prio = p => `<span class="badge bg-${PCLS[p] || PCLS[1]}">${esc(PRIO[p] ?? p)}</span>`;
  const pct = v => v == null ? '—' : v + '%';
  function css() {
    if (document.getElementById('aiWfCss')) return;
    const s = document.createElement('style');
    s.id = 'aiWfCss';
    s.textContent = `.ai-wf-bar{display:flex;height:10px;border-radius:5px;overflow:hidden;background:#e9ecef}.ai-wf-bar span{display:block;height:100%}
      .ai-wf-leg{display:flex;flex-wrap:wrap;gap:4px 12px;font-size:.78rem;margin-top:4px}.ai-wf-leg i{display:inline-block;width:9px;height:9px;border-radius:50%;margin-right:4px}
      .ai-wf-tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px}.ai-wf-tile{border:1px solid #dee2e6;border-radius:8px;padding:8px 10px;background:#fff}
      .ai-wf-tile b{display:block;font-size:1.35rem;line-height:1.2}.ai-wf-tile small{color:#6c757d}
      .ai-wf-cmp{display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap}.ai-wf-cmp .stage{flex:1 1 360px;min-width:300px;background:#111;border-radius:6px;overflow:hidden}
      .ai-wf-cmp .stage svg{display:block;width:100%;height:auto}.ai-wf-cmp .side{flex:1 1 360px;min-width:300px;font-size:.82rem;max-height:70vh;overflow:auto}
      .ai-wf-row{display:flex;gap:6px;align-items:center;padding:3px 4px;border-bottom:1px solid #eee;border-radius:3px}.ai-wf-row:hover,.ai-wf-row.hl{background:#fff3cd}
      .ai-wf-row .grow{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
      .ai-wf-sw{display:inline-block;width:10px;height:10px;border-radius:2px;flex:none}
      .ai-wf-studio{display:flex;flex-wrap:wrap;gap:6px 10px;align-items:center;font-size:.8rem;border:1px solid #dee2e6;border-radius:6px;padding:4px 8px;margin-bottom:6px;background:#f8fbff}
      .ai-wf-cm{border-left:3px solid #0d6efd;padding:3px 8px;margin:6px 0;background:#f8f9fa;border-radius:0 4px 4px 0}.ai-wf-cm.done{border-left-color:#adb5bd;opacity:.7}`;
    document.head.appendChild(s);
  }
  function bar(counts, opt) {
    const total = ORDER.reduce((n, k) => n + (counts?.[k] || 0), 0);
    const seg = ORDER.map(k => (counts?.[k] || 0) ? `<span style="width:${100 * counts[k] / total}%;background:${STATES[k][1]}" title="${esc(STATES[k][0])}: ${counts[k]}"></span>` : '').join('');
    const leg = opt?.legend ? `<div class="ai-wf-leg">${ORDER.map(k => `<span><i style="background:${STATES[k][1]}"></i>${esc(STATES[k][0])} <b>${counts?.[k] || 0}</b></span>`).join('')}</div>` : '';
    return `<div class="ai-wf-bar" role="img" aria-label="progresso">${seg}</div>${leg}`;
  }
  const clsName = (classes, id) => (classes && classes[id]) || (id == null ? '—' : '#' + id);
  const fail = (box, e) => { box.className = 'small text-danger'; box.textContent = e.message || String(e); };

  // ── indicadores de progresso e qualidade ──
  async function metrics(el, q) {
    css();
    el.innerHTML = '<div class="ai-meta">A calcular os indicadores…</div>';
    let m;
    try { m = await A.api('wf_metrics', null, q); } catch (e) { el.innerHTML = `<div class="text-danger small">${esc(e.message)}</div>`; return null; }
    const Q = m.quality, P = m.progress, an = m.annotations, pr = Q.proposals;
    const tile = (v, l, extra) => `<div class="ai-wf-tile"><b>${v}</b><small>${l}</small>${extra ? `<div class="small">${extra}</div>` : ''}</div>`;
    el.innerHTML = `
      <div class="ai-wf-tiles mb-2">
        ${tile(m.images ?? '—', 'imagens na versão', m.images ? `${pct(P.tasked_pct)} em tarefas` : '')}
        ${tile(pct(P.approved_pct), 'aprovadas', `${m.states.approved} de ${m.tasked} em tarefas`)}
        ${tile(m.states.review, 'à espera de revisão', pct(P.review_pct) + ' das tarefas')}
        ${tile(m.tasks.open, 'tarefas abertas', `${m.tasks.closed} fechada(s)${m.tasks.overdue ? ` · <span class="text-danger">${m.tasks.overdue} atrasada(s)</span>` : ''}`)}
        ${tile(m.unassigned, 'sem atribuição', 'imagens por aprovar')}
        ${tile(pct(Q.first_pass_pct), 'aprovadas à primeira', `${Q.returned_images} devolvida(s) em ${Q.decided_images} decididas`)}
        ${tile(Q.review_turnaround_s == null ? '—' : A.dur(Q.review_turnaround_s), 'tempo médio de revisão', `${Q.reviews} revisão(ões)`)}
        ${tile(pct(pr.accept_pct), 'propostas aceites', `${pr.accepted} validadas · ${pr.corrected} corrigidas · ${pr.rejected} rejeitadas · ${pr.pending} por decidir`)}
        ${tile(pct(an.validated_pct), 'anotações validadas', `${an.validated} validadas · ${an.pending} por rever`)}
      </div>
      <div class="mb-1 small fw-semibold">Estado das imagens em tarefas abertas</div>${bar(m.states, {legend: true})}
      ${m.users.length ? `<div class="mt-3 small fw-semibold">Por pessoa</div><div class="table-responsive"><table class="table table-sm align-middle small mb-0">
        <thead><tr><th>Pessoa</th><th class="text-end">atribuídas</th><th class="text-end">submetidas</th><th class="text-end">aprovadas</th><th class="text-end">devolvidas</th><th class="text-end">à 1.ª</th>
        <th class="text-end">anotações</th><th class="text-end">validadas</th><th class="text-end">decisões de revisão</th></tr></thead><tbody>
        ${m.users.map(u => `<tr><td>${esc(u.name)}</td><td class="text-end">${u.assigned}</td><td class="text-end">${u.submitted}</td><td class="text-end">${u.approved}</td><td class="text-end">${u.returned}</td>
          <td class="text-end">${pct(u.first_pass_pct)}</td><td class="text-end">${u.annotations}</td><td class="text-end">${pct(u.validated_pct)}</td><td class="text-end">${u.decisions}</td></tr>`).join('')}</tbody></table></div>` : ''}`;
    return m;
  }

  // ── criar tarefa (a partir de uma selecção do Data Explorer, ou do módulo Tasks) ──
  async function createTask(o) {
    css();
    let who;
    try { who = await A.api('wf_assignees', null, {version_id: o.version_id}); } catch (e) { alert(e.message); return; }
    const ann = who.users.filter(u => u.annotate), rev = who.users.filter(u => u.review);
    const mb = A.modal(`Criar tarefa de anotação — ${o.count ?? '?'} imagem(ns)`, `
      <label class="form-label small mb-0">Nome</label><input class="form-control form-control-sm mb-2" id="wfN" maxlength="120" value="${esc(o.name || '')}" placeholder="ex.: Anotar voo norte">
      <label class="form-label small mb-0">Descrição / instruções</label><textarea class="form-control form-control-sm mb-2" id="wfD" rows="2" maxlength="1000"></textarea>
      <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small mb-0">Prioridade</label><select class="form-select form-select-sm" id="wfP">${PRIO.map((p, i) => `<option value="${i}"${i === 1 ? ' selected' : ''}>${p}</option>`).join('')}</select></div>
        <div class="col-6"><label class="form-label small mb-0">Prazo</label><input type="date" class="form-control form-control-sm" id="wfDue"></div></div>
      <div class="small fw-semibold">Distribuir por (as imagens repartem-se igualmente)</div>
      <div class="border rounded p-2 mb-2" style="max-height:140px;overflow:auto">${ann.map(u => `<label class="d-block small"><input type="checkbox" class="form-check-input me-1" data-u="${u.id}"${u.id === who.me ? ' checked' : ''}>${esc(u.name)} <span class="ai-meta">${esc(u.role)}</span></label>`).join('') || '<span class="ai-meta">Sem anotadores no projecto.</span>'}</div>
      <div class="ai-meta mb-2">Sem ninguém marcado, as imagens ficam por atribuir (quem anotar uma imagem fica com ela).</div>
      <label class="form-label small mb-0">Revisor</label><select class="form-select form-select-sm mb-2" id="wfR"><option value="">qualquer pessoa com permissão de rever</option>${rev.map(u => `<option value="${u.id}">${esc(u.name)}</option>`).join('')}</select>
      <label class="form-check small"><input type="checkbox" class="form-check-input" id="wfF"> dupla verificação: ninguém aprova as imagens que lhe foram atribuídas</label>
      <div class="d-flex gap-2 mt-3"><button class="btn btn-primary btn-sm" id="wfGo"><i class="bi bi-kanban"></i> Criar tarefa</button><span class="small" id="wfMsg"></span></div>`);
    mb.querySelector('#wfGo').onclick = async ev => {
      const m = mb.querySelector('#wfMsg'), b = ev.currentTarget;
      b.disabled = true;
      try {
        const r = await A.api('wf_task_create', Object.assign({version_id: o.version_id}, o.body || {}, {
          name: mb.querySelector('#wfN').value.trim(), description: mb.querySelector('#wfD').value.trim(), priority: +mb.querySelector('#wfP').value,
          due_date: mb.querySelector('#wfDue').value || null, assignees: [...mb.querySelectorAll('[data-u]:checked')].map(x => +x.dataset.u),
          reviewer_id: mb.querySelector('#wfR').value ? +mb.querySelector('#wfR').value : null, four_eyes: mb.querySelector('#wfF').checked}));
        A.closeModal();
        if (o.done) o.done(r);
      } catch (e) { b.disabled = false; fail(m, e); }
    };
  }

  // ── humanas vs automáticas ──
  async function compare(o) {
    css();
    const mb = A.modal('Anotações humanas e automáticas', '<div class="ai-meta">A comparar…</div>', 'xl');
    let busy = false;
    async function load() {
      let r;
      try { r = await A.api('wf_compare', null, {version_id: o.version_id, sha256: o.sha256}); } catch (e) { mb.innerHTML = `<div class="text-danger">${esc(e.message)}</div>`; return; }
      draw(r);
    }
    function draw(r) {
      const W = r.image.width || 1000, H = r.image.height || 750, v = r.image.v || {};
      const url = v.preview?.status === 'ready' ? v.preview.url : v.thumb?.status === 'ready' ? v.thumb.url : null;
      const S = r.summary, cn = id => clsName(r.classes, id);
      const sw = (c, dash) => `<span class="ai-wf-sw" style="background:${dash ? 'transparent;border:2px dashed ' + c : c}"></span>`;
      const box = (a, color, dash, key) => a.box ? `<rect data-k="${esc(key)}" x="${a.box[0]}" y="${a.box[1]}" width="${a.box[2] - a.box[0]}" height="${a.box[3] - a.box[1]}" fill="none" stroke="${color}" stroke-width="2.5" vector-effect="non-scaling-stroke"${dash ? ' stroke-dasharray="8 5"' : ''}/>` : '';
      const label = a => `${esc(cn(a.class_id))}${a.confidence != null ? ` <span class="ai-meta">${Math.round(a.confidence * 100)}%</span>` : ''}`;
      const canDecide = r.caps.includes('annotate');
      const act = a => canDecide && a.status === 'pending' && a.origin !== 'human' ? `<button class="btn btn-sm btn-outline-success py-0 px-1" data-d="accept" data-id="${esc(a.id)}" data-rev="${a.revision}" title="${r.caps.includes('review') ? 'Validar a proposta' : 'Adoptar como anotação tua (o revisor valida depois)'}"><i class="bi bi-check2"></i></button>
        <button class="btn btn-sm btn-outline-danger py-0 px-1" data-d="reject" data-id="${esc(a.id)}" data-rev="${a.revision}" title="Rejeitar a proposta"><i class="bi bi-x-lg"></i></button>` : '';
      const rowA = (a, k, extra) => `<div class="ai-wf-row" data-hl="${esc(k)}">${sw('#fd7e14', true)}<span class="grow">${label(a)} <span class="ai-meta">${esc(TYPES[a.type] || a.type)} · ${esc(a.model || ORIG[a.origin] || a.origin)}${a.status !== 'pending' ? ' · ' + (a.status === 'validated' ? 'validada' : 'rejeitada') : ''}</span>${extra || ''}</span>${act(a)}</div>`;
      const rowH = (a, k, extra) => `<div class="ai-wf-row" data-hl="${esc(k)}">${sw('#198754')}<span class="grow">${label(a)} <span class="ai-meta">${esc(TYPES[a.type] || a.type)} · ${esc(a.author || 'humana')}${a.status === 'validated' ? ' · validada' : ''}</span>${extra || ''}</span></div>`;
      const shapes = [];
      r.pairs.forEach((p, i) => { shapes.push(box(p.human, '#198754', false, 'p' + i), box(p.auto, '#fd7e14', true, 'p' + i)); });
      r.corrected.forEach((p, i) => { shapes.push(box(p.auto, '#6c757d', true, 'c' + i), box(p.human, '#0d6efd', false, 'c' + i)); });
      r.only_human.forEach((a, i) => shapes.push(box(a, '#198754', false, 'h' + i)));
      r.only_auto.forEach((a, i) => shapes.push(box(a, '#fd7e14', true, 'a' + i)));
      mb.innerHTML = `<div class="ai-wf-cmp"><div class="stage"><svg viewBox="0 0 ${W} ${H}" preserveAspectRatio="xMidYMid meet">
          ${url ? `<image href="${esc(url)}" x="0" y="0" width="${W}" height="${H}" preserveAspectRatio="none"/>` : `<rect width="${W}" height="${H}" fill="#2b2b2b"/>`}${shapes.join('')}</svg></div>
        <div class="side">
          <div class="mb-2"><span class="badge bg-success">${S.agree} coincidem</span> <span class="badge bg-warning text-dark">${S.class_conflict} com outra classe</span>
            <span class="badge bg-primary">${S.corrected} corrigidas</span> <span class="badge bg-secondary">${S.only_auto} só automáticas</span> <span class="badge bg-light text-dark border">${S.only_human} só humanas</span>
            <span class="ai-meta ms-1">IoU ≥ ${r.iou}</span></div>
          <div class="mb-2"><span class="ai-meta">${sw('#198754')} humana &nbsp; ${sw('#fd7e14', true)} automática &nbsp; ${sw('#0d6efd')} humana corrigida (a proposta original a tracejado cinza)</span></div>
          ${canDecide && S.only_auto + S.class_conflict + S.agree > 0 ? `<div class="border rounded p-2 mb-2"><div class="fw-semibold mb-1">Em lote (todas as propostas por decidir desta imagem)</div>
            <div class="d-flex flex-wrap gap-2 align-items-center"><label class="small mb-0">confiança ≥ <input type="number" class="form-control form-control-sm d-inline-block" style="width:70px" id="wfConf" min="0" max="1" step="0.05" value="0.5"></label>
              <button class="btn btn-sm btn-success" data-b="accept"><i class="bi bi-check2-all"></i> Aceitar</button>
              <button class="btn btn-sm btn-outline-danger" data-b="reject"><i class="bi bi-x-lg"></i> Rejeitar</button>
              <button class="btn btn-sm btn-outline-danger" data-b="reject_low" title="Rejeita as propostas com confiança abaixo do valor"><i class="bi bi-x-lg"></i> Rejeitar abaixo</button></div>
            <div class="ai-meta mt-1">${r.caps.includes('review') ? 'Aceitar valida as propostas.' : 'Aceitar adopta-as como anotações tuas; o revisor valida depois.'} Nada é aceite sem esta decisão.</div></div>` : ''}
          ${r.pairs.length ? `<div class="fw-semibold mt-2">Pares (humana ↔ automática)</div>${r.pairs.map((p, i) => `<div data-hl="p${i}" class="ai-wf-row"><span class="grow">${sw('#198754')} ${label(p.human)} ↔ ${sw('#fd7e14', true)} ${label(p.auto)}
            <span class="ai-meta">IoU ${p.iou}${p.same_class ? '' : ' · <b class="text-warning">classes diferentes</b>'}</span></span>${act(p.auto)}</div>`).join('')}` : ''}
          ${r.corrected.length ? `<div class="fw-semibold mt-2">Propostas corrigidas por pessoas</div>${r.corrected.map((p, i) => `<div data-hl="c${i}" class="ai-wf-row"><span class="grow">${sw('#0d6efd')} ${label(p.human)} <span class="ai-meta">de ${esc(cn(p.auto.class_id))}${p.auto.model ? ' (' + esc(p.auto.model) + ')' : ''} · IoU ${p.iou ?? '—'}${p.class_changed ? ' · classe alterada' : ''} · ${esc(p.human.author || '')}</span></span></div>`).join('')}` : ''}
          ${r.only_auto.length ? `<div class="fw-semibold mt-2">Só automáticas (sem equivalente humano)</div>${r.only_auto.map((a, i) => rowA(a, 'a' + i)).join('')}` : ''}
          ${r.only_human.length ? `<div class="fw-semibold mt-2">Só humanas (o modelo não as encontrou)</div>${r.only_human.map((a, i) => rowH(a, 'h' + i)).join('')}` : ''}
          ${r.rejected_auto.length ? `<div class="fw-semibold mt-2">Propostas rejeitadas</div>${r.rejected_auto.map(a => `<div class="ai-wf-row" style="opacity:.6">${sw('#adb5bd', true)} <span class="grow">${label(a)} <span class="ai-meta">${esc(a.model || '')}</span></span></div>`).join('')}` : ''}
          ${!r.pairs.length && !r.corrected.length && !r.only_auto.length && !r.only_human.length && !r.rejected_auto.length ? '<div class="ai-meta">Esta imagem não tem anotações.</div>' : ''}
          <div class="small mt-2" id="wfCMsg"></div></div></div>`;
    }
    mb.onmouseover = ev => {
      const k = ev.target.closest('[data-hl]')?.dataset.hl;
      mb.querySelectorAll('.hl').forEach(x => x.classList.remove('hl'));
      mb.querySelectorAll('rect[data-k]').forEach(x => { x.setAttribute('stroke-width', k && x.dataset.k === k ? '6' : '2.5'); });
      if (k) ev.target.closest('[data-hl]').classList.add('hl');
    };
    mb.onclick = async ev => {
      const t = ev.target.closest('[data-d],[data-b]');
      if (!t || busy) return;
      const msg = mb.querySelector('#wfCMsg');
      let body;
      if (t.dataset.d) body = {version_id: o.version_id, decision: t.dataset.d, items: [{sha256: o.sha256, id: t.dataset.id, revision: +t.dataset.rev}]};
      else {
        const c = +mb.querySelector('#wfConf').value;
        body = {version_id: o.version_id, shas: [o.sha256], decision: t.dataset.b === 'accept' ? 'accept' : 'reject',
                filter: t.dataset.b === 'reject_low' ? {max_confidence: c} : t.dataset.b === 'accept' ? {min_confidence: c} : {}};
        if (!confirm(`${t.dataset.b === 'accept' ? 'Aceitar' : 'Rejeitar'} ${t.dataset.b === 'reject_low' ? `as propostas com confiança abaixo de ${c}` : t.dataset.b === 'accept' ? `as propostas com confiança ≥ ${c}` : 'TODAS as propostas por decidir'} desta imagem?`)) return;
      }
      busy = true;
      try { const r = await A.api('wf_proposals', body); msg.className = 'small text-success'; msg.textContent = `${r.decided} proposta(s) ${body.decision === 'accept' ? (r.mode === 'review' ? 'validada(s)' : 'adoptada(s)') : 'rejeitada(s)'}.`; if (o.onChange) o.onChange(r); await load(); }
      catch (e) { fail(msg, e); }
      busy = false;
    };
    await load();
  }

  // ── comentários ──
  async function comments(o) {
    css();
    const mb = A.modal('Comentários' + (o.annotation_id ? ' — anotação ' + o.annotation_id : ''), '<div class="ai-meta">A carregar…</div>');
    const q = {version_id: o.version_id, sha256: o.sha256};
    if (o.annotation_id) q.annotation_id = o.annotation_id;
    async function load() {
      let r;
      try { r = await A.api('wf_comments', null, q); } catch (e) { mb.innerHTML = `<div class="text-danger">${esc(e.message)}</div>`; return; }
      mb.innerHTML = `${r.comments.length ? r.comments.map(c => `<div class="ai-wf-cm${c.resolved ? ' done' : ''}"><div class="small"><b>${esc(c.by)}</b> <span class="ai-meta">${esc(c.at)}${c.annotation_id && !o.annotation_id ? ' · anotação ' + esc(c.annotation_id) : ''}</span>
          <button class="btn btn-sm btn-link p-0 ms-2" data-res="${c.id}" data-v="${c.resolved ? 0 : 1}">${c.resolved ? 'reabrir' : 'resolver'}</button></div>
          <div style="white-space:pre-wrap">${esc(c.body)}</div>${c.resolved ? `<div class="ai-meta">resolvido por ${esc(c.resolved_by)} ${esc(c.resolved_at || '')}</div>` : ''}</div>`).join('') : '<div class="ai-meta mb-2">Ainda sem comentários.</div>'}
        ${r.can_comment ? `<textarea class="form-control form-control-sm mt-2" id="wfCt" rows="2" maxlength="2000" placeholder="Escreve um comentário…"></textarea>
          <div class="d-flex gap-2 mt-2"><button class="btn btn-primary btn-sm" id="wfCs"><i class="bi bi-send"></i> Comentar</button><span class="small" id="wfCm"></span></div>` : ''}`;
    }
    mb.onclick = async ev => {
      const res = ev.target.closest('[data-res]'), send = ev.target.closest('#wfCs');
      try {
        if (res) await A.api('wf_comment_resolve', {id: +res.dataset.res, resolved: res.dataset.v === '1'});
        else if (send) { const t = mb.querySelector('#wfCt').value.trim(); if (!t) return; send.disabled = true; await A.api('wf_comment', Object.assign({}, q, {body: t})); }
        else return;
        await load();
        if (o.onChange) o.onChange();
      } catch (e) { const m = mb.querySelector('#wfCm'); if (m) fail(m, e); else alert(e.message); }
    };
    await load();
  }

  // ── quem criou, corrigiu e validou ──
  async function provenance(o) {
    css();
    const mb = A.modal('Origem das anotações', '<div class="ai-meta">A carregar…</div>', 'xl');
    let r;
    try { r = await A.api('wf_provenance', null, {version_id: o.version_id, sha256: o.sha256}); } catch (e) { mb.innerHTML = `<div class="text-danger">${esc(e.message)}</div>`; return; }
    const who = c => c ? `<b>${esc(c.by || '—')}</b> <span class="ai-meta">${esc(c.at || '')}</span>` : '<span class="ai-meta">—</span>';
    mb.innerHTML = r.annotations.length ? `<div class="table-responsive"><table class="table table-sm align-middle small"><thead><tr><th>Anotação</th><th>Criada por</th><th>Corrigida por</th><th>Validada / rejeitada por</th><th>Estado</th></tr></thead><tbody>
      ${r.annotations.map(a => `<tr><td>${esc(clsName(o.classes, a.class_id))} <span class="ai-meta">${esc(TYPES[a.type] || a.type)} · ${esc(a.id)} · rev ${a.revision}</span></td>
        <td>${who(a.created)}<div class="ai-meta">${esc(ORIG[a.created?.origin] || a.created?.origin || '')}${a.created?.model ? ' · ' + esc(a.created.model) + (a.created.model_version ? ' ' + esc(a.created.model_version) : '') : ''}${a.created?.confidence != null ? ' · ' + Math.round(a.created.confidence * 100) + '%' : ''}</div></td>
        <td>${a.corrected.length ? a.corrected.map(c => `<div>${who(c)} <span class="ai-meta">${esc(c.what)}</span></div>`).join('') : '<span class="ai-meta">ninguém</span>'}</td>
        <td>${a.validated ? `${who(a.validated)}${a.validated.note ? `<div class="ai-meta">${esc(a.validated.note)}</div>` : ''}` : a.rejected ? `<span class="text-danger">rejeitada</span> ${who(a.rejected)}` : '<span class="ai-meta">por rever</span>'}</td>
        <td>${a.status === 'validated' ? '<span class="badge bg-success">validada</span>' : a.status === 'rejected' ? '<span class="badge bg-danger">rejeitada</span>' : '<span class="badge bg-light text-dark border">por rever</span>'}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="ai-meta">Esta imagem não tem anotações.</div>';
  }

  // ── prontidão para publicar (Datasets) ──
  async function readiness(el, versionId) {
    css();
    let r;
    try { r = await A.api('wf_publish_check', null, {version_id: versionId}); } catch (e) { el.innerHTML = `<div class="text-danger small">${esc(e.message)}</div>`; return null; }
    const li = (cls, x) => `<li class="text-${cls}">${esc(x.msg)}</li>`;
    el.innerHTML = `<div class="small fw-semibold mb-1"><i class="bi bi-clipboard-check"></i> Revisão antes de publicar</div>
      ${r.tasked ? bar(r.states, {legend: true}) : ''}
      ${r.blockers.length ? `<ul class="small mb-1 mt-2">${r.blockers.map(x => li('danger', x)).join('')}</ul>` : ''}
      ${r.warnings.length ? `<ul class="small mb-1 mt-1">${r.warnings.map(x => li('warning', x)).join('')}</ul>` : ''}
      ${r.ready && !r.warnings.length ? '<div class="small text-success mt-1"><i class="bi bi-check-circle"></i> Tudo aprovado.</div>' : ''}`;
    return r;
  }

  // ── barra do Annotation Studio ──
  // opts: {version_id, sha256, workflow, classes?, before(): Promise, reload(): redesenha a imagem, next(): vai para a seguinte, changed(workflow)}
  function studioBar(host, o) {
    css();
    const w = o.workflow;
    const cm = w?.comments || {total: 0, open: 0};
    const f = w?.facts;
    const link = `<a href="#/tasks?task=${w?.task?.id}" class="fw-semibold">${esc(w?.task?.name || '')}</a>`;
    host.innerHTML = `<div class="ai-wf-studio">
      ${w?.task ? `<span><i class="bi bi-kanban"></i> ${link}</span> ${badge(w.state)}
        <span class="ai-meta">${w.assignee ? 'anotador <b>' + esc(w.assignee.name) + '</b>' : 'sem atribuição'}${w.reviewer ? ' · revisor <b>' + esc(w.reviewer.name) + '</b>' : ''}</span> ${prio(w.priority)}
        ${w.task.due_date ? `<span class="ai-meta">prazo ${esc(w.task.due_date)}</span>` : ''}
        ${f ? `<span class="ai-meta">${f.human} por rever · ${f.validated} validadas${f.proposals ? ` · <b class="text-warning">${f.proposals} proposta(s)</b>` : ''}</span>` : ''}`
        : '<span class="ai-meta"><i class="bi bi-kanban"></i> Esta imagem não está em nenhuma tarefa aberta.</span>'}
      <span class="ms-auto d-flex flex-wrap gap-1">
        ${w?.can?.submit ? '<button class="btn btn-sm btn-primary py-0" data-w="submit" title="Entregar esta imagem para revisão"><i class="bi bi-send-check"></i> Submeter</button>' : (w?.task && w.submit_block && ['unlabelled', 'in_progress', 'proposed', 'rejected'].includes(w.state) ? `<span class="ai-meta" title="${esc(w.submit_block)}"><i class="bi bi-info-circle"></i> ${esc(w.submit_block)}</span>` : '')}
        ${w?.can?.decide ? '<button class="btn btn-sm btn-success py-0" data-w="approve"><i class="bi bi-check2-circle"></i> Aprovar</button><button class="btn btn-sm btn-outline-danger py-0" data-w="reject"><i class="bi bi-arrow-return-left"></i> Devolver</button>' : ''}
        ${w?.can?.reopen ? '<button class="btn btn-sm btn-outline-secondary py-0" data-w="reopen">Reabrir</button>' : ''}
        <button class="btn btn-sm btn-outline-secondary py-0" data-w="compare" title="Comparar humanas e automáticas; aceitar ou rejeitar propostas"><i class="bi bi-intersect"></i> Propostas${f?.proposals ? ` (${f.proposals})` : ''}</button>
        <button class="btn btn-sm btn-outline-secondary py-0" data-w="comments"><i class="bi bi-chat-left-text"></i> ${cm.total}${cm.open ? ` <span class="badge bg-warning text-dark">${cm.open}</span>` : ''}</button>
        <button class="btn btn-sm btn-outline-secondary py-0" data-w="prov" title="Quem criou, corrigiu e validou cada anotação"><i class="bi bi-person-check"></i></button></span>
      ${w?.why?.length ? `<details class="w-100" open data-why><summary class="ai-meta"><i class="bi bi-arrow-repeat"></i> Porque foi escolhida (Active Learning): suspeitas a confirmar</summary><ul class="mb-0 ps-3">${w.why.map(r => `<li>${esc(r.text)}</li>`).join('')}</ul></details>` : ''}
      ${o.errors?.errors?.length ? `<details class="w-100" data-errors><summary class="ai-meta"><i class="bi bi-graph-up"></i> Onde o modelo «${esc(o.errors.name)}» e as anotações discordam (${o.errors.errors.length}): o erro pode ser de um ou de outro</summary><ul class="mb-0 ps-3">${o.errors.errors.map(r => `<li>${esc(r.text)}</li>`).join('')}</ul><a class="small" href="#/experiments?ref=${esc(o.errors.ref)}">ver a experiência</a></details>` : ''}</div>`;
    host.onclick = async ev => {
      const b = ev.target.closest('[data-w]');
      if (!b || b.disabled) return;
      const k = b.dataset.w, base = {version_id: o.version_id, sha256: o.sha256};
      const refresh = async () => { const r = await A.api('wf_image', null, base); if (o.changed) o.changed(r.workflow); else studioBar(host, Object.assign({}, o, {workflow: r.workflow})); };
      try {
        if (k === 'compare') return compare({version_id: o.version_id, sha256: o.sha256, onChange: async () => { await (o.before ? o.before() : null); if (o.reload) o.reload(); }});
        if (k === 'comments') return comments(Object.assign({}, base, {onChange: refresh}));
        if (k === 'prov') return provenance(Object.assign({}, base, {classes: o.classes}));
        b.disabled = true;
        if (o.before) await o.before();   // grava o que está pendente antes de mudar de estado
        const tid = w.task.id, one = {task_id: tid, shas: [o.sha256]};
        if (k === 'submit') { const r = await A.api('wf_submit', one); if (r.blocked.length) throw new Error(r.blocked[0].reason); if (o.next) o.next(); else await refresh(); }
        else if (k === 'approve') {
          let r = await A.api('wf_decide', Object.assign({decision: 'approve'}, one));
          if (r.blocked.length && /proposta/.test(r.blocked[0].reason) && confirm(r.blocked[0].reason + '.\n\nRejeitar essas propostas e aprovar a imagem?')) r = await A.api('wf_decide', Object.assign({decision: 'approve', reject_proposals: true}, one));
          if (r.blocked.length) throw new Error(r.blocked[0].reason);
          if (o.next) o.next(); else await refresh();
        } else if (k === 'reject') {
          const note = prompt('O que deve o anotador corrigir? (obrigatório)');
          if (!note) { b.disabled = false; return; }
          const r = await A.api('wf_decide', Object.assign({decision: 'reject', note}, one));
          if (r.blocked.length) throw new Error(r.blocked[0].reason);
          if (o.next) o.next(); else await refresh();
        } else if (k === 'reopen') { const r = await A.api('wf_decide', Object.assign({decision: 'reopen'}, one)); if (r.blocked.length) throw new Error(r.blocked[0].reason); await refresh(); }
      } catch (e) { alert(e.message); try { await refresh(); } catch (e2) {} }
    };
  }

  window.AIIMG_WF = {STATES, ORDER, PRIO, badge, prio, bar, pct, css, metrics, createTask, compare, comments, provenance, readiness, studioBar};
})();
