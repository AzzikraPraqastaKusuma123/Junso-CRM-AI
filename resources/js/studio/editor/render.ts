import type { Clip, ProjectData, Transition } from "./types";
import {
    clipAtTime,
    clipFilter,
    transitionFrom,
    transitionLength,
} from "./types";

let backdrop: HTMLCanvasElement | null = null;

/**
 * Latar blur ala aplikasi edit video: gambar yang sama memenuhi layar lalu diburamkan.
 * Gambar diperkecil dulu ke kanvas mungil lalu diperbesar, jadi tetap ringan saat ekspor panjang.
 */
function drawBackdrop(
    ctx: CanvasRenderingContext2D,
    src: NonNullable<Source>,
    W: number,
    H: number,
    alpha: number,
) {
    if (typeof document === "undefined") return;
    backdrop ??= document.createElement("canvas");
    const w = Math.max(8, Math.round(W / 24));
    const h = Math.max(8, Math.round(H / 24));
    if (backdrop.width !== w || backdrop.height !== h) {
        backdrop.width = w;
        backdrop.height = h;
    }
    const b = backdrop.getContext("2d");
    if (!b) return;
    const cover = Math.max(w / src.width, h / src.height);
    b.filter = "blur(1.5px)";
    b.clearRect(0, 0, w, h);
    b.drawImage(
        src.image,
        (w - src.width * cover) / 2,
        (h - src.height * cover) / 2,
        src.width * cover,
        src.height * cover,
    );
    ctx.save();
    ctx.globalAlpha = alpha;
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = "high";
    ctx.drawImage(backdrop, -W * 0.04, -H * 0.04, W * 1.08, H * 1.08);
    ctx.fillStyle = "rgba(0,0,0,0.28)";
    ctx.fillRect(0, 0, W, H);
    ctx.restore();
}

export type Source = {
    image: CanvasImageSource;
    width: number;
    height: number;
} | null;
export type Box = {
    clipId: string;
    x: number;
    y: number;
    w: number;
    h: number;
};

const ANIM_TIME = 0.4;

const easeOut = (p: number) => 1 - Math.pow(1 - p, 3);
const easeBack = (p: number) => {
    const c1 = 1.70158;
    const c3 = c1 + 1;
    return 1 + c3 * Math.pow(p - 1, 3) + c1 * Math.pow(p - 1, 2);
};

const easeInOut = (p: number) =>
    p < 0.5 ? 4 * p * p * p : 1 - Math.pow(-2 * p + 2, 3) / 2;

type Fx = { alpha: number; dx: number; dy: number; s: number };
const NO_FX: Fx = { alpha: 1, dx: 0, dy: 0, s: 1 };

/**
 * Efek untuk klip lama dan klip baru selama transisi. p berjalan dari 0 ke 1.
 * cover adalah warna penutup layar untuk transisi gelap sesaat dan kilat putih.
 */
function transitionFx(
    type: Transition,
    p: number,
    W: number,
    H: number,
): {
    from: Fx;
    to: Fx;
    cover?: { color: string; alpha: number };
    wipe?: number;
} {
    switch (type) {
        case "fade":
            return { from: NO_FX, to: { ...NO_FX, alpha: p } };
        case "dip-black":
        case "dip-white": {
            const color = type === "dip-black" ? "#000" : "#fff";
            return p < 0.5
                ? {
                      from: NO_FX,
                      to: { ...NO_FX, alpha: 0 },
                      cover: { color, alpha: p * 2 },
                  }
                : {
                      from: { ...NO_FX, alpha: 0 },
                      to: NO_FX,
                      cover: { color, alpha: 2 - p * 2 },
                  };
        }
        case "slide-left":
            return {
                from: { ...NO_FX, dx: -W * p },
                to: { ...NO_FX, dx: W * (1 - p) },
            };
        case "slide-up":
            return {
                from: { ...NO_FX, dy: -H * p },
                to: { ...NO_FX, dy: H * (1 - p) },
            };
        case "wipe":
            return { from: NO_FX, to: NO_FX, wipe: p };
        case "zoom":
            return {
                from: { ...NO_FX, s: 1 + 0.25 * p, alpha: 1 - p },
                to: { ...NO_FX, s: 1.25 - 0.25 * p, alpha: p },
            };
        default:
            return { from: { ...NO_FX, alpha: 0 }, to: NO_FX };
    }
}

export function isActive(c: Clip, t: number): boolean {
    return t >= c.start && t < c.start + c.duration;
}

/** Hitung efek animasi masuk dan keluar pada waktu t. */
function animState(c: Clip, t: number, W: number, H: number) {
    let alpha = 1;
    let dx = 0;
    let dy = 0;
    let s = 1;
    const local = t - c.start;
    const remain = c.start + c.duration - t;
    const span = Math.min(ANIM_TIME, c.duration / 2);

    const apply = (anim: Clip["animIn"], p: number) => {
        // p: 0 berarti belum tampil, 1 berarti tampil penuh.
        switch (anim) {
            case "fade":
                alpha *= easeOut(p);
                break;
            case "pop":
                s *= Math.max(0.01, easeBack(p));
                alpha *= Math.min(1, p * 3);
                break;
            case "slide-up":
                dy += (1 - easeOut(p)) * H * 0.18;
                alpha *= easeOut(p);
                break;
            case "slide-left":
                dx += (1 - easeOut(p)) * W * 0.35;
                alpha *= easeOut(p);
                break;
            case "zoom":
                s *= 0.85 + 0.15 * easeOut(p);
                alpha *= easeOut(p);
                break;
            default:
                break;
        }
    };

    if (span > 0 && local < span) apply(c.animIn, local / span);
    if (span > 0 && remain < span) apply(c.animOut, remain / span);
    return { alpha, dx, dy, s };
}

/**
 * Gerakan selama klip tampil. Dihitung dari waktu, jadi pratinjau dan ekspor selalu sama
 * dan tetap mulus walau klip dipotong atau digeser.
 */
function motionState(c: Clip, t: number, W: number, H: number) {
    const local = Math.max(0, t - c.start);
    const p = c.duration > 0 ? Math.min(1, local / c.duration) : 0;
    const m = { dx: 0, dy: 0, s: 1, r: 0 };
    switch (c.motion) {
        case "zoom-in":
            m.s = 1 + 0.12 * p;
            break;
        case "zoom-out":
            m.s = 1.12 - 0.12 * p;
            break;
        case "pan-left":
            m.s = 1.12;
            m.dx = W * 0.05 * (1 - 2 * p);
            break;
        case "pan-right":
            m.s = 1.12;
            m.dx = -W * 0.05 * (1 - 2 * p);
            break;
        case "float":
            m.dy = Math.sin(local * Math.PI * 0.8) * H * 0.012;
            m.r = Math.sin(local * Math.PI * 0.5) * 1.2;
            break;
        case "pulse":
            m.s = 1 + 0.05 * Math.abs(Math.sin(local * Math.PI * 1.4));
            break;
        case "shake": {
            const k = Math.max(0, 1 - local / 0.8);
            m.dx = Math.sin(local * 45) * W * 0.012 * k;
            m.r = Math.sin(local * 38) * 2.5 * k;
            break;
        }
        default:
            break;
    }
    return m;
}

/** Latar gradasi yang pelan berputar dengan dua cahaya lembut yang bergerak. */
function drawShape(
    ctx: CanvasRenderingContext2D,
    c: Clip,
    t: number,
    W: number,
    H: number,
) {
    const ang = t * 0.35;
    const r = Math.hypot(W, H) / 2;
    const g = ctx.createLinearGradient(
        -Math.cos(ang) * r,
        -Math.sin(ang) * r,
        Math.cos(ang) * r,
        Math.sin(ang) * r,
    );
    g.addColorStop(0, c.color ?? "#1f2a44");
    g.addColorStop(1, c.color2 ?? "#0b1020");
    ctx.fillStyle = g;
    ctx.fillRect(-W / 2, -H / 2, W, H);
    for (let k = 0; k < 2; k++) {
        const bx = Math.sin(t * 0.5 + k * 2.1) * W * 0.3;
        const by = Math.cos(t * 0.4 + k * 1.7) * H * 0.3;
        const rad = W * (0.45 + 0.1 * k);
        const rg = ctx.createRadialGradient(bx, by, 0, bx, by, rad);
        rg.addColorStop(0, "rgba(255,255,255,0.16)");
        rg.addColorStop(1, "rgba(255,255,255,0)");
        ctx.fillStyle = rg;
        ctx.fillRect(-W / 2, -H / 2, W, H);
    }
}

function wrapLines(
    ctx: CanvasRenderingContext2D,
    text: string,
    maxWidth: number,
): string[] {
    const lines: string[] = [];
    for (const para of text.split("\n")) {
        const words = para.split(/\s+/).filter(Boolean);
        if (words.length === 0) {
            lines.push("");
            continue;
        }
        let line = words[0];
        for (const w of words.slice(1)) {
            const test = `${line} ${w}`;
            if (ctx.measureText(test).width > maxWidth) {
                lines.push(line);
                line = w;
            } else {
                line = test;
            }
        }
        lines.push(line);
    }
    return lines;
}

function drawText(
    ctx: CanvasRenderingContext2D,
    c: Clip,
    W: number,
    local: number,
): { w: number; h: number } {
    const size = ((c.fontSize ?? 72) * W) / 1080;
    ctx.font = `${c.bold === false ? 600 : 800} ${size}px Inter, "Arial Black", sans-serif`;
    ctx.textAlign = "center";
    ctx.textBaseline = "middle";
    const lines = wrapLines(ctx, c.text ?? "", W * 0.86);
    const lineH = size * 1.18;
    const widths = lines.map((l) => ctx.measureText(l).width);
    const boxW = Math.max(...widths, size) + size * 0.6;
    const boxH = lines.length * lineH + size * 0.4;
    const top = -((lines.length - 1) * lineH) / 2;

    const words = lines.map((l) => l.split(" ").filter(Boolean));
    const total = words.reduce((n, w) => n + w.length, 0);
    const per = Math.min(
        0.32,
        Math.max(0.08, (c.duration * 0.7) / Math.max(1, total)),
    );
    const space = ctx.measureText(" ").width;

    if (c.textStyle === "box") {
        let left = -boxW / 2;
        let right = boxW / 2;
        let bottom = boxH / 2;
        let show = true;
        if (c.reveal === "word") {
            // Kotak ikut memanjang mengikuti kata yang sudah muncul.
            let idx = 0;
            let last = -1;
            left = Infinity;
            right = -Infinity;
            words.forEach((line, i) => {
                let x = -widths[i] / 2;
                for (const w of line) {
                    const ww = ctx.measureText(w).width;
                    if (local >= idx * per) {
                        left = Math.min(left, -widths[i] / 2);
                        right = Math.max(right, x + ww);
                        last = i;
                    }
                    x += ww + space;
                    idx++;
                }
            });
            show = last >= 0;
            left -= size * 0.3;
            right += size * 0.3;
            bottom = top + last * lineH + lineH / 2 + size * 0.2;
        }
        if (show) {
            ctx.fillStyle = c.boxColor ?? "rgba(0,0,0,0.72)";
            ctx.beginPath();
            ctx.roundRect(
                left,
                -boxH / 2,
                right - left,
                bottom + boxH / 2,
                size * 0.25,
            );
            ctx.fill();
        }
    }
    const paint = (s: string, x: number, y: number, color: string) => {
        if (c.textStyle === "outline") {
            ctx.lineJoin = "round";
            ctx.lineWidth = size * 0.16;
            ctx.strokeStyle = "#000";
            ctx.strokeText(s, x, y);
        }
        ctx.fillStyle = color;
        ctx.fillText(s, x, y);
    };
    const color = c.color ?? "#ffffff";

    if (c.reveal !== "word") {
        lines.forEach((l, i) => paint(l, 0, top + i * lineH, color));
        return { w: boxW, h: boxH };
    }

    // Kata demi kata: tiap kata muncul memantul, kata terbaru memakai warna kedua.
    let idx = 0;
    words.forEach((line, i) => {
        const y = top + i * lineH;
        let x = -widths[i] / 2;
        for (const w of line) {
            const ww = ctx.measureText(w).width;
            const shown = local - idx * per;
            if (shown >= 0) {
                const k = Math.max(0.01, easeBack(Math.min(1, shown / 0.18)));
                ctx.save();
                ctx.translate(x + ww / 2, y);
                ctx.scale(k, k);
                paint(w, 0, 0, shown < per && c.color2 ? c.color2 : color);
                ctx.restore();
            }
            x += ww + space;
            idx++;
        }
    });
    return { w: boxW, h: boxH };
}

/** Gambar satu klip dengan posisi, animasi, dan efek tambahan dari transisi. */
function drawClip(
    ctx: CanvasRenderingContext2D,
    c: Clip,
    t: number,
    W: number,
    H: number,
    getSource: (clip: Clip) => Source,
    fx: Fx,
    withAnim: boolean,
    boxes: Box[] | null,
    measureOnly = false,
) {
    c = clipAtTime(c, t);
    const a = withAnim ? animState(c, t, W, H) : NO_FX;
    const m = motionState(c, t, W, H);
    const alpha = c.opacity * a.alpha * fx.alpha;
    if (alpha <= 0.001 && !boxes) return;
    const cx = c.x * W + a.dx + fx.dx + m.dx;
    const cy = c.y * H + a.dy + fx.dy + m.dy;
    const scale = c.scale * a.s * fx.s * m.s;
    if (c.bgBlur && c.kind !== "text" && c.kind !== "shape" && !measureOnly) {
        const src = getSource(c);
        if (src && src.width > 0 && src.height > 0)
            drawBackdrop(ctx, src, W, H, Math.max(0, Math.min(1, alpha)));
    }
    ctx.save();
    ctx.globalAlpha = measureOnly ? 0 : Math.max(0, Math.min(1, alpha));
    ctx.translate(cx, cy);
    ctx.rotate(((c.rotation + m.r) * Math.PI) / 180);
    ctx.scale(scale, scale);

    if (c.kind === "shape") {
        if (!measureOnly) drawShape(ctx, c, t, W, H);
        boxes?.push({
            clipId: c.id,
            x: cx - (W * scale) / 2,
            y: cy - (H * scale) / 2,
            w: W * scale,
            h: H * scale,
        });
    } else if (c.kind === "text") {
        const size = drawText(ctx, c, W, Math.max(0, t - c.start));
        boxes?.push({
            clipId: c.id,
            x: cx - (size.w * scale) / 2,
            y: cy - (size.h * scale) / 2,
            w: size.w * scale,
            h: size.h * scale,
        });
    } else {
        const src = getSource(c);
        if (src && src.width > 0 && src.height > 0) {
            const fit =
                c.fit === "contain"
                    ? Math.min(W / src.width, H / src.height)
                    : Math.max(W / src.width, H / src.height);
            const w = src.width * fit;
            const h = src.height * fit;
            const filter = clipFilter(c);
            if (filter !== "none") ctx.filter = filter;
            if (c.card) {
                // Bingkai kartu: sudut bulat dengan bayangan lembut, supaya foto produk menyatu dengan latar.
                const r = Math.min(w, h) * 0.06;
                ctx.save();
                ctx.shadowColor = "rgba(0,0,0,0.35)";
                ctx.shadowBlur = W * 0.04;
                ctx.shadowOffsetY = W * 0.015;
                ctx.fillStyle = "#ffffff";
                ctx.beginPath();
                ctx.roundRect(-w / 2, -h / 2, w, h, r);
                ctx.fill();
                ctx.restore();
                ctx.save();
                ctx.beginPath();
                ctx.roundRect(-w / 2, -h / 2, w, h, r);
                ctx.clip();
                ctx.drawImage(src.image, -w / 2, -h / 2, w, h);
                ctx.restore();
            } else {
                ctx.drawImage(src.image, -w / 2, -h / 2, w, h);
            }
            ctx.filter = "none";
            boxes?.push({
                clipId: c.id,
                x: cx - (w * scale) / 2,
                y: cy - (h * scale) / 2,
                w: w * scale,
                h: h * scale,
            });
        }
    }
    ctx.restore();
}

/**
 * Menggambar satu frame proyek pada waktu t. Fungsi yang sama dipakai pratinjau dan ekspor,
 * jadi hasil MP4 selalu sama dengan yang terlihat di layar, termasuk transisi.
 */
export function drawFrame(
    ctx: CanvasRenderingContext2D,
    W: number,
    H: number,
    data: ProjectData,
    t: number,
    getSource: (clip: Clip) => Source,
): Box[] {
    const boxes: Box[] = [];
    ctx.save();
    ctx.fillStyle = "#000";
    ctx.fillRect(0, 0, W, H);

    const visual = data.tracks.filter(
        (tr) => tr.kind === "visual" && !tr.hidden,
    );
    for (const track of [...visual].reverse()) {
        const clips = data.clips
            .filter((c) => c.trackId === track.id && isActive(c, t))
            .sort((a, b) => a.start - b.start);
        for (const c of clips) {
            const from = transitionFrom(data, c);
            const len = transitionLength(c);
            if (!from || t >= c.start + len) {
                drawClip(ctx, c, t, W, H, getSource, NO_FX, true, boxes);
                continue;
            }
            const p = easeInOut(Math.max(0, (t - c.start) / len));
            const fx = transitionFx(c.transition ?? "none", p, W, H);
            drawClip(ctx, from, t, W, H, getSource, fx.from, false, null);
            if (fx.wipe !== undefined) {
                ctx.save();
                ctx.beginPath();
                ctx.rect(0, 0, W * fx.wipe, H);
                ctx.clip();
                drawClip(ctx, c, t, W, H, getSource, fx.to, true, null);
                ctx.restore();
                boxes.push(...clipBox(ctx, c, t, W, H, getSource));
            } else {
                drawClip(ctx, c, t, W, H, getSource, fx.to, true, boxes);
            }
            if (fx.cover && fx.cover.alpha > 0) {
                ctx.save();
                ctx.globalAlpha = Math.min(1, fx.cover.alpha);
                ctx.fillStyle = fx.cover.color;
                ctx.fillRect(0, 0, W, H);
                ctx.restore();
            }
        }
    }
    ctx.restore();
    return boxes;
}

/** Kotak pilihan klip tanpa menggambar ulang klipnya. */
function clipBox(
    ctx: CanvasRenderingContext2D,
    c: Clip,
    t: number,
    W: number,
    H: number,
    getSource: (clip: Clip) => Source,
): Box[] {
    const out: Box[] = [];
    drawClip(ctx, c, t, W, H, getSource, NO_FX, true, out, true);
    return out;
}
