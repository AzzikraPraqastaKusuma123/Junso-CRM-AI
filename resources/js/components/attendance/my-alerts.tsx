import { AlertTriangle, BellRing, Radio } from "lucide-react";
import type { MeData } from "@/components/attendance/types";

/**
 * Tanda untuk karyawan di Absen Saya:
 * - Merah menyala bila sudah lewat jam peringatan, misalnya 09.30, dan belum absen masuk.
 * - Tanda lokasi kerja sedang dibagikan ke Owner sampai absen pulang.
 * - Peringatan telat lebih dari batas bulan ini.
 */
export function MyAlerts({
    me,
    canCheckIn,
}: {
    me: MeData;
    canCheckIn: boolean;
}) {
    return (
        <>
            {canCheckIn && me.alert === "late_missing" && (
                <div
                    role="alert"
                    className="relative overflow-hidden rounded-[12px] border-2 border-rose-500 bg-rose-600 px-4 py-3.5 text-white shadow-[0_0_24px_rgba(244,63,94,0.55)]"
                >
                    <span
                        aria-hidden
                        className="pointer-events-none absolute inset-0 animate-pulse bg-rose-500/40 motion-reduce:animate-none"
                    />
                    <div className="relative flex items-start gap-3">
                        <span className="relative mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-white/20">
                            <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-white/40 motion-reduce:animate-none" />
                            <BellRing className="relative h-4.5 w-4.5" />
                        </span>
                        <div className="min-w-0">
                            <p className="text-[14.5px] font-bold">
                                Sudah lewat {me.alert_at} WIB, Anda belum absen
                                masuk
                            </p>
                            <p className="mt-0.5 text-[13px] leading-relaxed text-white/90">
                                Jam masuk {me.schedule.start} WIB, jadi Anda
                                sudah terlambat. Tekan Absen Masuk sekarang
                                supaya telat tidak makin panjang.
                            </p>
                        </div>
                    </div>
                </div>
            )}

            {me.live && (
                <p className="flex items-start gap-2 rounded-[10px] border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-[12.5px] leading-relaxed text-emerald-900">
                    <Radio className="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" />
                    <span>
                        Lokasi kerja Anda dibagikan ke Owner sampai Anda absen
                        pulang, lalu berhenti sendiri. Di aplikasi Android
                        terbaru, lokasi tetap terkirim saat layar terkunci
                        dengan notifikasi di HP.
                    </span>
                </p>
            )}

            {me.warnings.length > 0 && (
                <div className="rounded-[10px] border border-rose-200 bg-rose-50 px-4 py-3">
                    <p className="flex items-center gap-2 text-[13.5px] font-semibold text-rose-800">
                        <AlertTriangle className="h-4 w-4" />
                        Peringatan telat bulan ini
                    </p>
                    <ul className="mt-1.5 space-y-1 text-[12.5px] text-rose-900">
                        {me.warnings.map((w) => (
                            <li key={w.id}>
                                Telat ke-{w.count}, batas {w.threshold} kali.
                                Total {w.total_minutes} menit.
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </>
    );
}
