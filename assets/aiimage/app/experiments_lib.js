// Gráficos de linhas por época, partilhados por Training e Experiments (A.lib('experiments_lib')).
//   const ch = AIIMG_CH();                                             um por página
//   ch.reset(); ch.line(título, [{l: nome, c: cor, pts: [[época, valor], …]}], formato, máximo?)  → HTML
//   ch.bind(el)                                                        valor de cada época com o rato ou o teclado
// Um eixo por gráfico; o texto usa a cor do texto e a cor da série aparece ao lado. Quem chama mostra também os valores em tabela.
(function () {
  'use strict';
  const esc = window.AIIMG.esc;
  // Ordem fixa e validada para daltonismo: a cor segue a série, nunca a posição na lista.
  const SLOTS = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17'];
  const sw = c => `<span style="display:inline-block;width:14px;height:3px;background:${c};vertical-align:middle"></span>`;
  window.AIIMG_CH = function () {
    let C = [];
    function line(title, series, fmt, top) {
      const S = series.filter(s => s.pts.length);
      if (!S.length) return '';
      const xs = [...new Set(S.flatMap(s => s.pts.map(p => p[0])))].sort((a, b) => a - b), end = xs[xs.length - 1];
      const W = 460, H = 200, l = 44, b = 24, x0 = xs[0], x1 = Math.max(end, x0 + 1), mx = Math.max(...S.flatMap(s => s.pts.map(p => p[1]))), y1 = top ? Math.min(top, Math.max(.1, Math.ceil(mx * 10) / 10)) : mx * 1.05 || 1;
      const X = e => l + (W - l - 10) * (e - x0) / (x1 - x0), Y = v => 10 + (H - b - 10) * (1 - Math.max(0, v) / y1), id = C.push({S, fmt, X, Y, xs, x0, x1, W, l}) - 1;
      return `<div class="col-lg-6"><div class="ai-stat position-relative" data-ch="${id}"><div class="d-flex flex-wrap column-gap-3 small"><b>${esc(title)}</b>${S.length > 1 ? S.map(s => `<span>${sw(s.c)} ${esc(s.l)}</span>`).join('') : ''}</div>
        <svg viewBox="0 0 ${W} ${H}" width="100%" role="img" tabindex="0" aria-label="${esc(title)} por época">${[0, .5, 1].map(f => `<line x1="${l}" x2="${W - 10}" y1="${Y(y1 * f)}" y2="${Y(y1 * f)}" stroke="#e9ecef"/><text x="${l - 6}" y="${Y(y1 * f) + 4}" text-anchor="end" font-size="11" fill="#6c757d">${fmt(y1 * f)}</text>`).join('')}
          <text x="${l}" y="${H - 6}" font-size="11" fill="#6c757d">${x0}</text><text x="${W - 10}" y="${H - 6}" font-size="11" text-anchor="end" fill="#6c757d">época ${end}</text>
          ${S.map(s => s.pts.length > 1 ? `<polyline fill="none" stroke="${s.c}" stroke-width="2" stroke-linejoin="round" points="${s.pts.map(p => `${X(p[0]).toFixed(1)},${Y(p[1]).toFixed(1)}`).join(' ')}"/>` : `<circle cx="${X(s.pts[0][0])}" cy="${Y(s.pts[0][1])}" r="4" fill="${s.c}"/>`).join('')}<g data-cur></g></svg>
        <div data-tip class="border rounded bg-white shadow-sm small px-2 py-1" style="position:absolute;top:34px;pointer-events:none;z-index:2" hidden></div></div></div>`;
    }
    function hover(ev) {
      const el = ev.currentTarget, h = ev.target.closest?.('[data-ch]');
      el.querySelectorAll('[data-tip]').forEach(t => { if (!h || !h.contains(t)) { t.hidden = true; t.parentNode.querySelector('[data-cur]').innerHTML = ''; } });
      const c = h && C[+h.dataset.ch];
      if (!c) return;
      const q = h.querySelector('svg').getBoundingClientRect(), tip = h.querySelector('[data-tip]');
      const e = ev.type === 'focusin' ? c.xs[c.xs.length - 1] : c.x0 + ((ev.clientX - q.left) * c.W / q.width - c.l) / (c.W - c.l - 10) * (c.x1 - c.x0);
      const n = c.xs.reduce((a, b) => Math.abs(b - e) < Math.abs(a - e) ? b : a), x = c.X(n), on = c.S.map(s => [s, s.pts.find(p => p[0] === n)]).filter(s => s[1]);
      h.querySelector('[data-cur]').innerHTML = `<line x1="${x}" x2="${x}" y1="10" y2="176" stroke="#adb5bd"/>${on.map(([s, p]) => `<circle cx="${x}" cy="${c.Y(p[1])}" r="4" fill="${s.c}" stroke="#fff" stroke-width="2"/>`).join('')}`;
      tip.innerHTML = `<div class="ai-meta">Época ${n}</div>${on.map(([s, p]) => `<div><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:${s.c}"></span> ${esc(s.l)} <b>${c.fmt(p[1])}</b></div>`).join('')}`;
      tip.hidden = false;
      const f = x / c.W;
      tip.style.left = f < .6 ? `calc(${100 * f}% + 12px)` : 'auto'; tip.style.right = f < .6 ? 'auto' : `calc(${100 - 100 * f}% + 12px)`;
    }
    return {line, reset() { C = []; }, bind(el) { el.addEventListener('mousemove', hover); el.addEventListener('focusin', hover); }};
  };
  window.AIIMG_CH.SLOTS = SLOTS;
  window.AIIMG_CH.sw = sw;
})();
