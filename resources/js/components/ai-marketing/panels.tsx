import { router, useForm } from "@inertiajs/react";
import {
    BarChart3,
    CheckCircle2,
    ChevronDown,
    CircleAlert,
    Film,
    Plus,
    Presentation,
    Settings2,
    Sparkles,
    Trash2,
    TriangleAlert,
    Upload,
    X,
} from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
import type { FormEvent } from "react";
import { AssistantAvatar } from "@/components/assistant-avatar";
import { formatBytes, VIDEO_EXTENSIONS, VIDEO_MAX_MB } from "@/components/not/file-rules";
import { SidePanel } from "@/components/side-panel";
import { Segmented, Tabs } from "@/components/ui";
import type { Agent, AgentKey, Recipient } from "./shared";
import {
    AgentAvatar,
    Callout,
    ConversionGuidePanel,
    RecipientAvatar,
} from "./shared";

const inputCls =
    "w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy";
const labelCls = "mb-1 block text-xs font-semibold text-text-primary";
const hintCls = "mt-1 text-[11px] text-text-muted";

export type RecipientOption = Recipient & { id: number; role_label: string };

const EVERYONE: Recipient = {
    id: null,
    name: "Semua Staf",
    avatar_url: null,
    avatar_preset: null,
    variant: "team",
};

export type ProductOption = {
    id: number;
    name: string;
    sku: string;
    stock: number;
    low: boolean;
    has_facts: boolean;
};

function ChoiceGrid<T extends string>({
    options,
    value,
    onChange,
    label,
}: {
    options: Record<T, string>;
    value: T;
    onChange: (next: T) => void;
    label: string;
}) {
    return (
        <div
            role="radiogroup"
            aria-label={label}
            className="grid grid-cols-2 gap-1.5"
        >
            {(Object.keys(options) as T[]).map((key) => {
                const active = key === value;

                return (
                    <button
                        key={key}
                        type="button"
                        role="radio"
                        aria-checked={active}
                        onClick={() => onChange(key)}
                        className={`rounded-xl border px-3 py-2 text-left text-[13px] font-medium transition ${
                            active
                                ? "border-navy bg-navy/[0.05] text-navy"
                                : "border-border-subtle bg-surface text-text-primary hover:border-navy/40"
                        }`}
                    >
                        {options[key]}
                    </button>
                );
            })}
        </div>
    );
}

function Switch({
    checked,
    onChange,
    label,
    description,
    icon,
}: {
    checked: boolean;
    onChange: (next: boolean) => void;
    label: string;
    description: string;
    icon?: React.ReactNode;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            onClick={() => onChange(!checked)}
            className={`flex w-full items-start gap-3 rounded-xl border p-3 text-left transition ${
                checked
                    ? "border-navy/40 bg-navy/[0.04]"
                    : "border-border-subtle bg-surface hover:border-navy/30"
            }`}
        >
            <span
                className={`mt-0.5 inline-flex h-5 w-9 shrink-0 items-center rounded-full p-0.5 transition ${
                    checked ? "bg-navy" : "bg-slate-300"
                }`}
            >
                <span
                    className={`h-4 w-4 rounded-full bg-white shadow transition ${
                        checked ? "translate-x-4" : ""
                    }`}
                />
            </span>
            <span className="min-w-0">
                <span className="flex items-center gap-1.5 text-[13px] font-semibold text-text-primary">
                    {icon}
                    {label}
                </span>
                <span className="mt-0.5 block text-xs text-text-muted">
                    {description}
                </span>
            </span>
        </button>
    );
}

// ---------------------------------------------------------------------
// Brief pekerjaan baru
// ---------------------------------------------------------------------

function readXsrfToken(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return m ? decodeURIComponent(m[1]) : "";
}

function isAcceptedVideoFile(file: File): boolean {
    const ext = file.name.split(".").pop()?.toLowerCase() ?? "";

    return (
        file.type.startsWith("video/") ||
        VIDEO_EXTENSIONS.includes(ext)
    );
}

type KpiDraft = {
    impressions: string;
    link_clicks: string;
    landing_page_views: string;
    conversions: string;
    ad_spend: string;
    revenue: string;
    target_link_clicks: string;
    target_conversions: string;
    target_cvr: string;
    target_cpa: string;
    target_roas: string;
};

const EMPTY_KPI: KpiDraft = {
    impressions: "",
    link_clicks: "",
    landing_page_views: "",
    conversions: "",
    ad_spend: "",
    revenue: "",
    target_link_clicks: "1500",
    target_conversions: "100",
    target_cvr: "5",
    target_cpa: "30000",
    target_roas: "3",
};

const toOptNum = (v: string): number | null => {
    const t = v.trim();
    if (t === "") return null;
    const n = Number(t);

    return Number.isFinite(n) && n >= 0 ? n : null;
};

function buildKpiPayload(kpi: KpiDraft): Record<string, number | null> | null {
    const actuals = [
        kpi.impressions,
        kpi.link_clicks,
        kpi.landing_page_views,
        kpi.conversions,
        kpi.ad_spend,
        kpi.revenue,
    ].map(toOptNum);

    if (actuals.every((v) => v === null)) {
        return null;
    }

    return {
        impressions: actuals[0],
        link_clicks: actuals[1],
        landing_page_views: actuals[2],
        conversions: actuals[3],
        ad_spend: actuals[4],
        revenue: actuals[5],
        target_link_clicks: toOptNum(kpi.target_link_clicks),
        target_conversions: toOptNum(kpi.target_conversions),
        target_cvr: toOptNum(kpi.target_cvr),
        target_cpa: toOptNum(kpi.target_cpa),
        target_roas: toOptNum(kpi.target_roas),
    };
}

export function BriefPanel({
    agents,
    products,
    goals,
    platforms,
    initialTarget,
    initialMode = "ide",
    initialNotes = "",
    canDemo,
    usage,
    aiReady,
    aiProvider = "gemini",
    maxDirectUploadBytes = 1500000,
    readiness,
    recipients,
    defaultRecipient,
    onClose,
}: {
    agents: Agent[];
    products: ProductOption[];
    goals: Record<string, string>;
    platforms: Record<string, string>;
    initialTarget: AgentKey;
    initialMode?: "ide" | "video";
    initialNotes?: string;
    canDemo: boolean;
    usage: { today: number; limit: number };
    aiReady: boolean;
    aiProvider?: string;
    maxDirectUploadBytes?: number;
    readiness: {
        brand: boolean;
        products_total: number;
        products_filled: number;
    };
    recipients: RecipientOption[];
    defaultRecipient: number | null;
    onClose: () => void;
}) {
    const [mode, setMode] = useState<"ide" | "video">(initialMode);
    const [videoFile, setVideoFile] = useState<File | null>(null);
    const [videoError, setVideoError] = useState<string | null>(null);
    const [uploadPct, setUploadPct] = useState<number | null>(null);
    const [dragging, setDragging] = useState(false);
    const abortRef = useRef<AbortController | null>(null);
    const fileInputRef = useRef<HTMLInputElement | null>(null);

    const [kpiOpen, setKpiOpen] = useState(false);

    const form = useForm({
        target: initialTarget as string,
        recipient_id: defaultRecipient === null ? "" : String(defaultRecipient),
        product_id: "",
        goal: "penjualan",
        platform: "tiktok",
        content_count: initialMode === "video" ? 1 : 2,
        notes: initialNotes.slice(0, 1000),
        mode: initialMode as string,
        kpi: { ...EMPTY_KPI },
        video: null as File | null,
        uploaded_video_token: "",
        uploaded_video_name: "",
        uploaded_video_mime: "",
    });
    const kpiPreview = useMemo(() => {
        const imp = toOptNum(form.data.kpi.impressions);
        const clicks = toOptNum(form.data.kpi.link_clicks);
        const conv = toOptNum(form.data.kpi.conversions);
        const spend = toOptNum(form.data.kpi.ad_spend);
        const rev = toOptNum(form.data.kpi.revenue);

        return {
            cvr:
                clicks !== null && clicks > 0 && conv !== null
                    ? `${((conv / clicks) * 100).toFixed(1).replace(".", ",")}%`
                    : "-",
            cpa:
                conv !== null && conv > 0 && spend !== null
                    ? `Rp ${Math.round(spend / conv).toLocaleString("id-ID")}`
                    : "-",
            roas:
                spend !== null && spend > 0 && rev !== null
                    ? `${(rev / spend).toFixed(1).replace(".", ",")}`
                    : "-",
            ctr:
                imp !== null && imp > 0 && clicks !== null
                    ? `${((clicks / imp) * 100).toFixed(2).replace(/\.?0+$/, "").replace(".", ",")}%`
                    : "-",
        };
    }, [form.data.kpi]);
    const [demo, setDemo] = useState(false);
    const previewUrl = useMemo(
        () => (videoFile ? URL.createObjectURL(videoFile) : null),
        [videoFile],
    );
    useEffect(() => {
        return () => {
            if (previewUrl) URL.revokeObjectURL(previewUrl);
        };
    }, [previewUrl]);

    const targetIdx = agents.findIndex((a) => a.key === form.data.target);
    const working = agents.slice(0, targetIdx + 1);
    const limitReached = usage.today >= usage.limit;
    const isVideoMode = mode === "video";
    const missingGeminiForVideo =
        isVideoMode && aiReady && aiProvider !== "gemini";
    const blocked =
        (!demo || isVideoMode) &&
        (!aiReady || limitReached || missingGeminiForVideo);
    const product = products.find((p) => String(p.id) === form.data.product_id);
    const recipient =
        recipients.find((r) => String(r.id) === form.data.recipient_id) ??
        EVERYONE;
    const firstError = videoError || Object.values(form.errors)[0];

    const pickVideo = (file: File | null) => {
        if (!file) return;
        if (!isAcceptedVideoFile(file)) {
            setVideoError(
                "Pilih file video (MP4, MOV, WebM, MKV, atau AVI).",
            );
            return;
        }
        if (file.size > VIDEO_MAX_MB * 1024 * 1024) {
            setVideoError(`Ukuran video maksimal ${VIDEO_MAX_MB} MB.`);
            return;
        }
        setVideoError(null);
        setVideoFile(file);
    };

    const uploadInChunks = async (file: File) => {
        const chunkSize = Math.max(
            262144,
            Math.min(1024 * 1024, Math.floor(maxDirectUploadBytes * 0.7)),
        );
        const totalChunks = Math.max(1, Math.ceil(file.size / chunkSize));
        const uploadId = `v${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
        const controller = new AbortController();
        abortRef.current = controller;
        setUploadPct(0);

        let token = "";
        let name = file.name;
        let mime = file.type || "video/mp4";

        try {
            for (let i = 0; i < totalChunks; i++) {
                const start = i * chunkSize;
                const end = Math.min(file.size, start + chunkSize);
                const fd = new FormData();
                fd.append("upload_id", uploadId);
                fd.append("chunk_index", String(i));
                fd.append("total_chunks", String(totalChunks));
                fd.append("file_name", file.name);
                fd.append("file_mime", file.type || "video/mp4");
                fd.append("chunk", file.slice(start, end), `${file.name}.part`);

                const res = await fetch("/ai-marketing/videos/chunk", {
                    method: "POST",
                    headers: {
                        Accept: "application/json",
                        "X-XSRF-TOKEN": readXsrfToken(),
                    },
                    body: fd,
                    signal: controller.signal,
                });
                const json = (await res.json().catch(() => ({}))) as {
                    complete?: boolean;
                    token?: string;
                    name?: string;
                    mime?: string;
                    message?: string;
                };
                if (!res.ok) {
                    throw new Error(
                        json.message || "Gagal mengunggah potongan video.",
                    );
                }
                setUploadPct(Math.round(((i + 1) / totalChunks) * 100));
                if (json.complete && json.token) {
                    token = json.token;
                    name = json.name ?? name;
                    mime = json.mime ?? mime;
                }
            }
        } finally {
            abortRef.current = null;
        }

        if (!token) {
            throw new Error("Video belum selesai disusun di server.");
        }

        return { token, name, mime };
    };

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        setVideoError(null);
        const payload = {
            target: form.data.target,
            goal: form.data.goal,
            platform: form.data.platform,
            content_count: form.data.content_count,
            ...(form.data.product_id !== ""
                ? { product_id: Number(form.data.product_id) }
                : {}),
            ...(form.data.recipient_id !== ""
                ? { recipient_id: Number(form.data.recipient_id) }
                : {}),
        };

        if (!isVideoMode && demo) {
            router.get("/ai-marketing/demo", payload);

            return;
        }

        if (isVideoMode) {
            if (!videoFile) {
                setVideoError("Pilih video terlebih dahulu untuk dianalisis.");

                return;
            }
            if (videoFile.size > maxDirectUploadBytes) {
                try {
                    const staged = await uploadInChunks(videoFile);
                    setUploadPct(null);
                    router.post(
                        "/ai-marketing/jobs",
                        {
                            mode: "video",
                            target: form.data.target,
                            goal: form.data.goal,
                            platform: form.data.platform,
                            content_count: form.data.content_count,
                            notes: form.data.notes,
                            product_id:
                                form.data.product_id === ""
                                    ? null
                                    : Number(form.data.product_id),
                            recipient_id:
                                form.data.recipient_id === ""
                                    ? null
                                    : Number(form.data.recipient_id),
                            uploaded_video_token: staged.token,
                            uploaded_video_name: staged.name,
                            uploaded_video_mime: staged.mime,
                            kpi: buildKpiPayload(form.data.kpi),
                        },
                        {
                            preserveScroll: true,
                            onError: (errs) =>
                                setVideoError(
                                    Object.values(errs)[0] ??
                                        "Gagal memulai analisis video.",
                                ),
                        },
                    );
                } catch (err) {
                    setUploadPct(null);
                    if (
                        err instanceof DOMException &&
                        err.name === "AbortError"
                    ) {
                        setVideoError("Unggahan video dibatalkan.");
                    } else {
                        setVideoError(
                            err instanceof Error
                                ? err.message
                                : "Video gagal diunggah.",
                        );
                    }
                }

                return;
            }
        }

        form.transform((data) => ({
            ...data,
            mode,
            kpi: buildKpiPayload(data.kpi),
            video: isVideoMode ? videoFile : null,
            product_id: data.product_id === "" ? null : Number(data.product_id),
            recipient_id:
                data.recipient_id === "" ? null : Number(data.recipient_id),
        }));
        form.post("/ai-marketing/jobs", {
            preserveScroll: true,
            forceFormData: isVideoMode,
            onProgress: (p) => {
                if (isVideoMode && p?.percentage != null) {
                    setUploadPct(Math.min(100, Math.round(p.percentage)));
                }
            },
            onFinish: () => setUploadPct(null),
        });
    };

    return (
        <SidePanel
            title={
                <span className="flex items-center gap-2">
                    <AssistantAvatar size={22} shape="circle" />
                    Mulai pekerjaan baru
                </span>
            }
            description="Isi brief singkat. Tim bekerja berurutan dan saling memeriksa."
            onClose={onClose}
            width="34rem"
        >
            <form onSubmit={submit} className="space-y-4">
                <div>
                    <p className={labelCls}>Jenis pekerjaan</p>
                    <Segmented
                        label="Jenis pekerjaan"
                        stretch
                        value={mode}
                        onChange={(v) => {
                            const next = v as "ide" | "video";
                            setMode(next);
                            setVideoError(null);
                            if (next === "video") {
                                setDemo(false);
                                if (form.data.content_count > 2) {
                                    form.setData("content_count", 1);
                                }
                            }
                        }}
                        options={[
                            { key: "ide", label: "Buat ide & skrip baru" },
                            { key: "video", label: "Analisis video diupload" },
                        ]}
                    />
                    <p className={hintCls}>
                        {isVideoMode
                            ? "Unggah video mentah atau draf konten. Raka menonton dan membedah video, Cleo mengecek klaim di video, lalu Nara–Ari menyiapkan revisi hingga siap tayang."
                            : "Tim membuat ide dan skrip baru dari awal berdasarkan produk, tujuan, dan data CRM."}
                    </p>
                </div>

                {missingGeminiForVideo ? (
                    <Callout
                        tone="danger"
                        icon={<TriangleAlert className="h-4 w-4" />}
                    >
                        Analisis video membutuhkan{" "}
                        <span className="font-semibold">Google Gemini API</span>{" "}
                        di Setelan API (saat ini memakai {aiProvider}).
                    </Callout>
                ) : null}

                {isVideoMode ? (
                    <div>
                        <label className={labelCls}>
                            Video yang akan dianalisis
                        </label>
                        <input
                            ref={fileInputRef}
                            type="file"
                            accept="video/*"
                            className="hidden"
                            onChange={(e) => {
                                pickVideo(e.target.files?.[0] ?? null);
                                if (e.target) e.target.value = "";
                            }}
                        />
                        {!videoFile ? (
                            <div
                                role="button"
                                tabIndex={0}
                                onClick={() => fileInputRef.current?.click()}
                                onKeyDown={(e) => {
                                    if (e.key === "Enter" || e.key === " ") {
                                        e.preventDefault();
                                        fileInputRef.current?.click();
                                    }
                                }}
                                onDragOver={(e) => {
                                    e.preventDefault();
                                    if (!dragging) setDragging(true);
                                }}
                                onDragLeave={() => setDragging(false)}
                                onDrop={(e) => {
                                    e.preventDefault();
                                    setDragging(false);
                                    pickVideo(
                                        e.dataTransfer.files?.[0] ?? null,
                                    );
                                }}
                                className={`flex cursor-pointer flex-col items-center justify-center rounded-[10px] border-2 border-dashed px-4 py-6 text-center transition ${
                                    dragging
                                        ? "border-navy bg-navy/[0.06]"
                                        : "border-border-subtle bg-surface-muted/40 hover:border-navy/50"
                                }`}
                            >
                                <span className="mb-2 flex h-10 w-10 items-center justify-center rounded-full bg-indigo-50 text-navy">
                                    <Upload className="h-5 w-5" />
                                </span>
                                <p className="text-xs font-semibold text-text-primary">
                                    Klik atau seret file video ke sini
                                </p>
                                <p className="mt-0.5 text-[11px] text-text-muted">
                                    MP4, MOV, WebM, atau MKV · maksimal{" "}
                                    {VIDEO_MAX_MB} MB
                                </p>
                            </div>
                        ) : (
                            <div className="space-y-2 rounded-[10px] border border-border-subtle bg-surface-muted/40 p-3">
                                {previewUrl ? (
                                    <video
                                        src={previewUrl}
                                        controls
                                        playsInline
                                        preload="metadata"
                                        className="max-h-52 w-full rounded-xl bg-black"
                                    />
                                ) : null}
                                <div className="flex items-center justify-between gap-2 text-xs">
                                    <div className="flex min-w-0 items-center gap-2">
                                        <Film className="h-4 w-4 shrink-0 text-navy" />
                                        <div className="min-w-0">
                                            <p className="truncate font-semibold text-text-primary">
                                                {videoFile.name}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                {formatBytes(videoFile.size)}
                                            </p>
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            abortRef.current?.abort();
                                            setVideoFile(null);
                                            setVideoError(null);
                                        }}
                                        className="inline-flex shrink-0 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[11px] font-semibold text-text-muted hover:text-rose-600"
                                    >
                                        <X className="h-3.5 w-3.5" />
                                        Ganti
                                    </button>
                                </div>
                            </div>
                        )}
                        {uploadPct !== null ? (
                            <div className="mt-2 space-y-1">
                                <div className="flex justify-between text-[11px] font-semibold text-text-muted">
                                    <span>Mengunggah video ke server...</span>
                                    <span className="tabular-nums">
                                        {uploadPct}%
                                    </span>
                                </div>
                                <div className="h-1.5 overflow-hidden rounded-full bg-surface-muted">
                                    <div
                                        className="h-full rounded-full bg-navy transition-[width]"
                                        style={{ width: `${uploadPct}%` }}
                                    />
                                </div>
                            </div>
                        ) : null}
                    </div>
                ) : null}

                {(!demo || isVideoMode) && !aiReady ? (
                    <Callout
                        tone="danger"
                        icon={<TriangleAlert className="h-4 w-4" />}
                    >
                        AI belum diatur. Minta Administrator mengisi kunci AI di
                        Setelan API.
                    </Callout>
                ) : null}
                {(!demo || isVideoMode) && aiReady && limitReached ? (
                    <Callout
                        tone="warning"
                        icon={<CircleAlert className="h-4 w-4" />}
                    >
                        Batas {usage.limit} pekerjaan hari ini sudah tercapai.
                        Minta Administrator menaikkan batas di Pengaturan.
                    </Callout>
                ) : null}
                {(!demo || isVideoMode) &&
                (!readiness.brand ||
                    readiness.products_filled < readiness.products_total) ? (
                    <Callout
                        tone="warning"
                        icon={<CircleAlert className="h-4 w-4" />}
                    >
                        Data brand dan klaim produk belum lengkap. Klaim akan
                        ditandai perlu dicek manusia.
                    </Callout>
                ) : null}

                <div>
                    <p className={labelCls}>Tim bekerja sampai</p>
                    <div className="grid grid-cols-3 gap-1.5 sm:grid-cols-5">
                        {agents.map((a, i) => {
                            const on = i <= targetIdx;

                            return (
                                <button
                                    key={a.key}
                                    type="button"
                                    onClick={() =>
                                        form.setData("target", a.key)
                                    }
                                    aria-pressed={a.key === form.data.target}
                                    className={`flex flex-col items-center gap-1 rounded-xl border px-1 py-2 text-[11px] font-semibold transition ${
                                        a.key === form.data.target
                                            ? "border-navy bg-navy/[0.06] text-navy"
                                            : on
                                              ? "border-navy/20 bg-surface text-text-primary"
                                              : "border-dashed border-border-subtle bg-surface text-text-muted"
                                    }`}
                                >
                                    <AgentAvatar agent={a.key} size="sm" />
                                    {a.name}
                                </button>
                            );
                        })}
                    </div>
                    <p className={hintCls}>
                        {form.data.target === "ari"
                            ? "Kelima agent bekerja. Bila lolos audit Ari, hasilnya langsung dikirim ke NOT."
                            : `${working.map((a) => a.name).join(", ")} akan bekerja. Hasil ${working[working.length - 1]?.name} langsung dibuka, dan bisa dilanjutkan sampai Ari kapan saja.`}
                    </p>
                </div>

                <div>
                    <label className={labelCls} htmlFor="ai_recipient">
                        Kirim hasil ke NOT untuk
                    </label>
                    <div className="flex items-center gap-2.5">
                        <RecipientAvatar person={recipient} size="md" />
                        <select
                            id="ai_recipient"
                            value={form.data.recipient_id}
                            onChange={(e) =>
                                form.setData("recipient_id", e.target.value)
                            }
                            className={inputCls}
                        >
                            <option value="">Semua Staf</option>
                            {recipients.map((r) => (
                                <option key={r.id} value={String(r.id)}>
                                    {r.name} · {r.role_label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <p className={hintCls}>
                        {form.data.target === "ari"
                            ? `Setelah lolos audit Ari, skrip otomatis menjadi tugas di NOT untuk ${recipient.name}.`
                            : `Hasil baru dikirim ke NOT untuk ${recipient.name} bila pekerjaan dilanjutkan sampai Ari dan lolos audit.`}
                    </p>
                </div>

                <div>
                    <label className={labelCls} htmlFor="ai_product">
                        Produk fokus
                    </label>
                    <select
                        id="ai_product"
                        value={form.data.product_id}
                        onChange={(e) =>
                            form.setData("product_id", e.target.value)
                        }
                        className={inputCls}
                    >
                        <option value="">
                            Semua produk, biar Raka memilih
                        </option>
                        {products.map((p) => (
                            <option key={p.id} value={String(p.id)}>
                                {p.name}
                                {p.low ? " · stok menipis" : ""}
                            </option>
                        ))}
                    </select>
                    {product && !product.has_facts ? (
                        <p className="mt-1 text-[11px] font-medium text-amber-700">
                            Data klaim resmi produk ini belum lengkap. Klaim
                            akan ditandai perlu dicek.
                        </p>
                    ) : null}
                    {product?.low ? (
                        <p className="mt-1 text-[11px] font-medium text-amber-700">
                            Stok produk ini menipis: {product.stock} pcs.
                        </p>
                    ) : null}
                </div>

                <div>
                    <p className={labelCls}>Tujuan konten</p>
                    <ChoiceGrid
                        label="Tujuan konten"
                        options={goals}
                        value={form.data.goal}
                        onChange={(v) => {
                            form.setData("goal", v);
                            if (v === "konversi") {
                                setKpiOpen(true);
                            }
                        }}
                    />
                </div>

                <div className="space-y-2.5 rounded-xl border border-rose-200/80 bg-rose-50/25 p-3">
                    <button
                        type="button"
                        onClick={() => setKpiOpen((v) => !v)}
                        className="flex w-full items-center justify-between gap-2 text-left"
                    >
                        <span className="flex items-center gap-1.5 text-xs font-semibold text-text-primary">
                            <BarChart3 className="h-3.5 w-3.5 text-rose-700" />
                            Data KPI Evaluasi Conversion (Opsional)
                        </span>
                        <ChevronDown
                            className={`h-4 w-4 text-text-muted transition-transform ${kpiOpen ? "rotate-180" : ""}`}
                        />
                    </button>
                    <p className="text-[11px] text-text-muted">
                        Kosongkan bila video masih draft baru. Bila sudah tayang
                        atau pakai iklan, isi angkanya agar sistem menghitung{" "}
                        <span className="font-semibold text-text-primary">
                            CVR, CPA, ROAS, dan CTR
                        </span>{" "}
                        lalu Raka dan Nara menyesuaikan perbaikannya.
                    </p>

                    {kpiOpen ? (
                        <div className="space-y-3 pt-1">
                            <div className="grid grid-cols-2 gap-2">
                                <div>
                                    <label
                                        className={labelCls}
                                        htmlFor="kpi_impressions"
                                    >
                                        Impressions
                                    </label>
                                    <input
                                        id="kpi_impressions"
                                        type="number"
                                        min={0}
                                        placeholder="mis. 143000"
                                        value={form.data.kpi.impressions}
                                        onChange={(e) =>
                                            form.setData("kpi", {
                                                ...form.data.kpi,
                                                impressions: e.target.value,
                                            })
                                        }
                                        className={inputCls}
                                    />
                                </div>
                                <div>
                                    <label
                                        className={labelCls}
                                        htmlFor="kpi_link_clicks"
                                    >
                                        Link Clicks
                                    </label>
                                    <input
                                        id="kpi_link_clicks"
                                        type="number"
                                        min={0}
                                        placeholder="mis. 1860"
                                        value={form.data.kpi.link_clicks}
                                        onChange={(e) =>
                                            form.setData("kpi", {
                                                ...form.data.kpi,
                                                link_clicks: e.target.value,
                                            })
                                        }
                                        className={inputCls}
                                    />
                                </div>
                                <div>
                                    <label
                                        className={labelCls}
                                        htmlFor="kpi_lpv"
                                    >
                                        Landing Page Views
                                    </label>
                                    <input
                                        id="kpi_lpv"
                                        type="number"
                                        min={0}
                                        placeholder="mis. 1350"
                                        value={form.data.kpi.landing_page_views}
                                        onChange={(e) =>
                                            form.setData("kpi", {
                                                ...form.data.kpi,
                                                landing_page_views:
                                                    e.target.value,
                                            })
                                        }
                                        className={inputCls}
                                    />
                                </div>
                                <div>
                                    <label
                                        className={labelCls}
                                        htmlFor="kpi_conversions"
                                    >
                                        Conversion
                                    </label>
                                    <input
                                        id="kpi_conversions"
                                        type="number"
                                        min={0}
                                        placeholder="mis. 124"
                                        value={form.data.kpi.conversions}
                                        onChange={(e) =>
                                            form.setData("kpi", {
                                                ...form.data.kpi,
                                                conversions: e.target.value,
                                            })
                                        }
                                        className={inputCls}
                                    />
                                </div>
                                <div>
                                    <label
                                        className={labelCls}
                                        htmlFor="kpi_ad_spend"
                                    >
                                        Total Biaya Iklan (Rp)
                                    </label>
                                    <input
                                        id="kpi_ad_spend"
                                        type="number"
                                        min={0}
                                        placeholder="mis. 3000056"
                                        value={form.data.kpi.ad_spend}
                                        onChange={(e) =>
                                            form.setData("kpi", {
                                                ...form.data.kpi,
                                                ad_spend: e.target.value,
                                            })
                                        }
                                        className={inputCls}
                                    />
                                </div>
                                <div>
                                    <label
                                        className={labelCls}
                                        htmlFor="kpi_revenue"
                                    >
                                        Total Pendapatan (Rp)
                                    </label>
                                    <input
                                        id="kpi_revenue"
                                        type="number"
                                        min={0}
                                        placeholder="mis. 11700000"
                                        value={form.data.kpi.revenue}
                                        onChange={(e) =>
                                            form.setData("kpi", {
                                                ...form.data.kpi,
                                                revenue: e.target.value,
                                            })
                                        }
                                        className={inputCls}
                                    />
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-2 rounded-xl border border-border-subtle bg-surface p-2 text-center sm:grid-cols-4 sm:gap-1.5">
                                <div>
                                    <p className="text-[10px] font-semibold text-text-muted">
                                        CVR
                                    </p>
                                    <p className="text-xs font-bold text-text-primary tabular-nums">
                                        {kpiPreview.cvr}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[10px] font-semibold text-text-muted">
                                        CPA
                                    </p>
                                    <p className="text-xs font-bold text-text-primary tabular-nums">
                                        {kpiPreview.cpa}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[10px] font-semibold text-text-muted">
                                        ROAS
                                    </p>
                                    <p className="text-xs font-bold text-text-primary tabular-nums">
                                        {kpiPreview.roas}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-[10px] font-semibold text-text-muted">
                                        CTR
                                    </p>
                                    <p className="text-xs font-bold text-text-primary tabular-nums">
                                        {kpiPreview.ctr}
                                    </p>
                                </div>
                            </div>

                            <details className="rounded-xl border border-border-subtle bg-surface p-2.5 text-xs">
                                <summary className="cursor-pointer font-semibold text-text-primary">
                                    Atur Target Evaluasi (Default: Klik ≥ 1.500,
                                    Conv ≥ 100, CVR ≥ 5%, CPA ≤ Rp 30 rb, ROAS ≥
                                    3)
                                </summary>
                                <div className="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3">
                                    <div>
                                        <label className="mb-0.5 block text-[10px] font-semibold text-text-muted">
                                            Target Link Clicks
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            value={
                                                form.data.kpi.target_link_clicks
                                            }
                                            onChange={(e) =>
                                                form.setData("kpi", {
                                                    ...form.data.kpi,
                                                    target_link_clicks:
                                                        e.target.value,
                                                })
                                            }
                                            className={inputCls}
                                        />
                                    </div>
                                    <div>
                                        <label className="mb-0.5 block text-[10px] font-semibold text-text-muted">
                                            Target Conversion
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            value={
                                                form.data.kpi.target_conversions
                                            }
                                            onChange={(e) =>
                                                form.setData("kpi", {
                                                    ...form.data.kpi,
                                                    target_conversions:
                                                        e.target.value,
                                                })
                                            }
                                            className={inputCls}
                                        />
                                    </div>
                                    <div>
                                        <label className="mb-0.5 block text-[10px] font-semibold text-text-muted">
                                            Target CVR (%)
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            step="0.1"
                                            value={form.data.kpi.target_cvr}
                                            onChange={(e) =>
                                                form.setData("kpi", {
                                                    ...form.data.kpi,
                                                    target_cvr: e.target.value,
                                                })
                                            }
                                            className={inputCls}
                                        />
                                    </div>
                                    <div>
                                        <label className="mb-0.5 block text-[10px] font-semibold text-text-muted">
                                            Maks CPA (Rp)
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            value={form.data.kpi.target_cpa}
                                            onChange={(e) =>
                                                form.setData("kpi", {
                                                    ...form.data.kpi,
                                                    target_cpa: e.target.value,
                                                })
                                            }
                                            className={inputCls}
                                        />
                                    </div>
                                    <div>
                                        <label className="mb-0.5 block text-[10px] font-semibold text-text-muted">
                                            Target ROAS
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            step="0.1"
                                            value={form.data.kpi.target_roas}
                                            onChange={(e) =>
                                                form.setData("kpi", {
                                                    ...form.data.kpi,
                                                    target_roas: e.target.value,
                                                })
                                            }
                                            className={inputCls}
                                        />
                                    </div>
                                </div>
                            </details>

                            <ConversionGuidePanel compact />
                        </div>
                    ) : null}
                </div>

                <div>
                    <p className={labelCls}>Platform</p>
                    <ChoiceGrid
                        label="Platform"
                        options={platforms}
                        value={form.data.platform}
                        onChange={(v) => form.setData("platform", v)}
                    />
                </div>

                <div>
                    <p className={labelCls}>
                        {isVideoMode ? "Jumlah opsi skrip perbaikan" : "Jumlah konten"}
                    </p>
                    <Segmented
                        label="Jumlah konten"
                        stretch
                        options={[
                            { key: "1", label: "1 konten" },
                            { key: "2", label: "2 konten" },
                            { key: "3", label: "3 konten" },
                        ]}
                        value={
                            String(form.data.content_count) as "1" | "2" | "3"
                        }
                        onChange={(v) =>
                            form.setData("content_count", Number(v))
                        }
                    />
                    <p className={hintCls}>
                        Raka menyiapkan beberapa ide cadangan, Nara menulis
                        skrip sebanyak jumlah ini dari ide terbaik yang lolos.
                    </p>
                </div>

                <div>
                    <label className={labelCls} htmlFor="ai_notes">
                        Catatan tambahan
                    </label>
                    <textarea
                        id="ai_notes"
                        rows={3}
                        maxLength={1000}
                        value={form.data.notes}
                        onChange={(e) => form.setData("notes", e.target.value)}
                        placeholder={
                            isVideoMode
                                ? "mis. cek kenapa penonton skip di 3 detik awal, atau apakah klaim aman untuk TikTok"
                                : "mis. tonjolkan promo akhir tahun, pakai gaya santai"
                        }
                        className={inputCls}
                    />
                </div>

                {canDemo && !isVideoMode ? (
                    <Switch
                        checked={demo}
                        onChange={setDemo}
                        icon={<Presentation className="h-3.5 w-3.5" />}
                        label="Mode Presentasi"
                        description="Menampilkan contoh hasil tanpa memanggil AI. Tidak disimpan dan tidak memakai kuota. Cocok untuk presentasi atau pelatihan."
                    />
                ) : null}

                <div className="sticky -bottom-[max(1.5rem,env(safe-area-inset-bottom))] -mx-4 space-y-2 border-t border-border-subtle bg-surface px-4 pt-3 pb-[calc(max(1.5rem,env(safe-area-inset-bottom))_+_0.25rem)] sm:-mx-5 sm:px-5">
                    {firstError ? (
                        <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                            {firstError}
                        </p>
                    ) : null}
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-3">
                        <p className="text-[11px] text-text-muted">
                            {demo
                                ? "Contoh, tidak memakai kuota"
                                : `Hari ini ${usage.today} dari ${usage.limit} pekerjaan`}
                        </p>
                        <div className="flex flex-wrap gap-2">
                            <button
                                type="button"
                                onClick={onClose}
                                className="shrink-0 rounded-xl border border-border-subtle px-3.5 py-2.5 text-sm font-semibold text-text-muted hover:text-text-primary sm:px-4"
                            >
                                Tutup
                            </button>
                            <button
                                type="submit"
                                disabled={
                                    blocked ||
                                    form.processing ||
                                    uploadPct !== null
                                }
                                className="inline-flex min-w-0 flex-1 items-center justify-center gap-1.5 rounded-xl bg-navy px-3.5 py-2.5 text-sm font-semibold text-white hover:bg-navy-hover disabled:opacity-60 sm:flex-none sm:px-5 sm:whitespace-nowrap"
                            >
                                <Sparkles className="h-4 w-4 shrink-0" />
                                {uploadPct !== null
                                    ? `Upload ${uploadPct}%...`
                                    : form.processing
                                      ? "Memulai..."
                                      : !isVideoMode && demo
                                        ? "Lihat contoh"
                                        : isVideoMode
                                          ? "Analisis video"
                                          : "Mulai pekerjaan"}
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </SidePanel>
    );
}

// ---------------------------------------------------------------------
// Profil brand dan klaim produk
// ---------------------------------------------------------------------

export type Brand = {
    nama_brand: string;
    tone: string;
    gaya_bahasa: string;
    target_audiens: string;
    kata_terlarang: string[];
    catatan: string;
};

export type ProductFact = {
    id: number;
    name: string;
    sku: string;
    bpom_number: string;
    ingredients: string;
    official_claims: Array<{ claim: string; source: string }>;
    forbidden_claims: string[];
    notes: string;
    complete: boolean;
};

function BrandForm({ brand }: { brand: Brand }) {
    const form = useForm({
        nama_brand: brand.nama_brand,
        tone: brand.tone,
        gaya_bahasa: brand.gaya_bahasa,
        target_audiens: brand.target_audiens,
        kata_terlarang: brand.kata_terlarang.join("\n"),
        catatan: brand.catatan,
    });

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.put("/ai-marketing/brand", { preserveScroll: true });
            }}
            className="space-y-3.5"
        >
            <p className="text-xs text-text-muted">
                Profil ini dibaca semua agent supaya gaya kontennya konsisten.
            </p>
            <div>
                <label className={labelCls} htmlFor="brand_name">
                    Nama brand
                </label>
                <input
                    id="brand_name"
                    value={form.data.nama_brand}
                    onChange={(e) => form.setData("nama_brand", e.target.value)}
                    className={inputCls}
                />
            </div>
            <div>
                <label className={labelCls} htmlFor="brand_tone">
                    Tone atau kepribadian brand *
                </label>
                <textarea
                    id="brand_tone"
                    rows={2}
                    value={form.data.tone}
                    onChange={(e) => form.setData("tone", e.target.value)}
                    placeholder="mis. santai, percaya diri, tidak menggurui"
                    className={inputCls}
                />
            </div>
            <div>
                <label className={labelCls} htmlFor="brand_style">
                    Gaya bahasa
                </label>
                <textarea
                    id="brand_style"
                    rows={2}
                    value={form.data.gaya_bahasa}
                    onChange={(e) =>
                        form.setData("gaya_bahasa", e.target.value)
                    }
                    placeholder="mis. bahasa sehari-hari, sapaan kamu, kalimat pendek"
                    className={inputCls}
                />
            </div>
            <div>
                <label className={labelCls} htmlFor="brand_audience">
                    Target audiens *
                </label>
                <textarea
                    id="brand_audience"
                    rows={2}
                    value={form.data.target_audiens}
                    onChange={(e) =>
                        form.setData("target_audiens", e.target.value)
                    }
                    placeholder="Siapa pembeli utama JUNSO, umur, kebiasaan, dan masalah kulitnya"
                    className={inputCls}
                />
            </div>
            <div>
                <label className={labelCls} htmlFor="brand_forbidden">
                    Kata terlarang
                </label>
                <textarea
                    id="brand_forbidden"
                    rows={3}
                    value={form.data.kata_terlarang}
                    onChange={(e) =>
                        form.setData("kata_terlarang", e.target.value)
                    }
                    placeholder="Satu kata atau frasa per baris"
                    className={inputCls}
                />
                <p className={hintCls}>
                    Konten yang memuat kata ini otomatis gagal di audit Ari.
                </p>
            </div>
            <div>
                <label className={labelCls} htmlFor="brand_note">
                    Catatan lain
                </label>
                <textarea
                    id="brand_note"
                    rows={2}
                    value={form.data.catatan}
                    onChange={(e) => form.setData("catatan", e.target.value)}
                    className={inputCls}
                />
            </div>
            <button
                type="submit"
                disabled={form.processing}
                className="w-full rounded-xl bg-navy px-5 py-2.5 text-sm font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
            >
                {form.processing ? "Menyimpan..." : "Simpan profil brand"}
            </button>
        </form>
    );
}

function ProductFactEditor({
    fact,
    onDone,
}: {
    fact: ProductFact;
    onDone: () => void;
}) {
    const form = useForm({
        bpom_number: fact.bpom_number,
        ingredients: fact.ingredients,
        official_claims:
            fact.official_claims.length > 0
                ? fact.official_claims
                : [{ claim: "", source: "" }],
        forbidden_claims: fact.forbidden_claims.join("\n"),
        notes: fact.notes,
    });
    const claims = form.data.official_claims;
    const setClaim = (i: number, key: "claim" | "source", value: string) =>
        form.setData(
            "official_claims",
            claims.map((c, idx) => (idx === i ? { ...c, [key]: value } : c)),
        );

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.transform((data) => ({
                    ...data,
                    official_claims: data.official_claims.filter(
                        (c) => c.claim.trim() !== "",
                    ),
                }));
                form.put(`/ai-marketing/products/${fact.id}`, {
                    preserveScroll: true,
                    onSuccess: onDone,
                });
            }}
            className="space-y-3 border-t border-border-subtle p-3"
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                    <label className={labelCls} htmlFor={`bpom_${fact.id}`}>
                        Nomor BPOM *
                    </label>
                    <input
                        id={`bpom_${fact.id}`}
                        value={form.data.bpom_number}
                        onChange={(e) =>
                            form.setData("bpom_number", e.target.value)
                        }
                        placeholder="Sesuai kemasan"
                        className={inputCls}
                    />
                </div>
                <div>
                    <label className={labelCls} htmlFor={`ing_${fact.id}`}>
                        Bahan utama
                    </label>
                    <input
                        id={`ing_${fact.id}`}
                        value={form.data.ingredients}
                        onChange={(e) =>
                            form.setData("ingredients", e.target.value)
                        }
                        placeholder="Bahan aktif sesuai komposisi"
                        className={inputCls}
                    />
                </div>
            </div>

            <div>
                <p className={labelCls}>Klaim resmi beserta sumbernya *</p>
                <div className="space-y-2">
                    {claims.map((c, i) => (
                        <div
                            key={i}
                            className="space-y-1.5 rounded-xl border border-border-subtle p-2"
                        >
                            <div className="flex items-start gap-2">
                                <input
                                    value={c.claim}
                                    onChange={(e) =>
                                        setClaim(i, "claim", e.target.value)
                                    }
                                    placeholder="Klaim, sama persis dengan yang boleh dipakai"
                                    aria-label={`Klaim ${i + 1}`}
                                    className={inputCls}
                                />
                                <button
                                    type="button"
                                    onClick={() =>
                                        form.setData(
                                            "official_claims",
                                            claims.filter(
                                                (_, idx) => idx !== i,
                                            ),
                                        )
                                    }
                                    aria-label="Hapus klaim"
                                    className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border-subtle text-text-muted hover:border-rose-200 hover:bg-rose-50 hover:text-rose-600"
                                >
                                    <Trash2 className="h-4 w-4" />
                                </button>
                            </div>
                            <input
                                value={c.source}
                                onChange={(e) =>
                                    setClaim(i, "source", e.target.value)
                                }
                                placeholder="Sumber, mis. hasil uji lab, dokumen BPOM, atau data pemasok bahan"
                                aria-label={`Sumber klaim ${i + 1}`}
                                className={`${inputCls} text-[14px] sm:text-[13px]`}
                            />
                        </div>
                    ))}
                </div>
                <button
                    type="button"
                    onClick={() =>
                        form.setData("official_claims", [
                            ...claims,
                            { claim: "", source: "" },
                        ])
                    }
                    className="mt-2 inline-flex items-center gap-1 rounded-lg border border-navy/20 bg-surface px-2.5 py-1 text-xs font-semibold text-navy hover:bg-navy hover:text-white"
                >
                    <Plus className="h-3.5 w-3.5" />
                    Tambah klaim
                </button>
            </div>

            <div>
                <label className={labelCls} htmlFor={`forbid_${fact.id}`}>
                    Klaim terlarang untuk produk ini
                </label>
                <textarea
                    id={`forbid_${fact.id}`}
                    rows={2}
                    value={form.data.forbidden_claims}
                    onChange={(e) =>
                        form.setData("forbidden_claims", e.target.value)
                    }
                    placeholder="Satu per baris"
                    className={inputCls}
                />
            </div>

            <div>
                <label className={labelCls} htmlFor={`notes_${fact.id}`}>
                    Catatan
                </label>
                <textarea
                    id={`notes_${fact.id}`}
                    rows={2}
                    value={form.data.notes}
                    onChange={(e) => form.setData("notes", e.target.value)}
                    placeholder="mis. cara pakai, ukuran, untuk jenis kulit apa"
                    className={inputCls}
                />
            </div>

            {Object.values(form.errors)[0] ? (
                <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                    {Object.values(form.errors)[0]}
                </p>
            ) : null}

            <div className="flex justify-end gap-2">
                <button
                    type="button"
                    onClick={onDone}
                    className="rounded-xl border border-border-subtle px-4 py-2 text-sm font-semibold text-text-muted hover:text-text-primary"
                >
                    Batal
                </button>
                <button
                    type="submit"
                    disabled={form.processing}
                    className="rounded-xl bg-navy px-4 py-2 text-sm font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                >
                    {form.processing ? "Menyimpan..." : "Simpan data klaim"}
                </button>
            </div>
        </form>
    );
}

export function BrandPanel({
    brand,
    facts,
    onClose,
}: {
    brand: Brand;
    facts: ProductFact[];
    onClose: () => void;
}) {
    const [tab, setTab] = useState<"brand" | "klaim">("brand");
    const [open, setOpen] = useState<number | null>(null);
    const filled = facts.filter((f) => f.complete).length;

    return (
        <SidePanel
            title="Profil brand dan klaim produk"
            description="Pegangan Cleo dan Ari. Isi dengan data asli, jangan dikarang."
            onClose={onClose}
            width="36rem"
        >
            <Tabs
                label="Bagian pegangan tim"
                value={tab}
                onChange={setTab}
                tabs={[
                    { key: "brand", label: "Profil brand" },
                    {
                        key: "klaim",
                        label: "Klaim produk",
                        count: filled,
                    },
                ]}
                className="mb-4"
            />

            {tab === "brand" ? (
                <BrandForm brand={brand} />
            ) : (
                <div className="space-y-2">
                    <p className="text-xs text-text-muted">
                        {filled} dari {facts.length} produk lengkap. Lengkap
                        berarti nomor BPOM dan minimal satu klaim resmi sudah
                        diisi. Cleo hanya memberi status valid untuk klaim yang
                        ada di sini.
                    </p>
                    {facts.map((f) => (
                        <div
                            key={f.id}
                            className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface"
                        >
                            <button
                                type="button"
                                onClick={() =>
                                    setOpen((cur) =>
                                        cur === f.id ? null : f.id,
                                    )
                                }
                                aria-expanded={open === f.id}
                                className="flex w-full items-center justify-between gap-2 px-3 py-2.5 text-left hover:bg-surface-muted/50"
                            >
                                <span className="min-w-0">
                                    <span className="block truncate text-[13px] font-semibold text-text-primary">
                                        {f.name}
                                    </span>
                                    <span className="text-[11px] text-text-muted">
                                        {f.sku} · {f.official_claims.length}{" "}
                                        klaim resmi
                                    </span>
                                </span>
                                {f.complete ? (
                                    <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">
                                        <CheckCircle2 className="h-3.5 w-3.5" />
                                        Lengkap
                                    </span>
                                ) : (
                                    <span className="shrink-0 rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">
                                        Belum lengkap
                                    </span>
                                )}
                            </button>
                            {open === f.id ? (
                                <ProductFactEditor
                                    fact={f}
                                    onDone={() => setOpen(null)}
                                />
                            ) : null}
                        </div>
                    ))}
                </div>
            )}
        </SidePanel>
    );
}

// ---------------------------------------------------------------------
// Pengaturan Administrator
// ---------------------------------------------------------------------

export type TeamSettings = {
    max_revisions: number;
    qc_threshold: number;
    daily_jobs_per_user: number;
    cleo_search: boolean;
    models: Record<AgentKey, string>;
};

export function SettingsPanel({
    settings,
    agents,
    defaultModel,
    onClose,
}: {
    settings: TeamSettings;
    agents: Agent[];
    defaultModel: string;
    onClose: () => void;
}) {
    const form = useForm({ ...settings });
    const calls = 3 + 3 * (Number(form.data.max_revisions) + 1);

    return (
        <SidePanel
            title={
                <span className="flex items-center gap-2">
                    <Settings2 className="h-4 w-4 text-navy" />
                    Pengaturan Tim AI Marketing
                </span>
            }
            description="Khusus Administrator. Berlaku untuk semua pekerjaan baru."
            onClose={onClose}
            width="32rem"
        >
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put("/ai-marketing/settings", {
                        preserveScroll: true,
                        onSuccess: onClose,
                    });
                }}
                className="space-y-4"
            >
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className={labelCls} htmlFor="set_rev">
                            Batas revisi otomatis
                        </label>
                        <select
                            id="set_rev"
                            value={form.data.max_revisions}
                            onChange={(e) =>
                                form.setData(
                                    "max_revisions",
                                    Number(e.target.value),
                                )
                            }
                            className={inputCls}
                        >
                            {[0, 1, 2, 3].map((n) => (
                                <option key={n} value={n}>
                                    {n} kali
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className={labelCls} htmlFor="set_qc">
                            Batas lolos skor Tara
                        </label>
                        <input
                            id="set_qc"
                            type="number"
                            min={50}
                            max={95}
                            value={form.data.qc_threshold}
                            onChange={(e) =>
                                form.setData(
                                    "qc_threshold",
                                    Number(e.target.value),
                                )
                            }
                            className={inputCls}
                        />
                    </div>
                    <div>
                        <label className={labelCls} htmlFor="set_daily">
                            Pekerjaan per akun per hari
                        </label>
                        <input
                            id="set_daily"
                            type="number"
                            min={1}
                            max={50}
                            value={form.data.daily_jobs_per_user}
                            onChange={(e) =>
                                form.setData(
                                    "daily_jobs_per_user",
                                    Number(e.target.value),
                                )
                            }
                            className={inputCls}
                        />
                    </div>
                    <div className="rounded-xl bg-surface-muted/60 px-3 py-2 text-xs text-text-muted">
                        Satu pekerjaan paling banyak memakai{" "}
                        <b className="text-text-primary">{calls}</b> panggilan
                        AI, lalu berhenti dan ditandai perlu dicek. Hasilnya
                        belum dikirim ke NOT.
                    </div>
                </div>

                <Switch
                    checked={form.data.cleo_search}
                    onChange={(v) => form.setData("cleo_search", v)}
                    label="Cleo boleh mencari di Google"
                    description="Untuk klaim yang belum ada di data resmi. Menambah satu panggilan AI per pekerjaan."
                />

                <div>
                    <p className={labelCls}>Model AI per agent</p>
                    <p className="mb-2 text-[11px] text-text-muted">
                        Kosongkan untuk memakai model bawaan {defaultModel}. Isi
                        nama model Gemini lain bila hasil agent itu kurang
                        bagus.
                    </p>
                    <div className="space-y-2">
                        {agents.map((a) => (
                            <div
                                key={a.key}
                                className="flex items-center gap-2"
                            >
                                <AgentAvatar agent={a.key} size="sm" />
                                <label
                                    htmlFor={`model_${a.key}`}
                                    className="w-12 shrink-0 text-[13px] font-semibold text-text-primary"
                                >
                                    {a.name}
                                </label>
                                <input
                                    id={`model_${a.key}`}
                                    value={form.data.models[a.key] ?? ""}
                                    onChange={(e) =>
                                        form.setData("models", {
                                            ...form.data.models,
                                            [a.key]: e.target.value.trim(),
                                        })
                                    }
                                    placeholder={defaultModel}
                                    className={inputCls}
                                />
                            </div>
                        ))}
                    </div>
                </div>

                {Object.values(form.errors)[0] ? (
                    <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                        {Object.values(form.errors)[0]}
                    </p>
                ) : null}

                <button
                    type="submit"
                    disabled={form.processing}
                    className="w-full rounded-xl bg-navy px-5 py-2.5 text-sm font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                >
                    {form.processing ? "Menyimpan..." : "Simpan pengaturan"}
                </button>
            </form>
        </SidePanel>
    );
}
