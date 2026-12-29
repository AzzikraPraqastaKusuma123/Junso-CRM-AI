import { CheckCircle2, CircleDashed, ScanSearch, XCircle } from "lucide-react";
import type { RecordView } from "@/components/attendance/types";

function norm(t: string): string[] {
    return t
        .toUpperCase()
        .replace(/[^A-Z0-9]+/g, " ")
        .trim()
        .split(/\s+/)
        .filter(Boolean);
}

/** Tulisan yang dibaca AI, kata yang cocok dengan tulisan wajib ditandai hijau. */
function HighlightedText({
    required,
    read,
}: {
    required: string;
    read: string;
}) {
    const need = new Set(norm(required));
    return (
        <span className="break-words">
            {read.split(/(\s+)/).map((part, i) => {
                const w = norm(part)[0];
                if (!w) return <span key={i}>{part}</span>;
                return (
                    <mark
                        key={i}
                        className={`rounded px-0.5 ${need.has(w) ? "bg-emerald-100 text-emerald-900" : "bg-transparent text-text-secondary"}`}
                    >
                        {part}
                    </mark>
                );
            })}
        </span>
    );
}

function Check({
    ok,
    label,
    note,
}: {
    ok: boolean | null;
    label: string;
    note?: string;
}) {
    const Icon = ok === null ? CircleDashed : ok ? CheckCircle2 : XCircle;
    return (
        <li className="flex items-start gap-2 text-[12.5px]">
            <Icon
                className={`mt-0.5 h-4 w-4 shrink-0 ${ok === null ? "text-text-muted" : ok ? "text-emerald-600" : "text-rose-600"}`}
            />
            <span>
                <span className="font-medium text-text-primary">{label}</span>
                {note && <span className="text-text-muted"> · {note}</span>}
            </span>
        </li>
    );
}

/**
 * Bukti AI untuk Owner: foto absen bersebelahan dengan foto patokan kantor, tulisan yang terbaca,
 * dan tiga syarat 100%: lokasi di dalam radius, tulisan persis, dan foto sama dengan patokan.
 */
export function EvidenceCompare({
    record,
    onPhoto,
}: {
    record: RecordView;
    onPhoto: (src: string) => void;
}) {
    if (!record.photo_in && record.references.length === 0) return null;
    const aiOff = !record.ai_status || record.ai_status === "manual_fallback";
    const inZone = record.zone === "in";
    const textOk = record.ai_text_match;
    const photoOk = record.ai_photo_match;

    return (
        <details className="group rounded-[10px] border border-border-subtle bg-surface-muted/30">
            <summary className="flex cursor-pointer list-none items-center gap-2 px-3 py-2 text-[12.5px] font-medium text-navy">
                <ScanSearch className="h-4 w-4" /> Bukti AI: bandingkan dengan
                foto patokan
            </summary>
            <div className="space-y-3 border-t border-border-subtle p-3">
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                    {record.photo_in && (
                        <figure className="col-span-2 sm:col-span-2">
                            <button
                                type="button"
                                onClick={() => onPhoto(record.photo_in!)}
                                className="block w-full overflow-hidden rounded-lg ring-2 ring-navy"
                                aria-label="Perbesar foto absen"
                            >
                                <img
                                    src={record.photo_in}
                                    alt="Foto absen"
                                    className="aspect-[3/4] w-full object-cover"
                                    loading="lazy"
                                />
                            </button>
                            <figcaption className="mt-1 text-center text-[11px] font-semibold text-navy">
                                Foto absen{" "}
                                {record.check_in
                                    ? `${record.check_in.slice(0, 5)} WIB`
                                    : ""}
                            </figcaption>
                        </figure>
                    )}
                    {record.references.map((src, i) => (
                        <figure key={src}>
                            <button
                                type="button"
                                onClick={() => onPhoto(src)}
                                className="block w-full overflow-hidden rounded-lg ring-1 ring-border-subtle"
                                aria-label={`Perbesar foto patokan ${i + 1}`}
                            >
                                <img
                                    src={src}
                                    alt={`Foto patokan ${i + 1}`}
                                    className="aspect-[3/4] w-full object-cover"
                                    loading="lazy"
                                />
                            </button>
                            <figcaption className="mt-1 text-center text-[11px] text-text-muted">
                                Patokan {i + 1}
                            </figcaption>
                        </figure>
                    ))}
                </div>
                {record.references.length === 0 && (
                    <p className="text-[12px] text-amber-800">
                        Foto patokan kantor belum dipasang Administrator, jadi
                        foto hanya dinilai dari tulisan.
                    </p>
                )}
                <ul className="space-y-1.5">
                    <Check
                        ok={record.mode === "office" ? inZone : null}
                        label="Lokasi di dalam radius kantor, 60%"
                        note={
                            record.distance !== null
                                ? `${record.distance.toLocaleString("id-ID")} m dari kantor`
                                : undefined
                        }
                    />
                    <Check
                        ok={aiOff ? null : textOk}
                        label={
                            record.ai_marker_used === "kedua"
                                ? `Tanda depan ruko terbaca persis: ${Object.values(record.ai_alt_found ?? {}).filter(Boolean).length} dari ${Object.keys(record.ai_alt_found ?? {}).length}, minimal ${record.ai_alt_min ?? 2}`
                                : `Tulisan "${record.ai_text_required ?? "kantor"}" terbaca persis`
                        }
                        note={
                            aiOff
                                ? "AI foto belum aktif"
                                : record.ai_strict
                                  ? "mode presisi"
                                  : undefined
                        }
                    />
                    <Check
                        ok={
                            aiOff || record.references.length === 0
                                ? null
                                : photoOk
                        }
                        label="Foto sama dengan foto patokan"
                        note={
                            record.ai_score !== null &&
                            record.ai_photo_min !== null
                                ? `skor ${record.ai_score}, batas ${record.ai_photo_min}`
                                : undefined
                        }
                    />
                </ul>
                {record.ai_text_read && record.ai_text_required && (
                    <p className="rounded-lg bg-surface px-3 py-2 text-[12.5px] ring-1 ring-border-subtle">
                        <span className="text-text-muted">Terbaca AI: </span>
                        <HighlightedText
                            required={record.ai_text_required}
                            read={record.ai_text_read}
                        />
                    </p>
                )}
                {record.ai_summary && !aiOff && (
                    <p className="text-[12px] text-text-muted">
                        Catatan AI: {record.ai_summary}
                    </p>
                )}
            </div>
        </details>
    );
}
