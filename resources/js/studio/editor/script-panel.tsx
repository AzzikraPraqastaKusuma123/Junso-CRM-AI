import {
    Camera,
    CheckCircle2,
    Clapperboard,
    Megaphone,
    Mic,
    RotateCcw,
    Sparkles,
    Type,
} from "lucide-react";
import type { Asset, ProjectMeta } from "./types";
import { formatTime } from "./types";

/**
 * Panel Skrip: daftar shot dari Tim AI Marketing. Setiap adegan menjelaskan apa yang direkam,
 * apa yang diucapkan, dan teks layarnya. Klik adegan untuk lompat ke waktunya.
 * Setiap adegan bisa langsung diisi video mentah atau foto, dan klipnya terpasang tepat di waktu adegan.
 */
export default function ScriptPanel({
    meta,
    time,
    onSeek,
    readOnly = false,
    assets = [],
    filled,
    onFill,
    rebuilding = false,
    onRebuild,
    backupAt = null,
    onRestore,
}: {
    meta: ProjectMeta;
    time: number;
    onSeek: (t: number) => void;
    readOnly?: boolean;
    assets?: Asset[];
    filled?: Set<number>;
    onFill?: (index: number, source: File | string) => void;
    rebuilding?: boolean;
    /** Susun ulang skrip jadi slide teks bergerak. Tidak menggambar tokoh kartun. */
    onRebuild?: () => void;
    /** Waktu cadangan susunan sebelum disusun ulang. */
    backupAt?: string | null;
    onRestore?: () => void;
}) {
    const visuals = assets.filter((a) => a.kind !== "audio");
    const done = filled?.size ?? 0;
    return (
        <div className="min-h-0 flex-1 space-y-2 overflow-auto p-3 text-xs leading-relaxed">
            <div className="rounded-lg bg-panel-2 p-3">
                <p className="font-semibold">
                    {meta.judul ||
                        (meta.source === "claude"
                            ? "Skrip dari Claude"
                            : "Skrip Tim AI")}
                </p>
                {meta.source === "claude" ? (
                    <p className="mt-0.5 text-[11px] text-brand">
                        Ditulis Claude lewat connector
                    </p>
                ) : null}
                <p className="mt-0.5 text-muted">
                    {meta.platform}
                    {meta.product ? ` · ${meta.product.name}` : ""}
                </p>
                {meta.hook ? (
                    <p className="mt-1.5">
                        <span className="text-muted">Hook: </span>
                        {meta.hook}
                    </p>
                ) : null}
                {onRebuild && !readOnly ? (
                    <button
                        type="button"
                        onClick={onRebuild}
                        disabled={rebuilding}
                        className="mt-2.5 inline-flex w-full items-center justify-center gap-1.5 rounded-md bg-brand px-2 py-1.5 text-[11px] font-semibold text-black hover:brightness-110 disabled:opacity-60"
                    >
                        <Sparkles className="h-3.5 w-3.5" />
                        {rebuilding
                            ? "Menyusun…"
                            : "Susun ulang jadi slide teks"}
                    </button>
                ) : null}
                {onRebuild && !readOnly ? (
                    <p className="mt-1.5 text-[11px] text-muted">
                        Membuat slide teks, latar warna, dan foto produk dari
                        skrip. Tidak menggambar tokoh kartun.
                    </p>
                ) : null}
                {onRestore && backupAt && !readOnly ? (
                    <button
                        type="button"
                        onClick={onRestore}
                        disabled={rebuilding}
                        className="mt-2 inline-flex w-full items-center justify-center gap-1.5 rounded-md border border-line-2 px-2 py-1.5 text-[11px] hover:bg-panel-3 disabled:opacity-60"
                    >
                        <RotateCcw className="h-3.5 w-3.5" />
                        Pulihkan susunan {backupAt}
                    </button>
                ) : null}
            </div>
            <p className="py-1 text-[11px] text-muted">
                {meta.raw_video
                    ? "Video mentah dari Tim AI sudah di timeline. Potong sesuai adegan di bawah, atau isi adegan dengan rekaman lain."
                    : "Rekam sesuai daftar shot, lalu klik Isi dengan video di tiap adegan. Klipnya langsung terpasang di waktu adegan itu."}
            </p>
            {onFill && meta.adegan.length > 0 ? (
                <div className="flex items-center gap-2 rounded-lg bg-panel-2 px-3 py-2 text-[11px]">
                    <div className="h-1.5 flex-1 overflow-hidden rounded-full bg-panel-3">
                        <div
                            className="h-full rounded-full bg-brand transition-all"
                            style={{
                                width: `${(done / meta.adegan.length) * 100}%`,
                            }}
                        />
                    </div>
                    <span className="shrink-0 text-muted">
                        {done} dari {meta.adegan.length} adegan terisi
                    </span>
                </div>
            ) : null}
            {meta.adegan.map((s, i) => {
                const active = time >= s.start && time < s.end;
                const isFilled = filled?.has(i) ?? false;
                return (
                    <div
                        key={i}
                        className={`rounded-lg border transition-colors ${active ? "border-brand bg-brand/10" : "border-line hover:border-line-2"}`}
                    >
                        <button
                            onClick={() => onSeek(s.start)}
                            className="block w-full p-3 pb-2 text-left"
                        >
                            <p className="flex items-center justify-between font-semibold">
                                <span className="flex items-center gap-1.5">
                                    Adegan {i + 1}
                                    {isFilled ? (
                                        <CheckCircle2
                                            className="h-3.5 w-3.5 text-emerald-400"
                                            aria-label="Sudah terisi"
                                        />
                                    ) : null}
                                </span>
                                <span className="font-normal text-muted">
                                    {formatTime(s.start)} sampai{" "}
                                    {formatTime(s.end)}
                                </span>
                            </p>
                            {s.visual ? (
                                <p className="mt-1 flex gap-1.5">
                                    <Camera className="mt-0.5 h-3.5 w-3.5 shrink-0 text-sky-300" />
                                    <span>{s.visual}</span>
                                </p>
                            ) : null}
                            {s.naskah ? (
                                <p className="mt-1 flex gap-1.5">
                                    <Mic className="mt-0.5 h-3.5 w-3.5 shrink-0 text-emerald-300" />
                                    <span>{s.naskah}</span>
                                </p>
                            ) : null}
                            {s.teks_layar ? (
                                <p className="mt-1 flex gap-1.5">
                                    <Type className="mt-0.5 h-3.5 w-3.5 shrink-0 text-brand" />
                                    <span>{s.teks_layar}</span>
                                </p>
                            ) : null}
                        </button>
                        {onFill && !readOnly ? (
                            <div className="flex items-center gap-2 px-3 pb-3">
                                <label className="inline-flex cursor-pointer items-center gap-1.5 rounded-md border border-line-2 px-2 py-1 text-[11px] font-medium hover:border-brand focus-within:outline-2 focus-within:outline-brand">
                                    <Clapperboard className="h-3.5 w-3.5 text-brand" />
                                    {isFilled
                                        ? "Ganti video"
                                        : "Isi dengan video"}
                                    <input
                                        type="file"
                                        accept="video/*,image/*"
                                        className="sr-only"
                                        onChange={(e) => {
                                            const file = e.target.files?.[0];
                                            e.target.value = "";
                                            if (file) onFill(i, file);
                                        }}
                                    />
                                </label>
                                {visuals.length > 0 ? (
                                    <select
                                        value=""
                                        aria-label={`Pilih media untuk adegan ${i + 1}`}
                                        onChange={(e) => {
                                            if (e.target.value)
                                                onFill(i, e.target.value);
                                        }}
                                        className="min-w-0 flex-1 rounded-md border border-line-2 bg-panel-2 px-1.5 py-1 text-[11px] text-muted outline-none focus:border-brand"
                                    >
                                        <option value="">
                                            atau pilih dari Media
                                        </option>
                                        {visuals.map((a) => (
                                            <option key={a.id} value={a.id}>
                                                {a.name}
                                            </option>
                                        ))}
                                    </select>
                                ) : null}
                            </div>
                        ) : null}
                    </div>
                );
            })}
            {meta.cta ? (
                <div className="flex gap-1.5 rounded-lg border border-line p-3">
                    <Megaphone className="mt-0.5 h-3.5 w-3.5 shrink-0 text-brand" />
                    <span>
                        <span className="text-muted">Ajakan penutup: </span>
                        {meta.cta}
                    </span>
                </div>
            ) : null}
        </div>
    );
}
