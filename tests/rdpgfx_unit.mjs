// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// Unit tests of the graphics pipeline codecs: node tests/rdpgfx_unit.mjs
import { readFileSync } from 'node:fs';
import { Worker } from 'node:worker_threads';
import { ClearCodec, GfxPipeline, Zgfx, fixColour, nscDecode } from '../public/assets/rdpgfx.js';
import { ProgressiveDecoder, RfxDecoder, idwtExtrapolate, rlgrDecode } from '../public/assets/rfx.js';

let failed = 0;
const check = (name, ok, info = '') => { console.log((ok ? 'OK   ' : 'FAIL ') + name + (info ? ' ' + info : '')); if (!ok) failed++; };
const hex = (s) => Uint8Array.from(Buffer.from(s.replace(/\s/g, ''), 'hex'));

// ZGFX: [MS-RDPEGFX] examples (single segment and multipart with matches)
const fox = 'The quick brown fox jumps over the lazy dog';
check('ZGFX single', new TextDecoder().decode(new Zgfx().decompress(hex(
  'E00454686520717569636B2062726F776E20666F78206A756D7073206F76657220746865206C617A7920646F67'))) === fox);
check('ZGFX multipart', new TextDecoder().decode(new Zgfx().decompress(hex(
  'E103002B000000110000000454686520717569636B2062726F776E200E00000004666F78206A756D7073206F7665100000002439080E91F8D8613D1E4406437 99C02'))) === fox);

// H.264: the SPS gets a BT.709 full range colour description (and no frame reordering)
check('SPS colour rewrite', Buffer.from(fixColour(hex('000000016742c01f8c8d4020030d00f08846a0'))).toString('hex') === '000000016742c01f8c8d4020030d3701010107844235');
check('non-SPS access unit untouched', fixColour(hex('0000000165b80004')).length === 8);
// ... one longer than any real SPS (the same with 5000 bytes after it) passed as it is: before, rewritten element by element (a
// server's of 16 MB took half a gigabyte of the page's memory)
{
  const big = hex('000000016742c01f8c8d4020030d00f08846a0' + '00'.repeat(5000));
  const out = fixColour(big);
  check('an SPS larger than any real one passed as it is', out.length === big.length && Buffer.from(out).equals(Buffer.from(big)), `${out.length} bytes`);
}

// ... only those before the first slice are rewritten, 4 KB of them at most, the rest copied as it is: 5 million empty NAL
// units (16 MB) made an object each, half a gigabyte; the units around an SPS kept to the byte
{
  const sps = '0000000167' + '42c01f8c8d4020030d00f08846a0', done = '0000000167' + '42c01f8c8d4020030d3701010107844235';
  const to = (s) => Buffer.from(fixColour(hex(s))).toString('hex');
  const around = to('0000000109f0' + sps + '0000000168ce3c80' + '00000165b8' + sps);
  const early = Buffer.alloc(16 << 20);                    // (00 00 01 09 without end, one SPS first)
  early.fill(Buffer.from([0, 0, 1, 9]));
  early.set(hex('00' + sps), 0);
  const before = process.memoryUsage().heapUsed, out = fixColour(new Uint8Array(early));
  const mb = (process.memoryUsage().heapUsed - before) / 1048576;
  const many = fixColour(hex(sps.repeat(1000))).length;    // (19 bytes each, 23 rewritten: 4,096 bytes of them)
  check('SPS: those before the first slice rewritten, 4 KB at most, everything else as it was, no object for each NAL unit',
    around === '0000000109f0' + done + '0000000168ce3c80' + '00000165b8' + sps && out.length === early.length + 3 && mb < 60
    && many > 19000 && many < 19000 + 3 * 300, JSON.stringify({ around, grown: out.length - early.length, mb: Math.round(mb), many }));
}

// SolidFill: the colour (B, G, R, XA) follows the surface id (Windows fills white areas with it; they came out red)
let fill;
new GfxPipeline((o) => { if (o.op === 'fill') fill = o; }).onData(hex('E004' + '0900 0000 0f000000 0700 2000 2000 20' + '0400 0000 18000000 0700 10203000 0100 0100 0200 0300 0400'));
check('SolidFill colour and rectangle', fill?.id === 7 && fill.color === 0xff102030 && JSON.stringify(fill.rects) === '[{"l":1,"t":2,"r":3,"b":4}]');

// RemoteFX progressive: a tile outside the region rectangles is skipped (it threw a RangeError while dragging windows on Windows)
const reg = Buffer.alloc(53);                    // region block: 1 rectangle (0,0 64x64), 1 quantizer, 1 simple tile at column 2
reg.writeUInt16LE(0xccc4, 0); reg.writeUInt32LE(53, 2); reg[6] = 64; reg.writeUInt16LE(1, 7); reg[9] = 1; reg.writeUInt16LE(1, 12); reg.writeUInt32LE(22, 14);
reg.writeUInt16LE(64, 22); reg.writeUInt16LE(64, 24); reg.fill(0x66, 26, 31);
reg.writeUInt16LE(0xccc5, 31); reg.writeUInt32LE(22, 33); reg.writeUInt16LE(2, 40);
let threw = '';
try { new ProgressiveDecoder().decode(1, new Uint8Array(reg), 256, 64); } catch (e) { threw = e.message; }
check('progressive: tile outside the rectangles', threw === '', threw);

// AVC444 (v1, v2) in full colour: the luma and the chroma streams each to a decoder of their own, their planes put
// together (MS-RDPEGFX 3.3.8.3.2) and checked against a second way of doing it, written as the protocol lays the
// auxiliary picture out, block by block (B4 to B9), and the chroma filter after it; the luma alone keeps the last chroma,
// the chroma alone the last luma; everything after waits for the pictures; NV12 as I420; a browser without the planes
// shows the luma picture (4:2:0), as before. Before, only the luma picture was shown: coloured text blurred.
{
  const { yuv444Rect } = await import('../public/assets/rdpgfx.js');
  const W = 32, H = 40, CH = 48;                 // the surface, and its coded height (a multiple of 16)
  let seed = 7;
  const rnd = () => (seed = (seed * 1103515245 + 12345) >>> 0) >>> 24;
  const pic = () => ({ Y: Uint8Array.from({ length: W * CH }, rnd), sy: W, U: Uint8Array.from({ length: W * CH / 4 }, rnd), su: W / 2,
    V: Uint8Array.from({ length: W * CH / 4 }, rnd), sv: W / 2, w: W, h: CH });
  const ref444 = (main, aux, v2) => {            // the whole surface, block by block
    const U = new Uint8Array(W * H), V = new Uint8Array(W * H);
    for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) { U[y * W + x] = main.U[(y >> 1) * main.su + (x >> 1)]; V[y * W + x] = main.V[(y >> 1) * main.sv + (x >> 1)]; }
    if (aux) {
      if (!v2) {
        let uY = 0, vY = 0;
        for (let y = 0; y < H + 16 - H % 16; y++) {           // B4, B5: 8 rows of U, 8 of V, to the odd rows
          const [pos, dst] = y % 16 < 8 ? [2 * uY++ + 1, U] : [2 * vY++ + 1, V];
          if (pos >= H) continue;
          for (let x = 0; x < W; x++) dst[pos * W + x] = aux.Y[y * aux.sy + x];
        }
        for (let y = 0; y < H / 2; y++) {                     // B6, B7: the odd columns of the even rows
          for (let x = 0; x < W / 2; x++) { U[2 * y * W + 2 * x + 1] = aux.U[y * aux.su + x]; V[2 * y * W + 2 * x + 1] = aux.V[y * aux.sv + x]; }
        }
      } else {
        for (let y = 0; y < H; y++) {                         // B4, B5: the odd columns, U from the left half, V the right
          for (let x = 0; x < W / 2; x++) { U[y * W + 2 * x + 1] = aux.Y[y * aux.sy + x]; V[y * W + 2 * x + 1] = aux.Y[y * aux.sy + W / 2 + x]; }
        }
        for (let y = 0; y < H / 2; y++) {                     // B6 to B9: the even columns of the odd rows
          for (let x = 0; x < W / 4; x++) {
            const o = (2 * y + 1) * W;
            U[o + 4 * x] = aux.U[y * aux.su + x]; V[o + 4 * x] = aux.U[y * aux.su + W / 4 + x];
            U[o + 4 * x + 2] = aux.V[y * aux.sv + x]; V[o + 4 * x + 2] = aux.V[y * aux.sv + W / 4 + x];
          }
        }
      }
      for (const p of [U, V]) {                               // the filter: the sample the average stands for
        for (let y = 0; y + 1 < H; y += 2) {
          for (let x = 0; x + 1 < W; x += 2) {
            const a = p[y * W + x], f = 4 * a - p[y * W + x + 1] - p[(y + 1) * W + x] - p[(y + 1) * W + x + 1], c = Math.max(0, Math.min(255, f));
            if (Math.abs(c - a) >= 30) p[y * W + x] = c;
          }
        }
      }
    }
    const out = new Uint32Array(W * H);
    for (let i = 0; i < W * H; i++) {
      const Y = main.Y[Math.floor(i / W) * main.sy + i % W], d = V[i] - 128, e = U[i] - 128, cl = (v) => Math.max(0, Math.min(255, v));
      out[i] = (0xff000000 | (cl(Y + ((475 * e) >> 8)) << 16) | (cl(Y - ((48 * e + 120 * d) >> 8)) << 8) | cl(Y + ((403 * d) >> 8))) >>> 0;
    }
    return out;
  };
  const cut = (all, l, t, r, b) => { const o = []; for (let y = t; y < b; y++) for (let x = l; x < r; x++) o.push(all[y * W + x]); return o; };
  const same = (a, b) => a.length === b.length && a.every((v, i) => v === b[i]);
  const [M1, A1, M2, A2] = [pic(), pic(), pic(), pic()];
  const whole = [[M1, A1, false], [M1, A1, true], [M1, null, false]].map(([m, a, v2]) => same([...yuv444Rect(m, a, v2, 0, 0, W, H, W, H)], [...ref444(m, a, v2)]));
  const part = same([...yuv444Rect(M1, A1, true, 5, 3, 20, 30, W, H)], cut(ref444(M1, A1, true), 5, 3, 25, 33));

  // the pipeline, on a decoder double: each chunk's last byte names the picture it gives
  const pics = { 1: M1, 2: A1, 3: M2, 4: A2 };
  let fmt = 'I420', made = 0;
  const frames = [];
  const Dec0 = globalThis.VideoDecoder, Chunk0 = globalThis.EncodedVideoChunk;
  globalThis.EncodedVideoChunk = class { constructor(o) { this.data = o.data; } };
  globalThis.VideoDecoder = class {
    constructor(o) { this.o = o; made++; }
    configure() {}
    close() {}
    decode(c) {
      const p = pics[c.data[c.data.length - 1]], format = fmt;
      const f = { format, codedWidth: W, codedHeight: CH, closed: false, close() { this.closed = true; }, allocationSize: () => W * CH * 3 / 2,
        async copyTo(buf) {
          this.dst = buf;
          buf.set(p.Y.subarray(0, W * CH));
          if (format === 'I420') {
            buf.set(p.U, W * CH); buf.set(p.V, W * CH * 5 / 4);
            return [{ offset: 0, stride: W }, { offset: W * CH, stride: W / 2 }, { offset: W * CH * 5 / 4, stride: W / 2 }];
          }
          for (let i = 0; i < W * CH / 4; i++) { buf[W * CH + 2 * i] = p.U[i]; buf[W * CH + 2 * i + 1] = p.V[i]; }
          return [{ offset: 0, stride: W }, { offset: W * CH, stride: W }];
        } };
      frames.push(f);
      setTimeout(() => this.o.output(f), 0);
    }
  };
  const sps = '000000016742c01f8c8d4020030d00f08846a0';
  const meta = (rects, n) => {
    const b = Buffer.alloc(4 + rects.length * 10);
    b.writeUInt32LE(rects.length);
    rects.forEach(([l, t, r, bt], i) => { b.writeUInt16LE(l, 4 + i * 8); b.writeUInt16LE(t, 6 + i * 8); b.writeUInt16LE(r, 8 + i * 8); b.writeUInt16LE(bt, 10 + i * 8); });
    return b.toString('hex') + sps + '0000000165b800' + n.toString(16).padStart(2, '0');
  };
  const wire4 = (sid, codec, lc, s1, s2 = '') => {
    const d = Buffer.from((() => { const b = Buffer.alloc(4); b.writeUInt32LE(((lc << 30) | (lc === 0 ? s1.length / 2 : 0)) >>> 0); return b.toString('hex'); })() + s1 + s2, 'hex');
    const h = Buffer.alloc(25);
    h.writeUInt16LE(1, 0); h.writeUInt32LE(25 + d.length, 4); h.writeUInt16LE(sid, 8); h.writeUInt16LE(codec, 10); h[12] = 0x20;
    h.writeUInt16LE(W, 17); h.writeUInt16LE(H, 19); h.writeUInt32LE(d.length, 21);
    return hex('E004' + h.toString('hex') + d.toString('hex'));
  };
  const surface = (sid) => hex('E004' + '0900 0000 0f000000' + Buffer.from([sid, 0, W, 0, H, 0]).toString('hex') + '20');
  const ops = [];
  const p = new GfxPipeline((o) => ops.push(o));
  p.onData(surface(0));
  p.onData(surface(1));
  p.onData(wire4(0, 0x000e, 0, meta([[0, 0, W, H]], 1), meta([[0, 0, 16, 16]], 2)));            // v1, both streams
  p.onData(hex('E004' + '0400 0000 18000000 0000 10203000 0100 0000 0000 0100 0100'));          // a fill after it: waits
  p.onData(wire4(0, 0x000e, 1, meta([[8, 8, 24, 24]], 3)));                                       // the luma alone: the last chroma
  p.onData(wire4(0, 0x000e, 2, meta([[0, 16, 32, 40]], 4)));                                      // the chroma alone: the last luma
  fmt = 'NV12';
  p.onData(wire4(1, 0x000f, 1, meta([[0, 0, W, H]], 3)));                                         // v2, no chroma yet: 4:2:0
  p.onData(wire4(1, 0x000f, 0, meta([[4, 4, 12, 12]], 1), meta([[0, 0, W, H]], 2)));             // v2, both
  await p.idle();
  const px = ops.filter((o) => o.op === 'px');
  const want = [ref444(M1, A1, false), cut(ref444(M1, A1, false), 0, 0, 16, 16), cut(ref444(M2, A1, false), 8, 8, 24, 24), cut(ref444(M2, A2, false), 0, 16, 32, 40),
    ref444(M2, null, true), cut(ref444(M1, A1, true), 4, 4, 12, 12), ref444(M1, A1, true)];
  const got = px.map((o, i) => same([...o.px], [...want[i]]) && o.id === (i < 4 ? 0 : 1));
  const order = ops.filter((o) => ['px', 'fill'].includes(o.op)).map((o) => o.op).slice(0, 3).join();
  const madeBoth = made;
  // the memory of a stream's picture before the last one used again for its next picture (a buffer for each picture made
  // some 90 MB of garbage a second at 1920 x 1080 and 30 pictures a second)
  fmt = 'I420';
  const p3 = new GfxPipeline(() => {});
  p3.onData(surface(0));
  const lumaBufs = [];
  for (const n of [1, 3, 1, 3]) {
    p3.onData(wire4(0, 0x000e, 1, meta([[0, 0, W, H]], n)));
    await p3.idle();
    lumaBufs.push(frames.at(-1).dst);
  }
  const reused = lumaBufs[2] === lumaBufs[0] && lumaBufs[3] === lumaBufs[1] && lumaBufs[1] !== lumaBufs[0];
  // no planes from the browser: the luma picture through its rectangles, the chroma one closed
  fmt = null;
  ops.length = 0;
  const p2 = new GfxPipeline((o) => ops.push(o));
  p2.onData(surface(0));
  p2.onData(wire4(0, 0x000e, 0, meta([[0, 0, 16, 8], [16, 8, 32, 16]], 1), meta([[0, 0, W, H]], 2)));
  await p2.idle();
  const video = ops.filter((o) => o.op === 'video');
  const fallback = video.length === 1 && video[0].frame === frames.at(-2) && JSON.stringify(video[0].rects) === '[{"l":0,"t":0,"r":16,"b":8},{"l":16,"t":8,"r":32,"b":16}]'
    && frames.at(-1).closed;
  // a stream's rectangles overlapping, more pixels in all than the surface (a few KB brought 10,000 over a whole 1080p
  // surface, each converted on its own): their bounding box, converted once; one past the surface draws nothing
  fmt = 'I420';
  ops.length = 0;
  const p4 = new GfxPipeline((o) => ops.push(o));
  p4.onData(surface(0));
  p4.onData(wire4(0, 0x000e, 1, meta([...Array(1000).fill([0, 0, W, H]), [W, 0, W + 8, 8]], 1)));
  await p4.idle();
  const merged = ops.filter((o) => o.op === 'px');
  const capped = merged.length === 1 && [merged[0].x, merged[0].y, merged[0].w, merged[0].h].join() === `0,0,${W},${H}` && same([...merged[0].px], [...ref444(M1, null, false)]);
  check('AVC444: overlapping rectangles of a stream converted once, as their bounding box', capped, `${merged.length} conversions`);
  // an error drawing a message's pictures (here, its statistics) still frees its places in the order: the end of frame after
  // it went out never (no acknowledgement: the server sent nothing more)
  const swallow = () => {};                      // (before, the error was thrown out of a promise)
  process.on('unhandledRejection', swallow);
  ops.length = 0;
  const p5 = new GfxPipeline((o) => ops.push(o));
  p5.stats = new Proxy({}, { set(o, k, v) { if (k === 'avc444:luma only') throw new Error('broken'); o[k] = v; return true; } });
  p5.onData(surface(0));
  p5.onData(wire4(0, 0x000e, 1, meta([[0, 0, W, H]], 1)));
  p5.onData(hex('E004' + '0c00 0000 0c000000 07000000'));                                        // end of frame 7
  const went = await Promise.race([p5.idle().then(() => true), new Promise((r) => setTimeout(() => r(false), 500))]);
  process.off('unhandledRejection', swallow);
  check('AVC444: an error drawing a message still lets what follows go out', went && ops.some((o) => o.op === 'end' && o.frame === 7)
    && ops.some((o) => o.op === 'log' && o.msg === 'gfx: broken'), ops.map((o) => o.op).join());
  // H.264 messages of many rectangles (as reported against other clients: 100,000 from a few hundred bytes took a minute,
  // 6.7 million hours): their bounding box past 64, at once; AVC420's count checked against its data; without WebCodecs,
  // H.264 refused before anything is queued (it was never offered), what follows going out
  ops.length = 0;
  const p6 = new GfxPipeline((o) => ops.push(o));
  p6.onData(surface(0));
  const many = Buffer.alloc(4 + 100000 * 10);
  many.writeUInt32LE(100000);
  for (let i = 0; i < 100000; i++) { many.writeUInt16LE(W, 8 + i * 8); many.writeUInt16LE(H, 10 + i * 8); }
  const t0 = Date.now();
  p6.onData(wire4(0, 0x000e, 1, many.toString('hex') + sps + '0000000165b80001'));
  const a420 = Buffer.alloc(25 + 14);
  a420.writeUInt16LE(1, 0); a420.writeUInt32LE(25 + 14, 4); a420.writeUInt16LE(0, 8); a420.writeUInt16LE(0x000b, 10); a420[12] = 0x20;
  a420.writeUInt16LE(W, 17); a420.writeUInt16LE(H, 19); a420.writeUInt32LE(14, 21); a420.writeUInt32LE(1000, 25);
  p6.onData(hex('E004' + a420.toString('hex')));
  p6.onData(hex('E004' + '0c00 0000 0c000000 08000000'));                                        // end of frame 8
  const went6 = await Promise.race([p6.idle().then(() => true), new Promise((r) => setTimeout(() => r(false), 2000))]);
  check('H.264: many rectangles as their bounding box at once; AVC420\'s count past its data refused', went6 && Date.now() - t0 < 1500
    && ops.filter((o) => o.op === 'px').length === 1 && ops.some((o) => o.op === 'log' && /AVC420 metablock beyond its data/.test(o.msg))
    && ops.some((o) => o.op === 'end' && o.frame === 8), `${Date.now() - t0} ms ` + ops.map((o) => o.op).join());
  globalThis.VideoDecoder = Dec0;
  globalThis.EncodedVideoChunk = Chunk0;
  {
    globalThis.VideoDecoder = undefined;            // (a browser without WebCodecs)
    const seen = [];
    const p7 = new GfxPipeline((o) => seen.push(o));
    p7.onData(surface(0));
    p7.onData(wire4(0, 0x000e, 1, meta([[0, 0, W, H]], 1)));
    p7.onData(hex('E004' + '0c00 0000 0c000000 09000000'));                                      // end of frame 9
    const went7 = await Promise.race([p7.idle().then(() => true), new Promise((r) => setTimeout(() => r(false), 500))]);
    check('H.264 without WebCodecs: refused, what follows goes out', went7 && seen.some((o) => o.op === 'log' && /H\.264 not offered/.test(o.msg))
      && seen.some((o) => o.op === 'end' && o.frame === 9), seen.map((o) => o.op).join());
  }
  check('AVC444 in full colour: v1 and v2 put together as the protocol lays them out (also part of a surface), each stream on its own decoder, the luma alone with the last chroma and the chroma alone with the last luma, 4:2:0 before any chroma, NV12 as I420, everything after in order, the memory of the picture before the last one used again; without planes, the luma picture as before',
    whole.every(Boolean) && part && got.length === 7 && got.every(Boolean) && order === 'px,px,fill' && madeBoth === 4 && fallback && reused,
    JSON.stringify({ whole, part, got, n: px.length, order, madeBoth, fallback, video: video.length, reused }));
}

// MapSurfaceToScaledOutput (Windows with 10.x capabilities) places the surface like MapSurfaceToOutput (it showed a black screen)
let map;
new GfxPipeline((o) => { if (o.op === 'map') map = o; }).onData(hex('E004' + '1700 0000 1c000000 0300 0000 10000000 20000000 00040000 00030000'));
check('MapSurfaceToScaledOutput places the surface', map?.id === 3 && map.x === 16 && map.y === 32);

// codec vectors: <codec> <w> <h> <input> <expected RGB>; RemoteFX output may differ by 1 (rounding of FreeRDP's SIMD code)
for (const line of readFileSync(new URL('./fixtures/gfx-vectors.txt', import.meta.url), 'utf8').split('\n')) {
  if (!line || line[0] === '#') continue;
  const [codec, ws, hs, input, expected] = line.split(' ');
  const w = +ws, h = +hs, src = hex(input), ref = hex(expected);
  let px;
  if (codec === 'clear') px = new ClearCodec().decode(src, w, h).px;
  else if (codec === 'nsc') px = nscDecode(src, w, h);
  else if (codec === 'rfx') px = new RfxDecoder().decode(src, w, h);
  else if (codec === 'progressive') {
    px = new Uint32Array(w * h);
    const boxes = new ProgressiveDecoder().decode(1, src, w, h);
    for (const b of boxes) for (let y = 0; y < b.h; y++) px.set(b.px.subarray(y * b.w, (y + 1) * b.w), (b.y + y) * w + b.x);
    // the areas each box's tiles wrote ("parts", put on the page as they are, without blending): opaque inside, nothing
    // written outside (the page blended every box through a new canvas)
    let bad = 0, inParts = 0;
    for (const b of boxes) {
      const inside = new Uint8Array(b.w * b.h);
      for (let i = 0; i < (b.parts?.length ?? 0); i += 4) for (let y = 0; y < b.parts[i + 3]; y++) inside.fill(1, (b.parts[i + 1] + y) * b.w + b.parts[i], (b.parts[i + 1] + y) * b.w + b.parts[i] + b.parts[i + 2]);
      for (let i = 0; i < inside.length; i++) { inParts += inside[i]; if ((b.px[i] >>> 24) !== (inside[i] ? 255 : 0)) bad++; }
    }
    check(`progressive ${w}x${h}: the areas written listed, opaque, nothing outside`, boxes.every((b) => Array.isArray(b.parts)) && inParts > 0 && bad === 0, `${bad} pixels wrong`);
  }
  let max = 0;
  for (let i = 0; i < w * h; i++) for (let c = 0; c < 3; c++) max = Math.max(max, Math.abs(((px[i] >> (8 * c)) & 255) - ref[i * 3 + c]));
  const tolerance = codec === 'rfx' || codec === 'progressive' ? 1 : 0;
  check(`${codec} ${w}x${h}`, max <= tolerance, `max diff ${max}`);
}

// ------------------------------------------------------------------ corrupt or hostile data, robustness, reference streams

/** Runs fn(module) in a worker: 'returned', 'threw: message' or, after ms, 'hung' (an endless loop must not hang the tests). */
const inWorker = (fn, ms = 3000) => new Promise((resolve) => {
  const w = new Worker(`const { parentPort } = require('node:worker_threads');
    import(${JSON.stringify(new URL('../public/assets/rdpgfx.js', import.meta.url).href)}).then((m) => {
      try { (${fn})(m); parentPort.postMessage('returned'); } catch (e) { parentPort.postMessage('threw: ' + e.message); } });`, { eval: true });
  const t = setTimeout(() => { w.terminate(); resolve('hung'); }, ms);
  w.on('message', (m) => { clearTimeout(t); w.terminate(); resolve(m); });
});
const attempt = (fn) => { try { fn(); return ''; } catch (e) { return e.message; } };

// ZGFX: every kind of token (short and long literals, matches of each distance class with short, long and overlapping
// copies, literal runs) in compressed segments across the wrap of the 2.5 MB history, after uncompressed segments:
// the output must be the reference stream, built here byte by byte
{
  const ref = new Uint8Array(2600000);
  let len = 0, seed = 1;
  const rnd = () => (seed = (seed * 1103515245 + 12345) >>> 0) >>> 24;
  const DIST = [[5, 17, 5, 0], [5, 18, 7, 32], [5, 19, 9, 160], [5, 20, 10, 672], [5, 21, 12, 1696], [6, 44, 14, 5792], [6, 45, 15, 22176],
    [7, 92, 18, 54944], [7, 93, 20, 317088], [8, 188, 20, 1365664], [8, 189, 21, 2414240]];   // prefix bits, prefix, value bits, base
  const raw = (n) => {                            // uncompressed segments (multipart) of n bytes
    const segs = [Buffer.from([0xe1, Math.ceil(n / 65000), 0, n & 255, (n >> 8) & 255, (n >> 16) & 255, n >>> 24])];   // count, then the whole size
    for (let left = n; left > 0; left -= 65000) {
      const k = Math.min(65000, left), s = Buffer.alloc(5 + k);
      s.writeUInt32LE(k + 1, 0); s[4] = 0x04;
      for (let i = 0; i < k; i++) s[5 + i] = ref[len++] = rnd();
      segs.push(s);
    }
    return new Uint8Array(Buffer.concat(segs));
  };
  const coded = (tokens) => {                     // one compressed segment
    const bits = [], put = (v, n) => { for (let i = n - 1; i >= 0; i--) bits.push(Math.floor(v / 2 ** i) & 1); };
    for (const [kind, a, b] of tokens) {
      if (kind === 'lit') {
        if (a === 0x00) put(24, 5); else if (a === 0xff) put(54, 6); else { put(0, 1); put(a, 8); }
        ref[len++] = a;
      } else if (kind === 'match') {             // distance a, count b
        const d = DIST.findLast((t) => t[3] <= a);
        put(d[1], d[0]); put(a - d[3], d[2]);
        if (b === 3) put(0, 1);
        else { let k = 0; while (4 * 2 ** (k + 1) <= b) k++; put(2 ** (k + 2) - 2, k + 2); put(b - 4 * 2 ** k, k + 2); }
        for (let i = 0; i < b; i++, len++) ref[len] = ref[len - a];
      } else {                                   // literal run of a bytes, byte aligned
        put(17, 5); put(0, 5); put(a, 15);
        while (bits.length % 8) bits.push(0);
        for (let i = 0; i < a; i++) { const v = rnd(); put(v, 8); ref[len++] = v; }
      }
    }
    const pad = (8 - bits.length % 8) % 8, o = new Uint8Array(2 + (bits.length + pad) / 8 + 1);
    o[0] = 0xe0; o[1] = 0x24;
    bits.forEach((v, i) => { o[2 + (i >> 3)] |= v << (7 - (i & 7)); });
    o[o.length - 1] = pad;
    return o;
  };
  const counts = [3, 4, 7, 8, 15, 16, 300, 4096, 5, 65, 3];
  const z = new Zgfx(), messages = [raw(2495000),
    coded([['lit', 0x00], ['lit', 0xff], ['lit', 0x41], ['match', 1, 3], ['match', 1, 100], ['run', 20],
      ...DIST.map((d, i) => ['match', d[3] + 7 + i, counts[i]]), ['match', 2450000, 1000]]),
    coded([['match', 2400000, 2000], ['match', 3000, 500], ['lit', 7]])];
  const got = Buffer.concat(messages.map((m) => z.decompress(m)));
  check('ZGFX: all token kinds across the history wrap give the reference stream', len > 2500000 && got.equals(ref.subarray(0, len)));
}
// ... and a segment gives 65535 bytes at most (these 12 bytes asked for 16 MB)
check('ZGFX: oversized segment refused', attempt(() => new Zgfx().decompress(hex('e02420c43fffffc000000005'))) === 'ZGFX: segment too long');
// one buffer for a whole message, of the size it declares: 65535 empty compressed segments held 64 KB each (4 GB from a
// 400 KB message); a message declaring more than 64 MB, or segments past what it declared, refused
{
  const n = 65535, m = new Uint8Array(7 + n * 6);
  m[0] = 0xe1; m[1] = n & 255; m[2] = n >> 8;               // declares 0 bytes
  for (let i = 0; i < n; i++) { m[7 + i * 6] = 2; m[11 + i * 6] = 0x24; m[12 + i * 6] = 0; }   // segments of 2 bytes: flags and an empty bit stream
  const used0 = process.memoryUsage().arrayBuffers, out = new Zgfx().decompress(m), grew = process.memoryUsage().arrayBuffers - used0;
  const big = new Uint8Array([0xe1, 1, 0, 0, 0, 0, 8, 5, 0, 0, 0, 0x04, 1, 2, 3, 4]);   // declares 128 MB
  const past = new Uint8Array([0xe1, 1, 0, 2, 0, 0, 0, 5, 0, 0, 0, 0x04, 1, 2, 3, 4]);   // declares 2 bytes, brings 4
  check('ZGFX: one buffer of the declared size (thousands of empty segments keep nothing), over 64 MB or past it refused',
    out.length === 0 && grew < 1 << 24 && attempt(() => new Zgfx().decompress(big)) === 'ZGFX: 134217728 bytes'
    && attempt(() => new Zgfx().decompress(past)) === 'ZGFX: segment too long', JSON.stringify({ len: out.length, grew }));
}
// a last byte (the padding bits) over the segment's other bits leaves a negative count of bits to read: nothing is read
// (an unsigned count wraps round and reads on past the data, CVE-2023-40181). Data 20 with 9 bits of padding, 00 with 255
{
  const got = ['e0242009', 'e02400ff'].map((m) => { let n = -1; return attempt(() => { n = new Zgfx().decompress(hex(m)).length; }) || n; }).join();
  check('ZGFX: padding over the bits of the segment decodes nothing', got === '0,0', got);
}

// NSCodec plane and H.264 SPS that end early end with an error instead of looping forever
let r = await inWorker((m) => { const s = new Uint8Array(21); s[0] = 5; s[16] = 1; s[20] = 0x10; m.nscDecode(s, 16, 1); });
check('NSCodec: truncated plane', r === 'threw: NSCodec: bad run', r);
// ... and a run over the last 4 bytes of a plane, which are always raw (RangeError: offset is out of bounds)
const nr = new Uint8Array(27);
nr[0] = 7; nr[16] = 1; nr.set([5, 5, 4, 1, 2, 3, 4], 20);
check('NSCodec: run over the last 4 bytes', attempt(() => nscDecode(nr, 8, 1)) === 'NSCodec: bad run');
r = await inWorker((m) => m.fixColour(Uint8Array.of(0, 0, 0, 1, 0x67, 0x42, 0xc0, 0x1f, 0, 0)));
check('H.264: SPS cut short', r === 'threw: SPS: bad Exp-Golomb code', r);

// ClearCodec: a band is 52 rows at most (each vBar of a 65536-row band kept 256 KB in the cache)
const band = Buffer.alloc(14 + 11 + 2 * 200);
band.writeUInt32LE(11 + 2 * 200, 6); band.writeUInt16LE(199, 16); band.writeUInt16LE(65535, 20);
check('ClearCodec: band of 65536 rows refused', attempt(() => new ClearCodec().decode(new Uint8Array(band), 8, 8)) === 'ClearCodec: bad band height');
// ... a residual run of 0xffffffff (its 32-bit length, read unsigned) fills the rest of the rectangle and stops there: the
// run after it is not read (a run counted past the pixels wrote past them, CVE-2024-32039). 2 pixels, then that run
{
  const res = [0x30, 0x20, 0x10, 0x02, 0x60, 0x50, 0x40, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0x90, 0x80, 0x70, 0x05];
  let px = null;
  const err = attempt(() => { px = new ClearCodec().decode(Uint8Array.from([0, 0, res.length, 0, 0, 0, ...Array(8).fill(0), ...res]), 8, 8).px; });
  check('ClearCodec: residual run of 0xffffffff fills the rest of the rectangle only', err === '' && px.length === 64 && px[0] === 0xff302010
    && px[1] === 0xff302010 && px.subarray(2).every((v) => v === 0xff605040), err || [...new Set(px)].map((v) => v.toString(16)).join());
}

// pieces starting right of the destination rectangle are left out (they threw RangeError): a RemoteFX tile, a ClearCodec subcodec
const ts = Buffer.alloc(46);
ts.writeUInt16LE(0xccc7, 0); ts.writeUInt32LE(46, 2); ts[14] = 1; ts.writeUInt16LE(1, 16); ts.fill(0x66, 22, 27);
ts.writeUInt16LE(0xcac3, 27); ts.writeUInt32LE(19, 29); ts.writeUInt16LE(2, 36);    // one tile, column 2 (x = 128)
check('RemoteFX: tile beyond the right edge', attempt(() => new RfxDecoder().decode(new Uint8Array(ts), 64, 64)) === '');
const sub = Buffer.alloc(30);
sub.writeUInt32LE(16, 10); sub.writeUInt16LE(10, 14); sub.writeUInt16LE(7, 16); sub.writeUInt16LE(1, 18); sub.writeUInt16LE(1, 20); sub.writeUInt32LE(3, 22);
// its bands within the pixels given (most): each column counted before it is gone through, those past the rectangle too, 52
// pixels for two bytes (before, uncounted: 64 MB of them, minutes of the worker); the work told to the pipeline
{
  const one = Buffer.alloc(11 + 2 * 600, 0xff), all = Buffer.concat(Array.from({ length: 50 }, () => one));
  for (let i = 0; i < 50; i++) { const o = i * one.length; all.writeUInt16LE(0, o); all.writeUInt16LE(599, o + 2); all.writeUInt16LE(0, o + 4); all.writeUInt16LE(51, o + 6); }
  const src = Buffer.concat([Buffer.alloc(14), all]);
  src.writeUInt32LE(all.length, 6);
  const c = new ClearCodec();
  c.decode(new Uint8Array(src), 8, 52);
  const work = c.work, past = attempt(() => c.decode(new Uint8Array(src), 8, 52, 10 * 600 * 52));
  check('ClearCodec: its bands\' work counted, columns past the rectangle too, and limited', work === 50 * 600 * 52 && past === 'ClearCodec: bands past the budget' && c.work === 11 * 600 * 52, `${work} ${past} ${c.work}`);
}
// its caches as long as what they hold takes, twice as long each time (whole from the first band, 10 MB a session): 40,000
// columns stored, each of its own colours, past the end of both; then each entry read back, by number: the last one stored there
{
  const c = new ClearCodec(), N = 40000, sizes = [];
  const send = (columns, to = c) => {
    const bytes = columns.flat(), src = Buffer.from([...Array(14).fill(0), ...Array(11).fill(0), ...bytes]);
    src.writeUInt32LE(11 + bytes.length, 6); src.writeUInt16LE(columns.length - 1, 16); src.writeUInt16LE(3, 20);
    return to.decode(new Uint8Array(src), columns.length, 4).px;
  };
  const row = (from, to, f) => Array.from({ length: to - from }, (_, i) => f(from + i));
  const right = (px, ns) => ns.every((n, x) => [0, 1, 2, 3].every((y) => px[y * ns.length + x] === (0xff000000 | (n & 255) << 16 | (n >> 8) << 8 | y) >>> 0));
  let ok = true;
  for (let n = 0; n < N; n += 1000) {
    ok &&= right(send(row(n, n + 1000, (i) => [0, 4, ...row(0, 4, (y) => [i & 255, i >> 8, y]).flat()])), row(n, n + 1000, (i) => i));
    sizes.push(`${c.vbars.length / 52}/${c.short.length / 52}`);
  }
  const once = new ClearCodec();                        // (5,000 at once, in one band)
  ok &&= right(send(row(0, 5000, (i) => [0, 4, ...row(0, 4, (y) => [i & 255, i >> 8, y]).flat()]), once), row(0, 5000, (i) => i)) && once.vbars.length === 8192 * 52;
  const grown = [...new Set(sizes)].join(' '), last = (i, size) => i + size * Math.floor((N - 1 - i) / size);
  let whole = true, shorts = true;
  for (let i = 0; i < 32768; i += 1024) whole &&= right(send(row(i, i + 1024, (k) => [k & 255, 0x80 | k >> 8])), row(i, i + 1024, (k) => last(k, 32768)));
  for (let i = 0; i < 16384; i += 1024) shorts &&= right(send(row(i, i + 1024, (k) => [k & 255, 0x40 | k >> 8, 0])), row(i, i + 1024, (k) => last(k, 16384)));
  check('ClearCodec: its caches grow with what they hold, up to their size and no more, with every entry in its place',
    ok && whole && shorts && grown === '2048/2048 4096/4096 8192/8192 16384/16384 32768/16384' && sizes[1] === '2048/2048' && sizes[2] === '4096/4096',
    JSON.stringify({ ok, whole, shorts, grown }));
}
check('ClearCodec: subcodec beyond the right edge', attempt(() => new ClearCodec().decode(new Uint8Array(sub), 8, 8)) === '');
// ... and one that does not fit in it, as FreeRDP (its size, from the data, asked for gigabytes): it was drawn cut
const sub9 = Buffer.alloc(54, 0xff);
sub9.fill(0, 0, 27); sub9.writeUInt32LE(40, 10); sub9.writeUInt16LE(9, 18); sub9.writeUInt16LE(1, 20); sub9.writeUInt32LE(27, 22);
check('ClearCodec: subcodec not within the rectangle left out', new ClearCodec().decode(new Uint8Array(sub9), 8, 8).px.every((v) => v === 0));
// an NSCodec subcodec is opaque whatever its alpha plane says (NSCodec alone keeps it), in its place in the rectangle
{
  const nsc = [2, 0, 0, 0, 2, 0, 0, 0, 2, 0, 0, 0, 2, 0, 0, 0, 1, 0, 0, 0, 100, 200, 0, 0, 0, 0, 0, 7];   // 2 x 1, raw planes Y Co Cg A
  const msg = Uint8Array.from([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 13 + nsc.length, 0, 0, 0, 1, 0, 1, 0, 2, 0, 1, 0, nsc.length, 0, 0, 0, 1, ...nsc]);
  const got = [...new ClearCodec().decode(msg, 4, 2).px].map((v) => v.toString(16)), alone = [...nscDecode(Uint8Array.from(nsc), 2, 1)].map((v) => v.toString(16));
  check('ClearCodec: NSCodec subcodec opaque', got.join() === '0,0,0,0,0,ff646464,ffc8c8c8,0' && alone.join() === '646464,7c8c8c8', `${got} | ${alone}`);
}
// a RemoteFX quantizer index past the list sent: an error of the decoder (TypeError before)
const tq = Buffer.from(ts);
tq.writeUInt16LE(0, 36); tq[33] = 1;                                                 // the tile at column 0, with quantizer 1 of 1
check('RemoteFX: quantizer index past the list', attempt(() => new RfxDecoder().decode(new Uint8Array(tq), 64, 64)) === 'RemoteFX: bad quantizer index');
// a tile at column 1023 (x 65472) in a region rectangle there, on a destination 64 wide and 1,100 high: neither decoded
// nor drawn (x past 16 bits, GHSA-f6v9-vx5q-vjpf; not bounded by the width, it would land in row 1023 of the destination)
{
  const rg = Buffer.alloc(23);                     // region block: 1 rectangle (65472, 0) 64 x 64
  rg.writeUInt16LE(0xccc6, 0); rg.writeUInt32LE(23, 2); rg.writeUInt16LE(1, 9); rg.writeUInt16LE(65472, 11); rg.writeUInt16LE(64, 15); rg.writeUInt16LE(64, 17);
  const t1023 = Buffer.from(ts);
  t1023.writeUInt16LE(1023, 36);
  const rfx = new RfxDecoder();
  let px = null;
  const err = attempt(() => { px = rfx.decode(new Uint8Array(Buffer.concat([rg, t1023])), 64, 1100); });
  check('RemoteFX: tile at column 1023 not drawn', err === '' && rfx.work === 0 && px.every((v) => v === 0), `${err} work ${rfx.work} drawn ${px?.filter((v) => v).length}`);
}

// RemoteFX progressive
/** RFX_PROGRESSIVE_REGION: rectangles [x, y, w, h], quantizers (5 bytes each), progressive quantizers (16), flags, tile blocks */
const region = (rects, quant, progQuant, flags, tiles, count = tiles.length) => {   // (a progressive region block)
  const t = Buffer.concat(tiles), r = Buffer.alloc(18 + 8 * rects.length);
  r.writeUInt16LE(0xccc4, 0); r[6] = 64; r.writeUInt16LE(rects.length, 7); r[9] = quant.length / 5; r[10] = progQuant.length / 16; r[11] = flags;
  r.writeUInt16LE(count, 12); r.writeUInt32LE(t.length, 14);
  rects.forEach((v, i) => v.forEach((n, k) => r.writeUInt16LE(n, 18 + 8 * i + 2 * k)));
  const b = Buffer.concat([r, Buffer.from(quant), Buffer.from(progQuant), t]);
  b.writeUInt32LE(b.length, 2);
  return new Uint8Array(b);
};
/** Tile block: type, quantizer index of the three components, column, row, rest of the header and data (blockLen by default its size) */
const tile = (type, q, x, y, rest, len) => {
  const b = Buffer.alloc(13 + rest.length);
  b.writeUInt16LE(type, 0); b[6] = b[7] = b[8] = q; b.writeUInt16LE(x, 9); b.writeUInt16LE(y, 11); Buffer.from(rest).copy(b, 13);
  b.writeUInt32LE(len ?? b.length, 2);
  return b;
};
const q6 = Array(5).fill(0x66), simple = (x, y, len) => tile(0xccc5, 0, x, y, Array(9).fill(0), len);
// tiles outside the surface are neither decoded nor kept (48 KB each, without limit)
let pd = new ProgressiveDecoder();
pd.decode(1, region([[0, 0, 64, 64]], q6, [], 1, Array.from({ length: 50 }, (_, i) => simple(100 + i, 900))), 64, 64);
check('progressive: tiles outside the surface not kept', pd.surfaces.get(1).size === 0, `kept ${pd.surfaces.get(1).size}`);
// the pixels a message makes the page keep: never more than the surface. 20 regions of 65 rectangles of 1 x 1 in opposite
// corners: before, counted as 65 pixels each while bounded() made each a box of the whole surface (20 surfaces of pixels)
{
  const corners = Array.from({ length: 65 }, (_, i) => (i % 2 ? [1023, 767, 1, 1] : [0, 0, 1, 1]));
  const msg = Buffer.concat(Array.from({ length: 20 }, () => Buffer.from(region(corners, q6, [], 0, []))));
  const boxes = new ProgressiveDecoder().decode(1, new Uint8Array(msg), 1024, 768);
  const kept = boxes.reduce((n, b) => n + b.px.length, 0);
  check('progressive: a message keeps no more pixels than its surface', kept <= 1024 * 768, `${kept} pixels for ${1024 * 768}`);
}
// a tile block shorter than its header ends the message (with length 0 it was decoded numTiles times, up to 65535)
let t0 = performance.now();
new ProgressiveDecoder().decode(1, region([[0, 0, 64, 64]], q6, [], 1, [simple(0, 0, 0)], 65535), 64, 64);
const ts0 = Buffer.from(ts);
ts0.writeUInt16LE(65535, 16); ts0.writeUInt32LE(0, 29); ts0.writeUInt16LE(0, 36);
new RfxDecoder().decode(new Uint8Array(ts0), 64, 64);
let ms = performance.now() - t0;
check('RemoteFX and progressive: tile of length 0', ms < 500, `${ms.toFixed(0)} ms`);
// upgrade pass of 30 bits (first pass quantizer 15 + 15, upgrade quantizer 0): the magnitude stops with the SRL data
pd = new ProgressiveDecoder();
const q15 = [...Array(5).fill(0xff), ...Array(5).fill(0)], p15 = [0, ...Array(15).fill(0xff)];
pd.decode(1, region([[0, 0, 64, 64]], q15, p15, 1, [tile(0xccc6, 0, 0, 0, Array(10).fill(0))]), 64, 64);
t0 = performance.now();
pd.decode(1, region([[0, 0, 64, 64]], q15, p15, 1, [tile(0xccc7, 1, 0, 0, [0xff, 1, 0, 0, 0, 1, 0, 0, 0, 1, 0, 0, 0, 0x80, 0x80, 0x80])]), 64, 64);
ms = performance.now() - t0;
check('progressive: upgrade pass of 30 bits', ms < 500, `${ms.toFixed(0)} ms`);
// without reduce-extrapolate, upgrade passes use the plain band layout (LL3 = coefficients 4032..4095)
pd = new ProgressiveDecoder();
const p1 = [50, ...Array(15).fill(0x11)];
pd.decode(1, region([[0, 0, 64, 64]], q6, p1, 0, [tile(0xccc6, 0, 0, 0, Array(10).fill(0))]), 64, 64);
pd.decode(1, region([[0, 0, 64, 64]], q6, p1, 0, [tile(0xccc7, 0, 0, 0, [0xff, 16, 0, 16, 0, ...Array(8).fill(0), ...Array(16).fill(0), ...Array(16).fill(0xff)])]), 64, 64);
const changed = [...pd.surfaces.get(1).get(0).current[0].keys()].filter((j) => pd.surfaces.get(1).get(0).current[0][j]);
check('progressive: plain upgrade pass', changed.length === 64 && changed[0] === 4032, `${changed[0]}..${changed.at(-1)}`);
// ... and that upgrade pass for a tile with no first pass is left out: nothing drawn, the tile's coefficients zero (it
// upgraded memory never written, showing what was there, CVE-2026-109242)
{
  const pu = new ProgressiveDecoder();
  let bx = null;
  const err = attempt(() => { bx = pu.decode(1, region([[0, 0, 64, 64]], q6, p1, 0, [tile(0xccc7, 0, 0, 0, [0xff, 16, 0, 16, 0, ...Array(8).fill(0), ...Array(16).fill(0), ...Array(16).fill(0xff)])]), 64, 64); });
  const st = pu.surfaces.get(1)?.get(0);
  check('progressive: upgrade pass without a first pass left out', err === '' && bx.length === 1 && bx[0].px.every((v) => v === 0) && bx[0].parts.length === 0
    && st?.bitPos === null && st.current.every((c) => c.every((v) => v === 0)), err);
}
// rectangles in opposite corners of 1920x1080 give a box each, opaque (written without blending), not one box of the whole
// screen (8 MB, almost all transparent); rectangles that fill their bounding box still give that one box
const boxes = (rects, tiles) => JSON.stringify(new ProgressiveDecoder().decode(1, region(rects, q6, [], 1, tiles), 1920, 1080)
  .map((b) => [b.x, b.y, b.w, b.h, b.px.every((v) => v >>> 24 === 255)]));
let got = boxes([[0, 0, 64, 64], [1856, 1016, 64, 64]], [simple(0, 0), simple(29, 15), simple(29, 16)]);
check('progressive: rectangles far apart, a box each', got === '[[0,0,64,64,true],[1856,1016,64,64,true]]', got);
got = boxes([[0, 0, 128, 64], [0, 64, 128, 64]], [simple(0, 0), simple(1, 0), simple(0, 1), simple(1, 1)]);
check('progressive: rectangles filling their bounding box, one box', got === '[[0,0,128,128,true]]', got);
// progressive dequantization, first and differential (RFX_TILE_DIFFERENCE) passes, plain and reduce-extrapolate layouts, a
// different quantizer for each band: only the values the RLGR decoder wrote (and LL3, made whole) are visited; the
// coefficients kept must be those of every band shifted in full, as before
{
  const PLAIN = [[4032, 64], [3840, 64], [3904, 64], [3968, 64], [3072, 256], [3328, 256], [3584, 256], [0, 1024], [1024, 1024], [2048, 1024]];
  const EXTRA = [[4015, 81], [3807, 72], [3879, 72], [3951, 64], [3007, 272], [3279, 272], [3551, 256], [0, 1023], [1023, 1023], [2046, 961]];
  const quant = [0x32, 0x54, 0x76, 0x98, 0x2a], shifts = [1, 2, 3, 4, 5, 6, 7, 8, 9, 1];   // nibbles - 1: LL3 HL3 LH3 HH3 HL2 ...
  /** RLGR1 encoding of 4096 coefficients (MS-RDPRFX 3.1.8.1.7.3, as the decoder adapts k and kr). */
  const rlgr1 = (coef) => {
    const bits = [], put = (v, n) => { for (let i = n - 1; i >= 0; i--) bits.push((v >> i) & 1); };
    let k = 1, kp = 8, kr = 1, krp = 8;
    const gr = (v) => {
      const vk = v >> kr;
      for (let i = 0; i < vk; i++) bits.push(1);
      bits.push(0);
      put(v & ((1 << kr) - 1), kr);
      if (vk === 0) krp = Math.max(0, krp - 2); else if (vk !== 1) krp = Math.min(80, krp + vk);
      kr = krp >> 3;
    };
    for (let i = 0; i < 4096;) {
      if (k) {                                    // run of zeros, then a value
        let run = 0;
        while (i + run < 4096 && !coef[i + run]) run++;
        if (i + run === 4096) break;              // trailing zeros: none sent
        i += run;
        while (run >= 1 << k) { bits.push(0); run -= 1 << k; kp = Math.min(80, kp + 4); k = kp >> 3; }
        bits.push(1); put(run, k); bits.push(coef[i] < 0 ? 1 : 0);
        gr(Math.abs(coef[i++]) - 1);
        kp = Math.max(0, kp - 6); k = kp >> 3;
      } else {
        const v = coef[i++], m = v < 0 ? -2 * v - 1 : 2 * v;
        gr(m);
        kp = m ? Math.max(0, kp - 3) : Math.min(80, kp + 3); k = kp >> 3;
      }
    }
    while (bits.length & 7) bits.push(0);
    return Array.from({ length: bits.length >> 3 }, (_, i) => bits.slice(i * 8, i * 8 + 8).reduce((a, b) => a * 2 + b, 0));
  };
  let seed = 11;
  const rnd = (n) => { seed = (seed * 1103515245 + 12345) >>> 0; return (seed >>> 8) % n; };
  const coefs = (ll) => Int16Array.from({ length: 4096 }, (_, j) => (j >= ll || !rnd(40) ? rnd(81) - 40 : 0));
  const results = [];
  for (const extrapolate of [1, 0]) {
    const bands = extrapolate ? EXTRA : PLAIN, pd = new ProgressiveDecoder(), want = [0, 1, 2].map(() => new Int16Array(4096));
    for (const diff of [0, 1, 1]) {
      const values = [0, 1, 2].map(() => coefs(bands[0][0])), data = values.map(rlgr1);
      const rest = [diff, 0xff, ...data.flatMap((d) => [d.length & 255, d.length >> 8]), 0, 0, ...data.flat()];
      pd.decode(1, region([[0, 0, 64, 64]], quant, [], extrapolate, [tile(0xccc6, 0, 0, 0, rest)]), 64, 64);
      values.forEach((b, c) => {
        if (!rlgrDecode(Uint8Array.from(data[c]), 1, new Int16Array(4096)).every((v, j) => v === b[j])) results.push(false);   // (the encoder above)
        for (let j = bands[0][0] + 1; j < 4096; j++) b[j] += b[j - 1];
        bands.forEach(([off, len], i) => { for (let j = off; j < off + len; j++) want[c][j] = (diff ? want[c][j] : 0) + (b[j] << shifts[i]); });
      });
      const got = pd.surfaces.get(1).get(0).current;
      results.push(want.every((w, c) => w.every((v, j) => v === got[c][j])));
    }
  }
  check('progressive: dequantization of first and differential passes, both layouts', results.every(Boolean), results.join());
}

// reduce-extrapolate inverse DWT: a level whose three high bands are all 0 is interpolated from its LL band (most tiles of
// an animation at level 1); the result must be the whole transform's (written out here as the decoder did it before), with
// LL only, LL at the int16 limits, a single coefficient at each end of each level's high bands, and a few at random
{
  const clamp = (v) => (v < -32768 ? -32768 : v > 32767 ? 32767 : v), half = (v) => (v + (v >>> 31)) >> 1;
  const line = (L, lo, ls, H, ho, hs, O, oo, os, nL, nH) => {
    const l0 = lo;
    let H0 = H[ho], X0 = clamp(L[lo] - H0), X2 = X0;
    for (let j = 1; j < nH; j++, oo += 2 * os) {
      lo += ls; ho += hs;
      const H1 = H[ho];
      X2 = clamp(L[lo] - half(H0 + H1));
      O[oo] = X0; O[oo + os] = clamp(half(X0 + X2) + 2 * H0);
      X0 = X2; H0 = H1;
    }
    O[oo] = X2;
    if (nL <= nH) { O[oo + os] = clamp(X2 + 2 * H0); return; }
    X0 = clamp(L[l0 + nH * ls] - (nL === nH + 1 ? H0 : half(H0)));
    O[oo + os] = clamp(half(X0 + X2) + 2 * H0); O[oo + 2 * os] = X0;
    if (nL > nH + 1) O[oo + 3 * os] = clamp(half(X0 + L[l0 + (nH + 1) * ls]));
  };
  const whole = (b) => {
    const t = new Int16Array(4096);
    for (const [off, level] of [[3807, 3], [3007, 2], [0, 1]]) {
      const nL = (64 >> level) + 1, nH = level === 1 ? 31 : (64 + (1 << (level - 1))) >> level, W = nL + nH;
      const LH = off + nH * nL, HH = LH + nL * nH, LL = HH + nH * nH;
      for (let r = 0; r < nL; r++) line(b, LL + r * nL, 1, b, off + r * nH, 1, t, r * W, 1, nL, nH);
      for (let r = 0; r < nH; r++) line(b, LH + r * nL, 1, b, HH + r * nH, 1, t, (nL + r) * W, 1, nL, nH);
      for (let c = 0; c < W; c++) line(t, c, W, t, nL * W + c, W, b, off + c, W, nL, nH);
    }
    return b;
  };
  let seed = 7;
  const rnd = (n) => { seed = (seed * 1103515245 + 12345) >>> 0; return (seed >>> 8) % n; };
  const cases = [];
  const ll = () => { const b = new Int16Array(4096); for (let j = 4015; j < 4096; j++) b[j] = rnd(4000) - 2000; return b; };
  cases.push(ll(), Int16Array.from({ length: 4096 }, (_, j) => (j < 4015 ? 0 : j & 1 ? 32767 : -32768)));
  for (const j of [0, 1, 3005, 3006, 3007, 3008, 3805, 3806, 3807, 3808, 4013, 4014]) { const b = ll(); b[j] = rnd(2) ? 1 : -300; cases.push(b); }
  for (let k = 0; k < 20; k++) { const b = ll(), [from, to] = [[0, 3007], [3007, 3807], [3807, 4015]][k % 3]; for (let i = rnd(4); i >= 0; i--) b[from + rnd(to - from)] = rnd(600) - 300; cases.push(b); }
  const bad = cases.filter((b) => { const got = b.slice(), want = whole(b.slice()); idwtExtrapolate(got); return got.some((v, j) => v !== want[j]); });
  check('progressive: levels with no high bands interpolated, as the whole transform', bad.length === 0, `${bad.length} of ${cases.length} differ`);
}

// quantizer index or quality past the lists sent: an error of the decoder (TypeError before)
const progErr = (t) => attempt(() => new ProgressiveDecoder().decode(1, region([[0, 0, 64, 64]], q6, [], 1, [t]), 64, 64));
got = [progErr(tile(0xccc5, 1, 0, 0, Array(9).fill(0))), progErr(tile(0xccc6, 0, 0, 0, [0, 5, ...Array(8).fill(0)]))].join(' | ');
check('progressive: quantizer index or quality past the lists', got === 'RemoteFX progressive: bad quantizer index | RemoteFX progressive: bad quantizer index', got);

// pipeline: one faulty PDU does not take the ones after it (the end of frame above all); H.264 queue never stalls
const pdu = (cmd, body) => { const h = Buffer.alloc(8); h.writeUInt16LE(cmd, 0); h.writeUInt32LE(8 + body.length, 4); return Buffer.concat([h, Buffer.from(body)]); };
const msg = (...pdus) => new Uint8Array(Buffer.concat([Buffer.from([0xe0, 0x04]), ...pdus]));
const create = (id) => pdu(9, [id, 0, 64, 0, 64, 0, 0x20]), end = (f) => pdu(12, [f, 0, 0, 0]);
const w2s = (id, codec, data) => {
  const b = Buffer.alloc(17);
  b.writeUInt16LE(id, 0); b.writeUInt16LE(codec, 2); b[4] = 0x20; b.writeUInt16LE(64, 9); b.writeUInt16LE(64, 11); b.writeUInt32LE(data.length, 13);
  return pdu(1, Buffer.concat([b, data]));
};
const badClear = Buffer.alloc(27);
badClear.writeUInt32LE(13, 10); badClear.writeUInt16LE(8, 18); badClear.writeUInt16LE(8, 20); badClear[26] = 3;   // subcodec id 3
let ops = [];
attempt(() => new GfxPipeline((o) => ops.push(o.op)).onData(msg(create(1), w2s(1, 8, badClear), end(5))));
check('a faulty PDU does not drop the rest of the message', ops.join() === 'create,log,end', ops.join());
// a ZGFX payload of no output (E0 20 00) and one of 7 bytes (an end of frame cut short): nothing, and no error; each PDU
// needs its 8-byte header (an empty output was a NULL buffer, GHSA-2c9x-4gr7-hrwx)
{
  const seen = [], g = new GfxPipeline((o) => seen.push(o.op));
  const err = [hex('E02000'), hex('E004 0c00 0000 0800 00')].map((m) => attempt(() => g.onData(m))).join('|');
  check('GFX: a payload of 0 or 7 bytes gives nothing', new Zgfx().decompress(hex('E02000')).length === 0 && err === '|' && seen.length === 0, `${err} ${seen}`);
}

// uncompressed pixels (B, G, R, A, read a word at a time): alpha kept on an ARGB surface, 255 on the others; data shorter
// than its rectangle (4 bytes a pixel, as MS-RDPEGFX says) refused (before, a message of a few bytes had the whole
// rectangle made, each time: a 4K one from 20 bytes)
{
  const px = [], logs = [];
  const raw3 = (id, n) => { const b = Buffer.alloc(17); b.writeUInt16LE(id, 0); b[4] = 0x20; b.writeUInt16LE(3, 9); b.writeUInt16LE(1, 11); b.writeUInt32LE(n, 13); return pdu(1, Buffer.concat([b, Buffer.from([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12].slice(0, n))])); };
  new GfxPipeline((o) => { if (o.op === 'px') px.push([...o.px].map((v) => v.toString(16)).join(' ')); if (o.op === 'log') logs.push(o.msg); })
    .onData(msg(pdu(9, [1, 0, 3, 0, 1, 0, 0x20]), pdu(9, [2, 0, 3, 0, 1, 0, 0x21]), raw3(1, 12), raw3(2, 12), raw3(1, 10)));
  check('uncompressed pixels, with and without alpha; data shorter than its rectangle refused',
    px.join(' | ') === 'ff010203 ff050607 ff090a0b | 4010203 8050607 c090a0b' && logs.join() === 'gfx: GFX: uncompressed 3 x 1 in 10 bytes', JSON.stringify({ px, logs }));
}

// sizes from the data: surfaces and output up to 32766 a side (RDP), each rectangle within its surface (one of 65535 x 65535
// asked for 16 GB; with right < left it threw RangeError)
ops = [];
const logs = [], le32 = (v) => [v & 255, (v >> 8) & 255, (v >> 16) & 255, v >>> 24];
const surface = (id, w, h) => pdu(9, [id, 0, w & 255, w >> 8, h & 255, h >> 8, 0x20]);
// (n: bytes of data, 4 a pixel)
const raw = (l, t, r, b, n = 0) => { const x = Buffer.alloc(17 + n); x.writeUInt16LE(2, 0); x[4] = 0x20; [l, t, r, b].forEach((v, i) => x.writeUInt16LE(v, 5 + 2 * i)); x.writeUInt32LE(n, 13); return pdu(1, x); };
new GfxPipeline((o) => { ops.push(o.op); if (o.op === 'log') logs.push(o.msg); }).onData(msg(surface(1, 40000, 10), pdu(14, [...le32(40000), ...le32(10), ...le32(0)]),
  surface(2, 64, 64), raw(10, 0, 5, 4), raw(0, 0, 65, 4), raw(0, 0, 4, 4, 64)));
check('surfaces, output and rectangles within the limits', ops.join() === 'log,log,create,log,log,px' && logs.join(' | ') ===
  'gfx: GFX: surface of 40000 x 10 | gfx: GFX: output of 40000 x 10 | gfx: GFX: rectangle outside the surface | gfx: GFX: rectangle outside the surface', `${ops} ${logs.join(' | ')}`);

globalThis.VideoDecoder = class {               // as WebCodecs: a key frame first, then one frame per chunk; close() ends it all silently
  constructor(o) { Object.assign(this, { o, key: false, closed: false }); }
  configure() {}
  decode(c) {
    if (!this.key && c.type !== 'key') throw new Error('A key frame is required after configure() or flush().');
    this.key = true;
    setTimeout(() => { if (!this.closed) this.o.output({ close() {} }); }, 1);
  }
  close() { this.closed = true; }
};
globalThis.EncodedVideoChunk = class { constructor(o) { Object.assign(this, o); } };
const avc = (id, au) => { const meta = Buffer.alloc(14); meta.writeUInt32LE(1); meta.writeUInt16LE(64, 8); meta.writeUInt16LE(64, 10); return w2s(id, 0x0b, Buffer.concat([meta, au])); };
const key = (n) => Buffer.concat([hex('000000016742c01f8c8d4020030d00f08846a0 0000000168ce3c80 0000000165'), Buffer.alloc(n, 0x55)]);
const delta = Buffer.concat([hex('0000000141'), Buffer.alloc(3000, 0x55)]);
const acks = [];
let shown = 0;
const pipeline = () => { acks.length = shown = 0; return new GfxPipeline((o) => { if (o.op === 'end') acks.push(o.frame); if (o.frame?.close) shown++; }); };
let gp = pipeline();
attempt(() => gp.onData(msg(create(1), avc(1, key(200000)), end(1))));             // its NAL is too long to spread into push()
for (let f = 2; f <= 4; f++) attempt(() => gp.onData(msg(avc(1, delta), end(f))));
await new Promise((res) => setTimeout(res, 50));
check('H.264: key frame of 200 KB', acks.join() === '1,2,3,4' && shown === 4, `acks ${acks.join()}, frames ${shown}`);
gp = pipeline();
attempt(() => gp.onData(msg(create(1), avc(1, Buffer.concat([hex('000000016742c01f8c8d4020030d00f08846a0'), delta])), end(1))));   // SPS, no IDR
attempt(() => gp.onData(msg(avc(1, key(1000)), end(2))));
await new Promise((res) => setTimeout(res, 50));
check('H.264: decoder refusing the first frame', acks.join() === '1,2' && shown === 1, `acks ${acks.join()}, frames ${shown}`);
gp = pipeline();
attempt(() => gp.onData(msg(create(1), avc(1, key(1000)), end(1))));
attempt(() => gp.onData(msg(pdu(10, [1, 0]), create(2), end(2))));                 // deleted while its frame is decoding
await new Promise((res) => setTimeout(res, 50));
check('H.264: surface deleted while its frame decodes', acks.join() === '1,2', acks.join());
// a recording made into a video: idle() once every frame given was decoded and went out (its picture is taken then), at once
// with nothing waiting; decoded in software there (every picture out at once)
{
  const Dec0 = globalThis.VideoDecoder;
  let configured = null;
  globalThis.VideoDecoder = class extends Dec0 { configure(c) { configured = c; } };
  gp = pipeline();
  gp.software = true;
  attempt(() => gp.onData(msg(create(1), avc(1, key(1000)), end(1))));
  attempt(() => gp.onData(msg(avc(1, delta), end(2))));
  const before = shown;
  const idled = await Promise.race([gp.idle().then(() => true), new Promise((r) => setTimeout(() => r(false), 2000))]);   // (never: said, not waited for)
  const after = shown;
  const empty = await Promise.race([gp.idle().then(() => 'at once'), new Promise((r) => setTimeout(() => r('waited'), 50))]);
  globalThis.VideoDecoder = Dec0;
  check('H.264: idle once every frame given went out, at once with none; decoded in software for a video', idled && before === 0 && after === 2 && empty === 'at once'
    && configured?.hardwareAcceleration === 'prefer-software', JSON.stringify({ idled, before, after, empty, configured }));
}
// an SPS in the last bytes of an access unit gives no codec string (it read past the end: TypeError)
const avcLogs = [];
new GfxPipeline((o) => { if (o.op === 'log') avcLogs.push(o.msg); }).onData(msg(create(1), avc(1, hex('0000000167 42'))));
check('H.264: SPS in the last bytes', avcLogs.length === 0, avcLogs.join());

// what a server can make the page hold: all the surfaces within 4 times the output (at least 1920 x 1080: a surface for each
// monitor and a few more), the bitmap cache within 100 MB (each slot a rectangle inside its surface), an output of at most
// 8192 x 8192 pixels; before, any number of surfaces of 32766 x 32766 and 65,535 cache slots of any size
{
  const ops = [], logs = [];
  const g = new GfxPipeline((o) => { ops.push(o.op); if (o.op === 'log') logs.push(o.msg); });
  const reset = (w, h) => pdu(14, [...le32(w), ...le32(h), ...le32(0)]);
  const s2c = (id, slot, l, t, r, b) => { const x = Buffer.alloc(20); x.writeUInt16LE(id, 0); x.writeUInt16LE(slot, 10); [l, t, r, b].forEach((v, i) => x.writeUInt16LE(v, 12 + 2 * i)); return pdu(6, x); };
  const evict = (slot) => pdu(8, [slot & 255, slot >> 8]);
  g.onData(msg(reset(1920, 1080), surface(1, 1920, 1080), surface(2, 1920, 1080), surface(3, 1920, 1080), surface(4, 1920, 1080),
    surface(1, 1920, 1080), surface(5, 1920, 1080)));
  const surfaces = [ops.join(), logs.join()];
  ops.length = logs.length = 0;
  g.onData(msg(reset(4096, 4096), surface(6, 4096, 4096), s2c(6, 1, 0, 0, 4096, 4096), s2c(6, 2, 0, 0, 4096, 4096), evict(1), s2c(6, 2, 0, 0, 4096, 4096),
    s2c(6, 2, 0, 0, 4096, 4096), s2c(6, 3, 0, 0, 4097, 10), s2c(6, 3, 10, 0, 5, 10), s2c(99, 3, 0, 0, 1, 1), reset(8192, 8193)));
  check('GFX: surfaces within 4 times the output, bitmap cache within 100 MB and inside its surface, output up to 8192 x 8192',
    surfaces[0] === 'reset,create,create,create,create,create,log' && surfaces[1] === 'gfx: GFX: surfaces of 10368000 pixels'
    && ops.join() === 'reset,create,s2c,log,evict,s2c,s2c,log,log,log,log' && logs.join(' | ') === 'gfx: GFX: bitmap cache over 100 MB | '
      + 'gfx: GFX: cache rectangle outside its surface | gfx: GFX: cache rectangle outside its surface | gfx: GFX: cache rectangle outside its surface | gfx: GFX: output of 8192 x 8193',
    JSON.stringify({ surfaces, ops, logs }));
}
// ... each no larger than the output (before, one of 16384 x 16384, a gigabyte, passed within the 4 times of a 4K output)
{
  const ops = [], logs = [];
  const g = new GfxPipeline((o) => { ops.push(o.op); if (o.op === 'log') logs.push(o.msg); });
  g.onData(msg(pdu(14, [...le32(3840), ...le32(2160), ...le32(0)]), surface(7, 3840, 2160), surface(8, 7680, 2160)));
  check('GFX: each surface no larger than the output', [ops.join(), logs.join()].join(' / ') === 'reset,create,log / gfx: GFX: surface of 7680 x 2160 larger than the output',
    [ops.join(), logs.join()].join(' / '));
}
// ... but for a window's (RemoteApp), as large as the desktop: its sides up to a multiple of 64, as Windows Server 2022 makes
// them (before, that window was refused and not drawn): 1920 x 1088 for 1920 x 1080, three of them maximized with the desktop's
// own; 1984 x 1152 for 1930 x 1100, only the window's part of it drawn. No more than that: a row or a column of pixels over it,
// and as many windows as a hostile server likes, refused as before; and the output it declares, past the page's, gives it nothing
{
  const run = (w, h, surfaces, asked = 0) => {
    const ops = [];
    const g = new GfxPipeline((o) => ops.push(o));
    g.asked = asked;
    g.onData(msg(pdu(14, [...le32(w), ...le32(h), ...le32(0)]), ...surfaces));
    return [ops.filter((o) => o.op === 'create').length, ...new Set(ops.filter((o) => o.op === 'log').map((o) => o.msg.replace(/^gfx: GFX: /, '')))].join(' / ');
  };
  const own = 1920 * 1080, win = (n, w = 1920, h = 1088) => Array.from({ length: n }, (_, i) => surface(10 + i, w, h));
  const seen = [run(1920, 1080, [surface(1, 1920, 1080), ...win(3)]), run(1920, 1080, [surface(1, 1920, 1080), ...win(3)], own), run(1930, 1100, win(1, 1984, 1152), 1930 * 1100),
    run(2560, 1440, win(1, 2560, 1472), 2560 * 1440), run(1920, 1080, win(1, 1920, 1089)), run(1920, 1080, win(1, 1984, 1088)), run(1930, 1100, win(1, 1984, 1153)),
    run(1920, 1080, win(200)), run(8192, 8192, win(200, 2400, 1080), own)];
  check('GFX: a window as large as the desktop has its surface, up to a multiple of 64 a side; no more, nor any number of them', seen.join(' | ')
    === '4 | 4 | 1 | 1 | 0 / surface of 1920 x 1089 larger than the output | 0 / surface of 1984 x 1088 larger than the output | 0 / surface of 1984 x 1153 larger than the output'
      + ' | 4 / surfaces of 10444800 pixels | 4 / surfaces of 12960000 pixels', seen.join(' | '));
}
// ... and measured against the desktop the page asked for when it said it (the worker's 'size': its bounding box, scaled),
// not only against what the server declares: a hostile server declaring 8192 x 8192 for a 1920 x 1080 page gets surfaces
// of 4 x (1920 x 1080 x 1.25) pixels at most (before, 4 x 8192 x 8192: a gigabyte); a page that asks for more later (a
// larger window, more monitors) has room for it
{
  const ops = [], logs = [];
  const g = new GfxPipeline((o) => { ops.push(o.op); if (o.op === 'log') logs.push(o.msg); });
  g.asked = 1920 * 1080;
  g.onData(msg(pdu(14, [...le32(8192), ...le32(8192), ...le32(0)]), surface(1, 2400, 1080), surface(2, 2400, 1080), surface(3, 2400, 1080), surface(4, 2400, 1080),
    surface(5, 2400, 1080), surface(6, 4096, 4096)));
  const hostile = [ops.join(), logs.join(' | ')];
  ops.length = logs.length = 0;
  g.asked = 3840 * 2160;                                 // (a 4K window asked later)
  g.onData(msg(pdu(10, [5, 0]), pdu(14, [...le32(3840), ...le32(2160), ...le32(0)]), surface(7, 3840, 2160)));
  check('GFX: surfaces measured against the desktop the page asked for, not only the output a server declares', JSON.stringify([hostile, ops.join(), logs.join()])
    === JSON.stringify([['reset,create,create,create,create,log,log', 'gfx: GFX: surfaces of 12960000 pixels | gfx: GFX: surface of 4096 x 4096 larger than the output'],
      'reset,create', '']), JSON.stringify([hostile, ops, logs]));
}

// ZGFX: a match reaches 2.5 MB back at most, the history (its tokens reach 33 MB: it read before the ring, giving zeros)
check('ZGFX: match beyond the history refused', attempt(() => new Zgfx().decompress(hex('e024bf0000000006'))) === 'ZGFX: match beyond the history');

// H.264: a VUI that says nothing of reordering (here with chroma location, timing and HRD, no bitstream_restriction) gets
// "no reordering" too, where it goes, its fields kept (a decoder may hold each frame until later ones come, and none comes
// before it is acknowledged)
{
  const bits = (...f) => f.flatMap(([n, v]) => Array.from({ length: n }, (_, i) => Math.floor(v / 2 ** (n - 1 - i)) & 1));
  const ue = (v) => { const z = Math.floor(Math.log2(v + 1)); return [[z, 0], [z + 1, v + 1]]; };
  const esc = (r) => { const o = []; let z = 0; for (const b of r) { if (z >= 2 && b <= 3) { o.push(3); z = 0; } o.push(b); z = b ? 0 : z + 1; } return o; };
  const au = (b) => {                             // SPS NAL unit: the RBSP, its stop bit, escaped
    b = [...b, 1];
    while (b.length & 7) b.push(0);
    return Buffer.from([0, 0, 0, 1, 0x67, ...esc(Array.from({ length: b.length / 8 }, (_, i) => b.slice(i * 8, i * 8 + 8).reduce((a, x) => a * 2 + x, 0)))]);
  };
  // the SPS above up to vui_parameters_present_flag; the rest of a VUI: chroma location, timing, NAL HRD (one CPB), no VCL
  // HRD, low_delay_hrd_flag, pic_struct_present_flag
  const head = [[8, 66], [8, 0xc0], [8, 31], ...ue(0), ...ue(11), ...ue(0), ...ue(12), ...ue(1), [1, 0], ...ue(63), ...ue(47), [1, 1], [1, 1], [1, 0], [1, 1]];
  const rest = [[1, 1], ...ue(0), ...ue(1), [1, 1], [32, 1], [32, 60], [1, 0], [1, 1], ...ue(0), [4, 2], [4, 3], ...ue(9999), ...ue(4999), [1, 1],
    [5, 23], [5, 23], [5, 23], [5, 24], [1, 0], [1, 0], [1, 0]];
  const bt709 = [[1, 1], [3, 5], [1, 1], [1, 1], [8, 1], [8, 1], [8, 1]], none = [[1, 1], [1, 1], ...ue(2), ...ue(1), ...ue(16), ...ue(16), ...ue(0), ...ue(1)];
  const got = Buffer.from(fixColour(au(bits(...head, [1, 0], [1, 0], [1, 0], ...rest, [1, 0])))).toString('hex');
  const want = au(bits(...head, [1, 0], [1, 0], ...bt709, ...rest, ...none)).toString('hex');
  check('SPS colour rewrite: no reordering added to a VUI without it', got === want, `${got} | ${want}`);
}

// diagnostic mode: a WireToSurface1 too short to name its codec, last in the message, counted without one (its codec was
// read outside the PDU's own error handling: the message threw, its other PDUs lost)
{
  const ops = [], g = new GfxPipeline((o) => ops.push(o.op));
  g.stats = {};
  const err = attempt(() => g.onData(msg(end(1), pdu(1, [1, 0]))));
  check('GFX statistics: a short WireToSurface1 at the end of a message', err === '' && g.stats.wireToSurface1 === 1 && ops.join() === 'end,log', `${err} ${JSON.stringify(g.stats)} ${ops}`);
}

// SurfaceToSurface: its rectangle inside its surface and each copy inside the other, as FreeRDP checks (one of 65535 x
// 65535 grew the page's scratch canvas to that size, kept for good); on the page, a copy never past its surface either; the
// page asked for a full picture when the pipeline says so
{
  const ops = [], logs = [];
  const g = new GfxPipeline((o) => { ops.push(o.op); if (o.op === 'log') logs.push(o.msg); });
  const s2s = (src, dst, rect, ...pts) => {
    const x = Buffer.alloc(14 + pts.length * 4);
    x.writeUInt16LE(src, 0); x.writeUInt16LE(dst, 2); rect.forEach((v, i) => x.writeUInt16LE(v, 4 + 2 * i)); x.writeUInt16LE(pts.length, 12);
    pts.forEach(([px, py], i) => { x.writeUInt16LE(px, 14 + i * 4); x.writeUInt16LE(py, 16 + i * 4); });
    return pdu(5, x);
  };
  g.onData(msg(surface(1, 64, 64), surface(2, 32, 32), s2s(1, 1, [0, 0, 65535, 65535], [0, 0]), s2s(1, 2, [0, 0, 64, 64], [0, 0]),
    s2s(1, 2, [0, 0, 16, 16], [16, 16], [17, 0]), s2s(1, 2, [0, 0, 16, 16], [16, 16])));
  const { GfxSurfaces } = await import('../public/assets/gfxsurfaces.js');
  const doc0 = globalThis.document, made = [], ctx = new Proxy({}, { get: (o, k) => (k in o ? o[k] : () => {}) });
  globalThis.document = { createElement: () => { const c = { width: 0, height: 0, getContext: () => ctx }; made.push(c); return c; } };
  let asked = 0;
  const page = new GfxSurfaces({ out: () => ({ ctx }), dirty() {}, reset() {}, ack() {}, log() {}, note() {}, refresh: () => asked++ });
  page.apply({ op: 'create', id: 1, w: 64, h: 64 });
  page.apply({ op: 's2s', src: 1, dst: 1, rect: { l: 0, t: 0, r: 65535, b: 65535 }, pts: [[0, 0]] });
  page.apply({ op: 'refresh' });
  globalThis.document = doc0;
  check('SurfaceToSurface within its surfaces; the page\'s scratch canvas within the surface; a full picture asked for',
    ops.join() === 'create,create,log,log,log,s2s' && logs.join(' | ') === 'gfx: GFX: copy rectangle outside its surface | gfx: GFX: copy outside its surface | gfx: GFX: copy outside its surface'
    && made.length === 2 && made[1].width === 64 && made[1].height === 64 && asked === 1, `${ops} ${logs.join(' | ')} ${made.map((c) => c.width + 'x' + c.height)} ${asked}`);
}

// RemoteFX progressive tile state (48 KB a tile): a surface id used again starts with none (the tiles of the surface before
// stayed); a simple tile keeps no signs (only upgrade passes need them, after a progressive first pass); past maxTiles in
// all, the oldest is dropped (thousands of 1 x 1 surfaces kept 48 KB each)
{
  const g = new GfxPipeline(() => {});
  const w2s2 = (id, data) => { const b = Buffer.alloc(13); b.writeUInt16LE(id, 0); b.writeUInt16LE(9, 2); b.writeUInt32LE(data.length, 9); return pdu(2, Buffer.concat([b, Buffer.from(data)])); };
  g.onData(msg(surface(1, 64, 64), w2s2(1, region([[0, 0, 64, 64]], q6, [], 1, [simple(0, 0)]))));
  const before = g.prog.surfaces.get(1)?.size, simpleSign = g.prog.surfaces.get(1)?.get(0)?.sign;
  g.onData(msg(surface(1, 64, 64)));
  const after = g.prog.surfaces.get(1)?.size ?? 0;
  const pd = new ProgressiveDecoder();
  pd.decode(1, region([[0, 0, 64, 64]], q6, p1, 0, [tile(0xccc6, 0, 0, 0, Array(10).fill(0))]), 64, 64);
  const firstSign = !!pd.surfaces.get(1).get(0).sign;
  pd.maxTiles = 3;
  pd.decode(2, region([[0, 0, 320, 64]], q6, [], 1, [0, 1, 2, 3, 4].map((x) => simple(x, 0))), 320, 64);
  const keys = [...pd.surfaces.get(1).keys(), ...pd.surfaces.get(2).keys()].join();
  check('progressive: tile state dropped with an id used again, no signs for simple tiles, the oldest dropped past the limit',
    before === 1 && simpleSign === null && after === 0 && firstSign && pd.kept?.size === 3 && keys === '2,3,4', JSON.stringify({ before, simpleSign: !!simpleSign, after, firstSign, keys }));
}

// H.264: pictures matched to their chunks, given up on, asked for again; decoders closed with their surface or pipeline
{
  const Dec0 = globalThis.VideoDecoder, decs = [];
  let noSoft = false;                             // (a browser with no H.264 in software)
  globalThis.VideoDecoder = class {              // outputs only when told: out(i), the picture of its i-th chunk, with that chunk's time
    constructor(o) { Object.assign(this, { o, chunks: [], closed: false }); decs.push(this); }
    static isConfigSupported(c) { return Promise.resolve({ supported: !noSoft && c.hardwareAcceleration === 'prefer-software' }); }
    configure(c) { this.how = c.hardwareAcceleration ?? ''; }
    decode(c) { this.chunks.push(c.timestamp); }
    close() { this.closed = true; }
    out(i) { const f = { timestamp: this.chunks[i], closed: false, close() { this.closed = true; } }; this.o.output(f); return f; }
  };
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  let ops = [], g;
  const start = () => { g?.dispose(); ops = []; decs.length = 0; g = new GfxPipeline((o) => ops.push(o)); };
  const ends = () => ops.filter((o) => o.op === 'end').map((o) => o.frame).join();
  const avc444 = (id, ...streams) => {            // LC 0: [rectangles, access unit] of the luma stream, then of the chroma one
    const parts = streams.map(([rects, au]) => {
      const m = Buffer.alloc(4 + rects.length * 10);
      m.writeUInt32LE(rects.length);
      rects.forEach((r, i) => r.forEach((v, k) => m.writeUInt16LE(v, 4 + i * 8 + k * 2)));
      return Buffer.concat([m, au]);
    });
    const head = Buffer.alloc(4);
    head.writeUInt32LE(parts[0].length);
    return w2s(id, 0x0e, Buffer.concat([head, ...parts]));
  };
  const box = (r) => [r.l, r.t, r.r, r.b].join();
  const both = (id) => avc444(id, [[[0, 0, 64, 64]], key(100)], [[[0, 0, 64, 64]], key(100)]);

  // the decoder drops a chunk: the next picture is the next chunk's (it was taken for the dropped one's, and every one after
  // it shifted by one), the dropped one's operations go without a picture; its own, late, with nothing left to draw, is freed
  start();
  g.onData(msg(create(1), avc(1, key(100)), end(1)));
  g.onData(msg(avc(1, delta), end(2)));
  g.onData(msg(avc(1, delta), end(3)));
  const f0 = decs[0].out(0), f2 = decs[0].out(2), late = decs[0].out(1);
  const shown = ops.filter((o) => o.op === 'video').map((o) => (o.frame === f0 ? 0 : o.frame === f2 ? 2 : o.frame ? 'other' : '-')).join();
  check('H.264: each picture with its own chunk, a dropped one\'s operations without', shown === '0,-,2' && ends() === '1,2,3' && late.closed, `${shown} | ${ends()}`);

  // pictures of 4096 x 2304 for a surface of 64 x 64 (28 KB each, 9 s of the page's thread): none decoded, in either codec; one
  // whose SPS did not say it, freed, and no more decoded
  const vast = Buffer.concat([hex('0000000167 42c0338c8d400800090c80 0000000168ce3c80 0000000165'), Buffer.alloc(100, 0x55)]);
  const vastAt = [];
  for (const m of [avc(1, vast), avc444(1, [[[0, 0, 64, 64]], vast], [[[0, 0, 64, 64]], vast])]) {
    start();
    g.onData(msg(create(1), m, end(1)));
    vastAt.push(decs.flatMap((x) => x.chunks).length, ops.filter((o) => o.op === 'log').length, ops.filter((o) => o.op === 'refresh').length, ends());
  }
  start();
  g.onData(msg(create(1), create(2), both(1), avc(2, key(100)), end(1)));
  const lied = decs.map((x) => { const f = { timestamp: x.chunks[0], codedWidth: 4096, codedHeight: 2304, close() { this.closed = true; } }; x.o.output(f); return f.closed; });
  g.onData(msg(avc(2, key(100)), both(1), end(2)));
  vastAt.push(lied.join(), decs.flatMap((x) => x.chunks).length, ops.filter((o) => o.op === 'video' && o.frame).length, ends());
  check('H.264: a picture far larger than its surface not decoded, nor shown', vastAt.join('|') === '0|1|1|1|0|2|1|1|true,true,true|3|0|1,2', vastAt.join('|'));

  // a decoder failing: a full picture asked for (its next decoder needs a key frame, which may not come otherwise), once in a
  // while however often it fails
  start();
  g.onData(msg(create(1), avc(1, key(100)), end(1)));
  decs[0].o.error(new Error('broken'));
  g.onData(msg(avc(1, key(100)), end(2)));
  decs[1].o.error(new Error('broken'));
  check('H.264: a failing decoder asks for a full picture, once in a while', ops.filter((o) => o.op === 'refresh').length === 1 && ends() === '1,2', ops.map((o) => o.op).join());

  // a decoder that gives nothing for a second: what waits for its pictures goes without them (the end of frame waited for
  // good: no acknowledgement, and the server sent nothing more); a picture after that is drawn all the same, once, and one with
  // nothing left to draw freed (every one was: a desktop whose first picture took over a second stayed black)
  start();
  g.onData(msg(create(1), avc(1, key(100)), end(1)));
  g.onData(msg(avc(1, delta), end(2)));
  const waited = ends() === '';
  await sleep(1300);
  const early = ops.filter((o) => o.op === 'refresh' || o.frame?.close).length, gone = decs[0].out(0), kept = decs[0].out(1), lateOps = ops.filter((o) => o.frame?.close);
  check('H.264: a decoder silent for a second is given up on, and its pictures drawn when they come', waited && ends() === '1,2' && early === 0 && !gone.closed && !kept.closed
    && lateOps.map((o) => [o.op, o.frame === gone, o.rects.map(box)].join()).join(' ') === 'video,true,0,0,64,64 video,false,0,0,64,64' && g.owed.length === 0,
    JSON.stringify({ waited, ends: ends(), early, gone: gone.closed, late: lateOps.map((o) => [o.op, o.rects]) }));

  // what a decoder drops is missing on the screen, and the server sends it again only when it changes there: the next picture,
  // which is all of the surface, draws it too, in either codec, and nothing is asked of the server. A full picture needed again before
  // REFRESH_GAP is asked for once it is over, one for all of them, none after dispose() (it was let go: two failures as a session
  // starts left the second one's piece unpainted for good); a server whose every picture fails, one each REFRESH_GAP at most,
  // and one that only answers each request, whose picture fails, further and further apart
  // (how each one was asked for: by the monitors' layout sent again, L, or by Refresh Rect alone, r)
  const ways = () => ops.filter((o) => o.op === 'refresh').map((o) => (o.layout ? 'L' : 'r')).join('');
  const refreshes = () => ways().length, sei = hex('0000000106 0501aa80'), asks = [];
  start();
  g.onData(msg(create(1), avc(1, key(100)), avc(1, delta), avc(1, delta), end(1)));
  decs[0].out(0);
  asks.push(refreshes());
  decs[0].out(2);
  asks.push(refreshes(), ops.filter((o) => o.frame?.close).at(-1).rects.map(box).join('+'));
  start();
  g.onData(msg(create(1), both(1), both(1), both(1), end(1)));
  decs[1].out(0);
  decs[1].out(2);
  asks.push(refreshes());
  start();
  g.onData(msg(create(1), avc(1, key(100)), avc(1, sei), avc(1, delta), end(1)));
  decs[0].out(0);
  decs[0].out(2);
  asks.push(refreshes(), ends());
  // (a clock of its own, set forward by hand: how busy this computer is changes nothing)
  const real = [globalThis.setTimeout, globalThis.clearTimeout], timers = new Map();
  let clock = 1e6, made = 0;
  Object.defineProperty(performance, 'now', { value: () => clock, configurable: true });
  globalThis.setTimeout = (f, ms = 0) => { timers.set(++made, [clock + ms, f]); return made; };
  globalThis.clearTimeout = (id) => timers.delete(id);
  const forward = (ms, each = () => {}) => {              // each millisecond's timers, then what is done each of them
    for (const to = clock + ms; clock < to;) {
      clock++;
      for (const [id, [at, f]] of [...timers]) if (at <= clock && timers.delete(id)) f();
      each();
    }
  };
  // when a full picture is asked for, in [ms] from now, by a stream whose every picture fails: sent each 50 ms, or only as the
  // answer to a request, 100 ms after it
  const asked = (ms, answers) => {
    start();
    g.onData(msg(create(1), avc(1, key(100)), end(1)));
    const t0 = clock, at = [], fail = () => { decs.at(-1).o.error(new Error('broken')); while (at.length < refreshes()) at.push(clock - t0); };
    fail();
    forward(ms, () => {
      while (at.length < refreshes()) at.push(clock - t0);
      if (answers ? clock - t0 === at.at(-1) + 100 : (clock - t0) % 50 === 0) { g.onData(msg(avc(1, key(100)), end(clock))); fail(); }
    });
    return `${at.join()} ${ways()}`;
  };
  asks.push(asked(4500, false), asked(40000, true));
  start();
  g.onData(msg(create(1), avc(1, key(100)), avc(1, delta), end(1)));
  decs[0].o.error(new Error('broken'));
  g.onData(msg(avc(1, key(100)), end(2)));
  decs[1].o.error(new Error('broken'));
  asks.push(refreshes());
  forward(2100);
  asks.push(refreshes());
  forward(10000);
  for (let i = 2; i < 4; i++) {                           // (long after: as at first)
    g.onData(msg(avc(1, key(100)), end(i + 1)));
    decs[i].o.error(new Error('broken'));
  }
  forward(2100);
  asks.push(refreshes());
  g.onData(msg(avc(1, key(100)), end(5)));
  decs[4].o.error(new Error('broken'));
  const put = timers.size;
  g.dispose();
  asks.push(put > 0 && timers.size === 0);

  // a decoder that gives nothing more: a full picture asked for once something is owed for 4 s, then each time after twice as
  // long, from the second one on by the monitors' layout (with it go the decoder and what it had yet to give); one that is only slow, each picture 7 s after its data, and a server that sends all of it at each request: shown when
  // it comes, and not asked for again for good
  start();
  g.onData(msg(create(1), avc(1, key(100)), end(1)));
  const dead = [], slow = [], t0 = clock;
  forward(130000, () => { while (dead.length < refreshes()) dead.push(Math.round((clock - t0) / 1000)); });
  dead.push(ways());
  start();
  g.onData(msg(create(1), avc(1, key(100)), end(1)));
  const t1 = clock, due = [], seen = [];
  let answered = 0, drawn = 0, given = 0;
  forward(60000, () => {
    while (seen.length < decs[0].chunks.length) seen.push(clock);
    while (given < seen.length && clock - seen[given] >= 7000) decs[0].out(given++);
    while (answered < refreshes()) { answered++; slow.push(Math.round((clock - t1) / 1000)); due.push(clock + 50); }
    if (due[0] === clock) { due.shift(); g.onData(msg(avc(1, key(100)), end(2))); }
    if (!drawn && ops.some((o) => o.frame?.close)) drawn = Math.round((clock - t1) / 1000);
  });
  check('H.264: a decoder that gives nothing asks for a full picture, each time twice as late; a slow one is not asked for good', dead.join() === '5,13,29,61,125,rLLLL' && slow.join() === '5' && drawn === 7 && g.owed.length === 0 && timers.size === 0,
    JSON.stringify({ dead, slow, drawn, owed: g.owed.length, timers: timers.size }));

  // a screen that changes without a stop: with a decoder always 1.5 s late, its pictures drawn as they come, nothing asked for
  // (each one given up on took the place of the one before, and none was drawn until it stopped); with one that gives
  // nothing, a full picture asked for all the same
  const film = (seconds, late) => {
    start();
    g.onData(msg(create(1), avc(1, key(100)), end(1)));
    const at = [clock];
    let given = 0, next = clock + 40;
    forward(seconds * 1000, () => {
      if (clock >= next) { next += 40; g.onData(msg(avc(1, delta), end(2))); at.push(clock); }
      while (late && given < at.length && clock - at[given] >= late) decs[0].out(given++);
    });
    return [ops.filter((o) => o.frame?.close).length, refreshes()];
  };
  const [films, nothing] = [film(8, 1500), film(20, 0)];
  check('H.264: a screen that changes without a stop drawn as its slow decoder gives it; none given, a full picture asked for', films[0] >= 155 && films[1] === 0 && nothing.join() === '0,2', `${films} | ${nothing}`);

  // a decoder that failed and no key frame since: the page told, 4 s after, once something comes that cannot be drawn (it
  // connects again); not with nothing to draw, nor for a decoder let go of; told again when a key frame comes, or the surface goes
  const told = [];
  const mark = () => { let n = 0; return () => { for (const o of ops.slice(n)) o.at = clock; n = ops.length; }; };
  const fails = () => decs.at(-1).o.error(new Error('failed')), give = () => { for (const x of decs) while ((x.n ?? 0) < x.chunks.length) x.out((x.n = (x.n ?? 0) + 1) - 1); };
  const says = (from) => ops.filter((o) => o.op === 'blind').map((o) => `${o.on ? 'blind' : 'sees'} ${((o.at - from) / 1000).toFixed(0)}`).join();
  for (const kind of [avc, both]) {
    const first = kind === avc ? avc(1, key(100)) : both(1), more = kind === avc ? avc(1, delta) : avc444(1, [[[0, 0, 64, 64]], delta], [[[0, 0, 64, 64]], delta]);
    start();
    let m = mark(), at = clock;
    g.onData(msg(create(1), first, end(1)));
    give();
    fails();
    forward(30000, m);
    told.push(says(at) || 'nothing');                    // (a still screen: what is seen is good)
    at = clock;
    g.onData(msg(more, end(2)));
    forward(3000, m);
    told.push(says(at));
    g.onData(msg(first, end(3)));                       // a key frame at last
    give();
    forward(3000, m);
    told.push(says(at));
    start();
    m = mark();
    at = clock;
    g.onData(msg(create(1), first, end(1)));
    fails();
    let next = clock;
    forward(12000, () => { if (clock >= next) { next += 500; g.onData(msg(more, end(2))); } m(); });
    told.push(says(at));
    g.onData(msg(pdu(10, [1, 0]), end(4)));
    forward(3000, m);
    told.push(says(at));
  }
  check('H.264: the page told of a decoder that failed with no key frame since', told.join(' | ') === Array(2).fill('nothing | blind 1 | blind 1,sees 4 | blind 4 | blind 4,sees 13').join(' | '), told.join(' | '));

  // a decoder that failed: said once for each time (AVC444's two, or those of several surfaces, fail together), so that the page
  // counts them; in software from the next one on, once told so, where the browser has it. And the layout for a picture with no
  // decoder to give it, which Refresh Rect does not bring
  const losses = [], times = () => ops.filter((o) => o.op === 'lost').length, broken = () => { for (const x of decs.splice(0)) x.o.error(new Error('failed')); };
  start();
  g.onData(msg(create(1), create(2), both(1), avc(2, key(100)), end(1)));
  losses.push(decs.length);
  broken();
  losses.push(times(), ways());
  forward(1000);
  g.onData(msg(both(1), end(2)));
  broken();
  losses.push(times());
  forward(1000);
  g.onData(msg(both(1), end(3)));
  losses.push(decs.map((x) => x.how).join());
  await g.soft();
  g.onData(msg(both(1), end(4)));
  broken();
  g.onData(msg(both(1), avc(2, key(100)), end(5)));
  losses.push(times(), decs.map((x) => x.how).join());
  noSoft = true;
  start();
  await g.soft();
  g.onData(msg(create(1), avc(1, key(100)), end(1)));
  losses.push(decs[0].how, times());
  noSoft = false;
  for (const picture of [avc(1, delta), avc444(1, [[[0, 0, 64, 64]], delta], [[[0, 0, 64, 64]], delta])]) {   // (no key frame yet: the layout, each time)
    start();
    g.onData(msg(create(1), picture, end(1)));
    losses.push(ways());
    forward(7000);
    losses.push(ways());
  }
  // (AVC444's two fail one after the other: once the server makes it all anew, not asked for again)
  const anew = msg(pdu(14, [...le32(128), ...le32(64), ...le32(0)]), create(1), create(2), both(1), end(9));
  start();
  g.onData(msg(create(1), both(1), end(1)));
  forward(100);
  broken();
  forward(200);
  g.onData(anew);
  for (const d of decs) d.out(0);
  forward(30000);
  losses.push(ways());
  // (and a decoder that is only slow later on, Refresh Rect first as ever)
  start();
  g.onData(msg(create(1), avc(1, key(100)), end(1)));
  broken();
  g.onData(msg(avc(1, key(100)), end(2)));
  decs[0].out(0);
  forward(70000);
  g.onData(msg(avc(1, delta), end(3)));
  forward(6000);
  losses.push(ways());
  check('H.264: a decoder that failed said once for each time, the monitors\' layout asked for at once; decoded in software from then on when told, where the browser has it',
    losses.join(' | ') === '3 | 1 | L | 2 | , | 3 | prefer-software,prefer-software,prefer-software |  | 0 | L | LL | L | LLL | L | Lr', losses.join(' | '));

  // a copy from where a picture is owed has what was there before, and so has a cached one: a full picture asked for, once,
  // when what was owed came (by the layout: until then it would throw it away); not
  // for a copy from elsewhere, nor from what something newer drew. And after a minute of nothing owed, 4 s again before asking
  const s2s = (src, dst, rect, pt) => pdu(5, [src, 0, dst, 0, ...rect.flatMap((v) => [v, 0]), 1, 0, ...pt.flatMap((v) => [v, 0])]), s2c = (rect) => pdu(6, [1, 0, ...Array(8).fill(0), 7, 0, ...rect.flatMap((v) => [v, 0])]);
  const plain = pdu(4, [1, 0, 1, 2, 3, 255, 1, 0, 0, 0, 0, 0, 16, 0, 16, 0]), stale = [];
  for (const copy of [s2s(1, 2, [0, 0, 16, 16], [0, 0]), s2c([0, 0, 16, 16]), Buffer.concat([plain, s2s(1, 2, [0, 0, 16, 16], [0, 0]), s2c([0, 0, 16, 16])]), s2s(2, 1, [0, 0, 16, 16], [0, 0])]) {
    start();
    g.onData(msg(create(1), create(2), avc(1, key(100)), copy, end(1)));
    forward(3000);
    const early = refreshes();
    decs[0].out(0);
    forward(100000);
    stale.push(`${early}-${ways() || 0}`);
  }
  start();
  g.onData(msg(create(1), avc(1, key(100)), end(1)));
  forward(70000);
  decs[0].out(0);
  forward(70000);
  const n2 = refreshes(), t2 = clock, after = [];
  g.onData(msg(avc(1, delta), end(2)));
  forward(20000, () => { while (n2 + after.length < refreshes()) after.push(Math.round((clock - t2) / 1000)); });
  check('H.264: a copy from where a picture is owed has a full one asked for, once; after a minute of nothing owed, no longer wait than at first', stale.join() === '0-L,0-L,0-0,0-0' && n2 === 4 && after.join() === '5,13',
    JSON.stringify({ stale, n2, after }));

  // a picture that draws what one before it was to, with something drawn between them that still waits (behind a picture of
  // another surface): not over that, whichever comes first
  start();
  g.onData(msg(create(1), create(2), avc(1, key(100)), end(1)));
  forward(2100);
  const corner = Buffer.alloc(14);                       // (its own rectangle: the last 16 x 16)
  corner.writeUInt32LE(1);
  [48, 48, 64, 64].forEach((v, i) => corner.writeUInt16LE(v, 4 + i * 2));
  g.onData(msg(avc(2, key(100)), plain, w2s(1, 0x0b, Buffer.concat([corner, delta])), end(2)));
  decs[0].out(1);
  decs[1].out(0);
  const drawn1 = ops.filter((o) => o.id === 1 && (o.op === 'fill' || o.frame?.close)).map((o) => `${o.op} ${o.rects.map(box).join(' ')}`);
  const under = ops.find((o) => o.id === 1 && o.frame?.close)?.rects ?? [], px = under.reduce((n, r) => n + (r.r - r.l) * (r.b - r.t), 0);
  check('H.264: what a picture draws of one before it leaves alone what waits to be drawn first', drawn1[0] === 'fill 0,0,16,16' && drawn1.length === 2 && px === 64 * 64 - 16 * 16
    && !under.some((r) => r.l < 16 && r.t < 16) && g.owed.length === 0, drawn1.join(' | '));

  // a slow decoder leaves the screen as one in time does: random messages (H.264 in both codecs over two surfaces, fills,
  // pixels, copies, cached bitmaps, surfaces made again with the same number, changes of output) given to two pipelines, one's
  // pictures at once, the other's whenever, over a second late or never; what each draws, pixel by pixel. A server's pictures
  // are all of its surface: what each stream had, with the message's rectangles changed
  {
    const S = 64, LumaDec = globalThis.VideoDecoder, pics = [];
    let seed = 11, late = false, frames = [], all = [];
    const rnd = (n) => { seed = (seed * 1103515245 + 12345) >>> 0; return (seed >>> 8) % n; };
    globalThis.VideoDecoder = class {
      constructor(o) { Object.assign(this, { o, wait: [], closed: false }); if (late) all.push(this); }
      configure() {}
      close() { this.closed = true; }
      decode(c) { this.wait.push([c.timestamp, pics[c.data.at(-2) * 256 + c.data.at(-1)]]); if (!late) this.give(); }
      give() {
        if (this.closed || !this.wait.length) return;
        const [timestamp, p] = this.wait.shift(), f = { timestamp, p, open: true, codedWidth: S, codedHeight: S, format: 'I420', close() { this.open = false; }, allocationSize: () => S * S * 3 / 2,
          async copyTo(b) { b.set(p); return [{ offset: 0, stride: S }, { offset: S * S, stride: S / 2 }, { offset: S * S * 5 / 4, stride: S / 2 }]; } };
        frames.push(f);
        this.o.output(f);
      }
    };
    const page = () => {                                 // what gfxsurfaces.js does with them, on arrays
      const at = new Map(), cache = new Map(), put = (s, x, y, w, h, f) => { if (s) for (let j = y; j < y + h; j++) for (let i = x; i < x + w; i++) if (i < S && j < S) s[j * S + i] = f(i, j); };
      const take = (s, l, t, w, h) => { const o = []; for (let j = 0; j < h; j++) for (let i = 0; i < w; i++) o.push(s?.[(t + j) * S + l + i] ?? 0); return o; };
      return { at, ends: [], draw(o) {
        const s = at.get(o.id);
        if (o.op === 'create') at.set(o.id, new Uint32Array(S * S));
        else if (o.op === 'delete') at.delete(o.id);
        else if (o.op === 'px') put(s, o.x, o.y, o.w, o.h, (i, j) => o.px[(j - o.y) * o.w + i - o.x]);
        else if (o.op === 'fill') for (const r of o.rects) put(s, r.l, r.t, r.r - r.l, r.b - r.t, () => o.color);
        else if (o.op === 'video') { if (o.frame) { if (!o.frame.open) throw new Error('a picture closed'); for (const r of o.rects) put(s, r.l, r.t, r.r - r.l, r.b - r.t, (i, j) => o.frame.p[j * S + i]); o.frame.close(); } }
        else if (o.op === 's2s') { const w = o.rect.r - o.rect.l, h = o.rect.b - o.rect.t, k = take(at.get(o.src), o.rect.l, o.rect.t, w, h); for (const [x, y] of o.pts) put(at.get(o.dst), x, y, w, h, (i, j) => k[(j - y) * w + i - x]); }
        else if (o.op === 's2c') { const w = o.rect.r - o.rect.l, h = o.rect.b - o.rect.t; cache.set(o.slot, [w, h, take(s, o.rect.l, o.rect.t, w, h)]); }
        else if (o.op === 'c2s') { const c = cache.get(o.slot); if (c) for (const [x, y] of o.pts) put(s, x, y, c[0], c[1], (i, j) => c[2][(j - y) * c[0] + i - x]); }
        else if (o.op === 'end') this.ends.push(o.frame);
      } };
    };
    const u16 = (...v) => v.flatMap((x) => [x & 255, x >> 8]), rect = (k) => { const l = rnd(S / k), t = rnd(S / k); return [l * k, t * k, (l + 1 + rnd(S / k - l)) * k, (t + 1 + rnd(S / k - t)) * k]; };
    const count = { copied: 0, bad: 0, open: 0, ends: 0, late: 0, dropped: 0, first: '' };
    const tick = () => new Promise(setImmediate);
    for (let n = 0; n < 200; n++) {
      const enc = {}, own = new Uint8Array(16), sides = [page(), page()], from = seed, from2 = n % 2 === 1;   // enc: what each stream of a surface has; own: surface 2's 16 x 16 cells, 1 if not H.264's now
      let asked = 0;
      const pipes = sides.map((s, i) => new GfxPipeline((o) => { if (i && o.op === 'refresh') asked++; s.draw(o); }));
      const send = async (...m) => { for (const [i, p] of pipes.entries()) { late = i === 1; p.onData(msg(...m)); } await tick(); };
      const au = (name, rects) => {                      // the stream's next picture: its rectangles changed
        const p = enc[name] = Uint8Array.from(enc[name] ?? new Uint8Array(S * S * 3 / 2));
        for (const [l, t, r, b] of rects) { const v = [rnd(256), rnd(256), rnd(256)]; for (let y = t; y < b; y++) for (let x = l; x < r; x++) { p[y * S + x] = v[0]; const c = (y >> 1) * S / 2 + (x >> 1); p[S * S + c] = v[1]; p[S * S * 5 / 4 + c] = v[2]; } }
        pics.push(p);
        const meta = Buffer.alloc(4 + rects.length * 10); meta.writeUInt32LE(rects.length); rects.forEach((q, i) => q.forEach((v, k) => meta.writeUInt16LE(v, 4 + i * 8 + k * 2)));
        return Buffer.concat([meta, key(1), Buffer.from([(pics.length - 1) >> 8, (pics.length - 1) & 255])]);
      };
      const cells = ([l, t, r, b]) => { const o = []; for (let y = t >> 4; y < (b + 15) >> 4; y++) for (let x = l >> 4; x < (r + 15) >> 4; x++) o.push(y * 4 + x); return o; };
      const some = (k) => Array.from({ length: 1 + rnd(3) }, () => rect(k)), others = (id, q) => { if (id === 2) for (const c of cells(q)) own[c] = 1; };
      const four = (lc, luma, chroma) => {
        const parts = [lc !== 2 && au('2l', luma), lc !== 1 && au('2c', chroma)].filter(Boolean), h = Buffer.alloc(4);
        h.writeUInt32LE(((lc << 30) | (lc ? 0 : parts[0].length)) >>> 0);
        return w2s(2, 0x0e, Buffer.concat([h, ...parts]));
      };
      const all444 = () => { own.fill(0); return four(0, [[0, 0, S, S]], [[0, 0, S, S]]); };
      const some444 = () => {                            // (one stream alone only where H.264 drew last, as a server's)
        const a = some(16), lc = rnd(3), mine = a.every((q) => cells(q).every((c) => !own[c]));
        if (mine) return four(lc, a, a.slice(0, 1 + rnd(a.length)));
        for (const q of a) for (const c of cells(q)) own[c] = 0;
        return four(0, a, a);
      };
      all = [];
      frames = [];
      pics.length = 0;
      let f = 0;
      await send(pdu(14, [...le32(S), ...le32(S), ...le32(0)]), create(1), create(2), create(3), w2s(1, 0x0b, au('1', [[0, 0, S, S]])), all444(), end(++f));
      for (let k = 0; k < 25; k++) {
        const what = rnd(10);
        if (what < 6) {
          const m = [];
          for (let j = rnd(4); j >= 0; j--) {
            const kind = rnd(14), id = 1 + rnd(2), q = rect(kind % 2 ? 4 : 16), w = q[2] - q[0], h = q[3] - q[1], slot = 1 + rnd(3);
            if (kind < 4) m.push(w2s(1, 0x0b, au('1', some(4))));
            else if (kind < 8) m.push(some444());
            else if (kind === 8) { m.push(pdu(4, [...u16(id), rnd(256), rnd(256), rnd(256), 255, ...u16(1, ...q)])); others(id, q); }
            else if (kind === 9) { const x = Buffer.alloc(17 + w * h * 4, rnd(256)); x.writeUInt16LE(id, 0); x.writeUInt16LE(0, 2); x[4] = 0x20; q.forEach((v, i) => x.writeUInt16LE(v, 5 + 2 * i)); x.writeUInt32LE(w * h * 4, 13); m.push(pdu(1, x)); others(id, q); }
            else if (kind === 10) { m.push(pdu(4, [...u16(3), rnd(256), rnd(256), rnd(256), 255, ...u16(1, ...rect(4))]), pdu(5, [...u16(from2 ? 1 + rnd(3) : 3, id, ...q, 1, S - w, S - h)])); others(id, [S - w, S - h, S, S]); }
            else if (kind === 11) { m.push(pdu(6, [...u16(from2 ? 1 + rnd(3) : 3), ...Array(8).fill(0), ...u16(slot, ...q)]), pdu(7, [...u16(slot, id, 1, S - w, S - h)])); others(id, [S - w, S - h, S, S]); }
            else if (kind === 12 && !rnd(3)) { m.push(pdu(10, u16(id)), create(id)); if (id === 1) { delete enc[1]; m.push(w2s(1, 0x0b, au('1', [[0, 0, S, S]]))); } else { delete enc['2l']; delete enc['2c']; m.push(all444()); } }
            else if (kind === 13) m.push(pdu(14, [...le32(S), ...le32(S), ...le32(0)]));
          }
          await send(...m, end(++f));
        } else if (what < 8) forward(rnd(1500));
        else for (const d of all) for (let j = rnd(4); j > 0; j--) { if (!rnd(8) && d.wait.length > 1) { d.wait.shift(); count.dropped++; } d.give(); }
        await tick();
      }
      // the pictures still to come, then one more of each stream (what was dropped goes with it), and what each has in the end
      count.late += pipes[1].owed.length > 0;
      for (const d of all) while (d.wait.length && !d.closed) d.give();
      await tick();
      await send(w2s(1, 0x0b, au('1', [[0, 0, 0, 0]])), four(0, [[0, 0, 0, 0]], [[0, 0, 0, 0]]), end(++f));
      for (const d of all) d.give();
      await tick();
      const same = [1, 2].every((id) => Buffer.compare(Buffer.from(sides[0].at.get(id).buffer), Buffer.from(sides[1].at.get(id).buffer)) === 0);
      if (from2 && !same) forward(70000);                // (a copy of what was not there yet: put right by the full picture asked for)
      if (!same && from2 && asked) count.copied++;
      else if (!same) { count.bad++; count.first ||= `sequence ${n}, seed ${from}`; }
      count.open += frames.filter((x) => x.open).length;
      count.ends += sides[0].ends.join() !== sides[1].ends.join();
      for (const p of pipes) p.dispose();
    }
    check('H.264: 200 random sequences leave the same screen with a slow decoder as with one in time, every picture closed, every end of frame in order',
      count.bad + count.open + count.ends === 0 && count.copied > 5 && count.late > 50 && count.dropped > 10, JSON.stringify(count));
    globalThis.VideoDecoder = LumaDec;
  }

  // what is owed is bounded, however it is cut: a picture that did not come, then a message of 30,000 fills of a pixel over it
  // (all of its pieces kept until the end took 47 s)
  start();
  g.onData(msg(pdu(14, [...le32(1024), ...le32(1024), ...le32(0)]), surface(1, 1024, 1024), avc(1, key(100)), end(1)));
  forward(1100);
  Object.assign(g.owed[0], { r: 1024, b: 1024 });       // (the helper's picture is of 64 x 64)
  const dots = Buffer.alloc(8 + 30000 * 8);
  dots.writeUInt16LE(1, 0);
  dots.writeUInt16LE(30000, 6);
  for (let i = 0; i < 30000; i++) { const x = (i % 500) * 2, y = Math.floor(i / 500) * 2; [x, y, x + 1, y + 1].forEach((v, k) => dots.writeUInt16LE(v, 8 + i * 8 + k * 2)); }
  const spent = process.hrtime.bigint();
  g.onData(msg(pdu(4, dots), end(2)));
  const took = Number(process.hrtime.bigint() - spent) / 1e6;
  check('H.264: what is owed is at most 1,024 pieces, cut in little time', g.owed.length >= 512 && g.owed.length <= 1024 && took < 10000, `${g.owed.length} pieces, ${took.toFixed(0)} ms`);
  [globalThis.setTimeout, globalThis.clearTimeout] = real;
  delete performance.now;
  check('H.264: a failed decoder asks for a full picture, also just after another; one each 2 s at most, further apart when none helps, and none once over; a dropped picture, none',
    asks.join(' | ') === '0 | 0 | 0,0,64,64 | 0 | 0 | 1 | 0,2000,4000 LLL | 0,2000,6000,14000,30000 LLLLL | 1 | 2 | 5 | true', asks.join(' | '));

  // AVC444: a picture held for the other stream's is freed with its surface (DeleteSurface)...
  start();
  g.onData(msg(create(1), both(1)));
  const held = decs[0].out(0);                    // (the luma picture, without planes: the chroma one still owed)
  g.onData(msg(pdu(10, [1, 0])));
  const freedWithSurface = held.closed;
  // ... and with the pipeline (dispose(): connected again, see stream-worker.js), every decoder of both kinds closed, the
  // pictures waiting in the order freed, nothing sent after it
  start();
  g.onData(msg(create(1), create(2), both(2), avc(1, key(100)), end(1)));
  const luma = decs[0].out(0), queued = decs[2].out(0);   // (the AVC420 picture waits behind the AVC444 message)
  const sent = ops.length;
  let idled = false;
  g.idle().then(() => { idled = true; });
  attempt(() => g.dispose());
  attempt(() => decs[1].o.error(new Error('late')));
  await sleep(0);
  check('AVC444: pictures held freed with their surface, and every decoder and picture with the pipeline', freedWithSurface && decs.length === 3
    && decs.every((x) => x.closed) && luma.closed && queued.closed && idled && ops.length === sent, JSON.stringify({ freedWithSurface, closed: decs.map((x) => x.closed), luma: luma.closed, queued: queued.closed, idled, sent: ops.length - sent }));

  // the stream worker connected again (frame 14): the pipeline disposed of (the AVC444 decoders were left open, and their late
  // pictures drew on the new connection, their frame acknowledged there)
  {
    const posted = [], fetch0 = globalThis.fetch;
    globalThis.postMessage = (m) => posted.push(m);
    globalThis.onmessage = null;
    await import('../public/assets/stream-worker.js');
    const frame = (type, d) => { const b = Buffer.alloc(5); b[0] = type; b.writeUInt32LE(d.length, 1); return new Uint8Array(Buffer.concat([b, d])); };
    // (and a surface's creation cut short: the pipeline's log, which moves nothing, goes to the page with the others; before,
    // the worker's batch took every operation to come with a transfer list, and a log, a note or a refresh threw there)
    const reads = [frame(9, Buffer.from(msg(pdu(9, [7]), create(1), both(1)))), frame(14, Buffer.alloc(0))];
    globalThis.fetch = async () => ({ ok: true, body: { getReader: () => ({ read: async () => (reads.length ? { value: reads.shift(), done: false } : { done: true }) }) } });
    decs.length = 0;
    await globalThis.onmessage({ data: { url: 'https://gateway.test/rdp.php?a=stream', headers: {}, body: '' } });
    for (const x of decs) if (!x.closed) x.out(0);   // (a decoder left open gives its picture late)
    await sleep(10);
    globalThis.onmessage({ data: { cmd: 'stop' } });
    globalThis.fetch = fetch0;
    const after = posted.slice(posted.findIndex((m) => m.t === 'frame' && m.type === 14));
    check('stream worker: connected again, the AVC444 decoders closed and none of their pictures sent', decs.length === 2 && decs.every((x) => x.closed)
      && after.length > 0 && !after.some((m) => m.t === 'gfx' && (m.ops || [m.op]).some((o) => ['video', 'px'].includes(o.op))), JSON.stringify({ closed: decs.map((x) => x.closed), after: after.map((m) => (m.ops || [m.op]).map((o) => o?.op).join('+') || m.t) }));
    const logs = posted.filter((m) => m.t === 'log').map((m) => m.msg), gfxLogs = posted.filter((m) => m.t === 'gfx').flatMap((m) => m.ops).filter((o) => o.op === 'log');
    check('stream worker: an operation that moves nothing (a log) goes with the others of its message, and the surface after it too',
      logs.length === 0 && gfxLogs.length === 1 && posted.some((m) => m.t === 'gfx' && m.ops.some((o) => o.op === 'create' && o.id === 1)), JSON.stringify({ logs, gfxLogs }));
  }
  globalThis.VideoDecoder = Dec0;
}

// RemoteApp with the graphics pipeline (HiDef): a surface mapped to a window (MapSurfaceToWindow, its scaled form too) reaches
// the page with the window and the sizes; there each window's surface is drawn where its window is, from the bottom one up
// (the order the server gave, the topmost first), at its mapped size (scaled to its target), once at the frame's end, the
// desktop cleared first; one whose window is not shown is not drawn; a surface mapped to the output again is no window's
{
  const got = [];
  const g = new GfxPipeline((o) => got.push(o));
  const mapWin = (id, win, w, h, tw, th) => {
    const x = Buffer.alloc(tw === undefined ? 18 : 26);
    x.writeUInt16LE(id, 0); x.writeUInt32LE(win, 2); x.writeUInt32LE(0, 6); x.writeUInt32LE(w, 10); x.writeUInt32LE(h, 14);
    if (tw !== undefined) { x.writeUInt32LE(tw, 18); x.writeUInt32LE(th, 22); }
    return pdu(tw === undefined ? 21 : 24, x);
  };
  g.onData(msg(surface(1, 300, 200), surface(2, 400, 300), mapWin(1, 0x10, 300, 200), mapWin(2, 0x20, 380, 290, 760, 580)));
  const parsed = got.filter((o) => o.op === 'mapWindow').map((o) => [o.id, o.win, o.w, o.h, o.tw, o.th]);
  const { GfxSurfaces } = await import('../public/assets/gfxsurfaces.js');
  const doc0 = globalThis.document, calls = [], dirt = [];
  const ctx = { canvas: { width: 1920, height: 1080 }, clearRect: (...a) => calls.push(['clear', ...a]), drawImage: (c, ...a) => calls.push(['draw', c.tag, ...a]),
    putImageData() {}, fillRect() {}, save() {}, restore() {} };
  let tags = 0;
  globalThis.document = { createElement: () => ({ width: 0, height: 0, tag: ++tags, getContext: () => ({ putImageData() {}, fillRect() {}, drawImage() {}, clearRect() {} }) }) };
  const wins = new Map([[0x10, [100, 50]], [0x20, [30, 40]]]);
  let order = [0x10, 0x20];                              // (0x10 on top)
  const page = new GfxSurfaces({ out: () => ({ ctx }), dirty: (...a) => dirt.push(a), reset() {}, ack() {}, log() {}, note() {}, place: (id) => wins.get(id) || null, zorder: () => order });
  page.applyAll([{ op: 'create', id: 1, w: 300, h: 200 }, { op: 'create', id: 2, w: 400, h: 300 },
    { op: 'mapWindow', id: 1, win: 0x10, w: 300, h: 200, tw: 300, th: 200 }, { op: 'mapWindow', id: 2, win: 0x20, w: 380, h: 290, tw: 760, th: 580 },
    { op: 'fill', id: 1, color: 0xff00ff00, rects: [{ l: 0, t: 0, r: 10, b: 10 }] }, { op: 'end', frame: 1 }]);
  const first = calls.splice(0);
  order = [0x20, 0x10];                                  // (now 0x20 on top) and 0x10 minimized
  wins.delete(0x10);
  page.windows();
  const second = calls.splice(0);
  page.applyAll([{ op: 'map', id: 2, x: 0, y: 0 }, { op: 'end', frame: 2 }]);
  const third = calls.filter((c) => c[0] === 'clear').length;
  globalThis.document = doc0;
  check('RemoteApp with the graphics pipeline: a surface mapped to a window drawn where the window is, in their order, at its mapped size; not when hidden',
    JSON.stringify([parsed, first, second, third]) === JSON.stringify([[[1, 0x10, 300, 200, 300, 200], [2, 0x20, 380, 290, 760, 580]],
      [['clear', 0, 0, 1920, 1080], ['draw', 2, 0, 0, 380, 290, 30, 40, 760, 580], ['draw', 1, 0, 0, 300, 200, 100, 50, 300, 200]],
      [['clear', 0, 0, 1920, 1080], ['draw', 2, 0, 0, 380, 290, 30, 40, 760, 580]], 0]), JSON.stringify([parsed, first, second, third]));
}

// ZGFX: exactly the size said (shorter was taken, the size said allocated all the same); a cache slot within 1..25600;
// ClearCodec's subcodecs over their rectangle once at most, an uncompressed one with all its pixels
{
  let zg = '';
  try { new Zgfx().decompress(hex('E1 0100 00100000 01000000 04 41')); } catch (e) { zg = e.message; }
  const seen = [];
  const pc = new GfxPipeline((o) => seen.push(o));
  pc.onData(hex('E004' + '0900 0000 0f000000 0100 2000 2000 20'));                               // surface 1, 32x32
  pc.onData(hex('E004' + '0600 0000 1c000000 0100 0000000000000000 0000 0000 0000 1000 1000'));   // to cache slot 0
  let cc = '';
  const sub = Buffer.alloc(13 * 3);                // three empty uncompressed subcodecs over a whole 8x8 rectangle
  for (let i = 0; i < 3; i++) { sub.writeUInt16LE(8, i * 13 + 4); sub.writeUInt16LE(8, i * 13 + 6); }
  const clear = Buffer.concat([Buffer.from([0x00, 0x00]), Buffer.from([0, 0, 0, 0, 0, 0, 0, 0, sub.length, 0, 0, 0]), sub]);
  try { new ClearCodec().decode(new Uint8Array(clear), 8, 8); } catch (e) { cc = e.message; }
  check('ZGFX of another size than said, a cache slot out of range and ClearCodec subcodecs past their rectangle refused',
    /not the size said/.test(zg) && seen.some((o) => o.op === 'log' && /cache slot out of range/.test(o.msg)) && /subcodecs beyond their data/.test(cc),
    JSON.stringify([zg, seen.map((o) => o.msg).filter(Boolean), cc]));
}

// RemoteFX and progressive: a region of 65,535 copies of one full-surface rectangle (under 1 KB compressed) and 4 tiles;
// each tile converted for each rectangle it met (1.2-1.6 s a tile, hours with many). Their bounding box instead, at once
{
  const W = 1920, H = 1080, R = 65535, T = 4;
  const prog = (() => {
    const tileLen = 22, size = 18 + R * 8 + 5 + T * tileLen, b = new Uint8Array(size), dv = new DataView(b.buffer);
    dv.setUint16(0, 0xccc4, true); dv.setUint32(2, size, true); b[6] = 64; dv.setUint16(7, R, true); b[9] = 1;
    dv.setUint16(12, T, true); dv.setUint32(14, T * tileLen, true);
    let q = 18;
    for (let i = 0; i < R; i++, q += 8) { dv.setUint16(q + 4, W, true); dv.setUint16(q + 6, H, true); }
    b.fill(0x66, q, q + 5); q += 5;
    for (let i = 0; i < T; i++, q += tileLen) { dv.setUint16(q, 0xccc5, true); dv.setUint32(q + 2, tileLen, true); dv.setUint16(q + 9, i, true); }
    return b;
  })();
  const rfx = (() => {
    const regLen = 8 + 3 + R * 8 + 4, tileLen = 19, tsLen = 27 + T * tileLen, b = new Uint8Array(regLen + tsLen), dv = new DataView(b.buffer);
    dv.setUint16(0, 0xccc6, true); dv.setUint32(2, regLen, true); b[8] = 1; dv.setUint16(9, R, true);
    for (let i = 0, o = 11; i < R; i++, o += 8) { dv.setUint16(o + 4, W, true); dv.setUint16(o + 6, H, true); }
    const s = regLen + 8;
    dv.setUint16(regLen, 0xccc7, true); dv.setUint32(regLen + 2, tsLen, true); b[s + 6] = 1; dv.setUint16(s + 8, T, true); b.fill(0x66, s + 14, s + 19);
    for (let i = 0, q = s + 19; i < T; i++, q += tileLen) { dv.setUint16(q, 0xcac3, true); dv.setUint32(q + 2, tileLen, true); dv.setUint16(q + 9, i, true); }
    return b;
  })();
  let t0 = performance.now();
  const boxes = new ProgressiveDecoder().decode(1, prog, W, H);
  const progMs = performance.now() - t0;
  t0 = performance.now();
  new RfxDecoder().decode(rfx, W, H);
  const rfxMs = performance.now() - t0;
  const parts = boxes.reduce((n, b) => n + b.parts.length, 0);
  check('RemoteFX and progressive: many overlapping rectangles as their bounding box, at once', progMs < 1000 && rfxMs < 1000 && parts <= 4 * T,
    `${progMs.toFixed(0)} ms, ${rfxMs.toFixed(0)} ms, ${parts} parts`);
}

// a message draws, decodes, fills and copies 16 times the output at most (#room): a SolidFill of 65,535 rectangles of the
// whole surface (213 bytes from a server after ZGFX) and 40 planar pictures of the whole surface (68 bytes) stop at it,
// said once, a full picture asked for; the end of frame still goes. A rectangle the wrong way round is filled as the page
// drew it, each one cut to its surface, those of no size left out. Before, all of them: minutes of the page's thread, 3 GiB
{
  const W = 1920, H = 1080, ops = [];
  const g = new GfxPipeline((o) => ops.push(o));
  const fillPdu = (rects) => {
    const b = Buffer.alloc(8 + rects.length * 8);
    b.writeUInt16LE(1, 0); b.writeUInt16LE(rects.length, 6);
    rects.forEach((r, i) => r.forEach((v, k) => b.writeUInt16LE(v, 8 + i * 8 + k * 2)));
    return pdu(4, b);
  };
  g.onData(msg(surface(1, W, H), fillPdu([[30, 40, 10, 20], [1900, 1070, 2500, 1200], [5, 5, 5, 9]]), end(1)));
  const small = ops.find((o) => o.op === 'fill')?.rects;
  ops.length = 0;
  const planar = () => { const b = Buffer.alloc(18); b.writeUInt16LE(1, 0); b.writeUInt16LE(0x0a, 2); b[4] = 0x20; b.writeUInt16LE(W, 9); b.writeUInt16LE(H, 11); b.writeUInt32LE(1, 13); b[17] = 0x20; return pdu(1, b); };
  const t0 = performance.now();
  g.onData(msg(fillPdu(Array.from({ length: 65535 }, () => [0, 0, W, H])), end(2)));
  const first = ops.splice(0).map((o) => o.op).join();
  g.onData(msg(...Array.from({ length: 40 }, planar), end(3)));
  const ms = performance.now() - t0;
  const second = ops.map((o) => o.op), pics = second.filter((k) => k === 'px').length, logs = ops.filter((o) => o.op === 'log').map((o) => o.msg);
  check('GFX: a message\'s drawing within 16 times the output, said once, the end of frame still out; fills cut to their surface',
    JSON.stringify(small) === '[{"l":10,"t":20,"r":30,"b":40},{"l":1900,"t":1070,"r":1920,"b":1080}]' && first === 'refresh,log,end'
    && pics === 16 && logs.length === 1 && /over 16 times the output/.test(logs[0]) && second.at(-1) === 'end' && ms < 15000,
    JSON.stringify({ small, first, pics, logs, ms: Math.round(ms) }));
}

// ... and 32,768 pieces: its PDUs, valid or not, and each rectangle or place of one, whatever it draws. 300,000 ends of frame,
// unknown or refused PDUs, fills of a pixel, copies of a pixel to as many places, H.264 pictures shown nowhere: past the
// limit, said once, the ends of frame in one (their number kept), and nothing told of a surface or a slot that is not there.
// Before, all of them: 64 MB of ends of frame, some 240 KB from a server, 5 million operations and gigabytes of memory
{
  const N = 60000, ops = [], g = new GfxPipeline((o) => ops.push(o));
  const u16 = (...v) => { const b = Buffer.alloc(v.length * 2); v.forEach((x, i) => b.writeUInt16LE(x, i * 2)); return b; };
  const u32 = (v) => { const b = Buffer.alloc(4); b.writeUInt32LE(v); return b; };
  const run = (list) => {
    ops.length = 0;
    const all = Buffer.concat(list), segs = [];            // (a message of several segments: 65,535 bytes each at most)
    for (let i = 0; i < all.length; i += 65000) segs.push(Buffer.concat([u32(Math.min(65000, all.length - i) + 1), Buffer.from([4]), all.subarray(i, i + 65000)]));
    g.onData(new Uint8Array(Buffer.concat([Buffer.from([0xe1]), u16(segs.length), u32(all.length), ...segs])));
    const n = {};
    for (const o of ops) n[o.op] = (n[o.op] || 0) + 1;
    return { n, last: ops.at(-1), said: ops.filter((o) => o.op === 'log' && /32768 pieces/.test(o.msg)).length };
  };
  const times = (f) => Array.from({ length: N }, (_, i) => f(i));
  g.onData(msg(surface(1, 64, 64), surface(2, 64, 64)));
  const made = { ends: run(times((i) => pdu(12, u32(i)))), unknown: run([...times(() => pdu(99, [])), end(5)]), refused: run([...times(() => pdu(8, [])), end(5)]),
    fills: run([...Array.from({ length: 60 }, () => pdu(4, Buffer.concat([u16(1, 0, 0, 1000), ...Array.from({ length: 1000 }, () => u16(1, 1, 2, 2))]))), end(5)]),
    copies: run([...Array.from({ length: 60 }, () => pdu(5, Buffer.concat([u16(1, 1, 0, 0, 1, 1, 1000), Buffer.alloc(4000)]))), end(5)]),
    gone: run([...times(() => pdu(10, u16(77))), ...times(() => pdu(8, u16(77))), pdu(10, u16(2)), end(5)]) };
  const { ends, unknown, refused, fills, copies, gone } = made;
  check('GFX: 32,768 pieces a message at most, said once; the ends of frame past it in one, a surface let go still let go',
    ends.n.end === 32769 && ends.last.frame === N - 1 && ends.last.n === N - 32768 && ends.said === 1
    && unknown.n.log === 1 && unknown.n.end === 1 && unknown.last.frame === 5 && refused.n.log === 32769 && refused.said === 1 && refused.n.end === 1
    && fills.n.fill === 32 && fills.said === 1 && fills.n.end === 1 && copies.n.s2s === 32 && copies.n.end === 1 && gone.n.delete === 1 && !gone.n.evict && gone.n.end === 1,
    JSON.stringify(made));
  const { GfxSurfaces } = await import('../public/assets/gfxsurfaces.js');
  const acks = [];
  let marks = 0;
  const page = new GfxSurfaces({ out() {}, dirty() {}, reset() {}, ack: (f, n) => acks.push([f, n]), log() {}, note() {}, mark: () => marks++ });
  page.applyAll([{ op: 'end', frame: 1 }, { op: 'end', frame: 9, n: 8 }, { op: 'mark' }]);
  check('... acknowledged as so many; the worker\'s mark answered', JSON.stringify(acks) === '[[1,1],[9,9]]' && marks === 1, JSON.stringify({ acks, marks }));

  // an H.264 picture counts the whole surface it is decoded for, whatever its rectangle (none: 0 x 0, any number of them in a
  // message, each decoded whole), AVC444's twice, and its own
  // size when larger (1024 x 768 for 8 x 8: 42; before, 126); for a surface that is not there, refused (each new id made a decoder)
  const Dec0 = globalThis.VideoDecoder;
  let decodes = 0, decoders = 0;
  globalThis.VideoDecoder = class { constructor() { decoders++; } configure() {} decode() { decodes++; } close() {} };
  const nowhere = (id, codec = 11) => { const h = Buffer.alloc(17); h.writeUInt16LE(id, 0); h.writeUInt16LE(codec, 2); const d = Buffer.concat([u32(0), key(10)]); const a = codec === 11 ? d : Buffer.concat([u32((1 << 30) >>> 0), d]); h.writeUInt32LE(a.length, 13); return pdu(1, Buffer.concat([h, a])); };
  const v = new GfxPipeline(() => {}), count = (...list) => { decodes = 0; v.onData(msg(...list)); return decodes; };
  v.onData(msg(surface(1, 1920, 1080), surface(2, 8, 8)));
  const whole = count(...Array.from({ length: 40 }, () => nowhere(1))), full = count(...Array.from({ length: 40 }, () => nowhere(1, 14)));
  const small = count(...Array.from({ length: 400 }, () => nowhere(2)));
  decoders = 0;
  const none = [count(...Array.from({ length: 40 }, (_, i) => nowhere(100 + i))), decoders];
  v.dispose();
  globalThis.VideoDecoder = Dec0;
  check('H.264: a picture counts its whole surface in the message\'s budget, shown or not; none for a surface that is not there',
    whole === 16 && full === 8 && small === 42 && none.join() === '0,0', JSON.stringify({ whole, full, small, none }));
}

// changes of output, mappings and new surfaces counted too: thousands in a message (a few dozen bytes after ZGFX) stop at 16
// times the output, said once, the end of frame still out. The page makes only the last of several changes of size in a row,
// and puts RemoteApp's windows together once for a message, whatever ends of frame it has. Before, nothing counted them:
// 4,000 desktops of another size, the whole surface copied for each mapping, all the windows drawn at each end of frame
{
  const ops = [], g = new GfxPipeline((o) => ops.push(o));
  const u32 = (...v) => { const b = Buffer.alloc(v.length * 4); v.forEach((x, i) => b.writeUInt32LE(x, i * 4)); return b; };
  const resetTo = (w, h) => pdu(0x0e, Buffer.concat([u32(w, h, 0), Buffer.alloc(320)]));
  const map = (id) => pdu(0x0f, u32(id, 0, 0)), win = (id) => { const b = Buffer.alloc(18); b.writeUInt16LE(id, 0); b.writeUInt32LE(7, 2); b.writeUInt32LE(64, 10); b.writeUInt32LE(64, 14); return pdu(0x15, b); };
  const run = (list) => { ops.length = 0; g.onData(msg(...list, end(5))); return ops.reduce((n, o) => ({ ...n, [o.op]: (n[o.op] || 0) + 1 }), {}); };
  const resets = run(Array.from({ length: 4000 }, (_, i) => resetTo(1920, 1080 - i % 2)));
  g.onData(msg(surface(1, 1920, 1080), surface(2, 64, 64), end(1)));
  const maps = run(Array.from({ length: 4000 }, () => map(1)));
  const wins = run(Array.from({ length: 20000 }, () => win(2)));
  const made = run(Array.from({ length: 20000 }, (_, i) => surface(3 + i % 2, 8, 8)));
  const { GfxSurfaces } = await import('../public/assets/gfxsurfaces.js');
  const doc0 = globalThis.document, stub = () => ({ drawImage() {}, clearRect() {} });
  globalThis.document = { createElement: () => ({ width: 0, height: 0, getContext: stub }) };
  const desk = { canvas: { width: 64, height: 64 }, drawImage() {}, clearRect: () => cleared++ }, sizes = [], acks = [];
  let cleared = 0;
  const page = new GfxSurfaces({ out: () => ({ ctx: desk }), dirty() {}, reset: (w, h) => sizes.push([w, h]), ack: (f) => acks.push(f), log() {}, note() {}, place: () => [0, 0], zorder: () => [7] });
  page.applyAll([{ op: 'reset', w: 1, h: 1 }, { op: 'reset', w: 2, h: 2 }, { op: 'reset', w: 64, h: 64 }, { op: 'create', id: 1, w: 8, h: 8 },
    ...Array.from({ length: 50 }, (_, i) => [{ op: 'mapWindow', id: 1, win: 7, w: 8, h: 8, tw: 8, th: 8 }, { op: 'end', frame: i }]).flat()]);
  globalThis.document = doc0;
  check('GFX: changes of output, mappings and new surfaces within the message\'s 16 times the output, said once, the end of frame still out; the page resizes once and draws RemoteApp\'s windows once a message',
    [[resets, 'reset', 17], [maps, 'map', 16], [wins, 'mapWindow', 8100], [made, 'create', 8100]].every(([n, k, most]) => n[k] > 0 && n[k] <= most && n.log === 1 && n.end === 1)
    && JSON.stringify(sizes) === '[[64,64]]' && cleared === 1 && acks.length === 50, JSON.stringify({ resets, maps, wins, made, sizes, cleared, acks: acks.length }));
}

// a surface of no size refused (the page's copy of it threw, and the rest of its message was lost); the page: a copy to the
// desktop that throws loses nothing else of its message (the surface made after it, a video frame closed, the end of frame
// acknowledged: before, applyAll threw and all of that was lost); a surface's copies in one message past its own area, one
// copy of all of it and no more (100 fills of 10 x 10 on 64 x 64: 40 copies, then the whole; before, one for each)
{
  const logs = [];
  new GfxPipeline((o) => { if (o.op === 'log') logs.push(o.msg); }).onData(msg(surface(1, 0, 64), surface(2, 64, 0)));
  const { GfxSurfaces } = await import('../public/assets/gfxsurfaces.js');
  const doc0 = globalThis.document, img0 = globalThis.ImageData, rep0 = globalThis.reportError;
  const stub = () => ({ putImageData() {}, fillRect() {}, drawImage() {}, clearRect() {}, save() {}, restore() {}, beginPath() {}, rect() {}, clip() {} });
  globalThis.document = { createElement: () => ({ width: 0, height: 0, getContext: stub }) };
  globalThis.ImageData = class { constructor(d, w, h) { Object.assign(this, { d, w, h }); } };
  const reported = [];
  globalThis.reportError = (e) => reported.push(e.message);
  let draws = 0, acked = null, closed = 0, fail = true;
  const desk = { canvas: { width: 1920, height: 1080 }, drawImage: () => { draws++; if (fail) throw new Error('InvalidStateError'); } };
  const page = new GfxSurfaces({ out: () => ({ ctx: desk }), dirty() {}, reset() {}, ack: (f) => { acked = f; }, log() {}, note() {} });
  page.applyAll([{ op: 'create', id: 1, w: 64, h: 64 }, { op: 'map', id: 1, x: 0, y: 0 }, { op: 'create', id: 2, w: 64, h: 64 },
    { op: 'video', id: 2, frame: { close: () => closed++ }, rects: [{ l: 0, t: 0, r: 8, b: 8 }] }, { op: 'end', frame: 9 }]);
  const kept = [page.surfaces.has(2), closed, acked, reported.join()];
  fail = false;
  draws = 0;
  page.applyAll([{ op: 'map', id: 2, x: 64, y: 0 }]);
  draws = 0;
  page.applyAll(Array.from({ length: 100 }, (_, i) => ({ op: 'fill', id: 2, color: 0, rects: [{ l: i % 50, t: 0, r: i % 50 + 10, b: 10 }] })));
  const merged = draws;
  globalThis.document = doc0;
  globalThis.ImageData = img0;
  globalThis.reportError = rep0;
  check('GFX: a surface of no size refused; a copy that throws loses nothing else of its message; a surface\'s copies past its area, one of all of it',
    logs.length === 2 && logs.every((m) => /surface of (0 x 64|64 x 0)$/.test(m)) && JSON.stringify(kept) === '[true,1,9,"InvalidStateError"]' && merged === 41,
    JSON.stringify({ logs, kept, merged }));
}

// RemoteFX: a tile is decoded only where it meets the region within the destination, and once whatever copies of a
// rectangle the region has (64 copies of one: before, each tile converted 64 times, 2,000 tiles of 19 bytes took 14 s); its
// work counted, past the limit given it throws (65,535 tiles took some 8 minutes)
{
  const N = 2000;
  const region = (rects) => {
    const b = Buffer.alloc(8 + 3 + rects.length * 8 + 4);
    b.writeUInt16LE(0xccc6, 0); b.writeUInt32LE(b.length, 2); b.writeUInt16LE(rects.length, 9);
    rects.forEach((r, i) => r.forEach((v, k) => b.writeUInt16LE(v, 11 + i * 8 + k * 2)));
    return b;
  };
  const tiles = (n, tx = 0) => {
    const b = Buffer.alloc(8 + 14 + 5 + n * 19);
    b.writeUInt16LE(0xccc7, 0); b.writeUInt32LE(b.length, 2); b[8 + 6] = 1; b.writeUInt16LE(n, 8 + 8); b.fill(0x66, 22, 27);
    for (let i = 0, t = 27; i < n; i++, t += 19) { b.writeUInt16LE(0xcac3, t); b.writeUInt32LE(19, t + 2); b.writeUInt16LE(tx, t + 9); }
    return b;
  };
  const d = new RfxDecoder();
  const t0 = performance.now();
  d.decode(new Uint8Array(Buffer.concat([region(Array(64).fill([0, 0, 64, 64])), tiles(N)])), 1920, 1080);
  const ms = performance.now() - t0, work = d.work;
  d.decode(new Uint8Array(Buffer.concat([region([[0, 0, 64, 64]]), tiles(N, 5)])), 1920, 1080);   // (column 5: outside the region)
  const outside = d.work;
  const thrown = attempt(() => d.decode(new Uint8Array(Buffer.concat([region([[0, 0, 64, 64]]), tiles(N)])), 1920, 1080, 100 * 4096));
  check('RemoteFX: tiles decoded only where they show, converted once, their work limited', work === N * 8192 && outside === 0
    && /past its budget/.test(thrown) && ms < 8000, JSON.stringify({ work, outside, thrown, ms: Math.round(ms) }));
}

// RemoteFX progressive: the tile states kept within the surfaces' area (the tiles that cover 4 times the output, and 1,024
// more): 4,000 surfaces of 1 x 1, a first pass on each, keep 3,049 at most (24 to 48 KB each; before, up to 16,384: 768 MB)
{
  const reg = Buffer.alloc(18 + 8 + 5 + 16 + 23);
  reg.writeUInt16LE(0xccc4, 0); reg.writeUInt32LE(reg.length, 2); reg[6] = 64; reg.writeUInt16LE(1, 7);
  reg[9] = 1; reg[10] = 1; reg.writeUInt16LE(1, 12); reg.writeUInt16LE(1, 22); reg.writeUInt16LE(1, 24);
  reg.fill(0x66, 26, 31); reg[31] = 0; reg.fill(0x11, 32, 47);
  reg.writeUInt16LE(0xccc6, 47); reg.writeUInt32LE(23, 49); reg[61] = 0xff;   // a first pass of full quality, empty
  const w2 = (id) => { const b = Buffer.alloc(13); b.writeUInt16LE(id, 0); b.writeUInt16LE(9, 2); b[8] = 0x20; b.writeUInt32LE(reg.length, 9); return pdu(2, Buffer.concat([b, reg])); };
  const g = new GfxPipeline(() => {});
  for (let id = 1; id <= 4000; id += 500) {
    const parts = [];
    for (let k = id; k < id + 500; k++) parts.push(pdu(9, [k & 255, k >> 8, 1, 0, 1, 0, 0x20]), w2(k));   // (surface k, 1 x 1)
    g.onData(msg(...parts));
  }
  check('progressive: the tile states kept within the surfaces\' area', g.prog.kept.size === Math.ceil(4 * 1920 * 1080 / 4096) + 1024 && g.prog.maxTiles === 3049,
    `${g.prog.kept.size} kept, ${g.prog.maxTiles} at most`);
}

// RemoteFX progressive: a region whose count of rectangles runs past its block takes only those inside it (before, it read
// the rest from the tiles after it, rectangles the count of what is allocated never saw: 21 KB of them took 316 MB)
{
  const W = 1920, H = 1080, parts = [];
  const a = Buffer.alloc(18 + 16);                     // two 1 x 1 rectangles in opposite corners (sparse)
  a.writeUInt16LE(0xccc4, 0); a.writeUInt32LE(a.length, 2); a[6] = 64; a.writeUInt16LE(2, 7);
  a.writeUInt16LE(1, 22); a.writeUInt16LE(1, 24); a.writeUInt16LE(W - 1, 26); a.writeUInt16LE(H - 1, 28); a.writeUInt16LE(1, 30); a.writeUInt16LE(1, 32);
  parts.push(a);
  for (let k = 0; k < 10; k++) {
    const b = Buffer.alloc(18), r = Buffer.alloc(512);  // a block with none inside it, saying 64; then what would be read as them
    b.writeUInt16LE(0xccc4, 0); b.writeUInt32LE(18, 2); b[6] = 64; b.writeUInt16LE(64, 7);
    r.writeUInt16LE(512, 2);
    for (let i = 1; i < 64; i++) { r.writeUInt16LE(W, i * 8 + 4); r.writeUInt16LE(H, i * 8 + 6); }
    parts.push(b, r);
  }
  const boxes = new ProgressiveDecoder().decode(1, new Uint8Array(Buffer.concat(parts)), W, H);
  const px = boxes.reduce((n, b) => n + b.w * b.h, 0);
  check('progressive: a region\'s rectangles only from its own block', px === 2, `${boxes.length} boxes, ${px} pixels`);
}

// H.264: 8 surfaces with a decoder at most; the 9th closes the decoder of the one used least lately (before, any number:
// 2,000 surfaces of 1 x 1 had 2,000 decoders), and that one starts again at its next key frame
{
  const Dec0 = globalThis.VideoDecoder, decs = [];
  globalThis.VideoDecoder = class extends Dec0 { constructor(o) { super(o); decs.push(this); } };
  const g = new GfxPipeline(() => {});
  for (let id = 1; id <= 9; id++) g.onData(msg(create(id), avc(id, key(100)), end(id)));
  g.onData(msg(avc(2, delta), end(10)));               // (2 used again: 3 is now the one used least lately)
  g.onData(msg(create(10), avc(10, key(100)), end(11)));
  g.onData(msg(avc(1, key(100)), end(12)));            // (1 again, with a key frame: a decoder of its own again)
  const open = decs.filter((d) => !d.closed).length, closed = decs.map((d, i) => (d.closed ? i + 1 : 0)).filter(Boolean);
  globalThis.VideoDecoder = Dec0;
  await new Promise((r) => setTimeout(r, 20));
  check('H.264: 8 surfaces with a decoder at most, the one used least lately closed', g.decoders.size === 8 && open === 8 && closed.join() === '1,3,4'
    && [...g.decoders.keys()].sort((x, y) => x - y).join() === '1,2,5,6,7,8,9,10', JSON.stringify({ open, closed, ids: [...g.decoders.keys()] }));
}

console.log(failed ? `\n${failed} failed` : '\nAll tests passed');
process.exit(failed ? 1 : 0);
