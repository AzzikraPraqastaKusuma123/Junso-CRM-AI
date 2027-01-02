import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    FileSpreadsheet,
    History,
    Sparkles,
    TriangleAlert,
    Upload,
} from "lucide-react";
import { useState } from "react";
import { AccurateApiPanel } from "@/components/accurate-api-panel";
import { useAccess } from "@/components/activity-feed";
import { RichMessage } from "@/components/not/rich-message";
import { SidePanel } from "@/components/side-panel";
import { PageHeader, SectionCard } from "@/components/ui";
import { formatDateTime, formatRupiah } from "@/lib/format";
import type { SharedProps } from "@/types";

type Facts = {
    periode: string;
    dari: string | null;
    sampai: string;
    faktur_pertama: string | null;
    faktur_terakhir: string | null;
    jumlah_faktur: number;
    omzet: number;
    rata_rata_per_faktur: number;
    total_pcs: number;
    jumlah_pelanggan: number;
    per_bulan: Array<{
        bulan: string;
        faktur: number;
        omzet: number;
        pcs: number;
    }>;
    produk_teratas: Array<{
        produk: string;
        sku: string | null;
        pcs: number;
        omzet: number;
        faktur: number;
    }>;
    pelanggan_teratas: Array<{ nama: string; faktur: number; omzet: number }>;
    per_kanal: Array<{ kanal: string; faktur: number; omzet: number }>;
    biaya_bank: Array<{ kategori: string; transaksi: number; jumlah: number }>;
    total_biaya_bank: number;
    rasio_biaya_terhadap_omzet: number | null;
    margin_kotor_persen: number | null;
    cakupan_hpp_persen: number;
    stok_menipis: Array<{
        produk: string;
        sku: string;
        stok: number;
        batas_minimum: number;
    }>;
};

type Insight = {
    id: number;
    period_label: string;
    content: string;
    model: string | null;
    created_at: string | null;
    creator: string | null;
    facts: { jumlah_faktur: number; omzet: number };
};

type PageProps = SharedProps & {
    period: string;
    periods: Array<{ value: string; label: string }>;
    facts: Facts;
    aiReady: boolean;
    canImport: boolean;
    insight: Insight | null;
    history: Array<{
        id: number;
        period_label: string;
        created_at: string | null;
        creator: string | null;
    }>;
};

const MONTHS = [
    "Jan",
    "Feb",
    "Mar",
    "Apr",
    "Mei",
    "Jun",
    "Jul",
    "Agu",
    "Sep",
    "Okt",
    "Nov",
    "Des",
];

const monthLabel = (ym: string) => {
    const [y, m] = ym.split("-");

    return `${MONTHS[Number(m) - 1] ?? m} ${y}`;
};

const num = (n: number) => new Intl.NumberFormat("id-ID").format(n);

const dateLabel = (d: string | null) =>
    d
        ? new Intl.DateTimeFormat("id-ID", {
              day: "numeric",
              month: "short",
              year: "numeric",
          }).format(new Date(`${d}T12:00:00`))
        : "-";

export default function AccurateIndex() {
    const { period, periods, facts, aiReady, insight, history } =
        usePage<PageProps>().props;
    const { guard } = useAccess();
    const [showImport, setShowImport] = useState(false);
    const [analyzing, setAnalyzing] = useState(false);

    const hasData = facts.jumlah_faktur > 0 || facts.total_biaya_bank > 0;
    const maxMonth = Math.max(1, ...facts.per_bulan.map((m) => m.omzet));

    const analyze = () => {
        setAnalyzing(true);
        router.post(
            "/accurate/analyze",
            { period },
            {
                preserveScroll: true,
                onFinish: () => setAnalyzing(false),
            },
        );
    };

    return (
        <>
            <Head title="Accurate dan Analisis AI" />

            <div className="space-y-3.5">
                <PageHeader
                    title="Accurate dan Analisis AI"
                    description="Impor file Excel dari Accurate Online untuk dibaca otomatis."
                    actions={
                        <>
                            <button
                                type="button"
                                onClick={() =>
                                    guard("products.edit", () =>
                                        setShowImport(true),
                                    )
                                }
                                className="inline-flex h-9 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13px] font-medium text-text-primary hover:border-navy hover:text-navy"
                            >
                                <Upload className="h-3.5 w-3.5" />
                                Impor file Accurate
                            </button>
                            <button
                                type="button"
                                disabled={!aiReady || !hasData || analyzing}
                                onClick={analyze}
                                title={
                                    !aiReady
                                        ? "Layanan AI belum diaktifkan Administrator"
                                        : !hasData
                                          ? "Belum ada data Accurate di periode ini"
                                          : undefined
                                }
                                className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-50 sm:h-9"
                            >
                                <Sparkles className="h-4 w-4" />
                                {analyzing
                                    ? "AI sedang membaca data..."
                                    : "Analisis dengan AI"}
                            </button>
                        </>
                    }
                />

                <div
                    className="no-scrollbar -mx-3 flex gap-1.5 overflow-x-auto px-3 sm:mx-0 sm:flex-wrap sm:px-0 *:shrink-0"
                    role="tablist"
                    aria-label="Periode"
                >
                    {periods.map((p) => (
                        <Link
                            key={p.value}
                            href={`/accurate?period=${p.value}`}
                            preserveScroll
                            role="tab"
                            aria-selected={p.value === period}
                            className={`rounded-full border px-3 py-1.5 text-xs font-semibold ${
                                p.value === period
                                    ? "border-navy bg-navy text-white"
                                    : "border-border-subtle bg-surface text-text-primary hover:border-navy"
                            }`}
                        >
                            {p.label}
                        </Link>
                    ))}
                </div>

                <div className="junso-kpi-grid grid grid-cols-2 gap-2.5 md:grid-cols-3 xl:grid-cols-5 [&>*:last-child]:col-span-2 md:[&>*:last-child]:col-span-1">
                    <Kpi label="Faktur" value={num(facts.jumlah_faktur)} />
                    <Kpi
                        label="Omzet faktur"
                        value={formatRupiah(facts.omzet)}
                    />
                    <Kpi
                        label="Rata-rata per faktur"
                        value={formatRupiah(facts.rata_rata_per_faktur)}
                    />
                    <Kpi
                        label="Pelanggan"
                        value={num(facts.jumlah_pelanggan)}
                        hint={`${num(facts.total_pcs)} pcs terjual`}
                    />
                    <Kpi
                        label="Biaya dari histori bank"
                        value={formatRupiah(facts.total_biaya_bank)}
                        hint={
                            facts.rasio_biaya_terhadap_omzet !== null
                                ? `${facts.rasio_biaya_terhadap_omzet}% dari omzet`
                                : undefined
                        }
                    />
                </div>

                {facts.faktur_pertama ? (
                    <p className="text-xs text-text-muted">
                        Faktur di periode ini: {dateLabel(facts.faktur_pertama)}{" "}
                        sampai {dateLabel(facts.faktur_terakhir)}.
                    </p>
                ) : null}

                {!hasData ? (
                    <section className="rounded-[10px] border border-dashed border-border-subtle bg-surface p-6 text-center">
                        <FileSpreadsheet className="mx-auto h-8 w-8 text-text-muted" />
                        <p className="mt-2 text-sm font-semibold text-text-primary">
                            Belum ada data Accurate di periode ini
                        </p>
                        <p className="mx-auto mt-1 max-w-md text-xs text-text-muted">
                            Klik Impor file Accurate lalu unggah Faktur
                            Penjualan, Penjualan Pelanggan per Barang, atau
                            Histori Bank. Setelah itu AI bisa menganalisisnya.
                        </p>
                    </section>
                ) : null}

                <AccurateApiPanel />

                <div className="grid grid-cols-1 gap-3.5 xl:grid-cols-[minmax(0,1fr)_18rem]">
                    <SectionCard
                        title="Analisis AI"
                        subtitle={
                            insight
                                ? `${insight.period_label} · ${formatDateTime(insight.created_at)}${insight.creator ? ` · diminta ${insight.creator}` : ""}`
                                : "Belum ada analisis. Pilih periode lalu klik Analisis dengan AI."
                        }
                    >
                        {!aiReady ? (
                            <p className="mb-3 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                                <TriangleAlert className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                AI belum diatur. Minta Administrator mengaktifkan
                                layanan AI di pengaturan sistem.
                            </p>
                        ) : null}
                        {insight ? (
                            <div className="rounded-xl bg-surface-muted/40 p-4">
                                <RichMessage
                                    text={insight.content}
                                    collapseAfter={0}
                                    showVideos={false}
                                />
                                <p className="mt-3 text-[11px] text-text-muted">
                                    Dihitung dari{" "}
                                    {num(insight.facts.jumlah_faktur)} faktur
                                    senilai {formatRupiah(insight.facts.omzet)}.
                                    AI hanya menerima angka ringkasan, nama
                                    produk, dan nama pelanggan, tanpa nomor HP
                                    atau alamat.
                                </p>
                            </div>
                        ) : (
                            <p className="rounded-xl border border-dashed border-border-subtle px-3 py-6 text-center text-xs text-text-muted">
                                Hasil analisis akan muncul di sini dan tersimpan
                                untuk dibuka lagi.
                            </p>
                        )}
                    </SectionCard>

                    <SectionCard title="Riwayat analisis">
                        {history.length === 0 ? (
                            <p className="text-xs text-text-muted">
                                Belum ada riwayat.
                            </p>
                        ) : (
                            <ul className="space-y-1">
                                {history.map((h) => (
                                    <li key={h.id}>
                                        <Link
                                            href={`/accurate?period=${period}&insight=${h.id}`}
                                            preserveScroll
                                            className={`flex items-start gap-2 rounded-lg px-2 py-1.5 text-xs hover:bg-surface-muted ${
                                                insight?.id === h.id
                                                    ? "bg-surface-muted font-semibold"
                                                    : ""
                                            }`}
                                        >
                                            <History className="mt-0.5 h-3.5 w-3.5 shrink-0 text-text-muted" />
                                            <span>
                                                <span className="block text-text-primary">
                                                    {h.period_label}
                                                </span>
                                                <span className="text-[11px] text-text-muted">
                                                    {formatDateTime(
                                                        h.created_at,
                                                    )}
                                                </span>
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </SectionCard>
                </div>

                {hasData ? (
                    <div className="grid grid-cols-1 gap-3.5 xl:grid-cols-2">
                        <SectionCard
                            title="Omzet faktur per bulan"
                            subtitle="Dari Faktur Penjualan Accurate"
                        >
                            {facts.per_bulan.length === 0 ? (
                                <p className="text-xs text-text-muted">
                                    Belum ada faktur.
                                </p>
                            ) : (
                                <ul className="space-y-2">
                                    {facts.per_bulan.map((m) => (
                                        <li
                                            key={m.bulan}
                                            className="grid grid-cols-[4.5rem_minmax(0,1fr)_auto] items-center gap-3 text-xs"
                                        >
                                            <span className="font-medium text-text-primary">
                                                {monthLabel(m.bulan)}
                                            </span>
                                            <span
                                                className="h-2 rounded-full bg-border-subtle/60"
                                                aria-hidden
                                            >
                                                <span
                                                    className="block h-2 rounded-full bg-navy"
                                                    style={{
                                                        width: `${Math.max(2, (m.omzet / maxMonth) * 100)}%`,
                                                    }}
                                                />
                                            </span>
                                            <span className="text-right text-text-primary tabular-nums">
                                                {formatRupiah(m.omzet)}
                                                <span className="block text-[10px] text-text-muted">
                                                    {m.faktur} faktur · {m.pcs}{" "}
                                                    pcs
                                                </span>
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </SectionCard>

                        <SectionCard title="Produk teratas">
                            <Table
                                head={["Produk", "Pcs", "Omzet"]}
                                rows={facts.produk_teratas.map((p) => [
                                    <span key="n">
                                        <span className="block truncate font-medium text-text-primary">
                                            {p.produk}
                                        </span>
                                        <span className="font-mono text-[10px] text-text-muted">
                                            {p.sku}
                                        </span>
                                    </span>,
                                    num(p.pcs),
                                    formatRupiah(p.omzet),
                                ])}
                            />
                        </SectionCard>

                        <SectionCard title="Pelanggan teratas">
                            <Table
                                head={["Pelanggan", "Faktur", "Omzet"]}
                                rows={facts.pelanggan_teratas.map((c) => [
                                    <span
                                        key="n"
                                        className="block truncate font-medium text-text-primary"
                                    >
                                        {c.nama}
                                    </span>,
                                    num(c.faktur),
                                    formatRupiah(c.omzet),
                                ])}
                            />
                        </SectionCard>

                        <SectionCard
                            title="Biaya dan margin"
                            subtitle="Biaya dari Histori Bank Accurate"
                        >
                            <Table
                                head={["Kategori", "Transaksi", "Jumlah"]}
                                rows={facts.biaya_bank.map((b) => [
                                    <span
                                        key="n"
                                        className="font-medium text-text-primary"
                                    >
                                        {b.kategori}
                                    </span>,
                                    num(b.transaksi),
                                    formatRupiah(b.jumlah),
                                ])}
                                empty="Belum ada Histori Bank yang diimpor."
                            />
                            <p className="mt-3 text-xs text-text-muted">
                                {facts.margin_kotor_persen !== null ? (
                                    <>
                                        Perkiraan margin kotor:{" "}
                                        <strong className="text-text-primary">
                                            {facts.margin_kotor_persen}%
                                        </strong>
                                        , dihitung dari HPP yang terisi untuk{" "}
                                        {facts.cakupan_hpp_persen}% omzet.
                                    </>
                                ) : (
                                    <>
                                        Margin belum bisa dihitung karena HPP
                                        baru terisi untuk{" "}
                                        {facts.cakupan_hpp_persen}% omzet. Isi
                                        HPP produk di menu Keuangan.
                                    </>
                                )}
                            </p>
                        </SectionCard>

                        {facts.stok_menipis.length > 0 ? (
                            <SectionCard
                                title="Produk laku dengan stok menipis"
                                className="xl:col-span-2"
                            >
                                <Table
                                    head={["Produk", "Stok", "Batas minimum"]}
                                    rows={facts.stok_menipis.map((s) => [
                                        <span
                                            key="n"
                                            className="font-medium text-text-primary"
                                        >
                                            {s.produk}
                                        </span>,
                                        num(s.stok),
                                        num(s.batas_minimum),
                                    ])}
                                />
                            </SectionCard>
                        ) : null}
                    </div>
                ) : null}
            </div>

            {showImport && (
                <ImportAccuratePanel onClose={() => setShowImport(false)} />
            )}
        </>
    );
}

function Kpi({
    label,
    value,
    hint,
}: {
    label: string;
    value: string;
    hint?: string;
}) {
    return (
        <div className="min-w-0 rounded-xl border border-border-subtle bg-surface p-3 shadow-xs">
            <p className="text-[11px] font-semibold text-text-muted">{label}</p>
            <p className="mt-1 break-words text-[15px] font-bold text-text-primary tabular-nums sm:text-base">
                {value}
            </p>
            {hint ? (
                <p className="text-[11px] text-text-muted">{hint}</p>
            ) : null}
        </div>
    );
}

function Table({
    head,
    rows,
    empty = "Belum ada data.",
}: {
    head: string[];
    rows: Array<Array<React.ReactNode>>;
    empty?: string;
}) {
    if (rows.length === 0) {
        return <p className="text-xs text-text-muted">{empty}</p>;
    }

    return (
        <div className="overflow-x-auto rounded-[10px] border border-border-subtle">
            <table className="w-full text-[13px]">
                <thead className="border-b border-border-subtle bg-surface-muted/70 text-[12px] text-text-muted">
                    <tr>
                        {head.map((h, i) => (
                            <th
                                key={h}
                                className={`px-3.5 py-2.5 font-medium ${i === 0 ? "text-left" : "text-right"}`}
                            >
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-border-subtle">
                    {rows.map((r, ri) => (
                        <tr key={ri} className="hover:bg-surface-muted/40">
                            {r.map((cell, ci) => (
                                <td
                                    key={ci}
                                    className={`px-3.5 py-2.5 ${ci === 0 ? "max-w-[16rem]" : "text-right tabular-nums"}`}
                                >
                                    {cell}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function ImportAccuratePanel({ onClose }: { onClose: () => void }) {
    const form = useForm<{ csv_file: File | null }>({ csv_file: null });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post("/inventory/import-accurate", {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <SidePanel
            title="Impor file Accurate"
            description="Jenis file dikenali otomatis. Faktur yang sudah diimpor dilewati."
            onClose={onClose}
        >
            <form onSubmit={submit} className="space-y-4">
                <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs text-text-primary">
                    <p className="font-semibold">File yang bisa diunggah</p>
                    <ul className="mt-1.5 list-disc space-y-1 pl-4 text-text-muted">
                        <li>
                            <strong className="text-text-primary">
                                Faktur Penjualan
                            </strong>
                            : dicatat sebagai pesanan dan memotong stok gudang.
                        </li>
                        <li>
                            <strong className="text-text-primary">
                                Penjualan Pelanggan per Barang
                            </strong>
                            : rekap per periode, tanpa menghitung ulang faktur
                            yang sudah ada.
                        </li>
                        <li>
                            <strong className="text-text-primary">
                                Histori Bank
                            </strong>
                            : pengeluaran dicatat sebagai biaya.
                        </li>
                        <li>
                            <strong className="text-text-primary">
                                Daftar Barang dan Jasa
                            </strong>
                            : memperbarui data produk dan stok.
                        </li>
                    </ul>
                </div>

                <label className="block">
                    <span className="mb-1 block text-xs font-semibold text-text-primary">
                        File Excel dari Accurate
                    </span>
                    <input
                        type="file"
                        accept=".xlsx,.csv,.txt"
                        required
                        onChange={(e) =>
                            form.setData(
                                "csv_file",
                                e.target.files?.[0] ?? null,
                            )
                        }
                        className="block w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-navy file:px-3 file:py-1.5 file:text-[14px] sm:text-[13px] file:font-semibold file:text-white"
                    />
                    <span className="mt-1 block text-[11px] text-text-muted">
                        Unggah file mentah hasil ekspor Accurate, tanpa diedit.
                        Maksimal 10 MB.
                    </span>
                </label>

                {form.errors.csv_file ? (
                    <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                        {form.errors.csv_file}
                    </p>
                ) : null}

                <div className="flex justify-end gap-2 border-t border-border-subtle pt-3">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-sm font-semibold text-text-muted hover:text-text-primary"
                    >
                        Tutup
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing || !form.data.csv_file}
                        className="rounded-xl bg-navy px-5 py-2 text-sm font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? "Mengimpor..." : "Impor sekarang"}
                    </button>
                </div>
            </form>
        </SidePanel>
    );
}
