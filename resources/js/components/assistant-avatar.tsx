/**
 * Avatar asisten Junso AI.
 * Mendukung bentuk lingkaran (`circle`) untuk tombol floating dan header,
 * atau `squircle` untuk kartu/setelan — tanpa bingkai kotak yang bertabrakan.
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
    const radiusCls = shape === "circle" ? "rounded-full" : "rounded-[28%]";

    if (url) {
        return (
            <img
                src={url}
                alt=""
                width={size}
                height={size}
                className={`shrink-0 object-cover ${radiusCls} ${className}`}
                style={{ width: size, height: size }}
            />
        );
    }

    return (
        <span
            aria-hidden="true"
            className={`relative inline-flex shrink-0 items-center justify-center overflow-hidden ${radiusCls} ${className}`}
            style={{ width: size, height: size }}
        >
            <svg
                viewBox="0 0 40 40"
                width={size}
                height={size}
                className="block h-full w-full"
            >
                <defs>
                    <linearGradient
                        id="junso-ai-bg"
                        x1="0%"
                        y1="0%"
                        x2="100%"
                        y2="100%"
                    >
                        <stop offset="0%" stopColor="#1b2d7a" />
                        <stop offset="100%" stopColor="#09103a" />
                    </linearGradient>
                </defs>
                <rect width="40" height="40" fill="url(#junso-ai-bg)" />
                {/* Gelembung chat modern bersih */}
                <path
                    d="M14 11.2H26A3.8 3.8 0 0 1 29.8 15V21.8A3.8 3.8 0 0 1 26 25.6H19.6L14.8 29.6V25.6H14A3.8 3.8 0 0 1 10.2 21.8V15A3.8 3.8 0 0 1 14 11.2Z"
                    fill="#ffffff"
                />
                {/* Mata dan senyum ramah */}
                <circle cx="16.8" cy="17.6" r="1.45" fill="#09103a" />
                <circle cx="23.2" cy="17.6" r="1.45" fill="#09103a" />
                <path
                    d="M17.3 21.1Q20 23.1 22.7 21.1"
                    fill="none"
                    stroke="#09103a"
                    strokeWidth="1.6"
                    strokeLinecap="round"
                />
                {/* Aksen kilau AI merah/emas Junso di sudut kanan atas gelembung */}
                <circle cx="29.4" cy="10.8" r="3" fill="#c8102e" />
                <circle cx="29.4" cy="10.8" r="1.15" fill="#fde68a" />
            </svg>
        </span>
    );
}
