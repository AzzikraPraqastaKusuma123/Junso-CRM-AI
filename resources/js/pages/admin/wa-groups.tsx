import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    Bot,
    ExternalLink,
    MessagesSquare,
    Power,
    Send,
    ShieldCheck,
    UserCog,
    Users,
} from "lucide-react";
import { useEffect, useRef } from "react";
import { PageHeader, SectionCard, btn } from "@/components/ui";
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
    created_at: string | null;
};

type WaGroupsPageProps = SharedProps & {
    sessions: WaSession[];
    selectedSession: WaSession | null;
    messages: WaMessage[];
    config: {
        enabled: boolean;
        provider: string;
        reply_mode: string;
        base_url: string;
        trigger_word: string;
        gateway_ready: boolean;
        token_set: boolean;
        webhook_set: boolean;
        webhook_url: string;
    };
};

const MODE_LABEL: Record<WaSession["mode"], string> = {
    bot: "Bot menjawab",
    admin: "Admin menangani",
    off: "Dimatikan",
};

const SENDER_STYLE: Record<WaMessage["sender_type"], string> = {
    member: "bg-surface-muted text-text-primary",
    bot: "bg-navy/[0.06] text-text-primary",
    admin: "bg-teal-50 text-teal-950",
    system: "bg-amber-50 text-amber-900",
};

export default function WaGroupsPage() {
    const { sessions, selectedSession, messages, config } =
        usePage<WaGroupsPageProps>().props;

    // Segarkan daftar dan percakapan berkala tanpa pindah halaman.
    useEffect(() => {
        const id = window.setInterval(() => {
            if (document.visibilityState !== "visible") return;
            router.reload({ only: ["sessions", "selectedSession", "messages"] });
        }, 12_000);
        return () => window.clearInterval(id);
    }, []);

    const openSession = (sid: number) =>
        router.get(
            "/admin/wa-groups",
            { session: sid },
            { preserveState: true, preserveScroll: true },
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

            <div className="space-y-3.5">
                <PageHeader
                    title="Bot Grup WhatsApp"
                    description="Pantau konsultasi anggota di grup, atur bot per grup, dan balas langsung."
                />

                <ConfigCard config={config} />

                <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-[320px_1fr]">
                    <SectionCard title="Grup" className="lg:max-h-[70vh] lg:overflow-y-auto">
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
                                                <div className="flex items-center justify-between gap-2">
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
                                                <span className="mt-1 inline-block rounded-md bg-surface-muted px-1.5 py-0.5 text-[10px] font-medium text-text-muted">
                                                    {MODE_LABEL[s.mode]}
                                                </span>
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
    });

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

                <div className="rounded-lg border border-border-subtle bg-surface-muted/50 p-2.5">
                    <p className="text-[11px] font-medium text-text-muted">
                        Alamat webhook untuk disetel di dasbor gerbang:
                    </p>
                    <code className="mt-0.5 block break-all text-[12px] text-text-primary">
                        {config.webhook_url}
                    </code>
                </div>

                <div className="flex items-center justify-between gap-2">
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
}: {
    session: WaSession;
    messages: WaMessage[];
    onSetMode: (sid: number, mode: WaSession["mode"]) => void;
    onToggleAllowed: (s: WaSession) => void;
}) {
    const form = useForm({ body: "" });
    const endRef = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        endRef.current?.scrollIntoView({ block: "end" });
    }, [messages.length]);

    const send = (e: React.FormEvent) => {
        e.preventDefault();
        if (form.data.body.trim() === "") return;
        form.post(`/admin/wa-groups/${session.id}/reply`, {
            preserveScroll: true,
            onSuccess: () => form.reset("body"),
        });
    };

    const modeBtn = (mode: WaSession["mode"], label: string, Icon: typeof Bot) => (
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
                    onClick={() => onToggleAllowed(session)}
                    className={`inline-flex h-8 items-center gap-1.5 rounded-lg px-2.5 text-[12px] font-medium ${
                        session.is_allowed
                            ? "bg-emerald-50 text-emerald-800"
                            : "bg-rose-50 text-rose-700"
                    }`}
                >
                    <Power className="h-3.5 w-3.5" />
                    {session.is_allowed ? "Diizinkan" : "Diblokir"}
                </button>
            }
        >
            <div className="mb-3 flex flex-wrap gap-1.5">
                {modeBtn("bot", "Bot", Bot)}
                {modeBtn("admin", "Admin", UserCog)}
                {modeBtn("off", "Mati", Power)}
            </div>

            <div className="max-h-[48vh] space-y-2 overflow-y-auto rounded-lg border border-border-subtle bg-surface-muted/30 p-2.5">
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
                            <div className="mb-0.5 flex items-center justify-between gap-2 text-[11px] text-text-muted">
                                <span className="font-semibold">
                                    {m.sender_type === "bot"
                                        ? "Bot JUNSO"
                                        : m.sender_type === "admin"
                                          ? m.sender_name ?? "Admin"
                                          : m.sender_name ?? "Anggota"}
                                </span>
                                <span>{formatDateTime(m.created_at)}</span>
                            </div>
                            <p className="whitespace-pre-line">{m.body}</p>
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
                <div ref={endRef} />
            </div>

            <form onSubmit={send} className="mt-3 flex items-end gap-2">
                <textarea
                    value={form.data.body}
                    onChange={(e) => form.setData("body", e.target.value)}
                    rows={2}
                    maxLength={2000}
                    placeholder="Tulis balasan Admin ke grup..."
                    className="min-h-[2.5rem] flex-1 resize-none rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[13px] focus:border-navy focus:outline-none"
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
                Membalas manual otomatis mengalihkan grup ke mode Admin.
            </p>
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
