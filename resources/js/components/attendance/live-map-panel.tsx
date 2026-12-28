import L from "leaflet";
import "leaflet/dist/leaflet.css";
import { LoaderCircle, Radio, Smartphone } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import type { LiveBoard, LivePerson } from "@/components/attendance/types";

const ZONE_COLOR = {
    in: "#059669",
    out: "#e11d48",
    stale: "#94a3b8",
    done: "#1e3a8a",
} as const;

function colorOf(p: LivePerson): string {
    if (p.state === "done") return ZONE_COLOR.done;
    if (p.stale) return ZONE_COLOR.stale;
    return p.zone === "out" ? ZONE_COLOR.out : ZONE_COLOR.in;
}

function ageLabel(sec: number | null): string {
    if (sec === null) return "";
    if (sec < 60) return "baru saja";
    if (sec < 3600) return `${Math.floor(sec / 60)} menit lalu`;
    return `${Math.floor(sec / 3600)} jam lalu`;
}

function personIcon(p: LivePerson): L.DivIcon {
    const c = colorOf(p);
    const initials = p.name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0]?.toUpperCase() ?? "")
        .join("")
        .replace(/[<>&"]/g, "");
    const pulse =
        p.state === "tracking" && !p.stale
            ? `<span style="position:absolute;inset:-6px;border-radius:9999px;background:${c};opacity:.25;animation:ping 1.6s cubic-bezier(0,0,.2,1) infinite"></span>`
            : "";
    return L.divIcon({
        className: "",
        html: `<div style="position:relative;width:34px;height:34px">${pulse}<div style="position:relative;width:34px;height:34px;border-radius:9999px;background:${c};border:3px solid #fff;box-shadow:0 2px 6px rgba(0,0,0,.3);color:#fff;font:700 12px/28px system-ui,sans-serif;text-align:center">${initials}</div></div>`,
        iconSize: [34, 34],
        iconAnchor: [17, 17],
    });
}

/**
 * Peta langsung semua karyawan untuk Owner. Dibaca ulang tiap 15 detik selama tab terlihat.
 * Hijau di dalam radius, merah di luar radius, abu bila sinyal hilang lebih dari 5 menit, biru tua sudah pulang.
 */
export function LiveMapPanel({
    onOpenStory,
}: {
    onOpenStory?: (userId: number) => void;
}) {
    const [board, setBoard] = useState<LiveBoard | null>(null);
    const [error, setError] = useState("");
    const box = useRef<HTMLDivElement>(null);
    const map = useRef<L.Map | null>(null);
    const layer = useRef<L.LayerGroup | null>(null);
    const fitted = useRef(false);
    const openRef = useRef(onOpenStory);
    openRef.current = onOpenStory;

    useEffect(() => {
        let alive = true;
        const load = async () => {
            if (document.visibilityState !== "visible") return;
            try {
                const res = await fetch("/absensi/peta-langsung", {
                    credentials: "same-origin",
                    headers: { Accept: "application/json" },
                });
                if (!res.ok) throw new Error();
                const data = (await res.json()) as LiveBoard;
                if (alive) {
                    setBoard(data);
                    setError("");
                }
            } catch {
                if (alive)
                    setError(
                        "Peta langsung belum terbaca. Dicoba lagi otomatis.",
                    );
            }
        };
        void load();
        const timer = window.setInterval(() => void load(), 15_000);
        const onVisible = () => void load();
        document.addEventListener("visibilitychange", onVisible);
        return () => {
            alive = false;
            window.clearInterval(timer);
            document.removeEventListener("visibilitychange", onVisible);
        };
    }, []);

    useEffect(() => {
        if (!box.current || map.current) return;
        const m = L.map(box.current, { scrollWheelZoom: false });
        L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
            maxZoom: 19,
            attribution: "&copy; OpenStreetMap",
        }).addTo(m);
        m.setView([-6.2, 106.8], 12);
        layer.current = L.layerGroup().addTo(m);
        map.current = m;
        const ro = new ResizeObserver(() => m.invalidateSize());
        ro.observe(box.current);
        return () => {
            ro.disconnect();
            m.remove();
            map.current = null;
        };
    }, []);

    useEffect(() => {
        const m = map.current;
        const g = layer.current;
        if (!m || !g || !board) return;
        g.clearLayers();
        let bounds: L.LatLngBounds | null = null;
        for (const o of board.offices) {
            const c = L.latLng(o.lat, o.lng);
            L.circle(c, {
                radius: o.radius,
                color: "#e11d48",
                weight: 2,
                fillColor: "#e11d48",
                fillOpacity: 0.1,
            })
                .bindTooltip(`${o.name} · radius ${o.radius} m`)
                .addTo(g);
            bounds = bounds
                ? bounds.extend(c.toBounds(o.radius * 2.4))
                : c.toBounds(o.radius * 2.4);
        }
        for (const p of board.people) {
            if (!p.point || p.state === "none" || p.state === "off") continue;
            const ll = L.latLng(p.point.lat, p.point.lng);
            if (p.accuracy && p.state === "tracking") {
                L.circle(ll, {
                    radius: p.accuracy,
                    color: colorOf(p),
                    weight: 1,
                    dashArray: "4 4",
                    fillOpacity: 0.05,
                }).addTo(g);
            }
            const marker = L.marker(ll, {
                icon: personIcon(p),
                zIndexOffset: p.zone === "out" ? 600 : 400,
            }).addTo(g);
            marker.bindTooltip(
                `${p.name} · ${p.state === "done" ? `pulang ${p.check_out}` : p.zone === "out" ? "di luar zona" : "di dalam zona"}${p.distance !== null ? ` · ${p.distance.toLocaleString("id-ID")} m` : ""} · ${p.at ?? ""} WIB`,
                { direction: "top", offset: [0, -16] },
            );
            marker.on("click", () => openRef.current?.(p.user_id));
            bounds = bounds ? bounds.extend(ll) : ll.toBounds(300);
        }
        if (bounds && !fitted.current) {
            m.fitBounds(bounds, { padding: [24, 24], maxZoom: 17 });
            fitted.current = true;
        }
    }, [board]);

    const people = board?.people ?? [];
    const tracking = people.filter((p) => p.state === "tracking");
    const outside = tracking.filter((p) => p.zone === "out" && !p.stale);
    const stale = tracking.filter((p) => p.stale);

    return (
        <section className="overflow-hidden rounded-[12px] border border-border-subtle bg-surface">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle px-4 py-3">
                <div className="min-w-0">
                    <p className="flex items-center gap-2 text-[14.5px] font-semibold text-text-primary">
                        <span className="relative flex h-2.5 w-2.5">
                            <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75 motion-reduce:animate-none" />
                            <span className="relative inline-flex h-2.5 w-2.5 rounded-full bg-emerald-500" />
                        </span>
                        Peta langsung
                    </p>
                    <p className="text-[12px] text-text-muted">
                        {board
                            ? `Diperbarui ${board.now} WIB, otomatis tiap 15 detik`
                            : "Membaca titik karyawan..."}
                    </p>
                </div>
                <div className="flex flex-wrap gap-1.5 text-[11.5px] font-medium">
                    <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-emerald-800 ring-1 ring-emerald-200">
                        {tracking.length - outside.length - stale.length} di
                        zona
                    </span>
                    <span className="rounded-full bg-rose-50 px-2 py-0.5 text-rose-700 ring-1 ring-rose-200">
                        {outside.length} di luar zona
                    </span>
                    <span className="rounded-full bg-slate-100 px-2 py-0.5 text-slate-600 ring-1 ring-slate-200">
                        {stale.length} sinyal hilang
                    </span>
                </div>
            </div>
            {board && !board.tracking_enabled && (
                <p className="border-b border-amber-200 bg-amber-50 px-4 py-2 text-[12.5px] text-amber-900">
                    Titik real time sedang dimatikan Administrator di Kontrol
                    Absensi. Peta hanya menampilkan titik saat absen masuk.
                </p>
            )}
            <div className="grid lg:grid-cols-[minmax(0,1fr)_280px]">
                <div className="relative">
                    <div
                        ref={box}
                        className="relative z-0 h-[300px] w-full bg-surface-muted sm:h-[380px]"
                        role="img"
                        aria-label="Peta langsung posisi karyawan dan radius kantor"
                    />
                    {!board && !error && (
                        <div className="absolute inset-0 flex items-center justify-center text-[13px] text-text-muted">
                            <LoaderCircle className="mr-2 h-4 w-4 animate-spin" />{" "}
                            Memuat peta...
                        </div>
                    )}
                </div>
                <ul className="max-h-[380px] divide-y divide-border-subtle overflow-y-auto border-t border-border-subtle lg:border-t-0 lg:border-l">
                    {people.map((p) => (
                        <li key={p.user_id}>
                            <button
                                type="button"
                                onClick={() => onOpenStory?.(p.user_id)}
                                className="flex w-full items-center gap-2.5 px-4 py-2.5 text-left hover:bg-surface-muted"
                            >
                                <span
                                    className={`h-2.5 w-2.5 shrink-0 rounded-full ${p.alert === "late_missing" ? "animate-pulse bg-rose-600 shadow-[0_0_8px_rgba(244,63,94,0.9)] motion-reduce:animate-none" : ""}`}
                                    style={
                                        p.alert === "late_missing"
                                            ? undefined
                                            : {
                                                  background:
                                                      p.state === "none" ||
                                                      p.state === "off"
                                                          ? "#cbd5e1"
                                                          : colorOf(p),
                                              }
                                    }
                                    aria-hidden
                                />
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-[13px] font-medium text-text-primary">
                                        {p.name}
                                    </span>
                                    <span className="block truncate text-[11.5px] text-text-muted">
                                        {p.state === "none"
                                            ? p.alert === "late_missing"
                                                ? "Belum absen, lewat jam peringatan"
                                                : p.alert === "late"
                                                  ? "Belum absen, sudah lewat jam masuk"
                                                  : "Belum absen"
                                            : p.state === "off"
                                              ? (p.status_label ?? "Izin")
                                              : p.state === "done"
                                                ? `Pulang ${p.check_out} WIB`
                                                : p.stale
                                                  ? `Sinyal terakhir ${ageLabel(p.age_seconds)}`
                                                  : `${p.zone === "out" ? "Di luar zona" : "Di zona"}${p.distance !== null ? ` · ${p.distance.toLocaleString("id-ID")} m` : ""} · ${ageLabel(p.age_seconds)}`}
                                    </span>
                                </span>
                                {p.live && p.source === "android" && (
                                    <Smartphone
                                        className="h-3.5 w-3.5 shrink-0 text-text-muted"
                                        aria-label="Dari aplikasi Android"
                                    />
                                )}
                                {p.live &&
                                    p.source !== "android" &&
                                    p.state === "tracking" && (
                                        <Radio
                                            className="h-3.5 w-3.5 shrink-0 text-text-muted"
                                            aria-label="Langsung"
                                        />
                                    )}
                            </button>
                        </li>
                    ))}
                    {board && people.length === 0 && (
                        <li className="px-4 py-6 text-[13px] text-text-muted">
                            Belum ada akun wajib absen.
                        </li>
                    )}
                </ul>
            </div>
            {error && (
                <p className="border-t border-border-subtle px-4 py-2 text-[12px] text-danger">
                    {error}
                </p>
            )}
        </section>
    );
}
