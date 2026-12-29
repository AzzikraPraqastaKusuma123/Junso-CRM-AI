import { useEffect, useId, useState } from "react";

/**
 * Avatar asisten Junso AI.
 * Mendukung bentuk lingkaran (`circle`) untuk tombol floating dan header,
 * atau `squircle` untuk kartu/setelan — menggunakan ID gradient unik per instance.
 */
export function AssistantAvatar({
    url,
    size = 32,
    shape = "circle",
    className = "",
}: {
    url?: string | null;
    size?: number;
    shape?: "circle" | "squircle";
    className?: string;
}) {
    const uid = useId().replace(/:/g, "");
    const [imgFailed, setImgFailed] = useState(false);

    useEffect(() => {
        setImgFailed(false);
    }, [url]);

    const radiusCls = shape === "circle" ? "rounded-full" : "rounded-[28%]";
    const sizeStyle = size > 0 ? { width: size, height: size } : undefined;

    if (url && !imgFailed) {
        return (
            <img
                src={url}
                alt=""
                width={size > 0 ? size : undefined}
                height={size > 0 ? size : undefined}
                onError={() => setImgFailed(true)}
                className={`block shrink-0 aspect-square object-cover ${radiusCls} ${className}`}
                style={sizeStyle}
            />
        );
    }

    return (
        <span
            aria-hidden="true"
            className={`relative inline-flex shrink-0 aspect-square items-center justify-center overflow-hidden ${radiusCls} ${className}`}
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
                        id={`junso-ai-bg-${uid}`}
                        cx="28%"
                        cy="20%"
                        r="85%"
                    >
                        <stop offset="0%" stopColor="#2A44A8" />
                        <stop offset="52%" stopColor="#122164" />
                        <stop offset="100%" stopColor="#070D2E" />
                    </radialGradient>
                    <linearGradient
                        id={`junso-ai-sheen-${uid}`}
                        x1="0%"
                        y1="0%"
                        x2="0%"
                        y2="100%"
                    >
                        <stop offset="0%" stopColor="#FFFFFF" stopOpacity="0.28" />
                        <stop offset="55%" stopColor="#FFFFFF" stopOpacity="0.02" />
                        <stop offset="100%" stopColor="#FFFFFF" stopOpacity="0" />
                    </linearGradient>
                    <linearGradient
                        id={`junso-ai-spark-${uid}`}
                        x1="15%"
                        y1="10%"
                        x2="85%"
                        y2="90%"
                    >
                        <stop offset="0%" stopColor="#FFFFFF" />
                        <stop offset="70%" stopColor="#EEF2FF" />
                        <stop offset="100%" stopColor="#C7D2FE" />
                    </linearGradient>
                    <linearGradient
                        id={`junso-ai-gold-${uid}`}
                        x1="0%"
                        y1="0%"
                        x2="100%"
                        y2="100%"
                    >
                        <stop offset="0%" stopColor="#FEF08A" />
                        <stop offset="55%" stopColor="#F5B841" />
                        <stop offset="100%" stopColor="#E1921A" />
                    </linearGradient>
                    <linearGradient
                        id={`junso-ai-ring-${uid}`}
                        x1="0%"
                        y1="0%"
                        x2="100%"
                        y2="100%"
                    >
                        <stop offset="0%" stopColor="#93C5FD" stopOpacity="0.55" />
                        <stop offset="50%" stopColor="#F5B841" stopOpacity="0.65" />
                        <stop offset="100%" stopColor="#818CF8" stopOpacity="0.25" />
                    </linearGradient>
                </defs>

                {/* Latar navy berlapis dengan kilau kaca halus */}
                <rect width="64" height="64" fill={`url(#junso-ai-bg-${uid})`} />
                <ellipse
                    cx="32"
                    cy="12"
                    rx="26"
                    ry="16"
                    fill={`url(#junso-ai-sheen-${uid})`}
                />

                {/* Cahaya aura lembut di belakang simbol AI */}
                <circle
                    cx="30"
                    cy="33"
                    r="16"
                    fill="#3B82F6"
                    fillOpacity="0.18"
                />

                {/* Cincin orbit elegan yang memberi kesan cerdas dan presisi */}
                <path
                    d="M16.5 41.5A18.5 18.5 0 0 1 44.8 18.2"
                    stroke={`url(#junso-ai-ring-${uid})`}
                    strokeWidth="2.1"
                    strokeLinecap="round"
                />
                <path
                    d="M47.5 24.5A18.5 18.5 0 0 1 22.8 48.2"
                    stroke="#FFFFFF"
                    strokeOpacity="0.2"
                    strokeWidth="1.6"
                    strokeLinecap="round"
                />

                {/* Bintang AI utama 4-sudut tajam dan bersih */}
                <path
                    d="M30 15.5C31.2 24.8 34.2 27.8 43.5 29C34.2 30.2 31.2 33.2 30 42.5C28.8 33.2 25.8 30.2 16.5 29C25.8 27.8 28.8 24.8 30 15.5Z"
                    fill={`url(#junso-ai-spark-${uid})`}
                />

                {/* Kilau emas Junso di kanan atas */}
                <path
                    d="M46.2 13.5C46.8 17.5 48.1 18.8 52.1 19.4C48.1 20 46.8 21.3 46.2 25.3C45.6 21.3 44.3 20 40.3 19.4C44.3 18.8 45.6 17.5 46.2 13.5Z"
                    fill={`url(#junso-ai-gold-${uid})`}
                />

                {/* Aksen titik emas mikro di kiri bawah */}
                <circle
                    cx="19.5"
                    cy="44.5"
                    r="2.4"
                    fill={`url(#junso-ai-gold-${uid})`}
                />
            </svg>
        </span>
    );
}
