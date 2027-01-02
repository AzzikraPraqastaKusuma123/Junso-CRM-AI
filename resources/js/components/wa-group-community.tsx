import { router, useForm } from "@inertiajs/react";
import { CalendarClock, Hash, Megaphone, Radio, X } from "lucide-react";
import { useState } from "react";
import { SectionCard, btn } from "@/components/ui";
import { formatDateTime } from "@/lib/format";

export type WaAnnouncement = {
    id: number;
    body: string;
    send_at: string | null;
    sent_at: string | null;
    status: "scheduled" | "sending" | "sent" | "failed" | "cancelled";
    target: string;
    creator: string | null;
    result: Array<{ group: string; ok: boolean; message: string }> | null;
};

export type WaSummary = {
    days: number;
    groups_active: number;
    member_messages: number;
    questions_answered: number;
    needs_admin: number;
    limited: number;
    top_products: Array<{ name: string; count: number }>;
    needs_admin_samples: Array<{ group: string; sender: string; body: string; at: string | null }>;
};

const STATUS: Record<WaAnnouncement["status"], { label: string; tone: string }> = {
    scheduled: { label: "Terjadwal", tone: "bg-sky-50 text-sky-800" },
    sending: { label: "Sedang dikirim", tone: "bg-amber-50 text-amber-800" },
    sent: { label: "Terkirim", tone: "bg-emerald-50 text-emerald-800" },
    failed: { label: "Gagal", tone: "bg-rose-50 text-rose-700" },
    cancelled: { label: "Dibatalkan", tone: "bg-surface-muted text-text-muted" },
};

/** Waktu sekarang di WIB dalam format input datetime-local. */
function wibInput(date: Date): string {
    const wib = new Date(date.getTime() + 7 * 3600_000);
    return wib.toISOString().slice(0, 16);
}

export function WaGroupSummaryCard({ summary }: { summary: WaSummary }) {
    const stats = [
        { k: "Pesan anggota", v: summary.member_messages },
        { k: "Dijawab bot", v: summary.questions_answered },
        { k: "Butuh Admin", v: summary.needs_admin, warn: summary.needs_admin > 0 },
        { k: "Grup aktif", v: summary.groups_active },
    ];
    return (
        <SectionCard
            title={`Rangkuman ${summary.days} hari`}
            subtitle="Setiap Senin pagi rangkuman ini juga dikirim ke lonceng Owner dan Admin."
        >
            <div data-tour="wa-summary" className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                {stats.map((s) => (
                    <div
                        key={s.k}
                        className={`rounded-xl border px-3 py-2 ${s.warn ? "border-amber-200 bg-amber-50/60" : "border-border-subtle"}`}
                    >
                        <span className="block text-[11px] text-text-muted">{s.k}</span>
                        <span className="text-lg font-semibold tabular-nums">{s.v}</span>
                    </div>
                ))}
            </div>
            {summary.top_products.length > 0 && (
                <p className="mt-3 text-[12px] text-text-muted">
                    <span className="font-semibold text-text-primary">Paling banyak ditanyakan: </span>
                    {summary.top_products.map((p) => `${p.name} ${p.count}x`).join(", ")}
                </p>
            )}
            {summary.limited > 0 && (
                <p className="mt-1 text-[12px] text-text-muted">
                    {summary.limited} pertanyaan tidak dijawab bot karena jeda antar balasan atau batas per jam.
                </p>
            )}
            {summary.needs_admin_samples.length > 0 && (
                <div className="mt-3 space-y-1.5">
                    <p className="text-[12px] font-semibold text-text-primary">Pertanyaan yang butuh Admin</p>
                    {summary.needs_admin_samples.map((q, i) => (
                        <div key={i} className="rounded-lg bg-surface-muted/60 px-3 py-2 text-[12px]">
                            <span className="font-semibold">{q.sender}</span>
                            <span className="text-text-muted"> · {q.group} · {formatDateTime(q.at)}</span>
                            <p className="mt-0.5 text-text-primary">{q.body}</p>
                        </div>
                    ))}
                </div>
            )}
        </SectionCard>
    );
}

export function WaGroupCommandsCard({ commands }: { commands: Record<string, string> }) {
    return (
        <SectionCard
            title="Perintah singkat di grup"
            subtitle="Anggota cukup mengetik perintah ini di grup. Dijawab langsung dari data CRM, tanpa AI."
        >
            <ul data-tour="wa-commands" className="grid gap-1.5 sm:grid-cols-2">
                {Object.entries(commands).map(([cmd, desc]) => (
                    <li key={cmd} className="flex items-start gap-2 text-[13px]">
                        <Hash className="mt-0.5 h-3.5 w-3.5 shrink-0 text-text-muted" />
                        <span>
                            <code className="font-semibold text-navy">{cmd}</code>
                            <span className="text-text-muted"> · {desc}</span>
                        </span>
                    </li>
                ))}
            </ul>
        </SectionCard>
    );
}

export function WaGroupAnnouncementsCard({
    announcements,
    groups,
}: {
    announcements: WaAnnouncement[];
    groups: Array<{ id: number; name: string }>;
}) {
    const form = useForm({
        body: "",
        send_at: wibInput(new Date(Date.now() + 10 * 60_000)),
        wa_group_session_id: "",
    });
    const [draftError, setDraftError] = useState<string | null>(null);
    const [loadingDraft, setLoadingDraft] = useState(false);
    const err = Object.values(form.errors).filter(Boolean)[0];

    const fillFromLive = async () => {
        setDraftError(null);
        setLoadingDraft(true);
        try {
            const res = await fetch("/admin/wa-groups/live-draft", {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
            });
            const body = (await res.json().catch(() => ({}))) as {
                body?: string;
                send_at?: string;
                message?: string;
            };
            if (!res.ok) throw new Error(body.message ?? `Gagal mengambil jadwal LIVE (HTTP ${res.status}).`);
            form.setData((d) => ({
                ...d,
                body: body.body ?? d.body,
                send_at: body.send_at ? wibInput(new Date(body.send_at)) : d.send_at,
            }));
        } catch (e) {
            setDraftError((e as Error).message);
        } finally {
            setLoadingDraft(false);
        }
    };

    return (
        <SectionCard
            title="Pengumuman terjadwal"
            subtitle="Dikirim otomatis ke grup pada waktu yang dipilih. Hanya ke grup yang sudah disetujui."
        >
            <form
                data-tour="wa-announcement-form"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post("/admin/wa-groups/announcements", {
                        preserveScroll: true,
                        onSuccess: () => form.reset("body"),
                    });
                }}
                className="space-y-2.5"
            >
                <textarea
                    value={form.data.body}
                    onChange={(e) => form.setData("body", e.target.value)}
                    rows={4}
                    maxLength={2000}
                    placeholder="Contoh: Halo kak semua! Promo akhir tahun mulai besok jam 10 pagi..."
                    className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[13px] focus:border-navy focus:outline-none"
                />
                <div className="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
                    <label className="text-xs text-text-muted">
                        Kirim ke
                        <select
                            value={form.data.wa_group_session_id}
                            onChange={(e) => form.setData("wa_group_session_id", e.target.value)}
                            className="mt-1 h-9 w-full rounded-lg border border-border-subtle bg-surface px-2 text-[13px] text-text-primary"
                        >
                            <option value="">Semua grup yang disetujui</option>
                            {groups.map((g) => (
                                <option key={g.id} value={g.id}>
                                    {g.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="text-xs text-text-muted">
                        Waktu kirim, WIB
                        <input
                            type="datetime-local"
                            value={form.data.send_at}
                            onChange={(e) => form.setData("send_at", e.target.value)}
                            className="mt-1 h-9 w-full rounded-lg border border-border-subtle bg-surface px-2 text-[13px] text-text-primary"
                        />
                    </label>
                    <div className="flex items-end gap-2">
                        <button type="button" onClick={fillFromLive} disabled={loadingDraft} className={btn.secondary}>
                            <Radio className="h-4 w-4" />
                            {loadingDraft ? "Memuat..." : "Isi dari jadwal LIVE"}
                        </button>
                    </div>
                </div>
                {(err || draftError) && <p className="text-xs text-rose-700">{err ?? draftError}</p>}
                <button type="submit" disabled={form.processing || form.data.body.trim() === ""} className={btn.primary}>
                    <CalendarClock className="h-4 w-4" />
                    Jadwalkan pengumuman
                </button>
            </form>

            {announcements.length > 0 && (
                <ul className="mt-4 space-y-2">
                    {announcements.map((a) => (
                        <li key={a.id} className="rounded-xl border border-border-subtle p-3">
                            <div className="mb-1 flex flex-wrap items-center justify-between gap-2 text-[11px] text-text-muted">
                                <span className="flex items-center gap-1.5">
                                    <Megaphone className="h-3.5 w-3.5" />
                                    {a.target} · {formatDateTime(a.sent_at ?? a.send_at)}
                                    {a.creator ? ` · ${a.creator}` : ""}
                                </span>
                                <span className={`rounded-md px-1.5 py-0.5 font-semibold ${STATUS[a.status]?.tone ?? ""}`}>
                                    {STATUS[a.status]?.label ?? a.status}
                                </span>
                            </div>
                            <p className="line-clamp-3 whitespace-pre-line text-[13px]">{a.body}</p>
                            {a.result?.some((r) => !r.ok) && (
                                <p className="mt-1 text-[11px] text-rose-700">
                                    {a.result
                                        .filter((r) => !r.ok)
                                        .map((r) => `${r.group}: ${r.message}`)
                                        .join(" · ")}
                                </p>
                            )}
                            {a.status === "scheduled" && (
                                <button
                                    type="button"
                                    className={`${btn.ghost} mt-1`}
                                    onClick={() => {
                                        if (window.confirm("Batalkan pengumuman ini?")) {
                                            router.post(`/admin/wa-groups/announcements/${a.id}/cancel`, {}, { preserveScroll: true });
                                        }
                                    }}
                                >
                                    <X className="h-3.5 w-3.5" /> Batalkan
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </SectionCard>
    );
}
