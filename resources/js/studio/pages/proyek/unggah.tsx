import { Head, Link } from "@inertiajs/react";
import {
    CheckCircle2,
    CircleAlert,
    Film,
    Image as ImageIcon,
    LoaderCircle,
    Music,
    Upload,
} from "lucide-react";
import { useRef, useState, type DragEvent } from "react";
import { MEDIA_MAX_BYTES, uploadMedia } from "@/studio/editor/media-sync";
import { formatBytes, kindOf, probe } from "@/studio/editor/storage";
import { uid, type AssetKind } from "@/studio/editor/types";

type Media = { id: string; name: string; kind: AssetKind; size: number };

type Row = {
    key: string;
    name: string;
    kind: AssetKind | null;
    size: number;
    pct: number;
    state: "antre" | "unggah" | "selesai" | "gagal";
    message?: string;
};

const ICONS = { video: Film, image: ImageIcon, audio: Music } as const;

/**
 * Tautan unggah: halaman sederhana yang bisa dibuka di browser mana pun, termasuk di HP.
 * File yang diseret ke sini langsung masuk ke Media proyek di server,
 * jadi Claude dan editor di laptop lain bisa langsung memakainya.
 */
export default function UploadPage({
    project,
    media,
    usedBytes,
    maxFileMb,
    maxProjectMb,
}: {
    project: { id: string; title: string; aspect: string };
    media: Media[];
    usedBytes: number;
    maxFileMb: number;
    maxProjectMb: number;
}) {
    const [rows, setRows] = useState<Row[]>([]);
    const [over, setOver] = useState(false);
    const [used, setUsed] = useState(usedBytes);
    const [saved, setSaved] = useState<Media[]>(media);
    const busy = useRef(false);
    const queue = useRef<{ key: string; file: File }[]>([]);
    const input = useRef<HTMLInputElement>(null);

    const patch = (key: string, p: Partial<Row>) =>
        setRows((rs) => rs.map((r) => (r.key === key ? { ...r, ...p } : r)));

    const run = async () => {
        if (busy.current) return;
        busy.current = true;
        try {
            while (queue.current.length) {
                const { key, file } = queue.current.shift()!;
                const kind = kindOf(file);
                if (!kind) {
                    patch(key, {
                        state: "gagal",
                        message: "Bukan video, foto, atau audio.",
                    });
                    continue;
                }
                if (file.size > MEDIA_MAX_BYTES) {
                    patch(key, {
                        state: "gagal",
                        message: `Lebih dari ${maxFileMb} MB.`,
                    });
                    continue;
                }
                patch(key, { state: "unggah" });
                try {
                    // Durasi dan ukuran gambar dibaca di sini, jadi Claude langsung tahu panjang videonya.
                    const asset = await probe(file, kind, uid()).catch(() => ({
                        id: uid(),
                        name: file.name,
                        kind,
                        duration: 0,
                        size: file.size,
                    }));
                    const done = await uploadMedia(project.id, asset, file, {
                        attach: true,
                        onProgress: (pct) => patch(key, { pct }),
                    });
                    patch(key, { state: "selesai", pct: 100 });
                    setUsed((u) => u + file.size);
                    setSaved((s) => [
                        ...s,
                        {
                            id: done.id,
                            name: done.name,
                            kind: done.kind,
                            size: done.size,
                        },
                    ]);
                } catch (e) {
                    patch(key, {
                        state: "gagal",
                        message:
                            e instanceof Error ? e.message : "Gagal diunggah.",
                    });
                }
            }
        } finally {
            busy.current = false;
        }
    };

    const add = (list: FileList | null) => {
        if (!list?.length) return;
        const files = Array.from(list);
        const added = files.map((f) => ({
            key: uid(),
            name: f.name,
            kind: kindOf(f),
            size: f.size,
            pct: 0,
            state: "antre" as const,
        }));
        setRows((rs) => [...rs, ...added]);
        files.forEach((file, i) =>
            queue.current.push({ key: added[i].key, file }),
        );
        void run();
    };

    const onDrop = (e: DragEvent) => {
        e.preventDefault();
        setOver(false);
        add(e.dataTransfer.files);
    };

    const working = rows.some(
        (r) => r.state === "antre" || r.state === "unggah",
    );
    const finished = rows.some((r) => r.state === "selesai");

    return (
        <div className="min-h-full bg-ink px-4 py-8 sm:py-12">
            <Head title={`Unggah media · ${project.title}`} />
            <div className="mx-auto max-w-xl">
                <p className="text-xs font-semibold tracking-wide text-brand uppercase">
                    Tautan unggah
                </p>
                <h1 className="mt-1 text-xl font-bold">{project.title}</h1>
                <p className="mt-2 text-sm leading-relaxed text-muted">
                    File yang diunggah di sini langsung masuk ke Media proyek di
                    server. Claude dan editor di browser lain bisa langsung
                    memakainya.
                </p>

                <div
                    onDragOver={(e) => {
                        e.preventDefault();
                        setOver(true);
                    }}
                    onDragLeave={() => setOver(false)}
                    onDrop={onDrop}
                    className={`mt-6 rounded-2xl border-2 border-dashed p-8 text-center transition-colors ${over ? "border-brand bg-brand/10" : "border-line-2 bg-panel"}`}
                >
                    <Upload className="mx-auto h-8 w-8 text-brand" />
                    <p className="mt-3 font-semibold">
                        Seret video, foto, atau musik ke sini
                    </p>
                    <p className="mt-1 text-xs text-muted">
                        Maksimal {maxFileMb} MB per file. Terpakai{" "}
                        {formatBytes(used)} dari {maxProjectMb} MB.
                    </p>
                    <button
                        type="button"
                        onClick={() => input.current?.click()}
                        className="mt-4 inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-navy hover:bg-brand-hover"
                    >
                        Pilih file
                    </button>
                    <input
                        ref={input}
                        type="file"
                        multiple
                        accept="video/*,image/*,audio/*"
                        className="hidden"
                        aria-label="Pilih file media"
                        onChange={(e) => {
                            add(e.target.files);
                            e.target.value = "";
                        }}
                    />
                </div>

                {rows.length > 0 ? (
                    <ul className="mt-5 space-y-2" aria-live="polite">
                        {rows.map((r) => {
                            const Icon = r.kind ? ICONS[r.kind] : Film;
                            return (
                                <li
                                    key={r.key}
                                    className="rounded-lg border border-line bg-panel p-3 text-sm"
                                >
                                    <div className="flex items-center gap-2">
                                        <Icon className="h-4 w-4 shrink-0 text-muted" />
                                        <span className="min-w-0 flex-1 truncate">
                                            {r.name}
                                        </span>
                                        <span className="shrink-0 text-xs text-muted">
                                            {formatBytes(r.size)}
                                        </span>
                                        {r.state === "selesai" ? (
                                            <CheckCircle2 className="h-4 w-4 shrink-0 text-emerald-400" />
                                        ) : r.state === "gagal" ? (
                                            <CircleAlert className="h-4 w-4 shrink-0 text-red-400" />
                                        ) : (
                                            <LoaderCircle className="h-4 w-4 shrink-0 animate-spin text-muted" />
                                        )}
                                    </div>
                                    {r.state === "unggah" ||
                                    r.state === "antre" ? (
                                        <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-panel-3">
                                            <div
                                                className="h-full rounded-full bg-brand transition-all"
                                                style={{ width: `${r.pct}%` }}
                                            />
                                        </div>
                                    ) : null}
                                    {r.message ? (
                                        <p className="mt-1.5 text-xs text-red-300">
                                            {r.message}
                                        </p>
                                    ) : null}
                                </li>
                            );
                        })}
                    </ul>
                ) : null}

                {working ? (
                    <p className="mt-4 text-xs text-amber-200">
                        Jangan tutup halaman ini sampai semua file selesai.
                    </p>
                ) : finished ? (
                    <div className="mt-5 rounded-lg border border-emerald-500/40 bg-emerald-500/10 p-3 text-sm text-emerald-100">
                        Selesai. Kembali ke Claude dan bilang "sudah", atau buka
                        editornya.
                    </div>
                ) : null}

                <div className="mt-6 flex flex-wrap items-center gap-3 text-sm">
                    <Link
                        href={`/studio/proyek/${project.id}`}
                        className="rounded-lg border border-line-2 px-4 py-2 hover:bg-panel-3"
                    >
                        Buka editor
                    </Link>
                    <span className="text-xs text-muted">
                        {saved.length} media tersimpan di server
                    </span>
                </div>
            </div>
        </div>
    );
}
