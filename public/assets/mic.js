// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// This computer's microphone for the remote computer (a connection option, off by default): recorded only while a program
// there records, as the gateway says (and in which format): IMA ADPCM when the remote computer takes it (a quarter of the
// bytes of 16-bit PCM), else 16-bit PCM.
'use strict';

import { IMA_STEP, IMA_INDEX } from './audio.js';

const SEND_MS = 100;                                     // sent in pieces of about this long: fewer requests, a little more delay

/**
 * IMA ADPCM (WAVE_FORMAT_DVI_ADPCM, as audio.js decodes it): blocks of `align` bytes, each with a 4-byte header per channel
 * (its first sample, the step index) and then 4-byte groups of 8 samples per channel, low nibble first. 16-bit PCM in
 * (interleaved), whole blocks out; the samples short of a block wait for the next call. The step index goes on from block
 * to block, as Windows' own encoder does.
 */
export class ImaEncoder {
  constructor(ch, align) {
    this.ch = ch;
    this.align = align;
    this.spb = ((align - 4 * ch) * 2) / ch + 1;          // samples per block and channel
    this.idx = new Uint8Array(ch);
    this.rest = new Int16Array(0);
  }

  /** pcm: Int16Array, interleaved; returns the whole blocks it completes (a Uint8Array, maybe empty). */
  push(pcm) {
    const n = this.spb * this.ch;
    let src = pcm;
    if (this.rest.length) {
      src = new Int16Array(this.rest.length + pcm.length);
      src.set(this.rest);
      src.set(pcm, this.rest.length);
    }
    const blocks = Math.floor(src.length / n), out = new Uint8Array(blocks * this.align);
    for (let b = 0; b < blocks; b++) this.#block(src, b * n, out, b * this.align);
    this.rest = src.slice(blocks * n);
    return out;
  }

  #block(src, at, out, o) {
    const ch = this.ch, groups = (this.spb - 1) / 8;
    for (let c = 0; c < ch; c++) {
      let pred = src[at + c], idx = this.idx[c];
      out[o + c * 4] = pred & 0xff;
      out[o + c * 4 + 1] = (pred >> 8) & 0xff;
      out[o + c * 4 + 2] = idx;
      out[o + c * 4 + 3] = 0;
      for (let g = 0; g < groups; g++) {
        const go = o + 4 * ch + (g * ch + c) * 4;
        for (let k = 0; k < 8; k++) {
          const s = src[at + (1 + g * 8 + k) * ch + c], step = IMA_STEP[idx];
          let diff = s - pred, nib = 0;
          if (diff < 0) { nib = 8; diff = -diff; }
          let vp = step >> 3;                            // (the step the decoder adds: computed as it does)
          if (diff >= step) { nib |= 4; diff -= step; vp += step; }
          if (diff >= step >> 1) { nib |= 2; diff -= step >> 1; vp += step >> 1; }
          if (diff >= step >> 2) { nib |= 1; vp += step >> 2; }
          pred = Math.max(-32768, Math.min(32767, nib & 8 ? pred - vp : pred + vp));
          idx = Math.max(0, Math.min(88, idx + IMA_INDEX[nib & 7]));
          if (k & 1) out[go + (k >> 1)] |= nib << 4;
          else out[go + (k >> 1)] = nib;
        }
      }
      this.idx[c] = idx;
    }
  }
}

export class MicCapture {
  /** o: {send(Uint8Array pcm, maxBytes, frameBytes), onError(i18n key), onLive(on): the microphone taken or let go} */
  constructor(o) {
    Object.assign(this, o);
    this.run = 0;                                        // each start; an older one still starting gives up
    this.parts = [];
    this.have = 0;
    this.live = null;
  }

  /**
   * From the gateway (F_MIC): [1, u32 rate, u8 channels] records in that format, 16-bit PCM, (again, if it changed); then
   * [u8 1, u16 block bytes, u16 samples per block] when it is IMA ADPCM; [0] stops.
   */
  onMessage(d) {
    if (d[0] !== 1 || d.length < 6) { this.stop(); return; }
    const dv = new DataView(d.buffer, d.byteOffset, d.byteLength), ch = d[5] === 2 ? 2 : 1;
    const align = d.length >= 11 && d[6] === 1 ? dv.getUint16(7, true) : 0;
    // (a block the encoder could not fill as audio.js reads it: taken as none, and nothing recorded)
    const ima = align && align > 4 * ch && (align - 4 * ch) % (4 * ch) === 0 && align <= 8192 ? { align } : null;
    this.#start(dv.getUint32(1, true), ch, align && !ima ? false : ima);
  }

  async #start(rate, ch, ima) {
    this.stop();
    const run = this.run;
    if (!(rate >= 8000 && rate <= 48000) || ima === false) return;
    if (!navigator.mediaDevices?.getUserMedia || typeof AudioWorkletNode === 'undefined') {
      this.#fail(window.isSecureContext ? 'mic_unsupported' : 'mic_https');
      return;
    }
    let stream = null, ctx = null;
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true } });
      if (run !== this.run) throw new Error('stopped');
      ctx = new AudioContext({ latencyHint: 'interactive' });
      await ctx.audioWorklet.addModule(new URL('mic-worklet.js', import.meta.url));
      if (run !== this.run) throw new Error('stopped');
      const node = new AudioWorkletNode(ctx, 'mudesk-mic', { numberOfInputs: 1, numberOfOutputs: 1, processorOptions: { rate, channels: ch } });
      const frame = ch * 2, piece = Math.round((rate * SEND_MS) / 1000) * frame;
      const enc = ima ? new ImaEncoder(ch, ima.align) : null;
      node.port.onmessage = (e) => {
        if (run !== this.run) return;
        this.parts.push(new Uint8Array(e.data));
        this.have += e.data.byteLength;
        if (this.have < piece) return;
        const all = new Uint8Array(this.have);
        let at = 0;
        for (const p of this.parts) { all.set(p, at); at += p.length; }
        this.parts = [];
        this.have = 0;
        // at most a second waits to be sent: in whole blocks for IMA ADPCM (the PCM too, for a recording made in the page)
        if (!enc) { this.send(all, rate * frame, frame, all); return; }
        const blocks = enc.push(new Int16Array(all.buffer, all.byteOffset, all.byteLength >> 1));
        this.send(blocks, Math.ceil(rate / enc.spb) * ima.align, ima.align, all);
      };
      ctx.createMediaStreamSource(stream).connect(node);
      node.connect(ctx.destination);                     // (silent: kept running by the page's audio output)
      this.live = { stream, ctx };
      this.onLive?.(true);
      this.unlock();
    } catch (e) {
      stream?.getTracks().forEach((t) => t.stop());
      ctx?.close().catch(() => {});
      if (run === this.run) this.#fail(e?.name === 'NotAllowedError' ? 'mic_denied' : e?.name === 'NotFoundError' ? 'mic_none' : 'mic_failed');
    }
  }

  /** The browser may keep the audio paused until the page is touched or a key pressed (called then, as for the sound). */
  unlock() {
    if (this.live?.ctx.state === 'suspended') this.live.ctx.resume().catch(() => {});
  }

  /** Lets go of the microphone (the remote program stopped recording, or the session ended). */
  stop() {
    this.run++;
    this.parts = [];
    this.have = 0;
    if (!this.live) return;
    this.live.stream.getTracks().forEach((t) => t.stop());
    this.live.ctx.close().catch(() => {});
    this.live = null;
    this.onLive?.(false);
  }

  #fail(key) {
    if (this.said === key) return;                       // said once per session, not each time a program there records
    this.said = key;
    this.onError?.(key);
  }
}
