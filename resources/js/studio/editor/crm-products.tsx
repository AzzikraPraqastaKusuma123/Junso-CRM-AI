import {
    ImageOff,
    Loader2,
    Plus,
    Search,
    ShieldAlert,
    ShieldCheck,
} from "lucide-react";
import { useEffect, useState } from "react";

export type CrmProduct = {
    id: number;
    sku: string;
    name: string;
    variant: string | null;
    category: string | null;
    image_url: string | null;
    price: number;
    in_stock?: boolean;
    has_facts?: boolean;
};

type Facts = {
    bpom: string | null;
    ingredients: string | null;
    claims: string[];
    forbidden: string[];
    complete: boolean;
} | null;

export const imageProxy = (url: string) =>
    `/studio/crm-gambar?u=${encodeURIComponent(url)}`;

const rupiah = (n: number) => "Rp" + n.toLocaleString("id-ID");

async function getJson(
    url: string,
): Promise<{ ok: boolean; status: number; body: any }> {
    const res = await fetch(url, {
        headers: { Accept: "application/json" },
        credentials: "same-origin",
    });
    let body: any = null;
    try {
        body = await res.json();
    } catch {
        body = null;
    }
    return { ok: res.ok, status: res.status, body };
}

/**
 * Panel Produk CRM: cari produk, lihat fakta resmi, taruh foto produk ke timeline.
 * Data diambil lewat server editor, tidak memakai token AI sama sekali.
 */
export default function CrmProducts({
    readOnly,
    onAdd,
}: {
    readOnly: boolean;
    onAdd: (p: CrmProduct) => Promise<void>;
}) {
    const [q, setQ] = useState("");
    const [page, setPage] = useState(1);
    const [items, setItems] = useState<CrmProduct[]>([]);
    const [lastPage, setLastPage] = useState(1);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [openId, setOpenId] = useState<number | null>(null);
    const [facts, setFacts] = useState<Record<number, Facts>>({});
    const [adding, setAdding] = useState<number | null>(null);

    useEffect(() => {
        let alive = true;
        const timer = window.setTimeout(async () => {
            setLoading(true);
            setError(null);
            const r = await getJson(
                `/studio/crm/produk?q=${encodeURIComponent(q)}&page=${page}`,
            ).catch(() => ({ ok: false, status: 0, body: null }));
            if (!alive) return;
            setLoading(false);
            if (!r.ok) {
                setError(r.body?.message ?? "Produk CRM tidak bisa dimuat.");
                return;
            }
            setItems(r.body.data ?? []);
            setLastPage(r.body.last_page ?? 1);
        }, 350);
        return () => {
            alive = false;
            window.clearTimeout(timer);
        };
    }, [q, page]);

    const toggle = async (p: CrmProduct) => {
        if (openId === p.id) {
            setOpenId(null);
            return;
        }
        setOpenId(p.id);
        if (p.id in facts) return;
        const r = await getJson(`/studio/crm/produk/${p.id}`).catch(() => ({
            ok: false,
            status: 0,
            body: null,
        }));
        setFacts((f) => ({
            ...f,
            [p.id]: r.ok ? (r.body.data?.facts ?? null) : null,
        }));
    };

    const add = async (p: CrmProduct) => {
        setAdding(p.id);
        try {
            await onAdd(p);
        } finally {
            setAdding(null);
        }
    };

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <div className="p-3 pb-1">
                <label className="flex items-center gap-2 rounded-md border border-line-2 bg-panel-2 px-2.5 py-2 text-xs focus-within:border-brand">
                    <Search className="h-3.5 w-3.5 text-muted" />
                    <input
                        aria-label="Cari produk"
                        value={q}
                        onChange={(e) => {
                            setQ(e.target.value);
                            setPage(1);
                        }}
                        placeholder="Cari nama atau SKU"
                        className="min-w-0 flex-1 bg-transparent outline-none"
                    />
                    {loading ? (
                        <Loader2 className="h-3.5 w-3.5 animate-spin text-muted" />
                    ) : null}
                </label>
            </div>
            <div className="min-h-0 flex-1 space-y-1.5 overflow-auto p-3 pt-2">
                {error ? (
                    <p className="rounded-md bg-danger/15 p-2 text-xs text-red-100">
                        {error}
                    </p>
                ) : null}
                {!error && !loading && items.length === 0 ? (
                    <p className="p-2 text-xs text-muted">
                        Produk tidak ditemukan.
                    </p>
                ) : null}
                {items.map((p) => {
                    const f = facts[p.id];
                    const open = openId === p.id;
                    return (
                        <div
                            key={p.id}
                            className={`rounded-lg border text-xs ${open ? "border-line-2 bg-panel-2" : "border-line hover:border-line-2"}`}
                        >
                            <div className="flex items-center gap-2.5 p-2">
                                <button
                                    onClick={() => toggle(p)}
                                    className="flex min-w-0 flex-1 items-center gap-2.5 text-left"
                                    title="Lihat fakta produk"
                                >
                                    {p.image_url ? (
                                        <img
                                            src={imageProxy(p.image_url)}
                                            alt=""
                                            loading="lazy"
                                            className="h-11 w-11 shrink-0 rounded bg-black object-cover"
                                        />
                                    ) : (
                                        <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded bg-panel-2 text-muted">
                                            <ImageOff className="h-4 w-4" />
                                        </span>
                                    )}
                                    <span className="min-w-0">
                                        <span className="block truncate font-medium">
                                            {p.name}
                                        </span>
                                        <span className="block truncate text-muted">
                                            {rupiah(p.price)}
                                            {p.has_facts ? " · ada fakta" : ""}
                                        </span>
                                    </span>
                                </button>
                                {!readOnly ? (
                                    <button
                                        title={
                                            p.image_url
                                                ? "Taruh foto produk di timeline"
                                                : "Produk ini belum punya foto di CRM"
                                        }
                                        disabled={
                                            !p.image_url || adding !== null
                                        }
                                        onClick={() => add(p)}
                                        className="flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-brand text-navy hover:bg-brand-hover disabled:opacity-30"
                                    >
                                        {adding === p.id ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <Plus className="h-3.5 w-3.5" />
                                        )}
                                    </button>
                                ) : null}
                            </div>
                            {open ? (
                                <div className="space-y-1.5 border-t border-line p-3 leading-relaxed">
                                    <p className="text-muted">
                                        SKU {p.sku}
                                        {p.variant ? ` · ${p.variant}` : ""}
                                    </p>
                                    {!(p.id in facts) ? (
                                        <p className="text-muted">
                                            Memuat fakta...
                                        </p>
                                    ) : f ? (
                                        <>
                                            {f.bpom ? (
                                                <p>BPOM {f.bpom}</p>
                                            ) : (
                                                <p className="text-amber-200">
                                                    Nomor BPOM belum diisi.
                                                </p>
                                            )}
                                            {f.claims.length ? (
                                                <div>
                                                    <p className="flex items-center gap-1 font-semibold text-emerald-300">
                                                        <ShieldCheck className="h-3.5 w-3.5" />{" "}
                                                        Boleh disebut
                                                    </p>
                                                    <ul className="list-disc pl-4">
                                                        {f.claims.map((c) => (
                                                            <li key={c}>{c}</li>
                                                        ))}
                                                    </ul>
                                                </div>
                                            ) : null}
                                            {f.forbidden.length ? (
                                                <div>
                                                    <p className="flex items-center gap-1 font-semibold text-red-300">
                                                        <ShieldAlert className="h-3.5 w-3.5" />{" "}
                                                        Jangan disebut
                                                    </p>
                                                    <ul className="list-disc pl-4">
                                                        {f.forbidden.map(
                                                            (c) => (
                                                                <li key={c}>
                                                                    {c}
                                                                </li>
                                                            ),
                                                        )}
                                                    </ul>
                                                </div>
                                            ) : null}
                                        </>
                                    ) : (
                                        <p className="text-amber-200">
                                            Fakta Produk AI belum diisi di CRM.
                                            Isi dulu supaya teks konten aman
                                            dari klaim berlebihan.
                                        </p>
                                    )}
                                </div>
                            ) : null}
                        </div>
                    );
                })}
                {lastPage > 1 ? (
                    <div className="flex items-center justify-between pt-1 text-xs text-muted">
                        <button
                            disabled={page <= 1}
                            onClick={() => setPage((n) => n - 1)}
                            className="rounded border border-line px-2 py-0.5 disabled:opacity-30"
                        >
                            Sebelumnya
                        </button>
                        <span>
                            {page} dari {lastPage}
                        </span>
                        <button
                            disabled={page >= lastPage}
                            onClick={() => setPage((n) => n + 1)}
                            className="rounded border border-line px-2 py-0.5 disabled:opacity-30"
                        >
                            Berikutnya
                        </button>
                    </div>
                ) : null}
            </div>
        </div>
    );
}
