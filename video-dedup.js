// TripKeepers — Local Video Dedup Engine (100% client-side, zero upload)
// Uses 1 sequential reused <video> decoder + reused <canvas> buffers with GC yields
// so 500+ clips / 10+ GB scan smoothly with flat RAM/VRAM.
// Detects: Exact copies, Re-encodes, Cropped (16:9->9:16), Mirrored, Trimmed sub-clips,
// Multi-take bursts, <3.5s Live Photo .MOVs, and Pocket/Dark/Blurry junk clips.
(() => {
  const $ = s => document.querySelector(s);
  const VIDEO_EXT_RE = /\.(mp4|mov|m4v|webm|mkv|avi|3gp)$/i;
  const IMAGE_EXT_RE = /\.(jpe?g|png|webp|gif|heic|heif|hif)$/i;
  const supportsFolderApi = typeof window.showDirectoryPicker === 'function';

  function isVideoFile(f) {
    return !!f && ((f.type && f.type.startsWith('video/')) || VIDEO_EXT_RE.test(f.name || ''));
  }
  function isImageFile(f) {
    return !!f && ((f.type && f.type.startsWith('image/')) || IMAGE_EXT_RE.test(f.name || ''));
  }

  let dirHandle = null;
  let items = new Map();         // id -> video metadata + hashes + thumbUrl + file/handle
  let scanning = false;
  let cancelScan = false;
  let lastGroups = [];           // [{keeper, members, category}]
  let lastSingles = [];
  let lastLivePhotos = [];
  let lastJunk = [];             // dark / pocket / severely blurry singles
  let activeFilter = 'all';
  let groupOrder = [];
  let trashedStack = [];
  let pendingScriptNames = [];

  const ALGOS = {
    dhash:  { thresholds: [[5,'Strict (92%+)'],[8,'Normal (87.5%+)'],[12,'Loose (81%+)'],[16,'Very loose (75%+)']], def: '8', burst: 16 },
    phash:  { thresholds: [[6,'Strict (91%+)'],[10,'Normal (84%+)'],[14,'Loose (78%+)'],[18,'Very loose (72%+)']], def: '10', burst: 18 },
    colour: { thresholds: [[0.92,'Strict (92%+)'],[0.86,'Normal (86%+)'],[0.80,'Loose (80%+)'],[0.74,'Very loose (74%+)']], def: '0.86', burst: 0.74 }
  };

  function esc(s) {
    return String(s).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
  }
  function fmtBytes(n) {
    if (!n || n <= 0) return '0 B';
    if (n >= 1073741824) return (n / 1073741824).toFixed(2) + ' GB';
    if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
    return Math.round(n / 1024) + ' KB';
  }
  function fmtDur(sec) {
    if (!isFinite(sec) || sec <= 0) return '0:00';
    const s = Math.round(sec);
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const r = s % 60;
    if (h > 0) return `${h}:${m < 10 ? '0' : ''}${m}:${r < 10 ? '0' : ''}${r}`;
    return `${m}:${r < 10 ? '0' : ''}${r}`;
  }
  function fmtDate(ts) {
    if (!ts || ts <= 0) return '';
    try {
      return new Date(ts * 1000).toLocaleString(undefined, {month:'short', day:'numeric', hour:'2-digit', minute:'2-digit'});
    } catch (e) { return ''; }
  }
  function fmtEta(sec) {
    if (!isFinite(sec) || sec < 0) return '';
    if (sec < 3) return 'Almost done…';
    const s = Math.round(sec);
    if (s < 60) return '~' + s + 's left';
    return '~' + Math.floor(s / 60) + 'm ' + (s % 60 < 10 ? '0' : '') + (s % 60) + 's left';
  }
  function resTag(w, h) {
    const m = Math.max(w || 0, h || 0);
    if (m >= 3800) return '4K';
    if (m >= 2500) return '2.7K';
    if (m >= 1800) return '1080p';
    if (m >= 1200) return '720p';
    return m ? (w + '×' + h) : '';
  }
  function updateTabBadge() {
    const b = $('#tab-badge-videos');
    if (b) {
      b.textContent = items.size ? String(items.size) : '';
      b.style.display = items.size ? 'inline-block' : 'none';
    }
  }

  function rebuildThresholds() {
    const a = ALGOS[$('#vd-algo').value];
    const sel = $('#vd-threshold');
    const cur = sel.value;
    sel.innerHTML = a.thresholds.map(([v, l]) => `<option value="${v}">${l}</option>`).join('');
    sel.value = a.thresholds.some(([v]) => String(v) === cur) ? cur : a.def;
  }

  // ---- Partial SHA-256 hash (reads <= 192 KB per file, never full GBs) ----
  async function partialHash(file) {
    const chunk = 65536;
    const size = file.size;
    const parts = [];
    parts.push(new Uint8Array(await file.slice(0, Math.min(chunk, size)).arrayBuffer()));
    if (size > chunk * 2) {
      const midOff = Math.floor(size / 2) - Math.floor(chunk / 2);
      parts.push(new Uint8Array(await file.slice(midOff, midOff + chunk).arrayBuffer()));
    }
    if (size > chunk) {
      parts.push(new Uint8Array(await file.slice(Math.max(0, size - chunk), size).arrayBuffer()));
    }
    const szBuf = new Uint8Array(8);
    new DataView(szBuf.buffer).setBigUint64(0, BigInt(size), false);
    parts.push(szBuf);

    const merged = new Uint8Array(parts.reduce((s, a) => s + a.length, 0));
    let off = 0;
    for (const a of parts) { merged.set(a, off); off += a.length; }

    if (crypto && crypto.subtle) {
      const dig = await crypto.subtle.digest('SHA-256', merged);
      return [...new Uint8Array(dig)].map(b => b.toString(16).padStart(2, '0')).join('').slice(0, 24);
    }
    let h1 = 0x811c9dc5, h2 = 0x01000193;
    for (let i = 0; i < merged.length; i++) {
      h1 = Math.imul(h1 ^ merged[i], 16777619) >>> 0;
      h2 = Math.imul(h2 ^ merged[i], 2166136261) >>> 0;
    }
    return h1.toString(16).padStart(8, '0') + h2.toString(16).padStart(8, '0') + '_' + size;
  }

  // ---- Fast MP4/MOV creation timestamp parser (mvhd box in first/last 256 KB) ----
  async function parseMp4CreationTime(file) {
    const win = 262144;
    const slices = [file.slice(0, Math.min(win, file.size))];
    if (file.size > win) slices.push(file.slice(Math.max(0, file.size - win), file.size));
    const macEpochOffset = 2082844800;
    for (const sl of slices) {
      try {
        const buf = new Uint8Array(await sl.arrayBuffer());
        const dv = new DataView(buf.buffer);
        for (let i = 4; i + 24 < buf.length; i++) {
          if (buf[i] === 0x6d && buf[i+1] === 0x76 && buf[i+2] === 0x68 && buf[i+3] === 0x64) {
            const ver = buf[i + 4];
            let sec = 0;
            if (ver === 0 && i + 12 < buf.length) sec = dv.getUint32(i + 8, false);
            else if (ver === 1 && i + 16 < buf.length) sec = Number(dv.getBigUint64(i + 8, false));
            const unix = sec - macEpochOffset;
            if (unix > 946684800 && unix < Date.now() / 1000 + 86400) return unix;
          }
        }
      } catch (e) {}
    }
    return file.lastModified ? Math.floor(file.lastModified / 1000) : 0;
  }

  // ---- Reused canvases & DCT table for flat GPU/RAM footprint ----
  const DCT_COS = (() => {
    const c = Array.from({length: 8}, () => new Float64Array(32));
    for (let u = 0; u < 8; u++) {
      for (let x = 0; x < 32; x++) c[u][x] = Math.cos(Math.PI * u * (2 * x + 1) / 64);
    }
    return c;
  })();

  const _workCan  = Object.assign(document.createElement('canvas'), { width: 320, height: 180 });
  const _workCtx  = _workCan.getContext('2d', { willReadFrequently: true });
  const _stripCan = Object.assign(document.createElement('canvas'), { width: 480, height: 110 });
  const _stripCtx = _stripCan.getContext('2d');
  const _dCan     = Object.assign(document.createElement('canvas'), { width: 9, height: 8 });
  const _dCtx     = _dCan.getContext('2d', { willReadFrequently: true });
  const _pCan     = Object.assign(document.createElement('canvas'), { width: 32, height: 32 });
  const _pCtx     = _pCan.getContext('2d', { willReadFrequently: true });
  const _cCan     = Object.assign(document.createElement('canvas'), { width: 64, height: 64 });
  const _cCtx     = _cCan.getContext('2d', { willReadFrequently: true });
  const _decVid   = Object.assign(document.createElement('video'), { muted: true, playsInline: true, preload: 'metadata' });

  function computePhashFrom32(pd) {
    const px = new Float64Array(1024);
    for (let i = 0; i < 1024; i++) px[i] = pd[i*4] * 0.299 + pd[i*4+1] * 0.587 + pd[i*4+2] * 0.114;
    const tmp = new Float64Array(32 * 8);
    for (let y = 0; y < 32; y++) {
      const row = y * 32;
      for (let u = 0; u < 8; u++) {
        let s = 0; const cu = DCT_COS[u];
        for (let x = 0; x < 32; x++) s += px[row + x] * cu[x];
        tmp[y * 8 + u] = s;
      }
    }
    const dct = new Float64Array(64), ac = [];
    for (let v = 0; v < 8; v++) {
      const cv = DCT_COS[v];
      for (let u = 0; u < 8; u++) {
        let s = 0;
        for (let y = 0; y < 32; y++) s += tmp[y * 8 + u] * cv[y];
        dct[v * 8 + u] = s;
        if (v !== 0 || u !== 0) ac.push(s);
      }
    }
    ac.sort((a, b) => a - b);
    const med = ac[31];
    let pHex = '', nibble = 0, bit = 0;
    for (let i = 0; i < 64; i++) {
      nibble = (nibble << 1) | (i === 0 ? 0 : (dct[i] > med ? 1 : 0));
      if (++bit === 4) { pHex += nibble.toString(16); nibble = 0; bit = 0; }
    }
    return pHex;
  }

  function hashFrameFromCanvas(srcCanvas, w, h) {
    // 1. dHash (9x8) + horizontally mirrored dHashFlip (catches flipped selfies/re-uploads)
    _dCtx.drawImage(srcCanvas, 0, 0, w, h, 0, 0, 9, 8);
    const dd = _dCtx.getImageData(0, 0, 9, 8).data;
    let dHex = '', dfHex = '', n1 = 0, n2 = 0, bit = 0;
    for (let y = 0; y < 8; y++) {
      for (let x = 0; x < 8; x++) {
        const i1 = (y * 9 + x) * 4, i2 = (y * 9 + x + 1) * 4;
        const g1 = dd[i1] * 0.299 + dd[i1+1] * 0.587 + dd[i1+2] * 0.114;
        const g2 = dd[i2] * 0.299 + dd[i2+1] * 0.587 + dd[i2+2] * 0.114;
        n1 = (n1 << 1) | (g1 > g2 ? 1 : 0);
        // Mirrored x: right-to-left comparison
        const mx = 7 - x;
        const m1 = (y * 9 + mx + 1) * 4, m2 = (y * 9 + mx) * 4;
        const mg1 = dd[m1] * 0.299 + dd[m1+1] * 0.587 + dd[m1+2] * 0.114;
        const mg2 = dd[m2] * 0.299 + dd[m2+1] * 0.587 + dd[m2+2] * 0.114;
        n2 = (n2 << 1) | (mg1 > mg2 ? 1 : 0);
        if (++bit === 4) { dHex += n1.toString(16); dfHex += n2.toString(16); n1 = 0; n2 = 0; bit = 0; }
      }
    }

    // 2. Full-frame pHash (32x32 -> 8x8 DCT)
    _pCtx.drawImage(srcCanvas, 0, 0, w, h, 0, 0, 32, 32);
    const pHex = computePhashFrom32(_pCtx.getImageData(0, 0, 32, 32).data);

    // 3. Center-square-crop pHash (catches 16:9 landscape cropped to 9:16 Reels/Stories)
    const sq = Math.min(w, h);
    const sx = Math.floor((w - sq) / 2), sy = Math.floor((h - sq) / 2);
    _pCtx.drawImage(srcCanvas, sx, sy, sq, sq, 0, 0, 32, 32);
    const cpHex = computePhashFrom32(_pCtx.getImageData(0, 0, 32, 32).data);

    // 4. 64-bin RGB histogram + Laplacian sharpness + mean brightness & contrast (pocket/dark detection)
    _cCtx.drawImage(srcCanvas, 0, 0, w, h, 0, 0, 64, 64);
    const cd = _cCtx.getImageData(0, 0, 64, 64).data;
    const bins = new Uint16Array(64), gray = new Float32Array(4096);
    let lSum = 0, lSum2 = 0;
    for (let i = 0; i < 4096; i++) {
      const r = cd[i*4], g = cd[i*4+1], b = cd[i*4+2];
      bins[((r >> 6) << 4) | ((g >> 6) << 2) | (b >> 6)]++;
      const gv = r * 0.299 + g * 0.587 + b * 0.114;
      gray[i] = gv;
      lSum += gv; lSum2 += gv * gv;
    }
    const luma = lSum / 4096;
    const lumaStd = Math.sqrt(Math.max(0, (lSum2 / 4096) - luma * luma));

    let sum = 0, sum2 = 0, n = 62 * 62;
    for (let y = 1; y < 63; y++) {
      const row = y * 64;
      for (let x = 1; x < 63; x++) {
        const lap = 4 * gray[row + x] - gray[row - 64 + x] - gray[row + 64 + x] - gray[row + x - 1] - gray[row + x + 1];
        sum += lap; sum2 += lap * lap;
      }
    }
    const mean = sum / n;
    const sharpness = Math.max(0.1, (sum2 / n) - mean * mean);
    return { dhash: dHex, dhashFlip: dfHex, phash: pHex, centerPhash: cpHex, colour: bins, sharpness, luma, lumaStd };
  }

  function seekVideo(v, t, timeoutMs = 4500) {
    return new Promise((resolve) => {
      let settled = false;
      const done = (ok) => { if (!settled) { settled = true; clearTimeout(timer); v.onseeked = null; v.onerror = null; resolve(ok); } };
      const timer = setTimeout(() => done(false), timeoutMs);
      v.onseeked = () => done(true);
      v.onerror = () => done(false);
      try { v.currentTime = Math.max(0, Math.min(t, Math.max(0, (v.duration || 0) - 0.05))); }
      catch (e) { done(false); }
    });
  }

  async function fingerprintVideo(file, fastLiveMode) {
    const [ehash, taken] = await Promise.all([partialHash(file), parseMp4CreationTime(file)]);
    const url = URL.createObjectURL(file);
    const v = _decVid;

    try {
      const loaded = await new Promise((resolve) => {
        let settled = false;
        const done = (ok) => { if (!settled) { settled = true; clearTimeout(timer); v.onloadeddata = null; v.onerror = null; resolve(ok); } };
        const timer = setTimeout(() => done(false), 7000);
        v.onloadeddata = () => done(true);
        v.onerror = () => done(false);
        v.src = url;
        v.load();
      });

      if (!loaded || !v.videoWidth || !v.videoHeight) {
        return {
          ehash, taken, w: 0, h: 0, duration: 0, bitrate: 0, frames: [],
          sharpness: 0, luma: 128, lumaStd: 50, thumbUrl: '', unsupported: true,
          isLivePhoto: false, junkReason: ''
        };
      }

      const dur = isFinite(v.duration) && v.duration > 0 ? v.duration : 0;
      const isLivePhoto = /\.mov$/i.test(file.name) && dur > 0 && dur < 3.5;
      const w = v.videoWidth, h = v.videoHeight;
      const bitrate = dur > 0 ? Math.round((file.size * 8) / dur) : 0;

      const sw = Math.min(320, w), sh = Math.max(1, Math.round(h * sw / w));
      if (_workCan.width !== sw || _workCan.height !== sh) { _workCan.width = sw; _workCan.height = sh; }

      // Fast-path for <3.5s Live Photo .MOVs when grouped separately: 1 thumbnail frame only (~6x faster & less RAM)
      if (isLivePhoto && fastLiveMode) {
        await seekVideo(v, dur * 0.45);
        _workCtx.drawImage(v, 0, 0, sw, sh);
        _stripCtx.fillStyle = '#111';
        _stripCtx.fillRect(0, 0, 480, 110);
        const scale = Math.max(480 / sw, 110 / sh);
        const dw = sw * scale, dh = sh * scale;
        _stripCtx.drawImage(_workCan, (480 - dw) / 2, (110 - dh) / 2, dw, dh);
        return {
          ehash, taken, w, h, duration: dur, bitrate, frames: [],
          sharpness: 0, luma: 128, lumaStd: 50,
          thumbUrl: _stripCan.toDataURL('image/jpeg', 0.72),
          unsupported: false, isLivePhoto: true, junkReason: ''
        };
      }

      // Adaptive sampling: up to 10 frames (every ~2s for short clips, 10 evenly spaced for longer clips)
      let times;
      if (dur < 2.5) {
        times = [dur * 0.15, dur * 0.5, dur * 0.85];
      } else if (dur <= 20) {
        const count = Math.min(10, Math.max(4, Math.floor(dur / 2) + 1));
        times = Array.from({ length: count }, (_, i) => dur * (0.06 + 0.88 * (i / (count - 1))));
      } else {
        times = Array.from({ length: 10 }, (_, i) => dur * (0.06 + 0.88 * (i / 9)));
      }

      _stripCtx.fillStyle = '#111';
      _stripCtx.fillRect(0, 0, 480, 110);
      const stripSlots = times.length >= 4
        ? [0, Math.floor(times.length / 3), Math.floor(times.length * 2 / 3), times.length - 1]
        : times.map((_, i) => i);
      const cellW = Math.floor(480 / stripSlots.length);

      const frames = [];
      let sharpSum = 0, lumaSum = 0, stdSum = 0;
      for (let i = 0; i < times.length; i++) {
        if (!(await seekVideo(v, times[i]))) continue;
        _workCtx.drawImage(v, 0, 0, sw, sh);
        const fh = hashFrameFromCanvas(_workCan, sw, sh);
        fh.t = times[i];
        frames.push(fh);
        sharpSum += fh.sharpness;
        lumaSum += fh.luma;
        stdSum += fh.lumaStd;

        const slotIdx = stripSlots.indexOf(i);
        if (slotIdx >= 0) {
          const scale = Math.max(cellW / sw, 110 / sh);
          const dw = sw * scale, dh = sh * scale;
          const dx = slotIdx * cellW + (cellW - dw) / 2, dy = (110 - dh) / 2;
          _stripCtx.save();
          _stripCtx.beginPath(); _stripCtx.rect(slotIdx * cellW, 0, cellW - 1, 110); _stripCtx.clip();
          _stripCtx.drawImage(_workCan, dx, dy, dw, dh);
          _stripCtx.restore();
        }
      }

      const nF = frames.length;
      const avgSharp = nF ? Math.round((sharpSum / nF) * 10) / 10 : 0;
      const avgLuma = nF ? lumaSum / nF : 128;
      const avgStd = nF ? stdSum / nF : 50;
      let junkReason = '';
      if (nF > 0 && !isLivePhoto) {
        if (avgLuma < 18 && avgStd < 12) junkReason = 'Dark / pocket clip';
        else if (avgSharp < 10 && avgStd < 22) junkReason = 'Very blurry / blank';
      }

      return {
        ehash, taken, w, h, duration: dur, bitrate, frames,
        sharpness: avgSharp, luma: avgLuma, lumaStd: avgStd,
        thumbUrl: nF ? _stripCan.toDataURL('image/jpeg', 0.72) : '',
        unsupported: nF === 0, isLivePhoto, junkReason
      };
    } finally {
      v.pause(); v.removeAttribute('src'); v.load();
      URL.revokeObjectURL(url);
    }
  }

  // ---- Similarity & Categorized Grouping ----
  function hammingHex(a, b) {
    if (!a || !b || a.length < 16 || b.length < 16) return 64;
    let n = 0;
    for (let i = 0; i < 16; i++) {
      let x = parseInt(a[i], 16) ^ parseInt(b[i], 16);
      while (x) { n += x & 1; x >>= 1; }
    }
    return n;
  }
  function histIntersection(a, b) {
    if (!a || !b || a.length < 64 || b.length < 64) return 0;
    let s = 0, ta = 0;
    for (let i = 0; i < 64; i++) { s += Math.min(a[i], b[i]); ta += a[i]; }
    return ta ? s / ta : 0;
  }
  function frameSim(fa, fb, algo) {
    if (algo === 'colour') return histIntersection(fa.colour, fb.colour);
    return hammingHex(fa[algo === 'phash' ? 'phash' : 'dhash'], fb[algo === 'phash' ? 'phash' : 'dhash']);
  }
  function isFrameMatch(score, algo, thr) {
    return algo === 'colour' ? score >= thr : score <= thr;
  }
  function scoreToPct(score, algo) {
    return algo === 'colour' ? Math.round(score * 100) : Math.max(0, Math.round((64 - score) / 64 * 100));
  }

  function compareVideos(a, b, algo, thr, detectTrim, burstSec) {
    // 1. Exact copy (instant)
    if (a.size === b.size && a.ehash && a.ehash === b.ehash) return { match: true, type: 'exact', pct: 100 };
    if (!a.frames.length || !b.frames.length) return { match: false };

    const durDiff = Math.abs(a.duration - b.duration);
    const maxDur = Math.max(a.duration, b.duration, 1);
    const sameLen = durDiff <= Math.max(2.0, maxDur * 0.12);

    // 2. Aligned same-length comparison (re-encoded, mirrored, or cropped 16:9<->9:16)
    if (sameLen && a.frames.length === b.frames.length) {
      const scores = a.frames.map((fa, i) => frameSim(fa, b.frames[i], algo)).sort((x, y) => x - y);
      const med = scores[Math.floor(scores.length / 2)];
      if (isFrameMatch(med, algo, thr)) return { match: true, type: 'reencode', pct: scoreToPct(med, algo) };

      // Mirrored dHash check (flipped selfie / re-upload)
      const flipScores = a.frames.map((fa, i) => hammingHex(fa.dhash, b.frames[i].dhashFlip)).sort((x, y) => x - y);
      const medFlip = flipScores[Math.floor(flipScores.length / 2)];
      if (medFlip <= 8) return { match: true, type: 'mirrored', pct: scoreToPct(medFlip, 'dhash') };

      // Center-crop pHash check (16:9 landscape cropped to 9:16 portrait or vice-versa)
      const diffAspect = a.w && b.w && Math.abs((a.w / a.h) - (b.w / b.h)) > 0.25;
      if (diffAspect) {
        const cropScores = a.frames.map((fa, i) => hammingHex(fa.centerPhash, b.frames[i].centerPhash)).sort((x, y) => x - y);
        const medCrop = cropScores[Math.floor(cropScores.length / 2)];
        if (medCrop <= 10) return { match: true, type: 'cropped', pct: scoreToPct(medCrop, 'phash') };
      }
    }

    // 3. Trimmed / overlapping sub-clip detection
    if (detectTrim) {
      const shorter = a.frames.length <= b.frames.length ? a.frames : b.frames;
      const longer = a.frames.length <= b.frames.length ? b.frames : a.frames;
      let hits = 0; const bestScores = [];
      for (const sf of shorter) {
        let best = algo === 'colour' ? 0 : 64;
        for (const lf of longer) {
          const sc = frameSim(sf, lf, algo);
          if (algo === 'colour' ? sc > best : sc < best) best = sc;
        }
        bestScores.push(best);
        if (isFrameMatch(best, algo, thr)) hits++;
      }
      if (hits >= Math.max(2, Math.ceil(shorter.length * 0.5))) {
        bestScores.sort((x, y) => x - y);
        const med = bestScores[Math.floor(bestScores.length / 2)];
        return { match: true, type: sameLen ? 'reencode' : 'trim', pct: scoreToPct(med, algo) };
      }
    }

    // 4. Multi-take burst (within burstSec + loose visual similarity)
    if (burstSec > 0 && a.taken > 0 && b.taken > 0 && Math.abs(a.taken - b.taken) <= burstSec) {
      const loose = ALGOS[algo].burst;
      let best = algo === 'colour' ? 0 : 64;
      for (const fa of a.frames) {
        for (const fb of b.frames) {
          const sc = frameSim(fa, fb, algo);
          if (algo === 'colour' ? sc > best : sc < best) best = sc;
        }
      }
      if (isFrameMatch(best, algo, loose)) return { match: true, type: 'burst', pct: scoreToPct(best, algo) };
    }
    return { match: false };
  }

  function pickKeeper(ids) {
    let best = ids[0];
    for (const id of ids) {
      const a = items.get(id), b = items.get(best);
      const ra = (a.w || 0) * (a.h || 0), rb = (b.w || 0) * (b.h || 0);
      if (ra !== rb) { if (ra > rb) best = id; continue; }
      if (a.duration > b.duration * 1.15) { best = id; continue; }
      if (b.duration > a.duration * 1.15) continue;
      if ((a.bitrate || 0) > (b.bitrate || 0) * 1.05) { best = id; continue; }
      if ((b.bitrate || 0) > (a.bitrate || 0) * 1.05) continue;
      if ((a.sharpness || 0) > (b.sharpness || 0)) best = id;
    }
    return best;
  }

  function classifyGroup(members, keeper, algo, thr, detectTrim, burstSec) {
    const kf = items.get(keeper);
    const types = new Set();
    for (const id of members) {
      if (id === keeper) continue;
      const cmp = compareVideos(items.get(id), kf, algo, thr, detectTrim, burstSec);
      if (cmp.type) types.add(cmp.type);
    }
    if (types.has('exact') || types.has('reencode')) return 'exact';
    if (types.has('trim') || types.has('cropped') || types.has('mirrored')) return 'trim';
    return 'burst';
  }

  function computeGroups(resetOrder = false) {
    if (resetOrder) groupOrder = [];
    const algo = $('#vd-algo').value;
    const thr = parseFloat($('#vd-threshold').value);
    const detectTrim = $('#vd-trim-match').checked;
    const burstSec = $('#vd-burst').checked ? 180 : 0;
    const groupLive = $('#vd-group-live')?.checked;

    const allIds = [...items.keys()];
    lastLivePhotos = groupLive ? allIds.filter(id => items.get(id).isLivePhoto) : [];
    const liveSet = new Set(lastLivePhotos);
    const ids = allIds.filter(id => !liveSet.has(id));
    const parent = {};
    ids.forEach(id => parent[id] = id);
    const find = x => { while (parent[x] !== x) { parent[x] = parent[parent[x]]; x = parent[x]; } return x; };

    for (let i = 0; i < ids.length; i++) {
      for (let j = i + 1; j < ids.length; j++) {
        if (compareVideos(items.get(ids[i]), items.get(ids[j]), algo, thr, detectTrim, burstSec).match) {
          const ra = find(ids[i]), rb = find(ids[j]);
          if (ra !== rb) parent[ra] = rb;
        }
      }
    }

    const buckets = {};
    ids.forEach(id => { const r = find(id); (buckets[r] ||= []).push(id); });
    const groups = [], inGroup = new Set();
    for (const members of Object.values(buckets)) {
      if (members.length < 2) continue;
      members.forEach(m => inGroup.add(m));
      const keeper = pickKeeper(members);
      groups.push({ keeper, members, category: classifyGroup(members, keeper, algo, thr, detectTrim, burstSec) });
    }
    // Order: Exact/Re-encode first, then Trimmed/Cropped, then Multi-take, largest first within category
    const catRank = { exact: 0, trim: 1, burst: 2 };
    groups.sort((a, b) => (catRank[a.category] - catRank[b.category]) || (b.members.length - a.members.length));

    const withAnchor = groups.map(g => {
      let anchor = g.members.find(id => groupOrder.includes(id));
      if (!anchor) { anchor = g.members[0]; groupOrder.push(anchor); }
      return { g, anchor };
    });
    withAnchor.sort((a, b) => groupOrder.indexOf(a.anchor) - groupOrder.indexOf(b.anchor));
    lastGroups = withAnchor.map(x => x.g);

    const remainingSingles = ids.filter(id => !inGroup.has(id));
    lastJunk = remainingSingles.filter(id => !!items.get(id).junkReason);
    const junkSet = new Set(lastJunk);
    lastSingles = remainingSingles.filter(id => !junkSet.has(id));
    render();
  }

  // ---- Filter Pills & Stats ----
  function renderFilters() {
    const el = $('#vd-filters');
    if (!el) return;
    if (!items.size) { el.style.display = 'none'; return; }

    const exactCnt = lastGroups.filter(g => g.category === 'exact').length;
    const trimCnt  = lastGroups.filter(g => g.category === 'trim').length;
    const burstCnt = lastGroups.filter(g => g.category === 'burst').length;
    let largeCnt = 0, portCnt = 0, landCnt = 0;
    items.forEach(it => {
      if (it.size >= 100 * 1048576) largeCnt++;
      if (it.w && it.h) { if (it.h > it.w) portCnt++; else landCnt++; }
    });

    const pills = [
      ['all', `All (${items.size})`],
      exactCnt ? ['exact', `Exact & Re-encoded (${exactCnt} grp${exactCnt===1?'':'s'})`] : null,
      trimCnt  ? ['trim', `Trimmed / Cropped (${trimCnt} grp${trimCnt===1?'':'s'})`] : null,
      burstCnt ? ['burst', `Multi-Take (${burstCnt} grp${burstCnt===1?'':'s'})`] : null,
      lastLivePhotos.length ? ['live', `Live Photos (${lastLivePhotos.length})`] : null,
      lastJunk.length ? ['junk', `Pocket / Junk (${lastJunk.length})`] : null,
      largeCnt ? ['large', `Large >100 MB (${largeCnt})`] : null,
      portCnt  ? ['portrait', `Portrait 9:16 (${portCnt})`] : null,
      landCnt  ? ['landscape', `Landscape 16:9 (${landCnt})`] : null,
      lastSingles.length ? ['singles', `Singles (${lastSingles.length})`] : null,
    ].filter(Boolean);

    if (!pills.some(([k]) => k === activeFilter)) activeFilter = 'all';
    el.style.display = 'flex';
    el.innerHTML = pills.map(([k, label]) =>
      `<button type="button" class="vd-pill${activeFilter === k ? ' active' : ''}" data-filter="${k}">${esc(label)}</button>`
    ).join('');
    el.querySelectorAll('.vd-pill').forEach(btn => btn.addEventListener('click', () => {
      activeFilter = btn.dataset.filter;
      render();
    }));
  }

  function renderStats() {
    updateTabBadge();
    const bar = $('#vd-stats');
    const totalCount = items.size;
    if (!totalCount) {
      bar.style.display = 'none';
      $('#vd-clear-list').style.display = 'none';
      return;
    }
    $('#vd-clear-list').style.display = 'inline-block';
    let totalBytes = 0, dupBytes = 0, dupCount = 0, liveBytes = 0, junkBytes = 0;
    items.forEach(it => totalBytes += it.size);
    lastGroups.forEach(g => g.members.forEach(id => { if (id !== g.keeper) { dupCount++; dupBytes += items.get(id).size; } }));
    lastLivePhotos.forEach(id => liveBytes += items.get(id).size);
    lastJunk.forEach(id => junkBytes += items.get(id).size);
    const saveBytes = dupBytes + liveBytes + junkBytes;
    const saveCount = dupCount + lastLivePhotos.length + lastJunk.length;
    bar.style.display = 'flex';
    bar.innerHTML = `<span><strong>${totalCount}</strong> local video${totalCount===1?'':'s'} (<strong>${fmtBytes(totalBytes)}</strong>) · <strong>${lastGroups.length}</strong> group${lastGroups.length===1?'':'s'}`
      + (lastLivePhotos.length ? ` · <strong>${lastLivePhotos.length}</strong> Live Photo${lastLivePhotos.length===1?'':'s'}` : '')
      + (lastJunk.length ? ` · <strong>${lastJunk.length}</strong> Pocket/Junk` : '')
      + ` · <strong>${lastSingles.length}</strong> single${lastSingles.length===1?'':'s'}</span>`
      + (saveCount ? `<span style="color:#166534;font-weight:600">Potential savings: ${fmtBytes(saveBytes)} (${saveCount} clip${saveCount===1?'':'s'})</span>` : `<span class="note">No duplicates at current threshold</span>`);
  }

  function updateBulkBtn() {
    const btn = $('#vd-act-checked');
    const checked = [...document.querySelectorAll('#vd-results .vd-pick:checked')];
    if (!checked.length) { btn.style.display = 'none'; return; }
    let bytes = 0;
    checked.forEach(c => { const it = items.get(c.dataset.id); if (it) bytes += it.size; });
    btn.style.display = 'inline-block';
    btn.textContent = (dirHandle ? 'Move checked to trash' : 'Export trash script') + ` (${checked.length} · ${fmtBytes(bytes)})`;
  }

  function cardHtml(id, isKeeper, withCheckbox, keeperItem, isChecked) {
    const it = items.get(id);
    const algo = $('#vd-algo').value, thr = parseFloat($('#vd-threshold').value);
    const detectTrim = $('#vd-trim-match').checked, burstSec = $('#vd-burst').checked ? 180 : 0;

    let badges = '';
    if (isKeeper) badges += '<span class="badge">Suggested keeper</span>';
    if (it.isLivePhoto) badges += '<span class="badge trim">Live Photo .MOV</span>';
    if (it.junkReason) badges += `<span class="badge junk">${esc(it.junkReason)}</span>`;
    if (it.unsupported) badges += '<span class="badge warn" title="Codec not playable in this browser — matched by exact hash only">Codec unsupported</span>';
    if (!isKeeper && keeperItem) {
      const cmp = compareVideos(it, keeperItem, algo, thr, detectTrim, burstSec);
      if (cmp.type === 'exact') badges += '<span class="badge exact">Exact copy</span>';
      else if (cmp.type === 'reencode') badges += `<span class="badge exact">Re-encoded · ${cmp.pct}%</span>`;
      else if (cmp.type === 'cropped') badges += `<span class="badge trim">Cropped 9:16/16:9 · ${cmp.pct}%</span>`;
      else if (cmp.type === 'mirrored') badges += `<span class="badge trim">Mirrored · ${cmp.pct}%</span>`;
      else if (cmp.type === 'trim') badges += `<span class="badge trim">Trimmed / overlap · ${cmp.pct}%</span>`;
      else if (cmp.type === 'burst') badges += `<span class="badge match">Multi-take · ${cmp.pct}%</span>`;
      else badges += '<span class="badge match">Grouped via chain</span>';
    }
    const rt = resTag(it.w, it.h), takenStr = fmtDate(it.taken);
    const brStr = it.bitrate ? (it.bitrate / 1e6).toFixed(1) + ' Mbps' : '';
    return `<div class="card vd-card${isKeeper ? ' keeper' : ''}" data-id="${esc(id)}">
      <div class="vd-filmwrap" data-id="${esc(id)}">
        ${it.thumbUrl ? `<img src="${it.thumbUrl}" alt="${esc(it.name)}" loading="lazy" decoding="async">` : `<div class="vd-novid">No preview<br>(${esc(it.name.split('.').pop().toUpperCase())})</div>`}
        ${rt ? `<span class="vd-res-pill">${esc(rt)}</span>` : ''}
        ${it.duration ? `<span class="vd-dur-pill">${fmtDur(it.duration)}</span>` : ''}
        <div class="vd-play-icon">▶</div>
      </div>
      ${withCheckbox ? `<label class="pickline"><input type="checkbox" class="vd-pick" data-id="${esc(id)}"${isChecked ? ' checked' : ''}> Mark for trash</label>` : ''}
      <div class="meta"><strong>${esc(it.name)}</strong><br>${it.w ? it.w + '×' + it.h + ' · ' : ''}${fmtBytes(it.size)}${brStr ? ' · ' + brStr : ''}
        ${takenStr ? `<br><span style="color:#777">🕒 ${esc(takenStr)}</span>` : ''}
        ${badges ? '<br>' + badges : ''}
      </div>
      <div class="row" style="margin:8px 0 0;margin-top:auto">
        <button class="del-one vd-del-one" data-id="${esc(id)}">${dirHandle ? 'Trash' : 'Remove / Script'}</button>
      </div>
    </div>`;
  }

  function render(checkedMap) {
    renderStats();
    renderFilters();
    const box = $('#vd-results');
    if (!items.size) { box.innerHTML = ''; updateBulkBtn(); return; }

    let html = '';
    const f = activeFilter;

    // Flat property filters (Large >100 MB, Portrait, Landscape)
    if (f === 'large' || f === 'portrait' || f === 'landscape') {
      const matched = [...items.keys()].filter(id => {
        const it = items.get(id);
        if (f === 'large') return it.size >= 100 * 1048576;
        if (f === 'portrait') return it.w && it.h && it.h > it.w;
        return it.w && it.h && it.w >= it.h;
      }).sort((a, b) => items.get(b).size - items.get(a).size);
      const label = f === 'large' ? 'Large videos (>100 MB)' : (f === 'portrait' ? 'Portrait videos (9:16)' : 'Landscape videos (16:9)');
      const totB = matched.reduce((s, id) => s + items.get(id).size, 0);
      html += `<div class="group">
        <h3 style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
          <span>${label} — ${matched.length} video${matched.length===1?'':'s'}</span>
          <span class="note">${fmtBytes(totB)} total · sorted largest first</span>
        </h3>
        <div class="grid">${matched.map(id => {
          const chk = (checkedMap && id in checkedMap) ? checkedMap[id] : false;
          return cardHtml(id, false, true, null, chk);
        }).join('')}</div>
        <div class="row"><button class="vd-del-group">${dirHandle ? 'Move checked to trash' : 'Export script for checked'}</button></div>
      </div>`;
    } else {
      // 1. Live Photos group
      if (lastLivePhotos.length && (f === 'all' || f === 'live')) {
        const liveBytes = lastLivePhotos.reduce((s, id) => s + items.get(id).size, 0);
        html += `<div class="group" data-live="1" style="border-color:#c4b5fd;background:#faf5ff">
          <h3 style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
            <span>Live Photos (&lt;3.5s .MOV companions) — ${lastLivePhotos.length} clip${lastLivePhotos.length===1?'':'s'}</span>
            <span class="note">${fmtBytes(liveBytes)} total · pre-checked for easy cleanup</span>
          </h3>
          <div class="grid">${lastLivePhotos.map(id => {
            const chk = (checkedMap && id in checkedMap) ? checkedMap[id] : true;
            return cardHtml(id, false, true, null, chk);
          }).join('')}</div>
          <div class="row">
            <button class="vd-del-group danger">${dirHandle ? 'Move checked Live Photos to trash' : 'Export trash script for checked Live Photos'}</button>
            <span class="note">All Live Photo .MOVs are pre-checked. Uncheck any you want to keep, or click to preview.</span>
          </div>
        </div>`;
      }

      // 2. Pocket / Dark / Blurry Junk group
      if (lastJunk.length && (f === 'all' || f === 'junk')) {
        const junkBytes = lastJunk.reduce((s, id) => s + items.get(id).size, 0);
        html += `<div class="group" data-junk="1" style="border-color:#fcd34d;background:#fffbeb">
          <h3 style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
            <span>Pocket / Dark / Blurry Clips — ${lastJunk.length} clip${lastJunk.length===1?'':'s'}</span>
            <span class="note">${fmtBytes(junkBytes)} total · pre-checked for cleanup</span>
          </h3>
          <div class="grid">${lastJunk.map(id => {
            const chk = (checkedMap && id in checkedMap) ? checkedMap[id] : true;
            return cardHtml(id, false, true, null, chk);
          }).join('')}</div>
          <div class="row">
            <button class="vd-del-group danger">${dirHandle ? 'Move checked junk clips to trash' : 'Export trash script for checked junk'}</button>
            <span class="note">Auto-detected dark/lens-covered or severely blurry clips. Click any clip to verify before trashing.</span>
          </div>
        </div>`;
      }

      // 3. Duplicate Groups (Exact & Re-encoded, Trimmed/Cropped, Multi-Take)
      const visGroups = lastGroups.map((g, gi) => ({ g, gi })).filter(({ g }) =>
        f === 'all' || f === g.category
      );
      if (!visGroups.length && f === 'all' && !lastLivePhotos.length && !lastJunk.length) {
        html += `<p class="note">No near-duplicate videos found at this threshold (${lastSingles.length} single${lastSingles.length===1?'':'s'}). Try Loose or enable Multi-take burst.</p>`;
      } else {
        const catLabels = { exact: 'Exact / Re-encoded', trim: 'Trimmed / Cropped / Mirrored', burst: 'Multi-Take / Same Scene' };
        html += visGroups.map(({ g, gi }) => {
          const kf = items.get(g.keeper), doneOne = g.members.length === 1;
          const groupSavings = g.members.reduce((s, id) => s + (id === g.keeper ? 0 : items.get(id).size), 0);
          const cards = g.members.map(id => {
            const isK = id === g.keeper;
            const chk = (checkedMap && id in checkedMap) ? checkedMap[id] : (!isK);
            return cardHtml(id, isK, !doneOne, kf, chk);
          }).join('');
          const catBadge = `<span class="badge ${g.category === 'exact' ? 'exact' : (g.category === 'trim' ? 'trim' : 'match')}" style="margin-left:6px;vertical-align:middle">${catLabels[g.category] || 'Similar'}</span>`;
          const heading = doneOne
            ? `Group ${gi+1} — ✓ Done (1 keeper left)`
            : `Group ${gi+1} — ${g.members.length} videos ${catBadge}`;
          return `<div class="group" data-gi="${gi}">
            <h3 style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap"><span>${heading}</span>${!doneOne ? `<span class="note">Extra copies: ${fmtBytes(groupSavings)}</span>` : ''}</h3>
            <div class="grid">${cards}</div>
            ${doneOne
              ? `<div class="row"><span class="note">All duplicates removed from this group. Click <strong>Regroup</strong> anytime to tidy up.</span></div>`
              : `<div class="row"><button class="vd-del-group">${dirHandle ? 'Move checked in group to trash' : 'Export script for checked'}</button><span class="note">Click any filmstrip to play &amp; compare side-by-side.</span></div>`}
          </div>`;
        }).join('');
      }

      // 4. Singles
      if (lastSingles.length && (f === 'all' || f === 'singles')) {
        html += `<div class="group" data-singles="1">
          <h3>Singles — ${lastSingles.length} unique video${lastSingles.length===1?'':'s'}</h3>
          <div class="grid">${lastSingles.map(id => {
            const chk = (checkedMap && id in checkedMap) ? checkedMap[id] : false;
            return cardHtml(id, false, true, null, chk);
          }).join('')}</div>
          <div class="row"><button class="vd-del-group">${dirHandle ? 'Move checked singles to trash' : 'Export script for checked singles'}</button></div>
        </div>`;
      }
    }

    box.innerHTML = html;
    updateBulkBtn();
    box.querySelectorAll('.vd-pick').forEach(cb => cb.addEventListener('change', updateBulkBtn));
    box.querySelectorAll('.vd-del-group').forEach(btn => btn.addEventListener('click', async e => {
      const grp = e.target.closest('.group');
      const ids = [...grp.querySelectorAll('.vd-pick:checked')].map(c => c.dataset.id);
      await handleTrashOrScript(ids);
    }));
    box.querySelectorAll('.vd-del-one').forEach(btn => btn.addEventListener('click', async e => {
      await handleTrashOrScript([e.target.dataset.id]);
    }));
  }

  // ---- Folder Trash & Safe Script Export ----
  async function moveFileToTrashDir(it) {
    const trashDir = await dirHandle.getDirectoryHandle('_TripKeepers_Trash', { create: true });
    if (it.handle && typeof it.handle.move === 'function') {
      await it.handle.move(trashDir, it.name);
      return { name: it.name, item: it };
    }
    const dstHandle = await trashDir.getFileHandle(it.name, { create: true });
    const writable = await dstHandle.createWritable();
    await it.file.stream().pipeTo(writable);
    await dirHandle.removeEntry(it.name);
    return { name: it.name, item: it };
  }

  async function undoLastTrash() {
    if (!dirHandle || !trashedStack.length) return;
    const batch = trashedStack.pop();
    $('#vd-status').textContent = `Restoring ${batch.length} video(s) from _TripKeepers_Trash…`;
    const trashDir = await dirHandle.getDirectoryHandle('_TripKeepers_Trash', { create: false });
    let ok = 0;
    for (const entry of batch) {
      try {
        const th = await trashDir.getFileHandle(entry.name);
        if (typeof th.move === 'function') await th.move(dirHandle, entry.name);
        else {
          const f = await th.getFile();
          const dh = await dirHandle.getFileHandle(entry.name, { create: true });
          const w = await dh.createWritable();
          await f.stream().pipeTo(w);
          await trashDir.removeEntry(entry.name);
        }
        entry.item.handle = await dirHandle.getFileHandle(entry.name);
        entry.item.file = await entry.item.handle.getFile();
        items.set(entry.item.id, entry.item);
        ok++;
      } catch (e) {}
    }
    computeGroups(false);
    $('#vd-status').textContent = `Restored ${ok} video(s) from _TripKeepers_Trash.`;
  }

  function stripFromUI(removedIds) {
    const checkedMap = {};
    document.querySelectorAll('#vd-results .vd-pick').forEach(c => { checkedMap[c.dataset.id] = c.checked; });
    const rem = new Set(removedIds);
    rem.forEach(id => { items.delete(id); delete checkedMap[id]; });
    lastGroups = lastGroups.map(g => {
      const members = g.members.filter(m => !rem.has(m));
      if (!members.length) return null;
      return { keeper: members.includes(g.keeper) ? g.keeper : pickKeeper(members), members, category: g.category };
    }).filter(Boolean);
    lastSingles = lastSingles.filter(id => !rem.has(id));
    lastLivePhotos = lastLivePhotos.filter(id => !rem.has(id));
    lastJunk = lastJunk.filter(id => !rem.has(id));
    render(checkedMap);
  }

  function openScriptModal(ids) {
    pendingScriptNames = ids.map(id => items.get(id)?.name).filter(Boolean);
    if (!pendingScriptNames.length) return;
    $('#vd-script-title').textContent = `Move ${pendingScriptNames.length} duplicate video${pendingScriptNames.length===1?'':'s'} to _TripKeepers_Trash`;
    $('#vd-script-box').value = buildPs1Script(pendingScriptNames);
    $('#vd-scriptdlg').showModal();
  }
  function buildPs1Script(names) {
    const lines = [
      '# TripKeepers Video Dedup — Safe Move to _TripKeepers_Trash (Windows PowerShell)',
      '# Run inside your video folder: powershell -ExecutionPolicy Bypass -File .\\tripkeepers-cleanup.ps1',
      '$trash = Join-Path (Get-Location) "_TripKeepers_Trash"',
      'New-Item -ItemType Directory -Force -Path $trash | Out-Null', ''
    ];
    for (const n of names) {
      const safe = n.replace(/'/g, "''");
      lines.push(`if (Test-Path -LiteralPath '${safe}') { Move-Item -LiteralPath '${safe}' -Destination $trash }`);
    }
    lines.push('', 'Write-Host "Done — moved files to _TripKeepers_Trash"');
    return lines.join('\r\n');
  }
  function buildShScript(names) {
    const lines = [
      '#!/usr/bin/env bash',
      '# TripKeepers Video Dedup — Safe Move to _TripKeepers_Trash (macOS / Linux)',
      'mkdir -p "_TripKeepers_Trash"', ''
    ];
    for (const n of names) {
      const safe = n.replace(/'/g, "'\\''");
      lines.push(`[ -f '${safe}' ] && mv -- '${safe}' "_TripKeepers_Trash/"`);
    }
    lines.push('', 'echo "Done — moved files to _TripKeepers_Trash"');
    return lines.join('\n');
  }
  function downloadText(filename, text) {
    const blob = new Blob([text], { type: 'text/plain;charset=utf-8' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob); a.download = filename;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 5000);
  }

  async function handleTrashOrScript(ids) {
    if (!ids || !ids.length) return false;
    if (!dirHandle) { openScriptModal(ids); return false; }
    ids.forEach(id => {
      const card = document.querySelector(`#vd-results .vd-card[data-id="${CSS.escape(id)}"]`);
      if (card) card.classList.add('deleting');
    });
    await new Promise(r => setTimeout(r, 220));
    const moved = [], failed = [];
    for (const id of ids) {
      const it = items.get(id);
      if (!it) continue;
      try { moved.push(await moveFileToTrashDir(it)); }
      catch (err) { failed.push(it.name + ': ' + err.message); }
    }
    if (moved.length) {
      trashedStack.push(moved);
      stripFromUI(moved.map(m => m.item.id));
      const st = $('#vd-status');
      st.textContent = `Moved ${moved.length} video${moved.length===1?'':'s'} to _TripKeepers_Trash/ `;
      const ub = document.createElement('button');
      ub.type = 'button'; ub.className = 'link-btn'; ub.style.fontWeight = '600';
      ub.textContent = `Undo (${moved.length})`;
      ub.addEventListener('click', undoLastTrash);
      st.appendChild(ub);
    }
    if (failed.length) $('#vd-status').textContent = 'Some files could not be moved: ' + failed[0];
    return moved.length > 0;
  }

  // ---- Scanning pipeline (1 sequential reused decoder + GC yield = zero tab crashes) ----
  async function ingestEntries(fileEntries, extraPhotoFiles) {
    if (!fileEntries.length) {
      if (!extraPhotoFiles || !extraPhotoFiles.length) $('#vd-status').textContent = 'No supported video files found.';
      return;
    }
    if (scanning) return;
    scanning = true;
    cancelScan = false;
    const prog = $('#vd-prog'), bar = $('#vd-bar');
    prog.style.display = 'block';
    bar.style.background = '#2563eb';
    bar.style.width = '0%';

    const fastLiveMode = !!$('#vd-group-live')?.checked;
    const total = fileEntries.length;
    const totalBytes = fileEntries.reduce((s, e) => s + (e.file.size || 0), 0);
    let done = 0;
    const t0 = performance.now();

    const updateProg = (curName) => {
      const pct = total ? (done / total) * 100 : 100;
      bar.style.width = pct.toFixed(1) + '%';
      const elapsed = Math.max(0.2, (performance.now() - t0) / 1000);
      const rate = done / elapsed;
      const eta = done >= 2 ? (total - done) / rate : NaN;
      $('#vd-proglabel').textContent = `Fingerprinting ${done} / ${total} local videos (${fmtBytes(totalBytes)})`;
      $('#vd-progeta').textContent = Math.round(pct) + '%' + (isFinite(eta) ? ' · ' + fmtEta(eta) : '');
      $('#vd-progtext').textContent = curName ? `Decoding keyframes: ${curName}` + (done >= 2 ? ` · ${rate.toFixed(1)} videos/s` : '') : '';
    };
    updateProg(fileEntries[0]?.file.name);

    for (let i = 0; i < fileEntries.length && !cancelScan; i++) {
      const entry = fileEntries[i];
      const file = entry.file;
      const id = file.name + '__' + file.size + '__' + file.lastModified;
      if (!items.has(id)) {
        updateProg(file.name);
        const fp = await fingerprintVideo(file, fastLiveMode);
        items.set(id, { id, name: file.name, size: file.size, file, handle: entry.handle || null, ...fp });
      }
      done++;
      updateProg('');
      // Brief yield lets Chrome's GC & hardware decoder release buffers between clips
      if (i % 2 === 1) await new Promise(r => setTimeout(r, 15));
    }

    bar.style.background = '#16a34a';
    bar.style.width = '100%';
    const sec = Math.max(1, Math.round((performance.now() - t0) / 1000));
    $('#vd-proglabel').textContent = `Finished ${total} videos (${fmtBytes(totalBytes)}) in ${sec}s`;
    $('#vd-progeta').textContent = '100% · Complete';
    $('#vd-progtext').textContent = 'Zero bytes uploaded — all fingerprinting ran locally in your browser.';
    scanning = false;
    computeGroups(false);

    const st = $('#vd-status');
    st.textContent = `${lastGroups.length} duplicate group${lastGroups.length===1?'':'s'}`
      + (lastLivePhotos.length ? `, ${lastLivePhotos.length} Live Photo .MOV${lastLivePhotos.length===1?'':'s'}` : '')
      + (lastJunk.length ? `, ${lastJunk.length} Pocket/Junk` : '')
      + `, ${lastSingles.length} single${lastSingles.length===1?'':'s'} — ${items.size} videos total.`;
    if (extraPhotoFiles && extraPhotoFiles.length && window.TripKeepersApp) {
      st.appendChild(document.createTextNode(' '));
      const pb = document.createElement('button');
      pb.type = 'button'; pb.className = 'link-btn'; pb.style.fontWeight = '600';
      pb.textContent = `Also upload ${extraPhotoFiles.length} photo${extraPhotoFiles.length===1?'':'s'} from this folder to Photos tab`;
      pb.addEventListener('click', () => {
        pb.disabled = true;
        window.TripKeepersApp.switchTab('photos');
        window.TripKeepersApp.uploadPhotos(extraPhotoFiles);
      });
      st.appendChild(pb);
    }
  }

  // ---- Synced Comparison Video Lightbox ----
  const dlg = $('#vd-viewer');
  const mainVid = $('#vd-main-vid');
  const cmpVid = $('#vd-compare-vid');
  let vw = { list: [], idx: 0, gi: -1, compare: false };
  let activeUrls = [];
  let viewerDeleting = false;

  function clearViewerUrls() {
    mainVid.pause(); cmpVid.pause();
    mainVid.removeAttribute('src'); mainVid.load();
    cmpVid.removeAttribute('src'); cmpVid.load();
    activeUrls.forEach(u => URL.revokeObjectURL(u));
    activeUrls = [];
  }
  function getSections() {
    const secs = [];
    if (lastLivePhotos.length) secs.push({ gi: -3, list: lastLivePhotos.slice() });
    if (lastJunk.length) secs.push({ gi: -4, list: lastJunk.slice() });
    lastGroups.forEach((g, gi) => secs.push({ gi, list: g.members.slice() }));
    if (lastSingles.length) secs.push({ gi: -2, list: lastSingles.slice() });
    return secs;
  }
  function isMarked(id) {
    const cb = document.querySelector(`#vd-results .vd-pick[data-id="${CSS.escape(id)}"]`);
    return cb ? cb.checked : false;
  }
  function openViewer(id) {
    if (lastLivePhotos.includes(id)) {
      vw = { list: lastLivePhotos.slice(), idx: lastLivePhotos.indexOf(id), gi: -3, compare: false };
    } else if (lastJunk.includes(id)) {
      vw = { list: lastJunk.slice(), idx: lastJunk.indexOf(id), gi: -4, compare: false };
    } else {
      const gi = lastGroups.findIndex(g => g.members.includes(id));
      if (gi >= 0) vw = { list: lastGroups[gi].members.slice(), idx: lastGroups[gi].members.indexOf(id), gi, compare: vw.compare };
      else if (lastSingles.includes(id)) vw = { list: lastSingles.slice(), idx: lastSingles.indexOf(id), gi: -2, compare: false };
      else vw = { list: [id], idx: 0, gi: -1, compare: false };
    }
    showViewer();
    if (!dlg.open) dlg.showModal();
  }
  function closeViewer() {
    clearViewerUrls();
    if (dlg.open) dlg.close();
  }

  function showViewer() {
    clearViewerUrls();
    const id = vw.list[vw.idx];
    const it = items.get(id);
    if (!it) { closeViewer(); return; }

    const isDupGroup = vw.gi >= 0 && lastGroups[vw.gi];
    const isSingles = vw.gi === -2;
    const isLiveSec = vw.gi === -3;
    const isJunkSec = vw.gi === -4;
    const isKeeper = isDupGroup && id === lastGroups[vw.gi].keeper;
    const marked = isMarked(id);
    const canCompare = isDupGroup && !isKeeper;

    const uMain = URL.createObjectURL(it.file);
    activeUrls.push(uMain);
    mainVid.src = uMain;

    const cpane = $('#vd-compare-pane'), mlabel = $('#vd-main-label');
    if (vw.compare && canCompare) {
      const kf = items.get(lastGroups[vw.gi].keeper);
      const uCmp = URL.createObjectURL(kf.file);
      activeUrls.push(uCmp);
      cmpVid.src = uCmp;
      cpane.style.display = 'flex';
      mlabel.style.display = 'block';
      $('#vd-compare-label').textContent = `Keeper: ${kf.name} (${kf.w}×${kf.h} · ${fmtDur(kf.duration)} · ${fmtBytes(kf.size)})`;
      mlabel.textContent = `Current: ${it.name} (${it.w}×${it.h} · ${fmtDur(it.duration)} · ${fmtBytes(it.size)})`;
    } else {
      cpane.style.display = 'none';
      mlabel.style.display = 'none';
    }

    const secs = getSections();
    const secPos = secs.findIndex(s => s.gi === vw.gi);
    $('#vd-vcount').textContent = isDupGroup
      ? `Group ${vw.gi + 1} of ${lastGroups.length} — video ${vw.idx + 1} of ${vw.list.length}`
      : (isLiveSec ? `Live Photos — clip ${vw.idx + 1} of ${vw.list.length}`
      : (isJunkSec ? `Pocket / Junk — clip ${vw.idx + 1} of ${vw.list.length}`
      : (isSingles ? `Singles — video ${vw.idx + 1} of ${vw.list.length}` : `Video ${vw.idx + 1} of ${vw.list.length}`)));
    $('#vd-vgprev').disabled = secPos <= 0;
    $('#vd-vgnext').disabled = secPos < 0 || secPos >= secs.length - 1;
    $('#vd-vprev').disabled = vw.idx === 0;
    $('#vd-vnext').disabled = vw.idx === vw.list.length - 1;
    $('#vd-vkeeper').disabled = !isDupGroup || lastGroups[vw.gi].members.length < 2;
    const hasPick = !!document.querySelector(`#vd-results .vd-pick[data-id="${CSS.escape(id)}"]`);
    $('#vd-vtoggle').disabled = !hasPick;
    $('#vd-vtoggle').textContent = marked ? 'Keep this video (M)' : 'Mark for delete (M)';
    $('#vd-vcompare').disabled = !canCompare;
    $('#vd-vcompare').textContent = (vw.compare && canCompare) ? 'Hide keeper compare (C)' : 'Compare with keeper (C)';
    $('#vd-vdel').textContent = dirHandle ? 'Move to trash now (X)' : 'Export trash script (X)';

    const statusBadge = hasPick ? (marked ? ' · <span class="badge del">Marked for trash</span>' : ' · <span class="badge">Keeping</span>') : '';
    const br = it.bitrate ? ` · ${(it.bitrate / 1e6).toFixed(1)} Mbps` : '';
    $('#vd-vmeta').innerHTML = `<strong>${esc(it.name)}</strong> · ${it.w}×${it.h} · ${fmtDur(it.duration)} · ${fmtBytes(it.size)}${br}`
      + (it.taken ? ` · 🕒 ${esc(fmtDate(it.taken))}` : '')
      + (isKeeper ? ' · <span class="badge">Suggested keeper</span>' : '')
      + (it.junkReason ? ` · <span class="badge junk">${esc(it.junkReason)}</span>` : '')
      + statusBadge;

    $('#vd-vstrip').innerHTML = vw.list.map((m, i) => {
      const mi = items.get(m);
      return `<button data-i="${i}" class="${i===vw.idx?'on ':''}${isMarked(m)?'marked':''}" title="${esc(mi.name)}">
        ${mi.thumbUrl ? `<img src="${mi.thumbUrl}" alt="">` : `<div style="width:104px;height:52px;display:flex;align-items:center;justify-content:center;color:#aaa;font-size:11px">No preview</div>`}
      </button>`;
    }).join('');
    const activeThumb = $('#vd-vstrip button.on');
    if (activeThumb) activeThumb.scrollIntoView({ block: 'nearest', inline: 'center' });
    $('#vd-vplay').textContent = '▶ Play (Space)';
    $('#vd-vseek').value = 0;
    $('#vd-vtime').textContent = `0:00 / ${fmtDur(it.duration)}`;
  }

  function togglePlaySync() {
    const showCmp = $('#vd-compare-pane').style.display !== 'none';
    if (mainVid.paused) {
      mainVid.play().catch(() => {});
      if (showCmp) { cmpVid.currentTime = Math.min(mainVid.currentTime, cmpVid.duration || 0); cmpVid.play().catch(() => {}); }
      $('#vd-vplay').textContent = '⏸ Pause (Space)';
    } else {
      mainVid.pause();
      if (showCmp) cmpVid.pause();
      $('#vd-vplay').textContent = '▶ Play (Space)';
    }
  }
  function stepViewer(d) {
    const n = Math.min(vw.list.length - 1, Math.max(0, vw.idx + d));
    if (n !== vw.idx) { vw.idx = n; showViewer(); }
  }
  function stepGroup(d) {
    const secs = getSections();
    const pos = secs.findIndex(s => s.gi === vw.gi);
    const next = pos + d;
    if (next < 0 || next >= secs.length) return;
    const sec = secs[next];
    vw = { list: sec.list, idx: 0, gi: sec.gi, compare: sec.gi >= 0 ? vw.compare : false };
    showViewer();
  }
  function toggleMarkCurrent() {
    const id = vw.list[vw.idx];
    const cb = document.querySelector(`#vd-results .vd-pick[data-id="${CSS.escape(id)}"]`);
    if (!cb) return;
    cb.checked = !cb.checked;
    updateBulkBtn();
    showViewer();
  }
  function setKeeperCurrent() {
    if (vw.gi < 0 || !lastGroups[vw.gi]) return;
    const id = vw.list[vw.idx];
    const checkedMap = {};
    document.querySelectorAll('#vd-results .vd-pick').forEach(c => { checkedMap[c.dataset.id] = c.checked; });
    lastGroups[vw.gi].members.forEach(m => { checkedMap[m] = (m !== id); });
    lastGroups[vw.gi].keeper = id;
    render(checkedMap);
    showViewer();
  }
  async function viewerDelete() {
    if (viewerDeleting) return;
    const id = vw.list[vw.idx];
    if (!id) return;
    if (!dirHandle) { openScriptModal([id]); return; }
    viewerDeleting = true;
    $('#vd-vdel').disabled = true;
    try {
      const oldGi = vw.gi, oldList = vw.list.slice();
      clearViewerUrls();
      if (!(await handleTrashOrScript([id]))) return;
      if (!dlg.open) return;
      const still = oldList.filter(x => items.has(x));
      if (oldGi === -3) {
        if (lastLivePhotos.length) { vw = { list: lastLivePhotos.slice(), idx: Math.min(vw.idx, lastLivePhotos.length - 1), gi: -3, compare: false }; showViewer(); }
        else { const secs = getSections(); if (secs.length) { vw = { list: secs[0].list, idx: 0, gi: secs[0].gi, compare: false }; showViewer(); } else closeViewer(); }
        return;
      }
      if (oldGi === -4) {
        if (lastJunk.length) { vw = { list: lastJunk.slice(), idx: Math.min(vw.idx, lastJunk.length - 1), gi: -4, compare: false }; showViewer(); }
        else { const secs = getSections(); if (secs.length) { vw = { list: secs[0].list, idx: 0, gi: secs[0].gi, compare: false }; showViewer(); } else closeViewer(); }
        return;
      }
      if (oldGi === -2) {
        if (lastSingles.length) { vw = { list: lastSingles.slice(), idx: Math.min(vw.idx, lastSingles.length - 1), gi: -2, compare: false }; showViewer(); }
        else closeViewer();
        return;
      }
      if (still.length) {
        const gi = lastGroups.findIndex(g => g.members.some(m => still.includes(m)));
        if (gi >= 0) { vw = { list: lastGroups[gi].members.slice(), idx: Math.min(vw.idx, lastGroups[gi].members.length - 1), gi, compare: vw.compare }; showViewer(); return; }
      }
      const secs = getSections();
      if (secs.length) {
        const sec = secs[Math.min(oldGi, secs.length - 1)] || secs[0];
        vw = { list: sec.list, idx: 0, gi: sec.gi, compare: false };
        showViewer();
      } else closeViewer();
    } finally {
      viewerDeleting = false;
      $('#vd-vdel').disabled = false;
    }
  }

  // ---- Init & Event Binding ----
  function init() {
    if (!supportsFolderApi) {
      $('#vd-open-folder').style.display = 'none';
      $('#vd-fs-mode-badge').textContent = 'Browser mode: Script export (use Chrome/Edge for direct folder trash)';
    } else {
      $('#vd-fs-mode-badge').textContent = 'Direct folder trash supported';
    }

    mainVid.addEventListener('timeupdate', () => {
      if (!mainVid.duration) return;
      $('#vd-vseek').value = Math.round((mainVid.currentTime / mainVid.duration) * 1000);
      $('#vd-vtime').textContent = `${fmtDur(mainVid.currentTime)} / ${fmtDur(mainVid.duration)}`;
    });
    mainVid.addEventListener('ended', () => { $('#vd-vplay').textContent = '▶ Play (Space)'; });
    $('#vd-vseek').addEventListener('input', e => {
      if (!mainVid.duration) return;
      const t = (e.target.value / 1000) * mainVid.duration;
      mainVid.currentTime = t;
      if ($('#vd-compare-pane').style.display !== 'none' && cmpVid.duration) cmpVid.currentTime = Math.min(t, cmpVid.duration);
    });
    $('#vd-vplay').addEventListener('click', togglePlaySync);
    $('#vd-vmute').addEventListener('click', () => {
      mainVid.muted = !mainVid.muted;
      $('#vd-vmute').textContent = mainVid.muted ? '🔇 Muted' : '🔊 Audio';
    });

    dlg.addEventListener('close', clearViewerUrls);
    dlg.addEventListener('click', e => { if (e.target === dlg) closeViewer(); });
    $('#vd-vclose').addEventListener('click', closeViewer);
    $('#vd-vgprev').addEventListener('click', () => stepGroup(-1));
    $('#vd-vgnext').addEventListener('click', () => stepGroup(1));
    $('#vd-vprev').addEventListener('click', () => stepViewer(-1));
    $('#vd-vnext').addEventListener('click', () => stepViewer(1));
    $('#vd-vkeeper').addEventListener('click', setKeeperCurrent);
    $('#vd-vtoggle').addEventListener('click', toggleMarkCurrent);
    $('#vd-vcompare').addEventListener('click', () => { if (vw.gi >= 0) { vw.compare = !vw.compare; showViewer(); } });
    $('#vd-vdel').addEventListener('click', viewerDelete);
    $('#vd-vstrip').addEventListener('click', e => {
      const b = e.target.closest('button[data-i]');
      if (b) { vw.idx = +b.dataset.i; showViewer(); }
    });
    dlg.addEventListener('keydown', e => {
      if (e.key === ' ') { e.preventDefault(); togglePlaySync(); }
      else if (e.key === 'ArrowLeft') { e.preventDefault(); stepViewer(-1); }
      else if (e.key === 'ArrowRight') { e.preventDefault(); stepViewer(1); }
      else if (e.key === 'ArrowUp' || e.key === '[') { e.preventDefault(); stepGroup(-1); }
      else if (e.key === 'ArrowDown' || e.key === ']') { e.preventDefault(); stepGroup(1); }
      else if (e.key === 'k' || e.key === 'K') setKeeperCurrent();
      else if (e.key === 'm' || e.key === 'M') toggleMarkCurrent();
      else if (e.key === 'c' || e.key === 'C') { if (vw.gi >= 0) { vw.compare = !vw.compare; showViewer(); } }
      else if (e.key === 'x' || e.key === 'X' || e.key === 'Delete') { e.preventDefault(); viewerDelete(); }
    });

    $('#vd-results').addEventListener('click', e => {
      const fw = e.target.closest('.vd-filmwrap');
      if (fw) openViewer(fw.dataset.id);
    });

    $('#vd-open-folder').addEventListener('click', async e => {
      e.stopPropagation();
      try {
        const dh = await window.showDirectoryPicker({ mode: 'readwrite' });
        dirHandle = dh;
        const vidEntries = [], photoFiles = [];
        for await (const [name, handle] of dh.entries()) {
          if (handle.kind !== 'file') continue;
          if (VIDEO_EXT_RE.test(name)) vidEntries.push({ file: await handle.getFile(), handle });
          else if (IMAGE_EXT_RE.test(name)) photoFiles.push(await handle.getFile());
        }
        $('#vd-fs-mode-badge').textContent = `Folder connected: ${dh.name} (direct _TripKeepers_Trash)`;
        if (!vidEntries.length && photoFiles.length && window.TripKeepersApp) {
          $('#vd-status').textContent = `No videos in "${dh.name}", found ${photoFiles.length} photo(s) — switching to Photos tab…`;
          window.TripKeepersApp.switchTab('photos');
          window.TripKeepersApp.uploadPhotos(photoFiles);
          return;
        }
        await ingestEntries(vidEntries, photoFiles);
      } catch (err) {
        if (err.name !== 'AbortError') $('#vd-status').textContent = 'Could not open folder: ' + err.message;
      }
    });

    $('#vd-pick-files').addEventListener('click', e => { e.stopPropagation(); $('#vd-picker').click(); });
    $('#vd-drop').addEventListener('click', () => $('#vd-picker').click());
    $('#vd-picker').addEventListener('change', e => {
      const all = [...e.target.files];
      e.target.value = '';
      dirHandle = null;
      const vids = all.filter(isVideoFile), imgs = all.filter(isImageFile);
      if (imgs.length && window.TripKeepersApp) window.TripKeepersApp.uploadPhotos(imgs);
      if (vids.length) ingestEntries(vids.map(f => ({ file: f, handle: null })));
    });
    ['dragover','dragenter'].forEach(ev => $('#vd-drop').addEventListener(ev, e => { e.preventDefault(); $('#vd-drop').classList.add('over'); }));
    ['dragleave','drop'].forEach(ev => $('#vd-drop').addEventListener(ev, e => { e.preventDefault(); $('#vd-drop').classList.remove('over'); }));
    $('#vd-drop').addEventListener('drop', e => {
      e.preventDefault();
      const all = [...e.dataTransfer.files];
      dirHandle = null;
      const vids = all.filter(isVideoFile), imgs = all.filter(isImageFile);
      if (imgs.length && window.TripKeepersApp) window.TripKeepersApp.uploadPhotos(imgs);
      if (vids.length) ingestEntries(vids.map(f => ({ file: f, handle: null })));
    });

    $('#vd-algo').addEventListener('change', () => { rebuildThresholds(); computeGroups(true); });
    $('#vd-threshold').addEventListener('change', () => computeGroups(true));
    $('#vd-burst').addEventListener('change', () => computeGroups(true));
    $('#vd-trim-match').addEventListener('change', () => computeGroups(true));
    $('#vd-group-live').addEventListener('change', () => computeGroups(true));
    $('#vd-regroup').addEventListener('click', () => computeGroups(true));
    $('#vd-act-checked').addEventListener('click', async () => {
      const ids = [...document.querySelectorAll('#vd-results .vd-pick:checked')].map(c => c.dataset.id);
      await handleTrashOrScript(ids);
    });
    $('#vd-clear-list').addEventListener('click', () => {
      cancelScan = true;
      items.clear(); lastGroups = []; lastSingles = []; lastLivePhotos = []; lastJunk = []; activeFilter = 'all'; groupOrder = []; trashedStack = []; dirHandle = null;
      $('#vd-prog').style.display = 'none';
      $('#vd-status').textContent = 'Cleared list (no files on disk were modified).';
      render();
    });

    $('#vd-script-close').addEventListener('click', () => $('#vd-scriptdlg').close());
    $('#vd-scriptdlg').addEventListener('click', e => { if (e.target === $('#vd-scriptdlg')) $('#vd-scriptdlg').close(); });
    $('#vd-script-ps1').addEventListener('click', () => {
      const txt = buildPs1Script(pendingScriptNames);
      $('#vd-script-box').value = txt;
      downloadText('tripkeepers-cleanup.ps1', txt);
    });
    $('#vd-script-sh').addEventListener('click', () => {
      const txt = buildShScript(pendingScriptNames);
      $('#vd-script-box').value = txt;
      downloadText('tripkeepers-cleanup.sh', txt);
    });
    $('#vd-script-copy').addEventListener('click', async () => {
      await navigator.clipboard.writeText($('#vd-script-box').value);
      $('#vd-script-copy').textContent = 'Copied ✓';
      setTimeout(() => $('#vd-script-copy').textContent = 'Copy to clipboard', 1500);
    });

    rebuildThresholds();
  }

  window.VideoDedup = {
    isVideoFile,
    isImageFile,
    getCount: () => items.size,
    ingestFiles: (files) => {
      const vids = files.filter(isVideoFile);
      if (vids.length) ingestEntries(vids.map(f => ({ file: f, handle: null })));
    }
  };

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
