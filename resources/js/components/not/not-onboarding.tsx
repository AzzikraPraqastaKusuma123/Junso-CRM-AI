import {
    CalendarRange,
    CheckCircle2,
    MessageSquare,
    PlayCircle,
    StickyNote,
    X,
} from "lucide-react";
import { useEffect, useState } from "react";
import type { ComponentType } from "react";

const STORAGE_KEY = "junso.not.guide.v1";

export const OPEN_NOT_GUIDE_EVENT = "junso:open-not-guide";

type Step = {
    icon: ComponentType<{ className?: string }>;
    title: string;
    body: string;
    tips: string[];
};

const STEPS: Step[] = [
    {
        icon: MessageSquare,
        title: "Satu NOT, satu ruang chat",
        body: "Setiap tugas atau catatan punya ruang chat sendiri. Pilih NOT di daftar kiri untuk membaca arahan dan membalas.",
        tips: [
            "Tombol Buat tugas untuk membuat NOT baru",
            "Kirim foto bukti lewat Kamera atau File",
            "Tekan Selesai saat pekerjaan sudah beres",
        ],
    },
    {
        icon: PlayCircle,
        title: "Kirim link video langsung",
        body: "Tempel link TikTok, YouTube, Instagram Reels, atau Google Drive di kolom chat. Videonya tampil di chat dan bisa ditonton tanpa pindah aplikasi.",
        tips: [
            "Link pendek vt.tiktok.com juga bisa",
            "Tekan tombol putar untuk menonton",
            "Buka di aplikasi aslinya lewat tautan di bawah video",
        ],
    },
    {
        icon: StickyNote,
        title: "Simpan yang penting ke Note",
        body: "Aktifkan tombol Note sebelum mengirim pesan. Pesan itu masuk ke tab Note, dikelompokkan per tanggal, jadi arahan penting tidak tenggelam di chat.",
        tips: [
            "Tab Note ada di atas daftar NOT",
            "Klik Buka chat untuk melihat percakapan aslinya",
            "Tandai bendera untuk keputusan penting",
        ],
    },
    {
        icon: CalendarRange,
        title: "Not Timeline terpadu",
        body: "Tab Not Timeline menyatukan kotak 7 hari dengan garis waktu Gantt, lengkap dengan Tugas NOT, Jadwal LIVE, Jadwal Konten, Upload Meta dan TikTok, Asisten Junso, serta Masalah Teknis.",
        tips: [
            "Pilih mode Gabung, Kotak 7 Hari, atau Timeline di pojok kanan atas",
            "Gunakan filter cepat untuk fokus ke LIVE, Konten, Upload, atau Tugas",
            "Owner dan staf berizin dapat menambah jadwal serta jam kerja langsung",
        ],
    },
];

export function useNotOnboarding(): [boolean, () => void, () => void] {
    const [open, setOpen] = useState(false);

    useEffect(() => {
        try {
            if (window.localStorage.getItem(STORAGE_KEY) !== "done") {
                setOpen(true);
            }
        } catch {
            // Penyimpanan diblokir browser: panduan tetap bisa dibuka manual.
        }
    }, []);

    useEffect(() => {
        const onOpen = () => setOpen(true);
        window.addEventListener(OPEN_NOT_GUIDE_EVENT, onOpen);
        return () => window.removeEventListener(OPEN_NOT_GUIDE_EVENT, onOpen);
    }, []);

    const close = () => {
        setOpen(false);
        try {
            window.localStorage.setItem(STORAGE_KEY, "done");
        } catch {
            // abaikan
        }
    };

    return [open, () => setOpen(true), close];
}

export function NotOnboarding({ onClose }: { onClose: () => void }) {
    const [index, setIndex] = useState(0);
    const step = STEPS[index];
    const Icon = step.icon;
    const last = index === STEPS.length - 1;

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === "Escape") onClose();
            if (e.key === "ArrowRight" && !last) setIndex((i) => i + 1);
            if (e.key === "ArrowLeft" && index > 0) setIndex((i) => i - 1);
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [index, last, onClose]);

    return (
        <div
            className="fixed inset-0 z-[60] flex items-end justify-center bg-slate-950/45 sm:items-center sm:p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="not-guide-title"
        >
            <div className="fixed inset-0" onClick={onClose} />
            <div className="relative z-10 flex max-h-[90dvh] w-full max-w-md flex-col overflow-hidden rounded-t-[12px] border border-border-subtle bg-surface shadow-xl sm:rounded-[12px]">
                <div className="flex shrink-0 items-center justify-between px-5 pt-4">
                    <span className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                        Panduan NOT · {index + 1} dari {STEPS.length}
                    </span>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup panduan"
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <div className="min-h-0 flex-1 overflow-y-auto px-5 pt-3 pb-5">
                    <span className="flex h-11 w-11 items-center justify-center rounded-[10px] bg-navy text-white">
                        <Icon className="h-5 w-5" />
                    </span>
                    <h2
                        id="not-guide-title"
                        className="mt-3 text-lg font-semibold text-text-primary"
                    >
                        {step.title}
                    </h2>
                    <p className="mt-1.5 text-sm leading-relaxed text-text-muted">
                        {step.body}
                    </p>
                    <ul className="mt-3 space-y-1.5">
                        {step.tips.map((t) => (
                            <li
                                key={t}
                                className="flex items-start gap-2 text-[13px] text-text-primary"
                            >
                                <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" />
                                {t}
                            </li>
                        ))}
                    </ul>
                </div>

                <div className="flex items-center justify-between gap-3 border-t border-border-subtle bg-surface-muted/40 px-5 py-3">
                    <div className="flex gap-1.5" aria-hidden="true">
                        {STEPS.map((_, i) => (
                            <span
                                key={i}
                                className={`h-1.5 rounded-full transition-all ${
                                    i === index
                                        ? "w-5 bg-navy"
                                        : "w-1.5 bg-border-subtle"
                                }`}
                            />
                        ))}
                    </div>
                    <div className="flex gap-2">
                        {index > 0 ? (
                            <button
                                type="button"
                                onClick={() => setIndex((i) => i - 1)}
                                className="h-9 rounded-lg border border-border-subtle bg-surface px-3.5 text-xs font-semibold text-text-primary"
                            >
                                Kembali
                            </button>
                        ) : (
                            <button
                                type="button"
                                onClick={onClose}
                                className="h-9 rounded-lg px-3 text-xs font-semibold text-text-muted hover:text-text-primary"
                            >
                                Lewati
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={() =>
                                last ? onClose() : setIndex((i) => i + 1)
                            }
                            className="h-9 rounded-lg bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover"
                        >
                            {last ? "Mulai pakai" : "Lanjut"}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}
