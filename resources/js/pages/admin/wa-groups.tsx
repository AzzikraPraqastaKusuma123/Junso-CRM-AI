import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    BellRing,
    CheckCircle2,
    ExternalLink,
    MessagesSquare,
    Power,
    Send,
    ShieldCheck,
    Sparkles,
    UserCog,
    Users,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { PageHeader, SectionCard, Tabs, btn } from "@/components/ui";
import { WaGroupSetupCard, type WaSetup } from "@/components/wa-group-setup-card";
import {
    WaGroupAnnouncementsCard,
    WaGroupCommandsCard,
    WaGroupSummaryCard,
} from "@/components/wa-group-community";
import type { WaAnnouncement, WaSummary } from "@/components/wa-group-community";
import { formatDateTime } from "@/lib/format";
import type { SharedProps } from "@/types";

type WaSession = {
    id: number;
    provider: string;
    group_name: string;
    group_jid: string;
    mode: "bot" | "admin" | "off";
    is_allowed: boolean;
    unread_for_admin: number;
    last_message_preview: string | null;
    last_message_at: string | null;
    assigned_user: string | null;
};

type WaMessage = {
    id: number;
    sender_type: "member" | "bot" | "admin" | "system";
    sender_name: string | null;
    sender_phone: string | null;
    body: string;
    delivered: boolean;
    skipped: string | null;
    link?: boolean;
    media_type?: string | null;
    hidden_number?: boolean;
    queued?: boolean;
    needs_admin?: "open" | "handled" | null;
    needs_admin_reason?: string | null;
    member?: {
        name: string;
        member_no: string | null;
        membership: string | null;
        segment: string | null;
    } | null;
    created_at: string | null;
};

type WaNeedsAdmin = {
    id: number;
    session_id: number;
    group: string;
    sender: string;
    body: string;
    reason: string | null;
    since: string | null;
    reminded: number;
};

type WaGroupsPageProps = SharedProps & {
    sessions: WaSession[];
    selectedSession: WaSession | null;
    messages: WaMessage[];
    needsAdmin: WaNeedsAdmin[];
    access: { can_manage: boolean; is_cs: boolean };
    config: {
        enabled: boolean;
        provider: string;
        reply_mode: string;
        base_url: string;
        trigger_word: string;
        gateway_ready: boolean;
        token_set: boolean;
        webhook_set: boolean;
        webhook_weak?: boolean;
        webhook_url: string;
        can_configure: boolean;
        cooldown_seconds: number;
        hourly_limit: number;
        listen_only: boolean;
        daily_limit: number;
        sent_today: number;
        admin_idle_minutes: number;
        cs_user_ids: number[];
        cs_options: Array<{ id: number; name: string }>;
    };
    /** Langkah sambung di hosting dengan status otomatis. */
    setup?: WaSetup | null;
    summary?: WaSummary;
    announcements?: WaAnnouncement[] | null;
    approvedGroups?: Array<{ id: number; name: string }>;
    commands: Record<string, string>;
};

const MODE_LABEL: Record<WaSession["mode"], string> = {
    bot: "Bot menjawab",
    admin: "Admin menangani",
    off: "Dimatikan",
};

const SKIP_LABEL: Record<string, string> = {
    group_not_approved: "Tidak dijawab bot: grup belum disetujui.",
    bot_off: "Tidak dijawab bot: bot sedang mati.",
    admin_mode: "Tidak dijawab bot: grup sedang ditangani Admin.",
    group_cooldown: "Tidak dijawab bot: jeda antar balasan di grup ini.",
    sender_cooldown: "Tidak dijawab bot: anggota ini baru saja dijawab.",
    hourly_limit: "Tidak dijawab bot: batas balasan per jam tercapai.",
    link_flagged: "Ditandai: pesan berisi tautan, cek apakah spam.",
    queued: "Diantre: bot menjawab setelah jeda balasan selesai.",
    listen_only: "Tidak dijawab bot: mode uji, bot hanya merekam.",
    media_repeat: "Tidak dijawab bot: lampiran dari anggota ini sudah dibalas.",
};

const NEEDS_ADMIN_REASON: Record<string, string> = {
    bot_asked: "Bot tidak bisa menjawab",
    media: "Foto atau voice note",
    queue_expired: "Antrean terlalu lama",
    hourly_limit: "Batas balasan per jam",
    daily_limit: "Batas kirim harian",
};

const SENDER_STYLE: Record<WaMessage["sender_type"], string> = {
    member: "bg-surface-muted text-text-primary",
    bot: "bg-navy/[0.06] text-text-primary",
    admin: "bg-teal-50 text-teal-950",
    system: "bg-amber-50 text-amber-900",
};

export default function WaGroupsPage() {
    const { sessions, selectedSession, messages, needsAdmin, access, config, setup, summary, announcements, approvedGroups, commands } =
        usePage<WaGroupsPageProps>().props;

    // Segarkan daftar dan percakapan berkala tanpa pindah halaman.
    useEffect(() => {
        const id = window.setInterval(() => {
            if (document.visibilityState !== "visible") return;
            router.reload({ only: ["sessions", "selectedSession", "messages", "needsAdmin"] });
        }, 12_000);
        return () => window.clearInterval(id);
    }, []);

    const openSession = (sid: number) =>
        router.get(
            "/admin/wa-groups",
            { session: sid },
            { preserveState: true, preserveScroll: true },
        );

    const [activeTab, setActiveTab] = useState<"inbox" | "setup">(() =>
        sessions.length === 0 && config.can_configure ? "setup" : "inbox",
    );

    const setMode = (sid: number, mode: WaSession["mode"]) =>
        router.patch(
            `/admin/wa-groups/${sid}`,
            { mode },
            { preserveScroll: true, preserveState: true },
        );

    const toggleAllowed = (s: WaSession) =>
        router.patch(
            `/admin/wa-groups/${s.id}`,
            { is_allowed: !s.is_allowed },
            { preserveScroll: true, preserveState: true },
        );

    return (
        <>
            <Head title="Bot Grup WhatsApp" />

            <div className="space-y-4 sm:space-y-6">
                <PageHeader
                    title="Bot Grup WhatsApp"
                    description="Pantau konsultasi anggota di grup, atur bot per grup, dan balas langsung."
                />

                <Tabs
                    label="Bagian Bot Grup WA"
                    value={activeTab}
                    onChange={setActiveTab}
                    tabs={[
                        {
                            key: "inbox",
                            label: "Percakapan Grup",
                            count: needsAdmin.length > 0 ? needsAdmin.length : undefined,
                        },
                        {
                            key: "setup",
                            label: "Pengaturan dan Pengumuman Bot",
                        },
                    ]}
                />

                {activeTab === "setup" && (
                    <div className="space-y-4 sm:space-y-6">
                        {setup && (
                            <WaGroupSetupCard setup={setup} groups={approvedGroups ?? []} canConfigure={config.can_configure} />
                        )}

                        {config.can_configure ? (
                            <ConfigCard config={config} />
                        ) : (
                            <ConfigInfo config={config} />
                        )}

                        {summary && <WaGroupSummaryCard summary={summary} />}

                        {access.can_manage && (
                            <div className="grid grid-cols-1 items-start gap-4 sm:gap-5 lg:grid-cols-2 lg:gap-6">
                                <WaGroupAnnouncementsCard announcements={announcements ?? []} groups={approvedGroups ?? []} />
                                <WaGroupCommandsCard commands={commands} />
                            </div>
                        )}
                    </div>
                )}

                {activeTab === "inbox" && (
                    <div className="space-y-4 sm:space-y-6">
                        <NeedsAdminCard items={needsAdmin} onOpen={openSession} />

                        <div className="grid grid-cols-1 items-start gap-4 sm:gap-5 lg:grid-cols-[320px_1fr] lg:gap-6">
                            <SectionCard title="Grup" className="lg:max-h-[70dvh] lg:overflow-y-auto">
                        {sessions.length === 0 ? (
                            <EmptyGroups />
                        ) : (
                            <ul className="space-y-1">
                                {sessions.map((s) => {
                                    const active =
                                        selectedSession?.id === s.id;
                                    return (
                                        <li key={s.id}>
                                            <button
                                                type="button"
                                                onClick={() => openSession(s.id)}
                                                className={`w-full rounded-xl border px-3 py-2.5 text-left transition-colors ${
                                                    active
                                                        ? "border-navy/40 bg-navy/[0.04]"
                                                        : "border-border-subtle hover:bg-surface-muted/60"
                                                }`}
                                            >
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <span className="flex items-center gap-1.5 truncate text-[13px] font-semibold text-text-primary">
                                                        <Users className="h-3.5 w-3.5 shrink-0 text-text-muted" />
                                                        {s.group_name}
                                                    </span>
                                                    {s.unread_for_admin > 0 && (
                                                        <span className="shrink-0 rounded-full bg-accent px-1.5 text-[11px] font-semibold text-white tabular-nums">
                                                            {s.unread_for_admin}
                                                        </span>
                                                    )}
                                                </div>
                                                <p className="mt-0.5 truncate text-[12px] text-text-muted">
                                                    {s.last_message_preview ??
                                                        "Belum ada pesan."}
                                                </p>
                                                {s.is_allowed ? (
                                                    <span className="mt-1 inline-block rounded-md bg-surface-muted px-1.5 py-0.5 text-[10px] font-medium text-text-muted">
                                                        {MODE_LABEL[s.mode]}
                                                    </span>
                                                ) : (
                                                    <span className="mt-1 inline-block rounded-md bg-amber-50 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800">
                                                        Menunggu persetujuan
                                                    </span>
                                                )}
                                            </button>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </SectionCard>

                    {selectedSession ? (
                        <Conversation
                            session={selectedSession}
                            messages={messages}
                            onSetMode={setMode}
                            onToggleAllowed={toggleAllowed}
                            canManage={access.can_manage}
                            idleMinutes={config.admin_idle_minutes}
                        />
                    ) : (
                        <SectionCard title="Percakapan">
                            <p className="py-10 text-center text-sm text-text-muted">
                                Pilih grup di kiri untuk melihat percakapannya.
                            </p>
                        </SectionCard>
                    )}
                        </div>
                    </div>
                )}
            </div>
        </>
    );
}

function ConfigCard({ config }: { config: WaGroupsPageProps["config"] }) {
    const form = useForm({
        wa_group_enabled: config.enabled,
        wa_group_provider: config.provider,
        wa_group_reply_mode: config.reply_mode,
        wa_group_base_url: config.base_url,
        wa_group_trigger_word: config.trigger_word,
        wa_group_token: "",
        wa_group_webhook_secret: "",
        clear_token: false,
        clear_webhook_secret: false,
        wa_group_listen_only: config.listen_only,
        wa_group_daily_limit: config.daily_limit,
        wa_group_cs_user_ids: config.cs_user_ids,
    });

    const toggleCs = (id: number, on: boolean) =>
        form.setData(
            "wa_group_cs_user_ids",
            on
                ? [...form.data.wa_group_cs_user_ids, id]
                : form.data.wa_group_cs_user_ids.filter((x) => x !== id),
        );

    const save = (e: React.FormEvent) => {
        e.preventDefault();
        form.post("/admin/wa-groups/config", {
            preserveScroll: true,
            onSuccess: () =>
                form.setData((d) => ({
                    ...d,
                    wa_group_token: "",
                    wa_group_webhook_secret: "",
                    clear_token: false,
                    clear_webhook_secret: false,
                })),
        });
    };

    const label = "mb-1 block text-xs font-medium text-text-muted";
    const field =
        "w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[13px] focus:border-navy focus:outline-none";

    return (
        <SectionCard
            title="Pengaturan bot grup"
            subtitle="Gerbang tidak resmi. Pakai nomor WhatsApp khusus karena ada risiko blokir."
        >
            <form onSubmit={save} className="space-y-3.5">
                <label className="flex items-center gap-2.5 rounded-lg border border-border-subtle bg-surface-muted/40 px-3 py-2.5">
                    <input
                        type="checkbox"
                        checked={form.data.wa_group_enabled}
                        onChange={(e) =>
                            form.setData("wa_group_enabled", e.target.checked)
                        }
                        className="h-4 w-4 rounded border-border-subtle text-navy"
                    />
                    <span className="text-[13px] font-semibold text-text-primary">
                        Nyalakan bot grup WhatsApp
                    </span>
                </label>

                <label className="flex items-start gap-2.5 rounded-lg border border-border-subtle bg-surface-muted/40 px-3 py-2.5">
                    <input
                        type="checkbox"
                        checked={form.data.wa_group_listen_only}
                        onChange={(e) =>
                            form.setData("wa_group_listen_only", e.target.checked)
                        }
                        className="mt-0.5 h-4 w-4 rounded border-border-subtle text-navy"
                    />
                    <span>
                        <span className="block text-[13px] font-semibold text-text-primary">
                            Mode uji: rekam saja, jangan membalas
                        </span>
                        <span className="block text-[11px] text-text-muted">
                            Nyalakan saat pertama tersambung. Bot merekam pesan grup tanpa membalas, supaya format pesan dari gerbang bisa dicek dulu di catatan pesan terakhir.
                        </span>
                    </span>
                </label>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <span className={label}>Gerbang</span>
                        <select
                            value={form.data.wa_group_provider}
                            onChange={(e) =>
                                form.setData("wa_group_provider", e.target.value)
                            }
                            className={field}
                        >
                            <option value="fonnte">Fonnte</option>
                            <option value="wablas">Wablas</option>
                        </select>
                    </div>
                    <div>
                        <span className={label}>Kapan bot menjawab</span>
                        <select
                            value={form.data.wa_group_reply_mode}
                            onChange={(e) =>
                                form.setData(
                                    "wa_group_reply_mode",
                                    e.target.value,
                                )
                            }
                            className={field}
                        >
                            <option value="mention_or_question">
                                Saat ditandai atau bertanya
                            </option>
                            <option value="all">Setiap pesan</option>
                        </select>
                    </div>
                    <div>
                        <span className={label}>
                            Kata pemicu opsional, mis. nama bot
                        </span>
                        <input
                            type="text"
                            value={form.data.wa_group_trigger_word}
                            onChange={(e) =>
                                form.setData(
                                    "wa_group_trigger_word",
                                    e.target.value,
                                )
                            }
                            placeholder="kosongkan bila tidak perlu"
                            className={field}
                        />
                    </div>
                    <div>
                        <span className={label}>
                            Batas kirim harian, terkirim hari ini {config.sent_today}
                        </span>
                        <input
                            type="number"
                            min={20}
                            max={2000}
                            value={form.data.wa_group_daily_limit}
                            onChange={(e) =>
                                form.setData(
                                    "wa_group_daily_limit",
                                    Number(e.target.value),
                                )
                            }
                            className={field}
                        />
                    </div>
                    {form.data.wa_group_provider === "wablas" && (
                        <div>
                            <span className={label}>Domain server Wablas</span>
                            <input
                                type="url"
                                value={form.data.wa_group_base_url}
                                onChange={(e) =>
                                    form.setData(
                                        "wa_group_base_url",
                                        e.target.value,
                                    )
                                }
                                placeholder="https://solo.wablas.com"
                                className={field}
                            />
                        </div>
                    )}
                </div>

                <div>
                    <span className={label}>
                        Karyawan CS grup: boleh melihat percakapan, membalas, dan menandai selesai
                    </span>
                    {config.cs_options.length === 0 ? (
                        <p className="text-[12px] text-text-muted">
                            Belum ada akun Karyawan aktif.
                        </p>
                    ) : (
                        <div className="flex flex-wrap gap-1.5">
                            {config.cs_options.map((u) => {
                                const on = form.data.wa_group_cs_user_ids.includes(u.id);
                                return (
                                    <label
                                        key={u.id}
                                        className={`inline-flex cursor-pointer items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-[12px] ${on ? "border-navy/40 bg-navy/[0.05] font-semibold text-navy" : "border-border-subtle text-text-muted"}`}
                                    >
                                        <input
                                            type="checkbox"
                                            checked={on}
                                            onChange={(e) => toggleCs(u.id, e.target.checked)}
                                            className="h-3.5 w-3.5 rounded border-border-subtle text-navy"
                                        />
                                        {u.name}
                                    </label>
                                );
                            })}
                        </div>
                    )}
                </div>

                <SecretInput
                    label="Token gerbang"
                    isSet={config.token_set}
                    value={form.data.wa_group_token}
                    onChange={(v) => form.setData("wa_group_token", v)}
                    cleared={form.data.clear_token}
                    onClear={(c) => form.setData("clear_token", c)}
                    fieldClass={field}
                    labelClass={label}
                />
                <SecretInput
                    label="Secret webhook, untuk mengamankan pesan masuk"
                    isSet={config.webhook_set}
                    value={form.data.wa_group_webhook_secret}
                    onChange={(v) => form.setData("wa_group_webhook_secret", v)}
                    cleared={form.data.clear_webhook_secret}
                    onClear={(c) => form.setData("clear_webhook_secret", c)}
                    fieldClass={field}
                    labelClass={label}
                />

                <button
                    type="button"
                    onClick={() => form.setData("wa_group_webhook_secret", randomSecret())}
                    className={btn.secondary}
                >
                    Buat kunci acak
                </button>

                {config.webhook_weak && (
                    <p className="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        Kunci pengaman yang tersimpan kurang dari 24 huruf
                        sehingga mudah ditebak. Tekan Buat kunci acak, simpan,
                        lalu ganti alamat webhook di Fonnte atau Wablas dengan
                        alamat baru di bawah.
                    </p>
                )}

                <WebhookUrlBox
                    template={config.webhook_url}
                    secret={form.data.wa_group_webhook_secret}
                    saved={config.webhook_set}
                />

                {Object.values(form.errors)[0] && (
                    <p className="text-xs text-rose-700">
                        {Object.values(form.errors)[0]}
                    </p>
                )}
                <p className="text-[11px] text-text-muted">
                    Grup baru menunggu persetujuan dulu. Bot memberi jeda {config.cooldown_seconds} detik antar balasan di satu grup dan paling banyak {config.hourly_limit} balasan per jam. Pertanyaan yang kena jeda diantre lalu dijawab, dan pengumuman ke banyak grup dikirim dengan jeda acak supaya nomor bot lebih aman dari blokir.
                </p>

                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Link
                        href="/channels"
                        className="inline-flex items-center gap-1 text-[12px] text-text-muted hover:text-navy"
                    >
                        <ExternalLink className="h-3.5 w-3.5" />
                        Nomor bot tersambung di gerbang masing-masing
                    </Link>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className={btn.primary}
                    >
                        Simpan pengaturan
                    </button>
                </div>
            </form>
        </SectionCard>
    );
}

/** Kunci pengaman acak dibuat di browser ini, tidak pernah dikirim ke mana pun selain disimpan ke CRM. */
function randomSecret(): string {
    const bytes = new Uint8Array(24);
    window.crypto.getRandomValues(bytes);
    return Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
}

function WebhookUrlBox({ template, secret, saved }: { template: string; secret: string; saved: boolean }) {
    const [copied, setCopied] = useState(false);
    const typed = secret.trim();
    const url = typed !== "" ? template.replace("ISI_KUNCI_PENGAMAN", encodeURIComponent(typed)) : template;
    const copy = () => {
        void navigator.clipboard?.writeText(url).then(() => {
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        });
    };

    return (
        <div className="rounded-lg border border-border-subtle bg-surface-muted/50 p-2.5">
            <p className="text-[11px] font-medium text-text-muted">
                {typed !== ""
                    ? "Alamat webhook lengkap. Simpan pengaturan dulu, lalu salin dan tempel di dasbor gerbang:"
                    : saved
                      ? "Alamat webhook untuk dasbor gerbang. Kunci pengaman tersimpan tidak ditampilkan ulang: ganti ISI_KUNCI_PENGAMAN dengan kunci Anda, atau buat kunci acak baru."
                      : "Tekan Buat kunci acak untuk membuat kunci pengaman dan alamat webhook lengkap."}
            </p>
            <code className="mt-0.5 block text-[12px] break-all text-text-primary">{url}</code>
            {typed !== "" && (
                <button type="button" onClick={copy} className={`${btn.ghost} mt-1.5`}>
                    {copied ? "Tersalin" : "Salin alamat"}
                </button>
            )}
        </div>
    );
}

function ConfigInfo({ config }: { config: WaGroupsPageProps["config"] }) {
    return (
        <SectionCard
            title="Status bot grup"
            subtitle="Token dan kunci gerbang diatur oleh Administrator."
        >
            <div className="flex flex-wrap gap-2 text-[12px]">
                <span
                    className={`rounded-md px-2 py-1 font-semibold ${config.enabled ? "bg-emerald-50 text-emerald-800" : "bg-surface-muted text-text-muted"}`}
                >
                    {config.enabled ? (config.listen_only ? "Bot menyala, mode uji" : "Bot menyala") : "Bot mati"}
                </span>
                <span
                    className={`rounded-md px-2 py-1 font-semibold ${config.gateway_ready && config.webhook_set ? "bg-emerald-50 text-emerald-800" : "bg-amber-50 text-amber-800"}`}
                >
                    {config.gateway_ready && config.webhook_set
                        ? "Gerbang siap"
                        : "Gerbang belum lengkap"}
                </span>
            </div>
        </SectionCard>
    );
}

function SecretInput({
    label,
    isSet,
    value,
    onChange,
    cleared,
    onClear,
    fieldClass,
    labelClass,
}: {
    label: string;
    isSet: boolean;
    value: string;
    onChange: (v: string) => void;
    cleared: boolean;
    onClear: (c: boolean) => void;
    fieldClass: string;
    labelClass: string;
}) {
    return (
        <div>
            <span className={labelClass}>{label}</span>
            <input
                type="password"
                value={value}
                onChange={(e) => onChange(e.target.value)}
                disabled={cleared}
                placeholder={
                    isSet
                        ? "Tersimpan. Isi hanya bila ingin mengganti."
                        : "Belum diatur."
                }
                className={`${fieldClass} disabled:opacity-50`}
            />
            {isSet && (
                <label className="mt-1 inline-flex items-center gap-1.5 text-[11px] text-text-muted">
                    <input
                        type="checkbox"
                        checked={cleared}
                        onChange={(e) => onClear(e.target.checked)}
                        className="h-3.5 w-3.5 rounded border-border-subtle"
                    />
                    Hapus nilai tersimpan
                </label>
            )}
        </div>
    );
}

function Conversation({
    session,
    messages,
    onSetMode,
    onToggleAllowed,
    canManage,
    idleMinutes,
}: {
    session: WaSession;
    messages: WaMessage[];
    onSetMode: (sid: number, mode: WaSession["mode"]) => void;
    onToggleAllowed: (s: WaSession) => void;
    canManage: boolean;
    idleMinutes: number;
}) {
    const form = useForm({ body: "" });
    const listRef = useRef<HTMLDivElement | null>(null);
    const prevSessionIdRef = useRef<number | null>(null);
    const replyErr = Object.values(form.errors).filter(Boolean)[0];

    useEffect(() => {
        const el = listRef.current;
        if (!el) return;
        const switched = prevSessionIdRef.current !== session.id;
        prevSessionIdRef.current = session.id;
        const nearBottom =
            el.scrollHeight - el.scrollTop - el.clientHeight < 120;
        if (switched || nearBottom) {
            el.scrollTop = el.scrollHeight;
        }
    }, [session.id, messages.length]);

    const send = (e: React.FormEvent) => {
        e.preventDefault();
        if (form.data.body.trim() === "") return;
        form.post(`/admin/wa-groups/${session.id}/reply`, {
            preserveScroll: true,
            onSuccess: () => form.reset("body"),
        });
    };

    const modeBtn = (mode: WaSession["mode"], label: string, Icon: typeof Sparkles) => (
        <button
            type="button"
            onClick={() => onSetMode(session.id, mode)}
            className={`inline-flex h-8 items-center gap-1.5 rounded-lg px-2.5 text-[12px] font-medium transition-colors ${
                session.mode === mode
                    ? "bg-navy text-white"
                    : "border border-border-subtle text-text-muted hover:bg-surface-muted"
            }`}
        >
            <Icon className="h-3.5 w-3.5" />
            {label}
        </button>
    );

    return (
        <SectionCard
            title={session.group_name}
            subtitle={session.group_jid}
            action={
                <button
                    type="button"
                    disabled={!canManage}
                    onClick={() => onToggleAllowed(session)}
                    className={`inline-flex h-8 items-center gap-1.5 rounded-lg px-2.5 text-[12px] font-medium ${
                        session.is_allowed
                            ? "bg-emerald-50 text-emerald-800"
                            : "bg-rose-50 text-rose-700"
                    }`}
                >
                    <Power className="h-3.5 w-3.5" />
                    {session.is_allowed ? "Diizinkan" : "Belum disetujui"}
                </button>
            }
        >
            {!session.is_allowed && canManage && (
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-[13px] text-amber-900">
                    <span>
                        Grup ini belum disetujui. Bot tidak akan menjawab di sini sampai Anda menyetujuinya.
                    </span>
                    <button
                        type="button"
                        onClick={() => onToggleAllowed(session)}
                        className={btn.primary}
                    >
                        <ShieldCheck className="h-4 w-4" />
                        Setujui grup ini
                    </button>
                </div>
            )}

            {canManage ? (
                <div className="mb-3 flex flex-wrap gap-1.5">
                    {modeBtn("bot", "Asisten", Sparkles)}
                    {modeBtn("admin", "Admin", UserCog)}
                    {modeBtn("off", "Mati", Power)}
                </div>
            ) : (
                <p className="mb-3 text-[12px] text-text-muted">
                    Mode grup: {MODE_LABEL[session.mode]}
                </p>
            )}

            <div
                ref={listRef}
                className="max-h-[48vh] space-y-2 overflow-y-auto rounded-lg border border-border-subtle bg-surface-muted/30 p-2.5"
            >
                {messages.length === 0 ? (
                    <p className="py-8 text-center text-xs text-text-muted">
                        Belum ada pesan di grup ini.
                    </p>
                ) : (
                    messages.map((m) => (
                        <div
                            key={m.id}
                            className={`rounded-xl px-3 py-2 text-[13px] ${SENDER_STYLE[m.sender_type]}`}
                        >
                            <div className="mb-0.5 flex flex-wrap items-center justify-between gap-x-2 gap-y-0.5 text-[11px] text-text-muted">
                                <span className="font-semibold">
                                    {m.sender_type === "bot"
                                        ? "Bot JUNSO"
                                        : m.sender_type === "admin"
                                          ? m.sender_name ?? "Admin"
                                          : m.sender_name ?? "Anggota"}
                                    {m.hidden_number && !m.member && (
                                        <span
                                            className="ml-1.5 rounded-full bg-surface-muted px-1.5 py-px text-[10px] font-medium text-text-muted"
                                            title="WhatsApp menyembunyikan nomor anggota di grup ini, jadi penanda member dan #cekpesanan di grup tidak bisa dipakai."
                                        >
                                            Nomor tersembunyi
                                        </span>
                                    )}
                                    {m.needs_admin === "open" && (
                                        <span className="ml-1.5 rounded-full bg-amber-50 px-1.5 py-px text-[10px] font-semibold text-amber-800">
                                            Butuh Admin
                                        </span>
                                    )}
                                    {m.member && (
                                        <span
                                            className="ml-1.5 rounded-full bg-emerald-50 px-1.5 py-px text-[10px] font-medium text-emerald-700"
                                            title={`Pelanggan CRM: ${m.member.name}${m.member.segment ? `, segmen ${m.member.segment}` : ""}`}
                                        >
                                            {m.member.member_no
                                                ? `Member ${m.member.member_no}`
                                                : "Pelanggan"}
                                        </span>
                                    )}
                                </span>
                                <span>{formatDateTime(m.created_at)}</span>
                            </div>
                            <p className="break-words [overflow-wrap:anywhere] whitespace-pre-line">{m.body}</p>
                            {m.skipped && SKIP_LABEL[m.skipped] && (
                                <p
                                    className={`mt-1 text-[10px] font-medium ${m.link ? "text-rose-600" : "text-text-muted"}`}
                                >
                                    {SKIP_LABEL[m.skipped]}
                                </p>
                            )}
                            {!m.delivered &&
                                (m.sender_type === "bot" ||
                                    m.sender_type === "admin") && (
                                    <p className="mt-1 text-[10px] font-medium text-rose-600">
                                        Gagal terkirim ke grup.
                                    </p>
                                )}
                        </div>
                    ))
                )}
            </div>

            {replyErr && (
                <p
                    role="alert"
                    className="mt-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-medium text-rose-800"
                >
                    {replyErr}
                </p>
            )}
            <form onSubmit={send} className="mt-3 flex items-end gap-2">
                <textarea
                    value={form.data.body}
                    onChange={(e) => form.setData("body", e.target.value)}
                    rows={2}
                    maxLength={2000}
                    placeholder="Tulis balasan Admin ke grup..."
                    className="min-h-[2.5rem] min-w-0 flex-1 resize-none rounded-lg border border-border-subtle bg-surface px-3 py-2 text-base focus:border-navy focus:outline-none sm:text-[13px]"
                />
                <button
                    type="submit"
                    disabled={form.processing || form.data.body.trim() === ""}
                    className={btn.primary}
                >
                    <Send className="h-4 w-4" />
                    Kirim
                </button>
            </form>
            <p className="mt-1.5 flex items-center gap-1 text-[11px] text-text-muted">
                <ShieldCheck className="h-3.5 w-3.5" />
                Membalas manual mengalihkan grup ke mode Admin. Bila Admin tidak membalas lagi selama {idleMinutes} menit, grup kembali ke mode bot.
            </p>
        </SectionCard>
    );
}

function NeedsAdminCard({
    items,
    onOpen,
}: {
    items: WaNeedsAdmin[];
    onOpen: (sid: number) => void;
}) {
    const [busy, setBusy] = useState<number | null>(null);

    const done = (id: number) => {
        setBusy(id);
        router.post(
            `/admin/wa-groups/messages/${id}/handled`,
            {},
            { preserveScroll: true, preserveState: true, onFinish: () => setBusy(null) },
        );
    };

    return (
        <SectionCard
            title={`Butuh Admin (${items.length})`}
            subtitle="Pertanyaan yang belum terjawab bot; otomatis selesai saat tim membalas di grup."
        >
            {items.length === 0 ? (
                <p className="flex items-center gap-1.5 py-2 text-[13px] text-text-muted">
                    <CheckCircle2 className="h-4 w-4 text-emerald-600" />
                    Semua pertanyaan sudah ditangani.
                </p>
            ) : (
                <ul className="divide-y divide-border-subtle">
                    {items.map((n) => (
                        <li key={n.id} className="flex flex-col gap-2 py-2.5 sm:flex-row sm:items-start sm:justify-between">
                            <div className="min-w-0">
                                <p className="flex flex-wrap items-center gap-1.5 text-[11px] text-text-muted">
                                    <span className="font-semibold text-text-primary">{n.group}</span>
                                    <span>{n.sender}</span>
                                    <span>{formatDateTime(n.since)}</span>
                                    {n.reason && (
                                        <span className="rounded-md bg-amber-50 px-1.5 py-px font-medium text-amber-800">
                                            {NEEDS_ADMIN_REASON[n.reason] ?? n.reason}
                                        </span>
                                    )}
                                    {n.reminded > 0 && (
                                        <span className="inline-flex items-center gap-0.5 rounded-md bg-rose-50 px-1.5 py-px font-medium text-rose-700">
                                            <BellRing className="h-3 w-3" />
                                            Diingatkan {n.reminded} kali
                                        </span>
                                    )}
                                </p>
                                <p className="mt-0.5 break-words [overflow-wrap:anywhere] text-[13px] text-text-primary">{n.body}</p>
                            </div>
                            <div className="flex w-full shrink-0 flex-wrap gap-1.5 sm:w-auto">
                                <button type="button" onClick={() => onOpen(n.session_id)} className={`${btn.secondary} flex-1 sm:flex-none`}>
                                    Buka grup
                                </button>
                                <button
                                    type="button"
                                    disabled={busy === n.id}
                                    onClick={() => done(n.id)}
                                    className={`${btn.primary} flex-1 sm:flex-none`}
                                >
                                    <CheckCircle2 className="h-4 w-4" />
                                    Tandai selesai
                                </button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </SectionCard>
    );
}

function EmptyGroups() {
    return (
        <div className="py-8 text-center">
            <MessagesSquare className="mx-auto h-8 w-8 text-text-muted/50" />
            <p className="mt-2 text-sm font-medium text-text-primary">
                Belum ada grup
            </p>
            <p className="mt-0.5 text-xs text-text-muted">
                Grup muncul di sini setelah ada pesan pertama masuk lewat webhook.
            </p>
        </div>
    );
}
