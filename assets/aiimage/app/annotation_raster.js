// AI Image → Annotation Studio: máscaras no browser (instância e segmentação semântica), sem dependências.
// Uma máscara é um mapa ESPARSO de tiles de 256×256 (Uint8Array) no referencial da imagem original: só existem os tiles com píxeis,
// por isso uma máscara pequena numa imagem de 20 000×20 000 ocupa poucos KB e centenas de máscaras cabem na memória.
// Versões por copy-on-write: fork() partilha os tiles; um traço do pincel só copia os tiles em que toca → undo/redo baratos.
// Valores: instância 0/1; semântica 0 (sem etiqueta) … 255 (a chave de «labels» no formato pk-aiimage-annotation).
// Formatos: RLE do PK (comprimentos alternados fundo/objecto, linha a linha, a começar pelo fundo) e PNG em tons de cinzento de 8 bits
// (codificado e descodificado aqui com CompressionStream/DecompressionStream 'deflate'; lê também 16 bits, paleta e RGB(A)).
(function () {
  'use strict';
  const T = 256, SH = 8, MSK = 255;
  const GEN = new WeakMap();   // tile → nº de escritas (invalida o canvas em cache)
  let NEXT = 1;

  class Raster {
    constructor(W, H, tiles) {
      this.W = W; this.H = H; this.cols = Math.ceil(W / T); this.rows = Math.ceil(H / T);
      this.tiles = tiles || new Map();   // chave = ty * cols + tx
      this.id = NEXT++; this.own = null;  // tiles já copiados nesta versão (null = todos meus)
    }
    fork() { const r = new Raster(this.W, this.H, new Map(this.tiles)); r.own = new Set(); return r; }
    seal() { this.own = new Set(); return this; }   // a partir daqui, escrever copia (a versão actual pode estar num undo)
    get(x, y) {
      x |= 0; y |= 0;
      if (x < 0 || y < 0 || x >= this.W || y >= this.H) return 0;
      const t = this.tiles.get((y >> SH) * this.cols + (x >> SH));
      return t ? t[((y & MSK) << SH) + (x & MSK)] : 0;
    }
    _w(k) {
      let t = this.tiles.get(k);
      if (this.own && !this.own.has(k)) { t = t ? t.slice() : new Uint8Array(T * T); this.tiles.set(k, t); this.own.add(k); }
      else if (!t) { t = new Uint8Array(T * T); this.tiles.set(k, t); if (this.own) this.own.add(k); }
      return t;
    }
    // píxeis [x0, x1) da linha y ← v
    span(y, x0, x1, v) {
      if (y < 0 || y >= this.H) return;
      x0 = Math.max(0, x0 | 0); x1 = Math.min(this.W, x1 | 0);
      const ty = y >> SH, ro = (y & MSK) << SH;
      for (let x = x0; x < x1;) {
        const tx = x >> SH, end = Math.min(x1, (tx + 1) << SH), k = ty * this.cols + tx;
        if (v || this.tiles.has(k)) {
          const t = this._w(k);
          t.fill(v, ro + (x & MSK), ro + (end - (tx << SH)));
          GEN.set(t, (GEN.get(t) || 0) + 1);
        }
        x = end;
      }
    }
    // traço do pincel: cápsula entre (x0,y0) e (x1,y1) com raio r (píxeis cujo centro está dentro)
    stroke(x0, y0, x1, y1, r, v) {
      const ya = Math.floor(Math.min(y0, y1) - r), yb = Math.ceil(Math.max(y0, y1) + r);
      const dx = x1 - x0, dy = y1 - y0, L = Math.hypot(dx, dy), nx = L ? -dy / L * r : 0, ny = L ? dx / L * r : 0;
      const quad = L ? [[x0 + nx, y0 + ny], [x1 + nx, y1 + ny], [x1 - nx, y1 - ny], [x0 - nx, y0 - ny]] : null;
      for (let y = Math.max(0, ya); y <= Math.min(this.H - 1, yb); y++) {
        const yc = y + 0.5;
        let a = Infinity, b = -Infinity;
        for (const [cx, cy] of [[x0, y0], [x1, y1]]) {
          const d = yc - cy;
          if (Math.abs(d) <= r) { const h = Math.sqrt(r * r - d * d); a = Math.min(a, cx - h); b = Math.max(b, cx + h); }
        }
        if (quad) for (let i = 0; i < 4; i++) {
          const [px, py] = quad[i], [qx, qy] = quad[(i + 1) & 3];
          if ((py <= yc && qy > yc) || (qy <= yc && py > yc)) { const x = px + (yc - py) / (qy - py) * (qx - px); a = Math.min(a, x); b = Math.max(b, x); }
        }
        if (a <= b) this.span(y, Math.ceil(a - 0.5), Math.floor(b - 0.5) + 1, v);
      }
    }
    // polígonos [{outer, holes}] (par-ímpar, como o formato) ← v
    fill(polys, v) {
      const rings = [];
      for (const p of polys) { rings.push(p.outer); for (const h of p.holes || []) rings.push(h); }
      let ya = Infinity, yb = -Infinity;
      for (const r of rings) for (const [, y] of r) { ya = Math.min(ya, y); yb = Math.max(yb, y); }
      for (let y = Math.max(0, Math.floor(ya)); y <= Math.min(this.H - 1, Math.ceil(yb)); y++) {
        const yc = y + 0.5, xs = [];
        for (const r of rings) for (let i = 0, n = r.length; i < n; i++) {
          const [px, py] = r[i], [qx, qy] = r[(i + 1) % n];
          if ((py <= yc && qy > yc) || (qy <= yc && py > yc)) xs.push(px + (yc - py) / (qy - py) * (qx - px));
        }
        xs.sort((p, q) => p - q);
        for (let i = 0; i + 1 < xs.length; i += 2) this.span(y, Math.ceil(xs[i] - 0.5), Math.floor(xs[i + 1] - 0.5) + 1, v);
      }
    }
    prune() {   // tiles que ficaram vazios saem do mapa
      for (const [k, t] of this.tiles) { let z = true; for (let i = 0; i < t.length; i++) if (t[i]) { z = false; break; } if (z) this.tiles.delete(k); }
      return this;
    }
    // percorre as linhas por ordem: cb(y, x0, x1, v) para cada troço de píxeis ≠ 0 com o mesmo valor (mono = qualquer ≠ 0 conta como 1)
    runs(cb, mono) {
      const byRow = new Map();
      for (const k of this.tiles.keys()) { const ty = Math.floor(k / this.cols); (byRow.get(ty) || byRow.set(ty, []).get(ty)).push(k % this.cols); }
      for (const ty of [...byRow.keys()].sort((a, b) => a - b)) {
        const txs = byRow.get(ty).sort((a, b) => a - b), ts = txs.map(tx => this.tiles.get(ty * this.cols + tx));
        for (let yy = 0; yy < T; yy++) {
          const y = (ty << SH) + yy;
          if (y >= this.H) break;
          let s = -1, sv = 0, last = -2;
          for (let j = 0; j < txs.length; j++) {
            const tx = txs[j], t = ts[j], base = tx << SH, ro = yy << SH, w = Math.min(T, this.W - base);
            if (s >= 0 && tx !== last + 1) { cb(y, s, (last + 1) << SH, sv); s = -1; }   // tile em falta: o troço acaba
            for (let xx = 0; xx < w; xx++) {
              let v = t[ro + xx];
              if (mono && v) v = 1;
              if (v !== sv || s < 0) {
                if (s >= 0) { cb(y, s, base + xx, sv); s = -1; }
                if (v) { s = base + xx; sv = v; } else sv = 0;
              }
            }
            last = tx;
            if (s >= 0 && w < T) { cb(y, s, base + w, sv); s = -1; }
          }
          if (s >= 0) cb(y, s, Math.min(this.W, (last + 1) << SH), sv);
        }
      }
    }
    bounds() {
      let x0 = Infinity, y0 = Infinity, x1 = -1, y1 = -1;
      this.runs((y, a, b) => { if (a < x0) x0 = a; if (b > x1) x1 = b; if (y < y0) y0 = y; if (y > y1) y1 = y; }, true);
      return x1 < 0 ? null : {x: x0, y: y0, w: x1 - x0, h: y1 - y0 + 1};
    }
    area() { let n = 0; this.runs((y, a, b) => { n += b - a; }, true); return n; }
    values() { const s = new Set(); this.runs((y, a, b, v) => s.add(v)); return s; }
    // RLE do PK (instância)
    toRLE() {
      const W = this.W, c = [];
      let pos = 0;
      this.runs((y, a, b) => {
        const st = y * W + a, en = y * W + b;
        if (st === pos && c.length && c.length % 2 === 0) c[c.length - 1] += en - st;   // continua da linha anterior
        else { c.push(st - pos); c.push(en - st); }
        pos = en;
      }, true);
      if (W * this.H > pos) c.push(W * this.H - pos);
      return c.length ? c : [W * this.H];
    }
    static fromRLE(W, H, counts) {
      const r = new Raster(W, H);
      let pos = 0;
      for (let i = 0; i < counts.length; i++) {
        let n = counts[i];
        if (i & 1) while (n > 0) { const y = Math.floor(pos / W), x = pos - y * W, l = Math.min(n, W - x); r.span(y, x, x + l, 1); pos += l; n -= l; }
        else pos += n;
      }
      return r.seal();
    }
    // componentes ligados (8-vizinhança), do maior para o menor
    components() {
      const ys = [], a0 = [], a1 = [];
      this.runs((y, a, b) => { ys.push(y); a0.push(a); a1.push(b); }, true);
      const n = ys.length, par = new Int32Array(n);
      for (let i = 0; i < n; i++) par[i] = i;
      const find = i => { while (par[i] !== i) { par[i] = par[par[i]]; i = par[i]; } return i; };
      let ps = 0, pe = 0;   // troços da linha anterior
      for (let i = 0; i < n;) {
        let j = i; while (j < n && ys[j] === ys[i]) j++;
        if (pe > ps && ys[ps] === ys[i] - 1) {
          let p = ps;
          for (let q = i; q < j; q++) {
            while (p < pe && a1[p] < a0[q]) p++;   // a1[p] ≥ a0[q] → toca (diagonal incluída)
            for (let t = p; t < pe && a0[t] <= a1[q]; t++) { const ra = find(t), rb = find(q); if (ra !== rb) par[ra] = rb; }
          }
        }
        ps = i; pe = j; i = j;
      }
      const groups = new Map();
      for (let i = 0; i < n; i++) { const g = find(i); (groups.get(g) || groups.set(g, []).get(g)).push(i); }
      const out = [];
      for (const idx of groups.values()) {
        const r = new Raster(this.W, this.H);
        let px = 0;
        for (const i of idx) { r.span(ys[i], a0[i], a1[i], 1); px += a1[i] - a0[i]; }
        out.push([px, r.seal()]);
      }
      return out.sort((p, q) => q[0] - p[0]).map(x => x[1]);
    }
    union(o) { const r = this.fork(); o.runs((y, a, b) => r.span(y, a, b, 1), true); return r.seal(); }
    // uma linha inteira (para o PNG)
    row(y, out) {
      out.fill(0);
      const ty = y >> SH, ro = (y & MSK) << SH;
      for (let tx = 0; tx < this.cols; tx++) {
        const t = this.tiles.get(ty * this.cols + tx);
        if (t) out.set(t.subarray(ro, ro + Math.min(T, this.W - (tx << SH))), tx << SH);
      }
    }
    // cópia local (recuperação): pares valor/comprimento por tile
    toLocal() {
      const o = {};
      for (const [k, t] of this.tiles) {
        const p = [];
        for (let i = 0; i < t.length;) { const v = t[i]; let j = i + 1; while (j < t.length && t[j] === v) j++; p.push(v, j - i); i = j; }
        o[k] = p;
      }
      return {W: this.W, H: this.H, t: o};
    }
    static fromLocal(L) {
      const r = new Raster(L.W, L.H);
      for (const k in L.t) {
        const t = new Uint8Array(T * T), p = L.t[k];
        for (let i = 0, o = 0; i < p.length; i += 2) { if (p[i]) t.fill(p[i], o, o + p[i + 1]); o += p[i + 1]; }
        r.tiles.set(+k, t);
      }
      return r.seal();
    }
  }

  // ── desenho: canvas por tile, em cache até o tile mudar ──
  const CV = new WeakMap();
  function tileCanvas(t, colorKey, colorOf) {
    const g = GEN.get(t) || 0, c = CV.get(t);
    if (c && c.g === g && c.k === colorKey) return c.cv;
    const cv = c?.cv || document.createElement('canvas');
    cv.width = T; cv.height = T;
    const cx = cv.getContext('2d'), id = cx.createImageData(T, T), d = id.data;
    let lv = -1, rgb = null;
    for (let i = 0; i < t.length; i++) {
      const v = t[i];
      if (!v) continue;
      if (v !== lv) { rgb = colorOf(v); lv = v; }
      if (!rgb) continue;
      const o = i << 2; d[o] = rgb[0]; d[o + 1] = rgb[1]; d[o + 2] = rgb[2]; d[o + 3] = 255;
    }
    cx.putImageData(id, 0, 0);
    CV.set(t, {g, k: colorKey, cv});
    return cv;
  }
  // desenha os tiles visíveis (view = rectângulo da imagem visível) no contexto nativo, já no referencial da imagem
  function drawRaster(ctx, r, view, colorKey, colorOf) {
    ctx.imageSmoothingEnabled = false;
    const tx0 = Math.max(0, Math.floor(view.x / T)), ty0 = Math.max(0, Math.floor(view.y / T));
    const tx1 = Math.min(r.cols - 1, Math.floor((view.x + view.w) / T)), ty1 = Math.min(r.rows - 1, Math.floor((view.y + view.h) / T));
    const draw = (k, t) => {
      const tx = k % r.cols, ty = Math.floor(k / r.cols);
      if (tx < tx0 || tx > tx1 || ty < ty0 || ty > ty1) return;
      ctx.drawImage(tileCanvas(t, colorKey, colorOf), tx * T, ty * T);
    };
    if (r.tiles.size <= (tx1 - tx0 + 1) * (ty1 - ty0 + 1)) for (const [k, t] of r.tiles) draw(k, t);
    else for (let ty = ty0; ty <= ty1; ty++) for (let tx = tx0; tx <= tx1; tx++) { const k = ty * r.cols + tx, t = r.tiles.get(k); if (t) draw(k, t); }
  }
  const hexRgb = h => { const m = /^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})/i.exec(h || ''); return m ? [parseInt(m[1], 16), parseInt(m[2], 16), parseInt(m[3], 16)] : [255, 0, 0]; };

  // ── PNG ──
  const CRC = (() => { const t = new Int32Array(256); for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; t[n] = c; } return t; })();
  const crc32 = (b, c = -1) => { for (let i = 0; i < b.length; i++) c = CRC[(c ^ b[i]) & 255] ^ (c >>> 8); return c; };
  function chunk(type, data) {
    const o = new Uint8Array(12 + data.length), dv = new DataView(o.buffer);
    dv.setUint32(0, data.length);
    for (let i = 0; i < 4; i++) o[4 + i] = type.charCodeAt(i);
    o.set(data, 8);
    dv.setUint32(8 + data.length, (crc32(o.subarray(4, 8 + data.length)) ^ -1) >>> 0);
    return o;
  }
  // PNG em tons de cinzento de 8 bits com o valor de cada píxel (linha a linha: nunca a imagem inteira em memória antes de comprimir)
  async function encodePNG(r) {
    const W = r.W, H = r.H, cs = new CompressionStream('deflate'), wr = cs.writable.getWriter();
    const outP = new Response(cs.readable).arrayBuffer();
    const rows = Math.max(1, Math.floor(4e6 / (W + 1))), buf = new Uint8Array(rows * (W + 1)), line = new Uint8Array(W);
    for (let y = 0; y < H; y += rows) {
      const n = Math.min(rows, H - y);
      for (let i = 0; i < n; i++) { r.row(y + i, line); buf[i * (W + 1)] = 0; buf.set(line, i * (W + 1) + 1); }
      await wr.write(buf.slice(0, n * (W + 1)));
    }
    await wr.close();
    const idat = new Uint8Array(await outP), ih = new Uint8Array(13), dv = new DataView(ih.buffer);
    dv.setUint32(0, W); dv.setUint32(4, H); ih[8] = 8; ih[9] = 0; ih[10] = 0; ih[11] = 0; ih[12] = 0;
    const parts = [new Uint8Array([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ih), chunk('IDAT', idat), chunk('IEND', new Uint8Array(0))];
    const out = new Uint8Array(parts.reduce((s, p) => s + p.length, 0));
    let o = 0; for (const p of parts) { out.set(p, o); o += p.length; }
    return out;
  }
  // PNG → Raster. mode 'mono': qualquer canal ≠ 0 = 1 (instância); 'value': o valor do píxel (tons de cinzento/paleta; > 255 → erro)
  async function decodePNG(bytes, mode) {
    const dv = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
    if (dv.getUint32(0) !== 0x89504e47) throw new Error('não é um PNG');
    let W = 0, H = 0, bd = 8, ct = 0, il = 0, plte = null;
    const idat = [];
    for (let o = 8; o + 8 <= bytes.length;) {
      const len = dv.getUint32(o), ty = String.fromCharCode(bytes[o + 4], bytes[o + 5], bytes[o + 6], bytes[o + 7]), d = bytes.subarray(o + 8, o + 8 + len);
      if (ty === 'IHDR') { W = dv.getUint32(o + 8); H = dv.getUint32(o + 12); bd = d[8]; ct = d[9]; il = d[12]; }
      else if (ty === 'PLTE') plte = d;
      else if (ty === 'IDAT') idat.push(d);
      else if (ty === 'IEND') break;
      o += 12 + len;
    }
    if (il) throw new Error('PNG entrelaçado (Adam7) não suportado: grava-o sem entrelaçamento');
    const ch = {0: 1, 2: 3, 3: 1, 4: 2, 6: 4}[ct];
    if (!ch) throw new Error('PNG: tipo de cor ' + ct);
    if (mode === 'value' && ![0, 3].includes(ct)) throw new Error('máscara semântica: PNG em tons de cinzento ou com paleta');
    const raw = new Uint8Array(await new Response(new Blob(idat).stream().pipeThrough(new DecompressionStream('deflate'))).arrayBuffer());
    const bpp = Math.max(1, (ch * bd) >> 3), rb = Math.ceil(W * ch * bd / 8), r = new Raster(W, H);
    let prev = new Uint8Array(rb), cur = new Uint8Array(rb), over = 0;
    for (let y = 0; y < H; y++) {
      const o = y * (rb + 1), f = raw[o];
      cur.set(raw.subarray(o + 1, o + 1 + rb));
      for (let i = 0; i < rb; i++) {
        const a = i >= bpp ? cur[i - bpp] : 0, b = prev[i], c = i >= bpp ? prev[i - bpp] : 0;
        let x = cur[i];
        if (f === 1) x += a; else if (f === 2) x += b; else if (f === 3) x += (a + b) >> 1;
        else if (f === 4) { const p = a + b - c, pa = Math.abs(p - a), pb = Math.abs(p - b), pc = Math.abs(p - c); x += pa <= pb && pa <= pc ? a : pb <= pc ? b : c; }
        cur[i] = x;
      }
      let s = -1, sv = 0;
      for (let x = 0; x <= W; x++) {
        let v = 0;
        if (x < W) {
          if (bd === 8) { const p = x * ch; if (mode === 'mono') { for (let k = 0; k < ch; k++) if (cur[p + k]) { v = 1; break; } } else v = cur[p]; }
          else if (bd === 16) { const p = x * ch * 2; if (mode === 'mono') { for (let k = 0; k < ch * 2; k++) if (cur[p + k]) { v = 1; break; } } else v = (cur[p] << 8) | cur[p + 1]; }
          else { const bit = x * bd, byte = cur[bit >> 3], sh = 8 - bd - (bit & 7); v = (byte >> sh) & ((1 << bd) - 1); if (mode === 'mono' && v) v = 1; }
          if (v > 255) { over++; v = 255; }
        }
        if (v !== sv || x === W) { if (s >= 0 && sv) r.span(y, s, x, sv); s = x; sv = v; }
      }
      const t = prev; prev = cur; cur = t;
    }
    if (over) throw new Error('máscara semântica com valores acima de 255: o estúdio edita até 255 etiquetas');
    return {raster: r.seal(), width: W, height: H, palette: !!plte};
  }
  const b64 = u8 => { let s = ''; for (let i = 0; i < u8.length; i += 0x8000) s += String.fromCharCode.apply(null, u8.subarray(i, i + 0x8000)); return btoa(s); };
  const unb64 = s => { const b = atob(s), o = new Uint8Array(b.length); for (let i = 0; i < b.length; i++) o[i] = b.charCodeAt(i); return o; };

  window.AIIMG_RASTER = {Raster, T, drawRaster, hexRgb, encodePNG, decodePNG, b64, unb64};
})();
