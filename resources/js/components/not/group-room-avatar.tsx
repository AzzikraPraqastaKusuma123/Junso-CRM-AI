import { useId } from "react";
import { AssistantAvatar } from "@/components/assistant-avatar";

export type GroupAvatarType =
    | "all_team"
    | "daily_assistant"
    | "tech_support"
    | "content_live"
    | "content_video"
    | "custom_group";

/**
 * Avatar profil grup chat NOT yang berbeda dan mudah dikenali sekilas:
 * - `all_team`: Chat Semua Orang (JUNSO Navy + ikon tim bersama)
 * - `daily_assistant`: Laporan Harian Junso (orb AI Asisten JUNSO)
 * - `tech_support`: Masalah Teknis / Staf IT (Teal-Slate + emblem perisai & kunci pas IT)
 * - `content_live`: Laporan Konten dan Live (Broadcast signal + play)
 * - `content_video`: Konten Video Baru (Video reel frame)
 * - `custom_group`: Grup tim kustom buatan Admin
 */
export function GroupRoomAvatar({
    type,
    size = 40,
    title,
    className = "",
}: {
    type?: GroupAvatarType | null;
    size?: number;
    title?: string;
    className?: string;
}) {
    const uid = useId().replace(/:/g, "");
    const resolved: GroupAvatarType = type ?? "custom_group";

    if (resolved === "daily_assistant") {
        return (
            <AssistantAvatar
                size={size}
                shape="circle"
                className={className}
            />
        );
    }

    const sizeStyle = size > 0 ? { width: size, height: size } : undefined;

    const palette: Record<
        Exclude<GroupAvatarType, "daily_assistant">,
        { top: string; mid: string; edge: string; ring: string }
    > = {
        all_team: {
            top: "#2843A6",
            mid: "#111F5C",
            edge: "#070D2E",
            ring: "#93C5FD",
        },
        tech_support: {
            top: "#156E78",
            mid: "#0E3C52",
            edge: "#08172B",
            ring: "#5EEAD4",
        },
        content_live: {
            top: "#A82A5C",
            mid: "#42184E",
            edge: "#110F30",
            ring: "#FDA4AF",
        },
        content_video: {
            top: "#4F46E5",
            mid: "#231E6B",
            edge: "#0B0F30",
            ring: "#C4B5FD",
        },
        custom_group: {
            top: "#2563EB",
            mid: "#173173",
            edge: "#091438",
            ring: "#93C5FD",
        },
    };

    const colors = palette[resolved];

    return (
        <span
            title={title}
            aria-hidden={title ? undefined : true}
            className={`relative inline-flex shrink-0 aspect-square items-center justify-center overflow-hidden rounded-full ${className}`}
            style={sizeStyle}
        >
            <svg
                viewBox="0 0 64 64"
                width={size > 0 ? size : undefined}
                height={size > 0 ? size : undefined}
                className="block h-full w-full"
                fill="none"
            >
                <defs>
                    <radialGradient
                        id={`grp-bg-${uid}`}
                        cx="28%"
                        cy="20%"
                        r="85%"
                    >
                        <stop offset="0%" stopColor={colors.top} />
                        <stop offset="54%" stopColor={colors.mid} />
                        <stop offset="100%" stopColor={colors.edge} />
                    </radialGradient>
                    <linearGradient
                        id={`grp-sheen-${uid}`}
                        x1="0%"
                        y1="0%"
                        x2="0%"
                        y2="100%"
                    >
                        <stop offset="0%" stopColor="#FFFFFF" stopOpacity="0.26" />
                        <stop offset="55%" stopColor="#FFFFFF" stopOpacity="0.02" />
                        <stop offset="100%" stopColor="#FFFFFF" stopOpacity="0" />
                    </linearGradient>
                    <linearGradient
                        id={`grp-gold-${uid}`}
                        x1="0%"
                        y1="0%"
                        x2="100%"
                        y2="100%"
                    >
                        <stop offset="0%" stopColor="#FEF08A" />
                        <stop offset="55%" stopColor="#F5B841" />
                        <stop offset="100%" stopColor="#E1921A" />
                    </linearGradient>
                </defs>

                {/* Dasar lingkaran 3D + kilau kaca + ring halus */}
                <circle cx="32" cy="32" r="32" fill={`url(#grp-bg-${uid})`} />
                <ellipse
                    cx="32"
                    cy="15"
                    rx="23"
                    ry="13"
                    fill={`url(#grp-sheen-${uid})`}
                />
                <circle
                    cx="32"
                    cy="32"
                    r="28.5"
                    stroke={colors.ring}
                    strokeOpacity="0.28"
                    strokeWidth="1.25"
                />

                {resolved === "all_team" && (
                    <g>
                        {/* Anggota samping kiri & kanan */}
                        <circle
                            cx="19.5"
                            cy="26"
                            r="4.2"
                            fill="#C7D2FE"
                            fillOpacity="0.92"
                        />
                        <path
                            d="M12.5 42.5c0-4.4 3.1-7.4 7-7.4 1.7 0 3.2.5 4.4 1.4"
                            stroke="#C7D2FE"
                            strokeOpacity="0.9"
                            strokeWidth="3.2"
                            strokeLinecap="round"
                        />
                        <circle
                            cx="44.5"
                            cy="26"
                            r="4.2"
                            fill="#C7D2FE"
                            fillOpacity="0.92"
                        />
                        <path
                            d="M51.5 42.5c0-4.4-3.1-7.4-7-7.4-1.7 0-3.2.5-4.4 1.4"
                            stroke="#C7D2FE"
                            strokeOpacity="0.9"
                            strokeWidth="3.2"
                            strokeLinecap="round"
                        />
                        {/* Figur utama tengah */}
                        <circle cx="32" cy="24.5" r="5.6" fill="#FFFFFF" />
                        <path
                            d="M21.8 45.2c0-5.8 4.4-9.8 10.2-9.8s10.2 4 10.2 9.8"
                            fill="#FFFFFF"
                        />
                        {/* Aksen titik emas persatuan tim */}
                        <circle
                            cx="48.5"
                            cy="16.5"
                            r="3"
                            fill={`url(#grp-gold-${uid})`}
                        />
                    </g>
                )}

                {resolved === "tech_support" && (
                    <g>
                        {/* Perisai dukungan teknis Staf IT */}
                        <path
                            d="M32 13.5L46.5 19v11.6c0 9.6-6.2 17-14.5 20.1-8.3-3.1-14.5-10.5-14.5-20.1V19L32 13.5Z"
                            fill="#FFFFFF"
                            fillOpacity="0.14"
                            stroke="#E2F8F5"
                            strokeWidth="2.1"
                            strokeLinejoin="round"
                        />
                        {/* Ikon kunci pas presisi di tengah perisai */}
                        <path
                            d="M37.9 25.1a5.4 5.4 0 0 1-7.1 5.1l-5.7 5.7a2.1 2.1 0 1 1-3-3l5.7-5.7a5.4 5.4 0 0 1 7.1-7.1l-2.6 2.6 2.9 2.9 2.7-2.6c.05.7.05 1.4 0 2.1Z"
                            fill="#FFFFFF"
                        />
                        {/* Lencana titik emas status respons IT */}
                        <circle
                            cx="46.8"
                            cy="17.8"
                            r="3.2"
                            fill={`url(#grp-gold-${uid})`}
                        />
                    </g>
                )}

                {resolved === "content_live" && (
                    <g>
                        {/* Gelombang sinyal LIVE */}
                        <path
                            d="M20 22.5a16.5 16.5 0 0 0 0 19M44 22.5a16.5 16.5 0 0 1 0 19"
                            stroke="#FBCFE8"
                            strokeOpacity="0.85"
                            strokeWidth="2.6"
                            strokeLinecap="round"
                        />
                        <circle cx="32" cy="32" r="10.5" fill="#FFFFFF" fillOpacity="0.18" />
                        <path
                            d="M29.2 26.6l9.2 5.4-9.2 5.4v-10.8Z"
                            fill="#FFFFFF"
                        />
                        <circle
                            cx="47.5"
                            cy="16.5"
                            r="3"
                            fill={`url(#grp-gold-${uid})`}
                        />
                    </g>
                )}

                {resolved === "content_video" && (
                    <g>
                        <rect
                            x="17"
                            y="20"
                            width="30"
                            height="24"
                            rx="5.5"
                            fill="#FFFFFF"
                            fillOpacity="0.16"
                            stroke="#FFFFFF"
                            strokeWidth="2.2"
                        />
                        <path
                            d="M29 27l9 5-9 5v-10Z"
                            fill="#FFFFFF"
                        />
                    </g>
                )}

                {resolved === "custom_group" && (
                    <g>
                        <circle
                            cx="25"
                            cy="26.5"
                            r="4.8"
                            fill="#FFFFFF"
                        />
                        <path
                            d="M16 44c0-4.9 3.8-8.3 9-8.3s9 3.4 9 8.3"
                            fill="#FFFFFF"
                        />
                        <circle
                            cx="40.5"
                            cy="28"
                            r="4"
                            fill="#BFDBFE"
                        />
                        <path
                            d="M35.5 43.5c.6-3.7 3.2-6.2 6.8-6.2 3.1 0 5.7 2.2 6.2 6.2"
                            fill="#BFDBFE"
                        />
                    </g>
                )}
            </svg>
        </span>
    );
}
