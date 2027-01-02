import { Head, Link } from "@inertiajs/react";
import {
    AlertTriangle,
    ArrowLeft,
    Bot,
    Check,
    CheckCircle2,
    Clock,
    FlaskConical,
    KeyRound,
    Loader2,
    MessageSquare,
    PauseCircle,
    Play,
    Plus,
    RefreshCw,
    Save,
    Send,
    ShieldAlert,
    ShieldCheck,
    Sparkles,
    Trash2,
    Users,
} from "lucide-react";
import { useMemo, useState } from "react";
import { requestAccess } from "@/components/activity-feed";
import { formatDateTime } from "@/lib/format";
import { csrfHeaders } from "@/lib/instant-chat";
import type { PermissionCode } from "@/types";

const apiFetch = (input: RequestInfo | URL, init?: RequestInit) =>
    window.fetch(input, { credentials: "same-origin", ...init });

type AutoChatSettingData = {
    brand_name: string;
    form_url: string;
    whatsapp_contact: string;
    commission_summary: string;
    sample_policy: string;
    offer_highlights: string;
    default_product_id: string;
    default_target_collaboration_id: string;
    extra_instructions: string;
    template_outreach: string;
    template_followup: string;
    template_sample_reminder: string;
    attach_card_type: "none" | "product" | "target_collaboration";
    ai_personalize_outreach: boolean;
    outreach_enabled: boolean;
    auto_reply_enabled: boolean;
    auto_reply_mode: "semi_auto" | "full_auto";
    daily_outreach_limit: number;
    max_initial_messages: number;
    followup_delay_days: number;
    human_pause_hours: number;
    active_hours_start: string;
    active_hours_end: string;
    allowed_topics_json: string[];
    escalation_keywords_json: string[];
    updated_at: string | null;
    updated_by_name: string | null;
};

type AutoChatJobRow = {
    id: number;
    batch_code: string;
    scenario: string;
    creator_username: string;
    conversation_id: string | null;
    message_text: string;
    card_type: string | null;
    card_ref_id: string | null;
    status: string;
    error_message: string | null;
    sent_at: string | null;
    created_at: string | null;
    created_by_name: string | null;
};

type AiStateRow = {
    id: number;
    conversation_id: string;
    creator_username: string;
    last_creator_message_text: string | null;
    last_creator_message_at: string | null;
    ai_status: string;
    draft_reply: string | null;
    draft_card_type: string | null;
    draft_card_ref_id: string | null;
    draft_reason: string | null;
    escalation_reason: string | null;
    paused_until: string | null;
    last_ai_replied_at: string | null;
    initial_messages_sent: number;
    creator_has_replied: boolean;
};

type AutoChatPayload = {
    can_manage: boolean;
    permission_code: PermissionCode;
    tiktok_connected: boolean;
    messages_scope_ready: boolean;
    setting: AutoChatSettingData;
    stats: {
        queued: number;
        sent_today: number;
        daily_limit: number;
        sent_total: number;
        replied_total: number;
        failed_total: number;
        draft_ready: number;
        needs_admin: number;
        auto_replied_today: number;
        within_active_hours: boolean;
    };
    jobs: AutoChatJobRow[];
    ai_states: AiStateRow[];
    tiktok_products: Array<{
        product_id: string;
        title: string;
        sku: string | null;
    }>;
    crm_creators: Array<{
        id: number;
        name: string;
        username: string;
        followers: number | null;
        verified: boolean;
    }>;
};

type TabKey = "data" | "rules" | "queue" | "inbox_ai";

const TOPIC_OPTIONS: Array<{ key: string; label: string }> = [
    { key: "pendaftaran", label: "Pendaftaran dan Link Form" },
    { key: "komisi", label: "Info Komisi Affiliate" },
    { key: "produk", label: "Info Produk JUNSO" },
    { key: "sampel", label: "Syarat Sampel Gratis" },
    { key: "cara_pakai", label: "Cara Pakai dan BPOM" },
];

const TEMPLATE_VARS = [
    "{nama_kreator}",
    "{brand}",
    "{komisi}",
    "{syarat_sampel}",
    "{link_form}",
    "{wa_admin}",
    "{produk}",
];

function scenarioLabel(s: string): string {
    switch (s) {
        case "followup":
            return "Follow-Up";
        case "sample_reminder":
            return "Pengingat Sampel";
        default:
            return "Undangan Baru";
    }
}

function jobStatusMeta(status: string): { label: string; cls: string } {
    switch (status) {
        case "sent":
            return {
                label: "Terkirim",
                cls: "border-emerald-200 bg-emerald-50 text-success",
            };
        case "replied":
            return {
                label: "Dibalas Kreator",
                cls: "border-navy/20 bg-navy/[0.08] text-navy",
            };
        case "skipped_limit":
            return {
                label: "Batas 5 Pesan",
                cls: "border-amber-200 bg-warning-surface text-danger",
            };
        case "failed":
            return {
                label: "Gagal",
                cls: "border-rose-200 bg-rose-50 text-danger",
            };
        case "cancelled":
            return {
                label: "Dibatalkan",
                cls: "border-border-subtle bg-surface-muted text-text-muted",
            };
        default:
            return {
                label: "Menunggu",
                cls: "border-border-subtle bg-surface text-text-primary",
            };
    }
}

function aiStatusMeta(status: string): { label: string; cls: string } {
    switch (status) {
        case "needs_admin":
            return {
                label: "Perlu Admin",
                cls: "border-amber-200 bg-warning-surface text-danger",
            };
        case "draft_ready":
            return {
                label: "Draf AI Siap Kirim",
                cls: "border-navy/20 bg-navy/[0.08] text-navy",
            };
        case "auto_replied":
            return {
                label: "Dibalas AI",
                cls: "border-emerald-200 bg-emerald-50 text-success",
            };
        case "paused_human":
            return {
                label: "Dijeda (Admin Balas)",
                cls: "border-border-subtle bg-surface-muted text-text-secondary",
            };
        default:
            return {
                label: "Siaga",
                cls: "border-border-subtle bg-surface-muted text-text-muted",
            };
    }
}

export default function AffiliateAutoChatPage({
    payload: initialPayload,
}: {
    payload: AutoChatPayload;
}) {
    const [data, setData] = useState<AutoChatPayload>(initialPayload);
    const [activeTab, setActiveTab] = useState<TabKey>("data");
    const [form, setForm] = useState<AutoChatSettingData>(
        initialPayload.setting,
    );
    const [escalationText, setEscalationText] = useState<string>(
        initialPayload.setting.escalation_keywords_json.join(", "),
    );
    const [saving, setSaving] = useState(false);
    const [banner, setBanner] = useState<{
        type: "success" | "error";
        text: string;
    } | null>(null);

    // Simulasi Outreach & Auto-Reply
    const [simOutreachCreator, setSimOutreachCreator] =
        useState("@contoh_kreator");
    const [simOutreachScenario, setSimOutreachScenario] = useState<
        "outreach" | "followup" | "sample_reminder"
    >("outreach");
    const [simOutreachLoading, setSimOutreachLoading] = useState(false);
    const [simOutreachResult, setSimOutreachResult] = useState<{
        message: string;
        provider: string;
        card_type: string | null;
        card_ref_id: string | null;
        char_count: number;
    } | null>(null);

    const [simReplyCreator, setSimReplyCreator] = useState("@contoh_kreator");
    const [simReplyInput, setSimReplyInput] = useState(
        "Halo kak, komisinya berapa persen dan syarat sampel gratisnya gimana ya?",
    );
    const [simReplyLoading, setSimReplyLoading] = useState(false);
    const [simReplyResult, setSimReplyResult] = useState<{
        decision: "reply" | "escalate";
        topic: string;
        reply: string;
        reason: string;
        escalation_reason: string | null;
        recommended_card_type: string | null;
        provider: string;
    } | null>(null);

    // Antrean Auto-Chat
    const [enqueueScenario, setEnqueueScenario] = useState<
        "outreach" | "followup" | "sample_reminder"
    >("outreach");
    const [selectedCrmHandles, setSelectedCrmHandles] = useState<string[]>([]);
    const [manualHandlesText, setManualHandlesText] = useState("");
    const [enqueueCardType, setEnqueueCardType] = useState<
        "default" | "none" | "PRODUCT_CARD" | "TARGET_COLLABORATION_CARD"
    >("default");
    const [enqueueCardRef, setEnqueueCardRef] = useState("");
    const [enqueueBusy, setEnqueueBusy] = useState(false);
    const [processingQueue, setProcessingQueue] = useState(false);
    const [cancellingJobId, setCancellingJobId] = useState<number | null>(null);

    // Draf & Eskalasi AI Inbox
    const [scanningInbox, setScanningInbox] = useState(false);
    const [draftEdits, setDraftEdits] = useState<Record<number, string>>({});
    const [busyStateId, setBusyStateId] = useState<number | null>(null);

    const canManage = data.can_manage;

    const flash = (type: "success" | "error", text: string) => {
        setBanner({ type, text });
    };

    const syncPayload = (next?: AutoChatPayload) => {
        if (!next) return;
        setData(next);
        setForm(next.setting);
        setEscalationText(next.setting.escalation_keywords_json.join(", "));
    };

    const handleSaveSettings = async (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        if (!canManage) {
            requestAccess(data.permission_code);
            return;
        }
        setSaving(true);
        setBanner(null);
        try {
            const keywords = escalationText
                .split(/[\n,]+/)
                .map((s) => s.trim().toLowerCase())
                .filter(Boolean);
            const res = await apiFetch("/affiliates/auto-chat/settings", {
                method: "PUT",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    ...form,
                    escalation_keywords_json: keywords,
                }),
            });
            const json = await res.json();
            if (res.status === 403 && json.access_required) {
                requestAccess(data.permission_code);
                return;
            }
            if (res.ok && json.ok) {
                syncPayload(json.payload);
                flash(
                    "success",
                    json.message ?? "Pengaturan Auto-Chat dan AI disimpan.",
                );
            } else {
                flash(
                    "error",
                    json.message ?? "Gagal menyimpan pengaturan Auto-Chat.",
                );
            }
        } catch {
            flash("error", "Koneksi terputus saat menyimpan pengaturan.");
        } finally {
            setSaving(false);
        }
    };

    const handleSimulateOutreach = async () => {
        if (!canManage) {
            requestAccess(data.permission_code);
            return;
        }
        setSimOutreachLoading(true);
        try {
            const res = await apiFetch("/affiliates/auto-chat/simulate-outreach", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    creator_name: simOutreachCreator,
                    scenario: simOutreachScenario,
                }),
            });
            const json = await res.json();
            if (res.ok && json.ok) {
                setSimOutreachResult(json);
            } else {
                flash("error", json.message ?? "Simulasi outreach gagal.");
            }
        } catch {
            flash("error", "Gagal menghubungi server untuk simulasi.");
        } finally {
            setSimOutreachLoading(false);
        }
    };

    const handleSimulateReply = async (overrideMessage?: string) => {
        if (!canManage) {
            requestAccess(data.permission_code);
            return;
        }
        const msg = (overrideMessage ?? simReplyInput).trim();
        if (!msg) return;
        if (overrideMessage) setSimReplyInput(overrideMessage);
        setSimReplyLoading(true);
        try {
            const res = await apiFetch("/affiliates/auto-chat/simulate-reply", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    creator_name: simReplyCreator,
                    message: msg,
                }),
            });
            const json = await res.json();
            if (res.ok && json.ok) {
                setSimReplyResult(json);
            } else {
                flash("error", json.message ?? "Simulasi balasan AI gagal.");
            }
        } catch {
            flash("error", "Gagal menghubungi server untuk simulasi balasan.");
        } finally {
            setSimReplyLoading(false);
        }
    };

    const handleEnqueueBatch = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!canManage) {
            requestAccess(data.permission_code);
            return;
        }
        const manual = manualHandlesText
            .split(/[\n,\s]+/)
            .map((s) => s.trim())
            .filter(Boolean);
        const allCreators = Array.from(
            new Set([...selectedCrmHandles, ...manual]),
        );
        if (allCreators.length === 0) {
            flash("error", "Pilih atau ketik minimal 1 @username kreator.");
            return;
        }

        setEnqueueBusy(true);
        setBanner(null);
        try {
            const res = await apiFetch("/affiliates/auto-chat/jobs/enqueue", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    creators: allCreators,
                    scenario: enqueueScenario,
                    card_type: enqueueCardType,
                    card_ref_id: enqueueCardRef || null,
                }),
            });
            const json = await res.json();
            if (res.ok && json.ok) {
                syncPayload(json.payload);
                setSelectedCrmHandles([]);
                setManualHandlesText("");
                flash("success", json.message);
            } else {
                flash(
                    "error",
                    json.message ?? "Gagal menambahkan antrean Auto-Chat.",
                );
            }
        } catch {
            flash("error", "Koneksi terputus saat menambahkan antrean.");
        } finally {
            setEnqueueBusy(false);
        }
    };

    const handleProcessQueue = async () => {
        if (!canManage) {
            requestAccess(data.permission_code);
            return;
        }
        if (
            !window.confirm(
                "Kirim hingga 5 pesan antrean outreach ke kreator TikTok Shop sekarang?",
            )
        ) {
            return;
        }
        setProcessingQueue(true);
        setBanner(null);
        try {
            const res = await apiFetch("/affiliates/auto-chat/jobs/process", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ max: 5 }),
            });
            const json = await res.json();
            if (res.ok) {
                syncPayload(json.payload);
                flash("success", json.message ?? "Antrean selesai diproses.");
            } else {
                flash("error", json.message ?? "Gagal memproses antrean.");
            }
        } catch {
            flash("error", "Koneksi terputus saat memproses antrean.");
        } finally {
            setProcessingQueue(false);
        }
    };

    const handleCancelJob = async (jobId: number) => {
        if (!canManage) {
            requestAccess(data.permission_code);
            return;
        }
        setCancellingJobId(jobId);
        try {
            const res = await apiFetch(
                `/affiliates/auto-chat/jobs/${jobId}/cancel`,
                {
                    method: "POST",
                    headers: {
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                },
            );
            const json = await res.json();
            if (res.ok && json.ok) {
                syncPayload(json.payload);
                flash("success", json.message);
            } else {
                flash("error", json.message ?? "Gagal membatalkan antrean.");
            }
        } catch {
            flash("error", "Koneksi terputus saat membatalkan antrean.");
        } finally {
            setCancellingJobId(null);
        }
    };

    const handleScanInbox = async () => {
        if (!canManage) {
            requestAccess(data.permission_code);
            return;
        }
        setScanningInbox(true);
        setBanner(null);
        try {
            const res = await apiFetch("/affiliates/auto-chat/inbox/scan", {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
            });
            const json = await res.json();
            if (res.ok) {
                syncPayload(json.payload);
                flash("success", json.message ?? "Pemindaian Inbox selesai.");
            } else {
                flash("error", json.message ?? "Gagal memindai Inbox Kreator.");
            }
        } catch {
            flash("error", "Koneksi terputus saat memindai Inbox.");
        } finally {
            setScanningInbox(false);
        }
    };

    const handleApproveDraft = async (state: AiStateRow, sendCard: boolean) => {
        if (!canManage) {
            requestAccess(data.permission_code);
            return;
        }
        setBusyStateId(state.id);
        setBanner(null);
        try {
            const replyText = draftEdits[state.id] ?? state.draft_reply ?? "";
            const res = await apiFetch(
                `/affiliates/auto-chat/inbox/${state.id}/approve`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({
                        reply: replyText,
                        send_card: sendCard,
                    }),
                },
            );
            const json = await res.json();
            if (res.ok && json.ok) {
                syncPayload(json.payload);
                flash("success", json.message);
            } else {
                flash("error", json.message ?? "Gagal mengirim draf balasan.");
            }
        } catch {
            flash("error", "Koneksi terputus saat mengirim balasan.");
        } finally {
            setBusyStateId(null);
        }
    };

    const handleDismissState = async (
        stateId: number,
        action: "resolve" | "dismiss" | "resume",
    ) => {
        if (!canManage) {
            requestAccess(data.permission_code);
            return;
        }
        setBusyStateId(stateId);
        try {
            const res = await apiFetch(
                `/affiliates/auto-chat/inbox/${stateId}/dismiss`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        ...csrfHeaders(),
                    },
                    body: JSON.stringify({ action }),
                },
            );
            const json = await res.json();
            if (res.ok && json.ok) {
                syncPayload(json.payload);
                flash("success", json.message);
            } else {
                flash("error", json.message ?? "Gagal memperbarui status.");
            }
        } catch {
            flash("error", "Koneksi terputus.");
        } finally {
            setBusyStateId(null);
        }
    };

    const toggleTopic = (topicKey: string) => {
        setForm((prev) => {
            const exists = prev.allowed_topics_json.includes(topicKey);
            return {
                ...prev,
                allowed_topics_json: exists
                    ? prev.allowed_topics_json.filter((t) => t !== topicKey)
                    : [...prev.allowed_topics_json, topicKey],
            };
        });
    };

    const attentionCount = useMemo(
        () => data.stats.draft_ready + data.stats.needs_admin,
        [data.stats],
    );

    return (
        <>
            <Head title="Auto-Chat dan AI Inbox Kreator — CRM Junso" />

            <div className="space-y-5">
                {/* Page Header */}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="min-w-0">
                        <h1 className="text-[18px] font-semibold tracking-tight text-text-primary sm:text-[21px]">
                            Auto-Chat dan AI Inbox Kreator
                        </h1>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Link
                            href="/affiliates?platform=inbox"
                            className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-xs font-medium text-text-primary transition-colors hover:bg-surface-muted"
                        >
                            <ArrowLeft className="h-3.5 w-3.5" />
                            Inbox Kreator
                        </Link>
                        {!canManage && (
                            <button
                                type="button"
                                onClick={() =>
                                    requestAccess(data.permission_code)
                                }
                                className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-xs font-semibold text-white transition-colors hover:bg-navy-hover"
                            >
                                <KeyRound className="h-3.5 w-3.5" />
                                Minta Akses
                            </button>
                        )}
                    </div>
                </div>

                {/* Flash Banner */}
                {banner && (
                    <div
                        className={`flex items-center justify-between gap-2 rounded-lg border px-4 py-2.5 text-xs font-medium ${
                            banner.type === "success"
                                ? "border-emerald-200 bg-emerald-50 text-[#15803D]"
                                : "border-rose-200 bg-rose-50 text-[#B42318]"
                        }`}
                    >
                        <span>{banner.text}</span>
                        <button
                            type="button"
                            onClick={() => setBanner(null)}
                            className="text-[11px] underline"
                        >
                            Tutup
                        </button>
                    </div>
                )}

                {/* Lock Banner khusus Karyawan sebelum disetujui Administrator */}
                {!canManage && (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-[10px] border border-border-subtle bg-surface p-4">
                        <div className="flex items-start gap-3">
                            <span className="mt-0.5 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-navy/[0.08] text-navy">
                                <KeyRound className="h-4 w-4" />
                            </span>
                            <div>
                                <p className="text-[13.5px] font-semibold text-text-primary">
                                    Akses pengaturan membutuhkan persetujuan
                                    Administrator
                                </p>
                                <p className="mt-0.5 max-w-2xl text-xs leading-relaxed text-text-secondary">
                                    Input data penawaran, template pesan
                                    outreach, aturan balas otomatis AI, dan
                                    antrean Auto-Chat hanya dapat diubah oleh
                                    Administrator, Owner, atau Karyawan yang
                                    sudah diberi izin{" "}
                                    <strong>
                                        Auto-Chat dan AI Inbox Affiliate
                                    </strong>
                                    . Anda tetap dapat membalas chat kreator
                                    secara manual di Inbox Kreator.
                                </p>
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={() => requestAccess(data.permission_code)}
                            className="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-lg bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover"
                        >
                            <KeyRound className="h-3.5 w-3.5" />
                            Minta Akses ke Administrator
                        </button>
                    </div>
                )}

                {/* Primary KPI Strip (1 clean white surface with 4 metric columns) */}
                <div className="junso-kpi-grid grid grid-cols-2 gap-px overflow-hidden rounded-[10px] border border-border-subtle bg-border-subtle sm:grid-cols-4">
                    <div className="min-w-0 bg-surface p-3.5 sm:p-4">
                        <p className="text-[12px] font-medium text-text-muted">
                            Status Mesin
                        </p>
                        <div className="mt-1.5 flex flex-wrap items-center gap-1.5">
                            <span
                                className={`inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-[11px] font-semibold ${
                                    data.setting.outreach_enabled
                                        ? "border-emerald-200 bg-emerald-50 text-[#15803D]"
                                        : "border-border-subtle bg-surface-muted text-text-secondary"
                                }`}
                            >
                                Outreach:{" "}
                                {data.setting.outreach_enabled
                                    ? "Aktif"
                                    : "Nonaktif"}
                            </span>
                            <span
                                className={`inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-[11px] font-semibold ${
                                    data.setting.auto_reply_enabled
                                        ? "border-navy/20 bg-navy/[0.08] text-navy"
                                        : "border-border-subtle bg-surface-muted text-text-secondary"
                                }`}
                            >
                                AI:{" "}
                                {!data.setting.auto_reply_enabled
                                    ? "Nonaktif"
                                    : data.setting.auto_reply_mode ===
                                        "full_auto"
                                      ? "Otomatis"
                                      : "Semi-Auto"}
                            </span>
                        </div>
                    </div>

                    <div className="min-w-0 bg-surface p-3.5 sm:p-4">
                        <p className="text-[12px] font-medium text-text-muted">
                            Terkirim Hari Ini
                        </p>
                        <p className="mt-1 text-[18px] font-semibold tracking-tight text-text-primary tabular-nums sm:text-[20px]">
                            {data.stats.sent_today}
                            <span className="mt-0.5 block text-xs font-normal text-text-muted sm:mt-0 sm:ml-1 sm:inline">
                                / {data.stats.daily_limit} batas harian
                            </span>
                        </p>
                    </div>

                    <div className="min-w-0 bg-surface p-3.5 sm:p-4">
                        <p className="text-[12px] font-medium text-text-muted">
                            Antrean Menunggu
                        </p>
                        <p className="mt-1 text-[18px] font-semibold tracking-tight text-text-primary tabular-nums sm:text-[20px]">
                            {data.stats.queued}
                            <span className="mt-0.5 block text-xs font-normal text-text-muted sm:mt-0 sm:ml-1.5 sm:inline">
                                ({data.stats.replied_total} dibalas)
                            </span>
                        </p>
                    </div>

                    <div className="min-w-0 bg-surface p-3.5 sm:p-4">
                        <p className="text-[12px] font-medium text-text-muted">
                            Draf AI dan Eskalasi
                        </p>
                        <p className="mt-1 text-[18px] font-semibold tracking-tight text-text-primary tabular-nums sm:text-[20px]">
                            {data.stats.draft_ready}
                            <span className="mt-0.5 block text-xs font-normal text-[#B42318] sm:mt-0 sm:ml-1.5 sm:inline">
                                · {data.stats.needs_admin} perlu admin
                            </span>
                        </p>
                    </div>
                </div>

                {/* Minimal Horizontal Tab Bar */}
                <div className="flex items-center gap-1 overflow-x-auto border-b border-border-subtle">
                    {(
                        [
                            {
                                key: "data",
                                label: "Data dan Template",
                                icon: Save,
                            },
                            {
                                key: "rules",
                                label: "Aturan AI dan Simulasi",
                                icon: FlaskConical,
                            },
                            {
                                key: "queue",
                                label: `Antrean Auto-Chat (${data.stats.queued})`,
                                icon: Send,
                            },
                            {
                                key: "inbox_ai",
                                label: `Draf dan Eskalasi AI${attentionCount > 0 ? ` (${attentionCount})` : ""}`,
                                icon: Bot,
                            },
                        ] as const
                    ).map(({ key, label, icon: Icon }) => {
                        const active = activeTab === key;
                        return (
                            <button
                                key={key}
                                type="button"
                                onClick={() => setActiveTab(key)}
                                className={`inline-flex shrink-0 items-center gap-1.5 border-b-2 px-3.5 py-2.5 text-[13px] font-medium transition-colors ${
                                    active
                                        ? "border-navy text-navy"
                                        : "border-transparent text-text-muted hover:text-text-primary"
                                }`}
                            >
                                <Icon className="h-3.5 w-3.5" />
                                {label}
                            </button>
                        );
                    })}
                </div>

                {/* ================= TAB 1: DATA PENAWARAN & TEMPLATE ================= */}
                {activeTab === "data" && (
                    <form
                        onSubmit={handleSaveSettings}
                        className="grid grid-cols-1 gap-5 lg:grid-cols-12"
                    >
                        {/* Kiri: Data Penawaran Resmi */}
                        <div className="space-y-4 rounded-[10px] border border-border-subtle bg-surface p-5 lg:col-span-6">
                            <div>
                                <h2 className="text-[15px] font-semibold text-text-primary">
                                    Data Penawaran Resmi JUNSO
                                </h2>
                                <p className="mt-0.5 text-xs text-text-muted">
                                    Sumber fakta tunggal untuk seluruh pesan
                                    Auto-Chat dan balasan AI.
                                </p>
                            </div>

                            <div className="grid grid-cols-1 gap-3.5 sm:grid-cols-2">
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-text-primary">
                                        Nama Brand / Toko
                                    </label>
                                    <input
                                        type="text"
                                        disabled={!canManage}
                                        value={form.brand_name}
                                        onChange={(e) =>
                                            setForm({
                                                ...form,
                                                brand_name: e.target.value,
                                            })
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-text-primary">
                                        Nomor WhatsApp Admin Affiliate
                                    </label>
                                    <input
                                        type="text"
                                        disabled={!canManage}
                                        value={form.whatsapp_contact}
                                        onChange={(e) =>
                                            setForm({
                                                ...form,
                                                whatsapp_contact:
                                                    e.target.value,
                                            })
                                        }
                                        placeholder="+62 851-xxxx-xxxx"
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                    />
                                </div>
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-text-primary">
                                    Tautan Formulir Affiliate Resmi
                                </label>
                                <input
                                    type="text"
                                    disabled={!canManage}
                                    value={form.form_url}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            form_url: e.target.value,
                                        })
                                    }
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                />
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-text-primary">
                                    Ringkasan Komisi Affiliate
                                </label>
                                <input
                                    type="text"
                                    disabled={!canManage}
                                    value={form.commission_summary}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            commission_summary: e.target.value,
                                        })
                                    }
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                />
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-text-primary">
                                    Kebijakan Sampel Gratis
                                </label>
                                <textarea
                                    rows={2}
                                    disabled={!canManage}
                                    value={form.sample_policy}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            sample_policy: e.target.value,
                                        })
                                    }
                                    className="w-full rounded-lg border border-border-subtle bg-surface p-2.5 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                />
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-text-primary">
                                    Poin Keunggulan Program
                                </label>
                                <textarea
                                    rows={3}
                                    disabled={!canManage}
                                    value={form.offer_highlights}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            offer_highlights: e.target.value,
                                        })
                                    }
                                    className="w-full rounded-lg border border-border-subtle bg-surface p-2.5 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                />
                            </div>

                            <div className="grid grid-cols-1 gap-3.5 sm:grid-cols-2">
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-text-primary">
                                        Kartu Lampiran Bawaan
                                    </label>
                                    <select
                                        disabled={!canManage}
                                        value={form.attach_card_type}
                                        onChange={(e) =>
                                            setForm({
                                                ...form,
                                                attach_card_type: e.target
                                                    .value as AutoChatSettingData["attach_card_type"],
                                            })
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                    >
                                        <option value="none">
                                            Tanpa kartu (teks saja)
                                        </option>
                                        <option value="product">
                                            Kartu Produk JUNSO
                                        </option>
                                        <option value="target_collaboration">
                                            Kartu Target Collaboration
                                        </option>
                                    </select>
                                </div>

                                <div>
                                    <label className="mb-1 block text-xs font-medium text-text-primary">
                                        Produk TikTok Default
                                    </label>
                                    <select
                                        disabled={!canManage}
                                        value={form.default_product_id}
                                        onChange={(e) =>
                                            setForm({
                                                ...form,
                                                default_product_id:
                                                    e.target.value,
                                            })
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                    >
                                        <option value="">
                                            -- Pilih produk default --
                                        </option>
                                        {data.tiktok_products.map((p) => (
                                            <option
                                                key={p.product_id}
                                                value={p.product_id}
                                            >
                                                {p.title}
                                                {p.sku ? ` (${p.sku})` : ""}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-text-primary">
                                    ID Target Collaboration Default (opsional)
                                </label>
                                <input
                                    type="text"
                                    disabled={!canManage}
                                    value={form.default_target_collaboration_id}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            default_target_collaboration_id:
                                                e.target.value,
                                        })
                                    }
                                    placeholder="Contoh: 7721973581912213269"
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                />
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-text-primary">
                                    Instruksi Gaya Bahasa Khusus untuk AI
                                    (opsional)
                                </label>
                                <textarea
                                    rows={2}
                                    disabled={!canManage}
                                    value={form.extra_instructions}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            extra_instructions: e.target.value,
                                        })
                                    }
                                    placeholder="Misal: Selalu sapa dengan Kak, bahasa santai tapi tetap sopan, arahkan ke formulir dulu."
                                    className="w-full rounded-lg border border-border-subtle bg-surface p-2.5 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                />
                            </div>
                        </div>

                        {/* Kanan: 3 Template Pesan Outreach */}
                        <div className="space-y-4 rounded-[10px] border border-border-subtle bg-surface p-5 lg:col-span-6">
                            <div>
                                <h2 className="text-[15px] font-semibold text-text-primary">
                                    Template Pesan Outreach
                                </h2>
                                <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                    <span className="text-[11px] text-text-muted">
                                        Variabel otomatis:
                                    </span>
                                    {TEMPLATE_VARS.map((v) => (
                                        <code
                                            key={v}
                                            className="rounded border border-border-subtle bg-surface-muted px-1.5 py-0.5 text-[11px] text-navy"
                                        >
                                            {v}
                                        </code>
                                    ))}
                                </div>
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-text-primary">
                                    1. Undangan Kreator Baru
                                </label>
                                <textarea
                                    rows={5}
                                    disabled={!canManage}
                                    value={form.template_outreach}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            template_outreach: e.target.value,
                                        })
                                    }
                                    className="w-full rounded-lg border border-border-subtle bg-surface p-2.5 text-[13px] leading-relaxed outline-none focus:border-navy disabled:bg-surface-muted"
                                />
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-text-primary">
                                    2. Follow-Up Halus (Belum Dibalas)
                                </label>
                                <textarea
                                    rows={4}
                                    disabled={!canManage}
                                    value={form.template_followup}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            template_followup: e.target.value,
                                        })
                                    }
                                    className="w-full rounded-lg border border-border-subtle bg-surface p-2.5 text-[13px] leading-relaxed outline-none focus:border-navy disabled:bg-surface-muted"
                                />
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-text-primary">
                                    3. Pengingat Sampel Belum Upload Video
                                </label>
                                <textarea
                                    rows={4}
                                    disabled={!canManage}
                                    value={form.template_sample_reminder}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            template_sample_reminder:
                                                e.target.value,
                                        })
                                    }
                                    className="w-full rounded-lg border border-border-subtle bg-surface p-2.5 text-[13px] leading-relaxed outline-none focus:border-navy disabled:bg-surface-muted"
                                />
                            </div>

                            <label className="flex items-start gap-2.5 rounded-lg border border-border-subtle bg-surface-muted/40 p-3 text-xs">
                                <input
                                    type="checkbox"
                                    disabled={!canManage}
                                    checked={form.ai_personalize_outreach}
                                    onChange={(e) =>
                                        setForm({
                                            ...form,
                                            ai_personalize_outreach:
                                                e.target.checked,
                                        })
                                    }
                                    className="mt-0.5 h-4 w-4 rounded border-border-subtle accent-navy"
                                />
                                <span>
                                    <strong className="font-semibold text-text-primary">
                                        Variasi kalimat ringan via AI
                                        (anti-spam)
                                    </strong>
                                    <span className="mt-0.5 block text-text-muted">
                                        AI menyesuaikan susunan kata agar terasa
                                        natural tanpa mengubah komisi, tautan
                                        formulir, atau nomor WhatsApp resmi.
                                    </span>
                                </span>
                            </label>

                            {canManage && (
                                <div className="flex items-center justify-between gap-2 border-t border-border-subtle pt-3">
                                    <span className="text-[11px] text-text-muted">
                                        {data.setting.updated_at
                                            ? `Terakhir disimpan ${formatDateTime(data.setting.updated_at)}${data.setting.updated_by_name ? ` oleh ${data.setting.updated_by_name}` : ""}`
                                            : "Belum pernah diubah"}
                                    </span>
                                    <button
                                        type="submit"
                                        disabled={saving}
                                        className="inline-flex h-10 items-center gap-1.5 rounded-lg bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover disabled:opacity-50"
                                    >
                                        {saving ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Save className="h-3.5 w-3.5" />
                                        )}
                                        Simpan Data dan Template
                                    </button>
                                </div>
                            )}
                        </div>
                    </form>
                )}

                {/* ================= TAB 2: ATURAN AI & UJI SIMULASI ================= */}
                {activeTab === "rules" && (
                    <div className="grid grid-cols-1 gap-5 lg:grid-cols-12">
                        {/* Kiri: Aturan & Pagar Pengaman */}
                        <form
                            onSubmit={handleSaveSettings}
                            className="space-y-4 rounded-[10px] border border-border-subtle bg-surface p-5 lg:col-span-6"
                        >
                            <div>
                                <h2 className="text-[15px] font-semibold text-text-primary">
                                    Saklar dan Pagar Pengaman
                                </h2>
                                <p className="mt-0.5 text-xs text-text-muted">
                                    Tetap nonaktif sampai Anda selesai menguji
                                    simulasi di sebelah kanan.
                                </p>
                            </div>

                            <div className="space-y-2.5">
                                <label className="flex items-start justify-between gap-3 rounded-lg border border-border-subtle p-3">
                                    <div>
                                        <p className="text-[13px] font-semibold text-text-primary">
                                            Auto-Chat Outreach Terjadwal
                                        </p>
                                        <p className="text-[11.5px] text-text-muted">
                                            Memproses antrean kreator otomatis
                                            tiap 5 menit sesuai kuota dan jam
                                            WIB.
                                        </p>
                                    </div>
                                    <input
                                        type="checkbox"
                                        disabled={!canManage}
                                        checked={form.outreach_enabled}
                                        onChange={(e) =>
                                            setForm({
                                                ...form,
                                                outreach_enabled:
                                                    e.target.checked,
                                            })
                                        }
                                        className="mt-1 h-4 w-4 accent-navy"
                                    />
                                </label>

                                <label className="flex items-start justify-between gap-3 rounded-lg border border-border-subtle p-3">
                                    <div>
                                        <p className="text-[13px] font-semibold text-text-primary">
                                            AI Auto-Reply Inbox Kreator
                                        </p>
                                        <p className="text-[11.5px] text-text-muted">
                                            Memantau balasan masuk kreator dan
                                            menyiapkan atau mengirim balasan AI.
                                        </p>
                                    </div>
                                    <input
                                        type="checkbox"
                                        disabled={!canManage}
                                        checked={form.auto_reply_enabled}
                                        onChange={(e) =>
                                            setForm({
                                                ...form,
                                                auto_reply_enabled:
                                                    e.target.checked,
                                            })
                                        }
                                        className="mt-1 h-4 w-4 accent-navy"
                                    />
                                </label>
                            </div>

                            <div>
                                <label className="mb-1.5 block text-xs font-medium text-text-primary">
                                    Mode AI Auto-Reply
                                </label>
                                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                    {(
                                        [
                                            {
                                                key: "semi_auto",
                                                title: "Semi-Otomatis (Draf Dulu)",
                                                desc: "AI siapkan draf balasan, tim klik Setujui dan Kirim.",
                                            },
                                            {
                                                key: "full_auto",
                                                title: "Otomatis Penuh",
                                                desc: "AI langsung kirim untuk topik aman, topik sensitif tetap ke admin.",
                                            },
                                        ] as const
                                    ).map((opt) => {
                                        const selected =
                                            form.auto_reply_mode === opt.key;
                                        return (
                                            <button
                                                key={opt.key}
                                                type="button"
                                                disabled={!canManage}
                                                onClick={() =>
                                                    setForm({
                                                        ...form,
                                                        auto_reply_mode:
                                                            opt.key,
                                                    })
                                                }
                                                className={`rounded-lg border p-3 text-left transition-colors ${
                                                    selected
                                                        ? "border-navy bg-navy/[0.05]"
                                                        : "border-border-subtle bg-surface hover:bg-surface-muted/50"
                                                }`}
                                            >
                                                <p className="text-xs font-semibold text-text-primary">
                                                    {opt.title}
                                                </p>
                                                <p className="mt-0.5 text-[11px] text-text-muted">
                                                    {opt.desc}
                                                </p>
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-text-primary">
                                        Maks. Kreator / Hari
                                    </label>
                                    <input
                                        type="number"
                                        min={1}
                                        max={150}
                                        disabled={!canManage}
                                        value={form.daily_outreach_limit}
                                        onChange={(e) =>
                                            setForm({
                                                ...form,
                                                daily_outreach_limit: Number(
                                                    e.target.value,
                                                ),
                                            })
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle px-3 text-[13px] tabular-nums outline-none focus:border-navy disabled:bg-surface-muted"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-text-primary">
                                        Batas Pesan Awal (1–5)
                                    </label>
                                    <input
                                        type="number"
                                        min={1}
                                        max={5}
                                        disabled={!canManage}
                                        value={form.max_initial_messages}
                                        onChange={(e) =>
                                            setForm({
                                                ...form,
                                                max_initial_messages: Number(
                                                    e.target.value,
                                                ),
                                            })
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle px-3 text-[13px] tabular-nums outline-none focus:border-navy disabled:bg-surface-muted"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-text-primary">
                                        Jeda Admin (jam)
                                    </label>
                                    <input
                                        type="number"
                                        min={1}
                                        max={168}
                                        disabled={!canManage}
                                        value={form.human_pause_hours}
                                        onChange={(e) =>
                                            setForm({
                                                ...form,
                                                human_pause_hours: Number(
                                                    e.target.value,
                                                ),
                                            })
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle px-3 text-[13px] tabular-nums outline-none focus:border-navy disabled:bg-surface-muted"
                                    />
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-text-primary">
                                        Jam Aktif Mulai (WIB)
                                    </label>
                                    <input
                                        type="time"
                                        disabled={!canManage}
                                        value={form.active_hours_start}
                                        onChange={(e) =>
                                            setForm({
                                                ...form,
                                                active_hours_start:
                                                    e.target.value,
                                            })
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle px-3 text-[13px] tabular-nums outline-none focus:border-navy disabled:bg-surface-muted"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-text-primary">
                                        Jam Aktif Selesai (WIB)
                                    </label>
                                    <input
                                        type="time"
                                        disabled={!canManage}
                                        value={form.active_hours_end}
                                        onChange={(e) =>
                                            setForm({
                                                ...form,
                                                active_hours_end:
                                                    e.target.value,
                                            })
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle px-3 text-[13px] tabular-nums outline-none focus:border-navy disabled:bg-surface-muted"
                                    />
                                </div>
                            </div>

                            <div>
                                <label className="mb-1.5 block text-xs font-medium text-text-primary">
                                    Topik Aman yang Boleh Dijawab AI
                                </label>
                                <div className="flex flex-wrap gap-1.5">
                                    {TOPIC_OPTIONS.map((t) => {
                                        const on =
                                            form.allowed_topics_json.includes(
                                                t.key,
                                            );
                                        return (
                                            <button
                                                key={t.key}
                                                type="button"
                                                disabled={!canManage}
                                                onClick={() =>
                                                    toggleTopic(t.key)
                                                }
                                                className={`inline-flex h-8 items-center gap-1 rounded-md border px-2.5 text-xs font-medium transition-colors ${
                                                    on
                                                        ? "border-navy bg-navy text-white"
                                                        : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted"
                                                }`}
                                            >
                                                {on && (
                                                    <Check className="h-3 w-3" />
                                                )}
                                                {t.label}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-text-primary">
                                    Kata Kunci Wajib Eskalasi ke Admin Manusia
                                    (pisahkan koma)
                                </label>
                                <textarea
                                    rows={2}
                                    disabled={!canManage}
                                    value={escalationText}
                                    onChange={(e) =>
                                        setEscalationText(e.target.value)
                                    }
                                    className="w-full rounded-lg border border-border-subtle bg-surface p-2.5 text-xs outline-none focus:border-navy disabled:bg-surface-muted"
                                />
                            </div>

                            {canManage && (
                                <div className="flex justify-end border-t border-border-subtle pt-3">
                                    <button
                                        type="submit"
                                        disabled={saving}
                                        className="inline-flex h-10 items-center gap-1.5 rounded-lg bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover disabled:opacity-50"
                                    >
                                        {saving ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Save className="h-3.5 w-3.5" />
                                        )}
                                        Simpan Aturan AI
                                    </button>
                                </div>
                            )}
                        </form>

                        {/* Kanan: Uji Simulasi Langsung (0 Kirim ke TikTok) */}
                        <div className="space-y-4 lg:col-span-6">
                            {/* Simulasi Outreach */}
                            <div className="space-y-3 rounded-[10px] border border-border-subtle bg-surface p-5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h3 className="flex items-center gap-1.5 text-[14px] font-semibold text-text-primary">
                                        <FlaskConical className="h-4 w-4 text-navy" />
                                        Uji Simulasi Pesan Outreach
                                    </h3>
                                    <span className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[11px] font-medium text-text-muted">
                                        Aman · Tidak dikirim ke TikTok
                                    </span>
                                </div>

                                <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                                    <input
                                        type="text"
                                        value={simOutreachCreator}
                                        onChange={(e) =>
                                            setSimOutreachCreator(
                                                e.target.value,
                                            )
                                        }
                                        placeholder="@contoh_kreator"
                                        className="h-9 rounded-lg border border-border-subtle px-3 text-[13px] outline-none focus:border-navy"
                                    />
                                    <select
                                        value={simOutreachScenario}
                                        onChange={(e) =>
                                            setSimOutreachScenario(
                                                e.target.value as
                                                    | "outreach"
                                                    | "followup"
                                                    | "sample_reminder",
                                            )
                                        }
                                        className="h-9 rounded-lg border border-border-subtle px-2.5 text-[13px] outline-none focus:border-navy"
                                    >
                                        <option value="outreach">
                                            Undangan Kreator Baru
                                        </option>
                                        <option value="followup">
                                            Follow-Up Belum Balas
                                        </option>
                                        <option value="sample_reminder">
                                            Pengingat Sampel
                                        </option>
                                    </select>
                                </div>

                                <button
                                    type="button"
                                    disabled={simOutreachLoading}
                                    onClick={() => void handleSimulateOutreach()}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-navy bg-surface px-3.5 text-xs font-semibold text-navy transition-colors hover:bg-surface-muted disabled:opacity-50"
                                >
                                    {simOutreachLoading ? (
                                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                    ) : (
                                        <Sparkles className="h-3.5 w-3.5" />
                                    )}
                                    Pratinjau Pesan Outreach
                                </button>

                                {simOutreachResult && (
                                    <div className="space-y-2 rounded-lg border border-border-subtle bg-[#F4F6FA] p-3.5 text-xs">
                                        <div className="flex flex-wrap items-center justify-between gap-2 text-[11px] text-text-muted">
                                            <span>
                                                Mesin:{" "}
                                                <strong className="text-navy">
                                                    {simOutreachResult.provider ===
                                                    "gemini"
                                                        ? "AI Personalisasi"
                                                        : "Template Resmi"}
                                                </strong>
                                            </span>
                                            <span className="tabular-nums">
                                                {simOutreachResult.char_count}{" "}
                                                karakter
                                            </span>
                                        </div>
                                        <p className="whitespace-pre-wrap leading-relaxed text-text-primary">
                                            {simOutreachResult.message}
                                        </p>
                                        {simOutreachResult.card_type && (
                                            <p className="text-[11px] font-medium text-navy">
                                                + Lampiran:{" "}
                                                {simOutreachResult.card_type} (
                                                {simOutreachResult.card_ref_id})
                                            </p>
                                        )}
                                    </div>
                                )}
                            </div>

                            {/* Simulasi Auto-Reply & Guardrail Eskalasi */}
                            <div className="space-y-3 rounded-[10px] border border-border-subtle bg-surface p-5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h3 className="flex items-center gap-1.5 text-[14px] font-semibold text-text-primary">
                                        <Bot className="h-4 w-4 text-navy" />
                                        Uji Simulasi Auto-Reply AI dan Eskalasi
                                    </h3>
                                </div>

                                <div className="flex flex-wrap gap-1.5">
                                    {[
                                        "Kak komisi berapa persen dan syarat sampel gratisnya apa?",
                                        "Halo kak, link pendaftaran affiliate JUNSO dimana ya?",
                                        "Halo kak, ratecard endorse aku 2 juta per video ya, bisa?",
                                    ].map((sample, i) => (
                                        <button
                                            key={i}
                                            type="button"
                                            onClick={() =>
                                                void handleSimulateReply(sample)
                                            }
                                            className="rounded-md border border-border-subtle bg-surface-muted/60 px-2 py-1 text-[11px] text-text-secondary hover:border-navy hover:text-navy"
                                        >
                                            Contoh {i + 1}
                                        </button>
                                    ))}
                                </div>

                                <input
                                    type="text"
                                    value={simReplyCreator}
                                    onChange={(e) =>
                                        setSimReplyCreator(e.target.value)
                                    }
                                    placeholder="@contoh_kreator"
                                    className="h-9 w-full rounded-lg border border-border-subtle px-3 text-[13px] outline-none focus:border-navy"
                                />

                                <textarea
                                    rows={2}
                                    value={simReplyInput}
                                    onChange={(e) =>
                                        setSimReplyInput(e.target.value)
                                    }
                                    placeholder="Ketik contoh balasan dari kreator..."
                                    className="w-full rounded-lg border border-border-subtle p-2.5 text-[13px] outline-none focus:border-navy"
                                />

                                <button
                                    type="button"
                                    disabled={
                                        simReplyLoading || !simReplyInput.trim()
                                    }
                                    onClick={() => void handleSimulateReply()}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-xs font-semibold text-white transition-colors hover:bg-navy-hover disabled:opacity-50"
                                >
                                    {simReplyLoading ? (
                                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                    ) : (
                                        <Bot className="h-3.5 w-3.5" />
                                    )}
                                    Uji Balasan AI
                                </button>

                                {simReplyResult && (
                                    <div
                                        className={`space-y-2 rounded-lg border p-3.5 text-xs ${
                                            simReplyResult.decision ===
                                            "escalate"
                                                ? "border-amber-200 bg-[#FFFBEB]"
                                                : "border-emerald-200 bg-emerald-50/50"
                                        }`}
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <span
                                                className={`inline-flex items-center gap-1 font-semibold ${
                                                    simReplyResult.decision ===
                                                    "escalate"
                                                        ? "text-[#B42318]"
                                                        : "text-[#15803D]"
                                                }`}
                                            >
                                                {simReplyResult.decision ===
                                                "escalate" ? (
                                                    <>
                                                        <ShieldAlert className="h-3.5 w-3.5" />
                                                        Eskalasi ke Admin
                                                        Manusia
                                                    </>
                                                ) : (
                                                    <>
                                                        <ShieldCheck className="h-3.5 w-3.5" />
                                                        Aman Dijawab AI (Topik:{" "}
                                                        {simReplyResult.topic})
                                                    </>
                                                )}
                                            </span>
                                            <span className="text-[11px] text-text-muted">
                                                {simReplyResult.provider}
                                            </span>
                                        </div>
                                        <p className="text-[11.5px] text-text-secondary">
                                            {simReplyResult.escalation_reason ??
                                                simReplyResult.reason}
                                        </p>
                                        {simReplyResult.reply && (
                                            <div className="rounded-md border border-border-subtle bg-surface p-2.5 text-[12.5px] leading-relaxed text-text-primary">
                                                {simReplyResult.reply}
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                )}

                {/* ================= TAB 3: ANTREAN AUTO-CHAT ================= */}
                {activeTab === "queue" && (
                    <div className="space-y-5">
                        {/* Form Tambah Antrean */}
                        <form
                            onSubmit={handleEnqueueBatch}
                            className="space-y-4 rounded-[10px] border border-border-subtle bg-surface p-5"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h2 className="text-[15px] font-semibold text-text-primary">
                                        Buat Antrean Auto-Chat Kreator
                                    </h2>
                                    <p className="mt-0.5 text-xs text-text-muted">
                                        Otomatis menghormati kuota harian (
                                        {data.setting.daily_outreach_limit}{" "}
                                        kreator/hari) dan batas{" "}
                                        {data.setting.max_initial_messages}{" "}
                                        pesan awal TikTok.
                                    </p>
                                </div>
                                {canManage && (
                                    <button
                                        type="button"
                                        disabled={
                                            processingQueue ||
                                            data.stats.queued === 0
                                        }
                                        onClick={() =>
                                            void handleProcessQueue()
                                        }
                                        className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-navy bg-surface px-3.5 text-xs font-semibold text-navy transition-colors hover:bg-surface-muted disabled:opacity-50"
                                    >
                                        {processingQueue ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Play className="h-3.5 w-3.5" />
                                        )}
                                        Proses 5 Antrean Sekarang
                                    </button>
                                )}
                            </div>

                            <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
                                <div className="space-y-3 lg:col-span-5">
                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-text-primary">
                                            Skenario Pesan
                                        </label>
                                        <select
                                            disabled={!canManage}
                                            value={enqueueScenario}
                                            onChange={(e) =>
                                                setEnqueueScenario(
                                                    e.target.value as
                                                        | "outreach"
                                                        | "followup"
                                                        | "sample_reminder",
                                                )
                                            }
                                            className="h-9 w-full rounded-lg border border-border-subtle px-2.5 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                        >
                                            <option value="outreach">
                                                Undangan Kreator Baru
                                            </option>
                                            <option value="followup">
                                                Follow-Up Belum Balas
                                            </option>
                                            <option value="sample_reminder">
                                                Pengingat Sampel Belum Upload
                                            </option>
                                        </select>
                                    </div>

                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-text-primary">
                                            Lampiran Kartu
                                        </label>
                                        <select
                                            disabled={!canManage}
                                            value={enqueueCardType}
                                            onChange={(e) =>
                                                setEnqueueCardType(
                                                    e.target.value as
                                                        | "default"
                                                        | "none"
                                                        | "PRODUCT_CARD"
                                                        | "TARGET_COLLABORATION_CARD",
                                                )
                                            }
                                            className="h-9 w-full rounded-lg border border-border-subtle px-2.5 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                        >
                                            <option value="default">
                                                Ikuti Pengaturan Default
                                            </option>
                                            <option value="none">
                                                Tanpa Kartu (Teks Saja)
                                            </option>
                                            <option value="PRODUCT_CARD">
                                                Kartu Produk JUNSO
                                            </option>
                                            <option value="TARGET_COLLABORATION_CARD">
                                                Kartu Target Collaboration
                                            </option>
                                        </select>
                                    </div>

                                    {enqueueCardType === "PRODUCT_CARD" && (
                                        <select
                                            disabled={!canManage}
                                            value={enqueueCardRef}
                                            onChange={(e) =>
                                                setEnqueueCardRef(
                                                    e.target.value,
                                                )
                                            }
                                            className="h-9 w-full rounded-lg border border-border-subtle px-2.5 text-[13px] outline-none focus:border-navy"
                                        >
                                            <option value="">
                                                -- Pilih produk JUNSO --
                                            </option>
                                            {data.tiktok_products.map((p) => (
                                                <option
                                                    key={p.product_id}
                                                    value={p.product_id}
                                                >
                                                    {p.title}
                                                </option>
                                            ))}
                                        </select>
                                    )}

                                    {enqueueCardType ===
                                        "TARGET_COLLABORATION_CARD" && (
                                        <input
                                            type="text"
                                            disabled={!canManage}
                                            value={enqueueCardRef}
                                            onChange={(e) =>
                                                setEnqueueCardRef(
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Masukkan ID Target Collaboration..."
                                            className="h-9 w-full rounded-lg border border-border-subtle px-3 text-[13px] outline-none focus:border-navy"
                                        />
                                    )}
                                </div>

                                <div className="space-y-3 lg:col-span-7">
                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-text-primary">
                                            Ketik atau Tempel Daftar @username
                                            Kreator (pisahkan baris atau koma)
                                        </label>
                                        <textarea
                                            rows={3}
                                            disabled={!canManage}
                                            value={manualHandlesText}
                                            onChange={(e) =>
                                                setManualHandlesText(
                                                    e.target.value,
                                                )
                                            }
                                            placeholder={
                                                "@kreator_satu\n@kreator_dua"
                                            }
                                            className="w-full rounded-lg border border-border-subtle p-2.5 text-[13px] outline-none focus:border-navy disabled:bg-surface-muted"
                                        />
                                    </div>

                                    {data.crm_creators.length > 0 && (
                                        <div>
                                            <p className="mb-1.5 flex items-center gap-1 text-xs font-medium text-text-secondary">
                                                <Users className="h-3.5 w-3.5" />
                                                Atau pilih cepat dari Anggota
                                                Affiliate CRM (
                                                {selectedCrmHandles.length}{" "}
                                                dipilih):
                                            </p>
                                            <div className="flex max-h-28 flex-wrap gap-1.5 overflow-y-auto rounded-lg border border-border-subtle bg-surface-muted/30 p-2">
                                                {data.crm_creators
                                                    .slice(0, 30)
                                                    .map((cr) => {
                                                        const picked =
                                                            selectedCrmHandles.includes(
                                                                cr.username,
                                                            );
                                                        return (
                                                            <button
                                                                key={cr.id}
                                                                type="button"
                                                                disabled={
                                                                    !canManage
                                                                }
                                                                onClick={() =>
                                                                    setSelectedCrmHandles(
                                                                        (
                                                                            prev,
                                                                        ) =>
                                                                            picked
                                                                                ? prev.filter(
                                                                                      (
                                                                                          u,
                                                                                      ) =>
                                                                                          u !==
                                                                                          cr.username,
                                                                                  )
                                                                                : [
                                                                                      ...prev,
                                                                                      cr.username,
                                                                                  ],
                                                                    )
                                                                }
                                                                className={`rounded-md border px-2 py-1 text-[11.5px] font-medium transition-colors ${
                                                                    picked
                                                                        ? "border-navy bg-navy text-white"
                                                                        : "border-border-subtle bg-surface text-text-primary hover:bg-surface-muted"
                                                                }`}
                                                            >
                                                                {cr.username}
                                                            </button>
                                                        );
                                                    })}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </div>

                            {canManage && (
                                <div className="flex justify-end border-t border-border-subtle pt-3">
                                    <button
                                        type="submit"
                                        disabled={enqueueBusy}
                                        className="inline-flex h-10 items-center gap-1.5 rounded-lg bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover disabled:opacity-50"
                                    >
                                        {enqueueBusy ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Plus className="h-3.5 w-3.5" />
                                        )}
                                        Masukkan ke Antrean Auto-Chat
                                    </button>
                                </div>
                            )}
                        </form>

                        {/* Tabel Riwayat Antrean */}
                        <div className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
                            <div className="flex items-center justify-between border-b border-border-subtle px-4 py-3">
                                <h3 className="text-[14px] font-semibold text-text-primary">
                                    Riwayat dan Antrean Pengiriman (
                                    {data.jobs.length})
                                </h3>
                                <span className="text-[11.5px] text-text-muted tabular-nums">
                                    Jam aktif: {data.setting.active_hours_start}
                                    –{data.setting.active_hours_end} WIB
                                </span>
                            </div>

                            {data.jobs.length === 0 ? (
                                <div className="p-8 text-center text-xs text-text-muted">
                                    Belum ada antrean Auto-Chat. Masukkan
                                    minimal 1 @username kreator di atas untuk
                                    memulai.
                                </div>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[680px] text-left text-[13px]">
                                        <thead className="border-b border-border-subtle bg-surface-muted/50 text-[11.5px] font-medium text-text-muted">
                                            <tr>
                                                <th className="px-4 py-2.5">
                                                    Kreator
                                                </th>
                                                <th className="px-4 py-2.5">
                                                    Skenario
                                                </th>
                                                <th className="px-4 py-2.5">
                                                    Cuplikan Pesan
                                                </th>
                                                <th className="px-4 py-2.5">
                                                    Status
                                                </th>
                                                <th className="px-4 py-2.5 text-right">
                                                    Waktu / Aksi
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-border-subtle">
                                            {data.jobs.map((job) => {
                                                const meta = jobStatusMeta(
                                                    job.status,
                                                );
                                                return (
                                                    <tr
                                                        key={job.id}
                                                        className="hover:bg-surface-muted/30"
                                                    >
                                                        <td className="px-4 py-3 font-semibold text-text-primary">
                                                            {
                                                                job.creator_username
                                                            }
                                                            {job.card_type && (
                                                                <span className="mt-0.5 block text-[11px] font-normal text-text-muted">
                                                                    +{" "}
                                                                    {job.card_type ===
                                                                    "PRODUCT_CARD"
                                                                        ? "Kartu Produk"
                                                                        : "Target Collab"}
                                                                </span>
                                                            )}
                                                        </td>
                                                        <td className="px-4 py-3 text-xs text-text-secondary">
                                                            {scenarioLabel(
                                                                job.scenario,
                                                            )}
                                                        </td>
                                                        <td className="max-w-md px-4 py-3 text-xs text-text-secondary">
                                                            <p className="line-clamp-2">
                                                                {
                                                                    job.message_text
                                                                }
                                                            </p>
                                                            {job.error_message && (
                                                                <p className="mt-1 text-[11px] text-[#B42318]">
                                                                    {
                                                                        job.error_message
                                                                    }
                                                                </p>
                                                            )}
                                                        </td>
                                                        <td className="px-4 py-3">
                                                            <span
                                                                className={`inline-flex rounded-md border px-2 py-0.5 text-[11px] font-semibold ${meta.cls}`}
                                                            >
                                                                {meta.label}
                                                            </span>
                                                        </td>
                                                        <td className="px-4 py-3 text-right text-xs text-text-muted tabular-nums">
                                                            {job.status ===
                                                                "queued" &&
                                                            canManage ? (
                                                                <button
                                                                    type="button"
                                                                    disabled={
                                                                        cancellingJobId ===
                                                                        job.id
                                                                    }
                                                                    onClick={() =>
                                                                        void handleCancelJob(
                                                                            job.id,
                                                                        )
                                                                    }
                                                                    className="inline-flex h-7 items-center gap-1 rounded-md border border-border-subtle px-2 text-[11px] font-medium text-[#B42318] hover:bg-rose-50"
                                                                >
                                                                    <Trash2 className="h-3 w-3" />
                                                                    Batal
                                                                </button>
                                                            ) : (
                                                                <span>
                                                                    {formatDateTime(
                                                                        job.sent_at ??
                                                                            job.created_at,
                                                                    )}
                                                                </span>
                                                            )}
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>
                    </div>
                )}

                {/* ================= TAB 4: DRAF & ESKALASI AI ================= */}
                {activeTab === "inbox_ai" && (
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2 rounded-[10px] border border-border-subtle bg-surface px-4 py-3">
                            <div>
                                <h2 className="text-[14.5px] font-semibold text-text-primary">
                                    Draf Balasan AI dan Eskalasi ke Admin
                                </h2>
                                <p className="text-xs text-text-muted">
                                    Mode aktif saat ini:{" "}
                                    <strong className="text-text-primary">
                                        {data.setting.auto_reply_mode ===
                                        "full_auto"
                                            ? "Otomatis Penuh"
                                            : "Semi-Otomatis (Draf Dulu)"}
                                    </strong>
                                </p>
                            </div>
                            {canManage && (
                                <button
                                    type="button"
                                    disabled={scanningInbox}
                                    onClick={() => void handleScanInbox()}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-xs font-semibold text-white transition-colors hover:bg-navy-hover disabled:opacity-50"
                                >
                                    {scanningInbox ? (
                                        <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                    ) : (
                                        <RefreshCw className="h-3.5 w-3.5" />
                                    )}
                                    Pindai Balasan Kreator Sekarang
                                </button>
                            )}
                        </div>

                        {data.ai_states.length === 0 ? (
                            <div className="rounded-[10px] border border-border-subtle bg-surface p-8 text-center text-xs text-text-muted">
                                <CheckCircle2 className="mx-auto mb-2 h-7 w-7 text-emerald-600/70" />
                                <p className="font-medium text-text-primary">
                                    Belum ada draf AI atau chat yang perlu
                                    eskalasi
                                </p>
                                <p className="mt-1">
                                    Saat kreator membalas di Inbox TikTok, AI
                                    akan menyiapkan draf balasan atau menandai
                                    chat yang perlu penanganan admin di sini.
                                </p>
                            </div>
                        ) : (
                            <div className="space-y-3">
                                {data.ai_states.map((st) => {
                                    const badge = aiStatusMeta(st.ai_status);
                                    const editVal =
                                        draftEdits[st.id] ??
                                        st.draft_reply ??
                                        "";
                                    const isBusy = busyStateId === st.id;

                                    return (
                                        <div
                                            key={st.id}
                                            className="space-y-3 rounded-[10px] border border-border-subtle bg-surface p-4"
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle pb-2.5">
                                                <div className="flex items-center gap-2">
                                                    <span className="text-[13.5px] font-semibold text-text-primary">
                                                        {st.creator_username}
                                                    </span>
                                                    <span
                                                        className={`inline-flex rounded-md border px-2 py-0.5 text-[11px] font-semibold ${badge.cls}`}
                                                    >
                                                        {badge.label}
                                                    </span>
                                                </div>
                                                <div className="flex items-center gap-2 text-[11px] text-text-muted">
                                                    {st.last_creator_message_at && (
                                                        <span className="inline-flex items-center gap-1 tabular-nums">
                                                            <Clock className="h-3 w-3" />
                                                            {formatDateTime(
                                                                st.last_creator_message_at,
                                                            )}
                                                        </span>
                                                    )}
                                                    <Link
                                                        href="/affiliates?platform=inbox"
                                                        className="inline-flex items-center gap-1 font-medium text-navy hover:underline"
                                                    >
                                                        <MessageSquare className="h-3 w-3" />
                                                        Buka Inbox
                                                    </Link>
                                                </div>
                                            </div>

                                            {st.last_creator_message_text && (
                                                <div className="rounded-lg border border-border-subtle bg-surface-muted/45 px-3 py-2 text-xs">
                                                    <span className="font-semibold text-text-muted">
                                                        Pesan Kreator:{" "}
                                                    </span>
                                                    <span className="text-text-primary">
                                                        "
                                                        {
                                                            st.last_creator_message_text
                                                        }
                                                        "
                                                    </span>
                                                </div>
                                            )}

                                            {st.escalation_reason && (
                                                <div className="flex items-start gap-2 rounded-lg border border-amber-200 bg-[#FFFBEB] px-3 py-2 text-xs text-[#B42318]">
                                                    <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                                    <span>
                                                        {st.escalation_reason}
                                                    </span>
                                                </div>
                                            )}

                                            {st.ai_status === "paused_human" &&
                                                st.paused_until && (
                                                    <div className="flex items-center justify-between gap-2 rounded-lg border border-border-subtle bg-surface-muted/40 px-3 py-2 text-xs text-text-secondary">
                                                        <span className="inline-flex items-center gap-1.5">
                                                            <PauseCircle className="h-3.5 w-3.5 text-navy" />
                                                            AI dijeda sampai{" "}
                                                            {formatDateTime(
                                                                st.paused_until,
                                                            )}{" "}
                                                            karena admin
                                                            membalas manual.
                                                        </span>
                                                        {canManage && (
                                                            <button
                                                                type="button"
                                                                disabled={
                                                                    isBusy
                                                                }
                                                                onClick={() =>
                                                                    void handleDismissState(
                                                                        st.id,
                                                                        "resume",
                                                                    )
                                                                }
                                                                className="font-semibold text-navy hover:underline"
                                                            >
                                                                Aktifkan AI Lagi
                                                            </button>
                                                        )}
                                                    </div>
                                                )}

                                            {(st.ai_status === "draft_ready" ||
                                                st.ai_status ===
                                                    "needs_admin") &&
                                                canManage && (
                                                    <div className="space-y-2">
                                                        <label className="block text-[11.5px] font-medium text-text-secondary">
                                                            Saran Balasan AI
                                                            (bisa diedit sebelum
                                                            dikirim):
                                                        </label>
                                                        <textarea
                                                            rows={3}
                                                            value={editVal}
                                                            onChange={(e) =>
                                                                setDraftEdits(
                                                                    (prev) => ({
                                                                        ...prev,
                                                                        [st.id]:
                                                                            e
                                                                                .target
                                                                                .value,
                                                                    }),
                                                                )
                                                            }
                                                            className="w-full rounded-lg border border-border-subtle p-2.5 text-[13px] outline-none focus:border-navy"
                                                        />
                                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                                            <button
                                                                type="button"
                                                                disabled={
                                                                    isBusy
                                                                }
                                                                onClick={() =>
                                                                    void handleDismissState(
                                                                        st.id,
                                                                        "resolve",
                                                                    )
                                                                }
                                                                className="inline-flex h-8 items-center gap-1 rounded-lg border border-border-subtle px-3 text-xs font-medium text-text-secondary hover:bg-surface-muted"
                                                            >
                                                                Tandai Selesai
                                                            </button>
                                                            <button
                                                                type="button"
                                                                disabled={
                                                                    isBusy ||
                                                                    !editVal.trim()
                                                                }
                                                                onClick={() =>
                                                                    void handleApproveDraft(
                                                                        st,
                                                                        Boolean(
                                                                            st.draft_card_type,
                                                                        ),
                                                                    )
                                                                }
                                                                className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-xs font-semibold text-white transition-colors hover:bg-navy-hover disabled:opacity-50"
                                                            >
                                                                {isBusy ? (
                                                                    <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                                                ) : (
                                                                    <Send className="h-3.5 w-3.5" />
                                                                )}
                                                                Setujui dan
                                                                Kirim
                                                            </button>
                                                        </div>
                                                    </div>
                                                )}
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}
