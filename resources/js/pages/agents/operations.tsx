import { Head, Link, router, useForm } from "@inertiajs/react";
import { Check, Copy, Download, MessageCircleReply, Plus, RefreshCw, Sparkles, Trash2, X } from "lucide-react";
import { useState } from "react";
import {
    AccessNotice,
    AgentMenu,
    Stat,
    field,
    label,
    postJson,
    wibDate,
} from "@/components/agents/agent-shell";
import { PageHeader, SectionCard, btn } from "@/components/ui";
import type { SharedProps } from "@/types";

type Contact = {
    id: number;
    handle: string;
    platform: string;
    contact_channel: string;
    pic: string | null;
    first_contacted_at: string | null;
    responded_at: string | null;
    form_submitted_at: string | null;
    followups: number;
    next_follow_up_on: string | null;
    outcome: string;
    notes: string | null;
};

type Report = {
    first_contacts: number;
    responses: number;
    forms: number;
    followups: number;
    followup_contacts: number;
    response_rate: number | null;
    form_rate: number | null;
    forms_without_contact: number;
    due_followups: number;
    per_pic: { pic: string; kontak: number; respons: number; form: number }[];
};

type Screening = {
    id: number;
    submission_id: number;
    handle: string;
    reference: string | null;
    submission_status: string | null;
    submitted_at: string | null;
    screenshots: number;
    followers: number | null;
    items_sold_30d: number | null;
    gmv_30d: number | null;
    videos_30d: number | null;
    username_read: string | null;
    username_match: boolean | null;
    scores: Record<string, number | null>;
    total_percent: number | null;
    coverage_percent: number;
    verdict: "prioritas" | "perlu_dicek" | "belum_layak" | "belum_memenuhi";
    verdict_label: string;
    reasons: string[];
    ai_summary: string | null;
    ai_engine: string;
    decision: "diterima" | "ditolak" | null;
    decider: string | null;
    decided_at: string | null;
    screened_at: string | null;
    sales_since: { orders: number; items: number } | null;
};

type ScreenRules = {
    weights: Record<string, number>;
    min_followers: number;
    priority_at: number;
    review_at: number;
    min_coverage: number;
};

type Props = SharedProps & {
    filters: { from: string; to: string; pic: string };
    canDecide: boolean;
    screenRules: ScreenRules;
    screenings: Screening[];
    unscreened: number;
    formsMissingCreatorShot: number;
    report: Report;
    outcomes: Record<string, string>;
    team: { id: number; name: string }[];
    contacts: Contact[];
};

export default function OperationsAgent({ filters, report, outcomes, team, contacts, canDecide, screenRules, screenings, unscreened, formsMissingCreatorShot }: Props) {
    const [f, setF] = useState(filters);
    const [showForm, setShowForm] = useState(false);
    const [draft, setDraft] = useState<{ id: number; text: string; engine: string } | null>(null);
    const [draftErr, setDraftErr] = useState("");
    const [contactBusyKey, setContactBusyKey] = useState<string | null>(null);
    const query = new URLSearchParams(f).toString();
    const today = new Date().toISOString().slice(0, 10);

    const askDraft = async (c: Contact) => {
        setDraftErr("");
        try {
            const res = await postJson<{ text: string; engine: string }>(`/agen/operasional/contacts/${c.id}/draft`);
            setDraft({ id: c.id, ...res });
        } catch (e) {
            setDraftErr((e as Error).message);
        }
    };

    return (
        <>
            <Head title="Operasional dan Affiliate" />
            <div className="space-y-5">
                <PageHeader
                    context="Agen AI SOP"
                    title="Operasional dan Affiliate"
                    description="Pantau kontak kreator, respons, formulir affiliate, dan jadwal follow-up tim."
                    actions={
                        <>
                            <button type="button" className={btn.primary} onClick={() => setShowForm((v) => !v)} data-tour="ops-add">
                                <Plus /> Catat kontak pertama
                            </button>
                            <a className={btn.secondary} href={`/agen/operasional/report?${query}`} data-tour="ops-report">
                                <Download /> Unduh laporan
                            </a>
                            <Link className={btn.secondary} href="/agen/qc">
                                QC Pesanan dan Komplain
                            </Link>
                        </>
                    }
                />
                <AgentMenu active="/agen/operasional" />
                <AccessNotice />

                {showForm && <ContactForm team={team} onDone={() => setShowForm(false)} />}

                <Screenings screenings={screenings} rules={screenRules} canDecide={canDecide} unscreened={unscreened} missingShot={formsMissingCreatorShot} />

                <SectionCard title="Periode" subtitle="Hitungan memakai tanggal kejadian masing-masing.">
                    <div className="flex flex-wrap items-end gap-3">
                        <div>
                            <label className={label}>Dari</label>
                            <input type="date" className={field} value={f.from} onChange={(e) => setF({ ...f, from: e.target.value })} />
                        </div>
                        <div>
                            <label className={label}>Sampai</label>
                            <input type="date" className={field} value={f.to} onChange={(e) => setF({ ...f, to: e.target.value })} />
                        </div>
                        <div>
                            <label className={label}>PIC</label>
                            <select className={field} value={f.pic} onChange={(e) => setF({ ...f, pic: e.target.value })}>
                                <option value="">Semua</option>
                                {team.map((u) => (
                                    <option key={u.id} value={u.id}>
                                        {u.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <button type="button" className={btn.primary} onClick={() => router.get("/agen/operasional", f, { preserveState: true })}>
                            Tampilkan
                        </button>
                    </div>
                </SectionCard>

                <div className="junso-kpi-grid grid grid-cols-2 gap-3 md:grid-cols-4" data-tour="ops-stats">
                    <Stat title="Kontak pertama unik" value={report.first_contacts} />
                    <Stat
                        title="Respons"
                        value={report.responses}
                        hint={report.response_rate === null ? "persen belum tersedia" : `${report.response_rate}% dari kontak baru`}
                    />
                    <Stat
                        title="Form masuk"
                        value={report.forms}
                        hint={report.form_rate === null ? "persen belum tersedia" : `${report.form_rate}% dari kontak baru`}
                    />
                    <Stat title="Follow-up" value={report.followups} hint={`${report.followup_contacts} kreator`} />
                    <Stat title="Follow-up jatuh tempo" value={report.due_followups} tone={report.due_followups > 0 ? "warn" : "default"} />
                    <Stat
                        title="Form tanpa kontak tercatat"
                        value={report.forms_without_contact}
                        hint="Form masuk tapi kontaknya belum dicatat"
                        tone={report.forms_without_contact > 0 ? "warn" : "default"}
                    />
                </div>

                {report.per_pic.length > 0 && (
                    <SectionCard title="Per PIC">
                        <div className="overflow-x-auto">
                            <table className="w-full text-[12.5px]">
                                <thead className="text-left text-[11.5px] text-text-muted">
                                    <tr className="border-b border-border-subtle">
                                        <th className="px-2 py-2">PIC</th>
                                        <th className="px-2 py-2 text-right">Kontak</th>
                                        <th className="px-2 py-2 text-right">Respons</th>
                                        <th className="px-2 py-2 text-right">Form</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {report.per_pic.map((r) => (
                                        <tr key={r.pic} className="border-b border-border-subtle/60">
                                            <td className="px-2 py-2">{r.pic}</td>
                                            <td className="px-2 py-2 text-right tabular-nums">{r.kontak}</td>
                                            <td className="px-2 py-2 text-right tabular-nums">{r.respons}</td>
                                            <td className="px-2 py-2 text-right tabular-nums">{r.form}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </SectionCard>
                )}

                {draftErr && <p className="rounded-lg bg-red-50 px-3 py-2 text-[13px] text-red-700">{draftErr}</p>}

                <SectionCard
                    title={`Kontak kreator (${contacts.length})`}
                    subtitle="Otomatis terhubung ke form affiliate bila username TikTok atau WA sama."
                >
                    {contacts.length === 0 ? (
                        <p className="py-6 text-center text-[13px] text-text-muted">Belum ada kontak tercatat.</p>
                    ) : (
                        <ul className="divide-y divide-border-subtle/70" data-tour="ops-list">
                            {contacts.map((c) => (
                                <li key={c.id} className="py-3">
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <p className="font-medium text-text-primary">
                                                @{c.handle}{" "}
                                                <span className="text-[11.5px] font-normal text-text-muted">
                                                    {c.platform} lewat {c.contact_channel} · PIC {c.pic ?? "-"}
                                                </span>
                                            </p>
                                            <div className="mt-1 flex flex-wrap gap-1.5 text-[11px]">
                                                <Chip on text={`Kontak ${wibDate(c.first_contacted_at)}`} />
                                                <Chip on={!!c.responded_at} text={c.responded_at ? `Respons ${wibDate(c.responded_at)}` : "Belum respons"} />
                                                <Chip on={!!c.form_submitted_at} text={c.form_submitted_at ? `Form ${wibDate(c.form_submitted_at)}` : "Belum isi form"} />
                                                <Chip on={c.followups > 0} text={`Follow-up ${c.followups} kali`} />
                                                {c.next_follow_up_on && (
                                                    <Chip warn={c.next_follow_up_on <= today} on text={`Jadwal ${c.next_follow_up_on}`} />
                                                )}
                                                <span className="rounded-full bg-surface-muted px-2 py-0.5 text-text-muted">{outcomes[c.outcome] ?? c.outcome}</span>
                                            </div>
                                        </div>
                                        <div className="flex flex-wrap gap-1.5">
                                            {!c.responded_at && (
                                                <button
                                                    type="button"
                                                    disabled={contactBusyKey !== null}
                                                    className={btn.secondary}
                                                    onClick={() =>
                                                        router.post(
                                                            `/agen/operasional/contacts/${c.id}/responded`,
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                                onStart: () => setContactBusyKey(`resp-${c.id}`),
                                                                onFinish: () => setContactBusyKey(null),
                                                            },
                                                        )
                                                    }
                                                >
                                                    <MessageCircleReply /> {contactBusyKey === `resp-${c.id}` ? "Menyimpan..." : "Sudah membalas"}
                                                </button>
                                            )}
                                            <FollowUpButton contact={c} />
                                            <button type="button" className={btn.secondary} onClick={() => askDraft(c)} data-tour="ops-draft">
                                                <Sparkles /> Draf pesan
                                            </button>
                                            <select
                                                className={`${field} w-auto`}
                                                disabled={contactBusyKey !== null}
                                                value={c.outcome}
                                                onChange={(e) =>
                                                    router.patch(
                                                        `/agen/operasional/contacts/${c.id}`,
                                                        { outcome: e.target.value, notes: c.notes },
                                                        {
                                                            preserveScroll: true,
                                                            onStart: () => setContactBusyKey(`out-${c.id}`),
                                                            onFinish: () => setContactBusyKey(null),
                                                        },
                                                    )
                                                }
                                            >
                                                {Object.entries(outcomes).map(([k, v]) => (
                                                    <option key={k} value={k}>
                                                        {v}
                                                    </option>
                                                ))}
                                            </select>
                                            <button
                                                type="button"
                                                disabled={contactBusyKey !== null}
                                                className={btn.ghost}
                                                aria-label="Hapus kontak"
                                                onClick={() =>
                                                    confirm(`Hapus kontak @${c.handle}?`) &&
                                                    router.delete(`/agen/operasional/contacts/${c.id}`, {
                                                        preserveScroll: true,
                                                        onStart: () => setContactBusyKey(`del-${c.id}`),
                                                        onFinish: () => setContactBusyKey(null),
                                                    })
                                                }
                                            >
                                                <Trash2 />
                                            </button>
                                        </div>
                                    </div>
                                    {draft?.id === c.id && (
                                        <div className="mt-2 rounded-xl border border-sky-200 bg-sky-50/70 p-3">
                                            <p className="text-[11.5px] font-semibold text-sky-800">
                                                Draf {draft.engine === "gemini" ? "dari AI" : "dari template"}. Agen tidak mengirim, salin lalu kirim sendiri.
                                            </p>
                                            <p className="mt-1 text-[13px] whitespace-pre-line text-text-primary">{draft.text}</p>
                                            <button type="button" className={`${btn.ghost} mt-1`} onClick={() => navigator.clipboard?.writeText(draft.text)}>
                                                <Copy /> Salin
                                            </button>
                                        </div>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </SectionCard>
            </div>
        </>
    );
}

function Chip({ on, warn, text }: { on: boolean; warn?: boolean; text: string }) {
    const cls = warn
        ? "bg-amber-100 text-amber-800"
        : on
          ? "bg-emerald-50 text-emerald-700"
          : "bg-surface-muted text-text-muted";
    return <span className={`rounded-full px-2 py-0.5 ${cls}`}>{text}</span>;
}

function FollowUpButton({ contact }: { contact: Contact }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ note: "", next_follow_up_on: "" });
    if (!open) {
        return (
            <button type="button" className={btn.secondary} onClick={() => setOpen(true)}>
                Catat follow-up
            </button>
        );
    }
    return (
        <form
            className="flex flex-wrap items-center gap-1.5"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`/agen/operasional/contacts/${contact.id}/follow-up`, {
                    preserveScroll: true,
                    onSuccess: () => setOpen(false),
                });
            }}
        >
            <input className={`${field} w-44`} placeholder="Catatan singkat" value={form.data.note} onChange={(e) => form.setData("note", e.target.value)} />
            <input type="date" className={`${field} w-36`} title="Jadwal follow-up berikutnya" value={form.data.next_follow_up_on} onChange={(e) => form.setData("next_follow_up_on", e.target.value)} />
            <button type="submit" className={btn.primary} disabled={form.processing}>
                Simpan
            </button>
        </form>
    );
}

function ContactForm({ team, onDone }: { team: { id: number; name: string }[]; onDone: () => void }) {
    const form = useForm({
        handle: "",
        platform: "tiktok",
        contact_channel: "dm",
        whatsapp: "",
        pic_user_id: "",
        next_follow_up_on: "",
        notes: "",
    });

    return (
        <SectionCard title="Catat kontak pertama" subtitle="Akun yang sudah pernah dikontak otomatis ditolak agar tidak dobel." >
            <form
                className="grid gap-3 sm:grid-cols-3"
                data-tour="ops-form"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post("/agen/operasional/contacts", { preserveScroll: true, onSuccess: onDone });
                }}
            >
                <div>
                    <label className={label}>Akun kreator</label>
                    <input className={field} placeholder="@namaakun" value={form.data.handle} onChange={(e) => form.setData("handle", e.target.value)} />
                    {form.errors.handle && <p className="mt-1 text-xs text-red-600">{form.errors.handle}</p>}
                </div>
                <div>
                    <label className={label}>Platform</label>
                    <select className={field} value={form.data.platform} onChange={(e) => form.setData("platform", e.target.value)}>
                        <option value="tiktok">TikTok</option>
                        <option value="instagram">Instagram</option>
                        <option value="shopee">Shopee</option>
                        <option value="youtube">YouTube</option>
                    </select>
                </div>
                <div>
                    <label className={label}>Dihubungi lewat</label>
                    <select className={field} value={form.data.contact_channel} onChange={(e) => form.setData("contact_channel", e.target.value)}>
                        <option value="dm">DM</option>
                        <option value="whatsapp">WhatsApp</option>
                        <option value="email">Email</option>
                        <option value="komentar">Komentar</option>
                        <option value="lainnya">Lainnya</option>
                    </select>
                </div>
                <div>
                    <label className={label}>Nomor WA kreator, bila ada</label>
                    <input className={field} value={form.data.whatsapp} onChange={(e) => form.setData("whatsapp", e.target.value)} />
                </div>
                <div>
                    <label className={label}>PIC</label>
                    <select className={field} value={form.data.pic_user_id} onChange={(e) => form.setData("pic_user_id", e.target.value)}>
                        <option value="">Saya sendiri</option>
                        {team.map((u) => (
                            <option key={u.id} value={u.id}>
                                {u.name}
                            </option>
                        ))}
                    </select>
                </div>
                <div>
                    <label className={label}>Jadwal follow-up</label>
                    <input type="date" className={field} value={form.data.next_follow_up_on} onChange={(e) => form.setData("next_follow_up_on", e.target.value)} />
                </div>
                <div className="sm:col-span-3">
                    <label className={label}>Catatan</label>
                    <input className={field} value={form.data.notes} onChange={(e) => form.setData("notes", e.target.value)} />
                </div>
                <div className="sm:col-span-3">
                    <button type="submit" className={btn.primary} disabled={form.processing}>
                        Simpan kontak
                    </button>
                </div>
            </form>
        </SectionCard>
    );
}

const VERDICT_STYLE: Record<Screening["verdict"], string> = {
    prioritas: "border-emerald-200 bg-emerald-50 text-emerald-800",
    perlu_dicek: "border-amber-200 bg-amber-50 text-amber-800",
    belum_layak: "border-slate-200 bg-slate-50 text-slate-700",
    belum_memenuhi: "border-red-200 bg-red-50 text-red-700",
};

const FACTOR_TEXT: Record<string, string> = {
    penjualan: "Penjualan TikTok Shop",
    followers: "Followers",
    kecocokan: "Kecocokan konten",
    keaktifan: "Keaktifan",
    keaslian: "Keaslian data",
};

const num = (v: number | null) => (v === null ? "belum tersedia" : v.toLocaleString("id-ID"));

/** Seleksi pendaftar affiliate: AI membaca screenshot, persen dari rumus tetap, tim yang memutuskan. */
function Screenings({
    screenings,
    rules,
    canDecide,
    unscreened,
    missingShot,
}: {
    screenings: Screening[];
    rules: ScreenRules;
    canDecide: boolean;
    unscreened: number;
    missingShot: number;
}) {
    const [message, setMessage] = useState<{ id: number; text: string; url: string | null; engine: string } | null>(null);
    const [err, setErr] = useState("");
    const [screenBusyKey, setScreenBusyKey] = useState<string | null>(null);

    const askMessage = async (s: Screening) => {
        setErr("");
        try {
            const res = await postJson<{ text: string; url: string | null; engine: string }>(`/agen/operasional/screenings/${s.id}/message`);
            setMessage({ id: s.id, ...res });
        } catch (e) {
            setErr((e as Error).message);
        }
    };

    const weights = Object.entries(rules.weights)
        .map(([k, w]) => `${FACTOR_TEXT[k] ?? k} ${w}%`)
        .join(", ");

    return (
        <SectionCard
            title={`Seleksi pendaftar affiliate AI (${screenings.length})`}
            subtitle={`Syarat: followers minimal ${rules.min_followers.toLocaleString("id-ID")} dan sudah ada penjualan TikTok Shop 30 hari. Bobot: ${weights}. ${rules.priority_at}% ke atas Prioritas, ${rules.review_at} sampai ${rules.priority_at - 1}% Perlu dicek, di bawahnya Belum layak.`}
        >
            <div className="mb-3 flex flex-wrap items-center gap-2 text-[12.5px]" data-tour="ops-screen">
                <button
                    type="button"
                    disabled={screenBusyKey !== null}
                    className={btn.secondary}
                    onClick={() =>
                        router.post(
                            "/agen/operasional/screen",
                            {},
                            {
                                preserveScroll: true,
                                onStart: () => setScreenBusyKey("screen-all"),
                                onFinish: () => setScreenBusyKey(null),
                            },
                        )
                    }
                >
                    <Sparkles /> {screenBusyKey === "screen-all" ? "Menilai..." : `Nilai pendaftar baru${unscreened > 0 ? ` (${unscreened})` : ""}`}
                </button>
                <span className="text-text-muted">
                    AI hanya membaca angka dari screenshot. Persen dihitung rumus tetap. Angka yang tidak terbaca ditulis belum tersedia, bukan nol. Pendaftar otomatis dinilai tiap 10 menit di hosting.
                </span>
            </div>
            {canDecide && missingShot > 0 && (
                <div className="mb-3 flex flex-wrap items-center gap-2 rounded-lg bg-amber-50 px-3 py-2 text-[12.5px] text-amber-900">
                    <span>
                        {missingShot} formulir pendaftaran aktif belum meminta SS Pusat Kreator TikTok Shop. Tanpa itu, angka penjualan 30 hari tidak terbaca dan persen pendaftar tidak bisa dihitung.
                    </span>
                    <button
                        type="button"
                        disabled={screenBusyKey !== null}
                        className={btn.secondary}
                        onClick={() =>
                            confirm("Tambahkan pertanyaan wajib SS Pusat Kreator TikTok Shop ke formulir pendaftaran affiliate yang aktif?") &&
                            router.post(
                                "/agen/operasional/forms/creator-screenshot",
                                {},
                                {
                                    preserveScroll: true,
                                    onStart: () => setScreenBusyKey("add-shot"),
                                    onFinish: () => setScreenBusyKey(null),
                                },
                            )
                        }
                    >
                        {screenBusyKey === "add-shot" ? "Menambahkan..." : "Tambahkan ke formulir"}
                    </button>
                </div>
            )}
            {err && <p className="mb-2 rounded-lg bg-red-50 px-3 py-2 text-[13px] text-red-700">{err}</p>}
            {screenings.length === 0 ? (
                <p className="py-6 text-center text-[13px] text-text-muted">Belum ada pendaftar yang dinilai.</p>
            ) : (
                <ul className="divide-y divide-border-subtle/70">
                    {screenings.map((s) => (
                        <li key={s.id} className="py-3">
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <p className="font-medium text-text-primary">
                                        @{s.handle}{" "}
                                        <span className={`ml-1 rounded-md border px-2 py-0.5 text-[11px] font-medium ${VERDICT_STYLE[s.verdict]}`}>
                                            {s.verdict_label}
                                            {s.total_percent !== null && s.coverage_percent >= rules.min_coverage ? ` · ${s.total_percent}%` : ""}
                                        </span>
                                    </p>
                                    <p className="mt-0.5 text-[11.5px] text-text-muted">
                                        {s.reference ?? "-"} · daftar {wibDate(s.submitted_at)} · {s.screenshots} screenshot · dinilai {s.ai_engine === "gemini" ? "AI" : "aturan saja"} dari {s.coverage_percent}% data
                                        {s.decision ? ` · ${s.decision} oleh ${s.decider ?? "-"}` : ""}
                                    </p>
                                    <div className="mt-1 flex flex-wrap gap-1.5 text-[11px]">
                                        <Chip on={s.followers !== null && s.followers >= rules.min_followers} text={`Followers ${num(s.followers)}`} />
                                        <Chip on={s.items_sold_30d !== null && s.items_sold_30d >= 1} text={`Terjual 30 hari ${num(s.items_sold_30d)}`} />
                                        <Chip on={s.videos_30d !== null && s.videos_30d > 0} text={`Video 30 hari ${num(s.videos_30d)}`} />
                                        {s.username_match !== null && (
                                            <Chip on={s.username_match} warn={!s.username_match} text={s.username_match ? "Username cocok" : `Username di SS @${s.username_read}`} />
                                        )}
                                    </div>
                                    <p className="mt-1 text-[11.5px] text-text-muted">
                                        {Object.keys(rules.weights)
                                            .map((k) => {
                                                const v = s.scores[k] ?? null;
                                                return `${FACTOR_TEXT[k] ?? k}: ${v === null ? "belum tersedia" : `${v}/100`}`;
                                            })
                                            .join(" · ")}
                                        {s.coverage_percent < rules.min_coverage && ` · Data baru ${s.coverage_percent}%, persen belum dihitung.`}
                                    </p>
                                    {s.ai_summary && <p className="mt-1 text-[12.5px] text-text-primary">{s.ai_summary}</p>}
                                    {s.reasons.length > 0 && (
                                        <ul className="mt-1 list-disc pl-4 text-[12px] text-amber-800">
                                            {s.reasons.map((r) => (
                                                <li key={r}>{r}</li>
                                            ))}
                                        </ul>
                                    )}
                                    {s.sales_since && (
                                        <p className="mt-1 text-[12px] text-text-primary">
                                            Sejak diterima: {s.sales_since.orders} pesanan, {s.sales_since.items} produk terjual lewat affiliate ini. Nilai awal {s.total_percent ?? "-"}%.
                                        </p>
                                    )}
                                </div>
                                <div className="flex flex-wrap gap-1.5">
                                    <a className={btn.ghost} href={`/affiliates?search=${encodeURIComponent(s.handle)}`}>
                                        Data affiliate
                                    </a>
                                    <button
                                        type="button"
                                        disabled={screenBusyKey !== null}
                                        className={btn.secondary}
                                        onClick={() =>
                                            router.post(
                                                "/agen/operasional/screen",
                                                { submission_id: s.submission_id },
                                                {
                                                    preserveScroll: true,
                                                    onStart: () => setScreenBusyKey(`re-${s.id}`),
                                                    onFinish: () => setScreenBusyKey(null),
                                                },
                                            )
                                        }
                                    >
                                        <RefreshCw /> {screenBusyKey === `re-${s.id}` ? "Menilai..." : "Nilai ulang"}
                                    </button>
                                    {canDecide && !s.decision && (
                                        <>
                                            <button
                                                type="button"
                                                disabled={screenBusyKey !== null}
                                                className={btn.primary}
                                                onClick={() =>
                                                    router.post(
                                                        `/agen/operasional/screenings/${s.id}/decide`,
                                                        { decision: "diterima" },
                                                        {
                                                            preserveScroll: true,
                                                            onStart: () => setScreenBusyKey(`acc-${s.id}`),
                                                            onFinish: () => setScreenBusyKey(null),
                                                        },
                                                    )
                                                }
                                            >
                                                <Check /> Terima
                                            </button>
                                            <button
                                                type="button"
                                                disabled={screenBusyKey !== null}
                                                className={btn.danger}
                                                onClick={() =>
                                                    confirm(`Tolak @${s.handle}?`) &&
                                                    router.post(
                                                        `/agen/operasional/screenings/${s.id}/decide`,
                                                        { decision: "ditolak" },
                                                        {
                                                            preserveScroll: true,
                                                            onStart: () => setScreenBusyKey(`rej-${s.id}`),
                                                            onFinish: () => setScreenBusyKey(null),
                                                        },
                                                    )
                                                }
                                            >
                                                <X /> Tolak
                                            </button>
                                        </>
                                    )}
                                    {s.decision && (
                                        <button type="button" className={btn.secondary} onClick={() => askMessage(s)}>
                                            <MessageCircleReply /> Draf pesan WA
                                        </button>
                                    )}
                                </div>
                            </div>
                            {message?.id === s.id && (
                                <div className="mt-2 rounded-xl border border-sky-200 bg-sky-50/70 p-3">
                                    <p className="text-[11.5px] font-semibold text-sky-800">
                                        Draf {message.engine === "gemini" ? "dari AI" : "dari template"}. Tidak dikirim otomatis.
                                    </p>
                                    <p className="mt-1 text-[13px] whitespace-pre-line text-text-primary">{message.text}</p>
                                    <div className="mt-1 flex gap-1.5">
                                        <button type="button" className={btn.ghost} onClick={() => navigator.clipboard?.writeText(message.text)}>
                                            <Copy /> Salin
                                        </button>
                                        {message.url && (
                                            <a className={btn.ghost} href={message.url} target="_blank" rel="noreferrer">
                                                Buka WhatsApp
                                            </a>
                                        )}
                                    </div>
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </SectionCard>
    );
}
