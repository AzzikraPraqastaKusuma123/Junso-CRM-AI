import {
    useCallback,
    useEffect,
    useRef,
    useState,
    type ButtonHTMLAttributes,
    type CSSProperties,
    type InputHTMLAttributes,
    type ReactNode,
} from "react";

/** Tombol ikon tanpa bingkai untuk toolbar. */
export function IconButton({
    label,
    active,
    className = "",
    children,
    ...rest
}: ButtonHTMLAttributes<HTMLButtonElement> & {
    label: string;
    active?: boolean;
}) {
    return (
        <button
            type="button"
            title={label}
            aria-label={label}
            aria-pressed={active}
            className={`inline-flex h-8 min-w-8 shrink-0 items-center justify-center gap-1.5 rounded-md px-2 text-xs transition-colors disabled:opacity-35 ${active ? "bg-panel-3 text-white" : "text-muted enabled:hover:bg-panel-3 enabled:hover:text-white"} ${className}`}
            {...rest}
        >
            {children}
        </button>
    );
}

export const btnSecondary =
    "inline-flex items-center justify-center gap-1.5 rounded-md border border-line-2 bg-panel-2 px-3 py-1.5 text-xs font-medium transition-colors enabled:hover:bg-panel-3 disabled:opacity-40";
export const btnPrimary =
    "inline-flex items-center justify-center gap-1.5 rounded-md bg-brand px-3.5 py-1.5 text-xs font-semibold text-navy transition-colors hover:bg-brand-hover disabled:opacity-40";

export const Divider = () => (
    <span aria-hidden className="mx-1 h-5 w-px shrink-0 bg-line-2" />
);

/** Penggeser nilai dengan bagian terisi berwarna. */
export function Range(props: InputHTMLAttributes<HTMLInputElement>) {
    const min = Number(props.min ?? 0);
    const max = Number(props.max ?? 100);
    const p = max > min ? ((Number(props.value) - min) / (max - min)) * 100 : 0;
    return (
        <input
            type="range"
            {...props}
            style={
                {
                    ...props.style,
                    "--isi": `${Math.min(100, Math.max(0, p))}%`,
                } as CSSProperties
            }
        />
    );
}

type Layout = {
    left: number;
    right: number;
    bottom: number;
    leftOpen: boolean;
    rightOpen: boolean;
    bottomOpen: boolean;
};

const LAYOUT_KEY = "junso-editor-tata-letak";
export const DEFAULT_LAYOUT: Layout = {
    left: 288,
    right: 296,
    bottom: 264,
    leftOpen: true,
    rightOpen: true,
    bottomOpen: true,
};

/** Ukuran dan status buka tutup panel, diingat di browser ini. */
export function useLayout() {
    const [layout, setLayout] = useState<Layout>(() => {
        try {
            const saved = JSON.parse(localStorage.getItem(LAYOUT_KEY) ?? "{}");
            const next = { ...DEFAULT_LAYOUT };
            for (const k of Object.keys(next) as (keyof Layout)[])
                if (typeof saved[k] === typeof next[k])
                    (next as Record<string, unknown>)[k] = saved[k];
            return next;
        } catch {
            return DEFAULT_LAYOUT;
        }
    });
    useEffect(() => {
        try {
            localStorage.setItem(LAYOUT_KEY, JSON.stringify(layout));
        } catch {
            // Tata letak hanya kenyamanan, boleh tidak tersimpan.
        }
    }, [layout]);
    const patch = useCallback(
        (p: Partial<Layout>) => setLayout((l) => ({ ...l, ...p })),
        [],
    );
    return [layout, patch] as const;
}

/** Garis pembatas panel yang bisa ditarik. Klik dua kali mengembalikan ukuran awal. */
export function ResizeHandle({
    side,
    value,
    min,
    max,
    initial,
    label,
    onChange,
}: {
    side: "left" | "right" | "bottom";
    value: number;
    min: number;
    max: number;
    initial: number;
    label: string;
    onChange: (v: number) => void;
}) {
    const vertical = side !== "bottom";
    const sign = side === "left" ? 1 : -1;
    const clamp = (v: number) => Math.round(Math.max(min, Math.min(max, v)));
    return (
        <div
            role="separator"
            tabIndex={0}
            aria-label={label}
            aria-orientation={vertical ? "vertical" : "horizontal"}
            aria-valuenow={value}
            aria-valuemin={min}
            aria-valuemax={max}
            title={`${label}. Klik dua kali untuk ukuran awal`}
            onDoubleClick={() => onChange(initial)}
            onKeyDown={(e) => {
                const less = vertical ? "ArrowLeft" : "ArrowDown";
                const more = vertical ? "ArrowRight" : "ArrowUp";
                if (e.key !== less && e.key !== more) return;
                e.preventDefault();
                e.stopPropagation();
                const step = (e.key === more ? 16 : -16) * (vertical ? sign : 1);
                onChange(clamp(value + step));
            }}
            onPointerDown={(e) => {
                e.preventDefault();
                const el = e.currentTarget;
                el.setPointerCapture(e.pointerId);
                const from = vertical ? e.clientX : e.clientY;
                const move = (ev: PointerEvent) =>
                    onChange(
                        clamp(
                            value +
                                ((vertical ? ev.clientX : ev.clientY) - from) *
                                    sign,
                        ),
                    );
                const up = () => {
                    el.removeEventListener("pointermove", move);
                    el.removeEventListener("pointerup", up);
                    el.removeEventListener("pointercancel", up);
                };
                el.addEventListener("pointermove", move);
                el.addEventListener("pointerup", up);
                el.addEventListener("pointercancel", up);
            }}
            className={`relative z-30 shrink-0 touch-none bg-line transition-colors hover:bg-brand active:bg-brand ${vertical ? "w-px cursor-col-resize before:absolute before:inset-y-0 before:-left-1 before:w-2.5" : "h-px cursor-row-resize before:absolute before:inset-x-0 before:-top-1 before:h-2.5"}`}
        />
    );
}

/** Jendela di tengah layar. Fokus masuk ke jendela dan Escape menutupnya bila boleh ditutup. */
export function Dialog({
    label,
    onClose,
    className = "max-w-md",
    children,
}: {
    label: string;
    onClose?: () => void;
    className?: string;
    children: ReactNode;
}) {
    const ref = useRef<HTMLDivElement>(null);
    const close = useRef(onClose);
    close.current = onClose;
    useEffect(() => {
        const before = document.activeElement as HTMLElement | null;
        ref.current?.focus();
        const key = (e: KeyboardEvent) => {
            if (e.key === "Escape") close.current?.();
        };
        window.addEventListener("keydown", key);
        return () => {
            window.removeEventListener("keydown", key);
            before?.focus?.();
        };
    }, []);
    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/70 p-6"
            onPointerDown={(e) => {
                if (e.target === e.currentTarget) onClose?.();
            }}
        >
            <div
                ref={ref}
                role="dialog"
                aria-modal="true"
                aria-label={label}
                tabIndex={-1}
                className={`max-h-full w-full overflow-auto rounded-xl border border-line-2 bg-panel p-6 shadow-2xl outline-none ${className}`}
            >
                {children}
            </div>
        </div>
    );
}
