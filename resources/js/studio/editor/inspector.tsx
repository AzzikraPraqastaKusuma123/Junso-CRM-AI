import {
    AlignCenterHorizontal,
    AlignCenterVertical,
    Diamond,
    Film,
    Image as ImageIcon,
    Keyboard,
    Music,
    Palette,
    RotateCcw,
    Type,
} from "lucide-react";
import { useState, type ReactNode } from "react";
import { BRAND_COLORS, TEXT_PRESETS } from "./text-presets";
import type {
    Anim,
    Clip,
    Look,
    Motion,
    ProjectData,
    TextReveal,
    Transition,
} from "./types";
import {
    ANIM_LABEL,
    MOTION_LABEL,
    LOOK_LABEL,
    clipSpeed,
    formatTime,
    projectDuration,
    SPEED_MAX,
    SPEED_MIN,
    SPEED_PRESETS,
    TRANSITION_LABEL,
    transitionFrom,
    transitionLength,
} from "./types";
import { btnSecondary, IconButton, Range } from "./ui";

type Props = {
    data: ProjectData;
    clip: Clip | null;
    readOnly: boolean;
    /** Ukuran video, tampil saat belum ada klip yang dipilih. */
    format: string;
    onPatch: (patch: Partial<Clip>, commit: boolean) => void;
    /** Teks yang baru ditambahkan langsung siap diketik. */
    focusText?: boolean;
    /** Ubah kecepatan klip; klip sesudahnya di lapisan yang sama ikut bergeser. */
    onSpeed: (value: number, commit: boolean) => void;
    /** Nama analisis suara yang sedang berjalan. */
    analyzing?: string | null;
    onCutSilence?: () => void;
    /** Musik mengecil saat ada orang bicara; off mematikannya. */
    onDuck?: (off: boolean) => void;
    /** Pakai transisi yang sama di semua sambungan klip pada lapisan ini. */
    onTransitionAll?: (type: Transition, duration: number) => void;
    /** Keyframe klip terpilih: tambah di garis waktu, hapus, hapus semua, atau lompat ke titiknya. */
    onKeyframe?: (
        action: "add" | "remove" | "clear" | "seek",
        t?: number,
    ) => void;
    /** Cari tanda ketukan musik; off menghapusnya. */
    onBeats?: (off: boolean) => void;
    /** Rapikan potongan foto dan video supaya berganti pas di ketukan musik. */
    onAlignBeats?: () => void;
    onShortcuts: () => void;
};

type Tab =
    "teks" | "latar" | "posisi" | "warna" | "animasi" | "suara" | "kecepatan";

const TAB_LABEL: Record<Tab, string> = {
    teks: "Teks",
    latar: "Latar",
    posisi: "Posisi",
    warna: "Warna",
    animasi: "Animasi",
    suara: "Suara",
    kecepatan: "Kecepatan",
};

const TABS: Record<Clip["kind"], Tab[]> = {
    text: ["teks", "posisi", "animasi"],
    image: ["posisi", "warna", "animasi"],
    video: ["posisi", "warna", "animasi", "suara", "kecepatan"],
    audio: ["suara", "kecepatan"],
    shape: ["latar", "posisi", "animasi"],
};

const KIND_ICON = {
    video: Film,
    image: ImageIcon,
    audio: Music,
    text: Type,
    shape: Palette,
};
const KIND_LABEL = {
    video: "Video",
    image: "Foto",
    audio: "Audio",
    text: "Teks",
    shape: "Latar warna",
};

const REVEALS: [TextReveal, string][] = [
    ["all", "Sekaligus"],
    ["word", "Kata demi kata"],
];

const field =
    "w-full rounded-md border border-line-2 bg-panel-2 px-2.5 py-1.5 text-xs outline-none focus:border-brand";

function Section({
    title,
    action,
    children,
}: {
    title: string;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="space-y-3 border-b border-line px-4 py-4 last:border-b-0">
            <div className="flex h-5 items-center justify-between">
                <h3 className="text-xs font-semibold">{title}</h3>
                {action}
            </div>
            {children}
        </section>
    );
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <label className="block text-xs">
            <span className="mb-1.5 block text-muted">{label}</span>
            {children}
        </label>
    );
}

/** Angka yang bisa diketik. Nilai dipakai saat Enter atau saat kolom ditinggalkan. */
function NumberField({
    label,
    value,
    min,
    max,
    digits,
    suffix,
    onSet,
}: {
    label: string;
    value: number;
    min: number;
    max: number;
    digits: number;
    suffix?: string;
    onSet: (v: number) => void;
}) {
    const [draft, setDraft] = useState<string | null>(null);
    const shown = String(Number(value.toFixed(digits)));
    const apply = () => {
        if (draft === null) return;
        const v = Number(draft.replace(",", "."));
        setDraft(null);
        if (draft.trim() === "" || !Number.isFinite(v) || draft === shown)
            return;
        onSet(Math.min(max, Math.max(min, v)));
    };
    return (
        <span className="flex h-6 items-center rounded border border-transparent bg-panel-2 px-1.5 focus-within:border-brand hover:border-line-2">
            <input
                aria-label={label}
                inputMode="decimal"
                value={draft ?? shown}
                onFocus={(e) => e.currentTarget.select()}
                onChange={(e) => setDraft(e.target.value)}
                onBlur={apply}
                onKeyDown={(e) => {
                    if (e.key === "Enter") e.currentTarget.blur();
                    if (e.key === "Escape") setDraft(null);
                }}
                className="w-9 bg-transparent text-right text-xs tabular-nums outline-none"
            />
            {suffix ? (
                <span className="ml-0.5 text-[11px] text-muted">{suffix}</span>
            ) : null}
        </span>
    );
}

/** Penggeser dengan angka yang bisa diketik. unit mengubah nilai asli ke satuan yang tampil. */
function Slider({
    label,
    value,
    min,
    max,
    step,
    unit = 1,
    digits = 0,
    suffix,
    onChange,
    onCommit,
    onSet,
}: {
    label: string;
    value: number;
    min: number;
    max: number;
    step: number;
    unit?: number;
    digits?: number;
    suffix?: string;
    onChange: (v: number) => void;
    onCommit: () => void;
    onSet: (v: number) => void;
}) {
    return (
        <div className="text-xs">
            <div className="flex items-center justify-between">
                <span className="text-muted">{label}</span>
                <NumberField
                    label={label}
                    value={value * unit}
                    min={min * unit}
                    max={max * unit}
                    digits={digits}
                    suffix={suffix}
                    onSet={(v) => onSet(v / unit)}
                />
            </div>
            <Range
                aria-label={label}
                className="mt-1 block w-full"
                value={value}
                min={min}
                max={max}
                step={step}
                onChange={(e) => onChange(Number(e.target.value))}
                onPointerUp={onCommit}
                onKeyUp={onCommit}
            />
        </div>
    );
}

/** Pilihan berbentuk kotak-kotak kecil. */
function Choices<T extends string>({
    options,
    value,
    onPick,
}: {
    options: [T, string][];
    value: T;
    onPick: (v: T) => void;
}) {
    return (
        <div className="grid grid-cols-2 gap-1.5">
            {options.map(([k, v]) => (
                <button
                    key={k}
                    type="button"
                    aria-pressed={k === value}
                    onClick={() => onPick(k)}
                    className={`rounded-md border px-2 py-2 text-left text-xs leading-tight transition-colors ${k === value ? "border-brand bg-brand/12 text-white" : "border-line-2 bg-panel-2 text-muted hover:text-white"}`}
                >
                    {v}
                </button>
            ))}
        </div>
    );
}

export default function Inspector({
    data,
    clip,
    readOnly,
    format,
    onPatch,
    focusText,
    onSpeed,
    onTransitionAll,
    analyzing,
    onCutSilence,
    onDuck,
    onKeyframe,
    onBeats,
    onAlignBeats,
    onShortcuts,
}: Props) {
    const [picked, setPicked] = useState<Tab | null>(null);
    // Teks yang baru ditambahkan selalu membuka tab Teks supaya bisa langsung diketik.
    const [focusedId, setFocusedId] = useState<string | null>(null);
    if (focusText && clip && focusedId !== clip.id) {
        setFocusedId(clip.id);
        setPicked("teks");
    }

    if (!clip) {
        return (
            <div className="text-xs">
                <Section title="Proyek">
                    <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2">
                        <dt className="text-muted">Ukuran</dt>
                        <dd className="text-right">{format}</dd>
                        <dt className="text-muted">Durasi</dt>
                        <dd className="text-right tabular-nums">
                            {formatTime(projectDuration(data))}
                        </dd>
                        <dt className="text-muted">Klip</dt>
                        <dd className="text-right">{data.clips.length}</dd>
                        <dt className="text-muted">Lapisan</dt>
                        <dd className="text-right">{data.tracks.length}</dd>
                    </dl>
                </Section>
                <Section title="Pengaturan klip">
                    <p className="leading-relaxed text-muted">
                        Klik klip di timeline atau di layar pratinjau untuk
                        mengatur posisi, teks, animasi, suara, dan kecepatannya.
                    </p>
                    <button
                        type="button"
                        className={`${btnSecondary} w-full py-2`}
                        onClick={onShortcuts}
                    >
                        <Keyboard className="h-4 w-4" /> Lihat pintasan keyboard
                    </button>
                </Section>
            </div>
        );
    }

    const live = (patch: Partial<Clip>) => onPatch(patch, false);
    const commit = () => onPatch({}, true);
    const set = (patch: Partial<Clip>) => onPatch(patch, true);
    const asset = data.assets.find((a) => a.id === clip.assetId);
    const speed = clipSpeed(clip);
    const joinable =
        clip.kind === "video" || clip.kind === "image" || clip.kind === "shape";
    const joined = joinable
        ? transitionFrom(data, { ...clip, transition: "fade" })
        : null;
    const tabs = TABS[clip.kind];
    const tab = picked && tabs.includes(picked) ? picked : tabs[0];
    const Icon = KIND_ICON[clip.kind];
    const anims = Object.entries(ANIM_LABEL) as [Anim, string][];

    return (
        <fieldset disabled={readOnly} className="min-w-0">
            <div className="sticky top-0 z-10 border-b border-line bg-panel">
                <div className="flex items-center gap-2.5 px-4 pt-3 pb-2.5">
                    <Icon className="h-4 w-4 shrink-0 text-muted" />
                    <div className="min-w-0">
                        <p className="truncate text-xs font-semibold">
                            {clip.kind === "text"
                                ? clip.text || "Teks"
                                : clip.kind === "shape"
                                  ? "Latar warna"
                                  : (asset?.name ?? "File hilang")}
                        </p>
                        <p className="mt-0.5 text-[11px] text-muted tabular-nums">
                            {KIND_LABEL[clip.kind]} · mulai{" "}
                            {clip.start.toFixed(2)}s · durasi{" "}
                            {clip.duration.toFixed(2)}s
                        </p>
                    </div>
                </div>
                <div role="tablist" className="flex px-2">
                    {tabs.map((t) => (
                        <button
                            key={t}
                            type="button"
                            role="tab"
                            aria-selected={tab === t}
                            onClick={() => setPicked(t)}
                            className={`flex-1 border-b-2 px-1 py-2 text-xs font-medium ${tab === t ? "border-brand text-white" : "border-transparent text-muted hover:text-white"}`}
                        >
                            {TAB_LABEL[t]}
                        </button>
                    ))}
                </div>
            </div>

            {tab === "teks" ? (
                <>
                    <Section title="Isi teks">
                        <textarea
                            key={clip.id}
                            aria-label="Isi teks"
                            autoFocus={focusText}
                            onFocus={(e) =>
                                focusText && e.currentTarget.select()
                            }
                            className={`${field} h-24 resize-y text-sm`}
                            value={clip.text ?? ""}
                            onChange={(e) => live({ text: e.target.value })}
                            onBlur={commit}
                        />
                    </Section>
                    <Section title="Template">
                        <div className="flex flex-wrap gap-1.5">
                            {TEXT_PRESETS.map((p) => (
                                <button
                                    key={p.label}
                                    type="button"
                                    onClick={() => set(p.patch)}
                                    className="rounded-md border border-line-2 bg-panel-2 px-2.5 py-1.5 text-xs text-muted hover:text-white"
                                >
                                    {p.label}
                                </button>
                            ))}
                        </div>
                    </Section>
                    <Section title="Huruf">
                        <Slider
                            label="Ukuran"
                            value={clip.fontSize ?? 72}
                            min={24}
                            max={220}
                            step={1}
                            onChange={(v) => live({ fontSize: v })}
                            onCommit={commit}
                            onSet={(v) => set({ fontSize: v })}
                        />
                        <label className="flex items-center justify-between text-xs">
                            <span className="text-muted">Huruf tebal</span>
                            <input
                                type="checkbox"
                                className="h-4 w-4 accent-brand"
                                checked={clip.bold !== false}
                                onChange={(e) =>
                                    set({ bold: e.target.checked })
                                }
                            />
                        </label>
                        <Row label="Gaya">
                            <select
                                className={field}
                                value={clip.textStyle ?? "outline"}
                                onChange={(e) =>
                                    set({
                                        textStyle: e.target
                                            .value as Clip["textStyle"],
                                    })
                                }
                            >
                                <option value="outline">
                                    Garis tepi hitam
                                </option>
                                <option value="box">Kotak gelap</option>
                                <option value="plain">Polos</option>
                            </select>
                        </Row>
                        <div className="text-xs">
                            <span className="mb-1.5 block text-muted">
                                Warna
                            </span>
                            <div className="flex items-center gap-2">
                                {BRAND_COLORS.map((c) => (
                                    <button
                                        key={c.value}
                                        type="button"
                                        title={c.label}
                                        aria-label={`Warna ${c.label}`}
                                        aria-pressed={
                                            (clip.color ?? "#ffffff") ===
                                            c.value
                                        }
                                        onClick={() => set({ color: c.value })}
                                        className={`h-7 w-7 rounded-full border border-line-2 ${(clip.color ?? "#ffffff") === c.value ? "ring-2 ring-brand ring-offset-2 ring-offset-panel" : ""}`}
                                        style={{ background: c.value }}
                                    />
                                ))}
                                <input
                                    type="color"
                                    title="Warna lain"
                                    aria-label="Warna lain"
                                    className="ml-auto h-7 w-12 cursor-pointer rounded-md border border-line-2 bg-panel-2 p-0.5"
                                    value={clip.color ?? "#ffffff"}
                                    onChange={(e) =>
                                        live({ color: e.target.value })
                                    }
                                    onBlur={commit}
                                />
                            </div>
                        </div>
                        {clip.textStyle === "box" ? (
                            <label className="mt-2.5 flex items-center justify-between gap-3 text-xs">
                                <span>Warna kotak</span>
                                <input
                                    type="color"
                                    className="h-7 w-12 cursor-pointer rounded-md border border-line-2 bg-panel-2 p-0.5"
                                    value={
                                        clip.boxColor?.startsWith("#")
                                            ? clip.boxColor
                                            : "#000000"
                                    }
                                    onChange={(e) =>
                                        live({ boxColor: e.target.value })
                                    }
                                    onBlur={commit}
                                />
                            </label>
                        ) : null}
                    </Section>
                </>
            ) : null}

            {tab === "posisi" ? (
                <>
                    <Section
                        title="Posisi dan ukuran"
                        action={
                            <span className="-mr-2 flex">
                                <IconButton
                                    label="Tengahkan kiri kanan"
                                    className="h-7"
                                    onClick={() => set({ x: 0.5 })}
                                >
                                    <AlignCenterVertical className="h-4 w-4" />
                                </IconButton>
                                <IconButton
                                    label="Tengahkan atas bawah"
                                    className="h-7"
                                    onClick={() => set({ y: 0.5 })}
                                >
                                    <AlignCenterHorizontal className="h-4 w-4" />
                                </IconButton>
                                <IconButton
                                    label="Kembalikan posisi, ukuran, dan transparansi"
                                    className="h-7"
                                    onClick={() =>
                                        set({
                                            x: 0.5,
                                            y: 0.5,
                                            scale: 1,
                                            rotation: 0,
                                            opacity: 1,
                                        })
                                    }
                                >
                                    <RotateCcw className="h-4 w-4" />
                                </IconButton>
                            </span>
                        }
                    >
                        <Slider
                            label="Mendatar"
                            value={clip.x}
                            min={-0.5}
                            max={1.5}
                            step={0.01}
                            unit={100}
                            suffix="%"
                            onChange={(v) => live({ x: v })}
                            onCommit={commit}
                            onSet={(v) => set({ x: v })}
                        />
                        <Slider
                            label="Tegak"
                            value={clip.y}
                            min={-0.5}
                            max={1.5}
                            step={0.01}
                            unit={100}
                            suffix="%"
                            onChange={(v) => live({ y: v })}
                            onCommit={commit}
                            onSet={(v) => set({ y: v })}
                        />
                        <Slider
                            label="Skala"
                            value={clip.scale}
                            min={0.1}
                            max={4}
                            step={0.01}
                            unit={100}
                            suffix="%"
                            onChange={(v) => live({ scale: v })}
                            onCommit={commit}
                            onSet={(v) => set({ scale: v })}
                        />
                        <Slider
                            label="Putar"
                            value={clip.rotation}
                            min={-180}
                            max={180}
                            step={1}
                            suffix="°"
                            onChange={(v) => live({ rotation: v })}
                            onCommit={commit}
                            onSet={(v) => set({ rotation: v })}
                        />
                    </Section>
                    <Section title="Tampilan">
                        <Slider
                            label="Kepekatan"
                            value={clip.opacity}
                            min={0}
                            max={1}
                            step={0.01}
                            unit={100}
                            suffix="%"
                            onChange={(v) => live({ opacity: v })}
                            onCommit={commit}
                            onSet={(v) => set({ opacity: v })}
                        />
                        {clip.kind !== "text" ? (
                            <Choices
                                options={[
                                    ["cover", "Penuhi layar"],
                                    ["contain", "Tampil utuh"],
                                ]}
                                value={clip.fit}
                                onPick={(v) => set({ fit: v })}
                            />
                        ) : null}
                        {clip.kind !== "text" ? (
                            <label className="flex items-start gap-2 text-xs">
                                <input
                                    type="checkbox"
                                    className="mt-0.5"
                                    checked={!!clip.bgBlur}
                                    onChange={(e) =>
                                        set(
                                            e.target.checked
                                                ? {
                                                      bgBlur: true,
                                                      fit: "contain",
                                                  }
                                                : { bgBlur: false },
                                        )
                                    }
                                />
                                <span>
                                    Latar blur
                                    <span className="block text-[11px] text-muted">
                                        Video mendatar tampil utuh dengan latar
                                        buram, tanpa garis hitam.
                                    </span>
                                </span>
                            </label>
                        ) : null}
                        {clip.kind === "image" ? (
                            <label className="flex items-start gap-2 text-xs">
                                <input
                                    type="checkbox"
                                    className="mt-0.5"
                                    checked={!!clip.card}
                                    onChange={(e) =>
                                        set({ card: e.target.checked })
                                    }
                                />
                                <span>
                                    Bingkai kartu
                                    <span className="block text-[11px] text-muted">
                                        Sudut bulat dan bayangan, cocok untuk
                                        foto produk di atas latar warna.
                                    </span>
                                </span>
                            </label>
                        ) : null}
                    </Section>
                </>
            ) : null}

            {tab === "posisi" && onKeyframe ? (
                <Section
                    title="Keyframe"
                    action={
                        clip.keyframes?.length ? (
                            <button
                                type="button"
                                className="text-[11px] text-muted hover:text-white"
                                onClick={() => onKeyframe("clear")}
                            >
                                Hapus semua
                            </button>
                        ) : undefined
                    }
                >
                    <button
                        type="button"
                        className={`${btnSecondary} w-full py-2`}
                        onClick={() => onKeyframe("add")}
                    >
                        <Diamond className="h-3.5 w-3.5" /> Tambah keyframe di
                        garis waktu
                    </button>
                    {clip.keyframes?.length ? (
                        <ul className="mt-2.5 space-y-1">
                            {clip.keyframes.map((k, i) => (
                                <li
                                    key={k.t}
                                    className="flex items-center gap-2 rounded-md bg-panel-2 px-2.5 py-1.5 text-xs"
                                >
                                    <Diamond className="h-3 w-3 shrink-0 text-brand" />
                                    <button
                                        type="button"
                                        className="flex-1 text-left hover:text-brand"
                                        onClick={() => onKeyframe("seek", k.t)}
                                    >
                                        Titik {i + 1} · {k.t.toFixed(2)} detik
                                        <span className="ml-1.5 text-muted">
                                            {Math.round(k.scale * 100)}%
                                            {k.opacity < 1
                                                ? ` · ${Math.round(k.opacity * 100)}% tampak`
                                                : ""}
                                        </span>
                                    </button>
                                    <button
                                        type="button"
                                        aria-label={`Hapus keyframe titik ${i + 1}`}
                                        className="text-muted hover:text-danger"
                                        onClick={() =>
                                            onKeyframe("remove", k.t)
                                        }
                                    >
                                        ×
                                    </button>
                                </li>
                            ))}
                        </ul>
                    ) : null}
                    <p className="mt-2 text-[11px] leading-relaxed text-muted">
                        {clip.keyframes?.length
                            ? "Geser garis waktu, lalu ubah posisi, ukuran, putaran, atau kepekatan. Perubahan tersimpan sebagai titik baru dan klip bergerak halus di antara titik."
                            : "Taruh garis waktu di awal gerakan lalu tambah keyframe. Geser garis waktu ke akhir gerakan, lalu ubah posisi atau ukuran klip."}
                    </p>
                </Section>
            ) : null}

            {tab === "warna" ? (
                <>
                    <Section title="Gaya warna">
                        <Choices
                            options={
                                Object.entries(LOOK_LABEL) as [Look, string][]
                            }
                            value={clip.look ?? "none"}
                            onPick={(v) => set({ look: v })}
                        />
                    </Section>
                    <Section
                        title="Atur warna"
                        action={
                            <button
                                type="button"
                                className="text-[11px] text-muted hover:text-white"
                                onClick={() =>
                                    set({
                                        look: "none",
                                        brightness: 100,
                                        contrast: 100,
                                        saturation: 100,
                                    })
                                }
                            >
                                Kembalikan
                            </button>
                        }
                    >
                        <Slider
                            label="Kecerahan"
                            value={clip.brightness ?? 100}
                            min={0}
                            max={200}
                            step={1}
                            suffix="%"
                            onChange={(v) => live({ brightness: v })}
                            onCommit={commit}
                            onSet={(v) => set({ brightness: v })}
                        />
                        <Slider
                            label="Kontras"
                            value={clip.contrast ?? 100}
                            min={0}
                            max={200}
                            step={1}
                            suffix="%"
                            onChange={(v) => live({ contrast: v })}
                            onCommit={commit}
                            onSet={(v) => set({ contrast: v })}
                        />
                        <Slider
                            label="Saturasi"
                            value={clip.saturation ?? 100}
                            min={0}
                            max={200}
                            step={1}
                            suffix="%"
                            onChange={(v) => live({ saturation: v })}
                            onCommit={commit}
                            onSet={(v) => set({ saturation: v })}
                        />
                        <p className="text-[11px] text-muted">
                            Warna sama persis di pratinjau dan hasil video.
                        </p>
                    </Section>
                </>
            ) : null}

            {tab === "latar" ? (
                <Section title="Warna latar">
                    <div className="space-y-2.5">
                        <label className="flex items-center justify-between gap-3 text-xs">
                            <span>Warna pertama</span>
                            <input
                                type="color"
                                className="h-7 w-12 cursor-pointer rounded-md border border-line-2 bg-panel-2 p-0.5"
                                value={clip.color ?? "#1f2a44"}
                                onChange={(e) =>
                                    live({ color: e.target.value })
                                }
                                onBlur={commit}
                            />
                        </label>
                        <label className="flex items-center justify-between gap-3 text-xs">
                            <span>Warna kedua</span>
                            <input
                                type="color"
                                className="h-7 w-12 cursor-pointer rounded-md border border-line-2 bg-panel-2 p-0.5"
                                value={clip.color2 ?? "#0b1020"}
                                onChange={(e) =>
                                    live({ color2: e.target.value })
                                }
                                onBlur={commit}
                            />
                        </label>
                        <p className="text-[11px] text-muted">
                            Gradasi berputar pelan dengan cahaya lembut, jadi
                            latar tidak terlihat diam.
                        </p>
                    </div>
                </Section>
            ) : null}

            {tab === "animasi" ? (
                <>
                    <Section title="Gerakan selama tampil">
                        <Choices
                            options={
                                Object.entries(MOTION_LABEL) as [
                                    Motion,
                                    string,
                                ][]
                            }
                            value={clip.motion ?? "none"}
                            onPick={(v) => set({ motion: v })}
                        />
                    </Section>
                    {clip.kind === "text" ? (
                        <Section title="Cara teks muncul">
                            <Choices
                                options={REVEALS}
                                value={clip.reveal ?? "all"}
                                onPick={(v) => set({ reveal: v })}
                            />
                            {clip.reveal === "word" ? (
                                <div className="mt-2.5">
                                    <label className="flex items-center justify-between gap-3 text-xs">
                                        <span>Warna kata terbaru</span>
                                        <input
                                            type="color"
                                            className="h-7 w-12 cursor-pointer rounded-md border border-line-2 bg-panel-2 p-0.5"
                                            value={clip.color2 ?? "#ffd54a"}
                                            onChange={(e) =>
                                                live({ color2: e.target.value })
                                            }
                                            onBlur={commit}
                                        />
                                    </label>
                                </div>
                            ) : null}
                        </Section>
                    ) : null}
                    <Section title="Animasi masuk">
                        <Choices
                            options={anims}
                            value={clip.animIn}
                            onPick={(v) => set({ animIn: v })}
                        />
                    </Section>
                    <Section title="Animasi keluar">
                        <Choices
                            options={anims}
                            value={clip.animOut}
                            onPick={(v) => set({ animOut: v })}
                        />
                    </Section>
                    {joinable ? (
                        <Section title="Transisi dari klip sebelumnya">
                            {joined ? (
                                <>
                                    <Choices
                                        options={
                                            Object.entries(
                                                TRANSITION_LABEL,
                                            ) as [Transition, string][]
                                        }
                                        value={clip.transition ?? "none"}
                                        onPick={(v) => set({ transition: v })}
                                    />
                                    {clip.transition &&
                                    clip.transition !== "none" ? (
                                        <Slider
                                            label="Lama transisi"
                                            value={transitionLength(clip)}
                                            min={0.2}
                                            max={Math.max(
                                                0.2,
                                                Math.min(2, clip.duration),
                                            )}
                                            step={0.1}
                                            digits={1}
                                            suffix="s"
                                            onChange={(v) =>
                                                live({ transitionDuration: v })
                                            }
                                            onCommit={commit}
                                            onSet={(v) =>
                                                set({ transitionDuration: v })
                                            }
                                        />
                                    ) : null}
                                    {onTransitionAll ? (
                                        <button
                                            type="button"
                                            className={`${btnSecondary} w-full py-2`}
                                            onClick={() =>
                                                onTransitionAll(
                                                    clip.transition ?? "none",
                                                    transitionLength(clip),
                                                )
                                            }
                                        >
                                            Pakai di semua sambungan lapisan ini
                                        </button>
                                    ) : null}
                                </>
                            ) : (
                                <p className="text-xs leading-relaxed text-muted">
                                    Tempelkan klip ini tepat di belakang video
                                    atau foto lain di lapisan yang sama untuk
                                    memakai transisi.
                                </p>
                            )}
                        </Section>
                    ) : null}
                </>
            ) : null}

            {tab === "suara" ? (
                <>
                    <Section title="Volume">
                        <Slider
                            label="Volume"
                            value={Math.min(1, clip.volume)}
                            min={0}
                            max={1}
                            step={0.01}
                            unit={100}
                            suffix="%"
                            onChange={(v) => live({ volume: v })}
                            onCommit={commit}
                            onSet={(v) => set({ volume: v })}
                        />
                        <Slider
                            label="Muncul perlahan"
                            value={clip.fadeIn ?? 0}
                            min={0}
                            max={3}
                            step={0.1}
                            digits={1}
                            suffix="s"
                            onChange={(v) => live({ fadeIn: v })}
                            onCommit={commit}
                            onSet={(v) => set({ fadeIn: v })}
                        />
                        <Slider
                            label="Hilang perlahan"
                            value={clip.fadeOut ?? 0}
                            min={0}
                            max={3}
                            step={0.1}
                            digits={1}
                            suffix="s"
                            onChange={(v) => live({ fadeOut: v })}
                            onCommit={commit}
                            onSet={(v) => set({ fadeOut: v })}
                        />
                    </Section>
                    {onCutSilence || onDuck ? (
                        <Section title="Bantuan otomatis, tanpa token AI">
                            {analyzing ? (
                                <p role="status" className="text-xs text-brand">
                                    {analyzing}...
                                </p>
                            ) : null}
                            {onCutSilence ? (
                                <div>
                                    <button
                                        type="button"
                                        disabled={!!analyzing}
                                        onClick={onCutSilence}
                                        className={`${btnSecondary} w-full py-2`}
                                    >
                                        Potong jeda diam
                                    </button>
                                    <p className="mt-1.5 text-[11px] leading-relaxed text-muted">
                                        Bagian sunyi lebih dari 0,6 detik
                                        dibuang dan sisanya dirapatkan.
                                    </p>
                                </div>
                            ) : null}
                            {clip.kind === "audio" && onDuck ? (
                                clip.duck?.length ? (
                                    <div className="space-y-3">
                                        <Slider
                                            label="Volume musik saat ada suara"
                                            value={clip.duckLevel ?? 0.25}
                                            min={0}
                                            max={0.8}
                                            step={0.05}
                                            unit={100}
                                            suffix="%"
                                            onChange={(v) =>
                                                live({ duckLevel: v })
                                            }
                                            onCommit={commit}
                                            onSet={(v) => set({ duckLevel: v })}
                                        />
                                        <div className="flex gap-2">
                                            <button
                                                type="button"
                                                disabled={!!analyzing}
                                                onClick={() => onDuck(false)}
                                                className={`${btnSecondary} flex-1`}
                                            >
                                                Hitung ulang
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => onDuck(true)}
                                                className={`${btnSecondary} flex-1`}
                                            >
                                                Matikan
                                            </button>
                                        </div>
                                        <p className="text-[11px] leading-relaxed text-muted">
                                            Musik mengecil di {clip.duck.length}{" "}
                                            bagian. Tekan Hitung ulang setelah
                                            menggeser narasi atau video.
                                        </p>
                                    </div>
                                ) : (
                                    <button
                                        type="button"
                                        disabled={!!analyzing}
                                        onClick={() => onDuck(false)}
                                        className={`${btnSecondary} w-full py-2`}
                                    >
                                        Kecilkan musik saat ada orang bicara
                                    </button>
                                )
                            ) : null}
                        </Section>
                    ) : null}
                </>
            ) : null}

            {tab === "suara" && clip.kind === "audio" && onBeats ? (
                <Section
                    title="Ketukan musik"
                    action={
                        clip.beats?.length ? (
                            <button
                                type="button"
                                className="text-[11px] text-muted hover:text-white"
                                onClick={() => onBeats(true)}
                            >
                                Hapus tanda
                            </button>
                        ) : undefined
                    }
                >
                    <button
                        type="button"
                        className={`${btnSecondary} w-full py-2`}
                        disabled={!!analyzing}
                        onClick={() => onBeats(false)}
                    >
                        {analyzing === "Mencari ketukan musik"
                            ? "Mencari ketukan…"
                            : clip.beats?.length
                              ? "Cari ulang ketukan"
                              : "Tandai ketukan otomatis"}
                    </button>
                    {clip.beats?.length && onAlignBeats ? (
                        <button
                            type="button"
                            className={`${btnSecondary} mt-2 w-full py-2`}
                            onClick={onAlignBeats}
                        >
                            Potong foto dan video pas ketukan
                        </button>
                    ) : null}
                    <p className="mt-2 text-[11px] leading-relaxed text-muted">
                        {clip.beats?.length
                            ? `${clip.beats.length} tanda ketukan kuning di timeline. Klip yang digeser menempel ke tanda ini.`
                            : "Ketukan dicari dari suara musik di laptop ini, tanpa AI dan tanpa token. Klip lalu bisa menempel pas di ketukan."}
                    </p>
                </Section>
            ) : null}

            {tab === "kecepatan" ? (
                <Section title="Kecepatan putar">
                    <div className="flex gap-1">
                        {SPEED_PRESETS.map((v) => (
                            <button
                                key={v}
                                type="button"
                                aria-pressed={Math.abs(speed - v) < 0.001}
                                onClick={() => onSpeed(v, true)}
                                className={`flex-1 rounded-md border py-1.5 text-xs tabular-nums ${Math.abs(speed - v) < 0.001 ? "border-brand bg-brand/12 text-white" : "border-line-2 bg-panel-2 text-muted hover:text-white"}`}
                            >
                                {v}x
                            </button>
                        ))}
                    </div>
                    <Slider
                        label="Kecepatan"
                        value={speed}
                        min={SPEED_MIN}
                        max={SPEED_MAX}
                        step={0.05}
                        digits={2}
                        suffix="x"
                        onChange={(v) => onSpeed(v, false)}
                        onCommit={commit}
                        onSet={(v) => onSpeed(v, true)}
                    />
                    <p className="text-[11px] leading-relaxed text-muted">
                        Panjang klip menyesuaikan dan klip sesudahnya ikut
                        bergeser. Nada suara ikut naik atau turun, sama dengan
                        hasil video.
                    </p>
                </Section>
            ) : null}
        </fieldset>
    );
}
