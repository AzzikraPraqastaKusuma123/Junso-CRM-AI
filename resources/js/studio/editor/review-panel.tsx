import {
    AlertTriangle,
    CheckCircle2,
    ChevronDown,
    Lightbulb,
    Sparkles,
    Wand2,
} from "lucide-react";
import { useState } from "react";
import type { Clip, ProjectData, ProjectMeta } from "./types";
import { formatTime, transitionFrom } from "./types";

export type FixId =
    | "hook"
    | "cta"
    | "safe"
    | "motion"
    | "reveal"
    | "transisi"
    | "duck"
    | "beats"
    | "align"
    | "skrip"
    | "media"
    | "audio"
    | "seek";

export type ReviewItem = {
    id: string;
    level: "penting" | "saran" | "bagus" | "ide";
    title: string;
    detail: string;
    fix?: FixId;
    fixLabel?: string;
    at?: number;
};

const CTA_WORDS =
    /keranjang|beli|cek|klik|order|pesan|checkout|follow|link|diskon|promo|coba|dapatkan|chat/i;

const words = (s: string) => s.split(/\s+/).filter(Boolean).length;

/**
 * Pemeriksaan siap tayang ala editor profesional, murni aturan tetap tanpa AI dan tanpa token.
 * Patokannya kebiasaan video pendek: hook di 3 detik pertama, gambar berganti tiap beberapa detik,
 * teks sempat terbaca, tidak tertutup tombol TikTok, ada ajakan di akhir, dan ada musik.
 */
export function reviewProject(
    data: ProjectData,
    meta: ProjectMeta | null,
    duration: number,
    vertical: boolean,
    missing: number,
    filled: number,
): { score: number; items: ReviewItem[] } {
    const items: ReviewItem[] = [];
    const hidden = new Set(
        data.tracks.filter((t) => t.hidden).map((t) => t.id),
    );
    const muted = new Set(data.tracks.filter((t) => t.muted).map((t) => t.id));
    const clips = data.clips.filter((c) => !hidden.has(c.trackId));
    const visuals = clips.filter(
        (c) => c.kind === "video" || c.kind === "image" || c.kind === "shape",
    );
    const texts = clips.filter((c) => c.kind === "text" && c.text?.trim());
    const audio = clips.filter(
        (c) => c.kind === "audio" && !muted.has(c.trackId) && c.volume > 0,
    );

    if (clips.length === 0 || duration <= 0) {
        return {
            score: 0,
            items: [
                {
                    id: "kosong",
                    level: "penting",
                    title: "Proyek masih kosong",
                    detail: "Tambahkan video, foto, atau produk dari panel Media dan Produk.",
                    fix: "media",
                    fixLabel: "Buka Media",
                },
            ],
        };
    }

    if (missing > 0)
        items.push({
            id: "hilang",
            level: "penting",
            title: `${missing} file belum ada di laptop ini`,
            detail: "Klip dengan file hilang tampil kosong dan ekspor tidak bisa berjalan.",
            fix: "media",
            fixLabel: "Sambungkan file",
        });

    // Layar hitam: bagian timeline tanpa video, foto, atau latar.
    const spans = visuals
        .map((c) => [c.start, c.start + c.duration] as [number, number])
        .sort((a, b) => a[0] - b[0]);
    const gaps: [number, number][] = [];
    let cursor = 0;
    for (const [a, b] of spans) {
        if (a - cursor > 0.15) gaps.push([cursor, a]);
        cursor = Math.max(cursor, b);
    }
    if (duration - cursor > 0.15) gaps.push([cursor, duration]);
    if (gaps.length > 0)
        items.push({
            id: "hitam",
            level: "penting",
            title:
                gaps.length === 1
                    ? `Layar hitam di ${formatTime(gaps[0][0])}`
                    : `${gaps.length} bagian layar hitam`,
            detail: `Mulai ${formatTime(gaps[0][0])} sampai ${formatTime(gaps[0][1])} tidak ada gambar. Isi dengan video, foto, atau latar warna.`,
            fix: "seek",
            fixLabel: "Lihat",
            at: gaps[0][0],
        });

    // Durasi.
    if (duration < 6)
        items.push({
            id: "durasi",
            level: "saran",
            title: "Video sangat pendek",
            detail: "Di bawah 6 detik pesan sulit tersampaikan. Video pendek yang efektif biasanya 15 sampai 60 detik.",
        });
    else if (duration > 90)
        items.push({
            id: "durasi",
            level: "saran",
            title: `Video ${Math.round(duration)} detik cukup panjang`,
            detail: "Penonton TikTok dan Reels paling sering menonton sampai habis pada video 15 sampai 60 detik. Pertimbangkan memotong bagian yang lambat.",
        });
    else if (duration >= 15 && duration <= 60)
        items.push({
            id: "durasi",
            level: "bagus",
            title: "Durasi pas untuk video pendek",
            detail: `${Math.round(duration)} detik, di rentang 15 sampai 60 detik.`,
        });

    // Hook di awal.
    const hook = texts.find((c) => c.start < 0.5 && words(c.text ?? "") >= 2);
    items.push(
        hook
            ? {
                  id: "hook",
                  level: "bagus",
                  title: "Ada hook di detik pertama",
                  detail: `"${(hook.text ?? "").slice(0, 60)}"`,
              }
            : {
                  id: "hook",
                  level: "penting",
                  title: "Belum ada hook di 3 detik pertama",
                  detail: "Penonton memutuskan lanjut atau geser dalam 1 sampai 3 detik. Tulis masalah atau janji yang bikin penasaran di awal.",
                  fix: "hook",
                  fixLabel: "Tambah teks hook",
              },
    );

    // Ritme: bagian terpanjang tanpa gerakan atau pergantian gambar.
    const moving = (c: Clip) =>
        c.kind === "video" ||
        (c.motion && c.motion !== "none") ||
        (c.keyframes?.length ?? 0) > 1 ||
        c.kind === "shape";
    const cuts = new Set<number>([0, duration]);
    for (const c of [...visuals, ...texts]) {
        cuts.add(Math.round(c.start * 10) / 10);
        cuts.add(Math.round((c.start + c.duration) * 10) / 10);
    }
    const points = [...cuts]
        .filter((p) => p >= 0 && p <= duration)
        .sort((a, b) => a - b);
    let still: [number, number] | null = null;
    for (let i = 0; i < points.length - 1; i++) {
        const a = points[i];
        const b = points[i + 1];
        const mid = (a + b) / 2;
        const active = visuals.filter(
            (c) => c.start <= mid && mid < c.start + c.duration,
        );
        if (active.length === 0 || active.some(moving)) continue;
        if (!still || b - a > still[1] - still[0]) still = [a, b];
    }
    if (still && still[1] - still[0] > 4)
        items.push({
            id: "diam",
            level: "saran",
            title: `Gambar diam ${Math.round(still[1] - still[0])} detik`,
            detail: `Di ${formatTime(still[0])} tidak ada gerakan atau pergantian gambar. Tambah zoom pelan, potongan baru, atau B-roll supaya penonton tidak bosan.`,
            fix: "motion",
            fixLabel: "Beri zoom pelan",
            at: still[0],
        });

    // Teks sempat terbaca: kira-kira 3 kata per detik.
    const fast = texts.filter(
        (c) => c.duration < (words(c.text ?? "") / 3) * 0.8,
    );
    if (fast.length > 0)
        items.push({
            id: "cepat",
            level: "saran",
            title:
                fast.length === 1
                    ? "Teks terlalu cepat dibaca"
                    : `${fast.length} teks terlalu cepat dibaca`,
            detail: `Teks di ${formatTime(fast[0].start)} tampil ${fast[0].duration.toFixed(1)} detik untuk ${words(fast[0].text ?? "")} kata. Perpanjang klipnya atau pendekkan kalimatnya.`,
            fix: "seek",
            fixLabel: "Lihat",
            at: fast[0].start,
        });

    // Area aman TikTok dan Reels: bawah tertutup keterangan, atas tertutup tab.
    if (vertical) {
        const unsafe = texts.filter((c) => c.y > 0.84 || c.y < 0.08);
        if (unsafe.length > 0)
            items.push({
                id: "aman",
                level: "saran",
                title: `${unsafe.length} teks di luar area aman`,
                detail: "Bagian paling bawah tertutup nama akun dan keterangan, bagian paling atas tertutup tab TikTok.",
                fix: "safe",
                fixLabel: "Pindahkan ke area aman",
            });
    }

    // Ajakan di akhir.
    const cta = texts.find(
        (c) =>
            c.start + c.duration >= duration - 6 &&
            CTA_WORDS.test(c.text ?? ""),
    );
    items.push(
        cta
            ? {
                  id: "cta",
                  level: "bagus",
                  title: "Ada ajakan di akhir",
                  detail: `"${(cta.text ?? "").slice(0, 60)}"`,
              }
            : {
                  id: "cta",
                  level: "saran",
                  title: "Belum ada ajakan di akhir",
                  detail: "Tutup dengan ajakan jelas seperti cek keranjang kuning, supaya penonton tahu harus berbuat apa.",
                  fix: "cta",
                  fixLabel: "Tambah ajakan",
              },
    );

    // Musik dan suara.
    const music = audio[0];
    if (!music)
        items.push({
            id: "musik",
            level: "saran",
            title: "Belum ada musik latar",
            detail: "Musik membangun suasana dan menjaga ritme. Pakai musik bebas hak cipta, atau tambahkan musik dari TikTok saat posting.",
            fix: "audio",
            fixLabel: "Buka Audio",
        });
    else {
        items.push({
            id: "musik",
            level: "bagus",
            title: "Ada musik latar",
            detail: "Volume musik akan tercampur sama persis di hasil ekspor.",
        });
        const voices = clips.filter(
            (c) =>
                (c.kind === "video" || c.kind === "audio") &&
                c.id !== music.id &&
                c.trackId !== music.trackId &&
                c.volume > 0 &&
                !muted.has(c.trackId),
        );
        if (voices.length > 0 && !music.duck?.length)
            items.push({
                id: "duck",
                level: "saran",
                title: "Musik bisa menutupi suara bicara",
                detail: "Kecilkan musik otomatis saat ada orang bicara supaya narasi tetap jelas.",
                fix: "duck",
                fixLabel: "Kecilkan otomatis",
            });
    }

    // Skrip dari AI Marketing atau Claude.
    if (meta?.adegan.length && filled < meta.adegan.length && !meta.raw_video)
        items.push({
            id: "adegan",
            level: "saran",
            title: `${meta.adegan.length - filled} adegan belum diisi rekaman`,
            detail: "Video animasi sudah bisa diekspor, tapi rekaman asli produk dan orang biasanya lebih dipercaya penonton.",
            fix: "skrip",
            fixLabel: "Buka Skrip",
        });

    // Ide edit sekali klik.
    const stillPhotos = visuals.filter(
        (c) =>
            c.kind === "image" &&
            (!c.motion || c.motion === "none") &&
            !c.keyframes?.length,
    );
    if (stillPhotos.length > 0)
        items.push({
            id: "ide-gerak",
            level: "ide",
            title: `Hidupkan ${stillPhotos.length} foto diam`,
            detail: "Beri zoom masuk dan keluar bergantian, seperti efek Ken Burns, supaya foto terasa seperti video.",
            fix: "motion",
            fixLabel: "Terapkan",
        });
    const flatTexts = texts.filter(
        (c) =>
            c.reveal !== "word" &&
            (c.text ?? "").length > 15 &&
            c.start + c.duration < duration - 0.05,
    );
    if (flatTexts.length > 0)
        items.push({
            id: "ide-kata",
            level: "ide",
            title: "Teks muncul kata demi kata",
            detail: `${flatTexts.length} teks bisa dibuat muncul per kata dengan kata terbaru berwarna kuning, gaya subtitle yang banyak dipakai kreator.`,
            fix: "reveal",
            fixLabel: "Terapkan",
        });
    const joins = visuals.filter(
        (c) =>
            (!c.transition || c.transition === "none") &&
            transitionFrom(data, { ...c, transition: "fade" }),
    );
    if (joins.length > 0)
        items.push({
            id: "ide-transisi",
            level: "ide",
            title: `Haluskan ${joins.length} sambungan klip`,
            detail: "Tambahkan transisi memudar singkat di sambungan yang masih patah.",
            fix: "transisi",
            fixLabel: "Terapkan",
        });
    if (music && !music.beats?.length)
        items.push({
            id: "ide-ketukan",
            level: "ide",
            title: "Tandai ketukan musik",
            detail: "Tanda ketukan muncul di timeline dan klip menempel pas di ketukan saat digeser.",
            fix: "beats",
            fixLabel: "Tandai",
        });
    const beatAbs = (music?.beats ?? []).map((b) => (music?.start ?? 0) + b);
    const lanes = new Map<string, Clip[]>();
    for (const c of visuals)
        lanes.set(c.trackId, [...(lanes.get(c.trackId) ?? []), c]);
    const lane =
        [...lanes.values()].sort((a, b) => b.length - a.length)[0] ?? [];
    // Hanya potongan yang jatuh selama musik berbunyi yang bisa pas di ketukan.
    const lastBeat = beatAbs.length ? beatAbs[beatAbs.length - 1] + 0.1 : 0;
    const ends = lane
        .sort((a, b) => a.start - b.start)
        .slice(0, -1)
        .map((c) => c.start + c.duration)
        .filter((e) => e <= lastBeat);
    const onBeat =
        ends.length === 0 ||
        ends.every((e) => beatAbs.some((b) => Math.abs(b - e) < 0.06));
    if (music?.beats?.length && lane.length >= 2 && !onBeat)
        items.push({
            id: "ide-pas",
            level: "ide",
            title: "Ganti gambar pas ketukan",
            detail: "Potongan foto dan video dirapikan supaya berganti tepat di ketukan musik.",
            fix: "align",
            fixLabel: "Terapkan",
        });

    const penting = items.filter((i) => i.level === "penting").length;
    const saran = items.filter((i) => i.level === "saran").length;
    return {
        score: Math.max(0, Math.min(100, 100 - penting * 18 - saran * 7)),
        items,
    };
}

const LEVEL_STYLE = {
    penting: { icon: AlertTriangle, tone: "text-danger" },
    saran: { icon: Lightbulb, tone: "text-amber-300" },
    bagus: { icon: CheckCircle2, tone: "text-emerald-400" },
    ide: { icon: Sparkles, tone: "text-brand" },
} as const;

function Item({
    item,
    readOnly,
    onFix,
}: {
    item: ReviewItem;
    readOnly: boolean;
    onFix: (id: FixId, at?: number) => void;
}) {
    const { icon: Icon, tone } = LEVEL_STYLE[item.level];
    return (
        <li className="rounded-lg border border-line bg-panel-2 p-3">
            <div className="flex gap-2.5">
                <Icon className={`mt-0.5 h-4 w-4 shrink-0 ${tone}`} />
                <div className="min-w-0 flex-1">
                    <p className="font-semibold">{item.title}</p>
                    <p className="mt-0.5 text-[11px] leading-relaxed text-muted">
                        {item.detail}
                    </p>
                    {item.fix && (!readOnly || item.fix === "seek") ? (
                        <button
                            type="button"
                            onClick={() => onFix(item.fix as FixId, item.at)}
                            className="mt-2 inline-flex items-center gap-1 rounded-md bg-panel-3 px-2 py-1 text-[11px] font-semibold hover:bg-brand hover:text-black"
                        >
                            <Wand2 className="h-3 w-3" />
                            {item.fixLabel ?? "Perbaiki"}
                        </button>
                    ) : null}
                </div>
            </div>
        </li>
    );
}

export default function ReviewPanel({
    score,
    items,
    readOnly,
    onFix,
}: {
    score: number;
    items: ReviewItem[];
    readOnly: boolean;
    onFix: (id: FixId, at?: number) => void;
}) {
    const [showGood, setShowGood] = useState(false);
    const groups = {
        penting: items.filter((i) => i.level === "penting"),
        saran: items.filter((i) => i.level === "saran"),
        ide: items.filter((i) => i.level === "ide"),
        bagus: items.filter((i) => i.level === "bagus"),
    };
    const label =
        score >= 85
            ? "Siap tayang"
            : score >= 60
              ? "Hampir siap"
              : "Perlu perbaikan";
    const color = score >= 85 ? "#34d399" : score >= 60 ? "#fbbf24" : "#f87171";
    const r = 30;
    const circ = 2 * Math.PI * r;

    return (
        <div className="min-h-0 flex-1 space-y-3 overflow-auto p-3 text-xs">
            <div className="flex items-center gap-3.5 rounded-lg bg-panel-2 p-3.5">
                <svg
                    width="76"
                    height="76"
                    viewBox="0 0 76 76"
                    role="img"
                    aria-label={`Skor siap tayang ${score} dari 100`}
                >
                    <circle
                        cx="38"
                        cy="38"
                        r={r}
                        fill="none"
                        stroke="currentColor"
                        className="text-panel-3"
                        strokeWidth="7"
                    />
                    <circle
                        cx="38"
                        cy="38"
                        r={r}
                        fill="none"
                        stroke={color}
                        strokeWidth="7"
                        strokeLinecap="round"
                        strokeDasharray={`${(score / 100) * circ} ${circ}`}
                        transform="rotate(-90 38 38)"
                    />
                    <text
                        x="38"
                        y="43"
                        textAnchor="middle"
                        className="fill-white text-[17px] font-bold"
                    >
                        {score}
                    </text>
                </svg>
                <div className="min-w-0">
                    <p className="text-sm font-semibold" style={{ color }}>
                        {label}
                    </p>
                    <p className="mt-0.5 text-[11px] leading-relaxed text-muted">
                        Dicek dari kebiasaan video pendek yang ditonton sampai
                        habis. Tanpa AI, tanpa token, dan ikut berubah setiap
                        Anda mengedit.
                    </p>
                </div>
            </div>

            {(["penting", "saran", "ide"] as const).map((key) =>
                groups[key].length > 0 ? (
                    <section key={key}>
                        <p className="mb-1.5 text-[11px] font-semibold tracking-wide text-muted uppercase">
                            {key === "penting"
                                ? "Perlu diperbaiki"
                                : key === "saran"
                                  ? "Saran"
                                  : "Ide edit sekali klik"}
                        </p>
                        <ul className="space-y-1.5">
                            {groups[key].map((item) => (
                                <Item
                                    key={item.id}
                                    item={item}
                                    readOnly={readOnly}
                                    onFix={onFix}
                                />
                            ))}
                        </ul>
                    </section>
                ) : null,
            )}

            {groups.bagus.length > 0 ? (
                <section>
                    <button
                        type="button"
                        onClick={() => setShowGood((v) => !v)}
                        className="flex w-full items-center gap-1.5 text-[11px] font-semibold tracking-wide text-muted uppercase hover:text-white"
                    >
                        Sudah bagus · {groups.bagus.length}
                        <ChevronDown
                            className={`h-3.5 w-3.5 transition-transform ${showGood ? "rotate-180" : ""}`}
                        />
                    </button>
                    {showGood ? (
                        <ul className="mt-1.5 space-y-1.5">
                            {groups.bagus.map((item) => (
                                <Item
                                    key={item.id}
                                    item={item}
                                    readOnly={readOnly}
                                    onFix={onFix}
                                />
                            ))}
                        </ul>
                    ) : null}
                </section>
            ) : null}
        </div>
    );
}
