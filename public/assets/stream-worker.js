// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// Web Worker: reads the session stream and decodes bitmaps off the main thread, so input stays responsive.
'use strict';

import { AREA_MAX, bitmapUpdate, gatewayRecords, LANE_ROOM, paletteUpdate, soundCost } from './gfx.js';
import { OrderParser } from './orders.js';
import { GfxPipeline, OP_PX } from './rdpgfx.js';
import { CompressedStream } from './bulk.js';

const MAX_FRAME = 1 << 27;                               // 128 MB: twice the largest channel message
const u32 = (b, p) => (b[p] | (b[p + 1] << 8) | (b[p + 2] << 16) | (b[p + 3] << 24)) >>> 0;   // (little-endian, unsigned)
const palette = new Uint32Array(256);
let orders = new OrderParser();
let ctrl = null, bpp = 16, diag = 0, received = 0, rate = 0;
// the most pixels of a bitmap (update or cached): the desktop (sent before any update) rounded up to whole 64 x 64 tiles
let maxBitmap = 0;
let bulk = new CompressedStream();
// a live session's stream watched (the page's 'watch', once connected): nothing for `ms` (the gateway's keep-alive comes every
// 2 s) and it is taken as cut off by the network, `stalled` the time of the last thing that came. Only once two keep-alives
// came in time (armed): a proxy that holds them back is no cut. A look that comes late (the worker busy, the computer asleep)
// waits for the next one. The connection made again inside the session (a guest joining, a broker's late redirection: frame
// 14) not watched until it draws again (held): its sign-in can be silent for seconds (a slow KDC, a computer slow to answer),
// and taken for a cut, the page connected again and ended the very process doing it, at every guest
const watch = { ms: 0, timer: 0, data: 0, ping: 0, armed: false, held: false, look: 0, stalled: 0 };
const PING_GAP = 3500;                                   // ms between two keep-alives that came in time, at most
function look() {
  const now = Date.now(), late = now - watch.look > 1500;
  watch.look = now;
  if (flow.wake || late || !watch.armed || now - watch.data < watch.ms || watch.stalled) return;
  watch.stalled = watch.data;
  ctrl?.abort();
  ws?.close();
}
/**
 * What is to be drawn goes to the page several at a time, in their order: in a message {t, [key]: them} when `most` of them
 * wait, or `room` bytes of theirs, or at send(). add(x, transfer) gives how many wait.
 */
function batch(t, key, most, room) {
  let list = [], move = [], bytes = 0;
  const send = () => {
    if (list.length) postMessage(timed({ t, [key]: list }), move);
    list = [];
    move = [];
    bytes = 0;
  };
  return {
    send,
    add(x, transfer = []) {
      for (const b of transfer) { move.push(b); bytes += b.byteLength || 0; }   // (a video frame: none of its own here)
      if (list.push(x) >= most || bytes >= room) send();
      return list.length;
    },
  };
}
// the graphics pipeline's operations of one channel message go to the page in one message (a message each: 450 small ones
// took 7.6 ms of the two threads, one 0.8 ms); those made later (a video picture decoded, the watchdog) in one of their own,
// at the end of the task that made them. The page draws a message's operations together (GfxSurfaces.applyAll)
// A message's operations held past 64 MB of pixels go then, in their order, and the rest after them: before, all of one
// message went together (68 bytes from the server made 3 GiB of pixels, held here at once)
const gfxOps = batch('gfx', 'ops', Infinity, 64 << 20);
let gfxHeld = false;
const gfxOut = (op, transfer) => { if (gfxOps.add(op, transfer) === 1 && !gfxHeld) queueMicrotask(gfxOps.send); };
let gfx = new GfxPipeline(gfxOut);
// what went to the page and it has not drawn yet, in pixels, or in what takes it as long (some 1 ns each): a mark goes every
// FLOW_MARK, answered once the page gets to it, and past FLOW_MAX in all nothing more is read until it does (the server waits,
// as for any reader). Before, all of it waited in the page's memory: 2.7 MB of a hostile server's fills held the page for
// minutes, and a page slower than its server fell further and further behind. Counted from the start, and a mark says up to
// where: a reset of the decoders loses the marks they held, never what the page has yet to draw (each one let 64 million more)
const FLOW_MAX = 1 << 26, FLOW_MARK = 1 << 22;
const GLYPH_PX = 2048;                                   // each glyph of a text (an order, or a piece of a graphics message: OP_PX)
const flow = { given: 0, marked: 0, drawn: 0, wake: null };
// the bitmaps of an update go to the page together, up to 64 in a message: a message for each one was half of the page's
// time on them (a console listing in 16 bits: 24,388 messages took the page's thread 371 ms; 385, 210 ms); and about a mark
// of pixels at most (64 bitmaps of a whole 1080p desktop, from a few hundred bytes, held 506 MB here). An update's orders
// too, up to 256 (a console's screenful of text, 335 orders: 57 ms a message each, 45 ms together)
const rects = batch('rects', 'rects', 64, 4 * FLOW_MARK), cmds = batch('ops', 'cmds', 256, 4 * FLOW_MARK);
function given(px) {
  flow.given += px;
  if (flow.given - flow.marked >= FLOW_MARK) mark();
}
function mark() { gfx.mark(flow.marked = flow.given); }
function drawn(upTo) {                                   // (the page got to that mark)
  flow.drawn = Math.max(flow.drawn, upTo);
  flow.wake?.();
}
const behind = () => flow.given - flow.drawn > FLOW_MAX;
// A page that answers nothing for STUCK ms is not slow but held, by a window of the browser's (its print dialog): the stream
// is read on then, what comes waiting as it came (see unread). Before, nothing was read until the dialog closed, and the
// web server ends an answer nobody takes in about a minute, the session with it
const STUCK = 5000;
async function room(reader) {
  while (behind() && !ctrl.signal.aborted) {
    const held = setTimeout(() => reader.ahead?.(true), STUCK);
    await new Promise((r) => { flow.wake = r; });
    clearTimeout(held);
    reader.ahead?.(false);
  }
  flow.wake = null;
  watch.data = Date.now();                               // (what came meanwhile was not looked at: no cut)
}

/**
 * A recording played back (rdp.php?a=replay): frames with their time, [u32 ms][u8 type][u32 length][payload], given at the
 * pace they were recorded (times speed). What comes before `from` is decoded at once (a jump forward), without its sound.
 * The page pauses, plays and changes the speed; the position is told four times a second.
 * Made into a video (exp): as fast as it goes, the page told to take a picture ('cap', its time) before a frame that comes
 * at least STEP after the last one, if something was drawn since: once every decoded picture is drawn there, the page
 * answering ('ack') when it took it. Each frame goes with its time (the sound is placed by it).
 */
const STEP = 1000 / 15;                                  // the video's pictures: 15 a second at most
const play = { on: false, from: 0, speed: 1, paused: false, at: 0, ms: 0, told: 0, whole: false, exp: false, cur: 0,
  dirty: false, drawn: 0, cap: -1, ack: null };
/** A message for the page, with its time in the recording played: what it draws is measured by it (RdpSession#second). */
const timed = (m) => (play.on ? { ...m, ms: play.cur } : m);
const clock = () => (play.paused || !play.at ? play.ms : play.ms + (performance.now() - play.at) * play.speed);
/** A picture taken by the page: at the time of the last thing drawn, STEP after the one before at least (the first at 0). */
async function capture(ms) {
  await gfx.idle();                                      // the video frames being decoded, drawn there first
  if (ctrl?.signal.aborted) throw new Error('stopped');   // (stopped while waiting for them)
  const at = play.cap < 0 ? 0 : Math.max(play.drawn, play.cap + STEP);
  if (at > ms) return;
  Object.assign(play, { cap: at, dirty: false });
  postMessage({ t: 'cap', ms: at });
  await new Promise((r) => { play.ack = r; });
  if (ctrl?.signal.aborted) throw new Error('stopped');   // (the page stopped it meanwhile)
  if (performance.now() - play.told >= 250) { play.told = performance.now(); postMessage({ t: 'pos', ms: at }); }
}
async function pace(ms) {
  if (play.exp) {
    if (play.dirty && (play.cap < 0 || ms >= play.cap + STEP)) await capture(ms);
    return;
  }
  if (ms < play.from) return;
  if (!play.at && !play.paused) play.at = performance.now();   // the clock starts where asked (play.ms: from, or where it was paused)
  for (;;) {
    if (ctrl?.signal.aborted) throw new Error('stopped');   // the page left: no more waiting
    const now = clock();
    if (performance.now() - play.told >= 250) { play.told = performance.now(); postMessage({ t: 'pos', ms: Math.min(now, ms) }); }
    if (!play.paused && now >= ms) return;
    await new Promise((r) => setTimeout(r, play.paused ? 100 : Math.max(1, Math.min(100, (ms - now) / play.speed))));
  }
}
function playCmd({ cmd, v }) {
  if (cmd === 'ack') { const r = play.ack; play.ack = null; r?.(); return; }
  const now = clock();
  if (cmd === 'pause') Object.assign(play, { ms: now, paused: true });
  else if (cmd === 'play') Object.assign(play, { ms: now, at: performance.now(), paused: false });
  else if (cmd === 'speed') Object.assign(play, { ms: now, at: play.paused ? 0 : performance.now(), speed: v });
}

/** The gateway connected again (a guest joined a shared session): every decoder starts anew, as on a new connection. */
function reset() {
  gfx.dispose();                                         // (AVC444's decoders too: their late pictures went to the new one)
  // (the desktop the page asked for, too: before, lost here, the surfaces were measured against the output the server
  // declares alone once the connection was made again, a late redirection's or a guest's: four of 8192 x 8192 passed)
  const { stats, software, asked } = gfx;
  gfx = new GfxPipeline(gfxOut);
  Object.assign(gfx, { stats, software, asked });
  mark();                                                // (one for all that went to the page: the old one's marks went with it)
  orders = new OrderParser();
  bulk = new CompressedStream();
  palette.fill(0);
}

/** Diagnostic mode: graphics pipeline counts every 10 s (the gateway only sees the compressed channel). */
function diagTick() {
  if (gfx.stats && Object.keys(gfx.stats).length) postMessage({ t: 'diag', d: { gfx: gfx.stats } });
  gfx.stats = {};
}

function frame(type, d) {
  given(type === 7 || type === 32 ? 32 * soundCost(d.length) : OP_PX + (d.length >> 2));   // (sound: some 32 ns a byte)
  if (type === 6 && !play.on && !watch.held) {           // a keep-alive: in time after the one before, the stream is watched
    const now = Date.now();
    if (watch.ping && now - watch.ping <= PING_GAP) watch.armed = true;
    watch.ping = now;
  }
  // a guest's or a recording's stream: the desktop its owner asked for, when the gateway says it (a status's "area": the
  // largest said), the surfaces measured against it (see GfxPipeline#room); an owner's page says its own (cmd 'size')
  if (type === 3) {
    try { const a = +JSON.parse(new TextDecoder().decode(d)).area; if (a > 0) gfx.asked = Math.max(gfx.asked, a); } catch { /* (the page reads it) */ }
  }
  if (type === 14) {                                     // (and told to the page, below)
    reset();
    Object.assign(watch, { armed: false, held: true, ping: 0 });   // (watched again once it draws: see watch)
  }
  if (watch.held && (type === 1 || type === 9 || type === 10 || type === 11)) watch.held = false;
  if (type === 10) {                                     // bulk compression: decompress and reassemble
    const u = bulk.update(d);
    if (u) frame(1, u);
    return;
  }
  if (type === 11) { const u = bulk.slow(d); if (u) frame(1, u); return; }
  if (type === 1 && d[0] === 1) {
    try {
      bitmapUpdate(d.subarray(1), palette, (x, y, w, h, px, cw, ch) => {
        given(px.length + OP_PX);
        rects.add({ x, y, w, h, cw, ch, px }, [px.buffer]);
      }, maxBitmap);
    } catch (e) {
      rects.send();
      postMessage({ t: 'log', msg: 'bitmap: ' + e.message });
    }
    rects.send();
  } else if (type === 1 && d[0] === 0) {
    const ok = orders.parse(d.subarray(1), bpp, (cmd) => {
      given(OP_PX + (cmd.px?.length ?? 0) + (cmd.glyphs?.length ?? 0) / 3 * GLYPH_PX);
      cmds.add(cmd, cmd.px ? [cmd.px.buffer] : undefined);
    }, palette, maxBitmap);
    cmds.send();
    if (!ok) postMessage({ t: 'log', msg: 'unsupported drawing order' });
  } else if (type === 9) {
    gfxHeld = true;
    try {
      gfx.onData(d);
    } catch (e) {
      gfxOps.send();
      postMessage({ t: 'log', msg: 'gfx: ' + e.message });
    } finally {
      given(gfx.cost);
      gfxHeld = false;
      gfxOps.send();
    }
  } else if (type === 1 && d[0] === 2) {
    paletteUpdate(d.subarray(1), palette);
  } else if (type !== 0 && type !== 6) {
    if (type === 2) {                                    // a Demand Active (also a reactivation): the orders' history starts anew
      const w = d[0] | (d[1] << 8), h = d[2] | (d[3] << 8);
      bpp = d[4];
      given(w * h);                                      // (the page clears a desktop of that size)
      maxBitmap = Math.min(AREA_MAX, ((w + 63) & ~63) * ((h + 63) & ~63));   // (desktops past that are refused)
      orders.resetState();
    }
    // a recording: its sound left out while what comes before `from` is decoded at once (its formats kept); with its time
    if (play.on && !play.exp && play.cur < play.from && ((type === 7 && d[0] !== 70) || type === 32)) return;
    const pal = type === 1 && (d[0] === 11 || d[0] === 12) && (d[1] === 4 || d[1] === 8) ? palette.slice() : undefined;   // (a pointer in it)
    postMessage(timed({ t: 'frame', type, d, pal }), [d.buffer]);
  }
}

// what waits to be a whole frame: BUFFER bytes, and as many as it takes while more comes together, let go of once SPARE ms
// went by without that (before, kept until the session ended: 2 MB after a whole desktop drawn)
const BUFFER = 1 << 16, SPARE = 10000;
async function read(reader) {
  let buf = new Uint8Array(BUFFER), len = 0, last = 0, full = 0;
  const hs = play.on ? 9 : 5;                            // a recording's frames have their time first
  for (;;) {
    const { value, done } = await reader.read();
    if (done) {
      if (play.on && (!play.whole || len > 0)) throw new Error('recording damaged');   // not read to its end (the gateway's "end")
      if (play.exp && play.dirty) await capture(Infinity);   // the last picture
      if (play.on) postMessage({ t: 'pos', ms: last, done: true });
      return;
    }
    received += value.length;
    watch.data = Date.now();
    const need = len + value.length;
    if (need > BUFFER) full = watch.data;
    if (need > buf.length || (buf.length > BUFFER && watch.data - full > SPARE)) {
      const nb = new Uint8Array(need > buf.length ? Math.max(buf.length * 2, need) : BUFFER);
      nb.set(buf.subarray(0, len));
      buf = nb;
    }
    buf.set(value, len);
    len += value.length;
    let p = 0;
    while (len - p >= hs) {
      // unsigned (a length read as -5 never moved on: the worker spun for ever) and within the largest frame the gateway
      // sends (a channel message of 64 MB at most): anything else is a broken stream, never a reason to grow the buffer
      const q = p + hs - 5;                              // (the type and the length)
      const n = u32(buf, q + 1);
      if (n > MAX_FRAME) throw new Error('stream: frame length ' + n);
      if (len - p < hs + n) break;
      if (play.on && buf[q] !== 0) {                     // (the gateway's "end" has no time of its own)
        last = u32(buf, p);
        await pace(last);
        play.cur = last;
        if (![3, 6, 7, 13, 32].includes(buf[q])) Object.assign(play, { dirty: true, drawn: last });   // (not the state, a ping or sound)
      }
      if (play.on && buf[q] === 0 && n === 3 && buf[q + 5] === 101) play.whole = true;   // "end": all of it was read
      if (behind()) await room(reader);
      // (stopped: of what is left, only the session's state, why it ended among it. Before, all that was kept while a dialog
      // held the page was decoded and given to it at once, all of it as it came)
      if (!ctrl.signal.aborted || buf[q] === 3) frame(buf[q], buf.slice(q + 5, q + 5 + n));
      p += hs + n;
    }
    if (p) {                                             // a frame still arriving stays where it is
      buf.copyWithin(0, p, len);
      len -= p;
    }
  }
}

/**
 * The WebSocket service (tools/ws-server.php), when the page found it: opened with the session's request ({csrf, body}),
 * or null when it does not open within 2 s (then HTTP, as always).
 */
function openWs(url, csrf, body) {
  return new Promise((resolve) => {
    let s;
    const fail = () => { clearTimeout(timer); try { s?.close(); } catch { /* (already closed) */ } resolve(null); };
    const timer = setTimeout(fail, 2000);
    try { s = new WebSocket(url); } catch { fail(); return; }
    s.binaryType = 'arraybuffer';
    s.onerror = fail;
    s.onclose = fail;
    s.onopen = () => { clearTimeout(timer); s.onerror = s.onclose = null; s.send(JSON.stringify({ csrf, body: JSON.parse(body) })); resolve(s); };
  });
}

// With HOLD bytes of the stream waiting to be read (the page held by a window of the browser's, or slower than its server) the
// server is asked not to draw, as while no window of the session is seen: by the worker itself, since a page held says
// nothing, out of order, and again with each HOLD_MORE more. Once all of it is read the page is told, and asks for the screen
// as it is now. While the gateway records the session, whose recording would stand still, or a guest watches, for whom the
// server draws all the same, with HOLD_FAR. Past HOLD_CUT, no more is taken (see wsReader and httpReader): far from the
// first limit, since sound and files go on without the drawing. say: where a message goes, {url, token} (only the session's
// own page has it); quiet: asked, and not all read since; asked: over HTTP, all those requests answered or failed
const HOLD = 64 << 20, HOLD_FAR = 512 << 20, HOLD_MORE = 16 << 20, HOLD_CUT = HOLD_FAR + (64 << 20);
const hold = { next: 0, recorded: false, watched: false, quiet: false, say: null, asked: null };
/** Where the server is asked, with `held` waiting: past the limit already, asked now. */
function limits(held = 0) {
  hold.next = Math.max(hold.recorded || hold.watched ? HOLD_FAR : HOLD, held);
}
function noDrawing() {
  const body = Uint8Array.of(255, 255, 255, 255, 3, 0);  // (Sessions::OUT_OF_BAND; the message: not seen)
  hold.quiet = true;
  if (ws) send({ body });
  else hold.asked = Promise.all([hold.asked, fetch(hold.say.url, { method: 'POST', body, cache: 'no-store', headers: { 'X-MuDesk-Token': hold.say.token } }).catch(() => {})]);
}
/**
 * All of it read: the page told, once the gateway has all it was asked here (through the service, in order as they are sent;
 * 10 s for one never answered), unless that much waits again. Before, at once: a request that took longer than reading it
 * all got there after the page's, and the screen stood still until its window was hidden and shown again.
 */
async function caughtUp() {
  hold.quiet = false;
  await Promise.race([hold.asked, new Promise((r) => setTimeout(r, 10000))]);
  if (!hold.quiet) postMessage({ t: 'caught' });
}

/** Reads the frames in the stream's bytes as they come, in whatever pieces, and gives each state of the gateway's (3) to say(). */
function states(say) {
  const head = new Uint8Array(5), utf8 = new TextDecoder();
  let n = 0, left = 0, text = null;                      // of the frame under way: its head's bytes, those left of the rest
  return (b) => {
    for (let p = 0; p < b.length;) {
      if (n < 5) {
        head[n++] = b[p++];
        if (n < 5) continue;
        left = u32(head, 1);
        text = head[0] === 3 ? '' : null;
      }
      const k = Math.min(left, b.length - p);
      if (text !== null) text += utf8.decode(b.subarray(p, p + k), { stream: true });
      p += k;
      left -= k;
      if (left) return;
      n = 0;
      if (text !== null) { try { say(JSON.parse(text)); } catch { /* (the page says it, once it gets there) */ } }
    }
  };
}

/**
 * What came of the stream and waits to be read ({value, done} or {error}), as a stream reader; `held`: what it takes, its
 * bytes and what each piece takes besides (measured: before, a server's pieces of 20 bytes took 25 times what was counted).
 * What the gateway says of the session is looked at as it comes, not once what waits before it is read: the limits are
 * those of the moment.
 */
const PIECE = 512;
function unread() {
  let chunks = [], at = 0, waiting = null;               // (from `at` on: shift() moved all the others, 0.6 ms each with 200,000)
  const out = (x) => { if (x.error) throw x.error; return x; };
  const cost = (x) => (x.value ? x.value.length + PIECE : 0);
  const state = states((s) => {
    const { recorded, watched } = hold;
    if ('recording' in s) hold.recorded = gatewayRecords(s, recorded);
    if ('viewers' in s || 'watch' in s) hold.watched = !!(s.viewers || s.watch);   // (the owner's page; a guest's own)
    if (recorded !== hold.recorded || watched !== hold.watched) limits(r.held);
  });
  const r = {
    held: 0,
    give(x) {
      if (!waiting) { r.held += cost(x); chunks.push(x); }
      if (x.value && !play.on) state(x.value);
      if (waiting) { waiting(x); waiting = null; return; }
      if (r.held >= hold.next && hold.say) { hold.next = r.held + HOLD_MORE; noDrawing(); }
    },
    async read() {
      if (at === chunks.length) return out(await new Promise((go) => { waiting = go; }));
      const x = chunks[at];
      chunks[at++] = null;
      if (at * 2 >= chunks.length) { chunks = chunks.slice(at); at = 0; }
      r.held -= cost(x);
      if (!r.held) {
        limits();
        if (hold.quiet) caughtUp();
      }
      return out(x);
    },
    clear() { chunks.length = at = r.held = 0; hold.quiet = false; limits(); },
  };
  return r;
}

/**
 * The answer's stream, read when read() asks, and on by itself while ahead(true), until HOLD_CUT waits. What came so is read
 * first, and meanwhile a byte is taken for each four read (spare, by what they take: see unread): what waits only gets less,
 * and the web server never has an answer nobody takes, which it ends (PHP's own in 10 s, others in about a minute). Before,
 * nothing was taken until all of it was drawn: 470 MB took 50 s, and the session was cut.
 */
function httpReader(body) {
  const r = unread();
  let on = false, asked = null, going = null, spare = 0;
  const next = () => (asked ??= body.read().catch((error) => ({ error, done: true })).then((x) => {
    const held = r.held;
    asked = null;
    r.give(x);
    spare -= x.done ? Infinity : r.held - held;
    return x;
  }));
  return {
    read() {
      const held = r.held;
      if (!held) { spare = 0; next(); return r.read(); }
      const x = r.read();
      spare += (held - r.held) / 4;
      if (spare > 0 && r.held) next();
      return x;
    },
    ahead(yes) {
      on = yes;
      if (on) going ??= (async () => { while (on && r.held <= HOLD_CUT && !(await next()).done); })().then(() => { going = null; spare = 0; });
    },
  };
}

/**
 * The service's messages as a stream reader, for read(): binary ones are the frames, as over HTTP; a text one, the session
 * refused before its first frame (its answer, as HTTP would have given it: refusal), ends it. got: whether a frame came.
 */
function wsReader(s) {
  const r = Object.assign(unread(), { refusal: null, got: false }), give = (x) => r.give(x);
  s.onmessage = (e) => {
    if (typeof e.data === 'string') { try { r.refusal = JSON.parse(e.data); } catch { r.refusal = {}; } give({ done: true }); return; }
    r.got = true;
    give({ value: new Uint8Array(e.data), done: false });
    // a WebSocket cannot be told to wait: more than HOLD_CUT not read yet (the page far behind, see FLOW_MAX, and a server
    // that goes on, see HOLD), and it is closed, as a network cut (connected again, the screen as it is now). Before, it all
    // stayed here, without end
    if (r.held > HOLD_CUT) {
      postMessage({ t: 'log', msg: `stream: ${HOLD_CUT >> 20} MB waiting to be drawn` });
      r.clear();
      s.close();
      give({ done: true });
    }
  };
  s.onclose = s.onerror = () => give({ done: true });
  return r;
}

// what the page sends through the service. A message of its out-of-order lane is out until it leaves the socket, but for the
// last LANE_ROOM bytes: then the page is told (`laneOut`), and gives the next one (two out at most, see #lanePump)
const LANE_LOOK = 5;                                     // (a small one, or a fast network: at once; else looked at every 5 ms)
const lane = { sent: 0, ends: [], timer: 0 };
function send({ body, lane: own }) {
  const open = ws?.readyState === 1;
  if (open) { ws.send(body); lane.sent += body.length; }
  if (own) { lane.ends.push(lane.sent); laneLook(); }
}
function laneLook() {
  const open = ws?.readyState === 1, gone = open ? lane.sent - ws.bufferedAmount + LANE_ROOM : Infinity;
  while (lane.ends.length && lane.ends[0] <= gone) { lane.ends.shift(); postMessage({ t: 'laneOut', ok: open }); }
  clearTimeout(lane.timer);
  if (lane.ends.length) lane.timer = setTimeout(laneLook, LANE_LOOK);
}

let ws = null;                                           // the session's WebSocket, when it came through the service

onmessage = async ({ data }) => {
  if (data.cmd === 'mark') { drawn(data.at); return; }
  if (data.cmd === 'stop') { ctrl?.abort(); ws?.close(); play.ack?.(); flow.wake?.(); for (const r of gfx.idlers.splice(0)) r(); clearInterval(diag); clearInterval(rate); clearInterval(watch.timer); return; }
  if (data.cmd === 'watch') { watch.ms = data.ms; watch.look = Date.now(); watch.timer ||= setInterval(look, 500); return; }
  if (data.cmd === 'send') { send(data); return; }       // (input, through the service)
  if (data.cmd === 'token') { hold.say = data; if (ws?.readyState === 1) ws.send(JSON.stringify({ token: data.token })); return; }
  if (data.cmd === 'diag') { gfx.stats = {}; diag ||= setInterval(diagTick, 10000); return; }
  if (data.cmd === 'soft') { gfx.soft(); return; }
  if (data.cmd === 'size') { gfx.asked = Math.max(gfx.asked, +data.area || 0); return; }   // (the desktop the page asks for: see GfxPipeline#room)
  if (data.cmd) { playCmd(data); return; }
  Object.assign(play, { on: !!data.timed, from: data.from || 0, speed: data.speed || 1, paused: false, at: 0, ms: data.from || 0, told: 0, whole: false,
    exp: !!data.exp, cur: 0, dirty: false, drawn: 0, cap: -1, ack: null });
  if (play.exp || data.soft) await gfx.soft();          // (a video made: each picture out at once; soft: see RdpSession's #badDecoder)
  ctrl = new AbortController();
  Object.assign(watch, { ms: 0, data: Date.now(), ping: 0, armed: false, stalled: 0 });
  Object.assign(hold, { recorded: false, watched: false, quiet: false, say: null, asked: null });
  limits();
  rate ||= setInterval(() => postMessage({ t: 'bytes', n: received, at: Date.now() }), 1000);   // for the quality indicator
  let err = null, end, reason;
  try {
    ws = data.ws ? await openWs(data.ws, data.headers['X-CSRF'], data.body) : null;
    if (ws && ctrl.signal.aborted) {                     // stopped while it opened (the session was not to go on)
      ws.close();
      ws = null;
      throw new Error('stopped');
    }
    let http = !ws;
    if (ws) {                                            // the WebSocket service: the same frames, the input back on it
      postMessage({ t: 'transport', ws: true });
      const reader = wsReader(ws);
      await read(reader);
      if (reader.refusal) {
        ({ error: end, reason } = reader.refusal);
        throw new Error('refused');
      }
      // closed before its first frame, with no word (the service could not start the session, say): this time over HTTP,
      // which may well work (every attempt went to the service again, the page said "network" each time)
      if (!reader.got && !ctrl.signal.aborted) {
        ws = null;
        postMessage({ t: 'transport', ws: false });
        http = true;
      }
    }
    if (http) {                                          // over HTTP, as always
      const res = await fetch(data.url, { method: 'POST', signal: ctrl.signal, cache: 'no-store', headers: data.headers, body: data.body });
      if (!res.ok || !res.body) {
        ({ error: end, reason } = await res.json().catch(() => ({})));   // the gateway's refusal: 'auth', 'csrf', 'pending'... (and why)
        throw new Error('http ' + res.status);
      }
      await read(httpReader(res.body.getReader()));
    }
  } catch (e) {
    err = String(e.message || e);
    if (err === 'recording damaged') end = 'recording_damaged';
    ctrl.abort();                                        // a broken stream: the gateway stops writing it
    ws?.close();                                         // (through the WebSocket service: the same)
  }
  clearInterval(watch.timer);
  watch.timer = 0;
  postMessage({ t: 'end', err, end, reason, stalled: watch.stalled || undefined });
};
