import { Camera, Loader2, X } from "lucide-react";
import { useEffect, useRef, useState } from "react";

type Detected = { rawValue: string };
type Detector = { detect: (source: HTMLVideoElement) => Promise<Detected[]> };
type DetectorCtor = {
    new (options?: { formats?: string[] }): Detector;
    getSupportedFormats?: () => Promise<string[]>;
};

const WANTED = ["code_128", "code_39", "code_93", "codabar", "ean_13", "ean_8", "itf", "upc_a", "upc_e", "qr_code", "data_matrix", "pdf417"];

function detectorCtor(): DetectorCtor | null {
    return (window as unknown as { BarcodeDetector?: DetectorCtor }).BarcodeDetector ?? null;
}

/** Tombol kamera di sebelah kolom resi. Hasil scan langsung mengisi kolom, tetap bisa diketik manual. */
export function CameraScanButton({ onResult, label = "Scan resi dengan kamera" }: { onResult: (value: string) => void; label?: string }) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                className="inline-flex h-9 shrink-0 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-[13px] font-medium text-text-primary hover:bg-surface-muted"
                aria-label={label}
                title={label}
            >
                <Camera className="h-4 w-4" />
                <span className="sm:hidden">Kamera</span>
            </button>
            {open && (
                <CameraScanner
                    onClose={() => setOpen(false)}
                    onResult={(v) => {
                        setOpen(false);
                        onResult(v);
                    }}
                />
            )}
        </>
    );
}

function CameraScanner({ onClose, onResult }: { onClose: () => void; onResult: (value: string) => void }) {
    const video = useRef<HTMLVideoElement>(null);
    const done = useRef(onResult);
    done.current = onResult;
    const [status, setStatus] = useState<"start" | "scan" | "error">("start");
    const [message, setMessage] = useState("");

    useEffect(() => {
        let stream: MediaStream | null = null;
        let timer = 0;
        let stopped = false;

        const fail = (text: string) => {
            setStatus("error");
            setMessage(text);
        };

        (async () => {
            const Ctor = detectorCtor();
            if (!Ctor) {
                fail("HP atau browser ini belum mendukung scan kamera. Pakai Chrome di Android atau aplikasi CRM Junso, atau ketik nomor resi.");
                return;
            }
            if (!navigator.mediaDevices?.getUserMedia) {
                fail("Kamera hanya bisa dipakai di alamat https. Ketik nomor resi untuk sementara.");
                return;
            }

            let formats = WANTED;
            try {
                const supported = (await Ctor.getSupportedFormats?.()) ?? WANTED;
                formats = WANTED.filter((f) => supported.includes(f));
            } catch {
                formats = WANTED;
            }
            const detector = new Ctor(formats.length > 0 ? { formats } : undefined);

            try {
                stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: "environment" } }, audio: false });
            } catch {
                fail("Izin kamera ditolak. Izinkan kamera di pengaturan HP, lalu coba lagi.");
                return;
            }
            if (stopped || !video.current) return;
            video.current.srcObject = stream;
            await video.current.play().catch(() => undefined);
            setStatus("scan");

            const tick = async () => {
                if (stopped || !video.current) return;
                try {
                    const found = await detector.detect(video.current);
                    const value = found.map((f) => f.rawValue.trim()).find((v) => v.length >= 6);
                    if (value) {
                        navigator.vibrate?.(80);
                        done.current(value);
                        return;
                    }
                } catch {
                    // Bingkai belum siap, coba lagi di putaran berikutnya.
                }
                timer = window.setTimeout(() => void tick(), 250);
            };
            void tick();
        })();

        return () => {
            stopped = true;
            window.clearTimeout(timer);
            stream?.getTracks().forEach((t) => t.stop());
        };
    }, []);

    return (
        <div className="fixed inset-0 z-[80] flex items-end justify-center bg-black/70 sm:items-center" role="dialog" aria-modal="true" aria-label="Scan resi">
            <div className="flex max-h-[92dvh] w-full max-w-md flex-col overflow-y-auto rounded-t-[12px] border border-border-subtle bg-surface shadow-lg sm:rounded-[12px]">
                <div className="flex items-center justify-between border-b border-border-subtle px-4 py-3">
                    <p className="text-sm font-semibold text-text-primary">Scan resi</p>
                    <button type="button" onClick={onClose} className="rounded-lg p-1 text-text-muted hover:bg-surface-muted" aria-label="Tutup">
                        <X className="h-5 w-5" />
                    </button>
                </div>
                {status === "error" ? (
                    <p className="px-4 py-6 text-[13px] text-text-secondary">{message}</p>
                ) : (
                    <div className="relative bg-black">
                        <video ref={video} className="aspect-[3/4] max-h-[55dvh] w-full object-cover sm:aspect-video" playsInline muted />
                        <div className="pointer-events-none absolute inset-x-8 top-1/2 h-24 -translate-y-1/2 rounded-xl border-2 border-white/90 shadow-[0_0_0_9999px_rgba(0,0,0,0.35)]" />
                        {status === "start" && (
                            <p className="absolute inset-x-0 bottom-3 flex items-center justify-center gap-2 text-xs text-white">
                                <Loader2 className="h-4 w-4 animate-spin" /> Menyalakan kamera...
                            </p>
                        )}
                        {status === "scan" && <p className="absolute inset-x-0 bottom-3 text-center text-xs text-white">Arahkan barcode resi ke dalam kotak.</p>}
                    </div>
                )}
                <div className="px-4 py-3">
                    <button type="button" onClick={onClose} className="h-10 w-full rounded-lg border border-border-subtle text-[13px] font-medium text-text-primary hover:bg-surface-muted">
                        Ketik manual saja
                    </button>
                </div>
            </div>
        </div>
    );
}
