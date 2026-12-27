// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// RDP session in the browser: receives frames from rdp.php, draws them on a canvas and sends input back.
'use strict';

import { boundsOf, cssColor, desktopFits, gatewayRecords, grow, isTextCursor, LANE_ROOM, newCanvas, noBox, pngOf, pointerDecode } from './gfx.js';
import { SCANCODES, ev, typedText } from './keymap.js';
import { GfxSurfaces } from './gfxsurfaces.js';
import { bitmapImage, drawBitmap, drawPattern, drawRop, drawText, glyphPath } from './orders.js';
import { PageRecorder, REC, REC_FAILED, REC_LAST } from './pagerec.js';

const FATAL = new Set(['app_not_opened', 'auth_failed', 'password_expired', 'account_locked', 'account_disabled', 'account_restricted',
  'account_expired', 'logon_not_granted', 'target_denied', 'too_many_sessions', 'cert_changed', 'cert_new', 'cert_unexpected', 'rdp_unsigned', 'nla_required',
  'nla_unavailable', 'rdp_security', 'rdp_unencrypted', 'tls_required', 'license', 'license_rds', 'user', 'killed', 'idle', 'invalid_request',
  'redirect', 'routing_token', 'gateway_auth', 'gateway_denied', 'gateway_not_allowed', 'gateway_unsupported', 'gateway_consent', 'gateway_unreachable', 'mitm', 'unreachable', 'auth', 'csrf', 'pending', 'signed_out', 'app_not_allowed', 'app_not_found', 'app_failed', 'app_locked',
  'app_unsupported', 'record_failed', 'outside_hours', 'conn_in_use']);
// while reconnecting: the lost session may still count for a minute on the gateway, the computer may be restarting
const RETRY_ON_RECONNECT = new Set(['too_many_sessions', 'conn_in_use', 'unreachable', 'gateway_unreachable']);
const NO_RECONNECT_ERRORINFO = new Set([0x1, 0x2, 0x3, 0x4, 0x5, 0x6, 0x7, 0x9, 0xa, 0xb, 0xc]);
// a running session cut off with no reason from its server: connected again at once and without saying so, its picture kept
// and the keys typed meanwhile (up to HUSH_KEYS) sent once it is back. Cut by the server's side (the hosting ended its PHP
// process, a proxy cut its stream: the gateway still answers) it is back in well under a second, a try the hosting refused
// made again at once (HUSH_TRY); cut by the network (the browser offline, or nothing from the gateway for STALL_MS: its
// keep-alive comes every 2 s), tried again as soon as the network is back. Not back HUSH_MS after the cut: "Reconnecting",
// the configured tries. Only after it ran HUSH_AFTER_MS (one cut again at once waits as before). Before, the page said
// "Reconnecting" over the desktop, waited a second before the first try, and what was typed was lost
const HUSH_MS = 5000, HUSH_AFTER_MS = 3000, HUSH_KEYS = 400, STALL_MS = 4000;
// Connected again for a decoder that failed (#renew), what was typed and clicked before "Reconnecting" is said stays kept until
// the new connection has a desktop, KEPT_MS after the old one ended at most, and goes to the same computer's same Windows
// session only: the gateway sees to it (Client::keptComes), told where it was made (mend) and where it ends (MSG.KEPT)
const KEPT_MS = 30000, KEPT_MOVE = 20;                    // (ms from one point to the next of a line the mouse draws meanwhile)
/** Whether an input event only lets go of a key or a button, or says the locks (Caps Lock...): kept always. */
const frees = (e) => e[0] >> 5 === 3 || ev.press(e) % 2 === 1;
/** What it is of what is kept, each with HUSH_KEYS of its own: a move, what the mouse's buttons and wheel do, or of the keyboard. */
const kindOf = (e) => (e[0] >> 5 !== 1 && e[0] >> 5 !== 2 ? 'keys' : e[0] === 0x20 && e[1] === 0 && e[2] === 8 ? 'move' : 'mouse');
const HUSH_TRY = [0, 150, 300, 600, 1000];               // ms before each quiet try (the last one again until HUSH_MS)
// connected again before the hosting's cut (the administrator's rdp_renew; the gateway says when it comes, renew_in): from
// RENEW_FROM of the time left, at the first RENEW_IDLE ms its user leaves keyboard and mouse alone, so that the pause of a
// new connection (about 2 s, most of it Windows) goes by unseen; RENEW_LAST ms before the cut, whatever the user does
const RENEW_FROM = 0.75, RENEW_IDLE = 3000, RENEW_LAST = 10000;
// the browser's H.264 decoder failing again within LOST_GAP ms: decoded in software from then on; that one failing too, without
// H.264, as in a browser that has none, until the user connects anew (see #badDecoder)
const LOST_GAP = 600000;
// ... and connected again (a new connection begins with a key frame) with nothing that brings the picture back for MEND_WAIT ms
// more than the worker waits to say it (#unstall), where the server takes its layout again (Display Control), at once elsewhere
const MEND_WAIT = 16000;
// H.264 decoding in this browser (WebCodecs): the server only gets AVC420 offered when it works
const AVC = typeof VideoDecoder === 'undefined' ? Promise.resolve(false)
  : VideoDecoder.isConfigSupported({ codec: 'avc1.42e01f', optimizeForLatency: true }).then((r) => !!r.supported, () => false);
/** An identifier made here: n random bytes in hexadecimal. */
export const randomHex = (n) => [...crypto.getRandomValues(new Uint8Array(n))].map((b) => b.toString(16).padStart(2, '0')).join('');
const BUTTONS = [0x1000, 0x4000, 0x2000];               // left, middle, right
const BUTTON_BITS = [1, 4, 2, 8, 16];                    // PointerEvent.button -> its bit in PointerEvent.buttons
const MODIFIER = /^(Control|Alt|Shift|Meta|OS)/;
/** Phones and tablets without a mouse or touchpad. */
export const touchOnly = () => matchMedia('(pointer: coarse)').matches && !matchMedia('(any-pointer: fine)').matches;
/**
 * Several monitors resized to their windows: the same arrangement with the new sizes. Side by side (a row, as screens
 * usually are) or one above the other (a column), touching and aligned; the primary stays at 0,0. Null for any other
 * arrangement (then the monitors keep their size).
 */
export function arrange(mons, room) {
  const order = (k, s) => [...mons.keys()].sort((a, b) => mons[a][k] - mons[b][k]).every((i, n, o) => n === 0 || mons[i][k] >= mons[o[n - 1]][k] + mons[o[n - 1]][s] - 1)
    && [...mons.keys()].sort((a, b) => mons[a][k] - mons[b][k]);
  const row = order('vx', 'w'), col = !row && order('vy', 'h');
  if (!row && !col) return null;
  const next = mons.map((m, i) => ({ ...m, w: room[i].w, h: room[i].h, vx: 0, vy: 0 }));
  let at = 0;
  for (const i of row || col) {
    next[i][row ? 'vx' : 'vy'] = at;
    at += row ? next[i].w : next[i].h;
  }
  const p = next.find((m) => m.primary) || next[0], [dx, dy] = [p.vx, p.vy];
  return next.map((m) => ({ ...m, vx: m.vx - dx, vy: m.vy - dy }));
}

/** Where a canvas is on the screen: its window's viewport (Firefox gives it; elsewhere from the window frame) plus its box. */
function screenBox(c) {
  const win = c.ownerDocument?.defaultView || window, r = c.getBoundingClientRect();
  const x = win.mozInnerScreenX ?? win.screenX + (win.outerWidth - win.innerWidth) / 2;
  const y = win.mozInnerScreenY ?? win.screenY + (win.outerHeight - win.innerHeight);
  return { left: x + r.left, top: y + r.top, width: r.width, height: r.height };
}

/**
 * How much this screen enlarges what it shows, in steps of 25 % from 100 to 200 (devicePixelRatio: 1.25 is 125). The
 * sharpest picture asks the remote desktop for that many more pixels (see scaleNow).
 */
export const screenScale = () => Math.max(100, Math.min(200, Math.round((globalThis.devicePixelRatio || 1) * 4) * 25));

/**
 * CSS size of a canvas shown whole in a w x h box, in proportion (letterboxed); 1:1 when within 2 %: a remote pixel to a
 * CSS pixel or, with the sharpest picture (its canvas the screen's own pixels), to a pixel of the screen, exactly (a size
 * rounded to CSS pixels was resampled, blurred again).
 */
function contain(c, w, h) {
  const dpr = (c.ownerDocument?.defaultView || globalThis).devicePixelRatio || 1;
  const s = Math.min(1e3, w / c.width, h / c.height);
  if (dpr > 1 && Math.abs(s * dpr - 1) < 0.02) {
    c.style.width = c.width / dpr + 'px';
    c.style.height = c.height / dpr + 'px';
    return;
  }
  const scale = Math.abs(s - 1) < 0.02 ? 1 : s;
  c.style.width = Math.floor(c.width * scale) + 'px';
  c.style.height = Math.floor(c.height * scale) + 'px';
}
const MSG = { INPUT: 1, RESIZE: 2, VISIBLE: 3, CLIP: 4, QUIT: 5, REFRESH: 6, TEXT: 7, PASTE: 8, GFX_ACK: 10, DIAG: 11, CLIP_PASTE: 12, MONITORS: 13, RAIL: 14, MIC: 15, TOUCH: 16, GW_CONSENT: 17,
  CAM: 18, FOLDER: 19, FOLDER_IO: 20, FOLDER_LIST: 21, REC, KEPT: 23 };
const LANE = 0xFFFFFFFF;                                 // out of order (Sessions::OUT_OF_BAND): camera pictures, the folder's answers, the recording's video
const ANY_ORDER = new Set([MSG.REFRESH, MSG.GFX_ACK]);   // ... and these, among the numbered: a late key's request does not stop the picture
const GUEST_MSG = new Set([MSG.INPUT, MSG.TEXT, MSG.PASTE, MSG.TOUCH]);   // what a guest given control sends (Sessions::GUEST_TYPES)
const SC = { minimize: 0xF020, maximize: 0xF030, restore: 0xF120, close: 0xF060 };   // RemoteApp window commands (SC_*)
const DIAG_MAX = 300;                                    // browser notes per session in diagnostic mode
// what the server's data may make this page do in a second, at most (RdpSession#may). In desktops: px, the pixels drawn; rop,
// those of pixel-by-pixel ROPs (a whole getImageData and putImageData each). bits: of the glyphs made into paths (every
// cell offered, filled whole, is about 2 million); runs: of pixels, of the text's glyphs, and 10 more each (a letter has
// some 11 in the fonts of consoles and windows: 950,000 letters, or 14 whole 4K screens of a console); work: microseconds,
// by WORK; sound: bytes decoded, by soundCost (a session's, 1 million at most as it sounds), and taped, those of a
// recording made in the page; logs: lines
const MOST = { px: 150, rop: 20, bits: 8e6, runs: 2e7, work: 1e6, sound: 8e6, taped: 8e6, logs: 50 };
const NOT_DRAWN = new Set(['sound', 'taped', 'logs']);   // (of those, nothing is missing in the picture)
const LEFT = { px: 'drawing: orders past 150 desktops or their 1 s of work', rop: 'drawing: ROP operations past 20 desktops',
  bits: 'drawing: glyphs past 8 million bits', runs: 'drawing: text past 20 million runs', sound: 'sound past 8 million bytes', taped: 'sound past 8 million bytes', logs: 'messages past 50' };
// what each order takes whatever its size, in microseconds, measured on a slow computer (2 cores, both busy): orders of one
// pixel, or of none, went uncounted (65,535 pattern brushes of 1 x 1 in an update of 65 KB: 9 s of the page)
// made: a cached bitmap's canvas, and 1 more for each MADE_PX of its pixels (1 x 1 to 64 x 64: 150 to 250; 1024 x 1024: 62,000)
const WORK = { fill: 4, invert: 4, copy: 12, mem: 10, made: 250, pattern: 15, text: 5, rect: 5, window: 15, desktop: 15, pointer: 800 };
const MADE_PX = 16;
const RAIL_RECTS = 1024;                                 // visible parts of a RemoteApp's windows, one by one, at most (then each window's whole)
const REC_BACKLOG = 256 << 20;                           // bytes of a recording made in the page waiting to go, at most (measured at 1080p: 118 minutes of a still screen, 19 of text that moves, 12 of a video)
const CAM_QUEUE = 30;                                    // the camera's H.264 pictures waiting to go at most (about a second)
/** The desktop some monitors make: [left, top, right, bottom], where the server has them. */
const layoutBox = (mons) => boundsOf(mons.map(({ vx = 0, vy = 0, w, h }) => [vx, vy, vx + w, vy + h]));
/** The out-of-order lane: what waits to go, how many are out and their bytes (out: told by the worker, through the WebSocket service). */
const newLane = () => ({ busy: 0, bytes: 0, out: [], cam: null, camQ: [], camKey: false, folder: [], rec: [], recOut: 0, recWait: false });   // (recOut: the recording whose piece is out)
/** The number of the recording a piece is of (see PageRecorder). */
const recOf = (m) => m[1] | (m[2] << 8);
const REC_TRIES = 10;                                    // times a piece of it is sent (again with each next piece, about a second apart)
const INPUT_RETRY = [50, 100, 200, 400, 800];            // ms before each new try of an input request that did not get there (1.55 s in all)
const REFUSED = new Set([429, 503, 508]);                // answered without being run (a hosting's limit of processes at once, its own rate limit)
const INPUT_LATE = 2000;                                 // ms a request missing is waited for by the gateway (Sessions::GAP_WAIT)
const REFUSED_QUIET = 5000;                              // ms after the last of those with one input request at a time
const PASTE_CAP = 2500;                                  // ms a paste holds the keys typed after it, at most (see the paste event)

/**
 * The RDP password sealed for the gateway with a key of the web session's CSRF token (AES-256-GCM; base64 of its iv and
 * the sealed text), as Http::takePassword opens it: the page keeps and sends only this, never the password in the clear
 * (before, the tab's memory held it for as long as the session lasted, and so did the request the server keeps). Null
 * without WebCrypto (a page not on HTTPS): the password then goes as before.
 */
export async function sealPassword(pw, csrf) {
  if (!globalThis.crypto?.subtle || typeof pw !== 'string') return null;
  const enc = new TextEncoder();
  const key = await crypto.subtle.importKey('raw', await crypto.subtle.digest('SHA-256', enc.encode('MuDeskClient RDP password|' + csrf)), 'AES-GCM', false, ['encrypt']);
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const box = new Uint8Array(await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, enc.encode(pw)));
  const all = new Uint8Array(12 + box.length);
  all.set(iv);
  all.set(box, 12);
  let s = '';
  for (const b of all) s += String.fromCharCode(b);
  return btoa(s);
}

export class RdpSession {
  /**
   * @param {object} o {container, canvas, keyboard (textarea), conn, csrf, retries (automatic reconnections), onState(state, info)};
   *   guest: {link} to watch a session shared with a link (view only, or with control when the owner gave it);
   *   replay: {sid, from (ms), speed} to play a session's recording (administrators and auditors); with video: true, read as
   *   fast as it goes to make a video of it (see recvideo.js: onCapture(ms) takes each picture, the sound comes with its time);
   *   ws: the WebSocket service's path when it answered (see tools/ws-server.php): the session's stream and input go through
   *   it, everything else as always (the worker falls back to HTTP when it does not open)
   */
  constructor(o) {
    Object.assign(this, o);
    this.ctx = this.canvas.getContext('2d', { alpha: !!this.conn.app });
    this.surface = this.canvas;                         // remote desktop pixels (an offscreen canvas with several monitors)
    this.sctx = this.ctx;
    // RemoteApp: the remote desktop is drawn off screen and only the visible parts of the program's windows are copied here,
    // over the page (the rest of that desktop is not painted by the server: what is left there is stale)
    // goneMs: how long without any window of the program before the session ends (a program may close one window and
    // open the next a moment later: its sign-in, then its main window)
    // slowMs: asked for, how long before the page says it is taking longer than usual; giveUpMs: how long before it says the
    // program did not open (meanwhile, a session the server ends for having no program is connected again, quietly)
    this.rail = this.conn.app ? { wins: new Map(), active: 0, soon: 0, seen: false, closing: 0, goneMs: 3000, slowMs: 15000,
      giveUpMs: 90000 } : null;
    if (this.rail) {
      this.surface = document.createElement('canvas');
      this.sctx = this.surface.getContext('2d', { alpha: false });
      this.conn = { ...this.conn, resize: 'dynamic' };     // its desktop is this window: maximized programs fill it
    }
    this.views = [{ canvas: this.canvas, keyboard: this.keyboard, x: 0, y: 0 }];
    this.multi = false;
    this.pointers = new Map();
    // what the server's data did in this second (see #may), and what was said of it
    this.spent = { at: -Infinity };
    this.saidLeft = new Set();
    this.#second(0);
    this.counts = { frames: 0, bytes: 0, bytesAt: 0, rtt: 0 };   // quality indicator: painted frames, bytes received (and when), input latency (ms)
    this.tap = { at: 0, x: -1, y: -1, keyboard: null };   // last touch tap: the text cursor after it opens the keyboard
    this.touchOn = false;                                // multitouch to Windows (the gateway's {"touch": true})
    this.touchpad = false;                               // the fingers move a pointer, as a laptop's touchpad (see setTouchpad)
    this.pad = null;                                     // ... its pointer: {el, at: [x, y] on the remote desktop}
    this.padG = null;                                    // ... the fingers on it now (see #padTouch)
    this.contacts = new Map();                           // pointerId -> {id, x, y, state, after}
    this.down = new Set();
    this.events = [];
    this.move = null;
    this.outbox = [];
    this.inflight = 0;
    this.keepalive = 0;                                  // bytes of keepalive requests in flight
    this.refusedAt = -Infinity;                          // when the hosting last refused an input request (performance.now)
    this.inputSeen = false;                              // set on every input; the page clears it (keeps the web session alive)
    this.disp = false;
    this.attempt = 0;
    this.wheel = { x: 0, y: 0 };
    this.locks = -1;
    this.pasting = false;
    this.deferred = [];
    this.sticky = new Set();
    this.composing = null;                               // IME composition on a computer: 'text', or 'keys' after a dead key
    this.dead = false;                                   // the last key sent was a dead key
    this.zoom = { z: 1, x: 0, y: 0 };
    this.clipboard = null;                               // set by the clipboard bridge
    this.audio = null;                                   // AudioPlayer when audio is enabled
    // whether n bytes more of the server's sound may be decoded in this second: by that player, and by a recording made in the
    // page (before, any amount: 8 s of a hostile server's, 570 MB in the page)
    this.maySound = (n) => this.#may('sound', n);
    this.mayTape = (n) => this.#may('taped', n);
    this.mic = null;                                     // MicCapture when the microphone is offered
    this.cam = null;                                     // CamCapture when the camera is offered (with the microphone)
    this.folder = null;                                  // LocalFolder: a folder of this computer shared in the session
    this.lane = newLane();
    this.recorder = null;                                // a recording started in the session, made in this page (pagerec.js)
    this.recEnds = new Map();                            // those stopped whose last piece is not in the gateway yet, by their number
    this.gwRecords = false;                              // the gateway records what the server draws (a connection always recorded)
    this.#bindPointer(this.canvas, this.views[0]);
    this.#bindKeyboard(this.keyboard);
    this.#bindWindow();
  }

  // ------------------------------------------------------------ connection

  start(extra = {}) {
    if (this.disposed) return;                           // the page left it (a Connect still waiting for a permission meanwhile)
    // a password given in the clear: sealed before anything is sent, and not kept so (see sealPassword)
    const { password, ...rest } = extra;
    this.extra = rest;
    const sealed = typeof password === 'string' ? sealPassword(password, this.csrf).catch(() => null).then((s) => { this.extra = { ...this.extra, ...(s ? { password_sealed: s } : { password }) }; }) : null;
    this.stopped = false;
    this.appClosed = false;
    Object.assign(this, { quiet: false, railSince: 0, appNotOpened: false, cut: null, scaleGiven: 0 });   // RemoteApp: a new wait for its program
    this.attempt = 0;
    Promise.all([AVC, sealed]).then(([avc]) => { if (this.disposed || this.stopped) return; Object.assign(this, { avc, soft: false, lostAt: -Infinity }); this.#run(); });
  }

  stop() {
    this.stopped = true;
    clearTimeout(this.renewTimer);
    clearTimeout(this.hushTimer);
    this.hushSince = 0;
    this.hushKeys = this.mend = null;
    this.#recDrop();                                     // (the gateway closes its recordings with the session)
    this.mic?.stop();
    this.cam?.stop();
    if (!this.worker && this.again) {                   // waiting to connect again: no stream to end, so it ends here (before,
      clearTimeout(this.again);                          // the page kept saying "Reconnecting" for ever)
      this.again = 0;
      this.ended = { end: 'user' };
      this.#finish();
      return;
    }
    if (this.sid) this.#post([MSG.QUIT]);
    // a worker that never ends (busy in a long decode a hostile server asked for: it never reads the 'stop') is ended by force
    // after 3 s. Before, Disconnect did nothing until the page was closed
    const wk = this.worker;
    setTimeout(() => {
      if (!wk || wk !== this.worker || this.ended) return;
      wk.terminate();
      this.worker = null;
      this.sid = this.token = null;
      this.ended = { end: 'user' };
      this.#finish();
    }, 3000);
    if (this.replay || this.guest) { this.worker?.postMessage({ cmd: 'stop' }); return; }   // (nothing of theirs to say goodbye with)
    setTimeout(() => this.worker?.postMessage({ cmd: 'stop' }), 300);
  }

  /** Whether there is no connection to send input to: for a decoder that failed, until the new one has its desktop. */
  #cutOff() {
    return !this.token || !!this.mend;
  }

  /**
   * Keeps something typed or clicked while connecting again quietly, HUSH_KEYS of each kind at most (a key is not lost for the
   * wheel turned before it); what lets go of something, always. Of a mouse that only moves, its last place; with a button
   * down, the line it draws, a point each KEPT_MOVE ms (without them, a drag was a straight line).
   */
  #keep(what, up = false) {
    const all = this.hushKeys, m = this.mend, kind = kindOf(what), room = all.filter((k) => kindOf(k) === kind).length < HUSH_KEYS;
    if (m?.shut && !up) return;
    if (kind === 'move' && all.length && kindOf(all.at(-1)) === kind && (!room || !m.down.size || Date.now() - m.point < KEPT_MOVE)) all[all.length - 1] = what;
    else if (up || room) {
      all.push(what);
      if (kind === 'move') m.point = Date.now();
      if (kind === 'mouse' && m && ev.press(what) >= 0) m.down[up ? 'delete' : 'add'](ev.press(what) >> 1);
    }
  }

  /** What was kept goes, in order. */
  #sendKept() {
    const kept = this.hushKeys || [];
    if (this.hushKeys) this.hushKeys = [];
    for (const k of kept) k.text !== undefined ? this[k.how](k.text) : this.#input(k);
  }

  /** The page is done with this session: its window listeners go, and its worker (no more memory held by the tab). */
  dispose() {
    this.disposed = true;                                // (never started again: see start)
    this.#recDrop();                                     // (the page left the session: nothing more drawn, recorded or sent)
    this.leaveWindow?.abort();
    this.resizeObs?.disconnect();
    this.audio?.close?.();
    if (this.stopped) { this.worker?.terminate(); this.worker = null; }
  }

  /** The remote desktop's size for this window: its CSS pixels or, with the sharpest picture (scaleNow), the screen's own. */
  viewSize() {
    const r = this.container.getBoundingClientRect(), k = (this.scaleNow || 100) / 100;
    return { w: Math.max(200, Math.min(8192, Math.floor(r.width * k) & ~1)), h: Math.max(200, Math.min(8192, Math.floor(r.height * k))) };
  }

  #run() {
    const sid = randomHex(16);
    this.nextMons = null;
    this.pendingLayout = false;
    this.sized = false;                                  // (the desktop's size not yet said by the server on this connection)
    // the screens whose window is open now; the same as before (connected again quietly, or before the hosting's cut): the
    // picture kept as it is (before, every screen went black until the server drew it all again)
    if (this.multi) { const next = this.#wanted(); if (!this.#sameLayout(next)) this.#setLayout(next); }
    // the sharpest picture, by itself on a screen that enlarges what it shows (one screen): the remote desktop asked for in the
    // screen's own pixels at its scale; the gateway says what it gives (scale in "connected": 100 when it has no room for it,
    // see scaleAsked)
    // (not RemoteApp: its windows and taskbar are placed over the page in its own pixels). Connected again, what the first
    // connection was given (scaleGiven): the remote session does not switch between two sizes of its text and icons
    this.scaleNow = this.scaleAsked = this.multi || this.replay || this.guest || this.rail ? 100 : this.scaleGiven || screenScale();
    const one = this.multi && this.mons.length === 1 ? this.mons[0] : null;   // only this window's: a plain one-monitor session
    const { w, h } = one ? { w: one.w, h: one.h } : this.viewSize();
    // (down: not while keys are kept, one still held may be let go before they are sent)
    // (gen: requests of the connection before still in flight no longer count; locks: synced again on the next key; down,
    // autoShift, cmd: a new connection's computer has no key held, so a Shift still held is pressed there again by the next
    // key's own state, see #syncShift: kept, Shift+Arrow went as Arrow)
    Object.assign(this, { sid: null, token: null, viaWs: false, seq: 0, inflight: 0, gen: (this.gen || 0) + 1, outbox: [], events: [], move: null, ack: null, ackOwed: false,
      pressed: new Map(), packs: 0, arrived: -1, locks: -1, inView: true, disp: false, ended: null, again: 0, down: this.hushKeys?.length ? this.down : new Set(), autoShift: false, cmd: null, bcache: new Map(), gcache: new Map(),
      lane: newLane(), lateSize: null });
    if (this.rail) {                                     // the server sends its windows again
      clearTimeout(this.rail.closing);
      Object.assign(this.rail, { active: 0, ready: false, seen: false, closing: 0, asked: 0 });
      // (connected again quietly: shown until it does, its "began" takes them away; before, gone at once, the page empty)
      if (!this.hushSince) this.rail.wins.clear();
    }
    this.resumed = !!(this.rail && this.hadApp);
    this.#newGfx();
    this.pendingSid = sid;
    this.onState(this.attempt ? 'reconnecting' : 'connecting', { attempt: this.attempt, quiet: this.quiet || !!this.hushSince || undefined });
    this.worker?.terminate();
    const wk = this.worker = new Worker(new URL('./stream-worker.js', import.meta.url), { type: 'module' });
    let spoke = false;                                   // (whether it ever said anything: see onerror)
    wk.onmessage = ({ data: m }) => {
      if (wk !== this.worker) { m.op?.frame?.close?.(); for (const o of m.ops || []) o.frame?.close?.(); return; }   // (a video frame of a worker replaced: freed)
      spoke = true;
      this.#second(m.ms);
      if (m.t === 'rects') {                             // bitmaps of an update
        for (const r of m.rects) {
          // (a bitmap of no size draws nothing: ImageData of 0 threw)
          if (r.w && r.h && this.#may('work', WORK.rect) && this.#may('px', this.#area(r))) {
            this.sctx.putImageData(new ImageData(new Uint8ClampedArray(r.px.buffer), r.w, r.h), r.x, r.y, 0, 0, r.cw, r.ch);
            this.#dirty(r.x, r.y, r.cw, r.ch);
          }
        }
      }
      else if (m.t === 'ops') {                          // the orders of an update (see stream-worker.js)
        for (const c of m.cmds) {
          try { this.#order(c); } catch (e) { reportError(e); }   // (one that throws stops none of the others)
        }
      }
      else if (m.t === 'op') this.#order(m.cmd);
      else if (m.t === 'gfx') { if (m.ops) this.gfx.applyAll(m.ops); else this.gfx.apply(m.op); }
      else if (m.t === 'frame') this.#frame(m.type, m.d, m.ms, m.pal);
      else if (m.t === 'cap') {                          // a recording made into a video: its picture now, then the next frames
        Promise.resolve(this.onCapture?.(m.ms)).then(() => { if (wk === this.worker) wk.postMessage({ cmd: 'ack' }); }, () => this.stop());
      }
      else if (m.t === 'log') this.#log(m.msg);
      else if (m.t === 'diag') this.diag(m.d);
      else if (m.t === 'bytes') Object.assign(this.counts, { bytes: m.n, bytesAt: m.at });
      else if (m.t === 'pos') this.onReplayPos?.(m.ms, !!m.done);
      else if (m.t === 'transport') {                    // the stream came through the WebSocket service: the input goes back the same
        this.viaWs = !!m.ws;                             // way, with no answer to time, so its latency is not known (null: not 0 ms)
        if (this.viaWs) this.counts.rtt = null;
      }
      else if (m.t === 'caught') { if (this.inView) { this.#post([MSG.VISIBLE, 1]); this.refresh(); } }   // (all that waited unread there is read: see its HOLD)
      else if (m.t === 'laneOut') this.lane.out.shift()?.({ ok: m.ok, status: m.ok ? 200 : 503 });   // (as a request's answer)
      else if (m.t === 'end') {
        wk.terminate();
        this.worker = null;
        // (this connection's id and input token: the next one gives its place back on the gateway, see Sessions::register)
        if (this.sid && this.token && !this.guest) this.lost = { replaces: this.sid, rtoken: this.token };
        this.sid = this.token = null;
        // m.end: the gateway's refusal ('auth', 'csrf'...); m.stalled: nothing came for STALL_MS, since then (the network's cut)
        if (!this.ended) this.ended = { end: m.end || (this.stopped ? 'user' : 'network'), reason: m.reason, stalled: m.stalled };
        this.#finish();
      }
    };
    // a worker that could not start (its script not loaded: the network down just as a connection was tried again, or an
    // update half there) ends as a dropped connection, tried again as one: it never said anything, and the page stayed on
    // "Reconnecting" for good
    wk.onerror = (ev) => {
      if (wk !== this.worker || spoke) { if (spoke) this.#log(`worker: ${ev.message || 'error'}`); return; }   // (one running goes on)
      ev.preventDefault?.();
      wk.terminate();
      this.worker = null;
      this.sid = this.token = null;
      if (!this.ended) this.ended = { end: this.stopped ? 'user' : 'network' };
      this.#finish();
    };
    if (this.replay) {                                   // a recording: its frames at their pace, nothing sent
      wk.postMessage({ url: new URL('rdp.php?a=replay', location.href).href, headers: { 'Content-Type': 'application/json', 'X-CSRF': this.csrf },
        body: JSON.stringify({ sid: this.replay.sid }), timed: true, from: this.replay.from || 0, speed: this.replay.speed || 1, exp: !!this.replay.video });
      return;
    }
    if (this.guest) {                                    // a shared session: its stream from the owner's, through the link
      wk.postMessage({ url: new URL('rdp.php?a=watch', location.href).href, headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ link: this.guest.link }) });
      return;
    }
    this.#askedSize(this.multi && !one ? this.mons : [{ w, h }]);
    wk.postMessage({ soft: this.soft || undefined,
      url: new URL('rdp.php?a=stream', location.href).href,
      ws: this.ws ? new URL(this.ws, location.href).href.replace(/^http/, 'ws') : undefined,
      headers: { 'Content-Type': 'application/json', 'X-CSRF': this.csrf },
      body: JSON.stringify({ c: this.conn.id, sid, w, h, tz: new Date().getTimezoneOffset(), lang: document.documentElement?.lang, avc: this.avc, diag: this.#browserInfo(), ...this.extra, mons: this.multi && !one ? this.mons.map((m) => [m.vx, m.vy, m.w, m.h, m.primary ? 1 : 0]) : undefined,
        // RemoteApp: again, reconnected after the connection dropped; resume, the program was open in this page: either way
        // it is started only if its windows do not come back (no second one)
        again: this.rail && this.connectedOnce ? true : undefined, resume: this.resumed || undefined, ...this.lost,
        kept: this.mend ? { cert: this.mend.cert, name: this.mend.name, session: this.mend.session, left: Math.max(0, KEPT_MS - (Date.now() - this.mend.at)) } : undefined,
        logon: (this.lost && this.logon) || undefined,   // (this computer says when the user is in: the keys wait for it, see Client::$holdInput)
        scale: this.scaleNow > 100 ? this.scaleNow : undefined }),
    });
  }

  /**
   * The worker told the size of the desktop asked for (its monitors' bounding box, in the remote computer's pixels: with the
   * sharpest picture, the screen's), so that the graphics surfaces are measured against it, not only against what the
   * server declares (see GfxPipeline#room).
   */
  #askedSize(mons) {
    const [l, t, r, b] = layoutBox(mons), w = r - l, h = b - t;
    const k = this.scaleNow > 100 ? this.scaleNow / 100 : 1;
    this.worker?.postMessage({ cmd: 'size', area: Math.ceil(w * h * k * k) });
  }

  /** The graphics pipeline's surfaces and cache, new (a new connection, or the same stream connected again, turn times by now). */
  #newGfx(turn = 0) {
    const g = this.gfx = new GfxSurfaces({
      out: () => ({ ctx: this.sctx }),
      // RemoteApp's windows on surfaces of their own: where each one is on the desktop (shown, not minimized), their order
      place: (id) => {
        const w = this.rail?.wins.get(id), [ox, oy] = this.rail ? this.#railOffset() : [0, 0];
        return w && w.x !== undefined && w.show !== 0 && w.show !== 2 && !w.cloaked ? [ox + w.x, oy + w.y] : null;
      },
      zorder: () => this.rail?.order || [],
      dirty: (x, y, w, h) => this.#dirty(x, y, w, h),
      reset: (w, h) => this.#resize(w, h),
      ack: (frame, decoded) => {                 // only the latest acknowledgement is kept: it covers the earlier frames
        if (this.stopped || this.guest || g !== this.gfx) return;   // (a guest's page does not pace the server)
        const m = new Uint8Array(10);
        const dv = new DataView(m.buffer);
        m[0] = MSG.GFX_ACK;
        dv.setUint32(1, frame, true);
        dv.setUint32(5, decoded, true);
        m[9] = turn;                             // (its count starts anew each time: see Drdynvc::gfxAck)
        this.ack = m;
        this.#pump();
      },
      log: (msg) => this.#log(msg),
      note: (msg) => this.diag({ note: msg }),
      refresh: (layout) => { if (g === this.gfx) this.refresh(layout); },   // (a video decoder lost or behind: a whole picture asked for)
      lost: () => { if (g === this.gfx) this.#badDecoder(); },
      blind: (on) => { if (g === this.gfx) { this.blind = on && !!this.avc; this.#planRenew(); } },   // (H.264 without a decoder)
      mark: (at) => { if (g === this.gfx) this.worker?.postMessage({ cmd: 'mark', at }); },   // (all before it drawn: the worker reads on)
    });
  }

  /** What the camera and the folder had to send: to a connection that is no more (or its server's, made again). */
  #laneDrop() {
    Object.assign(this.lane, { cam: null, camQ: [], camKey: false });
    for (const m of this.lane.folder.splice(0)) m.gone();
  }

  /** What went with the connection that ended: let go of here (its recording, microphone, camera, open files). */
  #dropConnection() {
    clearTimeout(this.renewTimer);
    this.renewBy = null;
    this.blind = this.unfit = this.io = false;
    this.gwRecords = false;
    this.lane.rec = [];
    this.#recDrop();
    this.mic?.stop();                                    // a new connection opens it again if a program there records
    this.cam?.stop();                                    // ... or uses the camera
    this.folder?.reset();                                // its open files went with the connection (the folder stays chosen)
    this.#laneDrop();
  }

  /**
   * The hosting ends this connection's PHP process at renewBy.end (the time it let the last ones last: the gateway's renew_in):
   * connected again before then, quietly, at the first moment its user leaves keyboard and mouse alone from RENEW_FROM of
   * that time on, or RENEW_LAST before it whatever the user does (see the constants). Never while a recording is made in
   * this page, or the rest of one waits to go or is on its way, or guests watch: a new connection ends them, and the limit seen may be no
   * limit (the cut, if it comes, as without this). Before, they were ended at three quarters of the time, the owner only
   * away from the keyboard. The same for a decoder that failed and no picture since (blind, see MEND_WAIT), or in software too
   * (unfit), but no cut comes then: nor while the microphone or the camera is in use, something is printed or files go through
   * the shared folder (io: the gateway says so), nor before that moment, however long it takes: what its user does still goes
   * to the computer, though not seen; in the 0.2 to 0.3 s without a connection it is kept, and goes as soon as there is one.
   */
  #planRenew() {
    clearTimeout(this.renewTimer);
    const cut = this.renewBy, mend = this.blind || this.unfit, mendAt = Date.now() + (this.unfit || !this.disp ? 0 : MEND_WAIT), look = () => {
      if (this.stopped || !this.token) return;
      const now = Date.now();
      // (nor while files go through the clipboard or this computer's folder: before, a transfer was cut halfway)
      const busy = this.recorder || this.recEnds.size || this.viewers > 0 || this.clipboard?.busy || this.folder?.busy, idle = now - (this.inputAt || 0) >= RENEW_IDLE;
      if (!busy && idle && mend && now >= mendAt && !this.io && !this.mic?.live && !this.cam?.live) { this.#renew(true); return; }
      if (!busy && cut && (now >= cut.last || (now >= cut.from && idle))) { this.#renew(); return; }
      // looked at again: every second, sooner by the cut's last moment, while it has not come
      if (mend || (cut && (!busy || now < cut.end))) this.renewTimer = setTimeout(look, busy || !cut ? 1000 : Math.min(1000, Math.max(50, cut.last - now)));
    };
    if (mend || cut) this.renewTimer = setTimeout(look, Math.max(0, Math.min(mend ? mendAt : Infinity, cut ? cut.from : Infinity) - Date.now()));
  }

  /**
   * Connected again now, quietly, as after a cut (see HUSH_MS): a new connection, whose time with the hosting starts anew,
   * gives the old one's place back (its id and input token) and tells its process to end; the picture stays, the keys typed
   * meanwhile go once it takes input. mend: for a decoder that failed; what the mouse did too.
   */
  #renew(mend = false) {
    if (this.stopped || !this.token || this.guest || this.replay) return;
    this.lost = { replaces: this.sid, rtoken: this.token };
    this.#dropConnection();
    this.hushSince = Date.now();
    this.hushKeys = [];
    this.mend = mend ? { cert: this.cert, name: this.name, session: this.session, at: this.hushSince, down: new Set(), point: 0 } : null;
    if (mend) {                                          // (a finger is the mouse until the new connection has the multitouch: kept too)
      this.touchOn = false;
      this.contacts.clear();
    }
    this.hushTry = 0;
    this.cut = { why: mend ? `the H.264 decoder failed${this.avc ? '' : ', in software too'}` : 'renewed before the hosting\'s cut', at: this.hushSince };
    clearTimeout(this.hushTimer);
    this.hushTimer = setTimeout(() => this.#unhush(true), HUSH_MS);
    this.#run();                                         // (the old connection's worker ended there)
  }

  /**
   * The browser's H.264 decoder failed: the next one, at the key frame asked for, is as it was. Failing again within LOST_GAP
   * ms, in software, where the browser has it (it is the graphics card, nearly always); again, no H.264 in the next
   * connection, made once it cuts nothing (see #planRenew).
   */
  #badDecoder() {
    const now = Date.now(), again = now - this.lostAt < LOST_GAP;
    this.lostAt = now;
    if (again && !this.soft) {
      this.soft = true;
      this.worker?.postMessage({ cmd: 'soft' });
    } else if (again && this.avc) {
      this.avc = false;
      this.unfit = true;
      this.#planRenew();
    }
  }

  #finish() {
    this.#dropConnection();
    // the program closed: said so, and the next connection is a new one (the program is started again there)
    let e = this.appClosed ? { end: 'app_closed' } : this.appNotOpened ? { end: 'app_not_opened' } : this.ended || { end: 'network' };
    if (this.appClosed) this.connectedOnce = false;
    if (e.end === 'resize' && !this.stopped) { this.#run(); return; }
    if (this.rail) { clearTimeout(this.rail.later); clearTimeout(this.rail.giveUp); }
    // RemoteApp: the server ended the session before the program's window came (error info 0x0B: no program there, some 12 s
    // after it synced) while it was still opening, so a program that takes long was cut off: "Disconnected" came right
    // after the page offered to open it. Connected again quietly, the spinner kept: its windows come back, or it is asked for
    // again; until giveUpMs after it was first asked for, then said: it did not open.
    if (this.rail && !this.stopped && !this.rail.seen && this.railSince && e.errorInfo === 0xb) {
      if (Date.now() - this.railSince < this.rail.giveUpMs) {
        this.quiet = true;
        this.onRail?.(this.railWindows());
        this.again = setTimeout(() => !this.stopped && this.#run(), 300);
        return;
      }
      e = { end: 'app_not_opened' };
    }
    this.quiet = false;
    const fatal = this.stopped || (FATAL.has(e.end) && !(this.connectedOnce && RETRY_ON_RECONNECT.has(e.end)))
      || NO_RECONNECT_ERRORINFO.has(e.errorInfo);
    // cut off with no reason from the server after running a while: connected again at once and quietly, until HUSH_MS after
    // the cut (a stalled stream: since the last thing that came); a quiet try that did not get through (the hosting refused
    // it, the network still down) is made again, quietly too. One cut again at once, or a refusal, goes on as before
    // (attempt: the configured tries under way, said: no new quiet wait until connected again)
    const quiet = !fatal && this.connectedOnce && this.retries > 0
      && (this.hushSince || (!this.attempt && e.end === 'network' && !e.errorInfo && Date.now() - (this.connectedAt || 0) >= HUSH_AFTER_MS));
    if (quiet && !this.hushSince) {
      this.hushSince = Math.min(Date.now(), e.stalled || Infinity);
      if (!this.mend) this.hushKeys = [];                // (else what is kept from before stays, see KEPT_MS)
      this.hushTry = 0;
      this.cut = { why: e.stalled ? 'stalled' : navigator.onLine === false ? 'offline' : 'stream ended', at: this.hushSince };   // (diagnostic mode: said once back)
      clearTimeout(this.hushTimer);
      this.hushTimer = setTimeout(() => this.#unhush(true), Math.max(0, this.hushSince + HUSH_MS - Date.now()));
    }
    if (quiet && Date.now() - this.hushSince < HUSH_MS) {
      // (the browser offline: tried again when it is back, see the 'online' listener; at HUSH_MS, said as reconnecting)
      const wait = navigator.onLine === false ? this.hushSince + HUSH_MS - Date.now() : HUSH_TRY[Math.min(this.hushTry++, HUSH_TRY.length - 1)];
      this.again = setTimeout(() => !this.stopped && this.#run(), wait);
      return;
    }
    this.#unhush(false);
    if (!fatal && this.connectedOnce && this.attempt < this.retries) {   // waits 1, 2, 3, 5, 8, then 10 s (see below)
      this.attempt++;
      this.onState('reconnecting', { attempt: this.attempt, ...e });
      // after the first retry, up to half as long again at random: after the gateway restarts, every page tried again at
      // the same moments and most found it busy
      const wait = [1000, 2000, 3000, 5000, 8000][this.attempt - 1] ?? 10000;
      this.again = setTimeout(() => !this.stopped && this.#run(), this.attempt > 1 ? wait * (1 + Math.random() / 2) : wait);   // (see stop)
      return;
    }
    this.hushKeys = this.mend = null;
    this.onState('ended', e);
  }

  /**
   * The quiet reconnection is over: connected (the keys typed meanwhile already sent), or it ended without connecting (the
   * usual tries from here), or not back HUSH_MS after the cut ($say): "Reconnecting", the first of the configured tries (the
   * one under way, or one now), the next ones as always. The keys typed meanwhile are dropped: the user sees it was cut off;
   * for a decoder that failed, which cut nothing, what was typed and clicked until then stays, and nothing more (KEPT_MS).
   */
  #unhush(say) {
    clearTimeout(this.hushTimer);
    if (this.mend && !(say && this.token)) this.mend.shut = true;   // (with a token its desktop is on its way: nothing is said)
    if (!this.hushSince) return;
    this.hushSince = 0;
    if (!this.mend) this.hushKeys = null;
    if (!say || this.stopped || this.token) return;
    this.attempt = Math.max(1, this.attempt);
    this.onState('reconnecting', { attempt: this.attempt });
    if (!this.worker) {                                  // (waiting for its next quiet try, or for the network: made now)
      clearTimeout(this.again);
      this.again = setTimeout(() => !this.stopped && this.#run(), 0);
    }
  }

  /** A frame of the stream (ms: its time in a recording). */
  #frame(type, d, ms, pal) {
    switch (type) {
      case 1: this.#update(d[0], d.subarray(1), pal); break;
      case 2: this.#resize(d[0] | (d[1] << 8), d[2] | (d[3] << 8)); break;
      case 3: this.#status(JSON.parse(new TextDecoder().decode(d))); break;
      case 4: this.clipboard?.onMessage(d); break;
      case 5: this.disp = true; this.#checkSize(); break;
      case 7:                                            // (counted by the players, see maySound)
        if (d[0] === 70) this.soundFormats = d;          // (its formats: a recording made in this page later needs them)
        this.audio?.onMessage(d, ms);
        this.recorder?.onSound(d);
        break;
      case 13:
        this.micFormatMsg = d;
        this.mic?.onMessage(d);
        if (this.replay) this.audio?.micFormat?.(d);
        this.recorder?.micFormat(d);
        break;
      case 32: this.audio?.micData?.(d, ms); break;   // a recording: what the user's microphone sent (Recording::MIC)
      case 16: this.cam?.onMessage(d); break;
      case 17: this.folder?.onRequest(d); break;
      case 18: this.session = new DataView(d.buffer, d.byteOffset).getUint32(0, true); break;   // (Windows' number for it)
      case 14:                                           // connected again for a guest: everything is drawn anew
        this.#newGfx(d[0]);
        Object.assign(this, { bcache: new Map(), gcache: new Map(), ack: null });
        this.cam?.stop();                                // (the camera and its pictures of before: asked for again if still used)
        this.folder?.reset();                            // (the folder announced again by the gateway: its files opened anew)
        this.#laneDrop();                                // (answers to the connection before: no longer waited for)
        break;
      case 15: this.#ownerPointer(d[0] | (d[1] << 8), d[2] | (d[3] << 8)); break;
      case 8: this.onPrint?.(JSON.parse(new TextDecoder().decode(d))); break;
      case 12: {                                         // RemoteApp: a window cloaked or shown again
        const m = JSON.parse(new TextDecoder().decode(d)), w = this.rail?.wins.get(m.cloak);
        if (w) this.#railOrder({ op: 'window', id: m.cloak, cloaked: !!m.on });
        break;
      }
    }
  }

  #status(s) {
    if (s.token) {
      this.token = s.token;
      this.session = undefined;                          // (of the connection before, which #renew took note of)
      this.up = false;                                   // (its input goes from now on; its desktop, once connected)
      this.sid = this.pendingSid;
      // (the service takes the input with it, and the worker asks with it for no more drawing, see its HOLD)
      this.worker?.postMessage({ cmd: 'token', token: s.token, url: new URL(`rdp.php?a=send&sid=${this.sid}`, location.href).href });
      this.lost = null;                                  // (its place was given back: not asked for again)
    }
    // what the computer connected to gets of the connection: all (none said), or what the user ticked for it (rdp_unsigned)
    if (s.token || s.sharing) this.onSharing?.(s.sharing ?? null);
    if (s.token) {
      this.clipboard?.connected();                       // (before the keys kept: a Ctrl+V among them sends its text again)
      if (!this.mend) this.#sendKept();                  // typed while cut off: first, in order
      this.#pump();
      this.#lanePump();
      if (this.pendingLayout) { this.pendingLayout = false; this.#sizeSoon(); }   // a window opened, closed or resized while connecting
    }
    if (s.logon) this.logon ||= this.typed ? true : 'alone';   // (nothing pressed before: the password was enough, see Client::holdFor)
    if (s.trace) { this.diagLeft = DIAG_MAX; this.worker?.postMessage({ cmd: 'diag' }); }
    if (s.waking) this.onState('waking', s);           // Wake-on-LAN: the computer did not answer and is being turned on
    if (s.watch && this.guest) {                       // a guest: watching (with control, its input goes with the link's secret)
      this.guest.mode = s.watch;
      this.sid = s.sid;
      this.token = s.watch === 'control' ? this.guest.link.split('.')[1] : null;
      this.connectedOnce = true;
      this.onState('connected', s);
    }
    if ('gateway_message' in s && !this.replay && !this.guest) {   // the Remote Desktop Gateway's message: one to accept
      const consent = !!s.consent;                     // before connecting (its answer sent), or one to read
      Promise.resolve(this.onGatewayMessage?.(String(s.gateway_message), consent)).then((ok) => consent && this.#post([MSG.GW_CONSENT, ok === true ? 1 : 0]));
    }
    if ('io' in s) this.io = s.io;                       // (something printed, or files through the shared folder: see #planRenew)
    if ('viewers' in s) { this.viewers = s.viewers; this.onViewers?.(s.viewers); }   // the owner: how many guests watch (see #planRenew)
    if (s.local_folder === 'refused') this.folder?.refused();   // no shared folder in this session (or the gateway's policy)
    // recorded (by the connection, an administrator, or its user): said; who started it ('policy', 'admin', 'owner'); a
    // recording started in the session that could not be written
    if ('recording' in s && !this.replay) {
      this.recBy = s.record_by || null;
      // one started in the session: made in this page, the gateway's number for it in record_video; stopped, it is kept until
      // the rest is sent, also while the next one is made (before, that one took its place, and the rest was lost)
      const next = !!s.recording && !!s.record_video && !this.guest && this.recorder?.gen !== s.record_video;
      const was = next || !s.recording ? this.recorder : null;
      if (was) {
        this.recorder = null;
        if (!was.sentLast || this.#recWaits(was.gen)) this.recEnds.set(was.gen, was);
      }
      // (the end of one stopped for the upload, sent whole: said then, see #sendRec)
      this.onRecording?.(!!s.recording, this.recBy, s.record_error === 'record_page' && was?.full ? null : s.record_error || null, !s.recording && this.recEnds.size > 0);
      was?.stop();
      if (next) {
        this.recorder = new PageRecorder({ session: this, gen: s.record_video, send: (m) => this.#sendRec(m), sound: !!(this.audio || this.mic) });
        this.recorder.start();
      }
      this.gwRecords = gatewayRecords(s, this.gwRecords) && !this.guest;
    }
    if ('touch' in s) {                                // multitouch ready (or suspended, or gone): the fingers go as touch
      this.touchOn = !!s.touch && navigator.maxTouchPoints > 0 && !this.replay && !(this.guest && this.guest.mode !== 'control');
      if (!this.touchOn) this.contacts.clear();
    }
    if (s.connected) {
      if (s.scale) this.scaleNow = this.scaleGiven = s.scale;   // (the sharpest picture: what the gateway gave, its sizes from now on)
      this.attempt = 0;
      this.connectedOnce = this.up = true;
      [this.cert, this.name] = [s.cert, s.name];
      if (this.mend) {                                   // (kept until there is a desktop; late, only what lets go)
        if (Date.now() - this.mend.at > KEPT_MS) this.hushKeys = this.hushKeys.filter((k) => k.text === undefined && frees(k));
        this.mend = null;
        this.#sendKept();
        this.hushKeys = null;
        while (this.events.length || this.move) this.#packEvents();
        this.#post([MSG.KEPT]);
      }
      this.connectedAt = Date.now();
      this.#unhush(false);
      // a stream that stops coming (the network gone without a word: the browser keeps waiting) is taken as cut off after
      // STALL_MS without anything, once the gateway's keep-alives are seen to come in time (a proxy holding them back is no cut)
      if (!this.guest && !this.replay) this.worker?.postMessage({ cmd: 'watch', ms: STALL_MS });
      if (this.cut) this.diag({ note: `cut off (${this.cut.why}): connected again in ${Date.now() - this.cut.at} ms` });
      this.cut = null;
      if (s.renew_in > 0 && !this.guest && !this.replay) {   // (before the hosting's cut)
        const now = Date.now(), ms = s.renew_in * 1000, from = now + ms * RENEW_FROM;
        this.renewBy = { from, last: Math.max(from, now + ms - RENEW_LAST), end: now + ms };
        this.#planRenew();
      }
      this.onState('connected', s);
      this.inView = this.#seen();                        // (kept: connected while hidden, coming back said it; it was not)
      this.#post([MSG.VISIBLE, this.inView ? 1 : 0]);
      if (this.folder?.shared) this.shareFolder(this.folder.name, this.folder.readonly);   // connected again: shared again
    }
    if (s.errorInfo) this.lastErrorInfo = s.errorInfo;
    if (s.end) this.ended = { ...s, errorInfo: s.errorInfo || this.lastErrorInfo || 0 };
  }

  // ------------------------------------------------------------ graphics

  #resize(w, h) {
    if (!w || !h || !desktopFits(w, h)) return;
    // (150 a second, as whatever draws a whole desktop; past that, the last one once the second is over. Before, any number)
    this.#desk(w, h);
    this.lateSize = this.#may('px', w * h) ? null : [w, h];
    if (this.lateSize) return;
    // the desktop's size, said by the server: the window's own size compared with it from now on (see #checkSize)
    if (!this.sized) {
      this.sized = true;
      if (this.pendingLayout && this.sid) { this.pendingLayout = false; this.#sizeSoon(); }
    }
    const n = this.nextMons, box = this.multi && n && layoutBox(n);   // several monitors resized: the new layout, as the server took it
    if (box && box[2] - box[0] === w && box[3] - box[1] === h) {
      this.nextMons = null;
      this.#setLayout(n);
      return;
    }
    if (this.surface.width !== w || this.surface.height !== h) this.#newSurface(w, h);
    if (this.rail) {
      if (!this.multi) {                                 // (several screens: each window's canvas is its monitor, see #setLayout)
        this.canvas.width = w;
        this.canvas.height = h;
      }
      this.#railAgain();
    }
    this.fit();
  }

  /**
   * Several screens: screens = [{vx, vy, w, h, primary, sc}] of this computer (primary at 0,0); main = the one this window is
   * on. The remote desktop has a monitor only for the screens whose window is open (this one, and each opened with addView):
   * applications cannot end up on a screen nobody sees. Opening or closing a window adds or removes its monitor (Display
   * Control, or a reconnection without it). Before, every screen was a remote monitor from the start, its window open or not.
   * mons: the remote monitors, [{i (screen), vx, vy, w, h, primary, x, y (on the surface)}].
   */
  setMonitors(screens, main) {
    this.screens = screens;
    this.multi = true;
    this.surface = document.createElement('canvas');
    this.sctx = this.surface.getContext('2d', { alpha: false });
    Object.assign(this.views[0], { mon: main, ctx: this.ctx });
    this.#setLayout(this.#wanted());
  }

  /** Shows screen mon's monitor in another window's canvas (multi-monitor): that monitor is added to the remote desktop. */
  addView(canvas, keyboard, mon) {
    // RemoteApp: transparent, only the program's windows on it (over that window's page)
    const v = { canvas, keyboard, x: null, y: null, mon, ctx: canvas.getContext('2d', { alpha: !!this.rail }) };
    const m = this.mons.find((x) => x.i === mon) || this.screens[mon];
    canvas.width = m.w;                                  // black until the server takes its monitor
    canvas.height = m.h;
    if (m.x !== undefined) {
      Object.assign(v, { x: m.x, y: m.y });
      if (!this.rail) v.ctx.drawImage(this.surface, m.x, m.y, m.w, m.h, 0, 0, m.w, m.h);
    }
    const win = canvas.ownerDocument.defaultView;
    v.fit = () => contain(canvas, win.innerWidth, win.innerHeight);
    v.fit();                                             // as the main window: whole and in proportion, also before full screen
    win.addEventListener('resize', () => { v.fit(); this.#sizeSoon(); });   // and its monitor, the size of the window
    if (canvas.ownerDocument !== document) {
      canvas.ownerDocument.addEventListener?.('visibilitychange', () => this.#visibility());
      this.#bindBack(win);
    }
    this.views.push(v);
    this.#bindPointer(canvas, v);
    this.#bindKeyboard(keyboard);
    if (this.rail) this.#railPaint();
    this.#viewsChanged();
  }

  /** A window of another screen closed: its monitor leaves the remote desktop (Windows brings its windows to the others). */
  removeView(canvas) {
    this.views = this.views.filter((v) => v.canvas !== canvas);
    this.#viewsChanged();
    this.#visibility();
  }

  /**
   * Tells the server whether any window of the session is seen (it stops drawing while none is): only this window's
   * visibility was sent, so hiding it froze the other screens' windows still in view. Said only when it changes.
   */
  #visibility() {
    // what waits for a frame of a window just hidden: asked again from one in view (the first to come draws it)
    if (this.dirtyBox) this.#onFrame(() => this.#copyDirty());
    if (this.rail?.soon) this.#onFrame(() => this.#railSoon());
    const seen = this.#seen();
    if (seen === this.inView) return;
    this.inView = seen;
    this.#post([MSG.VISIBLE, seen ? 1 : 0]);
    if (seen) this.refresh();
  }

  /**
   * The page is about to be held by a window of the browser's (its print dialog), or is back: the server does not draw
   * meanwhile, as while no window of the session is seen. Before, all it drew waited in this page. Not while the gateway
   * records the session: its recording would show a still picture.
   */
  setHeld(on) {
    this.held = on && !this.gwRecords;
    this.#visibility();
  }

  /** Whether any window of the session is seen (this page's, or another screen's). */
  #seen() {
    return !this.held && [document, ...this.views.map((v) => v.canvas.ownerDocument || document)].some((d) => !d.hidden);
  }

  #viewsChanged() {
    if (!this.multi) return;
    if (this.sid) this.#checkSize();                     // connected: the server is asked at once
    else if (this.worker) this.pendingLayout = true;     // connecting (the request went with the monitors as they were): once it is
    else this.#setLayout(this.#wanted());                // not started: the connection takes them
  }

  /**
   * The remote monitors wanted now: one per screen whose window is open, where the screens are (the primary one at 0,0, or
   * this window's when the primary is not shown), the size of the screen, or of its window with dynamic resize (side by
   * side or one above the other, see arrange).
   */
  #wanted() {
    const ids = [...new Set(this.views.map((v) => v.mon))].filter((i) => this.screens[i]).sort((a, b) => a - b);
    // RemoteApp: this window's screen is the primary monitor, so that the program opens here, where its taskbar is (and its
    // work area starts at 0,0)
    const pri = (this.rail ? undefined : ids.find((i) => this.screens[i].primary)) ?? this.views[0].mon, base = this.screens[pri];
    const list = ids.map((i) => { const sc = this.screens[i]; return { i, vx: sc.vx - base.vx, vy: sc.vy - base.vy, w: sc.w, h: sc.h, primary: i === pri }; });
    if (this.conn.resize !== 'dynamic') return list;
    const room = ids.map((i) => this.#room(i));
    if (room.some((r) => !r)) return list;
    return list.length === 1 ? [{ ...list[0], ...room[0] }] : arrange(list, room) || list;
  }

  /** Counts painted frames and, with several monitors, copies changed areas from the surface to the windows on the next frame. */
  #dirty(x, y, w, h) {
    if (!this.painted) { this.painted = true; requestAnimationFrame(() => { this.painted = false; this.counts.frames++; }); }
    if (!this.multi && !this.rail) return;
    const first = !this.dirtyBox;
    grow(this.dirtyBox ??= noBox(), x, y, x + w, y + h);
    if (first) this.#onFrame(() => this.#copyDirty());
  }

  /** The changed area, from the surface to each window it is in (once: it may have been asked from two windows). */
  #copyDirty() {
    if (!this.dirtyBox) return;
    const [x, y, right, bottom] = this.dirtyBox, r = { x, y, w: right - x, h: bottom - y };
    this.dirtyBox = null;
    if (this.rail) { this.#railCopy(r); return; }
    for (const v of this.views) {
      if (v.x === null) continue;                        // its monitor is not there yet
      const ix = Math.max(r.x, v.x), iy = Math.max(r.y, v.y);
      const iw = Math.min(r.x + r.w, v.x + v.canvas.width) - ix, ih = Math.min(r.y + r.h, v.y + v.canvas.height) - iy;
      if (iw > 0 && ih > 0) v.ctx.drawImage(this.surface, ix, iy, iw, ih, ix - v.x, iy - v.y, iw, ih);
    }
  }

  /**
   * f on the next frame of a window of the session in view: this page's, else another screen's. A hidden page (minimized,
   * covered, another tab) gets no frames, and the other screens' windows, still in view, stopped changing with it.
   */
  #onFrame(f) {
    const v = document.hidden && this.views.find((x) => x.canvas.ownerDocument && !x.canvas.ownerDocument.hidden);
    if (v) v.canvas.ownerDocument.defaultView.requestAnimationFrame(f);
    else requestAnimationFrame(f);
  }

  /**
   * The remote desktop area under a rectangle of the page (client coordinates, any two corners) drawn over the canvas c of a
   * view: [x, y, w, h] in desktop pixels, cut to that canvas (not its letterbox margins).
   */
  areaOf(c, x0, y0, x1, y1) {
    const v = this.views.find((x) => x.canvas === c) || this.views[0], r = c.getBoundingClientRect();
    const px = (x) => Math.max(0, Math.min(c.width, Math.round(((x - r.left) * c.width) / r.width)));
    const py = (y) => Math.max(0, Math.min(c.height, Math.round(((y - r.top) * c.height) / r.height)));
    const [l, t, rt, b] = [px(Math.min(x0, x1)), py(Math.min(y0, y1)), px(Math.max(x0, x1)), py(Math.max(y0, y1))];
    return [v.x + l, v.y + t, rt - l, b - t];
  }

  /**
   * An area of the remote desktop [x, y, w, h] drawn on a canvas (out, its context; to: where) as its user sees it: for the
   * page, a capture (before, a RemoteApp's had this window's screen alone, of several) and a recording made in it. RemoteApp's,
   * only its windows, where they are now: not what the desktop behind them kept (windows closed, or moved from there).
   */
  drawSeen(out, [x, y, w, h], to) {
    if (this.rail) {
      const kx = to[2] / w, ky = to[3] / h;
      out.save();
      out.beginPath();
      for (const [l, t, rw, rh] of this.#railRects()) {
        if (l < x + w && t < y + h && l + rw > x && t + rh > y) out.rect(to[0] + (l - x) * kx, to[1] + (t - y) * ky, rw * kx, rh * ky);
      }
      out.clip();                                        // (one drawing however many they are: each on its own, a hostile server's 32,768 whole desktops)
    }
    out.drawImage(this.surface, x, y, w, h, ...to);
    if (this.rail) out.restore();
  }

  /** A PNG of the remote desktop (with several monitors, all of them) or of its area [x, y, w, h]: its pixels only, no page around. */
  capture(area = null) {
    const [x, y, w, h] = area || [0, 0, this.surface.width, this.surface.height];
    const c = newCanvas(w, h);
    this.drawSeen(c.getContext('2d'), [x, y, w, h], [0, 0, w, h]);
    return pngOf(c);
  }

  /** Scales the canvas (with several monitors, this window's one) to the container, letterboxed, 1:1 when sizes match. */
  fit() {
    const r = this.container.getBoundingClientRect();
    contain(this.canvas, r.width, r.height);
  }

  /** Executes a drawing order (fill, copy, invert, cached bitmap, text), clipped to its bounds; 'cache' and 'glyph' store. */
  /**
   * Copies an area of the remote desktop to another place of it (ScrBlt: every line a console scrolls) through a scratch
   * canvas: a canvas drawn onto itself is copied whole first (6.7 ms for 64 x 16 pixels of 1920 x 1080; 12 µs this way).
   * Cleared first, so what lies outside the desktop draws nothing, as with a direct copy.
   */
  #selfCopy(sx, sy, w, h, x, y) {
    // (the desktop's size at most: one ScrBlt of 32767 x 8192 made a 1 GB canvas kept for the session, or one past the
    // browser's limit, and then no scroll drew)
    w = Math.min(w, this.surface.width);
    h = Math.min(h, this.surface.height);
    if (!(w > 0 && h > 0)) return;
    let t = this.copyTmp;
    if (!t || t.width < w || t.height < h) {
      t = this.copyTmp = newCanvas(Math.max(w, t?.width || 0), Math.max(h, t?.height || 0));
    }
    const tc = t.getContext('2d');
    tc.clearRect(0, 0, w, h);
    tc.drawImage(this.surface, sx, sy, w, h, 0, 0, w, h);
    this.sctx.drawImage(t, 0, 0, w, h, x, y, w, h);
  }

  #order(o) {
    // a glyph made into its path within a budget (#glyph), a cached bitmap kept as it came (#bitmap). Before, a path and a
    // canvas made at once, unbudgeted: one cell defined again and again with a 2 KB glyph made 65 million rectangles of paths
    // an update, 65,535 bitmaps as many canvases, none of them ever drawn
    if (o.op === 'cache') { const key = o.id * 65536 + o.idx; if (o.w && o.h) this.bcache.set(key, o); else this.bcache.delete(key); return; }
    if (o.op === 'glyph') { this.#glyph(o); return; }
    if (!this.#may('work', WORK[o.op] ?? WORK.fill)) return;
    if (o.op === 'window' || o.op === 'desktop') { this.#railOrder(o); return; }
    if (o.op === 'text') { if (this.#textOk(o)) drawText(this.sctx, o, this.gcache); this.#dirty(o.x, o.y, o.w, o.h); return; }
    if (!this.#may('px', this.#area(o))) return;
    const c = this.sctx;
    if (o.clip) { c.save(); c.beginPath(); c.rect(o.clip.l, o.clip.t, o.clip.r - o.clip.l + 1, o.clip.b - o.clip.t + 1); c.clip(); }
    // (restored also when a drawing throws: before, its clip stayed on the desktop for good, and only that rectangle drew)
    try {
    if (o.op === 'copy') this.#selfCopy(o.sx, o.sy, o.w, o.h, o.x, o.y);
    else if (o.op === 'mem') {
      const b = this.#bitmap(o.id * 65536 + o.idx, o.rop === 0xcc);
      if (b && o.rop === 0xcc) drawBitmap(c, o, b);
      else if (b && this.#may('rop', this.#area(o))) drawRop(c, o, b);    // SRCAND, SRCPAINT, SRCINVERT...: pixel by pixel
    }
    else if (o.op === 'pattern') { if (o.rop === 0xf0) drawPattern(c, o); else if (this.#may('rop', this.#area(o))) drawRop(c, o); }
    else if (o.op === 'fill') {
      c.fillStyle = cssColor(o.color);
      c.fillRect(o.x, o.y, o.w, o.h);
    } else {
      c.save();
      c.globalCompositeOperation = 'difference';
      c.fillStyle = '#fff';
      c.fillRect(o.x, o.y, o.w, o.h);
      c.restore();
    }
    } finally {
      if (o.clip) c.restore();
    }
    this.#dirty(o.x, o.y, o.w, o.h);
  }

  #update(code, d, pal) {
    switch (code) {
      case 5: this.#cursor({ css: 'none' }); break;
      case 6: this.#cursor({ css: 'default' }); break;
      case 9: case 11: case 12: {
        if (!this.#may('work', WORK.pointer)) break;
        const p = pointerDecode(d, code, pal);           // (of 256 or 16 colours: with the palette of then)
        const c = newCanvas(p.w, p.h);
        if (p.w && p.h) c.getContext('2d').putImageData(new ImageData(new Uint8ClampedArray(p.rgba.buffer), p.w, p.h), 0, 0);
        const url = p.w && p.h ? c.toDataURL() : null;
        const css = url ? `url(${url}) ${Math.min(p.x, p.w - 1)} ${Math.min(p.y, p.h - 1)}, default` : 'none';
        const ptr = { css, text: isTextCursor(p), url, hx: p.x, hy: p.y, img: url ? c : null };   // (img: drawn into a recording's video)
        this.pointers.set(p.index, ptr);
        this.#cursor(ptr);
        break;
      }
      case 10: this.#cursor(this.pointers.get(d[0] | (d[1] << 8)) || { css: 'default' }); break;
    }
  }

  /** Shows the remote pointer; the text cursor right after a tap opens the phone keyboard (Windows shows it over text boxes). */
  #cursor(ptr) {
    this.ptr = ptr;
    for (const v of this.views) v.canvas.style.cursor = this.guest?.mode === 'view' ? 'default' : ptr.css;   // (a guest that only watches: its own)
    if (this.mark) this.#ownerPointer(...this.pointerAt);
    this.textCursor = !!ptr.text;
    if (this.textCursor && performance.now() - this.tap.at < 1000) { this.tap.at = 0; this.showKeyboard(this.tap.keyboard); }
    if (this.pad) this.#padDraw();
  }

  /**
   * Touchpad (on) or touch (off, as it comes): with it, the fingers move a pointer drawn over the picture, as a laptop's
   * touchpad, instead of clicking where they touch. One finger moves it (further the quicker it goes); a tap clicks where it
   * is (two, a double click; a tap and then a finger that moves, a drag); a long press or a tap of two fingers, the right
   * button; two fingers scroll where it is, or pinch to zoom (the picture then follows it). Multitouch to Windows gives way
   * to it while on. On one screen (phones and tablets).
   */
  setTouchpad(on) {
    this.touchpad = !!on;
    if (on && !this.pad) {
      const el = this.container.appendChild(Object.assign(document.createElement('div'), { className: 'owner-pointer pad-pointer' }));
      el.setAttribute('aria-hidden', 'true');
      this.pad = { el, at: this.mouseAt ? [...this.mouseAt] : [this.surface.width >> 1, this.surface.height >> 1] };
    }
    if (!on && this.padG?.drag) this.#padButton(0x1000);   // (a drag under way ends)
    this.padG = null;
    if (this.pad) this.#padDraw();
  }

  /** The touchpad's pointer drawn where it is on the remote desktop, with the remote pointer's shape (as a guest's mark). */
  #padDraw() {
    const p = this.pad;
    p.el.classList.toggle('hidden', !this.touchpad);
    if (!this.touchpad) return;
    // where the remote pointer is until a finger moves it (the desktop's middle before its size is known, then again)
    if (!p.used) p.at = this.mouseAt ? [...this.mouseAt] : [this.surface.width >> 1, this.surface.height >> 1];
    const c = this.canvas.getBoundingClientRect(), b = this.container.getBoundingClientRect(), k = c.width / this.canvas.width || 1;
    const ptr = this.ptr, url = ptr?.url;
    p.el.classList.toggle('picture', !!url);
    p.el.style.backgroundImage = url ? `url(${url})` : '';
    p.el.style.transform = `translate(${Math.round(c.left - b.left + p.at[0] * k - (url ? ptr.hx : 0))}px, ${Math.round(c.top - b.top + p.at[1] * k - (url ? ptr.hy : 0))}px)`;
  }

  /** A button of the touchpad's pointer, where it is (flags: MS-RDPBCGR's pointer flags). */
  #padButton(flags) {
    this.#input(ev.mouse(flags, this.pad.at[0], this.pad.at[1]));
  }

  /** A click of a button (0x1000 left, 0x2000 right) where the touchpad's pointer is. */
  #padClick(button) {
    this.#padButton(0x0800);
    this.#padButton(button | 0x8000);
    this.#padButton(button);
  }

  /**
   * The touchpad's pointer moved by a finger's (dx, dy) CSS pixels in dt ms: as far as the picture shows it, further the
   * quicker the finger goes (up to 3 times), kept on the desktop; zoomed in, the picture follows it.
   */
  #padMove(dx, dy, dt) {
    const p = this.pad, c = this.canvas, r = c.getBoundingClientRect();
    const k = (c.width / (r.width || 1)) * Math.min(3, 1 + 0.8 * Math.hypot(dx, dy) / Math.max(1, dt));
    p.used = true;
    p.at = [Math.max(0, Math.min(this.surface.width - 1, Math.round(p.at[0] + dx * k))), Math.max(0, Math.min(this.surface.height - 1, Math.round(p.at[1] + dy * k)))];
    this.mouseAt = p.at;
    this.#input(ev.mouse(0x0800, p.at[0], p.at[1]), true);
    if (this.zoom.z > 1) {                               // zoomed in: the picture moves so that the pointer stays in sight
      const b = this.container.getBoundingClientRect(), z = r.width / c.width, m = 40;
      const x = r.left + p.at[0] * z, y = r.top + p.at[1] * z;
      this.pan(x < b.left + m ? b.left + m - x : x > b.right - m ? b.right - m - x : 0, y < b.top + m ? b.top + m - y : y > b.bottom - m ? b.bottom - m - y : 0);
    }
    this.#padDraw();
  }

  /** A finger on the picture with the touchpad on: down, move, up or cancel (taken by the system: never a click). */
  #padTouch(e, kind) {
    this.inputSeen = true;                               // in use: the web session is kept alive
    this.inputAt = Date.now();                           // (in use: see #planRenew)
    const g = this.padG ??= { pts: new Map(), one: null, two: null, lastTap: -Infinity, drag: false, timer: 0 };
    const now = performance.now();
    if (kind === 'down') {
      g.pts.set(e.pointerId, e);
      clearTimeout(g.timer);
      if (g.pts.size === 1) {
        // a finger down right after a tap: if it moves, it drags (the left button held, as a touchpad's tap and drag)
        g.one = { id: e.pointerId, sx: e.clientX, sy: e.clientY, x: e.clientX, y: e.clientY, t: now, at: now, moved: false, right: false, armed: now - g.lastTap < 300 };
        g.timer = setTimeout(() => {                     // a long press: the right button
          if (g.one && !g.one.moved && g.pts.size === 1) { g.one.right = true; this.#padClick(0x2000); }
        }, 600);
      } else if (g.pts.size === 2) {
        if (g.drag) { g.drag = false; this.#padButton(0x1000); }
        g.one = null;
        const [a, b] = [...g.pts.values()], mx = (a.clientX + b.clientX) / 2, my = (a.clientY + b.clientY) / 2;
        g.two = { pts: g.pts, d0: Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY), z0: this.zoom.z, pinch: false, mx, my, x0: mx, y0: my, t: now, moved: false };
      }
      return;
    }
    if (kind === 'move') {
      if (!g.pts.has(e.pointerId)) return;
      g.pts.set(e.pointerId, e);
      if (g.pts.size >= 2) {
        if (g.pts.size === 2 && g.two) {
          this.#twoFingers(g.two, e);                    // (scrolls where the pointer is: see #wheel)
          if (g.two.pinch || Math.hypot(g.two.mx - g.two.x0, g.two.my - g.two.y0) > 10) g.two.moved = true;
        }
        return;
      }
      const o = g.one;
      if (!o || o.id !== e.pointerId || o.right) return;
      if (!o.moved) {
        if (Math.hypot(e.clientX - o.sx, e.clientY - o.sy) < 8) return;   // (a tap's finger moves a little)
        o.moved = true;
        clearTimeout(g.timer);
        if (o.armed) { g.drag = true; this.#padButton(0x1000 | 0x8000); }
      }
      const co = e.getCoalescedEvents?.(), last = co?.length ? co[co.length - 1] : e;
      this.#padMove(last.clientX - o.x, last.clientY - o.y, now - o.at);
      Object.assign(o, { x: last.clientX, y: last.clientY, at: now });
      return;
    }
    g.pts.delete(e.pointerId);                           // up or cancel
    if (g.two) {
      if (g.pts.size === 0) {
        if (kind === 'up' && !g.two.moved && now - g.two.t < 300) this.#padClick(0x2000);   // a tap of two fingers: the right button
        g.two = null;
      }
      return;
    }
    const o = g.one;
    if (!o || o.id !== e.pointerId) return;
    clearTimeout(g.timer);
    g.one = null;
    if (g.drag) { g.drag = false; this.#padButton(0x1000); return; }
    if (kind === 'up' && !o.moved && !o.right && now - o.t < 300) {   // a tap: a click where the pointer is
      this.#padClick(0x1000);
      g.lastTap = now;
      const k = this.views[0].keyboard;                  // on a text box (the remote text cursor): the phone's keyboard
      if (this.textCursor) this.showKeyboard(k);
      else Object.assign(this.tap, { at: performance.now(), keyboard: k });
    }
  }

  /** A recording being played: pause, play, or speed (v: 1, 2, 4, 8). */
  replayCmd(cmd, v) { this.worker?.postMessage({ cmd, v }); }

  /** A guest: where the owner's mouse is on the remote desktop, shown with the remote pointer's picture. */
  #ownerPointer(x, y) {
    this.pointerAt = [x, y];
    const m = this.mark ??= this.container.appendChild(Object.assign(document.createElement('div'), { className: 'owner-pointer' }));
    const c = this.canvas.getBoundingClientRect(), b = this.container.getBoundingClientRect(), k = c.width / this.canvas.width || 1;
    const p = this.ptr, hidden = p?.css === 'none';
    m.classList.toggle('hidden', hidden);
    m.classList.toggle('picture', !!p?.url);
    m.style.backgroundImage = p?.url ? `url(${p.url})` : '';
    m.style.transform = `translate(${Math.round(c.left - b.left + x * k - (p?.url ? p.hx : 0))}px, ${Math.round(c.top - b.top + y * k - (p?.url ? p.hy : 0))}px)`;
  }

  /** Opens the on-screen keyboard of phones and tablets (needs a tap or click just before). */
  showKeyboard(k = this.keyboard) {
    k.style.cssText = 'top:auto;bottom:0;width:100%;height:2em';
    this.refocusing = true;                              // not a real blur: keys and panel modifiers stay
    k.blur();                                            // focus() again so the browser shows the keyboard
    k.focus();
    this.refocusing = false;
    this.softKeyboard = true;
    this.kbBase = globalThis.visualViewport?.height ?? 0;   // the view's height before the keyboard
    this.kbShrunk = false;
    setTimeout(() => { k.style.cssText = ''; }, 500);
  }

  // ------------------------------------------------------------ diagnostic mode

  /** What the gateway cannot know about the browser (written to the trace only in diagnostic mode). */
  #browserInfo() {
    return { dpr: devicePixelRatio, screen: `${screen.width}x${screen.height}`, lang: navigator.language, cores: navigator.hardwareConcurrency,
      webcodecs: 'VideoDecoder' in self, h264: !!this.avc, touch: navigator.maxTouchPoints, windowManagement: 'getScreenDetails' in window };
  }

  /** A note for the trace (decoder errors, statistics); only sent while the gateway records one, and at most DIAG_MAX. */
  diag(d) {
    if (!this.diagLeft) return;
    this.diagLeft--;
    const json = new TextEncoder().encode(JSON.stringify(d).slice(0, 3900));
    const m = new Uint8Array(json.length + 1);
    m[0] = MSG.DIAG;
    m.set(json, 1);
    this.#post(m);
  }

  /**
   * A new second of #may once the last one is over, for the message about to be drawn. A recording's by its own time (ms: the
   * message's): played faster than it was recorded, or made into a video, what was drawn live is all drawn.
   */
  #second(ms) {
    const b = this.spent, at = this.replay ? ms : performance.now();
    if (at === undefined || (at >= b.at && at - b.at < 1000)) return;   // (before: played again from an earlier point)
    Object.assign(b, { at, over: false, px: 0, rop: 0, bits: 0, runs: 0, work: 0, sound: 0, taped: 0, logs: 0, most: { ...MOST, px: 0, rop: 0 } });
    this.#desk();
    if (this.lateSize) this.#resize(...this.lateSize);
  }

  /**
   * This second's budget by the desktop as it is now, or as it is to be: a larger one raises it, and what was done stays done
   * (a server that changes its size all the time gets no new one). Before, the second in which the size came went by the
   * canvas it found (300 x 150): a fifth of the first picture of a 4K RemoteApp was left out.
   */
  #desk(w = this.surface.width, h = this.surface.height) {
    const b = Object.assign(this.spent, { w: this.surface.width, h: this.surface.height });
    for (const k of ['px', 'rop']) b.most[k] = Math.max(b.most[k], MOST[k] * w * h);
  }

  /**
   * Whether n more of a kind (see MOST) may be done in this second: the one budget of all that the server's data makes this
   * page do. A server repeating one order with one byte (65,535 an update) froze it; Windows' own take a small part of each.
   * Past it, left out until a second later (counted from then, so that the page has that second for its user), said once,
   * and the whole picture asked for again: what was left out is missing until it comes.
   */
  #may(kind, n = 1) {
    const b = this.spent;
    if ((b[kind] += n) <= b.most[kind]) return true;
    if (!NOT_DRAWN.has(kind)) {
      if (!b.over && !this.replay) b.at = performance.now();
      b.over = true;
      this.late ||= setTimeout(() => {
        this.late = 0;
        if (!this.replay) this.#second();                // (a size left for then)
        if (this.sid) this.refresh();
      }, 1000);
    }
    const what = LEFT[kind] ?? LEFT.px;
    if (!this.saidLeft.has(what)) { this.saidLeft.add(what); this.#say(`${what} a second left out`); }
    return false;
  }

  /**
   * The pixels an order draws, within the desktop. A width or a height below zero counts too: the canvas draws those the
   * other way (before, taken as nothing: OpaqueRects of -1920 x -1080 were drawn by the thousand, uncounted).
   */
  #area(o) { return Math.min(Math.abs(o.w), this.spent.w) * Math.min(Math.abs(o.h), this.spent.h); }

  /** A glyph made into its path; past the budget its cell is emptied: its text draws without it. */
  #glyph(o) {
    if (this.#may('bits', o.w * o.h)) this.gcache.set(o.key, glyphPath(o));
    else this.gcache.delete(o.key);
  }

  /**
   * Cached bitmap key for a MemBlt (plain: its copy): as it came the first time, drawn straight from its pixels (most are
   * drawn once, and a canvas takes 20 times as long to make as they to draw), then as a canvas, made with half of the second's
   * work at most: past it, as it came again, so none is ever left out for it. Before, a canvas for each, 4,096 a second at
   * most, and the rest not drawn: two 1440p screens with a console each reached 5,676, and a whole picture of two 4K ones is
   * 4,050 of 64 x 64.
   */
  #bitmap(key, plain) {
    const b = this.bcache.get(key), s = this.spent;
    if (!plain || b?.op !== 'cache') return b;
    const cost = WORK.made + b.w * b.h / MADE_PX;
    if (!b.drawn || s.work + cost > s.most.work / 2) { b.drawn = true; return b; }
    s.work += cost;
    const c = newCanvas(b.w, b.h);
    c.getContext('2d').putImageData(bitmapImage(b), 0, 0);
    this.bcache.set(key, c);
    return c;
  }

  /** Text drawn as its glyphs' pixel runs, each glyph as 10 more: one run took as long to draw as 15 of a larger one. */
  #textOk(o) {
    let runs = 0;
    for (let i = 0; i < o.glyphs.length; i += 3) runs += 10 + (this.gcache.get(o.glyphs[i])?.runs || 0);
    return this.#may('runs', runs);
  }

  /** A line for the console and the trace, within #may: data refused by the million made a line each. */
  #log(msg) { if (this.#may('logs')) this.#say(msg); }

  #say(msg) {
    console.warn(msg);
    this.diag({ error: msg });
  }

  // ------------------------------------------------------------ sending

  /** Queues a control message (array or Uint8Array) for the running session. */
  // ------------------------------------------------------------ RemoteApp (MS-RDPERP)

  /**
   * A window order of the server: a window new, changed (only the fields sent) or deleted, or the desktop (the active window,
   * the z-order). The page is repainted once per frame and told (onRail) of the windows to list.
   */
  #railOrder(o) {
    const r = this.rail;
    if (!r) return;
    if (this.diagLeft && (r.notes ??= 120) > 0) {          // diagnostic mode: the server's window orders, briefly (at most 120)
      r.notes--;
      const { op, title, vis, rects, ...f } = o;
      this.diag({ rail: { ...f, op, ...(title !== undefined ? { title: title.length } : {}), ...(vis ? { vis: vis.slice(0, 8) } : {}), ...(rects ? { rects: rects.length } : {}) } });
    }
    if (o.op === 'desktop') {
      if (o.none || o.began) r.wins.clear();
      if (o.active !== undefined) r.active = o.active;
      if (o.order) r.order = o.order;
      if (o.completed && !r.ready) this.#railReady();   // the server sent its windows: now it takes the program
    } else if (o.deleted) r.wins.delete(o.id);
    else {
      const { op, new: fresh, ...f } = o;
      // 512 windows at most (every order and screen update walks them all: a hostile server's thousands froze the page)
      if (r.wins.has(o.id) || r.wins.size < 512) r.wins.set(o.id, { ...(fresh ? {} : r.wins.get(o.id)), ...f });
    }
    // the program's last window closed: the session ends a moment later (Windows keeps it, as for Remote Desktop
    // Connection); not while the server sends its windows again
    if (o.op === 'desktop' && (o.none || o.began)) { clearTimeout(r.closing); r.closing = 0; }
    else if (r.seen ? this.#railOpen() : this.#railHere()) {
      if (!r.seen) { clearTimeout(r.later); clearTimeout(r.giveUp); Object.assign(this, { quiet: false, railSince: 0 }); }   // it came
      r.seen = this.hadApp = true;
      clearTimeout(r.closing);
      r.closing = 0;
    }
    else if (r.seen && !r.closing) r.closing = setTimeout(() => this.#railGone(), r.goneMs);
    if (!r.soon) { r.soon = 1; this.#onFrame(() => this.#railSoon()); }
  }

  /** The program's windows painted again and listed, once on the next frame after they changed. */
  #railSoon() {
    if (!this.rail?.soon) return;
    this.rail.soon = 0;
    this.gfx?.windows();                                 // (their surfaces where the windows are now, in their order)
    this.#railPaint();
    this.onRail?.(this.railWindows());
  }

  /**
   * How many of the program's windows are open: minimized, or shown with a size and something visible. Not hidden or
   * cloaked ones, nor those of no size or with nothing visible: a program may keep some of those for seconds while it
   * closes (they kept the session open about 15 s after the program was closed).
   */
  #railOpen() {
    let n = 0;
    for (const w of this.rail.wins.values()) if (this.#railShown(w)) n++;
    return n;
  }

  /**
   * A window there for the user: minimized, or shown with a size and something visible; not hidden, cloaked or a tool
   * window (a program shows small ones while it starts: a strip 4 px high, a hint window, as a real trace showed).
   */
  #railShown(w) {
    if (!w || w.show === 0 || w.cloaked || (w.exStyle ?? 0) & 0x80) return false;
    return w.show === 2 || ((w.w ?? 2) > 1 && (w.h ?? 2) > 1 && (!w.vis || w.vis.length > 0));
  }

  /** The program is there: a window of it shown, with a title (a splash screen has none: the main window may come later). */
  #railHere() {
    for (const w of this.rail.wins.values()) if (w.title && this.#railShown(w)) return true;
    return false;
  }

  /**
   * The server has sent its windows: the gateway may ask for the program at once, told how many are open (connected again,
   * it may still be running there: then not). Windows of no size or hidden are not the program's: Windows keeps some in
   * every session (one of no size per screen, hidden ones), also before the program first opens. Taken for the program
   * still closing, they kept it from being asked for, and the server ended the session some 12 s later (no program there).
   */
  #railReady() {
    const r = this.rail;
    if (r.ready) return;
    const open = this.#railOpen();
    r.ready = true;
    if (!open) this.railSince ||= Date.now();            // asked for (first time in this wait)
    this.#railSend({ a: 'ready', open });
    this.#railWatch();
  }

  /**
   * Until the program's first window: the page drawn again once it is slow (slowMs), and given up giveUpMs after it was
   * first asked for (the session ends: it did not open).
   */
  #railWatch() {
    const r = this.rail;
    clearTimeout(r.later);
    clearTimeout(r.giveUp);
    this.onRail?.(this.railWindows());
    if (r.seen || !this.railSince) return;
    const gone = Date.now() - this.railSince;
    if (gone < r.slowMs) r.later = setTimeout(() => this.onRail?.(this.railWindows()), r.slowMs - gone + 50);
    r.giveUp = setTimeout(() => {
      if (r.seen || this.stopped) return;
      this.appNotOpened = true;
      this.stop();
    }, Math.max(0, r.giveUpMs - gone));
  }

  #railSend(o) { this.#post([MSG.RAIL, ...new TextEncoder().encode(JSON.stringify(o))]); }

  /**
   * RemoteApp, the program not here yet: 'opening' (connected, or connecting again quietly), 'slow' (asked for slowMs ago
   * and still opening); otherwise null. Once its window came, nothing: closed, the session ends (before, the page said
   * "Opening" then).
   */
  railPending() {
    const r = this.rail;
    if (!r || r.seen || this.#railOpen()) return null;
    if (!this.sid) return this.quiet && !this.stopped ? 'opening' : null;
    return this.railSince && Date.now() - this.railSince >= r.slowMs ? 'slow' : 'opening';
  }

  /** No window of the program for a while: it was closed, so the session ends (said as such). */
  #railGone() {
    this.rail.closing = 0;
    if (this.#railOpen() || !this.sid || this.stopped) return;
    if (this.diagLeft) {                                 // diagnostic mode: what was left (windows not counted as open)
      this.diag({ rail: { op: 'closed', left: [...this.rail.wins.values()].slice(0, 20).map((w) => ({ id: w.id, show: w.show, owner: w.owner,
        w: w.w, h: w.h, vis: w.vis?.length, cloaked: !!w.cloaked })) } });
    }
    this.appClosed = true;
    this.stop();
  }

  /**
   * From the server's screen coordinates (windows; its primary monitor at 0,0, others may be at negative ones) to the remote
   * desktop's (its top-left corner at 0,0, as its pixels come): the same with one screen.
   */
  #railOffset() {
    const m = this.multi && this.mons?.[0];
    return m ? [m.x - m.vx, m.y - m.vy] : [0, 0];
  }

  /**
   * The parts of the remote desktop that are windows shown now: [x, y, w, h] each (their visible region, else their frame).
   * Past RAIL_RECTS of them, a window's visible region is the rectangle around it.
   */
  #railRects() {
    const out = [], [ox, oy] = this.#railOffset();
    for (const w of this.rail.wins.values()) {
      if (w.show === 0 || w.show === 2 || w.cloaked) continue;   // hidden, minimized or cloaked
      if (w.vis && w.visX !== undefined) {
        const vis = w.vis.length > 1 && out.length + w.vis.length > RAIL_RECTS ? [boundsOf(w.vis)] : w.vis;
        for (const [l, t, rt, b] of vis) out.push([ox + w.visX + l, oy + w.visY + t, rt - l, b - t]);
      }
      else if (w.x !== undefined && w.w > 0 && w.h > 0) out.push([ox + w.x, oy + w.y, w.w, w.h]);
    }
    return out;
  }

  /** Where the windows go: this page's canvas, or with several screens each window's (where its monitor is on the desktop). */
  #railViews() {
    return this.multi ? this.views.filter((v) => v.x !== null && v.ctx) : [{ ctx: this.ctx, canvas: this.canvas, x: 0, y: 0 }];
  }

  /** The windows again, then all of it drawn again by the server (Refresh Rect). */
  #railAgain() {
    this.#railPaint();
    clearTimeout(this.rail.refresh);
    this.rail.refresh = setTimeout(() => { if (this.sid) this.refresh(); }, 400);
  }

  /** The page (every screen's window) again: clear, then every window's visible part from the remote desktop. */
  #railPaint() {
    if (!this.rail) return;
    for (const v of this.#railViews()) v.ctx.clearRect(0, 0, v.canvas.width, v.canvas.height);
    this.#railCopy({ x: 0, y: 0, w: this.surface.width, h: this.surface.height });
  }

  /** The changed area d of the remote desktop, copied where it is a window, on the screen that shows that part. */
  #railCopy(d) {
    for (const v of this.#railViews()) {
      const x = Math.max(d.x, v.x, 0), y = Math.max(d.y, v.y, 0);
      const w = Math.min(d.x + d.w, v.x + v.canvas.width, this.surface.width) - x, h = Math.min(d.y + d.h, v.y + v.canvas.height, this.surface.height) - y;
      if (w > 0 && h > 0) this.drawSeen(v.ctx, [x, y, w, h], [x - v.x, y - v.y, w, h]);
    }
  }

  /**
   * The program's windows to list (as a taskbar would): top-level, with a title, not tool windows; the active one marked.
   * [{id, title, minimized, active}]
   */
  railWindows() {
    if (!this.rail) return [];
    // top-level for the user: no owner, or one that is not a window shown here. Some programs' main window is owned by a
    // hidden window of theirs, sent as 0xFFFFFFFE: it was left out of the taskbar. Shown only (not one of no size)
    const wins = this.rail.wins;
    return [...wins.values()].filter((w) => w.title && this.#railShown(w) && !(w.owner && this.#railShown(wins.get(w.owner))))
      .map((w) => ({ id: w.id, title: w.title, minimized: w.show === 2, active: w.id === this.rail.active }));
  }

  /** A window of the program brought to the front (restored first when minimized), minimized, maximized or closed. */
  railCommand(id, what) {
    if (!this.rail?.wins.has(id)) return;
    const w = this.rail.wins.get(id);
    const send = (o) => this.#post([MSG.RAIL, ...new TextEncoder().encode(JSON.stringify(o))]);
    if (what === 'front') {
      if (w.show === 2) send({ a: 'sys', id, c: SC.restore });
      send({ a: 'activate', id });
    } else if (SC[what]) send({ a: 'sys', id, c: SC[what] });
  }

  #post(bytes) {
    if (!this.token || (this.guest && !GUEST_MSG.has(bytes[0]))) return;   // a guest: only its keyboard, mouse and touch
    this.outbox.push(bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes));
    this.#pump();
  }

  /**
   * Microphone audio (16-bit PCM): joined to the piece still waiting to be sent, if any, of which at most max bytes are kept
   * (the oldest go, whole frames): a slow network delays it a little, not more and more.
   */
  /** The microphone's next audio as it goes (16-bit PCM, or IMA ADPCM blocks: frame is a block), and as 16-bit PCM. */
  sendMic(data, max, frame, pcm = data) {
    if (!this.token) return;
    this.recorder?.micData(pcm);                         // (what the remote computer hears: in a recording made in this page too)
    if (!data.length) return;                            // (IMA ADPCM: no whole block yet)
    const i = this.outbox.findIndex((m) => m[0] === MSG.MIC);
    if (i < 0) {
      const m = new Uint8Array(data.length + 1);
      m[0] = MSG.MIC;
      m.set(data, 1);
      this.#post(m);
      return;
    }
    const old = this.outbox[i], len = old.length - 1 + data.length, keep = Math.min(len, max - (max % frame));
    const m = new Uint8Array(keep + 1);
    m[0] = MSG.MIC;
    const from = len - keep;                             // bytes dropped from the start (whole frames: both lengths are)
    if (from < old.length - 1) m.set(old.subarray(1 + from), 1);
    m.set(data.subarray(Math.max(0, from - (old.length - 1))), 1 + Math.max(0, old.length - 1 - from));
    this.outbox[i] = m;
  }

  sendClip(payload) {
    const m = new Uint8Array(payload.length + 1);
    m[0] = MSG.CLIP;
    m.set(payload, 1);
    this.#post(m);
  }

  /**
   * A picture of the camera (JPEG; empty: it could not be opened) of the start numbered `no` (F_CAM): the newest waits, in
   * place of an older one not sent yet.
   */
  /**
   * A piece of a recording made in this page, on the out-of-order lane: one at a time, in order. More than REC_BACKLOG
   * bytes waiting (an upload slower than the video): no more is recorded, its user told, and what waits still goes (before,
   * it was left out). The page says it records until all of it is there, as the gateway does.
   */
  #sendRec(m) {
    if (!this.token || this.guest) return;
    this.lane.rec.push(m);
    this.lane.recWait = false;                           // (one that did not get there goes again now, ahead of this one)
    if (this.recorder && !this.recorder.done && this.lane.rec.reduce((n, x) => n + x.length, 0) > REC_BACKLOG) {
      this.recorder.full = true;
      this.recorder.stop();
      this.onRecording?.(true, this.recBy, 'record_slow');
    }
    this.#lanePump();
  }

  /** Recording gen's pieces cannot reach the gateway. */
  #recGiveUp(gen) {
    this.lane.rec = this.lane.rec.filter((m) => recOf(m) !== gen);
    const r = this.recorder?.gen === gen ? this.recorder : this.recEnds.get(gen);
    this.#recSent(gen);
    r?.abandon();                                        // (its REC_FAILED, the next piece: the gateway finds the gap and ends it)
  }

  /** Whether a piece of recording gen is out or waits to go. */
  #recWaits(gen) { return this.lane.recOut === gen || this.lane.rec.some((m) => recOf(m) === gen); }

  /**
   * Nothing is left to send of recording gen: if it was stopped, and no other is made or has something left, no longer said.
   * Before, it was as soon as it was stopped, with up to all of its video still to go, and its user, who is told not to
   * close the session until then, lost it.
   */
  #recSent(gen) {
    if (this.recEnds.delete(gen) && !this.recEnds.size && !this.recorder) this.onRecording?.(false, null, null);
  }

  /**
   * The session is over, and the gateway closed its recordings with it (a new one, connected again, is not recorded unless
   * started again): let go here, the one being made and those stopped that were still ending (up to some 10 s), and no
   * longer said. Before, not those: their last pieces went to the session connected again, and ended its first recording,
   * which has the same number.
   */
  #recDrop() {
    const all = [this.recorder, ...this.recEnds.values()].filter(Boolean);
    this.recorder = null;
    this.recEnds.clear();
    for (const r of all) r.dispose();
    if (all.length) this.onRecording?.(false, null, null);
  }

  /**
   * A picture of the camera for the start numbered `no`: a JPEG (key undefined) waits alone, the newest in place of the one
   * before; an H.264 picture (u8 flags: 1 a key picture) goes after the others, in order (each one is made from the one
   * before): more than CAM_QUEUE of them waiting, they are dropped up to the next key picture, which the camera is asked for.
   */
  sendCam(pic, no, key) {
    if (!this.token || this.guest) return;
    const h264 = key !== undefined;
    if (h264 && this.lane.camKey && !key) return;        // (dropped: until a key picture)
    const m = new Uint8Array(pic.length + 2 + (h264 ? 1 : 0));
    m[0] = MSG.CAM;
    m[1] = no;
    if (h264) m[2] = key ? 1 : 0;
    m.set(pic, h264 ? 3 : 2);
    m.h264 = h264;
    if (!h264) this.lane.cam = m;
    else {
      this.lane.camKey = false;
      this.lane.camQ.push(m);
      if (this.lane.camQ.length > CAM_QUEUE) {
        this.lane.camQ = [];
        this.lane.camKey = true;
        this.cam?.keyFrame();
      }
    }
    this.#lanePump();
  }

  /** A folder of this computer shared in the session (its name; read only where the browser cannot write it). */
  shareFolder(name, readonly) {
    this.#post([MSG.FOLDER, 1, readonly ? 1 : 0, ...new TextEncoder().encode(String(name).slice(0, 64))]);   // (64 kept there)
  }

  unshareFolder() { this.#post([MSG.FOLDER, 0]); }

  /** The folder's answer to the request numbered `no` (F_DRIVE), from its DeviceId on. See #laneFolder. */
  sendFolderReply(no, bytes) {
    if (!this.token || this.guest) return undefined;
    const m = new Uint8Array(bytes.length + 5), v = new DataView(m.buffer);
    m[0] = MSG.FOLDER_IO;
    v.setUint32(1, no, true);
    m.set(bytes, 5);
    return this.#laneFolder(m);
  }

  /** The first answer of a folder's listing with its other names, which the gateway then answers itself (Rdpdr::localList). */
  sendFolderList(no, answer, rest) {
    if (!this.token || this.guest) return undefined;
    const m = new Uint8Array(1 + 8 + answer.length + rest.length), v = new DataView(m.buffer);
    m[0] = MSG.FOLDER_LIST;
    v.setUint32(1, no, true);
    v.setUint32(5, answer.length, true);
    m.set(answer, 9);
    m.set(rest, 9 + answer.length);
    return this.#laneFolder(m);
  }

  /**
   * An answer of the folder on the lane: done once it goes out (or no longer does), and the folder makes the next one then.
   * Before, all of them waited here: a hostile server's reads of 1 MB (50 bytes each), more than the upload takes, filled the memory.
   */
  #laneFolder(m) {
    const gone = new Promise((r) => { m.gone = r; });
    this.lane.folder.push(m);
    this.#lanePump();
    return gone;
  }

  /**
   * The out-of-order lane: the gateway takes each one as it arrives, so no key or click waits behind a picture of the camera
   * (some 40 KB) or a piece of a file read (up to 1 MB). Two requests out at most; the folder's answers first (Windows waits
   * for them), then the recording's next piece (one at a time: they go in order), then the newest picture. A folder's
   * answer lost on the way (the network, the gateway busy) is sent again, up to 3 times: else the program there waited for
   * it for ever (the gateway takes only the first of two). A piece of the recording that did not get there (the network,
   * the gateway busy: not refused) waits ahead of the next ones and goes again with the next piece the recorder makes (or
   * by itself, once it stopped), about a second later, REC_TRIES times at most (a network gone for a few seconds loses nothing); then, or refused, the
   * recording is given up: one missing would make the rest unreadable. Through the WebSocket service the same: one is out
   * until the worker's socket has room again (its `laneOut`, see stream-worker.js). Before, each one went to the socket at
   * once: with a slow upload, or a server that does not read, all of it waited there, and every key and click behind it.
   * Its small answers of the folder (a file's date, a name) are not made to wait for the worker's word two by two: up to
   * LANE_ROOM bytes out, what the worker lets go at once anyway.
   */
  #lanePump() {
    const gen = this.gen;
    const recNext = () => !this.lane.recOut && !this.lane.recWait && this.lane.rec.length;
    const small = () => this.viaWs && this.worker && this.lane.folder.length && this.lane.bytes + this.lane.folder[0].length <= LANE_ROOM;
    while (this.token && (this.lane.busy < 2 || small()) && (this.lane.folder.length || recNext() || this.lane.camQ.length || this.lane.cam)) {
      const payload = this.lane.folder.length ? this.lane.folder.shift() : recNext() ? this.lane.rec.shift() : this.lane.camQ.length ? this.lane.camQ.shift() : this.lane.cam;
      if (payload === this.lane.cam) this.lane.cam = null;
      payload.gone?.();
      const rec = payload[0] === MSG.REC;
      if (rec) this.lane.recOut = recOf(payload);
      const body = new Uint8Array(payload.length + 4);
      new DataView(body.buffer).setUint32(0, LANE, true);
      body.set(payload, 4);
      this.lane.busy++;
      this.lane.bytes += payload.length;
      let again = 0;
      let refused = false;
      (this.viaWs && this.worker
        ? new Promise((r) => { this.lane.out.push(r); this.worker.postMessage({ cmd: 'send', body, lane: true }, [body.buffer]); })
        : fetch(`rdp.php?a=send&sid=${this.sid}`, { method: 'POST', body, cache: 'no-store', headers: { 'X-MuDesk-Token': this.token } }))
        .then((r) => {
          // (refused by the hosting without being run, 429 too: sent again, a folder's answer as a piece of a recording)
          if (r?.status >= 500 || r?.status === 429 || (rec && r?.status === 410)) throw new Error('busy');
          refused = rec && !r?.ok;                        // (404: not a piece the gateway takes)
        })
        .catch(() => {
          if (gen !== this.gen) return;                  // (of a connection before this one: the new one's pictures stay)
          if (payload.h264) {                            // (an H.264 picture lost: the next ones cannot be decoded without it)
            this.lane.camQ = [];
            this.lane.camKey = true;
            this.cam?.keyFrame();
          }
          if (rec) again = (payload.tries = (payload.tries ?? 0) + 1) < REC_TRIES ? -1 : 0;
          else if (payload[0] !== MSG.CAM && (payload.tries = (payload.tries ?? 0) + 1) <= 3) again = 500 * payload.tries;
          refused = rec && !again;
        }).finally(() => {
          if (gen !== this.gen) return;
          this.lane.busy--;
          this.lane.bytes -= payload.length;
          if (rec) {
            this.lane.recOut = 0;
            // (each answer is its own recording's: before, one of a recording stopped, refused once another began, gave that
            // one up, and the last one said it sent, with its video still to go)
            if (refused) this.#recGiveUp(recOf(payload));
            else if (!again && payload[7] & (REC_LAST | REC_FAILED)) this.#recSent(recOf(payload));
            else if (again) {                            // (it waits ahead of the next ones: sent again with the next piece)
              this.lane.rec.unshift(payload);
              this.lane.recWait = true;
              // (stopped, no next piece comes: a second later. Before, one lost then kept there all that waited after it)
              if (!this.recorder || this.recorder.done) setTimeout(() => { if (gen === this.gen) { this.lane.recWait = false; this.#lanePump(); } }, 1000);
            }
            this.#lanePump();
            return;
          }
          if (!again) { this.#lanePump(); return; }
          setTimeout(() => {
            if (gen !== this.gen) return;
            this.lane.folder.unshift(payload);
            this.#lanePump();
          }, again);
        });
    }
  }

  /**
   * Sends queued messages, up to 4 requests in flight; the server reorders them by sequence number. Mouse moves and frame
   * acknowledgements take 3 of them at most, so a key or a click never waits behind them, and an acknowledgement owed
   * goes out between two batches of moves: sent only when nothing else waited, a mouse kept moving delayed them up to
   * 0.8 s (with 200 ms to the gateway), and Windows paces its frames by them: the screen stalled while dragging. While the
   * hosting refuses some (see #send), one at a time.
   */
  #pump() {
    const gen = this.gen;
    // a guest's requests are taken as they come: one at a time keeps their order
    const most = this.guest || performance.now() - this.refusedAt < REFUSED_QUIET ? 1 : 4;
    while (this.token && this.inflight < most && (this.outbox.length || this.events.length || ((this.move || this.ack) && this.inflight < Math.max(1, most - 1)))) {
      if (!this.outbox.length) {
        if (this.events.length || (this.move && !(this.ack && this.ackOwed))) { this.#packEvents(); this.ackOwed = !!this.ack; }
        else { this.outbox.push(this.ack); this.ack = null; this.ackOwed = false; }
      }
      const payload = this.outbox.shift();
      const body = new Uint8Array(payload.length + 4);
      new DataView(body.buffer).setUint32(0, ANY_ORDER.has(payload[0]) ? LANE : this.seq++, true);
      body.set(payload, 4);
      this.inflight++;
      this.#send(body, gen, 0, payload);
    }
  }

  /**
   * One request of #pump, in flight until it got there or was given up. Refused by the hosting without being run (REFUSED:
   * its limit of PHP processes at once reached, say) it goes again after INPUT_RETRY[tries] ms, 5 times at most: before,
   * the keys and clicks in it were lost (the gateway waits INPUT_LATE for one missing, then goes on without it), and a key
   * released in it stayed pressed on the remote computer. Lost on the way (no answer, a proxy's 502 or 504) it goes again
   * too, but not a guest's: the gateway takes the owner's by their number (a copy of one that got there is left out), a
   * guest's as they come (a copy would type twice). A session gone (410) or a request refused by the gateway (404): not again.
   * One refused for good (a hosting's filter, say), or tried in vain: what it let go is let go again (#letGo), the first in
   * its own place, with its number (a guest's has none): what comes after waits for it no more. So is one's that got there
   * so late that the gateway went on without it. payload: the message in body, as #packEvents or #letGo made it.
   */
  #send(body, gen, tries, payload, first = performance.now()) {
    // the WebSocket service: in order, on the session's own connection. Not the goodbye (QUIT): the page ends the worker at
    // once after it (dispose), before the worker sent it, and the gateway took the end for a network drop; over HTTP, as on
    // that path, it gets there (the gateway takes it by its number, and from a page closing too)
    if (this.viaWs && this.worker && body[4] !== MSG.QUIT) {
      this.worker.postMessage({ cmd: 'send', body }, [body.buffer]);
      this.inflight--;
      return;
    }
    const t0 = performance.now();
    const keepalive = this.keepalive + body.length <= 65536;   // browsers refuse more than 64 KiB of these in flight
    if (keepalive) this.keepalive += body.length;
    // the token in a header: in the URL it ended up in the web server's and proxies' access logs
    fetch(`rdp.php?a=send&sid=${this.sid}`, { method: 'POST', body, cache: 'no-store', keepalive, headers: { [this.guest ? 'X-MuDesk-Share' : 'X-MuDesk-Token']: this.token } })
      .then((r) => r?.status, () => 0)
      .then((status) => {
        if (keepalive) this.keepalive -= body.length;
        if (gen !== this.gen) return;                    // of a connection before this one: counted there, not here
        const refused = REFUSED.has(status);
        if (refused) this.refusedAt = performance.now();
        if ((refused || (!this.guest && (status === 0 || status === 502 || status === 504))) && tries < INPUT_RETRY.length && this.token) {
          setTimeout(() => {
            if (gen !== this.gen) return;
            if (this.token) this.#send(body, gen, tries + 1, payload, first);
            else this.inflight--;                        // (the session ended meanwhile)
          }, INPUT_RETRY[tries]);
          return;
        }
        const seq = new DataView(body.buffer).getUint32(0, true), lost = status === 0 || status >= 300;
        if (seq !== LANE && (payload.again || 0) < INPUT_RETRY.length && (lost ? status !== 410 : seq < this.arrived && performance.now() - first > INPUT_LATE)) {
          const up = this.#letGo(body, payload);
          if (lost && !tries && this.token && !this.guest) {
            const place = new Uint8Array(up.length + 4);
            place.set(body.subarray(0, 4));
            place.set(up, 4);
            this.#send(place, gen, 0, up, first);
            return;
          }
          if (up[1]) this.outbox.push(up);
        }
        if (!lost && seq !== LANE) this.arrived = Math.max(this.arrived, seq);
        if (status !== 0 && !refused) { const c = this.counts, d = performance.now() - t0; c.rtt = c.rtt ? c.rtt * 0.8 + d * 0.2 : d; }
        this.inflight--;
        this.#pump();
      });
  }

  /**
   * The keys and mouse buttons let go in input request body, in a message of their own (none, or not input: an empty one),
   * to let them go again: before, one lost, or that got there too late (a busy server), left them pressed on the remote computer until pressed again: the
   * Windows key, say, and the next L locked it. Not those pressed in that same request, nor any pressed again in a later one
   * (pressed: in which, the last time), though let go since: gone before that release, it ended the new click elsewhere, as a
   * drag. One let go twice does nothing more there.
   */
  #letGo(body, { again = 0, pack }) {
    const here = new Set(), m = [MSG.INPUT, 0];
    for (let o = 6, n; body[4] === MSG.INPUT && o < body.length; o += n) {
      n = ev.size(body, o);
      const p = ev.press(body, o);
      if (p < 0) continue;
      if (!(p & 1)) here.add(p >> 1);
      else if (!here.has(p >> 1) && !(this.pressed.get(p >> 1) > pack)) { m[1]++; m.push(...body.subarray(o, o + n)); }
    }
    return Object.assign(new Uint8Array(m), { again: again + 1, pack });
  }

  #packEvents() {
    if (this.move) { this.events.push(this.move); this.move = null; }
    const batch = this.events.splice(0, 255);
    const size = batch.reduce((n, e) => n + e.length, 2);
    const m = Object.assign(new Uint8Array(size), { pack: this.packs++ });
    m[0] = MSG.INPUT;
    m[1] = batch.length;
    let o = 2;
    for (const e of batch) {
      const p = ev.press(e);
      if (p >= 0 && !(p & 1)) this.pressed.set(p >> 1, m.pack);   // (see #letGo)
      m.set(e, o);
      o += e.length;
    }
    this.outbox.push(m);
  }

  #input(e, isMove = false) {
    if (this.#cutOff()) {
      // connecting again for a decoder that failed (its user saw no cut): what the mouse does kept with the keys (see key)
      if (this.mend) this.#keep(e, frees(e));
      return;
    }
    this.inputSeen = true;
    this.inputAt = Date.now();                           // (in use: not connected again before the hosting's cut now, see #planRenew)
    if (isMove) this.move = e;
    else {
      if (ev.press(e) >= 0) this.typed = true;
      if (this.move) { this.events.push(this.move); this.move = null; }
      this.events.push(e);
    }
    if (!this.queued) { this.queued = true; queueMicrotask(() => { this.queued = false; this.#pump(); }); }
  }

  key(code, up) {
    const sc = SCANCODES[code];
    if (!sc) return;
    // cut off and connecting again quietly: kept, and sent as soon as the new connection takes input (see #status)
    if (this.hushKeys && this.#cutOff()) {
      this.#keep(ev.key(sc, up), up);                    // (a release always: see #up)
      return;
    }
    this.#input(ev.key(sc, up));
  }

  /** Sends a key combination (array of KeyboardEvent codes), pressing in order and releasing in reverse. */
  combo(codes) {
    codes.forEach((c) => this.key(c, false));
    [...codes].reverse().forEach((c) => this.key(c, true));
  }

  /**
   * Text from on-screen keyboards and IME. One character is typed (see typedText); several at once (autocorrection, swipe,
   * dictation) are pasted by the gateway through the remote clipboard, because Windows 11 Notepad, Terminal and Explorer
   * mix up injected characters whatever the pause (see Client::pasteText).
   */
  typeText(text) {
    if (this.hushKeys && text && this.#cutOff()) {       // connecting again quietly: kept with the keys (see #status)
      this.#keep({ text, how: 'typeText' });
      return;
    }
    if (this.#cutOff() || !text) return;
    this.#beforeText();
    this.#post(new Uint8Array([...text].length > 1 ? [MSG.PASTE, ...new TextEncoder().encode(text)] : [MSG.TEXT, ...typedText(text)]));
    if (this.sticky.size) this.#releaseSticky();
  }

  /** Before a text goes to the session: in use now, and what was typed before it goes first. */
  #beforeText() {
    this.inputSeen = this.typed = true;
    this.inputAt = Date.now();                           // (in use: see #planRenew)
    while (this.events.length || this.move) this.#packEvents();   // input typed before the text goes first
  }

  /** A text of the clipboard history: the gateway pastes it into the active remote application through the remote
   *  clipboard, whatever the phone keyboard option (see Client::pasteText). */
  pasteText(text) {
    if (!this.token || !text) return;
    if (this.mend) {                                     // (its desktop not back yet: behind the keys before it)
      this.#keep({ text, how: 'pasteText' });
      return;
    }
    this.#beforeText();
    const b = new TextEncoder().encode(text), m = new Uint8Array(b.length + 1);
    m[0] = MSG.CLIP_PASTE;
    m.set(b, 1);
    this.#post(m);
    if (this.sticky.size) this.#releaseSticky();
  }

  /** A whole picture asked of the server; layout: the monitors' layout sent again too (see GfxPipeline#refresh). */
  refresh(layout = false) { this.#post(layout ? [MSG.REFRESH, 1] : [MSG.REFRESH]); }

  // ------------------------------------------------------------ input binding

  #pos(e) {
    let v = this.views.find((x) => x.canvas === e.target) || this.views[0], c = v.canvas;
    let r = c.getBoundingClientRect(), [px, py] = [e.clientX - r.left, e.clientY - r.top];
    if (this.views.length > 1 && (px < 0 || py < 0 || px >= r.width || py >= r.height) && e.screenX !== undefined) {
      // dragging out of this window onto another screen (the window where it started keeps the pointer): the window
      // under it, found by screen position, gives the point (before, this window's scale was carried on and missed it)
      const o = this.views.map((x) => [x, screenBox(x.canvas)]).find(([, b]) => e.screenX >= b.left && e.screenX < b.left + b.width
        && e.screenY >= b.top && e.screenY < b.top + b.height);
      if (o) [v, c, r, px, py] = [o[0], o[0].canvas, o[1], e.screenX - o[1].left, e.screenY - o[1].top];
    }
    if (v.x === null) return null;                     // a window whose monitor the server has not taken yet: no input
    const x = v.x + Math.round(px * c.width / r.width);
    const y = v.y + Math.round(py * c.height / r.height);
    return [Math.max(0, Math.min(this.surface.width - 1, x)), Math.max(0, Math.min(this.surface.height - 1, y))];
  }

  #mouse(flags, e) {
    const p = this.#pos(e);
    if (!p) return;
    this.mouseAt = p;                                    // (where the pointer is drawn in a recording made in this page)
    this.#input(ev.mouse(flags, p[0], p[1]), flags === 0x0800);
  }

  /** The remote desktop point under a browser event, when it happened on the remote screen (else null). */
  pointOf(e) {
    return this.views.some((v) => v.canvas === e.target) ? this.#pos(e) : null;
  }

  /** A left click at a remote desktop point (where files were dropped, before they are pasted there). */
  clickAt([x, y]) {
    this.inputSeen = true;
    this.inputAt = Date.now();                           // (in use: see #planRenew)
    this.#input(ev.mouse(0x0800, x, y), true);
    this.#input(ev.mouse(0x1000 | 0x8000, x, y));
    this.#input(ev.mouse(0x1000, x, y));
  }

  /** Mouse button b (PointerEvent.button) pressed or released: where event e is, or at the remote point at. */
  #button(e, down, b = e.button, at = null) {
    const p = at || this.#pos(e);
    if (!p) return;
    if (b <= 2) {
      if (!at) this.mouseAt = p;                         // (as #mouse)
      this.#input(ev.mouse(BUTTONS[b] | (down ? 0x8000 : 0), p[0], p[1]));
    } else if (b <= 4) this.#input(ev.mouseX((b === 3 ? 1 : 2) | (down ? 0x8000 : 0), p[0], p[1]));
  }

  #bindPointer(c, view) {
    // pts: the fingers that are the mouse; one put down before the connection had the multitouch stays so until lifted (before,
    // its button stayed pressed on the remote computer)
    const touch = { id: null, timer: 0, start: null, moved: false, right: false, pts: new Map() };
    let held = 0;                                        // mouse buttons pressed on the remote (PointerEvent.buttons bits)
    const press = (e, down, b = e.button) => {
      held = down ? held | BUTTON_BITS[b] : held & ~BUTTON_BITS[b];
      this.#button(e, down, b);
    };
    // the page lost sight of the mouse (the focus went to another window, the pointer capture was taken away): its pointerup
    // may never come, so every button still held is released where the pointer was last (it stayed pressed over there)
    view.letGo = () => {
      BUTTON_BITS.forEach((bit, b) => { if (held & bit && this.mouseAt) this.#button(null, false, b, this.mouseAt); });
      held = 0;
    };
    c.addEventListener('lostpointercapture', (e) => { if (e.pointerType !== 'touch') view.letGo(); });

    c.addEventListener('contextmenu', (e) => e.preventDefault());
    c.addEventListener('pointermove', (e) => {
      if (e.pointerType === 'touch' && this.touchpad) { this.#padTouch(e, 'move'); return; }
      if (e.pointerType === 'touch' && this.touchOn && !touch.pts.has(e.pointerId)) { this.#touch(e, 1); return; }
      if (e.pointerType === 'touch') {
        touch.pts.set(e.pointerId, e);
        if (touch.pts.size === 2) this.#twoFingers(touch, e);
        if (touch.pts.size >= 2) return;
        if (e.pointerId !== touch.id || touch.right) return;   // after a long press (right click) the finger only lifts
        if (!touch.moved && Math.hypot(e.clientX - touch.start.clientX, e.clientY - touch.start.clientY) > 10) {
          touch.moved = true;
          clearTimeout(touch.timer);
          this.#mouse(0x0800, touch.start);
          this.#mouse(0x1000 | 0x8000, touch.start);   // drag starts with the left button down
        }
        if (touch.moved) this.#mouse(0x0800, e);
        return;
      }
      // another button pressed or released while one is held: Pointer Events report it as a move (e.button), not as
      // pointerdown/up. And any button held whose release the page did not see (its pointerup lost) is released now: only
      // e.button was compared, which a plain move does not have, so it stayed pressed on the remote computer
      const pressed = e.button >= 0 ? BUTTON_BITS[e.button] & e.buttons & ~held : 0, released = held & ~e.buttons;
      if (pressed || released) {
        this.#mouse(0x0800, e);
        BUTTON_BITS.forEach((bit, b) => { if ((pressed | released) & bit) press(e, !!(pressed & bit), b); });
        return;
      }
      // moves replace each other until they are sent: only the last of the coalesced ones is placed (each one read the
      // canvas's position, a layout read, for nothing)
      const co = e.getCoalescedEvents?.();
      this.#mouse(0x0800, co?.length ? co[co.length - 1] : e);
    });
    c.addEventListener('pointerdown', (e) => {
      view.keyboard.focus({ preventScroll: true });
      if (e.pointerType === 'touch' && this.touchpad) { this.#padTouch(e, 'down'); return; }
      if (e.pointerType === 'touch' && this.touchOn && !touch.pts.has(e.pointerId)) { this.#touch(e, 0); return; }
      if (e.pointerType === 'touch') {
        touch.pts.set(e.pointerId, e);
        if (touch.pts.size === 2) {
          clearTimeout(touch.timer);
          if (touch.id !== null && touch.moved && !touch.right) this.#mouse(0x1000, touch.pts.get(touch.id));   // a drag ends here
          touch.id = null;
          const [a, b] = [...touch.pts.values()];
          Object.assign(touch, { d0: Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY), z0: this.zoom.z, pinch: false,
            mx: (a.clientX + b.clientX) / 2, my: (a.clientY + b.clientY) / 2 });
          return;
        }
        Object.assign(touch, { id: e.pointerId, start: e, moved: false, right: false });
        touch.timer = setTimeout(() => {                 // long press = right click
          touch.right = true;
          this.#mouse(0x0800, e);
          this.#mouse(0x2000 | 0x8000, e);
          this.#mouse(0x2000, e);
        }, 600);
        return;
      }
      c.setPointerCapture(e.pointerId);
      this.#mouse(0x0800, e);
      press(e, true);
      e.preventDefault();
    });
    const lifted = (e) => {                              // a finger is up: whether it was the one followed, no longer so
      touch.pts.delete(e.pointerId);
      if (e.pointerId !== touch.id) return false;
      clearTimeout(touch.timer);
      touch.id = null;
      return true;
    };
    const up = (e) => {
      if (e.pointerType === 'touch' && this.touchpad) { this.#padTouch(e, 'up'); return; }
      if (e.pointerType === 'touch' && this.touchOn && !touch.pts.has(e.pointerId)) { this.#touch(e, 2); return; }
      if (e.pointerType === 'touch') {
        if (!lifted(e) || touch.right) return;
        if (!touch.moved) {
          const [x, y] = this.#pos(e) || [-99, -99], t = this.tap;
          // tapping where the text cursor already is (e.g. the same text box again): open the keyboard now, inside the tap
          if (this.textCursor && Math.abs(x - t.x) < 24 && Math.abs(y - t.y) < 24) this.showKeyboard(view.keyboard);
          else Object.assign(t, { at: performance.now(), keyboard: view.keyboard });
          Object.assign(t, { x, y });
          this.#mouse(0x0800, e);
          this.#mouse(0x1000 | 0x8000, e);
        }
        this.#mouse(0x1000, e);
        return;
      }
      press(e, false);
    };
    c.addEventListener('pointerup', up);
    c.addEventListener('pointercancel', (e) => {
      if (e.pointerType === 'touch' && this.touchpad) { this.#padTouch(e, 'cancel'); return; }
      if (e.pointerType === 'touch' && this.touchOn && !touch.pts.has(e.pointerId)) { this.#touch(e, 3); return; }
      if (e.pointerType !== 'touch') { up(e); return; }
      // the browser took the touch (a system gesture starting on the screen): never a click; a drag under way ends there
      if (lifted(e) && touch.moved && !touch.right) this.#mouse(0x1000, e);
    });
    c.addEventListener('wheel', (e) => {
      e.preventDefault();
      const m = e.deltaMode === 1 ? 40 : e.deltaMode === 2 ? 800 : 1;
      this.#wheel(e.deltaX * m, e.deltaY * m, e);
    }, { passive: false });

  }

  /**
   * Multitouch: a finger down (0), moved (1), lifted (2) or taken by the system (3). Each finger is a contact (ids 0-9,
   * the lowest free); what changed in this task goes in one frame with every finger on the screen, as MS-RDPEI wants.
   * A lifted finger keeps its last position; one put down and lifted before its frame went is sent down, then up.
   */
  #touch(e, state) {
    this.inputSeen = this.typed = true;                            // in use: the web session is kept alive
    this.inputAt = Date.now();                           // (in use: see #planRenew)
    let c = this.contacts.get(e.pointerId);
    const p = this.#pos(e);
    if (state === 0) {
      if (c || !p || this.contacts.size >= 10) return;
      let id = 0;
      while ([...this.contacts.values()].some((x) => x.id === id)) id++;
      c = { id, x: p[0], y: p[1], state: 0 };
      this.contacts.set(e.pointerId, c);
      e.target?.setPointerCapture?.(e.pointerId);
    } else if (!c) return;
    else if (state === 1) {
      if (p) [c.x, c.y] = p;
    } else if (c.state === 0) c.after = state;          // not sent yet: down first
    else c.state = state;
    if (!this.touchQueued) {
      this.touchQueued = true;
      queueMicrotask(() => { this.touchQueued = false; this.#touchFrame(); });
    }
  }

  #touchFrame() {
    const list = [...this.contacts.entries()];
    if (!list.length) return;
    const m = new Uint8Array(2 + list.length * 6), dv = new DataView(m.buffer);
    m[0] = MSG.TOUCH;
    m[1] = list.length;
    list.forEach(([, c], i) => {
      const o = 2 + i * 6;
      m[o] = c.id;
      m[o + 1] = c.state;
      dv.setInt16(o + 2, c.x, true);
      dv.setInt16(o + 4, c.y, true);
    });
    if (this.move || this.events.length) this.#packEvents();   // the keys and clicks before it go first
    this.#post(m);
    let again = false;
    for (const [k, c] of list) {
      if (c.state >= 2) this.contacts.delete(k);
      else if (c.after !== undefined) { c.state = c.after; delete c.after; again = true; }
      else c.state = 1;
    }
    if (again) this.#touchFrame();
  }

  #bindKeyboard(k) {
    const mute = () => !this.token && (this.replay || this.guest);   // nothing to send: the keys stay the page's
    k.addEventListener('keydown', (e) => { if (!mute()) this.#keydown(e); });
    k.addEventListener('keyup', (e) => {
      if (mute()) return;
      if (e.code === 'Pause' || !SCANCODES[e.code]) { if (!e.isComposing) e.preventDefault(); return; }
      e.preventDefault();
      if (this.pasting) this.deferred.push([e.code, true]);   // keep Ctrl held until the paste reaches the server
      else this.#up(e.code);
    });
    // IME on a computer (Japanese, Chinese...): the text goes once, composed; clearing the box cut the composition ("ka" sent
    // "k", then its kana, and then the whole word again). After a dead key sent as its scancode (´ + a) the remote computer composes the character
    // from the scancodes: that composition's text is left out. Phones and tablets keep their way (each word is a composition).
    k.addEventListener('compositionstart', () => { if (!touchOnly()) this.composing = this.dead ? 'keys' : 'text'; });
    k.addEventListener('compositionend', (e) => {
      if (touchOnly()) return;
      if (this.composing !== 'keys') this.typeText(e.data);
      this.composing = null;
      k.value = '';
    });
    k.addEventListener('input', (e) => {                 // IME / on-screen keyboards
      if (this.composing || ((e.isComposing || e.inputType === 'insertCompositionText') && !touchOnly())) return;   // see compositionend
      if (e.inputType === 'deleteContentBackward') this.combo(['Backspace']);
      else if (k.value && this.sticky.size && /^[a-z0-9]$/i.test(k.value)) {   // e.g. Ctrl + C from the key panel
        const ch = k.value.toUpperCase();
        this.combo([/\d/.test(ch) ? 'Digit' + ch : 'Key' + ch]);
      } else if (k.value) this.typeText(k.value);
      k.value = '';
      if (this.sticky.size) this.#releaseSticky();
    });
    k.addEventListener('paste', (e) => {
      e.preventDefault();
      clearTimeout(this.pasteTimer);
      // the keys typed meanwhile wait for the Ctrl+V, PASTE_CAP ms at most: files or an image going up for minutes held every
      // key (clicks went on); after that the keys go and the Ctrl+V is left to the user (the files say when they are ready
      // to paste). Nothing put on the remote clipboard (its upload failed): no Ctrl+V, it pasted what was there before.
      // (done: only for this paste, not one started after the cap.) Cut off and connecting again quietly, the keys wait for the
      // new connection anyway: the cap counts from when the desktop is back, twice as long, as Windows starts its clipboard
      // again (before, a Ctrl+V pressed then was dropped)
      let timer, left = PASTE_CAP + 250;
      const done = (ok) => { if (this.pasteTimer === timer) this.#pasteDone(ok); };
      const look = () => {
        left = this.hushSince || (this.token && this.up === false) ? 2 * PASTE_CAP : left - 250;
        if (left <= 0) done(false);
        else timer = this.pasteTimer = setTimeout(look, 250);
      };
      look();
      if (this.clipboard) this.clipboard.fromPasteEvent(e.clipboardData).then((r) => done(r !== false), () => done(false));
      else done(true);
    });
    k.addEventListener('blur', () => {
      if (this.refocusing) return;
      if (this.pasting) { this.pasting = false; clearTimeout(this.pasteTimer); this.deferred = []; }   // no Ctrl+V once focus is gone
      this.releaseAll();
      this.views.find((v) => v.keyboard === k)?.letGo?.();   // the mouse buttons held in its window too
      if (this.sticky.size) this.#releaseSticky();
      this.softKeyboard = false;
    });
  }

  /** A key, a click or a touch in window w: no dialog holds the page (a browser that does not say it closed left the screen still). */
  #bindBack(w, signal) {
    for (const type of ['keydown', 'pointerdown']) w.addEventListener?.(type, () => { if (this.held) this.setHeld(false); }, { signal, capture: true });
  }

  #bindWindow() {
    const signal = (this.leaveWindow = new AbortController()).signal;
    document.addEventListener('visibilitychange', () => this.#visibility(), { signal });
    globalThis.addEventListener?.('beforeprint', () => this.setHeld(true), { signal });
    globalThis.addEventListener?.('afterprint', () => this.setHeld(false), { signal });
    this.#bindBack(globalThis, signal);
    // the network back while waiting to connect again (quietly, or between the tries): tried now
    globalThis.addEventListener?.('online', () => {
      if (this.stopped || this.worker || !this.again || !this.connectedOnce) return;
      clearTimeout(this.again);
      this.again = setTimeout(() => !this.stopped && this.#run(), 0);
    }, { signal });
    // the phone keyboard hidden without leaving the field (Android's Back): once the view, shrunk by the keyboard, is as
    // tall as before again, the desktop follows the window's size again (it stayed as it was until the field lost focus)
    globalThis.visualViewport?.addEventListener('resize', () => {
      if (!this.softKeyboard || !this.kbBase) return;
      const h = globalThis.visualViewport.height;
      if (h < this.kbBase - 50) this.kbShrunk = true;
      else if (this.kbShrunk && h >= this.kbBase - 2) { this.softKeyboard = false; this.#sizeSoon(); }
    }, { signal });
    this.resizeObs = new ResizeObserver(() => {
      this.fit();
      this.#sizeSoon();
      if (this.pad) this.#padDraw();
    });
    this.resizeObs.observe(this.container);
  }

  /** The remote size follows the windows once they stop changing. */
  #sizeSoon() {
    clearTimeout(this.sizeTimer);
    this.sizeTimer = setTimeout(() => this.#checkSize(), 400);
  }

  /** Two fingers: pinch = zoom the picture, drag = pan when zoomed, otherwise scroll the remote window. */
  #twoFingers(t, e) {
    const [a, b] = [...t.pts.values()];
    const d = Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY);
    const mx = (a.clientX + b.clientX) / 2, my = (a.clientY + b.clientY) / 2;
    if (!t.pinch && Math.abs(d - t.d0) > 24) t.pinch = true;
    if (t.pinch) this.setZoom(t.z0 * d / t.d0, mx, my);
    if (this.zoom.z > 1) this.pan(mx - t.mx, my - t.my);
    else if (!t.pinch) this.#wheel(0, (t.my - my) * 2, e, this.touchpad ? this.pad?.at : null);
    t.mx = mx;
    t.my = my;
  }

  /** Zooms the picture around a point (CSS transform; the remote resolution does not change). */
  setZoom(z, cx, cy) {
    const zm = this.zoom, nz = Math.max(1, Math.min(4, z));
    const r = this.container.getBoundingClientRect();
    const bx = r.left + (r.width - this.canvas.offsetWidth) / 2, by = r.top + (r.height - this.canvas.offsetHeight) / 2;
    zm.x = cx - bx - (cx - bx - zm.x) * nz / zm.z;
    zm.y = cy - by - (cy - by - zm.y) * nz / zm.z;
    zm.z = nz;
    this.pan(0, 0);
  }

  pan(dx, dy) {
    const zm = this.zoom, w = this.canvas.offsetWidth, h = this.canvas.offsetHeight;
    zm.x = zm.z === 1 ? 0 : Math.min(0, Math.max(w * (1 - zm.z), zm.x + dx));
    zm.y = zm.z === 1 ? 0 : Math.min(0, Math.max(h * (1 - zm.z), zm.y + dy));
    this.canvas.style.transform = zm.z === 1 ? '' : `translate(${zm.x}px, ${zm.y}px) scale(${zm.z})`;
    if (this.pad) this.#padDraw();
  }

  /** Taps a key from the on-screen key panel; Ctrl, Alt, Shift and Win stay pressed until the next key. */
  tapKey(code) {
    if (MODIFIER.test(code)) {
      if (this.sticky.delete(code)) this.key(code, true);
      else { this.sticky.add(code); this.key(code, false); }
      return this.sticky.has(code);
    }
    this.key(code, false);
    this.key(code, true);
    this.#releaseSticky();
    return false;
  }

  #releaseSticky() {
    for (const c of this.sticky) this.key(c, true);
    this.sticky.clear();
    this.onSticky?.();
  }

  #wheel(dx, dy, e, at = null) {
    const p = at || this.#pos(e);
    if (!p) return;
    const [x, y] = p;
    this.wheel.x += dx * 1.2;
    this.wheel.y -= dy * 1.2;
    for (const [axis, flag] of [['y', 0x0200], ['x', 0x0400]]) {
      let v = Math.trunc(this.wheel[axis]);
      if (Math.abs(v) < 30) continue;
      v = Math.max(-255, Math.min(255, v));
      this.wheel[axis] -= v;
      this.#input(ev.mouse(flag | (v & 0x1ff), x, y));
    }
  }

  #keydown(e) {
    this.dead = false;
    if ((e.isComposing || e.keyCode === 229) && this.composing !== 'keys') return;
    // nothing to send them to (the session ended, or is not connected yet): Tab and Esc stay the page's, so the keyboard
    // alone can leave the remote screen for the page's buttons (before, they were held here)
    if (!this.token && (e.code === 'Tab' || e.code === 'Escape')) return;
    // (the locks recorded only when sent: a key before the session's token sent nothing, and they were never synced after it)
    const locks = (e.getModifierState('ScrollLock') ? 1 : 0) | (e.getModifierState('NumLock') ? 2 : 0) | (e.getModifierState('CapsLock') ? 4 : 0);
    if (locks !== this.locks && this.token && !['CapsLock', 'NumLock', 'ScrollLock'].includes(e.code)) {
      this.locks = locks;
      this.#input(ev.sync(locks));
    }
    if (e.code === 'Pause') { e.preventDefault(); ev.pause(false).concat(ev.pause(true)).forEach((x) => this.#input(x)); return; }
    if (SCANCODES[e.code]) {
      if (this.pasting) { e.preventDefault(); this.deferred.push([e.code, false]); return; }   // goes after the paste
      if (e.code === 'KeyV' && (e.ctrlKey || e.metaKey) && this.clipboard && !e.repeat) {
        // let the browser fire "paste" so the local clipboard reaches the server first
        this.pasting = true;
        this.pasteMeta = e.metaKey && !e.ctrlKey;
        this.deferred = [];
        this.pasteTimer = setTimeout(() => this.#pasteDone(), 300);
        return;
      }
      e.preventDefault();
      this.dead = e.key === 'Dead';
      this.#syncShift(e.shiftKey, e.code);
      this.#press(e.code);
    } else if (e.key && e.key.length === 1) {
      e.preventDefault();
      this.typeText(e.key);
    }
  }

  /** Keeps the remote Shift state in line with the event (virtual keyboards may omit the Shift key events). */
  #syncShift(shift, code) {
    if (code.startsWith('Shift')) return;
    const held = this.down.has('ShiftLeft') || this.down.has('ShiftRight');
    if (shift && !held) { this.down.add('ShiftLeft'); this.key('ShiftLeft', false); this.autoShift = true; }
    else if (!shift && held && this.autoShift) { this.down.delete('ShiftLeft'); this.key('ShiftLeft', true); this.autoShift = false; }
  }

  /** A key pressed; a modifier fixed from the key panel lasts until the next key. */
  #press(code) {
    this.down.add(code);
    this.key(code, false);
    if (this.sticky.size && !MODIFIER.test(code)) this.#releaseSticky();
  }

  /** A key released (Cmd after a Cmd+V stands for Ctrl, see #pasteDone); Shift added for one character goes with it. */
  #up(code) {
    if (code === this.cmd) { this.cmd = null; code = 'ControlLeft'; }
    if (!this.down.delete(code)) return;
    this.key(code, true);
    if (this.autoShift) { this.autoShift = false; if (this.down.delete('ShiftLeft')) this.key('ShiftLeft', true); }
  }

  /** The paste's Ctrl+V (ok: what was pasted is on the remote clipboard; else none), then the keys typed meanwhile. */
  #pasteDone(ok = true) {
    if (!this.pasting) return;
    this.pasting = false;
    clearTimeout(this.pasteTimer);
    const meta = this.pasteMeta && ['MetaLeft', 'MetaRight', 'OSLeft', 'OSRight'].find((c) => this.down.has(c));
    if (meta) {                                          // Cmd+V on a Mac: Ctrl takes the place of Win, pressed before Win
      this.key('ControlLeft', false);                    // is released so Windows opens neither Start nor Win+V
      this.key(meta, true);
      this.down.delete(meta);
      this.down.add('ControlLeft');
      this.cmd = meta;
    }
    if (ok) {
      this.key('KeyV', false);
      this.key('KeyV', true);
    }
    for (const [code, up] of this.deferred) if (up) this.#up(code); else this.#press(code);
    this.deferred = [];
  }

  releaseAll() {
    for (const code of this.down) this.key(code, true);
    this.down.clear();
    this.cmd = null;
    this.autoShift = false;
  }

  focus() { this.keyboard.focus({ preventScroll: true }); }

  #checkSize() {
    if (this.guest) return;                             // (a guest sees the desktop as the owner has it)
    // connecting: a window took another size meanwhile, checked once connected. Firefox goes to full screen with the click
    // on Connect, and the request had gone with the size of the window before it (before, that size stayed: the desktop
    // shown enlarged, with black margins, until the window changed again); with several screens, Firefox gives the other
    // screen's window the size of its screen just after it opens, and the request had gone with its first one, 400 x 300
    // (before, that monitor kept it until the server opened Display Control, a minute later in Windows 11)
    if (!this.sid) { if (this.worker) this.pendingLayout = true; return; }
    if (this.multi) { this.#checkMonitors(); return; }
    if (this.conn.resize !== 'dynamic' || this.softKeyboard) return;
    // the server has not said the desktop's size yet (Windows draws a session taken back a few seconds after it connects):
    // compared once it does. Before, the canvas's size of before connecting (1024 x 768) was compared, found different,
    // and, Display Control not open yet, the session was connected again 1.6 s after connecting, nearly every time: two
    // sessions opened for one, and the desktop seconds later
    if (!this.sized) { this.pendingLayout = true; return; }
    if (!this.#sizeOff()) return;
    const { w, h } = this.viewSize();
    if (this.disp) { this.#askedSize([{ w, h }]); this.#post([MSG.RESIZE, w & 0xff, w >> 8, h & 0xff, h >> 8]); }
    else {                                             // no display control channel: reconnect with the new size
      clearTimeout(this.reconnectTimer);                 // (if still different then: the server may have taken it meanwhile)
      this.reconnectTimer = setTimeout(() => { if (this.sid && !this.disp && this.#sizeOff()) this.#reconnectNow(); }, 1200);
    }
  }

  /** Whether the window's size is not the remote desktop's (one monitor). */
  #sizeOff() {
    const { w, h } = this.viewSize();
    return Math.abs(w - this.canvas.width) >= 4 || Math.abs(h - this.canvas.height) >= 4;
  }

  /**
   * Several screens: a monitor for each open window (#wanted), each one the size of the window that shows it with dynamic
   * resize, as one monitor follows its window (#checkSize). Before, they kept the size of the screens, with black margins in
   * windows that are not full screen. With Display Control it is applied without reconnecting (one monitor left: the plain
   * resize); the new layout is used once the server takes it.
   */
  #checkMonitors() {
    const next = this.#wanted();
    const same = (cur) => cur && next.length === cur.length && next.every((m, k) => m.i === cur[k].i && m.vx === cur[k].vx && m.vy === cur[k].vy
      && Math.abs(m.w - cur[k].w) < 4 && Math.abs(m.h - cur[k].h) < 4);
    if (same(this.mons) || (this.disp && same(this.nextMons))) return;   // as it is, or already asked for
    if (!this.disp) {                                  // no display control channel (yet): reconnect with the new monitors
      clearTimeout(this.reconnectTimer);                 // (taken from #wanted then; if it comes meanwhile, it is asked through it)
      this.reconnectTimer = setTimeout(() => { if (this.sid && !this.disp) this.#reconnectNow(); }, 1200);
      return;
    }
    this.nextMons = next;
    this.#askedSize(next);
    if (next.length === 1) { const { w, h } = next[0]; this.#post([MSG.RESIZE, w & 0xff, w >> 8, h & 0xff, h >> 8]); return; }
    const json = new TextEncoder().encode(JSON.stringify(next.map((m) => [m.vx, m.vy, m.w, m.h, m.primary ? 1 : 0])));
    const msg = new Uint8Array(json.length + 1);
    msg[0] = MSG.MONITORS;
    msg.set(json, 1);
    this.#post(msg);
  }

  /** The room for monitor i: the size of the window that shows it (null when none does yet). */
  #room(i) {
    const v = this.views.find((x) => x.mon === i);
    if (!v) return null;
    if (v === this.views[0]) return this.viewSize();
    const win = v.canvas.ownerDocument.defaultView;
    return { w: Math.max(200, Math.min(8192, Math.floor(win.innerWidth) & ~1)), h: Math.max(200, Math.min(8192, Math.floor(win.innerHeight))) };
  }

  /** The remote monitors now (their screens, sizes and places): the desktop surface and every window's canvas follow. */
  /** Whether the monitors $next are those of the layout in place (each the same screen, place and size). */
  #sameLayout(next) {
    return !!this.mons && this.mons.length === next.length
      && next.every((m, k) => ['i', 'vx', 'vy', 'w', 'h', 'primary'].every((p) => m[p] === this.mons[k][p]));
  }

  /**
   * The remote desktop's canvas, black, of a new size. RemoteApp: what it had is kept (a new size empties a canvas), moved by
   * dx, dy, where it now is. The server does not repaint its windows after a resize: it moves them copying from there (with it
   * gone, the window came back in mixed pieces).
   */
  #newSurface(w, h, dx = 0, dy = 0) {
    let keep = null;
    if (this.rail && this.surface.width && this.surface.height) {
      keep = newCanvas(this.surface.width, this.surface.height);
      keep.getContext('2d').drawImage(this.surface, 0, 0);
    }
    this.surface.width = w;
    this.surface.height = h;
    this.sctx.fillStyle = '#000';
    this.sctx.fillRect(0, 0, w, h);
    if (keep) this.sctx.drawImage(keep, dx, dy);
    this.#desk();
  }

  #setLayout(next) {
    const [l, t, r, b] = layoutBox(next), [ox, oy] = this.#railOffset();
    this.mons = next.map((m) => ({ ...m, x: m.vx - l, y: m.vy - t }));
    const [nx, ny] = this.#railOffset();
    this.#newSurface(r - l, b - t, nx - ox, ny - oy);
    for (const v of this.views) {
      const m = this.mons.find((x) => x.i === v.mon);
      if (!m) { Object.assign(v, { x: null, y: null }); continue; }   // its monitor not there (yet)
      Object.assign(v, { x: m.x, y: m.y });
      v.canvas.width = m.w;
      v.canvas.height = m.h;
      v.fit?.();
    }
    this.fit();
    if (this.rail) this.#railAgain();
  }

  #reconnectNow() {
    this.ended = { end: 'resize' };
    this.attempt = 0;
    this.#post([MSG.QUIT]);
    this.worker?.postMessage({ cmd: 'stop' });
  }
}
