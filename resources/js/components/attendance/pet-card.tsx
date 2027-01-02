import { router } from "@inertiajs/react";
import {
    Award,
    Check,
    Coins,
    SlidersHorizontal,
    Sparkles,
    Utensils,
} from "lucide-react";
import { type CSSProperties, useEffect, useRef, useState } from "react";
import {
    AccessoryThumb,
    PetAccessoryPart,
    accessorySlotFor,
} from "@/components/attendance/pet-accessories";
import { PetFaceIcon } from "@/components/attendance/pet-face-icon";
import type {
    EggStage,
    LeaderboardRow,
    PetAccessory,
    PetHealth,
    PetMood,
    PetProfile,
    PetSpecies,
} from "@/components/attendance/types";
import { field } from "@/components/agents/agent-shell";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import { SectionCard, btn } from "@/components/ui";

const PET_CHEERS = [
    "Terima kasih sudah dielus.",
    "Semangat kerja hari ini.",
    "Ayo jaga kehadiran tepat waktu.",
    "Siap menemani hari ini.",
];

/** Ikon makanan favorit super ringan (inline SVG murni, tanpa gambar eksternal). */
function PetFoodIcon({
    icon,
    size = 18,
    className = "",
}: {
    icon: string;
    size?: number;
    className?: string;
}) {
    const common = {
        width: size,
        height: size,
        viewBox: "0 0 24 24",
        className: `shrink-0 ${className}`,
        "aria-hidden": true as const,
    };

    switch (icon) {
        case "fish":
            return (
                <svg {...common}>
                    <ellipse cx="10.5" cy="12" rx="7" ry="4.5" fill="#38bdf8" />
                    <polygon points="16.5,12 22,7.5 22,16.5" fill="#0284c7" />
                    <circle cx="7.5" cy="11" r="1.2" fill="#09103a" />
                </svg>
            );
        case "bone":
            return (
                <svg {...common}>
                    <rect x="6.5" y="9.5" width="11" height="5" rx="2" fill="#fde68a" stroke="#b45309" strokeWidth="1.2" />
                    <circle cx="6" cy="9.5" r="2.6" fill="#fef3c7" stroke="#b45309" strokeWidth="1.2" />
                    <circle cx="6" cy="14.5" r="2.6" fill="#fef3c7" stroke="#b45309" strokeWidth="1.2" />
                    <circle cx="18" cy="9.5" r="2.6" fill="#fef3c7" stroke="#b45309" strokeWidth="1.2" />
                    <circle cx="18" cy="14.5" r="2.6" fill="#fef3c7" stroke="#b45309" strokeWidth="1.2" />
                </svg>
            );
        case "berry":
            return (
                <svg {...common}>
                    <circle cx="9.5" cy="14" r="5" fill="#e11d48" />
                    <circle cx="15" cy="14.5" r="4.3" fill="#fb7185" />
                    <path d="M12 9 C12 5 16 4 18 5.5 C16.5 8 14 9.5 12 9 Z" fill="#16a34a" />
                </svg>
            );
        case "flame":
            return (
                <svg {...common}>
                    <path d="M12 3 C16 8 18 11.5 18 15 A6 6 0 0 1 6 15 C6 11.5 8.5 8.5 12 3 Z" fill="#f97316" />
                    <path d="M12 10 C14 12.5 15 14 15 16 A3 3 0 0 1 9 16 C9 14 10.2 12.5 12 10 Z" fill="#f2b544" />
                </svg>
            );
        case "seed":
            return (
                <svg {...common}>
                    <ellipse cx="12" cy="13" rx="6.2" ry="7.2" fill="#d97706" />
                    <ellipse cx="12" cy="13" rx="3.4" ry="4.8" fill="#fef3c7" />
                    <path d="M9 5.5 Q12 3.5 15 5.5" stroke="#92400e" strokeWidth="2" fill="none" strokeLinecap="round" />
                </svg>
            );
        case "bamboo":
            return (
                <svg {...common}>
                    <rect x="9.5" y="4" width="5" height="16" rx="2" fill="#16a34a" />
                    <line x1="9" y1="10" x2="15" y2="10" stroke="#dcfce7" strokeWidth="1.6" />
                    <line x1="9" y1="15" x2="15" y2="15" stroke="#dcfce7" strokeWidth="1.6" />
                    <ellipse cx="17.5" cy="8" rx="3.5" ry="1.8" fill="#22c55e" transform="rotate(-24 17.5 8)" />
                </svg>
            );
        case "carrot":
            return (
                <svg {...common}>
                    <polygon points="6,18 14,7 18,11" fill="#f97316" />
                    <path d="M15.5 8.5 L19 4 M16.8 9.8 L21 8.5" stroke="#16a34a" strokeWidth="2" strokeLinecap="round" />
                </svg>
            );
        case "steak":
            return (
                <svg {...common}>
                    <path d="M5 13 C5 8 10 6 15 7 C19 8 20 12 18 16 C16 19 8 19 5 13 Z" fill="#b91c1c" stroke="#7f1d1d" strokeWidth="1.2" />
                    <circle cx="13.5" cy="12" r="2.3" fill="#fef3c7" />
                </svg>
            );
        case "porridge":
            return (
                <svg {...common}>
                    <path d="M4 12 H20 C20 17 16.5 20 12 20 C7.5 20 4 17 4 12 Z" fill="#fef3c7" stroke="#d97706" strokeWidth="1.4" />
                    <ellipse cx="12" cy="12" rx="8" ry="2.4" fill="#fffbeb" stroke="#d97706" strokeWidth="1.2" />
                    <path d="M9 8 Q9.5 6 9 4 M12 7.5 Q12.5 5.5 12 3.5 M15 8 Q15.5 6 15 4" stroke="#94a3b8" strokeWidth="1.3" fill="none" strokeLinecap="round" />
                </svg>
            );
        default:
            return <Utensils width={size} height={size} className={className} />;
    }
}

/** Telur misteri dengan animasi tahap pengeraman 1 minggu. */
function MysteryEggSvg({
    stage,
    cracks,
    shaking,
    bursting,
    size = 90,
}: {
    stage: EggStage;
    cracks: number;
    shaking: boolean;
    bursting: boolean;
    size?: number;
}) {
    const visualCracks = Math.max(
        cracks,
        stage === "ready"
            ? 2
            : stage === "almost"
              ? 2
              : stage === "cracking"
                ? 1
                : 0,
    );
    const eggAnimClass = shaking
        ? "junso-egg-shake"
        : stage === "ready"
          ? "junso-egg-ready"
          : stage === "almost"
            ? "junso-egg-almost"
            : stage === "cracking"
              ? "junso-egg-wobble"
              : "junso-egg-calm";

    const showWarmGlow = stage === "almost" || stage === "ready" || cracks >= 2;

    return (
        <svg
            width={size}
            height={size}
            viewBox="0 0 96 96"
            className="shrink-0 select-none"
            role="img"
            aria-label={
                bursting
                    ? "Animasi telur menetas"
                    : stage === "almost"
                      ? "Telur hampir menetas"
                      : stage === "ready"
                        ? "Telur siap dipecahkan"
                        : "Telur misteri Teman Kerja JUNSO"
            }
        >
            <rect
                x="4"
                y="4"
                width="88"
                height="88"
                rx="16"
                fill={showWarmGlow || bursting ? "#fffbeb" : "#f4f6fa"}
                stroke={showWarmGlow || bursting ? "#f2b544" : "#e3e7ef"}
                strokeWidth={showWarmGlow || bursting ? "2" : "1.5"}
            />

            <ellipse cx="48" cy="78" rx="28" ry="8" fill="#d97706" opacity="0.22" />
            <path
                d="M22 76 Q48 87 74 76"
                stroke="#b45309"
                strokeWidth="3.5"
                fill="none"
                strokeLinecap="round"
                opacity="0.55"
            />

            {bursting ? (
                <g>
                    <circle
                        cx="48"
                        cy="50"
                        r="26"
                        fill="#f2b544"
                        className="junso-hatch-glow"
                    />
                    <g className="junso-pet-reveal">
                        <circle cx="48" cy="52" r="15" fill="#f59e0b" />
                        <path d="M35 44 L33 32 L44 39 Z" fill="#f59e0b" />
                        <path d="M61 44 L63 32 L52 39 Z" fill="#f59e0b" />
                        <ellipse cx="48" cy="57" rx="9" ry="6" fill="#fffbeb" />
                        <path d="M40 50 Q43 47 46 50 M50 50 Q53 47 56 50" stroke="#0f172a" strokeWidth="2" fill="none" strokeLinecap="round" />
                        <path d="M45 56 Q48 60 51 56" stroke="#0f172a" strokeWidth="1.8" fill="none" strokeLinecap="round" />
                    </g>
                    <path
                        d="M24 54 L33 49 L41 55 L48 48 L56 55 L64 49 L72 54 C72 69 62 78 48 78 C34 78 24 69 24 54 Z"
                        fill="#fef9ee"
                        stroke="#d97706"
                        strokeWidth="2"
                        className="junso-shell-bottom"
                    />
                    <path
                        d="M48 18 C34 18 26 37 25 51 L33 47 L41 53 L48 46 L56 53 L64 47 L71 51 C70 37 62 18 48 18 Z"
                        fill="#fef9ee"
                        stroke="#d97706"
                        strokeWidth="2"
                        className="junso-shell-top"
                    />
                    {[
                        { x: 48, y: 46, sx: "-18px", sy: "-20px", c: "#f2b544" },
                        { x: 48, y: 46, sx: "18px", sy: "-18px", c: "#f2b544" },
                        { x: 48, y: 46, sx: "0px", sy: "-26px", c: "#09103a" },
                        { x: 48, y: 46, sx: "-22px", sy: "-4px", c: "#fb7185" },
                        { x: 48, y: 46, sx: "22px", sy: "-4px", c: "#10b981" },
                        { x: 48, y: 46, sx: "12px", sy: "-24px", c: "#f2b544" },
                    ].map((s, i) => (
                        <circle
                            key={i}
                            cx={s.x}
                            cy={s.y}
                            r={i % 2 === 0 ? 3.2 : 2.3}
                            fill={s.c}
                            className="junso-hatch-spark"
                            style={{ "--sx": s.sx, "--sy": s.sy } as CSSProperties}
                        />
                    ))}
                </g>
            ) : (
                <>
                    {showWarmGlow && (
                        <circle
                            cx="48"
                            cy="48"
                            r="28"
                            fill="#f2b544"
                            opacity={stage === "ready" ? 0.3 : 0.2}
                            className="junso-pet-twinkle"
                        />
                    )}
                    <g className={eggAnimClass}>
                        <path
                            d="M48 18 C32 18 24 41 24 56 C24 70 34 78 48 78 C62 78 72 70 72 56 C72 41 64 18 48 18 Z"
                            fill="#fef9ee"
                            stroke={stage === "ready" ? "#b45309" : "#d97706"}
                            strokeWidth="2.2"
                        />
                        <circle cx="37" cy="40" r="4" fill="#f2b544" opacity="0.55" />
                        <circle cx="59" cy="54" r="5" fill="#f2b544" opacity="0.48" />
                        <circle cx="42" cy="63" r="3" fill="#09103a" opacity="0.16" />
                        <ellipse
                            cx="40"
                            cy="31"
                            rx="3.2"
                            ry="6"
                            fill="#ffffff"
                            opacity="0.7"
                            transform="rotate(-16 40 31)"
                        />
                        {visualCracks >= 1 && (
                            <path
                                d="M35 48 L43 52 L48 46 L55 51"
                                stroke="#09103a"
                                strokeWidth="2.1"
                                fill="none"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                            />
                        )}
                        {visualCracks >= 2 && (
                            <g>
                                <path
                                    d="M55 51 L62 46 M48 46 L46 38 M43 52 L38 60 M55 51 L59 59"
                                    stroke="#09103a"
                                    strokeWidth="2.2"
                                    fill="none"
                                    strokeLinecap="round"
                                />
                                <path
                                    d="M36 48 L43 52 L48 46 L55 51 L61 47"
                                    stroke="#f2b544"
                                    strokeWidth="1.9"
                                    fill="none"
                                    strokeLinecap="round"
                                    className="junso-pet-twinkle"
                                />
                            </g>
                        )}
                    </g>
                    {(stage === "almost" || stage === "ready") && (
                        <g className="junso-pet-twinkle">
                            <path d="M18 32 L23 35 M17 40 L21 41" stroke="#d97706" strokeWidth="1.8" strokeLinecap="round" />
                            <path d="M78 32 L73 35 M79 40 L75 41" stroke="#d97706" strokeWidth="1.8" strokeLinecap="round" />
                            <path
                                d="M75 14 L76.6 17.4 L80.4 17.9 L77.6 20.5 L78.3 24.2 L75 22.4 L71.7 24.2 L72.4 20.5 L69.6 17.9 L73.4 17.4 Z"
                                fill="#f2b544"
                            />
                        </g>
                    )}
                </>
            )}
        </svg>
    );
}

/**
 * 8 maskot hewan peliharaan vektor SVG ringan:
 * - Mendukung kondisi kenyang, lapar (menoleh ke arah makanan + perut bergetar + gelembung makanan),
 *   sakit (merunduk + mata setengah tertutup + lapisan pucat opacity + termometer + telinga/sayap terkulai + menggigil halus),
 *   dan sembuh (termometer lepas + mata terbuka + badan tegak + 1 lompatan kecil).
 * - Seluruh 32 aksesori terpasang di dalam grup tubuh SVG (belakang, leher, mata, pipi, telinga, kepala)
 *   dan mengikuti gerak tubuh tanpa menutupi mata, mulut, atau termometer.
 */
export function PetAvatar({
    species,
    accessory = "none",
    mood = "happy",
    health = "full",
    level = 1,
    size = 92,
    animated = size >= 60,
    hopping = false,
    eating = false,
    recovering = false,
    equipping = false,
    accessoryMotionKey = 0,
}: {
    species: PetSpecies;
    accessory?: PetAccessory;
    mood?: PetMood;
    health?: PetHealth;
    level?: number;
    size?: number;
    animated?: boolean;
    hopping?: boolean;
    eating?: boolean;
    recovering?: boolean;
    equipping?: boolean;
    accessoryMotionKey?: number;
}) {
    const palette =
        {
            cat: { main: "#f59e0b", inner: "#fde68a", earIn: "#fda4af", muzzle: "#fffbeb" },
            shiba: { main: "#d97706", inner: "#fef3c7", earIn: "#fde68a", muzzle: "#fffbeb" },
            fox: { main: "#ea580c", inner: "#fff7ed", earIn: "#1e293b", muzzle: "#ffffff" },
            dragon: { main: "#059669", inner: "#d1fae5", earIn: "#f2b544", muzzle: "#ecfdf5" },
            owl: { main: "#6366f1", inner: "#e0e7ff", earIn: "#4338ca", muzzle: "#eef2ff" },
            panda: { main: "#ffffff", inner: "#f1f5f9", earIn: "#0f172a", muzzle: "#ffffff" },
            rabbit: { main: "#f8fafc", inner: "#ffe4e6", earIn: "#fda4af", muzzle: "#ffffff" },
            lion: { main: "#f59e0b", inner: "#fef3c7", earIn: "#b45309", muzzle: "#fffbeb" },
        }[species] ?? {
            main: "#f59e0b",
            inner: "#fde68a",
            earIn: "#fda4af",
            muzzle: "#fffbeb",
        };

    const isSick = health === "sick" && !recovering;
    const isHungry = health === "hungry" && !recovering;
    const accSlot = accessorySlotFor(accessory);
    const allowAccMotion = animated && !isSick && accessory !== "none";
    const isLightBody = species === "panda" || species === "rabbit";

    const breathSpeed = isSick
        ? "4.8s"
        : mood === "happy" || health === "full" || health === "recovered"
          ? "2.4s"
          : "3.2s";

    const bodyStyle = animated
        ? ({ "--pet-speed": breathSpeed } as CSSProperties)
        : undefined;

    // Pose diam tetap terlihat jelas bahkan bila prefers-reduced-motion aktif.
    const postureTransform = isSick
        ? "translate(0 3.5) scale(1 0.96)"
        : undefined;
    const headTransform = isSick
        ? "translate(0 2.5) rotate(-3 48 48)"
        : isHungry && !eating && !hopping
          ? "translate(1.5 1.2) rotate(4 48 48)"
          : undefined;
    const earDroopLeft = isSick ? "rotate(-10 34 32)" : undefined;
    const earDroopRight = isSick ? "rotate(10 62 32)" : undefined;
    const wingDroopLeft = isSick ? "rotate(-14 26 54)" : undefined;
    const wingDroopRight = isSick ? "rotate(14 70 54)" : undefined;

    const headNodClass =
        allowAccMotion && accessory === "headphones" && accessoryMotionKey > 0
            ? "junso-acc-nod"
            : undefined;
    const manePuffClass =
        allowAccMotion &&
        species === "lion" &&
        accessory === "king_crown" &&
        accessoryMotionKey > 0
            ? "junso-acc-shine"
            : undefined;

    const svgMotionClass = recovering
        ? "junso-pet-recover"
        : eating
          ? "junso-pet-chomp"
          : hopping
            ? "junso-pet-hop"
            : isSick && animated
              ? "junso-pet-shiver"
              : "";

    const renderAccessory = (slot: ReturnType<typeof accessorySlotFor>) =>
        accSlot === slot ? (
            <PetAccessoryPart
                accessory={accessory}
                equipping={equipping}
                motionKey={accessoryMotionKey}
                allowMotion={allowAccMotion}
            />
        ) : null;

    return (
        <svg
            width={size}
            height={size}
            viewBox="0 0 96 96"
            className={`shrink-0 select-none ${svgMotionClass}`}
            role="img"
            aria-label={`Maskot peliharaan ${species}`}
        >
            <rect
                x="4"
                y="4"
                width="88"
                height="88"
                rx="16"
                fill={level >= 5 ? "#fffbeb" : "#f4f6fa"}
                stroke={level >= 5 ? "#f2b544" : "#e3e7ef"}
                strokeWidth={level >= 5 ? "2" : "1.5"}
            />

            <ellipse cx="48" cy="83" rx="20" ry="3.5" fill="rgba(9,16,58,0.08)" />

            <g transform={postureTransform}>
                <g
                    className={animated ? "junso-pet-body" : undefined}
                    style={bodyStyle}
                >
                    {/* Aksesori lapisan belakang (misalnya jubah naga) */}
                    {renderAccessory("back")}

                    {/* Sayap Naga atau Burung Hantu (terkulai saat sakit) */}
                    {(species === "dragon" || species === "owl") && (
                        <g>
                            <g transform={wingDroopLeft}>
                                <path
                                    d="M16 60 C10 50, 16 42, 26 50 Z"
                                    fill={species === "dragon" ? "#10b981" : "#4f46e5"}
                                    className={animated && !isSick ? "junso-pet-wing" : undefined}
                                />
                            </g>
                            <g transform={wingDroopRight}>
                                <path
                                    d="M80 60 C86 50, 80 42, 70 50 Z"
                                    fill={species === "dragon" ? "#10b981" : "#4f46e5"}
                                />
                            </g>
                        </g>
                    )}

                    {/* Ekor kecil (kucing, shiba, rubah, naga, singa) — terkulai halus saat sakit */}
                    {(species === "cat" ||
                        species === "shiba" ||
                        species === "fox" ||
                        species === "dragon" ||
                        species === "lion") && (
                        <path
                            d={
                                isSick
                                    ? "M67 74 Q76 79 81 77"
                                    : "M67 72 Q79 66 77 56"
                            }
                            stroke={
                                species === "dragon"
                                    ? "#059669"
                                    : species === "fox"
                                      ? "#ea580c"
                                      : palette.main
                            }
                            strokeWidth="4.5"
                            fill="none"
                            strokeLinecap="round"
                        />
                    )}

                    {/* Badan dan perut (bergetar kecil saat lapar) */}
                    <g className={isHungry && animated ? "junso-pet-rumble" : undefined}>
                        <ellipse
                            cx="48"
                            cy="70"
                            rx="22"
                            ry="15"
                            fill={species === "panda" ? "#0f172a" : palette.main}
                            stroke={species === "rabbit" ? "#cbd5e1" : "none"}
                            strokeWidth="1.2"
                        />
                        <ellipse cx="48" cy="72" rx="13" ry="10" fill={palette.inner} />
                    </g>

                    {/* Aksesori leher dan dada (mengikuti gerakan badan) */}
                    <g>{renderAccessory("neck")}</g>

                    {/* Grup Kepala (menoleh ke arah makanan saat lapar, merunduk saat sakit, mengangguk saat pakai headphone) */}
                    <g transform={headTransform}>
                        <g key={`hn-${accessoryMotionKey}`} className={headNodClass}>
                            {/* Surai Singa (mengembang ringan saat memakai Mahkota Raja Singa) */}
                            {species === "lion" && (
                                <circle
                                    key={`mn-${accessoryMotionKey}`}
                                    cx="48"
                                    cy="46"
                                    r="28"
                                    fill="#b45309"
                                    className={manePuffClass}
                                />
                            )}

                            {/* Telinga / Tanduk per spesies (terkulai saat sakit; pita kelinci berada di grup telinga kanan) */}
                            {species === "dragon" ? (
                                <g>
                                    <g transform={earDroopLeft}>
                                        <path d="M31 31 L25 18 L39 27 Z" fill="#f2b544" />
                                    </g>
                                    <g transform={earDroopRight}>
                                        <path d="M65 31 L71 18 L57 27 Z" fill="#f2b544" />
                                    </g>
                                </g>
                            ) : species === "rabbit" ? (
                                <g>
                                    <g transform={earDroopLeft}>
                                        <ellipse cx="36" cy="21" rx="6.5" ry="15" fill="#f8fafc" stroke="#cbd5e1" strokeWidth="1.2" />
                                        <ellipse cx="36" cy="22" rx="3.2" ry="10" fill="#fda4af" />
                                    </g>
                                    <g transform={earDroopRight}>
                                        <ellipse cx="60" cy="21" rx="6.5" ry="15" fill="#f8fafc" stroke="#cbd5e1" strokeWidth="1.2" />
                                        <ellipse cx="60" cy="22" rx="3.2" ry="10" fill="#fda4af" />
                                        {renderAccessory("ear")}
                                    </g>
                                </g>
                            ) : species === "panda" ? (
                                <g>
                                    <g transform={earDroopLeft}>
                                        <circle cx="29" cy="28" r="8.5" fill="#0f172a" />
                                    </g>
                                    <g transform={earDroopRight}>
                                        <circle cx="67" cy="28" r="8.5" fill="#0f172a" />
                                    </g>
                                </g>
                            ) : species === "lion" ? (
                                <g>
                                    <g transform={earDroopLeft}>
                                        <circle cx="29" cy="29" r="7" fill="#f59e0b" />
                                        <circle cx="29" cy="29" r="3.5" fill="#fde68a" />
                                    </g>
                                    <g transform={earDroopRight}>
                                        <circle cx="67" cy="29" r="7" fill="#f59e0b" />
                                        <circle cx="67" cy="29" r="3.5" fill="#fde68a" />
                                    </g>
                                </g>
                            ) : species === "owl" ? (
                                <g>
                                    <g transform={earDroopLeft}>
                                        <path d="M27 33 L24 19 L38 27 Z" fill="#4338ca" />
                                    </g>
                                    <g transform={earDroopRight}>
                                        <path d="M69 33 L72 19 L58 27 Z" fill="#4338ca" />
                                    </g>
                                </g>
                            ) : (
                                <g>
                                    <g transform={earDroopLeft}>
                                        <path d="M25 39 L24 18 L42 29 Z" fill={palette.main} />
                                        <path d="M28 35 L28 23 L38 29 Z" fill={palette.earIn} />
                                    </g>
                                    <g transform={earDroopRight}>
                                        <path d="M71 39 L72 18 L54 29 Z" fill={palette.main} />
                                        <path d="M68 35 L68 23 L58 29 Z" fill={palette.earIn} />
                                    </g>
                                </g>
                            )}

                            {/* Kepala */}
                            <circle
                                cx="48"
                                cy="46"
                                r="23"
                                fill={palette.main}
                                stroke={isLightBody ? "#cbd5e1" : "none"}
                                strokeWidth="1.3"
                            />

                            {species === "panda" && (
                                <g fill="#0f172a">
                                    <ellipse cx="38" cy="45" rx="6.5" ry="5.4" transform="rotate(-18 38 45)" />
                                    <ellipse cx="58" cy="45" rx="6.5" ry="5.4" transform="rotate(18 58 45)" />
                                </g>
                            )}
                            {species === "owl" && (
                                <g fill="#eef2ff">
                                    <circle cx="39" cy="44" r="8.2" />
                                    <circle cx="57" cy="44" r="8.2" />
                                </g>
                            )}

                            {species === "shiba" || species === "fox" ? (
                                <path
                                    d="M27 50 Q48 42 69 50 Q66 67 48 68 Q30 67 27 50 Z"
                                    fill={palette.muzzle}
                                />
                            ) : species !== "owl" ? (
                                <ellipse cx="48" cy="54" rx="14" ry="10" fill={palette.muzzle} />
                            ) : null}

                            <circle cx="32" cy="52" r="3.2" fill="#fda4af" opacity={isSick ? "0.35" : "0.65"} />
                            <circle cx="64" cy="52" r="3.2" fill="#fda4af" opacity={isSick ? "0.35" : "0.65"} />

                            {(species === "cat" || species === "rabbit") && (
                                <g stroke="#92400e" strokeWidth="1.2" strokeLinecap="round" opacity="0.55">
                                    <line x1="21" y1="50" x2="29" y2="51" />
                                    <line x1="22" y1="54" x2="29" y2="54" />
                                    <line x1="75" y1="50" x2="67" y2="51" />
                                    <line x1="74" y1="54" x2="67" y2="54" />
                                </g>
                            )}

                            {/* Mata sesuai kondisi */}
                            {isSick ? (
                                <g>
                                    <circle cx="39" cy="45.5" r="2.8" fill={species === "panda" ? "#ffffff" : "#0f172a"} />
                                    <circle cx="57" cy="45.5" r="2.8" fill={species === "panda" ? "#ffffff" : "#0f172a"} />
                                    <path
                                        d="M34.5 43.2 L43.5 44.8 M61.5 43.2 L52.5 44.8"
                                        stroke={species === "panda" ? "#ffffff" : "#0f172a"}
                                        strokeWidth="2"
                                        strokeLinecap="round"
                                    />
                                </g>
                            ) : mood === "happy" || hopping || eating || recovering || health === "full" || health === "recovered" ? (
                                <g
                                    stroke={species === "panda" ? "#ffffff" : "#0f172a"}
                                    strokeWidth="2.4"
                                    fill="none"
                                    strokeLinecap="round"
                                >
                                    <path d="M35 45 Q39 40 43 45" />
                                    <path d="M53 45 Q57 40 61 45" />
                                </g>
                            ) : (
                                <g className={animated ? "junso-pet-blink" : undefined}>
                                    <circle cx="39" cy="44" r="3.4" fill={species === "panda" ? "#ffffff" : "#0f172a"} />
                                    <circle cx="57" cy="44" r="3.4" fill={species === "panda" ? "#ffffff" : "#0f172a"} />
                                    {species !== "panda" && (
                                        <>
                                            <circle cx="40.2" cy="42.8" r="1.1" fill="#ffffff" />
                                            <circle cx="58.2" cy="42.8" r="1.1" fill="#ffffff" />
                                        </>
                                    )}
                                </g>
                            )}

                            {/* Aksesori mata & pipi (tidak pernah menutupi mulut atau termometer) */}
                            {renderAccessory("eyes")}
                            {renderAccessory("cheek")}

                            {/* Paruh Burung Hantu atau Hidung & Mulut */}
                            {species === "owl" ? (
                                <polygon points="48,54 44,48 52,48" fill="#f59e0b" />
                            ) : (
                                <>
                                    <polygon points="48,51 45,48.5 51,48.5" fill="#0f172a" />
                                    {eating ? (
                                        <ellipse cx="48" cy="56" rx="3.4" ry="2.7" fill="#c8102e" />
                                    ) : isSick ? (
                                        <path
                                            d="M44 56.5 Q48 54.5 52 56.5"
                                            stroke="#0f172a"
                                            strokeWidth="1.7"
                                            fill="none"
                                            strokeLinecap="round"
                                        />
                                    ) : isHungry && !hopping ? (
                                        <circle cx="48" cy="56" r="2.3" fill="#0f172a" />
                                    ) : (
                                        <path
                                            d="M43 54 Q48 59 53 54"
                                            stroke="#0f172a"
                                            strokeWidth="1.9"
                                            fill="none"
                                            strokeLinecap="round"
                                        />
                                    )}
                                </>
                            )}

                            {/* Termometer kecil di mulut saat sakit; lepas lembut saat sembuh */}
                            {(isSick || recovering) && (
                                <g
                                    className={recovering ? "junso-thermo-off" : undefined}
                                    transform="translate(50 54.5) rotate(18)"
                                >
                                    <rect
                                        x="0"
                                        y="0"
                                        width="16"
                                        height="4"
                                        rx="2"
                                        fill="#ffffff"
                                        stroke="#64748b"
                                        strokeWidth="1"
                                    />
                                    <rect x="2" y="1.3" width="9" height="1.4" rx="0.7" fill="#c8102e" />
                                    <circle cx="14.5" cy="2" r="2.2" fill="#c8102e" />
                                </g>
                            )}

                            {/* Aksesori kepala & mahkota */}
                            {renderAccessory("crown")}
                        </g>
                    </g>
                </g>
            </g>

            {/* Lapisan pucat murni berbasis opacity (tanpa filter grayscale) saat hewan sakit */}
            <rect
                x="5"
                y="5"
                width="86"
                height="86"
                rx="15"
                fill="#f4f6fa"
                className="pointer-events-none transition-opacity duration-500"
                opacity={isSick ? 0.34 : 0}
            />

            {level >= 4 && !isSick && (
                <path
                    d="M78 14 L79.6 17.4 L83.4 17.9 L80.6 20.5 L81.3 24.2 L78 22.4 L74.7 24.2 L75.4 20.5 L72.6 17.9 L76.4 17.4 Z"
                    fill="#f2b544"
                    className={animated ? "junso-pet-twinkle" : undefined}
                />
            )}
        </svg>
    );
}

/**
 * Kartu Teman Kerja JUNSO:
 * - Telur 1 minggu -> menetas jadi 1 dari 8 spesies unik -> aturan makan harian WIB (kenyang, lapar, sakit, sembuh).
 * - Dua pilihan makanan berbentuk sama + Bubur Hangat gratis saat sakit dan koin kurang.
 * - Panel Aksesori dan Nama dengan pratinjau langsung pada hewan sebelum dibeli, 32 aksesori khas, lencana, dan Top 3.
 */
export function PetCard({
    pet,
    leaderboard,
    className = "",
}: {
    pet: PetProfile;
    leaderboard: LeaderboardRow[];
    className?: string;
}) {
    const cardRef = useRef<HTMLDivElement>(null);
    const [inView, setInView] = useState(true);
    const [tabHidden, setTabHidden] = useState(false);

    const [customize, setCustomize] = useState(false);
    const [busy, setBusy] = useState(false);
    const [nameInput, setNameInput] = useState(pet.pet_name);
    const [cracks, setCracks] = useState(0);
    const [shaking, setShaking] = useState(false);
    const [bursting, setBursting] = useState(false);
    const [eggPreview, setEggPreview] = useState<"almost" | "burst" | null>(
        null,
    );
    const [localStatePreview, setLocalStatePreview] = useState<
        "hungry" | "sick" | "recover" | null
    >(null);
    const [previewAccessory, setPreviewAccessory] =
        useState<PetAccessory | null>(null);
    const [equippingAnim, setEquippingAnim] = useState(false);
    const [accMotionKey, setAccMotionKey] = useState(1);

    const [justHatchedAnim, setJustHatchedAnim] = useState(false);
    const [hopping, setHopping] = useState(false);
    const [eatingAnim, setEatingAnim] = useState(false);
    const [eatingIcon, setEatingIcon] = useState<string | null>(null);
    const [recoveringAnim, setRecoveringAnim] = useState(false);
    const [popText, setPopText] = useState<string | null>(null);
    const [cheer, setCheer] = useState<string | null>(null);

    const cheerIdx = useRef(0);
    const hopTimer = useRef<number | null>(null);
    const eatTimer = useRef<number | null>(null);
    const recoverTimer = useRef<number | null>(null);
    const equipTimer = useRef<number | null>(null);
    const cheerTimer = useRef<number | null>(null);
    const previewTimer = useRef<number | null>(null);

    useEffect(() => {
        setNameInput(pet.pet_name);
    }, [pet.pet_name]);

    // Jeda seluruh animasi saat kartu di luar layar atau tab browser tidak aktif.
    useEffect(() => {
        const el = cardRef.current;
        let obs: IntersectionObserver | null = null;
        if (el && typeof IntersectionObserver !== "undefined") {
            obs = new IntersectionObserver(
                (entries) => {
                    const visible = entries.some((e) => e.isIntersecting);
                    setInView(visible);
                },
                { threshold: 0.05 },
            );
            obs.observe(el);
        }
        const onVis = () => setTabHidden(document.visibilityState !== "visible");
        onVis();
        document.addEventListener("visibilitychange", onVis);
        return () => {
            obs?.disconnect();
            document.removeEventListener("visibilitychange", onVis);
        };
    }, []);

    useEffect(() => {
        return () => {
            if (hopTimer.current) window.clearTimeout(hopTimer.current);
            if (eatTimer.current) window.clearTimeout(eatTimer.current);
            if (recoverTimer.current) window.clearTimeout(recoverTimer.current);
            if (equipTimer.current) window.clearTimeout(equipTimer.current);
            if (cheerTimer.current) window.clearTimeout(cheerTimer.current);
            if (previewTimer.current) window.clearTimeout(previewTimer.current);
        };
    }, []);

    const serverHealth: PetHealth =
        pet.health ??
        (!pet.hatched ? "egg" : pet.fed_today ? "full" : "hungry");
    const effectiveHealth: PetHealth =
        localStatePreview === "sick"
            ? "sick"
            : localStatePreview === "hungry"
              ? "hungry"
              : localStatePreview === "recover"
                ? "recovered"
                : serverHealth;

    const displayedAccessory = previewAccessory ?? pet.accessory;
    const animPaused = !inView || tabHidden;

    // Gerak khas aksesori: saat terlihat, saat diketuk, lalu paling sering tiap 8 detik (berhenti saat sakit/tersembunyi).
    useEffect(() => {
        if (
            !pet.hatched ||
            animPaused ||
            effectiveHealth === "sick" ||
            displayedAccessory === "none"
        ) {
            return;
        }
        setAccMotionKey((k) => k + 1);
        const id = window.setInterval(() => {
            setAccMotionKey((k) => k + 1);
        }, 8000);
        return () => window.clearInterval(id);
    }, [pet.hatched, animPaused, effectiveHealth, displayedAccessory]);

    const triggerReaction = (badge: string, message?: string) => {
        if (hopTimer.current) window.clearTimeout(hopTimer.current);
        if (cheerTimer.current) window.clearTimeout(cheerTimer.current);
        setHopping(false);
        setPopText(null);
        window.requestAnimationFrame(() => {
            setHopping(true);
            setPopText(badge);
        });
        if (message) setCheer(message);
        hopTimer.current = window.setTimeout(() => {
            setHopping(false);
            setPopText(null);
        }, 950);
        if (message) {
            cheerTimer.current = window.setTimeout(() => setCheer(null), 2400);
        }
    };

    const runEggPreview = (mode: "almost" | "burst") => {
        if (previewTimer.current) window.clearTimeout(previewTimer.current);
        setEggPreview(null);
        window.requestAnimationFrame(() => setEggPreview(mode));
        previewTimer.current = window.setTimeout(
            () => setEggPreview(null),
            mode === "burst" ? 1300 : 2800,
        );
    };

    const runLocalRecoverPreview = () => {
        setLocalStatePreview("recover");
        if (recoverTimer.current) window.clearTimeout(recoverTimer.current);
        setRecoveringAnim(false);
        window.requestAnimationFrame(() => setRecoveringAnim(true));
        recoverTimer.current = window.setTimeout(
            () => setRecoveringAnim(false),
            1500,
        );
    };

    const doHatch = () => {
        if (busy || !pet.hatch_ready) return;
        setBusy(true);
        setBursting(true);
        window.setTimeout(() => {
            router.post(
                "/absensi/pet/tetaskan",
                {},
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        setCracks(0);
                        setBursting(false);
                        setJustHatchedAnim(true);
                        window.setTimeout(() => setJustHatchedAnim(false), 900);
                        triggerReaction("+10 XP", "Telur menetas.");
                    },
                    onError: () => setBursting(false),
                    onFinish: () => setBusy(false),
                },
            );
        }, 850);
    };

    const tapEgg = () => {
        if (busy) return;
        setShaking(false);
        window.requestAnimationFrame(() => setShaking(true));
        window.setTimeout(() => setShaking(false), 450);

        if (!pet.hatch_ready) {
            const remain = Math.max(1, pet.hatch_target_days - pet.hatch_days);
            triggerReaction(
                `Sisa ${remain} hari`,
                `Tinggal ${remain} hari hadir lagi sampai siap menetas.`,
            );
            return;
        }

        const next = cracks + 1;
        if (next >= 3) {
            setCracks(2);
            doHatch();
        } else {
            setCracks(next);
        }
    };

    const petTouch = () => {
        if (effectiveHealth !== "sick" && displayedAccessory !== "none") {
            setAccMotionKey((k) => k + 1);
        }
        if (effectiveHealth === "sick") {
            triggerReaction(
                "Butuh makan",
                `${pet.pet_name} butuh makan hari ini supaya cepat sembuh.`,
            );
            return;
        }
        const msg = PET_CHEERS[cheerIdx.current % PET_CHEERS.length];
        cheerIdx.current += 1;
        triggerReaction("Senang", msg);
    };

    const postUpdate = (payload: {
        pet_name?: string;
        accessory?: string;
    }) => {
        setBusy(true);
        router.post("/absensi/pet", payload, {
            preserveScroll: true,
            onSuccess: (page) => {
                const flash = (
                    page.props as { flash?: { error?: string | null } }
                )?.flash;
                if (flash?.error) return;
                if (payload.accessory !== undefined) {
                    setPreviewAccessory(null);
                    if (equipTimer.current) window.clearTimeout(equipTimer.current);
                    setEquippingAnim(false);
                    window.requestAnimationFrame(() => {
                        setEquippingAnim(true);
                        setAccMotionKey((k) => k + 1);
                    });
                    equipTimer.current = window.setTimeout(
                        () => setEquippingAnim(false),
                        820,
                    );
                    triggerReaction("Pas");
                }
            },
            onFinish: () => setBusy(false),
        });
    };

    const foodInfo = pet.food ?? {
        icon: "fish",
        daily: "Makanan Harian",
        feast: "Porsi Spesial",
    };

    const feed = (meal: "daily" | "feast" | "porridge" = "daily") => {
        if (busy) return;
        const wasSick = serverHealth === "sick";
        setBusy(true);
        router.post(
            "/absensi/pet/makan",
            { meal },
            {
                preserveScroll: true,
                onSuccess: (page) => {
                    const flash = (
                        page.props as { flash?: { error?: string | null } }
                    )?.flash;
                    if (flash?.error) return;
                    setLocalStatePreview(null);
                    if (eatTimer.current) window.clearTimeout(eatTimer.current);
                    setEatingIcon(meal === "porridge" ? "porridge" : foodInfo.icon);
                    setEatingAnim(false);
                    window.requestAnimationFrame(() => setEatingAnim(true));
                    eatTimer.current = window.setTimeout(() => {
                        setEatingAnim(false);
                        setEatingIcon(null);
                        if (wasSick) {
                            if (recoverTimer.current) {
                                window.clearTimeout(recoverTimer.current);
                            }
                            setRecoveringAnim(true);
                            recoverTimer.current = window.setTimeout(
                                () => setRecoveringAnim(false),
                                1500,
                            );
                        }
                    }, 880);

                    const badge =
                        meal === "porridge"
                            ? "Sembuh"
                            : meal === "feast"
                              ? "+20 XP"
                              : "+5 XP";
                    const message = wasSick
                        ? `${pet.pet_name} sudah sembuh`
                        : `${pet.pet_name} sudah kenyang`;
                    triggerReaction(badge, message);
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    // --- MODE TELUR MISTERI (pengeraman 1 minggu / 6 hari hadir) ---
    if (!pet.hatched) {
        const displayStage: EggStage =
            eggPreview === "almost" ? "almost" : pet.egg_stage;
        const isBursting = bursting || eggPreview === "burst";
        const eggHint = cheer
            ? cheer
            : pet.hatch_ready
              ? cracks === 0
                  ? "Pengeraman 1 minggu selesai. Ketuk telur 3 kali untuk memecahkannya."
                  : cracks === 1
                    ? "Cangkang mulai retak. Ketuk 2 kali lagi."
                    : "Ketuk sekali lagi untuk menetaskan hewan Anda."
              : pet.speech;

        return (
            <div
                ref={cardRef}
                data-anim-paused={animPaused ? "1" : undefined}
                className={className}
            >
                <SectionCard
                    title="Teman Kerja JUNSO"
                    className="flex h-full flex-col"
                    action={
                        <span className="text-[13px] font-medium text-text-secondary tabular-nums">
                            {pet.hatch_days}/{pet.hatch_target_days} hari
                        </span>
                    }
                >
                    <div className="flex flex-1 flex-col justify-between gap-4">
                        <div className="flex flex-col items-center gap-4 text-center min-[380px]:flex-row min-[380px]:items-start min-[380px]:text-left">
                            <button
                                type="button"
                                onClick={tapEgg}
                                disabled={busy}
                                aria-label={
                                    pet.hatch_ready
                                        ? "Ketuk telur 3 kali untuk memecahkannya"
                                        : "Ketuk telur untuk melihat reaksi pengeraman"
                                }
                                className="relative shrink-0 cursor-pointer rounded-2xl focus-visible:outline-2 focus-visible:outline-navy"
                            >
                                <MysteryEggSvg
                                    stage={displayStage}
                                    cracks={cracks}
                                    shaking={shaking}
                                    bursting={isBursting}
                                    size={90}
                                />
                                {popText && (
                                    <span
                                        aria-hidden
                                        className="junso-pet-pop pointer-events-none absolute -top-1 left-1/2 rounded-md bg-navy px-2 py-0.5 text-[13px] font-semibold whitespace-nowrap text-white"
                                    >
                                        {popText}
                                    </span>
                                )}
                            </button>
                            <div className="w-full min-w-0 flex-1 space-y-2.5">
                                <p className="text-[16px] font-semibold text-text-primary">
                                    {pet.hatch_ready
                                        ? "Telur siap menetas"
                                        : pet.egg_stage === "almost"
                                          ? "Telur hampir menetas"
                                          : "Telur dalam pengeraman"}
                                </p>
                                <p className="text-[13px] leading-relaxed text-text-secondary">
                                    {eggHint}
                                </p>
                                <div className="grid grid-cols-6 gap-1">
                                    {Array.from(
                                        { length: pet.hatch_target_days },
                                        (_, i) => (
                                            <div
                                                key={i}
                                                className={`h-1.5 rounded-full ${
                                                    i < pet.hatch_days
                                                        ? "bg-navy"
                                                        : "bg-surface-muted"
                                                }`}
                                            />
                                        ),
                                    )}
                                </div>
                                <p className="text-[13px] text-text-muted">
                                    Poin, makan harian, dan aksesori aktif
                                    setelah telur menetas.
                                </p>

                                {pet.hatch_ready ? (
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={cracks >= 2 ? doHatch : tapEgg}
                                        className={`${btn.primary} w-full min-[380px]:w-auto`}
                                    >
                                        <Sparkles className="h-4 w-4" />
                                        {busy
                                            ? "Menetaskan..."
                                            : cracks === 0
                                              ? "Ketuk Telur (1/3)"
                                              : cracks === 1
                                                ? "Ketuk Lagi (2/3)"
                                                : "Pecahkan Telur"}
                                    </button>
                                ) : pet.can_preview_states ? (
                                    <div className="flex flex-wrap justify-center gap-2 pt-0.5 min-[380px]:justify-start">
                                        <button
                                            type="button"
                                            onClick={() => runEggPreview("almost")}
                                            className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[13px] font-medium text-text-secondary hover:bg-surface-muted hover:text-navy"
                                        >
                                            Pratinjau mau netes
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => runEggPreview("burst")}
                                            className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-[13px] font-medium text-text-secondary hover:bg-surface-muted hover:text-navy"
                                        >
                                            Pratinjau netes
                                        </button>
                                    </div>
                                ) : null}
                            </div>
                        </div>

                        {leaderboard.length > 0 && (
                            <Top3CompactList leaderboard={leaderboard} />
                        )}
                    </div>
                </SectionCard>
            </div>
        );
    }

    // --- MODE HEWAN SUDAH MENETAS ---
    const feastCost = pet.feast_cost ?? 35;
    const canFeedDaily =
        !pet.fed_today && (pet.free_feed_today || pet.coins >= pet.feed_cost);
    const canFeedFeast = !pet.fed_today && pet.coins >= feastCost;
    const dailyShortfall = Math.max(0, pet.feed_cost - pet.coins);
    const feastShortfall = Math.max(0, feastCost - pet.coins);
    const showPorridge = Boolean(pet.porridge_available) && !pet.fed_today;

    const conditionLabel =
        effectiveHealth === "sick"
            ? "Sakit"
            : effectiveHealth === "hungry"
              ? "Lapar"
              : effectiveHealth === "recovered"
                ? "Sembuh"
                : "Kenyang";

    const conditionTone =
        effectiveHealth === "sick"
            ? "text-danger"
            : effectiveHealth === "hungry"
              ? "text-text-secondary"
              : "text-success";

    const conditionMessage =
        cheer ??
        (localStatePreview === "sick"
            ? `${pet.pet_name} sakit karena kemarin belum makan`
            : localStatePreview === "hungry"
              ? `${pet.pet_name} lapar, beri makan hari ini supaya besok tidak sakit`
              : localStatePreview === "recover"
                ? `${pet.pet_name} sudah sembuh`
                : pet.speech);

    const paidAccessories = pet.accessories.filter((a) => a.key !== "none");
    const previewMeta = previewAccessory
        ? pet.accessories.find((a) => a.key === previewAccessory) ?? null
        : null;
    const earnedBadges = pet.badges.filter((b) => b.earned);

    return (
        <div
            ref={cardRef}
            data-anim-paused={animPaused ? "1" : undefined}
            className={className}
        >
            <SectionCard
                title="Teman Kerja JUNSO"
                className="flex h-full flex-col"
                action={
                    <span className="inline-flex items-center gap-1.5 text-[14px] font-semibold text-text-primary tabular-nums">
                        <Coins className="h-4 w-4 text-gold" aria-hidden />
                        {pet.coins.toLocaleString("id-ID")} Koin
                    </span>
                }
            >
                <div className="flex flex-1 flex-col gap-4">
                    {/* 1. Hewan + Nama + Kondisi + Level + Bilah XP */}
                    <div className="flex flex-col items-center gap-3.5 text-center min-[380px]:flex-row min-[380px]:items-start min-[380px]:text-left">
                        <button
                            type="button"
                            onClick={petTouch}
                            title={`Elus ${pet.pet_name}`}
                            aria-label={`Elus ${pet.pet_name}`}
                            className={`relative shrink-0 cursor-pointer rounded-2xl focus-visible:outline-2 focus-visible:outline-navy ${justHatchedAnim ? "junso-pet-reveal" : ""}`}
                        >
                            <PetAvatar
                                species={pet.species}
                                accessory={displayedAccessory}
                                mood={pet.mood}
                                health={effectiveHealth}
                                level={pet.level}
                                size={92}
                                animated
                                hopping={hopping}
                                eating={eatingAnim}
                                recovering={recoveringAnim}
                                equipping={equippingAnim}
                                accessoryMotionKey={accMotionKey}
                            />

                            {/* Gelembung pikiran makanan khas saat lapar */}
                            {effectiveHealth === "hungry" && !eatingAnim && (
                                <span
                                    aria-hidden
                                    className="pointer-events-none absolute -top-2 -right-2 inline-flex h-7 w-7 items-center justify-center rounded-full border border-border-subtle bg-surface"
                                >
                                    <PetFoodIcon icon={foodInfo.icon} size={15} />
                                </span>
                            )}

                            {/* Animasi makanan melayang ke mulut */}
                            {eatingAnim && eatingIcon && (
                                <span
                                    aria-hidden
                                    className="junso-food-fly pointer-events-none absolute top-1/2 left-1/2 -mt-3 -ml-3 inline-flex h-6 w-6 items-center justify-center rounded-full border border-border-subtle bg-surface"
                                >
                                    <PetFoodIcon icon={eatingIcon} size={16} />
                                </span>
                            )}

                            {popText && (
                                <span
                                    aria-hidden
                                    className="junso-pet-pop pointer-events-none absolute -top-1 left-1/2 rounded-md bg-navy px-2 py-0.5 text-[13px] font-semibold whitespace-nowrap text-white"
                                >
                                    {popText}
                                </span>
                            )}
                        </button>

                        <div className="w-full min-w-0 flex-1 space-y-2">
                            <div className="flex flex-wrap items-baseline justify-center gap-x-2.5 gap-y-0.5 min-[380px]:justify-between">
                                <div className="flex items-baseline gap-2">
                                    <p className="truncate text-[16px] font-semibold text-text-primary">
                                        {pet.pet_name}
                                    </p>
                                    <span
                                        className={`text-[13px] font-semibold ${conditionTone}`}
                                    >
                                        {conditionLabel}
                                    </span>
                                </div>
                                <span className="text-[13px] text-text-muted tabular-nums">
                                    Lv. {pet.level} {pet.level_title}
                                </span>
                            </div>

                            <p className="text-[13px] leading-relaxed text-text-secondary">
                                {conditionMessage}
                            </p>

                            <div className="space-y-1">
                                <div className="flex items-center justify-between gap-2 text-[13px] text-text-muted tabular-nums">
                                    <span>
                                        {pet.xp.toLocaleString("id-ID")} XP
                                    </span>
                                    <span>
                                        {pet.next_level_xp !== null
                                            ? `Target ${pet.next_level_xp.toLocaleString("id-ID")} XP`
                                            : "Level maksimal"}
                                    </span>
                                </div>
                                <div className="h-1.5 w-full overflow-hidden rounded-full bg-surface-muted">
                                    <div
                                        className="h-full rounded-full bg-navy transition-all duration-300"
                                        style={{ width: `${pet.progress_pct}%` }}
                                    />
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* 2. Pilihan makanan (tepat di bawah hewan, kedua opsi berbentuk identik) */}
                    {pet.fed_today ? (
                        <p className="rounded-lg border border-border-subtle bg-surface-muted/50 px-3 py-2 text-[13px] text-text-secondary">
                            {effectiveHealth === "recovered"
                                ? `${pet.pet_name} sudah sembuh dan makan hari ini.`
                                : "Sudah makan hari ini. Beri makan lagi besok."}
                        </p>
                    ) : (
                        <div className="space-y-2">
                            {showPorridge && (
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => feed("porridge")}
                                    className="flex min-h-[48px] w-full cursor-pointer items-center gap-3 rounded-lg border border-navy bg-surface px-3 py-2.5 text-left transition-colors hover:bg-surface-muted disabled:pointer-events-none disabled:opacity-60"
                                >
                                    <PetFoodIcon icon="porridge" size={20} />
                                    <span className="min-w-0 flex-1 leading-tight">
                                        <span className="block text-[14px] font-semibold text-text-primary">
                                            Bubur Hangat
                                        </span>
                                        <span className="mt-0.5 block text-[13px] text-text-secondary">
                                            Gratis, 0 XP, langsung sembuhkan{" "}
                                            {pet.pet_name}
                                        </span>
                                    </span>
                                </button>
                            )}

                            <div className="grid grid-cols-1 gap-2 min-[380px]:grid-cols-2">
                                <button
                                    type="button"
                                    disabled={busy || !canFeedDaily}
                                    onClick={() => feed("daily")}
                                    className={`flex min-h-[52px] items-center gap-2.5 rounded-lg border px-3 py-2 text-left transition-colors ${
                                        canFeedDaily
                                            ? "cursor-pointer border-border-subtle bg-surface text-text-primary hover:border-navy hover:bg-surface-muted/40"
                                            : "cursor-not-allowed border-border-subtle bg-surface-muted/70 text-text-muted"
                                    }`}
                                >
                                    <PetFoodIcon icon={foodInfo.icon} size={20} />
                                    <span className="min-w-0 flex-1 leading-tight">
                                        <span className="block truncate text-[14px] font-semibold">
                                            {foodInfo.daily}
                                        </span>
                                        <span className="mt-0.5 block text-[13px] text-text-muted tabular-nums">
                                            {canFeedDaily
                                                ? pet.free_feed_today
                                                    ? "Gratis, +5 XP"
                                                    : `${pet.feed_cost} koin, +5 XP`
                                                : `Kurang ${dailyShortfall} koin`}
                                        </span>
                                    </span>
                                </button>

                                <button
                                    type="button"
                                    disabled={busy || !canFeedFeast}
                                    onClick={() => feed("feast")}
                                    className={`flex min-h-[52px] items-center gap-2.5 rounded-lg border px-3 py-2 text-left transition-colors ${
                                        canFeedFeast
                                            ? "cursor-pointer border-border-subtle bg-surface text-text-primary hover:border-navy hover:bg-surface-muted/40"
                                            : "cursor-not-allowed border-border-subtle bg-surface-muted/70 text-text-muted"
                                    }`}
                                >
                                    <Sparkles
                                        className={`h-5 w-5 shrink-0 ${canFeedFeast ? "text-gold" : "text-text-muted"}`}
                                        aria-hidden
                                    />
                                    <span className="min-w-0 flex-1 leading-tight">
                                        <span className="block truncate text-[14px] font-semibold">
                                            {foodInfo.feast}
                                        </span>
                                        <span className="mt-0.5 block text-[13px] text-text-muted tabular-nums">
                                            {canFeedFeast
                                                ? `${feastCost} koin, +20 XP`
                                                : `Kurang ${feastShortfall} koin`}
                                        </span>
                                    </span>
                                </button>
                            </div>
                        </div>
                    )}

                    {/* 3. Aksesori dan Nama */}
                    <div>
                        <button
                            type="button"
                            onClick={() => {
                                setNameInput(pet.pet_name);
                                setPreviewAccessory(null);
                                setCustomize((v) => !v);
                            }}
                            className={`${btn.secondary} w-full justify-center text-[13px]`}
                            aria-expanded={customize}
                        >
                            <SlidersHorizontal className="h-4 w-4" />
                            <span>
                                {customize ? "Tutup Aksesori dan Nama" : "Aksesori dan Nama"}
                            </span>
                        </button>

                        {customize && (
                            <div className="mt-3 space-y-3 rounded-lg border border-border-subtle bg-surface-muted/40 p-3">
                                <form
                                    className="flex flex-col gap-2 min-[360px]:flex-row min-[360px]:items-center"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        if (nameInput.trim()) {
                                            postUpdate({
                                                pet_name: nameInput.trim(),
                                            });
                                        }
                                    }}
                                >
                                    <input
                                        type="text"
                                        maxLength={40}
                                        value={nameInput}
                                        onChange={(e) =>
                                            setNameInput(e.target.value)
                                        }
                                        placeholder="Nama peliharaan"
                                        aria-label="Nama peliharaan"
                                        className={`${field} flex-1`}
                                    />
                                    <button
                                        type="submit"
                                        disabled={
                                            busy ||
                                            nameInput.trim() === "" ||
                                            nameInput.trim() === pet.pet_name
                                        }
                                        className={`${btn.secondary} shrink-0 justify-center text-[13px]`}
                                    >
                                        Simpan
                                    </button>
                                </form>

                                <div className="space-y-2">
                                    <div className="flex items-center justify-between gap-2">
                                        <p className="text-[13px] font-semibold text-text-secondary">
                                            Aksesori {pet.species_label}
                                        </p>
                                        {pet.accessory !== "none" && (
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() =>
                                                    postUpdate({
                                                        accessory: "none",
                                                    })
                                                }
                                                className="text-[13px] font-medium text-navy hover:underline"
                                            >
                                                Lepas aksesori
                                            </button>
                                        )}
                                    </div>

                                    <div className="grid grid-cols-1 gap-2">
                                        {paidAccessories.map((acc) => {
                                            const isPreviewing =
                                                previewAccessory === acc.key;
                                            const shortfall = Math.max(
                                                0,
                                                acc.cost - pet.coins,
                                            );
                                            const statusLabel = acc.equipped
                                                ? "Dipakai"
                                                : acc.unlocked
                                                  ? "Pakai"
                                                  : acc.can_buy
                                                    ? "Beli"
                                                    : `Kurang ${shortfall} koin`;

                                            return (
                                                <button
                                                    key={acc.key}
                                                    type="button"
                                                    onClick={() => {
                                                        setPreviewAccessory(
                                                            acc.key === pet.accessory
                                                                ? null
                                                                : acc.key,
                                                        );
                                                        setAccMotionKey(
                                                            (k) => k + 1,
                                                        );
                                                    }}
                                                    className={`flex cursor-pointer items-center gap-3 rounded-lg border px-2.5 py-2 text-left transition-colors ${
                                                        isPreviewing
                                                            ? "border-navy bg-surface ring-1 ring-navy"
                                                            : acc.equipped
                                                              ? "border-navy bg-surface"
                                                              : "border-border-subtle bg-surface hover:border-navy/40"
                                                    }`}
                                                >
                                                    <AccessoryThumb
                                                        accessory={acc.key}
                                                        size={34}
                                                    />
                                                    <span className="min-w-0 flex-1 leading-tight">
                                                        <span className="block truncate text-[13px] font-medium text-text-primary">
                                                            {acc.label}
                                                        </span>
                                                        <span className="mt-0.5 block text-[13px] text-text-muted tabular-nums">
                                                            {acc.cost} koin
                                                        </span>
                                                    </span>
                                                    <span
                                                        className={`inline-flex shrink-0 items-center gap-1 text-[13px] font-medium whitespace-nowrap tabular-nums ${
                                                            acc.equipped
                                                                ? "text-navy"
                                                                : acc.unlocked ||
                                                                    acc.can_buy
                                                                  ? "text-text-primary"
                                                                  : "text-text-muted"
                                                        }`}
                                                    >
                                                        {acc.equipped && (
                                                            <Check
                                                                className="h-3.5 w-3.5"
                                                                aria-hidden
                                                            />
                                                        )}
                                                        {statusLabel}
                                                    </span>
                                                </button>
                                            );
                                        })}
                                    </div>

                                    {/* Bilah aksi pratinjau langsung pada hewan sebelum membeli/memakai */}
                                    {previewMeta && !previewMeta.equipped && (
                                        <div className="flex flex-wrap items-center justify-between gap-2.5 rounded-lg border border-navy/30 bg-surface px-3 py-2 text-[13px]">
                                            <div className="flex min-w-0 items-center gap-2.5">
                                                <PetAvatar
                                                    species={pet.species}
                                                    accessory={previewMeta.key}
                                                    mood={pet.mood}
                                                    health={effectiveHealth}
                                                    level={pet.level}
                                                    size={44}
                                                    animated={false}
                                                />
                                                <span className="min-w-0 text-text-secondary">
                                                    Pratinjau:{" "}
                                                    <strong className="font-semibold text-text-primary">
                                                        {previewMeta.label}
                                                    </strong>
                                                </span>
                                            </div>
                                            <div className="flex items-center gap-2">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setPreviewAccessory(null)
                                                    }
                                                    className="text-[13px] text-text-muted hover:text-text-primary"
                                                >
                                                    Batal
                                                </button>
                                                {previewMeta.unlocked ? (
                                                    <button
                                                        type="button"
                                                        disabled={busy}
                                                        onClick={() =>
                                                            postUpdate({
                                                                accessory:
                                                                    previewMeta.key,
                                                            })
                                                        }
                                                        className={`${btn.primary} h-8 px-3 text-[13px]`}
                                                    >
                                                        Pakai
                                                    </button>
                                                ) : previewMeta.can_buy ? (
                                                    <button
                                                        type="button"
                                                        disabled={busy}
                                                        onClick={() =>
                                                            postUpdate({
                                                                accessory:
                                                                    previewMeta.key,
                                                            })
                                                        }
                                                        className={`${btn.primary} h-8 px-3 text-[13px]`}
                                                    >
                                                        Beli ({previewMeta.cost}{" "}
                                                        koin)
                                                    </button>
                                                ) : (
                                                    <span className="text-[13px] text-text-muted tabular-nums">
                                                        Kurang{" "}
                                                        {previewMeta.cost -
                                                            pet.coins}{" "}
                                                        koin
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </div>
                        )}
                    </div>

                    {/* 4. Lencana disiplin */}
                    <div className="border-t border-border-subtle pt-3">
                        <div className="mb-2 flex items-baseline justify-between gap-2 text-[13px]">
                            <span className="inline-flex items-center gap-1.5 font-medium text-text-secondary">
                                <Award className="h-4 w-4 text-gold" aria-hidden />
                                Lencana ({earnedBadges.length}/{pet.badges.length})
                            </span>
                            <span className="text-text-muted tabular-nums">
                                {pet.month_points} poin bulan ini
                            </span>
                        </div>
                        <ul className="flex flex-wrap gap-x-3 gap-y-1.5 text-[13px]">
                            {pet.badges.map((b) => (
                                <li
                                    key={b.key}
                                    title={b.hint}
                                    className={`inline-flex items-center gap-1 ${
                                        b.earned
                                            ? "font-medium text-text-primary"
                                            : "text-text-muted"
                                    }`}
                                >
                                    {b.earned ? (
                                        <Check
                                            className="h-3.5 w-3.5 text-gold"
                                            aria-hidden
                                        />
                                    ) : (
                                        <span
                                            aria-hidden
                                            className="h-1.5 w-1.5 rounded-full bg-border-subtle"
                                        />
                                    )}
                                    {b.label}
                                </li>
                            ))}
                        </ul>
                    </div>

                    {/* 5. Top 3 disiplin bulan ini */}
                    {leaderboard.length > 0 && (
                        <Top3CompactList leaderboard={leaderboard} />
                    )}

                    {/* Pratinjau kondisi khusus lingkungan lokal (tidak tampil di produksi) */}
                    {pet.can_preview_states && (
                        <div className="flex flex-wrap items-center gap-1.5 border-t border-border-subtle pt-3 text-[13px]">
                            <span className="text-text-muted">
                                Pratinjau lokal:
                            </span>
                            <button
                                type="button"
                                onClick={() => setLocalStatePreview("hungry")}
                                className="rounded border border-border-subtle px-2 py-0.5 text-text-secondary hover:bg-surface-muted"
                            >
                                Lapar
                            </button>
                            <button
                                type="button"
                                onClick={() => setLocalStatePreview("sick")}
                                className="rounded border border-border-subtle px-2 py-0.5 text-text-secondary hover:bg-surface-muted"
                            >
                                Sakit
                            </button>
                            <button
                                type="button"
                                onClick={runLocalRecoverPreview}
                                className="rounded border border-border-subtle px-2 py-0.5 text-text-secondary hover:bg-surface-muted"
                            >
                                Sembuh
                            </button>
                            {localStatePreview && (
                                <button
                                    type="button"
                                    onClick={() => setLocalStatePreview(null)}
                                    className="text-navy hover:underline"
                                >
                                    Reset
                                </button>
                            )}
                        </div>
                    )}
                </div>
            </SectionCard>
        </div>
    );
}

function Top3CompactList({ leaderboard }: { leaderboard: LeaderboardRow[] }) {
    return (
        <div className="border-t border-border-subtle pt-3">
            <p className="mb-2 text-[13px] font-semibold text-text-secondary">
                Top 3 bulan ini
            </p>
            <ul className="space-y-2">
                {leaderboard.map((row) => (
                    <li
                        key={row.user_id}
                        className="flex items-center justify-between gap-2 text-[13px]"
                    >
                        <div className="flex min-w-0 items-center gap-2">
                            <span
                                className={`inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[13px] font-semibold tabular-nums ${
                                    row.rank === 1
                                        ? "bg-gold/25 text-text-primary"
                                        : "bg-surface-muted text-text-secondary"
                                }`}
                            >
                                {row.rank}
                            </span>
                            <span className="relative inline-flex shrink-0">
                                <RolePersonAvatar
                                    variant="karyawan"
                                    avatarUrl={row.avatar_url}
                                    preset={row.avatar_preset}
                                    size="sm"
                                    title={row.name}
                                />
                                <PetFaceIcon
                                    species={row.species}
                                    accessory={row.accessory}
                                    size={16}
                                    title={`${row.pet_name} (${row.species_label})`}
                                    className="absolute -right-1 -bottom-1 ring-2 ring-surface"
                                />
                            </span>
                            <span className="truncate font-medium text-text-primary">
                                {row.name}
                            </span>
                        </div>
                        <span className="shrink-0 font-semibold text-text-primary tabular-nums">
                            {row.month_points} poin
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** Ringkasan Top 3 disiplin untuk tampilan Tim (Owner dan Admin), tidak diubah perilakunya. */
export function TopDisciplineStrip({
    leaderboard,
}: {
    leaderboard: LeaderboardRow[];
}) {
    if (leaderboard.length === 0) return null;
    return (
        <SectionCard
            title="Top 3 Karyawan Paling Disiplin Bulan Ini"
            subtitle="Dihitung otomatis dari ketepatan masuk, absen pulang, skor bukti, dan streak sejak telur menetas."
        >
            <div className="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                {leaderboard.map((row) => (
                    <div
                        key={row.user_id}
                        className="flex items-center gap-3 rounded-[10px] border border-border-subtle bg-surface-muted/35 p-3"
                    >
                        <div className="relative inline-flex shrink-0">
                            <RolePersonAvatar
                                variant="karyawan"
                                avatarUrl={row.avatar_url}
                                preset={row.avatar_preset}
                                size="lg"
                                title={row.name}
                            />
                            <PetFaceIcon
                                species={row.species}
                                accessory={row.accessory}
                                size={24}
                                title={`${row.pet_name} (${row.species_label})`}
                                className="absolute -right-1.5 -bottom-1 ring-2 ring-surface"
                            />
                        </div>
                        <div className="min-w-0 flex-1">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Peringkat #{row.rank} · Lv.{row.level} ({row.pet_name})
                            </p>
                            <p className="truncate text-[13.5px] font-semibold text-text-primary">
                                {row.name}
                            </p>
                            <p className="text-[12px] text-text-secondary tabular-nums">
                                {row.month_points} poin · streak {row.streak} hari
                            </p>
                        </div>
                    </div>
                ))}
            </div>
        </SectionCard>
    );
}
