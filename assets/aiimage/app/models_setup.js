// AI Image → Models → «Enviar pesos e activar» (api/aiimage_setup.php): escolhe os ficheiros e os servidores, aceita a licença, e o PK faz o resto —
// SHA-256 no browser → envio para o MinIO (só o que falta) → pacote e receitas → manifesto aprovado → instalação em cada servidor → modelo disponível.
// Só o envio precisa da página aberta; a partir daí o PK continua a cada contacto do agente.
//   AIIMG_MS.dialog({manifest, title, servers, sel, onDone(msg)})       pesos do computador
//   AIIMG_MS.dialog({model_id, version, title, license, servers, …})    versão já registada: só activar
//   AIIMG_MS.cards(setups, isAdmin) → HTML do andamento
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  const fmtB = b => b >= 1073741824 ? (b / 1073741824).toFixed(2) + ' GB' : b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
  let sending = false;
  window.addEventListener('beforeunload', e => { if (sending) { e.preventDefault(); e.returnValue = ''; } });

  // Ficheiros escolhidos → {use, skip, errors}. Só o formato Hugging Face (o que os adaptadores carregam por omissão).
  // names: os ficheiros do manifesto; quando não há config.json (pklibre, pkh2detr, EfficientDet-Lite) são exactamente esses, porque cada um tem a sua licença.
  // Uma pasta inteira (pkgenimg): o nome de cada ficheiro passa a ser o caminho dentro dela, como no manifesto (transformer/config.json).
  function fromFolder(files) {
    return files.map(f => { const p = (f.webkitRelativePath || '').split('/').slice(1).join('/'); if (p && p !== f.name) Object.defineProperty(f, 'name', {value: p, configurable: true}); return f; });
  }
  function pick(files, pkg, names) {
    if (names && names.length && pkg !== 'pkyolo' && !names.includes('config.json')) {
      const use = names.map(n => files.find(f => f.name === n && f.size)).filter(Boolean), miss = names.filter(n => !use.some(f => f.name === n));
      return {use, skip: files.filter(f => !use.includes(f)), errors: miss.length ? ['Falta ' + (miss.length > 4 ? miss.slice(0, 3).join(', ') + ` e mais ${miss.length - 3}` : miss.join(' e ')) + (pkg === 'pkgenimg' ? '. Escolhe a pasta do modelo tal como vem do Hugging Face' : ' (com este nome exacto)')] : []};
    }
    if (pkg === 'pkyolo') {   // um só ficheiro .pt da Ultralytics
      const pt = files.filter(f => /^[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}\.pt$/.test(f.name) && f.size);
      return {use: pt.slice(0, 1), skip: files.filter(f => !pt.includes(f)), errors: pt.length === 1 ? [] : [pt.length ? 'Escolhe um só ficheiro .pt' : 'Falta o ficheiro de pesos .pt']};
    }
    const has = re => files.some(f => re.test(f.name)), errors = [], skip = [], use = [];
    const st = has(/\.safetensors$/);
    for (const f of files) {
      if (!/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,100}$/.test(f.name) || /^(readme|license|notice)/i.test(f.name) || /\.(md|png|jpe?g|gif|zip|gz|tar|h5|msgpack|onnx)$/i.test(f.name) || (st && /\.(bin|pt|pth)$/i.test(f.name)) || !f.size) skip.push(f);
      else use.push(f);
    }
    const dup = use.find((f, i) => use.findIndex(g => g.name === f.name) !== i);
    if (dup) errors.push('Há dois ficheiros com o nome ' + dup.name);
    if (!has(/^config\.json$/)) errors.push('Falta config.json');
    if (!st && !has(/^pytorch_model.*\.bin$/)) errors.push(has(/\.(pt|pth)$/i) ? 'O checkpoint .pt/.pth original não serve aqui: descarrega do Hugging Face a versão com model.safetensors' : 'Falta o ficheiro de pesos (model.safetensors)');
    const shards = files.map(f => /-(\d{5})-of-(\d{5})\.safetensors$/.exec(f.name)).filter(Boolean);
    if (shards.length && shards.length < +shards[0][2]) errors.push(`Os pesos estão divididos em ${+shards[0][2]} partes e só escolheste ${shards.length}`);
    if (shards.length && !has(/^model\.safetensors\.index\.json$/)) errors.push('Falta model.safetensors.index.json');
    if (!has(/^(pre)?processor_config\.json$/)) errors.push('Falta preprocessor_config.json');
    if (!['pkdino', 'pkrtdetr'].includes(pkg) && !has(/^(tokenizer\.json|vocab\.(txt|json))$/)) errors.push('Falta o tokenizer (tokenizer.json ou vocab.txt)');
    return {use, skip, errors};
  }

  // O config.json diz que modelo é: apanha aqui um modelo parecido mas incompatível, antes de enviar gigabytes (o PK volta a verificar)
  const TYPES = {pkdino: /^dinov3_vit$/, pksam3: /^sam3/, pkgrounding: /^(mm-)?grounding-dino$/, pkrtdetr: /^(rt_detr|lw_detr)/};
  async function checkType(files, man) {
    const re = TYPES[man.entry.package], f = files.find(x => x.name === 'config.json');
    if (!re || !f || f.size > 1048576) return null;
    let t;
    try { t = JSON.parse(await f.text()).model_type; } catch (e) { return 'O config.json não é um JSON válido'; }
    if (typeof t !== 'string' || re.test(t)) return null;
    return `Estes ficheiros são de outro tipo de modelo («${t}»)${t === 'chmv2' ? ', que mede a altura de copas a partir do DINOv3' : ''} e não funcionam aqui. Descarrega-os de ${man.source.url || 'a página do modelo certo'}`;
  }

  function dialog(o) {
    const man = o.manifest, names = man ? man.weights.map(w => w.name) : [], lic = man ? man.license : o.license || {}, pkg = man && man.entry.package;
    const srv = (o.servers || []).filter(s => s.can_manage), first = srv.find(s => s.id === o.sel && s.supported) || srv.find(s => s.supported) || srv[0];
    const gpu = s => ((s.modelrt || {}).gpus || []).length ? '' : ' <span class="text-warning-emphasis">(sem GPU reportada)</span>';
    const mb = A.modal('Activar ' + o.title, `
      ${man ? `<div class="mb-3"><label class="form-label fw-semibold" for="msFiles">1. Ficheiros do modelo</label>
        <input type="file" class="form-control form-control-sm" id="msFiles" multiple ${pkg === 'pkgenimg' ? 'webkitdirectory' : ''}>
        <div class="ai-meta mt-1">${pkg === 'pkyolo' ? 'Escolhe o ficheiro <code>.pt</code> de detecção da Ultralytics.' : pkg === 'pkgenimg' ? `Escolhe a pasta do modelo, tal como vem do Hugging Face (com <code>transformer</code>, <code>text_encoder</code>, <code>vae</code>…). ${esc(man.description)} São ${man.id.startsWith('qwen') ? 'cerca de 58 GB' : 'cerca de 16 GB'}: usa uma ligação por cabo e deixa a página aberta.` : !names.includes('config.json') ? `Escolhe ${names.map(n => `<code>${esc(n)}</code>`).join(' e ')}. ${esc(man.description || '')}` : `Escolhe todos os ficheiros da pasta do modelo (formato Hugging Face): ${['pkdino', 'pkrtdetr'].includes(pkg) ? '<code>config.json</code>, <code>preprocessor_config.json</code> e <code>model.safetensors</code>' : '<code>config.json</code>, <code>model.safetensors</code>, <code>preprocessor_config.json</code> e os do tokenizer'}.`}
          ${/^https:\/\//.test(man.source.url || '') ? `Obtém-nos em <a href="${esc(man.source.url)}" target="_blank" rel="noopener noreferrer">${esc(man.source.url.replace('https://', ''))}</a>.` : ''}</div>
        <div id="msPick" class="small mt-1"></div></div>` : ''}
      <div class="mb-3"><div class="fw-semibold small">${man ? '2. ' : ''}Servidores onde fica disponível</div>
        ${srv.map(s => `<div class="form-check small"><input class="form-check-input" type="checkbox" data-srv="${s.id}" id="msS${s.id}" ${s === first ? 'checked' : ''}><label class="form-check-label" for="msS${s.id}">${esc(s.name)}${gpu(s)}${s.supported ? '' : ' <span class="text-danger">agente por actualizar: fica à espera</span>'}</label></div>`).join('') || '<div class="text-danger small">Ainda não há servidores emparelhados.</div>'}
        <div class="form-check small mt-2"><input class="form-check-input" type="checkbox" id="msLoad" checked><label class="form-check-label" for="msLoad">Carregar já em memória no fim (confirma que funciona; depois é libertado ao fim de algum tempo sem uso)</label></div></div>
      <div class="form-check small mb-3"><input class="form-check-input" type="checkbox" id="msLic"><label class="form-check-label" for="msLic">Li e aceito a licença do modelo
        (${/^https:\/\//.test(lic.url || '') ? `<a href="${esc(lic.url)}" target="_blank" rel="noopener noreferrer">${esc(lic.spdx)}</a>` : esc(lic.spdx || '—')}) e autorizo instalar nestes servidores o que ele precisa (PyTorch e bibliotecas Python, num ambiente isolado; sem sudo, sem mexer em drivers).</label></div>
      <div class="d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" id="msGo">${man ? 'Enviar e activar' : 'Activar'}</button><span class="small" id="msMsg" role="status"></span></div>
      <div id="msList" class="mt-2 small"></div>`, 'lg');
    // referências guardadas: o modal é partilhado e o utilizador pode fechá-lo a meio do envio
    const [inp, pk, go, msg, list, licC, loadC] = ['#msFiles', '#msPick', '#msGo', '#msMsg', '#msList', '#msLic', '#msLoad'].map(s => mb.querySelector(s));
    const boxes = [...mb.querySelectorAll('[data-srv]')];
    const say = (t, bad) => { msg.className = 'small ' + (bad ? 'text-danger' : 'ai-meta'); msg.textContent = t; };
    const chosen = () => pkg === 'pkgenimg' ? fromFolder([...inp.files]) : [...inp.files];
    if (inp) inp.onchange = () => {
      const p = pick(chosen(), pkg, names), cfg = p.use.find(f => f.name === 'config.json');
      showPick(p);
      checkType(p.use, man).then(t => { if (t && [...inp.files].includes(cfg)) { p.errors.unshift(t); showPick(p); } });
    };
    const showPick = p => {
      pk.innerHTML = !inp.files.length ? '' : p.errors.length ? `<ul class="text-danger mb-0">${p.errors.map(e => `<li>${esc(e)}</li>`).join('')}</ul>`
        : `<span class="text-success"><i class="bi bi-check-circle"></i> ${p.use.length} ficheiros, ${fmtB(p.use.reduce((n, f) => n + f.size, 0))}</span>${p.skip.length ? ` <span class="ai-meta">· não são precisos: ${esc(p.skip.slice(0, 6).map(f => f.name).join(', '))}${p.skip.length > 6 ? ` e mais ${p.skip.length - 6}` : ''}</span>` : ''}`;
    };
    go.onclick = async () => {
      const ids = boxes.filter(b => b.checked).map(b => +b.dataset.srv), p = man ? pick(chosen(), pkg, names) : null;
      if (man && !inp.files.length) return say('Escolhe os ficheiros do modelo.', true);
      if (p && p.errors.length) return say(p.errors[0] + '.', true);
      const t = p && await checkType(p.use, man);
      if (t) return say(t + '.', true);
      if (!ids.length) return say('Escolhe pelo menos um servidor.', true);
      if (!licC.checked) return say('Falta aceitar a licença.', true);
      if (sending) return say('Já há um envio a decorrer nesta página.', true);
      const req = {server_ids: ids, load: loadC.checked, accept_license: true};
      const ctl = [go, inp, licC, loadC, ...boxes].filter(Boolean);
      ctl.forEach(x => { x.disabled = true; });
      try {
        if (man) {
          sending = true;
          const up = await upload(p.use, man.id, list, say);
          if (up.approved) Object.assign(req, {model_id: man.id, version: up.version});
          else req.manifest = Object.assign(JSON.parse(JSON.stringify(man)), {version: up.version, weights: up.weights});
        } else Object.assign(req, {model_id: o.model_id, version: o.version});
        say('A aprovar o modelo e a preparar pacote e receitas…');
        await A.api('ms_start', req);
        sending = false;
        if (mb.contains(go)) A.closeModal();
        o.onDone && o.onDone(`${o.title}: ${man ? 'pesos guardados; ' : ''}activação a decorrer. Podes fechar a página.`);
      } catch (e) {
        sending = false;
        ctl.forEach(x => { x.disabled = false; });
        say(e.message + (man ? ' — carrega de novo em «Enviar e activar»: os ficheiros já enviados não se repetem.' : ''), true);
      }
    };
  }

  async function upload(files, mid, list, say) {
    await A.lib('models_upload', 'models');
    const U = window.AIIMG_MU;
    list.innerHTML = files.map((f, i) => `<div class="mb-1"><span class="fw-semibold">${esc(f.name)}</span> <span class="ai-meta">${fmtB(f.size)}</span> <span data-st="${i}" class="ai-meta">em espera</span>
      <div class="progress" style="height:4px"><div class="progress-bar" data-pb="${i}" style="width:0"></div></div></div>`).join('');
    const st = files.map((f, i) => list.querySelector(`[data-st="${i}"]`)), pb = files.map((f, i) => list.querySelector(`[data-pb="${i}"]`)), w = [];
    say('A enviar… deixa esta página aberta até ao fim do envio.');
    for (const [i, f] of files.entries()) {
      st[i].textContent = 'a calcular SHA-256…';
      w.push({name: f.name, size: f.size, sha256: await U.sha256File(f, n => { pb[i].style.width = (50 * n / f.size).toFixed(1) + '%'; })});
      st[i].textContent = 'verificado';
    }
    const v = await A.api('ms_version', {model_id: mid, weights: w});
    for (const [i, f] of files.entries()) {
      if (!v.have.includes(f.name)) await U.uploadFile(f, mid, v.version, n => { st[i].textContent = `a enviar ${fmtB(n)} de ${fmtB(f.size)}…`; pb[i].style.width = (50 + 50 * n / f.size).toFixed(1) + '%'; });
      st[i].textContent = v.have.includes(f.name) ? 'já estava no MinIO' : 'enviado'; st[i].className = 'text-success'; pb[i].style.width = '100%';
    }
    return {version: v.version, approved: v.approved, weights: w.map(x => Object.assign({ref: `ai-models/models/${mid}/${v.version}/${x.name}`}, x))};
  }

  const IC = {done: ['check-circle-fill text-success', 'feito'], now: ['arrow-repeat text-primary', 'a decorrer'], failed: ['x-circle-fill text-danger', 'falhou'], todo: ['circle text-secondary', 'por fazer']};
  const BG = {running: ['primary', 'a activar'], done: ['success', 'disponível'], failed: ['danger', 'falhou'], cancelled: ['secondary', 'cancelada']};
  // só a activação mais recente de cada modelo em cada servidor, e só enquanto interessa
  function cards(setups, isAdmin) {
    const seen = new Set();
    const rows = (setups || []).filter(s => { const k = s.server_id + '|' + s.model_id; if (seen.has(k)) return false; seen.add(k); return s.recent; });
    if (!rows.length) return '';
    return `<div class="mb-3" id="msCards">${rows.map(s => `<div class="ai-stat mb-2" data-setup="${s.id}"><div class="d-flex flex-wrap align-items-center gap-2">
        <span class="badge bg-${BG[s.status][0]}">${BG[s.status][1]}</span><strong>${esc(s.model_id)}</strong> <code>${esc(s.version)}</code> <span class="ai-meta">em ${esc(s.server)}</span>
        ${isAdmin ? `<span class="ms-auto">${s.status === 'running' ? `<button class="btn btn-sm btn-outline-secondary" data-ms="ms_cancel" data-id="${s.id}">Cancelar</button>`
          : s.status === 'done' ? '' : `<button class="btn btn-sm btn-primary" data-ms="ms_retry" data-id="${s.id}">Tentar de novo</button>`}</span>` : ''}</div>
      ${s.status === 'done' ? '' : `<div class="d-flex flex-wrap gap-3 small mt-2">${s.steps.map(x => `<span class="text-nowrap"><i class="bi bi-${IC[x.state][0]}" title="${IC[x.state][1]}"></i><span class="visually-hidden">${IC[x.state][1]}: </span> ${esc(x.label)}</span>`).join('')}</div>`}
      ${s.error ? `<div class="small text-danger mt-1">${esc(s.error)}</div>` : s.status === 'running' && s.note ? `<div class="ai-meta mt-1">${esc(s.note)}</div>` : ''}</div>`).join('')}</div>`;
  }

  window.AIIMG_MS = {dialog, cards, pick};
})();
