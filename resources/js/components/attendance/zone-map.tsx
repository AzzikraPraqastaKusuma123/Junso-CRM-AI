import L from "leaflet";
import "leaflet/dist/leaflet.css";
import { useEffect, useRef } from "react";
import { distanceMeters, formatDistance } from "@/lib/attendance-geo";

type Point = { lat: number; lng: number };

const officeIcon = L.divIcon({
    className: "",
    html: '<svg width="32" height="42" viewBox="0 0 30 40" xmlns="http://www.w3.org/2000/svg"><path d="M15 39C15 39 28 24.5 28 14.5C28 7.04 22.18 1 15 1C7.82 1 2 7.04 2 14.5C2 24.5 15 39 15 39Z" fill="#e11d48" stroke="#ffffff" stroke-width="2"/><circle cx="15" cy="14.5" r="5" fill="#ffffff"/></svg>',
    iconSize: [32, 42],
    iconAnchor: [16, 41],
});

const userIcon = L.divIcon({
    className: "",
    html: '<svg width="28" height="28" viewBox="0 0 28 28" xmlns="http://www.w3.org/2000/svg"><circle cx="14" cy="14" r="13" fill="#2563eb" fill-opacity="0.22"/><circle cx="14" cy="14" r="7.5" fill="#2563eb" stroke="#ffffff" stroke-width="3"/></svg>',
    iconSize: [28, 28],
    iconAnchor: [14, 14],
});

/**
 * Peta zona absen 2 titik dengan OpenStreetMap, gratis tanpa kunci API:
 * 1) Titik kantor (pin merah) dan lingkaran merah radius absen.
 * 2) Titik user / karyawan (titik biru GPS), lingkaran akurasi, dan garis jarak ke kantor.
 * Bila editable, Admin bisa menggeser pin atau mengetuk peta untuk memindahkan titik kantor.
 */
export function ZoneMap({
    office,
    radius,
    officeName = "Kantor",
    user,
    userAccuracy,
    userLabel = "Posisi Anda",
    height = 240,
    editable = false,
    mutedTiles = false,
    tightZoom = false,
    className = "",
    onMove,
}: {
    office: Point;
    radius: number;
    officeName?: string;
    user?: Point | null;
    userAccuracy?: number | null;
    userLabel?: string;
    height?: number | string;
    editable?: boolean;
    mutedTiles?: boolean;
    tightZoom?: boolean;
    className?: string;
    onMove?: (point: Point) => void;
}) {
    const box = useRef<HTMLDivElement>(null);
    const map = useRef<L.Map | null>(null);
    const pin = useRef<L.Marker | null>(null);
    const circle = useRef<L.Circle | null>(null);
    const me = useRef<L.LayerGroup | null>(null);
    const moveRef = useRef(onMove);
    moveRef.current = onMove;

    // Buat peta sekali.
    useEffect(() => {
        if (!box.current || map.current) return;
        const m = L.map(box.current, {
            zoomControl: true,
            attributionControl: true,
            scrollWheelZoom: false,
        });
        L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
            maxZoom: 19,
            attribution: "&copy; OpenStreetMap",
        }).addTo(m);
        circle.current = L.circle([office.lat, office.lng], {
            radius,
            color: "#e11d48",
            weight: 2,
            fillColor: "#e11d48",
            fillOpacity: 0.12,
        }).addTo(m);
        pin.current = L.marker([office.lat, office.lng], {
            icon: officeIcon,
            draggable: editable,
            keyboard: false,
            zIndexOffset: 200,
        }).addTo(m);
        me.current = L.layerGroup().addTo(m);
        if (editable) {
            pin.current.on("drag", (e) => {
                circle.current?.setLatLng((e.target as L.Marker).getLatLng());
            });
            pin.current.on("dragend", (e) => {
                const p = (e.target as L.Marker).getLatLng();
                moveRef.current?.({ lat: p.lat, lng: p.lng });
            });
            m.on("click", (e: L.LeafletMouseEvent) => {
                moveRef.current?.({ lat: e.latlng.lat, lng: e.latlng.lng });
            });
        }
        map.current = m;
        // Ukuran kotak bisa berubah setelah tampil, misalnya di dalam tombol buka tutup.
        const ro = new ResizeObserver(() => m.invalidateSize());
        ro.observe(box.current);
        return () => {
            ro.disconnect();
            m.remove();
            map.current = null;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Ikuti perubahan titik kantor, radius, dan titik karyawan tanpa membuat ulang peta.
    useEffect(() => {
        const m = map.current;
        if (!m || !Number.isFinite(office.lat) || !Number.isFinite(office.lng))
            return;
        const center = L.latLng(office.lat, office.lng);
        pin.current?.setLatLng(center);
        pin.current?.unbindTooltip();
        pin.current?.bindTooltip(
            tightZoom
                ? `${officeName} (radius ${radius.toLocaleString("id-ID")} m)`
                : `Titik 1 · ${officeName} (Radius ${radius.toLocaleString("id-ID")} m)`,
            { direction: "top", offset: [0, -38] },
        );
        circle.current?.setLatLng(center).setRadius(radius);
        me.current?.clearLayers();
        let bounds = center.toBounds(radius * (tightZoom ? 2.15 : 2.4));
        if (user && Number.isFinite(user.lat) && Number.isFinite(user.lng)) {
            const u = L.latLng(user.lat, user.lng);
            const dist = distanceMeters(
                office.lat,
                office.lng,
                user.lat,
                user.lng,
            );
            const inside = dist <= radius;
            const edge = !inside && dist <= radius + (userAccuracy ?? 0);

            // Garis putus-putus penghubung Titik 1 (Kantor) ke Titik 2 (User).
            if (dist >= 3) {
                L.polyline([center, u], {
                    color: inside ? "#059669" : edge ? "#d97706" : "#2563eb",
                    weight: 2.5,
                    dashArray: "6 6",
                    opacity: 0.9,
                }).addTo(me.current!);
            }

            // Lingkaran akurasi GPS di sekitar titik user.
            if (userAccuracy && userAccuracy > 0) {
                L.circle(u, {
                    radius: userAccuracy,
                    color: "#2563eb",
                    weight: 1.25,
                    dashArray: "4 4",
                    fillColor: "#2563eb",
                    fillOpacity: 0.08,
                }).addTo(me.current!);
            }

            // Titik 2: penanda GPS user berwarna biru dengan label jarak.
            const userMarker = L.marker(u, {
                icon: userIcon,
                keyboard: false,
                zIndexOffset: 400,
            }).addTo(me.current!);
            userMarker.bindTooltip(
                tightZoom
                    ? `${userLabel}, ${formatDistance(dist)}`
                    : `${userLabel} · ${formatDistance(dist)}`,
                {
                    permanent: true,
                    direction: "top",
                    offset: [0, -14],
                },
            );

            bounds = bounds.extend(
                u.toBounds(
                    tightZoom
                        ? Math.max(40, Math.min(userAccuracy ?? 0, radius))
                        : Math.max(80, (userAccuracy ?? 0) * 1.4),
                ),
            );
        }
        m.fitBounds(bounds, {
            padding: tightZoom ? [18, 18] : [28, 28],
            maxZoom: 18,
        });
    }, [
        office.lat,
        office.lng,
        officeName,
        radius,
        tightZoom,
        user?.lat,
        user?.lng,
        userAccuracy,
        userLabel,
    ]);

    return (
        <div
            ref={box}
            className={`relative z-0 w-full overflow-hidden rounded-lg border border-border-subtle bg-surface-muted ${mutedTiles ? "junso-map-muted" : ""} ${className}`}
            style={{ height }}
            role="img"
            aria-label={`Peta 2 titik absen: kantor ${officeName} radius ${radius} meter dan ${user ? userLabel : "posisi user"}`}
        />
    );
}
