import {
    Download,
    RotateCcw,
    RotateCw,
    X,
    ZoomIn,
    ZoomOut,
} from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { useModalBehavior } from "@/hooks/use-modal-behavior";

const MIN_SCALE = 1;
const MAX_SCALE = 4;
const STEP_SCALE = 0.5;

function clamp(value: number, min: number, max: number): number {
    return Math.min(max, Math.max(min, value));
}

function pointerDistance(
    a: { x: number; y: number },
    b: { x: number; y: number },
): number {
    return Math.hypot(a.x - b.x, a.y - b.y);
}

/**
 * Lightbox pratinjau foto NOT dengan zoom penuh:
 * - HP / Android: cubit 2 jari (pinch-to-zoom), ketuk 2x, geser 1 jari saat diperbesar
 * - Desktop: scroll mouse, double-click, klik-geser, tombol +/-, dan pintasan keyboard (+, -, 0)
 */
export function PhotoZoomLightbox({
    url,
    name,
    onClose,
}: {
    url: string;
    name: string;
    onClose: () => void;
}) {
    const [scale, setScale] = useState(1);
    const [offset, setOffset] = useState({ x: 0, y: 0 });
    const [rotation, setRotation] = useState(0);
    const [isDragging, setIsDragging] = useState(false);
    useModalBehavior(true, onClose);

    const stageRef = useRef<HTMLDivElement | null>(null);
    const pointersRef = useRef<Map<number, { x: number; y: number }>>(
        new Map(),
    );
    const dragStartRef = useRef<{
        x: number;
        y: number;
        originX: number;
        originY: number;
    } | null>(null);
    const pinchStartRef = useRef<{
        dist: number;
        scale: number;
    } | null>(null);
    const lastTapRef = useRef<number>(0);
    const movedRef = useRef(false);

    // Reset posisi dan zoom setiap kali foto berganti.
    useEffect(() => {
        setScale(1);
        setOffset({ x: 0, y: 0 });
        setRotation(0);
    }, [url]);

    const clampOffset = useCallback(
        (x: number, y: number, targetScale: number) => {
            if (targetScale <= 1) return { x: 0, y: 0 };
            const rect = stageRef.current?.getBoundingClientRect();
            const maxX = ((rect?.width ?? 360) * (targetScale - 1)) / 2 + 80;
            const maxY = ((rect?.height ?? 520) * (targetScale - 1)) / 2 + 80;
            return {
                x: clamp(x, -maxX, maxX),
                y: clamp(y, -maxY, maxY),
            };
        },
        [],
    );

    const applyScale = useCallback(
        (nextRaw: number) => {
            const next = Number(clamp(nextRaw, MIN_SCALE, MAX_SCALE).toFixed(2));
            setScale(next);
            setOffset((prev) => clampOffset(prev.x, prev.y, next));
        },
        [clampOffset],
    );

    const zoomIn = useCallback(
        () => applyScale(scale + STEP_SCALE),
        [applyScale, scale],
    );
    const zoomOut = useCallback(
        () => applyScale(scale - STEP_SCALE),
        [applyScale, scale],
    );
    const resetView = useCallback(() => {
        setScale(1);
        setOffset({ x: 0, y: 0 });
        setRotation(0);
    }, []);

    const toggleQuickZoom = useCallback(() => {
        if (scale > 1.05) {
            setScale(1);
            setOffset({ x: 0, y: 0 });
        } else {
            setScale(2.25);
            setOffset({ x: 0, y: 0 });
        }
    }, [scale]);

    // Pintasan keyboard desktop: + / - / 0 / r
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === "+" || e.key === "=") {
                e.preventDefault();
                applyScale(scale + STEP_SCALE);
            } else if (e.key === "-" || e.key === "_") {
                e.preventDefault();
                applyScale(scale - STEP_SCALE);
            } else if (e.key === "0") {
                e.preventDefault();
                resetView();
            } else if (e.key.toLowerCase() === "r") {
                e.preventDefault();
                setRotation((prev) => (prev + 90) % 360);
            }
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [applyScale, resetView, scale]);

    const handleWheel = (e: React.WheelEvent<HTMLDivElement>) => {
        e.preventDefault();
        const delta = e.deltaY < 0 ? 0.25 : -0.25;
        applyScale(scale + delta);
    };

    const handlePointerDown = (e: React.PointerEvent<HTMLDivElement>) => {
        if (e.button !== 0 && e.pointerType === "mouse") return;
        e.currentTarget.setPointerCapture(e.pointerId);
        pointersRef.current.set(e.pointerId, { x: e.clientX, y: e.clientY });
        movedRef.current = false;

        if (pointersRef.current.size === 2) {
            const [p1, p2] = Array.from(pointersRef.current.values());
            pinchStartRef.current = {
                dist: Math.max(1, pointerDistance(p1, p2)),
                scale,
            };
            dragStartRef.current = null;
            setIsDragging(true);
            return;
        }

        if (pointersRef.current.size === 1) {
            if (scale > 1) {
                dragStartRef.current = {
                    x: e.clientX,
                    y: e.clientY,
                    originX: offset.x,
                    originY: offset.y,
                };
                setIsDragging(true);
            } else {
                dragStartRef.current = null;
            }
        }
    };

    const handlePointerMove = (e: React.PointerEvent<HTMLDivElement>) => {
        if (!pointersRef.current.has(e.pointerId)) return;
        pointersRef.current.set(e.pointerId, { x: e.clientX, y: e.clientY });

        if (pointersRef.current.size === 2 && pinchStartRef.current) {
            const [p1, p2] = Array.from(pointersRef.current.values());
            const dist = pointerDistance(p1, p2);
            const ratio = dist / pinchStartRef.current.dist;
            movedRef.current = true;
            applyScale(pinchStartRef.current.scale * ratio);
            return;
        }

        if (pointersRef.current.size === 1 && dragStartRef.current && scale > 1) {
            const dx = e.clientX - dragStartRef.current.x;
            const dy = e.clientY - dragStartRef.current.y;
            if (Math.abs(dx) > 3 || Math.abs(dy) > 3) {
                movedRef.current = true;
            }
            setOffset(
                clampOffset(
                    dragStartRef.current.originX + dx,
                    dragStartRef.current.originY + dy,
                    scale,
                ),
            );
        }
    };

    const handlePointerUp = (e: React.PointerEvent<HTMLDivElement>) => {
        pointersRef.current.delete(e.pointerId);
        if (pointersRef.current.size < 2) {
            pinchStartRef.current = null;
        }
        if (pointersRef.current.size === 0) {
            dragStartRef.current = null;
            setIsDragging(false);

            // Deteksi ketuk 2x (double-tap) pada layar sentuh
            if (!movedRef.current && e.pointerType === "touch") {
                const now = Date.now();
                if (now - lastTapRef.current < 280) {
                    lastTapRef.current = 0;
                    toggleQuickZoom();
                } else {
                    lastTapRef.current = now;
                }
            }
        }
    };

    const pct = Math.round(scale * 100);
    const isTransformed = scale > 1.01 || rotation !== 0;

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label={`Pratinjau foto ${name}`}
            className="fixed inset-0 z-[90] flex flex-col bg-slate-950/92 text-white select-none"
        >
            {/* Bar Atas: Nama file, Unduh, dan Tutup */}
            <header className="pt-safe z-10 flex shrink-0 items-center justify-between gap-3 border-b border-white/10 bg-slate-950/80 px-3 py-2.5 backdrop-blur-sm sm:px-5">
                <span className="min-w-0 flex-1 truncate text-[13px] font-medium text-white/95">
                    {name}
                </span>
                <div className="flex shrink-0 items-center gap-1.5 sm:gap-2">
                    <a
                        href={`${url}?download=1`}
                        className="inline-flex h-10 items-center gap-1.5 rounded-lg bg-white/12 px-3 text-xs font-semibold text-white transition-colors hover:bg-white/20 sm:h-9"
                    >
                        <Download className="h-3.5 w-3.5" />
                        <span>Unduh</span>
                    </a>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup foto"
                        className="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-white/12 text-white transition-colors hover:bg-white/20 sm:h-9 sm:w-9"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>
            </header>

            {/* Area Kanvas Foto (Zoom + Pan + Pinch + Double-Click) */}
            <div
                ref={stageRef}
                onWheel={handleWheel}
                onPointerDown={handlePointerDown}
                onPointerMove={handlePointerMove}
                onPointerUp={handlePointerUp}
                onPointerCancel={handlePointerUp}
                onClick={(e) => {
                    if (
                        e.target === e.currentTarget &&
                        scale <= 1.01 &&
                        !movedRef.current
                    ) {
                        onClose();
                    }
                }}
                className={`relative flex min-h-0 flex-1 touch-none items-center justify-center overflow-hidden p-3 sm:p-6 ${
                    scale > 1
                        ? isDragging
                            ? "cursor-grabbing"
                            : "cursor-grab"
                        : "cursor-zoom-in"
                }`}
            >
                <img
                    src={url}
                    alt={name}
                    draggable={false}
                    onDoubleClick={(e) => {
                        e.stopPropagation();
                        toggleQuickZoom();
                    }}
                    style={{
                        transform: `translate3d(${offset.x}px, ${offset.y}px, 0) scale(${scale}) rotate(${rotation}deg)`,
                        transition: isDragging
                            ? "none"
                            : "transform 160ms cubic-bezier(0.2, 0.8, 0.2, 1)",
                    }}
                    className="max-h-full max-w-full rounded-lg object-contain shadow-2xl will-change-transform"
                />
            </div>

            {/* Bar Kontrol Zoom Bawah (Mudah Dijangkau Jempol HP dan Desktop) */}
            <footer className="pb-safe z-10 flex shrink-0 flex-col items-center gap-1.5 border-t border-white/10 bg-slate-950/80 px-3 py-2.5 backdrop-blur-sm">
                <div className="flex items-center gap-1 rounded-xl border border-white/12 bg-white/[0.07] p-1">
                    <button
                        type="button"
                        onClick={zoomOut}
                        disabled={scale <= MIN_SCALE}
                        aria-label="Perkecil foto"
                        title="Perkecil (-)"
                        className="inline-flex h-10 w-10 items-center justify-center rounded-lg text-white transition-colors hover:bg-white/15 disabled:opacity-35 sm:h-9 sm:w-9"
                    >
                        <ZoomOut className="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        onClick={resetView}
                        aria-label="Atur ulang ukuran foto ke 100%"
                        title="Reset ke 100% (0)"
                        className="inline-flex h-10 min-w-[60px] items-center justify-center rounded-lg px-2 text-xs font-semibold text-white tabular-nums transition-colors hover:bg-white/15 sm:h-9"
                    >
                        {pct}%
                    </button>
                    <button
                        type="button"
                        onClick={zoomIn}
                        disabled={scale >= MAX_SCALE}
                        aria-label="Perbesar foto"
                        title="Perbesar (+)"
                        className="inline-flex h-10 w-10 items-center justify-center rounded-lg text-white transition-colors hover:bg-white/15 disabled:opacity-35 sm:h-9 sm:w-9"
                    >
                        <ZoomIn className="h-4 w-4" />
                    </button>
                    <span
                        aria-hidden="true"
                        className="mx-0.5 h-5 w-px bg-white/15"
                    />
                    <button
                        type="button"
                        onClick={() => setRotation((prev) => (prev + 90) % 360)}
                        aria-label="Putar foto 90 derajat"
                        title="Putar 90° (R)"
                        className="inline-flex h-10 w-10 items-center justify-center rounded-lg text-white transition-colors hover:bg-white/15 sm:h-9 sm:w-9"
                    >
                        <RotateCw className="h-4 w-4" />
                    </button>
                    {isTransformed && (
                        <button
                            type="button"
                            onClick={resetView}
                            aria-label="Reset zoom dan putaran"
                            title="Reset"
                            className="inline-flex h-10 items-center gap-1 rounded-lg px-2.5 text-xs font-medium text-amber-200 transition-colors hover:bg-white/15 sm:h-9"
                        >
                            <RotateCcw className="h-3.5 w-3.5" />
                            <span className="hidden min-[380px]:inline">
                                Reset
                            </span>
                        </button>
                    )}
                </div>
                <p className="text-[11px] text-white/60">
                    <span className="sm:hidden">
                        Cubit 2 jari atau ketuk 2x untuk zoom · geser saat
                        diperbesar
                    </span>
                    <span className="hidden sm:inline">
                        Scroll mouse atau klik 2x untuk zoom · tarik foto untuk
                        menggeser
                    </span>
                </p>
            </footer>
        </div>
    );
}
