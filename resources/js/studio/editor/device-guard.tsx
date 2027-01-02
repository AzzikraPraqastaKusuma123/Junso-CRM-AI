import { LayoutDashboard, Monitor, Smartphone } from "lucide-react";
import { useEffect, useState } from "react";

/** Lebar di bawah ini dianggap layar HP, termasuk mode responsif HP di DevTools. */
const PHONE_WIDTH = 768;

/** HP, tablet, aplikasi HP NOT, dan mode responsif HP. Laptop dengan jendela kecil tidak termasuk. */
export function isPhone(): boolean {
    if (typeof window === "undefined") return false;
    const hasFinePointer = window.matchMedia("(any-pointer: fine)").matches;
    const touchOnly =
        window.matchMedia("(pointer: coarse)").matches && !hasFinePointer;
    const phoneAgent = /Android|iPhone|iPad|iPod|Mobile/i.test(
        navigator.userAgent,
    );
    return (
        touchOnly ||
        phoneAgent ||
        (!hasFinePointer && window.innerWidth < PHONE_WIDTH)
    );
}

/**
 * Studio Editor AI hanya untuk komputer. Di HP semua halaman Studio ditutup pemberitahuan ini
 * dan tidak bisa dipakai. Di laptop tidak pernah muncul.
 */
export default function DeviceGuard({ home = "/" }: { home?: string }) {
    const [phone, setPhone] = useState(isPhone);

    useEffect(() => {
        const update = () => setPhone(isPhone());
        window.addEventListener("resize", update);
        return () => window.removeEventListener("resize", update);
    }, []);

    if (!phone) return null;

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-labelledby="device-guard-title"
            className="fixed inset-0 z-[200] flex items-end justify-center bg-black/85 p-3 backdrop-blur-md sm:items-center sm:p-4"
        >
            <div className="studio-pop max-h-[92dvh] w-full max-w-md overflow-y-auto rounded-2xl border border-white/10 bg-panel shadow-2xl">
                <div className="relative overflow-hidden px-6 pt-6 pb-5">
                    <span
                        aria-hidden
                        className="pointer-events-none absolute -top-12 right-0 h-40 w-40 rounded-full bg-brand/15 blur-3xl"
                    />
                    <div className="relative flex items-center gap-3">
                        <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-white/[0.05] text-muted ring-1 ring-white/10">
                            <Smartphone className="h-6 w-6" />
                        </span>
                        <span className="h-px w-6 bg-linear-to-r from-white/20 to-brand/60" />
                        <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-brand/15 text-brand ring-1 ring-brand/30">
                            <Monitor className="h-6 w-6" />
                        </span>
                    </div>
                    <h2
                        id="device-guard-title"
                        className="relative mt-5 text-lg font-semibold tracking-tight text-white"
                    >
                        Studio Editor AI hanya bisa di komputer
                    </h2>
                    <p className="relative mt-1.5 text-[13px] leading-relaxed text-muted">
                        Editing timeline dan ekspor video membutuhkan layar komputer serta mouse. Fitur ini hanya tersedia di desktop.
                    </p>
                </div>
                <div className="border-t border-white/[0.06] px-6 py-5">
                    <ol className="space-y-2.5 text-[13px]">
                        {[
                            "Buka CRM di laptop atau komputer.",
                            "Masuk dengan akun yang sama.",
                            "Klik menu Studio Editor AI.",
                        ].map((text, i) => (
                            <li key={text} className="flex items-center gap-3">
                                <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand text-[11px] font-bold text-navy">
                                    {i + 1}
                                </span>
                                <span className="text-white/85">{text}</span>
                            </li>
                        ))}
                    </ol>
                    <a
                        href={home}
                        className="mt-5 inline-flex h-11 w-full items-center justify-center gap-2 rounded-lg bg-white/[0.06] text-sm font-semibold ring-1 ring-white/10 transition-colors hover:bg-white/[0.1]"
                    >
                        <LayoutDashboard className="h-4 w-4" /> Kembali ke
                        dasbor CRM
                    </a>
                </div>
            </div>
        </div>
    );
}
