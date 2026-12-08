// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// RemoteFX codecs for the graphics pipeline: RemoteFX (MS-RDPRFX) and RemoteFX progressive (MS-RDPEGFX):
// RLGR entropy, dequantization, inverse DWT (plain and reduce-extrapolate), upgrade passes and YCbCr -> RGB.
'use strict';

const KPMAX = 80, LSGR = 3, UP_GR = 4, DN_GR = 6, UQ_GR = 3, DQ_GR = 3;

/** n bits (0..32) at bit of src, most significant first; zeros past the end. */
function rd(src, bit, n) {
  const o = bit >> 3;
  if (n <= 25 && o + 3 < src.length) return n ? (((src[o] << 24) | (src[o + 1] << 16) | (src[o + 2] << 8) | src[o + 3]) << (bit & 7)) >>> (32 - n) : 0;
  let v = 0;
  for (let i = 0, t = src.length * 8; i < n; i++, bit++) v = v * 2 + (bit < t ? (src[bit >> 3] >> (7 - (bit & 7))) & 1 : 0);
  return v;
}

const NZ = new Uint16Array(4096);                   // where the last rlgr() call wrote, in increasing order

/** RLGR1 (mode 1) or RLGR3 (mode 3) decoding of one component into out (Int16Array, zero-filled beforehand). */
export function rlgrDecode(src, mode, out) {
  rlgr(src, mode, out);
  return out;
}

/**
 * rlgrDecode, also listing in NZ each position written (every other one stays 0): dequantization then only visits those.
 * Returns how many there are.
 */
function rlgr(src, mode, out) {
  const total = src.length * 8, n = out.length;
  let p = 0, bit = 0, k = 1, kp = 8, kr = 1, krp = 8, m = 0;
  while (bit < total && p < n) {
    if (k) {                                          // run-length mode
      let run = 0;
      while (bit < total && !((src[bit >> 3] >> (7 - (bit & 7))) & 1)) {
        bit++;
        run += 1 << k;
        kp = Math.min(KPMAX, kp + UP_GR);
        k = kp >> LSGR;
      }
      if (bit >= total) { p += run; break; }
      bit++;                                          // the 1 that ends the zeros
      if (bit >= total) { p += run; break; }
      run += rd(src, bit, k); bit += k;
      const sign = rd(src, bit, 1); bit++;
      let vk = 0;                                     // GR code
      while (bit < total && (src[bit >> 3] >> (7 - (bit & 7))) & 1) { bit++; vk++; }
      if (bit < total) bit++;
      let mag = vk * (1 << kr);
      if (kr) { mag += rd(src, bit, kr); bit += kr; }
      if (vk === 0) krp = Math.max(0, krp - 2);
      else if (vk !== 1) krp = Math.min(KPMAX, krp + vk);
      kr = krp >> LSGR;
      mag++;
      p += run;
      if (p < n) { NZ[m++] = p; out[p++] = sign ? -mag : mag; }
      kp = Math.max(0, kp - DN_GR);
      k = kp >> LSGR;
    } else {
      let vk = 0;                                     // GR code
      while (bit < total && (src[bit >> 3] >> (7 - (bit & 7))) & 1) { bit++; vk++; }
      if (bit < total) bit++;
      let mag = vk * (1 << kr);
      if (kr) { mag += rd(src, bit, kr); bit += kr; }
      if (vk === 0) krp = Math.max(0, krp - 2);
      else if (vk !== 1) krp = Math.min(KPMAX, krp + vk);
      kr = krp >> LSGR;
      if (mode === 1) {                               // Golomb-Rice mode, RLGR1
        NZ[m++] = p;
        out[p++] = mag & 1 ? -((mag + 1) >> 1) : mag >> 1;
        kp = mag ? Math.max(0, kp - DQ_GR) : Math.min(KPMAX, kp + UQ_GR);
        k = kp >> LSGR;
      } else {                                        // RLGR3: two values per code
        const nIdx = mag ? 32 - Math.clz32(mag) : 0;
        const v1 = nIdx > 25 ? rd(src, bit, nIdx - 16) * 65536 + rd(src, bit + nIdx - 16, 16) : rd(src, bit, nIdx), v2 = mag - v1;
        bit += nIdx;
        if (v1 && v2) kp = Math.max(0, kp - 2 * DQ_GR);
        else if (!v1 && !v2) kp = Math.min(KPMAX, kp + 2 * UQ_GR);
        k = kp >> LSGR;
        NZ[m++] = p;
        out[p++] = v1 & 1 ? -((v1 + 1) >> 1) : v1 >> 1;
        if (p < n) { NZ[m++] = p; out[p++] = v2 & 1 ? -((v2 + 1) >> 1) : v2 >> 1; }
      }
    }
  }
  return m;
}

// band layout of a 64x64 tile: HL1 LH1 HH1 (32x32), HL2 LH2 HH2 (16x16), HL3 LH3 HH3 LL3 (8x8)
// quant values (stream order): LL3 LH3 HL3 HH3 LH2 HL2 HH2 LH1 HL1 HH1
const BANDS = [[0, 1024, 8], [1024, 1024, 7], [2048, 1024, 9], [3072, 256, 5], [3328, 256, 4], [3584, 256, 6],
  [3840, 64, 2], [3904, 64, 1], [3968, 64, 3], [4032, 64, 0]];

export function dequantize(buf, q) {
  for (const [off, len, i] of BANDS) {
    const s = q[i] - 1;
    if (s > 0) for (let j = off; j < off + len; j++) buf[j] <<= s;
  }
}

/** The quantizer index (of a band list) of each coefficient. */
const bandOf = (list) => { const t = new Uint8Array(4096); for (const [off, len, i] of list) t.fill(i, off, off + len); return t; };
const RFX_BAND = bandOf(BANDS), SHIFT = new Int32Array(10);

/**
 * dequantize() after rlgr() (its m positions in NZ): every other coefficient is 0, except LL3 (4032 on, made whole by
 * its differential decoding), shifted in full. The same result, without visiting the thousands of zeros.
 */
function dequantizeDecoded(buf, q, m) {
  for (let i = 0; i < 10; i++) SHIFT[i] = q[i] > 1 ? q[i] - 1 : 0;
  for (let i = 0; i < m; i++) { const j = NZ[i]; if (j >= 4032) break; buf[j] <<= SHIFT[RFX_BAND[j]]; }
  const s0 = SHIFT[RFX_BAND[4032]];
  if (s0) for (let j = 4032; j < 4096; j++) buf[j] <<= s0;
}

const tmp = new Int16Array(4096);

/** One level of the inverse 2D DWT (5/3 lifting) on the sub-bands at buf[off]: HL, LH, HH, LL of w x w each. */
function idwtLevel(buf, off, w) {
  const tw = w * 2;
  const hl = off, lh = off + w * w, hh = off + 2 * w * w, ll = off + 3 * w * w;
  for (let y = 0; y < w; y++) {                     // horizontal: L rows (LL, HL) and H rows (LH, HH)
    const lo = y * tw, ho = (w + y) * tw, r = y * w;
    tmp[lo] = buf[ll + r] - ((buf[hl + r] * 2 + 1) >> 1);
    tmp[ho] = buf[lh + r] - ((buf[hh + r] * 2 + 1) >> 1);
    for (let n = 1; n < w; n++) {
      tmp[lo + 2 * n] = buf[ll + r + n] - ((buf[hl + r + n - 1] + buf[hl + r + n] + 1) >> 1);
      tmp[ho + 2 * n] = buf[lh + r + n] - ((buf[hh + r + n - 1] + buf[hh + r + n] + 1) >> 1);
    }
    for (let n = 0; n < w - 1; n++) {
      tmp[lo + 2 * n + 1] = (buf[hl + r + n] << 1) + ((tmp[lo + 2 * n] + tmp[lo + 2 * n + 2]) >> 1);
      tmp[ho + 2 * n + 1] = (buf[hh + r + n] << 1) + ((tmp[ho + 2 * n] + tmp[ho + 2 * n + 2]) >> 1);
    }
    tmp[lo + tw - 1] = (buf[hl + r + w - 1] << 1) + tmp[lo + tw - 2];
    tmp[ho + tw - 1] = (buf[hh + r + w - 1] << 1) + tmp[ho + tw - 2];
  }
  for (let x = 0; x < tw; x++) {                    // vertical, back into buf: L rows at tmp[n * tw + x], H rows w rows below
    const o = off + x, hb = w * tw + x;
    buf[o] = tmp[x] - ((tmp[hb] * 2 + 1) >> 1);
    for (let n = 1; n < w; n++) {
      const h0 = tmp[hb + (n - 1) * tw];
      buf[o + 2 * n * tw] = tmp[n * tw + x] - ((h0 + tmp[hb + n * tw] + 1) >> 1);
      buf[o + (2 * n - 1) * tw] = (h0 << 1) + ((buf[o + (2 * n - 2) * tw] + buf[o + 2 * n * tw]) >> 1);
    }
    buf[o + (2 * w - 1) * tw] = (tmp[hb + (w - 1) * tw] << 1) + buf[o + (2 * w - 2) * tw];
  }
}

export function idwt(buf) {
  idwtLevel(buf, 3840, 8);
  idwtLevel(buf, 3072, 16);
  idwtLevel(buf, 0, 32);
}

const clip = (v) => (v < 0 ? 0 : v > 255 ? 255 : v);

/** YCbCr planes (11.5 fixed point, Y centred on 0) -> w x h RGBA words from (sx, sy) of the tile, written into out at (ox, oy) with stride ow. */
export function ycbcrToRgba(y, cb, cr, out, ow, ox, oy, w = 64, h = 64, sx = 0, sy = 0) {
  for (let j = 0; j < h; j++) {
    let s = (sy + j) * 64 + sx, o = (oy + j) * ow + ox;
    for (const e = s + w; s < e; s++, o++) {
      const Y = (y[s] + 4096) << 16, Cb = cb[s], Cr = cr[s];
      let R = (Math.imul(Cr, 91916) + Y) >> 21, G = (Y - Math.imul(Cb, 22527) - Math.imul(Cr, 46819)) >> 21, B = (Math.imul(Cb, 115992) + Y) >> 21;
      R = R < 0 ? 0 : R > 255 ? 255 : R;
      G = G < 0 ? 0 : G > 255 ? 255 : G;
      B = B < 0 ? 0 : B > 255 ? 255 : B;
      out[o] = 0xff000000 | (B << 16) | (G << 8) | R;
    }
  }
}

const quantsOf = (s, p, n) => {
  const q = [];
  for (let i = 0; i < n; i++) {
    const v = [];
    for (let b = 0; b < 5; b++) v.push(s[p + i * 5 + b] & 15, s[p + i * 5 + b] >> 4);
    q.push(v);
  }
  return q;
};

/** RemoteFX messages (codec id 3 of the graphics pipeline). */
/**
 * A region's rectangles as they are while they are few and cover the surface once at most; else their bounding box. Every
 * tile is converted for each rectangle it meets: 65,535 copies of one full-surface rectangle (well under 1 KB compressed)
 * took 1.2-1.6 s per tile, hours with many (as reported against other clients' decoders). Rectangles over more pixels than
 * their bounding box overlap (Windows' never do): the box too. Before, 64 copies of one rectangle were kept, each tile
 * converted 64 times (2,000 tiles of 19 bytes took 14 s).
 */
function bounded(rects, w, h) {
  let area = 0, x0 = Infinity, y0 = Infinity, x1 = 0, y1 = 0;
  for (const r of rects) {
    area += r.w * r.h;
    if (!r.w || !r.h) continue;
    x0 = Math.min(x0, r.x); y0 = Math.min(y0, r.y); x1 = Math.max(x1, r.x + r.w); y1 = Math.max(y1, r.y + r.h);
  }
  if (rects.length <= 64 && area <= w * h && (!area || area <= (x1 - x0) * (y1 - y0))) return rects;
  return x1 > x0 && y1 > y0 ? [{ x: x0, y: y0, w: x1 - x0, h: y1 - y0 }] : [];
}

/** The work of a message (see decode): each tile decoded counts as its 4,096 pixels, each pixel converted or allotted as one. */
const TILE_WORK = 4096;

export class RfxDecoder {
  constructor() {
    this.mode = 1;
    this.planes = [new Int16Array(4096), new Int16Array(4096), new Int16Array(4096)];
    this.work = 0;
  }

  /**
   * Decodes one message for a w x h destination: RGBA words, alpha 0 outside the region. limit: the most work it may take
   * (this.work after it: see TILE_WORK); past it, it throws. Before, any number of tiles: 65,535 of them (a few hundred
   * bytes after ZGFX) took the worker some 8 minutes.
   */
  decode(s, w, h, limit = Infinity) {
    const dv = new DataView(s.buffer, s.byteOffset, s.byteLength);
    const out = new Uint32Array(w * h);
    this.work = 0;
    let rects = [{ x: 0, y: 0, w, h }];
    let p = 0;
    while (p + 6 <= s.length) {
      const type = dv.getUint16(p, true), len = dv.getUint32(p + 2, true);
      if (len < 6 || p + len > s.length) break;
      const b = p + 6 + (type >= 0xccc3 && type <= 0xccc7 ? 2 : 0);   // codec channel blocks: codecId, channelId
      if (type === 0xccc3) this.mode = ((dv.getUint16(b + 3, true) >> 9) & 15) === 4 ? 3 : 1;
      else if (type === 0xccc6) {
        const n = dv.getUint16(b + 1, true);
        if (n) {
          rects = [];
          for (let i = 0; i < n; i++) {
            const o = b + 3 + i * 8;
            rects.push({ x: dv.getUint16(o, true), y: dv.getUint16(o + 2, true), w: dv.getUint16(o + 4, true), h: dv.getUint16(o + 6, true) });
          }
          rects = bounded(rects, w, h);
        }
      } else if (type === 0xccc7) {
        const nq = s[b + 6], nt = dv.getUint16(b + 8, true);
        const quants = quantsOf(s, b + 14, nq);
        let t = b + 14 + nq * 5;
        for (let i = 0; i < nt; i++) {
          const tl = dv.getUint32(t + 2, true);
          if (tl < 19) break;                            // shorter than its header: corrupt (and it would be decoded again and again)
          const q = [s[t + 6], s[t + 7], s[t + 8]], tx = dv.getUint16(t + 9, true) * 64, ty = dv.getUint16(t + 11, true) * 64;
          if (q[0] >= nq || q[1] >= nq || q[2] >= nq) throw new Error('RemoteFX: bad quantizer index');
          // a tile that meets no rectangle within the destination shows nothing: not decoded
          let meets = false;
          for (const r of rects) {
            if (Math.max(tx, r.x) < Math.min(tx + 64, r.x + r.w, w) && Math.max(ty, r.y) < Math.min(ty + 64, r.y + r.h, h)) { meets = true; break; }
          }
          if (!meets) { t += tl; continue; }
          if ((this.work += TILE_WORK) > limit) throw new Error('RemoteFX: a message past its budget');
          let d = t + 19;
          for (let c = 0; c < 3; c++) {
            const n = dv.getUint16(t + 13 + c * 2, true);
            const pl = this.planes[c].fill(0);
            const m = rlgr(s.subarray(d, d + n), this.mode, pl);
            for (let j = 4033; j < 4096; j++) pl[j] += pl[j - 1];          // LL3 is differentially coded
            dequantizeDecoded(pl, quants[q[c]], m);
            idwt(pl);
            d += n;
          }
          for (const r of rects) {                       // the tile where it intersects the region
            const x0 = Math.max(tx, r.x), y0 = Math.max(ty, r.y), x1 = Math.min(tx + 64, r.x + r.w, w), y1 = Math.min(ty + 64, r.y + r.h, h);
            if (x1 > x0 && y1 > y0) {
              this.work += (x1 - x0) * (y1 - y0);
              ycbcrToRgba(this.planes[0], this.planes[1], this.planes[2], out, w, x0, y0, x1 - x0, y1 - y0, x0 - tx, y0 - ty);
            }
          }
          t += tl;
        }
      }
      p += len;
    }
    return out;
  }
}

// ------------------------------------------------------------------ RemoteFX progressive (codec id 9)

const clamp16 = (v) => (v < -32768 ? -32768 : v > 32767 ? 32767 : v);
const half = (v) => (v + (v >>> 31)) >> 1;          // v / 2 rounded toward zero, in integers
// quant nibbles in stream order (LL3 HL3 LH3 HH3 HL2 LH2 HH2 HL1 LH1 HH1): [offset, length] of the band each one scales
const PLAIN = [[4032, 64], [3840, 64], [3904, 64], [3968, 64], [3072, 256], [3328, 256], [3584, 256], [0, 1024], [1024, 1024], [2048, 1024]];
const EXTRA = [[4015, 81], [3807, 72], [3879, 72], [3951, 64], [3007, 272], [3279, 272], [3551, 256], [0, 1023], [1023, 1023], [2046, 961]];
const UPGRADE_ORDER = [7, 8, 9, 4, 5, 6, 1, 2, 3, 0];   // HL1 LH1 HH1 HL2 LH2 HH2 HL3 LH3 HH3 LL3
const PLAIN_BAND = bandOf(PLAIN.map(([off, len], i) => [off, len, i])), EXTRA_BAND = bandOf(EXTRA.map(([off, len], i) => [off, len, i]));

const quantRead = (s, p) => {
  const q = new Array(10);
  for (let i = 0; i < 10; i++) q[i] = i & 1 ? s[p + (i >> 1)] >> 4 : s[p + (i >> 1)] & 15;
  return q;
};
const qOp = (a, b, f) => { const r = new Array(10); for (let i = 0; i < 10; i++) r[i] = f(a[i], b[i]); return r; };
const ZERO = new Array(10).fill(0);
const add = (a, x) => a + x, sub = (a, x) => a - x, dec = (a) => a - 1;
/** The progressive quantizers of a tile pass (quality 0xff: none); its indexes must be within the lists sent. */
const progQuant = (progs, quality, q) => {
  const prog = quality === 0xff ? [ZERO, ZERO, ZERO] : progs[quality];
  if (!prog || !q[0] || !q[1] || !q[2]) throw new Error('RemoteFX progressive: bad quantizer index');
  return prog;
};

/**
 * One line of the reduce-extrapolate inverse DWT: nL low (L from lo, stride ls) and nH high (H from ho, stride hs)
 * coefficients into O from oo with stride os. Direct indexing: it is the hot loop of the progressive codec.
 */
function idwtLine(L, lo, ls, H, ho, hs, O, oo, os, nL, nH) {
  const l0 = lo, os2 = 2 * os;
  let H0 = H[ho], X0 = clamp16(L[lo] - H0), X2 = X0;
  for (let j = 1; j < nH; j++) {
    lo += ls;
    ho += hs;
    const H1 = H[ho];
    X2 = clamp16(L[lo] - half(H0 + H1));
    O[oo] = X0;
    O[oo + os] = clamp16(half(X0 + X2) + 2 * H0);
    oo += os2;
    X0 = X2;
    H0 = H1;
  }
  O[oo] = X2;
  if (nL <= nH) O[oo + os] = clamp16(X2 + 2 * H0);
  else {
    X0 = clamp16(L[l0 + nH * ls] - (nL === nH + 1 ? H0 : half(H0)));
    O[oo + os] = clamp16(half(X0 + X2) + 2 * H0);
    O[oo + os2] = X0;
    if (nL > nH + 1) O[oo + 3 * os] = clamp16(half(X0 + L[l0 + (nH + 1) * ls]));
  }
}

const ptmp = new Int16Array(4096);

/** True when buf[from, to) is all 0; b32: an Int32Array over buf, to test two coefficients at a time. */
function zeros(buf, b32, from, to) {
  if (from & 1) { if (buf[from]) return false; from++; }
  if (to & 1) { if (buf[to - 1]) return false; to--; }
  for (let w = from >> 1, e = to >> 1; w < e; w++) if (b32[w]) return false;
  return true;
}

/**
 * A level whose three high bands are all 0 (at level 1, over half the tiles of a Windows animation): idwtLine with H = 0
 * is O[2k] = L[k], O[2k + 1] = half(L[k] + L[k + 1]), and no clamp can act, so the rows of LL, then the columns, are
 * interpolated. The same result as the whole transform, without its high-band rows and clamps.
 */
function idwtInterpolate(buf, off, W, nL, LL) {
  for (let r = 0; r < nL; r++) {
    let l = LL + r * nL, o = r * W, a = buf[l];
    for (let k = W >> 1; k > 0; k--) { const b = buf[++l]; ptmp[o++] = a; ptmp[o++] = half(a + b); a = b; }
    if (W & 1) ptmp[o] = a;
  }
  for (let m = 0; m < W; m++) {
    const o = off + m * W, k = (m >> 1) * W;
    if (m & 1) for (let c = 0; c < W; c++) buf[o + c] = half(ptmp[k + c] + ptmp[k + W + c]);
    else for (let c = 0; c < W; c++) buf[o + c] = ptmp[k + c];
  }
}

/**
 * The vertical pass of idwtLine over every column at once, row by row (the same values; a column at a time read ptmp a
 * row apart each step): ptmp holds the nL L rows, then the nH H rows, W wide; written into buf from off.
 */
function idwtColumns(buf, off, W, nL, nH) {
  const hb = nL * W;
  for (let c = 0; c < W; c++) buf[off + c] = clamp16(ptmp[c] - ptmp[hb + c]);              // X0
  for (let j = 1; j < nH; j++) {                                                            // X_j, row 2j
    const o = off + 2 * j * W, l = j * W, h = hb + j * W;
    for (let c = 0; c < W; c++) buf[o + c] = clamp16(ptmp[l + c] - half(ptmp[h - W + c] + ptmp[h + c]));
  }
  for (let j = 0; j < nH - 1; j++) {                                                        // the odd rows between them
    const o = off + (2 * j + 1) * W, h = hb + j * W;
    for (let c = 0; c < W; c++) buf[o + c] = clamp16(half(buf[o - W + c] + buf[o + W + c]) + 2 * ptmp[h + c]);
  }
  const last = off + 2 * (nH - 1) * W, h = hb + (nH - 1) * W;                               // the tail, as idwtLine's
  if (nL <= nH) { for (let c = 0; c < W; c++) buf[last + W + c] = clamp16(buf[last + c] + 2 * ptmp[h + c]); return; }
  const l = nH * W, one = nL === nH + 1;
  for (let c = 0; c < W; c++) {
    const H0 = ptmp[h + c], X2 = buf[last + c], X0 = clamp16(ptmp[l + c] - (one ? H0 : half(H0)));
    buf[last + W + c] = clamp16(half(X0 + X2) + 2 * H0);
    buf[last + 2 * W + c] = X0;
    if (!one) buf[last + 3 * W + c] = clamp16(half(X0 + ptmp[l + W + c]));
  }
}

function idwtExtrapolateLevel(buf, b32, off, level) {
  const nL = (64 >> level) + 1, nH = level === 1 ? 31 : (64 + (1 << (level - 1))) >> level, W = nL + nH;
  const HL = off, LH = HL + nH * nL, HH = LH + nL * nH, LL = HH + nH * nH;
  if (zeros(buf, b32, HL, LL)) { idwtInterpolate(buf, off, W, nL, LL); return; }
  for (let r = 0; r < nL; r++) idwtLine(buf, LL + r * nL, 1, buf, HL + r * nH, 1, ptmp, r * W, 1, nL, nH);
  for (let r = 0; r < nH; r++) idwtLine(buf, LH + r * nL, 1, buf, HH + r * nH, 1, ptmp, (nL + r) * W, 1, nL, nH);
  idwtColumns(buf, off, W, nL, nH);
}

/** buf: a component of 4096 coefficients; b32: an Int32Array over the same memory (made when not given). */
export function idwtExtrapolate(buf, b32 = new Int32Array(buf.buffer, buf.byteOffset, 2048)) {
  idwtExtrapolateLevel(buf, b32, 3807, 3);
  idwtExtrapolateLevel(buf, b32, 3007, 2);
  idwtExtrapolateLevel(buf, b32, 0, 1);
}

/** SRL (sign/run-length) reader of upgrade passes. */
class Srl {
  constructor(src) { this.src = src; this.end = src.length * 8; this.bit = 0; this.kp = 8; this.nz = 0; this.mode = 0; }
  get(n) {
    let v = 0;
    for (let i = 0; i < n; i++, this.bit++) v = v * 2 + (this.bit < this.src.length * 8 ? (this.src[this.bit >> 3] >> (7 - (this.bit & 7))) & 1 : 0);
    return v;
  }
  read(numBits) {
    if (this.nz) { this.nz--; return 0; }
    const k = this.kp >> 3;
    if (!this.mode) {
      if (!this.get(1)) {
        this.nz = (1 << k) - 1;
        this.kp = Math.min(80, this.kp + 4);
        return 0;
      }
      this.mode = 1;
      this.nz = k ? this.get(k) : 0;
      if (this.nz) { this.nz--; return 0; }
    }
    this.mode = 0;
    const sign = this.get(1);
    this.kp = Math.max(0, this.kp - 6);
    if (numBits === 1) return sign ? -1 : 1;
    let mag = 1;
    const max = (1 << numBits) - 1;
    while (mag < max && this.bit < this.end && !this.get(1)) mag++;   // max goes up to 2^30 - 1: stop with the data
    return sign ? -mag : mag;
  }
}

// tile states kept in all (24 KB each, 48 KB with the signs of a progressive pass): the tiles of the largest desktop accepted
// (8192 x 8192); before, a server could have any number kept (thousands of 1 x 1 surfaces, or an id used again, each 3 GB)
const TILES_MAX = 16384;
const signs = () => [new Int16Array(4096), new Int16Array(4096), new Int16Array(4096)];

export class ProgressiveDecoder {
  constructor() {
    this.surfaces = new Map();                         // surfaceId -> Map(tileKey -> tile state)
    this.kept = new Set();                             // every tile state, oldest first: past maxTiles the oldest is dropped
    this.maxTiles = TILES_MAX;                         // (a tile without its state is drawn whole again by its next first pass)
    this.buf = [new Int16Array(4096), new Int16Array(4096), new Int16Array(4096)];
    this.b32 = this.buf.map((b) => new Int32Array(b.buffer));   // (for idwtExtrapolate)
    this.work = 0;                                     // the last message's (see RfxDecoder.decode)
  }

  /**
   * The tile states kept at most for surfaces of px pixels in all: the tiles that cover them, and 1,024 more (a surface's
   * edges take whole tiles). Before, TILES_MAX whatever the surfaces: 16,384 surfaces of 1 x 1 pixel kept 768 MB.
   */
  fit(px) {
    this.maxTiles = Math.min(TILES_MAX, Math.ceil(px / 4096) + 1024);
    while (this.kept.size > this.maxTiles) {
      const old = this.kept.values().next().value;
      this.kept.delete(old);
      old.home.delete(old.key);
    }
  }

  deleteSurface(id) {
    for (const t of this.surfaces.get(id)?.values() ?? []) this.kept.delete(t);
    this.surfaces.delete(id);
  }

  #component(c, data, q, t, extrapolate, diff) {
    const b = this.buf[c].fill(0);
    const m = rlgr(data, 1, b);
    t.sign?.[c].set(b);
    const ll = extrapolate ? EXTRA[0][0] : PLAIN[0][0], band = extrapolate ? EXTRA_BAND : PLAIN_BAND, cur = t.current[c];
    for (let i = 0; i < 10; i++) SHIFT[i] = q[i] > 0 ? q[i] : 0;
    for (let j = ll + 1; j < 4096; j++) b[j] += b[j - 1];   // LL3, the last band, is differentially coded
    // dequantization (and the differential pass): only the values decoded (NZ) can be other than 0, and LL3, made whole
    const s0 = SHIFT[0];
    if (diff) {
      for (let i = 0; i < m; i++) { const j = NZ[i]; if (j >= ll) break; cur[j] += b[j] << SHIFT[band[j]]; }
      for (let j = ll; j < 4096; j++) cur[j] += b[j] << s0;
      b.set(cur);
    } else {
      for (let i = 0; i < m; i++) { const j = NZ[i]; if (j >= ll) break; b[j] <<= SHIFT[band[j]]; }
      if (s0) for (let j = ll; j < 4096; j++) b[j] <<= s0;
      cur.set(b);
    }
    if (extrapolate) idwtExtrapolate(b, this.b32[c]); else idwt(b);
  }

  #upgrade(c, srlData, rawData, shift, numBits, t, extrapolate) {
    // (signs not kept: after a pass of full quality, where an upgrade has nothing to add; made here if one does all the same)
    const srl = new Srl(srlData), cur = t.current[c], sign = (t.sign ??= signs())[c];
    let rbit = 0;
    for (const i of UPGRADE_ORDER) {
      const nb = numBits[i];
      if (nb < 1) continue;
      const [off, len] = (extrapolate ? EXTRA : PLAIN)[i], sh = shift[i];
      for (let j = off; j < off + len; j++) {
        let v;
        if (i === 0 || sign[j] > 0) { v = rd(rawData, rbit, nb); rbit += nb; }
        else if (sign[j] < 0) { v = -rd(rawData, rbit, nb); rbit += nb; }
        else { v = srl.read(nb); sign[j] = v; }
        cur[j] = cur[j] + v * (1 << sh);
      }
    }
    const b = this.buf[c];
    b.set(cur);
    if (extrapolate) idwtExtrapolate(b, this.b32[c]); else idwt(b);
  }

  /**
   * Decodes a message for surface id (w x h). Returns the updated area as boxes with their RGBA words ([{x, y, w, h, px}],
   * alpha 0 = unchanged): the bounding box of all the rectangles, or one box per rectangle when they cover less than half
   * of it (two tiles in opposite corners gave a box of the whole screen, almost all transparent); [] when nothing changed.
   * limit: the most work it may take (this.work after it: see TILE_WORK, the boxes' pixels counted too); past it, it throws.
   */
  decode(id, s, w, h, limit = Infinity) {
    const dv = new DataView(s.buffer, s.byteOffset, s.byteLength);
    if (!this.surfaces.has(id)) this.surfaces.set(id, new Map());
    const tiles = this.surfaces.get(id);
    const regions = [];                                  // each region: where its block starts, its rectangles (bounded)
    let x0 = w, y0 = h, x1 = 0, y1 = 0, area = 0;
    this.work = 0;
    for (let p = 0; p + 6 <= s.length;) {
      const type = dv.getUint16(p, true), len = dv.getUint32(p + 2, true);
      if (len < 6 || p + len > s.length) break;
      if (type === 0xccc4) {
        const rects = [];
        for (let i = 0, r = p + 18; i < dv.getUint16(p + 7, true) && r + 8 <= p + len; i++, r += 8) {
          rects.push({ x: dv.getUint16(r, true), y: dv.getUint16(r + 2, true), w: dv.getUint16(r + 4, true), h: dv.getUint16(r + 6, true) });
        }
        // (#region takes these, read within the block: before, it read its count of them past the block's end, into the
        // tiles after it, rectangles this count never saw: 21 KB took 316 MB)
        const kept = bounded(rects, w, h);
        regions.push(p + 6, kept);
        // what #region will allocate: the rectangles as bounded() leaves them, cut to the surface. Before, the area of the
        // rectangles as they came: 65 of 1 x 1 in opposite corners counted 65 pixels while bounded() made a box of the whole
        // surface of them, one for each region (a 32 KB message took 1.9 GB of a 4K surface)
        for (const q of kept) {
          const rx1 = Math.min(w, q.x + q.w), ry1 = Math.min(h, q.y + q.h);
          if (rx1 <= q.x || ry1 <= q.y) continue;
          x0 = Math.min(x0, q.x); y0 = Math.min(y0, q.y);
          x1 = Math.max(x1, rx1); y1 = Math.max(y1, ry1);
          area += (rx1 - q.x) * (ry1 - q.y);
        }
      }
      p += len;
    }
    if (x1 <= x0 || y1 <= y0) return [];
    let box = { x: x0, y: y0, w: x1 - x0, h: y1 - y0 };
    if (box.w * box.h > 2 * area) box = null;            // sparse: each region makes a box per rectangle
    else {
      if ((this.work += box.w * box.h) > limit) throw new Error('RemoteFX progressive: a message past its budget');
      box.px = new Uint32Array(box.w * box.h);
      box.parts = [];
    }
    const boxes = [];
    for (let i = 0; i < regions.length; i += 2) boxes.push(...this.#region(s, dv, regions[i], regions[i + 1], tiles, box, w, h, limit));
    return box ? [box] : boxes;
  }

  /** Decodes the tiles of a region (rects: its rectangles, bounded) into box, or into a box per rectangle (returned) when box is null. */
  #region(s, dv, b, rects, tiles, box, w, h, limit) {
    const nRects = dv.getUint16(b + 1, true), nQuant = s[b + 3], nProg = s[b + 4], extrapolate = !!(s[b + 5] & 1);
    const nTiles = dv.getUint16(b + 6, true);
    let p = b + 12 + nRects * 8;
    const boxes = rects.map((r) => {                       // where the tiles go for each rectangle
      if (box) return box;
      const bw = Math.min(w, r.x + r.w) - r.x, bh = Math.min(h, r.y + r.h) - r.y;
      if (bw <= 0 || bh <= 0) return null;
      if ((this.work += bw * bh) > limit) throw new Error('RemoteFX progressive: a message past its budget');
      return { x: r.x, y: r.y, w: bw, h: bh, px: new Uint32Array(bw * bh), parts: [] };
    });
    const quants = [];
    for (let i = 0; i < nQuant; i++, p += 5) quants.push(quantRead(s, p));
    const progs = [];
    for (let i = 0; i < nProg; i++, p += 16) progs.push([quantRead(s, p + 1), quantRead(s, p + 6), quantRead(s, p + 11)]);
    for (let i = 0; i < nTiles && p + 6 <= s.length; i++) {
      const type = dv.getUint16(p, true), len = dv.getUint32(p + 2, true);
      const qi = [s[p + 6], s[p + 7], s[p + 8]], tx = dv.getUint16(p + 9, true), ty = dv.getUint16(p + 11, true);
      if (len < 6) break;                                  // corrupt (and it would be decoded again and again)
      if (tx * 64 >= w || ty * 64 >= h) { p += len; continue; }   // outside the surface: never shown, so never kept
      if ((this.work += TILE_WORK) > limit) throw new Error('RemoteFX progressive: a message past its budget');
      const key = ty * 65536 + tx;
      let t = tiles.get(key);
      if (!t) {                                            // (sign: see below)
        t = { current: [0, 1, 2].map(() => new Int16Array(4096)), sign: null, bitPos: null, home: tiles, key };
        tiles.set(key, t);
        this.kept.add(t);
        if (this.kept.size > this.maxTiles) {
          const old = this.kept.values().next().value;
          this.kept.delete(old);
          old.home.delete(old.key);
        }
      }
      const q = [quants[qi[0]], quants[qi[1]], quants[qi[2]]];
      if (type === 0xccc5 || type === 0xccc6) {           // simple or first pass
        const simple = type === 0xccc5, flags = s[p + 13], quality = simple ? 0xff : s[p + 14], prog = progQuant(progs, quality, q);
        if (quality !== 0xff) t.sign ??= signs();          // the signs its upgrade passes need (a simple tile, most of them, has none)
        let d = p + (simple ? 22 : 23);
        const lens = [0, 1, 2].map((c) => dv.getUint16(p + (simple ? 14 : 15) + c * 2, true));
        t.bitPos = [qOp(q[0], prog[0], add), qOp(q[1], prog[1], add), qOp(q[2], prog[2], add)];
        for (let c = 0; c < 3; c++) {
          this.#component(c, s.subarray(d, d + lens[c]), qOp(t.bitPos[c], ZERO, dec), t, extrapolate, !!(flags & 1));
          d += lens[c];
        }
      } else if (type === 0xccc7 && t.bitPos) {           // upgrade pass
        const prog = progQuant(progs, s[p + 13], q);
        const lens = [0, 1, 2, 3, 4, 5].map((k) => dv.getUint16(p + 14 + k * 2, true));
        let d = p + 26;
        for (let c = 0; c < 3; c++) {
          const pos = qOp(q[c], prog[c], add);
          const numBits = qOp(t.bitPos[c], pos, sub);
          const srl = s.subarray(d, d + lens[c * 2]), raw = s.subarray(d + lens[c * 2], d + lens[c * 2] + lens[c * 2 + 1]);
          this.#upgrade(c, srl, raw, qOp(pos, ZERO, dec), numBits, t, extrapolate);
          t.bitPos[c] = pos;
          d += lens[c * 2] + lens[c * 2 + 1];
        }
      } else { p += len; continue; }
      const x0t = tx * 64, y0t = ty * 64;
      for (let k = 0; k < rects.length; k++) {           // the tile straight into each box, where it meets its rectangle
        const r = rects[k], o = boxes[k];
        if (!o) continue;
        const x0 = Math.max(x0t, r.x, o.x), y0 = Math.max(y0t, r.y, o.y);
        const x1 = Math.min(x0t + 64, r.x + r.w, o.x + o.w), y1 = Math.min(y0t + 64, r.y + r.h, o.y + o.h);
        if (x1 > x0 && y1 > y0) {
          this.work += (x1 - x0) * (y1 - y0);
          ycbcrToRgba(this.buf[0], this.buf[1], this.buf[2], o.px, o.w, x0 - o.x, y0 - o.y, x1 - x0, y1 - y0, x0 - x0t, y0 - y0t);
          o.parts.push(x0 - o.x, y0 - o.y, x1 - x0, y1 - y0);
        }
      }
      p += len;
    }
    return box ? [] : boxes.filter((o) => o);
  }
}
