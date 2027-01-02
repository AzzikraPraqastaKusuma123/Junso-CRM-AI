import { Camera, LoaderCircle, RefreshCw, SwitchCamera, X } from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
import { SignScanOverlay } from "@/components/attendance/sign-scan-overlay";
import { btn } from "@/components/ui";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import { distanceMeters, formatDistance } from "@/lib/attendance-geo";
import {
    captureStampedPhoto,
    computeZoneSummary,
    formatStampDate,
    formatStampTime,
    type PhotoStampData,
    type StampOffice,
    type StampUserPoint,
} from "@/lib/attendance-photo-stamp";

export type CameraStampConfig = {
    /** ISO timestamp server saat halaman dimuat agar jam stempel sinkron dengan WIB server. */
    serverNow: string;
    userName: string;
    actionLabel: string;
    office: StampOffice | null;
    userPoint: StampUserPoint | null;
    /** Status pembacaan GPS (misal "Membaca GPS..." atau pesan error). */
    geoStatusText?: string | null;
};

/** Peta mini vektor 2 titik di preview kamera live, selaras dengan stempel yang dicetak ke foto. */
function LiveMiniZonePreview({
    office,
    userPoint,
    status,
    distance,
}: {
    office: StampOffice | null;
    userPoint: StampUserPoint | null;
    status: "inside" | "edge" | "outside" | "unknown";
    distance: number | null;
}) {
    // Hitung posisi relatif titik kantor (merah) dan titik user (biru) dalam kotak 64x64.
    const coords = useMemo(() => {
        if (!office && !userPoint) {
            return { ox: 32, oy: 32, ux: null as number | null, uy: null as number | null, r: 16 };
        }
        if (office && !userPoint) {
            return { ox: 32, oy: 32, ux: null, uy: null, r: 18 };
        }
        if (!office && userPoint) {
            return { ox: null as number | null, oy: null as number | null, ux: 32, uy: 32, r: 0 };
        }
        const latFactor = 111_320;
        const lngFactor = 111_320 * Math.cos(((office!.lat + userPoint!.lat) / 2) * (Math.PI / 180));
        const dxM = (userPoint!.lng - office!.lng) * lngFactor;
        const dyM = -(userPoint!.lat - office!.lat) * latFactor;
        const d = distanceMeters(office!.lat, office!.lng, userPoint!.lat, userPoint!.lng);
        const halfSpan = Math.max(office!.radius * 1.35, d * 0.95, 90);
        const pxPerM = 24 / halfSpan;
        const midX = dxM / 2;
        const midY = dyM / 2;
        const ox = 32 - midX * pxPerM;
        const oy = 32 - midY * pxPerM;
        const ux = 32 + (dxM - midX) * pxPerM;
        const uy = 32 + (dyM - midY) * pxPerM;
        const r = Math.max(7, Math.min(24, office!.radius * pxPerM));
        return { ox, oy, ux, uy, r };
    }, [office, userPoint]);

    const lineColor =
        status === "inside"
            ? "#10b981"
            : status === "edge"
              ? "#f59e0b"
              : "#3b82f6";

    return (
        <div className="relative h-[68px] w-[68px] shrink-0 overflow-hidden rounded-[6px] border border-white/30 bg-[#e8edf4]">
            <svg viewBox="0 0 64 64" className="h-full w-full" aria-hidden>
                <path
                    d="M16 0V64M32 0V64M48 0V64M0 16H64M0 32H64M0 48H64"
                    stroke="rgba(15,23,42,0.09)"
                    strokeWidth="1"
                />
                {coords.ox !== null && coords.oy !== null && coords.r > 0 && (
                    <circle
                        cx={coords.ox}
                        cy={coords.oy}
                        r={coords.r}
                        fill="rgba(225,29,72,0.2)"
                        stroke="#e11d48"
                        strokeWidth="1.4"
                    />
                )}
                {coords.ox !== null &&
                    coords.oy !== null &&
                    coords.ux !== null &&
                    coords.uy !== null && (
                        <line
                            x1={coords.ox}
                            y1={coords.oy}
                            x2={coords.ux}
                            y2={coords.uy}
                            stroke={lineColor}
                            strokeWidth="1.6"
                            strokeDasharray="3 2.5"
                        />
                    )}
                {coords.ox !== null && coords.oy !== null && (
                    <circle
                        cx={coords.ox}
                        cy={coords.oy}
                        r="3.8"
                        fill="#e11d48"
                        stroke="#ffffff"
                        strokeWidth="1.5"
                    />
                )}
                {coords.ux !== null && coords.uy !== null && (
                    <>
                        <circle
                            cx={coords.ux}
                            cy={coords.uy}
                            r="6.5"
                            fill="rgba(37,99,235,0.28)"
                        />
                        <circle
                            cx={coords.ux}
                            cy={coords.uy}
                            r="3.5"
                            fill="#2563eb"
                            stroke="#ffffff"
                            strokeWidth="1.5"
                        />
                    </>
                )}
            </svg>
            <div className="absolute inset-x-0 bottom-0 bg-[#09103A]/85 px-1 py-0.5 text-center text-[8.5px] font-semibold tracking-tight text-white tabular-nums">
                {distance !== null
                    ? formatDistance(distance)
                    : office
                      ? `R ${office.radius}m`
                      : "PETA"}
            </div>
        </div>
    );
}

/**
 * Kamera live khusus absensi (wajib kamera langsung, tanpa akses galeri).
 * Bila stamp disediakan, foto otomatis dibubuhi stempel permanen: jam WIB, hari dan tanggal,
 * peta mini zona 2 titik (kantor + radius dan posisi user), alamat, serta koordinat GPS.
 */
export function CameraCapture({
    title,
    hint,
    onClose,
    onCapture,
    startFacing = "user",
    stamp,
    signText,
    signAlt = null,
}: {
    title: string;
    hint: string;
    onClose: () => void;
    onCapture: (photo: Blob) => void;
    /** Kamera depan untuk selfie absen, kamera belakang untuk foto plang / patokan. */
    startFacing?: "user" | "environment";
    /** Data stempel waktu dan peta zona yang ditampilkan live dan dicetak permanen pada foto. */
    stamp?: CameraStampConfig;
    /** Tulisan kantor yang dibaca langsung di kamera, misalnya PT Bangun Prima Makmur. Hanya panduan. */
    signText?: string | null;
    signAlt?: { parts: string[]; min: number } | null;
}) {
    const video = useRef<HTMLVideoElement>(null);
    const [facing, setFacing] = useState<"user" | "environment">(startFacing);
    const [status, setStatus] = useState<"start" | "live" | "error">("start");
    const [capturing, setCapturing] = useState(false);
    const [error, setError] = useState("");
    const [shot, setShot] = useState<{ blob: Blob; url: string } | null>(null);
    useModalBehavior(true, onClose);

    const serverOffset = useMemo(
        () =>
            stamp ? new Date(stamp.serverNow).getTime() - Date.now() : 0,
        [stamp?.serverNow],
    );
    const [liveNow, setLiveNow] = useState(
        () => new Date(Date.now() + serverOffset),
    );

    useEffect(() => {
        if (!stamp || shot) return;
        setLiveNow(new Date(Date.now() + serverOffset));
        const id = window.setInterval(
            () => setLiveNow(new Date(Date.now() + serverOffset)),
            1000,
        );
        return () => window.clearInterval(id);
    }, [serverOffset, shot, stamp]);

    useEffect(() => {
        if (shot) return;
        let stream: MediaStream | null = null;
        let stopped = false;
        setStatus("start");

        (async () => {
            if (!navigator.mediaDevices?.getUserMedia) {
                setError(
                    "Kamera langsung tidak bisa dibuka di browser ini. Gunakan Chrome terbaru atau aplikasi CRM Junso.",
                );
                setStatus("error");
                return;
            }
            try {
                stream = await navigator.mediaDevices.getUserMedia({
                    video: {
                        facingMode: { ideal: facing },
                        width: { ideal: 1280 },
                        height: { ideal: 960 },
                    },
                    audio: false,
                });
            } catch {
                setError(
                    "Izin kamera ditolak. Aktifkan izin kamera untuk CRM Junso lalu coba lagi.",
                );
                setStatus("error");
                return;
            }
            if (stopped || !video.current) {
                stream.getTracks().forEach((t) => t.stop());
                return;
            }
            video.current.srcObject = stream;
            await video.current.play().catch(() => undefined);
            // Tunggu frame pertama benar-benar masuk supaya foto tidak hitam.
            for (let i = 0; i < 30 && !stopped; i++) {
                const v = video.current;
                if (v && v.readyState >= 2 && v.videoWidth > 0) break;
                await new Promise((r) => setTimeout(r, 100));
            }
            if (stopped) return;
            setStatus("live");
        })();

        return () => {
            stopped = true;
            stream?.getTracks().forEach((t) => t.stop());
        };
    }, [facing, shot]);

    useEffect(
        () => () => {
            if (shot) URL.revokeObjectURL(shot.url);
        },
        [shot],
    );

    const zone = useMemo(
        () =>
            stamp ? computeZoneSummary(stamp.office, stamp.userPoint) : null,
        [stamp],
    );

    const take = async () => {
        const v = video.current;
        if (!v || v.videoWidth === 0 || capturing) return;
        setCapturing(true);
        try {
            const payload: PhotoStampData | null = stamp
                ? {
                      capturedAt: new Date(Date.now() + serverOffset),
                      userName: stamp.userName,
                      actionLabel: stamp.actionLabel,
                      office: stamp.office,
                      userPoint: stamp.userPoint,
                  }
                : null;
            const blob = await captureStampedPhoto(v, payload, 960, 0.8);
            if (!blob) return;
            navigator.vibrate?.(40);
            setShot({ blob, url: URL.createObjectURL(blob) });
        } finally {
            setCapturing(false);
        }
    };

    const dotColor =
        zone?.status === "inside"
            ? "bg-emerald-400"
            : zone?.status === "edge"
              ? "bg-amber-400"
              : zone?.status === "outside"
                ? "bg-rose-400"
                : "bg-slate-400";

    return (
        <div
            className="fixed inset-0 z-[90] flex items-stretch justify-center bg-black/80 sm:items-center sm:p-4"
            role="dialog"
            aria-modal="true"
            aria-label={title}
        >
            <div className="flex h-dvh max-h-dvh w-full max-w-md flex-col overflow-hidden bg-surface shadow-2xl sm:h-auto sm:max-h-[92dvh] sm:rounded-[12px]">
                <div className="pt-safe flex shrink-0 items-center justify-between border-b border-border-subtle px-4 py-3">
                    <div className="min-w-0">
                        <p className="text-[14px] font-semibold text-text-primary">
                            {title}
                        </p>
                        <p className="mt-0.5 flex items-center gap-1.5 text-[11.5px] text-text-muted">
                            <span className="h-1.5 w-1.5 rounded-full bg-rose-600" />
                            Kamera langsung
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="inline-flex h-10 w-10 items-center justify-center rounded-lg text-text-muted hover:bg-surface-muted sm:h-8 sm:w-8"
                        aria-label="Tutup kamera"
                    >
                        <X className="h-5 w-5" />
                    </button>
                </div>

                <div className="relative min-h-[200px] flex-1 overflow-hidden bg-black sm:aspect-[3/4] sm:max-h-[calc(92dvh-8.5rem)]">
                    {shot ? (
                        <img
                            src={shot.url}
                            alt="Hasil foto live absen berstempel"
                            className="h-full w-full object-contain"
                        />
                    ) : (
                        <>
                            <video
                                ref={video}
                                playsInline
                                muted
                                className={`h-full w-full object-cover ${facing === "user" ? "-scale-x-100" : ""}`}
                            />
                            {status === "live" && (
                                <div className="pointer-events-none absolute inset-0 flex flex-col justify-between p-3">
                                    {/* Instruksi singkat di bagian atas */}
                                    <div className="mx-auto line-clamp-2 max-w-[94%] rounded-md bg-black/60 px-3 py-1.5 text-center text-[11.5px] leading-snug text-white backdrop-blur-[2px]">
                                        {hint}
                                    </div>

                                    {/* Bingkai pandu sudut minimalis */}
                                    <div
                                        className="relative mx-auto h-[44%] w-[78%]"
                                        data-scan-frame
                                    >
                                        <span className="absolute top-0 left-0 h-5 w-5 rounded-tl-md border-t-2 border-l-2 border-white/75" />
                                        <span className="absolute top-0 right-0 h-5 w-5 rounded-tr-md border-t-2 border-r-2 border-white/75" />
                                        <span className="absolute bottom-0 left-0 h-5 w-5 rounded-bl-md border-b-2 border-l-2 border-white/75" />
                                        <span className="absolute right-0 bottom-0 h-5 w-5 rounded-br-md border-r-2 border-b-2 border-white/75" />
                                    </div>

                                    {/* Preview stempel live (jam WIB, hari & tanggal, peta zona 2 titik, koordinat) */}
                                    {stamp && zone && (
                                        <div className="flex items-center gap-2.5 rounded-[10px] border border-white/20 bg-[#09103A]/82 p-2.5 text-white backdrop-blur-[2px]">
                                            <LiveMiniZonePreview
                                                office={stamp.office}
                                                userPoint={stamp.userPoint}
                                                status={zone.status}
                                                distance={zone.distance}
                                            />
                                            <div className="min-w-0 flex-1 space-y-0.5">
                                                <div className="flex items-center gap-2">
                                                    <span className="text-[16px] leading-none font-bold tracking-tight tabular-nums">
                                                        {formatStampTime(liveNow)}
                                                    </span>
                                                    <span className="rounded bg-[#F2B544]/20 px-1.5 py-0.5 text-[9.5px] font-bold tracking-wide text-[#F2B544] uppercase">
                                                        Live
                                                    </span>
                                                </div>
                                                <p className="truncate text-[11px] font-medium text-white/95">
                                                    {formatStampDate(liveNow)}
                                                </p>
                                                <p className="flex items-center gap-1.5 truncate text-[10.5px] text-slate-200">
                                                    <span
                                                        className={`h-1.5 w-1.5 shrink-0 rounded-full ${dotColor}`}
                                                    />
                                                    <span className="truncate">
                                                        {stamp.geoStatusText ||
                                                            `Zona Kantor · ${zone.detail}`}
                                                    </span>
                                                </p>
                                                {stamp.office?.address && (
                                                    <p className="truncate text-[10px] text-slate-300">
                                                        {stamp.office.address}
                                                    </p>
                                                )}
                                                <p className="truncate text-[9.5px] text-slate-300/90 tabular-nums">
                                                    {stamp.userPoint
                                                        ? `${stamp.userPoint.lat.toFixed(5)}, ${stamp.userPoint.lng.toFixed(5)} (±${Math.round(stamp.userPoint.accuracy)} m)`
                                                        : "Membaca koordinat GPS..."}
                                                    {" · "}
                                                    {stamp.userName}
                                                </p>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}
                            {status === "live" && signText && (
                                <SignScanOverlay
                                    video={video}
                                    text={signText}
                                    alt={signAlt}
                                    mirrored={facing === "user"}
                                />
                            )}
                            {status === "start" && (
                                <div className="absolute inset-0 flex flex-col items-center justify-center gap-2 text-white/85">
                                    <LoaderCircle className="h-7 w-7 animate-spin" />
                                    <p className="text-[12px]">
                                        Membuka kamera langsung...
                                    </p>
                                </div>
                            )}
                            {status === "error" && (
                                <div className="absolute inset-0 flex items-center justify-center p-6 text-center text-[13px] leading-relaxed text-white">
                                    {error}
                                </div>
                            )}
                        </>
                    )}
                </div>

                <div className="flex items-center gap-2 border-t border-border-subtle px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                    {shot ? (
                        <>
                            <button
                                type="button"
                                className={`${btn.secondary} flex-1`}
                                onClick={() => setShot(null)}
                            >
                                <RefreshCw className="h-4 w-4" /> Ambil ulang
                            </button>
                            <button
                                type="button"
                                className={`${btn.primary} flex-1`}
                                onClick={() => onCapture(shot.blob)}
                            >
                                Kirim foto absen
                            </button>
                        </>
                    ) : (
                        <>
                            <button
                                type="button"
                                className={btn.secondary}
                                onClick={() =>
                                    setFacing((f) =>
                                        f === "user" ? "environment" : "user",
                                    )
                                }
                                aria-label="Ganti kamera depan atau belakang"
                                title="Ganti kamera depan / belakang"
                            >
                                <SwitchCamera className="h-4 w-4" />
                            </button>
                            <button
                                type="button"
                                className={`${btn.primary} flex-1`}
                                disabled={status !== "live" || capturing}
                                onClick={() => void take()}
                            >
                                {capturing ? (
                                    <LoaderCircle className="h-4 w-4 animate-spin" />
                                ) : (
                                    <Camera className="h-4 w-4" />
                                )}
                                {capturing
                                    ? "Mencetak stempel..."
                                    : "Ambil foto live"}
                            </button>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}
