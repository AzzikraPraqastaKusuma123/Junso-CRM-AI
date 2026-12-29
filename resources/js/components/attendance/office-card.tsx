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
 * Kartu lokasi absen 2 titik untuk tab Absen Saya:
 * - Dua baris ringkas nama kantor, alamat, jarak, dan akurasi GPS di atas peta.
 * - Tile peta diredam dengan filter CSS halus, zoom mengikuti radius dan posisi user.
 * - Setelah absen, bukti foto, skor lokasi (60), skor tulisan (40), dan teks bacaan AI tampil langsung di sini.
 */
export function OfficeCard({
    rules,
    today = null,
    todayPoint = null,
    todayAccuracy = null,
    liveFix = null,
    onLocationRead,
    onPhoto,
    className = "",
}: {
    rules: Rules;
    today?: RecordView | null;
    todayPoint?: { lat: number; lng: number } | null;
    todayAccuracy?: number | null;
    liveFix?: GeoFix | null;
    onLocationRead?: (fix: GeoFix) => void;
    onPhoto?: (src: string) => void;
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

    const loc = rules.locations[0];
    const extraLocations = rules.locations.slice(1);
    const userDist = activeUser
        ? distanceMeters(activeUser.lat, activeUser.lng, loc.lat, loc.lng)
        : null;
    const userInside = userDist !== null && userDist <= loc.radius;
    const userEdge =
        userDist !== null &&
        !userInside &&
        userDist <= loc.radius + activeUser!.accuracy;

    const positionSummary = (() => {
        if (userDist !== null) {
            const zoneText = userInside
                ? "dalam zona"
                : userEdge
                  ? "tepi zona"
                  : "di luar zona";
            const accText = activeUser?.isLive
                ? `, akurasi sekitar ${activeUser.accuracy} m`
                : "";
            return `${formatDistance(userDist)} dari kantor (${zoneText})${accText}`;
        }
        if (busy) return "Membaca posisi GPS perangkat";
        if (autoTried) return "Lokasi belum terbaca, tekan Perbarui posisi";
        return "Menyiapkan posisi GPS";
    })();

    const proofPhoto = today?.photo_in ?? today?.photo_out ?? null;

    return (
        <SectionCard
            title="Lokasi"
            className={`flex h-full flex-col ${className}`}
            action={
                <button
                    type="button"
                    className={`${btn.secondary} shrink-0 text-[13px]`}
                    disabled={busy}
                    onClick={() => void check(false)}
                >
                    {busy ? (
                        <LoaderCircle className="h-4 w-4 animate-spin" />
                    ) : (
                        <Crosshair className="h-4 w-4" />
                    )}
                    {busy ? "Membaca..." : "Perbarui posisi"}
                </button>
            }
        >
            <div className="flex flex-1 flex-col gap-4">
                {errorText && (
                    <p
                        role="status"
                        className="rounded-lg border border-danger/25 bg-rose-50 px-3 py-2 text-[13px] text-danger"
                    >
                        {errorText}
                    </p>
                )}

                {/* Dua baris ringkas nama kantor, alamat, jarak, dan akurasi GPS */}
                <div className="space-y-1">
                    <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                        <p className="text-[14px] font-semibold text-text-primary">
                            {loc.name}
                            <span className="ml-2 text-[13px] font-normal text-text-muted tabular-nums">
                                radius {loc.radius.toLocaleString("id-ID")} m
                            </span>
                        </p>
                        <p
                            className={`text-[13px] font-medium tabular-nums ${
                                userDist === null
                                    ? "text-text-muted"
                                    : userInside
                                      ? "text-success"
                                      : userEdge
                                        ? "text-amber-700"
                                        : "text-danger"
                            }`}
                        >
                            {positionSummary}
                        </p>
                    </div>
                    {loc.address && (
                        <p className="truncate text-[13px] text-text-muted">
                            {loc.address}
                        </p>
                    )}
                </div>

                {/* Peta 2 titik mengisi sisa ruang vertikal agar seimbang dengan Story */}
                <div className="flex min-h-[260px] flex-1 flex-col">
                    <PointsMap
                        office={{ lat: loc.lat, lng: loc.lng }}
                        radius={loc.radius}
                        user={
                            activeUser
                                ? { lat: activeUser.lat, lng: activeUser.lng }
                                : null
                        }
                        userAccuracy={activeUser?.accuracy || null}
                        officeName={loc.name}
                        userLabel={activeUser?.label ?? "Posisi Anda"}
                        height="100%"
                        mapClassName="min-h-[260px] flex-1"
                        showLegend={false}
                        mutedTiles
                        tightZoom
                    />
                </div>

                {extraLocations.length > 0 && (
                    <div className="space-y-2 border-t border-border-subtle pt-3">
                        {extraLocations.map((other) => {
                            const d = activeUser
                                ? distanceMeters(
                                      activeUser.lat,
                                      activeUser.lng,
                                      other.lat,
                                      other.lng,
                                  )
                                : null;
                            return (
                                <div
                                    key={other.id}
                                    className="flex flex-wrap items-baseline justify-between gap-2 text-[13px]"
                                >
                                    <span className="font-medium text-text-primary">
                                        {other.name}
                                    </span>
                                    <span className="text-text-muted tabular-nums">
                                        {d !== null
                                            ? `${formatDistance(d)} (radius ${other.radius} m)`
                                            : `Radius ${other.radius} m`}
                                    </span>
                                </div>
                            );
                        })}
                    </div>
                )}

                {/* Bukti absen tampil di sini setelah karyawan absen masuk */}
                {today && (proofPhoto || today.evidence || today.review_note || today.review_reasons.length > 0) && (
                    <div className="space-y-3 border-t border-border-subtle pt-4">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-start">
                            {proofPhoto && (
                                <button
                                    type="button"
                                    onClick={() => onPhoto?.(proofPhoto)}
                                    className="group relative h-24 w-24 shrink-0 overflow-hidden rounded-lg border border-border-subtle bg-surface-muted text-left"
                                    aria-label="Perbesar foto bukti absen"
                                >
                                    <img
                                        src={proofPhoto}
                                        alt="Foto bukti absen hari ini"
                                        className="h-full w-full object-cover"
                                        loading="lazy"
                                    />
                                    <span className="absolute inset-x-0 bottom-0 bg-navy/80 py-0.5 text-center text-[13px] font-medium text-white">
                                        Perbesar
                                    </span>
                                </button>
                            )}
                            <div className="min-w-0 flex-1 space-y-2">
                                {today.evidence && (
                                    <div className="space-y-1.5">
                                        <div className="flex items-baseline justify-between gap-2 text-[13px]">
                                            <span className="font-medium text-text-primary">
                                                Bukti kehadiran
                                            </span>
                                            <span className="font-semibold text-text-primary tabular-nums">
                                                {today.evidence.score} dari 100
                                            </span>
                                        </div>
                                        <div className="flex flex-wrap gap-x-4 gap-y-1 text-[13px] text-text-secondary tabular-nums">
                                            <span>
                                                Lokasi {today.evidence.location}/60
                                            </span>
                                            <span>
                                                Tulisan {today.evidence.text}/40
                                            </span>
                                        </div>
                                    </div>
                                )}
                                <TextReadLine record={today} />
                                {today.photo_out &&
                                    today.photo_in &&
                                    today.photo_out !== today.photo_in && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onPhoto?.(today.photo_out!)
                                            }
                                            className="text-[13px] font-medium text-navy hover:underline"
                                        >
                                            Lihat foto absen pulang
                                        </button>
                                    )}
                                {today.review_status === "pending" &&
                                    today.review_reasons.length > 0 && (
                                        <p className="text-[13px] text-amber-800">
                                            Menunggu dicek Owner:{" "}
                                            {today.review_reasons.join(" ")}
                                        </p>
                                    )}
                                {today.review_status === "rejected" && (
                                    <p className="text-[13px] text-danger">
                                        Absen ditolak saat pemeriksaan.
                                    </p>
                                )}
                                {today.review_note && (
                                    <p className="text-[13px] text-text-muted">
                                        Catatan pemeriksaan: {today.review_note}
                                    </p>
                                )}
                            </div>
                        </div>
                    </div>
                )}

                <div className="flex flex-wrap items-center justify-between gap-2 text-[13px] text-text-muted">
                    <span>
                        {loc.text
                            ? `Penanda foto: tulisan "${loc.text}"`
                            : `Penanda foto: ${markerLabel(loc)}`}
                    </span>
                    <a
                        href={mapsUrl(
                            { lat: loc.lat, lng: loc.lng },
                            activeUser
                                ? { lat: activeUser.lat, lng: activeUser.lng }
                                : null,
                        )}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex shrink-0 items-center gap-1 font-medium text-navy hover:underline"
                    >
                        Buka di Google Maps{" "}
                        <ExternalLink className="h-3.5 w-3.5" />
                    </a>
                </div>
            </div>
        </SectionCard>
    );
}
