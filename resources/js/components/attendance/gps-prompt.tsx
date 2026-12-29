import { CheckCircle2, LocateFixed, MapPinOff, X } from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { btn } from "@/components/ui";
import {
    GeoError,
    gpsState,
    openGpsSettings,
    readLocation,
    type GpsState,
} from "@/lib/attendance-geo";

/** off: GPS mati. denied: izin lokasi ditolak. prompt: izin belum diberikan. timeout: lokasi tidak terbaca. */
export type GpsIssue = "off" | "denied" | "prompt" | "timeout";

/** Aplikasi Android 1.3.7 ke atas menjawab status, jadi tombolnya bisa membuka pengaturan HP. */
function nativeApp(state: GpsState): boolean {
    return state.android && state.perm !== "unknown";
}

function issueOf(state: GpsState): GpsIssue | null {
    if (state.perm === "denied") return "denied";
    if (state.perm === "prompt") return "prompt";
    if (state.on === false) return "off";
    return null;
}

/** Kesalahan lokasi dari tombol absen menjadi jenis pop up. Aplikasi lama dan browser tanpa GPS tetap memakai pesan biasa. */
export function issueFromError(e: unknown): GpsIssue | null {
    if (!(e instanceof GeoError)) return null;
    if (e.kind === "off" || e.kind === "denied" || e.kind === "timeout") {
        return e.kind;
    }
    return null;
}

export type GpsGuard = {
    issue: GpsIssue | null;
    open: boolean;
    fixed: boolean;
    android: boolean;
    working: boolean;
    show: (issue: GpsIssue) => void;
    check: () => Promise<GpsIssue | null>;
    close: () => void;
    activate: () => void;
    retry: () => void;
};

/**
 * Penjaga GPS: cek status saat dibuka bila auto, lalu selama pop up terbuka cek ulang tiap 3 detik,
 * saat kembali dari pengaturan HP, dan saat tab terlihat lagi. Begitu GPS dan izin beres, pop up
 * tertutup sendiri dan muncul tanda "Lokasi GPS sudah aktif".
 */
export function useGpsGuard(auto: boolean): GpsGuard {
    const [issue, setIssue] = useState<GpsIssue | null>(null);
    const [open, setOpen] = useState(false);
    const [fixed, setFixed] = useState(false);
    const [android, setAndroid] = useState(false);
    const [working, setWorking] = useState(false);
    const issueRef = useRef<GpsIssue | null>(null);
    const androidRef = useRef(false);
    useEffect(() => {
        issueRef.current = issue;
        androidRef.current = android;
    }, [issue, android]);

    const solved = useCallback(() => {
        const had = issueRef.current !== null;
        setIssue(null);
        setOpen(false);
        if (had) {
            setFixed(true);
            window.setTimeout(() => setFixed(false), 3500);
        }
    }, []);

    const check = useCallback(async () => {
        const state = await gpsState();
        setAndroid(nativeApp(state));
        const found = issueOf(state);
        if (found) {
            setIssue(found);
        } else if (issueRef.current && issueRef.current !== "timeout") {
            // Status sudah beres. Untuk "timeout" pop up tetap sampai Coba lagi berhasil membaca lokasi.
            if (state.perm === "granted" && state.on !== false) solved();
        }
        return found;
    }, [solved]);

    const show = useCallback((next: GpsIssue) => {
        setIssue(next);
        setOpen(true);
        void gpsState().then((state) => {
            setAndroid(nativeApp(state));
            const found = issueOf(state);
            // Status HP lebih tepat dari pesan kesalahan, misalnya GPS ternyata mati, bukan sekadar lambat.
            if (found && found !== next) setIssue(found);
        });
    }, []);

    useEffect(() => {
        if (!auto) return;
        let alive = true;
        void gpsState().then((state) => {
            if (!alive) return;
            setAndroid(nativeApp(state));
            const found = issueOf(state);
            if (found) {
                setIssue(found);
                setOpen(true);
            }
        });
        return () => {
            alive = false;
        };
    }, [auto]);

    useEffect(() => {
        if (!issue || issue === "timeout") return;
        const recheck = () => {
            if (document.visibilityState === "visible") void check();
        };
        const timer = window.setInterval(recheck, open ? 3000 : 15000);
        window.addEventListener("focus", recheck);
        document.addEventListener("visibilitychange", recheck);
        return () => {
            window.clearInterval(timer);
            window.removeEventListener("focus", recheck);
            document.removeEventListener("visibilitychange", recheck);
        };
    }, [issue, open, check]);

    /** Membaca lokasi sekali. Di sini permintaan izin HP atau browser muncul. */
    const readOnce = useCallback(() => {
        setWorking(true);
        readLocation().then(
            () => {
                setWorking(false);
                solved();
            },
            (e) => {
                setWorking(false);
                const next = issueFromError(e);
                if (next) setIssue(next);
                void check();
            },
        );
    }, [check, solved]);

    const activate = useCallback(() => {
        const current = issueRef.current;
        if (androidRef.current && current === "off") {
            openGpsSettings("location");
            return;
        }
        if (androidRef.current && current === "denied") {
            openGpsSettings("app");
            return;
        }
        readOnce();
    }, [readOnce]);

    const close = useCallback(() => setOpen(false), []);

    return {
        issue,
        open,
        fixed,
        android,
        working,
        show,
        check,
        close,
        activate,
        retry: readOnce,
    };
}

function isMobileBrowser(): boolean {
    return /Android|iPhone|iPad|iPod/i.test(navigator.userAgent);
}

function copyFor(
    issue: GpsIssue,
    android: boolean,
    context: "absen" | "live",
): { title: string; text: string; steps: string[]; action: string | null } {
    const mobile = android || isMobileBrowser();
    const why =
        context === "live"
            ? "Titik lokasi kerja Anda tidak terkirim ke Owner selama lokasi belum aktif."
            : "Absen masuk, pulang, dan dinas luar butuh titik lokasi GPS.";
    if (issue === "off") {
        return {
            title: "Aktifkan lokasi GPS",
            text: `GPS di HP masih mati. ${why}`,
            steps: android
                ? [
                      "Ketuk tombol Aktifkan lokasi GPS di bawah.",
                      "Nyalakan sakelar Gunakan lokasi.",
                      "Kembali ke aplikasi CRM Junso. Pop up ini tertutup sendiri.",
                  ]
                : mobile
                  ? [
                        "Usap layar HP dari atas ke bawah.",
                        "Ketuk ikon Lokasi sampai menyala.",
                        "Kembali ke halaman ini lalu ketuk Coba lagi.",
                    ]
                  : [
                        "Buka Pengaturan komputer, pilih Privasi lalu Lokasi.",
                        "Nyalakan Layanan lokasi dan izinkan browser memakai lokasi.",
                        "Kembali ke halaman ini lalu ketuk Coba lagi.",
                    ],
            action: android ? "Aktifkan lokasi GPS" : null,
        };
    }
    if (issue === "denied") {
        return {
            title: "Izinkan lokasi untuk CRM Junso",
            text: `Izin lokasi sebelumnya ditolak. ${why}`,
            steps: android
                ? [
                      "Ketuk tombol Buka izin aplikasi di bawah.",
                      "Pilih Izin, lalu Lokasi.",
                      "Pilih Izinkan saat aplikasi digunakan, lalu kembali ke aplikasi.",
                  ]
                : [
                      "Ketuk ikon gembok atau ikon pengaturan di samping alamat situs.",
                      "Pilih Izin atau Setelan situs, lalu Lokasi.",
                      "Pilih Izinkan, lalu muat ulang halaman ini.",
                  ],
            action: android ? "Buka izin aplikasi" : null,
        };
    }
    if (issue === "prompt") {
        return {
            title: "Aktifkan lokasi GPS",
            text: `CRM Junso belum mendapat izin lokasi. ${why}`,
            steps: [
                "Ketuk tombol Aktifkan lokasi GPS di bawah.",
                android
                    ? "Pilih Saat aplikasi digunakan pada pertanyaan izin dari HP."
                    : "Pilih Izinkan pada pertanyaan izin dari browser.",
            ],
            action: "Aktifkan lokasi GPS",
        };
    }
    return {
        title: "Lokasi belum terbaca",
        text: "GPS menyala tetapi titik lokasi belum didapat. Sinyal GPS biasanya lemah di dalam ruangan.",
        steps: [
            "Pastikan Lokasi di HP menyala dan mode akurasi tinggi aktif.",
            "Pindah ke dekat pintu atau jendela.",
            "Ketuk Coba lagi.",
        ],
        action: null,
    };
}

/** Pop up peringatan lokasi GPS dengan tombol yang langsung membuka pengaturan bila bisa. */
export function GpsPrompt({
    guard,
    context = "absen",
}: {
    guard: GpsGuard;
    context?: "absen" | "live";
}) {
    const { issue, open, android, working, close, activate, retry } = guard;

    useEffect(() => {
        if (!open) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key === "Escape") close();
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [open, close]);

    return (
        <>
            {guard.fixed && (
                <div
                    role="status"
                    className="fixed inset-x-0 top-4 z-[96] mx-auto my-0 flex w-fit items-center gap-2 rounded-full bg-emerald-600 px-4 py-2 text-[13px] font-medium text-white shadow-lg"
                >
                    <CheckCircle2 className="h-4 w-4" />
                    Lokasi GPS sudah aktif
                </div>
            )}
            {open && issue && (
                <GpsDialog
                    issue={issue}
                    android={android}
                    context={context}
                    working={working}
                    onClose={close}
                    onActivate={activate}
                    onRetry={retry}
                />
            )}
        </>
    );
}

function GpsDialog({
    issue,
    android,
    context,
    working,
    onClose,
    onActivate,
    onRetry,
}: {
    issue: GpsIssue;
    android: boolean;
    context: "absen" | "live";
    working: boolean;
    onClose: () => void;
    onActivate: () => void;
    onRetry: () => void;
}) {
    const copy = copyFor(issue, android, context);
    const Icon = issue === "timeout" ? LocateFixed : MapPinOff;

    return (
        <div
            className="fixed inset-0 z-[95] my-0 flex items-end justify-center bg-slate-900/50 p-3 sm:items-center"
            onClick={onClose}
        >
            <div
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="gps-prompt-title"
                className="pb-safe max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-2xl bg-surface p-5 shadow-xl"
                onClick={(e) => e.stopPropagation()}
            >
                <div className="flex items-start gap-3">
                    <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-rose-50 text-rose-600">
                        <Icon className="h-5 w-5" />
                    </span>
                    <div className="min-w-0 flex-1">
                        <h2
                            id="gps-prompt-title"
                            className="text-[16px] font-semibold text-text-primary"
                        >
                            {copy.title}
                        </h2>
                        <p className="mt-1 text-[13px] leading-relaxed text-text-secondary">
                            {copy.text}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="rounded-md p-1 text-text-muted hover:bg-surface-muted"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <ol className="mt-4 space-y-2 rounded-xl bg-surface-muted/70 p-3.5 text-[13px] text-text-primary">
                    {copy.steps.map((s, i) => (
                        <li key={s} className="flex gap-2.5">
                            <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-navy text-[11px] font-semibold text-white">
                                {i + 1}
                            </span>
                            <span className="leading-5">{s}</span>
                        </li>
                    ))}
                </ol>

                <div className="mt-4 flex flex-col gap-2 sm:flex-row-reverse">
                    {copy.action && (
                        <button
                            type="button"
                            onClick={onActivate}
                            disabled={working}
                            className={`${btn.primary} justify-center sm:flex-1`}
                        >
                            <LocateFixed className="h-4 w-4" />
                            {working ? "Membaca lokasi..." : copy.action}
                        </button>
                    )}
                    {issue !== "prompt" && (
                        <button
                            type="button"
                            onClick={onRetry}
                            disabled={working}
                            className={`${copy.action ? btn.secondary : btn.primary} justify-center sm:flex-1`}
                        >
                            {working ? "Membaca lokasi..." : "Coba lagi"}
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={onClose}
                        className={`${btn.ghost} justify-center`}
                    >
                        Nanti
                    </button>
                </div>
            </div>
        </div>
    );
}

/** Pita peringatan di halaman Absensi selama lokasi belum aktif, untuk membuka pop up lagi. */
export function GpsBanner({ guard }: { guard: GpsGuard }) {
    if (!guard.issue || guard.open || guard.issue === "timeout") return null;
    const text =
        guard.issue === "off"
            ? "Lokasi GPS di HP masih mati."
            : guard.issue === "denied"
              ? "Izin lokasi untuk CRM Junso ditolak."
              : "Izin lokasi belum diberikan.";

    return (
        <div className="flex flex-wrap items-center gap-3 rounded-[10px] border border-rose-200 bg-rose-50 px-4 py-3">
            <MapPinOff className="h-5 w-5 shrink-0 text-rose-600" />
            <p className="min-w-0 flex-1 text-[13px] font-medium text-rose-800">
                {text} Absen butuh titik lokasi.
            </p>
            <button
                type="button"
                onClick={() => guard.show(guard.issue as GpsIssue)}
                className={`${btn.primary} w-full justify-center bg-rose-600 hover:bg-rose-700 sm:w-auto`}
            >
                <LocateFixed className="h-4 w-4" />
                Aktifkan lokasi GPS
            </button>
        </div>
    );
}
