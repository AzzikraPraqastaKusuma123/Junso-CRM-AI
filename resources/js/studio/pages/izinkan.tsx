import { Head, useForm } from "@inertiajs/react";
import {
    Check,
    Clapperboard,
    FolderOpen,
    LoaderCircle,
    Lock,
    Plug,
    ShieldCheck,
    TriangleAlert,
    X,
} from "lucide-react";

type Pending = {
    rid: string;
    client: string;
    host: string;
    user: string;
    email: string;
};

const CAN = [
    {
        icon: FolderOpen,
        text: "Membaca produk CRM dan fakta produk, tanpa HPP",
    },
    {
        icon: Clapperboard,
        text: "Membaca skrip Tim AI dan membuat proyek video",
    },
    { icon: Check, text: "Melihat proyek video milik Anda" },
];

const CANNOT = [
    "Menayangkan atau mengunggah video",
    "Membaca data pelanggan dan HPP",
    "Mengubah stok, harga, atau pesanan",
];

/**
 * Halaman Izinkan saat Claude menyambung lewat tombol Connect.
 * Berdiri sendiri tanpa menu Studio, jadi tetap bisa dibuka dari HP.
 */
export default function Izinkan({
    request,
    error,
}: {
    request: Pending | null;
    error: string | null;
}) {
    const form = useForm({ rid: request?.rid ?? "", decision: "" });

    const decide = (decision: "izinkan" | "tolak") => {
        form.transform((d) => ({ ...d, decision }));
        form.post("/studio/oauth/authorize");
    };

    return (
        <div className="relative flex min-h-full items-center justify-center overflow-y-auto bg-ink p-4 sm:p-8">
            <Head title="Izinkan Claude" />
            <span
                aria-hidden
                className="studio-grid pointer-events-none absolute inset-0"
            />
            <span
                aria-hidden
                className="pointer-events-none absolute top-0 left-1/2 h-80 w-[44rem] -translate-x-1/2 rounded-full bg-violet-500/10 blur-[100px]"
            />

            <div className="studio-pop relative w-full max-w-md overflow-hidden rounded-2xl border border-white/10 bg-panel shadow-[0_40px_100px_-30px_rgba(0,0,0,0.95)]">
                <div className="flex items-center justify-center gap-3 border-b border-white/[0.06] px-6 pt-7 pb-6">
                    <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-linear-to-br from-violet-400/30 to-violet-600/20 text-violet-200 ring-1 ring-violet-300/30">
                        <Plug className="h-6 w-6" />
                    </span>
                    <span className="flex gap-1">
                        <span className="h-1 w-1 rounded-full bg-white/30" />
                        <span className="h-1 w-1 rounded-full bg-white/50" />
                        <span className="h-1 w-1 rounded-full bg-white/30" />
                    </span>
                    <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-linear-to-br from-[#ffd27a] via-brand to-[#d98e1c] text-navy shadow-[0_8px_22px_-8px_rgba(242,181,68,0.8)]">
                        <Clapperboard className="h-6 w-6" />
                    </span>
                </div>

                {request ? (
                    <>
                        <div className="px-6 pt-5">
                            <h1 className="text-center text-lg font-semibold tracking-tight">
                                Izinkan Claude tersambung ke Studio Editor AI?
                            </h1>
                            <p className="mt-1.5 text-center text-[13px] leading-relaxed text-muted">
                                <b className="text-white/90">
                                    {request.client}
                                </b>{" "}
                                dari{" "}
                                <b className="text-white/90">{request.host}</b>{" "}
                                meminta akses atas nama akun CRM Anda.
                            </p>
                            <div className="mt-4 flex items-center gap-3 rounded-lg border border-white/10 bg-white/[0.03] px-3 py-2.5">
                                <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-navy text-[11px] font-bold text-brand ring-1 ring-white/10">
                                    {request.user
                                        .split(/\s+/)
                                        .slice(0, 2)
                                        .map((w) => w[0]?.toUpperCase())
                                        .join("")}
                                </span>
                                <span className="min-w-0 leading-tight">
                                    <span className="block truncate text-[13px] font-medium">
                                        {request.user}
                                    </span>
                                    <span className="block truncate text-[11px] text-muted">
                                        {request.email}
                                    </span>
                                </span>
                            </div>
                        </div>

                        <div className="grid gap-4 px-6 py-5">
                            <div>
                                <p className="text-[11px] font-semibold tracking-wider text-muted uppercase">
                                    Claude bisa
                                </p>
                                <ul className="mt-2 space-y-2">
                                    {CAN.map(({ icon: Icon, text }) => (
                                        <li
                                            key={text}
                                            className="flex items-start gap-2.5 text-[13px]"
                                        >
                                            <Icon className="mt-0.5 h-4 w-4 shrink-0 text-emerald-400" />
                                            <span className="text-white/85">
                                                {text}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                            <div>
                                <p className="text-[11px] font-semibold tracking-wider text-muted uppercase">
                                    Claude tidak bisa
                                </p>
                                <ul className="mt-2 space-y-2">
                                    {CANNOT.map((text) => (
                                        <li
                                            key={text}
                                            className="flex items-start gap-2.5 text-[13px]"
                                        >
                                            <X className="mt-0.5 h-4 w-4 shrink-0 text-red-300" />
                                            <span className="text-white/70">
                                                {text}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </div>

                        <div className="border-t border-white/[0.06] bg-black/20 px-6 py-4">
                            <div className="flex gap-2">
                                <button
                                    type="button"
                                    disabled={form.processing}
                                    onClick={() => decide("tolak")}
                                    className="h-11 flex-1 rounded-lg border border-white/10 bg-white/[0.04] text-sm font-medium transition-colors hover:bg-white/[0.08] disabled:opacity-60"
                                >
                                    Tolak
                                </button>
                                <button
                                    type="button"
                                    autoFocus
                                    disabled={form.processing}
                                    onClick={() => decide("izinkan")}
                                    className="inline-flex h-11 flex-[1.4] items-center justify-center gap-2 rounded-lg bg-brand text-sm font-semibold text-navy shadow-[0_8px_24px_-10px_rgba(242,181,68,0.8),inset_0_1px_0_rgba(255,255,255,0.35)] transition-colors hover:bg-brand-hover disabled:opacity-60"
                                >
                                    {form.processing ? (
                                        <LoaderCircle className="h-4 w-4 animate-spin" />
                                    ) : (
                                        <ShieldCheck className="h-4 w-4" />
                                    )}
                                    Izinkan
                                </button>
                            </div>
                            <p className="mt-3 flex items-center justify-center gap-1.5 text-center text-[11px] text-muted">
                                <Lock className="h-3 w-3" /> Bisa diputus kapan
                                saja di Studio, menu Sambungkan Claude.
                            </p>
                        </div>
                    </>
                ) : (
                    <div className="px-6 py-7 text-center">
                        <span className="mx-auto flex h-11 w-11 items-center justify-center rounded-full bg-amber-400/10 text-amber-300">
                            <TriangleAlert className="h-5 w-5" />
                        </span>
                        <h1 className="mt-4 text-base font-semibold">
                            Sambungan belum bisa dilanjutkan
                        </h1>
                        <p className="mt-1.5 text-[13px] leading-relaxed text-muted">
                            {error ??
                                "Permintaan sambungan tidak dikenali. Klik Connect lagi di Claude."}
                        </p>
                        <a
                            href="/studio/claude"
                            className="mt-5 inline-flex h-10 items-center justify-center rounded-lg border border-white/10 px-4 text-[13px] font-medium hover:bg-white/[0.06]"
                        >
                            Buka petunjuk Sambungkan Claude
                        </a>
                    </div>
                )}
            </div>
        </div>
    );
}
