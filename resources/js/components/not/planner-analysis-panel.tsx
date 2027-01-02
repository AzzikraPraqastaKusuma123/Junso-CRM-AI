import { router } from "@inertiajs/react";
import {
    CalendarPlus,
    LoaderCircle,
    RefreshCw,
    Sparkles,
    TriangleAlert,
} from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { csrfHeaders } from "@/lib/instant-chat";

type PlanCompare = {
    nilai: number;
    sesuai: string[];
    beda: string[];
    catatan: string;
};

type AnalysisResult = {
    ringkasan?: string;
    alasan_performa?: string;
    kelebihan?: string[];
    kekurangan?: string[];
    saran?: string[];
    skor?: number;
    ide_versi_baru?: { judul: string; hook: string; alur: string };
    komentar?: { pertanyaan: string[]; keberatan: string[] };
    rencana_vs_hasil?: PlanCompare;
    saran_jadwal?: string;
};

type Analysis = {
    id: number;
    status: "antre" | "proses" | "selesai" | "gagal" | "perlu_rekaman";
    mode: string | null;
    auto: boolean;
    platform_label: string;
    url: string;
    metrics: Record<string, number | string | null>;
    result: AnalysisResult | null;
    claims: { phrase: string; level: string; reason: string }[];
    error: string | null;
    by: string | null;
    finished_at: string | null;
};

type Payload = {
    analysis: Analysis | null;
    post_link: string | null;
    link_source: string | null;
    can_run: boolean;
    quota_left: number;
};

const LINK_SOURCE: Record<string, string> = {
    upload: "Link terisi otomatis dari Upload Konten.",
    auto: "Link dicocokkan otomatis dengan konten yang tayang di hari yang sama.",
    manual: "Link diisi oleh tim.",
};

const MODE_LABEL: Record<string, string> = {
    video: "AI menonton videonya",
    sampul: "AI melihat sampul dan caption",
    teks: "AI membaca caption dan angka",
};

function fmt(n: unknown): string | null {
    if (typeof n !== "number" || !Number.isFinite(n)) return null;
    return n.toLocaleString("id-ID");
}

function scoreTone(n: number): string {
    if (n >= 75) return "bg-emerald-100 text-emerald-800";
    if (n >= 50) return "bg-amber-100 text-amber-800";
    return "bg-rose-100 text-rose-700";
}

function List({ title, items }: { title: string; items?: string[] }) {
    if (!items || items.length === 0) return null;
    return (
        <div className="space-y-1">
            <p className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                {title}
            </p>
            <ul className="list-disc space-y-0.5 pl-4 text-xs text-text-primary">
                {items.map((t, i) => (
                    <li key={i}>{t}</li>
                ))}
            </ul>
        </div>
    );
}

/** Analisis AI konten yang tayang dari satu Jadwal Konten, dibanding rencananya. */
export function PlannerAnalysisPanel({ itemId }: { itemId: number }) {
    const [data, setData] = useState<Payload | null>(null);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState<{
        tone: "good" | "bad";
        text: string;
    } | null>(null);
    const processing = useRef(false);

    const load = useCallback(async () => {
        try {
            const res = await fetch(
                `/tasks/content-planner/items/${itemId}/analisis`,
                {
                    credentials: "same-origin",
                    headers: { Accept: "application/json" },
                },
            );
            if (res.ok) setData((await res.json()) as Payload);
        } catch {
            // Koneksi putus: panel tetap menampilkan data terakhir.
        }
    }, [itemId]);

    useEffect(() => {
        void load();
    }, [load]);

    const post = async (path: string) => {
        const res = await fetch(
            `/tasks/content-planner/items/${itemId}/${path}`,
            {
                method: "POST",
                credentials: "same-origin",
                headers: { Accept: "application/json", ...csrfHeaders() },
            },
        );
        const body = (await res.json().catch(() => ({}))) as {
            message?: string;
        };
        return { ok: res.ok, body };
    };

    // Selama analisis masih antre atau diproses, jalankan dari layar lalu baca ulang tiap beberapa detik.
    const status = data?.analysis?.status;
    useEffect(() => {
        if (status !== "antre" && status !== "proses") return;
        if (data?.can_run && !processing.current) {
            processing.current = true;
            void post("analisis/proses")
                .catch(() => undefined)
                .finally(() => {
                    processing.current = false;
                    void load();
                });
        }
        const timer = window.setInterval(() => void load(), 6000);
        return () => window.clearInterval(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [status, data?.can_run, load]);

    const run = async () => {
        setBusy(true);
        setMessage(null);
        try {
            const { ok, body } = await post("analisis");
            setMessage({
                tone: ok ? "good" : "bad",
                text: body.message ?? (ok ? "Masuk antrean." : "Gagal."),
            });
            await load();
        } catch {
            setMessage({
                tone: "bad",
                text: "Koneksi terputus. Coba lagi.",
            });
        } finally {
            setBusy(false);
        }
    };

    const makePlan = async () => {
        setBusy(true);
        setMessage(null);
        try {
            const { ok, body } = await post("jadwal-baru");
            setMessage({
                tone: ok ? "good" : "bad",
                text: body.message ?? (ok ? "Draf dibuat." : "Gagal."),
            });
            if (ok) router.reload({ only: ["contentPlanner"] });
        } catch {
            setMessage({
                tone: "bad",
                text: "Koneksi terputus. Coba lagi.",
            });
        } finally {
            setBusy(false);
        }
    };

    if (data === null) {
        return (
            <div className="flex items-center gap-2 rounded-xl border border-border-subtle px-3 py-3 text-xs text-text-muted">
                <LoaderCircle className="h-4 w-4 animate-spin" />
                Memuat analisis AI
            </div>
        );
    }

    const a = data.analysis;
    const r = a?.status === "selesai" ? a.result : null;
    const pending = a?.status === "antre" || a?.status === "proses";
    const m = a?.metrics ?? {};
    const numbers = [
        ["Views", fmt(m.views)],
        ["Suka", fmt(m.likes)],
        ["Komentar", fmt(m.comments)],
        ["Bagikan", fmt(m.shares)],
    ].filter((x): x is [string, string] => x[1] !== null);

    return (
        <section className="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50/40 px-3 py-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="flex items-center gap-1.5 text-sm font-semibold text-navy">
                    <Sparkles className="h-4 w-4" />
                    Analisis AI konten yang tayang
                </p>
                {data.can_run && data.post_link && !pending && (
                    <button
                        type="button"
                        onClick={run}
                        disabled={busy || data.quota_left <= 0}
                        className="inline-flex items-center gap-1 rounded-lg bg-navy px-2.5 py-1.5 text-xs font-semibold text-white hover:opacity-90 disabled:opacity-50"
                    >
                        {busy ? (
                            <LoaderCircle className="h-3.5 w-3.5 animate-spin" />
                        ) : a ? (
                            <RefreshCw className="h-3.5 w-3.5" />
                        ) : (
                            <Sparkles className="h-3.5 w-3.5" />
                        )}
                        {a ? "Analisis ulang" : "Analisis konten ini"}
                    </button>
                )}
            </div>

            {!data.post_link ? (
                <p className="text-xs text-text-secondary">
                    Belum ada link postingan. Link terisi sendiri setelah konten
                    tayang lewat Upload Konten atau cocok dengan konten yang
                    tersinkron. Bisa juga ditempel manual di kolom Link Post.
                </p>
            ) : (
                <p className="text-[11px] text-text-muted">
                    {LINK_SOURCE[data.link_source ?? ""] ??
                        "Link postingan sudah ada."}{" "}
                    Konten dianalisis otomatis 24 jam setelah tayang.
                    {data.can_run &&
                        ` Sisa jatah analisis Anda hari ini ${data.quota_left}.`}
                </p>
            )}

            {message && (
                <p
                    className={`rounded-lg px-2.5 py-1.5 text-xs ${
                        message.tone === "good"
                            ? "bg-emerald-50 text-emerald-800"
                            : "bg-rose-50 text-rose-700"
                    }`}
                >
                    {message.text}
                </p>
            )}

            {pending && (
                <p className="flex items-center gap-2 text-xs text-text-secondary">
                    <LoaderCircle className="h-4 w-4 animate-spin" />
                    AI sedang menganalisis konten. Biasanya selesai kurang dari
                    1 menit.
                </p>
            )}

            {a && (a.status === "gagal" || a.status === "perlu_rekaman") && (
                <p className="flex items-start gap-1.5 text-xs text-rose-700">
                    <TriangleAlert className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    {a.error ?? "Analisis belum berhasil. Coba lagi."}
                </p>
            )}

            {a && r && (
                <div className="space-y-3">
                    <div className="flex flex-wrap items-center gap-2 text-xs">
                        {typeof r.skor === "number" && (
                            <span
                                className={`rounded-full px-2 py-0.5 font-semibold ${scoreTone(r.skor)}`}
                            >
                                Skor konten {r.skor}
                            </span>
                        )}
                        {r.rencana_vs_hasil && (
                            <span
                                className={`rounded-full px-2 py-0.5 font-semibold ${scoreTone(r.rencana_vs_hasil.nilai)}`}
                            >
                                Sesuai rencana {r.rencana_vs_hasil.nilai}
                            </span>
                        )}
                        {numbers.map(([label, value]) => (
                            <span
                                key={label}
                                className="rounded-full bg-white px-2 py-0.5 text-text-secondary"
                            >
                                {label} {value}
                            </span>
                        ))}
                    </div>

                    {r.ringkasan && (
                        <p className="text-xs text-text-primary">
                            {r.ringkasan}
                        </p>
                    )}
                    {r.alasan_performa && (
                        <p className="text-xs text-text-secondary">
                            {r.alasan_performa}
                        </p>
                    )}

                    {r.rencana_vs_hasil && (
                        <div className="space-y-2 rounded-lg bg-white px-2.5 py-2">
                            <p className="text-xs font-semibold text-navy">
                                Rencana dibanding hasil
                            </p>
                            <List
                                title="Sesuai rencana"
                                items={r.rencana_vs_hasil.sesuai}
                            />
                            <List
                                title="Berbeda dari rencana"
                                items={r.rencana_vs_hasil.beda}
                            />
                            {r.rencana_vs_hasil.catatan && (
                                <p className="text-xs text-text-secondary">
                                    {r.rencana_vs_hasil.catatan}
                                </p>
                            )}
                        </div>
                    )}

                    <div className="grid gap-3 sm:grid-cols-2">
                        <List title="Kelebihan" items={r.kelebihan} />
                        <List title="Kekurangan" items={r.kekurangan} />
                    </div>
                    <List title="Saran AI" items={r.saran} />
                    {r.saran_jadwal && (
                        <p className="text-xs text-text-primary">
                            <span className="font-semibold">
                                Jam tayang berikutnya:{" "}
                            </span>
                            {r.saran_jadwal}
                        </p>
                    )}
                    <List
                        title="Pertanyaan penonton"
                        items={r.komentar?.pertanyaan}
                    />

                    {r.ide_versi_baru?.judul && (
                        <div className="space-y-1 rounded-lg bg-white px-2.5 py-2">
                            <p className="text-xs font-semibold text-navy">
                                Ide konten berikutnya: {r.ide_versi_baru.judul}
                            </p>
                            {r.ide_versi_baru.hook && (
                                <p className="text-xs text-text-primary">
                                    Hook: {r.ide_versi_baru.hook}
                                </p>
                            )}
                            {r.ide_versi_baru.alur && (
                                <p className="text-xs whitespace-pre-line text-text-secondary">
                                    {r.ide_versi_baru.alur}
                                </p>
                            )}
                            {data.can_run && (
                                <button
                                    type="button"
                                    onClick={makePlan}
                                    disabled={busy}
                                    className="mt-1 inline-flex items-center gap-1 rounded-lg border border-navy px-2.5 py-1.5 text-xs font-semibold text-navy hover:bg-navy/5 disabled:opacity-50"
                                >
                                    <CalendarPlus className="h-3.5 w-3.5" />
                                    Jadikan jadwal baru
                                </button>
                            )}
                        </div>
                    )}

                    {a.claims.length > 0 && (
                        <p className="text-[11px] text-amber-800">
                            Kata yang perlu dicek sebelum dipakai:{" "}
                            {a.claims.map((c) => c.phrase).join(", ")}
                        </p>
                    )}
                    <p className="text-[11px] text-text-muted">
                        {a.platform_label}
                        {a.mode && MODE_LABEL[a.mode]
                            ? ` · ${MODE_LABEL[a.mode]}`
                            : ""}
                        {a.by ? ` · ${a.by}` : ""}
                        {a.finished_at ? ` · ${a.finished_at}` : ""}
                    </p>
                </div>
            )}
        </section>
    );
}
