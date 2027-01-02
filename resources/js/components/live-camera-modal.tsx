import {
    Camera,
    Check,
    ImagePlus,
    RefreshCw,
    RotateCcw,
    SwitchCamera,
    X,
} from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";

export type CameraFacingMode = "environment" | "user";

export function LiveCameraModal({
    open,
    onClose,
    onCapture,
    onCaptureMany,
    initialFacingMode = "environment",
    title = "Kamera Live",
}: {
    open: boolean;
    onClose: () => void;
    onCapture: (file: File) => void;
    onCaptureMany?: (files: File[]) => void;
    initialFacingMode?: CameraFacingMode;
    title?: string;
}) {
    const [facingMode, setFacingMode] =
        useState<CameraFacingMode>(initialFacingMode);
    const [status, setStatus] = useState<
        "starting" | "live" | "preview" | "error"
    >("starting");
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const [capturedFile, setCapturedFile] = useState<File | null>(null);
    const [capturedUrl, setCapturedUrl] = useState<string | null>(null);
    const [retryTick, setRetryTick] = useState(0);

    const videoRef = useRef<HTMLVideoElement | null>(null);
    const streamRef = useRef<MediaStream | null>(null);
    const nativeCamRef = useRef<HTMLInputElement | null>(null);
    const galleryRef = useRef<HTMLInputElement | null>(null);
    const capturedUrlRef = useRef<string | null>(null);

    const stopStream = useCallback(() => {
        if (streamRef.current) {
            streamRef.current.getTracks().forEach((track) => track.stop());
            streamRef.current = null;
        }
        if (videoRef.current) {
            videoRef.current.srcObject = null;
        }
    }, []);

    const clearPreview = useCallback(() => {
        if (capturedUrlRef.current) {
            URL.revokeObjectURL(capturedUrlRef.current);
            capturedUrlRef.current = null;
        }
        setCapturedUrl(null);
        setCapturedFile(null);
    }, []);

    useEffect(() => {
        if (!open) {
            stopStream();
            clearPreview();
            setStatus("starting");
            setErrorMessage(null);
            return;
        }
        setFacingMode(initialFacingMode);
        setStatus("starting");
        setErrorMessage(null);
    }, [open, initialFacingMode, stopStream, clearPreview]);

    useEffect(() => {
        if (!open) {
            return;
        }

        const onKeyDown = (e: KeyboardEvent) => {
            if (e.key === "Escape") {
                onClose();
            }
        };
        window.addEventListener("keydown", onKeyDown);
        return () => window.removeEventListener("keydown", onKeyDown);
    }, [open, onClose]);

    useEffect(() => {
        if (!open || status === "preview") {
            return;
        }

        let cancelled = false;

        const bootCamera = async () => {
            stopStream();
            setStatus("starting");
            setErrorMessage(null);

            if (
                typeof navigator === "undefined" ||
                !navigator.mediaDevices ||
                typeof navigator.mediaDevices.getUserMedia !== "function"
            ) {
                setStatus("error");
                setErrorMessage(
                    "Kamera live di browser membutuhkan koneksi HTTPS/localhost. Anda tetap bisa memakai tombol Kamera HP atau Galeri di bawah.",
                );
                return;
            }

            try {
                let stream: MediaStream;
                try {
                    stream = await navigator.mediaDevices.getUserMedia({
                        video: {
                            facingMode: { ideal: facingMode },
                            width: { ideal: 1280 },
                            height: { ideal: 960 },
                        },
                        audio: false,
                    });
                } catch {
                    stream = await navigator.mediaDevices.getUserMedia({
                        video: true,
                        audio: false,
                    });
                }

                if (cancelled) {
                    stream.getTracks().forEach((track) => track.stop());
                    return;
                }

                streamRef.current = stream;
                if (videoRef.current) {
                    videoRef.current.srcObject = stream;
                    await videoRef.current.play().catch(() => {});
                }
                if (!cancelled) {
                    setStatus("live");
                }
            } catch (err) {
                if (cancelled) {
                    return;
                }
                const errName =
                    err instanceof DOMException ? err.name : "CameraError";
                if (
                    errName === "NotAllowedError" ||
                    errName === "PermissionDeniedError"
                ) {
                    setErrorMessage(
                        "Izin kamera ditolak oleh browser. Izinkan akses kamera di pengaturan browser atau pakai tombol Kamera HP di bawah.",
                    );
                } else if (
                    errName === "NotFoundError" ||
                    errName === "DevicesNotFoundError"
                ) {
                    setErrorMessage(
                        "Kamera tidak ditemukan pada perangkat ini. Silakan pilih foto dari Galeri atau Kamera HP.",
                    );
                } else if (errName === "NotReadableError") {
                    setErrorMessage(
                        "Kamera sedang dipakai aplikasi lain. Tutup aplikasi kamera lain lalu tekan Coba Lagi.",
                    );
                } else {
                    setErrorMessage(
                        "Kamera live gagal dibuka di browser ini. Anda tetap bisa mengambil foto lewat tombol Kamera HP di bawah.",
                    );
                }
                setStatus("error");
            }
        };

        void bootCamera();

        return () => {
            cancelled = true;
            stopStream();
        };
    }, [open, facingMode, retryTick, status === "preview", stopStream]);

    if (!open) {
        return null;
    }

    const handleSwitchCamera = (nextMode?: CameraFacingMode) => {
        const target: CameraFacingMode =
            nextMode ?? (facingMode === "environment" ? "user" : "environment");
        clearPreview();
        setFacingMode(target);
        setStatus("starting");
    };

    const handleCapture = () => {
        const video = videoRef.current;
        if (!video) {
            return;
        }

        const rawWidth = video.videoWidth || 1280;
        const rawHeight = video.videoHeight || 720;
        const maxEdge = 1600;
        const scale = Math.min(1, maxEdge / Math.max(rawWidth, rawHeight));
        const width = Math.max(1, Math.round(rawWidth * scale));
        const height = Math.max(1, Math.round(rawHeight * scale));

        const canvas = document.createElement("canvas");
        canvas.width = width;
        canvas.height = height;
        const ctx = canvas.getContext("2d");
        if (!ctx) {
            return;
        }

        ctx.drawImage(video, 0, 0, width, height);
        canvas.toBlob(
            (blob) => {
                if (!blob) {
                    return;
                }
                const label = facingMode === "user" ? "depan" : "belakang";
                const file = new File(
                    [blob],
                    `kamera-${label}-${Date.now()}.jpg`,
                    { type: "image/jpeg" },
                );
                clearPreview();
                const objectUrl = URL.createObjectURL(file);
                capturedUrlRef.current = objectUrl;
                setCapturedFile(file);
                setCapturedUrl(objectUrl);
                stopStream();
                setStatus("preview");
            },
            "image/jpeg",
            0.88,
        );
    };

    const handleFallbackFile = (files: File[] | File | null) => {
        const list = Array.isArray(files) ? files : files ? [files] : [];
        if (list.length === 0) {
            return;
        }
        stopStream();
        clearPreview();
        if (onCaptureMany) {
            onCaptureMany(list);
        } else {
            list.forEach((f) => onCapture(f));
        }
        onClose();
    };

    const handleUseCapturedPhoto = (keepOpen = false) => {
        if (!capturedFile) {
            return;
        }
        const fileToSend = capturedFile;
        clearPreview();
        onCapture(fileToSend);
        if (keepOpen) {
            setStatus("starting");
            setRetryTick((t) => t + 1);
        } else {
            onClose();
        }
    };

    return (
        <div
            className="fixed inset-0 z-[70] flex items-center justify-center bg-slate-950/90 sm:p-4"
            role="dialog"
            aria-modal="true"
            aria-label={title}
        >
            <input
                ref={nativeCamRef}
                type="file"
                accept="image/*"
                capture={facingMode === "user" ? "user" : "environment"}
                className="hidden"
                onChange={(e) => {
                    handleFallbackFile(e.target.files?.[0] ?? null);
                    e.target.value = "";
                }}
            />
            <input
                ref={galleryRef}
                type="file"
                accept="image/*,video/*"
                multiple
                className="hidden"
                onChange={(e) => {
                    handleFallbackFile(Array.from(e.target.files ?? []));
                    e.target.value = "";
                }}
            />

            <div className="flex h-[100dvh] w-full flex-col bg-slate-950 text-white sm:h-auto sm:max-h-[92dvh] sm:max-w-lg sm:overflow-y-auto sm:rounded-[12px] sm:border sm:border-white/15 sm:shadow-xl">
                {/* Header Kamera */}
                <div className="pt-safe flex flex-wrap items-center justify-between gap-2 border-b border-white/10 px-4 py-3">
                    <div className="flex items-center gap-2.5">
                        <span className="flex h-8 w-8 items-center justify-center rounded-lg border border-white/15 bg-white/10 text-white">
                            <Camera className="h-4 w-4" />
                        </span>
                        <div>
                            <h2 className="text-sm font-semibold text-white">
                                {title}
                            </h2>
                            <p className="text-[11px] text-slate-300">
                                {facingMode === "environment"
                                    ? "Kamera Belakang aktif"
                                    : "Kamera Depan aktif"}
                            </p>
                        </div>
                    </div>

                    <div className="flex items-center gap-1.5">
                        <div className="flex rounded-xl border border-white/15 bg-white/5 p-0.5 text-[11px] font-semibold">
                            <button
                                type="button"
                                onClick={() =>
                                    handleSwitchCamera("environment")
                                }
                                className={`rounded-lg px-2.5 py-1 transition-colors ${
                                    facingMode === "environment"
                                        ? "bg-teal-600 text-white"
                                        : "text-slate-300 hover:text-white"
                                }`}
                            >
                                Belakang
                            </button>
                            <button
                                type="button"
                                onClick={() => handleSwitchCamera("user")}
                                className={`rounded-lg px-2.5 py-1 transition-colors ${
                                    facingMode === "user"
                                        ? "bg-teal-600 text-white"
                                        : "text-slate-300 hover:text-white"
                                }`}
                            >
                                Depan
                            </button>
                        </div>

                        <button
                            type="button"
                            onClick={onClose}
                            aria-label="Tutup kamera"
                            className="rounded-xl border border-white/15 bg-white/5 p-2 text-slate-300 hover:bg-white/10 hover:text-white"
                        >
                            <X className="h-4 w-4" />
                        </button>
                    </div>
                </div>

                {/* Viewfinder / Preview */}
                <div className="relative flex min-h-0 flex-1 items-center justify-center overflow-hidden bg-black sm:max-h-[55dvh] sm:aspect-[4/3] sm:flex-none">
                    {status === "preview" && capturedUrl ? (
                        <img
                            src={capturedUrl}
                            alt="Hasil foto kamera"
                            className="h-full w-full object-contain"
                        />
                    ) : status === "error" ? (
                        <div className="max-w-sm space-y-3 px-6 py-8 text-center">
                            <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-[10px] bg-rose-500/20 text-rose-300">
                                <Camera className="h-6 w-6" />
                            </div>
                            <p className="text-xs leading-relaxed text-slate-200">
                                {errorMessage}
                            </p>
                            <div className="flex flex-wrap justify-center gap-2 pt-1">
                                <button
                                    type="button"
                                    onClick={() =>
                                        nativeCamRef.current?.click()
                                    }
                                    className="inline-flex justify-center items-center gap-1.5 rounded-lg bg-teal-600 px-3.5 h-9 text-[13px] font-medium text-white hover:bg-teal-500"
                                >
                                    <Camera className="h-3.5 w-3.5" />
                                    Buka Kamera HP
                                </button>
                                <button
                                    type="button"
                                    onClick={() => galleryRef.current?.click()}
                                    className="inline-flex justify-center items-center gap-1.5 rounded-lg border border-white/20 bg-white/10 px-3.5 h-9 text-[13px] font-medium text-white hover:bg-white/15"
                                >
                                    <ImagePlus className="h-3.5 w-3.5" />
                                    Pilih Galeri
                                </button>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setStatus("starting");
                                        setRetryTick((t) => t + 1);
                                    }}
                                    className="inline-flex justify-center items-center gap-1.5 rounded-lg border border-white/20 px-3.5 h-9 text-[13px] font-medium text-slate-200 hover:bg-white/10"
                                >
                                    <RefreshCw className="h-3.5 w-3.5" />
                                    Coba Lagi
                                </button>
                            </div>
                        </div>
                    ) : (
                        <>
                            <video
                                ref={videoRef}
                                autoPlay
                                playsInline
                                muted
                                className={`h-full w-full object-cover ${
                                    facingMode === "user" ? "-scale-x-100" : ""
                                }`}
                            />

                            {status === "starting" && (
                                <div className="absolute inset-0 flex flex-col items-center justify-center gap-2 bg-slate-950/75">
                                    <RefreshCw className="h-6 w-6 animate-spin text-teal-400" />
                                    <p className="text-xs font-medium text-slate-200">
                                        Menyalakan kamera{" "}
                                        {facingMode === "user"
                                            ? "depan"
                                            : "belakang"}
                                        ...
                                    </p>
                                </div>
                            )}

                            {status === "live" && (
                                <>
                                    <div className="pointer-events-none absolute top-3 left-3 inline-flex items-center gap-1.5 rounded-md bg-black/75 px-2.5 py-1 text-[11px] font-semibold text-white">
                                        <span className="h-2 w-2 rounded-full bg-accent" />
                                        LIVE ·{" "}
                                        {facingMode === "user"
                                            ? "Depan"
                                            : "Belakang"}
                                    </div>
                                    <div className="pointer-events-none absolute inset-6 rounded-[10px] border border-white/20" />
                                </>
                            )}
                        </>
                    )}
                </div>

                {/* Tombol Kontrol Bawah */}
                <div className="border-t border-white/10 bg-slate-950 px-4 pt-3.5 pb-[max(0.875rem,env(safe-area-inset-bottom))]">
                    {status === "preview" ? (
                        <div className="flex flex-wrap items-center justify-between gap-2.5">
                            <button
                                type="button"
                                onClick={() => {
                                    clearPreview();
                                    setStatus("starting");
                                }}
                                className="inline-flex flex-1 items-center justify-center gap-1.5 rounded-xl border border-white/20 bg-white/10 px-4 py-2.5 text-xs font-semibold text-white hover:bg-white/15"
                            >
                                <RotateCcw className="h-4 w-4" />
                                Foto Ulang
                            </button>
                            <button
                                type="button"
                                onClick={() => handleUseCapturedPhoto(true)}
                                className="inline-flex flex-1 items-center justify-center gap-1.5 rounded-xl border border-teal-400/50 bg-teal-600/25 px-3 py-2.5 text-xs font-semibold text-teal-100 hover:bg-teal-600/40"
                            >
                                + Foto Lagi
                            </button>
                            <button
                                type="button"
                                onClick={() => handleUseCapturedPhoto(false)}
                                className="inline-flex flex-1 items-center justify-center gap-1.5 rounded-xl bg-teal-600 px-3 py-2.5 text-xs font-semibold text-white hover:bg-teal-500"
                            >
                                <Check className="h-4 w-4" />
                                Pakai &amp; Tutup
                            </button>
                        </div>
                    ) : (
                        <div className="flex items-center justify-between gap-3">
                            <button
                                type="button"
                                onClick={() => galleryRef.current?.click()}
                                className="inline-flex min-w-[84px] items-center justify-center gap-1.5 rounded-xl border border-white/15 bg-white/5 px-3 py-2.5 text-xs font-semibold text-slate-200 hover:bg-white/10"
                            >
                                <ImagePlus className="h-4 w-4" />
                                Galeri
                            </button>

                            <button
                                type="button"
                                disabled={status !== "live"}
                                onClick={handleCapture}
                                aria-label="Ambil foto"
                                className="flex h-16 w-16 shrink-0 items-center justify-center rounded-full border-4 border-white/35 bg-white text-slate-950 shadow-lg transition-transform active:scale-95 disabled:opacity-40"
                            >
                                <Camera className="h-6 w-6" />
                            </button>

                            <button
                                type="button"
                                onClick={() => handleSwitchCamera()}
                                className="inline-flex min-w-[84px] items-center justify-center gap-1.5 rounded-xl border border-white/15 bg-white/5 px-3 py-2.5 text-xs font-semibold text-slate-200 hover:bg-white/10"
                            >
                                <SwitchCamera className="h-4 w-4" />
                                <span>
                                    {facingMode === "environment"
                                        ? "Depan"
                                        : "Belakang"}
                                </span>
                            </button>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
