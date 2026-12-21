// AI Image → Models → «Enviar pesos do computador»: envia ficheiros de pesos (ex.: config.json, preprocessor_config.json, model.safetensors do DINOv3)
// para ai-models/models/<id>/<versão>/<nome> pelo PK (partes ≥ 8 MB, 3 em paralelo, cada uma com SHA-256; o browser nunca fala com o MinIO), calcula o SHA-256
// de cada ficheiro inteiro aqui (streaming, sem carregar o ficheiro em memória) e devolve o bloco `weights` do manifesto. Os servidores GPU descarregam
// depois os pesos do MinIO ao instalar o modelo (Servidores → Instalar), sem passar por nenhuma pasta local.
// O PK nunca substitui um objecto existente: para repetir um envio usa uma versão nova do modelo. O agente confere o SHA-256 ao instalar.
//   AIIMG_MU.dialog({model_id, version, onDone(weights[])})
(function () {
  'use strict';
  const A = window.AIIMG, esc = A.esc;
  const K = new Uint32Array([0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da, 0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2]);

  // SHA-256 incremental (a Web Crypto API não tem modo incremental e um ficheiro de vários GB não cabe num só buffer)
  class Sha256 {
    constructor() { this.h = new Uint32Array([0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19]); this.buf = new Uint8Array(64); this.fill = 0; this.len = 0; this.w = new Uint32Array(64); }
    block(b, o) {
      const w = this.w, h = this.h;
      for (let i = 0; i < 16; i++, o += 4) w[i] = (b[o] << 24) | (b[o + 1] << 16) | (b[o + 2] << 8) | b[o + 3];
      for (let i = 16; i < 64; i++) {
        const a = w[i - 15], c = w[i - 2];
        w[i] = (((a >>> 7) | (a << 25)) ^ ((a >>> 18) | (a << 14)) ^ (a >>> 3)) + w[i - 7] + (((c >>> 17) | (c << 15)) ^ ((c >>> 19) | (c << 13)) ^ (c >>> 10)) + w[i - 16];
      }
      let a = h[0], b2 = h[1], c = h[2], d = h[3], e = h[4], f = h[5], g = h[6], hh = h[7];
      for (let i = 0; i < 64; i++) {
        const t1 = hh + (((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7))) + ((e & f) ^ (~e & g)) + K[i] + w[i];
        const t2 = (((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10))) + ((a & b2) ^ (a & c) ^ (b2 & c));
        hh = g; g = f; f = e; e = (d + t1) | 0; d = c; c = b2; b2 = a; a = (t1 + t2) | 0;
      }
      h[0] += a; h[1] += b2; h[2] += c; h[3] += d; h[4] += e; h[5] += f; h[6] += g; h[7] += hh;
    }
    update(data) {
      this.len += data.length;
      let i = 0;
      if (this.fill) {
        while (i < data.length && this.fill < 64) this.buf[this.fill++] = data[i++];
        if (this.fill === 64) { this.block(this.buf, 0); this.fill = 0; }
      }
      for (; i + 64 <= data.length; i += 64) this.block(data, i);
      while (i < data.length) this.buf[this.fill++] = data[i++];
    }
    hex() {
      const bits = this.len * 8, pad = new Uint8Array(((this.fill < 56 ? 56 : 120) - this.fill) + 8);
      pad[0] = 0x80;
      const hi = Math.floor(bits / 4294967296), lo = bits >>> 0, n = pad.length;
      pad[n - 8] = hi >>> 24; pad[n - 7] = hi >>> 16; pad[n - 6] = hi >>> 8; pad[n - 5] = hi; pad[n - 4] = lo >>> 24; pad[n - 3] = lo >>> 16; pad[n - 2] = lo >>> 8; pad[n - 1] = lo;
      const keep = this.len;
      this.update(pad);
      this.len = keep;
      return [...this.h].map(x => (x >>> 0).toString(16).padStart(8, '0')).join('');
    }
  }
  async function sha256File(file, onProgress) {
    const s = new Sha256(), step = 8 << 20;
    for (let o = 0; o < file.size; o += step) {
      s.update(new Uint8Array(await file.slice(o, Math.min(file.size, o + step)).arrayBuffer()));
      if (onProgress) onProgress(Math.min(file.size, o + step));
    }
    return s.hex();
  }
  const fmtB = b => b >= 1073741824 ? (b / 1073741824).toFixed(2) + ' GB' : b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';

  // envio por partes (mesmo protocolo do envio de arquivos de datasets: io_upload_part / io_upload_done)
  async function uploadFile(file, mid, ver, onProgress) {
    const st = await A.api('mr_upload_start', {model_id: mid, version: ver, name: file.name, size: file.size});
    const done = new Array(st.parts);
    let next = 0, sent = 0;
    const one = async n => {
      const blob = file.slice((n - 1) * st.part_size, Math.min(file.size, n * st.part_size)), buf = await blob.arrayBuffer();
      const sha = btoa(String.fromCharCode(...new Uint8Array(await crypto.subtle.digest('SHA-256', buf))));
      for (let k = 0; ; k++) {
        try {
          const r = await fetch('api/aiimage.php?' + new URLSearchParams({action: 'io_upload_part', ticket: st.ticket, n, sha}),
            {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/octet-stream', 'X-PK-AIImage': '1'}, body: buf});
          const j = await r.json().catch(() => ({}));
          if (!r.ok) { const e = new Error(j.error || 'HTTP ' + r.status); e.status = r.status; throw e; }
          done[n - 1] = {n, etag: j.etag, sha: j.sha};
          sent += blob.size;
          onProgress(sent);
          return;
        } catch (e) {
          if (k >= 4 || (e.status && e.status < 500 && e.status !== 422)) throw e;
          await new Promise(r => setTimeout(r, 1000 * 2 ** k));
        }
      }
    };
    await Promise.all([0, 1, 2].map(async () => { while (next < st.parts) await one(++next); }));
    const r = await A.api('io_upload_done', {ticket: st.ticket, parts: done});
    return {name: file.name, size: file.size, ref: r.ref};
  }

  function dialog(o) {
    o = o || {};
    const mb = A.modal('Enviar pesos do computador para o MinIO', `
      <div class="ai-meta mb-2">Escolhe os ficheiros do modelo descarregados no teu computador (ex.: DINOv3: <code>config.json</code>, <code>preprocessor_config.json</code>, <code>model.safetensors</code>).
        Seguem pelo PK para <code>ai-models/models/&lt;id&gt;/&lt;versão&gt;/</code>; depois o servidor GPU descarrega-os sozinho do MinIO ao instalar o modelo. Nunca se substitui nada: para repetir, usa uma versão nova.</div>
      <div class="row g-2 small mb-2">
        <div class="col-md-7"><label class="form-label">ID do modelo</label><input class="form-control form-control-sm" id="muId" value="${esc(o.model_id || '')}" placeholder="dinov3-vitb16"></div>
        <div class="col-md-5"><label class="form-label">Versão</label><input class="form-control form-control-sm" id="muVer" value="${esc(o.version || '1.0')}"></div>
        <div class="col-12"><input type="file" class="form-control form-control-sm" id="muFiles" multiple></div></div>
      <div class="d-flex gap-2 align-items-center"><button class="btn btn-primary btn-sm" id="muGo">Enviar</button><span class="small" id="muMsg"></span></div>
      <div id="muList" class="mt-2 small"></div><div id="muOut" class="mt-2"></div>`, 'lg');
    const q = s => mb.querySelector(s);
    q('#muGo').onclick = async () => {
      const files = [...q('#muFiles').files], mid = q('#muId').value.trim(), ver = q('#muVer').value.trim(), msg = q('#muMsg');
      if (!files.length) { msg.className = 'small text-danger'; msg.textContent = 'Escolhe os ficheiros.'; return; }
      q('#muGo').disabled = true;
      q('#muList').innerHTML = files.map((f, i) => `<div class="mb-1"><span class="fw-semibold">${esc(f.name)}</span> <span class="ai-meta">${fmtB(f.size)}</span> <span data-st="${i}" class="ai-meta">em espera</span>
        <div class="progress" style="height:4px"><div class="progress-bar" data-pb="${i}" style="width:0"></div></div></div>`).join('');
      const weights = [];
      try {
        for (const [i, f] of files.entries()) {
          const st = q(`[data-st="${i}"]`), pb = q(`[data-pb="${i}"]`);
          st.textContent = 'a calcular SHA-256…';
          const sha = await sha256File(f, n => { pb.style.width = (50 * n / f.size).toFixed(1) + '%'; });
          const r = await uploadFile(f, mid, ver, n => { st.textContent = `a enviar ${fmtB(n)} de ${fmtB(f.size)}…`; pb.style.width = (50 + 50 * n / f.size).toFixed(1) + '%'; });
          st.textContent = 'enviado'; st.className = 'text-success small';
          weights.push({name: f.name, sha256: sha, size: f.size, ref: r.ref});
        }
        msg.className = 'small text-success'; msg.textContent = 'Concluído.';
        q('#muOut').innerHTML = `<div class="text-success small mb-1">Bloco <code>weights</code> (sha256 calculado no teu computador):</div><textarea class="form-control font-monospace" rows="8" readonly>${esc(JSON.stringify(weights, null, 2))}</textarea>
          ${o.onDone ? '<button class="btn btn-sm btn-primary mt-2" id="muUse">Usar no manifesto</button>' : ''}`;
        const u = q('#muUse');
        if (u) u.onclick = () => { A.closeModal(); o.onDone(weights, mid, ver); };
      } catch (e) { msg.className = 'small text-danger'; msg.textContent = e.message + ' (o que já foi enviado fica no MinIO; repete com uma versão nova se for preciso recomeçar o mesmo ficheiro)'; q('#muGo').disabled = false; }
    };
  }

  window.AIIMG_MU = {dialog, sha256File, uploadFile, Sha256};
})();
