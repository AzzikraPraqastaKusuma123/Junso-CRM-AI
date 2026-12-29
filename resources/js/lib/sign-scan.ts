/**
 * Pencocok tulisan kantor untuk kamera absen.
 *
 * Alurnya:
 * 1. Gambar di bingkai bidik diubah jadi abu-abu, lalu kontrasnya dinormalkan per area kecil supaya
 *    huruf hitam di kaca buram tetap tegas walau ada pantulan.
 * 2. Mesin pembaca tulisan membaca kata dan letak kotaknya.
 * 3. Kata dicocokkan satu per satu dengan tulisan kantor, berurutan dalam satu baris.
 *    Kata pendek seperti PT harus sama persis; kata panjang boleh salah baca satu huruf karena kamera
 *    sering membaca M sebagai N di kaca. Yang dicocokkan tetap tulisan kantor itu saja.
 * 4. Untuk pintu PT Bangun Prima Makmur, baris General Contractor di bawahnya juga dicari, lalu
 *    lebar, jarak, dan posisi tengahnya dibandingkan dengan ukuran dari 4 foto contoh pintu kantor.
 * 5. Kotak hijau baru muncul bila semua kata terbaca di 2 bacaan dan tata letaknya sama.
 *
 * Hasil di HP hanya panduan. Keputusan sah tetap dari server: GPS, AI, dan foto patokan.
 */

export type ScanBox = { x0: number; y0: number; x1: number; y1: number };
export type ScanToken = { text: string; box: ScanBox };
export type ScanLine = ScanToken[];

export type SignLayout = {
    /** Lebar baris bawah dibagi lebar baris tulisan utama. */
    ratio: [number, number];
    /** Jarak titik tengah kedua baris secara mendatar, dibagi lebar baris utama. */
    offset: [number, number];
    /** Jarak titik tengah kedua baris secara tegak, dibagi lebar baris utama. */
    gap: [number, number];
};

export type SignProfile = {
    label: string;
    words: string[];
    subline: string[] | null;
    layout: SignLayout | null;
};

export type ReadResult = {
    /** Kata tulisan utama yang terbaca pada bacaan ini. */
    found: boolean[];
    all: boolean;
    top: ScanBox | null;
    sub: ScanBox | null;
    /** null bila tidak ada aturan tata letak atau baris utama belum lengkap. */
    layoutOk: boolean | null;
    measured: { ratio: number; offset: number; gap: number } | null;
};

export type ScanVerdict = {
    state: "searching" | "partial" | "text" | "match";
    found: boolean[];
    layoutOk: boolean;
};

export function normalizeWords(text: string): string[] {
    return text
        .toUpperCase()
        .replace(/[^A-Z0-9]+/g, " ")
        .trim()
        .split(" ")
        .filter(Boolean);
}

/**
 * Ukuran tata letak diukur dari 4 foto contoh pintu kantor PT Bangun Prima Makmur:
 * lebar General Contractor 0,82 sampai 0,84 dari lebar tulisan utama, titik tengah hampir segaris,
 * dan jarak tegak antar baris 0,14 sampai 0,18 dari lebar tulisan utama. Rentangnya diberi kelonggaran
 * kecil untuk sudut foto yang miring.
 */
const KNOWN_SIGNS: Record<string, Omit<SignProfile, "label" | "words">> = {
    "PT BANGUN PRIMA MAKMUR": {
        subline: ["GENERAL", "CONTRACTOR"],
        layout: {
            ratio: [0.72, 0.94],
            offset: [-0.08, 0.08],
            gap: [0.09, 0.26],
        },
    },
};

export function signProfile(
    text: string | null | undefined,
): SignProfile | null {
    const words = normalizeWords(text ?? "");
    if (words.length === 0) return null;
    const known = KNOWN_SIGNS[words.join(" ")];
    return {
        label: text!.trim(),
        words,
        subline: known?.subline ?? null,
        layout: known?.layout ?? null,
    };
}

function editDistance(a: string, b: string): number {
    if (a === b) return 0;
    const prev = new Array<number>(b.length + 1);
    for (let j = 0; j <= b.length; j++) prev[j] = j;
    for (let i = 1; i <= a.length; i++) {
        let diag = prev[0];
        prev[0] = i;
        for (let j = 1; j <= b.length; j++) {
            const tmp = prev[j];
            prev[j] = Math.min(
                prev[j] + 1,
                prev[j - 1] + 1,
                diag + (a[i - 1] === b[j - 1] ? 0 : 1),
            );
            diag = tmp;
        }
    }
    return prev[b.length];
}

/** Kata sampai 3 huruf harus persis; 4 sampai 7 huruf boleh beda 1; 8 huruf ke atas boleh beda 2. */
export function wordMatches(expected: string, got: string): boolean {
    if (!got) return false;
    const limit = expected.length <= 3 ? 0 : expected.length <= 7 ? 1 : 2;
    if (Math.abs(expected.length - got.length) > limit) return false;
    return editDistance(expected, got) <= limit;
}

function union(a: ScanBox | null, b: ScanBox): ScanBox {
    if (!a) return { ...b };
    return {
        x0: Math.min(a.x0, b.x0),
        y0: Math.min(a.y0, b.y0),
        x1: Math.max(a.x1, b.x1),
        y1: Math.max(a.y1, b.y1),
    };
}

/** Cari kata-kata secara berurutan di satu baris. Kata yang terpecah dua, misalnya PRIN A, ikut dicoba. */
function matchSequence(line: ScanLine, words: string[]) {
    let best = {
        count: 0,
        found: words.map(() => false),
        box: null as ScanBox | null,
    };
    for (let start = 0; start < line.length; start++) {
        const found = words.map(() => false);
        let box: ScanBox | null = null;
        let j = start;
        let count = 0;
        for (let k = 0; k < words.length && j < line.length; k++) {
            let used = 0;
            for (let d = 0; d < 2 && !used && j + d < line.length; d++) {
                const one = line[j + d];
                if (wordMatches(words[k], one.text)) {
                    used = d + 1;
                    box = union(box, one.box);
                } else if (j + d + 1 < line.length) {
                    const two = line[j + d + 1];
                    if (wordMatches(words[k], one.text + two.text)) {
                        used = d + 2;
                        box = union(union(box, one.box), two.box);
                    }
                }
            }
            if (used) {
                found[k] = true;
                count++;
                j += used;
            }
        }
        if (count > best.count) best = { count, found, box };
    }
    return best;
}

/** Nilai satu bacaan: kata mana yang terbaca, letak kotaknya, dan cocok tidaknya tata letak. */
export function analyzeRead(
    lines: ScanLine[],
    profile: SignProfile,
): ReadResult {
    let top = {
        count: 0,
        found: profile.words.map(() => false),
        box: null as ScanBox | null,
    };
    let topLine = -1;
    lines.forEach((line, i) => {
        const r = matchSequence(line, profile.words);
        if (r.count > top.count) {
            top = r;
            topLine = i;
        }
    });
    const all = top.count === profile.words.length;
    let sub: ScanBox | null = null;
    let layoutOk: boolean | null = null;
    let measured: ReadResult["measured"] = null;

    if (top.box && profile.subline) {
        const th = top.box.y1 - top.box.y0;
        for (let i = 0; i < lines.length; i++) {
            if (i === topLine) continue;
            const r = matchSequence(lines[i], profile.subline);
            if (
                r.count === profile.subline.length &&
                r.box &&
                r.box.y0 > top.box.y0 + th * 0.5
            ) {
                sub = r.box;
                break;
            }
        }
    }
    if (all && top.box && profile.layout) {
        layoutOk = false;
        if (sub) {
            const tw = top.box.x1 - top.box.x0;
            const ratio = (sub.x1 - sub.x0) / tw;
            const offset =
                ((sub.x0 + sub.x1) / 2 - (top.box.x0 + top.box.x1) / 2) / tw;
            const gap =
                ((sub.y0 + sub.y1) / 2 - (top.box.y0 + top.box.y1) / 2) / tw;
            measured = { ratio, offset, gap };
            const L = profile.layout;
            layoutOk =
                ratio >= L.ratio[0] &&
                ratio <= L.ratio[1] &&
                offset >= L.offset[0] &&
                offset <= L.offset[1] &&
                gap >= L.gap[0] &&
                gap <= L.gap[1];
        }
    }
    return { found: top.found, all, top: top.box, sub, layoutOk, measured };
}

/**
 * Gabungkan beberapa bacaan terakhir. Hijau bila tata letak cocok dan tulisan terbaca lengkap di
 * 2 bacaan, atau lengkap sekali lalu dikuatkan bacaan lain yang menemukan minimal 3 kata.
 */
export function verdict(
    history: ReadResult[],
    profile: SignProfile,
): ScanVerdict {
    const recent = history.slice(-6);
    const found = profile.words.map((_, k) =>
        recent.slice(-3).some((r) => r.found[k]),
    );
    const complete = recent.filter((r) => r.all);
    const layoutOk = profile.layout
        ? complete.some((r) => r.layoutOk === true)
        : true;
    const need = Math.max(2, profile.words.length - 1);
    const support = recent.filter(
        (r) => !r.all && r.found.filter(Boolean).length >= need,
    ).length;
    if (
        layoutOk &&
        (complete.length >= 2 || (complete.length === 1 && support >= 1))
    ) {
        return { state: "match", found, layoutOk };
    }
    if (complete.length >= 1) return { state: "text", found, layoutOk };
    if (found.some(Boolean)) return { state: "partial", found, layoutOk };
    return { state: "searching", found, layoutOk };
}

/* Pengenal kedua: tanda terpisah di depan ruko, misalnya nama ruko, nomor telepon, dan R-9. */

export type PartsRead = {
    found: boolean[];
    boxes: (ScanBox | null)[];
    count: number;
    /** null bila tanda yang terbaca kurang dari 2 atau tidak ada aturan tata letak. */
    layoutOk: boolean | null;
    box: ScanBox | null;
};

const digitsOf = (t: string) => t.replace(/\D+/g, "");
/** Awalan +62, 62, atau 0 dianggap sama. Tanda + kadang terbaca angka 4 oleh kamera. */
const phoneCore = (d: string) => d.replace(/^(?:4?62|0)/, "");
const compactOf = (t: string) => t.toUpperCase().replace(/[^A-Z0-9]+/g, "");

type PartKind = "phone" | "code" | "text";

function partKind(part: string): PartKind {
    if (digitsOf(part).length >= 6) return "phone";
    if (compactOf(part).length <= 6) return "code";
    return "text";
}

function findPart(lines: ScanLine[], part: string): ScanBox | null {
    const kind = partKind(part);
    if (kind === "phone") {
        const need = phoneCore(digitsOf(part));
        for (const line of lines) {
            for (let i = 0; i < line.length; i++) {
                let d = "";
                let box: ScanBox | null = null;
                for (let j = i; j < line.length && j < i + 5; j++) {
                    const got = digitsOf(line[j].text);
                    if (got === "") break;
                    d += got;
                    box = union(box, line[j].box);
                    if (phoneCore(d) === need) return box;
                }
            }
        }
        return null;
    }
    if (kind === "code") {
        const need = compactOf(part);
        for (const line of lines) {
            for (let i = 0; i < line.length; i++) {
                const one = compactOf(line[i].text);
                if (one === need) return { ...line[i].box };
                const next = line[i + 1];
                if (next && one + compactOf(next.text) === need) {
                    return union(union(null, line[i].box), next.box);
                }
            }
        }
        return null;
    }
    const words = normalizeWords(part);
    for (const line of lines) {
        const r = matchSequence(line, words);
        if (r.count === words.length && r.box) return r.box;
    }
    return null;
}

/**
 * Tata letak depan ruko Lion Parcel Permata Kota R-9, diukur dari 2 foto contoh:
 * nomor telepon di kanan nama ruko pada baris yang sama, dan papan R-9 di bawah spanduk,
 * 0,28 sampai 0,32 lebar nama ruko ke bawah dan agak ke kiri dari tengahnya. Batasnya dilonggarkan
 * untuk selfie dari bawah, karena spanduk tampak miring dan nama ruko terbaca lebih pendek.
 */
const RUKO_PARTS = ["LIONPARCELPERMATAKOTA", "08118181828", "R9"];

/** Tanda depan ruko dari 2 contoh foto punya aturan tata letak; tanda lain cukup terbaca persis. */
export function partsHaveLayout(parts: string[]): boolean {
    const keys = parts.map((t) => compactOf(t));
    return (
        keys.length === RUKO_PARTS.length &&
        RUKO_PARTS.every((k) => keys.includes(k))
    );
}

function rukoLayout(
    parts: string[],
    boxes: (ScanBox | null)[],
): boolean | null {
    if (!partsHaveLayout(parts)) return null;
    const keys = parts.map((t) => compactOf(t));
    const at = (k: string) => boxes[keys.indexOf(k)] ?? null;
    const name = at(RUKO_PARTS[0]);
    const phone = at(RUKO_PARTS[1]);
    const code = at(RUKO_PARTS[2]);
    const cx = (b: ScanBox) => (b.x0 + b.x1) / 2;
    const cy = (b: ScanBox) => (b.y0 + b.y1) / 2;
    const checks: boolean[] = [];
    if (name && phone) {
        const w = name.x1 - name.x0;
        const h = name.y1 - name.y0;
        checks.push(
            Math.abs(cy(phone) - cy(name)) <= h * 0.8 &&
                phone.x0 >= name.x1 - w * 0.02 &&
                phone.x0 - name.x1 <= w * 0.3,
        );
    }
    if (name && code) {
        const w = name.x1 - name.x0;
        const gap = (cy(code) - cy(name)) / w;
        const offset = (cx(code) - cx(name)) / w;
        checks.push(
            cy(code) > name.y1 &&
                gap >= 0.12 &&
                gap <= 0.75 &&
                offset >= -0.7 &&
                offset <= 0.05,
        );
    }
    if (!name && phone && code) {
        const w = phone.x1 - phone.x0;
        const gap = (cy(code) - cy(phone)) / w;
        checks.push(gap >= 0.3 && gap <= 2 && cx(code) < phone.x0);
    }
    return checks.length === 0 ? null : checks.every(Boolean);
}

/** Satu bacaan untuk pengenal kedua: tanda mana yang terbaca persis dan letaknya. */
export function analyzeParts(lines: ScanLine[], parts: string[]): PartsRead {
    const boxes = parts.map((part) => findPart(lines, part));
    const found = boxes.map((b) => b !== null);
    let box: ScanBox | null = null;
    for (const b of boxes) if (b) box = union(box, b);
    return {
        found,
        boxes,
        count: found.filter(Boolean).length,
        layoutOk: rukoLayout(parts, boxes),
        box,
    };
}

/**
 * Gabungkan tanda dari 3 bacaan terakhir. Tulisan kecil di spanduk sering terbaca bergantian,
 * misalnya nama ruko di satu bacaan dan nomor telepon di bacaan berikutnya, selama HP diam.
 */
function mergeParts(reads: PartsRead[], parts: string[]): PartsRead {
    const boxes = parts.map((_, k) => {
        for (let i = reads.length - 1; i >= 0; i--) {
            const b = reads[i].boxes[k];
            if (b) return b;
        }
        return null;
    });
    const found = boxes.map((b) => b !== null);
    let box: ScanBox | null = null;
    for (const b of boxes) if (b) box = union(box, b);
    return {
        found,
        boxes,
        count: found.filter(Boolean).length,
        layoutOk: rukoLayout(parts, boxes),
        box,
    };
}

/** Hijau bila minimal sekian tanda terbaca persis dengan tata letak cocok, bertahan di 2 bacaan berturut-turut. */
export function partsVerdict(
    history: PartsRead[],
    parts: string[],
    min: number,
): ScanVerdict {
    const layout = partsHaveLayout(parts);
    const windowAt = (end: number) =>
        mergeParts(history.slice(Math.max(0, end - 3), end), parts);
    const ok = (m: PartsRead) =>
        m.count >= min && (layout ? m.layoutOk === true : m.layoutOk !== false);
    const now = windowAt(history.length);
    const found = now.found;
    const layoutOk = !layout || now.layoutOk === true;
    if (history.length >= 2 && ok(now) && ok(windowAt(history.length - 1))) {
        return { state: "match", found, layoutOk };
    }
    if (now.count >= min) return { state: "text", found, layoutOk };
    if (now.count > 0) return { state: "partial", found, layoutOk };
    return { state: "searching", found, layoutOk };
}

/** Kotak untuk tanda yang terbaca di beberapa bacaan terakhir. */
export function partsBox(
    history: PartsRead[],
    parts: string[],
): ScanBox | null {
    return mergeParts(history.slice(-3), parts).box;
}

/* Pengolahan gambar, dipakai sama persis di kamera dan di uji dengan foto contoh. */

export type GrayImage = {
    data: Uint8ClampedArray;
    width: number;
    height: number;
};

export function toGray(
    rgba: Uint8ClampedArray,
    width: number,
    height: number,
    channels = 4,
): GrayImage {
    const data = new Uint8ClampedArray(width * height);
    for (let i = 0; i < width * height; i++) {
        const o = i * channels;
        data[i] =
            (rgba[o] * 299 + rgba[o + 1] * 587 + rgba[o + 2] * 114) / 1000;
    }
    return { data, width, height };
}

/** Regangkan kontras: 2% piksel tergelap jadi hitam, 2% tercerah jadi putih. */
export function stretchContrast(img: GrayImage): GrayImage {
    const hist = new Uint32Array(256);
    for (const v of img.data) hist[v]++;
    const n = img.data.length;
    let lo = 0;
    let hi = 255;
    let acc = 0;
    for (let i = 0; i < 256; i++) {
        acc += hist[i];
        if (acc >= n * 0.02) {
            lo = i;
            break;
        }
    }
    acc = 0;
    for (let i = 255; i >= 0; i--) {
        acc += hist[i];
        if (acc >= n * 0.02) {
            hi = i;
            break;
        }
    }
    const range = Math.max(1, hi - lo);
    const data = new Uint8ClampedArray(n);
    for (let i = 0; i < n; i++) data[i] = ((img.data[i] - lo) * 255) / range;
    return { data, width: img.width, height: img.height };
}

/** Normalkan kontras per area seluas radius, supaya pantulan cahaya di kaca tidak menghapus huruf. */
export function localContrast(img: GrayImage, radius: number): GrayImage {
    const { width: w, height: h } = img;
    const W = w + 1;
    const S = new Float64Array(W * (h + 1));
    const Q = new Float64Array(W * (h + 1));
    for (let y = 0; y < h; y++) {
        let rs = 0;
        let rq = 0;
        for (let x = 0; x < w; x++) {
            const v = img.data[y * w + x];
            rs += v;
            rq += v * v;
            S[(y + 1) * W + x + 1] = S[y * W + x + 1] + rs;
            Q[(y + 1) * W + x + 1] = Q[y * W + x + 1] + rq;
        }
    }
    const data = new Uint8ClampedArray(w * h);
    for (let y = 0; y < h; y++) {
        const y0 = Math.max(0, y - radius);
        const y1 = Math.min(h, y + radius + 1);
        for (let x = 0; x < w; x++) {
            const x0 = Math.max(0, x - radius);
            const x1 = Math.min(w, x + radius + 1);
            const n = (y1 - y0) * (x1 - x0);
            const s =
                S[y1 * W + x1] -
                S[y0 * W + x1] -
                S[y1 * W + x0] +
                S[y0 * W + x0];
            const q =
                Q[y1 * W + x1] -
                Q[y0 * W + x1] -
                Q[y1 * W + x0] +
                Q[y0 * W + x0];
            const m = s / n;
            const sd = Math.sqrt(Math.max(0, q / n - m * m));
            data[y * w + x] =
                160 + (48 * (img.data[y * w + x] - m)) / (sd + 12);
        }
    }
    return { data, width: w, height: h };
}

/** Urutan cara olah gambar yang dipakai bergantian di tiap bacaan, hasil uji dengan 4 foto contoh. */
export const SCAN_VARIANTS = [
    "lokal20",
    "lokal35",
    "lokal10",
    "lokal28",
] as const;
export type ScanVariant = (typeof SCAN_VARIANTS)[number];

export function prepare(img: GrayImage, variant: ScanVariant): GrayImage {
    const k = img.width / 640;
    switch (variant) {
        case "lokal28":
            return localContrast(img, Math.round(28 * k));
        case "lokal10":
            return localContrast(img, Math.round(10 * k));
        case "lokal35":
            return localContrast(img, Math.round(35 * k));
        default:
            return localContrast(img, Math.round(20 * k));
    }
}

/** Ubah hasil mesin pembaca menjadi baris-baris kata dengan kotaknya. */
export function linesFromBlocks(
    blocks: Array<{
        paragraphs: Array<{
            lines: Array<{ words: Array<{ text: string; bbox: ScanBox }> }>;
        }>;
    }> | null,
): ScanLine[] {
    const lines: ScanLine[] = [];
    for (const b of blocks ?? []) {
        for (const p of b.paragraphs) {
            for (const l of p.lines) {
                const tokens: ScanLine = [];
                for (const w of l.words) {
                    for (const t of normalizeWords(w.text))
                        tokens.push({ text: t, box: w.bbox });
                }
                if (tokens.length) lines.push(tokens);
            }
        }
    }
    return lines;
}
