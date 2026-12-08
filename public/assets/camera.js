// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// This computer's camera for the remote computer (with the microphone: one connection option, off by default): on only while
// a program there uses it, as the gateway says, at the size and rate the server chose; its pictures in H.264 when the
// browser encodes it (WebCodecs: about a tenth of the bytes), else each a JPEG (Motion JPEG).
// The page's own video and canvas: the same in Chrome, Edge and Firefox. Paced by a worker's timer (tick-worker.js): a hidden
// page's timers run once a second at most.
'use strict';

const QUALITY = 0.75;                                    // JPEG quality: 640 x 480 in about 30-50 KB
const H264 = 1;
const KEY_EVERY_S = 2;                                   // H.264: a key picture at least this often (a program that starts reading later)
// H.264, Constrained Baseline level 3.1 (up to 1280 x 720 at 30), Annex B (start codes, its parameter sets in each key picture)
const avcConfig = (w, h, fps) => ({ codec: 'avc1.42E01F', width: w, height: h, framerate: fps, bitrate: Math.round(Math.min(2.5e6, w * h * fps * 0.08)),
  latencyMode: 'realtime', avc: { format: 'annexb' } });

export class CamCapture {
  /**
   * o: {send(Uint8Array picture, start's number, key), fail(start's number), onError(i18n key), onLive(on): the camera taken
   * or let go}; key: undefined for a JPEG, true or false for an H.264 picture
   */
  constructor(o) {
    Object.assign(this, o);
    this.run = 0;                                        // each start; an older one still starting gives up
    this.live = null;
  }

  /** Whether this browser encodes the camera's pictures in H.264 (the largest size offered: the others are smaller). */
  static async h264() {
    try {
      return typeof VideoEncoder === 'function' && typeof VideoFrame === 'function'
        && !!(await VideoEncoder.isConfigSupported(avcConfig(1280, 720, 30))).supported;
    } catch {
      return false;
    }
  }

  /** The gateway dropped pictures (the network behind): the next one a key picture, which needs none before it. */
  keyFrame() {
    if (this.live) this.live.key = true;
  }

  /** Whether this computer has a camera (its kind is known before any permission is asked). */
  static async present() {
    try {
      return ((await navigator.mediaDevices?.enumerateDevices?.()) ?? []).some((d) => d.kind === 'videoinput');
    } catch {
      return false;
    }
  }

  /**
   * From the gateway (F_CAM): [1, u16 width, u16 height, u8 pictures a second, u8 its number, u8 format (1 H.264, 2 Motion
   * JPEG, none: JPEG)] starts, [2, u8 its number] asks for a key picture (H.264), [0] stops. Each picture says the start it
   * belongs to: one of a start before (another size) is left out there.
   */
  onMessage(d) {
    if (d[0] === 1 && d.length >= 7) {
      const v = new DataView(d.buffer, d.byteOffset, 7);
      this.#start(v.getUint16(1, true), v.getUint16(3, true), d[5], d[6], d.length >= 8 ? d[7] : 2);
    } else if (d[0] === 2) {
      if (this.live && d[1] === this.live.no) this.keyFrame();
    } else this.stop();
  }

  async #start(w, h, fps, no, format) {
    this.stop();
    const run = this.run;
    if (!(w >= 16 && w <= 4096 && h >= 16 && h <= 4096)) return;
    fps = Math.max(1, Math.min(30, fps || 15));
    if (!navigator.mediaDevices?.getUserMedia) {
      this.#fail(no, window.isSecureContext ? 'cam_unsupported' : 'cam_https');
      return;
    }
    let stream = null, enc = null;
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: false, video: { width: { ideal: w }, height: { ideal: h }, frameRate: { ideal: fps } } });
      if (run !== this.run) throw new Error('stopped');
      const video = document.createElement('video');
      Object.assign(video, { muted: true, playsInline: true, srcObject: stream });
      await video.play();
      if (run !== this.run) throw new Error('stopped');
      const canvas = document.createElement('canvas');
      Object.assign(canvas, { width: w, height: h });
      const ctx = canvas.getContext('2d');
      // H.264: one encoder for the stream, its pictures sent as they come out (in order), a key picture every KEY_EVERY_S
      // and when the gateway asks; an encoder that fails ends the camera as one that could not open
      if (format === H264) {
        if (!(await CamCapture.h264())) throw new Error('no H.264 encoder');
        if (run !== this.run) throw new Error('stopped');
        enc = new VideoEncoder({
          output: (chunk) => {
            if (run !== this.run) return;
            const a = new Uint8Array(chunk.byteLength);
            chunk.copyTo(a);
            this.send(a, no, chunk.type === 'key');
          },
          error: () => { if (run === this.run) { this.stop(); this.#fail(no, 'cam_failed'); } },
        });
        enc.configure(avcConfig(w, h, fps));
      }
      let busy = false, n = 0;
      const tick = () => {
        if (busy || run !== this.run || video.readyState < 2 || !video.videoWidth) return;
        // the camera's picture filling the size chosen, its middle cut to those proportions, as a camera of that size
        const vw = video.videoWidth, vh = video.videoHeight, s = Math.max(w / vw, h / vh), sw = w / s, sh = h / s;
        if (enc) {
          if (enc.state !== 'configured' || enc.encodeQueueSize > 2) return;   // (a slow computer sends fewer)
          ctx.drawImage(video, (vw - sw) / 2, (vh - sh) / 2, sw, sh, 0, 0, w, h);
          const key = live.key || n % (fps * KEY_EVERY_S) === 0;
          live.key = false;
          const frame = new VideoFrame(canvas, { timestamp: Math.round((n++ * 1e6) / fps) });
          try { enc.encode(frame, { keyFrame: key }); } finally { frame.close(); }
          return;
        }
        busy = true;                                     // (one picture made at a time: a slow computer sends fewer)
        ctx.drawImage(video, (vw - sw) / 2, (vh - sh) / 2, sw, sh, 0, 0, w, h);
        canvas.toBlob((b) => {
          if (!b || run !== this.run) { busy = false; return; }
          b.arrayBuffer().then((a) => { busy = false; if (run === this.run) this.send(new Uint8Array(a), no); }, () => { busy = false; });
        }, 'image/jpeg', QUALITY);
      };
      const live = this.live = { stream, video, timer: 0, worker: null, enc, no, key: false };
      this.onLive?.(true);
      const own = () => { live.worker?.terminate(); live.worker = null; live.timer = setInterval(tick, 1000 / fps); };
      try {
        live.worker = new Worker(new URL('./tick-worker.js', import.meta.url));
        live.worker.onmessage = tick;
        live.worker.onerror = own;                       // (no worker: the page's own timer)
        live.worker.postMessage(1000 / fps);
      } catch {
        own();
      }
    } catch (e) {
      stream?.getTracks().forEach((t) => t.stop());
      try { enc?.close(); } catch { /* (closed) */ }
      if (run === this.run) this.#fail(no, e?.name === 'NotAllowedError' ? 'cam_denied' : e?.name === 'NotFoundError' ? 'cam_none'
        : e?.name === 'NotReadableError' ? 'cam_busy' : 'cam_failed');
    }
  }

  /** Lets go of the camera (the remote program stopped using it, or the session ended). */
  stop() {
    this.run++;
    if (!this.live) return;
    clearInterval(this.live.timer);
    this.live.worker?.terminate();
    try { if (this.live.enc && this.live.enc.state !== 'closed') this.live.enc.close(); } catch { /* (closed) */ }
    this.live.stream.getTracks().forEach((t) => t.stop());
    this.live.video.srcObject = null;
    this.live = null;
    this.onLive?.(false);
  }

  #fail(no, key) {
    this.fail(no);                                       // the program there is told (no picture will come), not left waiting
    this.onError(key);
  }
}
