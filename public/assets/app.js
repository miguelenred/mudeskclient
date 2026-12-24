// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// MuDeskClient web interface.
'use strict';

import { t, setLang, getLang, browserLang, LANGS } from './i18n.js';
import { qrSvg } from './qr.js';
import { checkDataFolder } from './datacheck.js';
import { fmtSize } from './gfx.js';
import { RdpSession, sealPassword } from './session.js';
import { ClipboardBridge } from './clipboard.js';
import { AudioPlayer } from './audio.js';
import { canMakeVideo, recordingVideo, videoEstimate } from './recvideo.js';
import { loadPageVideo } from './pagerec.js';
import { MicCapture } from './mic.js';
import { CamCapture } from './camera.js';
import { LocalFolder } from './localdrive.js';
import { crc32, zipBlob } from './zip.js';
import { keyboardRows } from './osk.js';
import { RDP_MAX, decodeRdp, encodeRdp, parseRdp, toRdp } from './rdpfile.js';

const app = document.getElementById('app');
let S = null;              // server state (csrf, user...)
let loginName = '';

// ------------------------------------------------------------------ helpers

const ICONS = {
  monitor: 'M3 4h18v12H3zM8 20h8M12 16v4',
  plus: 'M12 5v14M5 12h14',
  edit: 'M4 20h4L19 9l-4-4L4 16zM14 6l4 4',
  trash: 'M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13',
  play: 'M7 4l13 8-13 8z',
  full: 'M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5',
  keyboard: 'M2 6h20v12H2zM6 10h0M10 10h0M14 10h0M18 10h0M7 14h10',
  clip: 'M9 4h6v3H9zM7 5H5v16h14V5h-2',
  folder: 'M3 6h6l2 2h10v11H3z',
  power: 'M12 3v8M6.3 6.3a8 8 0 1 0 11.4 0',
  win: 'M3 5l8-1v7H3zM13 4l8-1v8h-8zM3 13h8v7l-8-1zM13 13h8v8l-8-1z',
  lock: 'M6 11h12v9H6zM8 11V7a4 4 0 0 1 8 0v4',
  up: 'M6 15l6-6 6 6',
  down: 'M6 9l6 6 6-6',
  x: 'M6 6l12 12M18 6L6 18',
  move: 'M12 3v18M3 12h18M9 6l3-3 3 3M9 18l3 3 3-3M6 9l-3 3 3 3M18 9l3 3-3 3',
  grip: 'M9 6h0M15 6h0M9 12h0M15 12h0M9 18h0M15 18h0',
  upload: 'M12 16V4M7 9l5-5 5 5M4 20h16',
  download: 'M12 4v12M7 11l5 5 5-5M4 20h16',
  refresh: 'M20 12a8 8 0 1 1-2.3-5.6M20 4v5h-5',
  file: 'M6 3h8l4 4v14H6zM14 3v4h4',
  sound: 'M4 9h4l5-4v14l-5-4H4zM16 9a4 4 0 0 1 0 6M18.5 6.5a8 8 0 0 1 0 11',
  mute: 'M4 9h4l5-4v14l-5-4H4zM17 9l5 6M22 9l-5 6',
  keys: 'M3 7h4v4H3zM10 7h4v4h-4zM17 7h4v4h-4zM3 14h18v4H3z',
  info: 'M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18zM12 11v6M12 7.5v.5',
  right: 'M9 6l6 6-6 6',
  home: 'M3 11l9-7 9 7M5 9.5V20h5v-6h4v6h5V9.5',
  arrowUp: 'M12 19V5M6 11l6-6 6 6',
  folderPlus: 'M3 6h6l2 2h10v11H3zM12 11v5M9.5 13.5h5',
  folderUp: 'M3 6h6l2 2h10v11H3zM12 16.5V11M9.5 13.5L12 11l2.5 2.5',
  rows: 'M4 6h16M4 12h16M4 18h16',
  grid: 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z',
  check: 'M4 12l5 5L20 6',
  camera: 'M4 8h3l2-3h6l2 3h3v11H4zM12 16.5a3.5 3.5 0 1 0 0-7a3.5 3.5 0 0 0 0 7z',
  mic: 'M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3zM5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21M8.5 21h7',
  crop: 'M6 2v14a2 2 0 0 0 2 2h14M2 6h14a2 2 0 0 1 2 2v14',
  copy: 'M9 9h11v11H9zM5 15H4V4h11v1',
  pause: 'M8 5v14M16 5v14',
  share: 'M18 8a3 3 0 1 0 0-6a3 3 0 0 0 0 6zM6 15a3 3 0 1 0 0-6a3 3 0 0 0 0 6zM18 22a3 3 0 1 0 0-6a3 3 0 0 0 0 6zM8.6 13.5l6.8 4M15.4 6.5l-6.8 4',
  eye: 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12zM12 15a3 3 0 1 0 0-6a3 3 0 0 0 0 6z',
  rec: 'M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18zM12 9a3 3 0 1 0 0 6a3 3 0 0 0 0-6z',
  stop: 'M7 7h10v10H7z',
  zap: 'M13 2L4 14h7l-1 8 9-12h-7z',
  zapoff: 'M13 2L4 14h7l-1 8 9-12h-7zM3 3l18 18',
  touchpad: 'M3 4h18v16H3zM3 15h18M12 15v5',
};
const icon = (name) => {
  const s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  s.setAttribute('viewBox', '0 0 24 24');
  s.setAttribute('class', 'ico');
  s.setAttribute('fill', 'none');
  s.setAttribute('stroke', 'currentColor');
  s.setAttribute('stroke-width', '2');
  s.setAttribute('stroke-linecap', 'round');
  s.setAttribute('stroke-linejoin', 'round');
  const p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
  p.setAttribute('d', ICONS[name]);
  s.append(p);
  return s;
};

function h(tag, attrs = {}, ...children) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v === null || v === undefined || v === false) continue;
    if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else if (k === 'class') el.className = v;
    else if (k === 'value') el.value = v;
    else if (k === 'style') el.style.cssText = v;
    else if (k === 'checked' || k === 'selected' || k === 'disabled') el[k] = true;
    else el.setAttribute(k, v === true ? '' : v);
  }
  for (const c of children.flat(9)) if (c !== null && c !== undefined && c !== false) el.append(c instanceof Node ? c : String(c));
  return el;
}
/** replaceChildren with the same child rules as h() (arrays flattened, false/null skipped). */
const fill = (el, ...children) => el.replaceChildren(...children.flat(9).filter((c) => c !== null && c !== undefined && c !== false));
const btn = (label, onclick, cls = '', ic = null, title = null) =>
  h('button', { type: 'button', class: 'btn ' + cls, onclick, title }, ic && icon(ic), label);
/** A certificate's fingerprint to compare by eye: upper case, in groups of four. */
const fingerprint = (hex) => String(hex || '').toUpperCase().replace(/(.{4})(?=.)/g, '$1 ');
const field = (label, input, hint = null) => h('label', { class: 'field' }, h('span', {}, label), input, hint && h('small', { class: 'muted' }, hint));
/** $fn at each click, touch or key in $el, for a page to play sound (touch screens let it from pointerup / touchend, not pointerdown) */
const onGesture = (el, fn, signal) => { for (const type of ['pointerdown', 'pointerup', 'touchend', 'keydown']) el.addEventListener(type, fn, { capture: true, signal }); };
const check = (label, attrs) => h('label', { class: 'check' }, h('input', { type: 'checkbox', ...attrs }), label);
/**
 * A redirection the user cannot turn on (Connections::max on the server): off in an administrator's connection, or in a user's
 * own one when the user may not make connections. Shown unticked and disabled, with why on hover.
 */
const capped = (c, k) => (c.max ? c.max[k] === false : S.user.create_conns === false && !c.managed && !c.occasional && !!c.id && !c[k]);
const redirect = (c, k, label) => check(label, { name: k, checked: !!c[k] && !capped(c, k), disabled: capped(c, k), title: capped(c, k) ? t('redirect_off') : null });
const select = (name, options, value) =>
  h('select', { name }, Object.entries(options).map(([v, l]) => h('option', { value: v, selected: String(v) === String(value) }, l)));
/**
 * Quality indicator of the session toolbar, always 29 characters (monospace): the toolbar does not change width. A latency
 * not known (ms null: through the WebSocket service nothing answers the input) is a dash, not 0.
 */
const statsText = (fps, ms, kbs) => {
  const pad = (v, n) => String(v).padStart(n);
  const rate = kbs < 999.5 ? pad(Math.round(kbs), 4) + ' KB/s' : pad((kbs / 1024).toFixed(kbs < 10189 ? 1 : 0), 4) + ' MB/s';
  return `${pad(Math.min(999, Math.round(fps)), 3)} fps · ${pad(ms === null ? '–' : Math.min(9999, Math.round(ms)), 4)} ms · ${rate}`;
};
const fmtDate = (s) => s ? new Date(s).toLocaleString(getLang()) : t('never');

/** The corner where notices appear (read out by screen readers). */
/** Where notices and dialogs go: in full screen only that element is shown. */
const front = () => document.fullscreenElement || document.body;
const toastBox = () => {
  const box = document.querySelector('.toasts') || h('div', { class: 'toasts', 'aria-live': 'polite' });
  if (box.parentNode !== front()) front().appendChild(box);
  return box;
};
function toast(msg, err = false, ms = 0) {
  const el = h('div', { class: 'toast' + (err ? ' err' : '') }, msg);
  toastBox().append(el);
  setTimeout(() => el.remove(), ms || (err ? 6000 : 3000));
  return el;
}
/** Error line of a form, announced when it changes. */
const errBox = () => h('div', { class: 'error', role: 'alert' });
/** Saves a Blob as a download and frees it afterwards. */
const saveBlob = (blob, name) => {
  const url = URL.createObjectURL(blob);
  Object.assign(document.createElement('a'), { href: url, download: name }).click();
  setTimeout(() => URL.revokeObjectURL(url), 5000);
};
const errText = (code) => t('e_' + code) !== 'e_' + code ? t('e_' + code) : t('e_generic', code);

class ApiError extends Error {}

/**
 * fetch; a request that got no answer at all (no network, the server down) said in the page's language. Before, the browser's
 * own words in English ("Failed to fetch", "NetworkError when attempting to fetch resource.", "Load failed"). One stopped by
 * its signal (AbortError) stays as it is.
 */
const reach = (url, o) => fetch(url, o).catch((e) => { throw e?.name === 'AbortError' ? e : new Error(t('r_network'), { cause: e }); });

/** The fingerprint of this page's files (index.php); the gateway's, newer after an update, makes it offer to reload. */
const BUILD = document.documentElement.dataset?.build || '';
let updateShown = false;
function checkBuild(build) {
  if (!build || !BUILD || build === BUILD || updateShown) return;
  updateShown = true;
  const bar = h('div', { class: 'update-bar', role: 'status' }, h('span', {}, t('update_ready')),
    btn(t('update_reload'), () => location.reload(), 'small primary', 'refresh'), btn('', () => bar.remove(), 'small', 'x', t('close')));
  document.body.append(bar);
}

async function api(action, data = {}) {
  const r = await reach('api.php', {
    method: 'POST', cache: 'no-store',
    headers: { 'Content-Type': 'application/json', 'X-CSRF': S?.csrf || '' },
    body: JSON.stringify({ action, ...data }),
  });
  const j = await r.json().catch(() => ({ error: 'internal' }));
  if ('setup' in j) { S = j; applyLang(); sessionState(); checkBuild(j.build); }   // e.g. after signing in: the language saved in the profile
  if (j.error) {
    // the session ended while signed in: said in a window, then the sign-in screen
    if ((j.error === 'auth' || j.error === 'csrf') && action !== 'login' && S?.user) { sessionEnded(j.reason); throw new ApiError(j.error); }
    // a step pending (password change, a second factor the administrator has just required): the screen that asks for it
    if ((j.error === 'auth' && action !== 'login') || j.error === 'pending') { await loadState(); render(); }
    throw new ApiError(j.error);
  }
  touched();
  return j;
}

/** Runs an action and shows errors as toast; returns undefined on error. */
async function attempt(fn, errBox = null) {
  try {
    if (errBox) errBox.textContent = '';
    return await fn();
  } catch (e) {
    if (ending && e instanceof ApiError && (e.message === 'auth' || e.message === 'csrf')) return;   // the window that says so is up
    const msg = e instanceof ApiError ? errText(e.message) : String(e.message || e);
    if (errBox) errBox.textContent = msg; else toast(msg, true);
  }
}

function modal(title, body, actions) {
  return new Promise((resolve) => {
    const before = document.activeElement;
    const close = (v) => { back.remove(); before?.focus?.(); resolve(v); };
    // its content scrolls between the title and the buttons, always in sight (app.css)
    const dialog = h('div', { class: 'modal', role: 'dialog', 'aria-modal': 'true', 'aria-label': title, tabindex: -1 }, h('h2', {}, title),
      h('div', { class: 'modal-body' }, body), h('div', { class: 'row end modal-foot' }, actions(close)));
    const back = h('div', { class: 'modal-back', onclick: (e) => e.target === back && close(null), onkeydown: (e) => e.key === 'Escape' && !e.isComposing && close(null) }, dialog);
    front().append(back);
    ([...back.querySelectorAll('input,select,textarea')].find((x) => !x.disabled) || dialog).focus();   // (not a disabled one: the focus stayed behind it)
  });
}
const confirmDialog = (text) => modal(text, '', (close) => [btn(t('cancel'), () => close(false)), btn(t('yes'), () => close(true), 'primary')]);
const formData = (form) => Object.fromEntries(new FormData(form).entries());

/**
 * The optional WebSocket service (S.ws: its path, see tools/ws-server.php): tried once in the background; sessions use it
 * when it answered (WS.ok), else HTTP, as always. A promise of whether it answered.
 */
const WS = { ok: false, tried: null };
function probeWs(again = false) {
  if (again) WS.tried = null;                            // (the administrator's indicator, clicked: tried anew)
  if (WS.tried) return WS.tried;
  if (!S?.ws || typeof WebSocket !== 'function') return Promise.resolve(false);
  WS.tried = new Promise((resolve) => {
    let s = null, done = false;
    const end = (ok) => { if (done) return; done = true; WS.ok = ok; try { s?.close(); } catch { /* (closed) */ } resolve(ok); };
    try { s = new WebSocket(new URL(S.ws, location.href).href.replace(/^http/, 'ws')); } catch { end(false); return; }
    s.onopen = () => end(true);
    s.onerror = s.onclose = () => end(false);
    setTimeout(() => end(false), 2000);
  });
  return WS.tried;
}

/**
 * Administrators: whether this browser's sessions go through the WebSocket service, at the top of every page, with why not
 * when they do not (turned off in config.php, a browser without WebSocket, or the service not answering at its path: not
 * running, or the web server not passing that path to it), from the same check the sessions use. Its text on hover and
 * focus, read out by screen readers, and on a click or a tap (no hover on touch screens), which checks again.
 */
function wsBadge() {
  const b = h('button', { type: 'button', class: 'ws-badge checking' });
  const show = (state) => {
    const why = state === 'on' ? t('ws_badge_on') : state === 'checking' ? t('ws_badge_checking')
      : !S.ws ? t('ws_badge_config') : typeof WebSocket !== 'function' ? t('ws_badge_browser') : t('ws_badge_down', new URL(S.ws, location.href).pathname);
    b.className = 'ws-badge ' + (state === 'on' ? 'on' : state === 'checking' ? 'checking' : 'off');
    b.setAttribute('title', why);
    b.setAttribute('aria-label', why);
    fill(b, icon(state === 'off' ? 'zapoff' : 'zap'));
    return why;
  };
  const check = (again) => { show('checking'); return probeWs(again).then((ok) => show(ok ? 'on' : 'off')); };
  b.addEventListener('click', () => check(true).then((why) => toast(why, false, 8000)));
  check(false);                                          // (the page's own check, already under way or done)
  return b;
}

/**
 * The gateway for native clients (S.rdg: on, its hours): whether its path, fixed at the root of the address its .rdp files
 * give (S.rdg_at: gateway_url's or public_url's, else this page's own, on gateway_tls's port with it; another one than this
 * page's is allowed by the page's policy, Http::csp) by the protocol (/remoteDesktopGateway/), reaches the WebSocket service
 * from here, as the Remote Desktop client of this computer will reach it: the service answers the page's check there and
 * closes. Tried once.
 */
const RDG = { tried: null };
function probeRdg() {
  if (RDG.tried) return RDG.tried;
  if (!S?.rdg || !S.rdg_at || typeof WebSocket !== 'function') return Promise.resolve(false);
  // an IPv6 address cannot be named in the page's policy: another one than this page's cannot be checked from here, and the
  // file is offered all the same (as without WebSocket). Before, the policy refused the check and the page said the path
  // did not reach the service
  if (S.rdg_at.startsWith('[') && S.rdg_at !== location.host) return Promise.resolve(true);
  RDG.tried = new Promise((resolve) => {
    let s = null, done = false;
    const end = (ok) => { if (done) return; done = true; try { s?.close(); } catch { /* (closed) */ } resolve(ok); };
    try { s = new WebSocket(`wss://${S.rdg_at}/remoteDesktopGateway/`); } catch { end(false); return; }
    s.onopen = () => end(true);
    s.onerror = s.onclose = () => end(false);
    setTimeout(() => end(false), 3000);
  });
  return RDG.tried;
}

/**
 * A connection the administrator marked for the native Remote Desktop client: its button, which downloads an .rdp file of
 * one use (a new identifier each time), and the button of its advantages and disadvantages, which always opens. Without the
 * WebSocket service, or with its path not reaching it, the first is shown disabled (never hidden), with why on hover, on
 * focus and on a click or tap (no hover on touch screens), from the page's own checks.
 */
function rdgActions(c) {
  const open = btn('', () => {}, 'small', 'win', t('rdg_open'));
  const say = (why) => {
    open.setAttribute('aria-disabled', why ? 'true' : 'false');
    open.classList.toggle('off', !!why);
    open.setAttribute('title', why || t('rdg_open'));
    open.setAttribute('aria-label', why || t('rdg_open'));
  };
  say(t('rdg_checking'));
  // (a browser without WebSocket cannot check the path: the file is offered all the same; without HTTPS or an address, never)
  const check = typeof WebSocket !== 'function' ? Promise.resolve([true, true]) : Promise.all([probeWs(), probeRdg()]);
  check.then(([ws, rdg]) => say(!S.rdg_at ? t(S.rdg_why === 'https' ? 'rdg_off_https' : 'e_rdg_host') : !S.ws ? t('rdg_off_config')
    : !ws ? t('rdg_off_down', new URL(S.ws, location.href).pathname) : !rdg ? t('rdg_off_path', S.rdg_at) : ''));
  open.addEventListener('click', () => {
    if (open.getAttribute('aria-disabled') === 'true') {
      toast(open.getAttribute('title'), false, 8000);
      return;
    }
    attempt(async () => {
      const r = await api('conns.rdg', { id: c.id });
      saveBlob(new Blob([encodeRdp(r.lines.join('\r\n') + '\r\n')], { type: 'application/x-rdp' }), (c.name || c.host).replace(/[\\/:*?"<>|]+/g, '_') + '.rdp');
      toast(t('rdg_saved', new Date(r.until * 1000).toLocaleString(getLang(), { dateStyle: 'short', timeStyle: 'short' })), false, 8000);
    });
  });
  return [open, infoBtn(rdgInfo, t('rdg_info'))];
}

/** What the native client through the gateway gains, loses and keeps, against MuDeskClient in the browser. */
function rdgInfo() {
  const list = (k) => h('ul', {}, t(k).split('\n').map((x) => h('li', {}, x)));
  modal(t('rdg_info_title'), h('div', { class: 'rdg-info' },
    // (one hour in its own words: before, "the next 1 hours")
    h('p', {}, t('rdg_info_intro', (S.rdg || 4) === 1 ? t('rdg_within_one') : t('rdg_within', S.rdg || 4))),
    h('h3', {}, t('rdg_gain_h')), list('rdg_gain'),
    h('h3', {}, t('rdg_lose_h')), list('rdg_lose'),
    h('h3', {}, t('rdg_keep_h')), list('rdg_keep'),
    h('h3', {}, t('rdg_cons_h')), list('rdg_cons')),
  (close) => [btn(t('close'), () => close(true), 'primary')]);
}

async function loadState() {
  const j = await (await fetch('api.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{"action":"state"}' })).json()
    .catch(() => ({ error: 'internal' }));
  if (j.error) throw new ApiError(j.error);   // the server cannot start (data folder, HTTPS, IP not allowed...)
  // the server takes this page for HTTPS and it came over plain HTTP (a proxy in front that serves both): no sign-in shown,
  // whose password would go in clear (and the session's cookie, only for HTTPS, would not be kept)
  if (j.https && !window.isSecureContext) throw new ApiError('https');
  S = j;
  checkBuild(j.build);
  applyLang();
  sessionState();
}

// ------------------------------------------------------------------ the web session ending

// The gateway closes a session after its idle time-out or 12 hours, but the page only learnt it at its next request, and
// then showed the sign-in screen with no word. Now, when the session should be over, the page asks the gateway (a question
// that is not activity, or it would keep the session open: another window may have used it meanwhile) and, closed, says so
// in a window; any request refused for it does the same. OK takes to the sign-in screen, and back here once signed in.
let lastSeen = 0, sessionEnds = 0, expiryTimer = 0, ending = false;
let currentRdp = null, forgetRdp = null;   // the remote session of this page, in any state, and how to forget its secrets
/** Ends this page's remote session (its view left, signed out, or another one opened) with what its view added to the window. */
function endRdp() {
  currentRdp?.stop();
  currentRdp?.leave?.abort();
  currentRdp?.dispose?.();
  forgetRdp?.();
  currentRdp = forgetRdp = null;
  closeScreens();                          // (before, they stayed open with the last picture after signing out in another tab)
}
// the windows of the other screens of that session: they close with this page (its tab closed or reloaded), as they do
// when the session ends. Before, closing the tab left them open, showing nothing
let screenWindows = [];
const closeScreens = () => screenWindows.splice(0).forEach((w) => { try { w.close(); } catch { /* already gone */ } });
addEventListener('pagehide', closeScreens);
/** An error that only says the session has ended (its window says so: no notice beside it). */
const gone = (e) => ending || (e instanceof ApiError && (e.message === 'auth' || e.message === 'csrf'));
/** The other tabs of this browser: signed out in one, the others end their remote sessions and say so. */
const tabs = typeof BroadcastChannel === 'function' ? new BroadcastChannel('mudesk') : null;
if (tabs) tabs.onmessage = (e) => { if (e.data === 'logout' && S?.user) sessionEnded('logout'); };
/**
 * Signed out or the session ended: the remote session of this page ends whatever its state (connecting, reconnecting), and
 * what the account left in the page goes: uploads still queued (they would land in the next account's folder), the folder
 * tree, a drag, the user name of the sign-in form, the remote password typed for the session.
 */
function signedOut() {
  clearTimeout(expiryTimer);
  endRdp();
  UP.jobs = [];
  UP.ctrl?.abort();
  Object.assign(FX, { open: new Set(['']), kids: new Map(), reload: null, root: null });
  fxDrag = null;
  loginName = '';
}
/** The gateway answered a request of this page: the idle time-out starts again. */
function touched() {
  lastSeen = Date.now();
  watchSession();
}
/** A new state from the gateway (signed in or not): when its session ends at the latest. */
function sessionState() {
  lastSeen = Date.now();
  sessionEnds = S?.session ? lastSeen + S.session.max * 1000 : 0;
  watchSession();
}
/** Asks the gateway when the session should end, if it has not ended before. */
function watchSession() {
  clearTimeout(expiryTimer);
  if (!S?.user || !S.session || ending) return;
  expiryTimer = setTimeout(checkSession, Math.max(1000, Math.min(lastSeen + S.session.idle * 1000, sessionEnds) - Date.now() + 2000));
}
async function checkSession() {
  const later = (ms) => { clearTimeout(expiryTimer); expiryTimer = setTimeout(checkSession, ms); };   // (one chain only)
  if (!S?.user || ending) return;
  // (also with a remote session connected here: the web session ends it; an active one keeps the web session open)
  const r = await fetch('api.php', { method: 'POST', cache: 'no-store', headers: { 'Content-Type': 'application/json', 'X-CSRF': S.csrf }, body: '{"action":"session.left"}' })
    .then((x) => x.json(), () => null).catch(() => null);
  if (r?.error === 'auth' || r?.error === 'csrf') return sessionEnded(r.reason || (Date.now() >= sessionEnds ? 'max_duration' : 'idle'));
  if (!r || r.error || !(r.left > 0)) return later(60000);   // the gateway out of reach: asked again later
  later(r.left * 1000 + 2000);                            // still open (used from another window): when it would end now
}
/** The session has ended: a window says why; OK (or closing it) shows the sign-in screen. */
async function sessionEnded(reason) {
  if (ending) return;
  ending = true;
  signedOut();
  document.querySelector('.session')?.remove();          // (the last picture, seen behind the window until OK was pressed)
  closeMenu();
  navigator.keyboard?.unlock?.();
  if (document.fullscreenElement) await document.exitFullscreen?.().catch(() => {});   // the window must be seen
  const why = { idle: t('session_idle', Math.round((S?.session?.idle || 1800) / 60)), max_duration: t('session_max'),
    password_changed: t('session_password'), user_disabled: t('session_disabled'), user_deleted: t('session_disabled'),
    other_browser: t('session_security'), logout: t('session_logout'), reauth: t('session_reauth') }[reason] || t('session_ended');
  await modal(t('session_title'), h('p', {}, why), (close) => [btn(t('accept'), () => close(true), 'primary')]);
  document.body.querySelectorAll('.modal-back').forEach((m) => m.remove());   // what was open behind it
  ending = false;
  await loadState().catch(() => { S = { ...S, user: null }; });
  render();
}
/** This tab's storage, or nothing when the browser blocks it (it threw and the page did not start). */
const tabPref = (k, v) => { try { return v === undefined ? sessionStorage.getItem(k) : sessionStorage.setItem(k, v); } catch { return null; } };
/** The profile's language, else the one picked on the sign-in screen, else the browser's. */
const applyLang = () => setLang(S.user?.lang || tabPref('mudesk-lang') || browserLang());

// ------------------------------------------------------------------ routing

window.addEventListener('hashchange', () => render());

function route() {
  const parts = location.hash.replace(/^#\/?/, '').split('/');
  return { view: parts[0] || 'conns', arg: parts.slice(1).join('/') };
}


/** The administrator requires a second factor and the user has none yet: only the profile, to add one. */
const needSecond = () => S.user.totp_required && !S.user.totp && !S.user.passkeys.length;

let recFrom = '';
function render() {
  const r = route();
  if (!S) return;
  if (r.view === 'watch') return viewWatch(r.arg);       // a session shared with a link: no account needed
  // the session's view left by its address (Back, a link, a typed address): the remote session ends, instead of staying
  // connected where nobody sees it until the next session or signing out
  if (r.view !== 's' && currentRdp) endRdp();
  if (S.setup) return authScreen(viewSetup());
  if (!S.user) return authScreen(S.second ? viewSecond() : viewLogin());
  // back from the provider with an error while signed in (linking the account from the profile: cancelled there, a domain not
  // allowed, the flow expired): said in the profile, once (before, only the sign-in screen said it: lost here)
  const ssoErr = new URLSearchParams(location.search).get('oidc_error');
  const toProfile = !!ssoErr && !!S.user.oidc_link;      // (where it was asked: the account can still be linked)
  if (ssoErr) {
    history.replaceState(null, '', location.pathname + (toProfile ? '#/profile' : location.hash));
    setTimeout(() => toast(oidcErrText(ssoErr), true, 10000), 0);
  }
  if (S.user.must_change) return authScreen(viewForcePassword());
  if (r.view === 's' && !needSecond() && !toProfile) return viewSession(r.arg);
  if (r.view === 'rec' && !needSecond() && !toProfile) return viewRecording(r.arg);   // (the gateway gives each user only what they may watch)
  recFrom = location.hash;                               // where a recording's player goes back to
  const views = { conns: viewConns, files: viewFiles, recordings: viewMyRecordings, profile: viewProfile, admin: viewAdmin };
  // (the administration's address typed by a user without it: their connections, not its empty tabs)
  const mine = views[r.view] && (r.view !== 'admin' || ['admin', 'auditor'].includes(S.user.role));
  const view = needSecond() || toProfile ? 'profile' : (mine ? r.view : 'conns');
  layout(view, views[view](r.arg));
}

function authScreen(content) {
  fill(app, h('div', { class: 'center' }, h('div', { class: 'auth' },
    h('div', { class: 'brand' }, h('img', { src: 'assets/icon.svg', alt: '' }), t('app')), content)));
  app.querySelector('input')?.focus();
}

function layout(active, content) {
  const nav = [['conns', t('nav_conns')], ['files', t('nav_files')], ['profile', t('nav_profile')]];
  // their own recordings, for every user (an administrator too: theirs here, every one in the administration)
  nav.splice(2, 0, ['recordings', t('recordings')]);
  if (S.user.role === 'admin' || S.user.role === 'auditor') nav.push(['admin', t('nav_admin')]);   // an auditor: the audit and sessions
  const admin = S.user.role === 'admin' && active === 'admin';
  const langSel = select('lang', LANGS, getLang());              // saved in the profile, like the choice made there
  Object.assign(langSel, { title: t('language'), ariaLabel: t('language') });
  langSel.addEventListener('change', () => attempt(async () => { await api('profile.lang', { lang: langSel.value }); setLang(langSel.value); render(); }));
  fill(app,
    h('header', { class: 'top' },
      h('a', { class: 'brand', href: '#/conns' }, h('img', { src: 'assets/icon.svg', alt: '' }), t('app')),
      h('nav', {}, nav.map(([k, l]) => h('a', { href: '#/' + k, class: k === active ? 'active' : '' }, l))),
      h('span', { class: 'spacer' }),
      S.user.role === 'admin' && wsBadge(),
      langSel,
      h('span', { class: 'muted small' }, S.user.username),
      btn(t('logout'), () => attempt(async () => {
        signedOut();
        tabs?.postMessage('logout');                     // the other tabs of this browser: their remote sessions end too
        await api('logout');
        location.hash = '';
        render();
      }), 'small')),
    h('main', { class: 'page' }, previousNotice(), admin && S.user.targets_all && h('p', { class: 'warn banner' }, t('targets_all_warn')),
      admin && S.user.check_php && h('p', { class: 'error banner' }, t('check_php_left')),   // (tools/check.php copied there)
      admin && S.user.proxy_undeclared && h('p', { class: 'warn banner' }, t('proxy_undeclared_warn')),   // (Http::undeclaredProxy)
      admin && S.user.proxy_unvouched && h('p', { class: 'warn banner' }, t('proxy_unvouched_warn')), content),   // (Http::unvouchedProxy)
    h('footer', { class: 'project small' }, h('a', { href: 'https://miguelenred.es/mudeskclient', target: '_blank', rel: 'noopener' }, 'miguelenred.es/mudeskclient')));
}

/** After signing in, until closed, only when there were some: the failed attempts with this user name since the last sign-in. */
function previousNotice() {
  const p = S.previous;
  if (!p?.failures || !p.failed) return null;
  const box = h('div', { class: 'banner row warn', role: 'status' },
    h('span', { class: 'spacer' }, t(p.partial ? 'prev_failures_partial' : p.failures === 1 ? 'prev_failure' : 'prev_failures', p.failures, fmtDate(p.failed.t), p.failed.ip)),
    btn('', () => { S.previous = null; box.remove(); }, 'small', 'x', t('close')));
  return box;
}

// ------------------------------------------------------------------ auth views

// ---- the first run, guided: the setup code, then the server checked (by itself and from this browser), then the
// administrator; the checks are the server's and need the code (api.php setup.*, MuDesk\Setup) ----

function viewSetup() {
  const err = errBox(), out = h('div', {});
  const ask = h('form', {
    onsubmit: (e) => {
      e.preventDefault();
      const code = formData(ask).setup_code.trim();
      attempt(async () => { const r = await api('setup.check', { setup_code: code }); ask.remove(); fill(out, setupChecks(code, r.checks, out)); }, err);
    },
  },
  h('p', { class: 'muted' }, t('setup_intro')),
  field(t('setup_code'), h('input', { name: 'setup_code', required: true, autocomplete: 'off', spellcheck: 'false' }), t('setup_code_help')),
  err, h('button', { class: 'btn primary', style: 'width:100%' }, t('setup_check')));
  return h('div', { class: 'setup' }, h('h1', {}, t('setup_title')), ask, out);
}

/** What to do about check k (chk_...) in its state: its text for that state (k_warn, k_fail), else its one fix (k_fix). */
const setupFix = (k, state) => (t(k + '_' + state) !== k + '_' + state ? t(k + '_' + state) : t(k + '_fix'));

/** One line of the checks: its state (ok, warn, fail, info: optional, or running), what it is, what was found, and what to do when not ok. */
function setupRow(state, title, value, fix) {
  return h('li', { class: 'setup-check ' + state }, icon(state === 'ok' ? 'check' : state === 'fail' ? 'x' : state === 'warn' ? 'info' : 'refresh'),
    h('div', {}, h('b', {}, title), value ? h('span', { class: 'muted' }, ' · ' + value) : null, ['warn', 'fail', 'info'].includes(state) ? h('small', {}, fix) : null));
}

/** The server's checks, then the two only a browser can make (a long request, requests at once), a remote computer if asked. */
function setupChecks(code, checks, out) {
  const list = h('ul', { class: 'setup-checks' }, ...checks.map((c) => setupRow(c.state, t('chk_' + c.id), c.value, setupFix('chk_' + c.id, c.state))));
  let stream = setupRow('run', t('chk_stream'), t('setup_running')), procs = setupRow('run', t('chk_procs'), t('setup_waiting'));
  list.append(stream, procs);
  const note = h('p', { class: 'warn' }), rdpOut = h('p', { class: 'muted' });
  let limit = 0, fails = checks.filter((c) => c.state === 'fail').length;
  const next = btn(t('setup_continue'), () => fill(out, setupAdmin(code, limit)), 'primary');
  next.disabled = true;
  (async () => {
    const s = await setupStream(code);
    stream.replaceWith(stream = setupRow(s.state, t('chk_stream'), s.value, t('chk_stream_fix')));
    procs.replaceWith(procs = setupRow('run', t('chk_procs'), t('setup_running')));
    const p = await setupProcs(code);
    procs.replaceWith(procs = setupRow(p.state, t('chk_procs'), p.value, t('chk_procs_fix')));
    limit = p.limit;
    fails += (s.state === 'fail') + (p.state === 'fail');
    const ws = await probeWs();                          // (optional: none is no fault, its advantages said)
    list.append(setupRow(ws ? 'ok' : 'info', t('chk_websocket'), ws ? t('setup_ws_on') : '', t('chk_websocket_info')));
    note.textContent = fails ? t('setup_fails') : '';
    next.disabled = false;
  })();
  const rdp = h('form', {
    class: 'row',
    onsubmit: (e) => {
      e.preventDefault();
      const d = formData(rdp);
      rdpOut.textContent = t('setup_running');
      attempt(async () => {
        const r = await api('setup.rdp', { setup_code: code, host: d.host.trim(), port: +d.port || 3389 });
        rdpOut.textContent = r.ok ? t('setup_rdp_ok', t('setup_proto_' + r.protocol), r.ms, r.tls ? ` (${r.tls}${r.cn ? ', ' + r.cn : ''})` : '')
          : t('setup_rdp_' + r.problem);
      }, rdpOut);
    },
  }, h('input', { name: 'host', required: true, placeholder: t('setup_rdp_host'), autocomplete: 'off', spellcheck: 'false' }),
  h('input', { name: 'port', type: 'number', min: 1, max: 65535, value: 3389, style: 'width:6rem', 'aria-label': t('setup_rdp_port') }),
  h('button', { class: 'btn' }, t('setup_rdp_try')));
  return [h('h2', {}, t('setup_checks')), list, h('h2', {}, t('setup_rdp')), rdp, rdpOut, note, h('div', { class: 'row end' }, next)];
}

/** The long request a session needs: a line a second for 12 s, each as it comes (a server or proxy holding it back, or cutting it). */
async function setupStream(code, seconds = 12) {
  const t0 = performance.now(), at = [];
  try {
    const r = await fetch('api.php', { method: 'POST', cache: 'no-store', headers: { 'Content-Type': 'application/json', 'X-CSRF': S?.csrf || '' },
      body: JSON.stringify({ action: 'setup.stream', setup_code: code, seconds }) });
    if (r.ok && r.body) {
      const rd = r.body.getReader(), dec = new TextDecoder();
      let buf = '';
      for (;;) {
        const { value, done } = await rd.read();
        if (done) break;
        buf += dec.decode(value, { stream: true });
        const lines = buf.split('\n');
        buf = lines.pop();
        for (const l of lines) if (l.trim()) at.push(performance.now() - t0);
      }
    }
  } catch { /* (cut on the way: said below) */ }
  const gap = Math.max(0, ...at.map((v, i) => v - (i ? at[i - 1] : 0)));
  if (at.length < seconds) return { state: 'fail', value: t('setup_cut', Math.round((at.at(-1) ?? 0) / 1000), seconds) };
  if (gap > 2500) return { state: 'warn', value: t('setup_held', (gap / 1000).toFixed(1)) };
  return { state: 'ok', value: '' };
}

/**
 * Requests at once: 20 of a second each, how many the server took together (its own clock), those it refused without
 * running them (429, 503, 508: a hosting's limit of processes) and the limit of sessions that follows, as tools/check.php
 * counts it (docs/HOSTING.md, Capacity): a fifth of them when it refuses the rest, else 2 fewer. limit 0: nothing to set.
 */
async function setupProcs(code, n = 20) {
  try {
    const all = await Promise.all(Array.from({ length: n }, async () => {
      const r = await fetch('api.php', { method: 'POST', cache: 'no-store', headers: { 'Content-Type': 'application/json', 'X-CSRF': S?.csrf || '' },
        body: JSON.stringify({ action: 'setup.wait', setup_code: code }) });
      if ([429, 503, 508].includes(r.status)) return { refused: r.status };
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    }));
    const served = all.filter((x) => !x.refused);
    let cur = 0, max = 0;
    for (const [, d] of served.flatMap((x) => [[x.start, 1], [x.end, -1]]).sort((a, b) => a[0] - b[0] || a[1] - b[1])) max = Math.max(max, cur += d);
    const state = (limit) => (limit < 1 ? 'fail' : limit < 20 ? 'warn' : 'ok');   // (20: the sessions at once allowed by default)
    if (served.length < all.length) {
      const limit = Math.floor(max / 5);
      return { state: state(limit), value: t('setup_procs_refused', max, Math.max(limit, 0)), limit: Math.max(limit, 0) };
    }
    const h1 = performance.getEntriesByType?.('resource').some((e) => /api\.php/.test(e.name) && e.nextHopProtocol === 'http/1.1');
    if (max >= n || (h1 && max >= 6)) return { state: 'ok', value: t('setup_procs_many', max), limit: 0 };   // (no limit found)
    return { state: state(max - 2), value: t('setup_procs', max, Math.max(max - 2, 0)), limit: Math.max(max - 2, 0) };
  } catch (e) {
    return { state: 'warn', value: e.message, limit: 0 };
  }
}

/** The administrator, as before; with a limit of sessions found below the default, offered (ticked) to be set too. */
function setupAdmin(code, limit) {
  const err = errBox(), apply = limit > 0 && limit < 20;
  const form = h('form', {
    onsubmit: (e) => {
      e.preventDefault();
      const d = formData(form);
      if (d.password !== d.password2) { err.textContent = t('pw_mismatch'); return; }
      attempt(async () => {
        await api('setup', { setup_code: code, username: d.username, password: d.password });
        if (apply && d.limit) await api('admin.settings', { settings: { max_sessions_total: limit } });
        render();
      }, err);
    },
  },
  h('h2', {}, t('setup_admin')), h('p', { class: 'muted' }, t('setup_text')),
  field(t('username'), h('input', { name: 'username', required: true, autocomplete: 'username' })),
  field(t('password'), h('input', { name: 'password', type: 'password', required: true, minlength: 12, autocomplete: 'new-password' }), t('pw_rule')),
  field(t('repeat_password'), h('input', { name: 'password2', type: 'password', required: true, autocomplete: 'new-password' })),
  apply ? check(t('setup_limit', limit), { name: 'limit', checked: true }) : null,
  err, h('button', { class: 'btn primary', style: 'width:100%' }, t('create_admin')));
  return form;
}

// ---- passkeys (WebAuthn): options and results travel as base64url ----
const hasPasskeys = !!window.PublicKeyCredential;
const b64u = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const unb64u = (s) => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));

/**
 * The browser's refusal of a passkey said in the page's language: cancelled or timed out (NotAllowedError), or one already
 * added on this authenticator (InvalidStateError). Before, the browser's own long text in English.
 */
const passkeyRefused = (e) => {
  throw e?.name === 'NotAllowedError' ? new Error(t('e_passkey_cancelled'), { cause: e })
    : e?.name === 'InvalidStateError' ? new Error(t('e_passkey_exists'), { cause: e }) : e;
};

/** navigator.credentials.get with server options; returns the fields the server verifies (prf when available). */
async function passkeyGet(o) {
  const c = await navigator.credentials.get({ publicKey: {
    ...o, challenge: unb64u(o.challenge), allowCredentials: o.allowCredentials.map((x) => ({ ...x, id: unb64u(x.id) })),
    extensions: { prf: { eval: { first: unb64u(o.extensions.prf.eval.first) } } },
  } }).catch(passkeyRefused);
  const prf = c.getClientExtensionResults().prf?.results?.first;
  return { id: c.id, clientData: b64u(c.response.clientDataJSON), authData: b64u(c.response.authenticatorData),
    signature: b64u(c.response.signature), userHandle: c.response.userHandle ? b64u(c.response.userHandle) : '', prf: prf ? b64u(prf) : '' };
}

async function passkeyCreate(o) {
  const c = await navigator.credentials.create({ publicKey: {
    ...o, challenge: unb64u(o.challenge), user: { ...o.user, id: unb64u(o.user.id) },
    excludeCredentials: o.excludeCredentials.map((x) => ({ ...x, id: unb64u(x.id) })),
  } }).catch(passkeyRefused);
  return { clientData: b64u(c.response.clientDataJSON), attestation: b64u(c.response.attestationObject) };
}

/** Sign-in with a passkey: second step, or passwordless when no password step is pending. */
async function passkeySignIn() {
  const { options } = await api('passkey.begin');
  await api('passkey.login', await passkeyGet(options));
  render();
}

/** The text of an error the provider's sign-in came back with (oidc.php's ?oidc_error=): only one of ours, never as given. */
const oidcErrText = (back) => t('e_' + back) !== 'e_' + back && back.startsWith('oidc_') || back === 'outside_hours' ? errText(back) : errText('oidc_provider');

function viewLogin() {
  const err = errBox();
  const back = new URLSearchParams(location.search).get('oidc_error');   // back from the provider without signing in
  if (back) {
    history.replaceState(null, '', location.pathname + location.hash);
    err.textContent = oidcErrText(back);
  }
  const form = h('form', {
    onsubmit: (e) => {
      e.preventDefault();
      const d = formData(form);
      loginName = d.username;
      attempt(async () => { await api('login', d); render(); }, err);
    },
  },
  field(t('username'), h('input', { name: 'username', required: true, autocomplete: 'username', value: loginName })),
  field(t('password'), h('input', { name: 'password', type: 'password', required: true, autocomplete: 'current-password' })),
  err, h('button', { class: 'btn primary', style: 'width:100%' }, t('login')),
  hasPasskeys && h('button', { type: 'button', class: 'btn', style: 'width:100%;margin-top:.6rem', onclick: () => attempt(passkeySignIn, err) }, t('passkey_signin')),
  S.oidc && h('a', { class: 'btn', href: 'oidc.php?start=1&at=' + encodeURIComponent(location.origin), style: 'width:100%;margin-top:.6rem;text-align:center' }, t('oidc_signin', S.oidc)),
  h('div', { class: 'row end', style: 'margin-top:1rem' }, select('lang', LANGS, getLang())));
  form.lang.addEventListener('change', () => { tabPref('mudesk-lang', form.lang.value); setLang(form.lang.value); render(); });
  return form;
}

function viewSecond() {
  const err = errBox();
  const form = h('form', {
    onsubmit: (e) => {
      e.preventDefault();
      const code = form.code.value.trim();
      form.code.value = '';                                // a code works once: the next attempt takes a new one
      attempt(async () => { await api('login', { username: loginName, code }); render(); }, err).then(() => form.code.focus());
    },
  },
  h('h2', {}, t('totp_title')), h('p', { class: 'muted' }, t(S.second.totp ? 'totp_text' : 'passkey_text')),
  S.second.totp && field(t('code'), h('input', { name: 'code', required: true, inputmode: 'numeric', autocomplete: 'one-time-code', pattern: '[0-9]{6}', maxlength: 6 })),
  S.second.passkey && hasPasskeys && h('button', { type: 'button', class: 'btn', style: 'width:100%;margin-bottom:.6rem', onclick: () => attempt(passkeySignIn, err) }, t('passkey_use')),
  err, h('div', { class: 'row' }, btn(t('back'), () => attempt(async () => { await api('logout'); render(); })),
    h('span', { class: 'spacer' }), S.second.totp && h('button', { class: 'btn primary' }, t('verify'))));
  return form;
}

function passwordForm(onDone, intro = null) {
  const err = errBox();
  const form = h('form', {
    onsubmit: (e) => {
      e.preventDefault();
      const d = formData(form);
      if (d.new !== d.new2) { err.textContent = t('pw_mismatch'); return; }
      attempt(async () => { await api('profile.password', { old: d.old, new: d.new }); form.reset(); toast(t('saved')); onDone(); }, err);
    },
  },
  intro,
  field(t('current_password'), h('input', { name: 'old', type: 'password', required: true, autocomplete: 'current-password' })),
  field(t('new_password'), h('input', { name: 'new', type: 'password', required: true, minlength: 12, autocomplete: 'new-password' }), t('pw_rule')),
  field(t('repeat_password'), h('input', { name: 'new2', type: 'password', required: true, autocomplete: 'new-password' })),
  err, h('button', { class: 'btn primary' }, t('change_password')));
  return form;
}

const viewForcePassword = () => passwordForm(render, h('p', {}, t('must_change')));

// ------------------------------------------------------------------ connections

/**
 * Who is using a computer with a limit of sessions at once (the administrator's), since when: "In use by ana since 9:12",
 * with how many more; "Free" when no one. u: {limit, sessions: [[user, since]]} (none without a limit).
 */
function inUseLine(u) {
  if (!u) return null;
  const [first, ...more] = u.sessions;
  const at = (iso) => new Date(iso).toLocaleTimeString(getLang(), { hour: '2-digit', minute: '2-digit' });
  const full = u.sessions.length >= u.limit;
  return h('div', { class: 'small' + (full ? '' : ' muted'), title: t('in_use_hint', u.limit) },
    // (a user's own connection to a computer with a limit: not who, only that it is in use)
    first ? [h('span', { class: 'badge' + (full ? ' rec' : '') }, t(full ? 'in_use_full' : 'in_use')), first[0] ? [' ', t('in_use_by', first[0], at(first[1])),
      more.length ? ' ' + t('in_use_more', more.length) : ''] : ''] : t('in_use_free'));
}

function viewConns() {
  const box = h('div', {}, h('p', { class: 'muted' }, t('loading')));
  const search = h('input', { type: 'search', placeholder: t('search') });
  let data = null;
  const draw = () => {
    const q = search.value.trim().toLowerCase();
    const list = data.conns.filter((c) => !q || `${c.name} ${c.host} ${c.group} ${c.user}`.toLowerCase().includes(q));
    if (!data.conns.length) return fill(box, h('div', { class: 'card muted' }, t(S.user.create_conns === false ? 'no_conns_given' : 'no_conns')));
    const groups = new Map();
    list.forEach((c) => { const g = c.group || ''; if (!groups.has(g)) groups.set(g, []); groups.get(g).push(c); });
    fill(box, ...[...groups].map(([g, items]) => h('section', { class: 'group' },
      h('h3', {}, g || t('ungrouped')),
      h('div', { class: 'grid' }, items.map((c) => h('div', { class: 'card conn' },
        h('div', { class: 'name' }, icon('monitor'), c.name, c.managed && h('span', { class: 'badge', title: t('managed_hint') }, icon('lock'), t('managed_badge'))),
        h('div', { class: 'muted small mono' }, (c.user ? (c.domain ? c.domain + '\\' : '') + c.user + ' @ ' : '') + c.host + (c.port !== 3389 ? ':' + c.port : '')),
        c.app && h('div', { class: 'small app-line', title: t('remote_app') }, h('span', { class: 'badge' }, 'RemoteApp'), ' ', h('span', { class: 'mono' }, appName(c.app))),
        c.record && h('div', { class: 'small' }, h('span', { class: 'badge rec', title: t('rec_notice') }, t('rec_conn'))),
        inUseLine(data.in_use?.[c.id]),
        h('div', { class: 'row' },
          h('a', { class: 'btn primary small', href: '#/s/' + c.id, target: '_blank', rel: 'noopener' }, icon('play'), t('connect')),
          h('span', { class: 'spacer' }),
          S.rdg > 0 && c.managed && c.rdg && rdgActions(c),   // (the native client through MuDeskClient's gateway: the administrator's; S.rdg its hours, 0 off)
          btn('', () => exportRdp(c), 'small', 'download', t('export_rdp')),
          btn('', () => editConn(c, data.keyboards, { locked: c.managed }).then((ok) => ok && load()), 'small', 'edit', t(c.managed ? 'managed_edit' : 'edit')),
          !c.managed && btn('', () => confirmDialog(t('confirm_delete', c.name)).then((ok) => ok && attempt(async () => { await api('conns.delete', { id: c.id }); load(); })), 'small danger', 'trash', t('delete')))))))));
  };
  const load = () => attempt(async () => { data = await api('conns.list'); draw(); });
  search.addEventListener('input', () => data && draw());
  load();
  const importer = rdpPicker((files) => data && importRdp(files, (c, notes) => editConn(c, data.keyboards, { notes }),
    (conn) => api('conns.save', { conn })).then(load));
  const create = S.user.create_conns !== false;            // the administrator lets users make connections (administrators always)
  return h('div', {},
    h('div', { class: 'toolbar' }, h('h1', { style: 'margin:0' }, t('nav_conns')), h('span', { class: 'spacer' }), search,
      create && [btn(t('import_rdp'), () => importer.click(), '', 'upload', t('import_rdp_hint')), importer,
        btn(t('occasional_conn'), () => data && editConn(null, data.keyboards, { occasional: true }), '', 'play', t('occasional_hint')),
        btn(t('new_conn'), () => data && editConn(null, data.keyboards).then((ok) => ok && load()), 'primary', 'plus')]),
    box);
}

/** A RemoteApp program as people write it: a published one by its name, without the two bars RDP puts in front ("||Name"). */
const appName = (a) => String(a || '').replace(/^\|\|/, '');
// ------------------------------------------------------------------ .rdp files (Remote Desktop Connection)

/** A hidden file field for .rdp files; onFiles(files) once some are chosen. */
/**
 * Connections of the administrator from a CSV file (one per row, the columns in the manual): how many were added, and
 * each refused row, unknown user or unused column, by its row number as the spreadsheet shows it. Resolves when shown.
 */
async function importCsv(file) {
  let r;
  try {
    const bytes = await file.arrayBuffer();
    let csv;
    try { csv = new TextDecoder('utf-8', { fatal: true }).decode(bytes); } catch { csv = new TextDecoder('windows-1252').decode(bytes); }
    r = await api('admin.conns.import', { csv });
  } catch (e) {
    toast(e instanceof ApiError ? errText(e.message) : String(e.message || e), true);
    return;
  }
  const lines = [...r.errors.map(([row, key]) => t('csv_row', row, errText(key))), ...r.unknown.map(([row, names]) => t('csv_unknown_users', row, names))];
  await modal(t('import_csv'), h('div', {}, h('p', {}, t('csv_imported', r.created.length)),
    r.ignored.length > 0 && h('p', { class: 'small muted' }, t('csv_ignored', r.ignored.join(', '))),
    lines.length > 0 && h('ul', { class: 'small' }, lines.map((l) => h('li', {}, l)))),
    (close) => [btn(t('close'), () => close(true), 'primary')]);
}

const rdpPicker = (onFiles) => {
  const input = h('input', { type: 'file', accept: '.rdp', multiple: true, class: 'hidden' });
  input.addEventListener('change', () => { const files = [...input.files]; input.value = ''; if (files.length) onFiles(files); });
  return input;
};
/**
 * .rdp files chosen: one is opened in the connection editor, filled in, to check and save (with what MuDesk does not take,
 * such as a start program, said there); several are saved at once and the result said. Resolves when done.
 */
/** An import note's text ([i18n key, value]: a list of option keys is named). */
const noteText = ([k, v]) => t(k, Array.isArray(v) ? v.map((x) => t(x)).join(', ') : v);

async function importRdp(files, edit, save) {
  const read = [];
  for (const f of files) {
    try {
      if (f.size > RDP_MAX) throw new Error('rdp_too_big');
      read.push({ file: f.name, ...parseRdp(decodeRdp(new Uint8Array(await f.arrayBuffer())), f.name) });
    } catch (e) { toast(`${f.name}: ${errText(e.message)}`, true); }
  }
  if (read.length === 1 && files.length === 1) return edit(read[0].conn, read[0].notes);
  let ok = 0;
  for (const r of read) {
    try {
      await save(r.conn);
      ok++;
      r.notes.forEach((n) => toast(`${r.file}: ${noteText(n)}`, false, 8000));
    } catch (e) { toast(`${r.file}: ${errText(e.message)}`, true); }
  }
  if (ok) toast(ok === 1 ? t('rdp_imported_one') : t('rdp_imported', ok));   // (one in its own words: before, "1 connections")
}
/** The connection as a .rdp file for Remote Desktop Connection (without its password: Windows keeps that its own way). */
const exportRdp = (c) => saveBlob(new Blob([encodeRdp(toRdp(c))], { type: 'application/x-rdp' }), (c.name || c.host).replace(/[\\/:*?"<>|]+/g, '_') + '.rdp');

const KB_NAMES = {
  0x040A: 'Español', 0x0409: 'English (US)', 0x0809: 'English (UK)', 0x041D: 'Svenska', 0x040C: 'Français', 0x0407: 'Deutsch',
  0x0410: 'Italiano', 0x0816: 'Português', 0x0416: 'Português (Brasil)', 0x0414: 'Norsk', 0x0406: 'Dansk', 0x040B: 'Suomi',
  0x0413: 'Nederlands', 0x0419: 'Русский', 0x080C: 'Français (Belgique)', 0x0807: 'Deutsch (Schweiz)', 0x100C: 'Français (Suisse)',
  0x0C0C: 'Français (Canada)', 0x080A: 'Español (Latinoamérica)',
};

/** Graphics modes of a connection (src/Connections.php gfxMode): automatic by server, graphics pipeline, bitmaps. */
const GFX_MODES = () => ({ auto: t('gfx_auto'), on: t('gfx_on'), off: t('gfx_off') });
/** Phone keyboard through the clipboard (see Cliprdr::typeText): 'auto' turns it on for touch screens without a mouse. */
const PASTE_MODES = () => ({ auto: t('paste_auto'), on: t('paste_on'), off: t('paste_off') });
/** Which way a connection's clipboard or files may go (Connections::DIRECTIONS). */
const WAYS = () => ({ both: t('way_both'), to_remote: t('way_to_remote'), from_remote: t('way_from_remote') });
const touchOnly = () => matchMedia('(pointer: coarse)').matches && !matchMedia('(any-pointer: fine)').matches;
/** Chrome, Edge: the Window Management API lists the screens. Firefox and Safari: the other screen is looked for (probeScreen). */
const hasScreenApi = () => 'getScreenDetails' in window;
const OTHER_SCREEN = 'mudesk-other-screen';             // localStorage: the other screen found before in this browser (before 1.4)
const OTHER_SCREENS = 'mudesk-other-screens';           // localStorage: the screens found before in this browser, where and how large
/**
 * "Start in full screen", for one window of a session (win): el (the session, or the page of another screen's window) asked
 * for full screen. Browsers allow it only from a click in that same window (measured in Edge 158, Brave 158 and Firefox 160:
 * the other screens' windows were refused), unless a policy or a setting allows it (see "Full screen on every screen" in
 * docs/USAGE.md). Firefox also gives it only to the window in front, and a window just opened comes in front after asking:
 * refused while not in front, it is asked again when the window comes in front (its focus event). Kept out of it, the window
 * goes to full screen with its first press on the remote screen, which goes no further (a click on the remote computer the
 * user did not mean). Wanted until the user acts: a press in full screen, its own full screen button, or leaving full screen
 * in the window in front (Esc); taken out of it while another window is in front (Firefox, as it comes, when a window
 * opens or comes up), its first press brings it back. Its listeners go on the canvas before the session's.
 */
function fullOnStart(canvas, win, el, focus) {
  const doc = win.document, front = () => doc.hasFocus?.() ?? true;
  let wanted = false, held = null, waiting = false, asking = null;
  const ac = new AbortController();
  const again = () => { if (wanted && !doc.fullscreenElement) go(); };
  const go = () => {
    // one request at a time: one asked for meanwhile is made once that one is answered (Chrome 158 refused a press's request
    // while the one asked for as its window came in front, a moment before the press, was still pending)
    if (asking) { asking.then(again); return; }
    const was = front();
    let asked;
    try { asked = Promise.resolve(el.requestFullscreen?.()); } catch (e) { asked = Promise.reject(e); }
    asking = asked.then(() => { asking = null; }, () => {
      asking = null;
      if (!wanted || was || doc.fullscreenElement) return;   // refused to the window in front: its first press
      if (front()) go();                                     // come in front meanwhile
      else if (!waiting) {
        waiting = true;
        win.addEventListener('focus', () => { waiting = false; again(); }, { once: true, signal: ac.signal });
      }
    });
  };
  let atRelease = false;
  canvas.addEventListener('pointerdown', (e) => {
    held = null;                                         // (a press before ended, wherever its release went)
    atRelease = false;
    if (!wanted) return;
    if (doc.fullscreenElement) { wanted = false; return; }
    held = e.pointerId;
    try { canvas.setPointerCapture(e.pointerId); } catch { /* its release may go elsewhere: the next press forgets it */ }
    e.preventDefault();
    e.stopImmediatePropagation();
    // a mouse's press lets the page go to full screen; a finger's or a pen's only when it is lifted (the browsers' rule)
    if (e.pointerType === 'mouse') { go(); focus(); } else atRelease = true;
  });
  const up = (e) => {
    if (held === null || e.pointerId !== held) return;
    held = null;
    e.stopImmediatePropagation();
    if (atRelease && e.type === 'pointerup') { go(); focus(); }
    atRelease = false;
  };
  canvas.addEventListener('pointerup', up);
  canvas.addEventListener('pointercancel', up);
  // its moves kept from the session too: a finger that moved during that press stayed in the session as a second finger
  // (its release never reached it), and every later tap was taken for a two-finger gesture
  canvas.addEventListener('pointermove', (e) => { if (held !== null && e.pointerId === held) e.stopImmediatePropagation(); });
  doc.addEventListener('fullscreenchange', () => { if (!doc.fullscreenElement && front()) wanted = false; }, { signal: ac.signal });
  return {
    arm() { wanted = true; },
    /** Asked for now: a click's activation, a policy or a setting may allow it. */
    start() {
      wanted = true;
      go();
    },
    settle() { wanted = false; },
    stop() { wanted = false; ac.abort(); },
  };
}
const BAR_X = 'mudesk-bar-x';                            // localStorage: where the session toolbar was left (its centre, 0..1)
const pasteFor = (mode) => mode === 'on' || (mode !== 'off' && touchOnly());
const PASTE_SOURCES = ['https://github.com/Garnet-Owl/nemo-voice-typing/issues/4', 'https://github.com/JohnJohn4/dictatem/issues/278',
  'https://github.com/thtbee/nectarlink/pull/288', 'https://github.com/mohamedmoheyeldin/relay/pull/20',
  'https://github.com/kihyun1998/justrdp/pull/532', 'https://learn.microsoft.com/windows-app/input-keyboard-mouse-touch-pen'];
/** Explains the option: the Windows 11 bug, the tests that found it and the sources (docs/es/TECLADO-MOVIL.md). */
function pasteInfo() {
  const sec = (k) => [h('h3', {}, t(k + '_h')), h('p', {}, t(k))];
  modal(t('paste_typing'), h('div', { class: 'info-text' },
    h('p', {}, t('paste_info_problem')), sec('paste_info_cause'), sec('paste_info_what'),
    sec('paste_info_tests'), h('table', { class: 'list' }, t('paste_info_rows').map(([a, b]) => h('tr', {}, h('td', {}, a), h('td', {}, b)))),
    h('p', {}, t('paste_info_tip')),
    h('h3', {}, t('paste_info_sources_h')), h('ul', {}, t('paste_info_sources').map((l, i) =>
      h('li', {}, h('a', { href: PASTE_SOURCES[i], target: '_blank', rel: 'noopener noreferrer' }, l))))),
    (close) => [btn(t('close'), () => close(true), 'primary')]);
}
/** Small button that opens an explanation (kept out of the label it sits next to). */
const infoBtn = (fn, title = t('paste_info')) => h('button', { type: 'button', class: 'info', title, 'aria-label': title,
  onclick: (e) => { e.preventDefault(); e.stopPropagation(); fn(); } }, icon('info'));
/** Commands of the explanations, the same in every language of Windows. */
const MIC_REG = 'reg add "HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows NT\\Terminal Services" /v fDisableAudioCapture /t REG_DWORD /d 0 /f';
const MIC_AUDIO_SERVICE = 'Set-Service Audiosrv -StartupType Automatic; Start-Service Audiosrv';
const CAM_REG = 'reg add "HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows NT\\Terminal Services" /v fDisableCameraRedir /t REG_DWORD /d 0 /f';
/** What the microphone and the camera need: the browser's permission and, on the remote Windows, their redirection allowed. */
function micInfo() {
  const cmd = (c) => h('pre', { class: 'cmd' }, c);
  modal(t('mic'), h('div', { class: 'info-text' },
    h('h3', {}, t('mic_info_browser_h')), h('p', {}, t('mic_info_browser')),
    h('h3', {}, t('mic_info_server_h')), h('p', {}, t('mic_info_server')),
    h('h3', {}, t('mic_info_gpo_h')), h('ol', {}, t('mic_info_gpo').map((s) => h('li', {}, s))),
    h('h3', {}, t('mic_info_reg_h')), h('p', {}, t('mic_info_reg')), cmd(MIC_REG),
    h('p', {}, t('mic_info_service')), cmd(MIC_AUDIO_SERVICE),
    h('h3', {}, t('cam_info_h')), h('p', {}, t('cam_info')), cmd(CAM_REG),
    h('p', {}, t('mic_info_after'))),
    (close) => [btn(t('close'), () => close(true), 'primary')]);
}
/** Several screens: what this browser asks (the Window Management permission, or pop-ups allowed), then the others. */
function screensInfo() {
  const [here, other] = hasScreenApi() ? ['screens_info_api', 'screens_info_popup'] : ['screens_info_popup', 'screens_info_api'];
  modal(t('all_screens'), h('div', { class: 'info-text' },
    h('h3', {}, t('screens_info_this_h')), h('p', {}, t(here)),
    h('h3', {}, t('screens_info_other_h')), h('p', {}, t(other)),
    h('p', {}, t('screens_info_general'))),
    (close) => [btn(t('close'), () => close(true), 'primary')]);
}
/** Firefox's settings that let a page go to full screen without a press and keep it there when it opens a window. */
const FULL_FX_PREFS = ['full-screen-api.allow-trusted-requests-only', 'full-screen-api.exit-on.windowOpen', 'full-screen-api.exit-on.windowRaise'];
/** Start in full screen: what each browser does with the click on Connect, and how to let every screen go without a press. */
function fullInfo() {
  const cmd = (c) => h('pre', { class: 'cmd' }, c);
  const reg = (k) => `reg add "HKLM\\SOFTWARE\\Policies\\${k}\\AutomaticFullscreenAllowedForUrls" /v 1 /t REG_SZ /d "${location.origin}" /f`;
  modal(t('full_start'), h('div', { class: 'info-text' },
    h('h3', {}, t('full_info_how_h')), h('p', {}, t('full_info_how')), h('ul', {}, t('full_info_browsers').map((s) => h('li', {}, s))),
    h('p', {}, t('full_info_press')),
    h('h3', {}, t('full_info_auto_h')), h('p', {}, t('full_info_auto', location.origin)),
    h('h3', {}, t('full_info_chromium_h')), h('p', {}, t('full_info_chromium')), cmd(reg('Microsoft\\Edge')), cmd(reg('Google\\Chrome')),
    h('p', {}, t('full_info_chromium_after')),
    h('h3', {}, 'Firefox'), h('p', {}, t('full_info_firefox')), h('ul', {}, FULL_FX_PREFS.map((p) => h('li', {}, h('code', {}, p))))),
    (close) => [btn(t('close'), () => close(true), 'primary')]);
}

/**
 * The connection editor. opts: notes (what an imported .rdp file has that MuDesk does not take: [i18n key, value]); locked
 * (a connection of the administrator seen by its user: only their own password can be saved or forgotten); admin ({users,
 * assigned}: a connection of the administrator, given to some users or all, without a password: each user has theirs);
 * owner (a user's own connection changed by the administrator: their password can only be forgotten); save(conn, extra);
 * occasional (a manual connection, not saved: no name, group or password, which is asked for when connecting; Connect
 * opens its session in a new tab, the connection kept in the web session only).
 */
function editConn(c, keyboards, opts = {}) {
  const { admin, owner, occasional } = opts, locked = !!opts.locked;
  // a user who may not make connections: their own keep their target (the computer, port, user, domain and security)
  const keepTarget = !admin && !owner && !locked && !!c?.id && S.user.create_conns === false;
  c = c || { port: 3389, kbd: 0x040A, bpp: 16, gfx: 'auto', security: 'nla', resize: 'dynamic', clipboard: true, paste: 'auto', drive: true, audio: true, mic: false, printer: true, ask: true, perf: { smoothing: true } };
  const err = errBox();
  const kb = Object.fromEntries(keyboards.map((k) => [k, KB_NAMES[k] || '0x' + k.toString(16)]));
  // an administrator's: the computer's certificate fixed for every connection to it (by its name or address), read now; it
  // follows the computer: another name or port shows that one's (before, the first one's stayed, and was not fixed for the new)
  const fixed = { certs: {}, shown: '' };
  const fixedOf = (host, port) => fixed.certs[`rdp:${String(host || '').trim().toLowerCase()}:${+port || 3389}`]?.fp || '';
  const fixedIn = S.user.role === 'admin' && !occasional && !locked
    && h('input', { name: 'cert_fixed', maxlength: 100, autocomplete: 'off', spellcheck: 'false', placeholder: t('cert_fixed_placeholder') });
  const fixedFollow = () => {
    const now = fixedOf(form.querySelector('[name=host]')?.value, form.querySelector('[name=port]')?.value);
    if (fixedIn.value.trim() === fixed.shown) fixedIn.value = now;   // (one typed in stays)
    fixed.shown = now;
  };
  if (fixedIn) {
    api('admin.certs').then((j) => { fixed.certs = j.certs || {}; fixedFollow(); }).catch(() => {});
  }
  // wide, its fields and options in columns where they fit (one on a phone): less scrolling (app.css, .conn-edit)
  const form = h('form', { class: 'conn-edit', onsubmit: (e) => e.preventDefault() },
    opts.notes?.length > 0 && h('div', { class: 'notice small' }, opts.notes.map((n) => h('p', {}, noteText(n)))),
    locked && h('div', { class: 'notice small' }, h('p', {}, t('managed_hint'))),
    keepTarget && h('div', { class: 'notice small' }, h('p', {}, t('conns_locked_hint'))),
    occasional && h('div', { class: 'notice small' }, h('p', {}, t('occasional_note'))),
    h('div', { class: 'cols' },
      !occasional && field(t('conn_name'), h('input', { name: 'name', value: c.name || '', maxlength: 80 })),
      !occasional && field(t('conn_group'), h('input', { name: 'group', value: c.group || '', maxlength: 60 })),
      field(t('host'), h('input', { name: 'host', value: c.host || '', required: true })),
      field(t('port'), h('input', { name: 'port', type: 'number', min: 1, max: 65535, value: c.port })),
      field(t('rdp_user'), h('input', { name: 'user', value: c.user || '', autocomplete: 'off', placeholder: t('user_forms') }), admin ? t('user_var_hint') : null),
      field(t('domain'), h('input', { name: 'domain', value: c.domain || '', autocomplete: 'off' })),
      // the password beside the user and the domain (two columns wide where they fit)
      !occasional && h('div', { class: 'conn-pw' },
        admin || owner ? h('p', { class: 'small muted' }, t(admin ? 'admin_pw_note' : 'owner_pw_note'))
          : S.user.save_passwords ? field(t('rdp_password'), h('input', { name: 'password', type: 'password', autocomplete: 'new-password', placeholder: c.has_pass ? t('pw_saved') : t('pw_none') }), t('pw_warn'))
            : h('p', { class: 'small muted' }, t(S.user.no_key ? 'pw_no_key' : 'pw_not_allowed')),
        c.has_pass && check(t('forget_pw'), { name: 'forget' }))),
    // who sees it (an administrator's connection): its groups and users, in sight below the basics
    admin && usersPick(admin.users, admin.assigned, admin.groups),
    // the rest in five folded sections by what they are for (the basics above them always in sight): what goes to the remote
    // computer, the screen, a program or console, the network and security, and the administrator's rules. A section opens
    // by itself when the connection uses something in it
    h('div', { class: 'conn-sections' },
      h('details', { class: 'share-fields' }, h('summary', {}, t('sec_share')),
        h('div', { class: 'conn-checks' },              // in columns, each box with its note
          redirect(c, 'clipboard', t('clipboard')),
          redirect(c, 'drive', t('drive')),
          redirect(c, 'audio', t('audio')),
          redirect(c, 'mic', t('mic')),
          redirect(c, 'printer', t('printer')),
          h('div', {}, check(t('touch_multi'), { name: 'touch', checked: !!c.touch }), h('small', { class: 'muted' }, t('touch_multi_hint')))),
        // (two columns wide where they fit: its choices are the longest)
        h('div', { class: 'cols conn-selects' },
          h('div', { class: 'conn-paste' }, field([t('paste_typing'), ' ', infoBtn(pasteInfo)], select('paste', PASTE_MODES(), c.paste || 'auto'), t('paste_hint')))),
        !occasional && h('div', { class: 'conn-checks' }, h('div', {}, check(t('ask'), { name: 'ask', checked: c.ask }), h('small', { class: 'muted' }, t('ask_hint'))))),
      h('details', { class: 'screen-fields' }, h('summary', {}, t('sec_screen')),
        h('div', { class: 'cols conn-selects' },
          field(t('gfx'), select('gfx', GFX_MODES(), c.gfx)),
          field(t('color'), select('bpp', { 16: t('bpp16'), 15: t('bpp15'), 24: t('bpp24'), 32: t('bpp32') }, c.bpp)),
          field(t('resize'), select('resize', { dynamic: t('resize_dynamic'), fit: t('resize_fit') }, c.resize)),
          field(t('keyboard'), select('kbd', kb, c.kbd))),
        h('p', { class: 'muted small', style: 'margin:.8rem 0 .4rem' }, t('perf')),
        h('div', { class: 'cols conn-perf' }, ['wallpaper', 'themes', 'smoothing', 'animations', 'drag'].map((k) => check(t('perf_' + k), { name: 'perf_' + k, checked: c.perf?.[k] })))),
      // a program of its own (RemoteApp), a virtual machine's console (Hyper-V), the server's administration session
      h('details', { class: 'prog-fields', open: !!(c.app || c.vm || c.console) }, h('summary', {}, t('sec_prog')),
        h('div', { class: 'rail-fields' }, h('h4', {}, t('remote_app_section')),
          h('div', { class: 'cols' },
            field(t('remote_app'), h('input', { name: 'app', value: appName(c.app), maxlength: 260, autocomplete: 'off', placeholder: t('app_placeholder') }), t('app_hint')),
            field(t('app_args'), h('input', { name: 'app_args', value: c.app_args || '', maxlength: 1000, autocomplete: 'off' })))),
        h('div', { class: 'vm-fields' }, h('h4', {}, t('vm_section')),
          field(t('vm_id'), h('input', { name: 'vm', value: c.vm || '', maxlength: 38, autocomplete: 'off', spellcheck: 'false', placeholder: '12345678-9ABC-DEF0-1234-56789ABCDEF0' })),
          check(t('vm_enhanced'), { name: 'vm_enhanced', checked: !!c.vm_enhanced }),
          h('small', { class: 'muted' }, t('vm_hint'))),
        h('div', { class: 'conn-checks', style: 'margin-top:.8rem' },
          h('div', {}, check(t('console_session'), { name: 'console', checked: !!c.console }), h('small', { class: 'muted' }, t('console_session_hint'))))),
      // the network and security: how it is reached (security, gateway, broker, balancing group, Wake-on-LAN), its certificate
      h('details', { class: 'net-fields', open: !!(c.lb || c.gw || c.pool?.length || c.wol) }, h('summary', {}, t('sec_net')),
        h('div', { class: 'cols conn-selects' }, field(t('security'), select('security', { auto: t('sec_auto'), nla: t('sec_nla'), tls: t('sec_tls') }, c.security))),
        h('div', { class: 'farm-fields' }, h('h4', {}, t('farm_section')),
          h('div', { class: 'cols' },
            field(t('gw_host'), h('input', { name: 'gw', value: c.gw || '', maxlength: 260, autocomplete: 'off', spellcheck: 'false', placeholder: t('gw_placeholder') }), t('gw_hint')),
            field(t('lb_info'), h('input', { name: 'lb', value: c.lb || '', maxlength: 238, autocomplete: 'off', spellcheck: 'false', placeholder: t('lb_placeholder') }), t('lb_hint')),
            // the gateway's own account, when it is not the computer's (empty: the connection's, as before)
            field(t('gw_user'), h('input', { name: 'gw_user', value: c.gw_user || '', maxlength: 128, autocomplete: 'off', spellcheck: 'false', placeholder: t('gw_user_placeholder') }), t('gw_user_hint')),
            field(t('gw_domain'), h('input', { name: 'gw_domain', value: c.gw_domain || '', maxlength: 128, autocomplete: 'off', spellcheck: 'false' })),
            !occasional && !(admin || owner) && S.user.save_passwords && field(t('gw_password'), h('input', { name: 'gw_password', type: 'password', autocomplete: 'new-password',
              placeholder: c.has_gw_pass ? t('pw_saved') : t('pw_none') })),
            !occasional && c.has_gw_pass && check(t('forget_gw_pw'), { name: 'forget_gw' })),
          // a balancing group: other computers that serve it as well (each session to one of them: see Connections::poolPick)
          !occasional && field(t('pool'), h('textarea', { name: 'pool', rows: 2, spellcheck: 'false', placeholder: t('pool_placeholder') }, (c.pool || []).join('\n')), t('pool_hint'))),
        h('div', { class: 'wol-fields' }, h('h4', {}, t('wol_section')),
          h('div', { class: 'cols' },
            field(t('wol_mac'), h('input', { name: 'wol', value: c.wol || '', maxlength: 17, autocomplete: 'off', spellcheck: 'false', placeholder: 'AA:BB:CC:DD:EE:FF' })),
            field(t('wol_ip'), h('input', { name: 'wol_ip', value: c.wol_ip || '', maxlength: 21, autocomplete: 'off', spellcheck: 'false', placeholder: '255.255.255.255' }))),
          h('small', { class: 'muted' }, t('wol_hint'))),
        fixedIn && field(t('cert_fixed'), fixedIn, t('cert_fixed_hint')),
        c.id && !admin && !owner && field(t('cert'), h('div', { class: 'row' }, h('span', { class: 'mono small' }, c.cert || t('cert_none')),
          (c.cert || Object.keys(c.certs || {}).length > 0) && btn(t('forget_cert'), (e) => attempt(async () => { await api('conns.forget_cert', { id: c.id }); e.target.closest('.row').firstChild.textContent = t('cert_none'); }), 'small')))),
      // the administrator's rules: set in their editors and their own one (not a managed connection's, nor a manual one); a
      // user cannot change them
      (admin || owner || (S.user.role === 'admin' && !locked && !occasional)) && h('details', { class: 'admin-fields', open: !!(c.record || c.rdg || c.max_conn
        || (c.clip_dir && c.clip_dir !== 'both') || (c.files_dir && c.files_dir !== 'both')) }, h('summary', {}, t('sec_admin')),
        h('div', { class: 'conn-checks' },
          h('div', {}, check(t('record'), { name: 'record', checked: !!c.record }), h('small', { class: 'muted' }, t('record_hint'))),
          // the native client through MuDeskClient's gateway: one of the administrator's connections, set in their editor
          admin && h('div', {}, check(t('conn_rdg'), { name: 'rdg', checked: !!c.rdg }), h('small', { class: 'muted' }, t('conn_rdg_hint'), ' ', infoBtn(rdgInfo, t('rdg_info'))))),
        h('div', { class: 'cols conn-selects' },
          field(t('clip_dir'), select('clip_dir', WAYS(), c.clip_dir || 'both'), t('clip_dir_hint')),
          field(t('files_dir'), select('files_dir', WAYS(), c.files_dir || 'both'), t('files_dir_hint')),
          field(t('max_conn'), h('input', { name: 'max_conn', type: 'number', min: 0, max: 100, step: 1, value: c.max_conn || 0 }), t('max_conn_hint'))))),
    err);
  // the administrator's: only the user's own passwords, the computer's and the gateway's own account's (before, the gateway's
  // field and its "forget" box were disabled too: never sent, that password could not be saved or forgotten)
  if (locked) form.querySelectorAll('input,select,textarea').forEach((el) => { if (!['password', 'forget', 'gw_password', 'forget_gw'].includes(el.getAttribute('name'))) el.disabled = true; });
  else if (keepTarget) form.querySelectorAll('input,select,textarea').forEach((el) => { if (['host', 'port', 'user', 'domain', 'security', 'vm', 'wol', 'wol_ip', 'gw', 'lb', 'pool'].includes(el.getAttribute('name'))) el.disabled = true; });
  if (fixedIn) ['host', 'port'].forEach((n) => form.querySelector(`[name=${n}]`)?.addEventListener('input', fixedFollow));
  let saving = false;
  const values = (d) => ({
    id: c.id, name: d.name, group: d.group, host: d.host ?? c.host, port: +(d.port ?? c.port), user: d.user ?? c.user, domain: d.domain ?? c.domain, kbd: +d.kbd, bpp: +d.bpp,
    security: d.security ?? c.security, resize: d.resize, clipboard: !!d.clipboard, paste: d.paste, drive: !!d.drive, audio: !!d.audio, mic: !!d.mic, printer: !!d.printer, gfx: d.gfx, ask: occasional || !!d.ask,
    app: d.app || '', app_args: d.app_args || '', touch: !!d.touch, console: !!d.console, wol: (d.wol ?? c.wol ?? '').trim(), wol_ip: (d.wol_ip ?? c.wol_ip ?? '').trim(), vm: (d.vm ?? c.vm ?? '').trim(), vm_enhanced: !!d.vm_enhanced, gw: (d.gw ?? c.gw ?? '').trim(), lb: (d.lb ?? c.lb ?? '').trim(),
    gw_user: (d.gw_user ?? c.gw_user ?? '').trim(), gw_domain: (d.gw_domain ?? c.gw_domain ?? '').trim(),
    pool: String(d.pool ?? (c.pool || []).join('\n')).split(/[\s,;]+/).filter(Boolean),
    record: !!d.record,                                   // (only an administrator's editors have it: the gateway takes it only from one)
    clip_dir: d.clip_dir, files_dir: d.files_dir,         // (the same; absent, left out: the gateway keeps them)
    max_conn: d.max_conn === undefined ? undefined : +d.max_conn || 0,
    rdg: !!d.rdg,                                         // (the same: an administrator's connections only)
    perf: Object.fromEntries(['wallpaper', 'themes', 'smoothing', 'animations', 'drag'].map((k) => [k, !!d['perf_' + k]])),
  });
  // a manual connection: kept in the web session by the gateway, its session opened in a new tab (that tab opened in the
  // click itself: one opened once the answer came would be blocked as a pop-up)
  const connectNow = () => {
    if (saving || !form.reportValidity()) return;
    const tab = window.open('', '_blank');
    if (tab) tab.opener = null;
    saving = true;
    attempt(async () => {
      try {
        const r = await api('conns.occasional', { conn: values(formData(form)) });
        const url = new URL('#/s/' + r.conn.id, location.href).href;
        if (tab) tab.location.href = url;
        else location.href = url;
        close(true);
      } catch (e) {
        tab?.close();
        throw e;
      } finally {
        saving = false;
      }
    }, err);
  };
  let close = () => {};
  return modal(occasional ? t('occasional_conn') : (c.name || t('new_conn')) + (owner ? ' · ' + owner : ''), form, (closeIt) => (close = closeIt, [
    btn(t('cancel'), () => close(false)),
    occasional ? btn(t('connect'), connectNow, 'primary') : btn(t('save'), () => {
      if (saving || !form.reportValidity()) return;      // a double click saved a new connection twice
      const d = formData(form);
      const once = (f) => { saving = true; attempt(async () => { try { await f(); } finally { saving = false; } }, err); };
      if (locked) {                                       // the administrator's: only the user's own passwords
        const password = d.password || (d.forget ? '' : null);
        const gwPassword = d.gw_password || (d.forget_gw ? '' : null);
        if (password === null && gwPassword === null) { close(false); return; }
        once(async () => { await api('conns.save', { conn: { id: c.id, ...(password !== null ? { password } : {}), ...(gwPassword !== null ? { gw_password: gwPassword } : {}) } }); toast(t('saved')); close(true); });
        return;
      }
      const conn = values(d);
      if (d.password) conn.password = d.password;
      else if (d.forget && !owner) conn.password = '';
      if (d.gw_password) conn.gw_password = d.gw_password;
      else if (d.forget_gw && !owner) conn.gw_password = '';
      const users = admin && (d.all_users ? ['*'] : [...(admin.groups || []).filter((g) => d['g_' + g.id]).map((g) => 'g:' + g.id),
        ...admin.users.filter((u) => d['u_' + u.id]).map((u) => u.id)]);
      // a user's own (owner): which saved password the administrator forgets, each by its box (before, only "forget", which
      // the gateway took for both, and the gateway's box was ignored)
      const save = opts.save ? () => opts.save(conn, admin ? users : { forget: !!d.forget, forget_gw: !!d.forget_gw }) : () => api('conns.save', { conn });
      const fixedNow = fixedIn ? fixedIn.value.trim() : null;   // (the computer's: fixed first, refused before anything is saved)
      once(async () => {
        if (fixedNow !== null && fixedNow !== fixedOf(conn.host, conn.port)) await api('admin.cert.fix', { host: conn.host, port: conn.port, fingerprint: fixedNow });
        await save(); toast(t('saved')); close(true);
      });
    }, 'primary'),
  ]));
}
/** Who sees a connection of the administrator: every user (also those created later), or the ones ticked. */
function usersPick(users, assigned, groups = []) {
  const all = h('input', { type: 'checkbox', name: 'all_users', checked: assigned.includes('*') });
  const list = h('div', { class: 'cols users-pick' }, users.map((u) => check(u.username, { name: 'u_' + u.id, checked: assigned.includes(u.id) })));
  // its groups (see Administration → Groups): their users, ticked or through the provider, now and later
  const glist = groups.length > 0 && h('div', { class: 'cols users-pick' }, groups.map((g) => check(g.name, { name: 'g_' + g.id, checked: assigned.includes('g:' + g.id) })));
  const sync = () => [list, glist].forEach((l) => l && l.querySelectorAll('input').forEach((i) => { i.disabled = all.checked; }));
  all.addEventListener('change', sync);
  sync();
  return h('div', { class: 'field' }, h('span', {}, t('conn_users')), h('label', { class: 'check' }, all, t('all_users')),
    glist && [h('span', { class: 'small muted' }, t('conn_groups')), glist, h('span', { class: 'small muted' }, t('conn_users_one'))], list);
}

// ------------------------------------------------------------------ shared folder: a file explorer

async function filesApi(a, p, opts = {}) {
  const r = await reach(`files.php?a=${a}&p=${encodeURIComponent(p)}${opts.q || ''}`, {
    method: 'POST', headers: { 'X-CSRF': S.csrf, 'Content-Type': 'application/octet-stream' }, body: opts.body, signal: opts.signal,
  });
  const j = await r.json().catch(() => ({ error: 'internal' }));
  if ((j.error === 'auth' || j.error === 'csrf') && S?.user) sessionEnded(j.reason);
  if (j.error) throw new ApiError(j.error);
  touched();
  return j;
}

/** Uploads a File to the shared folder as path, in chunks of 2 MB; progress(bytes of it sent so far); started() right before
 * its first request goes (from then on the gateway may have it, even if that request is cancelled). */
async function uploadFile(path, file, progress, signal, started) {
  const chunk = 2 * 1048576;
  for (let o = 0; ; o += chunk) {
    const last = o + chunk >= file.size;
    if (o === 0) {
      if (signal?.aborted) throw new DOMException('cancelled', 'AbortError');   // (nothing sent: a file it replaces stays)
      started?.();
    }
    await filesApi('upload', path, { q: `&o=${o}${last ? '&last=1' : ''}`, body: file.slice(o, o + chunk), signal });
    progress?.(Math.min(file.size, o + chunk));
    if (last) break;
  }
}

// kept while the page changes folder; kids: the folders of each folder of the tree read so far (only open ones are read, as
// a file explorer does: walking every folder took seconds with many files)
const FX = { open: new Set(['']), kids: new Map(), dir: '', root: null, reload: null, last: 0 };
const DRAG_TYPE = 'application/x-mudesk-files';          // items of the list being dragged (to a folder: moved)
let fxDrag = null;                                       // what is being dragged from the list: { from, names, key }
/** This browser's key for drags between windows of the application (another web page cannot know it). */
const dragKey = () => {
  try {
    let k = localStorage.getItem('mudesk-drag-key');
    if (!k) localStorage.setItem('mudesk-drag-key', k = [...crypto.getRandomValues(new Uint8Array(16))].map((b) => b.toString(16).padStart(2, '0')).join(''));
    return k;
  } catch { return ''; }
};
const pref = (k, v) => { try { return v === undefined ? localStorage.getItem(k) : localStorage.setItem(k, v); } catch { return null; } };
const joinPath = (d, n) => (d ? d + '/' : '') + n;
const parentOf = (p) => p.slice(0, Math.max(0, p.lastIndexOf('/')));
const baseName = (p) => p.slice(p.lastIndexOf('/') + 1);
const filesHref = (p) => '#/files/' + encodeURIComponent(p);
const fileUrl = (p, more = '') => `files.php?a=download&p=${encodeURIComponent(p)}${more}`;
const zipQuery = (names) => names.map((n) => '&n[]=' + encodeURIComponent(n)).join('');
const zipUrl = (d, names) => `files.php?a=zip&p=${encodeURIComponent(d)}${zipQuery(names)}`;
const extOf = (n) => { const i = n.lastIndexOf('.'); return i > 0 ? n.slice(i + 1).toLowerCase() : ''; };
const norm = (s) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();   // "Ácido" found by "acido"
const KINDS = Object.entries({
  image: 'png jpg jpeg gif webp bmp svg avif ico tif tiff heic', pdf: 'pdf', doc: 'doc docx odt rtf', sheet: 'xls xlsx ods csv',
  slides: 'ppt pptx odp', archive: 'zip rar 7z gz tgz tar bz2 xz', audio: 'mp3 wav ogg flac m4a aac wma', video: 'mp4 mkv avi mov wmv webm',
  code: 'js ts php py html htm css json xml sh bat cmd ps1 c cpp h cs java sql yml yaml ini', text: 'txt md log', exe: 'exe msi dll',
}).map(([k, v]) => [k, v.split(' ')]);
const kindOf = (f) => (f.dir ? 'folder' : KINDS.find(([, e]) => e.includes(extOf(f.name)))?.[0] || 'file');
const THUMB = 'png jpg jpeg gif webp bmp avif'.split(' ');   // what files.php shows as an image (thumbnails, opened in a tab)
const svgEl = (tag, attrs, text = '') => {
  const el = document.createElementNS('http://www.w3.org/2000/svg', tag);
  for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
  if (text) el.textContent = text;
  return el;
};

/** A folder, or a page coloured by the type of file (with its extension when big). */
function fileIcon(f, big = false) {
  const s = svgEl('svg', { viewBox: '0 0 32 32', class: 'fico k-' + kindOf(f), 'aria-hidden': 'true' });
  if (f.dir) {
    s.append(svgEl('path', { class: 'back', d: 'M3 8a2 2 0 0 1 2-2h7l3 3h12a2 2 0 0 1 2 2v2H3z' }), svgEl('path', { class: 'front', d: 'M3 12h26v13a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z' }));
    return s;
  }
  const ext = extOf(f.name).slice(0, 4).toUpperCase();
  s.append(svgEl('path', { class: 'page', d: 'M8 3h11l7 7v17a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z' }), svgEl('path', { class: 'fold', d: 'M19 3v5a2 2 0 0 0 2 2h5' }),
    svgEl('rect', big ? { class: 'label', x: 3, y: 16, width: 22, height: 9, rx: 1.5 } : { class: 'label', x: 9, y: 18, width: 14, height: 4, rx: 1 }));
  if (big && ext) s.append(svgEl('text', { x: 14, y: 22.6, 'text-anchor': 'middle' }, ext));
  return s;
}

/** The files and folders dropped from the computer, walking the folders: { files: [{path, file}], dirs: [path] } (empty folders too). */
async function droppedItems(entries) {
  const files = [], dirs = [];
  const walk = async (entry, path) => {
    if (entry.isFile) files.push({ path, file: await new Promise((ok, ko) => entry.file(ok, ko)) });
    else if (entry.isDirectory) {
      dirs.push(path);
      const reader = entry.createReader();
      for (let batch; (batch = await new Promise((ok, ko) => reader.readEntries(ok, ko))).length;) {   // 100 at a time in Chrome
        for (const e of batch) await walk(e, path + '/' + e.name);
      }
    }
  };
  for (const e of entries) await walk(e, e.name);
  return { files, dirs };
}

/** The context menu: entries [label, icon, action, class] or '-' (a line); false ones left out. */
let menuEl = null;
const closeMenu = () => {
  const back = menuEl?.back;
  if (menuEl?.away) removeEventListener('pointerdown', menuEl.away, true);   // left behind, it closed the next menu
  menuEl?.onClose?.();
  menuEl?.remove();
  menuEl = null;
  if (back?.isConnected) back.focus();                 // the keyboard goes on where it was (it fell to the page)
};
function menu(x, y, entries, onClose = null) {
  closeMenu();
  const m = h('div', { class: 'fx-menu', role: 'menu' }, entries.filter(Boolean).map((e) => e === '-' ? h('hr', {})
    : h('button', { type: 'button', role: 'menuitem', class: e[3] || '', onclick: () => { closeMenu(); e[2](); } }, icon(e[1]), e[0])));
  m.addEventListener('keydown', (e) => {
    const b = [...m.querySelectorAll('button')], i = b.indexOf(document.activeElement);
    if (e.key === 'Escape' || e.key === 'Tab') { e.preventDefault(); closeMenu(); }
    else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); b[(i + (e.key === 'ArrowDown' ? 1 : b.length - 1)) % b.length]?.focus(); }
  });
  document.body.append(m);
  const r = m.getBoundingClientRect();                     // kept inside the window
  m.style.left = Math.max(4, Math.min(x, (window.innerWidth || 1e4) - r.width - 4)) + 'px';
  m.style.top = Math.max(4, Math.min(y, (window.innerHeight || 1e4) - r.height - 4)) + 'px';
  menuEl = Object.assign(m, { onClose, back: document.activeElement });
  const away = (e) => { if (!m.contains?.(e.target)) closeMenu(); if (menuEl !== m) removeEventListener('pointerdown', away, true); };
  m.away = away;
  setTimeout(() => { if (menuEl === m) addEventListener('pointerdown', away, true); });
  m.querySelector('button')?.focus();
}

// uploads: one after another, kept while the page changes folder (shown in the explorer's status bar)
const UP = { jobs: [], busy: false, files: 0, done: 0, bytes: 0, sent: 0, name: '', ctrl: null };
const leaving = (e) => { e.preventDefault(); e.returnValue = ''; };
function drawUp() {
  const box = document.querySelector('.fx-up');
  if (!box) return;
  if (!UP.busy) return fill(box);
  const pct = UP.bytes ? Math.min(100, (UP.sent / UP.bytes) * 100) : 100;
  fill(box, h('span', { class: 'name', title: UP.name }, t('fx_uploading', Math.min(UP.done + 1, UP.files), UP.files, UP.name)),
    h('span', { class: 'fx-meter', 'aria-hidden': 'true' }, h('span', { style: `width:${pct.toFixed(1)}%` })), Math.floor(pct) + ' %',
    btn('', () => UP.ctrl?.abort(), 'small', 'x', t('fx_cancel_upload')));
}
function queueUpload(target, files, dirs) {
  UP.jobs.push({ target, files, dirs });
  UP.files += files.length;
  UP.bytes += files.reduce((n, f) => n + f.file.size, 0);
  if (!UP.busy) runUploads();
  drawUp();
}
/** The explorer shows what changed: the folder being uploaded to at most once a second, everything when a job ends. */
const changed = (target, all = false) => {
  if (all || (target === FX.dir && performance.now() - FX.last > 1000)) { FX.last = performance.now(); FX.reload?.(all); }
};
async function runUploads() {
  Object.assign(UP, { busy: true, ctrl: new AbortController() });
  addEventListener('beforeunload', leaving);
  const failed = [];
  let stop = '', done = 0;
  while (UP.jobs.length && !stop) {
    const job = UP.jobs.shift();
    try {
      for (let i = 0; i < job.dirs.length; i += 500) {
        await filesApi('mkdirs', job.target, { body: JSON.stringify(job.dirs.slice(i, i + 500)), signal: UP.ctrl.signal });
      }
    } catch (e) {
      if (e.name === 'AbortError') stop = 'cancel';
      else if (gone(e)) stop = 'auth';
      else toast(e instanceof ApiError ? errText(e.message) : String(e.message || e), true);
    }
    for (const f of job.files) {
      if (stop) break;
      const path = joinPath(job.target, f.path), base = UP.sent;
      let started = false;                                 // from its first request: what reaches the gateway is removed on cancel
      UP.name = f.path;
      drawUp();
      try {
        await uploadFile(path, f.file, (n) => { UP.sent = base + n; drawUp(); }, UP.ctrl.signal, () => { started = true; });
        done++;
      } catch (e) {
        if (e.name === 'AbortError') {
          stop = 'cancel';
          if (started) filesApi('delete', path).catch(() => {});   // what arrived of it goes
        } else if (e.message === 'quota' || e.message === 'tmp_dir') stop = e.message;   // the next ones would fail the same way
        else if (e.message === 'auth' || e.message === 'csrf') stop = 'auth';   // the session ended: nothing more goes
        else failed.push(f.path);
      }
      UP.sent = base + f.file.size;
      UP.done++;
      changed(job.target);
    }
    changed(job.target, true);
  }
  removeEventListener('beforeunload', leaving);
  Object.assign(UP, { jobs: stop ? [] : UP.jobs, busy: false, files: 0, done: 0, bytes: 0, sent: 0, name: '', ctrl: null });
  drawUp();
  if (stop === 'auth') return;                           // the session ended: its window says so
  if (stop === 'cancel') toast(t('fx_upload_cancelled'));
  else if (stop === 'quota' || stop === 'tmp_dir') toast(errText(stop), true);
  else if (failed.length) toast(t('fx_upload_failed', failed.length, failed.slice(0, 3).join(', ') + (failed.length > 3 ? '…' : '')), true);
  else toast(t('fx_uploaded', done));
}

// a drop outside the drop zones does nothing (the browser would open the file instead of the application)
let dropGuard = false;
function guardDrops() {
  if (dropGuard) return;
  dropGuard = true;
  const off = (e) => {
    if (!FX.root?.isConnected || ![...(e.dataTransfer?.types || [])].some((x) => x === 'Files' || x === DRAG_TYPE)) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'none';
  };
  addEventListener('dragover', off);
  addEventListener('drop', off);
}

function viewFiles(arg) {
  let dir = '';
  try { dir = decodeURIComponent(arg || '').replace(/^\/+|\/+$/g, ''); } catch { /* a malformed address: the top folder */ }
  let items = [], shown = [], usage = 0, quota = 0, loaded = false, missing = false, renaming = false;
  let sel = new Set(), anchor = null, cur = null, filter = '', touch = false;
  let sort = (pref('mudesk-files-sort') || 'name:1').split(':');
  sort = [['name', 'mtime', 'size'].includes(sort[0]) ? sort[0] : 'name', Number(sort[1]) === -1 ? -1 : 1];
  let mode = pref('mudesk-files-view') === 'icons' ? 'icons' : 'details';
  const go = (p) => {
    const a = document.activeElement;
    FX.focus = a === list || list.contains?.(a) ? 'list' : tree.contains?.(a) ? 'tree' : null;   // (the view is made again)
    FX.from = dir;
    location.hash = filesHref(p);
  };
  const byName = (n) => items.find((f) => f.name === n);
  const isDir = (n) => !!byName(n)?.dir;
  const label = (p) => (p ? baseName(p) : t('root'));
  const selected = () => shown.filter((f) => sel.has(f.name)).map((f) => f.name);
  const errOf = (e) => (e instanceof ApiError ? errText(e.message) : String(e.message || e));
  for (let p = dir; ; p = parentOf(p)) { FX.open.add(p); if (!p) break; }   // the tree shows where we are, and what is in it
  closeMenu();
  guardDrops();

  // ---- the window: bars, tree, list, status
  const usageEl = h('div', { class: 'fx-usage' });
  const pathEl = h('nav', { class: 'fx-path', 'aria-label': t('fx_location') });
  const search = h('input', { type: 'search', placeholder: t('fx_search'), 'aria-label': t('fx_search'), oninput: () => { filter = search.value; draw(); } });
  const tree = h('nav', { class: 'fx-tree', role: 'tree', 'aria-label': t('fx_tree') });
  const allBox = h('input', { type: 'checkbox', class: 'fx-check', 'aria-label': t('fx_select_all'),
    onclick: () => { sel = allBox.checked ? new Set(shown.map((f) => f.name)) : new Set(); drawSel(); } });
  const cols = h('div', { class: 'fx-cols' });
  const list = h('div', { class: 'fx-items ' + mode, role: 'listbox', 'aria-multiselectable': 'true', 'aria-label': t('files_title'), tabindex: 0 });
  const main = h('div', { class: 'fx-main' }, cols, list);
  const info = h('span', { class: 'spacer', 'aria-live': 'polite' });
  const pick = h('input', { type: 'file', multiple: true, class: 'hidden' });
  const pickDir = h('input', { type: 'file', multiple: true, webkitdirectory: true, class: 'hidden' });
  const act = (text, ic, fn, cls = '', key = '') => btn(h('span', { class: 'lbl' }, text), fn, 'small ' + cls, ic, key ? `${text} (${key})` : text);
  const treeBtn = btn('', () => treeBtn.setAttribute('aria-pressed', String(win.classList.toggle('tree-open'))), 'small fx-tree-toggle', 'folder', t('fx_folders'));
  const bUp = btn('', () => go(parentOf(dir)), 'small', 'arrowUp', t('fx_up'));
  bUp.disabled = !dir;
  const bDownload = act(t('download'), 'download', () => download(selected()));
  const bRename = act(t('fx_rename'), 'edit', () => rename(selected()[0]), '', 'F2');
  const bDelete = act(t('delete'), 'trash', () => remove(selected()), 'danger', t('key_del'));
  const views = [['details', 'rows', t('fx_view_details')], ['icons', 'grid', t('fx_view_icons')]].map(([m, ic, l]) =>
    h('button', { type: 'button', class: 'btn small' + (m === mode ? ' on' : ''), title: l, 'aria-label': l, 'aria-pressed': String(m === mode), 'data-view': m,
      onclick: () => { mode = m; pref('mudesk-files-view', m); views.forEach((b) => { const on = b.getAttribute('data-view') === m; b.classList.toggle('on', on); b.setAttribute('aria-pressed', String(on)); }); draw(); } }, icon(ic)));
  const win = h('div', { class: 'card fx-win' },
    h('div', { class: 'fx-bar' }, treeBtn, bUp,
      btn('', () => reload(true), 'small', 'refresh', t('fx_refresh')), pathEl, search),
    h('div', { class: 'fx-bar' }, act(t('new_folder'), 'folderPlus', () => newFolder()),
      btn(h('span', { class: 'lbl' }, t('upload')), () => pick.click(), 'small primary', 'upload', t('upload')),
      act(t('fx_upload_folder'), 'folderUp', () => pickDir.click()),
      h('span', { class: 'sep' }), bDownload, bRename, bDelete, h('span', { class: 'spacer' }), h('span', { class: 'fx-views', role: 'group' }, views)),
    h('div', { class: 'fx-body' }, tree, main),
    h('div', { class: 'fx-status' }, info, h('div', { class: 'fx-up' })), pick, pickDir);
  const root = h('div', { class: 'fx' },
    h('div', { class: 'fx-head' }, h('h1', {}, t('files_title')), h('span', { class: 'spacer' }), usageEl),
    h('p', { class: 'muted small' }, t('files_hint')), win);
  Object.assign(FX, { dir, root, reload: (all) => (root.isConnected ? reload(all) : null) });

  // ---- drawing
  const order = () => {
    const [k, d] = sort, f = norm(filter.trim());
    shown = items.filter((x) => !f || norm(x.name).includes(f)).sort((a, b) => (b.dir - a.dir)
      || d * (k === 'size' ? a.size - b.size : k === 'mtime' ? a.mtime - b.mtime : 0)
      || d * a.name.localeCompare(b.name, getLang(), { numeric: true, sensitivity: 'base' }));
  };
  const dateFmt = new Intl.DateTimeFormat(getLang(), { dateStyle: 'short', timeStyle: 'short' });
  const itemEl = (f, i) => {
    const p = joinPath(dir, f.name);
    const thumb = mode === 'icons' && !f.dir && THUMB.includes(extOf(f.name)) && f.size < 20 * 1048576
      && h('img', { class: 'fx-thumb', alt: '', loading: 'lazy', draggable: 'false', src: fileUrl(p, '&view=1&m=' + f.mtime), onerror: (e) => e.target.replaceWith(fileIcon(f, true)) });
    return h('div', { class: 'fx-item', id: 'fx-i' + i, role: 'option', 'aria-selected': 'false', draggable: 'true', 'data-name': f.name, title: f.name },
      h('input', { type: 'checkbox', class: 'fx-check', tabindex: -1, 'aria-label': t('fx_select', f.name), onclick: (e) => { e.stopPropagation(); toggle(f.name); } }),
      h('span', { class: 'fx-name' }, thumb || fileIcon(f, mode === 'icons'), h('span', { class: 'fx-label' }, f.name)),
      h('span', { class: 'meta date' }, f.mtime ? dateFmt.format(f.mtime * 1000) : ''),
      h('span', { class: 'meta num' }, f.dir ? '' : fmtSize(f.size)));
  };
  const empty = (...c) => h('div', { class: 'fx-empty' }, ...c);
  const draw = () => {
    if (renaming) return;
    order();
    list.className = 'fx-items ' + mode;
    cols.classList.toggle('hidden', mode !== 'details' || !shown.length);
    sel = new Set([...sel].filter((n) => shown.some((f) => f.name === n)));
    if (!loaded) fill(list);
    else if (missing) fill(list, empty(fileIcon({ dir: true }, true), h('strong', {}, t('fx_not_found')), h('a', { href: filesHref('') }, t('root'))));
    else if (!items.length) fill(list, empty(fileIcon({ dir: true }, true), h('strong', {}, t('empty_folder')), h('span', {}, t('fx_empty_hint'))));
    else if (!shown.length) fill(list, empty(h('span', {}, t('fx_no_match', filter.trim()))));
    else fill(list, shown.map(itemEl));
    fill(cols, h('span', {}, allBox), [['name', t('fx_col_name')], ['mtime', t('fx_col_date')], ['size', t('fx_col_size')]].map(([k, l]) =>
      h('button', { type: 'button', class: { size: 'num', mtime: 'date' }[k] || '', title: t('fx_sort_by', l),
        onclick: () => { sort = [k, sort[0] === k ? -sort[1] : 1]; pref('mudesk-files-sort', sort.join(':')); draw(); } }, l, sort[0] === k && icon(sort[1] > 0 ? 'up' : 'down'))));
    drawSel();
  };
  const statusText = () => {
    const k = sel.size, bytes = items.filter((f) => sel.has(f.name) && !f.dir).reduce((s, f) => s + f.size, 0);
    return [shown.length === 1 ? t('fx_item') : t('fx_items', shown.length),
      k && (k === 1 ? t('fx_selected_one') : t('fx_selected', k)) + (bytes ? ' · ' + fmtSize(bytes) : '')].filter(Boolean).join(' · ');
  };
  const drawSel = () => {
    for (const el of list.querySelectorAll('.fx-item')) {
      const n = el.getAttribute('data-name'), on = sel.has(n);
      el.classList.toggle('sel', on);
      el.classList.toggle('focus', n === cur);
      el.setAttribute('aria-selected', String(on));
      el.querySelector('.fx-check').checked = on;
      if (n === cur) list.setAttribute('aria-activedescendant', el.getAttribute('id'));
    }
    list.classList.toggle('picking', sel.size > 0);
    allBox.checked = shown.length > 0 && shown.every((f) => sel.has(f.name));
    allBox.indeterminate = !allBox.checked && sel.size > 0;
    bDownload.disabled = bDelete.disabled = !sel.size;
    bRename.disabled = sel.size !== 1;
    if (!hot) info.textContent = loaded ? statusText() : '';
  };
  const drawUsage = () => {
    if (!quota) return fill(usageEl, t('used', fmtSize(usage)));
    const pct = Math.min(100, (usage / quota) * 100);
    fill(usageEl, h('span', { class: 'fx-meter' + (pct >= 95 ? ' full' : pct >= 80 ? ' near' : ''), 'aria-hidden': 'true' }, h('span', { style: `width:${pct.toFixed(1)}%` })),
      t('fx_used_of', fmtSize(usage), fmtSize(quota)));
  };
  const drawPath = () => {
    const parts = dir ? dir.split('/') : [];
    fill(pathEl, [['', t('root')], ...parts.map((n, i) => [parts.slice(0, i + 1).join('/'), n])].map(([p, l], i) => {
      const chev = icon('right');
      chev.setAttribute('class', 'ico chev');
      return [i > 0 && chev, h('button', { type: 'button', 'data-path': p, 'aria-current': p === dir ? 'location' : null, onclick: () => go(p) }, i === 0 && icon('home'), l)];
    }));
  };
  const nodeOf = (p) => [...tree.querySelectorAll('.fx-node')].find((x) => x.getAttribute('data-path') === p);
  const toggleNode = async (p, focus = false) => {
    if (FX.open.has(p)) FX.open.delete(p); else FX.open.add(p);
    if (FX.open.has(p) && !FX.kids.has(p)) await loadTree([p]);   // read when first opened
    drawTree();
    if (focus) nodeOf(p)?.focus();
  };
  const drawTree = () => {
    if (renaming) return;                                  // (drawn again once the name is given)
    const node = (p, depth) => {
      const known = FX.kids.get(p), sub = known ? known.names.map((n) => joinPath(p, n)) : [];
      const can = !known || sub.length > 0, open = can && FX.open.has(p) && !!known;   // not read yet: it may have folders
      return [h('div', { class: 'fx-node' + (p === dir ? ' current' : ''), role: 'treeitem', tabindex: p === dir ? 0 : -1, 'data-path': p, title: label(p), draggable: p ? 'true' : null,
        'aria-selected': String(p === dir), 'aria-expanded': can ? String(open) : null, 'aria-level': depth + 1, style: `--depth:${depth}`, onclick: () => go(p) },
        h('span', { class: 'twisty', onclick: (e) => { e.stopPropagation(); toggleNode(p); } }, can && icon(open ? 'down' : 'right')),
        p ? fileIcon({ dir: true }) : icon('home'), h('span', { class: 'label' }, label(p))),
        open && h('div', { role: 'group' }, sub.map((c) => node(c, depth + 1)),
          known.more && h('p', { class: 'muted small fx-more', style: `--depth:${depth + 1}` }, t('fx_tree_more')))];
    };
    const top = tree.scrollTop, had = tree.contains?.(document.activeElement) ? document.activeElement.getAttribute?.('data-path') : null;
    fill(tree, node('', 0));
    tree.scrollTop = top;
    if (had != null) nodeOf(had)?.focus();                // the focused folder drawn again keeps the keyboard
  };
  tree.addEventListener('keydown', (e) => {
    const nodes = [...tree.querySelectorAll('.fx-node')], i = nodes.indexOf(e.target), n = nodes[i];
    if (!n) return;
    const p = n.getAttribute('data-path'), exp = n.getAttribute('aria-expanded');
    const to = (j) => { const m = nodes[Math.max(0, Math.min(nodes.length - 1, j))]; nodes.forEach((x) => x.setAttribute('tabindex', -1)); m.setAttribute('tabindex', 0); m.focus(); };
    const k = { ArrowDown: () => to(i + 1), ArrowUp: () => to(i - 1), Home: () => to(0), End: () => to(nodes.length - 1), Enter: () => go(p), ' ': () => go(p),
      F2: () => p && renameFolder(p), Delete: () => p && removeFolder(p),
      ArrowRight: () => (exp === 'false' ? toggleNode(p, true) : exp === 'true' && to(i + 1)),
      ArrowLeft: () => (exp === 'true' ? toggleNode(p, true) : p && to(nodes.indexOf(nodeOf(parentOf(p))))) }[e.key];
    if (k) { e.preventDefault(); k(); }
  });

  // ---- loading
  /** Reads the folders of the folders paths (all the open ones by default: then the others are read again when opened). */
  const loadTree = (paths = null) => {
    const all = !paths;
    paths = (paths || [...FX.open]).slice(0, 200);
    return filesApi('tree', '', { body: JSON.stringify(paths) }).then((j) => {
      if (all) FX.kids = new Map();
      for (const [p, names, more] of j.dirs) FX.kids.set(p, { names, more });
      for (const p of paths) if (!j.dirs.some((d) => d[0] === p)) FX.open.delete(p);   // gone
      if (all) { drawTree(); tree.querySelector('.current')?.scrollIntoView?.({ block: 'nearest' }); }
    }, () => {});
  };
  const reload = async (all = false) => {
    if (all) loadTree();
    try {
      const j = await filesApi('list', dir, all ? { q: '&count=1' } : {});   // the folder counted again only when opened or refreshed
      [items, usage, quota, missing] = [j.items, j.usage ?? usage, j.quota || 0, false];
      FX.kids.set(dir, { names: j.items.filter((f) => f.dir).map((f) => f.name).sort((a, b) => a.localeCompare(b, getLang(), { numeric: true, sensitivity: 'base' })), more: false });
      drawTree();
    } catch (e) {
      items = [];
      if (e instanceof ApiError && e.message === 'not_found') missing = true; else if (!gone(e)) toast(errOf(e), true);
    }
    const first = !loaded;
    loaded = true;
    drawUsage();
    draw();
    if (first && FX.focus) {                              // where the keyboard was before changing folder
      const back = FX.from && parentOf(FX.from) === dir ? baseName(FX.from) : null;
      if (FX.focus === 'list') {
        if (back && byName(back)) only(back);
        list.focus();
      } else nodeOf(dir)?.focus();
      FX.focus = null;
    }
  };

  // ---- selection: click, Ctrl, Shift, the checkboxes, a frame drawn with the mouse; a tap opens on touch screens
  const toggle = (n) => { if (sel.has(n)) sel.delete(n); else sel.add(n); anchor = cur = n; drawSel(); };
  const only = (n) => { sel = new Set([n]); anchor = cur = n; drawSel(); };
  const range = (to, add) => {
    const a = shown.findIndex((f) => f.name === anchor), b = shown.findIndex((f) => f.name === to);
    if (!add) sel = new Set();
    if (a < 0) sel.add(to); else for (let i = Math.min(a, b); i <= Math.max(a, b); i++) sel.add(shown[i].name);
    cur = to;
    drawSel();
  };
  const itemOf = (e) => e.target.closest?.('.fx-item');
  let band = null, banded = false;
  list.addEventListener('pointerdown', (e) => {
    touch = e.pointerType === 'touch';
    if (e.button !== 0 || e.pointerType !== 'mouse' || e.target !== list || renaming) return;
    const box = list.getBoundingClientRect(), at = (m) => [m.clientX - box.left + list.scrollLeft, m.clientY - box.top + list.scrollTop];
    const [x0, y0] = at(e), base = e.ctrlKey || e.metaKey ? new Set(sel) : new Set();
    const boxes = [...list.querySelectorAll('.fx-item')].map((el) => [el.getAttribute('data-name'), el.offsetLeft, el.offsetTop, el.offsetWidth, el.offsetHeight]);
    const move = (m) => {
      const [x1, y1] = at(m);
      if (!banded && Math.hypot(x1 - x0, y1 - y0) < 5) return;
      banded = true;
      const [l, tp, r, b] = [Math.min(x0, x1), Math.min(y0, y1), Math.max(x0, x1), Math.max(y0, y1)];
      band ??= list.appendChild(h('div', { class: 'fx-band' }));
      Object.assign(band.style, { left: l + 'px', top: tp + 'px', width: r - l + 'px', height: b - tp + 'px' });
      sel = new Set(base);
      for (const [n, x, y, w, ht] of boxes) if (x < r && x + w > l && y < b && y + ht > tp) { if (base.has(n)) sel.delete(n); else sel.add(n); }
      drawSel();
    };
    const end = () => { list.removeEventListener('pointermove', move); band?.remove(); band = null; setTimeout(() => { banded = false; }); };
    list.setPointerCapture?.(e.pointerId);
    list.addEventListener('pointermove', move);
    list.addEventListener('pointerup', end, { once: true });
    list.addEventListener('pointercancel', end, { once: true });
  });
  list.addEventListener('click', (e) => {
    if (renaming) return;
    const it = itemOf(e), n = it?.getAttribute('data-name');
    if (!it) { if (e.target === list && !banded && !e.ctrlKey && !e.metaKey && !e.shiftKey && sel.size) { sel = new Set(); drawSel(); } return; }
    if (e.shiftKey) range(n, e.ctrlKey || e.metaKey);
    else if (e.ctrlKey || e.metaKey || (touch && sel.size)) toggle(n);
    else if (touch) open(n);
    else only(n);
  });
  list.addEventListener('dblclick', (e) => { const it = itemOf(e); if (it && !renaming) open(it.getAttribute('data-name')); });
  let typed = '', typedAt = 0;
  const perRow = () => {
    const els = [...list.querySelectorAll('.fx-item')];
    let n = 0;
    while (n < els.length && els[n].offsetTop === els[0].offsetTop) n++;
    return Math.max(1, n);
  };
  const showCur = () => [...list.querySelectorAll('.fx-item')].find((x) => x.getAttribute('data-name') === cur)?.scrollIntoView?.({ block: 'nearest' });
  list.addEventListener('keydown', (e) => {
    if (renaming || (e.target !== list && !e.target.classList?.contains('fx-check'))) return;   // (a box ticked with the mouse keeps the focus)
    const ctrl = e.ctrlKey || e.metaKey, i = shown.findIndex((f) => f.name === cur), step = mode === 'icons' ? perRow() : 1;
    const focusAt = (j) => {
      const f = shown[Math.max(0, Math.min(shown.length - 1, j))];
      if (!f) return;
      if (e.shiftKey) range(f.name, ctrl);
      else if (ctrl) { cur = f.name; drawSel(); } else only(f.name);
      showCur();
    };
    if ((e.key === 'ArrowUp' && e.altKey) || e.key === 'Backspace') { e.preventDefault(); if (dir) go(parentOf(dir)); return; }
    if (ctrl && e.key.toLowerCase() === 'a') { e.preventDefault(); sel = new Set(shown.map((f) => f.name)); drawSel(); return; }
    const typing = e.key === ' ' && typed && performance.now() - typedAt < 800;   // a space within a name being typed
    const k = typing ? null : {
      ArrowDown: () => focusAt(i < 0 ? 0 : i + step), ArrowUp: () => focusAt(i < 0 ? 0 : i - step),
      ArrowRight: () => mode === 'icons' && focusAt(i + 1), ArrowLeft: () => mode === 'icons' && focusAt(i - 1),
      Home: () => focusAt(0), End: () => focusAt(shown.length - 1),
      Enter: () => { const s = selected(); if (s.length === 1) open(s[0]); else if (s.length) download(s); },
      Delete: () => remove(selected()), F2: () => sel.size === 1 && rename(selected()[0]),
      Escape: () => { sel = new Set(); drawSel(); }, ' ': () => cur && (ctrl ? toggle(cur) : only(cur)),
    }[e.key];
    if (k) { e.preventDefault(); k(); return; }
    if (e.key.length === 1 && !ctrl && !e.altKey) {   // typing jumps to the next name that starts so
      if (typing) e.preventDefault();                    // (the space would scroll the list)
      typed = (performance.now() - typedAt < 800 ? typed : '') + norm(e.key);
      typedAt = performance.now();
      const from = typed.length > 1 ? Math.max(i, 0) : i + 1, f = [...shown.slice(from), ...shown.slice(0, from)].find((x) => norm(x.name).startsWith(typed));
      if (f) { only(f.name); showCur(); }
    }
  });
  list.addEventListener('contextmenu', (e) => {
    if (renaming) return;
    e.preventDefault();
    const it = itemOf(e);
    if (it && !sel.has(it.getAttribute('data-name'))) only(it.getAttribute('data-name'));
    if (!it && sel.size) { sel = new Set(); drawSel(); }
    const names = selected(), one = names.length === 1 ? byName(names[0]) : null;
    const [x, y] = e.clientX || e.clientY ? [e.clientX, e.clientY] : [list.getBoundingClientRect().left + 40, list.getBoundingClientRect().top + 40];   // from the keyboard
    menu(x, y, it ? [
      one && (one.dir || THUMB.includes(extOf(one.name))) && [t('fx_open'), one.dir ? 'folder' : 'file', () => open(one.name)],
      [names.length > 1 || one?.dir ? t('fx_download_zip') : t('download'), 'download', () => download(names)],
      one && [t('fx_rename'), 'edit', () => rename(one.name)],
      [t('delete'), 'trash', () => remove(names), 'danger'],
    ] : [
      [t('new_folder'), 'folderPlus', () => newFolder()], [t('upload'), 'upload', () => pick.click()], [t('fx_upload_folder'), 'folderUp', () => pickDir.click()],
      '-', [t('fx_select_all'), 'check', () => { sel = new Set(shown.map((f) => f.name)); drawSel(); }], [t('fx_refresh'), 'refresh', () => reload(true)],
    ]);
  });

  // ---- actions
  const open = (n) => {
    const f = byName(n);
    if (!f) return;
    if (f.dir) go(joinPath(dir, n));
    else if (THUMB.includes(extOf(n))) window.open(fileUrl(joinPath(dir, n), '&view=1'), '_blank', 'noopener');   // an image: shown in a tab
    else download([n]);
  };
  const saveUrl = (url) => { const a = h('a', { href: url, download: '' }); document.body.append(a); a.click(); a.remove(); };
  const downloadFrom = async (base, names) => {
    if (!names.length) return;
    if (base === dir && names.length === 1 && !isDir(names[0])) return saveUrl(fileUrl(joinPath(dir, names[0])));
    // asked first (too big: said here, not saved as a file), the names in the body (hundreds do not fit in an address)
    const j = await attempt(() => filesApi('zip', base, { q: '&check=1', body: JSON.stringify(names) }));
    if (j?.id) saveUrl('files.php?a=zip&z=' + encodeURIComponent(j.id));
  };
  const download = (names) => downloadFrom(dir, names);
  /** A folder renamed or moved: the tree keeps it open, and the page follows it when it is where we are. */
  const followMove = (from, to) => {
    for (const o of [...FX.open]) if (o === from || o.startsWith(from + '/')) { FX.open.delete(o); FX.open.add(to + o.slice(from.length)); }
    return dir === from || dir.startsWith(from + '/') ? to + dir.slice(from.length) : null;
  };
  /** Renames a folder of the tree in place (F2, or its menu). */
  const renameFolder = (p) => {
    const n = nodeOf(p), old = baseName(p);
    if (!p || !n || renaming) return;
    renaming = true;
    n.setAttribute('draggable', 'false');
    const input = h('input', { class: 'fx-rename', value: old, spellcheck: 'false', 'aria-label': t('fx_rename') });
    let over = false;
    const end = async (save) => {
      if (over) return;
      over = true;
      renaming = false;
      const v = input.value.trim(), to = joinPath(parentOf(p), v);
      if (!save || !v || v === old || /[\\/:*?"<>|]/.test(v)) {
        if (save && v && v !== old) toast(errText('invalid_name'), true);
        drawTree();
        draw();
        nodeOf(p)?.focus();
        return;
      }
      if (!await attempt(() => filesApi('move', p, { q: '&to=' + encodeURIComponent(to) }))) { drawTree(); draw(); nodeOf(p)?.focus(); return; }
      const next = followMove(p, to);
      if (next !== null) go(next); else { await reload(true); nodeOf(to)?.focus(); }
    };
    input.addEventListener('keydown', (e) => {
      e.stopPropagation();
      if (e.key === 'Enter' || e.key === 'Escape') { e.preventDefault(); end(e.key === 'Enter'); }
    });
    input.addEventListener('blur', () => end(true));
    for (const ev of ['click', 'dblclick', 'pointerdown', 'contextmenu', 'dragstart']) input.addEventListener(ev, (e) => e.stopPropagation());
    n.querySelector('.label').replaceWith(input);
    input.focus();
    input.select?.();
  };
  /** Deletes a folder of the tree after asking; when we are in it, the page goes to its parent. */
  const removeFolder = async (p) => {
    if (!p || !await confirmDialog(t('fx_delete_folder', baseName(p)))) return;
    try { await filesApi('delete', p); } catch (e) { if (!gone(e)) toast(errOf(e), true); return; }
    for (const o of [...FX.open]) if (o === p || o.startsWith(p + '/')) FX.open.delete(o);
    if (dir === p || dir.startsWith(p + '/')) go(parentOf(p)); else await reload(true);
  };
  /** A new folder inside a folder of the tree, named there at once. */
  const newFolderIn = async (p) => {
    if (p === dir) return newFolder();
    const j = await attempt(() => filesApi('list', p));
    if (!j) return;
    const have = new Set(j.items.map((f) => f.name.toLowerCase()));
    let name = t('new_folder');
    for (let i = 2; have.has(name.toLowerCase()); i++) name = `${t('new_folder')} (${i})`;
    if (!await attempt(() => filesApi('mkdir', p, { q: '&n=' + encodeURIComponent(name) }))) return;
    FX.open.add(p);
    await loadTree([p]);
    drawTree();
    renameFolder(joinPath(p, name));
  };
  tree.addEventListener('contextmenu', (e) => {
    const n = e.target.closest?.('.fx-node');
    if (!n || renaming) return;
    e.preventDefault();
    const p = n.getAttribute('data-path'), r = n.getBoundingClientRect();
    const [x, y] = e.clientX || e.clientY ? [e.clientX, e.clientY] : [r.left + 24, r.top + r.height];   // from the keyboard
    n.classList.add('target');
    menu(x, y, [
      p !== dir && [t('fx_open'), 'folder', () => go(p)],
      [t('new_folder'), 'folderPlus', () => newFolderIn(p)],
      p && [t('fx_download_zip'), 'download', () => downloadFrom(parentOf(p), [baseName(p)])],
      p && [t('fx_rename'), 'edit', () => renameFolder(p)],
      p && [t('delete'), 'trash', () => removeFolder(p), 'danger'],
      !p && [t('fx_refresh'), 'refresh', () => reload(true)],
    ], () => n.classList.remove('target'));
  });
  const rename = (n) => {
    const it = [...list.querySelectorAll('.fx-item')].find((x) => x.getAttribute('data-name') === n), f = byName(n);
    if (!it || !f || renaming) return;
    renaming = true;
    it.setAttribute('draggable', 'false');
    const input = h('input', { class: 'fx-rename', value: n, spellcheck: 'false', 'aria-label': t('fx_rename') });
    let over = false;
    const end = async (save) => {
      if (over) return;
      over = true;
      renaming = false;
      const v = input.value.trim();
      if (!save || !v || v === n) { draw(); list.focus(); return; }
      if (/[\\/:*?"<>|]/.test(v)) { toast(errText('invalid_name'), true); draw(); list.focus(); return; }
      if (await attempt(() => filesApi('move', joinPath(dir, n), { q: '&to=' + encodeURIComponent(joinPath(dir, v)) }))) {
        sel = new Set([v]);
        anchor = cur = v;
        if (f.dir) followMove(joinPath(dir, n), joinPath(dir, v));
      }
      await reload(f.dir);
      list.focus();
    };
    input.addEventListener('keydown', (e) => {
      e.stopPropagation();
      if (e.key === 'Enter' || e.key === 'Escape') { e.preventDefault(); end(e.key === 'Enter'); }
    });
    input.addEventListener('blur', () => end(true));
    for (const ev of ['click', 'dblclick', 'pointerdown', 'contextmenu']) input.addEventListener(ev, (e) => e.stopPropagation());
    it.querySelector('.fx-label').replaceWith(input);
    input.focus();
    const dot = f.dir ? -1 : n.lastIndexOf('.');
    input.setSelectionRange?.(0, dot > 0 ? dot : n.length);   // the name without its extension, as in a file explorer
  };
  let making = false;
  const newFolder = async () => {
    if (making) return;
    making = true;
    try { await makeFolder(); } finally { making = false; }
  };
  const makeFolder = async () => {
    const have = new Set(items.map((f) => f.name.toLowerCase()));
    let name = t('new_folder');
    for (let i = 2; have.has(name.toLowerCase()); i++) name = `${t('new_folder')} (${i})`;
    if (!await attempt(() => filesApi('mkdir', dir, { q: '&n=' + encodeURIComponent(name) }))) return;
    filter = search.value = '';
    sel = new Set([name]);
    anchor = cur = name;
    await reload(true);
    rename(name);                                          // named at once, as in a file explorer
  };
  const remove = async (names) => {
    if (!names.length) return;
    const dirs = names.filter(isDir).length;
    if (!await confirmDialog(names.length > 1 ? t('fx_delete_many', names.length) : dirs ? t('fx_delete_folder', names[0]) : t('confirm_delete', names[0]))) return;
    const errs = [];
    for (const n of names) await filesApi('delete', joinPath(dir, n)).catch((e) => gone(e) || errs.push(errOf(e)));
    if (errs.length) toast(errs[0] + (errs.length > 1 ? ` (+${errs.length - 1})` : ''), true);
    sel = new Set();
    await reload(dirs > 0);
  };
  const moveTo = async (d, target) => {
    const errs = [];
    let ok = 0, next = null;
    for (const n of d.names) {
      const from = joinPath(d.from, n), to = joinPath(target, n);
      await filesApi('move', from, { q: '&to=' + encodeURIComponent(to) }).then(() => { ok++; next = followMove(from, to) ?? next; }, (e) => gone(e) || errs.push(errOf(e)));
    }
    if (errs.length) toast(errs[0] + (errs.length > 1 ? ` (+${errs.length - 1})` : ''), true);
    if (ok) toast(ok === 1 ? t('fx_moved', label(target)) : t('fx_moved_many', ok, label(target)));
    sel = new Set();
    if (next !== null) go(next); else await reload(true);
  };
  /** Uploads to target what was dropped or picked; asks first when something with the same name is there. */
  const upload = async (target, got) => {
    let list0;
    try { list0 = await got; } catch (e) { if (!gone(e)) toast(errOf(e), true); return; }
    let { files, dirs } = list0;
    if (!files.length && !dirs.length) return;
    const tops = [...new Set([...files.map((f) => f.path), ...dirs].map((p) => p.split('/')[0]))];
    const there = target === dir ? items.map((f) => f.name) : ((await attempt(() => filesApi('list', target)))?.items || []).map((f) => f.name);
    const have = new Set(there.map((n) => n.toLowerCase()));   // Windows does not tell names apart by case
    const clash = tops.filter((n) => have.has(n.toLowerCase()));
    let how = null;
    if (clash.length) {
      how = await modal(t('fx_replace_title'), h('div', {}, h('p', {}, clash.length === 1 ? t('fx_replace_one', clash[0]) : t('fx_replace_many', clash.length)),
        h('p', { class: 'muted small' }, t('fx_replace_note'))),
      (close) => [btn(t('cancel'), () => close(null)), btn(t('fx_skip'), () => close('skip')), btn(t('fx_replace'), () => close('replace'), 'primary')]);
      if (!how) return;
      if (how === 'skip') {
        const skip = new Set(clash.map((n) => n.toLowerCase())), keep = (p) => !skip.has(p.split('/')[0].toLowerCase());
        files = files.filter((f) => keep(f.path));
        dirs = dirs.filter(keep);
      }
    }
    const bytes = files.reduce((n, f) => n + f.file.size, 0);
    if (quota && how !== 'replace' && bytes > quota - usage) { toast(errText('quota'), true); return; }   // the server checks it anyway
    if (files.length || dirs.length) queueUpload(target, files, dirs);
  };
  pick.addEventListener('change', () => {
    const files = [...pick.files].map((f) => ({ path: f.name, file: f }));
    pick.value = '';
    upload(dir, Promise.resolve({ files, dirs: [] }));
  });
  pickDir.addEventListener('change', () => {                // a folder (no empty folders: the browser does not give them)
    const files = [...pickDir.files].map((f) => ({ path: f.webkitRelativePath || f.name, file: f }));
    const dirs = [...new Set(files.flatMap((f) => { const d = f.path.split('/').slice(0, -1); return d.map((_, i) => d.slice(0, i + 1).join('/')); }))];
    pickDir.value = '';
    upload(dir, Promise.resolve({ files, dirs }));
  });

  // ---- dragging: items onto a folder (list, tree, path) are moved; files and folders from the computer are uploaded there
  list.addEventListener('dragstart', (e) => {
    const it = itemOf(e);
    if (!it || renaming) return;
    const n = it.getAttribute('data-name');
    if (!sel.has(n)) only(n);
    const names = selected(), dt = e.dataTransfer, abs = (u) => new URL(u, location.href).href;
    fxDrag = { from: dir, names, key: dragKey() };
    it.addEventListener('dragend', () => { fxDrag = null; highlight(null); }, { once: true });
    dt.effectAllowed = 'copyMove';
    dt.setData(DRAG_TYPE, JSON.stringify(fxDrag));
    // dropped on the desktop of the computer (Chrome, Edge): downloaded there; folders and several items as a ZIP
    const zip = abs(zipUrl(dir, names));                    // (an address of more than 2 KB is refused by IIS: then no download)
    if (names.length === 1 && !isDir(n)) dt.setData('DownloadURL', `application/octet-stream:${n}:${abs(fileUrl(joinPath(dir, n)))}`);
    else if (zip.length < 2000) dt.setData('DownloadURL', `application/zip:${names.length === 1 ? n : baseName(dir) || 'MuDesk'}.zip:${zip}`);
    if (names.length > 1) {
      const ghost = h('div', { class: 'fx-ghost' }, fileIcon({ dir: false, name: '' }), t('fx_n_items', names.length));
      document.body.append(ghost);
      dt.setDragImage?.(ghost, 14, 14);
      setTimeout(() => ghost.remove());
    }
  });
  list.addEventListener('dragend', () => { fxDrag = null; highlight(null); });
  tree.addEventListener('dragstart', (e) => {
    const p = e.target.closest?.('.fx-node')?.getAttribute('data-path');
    if (!p || renaming) return;
    fxDrag = { from: parentOf(p), names: [baseName(p)], key: dragKey() };
    e.target.closest('.fx-node').addEventListener('dragend', () => { fxDrag = null; highlight(null); }, { once: true });
    e.dataTransfer.effectAllowed = 'copyMove';
    e.dataTransfer.setData(DRAG_TYPE, JSON.stringify(fxDrag));
    e.dataTransfer.setData('DownloadURL', `application/zip:${baseName(p)}.zip:${new URL(zipUrl(parentOf(p), [baseName(p)]), location.href).href}`);
  });
  tree.addEventListener('dragend', () => { fxDrag = null; highlight(null); });
  /** What is being moved: this drag's own data (never a drag left over), from this window or, with this browser's key, another. */
  const dragOf = (e) => {
    let raw = '';
    try { raw = e.dataTransfer.getData(DRAG_TYPE); } catch { /* not readable */ }
    if (fxDrag && raw === JSON.stringify(fxDrag)) return fxDrag;
    try {                                                  // from another window of the application
      const d = JSON.parse(raw), key = dragKey();         // any page can set this type: our key or nothing
      return key && d.key === key && typeof d.from === 'string' && Array.isArray(d.names) && d.names.every((n) => typeof n === 'string') ? d : null;
    } catch { return null; }
  };
  const dropKind = (e, target) => {
    const types = [...(e.dataTransfer?.types || [])];
    if (types.includes(DRAG_TYPE)) {
      const d = fxDrag;                                    // (only known here when dragged from this window)
      return d && (target === d.from || d.names.some((n) => { const s = joinPath(d.from, n); return target === s || target.startsWith(s + '/'); })) ? null : 'move';
    }
    return types.includes('Files') ? 'copy' : null;
  };
  let hot = null, hotTimer = 0;
  const highlight = (el, text = '') => {
    if (hot !== el) {
      hot?.classList.remove('drop');
      el?.classList.add('drop');
      hot = el;
      clearTimeout(hotTimer);
      if (el?.getAttribute('aria-expanded') === 'false') hotTimer = setTimeout(() => toggleNode(el.getAttribute('data-path')), 800);   // a closed folder of the tree opens
    }
    if (el === main) main.setAttribute('data-drop', text);
    info.textContent = el ? text : loaded ? statusText() : '';
  };
  const dropZone = (el, resolve) => {
    el.addEventListener('dragover', (e) => {
      const r = resolve(e), how = r && dropKind(e, r[0]);
      if (!how) return;
      e.preventDefault();
      e.stopPropagation();
      e.dataTransfer.dropEffect = how;
      const what = !fxDrag ? '' : fxDrag.names.length === 1 ? `«${fxDrag.names[0]}» ` : t('fx_n_items', fxDrag.names.length) + ' ';
      highlight(r[1], how === 'move' ? t('fx_drop_move', what, label(r[0])) : t('fx_drop_upload', label(r[0])));
    });
    el.addEventListener('dragleave', (e) => { if (!e.relatedTarget || !el.contains?.(e.relatedTarget)) highlight(null); });
    el.addEventListener('drop', (e) => {
      const r = resolve(e), how = r && dropKind(e, r[0]);
      highlight(null);
      if (!how) return;
      e.preventDefault();
      e.stopPropagation();
      if (how === 'move') { const d = dragOf(e); fxDrag = null; if (d) moveTo(d, r[0]); return; }
      const dt = e.dataTransfer;                           // read now: the items go once the event is over
      const entries = Array.from(dt.items || []).filter((x) => x.kind === 'file').map((x) => x.webkitGetAsEntry?.());
      const files = Array.from(dt.files || []).map((f) => ({ path: f.name, file: f }));
      upload(r[0], entries.length && entries.every(Boolean) ? droppedItems(entries) : Promise.resolve({ files, dirs: [] }));
    });
  };
  dropZone(main, (e) => { const it = itemOf(e), f = it && byName(it.getAttribute('data-name')); return f?.dir ? [joinPath(dir, f.name), it] : [dir, main]; });
  dropZone(tree, (e) => { const n = e.target.closest?.('.fx-node'); return n && [n.getAttribute('data-path'), n]; });
  dropZone(pathEl, (e) => { const b = e.target.closest?.('button'); return b && [b.getAttribute('data-path'), b]; });

  drawPath();
  drawTree();
  draw();
  reload(true);
  setTimeout(() => { if (!loaded && list.isConnected) fill(list, h('p', { class: 'muted fx-loading' }, t('loading'))); }, 300);
  setTimeout(drawUp);                                      // an upload started in another folder goes on
  return root;
}

// ------------------------------------------------------------------ profile

function viewProfile() {
  const u = S.user;
  // back from linking the account to the single sign-on provider's (oidc.php): said once
  const linked = new URLSearchParams(location.search).get('oidc_link');
  if (linked) {
    history.replaceState(null, '', location.pathname + location.hash);
    setTimeout(() => toast(t(linked === 'ok' ? 'oidc_link_ok' : 'oidc_link_failed'), linked !== 'ok'), 0);
  }
  // a local account is linked to it by its user, signed in here (never by a name the provider gives: see oidc.php)
  // (with the password again, as a passkey or an authenticator app: see api.php)
  const oidcErr = errBox();
  const oidcPw = h('input', { type: 'password', placeholder: t('current_password'), autocomplete: 'current-password' });
  // (one linked and made administrator later does not sign in with it, see oidc.php: no card that says so)
  const oidcCard = (u.oidc_link || (u.oidc_linked && (u.role !== 'admin' || u.source === 'oidc'))) && h('div', { class: 'card' }, h('h2', {}, t('oidc_account')),
    u.oidc_linked ? h('p', { class: 'muted' }, t('oidc_account_linked'))
      : [h('p', { class: 'small muted' }, t('oidc_account_help', u.oidc_link)),
        h('div', { class: 'row' }, oidcPw, btn(t('oidc_account_link', u.oidc_link),
          () => attempt(async () => { location.href = (await api('oidc.link', { password: oidcPw.value })).url; }, oidcErr), 'primary')), oidcErr]);
  const twofa = h('div', {});
  const draw2fa = () => {
    if (S.user.totp) {
      const err = errBox();
      const pw = h('input', { type: 'password', placeholder: t('current_password'), autocomplete: 'current-password' });
      fill(twofa, h('p', {}, h('span', { class: 'badge on' }, t('twofa_on'))),
        !S.user.totp_required && h('div', { class: 'row' }, pw, btn(t('disable'), () => attempt(async () => { await api('totp.disable', { password: pw.value }); render(); }, err), 'danger')), err);
    } else {
      const err = errBox();
      const pw = h('input', { type: 'password', placeholder: t('current_password'), autocomplete: 'current-password' });
      fill(twofa, needSecond() ? h('p', { class: 'error' }, t('twofa_required')) : h('p', {}, h('span', { class: 'badge' }, t('twofa_off'))),
        h('div', { class: 'row' }, pw, btn(t('enable'), () => attempt(async () => {
          const j = await api('totp.begin', { password: pw.value });
          const code = h('input', { inputmode: 'numeric', maxlength: 6, placeholder: '000000', autocomplete: 'one-time-code' });
          const qr = h('div', { class: 'qr' });
          try { qr.append(qrSvg(j.uri, 5)); } catch { /* too long for a QR code: the key below is typed in by hand */ }
          fill(twofa, h('p', {}, t('twofa_scan')), qr, h('p', { class: 'mono small' }, j.secret),
            field(t('code'), code), err, btn(t('verify'), () => attempt(async () => { await api('totp.enable', { code: code.value.trim() }); toast(t('saved')); render(); }, err), 'primary'));
        }, err), 'primary')), err);
    }
  };
  draw2fa();
  const langSel = select('lang', { '': t('lang_auto', LANGS[browserLang()]), ...LANGS }, u.lang);
  const pkErr = errBox();
  const pkName = h('input', { placeholder: t('passkey_name'), maxlength: 40 });
  const pkPass = h('input', { type: 'password', placeholder: t('current_password'), autocomplete: 'current-password' });
  const passkeys = h('div', {},
    h('p', { class: 'muted small' }, t('passkey_help')),
    u.passkeys.length ? h('table', { class: 'list' }, u.passkeys.map((p) => h('tr', {},
      h('td', {}, p.name), h('td', { class: 'small muted' }, fmtDate(p.created)),
      h('td', {}, h('span', { class: 'badge' + (p.passwordless ? ' on' : '') }, t(p.passwordless ? 'passkey_passwordless' : 'passkey_second'))),
      h('td', {}, btn(t('delete'), () => attempt(async () => { await api('passkey.delete', { id: p.id, password: pkPass.value }); render(); }, pkErr), 'small danger'))))) : null,
    u.passkeys.length || hasPasskeys ? h('div', { class: 'row' }, pkPass) : null,   // asked to add or delete one
    hasPasskeys ? h('div', { class: 'row' }, pkName, btn(t('passkey_add'), () => attempt(async () => {
      const { options } = await api('passkey.create.begin', { password: pkPass.value });
      const made = await api('passkey.create', { name: pkName.value, ...(await passkeyCreate(options)) });
      const a = await passkeyGet(made.options);          // second touch: the PRF output lets the passkey replace the password
      if (a.prf) await api('passkey.prf', { id: made.id, ...a });
      toast(t(a.prf ? 'passkey_added_full' : 'passkey_added_second'));
      await loadState();
      render();
    }, pkErr), 'primary')) : h('p', { class: 'error' }, t('passkey_unsupported')),
    pkErr);
  langSel.addEventListener('change', () => attempt(async () => { await api('profile.lang', { lang: langSel.value }); setLang(langSel.value || browserLang()); render(); }));
  return h('div', {},
    h('h1', {}, t('profile')),
    needSecond() && h('p', { class: 'warn banner', role: 'alert' }, t('twofa_needed')),
    h('div', { class: 'card' }, h('h2', {}, t('language')), langSel),
    u.source !== 'oidc' && h('div', { class: 'card' }, h('h2', {}, t('twofa')), twofa),
    u.source !== 'oidc' && h('div', { class: 'card' }, h('h2', {}, t('passkeys')), passkeys),
    h('div', { class: 'card' }, h('h2', {}, t('change_password')), u.source ? h('p', { class: 'muted' }, t('password_external_' + u.source)) : passwordForm(() => {})),
    oidcCard,
    profileActivity());
}

/**
 * Recordings (#/recordings): the ones the user started in their own sessions, watched, downloaded as a video and deleted
 * (after asking). In the menu of every user, administrators too (every one is in the administration); a user who may not
 * record now is told so in a notice.
 */
function viewMyRecordings() {
  const box = h('div', { class: 'table-wrap' }, t('loading'));
  const err = errBox();
  const load = () => attempt(async () => {
    const { recordings: list } = await api('recordings.mine');
    fill(box, list.length ? h('table', { class: 'list' },
      h('thead', {}, h('tr', {}, [t('started'), t('conn_name'), t('rec_length'), t('size'), ''].map((x) => h('th', {}, x)))),
      h('tbody', {}, list.map((r) => h('tr', {},
        h('td', { class: 'small nowrap' }, fmtDate(r.started)), h('td', {}, r.conn),
        h('td', { class: 'small nowrap' }, r.running ? h('span', { class: 'badge rec' }, t('rec_badge')) : r.ended ? clockText((r.seconds || 0) * 1000) : '—'),
        h('td', { class: 'small nowrap' }, fmtSize(r.bytes || 0)),
        h('td', { style: 'text-align:right;white-space:nowrap' },
          btn('', () => { location.hash = '#/rec/' + r.id; }, 'small', 'play', t('rec_play')),
          canDownload(r) && btn('', () => downloadRecordingVideo(r.id, r), 'small', 'download', t('rec_video')),
          !r.running && btn('', () => attempt(async () => {   // (one left unclosed by a process killed: deleted too)
            if (!await confirmDialog(t('rec_delete_q'))) return;
            await api('recordings.delete', { id: r.id });
            toast(t('rec_deleted'));
            load();
          }, err), 'small danger', 'trash', t('delete')))))))
      : h('p', { class: 'muted' }, t('my_recs_none')), err);
  }, err);
  load();
  // a user who may not record their sessions now (the setting off; an administrator always may): said in a notice
  return h('div', {}, h('div', { class: 'toolbar' }, h('h1', {}, t('my_recs')), h('span', { class: 'spacer' }), btn('', load, 'small', 'refresh')),
    !S.user.record_own && h('p', { class: 'warn banner', role: 'status' }, t('my_recs_off')),
    h('div', { class: 'card' }, h('p', { class: 'muted small' }, t('my_recs_help')), box));
}

/** The user's own open remote sessions and trusted browsers, each one with a button to end or forget it. */
function profileActivity() {
  const sessions = h('div', { class: 'table-wrap' }, t('loading'));
  const browsers = h('div', { class: 'table-wrap' });
  const err = errBox();
  const head = (...cols) => h('thead', {}, h('tr', {}, cols.map((x) => h('th', {}, x))));
  const forget = (what) => attempt(async () => drawBrowsers((await api('profile.browser.forget', what)).browsers), err);
  const drawBrowsers = (list) => fill(browsers, h('p', { class: 'muted small' }, t('browsers_help')),
    list.length ? h('table', { class: 'list' }, head(t('browser'), t('browser_added'), t('browser_used'), ''), h('tbody', {}, list.map((b) => h('tr', {},
      h('td', {}, b.name || t('browser_unknown'), b.current && [' ', h('span', { class: 'badge on' }, t('this_browser'))]),
      h('td', { class: 'small muted' }, b.added ? fmtDate(b.added) : '-', b.ip && ' · ' + b.ip),
      h('td', { class: 'small muted' }, b.used ? fmtDate(b.used) : '-'),
      h('td', { style: 'text-align:right' }, btn(t('forget'), () => forget({ id: b.id }), 'small danger'))))))
      : h('p', { class: 'muted' }, t('no_browsers')),
    list.some((b) => !b.current) && btn(t('forget_others'), () => forget({ others: true }), 'small danger'));
  const load = () => attempt(async () => {
    const j = await api('profile.activity');
    fill(sessions, j.sessions.length ? h('table', { class: 'list' }, head(t('conn_name'), t('host'), t('started'), t('origin'), ''),
      h('tbody', {}, j.sessions.map((s) => h('tr', {}, h('td', {}, s.conn), h('td', { class: 'mono small' }, s.host), h('td', { class: 'small' }, fmtDate(s.started)),
        h('td', { class: 'mono small' }, s.ip), h('td', { style: 'text-align:right' },
          btn(t('terminate'), () => attempt(async () => { await api('profile.session.kill', { sid: s.sid }); setTimeout(load, 1500); }, err), 'small danger'))))))
      : h('p', { class: 'muted' }, t('no_own_sessions')));
    drawBrowsers(j.browsers);
  }, err);
  load();
  return [h('div', { class: 'card' }, h('h2', {}, t('own_sessions')), sessions), h('div', { class: 'card' }, h('h2', {}, t('browsers')), browsers, err)];
}

// ------------------------------------------------------------------ administration

function viewAdmin(tab) {
  const tabs = S.user.role === 'auditor' ? ['audit', 'sessions', 'recordings', 'status'] : ['users', 'groups', 'conns', 'settings', 'sessions', 'recordings', 'audit', 'status', 'backup', 'traces'];
  tab = tabs.includes(tab) ? tab : tabs[0];
  const body = { users: adminUsers, groups: adminGroups, conns: adminConns, settings: adminSettings, sessions: adminSessions, recordings: adminRecordings, audit: adminAudit,
    status: adminStatus, backup: adminBackup, traces: adminTraces }[tab] || adminUsers;
  return h('div', {}, h('h1', {}, t('nav_admin')),
    h('nav', { class: 'tabs' }, tabs.map((k) => h('a', { href: '#/admin/' + k, class: k === tab ? 'active' : '' }, t(k)))),
    body());
}

/**
 * The gateway's status: now (sessions, guests, recordings, the PHP processes and memory they take, the disk, the problems of
 * yesterday and today, the server) and the use of the last 30 days (sessions a day, most at once, the computers used most),
 * each chart with its table. Refreshed by hand; a refresh keeps what is shown, dimmed, until the answer comes.
 */
function adminStatus() {
  const err = errBox();
  const now = h('div', { class: 'status-now' }, t('loading'));
  const use = h('div', { class: 'status-use' }, t('loading'));
  const num = (n, d = 0) => Number(n).toLocaleString(getLang(), { maximumFractionDigits: d, minimumFractionDigits: d });
  const tile = (label, value, note) => h('div', { class: 'tile' }, h('span', { class: 'tile-label' }, label), h('span', { class: 'tile-value' }, value),
    note && h('span', { class: 'tile-note' }, note));
  // a ratio against its limit: the fill's colour says how close (accent, then warning, then danger), the track the same hue
  const meter = (label, used, total, text) => {
    const r = total > 0 ? Math.min(1, used / total) : 0;
    return h('div', { class: 'meter-row' }, h('span', { class: 'tile-label' }, label),
      h('div', { class: 'meter' + (r >= 0.9 ? ' danger' : r >= 0.7 ? ' warn' : ''), role: 'meter', 'aria-valuemin': 0, 'aria-valuemax': 100,
        'aria-valuenow': Math.round(r * 100), 'aria-label': label }, h('span', { style: `width:${(r * 100).toFixed(1)}%` })),
      h('span', { class: 'small muted' }, text));
  };
  const drawNow = (s) => {
    const mem = s.memory, disk = s.disk;
    fill(now,
      h('div', { class: 'tiles' },
        tile(t('st_sessions'), num(s.sessions), s.limit ? t('st_of_limit', num(s.limit)) : t('st_no_limit')),
        tile(t('st_guests'), num(s.guests)), tile(t('st_recording'), num(s.recording)),
        tile(t('st_processes'), num(s.processes), t('st_processes_note'))),
      h('div', { class: 'meters' },
        mem.limit > 0 ? meter(t('st_memory'), mem.largest, mem.limit, t('st_memory_text', fmtSize(mem.largest), fmtSize(mem.limit), fmtSize(mem.sessions)))
          : h('p', { class: 'small muted' }, t('st_memory_unlimited', fmtSize(mem.sessions))),
        disk.total ? meter(t('st_disk'), disk.total - disk.free, disk.total, t('st_disk_text', fmtSize(disk.free), fmtSize(disk.total), fmtSize(disk.recordings), num(disk.recordings_count)))
          : h('p', { class: 'small muted' }, t('st_disk_unknown'))),
      h('h3', {}, t('st_problems')),
      h('div', { class: 'tiles' }, ['login_fail', 'session_error', 'cert_mismatch', 'access_denied'].map((k) => tile(t('st_' + k), num(s.problems[k])))),
      h('h3', {}, t('st_server')),
      h('table', { class: 'list kv' }, h('tbody', {}, [
        [t('st_version'), s.server.version], ['PHP', `${s.server.php} (${s.server.sapi})`], [t('st_os'), s.server.os], ['OpenSSL', s.server.openssl],
        [t('st_time_limit'), s.server.time_limit ? t('st_seconds', num(s.server.time_limit)) : t('st_no_limit')],
        [t('st_housekeeping'), s.housekeeping ? fmtDate(s.housekeeping) : t('never')],
        s.load && [t('st_load'), s.load.map((x) => num(x, 2)).join(' · ')],
      ].filter(Boolean).map(([k, v]) => h('tr', {}, h('th', {}, k), h('td', {}, v))))));
  };
  // one tooltip for the charts: the value first, then what it is; on hover and on keyboard focus of each mark
  const tip = h('div', { class: 'chart-tip', role: 'tooltip', hidden: true });
  const showTip = (box, mark, lines) => {
    fill(tip, lines.map(([v, l], i) => h('div', {}, h('strong', {}, v), ' ', h('span', { class: i ? 'muted' : '' }, l))));
    tip.hidden = false;
    box.append(tip);                                     // (in place first: its height is measured)
    const b = box.getBoundingClientRect(), m = mark.getBoundingClientRect();
    const above = m.top - b.top - tip.offsetHeight - 8;  // above the mark; beside its top where there is no room
    const side = m.left - b.left + m.width + 8 + 180 <= b.width ? m.left - b.left + m.width + 8 : m.left - b.left - 188;
    tip.style.left = `${above >= 0 ? Math.max(0, Math.min(b.width - 180, m.left - b.left + m.width / 2 - 90)) : Math.max(0, side)}px`;
    tip.style.top = `${Math.max(0, above >= 0 ? above : m.top - b.top)}px`;
  };
  const hideTip = () => { tip.hidden = true; };
  const NS = 'http://www.w3.org/2000/svg';
  const svgEl = (tag, attrs) => { const e = document.createElementNS(NS, tag); for (const [k, v] of Object.entries(attrs)) e.setAttribute(k, String(v)); return e; };
  const niceMax = (v) => { if (v <= 4) return 4; const p = 10 ** Math.floor(Math.log10(v)); return [1, 2, 2.5, 5, 10].map((m) => m * p).find((m) => m >= v); };
  const dayLabel = (d, o) => new Date(d + 'T12:00:00').toLocaleDateString(getLang(), o);
  // columns a day, one hue; the y axis in round numbers, hairline grid; the highest one labelled; a limit drawn as a line
  const columns = (days, key, label, describe, limit = 0) => {
    const W = 640, H = 190, L = 34, R = 8, T = 14, B = 22, n = days.length, band = (W - L - R) / n, bw = Math.min(24, band * 0.62);
    const max = niceMax(Math.max(1, limit, ...days.map((d) => d[key])));
    const y = (v) => T + (H - T - B) * (1 - v / max);
    const svg = svgEl('svg', { viewBox: `0 0 ${W} ${H}`, class: 'chart', role: 'img', 'aria-label': label });
    for (let i = 0; i <= 4; i++) {
      const v = (max / 4) * i, yy = Math.round(y(v)) + 0.5;
      svg.append(svgEl('line', { x1: L, x2: W - R, y1: yy, y2: yy, class: 'grid' }));
      const tx = svgEl('text', { x: L - 6, y: yy + 4, class: 'tick', 'text-anchor': 'end' });
      tx.textContent = num(v, max < 4 ? 1 : 0);
      svg.append(tx);
    }
    if (limit > 0) {
      const ly = Math.round(y(limit)) + 0.5;
      svg.append(svgEl('line', { x1: L, x2: W - R, y1: ly, y2: ly, class: 'limit' }));
      const lt = svgEl('text', { x: W - R, y: ly - 4, class: 'tick', 'text-anchor': 'end' });
      lt.textContent = t('st_limit_line', num(limit));
      svg.append(lt);
    }
    const top = days.reduce((a, d, i) => (d[key] > days[a][key] ? i : a), 0);
    const box = h('div', { class: 'chart-box' }, svg);
    days.forEach((d, i) => {
      const x = L + band * i + (band - bw) / 2, v = d[key], y0 = y(0), y1 = y(v), r = Math.min(4, y0 - y1);
      const col = v > 0 && svgEl('path', { class: 'chart-col', d: `M${x},${y0}V${y1 + r}Q${x},${y1} ${x + r},${y1}H${x + bw - r}Q${x + bw},${y1} ${x + bw},${y1 + r}V${y0}Z` });   // its data end rounded, square at the baseline
      col && svg.append(col);
      if (i % 5 === (n - 1) % 5) {
        const tx = svgEl('text', { x: x + bw / 2, y: H - 6, class: 'tick', 'text-anchor': 'middle' });
        tx.textContent = dayLabel(d.day, { day: 'numeric', month: 'short' });
        svg.append(tx);
      }
      if (i === top && v > 0) {
        const tx = svgEl('text', { x: x + bw / 2, y: y1 - 4, class: 'value', 'text-anchor': 'middle' });
        tx.textContent = num(v);
        svg.append(tx);
      }
      const hit = svgEl('rect', { x: L + band * i, y: T, width: band, height: H - T - B, class: 'hit', tabindex: 0, 'aria-label': describe(d).map((p) => p.join(' ')).join(', ') });
      const show = () => showTip(box, col || hit, describe(d));
      hit.addEventListener('pointerenter', show);
      hit.addEventListener('focus', show);
      hit.addEventListener('pointerleave', hideTip);
      hit.addEventListener('blur', hideTip);
      svg.append(hit);
    });
    return box;
  };
  const table = (head, rows) => h('details', { class: 'chart-table' }, h('summary', {}, t('st_table')),
    h('table', { class: 'list' }, h('thead', {}, h('tr', {}, head.map((x) => h('th', {}, x)))), h('tbody', {}, rows.map((r) => h('tr', {}, r.map((c) => h('td', {}, c)))))));
  const drawUse = (u, limit) => {
    const day = (d) => [[dayLabel(d.day, { weekday: 'short', day: 'numeric', month: 'short' }), ''], [num(d.sessions), t('st_t_sessions')],
      [num(d.hours, 1), t('st_t_hours')], [num(d.peak), t('st_t_peak')]];
    const any = u.days.some((d) => d.sessions || d.peak);
    // the computers used most: ranked bars, one hue, the hours at each bar's end
    const most = u.hosts[0]?.hours || 1;
    const bars = h('div', { class: 'hbars' }, u.hosts.map((x) => {
      const row = h('div', { class: 'hbar', tabindex: 0, 'aria-label': `${x.host}: ${num(x.hours, 1)} h, ${num(x.sessions)} ${t('st_t_sessions')}` },
        h('span', { class: 'hbar-name', title: x.host }, x.host), h('span', { class: 'hbar-track' }, h('span', { class: 'hbar-fill', style: `width:${Math.max(1, (x.hours / most) * 100).toFixed(1)}%` })),
        h('span', { class: 'hbar-value' }, num(x.hours, 1) + ' h'));
      const show = () => showTip(bars, row.querySelector('.hbar-fill'), [[x.host, ''], [num(x.hours, 1), t('st_t_hours')], [num(x.sessions), t('st_t_sessions')]]);
      row.addEventListener('pointerenter', show);
      row.addEventListener('focus', show);
      row.addEventListener('pointerleave', hideTip);
      row.addEventListener('blur', hideTip);
      return row;
    }));
    fill(use, !any ? h('p', { class: 'muted' }, t('st_no_use')) : [
      h('h3', {}, t('st_per_day')), columns(u.days, 'sessions', t('st_per_day'), day),
      h('h3', {}, t('st_peak')), columns(u.days, 'peak', t('st_peak'), day, limit),
      table([t('st_h_day'), t('st_h_sessions'), t('st_h_hours'), t('st_h_peak')], u.days.slice().reverse().map((d) => [dayLabel(d.day, { weekday: 'short', day: 'numeric', month: 'short' }),
        num(d.sessions), num(d.hours, 1), num(d.peak)])),
      h('h3', {}, t('st_hosts')),
      u.hosts.length ? bars : h('p', { class: 'muted' }, t('st_no_use')),
      u.hosts.length > 0 && table([t('st_h_host'), t('st_h_hours'), t('st_h_sessions')], u.hosts.map((x) => [x.host, num(x.hours, 1), num(x.sessions)])),
    ]);
  };
  const load = () => {
    [now, use].forEach((e) => e.classList.add('refreshing'));
    attempt(async () => {
      try {
        const [st, us] = await Promise.all([api('admin.status'), api('admin.usage')]);
        drawNow(st.status);
        drawUse(us, st.status.limit);
      } finally {
        [now, use].forEach((e) => e.classList.remove('refreshing'));
      }
    }, err);
  };
  load();
  return h('div', {}, h('div', { class: 'toolbar' }, h('span', { class: 'spacer' }), btn('', load, 'small', 'refresh', t('refresh'))), err,
    h('div', { class: 'card' }, h('h2', {}, t('st_now')), now), h('div', { class: 'card' }, h('h2', {}, t('st_usage')), use));
}

/**
 * A backup of the installation, encrypted with a password of its own (downloaded as it is made), and its restore: the file
 * sent in pieces, checked whole by the gateway, then put in place; every session ends (the users are the backup's).
 */
function adminBackup() {
  const err = errBox(), rerr = errBox();
  const pw = h('input', { type: 'password', autocomplete: 'new-password', minlength: 10 }), pw2 = h('input', { type: 'password', autocomplete: 'new-password' });
  const files = h('input', { type: 'checkbox' }), recs = h('input', { type: 'checkbox' });
  const make = () => attempt(async () => {
    if (pw.value !== pw2.value) throw new ApiError('backup_mismatch');
    const { id } = await api('admin.backup.prepare', { password: pw.value, with: [files.checked && 'files', recs.checked && 'recordings'].filter(Boolean) });
    pw.value = pw2.value = '';
    location.href = 'backup.php?a=download&id=' + id;   // (an attachment: the page stays)
  }, err);
  const file = h('input', { type: 'file', accept: '.mudeskbackup' });
  const rpw = h('input', { type: 'password', autocomplete: 'off' });
  const progress = h('p', { class: 'small muted', role: 'status' });
  const restore = () => attempt(async () => {
    const f = file.files?.[0];
    if (!f) throw new ApiError('backup_format');
    if (!await confirmDialog(t('bk_restore_q'))) return;
    const id = [...crypto.getRandomValues(new Uint8Array(8))].map((b) => b.toString(16).padStart(2, '0')).join('');
    for (let o = 0; o < f.size || o === 0; o += 2 << 20) {   // in pieces of 2 MB: within the hosting's limits
      fill(progress, t('bk_uploading', Math.floor((o / Math.max(1, f.size)) * 100)));
      const r = await reach(`backup.php?a=upload&id=${id}&o=${o}`, { method: 'POST', headers: { 'X-CSRF': S.csrf, 'Content-Type': 'application/octet-stream' },
        body: f.slice(o, o + (2 << 20)) });
      if (!r.ok) throw new ApiError((await r.json().catch(() => ({}))).error || 'internal');
      if (f.size === 0) break;
    }
    fill(progress, t('bk_checking'));
    try {
      await api('admin.backup.restore', { id, password: rpw.value });
    } finally {
      fill(progress);
    }
    toast(t('bk_restored'));
    setTimeout(() => location.reload(), 1500);           // (signed out: the users are the backup's)
  }, rerr);
  return h('div', {},
    h('div', { class: 'card' }, h('h2', {}, t('bk_make_h')), h('p', { class: 'small muted' }, t('bk_make_help')),
      h('div', { class: 'cols' }, field(t('bk_password'), pw), field(t('bk_password2'), pw2)),
      h('label', { class: 'check' }, files, t('bk_files')), h('label', { class: 'check' }, recs, t('bk_recordings')),
      err, h('div', { class: 'row end' }, btn(t('bk_download'), make, 'primary', 'download'))),
    h('div', { class: 'card' }, h('h2', {}, t('bk_restore_h')), h('p', { class: 'small muted' }, t('bk_restore_help')),
      h('div', { class: 'cols' }, field(t('bk_file'), file), field(t('bk_password'), rpw)),
      progress, rerr, h('div', { class: 'row end' }, btn(t('bk_restore'), restore, 'danger'))));
}

function adminUsers() {
  const box = h('div', { class: 'card table-wrap' }, t('loading'));
  const load = () => attempt(async () => {
    const { users } = await api('admin.users');
    fill(box, h('table', { class: 'list' },
      h('thead', {}, h('tr', {}, [t('username'), t('role'), t('enabled'), '2FA', t('last_login'), ''].map((x) => h('th', {}, x)))),
      h('tbody', {}, users.map((u) => h('tr', {},
        h('td', {}, u.username, u.source && [' ', h('span', { class: 'badge', title: t('source_' + u.source) }, u.source === 'ad' ? 'Windows' : 'OIDC')]), h('td', {}, t('role_' + u.role)),
        h('td', {}, h('span', { class: 'badge' + (u.enabled ? ' on' : '') }, u.enabled ? t('yes') : t('no'))),
        h('td', {}, u.totp || u.passkeys.length ? h('span', { class: 'badge on' }, [u.totp && 'TOTP', u.passkeys.length && t('passkeys')].filter(Boolean).join(' + ')) : ''),
        h('td', { class: 'small muted' }, fmtDate(u.last_login)),
        h('td', { style: 'text-align:right;white-space:nowrap' }, btn('', () => editUser(u).then((ok) => ok && load()), 'small', 'edit', t('edit')),
          u.id !== S.user.id && btn('', () => confirmDialog(t('confirm_delete', u.username)).then((ok) => ok && attempt(async () => { await api('admin.user.delete', { id: u.id }); load(); })), 'small danger', 'trash', t('delete'))))))));
  });
  load();
  return h('div', {}, h('div', { class: 'toolbar' }, h('span', { class: 'spacer' }), btn(t('new_user'), () => editUser(null).then((ok) => ok && load()), 'primary', 'plus')), box);
}

/**
 * Connections in the administration: those of the administrator, given to some users or to all (they cannot change or
 * delete them), and each user's own ones, which the administrator can change or delete.
 */
function adminConns() {
  const box = h('div', {}, h('div', { class: 'card' }, t('loading')));
  let data = null;
  const load = () => attempt(async () => { data = await api('admin.conns'); draw(); });
  const who = (ids) => (ids.includes('*') ? t('all_users') : ids.map((id) => (id.startsWith('g:') ? (data.groups || []).find((g) => 'g:' + g.id === id)?.name
    && t('group_of', data.groups.find((g) => 'g:' + g.id === id).name) : data.users.find((u) => u.id === id)?.username)).filter(Boolean).join(', ') || t('nobody'));
  const target = (c) => (c.user ? (c.domain ? c.domain + '\\' : '') + c.user + ' @ ' : '') + c.host + (c.port !== 3389 ? ':' + c.port : '');
  const managed = (c, notes) => editConn(c, data.keyboards, { notes, admin: { users: data.users, groups: data.groups || [], assigned: c?.users ?? ['*'] },
    save: (conn, users) => api('admin.conn.save', { conn, users }) }).then((ok) => ok && load());
  const own = (u, c) => editConn(c, data.keyboards, { owner: u.username, save: (conn, f) => api('admin.user.conn.save', { uid: u.id, conn, forget: f.forget, forget_gw: f.forget_gw }) })
    .then((ok) => ok && load());
  const actions = (...b) => h('td', { style: 'text-align:right;white-space:nowrap' }, ...b);
  const table = (heads, rows) => h('div', { class: 'table-wrap' }, h('table', { class: 'list' }, h('thead', {}, h('tr', {}, heads.map((x) => h('th', {}, x)))), h('tbody', {}, rows)));
  const draw = () => {
    const mine = data.users.flatMap((u) => u.conns.map((c) => [u, c]));
    fill(box,
      h('section', { class: 'card' }, h('h3', {}, t('managed_conns')), h('p', { class: 'small muted' }, t('managed_conns_hint')),
        data.managed.length ? table([t('conn_name'), t('host'), t('conn_users'), ''], data.managed.map((c) => h('tr', {},
          h('td', {}, c.name), h('td', { class: 'mono small' }, target(c)), h('td', { class: 'small' }, who(c.users)),
          actions(btn('', () => exportRdp(c), 'small', 'download', t('export_rdp')), btn('', () => managed(c), 'small', 'edit', t('edit')),
            btn('', () => confirmDialog(t('confirm_delete_managed', c.name)).then((ok) => ok && attempt(async () => { await api('admin.conn.delete', { id: c.id }); load(); })),
              'small danger', 'trash', t('delete'))))))
          : h('p', { class: 'muted small' }, t('no_managed'))),
      h('section', { class: 'card', style: 'margin-top:1rem' }, h('h3', {}, t('users_conns')), h('p', { class: 'small muted' }, t('users_conns_hint')),
        mine.length ? table([t('username'), t('conn_name'), t('host'), ''], mine.map(([u, c]) => h('tr', {},
          h('td', {}, u.username), h('td', {}, c.name), h('td', { class: 'mono small' }, target(c)),
          actions(btn('', () => own(u, c), 'small', 'edit', t('edit')),
            btn('', () => confirmDialog(t('confirm_delete_of', c.name, u.username)).then((ok) => ok && attempt(async () => { await api('admin.user.conn.delete', { uid: u.id, id: c.id }); load(); })),
              'small danger', 'trash', t('delete'))))))
          : h('p', { class: 'muted small' }, t('no_user_conns'))));
  };
  const importer = rdpPicker((files) => data && importRdp(files, (c, notes) => managed({ ...c, users: [] }, notes), (conn) => api('admin.conn.save', { conn, users: [] }))
    .then(() => { if (files.length > 1) toast(t('rdp_imported_admin'), false, 8000); load(); }));
  const csv = h('input', { type: 'file', accept: '.csv,text/csv', class: 'hidden' });
  csv.addEventListener('change', () => { const f = csv.files[0]; csv.value = ''; if (f) importCsv(f).then(load); });
  load();
  return h('div', {}, h('div', { class: 'toolbar' }, h('span', { class: 'spacer' }),
    btn(t('import_csv'), () => csv.click(), '', 'upload', t('import_csv_hint')), csv,
    btn(t('import_rdp'), () => importer.click(), '', 'upload', t('import_rdp_hint')), importer,
    btn(t('new_conn'), () => data && managed(null), 'primary', 'plus')), box);
}

/** Sign-in hours of a user: the days and a span of time, in the time zone of the settings (not for administrators). */
function hoursCard(hrs) {
  return h('div', { class: 'card', style: 'margin-top:1rem' },
    h('h3', {}, t('hours_h')),
    check(t('hours_only'), { name: 'hours_on', checked: !!hrs }),
    h('div', { class: 'row', style: 'flex-wrap:wrap' }, [1, 2, 3, 4, 5, 6, 7].map((d) => check(t('day_' + d), { name: 'day_' + d, checked: hrs ? hrs.days.includes(d) : d <= 5 }))),
    h('div', { class: 'cols' },
      field(t('hours_from'), h('input', { name: 'hours_from', type: 'time', value: hrs?.from || '08:00' })),
      field(t('hours_to'), h('input', { name: 'hours_to', type: 'time', value: hrs?.to || '18:00' }))),
    h('small', { class: 'muted' }, t('hours_help')));
}

/**
 * A local user linked to the company account (from their profile): the administrator undoes it after yes (a wrong one
 * linked); its sessions end, and the user links one again from their profile.
 */
function unlinkRow(u, err) {
  const row = h('div', { class: 'row', style: 'margin-top:.6rem' }, h('span', { class: 'small muted', style: 'flex:1' }, t('oidc_user_linked')),
    btn(t('oidc_unlink'), () => attempt(async () => {
      if (!await confirmDialog(t('oidc_unlink_q', u.username))) return;
      await api('admin.user.oidc_unlink', { id: u.id });
      u.oidc_linked = false;
      row.remove();
      toast(t('oidc_unlinked'));
    }, err), 'danger'));
  return row;
}

/**
 * Groups of users: a connection of the administrator given to a group reaches its members, ticked here, and the users the
 * single sign-on provider says are in one of its provider groups (by its groups claim, at each sign-in).
 */
function adminGroups() {
  const box = h('div', {}, h('div', { class: 'card' }, t('loading')));
  let data = null;
  const load = () => attempt(async () => { data = await api('admin.groups'); draw(); });
  const name = (id) => data.users.find((u) => u.id === id)?.username || id;
  const draw = () => fill(box, h('section', { class: 'card' }, h('p', { class: 'small muted' }, t('groups_hint')),
    data.groups.length ? h('div', { class: 'table-wrap' }, h('table', { class: 'list' },
      h('thead', {}, h('tr', {}, [t('group_name'), t('group_users'), t('group_oidc'), ''].map((x) => h('th', {}, x)))),
      h('tbody', {}, data.groups.map((g) => h('tr', {},
        h('td', {}, g.name),
        h('td', { class: 'small' }, g.users.length ? g.users.map(name).join(', ') : t('nobody')),
        h('td', { class: 'small mono' }, g.oidc.join(', ')),
        h('td', { style: 'text-align:right;white-space:nowrap' }, btn('', () => editGroup(g), 'small', 'edit', t('edit')),
          btn('', () => confirmDialog(t('confirm_delete_group', g.name)).then((ok) => ok && attempt(async () => { await api('admin.group.delete', { id: g.id }); load(); })),
            'small danger', 'trash', t('delete'))))))))
      : h('p', { class: 'muted small' }, t('no_groups'))));
  const editGroup = (g) => {
    const err = errBox();
    const form = h('form', { onsubmit: (e) => e.preventDefault() },
      field(t('group_name'), h('input', { name: 'name', required: true, maxlength: 80, value: g?.name || '' })),
      h('div', { class: 'field' }, h('span', {}, t('group_members')),
        h('div', { class: 'cols users-pick' }, data.users.map((u) => check(u.username, { name: 'm_' + u.id, checked: !!g?.members.includes(u.id) })))),
      field(t('group_oidc'), h('textarea', { name: 'oidc', rows: 3, spellcheck: 'false', placeholder: t('group_oidc_placeholder') }, (g?.oidc || []).join('\n')),
        data.oidc ? t('group_oidc_hint', data.claim || '—') : t('group_oidc_off')),
      err);
    modal(g ? g.name : t('new_group'), form, (close) => [btn(t('cancel'), () => close(false)), btn(t('save'), () => {
      if (!form.reportValidity()) return;
      const d = formData(form);
      const group = { id: g?.id, name: d.name, members: data.users.filter((u) => d['m_' + u.id]).map((u) => u.id), oidc: String(d.oidc || '').split('\n') };
      attempt(async () => { await api('admin.group.save', { group }); toast(t('saved')); close(true); load(); }, err);
    }, 'primary')]);
  };
  load();
  return h('div', {}, h('div', { class: 'toolbar' }, h('span', { class: 'spacer' }), btn(t('new_group'), () => editGroup(null), 'primary', 'plus')), box);
}

function editUser(u) {
  const err = errBox();
  const form = h('form', { onsubmit: (e) => e.preventDefault() },
    !u && field(t('username'), h('input', { name: 'username', required: true })),
    !u && field(t('temp_password'), h('input', { name: 'password', type: 'text', required: true, minlength: 12, autocomplete: 'off' }), t('pw_rule')),
    field(t('max_sessions'), h('input', { name: 'max_sessions', type: 'number', min: 0, max: 50, value: u?.max_sessions ?? 0 })),
    check(t('enabled'), { name: 'enabled', checked: u ? u.enabled : true }),
    check(t('admin_rights'), { name: 'admin', checked: u?.role === 'admin' }),   // several administrators can be
    check(t('auditor_rights'), { name: 'auditor', checked: u?.role === 'auditor' }), h('small', { class: 'muted' }, t('auditor_help')),
    hoursCard(u?.hours),
    u && u.source && h('p', { class: 'small muted', style: 'margin-top:1rem' }, t('source_' + u.source)),
    u && !u.source && h('div', { class: 'card', style: 'margin-top:1rem' },
      h('h3', {}, t('reset_password')), h('p', { class: 'small muted' }, t('reset_warning')),
      h('div', { class: 'row' }, h('input', { id: 'np', type: 'text', placeholder: t('temp_password'), autocomplete: 'off', style: 'flex:1' }),
        btn(t('reset_password'), () => attempt(async () => { await api('admin.user.password', { id: u.id, password: document.getElementById('np').value }); toast(t('saved')); }, err))),
      (u.totp || u.passkeys.length > 0) && h('div', { class: 'row', style: 'margin-top:.6rem' }, btn(t('reset_2fa'), () => attempt(async () => { await api('admin.user.totp_reset', { id: u.id }); toast(t('saved')); }, err), 'danger')),
      u.oidc_linked && unlinkRow(u, err)),
    err);
  return modal(u ? u.username : t('new_user'), form, (close) => [btn(t('cancel'), () => close(false)), btn(t('save'), () => {
    if (!form.reportValidity()) return;
    const { admin, auditor, hours_on: hoursOn, hours_from: from, hours_to: to, ...d } = formData(form);
    const days = [1, 2, 3, 4, 5, 6, 7].filter((i) => d['day_' + i]);
    for (let i = 1; i <= 7; i++) delete d['day_' + i];
    const hours = hoursOn ? { days, from, to } : null;
    attempt(async () => { await api('admin.user.save', { id: u?.id, ...d, role: admin ? 'admin' : auditor ? 'auditor' : 'user', enabled: !!d.enabled, max_sessions: +d.max_sessions, hours }); toast(t('saved')); close(true); }, err);
  }, 'primary')]);
}

/**
 * The certificate that signs the gateway's .rdp files (Windows then names the publisher, not "Unknown publisher"): which
 * one there is (its names, its end, its thumbprint: the server never sends its key back), one given here (a .pfx or .p12
 * with its password, or the certificate and its key in PEM, one file or two), or none. Its own fields: not the settings'.
 */
function rdgSignBox(sign) {
  const box = h('div', { class: 'rdg-sign' });
  const show = (c) => {
    const err = errBox();
    const file = h('input', { type: 'file', accept: '.pfx,.p12,.pem,.crt,.cer,.key', multiple: true, 'aria-label': t('rdg_sign_file') });
    const pass = h('input', { type: 'password', autocomplete: 'new-password', 'aria-label': t('rdg_sign_password'), placeholder: t('rdg_sign_password') });
    const send = (body) => attempt(async () => { show((await api('admin.rdg_sign', body)).settings.rdg_sign); toast(t('saved')); }, err);
    const upload = async () => {
      const files = [...file.files];
      if (!files.length) { file.click(); return; }
      // a PKCS#12 file as it is; PEM files (certificate, key) as one text
      const bytes = files.length === 1 ? new Uint8Array(await files[0].arrayBuffer())
        : new TextEncoder().encode((await Promise.all(files.map((f) => f.text()))).join('\n'));
      let bin = '';
      for (let i = 0; i < bytes.length; i += 0x8000) bin += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
      send({ file: btoa(bin), password: pass.value });
    };
    const expired = c && c.until * 1000 < Date.now();
    fill(box, h('h3', {}, t('rdg_sign_h')), h('p', { class: 'small muted' }, t('rdg_sign_help')),
      h('p', { class: expired ? 'small error' : 'small' }, !c ? t('rdg_sign_none') : expired ? t('rdg_sign_expired')
        : t('rdg_sign_now', c.subject, c.issuer, new Date(c.until * 1000).toLocaleDateString(getLang()), c.sha1)),
      field(t('rdg_sign_file'), file), field(t('rdg_sign_password'), pass),
      h('div', { class: 'row' }, btn(t('rdg_sign_upload'), upload), c && btn(t('rdg_sign_remove'), () => send({ remove: true }), 'danger')), err);
  };
  show(sign);
  return box;
}

function adminSettings() {
  const box = h('div', {}, t('loading'));
  attempt(async () => {
    const { settings: s, server_timezone: serverTz, oidc_redirect: oidcRedirect, renew_limit: renewLimit } = await api('admin.settings');
    const zones = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : [];
    const err = errBox();
    const list = (k) => h('div', { class: 'card' }, h('h2', {}, t(k + '_list')),
      h('div', { class: 'row', style: 'margin-bottom:.6rem' },
        h('label', { class: 'check' }, h('input', { type: 'radio', name: k + '_mode', value: 'all', checked: s[k].mode === 'all' }), t('all_allowed')),
        h('label', { class: 'check' }, h('input', { type: 'radio', name: k + '_mode', value: 'list', checked: s[k].mode === 'list' }), t('only_list'))),
      h('textarea', { name: k + '_list', rows: 5, class: 'mono', spellcheck: 'false' }, s[k].list.join('\n')),
      h('small', { class: 'muted' }, t('list_hint')));
    const nums = ['login_max_attempts', 'login_lock_minutes', 'login_global_max', 'session_idle_minutes', 'rdp_idle_minutes', 'max_sessions_per_user', 'max_sessions_total',
      'sharp_limit', 'reconnect_attempts', 'audit_retention_days', 'files_quota_mb', 'record_days', 'share_control_idle_minutes'];
    const help = { max_sessions_total: t('s_max_sessions_total_help'), sharp_limit: t('s_sharp_limit_help'), record_days: t('s_record_days_help'), share_control_idle_minutes: t('s_share_control_idle_minutes_help') };
    const form = h('form', { onsubmit: (e) => e.preventDefault() },
      list('clients'), list('targets'),
      h('div', { class: 'card' }, h('div', { class: 'cols' }, nums.map((k) => field(t('s_' + k), h('input', { name: k, type: 'number', value: s[k] }), help[k]))),
        check(t('s_totp_required'), { name: 'totp_required', checked: s.totp_required }),
        check(t('s_trace_all'), { name: 'trace_all', checked: s.trace_all }),
        // reconnecting before the hosting's cut: what it does, and the limit seen so far (it does nothing without one)
        check(t('s_rdp_renew'), { name: 'rdp_renew', checked: !!s.rdp_renew }),
        h('small', { class: 'muted' }, t('s_rdp_renew_help') + ' ' + (!renewLimit ? t('s_rdp_renew_none') : renewLimit >= 120 ? t('s_rdp_renew_seen_min', Math.round(renewLimit / 60)) : t('s_rdp_renew_seen_s', renewLimit))),
        check(t('s_save_passwords'), { name: 'save_passwords', checked: s.save_passwords }), h('small', { class: 'muted' }, t('s_save_passwords_help')),
        check(t('s_users_create_conns'), { name: 'users_create_conns', checked: !!s.users_create_conns }), h('small', { class: 'muted' }, t('s_users_create_conns_help')),
        check(t('s_record_users'), { name: 'record_users', checked: !!s.record_users }), h('small', { class: 'muted' }, t('s_record_users_help')),
        field(t('s_share_mode'), select('share_mode', { control: t('s_share_mode_control'), view: t('s_share_mode_view'), off: t('s_share_mode_off') }, s.share_mode || 'control'),
          t('s_share_mode_help')),
        check(t('s_kerberos_rc4'), { name: 'kerberos_rc4', checked: !!s.kerberos_rc4 }), h('small', { class: 'warn' }, t('s_kerberos_rc4_help')),
        field(t('s_timezone'), h('input', { name: 'timezone', value: s.timezone, list: 'tz-list', placeholder: serverTz, autocomplete: 'off', spellcheck: 'false' }), t('s_timezone_help', serverTz)),
        h('datalist', { id: 'tz-list' }, zones.map((z) => h('option', { value: z })))),
      // the gateway for native clients: off by default; its advantages and disadvantages before turning it on
      h('div', { class: 'card' }, h('h2', {}, t('rdg_h'), ' ', infoBtn(rdgInfo, t('rdg_info'))),
        check(t('s_rdg_enabled'), { name: 'rdg_enabled', checked: !!s.rdg_enabled }), h('small', { class: 'muted' }, t('s_rdg_enabled_help')),
        field(t('s_rdg_hours'), h('input', { name: 'rdg_hours', type: 'number', min: 1, max: 24, value: s.rdg_hours ?? 4 }), t('s_rdg_hours_help')),
        // (the port the WebSocket service itself opens, with LiteSpeed: said while it is open, or why it cannot)
        s.rdg_port && h('p', { class: s.rdg_port.trusted ? 'small' : 'small warn' }, s.rdg_port.state === 'on'
          ? t('rdg_port_on', s.rdg_port.port, s.rdg_port.name, s.rdg_port.until ? new Date(s.rdg_port.until * 1000).toLocaleDateString(getLang()) : '?')
            + (s.rdg_port.trusted ? '' : ' ' + t('rdg_port_untrusted'))
          : t('rdg_port_off', s.rdg_port.port, t('rdg_port_' + s.rdg_port.state))),
        rdgSignBox(s.rdg_sign)),
      h('div', { class: 'card' }, h('h2', {}, t('sso_h')),
        h('h3', {}, t('oidc_h')), h('p', { class: 'small muted' }, t('oidc_help')),
        field(t('oidc_redirect'), h('input', { value: oidcRedirect || '', readonly: true, class: 'mono', onfocus: (e) => e.target.select() })),
        h('div', { class: 'cols' },
          field(t('oidc_issuer'), h('input', { name: 'oidc_issuer', value: s.oidc_issuer || '', placeholder: 'https://login.microsoftonline.com/…/v2.0', autocomplete: 'off', spellcheck: 'false' })),
          field(t('oidc_client_id'), h('input', { name: 'oidc_client_id', value: s.oidc_client_id || '', autocomplete: 'off', spellcheck: 'false' })),
          field(t('oidc_secret'), h('input', { name: 'oidc_secret', type: 'password', autocomplete: 'new-password', placeholder: s.oidc_secret_set ? t('pw_saved') : '' })),
          field(t('oidc_label'), h('input', { name: 'oidc_label', value: s.oidc_label || '', maxlength: 40, placeholder: 'Microsoft' })),
          field(t('oidc_claim'), select('oidc_claim', { email: t('oidc_claim_email'), preferred_username: t('oidc_claim_username') }, s.oidc_claim || 'email')),
          field(t('oidc_domains'), h('input', { name: 'oidc_domains', value: (s.oidc_domains || []).join(' '), placeholder: 'empresa.com', autocomplete: 'off', spellcheck: 'false' })),
          field(t('oidc_groups_claim'), h('input', { name: 'oidc_groups_claim', value: s.oidc_groups_claim ?? 'groups', maxlength: 100, autocomplete: 'off', spellcheck: 'false', placeholder: 'groups' }),
            t('oidc_groups_claim_hint'))),
        check(t('oidc_create'), { name: 'oidc_create', checked: !!s.oidc_create }),
        h('h3', {}, t('ad_h')), h('p', { class: 'small muted' }, t('ad_help')),
        h('div', { class: 'cols' },
          field(t('ad_host'), h('input', { name: 'ad_host', value: s.ad_host || '', placeholder: 'servidor.empresa.local', autocomplete: 'off', spellcheck: 'false' })),
          field(t('port'), h('input', { name: 'ad_port', type: 'number', min: 1, max: 65535, value: s.ad_port || 3389 })),
          field(t('ad_domain'), h('input', { name: 'ad_domain', value: s.ad_domain || '', placeholder: 'EMPRESA', autocomplete: 'off', spellcheck: 'false' }))),
        check(t('ad_create'), { name: 'ad_create', checked: !!s.ad_create }),
        s.ad_host && field(t('ad_cert'), h('div', { class: s.ad_cert ? 'mono small' : 'small error' }, s.ad_cert || t('ad_cert_none')), t('ad_cert_help')),
        s.ad_host && check(t('ad_repin'), { name: 'ad_repin' })),
      err, btn(t('save'), () => {
        const d = formData(form);
        const lines = (k) => d[k + '_list'].split(/[\r\n,]+/).map((x) => x.trim()).filter(Boolean);
        const settings = {
          clients: { mode: d.clients_mode, list: lines('clients') }, targets: { mode: d.targets_mode, list: lines('targets') },
          totp_required: !!d.totp_required, trace_all: !!d.trace_all, rdp_renew: !!d.rdp_renew, save_passwords: !!d.save_passwords, users_create_conns: !!d.users_create_conns,
          record_users: !!d.record_users,
          kerberos_rc4: !!d.kerberos_rc4,
          share_mode: d.share_mode,
          rdg_enabled: !!d.rdg_enabled, rdg_hours: +d.rdg_hours || 4,
          timezone: (d.timezone || '').trim(),
          oidc_issuer: d.oidc_issuer.trim(), oidc_client_id: d.oidc_client_id.trim(), oidc_secret: d.oidc_secret, oidc_label: d.oidc_label.trim(),
          oidc_claim: d.oidc_claim, oidc_domains: d.oidc_domains.split(/[\s,;]+/).filter(Boolean), oidc_create: !!d.oidc_create,
          oidc_groups_claim: (d.oidc_groups_claim || '').trim(),
          ad_host: d.ad_host.trim(), ad_port: +d.ad_port, ad_domain: d.ad_domain.trim(), ad_create: !!d.ad_create, ad_repin: !!d.ad_repin,
          ...Object.fromEntries(nums.map((k) => [k, +d[k]])),
        };
        attempt(async () => {
          if (s.save_passwords && !settings.save_passwords && !await confirmDialog(t('s_save_passwords_off'))) return;   // erases them
          await api('admin.settings', { settings });
          await loadState();
          toast(t('saved'));
          render();
        }, err);   // the state warns while all targets are allowed
      }, 'primary'));
    fill(box, form);
  });
  return box;
}

function adminSessions() {
  const box = h('div', { class: 'card table-wrap' }, t('loading'));
  const load = () => attempt(async () => {
    const { sessions } = await api('admin.sessions');
    fill(box, sessions.length ? h('table', { class: 'list' },
      h('thead', {}, h('tr', {}, [t('username'), t('conn_name'), t('host'), t('origin'), t('started'), ''].map((x) => h('th', {}, x)))),
      h('tbody', {}, sessions.map((s) => h('tr', {}, h('td', {}, s.user),
        h('td', {}, s.conn, s.record && [' ', h('span', { class: 'badge rec', title: t('rec_badge') }, t('rec_conn'))]), h('td', { class: 'mono small' }, s.host),
        h('td', { class: 'mono small' }, s.ip), h('td', { class: 'small' }, fmtDate(s.started)),
        h('td', { style: 'text-align:right;white-space:nowrap' }, S.user.role === 'admin' && [
          // (the session's page records it: the list read again once it said so)
          (!s.app || s.record) && btn(t(s.record ? 'rec_stop' : 'rec_start'), () => attempt(async () => {   // (RemoteApp: only stopped)
            await api('admin.sessions.record', { sid: s.sid, on: !s.record });
            setTimeout(load, 1500);
          }), 'small', s.record ? 'stop' : 'rec'), ' ',
          btn(t('terminate'), () => attempt(async () => { await api('admin.sessions.kill', { sid: s.sid }); setTimeout(load, 1500); }), 'small danger')]))))) : h('p', { class: 'muted' }, t('no_sessions')));
  });
  load();
  return h('div', {}, h('div', { class: 'toolbar' }, h('span', { class: 'spacer' }), btn('', load, 'small', 'refresh')), box);
}

function adminAudit() {
  const today = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  const week = new Date(Date.now() - 6 * 864e5 - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  const form = h('form', { class: 'cols audit-filter', onsubmit: (e) => { e.preventDefault(); load(); } },
    field(t('audit_from'), h('input', { name: 'from', type: 'date', value: week })), field(t('audit_to'), h('input', { name: 'to', type: 'date', value: today })),
    field(t('username'), h('input', { name: 'user', autocomplete: 'off' })), field(t('event'), h('input', { name: 'event', list: 'audit-events', autocomplete: 'off' })),
    field('IP', h('input', { name: 'ip', autocomplete: 'off' })), field(t('audit_text'), h('input', { name: 'q', type: 'search' })),
    field(t('audit_result'), select('ok', { '': t('audit_all'), 1: t('audit_ok'), 0: t('audit_failed') }, '')), h('datalist', { id: 'audit-events' }),
    h('button', { type: 'submit', hidden: true }));
  const sum = h('div', { class: 'audit-sum' });
  const integrity = h('div', {});
  const box = h('div', { class: 'card table-wrap' }, t('loading'));
  let offset = 0, rows = [], total = 0, bad = new Map(), asked = 0;
  const filter = () => formData(form);
  const detail = (r) => {
    const { _d, _n, ...rec } = r;
    modal(r.event, h('div', {}, bad.has(_d + ':' + _n) && h('p', { class: 'error' }, t('audit_' + bad.get(_d + ':' + _n))),
      h('pre', { class: 'mono small audit-json' }, JSON.stringify(rec, null, 2)), h('p', { class: 'small muted' }, `${_d} · #${_n}`)),
      (close) => [r.recording && (r.rec || r.sid) && btn(t('rec_play'), () => { close(); location.hash = '#/rec/' + (r.rec || r.sid); }, 'primary', 'play'),
        btn(t('close'), () => close())].filter(Boolean));
  };
  const brief = (r) => Object.entries(r).filter(([k]) => !['t', 'ip', 'user', 'event', 'ok', 'ua', 'ws', 'p', 'h', '_d', '_n'].includes(k))
    .map(([k, v]) => k + '=' + (v !== null && typeof v === 'object' ? JSON.stringify(v) : v)).join(' ');
  const table = () => fill(box, rows.length ? h('table', { class: 'list audit' },
    h('thead', {}, h('tr', {}, [t('when'), t('username'), 'IP', t('event'), t('details')].map((x) => h('th', {}, x)))),
    h('tbody', {}, rows.map((r) => {
      const why = bad.get(r._d + ':' + r._n);
      return h('tr', { class: why ? 'tampered' : '', title: why ? t('audit_' + why) : '', tabindex: 0, onclick: () => detail(r),
        onkeydown: (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); detail(r); } } },
        h('td', { class: 'small nowrap' }, fmtDate(r.t)), h('td', {}, r.user || ''), h('td', { class: 'mono small nowrap' }, r.ip),
        h('td', { class: 'nowrap' }, h('span', { class: 'badge' + (r.ok === true ? ' on' : r.ok === false ? ' fail' : '') }, r.event),
          r.recording && (r.rec || r.sid) && [' ', h('span', { class: 'badge rec', title: t('rec_play') }, t('rec_conn'))]),
        h('td', { class: 'mono small audit-brief' }, brief(r)));
    })))
    : h('p', { class: 'muted' }, t('audit_none')),
  rows.length < total && btn(t('more'), () => load(true), 'small'));
  const load = (more = false) => attempt(async () => {
    const n = ++asked, from = more ? offset + 100 : 0;
    const j = await api('admin.audit', { filter: filter(), offset: from });
    if (n !== asked) return;                             // a later search was started: its answer is the one shown
    offset = from;
    rows = more ? rows.concat(j.rows) : j.rows;
    total = j.total;
    form.querySelector('datalist').replaceChildren(...Object.keys(j.events).map((e) => h('option', { value: e })));
    fill(sum, h('span', {}, t('audit_found', total, j.failures)), ' ',
      Object.entries(j.events).slice(0, 12).map(([e, n]) => h('a', { href: '#', class: 'badge', onclick: (ev) => {
        ev.preventDefault(); form.elements.event.value = e; load(); } }, `${e} ${n}`)),
      h('div', { class: 'small muted' }, j.retention ? t('audit_retention', j.retention) : t('audit_unlimited')));
    table();
  });
  // the gateway sends the export file itself; the JSON one, signed, is followed by its signature in base64: both are
  // kept byte for byte in a ZIP (audit.json and audit.json.sig). The CSV is made here and not signed.
  const save = (fmt) => attempt(async () => {
    const r = await reach('api.php', { method: 'POST', cache: 'no-store', headers: { 'Content-Type': 'application/json', 'X-CSRF': S.csrf },
      body: JSON.stringify({ action: 'admin.audit', filter: filter(), export: fmt === 'json' ? 'json' : 'rows' }) });
    if (!r.ok) throw new ApiError((await r.json().catch(() => ({}))).error || 'internal');
    const bytes = new Uint8Array(await r.arrayBuffer());
    const end = fmt === 'json' ? bytes.lastIndexOf(10) + 1 : bytes.length;   // the file ends with a line break
    const file = bytes.subarray(0, end);
    const j = JSON.parse(new TextDecoder().decode(file));
    const name = `audit-${j.from}-${j.to}`;
    if (fmt === 'json') {
      const sig = Uint8Array.from(atob(new TextDecoder().decode(bytes.subarray(end))), (c) => c.charCodeAt(0));
      if (!sig.length) throw new ApiError('sign_missing');
      saveBlob(zipBlob([{ name: 'audit.json', parts: [file], crc: crc32(file) }, { name: 'audit.json.sig', parts: [sig], crc: crc32(sig) }]), name + '.zip');
    } else {
      const q = (v) => '"' + String(v ?? '').replace(/(^|[,;])(?=[=+\-@\t\r])/g, "$1'").replace(/"/g, '""') + '"';   // no formulas in spreadsheets (also after , or ;: split there by one that takes either for a separator)
      saveBlob(new Blob(['﻿date;user;ip;event;ok;details\r\n' + j.rows.map((x) => [x.t, x.user, x.ip, x.event, x.ok ?? '', brief(x)].map(q).join(';')).join('\r\n')],
        { type: 'text/csv' }), name + '.csv');
    }
    if (j.rows.length < j.total) toast(t('audit_capped', j.rows.length));
  });
  // public key of the signatures and how to check a file, asked for when opened (the key is made the first time)
  const keyBox = h('div', {});
  const keyInfo = h('details', { class: 'small', ontoggle: () => keyInfo.open && !keyBox.firstChild && attempt(async () => {
    const { key } = await api('admin.audit.key');
    fill(keyBox, h('p', { class: 'muted' }, t('audit_key_text')), h('pre', { class: 'mono audit-json' }, key),
      h('div', { class: 'row' }, btn(t('copy'), () => navigator.clipboard?.writeText(key).then(() => toast(t('copied')), () => toast(t('clip_denied'), true)), 'small'),
        btn(t('download'), () => saveBlob(new Blob([key], { type: 'application/x-pem-file' }), 'mudesk-audit-key.pem'), 'small', 'download')),
      h('p', { class: 'muted' }, t('audit_key_cmd')), h('pre', { class: 'mono audit-json' }, 'openssl dgst -sha256 -verify mudesk-audit-key.pem -signature audit.json.sig audit.json'));
  }) }, h('summary', { class: 'muted' }, t('audit_key_h')), keyBox);
  const verify = () => attempt(async () => {
    fill(integrity, h('p', { class: 'muted' }, t('loading')));
    const v = await api('admin.audit.verify');
    bad = new Map(v.problems.map(([d, n, why]) => [d + ':' + n, why]));
    fill(integrity, h('div', { class: 'card ' + (v.ok ? 'audit-ok' : 'audit-bad') },
      h('strong', {}, v.ok ? t('audit_intact', v.lines, v.first || '-') : t('audit_broken', v.problem_count ?? v.problems.length, v.lines)),
      v.unchained > 0 && h('div', { class: 'small muted' }, t('audit_unchained', v.unchained)),
      v.problems.length > 0 && h('ul', { class: 'small mono' }, v.problems.slice(0, 50).map(([d, n, why]) => h('li', {}, h('a', { href: '#', onclick: (e) => {
        e.preventDefault(); form.elements.from.value = form.elements.to.value = d; load(); } }, `${d} #${n}`), ' ', t('audit_' + why))))));
    load();
  });
  form.addEventListener('change', () => load());
  load();
  return h('div', {},
    h('div', { class: 'card' }, form, h('div', { class: 'toolbar', style: 'margin:0' }, btn(t('audit_search'), () => load(), 'primary'),
      h('span', { class: 'spacer' }), btn('CSV', () => save('csv'), 'small', 'download', t('audit_export')), btn('JSON', () => save('json'), 'small', 'download', t('audit_export_signed')),
      btn(t('audit_verify'), verify, 'small', 'lock')), keyInfo),
    integrity, sum, box);
}

/** Every recording, the newest first (administrators and auditors): who, which connection, who started it; watched and downloaded. */
function adminRecordings() {
  const box = h('div', { class: 'card table-wrap' }, t('loading'));
  const who = (r) => r.started_as === 'admin' ? t('rec_by_admin', r.by || '') : t('rec_by_' + (r.started_as === 'owner' ? 'owner' : 'policy'));
  const load = () => attempt(async () => {
    const { recordings: list, keep_days: days } = await api('admin.recordings');
    fill(box, h('p', { class: 'small muted' }, days > 0 ? t('recs_hint', days) : t('recs_hint_kept')), list.length ? h('table', { class: 'list' },
      h('thead', {}, h('tr', {}, [t('started'), t('username'), t('conn_name'), t('rec_who'), t('rec_length'), t('size'), ''].map((x) => h('th', {}, x)))),
      h('tbody', {}, list.map((r) => h('tr', {},
        h('td', { class: 'small nowrap' }, fmtDate(r.started)), h('td', {}, r.user || ''), h('td', {}, r.conn || ''), h('td', { class: 'small' }, who(r)),
        h('td', { class: 'small nowrap' }, r.running ? h('span', { class: 'badge rec' }, t('rec_badge')) : r.ended ? clockText((r.seconds || 0) * 1000) : '—'),
        h('td', { class: 'small nowrap' }, fmtSize(r.bytes || 0)),
        // (one whose session goes on: played once it ends, see rdp.php's replay)
        h('td', { style: 'text-align:right;white-space:nowrap' }, !r.running && !r.live && btn('', () => { location.hash = '#/rec/' + r.id; }, 'small', 'play', t('rec_play')),
          !r.live && canDownload(r) && btn('', () => downloadRecordingVideo(r.id, r), 'small', 'download', t('rec_video')),
          S.user.role === 'admin' && !r.running && btn('', () => attempt(async () => {   // (an auditor only reads)
            if (!await confirmDialog(t('rec_delete_q'))) return;
            await api('admin.recordings.delete', { id: r.id });
            toast(t('rec_deleted'));
            load();
          }), 'small danger', 'trash', t('delete'))))))) : h('p', { class: 'muted' }, t('recs_none')));
  });
  load();
  return h('div', {}, h('div', { class: 'toolbar' }, h('span', { class: 'spacer' }), btn('', load, 'small', 'refresh')), box);
}

function adminTraces() {
  const box = h('div', { class: 'card table-wrap' }, t('loading'));
  const load = () => attempt(async () => {
    const { traces, keep_days } = await api('admin.traces');
    const get = (sid) => attempt(async () => {
      const j = await api('admin.trace', { sid });
      saveBlob(new Blob([j.text], { type: 'text/plain' }), j.name);
    });
    fill(box, h('p', { class: 'small muted' }, t('traces_hint', keep_days)), traces.length ? h('table', { class: 'list' },
      h('thead', {}, h('tr', {}, [t('started'), t('username'), t('conn_name'), t('host'), t('size'), ''].map((x) => h('th', {}, x)))),
      h('tbody', {}, traces.map((x) => h('tr', {}, h('td', { class: 'small nowrap' }, fmtDate(x.date)), h('td', {}, x.user), h('td', {}, x.conn),
        h('td', { class: 'mono small' }, x.host), h('td', { class: 'small nowrap' }, fmtSize(x.size), x.running && [' ', h('span', { class: 'badge on' }, t('running'))]),
        h('td', { style: 'text-align:right;white-space:nowrap' }, btn('', () => get(x.sid), 'small', 'download', t('download')),
          btn('', () => attempt(async () => { await api('admin.trace', { sid: x.sid, delete: 1 }); load(); }), 'small danger', 'trash', t('delete'))))))) : h('p', { class: 'muted' }, t('no_traces')));
  });
  load();
  return h('div', {}, h('div', { class: 'toolbar' }, h('span', { class: 'spacer' }), btn('', load, 'small', 'refresh')), box);
}

// ------------------------------------------------------------------ remote session

async function viewSession(id) {
  document.title = t('app');
  fill(app, h('div', { class: 'center muted' }, t('loading')));
  // the WebSocket service's answer too, at the same time (a session opened in a page of its own, as a new tab: before, it
  // was made before the service had answered, and went over HTTP)
  const [data] = await Promise.all([attempt(() => api('conns.list')), probeWs()]);
  if (route().view !== 's' || route().arg !== id) return;         // the user went elsewhere meanwhile
  const conn = data?.conns.find((c) => c.id === id) ?? data?.occasional?.find((c) => c.id === id);   // (a manual one: of this web session)
  if (!conn) { fill(app, h('div', { class: 'center' }, h('div', { class: 'auth' }, errText('not_found')))); return; }
  document.title = conn.name + ' · ' + t('app');

  const canvas = h('canvas', { width: 1024, height: 768, tabindex: -1 });
  const keyboard = h('textarea', { class: 'kbd', autocapitalize: 'off', autocomplete: 'off', spellcheck: 'false', 'aria-label': conn.name });
  const overlay = h('div', { class: 'overlay', 'aria-live': 'polite' });   // (connecting, reconnecting, ended: read out as it changes)
  const panel = h('div', { class: 'panel hidden' });
  const bar = h('div', { class: 'bar' });
  // RemoteApp: its windows over the page, with a taskbar at the bottom (a minimized window is restored from there)
  const taskbar = conn.app ? h('div', { class: 'rail-taskbar', role: 'toolbar', 'aria-label': t('rail_windows') }) : null;
  // RemoteApp: in the middle of the page while there is no window of the program (it takes a while to close and to open)
  const railWait = conn.app ? h('div', { class: 'rail-wait hidden', role: 'status' }) : null;
  const root = h('div', { class: 'session' + (conn.app ? ' rail' : '') }, canvas, keyboard, railWait, taskbar, bar, panel, overlay);
  fill(app, root);

  // "Start in full screen" (connect dialog, on by default; remembered with the options): this window and, with "Use all my
  // screens", the other screens' windows (before the session's own listeners on the canvas)
  const fullOk = !!root.requestFullscreen;
  const mainFull = fullOnStart(canvas, window, root, () => s.focus());
  let startFull = false;
  const s = new RdpSession({ container: root, canvas, keyboard, conn, csrf: S.csrf, retries: S.user.reconnect ?? 10, onState, ws: WS.ok ? S.ws : null });
  // recorded (by the connection, an administrator or the user): said while it lasts; the bar's button follows it
  const recBadge = h('div', { class: 'rec-badge hidden', role: 'status' }, t('rec_badge'));
  root.append(recBadge);
  // this computer's microphone or camera in use by the remote computer: said by the session itself while it lasts (before,
  // only by the browser's own sign, which a full screen or another window hides)
  const capBadge = h('div', { class: 'cap-badge hidden', role: 'status' });
  root.append(capBadge);
  const capturing = { mic: false, cam: false };
  const drawCapture = () => {
    const what = capturing.mic && capturing.cam ? 'cap_both' : capturing.cam ? 'cap_cam' : 'cap_mic';
    fill(capBadge, capturing.mic && icon('mic'), capturing.cam && icon('camera'), ' ', t(what));
    capBadge.classList.toggle('hidden', !capturing.mic && !capturing.cam);
  };
  let recOn = false, recBy = null, recBtn = null;
  const drawRec = () => {
    if (!recBtn) return;
    // (one recorded by the connection or by an administrator: only an administrator stops it)
    recBtn.hidden = recOn && recBy !== 'owner' && S.user.role !== 'admin';
    const title = t(recOn ? 'rec_stop' : 'rec_start');
    recBtn.replaceChildren(icon(recOn ? 'stop' : 'rec'));
    recBtn.setAttribute('title', title);
    recBtn.setAttribute('aria-label', title);
    recBtn.classList.add('rec');
    recBtn.classList.toggle('on', recOn);
  };
  s.onRecording = (on, by, error, sending) => {          // (sending: stopped, and part of it still to go)
    recOn = on;
    recBy = by || null;
    recBadge.classList.toggle('hidden', !on && !sending);
    drawRec();
    if (error) toast(errText(error), true);
  };
  // a message of the Remote Desktop Gateway: one to accept before connecting (its consent message: declined, no connection),
  // or one to read (a service message, also during the session). One window at a time; a text already waiting, or more than
  // three, left out (a gateway sending many stacked windows without end); closed, as declined, when the session ends or
  // connects again (before, a consent window answered later went to whatever session there was then)
  let gwChain = Promise.resolve(), gwWaiting = [], gwOpen = null;
  s.onGatewayMessage = (text, consent) => {
    if (!consent && (gwWaiting.includes(text) || gwWaiting.length >= 3)) return Promise.resolve(true);
    gwWaiting.push(text);
    const shown = gwChain.then(() => modal(t('gw_msg_title'), h('p', { class: 'gw-msg' }, text), (close) => {
      gwOpen = close;
      return consent ? [btn(t('cancel'), () => close(false)), btn(t('gw_accept'), () => close(true), 'primary')] : [btn(t('accept'), () => close(true), 'primary')];
    })).finally(() => { gwOpen = null; gwWaiting.splice(gwWaiting.indexOf(text), 1); });
    gwChain = shown.catch(() => {});
    return shown;
  };
  // shared with links: how many guests watch, always in sight while any does
  const watching = h('div', { class: 'watch-badge owner hidden', role: 'status' });
  root.append(watching);
  let watchers = 0, shares = [], made = null, shareMode = 'view', shareFor = 0;   // the session's links; the one just made, with its address
  s.onViewers = (n) => {
    watchers = n;
    fill(watching, icon('eye'), ' ', t('share_viewers', n));
    watching.classList.toggle('hidden', !n);
    if (panelOpen === 'share') showShare();
  };
  let panelOpen = null, extra = {}, clip = null, savePw = null, statsTimer = 0, sharpSaid = false, everConnected = false;
  endRdp();                                              // a session left by a previous view of this page
  currentRdp = s;
  s.leave = new AbortController();                       // the window's listeners of this view go with it
  let kit = null, chosen = {}, sharing = null;           // setup's listeners, its options, and what the computer gets of them (null: all)
  s.leave.signal.addEventListener('abort', () => { mainFull.stop(); kit?.abort(); });
  // a computer that sends its data unsigned gets only what the user ticked for it (see onState): the page offers that only
  s.onSharing = (only) => { if (String(only) !== String(sharing)) setup(chosen, only); };
  forgetRdp = () => { extra = {}; s.extra = {}; savePw = null; };
  // the password typed for the session, sealed with the web session's key (see sealPassword): {password_sealed}, or as it
  // was where the page has no WebCrypto (not on HTTPS); whichever it is replaces the other in extra
  const sealedPw = async (pw) => { delete extra.password; delete extra.password_sealed; const x = await sealPassword(pw ?? '', s.csrf).catch(() => null); return x ? { password_sealed: x } : { password: pw ?? '' }; };
  const popups = screenWindows = [], clipHistory = [];  // the clipboard history lives as long as this window
  let osk = null;                                        // the on-screen keyboard, while it is shown
  let oskAt = null;                                      // where the user left it: [left, top] in px, while this window lasts
  let restartAll = false;                                // reconnecting with all the screens of this computer (see offerAllScreens)
  let screenDetails = null;                              // the screens (Window Management API), kept up to date by the browser
  /** Ctrl, Alt, Shift and Win fixed from the key panel or the on-screen keyboard: shown pressed in both. */
  const syncSticky = () => {
    root.querySelectorAll('[data-code]').forEach((b) => b.classList.toggle('on', s.sticky.has(b.dataset.code)));
    const hint = osk?.querySelector('.hint');             // on the keyboard: which keys are held and how to send one alone
    if (!hint) return;
    const keys = [...osk.querySelectorAll('button')];
    const held = [...s.sticky].map((c) => keys.find((b) => b.dataset.code === c)?.textContent.replace('⇧ ', '') || c);
    hint.textContent = held.length ? t(held.length === 1 ? 'osk_held_one' : 'osk_held_many', held.join(' + ')) : '';
  };
  /** On-screen keyboard (computers with a mouse): opened and closed with its toolbar button; it can sit at the top or the bottom. */
  async function toggleOsk(button) {
    if (osk) { osk.remove(); osk = null; button.classList.remove('on'); return; }
    const local = await navigator.keyboard?.getLayoutMap?.().catch(() => null);   // labels for layouts other than es/us (Chromium)
    const press = (code) => { s.tapKey(code); syncSticky(); };
    // dragged with the mouse from its grip or its edge (not from a key) anywhere in the window, never out of it
    const place = (x, y) => {
      const box = root.getBoundingClientRect(), r = osk.getBoundingClientRect();
      oskAt = [Math.round(Math.max(0, Math.min(box.width - r.width, x))), Math.round(Math.max(0, Math.min(box.height - r.height, y)))];
      Object.assign(osk.style, { left: oskAt[0] + 'px', top: oskAt[1] + 'px', bottom: 'auto', transform: 'none' });
    };
    const drag = (e) => {
      if (e.button !== 0 || e.target.closest('button:not(.grip)')) return;
      e.preventDefault();                                  // the session keeps the keyboard focus
      const box = root.getBoundingClientRect(), r = osk.getBoundingClientRect(), [dx, dy] = [e.clientX - r.left, e.clientY - r.top];
      const move = (m) => place(m.clientX - dx - box.left, m.clientY - dy - box.top);
      const end = () => {
        ['pointermove', 'pointerup', 'pointercancel'].forEach((t, i) => osk.removeEventListener(t, i ? end : move));
        osk.classList.remove('moving');
      };
      osk.setPointerCapture?.(e.pointerId);
      osk.classList.add('moving');
      osk.addEventListener('pointermove', move);
      osk.addEventListener('pointerup', end);
      osk.addEventListener('pointercancel', end);
    };
    osk = h('div', { class: 'osk', role: 'group', 'aria-label': t('show_keyboard'), onpointerdown: drag },
      h('div', { class: 'hint', role: 'status' }),
      keyboardRows(conn.kbd, t, local).map((row, i) => h('div', { class: 'r' }, row.map(([code, label, shifted, w]) =>
        h('button', { type: 'button', 'data-code': code, title: label ? null : t('key_space'), style: w ? 'flex-grow:' + w : null,
          onpointerdown: (e) => e.preventDefault(),        // the session keeps the keyboard focus
          onclick: () => press(code) }, shifted && h('span', { class: 's' }, shifted), label)),
        i === 0 && [h('button', { type: 'button', class: 'tool grip', title: t('osk_move'), 'aria-label': t('osk_move') }, icon('move')),
        h('button', { type: 'button', class: 'tool', title: t('close'), 'aria-label': t('close'), onpointerdown: (e) => e.preventDefault(),
          onclick: () => toggleOsk(button) }, icon('x'))])));
    root.append(osk);
    if (oskAt) place(...oskAt);                          // where it was left (still inside the window)
    syncSticky();
    button.classList.add('on');
  }

  const toggle = (name, fn) => { panelOpen = panelOpen === name ? null : name; panel.classList.toggle('hidden', !panelOpen); panel.style.top = bar.offsetHeight + 8 + 'px'; if (panelOpen) fn(); bar.querySelectorAll('[data-p]').forEach((b) => b.classList.toggle('on', b.dataset.p === panelOpen)); };
  /** Title of a toolbar panel, with its close button. */
  const panelHead = (title) => h('div', { class: 'panel-head' }, h('h2', {}, title),
    h('button', { type: 'button', class: 'btn small', title: t('close'), 'aria-label': t('close'), onclick: () => { toggle(panelOpen, null); s.focus(); } }, icon('x')));
  const barBtn = (ic, title, fn, p = null) => h('button', { type: 'button', title, 'aria-label': title, 'data-p': p, onclick: (e) => { fn(e); if (!p) s.focus(); } }, icon(ic));

  function showClip() {
    const txt = h('textarea', { placeholder: t('clip_hint') }, clip.remoteText || '');
    const at = (ms) => new Date(ms).toLocaleTimeString(getLang(), { hour: '2-digit', minute: '2-digit' });
    const preview = (s) => { s = s.replace(/\s+/g, ' ').trim(); return s.length > 160 ? s.slice(0, 160) + '…' : s; };
    fill(panel, panelHead(t('clipboard_panel')), h('p', { class: 'small muted' }, t('clip_hint')),
      (!clip.in || !clip.out) && h('p', { class: 'small' }, t(clip.in ? 'clip_way_to_remote' : 'clip_way_from_remote')),   // (the administrator's)
      txt,
      h('div', { class: 'row', style: 'margin:.6rem 0' },
        btn(t('clip_copy'), () => navigator.clipboard?.writeText(txt.value).then(() => toast(t('saved')), () => toast(t('clip_denied'), true)), 'small'),
        clip.in && btn(t('clip_send'), () => clip.sendText(txt.value).then(() => toast(t('saved'))), 'small primary')),
      // like Win+V: what went through the shared clipboard either way, to paste again
      h('h3', {}, t('clip_history')), h('p', { class: 'small muted' }, t('clip_history_hint')),
      clip.history.length ? h('ul', { class: 'clip-history' }, clip.history.map((it) => h('li', {},
        it.image ? h('img', { src: it.url, alt: t('clip_image_item') }) : h('div', { class: 'clip-text', title: it.text.slice(0, 1000) }, preview(it.text)),
        h('div', { class: 'row' },
          h('span', { class: 'small muted' }, t(it.from === 'remote' ? 'clip_from_remote' : 'clip_from_local') + ' · ' + at(it.at)),
          h('span', { class: 'spacer' }),
          !it.image && clip.in && btn(t('clip_paste'), () => { clip.pasteItem(it); toast(t('clip_pasted')); }, 'small primary', null, t('clip_paste_hint')),
          btn(t('clip_copy_item'), () => clip.copyItem(it).then(() => toast(t('clip_copied'))), 'small', null, t('clip_copy_hint')),
          btn('', () => { clip.forget(it); showClip(); }, 'small', 'x', t('clip_remove'))))))
        : h('p', { class: 'small muted' }, t('clip_history_empty')),
      clip.history.length > 0 && btn(t('clip_clear'), () => { clip.clearHistory(); showClip(); }, 'small danger'));
  }
  // ---- screenshot of the remote desktop: whole (every monitor) or a part framed with the mouse or a finger; saved as PNG,
  // copied to this computer's clipboard or put on the remote one. Its pixels only: no toolbar, panels or pointer.
  let shot = null, shooting = false;                     // the last one: { blob, url, w, h }; being made (PNG can take a second)
  // the view left: its pictures freed with it, the screenshot and the clipboard's images (an object URL holds its image as
  // long as the page lasts, and the page stays for the next session)
  s.leave.signal.addEventListener('abort', () => { if (shot) URL.revokeObjectURL(shot.url); clip?.dispose(); });
  const shotName = () => `${conn.name} ${new Date().toLocaleString('sv').replace(/:/g, '-')}.png`.replace(/[\\/:*?"<>|]+/g, '_');
  async function takeShot(area = null) {
    if (shooting || (area && (area[2] < 2 || area[3] < 2))) return;   // one at a time; a click is not a frame
    shooting = true;
    if (panelOpen === 'shot') showShot(); else toggle('shot', showShot);   // shown at once, "Taking the screenshot…"
    const blob = await s.capture(area).catch(() => null);
    shooting = false;
    if (blob) {
      if (shot) URL.revokeObjectURL(shot.url);
      shot = { blob, url: URL.createObjectURL(blob), w: area ? area[2] : s.surface.width, h: area ? area[3] : s.surface.height };
    } else toast(t('shot_failed'), true);
    if (panelOpen === 'shot') showShot();
  }
  async function copyShot() {
    try {
      await navigator.clipboard.write([new ClipboardItem({ 'image/png': shot.blob })]);
      toast(t('shot_copied'));
    } catch { toast(t('shot_copy_denied'), true); }
  }
  /** Frames a part of the remote screen: drag over it (Esc, right click or Cancel: nothing). */
  function cropShot() {
    if (panelOpen) toggle(panelOpen, null);              // out of the way
    let from = null, frame = null, size = null;
    const done = () => { box.remove(); s.focus(); };
    const box = h('div', { class: 'crop', tabindex: -1, role: 'dialog', 'aria-label': t('shot_crop'),
      onkeydown: (e) => { e.stopPropagation(); if (e.key === 'Escape') { e.preventDefault(); done(); } },
      oncontextmenu: (e) => { e.preventDefault(); done(); } },
    h('div', { class: 'crop-hint' }, t('shot_crop_hint'), btn(t('cancel'), done, 'small')));
    const corners = (e) => { const r = canvas.getBoundingClientRect(), k = (v, a, b) => Math.max(a, Math.min(b, v)); return [k(e.clientX, r.left, r.right ?? r.left + r.width), k(e.clientY, r.top, r.bottom ?? r.top + r.height)]; };
    const draw = (e) => {
      const [x1, y1] = corners(e), rb = root.getBoundingClientRect(), area = s.areaOf(canvas, ...from, x1, y1);
      Object.assign(frame.style, { left: Math.min(from[0], x1) - rb.left + 'px', top: Math.min(from[1], y1) - rb.top + 'px',
        width: Math.abs(x1 - from[0]) + 'px', height: Math.abs(y1 - from[1]) + 'px' });
      size.textContent = `${area[2]} × ${area[3]}`;
      return area;
    };
    box.addEventListener('pointerdown', (e) => {
      if (e.button !== 0 || e.target.closest('.crop-hint')) return;
      e.preventDefault();
      box.setPointerCapture?.(e.pointerId);
      from = corners(e);
      frame ??= box.appendChild(h('div', { class: 'crop-frame' }, size = h('span', { class: 'crop-size' })));
      box.classList.add('framing');
      draw(e);
    });
    box.addEventListener('pointermove', (e) => { if (from) draw(e); });
    box.addEventListener('pointerup', (e) => {
      if (!from) return;
      const area = draw(e);
      from = null;
      if (area[2] < 2 || area[3] < 2) { frame.remove(); frame = null; box.classList.remove('framing'); return; }   // a click: frame again
      done();
      takeShot(area);
    });
    root.append(box);
    box.focus();
  }
  function showShot() {
    fill(panel, panelHead(t('shot')), h('p', { class: 'small muted' }, t('shot_hint')),
      h('div', { class: 'row' }, btn(t('shot_full'), () => takeShot(), 'small primary', 'monitor'), btn(t('shot_crop'), cropShot, 'small', 'crop')),
      shooting && h('p', { class: 'muted shot-wait', role: 'status' }, t('shot_taking')),
      !shooting && shot && [h('figure', { class: 'shot' }, h('img', { src: shot.url, alt: t('shot') }), h('figcaption', { class: 'small muted' }, `${shot.w} × ${shot.h} px`)),
        h('div', { class: 'row' },
          btn(t('shot_save'), () => saveBlob(shot.blob, shotName()), 'small primary', 'download'),
          btn(t('shot_copy'), copyShot, 'small', 'copy', t('shot_copy_hint')),
          clip?.in && btn(t('shot_remote'), () => clip.sendImage(shot.blob).then(() => toast(t('shot_on_remote')), () => toast(t('shot_failed'), true)),
            'small', 'clip', t('shot_remote_hint')))]);
  }

  /** Sharing the session: links for guests without an account, to watch it or, if given, to use it too. */
  function showShare(load = false) {
    if (!s.sid) { fill(panel, panelHead(t('share')), h('p', { class: 'small muted' }, t('share_wait'))); return; }   // not connected yet
    if (load) {
      attempt(async () => { ({ shares } = await api('session.shares', { sid: s.sid })); showShare(); });
      return;
    }
    const control = S.user.share_mode !== 'view';         // (the administrator may allow watching only)
    const mode = h('select', { 'aria-label': t('share_mode'), onchange: () => { shareMode = mode.value; } },
      h('option', { value: 'view', selected: shareMode === 'view' || !control }, t('share_view')),
      control && h('option', { value: 'control', selected: shareMode === 'control' }, t('share_control')));
    // how long the link lasts: as long as the session, or less
    const until = h('select', { 'aria-label': t('share_expiry'), onchange: () => { shareFor = +until.value; } },
      [0, 15, 60, 240].map((m) => h('option', { value: m, selected: shareFor === m }, t('share_exp_' + m))));
    const url = (link) => location.href.split('#')[0] + '#/watch/' + link;
    const make = () => attempt(async () => {
      const j = await api('session.share', { sid: s.sid, mode: mode.value, minutes: +until.value });
      ({ shares } = j);
      made = { id: j.id, url: url(j.link), mode: j.mode };
      showShare();
      navigator.clipboard?.writeText(made.url).then(() => toast(t('share_copied')), () => {});
    });
    const revoke = (id) => attempt(async () => {
      ({ shares } = await api('session.unshare', { sid: s.sid, id }));
      if (made?.id === id) made = null;
      showShare();
    });
    fill(panel, panelHead(t('share')), h('p', { class: 'small muted' }, t('share_hint')),
      h('div', { class: 'row' }, mode, until, btn(t('share_make'), make, 'small primary', 'share')),
      made && h('div', { class: 'row share-made' }, h('input', { readonly: true, value: made.url, 'aria-label': t('share_link'), onfocus: (e) => e.target.select() }),
        btn('', () => navigator.clipboard?.writeText(made.url).then(() => toast(t('share_copied')), () => toast(t('clip_denied'), true)), 'small', 'copy', t('copy'))),
      h('p', { class: 'small' }, icon('eye'), ' ', t('share_viewers', watchers)),
      shares.length ? h('ul', { class: 'share-list' }, shares.map((x) => h('li', {},
        h('span', { class: 'spacer' }, t(x.mode === 'control' ? 'share_control' : 'share_view'), h('span', { class: 'small muted' }, ' · ', fmtDate(x.created),
          x.expires && [' · ', t('share_expires', new Date(x.expires).toLocaleTimeString(getLang(), { hour: '2-digit', minute: '2-digit' }))])),
        btn(t('share_revoke'), () => revoke(x.id), 'small danger', 'x'))))
        : h('p', { class: 'small muted' }, t('share_none')));
  }

  function showFiles() {
    const input = clip && h('input', { type: 'file', multiple: true, class: 'hidden', onchange: () => { clip.sendFiles([...input.files]); input.value = ''; } });
    const f = s.folder;
    const way = conn.files_dir === 'to_remote' || conn.files_dir === 'from_remote' ? conn.files_dir : null;   // (the administrator's)
    fill(panel, panelHead(t('files_panel')),
      way && h('p', { class: 'small' }, t('files_way_' + way)),
      clip?.filesIn && h('div', { class: 'drop-zone', 'data-drop': t('drop_files_here') },
        h('p', { class: 'small muted' }, t('send_files_hint')), btn(t('send_files'), () => input.click(), 'small primary', 'upload'), input),
      (clip?.filesIn || clip?.filesOut) && h('div', { style: 'margin-top:1rem' }, clip.filesView()),
      // a folder of this computer as a drive there: chosen here, while the session runs
      f && h('div', { style: clip ? 'margin-top:1rem' : '' }, h('h3', {}, t('local_folder_h')),
        f.shared
          ? [h('p', { class: 'small' }, t('local_folder_on', f.name), f.readonly ? ' ' + t('local_folder_ro') : ''),
            btn(t('local_folder_stop'), () => f.stop(), 'small', 'x')]
          : [h('p', { class: 'small muted' }, t(LocalFolder.writable() && way !== 'to_remote' ? 'local_folder_hint' : 'local_folder_hint_ro')),
            btn(t('local_folder_pick'), () => f.pick().catch(() => toast(t('local_folder_failed'), true)), 'small primary', 'folder')]));
  }
  /** The files of a drop; folders are left out (the clipboard takes files only) and said so. */
  function dropFiles(dt) {
    const entries = [...(dt.items || [])].filter((x) => x.kind === 'file').map((x) => x.webkitGetAsEntry?.());
    const files = [...dt.files].filter((f, i) => !entries[i]?.isDirectory);
    if (files.length < dt.files.length) toast(t('folders_not_sent'), true);
    return files;
  }

  /** Multi-monitor: opens monitor i of the session in a window on that screen. */
  function openScreen(i) {
    const sc = s.screens[i].sc;
    const w = window.open('', `mudesk-${conn.id}-${i}`, `popup,left=${sc.availLeft},top=${sc.availTop},width=${sc.availWidth},height=${sc.availHeight}`);
    if (!w) { toast(t('popup_blocked'), true); return; }
    screenView(w, i);
    popups.push(w);
    if (panelOpen === 'screens') showScreens();
  }
  /**
   * Window w shows monitor i of the session: its canvas, a keyboard field and a bar at the top with full screen (on and off)
   * and close. The bar tucks away and comes back with the pointer at the top edge, as the session toolbar; in full screen
   * there was no way out but Esc, which the remote session may take.
   */
  function screenView(w, i) {
    const d = w.document;
    d.title = `${conn.name} · ${i + 1}`;
    d.body.replaceChildren();
    // RemoteApp: the program's windows over a page like this one's (its canvas is transparent)
    const bg = conn.app ? globalThis.getComputedStyle?.(root)?.backgroundColor || '#0f141d' : '#000';
    d.body.style.cssText = `margin:0;background:${bg};overflow:hidden;height:100vh;display:grid;place-items:center`;
    const c = d.createElement('canvas');
    c.style.cssText = 'display:block;touch-action:none';   // its size: in proportion to the window (RdpSession.addView)
    const k = d.createElement('textarea');
    const full = fullOnStart(c, w, d.documentElement, () => k.focus({ preventScroll: true }));
    k.style.cssText = 'position:fixed;left:0;top:0;width:1px;height:1px;opacity:0;border:0;padding:0;font-size:16px';
    // the look of the session's toolbar (app.css, .bar): its dark bar and its icon buttons, set here (this window has no
    // style sheet, and its hover by the pointer's events: an inline style element would break the page's CSP)
    const bar = d.createElement('div');
    bar.className = 'screen-bar';
    bar.style.cssText = 'position:fixed;top:0;left:50%;z-index:2;display:flex;gap:3px;align-items:center;padding:5px 6px;'
      + 'background:rgba(20,26,38,.92);color:#fff;border-radius:0 0 12px 12px;box-shadow:0 4px 18px rgba(0,0,0,.4);transform:translateX(-50%);transition:transform .2s';
    const coarse = !!w.matchMedia?.('(pointer: coarse)')?.matches;   // (as the toolbar: larger on a touch screen)
    const button = (cls, ic, title, f) => {
      const b = d.createElement('button');
      b.type = 'button';
      b.className = cls;
      b.setAttribute('title', title);
      b.setAttribute('aria-label', title);
      b.style.cssText = `display:grid;place-items:center;padding:${coarse ? 9 : 6}px;border:0;border-radius:8px;background:transparent;color:#fff;cursor:pointer`;
      const svg = icon(ic);
      svg.style.width = svg.style.height = (coarse ? 24 : 20) + 'px';
      b.append(svg);
      b.addEventListener('pointerenter', () => { b.style.background = 'rgba(255,255,255,.15)'; });
      b.addEventListener('pointerleave', () => { b.style.background = 'transparent'; });
      b.addEventListener('click', () => { f(); k.focus({ preventScroll: true }); });
      return b;
    };
    const fs = button('fs', 'full', t('fullscreen'), () => {
      full.settle();
      (d.fullscreenElement ? d.exitFullscreen() : d.documentElement.requestFullscreen())?.catch?.(() => {});
    });
    const shut = button('close', 'x', t('close_this_screen'), () => w.close());   // its monitor leaves the remote desktop (pagehide)
    bar.append(fs, shut);
    let tuck = 0;
    const show = (ms) => {                                  // shown; tucked away after ms (0: kept while the pointer is on it)
      bar.style.transform = 'translateX(-50%)';
      w.clearTimeout(tuck);
      if (ms) tuck = w.setTimeout(() => { bar.style.transform = 'translate(-50%, -100%)'; }, ms);
    };
    const label = () => {
      const l = d.fullscreenElement ? t('exit_fullscreen') : t('fullscreen');
      fs.setAttribute('title', l);
      fs.setAttribute('aria-label', l);
    };
    d.addEventListener('fullscreenchange', () => { label(); show(3000); });
    d.addEventListener('pointermove', (e) => { if (e.clientY < 12) show(2500); });
    bar.addEventListener('pointerenter', () => show(0));
    bar.addEventListener('pointerleave', () => show(1500));
    label();
    show(4000);
    d.body.append(c, k, bar);
    // it closes itself once this window is gone (closed, crashed or another page), when this page could not close it
    const watch = d.createElement('script');
    watch.src = new URL('assets/screen-watch.js?v=' + BUILD, location.href).href;
    (d.head || d.body).append(watch);
    s.addView(c, k, i);
    w.addEventListener('pagehide', () => { s.removeView(c); if (panelOpen === 'screens') showScreens(); });   // its monitor goes
    if (startFull) full.start();
  }
  /** Where a window's screen is on the desktop (Firefox: screen.left/top; Safari: availLeft/availTop) and its size. */
  const screenRect = (win) => { const sc = win.screen; return { x: sc.left ?? sc.availLeft ?? 0, y: sc.top ?? sc.availTop ?? 0, w: sc.width, h: sc.height }; };
  const sameScreen = (a, b) => a.x === b.x && a.y === b.y && a.w === b.w && a.h === b.h;
  /** The screens found before in this browser (OTHER_SCREENS; the one other screen kept before 1.4 too). */
  const knownScreens = () => {
    try {
      const l = JSON.parse(localStorage.getItem(OTHER_SCREENS) || 'null'), one = JSON.parse(localStorage.getItem(OTHER_SCREEN) || 'null');
      return (Array.isArray(l) ? l : one ? [one] : []).filter((r) => r && [r.x, r.y, r.w, r.h].every(Number.isFinite));
    } catch { return []; }
  };
  /** A screen found before other than this window's (the box "Use all my screens" is ticked once there is one). */
  const knownScreen = () => knownScreens().find((r) => !sameScreen(r, screenRect(window))) || null;
  /** Screen r found: kept for next time (the last eight). */
  const rememberScreen = (r) => {
    try { localStorage.setItem(OTHER_SCREENS, JSON.stringify([...knownScreens().filter((k) => !sameScreen(k, r)), r].slice(-8))); } catch { /* found again next time */ }
  };
  /** The screens of the session without the API, where they are on the desktop: their monitors (see monitorsOf). */
  const screenRects = () => s.screens.map((m) => ({ x: m.sc.availLeft, y: m.sc.availTop, w: m.sc.availWidth, h: m.sc.availHeight }));
  /**
   * The monitors of screens on the desktop, this window's first: the primary one is the screen at the desktop's origin (the
   * operating system's own, wherever it is: a primary screen on the right is at 0,0 too), else this window's.
   */
  const monitorsOf = (rects) => {
    const pri = rects.find((r) => r.x === 0 && r.y === 0) || rects[0];
    return rects.map((r) => ({ vx: r.x, vy: r.y, w: r.w, h: r.h, primary: r === pri, sc: { availLeft: r.x, availTop: r.y, availWidth: r.w, availHeight: r.h } }));
  };
  /**
   * Firefox and Safari have no Window Management API to list the screens. A window opened just past an edge of a screen
   * lands on the screen there, if there is one (Firefox puts it back on this screen otherwise), and its window.screen says
   * at once where that screen is and its size (measured in Firefox 160 with two screens). Browsers allow one new window per
   * click, so one place is tried, outside the screens the session has ($known, this window's first): where a screen was
   * found before; else, with only this screen, the side where the others must be (when it is not at the desktop origin), else
   * its right; with more, past the right of the rightmost, the left of the leftmost, below, then above. At the corner of that
   * screen when it can be known, because Firefox keeps window.moveTo inside the first screen. Returns [window, its screen,
   * or null if it landed on one the session has].
   */
  function probeScreen(known = [screenRect(window)]) {
    const inside = ([x, y]) => known.some((r) => x >= r.x && x < r.x + r.w && y >= r.y && y < r.y + r.h);
    const a = known[0], right = known.reduce((m, r) => (r.x + r.w > m.x + m.w ? r : m)), left = known.reduce((m, r) => (r.x < m.x ? r : m));
    const low = known.reduce((m, r) => (r.y + r.h > m.y + m.h ? r : m)), high = known.reduce((m, r) => (r.y < m.y ? r : m));
    const sides = known.length > 1 ? [[right.x + right.w, right.y], [left.x - 400, left.y], [low.x, low.y + low.h], [high.x, high.y - 300]]
      : [a.x > 0 ? [a.x - 400, a.y] : a.y > 0 ? [a.x, a.y - 300] : a.x < 0 ? [a.x + a.w, a.y] : a.y < 0 ? [a.x, a.y + a.h] : [a.x + a.w, a.y]];
    const [x, y] = [...knownScreens().map((r) => [r.x, r.y]), ...sides].find((p) => !inside(p)) || sides[0];
    const w = window.open('', `mudesk-${conn.id}-${known.length}`, `popup,left=${x},top=${y},width=400,height=300`);
    if (!w) { toast(t('popup_blocked'), true); return [null, null]; }
    const o = screenRect(w);
    return [w, known.some((r) => sameScreen(r, o)) ? null : o];
  }
  /**
   * Screen o (shown by window w) added to the session: a second one, then the session reconnects with a monitor on each
   * (twoScreens: true), or one more, added to the remote desktop as a window of a screen opened again is (no reconnection).
   * The primary monitor is the screen at the desktop's origin, also when it is found later (see monitorsOf).
   */
  function takeScreen(w, o) {
    rememberScreen(o);
    const was = s.multi ? screenRects() : [screenRect(window)], i = was.length, mons = monitorsOf([...was, o]);
    if (s.multi) mons.forEach((m, j) => (j < i ? Object.assign(s.screens[j], { primary: m.primary }) : s.screens.push(m)));
    else s.setMonitors(mons, 0);
    if (w.screenX === o.x && w.screenY === o.y) w.resizeTo(o.w, o.h);   // at its corner: the whole screen (then "Full screen")
    screenView(w, i);
    popups.push(w);
    if (panelOpen === 'screens') { if (i === 1) toggle('screens', null); else showScreens(); }
    return i === 1;
  }
  /** The session on this screen and screen o (window w shows o), as they are on the desktop. */
  const twoScreens = (w, o) => takeScreen(w, o);
  /** Firefox, Safari: one more screen looked for, past those the session has (Screens -> Look for another screen). */
  function anotherScreen() {
    const [w, o] = probeScreen(screenRects());
    if (!w) return;
    if (!o) { screenByHand(w); return; }
    takeScreen(w, o);
  }
  /**
   * Without the API, "use all my screens": the other screen looked for (probeScreen); not found, its window says how. With
   * full, this window in full screen too, asked for after the window opens: the click lets one new window open, and asking
   * for full screen first takes the click (Firefox 160, as it comes, then blocked the window). Asked for right after it
   * opens, this window is still the one in front (Firefox gives full screen only to it: allowed without a click, it gets it;
   * as it comes, its first press).
   */
  function findScreens(full) {
    const [w, o] = probeScreen();
    if (full) mainFull.start();
    if (!w) return false;
    if (!o) { screenByHand(w); return false; }
    twoScreens(w, o);
    return true;
  }
  /** The same once connected: found, the session reconnects with a remote monitor on each screen (see onState). */
  function findScreensNow(full) {
    if (findScreens(full)) { restartAll = true; s.stop(); }
  }
  /** Not found beside this screen: the user takes the window to the other one; its place is remembered for next time. */
  function screenByHand(w) {
    const d = w.document, el = (tag, css, text = '') => { const e = d.createElement(tag); e.style.cssText = css; e.textContent = text; return e; };
    const known = () => (s.multi ? screenRects() : [screenRect(window)]);   // (the screens the session has)
    d.title = `${conn.name} · ${known().length + 1}`;
    d.body.replaceChildren();
    d.body.style.cssText = 'margin:0;height:100vh;display:grid;place-items:center;background:#0f141d;color:#e5e9f2;font:16px/1.45 system-ui,sans-serif;text-align:center';
    const box = el('div', 'max-width:30rem;padding:1.5rem'), note = el('p', 'color:#f59e0b;min-height:1.5em');
    const use = el('button', 'padding:.7rem 1.2rem;font:600 16px system-ui,sans-serif;border:0;border-radius:8px;background:#3b82f6;color:#fff;cursor:pointer',
      t('screen_use_this'));
    use.addEventListener('click', () => {
      const o = screenRect(w);
      if (known().some((r) => sameScreen(r, o))) { note.textContent = t('screen_same'); return; }
      if (takeScreen(w, o) && s.sid) { restartAll = true; s.stop(); }   // connected on one screen: back with both
    });
    box.append(el('p', '', t('screen_not_found')), note, use);
    d.body.append(box);
    popups.push(w);
  }
  function showScreens() {
    if (!s.multi) {                                      // Firefox, Safari: the other screen looked for on request
      fill(panel, panelHead(t('screens')), h('p', { class: 'small muted' }, t('screens_find_hint')), btn(t('screens_find'), () => findScreensNow(startFull), 'small primary'));
      return;
    }
    // a screen is part of the remote desktop only while its window is open (closing it brings its windows to the others);
    // without the API (Firefox, Safari), one more screen looked for at each press
    fill(panel, panelHead(t('screens')), h('p', { class: 'small muted' }, t('screens_hint')),
      !hasScreenApi() && [h('p', { class: 'small muted' }, t('screens_more_hint')), btn(t('screens_find_more'), anotherScreen, 'small')],
      s.screens.map((m, i) => {
        const open = s.views.find((v) => v.mon === i);
        return h('div', { class: 'row', style: 'margin:.4rem 0' },
          h('span', { class: 'spacer' }, t('screen_label', i + 1, m.w, m.h) + (m.primary ? ' ★' : '')),
          i === s.views[0].mon ? h('span', { class: 'badge on' }, t('this_window'))
            : open ? btn(t('close_screen'), () => { open.canvas.ownerDocument.defaultView.close(); setTimeout(() => panelOpen === 'screens' && showScreens(), 300); }, 'small', null, t('close_screen_hint'))
              : btn(t('open_screen'), () => openScreen(i), 'small primary', null, t('open_screen_hint')));
      }));
  }

  function showKeys() {
    const keys = [['Escape', 'Esc'], ['Tab', 'Tab'], ['ControlLeft', 'Ctrl'], ['AltLeft', 'Alt'], ['ShiftLeft', t('key_shift')], ['MetaLeft', 'Win'],
      ['ArrowUp', '↑'], ['ArrowDown', '↓'], ['ArrowLeft', '←'], ['ArrowRight', '→'], ['Home', t('key_home')], ['End', t('key_end')],
      ['PageUp', t('key_pgup')], ['PageDown', t('key_pgdn')], ['Delete', t('key_del')], ['Backspace', '⌫'], ['Enter', '⏎'],
      ...Array.from({ length: 12 }, (_, i) => ['F' + (i + 1), 'F' + (i + 1)])];
    const grid = h('div', { class: 'keys' }, keys.map(([code, label]) => h('button', { type: 'button', class: 'btn' + (s.sticky.has(code) ? ' on' : ''),
      'data-code': code, onclick: () => { s.tapKey(code); syncSticky(); } }, label)));
    fill(panel, panelHead(t('special_keys')), h('p', { class: 'small muted' }, t('keys_hint')), grid);
  }

  /** A document printed on MuDeskPDF: print it with the browser dialog or download it. */
  async function printJob(job) {
    const r = await reach(`rdp.php?a=print&sid=${s.sid}&job=${job.job}`, { method: 'POST', headers: { 'X-CSRF': S.csrf } });
    if (!r.ok) { toast(errText((await r.json().catch(() => ({}))).error || 'not_found'), true); return null; }   // e.g. 'csrf': session expired
    return r.blob();
  }
  function onPrint(job) {
    const name = `MuDeskPDF-${new Date().toISOString().slice(0, 19).replace(/[T:]/g, '-')}.${job.type}`;
    const download = async () => {
      const b = await printJob(job);
      if (b) saveBlob(b, name);
    };
    const print = async () => {
      const b = await printJob(job);
      if (!b) return;
      const f = h('iframe', { style: 'position:fixed;width:1px;height:1px;opacity:0;border:0', src: URL.createObjectURL(b) });
      // (the dialog holds this page until it is closed)
      f.addEventListener('load', () => { s.setHeld(true); try { f.contentWindow.focus(); f.contentWindow.print(); } catch { window.open(f.src); } finally { s.setHeld(false); } });
      document.body.append(f);
      setTimeout(() => { f.remove(); URL.revokeObjectURL(f.src); }, 600000);
    };
    const box = h('div', { class: 'toast print' }, h('div', {}, t('print_ready', fmtSize(job.size))),
      job.type !== 'pdf' && h('div', { class: 'small' }, t('print_not_pdf', job.type.toUpperCase())),
      h('div', { class: 'row', style: 'margin-top:.5rem' },
        job.type === 'pdf' && btn(t('print_btn'), () => { print(); box.remove(); }, 'small primary'),
        btn(t('print_download'), () => { download(); box.remove(); }, 'small'),
        btn(t('close'), () => box.remove(), 'small')));
    toastBox().append(box);
  }
  s.onSticky = syncSticky;
  s.onPrint = onPrint;
  /** RemoteApp: the program's windows, as a taskbar would list them (to bring one to the front, minimize, maximize or close). */
  function showWins() {
    const wins = s.railWindows();
    const act = (w, what, ic, title) => btn('', () => { s.railCommand(w.id, what); if (what === 'front') s.focus(); }, 'small', ic, title);
    fill(panel, panelHead(t('rail_windows')),
      wins.length ? h('ul', { class: 'rail-wins' }, wins.map((w) => h('li', { class: w.active ? 'active' : '' },
        h('button', { type: 'button', class: 'rail-title', title: t('rail_front'), onclick: () => { s.railCommand(w.id, 'front'); s.focus(); } },
          w.title, w.minimized && h('span', { class: 'badge' }, t('rail_minimized'))),
        h('div', { class: 'row' }, act(w, 'minimize', 'down', t('rail_minimize')), act(w, 'maximize', 'full', t('rail_maximize')),
          act(w, 'close', 'x', t('rail_close')))))) : h('p', { class: 'muted small' }, t('rail_none')));
  }
  /** The taskbar: a button per window, as Windows has: it brings the window to the front (restored when minimized); the
   *  active one is minimized instead. Without it, minimizing the program's only window left an empty page. */
  /**
   * The program's windows; before its first one, that it is opening (and, after a while, that it is taking longer than
   * usual), also in the middle of the page with a spinner (else it looked stuck).
   */
  function drawTaskbar(wins) {
    const wait = !wins.length && s.railPending?.(), name = appName(conn.app);
    const said = wait && t(wait === 'slow' ? 'rail_slow' : 'rail_opening', name);
    railWait.classList.toggle('hidden', !wait);
    fill(railWait, wait ? [h('div', { class: 'spinner' }), h('p', {}, said)] : []);
    fill(taskbar, wins.length ? wins.map((w) => h('button', {
      type: 'button', class: 'rail-task' + (w.active && !w.minimized ? ' active' : '') + (w.minimized ? ' min' : ''), title: w.title,
      onclick: () => { s.railCommand(w.id, w.active && !w.minimized ? 'minimize' : 'front'); s.focus(); },
    }, w.title))
      : h('span', { class: 'muted small', role: 'status' }, said || t('rail_none')));
  }
  if (taskbar) drawTaskbar([]);
  s.onRail = (wins) => {
    const a = wins.find((w) => w.active);
    document.title = (a ? a.title + ' · ' : '') + conn.name + ' · ' + t('app');   // the program's active window, as its own window would say
    drawTaskbar(wins);
    if (panelOpen === 'wins') showWins();
  };

  /**
   * Enables the features chosen for this session and builds the toolbar; again (its listeners put anew) when the computer
   * connected to gets only some of them: $only, as the gateway names them.
   */
  function setup(opts, only = null) {
    kit?.abort();
    kit = new AbortController();
    const { signal } = kit, has = (k) => !only || only.includes(k);
    [chosen, sharing] = [opts, only];
    if (panelOpen) toggle(panelOpen, null);
    s.mic?.stop();
    s.cam?.stop();
    clip = opts.clipboard && has('clipboard') ? new ClipboardBridge(s, { toast, t, onChange: () => panelOpen === 'clip' && showClip() }, clipHistory,
      { clip: conn.clip_dir, files: conn.files_dir }) : null;   // (which way they may go: the administrator's)
    s.clipboard = clip;
    s.audio = opts.audio ? s.audio || new AudioPlayer(s.maySound) : null;
    const says = (what) => ({ onError: (k) => toast(t(k), true, 10000), onLive: (on) => { capturing[what] = on; drawCapture(); } });
    s.mic = opts.mic && has('mic') ? new MicCapture({ send: (data, max, frame, pcm) => s.sendMic(data, max, frame, pcm), ...says('mic') }) : null;
    // the camera with the microphone (one option): a program there that uses it turns it on (an empty picture: it could not)
    s.cam = opts.mic && has('camera') ? new CamCapture({ send: (pic, no, key) => s.sendCam(pic, no, key), fail: (no) => s.sendCam(new Uint8Array(0), no), ...says('cam') }) : null;
    // a folder of this computer, with the shared folder's option (chosen in the Files panel)
    s.folder = opts.drive && has('local_folder') ? new LocalFolder({
      readOnly: conn.files_dir === 'to_remote',          // (files only to the remote computer: nothing written here)
      send: (no, b) => s.sendFolderReply(no, b),
      list: (no, answer, rest) => s.sendFolderList(no, answer, rest),
      onChange: () => { s.folder.shared ? s.shareFolder(s.folder.name, s.folder.readonly) : s.unshareFolder(); if (panelOpen === 'files') showFiles(); },
      onRefused: () => toast(t('local_folder_refused'), true, 10000),
    }) : null;
    if (s.audio || s.mic) {
      onGesture(root, () => { s.audio?.unlock(); s.mic?.unlock(); s.recorder?.unlock(); }, signal);
    }
    const muteBtn = s.audio && barBtn(s.audio.muted ? 'mute' : 'sound', t(s.audio.muted ? 'unmute' : 'mute'), (e) => {
      s.audio.setMuted(!s.audio.muted);
      const b = e.currentTarget;
      b.replaceChildren(icon(s.audio.muted ? 'mute' : 'sound'));
      b.title = t(s.audio.muted ? 'unmute' : 'mute');
    });
    const stats = h('span', { class: 'stats', title: t('stats_title') }, statsText(0, 0, 0));
    let last = { ...s.counts, at: performance.now() }, kbs = 0, pinged = last.at;
    clearInterval(statsTimer);
    statsTimer = setInterval(() => {                     // quality indicator, once a second
      if (!root.isConnected) { clearInterval(statsTimer); return; }
      const c = s.counts, now = performance.now(), sec = (now - last.at) / 1000;
      if (c.bytesAt > last.bytesAt) {                    // the stream worker's own clock: no jumps from timers out of step
        kbs = (c.bytes >= last.bytes ? c.bytes - last.bytes : c.bytes) / 1.024 / (c.bytesAt - last.bytesAt);   // a reconnection restarts the count
      }
      stats.textContent = statsText((c.frames - last.frames) / sec, c.rtt, kbs);
      if (c.rtt === null) bar.removeAttribute('data-q');   // (not known through the WebSocket service: not said good)
      else bar.dataset.q = c.rtt < 100 ? 'good' : c.rtt < 250 ? 'fair' : 'poor';
      last = { ...c, at: now };
      if (s.inputSeen && now - pinged > 60000) {         // the remote session is in use: keep the web session alive
        s.inputSeen = false;                               // (it expires when idle; reconnecting and printing need it)
        pinged = now;
        fetch('api.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{"action":"state"}' })
          .then((r) => r.json()).then((j) => { if (j && 'setup' in j && !j.user && S?.user) sessionEnded(j.closed || 'idle'); }).catch(() => {});
      }
    }, 1000);
    // phones and tablets: their own keyboard; with a mouse there is none to open, so ours (any server, any layout)
    const kbBtn = barBtn('keyboard', t('show_keyboard'), () => (touchOnly() ? s.showKeyboard() : toggleOsk(kbBtn)));
    // a touch screen: the fingers as a touchpad (a pointer they move) or where they touch (as it comes); remembered on this
    // device. Not for a guest who only watches, nor with several screens
    const padKey = 'mudesk.touchpad';
    const padBtn = navigator.maxTouchPoints > 0 && !s.multi && barBtn('touchpad', t('touchpad'), () => {
      s.setTouchpad(!s.touchpad);
      padBtn.classList.toggle('on', s.touchpad);
      padBtn.setAttribute('aria-pressed', String(s.touchpad));
      try { localStorage.setItem(padKey, s.touchpad ? '1' : '0'); } catch { /* (not kept: private window, storage blocked) */ }
      toast(t(s.touchpad ? 'touchpad_on' : 'touchpad_off'), false, 8000);
    });
    if (padBtn) {
      let on = !!s.touchpad;
      try { on = localStorage.getItem(padKey) === '1'; } catch { /* (as it comes) */ }
      if (on) s.setTouchpad(true);
      padBtn.classList.toggle('on', on);
      padBtn.setAttribute('aria-pressed', String(on));
    }
    fill(bar,
      h('button', { type: 'button', class: 'grip', title: t('move_toolbar'), 'aria-label': t('move_toolbar') }, icon('grip')),
      h('span', { class: 'title' }, conn.name),
      stats,
      barBtn('full', t('fullscreen'), () => {
        mainFull.settle();                               // full screen is the user's from now on
        if (document.fullscreenElement) { document.exitFullscreen().catch(() => {}); return; }
        if (!s.multi && (hasScreenApi() ? screen.isExtended : knownScreen() && !touchOnly())) { offerAllScreens(); return; }
        fullAndOthers();
      }),
      barBtn('lock', t('cad'), () => s.combo(['ControlLeft', 'AltLeft', 'Delete'])),
      barBtn('win', t('winkey'), () => s.combo(['MetaLeft'])),
      kbBtn,
      padBtn,
      barBtn('keys', t('special_keys'), () => toggle('keys', showKeys), 'keys'),
      (s.multi || !hasScreenApi() && !touchOnly()) && barBtn('monitor', t('screens'), () => toggle('screens', showScreens), 'screens'),
      muteBtn,
      conn.app && barBtn('rows', t('rail_windows'), () => toggle('wins', showWins), 'wins'),
      barBtn('camera', t('shot'), () => toggle('shot', showShot), 'shot'),
      clip && barBtn('clip', t('clipboard_panel'), () => toggle('clip', showClip), 'clip'),
      (clip || s.folder) && barBtn('folder', t('files_panel'), () => toggle('files', showFiles), 'files'),
      !conn.app && S.user.share_mode !== 'off' && barBtn('share', t('share'), () => toggle('share', () => showShare(true)), 'share'),
      (recBtn = S.user.record_own && !conn.app ? barBtn('rec', t('rec_start'), () => attempt(async () => {
        if (!s.sid) return;
        await api('session.record', { sid: s.sid, on: !recOn });
      })) : null),
      barBtn('power', t('disconnect'), () => { s.stop(); }),
      barBtn('up', t('hide_toolbar'), () => bar.classList.toggle('tucked')),
      h('button', { type: 'button', class: 'handle', 'aria-label': t('show_toolbar'), onclick: () => bar.classList.remove('tucked') }, icon('down')));
    drawRec();
    placeBar();                                          // where it was left (its width known now)
    if (clip) {
      root.dataset.drop = t(clip.filesIn ? 'drop_hint' : 'e_clip_way_files');   // shown while files are dragged over the session
      // over an open panel: only to the remote clipboard (the Files panel shows them), never pasted on the screen behind it
      const onPanel = (e) => !panel.classList.contains('hidden') && panel.contains(e.target);
      root.addEventListener('dragover', (e) => {
        e.preventDefault();
        const p = onPanel(e);
        root.classList.toggle('drop', !p);
        panel.classList.toggle('drop-over', p);
      }, { signal });
      root.addEventListener('dragleave', (e) => {
        if (e.relatedTarget && root.contains(e.relatedTarget)) return;
        root.classList.remove('drop');
        panel.classList.remove('drop-over');
      }, { signal });
      // files dropped on the remote screen are pasted there (a click on that point and Ctrl+V); elsewhere, only put on the clipboard
      root.addEventListener('drop', (e) => {
        e.preventDefault();
        const p = onPanel(e);
        root.classList.remove('drop');
        panel.classList.remove('drop-over');
        const files = dropFiles(e.dataTransfer);
        if (!files.length) return;
        if (p && panelOpen !== 'files') toggle('files', showFiles);
        clip.sendFiles(files, p ? null : s.pointOf(e));
      }, { signal });
      if (clip.in) {
        window.addEventListener('focus', () => clip.syncFromLocal(), { signal });
        // where the user may copy something on this computer (see ClipboardBridge.away): another window, this page outside
        // the remote screen, the clipboard history that the Windows key opens
        window.addEventListener('blur', () => clip.away(), { signal });
        for (const type of ['copy', 'cut']) document.addEventListener(type, () => clip.away(), { signal, capture: true });
        document.addEventListener('keydown', (e) => e.key === 'Meta' && clip.away(), { signal, capture: true });
        document.addEventListener('pointerdown', (e) => e.target?.tagName !== 'CANVAS' && clip.away(), { signal, capture: true });
      }
    }
  }
  bar.addEventListener('mouseenter', () => bar.classList.remove('tucked'));
  // the toolbar moved to a side: dragged by its grip or its title (arrow keys on the grip); where is kept for next time
  // (its centre, as a part of the window's width)
  let barX = null;
  try { const v = parseFloat(localStorage.getItem(BAR_X)); barX = v >= 0 && v <= 1 ? v : null; } catch { /* in the middle */ }
  const placeBar = () => {
    const vw = window.innerWidth || 0, half = bar.getBoundingClientRect().width / 2;
    if (barX === null || !vw) { bar.style.left = ''; return; }
    const x = Math.round(Math.max(half, Math.min(vw - half, barX * vw)));
    bar.style.left = x + 'px';
    barX = x / vw;
  };
  const keepBar = () => { try { localStorage.setItem(BAR_X, String(barX)); } catch { /* kept for this page only */ } };
  bar.addEventListener('pointerdown', (e) => {
    const by = e.target.closest?.('.grip') || e.target.closest?.('.title');
    if (!by || e.button !== 0) return;
    e.preventDefault();
    const vw = window.innerWidth || 1, r = bar.getBoundingClientRect(), dx = e.clientX - (r.left + r.width / 2);
    bar.setPointerCapture?.(e.pointerId);
    bar.classList.add('moving');
    const move = (ev) => { barX = Math.max(0, Math.min(1, (ev.clientX - dx) / vw)); placeBar(); };
    const up = () => {
      for (const [ty, f] of [['pointermove', move], ['pointerup', up], ['pointercancel', up]]) bar.removeEventListener(ty, f);
      bar.classList.remove('moving');
      keepBar();
    };
    bar.addEventListener('pointermove', move);
    bar.addEventListener('pointerup', up);
    bar.addEventListener('pointercancel', up);
  });
  bar.addEventListener('keydown', (e) => {
    if (!e.target.closest?.('.grip') || (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight')) return;
    e.preventDefault();
    const vw = window.innerWidth || 1;
    barX = Math.max(0, Math.min(1, (barX ?? 0.5) + (e.key === 'ArrowLeft' ? -40 : 40) / vw));
    placeBar();
    keepBar();
  });
  window.addEventListener('resize', placeBar, { signal: s.leave.signal });

  const box = (...c) => fill(overlay, h('div', { class: 'box' }, ...c));
  /**
   * Closes this tab, the session's. Browsers may refuse it (Firefox, for a tab opened from a link; Chrome, once it has
   * history): then the page goes back to the connections, instead of doing nothing.
   */
  const closeTab = () => {
    s.stop();
    window.close();
    setTimeout(() => { if (!window.closed) location.hash = '#/conns'; }, 300);
  };
  const closeX = () => h('button', { type: 'button', class: 'box-close', title: t('close_window'), 'aria-label': t('close_window'), onclick: closeTab }, icon('x'));
  // a gateway with an account of its own whose password is not saved: asked in the dialog (it is shown for it)
  const needsGwPw = !!(conn.gw && conn.gw_user && !conn.has_gw_pass);
  const credentialFields = () => [
    !conn.user && field(t('rdp_user'), h('input', { name: 'user', required: true, autocomplete: 'off', placeholder: t('user_forms') })),
    field(t('rdp_password'), h('input', { name: 'password', type: 'password', required: true, autocomplete: 'off' }))];

  /** Connect dialog: optional credentials and the features to use in this session. */
  function connectDialog() {
    const optsSaid = h('span', { class: 'small muted' });   // (what is shared: see said below)
    const ask = !conn.has_pass;
    const askGw = needsGwPw;                              // (the gateway's own account, its password not saved)
    let sent = false;                                     // (submitted: see below)
    const form = h('form', {
      onsubmit: async (e) => {
        e.preventDefault();
        // once: the dialog stays up while the password is sealed and a permission is asked; before, a double click or a
        // second Enter meanwhile set the session up twice (each dropped file sent twice) and started it twice
        if (sent) return;
        sent = true;
        const d = formData(form);
        const opts = { audio: !!d.audio, mic: !!d.mic, clipboard: !!d.clipboard, paste: !!d.paste, drive: !!d.drive, printer: !!d.printer, gfx: d.gfx, bpp: +d.bpp };
        const paste = opts.paste === pasteFor('auto') ? 'auto' : opts.paste ? 'on' : 'off';   // what this device would pick stays automatic
        // "use all my screens" remembered where it is offered; unticked in Firefox or Safari before the other screen was ever
        // found (its box comes unticked then), not: ticked by default once it is
        const multiKept = !!form.querySelector('[name=multi]') && (hasScreenApi() || !!knownScreen() || !!d.multi);
        if (d.remember) attempt(() => api('conns.options', { id: conn.id, opts: { ...opts, paste, ...(fullOk ? { full: !!d.full } : {}), ...(multiKept ? { multi: !!d.multi } : {}), ask: false } }));
        // all the screens (without the API, a window opened in this click, then full screen), in full screen if chosen; else
        // this one only. First, before waiting for anything: Firefox and Safari let the click open a window or go to full
        // screen only while it is being handled
        startFull = fullOk && !!d.full;
        if (d.multi && !hasScreenApi()) findScreens(startFull);
        else if (!(d.multi && await useAllScreens(startFull)) && startFull) mainFull.start();
        if (s.leave.signal.aborted) return;              // (the page was left while a permission was asked)
        const pw = ask ? await sealedPw(d.password) : null;   // (sealed now: the page keeps no password in the clear)
        savePw = ask && d.save_pw ? pw : null;
        extra = { ...extra, opts: { ...opts, trace: !!d.trace }, ...(ask ? { ...pw, ...(d.user ? { user: d.user } : {}) } : {}),
          cam: opts.mic && await CamCapture.present() };   // (a camera offered to the remote computer only if this one has one)
        if (extra.cam) extra.cam_h264 = await CamCapture.h264();   // (its pictures in H.264 when this browser encodes it)
        if (askGw) {                                     // (the gateway's own password: sealed as the computer's)
          const g = await sealPassword(d.gw_password ?? '', s.csrf).catch(() => null);
          delete extra.gw_password;
          delete extra.gw_password_sealed;
          extra = { ...extra, ...(g ? { gw_password_sealed: g } : { gw_password: d.gw_password ?? '' }) };
        }
        if (s.leave.signal.aborted) return;
        setup(opts);
        s.start(extra);
      },
    },
    h('h2', {}, conn.name), h('p', { class: 'muted small mono' }, conn.host),
    conn.record && h('p', { class: 'notice small' }, t('rec_notice')),
    conn.app && h('p', { class: 'small muted' }, t('rail_session', appName(conn.app))),
    ask && credentialFields(),
    askGw && field(t('gw_password_typed', conn.gw_user), h('input', { name: 'gw_password', type: 'password', required: true, autocomplete: 'off' })),
    ask && S.user.save_passwords && !conn.occasional && check(t('save_pw'), { name: 'save_pw' }),   // (a manual one: nothing saved)
    // the options folded, unfolded to change them, what is shared said beside their title; then in two columns where the
    // window is wide enough (one on a phone), what is shared and the screen apart: Connect without scrolling down to it
    h('details', { class: 'conn-more' }, h('summary', {}, t('connect_options'), optsSaid),
      h('div', { class: 'conn-opts' },
        h('h4', { class: 'opts-h' }, t('opts_share')),
        redirect(conn, 'audio', t('audio')),
        h('div', { class: 'check-info' }, redirect(conn, 'mic', t('mic')), infoBtn(micInfo, t('more_info'))),
        redirect(conn, 'clipboard', t('clipboard')),
        h('div', {}, h('div', { class: 'check-info' }, check(t('paste_typing'), { name: 'paste', checked: pasteFor(conn.paste) }), infoBtn(pasteInfo)),
          h('small', { class: 'muted', style: 'display:block;margin:-.2rem 0 .4rem 1.6rem' }, t('paste_hint'))),
        redirect(conn, 'drive', t('drive')),
        redirect(conn, 'printer', t('printer')),
        h('h4', { class: 'opts-h' }, t('opts_screen')),
        hasScreenApi() ? screen.isExtended !== false   // only with several screens
          && h('div', { class: 'check-info' }, check(t('all_screens'), { name: 'multi', checked: conn.multi !== false }), infoBtn(screensInfo, t('more_info')))   // (on unless turned off and remembered)
          : !touchOnly() && h('div', {}, h('div', { class: 'check-info' }, check(t('all_screens'), { name: 'multi', checked: !!knownScreen() && conn.multi !== false }),   // Firefox, Safari: looked for (on once found)
            infoBtn(screensInfo, t('more_info'))),
            h('p', { class: 'small muted' }, t('screens_other_browsers'))),
        fullOk && h('div', { class: 'check-info' }, check(t('full_start'), { name: 'full', checked: conn.full !== false }),   // (on unless turned off and remembered)
          infoBtn(fullInfo, t('more_info'))),
        !conn.app && field(t('gfx'), select('gfx', GFX_MODES(), conn.gfx)),
        field(t('color'), select('bpp', { 16: t('bpp16'), 15: t('bpp15'), 24: t('bpp24'), 32: t('bpp32') }, conn.bpp))),
      h('details', { class: 'small' }, h('summary', { class: 'muted' }, t('advanced')), check(t('trace_opt'), { name: 'trace' }), h('small', { class: 'muted' }, t('trace_hint')))),
    // (in sight, under the options: whoever connects often finds it without unfolding them)
    !conn.occasional && check(t('remember_opts'), { name: 'remember' }),
    h('button', { class: 'btn primary', style: 'width:100%' }, t('connect')));
    // beside the options' title, what goes to the remote computer now (ticked or not, changed here), so that they need not
    // be unfolded to know
    const said = () => {
      const on = [['audio', 'opt_sound'], ['mic', 'opt_mic'], ['clipboard', 'opt_clip'], ['drive', 'opt_drive'], ['printer', 'opt_printer']]
        .filter(([n]) => form.querySelector(`[name=${n}]`)?.checked).map(([, k]) => t(k));
      optsSaid.textContent = on.length ? on.join(', ') : t('opt_none');
    };
    form.addEventListener('change', said);
    said();
    box(closeX(), form);
    // the first field, else Connect (not the info buttons: Enter opened the phone keyboard's explanation instead of connecting)
    (form.querySelector('input:not([type=checkbox])') || form.querySelector('button:not(.info)')).focus();
  }
  /**
   * Window Management API: one remote monitor per screen of this computer (asks for the browser's permission), the other
   * screens' windows opened now, in this click; with full, every screen in full screen (before, always). False if there is
   * only one screen or no permission.
   */
  async function useAllScreens(full) {
    try {
      const sd = screenDetails = await window.getScreenDetails();
      if (sd.screens.length < 2) return false;
      const pri = sd.screens.find((x) => x.isPrimary) || sd.currentScreen;
      const mons = sd.screens.map((sc) => ({ vx: sc.left - pri.left, vy: sc.top - pri.top, w: sc.width, h: sc.height, primary: sc === pri, sc }));
      s.setMonitors(mons, sd.screens.indexOf(sd.currentScreen));
      if (full) {                                        // chosen now: the other screens' windows (and monitors) at once
        mainFull.arm();
        await fullAndOthers();
      } else openOthers();
      return true;
    } catch {
      toast(t('screens_denied'), true);
      return false;
    }
  }
  /**
   * Full screen here and, in the same click, a window on each screen that has none. Chromium allows only one of them per
   * click (full screen takes the click's activation and the window is blocked), except a window opened right after asking for
   * full screen on a given screen (a "companion" window, with the Window Management permission): so the screen is given.
   * Measured in Edge 157: without it the window was blocked; opening the window first left full screen refused.
   */
  function fullAndOthers() {
    const sc = screenDetails?.currentScreen;
    const full = root.requestFullscreen?.(sc ? { screen: sc } : undefined)?.catch(() => {});   // not awaited: the windows open in this same click
    openOthers();
    navigator.keyboard?.lock?.().catch(() => {});
    return full;
  }
  /** A window on each screen that has none (without full screen, Chromium lets a click open one: the rest from Screens). */
  function openOthers() {
    if (s.multi) s.screens.forEach((m, i) => s.views.some((v) => v.mon === i) || openScreen(i));
  }
  /** Full screen asked for on a computer with several screens, the session on one: all of them (reconnecting) or only this one. */
  function offerAllScreens() {
    modal(t('screens_offer_title'), h('p', {}, t('screens_offer')), (close) => [
      btn(t('screens_only_this'), () => { close(); root.requestFullscreen?.().catch(() => {}); }),
      btn(t('screens_use_all'), async () => {
        close();
        startFull = fullOk;                                  // full screen was asked for: the other screens' windows too
        if (!hasScreenApi()) findScreensNow(true);           // (its window opened in this click)
        else if (await useAllScreens(true)) { restartAll = true; s.stop(); }
      }, 'primary')]);
  }
  function askCredentials() {
    let sent = false;                                    // (once, as the connect dialog: before, a double click started it twice)
    const form = h('form', { onsubmit: async (e) => {
      e.preventDefault();
      if (sent) return;
      sent = true;
      const { password, ...d } = formData(form);
      const pw = await sealedPw(password);
      if (savePw !== null) savePw = pw;                  // "save password" was ticked: keep the one tried now
      extra = { ...extra, ...d, ...pw };
      s.start(extra);
    } },
      h('h2', {}, t('ask_credentials', conn.host)), credentialFields(),
      h('button', { class: 'btn primary', style: 'width:100%' }, t('connect')));
    box(closeX(), form);
    form.querySelector('input').focus();
  }
  /**
   * The gateway's own account (not the computer's) refused the password typed for it: that one asked again, the computer's
   * kept as it was given. Before, the computer's password was asked instead.
   */
  function askGwCredentials() {
    let sent = false;                                    // (once, as the connect dialog: before, a double click started it twice)
    const form = h('form', { onsubmit: async (e) => {
      e.preventDefault();
      if (sent) return;
      sent = true;
      const typed = formData(form).gw_password ?? '';
      const g = await sealPassword(typed, s.csrf).catch(() => null);
      delete extra.gw_password;
      delete extra.gw_password_sealed;
      extra = { ...extra, ...(g ? { gw_password_sealed: g } : { gw_password: typed }) };
      s.start(extra);
    } },
      h('h2', {}, t('ask_gw_credentials', conn.gw)),
      field(t('gw_password_typed', conn.gw_user), h('input', { name: 'gw_password', type: 'password', required: true, autocomplete: 'off' })),
      h('button', { class: 'btn primary', style: 'width:100%' }, t('connect')));
    box(closeX(), form);
    form.querySelector('input').focus();
  }
  function onState(state, info) {
    overlay.classList.toggle('hidden', state === 'connected');
    if (state === 'ended' || state === 'reconnecting') gwOpen?.(false);   // (a gateway's window of that connection)
    if (state !== 'connected' && (watchers || shares.length || made)) {   // the links went with that connection's session
      shares = [];
      made = null;
      s.onViewers(0);
    }
    if (taskbar && !info.quiet) drawTaskbar(state === 'connected' ? s.railWindows() : []);   // RemoteApp: opening it (a spinner) until its window comes
    if (state === 'ended' && ['auth', 'csrf', 'signed_out'].includes(info.end)) {   // the web session is over: said so
      popups.splice(0).forEach((w) => w.close());        // (the other screens' windows too)
      sessionEnded(info.reason);
      return;
    }
    if (state === 'ended') watchSession();               // checked now if it should be over
    if (state === 'connected') {
      // the sharpest picture asked for (this screen enlarges what it shows) and not given: the server is close to the limit of
      // its resources; said once
      if (s.scaleAsked > 100 && info.scale === 100 && !sharpSaid) { sharpSaid = true; toast(t('hidpi_busy'), false, 8000); }
      if (savePw) {                                      // "save password" ticked in the connect dialog: stored once it worked
        const pw = savePw;
        savePw = null;
        attempt(async () => { await api('conns.password', { id: conn.id, ...pw }); conn.has_pass = true; });
      }
      bar.classList.add('tucked');
      // (connected again by itself while its user writes in a panel of the page: the focus stays there. Before, what they
      // typed went on into the remote program)
      if (!everConnected || !document.activeElement?.closest?.('.panel, .modal-back')) s.focus();
      everConnected = true;
      if (s.multi && s.views.length < s.screens.length && !panelOpen) toggle('screens', showScreens);
      return;
    }
    if (state === 'ended' && restartAll) {               // stopped to come back with all the screens (after the old stream's stop)
      restartAll = false;
      setTimeout(() => s.start(extra), 400);
      return;
    }
    if (state === 'ended') popups.splice(0).forEach((w) => w.close());
    // RemoteApp connected again quietly (the server ended the session while its program was opening): the spinner stays
    if ((state === 'connecting' || state === 'reconnecting') && info.quiet) { overlay.classList.add('hidden'); return; }
    if (state === 'connecting' || state === 'reconnecting') return box(h('div', { class: 'spinner' }), state === 'connecting' ? t('connecting') : t('reconnecting', info.attempt, S.user.reconnect));
    if (state === 'waking') return box(h('div', { class: 'spinner' }), t('waking'));
    // ended
    // a computer that sends its data unsigned (Standard RDP Security's level "Low"): what of the connection it gets, ticked by
    // the user one by one (nothing to begin with), kept for it (its fingerprint) until they open the connection again; with
    // its certificate, when that is asked about too
    const list = info.ask?.length && h('div', { class: 'unsigned-list' }, info.ask.map((k) => check(t('unsigned_' + k), { name: k })));
    const risk = list && [h('p', {}, t('unsigned_text')), list];
    const go = (more = {}) => {
      if (list) {
        const { [info.detail]: _, ...others } = extra.unsigned || {};
        extra.unsigned = { ...others, [info.detail]: info.ask.filter((k) => list.querySelector(`[name=${k}]`).checked) };   // (the last answered, last)
      }
      Object.assign(extra, more);
      s.start(extra);
    };
    if (info.end === 'rdp_unsigned') {
      return box(h('h2', {}, info.host ? t('r_rdp_unsigned_host', info.host) : t('r_rdp_unsigned')), risk,
        h('div', { class: 'row end' }, btn(t('cancel'), closeTab), btn(t('connect'), () => go(), 'primary')));
    }
    // a certificate: never seen (the user compares its fingerprints and trusts it), changed, or not the one set in the connection
    // (no way on but its maker's); its SHA-1 as Windows shows it
    if (['cert_new', 'cert_changed', 'cert_unexpected'].includes(info.end)) {
      const k = info.end.slice(5), prints = h('div', { class: 'cert-prints' }, h('p', { class: 'small' }, t('cert_sha256')), h('p', { class: 'mono small' }, fingerprint(info.detail)),
        info.sha1 && h('p', { class: 'small' }, t('cert_sha1')), info.sha1 && h('p', { class: 'mono small' }, fingerprint(info.sha1)));
      // an administrator trusts it for every user of this computer when he ticks it (a renewed one in place of the one fixed:
      // only so). Before, ticked already: one accepted without a thought (a computer an imported file named) was fixed for all
      const all = S.user.role === 'admin' && !info.host && h('input', { type: 'checkbox', checked: info.end === 'cert_unexpected', disabled: info.end === 'cert_unexpected' });
      const none = info.end === 'cert_unexpected' && !all;
      return box(h('h2', {}, info.host ? t(`r_cert_${k}_host`, info.host) : t(`r_cert_${k}`)), h('p', {}, t(`cert_${k}_text`)), prints,
        all && h('label', { class: 'check' }, all, t('cert_all')), !none && risk,
        h('div', { class: 'row end' }, none ? btn(t('close'), closeTab, 'primary')
          : [btn(t('cancel'), closeTab), btn(t('accept_cert'), () => go({ trust: info.detail, trust_all: !!all?.checked }), 'primary')]));
    }
    if (info.end === 'gateway_auth' && conn.gw_user && !conn.has_gw_pass) return askGwCredentials();   // (the gateway's own account's)
    if (['auth_failed', 'gateway_auth'].includes(info.end) && !conn.has_pass && !(info.end === 'gateway_auth' && conn.gw_user)) return askCredentials();   // (the gateway's: the same password)
    const ei = info.errorInfo && t('ei_' + info.errorInfo) !== 'ei_' + info.errorInfo ? t('ei_' + info.errorInfo) : null;
    const msg = ei || (info.end === 'conn_in_use' && info.by ? t('r_conn_in_use_by', info.by, new Date(info.since).toLocaleTimeString(getLang(), { hour: '2-digit', minute: '2-digit' }))
      : t('r_' + info.end) !== 'r_' + info.end ? t('r_' + info.end) : t('disconnected'));
    const again = btn(t('reconnect'), () => { delete extra.unsigned; s.start(extra); }, 'primary');   // (opened again: asked again)
    box(h('h2', {}, t('disconnected')), h('p', {}, msg), h('div', { class: 'row end' }, btn(t('close'), closeTab), again));
    again.focus();                                       // (the keyboard was left on the remote screen, with nothing behind it)
  }

  if (conn.ask || !conn.has_pass || needsGwPw) connectDialog();
  else {
    setup(conn);
    extra = { ...extra, opts: { paste: pasteFor(conn.paste) } };   // only the browser knows whether it is a phone
    // without the dialog there is no click: full screen at once only where a policy allows it, else at the first press
    startFull = fullOk && conn.full !== false;
    if (startFull) mainFull.start();
    (async () => {                                       // (its camera in H.264 too: before, only from the dialog)
      extra.cam = !!conn.mic && await CamCapture.present();
      if (extra.cam) extra.cam_h264 = await CamCapture.h264();
      s.start(extra);
    })();
  }
}

// ------------------------------------------------------------------ a session's recording

/** h:mm:ss (or m:ss) of milliseconds. */
const clockText = (ms) => {
  const s = Math.floor(ms / 1000), hh = Math.floor(s / 3600), mm = Math.floor(s / 60) % 60, ss = String(s % 60).padStart(2, '0');
  return hh ? `${hh}:${String(mm).padStart(2, '0')}:${ss}` : `${mm}:${ss}`;
};

/**
 * The video (WebM) of recording `sid` ({conn, started, seconds, sound, width, height} of its details: info), made in this
 * browser as fast as it goes and saved, once the user said yes to the room it may take (by how long it lasts); a window
 * shows how far it got, its Cancel stops it.
 */
async function downloadRecordingVideo(sid, info) {
  if (info.kind === 'video') return downloadPageVideo(sid, info);
  const room = videoEstimate(info);
  const go = await modal(t('rec_video'), h('p', {}, t('rec_video_size', fmtSize(room.most), fmtSize(room.about))),
    (close) => [btn(t('cancel'), () => close(false)), btn(t('download'), () => close(true), 'primary', 'download')]);
  if (!go) return;
  const total = info.ended ? (info.seconds || 0) * 1000 : Math.max(1000, Date.now() - (Date.parse(info.started) || Date.now()));
  const ctrl = new AbortController();
  const done = h('progress', { max: Math.max(1000, total), value: 0 });
  const at = h('span', { class: 'small muted' }, clockText(0) + ' / ' + clockText(total));
  let closeIt = null;
  modal(t('rec_video'), h('div', { class: 'rec-video' }, h('p', { class: 'small' }, t('rec_video_making')), done, at),
    (close) => { closeIt = close; return [btn(t('cancel'), () => close(null))]; }).then(() => ctrl.abort());
  const name = recFileName(info, 'webm');
  recordingVideo({ sid, info, csrf: S.csrf, signal: ctrl.signal, onProgress: (ms) => { done.value = ms; at.textContent = clockText(ms) + ' / ' + clockText(total); } })
    .then((blob) => { saveBlob(blob, name); closeIt?.(true); }, (e) => {
      if (e?.message === 'stopped') return;
      closeIt?.(false);
      const known = ['video_unsupported', 'recording_damaged', 'not_found', 'forbidden'];
      toast(errText(known.includes(e?.message) ? e.message : 'video_failed'), true);
    });
}

/** A recording's file name: mudesk-<connection>-<when it started>.<ext>. */
const recFileName = (info, ext) => ('mudesk-' + (info.conn || 'session') + '-' + String(info.started || '').slice(0, 16)).replace(/[^\w.-]+/g, '_') + '.' + ext;

/** Whether this browser downloads recording r as a video: one made in the page is one already; another is made here (WebCodecs). */
const canDownload = (r) => r.kind === 'video' || canMakeVideo();

/**
 * The video of a recording made in the page (WebM, or MP4 from Safari), saved once the user said yes to its size: read
 * from the gateway (blob: already read by the player), a window showing how far it got, its Cancel stopping it.
 */
async function downloadPageVideo(sid, info, blob = null) {
  const go = await modal(t('rec_video'), h('p', {}, t('rec_file_size', fmtSize(info.bytes || 0))),
    (close) => [btn(t('cancel'), () => close(false)), btn(t('download'), () => close(true), 'primary', 'download')]);
  if (!go) return;
  const name = recFileName(info, info.mime === 'video/mp4' ? 'mp4' : 'webm');
  if (blob) { saveBlob(blob, name); return; }
  const ctrl = new AbortController();
  const done = h('progress', { max: Math.max(1, info.bytes || 1), value: 0 });
  let closeIt = null;
  modal(t('rec_video'), h('div', { class: 'rec-video' }, h('p', { class: 'small' }, t('rec_loading')), done),
    (close) => { closeIt = close; return [btn(t('cancel'), () => close(null))]; }).then(() => ctrl.abort());
  loadPageVideo({ sid, csrf: S.csrf, mime: info.mime, signal: ctrl.signal, onProgress: (n) => { done.value = n; } })
    .then((b) => { saveBlob(b, name); closeIt?.(true); }, (e) => {
      if (ctrl.signal.aborted) return;
      closeIt?.(false);
      if (e?.blob) saveBlob(e.blob, name);               // (what could be read of it)
      toast(errText(['not_found', 'forbidden'].includes(e?.message) ? e.message : 'recording_damaged'), true);
    });
}

/**
 * A recording made in the page (#/rec/<sid>, kind "video"): its video read whole from the gateway, then played by the
 * browser's own player (pause, position, speed, full screen), and downloaded as it is.
 */
function viewPageVideo(sid, info, back) {
  const video = h('video', { class: 'rec-play', controls: true, playsinline: true });
  const overlay = h('div', { class: 'overlay' });
  const box = (...c) => fill(overlay, h('div', { class: 'box' }, ...c));
  let blob = null, url = null;
  const dl = h('button', { type: 'button', title: t('rec_video'), 'aria-label': t('rec_video'), disabled: true, onclick: () => downloadPageVideo(sid, info, blob) }, icon('download'));
  const bar = h('div', { class: 'rec-bar' }, h('a', { href: back, title: t('back'), 'aria-label': t('back') }, icon('x')), dl,
    h('span', { class: 'rec-who' }, `${info.user || ''} · ${info.conn || ''} · ${fmtDate(info.started)}`, info.truncated ? ' · ' + t('rec_cut') : ''));
  fill(app, h('div', { class: 'session rec' }, video, overlay, bar));
  endRdp();                                              // a session left by a previous view of this page
  const ctrl = new AbortController();
  currentRdp = { stop: () => { ctrl.abort(); video.removeAttribute('src'); if (url) URL.revokeObjectURL(url); } };   // (let go when the page is left)
  const got = h('progress', { max: Math.max(1, info.bytes || 1), value: 0 });
  box(h('p', {}, t('rec_loading')), got);
  const show = (b) => {
    blob = b;
    url = URL.createObjectURL(b);
    video.src = url;
    dl.disabled = false;
    overlay.classList.add('hidden');
    video.play().catch(() => {});                        // (a browser that does not play on its own: its play button)
  };
  loadPageVideo({ sid, csrf: S.csrf, mime: info.mime, signal: ctrl.signal, onProgress: (n) => { got.value = n; } }).then(show, (e) => {
    if (ctrl.signal.aborted) return;
    if (e?.blob?.size) { show(e.blob); toast(errText('recording_damaged'), true); return; }   // (what could be read of it)
    if (['auth', 'csrf'].includes(e?.message)) { sessionEnded(); return; }
    box(h('p', { class: 'error' }, errText(['not_found', 'forbidden'].includes(e?.message) ? e.message : 'recording_damaged')),
      h('div', { class: 'row end' }, h('a', { class: 'btn', href: back }, t('back'))));
  });
}

/**
 * A session's recording (#/rec/<sid>): played with the session's own decoders, for administrators and auditors (from the
 * administration) and for its user when they started it (from their recordings); one made in the page with the browser's
 * player.
 */
async function viewRecording(sid) {
  document.title = t('app');
  fill(app, h('div', { class: 'center muted' }, t('loading')));
  let why = 'not_found';                                         // (or one still being made, not this user's: said so)
  const info = (await attempt(() => api('recording.info', { sid }).catch((e) => {
    if (e?.message !== 'recording_live') throw e;
    why = e.message;
  })))?.recording;
  if (route().view !== 'rec' || route().arg !== sid) return;     // the user went elsewhere meanwhile
  const back = ['#/admin/recordings', '#/admin/audit', '#/recordings'].includes(recFrom) ? recFrom
    : ['admin', 'auditor'].includes(S.user.role) ? '#/admin/recordings' : '#/recordings';
  if (!info) {
    fill(app, h('div', { class: 'center' }, h('div', { class: 'auth' }, h('p', {}, errText(why)), h('a', { class: 'btn', href: back }, t('back')))));
    return;
  }
  document.title = (info.conn || '') + ' · ' + t('rec_title') + ' · ' + t('app');
  if (info.kind === 'video') return viewPageVideo(sid, info, back);
  // a session still running has no length yet: up to now
  const total = info.ended ? (info.seconds || 0) * 1000 : Math.max(1000, Date.now() - (Date.parse(info.started) || Date.now()));
  const canvas = h('canvas', { width: 1024, height: 768, tabindex: -1 });
  const keyboard = h('textarea', { class: 'kbd', 'aria-label': t('rec_title') });
  const overlay = h('div', { class: 'overlay hidden' });
  const time = h('span', { class: 'rec-time' }, clockText(0) + ' / ' + clockText(total));
  const seek = h('input', { type: 'range', min: 0, max: Math.max(1000, total), step: 1000, value: 0, 'aria-label': t('rec_position') });
  const speed = h('select', { 'aria-label': t('rec_speed') }, [1, 2, 4, 8].map((v) => h('option', { value: v }, v + '×')));
  let paused = false, seeking = false;
  const toggle = h('button', { type: 'button', onclick: () => { paused = !paused; s.replayCmd(paused ? 'pause' : 'play'); drawToggle(); } });
  const drawToggle = () => { fill(toggle, icon(paused ? 'play' : 'pause')); toggle.setAttribute('title', t(paused ? 'rec_resume' : 'rec_pause')); toggle.setAttribute('aria-label', t(paused ? 'rec_resume' : 'rec_pause')); };
  drawToggle();
  // its video (WebM), made in this browser from the recording: as fast as it goes, while it is watched or not
  const bar = h('div', { class: 'rec-bar' },
    h('a', { href: back, title: t('back'), 'aria-label': t('back') }, icon('x')), toggle, time, seek, speed,
    canDownload(info) && h('button', { type: 'button', title: t('rec_video'), 'aria-label': t('rec_video'), onclick: () => downloadRecordingVideo(sid, info) }, icon('download')),
    h('span', { class: 'rec-who' }, `${info.user || ''} · ${info.conn || ''} · ${fmtDate(info.started)}`, info.truncated ? ' · ' + t('rec_cut') : ''));
  const root = h('div', { class: 'session rec' }, canvas, keyboard, overlay, bar);
  fill(app, root);
  const box = (...c) => fill(overlay, h('div', { class: 'box' }, ...c));
  const s = new RdpSession({ container: root, canvas, keyboard, conn: { id: '', name: '' }, csrf: S.csrf, retries: 0, replay: { sid, from: 0, speed: 1 }, onState });
  endRdp();                                              // a session left by a previous view of this page
  currentRdp = s;
  // its sound, at normal speed (the click that opened it lets the page play it; any other click or key too)
  s.audio = info.sound ? new AudioPlayer(s.maySound) : null;
  if (s.audio) {
    s.audio.unlock();
    onGesture(root, () => s.audio.unlock());
  }
  s.onReplayPos = (ms, done) => {
    const at = done ? Math.max(ms, total) : ms;            // (nothing is recorded while the screen stays still: at its end, all of it)
    time.textContent = clockText(at) + ' / ' + clockText(total);
    if (!seeking) seek.value = at;
  };
  const from = (ms) => { s.replay.from = ms; paused = false; drawToggle(); overlay.classList.add('hidden'); s.start(); };
  seek.addEventListener('input', () => { seeking = true; });
  seek.addEventListener('change', () => { seeking = false; from(+seek.value); });   // played again up to there, then at its pace
  speed.addEventListener('change', () => { s.replay.speed = +speed.value; s.replayCmd('speed', +speed.value); s.audio?.setMuted(+speed.value !== 1); });
  function onState(state, info) {
    if (state !== 'ended') return;
    if (['auth', 'csrf'].includes(info.end)) { sessionEnded(info.reason); return; }   // the web session is over
    const why = info.end && !['network', 'user'].includes(info.end) ? h('p', { class: 'error' }, errText(info.end)) : null;   // (refused: not found, forbidden...)
    box(h('h2', {}, t('rec_end')), why, h('div', { class: 'row end' }, h('a', { class: 'btn', href: back }, t('back')), btn(t('rec_again'), () => from(0), 'primary')));
    overlay.classList.remove('hidden');
  }
  s.start();
}

// ------------------------------------------------------------------ a shared session, as a guest

/** Watching a session shared with a link (#/watch/<link>): no account needed; using it too when its owner allowed it. */
function viewWatch(link) {
  document.title = t('app');
  const canvas = h('canvas', { width: 1024, height: 768, tabindex: -1 });
  const keyboard = h('textarea', { class: 'kbd', autocapitalize: 'off', autocomplete: 'off', spellcheck: 'false', 'aria-label': t('share_guest') });
  const overlay = h('div', { class: 'overlay' });
  const badge = h('div', { class: 'watch-badge hidden', role: 'status' });
  const recBadge = h('div', { class: 'rec-badge hidden', role: 'status' }, t('rec_badge'));
  const root = h('div', { class: 'session' }, canvas, keyboard, badge, recBadge, overlay);
  fill(app, root);
  const box = (...c) => fill(overlay, h('div', { class: 'box' }, ...c));
  const s = new RdpSession({ container: root, canvas, keyboard, conn: { id: '', name: '' }, csrf: S.csrf, retries: 0, guest: { link }, onState });
  s.onRecording = (on) => recBadge.classList.toggle('hidden', !on);
  endRdp();                                              // a session left by a previous view of this page
  currentRdp = s;
  function onState(state, info) {
    overlay.classList.toggle('hidden', state === 'connected');
    if (state === 'connected') {
      document.title = info.conn + ' · ' + t('app');
      fill(badge, icon('eye'), ' ', t(info.watch === 'control' ? 'share_watching_control' : 'share_watching', info.owner, info.conn));
      if (info.control_ended) toast(t('share_control_idle'));   // (not used for the administrator's minutes: watching on)
      badge.classList.remove('hidden', 'faded');
      setTimeout(() => badge.classList.add('faded'), 6000);   // then out of the way of the desktop
      if (info.watch === 'control') s.focus();
      return;
    }
    if (state === 'connecting' || state === 'reconnecting') return box(h('div', { class: 'spinner' }), t('share_joining'));
    badge.classList.add('hidden');
    if (info?.end === 'busy') {                          // the limit of all users reached (a guest counts in it): said as such
      return box(h('p', { class: 'error' }, t('r_busy')), h('div', { class: 'row end' }, btn(t('retry'), () => s.start(), 'primary')));
    }
    box(h('h2', {}, t('share_over')), h('p', {}, t('share_over_text')), h('div', { class: 'row end' }, btn(t('retry'), () => s.start(), 'primary')));
  }
  s.start();
}

// ------------------------------------------------------------------ start

// the server cannot answer: what happened, in the browser's language, and a way to try again
loadState().then(() => { render(); probeWs(); checkDataFolder({ api, pref: tabPref, reload: () => location.reload() }); }, (e) => {
  setLang(browserLang());
  if (e instanceof ApiError && e.message === 'restoring') setTimeout(() => location.reload(), 3000);   // (as ErrorPage's)
  authScreen(h('div', {}, h('p', { class: 'error' }, e instanceof ApiError ? errText(e.message) : t('r_network')),
    h('div', { class: 'row end' }, btn(t('retry'), () => location.reload(), 'primary'))));
});
