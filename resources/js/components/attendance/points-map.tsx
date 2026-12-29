import { ExternalLink, Map as MapIcon } from "lucide-react";
import { useState } from "react";
import { ZoneMap } from "@/components/attendance/zone-map";
import { distanceMeters, formatDistance } from "@/lib/attendance-geo";

type Point = { lat: number; lng: number };

const pt = (p: Point) => `${p.lat},${p.lng}`;

/** Link Google Maps dari titik karyawan ke titik kantor, atau titik kantor saja. */
export function mapsUrl(office: Point, user?: Point | null): string {
    return user
        ? `https://www.google.com/maps/dir/?api=1&origin=${pt(user)}&destination=${pt(office)}&travelmode=walking`
        : `https://www.google.com/maps/search/?api=1&query=${pt(office)}`;
}

/**
 * Peta zona absen 2 titik:
 * 1) Pin merah titik kantor dan lingkaran merah radius absen.
 * 2) Titik biru posisi user atau karyawan beserta garis jarak ke kantor.
 */
export function PointsMap({
    office,
    radius,
    user,
    userAccuracy,
    officeName,
    userLabel = "Posisi Anda",
    height = 250,
    showLegend = true,
    mutedTiles = false,
    tightZoom = false,
    mapClassName = "",
}: {
    office: Point;
    radius: number;
    user?: Point | null;
    userAccuracy?: number | null;
    officeName: string;
    userLabel?: string;
    height?: number | string;
    /** Sembunyikan legenda bawah bila ringkasan 2 titik sudah ditampilkan di atas peta. */
    showLegend?: boolean;
    mutedTiles?: boolean;
    tightZoom?: boolean;
    mapClassName?: string;
}) {
    const dist =
        user && Number.isFinite(user.lat) && Number.isFinite(user.lng)
            ? distanceMeters(office.lat, office.lng, user.lat, user.lng)
            : null;
    const inside = dist !== null && dist <= radius;
    const edge =
        dist !== null && !inside && dist <= radius + (userAccuracy ?? 0);

    return (
        <div className={height === "100%" ? "flex min-h-0 flex-1 flex-col gap-2" : "space-y-2"}>
            <ZoneMap
                office={office}
                radius={radius}
                officeName={officeName}
                user={user}
                userAccuracy={userAccuracy}
                userLabel={userLabel}
                height={height}
                mutedTiles={mutedTiles}
                tightZoom={tightZoom}
                className={mapClassName}
            />
            {showLegend && (
                <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1.5 text-[12px] text-text-muted">
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                        <span className="inline-flex items-center gap-1.5">
                            <span className="h-2 w-2 rounded-full bg-rose-600" />
                            <span>
                                1. {officeName} (radius{" "}
                                {radius.toLocaleString("id-ID")} m)
                            </span>
                        </span>
                        <span className="inline-flex items-center gap-1.5">
                            <span className="h-2 w-2 rounded-full bg-blue-600" />
                            <span>
                                2. {userLabel}
                                {dist !== null ? (
                                    <>
                                        {" · "}
                                        <span className="font-medium text-text-primary tabular-nums">
                                            {formatDistance(dist)}
                                        </span>
                                        <span
                                            className={`ml-1 font-medium ${
                                                inside
                                                    ? "text-emerald-700"
                                                    : edge
                                                      ? "text-amber-700"
                                                      : "text-rose-700"
                                            }`}
                                        >
                                            (
                                            {inside
                                                ? "dalam zona"
                                                : edge
                                                  ? "tepi zona"
                                                  : "di luar zona"}
                                            )
                                        </span>
                                    </>
                                ) : (
                                    " (menunggu GPS)"
                                )}
                            </span>
                        </span>
                    </div>
                    <a
                        href={mapsUrl(office, user)}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-1 font-medium text-navy hover:underline"
                    >
                        Google Maps <ExternalLink className="h-3 w-3" />
                    </a>
                </div>
            )}
        </div>
    );
}

/** Tombol buka tutup peta, supaya peta baru dimuat saat dibutuhkan dan hemat kuota HP. */
export function MapToggle({
    office,
    radius,
    user,
    userAccuracy,
    officeName,
    userLabel = "Titik karyawan",
    label = "Lihat peta 2 titik (kantor dan user)",
}: {
    office: Point;
    radius: number;
    user?: Point | null;
    userAccuracy?: number | null;
    officeName: string;
    userLabel?: string;
    label?: string;
}) {
    const [open, setOpen] = useState(false);
    return (
        <div className="space-y-2">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                className="inline-flex items-center gap-1.5 text-[12.5px] font-medium text-navy hover:underline"
                aria-expanded={open}
            >
                <MapIcon className="h-3.5 w-3.5" />
                {open ? "Tutup peta" : label}
            </button>
            {open && (
                <PointsMap
                    office={office}
                    radius={radius}
                    user={user}
                    userAccuracy={userAccuracy}
                    officeName={officeName}
                    userLabel={userLabel}
                />
            )}
        </div>
    );
}
