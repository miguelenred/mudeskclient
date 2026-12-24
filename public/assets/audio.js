// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// Plays the remote session's audio (IMA ADPCM, A-law, mu-law or PCM) with the Web Audio API.
'use strict';

import { soundCost } from './gfx.js';

export const IMA_STEP = [7, 8, 9, 10, 11, 12, 13, 14, 16, 17, 19, 21, 23, 25, 28, 31, 34, 37, 41, 45, 50, 55, 60, 66, 73, 80, 88, 97,
  107, 118, 130, 143, 157, 173, 190, 209, 230, 253, 279, 307, 337, 371, 408, 449, 494, 544, 598, 658, 724, 796, 876, 963, 1060,
  1166, 1282, 1411, 1552, 1707, 1878, 2066, 2272, 2499, 2749, 3024, 3327, 3660, 4026, 4428, 4871, 5358, 5894, 6484, 7132, 7845,
  8630, 9493, 10442, 11487, 12635, 13899, 15289, 16818, 18500, 20350, 22385, 24623, 27086, 29794, 32767];
export const IMA_INDEX = [-1, -1, -1, -1, 2, 4, 6, 8];

const law = (alaw) => {
  const t = new Float32Array(256);
  for (let i = 0; i < 256; i++) {
    let v;
    if (alaw) {
      const a = i ^ 0x55, seg = (a >> 4) & 7;
      v = ((a & 0x0f) << 4) + 8;
      if (seg) v = (v + 0x100) << (seg - 1);
      v = a & 0x80 ? v : -v;
    } else {
      const u = ~i & 0xff, seg = (u >> 4) & 7;
      v = ((((u & 0x0f) << 3) + 0x84) << seg) - 0x84;
      v = u & 0x80 ? -v : v;
    }
    t[i] = v / 32768;
  }
  return t;
};
const ALAW = law(true), ULAW = law(false);

// bytes of a chunk decoded, at most: the server's sound comes in 65,535 at most (its length has 16 bits), a recording's
// microphone in a second's and a block's (225,000: see Audin::fromBrowser). Before, one of 16 MB was 35 minutes of sound,
// 128 MB in memory until it ended
const CHUNK_MAX = 1 << 18;

/** Samples of each channel in a chunk of n bytes, before it is decoded (0: nothing to play in it). */
export function audioFrames({ tag, ch, bits, align }, n) {
  n = Math.min(n, CHUNK_MAX);
  if (tag === 0x0001) return Math.floor(n / ((bits >> 3) * ch)) || 0;
  if (tag === 0x0006 || tag === 0x0007) return Math.floor(n / ch);
  // IMA ADPCM: blocks of align bytes, a 4-byte header per channel, then 4-byte groups per channel (other blocks: nothing)
  return align > 4 * ch && (align - 4 * ch) % (4 * ch) === 0 ? Math.floor(n / align) * (((align - 4 * ch) * 2) / ch + 1) : 0;
}

/** Whether a sound format is one the page plays: 1 or 2 channels, 8 to 192 kHz. */
export const playable = (fmt) => !!fmt && fmt.ch >= 1 && fmt.ch <= 2 && fmt.rate >= 8000 && fmt.rate <= 192000;

/** Decodes one audio chunk. fmt: {tag, ch, rate, bits, align}. Returns one Float32Array per channel. */
export function decodeAudio(fmt, u8) {
  const ch = fmt.ch, frames = audioFrames(fmt, u8.length);
  if (!frames) return [];
  const out = Array.from({ length: ch }, () => new Float32Array(frames));
  if (fmt.tag === 0x0001) {
    const bytes = fmt.bits >> 3;
    const dv = new DataView(u8.buffer, u8.byteOffset, u8.byteLength);
    for (let i = 0; i < frames; i++) {
      for (let c = 0; c < ch; c++) {
        const o = (i * ch + c) * bytes;
        out[c][i] = bytes === 2 ? dv.getInt16(o, true) / 32768 : (u8[o] - 128) / 128;
      }
    }
    return out;
  }
  if (fmt.tag === 0x0006 || fmt.tag === 0x0007) {
    const table = fmt.tag === 0x0006 ? ALAW : ULAW;
    for (let i = 0; i < frames; i++) for (let c = 0; c < ch; c++) out[c][i] = table[u8[i * ch + c]];
    return out;
  }
  const align = fmt.align, perBlock = ((align - 4 * ch) * 2) / ch + 1, blocks = frames / perBlock;
  for (let b = 0; b < blocks; b++) {
    const base = b * align;
    for (let c = 0; c < ch; c++) {
      let pred = (u8[base + c * 4] | (u8[base + c * 4 + 1] << 8)) << 16 >> 16;
      let idx = Math.min(88, u8[base + c * 4 + 2]);
      const dst = out[c];
      let n = b * perBlock;
      dst[n++] = pred / 32768;
      for (let g = 0; ; g++) {
        const o = base + 4 * ch + (g * ch + c) * 4;
        if (o + 4 > base + align) break;
        for (let k = 0; k < 8; k++) {
          const nib = (u8[o + (k >> 1)] >> ((k & 1) * 4)) & 0x0f;
          const step = IMA_STEP[idx];
          let diff = step >> 3;
          if (nib & 4) diff += step;
          if (nib & 2) diff += step >> 1;
          if (nib & 1) diff += step >> 2;
          pred = Math.max(-32768, Math.min(32767, nib & 8 ? pred - diff : pred + diff));
          idx = Math.max(0, Math.min(88, idx + IMA_INDEX[nib & 7]));
          dst[n++] = pred / 32768;
        }
      }
    }
  }
  return out;
}

/** The microphone's format of a frame 13 (F_MIC: 1, u32 rate, u8 channels; 16-bit PCM), or null (0: it stopped). */
export function micFormat(d) {
  if (d[0] !== 1 || d.length < 6) return null;
  const rate = new DataView(d.buffer, d.byteOffset, d.byteLength).getUint32(1, true), ch = d[5];
  return ch >= 1 && ch <= 2 && rate >= 8000 && rate <= 192000 ? { tag: 1, ch, rate, bits: 16, align: 2 * ch } : null;
}

/**
 * When a piece of `dur` seconds of sound that comes at `now` is heard, on a line of them (newLine): after the one before;
 * `lead` from now once the line is silent (within `gap`); and late, `lead` from now too, in place of what waits: after a cut
 * in the network the pieces of all of it come together, more than half a second of them, or than two. A sound in pieces of
 * over half a second may be sent ahead of its time, not as it sounds: heard whole, up to 30 s waiting, until it is seen how
 * far ahead its server sends it: once a sound has gone on for 3 s at its pace, the most it was ahead of the clock. (By how
 * long its pieces are alone, those of 1 s sent as they sound were heard 19 s late, for good, after a cut of 20 s.) `sec`: the
 * line's units in a second. Moves line.next to where it goes; returns 'late', 'silent' or ''.
 */
const LATE = 0.5, AHEAD = 30, KNOWN = 3;
export function turn(line, now, dur, sec = 1, gap = 0, lead = 0) {
  if (line.pace === null && line.next < now - dur / 2) line.from = line.made = now;   // (a sound begins)
  else {
    line.made += dur;
    if (line.pace !== null || now - line.from >= Math.max(KNOWN * sec, (line.made - line.from) / 2)) line.pace = Math.max(line.pace, line.made - now);
  }
  const longest = Math.max(line.longest, dur), long = longest > LATE * sec;
  const most = Math.min(AHEAD * sec, Math.max(LATE * sec, 2 * longest) + (long ? line.pace ?? AHEAD * sec : 0));
  const how = line.next < now + gap ? 'silent' : line.next > now + most ? 'late' : '';
  line.longest = how ? dur : longest;
  if (how) line.next = now + lead;
  return how;
}
/**
 * A line of sound. next: where its last piece ends; longest: its longest one since it was silent; from: when the sound that
 * goes on began; made: until when it lasts, had it been played from then on without a break; pace: how far ahead of the
 * clock its server sends it (null: not known yet).
 */
export const newLine = () => ({ next: 0, longest: 0, from: 0, made: 0, pace: null });

// bytes any piece of sound counts for when it comes, besides soundCost once it is decoded
const SEEN = 64;
// after a cut (see turn), seconds: what waits is decoded from READY before it is to be heard, STEP of it at a time, and all
// of it once SETTLED went by without another cut
const READY = 0.03, STEP = 0.15, SETTLED = 0.25;

/** Plays the session's sound. may(n): whether n bytes more of it may be decoded now (the page's budget, see RdpSession). */
export class AudioPlayer {
  constructor(may = () => true) {
    this.may = may;
    this.ctx = null;
    this.formats = [];
    this.list = null;                                    // the server's list of them, not read yet
    this.line = this.#newLine();
    this.micFmt = null;                                  // (a recording played: the user's microphone, heard with the session,
    this.micLine = this.#newLine();                      // on a line of its own)
    this.out = null;                                     // where it plays (a recording made in the page: its own line), else the speakers
    this.muted = false;
  }

  /**
   * A line, with its pieces not ended yet (playing: source => { from, to }) and those not decoded yet, in order (waiting:
   * { fmt, bytes, at }; cutAt: when it was last cut; timer: that decodes them).
   */
  #newLine() { return Object.assign(newLine(), { playing: new Map(), waiting: [], cutAt: 0, timer: 0 }); }

  /** Must be called from a user gesture (browser autoplay rules). */
  unlock() {
    try {
      this.ctx ??= new AudioContext({ latencyHint: 'interactive' });
      if (this.ctx.state === 'suspended') this.ctx.resume();
    } catch { /* no audio support */ }
  }

  onMessage(d) {
    const kind = String.fromCharCode(d[0]);
    if (kind === 'F') { this.list = d.subarray(1); return; }
    if (kind !== 'W' || this.muted || !this.ctx || this.ctx.state !== 'running') return;
    // read with the next piece, and kept until then: left out with the pieces past the budget, all that came later was played
    // in the formats of before
    if (this.list) {
      if (!this.may(soundCost(this.list.length))) return;
      const list = this.list;
      this.list = null;
      this.formats = JSON.parse(new TextDecoder().decode(list));
    }
    const fmt = this.formats[d[1] | (d[2] << 8)];
    // the gateway only takes formats the page plays (1-2 channels, 8-192 kHz); a chunk of any other is dropped, never thrown
    if (!playable(fmt)) return;
    this.#play(fmt, d.subarray(3), this.line);
  }

  /** A recording played: the microphone's format (frame 13), then what it sent (frame 32, see Recording::MIC). */
  micFormat(d) { this.micFmt = micFormat(d); }

  micData(d) {
    if (this.micFmt && !this.muted && this.ctx?.state === 'running') this.#play(this.micFmt, d, this.micLine);
  }

  /**
   * Played in its turn on its line (see turn). Before, one that came late was played over what waited: a burst of sound was
   * heard several times at once, and all of it stayed in memory until it ended (128 MB from a hostile server, 512 MB). From a
   * cut on, a piece is decoded only when it is about to be heard: the rest of the burst, left out by the next cut, takes
   * nothing of the page's budget (decoded as they came, the 30 s of a cut were past it, and the newest was what was missing).
   */
  #play(fmt, bytes, line) {
    const now = this.ctx.currentTime, dur = audioFrames(fmt, bytes.length) / fmt.rate;
    if (!dur || !this.may(SEEN)) return;
    this.#decode(line);
    const late = turn(line, now, dur, 1, 0.02, 0.06) === 'late';
    if (late) {
      this.#cut(line, line.next);
      line.cutAt = now;
    }
    const piece = { fmt, bytes, at: line.next };
    line.next += dur;
    if (!late && !line.waiting.length) { this.#sound(piece, line); return; }
    line.waiting.push(piece);
    this.#later(line);
  }

  /** The pieces of a line that wait and are to be heard soon, decoded; all of them once no cut came for a while. */
  #decode(line) {
    const w = line.waiting, now = this.ctx?.currentTime;
    if (!w.length || this.ctx?.state !== 'running') return;
    const all = now >= line.cutAt + SETTLED;
    if (w[0].at < now) {                                 // (the page was busy, or hidden and its timers late: each one that much later)
      const behind = now + 0.02 - w[0].at;
      for (const p of w) p.at += behind;
      line.next += behind;
    }
    if (all || w[0].at < now + READY) {
      const n = all ? -1 : w.findIndex((p) => p.at >= now + STEP);
      for (const p of w.splice(0, n < 0 ? w.length : n)) this.#sound(p, line);
    }
    this.#later(line);
  }

  /** #decode, when the first piece that waits needs it. */
  #later(line) {
    if (line.timer || !line.waiting.length) return;
    const at = Math.min(line.waiting[0].at - READY, line.cutAt + SETTLED);
    line.timer = setTimeout(() => { line.timer = 0; this.#decode(line); }, Math.max(5, (at - this.ctx.currentTime) * 1000));
  }

  /** A piece decoded and given to the audio context, to be heard at its time. */
  #sound({ fmt, bytes, at }, line) {
    if (!this.may(soundCost(bytes.length))) return;
    let buf;
    try {
      const chans = decodeAudio(fmt, bytes);
      buf = this.ctx.createBuffer(chans.length, chans[0].length, fmt.rate);
      chans.forEach((c, i) => buf.copyToChannel(c, i));
    } catch {
      return;
    }
    const src = this.ctx.createBufferSource();
    src.buffer = buf;
    src.connect(this.out ?? this.ctx.destination);
    src.onended = () => line.playing.delete(src);
    src.start(at);
    line.playing.set(src, { from: at, to: at + buf.duration });
  }

  /**
   * What a line has left to play, left out from `at` on (its context's time). One cut before is let end when it was to: the
   * last stop() is the one that counts, so at each cut of a burst all of those sounded on (13 at once; before, 500 MB of
   * them in 10 s of a hostile server's).
   */
  #cut(line, at) {
    const w = line.waiting;
    for (let i = 0; i < w.length && w[i].at < at; i++) this.#sound(w[i], line);   // (heard until then)
    w.length = 0;
    clearTimeout(line.timer);
    line.timer = 0;
    for (const [src, p] of line.playing) {
      if (p.to <= at) continue;
      src.stop(p.to = at);
      if (p.from < at) continue;                         // (it plays: until then)
      src.disconnect();
      line.playing.delete(src);
    }
  }

  setMuted(m) {
    this.muted = m;
    if (!m) return;
    for (const line of [this.line, this.micLine]) {
      this.#cut(line, 0);
      line.next = 0;
    }
  }

  /** The page is done with it: its audio context closed (browsers keep only so many). */
  close() {
    this.setMuted(true);
    this.ctx?.close().catch(() => {});
    this.ctx = null;
  }
}
