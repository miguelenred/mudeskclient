// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// A recording made in the page (pagerec.js) on browser doubles: what it draws, records and sends; its video read back
// and made seekable (webm.js). Run with: node tests/pagerec_unit.mjs
'use strict';

let failures = 0;
const check = (name, ok, detail = '') => {
  console.log((ok ? 'OK   ' : 'FAIL ') + name + (ok || !detail ? '' : ' ' + detail));
  if (!ok) failures++;
};
const settle = async () => { for (let i = 0; i < 20; i++) await new Promise((r) => setImmediate(r)); };
// a recording stopped: its last picture 72 ms after the one before, then the rest
const ended = async () => { await new Promise((r) => setTimeout(r, 100)); await settle(); };

// ------------------------------------------------------------ browser doubles
const drawn = [];                                        // what each canvas of the recording was given
class Ctx2d {
  constructor(canvas) { this.canvas = canvas; this.ops = []; }
  fillRect(...a) { this.ops.push(['fill', ...a]); }
  drawImage(src, ...a) { this.ops.push(['image', src.name || 'pointer', ...a.map((x) => Math.round(x))]); }
  save() {} restore() {} translate() {} scale() {} beginPath() {} moveTo() {} lineTo() {} closePath() {} fill() { this.ops.push(['arrow']); } stroke() {}
}
class Track {
  constructor(kind) { this.kind = kind; this.frames = 0; this.stopped = false; }
  requestFrame() { this.frames++; }
  stop() { this.stopped = true; }
}
class Stream {
  constructor(tracks) { this.tracks = tracks; }
  getVideoTracks() { return this.tracks.filter((t) => t.kind === 'video'); }
  getAudioTracks() { return this.tracks.filter((t) => t.kind === 'audio'); }
  getTracks() { return this.tracks; }
  addTrack(t) { this.tracks.push(t); }
}
globalThis.HTMLCanvasElement = class {
  constructor() { this.width = 300; this.height = 150; this.ctx = null; }
  getContext() { this.ctx ??= new Ctx2d(this); drawn.push(this.ctx); return this.ctx; }
  captureStream(fps) {
    this.fps = fps;
    const s = new Stream([this.track = new Track('video')]);
    if (firefoxLike) { this.track.requestFrame = undefined; s.frames = 0; s.requestFrame = () => s.frames++; }   // (Firefox: on the stream)
    return s;
  }
};
let firefoxLike = false;
globalThis.document = { createElement: () => new HTMLCanvasElement() };
const recorders = [];
let supported = (t) => t.startsWith('video/webm;codecs=vp8');
globalThis.MediaRecorder = class {
  static isTypeSupported(t) { return supported(t); }
  constructor(stream, o) { Object.assign(this, { stream, o, state: 'inactive', mimeType: o.mimeType || 'video/webm' }); recorders.push(this); }
  start(slice) { this.slice = slice; this.state = 'recording'; }
  stop() { this.state = 'inactive'; this.ondataavailable?.({ data: new Blob(['LAST']) }); this.onstop?.(); }
  requestData() { this.give('\0'); }                    // (not a WebM: nothing to wait for)
  give(text) { this.ondataavailable?.({ data: new Blob([text]) }); }
};
const contexts = [];
let ctxState = 'running';                                // what a new AudioContext is (suspended: the page not used yet)
globalThis.AudioContext = class {
  constructor() { this.state = ctxState; this.currentTime = 0; this.played = []; this.closed = false; this.silent = []; contexts.push(this); }
  resume() { return Promise.resolve(); }
  close() { this.closed = true; return Promise.resolve(); }
  createMediaStreamDestination() { return { stream: new Stream([new Track('audio')]), name: 'dest' }; }
  createConstantSource() { const ctx = this; return { offset: { value: 1 }, connect(to) { this.to = to; }, start() { ctx.silent.push([this.offset.value, this.to?.name]); }, stop() { ctx.silent.push('stopped'); }, disconnect() {} }; }
  createBuffer(ch, n, rate) { return { duration: n / rate, copyToChannel() {} }; }
  createBufferSource() { const ctx = this; return { connect(to) { this.to = to; }, start(at) { ctx.played.push([this.to?.name, +at.toFixed(3)]); }, stop() { ctx.stopped = (ctx.stopped ?? 0) + 1; }, disconnect() {} }; }
};
let timers = [];
globalThis.setInterval = (f, ms) => { timers.push({ f, ms }); return timers.length; };
globalThis.clearInterval = (id) => { if (timers[id - 1]) timers[id - 1].f = null; };
const tick = () => timers.forEach((x) => x.f?.());

const { PageRecorder, REC, REC_FIRST, REC_LAST, REC_FAILED, pickType, pageBitrate, videoSize, drawPicture, loadPageVideo, canRecordPage } = await import('../public/assets/pagerec.js');
const { el, WebmRemux } = await import('../public/assets/webm.js');

/** A session whose user sees all of its surface (see RdpSession#drawSeen), and what else it has. */
const shows = (surface, o = {}) => ({ surface, drawSeen: (out, area, to) => out.drawImage(surface, ...area, ...to), ptr: null, mouseAt: null, counts: { frames: 0 }, ...o });
/** A message the page sends: [22][u16 gen][u32 n][u8 flags](first: u16 + JSON) + bytes. */
const read = (m) => {
  const dv = new DataView(m.buffer, m.byteOffset);
  let o = 8, head = null;
  if (m[7] & REC_FIRST) { const n = dv.getUint16(8, true); head = JSON.parse(new TextDecoder().decode(m.subarray(10, 10 + n))); o = 10 + n; }
  return { type: m[0], gen: dv.getUint16(1, true), n: dv.getUint32(3, true), flags: m[7], head, bytes: new TextDecoder().decode(m.subarray(o)) };
};

{
  // started: the desktop and its pointer drawn into a canvas of its own (scaled into 3840 x 2160), a picture asked for
  // only when something changed or a second went by; the session's sound and microphone on a line of their own (also with
  // the page muted: the recording's own player); each second's piece sent in order, the first saying what it records;
  // stopped, the rest with REC_LAST and everything let go
  const surface = { name: 'desktop', width: 1280, height: 800 };
  const session = shows(surface, { ptr: { css: 'default', img: { name: 'ptr', width: 32, height: 32 }, hx: 1, hy: 2 }, mouseAt: [100, 50], counts: { frames: 5 },
    soundFormats: new Uint8Array([70, ...new TextEncoder().encode(JSON.stringify([{ tag: 1, ch: 2, rate: 44100, bits: 16, align: 4 }]))]),
    micFormatMsg: Uint8Array.of(1, 0x44, 0xac, 0, 0, 1) });
  const sent = [];
  const r = new PageRecorder({ session, gen: 7, send: (m) => sent.push(read(m)), sound: true });
  const started = r.start();
  const mr = recorders.at(-1), track = r.track, canvas = r.canvas;
  const first = [started, canvas.width, canvas.height, mr.slice, mr.mimeType, mr.o.videoBitsPerSecond, mr.o.audioBitsPerSecond, mr.stream.getTracks().map((t) => t.kind).join(), track.frames];
  const ops0 = canvas.ctx.ops.map((x) => x.join(':'));
  tick();                                                // nothing changed: no picture
  const still = track.frames;
  session.counts.frames++;                               // drawn: a picture
  tick();
  session.mouseAt = [200, 60];                           // the mouse moved: a picture
  tick();
  const pictures = track.frames;
  // the remote computer's sound and the microphone it hears, played on the recording's own line
  const ctx = contexts.at(-1);
  r.onSound(new Uint8Array([87, 0, 0, ...new Uint8Array(17640)]));
  r.micData(new Uint8Array(8820));
  const sound = ctx.played.map((x) => x.join(':'));
  mr.give('ONE');
  mr.give('TWO');
  await settle();
  const before = sent.map((s) => [s.type, s.gen, s.n, s.flags, s.bytes].join(':'));
  const head = sent[0]?.head;
  r.stop();
  await ended();
  r.onSound(new Uint8Array([87, 0, 0, ...new Uint8Array(17640)]));   // (after it stopped: not played)
  const after = sent.slice(2).map((s) => [s.n, s.flags, s.bytes].join(':'));
  const released = [track.stopped, ctx.closed, timers.every((x) => !x.f), ctx.played.length === sound.length, ctx.silent.join() === '0,dest,stopped', ctx.stopped === 2];
  check('page recording: the desktop and pointer drawn into its own canvas, a picture only when something changed; sound and microphone on its own line; pieces in order, the first saying what it records, the rest with REC_LAST; all let go',
    JSON.stringify(first) === JSON.stringify([true, 1280, 800, 1000, 'video/webm;codecs=vp8,opus', pageBitrate(1280, 800), 64000, 'video,audio', 1])
      && ops0.join() === 'fill:0:0:1280:800,image:desktop:0:0:1280:800:0:0:1280:800,image:ptr:99:48:32:32' && still === 1 && pictures === 3
      && sound.join() === 'dest:0.06,dest:0.06' && before.join() === `22:7:0:${REC_FIRST}:ONE,22:7:1:0:TWO`
      && JSON.stringify(head) === JSON.stringify({ mime: 'video/webm;codecs=vp8,opus', w: 1280, h: 800, sound: true })
      && after.join() === `2:0:LAST,3:${REC_LAST}:` && released.every(Boolean),
    JSON.stringify({ first, ops0, still, pictures, sound, before, head, after, released }));
}

{
  // the sound mixed in the session's own AudioContext when it runs (kept running once the recording ends), else in one of
  // its own, given a moment to start; with none running (the page not used yet), the picture alone: an audio track that
  // gives no data held Chrome's whole recording back
  const surface = { name: 'desktop', width: 640, height: 480 };
  const own = new AudioContext();
  const shared = shows(surface, { audio: { ctx: own } });
  const n0 = contexts.length;
  const r1 = new PageRecorder({ session: shared, gen: 1, send() {}, sound: true });
  r1.start();
  const usedShared = [contexts.length === n0, recorders.at(-1).stream.getTracks().map((t) => t.kind).join(), own.silent.join()];
  r1.dispose();
  usedShared.push(own.closed, own.silent.join());
  ctxState = 'suspended';
  const sent = [];
  const r2 = new PageRecorder({ session: shows(surface, { audio: { ctx: { state: 'suspended' } } }), gen: 2, send: (m) => sent.push(read(m)), sound: true });
  const n2 = recorders.length;
  r2.start();
  const waited = recorders.length === n2;
  await new Promise((r) => setTimeout(r, 350));
  const mr2 = recorders.at(-1);
  const alone = [waited, mr2.stream.getTracks().map((t) => t.kind).join(), mr2.mimeType, contexts.at(-1).closed, mr2.o.audioBitsPerSecond];
  mr2.give('V');
  await settle();
  alone.push(sent[0]?.head?.sound);
  r2.dispose();
  ctxState = 'running';
  // never in the microphone's: closed when the program there stopped recording, MediaRecorder gave nothing more until the
  // recording's end. In one of its own, once it runs (Firefox: a moment after it is made); stopped before, what there is
  const micCtx = new AudioContext();
  const mic = () => new PageRecorder({ session: shows(surface, { audio: null, mic: { live: { ctx: micCtx } } }), gen: 3, send: (m) => sent.push(read(m)), sound: true });
  const r3 = mic();
  r3.start();
  const ownOne = [contexts.at(-1) !== micCtx && recorders.at(-1).stream.getTracks().length === 2, contexts.at(-1).silent.join(), micCtx.silent.length];
  r3.dispose();
  ownOne.push(contexts.at(-1).closed, micCtx.closed);
  ctxState = 'suspended';
  const r4 = mic(), n4 = recorders.length;
  r4.start();
  const late = [recorders.length - n4];
  contexts.at(-1).state = 'running';
  contexts.at(-1).onstatechange?.();
  late.push(recorders.length - n4, recorders.at(-1).stream.getTracks().length);
  r4.dispose();
  const r5 = mic(), n5 = recorders.length;
  sent.length = 0;
  r5.start();
  r5.stop();
  await ended();
  late.push(recorders.length - n5, sent.map((m) => m.flags).join(), sent[0]?.head?.sound);
  const r6 = mic(), n6 = recorders.length;
  r6.start();
  r6.dispose();                                          // (the session over meanwhile: nothing starts later)
  await new Promise((r) => setTimeout(r, 350));
  late.push(recorders.length - n6);
  ctxState = 'running';
  check('page recording: never in the microphone\'s AudioContext; in its own as soon as it runs',
    JSON.stringify([ownOne, late]) === JSON.stringify([[true, '0,dest', 0, true, false], [0, 1, 2, 1, `${REC_FIRST},0,${REC_LAST}`, false, 0]]), JSON.stringify([ownOne, late]));
  check('page recording: the sound mixed in the session\'s own AudioContext when it runs (a silent source keeping it going; left running after); none running: the picture alone, said',
    JSON.stringify(usedShared) === JSON.stringify([true, 'video,audio', '0,dest', false, '0,dest,stopped'])
      && JSON.stringify(alone) === JSON.stringify([true, 'video', 'video/webm;codecs=vp8', true, undefined, false]),
    JSON.stringify({ usedShared, alone }));
}

{
  // a browser that falls behind: its video in pieces (WebM: a cluster of blocks at their times) goes only as far as `coded`.
  // With fewer than 45 pictures to encode (3 s of them), every one, as before (each piece has a single one here: those a
  // browser leaves out are not waited for); from there two a second, and from 60 one every 10 s, the sound all the same, and
  // all of them again as soon as it catches up; stopped, the screen as it ends is given and waited for, silent, and only then
  // the rest goes. One that gives nothing more is waited for 10 s
  const now0 = performance.now;
  let now = 5000;
  performance.now = () => now;
  const surface = { name: 'desktop', width: 640, height: 480 };
  const run = async (codes, seconds, stopAfter, seen = true) => {
    const session = shows(surface, { audio: { ctx: new AudioContext() },
      soundFormats: new Uint8Array([70, ...new TextEncoder().encode(JSON.stringify([{ tag: 1, ch: 1, rate: 8000, bits: 8, align: 1 }]))]) });
    const sent = [], r = new PageRecorder({ session, gen: 9, send: (m) => sent.push(read(m)), sound: true });
    r.start();
    const mr = recorders.at(-1), t0 = now, by = [];
    const given = [0];
    let coded = -1, asked = 0, most = 0, hole = 0;
    mr.requestData = () => { asked++; };
    mr.stop = () => { mr.state = 'inactive'; mr.stopped = now - t0; mr.onstop?.(); };
    const head = [...el(0x1A45DFA3, new Uint8Array(4)), 0x18, 0x53, 0x80, 0x67, 0x01, 255, 255, 255, 255, 255, 255, 255,
      ...el(0x1654AE6B, el(0xAE, [el(0xD7, Uint8Array.of(1)), el(0x83, Uint8Array.of(1))]))];
    const give = () => {                                 // what it has encoded by now, up to the last picture given
      const to = Math.min(codes(now - t0, given), r.last - r.first);
      if (to <= coded) return;
      const block = el(0xA3, Uint8Array.of(0x81, 0, 0, 0x80, 1)), cluster = el(0x1F43B675, [el(0xE7, Uint8Array.of(to >> 16, to >> 8 & 255, to & 255)), block]);
      mr.ondataavailable({ data: new Blob([new Uint8Array([...(coded < 0 ? head : []), ...cluster])]) });
      coded = to;
    };
    const step = async () => {
      now += 1000 / 15;
      if (Math.floor((now - t0) / 1000) > Math.floor((now - t0 - 1000 / 15) / 1000) || r.done) give();
      await settle();
      if (!r.done) { if (seen) session.counts.frames++; r.onSound(new Uint8Array([87, 0, 0, ...new Uint8Array(500)])); }
      const f = r.track.frames;
      contexts.at(-1).currentTime = (now - t0) / 1000;
      tick();
      by[Math.floor((now - t0) / 1000)] = (by[Math.floor((now - t0) / 1000)] ?? 0) + r.track.frames - f;
      if (r.track.frames > f) { hole = Math.max(hole, r.last - r.first - given.at(-1)); given.push(r.last - r.first); }
      if (!r.done) most = Math.max(most, given.filter((g) => g > coded).length);
    };
    for (let i = 0; i < seconds * 15; i++) await step();
    const pictures = r.track.frames, played = contexts.at(-1).played.length;
    const at = now - t0;
    r.stop();
    const silent = contexts.at(-1).stopped > 0;
    await new Promise((f) => setTimeout(f, 100));        // (its last picture: a real timer, 72 ms at most after the one before)
    const last = r.last - r.first;
    for (let i = 0; i < stopAfter * 15 && !mr.stopped; i++) await step();
    await settle();
    return { pictures, by: by.join(), most, hole: Math.round(hole), played, asked: asked > 0, silent, last: Math.round(at - last), after: mr.stopped - at, coded: coded - Math.floor(last), end: sent.at(-1).flags, extra: contexts.at(-1).played.length - played };
  };
  const well = await run((t) => t, 6, 20);
  const slow = await run((t) => (t < 6000 ? t / 10 : t), 10, 20);   // (a tenth of what it is given for 6 s, then all)
  const busy = await run((t) => t / 4, 8, 40);
  const stuck = await run((t) => Math.min(t, 1000), 34, 40);
  const back = await run((t) => (t < 20000 ? Math.min(t, 1000) : t), 16, 40);
  // Chrome: busy for 4 s, and what it has encoded comes only once another picture does; in a tab seen, and in one that is not
  // (a picture a second). Before, given none past 3 s, each waited for the other: one every 10 s to the end
  const holds = (n) => (t, given) => (t < 4000 ? -1 : t > n * 1000 ? t : given.at(-2));
  const held = await run(holds(20), 20, 20), unseen = await run(holds(30), 30, 20, false);
  const tired = await run((t, given) => given[Math.floor(t / 1000)] ?? Infinity, 240, 90);   // (one picture a second, for minutes)
  performance.now = now0;
  check('page recording: a browser that holds what it encoded until another picture comes is given one twice a second at least, or each second\'s in a tab not seen',
    held.hole <= 600 && held.pictures > 250 && held.most <= 60 && unseen.hole <= 1100 && unseen.pictures >= 29 && [held, unseen].every((x) => Math.abs(x.coded) < 67),
    JSON.stringify({ held, unseen }));
  check('page recording: at most 60 pictures wait for a browser that encodes one a second, however long, or none; one that comes back once stopped keeps its end',
    tired.most <= 60 && tired.pictures > 280 && stuck.most <= 62 && back.most <= 62 && Math.abs(back.coded) < 67 && back.after > 3900 && back.after < 5100, JSON.stringify({ tired: { ...tired, by: '' }, stuck, back }));
  check('page recording: a browser that keeps up is given every picture; one behind, fewer past 45 to encode, all the sound, and again once it catches up; stopped, its end waited for; a stuck one, 10 s',
    well.pictures === 91 && well.after < 200
      && slow.pictures > 95 && slow.pictures < 125 && slow.by.split(',')[7] >= 14 && busy.pictures < 100 && busy.after > 1000
      && [well, slow, busy].every((x) => Math.abs(x.coded) < 67) && stuck.pictures <= 16 + 60 + 3 && /^0*10{9}10*$/.test(stuck.by.split(',').slice(13, 34).join('')) && stuck.after > 9900 && stuck.after < 10500
      && [[well, 90], [slow, 150], [busy, 120], [stuck, 510]].every(([x, n]) => x.played === n && x.end === REC_LAST && x.asked && x.last === 0 && x.silent && x.extra === 0),
    JSON.stringify({ well, slow, busy, stuck }));
}

{
  // stopped a moment after a picture, with a timer that fires up to a millisecond early (Node on Linux does; browsers count
  // whole ones): the last picture is still told from the one before, and waited for. Before, it could be taken as in the
  // file already, and the recorder was stopped without it
  const [now0, timer0] = [performance.now, globalThis.setTimeout];
  const got = [];
  for (const early of [0, 0.5, 0.99]) {
    let now = 5000, due = null, asked = 0;
    performance.now = () => now;
    globalThis.setTimeout = (f, ms) => { due = { f, ms }; return 0; };
    const r = new PageRecorder({ session: shows({ name: 'desktop', width: 640, height: 480 }), gen: 3, send() {} });
    r.start();
    const mr = recorders.at(-1);
    mr.requestData = () => { asked++; };
    now += 0.3;
    r.stop();
    now += Math.trunc(due.ms) - early;
    due.f();
    got.push([r.track.frames, asked, mr.state].join());
    r.dispose();
  }
  [performance.now, globalThis.setTimeout] = [now0, timer0];
  check('page recording: stopped just after a picture, its last one waited for also where a timer fires a little early',
    got.every((x) => x === '2,1,recording'), JSON.stringify(got));
}

{
  // a browser that cannot record (no MediaRecorder): said at once, as the first piece; one that fails while recording:
  // REC_FAILED; the session over: nothing more sent
  const surface = { name: 'desktop', width: 800, height: 600 };
  const session = shows(surface);
  const MR = globalThis.MediaRecorder;
  globalThis.MediaRecorder = undefined;
  const sent = [];
  const r = new PageRecorder({ session, gen: 3, send: (m) => sent.push(read(m)) });
  const ok = r.start();
  await settle();
  globalThis.MediaRecorder = MR;
  const cannot = [ok, canRecordPage(), sent.length, sent[0]?.flags, sent[0]?.n, JSON.stringify(sent[0]?.head)];
  const sent2 = [];
  const r2 = new PageRecorder({ session, gen: 4, send: (m) => sent2.push(read(m)) });
  r2.start();
  const mr = recorders.at(-1);
  mr.give('A');
  mr.state = 'inactive';
  mr.onerror();                                          // (it failed: the browser stopped it)
  await settle();
  const failed = sent2.map((s) => [s.n, s.flags, s.bytes].join(':'));
  const sent3 = [];
  const r3 = new PageRecorder({ session, gen: 5, send: (m) => sent3.push(m) });
  r3.start();
  recorders.at(-1).give('B');
  r3.dispose();
  await settle();
  // given up by the page (its pieces could not reach the gateway): stopped at once, REC_FAILED as the next piece, nothing after
  const sent4 = [];
  const r4 = new PageRecorder({ session, gen: 6, send: (m) => sent4.push(read(m)) });
  r4.start();
  const mr4 = recorders.at(-1);
  mr4.give('C');
  await settle();
  r4.abandon();
  mr4.give('D');
  r4.abandon();
  await settle();
  const abandoned = sent4.map((s) => [s.n, s.flags, s.bytes].join(':'));
  // ... also once stopped, its last piece made (what waited after a stop did not get there): the gateway knows, once
  const sent5 = [];
  const r5 = new PageRecorder({ session, gen: 7, send: (m) => sent5.push(read(m)) });
  r5.start();
  recorders.at(-1).give('EEE');
  r5.stop();
  await ended();
  r5.abandon();
  r5.abandon();
  await settle();
  const late = sent5.map((s) => s.flags).join();
  check('page recording: a browser that cannot record says so at once; one that fails while recording sends REC_FAILED; the session over: nothing more; given up by the page: REC_FAILED next, nothing after',
    JSON.stringify(cannot) === JSON.stringify([false, true, 1, REC_FIRST | REC_FAILED, 0, JSON.stringify({ mime: '', w: 0, h: 0, sound: false })])
      && failed.join() === `0:${REC_FIRST}:A,1:${REC_FAILED}:` && sent3.length === 0 && abandoned.join() === `0:${REC_FIRST}:C,1:${REC_FAILED}:`
      && late.endsWith(`,${REC_LAST},${REC_FAILED}`) && r3.done && r4.done,
    JSON.stringify({ cannot, failed, sent3: sent3.length, abandoned, late, done: [r3.done, r4.done] }));
}

{
  // its file type: WebM with VP9, else VP8 (with Opus when there is sound), else MP4 (Safari); the bit rate by its size;
  // a desktop larger than 3840 x 2160 scaled into it; one that grew drawn smaller, one that shrank in the middle (never
  // larger); no pointer before the first one
  const types = [pickType(true, (t) => true), pickType(false, (t) => t.includes('vp8')), pickType(true, (t) => t.startsWith('video/mp4')), pickType(true, () => false)];
  const sizes = [videoSize(1280, 800), videoSize(7680, 2160), videoSize(1001, 601)];
  const out = new HTMLCanvasElement();
  Object.assign(out, { width: 1920, height: 1080 });
  const c = out.getContext('2d');
  drawPicture(c, shows({ name: 'two', width: 3840, height: 1080 }, { ptr: { css: 'default' } }), [3840, 0]);
  const grew = c.ops.splice(0).map((x) => x.join(':'));
  drawPicture(c, shows({ name: 'one', width: 1280, height: 720 }), [5, 5]);
  const shrank = c.ops.splice(0).map((x) => x.join(':'));
  // Firefox asks for a picture on the stream, not the track: asked there (without it, no picture until the browser took one)
  firefoxLike = true;
  const rf = new PageRecorder({ session: shows({ name: 'desktop', width: 800, height: 600 }), gen: 9, send() {} });
  rf.start();
  rf.s.counts.frames++;
  tick();
  const ffFrames = rf.stream.frames;
  rf.dispose();
  firefoxLike = false;
  check('page recording: a picture asked of the stream where the browser has it there (Firefox)', ffFrames === 2, String(ffFrames));
  check('page recording: its file type, bit rate and size; a desktop that grew drawn smaller, one that shrank in the middle; no pointer before the first',
    JSON.stringify(types) === JSON.stringify(['video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8', 'video/mp4;codecs=avc1,mp4a.40.2', ''])
      && JSON.stringify(sizes) === '[[1280,800],[3840,1080],[1002,602]]' && pageBitrate(1920, 1080) === 1244160 && pageBitrate(100, 100) === 500000
      && pageBitrate(8000, 8000) === 6000000
      && grew.join() === 'fill:0:0:1920:1080,image:two:0:0:3840:1080:0:270:1920:540,arrow' && shrank.join() === 'fill:0:0:1920:1080,image:one:0:0:1280:720:320:180:1280:720',
    JSON.stringify({ types, sizes, grew, shrank }));
}

// ------------------------------------------------------------ its video read back, made seekable

/** A WebM as MediaRecorder makes it: the segment and its clusters of unknown length, no duration nor cues. */
function recorderWebm(clusters) {
  const unknown = (id) => { const b = el(id, new Uint8Array(0)); const h = b.subarray(0, b.length - 1); return new Uint8Array([...h, 0x01, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF]); };
  const ebml = el(0x1A45DFA3, [el(0x4282, new TextEncoder().encode('webm'))]);
  const info = el(0x1549A966, [el(0x2AD7B1, Uint8Array.of(0x0F, 0x42, 0x40)), el(0x4D80, new TextEncoder().encode('Chrome'))]);
  const tracks = el(0x1654AE6B, [el(0xAE, [el(0xD7, Uint8Array.of(1)), el(0x83, Uint8Array.of(2)), el(0x86, new TextEncoder().encode('A_OPUS'))]),
    el(0xAE, [el(0xD7, Uint8Array.of(2)), el(0x83, Uint8Array.of(1)), el(0x86, new TextEncoder().encode('V_VP8'))])]);
  const parts = [ebml, unknown(0x18538067), info, tracks];
  for (const [time, blocks] of clusters) {
    parts.push(unknown(0x1F43B675), el(0xE7, Uint8Array.of(time >> 8, time & 255)));
    for (const [track, rel, key, data] of blocks) {
      const b = new Uint8Array(4 + data.length);
      b[0] = 0x80 | track;
      new DataView(b.buffer).setInt16(1, rel);
      b[3] = key ? 0x80 : 0;
      b.set(data, 4);
      parts.push(el(0xA3, b));
    }
  }
  const all = new Uint8Array(parts.reduce((n, p) => n + p.length, 0));
  let o = 0;
  for (const p of parts) { all.set(p, o); o += p.length; }
  return all;
}

/** The elements of a WebM (id, its data's length known), top level and a segment's and its clusters' children. */
function elements(b) {
  const out = [];
  const walk = (o, end, depth) => {
    while (o < end) {
      let n = 1;
      while (!(b[o] & (0x100 >> n))) n++;
      let id = 0;
      for (let i = 0; i < n; i++) id = id * 256 + b[o + i];
      const s = o + n;
      let m = 1;
      while (!(b[s] & (0x100 >> m))) m++;
      let size = b[s] & ((0x100 >> m) - 1);
      for (let i = 1; i < m; i++) size = size * 256 + b[s + i];
      out.push({ id, size, at: o, depth, data: b.subarray(s + m, s + m + size) });
      if (id === 0x18538067 || id === 0x1F43B675 || id === 0x1C53BB6B || id === 0xBB || id === 0xB7 || id === 0x1549A966) walk(s + m, s + m + size, depth + 1);
      o = s + m + size;
    }
  };
  walk(0, b.length, 0);
  return out;
}

{
  // MediaRecorder's WebM made seekable: given in pieces cut anywhere; the segment and clusters with their lengths, the
  // duration (its last block and a frame), the tracks and blocks as they were, cues at the clusters with a key frame of the
  // video (its track number read from the tracks); one cut short ends at its last whole element; not a WebM: null
  const v = (t) => new TextEncoder().encode(t);
  const src = recorderWebm([[0, [[2, 0, true, v('KEY0')], [1, 10, true, v('aud0')], [2, 66, false, v('d1')]]],
    [1000, [[1, 0, true, v('aud1')], [2, 33, false, v('d2')]]], [2000, [[2, 0, true, v('KEY2')], [2, 500, false, v('d3')]]]]);
  const remux = (bytes, step) => { const r = new WebmRemux(); for (let o = 0; o < bytes.length; o += step) r.push(bytes.subarray(o, o + step)); return r.finish(); };
  const outs = [];
  for (const step of [1, 7, 4096]) outs.push(new Uint8Array(await remux(src, step).arrayBuffer()));
  const same = outs.every((o) => o.length === outs[0].length && o.every((x, i) => x === outs[0][i]));
  const e = elements(outs[0]);
  const seg = e.find((x) => x.id === 0x18538067);
  const dv = (d) => new DataView(d.buffer, d.byteOffset, d.byteLength);
  const duration = dv(e.find((x) => x.id === 0x4489).data).getFloat64(0);
  const clusters = e.filter((x) => x.id === 0x1F43B675);
  const blocks = e.filter((x) => x.id === 0xA3).map((x) => new TextDecoder().decode(x.data.subarray(4)));
  const cueTimes = e.filter((x) => x.id === 0xB3).map((x) => x.data.reduce((a, b) => a * 256 + b, 0));
  const cueAt = e.filter((x) => x.id === 0xF1).map((x) => x.data.reduce((a, b) => a * 256 + b, 0));
  const segStart = seg.at + 12;                          // (its id and an 8-byte length)
  const cuesPointAtClusters = cueAt.every((p) => clusters.some((c) => c.at === segStart + p));
  const cueTrack = e.filter((x) => x.id === 0xF7).map((x) => x.data[0]);
  const lengths = seg.at + 12 + seg.size === outs[0].length;
  const cut = new WebmRemux();
  cut.push(src.subarray(0, src.length - 3));             // (its last block cut)
  const cutBlocks = elements(new Uint8Array(await cut.finish().arrayBuffer())).filter((x) => x.id === 0xA3).map((x) => new TextDecoder().decode(x.data.subarray(4)));
  const bigBlock = new Uint8Array(4 + (12 << 20));
  bigBlock.set([0x82, 0, 0, 0x80]);
  const bigSrc = new Uint8Array([...recorderWebm([[0, []]]), ...el(0xA3, bigBlock), ...el(0xA3, Uint8Array.of(0x82, 0, 10, 0, ...v('END')))]);
  const bigR = new WebmRemux();
  const tb = performance.now();
  for (let o = 0; o < bigSrc.length; o += 4096) bigR.push(bigSrc.subarray(o, o + 4096));
  const bigMs = performance.now() - tb;
  const bigBlocks = elements(new Uint8Array(await bigR.finish().arrayBuffer())).filter((x) => x.id === 0xA3).map((x) => x.data.length);
  const notWebm = new WebmRemux();
  notWebm.push(v('ftypisom....'));
  // a piece lost on the way: what follows starts in the middle of a block; an element said to be huge is not waited for
  // (each piece joined again to the rest made a long recording hang the tab): the file ends at the last whole block
  const lost = new WebmRemux();
  lost.push(src.subarray(0, 200));
  const huge = new Uint8Array([0x1F, 0x43, 0xB6, 0x75, 0x01, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF, 0xA3, 0x08, 0x40, 0, 0, 0, 0, 0, 0]);   // (a block said to be 2^54 bytes)
  lost.push(huge);
  const t0 = performance.now();
  for (let i = 0; i < 2000; i++) lost.push(new Uint8Array(4096));
  const lostMs = performance.now() - t0;
  const lostBad = lost.bad;                              // (nothing more kept: it is not a video's)
  const lostOut = lost.finish();
  const lostBlocks = lostOut ? elements(new Uint8Array(await lostOut.arrayBuffer())).filter((x) => x.id === 0xA3).length : -1;
  // a Void and a CRC-32 inside a cluster of a known length: its blocks kept
  const known = el(0x1F43B675, [el(0xBF, Uint8Array.of(1, 2, 3, 4)), el(0xE7, Uint8Array.of(0)), el(0xEC, new Uint8Array(3)),
    el(0xA3, Uint8Array.of(0x82, 0, 0, 0x80, ...v('KEY'))), el(0xA3, Uint8Array.of(0x82, 0, 40, 0, ...v('D2')))]);
  const firstCluster = src.findIndex((x, i) => x === 0x1F && src[i + 1] === 0x43 && src[i + 2] === 0xB6 && src[i + 3] === 0x75);
  const head = src.subarray(0, firstCluster);
  const withVoid = new WebmRemux();
  withVoid.push(head);
  withVoid.push(known);
  const voidBlocks = elements(new Uint8Array(await withVoid.finish().arrayBuffer())).filter((x) => x.id === 0xA3).map((x) => new TextDecoder().decode(x.data.subarray(4)));
  // thousands of clusters: those without a block left out, the small ones together in Blobs of 1 MB (before, one Blob each:
  // a video read back with a million of them ran out of memory)
  {
    const r = new WebmRemux(), many = recorderWebm(Array.from({ length: 5000 }, (_, i) => [i % 60000, i % 2 ? [] : [[2, 0, true, v('K' + i)]]]));
    r.push(many);
    const file = r.finish(), list = elements(new Uint8Array(await file.arrayBuffer()));
    check('remux: clusters without blocks left out, small ones together', r.clusters.length <= 2 && list.filter((x) => x.id === 0x1F43B675).length === 2500
      && list.filter((x) => x.id === 0xA3).length === 2500 && new TextDecoder().decode(list.filter((x) => x.id === 0xA3).at(-1).data.subarray(4)) === 'K4998', String(r.clusters.length));
  }
  check('remux: MediaRecorder\'s WebM given in pieces made seekable: lengths, duration, tracks and blocks as they were, cues at the clusters with a key frame of the video; one cut short to its last whole block; not a WebM: nothing; garbage after a piece lost not waited for (no hang); a large block in small pieces joined once; a Void and a CRC-32 in a cluster',
    same && lengths && Math.abs(duration - 2567) < 1 && clusters.length === 3 && blocks.join() === 'KEY0,aud0,d1,aud1,d2,KEY2,d3'
      && cueTimes.join() === '0,2000' && cuesPointAtClusters && cueTrack.join() === '2,2' && cutBlocks.join() === 'KEY0,aud0,d1,aud1,d2,KEY2'
      && notWebm.finish() === null && lostMs < 1500 && lostBlocks >= 0 && lostBad && bigMs < 1500 && bigBlocks.join() === `${bigBlock.length},7` && voidBlocks.join() === 'KEY,D2',
    JSON.stringify({ same, lengths, duration, clusters: clusters.length, blocks, cueTimes, cuesPointAtClusters, cueTrack, cutBlocks, lostMs, lostBlocks, voidBlocks, bigMs, bigBlocks }));
}

{
  // read back from the gateway: its frames (the video's in order, the rest left out), made seekable; MP4 as it is; one not
  // read to its end rejects with what came before; refused: why
  const frame = (type, bytes) => { const f = new Uint8Array(9 + bytes.length); const d = new DataView(f.buffer); d.setUint8(4, type); d.setUint32(5, bytes.length, true); f.set(bytes, 9); return f; };
  const webm = recorderWebm([[0, [[2, 0, true, new TextEncoder().encode('KEY0')]]]]);
  const answer = (chunks, status = 200, error = null) => async (url, o) => {
    answer.asked = [url, JSON.parse(o.body).sid, o.headers['X-CSRF']];
    return { ok: status === 200, status, json: async () => (error ? { error } : Promise.reject(new SyntaxError('not JSON'))),
      body: new ReadableStream({ start(c) { chunks.forEach((x) => c.enqueue(x)); c.close(); } }) };
  };
  const whole = new Uint8Array([...frame(33, webm.subarray(0, 50)), ...frame(3, new TextEncoder().encode('{}')), ...frame(33, webm.subarray(50)), ...frame(0, new TextEncoder().encode('end'))]);
  const pieces = [whole.subarray(0, 13), whole.subarray(13, 70), whole.subarray(70)];
  globalThis.fetch = answer(pieces);
  let progress = 0;
  const blob = await loadPageVideo({ sid: 'ab'.repeat(16), csrf: 'tok', onProgress: (n) => { progress = n; } });
  const blocks = elements(new Uint8Array(await blob.arrayBuffer())).filter((x) => x.id === 0xA3).length;
  const asked = answer.asked;
  globalThis.fetch = answer([frame(33, new TextEncoder().encode('MP4-BYTES')), frame(0, new TextEncoder().encode('end'))]);
  const mp4 = await loadPageVideo({ sid: 'x', csrf: 't', mime: 'video/mp4' });
  globalThis.fetch = answer([frame(33, webm)]);                 // (no "end": the rest could not be read)
  const damaged = await loadPageVideo({ sid: 'x', csrf: 't' }).then(() => null, (e) => [e.message, e.blob?.size > 0]);
  const refused = [];
  for (const [status, error] of [[404, 'not_found'], [401, 'auth'], [403, 'csrf'], [404, null], [502, null]]) {
    globalThis.fetch = answer([], status, error);
    refused.push(await loadPageVideo({ sid: 'x', csrf: 't' }).then(() => null, (e) => e.message));
  }
  check('page recording read back: its video\'s frames in order made seekable (the rest left out), MP4 as it is; one not read to its end rejects with what came before; refused: why, as the gateway says it (an expired web session, auth)',
    JSON.stringify(asked) === JSON.stringify(['rdp.php?a=replay', 'ab'.repeat(16), 'tok']) && blob.type === 'video/webm' && blocks === 1 && progress === whole.length
      && mp4.type === 'video/mp4' && (await mp4.text()) === 'MP4-BYTES' && JSON.stringify(damaged) === '["recording_damaged",true]' && refused.join() === 'not_found,auth,csrf,not_found,recording_damaged',
    JSON.stringify({ asked, type: blob.type, blocks, progress, damaged, refused }));
  // large frames in small pieces of the network (16 MB in pieces of 4 KB, a header cut between two): each joined once, the
  // bytes as they were. Before, what was left was copied again with every piece: 32 GB copied, minutes
  const big = new Uint8Array(16 << 20).map((_, i) => (i * 7) & 255);
  const stream = new Uint8Array([...frame(33, Uint8Array.of(1, 2, 3)), ...frame(33, big.subarray(0, 8 << 20)), ...frame(7, Uint8Array.of(9)),
    ...frame(33, big.subarray(8 << 20)), ...frame(0, new TextEncoder().encode('end'))]);
  const small = [stream.subarray(0, 5)];
  for (let o = 5; o < stream.length; o += 4096) small.push(stream.subarray(o, o + 4096));
  globalThis.fetch = answer(small);
  const t0 = performance.now();
  const bigBlob = await loadPageVideo({ sid: 'x', csrf: 't', mime: 'video/mp4' });
  const bigMs = performance.now() - t0;
  const back = new Uint8Array(await bigBlob.arrayBuffer());
  const same = back.length === 3 + big.length && back[0] === 1 && back[2] === 3 && back.subarray(3).every((v, i) => v === big[i]);
  check('page recording read back: large frames in small pieces each joined once (fast), the bytes as they were', same && bigMs < 3000,
    JSON.stringify({ same, length: back.length, bigMs: Math.round(bigMs) }));
}

console.log(failures ? `\n${failures} failed` : '\nAll tests passed');
process.exit(failures ? 1 : 0);
