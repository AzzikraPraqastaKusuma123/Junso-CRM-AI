import { Link } from "@inertiajs/react";
import {
    Boxes,
    ClipboardList,
    Loader2,
    MessageSquare,
    RefreshCw,
    ShoppingBag,
    Users,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";

export type SearchItem = { title: string; subtitle: string; href: string };
export type SearchGroup = {
    key: string;
    label: string;
    more: string | null;
    items: SearchItem[];
};

const icons: Record<string, typeof Boxes> = {
    tasks: ClipboardList,
    messages: MessageSquare,
    orders: ShoppingBag,
    customers: Users,
    products: Boxes,
    sync: RefreshCw,
};

/** Ambil hasil pencarian gabungan dengan jeda 250 ms setelah berhenti mengetik. */
export function useGlobalSearch(term: string) {
    const [groups, setGroups] = useState<SearchGroup[]>([]);
    const [loading, setLoading] = useState(false);
    const [searched, setSearched] = useState("");
    const controller = useRef<AbortController | null>(null);

    useEffect(() => {
        const q = term.trim();
        if (q.length < 2) {
            controller.current?.abort();
            setGroups([]);
            setSearched("");
            setLoading(false);
            return;
        }

        setLoading(true);
        const timer = window.setTimeout(() => {
            controller.current?.abort();
            const ac = new AbortController();
            controller.current = ac;
            fetch(`/search?q=${encodeURIComponent(q)}`, {
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
                signal: ac.signal,
            })
                .then((r) => (r.ok ? r.json() : { groups: [] }))
                .then((data: { groups?: SearchGroup[] }) => {
                    setGroups(data.groups ?? []);
                    setSearched(q);
                    setLoading(false);
                })
                .catch((e: unknown) => {
                    if ((e as Error).name !== "AbortError") {
                        setGroups([]);
                        setLoading(false);
                    }
                });
        }, 250);

        return () => window.clearTimeout(timer);
    }, [term]);

    return { groups, loading, searched };
}

/** Kotak hasil di bawah kolom cari. */
export function SearchResults({
    term,
    groups,
    loading,
    searched,
    onPick,
    className = "",
}: {
    term: string;
    groups: SearchGroup[];
    loading: boolean;
    searched: string;
    onPick: () => void;
    className?: string;
}) {
    if (term.trim().length < 2) {
        return null;
    }

    const empty = !loading && searched !== "" && groups.length === 0;

    return (
        <div
            className={`absolute top-full right-0 left-0 z-50 mt-1.5 max-h-[70vh] overflow-y-auto rounded-xl border border-border-subtle bg-surface p-1.5 shadow-lg ${className}`}
            // Cegah input kehilangan fokus sebelum link sempat diklik.
            onMouseDown={(e) => e.preventDefault()}
        >
            {loading && groups.length === 0 && (
                <p className="flex items-center gap-2 px-3 py-3 text-xs text-text-muted">
                    <Loader2 className="h-3.5 w-3.5 animate-spin" />
                    Mencari…
                </p>
            )}
            {empty && (
                <p className="px-3 py-3 text-xs text-text-muted">
                    Tidak ada hasil untuk “{searched}”. Tekan Enter untuk
                    mencari di halaman pesanan.
                </p>
            )}
            {groups.map((g) => {
                const Icon = icons[g.key] ?? ClipboardList;
                return (
                    <div key={g.key} className="py-1">
                        <div className="flex items-center justify-between px-2.5 pb-1 text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                            <span className="inline-flex items-center gap-1.5">
                                <Icon className="h-3.5 w-3.5" />
                                {g.label}
                            </span>
                            {g.more && (
                                <Link
                                    href={g.more}
                                    onClick={onPick}
                                    className="normal-case tracking-normal text-navy hover:underline"
                                >
                                    Lihat semua
                                </Link>
                            )}
                        </div>
                        {g.items.map((it, i) => (
                            <Link
                                key={`${g.key}-${i}`}
                                href={it.href}
                                onClick={onPick}
                                className="block rounded-lg px-2.5 py-1.5 hover:bg-surface-muted"
                            >
                                <p className="truncate text-[13px] font-medium text-text-primary">
                                    {it.title}
                                </p>
                                <p className="truncate text-[11px] text-text-muted">
                                    {it.subtitle}
                                </p>
                            </Link>
                        ))}
                    </div>
                );
            })}
        </div>
    );
}
