import { router } from "@inertiajs/react";
import { Camera, ImageUp, LoaderCircle, Trash2 } from "lucide-react";
import { useState } from "react";
import { btn } from "@/components/ui";

const MAX_REFERENCES = 8;

/**
 * Kelola foto patokan pintu kantor dan depan ruko, maksimal 8. AI membandingkan foto absen
 * masuk dengan semua foto ini; foto yang beda tempat ditolak walau tulisannya
 * mirip.
 */
export function ReferenceManager({
    locationId,
    name,
    references,
}: {
    locationId: number;
    name: string;
    references: { index: number; url: string }[];
}) {
    const [busy, setBusy] = useState(false);
    const full = references.length >= MAX_REFERENCES;

    const upload = (file: File | undefined) => {
        if (!file || full) {
            return;
        }
        setBusy(true);
        router.post(
            `/absensi/kontrol/lokasi/${locationId}/patokan`,
            { photo: file },
            {
                forceFormData: true,
                preserveScroll: true,
                onFinish: () => setBusy(false),
            },
        );
    };

    const remove = (index: number) => {
        if (!window.confirm(`Hapus foto patokan ke-${index + 1}?`)) {
            return;
        }
        setBusy(true);
        router.delete(
            `/absensi/kontrol/lokasi/${locationId}/patokan/${index}`,
            {
                preserveScroll: true,
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <div className="w-full rounded-lg border border-dashed border-border-subtle bg-surface-muted/40 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-[12.5px] font-semibold text-text-primary">
                    Foto patokan untuk AI{" "}
                    <span className="font-normal text-text-muted tabular-nums">
                        {references.length}/{MAX_REFERENCES}
                    </span>
                </p>
                {busy && (
                    <LoaderCircle
                        className="h-4 w-4 animate-spin text-text-muted"
                        aria-label="Menyimpan"
                    />
                )}
            </div>
            <p className="mt-0.5 text-[12px] leading-relaxed text-text-muted">
                Foto pintu atau papan tulisan {name} dari beberapa sudut,
                termasuk depan ruko bila dipakai sebagai pengenal kedua. Foto
                absen harus sama tempatnya dengan salah satu foto ini.
            </p>
            <div className="mt-2.5 grid grid-cols-4 gap-2 sm:max-w-md">
                {references.map((r) => (
                    <div key={r.index} className="group relative">
                        <a href={r.url} target="_blank" rel="noreferrer">
                            <img
                                src={r.url}
                                alt={`Foto patokan ${r.index + 1} ${name}`}
                                className="aspect-square w-full rounded-lg object-cover ring-1 ring-border-subtle"
                                loading="lazy"
                            />
                        </a>
                        <button
                            type="button"
                            disabled={busy}
                            onClick={() => remove(r.index)}
                            className="absolute top-1 right-1 inline-flex h-6 w-6 items-center justify-center rounded-md bg-white/90 text-danger shadow ring-1 ring-border-subtle hover:bg-white"
                            aria-label={`Hapus foto patokan ${r.index + 1}`}
                        >
                            <Trash2 className="h-3.5 w-3.5" />
                        </button>
                    </div>
                ))}
                {Array.from({
                    length: MAX_REFERENCES - references.length,
                }).map((_, i) => (
                    <div
                        key={`kosong-${i}`}
                        className="flex aspect-square w-full items-center justify-center rounded-lg border border-dashed border-border-subtle text-[10.5px] text-text-muted"
                    >
                        Kosong
                    </div>
                ))}
            </div>
            {!full && (
                <div className="mt-2.5 flex flex-wrap gap-2">
                    <label
                        className={`${btn.secondary} cursor-pointer ${busy ? "pointer-events-none opacity-60" : ""}`}
                    >
                        <Camera className="h-4 w-4" /> Potret pintu kantor
                        <input
                            type="file"
                            accept="image/*"
                            capture="environment"
                            className="sr-only"
                            onChange={(e) => {
                                upload(e.target.files?.[0]);
                                e.target.value = "";
                            }}
                        />
                    </label>
                    <label
                        className={`${btn.secondary} cursor-pointer ${busy ? "pointer-events-none opacity-60" : ""}`}
                    >
                        <ImageUp className="h-4 w-4" /> Pilih dari galeri
                        <input
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            className="sr-only"
                            onChange={(e) => {
                                upload(e.target.files?.[0]);
                                e.target.value = "";
                            }}
                        />
                    </label>
                </div>
            )}
        </div>
    );
}
