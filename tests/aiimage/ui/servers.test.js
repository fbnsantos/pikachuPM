// Testes da interface: Servers → Detalhes → Shell (agente e permissões da página Shell remota) e a própria página Shell remota,
// que usa o mesmo terminal (assets/shell/pk_shell_term.js). A api/shell.php é simulada; o xterm.js é o real (jsDelivr).
(async function () {
  'use strict';
  const R = [], out = document.createElement('pre');
  out.id = 'uitest-out'; out.style.display = 'none'; document.body.appendChild(out);
  const ok = (c, name, detail) => R.push({ok: !!c, name, detail: c ? undefined : detail});
  const until = async (fn, ms = 40000) => { const t0 = Date.now(); while (Date.now() - t0 < ms) { try { const v = fn(); if (v) return v; } catch (e) {} await new Promise(r => setTimeout(r, 50)); } return null; };
  const finish = () => { out.textContent = JSON.stringify({done: true, results: R}); window.__uitest = {done: true, results: R}; document.title = 'UITEST DONE'; };
  window.addEventListener('error', e => R.push({ok: false, name: 'erro JavaScript', detail: e.message + ' @' + e.filename + ':' + e.lineno}));
  window.addEventListener('unhandledrejection', e => R.push({ok: false, name: 'promessa rejeitada', detail: String(e.reason && e.reason.stack || e.reason)}));
  window.confirm = () => true;
  const S = {devices: [], calls: [], sent: [], out: [], closed: false};
  const real = window.fetch, js = o => ({ok: true, status: 200, json: async () => o});
  window.fetch = async (url, opt) => {
    if (!String(url).includes('api/shell.php')) return real(url, opt);
    const q = new URL(url, location.href).searchParams, a = q.get('action'), b = opt?.body ? JSON.parse(opt.body) : null;
    S.calls.push([a, b, opt?.headers?.['X-PK-Shell']]);
    if (a === 'devices') return js({devices: S.devices, me: 2, is_admin: false, online_secs: 45, latest_version: '1.2'});
    if (a === 'open') { S.closed = false; S.out = [{id: 1, data: btoa('ana@gpu:~$ ')}]; return js({session_id: 7}); }
    if (a === 'input') { S.sent.push(atob(b.data)); S.out.push({id: S.out.length + 1, data: b.data}); return js({ok: true}); }
    if (a === 'close') { S.closed = true; return js({ok: true}); }
    if (a === 'output') { await new Promise(r => setTimeout(r, 60)); return js({status: S.closed ? 'closed' : 'open', chunks: S.out.filter(c => c.id > +q.get('since')), exit_info: ''}); }
    if (a === 'create' || a === 'repair') return js({device: {id: 9, run_as: 'ana', pair_expires: '2030-01-01 10:00', cmd_install: 'curl … && sudo python3 pk_shell_agent.py --install --user ana'}});
    if (a === 'history') return js({sessions: []});
    return js({ok: true});
  };
  const dev = o => Object.assign({id: 1, name: 'PC', owner: 'rui', mine: false, shared: true, paired: true, online: true, can_shell: true, can_manage: false, hostname: '', agent_user: 'ana', last_ip: '', os: 'Linux', notes: '', run_as: ''}, o);
  try {
    await until(() => window.AIIMG && window.AIIMG.data);
    const A = window.AIIMG, srv = A.data.servers.find(s => s.paired && s.hostname && s.can_manage);
    S.devices = [dev({id: 1, name: 'outra', hostname: 'outra-maquina'}), dev({id: 2, name: 'a certa', hostname: srv.hostname.toUpperCase(), last_ip: srv.last_ip}),
                 dev({id: 3, name: 'outro IP', hostname: srv.hostname, last_ip: '203.0.113.9'}), dev({id: 4, name: 'privada', hostname: srv.hostname, last_ip: srv.last_ip, can_shell: false, online: false})];
    location.hash = '#/servers';
    const open = async () => { (await until(() => document.querySelector(`#aiimgMain [data-act="details"][data-id="${srv.id}"]`))).click(); };
    await open();
    const box = await until(() => document.querySelector('#aiShell [data-shell]') && document.querySelector('#aiShell'));
    ok(box && [...box.querySelectorAll('[data-shell]')].map(b => b.dataset.shell).join() === '2,3', 'só os computadores com o mesmo nome de máquina, o do mesmo IP primeiro', box?.innerHTML);
    ok(box && (box.textContent.match(/IP diferente/g) || []).length === 1 && /privada: só o dono/.test(box.textContent) && /dono rui/.test(box.textContent), 'mostra o dono, avisa quando o IP é outro e não deixa abrir uma privada', box?.textContent);
    box.querySelector('[data-shell="2"]').click();
    ok(await until(() => document.querySelector('#rsTermWrap.show') && /ana@gpu/.test(document.querySelector('#rsTerm').textContent)), 'terminal aberto com o que a máquina envia', document.querySelector('#rsTerm .xterm-rows')?.innerHTML.slice(0, 600) + ' | ' + document.querySelector('#rsTermState')?.textContent + JSON.stringify(S.calls));
    const o = S.calls.find(c => c[0] === 'open');
    ok(o && o[1].device_id === 2 && o[1].cols >= 20 && o[2] === '1', 'sessão pedida para o computador certo', JSON.stringify(o));
    ok(await until(() => !document.querySelector('#aiModal.show')), 'os detalhes fecham-se para o teclado chegar ao terminal');
    const ta = document.querySelector('#rsTerm textarea');
    ta.focus(); ta.value = 'ls'; ta.dispatchEvent(new InputEvent('input', {data: 'ls', inputType: 'insertText', bubbles: true}));
    ok(await until(() => S.sent.join('') === 'ls'), 'o que se escreve segue para a máquina', JSON.stringify(S.sent));
    document.querySelector('#rsTermClose').click();
    ok(await until(() => S.closed && !document.querySelector('#rsTermWrap.show')), 'fechar termina a sessão');
    // sem agente: preparar a instalação
    S.devices = [];
    await open();
    const f = await until(() => document.querySelector('#aiShNew'));
    ok(f && !f.shared.checked && f.run_as.value === (srv.agent_user || ''), 'sem agente: formulário, privado por omissão');
    f.querySelector('button').click();
    ok(await until(() => /--install --user ana/.test(document.querySelector('#aiShCmd').textContent)), 'mostra o comando de instalação');
    const c = S.calls.find(x => x[0] === 'create');
    ok(c && c[1].name === srv.name && c[1].shared === false, 'computador criado como privado', JSON.stringify(c));
    // instalar pelo agente do AI Image: agente antigo → actualizar; depois pedir, aprovar e acompanhar
    const D = A.data, fresh = async () => { document.querySelector('#aiShAgain')?.click(); A.closeModal(); await until(() => !document.querySelector('#aiModal.show')); await open(); await until(() => document.querySelector('#aiShMan')); };
    const sh = () => document.querySelector('#aiShell');
    ok(/actualiza primeiro o agente/.test(sh().textContent) && !sh().querySelector('[data-sh]'), 'agente antigo: pede a actualização em vez de instalar', sh().textContent);
    const ops = [], api = A.api, refresh = A.refresh, posts = [];
    A.refresh = async () => { D.installs = ops.map(o => Object.assign({}, o)).concat((D.installs || []).filter(i => i.rid !== 'remote-shell')); return D; };
    A.api = async (a, b, p) => {
      if (!['recipe_publish', 'install_create', 'install_approve', 'install_cancel'].includes(a)) return api(a, b, p);
      posts.push([a, b]);
      if (a === 'install_create') { ops.unshift({id: 90 + ops.length, server_id: b.server_id, rid: b.rid, mode: b.mode, params: b.params, status: 'awaiting', requested_by: 'ana'}); return {ok: true, id: ops[0].id, status: 'awaiting'}; }
      if (a === 'install_approve') ops[0].status = 'queued';
      if (a === 'install_cancel') ops[0].status = 'cancelled';
      return {ok: true};
    };
    const srv0 = {v: srv.agent_version, adm: D.is_admin};
    srv.agent_version = '2.9.0'; D.is_admin = false;
    await fresh();
    sh().querySelector('[data-sh="install"]').click();
    ok(await until(() => /aguarda aprovação/.test(sh().textContent)) && posts.map(p => p[0]).join() === 'install_create' && posts[0][1].params.shared === false && !sh().querySelector('[data-sh="approve"]'), 'dono: o pedido fica à espera de um administrador', JSON.stringify(posts));
    D.is_admin = true;
    await fresh();
    sh().querySelector('[data-sh="approve"]').click();
    ok(await until(() => /A instalar a shell/.test(sh().textContent)) && posts[1][0] === 'install_approve' && posts[1][1].confirm === true, 'administrador aprova nos detalhes do servidor', JSON.stringify(posts));
    ops[0].status = 'failed'; ops[0].error = 'sem systemd';
    ok(await until(() => /falhou: sem systemd/.test(sh().textContent)), 'uma falha aparece, com nova tentativa', sh().textContent);
    posts.length = 0; D.disk_recipes = [{rid: 'remote-shell', is_new: true, valid: true}];
    sh().querySelector('#aiShAll').checked = true; sh().querySelector('[data-sh="install"]').click();
    ok(await until(() => posts.length === 3) && posts.map(p => p[0]).join() === 'recipe_publish,install_create,install_approve' && posts[1][1].params.shared === true, 'administrador: publica a receita, pede e aprova de uma vez', JSON.stringify(posts));
    S.devices = [dev({id: 77, name: srv.name, hostname: 'nome-que-mudou', last_ip: srv.last_ip})]; ops[0].status = 'done'; ops[0].shell_device_id = 77;
    ok(await until(() => sh().querySelector('[data-shell="77"]')), 'instalada: aparece «Abrir shell», mesmo que o nome da máquina mude', sh().textContent);
    A.api = api; A.refresh = refresh; srv.agent_version = srv0.v; D.is_admin = srv0.adm; D.installs = D.installs.filter(i => i.rid !== 'remote-shell'); D.disk_recipes = [];
    S.devices = [];
    await fresh();
    // já preparado antes: não cria outro
    S.devices = [dev({id: 9, name: srv.name, mine: true, paired: false})]; S.calls = [];
    A.closeModal(); await until(() => !document.querySelector('#aiModal.show')); await open();
    const f2 = await until(() => { const x = document.querySelector('#aiShNew'); return x && x !== f && x.isConnected && x; });
    f2.querySelector('button').click();
    ok(await until(() => S.calls.some(x => x[0] === 'repair')) && !S.calls.some(x => x[0] === 'create'), 'voltar a preparar reutiliza o computador por emparelhar', JSON.stringify(S.calls));
    A.closeModal();
    // a página Shell remota com o mesmo terminal
    S.devices = [dev({id: 5, name: 'da página', hostname: 'h5'})]; S.calls = [];
    const doc = new DOMParser().parseFromString(await (await realFetch('/remote_shell.html')).text(), 'text/html'), host = document.createElement('div');
    const scripts = [...doc.querySelectorAll('script')]; scripts.forEach(x => x.remove());
    host.innerHTML = doc.head.innerHTML + doc.body.innerHTML; document.body.appendChild(host);
    ok(scripts.some(x => /pk_shell_term\.js/.test(x.getAttribute('src'))), 'Shell remota carrega o terminal comum');
    for (const x of scripts.filter(x => !x.src)) { const n = document.createElement('script'); n.textContent = x.textContent; document.body.appendChild(n); }
    (await until(() => host.querySelector('#rsList [data-act="shell"]'))).click();
    ok(await until(() => document.querySelector('#rsTermWrap.show') && S.calls.some(x => x[0] === 'open' && x[1].device_id === 5) && /ana@gpu/.test(document.querySelector('#rsTerm').textContent)), 'Shell remota: abre o terminal como antes');
    S.calls = []; document.querySelector('#rsTermClose').click();
    ok(await until(() => S.calls.some(x => x[0] === 'close') && S.calls.some(x => x[0] === 'devices')), 'Shell remota: fechar termina a sessão e actualiza a lista');
  } catch (e) { R.push({ok: false, name: 'excepção no teste', detail: String(e && e.stack || e)}); }
  finish();
})();
