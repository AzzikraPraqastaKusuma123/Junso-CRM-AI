import {
    BatteryCharging,
    BellOff,
    BellRing,
    Check,
    RefreshCw,
    Settings,
    Volume2,
    VolumeX,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";

/**
 * Ikon suara dan kontrol notifikasi layar HP, hanya tampil di dalam aplikasi Android CRM Junso.
 * Pilihannya disimpan di HP itu sendiri lewat jembatan JunsoAndroid, yang hanya
 * menerima pesan dari halaman crm.junso.id.
 */
type Mode = "all" | "silent" | "off";

type Bridge = {
    postMessage: (message: string) => void;
    addEventListener: (
        type: "message",
        listener: (event: MessageEvent) => void,
    ) => void;
    removeEventListener: (
        type: "message",
        listener: (event: MessageEvent) => void,
    ) => void;
};

const OPTIONS: { mode: Mode; label: string; hint: string }[] = [
    {
        mode: "all",
        label: "Bunyi dan popup",
        hint: "Notifikasi muncul di layar HP dengan suara dan getar.",
    },
    {
        mode: "silent",
        label: "Senyap",
        hint: "Notifikasi tetap muncul di layar HP, tanpa suara dan getar.",
    },
    {
        mode: "off",
        label: "Matikan",
        hint: "Notifikasi tidak muncul di HP ini.",
    },
];

function bridge(): Bridge | null {
    const candidate = (window as unknown as { JunsoAndroid?: Bridge })
        .JunsoAndroid;

    return candidate && typeof candidate.postMessage === "function"
        ? candidate
        : null;
}

function ModeIcon({ mode, className }: { mode: Mode; className: string }) {
    if (mode === "off") return <BellOff className={className} />;
    if (mode === "silent") return <VolumeX className={className} />;

    return <Volume2 className={className} />;
}

export function AppNotifMute() {
    const [available, setAvailable] = useState(false);
    const [mode, setMode] = useState<Mode>("all");
    const [batteryRestricted, setBatteryRestricted] = useState(false);
    const [testNote, setTestNote] = useState<string | null>(null);
    const [open, setOpen] = useState(false);
    const boxRef = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        const android = bridge();
        if (!android || typeof android.addEventListener !== "function") return;

        const onMessage = (event: MessageEvent) => {
            const data = typeof event.data === "string" ? event.data : "";
            if (data.startsWith("notif-mode:")) {
                const next = data.slice("notif-mode:".length);
                if (next === "all" || next === "silent" || next === "off") {
                    setMode(next);
                    setAvailable(true);
                }
                return;
            }
            if (data === "battery-opt:restricted") {
                setBatteryRestricted(true);
                return;
            }
            if (data === "battery-opt:exempt") {
                setBatteryRestricted(false);
                return;
            }
            if (data === "test-notif:ok") {
                setTestNote("Notifikasi uji dikirim ke layar atas HP.");
                return;
            }
            if (data === "test-notif:perm") {
                setTestNote("Ketuk Izinkan pada dialog izin notifikasi HP.");
                return;
            }
            if (data === "test-notif:denied") {
                setTestNote("Izin notifikasi HP masih nonaktif. Buka Pengaturan Notifikasi.");
                return;
            }
            if (data === "update-check:started") {
                setTestNote("Memeriksa versi aplikasi Android terbaru...");
            }
        };
        android.addEventListener("message", onMessage);
        android.postMessage("notif-mode");

        return () => android.removeEventListener("message", onMessage);
    }, []);

    useEffect(() => {
        if (!open) return;
        const close = (e: MouseEvent) => {
            if (boxRef.current && !boxRef.current.contains(e.target as Node))
                setOpen(false);
        };
        document.addEventListener("mousedown", close);

        return () => document.removeEventListener("mousedown", close);
    }, [open]);

    // Aplikasi lama tanpa ikon suara tidak menjawab, jadi ikon tidak ditampilkan.
    if (!available) return null;

    const choose = (next: Mode) => {
        bridge()?.postMessage(`notif-mode:${next}`);
        setOpen(false);
    };
    const sendTest = () => {
        setTestNote(null);
        bridge()?.postMessage("test-notif");
    };
    const current = OPTIONS.find((o) => o.mode === mode) ?? OPTIONS[0];

    return (
        <div className="relative" ref={boxRef}>
            <button
                type="button"
                onClick={() => {
                    setTestNote(null);
                    setOpen((prev) => !prev);
                }}
                className="inline-flex h-10 w-10 items-center justify-center rounded-lg text-text-secondary transition-colors duration-150 hover:bg-surface-muted hover:text-text-primary sm:h-9 sm:w-9"
                aria-label={`Suara notifikasi HP: ${current.label}`}
                aria-expanded={open}
            >
                <ModeIcon
                    mode={mode}
                    className={`h-[18px] w-[18px] ${mode === "all" ? "" : "opacity-60"}`}
                />
            </button>
            {open && (
                <div className="top-header-safe fixed inset-x-3 z-50 max-h-[calc(100dvh-6.5rem-env(safe-area-inset-top))] overflow-y-auto rounded-xl border border-border-subtle bg-surface p-2 shadow-xl sm:absolute sm:inset-x-auto sm:top-11 sm:right-0 sm:w-72">
                    <p className="px-2.5 pt-1 pb-1 text-[12px] font-medium text-text-muted">
                        Notifikasi di layar HP ini
                    </p>
                    {OPTIONS.map((option) => (
                        <button
                            key={option.mode}
                            type="button"
                            onClick={() => choose(option.mode)}
                            className="flex w-full items-start gap-2.5 rounded-lg px-2.5 py-2 text-left transition-colors duration-150 hover:bg-surface-muted"
                        >
                            <ModeIcon
                                mode={option.mode}
                                className="mt-0.5 h-4 w-4 shrink-0 text-text-secondary"
                            />
                            <span className="min-w-0 flex-1">
                                <span className="block text-[13.5px] font-medium text-text-primary">
                                    {option.label}
                                </span>
                                <span className="block text-[12px] text-text-muted">
                                    {option.hint}
                                </span>
                            </span>
                            {option.mode === mode && (
                                <Check className="mt-0.5 h-4 w-4 shrink-0 text-navy" />
                            )}
                        </button>
                    ))}
                    <div className="mt-1.5 space-y-1 border-t border-border-subtle pt-1.5">
                        <button
                            type="button"
                            onClick={sendTest}
                            className="flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-left text-[13px] font-medium text-navy transition-colors duration-150 hover:bg-surface-muted"
                        >
                            <BellRing className="h-4 w-4 shrink-0" />
                            <span>Kirim notifikasi uji ke layar HP</span>
                        </button>
                        {batteryRestricted && (
                            <button
                                type="button"
                                onClick={() => {
                                    bridge()?.postMessage("battery-opt");
                                    setOpen(false);
                                }}
                                className="flex w-full items-start gap-2.5 rounded-lg bg-[#FFFBEB] px-2.5 py-2 text-left transition-colors duration-150 hover:bg-amber-100/70"
                            >
                                <BatteryCharging className="mt-0.5 h-4 w-4 shrink-0 text-amber-800" />
                                <span className="min-w-0 flex-1">
                                    <span className="block text-[12.5px] font-semibold text-amber-950">
                                        Jangan batasi baterai
                                    </span>
                                    <span className="block text-[11.5px] text-amber-900/90">
                                        Agar notifikasi tetap masuk saat layar HP mati.
                                    </span>
                                </span>
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={() => {
                                setTestNote(
                                    "Memeriksa versi aplikasi Android terbaru...",
                                );
                                bridge()?.postMessage("check-update");
                            }}
                            className="flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-left text-[12.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted"
                        >
                            <RefreshCw className="h-4 w-4 shrink-0 text-navy" />
                            <span>Cek pembaruan aplikasi HP</span>
                        </button>
                        <button
                            type="button"
                            onClick={() => {
                                bridge()?.postMessage("notif-settings");
                                setOpen(false);
                            }}
                            className="flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-left text-[12.5px] text-text-secondary transition-colors duration-150 hover:bg-surface-muted hover:text-text-primary"
                        >
                            <Settings className="h-4 w-4 shrink-0" />
                            <span>Pengaturan notifikasi HP</span>
                        </button>
                        {testNote && (
                            <p className="px-2.5 pt-1 text-[11.5px] text-text-muted">
                                {testNote}
                            </p>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
