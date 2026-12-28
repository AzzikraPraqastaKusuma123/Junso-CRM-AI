import { Search, X, type LucideIcon } from "lucide-react";
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from "react";

export type Command = {
    id: string;
    label: string;
    group: string;
    hint?: string;
    icon?: LucideIcon;
    disabled?: boolean;
    danger?: boolean;
    /** Kata lain yang ikut dicari, misalnya "potong" untuk Belah. */
    keywords?: string;
    run: () => void;
};

/** Palet perintah Ctrl+K: cari lalu jalankan perintah editor dengan keyboard. */
export function CommandPalette({
    commands,
    onClose,
}: {
    commands: Command[];
    onClose: () => void;
}) {
    const [query, setQuery] = useState("");
    const [index, setIndex] = useState(0);
    const listRef = useRef<HTMLUListElement>(null);

    const shown = useMemo(() => {
        const words = query.toLowerCase().split(/\s+/).filter(Boolean);
        return commands.filter((c) => {
            if (c.disabled) return false;
            const hay =
                `${c.label} ${c.group} ${c.keywords ?? ""}`.toLowerCase();
            return words.every((w) => hay.includes(w));
        });
    }, [commands, query]);

    const active = Math.min(index, Math.max(0, shown.length - 1));

    useEffect(() => {
        listRef.current
            ?.querySelector(`[data-index="${active}"]`)
            ?.scrollIntoView({ block: "nearest" });
    }, [active]);

    const run = (c: Command | undefined) => {
        if (!c) return;
        onClose();
        // Jalankan setelah palet tertutup supaya fokus kembali ke editor.
        requestAnimationFrame(() => c.run());
    };

    let lastGroup = "";

    return (
        <div
            className="fixed inset-0 z-50 flex items-start justify-center bg-black/60 p-6 pt-[12vh]"
            onPointerDown={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-label="Cari perintah"
                className="studio-pop flex max-h-[70vh] w-full max-w-xl flex-col overflow-hidden rounded-xl border border-line-2 bg-panel shadow-2xl"
            >
                <div className="flex items-center gap-3 border-b border-line px-4">
                    <Search className="h-4 w-4 shrink-0 text-muted" />
                    <input
                        autoFocus
                        value={query}
                        onChange={(e) => {
                            setQuery(e.target.value);
                            setIndex(0);
                        }}
                        onKeyDown={(e) => {
                            if (e.key === "ArrowDown") {
                                e.preventDefault();
                                setIndex((i) =>
                                    Math.min(shown.length - 1, i + 1),
                                );
                            } else if (e.key === "ArrowUp") {
                                e.preventDefault();
                                setIndex((i) => Math.max(0, i - 1));
                            } else if (e.key === "Enter") {
                                e.preventDefault();
                                run(shown[active]);
                            } else if (e.key === "Escape") {
                                e.preventDefault();
                                onClose();
                            }
                        }}
                        placeholder="Ketik perintah, misalnya belah, teks, ekspor"
                        aria-label="Cari perintah"
                        className="h-12 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted"
                    />
                    <kbd className="rounded border border-line-2 bg-panel-2 px-1.5 py-0.5 text-[10px] text-muted">
                        Esc
                    </kbd>
                </div>
                <ul ref={listRef} role="listbox" className="overflow-auto p-2">
                    {shown.length === 0 ? (
                        <li className="px-3 py-8 text-center text-xs text-muted">
                            Tidak ada perintah yang cocok.
                        </li>
                    ) : null}
                    {shown.map((c, i) => {
                        const head = c.group !== lastGroup ? c.group : null;
                        lastGroup = c.group;
                        const Icon = c.icon;
                        return (
                            <li key={c.id}>
                                {head ? (
                                    <p className="px-3 pt-3 pb-1 text-[10px] font-semibold tracking-wider text-muted uppercase">
                                        {head}
                                    </p>
                                ) : null}
                                <button
                                    type="button"
                                    role="option"
                                    aria-selected={i === active}
                                    data-index={i}
                                    onPointerMove={() => setIndex(i)}
                                    onClick={() => run(c)}
                                    className={`flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm ${i === active ? "bg-panel-3 text-white" : "text-white/85"} ${c.danger ? "text-red-300" : ""}`}
                                >
                                    {Icon ? (
                                        <Icon
                                            className={`h-4 w-4 shrink-0 ${i === active ? "text-brand" : "text-muted"}`}
                                        />
                                    ) : (
                                        <span className="w-4" />
                                    )}
                                    <span className="min-w-0 flex-1 truncate">
                                        {c.label}
                                    </span>
                                    {c.hint ? (
                                        <kbd className="shrink-0 rounded border border-line-2 bg-panel-2 px-1.5 py-0.5 font-sans text-[10px] text-muted">
                                            {c.hint}
                                        </kbd>
                                    ) : null}
                                </button>
                            </li>
                        );
                    })}
                </ul>
                <p className="border-t border-line px-4 py-2 text-[11px] text-muted">
                    ↑ ↓ untuk pindah, Enter untuk menjalankan
                </p>
            </div>
        </div>
    );
}

export type MenuItem =
    | {
          label: string;
          hint?: string;
          icon?: LucideIcon;
          disabled?: boolean;
          danger?: boolean;
          run: () => void;
      }
    | "pemisah";

/** Menu klik kanan di layar pratinjau dan timeline. */
export function ContextMenu({
    x,
    y,
    items,
    onClose,
}: {
    x: number;
    y: number;
    items: MenuItem[];
    onClose: () => void;
}) {
    const ref = useRef<HTMLDivElement>(null);
    const [pos, setPos] = useState({ x, y });

    // Jaga menu tetap di dalam layar.
    useLayoutEffect(() => {
        const el = ref.current;
        if (!el) return;
        const r = el.getBoundingClientRect();
        setPos({
            x: Math.max(8, Math.min(x, window.innerWidth - r.width - 8)),
            y: Math.max(8, Math.min(y, window.innerHeight - r.height - 8)),
        });
        el.querySelector<HTMLButtonElement>("button:not(:disabled)")?.focus();
    }, [x, y]);

    useEffect(() => {
        const down = (e: PointerEvent) => {
            if (!ref.current?.contains(e.target as Node)) onClose();
        };
        const key = (e: KeyboardEvent) => {
            if (e.key === "Escape") {
                e.stopPropagation();
                onClose();
            }
        };
        window.addEventListener("pointerdown", down, true);
        window.addEventListener("keydown", key, true);
        window.addEventListener("resize", onClose);
        window.addEventListener("blur", onClose);
        return () => {
            window.removeEventListener("pointerdown", down, true);
            window.removeEventListener("keydown", key, true);
            window.removeEventListener("resize", onClose);
            window.removeEventListener("blur", onClose);
        };
    }, [onClose]);

    return (
        <div
            ref={ref}
            role="menu"
            className="studio-pop fixed z-50 min-w-52 rounded-lg border border-line-2 bg-panel-2 p-1 text-xs shadow-2xl"
            style={{ left: pos.x, top: pos.y }}
            onContextMenu={(e) => e.preventDefault()}
            onKeyDown={(e) => {
                if (e.key !== "ArrowDown" && e.key !== "ArrowUp") return;
                e.preventDefault();
                const list = [
                    ...(ref.current?.querySelectorAll<HTMLButtonElement>(
                        "button:not(:disabled)",
                    ) ?? []),
                ];
                const at = list.indexOf(
                    document.activeElement as HTMLButtonElement,
                );
                const next =
                    e.key === "ArrowDown"
                        ? (at + 1) % list.length
                        : (at - 1 + list.length) % list.length;
                list[next]?.focus();
            }}
        >
            {items.map((item, i) => {
                if (item === "pemisah")
                    return <div key={i} className="my-1 h-px bg-line-2" />;
                const Icon = item.icon;
                return (
                    <button
                        key={item.label}
                        type="button"
                        role="menuitem"
                        disabled={item.disabled}
                        onClick={() => {
                            onClose();
                            item.run();
                        }}
                        className={`flex w-full items-center gap-2.5 rounded-md px-2.5 py-1.5 text-left outline-none hover:bg-panel-3 focus-visible:bg-panel-3 disabled:opacity-40 disabled:hover:bg-transparent ${item.danger ? "text-red-300" : ""}`}
                    >
                        {Icon ? (
                            <Icon className="h-3.5 w-3.5 shrink-0 text-muted" />
                        ) : (
                            <span className="w-3.5" />
                        )}
                        <span className="flex-1">{item.label}</span>
                        {item.hint ? (
                            <span className="text-[10px] text-muted">
                                {item.hint}
                            </span>
                        ) : null}
                    </button>
                );
            })}
        </div>
    );
}

export type TourStep = {
    /** Pemilih CSS bagian layar yang disorot. */
    target: string;
    title: string;
    body: string;
};

/** Tur singkat untuk pemakaian pertama. Bagian yang dibahas disorot, sisanya diredupkan. */
export function Tour({
    steps,
    onDone,
}: {
    steps: TourStep[];
    onDone: () => void;
}) {
    const [at, setAt] = useState(0);
    const [rect, setRect] = useState<DOMRect | null>(null);
    const step = steps[at];

    useLayoutEffect(() => {
        const measure = () => {
            const el = document.querySelector(step.target);
            setRect(el ? el.getBoundingClientRect() : null);
        };
        measure();
        window.addEventListener("resize", measure);
        return () => window.removeEventListener("resize", measure);
    }, [step.target]);

    useEffect(() => {
        const key = (e: KeyboardEvent) => {
            if (e.key === "Escape") onDone();
        };
        window.addEventListener("keydown", key);
        return () => window.removeEventListener("keydown", key);
    }, [onDone]);

    const last = at === steps.length - 1;
    const PAD = 6;
    const CARD = 300;
    // Kartu diletakkan di sisi yang paling lega dari bagian yang disorot.
    let card: { left: number; top: number } = {
        left: window.innerWidth / 2 - CARD / 2,
        top: window.innerHeight / 2 - 90,
    };
    if (rect) {
        const roomRight = window.innerWidth - rect.right;
        const roomBelow = window.innerHeight - rect.bottom;
        if (roomRight > CARD + 32)
            card = { left: rect.right + 16, top: rect.top + 8 };
        else if (roomBelow > 200)
            card = { left: rect.left + 8, top: rect.bottom + 16 };
        else if (rect.top > 200)
            card = { left: rect.left + 8, top: rect.top - 196 };
        else if (rect.left > CARD + 32)
            card = { left: rect.left - CARD - 16, top: rect.top + 8 };
        card.left = Math.max(
            12,
            Math.min(card.left, window.innerWidth - CARD - 12),
        );
        card.top = Math.max(12, Math.min(card.top, window.innerHeight - 200));
    }

    return (
        <div className="fixed inset-0 z-[60]" aria-live="polite">
            {rect ? (
                <div
                    className="pointer-events-none absolute rounded-xl border-2 border-brand transition-all duration-200"
                    style={{
                        left: rect.left - PAD,
                        top: rect.top - PAD,
                        width: rect.width + PAD * 2,
                        height: rect.height + PAD * 2,
                        boxShadow: "0 0 0 9999px rgba(5, 10, 20, 0.62)",
                    }}
                />
            ) : (
                <div className="absolute inset-0 bg-black/60" />
            )}
            <div
                role="dialog"
                aria-label="Tur singkat editor"
                className="studio-pop absolute rounded-xl border border-line-2 bg-panel p-4 shadow-2xl"
                style={{ ...card, width: CARD }}
            >
                <div className="flex items-start justify-between gap-3">
                    <p className="text-[11px] font-medium text-brand">
                        Langkah {at + 1} dari {steps.length}
                    </p>
                    <button
                        type="button"
                        aria-label="Lewati tur"
                        onClick={onDone}
                        className="-m-1 rounded p-1 text-muted hover:text-white"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>
                <h2 className="mt-1 text-sm font-semibold">{step.title}</h2>
                <p className="mt-1.5 text-xs leading-relaxed text-muted">
                    {step.body}
                </p>
                <div className="mt-4 flex items-center gap-2">
                    <div className="flex gap-1">
                        {steps.map((s, i) => (
                            <span
                                key={s.target}
                                className={`h-1.5 rounded-full ${i === at ? "w-4 bg-brand" : "w-1.5 bg-line-2"}`}
                            />
                        ))}
                    </div>
                    <div className="ml-auto flex gap-2">
                        {at > 0 ? (
                            <button
                                type="button"
                                onClick={() => setAt((v) => v - 1)}
                                className="rounded-md px-3 py-1.5 text-xs text-muted hover:text-white"
                            >
                                Kembali
                            </button>
                        ) : null}
                        <button
                            type="button"
                            autoFocus
                            onClick={() => (last ? onDone() : setAt(at + 1))}
                            className="rounded-md bg-brand px-3 py-1.5 text-xs font-semibold text-navy hover:bg-brand-hover"
                        >
                            {last ? "Mulai edit" : "Lanjut"}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}
