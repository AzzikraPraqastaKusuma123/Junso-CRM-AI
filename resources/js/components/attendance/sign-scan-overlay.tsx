import { CheckCircle2, LoaderCircle, ScanText } from "lucide-react";
import { useEffect, useRef, useState, type RefObject } from "react";
import type { Worker } from "tesseract.js";
import {
    SCAN_VARIANTS,
    analyzeRead,
    linesFromBlocks,
    prepare,
    signProfile,
    toGray,
    verdict,
    type ReadResult,
    type ScanBox,
    type ScanVerdict,
} from "@/lib/sign-scan";

type Rect = { left: number; top: number; width: number; height: number };

/** Lebar gambar yang dibaca. Di HP lambat diturunkan supaya kamera tetap lancar. */
const READ_WIDTH = 640;
/**
 * Saat selfie, tulisan ada di belakang kepala: atas, tengah, atau bawah layar. Tiga pita dibaca
 * bergantian, lalu pembaca menetap di pita tempat tulisan ditemukan.
 */
const SELFIE_BANDS: Array<[number, number]> = [
    [0.04, 0.46],
    [0.27, 0.69],
    [0.5, 0.92],
];
const SLOW_WIDTH = 480;
/** Hijau tetap tampil sebentar walau satu bacaan meleset, supaya tidak berkedip. */
const HOLD_MS = 3500;

function ocrBase(): string {
    return new URL(/* @vite-ignore */ "../ocr/", import.meta.url).href.replace(
        /\/$/,
        "",
    );
}

/**
 * Kotak pembaca tulisan kantor di atas kamera live. Semua dibaca di HP, foto tidak dikirim ke mana pun.
 * Kotak mengikuti letak tulisan; hijau bila tulisan dan tata letaknya sama dengan foto contoh pintu kantor.
 */
export function SignScanOverlay({
    video,
    text,
    mirrored,
    onVerdict,
}: {
    video: RefObject<HTMLVideoElement | null>;
    text: string;
    mirrored: boolean;
    onVerdict?: (state: ScanVerdict["state"]) => void;
}) {
    const profile = useRef(signProfile(text));
    const [phase, setPhase] = useState<"loading" | "ready" | "off">("loading");
    const [progress, setProgress] = useState(0);
    const [result, setResult] = useState<ScanVerdict | null>(null);
    const [box, setBox] = useState<Rect | null>(null);
    const [frame, setFrame] = useState<Rect | null>(null);
    const [slowHint, setSlowHint] = useState(false);
    const matchedAt = useRef(0);
    const mirroredRef = useRef(mirrored);
    mirroredRef.current = mirrored;
    const onVerdictRef = useRef(onVerdict);
    onVerdictRef.current = onVerdict;

    useEffect(() => {
        const sign = profile.current;
        if (!sign) {
            setPhase("off");
            return;
        }
        let stopped = false;
        let worker: Worker | null = null;
        const canvas = document.createElement("canvas");
        const ctx = canvas.getContext("2d", { willReadFrequently: true });
        const history: ReadResult[] = [];
        let searchingSince = Date.now();
        // Letak baris bawah terhadap baris utama dari bacaan terakhir, supaya kotak tidak melompat.
        let lastSub: { box: ScanBox; age: number } | null = null;

        (async () => {
            try {
                const { createWorker, PSM } = await import("tesseract.js");
                const base = ocrBase();
                const w = await createWorker("eng", 1, {
                    workerPath: `${base}/worker.min.js`,
                    corePath: base,
                    langPath: base,
                    workerBlobURL: false,
                    logger: (m: { status: string; progress: number }) => {
                        if (
                            m.status.includes("traineddata") ||
                            m.status.includes("core")
                        ) {
                            setProgress(Math.round(m.progress * 100));
                        }
                    },
                });
                await w.setParameters({
                    tessedit_pageseg_mode: PSM.SINGLE_BLOCK,
                });
                if (stopped) {
                    await w.terminate();
                    return;
                }
                worker = w;
                setPhase("ready");
                let width = READ_WIDTH;
                let bandIndex = 0;
                let bandLocked = false;
                let bandMiss = 0;
                let n = 0;
                let slowReads = 0;

                while (!stopped) {
                    const v = video.current;
                    const frameEl =
                        v?.parentElement?.querySelector<HTMLElement>(
                            "[data-scan-frame]",
                        );
                    if (!v || !ctx || v.videoWidth === 0 || document.hidden) {
                        await new Promise((r) => setTimeout(r, 400));
                        continue;
                    }
                    // Bingkai bidik di layar, diubah ke koordinat video yang tampil object-cover.
                    const cw = v.clientWidth;
                    const ch = v.clientHeight;
                    const scale = Math.max(
                        cw / v.videoWidth,
                        ch / v.videoHeight,
                    );
                    const ox = (cw - v.videoWidth * scale) / 2;
                    const oy = (ch - v.videoHeight * scale) / 2;
                    const vr = v.getBoundingClientRect();
                    const fr = frameEl?.getBoundingClientRect();
                    const f: Rect = fr
                        ? {
                              left: fr.left - vr.left,
                              top: fr.top - vr.top,
                              width: fr.width,
                              height: fr.height,
                          }
                        : {
                              left: cw * 0.05,
                              top: ch * 0.28,
                              width: cw * 0.9,
                              height: ch * 0.44,
                          };
                    setFrame(f);
                    // Pita baca selebar layar supaya huruf di tepi tidak terpotong: setinggi bingkai
                    // untuk kamera belakang, atau salah satu pita selfie untuk kamera depan.
                    const selfie = mirroredRef.current;
                    const bandTop = selfie
                        ? ch * SELFIE_BANDS[bandIndex][0]
                        : f.top;
                    const bandHeight = selfie
                        ? ch *
                          (SELFIE_BANDS[bandIndex][1] -
                              SELFIE_BANDS[bandIndex][0])
                        : f.height;
                    const dispX0 = 0;
                    const dispX1 = cw;
                    let sx = (dispX0 - ox) / scale;
                    const sw = (dispX1 - dispX0) / scale;
                    const sy = (bandTop - oy) / scale;
                    const sh = bandHeight / scale;
                    if (mirroredRef.current) sx = v.videoWidth - (sx + sw);
                    const k = width / sw;
                    canvas.width = width;
                    canvas.height = Math.round(sh * k);
                    ctx.drawImage(
                        v,
                        sx,
                        sy,
                        sw,
                        sh,
                        0,
                        0,
                        canvas.width,
                        canvas.height,
                    );
                    const rgba = ctx.getImageData(
                        0,
                        0,
                        canvas.width,
                        canvas.height,
                    );
                    const gray = prepare(
                        toGray(rgba.data, canvas.width, canvas.height),
                        SCAN_VARIANTS[n % SCAN_VARIANTS.length],
                    );
                    for (let i = 0; i < gray.data.length; i++) {
                        const o = i * 4;
                        rgba.data[o] =
                            rgba.data[o + 1] =
                            rgba.data[o + 2] =
                                gray.data[i];
                    }
                    ctx.putImageData(rgba, 0, 0);
                    n++;

                    const t0 = performance.now();
                    const out = await w.recognize(canvas, {}, { blocks: true });
                    const took = performance.now() - t0;
                    if (stopped) break;

                    // HP lambat: kecilkan gambar; bila tetap sangat lambat, berhenti dan foto biasa saja.
                    if (took > 2500) {
                        slowReads++;
                        if (width > SLOW_WIDTH) width = SLOW_WIDTH;
                        if (slowReads >= 4) {
                            setPhase("off");
                            break;
                        }
                    }

                    const read = analyzeRead(
                        linesFromBlocks(out.data.blocks),
                        sign,
                    );
                    history.push(read);
                    if (history.length > 8) history.shift();
                    if (selfie) {
                        if (read.found.filter(Boolean).length >= 2) {
                            bandLocked = true;
                            bandMiss = 0;
                        } else if (bandLocked && ++bandMiss >= 2) {
                            bandLocked = false;
                        }
                        if (!bandLocked) {
                            bandIndex = (bandIndex + 1) % SELFIE_BANDS.length;
                        }
                    }
                    let v2 = verdict(history, sign);
                    if (v2.state === "match") {
                        matchedAt.current = Date.now();
                    } else if (Date.now() - matchedAt.current < HOLD_MS) {
                        v2 = { ...v2, state: "match", layoutOk: true };
                    }
                    setResult(v2);
                    onVerdictRef.current?.(v2.state);
                    if (v2.state === "searching") {
                        if (Date.now() - searchingSince > 8000)
                            setSlowHint(true);
                    } else {
                        searchingSince = Date.now();
                        setSlowHint(false);
                    }

                    // Kotak mengikuti tulisan: gabungan baris utama dan baris bawah, dipetakan ke layar.
                    let sub = read.sub;
                    if (read.top && sub) {
                        lastSub = {
                            box: {
                                x0: sub.x0 - read.top.x0,
                                y0: sub.y0 - read.top.y0,
                                x1: sub.x1 - read.top.x0,
                                y1: sub.y1 - read.top.y0,
                            },
                            age: 0,
                        };
                    } else if (
                        read.top &&
                        read.all &&
                        lastSub &&
                        lastSub.age < 3
                    ) {
                        lastSub.age++;
                        sub = {
                            x0: read.top.x0 + lastSub.box.x0,
                            y0: read.top.y0 + lastSub.box.y0,
                            x1: read.top.x0 + lastSub.box.x1,
                            y1: read.top.y0 + lastSub.box.y1,
                        };
                    }
                    const src: ScanBox | null = read.top
                        ? sub
                            ? {
                                  x0: Math.min(read.top.x0, sub.x0),
                                  y0: read.top.y0,
                                  x1: Math.max(read.top.x1, sub.x1),
                                  y1: sub.y1,
                              }
                            : read.top
                        : null;
                    if (src && read.found.filter(Boolean).length >= 2) {
                        const toDispX = (x: number) => {
                            const vx = sx + x / k;
                            const d = ox + vx * scale;
                            return mirroredRef.current ? cw - d : d;
                        };
                        const a = toDispX(src.x0);
                        const b = toDispX(src.x1);
                        const top = oy + (sy + src.y0 / k) * scale;
                        const bottom = oy + (sy + src.y1 / k) * scale;
                        const pad = 8;
                        setBox({
                            left: Math.min(a, b) - pad,
                            top: top - pad,
                            width: Math.abs(b - a) + pad * 2,
                            height: bottom - top + pad * 2,
                        });
                    } else if (v2.state === "searching") {
                        setBox(null);
                    }
                    await new Promise((r) => setTimeout(r, 120));
                }
            } catch {
                if (!stopped) setPhase("off");
            }
        })();

        return () => {
            stopped = true;
            void worker?.terminate();
        };
    }, [video]);

    if (phase === "off" || !profile.current) {
        return null;
    }

    const state = result?.state ?? "searching";
    const tone =
        state === "match"
            ? "border-emerald-400 shadow-[0_0_0_9999px_rgba(16,185,129,0.08)]"
            : state === "text" || state === "partial"
              ? "border-amber-300"
              : "border-white/70";
    const label =
        phase === "loading"
            ? `Menyiapkan pembaca tulisan${progress ? ` ${progress}%` : "..."}`
            : state === "match"
              ? "Cocok dengan foto contoh pintu kantor"
              : state === "text"
                ? profile.current.subline
                    ? `Tulisan terbaca. Arahkan juga baris ${profile.current.subline.map((w) => w[0] + w.slice(1).toLowerCase()).join(" ")} di bawahnya`
                    : "Tulisan terbaca, tahan sebentar"
                : state === "partial"
                  ? "Tulisan mulai terbaca, tahan HP tetap diam"
                  : slowHint
                    ? "Dekatkan HP dan geser sedikit supaya tidak terkena pantulan kaca"
                    : mirrored
                      ? `Wajah terlihat jelas, tulisan ${profile.current.label} terlihat di belakang Anda`
                      : `Arahkan kotak ke tulisan ${profile.current.label}`;

    return (
        <div
            className="pointer-events-none absolute inset-0 z-[1]"
            aria-live="polite"
        >
            {box && (
                <div
                    className={`absolute rounded-lg border-[3px] transition-all duration-300 ease-out ${tone}`}
                    style={{
                        left: box.left,
                        top: box.top,
                        width: box.width,
                        height: box.height,
                    }}
                >
                    {state === "match" && (
                        <span className="absolute -top-3 -right-3 flex h-6 w-6 items-center justify-center rounded-full bg-emerald-500 text-white shadow">
                            <CheckCircle2 className="h-4 w-4" />
                        </span>
                    )}
                </div>
            )}
            <div
                className="absolute inset-x-0 flex flex-col items-center gap-1.5 px-3"
                style={{ top: frame ? frame.top + frame.height + 8 : "74%" }}
            >
                <p
                    className={`flex max-w-[94%] items-center gap-1.5 rounded-full px-3 py-1 text-center text-[11.5px] leading-snug font-semibold shadow ${state === "match" ? "bg-emerald-500 text-white" : "bg-black/65 text-white"}`}
                >
                    {phase === "loading" ? (
                        <LoaderCircle className="h-3.5 w-3.5 shrink-0 animate-spin" />
                    ) : state === "match" ? (
                        <CheckCircle2 className="h-3.5 w-3.5 shrink-0" />
                    ) : (
                        <ScanText className="h-3.5 w-3.5 shrink-0" />
                    )}
                    {label}
                </p>
                {phase === "ready" && (
                    <div className="flex flex-wrap justify-center gap-1">
                        {profile.current.words.map((w, i) => (
                            <span
                                key={`${w}-${i}`}
                                className={`rounded px-1.5 py-0.5 text-[10px] font-bold tracking-wide ${result?.found[i] ? "bg-emerald-500 text-white" : "bg-black/55 text-white/70"}`}
                            >
                                {w}
                            </span>
                        ))}
                        {profile.current.layout && (
                            <span
                                className={`rounded px-1.5 py-0.5 text-[10px] font-bold tracking-wide ${state === "match" ? "bg-emerald-500 text-white" : "bg-black/55 text-white/70"}`}
                            >
                                TATA LETAK
                            </span>
                        )}
                    </div>
                )}
            </div>
        </div>
    );
}
