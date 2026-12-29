import { AlertTriangle, Sparkles } from "lucide-react";
import { useState } from "react";
import type {
    AccumulationRow,
    AccumulationTotals,
    TeamData,
} from "@/components/attendance/types";
import { SectionCard } from "@/components/ui";

function Cell({ value, tone }: { value: number; tone?: string }) {
    return (
        <td
            className={`py-2.5 pr-3 tabular-nums ${value > 0 ? (tone ?? "text-text-primary") : "text-text-muted"}`}
        >
            {value}
        </td>
    );
}

function minutes(m: number): string {
    if (m < 60) return `${m} mnt`;
    const h = Math.floor(m / 60);
    const r = m % 60;
    return r > 0 ? `${h} j ${r} mnt` : `${h} jam`;
}

/** Bar kecil telat terhadap batas peringatan per bulan. */
function LateBar({ row }: { row: AccumulationRow }) {
    const pct = Math.min(
        100,
        (row.month.late / Math.max(1, row.limit + 1)) * 100,
    );
    return (
        <div className="flex items-center gap-2">
            <span className="h-2 w-20 overflow-hidden rounded-full bg-surface-muted">
                <span
                    className={`block h-full rounded-full ${row.over_limit ? "bg-rose-600" : row.month.late >= row.limit ? "bg-amber-500" : "bg-emerald-500"}`}
                    style={{ width: `${pct}%` }}
                />
            </span>
            <span className="text-[12px] text-text-muted tabular-nums">
                {row.month.late}/{row.limit}
            </span>
        </div>
    );
}

/**
 * Akumulasi kehadiran per karyawan: bulan terpilih atau tahun berjalan, lalu daftar peringatan
 * telat lebih dari batas lengkap dengan ringkasan pola.
 */
export function AccumulationPanel({
    team,
    month,
    onOpenStory,
}: {
    team: TeamData;
    month: string;
    onOpenStory?: (userId: number) => void;
}) {
    const [scope, setScope] = useState<"month" | "year">("month");
    const year = month.slice(0, 4);
    const over = team.accumulation.filter((r) => r.over_limit).length;
    const pick = (r: AccumulationRow): AccumulationTotals =>
        scope === "month" ? r.month : r.year;

    return (
        <SectionCard
            title="Akumulasi kehadiran"
            subtitle={`Telat lebih dari ${team.late_warning_limit} kali sebulan otomatis mendapat peringatan. Telat berat berarti telat ${team.late_alert_minutes} menit atau lebih.`}
            action={
                <div
                    className="inline-flex rounded-lg border border-border-subtle p-0.5"
                    role="tablist"
                    aria-label="Rentang akumulasi"
                >
                    {(["month", "year"] as const).map((s) => (
                        <button
                            key={s}
                            type="button"
                            role="tab"
                            aria-selected={scope === s}
                            onClick={() => setScope(s)}
                            className={`h-8 rounded-md px-3 text-[12.5px] font-medium ${scope === s ? "bg-navy text-white" : "text-text-secondary hover:bg-surface-muted"}`}
                        >
                            {s === "month" ? "Bulan ini" : `Tahun ${year}`}
                        </button>
                    ))}
                </div>
            }
        >
            {over > 0 && (
                <p className="mb-3 flex items-start gap-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2.5 text-[13px] text-rose-800">
                    <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                    {over} karyawan sudah telat lebih dari{" "}
                    {team.late_warning_limit} kali bulan ini.
                </p>
            )}

            {/* HP: kartu per karyawan */}
            <ul className="space-y-2.5 md:hidden">
                {team.accumulation.map((r) => {
                    const t = pick(r);
                    return (
                        <li
                            key={r.user_id}
                            className={`rounded-[10px] border p-3 ${r.over_limit && scope === "month" ? "border-rose-200 bg-rose-50/50" : "border-border-subtle"}`}
                        >
                            <div className="flex flex-wrap items-center justify-between gap-x-2 gap-y-1">
                                <button
                                    type="button"
                                    onClick={() => onOpenStory?.(r.user_id)}
                                    className="min-w-0 break-words text-left text-[14px] font-semibold text-text-primary hover:underline"
                                >
                                    {r.name}
                                </button>
                                {scope === "month" && <LateBar row={r} />}
                            </div>
                            <dl className="mt-2 grid grid-cols-2 gap-2 text-[12px] min-[380px]:grid-cols-3">
                                {[
                                    ["Telat", `${t.late}x`, t.late > 0],
                                    [
                                        "Menit telat",
                                        minutes(t.late_minutes),
                                        t.late_minutes > 0,
                                    ],
                                    [
                                        "Telat berat",
                                        `${t.late_heavy}x`,
                                        t.late_heavy > 0,
                                    ],
                                    ["Alpha", `${t.absent}`, t.absent > 0],
                                    ["Izin", `${t.excused}`, false],
                                    ["Sakit", `${t.sick}`, false],
                                    ["Cuti", `${t.leave}`, false],
                                    ["Dinas luar", `${t.field}`, false],
                                    [
                                        "Peringatan",
                                        `${t.warnings}`,
                                        t.warnings > 0,
                                    ],
                                ].map(([label, value, bad]) => (
                                    <div
                                        key={String(label)}
                                        className="rounded-md bg-surface-muted/60 px-2 py-1.5"
                                    >
                                        <dt className="text-[10.5px] text-text-muted">
                                            {label}
                                        </dt>
                                        <dd
                                            className={`font-semibold tabular-nums ${bad ? "text-rose-700" : "text-text-primary"}`}
                                        >
                                            {value}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        </li>
                    );
                })}
            </ul>

            {/* Tablet dan layar besar: tabel */}
            <div className="hidden overflow-x-auto md:block">
                <table className="w-full min-w-[820px] text-left text-[13px]">
                    <thead className="text-[12px] text-text-muted">
                        <tr className="border-b border-border-subtle">
                            <th className="py-2 pr-3 font-medium">Nama</th>
                            {scope === "month" && (
                                <th className="py-2 pr-3 font-medium">
                                    Batas telat
                                </th>
                            )}
                            <th className="py-2 pr-3 font-medium">Telat</th>
                            <th className="py-2 pr-3 font-medium">
                                Menit telat
                            </th>
                            <th className="py-2 pr-3 font-medium">
                                Telat berat
                            </th>
                            <th className="py-2 pr-3 font-medium">
                                Tepat waktu
                            </th>
                            <th className="py-2 pr-3 font-medium">Alpha</th>
                            <th className="py-2 pr-3 font-medium">Izin</th>
                            <th className="py-2 pr-3 font-medium">Sakit</th>
                            <th className="py-2 pr-3 font-medium">Cuti</th>
                            <th className="py-2 pr-3 font-medium">
                                Dinas luar
                            </th>
                            <th className="py-2 pr-3 font-medium">
                                Lupa pulang
                            </th>
                            <th className="py-2 font-medium">Peringatan</th>
                        </tr>
                    </thead>
                    <tbody>
                        {team.accumulation.map((r) => {
                            const t = pick(r);
                            return (
                                <tr
                                    key={r.user_id}
                                    className={`border-b border-border-subtle last:border-0 ${r.over_limit && scope === "month" ? "bg-rose-50/60" : ""}`}
                                >
                                    <td className="py-2.5 pr-3">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onOpenStory?.(r.user_id)
                                            }
                                            className="font-medium text-text-primary hover:underline"
                                        >
                                            {r.name}
                                        </button>
                                    </td>
                                    {scope === "month" && (
                                        <td className="py-2.5 pr-3">
                                            <LateBar row={r} />
                                        </td>
                                    )}
                                    <Cell
                                        value={t.late}
                                        tone="font-semibold text-rose-700"
                                    />
                                    <td
                                        className={`py-2.5 pr-3 tabular-nums ${t.late_minutes > 0 ? "text-text-primary" : "text-text-muted"}`}
                                    >
                                        {minutes(t.late_minutes)}
                                    </td>
                                    <Cell
                                        value={t.late_heavy}
                                        tone="font-semibold text-rose-700"
                                    />
                                    <Cell
                                        value={t.on_time}
                                        tone="text-emerald-700"
                                    />
                                    <Cell
                                        value={t.absent}
                                        tone="font-semibold text-rose-700"
                                    />
                                    <Cell value={t.excused} />
                                    <Cell value={t.sick} />
                                    <Cell value={t.leave} />
                                    <Cell value={t.field} />
                                    <Cell
                                        value={t.missing_checkout}
                                        tone="text-amber-800"
                                    />
                                    <td className="py-2.5">
                                        {t.warnings > 0 ? (
                                            <span className="rounded-full bg-rose-600 px-2 py-0.5 text-[11px] font-bold text-white">
                                                {t.warnings}
                                            </span>
                                        ) : (
                                            <span className="text-text-muted">
                                                0
                                            </span>
                                        )}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
            {team.accumulation.length === 0 && (
                <p className="text-[13px] text-text-muted">
                    Belum ada data kehadiran.
                </p>
            )}

            <div className="mt-5 border-t border-border-subtle pt-4">
                <p className="mb-2 text-[13.5px] font-semibold text-text-primary">
                    Peringatan telat bulan ini ({team.warnings.length})
                </p>
                {team.warnings.length === 0 ? (
                    <p className="text-[12.5px] text-text-muted">
                        Belum ada karyawan yang telat lebih dari{" "}
                        {team.late_warning_limit} kali.
                    </p>
                ) : (
                    <ul className="space-y-2.5">
                        {team.warnings.map((w) => (
                            <li
                                key={w.id}
                                className="rounded-[10px] border border-rose-200 bg-rose-50/40 p-3"
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="rounded-full bg-rose-600 px-2 py-0.5 text-[11px] font-bold text-white">
                                        Telat ke-{w.count}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => onOpenStory?.(w.user_id)}
                                        className="text-[13.5px] font-semibold text-text-primary hover:underline"
                                    >
                                        {w.user}
                                    </button>
                                    <span className="text-[12px] text-text-muted">
                                        {w.at} WIB
                                    </span>
                                </div>
                                <p className="mt-1 text-[12.5px] text-text-secondary">
                                    {w.message}
                                </p>
                                {w.ai_summary && (
                                    <p className="mt-1.5 flex items-start gap-1.5 text-[12.5px] text-text-primary">
                                        <Sparkles className="mt-0.5 h-3.5 w-3.5 shrink-0 text-violet-600" />
                                        {w.ai_summary}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </SectionCard>
    );
}
