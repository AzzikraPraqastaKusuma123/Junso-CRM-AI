import { Mic, MicOff } from "lucide-react";
import { useEffect, useRef, useState } from "react";

/**
 * Tombol bicara untuk mengetik dengan suara, memakai pengenal suara bawaan
 * browser (Chrome dan Safari di HP). Tombol disembunyikan bila browser tidak mendukung.
 */
type Recognition = {
    lang: string;
    interimResults: boolean;
    continuous: boolean;
    onresult: ((e: { results: ArrayLike<ArrayLike<{ transcript: string }>> }) => void) | null;
    onerror: ((e: { error: string }) => void) | null;
    onend: (() => void) | null;
    start: () => void;
    stop: () => void;
};

type RecognitionCtor = new () => Recognition;

function recognitionCtor(): RecognitionCtor | null {
    if (typeof window === "undefined") return null;
    const w = window as unknown as {
        SpeechRecognition?: RecognitionCtor;
        webkitSpeechRecognition?: RecognitionCtor;
    };
    return w.SpeechRecognition ?? w.webkitSpeechRecognition ?? null;
}

export function VoiceInputButton({
    onText,
    disabled,
}: {
    /** Dipanggil dengan teks hasil ucapan; final menandai ucapan selesai. */
    onText: (text: string, final: boolean) => void;
    disabled?: boolean;
}) {
    const [supported] = useState(() => recognitionCtor() !== null);
    const [listening, setListening] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const recRef = useRef<Recognition | null>(null);

    useEffect(() => () => recRef.current?.stop(), []);

    if (!supported) return null;

    const toggle = () => {
        if (listening) {
            recRef.current?.stop();
            return;
        }
        const Ctor = recognitionCtor();
        if (!Ctor) return;
        const rec = new Ctor();
        rec.lang = "id-ID";
        rec.interimResults = true;
        rec.continuous = false;
        rec.onresult = (e) => {
            let text = "";
            let final = false;
            for (let i = 0; i < e.results.length; i++) {
                const r = e.results[i] as ArrayLike<{ transcript: string }> & {
                    isFinal?: boolean;
                };
                text += r[0]?.transcript ?? "";
                final = Boolean(r.isFinal);
            }
            onText(text.trim(), final);
        };
        rec.onerror = (e) => {
            setError(
                e.error === "not-allowed"
                    ? "Izin mikrofon ditolak. Aktifkan di pengaturan browser."
                    : "Suara tidak terdengar jelas. Coba lagi.",
            );
        };
        rec.onend = () => setListening(false);
        recRef.current = rec;
        setError(null);
        setListening(true);
        rec.start();
    };

    return (
        <button
            type="button"
            onClick={toggle}
            disabled={disabled}
            title={error ?? (listening ? "Berhenti merekam" : "Bicara untuk mengetik")}
            aria-label={listening ? "Berhenti merekam suara" : "Bicara untuk mengetik"}
            aria-pressed={listening}
            data-tour="assistant-voice"
            className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl transition-colors disabled:opacity-35 ${
                listening
                    ? "animate-pulse bg-rose-50 text-rose-600"
                    : error
                      ? "text-rose-500 hover:bg-surface"
                      : "text-text-muted hover:bg-surface hover:text-navy"
            }`}
        >
            {error && !listening ? (
                <MicOff className="h-4 w-4" />
            ) : (
                <Mic className="h-4 w-4" />
            )}
        </button>
    );
}
