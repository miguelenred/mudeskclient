// MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
// Graphics pipeline, main thread: surfaces, the surface cache and their composition onto the desktop canvas.
'use strict';

import { cssColor, grow, newCanvas, noBox } from './gfx.js';

/** True when every pixel is opaque: the block can be written without blending. */
const opaque = (px) => { for (let i = 0; i < px.length; i++) if (px[i] < 0xff000000) return false; return true; };

export class GfxSurfaces {
  /**
   * out(): {ctx, canvas} of the desktop; dirty(x, y, w, h) after each change; reset(w, h); ack(frameId, decoded); log(error);
   * note(info); refresh(layout): a full picture asked of the server (see GfxPipeline#refresh), optional; lost(): an H.264
   * decoder failed, optional; blind(on): whether something is missing that no decoder will give (see GfxPipeline#unstall),
   * optional; mark(): everything the worker sent before is drawn, optional. RemoteApp (its windows on surfaces of their own): place(window) its desktop point
   * [x, y] (null: not known, or not shown), zorder() its windows, the topmost first.
   */
  constructor({ out, dirty, reset, ack, log, note, refresh, lost, blind, mark, place, zorder }) {
    Object.assign(this, { out, dirty, reset, ack, log, note, refresh, lost, blind, mark, place, zorder });
    this.surfaces = new Map();
    this.cache = new Map();
    this.glyphs = new Map();                            // ClearCodec glyph cache: index -> canvas
    this.decoded = 0;
    this.gen = 0;                                       // the batch being drawn (see #show)
  }

  /** A scratch canvas of at least w x h, cleared there (to copy an area of a surface onto itself). */
  #scratch(w, h) {
    const t = this.tmp;
    if (t && t.c.width >= w && t.c.height >= h) { t.ctx.clearRect(0, 0, w, h); return t; }
    const c = newCanvas(Math.max(w, t?.c.width || 0), Math.max(h, t?.c.height || 0));
    return (this.tmp = { c, ctx: c.getContext('2d') });
  }

  /** Copies a rectangle of a surface to the desktop if the surface is mapped (in a batch: once all its operations are drawn). */
  #show(s, x, y, w, h) {
    if (s.win !== undefined) { this.winsDirty = true; return; }   // (a RemoteApp window's: put together at the frame's end)
    if (!s.mapped || w <= 0 || h <= 0) return;
    if (this.batch) {
      // a surface's copies in one batch: past its own area, or 1,024 of them, one of all of it instead, once. Before, as
      // many as came: 65,535 rectangles of one fill (213 bytes from a server) made as many copies of the whole surface
      if (s.qg !== this.gen) { s.qg = this.gen; s.qa = 0; s.qn = 0; }
      if (s.qa < 0) return;                             // (all of it owed already)
      if ((s.qa += w * h) > s.w * s.h || ++s.qn > 1024) { s.qa = -1; x = 0; y = 0; w = s.w; h = s.h; }
      this.batch.push(s, x, y, w, h);
      return;
    }
    const { ctx } = this.out();
    ctx.drawImage(s.c, x, y, w, h, s.ox + x, s.oy + y, w, h);
    this.dirty(s.ox + x, s.oy + y, w, h);
  }

  /**
   * The copies a batch put off, in their order (each takes the surface as the batch left it: the later ones cover the same).
   * One that throws stops none of the others (before, it lost the rest of the message: its other surfaces, its video
   * frames left open, its end of frame never acknowledged).
   */
  #commit() {
    const b = this.batch;
    this.batch = null;
    if (!b) return;
    for (let i = 0; i < b.length; i += 5) {
      try { this.#show(b[i], b[i + 1], b[i + 2], b[i + 3], b[i + 4]); } catch (e) { reportError(e); }
    }
  }

  /**
   * The operations of one message of the worker (a graphics channel message: one frame, often hundreds of operations),
   * drawn in one task, their copies to the desktop made after all of them: a surface drawn on after it was copied in the
   * same task is copied whole first (1920 x 1080: 7.6 ms an operation, measured), so copying as each one is drawn is never
   * done here. Operations that move, map or drop surfaces make the copies owed first. RemoteApp's windows are put together
   * once, after all of them (before, at each end of frame: as many in one message as a server wanted), and of several changes
   * of size in a row only the last is made.
   */
  applyAll(ops) {
    this.batch = [];
    this.gen++;
    this.ended = false;
    try {
      for (const [i, o] of ops.entries()) {
        if (o.op === 'reset' && ops[i + 1]?.op === 'reset') continue;
        try {
          if (this.batch.length && (o.op === 'map' || o.op === 'delete' || o.op === 'reset' || o.op === 'create')) { this.#commit(); this.batch = []; this.gen++; }
          this.apply(o);
        } catch (e) {                                    // (one that throws stops none of the others, as a message of its own did)
          reportError(e);
        }
      }
    } finally {
      this.#commit();
      if (this.ended && this.winsDirty) this.windows();
    }
  }

  /**
   * An op of several areas draws them all on the surface first and copies them to the desktop after: a canvas written after
   * it was copied elsewhere in the same task is copied whole first (a fill of four rectangles on 1920 x 1080 took 18 ms,
   * 0.2 ms this way). Before drawing x, y, w, h: the areas still to be copied (later) go now if it is drawn over them (each
   * copy takes the pixels it took before), or once there are many.
   */
  #before(s, later, x, y, w, h) {
    if (later.length < 64 && !later.some(([lx, ly, lw, lh]) => x < lx + lw && lx < x + w && y < ly + lh && ly < y + h)) return;
    this.#copy(s, later);
  }

  /** The areas of surface s still to be copied (later), to the desktop now. */
  #copy(s, later) {
    for (const [x, y, w, h] of later) this.#show(s, x, y, w, h);
    later.length = 0;
  }

  /**
   * RemoteApp's windows on surfaces of their own (HiDef RemoteApp): the desktop put together again from them, each where its
   * window is, from the bottom one up (zorder: the topmost first; one not in it on top), at the size it is mapped to (scaled
   * to its target size). The page shows the desktop only where the windows are (Rail), so what a window left behind is
   * never seen; it is cleared all the same, under the ones drawn again. Called at each frame's end that changed one, and
   * when a window moves, changes size or order.
   */
  windows() {
    this.winsDirty = false;
    const wins = [...this.surfaces.values()].filter((s) => s.win !== undefined);
    if (!wins.length) return;
    const { ctx } = this.out(), z = this.zorder?.() || [];
    const rank = (s) => z.indexOf(s.win);
    wins.sort((a, b) => rank(b) - rank(a));
    const c = ctx.canvas;
    ctx.clearRect(0, 0, c.width, c.height);
    for (const s of wins) {
      const p = this.place?.(s.win);
      if (p && s.mw > 0 && s.mh > 0) ctx.drawImage(s.c, 0, 0, s.mw, s.mh, p[0], p[1], s.tw || s.mw, s.th || s.mh);
    }
    this.dirty(0, 0, c.width, c.height);
  }

  apply(o) {
    const s = this.surfaces.get(o.id);
    switch (o.op) {
      case 'create': {
        const c = newCanvas(o.w, o.h);
        this.surfaces.set(o.id, { c, ctx: c.getContext('2d'), w: o.w, h: o.h, mapped: false, ox: 0, oy: 0, qg: 0, qa: 0, qn: 0 });
        break;
      }
      case 'delete': this.surfaces.delete(o.id); break;
      case 'map': if (s) { delete s.win; Object.assign(s, { mapped: true, ox: o.x, oy: o.y }); this.#show(s, 0, 0, s.w, s.h); } break;
      case 'mapWindow':                                  // a RemoteApp window's surface: drawn where the window is (see windows)
        if (s) { Object.assign(s, { mapped: false, win: o.win, mw: Math.min(o.w, s.w), mh: Math.min(o.h, s.h), tw: o.tw, th: o.th }); this.winsDirty = true; }
        break;
      case 'reset': this.reset(o.w, o.h); for (const t of this.surfaces.values()) t.mapped = false; break;
      case 'px': {
        if (!s || !o.w || !o.h) break;                   // an empty rectangle draws nothing (ImageData of 0 threw)
        const img = new ImageData(new Uint8ClampedArray(o.px.buffer), o.w, o.h);
        if (o.parts) {
          // progressive: only the areas its tiles wrote, all opaque, put as they are (blended through a new canvas for
          // each update, the page's thread spent 7 s on an animation that now takes it 2.5 s)
          for (let i = 0; i < o.parts.length; i += 4) s.ctx.putImageData(img, o.x, o.y, o.parts[i], o.parts[i + 1], o.parts[i + 2], o.parts[i + 3]);
        } else if (o.blend && !opaque(o.px)) {           // transparent pixels keep the surface content
          const t = newCanvas(o.w, o.h);                 // a new small canvas: reusing one was 20 times slower (Chrome)
          t.getContext('2d').putImageData(img, 0, 0);
          s.ctx.drawImage(t, o.x, o.y);
        } else s.ctx.putImageData(img, o.x, o.y);        // opaque: 2.6 times faster than blending
        if (o.glyph >= 0) {
          const g = newCanvas(o.w, o.h);
          g.getContext('2d').drawImage(s.c, o.x, o.y, o.w, o.h, 0, 0, o.w, o.h);
          this.glyphs.set(o.glyph, g);
        }
        this.#show(s, o.x, o.y, o.w, o.h);
        break;
      }
      case 'glyph': {
        const g = this.glyphs.get(o.idx);
        if (s && g) { s.ctx.drawImage(g, 0, 0, o.w, o.h, o.x, o.y, o.w, o.h); this.#show(s, o.x, o.y, o.w, o.h); }
        break;
      }
      case 'video':
        if (o.frame) {
          try {
            if (s) {
              const areas = [], all = noBox();
              for (const a of o.rects) {
                const w = Math.min(a.r, s.w) - a.l, h = Math.min(a.b, s.h) - a.t;
                if (w > 0 && h > 0) {
                  areas.push([a.l, a.t, w, h]);
                  grow(all, a.l, a.t, a.l + w, a.t + h);
                }
              }
              const [l, t, r, b] = all;
              // the frame drawn once, through all its areas: each drawing of a frame converts the whole of it (7 ms for
              // 1920 x 1080 without a graphics card; four areas took 51 ms, 5 ms this way), and overlapping areas have the
              // same pixels
              if (areas.length > 1) {
                s.ctx.save();
                s.ctx.beginPath();
                for (const [x, y, w, h] of areas) s.ctx.rect(x, y, w, h);
                s.ctx.clip();
              }
              try {
                if (areas.length) s.ctx.drawImage(o.frame, l, t, r - l, b - t, l, t, r - l, b - t);
              } finally {
                if (areas.length > 1) s.ctx.restore();   // (a frame that cannot be drawn: the surface not left clipped)
              }
              this.#copy(s, areas);
            }
          } finally {
            o.frame.close();                             // (also then: a frame left open holds the decoder's memory)
          }
        }
        break;
      case 'fill':
        if (s) {
          s.ctx.fillStyle = cssColor(o.color);
          const later = [];
          for (const r of o.rects) {                     // (a negative size fills to the left or above)
            const w = r.r - r.l, h = r.b - r.t;
            this.#before(s, later, Math.min(r.l, r.r), Math.min(r.t, r.b), Math.abs(w), Math.abs(h));
            s.ctx.fillRect(r.l, r.t, w, h);
            if (w > 0 && h > 0) later.push([r.l, r.t, w, h]);
          }
          this.#copy(s, later);
        }
        break;
      case 's2s': {
        const src = this.surfaces.get(o.src), dst = this.surfaces.get(o.dst);
        if (!src || !dst) break;
        // (within the source surface: the scratch canvas below, kept, is never larger; one of 65535 x 65535 was kept for good)
        const w = Math.min(o.rect.r, src.w) - o.rect.l, h = Math.min(o.rect.b, src.h) - o.rect.t;
        if (w <= 0 || h <= 0) break;
        const later = [];
        for (const [x, y] of o.pts) {
          this.#before(dst, later, x, y, w, h);
          if (src === dst) {                             // through a scratch canvas: a canvas drawn onto itself is copied whole first
            const t = this.#scratch(w, h);
            t.ctx.drawImage(src.c, o.rect.l, o.rect.t, w, h, 0, 0, w, h);
            dst.ctx.drawImage(t.c, 0, 0, w, h, x, y, w, h);
          } else dst.ctx.drawImage(src.c, o.rect.l, o.rect.t, w, h, x, y, w, h);
          later.push([x, y, w, h]);
        }
        this.#copy(dst, later);
        break;
      }
      case 's2c':
        if (s) {
          const w = o.rect.r - o.rect.l, h = o.rect.b - o.rect.t, c = newCanvas(w, h);
          c.getContext('2d').drawImage(s.c, o.rect.l, o.rect.t, w, h, 0, 0, w, h);
          this.cache.set(o.slot, c);
        }
        break;
      case 'c2s': {
        const c = this.cache.get(o.slot);
        if (!c || !s) break;
        const later = [];
        for (const [x, y] of o.pts) {
          this.#before(s, later, x, y, c.width, c.height);
          s.ctx.drawImage(c, x, y);
          later.push([x, y, c.width, c.height]);
        }
        this.#copy(s, later);
        break;
      }
      case 'evict': this.cache.delete(o.slot); break;
      case 'alpha':
        if (s && o.w && o.h) {
          const img = s.ctx.getImageData(o.x, o.y, o.w, o.h);
          for (let i = 0; i < o.a.length; i++) img.data[i * 4 + 3] = o.a[i];
          s.ctx.putImageData(img, o.x, o.y);
          this.#show(s, o.x, o.y, o.w, o.h);
        }
        break;
      case 'end':
        if (this.batch) this.ended = true; else if (this.winsDirty) this.windows();
        this.ack(o.frame, this.decoded += o.n ?? 1);      // (n: that many in one, see GfxPipeline.onData)
        break;
      case 'mark': this.mark?.(o.at); break;
      case 'log': this.log(o.msg); break;
      case 'note': this.note(o.msg); break;
      case 'refresh': this.refresh?.(o.layout); break;
      case 'lost': this.lost?.(); break;
      case 'blind': this.blind?.(o.on); break;
    }
  }
}
