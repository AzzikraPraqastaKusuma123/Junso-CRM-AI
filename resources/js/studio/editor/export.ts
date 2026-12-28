import {
    ALL_FORMATS,
    AudioBufferSink,
    AudioBufferSource,
    BlobSource,
    BufferTarget,
    CanvasSink,
    CanvasSource,
    getFirstEncodableAudioCodec,
    getFirstEncodableVideoCodec,
    Input,
    Mp4OutputFormat,
    Output,
    QUALITY_HIGH,
    StreamTarget,
    type StreamTargetChunk,
    type WrappedCanvas,
} from "mediabunny";
import { drawFrame, type Source } from "./render";
import type { Clip, ProjectData } from "./types";
import {
    clipSpeed,
    clipVolume,
    projectDuration,
    sourceTime,
    transitionTail,
} from "./types";

export type ExportOptions = {
    data: ProjectData;
    width: number;
    height: number;
    fps: number;
    files: Map<string, File>;
    images: Map<string, HTMLImageElement>;
    onProgress: (p: number, label: string) => void;
    isCanceled: () => boolean;
    /** Bila diisi, video ditulis bertahap ke file ini, bukan ditampung di memori. */
    fileHandle?: FileSystemFileHandle;
};

const SAMPLE_RATE = 48000;

/**
 * Campur semua suara dari klip video dan audio menjadi satu AudioBuffer stereo.
 * Hanya bagian file yang dipakai klip yang dibaca, tidak seluruh file, supaya video mentah
 * yang besar tidak menghabiskan memori. Volume dan suara muncul atau hilang perlahan sama dengan pratinjau.
 */
async function mixAudio(
    data: ProjectData,
    files: Map<string, File>,
    duration: number,
    isCanceled: () => boolean,
): Promise<AudioBuffer | null> {
    const audible = data.clips.filter((c) => {
        const track = data.tracks.find((t) => t.id === c.trackId);
        return (
            (c.kind === "video" || c.kind === "audio") &&
            c.volume > 0 &&
            track &&
            !track.muted &&
            !track.hidden &&
            c.assetId &&
            files.has(c.assetId)
        );
    });
    if (audible.length === 0) return null;

    const offline = new OfflineAudioContext(
        2,
        Math.max(1, Math.ceil(duration * SAMPLE_RATE)),
        SAMPLE_RATE,
    );
    let any = false;
    for (const c of audible) {
        if (isCanceled()) throw new Error("Ekspor dibatalkan.");
        const input = new Input({
            formats: ALL_FORMATS,
            source: new BlobSource(files.get(c.assetId as string) as File),
        });
        try {
            const track = await input.getPrimaryAudioTrack();
            if (!track || !(await track.canDecode())) continue;
            const gain = offline.createGain();
            const start = c.start;
            const end = c.start + c.duration;
            applyVolume(gain.gain, c);
            gain.connect(offline.destination);
            const speed = clipSpeed(c);
            const sink = new AudioBufferSink(track);
            for await (const chunk of sink.buffers(
                c.offset,
                c.offset + c.duration * speed,
            )) {
                const when = start + (chunk.timestamp - c.offset) / speed;
                if (when >= end) break;
                const src = offline.createBufferSource();
                src.buffer = chunk.buffer;
                // Suara ikut cepat atau lambat, sama dengan pratinjau.
                src.playbackRate.value = speed;
                src.connect(gain);
                if (when < start) src.start(start, (start - when) * speed);
                else src.start(when);
                src.stop(end);
                any = true;
            }
        } catch {
            // File tanpa suara atau tidak bisa dibaca: lewati, video tetap jadi.
        } finally {
            input.dispose();
        }
    }
    return any ? offline.startRendering() : null;
}

/**
 * Volume klip sepanjang durasinya, diambil 50 kali per detik dari fungsi yang sama dengan pratinjau.
 * Suara muncul dan hilang perlahan serta musik yang mengecil saat ada orang bicara ikut terbawa.
 */
function applyVolume(param: AudioParam, c: Clip) {
    const n = Math.max(2, Math.ceil(c.duration * 50) + 1);
    const curve = new Float32Array(n);
    for (let i = 0; i < n; i++)
        curve[i] = clipVolume(c, c.start + (i / (n - 1)) * c.duration);
    // Sebelum klip mulai tidak ada suara yang diputar, jadi cukup satu kurva.
    param.setValueCurveAtTime(curve, c.start, c.duration);
}

/**
 * Ekspor MP4 sepenuhnya di browser dengan WebCodecs: setiap frame digambar dengan fungsi
 * yang sama dengan pratinjau, lalu di-encode H.264 dan AAC bila browser mendukung.
 */
export async function exportMp4(opts: ExportOptions): Promise<Blob> {
    const { data, width, height, fps, files, images, onProgress, isCanceled } =
        opts;
    const duration = projectDuration(data);
    if (duration <= 0) throw new Error("Timeline masih kosong.");

    const videoCodec = await getFirstEncodableVideoCodec(
        ["avc", "vp9", "av1"],
        { width, height, frameRate: fps },
    );
    if (!videoCodec)
        throw new Error(
            "Browser ini tidak bisa membuat video. Pakai Chrome atau Edge versi terbaru di laptop.",
        );
    const audioCodec = await getFirstEncodableAudioCodec(["aac", "opus"], {
        numberOfChannels: 2,
        sampleRate: SAMPLE_RATE,
    });

    const canvas = document.createElement("canvas");
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext("2d") as CanvasRenderingContext2D;

    // Tulis ke disk bila tersedia; memori hanya dipakai sebagai cadangan.
    const writable = opts.fileHandle
        ? await opts.fileHandle.createWritable()
        : null;
    const target = writable
        ? new StreamTarget(
              writable as unknown as WritableStream<StreamTargetChunk>,
              { chunked: true, chunkSize: 4 * 1024 * 1024 },
          )
        : new BufferTarget();
    const output = new Output({ format: new Mp4OutputFormat(), target });
    const videoSource = new CanvasSource(canvas, {
        codec: videoCodec,
        bitrate: QUALITY_HIGH,
    });
    output.addVideoTrack(videoSource, { frameRate: fps });

    onProgress(0.01, "Menyiapkan suara");
    const mixed = audioCodec
        ? await mixAudio(data, files, duration, isCanceled)
        : null;
    const audioSource =
        mixed && audioCodec
            ? new AudioBufferSource({
                  codec: audioCodec,
                  bitrate: QUALITY_HIGH,
              })
            : null;
    if (audioSource) output.addAudioTrack(audioSource);

    await output.start();

    // Satu pembaca frame per klip video, dibaca berurutan supaya cepat dan tepat frame.
    const total = Math.ceil(duration * fps);
    const readers = new Map<
        string,
        {
            iter: AsyncGenerator<WrappedCanvas | null>;
            current: Source;
            input: Input;
        }
    >();
    const videoClips = data.clips.filter(
        (c) => c.kind === "video" && c.assetId && files.has(c.assetId),
    );
    // Klip tetap tampil sebentar setelah selesai bila klip berikutnya memakai transisi.
    const visibleEnd = new Map<string, number>();
    for (const c of videoClips)
        visibleEnd.set(c.id, c.start + c.duration + transitionTail(data, c));
    const visible = (c: Clip, t: number) =>
        t >= c.start && t < (visibleEnd.get(c.id) ?? c.start + c.duration);
    for (const c of videoClips) {
        const input = new Input({
            formats: ALL_FORMATS,
            source: new BlobSource(files.get(c.assetId as string) as File),
        });
        const track = await input.getPrimaryVideoTrack();
        if (!track) continue;
        const sink = new CanvasSink(track, { poolSize: 2 });
        const assetDuration =
            data.assets.find((a) => a.id === c.assetId)?.duration ?? 0;
        // Jangan minta frame melewati akhir file; frame terakhir ditahan.
        const lastFrame =
            assetDuration > 0 ? Math.max(0, assetDuration - 1 / fps) : Infinity;
        const times: number[] = [];
        for (let f = 0; f < total; f++) {
            const t = f / fps;
            if (visible(c, t))
                times.push(Math.min(lastFrame, sourceTime(c, t)));
        }
        readers.set(c.id, {
            iter: sink.canvasesAtTimestamps(times),
            current: null,
            input,
        });
    }

    try {
        for (let f = 0; f < total; f++) {
            if (isCanceled()) throw new Error("Ekspor dibatalkan.");
            const t = f / fps;
            for (const c of videoClips) {
                const r = readers.get(c.id);
                if (!r || !visible(c, t)) continue;
                const next = await r.iter.next();
                const wc = next.done ? null : next.value;
                if (wc)
                    r.current = {
                        image: wc.canvas,
                        width: wc.canvas.width,
                        height: wc.canvas.height,
                    };
            }
            drawFrame(ctx, width, height, data, t, (clip: Clip): Source => {
                if (clip.kind === "video")
                    return readers.get(clip.id)?.current ?? null;
                if (clip.kind === "image" && clip.assetId) {
                    const img = images.get(clip.assetId);
                    return img && img.complete
                        ? {
                              image: img,
                              width: img.naturalWidth,
                              height: img.naturalHeight,
                          }
                        : null;
                }
                return null;
            });
            await videoSource.add(t, 1 / fps);
            if (f % 5 === 0)
                onProgress(
                    0.03 + (f / total) * 0.9,
                    `Merender frame ${f + 1} dari ${total}`,
                );
        }

        if (audioSource && mixed) {
            onProgress(0.95, "Memasukkan suara");
            await audioSource.add(mixed);
        }
        onProgress(0.98, "Menyelesaikan file");
        await output.finalize();
    } catch (e) {
        await output.cancel().catch(() => undefined);
        throw e;
    } finally {
        for (const r of readers.values()) r.input.dispose();
    }

    onProgress(1, "Selesai");
    if (opts.fileHandle && writable) {
        return opts.fileHandle.getFile();
    }
    const buffer = (target as BufferTarget).buffer;
    if (!buffer) throw new Error("File video gagal dibuat.");
    return new Blob([buffer], { type: "video/mp4" });
}
