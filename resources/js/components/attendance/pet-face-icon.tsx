/**
 * Ikon muka hewan peliharaan super ringan (< 2.5 KB) untuk lencana di profil karyawan
 * (sidebar, halaman Profil Akun, papan kehadiran Tim, dan Top 3) tanpa menarik bundel halaman Absensi.
 */
export function PetFaceIcon({
    species,
    accessory = "none",
    size = 24,
    title,
    className = "",
}: {
    species: string;
    accessory?: string;
    size?: number;
    title?: string;
    className?: string;
}) {
    const face = (() => {
        switch (species) {
            case "shiba":
                return { main: "#d97706", earIn: "#fde68a", muzzle: "#fffbeb", ears: "point" as const };
            case "fox":
                return { main: "#ea580c", earIn: "#1e293b", muzzle: "#ffffff", ears: "tall" as const };
            case "dragon":
                return { main: "#059669", earIn: "#f2b544", muzzle: "#ecfdf5", ears: "horn" as const };
            case "owl":
                return { main: "#6366f1", earIn: "#c7d2fe", muzzle: "#eef2ff", ears: "tuft" as const };
            case "panda":
                return { main: "#ffffff", earIn: "#0f172a", muzzle: "#f8fafc", ears: "round" as const };
            case "rabbit":
                return { main: "#f8fafc", earIn: "#fda4af", muzzle: "#ffffff", ears: "bunny" as const };
            case "lion":
                return { main: "#f59e0b", earIn: "#b45309", muzzle: "#fef3c7", ears: "mane" as const };
            default:
                return { main: "#f59e0b", earIn: "#fda4af", muzzle: "#fffbeb", ears: "point" as const };
        }
    })();

    const hasCrown =
        accessory === "royal_crown" ||
        accessory === "dragon_crown" ||
        accessory === "king_crown" ||
        accessory === "star_tiara" ||
        accessory === "flower_crown" ||
        accessory === "halo_gold";
    const hasGlasses =
        accessory === "sunglasses" ||
        accessory === "monocle" ||
        accessory === "goggles" ||
        accessory === "round_glasses" ||
        accessory === "star_glasses";

    return (
        <svg
            width={size}
            height={size}
            viewBox="0 0 40 40"
            className={`shrink-0 rounded-full ${className}`}
            role="img"
            aria-label={title ?? `Muka peliharaan ${species}`}
        >
            {title && <title>{title}</title>}
            <circle cx="20" cy="20" r="19" fill="#f4f6fa" stroke="#e3e7ef" strokeWidth="1.5" />

            {/* Surai Singa */}
            {face.ears === "mane" && (
                <circle cx="20" cy="21" r="14.5" fill="#b45309" />
            )}

            {/* Telinga / Tanduk sesuai spesies */}
            {face.ears === "bunny" ? (
                <g>
                    <ellipse cx="14.5" cy="9.5" rx="3" ry="7.5" fill="#e2e8f0" stroke="#cbd5e1" strokeWidth="0.8" />
                    <ellipse cx="14.5" cy="9.5" rx="1.5" ry="5" fill="#fda4af" />
                    <ellipse cx="25.5" cy="9.5" rx="3" ry="7.5" fill="#e2e8f0" stroke="#cbd5e1" strokeWidth="0.8" />
                    <ellipse cx="25.5" cy="9.5" rx="1.5" ry="5" fill="#fda4af" />
                </g>
            ) : face.ears === "round" ? (
                <g>
                    <circle cx="11" cy="12" r="4.5" fill="#0f172a" />
                    <circle cx="29" cy="12" r="4.5" fill="#0f172a" />
                </g>
            ) : face.ears === "horn" ? (
                <g>
                    <path d="M12 15 L9 7 L16 12 Z" fill="#f2b544" />
                    <path d="M28 15 L31 7 L24 12 Z" fill="#f2b544" />
                </g>
            ) : face.ears === "tuft" ? (
                <g>
                    <path d="M10 15 L9 8 L16 12 Z" fill="#4338ca" />
                    <path d="M30 15 L31 8 L24 12 Z" fill="#4338ca" />
                </g>
            ) : face.ears === "mane" ? (
                <g>
                    <circle cx="11.5" cy="12.5" r="3.6" fill="#f59e0b" />
                    <circle cx="28.5" cy="12.5" r="3.6" fill="#f59e0b" />
                </g>
            ) : (
                <g>
                    <path d="M10 18 L9.5 7.5 L17 13 Z" fill={face.main} />
                    <path d="M11.3 15.5 L11 10 L15.2 13 Z" fill={face.earIn} />
                    <path d="M30 18 L30.5 7.5 L23 13 Z" fill={face.main} />
                    <path d="M28.7 15.5 L29 10 L24.8 13 Z" fill={face.earIn} />
                </g>
            )}

            {/* Kepala */}
            <circle
                cx="20"
                cy="21.5"
                r="11.5"
                fill={face.main}
                stroke={species === "panda" || species === "rabbit" ? "#cbd5e1" : "none"}
                strokeWidth="0.9"
            />

            {/* Ciri wajah khusus Panda & Burung Hantu */}
            {species === "panda" && (
                <g fill="#0f172a">
                    <ellipse cx="15.2" cy="20.5" rx="3.1" ry="2.6" transform="rotate(-18 15.2 20.5)" />
                    <ellipse cx="24.8" cy="20.5" rx="3.1" ry="2.6" transform="rotate(18 24.8 20.5)" />
                </g>
            )}
            {species === "owl" && (
                <g fill="#eef2ff">
                    <circle cx="15.5" cy="20.5" r="4.1" />
                    <circle cx="24.5" cy="20.5" r="4.1" />
                </g>
            )}

            {/* Moncong / paruh */}
            {species === "owl" ? (
                <polygon points="20,25 18,22 22,22" fill="#f59e0b" />
            ) : (
                <ellipse cx="20" cy="25.5" rx="6.5" ry="4.5" fill={face.muzzle} />
            )}

            {/* Mata */}
            <circle cx="15.5" cy="20.5" r="1.7" fill={species === "panda" ? "#ffffff" : "#0f172a"} />
            <circle cx="24.5" cy="20.5" r="1.7" fill={species === "panda" ? "#ffffff" : "#0f172a"} />
            {species !== "panda" && (
                <>
                    <circle cx="16" cy="20" r="0.6" fill="#ffffff" />
                    <circle cx="25" cy="20" r="0.6" fill="#ffffff" />
                </>
            )}

            {/* Hidung & senyum */}
            {species !== "owl" && (
                <>
                    <circle cx="20" cy="23.8" r="1.2" fill="#0f172a" />
                    <path d="M18 26 Q20 28 22 26" stroke="#0f172a" strokeWidth="1.1" fill="none" strokeLinecap="round" />
                </>
            )}

            {/* Aksesori mini (kacamata / mahkota) agar lencana sinkron dengan pet */}
            {hasGlasses && (
                <g stroke="#09103a" strokeWidth="1.2" fill="rgba(9,16,58,0.18)">
                    <rect x="12.2" y="18.2" width="6.5" height="4.6" rx="1.5" />
                    <rect x="21.3" y="18.2" width="6.5" height="4.6" rx="1.5" />
                    <line x1="18.7" y1="20.5" x2="21.3" y2="20.5" />
                </g>
            )}
            {hasCrown && (
                <path
                    d="M14 11.5 L15 6 L18 9.2 L20 4.8 L22 9.2 L25 6 L26 11.5 Z"
                    fill="#f2b544"
                    stroke="#b45309"
                    strokeWidth="0.7"
                    strokeLinejoin="round"
                />
            )}
        </svg>
    );
}
