import { Link, router } from "@inertiajs/react";
import { CalendarClock, Info, Trophy } from "lucide-react";
import { duration, fmt, rupiah } from "@/components/live-monitor";

export type HostRecapRow = {
    key: string;
    name: string;
    source: "jadwal" | "akun";
    sessions: number;
    minutes: number;
    avg_views: number;
    peak: number;
    clicks: number;
    orders: number;
    units: number;
    orders_per_hour: number | null;
    gmv: number | null;
    best_hour: string | null;
    best_hour_note: string | null;
    last_at: string | null;
};

export type HostRecapData = {
    from: string;
    to: string;
    has_schedule: boolean;
    matched: number;
    unmatched: number;
    rows: HostRecapRow[];
};

const PERIODS = [7, 30, 90] as const;

function isoDate(d: Date): string {
    return new Intl.DateTimeFormat("en-CA", { timeZone: "Asia/Jakarta" }).format(d);
}

function shortDate(iso: string): string {
    return new Intl.DateTimeFormat("id-ID", { day: "numeric", month: "short", year: "numeric", timeZone: "Asia/Jakarta" }).format(new Date(`${iso}T00:00:00+07:00`));
}

/** Rekap LIVE TikTok per host: dari Jadwal Host LIVE di NOT, sisanya per akun TikTok. */
export function HostRecap({
    data,
    financial,
    canOpenNot = true,
}: {
    data: HostRecapData;
    financial: boolean;
    canOpenNot?: boolean;
}) {
    const days = Math.round((new Date(`${data.to}T00:00:00`).getTime() - new Date(`${data.from}T00:00:00`).getTime()) / 86400000) + 1;
    const today = isoDate(new Date());
    const total = data.matched + data.unmatched;

    const choose = (n: number) => {
        const from = isoDate(new Date(Date.now() - (n - 1) * 86400000));
        router.get("/live", { tab: "host", from, to: today }, { preserveState: true, preserveScroll: true, replace: true, only: ["hostRecap", "filters"] });
    };

    return (
        <section className="space-y-3 rounded-[10px] border border-border-subtle bg-surface p-3 shadow-xs sm:p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 className="text-sm font-semibold text-text-primary">Rekap per host LIVE</h2>
                    <p className="text-xs text-text-muted">
                        LIVE TikTok akun resmi, {shortDate(data.from)} sampai {shortDate(data.to)}, {fmt(total)} sesi.
                    </p>
                </div>
                <div className="inline-flex rounded-lg border border-border-subtle p-0.5" role="group" aria-label="Periode rekap">
                    {PERIODS.map((n) => (
                        <button
                            key={n}
                            type="button"
                            onClick={() => choose(n)}
                            aria-pressed={days === n && data.to === today}
                            className={`h-7 rounded-md px-2.5 text-xs font-medium ${days === n && data.to === today ? "bg-navy text-white" : "text-text-secondary hover:bg-surface-muted"}`}
                        >
                            {n} hari
                        </button>
                    ))}
                </div>
            </div>

            {(!data.has_schedule || data.unmatched > 0) && total > 0 && (
                <div className="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                    <Info className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    <p>
                        {data.has_schedule
                            ? `${fmt(data.unmatched)} sesi belum cocok dengan Jadwal Host LIVE, jadi direkap per akun TikTok.`
                            : "Jadwal Host LIVE periode ini masih kosong, jadi rekap sementara per akun TikTok. Nama di TikTok adalah nama akun, bukan nama host."}{" "}
                        Isi jadwal host jalur TikTok di NOT supaya rekap muncul per orang.
                        {canOpenNot && (
                            <>
                                {" "}
                                <Link href="/tasks?mode=live" className="font-semibold underline">
                                    Buka Jadwal Host LIVE
                                </Link>
                            </>
                        )}
                    </p>
                </div>
            )}

            {data.rows.length === 0 ? (
                <p className="rounded-lg border border-dashed border-border-subtle px-3 py-8 text-center text-xs text-text-muted">
                    Belum ada LIVE TikTok yang selesai pada periode ini.
                </p>
            ) : (
                <>
                    <ul className="space-y-2 md:hidden">
                        {data.rows.map((r, i) => (
                            <li key={r.key} className="rounded-xl border border-border-subtle p-3">
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <p className="flex items-center gap-1.5 truncate text-sm font-semibold text-text-primary">
                                            {i === 0 && r.orders > 0 && <Trophy className="h-3.5 w-3.5 shrink-0 text-amber-500" aria-label="Pesanan terbanyak" />}
                                            {r.name}
                                        </p>
                                        <SourceTag source={r.source} />
                                    </div>
                                    <p className="shrink-0 text-right text-[11px] text-text-muted tabular-nums">
                                        {fmt(r.sessions)} sesi
                                        <br />
                                        {duration(r.minutes)}
                                    </p>
                                </div>
                                <div className="mt-2 grid grid-cols-2 gap-1 text-center tabular-nums min-[420px]:grid-cols-4">
                                    {[
                                        ["Rata view", fmt(r.avg_views)],
                                        ["Puncak", fmt(r.peak)],
                                        ["Pesanan", fmt(r.orders)],
                                        financial && r.gmv !== null ? ["Omzet", rupiah(r.gmv)] : ["Per jam", r.orders_per_hour === null ? "–" : String(r.orders_per_hour)],
                                    ].map(([l, v]) => (
                                        <div key={l} className="rounded-md bg-surface-muted/70 py-1">
                                            <p className="text-[10px] text-text-muted">{l}</p>
                                            <p className="truncate px-1 text-[13px] font-semibold text-text-primary">{v}</p>
                                        </div>
                                    ))}
                                </div>
                                {r.best_hour && (
                                    <p className="mt-2 flex items-center gap-1.5 text-xs text-text-secondary">
                                        <CalendarClock className="h-3.5 w-3.5 text-text-muted" />
                                        Jam terbaik {r.best_hour} WIB, {r.best_hour_note}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ul>

                    <div className="hidden overflow-x-auto rounded-xl border border-border-subtle md:block">
                        <table className="w-full text-[13px] tabular-nums md:min-w-[760px]">
                            <thead className="bg-surface-muted text-[11px] text-text-muted">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium">Host</th>
                                    <th className="px-3 py-2 text-right font-medium">Sesi</th>
                                    <th className="px-3 py-2 text-right font-medium">Durasi</th>
                                    <th className="px-3 py-2 text-right font-medium">Rata view</th>
                                    <th className="hidden px-3 py-2 text-right font-medium lg:table-cell">Puncak</th>
                                    <th className="hidden px-3 py-2 text-right font-medium lg:table-cell">Klik produk</th>
                                    <th className="px-3 py-2 text-right font-medium">Pesanan</th>
                                    <th className="px-3 py-2 text-right font-medium">Pesanan per jam</th>
                                    {financial && <th className="px-3 py-2 text-right font-medium">Omzet</th>}
                                    <th className="px-3 py-2 text-left font-medium">Jam terbaik</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle/70">
                                {data.rows.map((r, i) => (
                                    <tr key={r.key} className="hover:bg-surface-muted/60">
                                        <td className="max-w-60 px-3 py-2">
                                            <p className="flex items-center gap-1.5 truncate font-medium text-text-primary">
                                                {i === 0 && r.orders > 0 && <Trophy className="h-3.5 w-3.5 shrink-0 text-amber-500" aria-label="Pesanan terbanyak" />}
                                                {r.name}
                                            </p>
                                            <SourceTag source={r.source} />
                                        </td>
                                        <td className="px-3 py-2 text-right">{fmt(r.sessions)}</td>
                                        <td className="px-3 py-2 text-right">{duration(r.minutes)}</td>
                                        <td className="px-3 py-2 text-right">{fmt(r.avg_views)}</td>
                                        <td className="hidden px-3 py-2 text-right lg:table-cell">{fmt(r.peak)}</td>
                                        <td className="hidden px-3 py-2 text-right lg:table-cell">{fmt(r.clicks)}</td>
                                        <td className="px-3 py-2 text-right font-semibold text-text-primary">
                                            {fmt(r.orders)}
                                            <span className="block text-[11px] font-normal text-text-muted">{fmt(r.units)} pcs</span>
                                        </td>
                                        <td className="px-3 py-2 text-right">{r.orders_per_hour === null ? "–" : r.orders_per_hour}</td>
                                        {financial && <td className="px-3 py-2 text-right">{r.gmv === null ? "–" : rupiah(r.gmv)}</td>}
                                        <td className="px-3 py-2 text-left">
                                            {r.best_hour ? (
                                                <>
                                                    <span className="font-medium text-text-primary">{r.best_hour} WIB</span>
                                                    <span className="block text-[11px] text-text-muted">{r.best_hour_note}</span>
                                                </>
                                            ) : (
                                                "–"
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <p className="text-[11px] text-text-muted">
                        Diurutkan dari pesanan terbanyak. Jam terbaik dihitung dari jam mulai LIVE dengan rata-rata pesanan tertinggi.
                    </p>
                </>
            )}
        </section>
    );
}

function SourceTag({ source }: { source: HostRecapRow["source"] }) {
    return source === "jadwal" ? (
        <span className="text-[11px] text-emerald-700">Dari Jadwal Host LIVE</span>
    ) : (
        <span className="text-[11px] text-text-muted">Akun TikTok, belum ada jadwal host</span>
    );
}
