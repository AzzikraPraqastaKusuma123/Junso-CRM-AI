import { Head, router, useForm } from "@inertiajs/react";
import { Globe, Lock, Pencil, Plus, Search, Trash2 } from "lucide-react";
import { useMemo, useState } from "react";
import { PageHeader, SectionCard, btn } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import type { SharedProps } from "@/types";

type Entry = {
    id: number;
    title: string;
    content: string;
    audience: "public" | "internal";
    category: string | null;
    is_active: boolean;
    editor: string | null;
    updated_at: string | null;
};

type Props = SharedProps & { entries: Entry[]; categories: string[] };

const label = "mb-1 block text-xs font-medium text-text-muted";
const field =
    "w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[13px] focus:border-navy focus:outline-none";

export default function KnowledgeIndex({ entries, categories }: Props) {
    const [editing, setEditing] = useState<Entry | null>(null);
    const [showForm, setShowForm] = useState(false);
    const [query, setQuery] = useState("");

    const shown = useMemo(() => {
        const q = query.trim().toLowerCase();
        if (!q) return entries;
        return entries.filter((e) =>
            `${e.title} ${e.content} ${e.category ?? ""}`
                .toLowerCase()
                .includes(q),
        );
    }, [entries, query]);

    const openNew = () => {
        setEditing(null);
        setShowForm(true);
    };

    return (
        <>
            <Head title="Pusat Pengetahuan" />
            <div className="space-y-5">
                <PageHeader
                    context="AI dan Bot"
                    title="Pusat Pengetahuan"
                    description="Tulis info toko sekali, lalu Chat Website, bot grup WA, dan AI asisten memakainya. Isi publik boleh dibaca pelanggan, isi internal hanya untuk tim."
                    actions={
                        <button
                            type="button"
                            className={btn.primary}
                            onClick={openNew}
                            data-tour="knowledge-add"
                        >
                            <Plus /> Tambah pengetahuan
                        </button>
                    }
                />

                {showForm && (
                    <EntryForm
                        key={editing?.id ?? "new"}
                        entry={editing}
                        categories={categories}
                        onDone={() => {
                            setShowForm(false);
                            setEditing(null);
                        }}
                    />
                )}

                <SectionCard
                    title={`Daftar pengetahuan (${entries.length})`}
                    subtitle="Contoh isi: jam operasional, ongkir dan lama kirim, cara retur, cara daftar Skin Club, SOP balas komplain."
                    action={
                        <label className="relative block w-full sm:w-auto" data-tour="knowledge-search">
                            <Search className="pointer-events-none absolute top-2.5 left-2.5 h-4 w-4 text-text-muted" />
                            <input
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder="Cari judul atau isi"
                                className={`${field} w-full pl-8 sm:w-56`}
                            />
                        </label>
                    }
                >
                    {shown.length === 0 ? (
                        <p className="rounded-xl border border-dashed border-border-subtle p-6 text-center text-[13px] text-text-muted">
                            {entries.length === 0
                                ? "Belum ada pengetahuan. Tekan Tambah pengetahuan untuk mulai."
                                : "Tidak ada yang cocok dengan pencarian."}
                        </p>
                    ) : (
                        <ul className="divide-y divide-border-subtle" data-tour="knowledge-list">
                            {shown.map((e) => (
                                <li key={e.id} className="flex flex-wrap items-start gap-3 py-3">
                                    <div className="min-w-0 flex-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-medium text-text-primary">
                                                {e.title}
                                            </span>
                                            <AudienceBadge audience={e.audience} />
                                            {e.category && (
                                                <span className="rounded-full bg-surface-muted px-2 py-0.5 text-[11px] text-text-muted">
                                                    {e.category}
                                                </span>
                                            )}
                                            {!e.is_active && (
                                                <span className="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] text-amber-700">
                                                    Nonaktif
                                                </span>
                                            )}
                                        </div>
                                        <p className="mt-1 line-clamp-3 text-[13px] whitespace-pre-line text-text-muted">
                                            {e.content}
                                        </p>
                                        <p className="mt-1 text-[11px] text-text-muted">
                                            Diubah {formatDateTime(e.updated_at)}
                                            {e.editor ? ` oleh ${e.editor}` : ""}
                                        </p>
                                    </div>
                                    <div className="flex gap-2">
                                        <button
                                            type="button"
                                            className={btn.secondary}
                                            onClick={() => {
                                                setEditing(e);
                                                setShowForm(true);
                                                window.scrollTo({ top: 0, behavior: "smooth" });
                                            }}
                                        >
                                            <Pencil /> Ubah
                                        </button>
                                        <button
                                            type="button"
                                            className={btn.danger}
                                            onClick={() => {
                                                if (confirm(`Hapus "${e.title}"?`)) {
                                                    router.delete(`/pengetahuan/${e.id}`, {
                                                        preserveScroll: true,
                                                    });
                                                }
                                            }}
                                        >
                                            <Trash2 /> Hapus
                                        </button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </SectionCard>
            </div>
        </>
    );
}

function AudienceBadge({ audience }: { audience: Entry["audience"] }) {
    return audience === "public" ? (
        <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] text-emerald-700">
            <Globe className="h-3 w-3" /> Publik
        </span>
    ) : (
        <span className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] text-slate-700">
            <Lock className="h-3 w-3" /> Internal tim
        </span>
    );
}

function EntryForm({
    entry,
    categories,
    onDone,
}: {
    entry: Entry | null;
    categories: string[];
    onDone: () => void;
}) {
    const form = useForm({
        title: entry?.title ?? "",
        content: entry?.content ?? "",
        audience: entry?.audience ?? "public",
        category: entry?.category ?? "",
        is_active: entry?.is_active ?? true,
    });

    const submit = (ev: React.FormEvent) => {
        ev.preventDefault();
        const opts = { preserveScroll: true, onSuccess: onDone };
        if (entry) form.put(`/pengetahuan/${entry.id}`, opts);
        else form.post("/pengetahuan", opts);
    };

    return (
        <SectionCard title={entry ? "Ubah pengetahuan" : "Pengetahuan baru"}>
            <form onSubmit={submit} className="space-y-3" data-tour="knowledge-form">
                <div className="grid gap-3 sm:grid-cols-[1fr_12rem_12rem]">
                    <div>
                        <span className={label}>Judul atau pertanyaan</span>
                        <input
                            value={form.data.title}
                            onChange={(e) => form.setData("title", e.target.value)}
                            placeholder="Contoh: Berapa lama pengiriman ke luar Jawa?"
                            className={field}
                            maxLength={160}
                        />
                        {form.errors.title && (
                            <p className="mt-1 text-xs text-red-600">{form.errors.title}</p>
                        )}
                    </div>
                    <div>
                        <span className={label}>Kategori</span>
                        <input
                            value={form.data.category}
                            onChange={(e) => form.setData("category", e.target.value)}
                            list="knowledge-categories"
                            placeholder="Pengiriman"
                            className={field}
                            maxLength={60}
                        />
                        <datalist id="knowledge-categories">
                            {categories.map((c) => (
                                <option key={c} value={c} />
                            ))}
                        </datalist>
                    </div>
                    <div>
                        <span className={label}>Siapa yang boleh tahu</span>
                        <select
                            value={form.data.audience}
                            onChange={(e) =>
                                form.setData("audience", e.target.value as Entry["audience"])
                            }
                            className={field}
                        >
                            <option value="public">Publik, pelanggan boleh tahu</option>
                            <option value="internal">Internal tim saja</option>
                        </select>
                    </div>
                </div>
                <div>
                    <span className={label}>Isi jawaban</span>
                    <textarea
                        value={form.data.content}
                        onChange={(e) => form.setData("content", e.target.value)}
                        rows={5}
                        maxLength={4000}
                        placeholder="Tulis jawaban lengkap yang benar. Bot akan memakai kalimat ini."
                        className={field}
                    />
                    {form.errors.content && (
                        <p className="mt-1 text-xs text-red-600">{form.errors.content}</p>
                    )}
                </div>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <label className="inline-flex items-center gap-2 text-[13px] text-text-primary">
                        <input
                            type="checkbox"
                            checked={form.data.is_active}
                            onChange={(e) => form.setData("is_active", e.target.checked)}
                            className="h-4 w-4 rounded border-border-subtle"
                        />
                        Aktif dipakai bot dan AI
                    </label>
                    <div className="flex gap-2">
                        <button type="button" className={btn.ghost} onClick={onDone}>
                            Batal
                        </button>
                        <button type="submit" className={btn.primary} disabled={form.processing}>
                            Simpan
                        </button>
                    </div>
                </div>
            </form>
        </SectionCard>
    );
}
