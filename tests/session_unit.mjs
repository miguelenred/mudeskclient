// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// Session input unit tests (keyboard, mouse, touch, reconnection, drawing orders, stream worker): node tests/session_unit.mjs
// The browser is replaced by minimal doubles; what reaches the gateway is decoded into readable events.

let failed = 0;
const check = (name, ok, info = '') => { console.log((ok ? 'OK   ' : 'FAIL ') + name + (info ? ' ' + info : '')); if (!ok) failed++; };
const tick = () => new Promise((r) => setTimeout(r, 0));
// what a step waits for, not a time: on a busy computer it comes later (30 s at most, then its check fails)
const come = async (seen) => { for (const t = Date.now(); !seen() && Date.now() - t < 30000;) await new Promise((r) => setTimeout(r, 5)); };
// the timers of real time under way. Those a test leaves behind (its session's, stopped or not) are no one's: a later test with
// its own clock begins without them (one's goodbye, 1.2 s after its test, went among what the session of another sent)
const under = new Set();
{
  const [set, clear] = [globalThis.setTimeout, globalThis.clearTimeout];
  globalThis.setTimeout = (f, ms, ...a) => { const tm = set(() => { under.delete(tm); f(...a); }, ms); under.add(tm); return tm; };
  globalThis.clearTimeout = (tm) => { under.delete(tm); clear(tm); };
}
// the test's own clock for the session's timers (retries, resize checks): the timers due run in their order, the answers
// between them, the same on any computer, loaded or not (checks in real time failed now and then on a busy one); a timer
// of 0 ms stays a real one (tick), and advance waits for it (before, 10 s of this clock went by before one of them on a quick one)
const testClock = (o = {}) => {
  const real = [globalThis.setTimeout, globalThis.clearTimeout, performance.now];
  under.forEach(real[1]);
  let now = 0;
  const base = Math.ceil(performance.now());               // (whole: with decimals, base + now - at may leave a rest, a wait of 1 ms more)
  if (o.now) performance.now = () => base + now;           // (opt-in: performance.now on the same clock)
  const date0 = Date.now, dateBase = Date.now();
  if (o.date) Date.now = () => dateBase + now;             // (opt-in: Date.now too)
  const due = [];
  globalThis.setTimeout = (f, ms = 0, ...a) => {
    if (!(+ms > 0)) return real[0](f, 0, ...a);
    const tm = { at: now + +ms, f: () => f(...a) };
    due.push(tm);
    return tm;
  };
  globalThis.clearTimeout = (tm) => { if (tm?.at !== undefined) tm.f = null; else real[1](tm); };   // (one of 0 ms, a real one, too)
  const settle = async () => { for (let i = 0; i < 4 || under.size; i++) await new Promise((r) => setImmediate(r)); };
  return {
    async advance(ms) {
      const end = now + ms;
      for (;;) {
        await settle();
        const next = due.filter((tm) => tm.f && tm.at <= end).sort((x, y) => x.at - y.at)[0];
        if (!next) break;
        now = next.at;
        const f = next.f;
        next.f = null;
        f();
      }
      now = end;
      await settle();
    },
    restore() { [globalThis.setTimeout, globalThis.clearTimeout] = real; if (o.now) performance.now = real[2]; if (o.date) Date.now = date0; },
  };
};

// ------------------------------------------------------------ browser doubles
class El {
  constructor() {
    this.l = {}; this.style = {}; this.value = ''; this.width = 1024; this.height = 768; this.offsetWidth = 1024; this.offsetHeight = 768;
    const c = this.classes = new Set();
    this.classList = { add: (...n) => n.forEach((x) => c.add(x)), remove: (...n) => n.forEach((x) => c.delete(x)), contains: (n) => c.has(n),
      toggle: (n, on = !c.has(n)) => { if (on) c.add(n); else c.delete(n); return on; } };
  }
  appendChild(e) { (this.children ||= []).push(e); return e; }
  addEventListener(t, f) { (this.l[t] ||= []).push(f); }
  fire(t, e = {}) { e.target ??= this; e.preventDefault ??= () => { e.prevented = true; }; (this.l[t] || []).forEach((f) => f(e)); return e; }
  getBoundingClientRect() { return { left: 0, top: 0, width: this.width, height: this.height }; }
  getContext() { return this.ctx ||= new Proxy({ calls: [], canvas: this }, { get: (o, k) => (k in o ? o[k] : (...a) => o.calls.push([k, ...a])) }); }
  focus() { this.focused = true; }
  blur() { if (this.focused) { this.focused = false; this.fire('blur'); } }
  setPointerCapture() {}
  setAttribute(k, v) { (this.attrs ||= {})[k] = v; }
}
/** What a context's drawImage calls (1:1) leave seen, one for each rectangle of the clip there was: [source, sx, sy, w, h, x, y, w, h]. */
const painted = (ctx) => {
  const out = [];
  let path = [], clip = null;
  for (const [k, ...a] of ctx.calls) {
    if (k === 'beginPath') path = [];
    else if (k === 'rect') path.push(a);
    else if (k === 'clip') clip = path;
    else if (k === 'restore') clip = null;
    else if (k === 'drawImage') {
      const [src, sx, sy, , , x, y, w, h] = a;
      for (const [cx, cy, cw, ch] of clip ?? [[x, y, w, h]]) {
        const l = Math.max(x, cx), t = Math.max(y, cy), r = Math.min(x + w, cx + cw), b = Math.min(y + h, cy + ch);
        if (r > l && b > t) out.push([src, sx + l - x, sy + t - y, r - l, b - t, l, t, r - l, b - t]);
      }
    }
  }
  return out;
};
/** A 2D canvas (and its context) keeping its pixels, 0xAABBGGRR words: image data in and out, drawImage copies 1:1. */
class Pixels {
  constructor(w, h, v) { Object.assign(this, { width: w, height: h, px: new Uint32Array(w * h).fill(v), calls: [], canvas: this }); }
  getContext() { return this; }
  getImageData(x, y, w, h) {
    this.calls.push('getImageData');
    const d = new Uint32Array(w * h);
    for (let j = 0; j < h; j++) d.set(this.px.subarray((y + j) * this.width + x, (y + j) * this.width + x + w), j * w);
    return { width: w, height: h, data: new Uint8ClampedArray(d.buffer) };
  }
  putImageData(img, x, y, dx = 0, dy = 0, dw = img.w ?? img.width, dh = img.h ?? img.height) {
    this.calls.push('putImageData');
    const d = new Uint32Array(img.data.buffer), w = img.w ?? img.width;
    for (let j = dy; j < dy + dh; j++) this.px.set(d.subarray(j * w + dx, j * w + dx + dw), (y + j) * this.width + x + dx);
  }
  drawImage(b, sx, sy, w, h, x, y) {
    this.calls.push('drawImage');
    for (let j = 0; j < h; j++) for (let i = 0; i < w; i++) this.px[(y + j) * this.width + x + i] = b.px[(sy + j) * b.width + sx + i];
  }
  save() {} restore() {} beginPath() {} rect() {} clip() {}
}
Object.assign(globalThis, {
  document: { hidden: false, createElement: () => new El(), addEventListener() {} },
  ResizeObserver: class { observe() {} disconnect() {} },
  ImageData: class { constructor(data, w, h) { Object.assign(this, { data, w, h }); } },
  Worker: class { constructor() { this.msgs = []; workers.push(this); } postMessage(m) { this.msgs.push(m); } terminate() {} },
  requestAnimationFrame: (f) => setTimeout(f, 0),
  location: { href: 'https://gateway.test/' },
  devicePixelRatio: 1, screen: { width: 1920, height: 1080 },
  matchMedia: (q) => ({ matches: q === '(pointer: coarse)' ? touchOnly : !touchOnly }),
});
globalThis.self = globalThis.window = globalThis;
const workers = [];
let touchOnly = false;                                   // a phone or tablet without mouse; otherwise a computer
const sent = [];                                         // requests to rdp.php?a=send: {payload, keepalive, url, headers}
let hold = null;                                         // array: requests wait here until released
globalThis.fetch = (url, o) => {
  sent.push({ payload: [...o.body.subarray(4)], keepalive: o.keepalive, url, headers: o.headers || {} });
  return hold ? new Promise((r) => hold.push(r)) : Promise.resolve({ ok: true });
};

const { RdpSession } = await import('../public/assets/session.js');
const { drawPicture } = await import('../public/assets/pagerec.js');
const { SCANCODES, typedText } = await import('../public/assets/keymap.js');
const NAMES = {};
for (const [k, v] of Object.entries(SCANCODES)) NAMES[v] ??= k;

/**
 * Input events sent since index `from`, as text: KeyA↓, mouse:9000 (flags in hex)...; sync events left out. With sid, only
 * that connection's (a session of an earlier test, late on a busy computer, can send meanwhile).
 */
function events(from = 0, sid = null) {
  const out = [];
  for (const { payload: p, url } of sent.slice(from)) {
    if (sid && !String(url).includes(`sid=${sid}`)) continue;
    if (p[0] !== 1) { out.push('msg' + p[0]); continue; }
    for (let o = 2, i = 0; i < p[1]; i++) {
      const h = p[o], type = h >> 5;
      if (type === 0) { out.push((NAMES[p[o + 1] | (h & 2 ? 0x100 : 0)] || '?') + (h & 1 ? '↑' : '↓')); o += 2; }
      else if (type === 1) { const f = p[o + 1] | (p[o + 2] << 8); if (f !== 0x800) out.push('mouse:' + f.toString(16)); o += 7; }
      else o += type === 3 ? 1 : type === 4 ? 3 : 7;
    }
  }
  return out;
}

/** A connected session: the stream worker double has delivered the token and "connected". */
async function session(o = {}) {
  const container = new El(), canvas = new El(), keyboard = new El(), states = [];
  const s = new RdpSession({ container, canvas, keyboard, conn: { id: 'c', resize: 'fit' }, csrf: 'x', retries: 3,
    onState: (st, i) => states.push(st + (i.end ? ':' + i.end : '')), ...o });
  s.start();
  await tick();
  // its own worker (the newest one could be another's: a session of an earlier test connecting again meanwhile, on a busy
  // computer, took this one's token and "connected", and this one sent nothing)
  const wk = s.worker;
  const status = (j) => wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  status({ token: 't' });
  status({ connected: true });
  await tick();
  return { s, canvas, keyboard, states, wk, from: sent.length };
}
const key = (k, type, code, m = {}) => k.fire(type, { code, key: m.key || '', ctrlKey: !!m.ctrl, metaKey: !!m.meta, shiftKey: !!m.shift,
  repeat: false, isComposing: !!m.composing, keyCode: m.keyCode || 0, getModifierState: () => false });
const tap = (k, code, m) => { key(k, 'keydown', code, m); key(k, 'keyup', code, m); };
const touch = (id, x, y) => ({ pointerId: id, pointerType: 'touch', clientX: x, clientY: y, button: 0 });
const mouse = (button, buttons) => ({ pointerId: 1, pointerType: 'mouse', clientX: 50, clientY: 50, button, buttons });
const leftHeld = (ev) => ev.filter((e) => e === 'mouse:9000').length > ev.filter((e) => e === 'mouse:1000').length;

// ------------------------------------------------------------ keyboard

{ // Ctrl+V of an image or a file: the upload takes a while and the user goes on typing "ax"
  const { s, keyboard: k, from } = await session();
  let uploaded;
  s.clipboard = { fromPasteEvent: () => new Promise((r) => { uploaded = r; }) };
  key(k, 'keydown', 'ControlLeft', { ctrl: true });
  key(k, 'keydown', 'KeyV', { ctrl: true });
  k.fire('paste', { clipboardData: {} });
  key(k, 'keyup', 'KeyV', { ctrl: true });
  key(k, 'keyup', 'ControlLeft');
  tap(k, 'KeyA');
  tap(k, 'KeyX');
  await tick();
  check('paste: keys typed during the upload do not go out with Ctrl held', events(from).join(' ') === 'ControlLeft↓', events(from).join(' '));
  uploaded();
  await tick();
  check('paste: ...and go after Ctrl+V, in order', events(from).join(' ') === 'ControlLeft↓ KeyV↓ KeyV↑ ControlLeft↑ KeyA↓ KeyA↑ KeyX↓ KeyX↑',
    events(from).join(' '));
}
{ // Ctrl+V twice while the first paste waits for the gateway
  const { s, keyboard: k, from } = await session();
  let n = 0;
  s.clipboard = { fromPasteEvent: () => (n++ ? Promise.resolve() : new Promise((r) => setTimeout(r, 50))) };
  key(k, 'keydown', 'ControlLeft', { ctrl: true });
  for (let i = 0; i < 2; i++) {
    if (!key(k, 'keydown', 'KeyV', { ctrl: true }).prevented) k.fire('paste', { clipboardData: {} });   // the browser pastes unless prevented
    key(k, 'keyup', 'KeyV', { ctrl: true });
  }
  await new Promise((r) => setTimeout(r, 80));
  key(k, 'keyup', 'ControlLeft');
  await tick();
  check('paste: two Ctrl+V give two pastes', events(from).join(' ') === 'ControlLeft↓ KeyV↓ KeyV↑ KeyV↓ KeyV↑ ControlLeft↑', events(from).join(' '));
}
{ // focus lost while a paste waits: no lone "v" afterwards
  const { s, keyboard: k, from } = await session();
  let uploaded;
  s.clipboard = { fromPasteEvent: () => new Promise((r) => { uploaded = r; }) };
  k.focus();
  key(k, 'keydown', 'ControlLeft', { ctrl: true });
  key(k, 'keydown', 'KeyV', { ctrl: true });
  k.fire('paste', { clipboardData: {} });
  k.blur();
  uploaded();
  await tick();
  check('paste: cancelled when the focus goes away', events(from).join(' ') === 'ControlLeft↓ ControlLeft↑', events(from).join(' '));
}
{ // macOS: Cmd+V must paste (Ctrl+V on Windows), not open the clipboard history (Win+V) nor Start
  const { s, keyboard: k, from } = await session();
  s.clipboard = { fromPasteEvent: () => Promise.resolve() };
  key(k, 'keydown', 'MetaLeft', { meta: true });
  key(k, 'keydown', 'KeyV', { meta: true });
  k.fire('paste', { clipboardData: {} });
  await tick();
  key(k, 'keyup', 'MetaLeft');
  await tick();
  check('paste: Cmd+V on a Mac is Ctrl+V', events(from).join(' ') === 'MetaLeft↓ ControlLeft↓ MetaLeft↑ KeyV↓ KeyV↑ ControlLeft↑', events(from).join(' '));
}
{ // Ctrl from the key panel, then a Bluetooth keyboard
  const { s, keyboard: k, from } = await session();
  s.tapKey('ControlLeft');
  tap(k, 'KeyC');
  tap(k, 'KeyX');
  await tick();
  check('key panel: a fixed Ctrl lasts one physical key', events(from).join(' ') === 'ControlLeft↓ KeyC↓ ControlLeft↑ KeyC↑ KeyX↓ KeyX↑', events(from).join(' '));
  const f2 = sent.length;
  s.tapKey('AltLeft');
  k.focus();
  s.showKeyboard(k);                                     // blur + focus to bring up the phone keyboard: Alt stays
  const kept = s.sticky.has('AltLeft');
  k.blur();                                              // the user leaves: Alt goes
  await tick();
  check('key panel: a fixed modifier stays while the phone keyboard opens and goes with the focus', kept && events(f2).join(' ') === 'AltLeft↓ AltLeft↑',
    events(f2).join(' '));
  const f3 = sent.length;
  s.tapKey('ControlLeft');
  k.value = 'ñ';
  k.fire('input', { inputType: 'insertText' });
  await tick();
  check('key panel: a fixed Ctrl lasts one typed character', events(f3).join(' ') === 'ControlLeft↓ msg7 ControlLeft↑', events(f3).join(' '));
}
{ // on-screen keyboard that sends "OK" with shiftKey but no Shift key events, then a tap on the screen
  const { canvas: c, keyboard: k, from } = await session();
  tap(k, 'KeyO', { shift: true });
  tap(k, 'KeyK', { shift: true });
  c.fire('pointerdown', touch(1, 10, 10));
  c.fire('pointerup', touch(1, 10, 10));
  await tick();
  const ev = events(from);
  check('virtual Shift: released with its character, the tap is not Shift+click', ev.join(' ') ===
    'ShiftLeft↓ KeyO↓ KeyO↑ ShiftLeft↑ ShiftLeft↓ KeyK↓ KeyK↑ ShiftLeft↑ mouse:9000 mouse:1000', ev.join(' '));
}
{ // Japanese IME on a computer, "kana" -> かな as Chrome sends it: keys of code 229, the box's text in each input event
  const { keyboard: k, from } = await session();
  const ime = (code, value) => {
    key(k, 'keydown', code, { keyCode: 229, composing: k.value !== '' });
    if (!k.value) k.fire('compositionstart', { data: '' });
    k.value = value;
    k.fire('input', { inputType: 'insertCompositionText', isComposing: true, data: value });
    key(k, 'keyup', code, { keyCode: 229, composing: true });
  };
  [['KeyK', 'k'], ['KeyA', 'か'], ['KeyN', 'かn'], ['KeyA', 'かな']].forEach(([c, v]) => ime(c, v));
  key(k, 'keydown', 'Enter', { keyCode: 229, composing: true });
  await tick();
  const during = sent.length - from, box = k.value;
  k.fire('compositionend', { data: 'かな' });
  k.fire('input', { inputType: 'insertCompositionText', isComposing: false, data: 'かな' });   // Firefox: after compositionend
  key(k, 'keyup', 'Enter');
  await tick();
  check('IME on a computer: nothing goes during the composition, the box keeps it', during === 0 && box === 'かな', `${during} sent, box "${box}"`);
  check('IME on a computer: then the text, once', JSON.stringify(sent.slice(from).map((x) => x.payload)) ===
    JSON.stringify([[8, ...new TextEncoder().encode('かな')]]) && k.value === '', events(from).join(' '));
}
{ // a phone keyboard composes every word: each input goes as it comes, as before (the box is emptied each time)
  touchOnly = true;
  const { keyboard: k, from } = await session();
  k.fire('compositionstart', { data: '' });
  for (const ch of 'hola') { k.value = ch; k.fire('input', { inputType: 'insertCompositionText', isComposing: true, data: ch }); }
  k.fire('compositionend', { data: 'hola' });
  await tick();
  touchOnly = false;
  check('IME on a phone: as before', JSON.stringify(sent.slice(from).map((x) => x.payload)) ===
    JSON.stringify([...'hola'].map((ch) => [7, ...typedText(ch)])), events(from).join(' '));
}
{ // dead key of a physical keyboard (´ + a): its scancodes only, never also the character as text, whether the browser
  // composes the character (macOS, Linux) or not (Windows)
  const { keyboard: k, from } = await session();
  key(k, 'keydown', 'Quote', { key: 'Dead', keyCode: 222 });
  k.fire('compositionstart', { data: '' });
  k.value = '´';
  k.fire('input', { inputType: 'insertCompositionText', isComposing: true, data: '´' });
  key(k, 'keyup', 'Quote', { key: 'Dead', keyCode: 222, composing: true });
  key(k, 'keydown', 'KeyA', { key: 'á', keyCode: 229, composing: true });
  k.value = 'á';
  k.fire('input', { inputType: 'insertCompositionText', isComposing: true, data: 'á' });
  k.fire('compositionend', { data: 'á' });
  key(k, 'keyup', 'KeyA', { key: 'a', keyCode: 65 });
  tap(k, 'Quote', { key: 'Dead', keyCode: 222 });
  tap(k, 'KeyA', { key: 'á', keyCode: 65 });
  await tick();
  check('dead key: scancodes only', events(from).join(' ') === 'Quote↓ Quote↑ KeyA↓ KeyA↑ Quote↓ Quote↑ KeyA↓ KeyA↑' && k.value === '', events(from).join(' '));
}

// ------------------------------------------------------------ mouse and touch

{ // long press (right click) and the finger drifts 15 px before lifting
  const { canvas: c, from } = await session();
  c.fire('pointerdown', touch(1, 100, 100));
  await new Promise((r) => setTimeout(r, 650));
  c.fire('pointermove', touch(1, 115, 100));
  c.fire('pointerup', touch(1, 115, 100));
  await tick();
  check('touch: long press then a small drift leaves no button pressed', events(from).join(' ') === 'mouse:a000 mouse:2000', events(from).join(' '));
}
{ // one-finger drag, then a second finger
  const { canvas: c, from } = await session();
  c.fire('pointerdown', touch(1, 100, 100));
  c.fire('pointermove', touch(1, 140, 100));
  c.fire('pointerdown', touch(2, 300, 300));
  c.fire('pointerup', touch(2, 300, 300));
  c.fire('pointerup', touch(1, 140, 100));
  await tick();
  check('touch: a second finger ends the drag', !leftHeld(events(from)), events(from).join(' '));
}
{ // touchpad: the fingers move a pointer drawn over the picture (from the desktop's middle), a tap clicks where it is, a
  // tap and then a finger that moves drags, two fingers tapping are the right button; off again, a touch clicks where it is
  const { s, canvas: c, from } = await session();
  const at = (f) => {                                    // the pointer's events since f: [flags, x, y]
    const out = [];
    for (const { payload: p } of sent.slice(f)) {
      if (p[0] !== 1) continue;
      for (let o = 2, i = 0; i < p[1]; i++) {
        const h = p[o], type = h >> 5;
        if (type === 1) out.push([(p[o + 1] | (p[o + 2] << 8)).toString(16), p[o + 3] | (p[o + 4] << 8), p[o + 5] | (p[o + 6] << 8)]);
        o += type === 0 ? 2 : type === 3 ? 1 : type === 4 ? 3 : 7;
      }
    }
    return out;
  };
  s.setTouchpad(true);
  const shown = !s.pad.el.classes.has('hidden') && /translate\(512px, 384px\)/.test(s.pad.el.style.transform);
  c.fire('pointerdown', touch(1, 100, 100));
  c.fire('pointermove', touch(1, 104, 100));             // (a tap's finger moves a little: nothing)
  c.fire('pointermove', touch(1, 130, 100));
  c.fire('pointermove', touch(1, 160, 100));
  c.fire('pointerup', touch(1, 160, 100));
  await tick();
  const moved = at(from), last = moved[moved.length - 1];
  const f1 = sent.length;
  c.fire('pointerdown', touch(1, 300, 300));             // a tap: a click where the pointer is
  c.fire('pointerup', touch(1, 300, 300));
  await tick();
  const clicked = at(f1).filter((e) => e[0] !== '800');
  await new Promise((r) => setTimeout(r, 350));          // (no longer right after a tap)
  const f2 = sent.length;
  c.fire('pointerdown', touch(1, 300, 300));             // two fingers tapping: the right button
  c.fire('pointerdown', touch(2, 340, 300));
  c.fire('pointerup', touch(2, 340, 300));
  c.fire('pointerup', touch(1, 300, 300));
  await tick();
  const right = events(f2);
  await new Promise((r) => setTimeout(r, 350));
  const f3 = sent.length;
  c.fire('pointerdown', touch(1, 300, 300));             // a tap, and a finger that moves at once: a drag
  c.fire('pointerup', touch(1, 300, 300));
  c.fire('pointerdown', touch(1, 300, 300));
  c.fire('pointermove', touch(1, 340, 330));
  c.fire('pointerup', touch(1, 340, 330));
  await tick();
  const dragged = events(f3);
  s.setTouchpad(false);
  const f4 = sent.length;
  c.fire('pointerdown', touch(1, 200, 220));             // off: a touch clicks where it is, as before
  c.fire('pointerup', touch(1, 200, 220));
  await tick();
  const direct = at(f4).filter((e) => e[0] !== '800');
  check('touchpad: a pointer moved by the finger, a tap clicks where it is, a two-finger tap is the right button, tap and drag drags; off, as before', [
    shown, moved.every((e) => e[0] === '800') && last[1] > 560 && last[2] === 384, clicked.every((e) => e[1] === last[1] && e[2] === last[2]) && clicked.map((e) => e[0]).join(' '),
    right.join(' '), dragged.join(' '), direct.map((e) => e.join(',')).join(' '), s.pad.el.classes.has('hidden')].join(' | ')
    === 'true | true | 9000 1000 | mouse:a000 mouse:2000 | mouse:9000 mouse:1000 mouse:9000 mouse:1000 | 9000,200,220 1000,200,220 | true',
    JSON.stringify({ shown, last, clicked, right, dragged, direct }));
}
{ // mouse buttons chorded: Pointer Events send the second button as pointermove
  const { canvas: c, from } = await session();
  c.fire('pointerdown', mouse(0, 1));                    // left
  c.fire('pointermove', mouse(2, 3));                    // + right
  c.fire('pointermove', mouse(0, 2));                    // - left
  c.fire('pointermove', mouse(-1, 2));                   // a plain move
  c.fire('pointerup', mouse(2, 0));                      // - right
  await tick();
  check('mouse: chorded buttons are pressed and released', events(from).join(' ') === 'mouse:9000 mouse:a000 mouse:1000 mouse:2000', events(from).join(' '));
}

// ------------------------------------------------------------ drawing orders

{ // cache bitmap v2 then a MemBlt that draws it (as orders.js emits them)
  const { s, wk } = await session();
  const ctx = new El().getContext();
  s.sctx = ctx;
  wk.onmessage({ data: { t: 'op', cmd: { op: 'cache', id: 1, idx: 5, w: 2, h: 2, px: new Uint32Array(4).fill(0xff0000ff) } } });
  wk.onmessage({ data: { t: 'op', cmd: { op: 'mem', id: 1, idx: 5, x: 10, y: 10, w: 2, h: 2, sx: 0, sy: 0, rop: 0xcc } } });
  wk.onmessage({ data: { t: 'op', cmd: { op: 'mem', id: 1, idx: 5, x: 10, y: 10, w: 2, h: 2, sx: 0, sy: 0, rop: 0xcc } } });
  const put = ctx.calls.find(([k]) => k === 'putImageData'), draw = ctx.calls.find(([k]) => k === 'drawImage');   // (the first time, and the next ones)
  check('orders: a cached bitmap is stored and MemBlt draws it', !ctx.calls.some(([k]) => k === 'fillRect') && put?.slice(2).join() === '10,10,0,0,2,2' && draw && draw[2] === 0 && draw[6] === 10,
    JSON.stringify(ctx.calls.map(([k]) => k)));
}
{ // other ROPs than the plain copy go pixel by pixel within the bounds: MemBlt SRCAND, PatBlt PATINVERT with a pattern
  const { s, wk } = await session();
  const screen = new Pixels(8, 4, 0xff0f0f0f), op = (cmd) => wk.onmessage({ data: { t: 'op', cmd } });
  s.sctx = screen;
  s.bcache.set(65536 + 5, new Pixels(4, 4, 0xff00ff33));
  const hex = () => [...screen.px].map((v) => v.toString(16)).join();
  op({ op: 'mem', id: 1, idx: 5, x: 2, y: 0, w: 4, h: 4, sx: 0, sy: 0, rop: 0x88, clip: { l: 0, t: 0, r: 7, b: 1 } });
  const and = [...screen.px].map((_, i) => (i < 16 && i % 8 >= 2 && i % 8 < 6 ? 0xff000f03 : 0xff0f0f0f));
  check('orders: MemBlt SRCAND on the pixels, within the bounds', screen.px.join() === and.join() && !screen.calls.includes('drawImage'), hex());
  op({ op: 'pattern', x: 0, y: 2, w: 8, h: 2, rows: [0xaa, 0x55, 0xaa, 0x55, 0xaa, 0x55, 0xaa, 0x55], ox: 0, oy: 0, set: 0xffffffff, clear: 0xff000000, rop: 0x5a });
  const xor = and.map((v, i) => (i < 16 || ((i % 8) + (i >> 3)) % 2 ? v : 0xfff0f0f0));
  check('orders: PatBlt PATINVERT with a pattern on the pixels', screen.px.join() === xor.join(), hex());
  screen.calls.length = 0;
  op({ op: 'mem', id: 1, idx: 5, x: 2, y: 0, w: 4, h: 4, sx: 0, sy: 0, rop: 0xcc });
  check('orders: MemBlt SRCCOPY is still a drawImage', screen.calls.join() === 'drawImage', screen.calls.join());
}

// ------------------------------------------------------------ sending, ending, reconnecting

{ // two 40 KB clipboard messages in flight: browsers refuse more than 64 KiB of keepalive bodies (the fetch fails)
  const { s } = await session();
  hold = [];
  const from = sent.length;
  s.sendClip(new Uint8Array(40000));
  s.sendClip(new Uint8Array(40000));
  const ka = sent.slice(from).map((x) => x.keepalive);
  hold.splice(0).forEach((r) => r({ ok: true }));
  hold = null;
  await tick();
  check('send: keepalive stays within 64 KiB in flight', ka.join() === 'true,false' && s.keepalive === 0, ka.join() + ' ' + s.keepalive);
  // the session token goes in a header: in the URL it ended up in the access logs of the web server and proxies
  const r = sent.at(-1);
  check('send: session token in a header, not in the URL', !/[?&]t=/.test(r.url) && r.headers['X-MuDesk-Token'] === 't', r.url);
}
{
  const { s, wk, states } = await session();
  wk.onmessage({ data: { t: 'end', err: 'http 403', end: 'csrf' } });
  check('end: the gateway refusing the stream (web session expired) is told, not retried', states.at(-1) === 'ended:csrf', states.join(' > '));
  s.stop();
}
{ // network cut; the first retry finds the lost session still counted by the gateway
  const { s, wk, states } = await session();
  wk.onmessage({ data: { t: 'end' } });
  await new Promise((r) => setTimeout(r, 1100));
  const w2 = workers.at(-1);
  w2.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode('{"end":"too_many_sessions"}') } });
  w2.onmessage({ data: { t: 'end' } });
  check('reconnect: too_many_sessions while reconnecting is retried', states.at(-1) === 'reconnecting:too_many_sessions', states.join(' > '));
  s.stop();
}
{ // "Disconnect" when the gateway's answer takes longer than the 300 ms wait
  const { s, wk, states } = await session();
  s.stop();
  wk.onmessage({ data: { t: 'end', err: 'aborted' } });
  check('end: disconnecting is not shown as a lost connection', states.at(-1) === 'ended:user', states.join(' > '));
}
{ // the one retry used up, then the "Reconnect" button
  const { s, wk, states } = await session({ retries: 1 });
  wk.onmessage({ data: { t: 'end' } });
  await new Promise((r) => setTimeout(r, 1100));
  workers.at(-1).onmessage({ data: { t: 'end' } });
  s.start();
  await tick();
  check('reconnect: the button starts counting again', states.at(-1) === 'connecting', states.join(' > '));
}

// ------------------------------------------------------------ stream worker

{
  const posted = [], fetch0 = globalThis.fetch;            // (the gateway double is put back at the end)
  globalThis.postMessage = (m) => posted.push(m);
  globalThis.onmessage = null;
  await import('../public/assets/stream-worker.js');
  const run = async (res) => {
    globalThis.fetch = async () => res;
    posted.length = 0;
    await globalThis.onmessage({ data: { url: 'https://gateway.test/rdp.php?a=stream', headers: {}, body: '' } });
    globalThis.onmessage({ data: { cmd: 'stop' } });
    return posted.filter((m) => m.t !== 'bytes');
  };
  const refused = await run({ ok: false, status: 403, json: async () => ({ error: 'csrf' }) });
  check('worker: the gateway refusal reaches the session', refused.at(-1).t === 'end' && refused.at(-1).end === 'csrf', JSON.stringify(refused.at(-1)));

  // a 4 MB frame (an image copied on the remote computer) arriving in 64 KB reads
  const size = 4e6, frame = new Uint8Array(5 + size);
  frame[0] = 4;
  new DataView(frame.buffer).setUint32(1, size, true);
  const reads = [];
  for (let o = 0; o < frame.length; o += 65536) reads.push(frame.slice(o, o + 65536));
  let moved = 0;
  const copyWithin = Uint8Array.prototype.copyWithin;
  Uint8Array.prototype.copyWithin = function (t, s, e) { moved += e - s; return copyWithin.call(this, t, s, e); };
  const got = await run({ ok: true, body: { getReader: () => ({ read: async () => (reads.length ? { value: reads.shift(), done: false } : { done: true }) }) } });
  Uint8Array.prototype.copyWithin = copyWithin;
  check('worker: a big frame is not copied again on every read', got[0].t === 'frame' && got[0].d.length === size && moved < size,
    `${(moved / 1e6).toFixed(0)} MB moved`);

  // what a big frame took is let go of once 10 s went by without another (kept until the session ended before: 2 MB after a
  // whole desktop), not with a big one half come, however long it takes, and what waits then goes with it: every frame whole
  {
    const now0 = Date.now, set0 = Uint8Array.prototype.set, sizes = [];
    let now = now0(), n = 0;
    const big = (size) => { const u = new Uint8Array(5 + size).map((_, i) => i * 7 + n); n++; u[0] = 4; new DataView(u.buffer).setUint32(1, size, true); return u; };
    const a = big(1e6), b = big(300), c = big(300), d = big(5e5), e = big(300), f = big(1e6);
    // [seconds after the one before, bytes]: a in 64 KB reads; small ones for 9.9 s; one more, half of it; its other half with half of d; the rest, 15 s later
    const steps = [...Array.from({ length: 16 }, (_, i) => [0, a.slice(i * 65536, (i + 1) * 65536)]), [5, b], [4.9, b], [0.2, c.slice(0, 100)],
      [1, c.slice(100)], [0, d.slice(0, 3e5)], [15, d.slice(3e5)], [9, e], [2, e], [0, f]];
    Date.now = () => now;
    Uint8Array.prototype.set = function (v, at) { if (at !== undefined) sizes.push(this.length); return set0.call(this, v, at); };   // (each read, put into the buffer)
    const all = await run({ ok: true, body: { getReader: () => ({ read: async () => { if (!steps.length) return { done: true }; const [s, value] = steps.shift(); now += s * 1000; return { value, done: false }; } }) } });
    Uint8Array.prototype.set = set0;
    Date.now = now0;
    const want = [a, b, b, c, d, e, e, f], came = all.filter((m) => m.t === 'frame' && m.type === 4);
    const same = came.length === want.length && came.every((m, i) => m.d.length === want[i].length - 5 && m.d.every((v, k) => v === want[i][k + 5]));
    check('worker: the memory a big frame took is let go of 10 s after, every frame whole', same && sizes.slice(15).join(' ') === '1048576 1048576 1048576 65536 65536 300000 600000 600000 65536 1000005',
      `${same} ${came.length} ${sizes.slice(15).join(' ')}`);
  }

  // a frame length the gateway never sends: -5 as a signed number (the worker spun for ever on it) or 2^31 - 1 (the buffer
  // grew until the tab died) ends the stream with an error, and the request is cancelled
  const broken = async (n) => {
    const u = new Uint8Array(5 + 16);
    u[0] = 4;
    new DataView(u.buffer).setInt32(1, n, true);
    let aborted = false, reads = [u];
    const abort0 = AbortController.prototype.abort;
    AbortController.prototype.abort = function () { aborted = true; return abort0.call(this); };
    const out = await Promise.race([
      run({ ok: true, body: { getReader: () => ({ read: async () => (reads.length ? { value: reads.shift(), done: false } : { done: true }) }) } }),
      new Promise((r) => setTimeout(() => r('hung'), 2000)),
    ]);
    AbortController.prototype.abort = abort0;
    return out === 'hung' ? 'hung' : [out.at(-1)?.t, /frame length/.test(out.at(-1)?.err ?? ''), aborted];
  };
  const negative = await broken(-5), huge = await broken(0x7fffffff);
  check('worker: an impossible frame length ends the stream (no endless loop, no endless buffer)',
    JSON.stringify([negative, huge]) === JSON.stringify([['end', true, true], ['end', true, true]]), JSON.stringify([negative, huge]));

  // bitmaps up to the desktop (100 x 100: 128 x 128 in whole tiles), sent first: 64 x 64 is drawn, 200 x 100 refused
  const bitmap = (w, h) => {
    const len = w * h * 2, u = new Uint8Array(5 + 1 + 4 + 18 + len), dv = new DataView(u.buffer);
    u[0] = 1; dv.setUint32(1, u.length - 5, true); u[5] = 1;                          // frame 1, bitmap update
    [1, 1, 0, 0, w - 1, h - 1, w, h, 16, 0, len].forEach((v, i) => dv.setUint16(6 + (i < 2 ? i * 2 : 4 + (i - 2) * 2), v, true));
    return u;
  };
  const frames = [Uint8Array.of(2, 5, 0, 0, 0, 100, 0, 100, 0, 16), bitmap(64, 64), bitmap(200, 100)];
  const sizes = await run({ ok: true, body: { getReader: () => ({ read: async () => (frames.length ? { value: frames.shift(), done: false } : { done: true }) }) } });
  const seen = sizes.filter((m) => m.t !== 'end').map((m) => m.t === 'log' ? m.msg : m.t).join(' | ');
  check('worker: bitmaps no larger than the desktop', seen === 'frame | rects | bitmap: bad size or depth (200 x 100 at 16 bpp)', seen);

  // the bitmaps of an update go to the page together, 64 at most in a message (one each was half of the page's time on
  // them), in order; those decoded before a broken one still go, before its error
  const many = (n, bad) => {
    const len = 16 * 16 * 2, u = new Uint8Array(5 + 1 + 4 + n * (18 + len)), dv = new DataView(u.buffer);
    u[0] = 1; dv.setUint32(1, u.length - 5, true); u[5] = 1; dv.setUint16(8, n, true);
    for (let i = 0, o = 10; i < n; i++, o += 18 + len) {
      const [w, h] = i === bad ? [200, 100] : [16, 16];
      [i * 16 % 96, 0, i * 16 % 96 + 15, 15, w, h, 16, 0, len].forEach((v, k) => dv.setUint16(o + k * 2, v, true));
    }
    return u;
  };
  const upd = [Uint8Array.of(2, 5, 0, 0, 0, 100, 0, 100, 0, 16), many(150), many(5, 3)];
  const batches = await run({ ok: true, body: { getReader: () => ({ read: async () => (upd.length ? { value: upd.shift(), done: false } : { done: true }) }) } });
  const shape = batches.filter((m) => m.t !== 'end' && m.t !== 'frame').map((m) => (m.t === 'rects' ? m.rects.length + ':' + m.rects.map((r) => r.x).join('.') : m.t)).join(' | ');
  const xs = (n) => Array.from({ length: n }, (_, i) => i * 16 % 96).join('.');
  check('worker: the bitmaps of an update in messages of 64 at most, in order; those before a broken one first',
    shape === `64:${xs(64)} | ${'64:' + Array.from({ length: 64 }, (_, i) => (i + 64) * 16 % 96).join('.')} | 22:${Array.from({ length: 22 }, (_, i) => (i + 128) * 16 % 96).join('.')} | 3:${xs(3)} | log`, shape);

  // ... and about 4 million pixels at most in a message (64 bitmaps of a whole 1920 x 1080 desktop, from a few hundred bytes
  // of update, held 506 MB in the worker before it posted them). Here 10 of half a 2048 x 1024 desktop: past four desktops, none
  const whole = (n) => {
    const u = new Uint8Array(5 + 1 + 4 + n * 18), dv = new DataView(u.buffer);
    u[0] = 1; dv.setUint32(1, u.length - 5, true); u[5] = 1; dv.setUint16(8, n, true);
    for (let i = 0, o = 10; i < n; i++, o += 18) [0, 0, 1023, 1023, 1024, 1024, 32, 0, 0].forEach((v, k) => dv.setUint16(o + k * 2, v, true));
    return u;
  };
  const updWhole = [Uint8Array.of(2, 5, 0, 0, 0, 0, 8, 0, 4, 32), whole(10)];
  const wholes = await run({ ok: true, body: { getReader: () => ({ read: async () => (updWhole.length ? { value: updWhole.shift(), done: false } : { done: true }) }) } });
  const perMsg = wholes.filter((m) => m.t === 'rects' || m.t === 'log').map((m) => m.msg ?? m.rects.length).join(' ');
  check('worker: about 4 million pixels at most in a message of bitmaps, four desktops in an update', perMsg === '4 4 bitmap: too many bitmaps in an update', perMsg);

  // connected again for a guest of a shared session (frame 14): the worker's decoders start anew (a fragment of the old
  // connection is not joined to the new one's), and the page is told
  const f10 = (frag, bytes) => { const u = new Uint8Array(8 + bytes.length); u[0] = 10; new DataView(u.buffer).setUint32(1, 3 + bytes.length, true); u.set([5, frag, 0, ...bytes], 5); return u; };
  const resetRun = async (withReset) => {
    const parts = [f10(2, [7, 7, 7]), ...(withReset ? [Uint8Array.of(14, 0, 0, 0, 0)] : []), f10(1, [9, 9])];
    const out = await run({ ok: true, body: { getReader: () => ({ read: async () => (parts.length ? { value: parts.shift(), done: false } : { done: true }) }) } });
    return out.filter((m) => m.t === 'frame').map((m) => m.type + ':' + [...m.d].join(','));
  };
  const resets = [await resetRun(false), await resetRun(true)];
  check('worker: connected again for a guest: its decoders start anew, and the page is told',
    JSON.stringify(resets) === JSON.stringify([['1:5,7,7,7,9,9'], ['14:', '1:5,9,9']]), JSON.stringify(resets));

  // a recording played (frames with their time, [u32 ms][u8 type][u32 length][payload]): at its pace, times the speed; what
  // comes before `from` at once; paused and played again from the page; its position told, and its end. On the test's own
  // clock (in real time, a busy computer was always late)
  const timed = (list) => {
    const parts = list.map(([ms, json]) => {
      const d = new TextEncoder().encode(json), u = new Uint8Array(9 + d.length), dv = new DataView(u.buffer);
      dv.setUint32(0, ms, true); u[4] = 3; dv.setUint32(5, d.length, true); u.set(d, 9);
      return u;
    });
    parts.push(Uint8Array.of(0, 0, 0, 0, 0, 3, 0, 0, 0, 101, 110, 100));   // the gateway's "end": read whole
    return { ok: true, body: { getReader: () => ({ read: async () => (parts.length ? { value: parts.shift(), done: false } : { done: true }) }) } };
  };
  const playFor = async (o, during) => {
    globalThis.fetch = async () => timed([[0, '{"a":0}'], [100, '{"a":100}'], [200, '{"a":200}']]);
    posted.length = 0;
    const clock = testClock({ now: true });
    const t0 = performance.now(), at = [];
    const seen = new Proxy(posted, { set: (a, k, v) => { if (v?.t === 'frame') at.push(Math.round(performance.now() - t0)); a[k] = v; return true; } });
    globalThis.postMessage = (m) => seen.push(m);
    const done = globalThis.onmessage({ data: { url: 'https://gateway.test/rdp.php?a=replay', headers: {}, body: '', timed: true, ...o } });
    await during?.(clock);
    let over = false;
    done.then(() => { over = true; });
    for (let i = 0; i < 300 && !over; i++) await clock.advance(10);   // (a worker that never ends: said, not waited for)
    const ended = Math.round(performance.now() - t0);
    globalThis.onmessage({ data: { cmd: 'stop' } });
    clock.restore();
    globalThis.postMessage = (m) => posted.push(m);
    return { at, ended, end: posted.filter((m) => m.t === 'pos').at(-1) };
  };
  const normal = await playFor({ from: 0, speed: 1 }), fast = await playFor({ from: 0, speed: 4 }), jump = await playFor({ from: 150, speed: 1 });
  const paused = await playFor({ from: 0, speed: 1 }, async (clock) => {
    await clock.advance(20);
    globalThis.onmessage({ data: { cmd: 'pause' } });
    await clock.advance(300);
    globalThis.onmessage({ data: { cmd: 'play' } });
  });
  const stopped = await playFor({ from: 0, speed: 1 }, async (clock) => {
    await clock.advance(20);
    globalThis.onmessage({ data: { cmd: 'pause' } });
    globalThis.onmessage({ data: { cmd: 'stop' } });   // the page left the player while paused
  });
  check('worker: a recording stopped while paused ends at once (its worker went on for ever)', stopped.at.length === 1 && stopped.ended < 500, JSON.stringify(stopped));
  check('worker: a recording at its pace (times the speed), from a point at once, paused and played again; its end told',
    [normal, fast, jump, paused].map((x) => x.at.join()).join(' | ') === '0,100,200 | 0,25,50 | 0,0,50 | 0,400,500' && normal.end?.done === true && normal.end?.ms === 200,
    JSON.stringify({ normal, fast, jump, paused }));

  // made into a video: as fast as it goes; a picture asked for (at the time of the last thing drawn, 1/15 s after the one
  // before at least, the first at 0) before a frame when something was drawn since, the next frames only once the page took
  // it; each frame with its time; the last picture at the end. Played from a point: its sound left out up to there, not its
  // formats
  const recStream = (list) => {
    const parts = list.map(([ms, type, d]) => {
      const u = new Uint8Array(9 + d.length), dv = new DataView(u.buffer);
      dv.setUint32(0, ms, true); u[4] = type; dv.setUint32(5, d.length, true); u.set(d, 9);
      return u;
    });
    parts.push(Uint8Array.of(0, 0, 0, 0, 0, 3, 0, 0, 0, 101, 110, 100));
    return { ok: true, body: { getReader: () => ({ read: async () => (parts.length ? { value: parts.shift(), done: false } : { done: true }) }) } };
  };
  const rec = [[0, 2, Uint8Array.of(0, 4, 0, 3, 16)], [10, 1, Uint8Array.of(5)], [20, 7, Uint8Array.of(87, 0, 0, 1, 2)], [25, 32, Uint8Array.of(1, 2)],
    [30, 15, Uint8Array.of(1, 0, 2, 0)], [200, 1, Uint8Array.of(5)], [210, 3, new TextEncoder().encode('{}')], [215, 7, Uint8Array.of(70, 91, 93)], [216, 32, Uint8Array.of(3, 4)]];
  const videoRun = async (o) => {
    globalThis.fetch = async () => recStream(rec);
    const seen = [];
    globalThis.postMessage = (m) => {
      if (m.t === 'frame') seen.push(`f${m.type}@${m.ms}`);
      if (m.t === 'cap') {
        seen.push(`cap@${Math.round(m.ms)}`);
        setTimeout(() => { seen.push('ack'); globalThis.onmessage({ data: { cmd: 'ack' } }); }, 30);   // (the page takes a while)
      }
      if (m.t === 'pos' && m.done) { seen.push('done'); ms = Math.round(performance.now() - t0); }
    };
    const tc = testClock({ now: true }), t0 = performance.now();   // (its own clock: the acks' 90 ms, and none of the recording's pace)
    let ms = -1;
    globalThis.onmessage({ data: { url: 'https://gateway.test/rdp.php?a=replay', headers: {}, body: '', timed: true, ...o } });
    await tc.advance(3000);
    tc.restore();
    globalThis.onmessage({ data: { cmd: 'stop' } });
    globalThis.postMessage = (m) => posted.push(m);
    return { seen, ms };
  };
  const vid = await videoRun({ from: 0, speed: 1, exp: true });
  const fromPoint = (await videoRun({ from: 100, speed: 1 })).seen.filter((x) => x.startsWith('f7') || x.startsWith('f32'));
  check('worker: a recording made into a video at once, its pictures asked for in time and waited for (not for sound or the microphone), each frame with its time; played from a point its sound and microphone left out up to there',
    vid.seen.join() === 'f2@0,cap@0,ack,f1@10,f7@20,f32@25,f15@30,cap@67,ack,f1@200,cap@200,ack,f3@210,f7@215,f32@216,done'
      && vid.ms === 90 && fromPoint.join() === 'f7@215,f32@216', JSON.stringify({ vid, fromPoint }));

  // a recording's drawing goes with its time (the page measures by it what it draws in a second, however fast it is played),
  // and a pointer of 256 colours with the palette of then
  {
    const at = (ms, type, ...d) => { const u = new Uint8Array(9 + d.length), v = new DataView(u.buffer); v.setUint32(0, ms, true); u[4] = type; v.setUint32(5, d.length, true); u.set(d, 9); return u; };
    const pal = Array.from({ length: 768 }, (_, i) => i & 255);
    const parts = [at(5, 2, 0, 4, 0, 3, 8), at(10, 1, 2, 0, 0, 0, 1, 0, 0, ...pal), at(20, 1, 0, 1, 0, 0x09, 0x0a, 0x1f, 0, 0, 0, 0, 5, 0, 5, 0, 7),
      at(30, 1, 1, 1, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 0, 1, 0, 8, 0, 0, 0, 4, 0, 1, 2, 3, 4), at(40, 1, 11, 8, 0, 0, 0, 0, 0, 0, 0, 1, 0, 1, 0, 2, 0, 2, 0, 0, 0, 9, 0), at(50, 0, 101, 110, 100)];
    const got = [];
    const pm0 = globalThis.postMessage;
    globalThis.postMessage = (m) => got.push(m);
    globalThis.fetch = async () => ({ ok: true, body: { getReader: () => ({ read: async () => (parts.length ? { value: parts.shift(), done: false } : { done: true }) }) } });
    await globalThis.onmessage({ data: { url: 'https://gateway.test/rdp.php?a=replay', headers: {}, body: '', timed: true, from: 0, speed: 100 } });
    globalThis.postMessage = pm0;
    const times = got.filter((m) => ['ops', 'rects', 'frame'].includes(m.t)).map((m) => `${m.t}@${m.ms}`).join(), ptr = got.find((m) => m.pal);
    check('worker: what a recording draws goes with its time; a pointer of 256 colours with its palette', times === 'frame@5,ops@20,rects@30,frame@40' && ptr?.pal.length === 256 && ptr.d[0] === 11 && ptr.ms === 40,
      JSON.stringify({ times, ptr: ptr && [ptr.pal.length, ptr.ms], logs: got.filter((m) => m.t === 'log') }));
  }

  const tile = (() => {                                  // (an update of a 64 x 64 bitmap of one colour, 200 times)
    const one = Uint8Array.from([0, 0, 0, 0, 63, 0, 63, 0, 64, 0, 64, 0, 16, 0, 1, 4, 5, 0, 0xf3, 0, 16, 1, 0]), u = new Uint8Array(5 + 5 + 200 * one.length);
    u[0] = 1; new DataView(u.buffer).setUint32(1, u.length - 5, true); u[5] = 1; new DataView(u.buffer).setUint16(8, 200, true);
    for (let i = 0; i < 200; i++) u.set(one, 10 + i * one.length);
    return u;
  })();
  const size6 = new Uint8Array(10); size6.set([2, 5, 0, 0, 0, 128, 7, 56, 4, 16]);
  // a page held (it answers no mark), over HTTP, and a server that never stops: the answer is read on, up to 576 MB. Drawing
  // again, what waited goes first and the answer is taken meanwhile, one byte for each four: never nobody at it (before, none
  // until all of it was drawn, and the web server ended the session), and what waits only gets less, in pieces of 20 bytes
  // too; held again halfway, up to 576 MB again and no more. (The same piece given again and again: none of it really held)
  const held9 = async (len, most, again = 0) => {
    const piece = new Uint8Array(len), first = [size6, ...Array(100).fill(tile)], tc = testClock(), out = [];
    piece[0] = 4; new DataView(piece.buffer).setUint32(1, len - 5, true);
    let took = 0, drew = 0, mark = 0, answers = false, alone = 0, longest = 0, peak = 0, ended = null;
    globalThis.fetch = async () => ({ ok: true, body: { getReader: () => ({ read: async () => {
      if (first.length) return { value: first.shift(), done: false };
      if (took === most) { await new Promise((r) => { ended = r; }); return { done: true }; }
      alone = 0;
      if (++took === again) first.push(...Array(100).fill(tile));
      peak = Math.max(peak, took - drew);
      return { value: piece, done: false };
    } }) } });
    const answer = () => globalThis.onmessage({ data: { cmd: 'mark', at: mark } });
    globalThis.postMessage = (m) => {
      if (m.t === 'frame' && m.type === 4) {
        drew++;
        if (took - drew > 1) longest = Math.max(longest, ++alone);
        if (drew === again - 1) answers = false;         // (held again here, with the bitmaps after it)
      }
      for (const op of m.ops || []) if (op.op === 'mark') { mark = op.at; if (answers) queueMicrotask(answer); }
    };
    const session = globalThis.onmessage({ data: { url: 'https://gateway.test/rdp.php?a=stream', headers: {}, body: '' } });
    for (let i = 0; i < (again ? 2 : 1); i++) {
      await tc.advance(4900);
      const before = took;
      await tc.advance(200);
      out.push(before, took - drew);                     // taken before 5 s of it, and what waits then
      alone = longest = 0;
      answers = true;
      answer();
    }
    while (!ended) await tc.advance(0);
    out.push(longest, peak, took - drew);                // drawn in a row with nobody at the answer, the most that waited, what is left
    ended();
    await session;
    tc.restore();
    globalThis.onmessage({ data: { cmd: 'stop' } });
    globalThis.postMessage = (m) => posted.push(m);
    return out;
  };
  const late9 = { big: await held9(1 << 20, 800), small: await held9(2048, 400000), again: await held9(1 << 20, 900, 100) };
  check('worker: a page held over HTTP that draws again: what waited first, the answer taken meanwhile, a byte for each four; held again halfway, up to 576 MB again',
    JSON.stringify([late9.big, late9.again]) === '[[0,576,4,577,0],[0,575,601,576,4,577,0]]' && late9.small[0] === 0 && Math.abs(late9.small[1] - 235930) < 200
      && late9.small[2] <= 4 && late9.small[3] - late9.small[1] < 50 && late9.small[4] === 0, JSON.stringify(late9));   // (of 2,560 bytes each, what the bitmaps take besides)

  // the WebSocket service, when the page found it: the session's request as its first message ({csrf, body}), the frames
  // from its binary messages as over HTTP, the input and the token sent on it, the end as over HTTP; a refusal before the
  // frames (a text message) ends the session with it; a service that does not open: HTTP at once
  const sockets = [];
  let wsMode = 'ok', fetched = 0;
  globalThis.WebSocket = class {
    constructor(url) {
      Object.assign(this, { url, sent: [], readyState: 0, mode: wsMode });
      sockets.push(this);
      setTimeout(() => (this.mode === 'fail' ? this.onerror?.() : (this.readyState = 1, this.onopen?.())), 0);
    }
    send(d) { this.sent.push(d); }
    close() { if (this.readyState !== 3) { this.readyState = 3; this.onclose?.(); } }
  };
  const wsStart = () => globalThis.onmessage({ data: { url: 'https://gateway.test/rdp.php?a=stream', ws: 'wss://gateway.test/ws', headers: { 'X-CSRF': 'k' },
    body: JSON.stringify({ c: 'c1', sid: 's1' }) } });
  posted.length = 0;
  const w1 = wsStart();
  await tick(); await tick();
  const s1 = sockets.at(-1), state = new TextEncoder().encode('{"token":"tk"}'), f = new Uint8Array(5 + state.length);
  f[0] = 3; new DataView(f.buffer).setUint32(1, state.length, true); f.set(state, 5);
  s1.onmessage({ data: f.slice(0, 3).buffer });                  // (a frame in two messages, as the service passes reads on)
  s1.onmessage({ data: f.slice(3).buffer });
  await tick();
  globalThis.onmessage({ data: { cmd: 'token', token: 'tk' } });
  globalThis.onmessage({ data: { cmd: 'send', body: Uint8Array.of(0, 0, 0, 0, 1, 0) } });
  s1.close();
  await w1;
  const viaWs = [s1.url, s1.sent[0], s1.sent[1], [...(s1.sent[2] || [])].join(), posted.map((m) => m.t).join(), posted.find((m) => m.t === 'frame')?.type, posted.at(-1).err, posted.at(-1).end];
  posted.length = 0;
  const w2 = wsStart();
  await tick(); await tick();
  sockets.at(-1).onmessage({ data: '{"error":"csrf"}' });
  await w2;
  const wsRefused = [posted.at(-1).t, posted.at(-1).end];
  posted.length = 0;
  wsMode = 'fail';
  globalThis.fetch = async () => { fetched++; return { ok: false, status: 403, json: async () => ({ error: 'auth' }) }; };
  await wsStart();
  const wsFallback = [fetched, posted.some((m) => m.t === 'transport'), posted.at(-1).end];
  // one that opens and closes before its first frame, with no word: this time over HTTP (it was tried again and again on
  // the service); stopped while it opens: closed, no session goes on, no request
  posted.length = 0;
  wsMode = 'ok';
  fetched = 0;
  const w3 = wsStart();
  await tick(); await tick();
  sockets.at(-1).close();
  await w3;
  const wsEmpty = [fetched, posted.filter((m) => m.t === 'transport').map((m) => m.ws).join(), posted.at(-1).end];
  posted.length = 0;
  fetched = 0;
  const w4 = wsStart();
  globalThis.onmessage({ data: { cmd: 'stop' } });   // (before the socket opens)
  await tick(); await tick();
  const over = await Promise.race([w4.then(() => true), new Promise((r) => setTimeout(() => r(false), 300))]);   // (it went on, waiting)
  const wsStopped = [over, fetched, sockets.at(-1).readyState, posted.some((m) => m.t === 'transport'), posted.at(-1)?.t];
  // what the page sends on its lane is out until it leaves the socket, but for the last 64 KB, in order; the keys never
  // counted; a socket closed, not sent. (Before, the worker did not look: 146 MB waited in a browser's socket)
  posted.length = 0;
  const w5 = wsStart();
  await tick(); await tick();
  const s5 = sockets.at(-1), told = () => posted.filter((m) => m.t === 'laneOut').map((m) => m.ok).join(), own = [];
  s5.bufferedAmount = 0;
  s5.send = (d) => { s5.bufferedAmount += d.length; };
  const lane5 = (n, lane = true) => globalThis.onmessage({ data: { cmd: 'send', body: new Uint8Array(n), lane } });
  const looked = async () => { await new Promise((r) => setTimeout(r, 30)); own.push(told()); posted.length = 0; };
  lane5(50000);                                          // small: at once
  own.push(told()); posted.length = 0;
  lane5(1000000);
  lane5(20, false);
  lane5(1000000);
  await looked();
  s5.bufferedAmount = 1000000 + 65536;                   // (the first one left)
  await looked();
  s5.bufferedAmount = 65536;
  await looked();
  lane5(1000000);
  s5.close();
  await w5;
  await looked();
  lane5(10);
  await looked();
  check('worker: a message of the lane through the service is out until it leaves the socket', JSON.stringify(own) === '["true","","true","true","false","false"]', JSON.stringify(own));

  // the page far behind (it answers no mark), a WebSocket goes on giving: past 576 MB not read yet, closed, as a network
  // cut (past 128, sound or a file alone, with the drawing stopped, cut a session that 1.5.0 kept)
  posted.length = 0;
  const w6 = wsStart();
  await tick(); await tick();
  const s6 = sockets.at(-1);
  s6.onmessage({ data: size6.buffer });
  for (let i = 0; i < 200; i++) s6.onmessage({ data: tile.slice().buffer });
  await tick();
  const drawnThen = posted.filter((m) => m.t === 'rects').length, chunk = new ArrayBuffer(16 << 20);
  let took = 0;
  while (s6.readyState !== 3 && took < 40) { s6.onmessage({ data: chunk }); took++; }
  const held6 = [took, posted.filter((m) => m.t === 'log').map((m) => m.msg).join()];
  globalThis.onmessage({ data: { cmd: 'mark', at: Infinity } });
  await Promise.race([w6, new Promise((r) => setTimeout(r, 1000))]);
  held6.push(posted.at(-1).t, posted.at(-1).err, posted.at(-1).end);
  check('worker: what a WebSocket gives while the page is behind kept to 576 MB, then closed as a network cut', drawnThen > 0 && JSON.stringify(held6) === '[36,"stream: 576 MB waiting to be drawn","end",null,null]', JSON.stringify({ drawnThen, held6 }));
  // ... and with 64 MB the worker itself asks the server not to draw (the page may be held by a dialog), out of order, again
  // with each 16 MB more (a server that goes on: closed at 576 MB all the same); the input goes on meanwhile. All of it read,
  // the page is told, and what waits is counted anew. A page without the session's token (a guest's) asks nothing: above
  const hold7 = async (pieces, more) => {
    posted.length = 0;
    const w7 = wsStart();
    await tick(); await tick();
    const s7 = sockets.at(-1), n7 = s7.sent.length, out = () => s7.sent.slice(n7).map((m) => (typeof m === 'string' ? m : [...m].join()));
    globalThis.onmessage({ data: { cmd: 'token', token: 'tk', url: 'https://gateway.test/rdp.php?a=send&sid=s1' } });
    const chunk7 = new Uint8Array(16 << 20);             // (a keep-alive of 16 MB: nothing to draw)
    chunk7[0] = 6; new DataView(chunk7.buffer).setUint32(1, chunk7.length - 5, true);
    const said = [];
    for (let i = 0; i < pieces && s7.readyState !== 3; i++) { s7.onmessage({ data: chunk7.buffer }); said.push(out().length); }
    globalThis.onmessage({ data: { cmd: 'send', body: Uint8Array.of(0, 0, 0, 0, 1, 7) } });
    said.push(out().at(-1), [...new Set(out().slice(1, -1))].join('|'), posted.some((m) => m.t === 'caught'), s7.readyState);
    globalThis.onmessage({ data: { cmd: 'mark', at: Infinity } });
    await new Promise((r) => setTimeout(r, 200));
    said.push(posted.filter((m) => m.t === 'caught').length);
    if (more) { for (let i = 0; i < 6; i++) s7.onmessage({ data: chunk7.slice().buffer }); await new Promise((r) => setTimeout(r, 200)); said.push(posted.filter((m) => m.t === 'caught').length); }
    globalThis.onmessage({ data: { cmd: 'stop' } });
    await Promise.race([w7, new Promise((r) => setTimeout(r, 1000))]);
    return said;
  };
  const few7 = await hold7(3), many7 = await hold7(6, true), deaf7 = await hold7(50);   // (the first piece already with the reader; the 1 of each: the token)
  check('worker: with 64 MB unread the server asked not to draw, again with each 16 MB more, the input going on; all read, the page told',
    JSON.stringify([few7, many7]) === JSON.stringify([[1, 1, 1, '0,0,0,0,1,7', '', false, 1, 0], [1, 1, 1, 1, 2, 3, '0,0,0,0,1,7', '255,255,255,255,3,0', false, 1, 1, 2]])
      && deaf7.slice(0, 37).join() === [1, 1, 1, ...Array.from({ length: 34 }, (_, i) => i + 1)].join() && deaf7.slice(-2).join() === '3,0', JSON.stringify({ few7, many7, deaf7 }));
  // ... while the gateway records the session, or a guest watches, with 512 MB (before, its recording stood still with 64): by what the gateway says as it comes, however it is cut in
  // messages, not once what waits before it is read; one made in the page does not count (nor once connected again), nor what the server writes in a
  // picture; a guest who leaves with more than 64 MB waiting: asked at once, not closed, and never past 576 whoever comes and
  // goes. Pieces of 20 bytes count by what they take. (The same 16 MB given again and again: none of it is really held)
  const far8 = async (...steps) => {
    posted.length = 0;
    const w8 = wsStart();
    await tick(); await tick();
    const s8 = sockets.at(-1), asked = () => s8.sent.filter((m) => typeof m !== 'string' && m[4] === 3 && m[5] === 0).length, said = [];
    globalThis.onmessage({ data: { cmd: 'token', token: 'tk', url: 'https://gateway.test/rdp.php?a=send&sid=s1' } });
    s8.onmessage({ data: size6.buffer.slice() });        // (the reader has this one; what comes after it, all at once, waits)
    const of = (type, d) => { const f = new Uint8Array(5 + d.length); f[0] = type; new DataView(f.buffer).setUint32(1, d.length, true); f.set(d, 5); return f; };
    const mb16 = of(6, new Uint8Array((16 << 20) - 5));
    for (const x of steps) {                             // [type, text, cut in two at]: a frame; n: that many pieces of 16 MB; [n, 20]: of 20 bytes
      const a0 = asked(), [most, piece] = typeof x === 'number' ? [x, mb16] : [x[0], of(6, new Uint8Array(15))];
      if (typeof x[1] === 'string') {
        const [type, text, cut = 0] = x, f = of(type, new TextEncoder().encode(text));
        for (const part of cut ? [f.slice(0, cut), f.slice(cut)] : [f]) s8.onmessage({ data: part.buffer });
        if (asked() > a0) said.push('asked');
        continue;
      }
      let n = 0, first = 0;                              // pieces given until closed; the one the server was first asked at
      while (n < most && s8.readyState !== 3) { s8.onmessage({ data: piece.buffer }); n++; first ||= asked() > a0 ? n : 0; }
      said.push([n, first]);
    }
    said.push(s8.readyState === 3 ? posted.filter((m) => m.t === 'log').map((m) => parseInt(m.msg.slice(8), 10)).join() : 'open');
    globalThis.onmessage({ data: { cmd: 'stop' } });
    await Promise.race([w8, new Promise((r) => setTimeout(r, 1000))]);
    return said;
  };
  const policy = [3, '{"recording":true,"record_by":"policy"}'], come = [3, '{"viewers":1,"area":[]}'], gone = [3, '{"viewers":0}'];
  const inPage = [3, '{"recording":true,"record_by":"owner","record_video":1}'], again = [3, '{"connected":true,"recording":true}'];
  const far = {
    none: await far8(99), recorded: await far8(policy, again, 99), page: await far8(inPage, again, 99),
    ended: await far8(policy, [3, '{"recording":false,"record_error":"record_failed"}'], 99), guest: await far8(come, 99),
    comes: await far8(6, [...come, 3], 99), cut: await far8(6, [...come, 9], 99), leaves: await far8(come, 20, gone, 99),
    forged: await far8([1, '\0\0\0' + String.fromCharCode(3, 12, 0, 0, 0) + '{"viewers":1}'], [8, '{"viewers":1}'], 99),
    small: await far8([150000, 20]), turns: await far8(come, 30, ...Array(20).fill([gone, 1, come, 1]).flat()),
  };
  const far0 = { none: [[36, 4], '576'], recorded: [[36, 32], '576'], page: [[36, 4], '576'], ended: [[36, 4], '576'], guest: [[36, 32], '576'],
    comes: [[6, 4], [30, 26], '576'], cut: [[6, 4], [30, 26], '576'], leaves: [[20, 0], 'asked', [16, 1], '576'], forged: [[36, 4], '576'],
    small: [[150000, 126145], 'open'] };
  check('worker: recorded by the gateway, or with a guest watching: the server asked not to draw with 512 MB, not with 64; closed past 576 whoever watches; what the gateway says taken as it comes',
    Object.entries(far0).every(([k, v]) => JSON.stringify(far[k]) === JSON.stringify(v)) && far.turns.at(-1) === '576' && far.turns.slice(0, -1).reduce((n, x) => n + (x[0] | 0), 0) === 36, JSON.stringify(far));
  delete globalThis.WebSocket;
  check('worker: through the WebSocket service the request first, the frames as over HTTP (also cut across messages), the token and the input on it, the end as over HTTP; refused before the frames: said; a service that does not open: HTTP at once; one closed before its first frame: HTTP that time; stopped while it opens: nothing goes on',
    JSON.stringify(viaWs) === JSON.stringify(['wss://gateway.test/ws', '{"csrf":"k","body":{"c":"c1","sid":"s1"}}', '{"token":"tk"}', '0,0,0,0,1,0', 'transport,frame,end', 3, null, undefined])
      && JSON.stringify(wsRefused) === '["end","csrf"]' && JSON.stringify(wsFallback) === '[1,false,"auth"]'
      && JSON.stringify(wsEmpty) === '[1,"true,false","auth"]' && JSON.stringify(wsStopped) === '[true,0,3,false,"end"]', JSON.stringify({ viaWs, wsRefused, wsFallback, wsEmpty, wsStopped }));
  globalThis.fetch = fetch0;
}

{
  // a session through the WebSocket service (its worker said so): the worker is given the service's address with the
  // request; the input token, the keys and the lane's messages go to the worker, no request to the gateway; without the
  // service, as always
  const container = new El(), canvas = new El(), keyboard = new El();
  const s = new RdpSession({ container, canvas, keyboard, conn: { id: 'c', resize: 'fit' }, csrf: 'x', retries: 3, onState: () => {}, ws: 'ws' });
  s.start();
  await tick();
  const wk = workers.at(-1), first = wk.msgs.find((m) => m.url);
  const status = (j) => wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  wk.onmessage({ data: { t: 'transport', ws: true } });
  status({ token: 't' });
  status({ connected: true });
  await tick();
  const n0 = sent.length;
  tap(keyboard, 'KeyA');
  await tick();
  s.sendCam(new Uint8Array(10), 4);
  await tick();
  const toWorker = wk.msgs.slice(1).map((m) => m.cmd + (m.cmd === 'send' ? ':' + m.body[4] : m.cmd === 'token' ? ':' + m.token : ''));
  check('a session through the WebSocket service: the worker given its address; the token, the keys and the lane\'s messages to the worker, no request to the gateway',
    first.ws === 'wss://gateway.test/ws' && first.url === 'https://gateway.test/rdp.php?a=stream' && sent.length === n0
      && toWorker.includes('token:t') && toWorker.includes('send:1') && toWorker.includes('send:18') && s.inflight === 0,
    JSON.stringify({ ws: first.ws, toWorker, fetched: sent.length - n0, inflight: s.inflight }));
  s.stop();
}

// several screens: each window shows its remote monitor whole and in proportion; full screen on its screen, 1:1 (before,
// stretched to the window: squashed in a window that was not full screen)
{
  const { s, canvas } = await session();
  s.setMonitors([{ vx: 0, vy: 0, w: 1920, h: 1080, primary: true }, { vx: 1920, vy: 0, w: 1280, h: 1024, primary: false }], 0);
  const main = [canvas.style.width, canvas.style.height];   // in a 1024 x 768 window
  const listeners = {}, win = { innerWidth: 500, innerHeight: 700, addEventListener: (t, f) => { listeners[t] = f; } };
  const other = new El();
  other.ownerDocument = { defaultView: win };
  s.addView(other, new El(), 1);
  const small = [other.style.width, other.style.height];
  Object.assign(win, { innerWidth: 1280, innerHeight: 1024 });   // that window full screen on its 1280 x 1024 screen
  listeners.resize?.();
  check('several screens: each window shows its monitor whole and in proportion, 1:1 in full screen',
    JSON.stringify([main, small, [other.style.width, other.style.height]]) === '[["1024px","576px"],["500px","400px"],["1280px","1024px"]]',
    JSON.stringify([main, small, [other.style.width, other.style.height]]));
}

// several monitors: each one the size of the window that shows it, through Display Control (message 13, applied once the
// server takes it), in the same arrangement; and a drag out of a window onto the other screen lands where the pointer is
// (that window keeps the pointer: its screen position finds the window under it). Before, the monitors kept the size of
// the screens (black margins in windows not full screen) and this window's scale was carried on past its edge.
{
  const { s, canvas, wk } = await session({ conn: { id: 'c', resize: 'dynamic' } });
  s.setMonitors([{ vx: 0, vy: 0, w: 1920, h: 1080, primary: true }, { vx: 1920, vy: 0, w: 1920, h: 1080, primary: false }], 0);
  const win = { innerWidth: 1000, innerHeight: 700, mozInnerScreenX: 1920, mozInnerScreenY: 0, addEventListener() {} };
  const other = new El();
  other.ownerDocument = { defaultView: win };
  s.addView(other, new El(), 1);
  const from = sent.length;
  wk.onmessage({ data: { t: 'frame', type: 5, d: new Uint8Array(0) } });   // Display Control is there
  await tick();
  const asked = sent.slice(from).map((x) => x.payload).find((p) => p[0] === 13);
  const layout = asked && JSON.parse(new TextDecoder().decode(new Uint8Array(asked.slice(1))));
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([2024 & 255, 2024 >> 8, 768 & 255, 768 >> 8, 32]) } });   // taken: 2024 x 768
  const sizes = [[canvas.width, canvas.height], [other.width, other.height], s.mons.map((m) => [m.x, m.y])];
  Object.assign(globalThis, { mozInnerScreenX: 0, mozInnerScreenY: 0 });
  const n = sent.length;
  canvas.fire('pointermove', { pointerId: 1, pointerType: 'mouse', clientX: 1224, clientY: 300, screenX: 2420, screenY: 300, button: -1, buttons: 1 });
  await tick();
  const moves = [];
  for (const { payload: p } of sent.slice(n)) {
    if (p[0] !== 1) continue;
    for (let o = 2, i = 0; i < p[1]; i++) {
      const type = p[o] >> 5;
      if (type === 1) moves.push([p[o + 3] | (p[o + 4] << 8), p[o + 5] | (p[o + 6] << 8)]);
      o += type === 0 ? 2 : type === 3 ? 1 : type === 4 ? 3 : 7;
    }
  }
  delete globalThis.mozInnerScreenX;
  delete globalThis.mozInnerScreenY;
  check('several monitors: each the size of its window (Display Control), the new layout once taken; a drag onto the other screen lands under the pointer',
    JSON.stringify(layout) === '[[0,0,1024,768,1],[1024,0,1000,700,0]]' && JSON.stringify(sizes) === '[[1024,768],[1000,700],[[0,0],[1024,0]]]'
    && JSON.stringify(moves.at(-1)) === '[1524,300]', JSON.stringify({ layout, sizes, moves }));
}

// several screens: a screen is a remote monitor only while its window is open, in any resize mode. At the start the session
// has this window's monitor alone (a plain one-monitor connection); a window opened adds its monitor (Display Control,
// applied once the server takes it; input there waits for it), a window closed removes it (one monitor: the plain resize).
{
  const { s, canvas, wk } = await session();             // resize "fit": monitors the size of the screens
  s.setMonitors([{ vx: 0, vy: 0, w: 1920, h: 1080, primary: true }, { vx: 1920, vy: 0, w: 1280, h: 1024, primary: false }], 0);
  const alone = s.mons.map((m) => [m.i, m.w, m.h]);
  wk.onmessage({ data: { t: 'frame', type: 5, d: new Uint8Array(0) } });   // Display Control is there
  await tick();
  const own = (from) => sent.slice(from).filter((x) => String(x.url).includes(`sid=${s.sid}`)).map((x) => x.payload);   // (not an earlier test's, late)
  const n0 = sent.length;
  const win = { innerWidth: 1280, innerHeight: 1024, addEventListener() {} };
  const other = new El();
  other.ownerDocument = { defaultView: win };
  s.addView(other, new El(), 1);
  await tick();
  other.fire('pointermove', { pointerId: 1, pointerType: 'mouse', clientX: 10, clientY: 10, button: -1, buttons: 0 });   // not taken yet
  await tick();
  const asked = own(n0);
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([3200 & 255, 3200 >> 8, 1080 & 255, 1080 >> 8, 32]) } });   // taken
  const both = s.mons.map((m) => [m.i, m.x, m.y, m.w, m.h]);
  const n1 = sent.length;
  s.removeView(other);
  await tick();
  const removed = own(n1);
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([1920 & 255, 1920 >> 8, 1080 & 255, 1080 >> 8, 32]) } });
  const after = s.mons.map((m) => [m.i, m.w, m.h]);
  check('several screens: a remote monitor only for the screens whose window is open, added and removed as windows open and close',
    JSON.stringify(alone) === '[[0,1920,1080]]' && asked.length === 1 && asked[0][0] === 13
    && new TextDecoder().decode(new Uint8Array(asked[0].slice(1))) === '[[0,0,1920,1080,1],[1920,0,1280,1024,0]]'
    && JSON.stringify(both) === '[[0,0,0,1920,1080],[1,1920,0,1280,1024]]'
    && JSON.stringify(removed) === JSON.stringify([[2, 1920 & 255, 1920 >> 8, 1080 & 255, 1080 >> 8]]) && JSON.stringify(after) === '[[0,1920,1080]]',
    JSON.stringify({ alone, asked, both, removed, after }));
}

// one screen, the window resized while connecting (Firefox goes to full screen with the click on Connect, the request had
// gone with the window's size before it): the remote desktop follows once connected. Before, that check was dropped and
// the desktop stayed at the first size, shown enlarged with black margins, until the window changed again
{
  const container = new El(), canvas = new El(), keyboard = new El();
  Object.assign(container, { width: 1280, height: 843 });
  const RO = globalThis.ResizeObserver;
  let resized = null;
  globalThis.ResizeObserver = class { constructor(f) { resized = f; } observe() {} disconnect() {} };
  const s = new RdpSession({ container, canvas, keyboard, conn: { id: 'c', resize: 'dynamic' }, csrf: 'x', retries: 3, onState: () => {} });
  globalThis.ResizeObserver = RO;
  const clock = testClock();
  s.start();
  await tick();
  const wk = workers.at(-1), sizeOf = (w) => { const b = JSON.parse(w.msgs.find((m) => m.body)?.body || '{}'); return [b.w, b.h]; };
  const first = sizeOf(wk);
  Object.assign(container, { width: 1920, height: 1080 });   // full screen, while connecting
  resized();
  await clock.advance(450);
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify({ token: 't' })) } });   // its session id
  await clock.advance(700);
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([1280 & 255, 1280 >> 8, 843 & 255, 843 >> 8, 32]) } });   // the server's: as asked
  await clock.advance(1800);                             // (checked; no Display Control yet: connected again with that size)
  const quit = wk.msgs.some((m) => m.cmd === 'stop');
  wk.onmessage({ data: { t: 'end' } });
  await tick();
  const again = workers.at(-1) === wk ? null : sizeOf(workers.at(-1));
  s.stop();
  clock.restore();
  check('one screen: a window resized while connecting (full screen with the click on Connect) gets a desktop of its new size once connected',
    JSON.stringify(first) === '[1280,843]' && quit && JSON.stringify(again) === '[1920,1080]', JSON.stringify({ first, quit, again }));
}

// one screen, the window's size unchanged: no new connection while the server has not said the desktop's size yet (Windows
// draws a session it takes back seconds after connecting), nor once it has, the same. Before, the canvas's size of before
// connecting (1024 x 768) was compared 0.4 s after the session id came, found different, and with no Display Control yet
// the session was connected again 1.2 s later: two sessions opened for every one
{
  const container = new El(), canvas = new El(), keyboard = new El();
  Object.assign(container, { width: 1376, height: 808 });
  const RO = globalThis.ResizeObserver;
  let resized = null;
  globalThis.ResizeObserver = class { constructor(f) { resized = f; } observe() {} disconnect() {} };
  const s = new RdpSession({ container, canvas, keyboard, conn: { id: 'c', resize: 'dynamic' }, csrf: 'x', retries: 3, onState: () => {} });
  globalThis.ResizeObserver = RO;
  const clock = testClock();
  s.start();
  await tick();
  const wk = workers.at(-1);
  resized();                                             // (a ResizeObserver calls once when it starts observing)
  await clock.advance(450);
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify({ token: 't' })) } });   // its session id
  await clock.advance(3000);                             // the server's size not said yet
  const early = wk.msgs.some((m) => m.cmd === 'stop');
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([1376 & 255, 1376 >> 8, 808 & 255, 808 >> 8, 32]) } });   // said: as asked
  await clock.advance(3000);
  const later = wk.msgs.some((m) => m.cmd === 'stop');
  const one = workers.at(-1) === wk;
  s.stop();
  clock.restore();
  check('one screen, the window unchanged: no second connection before the server says the desktop size, nor after it (the same)',
    !early && !later && one && canvas.width === 1376, JSON.stringify({ early, later, one, w: canvas.width }));
}

// a desktop over 32766 a side or 2^26 pixels is not taken (a hostile server made the page allocate gigabytes; the gateway
// refuses it too)
{
  const { s, wk } = await session();
  const before = [s.surface.width, s.surface.height];
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([40000 & 255, 40000 >> 8, 100, 0, 32]) } });
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([0x00, 0x20, 0x01, 0x20, 32]) } });    // 8192 x 8193
  const kept = [s.surface.width, s.surface.height];
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([0x00, 0x20, 0x00, 0x20, 32]) } });    // 8192 x 8192: taken
  check('a desktop over 32766 a side or 8192 x 8192 pixels is not taken', JSON.stringify(kept) === JSON.stringify(before)
    && s.surface.width === 8192 && s.surface.height === 8192, JSON.stringify({ before, kept }));
}

// a window opened while connecting: its monitor is asked for once connected (the request had gone without it; the layout
// changed here only, so the server was never asked and that screen stayed black)
{
  const container = new El(), canvas = new El(), keyboard = new El();
  const s = new RdpSession({ container, canvas, keyboard, conn: { id: 'c', resize: 'fit' }, csrf: 'x', retries: 3, onState: () => {} });
  s.setMonitors([{ vx: 0, vy: 0, w: 1920, h: 1080, primary: true }, { vx: 1920, vy: 0, w: 1280, h: 1024, primary: false }], 0);
  const clock = testClock();
  s.start();
  await tick();
  const wk = workers.at(-1);
  const other = new El();
  other.ownerDocument = { defaultView: { innerWidth: 1280, innerHeight: 1024, addEventListener() {} } };
  s.addView(other, new El(), 1);                         // connecting: no session id yet
  const status = (j) => wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  status({ token: 't' });
  status({ connected: true });
  await tick();
  const n0 = sent.length;
  wk.onmessage({ data: { t: 'frame', type: 5, d: new Uint8Array(0) } });   // Display Control is there
  await clock.advance(450);
  clock.restore();
  const asked = sent.slice(n0).map((x) => x.payload).filter((p) => p[0] === 13).map((p) => new TextDecoder().decode(new Uint8Array(p.slice(1))));
  check('several screens: a window opened while connecting gets its monitor once connected', asked.length >= 1
    && asked.every((a) => a === '[[0,0,1920,1080,1],[1920,0,1280,1024,0]]'), JSON.stringify(asked));
}

// a window that takes its size while connecting (Firefox: the other screen's window opened small, 400 x 300, and made the
// size of its screen just after; the request had gone with its first size): its monitor follows once connected, without
// waiting for Display Control (before, that monitor stayed 400 x 300 until the server opened it, a minute later)
{
  const container = new El(), canvas = new El(), keyboard = new El();
  const s = new RdpSession({ container, canvas, keyboard, conn: { id: 'c', resize: 'dynamic' }, csrf: 'x', retries: 3, onState: () => {} });
  s.setMonitors([{ vx: 0, vy: 0, w: 1920, h: 1080, primary: true }, { vx: 1920, vy: 0, w: 1920, h: 1080, primary: false }], 0);
  const wl = {}, win = { innerWidth: 400, innerHeight: 300, addEventListener: (t, f) => { (wl[t] ||= []).push(f); } };
  const other = new El();
  other.ownerDocument = { defaultView: win };
  s.addView(other, new El(), 1);                         // found before connecting: its window still small
  const clock = testClock();
  s.start();
  await tick();
  const wk = workers.at(-1), monsOf = (w) => JSON.parse(w.msgs.find((m) => m.body)?.body || '{}').mons?.map((m) => m.slice(2, 4));
  const first = monsOf(wk);
  Object.assign(win, { innerWidth: 1904, innerHeight: 1000 });   // the size of its screen, while connecting
  (wl.resize || []).forEach((f) => f());
  await clock.advance(450);
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify({ token: 't' })) } });   // its session id
  await clock.advance(1800);                             // (checked; no Display Control yet: connected again with it)
  const quit = wk.msgs.some((m) => m.cmd === 'stop');
  wk.onmessage({ data: { t: 'end' } });                  // (the connection before, ended)
  await tick();
  const again = workers.at(-1) === wk ? null : monsOf(workers.at(-1));
  s.stop();
  clock.restore();
  check('several screens: a window that took its size while connecting gets a monitor of that size once connected, not when Display Control opens',
    JSON.stringify(first?.[1]) === '[400,300]' && quit && JSON.stringify(again?.[1]) === '[1904,1000]', JSON.stringify({ first, quit, again }));
}

// RemoteApp: only the windows of the program are copied to the page (their visible region, else their frame), over the page:
// not what the remote desktop kept behind them; a minimized or deleted window goes; updates are copied where they are a
// window; the windows listed with the active one; a window brought to the front (restored first), closed; reconnected after
// the connection dropped, said so (the gateway starts the program again only if its windows do not come back)
{
  const { s, canvas, wk } = await session({ conn: { id: 'c', resize: 'fit', app: '||Notepad' } });
  const listed = [];
  s.onRail = (w) => listed.push(w);
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([0x00, 0x04, 0x00, 0x03, 16]) } });   // 1024 x 768
  const op = (cmd) => wk.onmessage({ data: { t: 'op', cmd } });
  canvas.ctx.calls.length = 0;
  op({ op: 'window', id: 1, new: true, owner: 0, show: 5, title: 'Bloc de notas', x: 100, y: 50, w: 300, h: 200 });
  op({ op: 'window', id: 2, new: true, owner: 0, show: 5, title: 'Guardar', x: 500, y: 400, w: 200, h: 100, visX: 504, visY: 400, vis: [[0, 0, 192, 96]] });
  op({ op: 'window', id: 3, new: true, owner: 1, show: 5, title: 'menú', x: 120, y: 80, w: 50, h: 40 });
  op({ op: 'desktop', active: 2 });
  await new Promise((r) => setTimeout(r, 5));
  const text = (c) => c.map((v) => (typeof v === 'object' ? 'surface' : v)).join(' ');
  const first = [...canvas.ctx.calls.filter((c) => c[0] === 'clearRect').map(text), ...painted(canvas.ctx).map((c) => 'drawImage ' + text(c.slice(0, 4)))];
  canvas.ctx.calls.length = 0;
  wk.onmessage({ data: { t: 'rects', rects: [{ x: 0, y: 0, w: 450, h: 120, cw: 450, ch: 120, px: new Uint8Array(450 * 120 * 4) }] } });   // a bitmap over window 1 and outside
  await new Promise((r) => setTimeout(r, 5));
  const copied = painted(canvas.ctx).map((c) => text(c.slice(0, 8)));
  op({ op: 'window', id: 1, show: 2 });                // minimized
  op({ op: 'window', id: 3, deleted: true });
  await new Promise((r) => setTimeout(r, 5));
  const n0 = sent.length;
  s.railCommand(1, 'front');
  s.railCommand(2, 'close');
  s.railCommand(99, 'close');
  const cmds = sent.slice(n0).filter((x) => x.payload[0] === 14).map((x) => new TextDecoder().decode(new Uint8Array(x.payload.slice(1))));
  check('RemoteApp: only the program\'s windows on the page, updates copied where they are windows; listed (active marked); commands',
    first[0] === 'clearRect 0 0 1024 768' && first.includes('drawImage surface 100 50 300') && first.includes('drawImage surface 504 400 192') && first.includes('drawImage surface 120 80 50')
    && JSON.stringify(copied) === JSON.stringify(['surface 100 50 300 70 100 50 300', 'surface 120 80 50 40 120 80 50'])
    && JSON.stringify(listed.at(-1)) === JSON.stringify([{ id: 1, title: 'Bloc de notas', minimized: true, active: false }, { id: 2, title: 'Guardar', minimized: false, active: true }])
    && JSON.stringify(cmds) === JSON.stringify(['{"a":"sys","id":1,"c":61728}', '{"a":"activate","id":1}', '{"a":"sys","id":2,"c":61536}']),
    JSON.stringify({ first, copied, listed: listed.at(-1), cmds }));
  const n1 = sent.length;
  op({ op: 'desktop', completed: true });              // the server sent its windows: the gateway may ask for the program
  op({ op: 'desktop', completed: true });
  op({ op: 'desktop', began: true });                  // it sends them again: the old ones go
  await new Promise((r) => setTimeout(r, 5));
  const ready = sent.slice(n1).filter((x) => x.payload[0] === 14).map((x) => new TextDecoder().decode(new Uint8Array(x.payload.slice(1))));
  check('RemoteApp: the desktop synced reported once (then the program is asked for); windows discarded when the server sends them again',
    JSON.stringify(ready) === '["{\\"a\\":\\"ready\\",\\"open\\":2}"]' && s.railWindows().length === 0, JSON.stringify({ ready, wins: s.railWindows() }));
  // the window resized: what the remote desktop had is kept (a new size empties a canvas: the server moves its windows by
  // copying from there, and they came back in mixed pieces), then the server asked to draw it all again
  const sctx = s.surface.getContext('2d');
  sctx.calls.length = 0;
  const n2 = sent.length;
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([0x00, 0x02, 0x00, 0x03, 16]) } });   // 512 x 768
  const kept = sctx.calls.some((c) => c[0] === 'drawImage' && c[2] === 0 && c[3] === 0 && c[1]?.width === 1024);
  await new Promise((r) => setTimeout(r, 450));
  const refreshed = sent.slice(n2).some((x) => x.payload[0] === 6);
  check('RemoteApp: the window resized, the remote desktop kept and then drawn again by the server', kept && refreshed && s.canvas.width === 512,
    JSON.stringify({ kept, refreshed, w: s.canvas.width }));
  const w0 = workers.length;
  wk.onmessage({ data: { t: 'end' } });                // the connection dropped: reconnected
  await new Promise((r) => setTimeout(r, 1200));
  const body = JSON.parse(workers.at(-1)?.msgs.find((m) => m.url)?.body || '{}');
  check('RemoteApp: reconnected after the connection dropped, said so (again), its windows sent anew by the server',
    workers.length === w0 + 1 && body.again === true && s.railWindows().length === 0, JSON.stringify({ again: body.again, wins: s.railWindows() }));
  s.stop();
}

// RemoteApp: the program's last window closed, the session ends a moment later as "the program was closed" (Windows keeps
// it: before, the page stayed connected and empty); not while one window closes and the next opens, nor while the server
// sends its windows again; windows a program keeps for a while as it closes (of no size, with nothing visible, hidden) do
// not keep it open (they did for about 15 s); Reconnect then is a new connection, where the program is started again only
// if its windows do not come back (before, it was taken for a reconnection and the program was not asked for)
{
  const { s, wk, states } = await session({ conn: { id: 'c', resize: 'fit', app: '||Notepad' } });
  const wait0 = s.rail.goneMs;
  s.rail.goneMs = 40;
  const op = (cmd) => wk.onmessage({ data: { t: 'op', cmd } });
  const quits = () => sent.filter((x) => x.payload[0] === 5).length;
  const q0 = quits();
  await new Promise((r) => setTimeout(r, 80));
  const notYet = quits() - q0;                          // no window ever: the program is still starting
  op({ op: 'window', id: 1, new: true, owner: 0, show: 5, title: 'Inicio de sesión', x: 10, y: 10, w: 300, h: 200 });
  op({ op: 'window', id: 1, deleted: true });           // its sign-in closed, its main window comes a moment later
  await new Promise((r) => setTimeout(r, 10));
  op({ op: 'window', id: 2, new: true, owner: 0, show: 5, title: 'Programa', x: 0, y: 0, w: 800, h: 600 });
  op({ op: 'window', id: 3, new: true, owner: 2, show: 0, title: '', x: 0, y: 0, w: 1, h: 1 });   // a hidden one of its own
  op({ op: 'desktop', began: true });                   // the server sends its windows again
  await new Promise((r) => setTimeout(r, 80));
  op({ op: 'window', id: 2, new: true, owner: 0, show: 2, title: 'Programa', x: 0, y: 0, w: 800, h: 600 });   // minimized: open
  op({ op: 'window', id: 3, new: true, owner: 2, show: 0, title: '', x: 0, y: 0, w: 1, h: 1 });
  op({ op: 'desktop', completed: true });
  await new Promise((r) => setTimeout(r, 80));
  const kept = quits() - q0;
  op({ op: 'window', id: 4, new: true, owner: 0, show: 5, title: 'Programa', x: 600, y: 400, w: 0, h: 0 });   // of no size
  op({ op: 'window', id: 5, new: true, owner: 0, show: 5, title: '', x: 0, y: 0, w: 200, h: 100, visX: 0, visY: 0, vis: [] });   // nothing visible
  op({ op: 'window', id: 2, deleted: true });           // closed: only those left
  await new Promise((r) => setTimeout(r, 80));
  const closed = quits() - q0;
  wk.onmessage({ data: { t: 'end' } });                 // the gateway's stream ends
  await new Promise((r) => setTimeout(r, 30));
  const w0 = workers.length;
  s.start();                                            // Reconnect
  await new Promise((r) => setTimeout(r, 30));
  const body = JSON.parse(workers.at(-1)?.msgs.find((m) => m.url)?.body || '{}');
  check('RemoteApp: its last window closed, the session ends as "program closed"; Reconnect a new connection (the program started again unless its windows come back)',
    wait0 === 3000 && notYet === 0 && kept === 0 && closed === 1 && states.at(-2) === 'ended:app_closed' && workers.length === w0 + 1
    && body.again === undefined && body.resume === true,
    JSON.stringify({ wait0, notYet, kept, closed, states, again: body.again, resume: body.resume }));
  s.stop();
}

// RemoteApp, Reconnect after the program closed: the program is asked for at once. Windows keeps some windows in every
// session (one of no size per screen, hidden ones), also before the program first opens: they are not the program. Taken
// for the program still closing, they kept it from being asked for, and the server ended the session some 12 s later (no
// program there: error info 0x0B), seen in a real trace. "Opening" (a spinner) until its window comes; still nothing after a
// while, "taking longer than usual"
{
  const { s, wk } = await session({ conn: { id: 'c', resize: 'fit', app: '||Notepad' } });
  Object.assign(s.rail, { goneMs: 20, slowMs: 1500 });
  const op = (cmd, w = wk) => w.onmessage({ data: { t: 'op', cmd } });
  const rails = (from) => sent.slice(from).filter((x) => x.payload[0] === 14).map((x) => new TextDecoder().decode(new Uint8Array(x.payload.slice(1))));
  const kept = (w) => {                                 // as in the trace: two of no size (one per screen), one hidden
    op({ op: 'window', id: 101, new: true, owner: 0, show: 5, title: '', x: 0, y: 0, w: 0, h: 0, visX: 0, visY: 0, vis: [] }, w);
    op({ op: 'window', id: 102, new: true, owner: 0, show: 5, title: '', x: 1920, y: 0, w: 0, h: 0, visX: 1920, visY: 0, vis: [] }, w);
    op({ op: 'window', id: 103, new: true, owner: 0, show: 0, title: '', x: -1, y: -8, w: 1918, h: 952, visX: -1, visY: -8, vis: [[0, 0, 1918, 952]] }, w);
  };
  op({ op: 'desktop', began: true });
  kept(wk);
  op({ op: 'desktop', completed: true });
  op({ op: 'window', id: 200, new: true, owner: 0, show: 3, title: 'Bloc de notas', x: 0, y: 0, w: 1920, h: 907 });
  op({ op: 'window', id: 200, deleted: true });         // closed: the session ends
  await new Promise((r) => setTimeout(r, 50));
  wk.onmessage({ data: { t: 'end' } });
  await new Promise((r) => setTimeout(r, 10));
  s.start();                                            // Reconnect
  await new Promise((r) => setTimeout(r, 10));
  const w2 = workers.at(-1);
  const st = (j) => w2.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  st({ token: 't2' });
  st({ connected: true });
  const before = s.railPending();                       // connected, the server's windows not here yet
  const from = sent.length;
  op({ op: 'desktop', began: true }, w2);
  kept(w2);
  op({ op: 'desktop', completed: true }, w2);
  await come(() => rails(from).length);
  const asked = [rails(from), s.railPending()];
  await come(() => s.railPending() === 'slow');
  const later = s.railPending();
  check('RemoteApp: Reconnect asks for the program at once, the windows Windows keeps in every session not taken for it; "Opening", then "taking longer"',
    before === 'opening' && JSON.stringify(asked) === JSON.stringify([['{"a":"ready","open":0}'], 'opening']) && later === 'slow',
    JSON.stringify({ before, asked, later }));
  s.stop();
}
{
  // the server ends the session while the program is still opening (error info 0x0B, no program there yet, some 12 s after
  // the desktop synced): connected again quietly (the page keeps saying "Opening"), its windows come back. Before, the page
  // offered to open it and "Disconnected" came right after. Once it was there, an end is said as usual
  const log = [];
  const { s, wk } = await session({ conn: { id: 'c', resize: 'fit', app: '||Notepad' }, onState: (st, i) => log.push([st, i.quiet ?? null, i.end ?? null]) });
  const st = (w, j) => w.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  const op = (w, cmd) => w.onmessage({ data: { t: 'op', cmd } });
  op(wk, { op: 'desktop', completed: true });           // the program asked for
  const w0 = workers.length, n0 = log.length;
  st(wk, { errorInfo: 11 });
  st(wk, { end: 'error_info', errorInfo: 11 });
  wk.onmessage({ data: { t: 'end' } });
  const between = s.railPending();                      // while connecting again
  await new Promise((r) => setTimeout(r, 400));
  const w2 = workers.at(-1), body = JSON.parse(w2?.msgs.find((m) => m.url)?.body || '{}');
  st(w2, { token: 't9' });
  st(w2, { connected: true });
  op(w2, { op: 'desktop', completed: true });
  op(w2, { op: 'window', id: 7, new: true, owner: 0, show: 5, title: 'Bloc de notas', x: 0, y: 0, w: 800, h: 600 });   // it came
  const quietly = log.slice(n0);
  const n1 = log.length;
  st(w2, { errorInfo: 11 });                            // now (it was there) an end is an end
  st(w2, { end: 'error_info', errorInfo: 11 });
  w2.onmessage({ data: { t: 'end' } });
  await new Promise((r) => setTimeout(r, 50));
  check('RemoteApp: ended by the server while the program was opening, connected again quietly; once it was there, an end is said',
    workers.length >= w0 + 1 && between === 'opening' && body.again === true && JSON.stringify(quietly) === JSON.stringify([['connecting', true, null], ['connected', null, null]])
    && JSON.stringify(log.slice(n1)) === JSON.stringify([['ended', null, 'error_info']]), JSON.stringify({ between, again: body.again, quietly, after: log.slice(n1) }));
  s.stop();
}
{
  // and it has an end: giveUpMs after it was first asked for without its window, the session ends saying it did not open,
  // whether the server is still connected (the page stops it) or ends it then
  const log = [];
  const { s, wk } = await session({ conn: { id: 'c', resize: 'fit', app: '||Notepad' }, onState: (st, i) => log.push([st, i.end ?? null]) });
  s.rail.giveUpMs = 150;
  wk.onmessage({ data: { t: 'op', cmd: { op: 'desktop', completed: true } } });
  const q0 = sent.filter((x) => x.payload[0] === 5).length;
  await new Promise((r) => setTimeout(r, 250));
  const quit = sent.filter((x) => x.payload[0] === 5).length - q0;
  wk.onmessage({ data: { t: 'end' } });
  await new Promise((r) => setTimeout(r, 20));
  check('RemoteApp: no window of the program giveUpMs after it was asked for, the session ends saying it did not open',
    quit === 1 && JSON.stringify(log.at(-1)) === '["ended","app_not_opened"]', JSON.stringify({ quit, last: log.at(-1) }));
}
{
  // once the program's window came, its closing does not say "Opening" (before, it did, until the session ended)
  const { s, wk } = await session({ conn: { id: 'c', resize: 'fit', app: '||Notepad' } });
  const op = (cmd) => wk.onmessage({ data: { t: 'op', cmd } });
  op({ op: 'desktop', completed: true });
  const opening = s.railPending();
  op({ op: 'window', id: 5, new: true, owner: 0, show: 5, title: 'Bloc de notas', x: 0, y: 0, w: 800, h: 600 });
  const shown = s.railPending();
  op({ op: 'window', id: 5, deleted: true });
  const closed = s.railPending();
  check('RemoteApp: once the program\'s window came, its closing does not say "Opening"', opening === 'opening' && shown === null && closed === null,
    JSON.stringify({ opening, shown, closed }));
  s.stop();
}

// RemoteApp, the windows of a program starting, as in a real trace: tool windows (a strip 4 px high, a hint window) and a
// splash screen without a title are not "the program is here" (they ended the spinner, and its closing was then taken from
// them); its main window, owned by a hidden window of its own (sent as 0xFFFFFFFE), is on the taskbar (it was left out),
// a titled one of no size is not
{
  const { s, wk } = await session({ conn: { id: 'c', resize: 'fit', app: '||Notepad' } });
  s.rail.goneMs = 30;
  const op = (cmd) => wk.onmessage({ data: { t: 'op', cmd } });
  const quits = () => sent.filter((x) => x.payload[0] === 5).length;
  const q0 = quits();
  op({ op: 'desktop', completed: true });
  op({ op: 'window', id: 1, new: true, owner: 0, show: 5, title: '', exStyle: 0x08200088, x: 1935, y: 0, w: 1889, h: 4 });
  op({ op: 'window', id: 2, new: true, owner: 0xFFFFFFFE, show: 5, title: 'x'.repeat(44), exStyle: 0x08000088, x: 252, y: 0, w: 248, h: 22 });
  const withTools = s.railPending();
  op({ op: 'window', id: 1, show: 0 });
  op({ op: 'window', id: 3, new: true, owner: 0, show: 5, title: '', exStyle: 0, x: 600, y: 300, w: 400, h: 300 });   // splash
  const withSplash = s.railPending();
  op({ op: 'window', id: 3, deleted: true });
  await new Promise((r) => setTimeout(r, 80));
  const afterSplash = [s.railPending(), quits() - q0];
  op({ op: 'window', id: 4, new: true, owner: 0, show: 5, title: 'Inicio', exStyle: 0x100, x: 960, y: 473, w: 0, h: 0 });
  op({ op: 'window', id: 5, new: true, owner: 0xFFFFFFFE, show: 3, title: 'Programa', exStyle: 0x10100, x: 0, y: 0, w: 1920, h: 907 });
  await new Promise((r) => setTimeout(r, 5));
  const here = s.railPending(), listed = s.railWindows().map((w) => w.title);
  check('RemoteApp: tool windows and an untitled splash are not the program being there; its main window owned by a hidden one is on the taskbar',
    withTools === 'opening' && withSplash === null && JSON.stringify(afterSplash) === '["opening",0]' && here === null && JSON.stringify(listed) === '["Programa"]',
    JSON.stringify({ withTools, withSplash, afterSplash, here, listed }));
  s.stop();
}

// RemoteApp on several screens: this window's screen is the primary monitor (the program opens here, where its taskbar is)
// though it is not this computer's primary; each window of the program goes to the window of the screen it is on, moved
// by where the primary is on the desktop (a screen at its left: negative coordinates); the other screen's window is
// transparent too, only the windows on it. Before, RemoteApp had one screen.
{
  const { s, canvas, wk } = await session({ conn: { id: 'c', resize: 'fit', app: '||Notepad' } });
  s.setMonitors([{ vx: 0, vy: 0, w: 1280, h: 1024, primary: true }, { vx: 1280, vy: 0, w: 1920, h: 1080, primary: false }], 1);
  const other = new El();
  other.ownerDocument = { defaultView: { innerWidth: 1000, innerHeight: 700, addEventListener() {} } };
  let alpha;
  other.getContext = function (type, o) { alpha = o?.alpha; return El.prototype.getContext.call(this); };
  s.addView(other, new El(), 0);                        // the window of the screen at the left
  const from = sent.length;
  wk.onmessage({ data: { t: 'frame', type: 5, d: new Uint8Array(0) } });   // Display Control is there
  await tick();
  const asked = sent.slice(from).map((x) => x.payload).find((p) => p[0] === 13);
  const layout = asked && JSON.parse(new TextDecoder().decode(new Uint8Array(asked.slice(1))));
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([2024 & 255, 2024 >> 8, 768 & 255, 768 >> 8, 32]) } });   // taken
  await new Promise((r) => setTimeout(r, 5));
  canvas.ctx.calls.length = 0;
  other.ctx.calls.length = 0;
  const op = (cmd) => wk.onmessage({ data: { t: 'op', cmd } });
  op({ op: 'window', id: 1, new: true, owner: 0, show: 5, title: 'Bloc de notas', x: 100, y: 50, w: 300, h: 200 });   // on this screen
  op({ op: 'window', id: 2, new: true, owner: 0, show: 5, title: 'Buscar', x: -900, y: 20, w: 200, h: 100 });         // on the left one
  op({ op: 'window', id: 3, new: true, owner: 0, show: 5, title: 'Ancha', x: -100, y: 400, w: 300, h: 50 });          // across both
  await new Promise((r) => setTimeout(r, 5));
  const draws = (c) => painted(c.ctx).map((x) => x.slice(1).join(' '));
  const [here, there] = [draws(canvas), draws(other)];
  check('RemoteApp on several screens: this window\'s screen the primary monitor; each window of the program on the window of its screen, the other transparent',
    JSON.stringify(layout) === '[[-1000,0,1000,700,0],[0,0,1024,768,1]]' && alpha === true
    && JSON.stringify(here) === JSON.stringify(['1100 50 300 200 100 50 300 200', '1000 400 200 50 0 400 200 50'])
    && JSON.stringify(there) === JSON.stringify(['100 20 200 100 100 20 200 100', '900 400 100 50 900 400 100 50']),
    JSON.stringify({ layout, alpha, here, there }));
  // a capture, and a recording's picture (half its size): the windows as they are now, those of every screen, nothing of
  // what the desktop kept behind them (a window closed, one moved). Before, a capture had this window's screen alone
  op({ op: 'window', id: 1, deleted: true });
  op({ op: 'window', id: 3, x: -100, y: 500 });
  const pic = new El().getContext(), made = [], ce = document.createElement;
  pic.canvas = { width: 1012, height: 384 };
  drawPicture(pic, s, null);
  document.createElement = () => { const e = new El(); made.push(e); e.toBlob = (f) => f(new Blob(['png'])); return e; };
  await s.capture();
  document.createElement = ce;
  const now = pic.calls.filter((c) => c[0] === 'rect' || c[0] === 'drawImage').map((c) => c.slice(c[0] === 'rect' ? 1 : 2).join(' '));
  const png = painted(made[0].ctx).map((x) => x.slice(1, 5).join(' '));
  check('RemoteApp: a capture and a recording made in the page show the windows there are, where they are, on every screen',
    now.join() === '50 10 100 50,450 250 150 25,0 0 2024 768 0 0 1012 384' && png.join() === '100 20 200 100,900 500 300 50' && made[0].width === 2024, JSON.stringify({ now, png }));
  // 512 windows of 64 visible parts each, all of them the whole desktop: one drawing, of at most 1,535 (before, 32,768 whole
  // desktops drawn at each change of the screen)
  for (let id = 1; id <= 512; id++) op({ op: 'window', id, new: true, show: 5, x: -1000, y: 0, w: 2024, h: 768, visX: -1000, visY: 0, vis: Array.from({ length: 64 }, () => [0, 0, 2024, 768]) });
  pic.calls.length = 0;
  drawPicture(pic, s, null);
  const many = [pic.calls.filter((c) => c[0] === 'rect').length, pic.calls.filter((c) => c[0] === 'drawImage').length];
  check('RemoteApp: its windows\' visible parts limited, drawn at once', many.join() === '1520,1', many.join());
  // the left screen's window made narrower: the desktop's left edge moves, and what the desktop had goes with it (the
  // server moves its windows copying from where they now are)
  other.ownerDocument.defaultView.innerWidth = 600;
  wk.onmessage({ data: { t: 'frame', type: 5, d: new Uint8Array(0) } });
  await tick();
  s.surface.ctx.calls.length = 0;
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([1624 & 255, 1624 >> 8, 768 & 255, 768 >> 8, 32]) } });
  const moved = s.surface.ctx.calls.filter((c) => c[0] === 'fillRect' || c[0] === 'drawImage').map((c) => (c[0] === 'fillRect' ? c.slice(1) : [c[1].width, c[1].height, ...c.slice(2)]).join(' '));
  check('RemoteApp on several screens: a screen resized, what the desktop had kept and moved with it', s.surface.width === 1624
    && moved.join() === '0 0 1624 768,2024 768 -400 0', JSON.stringify([s.surface.width, moved]));
  s.stop();
}

// ------------------------------------------------------------ sending under load, reconnection, screens, touch, phone keyboard

{
  // the mouse kept moving with every request slot busy: frame acknowledgements were sent only when nothing else waited, so
  // they starved (Windows paces its frames by them: the screen stalled while dragging), and a key waited behind the moves
  const { s, canvas, keyboard: k } = await session();
  hold = [];
  const mv = (x) => canvas.fire('pointermove', { pointerId: 1, pointerType: 'mouse', clientX: x, clientY: 5, button: -1, buttons: 0 });
  const from = sent.length;
  for (let i = 0; i < 12; i++) {
    mv(10 + i); mv(11 + i); mv(12 + i);
    s.gfx.apply({ op: 'end', frame: i + 1 });
    await tick();
    hold.shift()?.();
    await tick();
  }
  const acks = sent.slice(from).filter((r) => r.payload[0] === 10).length;
  const before = sent.length;
  tap(k, 'KeyA');
  await tick();
  const keyOut = events(before).includes('KeyA↓');
  hold.splice(0).forEach((r) => r());
  hold = null;
  await tick();
  check('sending: frame acknowledgements go out while the mouse keeps moving, and a key never waits behind moves', acks >= 4 && keyOut,
    JSON.stringify({ acks, keyOut }));
  s.stop();
}
{
  // requests still in flight when the connection drops: the new connection counted their ends as its own (the count went
  // below 0, then 8 requests at once instead of 4), and the lock keys were not synced again after it
  const syncs = (from) => sent.slice(from).filter((r) => r.payload[0] === 1).reduce((n, { payload: p }) => {
    for (let o = 2, i = 0; i < p[1]; i++) { const t = p[o] >> 5; if (t === 3) n++; o += t === 0 ? 2 : t === 3 ? 1 : t === 4 ? 3 : 7; }
    return n;
  }, 0);
  const caps = (k, type) => k.fire(type, { code: 'KeyA', key: 'a', ctrlKey: false, metaKey: false, shiftKey: false, repeat: false, isComposing: false,
    keyCode: 0, getModifierState: (m) => m === 'CapsLock' });
  const { s, canvas, keyboard: k } = await session();
  const f1 = sent.length;
  caps(k, 'keydown'); caps(k, 'keyup');
  await tick();
  const sync1 = syncs(f1);
  hold = [];
  for (let i = 0; i < 6; i++) { canvas.fire('pointermove', { pointerId: 1, pointerType: 'mouse', clientX: i * 10, clientY: 5, button: -1, buttons: 0 }); await tick(); }
  workers.at(-1).onmessage({ data: { t: 'end' } });
  await new Promise((r) => setTimeout(r, 1100));                     // the first retry comes after 1 s
  const w2 = workers.at(-1), st = (j) => w2.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  st({ token: 't2' }); st({ connected: true });
  await tick();
  hold.splice(0).forEach((r) => r());                               // the old connection's requests answer now
  await tick();
  const f2 = sent.length;
  for (let i = 0; i < 12; i++) { canvas.fire('pointermove', { pointerId: 1, pointerType: 'mouse', clientX: 100 + i, clientY: 5, button: -1, buttons: 0 }); await tick(); }
  const atOnce = sent.length - f2;
  hold.splice(0).forEach((r) => r());
  hold = null;
  await tick();
  const f3 = sent.length;
  caps(k, 'keydown'); caps(k, 'keyup');
  await tick();
  check('reconnection: requests of the connection before not counted, at most 4 at once; lock keys synced again',
    s.inflight >= 0 && atOnce <= 4 && sync1 === 1 && syncs(f3) === 1, JSON.stringify({ inflight: s.inflight, atOnce, sync1, sync2: syncs(f3) }));
  s.stop();
}
{
  // connected (or connected again) while the page is hidden: the server is told so, and told again when it is seen, with
  // a picture asked anew (it kept "seen" from before: coming back said nothing, and the desktop stayed still)
  const docL = {}, add0 = document.addEventListener;
  document.addEventListener = (t, f) => (docL[t] ||= []).push(f);
  document.hidden = true;
  const { s, from } = await session();
  document.addEventListener = add0;
  document.hidden = false;
  docL.visibilitychange?.forEach((g) => g());
  await tick();
  const vis = sent.slice(from - 1).filter((r) => r.payload[0] === 3).map((r) => r.payload[1]);
  const refreshed = sent.slice(from).some((r) => r.payload[0] === 6);
  check('visibility: connected while hidden, the server told so; seen again, told again with a picture asked', JSON.stringify(vis) === '[0,1]' && refreshed,
    JSON.stringify({ vis, refreshed }));
  // the worker read all that waited there, for which it had asked for no more drawing: asked for again, with the screen as it
  // is; nothing while no window is seen (told so already)
  const caught = async () => { const f = sent.length; s.worker.onmessage({ data: { t: 'caught' } }); await tick(); return sent.slice(f).map((r) => r.payload.slice(0, 2).join(':')).join(); };
  const seenNow = await caught();
  document.hidden = true;
  docL.visibilitychange?.forEach((g) => g());
  await tick();
  const hiddenNow = await caught();
  document.hidden = false;
  check('visibility: the worker caught up with what waited: drawing asked for again while the page is seen', seenNow.startsWith('3:1,6') && hiddenNow === '', JSON.stringify({ seenNow, hiddenNow }));
  s.stop();
}
{
  // several screens: hiding this window (minimized, another tab) stopped the server drawing while the other screen's
  // window was still in view; only when no window of the session is seen
  const docL = {}, add0 = document.addEventListener;
  document.addEventListener = (t, f) => (docL[t] ||= []).push(f);
  const winL = {};
  globalThis.addEventListener = (t, f) => (winL[t] ||= []).push(f);
  const { s } = await session();
  delete globalThis.addEventListener;
  document.addEventListener = add0;
  s.setMonitors([{ vx: 0, vy: 0, w: 1920, h: 1080, primary: true }, { vx: 1920, vy: 0, w: 1920, h: 1080, primary: false }], 0);
  const otherL = {}, otherW = {}, other = new El();
  other.ownerDocument = { hidden: false, addEventListener: (t, f) => (otherL[t] ||= []).push(f), defaultView: { innerWidth: 1920, innerHeight: 1080, addEventListener: (t, f) => (otherW[t] ||= []).push(f) } };
  s.addView(other, new El(), 1);
  const f = sent.length;
  document.hidden = true;
  docL.visibilitychange?.forEach((g) => g());
  await tick();
  const whileOther = sent.slice(f).filter((r) => r.payload[0] === 3).map((r) => r.payload[1]);
  other.ownerDocument.hidden = true;
  otherL.visibilitychange?.forEach((g) => g());
  await tick();
  const allHidden = sent.slice(f).filter((r) => r.payload[0] === 3).map((r) => r.payload[1]);
  document.hidden = false;
  docL.visibilitychange?.forEach((g) => g());
  await tick();
  const back = sent.slice(f).filter((r) => r.payload[0] === 3).map((r) => r.payload[1]);
  check('screens: the server keeps drawing while one window of the session is seen; stops when none is',
    JSON.stringify([whileOther, allHidden, back]) === JSON.stringify([[], [0], [0, 1]]), JSON.stringify([whileOther, allHidden, back]));
  // the page about to be held by the browser's print dialog: the server told before it, and after it (a picture asked anew)
  const f2 = sent.length;
  s.setHeld(true);
  const told = sent.slice(f2).filter((r) => r.payload[0] === 3).map((r) => r.payload[1]);
  s.setHeld(false);
  await tick();
  const after = sent.slice(f2).filter((r) => r.payload[0] === 3 || r.payload[0] === 6).map((r) => r.payload.slice(0, 2).join(':'));
  check('visibility: the server does not draw while the print dialog holds the page', told.join() === '0' && after[0] === '3:0' && after[1] === '3:1' && after[2]?.startsWith('6'), JSON.stringify({ told, after }));
  // ... and a browser that does not say its dialog closed (no afterprint): a key, a click or a touch says it, once (before, the
  // server did not draw again until the window was hidden and shown)
  const backs = [];
  for (const [win, type] of [[winL, 'keydown'], [winL, 'pointerdown'], [otherW, 'keydown'], [otherW, 'pointerdown']]) {   // (another screen's window too)
    const f4 = sent.length;
    winL.beforeprint.forEach((h) => h());
    for (let i = 0; i < 2; i++) { win[type]?.forEach((h) => h({ type })); await tick(); }
    backs.push(sent.slice(f4).filter((r) => r.payload[0] === 3).map((r) => r.payload[1]).join(''));
  }
  check('visibility: a key, a click or a touch says that the print dialog closed, where the browser does not', backs.join() === '01,01,01,01', JSON.stringify(backs));
  // ... but it goes on while the gateway records the session (its recording showed a still picture meanwhile), also after
  // the status of a connection made again, which does not say who records; one made in the page, or none, is told as before
  const dialog = async (st) => {
    s.worker.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(st)) } });
    await tick();
    const f3 = sent.length;
    s.setHeld(true);
    s.setHeld(false);
    await tick();
    return sent.slice(f3).filter((r) => r.payload[0] === 3).map((r) => r.payload[1]).join('');
  };
  const MR = globalThis.MediaRecorder;
  globalThis.MediaRecorder = undefined;                  // (one made in the page: this browser cannot, and says it)
  const taped = [];
  for (const st of [{ recording: true, record_by: 'policy' }, { connected: true, recording: true }, { recording: false },
    { recording: true, record_by: 'owner', record_video: 1 }, { connected: true, recording: true }]) taped.push(await dialog(st));
  globalThis.MediaRecorder = MR;
  check('visibility: the server goes on drawing with the print dialog open while the gateway records the session', taped.join() === ',,01,01,01', JSON.stringify(taped));
  s.stop();
}
{
  // several screens: this window hidden (minimized, covered by another program, another tab) while another screen's window
  // is in view: what changed reached that window only on this page's frames, which a hidden page does not get (it froze
  // until this one was seen again). Now on the frames of a window in view, also a change waiting as this one hid
  const docL = {}, add0 = document.addEventListener, raf0 = globalThis.requestAnimationFrame;
  document.addEventListener = (t, f) => (docL[t] ||= []).push(f);
  const { s, wk } = await session({ conn: { id: 'c', resize: 'dynamic' } });
  document.addEventListener = add0;
  s.setMonitors([{ vx: 0, vy: 0, w: 1920, h: 1080, primary: true }, { vx: 1920, vy: 0, w: 1920, h: 1080, primary: false }], 0);
  const asked = [];
  const win = { innerWidth: 1000, innerHeight: 700, addEventListener() {}, requestAnimationFrame: (f) => { asked.push('other'); setTimeout(f, 0); } };
  const other = new El();
  other.ownerDocument = { hidden: false, addEventListener() {}, defaultView: win };
  s.addView(other, new El(), 1);
  wk.onmessage({ data: { t: 'frame', type: 5, d: new Uint8Array(0) } });   // Display Control, then the monitors taken
  await tick();
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([2024 & 255, 2024 >> 8, 768 & 255, 768 >> 8, 32]) } });
  await tick();
  await tick();
  const ctx = other.getContext('2d'), drawn = () => ctx.calls.filter((c) => c[0] === 'drawImage').length;
  const change = () => wk.onmessage({ data: { t: 'rects', rects: [{ x: 1030, y: 10, w: 4, h: 4, cw: 4, ch: 4, px: new Uint32Array(16) }] } });
  globalThis.requestAnimationFrame = () => asked.push('this');   // this page's frames: they do not come while it is hidden
  document.hidden = true;
  docL.visibilitychange?.forEach((g) => g());
  let n = drawn();
  asked.length = 0;
  change();                                               // in the other screen's part of the desktop
  await tick();
  await tick();
  const hidden = [asked.join(' '), drawn() - n];
  document.hidden = false;
  docL.visibilitychange?.forEach((g) => g());
  n = drawn();
  asked.length = 0;
  change();                                               // asked from this page, which hides before its frame
  await tick();
  document.hidden = true;
  docL.visibilitychange?.forEach((g) => g());
  await tick();
  await tick();
  const waiting = [asked.join(' '), drawn() - n];
  globalThis.requestAnimationFrame = raf0;
  document.hidden = false;
  check('screens: this window hidden, the other screen\'s window in view keeps changing, also with a change waiting as this one hid',
    JSON.stringify([hidden, waiting]) === JSON.stringify([['this other', 1], ['this other', 1]]), JSON.stringify([hidden, waiting]));
  s.stop();
}
{
  // a touch the browser cancels (a system gesture starting on the screen) was sent as a click
  const { s, canvas } = await session();
  const f = sent.length;
  canvas.fire('pointerdown', touch(1, 200, 200));
  canvas.fire('pointercancel', touch(1, 200, 200));
  await tick();
  check('touch: a tap the browser cancels is no click', !events(f).some((e) => e.startsWith('mouse:')), events(f).join(' '));
  s.stop();
}
{
  // the phone keyboard hidden without leaving the field (Android's Back): the desktop stopped following the window's size
  const vvL = [];
  globalThis.visualViewport = { height: 800, addEventListener: (t, f) => vvL.push(f) };
  const { s, keyboard: k } = await session({ conn: { id: 'c', resize: 'dynamic' } });
  s.showKeyboard(k);
  const opened = s.softKeyboard;
  visualViewport.height = 480; vvL.forEach((f) => f());           // the keyboard is shown
  const shown = s.softKeyboard;
  visualViewport.height = 800; vvL.forEach((f) => f());           // and hidden with Back, the field keeps the focus
  check('phone keyboard hidden without leaving the field: the desktop follows the window again', opened && shown && !s.softKeyboard,
    JSON.stringify({ opened, shown, after: s.softKeyboard }));
  delete globalThis.visualViewport;
  s.stop();
}

// ------------------------------------------------------------ a session cut off by the hosting, or by the network

/** A session test's recorder of its states: "connecting (quiet)", "reconnecting 2"...; and its next worker, once made. */
const cutWatch = (s) => {
  const seen = [], on0 = s.onState;
  s.onState = (st, i) => { seen.push(st + (i.quiet ? ' (quiet)' : '') + (i.attempt ? ' ' + i.attempt : '')); on0(st, i); };
  const next = async (old) => {                          // (a try made in a timer of 0 ms: a real one)
    for (let i = 0; i < 200 && (!s.worker || s.worker === old); i++) await new Promise((r) => setTimeout(r, 0));
    return s.worker === old ? null : s.worker;
  };
  return { seen, next };
};
{
  // a running session cut off with no reason from its server (the hosting ended its PHP process): connected again at once and
  // quietly (no "Reconnecting", no wait), the cut session's id and token sent so that the gateway gives its place back; a
  // try the hosting refused (its proxy's 502 while it started PHP again) made again at once, quietly too; the keys typed
  // meanwhile sent first, in order, once the new connection takes input; the new stream watched once connected. Before:
  // "Reconnecting" over the desktop, a second's wait, and the keys typed meanwhile lost
  // (that the password alone signed the user in said too; not where something was pressed before it: typed there, perhaps)
  const byHand = [];
  for (const way of [() => {}, (x) => x.canvas.fire('pointermove', mouse(-1, 0)), (x) => tap(x.keyboard, 'KeyA'), (x) => x.s.clickAt([9, 9]), (x) => x.s.typeText('a'),
    (x) => { x.s.touchOn = true; x.canvas.fire('pointerdown', touch(1, 9, 9)); }]) {
    const x = await session();
    way(x);
    await tick();
    x.wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode('{"logon":true}') } });
    x.s.stop();
    byHand.push(x.s.logon);
  }
  const clock = testClock();
  const { s, keyboard: k, wk } = await session();
  const { seen, next } = cutWatch(s);
  const oldSid = s.sid;
  s.connectedAt = Date.now() - 4000;                   // (it ran 4 s)
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode('{"logon":true}') } });   // (said so to the next one: its keys wait for it)
  wk.onmessage({ data: { t: 'end' } });
  await clock.advance(0);
  const w2 = await next(wk);                           // (its own: another test's session may connect again meanwhile)
  const body = JSON.parse(w2?.msgs.find((m) => m.url)?.body || '{}');
  w2?.onmessage({ data: { t: 'end', err: 'http 502' } });   // refused by the hosting
  await clock.advance(150);
  const w3 = await next(w2);
  tap(k, 'KeyA');
  tap(k, 'KeyB');                                      // typed while cut off
  const from = sent.length;
  const say = (w, j) => w?.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  say(w3, { token: 't2' });
  await tick();
  const typed = events(from);
  say(w3, { connected: true });
  await tick();
  const watched = !!w3?.msgs.some((m) => m.cmd === 'watch' && m.ms === 4000);
  clock.restore();
  s.stop();
  check('reconnection: cut off by the hosting, connected again at once and quietly (a refused try again at once), its place asked back, the keys typed meanwhile sent',
    JSON.stringify([!!w2 && !!w3, body.replaces === oldSid, body.rtoken === 't' && body.logon === 'alone' && byHand.join() === 'alone,alone,true,true,true,true', seen, typed, watched])
      === JSON.stringify([true, true, true, ['connecting (quiet)', 'connecting (quiet)', 'connected'], ['KeyA↓', 'KeyA↑', 'KeyB↓', 'KeyB↑'], true]),
    JSON.stringify({ made: [!!w2, !!w3], replaces: body.replaces === oldSid, rtoken: body.rtoken, logon: body.logon, seen, typed, watched }));
}
{
  // cut off by the network, the browser offline: no try until it is back ('online'), then one at once, quietly; not back 5 s
  // after the cut: "Reconnecting", the first of the configured tries, the next ones as always
  const clock = testClock();
  const handlers = [];
  globalThis.addEventListener = (type, f) => { if (type === 'online') handlers.push(f); };
  const { s, wk } = await session();
  delete globalThis.addEventListener;
  const { seen, next } = cutWatch(s);
  Object.defineProperty(navigator, 'onLine', { value: false, configurable: true });
  s.connectedAt = Date.now() - 4000;
  wk.onmessage({ data: { t: 'end', err: 'Failed to fetch' } });
  await clock.advance(2000);
  const offline = [!s.worker, seen.length];
  Object.defineProperty(navigator, 'onLine', { value: true, configurable: true });
  handlers.forEach((f) => f());                        // the network back
  const w2 = await next(wk);
  const atOnline = [...seen];
  w2?.onmessage({ data: { t: 'end', err: 'Failed to fetch' } });   // ... the gateway not yet
  await clock.advance(0);
  const w3 = await next(w2);
  await clock.advance(2850);                           // (4.85 s after the cut: still quiet)
  const at49 = seen.filter((x) => !x.includes('quiet'));
  await clock.advance(250);                            // (5.1 s)
  const at51 = seen.at(-1);
  w3?.onmessage({ data: { t: 'end', err: 'Failed to fetch' } });
  await clock.advance(0);
  const then = seen.at(-1);
  delete navigator.onLine;
  clock.restore();
  s.stop();
  check('reconnection: cut off by the network, no try while offline, one at once when it is back, quietly; said after 5 s, with the configured tries',
    JSON.stringify([offline, atOnline, !!w3, at49, at51, then])
      === JSON.stringify([[true, 0], ['connecting (quiet)'], true, [], 'reconnecting 1', 'reconnecting 2']),
    JSON.stringify({ offline, atOnline, w3: !!w3, at49, at51, then }));
}
{
  // ... the stream stalled (nothing came for 4 s, the worker says since when): said 5 s after the last thing that came
  const clock = testClock();
  const { s, wk } = await session();
  const { seen, next } = cutWatch(s);
  s.connectedAt = Date.now() - 10000;
  wk.onmessage({ data: { t: 'end', err: 'aborted', stalled: Date.now() - 4000 } });
  await next(wk);
  await clock.advance(850);
  const at49 = seen.filter((x) => !x.includes('quiet'));
  await clock.advance(250);
  const at51 = seen.at(-1);
  clock.restore();
  s.stop();
  check('reconnection: a stalled stream tried again quietly, said 5 s after the last thing that came',
    JSON.stringify([seen[0], at49, at51]) === JSON.stringify(['connecting (quiet)', [], 'reconnecting 1']), JSON.stringify({ seen, at49, at51 }));
}

// ------------------------------------------------------------ connected again before the hosting's cut

{
  // the gateway says the hosting's cut comes in 100 s (rdp_renew on, a limit seen): from 75 s on, at the first 3 s the user
  // leaves keyboard and mouse alone, connected again quietly (the cut session's place asked back, its picture kept); not
  // while the user types; and 10 s before the cut whatever the user does
  // (watched: guests watching until that ms; files: a transfer until that ms; rec: the last piece of a recording stopped at
  // 74 s on its way until that ms)
  const run = async (typing, watched = 0, files = 0, rec = 0) => {
    const clock = testClock({ date: true });
    const { s, keyboard: k, wk } = await session();
    const { seen, next } = cutWatch(s);
    const oldSid = s.sid;
    const say = (j) => wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
    if (watched) say({ viewers: 1 });
    const again = [];                                  // (the clipboard told of the new connection, before the keys kept go)
    s.clipboard = { busy: files > 0, connected: () => again.push(1), fromPasteEvent: async () => {}, syncFromLocal() {}, onMessage() {} };
    wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify({ connected: true, renew_in: 100 })) } });
    await tick();
    seen.length = 0;
    let at = 0, w2 = null, arrived = null;
    const fetchR = globalThis.fetch;
    if (rec) {
      say({ recording: true, record_by: 'owner', record_video: 1 });
      await tick();
      const { send } = s.recorder;
      s.recorder = { gen: 1, sentLast: false, dispose() {}, stop() { this.sentLast = true; send(Uint8Array.of(22, 1, 0, 9, 0, 0, 0, 2)); } };
      globalThis.fetch = (u, o) => (o.body?.[4] === 22 ? new Promise((r) => { arrived = r; }) : fetchR(u, o));
    }
    const until = async (ms) => {                        // the clock moved on to ms, typing each second when asked
      while (at < ms && !w2) {
        const step = Math.min(500, ms - at);
        await clock.advance(step);
        at += step;
        if (typing(at)) tap(k, 'KeyA');
        if (watched && at === watched) say({ viewers: 0 });
        if (files && at === files) s.clipboard.busy = false;
        if (rec && at === 74000) say({ recording: false });
        if (rec && at === rec) { arrived({ ok: true }); await tick(); }
        if (s.worker !== wk) w2 = await next(wk);
      }
      return w2 ? at : null;
    };
    const before = await until(74500);
    const renewed = before ?? await until(95000);
    const body = JSON.parse(w2?.msgs.find((m) => m.url)?.body || '{}');
    if (files) {
      w2?.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode('{"token":"t2"}') } });
      seen.push(again.length);
    }
    clock.restore();
    s.stop();
    globalThis.fetch = fetchR;
    return [before, renewed, body.replaces === oldSid, files ? seen.slice(-1) : seen.slice(0, 1)];
  };
  const idleLate = await run((ms) => ms <= 76000);       // typing until 76 s: connected again 3 s after the last key
  const busy = await run(() => true);                    // typing all the time: 10 s before the cut
  check('reconnection: before the hosting\'s cut, at the first moment the user leaves keyboard and mouse alone (from 75 % of the time), or 10 s before it',
    JSON.stringify([idleLate, busy]) === JSON.stringify([[null, 79000, true, ['connecting (quiet)']], [null, 90000, true, ['connecting (quiet)']]]),
    JSON.stringify({ idleLate, busy }));
  // ... never while guests watch (a new connection ends them, and the limit may be none): once they left, as before
  const guests = await run(() => false, 85000);
  const files = await run(() => false, 0, 82000);
  const upload = await run(() => false, 0, 0, 80000);
  check('reconnection: not before the hosting\'s cut while the last piece of a recording is on its way (before, only while one waited to go)',
    JSON.stringify(upload) === JSON.stringify([null, 81000, true, ['connecting (quiet)']]), JSON.stringify(upload));
  check('reconnection: not before the hosting\'s cut while files go through the clipboard; the clipboard told of the new connection',
    JSON.stringify(files) === JSON.stringify([null, 83000, true, [1]]), JSON.stringify(files));
  check('reconnection: not before the hosting\'s cut while guests watch; once they left, as before', JSON.stringify(guests) === JSON.stringify([null, 86000, true, ['connecting (quiet)']]),
    JSON.stringify(guests));

  // the worker says that the H.264 decoder failed: at the second time within 10 minutes its next ones in software, at the third
  // (that one failing too) without H.264 in a new connection, made at once and quietly, its place asked back; the first of
  // another 10 minutes later is as the first. No picture since it failed: the monitors' layout having been sent again where
  // the server takes it, a new connection 16 s later; elsewhere, at once. Never while something would be cut: guests, a print
  // or files of the shared folder (the gateway says so), the microphone, the camera; nor before the hosting's cut meanwhile;
  // nor while its user is at it (what is pressed goes to the computer: before, a click made then was lost); nor once it sees,
  // nor by what the connection before still said, nor by a guest's page
  const clock = testClock({ date: true });
  let { s, wk, canvas, keyboard } = await session();
  s.avc = true;
  s.soft = false;
  const { seen, next } = cutWatch(s), notes = [], diag = s.diag;
  s.diag = (o) => { notes.push(o.note); diag.call(s, o); };
  const say = (w, j) => w.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  let at = 0, sid = s.sid;
  const again = async (ms, status = {}) => {             // connected again within ms? after how many seconds; the new one connected
    await new Promise((r) => setTimeout(r, 0));          // (a timer of 0 ms is a real one)
    for (const from = at; at - from < ms;) {
      await clock.advance(500);
      at += 500;
      if (s.worker === wk) continue;
      const w = await next(wk), req = w.msgs.find((m) => m.url), body = JSON.parse(req?.body || '{}'), after = (at - from) / 1000;
      wk = w;
      const back = sid && body.replaces === sid;
      say(wk, { token: 't' });
      say(wk, { connected: true, ...status });
      await tick();
      sid = s.sid;
      return back ? `${after}${body.avc ? '' : ' without'}${req.soft ? ' soft' : ''}` : 'its place not asked back';
    }
    return 'no';
  };
  const told = () => wk.msgs.filter((m) => m.cmd === 'soft').length, fails = [], blinds = [], waits = [];
  // (the times it fails, and what the page does)
  s.gfx.lost();
  fails.push(await again(610000), told());
  s.gfx.lost();
  fails.push(await again(20000), told());
  s.gfx.lost();
  fails.push(await again(20000), told());
  s.gfx.lost();
  fails.push(await again(20000), told());
  s.gfx.lost();
  fails.push(await again(20000), told());
  // (without a picture since)
  Object.assign(s, { avc: true, soft: false, lostAt: -Infinity });   // (as the user connecting anew: see start())
  s.gfx.blind(true);
  blinds.push(await again(20000));
  const old = [s.gfx, wk];
  wk.onmessage({ data: { t: 'frame', type: 5, d: new Uint8Array(0) } });   // (Display Control open)
  s.gfx.blind(true);
  blinds.push(await again(20000));
  s.gfx.blind(true);
  await again(10000);
  s.gfx.blind(false);
  blinds.push(await again(100000));
  old[0].blind(true);                                    // (what the connection before still said is not of the new one)
  old[0].lost();
  old[1].onmessage({ data: { t: 'gfx', ops: [{ op: 'blind', on: true }] } });
  blinds.push(s.blind, s.lostAt);
  // (what it waits for, and what the hosting's cut does: from 75 s of 100 on; once over, at the next look)
  const uses = { guests: [() => say(wk, { viewers: 1 }), () => say(wk, { viewers: 0 })], io: [() => say(wk, { io: true }), () => say(wk, { io: false })],
    mic: [() => { s.mic = { live: {}, stop() { this.live = null; } }; }, () => { s.mic.live = null; }],
    cam: [() => { s.cam = { live: {}, stop() { this.live = null; } }; }, () => { s.cam.live = null; }] };
  for (const [k, [on, off]] of Object.entries(uses)) {
    s.disp = false;
    on();
    s.gfx.blind(true);
    const r = [k, await again(30000)];
    off();
    r.push(await again(5000, { renew_in: 100 }));
    on();
    r.push(await again(85000));
    off();
    r.push(await again(5000));
    waits.push(r.join());
  }
  // (in use every 2 s for 20 s, each way in its turn: all of it goes, and connected again 3 s after the last, 2 of them in its turn)
  const used = [], ways = [() => tap(keyboard, 'KeyA'), () => { canvas.fire('pointerdown', mouse(0, 1)); canvas.fire('pointerup', mouse(0, 0)); }, () => canvas.fire('pointermove', mouse(-1, 0)),
    () => canvas.fire('wheel', { deltaX: 0, deltaY: 100, deltaMode: 0, clientX: 9, clientY: 9 }), () => { canvas.fire('pointerdown', touch(1, 9, 9)); canvas.fire('pointerup', touch(1, 9, 9)); },
    () => { s.touchOn = true; canvas.fire('pointerdown', touch(1, 9, 9)); canvas.fire('pointerup', touch(1, 9, 9)); },
    () => { s.setTouchpad(true); canvas.fire('pointerdown', touch(1, 9, 9)); canvas.fire('pointermove', touch(1, 90, 9)); canvas.fire('pointerup', touch(1, 90, 9)); s.setTouchpad(false); },
    () => s.typeText('hola'), () => s.pasteText('hola'), () => s.clickAt([9, 9])];
  for (const why of ['unfit', 'blind']) {
    Object.assign(s, { avc: true, soft: true, lostAt: Date.now(), disp: false });
    if (why === 'unfit') s.gfx.lost(); else s.gfx.blind(true);
    const r = [];
    for (const way of ways) {
      const n = sent.length, old = s.sid;
      way();
      r.push((await again(2000)) === 'no' && sent.slice(n).some((x) => x.payload[0] !== 6 && x.url.includes(old)) ? 1 : 0);
    }
    used.push(r.join(''), await again(10000));
    s.touchOn = false;
  }
  // (what its user does in the moment without a connection, in its order: a double click, a drag, the right button, the wheel,
  // a finger, a key; all of it sent once the new one has its desktop, and then the end of it told (message 23).
  // Not after a cut by the hosting: only its keys, once it takes input, as before)
  const kept = [];
  for (const how of ['mend', 'cut', 'full']) {
    Object.assign(s, { avc: true, soft: true, lostAt: Date.now(), disp: false, touchOn: true, connectedAt: Date.now() - 4000 });
    if (how === 'cut') wk.onmessage({ data: { t: 'end' } });
    else s.gfx.lost();
    for (let i = 0; i < 100 && s.token; i++) await clock.advance(100);
    const n = sent.length, press = (b, bits, x, y) => canvas.fire('pointerdown', { ...mouse(b, bits), clientX: x, clientY: y }), lift = (b, x, y) => canvas.fire('pointerup', { ...mouse(b, 0), clientX: x, clientY: y });
    const wheel = () => canvas.fire('wheel', { deltaX: 0, deltaY: 100, deltaMode: 0, clientX: 9, clientY: 9 });
    if (how === 'full') { press(0, 1, 9, 9); for (let i = 0; i < 500; i++) wheel(); lift(0, 9, 9); }   // (400 of them, and what lets go)
    else {
    for (let i = 0; i < 2; i++) { press(0, 1, 9, 9); lift(0, 9, 9); }
    press(0, 1, 20, 20);
    canvas.fire('pointermove', { ...mouse(-1, 1), clientX: 40, clientY: 40 });
    lift(0, 60, 60);
    press(2, 2, 9, 9);
    lift(2, 9, 9);
    wheel();
    if (how !== 'cut') { canvas.fire('pointerdown', touch(1, 30, 30)); canvas.fire('pointerup', touch(1, 30, 30)); }
    tap(keyboard, 'KeyA');
    }
    await tick();
    const before = sent.length - n;
    const w = await next(wk);
    wk = w;
    say(wk, { token: 't' });
    await tick();
    const token = events(n).length;
    say(wk, { connected: true });
    await tick();
    const all = events(n).filter((x) => x !== 'msg3');
    kept.push([how, before, token, how === 'full' ? `${all.length} ${all[0]} ${all.slice(-2).join(' ')}` : all.join(' ')].join('|'));
    s.touchOn = false;
  }
  // (a line drawn with the button down, a corner each 100 ms, its moves each 5 ms: a point each 20, its corners at most that far;
  // of the mouse that only moves behind, the last place; and one of 10 s, 400 points and its end, that takes no click's place)
  const drawn = [];
  for (const how of ['line', 'long']) {
    say(wk, { connected: true, cert: 'c1' });
    Object.assign(s, { avc: true, soft: true, lostAt: Date.now(), disp: false, touchOn: false, connectedAt: Date.now() - 4000, retries: 10 });
    s.gfx.lost();
    for (let i = 0; i < 100 && s.token; i++) await clock.advance(100);
    const n = sent.length, put = (type, b, bits, x, y) => canvas.fire(type, { ...mouse(b, bits), clientX: x, clientY: y });
    const w = await next(wk);
    wk = w;
    if (how === 'long') say(wk, { token: 't' });
    put('pointermove', -1, 0, 3, 3);
    put('pointerdown', 0, 1, 10, 10);
    for (let i = 1; i <= (how === 'line' ? 100 : 500); i++) {
      await clock.advance(how === 'line' ? 5 : 20);
      put('pointermove', -1, 1, 10 + i, 10 + (i % 40 < 20 ? i % 20 : 20 - i % 20));
    }
    put('pointerup', 0, 0, how === 'line' ? 111 : 511, 10);
    for (let i = 0; i < 30; i++) put('pointermove', -1, 0, 200 + i, 50);
    if (how === 'long') { for (let i = 0; i < 199; i++) { put('pointerdown', 0, 1, 9, 9); put('pointerup', 0, 0, 9, 9); } tap(keyboard, 'KeyA'); }
    else say(wk, { token: 't' });
    say(wk, { connected: true, cert: 'c1' });
    await tick();
    const all = [];
    for (const { payload: p } of sent.slice(n)) for (let o = 2, z; p[0] === 1 && o < p.length; o += z) { z = [2, 7, 7, 1, 3][p[o] >> 5]; all.push(z === 7 ? [p[o + 2] << 8 | p[o + 1], p[o + 3] | p[o + 4] << 8, p[o + 5] | p[o + 6] << 8] : 'key'); }
    const down = all.findIndex((e) => e[0] === 0x9000), up = all.findIndex((e) => e[0] === 0x1000), line = all.slice(down + 1, up);
    drawn.push([how, all.slice(0, down).length, line.length, line.every((e) => e[0] === 0x0800), Math.max(...line.slice(0, -1).map((e, i) => e[1] - (line[i - 1] ?? all[down])[1])) <= 5,
      Math.max(...line.map((e) => e[2])) - Math.min(...line.map((e) => e[2])) >= 16, line.at(-1)?.[1], all.slice(up).filter((e) => e[0] === 0x0800).map((e) => e[1]).join(), all.filter((e) => e[0] === 0x9000).length, all.filter((e) => e === 'key').length].join());
  }
  // (not back in 5 s: "Reconnecting" said, as always. What was done before it stays, and goes once there is a desktop, the
  // gateway told of which computer and Windows session it is and what is left of its 30 s (it drops what is late, or another's);
  // of what is done after it, only what lets go. The tries over, stopped, or the hosting's cut: nothing of it, then or later)
  const late = {};
  for (const [how, secs] of [['no answer', 6], ['refused', 12], ['no answer', 25], ['no answer', 31], ['its desktop late', 12], ['the hosting', 8], ['given up', 90], ['stopped', 8]]) {
    say(wk, { connected: true, cert: 'c1', name: 'n1' });
    wk.onmessage({ data: { t: 'frame', type: 18, d: new Uint8Array([7, 0, 0, 0]) } });
    Object.assign(s, { avc: true, soft: true, lostAt: Date.now(), disp: false, touchOn: false, connectedAt: Date.now() - 4000, retries: how === 'given up' ? 3 : 10 });
    if (how === 'the hosting') wk.onmessage({ data: { t: 'end' } });
    else s.gfx.lost();
    for (let i = 0; i < 100 && s.token; i++) await clock.advance(100);
    const from = Date.now(), n = sent.length, st = seen.length, click = (type, b) => canvas.fire(type, { ...mouse(b, type === 'pointerdown' ? 1 : 0), clientX: 9, clientY: 9 });
    tap(keyboard, 'KeyA');
    click('pointerdown', 0);
    let said = 0;
    while (Date.now() - from < secs * 1000) {
      await new Promise((r) => setTimeout(r, 0));
      if (s.worker && s.worker !== wk) {
        wk = s.worker;
        if (how === 'refused' || how === 'given up') { say(wk, { token: 't' }); wk.onmessage({ data: { t: 'end' } }); }
        if (how === 'its desktop late') say(wk, { token: 't' });
      }
      await clock.advance(250);
      if (Date.now() - from >= 5500 && !said++) { click('pointerup', 0); tap(keyboard, 'KeyB'); click('pointerdown', 0); click('pointerup', 0); s.typeText('x'); }
      if (how === 'stopped' && said) { s.stop(); break; }
      if (how === 'given up' && seen.at(-1).startsWith('ended')) break;
    }
    if (how === 'given up' || how === 'stopped') s.start();
    for (let i = 0; i < 80 && ['refused', 'given up', 'stopped'].includes(how) && (!s.worker || s.worker === wk); i++) { await clock.advance(250); await new Promise((r) => setTimeout(r, 0)); }
    wk = s.worker;
    const { kept: k } = JSON.parse(wk.msgs.find((m) => m.url).body);
    say(wk, { token: 't' });
    say(wk, { connected: true, cert: 'c1' });
    await tick();
    late[`${how} ${secs}`] = [seen.slice(st).filter((x) => !x.includes('quiet')).slice(0, 1).join(), k ? [k.cert, k.name, k.session, k.left > 20000 ? Math.round(k.left / 1000) : k.left > 0 ? 'less' : 'none'].join() : 'not told', events(n).filter((x) => x !== 'msg3').join(' ')].join(' | ');
  }
  // (its token come and its desktop not yet: Caps Lock changed then, after "Reconnecting"; a text of the clipboard history, behind
  // the key before it; a key pressed in a try that did not get through and let go in the next one; a key behind a long wheel)
  const own = [];
  for (const how of ['locks', 'locks late', 'history', 'held', 'wheel']) {
    say(wk, { connected: true, cert: 'c1' });
    Object.assign(s, { avc: true, soft: true, lostAt: Date.now(), disp: false, touchOn: false, connectedAt: Date.now() - 4000, retries: 10 });
    s.gfx.lost();
    for (let i = 0; i < 100 && s.token; i++) await clock.advance(100);
    const n = sent.length, other = async () => { for (let i = 0; i < 80 && (!s.worker || s.worker === wk); i++) { await clock.advance(250); await new Promise((r) => setTimeout(r, 0)); } wk = s.worker; };
    await other();
    if (how === 'locks') await clock.advance(6000);
    if (how === 'held') {
      key(keyboard, 'keydown', 'KeyA');
      say(wk, { token: 't' });
      wk.onmessage({ data: { t: 'end' } });
      await other();
      key(keyboard, 'keyup', 'KeyA');
    }
    say(wk, { token: 't' });
    if (how.startsWith('locks')) keyboard.fire('keydown', { code: 'KeyB', key: 'B', keyCode: 0, getModifierState: (m) => m === 'CapsLock' });
    if (how === 'locks late') await clock.advance(31000);
    if (how === 'history') { tap(keyboard, 'KeyB'); s.pasteText('xy'); }
    if (how === 'wheel') { for (let i = 0; i < 500; i++) canvas.fire('wheel', { deltaX: 0, deltaY: 100, deltaMode: 0, clientX: 9, clientY: 9 }); tap(keyboard, 'KeyA'); }
    say(wk, { connected: true, cert: 'c1' });
    await tick();
    const locks = sent.slice(n).filter((r) => r.payload[0] === 1 && r.payload[2] >> 5 === 3).map((r) => r.payload[2] & 7);
    own.push([how, ...locks, ...events(n).filter((x) => x !== 'msg3').slice(-4)].join(' '));
    key(keyboard, 'keyup', 'KeyB');
  }
  // (a finger put down as the mouse, still there when the new connection has the multitouch: the mouse until it is lifted, or
  // its button stayed pressed; the next one, a finger)
  const down = sent.length;
  canvas.fire('pointerdown', touch(1, 30, 30));
  canvas.fire('pointermove', touch(1, 60, 30));
  s.touchOn = true;
  for (const [type, x] of [['pointermove', 90], ['pointerup', 90]]) canvas.fire(type, touch(1, x, 30));
  await tick();
  canvas.fire('pointerdown', touch(2, 30, 30));
  await tick();
  canvas.fire('pointerup', touch(2, 30, 30));
  await tick();
  s.touchOn = false;
  const finger = events(down).filter((x) => x !== 'mouse:800').join(' ');
  // (H.264 sent all the same to a page that no longer takes it: not connected again and again)
  s.avc = false;
  s.gfx.blind(true);
  blinds.push(await again(40000));
  s.gfx.blind(false);
  s.avc = true;
  // (the gateway asked: a whole picture, or the monitors' layout)
  const n0 = sent.length;
  s.refresh();
  s.gfx.refresh(true);
  await tick();
  const asked = sent.slice(n0).map((x) => [...x.payload].join()).join(' ');
  s.gfx.blind(true);
  say(wk, { io: true });
  s.stop();                                              // (stopped meanwhile: nothing more)
  const made = workers.length;
  await clock.advance(5000);
  const left = workers.length - made;
  const why = [...new Set(notes.map((n) => /cut off \((.*?)\)/.exec(n)?.[1]).filter(Boolean))];
  const g = new RdpSession({ container: new El(), canvas: new El(), keyboard: new El(), conn: { id: '', name: '' }, csrf: 'x', retries: 0, guest: { link: 'abc.SECRET' }, onState: () => {} });
  g.start();
  await tick();
  const gw = workers.at(-1);
  say(gw, { watch: 'control', owner: 'ana', conn: 'PC', sid: 'abc' });
  await tick();
  g.gfx.blind(true);
  for (let i = 0; i < 4; i++) g.gfx.lost();
  await clock.advance(60000);
  const guest = [g.worker === gw, gw.msgs.filter((m) => m.cmd === 'soft').length].join();
  g.stop();
  clock.restore();
  check('H.264 decoder that fails: in software from the second time within 10 minutes, without H.264 in a new connection at the third',
    JSON.stringify(fails) === JSON.stringify(['no', 0, 'no', 0, 'no', 1, '0.5 without soft', 0, 'no', 0]), JSON.stringify(fails));
  check('H.264 decoder that failed with no picture since: connected again quietly, 16 s later where the monitors\' layout is sent again; not once it sees, nor by the connection before, nor a guest\'s page',
    JSON.stringify(blinds) === JSON.stringify(['0.5', '16', 'no', false, null, 'no']) && asked === '6 6,1' && guest === 'true,1' && left === 0 && why.join('|') === "the H.264 decoder failed, in software too|the H.264 decoder failed|renewed before the hosting's cut|stream ended",
    JSON.stringify({ blinds, asked, guest, left, why }));
  check('reconnection: for that decoder, not while its keyboard, mouse, wheel, touch, touchpad or a paste is in use: all of it goes to the computer, and 3 s after the last it connects',
    JSON.stringify(used) === JSON.stringify(['1111111111', '1 without soft', '1111111111', '1 soft']), JSON.stringify(used));
  check('reconnection: for that decoder, the clicks, the wheel and the taps of the moment without a connection sent with the keys, in order, once there is a desktop; not after a hosting\'s cut',
    JSON.stringify(kept) === JSON.stringify(['mend|0|0|' + ('mouse:9000 mouse:1000 '.repeat(3) + 'mouse:a000 mouse:2000 mouse:388 mouse:9000 mouse:1000 KeyA↓ KeyA↑ msg23'), 'cut|0|2|KeyA↓ KeyA↑', 'full|0|0|402 mouse:9000 mouse:1000 msg23']), JSON.stringify(kept));
  check('reconnection: for that decoder, a line drawn with a button down in the moment without a connection keeps its shape, and takes no click\'s place',
    JSON.stringify(drawn) === JSON.stringify(['line,1,25,true,true,true,110,229,1,0', 'long,1,399,true,true,true,510,,200,3']), JSON.stringify(drawn));
  check('reconnection: for that decoder, the state of the lock keys, a text of the clipboard history, a key held through a try that did not get through and one behind a long wheel, each in its place',
    JSON.stringify(own) === JSON.stringify(['locks 4 msg23', 'locks late 4 msg23', 'history 0 KeyB↓ KeyB↑ msg12 msg23', 'held KeyA↓ KeyA↑ msg23', 'wheel mouse:388 KeyA↓ KeyA↑ msg23']), JSON.stringify(own));
  const done = 'KeyA↓ KeyA↑ mouse:9000 mouse:1000 ', ups = 'KeyB↑ mouse:1000 msg23', gone = 'reconnecting 1 | not told | ';
  check('reconnection: for that decoder, what was done before "Reconnecting" is kept 30 s, and goes once there is a desktop, told whose it is; of the rest, only what lets go; given up, stopped or cut by the hosting, nothing',
    JSON.stringify(late).replaceAll('c1,n1,7', 'c1,7') === JSON.stringify({ 'no answer 6': `reconnecting 1 | c1,7,30 | ${done}${ups}`, 'refused 12': `reconnecting 1 | c1,7,less | ${done}${ups}`, 'no answer 25': `reconnecting 1 | c1,7,30 | ${done}${ups}`,
      'no answer 31': `reconnecting 1 | c1,7,30 | KeyA↑ mouse:1000 ${ups}`, 'its desktop late 12': `connected | c1,7,30 | ${done}KeyB↓ KeyB↑ mouse:9000 mouse:1000 msg7 msg23`, 'the hosting 8': gone, 'given up 90': gone, 'stopped 8': gone }), JSON.stringify(late));
  check('multitouch: a finger that was put down as the mouse is lifted as the mouse, though the multitouch is there by then', finger === 'mouse:9000 mouse:1000 msg16 msg16', finger);
  check('reconnection: never while guests watch; for that decoder, nor while something is printed, files go through the shared folder, or the microphone or the camera is in use, which the hosting\'s cut does not wait for',
    waits.join(' | ') === 'guests,no,1,no,1 | io,no,1,75,no | mic,no,1,75,no | cam,no,1,75,no', waits.join(' | '));
}

// ------------------------------------------------------------ the sharpest picture

{
  // a screen that enlarges to 125 % (devicePixelRatio 1.25): the remote desktop asked for by itself in the screen's own pixels
  // (scale 125 in the request), its canvas exactly on them (a CSS size not rounded: before, resampled); the gateway giving
  // 100 % (no room): its sizes from then on in the page's own pixels. On a screen at 100 %, as before
  const dpr0 = globalThis.devicePixelRatio;
  const make = async (dpr, app) => {
    globalThis.devicePixelRatio = dpr;
    const container = new El();
    container.getBoundingClientRect = () => ({ left: 0, top: 0, width: 1537.6, height: 900 });
    const s = new RdpSession({ container, canvas: new El(), keyboard: new El(), conn: { id: 'c', resize: 'fit', app }, csrf: 'x', retries: 3, onState: () => {} });
    s.start({});
    for (let i = 0; i < 200 && !s.worker; i++) await new Promise((r) => setTimeout(r, 0));
    return s;
  };
  const s = await make(1.25), wk = s.worker;
  const body = JSON.parse(wk.msgs.find((m) => m.url).body);
  const frame = (type, d) => wk.onmessage({ data: { t: 'frame', type, d } });
  frame(2, Uint8Array.of(body.w & 0xff, body.w >> 8, body.h & 0xff, body.h >> 8, 32));   // the desktop, as asked
  s.fit();
  const css = [s.canvas.style.width, s.canvas.style.height];
  frame(3, new TextEncoder().encode(JSON.stringify({ token: 't' })));
  frame(3, new TextEncoder().encode(JSON.stringify({ connected: true, scale: 100 })));   // the gateway had no room
  const after = s.viewSize();
  s.stop();
  const plain = await make(1);
  const plainBody = JSON.parse(plain.worker.msgs.find((m) => m.url).body);
  plain.stop();
  const rail = await make(1.25, 'notepad');               // (RemoteApp: its windows placed over the page in its own pixels)
  const railScale = JSON.parse(rail.worker.msgs.find((m) => m.url).body).scale ?? null;
  rail.stop();
  globalThis.devicePixelRatio = dpr0;
  check('sharpest picture: by itself, the desktop in the screen\'s own pixels at its scale, the canvas exactly on them; 100 % when the gateway gives it; at 100 %, as before',
    JSON.stringify([[body.w, body.h, body.scale], css, after, [plainBody.w, plainBody.h, plainBody.scale ?? null], railScale])
      === JSON.stringify([[1922, 1125, 125], ['1537.6px', '900px'], { w: 1536, h: 900 }, [1536, 900, null], null]),
    JSON.stringify({ body: [body.w, body.h, body.scale], css, after, plain: [plainBody.w, plainBody.h, plainBody.scale], railScale }));
}

// ------------------------------------------------------------ from the code audit (after 1.3.0)

{
  // text drawn as its glyphs' pixel runs, 20 million a second at most (a hostile server's big glyphs placed thousands of times
  // froze the page): past it, left out and said once; the next second, drawn again
  const { s, wk } = await session();
  const fills = () => s.sctx.calls.filter(([k]) => k === 'fill').length;
  s.sctx = new El().getContext();
  s.gcache.set(1, { runs: 8e6 });
  const text = () => wk.onmessage({ data: { t: 'op', cmd: { op: 'text', color: 0, glyphs: [1, 0, 0], x: 0, y: 0, w: 8, h: 8 } } });
  const warn0 = console.warn, warned = [];
  console.warn = (m) => warned.push(String(m));
  const seen = [];
  for (let i = 0; i < 4; i++) { text(); seen.push(fills()); }
  s.spent.at = performance.now() - 1001;              // (a second later)
  text();
  seen.push(fills());
  console.warn = warn0;
  s.stop();
  check('drawing: text within 20 million pixel runs a second, past it left out and said once; drawn again the next second',
    JSON.stringify([seen, warned.filter((w) => w.includes('20 million')).length]) === JSON.stringify([[1, 2, 2, 2, 3], 1]), JSON.stringify({ seen, warned }));
}
{
  // ... each glyph as 10 runs more, whatever it has: 1,024 with no run at all an order, or never sent, drew without end (each
  // takes as long as 15 runs of a larger one)
  const { s, wk } = await session();
  s.sctx = new El().getContext();
  s.gcache.set(1, { runs: 0 });
  const text = (key) => ({ op: 'text', color: 0, glyphs: Array.from({ length: 1024 }, () => [key, 0, 0]).flat(), x: 0, y: 0, w: 8, h: 8 });
  const warn0 = console.warn;
  console.warn = () => {};
  const drawn = [1, 2].map((key) => {
    s.sctx.calls.length = 0;
    s.spent.at = -Infinity;
    wk.onmessage({ data: { t: 'ops', cmds: Array.from({ length: 4000 }, () => text(key)) } });
    return s.sctx.calls.filter(([k]) => k === 'clip').length;
  });
  console.warn = warn0;
  s.stop();
  check('drawing: a glyph counts whatever it draws, one never sent too', drawn.join() === '1953,1953', drawn.join());
}
{
  // ... and drawn in a page less than a second old (its sum was NaN there: all the text of that second left out)
  const now = performance.now;
  performance.now = () => 500;
  const { s, wk } = await session();
  s.sctx = new El().getContext();
  s.gcache.set(1, { runs: 5 });
  wk.onmessage({ data: { t: 'op', cmd: { op: 'text', color: 0, glyphs: [1, 0, 0], x: 0, y: 0, w: 8, h: 8 } } });
  performance.now = now;
  const fills = s.sctx.calls.filter(([k]) => k === 'fill').length;
  s.stop();
  check('drawing: text drawn in a page less than a second old', fills === 1, String(fills));
}
{
  // RemoteApp: 512 windows at most (each order and screen update walks them all: a hostile server's thousands froze the page);
  // one already there still updated
  const { s, wk } = await session({ conn: { id: 'c', resize: 'fit', app: '||Notepad' } });
  wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([0x00, 0x04, 0x00, 0x03, 16]) } });
  const op = (cmd) => wk.onmessage({ data: { t: 'op', cmd } });
  for (let i = 1; i <= 600; i++) op({ op: 'window', id: i, new: true, owner: 0, show: 5, title: 'w' + i, x: 0, y: 0, w: 10, h: 10 });
  op({ op: 'window', id: 3, title: 'cambiada' });
  const wins = s.rail.wins;
  s.stop();
  check('RemoteApp: 512 windows at most, one already there still updated', JSON.stringify([wins.size, wins.get(3)?.title, wins.has(513)]) === JSON.stringify([512, 'cambiada', false]),
    JSON.stringify([wins.size, wins.get(3)?.title]));
}
{
  // a session the page has left never starts (a Connect still waiting meanwhile for a permission, or for the password's
  // sealing: before, it connected for a page that was gone)
  const w0 = workers.length;
  const mk = () => new RdpSession({ container: new El(), canvas: new El(), keyboard: new El(), conn: { id: 'c', resize: 'fit' }, csrf: 'x', retries: 3, onState: () => {} });
  const a = mk();
  a.start({ password: 'Clave-1' });                     // (sealed first: a moment)
  a.dispose();
  const b = mk();
  b.dispose();
  b.start({});
  for (let i = 0; i < 50; i++) await tick();
  check('session: one the page left never starts, also while its password was being sealed', workers.length === w0, `${workers.length - w0} workers`);
}
{
  // a drawing order that throws leaves no clip behind (before, its clip stayed on the desktop for good: only that rectangle drew)
  const { s, wk } = await session();
  const ctx = new El().getContext();
  ctx.fillRect = () => { throw new Error('broken'); };
  s.sctx = ctx;
  let thrown = false;
  try {
    wk.onmessage({ data: { t: 'op', cmd: { op: 'fill', x: 0, y: 0, w: 4, h: 4, color: 0, clip: { l: 0, t: 0, r: 1, b: 1 } } } });
  } catch { thrown = true; }
  const saves = ctx.calls.filter(([k]) => k === 'save').length, restores = ctx.calls.filter(([k]) => k === 'restore').length;
  s.stop();
  check('drawing: an order that throws leaves no clip behind', saves === 1 && restores === 1, JSON.stringify({ thrown, saves, restores }));
}
{
  // while connecting again quietly, a key released is kept even when the keys kept are at their limit (its press was: before,
  // dropped, the key stayed down on the remote computer)
  const { s, keyboard: k } = await session();
  s.token = null;
  s.hushKeys = new Array(400).fill(null).map(() => ({ kept: true }));
  key(k, 'keydown', 'KeyQ');
  key(k, 'keyup', 'KeyQ');
  const n = s.hushKeys.length;
  s.hushKeys = null;
  s.stop();
  check('reconnection: a key released kept even with the keys kept at their limit (not its press)', n === 401, String(n));
}
{
  // a screenshot of an area of RemoteApp on another screen than the first: that area of the desktop, where a window is
  const { s } = await session({ conn: { id: 'c', resize: 'fit', app: '||Notepad' } });
  s.views[0].x = 1920;
  s.rail.wins.set(1, { id: 1, show: 5, x: 1900, y: 90, w: 120, h: 500 });
  const made = [], ce = document.createElement;
  document.createElement = () => { const e = new El(); made.push(e); e.toBlob = (f) => f(new Blob(['png'])); return e; };
  await s.capture([2000, 100, 50, 40]);
  document.createElement = ce;
  const seen = made[0]?.ctx ? painted(made[0].ctx) : [];
  s.stop();
  check('RemoteApp: a screenshot of an area, its windows alone', JSON.stringify(seen.map((x) => x.slice(1))) === '[[2000,100,20,40,0,0,20,40]]' && seen[0][0] === s.surface, JSON.stringify(seen.map((x) => x.slice(1))));
}
{
  // the sharpest picture kept for the whole session: connected again, it asks for what the first connection was given (the
  // gateway gave 100 %: 100 % again, not 125 % the next time; before, the remote session switched sizes of its text and icons)
  const clock = testClock();
  const dpr0 = globalThis.devicePixelRatio;
  globalThis.devicePixelRatio = 1.25;
  const { s, wk } = await session();
  const first = JSON.parse(wk.msgs.find((m) => m.url).body).scale ?? null;
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify({ connected: true, scale: 100 })) } });
  const { next } = cutWatch(s);
  s.connectedAt = Date.now() - 4000;
  wk.onmessage({ data: { t: 'end' } });
  await clock.advance(0);
  const w2 = await next(wk);
  const again = JSON.parse(w2?.msgs.find((m) => m.url)?.body || '{}').scale ?? null;
  clock.restore();
  globalThis.devicePixelRatio = dpr0;
  s.stop();
  check('sharpest picture: kept for the session, its reconnections ask for what the first connection was given', JSON.stringify([first, again]) === '[125,null]',
    JSON.stringify([first, again]));
}
{
  // text of a phone keyboard while connecting again quietly: kept with the keys, sent first once back, in order (before, lost);
  // any input (that text too) counts as the session in use for the early reconnection (before, the keys and mouse only)
  const clock = testClock();
  const { s, keyboard: k, wk } = await session();
  const { next } = cutWatch(s);
  s.inputAt = 0;
  s.pasteText?.('pegado');
  const pasted = s.inputAt > 0;
  s.connectedAt = Date.now() - 4000;
  wk.onmessage({ data: { t: 'end' } });
  await clock.advance(0);
  const w2 = await next(wk);
  tap(k, 'KeyA');
  s.typeText('hola');
  tap(k, 'KeyB');
  const from = sent.length;
  w2?.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify({ token: 't2' })) } });
  await tick();
  const order = sent.slice(from).map((x, i) => (x.payload[0] === 1 ? events(from + i).filter((e) => !e.startsWith('msg')).slice(0, 2).join(' ') : 'msg' + x.payload[0]));
  clock.restore();
  s.stop();
  check('reconnection: text typed while connecting again quietly kept and sent in order with the keys; any input counts as in use',
    pasted && JSON.stringify(order) === JSON.stringify(['KeyA↓ KeyA↑', 'msg8', 'KeyB↓ KeyB↑']), JSON.stringify({ pasted, order }));
}

{
  // connected again quietly with several screens: the picture kept as it is (before, every screen black until the server drew
  // it all again); RemoteApp: its windows shown until the new connection's take their place (before, gone at once)
  const clock = testClock();
  const { s, wk } = await session();
  s.setMonitors([{ vx: 0, vy: 0, w: 1920, h: 1080, primary: true }, { vx: 1920, vy: 0, w: 1280, h: 1024, primary: false }], 0);
  const other = new El();
  other.ownerDocument = { defaultView: { innerWidth: 1280, innerHeight: 1024, addEventListener() {} } };
  s.addView(other, new El(), 1);
  s.setMonitors(s.screens, 0);                            // (both monitors in the layout before the cut)
  const { next } = cutWatch(s);
  const blank = () => s.sctx.calls.filter(([k]) => k === 'fillRect').length;
  const b0 = blank();
  const width0 = s.surface.width;
  s.connectedAt = Date.now() - 4000;
  wk.onmessage({ data: { t: 'end' } });
  await clock.advance(0);
  const w2 = await next(wk);
  const multi = [!!w2, blank() - b0, width0 === 3200];
  s.stop();
  const r = await session({ conn: { id: 'c', resize: 'fit', app: '||Notepad' } });
  r.wk.onmessage({ data: { t: 'frame', type: 2, d: new Uint8Array([0x00, 0x04, 0x00, 0x03, 16]) } });
  r.wk.onmessage({ data: { t: 'op', cmd: { op: 'window', id: 1, new: true, owner: 0, show: 5, title: 'Bloc de notas', x: 100, y: 50, w: 300, h: 200 } } });
  const rw = cutWatch(r.s);
  r.s.connectedAt = Date.now() - 4000;
  r.wk.onmessage({ data: { t: 'end' } });
  await clock.advance(0);
  const r2 = await rw.next(r.wk);
  const kept = r.s.rail.wins.size;
  r2?.onmessage({ data: { t: 'op', cmd: { op: 'desktop', began: true } } });
  const after = r.s.rail.wins.size;
  clock.restore();
  r.s.stop();
  check('reconnection: quietly with several screens, the picture kept; RemoteApp, its windows until the new connection\'s come',
    JSON.stringify([multi, !!r2, kept, after]) === JSON.stringify([[true, 0, true], true, 1, 0]), JSON.stringify({ multi, r2: !!r2, kept, after }));
}

// ------------------------------------------------------------ the password sealed

{
  // the RDP password given to the session sealed before anything is sent, with a key of the web session's CSRF token (as the
  // gateway opens it, Http::takePassword): neither its stream's request nor what the session keeps for connecting again
  // carries it in the clear (before, the tab held it so for the session's whole length, and sent it so)
  const s = new RdpSession({ container: new El(), canvas: new El(), keyboard: new El(), conn: { id: 'c', resize: 'fit' }, csrf: 'csrf-de-prueba', retries: 3, onState: () => {} });
  s.start({ password: 'Contraseña-1', user: 'ana' });
  for (let i = 0; i < 200 && !s.worker; i++) await new Promise((r) => setTimeout(r, 0));
  const body = s.worker?.msgs.find((m) => m.url)?.body || '';
  const sealed = JSON.parse(body || '{}').password_sealed;
  let opened = null;
  try {
    const enc = new TextEncoder(), b = Uint8Array.from(atob(sealed), (c) => c.charCodeAt(0));
    const key = await crypto.subtle.importKey('raw', await crypto.subtle.digest('SHA-256', enc.encode('MuDeskClient RDP password|csrf-de-prueba')), 'AES-GCM', false, ['decrypt']);
    opened = new TextDecoder().decode(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: b.subarray(0, 12) }, key, b.subarray(12)));
  } catch (e) { opened = 'not opened: ' + e.message; }
  s.stop();
  check('password: sealed with the web session\'s key before it is sent; neither the request nor the session keeps it in the clear',
    JSON.stringify([body.includes('Contrase'), JSON.stringify(s.extra).includes('Contrase'), 'password' in s.extra, opened, JSON.parse(body || '{}').user])
      === JSON.stringify([false, false, false, 'Contraseña-1', 'ana']), JSON.stringify({ inBody: body.includes('Contrase'), extra: Object.keys(s.extra), opened }));
}

// ------------------------------------------------------------ reconnection waits

{
  // after the first retry (1 s), each wait is up to half as long again at random: after the gateway restarted, every page
  // tried again at the same moments and most found it busy
  const { s, wk } = await session();
  const seen = [], st0 = globalThis.setTimeout;
  globalThis.setTimeout = (f, ms, ...a) => { if (ms >= 1000) seen.push(ms); return st0(f, ms, ...a); };
  wk.onmessage({ data: { t: 'end' } });
  await new Promise((r) => st0(r, 1100));
  s.worker.onmessage({ data: { t: 'end' } });
  globalThis.setTimeout = st0;
  await new Promise((r) => st0(r, 50));
  check('reconnection: 1 s first, then waits with some chance in them (2 to 3 s the second)', seen[0] === 1000 && seen[1] > 2000 && seen[1] <= 3000, JSON.stringify(seen));
  s.stop();                                              // (else its third try made a worker 2 to 3 s later, in another test)
}
{
  // a worker that could not start (its script not loaded: the network down just as the connection was tried again) ends
  // as a dropped connection and is tried again (it never said anything: the page stayed on "Reconnecting" for good); one
  // that was running and hit an error goes on
  const clock = testClock();
  const { s, wk, states } = await session();
  const n0 = workers.length;
  wk.onerror?.({ preventDefault() {}, message: 'a decoder' });   // (running: it spoke before)
  const stillOn = workers.length === n0 && !states.some((x) => x.startsWith('reconnecting'));
  wk.onmessage({ data: { t: 'end' } });               // the connection drops
  await clock.advance(1100);                          // the first try again: its worker cannot start
  let prevented = false;
  workers.at(-1).onerror?.({ preventDefault: () => { prevented = true; }, message: 'not loaded' });
  await clock.advance(3500);                          // the second (2 to 3 s later)
  const made = workers.length - n0;
  clock.restore();
  check('reconnection: a worker that could not start ends as a dropped connection and is tried again; a running one hitting an error goes on',
    stillOn && prevented && made === 2 && states.filter((x) => x === 'reconnecting:network').length === 2, JSON.stringify({ stillOn, prevented, made, states }));
  s.stop();
}

// ------------------------------------------------------------ copies within a canvas

{
  // a console scrolling (ScrBlt) and a graphics-pipeline copy within one surface: never a canvas drawn onto itself (the
  // browser copies all of it first: 6.7 ms for 64 x 16 pixels of 1920 x 1080), through a scratch canvas; the same copy
  const { s, wk } = await session();
  const selfDraws = [];
  const watch = (ctx, canvas, name) => {
    const d0 = ctx.drawImage?.bind(ctx);
    ctx.drawImage = (src, ...a) => { if (src === canvas) selfDraws.push(name); return d0?.(src, ...a); };
  };
  watch(s.sctx, s.surface, 'desktop');
  wk.onmessage({ data: { t: 'op', cmd: { op: 'copy', sx: 0, sy: 16, w: 640, h: 400, x: 0, y: 0 } } });
  s.gfx.apply({ op: 'create', id: 9, w: 256, h: 256 });
  const sf = s.gfx.surfaces.get(9);
  if (sf) watch(sf.ctx, sf.c, 'surface');
  s.gfx.apply({ op: 's2s', src: 9, dst: 9, rect: { l: 0, t: 16, r: 200, b: 216 }, pts: [[0, 0]] });
  const scratchUsed = !!s.copyTmp;
  check('copies within the desktop or a surface: never a canvas drawn onto itself', selfDraws.length === 0 && scratchUsed, JSON.stringify({ selfDraws, scratchUsed }));
  // a ScrBlt as large as its fields allow: its scratch canvas the desktop's size at most (before, 32767 x 8192: 1 GB kept)
  wk.onmessage({ data: { t: 'op', cmd: { op: 'copy', sx: 0, sy: 0, w: 32767, h: 8192, x: 0, y: 0 } } });
  check('a ScrBlt larger than the desktop: its scratch canvas the desktop\'s size at most', s.copyTmp.width <= s.surface.width && s.copyTmp.height <= s.surface.height,
    `${s.copyTmp.width} x ${s.copyTmp.height}`);
  s.stop();
}

{
  // pixel-by-pixel ROP drawing, 20 desktops a second at most: 50 PatBlts of the whole desktop (one byte each from a server)
  // drew 20, the rest left out (before, all of them: a whole getImageData and putImageData each)
  const { s, wk } = await session(), clock = testClock({ now: true });   // (all in the same second, however busy the computer)
  let reads = 0;
  s.sctx.getImageData = (x, y, w, h) => { reads++; return { data: new Uint8ClampedArray(w * h * 4) }; };
  s.sctx.putImageData = () => {};
  for (let i = 0; i < 50; i++) {
    wk.onmessage({ data: { t: 'op', cmd: { op: 'pattern', rop: 0x5a, x: 0, y: 0, w: s.surface.width, h: s.surface.height, brush: { style: 0, color: 0 }, color: 0, back: 0 } } });
  }
  clock.restore();
  check('ROP drawing: 20 desktops a second at most', reads === 20, `${reads} reads`);
  s.stop();
}
{
  // ... and drawn in a page less than a second old (performance.now() below 1000): before, the budget's fields were unset there,
  // their sum NaN, and every such order left out
  const now = performance.now;
  performance.now = () => 500;
  const { s, wk } = await session();
  let reads = 0;
  s.sctx.getImageData = (x, y, w, h) => { reads++; return { data: new Uint8ClampedArray(w * h * 4) }; };
  s.sctx.putImageData = () => {};
  wk.onmessage({ data: { t: 'op', cmd: { op: 'pattern', rop: 0x5a, x: 0, y: 0, w: 8, h: 8, brush: { style: 0, color: 0 }, color: 0, back: 0 } } });
  performance.now = now;
  check('ROP drawing: drawn in a page less than a second old', reads === 1, `${reads} reads`);
  s.stop();
}
{
  // every other drawing order (copies, fills, patterns, cached bitmaps), 150 desktops of pixels a second at most: 200
  // OpaqueRects of the whole desktop (a byte each from a server, 65,535 an update) drew 150, the rest left out, said once,
  // and the whole picture asked for a second later (before, all of them: 65 KB of orders froze the page)
  const { s, wk, from } = await session();
  const clock = testClock();
  s.sctx = new El().getContext();
  const warn0 = console.warn, warned = [];
  console.warn = (m) => warned.push(String(m));
  const fill = { op: 'fill', x: 0, y: 0, w: s.surface.width, h: s.surface.height, color: 0 };
  wk.onmessage({ data: { t: 'ops', cmds: Array.from({ length: 200 }, () => fill) } });
  const fills = s.sctx.calls.filter(([k]) => k === 'fillRect').length, asked = () => events(from).filter((e) => e === 'msg6').length;
  const before = asked();
  await clock.advance(1000);
  const after = asked();
  console.warn = warn0;
  clock.restore();
  s.stop();
  check('drawing orders: 150 desktops a second at most, the rest left out, said once, the picture asked for again',
    fills === 150 && warned.filter((m) => /past 150 desktops/.test(m)).length === 1 && before === 0 && after === 1, JSON.stringify({ fills, warned, before, after }));
}
{
  // changes of the desktop's size, 150 a second at most: 1,000 of them cleared as many desktops, uncounted; past that, the
  // last one a second later, and the picture asked for again. A first one much larger than the canvas there was, at once
  const clock = testClock({ now: true });
  const { s, wk, from } = await session();
  await clock.advance(1100);
  Object.assign(s.surface, { width: 300, height: 150 });
  s.sctx = new El().getContext();
  const size = (w, h) => wk.onmessage({ data: { t: 'gfx', ops: [{ op: 'reset', w, h }] } });
  size(8192, 8192);
  const first = [s.surface.width, s.surface.height];
  for (let i = 1; i <= 1000; i++) size(8192, 8192 - i % 2);
  size(1920, 1080);
  const cleared = s.sctx.calls.filter(([k]) => k === 'fillRect').length, asked = () => events(from).filter((e) => e === 'msg6').length, before = asked();
  await clock.advance(1000);
  const after = [s.surface.width, s.surface.height, asked() - before];
  clock.restore();
  s.stop();
  check('desktop sizes: 150 a second at most, the last one made a second later; the first at once', first.join() === '8192,8192' && cleared === 150 && after.join() === '1920,1080,1',
    JSON.stringify({ first, cleared, after }));
}
{
  // a recording stopped, its last piece on its way, and another one started and stopped before that piece is answered: said
  // that it is being sent until the second's own last piece is there (before, no longer once the first's was, with the second
  // still to go: its user told that all was sent, and a connection made again could cut it). And a piece of the first refused
  // by the gateway while the second is made: it goes on (before, given up for it), and the first alone is given up
  const { s, wk } = await session();
  const status = (j) => wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  const said = [], fetch0 = globalThis.fetch;
  let out = [], given = [];
  s.onRecording = (on, by, err, sending) => said.push(on ? 'on' : sending ? 'sending' : 'off');
  globalThis.fetch = () => new Promise((r) => out.push(r));
  const settle = async () => { for (let i = 0; i < 6; i++) await tick(); };
  const answer = async (list, status = 200) => { for (const r of list) r({ ok: status === 200, status }); await settle(); };
  const begin = async (gen) => {                         // (the page's recorder: a double in its place, with its own send)
    status({ recording: true, record_by: 'owner', record_video: gen });
    await settle();
    const { send } = s.recorder, piece = (n, flags) => send(Uint8Array.of(22, gen, 0, n, 0, 0, 0, flags, 65));
    s.lane.rec = [];
    s.recorder = { gen, sentLast: false, done: false, dispose() {}, abandon() { given.push(gen); }, stop() { if (!this.done) { this.done = this.sentLast = true; piece(1, 2); } } };
    return piece;
  };
  const first = await begin(1);
  await answer(out.splice(0));
  first(0, 1);
  await answer(out.splice(0));
  status({ recording: false });
  await settle();
  const last1 = out.splice(0);
  const second = await begin(2);
  second(0, 1);
  status({ recording: false });
  await settle();
  await answer(last1);
  const before = [said.at(-1), s.recEnds.size];
  await answer(out.splice(0));
  await answer(out.splice(0));
  const after = [said.at(-1), s.recEnds.size];
  const third = await begin(3);
  await answer(out.splice(0));
  third(0, 1);
  await settle();
  const old = out.splice(0);
  (await begin(4))(0, 1);
  given = [];
  await answer(old, 404);
  await settle();
  const going = [given.join('+'), s.recorder.gen, out.length];
  globalThis.fetch = fetch0;
  s.stop();
  check('recordings in the page one after the other: the second said until its own last piece is there, and not given up for a piece of the first',
    before.join() === 'sending,1' && after.join() === 'off,0' && going.join() === '3,4,1', JSON.stringify({ before, after, going }));
}
{
  // a recording started while what is left of the one before goes: all of both sent, the first's before, its last piece too,
  // which its recorder made later (before, what waited of the first was left out); said as recorded while the second is
  // made, then as being sent until both last pieces are there. And the connection cut, the session ended by its user or its
  // page left while one stopped is still ending (up to some 10 s): that one let go too, and nothing of it goes to the
  // session connected again, whose first recording has the same number (before, its last piece ended that one)
  const said = [], sent = [], fetch0 = globalThis.fetch;
  let out = [];
  globalThis.fetch = (url, o) => { if (o.body?.[4] === 22) sent.push([o.body[5], new DataView(o.body.buffer).getUint32(7, true), o.body[11]].join(':')); return new Promise((r) => out.push(r)); };
  const settle = async () => { for (let i = 0; i < 6; i++) await tick(); };
  const all = async () => { for (let i = 0; i < 12; i++) { out.splice(0).forEach((r) => r({ ok: true, status: 200 })); await settle(); } };
  const open = async () => {
    const x = await session(), status = (j, w = x.wk) => w.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
    x.s.onRecording = (on, by, err, sending) => said.push(on ? 'on' : sending ? 'sending' : 'off');
    const begin = async (gen, w) => {                    // (a double of the page's recorder, which makes its last piece when told)
      status({ recording: true, record_by: 'owner', record_video: gen }, w);
      const { send } = x.s.recorder;
      await all();
      sent.length = 0;
      let n = 0;
      const r = x.s.recorder = { gen, sentLast: false, done: false, gone: 0, abandon() {}, stop() { this.done = true; }, dispose() { this.gone++; },
        piece: (flags = 0) => { if (r.gone) return; if (flags & 2) r.sentLast = true; send(Uint8Array.of(22, gen, 0, n++, 0, 0, 0, flags, 65)); } };
      return r;
    };
    return { ...x, status, begin };
  };
  const a = await open();
  const one = await a.begin(1);
  one.piece(1); one.piece(); one.piece();                // (the first out, two waiting)
  a.status({ recording: false });
  await settle();
  const gone = [];
  // (the real one of the second says at once that this browser cannot record: 2:0:5, as the page's own test of it)
  a.status({ recording: true, record_by: 'owner', record_video: 2 });
  one.piece(2);
  const real = a.s.recorder;
  a.status({ recording: false });
  const both = [said.join(), a.s.recEnds.size];
  await all();
  both.push(said.at(-1), a.s.recEnds.size, sent.join(' '));
  for (const end of [(x) => x.wk.onmessage({ data: { t: 'end', err: 'network' } }), (x) => x.s.stop(), (x) => x.s.dispose()]) {
    const x = await open(), r = await x.begin(1);
    r.piece(1);
    x.status({ recording: false });                      // (still ending: its last piece not made yet)
    await all();
    said.length = 0;
    end(x);
    await settle();
    gone.push([r.gone, x.s.recEnds.size, said.join()].join());
    x.s.stop();
  }
  globalThis.fetch = fetch0;
  a.s.stop();
  check('recordings in the page: the rest of one stopped goes while the next one is made, its last piece too; one still ending let go with the connection, the session or the page, and no longer said',
    real.gen === 2 && JSON.stringify(both) === JSON.stringify(['on,sending,on,sending', 2, 'off', 0, '1:0:1 1:1:0 1:2:0 2:0:5 1:3:2'])
      && gone.join(' ') === '1,0,off 1,0,off 1,0,off', JSON.stringify({ both, gone }));
}
{
  // the server's sound, 8 million bytes decoded a second at most, 2,048 more a piece: of 65,535 pieces of a sample (before,
  // all of them), said once, no picture asked for; 300 of 64 KB, of which only what is to be heard is decoded. 30 s of a
  // session's come at once after a cut in the network, in pieces of 10 ms, and the live ones of that second: heard the same
  // as with no limit (counted all as they came, a third of them were left out, the newest). And a list of formats come once
  // the second is full: used from the next piece on (left out, what came later was played in the formats of before)
  const { AudioPlayer } = await import('../public/assets/audio.js');
  const clock = testClock({ now: true }), warn0 = console.warn, warned = [];
  console.warn = (m) => warned.push(String(m));
  const { s, wk, from } = await session();
  const t0 = performance.now(), now = () => (performance.now() - t0) / 1000;
  const player = (may) => {
    const ctx = { state: 'running', destination: {}, made: [], bytes: 0, get currentTime() { return now(); }, close: async () => {},
      createBuffer: (ch, n, rate) => ({ rate, duration: n / rate, copyToChannel() { ctx.bytes += n; } }),
      createBufferSource() {
        const src = { connect() {}, disconnect() { src.gone = true; }, start(at) { src.at = at; ctx.made.push(src); }, stop(at) { src.cut = at; } };
        return src;
      } };
    return Object.assign(new AudioPlayer(may), { ctx });
  };
  const formats = (rate, ch) => new Uint8Array([70, ...new TextEncoder().encode(JSON.stringify([{ tag: 1, ch, rate, bits: 16, align: 2 * ch }]))]);
  const give = (d) => wk.onmessage({ data: { t: 'frame', type: 7, d } }), wave = (n) => { const d = new Uint8Array(3 + n); d[0] = 87; return d; };
  const flood = async (d, n) => {
    s.audio = player(s.maySound);
    await clock.advance(1100);
    give(formats(192000, 2));
    for (let i = 0; i < n; i++) give(d);
    return s.audio.ctx.made.length;
  };
  const tiny = await flood(wave(4), 65535);
  give(formats(48000, 1));
  await clock.advance(1100);
  give(wave(9600));
  await clock.advance(300);
  const list = s.audio.ctx.made.at(-1).buffer.rate, large = await flood(wave(65532), 300);
  const heard = [];
  for (const may of [s.maySound, undefined]) {
    s.audio = player(may);
    await clock.advance(1100);
    give(formats(44100, 2));
    const start = now(), d = wave(1764);
    for (let i = 0; i < 100; i++) { give(d); await clock.advance(10); }
    for (let i = 0; i < 3000; i++) give(d);
    for (let i = 0; i < 100; i++) { give(d); await clock.advance(10); }
    await clock.advance(300);
    const live = s.audio.ctx.made.filter((x) => !x.gone && !(x.cut <= x.at));
    heard.push([live.length, live.map((x) => (x.at - start).toFixed(3)).join()]);
  }
  const asked = events(from).filter((e) => e === 'msg6').length, said = warned.filter((m) => /sound past 8 million/.test(m)).length;
  console.warn = warn0;
  clock.restore();
  s.stop();
  check('sound: 8 million bytes decoded a second at most, the rest left out, said once; a burst after a cut heard as with no limit, nothing of the live sound lost; the formats kept',
    tiny > 3000 && tiny <= 3900 && large <= 60 && list === 48000 && heard[0][1] === heard[1][1] && heard[0][0] >= 200 && heard[0][0] < 260 && asked === 0 && said === 1,
    JSON.stringify({ tiny, large, list, heard: heard.map(([n]) => n), same: heard[0][1] === heard[1][1], asked, said }));
}
{
  // ... by the desktop as it is, from the moment its size comes: a RemoteApp's canvas is 300 x 150 until then, and in that
  // same second a whole 4K picture in bitmaps of 64 x 64 was drawn in part (1,647 of 2,040). A server that changes the size
  // again and again gets no new budget: 150 of its largest desktop in all
  const clock = testClock({ now: true }), ImageData0 = globalThis.ImageData;
  globalThis.ImageData = class { constructor(data, w, h) { Object.assign(this, { data, w, h }); } };
  const { s, wk } = await session();
  Object.assign(s.surface, { width: 300, height: 150 });
  await clock.advance(2000);
  wk.onmessage({ data: { t: 'bytes', n: 0, at: 0 } });   // (a second begins, the desktop not known yet)
  const size = (w, h) => wk.onmessage({ data: { t: 'frame', type: 2, d: Uint8Array.of(w & 255, w >> 8, h & 255, h >> 8, 16) } });
  size(3840, 2160);
  const calls = [], put = () => calls.filter((k) => k === 'putImageData').length;
  s.sctx = new Proxy({}, { get: (o, k) => (k in o ? o[k] : (...a) => { calls.push(k); }), set: (o, k, v) => { o[k] = v; return true; } });
  const rects = [];
  for (let y = 0; y < 2160; y += 64) for (let x = 0; x < 3840; x += 64) rects.push({ x, y, w: 64, h: 64, cw: 64, ch: 64, px: { buffer: new ArrayBuffer(0) } });
  wk.onmessage({ data: { t: 'rects', rects } });
  const first = [put(), rects.length];
  size(1280, 720);
  await clock.advance(2000);
  const warn0 = console.warn;
  console.warn = () => {};
  let px = 0;
  for (let i = 0; i < 400; i++) {
    const [w, h] = i % 2 ? [1920, 1080] : [1280, 720];
    const was = s.surface.width;
    size(w, h);
    if (s.surface.width !== was) px += w * h;             // (each size a desktop cleared: it counts too)
    const n = calls.filter((k) => k === 'fillRect').length;
    wk.onmessage({ data: { t: 'ops', cmds: [{ op: 'fill', x: 0, y: 0, w, h, color: 0 }] } });
    if (calls.filter((k) => k === 'fillRect').length > n) px += w * h;
  }
  console.warn = warn0;
  clock.restore();
  globalThis.ImageData = ImageData0;
  s.stop();
  check('drawing: the first picture whole in the second its size comes; no new budget for a server that changes the size all the time',
    first[0] === first[1] && px <= 150 * 1920 * 1080 && px > 140 * 1920 * 1080, JSON.stringify({ first, desktops: px / (1920 * 1080) }));
}
{
  // ... one of a negative width and height too (the canvas draws it to the left and above: before, uncounted), and the
  // bitmaps of the updates
  const { s, wk } = await session();
  s.sctx = new El().getContext();
  const warn0 = console.warn, I0 = globalThis.ImageData, W = s.surface.width, H = s.surface.height;
  console.warn = () => {};
  globalThis.ImageData = class { constructor(d, w, h) { Object.assign(this, { d, w, h }); } };
  const count = (k, m) => { s.sctx.calls.length = 0; s.spent.at = -Infinity; wk.onmessage({ data: m }); return s.sctx.calls.filter(([c]) => c === k).length; };
  const fills = count('fillRect', { t: 'ops', cmds: Array.from({ length: 200 }, () => ({ op: 'fill', x: W, y: H, w: -W, h: -H, color: 0 })) });
  const puts = count('putImageData', { t: 'rects', rects: Array.from({ length: 200 }, () => ({ x: 0, y: 0, w: W, h: H, cw: W, ch: H, px: new Uint32Array(1) })) });
  globalThis.ImageData = I0;
  console.warn = warn0;
  s.stop();
  check('drawing orders: one of a negative size counts as it is drawn; an update\'s bitmaps count too', fills === 150 && puts === 150, `${fills} fills, ${puts} bitmaps`);
}
{
  // what an order takes whatever its size: orders of a pixel, or of none, went by the 65,535 an update uncounted (a pattern
  // brush each: 9 s of the page). 1 s of work a second (WORK), told once; then nothing more until a second after it was
  // reached, however long the drawing took, so that the page has that second for its user; Windows' own still drawn after
  const now = performance.now;
  let at = 5000;
  performance.now = () => at;
  const { s, wk } = await session();
  s.sctx = new El().getContext();
  const warn0 = console.warn, warned = [];
  console.warn = (m) => warned.push(String(m));
  const orders = (n, o) => { s.sctx.calls.length = 0; wk.onmessage({ data: { t: 'ops', cmds: Array.from({ length: n }, () => o) } }); return s.sctx.calls.filter(([k]) => k === 'fillRect').length; };
  const fill = { op: 'fill', x: 1, y: 1, w: 1, h: 1, color: 0 }, seen = [];
  at += 1001;
  seen.push(orders(200000, fill));                      // (4 us each: 100,000, and half of the second gone)
  at += 1500;
  seen.push(orders(200000, fill));
  seen.push(orders(400000, { ...fill, w: 0, h: 0 }));   // (the rest, then nothing: 1.5 s went by drawing it)
  s.sctx.fillRect = () => { at += 1; };                  // (each takes a whole millisecond of this clock)
  at += 1001;
  orders(300000, fill);
  delete s.sctx.fillRect;
  at += 900;
  seen.push(orders(10, fill));                          // (0.9 s after the limit was reached: not yet)
  at += 200;
  seen.push(orders(10, fill));
  console.warn = warn0;
  performance.now = now;
  s.stop();
  check('drawing orders: 1 s of work a second at most whatever their size, told once, the second after it left to the page',
    JSON.stringify(seen) === '[200000,200000,50000,0,10]' && warned.length === 1 && /1 s of work/.test(warned[0]), JSON.stringify({ seen, warned }));
}
{
  // a recording measured by its own time: played 50 times as fast (made into a video), three seconds of it with 100
  // desktops of drawing each are all drawn; more than the limit in one of its seconds, not (before, by the clock on the
  // wall: a console's text or a scroll left out of the video)
  const p = new RdpSession({ container: new El(), canvas: new El(), keyboard: new El(), conn: { id: '', name: '' }, csrf: 'x', retries: 0,
    replay: { sid: 'abc', from: 0, speed: 1, video: true }, onState: () => {} });
  p.start();
  await tick();
  const pw = workers.at(-1), warn0 = console.warn;
  console.warn = () => {};
  p.sctx = new El().getContext();
  const whole = { op: 'fill', x: 0, y: 0, w: p.surface.width, h: p.surface.height, color: 0 };
  const at = (ms, n) => { p.sctx.calls.length = 0; pw.onmessage({ data: { t: 'ops', ms, cmds: Array.from({ length: n }, () => whole) } }); return p.sctx.calls.filter(([k]) => k === 'fillRect').length; };
  const seen = [at(10, 100), at(1020, 100), at(2030, 100), at(2040, 100), at(3040, 1), at(0, 100)];   // (the last: played again)
  console.warn = warn0;
  p.stop();
  check('recording: its drawing measured by its own seconds, not the clock\'s', seen.join() === '100,100,100,50,1,100', seen.join());
}
{
  // the console and the trace: 50 lines a second at most, said once (before, a line for each piece of refused data: 65,535
  // an update, 0.1 ms each); new pointers, a second of work too (a picture encoded each)
  const { s, wk } = await session();
  const warn0 = console.warn, warned = [];
  console.warn = (m) => warned.push(String(m));
  for (let i = 0; i < 1000; i++) wk.onmessage({ data: { t: 'log', msg: 'bitmap: bad' } });
  const lines = [warned.length, warned.filter((m) => /past 50 a second/.test(m)).length];
  const I0 = globalThis.ImageData, ce = document.createElement;
  let made = 0;
  globalThis.ImageData = class {};
  document.createElement = (t) => { const c = ce(t); c.toDataURL = () => { made++; return 'data:,'; }; return c; };
  const d = new Uint8Array(1 + 16 + 4);                  // (a new pointer of 1 x 1 at 32 bits)
  d[0] = 11; d[1] = 32; d[9] = 1; d[11] = 1; d[15] = 4;
  s.spent.at = -Infinity;
  for (let i = 0; i < 3000; i++) wk.onmessage({ data: { t: 'frame', type: 1, d } });
  globalThis.ImageData = I0;
  document.createElement = ce;
  console.warn = warn0;
  s.stop();
  check('the console\'s lines and the new pointers of a second within limits, said once', lines.join() === '51,1' && made === 1250, JSON.stringify({ lines, made }));
}
{
  // cached bitmaps kept as they came, made into a canvas when drawn again: 1,000 cached, none drawn, made none (before,
  // each at once: 65,535 canvases an update); drawn three times, made once. Glyphs made into paths at once, 8 million bits a
  // second at most: one 2 KB glyph's cell defined again 1,000 times made 488 (before, all: 65 million rectangles of paths
  // an update), the rest left out, said once, its cell emptied (its text draws without it)
  const { s, wk } = await session();
  s.sctx = new El().getContext();
  const P0 = globalThis.Path2D, ce = document.createElement, warn0 = console.warn, warned = [];
  let paths = 0, canvases = 0;
  globalThis.Path2D = class { constructor() { paths++; } rect() {} };
  document.createElement = (t) => { canvases++; return ce(t); };
  console.warn = (m) => warned.push(String(m));
  const cmds = [];
  for (let i = 0; i < 1000; i++) cmds.push({ op: 'cache', id: 1, idx: i % 600, w: 2, h: 2, px: new Uint32Array(4) });
  cmds.push({ op: 'glyph', key: 5, w: 8, h: 8, bits: new Uint8Array(8).fill(0xaa) });
  wk.onmessage({ data: { t: 'ops', cmds } });
  const idle = [paths, canvases];
  const text = (key) => ({ op: 'text', color: 0, glyphs: [key, 0, 0, key, 8, 0], x: 0, y: 0, w: 16, h: 8 }), mem = { op: 'mem', id: 1, idx: 3, x: 0, y: 0, w: 2, h: 2, sx: 0, sy: 0, rop: 0xcc };
  wk.onmessage({ data: { t: 'ops', cmds: [text(5), mem, text(5), mem, mem] } });
  const fills = () => s.sctx.calls.filter(([k]) => k === 'fill').length;
  const drawn = [paths, canvases, fills(), s.sctx.calls.filter(([k]) => k === 'drawImage').length];
  paths = 0;
  wk.onmessage({ data: { t: 'ops', cmds: Array.from({ length: 1000 }, () => ({ op: 'glyph', key: 9, w: 128, h: 128, bits: new Uint8Array(2048) })) } });
  const f0 = fills();
  wk.onmessage({ data: { t: 'ops', cmds: [text(9)] } });
  const big = [paths, warned.filter((m) => /glyphs past 8 million bits/.test(m)).length, fills() - f0];
  globalThis.Path2D = P0;
  document.createElement = ce;
  console.warn = warn0;
  s.stop();
  check('drawing orders: a cached bitmap\'s canvas made when it is drawn again, once; glyphs 8 million bits a second at most',
    JSON.stringify([idle, drawn, big]) === '[[1,0],[1,1,4,2],[488,1,0]]', JSON.stringify({ idle, drawn, big }));
}
{
  // no legitimate drawing left out: a whole picture of four 4K screens in bitmaps of 64 x 64 (8,100), all new, all drawn, and no
  // canvas made (before, 4,096 a second at most, the rest not drawn: two 1440p screens with a console each already sent 5,676);
  // 3,000 drawn three times each: all of them, the canvases with half of the second's work at most. A hostile server's: 65,535
  // of 1 x 1 in an update, three times each, end with their second of work, said once; 200 of 1024 x 1024 drawn a pixel at a
  // time, whose canvases take 60 ms each, 7 made at most
  const run = async (n, side, times, size = side) => {
    const { s, wk } = await session();
    s.sctx = Object.assign(new El(), { width: 7680, height: 4320 }).getContext();
    const ce = document.createElement, warn0 = console.warn, warned = [];
    let canvases = 0;
    document.createElement = (t) => { canvases++; return ce(t); };
    console.warn = (m) => warned.push(String(m));
    const px = new Uint32Array(side * side), cmds = [];
    for (let i = 0; i < n; i++) cmds.push({ op: 'cache', id: i >> 12, idx: i & 4095, w: side, h: side, px });
    for (let k = 0; k < times; k++) for (let i = 0; i < n; i++) cmds.push({ op: 'mem', id: i >> 12, idx: i & 4095, x: i % 120 * 64, y: (i / 120 | 0) % 67 * 64, w: size, h: size, sx: 0, sy: 0, rop: 0xcc });
    wk.onmessage({ data: { t: 'ops', cmds } });
    const drawn = s.sctx.calls.filter(([k]) => k === 'drawImage' || k === 'putImageData').length;
    document.createElement = ce;
    console.warn = warn0;
    s.stop();
    return [drawn, canvases, warned.filter((m) => /past 150 desktops/.test(m)).length];
  };
  const whole = await run(8100, 64, 1), often = await run(3000, 32, 3), tiny = await run(65535, 1, 3), wide = await run(200, 1024, 3, 1);
  check('drawing orders: every new cached bitmap drawn, however many, and drawn again; a hostile server\'s within their second of work, said once',
    whole.join() === '8100,0,0' && often[0] === 9000 && often[1] > 0 && often[1] <= 2000 && often[2] === 0
      && tiny[0] <= 100000 && tiny[1] <= 2000 && tiny[2] === 1 && wide[0] === 600 && wide[1] === 7, JSON.stringify({ whole, often, tiny, wide }));
}
{
  // a cached bitmap gives the same pixels as it came (the first time) and from its canvas (from the second on), from a point of
  // it, within the bounds, the screen and itself; another ROP too, on what there is
  const { s, wk } = await session();
  const ce = document.createElement, B = [8, 6], W = 20, H = 16, op = (cmd) => wk.onmessage({ data: { t: 'op', cmd } });
  document.createElement = () => ({ getContext() { return this.p ||= new Pixels(this.width, this.height, 0); }, get px() { return this.p.px; } });
  const px = Uint32Array.from({ length: B[0] * B[1] }, (_, i) => (0xff000000 | (i + 1) * 0x010305) >>> 0), bad = [];
  let made = 0;
  for (const [x, y, w, h, sx, sy, clip, rop] of [[3, 2, 8, 6, 0, 0, null, 0xcc], [3, 2, 4, 3, 2, 1, null, 0xcc], [3, 2, 8, 6, 0, 0, { l: 5, t: 3, r: 8, b: 5 }, 0xcc],
    [2, 9, 6, 5, 1, 1, { l: 0, t: 0, r: 4, b: 30 }, 0xcc], [16, 12, 8, 6, 0, 0, null, 0xcc], [1, 1, 12, 12, 2, 2, null, 0xcc], [-3, -2, 8, 6, 0, 0, null, 0xcc],
    [4, 4, 8, 6, 0, 0, { l: 6, t: 5, r: 9, b: 7 }, 0x66], [4, 4, 5, 4, 2, 1, null, 0x88]]) {
    op({ op: 'cache', id: 1, idx: 5, w: B[0], h: B[1], px });
    const back = 0xff336699, c = clip || { l: 0, t: 0, r: W, b: H }, mix = (a, b) => ((rop === 0xcc ? a : rop === 0x66 ? a ^ b : a & b) | 0xff000000) >>> 0;
    const want = Array.from({ length: W * H }, (_, i) => {
      const X = i % W, Y = i / W | 0, u = X - x + sx, v = Y - y + sy;
      return X >= x && X < x + w && Y >= y && Y < y + h && X >= c.l && X <= c.r && Y >= c.t && Y <= c.b && u >= 0 && v >= 0 && u < B[0] && v < B[1] ? mix(px[v * B[0] + u], back) : back;
    }).join();
    // (the double's drawImage does not clip: from the canvas only what needs no clip)
    for (const again of !clip && x >= 0 && x + w <= W && w <= B[0] || rop !== 0xcc ? [0, 1, 2] : [0]) {
      s.sctx = new Pixels(W, H, back);
      op({ op: 'mem', id: 1, idx: 5, x, y, w, h, sx, sy, rop, ...(clip ? { clip } : {}) });
      if (s.sctx.px.join() !== want) bad.push([x, y, w, h, sx, sy, rop, again].join());
      if (s.sctx.calls.includes('drawImage')) made++;
    }
  }
  document.createElement = ce;
  s.stop();
  check('drawing orders: a cached bitmap drawn as it came and from its canvas, the same pixels', bad.length === 0 && made === 4, JSON.stringify({ bad, made }));
}

{
  // a worker that never answers the 'stop' (busy in a long decode a hostile server asked for): ended by force after 3 s,
  // the session said ended (before, Disconnect did nothing until the page was closed)
  const { s, wk } = await session();
  let gone = false;
  wk.terminate = () => { gone = true; };
  s.stop();
  await new Promise((r) => setTimeout(r, 3200));
  check('a worker that never ends after Disconnect: ended by force', gone && s.worker === null && s.ended?.end === 'user', JSON.stringify({ gone, ended: s.ended }));
}

// ------------------------------------------------------------ graphics ops of several areas

{
  // an op of several areas (fill, cache to surface, surface to surface, video) draws them all on the surface before it copies
  // them to the desktop: a surface written after a copy of it in the same task is copied whole first (a fill of four
  // rectangles on 1920 x 1080 took 18 ms, 0.2 ms this way); an area drawn over one not copied yet has it copied first. A
  // video frame is drawn once through all its areas (each drawing converts the whole frame: 7 ms at 1920 x 1080)
  const { s } = await session();
  const log = [];
  const rec = (tag) => new Proxy({}, { get: (o, k) => (k in o ? o[k] : (...a) => log.push(tag + k)), set: (o, k, v) => { o[k] = v; return true; } });
  s.gfx.apply({ op: 'create', id: 3, w: 512, h: 512 });
  s.gfx.apply({ op: 'create', id: 4, w: 512, h: 512 });
  s.gfx.apply({ op: 'map', id: 3, x: 0, y: 0 });
  s.gfx.cache.set(1, Object.assign(new El(), { width: 32, height: 32 }));
  s.gfx.surfaces.get(3).ctx = rec('s.');
  s.sctx = rec('d.');
  const run = (o) => { log.length = 0; s.gfx.apply(o); return log.filter((x) => /drawImage|fillRect|clip/.test(x)).join(' '); };
  const a = (l, t, w, h) => ({ l, t, r: l + w, b: t + h });
  let closed = 0;
  const got = {
    fill: run({ op: 'fill', id: 3, color: 0x123456, rects: [a(0, 0, 10, 10), a(20, 0, 10, 10), a(40, 0, 10, 10)] }),
    overlap: run({ op: 'fill', id: 3, color: 0x123456, rects: [a(0, 0, 10, 10), a(5, 5, 10, 10), a(40, 0, 10, 10)] }),
    c2s: run({ op: 'c2s', id: 3, slot: 1, pts: [[0, 0], [100, 0]] }),
    s2s: run({ op: 's2s', src: 4, dst: 3, rect: a(0, 0, 16, 16), pts: [[0, 0], [100, 0]] }),
    video: run({ op: 'video', id: 3, frame: { close: () => closed++ }, rects: [a(0, 0, 16, 16), a(64, 0, 16, 16), a(0, 64, 16, 16)] }),
  };
  const want = {
    fill: 's.fillRect s.fillRect s.fillRect d.drawImage d.drawImage d.drawImage',
    overlap: 's.fillRect d.drawImage s.fillRect s.fillRect d.drawImage d.drawImage',
    c2s: 's.drawImage s.drawImage d.drawImage d.drawImage',
    s2s: 's.drawImage s.drawImage d.drawImage d.drawImage',
    video: 's.clip s.drawImage d.drawImage d.drawImage d.drawImage',
  };
  check('graphics: an op of several areas draws them all on the surface, then copies them to the desktop; a video frame drawn once',
    JSON.stringify(got) === JSON.stringify(want) && closed === 1, JSON.stringify({ got, closed }));
  s.stop();
}
{
  // ... a video frame that cannot be drawn (closed, or of another size) leaves its surface unclipped, and is closed (before,
  // every later drawing on the surface stayed inside the frame's areas, and the frame held the decoder's memory)
  const { s } = await session();
  s.gfx.apply({ op: 'create', id: 3, w: 512, h: 512 });
  const log = [];
  s.gfx.surfaces.get(3).ctx = new Proxy({}, { get: (o, k) => (k in o ? o[k] : k === 'drawImage' ? () => { throw new Error('InvalidStateError'); } : () => log.push(k)),
    set: (o, k, v) => { o[k] = v; return true; } });
  let thrown = '', closed = 0;
  try {
    s.gfx.apply({ op: 'video', id: 3, frame: { close: () => closed++ }, rects: [{ l: 0, t: 0, r: 16, b: 16 }, { l: 64, t: 0, r: 80, b: 16 }] });
  } catch (e) {
    thrown = e.message;
  }
  const n = (k) => log.filter((x) => x === k).length;
  check('graphics: a video frame that cannot be drawn leaves its surface unclipped, and is closed',
    n('save') === 1 && n('restore') === 1 && closed === 1 && thrown === 'InvalidStateError', JSON.stringify({ log, closed, thrown }));
  s.stop();
}

// ------------------------------------------------------------ graphics of no size

{
  // a bitmap or a graphics pipeline rectangle of width or height 0 (from a server that sends one) draws nothing: the
  // browser's ImageData and getImageData throw for 0, uncaught on the page's main thread
  const { s, wk } = await session();
  const ImageData0 = globalThis.ImageData;
  globalThis.ImageData = class { constructor(data, w, h) { if (!w || !h) throw new Error('IndexSizeError'); Object.assign(this, { data, w, h }); } };
  const thrown = [];
  const run = (f) => { try { f(); } catch (e) { thrown.push(e.message); } };
  run(() => wk.onmessage({ data: { t: 'rects', rects: [{ x: 0, y: 0, w: 0, h: 64, cw: 0, ch: 64, px: new Uint8Array(0) }] } }));
  run(() => s.gfx.apply({ op: 'create', id: 7, w: 64, h: 64 }));
  const surf = s.gfx.surfaces.get(7);
  if (surf) surf.ctx = new Proxy({ calls: [] }, { get: (o, k) => (k in o ? o[k] : k === 'getImageData' ? (x, y, w, h) => { if (!w || !h) throw new Error('IndexSizeError'); return { data: [] }; } : () => {}) });
  run(() => s.gfx.apply({ op: 'px', id: 7, x: 0, y: 0, w: 0, h: 64, px: new Uint8Array(0) }));
  run(() => s.gfx.apply({ op: 'alpha', id: 7, x: 0, y: 0, w: 0, h: 64, a: new Uint8Array(0) }));
  globalThis.ImageData = ImageData0;
  check('graphics: a bitmap or a rectangle of no size draws nothing, never throws', thrown.length === 0, JSON.stringify(thrown));
  s.stop();
}

// ------------------------------------------------------------ audio

{
  // a format the gateway should never have taken (no channels, a rate of 0, an IMA ADPCM block of 0 or odd) drops its
  // chunks: decodeAudio() or the Web Audio API threw on every one of them, in the middle of the session's frames
  const { AudioPlayer, decodeAudio } = await import('../public/assets/audio.js');
  const played = [];
  const ctx = {
    state: 'running', currentTime: 0, destination: {},
    createBuffer(ch, n, rate) {
      if (!(rate >= 3000 && rate <= 768000) || !(n > 0) || !(ch > 0)) throw new Error('NotSupportedError');
      return { duration: n / rate, copyToChannel() {} };
    },
    createBufferSource() { return { connect() {}, start() { played.push(1); } }; },
  };
  const p = new AudioPlayer();
  p.ctx = ctx;
  const fmts = [{ tag: 1, ch: 2, rate: 44100, bits: 16, align: 4 }, { tag: 1, ch: 0, rate: 44100, bits: 16, align: 0 },
    { tag: 6, ch: 1, rate: 0, bits: 8, align: 1 }, { tag: 0x11, ch: 2, rate: 22050, bits: 4, align: 0 },
    { tag: 0x11, ch: 2, rate: 22050, bits: 4, align: 2047 }, { tag: 0x11, ch: 1, rate: 22050, bits: 4, align: 2 }];
  p.onMessage(new Uint8Array([70, ...new TextEncoder().encode(JSON.stringify(fmts))]));
  const thrown = [];
  fmts.forEach((f, i) => {
    try { p.onMessage(new Uint8Array([87, i, 0, ...new Uint8Array(4096).fill(7)])); } catch (e) { thrown.push(i + ': ' + e.message); }
  });
  check('audio: chunks of a format the page cannot play dropped, never thrown (the good one still played)',
    thrown.length === 0 && played.length === 1 && decodeAudio(fmts[4], new Uint8Array(4096)).length === 0, JSON.stringify({ thrown, played: played.length }));
  // a recording played: the microphone on a line of its own (it does not push the session's sound back), nothing before
  // its format, nothing of a format it could not have had, nothing muted
  const starts = [];
  ctx.createBufferSource = () => ({ connect() {}, start(at) { starts.push(at); }, stop() {}, disconnect() {} });
  const q = new AudioPlayer();
  q.ctx = ctx;
  q.onMessage(new Uint8Array([70, ...new TextEncoder().encode(JSON.stringify([fmts[0]]))]));
  q.micData(new Uint8Array(882));                       // no format yet
  q.micFormat(Uint8Array.of(1, 0x44, 0xac, 0, 0, 1));    // 44100 Hz, mono
  q.onMessage(new Uint8Array([87, 0, 0, ...new Uint8Array(17640)]));   // 0.1 s of the session's sound
  q.micData(new Uint8Array(8820));                      // 0.1 s of the microphone
  q.micData(new Uint8Array(8820));
  const heard = starts.map((x) => +x.toFixed(3));
  q.micFormat(Uint8Array.of(1, 0, 0, 0, 0, 1));          // a rate of 0: no format
  const badFmt = q.micFmt;
  q.micData(new Uint8Array(8820));
  q.micFormat(Uint8Array.of(1, 0x44, 0xac, 0, 0, 1));
  q.setMuted(true);
  q.micData(new Uint8Array(8820));
  check('audio: a recording\'s microphone played on a line of its own, after its format; none of a bad format or muted',
    heard.join() === '0.06,0.06,0.16' && starts.length === 3 && badFmt === null && q.micLine?.next === 0, JSON.stringify({ starts, badFmt, micNext: q.micLine?.next }));

  // a piece of 16 MB from a hostile server: 256 KB of it decoded (before, 128 MB of samples until 35 minutes of sound
  // ended); the longest of a recording's microphone, whole
  const huge = decodeAudio({ tag: 6, ch: 1, rate: 8000, bits: 8, align: 1 }, new Uint8Array(16 << 20))[0].length;
  const mic = decodeAudio({ tag: 1, ch: 2, rate: 48000, bits: 16, align: 4 }, new Uint8Array(225000))[0].length;
  check('audio: a huge piece of sound cut, a real one never', huge === 262144 && mic === 56250, JSON.stringify({ huge, mic }));

  // played on a double of Web Audio that does as the standard says: the last stop() of a source is the one that counts,
  // until it ends; `ended` once the clock is past its end
  const timers0 = [globalThis.setTimeout, globalThis.clearTimeout];
  const player = (...f) => {
    const c = { state: 'running', currentTime: 0, destination: {}, made: [], live: new Set(),
      createBuffer: (ch, n, rate) => ({ bytes: ch * n * 4, duration: n / rate, copyToChannel() {} }),
      createBufferSource() {
        const src = { cut: Infinity, connect() { src.on = true; }, disconnect() { src.on = false; src.off = c.currentTime; }, start(at) { src.from = at; c.made.push(src); c.live.add(src); },
          stop(at) { if (c.live.has(src)) src.cut = at; }, get to() { return Math.min(src.from + src.buffer.duration, src.cut, src.off ?? Infinity); } };
        return src;
      },
      // (its timers on the same clock)
      at(t) {
        for (let tm; (tm = timers.filter((x) => x.f && x.at <= t).sort((a, b) => a.at - b.at)[0]);) { c.currentTime = Math.max(c.currentTime, tm.at); const f = tm.f; tm.f = null; f(); }
        c.currentTime = t;
        for (const x of c.live) if (x.to <= t || x.cut <= x.from) { c.live.delete(x); x.onended?.(); }
      } };
    const timers = [];
    globalThis.setTimeout = (f, ms) => { const tm = { f, at: c.currentTime + ms / 1000 }; timers.push(tm); return tm; };
    globalThis.clearTimeout = (tm) => { if (tm) tm.f = null; };
    const p = new AudioPlayer();
    p.ctx = c;
    p.onMessage(new Uint8Array([70, ...new TextEncoder().encode(JSON.stringify(f))]));
    return { p, c, give: (secs, i = 0) => p.onMessage(new Uint8Array([87, i, 0, ...new Uint8Array(Math.round(secs * f[i].rate) * f[i].align)])) };
  };
  const spans = (c) => c.made.filter((x) => x.to > x.from).map((x) => [x.from, x.to]);
  const together = (c) => Math.max(...spans(c).map(([a]) => spans(c).filter(([x, y]) => x <= a + 1e-6 && a + 1e-6 < y).length));
  // 30 s of sound that come in half a second, in pieces of 0.1 s (after a cut in the network): never two at once, half a
  // second of it waiting at most, the last one heard whole; muted, silence at once (the first version of this let those cut
  // before sound on: 13 at once). The microphone of a recording the same
  const pcm = { tag: 1, ch: 1, rate: 8000, bits: 16, align: 2 }, burst = [], waiting = [];
  for (const mic of [false, true]) {
    const { p, c, give } = player(pcm);
    p.micFmt = pcm;
    for (let i = 0; i < 300; i++) { c.at(1 + i / 600); if (mic) p.micData(new Uint8Array(1600)); else give(0.1); }
    const line = mic ? p.micLine : p.line, left = line.playing.size + line.waiting.length, decoded = c.made.length;
    c.at(1.8);
    const last = c.made.at(-1);
    burst.push([together(c), left <= 16, decoded < 100, +(last.to - last.from).toFixed(2), line.next < 2.2]);
    waiting.push(left, decoded);
    for (let i = 0; i < 40; i++) if (mic) p.micData(new Uint8Array(1600)); else give(0.1);
    p.setMuted(true);
    const made = c.made.length;
    c.at(9);
    burst.push([c.made.filter((x) => x.to > 1.8).length, line.playing.size + line.waiting.length, c.made.length - made]);
  }
  check('audio: a burst of sound heard once, the newest of it, little of it waiting; muted, silence at once; a recording\'s microphone too',
    JSON.stringify(burst) === '[[1,true,true,0.1,true],[0,0,0],[1,true,true,0.1,true],[0,0,0]]', JSON.stringify({ burst, waiting }));
  // such bursts over some 2 s, in 60 to 75 pieces of 0.4 s: what is heard, and when, as if each piece were given to be played
  // as it comes (the timer of the cut before left as it was: the first piece after the last cut, late, and those after it)
  const { turn, newLine } = await import('../public/assets/audio.js'), off = [];
  for (let n = 60; n < 76; n++) {
    const { c, give } = player(pcm), line = newLine(), asked = [];
    for (let i = 0; i < n + 35; i++) {
      const t = i < 10 ? 1 + i * 0.4 : i < n + 10 ? 35 + i * 0.027 : 38 + (i - n - 10) * 0.4;
      c.at(t);
      give(0.4);
      if (turn(line, t, 0.4, 1, 0.02, 0.06) === 'late') for (const x of asked) x[1] = Math.min(x[1], line.next);
      asked.push([line.next, line.next += 0.4]);
    }
    c.at(60);
    const want = asked.filter(([a, b]) => b > a + 1e-6), got = spans(c);
    off.push(want.length === got.length ? +Math.max(...want.map(([a, b], i) => Math.max(Math.abs(a - got[i][0]), Math.abs(b - got[i][1])))).toFixed(3) : 'other');
  }
  check('audio: a burst that takes 2 s heard at the times of its pieces, as if none waited to be decoded', off.every((x) => x === 0), off.join());
  // a sound sent ahead in pieces of seconds, with no cut in the network: whole, one after the other, its short end too
  // (before, the second over the first; then, one of 2 s cut at once by its end of 0.3 s)
  const ahead = [[2, 0.3], [2, 2, 0.3], [6, 6], [2, 0.3, 0.3, 0.3], [0.6, 0.6, 0.6, 0.6]].map((lens) => {
    const { c, give } = player(pcm);
    lens.forEach((n, i) => { c.at(1 + i / 50); give(n); });
    return [spans(c).every(([a, b], i) => Math.abs(b - a - lens[i]) < 1e-6 && (!i || Math.abs(a - spans(c)[i - 1][1]) < 1e-6)), c.made.length === lens.length];
  });
  check('audio: a sound sent ahead in long pieces heard whole, each after the one before', !ahead.flat().includes(false), JSON.stringify(ahead));
  // pieces of a second sent as they sound, and a cut of 20 s in the network, whose sound comes at once: the newest of it, and
  // what comes later in time (by how long the pieces are alone, all of it, 19 s late from then on). From a server that sends
  // 3 s ahead, the same; one that sends its sounds of 10 s whole, every one of them whole, after a silence too
  const paced = [0, 3].map((early) => {
    const { p, c, give } = player(pcm);
    for (let i = 1; i <= 90; i++) { const t = Math.max(1, i - early); c.at(t > 20 && t < 40 ? 40 : t); give(1); }
    const left = p.line.next - c.currentTime;
    c.at(200);
    return [left <= early + 2.1, together(c), spans(c).filter(([a]) => a > 45).length >= 40];
  });
  const whole = player(pcm);
  for (const t of [1, 15, 60, 300]) for (let i = 0; i < 10; i++) { whole.c.at(t + i / 100); whole.give(1); }
  whole.c.at(400);
  check('audio: long pieces sent as they sound: after a cut, the new in place of what is late; sent ahead, still whole',
    JSON.stringify(paced) === '[[true,1,true],[true,1,true]]' && Math.round(spans(whole.c).reduce((a, [x, y]) => a + y - x, 0)) === 40 && together(whole.c) === 1,
    JSON.stringify({ paced, whole: spans(whole.c).reduce((a, [x, y]) => a + y - x, 0) }));
  // a hostile server, 10 s of it: 200 pieces a second, of 16 MB (256 KB of each decoded), of 16 s, or of a sample
  const most = [[1, 16 << 20], [2, 65532], [3, 8]].map(([i, n]) => {
    const { p, c } = player(pcm, { tag: 6, ch: 1, rate: 8000, bits: 8, align: 1 }, { tag: 0x11, ch: 1, rate: 8000, bits: 4, align: 65532 }, { tag: 1, ch: 2, rate: 192000, bits: 16, align: 4 });
    const d = new Uint8Array(3 + n);
    d.set([87, i, 0]);
    let bytes = 0;
    for (let k = 0; k < (i === 1 ? 64 : 2000); k++) { c.at(1 + k / 200); p.onMessage(d); bytes = Math.max(bytes, [...c.live].filter((x) => x.on).reduce((a, x) => a + x.buffer.bytes, 0)); }
    return +(bytes / 1048576).toFixed(1);
  });
  [globalThis.setTimeout, globalThis.clearTimeout] = timers0;
  check('audio: a hostile server\'s sound, little of it in memory', most[0] <= 20 && most[1] <= 10 && most[2] <= 1, 'MB: ' + most.join());
}

{ // microphone: the gateway's word passed to the capture; audio joined to the piece still waiting (at most max bytes, whole
  // frames, the oldest dropped), never ahead of a key; the capture stopped when the session ends
  const { s, wk } = await session();
  const got = [];
  s.mic = { onMessage: (d) => got.push([...d]), stop: () => got.push('stop') };
  wk.onmessage({ data: { t: 'frame', type: 13, d: new Uint8Array([1, 0x44, 0xac, 0, 0, 1]) } });
  hold = [];
  const n0 = sent.length;
  s.sendClip(new Uint8Array(10));                       // the 4 requests in flight: what follows waits
  s.sendClip(new Uint8Array(10));
  s.sendClip(new Uint8Array(10));
  s.sendClip(new Uint8Array(10));
  const frame = 2, max = 8;
  s.sendMic(new Uint8Array([1, 1, 2, 2]), max, frame);
  s.sendMic(new Uint8Array([3, 3, 4, 4]), max, frame);
  s.sendMic(new Uint8Array([5, 5, 6, 6]), max, frame);  // 12 bytes: the oldest frames go, 8 kept
  const waiting = s.outbox.filter((m) => m[0] === 15).map((m) => [...m]);
  hold.splice(0).forEach((r) => r({ ok: true }));
  hold = null;
  for (let i = 0; i < 4; i++) await tick();
  const mics = sent.slice(n0).filter((x) => x.payload[0] === 15).map((x) => x.payload.slice(1).join());
  wk.onmessage({ data: { t: 'end' } });
  await tick();
  check('microphone: the gateway\'s format to the capture; audio waiting joined in one message of at most a second (whole frames, the newest kept); stopped at the end',
    JSON.stringify(got[0]) === '[1,68,172,0,0,1]' && waiting.length === 1 && waiting[0].join() === '15,3,3,4,4,5,5,6,6'
      && mics.length === 1 && mics[0] === '3,3,4,4,5,5,6,6' && got.includes('stop'),
    JSON.stringify({ got, waiting, mics }));
  s.stop();
}

// ------------------------------------------------------------ multitouch: the fingers as touch frames while the gateway says so

{
  // before the gateway says so, a tap is a mouse click; then each change is a frame with every finger on the screen: ids from
  // 0 (the lowest free one again later), down / moved or still / lifted, a finger put down and lifted at once sent down then
  // up; the gateway's {"touch": false} brings the mouse back
  Object.defineProperty(navigator, 'maxTouchPoints', { value: 5, configurable: true });
  const { s, canvas: c, wk } = await session();
  // (only this session's requests: one of a session of an earlier test, late on a slow computer, failed this check)
  const mine = (from) => sent.slice(from).filter((x) => String(x.url).includes(`sid=${s.sid}`));
  const n0 = sent.length;
  c.fire('pointerdown', touch(1, 10, 10));
  c.fire('pointerup', touch(1, 10, 10));
  await tick();
  const asMouse = mine(n0).length > 0 && mine(n0).every((x) => x.payload[0] === 1);
  const frame = (wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode('{"touch":true}') } }), () => {});
  frame();
  const n1 = sent.length;
  c.fire('pointerdown', touch(1, 100, 100));
  c.fire('pointerdown', touch(2, 300, 300));
  await tick();
  c.fire('pointermove', touch(1, 140, 100));
  await tick();
  c.fire('pointerup', touch(2, 300, 300));
  await tick();
  c.fire('pointerdown', touch(3, 50, 50));
  c.fire('pointerup', touch(3, 50, 50));
  await tick();
  c.fire('pointercancel', touch(1, 140, 100));
  await tick();
  const frames = mine(n1).filter((x) => x.payload[0] === 16).map(({ payload: p }) => {
    const out = [];
    for (let i = 0; i < p[1]; i++) {
      const o = 2 + i * 6, x = (p[o + 2] | (p[o + 3] << 8)) << 16 >> 16;
      out.push(`${p[o]}:${['down', 'still', 'up', 'cancel'][p[o + 1]]}@${x}`);
    }
    return out;
  });
  const shape = frames.map((f) => f.map((x) => x.replace(/@.*/, ''))).map((f) => f.join(' ')).join(' | ');
  const xs = frames.map((f) => Number((f.find((x) => x.startsWith('0:')) || '0:@-1').split('@')[1]));
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode('{"touch":false}') } });
  const n2 = sent.length;
  c.fire('pointerdown', touch(4, 10, 10));
  c.fire('pointerup', touch(4, 10, 10));
  await tick();
  const mouseAgain = mine(n2).length > 0 && mine(n2).every((x) => x.payload[0] === 1);
  check('multitouch: a mouse until the gateway says so; then frames of every finger (ids, states, a quick tap down then up, cancel); a mouse again after',
    asMouse && shape === '0:down 1:down | 0:still 1:still | 0:still 1:up | 0:still 1:down | 0:still 1:up | 0:cancel' && xs[1] > xs[0] && mouseAgain,
    JSON.stringify({ asMouse, frames, mouseAgain }));
  s.stop();
}

// ------------------------------------------------------------ Wake-on-LAN: the page says the computer is being turned on

{
  // the gateway's {"waking": true} between connecting and connected: its own state, so the page can say it (two minutes can pass)
  const states = [];
  const s = new RdpSession({ container: new El(), canvas: new El(), keyboard: new El(), conn: { id: 'c' }, csrf: 'x', retries: 0, onState: (st) => states.push(st) });
  s.start();
  await tick();
  const wk = workers.at(-1);
  const status = (j) => wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  status({ token: 't' });
  status({ waking: true });
  status({ connected: true });
  await tick();
  check('Wake-on-LAN: the session goes connecting, waking (the computer being turned on), connected', states.join() === 'connecting,waking,connected', states.join());
  s.stop();
}

{ // the Remote Desktop Gateway's messages: its consent message shown while connecting and the answer sent (message 17: 1
  // accepted, 0 declined, also when the dialog is closed without an answer); a service message shown, nothing sent back
  const shown = [];
  let answer = true;
  const s = new RdpSession({ container: new El(), canvas: new El(), keyboard: new El(), conn: { id: 'c' }, csrf: 'x', retries: 0, onState: () => {} });
  s.onGatewayMessage = (text, consent) => { shown.push([text, consent]); return Promise.resolve(answer); };
  s.start();
  await tick();
  const wk = workers.at(-1), from = sent.length;
  const status = (j) => wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  status({ token: 't' });
  status({ gateway_message: 'Solo uso autorizado', consent: true });
  await tick();
  answer = null;                                       // (the dialog closed without an answer: declined)
  status({ gateway_message: 'Otra vez', consent: true });
  await tick();
  status({ connected: true });
  status({ gateway_message: 'Mantenimiento a las 22:00' });
  await tick();
  const answers = sent.slice(from).filter((r) => r.payload[0] === 17).map((r) => r.payload.join(','));
  check('gateway messages: the consent message shown and its answer sent (accepted, then closed without one: declined); a service message shown, nothing sent',
    JSON.stringify(shown) === JSON.stringify([['Solo uso autorizado', true], ['Otra vez', true], ['Mantenimiento a las 22:00', false]])
    && answers.join(' ') === '17,1 17,0', JSON.stringify({ shown, answers }));
  s.stop();
}


// ------------------------------------------------------------ a shared session: the guest's page and the owner's

{
  // a guest that only watches: its stream through the link, nothing sent (no input, acknowledgement, size or visibility); the
  // owner's mouse shown where it is, with the remote pointer's picture
  const states = [], container = new El(), canvas = new El(), keyboard = new El();
  const g = new RdpSession({ container, canvas, keyboard, conn: { id: '', name: '' }, csrf: 'x', retries: 0, guest: { link: 'abc.SECRET' },
    onState: (st, i) => states.push(st + (i.watch ? ':' + i.watch : '')) });
  g.start();
  await tick();
  const wk = workers.at(-1), req = wk.msgs.at(-1);
  const status = (j) => wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  status({ watch: 'view', owner: 'ana', conn: 'PC', sid: 'abc' });
  await tick();
  const n0 = sent.length;
  canvas.fire('pointerdown', mouse(0, 1));
  canvas.fire('pointerup', mouse(0, 0));
  tap(keyboard, 'KeyA');
  g.gfx.ack(1, 1);
  g.refresh();
  container.fire('resize');
  await tick();
  wk.onmessage({ data: { t: 'frame', type: 15, d: Uint8Array.of(100, 0, 50, 0) } });
  const markAt = g.mark?.style.transform;
  check('sharing, a guest that watches: the stream through the link, nothing sent, the owner\'s mouse shown',
    req.url.endsWith('rdp.php?a=watch') && JSON.parse(req.body).link === 'abc.SECRET' && states.join() === 'connecting,connected:view' && g.sid === 'abc'
      && sent.length === n0 && markAt === 'translate(100px, 50px)' && canvas.style.cursor === undefined,
    JSON.stringify({ req, states, sent: sent.length - n0, markAt }));
  g.stop();
}
{
  // a guest given control: keyboard, mouse and touch only, with the link's secret (never a session token), one request at a time
  const canvas = new El(), keyboard = new El();
  const g = new RdpSession({ container: new El(), canvas, keyboard, conn: { id: '', name: '' }, csrf: 'x', retries: 0, guest: { link: 'abc.SECRET' }, onState: () => {} });
  g.start();
  await tick();
  const wk = workers.at(-1);
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify({ watch: 'control', owner: 'ana', conn: 'PC', sid: 'abc' })) } });
  await tick();
  const n0 = sent.length;
  hold = [];
  tap(keyboard, 'KeyA');
  await tick();
  tap(keyboard, 'KeyB');
  g.gfx.ack(1, 1);
  g.refresh();
  await tick();
  const inFlight = sent.length - n0;
  while (hold.length) { hold.shift()({ ok: true }); await tick(); }
  await tick();
  hold = null;
  const mine = sent.slice(n0);
  check('sharing, a guest with control: keyboard and mouse only, with the link\'s secret, one request at a time',
    inFlight === 1 && events(n0).join(' ') === 'KeyA↓ KeyA↑ KeyB↓ KeyB↑' && mine.every((x) => x.payload[0] === 1 && x.headers['X-MuDesk-Share'] === 'SECRET'
      && !('X-MuDesk-Token' in x.headers) && x.url === 'rdp.php?a=send&sid=abc'),
    JSON.stringify({ inFlight, ev: events(n0), mine }));
  g.stop();
}
{
  // the owner: told how many guests watch; connected again for one (frame 14): new surfaces and caches, and an acknowledgement
  // of the old connection's frames no longer goes out
  const { s, wk, from } = await session();
  let viewers = null;
  s.onViewers = (n) => { viewers = n; };
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode('{"viewers":2}') } });
  const old = s.gfx;
  s.bcache.set(1, 'x');
  wk.onmessage({ data: { t: 'frame', type: 14, d: new Uint8Array(0) } });
  old.ack(5, 5);
  await tick();
  const afterOld = sent.length - from;
  s.gfx.ack(6, 6);
  await tick();
  const acks = sent.slice(from).filter((x) => x.payload[0] === 10).map((x) => x.payload[1]);
  check('sharing, the owner: told how many watch; connected again for a guest, everything drawn anew, no old acknowledgement',
    viewers === 2 && s.gfx !== old && s.bcache.size === 0 && afterOld === 0 && JSON.stringify(acks) === '[6]', JSON.stringify({ viewers, afterOld, acks }));
  s.stop();
}

// ------------------------------------------------------------ a recorded session, and its recording played

{
  // the page is told the connection is recorded; a recording played: asked for with its point and speed, nothing sent,
  // paused from the page, its position told
  const { s, wk } = await session();
  let rec = null;
  s.onRecording = (on) => { rec = on; };
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode('{"recording":true}') } });
  s.stop();
  const p = new RdpSession({ container: new El(), canvas: new El(), keyboard: new El(), conn: { id: '', name: '' }, csrf: 'x', retries: 0,
    replay: { sid: 'abc', from: 5000, speed: 2 }, onState: () => {} });
  p.keyboard = p.keyboard;
  let pos = null, told = null;
  p.onReplayPos = (ms) => { pos = ms; };
  p.onRecording = () => { told = true; };
  p.start();
  await tick();
  const pw = workers.at(-1), req = pw.msgs.at(-1);
  const n0 = sent.length;
  pw.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode('{"connected":true,"recording":true}') } });
  pw.onmessage({ data: { t: 'pos', ms: 6000 } });
  p.replayCmd('pause');
  p.refresh();
  p.gfx.ack(1, 1);
  await tick();
  const tabKey = p.keyboard.fire('keydown', { code: 'Tab', key: 'Tab', getModifierState: () => false });
  check('recording: the player does not take the keys (Tab reaches its controls)', !tabKey.prevented);
  check('recording: the page told; played from a point at a speed, nothing sent, paused, its position told',
    rec === true && req.url.endsWith('rdp.php?a=replay') && JSON.parse(req.body).sid === 'abc' && req.timed === true && req.from === 5000 && req.speed === 2
      && req.headers['X-CSRF'] === 'x' && sent.length === n0 && pos === 6000 && pw.msgs.at(-1)?.cmd === 'pause' && told === null,
    JSON.stringify({ rec, req, sent: sent.length - n0, pos, last: pw.msgs.at(-1), told }));
  p.stop();

  // the page told who records (the connection, an administrator or its user) and a recording started in the session that
  // could not be written; a recording made into a video: asked for so, each picture taken (onCapture) before the worker goes
  // on, its sound with its time; one that fails ends it
  let by = null;
  s.onRecording = (on, who, error) => { by = [on, who, error]; };
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode('{"recording":false,"record_error":"record_failed"}') } });
  const byFailed = by;
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode('{"recording":true,"record_by":"admin"}') } });
  const v = new RdpSession({ container: new El(), canvas: new El(), keyboard: new El(), conn: { id: '', name: '' }, csrf: 'x', retries: 0,
    replay: { sid: 'abc', from: 0, speed: 1, video: true }, onState: () => {} });
  const caps = [], sounds = [];
  let release = null;
  v.onCapture = (ms) => { caps.push(ms); return new Promise((r) => { release = r; }); };
  v.audio = { onMessage: (d, ms) => sounds.push([d[0], ms]) };
  v.start();
  await tick();
  const vw = workers.at(-1), vreq = vw.msgs.at(-1);
  vw.onmessage({ data: { t: 'cap', ms: 66.7 } });
  await tick();
  const before = vw.msgs.filter((m) => m.cmd === 'ack').length;
  release();
  await tick();
  const after = vw.msgs.filter((m) => m.cmd === 'ack').length;
  vw.onmessage({ data: { t: 'frame', type: 7, d: Uint8Array.of(87, 0, 0), ms: 1234 } });
  const mics = [];
  v.audio.micFormat = (d) => mics.push(['format', d[0]]);
  v.audio.micData = (d, ms) => mics.push(['data', d[0], ms]);
  vw.onmessage({ data: { t: 'frame', type: 13, d: Uint8Array.of(1, 0x80, 0xbb, 0, 0, 1), ms: 1300 } });
  vw.onmessage({ data: { t: 'frame', type: 32, d: Uint8Array.of(9, 9), ms: 1310 } });
  const liveMic = [];
  s.mic = { onMessage: (d) => liveMic.push(d[0]), stop() {} };   // (stopped above: its end by force, 3 s later on a slow computer, stops it)
  s.audio = { micFormat: () => liveMic.push('replay only'), onMessage: () => {} };
  wk.onmessage({ data: { t: 'frame', type: 13, d: Uint8Array.of(1, 0x80, 0xbb, 0, 0, 1) } });
  v.onCapture = () => Promise.reject(new Error('encoder'));
  vw.onmessage({ data: { t: 'cap', ms: 133 } });
  await tick();
  check('recording: who records told, and a recording that could not be written; made into a video: each picture taken before the worker goes on, its sound and microphone with their time, a failure ends it; a live session\'s microphone only to its capture',
    JSON.stringify(byFailed) === '[false,null,"record_failed"]' && JSON.stringify(by) === '[true,"admin",null]' && vreq.exp === true
      && caps.join() === '66.7' && before === 0 && after === 1 && JSON.stringify(sounds) === '[[87,1234]]' && vw.msgs.at(-1)?.cmd === 'stop'
      && JSON.stringify(mics) === '[["format",1],["data",9,1310]]' && JSON.stringify(liveMic) === '[1]',
    JSON.stringify({ byFailed, by, exp: vreq.exp, caps, before, after, sounds, mics, liveMic, last: vw.msgs.at(-1) }));
  v.stop();
  // the page done with a session (a recording's player left, a video made): its sound's audio context closed with it
  let closed = false;
  v.audio = { close: () => { closed = true; } };
  v.dispose();
  check('session: its audio context closed when the page is done with it', closed);
}

{
  // the camera and this computer's folder: the gateway's frames to them (F_CAM 16, F_DRIVE 17); their pictures and answers on
  // the out-of-order lane (no sequence number: no key waits behind them), two requests out at most, the folder's answers
  // first and only the newest picture waiting; the folder shared again when the session connects again
  const { s, wk } = await session();
  const lane = [], fetch0 = globalThis.fetch;
  globalThis.fetch = (url, o) => {
    lane.push([new DataView(o.body.buffer).getUint32(0, true), o.body[4], o.body.length - 5, o.body[5]]);
    return fetch0(url, o);
  };
  const got = { cam: [], drive: [] };
  s.cam = { onMessage: (d) => got.cam.push([...d]), stop() {} };
  s.folder = { onRequest: (d) => got.drive.push(d.length), reset() {}, shared: true, name: 'Fotos', readonly: false };
  wk.onmessage({ data: { t: 'frame', type: 16, d: Uint8Array.of(1, 128, 2, 224, 1, 30, 4) } });
  wk.onmessage({ data: { t: 'frame', type: 17, d: new Uint8Array(56) } });
  hold = [];
  const n0 = lane.length;
  s.sendCam(new Uint8Array(100), 4);                 // out at once
  s.sendFolderReply(70, new Uint8Array(17));         // out at once (two out)
  s.sendCam(new Uint8Array(200), 4);                 // waits...
  s.sendCam(new Uint8Array(300), 4);                 // ... in place of the one before
  s.sendFolderReply(71, new Uint8Array(5));          // waits, before the picture
  const out1 = lane.slice(n0).map((x) => x.join(':'));
  const release = () => { const h = hold; hold = []; h.forEach((r) => r({ ok: true })); };
  release();
  await tick(); await tick();
  release();
  await tick(); await tick();
  hold = null;
  const out2 = lane.slice(n0 + out1.length).map((x) => x.join(':'));
  const seqs = new Set(lane.slice(n0).map((x) => x[0]));
  // connected again: the folder shared again (in order, with a sequence number)
  const m0 = lane.length;
  wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify({ connected: true })) } });
  await tick();
  const again = lane.slice(m0).filter((x) => x[1] === 19);
  check('camera and folder: their frames to them; pictures and answers out of order, two out, answers first, only the newest picture; the folder shared again',
    JSON.stringify(got.cam) === '[[1,128,2,224,1,30,4]]' && JSON.stringify(got.drive) === '[56]'
    && JSON.stringify(out1) === JSON.stringify(['4294967295:18:101:4', '4294967295:20:21:70']) && JSON.stringify(out2) === JSON.stringify(['4294967295:20:9:71', '4294967295:18:301:4'])
    && seqs.size === 1 && again.length === 1 && again[0][0] !== 0xFFFFFFFF && again[0][2] === 2 + 5,
    JSON.stringify({ cam: got.cam, drive: got.drive, out1, out2, again }));

  // the camera in H.264: its pictures (u8 flags: 1 a key one) go in order, none in place of another (each one is made from
  // the one before); more than 30 waiting: dropped, the camera asked for a key picture, the delta ones until it left out
  {
    const h = await session();
    let keyAsked = 0;
    h.s.cam = { keyFrame: () => keyAsked++, stop() {}, onMessage() {} };
    const hl = [], hf0 = globalThis.fetch;
    globalThis.fetch = (url, o) => { hl.push([o.body[4], o.body[5], o.body[6], o.body.length - 7]); return hf0(url, o); };
    hold = [];
    h.s.sendCam(new Uint8Array(10), 7, true);            // out at once
    h.s.sendCam(new Uint8Array(11), 7, false);           // out at once (two out)
    h.s.sendCam(new Uint8Array(12), 7, false);           // waits...
    h.s.sendCam(new Uint8Array(13), 7, false);           // ... and so does this one, after it
    const out1 = hl.map((x) => x.join(':'));
    const rel = () => { const r = hold; hold = []; r.forEach((f) => f({ ok: true })); };
    rel(); await tick(); await tick();
    const out2 = hl.slice(out1.length).map((x) => x.join(':'));
    for (let i = 0; i < 31; i++) h.s.sendCam(new Uint8Array(20 + i), 7, false);   // (two out: more than 30 waiting)
    const behind = [keyAsked, h.s.lane.camQ.length];
    h.s.sendCam(new Uint8Array(99), 7, false);           // dropped: no key picture yet
    h.s.sendCam(new Uint8Array(60), 7, true);
    const after = [h.s.lane.camQ.length, h.s.lane.camQ[0]?.length];
    hold = null;
    globalThis.fetch = hf0;
    check('camera in H.264: its pictures in order, none replaced; more than 30 waiting dropped, a key picture asked for, the delta ones until it left out',
      JSON.stringify(out1) === JSON.stringify(['18:7:1:10', '18:7:0:11']) && JSON.stringify(out2) === JSON.stringify(['18:7:0:12', '18:7:0:13'])
      && JSON.stringify(behind) === '[1,0]' && JSON.stringify(after) === '[1,63]', JSON.stringify({ out1, out2, behind, after }));
    h.s.stop();
  }

  // through the WebSocket service the same as over HTTP: two out at most, the next one when one is over; a recording's pieces
  // one at a time; a folder's next answer when the one before goes; one that did not get there again. Before, all of them
  // went to the worker's socket at once (146 MB of the camera and a recording in it, the keys behind)
  const lanes = [];
  for (const service of [false, true]) {
    const h = await session();
    const lf0 = globalThis.fetch, out = [], order = [];
    const wk = h.s.worker, answers = [];
    const kind = (b) => (b[4] === 18 ? (b.length < 100 ? 'h' : 'j') : b[4] === 22 ? 'r' : 'f') + b.length;
    if (service) {
      wk.onmessage({ data: { t: 'transport', ws: true } });
      wk.postMessage = (m) => { if (m.lane) { out.push(kind(m.body)); order.push(out.at(-1)); answers.push((ok) => wk.onmessage({ data: { t: 'laneOut', ok } })); } };
    } else globalThis.fetch = (url, o) => { out.push(kind(o.body)); order.push(out.at(-1)); return new Promise((r) => answers.push((ok) => r({ ok, status: ok ? 200 : 503 }))); };
    let asked = 0, most = 0, folder = 0;
    h.s.cam = { keyFrame: () => asked++, stop() {}, onMessage() {} };
    h.s.recorder = { gen: 9, stop() {}, dispose() {}, abandon() {} };
    const { REC } = await import('../public/assets/pagerec.js');
    const piece = (n) => { const m = new Uint8Array(n); m[0] = REC; return m; };
    h.s.lane.rec.push(piece(1000), piece(1001));
    for (let i = 0; i < 40; i++) h.s.sendCam(new Uint8Array(20 + i), 7, i === 0);
    (async () => { for (let i = 0; i < 5; i++) { folder++; await h.s.sendFolderReply(i, new Uint8Array(70000 + i)); } })();
    await tick();
    const begun = [out.length, folder];
    let fails = 0;
    for (let i = 0; i < 60 && answers.length; i++) {
      most = Math.max(most, answers.length);
      answers.shift()(order.length !== 3 || fails++ > 0);   // (the third one out did not get there)
      await tick(); await tick();
    }
    lanes.push({ begun, most, asked, order: order.join(' '), folder, camQ: h.s.lane.camQ.length });
    globalThis.fetch = lf0;
    h.s.stop();
  }
  check('the lane through the WebSocket service: as over HTTP, two out at most, in the same order',
    JSON.stringify(lanes[0]) === JSON.stringify(lanes[1]) && lanes[0].most === 2 && lanes[0].begun[0] === 2 && lanes[0].begun[1] <= 2 && lanes[0].folder === 5 && lanes[0].asked > 0, JSON.stringify(lanes));
  {
    // the folder's small answers through the service: 64 KB of them out together, not two by two (2,000: 1.2 s so, 3.1 s two by two)
    const h = await session(), wk = h.s.worker, out = [];
    wk.onmessage({ data: { t: 'transport', ws: true } });
    wk.postMessage = (m) => { if (m.lane) out.push(m.body.length); };
    let made = 0;
    (async () => { for (let i = 0; i < 1000; i++) { await h.s.sendFolderReply(i, new Uint8Array(1019)); made++; } })();
    for (let i = 0; i < 300; i++) await tick();
    const first = [out.length, made];
    for (let i = 0; i < 3; i++) wk.onmessage({ data: { t: 'laneOut', ok: true } });
    for (let i = 0; i < 10; i++) await tick();
    check('the lane through the WebSocket service: 64 KB of the folder\'s small answers out together', first.join() === '64,64' && out.length === 67, JSON.stringify([first, out.length]));
    h.s.stop();
  }
  {
    // the worker's mark (see its flow): answered once the page gets to it, all before it drawn; not one of a graphics
    // pipeline let go (the connection made again: the worker began its count anew)
    const h = await session(), wk = h.s.worker, told = [], gone = h.s.gfx;
    wk.postMessage = (m) => told.push(m.cmd + (m.at ?? ''));
    wk.onmessage({ data: { t: 'gfx', ops: [{ op: 'mark', at: 4 }, { op: 'mark', at: 9 }] } });
    const seen = told.join();
    wk.onmessage({ data: { t: 'frame', type: 14, d: new Uint8Array(0) } });
    gone.applyAll([{ op: 'mark', at: 12 }]);
    check('stream: the worker\'s marks answered as the page gets to them, none of a pipeline let go', seen === 'mark4,mark9' && gone !== h.s.gfx && told.filter((c) => c.startsWith('mark')).length === 2,
      JSON.stringify({ told, same: gone === h.s.gfx }));
    h.s.stop();
  }
  {
    // an H.264 picture of the connection before that fails late (its request cut): the new connection's pictures stay
    const h = await session(), lf0 = globalThis.fetch;
    let asked = 0, cut;
    h.s.cam = { keyFrame: () => asked++, stop() {}, onMessage() {} };
    globalThis.fetch = () => new Promise((r, no) => { cut = no; });
    h.s.sendCam(new Uint8Array(10), 7, true);
    const late = cut;
    h.s.gen++;                                           // (connected again)
    h.s.lane.camQ = [new Uint8Array(3), new Uint8Array(4)];
    late(new Error('network'));
    await tick(); await tick();
    check('camera in H.264: one of the connection before that fails late leaves the new one\'s pictures alone', h.s.lane.camQ.length === 2 && !h.s.lane.camKey && asked === 0, JSON.stringify([h.s.lane.camQ.length, h.s.lane.camKey, asked]));
    globalThis.fetch = lf0;
    h.s.stop();
  }

  // a folder's answer lost on the way (the network, the gateway busy) sent again, 3 times at most (the program there waited
  // for ever); a picture or an answer to a session gone (404) not; connected again for a guest (frame 14): the camera let
  // go, the answers waiting to go left out (no longer waited for)
  let fail = null;
  globalThis.fetch = (url, o) => {
    lane.push([new DataView(o.body.buffer).getUint32(0, true), o.body[4], o.body.length - 5, o.body[5]]);
    return fail === 'network' ? Promise.reject(new TypeError('network')) : Promise.resolve({ ok: fail === null, status: fail ?? 200 });
  };
  const clock = testClock(), advance = (ms) => clock.advance(ms);   // (the retries' delays on the test's clock)
  const r0 = lane.length;
  fail = 'network';
  s.sendFolderReply(80, new Uint8Array(3));
  s.sendCam(new Uint8Array(10), 4);
  await advance(6000);                               // (again after 0.5, 1 and 1.5 s; a fourth would come at 5 s)
  const lost = lane.slice(r0).map((x) => `${x[1]}:${x[3]}`);
  const g0 = lane.length;
  fail = 503;
  s.sendFolderReply(81, new Uint8Array(3));
  await advance(700);
  fail = 404;
  s.sendFolderReply(82, new Uint8Array(3));
  await advance(700);
  fail = 429;                                        // (the hosting's limit of requests: it was taken as delivered, and lost)
  s.sendFolderReply(83, new Uint8Array(3));
  await advance(700);
  const busy = lane.slice(g0).map((x) => `${x[1]}:${x[3]}`);
  clock.restore();
  fail = null;
  let camStops = 0;
  s.cam = { onMessage() {}, stop: () => camStops++ };
  hold = [];
  globalThis.fetch = (url, o) => { lane.push([0, o.body[4], 0, o.body[5]]); return new Promise((r) => hold.push(r)); };
  const h0 = lane.length;
  s.sendFolderReply(90, new Uint8Array(3));
  s.sendFolderReply(91, new Uint8Array(3));
  s.sendFolderReply(92, new Uint8Array(3));          // waits (two out)
  wk.onmessage({ data: { t: 'frame', type: 14, d: new Uint8Array(0) } });
  hold.splice(0).forEach((r) => r({ ok: true }));
  await tick(); await tick();
  hold = null;
  const reset = lane.slice(h0).map((x) => x[3]);
  globalThis.fetch = fetch0;
  check('the lane: a folder\'s answer lost sent again 3 times at most, a picture not; again when the gateway was busy or the hosting refused it (429), not to a session gone; connected again for a guest: the camera let go, answers waiting left out',
    JSON.stringify(lost) === JSON.stringify(['20:80', '18:4', '20:80', '20:80', '20:80']) && JSON.stringify(busy) === JSON.stringify(['20:81', '20:81', '20:82', '20:83', '20:81', '20:83'])
    && camStops === 1 && JSON.stringify(reset) === '[90,91]', JSON.stringify({ lost, busy, camStops, reset }));
  // a recording started in the session, made in this page: begun when the gateway says so (record_video: its number), with
  // sound when the session has sound or the microphone (a browser that cannot record says so on the lane at once); the
  // session's sound formats and microphone's kept for it, and its sound and microphone given to it; the same number again:
  // the same recording; stopped when the gateway says so; its pieces on the lane one at a time, in order, after the
  // folder's answers and before a picture; one lost sent again at once ahead of the next, 3 times at most; the session
  // over: let go; never for a guest
  const recLane = [];
  let recFail = 0, recStatus404 = false;
  hold = [];
  globalThis.fetch = (url, o) => {
    recLane.push([o.body[4], o.body[4] === 22 ? new DataView(o.body.buffer).getUint32(7, true) : o.body[5], o.body[4] === 22 ? o.body[11] : 0]);
    if (o.body[4] === 22 && recFail > 0) { recFail--; return Promise.reject(new TypeError('network')); }
    if (o.body[4] === 22 && recStatus404) return Promise.resolve({ ok: false, status: 404 });
    return new Promise((r) => hold.push(r));
  };
  const recStatus = (j) => wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  s.audio = { onMessage() {}, micFormat() {} };
  wk.onmessage({ data: { t: 'frame', type: 7, d: Uint8Array.of(70, 91, 93) } });   // (its formats, before any recording)
  recStatus({ recording: true, record_by: 'owner', record_video: 3 });
  await tick(); await tick();
  const realRec = s.recorder;
  const begun = [realRec?.gen, realRec?.sound, recLane.map((x) => x.join(':')).join(), s.soundFormats?.[0]];
  hold.splice(0).forEach((r) => r({ ok: true }));
  await tick();
  const fed = [];
  s.recorder = { gen: 3, onSound: (d) => fed.push('sound' + d[0]), micFormat: (d) => fed.push('micfmt' + d[0]), micData: (p) => fed.push('mic' + p.length),
    stop: () => fed.push('stop'), dispose: () => fed.push('dispose'), unlock() {} };
  wk.onmessage({ data: { t: 'frame', type: 7, d: Uint8Array.of(87, 0, 0, 1, 2) } });
  wk.onmessage({ data: { t: 'frame', type: 13, d: Uint8Array.of(1, 0x44, 0xac, 0, 0, 1) } });
  s.sendMic(new Uint8Array(4), 100, 2);
  recStatus({ recording: true, record_by: 'owner', record_video: 3 });
  const sameKept = s.recorder?.gen === 3 && typeof s.recorder.onSound === 'function' && !fed.includes('stop');
  recStatus({ recording: false });
  const stopped = [fed.join(), s.recorder, s.micFormatMsg?.[0]];
  let of = 3;                                        // (which recording's)
  const piece = (n) => { const m = new Uint8Array(12), dv = new DataView(m.buffer); m[0] = 22; dv.setUint16(1, of, true); dv.setUint32(3, n, true); return m; };
  const l0 = recLane.length;
  realRec.send(piece(0));                            // out at once
  realRec.send(piece(1));                            // waits: one at a time
  s.sendFolderReply(70, new Uint8Array(3));          // out (two out)
  s.sendCam(new Uint8Array(10), 4);                  // waits, after the next piece
  const order1 = recLane.slice(l0).map((x) => x.join(':'));
  hold.splice(0).forEach((r) => r({ ok: true }));
  await tick(); await tick();
  hold.splice(0).forEach((r) => r({ ok: true }));
  await tick(); await tick();
  const order2 = recLane.slice(l0 + order1.length).map((x) => x.join(':'));
  // one that did not get there waits ahead of the next ones, sent again with each next piece (about a second apart)
  const flush = async () => { for (let i = 0; i < 6; i++) { await tick(); hold.splice(0).forEach((r) => r({ ok: true })); } };
  const l1 = recLane.length;
  s.recorder = { gen: 3, stop() {}, dispose() {}, unlock() {} };
  recFail = 2;
  realRec.send(piece(2));
  await flush();
  const waited = [recLane.slice(l1).map((x) => x[1]).join(), s.lane.rec.length];
  realRec.send(piece(3));
  await flush();
  realRec.send(piece(4));
  await flush();
  const resent = recLane.slice(l1).map((x) => x[1]).join();
  // ... or, the recorder stopped, by itself a second later: no next piece comes (before, all that waited stayed there)
  s.recorder = null;
  const l3 = recLane.length, tc = testClock();
  recFail = 2;
  for (const n of [40, 41, 42]) realRec.send(piece(n));
  await flush();
  const rest = [recLane.slice(l3).map((x) => x[1]).join(), s.lane.rec.length];
  await tc.advance(1000); await flush();
  await tc.advance(1000); await flush();
  tc.restore();
  rest.push(recLane.slice(l3).map((x) => x[1]).join(), s.lane.rec.length);
  // ... 10 times at most: then given up, the waiting ones left out (the recorder told: its REC_FAILED next)
  const abandoned = [];
  const rec0 = s.recorder;
  s.recorder = { gen: 3, abandon: () => abandoned.push('abandon'), stop() {}, dispose() {}, unlock() {} };
  const l2 = recLane.length;
  recFail = 99;
  for (let n = 5; n < 15; n++) { realRec.send(piece(n)); await flush(); }   // (its 10th time with the 10th piece)
  recFail = 0;
  const gaveUp = [recLane.slice(l2).filter((x) => x[1] === 5).length, abandoned.join(), s.lane.rec.length];
  // refused by the gateway (404: not a piece it takes): given up at once
  recStatus404 = true;
  realRec.send(piece(20));
  await flush();
  recStatus404 = false;
  gaveUp.push(abandoned.length, s.lane.rec.length);
  // more than 256 MB waiting (an upload slower than the video): no more recorded, said once, and all that waits still sent,
  // with the last piece (before, past 32 MB it was left out); its end then with nothing more to say, or, given up, said
  const full = [], said0 = s.onRecording;
  s.onRecording = (...a) => full.push(a.join());
  recStatus({ recording: true, record_by: 'owner' });
  hold = [];
  globalThis.fetch = (url, o) => { full.push(o.body.length > 1000 ? 'big' : 'last'); return new Promise((r) => hold.push(r)); };
  const big = new Uint8Array(10 << 20);
  big[0] = 22; big[1] = 3;
  s.recorder = { gen: 3, done: false, abandon() {}, dispose() {}, unlock() {}, stop() { if (this.done) return; this.done = this.sentLast = true; full.push('stop'); realRec.send(piece(99)); } };
  for (let n = 0; n < 27; n++) realRec.send(big);       // (one out, 26 waiting: stopped; what the recorder had left goes too)
  const waits = s.lane.rec.length;
  for (let i = 0; i < 32; i++) { hold.splice(0).forEach((r) => r({ ok: true })); await tick(); await tick(); }
  recStatus({ recording: false, record_error: 'record_page' });
  s.recorder = { gen: 3, full: false, sentLast: true, stop() {} };
  recStatus({ recording: false, record_error: 'record_page' });
  const slow = [waits, full.join(' ').replace(/(big ?)+/g, (x) => x.match(/big/g).length + ' ').trim(), s.lane.rec.length];
  // another one started with pieces of the last still waiting: they go first, then the new one's (before, no more)
  s.onRecording = said0;
  hold = [];
  for (let n = 0; n < 4; n++) realRec.send(piece(n));
  const before = s.lane.rec.length;
  recStatus({ recording: true, record_by: 'owner', record_video: 4 });
  await tick(); await tick();
  const another = [before, s.recorder.gen, s.lane.rec.map((x) => new DataView(x.buffer).getUint16(1, true)).join()];
  for (let i = 0; i < 6; i++) { hold.splice(0).forEach((r) => r({ ok: true })); await tick(); await tick(); }
  of = 5;
  s.recEnds.clear();
  // stopped by hand with two pieces still to go: no longer recording, but said until the last one is there (before, not said
  // at once, its user told to keep the session open until then); nothing more to say of one all sent, or given up
  const notice = [];
  s.onRecording = (...a) => notice.push(a.map((x) => x ?? '-').join());
  const lastOf = (n) => { const m = piece(n); m[7] = 2; return m; };
  const stopping = () => ({ gen: 5, sentLast: false, dispose() {}, abandon() {}, stop() { this.sentLast = true; realRec.send(lastOf(8)); } });
  s.recorder = stopping();
  realRec.send(piece(7));
  recStatus({ recording: false });
  notice.push('/');
  for (let i = 0; i < 3; i++) { hold.splice(0).forEach((r) => r({ ok: true })); await tick(); await tick(); notice.push('/'); }
  s.recorder = { gen: 5, sentLast: true, stop() {}, dispose() {} };
  recStatus({ recording: false });
  s.recorder = stopping();
  recStatus({ recording: false });
  hold.splice(0).forEach((r) => r({ ok: false, status: 404 }));
  await tick(); await tick();
  s.onRecording = said0;
  s.lane.rec = [];
  s.recorder = rec0;
  s.recorder = { gen: 4, dispose: () => fed.push('ended'), stop() {} };
  s.onRecording = (on) => fed.push('said ' + on);
  s.lane.rec.push(piece(9));
  hold = null;
  globalThis.fetch = fetch0;
  wk.onmessage({ data: { t: 'end' } });
  await tick();
  const ended = [fed.slice(-2).join(), s.recorder, s.lane.rec.length];
  // the page leaves the session (its view closed): the recorder let go at once (the worker ends without telling)
  const left = [];
  const s2 = await session();
  s2.s.recorder = { gen: 1, dispose: () => left.push('disposed on stop'), stop() {} };
  s2.s.stop();
  left.push(s2.s.recorder);
  s2.s.recorder = { gen: 1, dispose: () => left.push('disposed on dispose'), stop() {} };
  s2.s.dispose();
  left.push(s2.s.recorder);
  const g = await session({ guest: { link: 'ab.cd' } });
  g.wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify({ watch: 'control', sid: 's' })) } });
  g.wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify({ recording: true, record_by: 'admin', record_video: 1 })) } });
  const guestNone = g.s.recorder === null;
  check('recording made in this page: begun with the gateway\'s number (with sound; a browser that cannot record says so at once), the sound and microphone given to it, stopped when told; its pieces one at a time in order on the lane (after the folder\'s answers, before a picture), one that did not get there sent again with each next piece (10 times at most), then given up, as one refused; more than 256 MB waiting, no more recorded, said once, and all of it still sent; another one started, only its pieces go; stopped by hand, said until its last piece is there; let go with the session, and when the page leaves it (no longer said: a new connection is not recorded unless started again); never for a guest',
    JSON.stringify(begun) === JSON.stringify([3, true, '22:0:5', 70]) && sameKept && JSON.stringify(stopped) === JSON.stringify(['sound87,micfmt1,mic4,stop', null, 1])
      && JSON.stringify(order1) === JSON.stringify(['22:0:0', '20:70:0']) && JSON.stringify(order2) === JSON.stringify(['22:1:0', '18:4:0'])
      && JSON.stringify(waited) === '["2",1]' && resent === '2,2,2,3,4' && JSON.stringify(rest) === '["40",3,"40,40,40,41,42",0]' && JSON.stringify(gaveUp) === '[10,"abandon",0,2,0]'
      && JSON.stringify(slow) === '[27,"true,owner,,false 1 stop true,owner,record_slow 26 last false,,,false false,,record_page,false",0]' && JSON.stringify(another) === '[3,4,"3,3,3,4"]'
      && notice.join(' ') === 'false,-,-,true / / false,-,- / / false,-,-,false false,-,-,true false,-,-'
      && JSON.stringify(left) === '["disposed on stop",null,"disposed on dispose",null]' && JSON.stringify(ended) === JSON.stringify(['ended,said false', null, 0]) && guestNone,
    JSON.stringify({ begun, sameKept, stopped, order1, order2, waited, resent, rest, gaveUp, slow, another, notice, left, ended, guestNone }));
  s.stop();
}

{ // input refused by the hosting without being run (429, 503, 508: its limit of PHP processes at once reached): the same
  // request (its number) sent again after 50, 100, 200, 400 and 800 ms at most, meanwhile and for 5 s after the last refusal
  // one request at a time (before: lost, and a key released in it stayed pressed on the remote computer); lost on the way
  // (no answer, a proxy's 502 or 504) again too, but not a guest's (taken as they come: a copy would type twice); a session
  // gone (410) or a request the gateway refused (404) not again, nor one of a session ended meanwhile
  const fetch0 = globalThis.fetch, posts = [], pend = [];
  let answer = () => 204;
  globalThis.fetch = (url, o) => {
    posts.push({ seq: new DataView(o.body.buffer).getUint32(0, true), body: [...o.body].join() });
    const a = answer(posts.length);
    if (a === 'hold') return new Promise((r) => pend.push(() => r({ ok: true, status: 204 })));
    return a === 'network' ? Promise.reject(new TypeError('network')) : Promise.resolve({ ok: a < 300, status: a });
  };
  const clock = testClock({ now: true }), advance = (ms) => clock.advance(ms);
  const { s, keyboard: k, wk } = await session();
  await advance(6000);                                   // (5 s after any refusal of the tests before)
  // refused once: sent again with its own number after 50 ms; the keys typed meanwhile wait for it, then go one request at a time
  let p0 = posts.length;
  answer = (n) => (n === p0 + 1 ? 508 : 'hold');
  key(k, 'keydown', 'ShiftLeft', { shift: true });
  await advance(10);
  tap(k, 'KeyA', { shift: true });
  await advance(10);
  const waited = posts.length - p0;                      // 1: the keys typed meanwhile wait
  await advance(40);
  const again = posts.slice(p0).map((x) => x.seq);
  pend.splice(0).forEach((f) => f());
  await advance(0);
  key(k, 'keyup', 'ShiftLeft', { shift: true });
  await advance(10);
  const oneAtATime = posts.length - p0;                  // 3: the Shift up waits behind the KeyA request
  pend.splice(0).forEach((f) => f());
  await advance(0);
  pend.splice(0).forEach((f) => f());
  await advance(0);
  const order = posts.slice(p0).map((x) => x.seq - posts[p0].seq);
  // 5 s after the last refusal: four at once again
  await advance(5000);
  p0 = posts.length;
  answer = () => 'hold';
  for (const c of ['KeyB', 'KeyC', 'KeyD', 'KeyE', 'KeyF']) { tap(k, c); await advance(0); }
  const backTo4 = posts.length - p0;
  while (pend.length) { pend.splice(0).forEach((f) => f()); await advance(0); }
  // refused every time: 6 tries (the first and 5 more, 1.55 s), then given up; the next request goes with the next number
  await advance(6000);
  p0 = posts.length;
  answer = (n) => (n <= p0 + 6 ? 503 : 204);
  tap(k, 'KeyG');
  await advance(3000);
  tap(k, 'KeyH');
  await advance(0);
  const gaveUp = [posts.slice(p0).map((x) => x.seq - posts[p0].seq).join(), new Set(posts.slice(p0, p0 + 6).map((x) => x.body)).size, s.inflight];
  // lost on the way: again (a network error, 502, 504); not again: 410, 404 (its place filled, with nothing: what comes after does not wait for it)
  const tries = [];
  for (const a of ['network', 502, 504, 410, 404]) {
    await advance(6000);
    p0 = posts.length;
    answer = (n) => (n === p0 + 1 ? a : 204);
    tap(k, 'KeyI');
    await advance(1000);
    tries.push(posts.length - p0);
  }
  // the session ended while one waits to go again: not sent again
  await advance(6000);
  p0 = posts.length;
  answer = () => 508;
  tap(k, 'KeyJ');
  await advance(10);
  wk.onmessage({ data: { t: 'end' } });
  await advance(100);
  const afterEnd = posts.length - p0;
  s.stop();
  // a guest given control: again when refused, not when lost on the way (a copy would type twice)
  const g = new RdpSession({ container: new El(), canvas: new El(), keyboard: new El(), conn: { id: '', name: '' }, csrf: 'x', retries: 0, guest: { link: 'abc.SECRET' }, onState: () => {} });
  g.start();
  await advance(0);
  workers.at(-1).onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify({ watch: 'control', owner: 'ana', conn: 'PC', sid: 'abc' })) } });
  await advance(0);
  const guest = [];
  for (const a of [508, 'network']) {
    await advance(6000);
    p0 = posts.length;
    answer = (n) => (n === p0 + 1 ? a : 204);
    g.key('KeyK', false);
    await advance(1000);
    guest.push(posts.length - p0);
  }
  g.stop();
  clock.restore();
  globalThis.fetch = fetch0;
  check('input refused by the hosting (429, 503, 508): sent again with its number, 5 times at most, one request at a time meanwhile and for 5 s; lost on the way again too (not a guest\'s); 404, 410 and a session ended not again',
    waited === 1 && JSON.stringify(again) === JSON.stringify([again[0], again[0]]) && oneAtATime === 3 && JSON.stringify(order) === '[0,0,1,2]'
      && backTo4 === 4 && JSON.stringify(gaveUp) === JSON.stringify(['0,0,0,0,0,0,1', 1, 0]) && JSON.stringify(tries) === '[2,2,2,1,2]'
      && afterEnd === 1 && JSON.stringify(guest) === '[2,1]',
    JSON.stringify({ waited, again, oneAtATime, order, backTo4, gaveUp, tries, afterEnd, guest }));
}
{ // a key or a mouse button let go in a request that comes over 2 s after a later one (the gateway went on without it), or
  // that never gets there, let go again (before, 1.5.0 too, it stayed pressed on the remote computer: the Windows key, and the
  // next L locked it); not one in time, nor one only slow, nor one pressed again since or in that same request; and 5 times
  // more at most when none gets there. One refused for good: in its own place, with its number, empty if it let nothing go
  // (what comes after it does not wait for it on the gateway)
  const fetch0 = globalThis.fetch, posts = [], seqs = [], pend = [], hex = (x) => [...x].map((b) => b.toString(16).padStart(2, '0')).join('');
  let answer = () => 204;
  globalThis.fetch = (url, o) => {
    posts.push(hex(o.body.slice(4)));
    seqs.push(o.body[0] | o.body[1] << 8);
    const a = answer(posts.at(-1));
    return a === 'hold' ? new Promise((r) => pend.push(() => r({ ok: true, status: 204 }))) : Promise.resolve({ ok: a < 300, status: a });
  };
  const clock = testClock({ now: true }), advance = (ms) => clock.advance(ms);
  const { s, canvas: c, keyboard: k } = await session();
  tap(k, 'KeyR'); await advance(0);                      // (the first one brings the locks' state too)
  const winUp = '0101035b', from = async (f) => { await advance(6000); const n = posts.length; await f(); await advance(20); while (pend.length) { pend.splice(0).forEach((x) => x()); await advance(0); } answer = () => 204; await advance(3000); return posts.slice(n).join(' '); };
  // its request held for ms, a later key's (KeyR) there at once, unless alone
  const held = (ms, { alone = false, then = async () => {} } = {}) => from(async () => {
    s.key('MetaLeft', false); await advance(0);
    answer = (m) => (m === winUp ? 'hold' : 204);
    s.key('MetaLeft', true); await advance(0);
    if (!alone) { tap(k, 'KeyR'); await advance(0); }
    await advance(ms); await then();
  });
  const late = await held(2200), inTime = await held(1700), slow = await held(2200, { alone: true });
  const since = await held(2200, { then: async () => { s.key('MetaLeft', false); await advance(0); } });
  s.key('MetaLeft', true); await advance(0);
  const lost = async (status) => from(async () => { s.key('MetaLeft', false); await advance(0); answer = (m) => (m === winUp ? status : 204); s.key('MetaLeft', true); await advance(0); });
  const places = async (f) => { const n = seqs.length, x = await f(); return [x, seqs.slice(n).map((q) => q - seqs[n]).join('')]; };
  const [refused, inPlace] = await places(() => lost(403)), gone = await lost(410);
  const [whole, empty] = await places(() => from(async () => { answer = () => 403; tap(k, 'KeyR'); await advance(0); }));
  const button = await from(async () => { c.fire('pointerdown', mouse(0, 1)); await advance(0); answer = (m) => (/200010.{8}$/.test(m) ? 403 : 204); c.fire('pointerup', mouse(0, 0)); await advance(0); });
  // pressed again when it is known: a letter held (it repeats), and the mouse dragging: neither let go
  const again = await from(async () => {
    answer = (m) => (/0113$/.test(m) || /200010.{8}$/.test(m) ? 'hold' : 204);
    s.key('KeyR', false); c.fire('pointerdown', mouse(0, 1)); await advance(0); s.key('KeyR', true); c.fire('pointerup', mouse(0, 0)); await advance(0);
    tap(k, 'KeyA'); await advance(2200);
    for (let i = 0; i < 3; i++) { s.key('KeyR', false); await advance(30); }
    c.fire('pointerdown', mouse(0, 1)); await advance(0);
  });
  c.fire('pointerup', mouse(0, 0)); s.key('KeyR', true); await advance(0);
  // ... nor a button pressed and let go again since, its release still waiting to go (four requests on their way)
  const between = await from(async () => {
    c.fire('pointerdown', mouse(0, 1)); await advance(0); answer = () => 'hold';
    c.fire('pointerup', mouse(0, 0)); await advance(0); answer = () => 204; tap(k, 'KeyR'); await advance(2200); answer = () => 'hold';
    tap(k, 'KeyA'); await advance(0); tap(k, 'KeyB'); await advance(0);
    c.fire('pointerdown', mouse(0, 1)); await advance(0); c.fire('pointerup', mouse(0, 0)); await advance(0);
    pend.shift()(); await advance(0);
  });
  // ... nor a key pressed again behind more events than a request takes (255): in the next one, not in that same
  const far = await from(async () => {
    s.key('KeyR', false); await advance(0); answer = (m) => (/^01ff0113/.test(m) ? 403 : 204);
    s.key('KeyR', true); for (let i = 0; i < 260; i++) c.fire('wheel', { deltaX: 0, deltaY: 100, deltaMode: 0, clientX: 9, clientY: 9 });
    s.key('KeyR', false); await advance(0);
  });
  s.key('KeyR', true); await advance(0);
  // what is said of the picture, out of that order: a whole one asked for; those drawn, with the times this session was connected
  // again, since their count starts anew each time (one said late by the connection before stopped the new one's picture)
  const at = posts.length, drew = async (frame) => { s.worker.onmessage({ data: { t: 'gfx', ops: [{ op: 'end', frame }] } }); await advance(20); };
  s.refresh(); await advance(0); await drew(7); await drew(8);
  s.worker.onmessage({ data: { t: 'frame', type: 14, d: Uint8Array.of(1) } }); await drew(9);
  const picture = posts.slice(at).join(' '), free = seqs.slice(at).every((q) => q === 0xffff);
  s.stop(); clock.restore(); globalThis.fetch = fetch0;
  const tapR = '010200130113', win = '0101025b', kept = again.split(' 0102001e011e ')[1];   // (what went after the A)
  check('a key or a button let go in a request that comes too late, or never, let go again; not one in time, only slow, pressed again since or in that request',
    late === [win, winUp, tapR, winUp].join(' ') && inTime === [win, winUp, tapR].join(' ') && slow === [win, winUp].join(' ') && since === [win, winUp, tapR, win].join(' ')
      && refused === [win, ...Array(6).fill(winUp)].join(' ') && gone === [win, winUp].join(' ') && inPlace === '0111111' && whole === [tapR, ...Array(5).fill('0100')].join(' ') && empty === '000000' && /^\S+90\S{8}( \S*200010\S{8}){6}$/.test(button)
      && /^(01010013 ){3}\S*200090\S{8}$/.test(kept) && (between.match(/2000[19]0/g) || []).join() === '200090,200010,200090,200010'
      && /0013( 0100)?$/.test(far) && !far.includes('01010113'),
    JSON.stringify({ late, inTime, slow, since, refused, inPlace, gone, whole, empty, button, again, between, far: far.slice(-60) }));
  check('what the page says of the picture waits behind no key: out of order, and each picture drawn with the connection it is of',
    free && picture === '06 0a070000000100000000 0a080000000200000000 0a090000000100000001', `${free} ${picture}`);
}

// ------------------------------------------------------------ keys and buttons held, a paste, the end of a session

{
  // a key typed before the session's token (still connecting): its lock keys were taken as synced, and never were after it
  // (here and below: only this session's worker and requests, see session())
  const syncs = (from) => sent.slice(from).filter((r) => r.payload[0] === 1 && r.url.includes(`sid=${s.sid}`)).reduce((n, { payload: p }) => {
    for (let o = 2, i = 0; i < p[1]; i++) { const t = p[o] >> 5; if (t === 3) n++; o += t === 0 ? 2 : t === 3 ? 1 : t === 4 ? 3 : 7; }
    return n;
  }, 0);
  const caps = (k, type) => k.fire(type, { code: 'KeyA', key: 'a', ctrlKey: false, metaKey: false, shiftKey: false, repeat: false, isComposing: false,
    keyCode: 0, getModifierState: (m) => m === 'CapsLock' });
  const keyboard = new El();
  const s = new RdpSession({ container: new El(), canvas: new El(), keyboard, conn: { id: 'c', resize: 'fit' }, csrf: 'x', retries: 3, onState: () => {} });
  s.start();
  await tick();
  const wk = s.worker, status = (j) => wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  caps(keyboard, 'keydown'); caps(keyboard, 'keyup');     // connecting: nothing sent
  status({ token: 't' });
  status({ connected: true });
  await tick();
  const f = sent.length;
  caps(keyboard, 'keydown'); caps(keyboard, 'keyup');
  await tick();
  check('lock keys: a key typed while connecting does not count them as synced; the first key after the token syncs them', syncs(f) === 1, String(syncs(f)));
  s.stop();
}
{
  // the session ended: Tab and Esc are the page's again, so the keyboard alone reaches its buttons (they were held on the
  // remote screen, with nothing behind it); connected, they are the remote computer's
  const { s, wk, keyboard: k } = await session();
  const connected = ['Tab', 'Escape'].map((c) => !!key(k, 'keydown', c).prevented);
  ['Tab', 'Escape'].forEach((c) => key(k, 'keyup', c));
  s.stop();
  wk.onmessage({ data: { t: 'end' } });
  const ended = ['Tab', 'Escape'].map((c) => !!key(k, 'keydown', c).prevented);
  check('keyboard: Tab and Esc go to the remote computer while connected, to the page once the session ended', connected.join() === 'true,true' && ended.join() === 'false,false',
    JSON.stringify({ connected, ended }));
}
{
  // Shift held while the connection drops and comes back: the new connection's computer has no key held, so the next key
  // with Shift presses it there again (the page thought it still held there, and Shift+Arrow went as Arrow)
  const clock = testClock();
  const { s, wk, keyboard: k } = await session();
  key(k, 'keydown', 'ShiftLeft', { shift: true });
  wk.onmessage({ data: { t: 'end' } });
  await clock.advance(1000);                             // the first retry
  const w2 = s.worker, st = (j) => w2?.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  st({ token: 't2' });
  st({ connected: true });
  await clock.advance(0);
  const f = sent.length;
  key(k, 'keydown', 'ArrowLeft', { shift: true });
  key(k, 'keyup', 'ArrowLeft', { shift: true });
  key(k, 'keyup', 'ShiftLeft');
  await clock.advance(0);
  clock.restore();
  const keys = events(f, s.sid).join(' ');
  check('reconnection: a Shift still held is pressed again on the new connection with the next key', !!w2 && w2 !== wk && keys === 'ShiftLeft↓ ArrowLeft↓ ArrowLeft↑ ShiftLeft↑',
    keys);
  s.stop();
}
{
  // a mouse button whose release the page did not see (its pointerup lost, the pointer capture taken away, the focus gone
  // to another window) stayed pressed on the remote computer: released at the next move, when the capture is lost, or when
  // the session's keyboard loses the focus; a plain click as before
  const { s, canvas: c, keyboard: k } = await session();
  const seen = async (f) => { const n = sent.length; f(); await tick(); return events(n, s.sid).join(' '); };
  const lostUp = await seen(() => { c.fire('pointerdown', mouse(0, 1)); c.fire('pointermove', mouse(-1, 0)); });
  const lostCapture = await seen(() => { c.fire('pointerdown', mouse(2, 2)); c.fire('lostpointercapture', { pointerId: 1, pointerType: 'mouse' }); });
  const blurred = await seen(() => { k.focus(); c.fire('pointerdown', mouse(0, 1)); k.blur(); });
  const click = await seen(() => { c.fire('pointerdown', mouse(0, 1)); c.fire('pointerup', mouse(0, 0)); c.fire('lostpointercapture', { pointerId: 1, pointerType: 'mouse' }); });
  check('mouse: a button released unseen is released over there (next move, capture lost, focus lost); a click as before',
    JSON.stringify([lostUp, lostCapture, blurred, click]) === JSON.stringify(['mouse:9000 mouse:1000', 'mouse:a000 mouse:2000', 'mouse:9000 mouse:1000', 'mouse:9000 mouse:1000']),
    JSON.stringify([lostUp, lostCapture, blurred, click]));
  s.stop();
}
{
  // Ctrl+V of files going up for minutes: the keys typed meanwhile wait 2.5 s at most, then go without the Ctrl+V (the files
  // say when they are ready to paste; before, every key waited for the whole upload while clicks went on). An upload that
  // failed presses no V (it pasted what the remote clipboard had before)
  const clock = testClock();
  const { s, keyboard: k, from } = await session();
  let uploaded;
  s.clipboard = { fromPasteEvent: () => new Promise((r) => { uploaded = r; }) };
  key(k, 'keydown', 'ControlLeft', { ctrl: true });
  key(k, 'keydown', 'KeyV', { ctrl: true });
  k.fire('paste', { clipboardData: {} });
  key(k, 'keyup', 'KeyV', { ctrl: true });
  key(k, 'keyup', 'ControlLeft');
  tap(k, 'KeyA');
  await clock.advance(2000);
  const waiting = events(from, s.sid).join(' ');
  await clock.advance(600);
  const capped = events(from, s.sid).join(' ');
  uploaded();
  await clock.advance(0);
  const late = events(from, s.sid).join(' ');
  const noUpload = [];
  for (const answer of [() => Promise.reject(new Error('upload')), () => Promise.resolve(false)]) {   // an image's, the files'
    s.clipboard = { fromPasteEvent: answer };
    const f = sent.length;
    key(k, 'keydown', 'ControlLeft', { ctrl: true });
    key(k, 'keydown', 'KeyV', { ctrl: true });
    k.fire('paste', { clipboardData: {} });
    key(k, 'keyup', 'KeyV', { ctrl: true });
    key(k, 'keyup', 'ControlLeft');
    await clock.advance(10);
    noUpload.push(events(f, s.sid).join(' '));
  }
  // cut off and connecting again quietly: the 2.5 s count once connected (before, a Ctrl+V pressed then was dropped)
  const cutFrom = sent.length;
  s.clipboard = { fromPasteEvent: () => new Promise((r) => { uploaded = r; }) };
  s.hushSince = 1;
  key(k, 'keydown', 'ControlLeft', { ctrl: true });
  key(k, 'keydown', 'KeyV', { ctrl: true });
  k.fire('paste', { clipboardData: {} });
  key(k, 'keyup', 'ControlLeft');
  await clock.advance(6000);
  [s.hushSince, s.up] = [0, false];                       // its input taken, the desktop not back yet
  await clock.advance(6000);
  s.up = true;
  await clock.advance(4000);
  uploaded();
  await clock.advance(0);
  const cut = events(cutFrom, s.sid).join(' ');
  clock.restore();
  check('paste: keys wait for a long upload 2.5 s at most, then go without the Ctrl+V; a failed upload presses no V; a cut does not count',
    waiting === 'ControlLeft↓' && capped === 'ControlLeft↓ ControlLeft↑ KeyA↓ KeyA↑' && late === capped && noUpload.every((x) => x === 'ControlLeft↓ ControlLeft↑')
      && cut === 'ControlLeft↓ KeyV↓ KeyV↑ ControlLeft↑',
    JSON.stringify({ waiting, capped, late, noUpload, cut }));
  s.stop();
}
{
  // "Disconnect" (or the view left) while waiting to connect again: ended at once (there is no stream to say so: the page
  // kept saying "Reconnecting" for ever), and no connection made after it
  const clock = testClock();
  const { s, wk, states } = await session();
  wk.onmessage({ data: { t: 'end' } });
  const waiting = states.at(-1);
  s.stop();
  await clock.advance(15000);
  clock.restore();
  check('end: stopped while waiting to reconnect, ended at once and not connected again', waiting === 'reconnecting:network' && states.at(-1) === 'ended:user'
    && !s.worker, states.join(' > '));
}
{
  // through the WebSocket service: nothing answers the input, so no latency is measured (null, not 0 ms said good); the
  // goodbye (QUIT) goes over HTTP, as without the service: the page ends the worker at once after it (the view left),
  // before the worker sent it, and the gateway took the end for a network drop
  const keyboard = new El();
  const s = new RdpSession({ container: new El(), canvas: new El(), keyboard, conn: { id: 'c', resize: 'fit' }, csrf: 'x', retries: 3, onState: () => {}, ws: 'ws' });
  s.start();
  await tick();
  const wk = s.worker, status = (j) => wk.onmessage({ data: { t: 'frame', type: 3, d: new TextEncoder().encode(JSON.stringify(j)) } });
  wk.onmessage({ data: { t: 'transport', ws: true } });
  status({ token: 't' });
  status({ connected: true });
  tap(keyboard, 'KeyA');
  await tick();
  const rtt = s.counts.rtt, n0 = sent.length, m0 = wk.msgs.length, sid = s.sid;
  s.stop();
  s.dispose();
  await tick();
  const quit = sent.slice(n0).filter((r) => r.payload[0] === 5 && r.url.includes(`sid=${sid}`)).map((r) => r.headers['X-MuDesk-Token']);
  const toWorker = wk.msgs.slice(m0).filter((m) => m.cmd === 'send' && m.body[4] === 5).length;
  check('WebSocket service: no latency said (not 0 ms); "Disconnect" sends its goodbye over HTTP, which the worker ended at once cannot lose',
    rtt === null && JSON.stringify(quit) === '["t"]' && toWorker === 0, JSON.stringify({ rtt, quit, toWorker }));
}

console.log(failed ? `\n${failed} failed` : '\nAll tests passed');
process.exit(failed ? 1 : 0);
