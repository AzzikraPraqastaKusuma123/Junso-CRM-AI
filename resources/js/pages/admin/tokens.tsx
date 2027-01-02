import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    Activity,
    AlertTriangle,
    CheckCircle2,
    Clock,
    Cpu,
    Database,
    Download,
    KeyRound,
    RefreshCw,
    Settings,
    ShieldCheck,
    Sparkles,
    Trash2,
    Zap,
} from "lucide-react";
import { useEffect, useState } from "react";
import { InfoTip, PageHeader, SectionCard } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import type { SharedProps } from "@/types";

type ChannelTokenItem = {
    id: number;
    code: "web_junso" | "shopee" | "tiktok" | "meta";
    name: string;
    shop_name: string;
    external_shop_id: string | null;
    token_type: string;
    is_configured: boolean;
    has_access_token: boolean;
    has_refresh_token: boolean;
    can_refresh: boolean;
    expires_at: string | null;
    remaining_seconds: number | null;
    remaining_label: string;
    status: "active" | "expiring_soon" | "expired" | "unconfigured";
    last_synced_at: string | null;
};

type UsageBucket = {
    requests: number;
    success: number;
    failed: number;
    prompt_tokens: number;
    output_tokens: number;
    thought_tokens: number;
    total_tokens: number;
    avg_latency_ms: number;
};

type AiCheckResult = {
    ok: boolean;
    provider: string;
    model: string;
    model_display_name?: string;
    input_token_limit?: number | null;
    output_token_limit?: number | null;
    http_status?: number | null;
    latency_ms?: number;
    last_test_tokens?: number;
    checked_at: string;
    message: string;
};

type BudgetStatus = {
    daily_limit: number;
    daily_used: number;
    daily_pct: number | null;
    daily_bar_pct: number | null;
    daily_status: "ok" | "warning" | "exceeded" | "unlimited";
    monthly_limit: number;
    monthly_used: number;
    monthly_pct: number | null;
    monthly_bar_pct: number | null;
    monthly_status: "ok" | "warning" | "exceeded" | "unlimited";
};

type DiagnosticsPayload = {
    checked_at: string;
    summary: { ok: number; warn: number; error: number; total: number };
    checks: Array<{
        key: string;
        label: string;
        status: "ok" | "warn" | "error";
        latency_ms: number;
        message: string;
    }>;
};

type BackupItem = {
    filename: string;
    size_bytes: number;
    created_at: string;
};

type TokenMonitorPayload = {
    server_time: string;
    period_days: number;
    channel_tokens: ChannelTokenItem[];
    ai_config: {
        provider: string;
        provider_label: string;
        model: string;
        api_key_set: boolean;
        is_external_ai: boolean;
        last_check: AiCheckResult | null;
    };
    ai_usage: {
        today: UsageBucket;
        period: UsageBucket;
        all_time: UsageBucket;
        budget?: BudgetStatus;
        by_feature: Array<{
            feature: string;
            label: string;
            requests: number;
            prompt_tokens: number;
            output_tokens: number;
            thought_tokens: number;
            total_tokens: number;
            avg_latency_ms: number;
        }>;
        by_model: Array<{
            provider: string;
            model: string;
            requests: number;
            prompt_tokens: number;
            output_tokens: number;
            total_tokens: number;
            avg_latency_ms: number;
        }>;
        daily: Array<{
            date: string;
            label: string;
            requests: number;
            failed: number;
            prompt_tokens: number;
            output_tokens: number;
            total_tokens: number;
        }>;
        recent_logs: Array<{
            id: number;
            user_name: string;
            provider: string;
            model: string;
            feature: string;
            feature_label: string;
            status: "success" | "failed";
            prompt_tokens: number;
            output_tokens: number;
            thought_tokens: number;
            total_tokens: number;
            duration_ms: number;
            http_status: number | null;
            error_message: string | null;
            created_at: string | null;
        }>;
    };
};

type PageProps = SharedProps & {
    monitor: TokenMonitorPayload;
    diagnostics: DiagnosticsPayload | null;
    backups: BackupItem[];
};

function fmtNum(n: number): string {
    return n.toLocaleString("id-ID");
}

function fmtBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

function formatCountdown(
    expiresAt: string | null,
    nowMs: number,
    fallback: string,
): string {
    if (!expiresAt) {
        return fallback;
    }
    const diffSec = Math.floor((new Date(expiresAt).getTime() - nowMs) / 1000);
    const abs = Math.abs(diffSec);
    const d = Math.floor(abs / 86400);
    const h = Math.floor((abs % 86400) / 3600);
    const m = Math.floor((abs % 3600) / 60);
    const s = abs % 60;
    const parts: string[] = [];
    if (d > 0) parts.push(`${d} hari`);
    if (h > 0 || d > 0) parts.push(`${h} jam`);
    parts.push(`${m} mnt`);
    parts.push(`${s} dtk`);
    const text = parts.join(" ");
    return diffSec <= 0 ? `Kedaluwarsa ${text} lalu` : `Sisa ${text}`;
}

function statusPill(status: ChannelTokenItem["status"]): {
    label: string;
    cls: string;
} {
    switch (status) {
        case "active":
            return {
                label: "Login Aktif · Gratis",
                cls: "border-emerald-200 bg-emerald-50 text-emerald-700",
            };
        case "expiring_soon":
            return {
                label: "Segera Diperpanjang",
                cls: "border-amber-200 bg-amber-50 text-amber-800",
            };
        case "expired":
            return {
                label: "Perlu Login Ulang",
                cls: "border-red-200 bg-red-50 text-red-700",
            };
        default:
            return {
                label: "Belum Terhubung",
                cls: "border-border-subtle bg-surface-muted text-text-muted",
            };
    }
}

export default function AdminTokensPage() {
    const props = usePage<PageProps>().props;
    const initial = props.monitor;
    const [data, setData] = useState<TokenMonitorPayload>(initial);
    const [diagnostics, setDiagnostics] = useState<DiagnosticsPayload | null>(
        props.diagnostics ?? null,
    );
    const [backups, setBackups] = useState<BackupItem[]>(props.backups ?? []);
    const [nowMs, setNowMs] = useState<number>(() => Date.now());
    const [busyKey, setBusyKey] = useState<string | null>(null);

    useEffect(() => {
        setData(initial);
    }, [initial]);

    useEffect(() => {
        setDiagnostics(props.diagnostics ?? null);
    }, [props.diagnostics]);

    useEffect(() => {
        setBackups(props.backups ?? []);
    }, [props.backups]);

    // Hitung mundur 1 detik secara langsung berdasarkan timestamp kedaluwarsa asli dari server.
    useEffect(() => {
        const tick = window.setInterval(() => setNowMs(Date.now()), 1000);
        return () => window.clearInterval(tick);
    }, []);

    // Refresh data riil dari server setiap 30 detik saat tab aktif.
    useEffect(() => {
        let cancelled = false;
        const poll = async () => {
            if (document.visibilityState !== "visible") {
                return;
            }
            try {
                const res = await fetch(
                    `/admin/tokens/live?days=${data.period_days}`,
                    {
                        headers: { Accept: "application/json" },
                        credentials: "same-origin",
                    },
                );
                if (!res.ok || cancelled) {
                    return;
                }
                const next = (await res.json()) as TokenMonitorPayload & {
                    diagnostics?: DiagnosticsPayload | null;
                    backups?: BackupItem[];
                };
                if (!cancelled && next?.ai_usage) {
                    setData(next);
                    if (next.diagnostics !== undefined) {
                        setDiagnostics(next.diagnostics);
                    }
                    if (Array.isArray(next.backups)) {
                        setBackups(next.backups);
                    }
                }
            } catch {
                // Abaikan error jaringan sesaat.
            }
        };
        const timer = window.setInterval(poll, 30_000);
        return () => {
            cancelled = true;
            window.clearInterval(timer);
        };
    }, [data.period_days]);

    const changePeriod = (days: number) => {
        router.get(
            "/admin/tokens",
            { days },
            { preserveScroll: true, replace: true },
        );
    };

    const runPost = (key: string, url: string) => {
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusyKey(key),
                onFinish: () => setBusyKey(null),
            },
        );
    };

    const runDelete = (key: string, url: string) => {
        router.delete(url, {
            preserveScroll: true,
            onStart: () => setBusyKey(key),
            onFinish: () => setBusyKey(null),
        });
    };

    const maxDailyTokens = Math.max(
        1,
        ...data.ai_usage.daily.map((d) => d.total_tokens),
    );

    const { ai_config: aiConfig, ai_usage: aiUsage } = data;
    const budget = aiUsage.budget;

    return (
        <>
            <Head title="Monitor Token dan AI" />

            <div className="space-y-4">
                <PageHeader
                    title="Monitor Kunci Login Toko dan Pemakaian Token AI"
                    description="Masa aktif kunci API toko online dan pemakaian token AI."
                    actions={
                        <>
                            <button
                                type="button"
                                disabled={busyKey !== null}
                                onClick={() =>
                                    runPost(
                                        "diagnostics",
                                        "/admin/tokens/diagnostics",
                                    )
                                }
                                className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-60 sm:h-9"
                            >
                                <ShieldCheck className="h-4 w-4" />
                                {busyKey === "diagnostics"
                                    ? "Menguji Semua Jalur..."
                                    : "Uji Semua Jalur (1-Klik)"}
                            </button>
                            <button
                                type="button"
                                disabled={busyKey !== null}
                                onClick={() =>
                                    runPost(
                                        "check-ai",
                                        "/admin/tokens/check-ai",
                                    )
                                }
                                className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted disabled:opacity-60 sm:h-9"
                            >
                                <Sparkles className="h-4 w-4" />
                                {busyKey === "check-ai"
                                    ? "Mengecek API AI..."
                                    : "Cek Token AI"}
                            </button>
                            <Link
                                href="/settings"
                                className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:h-9"
                            >
                                <Settings className="h-4 w-4" />
                                Setelan API
                            </Link>
                        </>
                    }
                />

                {/* 1. Masa Aktif Kunci Login API per Kanal (100% Gratis) */}
                <SectionCard
                    title="Kunci Login API Toko Online"
                    subtitle="Hitung mundur di bawah adalah masa aktif sesi login yang diperpanjang otomatis."
                    action={
                        <Link
                            href="/channels"
                            className="text-xs font-semibold text-navy hover:underline"
                        >
                            Kelola Toko Online →
                        </Link>
                    }
                >
                    <div className="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-3">
                        {data.channel_tokens.map((tk) => {
                            const pill = statusPill(tk.status);
                            const liveCountdown = tk.is_configured
                                ? formatCountdown(
                                      tk.expires_at,
                                      nowMs,
                                      tk.remaining_label,
                                  )
                                : tk.remaining_label;

                            return (
                                <div
                                    key={tk.id}
                                    className="flex flex-col justify-between rounded-xl border border-border-subtle bg-surface-muted/35 p-4"
                                >
                                    <div>
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="text-sm font-semibold text-text-primary">
                                                    {tk.name}
                                                </p>
                                                <p className="truncate text-[11px] text-text-muted">
                                                    {tk.shop_name}
                                                    {tk.external_shop_id
                                                        ? ` · ${tk.external_shop_id}`
                                                        : ""}
                                                </p>
                                            </div>
                                            <span
                                                className={`shrink-0 rounded-md border px-2 py-0.5 text-[11px] font-medium ${pill.cls}`}
                                            >
                                                {pill.label}
                                            </span>
                                        </div>

                                        <div className="mt-3 rounded-lg border border-border-subtle bg-surface px-3 py-2.5">
                                            <p className="flex items-center gap-1.5 text-[11px] font-medium text-text-muted">
                                                <Clock className="h-3.5 w-3.5 shrink-0 text-navy" />
                                                <span>{tk.token_type}</span>
                                                <InfoTip
                                                    text={
                                                        tk.code === "web_junso"
                                                            ? "Kunci penghubung resmi antara CRM dan Website junso.id. Gratis dan berlaku permanen tanpa kedaluwarsa."
                                                            : tk.code === "meta"
                                                              ? "Kunci posting otomatis ke Halaman Facebook dan Instagram Bisnis. Gratis. CRM mengeceknya tiap jam; bila ditolak Meta, Administrator perlu klik Sambungkan Ulang di Setelan API."
                                                              : "Ini adalah kunci sesi keamanan login OAuth, bukan kuota/pulsa berbayar. API toko online 100% gratis dan diperpanjang otomatis sebelum masa aktif 7 harinya habis."
                                                    }
                                                />
                                            </p>
                                            <p className="mt-1 text-sm font-bold text-text-primary tabular-nums">
                                                {liveCountdown}
                                            </p>
                                            {tk.expires_at && (
                                                <p className="mt-0.5 text-[11px] text-text-muted">
                                                    Sesi aktif s/d:{" "}
                                                    <span className="font-medium text-text-primary">
                                                        {formatDateTime(
                                                            tk.expires_at,
                                                        )}
                                                    </span>
                                                </p>
                                            )}
                                            {tk.code !== "web_junso" &&
                                                tk.code !== "meta" &&
                                                tk.is_configured && (
                                                    <p className="mt-1 text-[10px] text-emerald-700">
                                                        100% gratis (bukan kuota
                                                        berbayar) · diperpanjang
                                                        otomatis sebelum habis.
                                                    </p>
                                                )}
                                        </div>

                                        <div className="mt-2.5 flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-text-muted">
                                            <span>
                                                Kunci Login:{" "}
                                                <strong className="text-text-primary">
                                                    {tk.has_access_token
                                                        ? "Tersimpan"
                                                        : "Kosong"}
                                                </strong>
                                            </span>
                                            {tk.code !== "web_junso" &&
                                                tk.code !== "meta" && (
                                                    <span>
                                                        Auto-Perpanjang:{" "}
                                                        <strong className="text-text-primary">
                                                            {tk.has_refresh_token
                                                                ? "Aktif (Otomatis)"
                                                                : "Belum ada"}
                                                        </strong>
                                                    </span>
                                                )}
                                        </div>
                                        <p className="mt-1 text-[11px] text-text-muted">
                                            {tk.code === "meta"
                                                ? "Dicek terakhir: "
                                                : "Sinkron terakhir: "}
                                            {formatDateTime(tk.last_synced_at)}
                                        </p>
                                    </div>

                                    {tk.code === "meta" &&
                                        tk.status !== "active" && (
                                            <a
                                                href="/settings"
                                                className="mt-3 inline-flex w-full items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold text-navy hover:border-navy"
                                            >
                                                Buka Setelan API untuk
                                                Sambungkan Meta
                                            </a>
                                        )}

                                    {tk.can_refresh && (
                                        <button
                                            type="button"
                                            disabled={busyKey !== null}
                                            onClick={() =>
                                                runPost(
                                                    `refresh-${tk.id}`,
                                                    `/channels/${tk.id}/refresh-token`,
                                                )
                                            }
                                            className="mt-3 inline-flex w-full items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold text-navy hover:border-navy disabled:opacity-60"
                                        >
                                            <RefreshCw
                                                className={`h-3.5 w-3.5 ${busyKey === `refresh-${tk.id}` ? "animate-spin" : ""}`}
                                            />
                                            {busyKey === `refresh-${tk.id}`
                                                ? "Memperpanjang..."
                                                : "Perpanjang Sesi Login Sekarang"}
                                        </button>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </SectionCard>

                {/* 2. Status Kunci dan Kapasitas Token AI */}
                <SectionCard
                    title="Status dan Kapasitas Token AI"
                    action={
                        <div className="flex items-center gap-1">
                            {[7, 14, 30, 90].map((d) => (
                                <button
                                    key={d}
                                    type="button"
                                    onClick={() => changePeriod(d)}
                                    className={`rounded-lg px-2.5 py-1 text-[11px] font-semibold transition-colors ${
                                        data.period_days === d
                                            ? "bg-navy text-white"
                                            : "border border-border-subtle bg-surface text-text-muted hover:text-text-primary"
                                    }`}
                                >
                                    {d} hari
                                </button>
                            ))}
                        </div>
                    }
                >
                    <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                        <div className="rounded-xl border border-border-subtle bg-surface-muted/35 p-4 text-xs">
                            <div className="flex items-center justify-between gap-2">
                                <span className="inline-flex items-center gap-1.5 font-semibold text-text-primary">
                                    <Cpu className="h-4 w-4 text-navy" />
                                    Konfigurasi Mesin AI Aktif
                                </span>
                                <span
                                    className={`rounded-md border px-2 py-0.5 text-[11px] font-medium ${
                                        aiConfig.is_external_ai
                                            ? "border-emerald-200 bg-emerald-50 text-success"
                                            : "border-amber-200 bg-[#FFFBEB] text-amber-800"
                                    }`}
                                >
                                    {aiConfig.is_external_ai
                                        ? "Terhubung API Eksternal"
                                        : "Mode Lokal (0 Token API)"}
                                </span>
                            </div>
                            <dl className="mt-3 grid grid-cols-2 gap-2">
                                <div>
                                    <dt className="text-[11px] text-text-muted">
                                        Penyedia AI
                                    </dt>
                                    <dd className="font-semibold text-text-primary">
                                        {aiConfig.provider_label}
                                    </dd>
                                </div>
                                <div className="min-w-0">
                                    <dt className="text-[11px] text-text-muted">
                                        Model Aktif
                                    </dt>
                                    <dd className="break-all font-mono font-semibold text-text-primary">
                                        {aiConfig.model}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-[11px] text-text-muted">
                                        Kunci API
                                    </dt>
                                    <dd className="font-semibold text-text-primary">
                                        {aiConfig.api_key_set
                                            ? "Tersimpan Aman"
                                            : "Belum Diisi"}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-[11px] text-text-muted">
                                        Kapasitas Context / Output
                                    </dt>
                                    <dd className="font-semibold text-text-primary tabular-nums">
                                        {aiConfig.last_check?.input_token_limit
                                            ? `${fmtNum(aiConfig.last_check.input_token_limit)} in / ${fmtNum(aiConfig.last_check.output_token_limit ?? 0)} out`
                                            : 'Klik "Cek Token dan Koneksi AI"'}
                                    </dd>
                                </div>
                            </dl>
                        </div>

                        <div className="rounded-xl border border-border-subtle bg-surface-muted/35 p-4 text-xs">
                            <p className="inline-flex items-center gap-1.5 font-semibold text-text-primary">
                                <Zap className="h-4 w-4 text-navy" />
                                Hasil Pengecekan Langsung Terakhir
                            </p>
                            {aiConfig.last_check ? (
                                <div className="mt-2.5 space-y-1.5">
                                    <div className="flex items-center gap-1.5">
                                        {aiConfig.last_check.ok ? (
                                            <CheckCircle2 className="h-4 w-4 shrink-0 text-emerald-600" />
                                        ) : (
                                            <AlertTriangle className="h-4 w-4 shrink-0 text-red-600" />
                                        )}
                                        <p className="font-semibold text-text-primary">
                                            {aiConfig.last_check.message}
                                        </p>
                                    </div>
                                    <p className="text-[11px] text-text-muted">
                                        Dicek pada:{" "}
                                        {formatDateTime(
                                            aiConfig.last_check.checked_at,
                                        )}
                                        {aiConfig.last_check.http_status
                                            ? ` · HTTP ${aiConfig.last_check.http_status}`
                                            : ""}
                                    </p>
                                </div>
                            ) : (
                                <p className="mt-2.5 text-[11px] text-text-muted">
                                    Belum pernah dicek. Klik tombol{" "}
                                    <strong>Cek Token dan Koneksi AI</strong> di
                                    kanan atas untuk mengecek status Kunci API,
                                    batas kapasitas token model asli, dan
                                    mencatat pemakaian token riil.
                                </p>
                            )}
                            {!aiConfig.is_external_ai && (
                                <p className="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-[11px] text-amber-900">
                                    Saat ini AI masih memakai mesin lokal tanpa
                                    API Key. Jika ingin memakai Gemini / OpenAI
                                    dan melihat pemakaian token riilnya, atur di{" "}
                                    <Link
                                        href="/settings"
                                        className="font-semibold underline"
                                    >
                                        Setelan API
                                    </Link>
                                    .
                                </p>
                            )}
                        </div>
                    </div>

                    {/* 4 Kartu KPI Pemakaian Token AI Riil */}
                    <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        <div className="rounded-xl border border-border-subtle bg-surface p-3.5">
                            <p className="text-[11px] font-medium text-text-muted">
                                Token AI Hari Ini
                                <InfoTip text="Jumlah token input + output asli yang dilaporkan langsung oleh API Gemini / OpenAI setiap kali fitur AI dipanggil. Ini angka asli, bukan perkiraan." />
                            </p>
                            <p className="mt-1 text-[19px] font-semibold text-navy tabular-nums sm:text-[20px]">
                                {fmtNum(aiUsage.today.total_tokens)}
                            </p>
                            <p className="mt-1 text-[11px] text-text-muted tabular-nums">
                                {fmtNum(aiUsage.today.prompt_tokens)} input ·{" "}
                                {fmtNum(aiUsage.today.output_tokens)} output ·{" "}
                                {fmtNum(aiUsage.today.requests)} panggilan
                            </p>
                        </div>

                        <div className="rounded-xl border border-border-subtle bg-surface p-3.5">
                            <p className="text-[11px] font-medium text-text-muted">
                                Token AI ({data.period_days} Hari Terakhir)
                            </p>
                            <p className="mt-1 text-[19px] font-semibold text-navy tabular-nums sm:text-[20px]">
                                {fmtNum(aiUsage.period.total_tokens)}
                            </p>
                            <p className="mt-1 text-[11px] text-text-muted tabular-nums">
                                {fmtNum(aiUsage.period.prompt_tokens)} in ·{" "}
                                {fmtNum(aiUsage.period.output_tokens)} out
                                {aiUsage.period.thought_tokens > 0
                                    ? ` · ${fmtNum(aiUsage.period.thought_tokens)} thinking`
                                    : ""}
                            </p>
                        </div>

                        <div className="rounded-xl border border-border-subtle bg-surface p-3.5">
                            <p className="text-[11px] font-medium text-text-muted">
                                Total Token Sepanjang Waktu
                            </p>
                            <p className="mt-1 text-[19px] font-semibold text-text-primary tabular-nums sm:text-[20px]">
                                {fmtNum(aiUsage.all_time.total_tokens)}
                            </p>
                            <p className="mt-1 text-[11px] text-text-muted tabular-nums">
                                {fmtNum(aiUsage.all_time.success)} sukses ·{" "}
                                {fmtNum(aiUsage.all_time.failed)} gagal
                            </p>
                        </div>

                        <div className="rounded-xl border border-border-subtle bg-surface p-3.5">
                            <p className="text-[11px] font-medium text-text-muted">
                                Rata-Rata Respon API ({data.period_days} Hari)
                            </p>
                            <p className="mt-1 text-[19px] font-semibold text-text-primary tabular-nums sm:text-[20px]">
                                {aiUsage.period.avg_latency_ms > 0
                                    ? `${fmtNum(aiUsage.period.avg_latency_ms)} ms`
                                    : "–"}
                            </p>
                            <p className="mt-1 text-[11px] text-text-muted tabular-nums">
                                Total {fmtNum(aiUsage.period.requests)}{" "}
                                panggilan API tercatat
                            </p>
                        </div>
                    </div>

                    {/* Batas Kuota Token AI Harian dan Bulanan */}
                    {budget && (
                        <div className="mt-4 grid grid-cols-1 gap-3 md:grid-cols-2">
                            {(
                                [
                                    {
                                        title: "Batas Kuota Token AI Harian",
                                        used: budget.daily_used,
                                        limit: budget.daily_limit,
                                        pct: budget.daily_pct,
                                        bar: budget.daily_bar_pct,
                                        status: budget.daily_status,
                                    },
                                    {
                                        title: "Batas Kuota Token AI Bulanan",
                                        used: budget.monthly_used,
                                        limit: budget.monthly_limit,
                                        pct: budget.monthly_pct,
                                        bar: budget.monthly_bar_pct,
                                        status: budget.monthly_status,
                                    },
                                ] as const
                            ).map((b) => {
                                const barCls =
                                    b.status === "exceeded"
                                        ? "bg-red-600"
                                        : b.status === "warning"
                                          ? "bg-amber-500"
                                          : "bg-emerald-600";
                                return (
                                    <div
                                        key={b.title}
                                        className="rounded-xl border border-border-subtle bg-surface p-3.5 text-xs"
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <span className="font-semibold text-text-primary">
                                                {b.title}
                                            </span>
                                            <span className="text-[11px] font-semibold tabular-nums text-text-muted">
                                                {b.limit > 0
                                                    ? `${fmtNum(b.used)} / ${fmtNum(b.limit)} (${b.pct}%)`
                                                    : `${fmtNum(b.used)} token · Tanpa batas`}
                                            </span>
                                        </div>
                                        <div className="mt-2 h-2 w-full overflow-hidden rounded-full bg-surface-muted">
                                            <div
                                                className={`h-full rounded-full transition-all ${b.limit > 0 ? barCls : "bg-navy/40"}`}
                                                style={{
                                                    width: `${b.limit > 0 ? Math.max(2, b.bar ?? 0) : b.used > 0 ? 15 : 0}%`,
                                                }}
                                            />
                                        </div>
                                        <p className="mt-1.5 text-[11px] text-text-muted">
                                            {b.limit > 0
                                                ? b.status === "exceeded"
                                                    ? "Batas tercapai — Alert Kritis aktif dikirim ke Administrator."
                                                    : b.status === "warning"
                                                      ? "Mendekati batas (≥ 80%) — Alert Peringatan aktif."
                                                      : "Pemakaian aman dalam batas kuota."
                                                : "Atur batas harian/bulanan di Setelan API untuk peringatan biaya otomatis."}
                                        </p>
                                    </div>
                                );
                            })}
                        </div>
                    )}

                    {/* Grafik Pemakaian Token Harian 14 Hari */}
                    <div className="mt-4 rounded-[10px] border border-border-subtle bg-surface p-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <p className="text-[13.5px] font-semibold text-text-primary">
                                Pemakaian Token AI Harian (14 Hari Terakhir)
                            </p>
                            <p className="text-[12px] text-text-muted">
                                Sumber: metadata resmi respons API
                            </p>
                        </div>
                        <div className="mt-3 overflow-x-auto pb-1">
                            <div className="relative grid min-w-[460px] grid-cols-14 items-end gap-1.5 border-b border-border-subtle pt-2 pb-1">
                                {aiUsage.daily.map((day) => {
                                    const pct = Math.max(
                                        day.total_tokens > 0 ? 8 : 2,
                                        Math.round(
                                            (day.total_tokens /
                                                maxDailyTokens) *
                                                100,
                                        ),
                                    );
                                    return (
                                        <div
                                            key={day.date}
                                            title={`${day.label}: ${fmtNum(day.total_tokens)} token (${day.requests} panggilan)`}
                                            className="flex flex-col items-center gap-1.5"
                                        >
                                            <div className="flex h-24 w-full items-end justify-center">
                                                <div
                                                    style={{
                                                        height: `${pct}%`,
                                                    }}
                                                    className={`w-full max-w-5 rounded-t-[4px] transition-all duration-150 ${
                                                        day.total_tokens > 0
                                                            ? "bg-navy"
                                                            : "bg-surface-muted"
                                                    }`}
                                                />
                                            </div>
                                            <span className="text-[11px] text-text-muted tabular-nums">
                                                {day.label}
                                            </span>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    </div>
                </SectionCard>

                {/* 3. Rincian per Fitur dan per Model */}
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <SectionCard
                        title={`Pemakaian per Fitur (${data.period_days} Hari)`}
                    >
                        {aiUsage.by_feature.length === 0 ? (
                            <p className="py-6 text-center text-xs text-text-muted">
                                Belum ada panggilan API AI tercatat pada periode
                                ini.
                            </p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[460px] text-xs tabular-nums">
                                    <thead className="border-b border-border-subtle text-[11px] text-text-muted">
                                        <tr>
                                            <th className="py-2 text-left font-medium">
                                                Fitur
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Panggilan
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Input
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Output
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Total Token
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle/60">
                                        {aiUsage.by_feature.map((f) => (
                                            <tr key={f.feature}>
                                                <td className="py-2 font-medium text-text-primary">
                                                    {f.label}
                                                </td>
                                                <td className="py-2 text-right">
                                                    {fmtNum(f.requests)}
                                                </td>
                                                <td className="py-2 text-right text-text-muted">
                                                    {fmtNum(f.prompt_tokens)}
                                                </td>
                                                <td className="py-2 text-right text-text-muted">
                                                    {fmtNum(f.output_tokens)}
                                                </td>
                                                <td className="py-2 text-right font-semibold text-navy">
                                                    {fmtNum(f.total_tokens)}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </SectionCard>

                    <SectionCard
                        title={`Pemakaian per Model (${data.period_days} Hari)`}
                    >
                        {aiUsage.by_model.length === 0 ? (
                            <p className="py-6 text-center text-xs text-text-muted">
                                Belum ada pemakaian model AI eksternal tercatat.
                            </p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[460px] text-xs tabular-nums">
                                    <thead className="border-b border-border-subtle text-[11px] text-text-muted">
                                        <tr>
                                            <th className="py-2 text-left font-medium">
                                                Model
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Panggilan
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Rata-rata
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Total Token
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle/60">
                                        {aiUsage.by_model.map((m) => (
                                            <tr
                                                key={`${m.provider}:${m.model}`}
                                            >
                                                <td className="py-2">
                                                    <span className="font-mono font-medium text-text-primary">
                                                        {m.model}
                                                    </span>
                                                    <span className="ml-1.5 rounded bg-surface-muted px-1.5 py-0.5 text-[10px] uppercase text-text-muted">
                                                        {m.provider}
                                                    </span>
                                                </td>
                                                <td className="py-2 text-right">
                                                    {fmtNum(m.requests)}
                                                </td>
                                                <td className="py-2 text-right text-text-muted">
                                                    {fmtNum(m.avg_latency_ms)}{" "}
                                                    ms
                                                </td>
                                                <td className="py-2 text-right font-semibold text-navy">
                                                    {fmtNum(m.total_tokens)}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </SectionCard>
                </div>

                {/* 4. Log Panggilan API AI Riil */}
                <SectionCard
                    title="Log Panggilan API AI Terbaru (30 Terakhir)"
                    action={
                        <span className="inline-flex items-center gap-1 text-[11px] text-text-muted">
                            <Activity className="h-3.5 w-3.5" />
                            Auto-refresh 30 dtk
                        </span>
                    }
                >
                    {aiUsage.recent_logs.length === 0 ? (
                        <div className="flex flex-col items-center justify-center py-8 text-center">
                            <KeyRound className="h-7 w-7 text-text-muted/60" />
                            <p className="mt-2 text-xs font-medium text-text-primary">
                                Belum ada panggilan API AI tercatat
                            </p>
                            <p className="mt-0.5 max-w-md text-[11px] text-text-muted">
                                Begitu Asisten AI, Analisis LIVE, Analisis
                                Pelanggan, atau tombol Cek Token AI dijalankan
                                dengan Kunci API Gemini/OpenAI, angka token riil
                                langsung muncul di tabel ini.
                            </p>
                        </div>
                    ) : (
                        <>
                            <div className="space-y-2 md:hidden">
                                {aiUsage.recent_logs.map((row) => (
                                    <div
                                        key={row.id}
                                        className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs tabular-nums"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="font-semibold text-text-primary">
                                                    {row.feature_label}
                                                </p>
                                                <p className="text-[11px] text-text-muted">
                                                    {row.user_name} ·{" "}
                                                    {formatDateTime(row.created_at)}
                                                </p>
                                            </div>
                                            <span
                                                className={`inline-flex shrink-0 rounded-full border px-2 py-0.5 text-[10px] font-semibold ${
                                                    row.status === "success"
                                                        ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                        : "border-red-200 bg-red-50 text-red-700"
                                                }`}
                                            >
                                                {row.status === "success"
                                                    ? `OK${row.http_status ? ` ${row.http_status}` : ""}`
                                                    : `Gagal${row.http_status ? ` ${row.http_status}` : ""}`}
                                            </span>
                                        </div>
                                        {row.error_message && (
                                            <p className="mt-1.5 text-[11px] text-danger">
                                                {row.error_message}
                                            </p>
                                        )}
                                        <div className="mt-2 flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle/70 pt-2 text-[11px] text-text-muted">
                                            <span className="font-mono text-text-secondary">
                                                {row.model}
                                            </span>
                                            <span>
                                                In {fmtNum(row.prompt_tokens)} · Out{" "}
                                                {fmtNum(row.output_tokens)} ·{" "}
                                                <strong className="text-navy">
                                                    {fmtNum(row.total_tokens)} tok
                                                </strong>{" "}
                                                ({fmtNum(row.duration_ms)} ms)
                                            </span>
                                        </div>
                                    </div>
                                ))}
                            </div>

                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full min-w-[760px] text-xs tabular-nums">
                                    <thead className="border-b border-border-subtle text-[11px] text-text-muted">
                                        <tr>
                                            <th className="py-2 text-left font-medium">
                                                Waktu
                                            </th>
                                            <th className="py-2 text-left font-medium">
                                                Fitur dan Pengguna
                                            </th>
                                            <th className="py-2 text-left font-medium">
                                                Model
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Input
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Output
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Total Token
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Durasi
                                            </th>
                                            <th className="py-2 text-right font-medium">
                                                Status
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle/60">
                                        {aiUsage.recent_logs.map((row) => (
                                            <tr key={row.id}>
                                                <td className="py-2 whitespace-nowrap text-text-secondary">
                                                    {formatDateTime(row.created_at)}
                                                </td>
                                                <td className="py-2">
                                                    <p className="font-medium text-text-primary">
                                                        {row.feature_label}
                                                    </p>
                                                    <p className="text-[11px] text-text-muted">
                                                        {row.user_name}
                                                        {row.error_message
                                                            ? ` · ${row.error_message}`
                                                            : ""}
                                                    </p>
                                                </td>
                                                <td className="py-2 font-mono text-[11px] text-text-secondary">
                                                    {row.model}
                                                </td>
                                                <td className="py-2 text-right">
                                                    {fmtNum(row.prompt_tokens)}
                                                </td>
                                                <td className="py-2 text-right">
                                                    {fmtNum(row.output_tokens)}
                                                </td>
                                                <td className="py-2 text-right font-semibold text-navy">
                                                    {fmtNum(row.total_tokens)}
                                                </td>
                                                <td className="py-2 text-right text-text-muted">
                                                    {fmtNum(row.duration_ms)} ms
                                                </td>
                                                <td className="py-2 text-right">
                                                    <span
                                                        className={`inline-flex rounded-full border px-2 py-0.5 text-[10px] font-semibold ${
                                                            row.status === "success"
                                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                                : "border-red-200 bg-red-50 text-red-700"
                                                        }`}
                                                    >
                                                        {row.status === "success"
                                                            ? `OK${row.http_status ? ` ${row.http_status}` : ""}`
                                                            : `Gagal${row.http_status ? ` ${row.http_status}` : ""}`}
                                                    </span>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </>
                    )}
                </SectionCard>
                {/* 5. Diagnostik Koneksi Penuh (1-Klik) dan Auto-Backup Database */}
                <div className="grid grid-cols-1 gap-4 xl:grid-cols-2">
                    <SectionCard
                        title="Diagnostik Seluruh Jalur Koneksi (Real-Time)"
                        action={
                            <button
                                type="button"
                                disabled={busyKey !== null}
                                onClick={() =>
                                    runPost(
                                        "diagnostics",
                                        "/admin/tokens/diagnostics",
                                    )
                                }
                                className="inline-flex items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-xs font-semibold text-navy hover:border-navy disabled:opacity-60"
                            >
                                <ShieldCheck className="h-3.5 w-3.5" />
                                {busyKey === "diagnostics"
                                    ? "Menguji..."
                                    : "Jalankan Uji Penuh"}
                            </button>
                        }
                    >
                        {!diagnostics ? (
                            <div className="py-6 text-center text-xs text-text-muted">
                                Klik <strong>Jalankan Uji Penuh</strong> untuk
                                mengetes Database, Scheduler, Website Bridge,
                                TikTok Shop, Shopee, AI API, dan Alert Admin
                                sekaligus secara real-time.
                            </div>
                        ) : (
                            <div className="space-y-2.5">
                                <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-surface-muted/60 px-3 py-2 text-[11px]">
                                    <span className="font-semibold text-text-primary">
                                        {diagnostics.summary.ok} Normal ·{" "}
                                        {diagnostics.summary.warn} Peringatan ·{" "}
                                        {diagnostics.summary.error} Error
                                    </span>
                                    <span className="text-text-muted">
                                        Terakhir:{" "}
                                        {formatDateTime(diagnostics.checked_at)}
                                    </span>
                                </div>
                                <div className="space-y-2">
                                    {diagnostics.checks.map((c) => {
                                        const badgeCls =
                                            c.status === "ok"
                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                : c.status === "warn"
                                                  ? "border-amber-200 bg-amber-50 text-amber-800"
                                                  : "border-red-200 bg-red-50 text-red-700";
                                        const label =
                                            c.status === "ok"
                                                ? "Normal"
                                                : c.status === "warn"
                                                  ? "Perhatian"
                                                  : "Error";
                                        return (
                                            <div
                                                key={c.key}
                                                className="rounded-lg border border-border-subtle bg-surface px-3 py-2 text-xs"
                                            >
                                                <div className="flex flex-wrap items-center justify-between gap-1.5">
                                                    <span className="font-semibold text-text-primary">
                                                        {c.label}
                                                    </span>
                                                    <div className="flex items-center gap-1.5">
                                                        <span className="text-[11px] text-text-muted tabular-nums">
                                                            {fmtNum(
                                                                c.latency_ms,
                                                            )}{" "}
                                                            ms
                                                        </span>
                                                        <span
                                                            className={`rounded-full border px-2 py-0.5 text-[10px] font-semibold ${badgeCls}`}
                                                        >
                                                            {label}
                                                        </span>
                                                    </div>
                                                </div>
                                                <p className="mt-1 break-words text-[11px] text-text-muted">
                                                    {c.message}
                                                </p>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        )}
                    </SectionCard>

                    <SectionCard
                        title="Backup Database Otomatis (.sql.gz)"
                        action={
                            <button
                                type="button"
                                disabled={busyKey !== null}
                                onClick={() =>
                                    runPost("backup", "/admin/tokens/backup")
                                }
                                className="inline-flex items-center gap-1.5 rounded-lg bg-navy px-2.5 py-1 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                <Database className="h-3.5 w-3.5" />
                                {busyKey === "backup"
                                    ? "Membuat Backup..."
                                    : "Buat Backup Sekarang"}
                            </button>
                        }
                    >
                        <p className="mb-3 text-[11px] leading-relaxed text-text-muted">
                            Jadwal otomatis berjalan setiap hari pukul{" "}
                            <strong>02.30 WIB</strong> dan menyimpan riwayat 14
                            hari terakhir secara terkompresi di server. Anda
                            juga bisa membuat dan mengunduh backup kapan saja.
                        </p>
                        {backups.length === 0 ? (
                            <div className="rounded-xl border border-dashed border-border-subtle py-6 text-center text-xs text-text-muted">
                                Belum ada file backup tersimpan. Klik{" "}
                                <strong>Buat Backup Sekarang</strong> untuk
                                membuat salinan penuh database.
                            </div>
                        ) : (
                            <div className="space-y-2">
                                {backups.map((b) => (
                                    <div
                                        key={b.filename}
                                        className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border-subtle bg-surface px-3 py-2 text-xs"
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate font-mono text-[11px] font-semibold text-text-primary">
                                                {b.filename}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                {fmtBytes(b.size_bytes)} ·{" "}
                                                {formatDateTime(b.created_at)}
                                            </p>
                                        </div>
                                        <div className="flex shrink-0 items-center gap-1.5">
                                            <a
                                                href={`/admin/tokens/backups/${encodeURIComponent(b.filename)}`}
                                                className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 text-[11px] font-semibold text-navy hover:border-navy"
                                            >
                                                <Download className="h-3.5 w-3.5" />
                                                Unduh
                                            </a>
                                            <button
                                                type="button"
                                                disabled={busyKey !== null}
                                                onClick={() => {
                                                    if (
                                                        window.confirm(
                                                            `Hapus file backup ${b.filename}?`,
                                                        )
                                                    ) {
                                                        runDelete(
                                                            `del-${b.filename}`,
                                                            `/admin/tokens/backups/${encodeURIComponent(b.filename)}`,
                                                        );
                                                    }
                                                }}
                                                className="inline-flex h-8 items-center gap-1 rounded-lg border border-red-200 bg-red-50 px-2 text-[11px] font-semibold text-red-700 hover:bg-red-100 disabled:opacity-60"
                                                aria-label={`Hapus ${b.filename}`}
                                            >
                                                <Trash2 className="h-3.5 w-3.5" />
                                            </button>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                </div>
            </div>
        </>
    );
}
