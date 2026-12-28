import { ALL_FORMATS, AudioBufferSink, BlobSource, Input } from "mediabunny";

/** Lebar satu potong analisis, dalam detik. */
export const STEP = 0.05;

/**
 * Kekerasan suara dalam desibel per 50 ms, dari detik from sampai to di file sumber.
 * Semua dihitung di browser tanpa AI dan tanpa token. Hasil null berarti file tidak punya suara.
 */
export async function loudness(
    file: File,
    from: number,
    to: number,
    step = STEP,
): Promise<Float32Array | null> {
    const input = new Input({
        formats: ALL_FORMATS,
        source: new BlobSource(file),
    });
    try {
        const track = await input.getPrimaryAudioTrack();
        if (!track || !(await track.canDecode())) return null;
        const n = Math.max(1, Math.ceil((to - from) / step));
        const sum = new Float64Array(n);
        const count = new Float64Array(n);
        const sink = new AudioBufferSink(track);
        for await (const chunk of sink.buffers(from, to)) {
            const buf = chunk.buffer;
            const rate = buf.sampleRate;
            const channels: Float32Array[] = [];
            for (let ch = 0; ch < buf.numberOfChannels; ch++)
                channels.push(buf.getChannelData(ch));
            // Cukup sekitar 8000 contoh per detik untuk mengukur kerasnya suara.
            const stride = Math.max(1, Math.floor(rate / 8000));
            for (let i = 0; i < buf.length; i += stride) {
                const w = Math.floor(
                    (chunk.timestamp + i / rate - from) / step,
                );
                if (w < 0 || w >= n) continue;
                let v = 0;
                for (const d of channels) v += d[i];
                v /= channels.length || 1;
                sum[w] += v * v;
                count[w]++;
            }
        }
        const out = new Float32Array(n);
        for (let w = 0; w < n; w++)
            out[w] = Math.max(
                -90,
                10 * Math.log10((count[w] ? sum[w] / count[w] : 0) + 1e-10),
            );
        return out;
    } finally {
        input.dispose();
    }
}

/** Batas suara bicara yang menyesuaikan dengan bising latar file itu sendiri. */
export function speechThreshold(db: Float32Array): number {
    const sorted = Array.from(db).sort((a, b) => a - b);
    if (sorted.length === 0) return 0;
    const floor = sorted[Math.floor(sorted.length * 0.1)];
    const peak =
        sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * 0.95))];
    let threshold = floor + (peak - floor) * 0.35;
    threshold = Math.min(threshold, peak - 6);
    return Math.max(threshold, -50);
}

/**
 * Bagian yang ada suaranya, dalam detik sejak awal analisis.
 * Jeda yang lebih pendek dari bridge dianggap masih satu kalimat.
 */
export function voicedRanges(
    db: Float32Array,
    threshold: number,
    bridge: number,
): [number, number][] {
    const raw: [number, number][] = [];
    let s = -1;
    for (let i = 0; i <= db.length; i++) {
        const on = i < db.length && db[i] > threshold;
        if (on && s < 0) s = i;
        if (!on && s >= 0) {
            raw.push([s * STEP, i * STEP]);
            s = -1;
        }
    }
    return mergeRanges(raw, bridge).filter(([a, b]) => b - a >= 0.1);
}

/** Gabungkan rentang yang bertumpuk atau berjarak lebih dekat dari gap. */
export function mergeRanges(
    ranges: [number, number][],
    gap: number,
): [number, number][] {
    const sorted = [...ranges].sort((x, y) => x[0] - y[0]);
    const out: [number, number][] = [];
    for (const [a, b] of sorted) {
        const last = out[out.length - 1];
        if (last && a - last[1] < gap) last[1] = Math.max(last[1], b);
        else out.push([a, b]);
    }
    return out;
}

/** Lebar potong untuk mencari ketukan: lebih rapat supaya tanda ketukan tepat. */
export const BEAT_STEP = 0.02;

/**
 * Cari ketukan musik dari lonjakan energi suara, tanpa AI. Hasilnya grid ketukan yang rata
 * mengikuti tempo lagu, dalam detik dari awal potongan, beserta perkiraan BPM.
 */
export function beatTimes(
    db: Float32Array,
    step = BEAT_STEP,
): { beats: number[]; bpm: number } {
    const n = db.length;
    if (n < 10) return { beats: [], bpm: 0 };
    const energy = Array.from(db, (v) => Math.pow(10, v / 20));
    const flux = new Float32Array(n);
    for (let i = 1; i < n; i++)
        flux[i] = Math.max(0, energy[i] - energy[i - 1]);

    // Puncak lonjakan yang menonjol dibanding sekitarnya, berjarak minimal 0,25 detik.
    const win = Math.round(0.5 / step);
    const gap = Math.round(0.25 / step);
    const onsets: number[] = [];
    for (let i = 1; i < n - 1; i++) {
        if (flux[i] <= flux[i - 1] || flux[i] < flux[i + 1]) continue;
        let sum = 0;
        let cnt = 0;
        for (let j = Math.max(0, i - win); j < Math.min(n, i + win); j++) {
            sum += flux[j];
            cnt++;
        }
        if (flux[i] < (sum / cnt) * 1.6 || flux[i] <= 1e-4) continue;
        if (onsets.length && i - onsets[onsets.length - 1] < gap) {
            if (flux[i] > flux[onsets[onsets.length - 1]])
                onsets[onsets.length - 1] = i;
            continue;
        }
        onsets.push(i);
    }
    if (onsets.length < 4)
        return { beats: onsets.map((i) => i * step), bpm: 0 };

    // Tempo dari jarak antar lonjakan berurutan yang paling sering muncul, 60 sampai 180 BPM.
    // Jarak yang panjang karena ada ketukan terlewat dilipat setengah, jadi tempo tidak terbaca separuhnya.
    const votes = new Map<number, number>();
    for (let a = 1; a < onsets.length; a++) {
        let d = (onsets[a] - onsets[a - 1]) * step;
        while (d >= 1) d /= 2;
        while (d < 1 / 3) d *= 2;
        const key = Math.round(d * 100);
        votes.set(key, (votes.get(key) ?? 0) + 1);
    }
    let period = 0.5;
    let best = -1;
    for (const [key, v] of votes) {
        const near = v + (votes.get(key - 1) ?? 0) + (votes.get(key + 1) ?? 0);
        if (near > best) {
            best = near;
            period = key / 100;
        }
    }

    // Grid ketukan, tiap titik ditarik ke lonjakan terdekat bila ada dalam 0,08 detik.
    const times = onsets.map((i) => i * step);
    const total = n * step;
    let phase = times[0];
    let bestFit = -1;
    for (const start of times.slice(0, 8)) {
        let fit = 0;
        for (let t = start; t < total; t += period)
            if (times.some((o) => Math.abs(o - t) < 0.06)) fit++;
        if (fit > bestFit) {
            bestFit = fit;
            phase = start;
        }
    }
    while (phase - period >= 0) phase -= period;
    const beats: number[] = [];
    for (let t = phase; t < total; t += period) {
        const near = times.find((o) => Math.abs(o - t) < 0.08);
        beats.push(Math.round((near ?? t) * 1000) / 1000);
    }
    return { beats, bpm: Math.round(60 / period) };
}
