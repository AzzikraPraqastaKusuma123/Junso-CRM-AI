import { AlertTriangle } from "lucide-react";

export type SchedulerHealth = {
    known: boolean;
    partial: boolean;
    hours_24: number;
    last_heartbeat: string | null;
    missed: string[];
};

/**
 * Peringatan besar di Beranda Administrator saat Cron Job hosting tidak berjalan setiap menit,
 * lengkap dengan daftar tugas otomatis yang tertinggal.
 */
export function SchedulerHealthBanner({
    health,
}: {
    health?: SchedulerHealth | null;
}) {
    if (!health || (!health.partial && health.missed.length === 0)) {
        return null;
    }

    const last = health.last_heartbeat
        ? new Date(health.last_heartbeat).toLocaleString("id-ID", {
              day: "numeric",
              month: "short",
              hour: "2-digit",
              minute: "2-digit",
          })
        : "belum pernah";

    return (
        <section
            role="alert"
            className="rounded-[10px] border border-red-200 bg-red-50 p-4 text-red-900 sm:p-5"
        >
            <div className="flex items-start gap-3">
                <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0 text-red-600" />
                <div className="min-w-0 space-y-1.5 text-[13px]">
                    <p className="text-[14.5px] font-semibold">
                        {health.partial
                            ? `Cron Job hanya berjalan ${health.hours_24} dari 24 jam terakhir`
                            : "Ada tugas otomatis yang tertinggal"}
                    </p>
                    <p>
                        Detak terakhir {last}. Posting terjadwal, sinkron toko,
                        backup, dan laporan hanya jalan saat Cron Job hidup.
                        Tugas harian yang terlewat disusulkan otomatis begitu
                        cron hidup lagi, tetapi laporan sore tidak bisa
                        disusulkan keesokan harinya.
                    </p>
                    {health.missed.length > 0 && (
                        <p>
                            <span className="font-semibold">Tertinggal:</span>{" "}
                            {health.missed.join(", ")}.
                        </p>
                    )}
                    <p className="font-medium">
                        Perbaikan: buka hPanel, Tingkat lanjut, Cron Job, lalu
                        ubah kelima kolom waktu cron Laravel menjadi tanda
                        bintang supaya berjalan setiap menit.
                    </p>
                </div>
            </div>
        </section>
    );
}
