import { Check, Film, ImageIcon, Loader2, RefreshCw, Search, UploadCloud, X } from "lucide-react";
import { useCallback, useEffect, useMemo, useState } from "react";
import { readXsrf } from "@/components/agents/agent-shell";
import { Segmented, btn } from "@/components/ui";

/** Media Library Upload Konten: foto dan video yang pernah diunggah tim, bisa dipakai ulang tanpa unggah lagi. */

export type LibraryItem = {
    ref: string;
    type: "image" | "video";
    name: string;
    url: string;
    size: number;
    duration: number | null;
    width: number | null;
    height: number | null;
    uploader: string;
    used_in: string;
    at: string | null;
};

/** Hasil salinan ke folder unggahan sementara, siap dipakai di Buat konten. */
export type LibraryPicked = {
    path: string;
    type: "image" | "video";
    name: string;
    size: number;
    duration: number | null;
    width: number | null;
    height: number | null;
};

type Filter = "semua" | "image" | "video";

const sizeLabel = (b: number) => (b >= 1024 * 1024 ? `${(b / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);
const durLabel = (s: number) => `${Math.floor(s / 60)}:${String(Math.round(s % 60)).padStart(2, "0")}`;
const dateLabel = (iso: string | null) => {
    if (!iso) return "";
    const d = new Date(iso);
    return d.toLocaleDateString("id-ID", { day: "numeric", month: "short", year: "numeric", timeZone: "Asia/Jakarta" });
};

/** Salin media terpilih ke folder unggahan sementara. Yang gagal dilaporkan, yang berhasil tetap dipakai. */
export async function copyLibraryItems(refs: string[]): Promise<{ picked: LibraryPicked[]; errors: string[] }> {
    const picked: LibraryPicked[] = [];
    const errors: string[] = [];
    for (const ref of refs) {
        try {
            const res = await fetch("/agen/upload/library/use", {
                method: "POST",
                credentials: "same-origin",
                headers: { Accept: "application/json", "Content-Type": "application/json", "X-Requested-With": "XMLHttpRequest", "X-XSRF-TOKEN": readXsrf() },
                body: JSON.stringify({ ref }),
            });
            const d = (await res.json().catch(() => ({}))) as LibraryPicked & { message?: string };
            if (!res.ok || !d.path) errors.push(d.message ?? "Media tidak bisa dipakai. Coba lagi.");
            else picked.push(d);
        } catch {
            errors.push("Koneksi terputus saat menyiapkan media. Coba lagi.");
        }
    }
    return { picked, errors };
}

function useLibrary() {
    const [items, setItems] = useState<LibraryItem[]>([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState("");
    const load = useCallback(async () => {
        setLoading(true);
        setError("");
        try {
            const res = await fetch("/agen/upload/library", { credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } });
            const d = (await res.json().catch(() => ({}))) as { items?: LibraryItem[]; message?: string };
            if (!res.ok) setError(d.message ?? "Media Library belum bisa dimuat.");
            else setItems(d.items ?? []);
        } catch {
            setError("Media Library belum bisa dimuat. Periksa koneksi lalu coba lagi.");
        } finally {
            setLoading(false);
        }
    }, []);
    useEffect(() => {
        void load();
    }, [load]);
    return { items, loading, error, load };
}

function LibraryGrid({
    items,
    selected,
    onToggle,
    allow,
}: {
    items: LibraryItem[];
    selected: string[];
    onToggle?: (item: LibraryItem) => void;
    allow?: (item: LibraryItem) => boolean;
}) {
    return (
        <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 2xl:grid-cols-5">
            {items.map((it) => {
                const on = selected.includes(it.ref);
                const ok = !allow || allow(it);
                return (
                    <li key={it.ref}>
                        <button
                            type="button"
                            disabled={!onToggle || !ok}
                            aria-pressed={onToggle ? on : undefined}
                            onClick={() => onToggle?.(it)}
                            title={ok ? it.name : "Tidak cocok dengan jenis konten yang dipilih"}
                            className={`group block w-full overflow-hidden rounded-xl border bg-surface text-left shadow-xs transition ${
                                on ? "border-navy ring-2 ring-navy/40" : "border-border-subtle hover:border-navy/30"
                            } ${!ok ? "opacity-45" : ""} ${onToggle ? "" : "cursor-default"}`}
                        >
                            <span className="relative block aspect-square bg-slate-900">
                                {it.type === "video" ? (
                                    <video src={`${it.url}#t=0.5`} preload="metadata" muted playsInline className="h-full w-full object-cover" />
                                ) : (
                                    <img src={it.url} alt="" loading="lazy" className="h-full w-full object-cover" />
                                )}
                                <span className="absolute top-2 left-2 inline-flex items-center gap-1 rounded-md bg-black/60 px-1.5 py-0.5 text-[11px] font-medium text-white">
                                    {it.type === "video" ? <Film className="h-3 w-3" /> : <ImageIcon className="h-3 w-3" />}
                                    {it.type === "video" ? (it.duration ? durLabel(it.duration) : "Video") : "Foto"}
                                </span>
                                {on && (
                                    <span className="absolute top-2 right-2 flex h-6 w-6 items-center justify-center rounded-full bg-navy text-white">
                                        <Check className="h-3.5 w-3.5" />
                                    </span>
                                )}
                            </span>
                            <span className="block space-y-0.5 px-2.5 py-2">
                                <span className="block truncate text-[12.5px] font-medium text-text-primary">{it.used_in || it.name}</span>
                                <span className="block truncate text-[11.5px] text-text-muted">
                                    {[it.width && it.height ? `${it.width}×${it.height}` : null, sizeLabel(it.size)].filter(Boolean).join(" · ")}
                                </span>
                                <span className="block truncate text-[11.5px] text-text-muted">
                                    {[it.uploader, dateLabel(it.at)].filter(Boolean).join(" · ")}
                                </span>
                            </span>
                        </button>
                    </li>
                );
            })}
        </ul>
    );
}

function Toolbar({ filter, setFilter, query, setQuery, loading, onReload }: { filter: Filter; setFilter: (f: Filter) => void; query: string; setQuery: (q: string) => void; loading: boolean; onReload: () => void }) {
    return (
        <div className="flex flex-wrap items-center gap-2">
            <Segmented
                label="Jenis media"
                value={filter}
                onChange={setFilter}
                options={[
                    { key: "semua", label: "Semua" },
                    { key: "image", label: "Foto" },
                    { key: "video", label: "Video" },
                ]}
            />
            <label className="relative min-w-0 flex-1 sm:max-w-xs">
                <Search className="pointer-events-none absolute top-1/2 left-2.5 h-4 w-4 -translate-y-1/2 text-text-muted" />
                <input
                    type="search"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder="Cari judul, nama file, pengunggah"
                    aria-label="Cari media"
                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface pr-2.5 pl-8 text-[13px]"
                />
            </label>
            <button type="button" className={`${btn.ghost} px-2`} onClick={onReload} aria-label="Muat ulang" disabled={loading}>
                {loading ? <Loader2 className="animate-spin" /> : <RefreshCw />}
            </button>
        </div>
    );
}

function useFiltered(items: LibraryItem[], filter: Filter, query: string) {
    return useMemo(() => {
        const q = query.trim().toLowerCase();
        return items.filter((it) => (filter === "semua" || it.type === filter) && (!q || `${it.name} ${it.used_in} ${it.uploader}`.toLowerCase().includes(q)));
    }, [items, filter, query]);
}

function Empty({ loading, error, any, onReload }: { loading: boolean; error: string; any: boolean; onReload: () => void }) {
    if (loading)
        return (
            <p className="flex items-center justify-center gap-2 py-16 text-[13px] text-text-muted">
                <Loader2 className="h-4 w-4 animate-spin" />
                Memuat media...
            </p>
        );
    if (error)
        return (
            <p className="py-12 text-center text-[13px] text-red-700">
                {error}{" "}
                <button type="button" className="font-medium underline" onClick={onReload}>
                    Coba lagi
                </button>
            </p>
        );
    return (
        <div className="flex flex-col items-center py-16 text-center">
            <UploadCloud className="h-8 w-8 text-text-muted" />
            <p className="mt-2 text-[14px] font-medium text-text-primary">{any ? "Tidak ada media yang cocok" : "Media Library masih kosong"}</p>
            <p className="mt-1 max-w-sm text-[12.5px] text-text-muted">
                {any ? "Ubah saringan atau kata pencarian." : "Foto dan video yang diunggah lewat Buat konten atau Content Planner akan muncul di sini."}
            </p>
        </div>
    );
}

/** Menu Media Library di tab Upload Konten. */
export function UploadLibrary({ canUpload, onUse }: { canUpload: boolean; onUse: (picked: LibraryPicked[]) => void }) {
    const { items, loading, error, load } = useLibrary();
    const [filter, setFilter] = useState<Filter>("semua");
    const [query, setQuery] = useState("");
    const [selected, setSelected] = useState<string[]>([]);
    const [busy, setBusy] = useState(false);
    const [useErrors, setUseErrors] = useState<string[]>([]);
    const shown = useFiltered(items, filter, query);

    const toggle = (it: LibraryItem) => setSelected((prev) => (prev.includes(it.ref) ? prev.filter((r) => r !== it.ref) : prev.length >= 10 ? prev : [...prev, it.ref]));
    const use = async () => {
        setBusy(true);
        const { picked, errors } = await copyLibraryItems(selected);
        setBusy(false);
        setUseErrors(errors);
        if (picked.length) {
            setSelected([]);
            onUse(picked);
        }
    };

    return (
        <div className="space-y-3 p-3 pb-[max(1.25rem,env(safe-area-inset-bottom))] sm:p-5">
            <section className="rounded-xl border border-border-subtle bg-surface p-3 shadow-xs sm:p-4">
                <div className="mb-3 flex flex-wrap items-end justify-between gap-2">
                    <div>
                        <h2 className="text-[16px] font-semibold text-text-primary">Media Library</h2>
                        <p className="text-[12.5px] text-text-muted">
                            {items.length} media milik tim. File yang sudah dibersihkan sistem setelah tayang tidak tampil lagi.
                        </p>
                    </div>
                </div>
                <Toolbar filter={filter} setFilter={setFilter} query={query} setQuery={setQuery} loading={loading} onReload={() => void load()} />
            </section>

            {shown.length === 0 ? (
                <section className="rounded-xl border border-border-subtle bg-surface shadow-xs">
                    <Empty loading={loading} error={error} any={items.length > 0} onReload={() => void load()} />
                </section>
            ) : (
                <LibraryGrid items={shown} selected={selected} onToggle={canUpload ? toggle : undefined} />
            )}

            {useErrors.length > 0 && <p className="rounded-xl bg-red-50 px-3.5 py-2.5 text-[12.5px] text-red-800">{useErrors[0]}</p>}

            {canUpload && selected.length > 0 && (
                <div className="sticky bottom-3 z-20 flex flex-wrap items-center justify-between gap-2 rounded-[10px] border border-border-subtle bg-surface px-3.5 py-2.5 shadow-md sm:px-4">
                    <p className="text-[13px] text-text-primary">
                        <b>{selected.length}</b> media dipilih
                    </p>
                    <div className="flex w-full flex-wrap justify-end gap-2 sm:w-auto">
                        <button type="button" className={btn.ghost} onClick={() => setSelected([])} disabled={busy}>
                            Batal
                        </button>
                        <button type="button" className={btn.primary} onClick={() => void use()} disabled={busy}>
                            {busy ? <Loader2 className="animate-spin" /> : <Check />}
                            Pakai di Buat konten
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}

/** Jendela pilih media di form Buat konten. */
export function LibraryPicker({
    max,
    accept,
    onClose,
    onPick,
}: {
    max: number;
    accept: "image" | "video" | "any";
    onClose: () => void;
    onPick: (picked: LibraryPicked[], errors: string[]) => void;
}) {
    const { items, loading, error, load } = useLibrary();
    const [filter, setFilter] = useState<Filter>(accept === "any" ? "semua" : accept);
    const [query, setQuery] = useState("");
    const [selected, setSelected] = useState<string[]>([]);
    const [busy, setBusy] = useState(false);
    const shown = useFiltered(items, filter, query);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => e.key === "Escape" && !busy && onClose();
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [busy, onClose]);

    const toggle = (it: LibraryItem) =>
        setSelected((prev) => {
            if (prev.includes(it.ref)) return prev.filter((r) => r !== it.ref);
            if (max === 1) return [it.ref];
            return prev.length >= max ? prev : [...prev, it.ref];
        });
    const pick = async () => {
        setBusy(true);
        const { picked, errors } = await copyLibraryItems(selected);
        setBusy(false);
        onPick(picked, errors);
    };

    return (
        <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/45 sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-labelledby="lib-title" onClick={() => !busy && onClose()}>
            <div className="flex max-h-[92vh] w-full max-w-5xl flex-col rounded-t-[12px] border border-border-subtle bg-[#F3F5F8] shadow-lg sm:rounded-[12px]" onClick={(e) => e.stopPropagation()}>
                <div className="flex items-center justify-between gap-2 rounded-t-[12px] border-b border-border-subtle bg-surface px-4 py-3 sm:px-5">
                    <div>
                        <h3 id="lib-title" className="text-[16px] font-semibold text-text-primary">
                            Pilih dari Media Library
                        </h3>
                        <p className="text-[12px] text-text-muted">{max === 1 ? "Pilih satu media." : `Pilih sampai ${max} media.`}</p>
                    </div>
                    <button type="button" aria-label="Tutup" onClick={onClose} disabled={busy} className="rounded-lg p-1.5 text-text-muted hover:bg-surface-muted">
                        <X className="h-4 w-4" />
                    </button>
                </div>
                <div className="border-b border-border-subtle bg-surface px-4 py-2.5 sm:px-5">
                    <Toolbar filter={filter} setFilter={setFilter} query={query} setQuery={setQuery} loading={loading} onReload={() => void load()} />
                </div>
                <div className="min-h-0 flex-1 overflow-y-auto p-4 sm:p-5">
                    {shown.length === 0 ? (
                        <Empty loading={loading} error={error} any={items.length > 0} onReload={() => void load()} />
                    ) : (
                        <LibraryGrid items={shown} selected={selected} onToggle={toggle} allow={(it) => accept === "any" || it.type === accept} />
                    )}
                </div>
                <div className="flex items-center justify-between gap-2 rounded-b-2xl border-t border-border-subtle bg-surface px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-5">
                    <p className="text-[13px] text-text-muted">{selected.length ? `${selected.length} dipilih` : "Belum ada yang dipilih"}</p>
                    <div className="flex gap-2">
                        <button type="button" className={btn.secondary} onClick={onClose} disabled={busy}>
                            Batal
                        </button>
                        <button type="button" className={btn.primary} onClick={() => void pick()} disabled={busy || selected.length === 0}>
                            {busy ? <Loader2 className="animate-spin" /> : <Check />}
                            Pakai
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}
