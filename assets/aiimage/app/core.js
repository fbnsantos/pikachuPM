// assets/aiimage/app/core.js — núcleo da aplicação AI Image (tabs/aiimage.php).
// Router por hash (#/<módulo>?a=b), carregamento a pedido de assets/aiimage/app/<módulo>.js, barra lateral
// recolhível, dados partilhados (api/aiimage.php?action=list) actualizados a cada 20 s com a página visível.
//
// Um módulo regista-se assim (ver CLAUDE.md):
//   AIIMG.register('jobs', {
//     render(el, data, params) { … },   // obrigatório: desenha o módulo em `el`
//     onData(data) { … },               // opcional: dados novos (polling) — actualizar sem perder estado
//     destroy() { … },                  // opcional: limpar timers/listeners ao sair
//   });
(function () {
  'use strict';
  const CFG = window.AIIMG_CFG;
  const root = document.getElementById('aiimg');
  const main = document.getElementById('aiimgMain');
  if (!root || !CFG) return;
  const MODS = Object.fromEntries(CFG.modules.map(m => [m.id, m]));
  const LS = 'aiimg.sidebar';

  const A = window.AIIMG = {
    modules: {}, data: null, current: null, params: {},
    register(id, def) { A.modules[id] = def; },
    esc: s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])),
    async api(action, body, params) {
      const q = new URLSearchParams(Object.assign({action}, params || {}));
      const opt = body ? {method: 'POST', headers: {'Content-Type': 'application/json', 'X-PK-AIImage': '1'}, body: JSON.stringify(body)} : {};
      opt.credentials = 'same-origin';
      const r = await fetch('api/aiimage.php?' + q, opt);
      let j = {};
      try { j = await r.json(); } catch (e) {}
      if (!r.ok) throw new Error(j.error || ('HTTP ' + r.status));
      return j;
    },
    ago(dt) {
      if (!dt) return 'nunca';
      const s = Math.max(0, (Date.now() - (typeof dt === 'number' ? dt * 1000 : new Date(String(dt).replace(' ', 'T')).getTime())) / 1000);
      if (s < 60) return 'agora';
      if (s < 3600) return Math.round(s / 60) + ' min';
      if (s < 86400) return Math.round(s / 3600) + ' h';
      return Math.round(s / 86400) + ' dias';
    },
    dur(secs) {
      secs = Math.max(0, Math.round(secs));
      const h = Math.floor(secs / 3600), m = Math.floor(secs % 3600 / 60);
      return h ? `${h} h ${m} min` : m ? `${m} min` : `${secs} s`;
    },
    gb: b => b == null ? '?' : b >= 1099511627776 * 2 ? (b / 1099511627776).toFixed(1) + ' TB' : (b / 1073741824).toFixed(b >= 107374182400 ? 0 : 1) + ' GB',
    lvl: p => p >= 90 ? 'bad' : p >= 70 ? 'warn' : '',
    bar: p => `<div class="ai-bar"><div class="${A.lvl(p)}" style="width:${Math.max(0, Math.min(100, p || 0))}%"></div></div>`,
    row: (label, pct, txt) => `<div class="ai-row"><span class="ai-meta">${label}</span>${A.bar(pct)}<span class="text-end">${txt}</span></div>`,
    stateOf(s) {
      if (!s.paired) return ['wait', 'À espera de emparelhamento'];
      return s.online ? ['on', 'Online'] : ['off', 'Offline · visto há ' + A.ago(s.last_seen)];
    },
    server: id => (A.data?.servers || []).find(s => s.id == id),
    // navegação: AIIMG.go('updates', {server: 3})
    go(id, params) {
      const q = params && Object.keys(params).length ? '?' + new URLSearchParams(params) : '';
      location.hash = '#/' + id + q;
    },
    // modal partilhado (um de cada vez)
    modal(title, html, size) {
      document.getElementById('aiModalTitle').textContent = title;
      const mb = document.getElementById('aiModalBody');
      mb.onclick = null;   // o modal é partilhado: um módulo não herda o handler de outro
      mb.innerHTML = html;
      const dlg = document.querySelector('#aiModal .modal-dialog');
      dlg.className = 'modal-dialog modal-dialog-scrollable ' + (size === 'sm' ? '' : 'modal-lg');
      bootstrap.Modal.getOrCreateInstance(document.getElementById('aiModal')).show();
      return document.getElementById('aiModalBody');
    },
    closeModal() { bootstrap.Modal.getInstance(document.getElementById('aiModal'))?.hide(); },
    modalOpen: () => document.getElementById('aiModal').classList.contains('show'),
    async refresh() {
      A.data = await A.api('list');
      const def = A.modules[A.current];
      if (def && def.onData) def.onData(A.data);
      return A.data;
    },
    cmdBlock(label, cmd) {
      return `<div class="small fw-semibold mt-2">${label}</div>
        <div class="ai-cmd"><code>${A.esc(cmd)}</code><button class="btn btn-sm btn-outline-secondary" data-copy="${A.esc(cmd)}" title="Copiar"><i class="bi bi-clipboard"></i></button></div>`;
    },
  };

  // ── barra lateral ──
  let userCollapsed = localStorage.getItem(LS) === 'collapsed';
  const setCollapsed = c => root.classList.toggle('collapsed', c);
  setCollapsed(userCollapsed);
  document.getElementById('aiimgToggle').addEventListener('click', () => {
    const c = !root.classList.contains('collapsed');
    setCollapsed(c);
    if (!MODS[A.current]?.collapse) { userCollapsed = c; localStorage.setItem(LS, c ? 'collapsed' : 'open'); }
  });

  // ── carregamento de módulos ──
  const loading = {};
  function loadModule(m) {
    if (A.modules[m.id] || !m.file) return Promise.resolve();
    if (!loading[m.id]) loading[m.id] = new Promise((ok, ko) => {
      const s = document.createElement('script');
      s.src = CFG.base + m.id + '.js?v=' + m.v;
      s.onload = ok;
      s.onerror = () => { delete loading[m.id]; ko(new Error('Não foi possível carregar o módulo ' + m.label)); };
      document.head.appendChild(s);
    });
    return loading[m.id];
  }
  function placeholder(m) {
    return `<div class="ai-placeholder"><i class="bi bi-${A.esc(m.icon)}"></i>
      <h4 class="mt-2">${A.esc(m.label)}</h4>
      <span class="badge bg-warning text-dark mb-3"><i class="bi bi-cone-striped"></i> Em desenvolvimento</span>
      <p>${A.esc(m.desc)}</p>
      <p class="ai-meta">Este módulo ainda não está implementado. Os servidores, os trabalhos e as actualizações do agente já estão disponíveis em <a href="#/servers">Servers</a>, <a href="#/jobs">Jobs</a> e <a href="#/updates">Agent Updates</a>.</p></div>`;
  }

  let seq = 0;
  async function route() {
    const h = location.hash.replace(/^#\/?/, '');
    const [id0, qs] = h.split('?');
    const m = MODS[id0] || MODS.overview;
    const params = Object.fromEntries(new URLSearchParams(qs || ''));
    const my = ++seq;
    const prev = A.modules[A.current];
    if (prev && prev.destroy && A.current !== m.id) { try { prev.destroy(); } catch (e) {} }
    A.current = m.id; A.params = params;
    root.querySelectorAll('.aiimg-nav a').forEach(a => a.classList.toggle('active', a.dataset.mod === m.id));
    setCollapsed(m.collapse ? true : userCollapsed);
    document.title = 'AI Image · ' + m.label;
    if (!m.file) { main.innerHTML = placeholder(m); return; }
    main.innerHTML = '<div class="ai-meta">A carregar…</div>';
    try {
      await loadModule(m);
      if (!A.data) await A.refresh();
      if (my !== seq) return;   // entretanto mudou de secção
      main.innerHTML = '';
      A.modules[m.id].render(main, A.data, params);
    } catch (e) {
      if (my === seq) main.innerHTML = '<div class="alert alert-danger">' + A.esc(e.message) + '</div>';
    }
  }
  window.addEventListener('hashchange', route);

  document.addEventListener('click', ev => {
    const cp = ev.target.closest('[data-copy]');
    if (cp && cp.closest('#aiimg, #aiModal')) {
      navigator.clipboard?.writeText(cp.dataset.copy).then(() => { cp.innerHTML = '<i class="bi bi-check2"></i>'; setTimeout(() => cp.innerHTML = '<i class="bi bi-clipboard"></i>', 1500); });
    }
  });

  route();
  const timer = setInterval(() => {
    if (!document.body.contains(root)) return clearInterval(timer);
    if (document.hidden || A.modalOpen() || !A.modules[A.current]?.onData) return;
    A.refresh().catch(() => {});
  }, 20000);
  // ao voltar a ficar visível, actualiza logo se os dados tiverem mais de 20 s
  let last = Date.now();
  const onVis = () => {
    if (!document.body.contains(root)) return document.removeEventListener('visibilitychange', onVis);
    if (!document.hidden && Date.now() - last > 20000 && !A.modalOpen() && A.modules[A.current]?.onData) A.refresh().catch(() => {});
  };
  document.addEventListener('visibilitychange', onVis);
  const refresh0 = A.refresh;
  A.refresh = async () => { last = Date.now(); return refresh0(); };
})();
