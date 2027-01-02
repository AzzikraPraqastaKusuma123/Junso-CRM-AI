import {
    ArrowRight,
    ChevronDown,
    ChevronUp,
    FileText,
    History,
    MessageSquareText,
    RotateCcw,
} from "lucide-react";
import { useEffect, useState } from "react";
import {
    AssistantBlockView,
    AssistantRichText,
    formatShortDate,
    formatTimeWib,
    openAssistantPanel,
    stripLeadingEmojis,
} from "@/components/assistant-blocks";
import type { Block, Briefing } from "@/components/assistant-blocks";

type RoleKey = "owner" | "karyawan" | "administrator";

const ROLE_META: Record<RoleKey, { title: string; subtitle: string }> = {
    owner: {
        title: "Ringkasan Harian",
        subtitle: "Omzet, kanal, stok, dan prioritas hari ini",
    },
    karyawan: {
        title: "Ringkasan Operasional",
        subtitle: "Paket siap kirim, tugas aktif, dan stok",
    },
    administrator: {
        title: "Ringkasan Sistem",
        subtitle: "Status token, sinkronisasi toko, dan keamanan",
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
    const [refreshError, setRefreshError] = useState<string | null>(null);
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
                credentials: "same-origin",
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
        setRefreshError(null);
        try {
            const res = await fetch("/assistant/briefing/refresh", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": readXsrf(),
                },
            });
            const d = (await res.json().catch(() => null)) as {
                briefing?: Briefing | null;
                history?: Briefing[];
                message?: string;
            } | null;
            if (!res.ok || !d) {
                setRefreshError(
                    d?.message ||
                        (res.status === 419
                            ? "Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi."
                            : `Gagal memperbarui laporan (HTTP ${res.status}).`),
                );
                return;
            }
            if (d.history) setHistory(d.history);
            if (d.briefing) {
                setBriefing(d.briefing);
                setActiveId(d.briefing.id);
                setCollapsed(false);
            }
        } catch {
            setRefreshError("Tidak dapat terhubung ke server. Periksa koneksi internet.");
        } finally {
            setRefreshing(false);
        }
    };

    if (loading) {
        return (
            <section className="rounded-[10px] border border-border-subtle bg-surface px-4 py-3.5 sm:px-5">
                <div className="flex items-center justify-between gap-4">
                    <div className="h-3.5 w-44 rounded bg-surface-muted" />
                    <div className="h-8 w-24 rounded-lg bg-surface-muted" />
                </div>
            </section>
        );
    }

    if (!briefing) {
        return null;
    }

    const active = history.find((h) => h.id === activeId) ?? briefing;
    const meta = ROLE_META[role];
    const updatedWib = formatTimeWib(active.updated_at);
    const previewLine = stripLeadingEmojis(
        (active.reply ?? "").replace(/[#*`]/g, "").split("\n")[0] ?? "",
    );

    const visualBlocks = (active.blocks ?? []).filter(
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
            className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface"
        >
            {/* Bar ringkas profesional: tenang saat tertutup, informatif saat dibuka */}
            <div className="flex flex-col gap-2.5 px-3.5 py-3 sm:flex-row sm:items-center sm:justify-between sm:gap-3 sm:px-5 sm:py-3.5">
                <button
                    type="button"
                    onClick={toggleCollapse}
                    className="flex min-w-0 flex-1 items-center gap-3 text-left"
                >
                    <FileText className="h-4 w-4 shrink-0 text-navy" />
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-x-2.5 gap-y-0.5">
                            <h2 className="text-[14.5px] font-semibold text-text-primary">
                                {meta.title}
                            </h2>
                            <span className="text-[12px] text-text-muted tabular-nums">
                                {active.date_label}
                                {updatedWib ? ` · ${updatedWib} WIB` : ""}
                            </span>
                        </div>
                        <p className="mt-0.5 truncate text-[13px] text-text-muted">
                            {collapsed && previewLine !== ""
                                ? previewLine
                                : meta.subtitle}
                        </p>
                        {refreshError && (
                            <p
                                role="alert"
                                className="mt-1 text-[12px] font-medium text-danger"
                            >
                                {refreshError}
                            </p>
                        )}
                    </div>
                </button>

                <div className="flex w-full items-center justify-end gap-1.5 border-t border-border-subtle/70 pt-2 sm:w-auto sm:shrink-0 sm:border-t-0 sm:pt-0">
                    <button
                        type="button"
                        disabled={refreshing}
                        onClick={() => void handleRefresh()}
                        title="Hitung ulang ringkasan dari data terbaru"
                        className="inline-flex min-h-[44px] min-w-[44px] items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[13.5px] font-medium text-text-secondary transition-colors duration-150 hover:bg-surface-muted hover:text-text-primary disabled:opacity-50 sm:min-h-0 sm:min-w-0 sm:h-9 sm:text-[13px]"
                    >
                        <RotateCcw
                            className={`h-3.5 w-3.5 ${refreshing ? "animate-spin" : ""}`}
                        />
                        <span className="hidden sm:inline">
                            {refreshing ? "Memuat…" : "Perbarui"}
                        </span>
                    </button>
                    <button
                        type="button"
                        onClick={() =>
                            openAssistantPanel({
                                expand: false,
                                showBriefing: active,
                            })
                        }
                        className="inline-flex min-h-[44px] items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-text-primary transition-colors duration-150 hover:border-navy/35 hover:text-navy sm:min-h-0 sm:h-9 sm:px-3 sm:text-[13px]"
                    >
                        <MessageSquareText className="h-3.5 w-3.5" />
                        <span>Tanya</span>
                    </button>
                    <button
                        type="button"
                        onClick={toggleCollapse}
                        aria-expanded={!collapsed}
                        aria-label={
                            collapsed
                                ? "Buka ringkasan harian"
                                : "Tutup ringkasan harian"
                        }
                        className="inline-flex min-h-[44px] shrink-0 items-center justify-center gap-1 rounded-lg bg-surface-muted px-3.5 text-[13.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-border-subtle/70 sm:min-h-0 sm:h-9 sm:px-3 sm:text-[13px]"
                    >
                        <span>{collapsed ? "Detail" : "Tutup"}</span>
                        {collapsed ? (
                            <ChevronDown className="h-3.5 w-3.5" />
                        ) : (
                            <ChevronUp className="h-3.5 w-3.5" />
                        )}
                    </button>
                </div>
            </div>

            {!collapsed && history.length > 1 && (
                <div className="no-scrollbar flex items-center gap-1.5 overflow-x-auto border-t border-border-subtle bg-surface-muted/50 px-4 py-2 sm:px-5">
                    <span className="inline-flex shrink-0 items-center gap-1.5 text-[12px] font-medium text-text-muted">
                        <History className="h-3.5 w-3.5" />
                        Arsip:
                    </span>
                    {history.slice(0, 7).map((item, idx) => {
                        const isSelected = item.id === active.id;
                        return (
                            <button
                                key={item.id}
                                type="button"
                                onClick={() => setActiveId(item.id)}
                                className={`inline-flex min-h-[40px] shrink-0 items-center rounded-md px-3 text-[12.5px] font-medium transition-colors duration-150 sm:min-h-0 sm:h-7 sm:px-2.5 sm:text-[12px] ${
                                    isSelected
                                        ? "bg-navy text-white"
                                        : "border border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-text-primary"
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

            {!collapsed && (
                <div className="space-y-4 border-t border-border-subtle p-4 sm:space-y-5 sm:p-5 lg:p-6">
                    {statsBlock && (
                        <AssistantBlockView block={statsBlock} wide />
                    )}

                    {chartBlocks.length > 0 && (
                        <div
                            className={`grid grid-cols-1 items-start gap-4 sm:gap-5 ${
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

                    <div className="grid grid-cols-1 items-start gap-4 sm:gap-5 lg:grid-cols-12">
                        <div
                            className={`space-y-4 sm:space-y-5 ${listBlocks.length > 0 ? "lg:col-span-7" : "lg:col-span-12"}`}
                        >
                            {tableBlocks.map((b, idx) => (
                                <AssistantBlockView
                                    key={`tb-${idx}`}
                                    block={b}
                                    wide
                                />
                            ))}
                            <div className="rounded-[10px] border border-border-subtle bg-surface p-4 text-[16px] leading-[1.55] sm:p-5 sm:text-[14px] lg:p-6">
                                <AssistantRichText text={active.reply} />
                            </div>
                        </div>

                        {listBlocks.length > 0 && (
                            <div className="space-y-4 sm:space-y-5 lg:col-span-5">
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
                        <div className="no-scrollbar flex items-center gap-2 overflow-x-auto border-t border-border-subtle pt-3.5 pb-0.5 sm:flex-wrap sm:overflow-visible">
                            <span className="mr-0.5 shrink-0 text-[12px] font-medium text-text-muted">
                                Pertanyaan lanjutan:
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
                                    className="inline-flex min-h-[44px] shrink-0 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-text-secondary transition-colors duration-150 hover:border-navy/35 hover:text-navy sm:min-h-0 sm:h-8 sm:px-3 sm:text-[12.5px]"
                                >
                                    <span>{q}</span>
                                    <ArrowRight className="h-3.5 w-3.5" />
                                </button>
                            ))}
                        </div>
                    )}
                </div>
            )}
        </section>
    );
}
