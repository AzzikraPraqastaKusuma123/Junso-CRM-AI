import { Head, router, useForm } from "@inertiajs/react";
import { Download, FileUp, Sparkles } from "lucide-react";
import { useState } from "react";
import {
    AccessNotice,
    AgentMenu,
    NotAvailable,
    field,
    fileField,
    label,
    postJson,
} from "@/components/agents/agent-shell";
import { openAssistantPanel } from "@/components/assistant-blocks";
import { PageHeader, SectionCard, btn } from "@/components/ui";
import type { SharedProps } from "@/types";

type Row = {
    channel: string;
    channel_label: string;
    product: string;
    impressions: number | null;
    clicks: number | null;
    orders_paid: number | null;
    orders_completed: number | null;
    crm_paid: number;
    crm_completed: number;
    ctr: number | null;
    conversion: number | null;
    match: string;
    obstacle: string;
    test: string;
};

type Summary = { engine: string; summary: string; obstacle: string; test: string };

type Props = SharedProps & {
    filters: { from: string; to: string; channel: string };
    channels: Record<string, string>;
    rows: Row[];
    imports: { channel: string; from: string; to: string; total: number }[];
};

const num = (v: number | null) =>
    v === null ? <NotAvailable /> : v.toLocaleString("id-ID");

const matchTone: Record<string, string> = {
    cocok: "bg-emerald-50 text-emerald-700",
    selisih: "bg-red-50 text-red-700",
    "hanya seller center": "bg-sky-50 text-sky-700",
    "belum tersedia": "bg-surface-muted text-text-muted",
};

export default function MarketplaceAgent({ filters, channels, rows, imports }: Props) {
    const [f, setF] = useState(filters);
    const [summary, setSummary] = useState<Summary | null>(null);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState("");
    const [showImport, setShowImport] = useState(false);
    const query = new URLSearchParams(f).toString();

    const apply = () =>
        router.get("/agen/marketplace", f, { preserveState: true, preserveScroll: true });

    const ask = async () => {
        setBusy(true);
        setErr("");
        try {
            setSummary(await postJson<Summary>("/agen/marketplace/summary", f));
        } catch (e) {
            setErr((e as Error).message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <Head title="Analisis Marketplace" />
            <div className="space-y-5">
                <PageHeader
                    context="Agen AI SOP"
                    title="Analisis Marketplace"
                    description="Untuk Neneng dan Owner. Data Seller Center per produk dan periode dicocokkan dengan pesanan di CRM, lalu agen memberi satu hambatan dan satu saran uji per produk."
                    actions={
                        <>
                            <button
                                type="button"
                                className={btn.secondary}
                                onClick={() =>
                                    openAssistantPanel({
                                        expand: true,
                                        prompt: "Bandingkan TikTok Shop vs Shopee dan funnel Seller Center beserta diagram",
                                    })
                                }
                            >
                                <Sparkles /> Bedah di Asisten AI
                            </button>
                            <button
                                type="button"
                                className={btn.secondary}
                                onClick={() => setShowImport((v) => !v)}
                                data-tour="mp-import"
                            >
                                <FileUp /> Unggah Seller Center
                            </button>
                            <a
                                className={btn.secondary}
                                href={`/agen/marketplace/report?${query}`}
                                data-tour="mp-report"
                            >
                                <Download /> Unduh laporan
                            </a>
                        </>
                    }
                />
                <AgentMenu active="/agen/marketplace" />
                <AccessNotice />

                {showImport && (
                    <ImportForm channels={channels} onDone={() => setShowImport(false)} />
                )}

                <SectionCard
                    title="Periode dan toko"
                    subtitle="Angka yang tidak ada di ekspor ditandai belum tersedia, tidak pernah dianggap nol."
                >
                    <div className="flex flex-wrap items-end gap-3" data-tour="mp-filters">
                        <div>
                            <label className={label}>Dari</label>
                            <input
                                type="date"
                                className={field}
                                value={f.from}
                                onChange={(e) => setF({ ...f, from: e.target.value })}
                            />
                        </div>
                        <div>
                            <label className={label}>Sampai</label>
                            <input
                                type="date"
                                className={field}
                                value={f.to}
                                onChange={(e) => setF({ ...f, to: e.target.value })}
                            />
                        </div>
                        <div>
                            <label className={label}>Toko</label>
                            <select
                                className={field}
                                value={f.channel}
                                onChange={(e) => setF({ ...f, channel: e.target.value })}
                            >
                                <option value="">Semua</option>
                                {Object.entries(channels).map(([k, v]) => (
                                    <option key={k} value={k}>
                                        {v}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <button type="button" className={btn.primary} onClick={apply}>
                            Tampilkan
                        </button>
                        <button
                            type="button"
                            className={btn.secondary}
                            onClick={ask}
                            disabled={busy}
                            data-tour="mp-ai"
                        >
                            <Sparkles /> {busy ? "Agen membaca data..." : "Minta ringkasan agen"}
                        </button>
                    </div>
                    {imports.length > 0 && (
                        <p className="mt-3 text-[12px] text-text-muted">
                            Unggahan terakhir:{" "}
                            {imports
                                .map((i) => `${i.channel} ${i.from} sampai ${i.to}, ${i.total} produk`)
                                .join(" · ")}
                        </p>
                    )}
                </SectionCard>

                {err && (
                    <p className="rounded-lg bg-red-50 px-3 py-2 text-[13px] text-red-700">{err}</p>
                )}
                {summary && (
                    <SectionCard
                        title="Ringkasan agen"
                        subtitle={
                            summary.engine === "gemini"
                                ? "Dibuat AI dari angka di tabel. Cek ulang sebelum diputuskan."
                                : "Dibuat dari aturan, AI belum diatur atau sedang tidak tersedia."
                        }
                    >
                        <div className="grid gap-3 md:grid-cols-3">
                            <Box title="Ringkasan" text={summary.summary} />
                            <Box title="Satu hambatan" text={summary.obstacle} tone="warn" />
                            <Box title="Satu saran uji" text={summary.test} tone="good" />
                        </div>
                    </SectionCard>
                )}

                <SectionCard
                    title={`Per produk (${rows.length})`}
                    subtitle="Klik, pesanan dibayar, dan pesanan selesai dari Seller Center. Kolom CRM untuk pencocokan."
                >
                    {rows.length === 0 ? (
                        <p className="py-6 text-center text-[13px] text-text-muted">
                            Belum ada data untuk periode ini. Unggah ekspor Seller Center dulu.
                        </p>
                    ) : (
                        <>
                        {/* HP: daftar kartu per produk agar Hambatan dan Saran Uji terbaca tanpa geser jauh */}
                        <ul className="space-y-2.5 md:hidden">
                            {rows.map((r, i) => (
                                <li
                                    key={i}
                                    className="rounded-[10px] border border-border-subtle p-3 text-[12.5px]"
                                >
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <div className="min-w-0 flex-1">
                                            <p className="font-semibold text-text-primary">
                                                {r.product}
                                            </p>
                                            <p className="mt-0.5 text-[11.5px] text-text-muted">
                                                {r.channel_label}
                                                {r.ctr !== null && ` · CTR ${r.ctr}%`}
                                                {r.conversion !== null && ` · konversi ${r.conversion}%`}
                                            </p>
                                        </div>
                                        <span className={`shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium ${matchTone[r.match] ?? ""}`}>
                                            {r.match}
                                        </span>
                                    </div>
                                    <dl className="mt-2.5 grid grid-cols-2 gap-2 rounded-lg bg-surface-muted/60 p-2 text-[11.5px] tabular-nums">
                                        <div>
                                            <dt className="text-text-muted">Klik</dt>
                                            <dd className="font-semibold text-text-primary">{num(r.clicks)}</dd>
                                        </div>
                                        <div>
                                            <dt className="text-text-muted">Dibayar / Selesai</dt>
                                            <dd className="font-semibold text-text-primary">{num(r.orders_paid)} / {num(r.orders_completed)}</dd>
                                        </div>
                                        <div className="col-span-2">
                                            <dt className="text-text-muted">CRM (Dibayar/Selesai)</dt>
                                            <dd className="font-semibold text-text-primary">{r.crm_paid}/{r.crm_completed}</dd>
                                        </div>
                                    </dl>
                                    {r.obstacle && (
                                        <p className="mt-2 rounded-lg border border-amber-200 bg-amber-50/70 px-2.5 py-1.5 text-[12px] text-amber-900">
                                            <span className="font-semibold">Hambatan:</span> {r.obstacle}
                                        </p>
                                    )}
                                    {r.test && (
                                        <p className="mt-1.5 rounded-lg border border-emerald-200 bg-emerald-50/70 px-2.5 py-1.5 text-[12px] text-emerald-900">
                                            <span className="font-semibold">Saran uji:</span> {r.test}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ul>

                        <div className="-mx-4 hidden overflow-x-auto sm:mx-0 md:block" data-tour="mp-table">
                            <table className="w-full min-w-[960px] text-[12.5px]">
                                <thead className="text-left text-[11.5px] text-text-muted">
                                    <tr className="border-b border-border-subtle">
                                        <th className="px-3 py-2">Produk</th>
                                        <th className="px-2 py-2 text-right">Klik</th>
                                        <th className="px-2 py-2 text-right">Dibayar</th>
                                        <th className="px-2 py-2 text-right">Selesai</th>
                                        <th className="px-2 py-2 text-right">CRM</th>
                                        <th className="px-2 py-2">Cocok</th>
                                        <th className="px-3 py-2">Hambatan</th>
                                        <th className="px-3 py-2">Saran uji</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((r, i) => (
                                        <tr key={i} className="border-b border-border-subtle/60 align-top">
                                            <td className="px-3 py-2.5">
                                                <p className="font-medium text-text-primary">{r.product}</p>
                                                <p className="text-[11.5px] text-text-muted">
                                                    {r.channel_label}
                                                    {r.ctr !== null && ` · CTR ${r.ctr}%`}
                                                    {r.conversion !== null && ` · konversi ${r.conversion}%`}
                                                </p>
                                            </td>
                                            <td className="px-2 py-2.5 text-right tabular-nums">{num(r.clicks)}</td>
                                            <td className="px-2 py-2.5 text-right tabular-nums">{num(r.orders_paid)}</td>
                                            <td className="px-2 py-2.5 text-right tabular-nums">{num(r.orders_completed)}</td>
                                            <td className="px-2 py-2.5 text-right tabular-nums">
                                                {r.crm_paid}/{r.crm_completed}
                                            </td>
                                            <td className="px-2 py-2.5">
                                                <span className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${matchTone[r.match] ?? ""}`}>
                                                    {r.match}
                                                </span>
                                            </td>
                                            <td className="px-3 py-2.5 text-amber-800">{r.obstacle}</td>
                                            <td className="px-3 py-2.5 text-emerald-800">{r.test}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        </>
                    )}
                </SectionCard>
            </div>
        </>
    );
}

function Box({ title, text, tone }: { title: string; text: string; tone?: "warn" | "good" }) {
    const cls =
        tone === "warn"
            ? "border-amber-200 bg-amber-50/60"
            : tone === "good"
              ? "border-emerald-200 bg-emerald-50/60"
              : "border-border-subtle bg-surface-muted/40";
    return (
        <div className={`rounded-xl border p-3 ${cls}`}>
            <p className="text-[11.5px] font-semibold text-text-muted">{title}</p>
            <p className="mt-1 text-[13px] leading-relaxed text-text-primary">{text}</p>
        </div>
    );
}

function ImportForm({ channels, onDone }: { channels: Record<string, string>; onDone: () => void }) {
    const today = new Date().toISOString().slice(0, 10);
    const form = useForm<{ file: File | null; channel: string; from: string; to: string }>({
        file: null,
        channel: "tiktok",
        from: today,
        to: today,
    });

    return (
        <SectionCard
            title="Unggah ekspor Seller Center"
            subtitle="CSV atau Excel dari halaman Analisis Produk. Kolom yang dikenali: Nama Produk, ID Produk, Impresi, Klik, Pesanan Dibayar, Pesanan Selesai, Unit Terjual, GMV."
            action={
                <a className={btn.ghost} href="/agen/marketplace/template">
                    <Download /> Contoh format
                </a>
            }
        >
            <form
                className="grid gap-3 sm:grid-cols-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post("/agen/marketplace/import", {
                        forceFormData: true,
                        onSuccess: onDone,
                    });
                }}
            >
                <div className="sm:col-span-4">
                    <label className={label}>File</label>
                    <input
                        type="file"
                        accept=".csv,.xlsx"
                        className={fileField}
                        onChange={(e) => form.setData("file", e.target.files?.[0] ?? null)}
                    />
                    {form.errors.file && <p className="mt-1 text-xs text-red-600">{form.errors.file}</p>}
                </div>
                <div>
                    <label className={label}>Toko</label>
                    <select className={field} value={form.data.channel} onChange={(e) => form.setData("channel", e.target.value)}>
                        {Object.entries(channels).map(([k, v]) => (
                            <option key={k} value={k}>
                                {v}
                            </option>
                        ))}
                    </select>
                </div>
                <div>
                    <label className={label}>Periode dari</label>
                    <input type="date" className={field} value={form.data.from} onChange={(e) => form.setData("from", e.target.value)} />
                </div>
                <div>
                    <label className={label}>Sampai</label>
                    <input type="date" className={field} value={form.data.to} onChange={(e) => form.setData("to", e.target.value)} />
                    {form.errors.to && <p className="mt-1 text-xs text-red-600">{form.errors.to}</p>}
                </div>
                <div className="flex items-end">
                    <button type="submit" className={btn.primary} disabled={form.processing || !form.data.file}>
                        {form.processing ? "Mengunggah..." : "Simpan data"}
                    </button>
                </div>
            </form>
        </SectionCard>
    );
}
