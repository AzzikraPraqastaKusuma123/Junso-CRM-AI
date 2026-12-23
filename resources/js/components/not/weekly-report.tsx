import { ArrowDownRight, ArrowUpRight, ChevronLeft, ChevronRight, Download, ExternalLink, Loader2, Sparkles, ThumbsDown, ThumbsUp } from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { readXsrf } from "@/components/agents/agent-shell";
import { PlatformGlyph } from "@/components/not/upload-preview";
import type { PlatformKey } from "@/components/not/upload-shared";
import { btn } from "@/components/ui";

type Totals = { posts: number; views: number | null; likes: number | null; comments: number | null; shares: number | null; engagement_pct: number | null };
type Post = { id: string; platform: PlatformKey; title: string; url: string | null; date: string; day: string; time: string; views: number | null; likes: number | null; comments: number | null; shares: number | null; engagement_pct: number | null };
type Note = { summary: string; reasons: string[]; suggestions: string[]; engine: "ai" | "aturan"; created_at: string };
type Report = {
    week: string;
    from: string;
    to: string;
    is_current: boolean;
    can_next: boolean;
    platforms: { key: PlatformKey; label: string; totals: Totals; previous: Totals; top: Post[]; bottom: Post[] }[];
    posts: Post[];
    note: Note | null;
};

const nf = new Intl.NumberFormat("id-ID");
const num = (n: number | null) => (n === null ? "Belum tersedia" : nf.format(n));
const shortDate = (s: string) => new Date(`${s}T00:00:00+07:00`).toLocaleDateString("id-ID", { day: "numeric", month: "short", year: "numeric", timeZone: "Asia/Jakarta" });
const shift = (iso: string, days: number) => {
    const d = new Date(`${iso}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + days);
    return d.toISOString().slice(0, 10);
};

/** Laporan konten mingguan: terbaik dan terlemah per platform, catatan AI, unduh Excel. */
export function WeeklyReport() {
    const [week, setWeek] = useState<string | null>(null);
    const [data, setData] = useState<Report | null>(null);
    const [loading, setLoading] = useState(true);
    const [noting, setNoting] = useState(false);
    const [error, setError] = useState("");

    const load = useCallback(async () => {
        setLoading(true);
        setError("");
        try {
            const res = await fetch(`/agen/upload/report${week ? `?week=${week}` : ""}`, { credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } });
            const d = (await res.json().catch(() => ({}))) as Report & { message?: string };
            if (!res.ok) setError(d.message ?? "Laporan mingguan belum bisa dimuat.");
            else setData(d);
        } catch {
            setError("Laporan mingguan belum bisa dimuat. Periksa koneksi lalu coba lagi.");
        } finally {
            setLoading(false);
        }
    }, [week]);

    useEffect(() => {
        void load();
    }, [load]);

    const makeNote = async () => {
        if (!data) return;
        setNoting(true);
        setError("");
        try {
            const res = await fetch(`/agen/upload/report/note?week=${data.week}`, {
                method: "POST",
                credentials: "same-origin",
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest", "X-XSRF-TOKEN": readXsrf() },
            });
            const d = (await res.json().catch(() => ({}))) as { note?: Note; message?: string };
            if (!res.ok || !d.note) setError(d.message ?? "Catatan AI belum bisa dibuat. Coba lagi sebentar.");
            else setData({ ...data, note: d.note });
        } catch {
            setError("Catatan AI belum bisa dibuat. Periksa koneksi lalu coba lagi.");
        } finally {
            setNoting(false);
        }
    };

    const active = data?.platforms.filter((p) => p.totals.posts > 0 || p.previous.posts > 0) ?? [];

    return (
        <section className="rounded-xl border border-border-subtle bg-surface p-3 shadow-xs sm:p-4">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h3 className="text-[14.5px] font-semibold text-text-primary">Laporan konten mingguan</h3>
                    <p className="mt-0.5 text-[12px] text-text-muted">
                        {data ? `Senin ${shortDate(data.from)} sampai Minggu ${shortDate(data.to)}${data.is_current ? ", minggu berjalan" : ""}.` : "Konten terbaik dan terlemah per platform untuk rapat."}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-1.5">
                    <button type="button" className={btn.ghost} disabled={!data || loading} onClick={() => data && setWeek(shift(data.week, -7))} aria-label="Minggu sebelumnya">
                        <ChevronLeft className="h-4 w-4" />
                    </button>
                    <button type="button" className={btn.ghost} disabled={!data || loading || !data.can_next} onClick={() => data && setWeek(shift(data.week, 7))} aria-label="Minggu berikutnya">
                        <ChevronRight className="h-4 w-4" />
                    </button>
                    <a href={data ? `/agen/upload/report/export?week=${data.week}` : "#"} className={`${btn.secondary} ${data ? "" : "pointer-events-none opacity-50"}`}>
                        <Download className="h-4 w-4" /> Unduh Excel
                    </a>
                </div>
            </div>

            {error && <p className="mt-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-[12.5px] text-red-800">{error}</p>}

            {loading && !data ? (
                <p className="mt-4 flex items-center gap-2 text-[12.5px] text-text-muted">
                    <Loader2 className="h-4 w-4 animate-spin" /> Memuat laporan...
                </p>
            ) : data && active.length === 0 ? (
                <p className="mt-3 rounded-lg border border-dashed border-border-subtle px-3 py-6 text-center text-[12.5px] text-text-muted">Belum ada konten tayang di minggu ini maupun minggu sebelumnya.</p>
            ) : data ? (
                <div className={`mt-3 space-y-3 ${loading ? "opacity-60" : ""}`}>
                    <div className="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
                        {active.map((p) => (
                            <PlatformTotal key={p.key} p={p} />
                        ))}
                    </div>

                    <div className="rounded-lg border border-border-subtle p-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <p className="flex items-center gap-1.5 text-[13px] font-semibold text-text-primary">
                                <Sparkles className="h-4 w-4 text-violet-600" /> Catatan untuk rapat
                                {data.note && <span className="rounded-full bg-surface-muted px-2 py-0.5 text-[10.5px] font-medium text-text-muted">{data.note.engine === "ai" ? "Draf AI" : "Dari aturan"}</span>}
                            </p>
                            <button type="button" className={btn.secondary} onClick={() => void makeNote()} disabled={noting}>
                                {noting ? <Loader2 className="h-4 w-4 animate-spin" /> : <Sparkles className="h-4 w-4" />}
                                {data.note ? "Buat ulang catatan" : "Buat catatan AI"}
                            </button>
                        </div>
                        {data.note ? (
                            <div className="mt-2 space-y-2 text-[12.5px] text-text-secondary">
                                <p>{data.note.summary}</p>
                                {data.note.reasons.length > 0 && (
                                    <div>
                                        <p className="font-semibold text-text-primary">Kenapa begitu</p>
                                        <ul className="mt-1 list-disc space-y-0.5 pl-5">
                                            {data.note.reasons.map((x) => (
                                                <li key={x}>{x}</li>
                                            ))}
                                        </ul>
                                    </div>
                                )}
                                {data.note.suggestions.length > 0 && (
                                    <div>
                                        <p className="font-semibold text-text-primary">Saran uji minggu depan</p>
                                        <ul className="mt-1 list-disc space-y-0.5 pl-5">
                                            {data.note.suggestions.map((x) => (
                                                <li key={x}>{x}</li>
                                            ))}
                                        </ul>
                                    </div>
                                )}
                                <p className="text-[11px] text-text-muted">Catatan ini hanya draf untuk dibahas tim, tidak mengubah jadwal atau konten apa pun.</p>
                            </div>
                        ) : (
                            <p className="mt-1.5 text-[12.5px] text-text-muted">Belum ada catatan untuk minggu ini. AI membandingkan konten terbaik dan terlemah: hook, topik, jam posting, dan format.</p>
                        )}
                    </div>

                    {active
                        .filter((p) => p.top.length > 0)
                        .map((p) => (
                            <div key={p.key} className="grid gap-2 lg:grid-cols-2">
                                <PostList title={`Terbaik di ${p.label}`} icon="up" posts={p.top} />
                                {p.bottom.length > 0 ? (
                                    <PostList title={`Terlemah di ${p.label}`} icon="down" posts={p.bottom} />
                                ) : (
                                    <p className="rounded-lg border border-dashed border-border-subtle px-3 py-4 text-[12px] text-text-muted">Konten terlemah muncul kalau minggu ini ada lebih dari 3 konten di {p.label}.</p>
                                )}
                            </div>
                        ))}
                </div>
            ) : null}
        </section>
    );
}

function PlatformTotal({ p }: { p: Report["platforms"][number] }) {
    const now = p.totals.views;
    const before = p.previous.views;
    const change = now !== null && before !== null && before > 0 ? Math.round(((now - before) / before) * 100) : null;

    return (
        <div className="rounded-lg border border-border-subtle px-3 py-2">
            <p className="flex items-center gap-1.5 text-[12px] font-medium text-text-secondary">
                <PlatformGlyph platform={p.key} className="h-3.5 w-3.5" /> {p.label}
            </p>
            <p className="mt-1 text-[17px] font-semibold text-text-primary tabular-nums">{num(now)} view</p>
            <p className="text-[11.5px] text-text-muted tabular-nums">
                {nf.format(p.totals.posts)} konten
                {p.totals.engagement_pct !== null && ` · engagement ${String(p.totals.engagement_pct).replace(".", ",")}%`}
            </p>
            {change !== null && (
                <p className={`mt-0.5 flex items-center gap-0.5 text-[11.5px] font-medium ${change >= 0 ? "text-emerald-700" : "text-red-700"}`}>
                    {change >= 0 ? <ArrowUpRight className="h-3.5 w-3.5" /> : <ArrowDownRight className="h-3.5 w-3.5" />}
                    {change >= 0 ? "Naik" : "Turun"} {Math.abs(change)}% dari minggu sebelumnya
                </p>
            )}
        </div>
    );
}

function PostList({ title, icon, posts }: { title: string; icon: "up" | "down"; posts: Post[] }) {
    const Icon = icon === "up" ? ThumbsUp : ThumbsDown;

    return (
        <div className="rounded-lg border border-border-subtle p-3">
            <p className={`flex items-center gap-1.5 text-[12.5px] font-semibold ${icon === "up" ? "text-emerald-800" : "text-red-800"}`}>
                <Icon className="h-3.5 w-3.5" /> {title}
            </p>
            <ol className="mt-2 space-y-2">
                {posts.map((x, i) => (
                    <li key={x.id} className="flex items-start gap-2">
                        <span className="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-surface-muted text-[11px] font-semibold text-text-secondary">{i + 1}</span>
                        <div className="min-w-0 flex-1">
                            <p className="line-clamp-2 text-[12.5px] font-medium text-text-primary">{x.title}</p>
                            <p className="text-[11.5px] text-text-muted tabular-nums">
                                {x.day} {x.time} WIB · {num(x.views)} view · {num(x.likes)} like
                                {x.engagement_pct !== null && ` · ${String(x.engagement_pct).replace(".", ",")}%`}
                            </p>
                        </div>
                        {x.url && (
                            <a href={x.url} target="_blank" rel="noreferrer" className="shrink-0 text-text-muted hover:text-text-primary" aria-label="Buka konten">
                                <ExternalLink className="h-3.5 w-3.5" />
                            </a>
                        )}
                    </li>
                ))}
            </ol>
        </div>
    );
}
