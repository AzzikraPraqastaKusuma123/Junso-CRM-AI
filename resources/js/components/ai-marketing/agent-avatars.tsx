import { Sparkles } from "lucide-react";
import { useId } from "react";
import type { ReactNode } from "react";

import type { AgentKey } from "./shared";

/**
 * Potret karakter tiap agent AI. Semua digambar dengan SVG supaya tajam di
 * ukuran apa pun dan tidak perlu file gambar. Lencana merah kecil menandai
 * bahwa anggota tim ini adalah AI, bukan orang.
 */

type Look = {
    bg: string;
    skin: string;
    neck: string;
    back?: ReactNode;
    outfit: ReactNode;
    hair: ReactNode;
    extra?: ReactNode;
};

const SHOULDERS = "M7 40V37c1.2-5.8 5.8-8.9 13-8.9s11.8 3.1 13 8.9v3Z";

const LOOKS: Record<AgentKey, Look> = {
    // Raka: pencari ide. Rambut jabrik, hoodie.
    raka: {
        bg: "#0284C7",
        skin: "#FCD5B5",
        neck: "#EDB894",
        outfit: (
            <>
                <path d={SHOULDERS} fill="#0C4A6E" />
                <path
                    d="M14.2 28.9c1.6 2.6 3.6 3.8 5.8 3.8s4.2-1.2 5.8-3.8"
                    fill="none"
                    stroke="#38BDF8"
                    strokeWidth="1.4"
                    strokeLinecap="round"
                />
                <path
                    d="M18.4 31.6v3.4M21.6 31.6v3.4"
                    stroke="#F8FAFC"
                    strokeWidth="0.9"
                    strokeLinecap="round"
                />
            </>
        ),
        hair: (
            <path
                d="M13.6 18.2c-.5-2.9.1-5 1.2-6.4l-.6-2.6 2.4 1.3.5-2.9 2.1 2.3 1.3-2.8 1.2 2.8 2.4-1.9.1 2.8 2.6-.6-1.2 2.4c1.2 1.4 1.6 3.3 1.2 5.6-1-1.9-2.2-3-3.6-3.5l.2 1.5-2.1-1.4-.4 1.5-1.7-1.6-1 1.6-1.1-1.4c-1.3.7-2.2 1.6-2.7 3.3Z"
                fill="#1F2937"
            />
        ),
    },
    // Cleo: pemeriksa klaim. Rambut dicepol, kacamata bulat, jas putih.
    cleo: {
        bg: "#0D9488",
        skin: "#F8C9A0",
        neck: "#E5AE84",
        outfit: (
            <>
                <path d={SHOULDERS} fill="#F1F5F9" />
                <path
                    d="M16.2 28.6 20 33.4l3.8-4.8"
                    fill="none"
                    stroke="#14B8A6"
                    strokeWidth="1.3"
                    strokeLinejoin="round"
                />
                <path d="M20 33.4V40" stroke="#CBD5E1" strokeWidth="0.8" />
            </>
        ),
        hair: (
            <>
                <circle cx="20" cy="10.2" r="3.1" fill="#4A2C1A" />
                <path
                    d="M13.6 19.4c-.6-5.2 2-8.4 6.4-8.4s7 3.2 6.4 8.4c-.6-2.6-1.8-4.2-3.4-4.9-2.2.7-4.8.7-7 0-1.6.7-1.9 2.3-2.4 4.9Z"
                    fill="#4A2C1A"
                />
            </>
        ),
        extra: (
            <g
                fill="#FFFFFF"
                fillOpacity="0.25"
                stroke="#134E4A"
                strokeWidth="0.75"
            >
                <circle cx="17.6" cy="18.7" r="2" />
                <circle cx="22.4" cy="18.7" r="2" />
                <path d="M19.6 18.5h.8" fill="none" />
            </g>
        ),
    },
    // Nara: penulis skrip. Rambut panjang, baret merah muda.
    nara: {
        bg: "#7C3AED",
        skin: "#FBD3B0",
        neck: "#EBB890",
        back: (
            <path
                d="M12.4 19.6c-.4-6.6 2.8-9.6 7.6-9.6s8 3 7.6 9.6l.8 10.2c-2.6 1.6-14.2 1.6-16.8 0Z"
                fill="#2D1B12"
            />
        ),
        outfit: (
            <>
                <path d={SHOULDERS} fill="#FEF3C7" />
                <path
                    d="M16.4 28.7c1 1.6 2.2 2.4 3.6 2.4s2.6-.8 3.6-2.4"
                    fill="none"
                    stroke="#F59E0B"
                    strokeWidth="1"
                    strokeLinecap="round"
                />
            </>
        ),
        hair: (
            <>
                <path
                    d="M13.7 17.8c.3-4.4 2.9-6.4 6.6-6.4 3.3 0 5.7 1.8 6 5.2-2.5-.7-5.4-2-7-3.7-1 2.2-3 4-5.6 4.9Z"
                    fill="#2D1B12"
                />
                <ellipse
                    cx="19"
                    cy="11.4"
                    rx="6.8"
                    ry="2.5"
                    transform="rotate(-10 19 11.4)"
                    fill="#E11D48"
                />
                <circle cx="18.6" cy="8.9" r="0.9" fill="#E11D48" />
            </>
        ),
    },
    // Tara: penilai kualitas. Potongan bob, jepit rambut kuning.
    tara: {
        bg: "#D97706",
        skin: "#E8B48A",
        neck: "#D49C70",
        outfit: (
            <>
                <path d={SHOULDERS} fill="#FFF7ED" />
                <path
                    d="M16.6 28.6 18.6 36M23.4 28.6 21.4 36"
                    stroke="#DC2626"
                    strokeWidth="0.9"
                    strokeLinecap="round"
                />
                <rect
                    x="19"
                    y="35.4"
                    width="2"
                    height="2.6"
                    rx="0.5"
                    fill="#DC2626"
                />
            </>
        ),
        hair: (
            <>
                <path
                    d="M12.8 22.8c-.9-8.8 2.4-12.4 7.2-12.4s8.1 3.6 7.2 12.4h-2c.6-3.4.2-5.8-.7-7.2-2.6.1-6.3-.6-8.5-2.2-1 2-1.6 5-1.2 9.4Z"
                    fill="#111827"
                />
                <rect
                    x="22.6"
                    y="12.6"
                    width="3.4"
                    height="1.3"
                    rx="0.6"
                    transform="rotate(-28 24.3 13.25)"
                    fill="#FDE047"
                />
            </>
        ),
    },
    // Ari: auditor akhir. Rambut belah samping, jas, dasi emas.
    ari: {
        bg: "#059669",
        skin: "#F1C29A",
        neck: "#DDA87E",
        outfit: (
            <>
                <path d={SHOULDERS} fill="#1F2937" />
                <path d="M16.9 28.3 20 34.2l3.1-5.9Z" fill="#F8FAFC" />
                <path
                    d="M19.3 29.4h1.4l.5 4.3-1.2 1.6-1.2-1.6Z"
                    fill="#EAB308"
                />
                <path
                    d="M16.9 28.3 19 36M23.1 28.3 21 36"
                    stroke="#374151"
                    strokeWidth="0.8"
                />
            </>
        ),
        hair: (
            <>
                <path
                    d="M13.6 18c-.5-5.2 2.5-7.5 6.6-7.5 4.3 0 7 2.3 6.4 7.2-.4-2-1.2-3.3-2.4-4-2.8 1-6.6.9-8.8-.2-.9 1-1.5 2.5-1.8 4.5Z"
                    fill="#3B2416"
                />
                <path
                    d="M17.4 11.6c.6 1 .9 1.8 1 2.6"
                    stroke="#5B3A24"
                    strokeWidth="0.7"
                    strokeLinecap="round"
                />
            </>
        ),
    },
};

const BOX = {
    xs: { box: "h-6 w-6", badge: "h-2.5 w-2.5", icon: "h-1.5 w-1.5" },
    sm: { box: "h-7 w-7", badge: "h-3 w-3", icon: "h-2 w-2" },
    md: { box: "h-9 w-9", badge: "h-3.5 w-3.5", icon: "h-2 w-2" },
    lg: { box: "h-12 w-12", badge: "h-4 w-4", icon: "h-2.5 w-2.5" },
    xl: { box: "h-16 w-16", badge: "h-5 w-5", icon: "h-3 w-3" },
} as const;

export type AvatarSize = keyof typeof BOX;

export function AgentPortrait({
    agent,
    size = "md",
    badge = true,
    title,
}: {
    agent: AgentKey;
    size?: AvatarSize;
    badge?: boolean;
    title?: string;
}) {
    const look = LOOKS[agent];
    const clip = `agent-${agent}-${useId().replace(/[^a-zA-Z0-9_-]/g, "")}`;
    const s = BOX[size];

    return (
        <span
            className={`relative inline-flex shrink-0 ${s.box}`}
            title={title}
            aria-hidden={title ? undefined : true}
            role={title ? "img" : undefined}
            aria-label={title}
        >
            <svg viewBox="0 0 40 40" className="h-full w-full">
                <defs>
                    <clipPath id={clip}>
                        <circle cx="20" cy="20" r="20" />
                    </clipPath>
                </defs>
                <g clipPath={`url(#${clip})`}>
                    <rect width="40" height="40" fill={look.bg} />
                    <circle
                        cx="20"
                        cy="20"
                        r="16"
                        fill="#FFFFFF"
                        fillOpacity="0.12"
                    />
                    {look.back}
                    <rect
                        x="17.6"
                        y="22.5"
                        width="4.8"
                        height="7"
                        rx="2"
                        fill={look.neck}
                    />
                    {look.outfit}
                    <circle cx="20" cy="18.2" r="6.3" fill={look.skin} />
                    <circle cx="13.9" cy="19" r="1.1" fill={look.neck} />
                    <circle cx="26.1" cy="19" r="1.1" fill={look.neck} />
                    {look.hair}
                    <circle cx="17.8" cy="18.7" r="0.8" fill="#1E293B" />
                    <circle cx="22.2" cy="18.7" r="0.8" fill="#1E293B" />
                    <circle
                        cx="16.6"
                        cy="20.9"
                        r="0.9"
                        fill="#F87171"
                        fillOpacity="0.3"
                    />
                    <circle
                        cx="23.4"
                        cy="20.9"
                        r="0.9"
                        fill="#F87171"
                        fillOpacity="0.3"
                    />
                    <path
                        d="M18.3 21.4c1.1 1 2.3 1 3.4 0"
                        fill="none"
                        stroke="#9A3412"
                        strokeWidth="0.8"
                        strokeLinecap="round"
                    />
                    {look.extra}
                </g>
            </svg>
            {badge ? (
                <span
                    className={`absolute -right-0.5 -bottom-0.5 inline-flex items-center justify-center rounded-full bg-[#C8102E] text-white ring-2 ring-white ${s.badge}`}
                >
                    <Sparkles className={s.icon} strokeWidth={2.6} />
                </span>
            ) : null}
        </span>
    );
}
