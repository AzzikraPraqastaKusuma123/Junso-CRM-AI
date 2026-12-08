/**
 * Avatar asisten. Bila Administrator mengunggah gambar, gambar itu yang
 * dipakai; bila tidak, ikon bawaan: gelembung chat putih dengan wajah
 * ramah di atas kotak navy, plus titik merah aksen Junso.
 */
export function AssistantAvatar({
    url,
    size = 32,
    className = "",
}: {
    url?: string | null;
    size?: number;
    className?: string;
}) {
    if (url) {
        return (
            <img
                src={url}
                alt=""
                width={size}
                height={size}
                className={`shrink-0 rounded-[30%] object-cover ${className}`}
                style={{ width: size, height: size }}
            />
        );
    }

    return (
        <svg
            viewBox="0 0 40 40"
            width={size}
            height={size}
            aria-hidden="true"
            className={`shrink-0 ${className}`}
        >
            <rect width="40" height="40" rx="12" fill="#09103a" />
            <path
                d="M14.5 10H25.5A3.5 3.5 0 0 1 29 13.5V21.5A3.5 3.5 0 0 1 25.5 25H19.5L15 29V25H14.5A3.5 3.5 0 0 1 11 21.5V13.5A3.5 3.5 0 0 1 14.5 10Z"
                fill="#fff"
            />
            <circle cx="16.6" cy="16.8" r="1.55" fill="#09103a" />
            <circle cx="23.4" cy="16.8" r="1.55" fill="#09103a" />
            <path
                d="M17.2 20.6Q20 22.6 22.8 20.6"
                fill="none"
                stroke="#09103a"
                strokeWidth="1.5"
                strokeLinecap="round"
            />
            <circle cx="29.5" cy="10.5" r="3.2" fill="#c8102e" stroke="#09103a" strokeWidth="1.6" />
        </svg>
    );
}
