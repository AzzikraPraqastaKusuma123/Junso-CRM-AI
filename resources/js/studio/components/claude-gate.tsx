import { Link, router, usePage } from "@inertiajs/react";
import {
    LayoutDashboard,
    LoaderCircle,
    Plug,
    RefreshCw,
    ShieldCheck,
} from "lucide-react";
import { useState } from "react";
import type { SharedProps } from "@/studio/types";

const STEPS = [
    "Buka halaman Sambungkan Claude, lalu salin alamat connector.",
    "Di Claude Desktop atau claude.ai, tambahkan custom connector dengan alamat itu, lalu klik Connect.",
    "Masuk dengan akun CRM, klik Izinkan, lalu kembali ke sini dan klik Cek lagi.",
];

/**
 * Pemberitahuan wajib sambung Claude. Selama akun belum tersambung, halaman Studio tertutup
 * dan tidak bisa dipakai. Halaman Sambungkan Claude sendiri tidak ditutup.
 * Server juga menolak pembuatan proyek, jadi aturan ini tidak bisa dilewati dari browser.
 */
export default function ClaudeGate() {
    const { auth, claude } = usePage<SharedProps>().props;
    const url = usePage().url;
    const [checking, setChecking] = useState(false);

    if (
        !claude?.required ||
        claude.status === "tersambung" ||
        url.startsWith("/studio/claude")
    )
        return null;

    const waiting = claude.status === "menunggu";

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-labelledby="claude-gate-title"
            className="fixed inset-0 z-[150] flex items-center justify-center bg-[#05070c]/80 p-4 backdrop-blur-md"
        >
            <div className="studio-pop w-full max-w-lg overflow-hidden rounded-2xl border border-white/10 bg-panel shadow-[0_40px_100px_-30px_rgba(0,0,0,0.95)]">
                <div className="relative overflow-hidden px-7 pt-7 pb-6">
                    <span
                        aria-hidden
                        className="studio-grid pointer-events-none absolute inset-0"
                    />
                    <span
                        aria-hidden
                        className="pointer-events-none absolute -top-24 -left-10 h-60 w-80 rounded-full bg-violet-500/20 blur-3xl"
                    />
                    <div className="relative flex items-start justify-between gap-4">
                        <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-linear-to-br from-violet-400/30 to-violet-600/20 text-violet-200 shadow-[0_10px_30px_-10px_rgba(139,92,246,0.8)] ring-1 ring-violet-300/30">
                            <Plug className="h-6 w-6" />
                        </span>
                        <span className="rounded-full border border-brand/30 bg-brand/10 px-2.5 py-1 text-[11px] font-semibold text-brand">
                            Wajib
                        </span>
                    </div>
                    <h2
                        id="claude-gate-title"
                        className="relative mt-5 text-xl font-semibold tracking-tight"
                    >
                        Sambungkan Claude dulu
                    </h2>
                    <p className="relative mt-1.5 text-sm leading-relaxed text-white/65">
                        Studio Editor AI bekerja bersama Claude untuk ide,
                        skrip, dan menyusun video. Akun Anda belum tersambung,
                        jadi Studio belum bisa dipakai.
                    </p>
                    <div
                        className={`relative mt-4 flex items-center gap-2.5 rounded-lg border px-3 py-2.5 text-[13px] ${waiting ? "border-amber-400/25 bg-amber-400/[0.07] text-amber-100" : "border-white/10 bg-white/[0.03] text-white/75"}`}
                    >
                        <span
                            className={`h-2 w-2 shrink-0 rounded-full ${waiting ? "animate-pulse bg-amber-400" : "bg-white/35"}`}
                        />
                        {waiting
                            ? "Kunci sudah dibuat, tapi Claude belum pernah menyambung. Selesaikan pemasangan connector di Claude."
                            : "Akun ini belum tersambung dengan Claude."}
                    </div>
                </div>

                <div className="border-t border-white/[0.06] px-7 py-5">
                    <ol className="space-y-3">
                        {STEPS.map((text, i) => (
                            <li
                                key={text}
                                className="flex gap-3 text-[13px] leading-relaxed"
                            >
                                <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full border border-white/10 bg-panel-2 text-[11px] font-semibold text-white/80">
                                    {i + 1}
                                </span>
                                <span className="pt-0.5 text-white/80">
                                    {text}
                                </span>
                            </li>
                        ))}
                    </ol>
                    <p className="mt-4 flex items-center gap-1.5 text-[11px] text-muted">
                        <ShieldCheck className="h-3.5 w-3.5 text-emerald-400" />{" "}
                        Memakai langganan Claude Anda sendiri, tanpa API key di
                        CRM.
                    </p>
                </div>

                <div className="flex flex-col gap-2 border-t border-white/[0.06] bg-black/20 px-7 py-4 sm:flex-row sm:items-center">
                    <a
                        href={auth.user?.home ?? "/"}
                        className="inline-flex h-10 items-center justify-center gap-2 rounded-lg px-3 text-[13px] text-muted transition-colors hover:bg-white/[0.05] hover:text-white sm:mr-auto"
                    >
                        <LayoutDashboard className="h-4 w-4" /> Dasbor CRM
                    </a>
                    <button
                        type="button"
                        disabled={checking}
                        onClick={() => {
                            setChecking(true);
                            router.reload({
                                only: ["claude"],
                                onFinish: () => setChecking(false),
                            });
                        }}
                        className="inline-flex h-10 items-center justify-center gap-2 rounded-lg border border-white/10 bg-white/[0.04] px-4 text-[13px] font-medium transition-colors hover:bg-white/[0.08] disabled:opacity-60"
                    >
                        {checking ? (
                            <LoaderCircle className="h-4 w-4 animate-spin" />
                        ) : (
                            <RefreshCw className="h-4 w-4" />
                        )}
                        Cek lagi
                    </button>
                    <Link
                        href="/studio/claude"
                        autoFocus
                        className="inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-brand px-4 text-[13px] font-semibold text-navy shadow-[0_8px_24px_-10px_rgba(242,181,68,0.8),inset_0_1px_0_rgba(255,255,255,0.35)] transition-colors hover:bg-brand-hover"
                    >
                        <Plug className="h-4 w-4" /> Sambungkan sekarang
                    </Link>
                </div>
            </div>
        </div>
    );
}
