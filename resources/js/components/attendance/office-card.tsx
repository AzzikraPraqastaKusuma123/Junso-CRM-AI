import {
    CheckCircle2,
    CircleDashed,
    Crosshair,
    ExternalLink,
    LoaderCircle,
} from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { PointsMap, mapsUrl } from "@/components/attendance/points-map";
import type { RecordView, Rules } from "@/components/attendance/types";
import { SectionCard, btn } from "@/components/ui";
import {
    GeoError,
    distanceMeters,
    formatDistance,
    readLocation,
    type GeoFix,
} from "@/lib/attendance-geo";

type Location = Rules["locations"][number];

/** Penanda yang harus terlihat di foto: tulisan kantor bila diatur, misalnya PT Bangun Prima Makmur, atau logo. */
/** Pengenal kedua di depan ruko untuk kamera, misalnya nama ruko, nomor telepon, dan R-9. */
export function altSign(
    location: Location | undefined,
): { parts: string[]; min: number } | null {
    const parts = location?.alt_texts ?? [];
    return parts.length > 0 ? { parts, min: location?.alt_min || 2 } : null;
}

/** Tambahan petunjuk kamera bila lokasi punya pengenal kedua di depan ruko. */
export function altHint(location: Location | undefined): string {
    const alt = altSign(location);
    return alt
        ? `, atau di depan ruko dengan minimal ${alt.min} tanda terlihat: ${alt.parts.join(", ")}`
        : "";
}

export function markerLabel(location: Location | undefined): string {
    if (location?.text) return `tulisan "${location.text}"`;
    return location?.marker || "Logo Lion Parcel";
}

type Evidence = NonNullable<RecordView["evidence"]>;

const evidenceTone = (score: number) =>
    score >= 100
        ? "bg-emerald-50 text-emerald-700 ring-emerald-200"
        : score >= 60
          ? "bg-sky-50 text-sky-700 ring-sky-200"
          : "bg-amber-50 text-amber-800 ring-amber-200";

/** Label kecil skor bukti untuk papan kehadiran. */
export function EvidenceBadge({ evidence }: { evidence: Evidence }) {
    return (
        <span
            className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11.5px] font-medium ring-1 ${evidenceTone(evidence.score)}`}
        >
            Bukti {evidence.score}%
        </span>
    );
}

/** Skor bukti kehadiran: lokasi di dalam radius 60%, tulisan kantor terbaca di foto 40%. */
export function EvidenceMeter({
    evidence,
    text,
    unchecked = false,
}: {
    evidence: Evidence;
    text: string | null;
    /** AI foto belum aktif, jadi tulisan belum dicek, bukan gagal terbaca. */
    unchecked?: boolean;
}) {
    const parts = [
        {
            key: "lokasi",
            got: evidence.location,
            max: 60,
            done: "Lokasi di dalam radius kantor",
            half: "Lokasi di tepi zona kantor",
            none: "Lokasi di luar radius kantor",
        },
        {
            key: "tulisan",
            got: evidence.text,
            max: 40,
            done: `Tulisan ${text ?? "kantor"} terbaca di foto`,
            half: "",
            none: unchecked
                ? `Tulisan ${text ?? "kantor"} belum dicek AI`
                : `Tulisan ${text ?? "kantor"} belum terbaca di foto`,
        },
    ];
    const bar =
        evidence.score >= 100
            ? "bg-emerald-500"
            : evidence.score >= 60
              ? "bg-sky-500"
              : "bg-amber-500";
    return (
        <div className="space-y-2 rounded-lg border border-border-subtle bg-surface-muted/40 p-3">
            <div className="flex items-center justify-between gap-2">
                <p className="text-[13px] font-semibold text-text-primary">
                    Skor bukti kehadiran
                </p>
                <span
                    className={`rounded-full px-2 py-0.5 text-[12px] font-semibold ring-1 ${evidenceTone(evidence.score)}`}
                >
                    {evidence.score}%
                </span>
            </div>
            <div className="flex h-2 gap-1" aria-hidden>
                {parts.map((p) => (
                    <div
                        key={p.key}
                        className="h-full overflow-hidden rounded-full bg-border-subtle"
                        style={{ width: `${p.max}%` }}
                    >
                        <div
                            className={`h-full rounded-full ${bar}`}
                            style={{ width: `${(p.got / p.max) * 100}%` }}
                        />
                    </div>
                ))}
            </div>
            <ul className="space-y-1">
                {parts.map((p) => (
                    <li
                        key={p.key}
                        className="flex items-start gap-1.5 text-[12.5px] text-text-secondary"
                    >
                        {p.got >= p.max ? (
                            <CheckCircle2 className="mt-0.5 h-3.5 w-3.5 shrink-0 text-emerald-600" />
                        ) : (
                            <CircleDashed className="mt-0.5 h-3.5 w-3.5 shrink-0 text-text-muted" />
                        )}
                        <span className="min-w-0 flex-1">
                            {p.got >= p.max
                                ? p.done
                                : p.got > 0
                                  ? p.half
                                  : p.none}
                        </span>
                        <span className="shrink-0 tabular-nums text-text-muted">
                            {p.got} dari {p.max}
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** Hasil baca tulisan oleh AI di foto absen, untuk karyawan dan Owner. */
export function TextReadLine({ record }: { record: RecordView }) {
    if (!record.ai_text_required) return null;
    if (!record.ai_status || record.ai_status === "manual_fallback") {
        return (
            <p className="text-[12.5px] text-text-muted">
                Tulisan {record.ai_text_required} belum dicek karena AI foto
                belum aktif. Foto tetap bisa dilihat Owner atau Admin.
            </p>
        );
    }
    const read = record.ai_text_read;
    return (
        <p
            className={`text-[12.5px] ${record.ai_text_match ? "text-emerald-700" : "text-amber-800"}`}
        >
            {read
                ? `Tulisan dibaca AI: "${read}". `
                : "AI tidak membaca tulisan apa pun di foto. "}
            {record.ai_text_match
                ? record.ai_marker_used === "kedua"
                    ? `Cocok dengan tanda depan ruko: ${Object.entries(
                          record.ai_alt_found ?? {},
                      )
                          .filter(([, ok]) => ok)
                          .map(([t]) => t)
                          .join(", ")}.`
                    : `Cocok dengan ${record.ai_text_required}.`
                : `Belum cocok dengan ${record.ai_text_required}.`}
        </p>
    );
}

/**
 * Kartu lokasi absen 2 titik yang ringkas dan profesional (tanpa pengulangan teks):
 * 1) Titik kantor dan lingkaran radiusnya.
 * 2) Titik posisi user otomatis beserta jarak dan akurasi GPS.
 */
export function OfficeCard({
    rules,
    todayPoint = null,
    todayAccuracy = null,
    liveFix = null,
    onLocationRead,
    className = "",
}: {
    rules: Rules;
    todayPoint?: { lat: number; lng: number } | null;
    todayAccuracy?: number | null;
    liveFix?: GeoFix | null;
    onLocationRead?: (fix: GeoFix) => void;
    className?: string;
}) {
    const [busy, setBusy] = useState(false);
    const [autoTried, setAutoTried] = useState(false);
    const [errorText, setErrorText] = useState<string | null>(null);
    const [mine, setMine] = useState<{
        lat: number;
        lng: number;
        accuracy: number;
    } | null>(null);

    const check = useCallback(
        async (silentError = false) => {
            if (rules.locations.length === 0) return;
            setBusy(true);
            if (!silentError) setErrorText(null);
            try {
                const fix = await readLocation();
                setMine({
                    lat: fix.lat,
                    lng: fix.lng,
                    accuracy: fix.accuracy,
                });
                setErrorText(null);
                onLocationRead?.(fix);
            } catch (e) {
                if (!silentError) {
                    setErrorText(
                        e instanceof GeoError
                            ? e.message
                            : "Lokasi belum terbaca. Coba lagi.",
                    );
                }
            } finally {
                setBusy(false);
                setAutoTried(true);
            }
        },
        [onLocationRead, rules.locations.length],
    );

    useEffect(() => {
        if (!liveFix) return;
        setMine({
            lat: liveFix.lat,
            lng: liveFix.lng,
            accuracy: liveFix.accuracy,
        });
        setErrorText(null);
    }, [liveFix]);

    useEffect(() => {
        if (rules.locations.length === 0) return;
        void check(true);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    if (rules.locations.length === 0) return null;

    const activeUser = mine
        ? {
              lat: mine.lat,
              lng: mine.lng,
              accuracy: mine.accuracy,
              label: "Posisi Anda",
              isLive: true,
          }
        : todayPoint
          ? {
                lat: todayPoint.lat,
                lng: todayPoint.lng,
                accuracy: todayAccuracy ?? 0,
                label: "Titik absen Anda",
                isLive: false,
            }
          : null;

    return (
        <SectionCard
            title="Lokasi dan Zona Absen"
            subtitle="Peta 2 titik: lokasi kantor beserta radiusnya dan posisi perangkat Anda."
            className={className}
            action={
                <button
                    type="button"
                    className={`${btn.secondary} h-8.5 shrink-0 px-3 text-[12.5px]`}
                    disabled={busy}
                    onClick={() => void check(false)}
                >
                    {busy ? (
                        <LoaderCircle className="h-3.5 w-3.5 animate-spin" />
                    ) : (
                        <Crosshair className="h-3.5 w-3.5" />
                    )}
                    {busy
                        ? "Membaca..."
                        : mine
                          ? "Perbarui posisi"
                          : "Cek posisi saya"}
                </button>
            }
        >
            <div className="space-y-4">
                {errorText && (
                    <p
                        role="status"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-[12.5px] leading-relaxed text-rose-800"
                    >
                        {errorText}
                    </p>
                )}

                {rules.locations.map((loc, idx) => {
                    const userDist = activeUser
                        ? distanceMeters(
                              activeUser.lat,
                              activeUser.lng,
                              loc.lat,
                              loc.lng,
                          )
                        : null;
                    const userInside =
                        userDist !== null && userDist <= loc.radius;
                    const userEdge =
                        userDist !== null &&
                        !userInside &&
                        userDist <= loc.radius + activeUser!.accuracy;

                    return (
                        <div
                            key={loc.id}
                            className={`space-y-3 ${idx > 0 ? "border-t border-border-subtle pt-4" : ""}`}
                        >
                            {/* Ringkasan 2 titik: datar, satu baris terbagi dua tanpa kotak berlapis */}
                            <div className="grid gap-3 border-b border-border-subtle pb-3 sm:grid-cols-2 sm:gap-0 sm:divide-x sm:divide-border-subtle">
                                <div className="min-w-0 sm:pr-4">
                                    <p className="flex items-center gap-1.5 text-[11.5px] font-medium text-text-muted">
                                        <span className="h-2 w-2 shrink-0 rounded-full bg-rose-600" />
                                        1. Titik Kantor · Radius{" "}
                                        {loc.radius.toLocaleString("id-ID")} m
                                    </p>
                                    <p className="mt-1 truncate text-[13.5px] font-semibold text-text-primary">
                                        {loc.name}
                                    </p>
                                    {loc.address && (
                                        <p className="mt-0.5 line-clamp-2 text-[12px] leading-relaxed text-text-muted">
                                            {loc.address}
                                        </p>
                                    )}
                                </div>

                                <div className="min-w-0 sm:pl-4">
                                    <p className="flex items-center gap-1.5 text-[11.5px] font-medium text-text-muted">
                                        <span className="h-2 w-2 shrink-0 rounded-full bg-blue-600" />
                                        2. Posisi Anda
                                        {userDist !== null && (
                                            <span
                                                className={`font-semibold ${
                                                    userInside
                                                        ? "text-emerald-700"
                                                        : userEdge
                                                          ? "text-amber-700"
                                                          : "text-rose-700"
                                                }`}
                                            >
                                                ·{" "}
                                                {userInside
                                                    ? "Dalam zona"
                                                    : userEdge
                                                      ? "Tepi zona"
                                                      : "Di luar zona"}
                                            </span>
                                        )}
                                    </p>
                                    <p className="mt-1 text-[13.5px] font-semibold text-text-primary tabular-nums">
                                        {userDist !== null
                                            ? `${formatDistance(userDist)} dari titik kantor`
                                            : busy
                                              ? "Membaca GPS perangkat..."
                                              : "Belum terdeteksi"}
                                    </p>
                                    <p className="mt-0.5 text-[12px] leading-relaxed text-text-muted">
                                        {activeUser
                                            ? activeUser.isLive
                                                ? `Akurasi GPS ±${activeUser.accuracy} m`
                                                : "Titik absen masuk hari ini"
                                            : autoTried
                                              ? "Izinkan akses lokasi lalu klik Cek posisi saya."
                                              : "Menyiapkan lokasi GPS..."}
                                    </p>
                                </div>
                            </div>

                            <PointsMap
                                office={{ lat: loc.lat, lng: loc.lng }}
                                radius={loc.radius}
                                user={
                                    activeUser
                                        ? {
                                              lat: activeUser.lat,
                                              lng: activeUser.lng,
                                          }
                                        : null
                                }
                                userAccuracy={activeUser?.accuracy || null}
                                officeName={loc.name}
                                userLabel={activeUser?.label ?? "Posisi Anda"}
                                height={275}
                                showLegend={false}
                            />

                            {/* Satu baris keterangan bukti + tautan Google Maps */}
                            <div className="flex flex-wrap items-center justify-between gap-2 text-[12px] text-text-muted">
                                <span>
                                    {loc.text
                                        ? `Skor bukti: GPS dalam radius (60%) dan foto tulisan "${loc.text}" (40%).`
                                        : `Syarat foto live: wajah Anda dan ${markerLabel(loc)}.`}
                                </span>
                                <a
                                    href={mapsUrl(
                                        { lat: loc.lat, lng: loc.lng },
                                        activeUser
                                            ? {
                                                  lat: activeUser.lat,
                                                  lng: activeUser.lng,
                                              }
                                            : null,
                                    )}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex shrink-0 items-center gap-1 font-medium text-navy hover:underline"
                                >
                                    Buka di Google Maps{" "}
                                    <ExternalLink className="h-3 w-3" />
                                </a>
                            </div>
                        </div>
                    );
                })}
            </div>
        </SectionCard>
    );
}
