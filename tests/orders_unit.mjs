// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// Unit tests for the drawing order parser (encodings built by hand following MS-RDPEGDI 2.2.2.2.1.1).
import { OrderParser, drawPattern, orderColor, rop3 } from '../public/assets/orders.js';

let fail = 0;
const eq = (name, got, want) => {
  const ok = JSON.stringify(got) === JSON.stringify(want);
  fail += ok ? 0 : 1;
  console.log((ok ? 'OK   ' : 'FAIL ') + name + (ok ? '' : `\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`));
};
const i16 = (v) => [v & 255, (v >> 8) & 255];
const run = (bytes, bpp = 32, parser = new OrderParser()) => {
  const out = [];
  const ok = parser.parse(new Uint8Array([bytes.count & 255, bytes.count >> 8, ...bytes.data]), bpp, (c) => out.push(c));
  return { ok, out, parser };
};

// 1) ScrBlt, type change, all 7 fields, absolute coordinates
let r = run({ count: 1, data: [0x09, 0x02, 0x7f, ...i16(10), ...i16(20), ...i16(300), ...i16(200), 0xcc, ...i16(10), ...i16(40)] });
eq('ScrBlt absolute', r.out, [{ op: 'copy', x: 10, y: 20, w: 300, h: 200, sx: 10, sy: 40, clip: null }]);

// 2) same parser: ScrBlt again with delta coordinates, only top and nYSrc changed
r = run({ count: 1, data: [0x11, 0x42, 0x5, 0x80] }, 32, r.parser);   // fields 2 and 7? -> flags 0x42
eq('ScrBlt delta', r.out, [{ op: 'copy', x: 10, y: 25, w: 300, h: 200, sx: 10, sy: -88, clip: null }]);

// 3) OpaqueRect 16 bpp (white 0xffff) with bounds (absolute left/top/right/bottom)
r = run({ count: 1, data: [0x0d, 0x0a, 0x7f, 0x0f, ...i16(0), ...i16(0), ...i16(99), ...i16(49), ...i16(0), ...i16(0), ...i16(640), ...i16(480), 0xff, 0xff, 0x00] }, 16);
eq('OpaqueRect + bounds', r.out, [{ op: 'fill', x: 0, y: 0, w: 640, h: 480, color: 0xffffffff, clip: { l: 0, t: 0, r: 99, b: 49 } }]);

// 4) zero-bounds-delta reuses previous bounds; only the blue byte changes (field 7)
r = run({ count: 1, data: [0x25, 0x40, 0x00] }, 16, r.parser);
eq('OpaqueRect zero bounds delta', r.out, [{ op: 'fill', x: 0, y: 0, w: 640, h: 480, color: 0xffffffff, clip: { l: 0, t: 0, r: 99, b: 49 } }]);

// 5) DstBlt DSTINVERT, then BLACKNESS, then DSTCOPY (ignored)
r = run({ count: 3, data: [0x09, 0x00, 0x1f, ...i16(1), ...i16(2), ...i16(3), ...i16(4), 0x55, 0x01, 0x10, 0x00, 0x01, 0x10, 0xaa] });
eq('DstBlt ROPs', r.out.map((o) => o.op + (o.color ? ':' + o.color.toString(16) : '')), ['invert', 'fill:ff000000']);

// 6) PatBlt solid brush, PATCOPY, colour fields 6 and 7 (3 bytes), brush fields skipped
r = run({ count: 1, data: [0x09, 0x01, 0xff, 0x0f, ...i16(5), ...i16(6), ...i16(7), ...i16(8), 0xf0, 0, 0, 0, 0x33, 0x22, 0x11, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0] });
eq('PatBlt', r.out, [{ op: 'fill', x: 5, y: 6, w: 7, h: 8, color: orderColor(0x112233, 32), clip: null }]);

// 7) unknown order type stops parsing
r = run({ count: 1, data: [0x09, 0x16, 0x00] });
eq('unknown order', r.ok, false);

// 8) cache bitmap v2 (32 bpp, uncompressed, 2x2, height = width, cache 1 index 5), then MemBlt drawing from it
const extra = 1 | (6 << 3) | (0x01 << 7);
r = run({ count: 2, data: [0x03, ...i16(12), ...i16(extra), 4, 0x02, 0x10, 0x05,
  1, 2, 3, 0, 4, 5, 6, 0, 7, 8, 9, 0, 10, 11, 12, 0,                                  // rows bottom-up, B G R X
  0x09, 0x0d, 0xff, 0x01, ...i16(1), ...i16(100), ...i16(50), ...i16(2), ...i16(2), 0xcc, ...i16(0), ...i16(0), ...i16(5)] });
eq('cache bitmap v2', r.out[0] && [r.out[0].op, r.out[0].id, r.out[0].idx, r.out[0].w, r.out[0].h, [...r.out[0].px].map((v) => v.toString(16))],
  ['cache', 1, 5, 2, 2, ['ff070809', 'ff0a0b0c', 'ff010203', 'ff040506']]);
eq('MemBlt', r.out[1], { op: 'mem', id: 1, idx: 5, x: 100, y: 50, w: 2, h: 2, sx: 0, sy: 0, rop: 0xcc, clip: null });
// ... not stored when larger than the desktop (max pixels, from stream-worker.js): its size, from the data, asked for gigabytes
const cached = [];
new OrderParser().parse(new Uint8Array([1, 0, 0x03, ...i16(12), ...i16(extra), 4, 0x02, 0x10, 0x05, ...Array(16).fill(0)]), 32, (c) => cached.push(c), undefined, 3);
eq('cache bitmap v2 larger than the desktop', cached, []);

// 9) other secondary orders (here a brush cache) are skipped by their length
r = run({ count: 2, data: [0x03, ...i16(0), ...i16(0), 7, 0, 0, 0, 0, 0, 0, 0, 0x09, 0x0a, 0x0f, ...i16(1), ...i16(2), ...i16(3), ...i16(4)] });
eq('secondary order skipped', r.ok && r.out.length === 1 && r.out[0].op, 'fill');

// 10) glyphs: Cache Glyph (revision 2, sent as order type 3 for glyph support level "encode", as xrdp does: cache 2,
// index 5: 3x2 at offset 0,-8 in the 1-2 byte encodings, rows padded to 4 bytes), then GlyphIndex with
// variable pitch (two glyphs 10 px apart), an opaque rectangle (foreground colour field) and text in the background field;
// both rectangles end before their right and bottom values (as Windows Server 2003 draws them: compared with its bitmaps)
const g = new OrderParser();
r = run({ count: 1, data: [0x03, ...i16(9 - 7), ...i16(2 | (1 << 8)), 3, 5, 0x00, 0x48, 3, 2, 0xa0, 0x40, 0, 0] }, 32, g);
eq('cache glyph', r.out.map((o) => [o.op, o.key, o.w, o.h, [...o.bits]]), [['glyph', 517, 3, 2, [0xa0, 0x40]]]);
const gi = (data, more = []) => [0x09, 0x1b, 0xff, 0x3f, 0x38, 2, 0x02, 0, 0, 0x11, 0x22, 0x33, 0x44, 0x55, 0x66,
  ...i16(100), ...i16(40), ...i16(140), ...i16(52), ...i16(98), ...i16(40), ...i16(150), ...i16(52), ...i16(100), ...i16(50), data.length, ...data, ...more];
r = run({ count: 1, data: gi([5, 0, 5, 10]) }, 32, g);
eq('GlyphIndex', r.out, [{ op: 'fill', x: 98, y: 40, w: 52, h: 12, color: orderColor(0x665544, 32), clip: null },
  { op: 'text', color: orderColor(0x332211, 32), glyphs: [517, 100, 42, 517, 110, 42], x: 100, y: 40, w: 40, h: 12 }]);

// 11) fragments: add the bytes "5 0 5 10" as fragment 1, then use it 30 px further (its own first delta is 0)
r = run({ count: 1, data: gi([5, 0, 5, 10, 0xff, 1, 4, 0xfe, 1, 30]) }, 32, g);
eq('fragment add and use', r.out[1].glyphs, [517, 100, 42, 517, 110, 42, 517, 140, 42, 517, 150, 42]);

// 11b) glyphs one text order places, 1024 at most: a fragment of 95 glyphs used 20 times placed 1995 (before, fragments
// used again and again made some 32,000 of a single order of 255 bytes, each a path filled on the page)
{
  const frag = Array.from({ length: 95 }, () => [5, 0]).flat();
  r = run({ count: 1, data: gi([...frag, 0xff, 2, 190, ...Array.from({ length: 20 }, () => [0xfe, 2, 0]).flat()]) }, 32, g);
  eq('a text order places 1024 glyphs at most', r.out[1]?.glyphs.length, 3 * 1024);
}

// 11c) ... and an update's orders, each index counted, also one with no glyph: a fragment of 250 indexes never sent, used 125
// times by an order repeated with one byte, went through 65,535 x 31,250 of them (the worker for minutes); past 1,048,576 the
// rest of the update is left out
{
  const p = new OrderParser();
  run({ count: 1, data: gi([...Array(250).fill(9), 0xff, 3, 250]) }, 32, p);
  const uses = gi(Array.from({ length: 125 }, () => [0xfe, 3]).flat());
  uses[5] = 0; uses[6] = 0x20; uses[7] = 8;                // (fixed pitch: no deltas in the data)
  r = run({ count: 65535, data: [...uses, ...Array.from({ length: 65534 }, () => [0xc1]).flat()] }, 32, p);
  eq('an update\'s orders go through 1,048,576 glyph indexes at most, those never sent too', [r.ok, p.placed], [false, 1048577]);
  r = run({ count: 1, data: gi([5, 0, 5, 10]) }, 32, p);
  eq('... the next update as always', [r.ok, r.out.length], [true, 1]);
}
// 11d) ... and the cached bitmaps of an update, what those of a bitmap update may take (pixelRoom): 65,535 of 64 x 64, 12
// bytes each, made 1 GB
{
  const rle = [0xf3, ...i16(4096), 0x34, 0x12], one = [0x03, ...i16((4 + rle.length - 7) & 0xffff), ...i16(2 | (4 << 3) | (8 << 7)), 5, 64, 64, rle.length, 0, ...rle];
  let px = 0;
  const parser = new OrderParser();
  const n = 20000, data = Uint8Array.from([n & 255, n >> 8, ...Array.from({ length: n }, () => one).flat()]);
  const ok = parser.parse(data, 16, (c) => { px += c.px.length; }, new Uint32Array(256), 1920 * 1088);
  eq('an update\'s cached bitmaps within what they may take', [ok, px <= 16 * 4999168, px >= 4 * 4999168], [false, true, true]);
}

// 12) FastGlyph: defines glyph 7 of cache 2 (offset 1,-4 with the 2-byte encodings, 2x1) and draws it; opaque rect from bk
r = run({ count: 1, data: [0x09, 0x18, 0xff, 0x7f, 2, 0, 0x02, 0x11, 0x22, 0x33, 0x44, 0x55, 0x66, ...i16(10), ...i16(20), ...i16(30), ...i16(29),
  ...i16(0), ...i16(0x0f), ...i16(0), ...i16(-32768), ...i16(12), ...i16(28), 7, 7, 1, 0x44, 2, 1, 0xc0] }, 32, g);
eq('FastGlyph', r.out.map((o) => o.op === 'glyph' ? [o.key, o.w, o.h, [...o.bits]] : o.op === 'fill' ? [o.x, o.y, o.w, o.h] : o.glyphs),
  [[519, 2, 1, [0xc0]], [10, 20, 20, 9], [519, 13, 24]]);

// 12b) FastGlyph with fixed pitch (ulCharInc 8) draws its one glyph only: index 5 of cache 0 at 10,10, not also glyph 0 at 18,10
const fg = new OrderParser();
const fastGlyph = (idx, inc) => [0x09, 0x18, 0xff, 0x7f, 0, inc, 0x02, 0x11, 0x22, 0x33, 0x44, 0x55, 0x66, ...i16(0), ...i16(0), ...i16(100), ...i16(100),
  ...i16(0), ...i16(0), ...i16(0), ...i16(0), ...i16(10), ...i16(10), 6, idx, 0, 0, 1, 1, 0x80];
run({ count: 1, data: fastGlyph(0, 0) }, 32, fg);                                  // defines glyph 0 of cache 0
r = run({ count: 1, data: fastGlyph(5, 8) }, 32, fg);
eq('FastGlyph with fixed pitch: one glyph', r.out.find((o) => o.op === 'text')?.glyphs, [5, 10, 10]);

// 12c) glyphs kept only within the caches offered (Client.php: 10 caches, their entries and cell sizes): a cache past 9, an
// index past its entries or a bitmap larger than its cell left out (before, any cache of 256 and up to 2 KB: 65,536 glyphs
// of checkerboard bits made millions of rectangles on the page)
const fgx = (cache, idx, w, h) => {
  const cb = ((w + 7) >> 3) * h;
  return [0x09, 0x18, 0xff, 0x7f, cache, 0, 0x02, 0x11, 0x22, 0x33, 0x44, 0x55, 0x66, ...i16(0), ...i16(0), ...i16(100), ...i16(100),
    ...i16(0), ...i16(0), ...i16(0), ...i16(0), ...i16(10), ...i16(10), 5 + cb, idx, 0, 0, w, h, ...Array(cb).fill(0xaa)];
};
const keysOf = (d) => run({ count: 1, data: d }, 32, new OrderParser()).out.filter((o) => o.op === 'glyph').map((o) => o.key);
eq('glyph caches: only within those offered', [keysOf(fgx(12, 1, 1, 1)), keysOf(fgx(0, 1, 16, 4)), keysOf(fgx(9, 70, 8, 8)), keysOf(fgx(9, 3, 8, 8))],
  [[], [], [], [9 * 256 + 3]]);

// 13) FastIndex with fixed pitch (ulCharInc 6) using glyphs 5 and 7; cache glyph (cache 2, index 9) first
r = run({ count: 2, data: [0x03, ...i16(9 - 7), ...i16(2 | (1 << 8)), 3, 9, 0x41, 0x02, 1, 1, 0x80, 0, 0, 0,
  0x09, 0x13, 0xff, 0x7f, 2, 6, 0x02, 0x11, 0x22, 0x33, 0x44, 0x55, 0x66, ...i16(0), ...i16(0), ...i16(99), ...i16(99),
  ...i16(1), ...i16(1), ...i16(2), ...i16(2), ...i16(50), ...i16(60), 3, 5, 7, 9] }, 32, g);
eq('cache glyph + FastIndex', [r.out[0].key, r.out[0].w, r.out[0].h, r.out[2].glyphs], [521, 1, 1, [517, 50, 52, 519, 57, 56, 521, 61, 62]]);

// 14) PatBlt PATCOPY with an 8x8 pattern brush (style 3), sent from the bottom up as a Windows bitmap: the hatch field the
// bottom row, the extra field's 7 bytes upwards (taken as the top row, Server 2003's 50 % grey came out inverted against its
// own pixels)
r = run({ count: 1, data: [0x09, 0x01, 0xff, 0x0f, ...i16(5), ...i16(6), ...i16(7), ...i16(8), 0xf0, 0x11, 0x11, 0x11, 0x22, 0x22, 0x22, 2, 3, 3, 0xaa, 1, 2, 3, 4, 5, 6, 7] });
eq('PatBlt pattern brush', r.out, [{ op: 'pattern', x: 5, y: 6, w: 7, h: 8, rows: [7, 6, 5, 4, 3, 2, 1, 0xaa], ox: 2, oy: 3,
  set: orderColor(0x111111, 32), clear: orderColor(0x222222, 32), rop: 0xf0, clip: null }]);

// 14b) PatBlt PATINVERT XORs the brush, that pattern and then a solid one (style 0: the foreground field), instead of
// inverting the whole rectangle; MemBlt sends its ROP (SRCAND here; they were all drawn as a copy)
r = run({ count: 3, data: [0x09, 0x01, 0xff, 0x0f, ...i16(5), ...i16(6), ...i16(7), ...i16(8), 0x5a, 0x11, 0x11, 0x11, 0x22, 0x22, 0x22, 2, 3, 3, 0xaa, 1, 2, 3, 4, 5, 6, 7,
  0x01, 0x00, 0x02, 0,                                                                 // field 10: brush style 0
  0x09, 0x0d, 0xff, 0x01, ...i16(1), ...i16(100), ...i16(50), ...i16(2), ...i16(2), 0x88, ...i16(0), ...i16(0), ...i16(5)] });
const patinvert = { op: 'pattern', x: 5, y: 6, w: 7, h: 8, rows: [7, 6, 5, 4, 3, 2, 1, 0xaa], ox: 2, oy: 3, set: orderColor(0x111111, 32), clear: orderColor(0x222222, 32), rop: 0x5a, clip: null };
eq('PatBlt PATINVERT with a pattern and a solid brush, MemBlt SRCAND', r.out, [patinvert, { ...patinvert, rows: [0, 0, 0, 0, 0, 0, 0, 0] },
  { op: 'mem', id: 1, idx: 5, x: 100, y: 50, w: 2, h: 2, sx: 0, sy: 0, rop: 0x88, clip: null }]);

// 14c) raster operations pixel by pixel (main thread): MemBlt ROPs on S and D (the brush of MemBlt is white: MERGECOPY P & S
// is S, PATPAINT P | ~S | D is white), alpha always opaque; PATINVERT XORs each pixel with its brush pixel from the origin
const S = 0x0f0f0f, D = 0x123456;
const memRops = [[0x88, S & D], [0xee, S | D], [0x66, S ^ D], [0x33, ~S], [0x44, S & ~D], [0x11, ~(S | D)], [0xbb, ~S | D], [0xcc, S], [0xc0, S], [0xfb, ~0]];
eq('MemBlt ROPs', memRops.map(([rop]) => { const d = Uint32Array.of(D); rop3({ rop }, d, Uint32Array.of(S), 0, 0, 1, 1); return d[0].toString(16); }),
  memRops.map(([, v]) => ((v | 0xff000000) >>> 0).toString(16)));
const dst = new Uint32Array(8).fill(0xff102030);                                      // 8x1 at 3,5; brush origin 1,0: row 5, column 0 at x = 9
rop3({ rop: 0x5a, rows: [0, 0, 0, 0, 0, 0x80, 0, 0], set: 0xff0000ff, clear: 0xff00ff00, ox: 1, oy: 0 }, dst, null, 3, 5, 8, 1);
eq('PATINVERT pixel by pixel', [...dst].map((v) => v.toString(16)), [...Array(8)].map((_, i) => ((0xff102030 ^ (i === 6 ? 0xff : 0xff00)) | 0xff000000) >>> 0).map((v) => v.toString(16)));

// 14d) Mem3Blt (offered now: Windows drew what needs it as bitmaps): its 16 fields, the brush as a PatBlt's; through any ROP3
// with that brush, the cached bitmap and the screen (PSDPxax, MERGECOPY); truncated: the update ends
r = run({ count: 1, data: [0x09, 0x0e, 0xff, 0xff, 0x00, ...i16(0x0101), ...i16(100), ...i16(50), ...i16(8), ...i16(1), 0xb8, ...i16(0), ...i16(0),
  0x11, 0x11, 0x11, 0x22, 0x22, 0x22, 2, 3, 3, 0xaa, 1, 2, 3, 4, 5, 6, 7, ...i16(5)] });
eq('Mem3Blt', r.out, [{ op: 'mem', id: 1, idx: 5, x: 100, y: 50, w: 8, h: 1, sx: 0, sy: 0, rop: 0xb8, clip: null, rows: [7, 6, 5, 4, 3, 2, 1, 0xaa], ox: 2, oy: 3,
  set: orderColor(0x111111, 32), clear: orderColor(0x222222, 32) }]);
const m3src = Uint32Array.from([0, 1, 2, 3, 4, 5, 6, 7], (i) => 0xff000000 | (0x0f0f0f * (i + 1)));
const m3brush = { rows: [0, 0, 0, 0, 0, 0x80, 0, 0], set: 0xff0000ff, clear: 0xff00ff00, ox: 1, oy: 0 };   // set at x = 9 (row 5, 8x1 at 3,5)
const m3 = [[0xb8, (p, s, d) => ((p ^ d) & s) ^ p], [0xc0, (p, s) => p & s]].map(([rop, f]) => {
  const d = new Uint32Array(8).fill(0xff102030);
  rop3({ rop, ...m3brush }, d, m3src, 3, 5, 8, 1);
  return [...d].every((v, i) => v === ((f(i === 6 ? 0xff0000ff : 0xff00ff00, m3src[i], 0xff102030) | 0xff000000) >>> 0));
});
eq('Mem3Blt ROPs with its brush, the bitmap and the screen', m3, [true, true]);
eq('truncated Mem3Blt', (() => { try { return run({ count: 1, data: [0x09, 0x0e, 0xff, 0xff] }).ok; } catch (e) { return 'threw ' + e.message; } })(), false);

// 15) corrupt data ends the update (parse returns false) instead of throwing: it closed the whole session
const safe = (bytes, bpp) => { try { return run(bytes, bpp).ok; } catch (e) { return 'threw ' + e.message; } };
eq('corrupt cached bitmap', safe({ count: 1, data: [0x03, ...i16(5 - 7), ...i16(0x0420), 5, 8, 8, 1, 0, 0xa0] }, 16), false);   // RLE byte 0xa0
eq('truncated MemBlt', safe({ count: 1, data: [0x09, 0x0d, 0x01] }), false);

// 16) a glyph whose bitmap is not there, or larger than the largest cache cell (2048 bytes), is not stored: an 8192x8192
// glyph without data froze the main thread building its path
r = run({ count: 1, data: [0x03, ...i16(7 - 7), ...i16(1 << 8), 3, 7, 0, 0, 0xa0, 0x00, 0xa0, 0x00] });
eq('oversized cache glyph', r.out, []);
r = run({ count: 1, data: [0x09, 0x18, 0xff, 0x7f, 2, 0, 0x02, 0x11, 0x22, 0x33, 0x44, 0x55, 0x66, ...i16(10), ...i16(20), ...i16(30), ...i16(29),
  ...i16(0), ...i16(0x0f), ...i16(0), ...i16(-32768), ...i16(12), ...i16(28), 7, 7, 0, 0, 0xa0, 0x00, 0xa0, 0x00] });
eq('oversized FastGlyph', r.out.filter((o) => o.op === 'glyph'), []);

// ... and only within the cells offered (600, 600 and 1024 entries of up to 256, 1024 and 4096 pixels): a server could fill
// 65,535 entries of any size
{
  const two = (v) => (v < 0x80 ? [v] : [0x80 | (v >> 8), v & 255]);
  const four = (v) => (v < 0x40 ? [v] : v < 0x4000 ? [0x40 | (v >> 8), v & 255] : [0x80 | (v >> 16), (v >> 8) & 255, v & 255]);
  const v2 = (id, w, idx) => {
    const body = [...two(w), ...four(w * w * 4), ...two(idx), ...Array(w * w * 4).fill(0)];
    return [0x03, ...i16(body.length - 7), ...i16(id | (6 << 3) | (1 << 7)), 4, ...body];
  };
  const stored = (id, w, idx) => run({ count: 1, data: v2(id, w, idx) }).out.length;
  eq('cache bitmap v2 within the cells offered', [stored(0, 2, 599), stored(0, 2, 600), stored(0, 16, 1), stored(0, 17, 1), stored(1, 32, 599),
    stored(1, 33, 1), stored(2, 64, 1023), stored(2, 64, 1024), stored(2, 65, 1), stored(3, 2, 1)], [1, 0, 1, 0, 1, 0, 1, 0, 0, 0]);
}
// RemoteApp windowing orders (alternate secondary, TS_ALTSEC_WINDOW): a new window with its fields, one changed (only the
// fields sent), one deleted, the desktop (active window and z-order), a window icon (skipped whole), and the next order of
// the update still read
{
  const u32 = (v) => [v & 255, (v >> 8) & 255, (v >> 16) & 255, (v >>> 24) & 255];
  const s16 = (s) => [...i16(s.length * 2), ...[...s].flatMap((c) => i16(c.charCodeAt(0)))];
  const rect = (l, t, r, b) => [...i16(l), ...i16(t), ...i16(r), ...i16(b)];
  const order = (flags, body) => { const size = 7 + body.length; return [0x2e, ...i16(size), ...u32(flags), ...body]; };
  const WIN = 0x01000000, NEW = 0x10000000, DEL = 0x20000000;
  const fresh = order(WIN | NEW | 0x2 | 0x8 | 0x10 | 0x4 | 0x800 | 0x400 | 0x1000 | 0x200, [...u32(0x20004), ...u32(0), ...u32(0x16CF0000), ...u32(0x100), 5,
    ...s16('Bloc de notas'), ...u32(100), ...u32(-20), ...u32(640), ...u32(480), ...u32(108), ...u32(-20), ...i16(2), ...rect(0, 0, 624, 30), ...rect(0, 30, 624, 470)]);
  const shown = order(WIN | 0x10, [...u32(0x20004), 2]);
  const gone = order(WIN | DEL, u32(0x20008));
  const desk = order(0x04000000 | 0x20 | 0x10, [...u32(0x20004), 2, ...u32(0x20004), ...u32(0x20008)]);
  const icon = order(WIN | 0x40000000, [...u32(0x20004), 1, 2, 3, 4, 5, 6, 7, 8, 9]);
  r = run({ count: 6, data: [...fresh, ...shown, ...gone, ...desk, ...icon, 0x09, 0x0a, 0x7f, 0x0f, ...i16(0), ...i16(0), ...i16(9), ...i16(9), ...i16(1), ...i16(2), ...i16(3), ...i16(4), 0xff, 0, 0] });
  eq('windowing orders: new, changed, deleted, desktop; an icon skipped, the next order read', [r.ok, r.out.map((o) => o.op), r.out[0], r.out[1], r.out[2], r.out[3]], [true,
    ['window', 'window', 'window', 'desktop', 'fill'],
    { op: 'window', id: 0x20004, new: true, owner: 0, style: 0x16CF0000, exStyle: 0x100, show: 5, title: 'Bloc de notas', x: 100, y: -20, w: 640, h: 480,
      visX: 108, visY: -20, vis: [[0, 0, 624, 30], [0, 30, 624, 470]] },
    { op: 'window', id: 0x20004, new: false, show: 2 }, { op: 'window', id: 0x20008, deleted: true }, { op: 'desktop', active: 0x20004, order: [0x20004, 0x20008] }]);
  eq('alternate secondary orders other than windowing: not negotiated', run({ count: 1, data: [0x02, 4, 0, 1, 2] }).ok, false);
  const arcs = run({ count: 3, data: [...order(0x04000000 | 0x02 | 0x08, []), ...order(0x04000000 | 0x02 | 0x04, []), ...order(0x04000001, [])] }).out;
  // a window's more than 64 rectangles: their bounding box (each was walked at every update of the screen: thousands a window
  // froze the page); 64, as they are
  const many = (n) => order(WIN | NEW | 0x1000 | 0x200, [...u32(0x30001), ...u32(0), ...u32(0), ...i16(n), ...Array.from({ length: n }, (_, i) => rect(i, i * 2, i + 10, i * 2 + 5)).flat()]);
  const vis = (n) => run({ count: 1, data: many(n) }).out[0]?.vis;
  eq('windowing orders: more than 64 rectangles of a window as their bounding box', [vis(64)?.length, vis(100)], [64, [[0, 0, 109, 203]]]);
  eq('desktop orders: the server sending its windows again, all sent, not monitored', arcs,
    [{ op: 'desktop', began: true }, { op: 'desktop', completed: true }, { op: 'desktop', none: true }]);
}

// colour conversion
eq('colour 16 bpp red', orderColor(0xf800, 16).toString(16), 'ff0000ff');
eq('colour 24 bpp (R,G,B bytes, as xrdp sends them)', orderColor(0x0000ff, 24).toString(16), 'ff0000ff');
// 8 bpp (a server capped at 8 bits): an order colour is an index of the palette (it was taken for a red level)
{
  const pal8 = new Uint32Array(256);
  pal8[5] = 0xffff8000;
  const out8 = [];
  new OrderParser().parse(Uint8Array.of(1, 0, 0x09, 0x0a, 0x7f, 10, 0, 20, 0, 30, 0, 40, 0, 5, 0, 0), 8, (o) => out8.push(o), pal8, 1 << 20);
  eq('colour 8 bpp: the palette entry', out8.map((o) => o.color.toString(16)), ['ffff8000']);
}

// a Demand Active, also a reactivation (Windows Server 2003 going back to a disconnected session, a reconnection for a new
// size): the orders' history starts anew, as the server's does. Kept, what the server leaves out as unchanged from the start
// took an old value: the desktop's fill clipped from x 390 instead of 0 (strips of it left grey) and text sent with delta
// coordinates drawn hundreds of pixels from its place (seen on Server 2003). Here a bound left out, and an order without a type
const desk = (bf, bounds) => [0x0d, 0x0a, 0x7f, bf, ...bounds.flatMap(i16), ...i16(0), ...i16(0), ...i16(1024), ...i16(738), 0x39, 0x6d, 0xa5];
const patBlt = [0x01, 0x0f, ...i16(1), ...i16(2), ...i16(3), ...i16(4)];   // no type change: PatBlt at the start
{
  const p = new OrderParser(), out = [];
  p.parse(Uint8Array.of(1, 0, ...desk(0x0f, [390, 0, 1023, 22])), 32, (o) => out.push(o));
  p.resetState();
  p.parse(Uint8Array.of(2, 0, ...desk(0x0e, [23, 22, 348]), ...patBlt), 32, (o) => out.push(o));
  eq('a Demand Active: the orders\' history anew (bounds, type, fields)', out.map((o) => [o.op, o.x, o.y, o.w, o.h, o.clip]),
    [['fill', 0, 0, 1024, 738, { l: 390, t: 0, r: 1023, b: 22 }], ['fill', 0, 0, 1024, 738, { l: 0, t: 23, r: 22, b: 348 }], ['fill', 1, 2, 3, 4, null]]);
}
// ... and the stream worker starts it anew at each Demand Active it is told of (frame 2)
{
  const posted = [], fetch0 = globalThis.fetch;
  globalThis.postMessage = (m) => posted.push(m);
  globalThis.onmessage = null;
  await import('../public/assets/stream-worker.js');
  const frame = (type, d) => { const b = Buffer.alloc(5); b[0] = type; b.writeUInt32LE(d.length, 1); return new Uint8Array(Buffer.concat([b, Buffer.from(d)])); };
  const active = [...i16(1024), ...i16(768), 32];
  const reads = [frame(2, active), frame(1, [0, 1, 0, ...desk(0x0f, [390, 0, 1023, 22])]), frame(2, active), frame(1, [0, 1, 0, ...desk(0x0e, [23, 22, 348])])];
  globalThis.fetch = async () => ({ ok: true, body: { getReader: () => ({ read: async () => (reads.length ? { value: reads.shift(), done: false } : { done: true }) }) } });
  await globalThis.onmessage({ data: { url: 'https://gateway.test/rdp.php?a=stream', headers: {}, body: '' } });
  globalThis.onmessage({ data: { cmd: 'stop' } });
  globalThis.fetch = fetch0;
  eq('stream worker: the orders\' history anew at a Demand Active (frame 2)', posted.filter((m) => m.t === 'ops').flatMap((m) => m.cmds).map((c) => c.clip),
    [{ l: 390, t: 0, r: 1023, b: 22 }, { l: 0, t: 23, r: 22, b: 348 }]);
}
// ... and a live stream that stops coming once the page watches it (the network gone without a word: the browser kept
// waiting, the desktop still, until it gave up): ended as stalled, with the time of the last thing that came, once two of
// the gateway's keep-alives came in time; one without keep-alives (a proxy holding them back, say) is not ended so
{
  const posted = [], fetch0 = globalThis.fetch;
  globalThis.postMessage = (m) => posted.push(m);
  const frame = (type, d) => { const b = Buffer.alloc(5); b[0] = type; b.writeUInt32LE(d.length, 1); return new Uint8Array(Buffer.concat([b, Buffer.from(d)])); };
  const run = async (reads, ends = true) => {            // [ms, chunk]...; then nothing, until ended (or 1.6 s, for one not to end)
    posted.length = 0;
    let came = 0;                                        // when the last one was given
    globalThis.fetch = async (u, o) => ({ ok: true, body: { getReader: () => ({ read: () => new Promise((res, rej) => {
      const next = reads.shift();
      if (next) setTimeout(() => { came = Date.now(); res({ value: next[1], done: false }); }, next[0]);
      else o.signal.addEventListener('abort', () => rej(new Error('aborted')), { once: true });
    }) }) } });
    const done = globalThis.onmessage({ data: { url: 'https://gateway.test/rdp.php?a=stream', headers: {}, body: '' } });
    globalThis.onmessage({ data: { cmd: 'watch', ms: 300 } });
    const last = await Promise.race([done.then(() => 'ended'), new Promise((r) => setTimeout(() => r('waiting'), ends ? 30000 : 1600))]);
    const at = Date.now();
    if (last === 'waiting') { globalThis.onmessage({ data: { cmd: 'stop' } }); await done; }
    const end = posted.find((m) => m.t === 'end');
    return [last, end?.stalled ? (at - end.stalled > 250 && Math.abs(end.stalled - came) < 90 ? 'stalled since the last' : [at - end.stalled, end.stalled - came]) : null];
  };
  const got = [await run([[0, frame(6, [])], [100, frame(6, [])]]), await run([[0, frame(1, [2, 0, 0])], [100, frame(1, [2, 0, 0])]], false)];
  // ... not while the connection is made again inside the session (a guest joining: frame 14), silent for seconds, until it
  // draws again (before, taken for a cut: the page connected again, ending the process that was doing it)
  const again = [await run([[0, frame(6, [])], [100, frame(6, [])], [10, frame(14, [])], [10, frame(6, [])], [100, frame(6, [])]], false),
    await run([[0, frame(6, [])], [100, frame(6, [])], [10, frame(14, [])], [10, frame(1, [2, 0, 0])], [10, frame(6, [])], [100, frame(6, [])]])];
  globalThis.fetch = fetch0;
  eq('stream worker: not watched while the connection is made again inside the session, until it draws again', again,
    [['waiting', null], ['ended', 'stalled since the last']]);
  eq('stream worker: a live stream that stops coming ended as stalled once its keep-alives were seen in time; not without them',
    got, [['ended', 'stalled since the last'], ['waiting', null]]);
}
// a pattern brush where the browser has no OffscreenCanvas (Safari before 16.4): its tile on a canvas of the page (before,
// the drawing threw, and its clip stayed on the desktop)
{
  const saved = ['document', 'ImageData', 'DOMMatrix'].map((k) => [k, globalThis[k]]);
  const tile = [];
  globalThis.document = { createElement: (t) => { tile.push(t); return { getContext: () => ({ putImageData() {} }) }; } };
  globalThis.ImageData = class { constructor(d, w, h) { Object.assign(this, { d, w, h }); } };
  globalThis.DOMMatrix = class { constructor(m) { this.m = m; } };
  let filled = null;
  let thrown = null;
  try {
    drawPattern({ createPattern: () => ({ setTransform() {} }), fillRect: (...a) => { filled = a; } },
      { x: 1, y: 2, w: 3, h: 4, rows: [0xaa, 0x55, 0xaa, 0x55, 0xaa, 0x55, 0xaa, 0x55], ox: 0, oy: 0, set: 0xffffffff, clear: 0xff000000 });
  } catch (e) { thrown = String(e); }
  for (const [k, v] of saved) globalThis[k] = v;
  eq('a pattern brush without OffscreenCanvas: its tile on a canvas of the page', [thrown, tile, filled], [null, ['canvas'], [1, 2, 3, 4]]);
}
// the stream worker and the graphics pipeline: a fresh worker (module) each, its stream from the frames given
{
  const fetch0 = globalThis.fetch, frame = (type, d) => { const b = Buffer.alloc(5); b[0] = type; b.writeUInt32LE(d.length, 1); return new Uint8Array(Buffer.concat([b, Buffer.from(d)])); };
  const le = (v, n) => Array.from({ length: n }, (_, i) => Math.floor(v / 2 ** (8 * i)) & 255);
  const pdu = (cmd, body) => [...le(cmd, 2), 0, 0, ...le(8 + body.length, 4), ...body];
  const gfxMsg = (...pdus) => [0xe0, 0x04, ...pdus.flat()];
  const reset = (w, h) => pdu(14, [...le(w, 4), ...le(h, 4), ...le(0, 4)]), surface = (w, h) => pdu(9, [1, 0, ...le(w, 2), ...le(h, 2), 0x20]);
  const answer = globalThis.queueMicrotask;               // (the page's answers to the worker's marks, each once it gets to it)
  const marks = (m) => { for (const o of m.ops || []) if (o.op === 'mark') { const f = globalThis.onmessage; answer(() => f({ data: { cmd: 'mark', at: o.at } })); } };
  const worker = async (tag, first, reads) => {           // what the worker posted, with the bytes it moved
    const posted = [];
    globalThis.postMessage = (m, move = []) => { posted.push([m, move.reduce((n, x) => n + (x.byteLength || 0), 0)]); marks(m); };
    await import(`../public/assets/stream-worker.js?${tag}`);
    for (const m of first) globalThis.onmessage({ data: m });
    globalThis.fetch = async () => ({ ok: true, body: { getReader: () => ({ read: async () => (reads.length ? { value: reads.shift(), done: false } : { done: true }) }) } });
    await globalThis.onmessage({ data: { url: 'https://gateway.test/rdp.php?a=stream', headers: {}, body: '' } });
    globalThis.onmessage({ data: { cmd: 'stop' } });
    globalThis.fetch = fetch0;
    return posted;
  };
  const gfxOps = (posted) => posted.filter(([m]) => m.t === 'gfx').flatMap(([m]) => m.ops);
  // the desktop the page asked for, kept when the connection is made again inside the session (frame 14: a late
  // redirection, a guest joining): a surface of 8192 x 8192 still refused after it (before, lost there: the output the
  // server declares alone, four of them passed); a guest's or a recording's, the area a status of the gateway says
  const big = frame(9, gfxMsg(reset(8192, 8192), surface(8192, 8192)));
  const owner = gfxOps(await worker('asked', [{ cmd: 'size', area: 1920 * 1080 }], [big, frame(14, []), frame(9, gfxMsg(reset(8192, 8192), surface(8192, 8192)))]));
  const status = (j) => frame(3, [...Buffer.from(JSON.stringify(j))]);
  const guest = gfxOps(await worker('guest', [], [status({ watch: 'view', area: 1920 * 1080 }), frame(9, gfxMsg(reset(8192, 8192), surface(8192, 8192)))]));
  const unsaid = gfxOps(await worker('unsaid', [], [status({ watch: 'view' }), frame(9, gfxMsg(reset(8192, 8192), surface(8192, 8192)))]));
  // (the owner's desktop made larger later: the largest area said, a smaller one after it not taken)
  const grown = gfxOps(await worker('grown', [], [status({ watch: 'view', area: 1920 * 1080 }), status({ area: 8192 * 8192 }), status({ area: 1920 * 1080 }),
    frame(9, gfxMsg(reset(8192, 8192), surface(8192, 8192)))]));
  const refused = (ops) => [ops.filter((o) => o.op === 'create').length, ops.filter((o) => /larger than the output/.test(o.msg)).length];
  eq('stream worker: the desktop asked for kept across frame 14; a guest\'s from the status that says it, the largest', [refused(owner), refused(guest), refused(unsaid), refused(grown)],
    [[0, 2], [0, 1], [1, 0], [1, 0]]);
  // a message's operations held past 64 MB of pixels go then, in their order, the rest after them (before, all together:
  // 68 bytes from a server made 3 GiB of pixels held here at once); 16 times the whole 1920 x 1080 output at most: the new surface, and 15 pictures
  const planar = pdu(1, [1, 0, 0x0a, 0, 0x20, 0, 0, 0, 0, ...le(1920, 2), ...le(1080, 2), ...le(1, 4), 0x20]);
  const held = (await worker('held', [], [frame(9, gfxMsg(reset(1920, 1080), surface(1920, 1080), ...Array(40).fill(planar), pdu(12, le(3, 4))))]))
    .filter(([m]) => m.t === 'gfx').map(([m, bytes]) => [{ ...m, ops: m.ops.filter((o) => o.op !== 'mark') }, bytes]);   // (the marks: see below)
  eq('stream worker: a message\'s pictures past 64 MB sent then, in their order', held.map(([m, bytes]) => [m.ops.filter((o) => o.op === 'px').length, bytes > 64 << 20, m.ops.at(-1).op]),
    [[9, true, 'px'], [6, false, 'end']]);

  // the worker waits for a page that falls behind: a mark every 4 million pixels, answered once the page gets to it, and no
  // more is read past 64 million not drawn yet (before, all of it went to the page: 2.7 MB of fills from a hostile server
  // held it for minutes, its memory growing); answered, it reads on, to the end, all drawn; stopped while it waits, it ends;
  // the wait is no cut of the network
  const fill = pdu(4, [1, 0, 1, 2, 3, 255, ...le(1, 2), 0, 0, 0, 0, ...le(1920, 2), ...le(1080, 2)]);
  const start = [frame(9, gfxMsg(reset(1920, 1080), surface(1920, 1080)))], fills = (n = 60) => Array.from({ length: n }, () => frame(9, gfxMsg(...Array(8).fill(fill))));
  const flood = async (tag, page, parts = [...start, ...fills()]) => {
    const posted = [];
    globalThis.postMessage = (m) => { posted.push(m); page?.(m); };
    await import(`../public/assets/stream-worker.js?${tag}`);
    globalThis.fetch = async (u, o) => ({ ok: true, body: { getReader: () => ({ read: () => new Promise((res, rej) => {
      if (o.signal.aborted) return rej(new Error('aborted'));
      return res(parts.length ? { value: parts.shift(), done: false } : { done: true });
    }) }) } });
    const done = globalThis.onmessage({ data: { url: 'https://gateway.test/rdp.php?a=stream', headers: {}, body: '' } });
    const wait = (ms) => Promise.race([done.then(() => 'ended'), new Promise((r) => setTimeout(() => r('waiting'), ms))]);
    const count = () => posted.filter((m) => m.t === 'gfx').flatMap((m) => m.ops).filter((o) => o.op === 'fill').length;
    return { posted, wait, count, left: () => parts.length };
  };
  const deaf = await flood('deaf');
  const stuck = [await deaf.wait(300), deaf.count()];
  globalThis.onmessage({ data: { cmd: 'stop' } });
  stuck.push(await deaf.wait(300));
  const near = await flood('near', marks);
  const read = [await near.wait(3000), near.count()];
  eq('stream worker: a page that does not draw what it was given holds the reading, stopped or not; one that does, nothing lost', [stuck, read],
    [['waiting', 32, 'ended'], ['ended', 480]]);
  // the decoders started anew again and again (frame 14: a hostile computer that sends its client elsewhere all the time),
  // or a new size of the desktop, 64 million pixels to clear: what the page has not drawn yet counts all the same (before,
  // each reset let 64 million more of pixels in, and a new size was nothing)
  const again = await flood('again', null, Array.from({ length: 20 }, () => [...start, ...fills(1), frame(14, [])]).flat());
  const resets = [await again.wait(300), again.count()];
  globalThis.onmessage({ data: { cmd: 'stop' } });
  await again.wait(300);
  const sizes = await flood('sizes', null, Array.from({ length: 50 }, () => frame(2, [...le(8192, 2), ...le(8192, 2), 16, 0])));
  const cleared = [await sizes.wait(300), sizes.posted.filter((m) => m.type === 2).length];
  globalThis.onmessage({ data: { cmd: 'stop' } });
  await sizes.wait(300);
  eq('stream worker: the decoders started anew, or the desktop\'s size changed, count in what the page has to draw', [resets, cleared], [['waiting', 32], ['waiting', 1]]);
  // the graphics pipeline's output changed once in each message (27 bytes), and RemoteApp's windows put together at each end
  // of frame, for one pixel drawn (before, 8,188 desktops of 8192 x 8192 before the page answered, and 3,713 of the others)
  const mapWin = (id, w, h) => pdu(0x15, [...le(id, 2), ...le(70 + id, 4), 0, 0, 0, 0, ...le(w, 4), ...le(h, 4)]), dot = pdu(4, [1, 0, 1, 2, 3, 255, 1, 0, 0, 0, 0, 0, 1, 0, 1, 0]);
  const once = async (tag, parts, op) => {
    const w = await flood(tag, null, parts), said = [await w.wait(300), w.posted.filter((m) => m.t === 'gfx').flatMap((m) => m.ops).filter((o) => o.op === op).length];
    globalThis.onmessage({ data: { cmd: 'stop' } });
    await w.wait(300);
    return said;
  };
  const outputs = await once('outputs', Array.from({ length: 200 }, (_, i) => frame(9, gfxMsg(reset(8192, 8192 - i % 2)))), 'reset');
  const wins = await once('wins', [...start, frame(9, gfxMsg(mapWin(1, 1920, 1080))), ...Array.from({ length: 500 }, (_, i) => frame(9, gfxMsg(dot, pdu(12, le(i, 4)))))], 'end');
  eq('stream worker: the first change of output of each message, and RemoteApp\'s windows put together, count in what the page has to draw', [outputs, wins], [['waiting', 1], ['waiting', 16]]);
  // the server's sound counts by what it takes the page to decode and play: of 200 pieces of 64 KB, 2 MB given to a page
  // that does not get to them (before, all 200: a hostile server's waited in its memory)
  const noise = await flood('noise', null, Array.from({ length: 200 }, () => frame(7, new Uint8Array(65535).fill(87))));
  const loud = [await noise.wait(300), noise.posted.filter((m) => m.type === 7).length];
  globalThis.onmessage({ data: { cmd: 'stop' } });
  await noise.wait(300);
  eq('stream worker: the sound counts in what the page has to do', loud, ['waiting', 32]);
  // a page held by a window of the browser's (its print dialog) answers nothing: the stream read on 5 s later, kept as it
  // came, 576 MB at most, and drawn once the page is back, nothing lost. Before, it was not read until then, and the web
  // server ended it, and the session, in about a minute
  const setTimeout0 = globalThis.setTimeout;
  globalThis.setTimeout = (f, ms, ...a) => setTimeout0(f, ms === 5000 ? 150 : ms, ...a);
  const held5 = await flood('held5');
  const dialog = [await held5.wait(100), held5.left() > 0, await held5.wait(300), held5.left(), held5.count()];
  globalThis.onmessage({ data: { cmd: 'mark', at: Infinity } });
  dialog.push(await held5.wait(1000), held5.count());
  // (and with the page stopped then: nothing more of what was kept drawn, but the session's state, why it ended; before, all
  // of it at once)
  const told = frame(3, [...Buffer.from('{"end":"why"}')]), left5 = await flood('left5', null, [...start, ...fills(), told]);
  await left5.wait(400);
  globalThis.onmessage({ data: { cmd: 'stop' } });
  const off = [await left5.wait(1000), left5.left(), left5.count(), left5.posted.filter((m) => m.type === 3).length];
  // (with 64 MB kept, the worker asks the server not to draw, as over the WebSocket service: a request with the session's
  // token; here the first one is lost and the second takes longer than reading it all: the page told only then. Before, at
  // once: its own request to draw got there first, and the screen stood still)
  let late = null;
  const asks = [], tell = (url, o) => (asks.push([url, o.headers['X-MuDesk-Token'], [...o.body].join()].join('|')), asks.length === 1 ? Promise.reject(new Error('lost')) : new Promise((r) => { late = r; }));
  const quiet = await flood('quiet', null, [...start, ...fills(5), ...Array(5).fill(frame(6, new Uint8Array(16 << 20)))]), stream = globalThis.fetch;
  globalThis.fetch = (u, o) => (/a=send/.test(u) ? tell(u, o) : stream(u, o));
  globalThis.onmessage({ data: { cmd: 'token', token: 'tk', url: 'https://gateway.test/rdp.php?a=send&sid=s1' } });
  await quiet.wait(400);
  const before = asks.length;
  globalThis.onmessage({ data: { cmd: 'mark', at: Infinity } });
  const caught = () => quiet.posted.filter((m) => m.t === 'caught').length;
  await quiet.wait(1000);
  const early = [quiet.left(), caught()];
  late?.({ ok: true, status: 204 });
  await new Promise((r) => setTimeout(r, 50));
  eq('stream worker: with 64 MB of the stream waiting over HTTP too, the server asked not to draw; all read, the page told, once the last of those requests is over', [before, ...new Set(asks), ...early, caught()],
    [2, 'https://gateway.test/rdp.php?a=send&sid=s1|tk|255,255,255,255,3,0', 0, 0, 1]);
  // (while the gateway records the session, 512 MB before it is asked, and read on up to 576; before, its recording stood still)
  const policy = await flood('policy', null, [...start, frame(3, [...Buffer.from('{"recording":true,"record_by":"policy"}')]), ...fills(5), ...Array(40).fill(frame(6, new Uint8Array(16 << 20)))]), stream2 = globalThis.fetch;
  const asked = [];
  globalThis.fetch = (u, o) => (/a=send/.test(u) ? (asked.push(policy.left()), Promise.resolve({ ok: true })) : stream2(u, o));
  globalThis.onmessage({ data: { cmd: 'token', token: 'tk', url: 'https://gateway.test/rdp.php?a=send&sid=s1' } });
  for (let i = 0; i < 100 && policy.left() !== 4; i++) await policy.wait(100);
  const recorded = [await policy.wait(300), policy.left(), asked.join()];
  globalThis.onmessage({ data: { cmd: 'stop' } });
  await policy.wait(1000);
  eq('stream worker: with the gateway recording, the server asked not to draw with 512 MB waiting over HTTP too, and 576 kept at most', recorded, ['waiting', 4, '8,7,6,5,4']);
  // (more than that; back for a moment, still far behind, and held again; and another dialog once the page got to what it
  // had: read on again up to as much, what they take to look at counted too)
  const lots = Array(48).fill(frame(6, new Uint8Array(16 << 20))), full = await flood('full', null, [...start, ...fills(5), ...lots, ...fills(6), ...lots]);
  const until = async (left) => { for (let i = 0; i < 100 && full.left() !== left; i++) await full.wait(100); return [await full.wait(300), full.left()]; };
  dialog.push(...await until(66));
  globalThis.onmessage({ data: { cmd: 'mark', at: 1 } });
  await full.wait(400);
  globalThis.onmessage({ data: { cmd: 'mark', at: full.posted.flatMap((m) => m.ops || []).findLast((o) => o.op === 'mark').at } });
  dialog.push(...await until(46));
  globalThis.onmessage({ data: { cmd: 'stop' } });
  await full.wait(300);
  globalThis.setTimeout = setTimeout0;
  eq('stream worker: stopped with the stream read ahead: of what was kept, only the session\'s state', off, ['ended', 0, 32, 1]);
  eq('stream worker: a page held by a dialog of the browser: the stream read on, 576 MB of it at most, nothing lost once it is back', dialog,
    ['waiting', true, 'waiting', 0, 32, 'ended', 480, 'waiting', 66, 'waiting', 46]);
  globalThis.fetch = fetch0;
}
process.exit(fail ? 1 : 0);
