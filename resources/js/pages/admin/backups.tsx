import { Head, router, usePage } from "@inertiajs/react";
import {
    Archive,
    CalendarClock,
    Database,
    Download,
    FileCode2,
    Loader2,
    ShieldCheck,
    Trash2,
} from "lucide-react";
import { useState } from "react";
import { useConfirmDialog } from "@/components/confirm-dialog";
import { PageHeader, SectionCard, btn } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import type { SharedProps } from "@/types";

type BackupItem = {
    filename: string;
    size_bytes: number;
    created_at: string;
    type: "database" | "sql" | "lengkap";
};

type Props = SharedProps & {
    backups: BackupItem[];
    schedule: string;
    keepDays: number;
};

function formatSize(bytes: number): string {
    if (bytes >= 1048576) {
        return `${(bytes / 1048576).toLocaleString("id-ID", { maximumFractionDigits: 2 })} MB`;
    }

    return `${(bytes / 1024).toLocaleString("id-ID", { maximumFractionDigits: 1 })} KB`;
}

const HOSTING_STEPS = [
    "Klik Backup Lengkap, lalu unduh file ZIP-nya.",
    "Di hosting, buat database MySQL kosong dan impor file .sql.gz dari folder database di dalam ZIP lewat phpMyAdmin.",
    "Salin isi folder files/private ke storage/app/private di hosting.",
    "Isi .env hosting dengan APP_KEY yang sama persis dengan server ini, lalu jalankan php artisan migrate --force.",
];

export default function AdminBackupsPage() {
    const { backups, schedule, keepDays } = usePage<Props>().props;
    const [busy, setBusy] = useState<"database" | "sql" | "lengkap" | null>(
        null,
    );
    const [deletingFile, setDeletingFile] = useState<string | null>(null);
    const confirmDialog = useConfirmDialog();
    const latest = backups[0] ?? null;

    const create = (type: "database" | "sql" | "lengkap") => {
        setBusy(type);
        router.post(
            "/admin/backups",
            { type },
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    const remove = async (filename: string) => {
        if (deletingFile !== null) return;
        const ok = await confirmDialog.ask({
            title: "Hapus File Backup",
            message: `File ${filename} akan dihapus permanen dari server. Pastikan Anda sudah mengunduh salinannya jika masih diperlukan.`,
            confirmLabel: "Hapus File",
            danger: true,
        });
        if (!ok) return;
        router.delete(`/admin/backups/${encodeURIComponent(filename)}`, {
            preserveScroll: true,
            onStart: () => setDeletingFile(filename),
            onFinish: () => setDeletingFile(null),
        });
    };

    return (
        <>
            <Head title="Backup Data" />
            {confirmDialog.dialog}

            <div className="space-y-4">
                <PageHeader
                    context="Administrator"
                    title="Backup Data"
                    description="Salinan database dan file unggahan untuk cadangan dan pindah hosting."
                />

                <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                    <div className="rounded-[10px] border border-border-subtle bg-surface p-4 shadow-xs">
                        <div className="flex items-center gap-2 text-[12px] font-semibold text-text-muted">
                            <ShieldCheck className="h-4 w-4 text-emerald-600" />
                            Backup terakhir
                        </div>
                        <p className="mt-2 text-[15px] font-semibold text-text-primary">
                            {latest
                                ? formatDateTime(latest.created_at)
                                : "Belum ada"}
                        </p>
                        <p className="mt-0.5 text-[12px] text-text-muted">
                            {latest
                                ? `${latest.type === "lengkap" ? "Backup lengkap" : latest.type === "sql" ? "Backup SQL" : "Database"}, ${formatSize(latest.size_bytes)}`
                                : "Buat backup pertama sekarang."}
                        </p>
                    </div>
                    <div className="rounded-[10px] border border-border-subtle bg-surface p-4 shadow-xs">
                        <div className="flex items-center gap-2 text-[12px] font-semibold text-text-muted">
                            <CalendarClock className="h-4 w-4 text-navy" />
                            Backup otomatis
                        </div>
                        <p className="mt-2 text-[15px] font-semibold text-text-primary">
                            {schedule}
                        </p>
                        <p className="mt-0.5 text-[12px] text-text-muted">
                            File disimpan {keepDays} hari, lalu dihapus
                            otomatis.
                        </p>
                    </div>
                    <div className="rounded-[10px] border border-border-subtle bg-surface p-4 shadow-xs">
                        <div className="flex items-center gap-2 text-[12px] font-semibold text-text-muted">
                            <Archive className="h-4 w-4 text-navy" />
                            File tersimpan
                        </div>
                        <p className="mt-2 text-[15px] font-semibold text-text-primary">
                            {backups.length} file
                        </p>
                        <p className="mt-0.5 text-[12px] text-text-muted">
                            Unduh dan simpan juga di luar server.
                        </p>
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                    <SectionCard
                        title="Backup SQL Polos (.sql)"
                        subtitle="Seluruh tabel dan data dalam file .sql, siap impor di phpMyAdmin."
                    >
                        <button
                            type="button"
                            disabled={busy !== null}
                            onClick={() => create("sql")}
                            className={btn.secondary}
                        >
                            {busy === "sql" ? (
                                <Loader2 className="animate-spin" />
                            ) : (
                                <FileCode2 />
                            )}
                            {busy === "sql"
                                ? "Membuat SQL..."
                                : "Buat Backup SQL (.sql)"}
                        </button>
                    </SectionCard>
                    <SectionCard
                        title="Backup Database (.sql.gz)"
                        subtitle="Semua tabel dan data terkompresi .sql.gz untuk salinan harian."
                    >
                        <button
                            type="button"
                            disabled={busy !== null}
                            onClick={() => create("database")}
                            className={btn.secondary}
                        >
                            {busy === "database" ? (
                                <Loader2 className="animate-spin" />
                            ) : (
                                <Database />
                            )}
                            {busy === "database"
                                ? "Membuat backup..."
                                : "Buat Backup Terkompresi"}
                        </button>
                    </SectionCard>
                    <SectionCard
                        title="Backup Lengkap (.zip)"
                        subtitle="Database, foto profil, lampiran NOT, dan file asisten dalam satu ZIP."
                    >
                        <button
                            type="button"
                            disabled={busy !== null}
                            onClick={() => create("lengkap")}
                            className={btn.primary}
                        >
                            {busy === "lengkap" ? (
                                <Loader2 className="animate-spin" />
                            ) : (
                                <Archive />
                            )}
                            {busy === "lengkap"
                                ? "Menyiapkan ZIP..."
                                : "Buat Backup Lengkap"}
                        </button>
                    </SectionCard>
                </div>

                <SectionCard
                    title="Daftar File Backup"
                    subtitle="File terbaru di atas. Unduh untuk disimpan di Google Drive atau flashdisk."
                >
                    {backups.length === 0 ? (
                        <p className="rounded-xl bg-surface-muted/60 px-4 py-6 text-center text-[13px] text-text-muted">
                            Belum ada file backup.
                        </p>
                    ) : (
                        <ul className="divide-y divide-border-subtle overflow-hidden rounded-xl border border-border-subtle">
                            {backups.map((b) => (
                                <li
                                    key={b.filename}
                                    className="flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="flex min-w-0 flex-1 items-center gap-3">
                                        <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface-muted text-text-secondary">
                                            {b.type === "lengkap" ? (
                                                <Archive className="h-4 w-4" />
                                            ) : b.type === "sql" ? (
                                                <FileCode2 className="h-4 w-4" />
                                            ) : (
                                                <Database className="h-4 w-4" />
                                            )}
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate font-mono text-[12.5px] font-semibold text-text-primary">
                                                {b.filename}
                                            </p>
                                            <p className="mt-0.5 text-[11.5px] text-text-muted">
                                                {b.type === "lengkap"
                                                    ? "Backup lengkap"
                                                    : b.type === "sql"
                                                      ? "Database SQL"
                                                      : "Database terkompresi"}{" "}
                                                · {formatSize(b.size_bytes)} ·{" "}
                                                {formatDateTime(b.created_at)}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="flex shrink-0 flex-wrap items-center gap-2">
                                        <a
                                            href={`/admin/backups/${encodeURIComponent(b.filename)}`}
                                            className={btn.secondary}
                                        >
                                            <Download />
                                            Unduh
                                        </a>
                                        <button
                                            type="button"
                                            disabled={deletingFile === b.filename}
                                            onClick={() => remove(b.filename)}
                                            className={btn.danger}
                                            aria-label={`Hapus ${b.filename}`}
                                        >
                                            <Trash2 />
                                        </button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </SectionCard>

                <SectionCard
                    title="Pindah ke Hosting tanpa Kehilangan Data"
                    subtitle="Ikuti urutan ini. Data sudah diuji bisa dipulihkan utuh."
                >
                    <ol className="space-y-2">
                        {HOSTING_STEPS.map((step, i) => (
                            <li
                                key={step}
                                className="flex gap-3 text-[13px] leading-relaxed text-text-primary"
                            >
                                <span className="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-md bg-navy text-[11px] font-semibold text-white">
                                    {i + 1}
                                </span>
                                {step}
                            </li>
                        ))}
                    </ol>
                </SectionCard>
            </div>
        </>
    );
}
