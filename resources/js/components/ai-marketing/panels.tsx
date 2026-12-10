import { router, useForm } from "@inertiajs/react";
import {
    Bot,
    CheckCircle2,
    CircleAlert,
    Plus,
    Presentation,
    Settings2,
    Sparkles,
    Trash2,
    TriangleAlert,
} from "lucide-react";
import { useState } from "react";
import type { FormEvent } from "react";
import { SidePanel } from "@/components/side-panel";
import { Segmented, Tabs } from "@/components/ui";
import type { Agent, AgentKey, Recipient } from "./shared";
import { AgentAvatar, Callout, RecipientAvatar } from "./shared";

const inputCls =
    "w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy";
const labelCls = "mb-1 block text-xs font-semibold text-text-primary";
const hintCls = "mt-1 text-[11px] text-text-muted";

export type RecipientOption = Recipient & { id: number; role_label: string };

const EVERYONE: Recipient = {
    id: null,
    name: "Semua Staf",
    avatar_url: null,
    avatar_preset: null,
    variant: "team",
};

export type ProductOption = {
    id: number;
    name: string;
    sku: string;
    stock: number;
    low: boolean;
    has_facts: boolean;
};

function ChoiceGrid<T extends string>({
    options,
    value,
    onChange,
    label,
}: {
    options: Record<T, string>;
    value: T;
    onChange: (next: T) => void;
    label: string;
}) {
    return (
        <div
            role="radiogroup"
            aria-label={label}
            className="grid grid-cols-2 gap-1.5"
        >
            {(Object.keys(options) as T[]).map((key) => {
                const active = key === value;

                return (
                    <button
                        key={key}
                        type="button"
                        role="radio"
                        aria-checked={active}
                        onClick={() => onChange(key)}
                        className={`rounded-xl border px-3 py-2 text-left text-[13px] font-medium transition ${
                            active
                                ? "border-navy bg-navy/[0.05] text-navy"
                                : "border-border-subtle bg-surface text-text-primary hover:border-navy/40"
                        }`}
                    >
                        {options[key]}
                    </button>
                );
            })}
        </div>
    );
}

function Switch({
    checked,
    onChange,
    label,
    description,
    icon,
}: {
    checked: boolean;
    onChange: (next: boolean) => void;
    label: string;
    description: string;
    icon?: React.ReactNode;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            onClick={() => onChange(!checked)}
            className={`flex w-full items-start gap-3 rounded-xl border p-3 text-left transition ${
                checked
                    ? "border-navy/40 bg-navy/[0.04]"
                    : "border-border-subtle bg-surface hover:border-navy/30"
            }`}
        >
            <span
                className={`mt-0.5 inline-flex h-5 w-9 shrink-0 items-center rounded-full p-0.5 transition ${
                    checked ? "bg-navy" : "bg-slate-300"
                }`}
            >
                <span
                    className={`h-4 w-4 rounded-full bg-white shadow transition ${
                        checked ? "translate-x-4" : ""
                    }`}
                />
            </span>
            <span className="min-w-0">
                <span className="flex items-center gap-1.5 text-[13px] font-semibold text-text-primary">
                    {icon}
                    {label}
                </span>
                <span className="mt-0.5 block text-xs text-text-muted">
                    {description}
                </span>
            </span>
        </button>
    );
}

// ---------------------------------------------------------------------
// Brief pekerjaan baru
// ---------------------------------------------------------------------

export function BriefPanel({
    agents,
    products,
    goals,
    platforms,
    initialTarget,
    canDemo,
    usage,
    aiReady,
    readiness,
    recipients,
    defaultRecipient,
    onClose,
}: {
    agents: Agent[];
    products: ProductOption[];
    goals: Record<string, string>;
    platforms: Record<string, string>;
    initialTarget: AgentKey;
    canDemo: boolean;
    usage: { today: number; limit: number };
    aiReady: boolean;
    readiness: {
        brand: boolean;
        products_total: number;
        products_filled: number;
    };
    recipients: RecipientOption[];
    defaultRecipient: number | null;
    onClose: () => void;
}) {
    const form = useForm({
        target: initialTarget as string,
        recipient_id: defaultRecipient === null ? "" : String(defaultRecipient),
        product_id: "",
        goal: "penjualan",
        platform: "tiktok",
        content_count: 2,
        notes: "",
    });
    const [demo, setDemo] = useState(false);
    const targetIdx = agents.findIndex((a) => a.key === form.data.target);
    const working = agents.slice(0, targetIdx + 1);
    const limitReached = usage.today >= usage.limit;
    const blocked = !demo && (!aiReady || limitReached);
    const product = products.find((p) => String(p.id) === form.data.product_id);
    const recipient =
        recipients.find((r) => String(r.id) === form.data.recipient_id) ??
        EVERYONE;
    const firstError = Object.values(form.errors)[0];

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const payload = {
            target: form.data.target,
            goal: form.data.goal,
            platform: form.data.platform,
            content_count: form.data.content_count,
            ...(form.data.product_id !== ""
                ? { product_id: Number(form.data.product_id) }
                : {}),
            ...(form.data.recipient_id !== ""
                ? { recipient_id: Number(form.data.recipient_id) }
                : {}),
        };

        if (demo) {
            router.get("/ai-marketing/demo", payload);

            return;
        }

        form.transform((data) => ({
            ...data,
            product_id: data.product_id === "" ? null : Number(data.product_id),
            recipient_id:
                data.recipient_id === "" ? null : Number(data.recipient_id),
        }));
        form.post("/ai-marketing/jobs", { preserveScroll: true });
    };

    return (
        <SidePanel
            title={
                <span className="flex items-center gap-2">
                    <Bot className="h-4 w-4 text-navy" />
                    Mulai pekerjaan baru
                </span>
            }
            description="Isi brief singkat. Tim bekerja berurutan dan saling memeriksa."
            onClose={onClose}
            width="34rem"
        >
            <form onSubmit={submit} className="space-y-4">
                {!demo && !aiReady ? (
                    <Callout
                        tone="danger"
                        icon={<TriangleAlert className="h-4 w-4" />}
                    >
                        AI belum diatur. Minta Administrator mengisi kunci AI di
                        Setelan API.
                    </Callout>
                ) : null}
                {!demo && aiReady && limitReached ? (
                    <Callout
                        tone="warning"
                        icon={<CircleAlert className="h-4 w-4" />}
                    >
                        Batas {usage.limit} pekerjaan hari ini sudah tercapai.
                        Minta Administrator menaikkan batas di Pengaturan.
                    </Callout>
                ) : null}
                {!demo &&
                (!readiness.brand ||
                    readiness.products_filled < readiness.products_total) ? (
                    <Callout
                        tone="warning"
                        icon={<CircleAlert className="h-4 w-4" />}
                    >
                        Data brand dan klaim produk belum lengkap. Klaim akan
                        ditandai perlu dicek manusia.
                    </Callout>
                ) : null}

                <div>
                    <p className={labelCls}>Tim bekerja sampai</p>
                    <div className="grid grid-cols-5 gap-1.5">
                        {agents.map((a, i) => {
                            const on = i <= targetIdx;

                            return (
                                <button
                                    key={a.key}
                                    type="button"
                                    onClick={() =>
                                        form.setData("target", a.key)
                                    }
                                    aria-pressed={a.key === form.data.target}
                                    className={`flex flex-col items-center gap-1 rounded-xl border px-1 py-2 text-[11px] font-semibold transition ${
                                        a.key === form.data.target
                                            ? "border-navy bg-navy/[0.06] text-navy"
                                            : on
                                              ? "border-navy/20 bg-surface text-text-primary"
                                              : "border-dashed border-border-subtle bg-surface text-text-muted"
                                    }`}
                                >
                                    <AgentAvatar agent={a.key} size="sm" />
                                    {a.name}
                                </button>
                            );
                        })}
                    </div>
                    <p className={hintCls}>
                        {form.data.target === "ari"
                            ? "Kelima agent bekerja. Bila lolos audit Ari, hasilnya langsung dikirim ke NOT."
                            : `${working.map((a) => a.name).join(", ")} akan bekerja. Hasil ${working[working.length - 1]?.name} langsung dibuka, dan bisa dilanjutkan sampai Ari kapan saja.`}
                    </p>
                </div>

                <div>
                    <label className={labelCls} htmlFor="ai_recipient">
                        Kirim hasil ke NOT untuk
                    </label>
                    <div className="flex items-center gap-2.5">
                        <RecipientAvatar person={recipient} size="md" />
                        <select
                            id="ai_recipient"
                            value={form.data.recipient_id}
                            onChange={(e) =>
                                form.setData("recipient_id", e.target.value)
                            }
                            className={inputCls}
                        >
                            <option value="">Semua Staf</option>
                            {recipients.map((r) => (
                                <option key={r.id} value={String(r.id)}>
                                    {r.name} · {r.role_label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <p className={hintCls}>
                        {form.data.target === "ari"
                            ? `Setelah lolos audit Ari, skrip otomatis menjadi tugas di NOT untuk ${recipient.name}.`
                            : `Hasil baru dikirim ke NOT untuk ${recipient.name} bila pekerjaan dilanjutkan sampai Ari dan lolos audit.`}
                    </p>
                </div>

                <div>
                    <label className={labelCls} htmlFor="ai_product">
                        Produk fokus
                    </label>
                    <select
                        id="ai_product"
                        value={form.data.product_id}
                        onChange={(e) =>
                            form.setData("product_id", e.target.value)
                        }
                        className={inputCls}
                    >
                        <option value="">
                            Semua produk, biar Raka memilih
                        </option>
                        {products.map((p) => (
                            <option key={p.id} value={String(p.id)}>
                                {p.name}
                                {p.low ? " · stok menipis" : ""}
                            </option>
                        ))}
                    </select>
                    {product && !product.has_facts ? (
                        <p className="mt-1 text-[11px] font-medium text-amber-700">
                            Data klaim resmi produk ini belum lengkap. Klaim
                            akan ditandai perlu dicek.
                        </p>
                    ) : null}
                    {product?.low ? (
                        <p className="mt-1 text-[11px] font-medium text-amber-700">
                            Stok produk ini menipis: {product.stock} pcs.
                        </p>
                    ) : null}
                </div>

                <div>
                    <p className={labelCls}>Tujuan konten</p>
                    <ChoiceGrid
                        label="Tujuan konten"
                        options={goals}
                        value={form.data.goal}
                        onChange={(v) => form.setData("goal", v)}
                    />
                </div>

                <div>
                    <p className={labelCls}>Platform</p>
                    <ChoiceGrid
                        label="Platform"
                        options={platforms}
                        value={form.data.platform}
                        onChange={(v) => form.setData("platform", v)}
                    />
                </div>

                <div>
                    <p className={labelCls}>Jumlah konten</p>
                    <Segmented
                        label="Jumlah konten"
                        stretch
                        options={[
                            { key: "1", label: "1 konten" },
                            { key: "2", label: "2 konten" },
                            { key: "3", label: "3 konten" },
                        ]}
                        value={
                            String(form.data.content_count) as "1" | "2" | "3"
                        }
                        onChange={(v) =>
                            form.setData("content_count", Number(v))
                        }
                    />
                    <p className={hintCls}>
                        Raka menyiapkan beberapa ide cadangan, Nara menulis
                        skrip sebanyak jumlah ini dari ide terbaik yang lolos.
                    </p>
                </div>

                <div>
                    <label className={labelCls} htmlFor="ai_notes">
                        Catatan tambahan
                    </label>
                    <textarea
                        id="ai_notes"
                        rows={3}
                        maxLength={1000}
                        value={form.data.notes}
                        onChange={(e) => form.setData("notes", e.target.value)}
                        placeholder="mis. tonjolkan promo akhir tahun, pakai gaya santai"
                        className={inputCls}
                    />
                </div>

                {canDemo ? (
                    <Switch
                        checked={demo}
                        onChange={setDemo}
                        icon={<Presentation className="h-3.5 w-3.5" />}
                        label="Mode Presentasi"
                        description="Menampilkan contoh hasil tanpa memanggil AI. Tidak disimpan dan tidak memakai kuota. Cocok untuk presentasi atau pelatihan."
                    />
                ) : null}

                <div className="sticky -bottom-[max(1.5rem,env(safe-area-inset-bottom))] -mx-4 space-y-2 border-t border-border-subtle bg-surface px-4 pt-3 pb-[calc(max(1.5rem,env(safe-area-inset-bottom))_+_0.25rem)] sm:-mx-5 sm:px-5">
                    {firstError ? (
                        <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                            {firstError}
                        </p>
                    ) : null}
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-3">
                        <p className="text-[11px] text-text-muted">
                            {demo
                                ? "Contoh, tidak memakai kuota"
                                : `Hari ini ${usage.today} dari ${usage.limit} pekerjaan`}
                        </p>
                        <div className="flex gap-2">
                            <button
                                type="button"
                                onClick={onClose}
                                className="shrink-0 rounded-xl border border-border-subtle px-4 py-2.5 text-sm font-semibold text-text-muted hover:text-text-primary"
                            >
                                Tutup
                            </button>
                            <button
                                type="submit"
                                disabled={blocked || form.processing}
                                className="inline-flex flex-1 items-center justify-center gap-1.5 rounded-xl bg-navy px-5 py-2.5 text-sm font-semibold whitespace-nowrap text-white hover:bg-navy-hover disabled:opacity-60 sm:flex-none"
                            >
                                <Sparkles className="h-4 w-4" />
                                {form.processing
                                    ? "Memulai..."
                                    : demo
                                      ? "Lihat contoh"
                                      : "Mulai pekerjaan"}
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </SidePanel>
    );
}

// ---------------------------------------------------------------------
// Profil brand dan klaim produk
// ---------------------------------------------------------------------

export type Brand = {
    nama_brand: string;
    tone: string;
    gaya_bahasa: string;
    target_audiens: string;
    kata_terlarang: string[];
    catatan: string;
};

export type ProductFact = {
    id: number;
    name: string;
    sku: string;
    bpom_number: string;
    ingredients: string;
    official_claims: Array<{ claim: string; source: string }>;
    forbidden_claims: string[];
    notes: string;
    complete: boolean;
};

function BrandForm({ brand }: { brand: Brand }) {
    const form = useForm({
        nama_brand: brand.nama_brand,
        tone: brand.tone,
        gaya_bahasa: brand.gaya_bahasa,
        target_audiens: brand.target_audiens,
        kata_terlarang: brand.kata_terlarang.join("\n"),
        catatan: brand.catatan,
    });

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.put("/ai-marketing/brand", { preserveScroll: true });
            }}
            className="space-y-3.5"
        >
            <p className="text-xs text-text-muted">
                Profil ini dibaca semua agent supaya gaya kontennya konsisten.
            </p>
            <div>
                <label className={labelCls} htmlFor="brand_name">
                    Nama brand
                </label>
                <input
                    id="brand_name"
                    value={form.data.nama_brand}
                    onChange={(e) => form.setData("nama_brand", e.target.value)}
                    className={inputCls}
                />
            </div>
            <div>
                <label className={labelCls} htmlFor="brand_tone">
                    Tone atau kepribadian brand *
                </label>
                <textarea
                    id="brand_tone"
                    rows={2}
                    value={form.data.tone}
                    onChange={(e) => form.setData("tone", e.target.value)}
                    placeholder="mis. santai, percaya diri, tidak menggurui"
                    className={inputCls}
                />
            </div>
            <div>
                <label className={labelCls} htmlFor="brand_style">
                    Gaya bahasa
                </label>
                <textarea
                    id="brand_style"
                    rows={2}
                    value={form.data.gaya_bahasa}
                    onChange={(e) =>
                        form.setData("gaya_bahasa", e.target.value)
                    }
                    placeholder="mis. bahasa sehari-hari, sapaan kamu, kalimat pendek"
                    className={inputCls}
                />
            </div>
            <div>
                <label className={labelCls} htmlFor="brand_audience">
                    Target audiens *
                </label>
                <textarea
                    id="brand_audience"
                    rows={2}
                    value={form.data.target_audiens}
                    onChange={(e) =>
                        form.setData("target_audiens", e.target.value)
                    }
                    placeholder="Siapa pembeli utama JUNSO, umur, kebiasaan, dan masalah kulitnya"
                    className={inputCls}
                />
            </div>
            <div>
                <label className={labelCls} htmlFor="brand_forbidden">
                    Kata terlarang
                </label>
                <textarea
                    id="brand_forbidden"
                    rows={3}
                    value={form.data.kata_terlarang}
                    onChange={(e) =>
                        form.setData("kata_terlarang", e.target.value)
                    }
                    placeholder="Satu kata atau frasa per baris"
                    className={inputCls}
                />
                <p className={hintCls}>
                    Konten yang memuat kata ini otomatis gagal di audit Ari.
                </p>
            </div>
            <div>
                <label className={labelCls} htmlFor="brand_note">
                    Catatan lain
                </label>
                <textarea
                    id="brand_note"
                    rows={2}
                    value={form.data.catatan}
                    onChange={(e) => form.setData("catatan", e.target.value)}
                    className={inputCls}
                />
            </div>
            <button
                type="submit"
                disabled={form.processing}
                className="w-full rounded-xl bg-navy px-5 py-2.5 text-sm font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
            >
                {form.processing ? "Menyimpan..." : "Simpan profil brand"}
            </button>
        </form>
    );
}

function ProductFactEditor({
    fact,
    onDone,
}: {
    fact: ProductFact;
    onDone: () => void;
}) {
    const form = useForm({
        bpom_number: fact.bpom_number,
        ingredients: fact.ingredients,
        official_claims:
            fact.official_claims.length > 0
                ? fact.official_claims
                : [{ claim: "", source: "" }],
        forbidden_claims: fact.forbidden_claims.join("\n"),
        notes: fact.notes,
    });
    const claims = form.data.official_claims;
    const setClaim = (i: number, key: "claim" | "source", value: string) =>
        form.setData(
            "official_claims",
            claims.map((c, idx) => (idx === i ? { ...c, [key]: value } : c)),
        );

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.transform((data) => ({
                    ...data,
                    official_claims: data.official_claims.filter(
                        (c) => c.claim.trim() !== "",
                    ),
                }));
                form.put(`/ai-marketing/products/${fact.id}`, {
                    preserveScroll: true,
                    onSuccess: onDone,
                });
            }}
            className="space-y-3 border-t border-border-subtle p-3"
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                    <label className={labelCls} htmlFor={`bpom_${fact.id}`}>
                        Nomor BPOM *
                    </label>
                    <input
                        id={`bpom_${fact.id}`}
                        value={form.data.bpom_number}
                        onChange={(e) =>
                            form.setData("bpom_number", e.target.value)
                        }
                        placeholder="Sesuai kemasan"
                        className={inputCls}
                    />
                </div>
                <div>
                    <label className={labelCls} htmlFor={`ing_${fact.id}`}>
                        Bahan utama
                    </label>
                    <input
                        id={`ing_${fact.id}`}
                        value={form.data.ingredients}
                        onChange={(e) =>
                            form.setData("ingredients", e.target.value)
                        }
                        placeholder="Bahan aktif sesuai komposisi"
                        className={inputCls}
                    />
                </div>
            </div>

            <div>
                <p className={labelCls}>Klaim resmi beserta sumbernya *</p>
                <div className="space-y-2">
                    {claims.map((c, i) => (
                        <div
                            key={i}
                            className="space-y-1.5 rounded-xl border border-border-subtle p-2"
                        >
                            <div className="flex items-start gap-2">
                                <input
                                    value={c.claim}
                                    onChange={(e) =>
                                        setClaim(i, "claim", e.target.value)
                                    }
                                    placeholder="Klaim, sama persis dengan yang boleh dipakai"
                                    aria-label={`Klaim ${i + 1}`}
                                    className={inputCls}
                                />
                                <button
                                    type="button"
                                    onClick={() =>
                                        form.setData(
                                            "official_claims",
                                            claims.filter(
                                                (_, idx) => idx !== i,
                                            ),
                                        )
                                    }
                                    aria-label="Hapus klaim"
                                    className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border-subtle text-text-muted hover:border-rose-200 hover:bg-rose-50 hover:text-rose-600"
                                >
                                    <Trash2 className="h-4 w-4" />
                                </button>
                            </div>
                            <input
                                value={c.source}
                                onChange={(e) =>
                                    setClaim(i, "source", e.target.value)
                                }
                                placeholder="Sumber, mis. hasil uji lab, dokumen BPOM, atau data pemasok bahan"
                                aria-label={`Sumber klaim ${i + 1}`}
                                className={`${inputCls} text-xs`}
                            />
                        </div>
                    ))}
                </div>
                <button
                    type="button"
                    onClick={() =>
                        form.setData("official_claims", [
                            ...claims,
                            { claim: "", source: "" },
                        ])
                    }
                    className="mt-2 inline-flex items-center gap-1 rounded-lg border border-navy/20 bg-surface px-2.5 py-1 text-xs font-semibold text-navy hover:bg-navy hover:text-white"
                >
                    <Plus className="h-3.5 w-3.5" />
                    Tambah klaim
                </button>
            </div>

            <div>
                <label className={labelCls} htmlFor={`forbid_${fact.id}`}>
                    Klaim terlarang untuk produk ini
                </label>
                <textarea
                    id={`forbid_${fact.id}`}
                    rows={2}
                    value={form.data.forbidden_claims}
                    onChange={(e) =>
                        form.setData("forbidden_claims", e.target.value)
                    }
                    placeholder="Satu per baris"
                    className={inputCls}
                />
            </div>

            <div>
                <label className={labelCls} htmlFor={`notes_${fact.id}`}>
                    Catatan
                </label>
                <textarea
                    id={`notes_${fact.id}`}
                    rows={2}
                    value={form.data.notes}
                    onChange={(e) => form.setData("notes", e.target.value)}
                    placeholder="mis. cara pakai, ukuran, untuk jenis kulit apa"
                    className={inputCls}
                />
            </div>

            {Object.values(form.errors)[0] ? (
                <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                    {Object.values(form.errors)[0]}
                </p>
            ) : null}

            <div className="flex justify-end gap-2">
                <button
                    type="button"
                    onClick={onDone}
                    className="rounded-xl border border-border-subtle px-4 py-2 text-sm font-semibold text-text-muted hover:text-text-primary"
                >
                    Batal
                </button>
                <button
                    type="submit"
                    disabled={form.processing}
                    className="rounded-xl bg-navy px-4 py-2 text-sm font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                >
                    {form.processing ? "Menyimpan..." : "Simpan data klaim"}
                </button>
            </div>
        </form>
    );
}

export function BrandPanel({
    brand,
    facts,
    onClose,
}: {
    brand: Brand;
    facts: ProductFact[];
    onClose: () => void;
}) {
    const [tab, setTab] = useState<"brand" | "klaim">("brand");
    const [open, setOpen] = useState<number | null>(null);
    const filled = facts.filter((f) => f.complete).length;

    return (
        <SidePanel
            title="Profil brand dan klaim produk"
            description="Pegangan Cleo dan Ari. Isi dengan data asli, jangan dikarang."
            onClose={onClose}
            width="36rem"
        >
            <Tabs
                label="Bagian pegangan tim"
                value={tab}
                onChange={setTab}
                tabs={[
                    { key: "brand", label: "Profil brand" },
                    {
                        key: "klaim",
                        label: "Klaim produk",
                        count: filled,
                    },
                ]}
                className="mb-4"
            />

            {tab === "brand" ? (
                <BrandForm brand={brand} />
            ) : (
                <div className="space-y-2">
                    <p className="text-xs text-text-muted">
                        {filled} dari {facts.length} produk lengkap. Lengkap
                        berarti nomor BPOM dan minimal satu klaim resmi sudah
                        diisi. Cleo hanya memberi status valid untuk klaim yang
                        ada di sini.
                    </p>
                    {facts.map((f) => (
                        <div
                            key={f.id}
                            className="overflow-hidden rounded-2xl border border-border-subtle bg-surface"
                        >
                            <button
                                type="button"
                                onClick={() =>
                                    setOpen((cur) =>
                                        cur === f.id ? null : f.id,
                                    )
                                }
                                aria-expanded={open === f.id}
                                className="flex w-full items-center justify-between gap-2 px-3 py-2.5 text-left hover:bg-surface-muted/50"
                            >
                                <span className="min-w-0">
                                    <span className="block truncate text-[13px] font-semibold text-text-primary">
                                        {f.name}
                                    </span>
                                    <span className="text-[11px] text-text-muted">
                                        {f.sku} · {f.official_claims.length}{" "}
                                        klaim resmi
                                    </span>
                                </span>
                                {f.complete ? (
                                    <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">
                                        <CheckCircle2 className="h-3.5 w-3.5" />
                                        Lengkap
                                    </span>
                                ) : (
                                    <span className="shrink-0 rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">
                                        Belum lengkap
                                    </span>
                                )}
                            </button>
                            {open === f.id ? (
                                <ProductFactEditor
                                    fact={f}
                                    onDone={() => setOpen(null)}
                                />
                            ) : null}
                        </div>
                    ))}
                </div>
            )}
        </SidePanel>
    );
}

// ---------------------------------------------------------------------
// Pengaturan Administrator
// ---------------------------------------------------------------------

export type TeamSettings = {
    max_revisions: number;
    qc_threshold: number;
    daily_jobs_per_user: number;
    cleo_search: boolean;
    models: Record<AgentKey, string>;
};

export function SettingsPanel({
    settings,
    agents,
    defaultModel,
    onClose,
}: {
    settings: TeamSettings;
    agents: Agent[];
    defaultModel: string;
    onClose: () => void;
}) {
    const form = useForm({ ...settings });
    const calls = 3 + 3 * (Number(form.data.max_revisions) + 1);

    return (
        <SidePanel
            title={
                <span className="flex items-center gap-2">
                    <Settings2 className="h-4 w-4 text-navy" />
                    Pengaturan Tim AI Marketing
                </span>
            }
            description="Khusus Administrator. Berlaku untuk semua pekerjaan baru."
            onClose={onClose}
            width="32rem"
        >
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put("/ai-marketing/settings", {
                        preserveScroll: true,
                        onSuccess: onClose,
                    });
                }}
                className="space-y-4"
            >
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className={labelCls} htmlFor="set_rev">
                            Batas revisi otomatis
                        </label>
                        <select
                            id="set_rev"
                            value={form.data.max_revisions}
                            onChange={(e) =>
                                form.setData(
                                    "max_revisions",
                                    Number(e.target.value),
                                )
                            }
                            className={inputCls}
                        >
                            {[0, 1, 2, 3].map((n) => (
                                <option key={n} value={n}>
                                    {n} kali
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className={labelCls} htmlFor="set_qc">
                            Batas lolos skor Tara
                        </label>
                        <input
                            id="set_qc"
                            type="number"
                            min={50}
                            max={95}
                            value={form.data.qc_threshold}
                            onChange={(e) =>
                                form.setData(
                                    "qc_threshold",
                                    Number(e.target.value),
                                )
                            }
                            className={inputCls}
                        />
                    </div>
                    <div>
                        <label className={labelCls} htmlFor="set_daily">
                            Pekerjaan per akun per hari
                        </label>
                        <input
                            id="set_daily"
                            type="number"
                            min={1}
                            max={50}
                            value={form.data.daily_jobs_per_user}
                            onChange={(e) =>
                                form.setData(
                                    "daily_jobs_per_user",
                                    Number(e.target.value),
                                )
                            }
                            className={inputCls}
                        />
                    </div>
                    <div className="rounded-xl bg-surface-muted/60 px-3 py-2 text-xs text-text-muted">
                        Satu pekerjaan paling banyak memakai{" "}
                        <b className="text-text-primary">{calls}</b> panggilan
                        AI, lalu berhenti dan ditandai perlu dicek. Hasilnya
                        belum dikirim ke NOT.
                    </div>
                </div>

                <Switch
                    checked={form.data.cleo_search}
                    onChange={(v) => form.setData("cleo_search", v)}
                    label="Cleo boleh mencari di Google"
                    description="Untuk klaim yang belum ada di data resmi. Menambah satu panggilan AI per pekerjaan."
                />

                <div>
                    <p className={labelCls}>Model AI per agent</p>
                    <p className="mb-2 text-[11px] text-text-muted">
                        Kosongkan untuk memakai model bawaan {defaultModel}. Isi
                        nama model Gemini lain bila hasil agent itu kurang
                        bagus.
                    </p>
                    <div className="space-y-2">
                        {agents.map((a) => (
                            <div
                                key={a.key}
                                className="flex items-center gap-2"
                            >
                                <AgentAvatar agent={a.key} size="sm" />
                                <label
                                    htmlFor={`model_${a.key}`}
                                    className="w-12 shrink-0 text-[13px] font-semibold text-text-primary"
                                >
                                    {a.name}
                                </label>
                                <input
                                    id={`model_${a.key}`}
                                    value={form.data.models[a.key] ?? ""}
                                    onChange={(e) =>
                                        form.setData("models", {
                                            ...form.data.models,
                                            [a.key]: e.target.value.trim(),
                                        })
                                    }
                                    placeholder={defaultModel}
                                    className={inputCls}
                                />
                            </div>
                        ))}
                    </div>
                </div>

                {Object.values(form.errors)[0] ? (
                    <p className="rounded-lg bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700">
                        {Object.values(form.errors)[0]}
                    </p>
                ) : null}

                <button
                    type="submit"
                    disabled={form.processing}
                    className="w-full rounded-xl bg-navy px-5 py-2.5 text-sm font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                >
                    {form.processing ? "Menyimpan..." : "Simpan pengaturan"}
                </button>
            </form>
        </SidePanel>
    );
}
