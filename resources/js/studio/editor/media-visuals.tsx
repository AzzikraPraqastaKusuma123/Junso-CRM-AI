import { ALL_FORMATS, BlobSource, CanvasSink, Input } from "mediabunny";
import { memo, useEffect, useRef } from "react";
import { loudness, STEP } from "./audio-analysis";
import type { Asset } from "./types";

/** Gambar kecil dan gelombang suara untuk panel media dan timeline. Dibuat di browser, tidak ikut disimpan. */
export type Visual = {
    thumbs?: { t: number; url: string }[];
    aspect?: number;
    wave?: Float32Array;
};

const THUMB_H = 96;

export async function makeVisual(asset: Asset, file: File): Promise<Visual> {
    if (asset.kind === "image") {
        const bmp = await createImageBitmap(file);
        const canvas = document.createElement("canvas");
        const scale = Math.min(1, (THUMB_H * 2) / bmp.height);
        canvas.width = Math.max(1, Math.round(bmp.width * scale));
        canvas.height = Math.max(1, Math.round(bmp.height * scale));
        canvas
            .getContext("2d")
            ?.drawImage(bmp, 0, 0, canvas.width, canvas.height);
        bmp.close();
        // WebP supaya latar transparan foto produk tidak berubah hitam.
        return {
            thumbs: [{ t: 0, url: canvas.toDataURL("image/webp", 0.8) }],
            aspect: canvas.width / canvas.height,
        };
    }
    if (asset.kind === "audio") {
        const wave = await loudness(file, 0, Math.max(0.1, asset.duration));
        return wave ? { wave } : {};
    }
    const input = new Input({
        formats: ALL_FORMATS,
        source: new BlobSource(file),
    });
    try {
        const track = await input.getPrimaryVideoTrack();
        if (!track || !(await track.canDecode())) return {};
        const start = await track.getFirstTimestamp();
        const length = Math.max(0.1, asset.duration);
        const n = Math.max(3, Math.min(40, Math.ceil(length / 1.5)));
        const times = Array.from(
            { length: n },
            (_, i) => start + ((i + 0.5) / n) * length,
        );
        const sink = new CanvasSink(track, { height: THUMB_H, poolSize: 1 });
        const thumbs: { t: number; url: string }[] = [];
        let aspect = 1;
        let i = 0;
        for await (const frame of sink.canvasesAtTimestamps(times)) {
            const t = times[i++] - start;
            if (!frame) continue;
            const src = frame.canvas;
            aspect = src.width / src.height;
            let url: string;
            if (src instanceof HTMLCanvasElement)
                url = src.toDataURL("image/jpeg", 0.7);
            else {
                const c = document.createElement("canvas");
                c.width = src.width;
                c.height = src.height;
                c.getContext("2d")?.drawImage(src, 0, 0);
                url = c.toDataURL("image/jpeg", 0.7);
            }
            thumbs.push({ t, url });
        }
        return { thumbs, aspect };
    } finally {
        input.dispose();
    }
}

/** Deretan gambar video di dalam klip, mengikuti potongan dan kecepatan klip. */
export const Filmstrip = memo(function Filmstrip({
    visual,
    offset,
    span,
    width,
    height,
}: {
    visual: Visual;
    offset: number;
    span: number;
    width: number;
    height: number;
}) {
    const thumbs = visual.thumbs;
    if (!thumbs?.length) return null;
    const tile = Math.max(18, height * (visual.aspect ?? 1), width / 80);
    const n = Math.max(1, Math.ceil(width / tile));
    return (
        <div className="pointer-events-none absolute inset-0 flex overflow-hidden">
            {Array.from({ length: n }, (_, i) => {
                const t = offset + (((i + 0.5) * tile) / width) * span;
                let best = thumbs[0];
                for (const th of thumbs)
                    if (Math.abs(th.t - t) < Math.abs(best.t - t)) best = th;
                return (
                    <span
                        key={i}
                        className="h-full shrink-0 bg-cover bg-center"
                        style={{
                            width: tile,
                            backgroundImage: `url(${best.url})`,
                        }}
                    />
                );
            })}
        </div>
    );
});

/** Gelombang suara di dalam klip audio. */
export const Waveform = memo(function Waveform({
    wave,
    offset,
    span,
    width,
}: {
    wave: Float32Array;
    offset: number;
    span: number;
    width: number;
}) {
    const ref = useRef<HTMLCanvasElement>(null);
    const w = Math.max(1, Math.min(4000, Math.round(width)));
    useEffect(() => {
        const canvas = ref.current;
        const ctx = canvas?.getContext("2d");
        if (!canvas || !ctx) return;
        const h = canvas.height;
        ctx.clearRect(0, 0, w, h);
        ctx.fillStyle = "#6fd3a5";
        for (let x = 0; x < w; x += 3) {
            const a = Math.floor((offset + (x / w) * span) / STEP);
            const b = Math.max(
                a + 1,
                Math.floor((offset + ((x + 3) / w) * span) / STEP),
            );
            let peak = -90;
            for (let i = a; i < b && i < wave.length; i++)
                peak = Math.max(peak, wave[i]);
            const level = Math.max(0, Math.min(1, (peak + 50) / 45));
            const bar = Math.max(1, level * h);
            ctx.fillRect(x, h - bar, 2, bar);
        }
    }, [wave, offset, span, w]);
    return (
        <canvas
            ref={ref}
            width={w}
            height={26}
            className="pointer-events-none absolute inset-x-0 bottom-0 h-[26px] w-full"
        />
    );
});
