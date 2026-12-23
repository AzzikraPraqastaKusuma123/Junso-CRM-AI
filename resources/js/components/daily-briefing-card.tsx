import {
    ArrowRight,
    CalendarCheck,
    ChevronDown,
    ChevronUp,
    History,
    MessageSquareText,
    RotateCcw,
    Sparkles,
} from "lucide-react";
import { useEffect, useState } from "react";
import { AssistantAvatar } from "@/components/assistant-avatar";
import {
    AssistantBlockView,
    AssistantRichText,
    engineLabel,
    formatShortDate,
    formatTimeWib,
    openAssistantPanel,
    stripLeadingEmojis,
} from "@/components/assistant-blocks";
import type { Block, Briefing } from "@/components/assistant-blocks";

type RoleKey = "owner" | "karyawan" | "administrator";

const ROLE_META: Record<RoleKey, { title: string; subtitle: string }> = {
    owner: {
        title: "Laporan dan Strategi AI Hari Ini",
        subtitle:
            "Ringkasan omzet, kanal, stok dan rekomendasi prioritas · Auto 07:00 dan 17:00 WIB",
    },
    karyawan: {
        title: "Briefing Operasional Hari Ini",
        subtitle:
            "Prioritas paket siap kirim, tugas aktif dan stok kritis · Auto 07:00 dan 17:00 WIB",
    },
    administrator: {
        title: "Laporan Kesehatan Sistem dan API Harian",
        subtitle:
            "Status token, sync marketplace, kuota AI dan keamanan · Auto 07:00 dan 17:00 WIB",
    },
};

function readXsrf(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : "";
}

export function DailyBriefingCard({ role }: { role: RoleKey }) {
    const collapseKey = `junso.daily_briefing.collapsed.${role}`;
    const [briefing, setBriefing] = useState<Briefing | null>(null);
    const [history, setHistory] = useState<Briefing[]>([]);
    const [activeId, setActiveId] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [collapsed, setCollapsed] = useState(true);

    useEffect(() => {
        try {
            const saved = window.localStorage.getItem(collapseKey);
            if (saved !== null) {
                setCollapsed(saved === "1");
            }
        } catch {
            /* ignore */
        }
    }, [collapseKey]);

    useEffect(() => {
        let active = true;
        const load = (signal?: AbortSignal) => {
            fetch("/assistant/briefing", {
                headers: { Accept: "application/json" },
                signal,
            })
                .then((r) => (r.ok ? r.json() : null))
                .then(
                    (
                        d: {
                            briefing: Briefing | null;
                            history?: Briefing[];
                        } | null,
                    ) => {
                        if (!active || !d) return;
                        if (d.history && Array.isArray(d.history)) {
                            setHistory(d.history);
                        }
                        if (d.briefing) {
                            setBriefing((prev) => {
                                if (!prev || prev.id !== d.briefing!.id) {
                                    setActiveId(d.briefing!.id);
                                }
                                return d.briefing!;
                            });
                        }
                    },
                )
                .catch(() => undefined)
                .finally(() => {
                    if (active) setLoading(false);
                });
        };

        const ctrl = new AbortController();
        load(ctrl.signal);

        const intervalId = window.setInterval(
            () => {
                if (!document.hidden) load();
            },
            5 * 60 * 1000,
        );

        const onVis = () => {
            if (!document.hidden) load();
        };
        document.addEventListener("visibilitychange", onVis);

        return () => {
            active = false;
            ctrl.abort();
            window.clearInterval(intervalId);
            document.removeEventListener("visibilitychange", onVis);
        };
    }, []);

    const toggleCollapse = () => {
        setCollapsed((prev) => {
            const next = !prev;
            try {
                window.localStorage.setItem(collapseKey, next ? "1" : "0");
            } catch {
                /* ignore */
            }
            return next;
        });
    };

    const handleRefresh = async () => {
        if (refreshing) return;
        setRefreshing(true);
        try {
            const res = await fetch("/assistant/briefing/refresh", {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": readXsrf(),
                },
            });
            if (res.ok) {
                const d = (await res.json()) as {
                    briefing: Briefing | null;
                    history?: Briefing[];
                };
                if (d.history) setHistory(d.history);
                if (d.briefing) {
                    setBriefing(d.briefing);
                    setActiveId(d.briefing.id);
                    setCollapsed(false);
                }
            }
        } finally {
            setRefreshing(false);
        }
    };

    if (loading) {
        return (
            <section className="overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-xs">
                <div className="h-14 bg-gradient-to-r from-[#09103a] via-[#121e5b] to-[#1a296f] px-5 py-3.5">
                    <div className="h-3.5 w-48 rounded-full bg-white/20" />
                    <div className="mt-1.5 h-2.5 w-72 max-w-full rounded-full bg-white/12" />
                </div>
                <div className="grid grid-cols-1 gap-4 p-5 lg:grid-cols-12">
                    <div className="space-y-2.5 lg:col-span-7">
                        <div className="junso-shimmer h-3 w-full rounded-full" />
                        <div className="junso-shimmer h-3 w-5/6 rounded-full" />
                        <div className="junso-shimmer h-3 w-2/3 rounded-full" />
                    </div>
                    <div className="space-y-2 lg:col-span-5">
                        <div className="junso-shimmer h-10 w-full rounded-xl" />
                        <div className="junso-shimmer h-10 w-full rounded-xl" />
                    </div>
                </div>
            </section>
        );
    }

    if (!briefing) {
        return null;
    }

    const active = history.find((h) => h.id === activeId) ?? briefing;
    const meta = ROLE_META[role];
    const eng = engineLabel(active.engine);
    const updatedWib = formatTimeWib(active.updated_at);

    const visualBlocks = active.blocks.filter(
        (b): b is Exclude<Block, { type: "file" } | { type: "action" }> =>
            b.type !== "file" && b.type !== "action",
    );
    const statsBlock = visualBlocks.find((b) => b.type === "stats");
    const chartBlocks = visualBlocks.filter(
        (b) => b.type === "bar" || b.type === "line",
    );
    const tableBlocks = visualBlocks.filter((b) => b.type === "table");
    const listBlocks = visualBlocks.filter((b) => b.type === "list");

    return (
        <section
            aria-label={meta.title}
            className="animate-fade-up overflow-hidden rounded-2xl border border-border-subtle border-l-4 border-l-navy bg-surface shadow-xs"
        >
            {/* Header Ringkas Executive — bersih tanpa gradasi berat */}
            <div className="flex flex-col gap-3 border-b border-border-subtle/70 bg-surface px-3.5 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                <div className="flex min-w-0 items-start gap-3 sm:items-center">
                    <AssistantAvatar
                        size={36}
                        shape="circle"
                        className="shadow-2xs ring-1 ring-navy/15"
                    />
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-1.5 sm:gap-2">
                            <h2 className="text-[14px] font-semibold tracking-tight text-text-primary sm:text-[15px]">
                                {meta.title}
                            </h2>
                            <span className="inline-flex items-center gap-1 rounded-full border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10.5px] font-medium text-text-muted">
                                <CalendarCheck className="h-3 w-3 text-navy" />
                                {active.date_label}
                                {updatedWib ? ` · ${updatedWib} WIB` : ""}
                            </span>
                        </div>
                        <p className="mt-0.5 line-clamp-1 text-[12px] text-text-muted">
                            {meta.subtitle}
                        </p>
                    </div>
                </div>

                <div className="flex shrink-0 items-center gap-1.5">
                    <button
                        type="button"
                        disabled={refreshing}
                        onClick={() => void handleRefresh()}
                        title="Hitung ulang laporan dan strategi dari data database terbaru"
                        className="inline-flex h-8.5 items-center justify-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3 text-[12px] font-medium text-text-primary transition-colors hover:bg-surface-muted disabled:opacity-50"
                    >
                        <RotateCcw
                            className={`h-3.5 w-3.5 text-text-muted ${refreshing ? "animate-spin" : ""}`}
                        />
                        <span>{refreshing ? "Memuat…" : "Perbarui"}</span>
                    </button>
                    <button
                        type="button"
                        onClick={() =>
                            openAssistantPanel({
                                expand: false,
                                showBriefing: active,
                            })
                        }
                        className="inline-flex h-8.5 flex-1 items-center justify-center gap-1.5 rounded-xl bg-navy px-3.5 text-[12px] font-semibold text-white shadow-xs transition-colors hover:bg-navy-hover sm:flex-none"
                    >
                        <MessageSquareText className="h-3.5 w-3.5" />
                        <span>Tanya Asisten</span>
                    </button>
                    <button
                        type="button"
                        onClick={toggleCollapse}
                        aria-expanded={!collapsed}
                        aria-label={
                            collapsed
                                ? "Buka laporan harian"
                                : "Ringkas laporan harian"
                        }
                        className="inline-flex h-8.5 shrink-0 items-center justify-center gap-1 rounded-xl border border-border-subtle bg-surface px-2.5 text-[12px] font-medium text-text-secondary transition-colors hover:bg-surface-muted hover:text-text-primary"
                    >
                        <span className="hidden sm:inline">
                            {collapsed ? "Lihat Ringkasan" : "Sembunyikan"}
                        </span>
                        {collapsed ? (
                            <ChevronDown className="h-4 w-4" />
                        ) : (
                            <ChevronUp className="h-4 w-4" />
                        )}
                    </button>
                </div>
            </div>

            {/* Strip Arsip 7 Hari (geser horizontal mulus di HP) */}
            {!collapsed && history.length > 1 && (
                <div className="no-scrollbar flex items-center gap-1.5 overflow-x-auto border-b border-border-subtle/80 bg-surface-muted/50 px-3.5 py-2 sm:px-5">
                    <span className="inline-flex shrink-0 items-center gap-1 text-[11px] font-medium text-text-muted">
                        <History className="h-3.5 w-3.5 text-navy/70" />
                        Arsip:
                    </span>
                    {history.slice(0, 7).map((item, idx) => {
                        const isSelected = item.id === active.id;
                        return (
                            <button
                                key={item.id}
                                type="button"
                                onClick={() => setActiveId(item.id)}
                                className={`shrink-0 rounded-lg px-2.5 py-0.5 text-[11px] font-semibold transition-all ${
                                    isSelected
                                        ? "bg-navy text-white shadow-2xs"
                                        : "border border-border-subtle bg-surface text-text-muted hover:border-navy/35 hover:text-navy"
                                }`}
                            >
                                {idx === 0
                                    ? `Hari ini (${formatShortDate(item.date)})`
                                    : formatShortDate(item.date)}
                            </button>
                        );
                    })}
                </div>
            )}

            {/* Isi Laporan dan Strategi: KPI + Grafik 2 Kolom + Tabel Platform + Strategi */}
            {!collapsed ? (
                <div className="space-y-4 p-3.5 sm:p-5">
                    {statsBlock && (
                        <AssistantBlockView block={statsBlock} wide />
                    )}

                    {chartBlocks.length > 0 && (
                        <div
                            className={`grid grid-cols-1 gap-3.5 ${
                                chartBlocks.length >= 3
                                    ? "lg:grid-cols-3"
                                    : chartBlocks.length === 2
                                      ? "lg:grid-cols-2"
                                      : ""
                            }`}
                        >
                            {chartBlocks.map((b, idx) => (
                                <AssistantBlockView
                                    key={`ch-${idx}`}
                                    block={b}
                                    wide
                                />
                            ))}
                        </div>
                    )}

                    <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-12">
                        <div
                            className={`space-y-3 ${listBlocks.length > 0 ? "lg:col-span-7" : "lg:col-span-12"}`}
                        >
                            {tableBlocks.map((b, idx) => (
                                <AssistantBlockView
                                    key={`tb-${idx}`}
                                    block={b}
                                    wide
                                />
                            ))}
                            <div className="rounded-xl border border-border-subtle/80 bg-surface p-3 sm:p-4">
                                <AssistantRichText text={active.reply} />
                            </div>
                        </div>

                        {listBlocks.length > 0 && (
                            <div className="space-y-3 lg:col-span-5">
                                {listBlocks.map((b, idx) => (
                                    <AssistantBlockView
                                        key={`ls-${idx}`}
                                        block={b}
                                    />
                                ))}
                            </div>
                        )}
                    </div>

                    {active.suggestions.length > 0 && (
                        <div className="no-scrollbar flex items-center gap-1.5 overflow-x-auto border-t border-border-subtle/70 pt-3 pb-0.5 sm:flex-wrap sm:overflow-visible">
                            <span className="mr-0.5 shrink-0 text-[11px] font-semibold text-text-muted">
                                Tanya lanjut:
                            </span>
                            {active.suggestions.slice(0, 4).map((q) => (
                                <button
                                    key={q}
                                    type="button"
                                    onClick={() =>
                                        openAssistantPanel({
                                            expand: true,
                                            prompt: q,
                                        })
                                    }
                                    className="inline-flex shrink-0 items-center gap-1 rounded-full border border-border-subtle bg-surface px-3 py-1.5 text-[11.5px] font-medium text-text-primary transition-all hover:border-navy/40 hover:bg-indigo-50/50 hover:text-navy"
                                >
                                    <span>{q}</span>
                                    <ArrowRight className="h-3 w-3 text-navy/70" />
                                </button>
                            ))}
                        </div>
                    )}
                </div>
            ) : (
                <div className="flex flex-wrap items-center justify-between gap-2 bg-surface-muted/30 px-3.5 py-2.5 text-[12.5px] text-text-muted sm:px-5">
                    <p className="min-w-0 flex-1 truncate">
                        {stripLeadingEmojis(
                            active.reply.replace(/[#*`]/g, "").split("\n")[0],
                        )}
                    </p>
                    <button
                        type="button"
                        onClick={toggleCollapse}
                        className="shrink-0 text-xs font-semibold text-navy hover:underline"
                    >
                        Tampilkan ringkasan →
                    </button>
                </div>
            )}
        </section>
    );
}
