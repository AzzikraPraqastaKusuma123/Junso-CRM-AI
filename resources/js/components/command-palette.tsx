import { router } from "@inertiajs/react";
import {
    Activity,
    AlertTriangle,
    ArrowRight,
    BarChart3,
    Boxes,
    Calculator,
    CalendarDays,
    ClipboardCheck,
    ClipboardList,
    Clock,
    DatabaseBackup,
    FileSpreadsheet,
    Fingerprint,
    Globe,
    KeyRound,
    LayoutGrid,
    Loader2,
    PackageCheck,
    Plus,
    Printer,
    Radio,
    Search,
    Settings,
    ShieldCheck,
    ShoppingBag,
    Sparkles,
    Terminal,
    UserPlus,
    Users,
    Video,
    X,
} from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
import { useGlobalSearch } from "@/components/global-search";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import { safeLocalGet, safeLocalSet } from "@/lib/safe-storage";

type PaletteEntry = {
    id: string;
    group: string;
    title: string;
    subtitle: string;
    href: string;
    keywords?: string;
    icon: React.ComponentType<{ className?: string }>;
};

function quickRoutesForRole(role: string): PaletteEntry[] {
    if (role === "administrator") {
        return [
            {
                id: "nav-admin",
                group: "Navigasi Cepat",
                title: "Beranda Administrator",
                subtitle: "Kontrol sistem, keamanan dan status toko",
                href: "/admin",
                keywords: "home dashboard admin",
                icon: LayoutGrid,
            },
            {
                id: "nav-tokens",
                group: "Navigasi Cepat",
                title: "Monitor Token, AI, Diagnostik dan Backup DB",
                subtitle:
                    "Durasi token OAuth, kuota AI, uji 1-klik, dan backup .sql.gz",
                href: "/admin/tokens",
                keywords: "token ai gemini diagnostik backup database",
                icon: KeyRound,
            },
            {
                id: "nav-alerts",
                group: "Navigasi Cepat",
                title: "Alert Sistem dan Kesehatan API",
                subtitle: "Pantau gangguan API dan webhook real-time",
                href: "/admin/alerts",
                keywords: "error gangguan alert",
                icon: AlertTriangle,
            },
            {
                id: "nav-channels",
                group: "Navigasi Cepat",
                title: "Toko Online: Website, TikTok, Shopee",
                subtitle: "Kelola sambungan OAuth dan sinkronisasi kanal",
                href: "/channels",
                keywords: "tiktok shopee website sync",
                icon: Radio,
            },
            {
                id: "nav-live",
                group: "Navigasi Cepat",
                title: "LIVE dan Konten Video",
                subtitle: "Story LIVE per menit dan performa konten TikTok",
                href: "/live",
                keywords: "live video tiktok konten",
                icon: Video,
            },
            {
                id: "nav-affiliates-admin",
                group: "Navigasi Cepat",
                title: "Data dan Performa Affiliate (Live)",
                subtitle:
                    "Data anggota affiliate dan performa TikTok Shop otomatis real-time",
                href: "/affiliates",
                keywords: "affiliate live performa tiktok shopee kreator",
                icon: UserPlus,
            },
            {
                id: "nav-affiliate-forms-admin",
                group: "Navigasi Cepat",
                title: "Form Affiliate dan Editor Pertanyaan",
                subtitle:
                    "Kelola link publik tanpa navbar, edit pertanyaan, dan kode akses",
                href: "/affiliates/forms",
                keywords: "form affiliate link pertanyaan editor kode",
                icon: FileSpreadsheet,
            },
            {
                id: "nav-affiliate-auto-chat-admin",
                group: "Navigasi Cepat",
                title: "Auto-Chat Kreator TikTok",
                subtitle: "Otomasi pesan outreach dan balasan AI kreator",
                href: "/affiliates/auto-chat",
                keywords: "auto chat kreator affiliate tiktok ai",
                icon: Sparkles,
            },
            {
                id: "nav-inventory",
                group: "Navigasi Cepat",
                title: "Produk, Stok dan Pemetaan SKU",
                subtitle: "Daftar Master SKU dan mapping listing toko",
                href: "/inventory",
                keywords: "sku produk stok mapping",
                icon: Boxes,
            },
            {
                id: "nav-users",
                group: "Navigasi Cepat",
                title: "Akun Tim dan Hak Akses",
                subtitle: "Kelola user, reset sandi, dan izin modul",
                href: "/users",
                keywords: "user password izin akses",
                icon: Users,
            },
            {
                id: "nav-logs",
                group: "Navigasi Cepat",
                title: "Log Sinkronisasi",
                subtitle: "Riwayat panggilan API dan webhook",
                href: "/sync-logs",
                keywords: "log sync webhook",
                icon: Activity,
            },
            {
                id: "nav-run-logs",
                group: "Navigasi Cepat",
                title: "Log Run Aplikasi",
                subtitle:
                    "Console log Laravel, status server, database dan scheduler real-time",
                href: "/admin/run-logs",
                keywords: "log run aplikasi laravel error console terminal server",
                icon: Terminal,
            },
            {
                id: "nav-settings",
                group: "Navigasi Cepat",
                title: "Setelan API, Telegram dan Batas Token AI",
                subtitle: "Kredensial API, notifikasi alert dan batas kuota AI",
                href: "/settings",
                keywords: "pengaturan api key telegram email kuota",
                icon: Settings,
            },
            {
                id: "nav-backups-admin",
                group: "Aksi Cepat Admin",
                title: "Backup Database dan File (.sql / .zip)",
                subtitle: "Buat salinan cadangan data dan pindah hosting",
                href: "/admin/backups",
                keywords: "backup sql zip cadangan database",
                icon: DatabaseBackup,
            },
            {
                id: "nav-absensi-admin",
                group: "Navigasi Cepat",
                title: "Absensi Tim",
                subtitle: "Pantau kehadiran dan aturan absensi",
                href: "/absensi",
                keywords: "absensi hadir izin cuti",
                icon: Fingerprint,
            },
        ];
    }

    const shared: PaletteEntry[] = [
        {
            id: "nav-home",
            group: "Navigasi Cepat",
            title:
                role === "owner"
                    ? "Beranda Owner (Ringkasan)"
                    : "Beranda Karyawan",
            subtitle:
                role === "owner"
                    ? "Omzet, profit, dan performa seluruh kanal"
                    : "Antrean kerja dan packing harian",
            href: role === "owner" ? "/owner" : "/karyawan",
            keywords: "home dashboard ringkasan",
            icon: LayoutGrid,
        },
        {
            id: "nav-absensi",
            group: "Aksi Cepat",
            title:
                role === "owner"
                    ? "Absensi Tim dan Persetujuan Izin"
                    : "Absen Masuk / Pulang dan Teman Kerja",
            subtitle:
                role === "owner"
                    ? "Pantau kehadiran tim hari ini dan setujui pengajuan izin"
                    : "Absensi harian, riwayat bulan ini, dan pengajuan izin",
            href: role === "owner" ? "/absensi?tab=tim" : "/absensi",
            keywords: "absensi absen masuk pulang izin sakit cuti teman kerja",
            icon: Fingerprint,
        },
        {
            id: "nav-orders",
            group: "Navigasi Cepat",
            title: "Pesanan Masuk dan Verifikasi Packing",
            subtitle: "Antrean pesanan, scanner barcode, dan buat resi",
            href: "/orders",
            keywords: "order pesanan resi scan barcode",
            icon: ShoppingBag,
        },
        ...(role === "karyawan"
            ? [
                  {
                      id: "act-scan-packing",
                      group: "Aksi Cepat",
                      title: "Pesanan Siap Kemas dan Scan Barcode",
                      subtitle: "Langsung buka antrean paket siap dikirim",
                      href: "/orders?status=ready_to_ship",
                      keywords: "kemas packing barcode scan siap kirim",
                      icon: PackageCheck,
                  },
                  {
                      id: "act-manual-order",
                      group: "Aksi Cepat",
                      title: "Catat Pesanan Manual Baru",
                      subtitle: "Input pesanan WA atau transaksi langsung",
                      href: "/orders?open=manual",
                      keywords: "manual order catat pesanan baru",
                      icon: Plus,
                  },
                  {
                      id: "act-qc-staff",
                      group: "Aksi Cepat",
                      title: "Antrean QC dan Komplain Pembeli",
                      subtitle: "Periksa paket retur dan tindak lanjut komplain",
                      href: "/agen/qc",
                      keywords: "qc komplain retur paket",
                      icon: ShieldCheck,
                  },
              ]
            : []),
        {
            id: "nav-offline-event",
            group: "Navigasi Cepat",
            title: "Acara Offline / Event Penjualan",
            subtitle:
                "Catat, edit, dan pantau transaksi booth atau acara offline",
            href: "/orders?channel=offline_event",
            keywords: "acara event offline booth pameran edit",
            icon: CalendarDays,
        },
        {
            id: "nav-packing",
            group: "Aksi Cepat",
            title: "Cetak Packing Slip dan Pick List",
            subtitle:
                "Lembar daftar ambil barang dan checklist packing siap cetak",
            href: "/orders/packing-slip?status=ready_to_ship",
            keywords: "cetak print packing slip pick list",
            icon: Printer,
        },
        {
            id: "nav-inventory",
            group: "Navigasi Cepat",
            title: "Stok Gudang, Prediksi Habis dan Mapping SKU",
            subtitle: "Kelola SKU, stok minimum, dan tautan toko online",
            href: "/inventory",
            keywords: "stok gudang sku mapping restock",
            icon: Boxes,
        },
        {
            id: "nav-warehouse",
            group: "Navigasi Cepat",
            title: "Gudang Maklon, PO dan Prediksi Restock",
            subtitle: "Purchase Order maklon, batch BPOM, dan Stock Opname",
            href: "/warehouse",
            keywords: "po maklon batch expired opname restock",
            icon: ClipboardList,
        },
        {
            id: "nav-customers",
            group: "Navigasi Cepat",
            title: "Data Pelanggan dan Antrean Follow-Up WA",
            subtitle: "Profil pelanggan RFM dan sapaan repeat order 30–90 hari",
            href: "/customers",
            keywords: "pelanggan customer rfm whatsapp repeat order",
            icon: Users,
        },
        {
            id: "nav-affiliates",
            group: "Navigasi Cepat",
            title: "Data dan Performa Affiliate (Live)",
            subtitle:
                "Database akun affiliate, umur, TikTok/Shopee dan performa otomatis",
            href: "/affiliates",
            keywords: "affiliate live performa umur tiktok shopee",
            icon: UserPlus,
        },
        {
            id: "nav-affiliate-forms",
            group: "Navigasi Cepat",
            title: "Form Affiliate dan Editor Pertanyaan",
            subtitle:
                "Link pendaftaran publik tanpa navbar dan edit pertanyaan",
            href: "/affiliates/forms",
            keywords: "form affiliate link pertanyaan editor",
            icon: FileSpreadsheet,
        },
        {
            id: "nav-repeat",
            group: "Aksi Cepat",
            title: "Antrean Follow-Up Repeat Order Skincare (WA)",
            subtitle: "Pelanggan 30–90 hari sejak belanja terakhir",
            href: "/customers?segment=repeat_due",
            keywords: "repeat order wa follow up skincare",
            icon: Sparkles,
        },
        {
            id: "nav-live",
            group: "Navigasi Cepat",
            title: "LIVE dan Konten Video",
            subtitle: "Story LIVE per menit dan tonton video TikTok asli",
            href: "/live",
            keywords: "live video tiktok konten",
            icon: Video,
        },
        {
            id: "nav-ai-marketing",
            group: "Navigasi Cepat",
            title: "Tim AI Marketing",
            subtitle:
                "Raka, Cleo, Nara, Tara, Ari menyiapkan ide sampai skrip konten",
            href: "/ai-marketing",
            keywords:
                "tim ai marketing konten skrip ide caption raka cleo nara tara ari not tugas",
            icon: Sparkles,
        },
        {
            id: "nav-analytics",
            group: "Navigasi Cepat",
            title: "Analisis Penjualan",
            subtitle: "Grafik tren penjualan, LIVE, dan konten",
            href: "/sales-analytics",
            keywords: "analisis grafik",
            icon: BarChart3,
        },
        {
            id: "nav-tasks",
            group: "Navigasi Cepat",
            title: "Catatan dan Tugas Harian (NOT)",
            subtitle: "Delegasi kerja tim dan ruang diskusi",
            href: "/tasks",
            keywords: "not tugas task chat",
            icon: ClipboardCheck,
        },
    ];

    if (role === "owner") {
        shared.splice(
            3,
            0,
            {
                id: "nav-finance",
                group: "Keuangan Owner",
                title: "Laporan Keuangan, HPP dan Rekonsiliasi TikTok",
                subtitle:
                    "Laba bersih riil, HPP, biaya iklan, dan statement TikTok",
                href: "/finance",
                keywords: "keuangan profit laba hpp tiktok finance",
                icon: Calculator,
            },
            {
                id: "nav-pdf",
                group: "Keuangan Owner",
                title: "Cetak Laporan Eksekutif (PDF)",
                subtitle: "Laporan siap cetak A4 untuk rapat dan evaluasi",
                href: "/reports/executive-print?period=30d",
                keywords: "pdf cetak laporan eksekutif print",
                icon: Printer,
            },
            {
                id: "nav-accurate",
                group: "Keuangan Owner",
                title: "Laporan Akuntansi",
                subtitle:
                    "Impor faktur dan mutasi bank, lalu baca ringkasan omzet dan biaya",
                href: "/accurate",
                keywords: "accurate akuntansi faktur impor excel analisis ai bank biaya",
                icon: FileSpreadsheet,
            },
            {
                id: "nav-affiliate-auto-chat-owner",
                group: "Navigasi Cepat",
                title: "Auto-Chat Kreator TikTok",
                subtitle: "Otomasi pesan outreach dan balasan AI kreator",
                href: "/affiliates/auto-chat",
                keywords: "auto chat kreator affiliate tiktok ai",
                icon: Sparkles,
            },
            {
                id: "nav-website-owner",
                group: "Kontrol Owner",
                title: "Admin Website junso.id",
                subtitle: "Kelola produk website, voucher, member, dan pesanan web",
                href: "/website-admin",
                keywords: "website junso produk voucher member banner",
                icon: Globe,
            },
            {
                id: "nav-vip-owner",
                group: "Aksi Cepat",
                title: "Persetujuan Member VIP Menunggu",
                subtitle: "Tinjau dan setujui pendaftar VIP terbaru",
                href: "/customers?membership=pending",
                keywords: "vip persetujuan member pelanggan",
                icon: Users,
            },
            {
                id: "nav-audit",
                group: "Keuangan Owner",
                title: "Riwayat Keamanan Login Tim",
                subtitle: "Riwayat masuk dan aktivitas keamanan akun",
                href: "/owner/audit",
                keywords: "audit login keamanan",
                icon: ShieldCheck,
            },
        );
    }

    return shared;
}

export function CommandPalette({
    open,
    role,
    onClose,
}: {
    open: boolean;
    role: string;
    onClose: () => void;
}) {
    const recentKey = `junso_cmd_recent_${role}`;
    const [query, setQuery] = useState("");
    const [activeIdx, setActiveIdx] = useState(0);
    const [recentQueries, setRecentQueries] = useState<string[]>(() => {
        const raw = safeLocalGet(recentKey);
        if (!raw) return [];
        try {
            const parsed = JSON.parse(raw);
            return Array.isArray(parsed)
                ? parsed.filter((v): v is string => typeof v === "string").slice(0, 4)
                : [];
        } catch {
            return [];
        }
    });
    const inputRef = useRef<HTMLInputElement | null>(null);
    const liveSearch = useGlobalSearch(open ? query : "");

    const rememberQuery = (term: string) => {
        const clean = term.trim();
        if (clean.length < 2) return;
        setRecentQueries((prev) => {
            const next = [clean, ...prev.filter((q) => q.toLowerCase() !== clean.toLowerCase())].slice(0, 4);
            safeLocalSet(recentKey, JSON.stringify(next));
            return next;
        });
    };

    useEffect(() => {
        if (open) {
            setQuery("");
            setActiveIdx(0);
            window.setTimeout(() => inputRef.current?.focus(), 20);
        }
    }, [open]);

    const entries = useMemo(() => {
        const q = query.trim().toLowerCase();
        const routes = quickRoutesForRole(role).filter((r) => {
            if (!q) return true;
            const hay =
                `${r.title} ${r.subtitle} ${r.keywords ?? ""} ${r.href}`.toLowerCase();
            return hay.includes(q);
        });

        const searchEntries: PaletteEntry[] = liveSearch.groups.flatMap((g) =>
            g.items.map((it, i) => ({
                id: `sr-${g.key}-${i}-${it.href}`,
                group: `Hasil ${g.label}`,
                title: it.title,
                subtitle: it.subtitle,
                href: it.href,
                icon: Search,
            })),
        );

        return [...routes.slice(0, q ? 5 : 10), ...searchEntries];
    }, [query, role, liveSearch.groups]);

    useEffect(() => {
        setActiveIdx(0);
    }, [query, entries.length]);

    useModalBehavior(open, onClose);

    if (!open) {
        return null;
    }

    const go = (href: string) => {
        if (query.trim().length >= 2) {
            rememberQuery(query);
        }
        onClose();
        router.visit(href);
    };

    const handleKeyDown = (e: React.KeyboardEvent) => {
        if (e.key === "Escape") {
            e.preventDefault();
            onClose();
            return;
        }
        if (e.key === "ArrowDown") {
            e.preventDefault();
            setActiveIdx((i) =>
                entries.length === 0 ? 0 : (i + 1) % entries.length,
            );
        } else if (e.key === "ArrowUp") {
            e.preventDefault();
            setActiveIdx((i) =>
                entries.length === 0
                    ? 0
                    : (i - 1 + entries.length) % entries.length,
            );
        } else if (e.key === "Enter" && entries[activeIdx]) {
            e.preventDefault();
            go(entries[activeIdx].href);
        }
    };

    // Kelompokkan agar rapi per kategori.
    const grouped: Array<{
        group: string;
        items: Array<PaletteEntry & { flatIdx: number }>;
    }> = [];
    entries.forEach((entry, idx) => {
        let bucket = grouped.find((g) => g.group === entry.group);
        if (!bucket) {
            bucket = { group: entry.group, items: [] };
            grouped.push(bucket);
        }
        bucket.items.push({ ...entry, flatIdx: idx });
    });

    return (
        <div
            className="fixed inset-0 z-50 flex items-start justify-center bg-slate-950/45 p-3 pt-[8vh] sm:p-4 sm:pt-[12vh]"
            onClick={onClose}
            onKeyDown={handleKeyDown}
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-label="Navigasi dan Pencarian Cepat"
                onClick={(e) => e.stopPropagation()}
                className="flex max-h-[78dvh] w-full max-w-xl flex-col overflow-hidden rounded-[12px] border border-border-subtle bg-surface shadow-xl"
            >
                <div className="flex items-center gap-2.5 border-b border-border-subtle px-4 py-3">
                    <Search className="h-4 w-4 shrink-0 text-text-muted" />
                    <input
                        ref={inputRef}
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={
                            role === "administrator"
                                ? "Cari menu, setelan API, produk, atau log sinkron..."
                                : "Cari menu, aksi cepat, nomor pesanan, SKU, atau nama pelanggan..."
                        }
                        className="min-w-0 flex-1 bg-transparent text-sm text-text-primary outline-none placeholder:text-text-muted focus-visible:shadow-none"
                    />
                    {liveSearch.loading && (
                        <Loader2 className="h-4 w-4 shrink-0 animate-spin text-navy" />
                    )}
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup pencarian cepat"
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <div className="flex-1 overflow-y-auto p-2">
                    {query.trim() === "" && recentQueries.length > 0 && (
                        <div className="mb-2 border-b border-border-subtle px-2.5 pt-1 pb-2.5">
                            <p className="mb-1.5 flex items-center gap-1 text-[10px] font-semibold tracking-wider text-text-muted uppercase">
                                <Clock className="h-3 w-3" />
                                Baru Dicari
                            </p>
                            <div className="flex flex-wrap gap-1.5">
                                {recentQueries.map((term) => (
                                    <button
                                        key={term}
                                        type="button"
                                        onClick={() => setQuery(term)}
                                        className="rounded-md border border-border-subtle bg-surface-muted/60 px-2.5 py-1 text-[11.5px] font-medium text-text-primary transition-colors hover:border-navy/35 hover:bg-surface-muted"
                                    >
                                        {term}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}
                    {entries.length === 0 ? (
                        <p className="px-4 py-8 text-center text-xs text-text-muted">
                            Tidak ditemukan menu atau data untuk “{query}”.
                        </p>
                    ) : (
                        grouped.map((g) => (
                            <div key={g.group} className="mb-2 last:mb-0">
                                <p className="px-2.5 py-1 text-[10px] font-semibold tracking-wider text-text-muted uppercase">
                                    {g.group}
                                </p>
                                <div className="space-y-0.5">
                                    {g.items.map((item) => {
                                        const Icon = item.icon;
                                        const active =
                                            item.flatIdx === activeIdx;
                                        return (
                                            <button
                                                key={item.id}
                                                type="button"
                                                onMouseEnter={() =>
                                                    setActiveIdx(item.flatIdx)
                                                }
                                                onClick={() => go(item.href)}
                                                className={`flex min-h-[42px] w-full items-center justify-between gap-3 rounded-xl px-3 py-2 text-left transition-colors ${
                                                    active
                                                        ? "bg-navy text-white"
                                                        : "text-text-primary hover:bg-surface-muted"
                                                }`}
                                            >
                                                <div className="flex min-w-0 items-center gap-2.5">
                                                    <Icon
                                                        className={`h-4 w-4 shrink-0 ${active ? "text-white" : "text-navy"}`}
                                                    />
                                                    <div className="min-w-0">
                                                        <p className="truncate text-[13px] font-semibold">
                                                            {item.title}
                                                        </p>
                                                        <p
                                                            className={`truncate text-[11px] ${active ? "text-white/80" : "text-text-muted"}`}
                                                        >
                                                            {item.subtitle}
                                                        </p>
                                                    </div>
                                                </div>
                                                <ArrowRight
                                                    className={`h-3.5 w-3.5 shrink-0 ${active ? "text-white" : "text-text-muted/60"}`}
                                                />
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                        ))
                    )}
                </div>

                <div className="hidden items-center justify-between border-t border-border-subtle bg-surface-muted/40 px-4 py-2 text-[11px] text-text-muted sm:flex">
                    <span>
                        Gunakan <kbd className="font-mono font-semibold">↑</kbd>{" "}
                        <kbd className="font-mono font-semibold">↓</kbd> untuk
                        pilih ·{" "}
                        <kbd className="font-mono font-semibold">Enter</kbd>{" "}
                        buka
                    </span>
                    <span>
                        <kbd className="font-mono font-semibold">Esc</kbd> tutup
                    </span>
                </div>
            </div>
        </div>
    );
}
