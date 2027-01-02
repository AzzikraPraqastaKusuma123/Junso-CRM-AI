import { AlertTriangle, CalendarClock, CheckCircle2, Clock, ExternalLink, Hourglass, Loader2, RefreshCw, Table2, BarChart3, XCircle } from "lucide-react";
import { useCallback, useEffect, useMemo, useState } from "react";
import { PlatformGlyph } from "@/components/not/upload-preview";
import { WeeklyReport } from "@/components/not/weekly-report";
import type { PlatformKey } from "@/components/not/upload-shared";
import { Segmented, btn } from "@/components/ui";

/** Analitik Upload Konten: status posting per platform dan pengunggah, serta performa TikTok dari data views asli. */

type Counts = { tayang: number; gagal: number; terjadwal: number; proses: number; menunggu: number };
type Analytics = {
    days: number;
    from: string;
    to: string;
    totals: Counts;
    upcoming: number;
    platforms: Partial<Record<PlatformKey, Counts>>;
    people: (Counts & { name: string })[];
    errors: { text: string; count: number }[];
    tiktok: {
        posts: number;
        views: number;
        likes: number;
        comments: number;
        shares: number;
        hours: { hour: number; posts: number; avg: number | null }[];
        top: { title: string; url: string | null; views: number; likes: number; at: string }[];
    };
    meta: Record<MetaKey, MetaPerf>;
    insights: Record<MetaKey, { ok: boolean | null; error: string | null; checked_at: string | null }>;
};
type MetaKey = "instagram" | "facebook" | "threads";
type MetaPerf = {
    posts: number;
    views: number | null;
    reach: number | null;
    likes: number | null;
    comments: number | null;
    shares: number | null;
    saves: number | null;
    synced_at: string | null;
    hours: { hour: number; posts: number; avg: number | null }[];
    top: { title: string; url: string | null; views: number | null; likes: number | null; at: string | null }[];
};

const BAR = "#09103A";
const ORDER: PlatformKey[] = ["facebook", "instagram", "threads", "tiktok"];
const LABEL: Record<PlatformKey, string> = { facebook: "Facebook", instagram: "Instagram", threads: "Threads", tiktok: "TikTok" };
const nf = new Intl.NumberFormat("id-ID");
const compact = new Intl.NumberFormat("id-ID", { notation: "compact", maximumFractionDigits: 1 });
const pad = (n: number) => String(n).padStart(2, "0");
const rate = (c: Counts) => (c.tayang + c.gagal > 0 ? `${Math.round((c.tayang / (c.tayang + c.gagal)) * 100)}%` : "Belum ada");
const shortDate = (s: string) => new Date(`${s}T00:00:00+07:00`).toLocaleDateString("id-ID", { day: "numeric", month: "short", year: "numeric", timeZone: "Asia/Jakarta" });

export function UploadAnalytics() {
    const [days, setDays] = useState<"7" | "30" | "90">("30");
    const [data, setData] = useState<Analytics | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState("");

    const load = useCallback(async () => {
        setLoading(true);
        setError("");
        try {
            const res = await fetch(`/agen/upload/analytics?days=${days}`, { credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } });
            const d = (await res.json().catch(() => ({}))) as Analytics & { message?: string };
            if (!res.ok) setError(d.message ?? "Analitik belum bisa dimuat.");
            else setData(d);
        } catch {
            setError("Analitik belum bisa dimuat. Periksa koneksi lalu coba lagi.");
        } finally {
            setLoading(false);
        }
    }, [days]);

    useEffect(() => {
        void load();
    }, [load]);

    const t = data?.totals;

    return (
        <div className="space-y-3 p-3 pb-[max(1.25rem,env(safe-area-inset-bottom))] sm:p-5">
            <section className="flex flex-wrap items-center justify-between gap-2 rounded-[10px] border border-border-subtle bg-surface p-4">
                <div>
                    <h2 className="text-[16px] font-semibold text-text-primary">Analitik</h2>
                    <p className="text-[12.5px] text-text-muted">{data ? `${shortDate(data.from)} sampai ${shortDate(data.to)}, jam dalam WIB` : "Ringkasan konten tim"}</p>
                </div>
                <div className="flex items-center gap-2">
                    <Segmented
                        label="Periode"
                        value={days}
                        onChange={setDays}
                        options={[
                            { key: "7", label: "7 hari" },
                            { key: "30", label: "30 hari" },
                            { key: "90", label: "90 hari" },
                        ]}
                    />
                    <button type="button" className={`${btn.ghost} px-2`} onClick={() => void load()} aria-label="Muat ulang" disabled={loading}>
                        {loading ? <Loader2 className="animate-spin" /> : <RefreshCw />}
                    </button>
                </div>
            </section>

            {error && (
                <p className="flex items-center gap-2 rounded-xl border border-red-200 bg-red-50 px-3.5 py-2.5 text-[13px] text-red-800">
                    <AlertTriangle className="h-4 w-4 shrink-0" />
                    {error}
                </p>
            )}

            {!data && loading && (
                <p className="flex items-center justify-center gap-2 py-16 text-[13px] text-text-muted">
                    <Loader2 className="h-4 w-4 animate-spin" />
                    Memuat analitik...
                </p>
            )}

            {data && t && (
                <>
                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
                        <Tile icon={CheckCircle2} tone="text-emerald-600" label="Tayang" value={t.tayang} />
                        <Tile icon={XCircle} tone="text-red-600" label="Gagal" value={t.gagal} />
                        <Tile icon={Clock} tone="text-navy" label="Terjadwal dan diproses" value={t.terjadwal + t.proses} />
                        <Tile icon={Hourglass} tone="text-amber-600" label="Menunggu persetujuan" value={t.menunggu} />
                        <Tile icon={CalendarClock} tone="text-navy" label="Akan tayang 7 hari ke depan" value={data.upcoming} className="col-span-2 lg:col-span-1" />
                    </div>

                    <Card title="Per platform" hint="Tingkat berhasil dihitung dari konten yang tayang dibanding yang gagal.">
                        <Table
                            head={["Platform", "Tayang", "Gagal", "Terjadwal", "Menunggu", "Berhasil"]}
                            rows={ORDER.map((p) => {
                                const c = data.platforms[p] ?? { tayang: 0, gagal: 0, terjadwal: 0, proses: 0, menunggu: 0 };
                                return [
                                    <span key="p" className="flex items-center gap-2 font-medium">
                                        <PlatformGlyph platform={p} className="h-5 w-5" />
                                        {LABEL[p]}
                                    </span>,
                                    nf.format(c.tayang),
                                    nf.format(c.gagal),
                                    nf.format(c.terjadwal + c.proses),
                                    nf.format(c.menunggu),
                                    rate(c),
                                ];
                            })}
                        />
                    </Card>

                    <div className="grid gap-3 xl:grid-cols-2">
                        <Card title="Per pengunggah" hint="Siapa yang mengunggah dan hasilnya.">
                            {data.people.length === 0 ? (
                                <EmptyText text="Belum ada konten dalam periode ini." />
                            ) : (
                                <Table
                                    head={["Nama", "Tayang", "Gagal", "Terjadwal", "Menunggu"]}
                                    rows={data.people.map((p) => [<span key="n" className="font-medium">{p.name}</span>, nf.format(p.tayang), nf.format(p.gagal), nf.format(p.terjadwal + p.proses), nf.format(p.menunggu)])}
                                />
                            )}
                        </Card>
                        <Card title="Alasan gagal terbanyak" hint="Perbaiki penyebabnya agar posting berikutnya tidak gagal lagi.">
                            {data.errors.length === 0 ? (
                                <EmptyText text="Tidak ada posting yang gagal dalam periode ini." />
                            ) : (
                                <ul className="space-y-2">
                                    {data.errors.map((e) => (
                                        <li key={e.text} className="flex items-start gap-2 rounded-lg bg-red-50 px-3 py-2 text-[12.5px] text-red-900">
                                            <XCircle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                            <span className="min-w-0 flex-1">{e.text}</span>
                                            <span className="shrink-0 font-semibold">{e.count}×</span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Card>
                    </div>

                    <PerformanceCard data={data} />

                    <WeeklyReport />
                </>
            )}
        </div>
    );
}

const PERF_TABS: { key: PlatformKey; label: string }[] = [
    { key: "tiktok", label: "TikTok" },
    { key: "instagram", label: "Instagram" },
    { key: "facebook", label: "Facebook" },
    { key: "threads", label: "Threads" },
];

/** Performa per platform. TikTok dari data views tersimpan, Instagram, Facebook, dan Threads dari API insights tiap jam. */
function PerformanceCard({ data }: { data: Analytics }) {
    const [tab, setTab] = useState<PlatformKey>("tiktok");
    const tt = data.tiktok;
    const emptyMeta: MetaPerf = {
        posts: 0,
        views: 0,
        reach: null,
        likes: 0,
        comments: 0,
        shares: 0,
        saves: null,
        synced_at: null,
        hours: [],
        top: [],
    };
    const perf: MetaPerf =
        tab === "tiktok"
            ? { posts: tt.posts, views: tt.views, reach: null, likes: tt.likes, comments: tt.comments, shares: tt.shares, saves: null, synced_at: null, hours: Array.isArray(tt.hours) ? tt.hours : [], top: Array.isArray(tt.top) ? tt.top : [] }
            : (data.meta?.[tab] ?? emptyMeta);
    const status = tab === "tiktok" ? null : (data.insights?.[tab] ?? null);
    const unit = tab === "tiktok" ? "video" : "konten";
    const tiles: { label: string; value: number | null; show: boolean }[] = [
        { label: tab === "tiktok" ? "Video" : "Konten", value: perf.posts, show: true },
        { label: "Views", value: perf.views, show: true },
        { label: "Jangkauan", value: perf.reach, show: tab === "instagram" || tab === "facebook" },
        { label: "Likes", value: perf.likes, show: true },
        { label: tab === "threads" ? "Balasan" : "Komentar", value: perf.comments, show: true },
        { label: tab === "threads" ? "Share dan repost" : "Share", value: perf.shares, show: true },
        { label: "Disimpan", value: perf.saves, show: tab === "instagram" },
    ];
    const hasViews = Array.isArray(perf.hours) && perf.hours.some((h) => h.posts > 0);

    return (
        <Card
            title="Performa konten"
            hint={
                tab === "tiktok"
                    ? "Dari data views video TikTok Junso yang tersimpan."
                    : `Dari data insights ${LABEL[tab]} untuk konten yang tayang lewat CRM, diperbarui tiap jam. Angka yang belum diizinkan platform ditulis Belum tersedia.`
            }
        >
            <div className="mb-3 flex flex-wrap gap-1.5" role="tablist" aria-label="Platform">
                {PERF_TABS.map((t) => (
                    <button
                        key={t.key}
                        type="button"
                        role="tab"
                        aria-selected={tab === t.key}
                        onClick={() => setTab(t.key)}
                        className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-[12.5px] font-medium transition ${
                            tab === t.key ? "border-navy bg-[#E9EDF7] text-navy" : "border-border-subtle text-text-muted hover:border-navy/30 hover:text-text-primary"
                        }`}
                    >
                        <PlatformGlyph platform={t.key} className="h-4 w-4" />
                        {t.label}
                    </button>
                ))}
            </div>

            {status?.ok === false && status.error && (
                <p className="mb-3 flex items-start gap-1.5 rounded-lg bg-amber-50 px-3 py-2 text-[12.5px] text-amber-900">
                    <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    {status.error}
                </p>
            )}

            {perf.posts === 0 ? (
                <EmptyText
                    text={
                        tab === "tiktok"
                            ? "Belum ada video TikTok dalam periode ini."
                            : `Belum ada angka ${LABEL[tab]} dalam periode ini. Angka muncul sekitar satu jam setelah konten tayang lewat CRM dan sambungan ${LABEL[tab]} aktif di hosting.`
                    }
                />
            ) : (
                <div className="space-y-4">
                    <div className={`grid grid-cols-2 gap-2 ${tiles.filter((x) => x.show).length > 5 ? "sm:grid-cols-4 xl:grid-cols-7" : "sm:grid-cols-5"}`}>
                        {tiles
                            .filter((x) => x.show)
                            .map((x) => (
                                <Mini key={x.label} label={x.label} value={x.value} />
                            ))}
                    </div>
                    {hasViews ? (
                        <HourChart hours={perf.hours} unit={unit} />
                    ) : (
                        <p className="rounded-lg bg-surface-muted/60 px-3 py-2 text-[12.5px] text-text-muted">Grafik jam terbaik muncul setelah ada angka views dari {LABEL[tab]}.</p>
                    )}
                    <div>
                        <p className="mb-2 text-[13px] font-medium text-text-primary">5 {unit} teratas</p>
                        <ol className="space-y-1.5">
                            {perf.top.map((v, i) => (
                                <li key={`${v.title}-${i}`} className="flex items-center gap-3 rounded-lg border border-border-subtle px-3 py-2 text-[13px]">
                                    <span className="w-5 shrink-0 text-center font-semibold text-text-muted">{i + 1}</span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate font-medium text-text-primary">{v.title}</span>
                                        <span className="block text-[11.5px] text-text-muted">
                                            {v.at ? `${new Date(v.at).toLocaleString("id-ID", { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit", timeZone: "Asia/Jakarta" })} WIB · ` : ""}
                                            {v.likes !== null ? `${nf.format(v.likes)} likes` : "Likes belum tersedia"}
                                        </span>
                                    </span>
                                    <span className="shrink-0 font-semibold tabular-nums text-text-primary">{v.views !== null ? `${nf.format(v.views)} views` : "Views belum tersedia"}</span>
                                    {v.url && (
                                        <a href={v.url} target="_blank" rel="noopener noreferrer" className="shrink-0 rounded-md p-1 text-text-muted hover:bg-surface-muted hover:text-navy" aria-label={`Buka ${v.title}`}>
                                            <ExternalLink className="h-4 w-4" />
                                        </a>
                                    )}
                                </li>
                            ))}
                        </ol>
                    </div>
                </div>
            )}
        </Card>
    );
}

function Card({ title, hint, children }: { title: string; hint?: string; children: React.ReactNode }) {
    return (
        <section className="rounded-xl border border-border-subtle bg-surface p-3 shadow-xs sm:p-4">
            <h3 className="text-[14.5px] font-semibold text-text-primary">{title}</h3>
            {hint && <p className="mt-0.5 mb-3 text-[12px] text-text-muted">{hint}</p>}
            {children}
        </section>
    );
}

function Tile({ icon: Icon, tone, label, value, className = "" }: { icon: typeof Clock; tone: string; label: string; value: number; className?: string }) {
    return (
        <div className={`rounded-xl border border-border-subtle bg-surface p-3 shadow-xs sm:p-4 ${className}`}>
            <p className="flex items-center gap-1.5 text-[12px] text-text-muted">
                <Icon className={`h-4 w-4 ${tone}`} />
                {label}
            </p>
            <p className="mt-1 text-[19px] font-semibold tabular-nums text-text-primary sm:text-[20px]">{nf.format(value)}</p>
        </div>
    );
}

function Mini({ label, value }: { label: string; value: number | null }) {
    if (value === null)
        return (
            <div className="rounded-lg bg-surface-muted/60 px-3 py-2">
                <p className="text-[11.5px] text-text-muted">{label}</p>
                <p className="pt-1 text-[12.5px] text-text-muted">Belum tersedia</p>
            </div>
        );
    return (
        <div className="rounded-lg bg-surface-muted/60 px-3 py-2">
            <p className="text-[11.5px] text-text-muted">{label}</p>
            <p className="text-[16px] font-semibold tabular-nums text-text-primary" title={nf.format(value)}>
                {compact.format(value)}
            </p>
        </div>
    );
}

function EmptyText({ text }: { text: string }) {
    return <p className="py-6 text-center text-[13px] text-text-muted">{text}</p>;
}

function Table({ head, rows }: { head: string[]; rows: React.ReactNode[][] }) {
    return (
        <div className="-mx-1 overflow-x-auto">
            <table className="w-full min-w-[420px] text-[13px]">
                <thead>
                    <tr className="border-b border-border-subtle text-left text-[11.5px] text-text-muted">
                        {head.map((h, i) => (
                            <th key={h} scope="col" className={`px-2 py-2 font-medium ${i > 0 ? "text-right" : ""}`}>
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((r, i) => (
                        <tr key={i} className="border-b border-border-subtle last:border-b-0">
                            {r.map((c, j) => (
                                <td key={j} className={`px-2 py-2.5 ${j > 0 ? "text-right tabular-nums" : ""}`}>
                                    {c}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

/** Rata-rata views per jam unggah. Satu seri, satu warna; jam tanpa video tidak punya batang. */
function HourChart({ hours, unit = "video" }: { hours: Analytics["tiktok"]["hours"]; unit?: string }) {
    const [hover, setHover] = useState<number | null>(null);
    const [asTable, setAsTable] = useState(false);
    const max = Math.max(1, ...hours.map((h) => h.avg ?? 0));
    const best = useMemo(() => hours.reduce<(typeof hours)[number] | null>((b, h) => (h.avg !== null && (b === null || h.avg > (b.avg ?? 0)) ? h : b), null), [hours]);
    const ticks = [max, max / 2, 0];

    return (
        <div>
            <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                <p className="text-[13px] font-medium text-text-primary">
                    Rata-rata views per jam unggah
                    {best && (
                        <span className="ml-2 font-normal text-text-muted">
                            Tertinggi pukul {pad(best.hour)}.00, {nf.format(best.avg ?? 0)} views dari {best.posts} {unit}
                        </span>
                    )}
                </p>
                <button type="button" className={btn.ghost} onClick={() => setAsTable((v) => !v)}>
                    {asTable ? <BarChart3 /> : <Table2 />}
                    {asTable ? "Lihat grafik" : "Lihat tabel"}
                </button>
            </div>

            {asTable ? (
                <Table
                    head={["Jam", unit === "video" ? "Video" : "Konten", "Rata-rata views"]}
                    rows={hours.filter((h) => h.posts > 0).map((h) => [`${pad(h.hour)}.00`, nf.format(h.posts), nf.format(h.avg ?? 0)])}
                />
            ) : (
                <div className="flex gap-2">
                    <div className="flex h-48 w-10 shrink-0 flex-col justify-between pb-5 text-right text-[10.5px] text-text-muted tabular-nums">
                        {ticks.map((v, i) => (
                            <span key={i} className="-translate-y-1/2">
                                {compact.format(Math.round(v))}
                            </span>
                        ))}
                    </div>
                    <div className="relative min-w-0 flex-1">
                        <div className="pointer-events-none absolute inset-x-0 top-0 bottom-5 flex flex-col justify-between">
                            {ticks.map((_, i) => (
                                <span key={i} className={`block border-t ${i === ticks.length - 1 ? "border-border-subtle" : "border-dashed border-border-subtle/80"}`} />
                            ))}
                        </div>
                        <div className="relative flex h-48 items-stretch" role="list" aria-label="Rata-rata views per jam unggah">
                            {hours.map((h) => {
                                const pct = h.avg !== null ? Math.max(2, (h.avg / max) * 100) : 0;
                                const label = h.posts > 0 ? `Pukul ${pad(h.hour)}.00: rata-rata ${nf.format(h.avg ?? 0)} views dari ${h.posts} ${unit}` : `Pukul ${pad(h.hour)}.00: belum ada ${unit}`;
                                return (
                                    <div
                                        key={h.hour}
                                        role="listitem"
                                        tabIndex={0}
                                        aria-label={label}
                                        onMouseEnter={() => setHover(h.hour)}
                                        onMouseLeave={() => setHover(null)}
                                        onFocus={() => setHover(h.hour)}
                                        onBlur={() => setHover(null)}
                                        className="group relative flex min-w-0 flex-1 flex-col items-center outline-none"
                                    >
                                        <div className="relative flex w-full flex-1 items-end justify-center pb-0">
                                            {best?.hour === h.hour && (
                                                <span className="absolute text-[10.5px] font-semibold text-text-primary tabular-nums" style={{ bottom: `calc(${pct}% + 4px)` }}>
                                                    {compact.format(h.avg ?? 0)}
                                                </span>
                                            )}
                                            {h.avg !== null && (
                                                <span
                                                    className="block w-[70%] max-w-6 rounded-t-[4px] transition-opacity group-focus-visible:ring-2 group-focus-visible:ring-navy/40"
                                                    style={{ height: `${pct}%`, background: BAR, opacity: hover === null || hover === h.hour ? 1 : 0.55 }}
                                                />
                                            )}
                                            {hover === h.hour && (
                                                <span style={{ bottom: `calc(${pct}% + 8px)` }} className={`pointer-events-none absolute z-10 w-max max-w-[220px] rounded-lg ${h.hour < 8 ? "left-0" : h.hour > 15 ? "right-0" : "left-1/2 -translate-x-1/2"} bg-navy px-2.5 py-1.5 text-[11.5px] leading-snug text-white shadow-lg`}>
                                                    <b>Pukul {pad(h.hour)}.00</b>
                                                    <br />
                                                    {h.posts > 0 ? `${nf.format(h.avg ?? 0)} views rata-rata, ${h.posts} ${unit}` : `Belum ada ${unit}`}
                                                </span>
                                            )}
                                        </div>
                                        <span className={`h-5 pt-1 text-[10px] tabular-nums ${h.hour % 3 === 0 ? "text-text-muted" : "text-transparent max-sm:hidden sm:text-text-muted/70"}`}>{pad(h.hour)}</span>

                                    </div>
                                );
                            })}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
