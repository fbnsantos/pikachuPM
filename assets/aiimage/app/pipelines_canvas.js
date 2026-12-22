// AI Image → Pipelines: a tela (Vue Flow). Só desenha e devolve gestos; o documento vive em pipelines.js.
// O Vue e o Vue Flow só se carregam nesta página, em versões fixas e com a soma de verificação (SRI): um ficheiro alterado no CDN não corre.
//   const c = await AIIMG_PLC.mount(host, {edit, ops, types, valid(conn), on: {connect, move, select, edge, drop}});
//   c.set(nodes, edges)  c.fit()  c.zoom(±1)  c.center()  c.destroy()
(function () {
  'use strict';
  const J = 'https://cdn.jsdelivr.net/npm/', FLOW = '@vue-flow/core@1.48.2/dist/';
  const LIBS = [['script', 'vue@3.5.22/dist/vue.global.prod.js', 'sha256-2unBeOhuCSQOWHIc20aoGslq4dxqhw0bG7n/ruPG0/4='], ['script', FLOW + 'vue-flow-core.iife.js', 'sha256-ks01T6yS96mYVlxA1uO1nZAx38VttNOTpSTNtXzyftw='],
    ['link', FLOW + 'style.css', 'sha256-/fRwytYAJTVgV+kvuOR400DZ1dwuZBR51fza17OP2Ng=']];
  const CSS = `.plc{position:relative;height:100%;min-height:320px;background:#f8f9fa radial-gradient(#dfe3e8 1px,transparent 1px) 0 0/18px 18px;border:1px solid #dee2e6;border-radius:8px;overflow:hidden}
.plc .vue-flow__node{padding:0;border:0;background:none;width:210px;text-align:left}
.pln{background:#fff;border:1px solid #ced4da;border-left:4px solid var(--g,#6c757d);border-radius:8px;font-size:12px;box-shadow:0 1px 3px rgba(0,0,0,.08)}
.pln.sel{outline:2px solid #0d6efd;outline-offset:1px}.pln.bad{border-top-color:#dc3545;border-right-color:#dc3545;border-bottom-color:#dc3545}
.pln-h{position:relative;display:flex;gap:6px;align-items:center;padding:6px 10px;font-weight:600;border-bottom:1px solid #f1f3f5}.pln-h span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pln-h .st{margin-left:auto;flex:none}.pln-p{position:relative;padding:2px 10px;color:#495057;min-height:20px}.pln-p.o{text-align:right}.pln-m{padding:3px 10px 5px;color:#6c757d;font-size:11px;border-top:1px solid #f1f3f5;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.plc .vue-flow__handle{width:11px;height:11px;border:2px solid #fff;background:#495057;border-radius:50%}.plc .vue-flow__handle.any{background:#adb5bd;border-radius:3px}.plc .vue-flow__handle.connecting{background:#dc3545}.plc .vue-flow__handle.valid{background:#198754}
.plc .vue-flow__handle::after{content:'';position:absolute;inset:-9px}
.plc .vue-flow__edge-path{stroke:#868e96;stroke-width:2}.plc .vue-flow__edge.selected .vue-flow__edge-path{stroke:#0d6efd;stroke-width:3}.plc .vue-flow__edge.bad .vue-flow__edge-path{stroke:#dc3545}.plc .vue-flow__edge.after .vue-flow__edge-path{stroke-dasharray:5 4}
.plc-z{position:absolute;right:8px;bottom:8px;z-index:5;display:flex;gap:4px}
.pln.s-done{--g:#198754}.pln.s-running,.pln.s-starting{--g:#0d6efd}.pln.s-waiting{--g:#fd7e14}.pln.s-failed{--g:#dc3545}.pln.s-skipped,.pln.s-cancelled,.pln.s-pending{--g:#adb5bd}`;
  let loading = null, seq = 0;
  const one = ([tag, src, sri]) => new Promise((ok, ko) => {
    const e = document.createElement(tag); e.integrity = sri; e.crossOrigin = 'anonymous';
    if (tag === 'link') { e.rel = 'stylesheet'; e.href = J + src; } else { e.async = false; e.src = J + src; }
    e.onload = ok; e.onerror = () => { e.remove(); ko(new Error('Não foi possível carregar o Vue Flow (jsdelivr)')); };
    document.head.appendChild(e);
  });
  if (window.production === undefined) window.production = 'production';   // o ficheiro do Vue Flow 1.48.2 para browser lê esta variável sem a definir: sem isto, qualquer aviso dele rebenta
  const load = () => loading || (loading = Promise.all(LIBS.map(one)).then(() => {
    if (!document.getElementById('plcCss')) { const s = document.createElement('style'); s.id = 'plcCss'; s.textContent = CSS; document.head.appendChild(s); }
  }).catch(e => { loading = null; throw e; }));

  async function mount(host, o) {
    await load();
    if (!host.isConnected) return null;
    const {h, createApp, shallowRef} = window.Vue, {VueFlow, Handle, useVueFlow} = window.VueFlowCore, id = 'plc' + (++seq);
    const meta = shallowRef({});   // id do nó → o que se mostra nele
    let f = null, ready = false;
    host.innerHTML = '<div class="plc"><div style="position:absolute;inset:0"></div><div class="plc-z"></div></div>';
    const port = (kind, name, type) => h(Handle, {type: kind === 'i' ? 'target' : 'source', position: kind === 'i' ? 'left' : 'right', id: name, class: name === 'after' ? 'any' : '', connectable: !!o.edit, title: name === 'after' ? 'Só depois de… (dependência sem dados)' : o.types[type]});
    const node = p => {
      const m = meta.value[p.id]; if (!m) return null;
      const op = o.ops[m.op], ins = Object.entries(op.in);
      return h('div', {class: ['pln', m.selected && 'sel', m.bad && 'bad', m.status && 's-' + m.status], style: m.status ? null : {'--g': m.color}, 'data-node': p.id}, [
        h('div', {class: 'pln-h', title: op.label}, [port('i', 'after'), h('i', {class: 'bi bi-' + op.icon}), h('span', m.label), m.badge ? h('small', {class: 'st'}, m.badge) : null]),
        ...ins.map(([k, v]) => h('div', {class: 'pln-p', key: 'i' + k}, [port('i', k, v[0]), o.types[v[0]] + (v[1] ? ' *' : '')])),
        ...Object.entries(m.out).map(([k, t]) => h('div', {class: 'pln-p o', key: 'o' + k}, [o.types[t], port('o', k, t)])),
        m.sub ? h('div', {class: 'pln-m', title: m.sub}, m.sub) : null]);
    };
    const app = createApp({setup() {
      f = useVueFlow(id);
      f.onConnect(c => o.on.connect?.(c)); f.onNodeDragStop(e => o.on.move?.(e.nodes.map(n => ({id: n.id, x: Math.round(n.position.x), y: Math.round(n.position.y)}))));
      f.onNodeClick(e => o.on.select?.(e.node.id)); f.onEdgeClick(e => o.on.edge?.(e.edge.id)); f.onPaneClick(() => o.on.select?.(null));
      f.onNodesInitialized(() => { if (!ready) { ready = true; fit(); } });
      return () => h(VueFlow, {id, nodesDraggable: !!o.edit, nodesConnectable: !!o.edit, elementsSelectable: true, deleteKeyCode: null, selectionKeyCode: null, multiSelectionKeyCode: null, minZoom: 0.2, maxZoom: 1.6, zoomOnScroll: false, panOnScroll: false, preventScrolling: false,
        isValidConnection: c => o.valid ? o.valid(c) : true}, {'node-op': node});
    }});
    app.mount(host.querySelector('.plc > div'));
    const fit = () => f.fitView({padding: 0.15, maxZoom: 1}), z = host.querySelector('.plc-z');
    for (const [ic, t, fn] of [['zoom-in', 'Aproximar', () => f.zoomIn()], ['zoom-out', 'Afastar', () => f.zoomOut()], ['arrows-fullscreen', 'Ver tudo', fit]]) { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm btn-light border'; b.title = t; b.setAttribute('aria-label', t); b.innerHTML = `<i class="bi bi-${ic}"></i>`; b.onclick = fn; z.appendChild(b); }
    host.addEventListener('dragover', e => { if (o.edit) e.preventDefault(); });
    host.addEventListener('drop', e => { const op = e.dataTransfer?.getData('text/pk-op'); if (!o.edit || !op) return; e.preventDefault(); const p = f.screenToFlowCoordinate({x: e.clientX, y: e.clientY}); o.on.drop?.(op, Math.round(p.x), Math.round(p.y)); });
    return {
      set(nodes, edges) {   // nodes [{id, op, label, x, y, out, color, sub, badge, status, bad, selected}], edges [{id, a, ap, b, bp, bad, selected}]
        meta.value = Object.fromEntries(nodes.map(n => [n.id, n]));
        const old = new Map(f.nodes.value.map(n => [n.id, n]));
        if (nodes.length === old.size && nodes.every(n => old.has(n.id))) nodes.forEach(n => { const g = old.get(n.id); if (!g.dragging && (g.position.x !== n.x || g.position.y !== n.y)) f.updateNode(n.id, {position: {x: n.x, y: n.y}}); });
        else f.setNodes(nodes.map(n => ({id: n.id, type: 'op', position: {x: n.x, y: n.y}, data: {}})));
        f.setEdges(edges.map(e => ({id: e.id, source: e.a, sourceHandle: e.ap, target: e.b, targetHandle: e.bp, class: [e.bad && 'bad', e.bp === 'after' && 'after'].filter(Boolean).join(' '), selected: !!e.selected, markerEnd: 'arrowclosed'})));
        requestAnimationFrame(() => { if (host.isConnected) f.updateNodeInternals(nodes.map(n => n.id)); });   // as portas mudam com os parâmetros
      },
      fit, center() { const r = host.getBoundingClientRect(); return f.screenToFlowCoordinate({x: r.left + r.width / 2, y: r.top + r.height / 2}); },
      destroy() { app.unmount(); host.innerHTML = ''; },
    };
  }
  window.AIIMG_PLC = {mount};
})();
