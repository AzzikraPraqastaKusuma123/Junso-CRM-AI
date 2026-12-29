import { Link } from "@inertiajs/react";
import {
    BarChart3,
    CalendarClock,
    ClipboardCheck,
    PenSquare,
    ShieldAlert,
    UsersRound,
} from "lucide-react";

export const label = "mb-1.5 block text-[13px] font-medium text-text-primary";
export const field =
    "h-11 w-full min-w-0 rounded-lg border border-border-subtle bg-surface px-3 text-base text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-10 sm:text-[13.5px]";
export const textareaField =
    "min-h-[5.5rem] w-full min-w-0 rounded-lg border border-border-subtle bg-surface px-3 py-2.5 text-base leading-relaxed text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:text-[13.5px]";
export const fileField =
    "block w-full min-w-0 max-w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[13.5px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 file:mr-2.5 file:rounded-md file:border-0 file:bg-indigo-50 file:px-2.5 file:py-1 file:text-[12px] file:font-medium file:text-navy";

const MENUS = [
    { href: "/agen/marketplace", text: "Analisis Marketplace", icon: BarChart3 },
    { href: "/agen/operasional", text: "Operasional dan Affiliate", icon: UsersRound },
    { href: "/agen/qc", text: "QC Pesanan dan Komplain", icon: ClipboardCheck },
    { href: "/agen/konten", text: "Asisten Konten", icon: PenSquare },
    { href: "/agen/jadwal", text: "Jadwal AI", icon: CalendarClock },
] as const;

/** Pindah cepat antar menu SOP. */
export function AgentMenu({ active }: { active: string }) {
    return (
        <nav
            aria-label="Menu agen"
            className="no-scrollbar -mx-1 flex gap-1.5 overflow-x-auto px-1 pb-1"
            data-tour="agent-menu"
        >
            {MENUS.map((m) => {
                const on = m.href === active;
                const Icon = m.icon;
                return (
                    <Link
                        key={m.href}
                        href={m.href}
                        className={`inline-flex h-10 shrink-0 items-center gap-2 rounded-lg border px-3 text-[13px] font-medium transition-colors duration-150 sm:h-9 ${
                            on
                                ? "border-navy bg-navy text-white"
                                : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-text-primary"
                        }`}
                    >
                        <Icon className="h-4 w-4 shrink-0" />
                        {m.text}
                    </Link>
                );
            })}
        </nav>
    );
}

/** Batas akses agen sesuai SOP, tampil di setiap menu. */
export function AccessNotice() {
    return (
        <div
            className="flex items-start gap-2.5 rounded-[10px] border border-amber-200 bg-[#FFFBEB] px-4 py-3 text-[13px] leading-relaxed text-amber-900"
            data-tour="agent-limits"
        >
            <ShieldAlert className="mt-0.5 h-4 w-4 shrink-0" />
            <p className="junso-prose">
                Agen hanya memberi draf dan peringatan. Agen tidak meloloskan QC,
                tidak memproses refund, tidak mengirim pesan, tidak posting, dan tidak
                mengubah harga atau iklan. HPP dan data pribadi pembeli tidak pernah
                dikirim ke AI.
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
        <div className="min-w-0 rounded-[10px] border border-border-subtle bg-surface px-3.5 py-3 sm:px-4 sm:py-3.5">
            <p className="text-[12px] font-medium text-text-muted">{title}</p>
            <p className={`mt-1.5 text-[20px] leading-tight font-semibold tracking-[-0.02em] tabular-nums sm:text-[24px] sm:leading-none ${toneClass}`}>
                {value === null ? <NotAvailable /> : value}
            </p>
            {hint && <p className="mt-1.5 text-[12px] leading-snug text-text-muted">{hint}</p>}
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
