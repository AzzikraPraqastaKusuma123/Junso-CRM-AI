import { router, useForm } from "@inertiajs/react";
import {
    Check,
    Clock,
    ShieldCheck,
    Smartphone,
    UserRound,
    X,
} from "lucide-react";
import { useState } from "react";
import type {
    CheckoutFixCandidate,
    CheckoutFixPending,
    ControlSettings,
    RecordView,
    SecurityPerson,
} from "@/components/attendance/types";
import { field, label } from "@/components/agents/agent-shell";
import { SectionCard, btn } from "@/components/ui";

const dot = (hm: string) => hm.replace(":", ".");

/** Kartu karyawan: ajukan jam pulang untuk hari yang lupa absen pulang, paling lama 3 hari ke belakang. */
export function CheckoutFixCard({ items }: { items: CheckoutFixCandidate[] }) {
    if (items.length === 0) return null;
    return (
        <SectionCard
            title="Lupa absen pulang"
            subtitle="Ajukan jam pulang sebenarnya beserta alasan untuk ditinjau Owner."
        >
            <ul className="space-y-3">
                {items.map((item) => (
                    <CheckoutFixRow key={item.record_id} item={item} />
                ))}
            </ul>
        </SectionCard>
    );
}

function CheckoutFixRow({ item }: { item: CheckoutFixCandidate }) {
    const form = useForm({
        record_id: item.record_id,
        check_out: item.schedule_end,
        reason: "",
    });
    const pending = item.request?.status === "pending";
    const rejected = item.request?.status === "rejected";
    const tooShort = form.data.reason.trim().length < 5;
    const beforeIn =
        form.data.check_out !== "" && form.data.check_out <= item.check_in;

    return (
        <li className="rounded-[10px] border border-amber-200 bg-amber-50/50 p-3.5">
            <p className="flex flex-wrap items-center gap-x-2 text-[14px] font-semibold text-text-primary">
                <Clock className="h-4 w-4 shrink-0 text-amber-700" />
                {item.date_label}
            </p>
            <p className="mt-0.5 text-[13px] text-text-secondary">
                Masuk {dot(item.check_in)} WIB, belum absen pulang.
            </p>
            {pending ? (
                <p className="mt-2 rounded-lg bg-sky-50 px-3 py-2 text-[13px] text-sky-800">
                    Menunggu Owner: jam pulang {dot(item.request!.time)} WIB.
                </p>
            ) : (
                <form
                    className="mt-3 space-y-2.5"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post("/absensi/jam-pulang", {
                            preserveScroll: true,
                        });
                    }}
                >
                    {rejected && (
                        <p className="rounded-lg bg-rose-50 px-3 py-2 text-[12.5px] text-rose-700">
                            Pengajuan sebelumnya ditolak
                            {item.request?.note
                                ? `: ${item.request.note}`
                                : "."}{" "}
                            Boleh ajukan lagi.
                        </p>
                    )}
                    <div className="grid gap-2.5 sm:grid-cols-[10rem_1fr]">
                        <div>
                            <label
                                className={label}
                                htmlFor={`fix-time-${item.record_id}`}
                            >
                                Jam pulang
                            </label>
                            <input
                                id={`fix-time-${item.record_id}`}
                                type="time"
                                className={field}
                                value={form.data.check_out}
                                onChange={(e) =>
                                    form.setData("check_out", e.target.value)
                                }
                            />
                        </div>
                        <div>
                            <label
                                className={label}
                                htmlFor={`fix-reason-${item.record_id}`}
                            >
                                Alasan
                            </label>
                            <input
                                id={`fix-reason-${item.record_id}`}
                                className={field}
                                maxLength={500}
                                placeholder="Misalnya HP mati saat jam pulang"
                                value={form.data.reason}
                                onChange={(e) =>
                                    form.setData("reason", e.target.value)
                                }
                            />
                        </div>
                    </div>
                    {(form.errors.check_out || form.errors.reason) && (
                        <p className="text-[12.5px] text-danger">
                            {form.errors.check_out ?? form.errors.reason}
                        </p>
                    )}
                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="submit"
                            className={btn.primary}
                            disabled={
                                form.processing ||
                                tooShort ||
                                beforeIn ||
                                form.data.check_out === ""
                            }
                        >
                            {form.processing
                                ? "Mengirim..."
                                : "Ajukan jam pulang"}
                        </button>
                        {beforeIn ? (
                            <span className="text-[12.5px] text-danger">
                                Jam pulang harus setelah jam masuk{" "}
                                {dot(item.check_in)}.
                            </span>
                        ) : (
                            tooShort && (
                                <span className="text-[12.5px] text-text-muted">
                                    Tulis alasan minimal 5 huruf
                                </span>
                            )
                        )}
                    </div>
                </form>
            )}
        </li>
    );
}

function Decide({ url }: { url: string }) {
    const [note, setNote] = useState("");
    const [busy, setBusy] = useState(false);
    const decide = (decision: "approve" | "reject") => {
        setBusy(true);
        router.post(
            url,
            { decision, note: note.trim() || null },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };
    return (
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
            <input
                className={`${field} sm:max-w-xs`}
                placeholder="Catatan, boleh kosong"
                value={note}
                maxLength={500}
                onChange={(e) => setNote(e.target.value)}
            />
            <div className="flex gap-2">
                <button
                    type="button"
                    className={btn.primary}
                    disabled={busy}
                    onClick={() => decide("approve")}
                >
                    <Check className="h-4 w-4" /> Setujui
                </button>
                <button
                    type="button"
                    className={btn.danger}
                    disabled={busy}
                    onClick={() => decide("reject")}
                >
                    <X className="h-4 w-4" /> Tolak
                </button>
            </div>
        </div>
    );
}

/** Antrean Owner: pengajuan jam pulang karena lupa absen pulang. */
export function CheckoutFixQueue({
    items,
    canDecide,
}: {
    items: CheckoutFixPending[];
    canDecide: boolean;
}) {
    if (items.length === 0) return null;
    return (
        <SectionCard
            title={`Pengajuan jam pulang (${items.length})`}
            subtitle="Pengajuan lupa absen pulang; jam pulang otomatis tersimpan setelah disetujui."
        >
            <ul className="space-y-4">
                {items.map((r) => (
                    <li
                        key={r.id}
                        className="rounded-[10px] border border-border-subtle p-3.5"
                    >
                        <p className="text-[14px] font-semibold text-text-primary">
                            {r.user} ·{" "}
                            <span className="font-normal text-text-secondary">
                                {r.date_label}
                            </span>
                        </p>
                        <p className="mt-1 text-[13px] text-text-secondary">
                            Masuk {r.check_in ?? "-"} WIB, mengajukan pulang{" "}
                            {r.check_out} WIB.
                        </p>
                        <p className="mt-1 text-[13px] text-text-secondary">
                            {r.reason}
                        </p>
                        {r.created_at && (
                            <p className="mt-0.5 text-[11.5px] text-text-muted">
                                Diajukan {r.created_at} WIB
                            </p>
                        )}
                        <div className="mt-3">
                            {canDecide ? (
                                <Decide
                                    url={`/absensi/jam-pulang/${r.id}/putuskan`}
                                />
                            ) : (
                                <p className="rounded-lg bg-sky-50 px-3 py-2 text-[12.5px] text-sky-800">
                                    Menunggu keputusan Owner.
                                </p>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
        </SectionCard>
    );
}

/** Di kartu Perlu review: hasil cek HP, wajah, dan gerakan, plus tombol daftarkan HP atau jadikan foto acuan. */
export function ReviewSecurityActions({
    record,
    canSecure,
}: {
    record: RecordView;
    canSecure: boolean;
}) {
    const [busy, setBusy] = useState(false);
    const lines: string[] = [];
    if (record.device_registered) {
        lines.push("HP ini sudah didaftarkan sebagai HP absen karyawan.");
    } else if (record.device_state === "new") {
        lines.push(
            `HP berbeda dari HP terdaftar${record.device_label ? `, absen dari ${record.device_label}` : ""}.`,
        );
    }
    if (record.device_shared_with && record.device_shared_with.length > 0) {
        lines.push(
            `HP yang sama juga dipakai ${record.device_shared_with.join(", ")}. Pastikan bukan titip absen sebelum menyetujui.`,
        );
    }
    if (record.face_set) {
        lines.push("Foto ini sudah dijadikan foto acuan wajah.");
    } else if (record.face_same === false) {
        lines.push("Wajah tidak sama dengan foto acuan.");
    }
    if (record.face_same === true) lines.push("Wajah sama dengan foto acuan.");
    if (record.challenge) {
        lines.push(
            `Gerakan "${record.challenge}" ${record.gesture_done === false ? "tidak terlihat" : record.gesture_done ? "terlihat" : "belum dicek"}.`,
        );
    }
    const canRegister =
        canSecure &&
        record.has_device &&
        !record.device_registered &&
        (record.device_state === "new" ||
            record.device_state === "missing" ||
            record.device_state === "shared");
    const canFace =
        canSecure &&
        !!record.photo_in &&
        !record.face_set &&
        record.face_same === false;
    if (lines.length === 0 && !canRegister && !canFace) return null;

    const act = (action: "register_device" | "set_face", ask: string) => {
        if (!window.confirm(ask)) return;
        setBusy(true);
        router.post(
            `/absensi/keamanan/absen/${record.id}`,
            { action },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return (
        <div className="space-y-2 rounded-lg border border-border-subtle bg-surface-muted/50 px-3 py-2.5">
            {lines.length > 0 && (
                <ul className="space-y-0.5 text-[12.5px] text-text-secondary">
                    {lines.map((l) => (
                        <li key={l} className="flex items-start gap-1.5">
                            <ShieldCheck className="mt-0.5 h-3.5 w-3.5 shrink-0 text-navy" />
                            <span>{l}</span>
                        </li>
                    ))}
                </ul>
            )}
            {(canRegister || canFace) && (
                <div className="flex flex-wrap gap-2">
                    {canRegister && (
                        <button
                            type="button"
                            className={btn.secondary}
                            disabled={busy}
                            onClick={() =>
                                act(
                                    "register_device",
                                    `Jadikan HP ini HP absen ${record.user ?? "karyawan"}? HP lama tidak dipakai lagi.`,
                                )
                            }
                        >
                            <Smartphone className="h-4 w-4" /> Daftarkan HP ini
                        </button>
                    )}
                    {canFace && (
                        <button
                            type="button"
                            className={btn.secondary}
                            disabled={busy}
                            onClick={() =>
                                act(
                                    "set_face",
                                    `Jadikan foto ini foto acuan wajah ${record.user ?? "karyawan"}? Pastikan wajah di foto memang ${record.user ?? "karyawan ini"}.`,
                                )
                            }
                        >
                            <UserRound className="h-4 w-4" /> Jadikan foto acuan
                            wajah
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

/** Kontrol: HP absen terdaftar dan foto acuan wajah per karyawan, bisa direset. */
export function SecurityPeopleCard({ people }: { people: SecurityPerson[] }) {
    const [busy, setBusy] = useState<string | null>(null);
    const act = (
        p: SecurityPerson,
        action: "reset_device" | "clear_face",
        ask: string,
    ) => {
        if (!window.confirm(ask)) return;
        setBusy(`${p.id}-${action}`);
        router.post(
            `/absensi/keamanan/akun/${p.id}`,
            { action },
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };
    return (
        <SectionCard
            title="HP absen dan foto acuan wajah"
            subtitle="Perangkat dan foto wajah acuan terdaftar otomatis. Reset bila karyawan ganti HP atau foto tidak sesuai."
        >
            {people.length === 0 ? (
                <p className="text-[13px] text-text-muted">
                    Belum ada karyawan wajib absen.
                </p>
            ) : (
                <ul className="divide-y divide-border-subtle">
                    {people.map((p) => (
                        <li
                            key={p.id}
                            className="flex flex-col gap-2.5 py-3 sm:flex-row sm:items-center"
                        >
                            <div className="flex min-w-0 flex-1 items-center gap-3">
                                {p.face_url ? (
                                    <img
                                        src={p.face_url}
                                        alt={`Foto acuan wajah ${p.name}`}
                                        className="h-12 w-12 shrink-0 rounded-lg object-cover ring-1 ring-border-subtle"
                                        loading="lazy"
                                    />
                                ) : (
                                    <span className="flex h-12 w-12 shrink-0 items-center justify-center rounded-lg bg-surface-muted text-text-muted ring-1 ring-border-subtle">
                                        <UserRound className="h-5 w-5" />
                                    </span>
                                )}
                                <div className="min-w-0">
                                    <p className="truncate text-[13.5px] font-medium text-text-primary">
                                        {p.name}
                                    </p>
                                    <p className="text-[12px] text-text-muted">
                                        HP:{" "}
                                        {p.device_label
                                            ? `${p.device_label}${p.device_at ? `, sejak ${p.device_at}` : ""}`
                                            : "belum terdaftar"}
                                    </p>
                                    <p className="text-[12px] text-text-muted">
                                        Foto acuan:{" "}
                                        {p.face_url
                                            ? `ada${p.face_at ? `, sejak ${p.face_at}` : ""}`
                                            : "belum ada"}
                                    </p>
                                </div>
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <button
                                    type="button"
                                    className={btn.secondary}
                                    disabled={!p.device_label || busy !== null}
                                    onClick={() =>
                                        act(
                                            p,
                                            "reset_device",
                                            `Reset HP absen ${p.name}? HP yang dipakai absen berikutnya otomatis terdaftar.`,
                                        )
                                    }
                                >
                                    <Smartphone className="h-4 w-4" /> Reset HP
                                </button>
                                <button
                                    type="button"
                                    className={btn.secondary}
                                    disabled={!p.face_url || busy !== null}
                                    onClick={() =>
                                        act(
                                            p,
                                            "clear_face",
                                            `Hapus foto acuan wajah ${p.name}? Absen kantor berikutnya yang sah menjadi foto acuan baru.`,
                                        )
                                    }
                                >
                                    <UserRound className="h-4 w-4" /> Hapus foto
                                    acuan
                                </button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </SectionCard>
    );
}

function Switch({
    checked,
    onChange,
    title,
    hint,
}: {
    checked: boolean;
    onChange: (v: boolean) => void;
    title: string;
    hint?: string;
}) {
    return (
        <label className="flex cursor-pointer items-start gap-3 rounded-lg border border-border-subtle px-3 py-2.5">
            <input
                type="checkbox"
                className="mt-0.5 h-4 w-4 accent-navy"
                checked={checked}
                onChange={(e) => onChange(e.target.checked)}
            />
            <span className="min-w-0">
                <span className="block text-[13.5px] font-medium text-text-primary">
                    {title}
                </span>
                {hint && (
                    <span className="block text-[12px] leading-relaxed text-text-muted">
                        {hint}
                    </span>
                )}
            </span>
        </label>
    );
}

function MinuteField({
    id,
    title,
    value,
    max,
    unit,
    hint,
    onChange,
}: {
    id: string;
    title: string;
    value: number;
    max: number;
    unit: string;
    hint: string;
    onChange: (v: number) => void;
}) {
    return (
        <div className="rounded-lg border border-border-subtle px-3 py-2.5">
            <label className={label} htmlFor={id}>
                {title}
            </label>
            <div className="flex items-center gap-2">
                <input
                    id={id}
                    type="number"
                    min={0}
                    max={max}
                    className={field}
                    value={value}
                    onChange={(e) =>
                        onChange(
                            Math.max(
                                0,
                                Math.min(max, Number(e.target.value) || 0),
                            ),
                        )
                    }
                />
                <span className="shrink-0 text-[13px] text-text-muted">
                    {unit}
                </span>
            </div>
            <p className="mt-1 text-[12px] leading-relaxed text-text-muted">
                {hint}
            </p>
        </div>
    );
}

/** Bagian aturan anti kecurangan di form Kontrol Absensi. Ikut tersimpan dengan tombol Simpan aturan. */
export function AntiFraudSettings({
    s,
    onChange,
}: {
    s: ControlSettings;
    onChange: (patch: Partial<ControlSettings>) => void;
}) {
    return (
        <SectionCard
            title="Anti titip absen dan lokasi palsu"
            subtitle="Aturan anti titip absen, foto layar, lokasi palsu, dan keluar zona kerja."
        >
            <div className="grid gap-3 lg:grid-cols-2">
                <Switch
                    checked={s.device_lock}
                    onChange={(v) => onChange({ device_lock: v })}
                    title="Satu akun satu HP absen"
                    hint="HP pertama yang dipakai absen otomatis terdaftar. Absen dari HP lain tetap tersimpan tapi dicek Owner."
                />
                <Switch
                    checked={s.face_match}
                    onChange={(v) => onChange({ face_match: v })}
                    title="Cocokkan wajah dengan foto acuan"
                    hint="AI membandingkan wajah di foto absen kantor dengan foto acuan. Wajah berbeda masuk antrean cek Owner. Masih satu panggilan AI per absen."
                />
                <Switch
                    checked={s.liveness_challenge}
                    onChange={(v) => onChange({ liveness_challenge: v })}
                    title="Gerakan acak saat foto absen"
                    hint="Kamera menampilkan gerakan acak, misalnya acungkan jempol. Foto dari layar atau foto lama tidak bisa mengikuti."
                />
                <Switch
                    checked={s.require_app}
                    onChange={(v) => onChange({ require_app: v })}
                    title="Absen wajib lewat aplikasi HP"
                    hint="Absen dari browser ditolak. Nyalakan setelah semua karyawan memasang aplikasi CRM Junso, karena lokasi palsu hanya terdeteksi di aplikasi."
                />
                <div className="rounded-lg border border-border-subtle px-3 py-2.5">
                    <p className={label}>Bila HP memakai lokasi palsu</p>
                    <div className="flex flex-wrap gap-3 text-[13px]">
                        <label className="flex items-center gap-1.5">
                            <input
                                type="radio"
                                className="accent-navy"
                                checked={s.mock_action === "reject"}
                                onChange={() =>
                                    onChange({ mock_action: "reject" })
                                }
                            />{" "}
                            Tolak absen dan kabari Owner
                        </label>
                        <label className="flex items-center gap-1.5">
                            <input
                                type="radio"
                                className="accent-navy"
                                checked={s.mock_action === "review"}
                                onChange={() =>
                                    onChange({ mock_action: "review" })
                                }
                            />{" "}
                            Simpan dan masuk review
                        </label>
                    </div>
                </div>
                <MinuteField
                    id="set-field-limit"
                    title="Batas Dinas Luar atau WFH per bulan"
                    value={s.field_monthly_limit}
                    max={31}
                    unit="kali"
                    hint="Isi 0 untuk tanpa batas. Lewat batas, karyawan harus mengajukan Dinas Luar lewat Pengajuan dulu."
                    onChange={(v) => onChange({ field_monthly_limit: v })}
                />
                <MinuteField
                    id="set-out-zone"
                    title="Kabari Owner bila di luar zona kantor lebih dari"
                    value={s.out_zone_alert_minutes}
                    max={240}
                    unit="menit"
                    hint="Saat jam kerja, sejak absen masuk sampai absen pulang. Isi 0 untuk mematikan."
                    onChange={(v) => onChange({ out_zone_alert_minutes: v })}
                />
                <MinuteField
                    id="set-gps-off"
                    title="Kabari Owner bila lokasi tidak terkirim lebih dari"
                    value={s.gps_off_alert_minutes}
                    max={240}
                    unit="menit"
                    hint="Berlaku untuk aplikasi HP yang membagikan lokasi saat layar terkunci. Isi 0 untuk mematikan."
                    onChange={(v) => onChange({ gps_off_alert_minutes: v })}
                />
            </div>
        </SectionCard>
    );
}
