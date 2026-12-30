import {
    BarChart3,
    Check,
    CheckCircle2,
    ChevronDown,
    CircleAlert,
    Clapperboard,
    Copy,
    ExternalLink,
    Lightbulb,
    MessageSquareQuote,
    RotateCcw,
    ShieldAlert,
    ShieldCheck,
    TriangleAlert,
    XCircle,
} from "lucide-react";
import { useState } from "react";
import type { ReactNode } from "react";
import type { Claim, ClaimStatus, Konten, Step } from "./shared";
import { Callout } from "./shared";

const CLAIM_STYLE: Record<
    ClaimStatus,
    { label: string; cls: string; icon: ReactNode }
> = {
    valid: {
        label: "Valid",
        cls: "border-emerald-200 bg-emerald-50 text-emerald-700",
        icon: <CheckCircle2 className="h-3.5 w-3.5" />,
    },
    perlu_cek: {
        label: "Perlu dicek",
        cls: "border-amber-200 bg-amber-50 text-amber-800",
        icon: <CircleAlert className="h-3.5 w-3.5" />,
    },
    ditolak: {
        label: "Ditolak",
        cls: "border-rose-200 bg-rose-50 text-rose-700",
        icon: <XCircle className="h-3.5 w-3.5" />,
    },
};

export function ClaimPill({ status }: { status: ClaimStatus }) {
    const s = CLAIM_STYLE[status];

    return (
        <span
            className={`inline-flex shrink-0 items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-semibold ${s.cls}`}
        >
            {s.icon}
            {s.label}
        </span>
    );
}

function Summary({ text }: { text?: string }) {
    if (!text) {
        return null;
    }

    return (
        <p className="rounded-xl bg-surface-muted/60 px-3 py-2 text-[13px] leading-relaxed text-text-primary">
            {text}
        </p>
    );
}

function Field({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div>
            <p className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                {label}
            </p>
            <div className="mt-0.5 text-[13px] leading-relaxed text-text-primary">
                {children}
            </div>
        </div>
    );
}

function CopyButton({ text, label }: { text: string; label: string }) {
    const [done, setDone] = useState(false);

    return (
        <button
            type="button"
            onClick={() => {
                void navigator.clipboard?.writeText(text).then(() => {
                    setDone(true);
                    window.setTimeout(() => setDone(false), 1600);
                });
            }}
            className="inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[11px] font-semibold text-text-primary hover:border-navy/40"
        >
            {done ? (
                <Check className="h-3.5 w-3.5 text-emerald-600" />
            ) : (
                <Copy className="h-3.5 w-3.5" />
            )}
            {done ? "Tersalin" : label}
        </button>
    );
}

// ---------------------------------------------------------------------
// Raka
// ---------------------------------------------------------------------

export function RakaResult({ step, cleo }: { step: Step; cleo: Step | null }) {
    const ideas = step.output?.ide ?? [];
    const passed = cleo?.output?.ide_lolos ?? null;
    const video = step.output?.analisis_video ?? null;

    return (
        <div className="space-y-3">
            <Summary text={step.output?.ringkasan} />

            {video ? (
                <section className="space-y-3 rounded-[10px] border border-indigo-200/80 bg-indigo-50/35 p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex items-center gap-2">
                            <span className="inline-flex items-center gap-1 rounded-lg bg-navy px-2 py-0.5 text-[11px] font-semibold text-white">
                                <Clapperboard className="h-3.5 w-3.5" />
                                Hasil Bedah Video
                            </span>
                            <span className="text-xs font-semibold text-text-primary">
                                Evaluasi Raka dari video yang diupload
                            </span>
                        </div>
                        <span
                            className={`rounded-full border px-2.5 py-0.5 text-xs font-bold ${
                                video.skor_awal >= 75
                                    ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                    : video.skor_awal >= 55
                                      ? "border-amber-200 bg-amber-50 text-amber-800"
                                      : "border-rose-200 bg-rose-50 text-rose-700"
                            }`}
                        >
                            Skor awal: {video.skor_awal}/100
                        </span>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div className="rounded-xl border border-border-subtle bg-surface p-3 sm:col-span-2">
                            <Field label="Apa yang ada di video">
                                {video.ringkasan_isi}
                            </Field>
                        </div>
                        <div className="rounded-xl border border-border-subtle bg-surface p-3">
                            <Field label="Evaluasi hook 3 detik pertama">
                                {video.hook_3_detik}
                            </Field>
                        </div>
                        <div className="rounded-xl border border-border-subtle bg-surface p-3">
                            <Field label="Visual, audio & pacing">
                                {video.kualitas_produksi}
                            </Field>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        {video.kekuatan.length > 0 ? (
                            <div className="rounded-xl border border-emerald-200 bg-emerald-50/70 p-3">
                                <p className="text-[11px] font-semibold tracking-wide text-emerald-800 uppercase">
                                    Yang sudah bagus
                                </p>
                                <ul className="mt-1.5 space-y-1 text-xs text-emerald-950">
                                    {video.kekuatan.map((item, idx) => (
                                        <li
                                            key={idx}
                                            className="flex items-start gap-1.5"
                                        >
                                            <CheckCircle2 className="mt-0.5 h-3.5 w-3.5 shrink-0 text-emerald-600" />
                                            <span>{item}</span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ) : null}
                        {video.kelemahan.length > 0 ? (
                            <div className="rounded-xl border border-amber-200 bg-amber-50/70 p-3">
                                <p className="text-[11px] font-semibold tracking-wide text-amber-900 uppercase">
                                    Bagian lemah / perlu diperbaiki
                                </p>
                                <ul className="mt-1.5 space-y-1 text-xs text-amber-950">
                                    {video.kelemahan.map((item, idx) => (
                                        <li
                                            key={idx}
                                            className="flex items-start gap-1.5"
                                        >
                                            <CircleAlert className="mt-0.5 h-3.5 w-3.5 shrink-0 text-amber-700" />
                                            <span>{item}</span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ) : null}
                    </div>

                    {video.saran_perbaikan.length > 0 ? (
                        <div className="rounded-xl border border-border-subtle bg-surface p-3">
                            <p className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                                Langkah edit & perbaikan sebelum tayang
                            </p>
                            <ol className="mt-1.5 list-decimal space-y-1 pl-4 text-xs text-text-primary">
                                {video.saran_perbaikan.map((s, idx) => (
                                    <li key={idx}>{s}</li>
                                ))}
                            </ol>
                        </div>
                    ) : null}

                    {video.klaim_terdeteksi.length > 0 ? (
                        <div className="rounded-xl border border-border-subtle bg-surface p-3">
                            <Field label="Klaim yang terucap / tertulis di video">
                                <div className="mt-1 flex flex-wrap gap-1.5">
                                    {video.klaim_terdeteksi.map((c, idx) => (
                                        <span
                                            key={idx}
                                            className="rounded-lg border border-indigo-200 bg-indigo-50/70 px-2 py-0.5 text-xs text-text-primary"
                                        >
                                            {c}
                                        </span>
                                    ))}
                                </div>
                            </Field>
                        </div>
                    ) : null}

                    {video.evaluasi_konversi ? (
                        <div className="space-y-2.5 rounded-xl border border-rose-200/80 bg-surface p-3.5">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="inline-flex items-center gap-1.5 text-xs font-bold text-rose-900">
                                    <BarChart3 className="h-3.5 w-3.5 text-rose-700" />
                                    Audit Objective: Conversion dari Video
                                </span>
                                <span
                                    className={`rounded-full border px-2.5 py-0.5 text-xs font-bold ${
                                        video.evaluasi_konversi
                                            .skor_kesiapan_konversi >= 75
                                            ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                            : video.evaluasi_konversi
                                                    .skor_kesiapan_konversi >=
                                                55
                                              ? "border-amber-200 bg-amber-50 text-amber-800"
                                              : "border-rose-200 bg-rose-50 text-rose-700"
                                    }`}
                                >
                                    Kesiapan konversi:{" "}
                                    {
                                        video.evaluasi_konversi
                                            .skor_kesiapan_konversi
                                    }
                                    /100
                                </span>
                            </div>

                            <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                                <div className="rounded-lg bg-surface-muted/50 p-2.5">
                                    <Field label="Tujuan tindakan nyata">
                                        {
                                            video.evaluasi_konversi
                                                .tujuan_tindakan
                                        }
                                    </Field>
                                </div>
                                <div className="rounded-lg bg-surface-muted/50 p-2.5">
                                    <Field label="Evaluasi CTA &amp; alur konversi (Bio / Landing Page)">
                                        {
                                            video.evaluasi_konversi
                                                .evaluasi_cta_dan_alur
                                        }
                                    </Field>
                                </div>
                            </div>

                            {video.evaluasi_konversi.rekomendasi_kpi_konversi
                                .length > 0 ? (
                                <div>
                                    <p className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                                        Rekomendasi Optimasi KPI Conversion
                                        (Link Clicks · LPV · CVR · CPA · ROAS ·
                                        CTR)
                                    </p>
                                    <ul className="mt-1 list-disc space-y-1 pl-4 text-xs text-text-primary">
                                        {video.evaluasi_konversi.rekomendasi_kpi_konversi.map(
                                            (rec, idx) => (
                                                <li key={idx}>{rec}</li>
                                            ),
                                        )}
                                    </ul>
                                </div>
                            ) : null}
                        </div>
                    ) : null}
                </section>
            ) : null}

            <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                {ideas.map((idea) => {
                    const verdict =
                        passed === null
                            ? null
                            : passed.includes(idea.id)
                              ? "lolos"
                              : "dibuang";

                    return (
                        <article
                            key={idea.id}
                            className={`space-y-2.5 rounded-[10px] border p-3.5 ${
                                verdict === "dibuang"
                                    ? "border-rose-200 bg-rose-50/40"
                                    : "border-border-subtle bg-surface"
                            }`}
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div className="flex min-w-0 items-start gap-2">
                                    <span className="rounded-md bg-sky-100 px-1.5 py-0.5 text-[11px] font-bold text-sky-800">
                                        {idea.id}
                                    </span>
                                    <h3 className="text-sm leading-snug font-semibold text-text-primary">
                                        {idea.judul}
                                    </h3>
                                </div>
                                {verdict === "lolos" ? (
                                    <span className="shrink-0 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">
                                        Lolos cek klaim
                                    </span>
                                ) : verdict === "dibuang" ? (
                                    <span className="shrink-0 rounded-full bg-rose-100 px-2 py-0.5 text-[11px] font-semibold text-rose-700">
                                        Dibuang Cleo
                                    </span>
                                ) : null}
                            </div>
                            <p className="rounded-xl border-l-4 border-sky-300 bg-sky-50/60 px-3 py-2 text-[13px] text-text-primary italic">
                                “{idea.hook}”
                            </p>
                            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                <Field label="Sudut cerita">{idea.angle}</Field>
                                <Field label="Untuk siapa">
                                    {idea.target_audiens}
                                </Field>
                                <Field label="Format">{idea.format}</Field>
                                <Field label="Kenapa ide ini">
                                    {idea.alasan_data}
                                </Field>
                            </div>
                            {idea.klaim_utama.length > 0 ? (
                                <Field label="Klaim yang akan dipakai">
                                    <div className="mt-1 flex flex-wrap gap-1.5">
                                        {idea.klaim_utama.map((c) => (
                                            <span
                                                key={c}
                                                className="rounded-lg border border-border-subtle bg-surface-muted/60 px-2 py-0.5 text-xs"
                                            >
                                                {c}
                                            </span>
                                        ))}
                                    </div>
                                </Field>
                            ) : null}
                        </article>
                    );
                })}
            </div>
        </div>
    );
}

// ---------------------------------------------------------------------
// Cleo
// ---------------------------------------------------------------------

export function CleoResult({ step, raka }: { step: Step; raka: Step | null }) {
    const out = step.output ?? {};
    const claims = out.klaim ?? [];
    const ideas = raka?.output?.ide ?? [];
    const [showResearch, setShowResearch] = useState(false);
    const count = (s: ClaimStatus) =>
        claims.filter((c) => c.status === s).length;
    const ideaTitle = (id: string) =>
        id === "VIDEO"
            ? "Klaim yang terdengar / tampil di video"
            : (ideas.find((i) => i.id === id)?.judul ?? id);
    const groups = Array.from(new Set(claims.map((c) => c.ide_id)));

    return (
        <div className="space-y-3">
            <Summary text={out.ringkasan} />
            <div className="flex flex-wrap gap-2">
                {(["valid", "perlu_cek", "ditolak"] as ClaimStatus[]).map(
                    (s) => (
                        <span
                            key={s}
                            className={`inline-flex items-center gap-1.5 rounded-xl border px-3 py-1.5 text-xs font-semibold ${CLAIM_STYLE[s].cls}`}
                        >
                            {CLAIM_STYLE[s].icon}
                            {count(s)} {CLAIM_STYLE[s].label.toLowerCase()}
                        </span>
                    ),
                )}
            </div>

            {out.tanpa_data_resmi ? (
                <Callout
                    tone="warning"
                    icon={<TriangleAlert className="h-4 w-4" />}
                >
                    Data klaim resmi produk belum diisi, jadi klaim paling
                    tinggi berstatus <b>perlu dicek</b>. Isi data klaim di
                    Profil Brand dan Klaim supaya Cleo bisa memberi status
                    valid.
                </Callout>
            ) : null}

            <div className="space-y-3">
                {groups.map((id) => (
                    <section
                        key={id}
                        className="rounded-[10px] border border-border-subtle bg-surface"
                    >
                        <header className="flex items-center gap-2 border-b border-border-subtle px-3.5 py-2">
                            <span className="rounded-md bg-sky-100 px-1.5 py-0.5 text-[11px] font-bold text-sky-800">
                                {id}
                            </span>
                            <p className="truncate text-[13px] font-semibold text-text-primary">
                                {ideaTitle(id)}
                            </p>
                        </header>
                        <ul className="divide-y divide-border-subtle">
                            {claims
                                .filter((c) => c.ide_id === id)
                                .map((c: Claim, i) => (
                                    <li
                                        key={`${c.klaim}-${i}`}
                                        className="space-y-1 px-3.5 py-2.5"
                                    >
                                        <div className="flex flex-wrap items-start justify-between gap-2">
                                            <p className="text-[13px] font-medium text-text-primary">
                                                {c.klaim}
                                            </p>
                                            <ClaimPill status={c.status} />
                                        </div>
                                        <p className="text-xs text-text-muted">
                                            {c.alasan}
                                        </p>
                                        {c.sumber &&
                                        c.sumber.toLowerCase() !==
                                            "tidak ada" ? (
                                            <p className="text-[11px] break-words text-text-muted">
                                                Sumber: {c.sumber}
                                            </p>
                                        ) : null}
                                    </li>
                                ))}
                        </ul>
                    </section>
                ))}
            </div>

            {(out.ide_dibuang ?? []).length > 0 ? (
                <Callout tone="danger" icon={<XCircle className="h-4 w-4" />}>
                    <p className="font-semibold">Ide yang dibuang</p>
                    <ul className="mt-1 space-y-0.5">
                        {(out.ide_dibuang ?? []).map((d) => (
                            <li key={d.ide_id}>
                                {d.ide_id} {d.judul}: {d.alasan}
                            </li>
                        ))}
                    </ul>
                </Callout>
            ) : null}

            {step.sources.length > 0 || out.riset ? (
                <div className="rounded-[10px] border border-border-subtle p-3">
                    <button
                        type="button"
                        onClick={() => setShowResearch((v) => !v)}
                        className="flex w-full items-center justify-between gap-2 text-left text-[13px] font-semibold text-text-primary"
                    >
                        Sumber riset internet · {step.sources.length}
                        <ChevronDown
                            className={`h-4 w-4 transition ${showResearch ? "rotate-180" : ""}`}
                        />
                    </button>
                    {showResearch ? (
                        <div className="mt-2 space-y-2">
                            {out.riset ? (
                                <p className="text-xs leading-relaxed whitespace-pre-line text-text-muted">
                                    {out.riset}
                                </p>
                            ) : null}
                            <ul className="space-y-1">
                                {step.sources.map((s) => (
                                    <li key={s.uri}>
                                        <a
                                            href={s.uri}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="inline-flex max-w-full items-start gap-1 text-xs font-medium break-all text-navy hover:underline"
                                        >
                                            <ExternalLink className="mt-0.5 h-3 w-3 shrink-0" />
                                            <span>{s.title || s.uri}</span>
                                        </a>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

// ---------------------------------------------------------------------
// Nara
// ---------------------------------------------------------------------

function ScriptCard({ konten, claims }: { konten: Konten; claims: Claim[] }) {
    const statusOf = (text: string): ClaimStatus | null =>
        claims.find(
            (c) => c.klaim.toLowerCase().trim() === text.toLowerCase().trim(),
        )?.status ?? null;
    const fullScript = [
        `Judul: ${konten.judul}`,
        `Hook: ${konten.hook}`,
        ...konten.adegan.map(
            (s) =>
                `[${s.waktu}] Visual: ${s.visual} | Naskah: ${s.naskah} | Teks layar: ${s.teks_layar}`,
        ),
        `CTA: ${konten.cta}`,
        "",
        konten.caption,
        konten.hashtag.join(" "),
    ].join("\n");

    return (
        <article className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
            <header className="flex flex-wrap items-start justify-between gap-2 border-b border-border-subtle bg-violet-50/50 px-3.5 py-2.5">
                <div className="min-w-0">
                    <p className="flex items-center gap-1.5 text-[11px] font-semibold text-violet-800">
                        <Clapperboard className="h-3.5 w-3.5" />
                        {konten.ide_id} · {konten.platform} ·{" "}
                        {konten.durasi_detik} detik
                    </p>
                    <h3 className="mt-0.5 text-sm font-semibold text-text-primary">
                        {konten.judul}
                    </h3>
                </div>
                <CopyButton text={fullScript} label="Salin skrip" />
            </header>

            <div className="space-y-3 p-3.5">
                <div>
                    <p className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                        Hook 3 detik pertama
                    </p>
                    <p className="mt-1 flex items-start gap-2 rounded-xl border-l-4 border-violet-300 bg-violet-50/60 px-3 py-2 text-sm font-medium text-text-primary">
                        <MessageSquareQuote className="mt-0.5 h-4 w-4 shrink-0 text-violet-700" />
                        {konten.hook}
                    </p>
                </div>

                <div>
                    <p className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                        Adegan dan arahan gambar
                    </p>
                    <ol className="mt-1.5 space-y-2">
                        {konten.adegan.map((s, i) => (
                            <li
                                key={`${s.waktu}-${i}`}
                                className="grid grid-cols-1 gap-2 rounded-xl border border-border-subtle p-2.5 md:grid-cols-[6.5rem_1fr_1fr]"
                            >
                                <span className="h-fit w-fit rounded-md bg-surface-muted px-2 py-0.5 text-[11px] font-semibold text-text-primary tabular-nums">
                                    {s.waktu}
                                </span>
                                <div>
                                    <p className="text-[11px] font-semibold text-text-muted">
                                        Visual
                                    </p>
                                    <p className="text-[13px] text-text-primary">
                                        {s.visual}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[11px] font-semibold text-text-muted">
                                        Naskah
                                    </p>
                                    <p className="text-[13px] text-text-primary">
                                        {s.naskah}
                                    </p>
                                    {s.teks_layar ? (
                                        <p className="mt-1 inline-block rounded-md bg-slate-900 px-2 py-0.5 text-[11px] font-semibold text-white">
                                            {s.teks_layar}
                                        </p>
                                    ) : null}
                                </div>
                            </li>
                        ))}
                    </ol>
                </div>

                <Field label="Ajakan atau CTA">{konten.cta}</Field>

                <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                    <div className="flex items-center justify-between gap-2">
                        <p className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                            Caption
                        </p>
                        <CopyButton
                            text={`${konten.caption}\n\n${konten.hashtag.join(" ")}`}
                            label="Salin caption"
                        />
                    </div>
                    <p className="mt-1 text-[13px] leading-relaxed whitespace-pre-line text-text-primary">
                        {konten.caption}
                    </p>
                    <div className="mt-2 flex flex-wrap gap-1.5">
                        {konten.hashtag.map((h) => (
                            <span
                                key={h}
                                className="rounded-md bg-navy/[0.06] px-1.5 py-0.5 text-xs font-medium text-navy"
                            >
                                {h}
                            </span>
                        ))}
                    </div>
                </div>

                {konten.klaim_dipakai.length > 0 ? (
                    <Field label="Klaim yang dipakai">
                        <ul className="mt-1 space-y-1">
                            {konten.klaim_dipakai.map((c) => {
                                const st = statusOf(c);

                                return (
                                    <li
                                        key={c}
                                        className="flex flex-wrap items-center gap-2"
                                    >
                                        {st ? <ClaimPill status={st} /> : null}
                                        <span>{c}</span>
                                    </li>
                                );
                            })}
                        </ul>
                    </Field>
                ) : null}
            </div>
        </article>
    );
}

export function NaraResult({ step, cleo }: { step: Step; cleo: Step | null }) {
    const content = step.output?.konten ?? [];
    const claims = cleo?.output?.klaim ?? [];

    return (
        <div className="space-y-3">
            {step.feedback ? (
                <Callout
                    tone="warning"
                    icon={<RotateCcw className="h-4 w-4" />}
                >
                    <p className="font-semibold">
                        Versi ini memperbaiki catatan berikut
                    </p>
                    <ul className="mt-1 list-disc space-y-0.5 pl-4">
                        {step.feedback.split("\n").map((line, i) => (
                            <li key={i}>{line}</li>
                        ))}
                    </ul>
                </Callout>
            ) : null}
            <Summary text={step.output?.ringkasan} />
            {content.map((k) => (
                <ScriptCard
                    key={`${k.ide_id}-${k.judul}`}
                    konten={k}
                    claims={claims}
                />
            ))}
        </div>
    );
}

// ---------------------------------------------------------------------
// Tara
// ---------------------------------------------------------------------

export function TaraResult({ step }: { step: Step }) {
    const out = step.output ?? {};
    const score = out.skor ?? step.score ?? 0;
    const limit = out.batas ?? 80;
    const passed = score >= limit;

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-4 rounded-[10px] border border-border-subtle p-4">
                <div className="text-center">
                    <p
                        className={`text-[26px] font-semibold tabular-nums ${passed ? "text-emerald-600" : "text-amber-600"}`}
                    >
                        {score}
                    </p>
                    <p className="text-[11px] text-text-muted">dari 100</p>
                </div>
                <div className="min-w-[12rem] flex-1 space-y-1.5">
                    <div className="relative h-2.5 rounded-full bg-surface-muted">
                        <div
                            className={`h-2.5 rounded-full ${passed ? "bg-emerald-500" : "bg-amber-500"}`}
                            style={{ width: `${Math.min(100, score)}%` }}
                        />
                        <span
                            className="absolute -top-1 h-4.5 w-0.5 bg-slate-700"
                            style={{ left: `${limit}%` }}
                            aria-hidden
                        />
                    </div>
                    <p className="text-xs text-text-muted">
                        Garis hitam adalah batas lolos {limit}.{" "}
                        {passed ? (
                            <b className="text-emerald-700">Siap diproduksi.</b>
                        ) : (
                            <b className="text-amber-700">
                                Dikembalikan ke Nara untuk direvisi.
                            </b>
                        )}
                    </p>
                </div>
            </div>
            <Summary text={out.ringkasan} />
            {(out.per_konten ?? []).map((r) => (
                <section
                    key={r.ide_id}
                    className="space-y-2 rounded-[10px] border border-border-subtle p-3.5"
                >
                    <div className="flex items-center justify-between gap-2">
                        <p className="text-[13px] font-semibold text-text-primary">
                            Konten {r.ide_id}
                        </p>
                        <span
                            className={`rounded-full px-2 py-0.5 text-xs font-bold tabular-nums ${r.skor >= limit ? "bg-emerald-50 text-emerald-700" : "bg-amber-50 text-amber-800"}`}
                        >
                            Skor {r.skor}
                        </span>
                    </div>
                    {r.kekuatan.length > 0 ? (
                        <ul className="space-y-1">
                            {r.kekuatan.map((k) => (
                                <li
                                    key={k}
                                    className="flex items-start gap-1.5 text-[13px] text-text-primary"
                                >
                                    <Check className="mt-0.5 h-3.5 w-3.5 shrink-0 text-emerald-600" />
                                    {k}
                                </li>
                            ))}
                        </ul>
                    ) : null}
                    {r.masalah.length > 0 ? (
                        <ul className="space-y-1.5">
                            {r.masalah.map((m, i) => (
                                <li
                                    key={i}
                                    className="rounded-xl bg-amber-50/70 px-3 py-2 text-[13px]"
                                >
                                    <p className="font-semibold text-amber-900">
                                        {m.bagian}: {m.masalah}
                                    </p>
                                    {m.saran ? (
                                        <p className="mt-0.5 text-xs text-amber-900/80">
                                            Saran: {m.saran}
                                        </p>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    ) : null}
                </section>
            ))}
        </div>
    );
}

// ---------------------------------------------------------------------
// Ari
// ---------------------------------------------------------------------

const LEVEL: Record<string, { label: string; cls: string }> = {
    tinggi: {
        label: "Wajib diperbaiki",
        cls: "border-rose-200 bg-rose-50 text-rose-700",
    },
    sedang: {
        label: "Perlu bukti",
        cls: "border-amber-200 bg-amber-50 text-amber-800",
    },
    rendah: {
        label: "Saran",
        cls: "border-slate-200 bg-slate-50 text-slate-700",
    },
};

export function AriResult({ step }: { step: Step }) {
    const out = step.output ?? {};
    const findings = out.temuan ?? [];
    const order = ["tinggi", "sedang", "rendah"];
    const sorted = [...findings].sort(
        (a, b) => order.indexOf(a.tingkat) - order.indexOf(b.tingkat),
    );

    return (
        <div className="space-y-3">
            {step.passed ? (
                <Callout
                    tone="success"
                    icon={<ShieldCheck className="h-4 w-4" />}
                >
                    <b>Lolos audit.</b> Tidak ada temuan yang wajib diperbaiki.
                    {out.perlu_review_manusia
                        ? " Ada bagian yang tetap perlu dicek manusia sebelum tayang."
                        : ""}
                </Callout>
            ) : (
                <Callout
                    tone="danger"
                    icon={<ShieldAlert className="h-4 w-4" />}
                >
                    <b>Belum lolos.</b> Temuan wajib diperbaiki dikirim ke Nara
                    sebagai catatan revisi.
                </Callout>
            )}
            <Summary text={out.ringkasan} />

            {(out.klaim_perlu_cek_dipakai ?? []).length > 0 ? (
                <Callout
                    tone="warning"
                    icon={<CircleAlert className="h-4 w-4" />}
                >
                    <p className="font-semibold">
                        Klaim yang perlu dicek manusia sebelum tayang
                    </p>
                    <ul className="mt-1 list-disc pl-4">
                        {(out.klaim_perlu_cek_dipakai ?? []).map((c) => (
                            <li key={c}>{c}</li>
                        ))}
                    </ul>
                </Callout>
            ) : null}

            {sorted.length === 0 ? (
                <p className="rounded-xl border border-dashed border-border-subtle px-3 py-4 text-center text-xs text-text-muted">
                    Tidak ada temuan.
                </p>
            ) : (
                <ul className="space-y-2">
                    {sorted.map((f, i) => (
                        <li
                            key={i}
                            className="rounded-[10px] border border-border-subtle p-3"
                        >
                            <div className="flex flex-wrap items-center gap-1.5">
                                <span
                                    className={`rounded-full border px-2 py-0.5 text-[11px] font-semibold ${LEVEL[f.tingkat]?.cls ?? LEVEL.rendah.cls}`}
                                >
                                    {LEVEL[f.tingkat]?.label ?? f.tingkat}
                                </span>
                                {f.ide_id !== "-" ? (
                                    <span className="text-[11px] font-semibold text-text-muted">
                                        Konten {f.ide_id}
                                    </span>
                                ) : null}
                                {f.bagian ? (
                                    <span className="text-[11px] text-text-muted">
                                        · {f.bagian}
                                    </span>
                                ) : null}
                                <span className="ml-auto text-[10px] font-semibold tracking-wide text-text-muted uppercase">
                                    {f.oleh === "sistem"
                                        ? "Cek otomatis"
                                        : "Ari"}
                                </span>
                            </div>
                            <p className="mt-1 text-[13px] text-text-primary">
                                {f.temuan}
                            </p>
                            {f.saran ? (
                                <p className="mt-0.5 text-xs text-text-muted">
                                    Saran: {f.saran}
                                </p>
                            ) : null}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

export function EmptyResult({ text }: { text: string }) {
    return (
        <div className="flex flex-col items-center gap-2 rounded-[10px] border border-dashed border-border-subtle px-4 py-8 text-center">
            <Lightbulb className="h-6 w-6 text-text-muted" />
            <p className="max-w-sm text-xs text-text-muted">{text}</p>
        </div>
    );
}
