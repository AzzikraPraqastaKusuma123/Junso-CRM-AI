import { Link } from "@inertiajs/react";
import { ChevronRight, Fingerprint } from "lucide-react";
import { useEffect, useState } from "react";

type Summary = {
    required: boolean;
    workday?: boolean;
    holiday?: string | null;
    leave?: string | null;
    schedule?: { start: string; end: string };
    record?: {
        status: string;
        status_label: string;
        late_minutes: number;
        check_in: string | null;
        check_out: string | null;
        review_status: string;
    } | null;
};

/** Kartu cepat Absen Masuk dan Pulang di Beranda. Tidak tampil untuk akun yang tidak wajib absen. */
export function AttendanceQuickCard() {
    const [data, setData] = useState<Summary | null>(null);

    useEffect(() => {
        let alive = true;
        fetch("/absensi/ringkas", {
            credentials: "same-origin",
            headers: { Accept: "application/json" },
        })
            .then((r) => (r.ok ? r.json() : null))
            .then((d: Summary | null) => alive && setData(d))
            .catch(() => undefined);
        return () => {
            alive = false;
        };
    }, []);

    if (!data?.required) return null;
    const r = data.record ?? null;

    let title = "Belum absen masuk";
    let hint = `Batas jam masuk ${data.schedule?.start ?? "09:00"} WIB. Ketuk untuk absen.`;
    let tone = "border-amber-200 bg-amber-50/70";
    if (data.leave) {
        title = `Hari ini ${data.leave}`;
        hint = "Pengajuan sudah disetujui, tidak perlu absen.";
        tone = "border-sky-200 bg-sky-50/70";
    } else if (r?.check_out) {
        title = "Absen hari ini lengkap";
        hint = `Masuk ${r.check_in?.slice(0, 5)} · Pulang ${r.check_out.slice(0, 5)} WIB`;
        tone = "border-emerald-200 bg-emerald-50/70";
    } else if (r?.check_in) {
        title =
            r.status === "late"
                ? `Masuk ${r.check_in.slice(0, 5)} · Terlambat ${r.late_minutes} menit`
                : `Masuk ${r.check_in.slice(0, 5)} · Tepat waktu`;
        hint = `Jangan lupa absen pulang setelah ${data.schedule?.end ?? "17:00"} WIB.${r.review_status === "pending" ? " Absen menunggu dicek Owner." : ""}`;
        tone =
            r.status === "late"
                ? "border-rose-200 bg-rose-50/70"
                : "border-emerald-200 bg-emerald-50/70";
    } else if (r) {
        title = r.status_label;
        hint = "Tercatat untuk hari ini.";
        tone = "border-slate-200 bg-slate-50";
    } else if (!data.workday) {
        title = data.holiday
            ? `Libur: ${data.holiday}`
            : "Hari ini bukan hari kerja";
        hint = "Absen tetap bisa dipakai bila Anda masuk.";
        tone = "border-sky-200 bg-sky-50/70";
    }

    return (
        <Link
            href="/absensi"
            className={`flex items-center gap-3 rounded-[10px] border px-4 py-3 transition-colors hover:brightness-[0.98] ${tone}`}
        >
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-white text-navy ring-1 ring-black/5">
                <Fingerprint className="h-5 w-5" />
            </span>
            <span className="min-w-0 flex-1">
                <span className="block text-[14px] font-semibold text-text-primary">
                    {title}
                </span>
                <span className="block text-[12.5px] text-text-secondary">
                    {hint}
                </span>
            </span>
            <ChevronRight className="h-5 w-5 shrink-0 text-text-muted" />
        </Link>
    );
}
