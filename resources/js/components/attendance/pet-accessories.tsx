import type { PetAccessory } from "@/components/attendance/types";

export type AccessorySlot =
    | "back"
    | "neck"
    | "eyes"
    | "crown"
    | "cheek"
    | "ear"
    | "none";

export function accessorySlotFor(accessory: PetAccessory): AccessorySlot {
    switch (accessory) {
        case "cape":
            return "back";
        case "bell_collar":
        case "bandana":
        case "bone_tag":
        case "scarf":
        case "flame_gem":
        case "bowtie":
        case "gold_medal":
        case "carrot_pin":
        case "navy_tie":
        case "shield_pin":
            return "neck";
        case "sunglasses":
        case "monocle":
        case "goggles":
        case "round_glasses":
        case "star_glasses":
            return "eyes";
        case "bamboo_leaf":
            return "cheek";
        case "ribbon":
            return "ear";
        case "fish_pin":
        case "beret":
        case "royal_crown":
        case "cap_gold":
        case "leaf_charm":
        case "star_tiara":
        case "dragon_crown":
        case "grad_cap":
        case "halo_gold":
        case "headband":
        case "headphones":
        case "flower_crown":
        case "visor_cap":
        case "king_crown":
            return "crown";
        default:
            return "none";
    }
}

/**
 * Render satu aksesori SVG untuk diletakkan langsung di dalam grup tubuh SVG
 * (badan belakang, leher, mata, pipi, telinga, atau mahkota/kepala).
 * - `equipping`: animasi turun + pantul kecil 0,8 detik saat dipasang/dibeli.
 * - `motionKey`: memicu gerak khas singkat (berayun, berkibar, kilau, turun, melayang, miring).
 * - `allowMotion`: dimatikan otomatis saat hewan sakit atau di luar layar.
 */
export function PetAccessoryPart({
    accessory,
    equipping = false,
    motionKey = 0,
    allowMotion = true,
}: {
    accessory: PetAccessory;
    equipping?: boolean;
    motionKey?: number;
    allowMotion?: boolean;
}) {
    const active = allowMotion && motionKey > 0;
    const wrapClass = equipping ? "junso-acc-equip" : undefined;

    const motion = (cls: string): string | undefined =>
        active ? cls : undefined;

    const content = (() => {
        switch (accessory) {
            // --- Kucing ---
            case "bell_collar":
                return (
                    <g>
                        <rect x="33" y="63" width="30" height="4.8" rx="2.4" fill="#c8102e" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-swing")}>
                            <circle cx="48" cy="69.5" r="4.2" fill="#f2b544" stroke="#b45309" strokeWidth="1" />
                            <line x1="45.5" y1="69.5" x2="50.5" y2="69.5" stroke="#b45309" strokeWidth="1" />
                        </g>
                    </g>
                );
            case "fish_pin":
                return (
                    <g transform="translate(55, 22) rotate(10)">
                        <ellipse cx="6" cy="5" rx="6" ry="3.4" fill="#38bdf8" stroke="#0369a1" strokeWidth="1" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-swing")}>
                            <polygon points="11,5 16.5,1.5 16.5,8.5" fill="#0284c7" />
                        </g>
                        <circle cx="3.5" cy="4.2" r="0.9" fill="#0f172a" />
                    </g>
                );
            case "beret":
                return (
                    <g key={`m-${motionKey}`} className={motion("junso-acc-tilt")}>
                        <path d="M27 28 Q48 13 69 27 Q54 32 27 28 Z" fill="#c8102e" />
                        <line x1="48" y1="19" x2="51" y2="14" stroke="#991b1b" strokeWidth="2" strokeLinecap="round" />
                    </g>
                );
            case "royal_crown":
            case "dragon_crown":
            case "king_crown":
                return (
                    <g>
                        <path
                            d="M33 26 L35 13 L42 20 L48 10 L54 20 L61 13 L63 26 Z"
                            fill="#f2b544"
                            stroke="#b45309"
                            strokeWidth="1.2"
                            strokeLinejoin="round"
                        />
                        <circle cx="48" cy="21" r="2.1" fill="#c8102e" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-shine")}>
                            <path
                                d="M40 16 L41.2 18.5 L43.8 19 L41.8 20.8 L42.3 23.3 L40 22 L37.7 23.3 L38.2 20.8 L36.2 19 L38.8 18.5 Z"
                                fill="#ffffff"
                                opacity="0.88"
                            />
                        </g>
                    </g>
                );

            // --- Shiba ---
            case "bandana":
                return (
                    <g>
                        <rect x="31" y="63" width="34" height="5" rx="2.4" fill="#c8102e" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-flutter")}>
                            <polygon points="36,66.5 60,66.5 48,79" fill="#c8102e" />
                            <circle cx="48" cy="70.5" r="2" fill="#f2b544" />
                        </g>
                    </g>
                );
            case "bone_tag":
                return (
                    <g>
                        <rect x="33" y="63" width="30" height="4.5" rx="2.2" fill="#09103a" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-swing")}>
                            <rect x="43" y="68.5" width="10" height="3.2" rx="1.4" fill="#f2b544" />
                            <circle cx="42.5" cy="69" r="2" fill="#f2b544" />
                            <circle cx="42.5" cy="71.5" r="2" fill="#f2b544" />
                            <circle cx="53.5" cy="69" r="2" fill="#f2b544" />
                            <circle cx="53.5" cy="71.5" r="2" fill="#f2b544" />
                        </g>
                    </g>
                );
            case "sunglasses":
                return (
                    <g key={`m-${motionKey}`} className={motion("junso-acc-drop")}>
                        <rect x="30" y="39" width="15" height="9" rx="3" fill="#0f172a" stroke="#f2b544" strokeWidth="1.2" />
                        <rect x="51" y="39" width="15" height="9" rx="3" fill="#0f172a" stroke="#f2b544" strokeWidth="1.2" />
                        <line x1="45" y1="43" x2="51" y2="43" stroke="#f2b544" strokeWidth="1.6" />
                        <g className={motion("junso-acc-shine")}>
                            <line x1="33" y1="42" x2="39" y2="42" stroke="#ffffff" strokeWidth="1.4" opacity="0.75" strokeLinecap="round" />
                            <line x1="54" y1="42" x2="60" y2="42" stroke="#ffffff" strokeWidth="1.4" opacity="0.75" strokeLinecap="round" />
                        </g>
                    </g>
                );
            case "cap_gold":
            case "visor_cap":
                return (
                    <g key={`m-${motionKey}`} className={motion("junso-acc-float")}>
                        <path d="M27 28 Q48 13 69 28 Z" fill="#09103a" />
                        <rect x="24" y="26.5" width="48" height="4.8" rx="2.4" fill="#1a2563" />
                        <rect x="42" y="20.5" width="12" height="4.4" rx="2" fill="#f2b544" />
                    </g>
                );

            // --- Rubah ---
            case "scarf":
                return (
                    <g>
                        <rect x="30" y="63.5" width="36" height="7.5" rx="3.8" fill="#09103a" />
                        <rect x="33" y="66.5" width="30" height="1.8" rx="0.9" fill="#f2b544" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-flutter")}>
                            <path d="M55 68 L62.5 68 L60.5 81 L54 79 Z" fill="#09103a" />
                        </g>
                    </g>
                );
            case "leaf_charm":
                return (
                    <g transform="translate(55, 19) rotate(18)">
                        <g key={`m-${motionKey}`} className={motion("junso-acc-swing")}>
                            <path d="M2 10 C2 3 10 0 15 2 C14 9 8 13 2 10 Z" fill="#10b981" stroke="#047857" strokeWidth="1" />
                            <line x1="3" y1="9.5" x2="12" y2="3.5" stroke="#d1fae5" strokeWidth="1" />
                        </g>
                    </g>
                );
            case "monocle":
                return (
                    <g>
                        <circle cx="57" cy="44" r="7.2" fill="rgba(242,181,68,0.16)" stroke="#f2b544" strokeWidth="2" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-shine")}>
                            <line x1="53.5" y1="41" x2="58.5" y2="41" stroke="#ffffff" strokeWidth="1.5" opacity="0.85" strokeLinecap="round" />
                        </g>
                        <path d="M64 47 Q67 55 64 63" stroke="#f2b544" strokeWidth="1.2" fill="none" strokeDasharray="2 1.5" />
                    </g>
                );
            case "star_tiara":
                return (
                    <g>
                        <path d="M32 27 Q48 18 64 27" stroke="#f2b544" strokeWidth="2.4" fill="none" strokeLinecap="round" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-shine")}>
                            <path d="M48 13 L50 18 L55 18.5 L51 21.5 L52 26.5 L48 24 L44 26.5 L45 21.5 L41 18.5 L46 18 Z" fill="#f2b544" stroke="#b45309" strokeWidth="0.9" />
                        </g>
                    </g>
                );

            // --- Naga ---
            case "flame_gem":
                return (
                    <g>
                        <rect x="33" y="63.5" width="30" height="4.4" rx="2.2" fill="#09103a" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-pulse")}>
                            <polygon points="48,65.5 53,71.5 48,77.5 43,71.5" fill="#f97316" stroke="#f2b544" strokeWidth="1.3" />
                            <circle cx="48" cy="71.5" r="1.8" fill="#fef3c7" />
                        </g>
                    </g>
                );
            case "goggles":
                return (
                    <g key={`m-${motionKey}`} className={motion("junso-acc-drop")}>
                        <rect x="27" y="34.5" width="42" height="4.4" rx="2.2" fill="#78350f" />
                        <circle cx="38.5" cy="37" r="5.5" fill="rgba(56,189,248,0.45)" stroke="#f2b544" strokeWidth="1.9" />
                        <circle cx="57.5" cy="37" r="5.5" fill="rgba(56,189,248,0.45)" stroke="#f2b544" strokeWidth="1.9" />
                    </g>
                );
            case "cape":
                return (
                    <g>
                        <g key={`m-${motionKey}`} className={motion("junso-acc-flutter")}>
                            <path d="M29 63 L19 83 L77 83 L67 63 Z" fill="#09103a" opacity="0.9" />
                        </g>
                        <rect x="31" y="62.5" width="34" height="4.8" rx="2.4" fill="#f2b544" />
                    </g>
                );

            // --- Burung Hantu ---
            case "bowtie":
                return (
                    <g key={`m-${motionKey}`} className={motion("junso-acc-tilt")}>
                        <polygon points="48,66 37,61.5 37,70.5" fill="#09103a" />
                        <polygon points="48,66 59,61.5 59,70.5" fill="#09103a" />
                        <circle cx="48" cy="66" r="2.7" fill="#f2b544" />
                    </g>
                );
            case "round_glasses":
                return (
                    <g
                        key={`m-${motionKey}`}
                        className={motion("junso-acc-float")}
                        stroke="#09103a"
                        strokeWidth="2"
                        fill="rgba(255,255,255,0.22)"
                    >
                        <circle cx="38.5" cy="44" r="7" />
                        <circle cx="57.5" cy="44" r="7" />
                        <line x1="45.5" y1="44" x2="50.5" y2="44" />
                    </g>
                );
            case "grad_cap":
                return (
                    <g>
                        <polygon points="48,11 71,21 48,29.5 25,21" fill="#09103a" />
                        <rect x="36" y="23.5" width="24" height="5" rx="1.5" fill="#1a2563" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-swing")}>
                            <line x1="68" y1="22" x2="68" y2="33" stroke="#f2b544" strokeWidth="1.8" />
                            <circle cx="68" cy="34" r="2.2" fill="#f2b544" />
                        </g>
                    </g>
                );
            case "halo_gold":
                return (
                    <g key={`m-${motionKey}`} className={motion("junso-acc-float")}>
                        <ellipse
                            cx="48"
                            cy="14.5"
                            rx="16"
                            ry="4"
                            fill="none"
                            stroke="#f2b544"
                            strokeWidth="2.8"
                        />
                    </g>
                );

            // --- Panda ---
            case "bamboo_leaf":
                return (
                    /* Dipasang di sisi pipi kiri agar selalu bebas dari mulut dan termometer saat sakit */
                    <g transform="translate(20, 52)">
                        <g key={`m-${motionKey}`} className={motion("junso-acc-swing")}>
                            <line x1="12" y1="9" x2="0" y2="0" stroke="#15803d" strokeWidth="2.3" strokeLinecap="round" />
                            <ellipse cx="0" cy="-1" rx="5.2" ry="2.2" fill="#22c55e" transform="rotate(24 0 -1)" />
                            <ellipse cx="5" cy="3" rx="4.2" ry="1.9" fill="#16a34a" transform="rotate(-18 5 3)" />
                        </g>
                    </g>
                );
            case "headband":
                return (
                    <g>
                        <rect x="26" y="30" width="44" height="5.2" rx="2.6" fill="#c8102e" />
                        <circle cx="48" cy="32.6" r="2.4" fill="#f2b544" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-flutter")}>
                            <path d="M26 32 L18 36 L21 39 L27 34.5 Z" fill="#c8102e" />
                        </g>
                    </g>
                );
            case "headphones":
                return (
                    <g>
                        <path d="M24 44 C24 23 72 23 72 44" stroke="#09103a" strokeWidth="3.5" fill="none" />
                        <rect x="20" y="39" width="7" height="14" rx="3.5" fill="#09103a" stroke="#f2b544" strokeWidth="1.2" />
                        <rect x="69" y="39" width="7" height="14" rx="3.5" fill="#09103a" stroke="#f2b544" strokeWidth="1.2" />
                    </g>
                );
            case "gold_medal":
                return (
                    <g>
                        <path d="M36 62.5 L48 72.5 L60 62.5" stroke="#09103a" strokeWidth="3.2" fill="none" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-swing")}>
                            <circle cx="48" cy="75.5" r="5.8" fill="#f2b544" stroke="#b45309" strokeWidth="1.2" />
                            <text x="48" y="78" textAnchor="middle" fontSize="6.8" fontWeight="600" fill="#09103a">
                                1
                            </text>
                        </g>
                    </g>
                );

            // --- Kelinci ---
            case "ribbon":
                return (
                    <g transform="translate(53, 18) rotate(12)">
                        <g key={`m-${motionKey}`} className={motion("junso-acc-swing")}>
                            <polygon points="8,6 0,1 0,11" fill="#c8102e" />
                            <polygon points="8,6 16,1 16,11" fill="#c8102e" />
                            <circle cx="8" cy="6" r="2.4" fill="#fda4af" />
                        </g>
                    </g>
                );
            case "carrot_pin":
                return (
                    <g transform="translate(30, 64) rotate(-14)">
                        <g key={`m-${motionKey}`} className={motion("junso-acc-shine")}>
                            <polygon points="0,3 14,0 11,8" fill="#f97316" />
                            <path d="M13 1 L18 -2 M13 4 L18 5" stroke="#16a34a" strokeWidth="1.6" strokeLinecap="round" />
                        </g>
                    </g>
                );
            case "flower_crown":
                return (
                    <g>
                        <path d="M30 28 Q48 21 66 28" stroke="#16a34a" strokeWidth="2.4" fill="none" strokeLinecap="round" />
                        <g key={`m-${motionKey}`} className={motion("junso-acc-swing")}>
                            {[35, 48, 61].map((cx, i) => (
                                <g key={cx}>
                                    <circle cx={cx} cy={i === 1 ? 23.5 : 26} r="3.8" fill={i === 1 ? "#f2b544" : "#fb7185"} />
                                    <circle cx={cx} cy={i === 1 ? 23.5 : 26} r="1.5" fill="#ffffff" />
                                </g>
                            ))}
                        </g>
                    </g>
                );
            case "star_glasses":
                return (
                    <g
                        key={`m-${motionKey}`}
                        className={motion("junso-acc-shine")}
                        stroke="#f2b544"
                        strokeWidth="1.7"
                        fill="rgba(242,181,68,0.22)"
                    >
                        <polygon points="38.5,37 40.5,41.5 45,42 41.5,45 42.5,49.5 38.5,47 34.5,49.5 35.5,45 32,42 36.5,41.5" />
                        <polygon points="57.5,37 59.5,41.5 64,42 60.5,45 61.5,49.5 57.5,47 53.5,49.5 54.5,45 51,42 55.5,41.5" />
                        <line x1="45" y1="43" x2="51" y2="43" />
                    </g>
                );

            // --- Singa ---
            case "navy_tie":
                return (
                    <g key={`m-${motionKey}`} className={motion("junso-acc-drop")}>
                        <polygon points="44,64 52,64 50,69 46,69" fill="#09103a" />
                        <polygon points="46,69 50,69 52,81 48,85 44,81" fill="#09103a" />
                        <line x1="46" y1="74" x2="50" y2="74" stroke="#f2b544" strokeWidth="1.6" />
                    </g>
                );
            case "shield_pin":
                return (
                    <g key={`m-${motionKey}`} className={motion("junso-acc-shine")}>
                        <path d="M42 64.5 L54 64.5 L54 72 Q48 79 42 72 Z" fill="#09103a" stroke="#f2b544" strokeWidth="1.6" />
                        <text x="48" y="72.5" textAnchor="middle" fontSize="6.4" fontWeight="600" fill="#f2b544">
                            J
                        </text>
                    </g>
                );

            default:
                return null;
        }
    })();

    if (!content) return null;
    return <g className={wrapClass}>{content}</g>;
}

/** Gambar mini aksesori untuk panel Aksesori dan Nama, dipotong pas sesuai letak aksesori. */
export function AccessoryThumb({
    accessory,
    size = 34,
}: {
    accessory: PetAccessory;
    size?: number;
}) {
    const slot = accessorySlotFor(accessory);
    const viewBox =
        accessory === "fish_pin"
            ? "50 18 24 18"
            : accessory === "leaf_charm"
              ? "50 16 24 18"
              : accessory === "carrot_pin"
                ? "26 56 26 18"
                : slot === "neck" || slot === "back"
                  ? "16 56 64 34"
                  : slot === "eyes"
                    ? "22 28 52 34"
                    : slot === "cheek"
                      ? "12 42 30 26"
                      : slot === "ear"
                        ? "44 10 34 26"
                        : "18 6 60 36";

    return (
        <svg
            width={size}
            height={size}
            viewBox={viewBox}
            className="shrink-0 rounded-md bg-surface-muted p-0.5"
            aria-hidden
        >
            <PetAccessoryPart accessory={accessory} allowMotion={false} />
        </svg>
    );
}
