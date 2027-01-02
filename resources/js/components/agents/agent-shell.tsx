import { Link } from "@inertiajs/react";
import { useEffect, useRef } from "react";
import {
    BarChart3,
    CalendarClock,
    ClipboardCheck,
    PenSquare,
    ShieldAlert,
    UsersRound,
} from "lucide-react";

export const label = "mb-1 block text-[12.5px] font-medium text-text-primary";
export const field =
    "h-10 w-full min-w-0 rounded-lg border border-border-subtle bg-surface px-3 text-base text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-9 sm:text-[13px]";
export const textareaField =
    "min-h-[5rem] w-full min-w-0 rounded-lg border border-border-subtle bg-surface px-3 py-2 text-base leading-relaxed text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:text-[13px]";
export const fileField =
    "block w-full min-w-0 max-w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[12.5px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 file:mr-2 file:rounded-md file:border-0 file:bg-indigo-50 file:px-2.5 file:py-1 file:text-[11.5px] file:font-medium file:text-navy";

const MENUS = [
    {
        href: "/agen/marketplace",
        text: "Analisis Marketplace",
        short: "Marketplace",
        icon: BarChart3,
    },
    {
        href: "/agen/operasional",
        text: "Operasional dan Affiliate",
        short: "Operasional",
        icon: UsersRound,
    },
    {
        href: "/agen/qc",
        text: "QC dan Komplain",
        short: "QC",
        icon: ClipboardCheck,
    },
    {
        href: "/agen/konten",
        text: "Asisten Konten",
        short: "Konten",
        icon: PenSquare,
    },
    {
        href: "/agen/jadwal",
        text: "Jadwal AI",
        short: "Jadwal",
        icon: CalendarClock,
    },
] as const;

/**
 * Pindah cepat antar menu SOP. Bentuknya tab bergaris bawah seperti Beranda,
 * supaya tidak tertukar dengan tombol aksi di kepala halaman. Nama sama dengan sidebar.
 */
export function AgentMenu({ active }: { active: string }) {
    const activeRef = useRef<HTMLAnchorElement>(null);

    // Di HP tab aktif digeser ke tengah supaya tidak tersembunyi di ujung.
    useEffect(() => {
        activeRef.current?.scrollIntoView({
            block: "nearest",
            inline: "center",
        });
    }, [active]);

    return (
        <nav
            aria-label="Menu agen"
            className="border-b border-border-subtle"
            data-tour="agent-menu"
        >
            <div className="no-scrollbar -mb-px flex min-w-0 items-center gap-5 overflow-x-auto sm:gap-6">
                {MENUS.map((m) => {
                    const on = m.href === active;
                    const Icon = m.icon;
                    return (
                        <Link
                            key={m.href}
                            ref={on ? activeRef : undefined}
                            href={m.href}
                            aria-current={on ? "page" : undefined}
                            title={m.text}
                            className={`inline-flex min-h-[40px] shrink-0 items-center gap-1.5 border-b-2 text-[13px] whitespace-nowrap transition-colors duration-150 sm:h-9 sm:min-h-0 ${
                                on
                                    ? "border-navy font-semibold text-navy"
                                    : "border-transparent font-medium text-text-muted hover:border-border-subtle hover:text-text-primary"
                            }`}
                        >
                            <Icon className="h-3.5 w-3.5 shrink-0" />
                            <span className="sm:hidden">{m.short}</span>
                            <span className="hidden sm:inline">{m.text}</span>
                        </Link>
                    );
                })}
            </div>
        </nav>
    );
}

/** Batas akses agen sesuai SOP, tampil di setiap menu. */
export function AccessNotice() {
    return (
        <div
            className="flex items-center gap-2 rounded-lg border border-amber-200 bg-[#FFFBEB] px-3 py-2 text-[12px] leading-snug text-amber-900"
            data-tour="agent-limits"
        >
            <ShieldAlert className="h-3.5 w-3.5 shrink-0" />
            <p>
                Agen hanya menyiapkan draf dan peringatan — keputusan tetap di tim. Data pribadi pembeli dan HPP tidak dikirim ke AI.
            </p>
        </div>
    );
}

export function Stat({
    title,
    value,
    hint,
    tone = "default",
}: {
    title: string;
    value: string | number | null;
    hint?: string;
    tone?: "default" | "warn" | "bad" | "good";
}) {
    const toneClass = {
        default: "text-text-primary",
        warn: "text-amber-700",
        bad: "text-danger",
        good: "text-success",
    }[tone];
    return (
        <div className="min-w-0 rounded-[10px] border border-border-subtle bg-surface px-3.5 py-2.5 sm:px-4 sm:py-3">
            <p className="text-[11.5px] font-medium text-text-muted">{title}</p>
            <p className={`mt-1 text-[18px] leading-tight font-semibold tracking-[-0.02em] tabular-nums sm:text-[20px] ${toneClass}`}>
                {value === null ? <NotAvailable /> : value}
            </p>
            {hint && <p className="mt-1 text-[11.5px] leading-snug text-text-muted">{hint}</p>}
        </div>
    );
}

/** Data kosong selalu ditulis belum tersedia, bukan nol. */
export function NotAvailable() {
    return (
        <span className="text-[12px] font-medium text-text-muted italic">
            belum tersedia
        </span>
    );
}

export function readXsrf(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : "";
}

export async function postJson<T>(url: string, body: unknown = {}): Promise<T> {
    const res = await fetch(url, {
        method: "POST",
        credentials: "same-origin",
        headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
            "X-XSRF-TOKEN": readXsrf(),
        },
        body: JSON.stringify(body),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
        const msg =
            (data as { message?: string }).message ??
            "Permintaan gagal. Coba lagi sebentar.";
        throw new Error(msg);
    }
    return data as T;
}

export function wib(value: string | null | undefined): string {
    if (!value) return "-";
    return new Date(value).toLocaleString("id-ID", {
        timeZone: "Asia/Jakarta",
        day: "2-digit",
        month: "short",
        hour: "2-digit",
        minute: "2-digit",
    });
}

export function wibDate(value: string | null | undefined): string {
    if (!value) return "-";
    return new Date(value).toLocaleDateString("id-ID", {
        timeZone: "Asia/Jakarta",
        day: "2-digit",
        month: "short",
        year: "numeric",
    });
}
