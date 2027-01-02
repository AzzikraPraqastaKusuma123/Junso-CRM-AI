import { Head, router, useForm } from "@inertiajs/react";
import { Check, ExternalLink, Sparkles, Trash2 } from "lucide-react";
import { useState } from "react";
import {
    AccessNotice,
    AgentMenu,
    field,
    label,
    postJson,
    textareaField,
    wib,
} from "@/components/agents/agent-shell";
import { PageHeader, SectionCard, btn } from "@/components/ui";
import type { SharedProps } from "@/types";

type Brief = {
    id: number;
    kind: string;
    title: string;
    platform: string;
    is_wave: boolean;
    products: string[];
    body: string;
    status: "draf" | "disetujui" | "terjadwal" | "tayang";
    scheduled_at: string | null;
    posted_url: string | null;
    ai_engine: string;
    pic: string | null;
    approver: string | null;
    created_at: string | null;
};

type Props = SharedProps & {
    filters: { status: string };
    platforms: Record<string, string>;
    canApprove: boolean;
    team: { id: number; name: string }[];
    products: { id: number; name: string }[];
    counts: Record<string, number>;
    briefs: Brief[];
};

const STATUS: { key: Brief["status"]; text: string }[] = [
    { key: "draf", text: "Draf" },
    { key: "disetujui", text: "Disetujui" },
    { key: "terjadwal", text: "Terjadwal" },
    { key: "tayang", text: "Tayang" },
];

const KIND_TEXT: Record<string, string> = { brief: "Brief", ide: "Ide", rundown: "Rundown" };

export default function ContentAgent({ filters, platforms, canApprove, team, products, counts, briefs }: Props) {
    return (
        <>
            <Head title="Asisten Konten" />
            <div className="space-y-5">
                <PageHeader
                    context="Agen AI SOP"
                    title="Asisten Konten"
                    description="Buat draf brief, ide, dan rundown konten; disetujui dan dijadwalkan oleh tim."
                />
                <AgentMenu active="/agen/konten" />
                <AccessNotice />

                <Generator platforms={platforms} products={products} team={team} />

                <div className="grid grid-cols-2 gap-2 sm:grid-cols-5" data-tour="content-status">
                    <StatusTab active={filters.status === ""} text="Semua" count={Object.values(counts).reduce((a, b) => a + b, 0)} value="" />
                    {STATUS.map((s) => (
                        <StatusTab key={s.key} active={filters.status === s.key} text={s.text} count={counts[s.key] ?? 0} value={s.key} />
                    ))}
                </div>

                <SectionCard title={`Daftar konten (${briefs.length})`} subtitle="Status maju satu langkah; draf yang sudah disetujui terkunci.">
                    {briefs.length === 0 ? (
                        <p className="py-6 text-center text-[13px] text-text-muted">Belum ada draf. Buat dari kotak di atas.</p>
                    ) : (
                        <ul className="space-y-3" data-tour="content-list">
                            {briefs.map((b) => (
                                <BriefCard key={b.id} brief={b} canApprove={canApprove} platforms={platforms} />
                            ))}
                        </ul>
                    )}
                </SectionCard>
            </div>
        </>
    );
}

function StatusTab({ active, text, count, value }: { active: boolean; text: string; count: number; value: string }) {
    return (
        <button
            type="button"
            onClick={() => router.get("/agen/konten", value ? { status: value } : {}, { preserveState: true })}
            className={`rounded-xl border px-3 py-2 text-left ${active ? "border-navy bg-navy text-white" : "border-border-subtle bg-surface"}`}
        >
            <p className={`text-[11.5px] ${active ? "text-white/80" : "text-text-muted"}`}>{text}</p>
            <p className="text-lg font-semibold tabular-nums">{count}</p>
        </button>
    );
}

function Generator({ platforms, products, team }: { platforms: Record<string, string>; products: { id: number; name: string }[]; team: { id: number; name: string }[] }) {
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState("");
    const form = useForm({
        kind: "brief",
        topic: "",
        platform: "tiktok",
        is_wave: false,
        sku_ids: [] as number[],
        minutes: 60,
        title: "",
        body: "",
        ai_engine: "manual",
        pic_user_id: "",
    });

    const generate = async () => {
        setBusy(true);
        setErr("");
        try {
            const res = await postJson<{ title: string; body: string; engine: string }>("/agen/konten/generate", {
                kind: form.data.kind,
                topic: form.data.topic,
                platform: form.data.platform,
                is_wave: form.data.is_wave,
                sku_ids: form.data.sku_ids,
                minutes: form.data.kind === "rundown" ? form.data.minutes : null,
            });
            form.setData((d) => ({ ...d, title: res.title, body: res.body, ai_engine: res.engine }));
        } catch (e) {
            setErr((e as Error).message);
        } finally {
            setBusy(false);
        }
    };

    const toggleSku = (id: number) =>
        form.setData("sku_ids", form.data.sku_ids.includes(id) ? form.data.sku_ids.filter((x) => x !== id) : [...form.data.sku_ids, id].slice(0, 5));

    return (
        <SectionCard title="Buat draf baru" subtitle="Isi topik dan jenis konten untuk membuat draf yang bisa diedit sebelum disimpan.">
            <div className="grid gap-3 sm:grid-cols-4" data-tour="content-form">
                <div>
                    <label className={label}>Jenis</label>
                    <select className={field} value={form.data.kind} onChange={(e) => form.setData("kind", e.target.value)}>
                        <option value="brief">Brief</option>
                        <option value="ide">Ide konten</option>
                        <option value="rundown">Rundown</option>
                    </select>
                </div>
                <div>
                    <label className={label}>Platform</label>
                    <select className={field} value={form.data.platform} onChange={(e) => form.setData("platform", e.target.value)}>
                        {Object.entries(platforms).map(([k, v]) => (
                            <option key={k} value={k}>
                                {v}
                            </option>
                        ))}
                    </select>
                </div>
                {form.data.kind === "rundown" && (
                    <div>
                        <label className={label}>Durasi menit</label>
                        <input type="number" min={5} max={240} className={field} value={form.data.minutes} onChange={(e) => form.setData("minutes", Number(e.target.value))} />
                    </div>
                )}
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
                <div className="sm:col-span-4">
                    <label className={label}>Topik atau tujuan</label>
                    <input className={field} placeholder="Contoh: rutinitas pagi 3 langkah untuk kulit berminyak" value={form.data.topic} onChange={(e) => form.setData("topic", e.target.value)} />
                </div>
                <label className="flex items-center gap-2 text-[13px] sm:col-span-4" data-tour="content-wave">
                    <input
                        type="checkbox"
                        checked={form.data.is_wave}
                        onChange={(e) => form.setData((d) => ({ ...d, is_wave: e.target.checked, sku_ids: e.target.checked ? [] : d.sku_ids }))}
                    />
                    Konten Wave, tanpa produk sama sekali
                </label>
                {!form.data.is_wave && products.length > 0 && (
                    <div className="sm:col-span-4">
                        <label className={label}>Produk yang boleh disebut, maksimal 5</label>
                        <div className="flex max-h-28 flex-wrap gap-1.5 overflow-y-auto">
                            {products.map((p) => {
                                const on = form.data.sku_ids.includes(p.id);
                                return (
                                    <button
                                        key={p.id}
                                        type="button"
                                        onClick={() => toggleSku(p.id)}
                                        className={`rounded-md border px-2.5 py-1 text-[12px] font-medium transition-colors duration-150 ${on ? "border-navy bg-navy text-white" : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted"}`}
                                    >
                                        {p.name}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                )}
                <div className="sm:col-span-4">
                    <button type="button" className={btn.primary} onClick={generate} disabled={busy || form.data.topic.trim() === ""} data-tour="content-generate">
                        <Sparkles /> {busy ? "Agen menulis..." : "Minta draf dari agen"}
                    </button>
                </div>
            </div>
            {err && <p className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-[13px] text-red-700">{err}</p>}

            {form.data.body !== "" && (
                <form
                    className="mt-4 space-y-3 border-t border-border-subtle pt-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post("/agen/konten", {
                            preserveScroll: true,
                            onSuccess: () => form.setData((d) => ({ ...d, title: "", body: "", topic: "" })),
                        });
                    }}
                >
                    <p className="text-[12px] text-text-muted">
                        {form.data.ai_engine === "gemini" ? "Draf dari AI." : "Draf dari template, AI belum diatur atau sedang tidak tersedia."} Silakan edit dulu.
                    </p>
                    <div>
                        <label className={label}>Judul</label>
                        <input className={field} value={form.data.title} onChange={(e) => form.setData("title", e.target.value)} />
                    </div>
                    <div>
                        <label className={label}>Isi</label>
                        <textarea rows={10} className={textareaField} value={form.data.body} onChange={(e) => form.setData("body", e.target.value)} />
                    </div>
                    {Object.values(form.errors).filter(Boolean)[0] && (
                        <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-[13px] text-red-700">
                            {Object.values(form.errors).filter(Boolean)[0]}
                        </p>
                    )}
                    <button type="submit" className={btn.primary} disabled={form.processing}>
                        {form.processing ? "Menyimpan..." : "Simpan sebagai draf"}
                    </button>
                </form>
            )}
        </SectionCard>
    );
}

function BriefCard({ brief, canApprove, platforms }: { brief: Brief; canApprove: boolean; platforms: Record<string, string> }) {
    const [open, setOpen] = useState(false);
    const [when, setWhen] = useState("");
    const [url, setUrl] = useState("");
    const [cardBusy, setCardBusy] = useState(false);
    const advance = (to: string, extra: Record<string, string> = {}) => {
        if (cardBusy) return;
        router.post(`/agen/konten/${brief.id}/status`, { to, ...extra }, {
            preserveScroll: true,
            onStart: () => setCardBusy(true),
            onFinish: () => setCardBusy(false),
        });
    };

    return (
        <li className="rounded-xl border border-border-subtle p-3">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <button type="button" className="min-w-0 text-left" onClick={() => setOpen((v) => !v)}>
                    <p className="font-medium text-text-primary">{brief.title}</p>
                    <p className="mt-0.5 text-[11.5px] text-text-muted">
                        {KIND_TEXT[brief.kind] ?? brief.kind} · {platforms[brief.platform] ?? brief.platform} · PIC {brief.pic ?? "-"}
                        {brief.is_wave ? " · Wave tanpa produk" : brief.products.length > 0 ? ` · ${brief.products.join(", ")}` : ""}
                        {brief.approver ? ` · disetujui ${brief.approver}` : ""}
                        {brief.scheduled_at ? ` · jadwal ${wib(brief.scheduled_at)}` : ""}
                    </p>
                </button>
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="rounded-full bg-surface-muted px-2.5 py-1 text-[11.5px] font-medium">{STATUS.find((s) => s.key === brief.status)?.text}</span>
                    {brief.status === "draf" && canApprove && (
                        <button type="button" disabled={cardBusy} className={btn.secondary} onClick={() => advance("disetujui")}>
                            <Check /> Setujui
                        </button>
                    )}
                    {brief.status === "draf" && !canApprove && <span className="text-[11.5px] text-text-muted">Menunggu persetujuan</span>}
                    {brief.status === "disetujui" && (
                        <>
                            <input type="datetime-local" className={`${field} w-full sm:w-48`} value={when} onChange={(e) => setWhen(e.target.value)} />
                            <button type="button" className={btn.secondary} disabled={!when || cardBusy} onClick={() => advance("terjadwal", { scheduled_at: when })}>
                                Jadwalkan
                            </button>
                        </>
                    )}
                    {brief.status === "terjadwal" && (
                        <>
                            <input className={`${field} w-full sm:w-56`} placeholder="Tautan konten yang sudah tayang" value={url} onChange={(e) => setUrl(e.target.value)} />
                            <button type="button" className={btn.secondary} disabled={!url || cardBusy} onClick={() => advance("tayang", { posted_url: url })}>
                                Tandai tayang
                            </button>
                        </>
                    )}
                    {brief.status === "tayang" && brief.posted_url && (
                        <a className={btn.ghost} href={brief.posted_url} target="_blank" rel="noreferrer">
                            <ExternalLink /> Lihat
                        </a>
                    )}
                    {brief.status !== "tayang" && (
                        <button
                            type="button"
                            disabled={cardBusy}
                            className={btn.ghost}
                            aria-label="Hapus"
                            onClick={() =>
                                confirm("Hapus konten ini?") &&
                                router.delete(`/agen/konten/${brief.id}`, {
                                    preserveScroll: true,
                                    onStart: () => setCardBusy(true),
                                    onFinish: () => setCardBusy(false),
                                })
                            }
                        >
                            <Trash2 />
                        </button>
                    )}
                </div>
            </div>
            {open && <pre className="mt-3 rounded-lg bg-surface-muted/50 p-3 font-sans text-[13px] whitespace-pre-wrap text-text-primary">{brief.body}</pre>}
        </li>
    );
}
