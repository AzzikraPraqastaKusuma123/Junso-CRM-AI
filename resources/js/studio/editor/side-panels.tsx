import {
    Film,
    Image as ImageIcon,
    Mic,
    Music,
    Plus,
    Square,
    Trash2,
    TriangleAlert,
    Upload,
} from "lucide-react";
import { useState, type ReactNode } from "react";
import type { Visual } from "./media-visuals";
import { formatBytes, type StorageInfo } from "./storage";
import { TEXT_PRESETS } from "./text-presets";
import { ASSET_MIME } from "./timeline";
import type { Asset, AssetKind, Clip } from "./types";
import { formatTime } from "./types";
import { btnPrimary, btnSecondary } from "./ui";

export function PanelHead({
    title,
    children,
}: {
    title: string;
    children?: ReactNode;
}) {
    return (
        <div className="flex h-11 shrink-0 items-center justify-between border-b border-line px-3">
            <h2 className="text-[13px] font-semibold">{title}</h2>
            {children}
        </div>
    );
}

function ImportButton({
    accept,
    label,
    disabled,
    className,
    onFiles,
}: {
    accept: string;
    label: string;
    disabled: boolean;
    className: string;
    onFiles: (files: File[]) => void;
}) {
    return (
        <label
            className={`${className} cursor-pointer focus-within:outline-2 focus-within:outline-brand ${disabled ? "pointer-events-none opacity-40" : ""}`}
        >
            <Upload className="h-4 w-4" /> {label}
            <input
                type="file"
                multiple
                disabled={disabled}
                accept={accept}
                className="sr-only"
                onChange={(e) => {
                    const list = Array.from(e.target.files ?? []);
                    // Dikosongkan supaya file yang sama bisa dipilih lagi.
                    e.target.value = "";
                    if (list.length) onFiles(list);
                }}
            />
        </label>
    );
}

const FILTERS: { key: "semua" | AssetKind; label: string }[] = [
    { key: "semua", label: "Semua" },
    { key: "video", label: "Video" },
    { key: "image", label: "Foto" },
    { key: "audio", label: "Audio" },
];

const KIND_ICON = { video: Film, image: ImageIcon, audio: Music };

type AssetProps = {
    assets: Asset[];
    visuals: Record<string, Visual>;
    missing: Set<string>;
    readOnly: boolean;
    onImport: (files: File[]) => void;
    onAdd: (a: Asset) => void;
    onRemove: (a: Asset) => void;
    onRelink: (a: Asset, file: File) => void;
};

function AssetCard({
    asset: a,
    visual,
    lost,
    readOnly,
    onAdd,
    onRemove,
    onRelink,
}: {
    asset: Asset;
    visual?: Visual;
    lost: boolean;
} & Pick<AssetProps, "readOnly" | "onAdd" | "onRemove" | "onRelink">) {
    const Icon = KIND_ICON[a.kind];
    return (
        <div
            draggable={!lost && !readOnly}
            onDragStart={(e) => {
                e.dataTransfer.setData(ASSET_MIME, a.id);
                e.dataTransfer.effectAllowed = "copy";
            }}
            className={`group min-w-0 text-xs ${lost || readOnly ? "" : "cursor-grab"}`}
        >
            <div
                className={`relative flex aspect-[4/3] items-center justify-center overflow-hidden rounded-md border bg-stage ${lost ? "border-danger/70" : "border-line group-hover:border-line-2"}`}
            >
                {visual?.thumbs?.length ? (
                    <img
                        src={
                            visual.thumbs[Math.floor(visual.thumbs.length / 3)]
                                .url
                        }
                        alt=""
                        draggable={false}
                        className="h-full w-full object-contain"
                    />
                ) : (
                    <Icon
                        className={`h-6 w-6 ${lost ? "text-danger" : "text-line-2"}`}
                    />
                )}
                {a.kind !== "image" && a.duration > 0 ? (
                    <span className="absolute right-1 bottom-1 rounded bg-black/75 px-1 text-[11px] leading-4 tabular-nums">
                        {Math.floor(a.duration / 60)}:
                        {String(Math.floor(a.duration % 60)).padStart(2, "0")}
                    </span>
                ) : null}
                {!readOnly ? (
                    <div className="absolute top-1 right-1 flex gap-1">
                        <button
                            title="Hapus dari proyek"
                            aria-label={`Hapus ${a.name} dari proyek`}
                            onClick={() => onRemove(a)}
                            className="flex h-7 w-7 items-center justify-center rounded-md bg-black/75 [@media(hover:hover)]:opacity-0 [@media(hover:hover)]:group-hover:opacity-100 hover:text-red-300 focus-visible:opacity-100"
                        >
                            <Trash2 className="h-3.5 w-3.5" />
                        </button>
                        {!lost ? (
                            <button
                                title="Taruh di timeline pada garis waktu"
                                aria-label={`Taruh ${a.name} di timeline`}
                                onClick={() => onAdd(a)}
                                className="flex h-7 w-7 items-center justify-center rounded-md bg-brand text-navy hover:bg-brand-hover"
                            >
                                <Plus className="h-4 w-4" />
                            </button>
                        ) : null}
                    </div>
                ) : null}
            </div>
            <p className="mt-1.5 truncate" title={a.name}>
                {a.name}
            </p>
            {lost ? (
                <label className="mt-0.5 block cursor-pointer leading-snug text-red-300 underline">
                    File tidak ada di laptop ini. Pilih ulang
                    <input
                        type="file"
                        className="sr-only"
                        accept="video/*,image/*,audio/*"
                        onChange={(e) =>
                            e.target.files?.[0] &&
                            onRelink(a, e.target.files[0])
                        }
                    />
                </label>
            ) : null}
        </div>
    );
}

export function MediaPanel({
    store,
    ...props
}: AssetProps & { store: StorageInfo | null }) {
    const { assets, visuals, missing, readOnly, onImport } = props;
    const [filter, setFilter] = useState<"semua" | AssetKind>("semua");
    const shown = assets.filter((a) => filter === "semua" || a.kind === filter);
    const total = store ? store.used + store.free : 0;
    return (
        <>
            <PanelHead title="Media">
                <ImportButton
                    accept="video/*,image/*,audio/*"
                    label="Impor"
                    disabled={readOnly}
                    className={btnPrimary}
                    onFiles={onImport}
                />
            </PanelHead>
            {assets.length ? (
                <div className="flex shrink-0 gap-1 px-3 pt-3">
                    {FILTERS.map((f) => (
                        <button
                            key={f.key}
                            aria-pressed={filter === f.key}
                            onClick={() => setFilter(f.key)}
                            className={`rounded-md px-2.5 py-1 text-xs ${filter === f.key ? "bg-panel-3 text-white" : "text-muted hover:text-white"}`}
                        >
                            {f.label}
                        </button>
                    ))}
                </div>
            ) : null}
            <div className="min-h-0 flex-1 overflow-auto p-3">
                {assets.length === 0 ? (
                    <div className="flex h-full min-h-44 flex-col items-center justify-center rounded-lg border border-dashed border-line-2 p-5 text-center text-xs">
                        <Upload className="h-5 w-5 text-muted" />
                        <p className="mt-3 font-semibold">
                            Seret video, foto, atau audio ke sini
                        </p>
                        <p className="mt-1.5 leading-relaxed text-muted">
                            File mentah disimpan di browser laptop ini, tidak
                            diunggah ke hosting.
                        </p>
                    </div>
                ) : shown.length === 0 ? (
                    <p className="py-6 text-center text-xs text-muted">
                        Belum ada media jenis ini.
                    </p>
                ) : (
                    <div className="grid grid-cols-[repeat(auto-fill,minmax(112px,1fr))] gap-3">
                        {shown.map((a) => (
                            <AssetCard
                                key={a.id}
                                asset={a}
                                visual={visuals[a.id]}
                                lost={missing.has(a.id)}
                                {...props}
                            />
                        ))}
                    </div>
                )}
            </div>
            {store ? (
                <div className="shrink-0 border-t border-line px-3 py-2.5 text-[11px] text-muted">
                    <div className="flex justify-between">
                        <span>Penyimpanan laptop ini</span>
                        <span>sisa {formatBytes(store.free)}</span>
                    </div>
                    <div className="mt-1.5 h-1 overflow-hidden rounded-full bg-panel-3">
                        <div
                            className="h-full bg-brand"
                            style={{
                                width: `${total ? Math.max(1, (store.used / total) * 100) : 0}%`,
                            }}
                        />
                    </div>
                    {!store.persisted && assets.length > 0 ? (
                        <p className="mt-2 flex gap-1.5 leading-snug text-amber-200">
                            <TriangleAlert className="mt-px h-3.5 w-3.5 shrink-0" />
                            Simpan juga file asli di folder laptop sampai video
                            selesai. Browser belum mengunci penyimpanan.
                        </p>
                    ) : null}
                </div>
            ) : null}
        </>
    );
}

export function TextPanel({
    readOnly,
    onAdd,
}: {
    readOnly: boolean;
    onAdd: (patch?: Partial<Clip>) => void;
}) {
    return (
        <>
            <PanelHead title="Teks">
                <button
                    className={btnPrimary}
                    disabled={readOnly}
                    onClick={() => onAdd()}
                >
                    <Plus className="h-4 w-4" /> Teks biasa
                </button>
            </PanelHead>
            <div className="min-h-0 flex-1 space-y-2 overflow-auto p-3">
                <p className="pb-1 text-xs text-muted">
                    Klik template untuk menaruhnya di garis waktu.
                </p>
                {TEXT_PRESETS.map((p) => (
                    <button
                        key={p.label}
                        disabled={readOnly}
                        title={`Tambah ${p.label}`}
                        onClick={() => onAdd(p.patch)}
                        className="block w-full overflow-hidden rounded-lg border border-line bg-panel-2 text-left enabled:hover:border-line-2 disabled:opacity-40"
                    >
                        <span className="flex h-20 items-center justify-center bg-[#4a5468] px-3">
                            <span
                                className={`max-w-full truncate rounded-md px-2.5 py-1 leading-tight ${p.patch.textStyle === "box" ? "bg-black/75" : ""}`}
                                style={{
                                    color: p.patch.color,
                                    fontSize: 12 + (p.patch.fontSize ?? 0) / 9,
                                    fontWeight: p.patch.bold ? 800 : 600,
                                    ...(p.patch.textStyle === "outline"
                                        ? {
                                              WebkitTextStroke: "4px #000",
                                              paintOrder: "stroke fill",
                                          }
                                        : {}),
                                }}
                            >
                                {p.sample}
                            </span>
                        </span>
                        <span className="block px-2.5 py-2 text-xs text-muted">
                            {p.label}
                        </span>
                    </button>
                ))}
            </div>
        </>
    );
}

export function AudioPanel({
    recording,
    recordSeconds,
    canRecord,
    onRecord,
    onStop,
    ...props
}: AssetProps & {
    recording: boolean;
    recordSeconds: number;
    canRecord: boolean;
    onRecord: () => void;
    onStop: () => void;
}) {
    const audio = props.assets.filter((a) => a.kind === "audio");
    return (
        <>
            <PanelHead title="Audio">
                <ImportButton
                    accept="audio/*"
                    label="Impor audio"
                    disabled={props.readOnly}
                    className={btnSecondary}
                    onFiles={props.onImport}
                />
            </PanelHead>
            <div className="min-h-0 flex-1 overflow-auto p-3 text-xs">
                <div className="rounded-lg border border-line bg-panel-2 p-3">
                    <p className="font-semibold">Rekam narasi</p>
                    <p className="mt-1 leading-relaxed text-muted">
                        Video diputar dari garis waktu saat Anda bicara. Pakai
                        earphone supaya suara video tidak ikut terekam.
                    </p>
                    {recording ? (
                        <button
                            className="mt-3 inline-flex w-full items-center justify-center gap-2 rounded-md bg-danger px-3 py-2 font-semibold"
                            onClick={onStop}
                        >
                            <Square className="h-3.5 w-3.5 fill-current" />{" "}
                            Berhenti, {formatTime(recordSeconds)}
                        </button>
                    ) : (
                        <button
                            className={`${btnPrimary} mt-3 w-full py-2`}
                            disabled={!canRecord}
                            onClick={onRecord}
                        >
                            <Mic className="h-4 w-4" /> Mulai rekam
                        </button>
                    )}
                </div>
                <h3 className="mt-5 mb-2.5 font-semibold">Audio di proyek</h3>
                {audio.length === 0 ? (
                    <p className="leading-relaxed text-muted">
                        Belum ada musik atau narasi.
                    </p>
                ) : (
                    <div className="grid grid-cols-[repeat(auto-fill,minmax(112px,1fr))] gap-3">
                        {audio.map((a) => (
                            <AssetCard
                                key={a.id}
                                asset={a}
                                visual={props.visuals[a.id]}
                                lost={props.missing.has(a.id)}
                                {...props}
                            />
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

const SHORTCUTS: [string, [string, string][]][] = [
    [
        "Putar",
        [
            ["Spasi", "Putar atau jeda"],
            ["← →", "Mundur atau maju satu frame"],
            ["Shift + ← →", "Mundur atau maju satu detik"],
            ["F", "Pratinjau layar penuh"],
        ],
    ],
    [
        "Edit klip",
        [
            ["S", "Belah di garis waktu"],
            ["Delete", "Hapus klip"],
            ["Ctrl + D", "Gandakan"],
            ["Ctrl + C / V", "Salin dan tempel di garis waktu"],
            ["Ctrl + Z / Y", "Batal dan ulangi"],
            ["Esc", "Lepas pilihan"],
            ["Klik kanan", "Menu klip"],
        ],
    ],
    ["Umum", [["Ctrl + K", "Cari dan jalankan perintah"]]],
    [
        "Timeline",
        [
            ["N", "Magnet nyala atau mati"],
            ["Shift + Z", "Paskan seluruh video"],
            ["Ctrl + roda mouse", "Perbesar atau perkecil"],
        ],
    ],
];

export function ShortcutList() {
    return (
        <div className="mt-4 space-y-5 text-xs">
            {SHORTCUTS.map(([group, rows]) => (
                <section key={group}>
                    <h3 className="mb-1 font-semibold text-muted">{group}</h3>
                    <dl>
                        {rows.map(([k, v]) => (
                            <div
                                key={k}
                                className="flex items-center justify-between border-b border-line py-2"
                            >
                                <dt className="order-2">
                                    <kbd className="rounded border border-line-2 bg-panel-2 px-1.5 py-0.5 font-sans text-[11px]">
                                        {k}
                                    </kbd>
                                </dt>
                                <dd>{v}</dd>
                            </div>
                        ))}
                    </dl>
                </section>
            ))}
        </div>
    );
}
