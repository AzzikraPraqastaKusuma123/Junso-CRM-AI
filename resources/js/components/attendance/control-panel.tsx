import { Link, router, useForm } from "@inertiajs/react";
import {
    Camera,
    Crosshair,
    Download,
    ExternalLink,
    FileSpreadsheet,
    ImageUp,
    LoaderCircle,
    Plus,
    Save,
    Trash2,
} from "lucide-react";
import { useState } from "react";
import { CameraCapture } from "@/components/attendance/camera-capture";
import { ReferenceManager } from "@/components/attendance/reference-manager";
import {
    AntiFraudSettings,
    SecurityPeopleCard,
} from "@/components/attendance/security-cards";
import type { ControlData } from "@/components/attendance/types";
import { ZoneMap } from "@/components/attendance/zone-map";
import { field, label } from "@/components/agents/agent-shell";
import { useConfirmDialog } from "@/components/confirm-dialog";
import { SectionCard, btn } from "@/components/ui";
import { GeoError, readLocation } from "@/lib/attendance-geo";
import { csrfHeaders } from "@/lib/instant-chat";

const DAYS = [
    [1, "Senin"],
    [2, "Selasa"],
    [3, "Rabu"],
    [4, "Kamis"],
    [5, "Jumat"],
    [6, "Sabtu"],
    [7, "Minggu"],
] as const;

function Toggle({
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

type LocationForm = {
    name: string;
    address: string;
    latitude: string;
    longitude: string;
    radius_meters: number;
    required_visual_marker: string;
    required_text: string;
    alt_texts_text: string;
    alt_min_parts: number;
    is_active: boolean;
    reference_photo: File | null;
};

const altList = (text: string) =>
    text
        .split("\n")
        .map((t) => t.trim())
        .filter(Boolean)
        .slice(0, 5);

function LocationEditor({
    initial,
    id,
    onDone,
}: {
    initial: LocationForm;
    id: number | null;
    onDone: () => void;
}) {
    const form = useForm<LocationForm>(initial);
    const [busy, setBusy] = useState<"gps" | "preview" | "maps" | null>(null);
    const [mapsUrl, setMapsUrl] = useState("");
    const [camera, setCamera] = useState(false);
    const [mine, setMine] = useState<{
        lat: number;
        lng: number;
        accuracy: number;
    } | null>(null);
    const lat = Number(form.data.latitude);
    const lng = Number(form.data.longitude);
    const hasPoint =
        form.data.latitude !== "" &&
        form.data.longitude !== "" &&
        Number.isFinite(lat) &&
        Number.isFinite(lng) &&
        Math.abs(lat) <= 90 &&
        Math.abs(lng) <= 180;
    const [msg, setMsg] = useState("");

    const useMyLocation = async () => {
        setBusy("gps");
        setMsg("");
        try {
            const fix = await readLocation();
            setMine({ lat: fix.lat, lng: fix.lng, accuracy: fix.accuracy });
            form.setData((d) => ({
                ...d,
                latitude: fix.lat.toFixed(7),
                longitude: fix.lng.toFixed(7),
            }));
            setMsg(
                `Titik diambil, akurasi sekitar ${fix.accuracy} m. Paling tepat bila diambil saat berdiri di depan plang kantor.`,
            );
        } catch (e) {
            setMsg(e instanceof GeoError ? e.message : "Lokasi belum terbaca.");
        } finally {
            setBusy(null);
        }
    };

    const previewMyLocation = async () => {
        setBusy("preview");
        setMsg("");
        try {
            const fix = await readLocation();
            setMine({ lat: fix.lat, lng: fix.lng, accuracy: fix.accuracy });
            setMsg(
                `Titik 2 (posisi perangkat Anda) ditampilkan di peta dengan akurasi sekitar ${fix.accuracy} m tanpa mengubah titik kantor.`,
            );
        } catch (e) {
            setMsg(e instanceof GeoError ? e.message : "Lokasi belum terbaca.");
        } finally {
            setBusy(null);
        }
    };

    const readMaps = async () => {
        setBusy("maps");
        setMsg("");
        try {
            const res = await fetch("/absensi/kontrol/baca-maps", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({ url: mapsUrl }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                setMsg(data.message ?? "Link tidak terbaca.");
            } else {
                form.setData((d) => ({
                    ...d,
                    latitude: String(data.lat),
                    longitude: String(data.lng),
                }));
                setMsg("Titik dari link Google Maps sudah diisi.");
            }
        } catch {
            setMsg("Koneksi terputus.");
        } finally {
            setBusy(null);
        }
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform(({ alt_texts_text, ...d }) => ({
            ...d,
            alt_texts: altList(alt_texts_text),
        }));
        form.post(
            id === null
                ? "/absensi/kontrol/lokasi"
                : `/absensi/kontrol/lokasi/${id}`,
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => onDone(),
            },
        );
    };

    return (
        <form
            onSubmit={submit}
            className="grid gap-3 rounded-[10px] border border-border-subtle bg-surface-muted/40 p-3.5 sm:grid-cols-2"
        >
            <div>
                <label className={label} htmlFor={`loc-name-${id}`}>
                    Nama lokasi
                </label>
                <input
                    id={`loc-name-${id}`}
                    className={field}
                    value={form.data.name}
                    maxLength={120}
                    onChange={(e) => form.setData("name", e.target.value)}
                    placeholder="Kantor JUNSO, Lion Parcel"
                />
                {form.errors.name && (
                    <p className="mt-1 text-[12px] text-danger">
                        {form.errors.name}
                    </p>
                )}
            </div>
            <div>
                <label className={label} htmlFor={`loc-addr-${id}`}>
                    Alamat
                </label>
                <input
                    id={`loc-addr-${id}`}
                    className={field}
                    value={form.data.address}
                    maxLength={500}
                    onChange={(e) => form.setData("address", e.target.value)}
                />
            </div>
            <div className="space-y-2 sm:col-span-2">
                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        className={btn.secondary}
                        disabled={busy !== null}
                        onClick={() => void useMyLocation()}
                    >
                        {busy === "gps" ? (
                            <LoaderCircle className="h-4 w-4 animate-spin" />
                        ) : (
                            <Crosshair className="h-4 w-4" />
                        )}{" "}
                        Jadikan lokasi saya sebagai kantor
                    </button>
                    {hasPoint && (
                        <button
                            type="button"
                            className={btn.secondary}
                            disabled={busy !== null}
                            onClick={() => void previewMyLocation()}
                        >
                            {busy === "preview" ? (
                                <LoaderCircle className="h-4 w-4 animate-spin" />
                            ) : (
                                <Crosshair className="h-4 w-4" />
                            )}{" "}
                            Tampilkan titik saya
                        </button>
                    )}
                    <input
                        className={`${field} min-w-0 flex-1`}
                        placeholder="Atau tempel link Google Maps"
                        value={mapsUrl}
                        onChange={(e) => setMapsUrl(e.target.value)}
                    />
                    <button
                        type="button"
                        className={btn.secondary}
                        disabled={busy !== null || mapsUrl.trim() === ""}
                        onClick={() => void readMaps()}
                    >
                        {busy === "maps" ? (
                            <LoaderCircle className="h-4 w-4 animate-spin" />
                        ) : null}{" "}
                        Baca link
                    </button>
                </div>
                {msg && (
                    <p className="text-[12.5px] text-text-secondary">{msg}</p>
                )}
            </div>
            <div className="grid grid-cols-2 gap-2">
                <div>
                    <label className={label} htmlFor={`loc-lat-${id}`}>
                        Latitude
                    </label>
                    <input
                        id={`loc-lat-${id}`}
                        className={field}
                        inputMode="decimal"
                        value={form.data.latitude}
                        onChange={(e) =>
                            form.setData("latitude", e.target.value)
                        }
                    />
                </div>
                <div>
                    <label className={label} htmlFor={`loc-lng-${id}`}>
                        Longitude
                    </label>
                    <input
                        id={`loc-lng-${id}`}
                        className={field}
                        inputMode="decimal"
                        value={form.data.longitude}
                        onChange={(e) =>
                            form.setData("longitude", e.target.value)
                        }
                    />
                </div>
                {(form.errors.latitude || form.errors.longitude) && (
                    <p className="col-span-2 text-[12px] text-danger">
                        Isi titik lokasi yang benar.
                    </p>
                )}
            </div>
            <div>
                <label className={label} htmlFor={`loc-radius-${id}`}>
                    Radius zona: {form.data.radius_meters} m
                </label>
                <div className="flex items-center gap-2">
                    <input
                        id={`loc-radius-${id}`}
                        type="range"
                        min={20}
                        max={1000}
                        step={5}
                        className="min-w-0 flex-1 accent-navy"
                        value={form.data.radius_meters}
                        onChange={(e) =>
                            form.setData(
                                "radius_meters",
                                Number(e.target.value),
                            )
                        }
                    />
                    <input
                        type="number"
                        min={20}
                        max={1000}
                        aria-label="Radius zona dalam meter"
                        className={`${field} w-24`}
                        value={form.data.radius_meters}
                        onChange={(e) =>
                            form.setData(
                                "radius_meters",
                                Math.max(
                                    20,
                                    Math.min(
                                        1000,
                                        Number(e.target.value) || 20,
                                    ),
                                ),
                            )
                        }
                    />
                </div>
                <div className="mt-2 flex flex-wrap gap-1.5">
                    {[50, 100, 150, 250].map((r) => (
                        <button
                            key={r}
                            type="button"
                            onClick={() => form.setData("radius_meters", r)}
                            className={`rounded-full border px-2.5 py-1 text-[12px] font-medium ${form.data.radius_meters === r ? "border-navy bg-navy text-white" : "border-border-subtle bg-surface text-text-primary"}`}
                        >
                            {r} m
                        </button>
                    ))}
                </div>
            </div>
            {hasPoint && (
                <div className="space-y-1.5 sm:col-span-2">
                    <ZoneMap
                        office={{ lat, lng }}
                        radius={form.data.radius_meters}
                        officeName={form.data.name || "Kantor"}
                        user={mine}
                        userAccuracy={mine?.accuracy}
                        userLabel="Posisi Anda"
                        height={300}
                        editable
                        onMove={(p) =>
                            form.setData((d) => ({
                                ...d,
                                latitude: p.lat.toFixed(7),
                                longitude: p.lng.toFixed(7),
                            }))
                        }
                    />
                    <p className="text-[12px] text-text-muted">
                        <strong>Titik 1 (merah)</strong> adalah titik kantor dan
                        lingkaran radius absen — geser pin merah atau ketuk peta
                        untuk memindahkan titik kantor, lalu tekan Simpan
                        lokasi.{" "}
                        {mine
                            ? "Titik 2 (biru) adalah posisi perangkat Anda beserta lingkaran akurasi GPS."
                            : 'Tekan "Tampilkan titik saya" untuk melihat perbandingan dengan Titik 2 (posisi perangkat Anda).'}
                    </p>
                </div>
            )}
            <div>
                <label className={label} htmlFor={`loc-marker-${id}`}>
                    Penanda wajib di foto
                </label>
                <input
                    id={`loc-marker-${id}`}
                    className={field}
                    value={form.data.required_visual_marker}
                    maxLength={120}
                    onChange={(e) =>
                        form.setData("required_visual_marker", e.target.value)
                    }
                />
            </div>
            <div>
                <label className={label} htmlFor={`loc-text-${id}`}>
                    Tulisan yang harus terbaca AI, boleh kosong
                </label>
                <input
                    id={`loc-text-${id}`}
                    className={field}
                    value={form.data.required_text}
                    maxLength={120}
                    placeholder="Contoh: PT Bangun Prima Makmur"
                    onChange={(e) =>
                        form.setData("required_text", e.target.value)
                    }
                />
                <p className="mt-1 text-[11.5px] text-text-muted">
                    AI membaca tulisan plang di foto absen, lalu server
                    mencocokkannya dengan tulisan ini.
                </p>
            </div>
            <div>
                <label className={label} htmlFor={`loc-alt-${id}`}>
                    Pengenal kedua di depan ruko, satu tanda per baris
                </label>
                <textarea
                    id={`loc-alt-${id}`}
                    className={`${field} min-h-[84px]`}
                    value={form.data.alt_texts_text}
                    rows={3}
                    placeholder={"LION PARCEL PERMATA KOTA\n08118181828\nR-9"}
                    onChange={(e) =>
                        form.setData("alt_texts_text", e.target.value)
                    }
                />
                <p className="mt-1 text-[11.5px] text-text-muted">
                    Dipakai bila tulisan utama tidak ada di foto. Nomor telepon
                    dicocokkan angka per angka, awalan +62 atau 0 sama saja.
                </p>
            </div>
            <div>
                <label className={label} htmlFor={`loc-alt-min-${id}`}>
                    Minimal tanda yang terbaca persis
                </label>
                <select
                    id={`loc-alt-min-${id}`}
                    className={field}
                    value={form.data.alt_min_parts}
                    onChange={(e) =>
                        form.setData("alt_min_parts", Number(e.target.value))
                    }
                >
                    {[1, 2, 3, 4, 5]
                        .filter(
                            (n) =>
                                n <=
                                Math.max(
                                    1,
                                    altList(form.data.alt_texts_text).length,
                                ),
                        )
                        .map((n) => (
                            <option key={n} value={n}>
                                {n} dari{" "}
                                {Math.max(
                                    1,
                                    altList(form.data.alt_texts_text).length,
                                )}{" "}
                                tanda
                            </option>
                        ))}
                </select>
                <p className="mt-1 text-[11.5px] text-text-muted">
                    Contoh 2 dari 3: nama ruko dan nomor telepon sudah cukup
                    walau R-9 tidak terlihat. Letaknya tetap harus sama dengan
                    foto patokan.
                </p>
            </div>
            <div className="flex flex-wrap items-center gap-3">
                <label className={`${btn.secondary} cursor-pointer`}>
                    <ImageUp className="h-4 w-4" />
                    {form.data.reference_photo
                        ? form.data.reference_photo.name.slice(0, 22)
                        : "Foto patokan plang"}
                    <input
                        type="file"
                        accept="image/*"
                        className="sr-only"
                        onChange={(e) =>
                            form.setData(
                                "reference_photo",
                                e.target.files?.[0] ?? null,
                            )
                        }
                    />
                </label>
                <button
                    type="button"
                    className={btn.secondary}
                    onClick={() => setCamera(true)}
                >
                    <Camera className="h-4 w-4" />
                    Foto dari kamera
                </button>
                <label className="flex items-center gap-2 text-[13px]">
                    <input
                        type="checkbox"
                        className="h-4 w-4 accent-navy"
                        checked={form.data.is_active}
                        onChange={(e) =>
                            form.setData("is_active", e.target.checked)
                        }
                    />{" "}
                    Aktif
                </label>
            </div>
            <div className="flex gap-2 sm:col-span-2">
                <button
                    type="submit"
                    className={btn.primary}
                    disabled={form.processing}
                >
                    <Save className="h-4 w-4" /> Simpan lokasi
                </button>
                <button type="button" className={btn.ghost} onClick={onDone}>
                    Batal
                </button>
            </div>
            {camera && (
                <CameraCapture
                    title="Foto patokan kantor"
                    hint={`Foto plang ${form.data.required_text || form.data.required_visual_marker || "kantor"} dari depan, terang, dan memenuhi bingkai.`}
                    startFacing="environment"
                    onClose={() => setCamera(false)}
                    onCapture={(photo) => {
                        form.setData(
                            "reference_photo",
                            new File([photo], "patokan-kamera.jpg", {
                                type: "image/jpeg",
                            }),
                        );
                        setCamera(false);
                        setMsg(
                            "Foto patokan dari kamera siap. Tekan Simpan lokasi untuk menyimpannya.",
                        );
                    }}
                />
            )}
        </form>
    );
}

export function ControlPanel({ control }: { control: ControlData }) {
    const [editing, setEditing] = useState<number | "new" | null>(
        control.locations.length === 0 ? "new" : null,
    );
    const [excelFrom, setExcelFrom] = useState(
        control.excel_period?.from ?? "",
    );
    const [excelTo, setExcelTo] = useState(control.excel_period?.to ?? "");
    const [excelUserId, setExcelUserId] = useState("");
    const { ask: askConfirm, dialog: confirmDialog } = useConfirmDialog();
    const settings = useForm({ ...control.settings });
    const holiday = useForm({ holiday_date: "", name: "" });
    const manual = useForm({
        user_id: "",
        date: "",
        status: "on_time",
        check_in: "",
        check_out: "",
        reason: "",
    });
    const s = settings.data;
    const set = settings.setData;
    const mb = (control.disk_bytes / 1024 / 1024).toLocaleString("id-ID", {
        maximumFractionDigits: 1,
    });

    return (
        <div className="space-y-5">
            <SectionCard
                title="Lokasi kantor dan zona GPS"
                subtitle="Absen hanya sah di dalam radius lokasi aktif. Ambil titik di depan plang kantor."
                action={
                    editing === null && (
                        <button
                            type="button"
                            className={btn.secondary}
                            onClick={() => setEditing("new")}
                        >
                            <Plus className="h-4 w-4" /> Tambah lokasi
                        </button>
                    )
                }
            >
                <div className="space-y-3">
                    {editing === "new" && (
                        <LocationEditor
                            id={null}
                            initial={{
                                name:
                                    control.locations.length === 0
                                        ? "PT Bangun Prima Makmur"
                                        : "",
                                address: "",
                                latitude: "",
                                longitude: "",
                                radius_meters: 100,
                                required_visual_marker: "Logo Lion Parcel",
                                required_text:
                                    control.locations.length === 0
                                        ? "PT Bangun Prima Makmur"
                                        : "",
                                alt_texts_text: "",
                                alt_min_parts: 2,
                                is_active: true,
                                reference_photo: null,
                            }}
                            onDone={() => setEditing(null)}
                        />
                    )}
                    {control.locations.map((l) =>
                        editing === l.id ? (
                            <LocationEditor
                                key={l.id}
                                id={l.id}
                                initial={{
                                    name: l.name,
                                    address: l.address ?? "",
                                    latitude: String(l.lat),
                                    longitude: String(l.lng),
                                    radius_meters: l.radius,
                                    required_visual_marker: l.marker,
                                    required_text: l.text ?? "",
                                    alt_texts_text: (l.alt_texts ?? []).join(
                                        "\n",
                                    ),
                                    alt_min_parts: l.alt_min || 2,
                                    is_active: l.is_active,
                                    reference_photo: null,
                                }}
                                onDone={() => setEditing(null)}
                            />
                        ) : (
                            <div
                                key={l.id}
                                className="flex flex-wrap items-start gap-3 rounded-[10px] border border-border-subtle p-3.5"
                            >
                                {l.reference_url ? (
                                    <img
                                        src={l.reference_url}
                                        alt={`Foto patokan ${l.name}`}
                                        className="h-16 w-16 rounded-lg object-cover ring-1 ring-border-subtle"
                                        loading="lazy"
                                    />
                                ) : (
                                    <div className="flex h-16 w-16 items-center justify-center rounded-lg bg-surface-muted text-center text-[10.5px] leading-tight text-text-muted">
                                        Belum ada foto patokan
                                    </div>
                                )}
                                <div className="min-w-[12rem] flex-1">
                                    <p className="text-[14px] font-semibold text-text-primary">
                                        {l.name}{" "}
                                        {!l.is_active && (
                                            <span className="text-[12px] font-normal text-text-muted">
                                                · nonaktif
                                            </span>
                                        )}
                                    </p>
                                    <p className="break-words text-[12.5px] text-text-muted">
                                        Radius {l.radius} m · Penanda {l.marker}
                                        {l.text ? ` · Tulisan "${l.text}"` : ""}
                                        {l.alt_texts && l.alt_texts.length > 0
                                            ? ` · Depan ruko minimal ${l.alt_min} dari: ${l.alt_texts.join(", ")}`
                                            : ""}
                                        {l.address ? ` · ${l.address}` : ""}
                                    </p>
                                    <a
                                        href={`https://www.google.com/maps?q=${l.lat},${l.lng}`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="mt-1 inline-flex items-center gap-1 text-[12.5px] font-medium text-navy underline"
                                    >
                                        Cek titik di Google Maps{" "}
                                        <ExternalLink className="h-3 w-3 shrink-0" />
                                    </a>
                                </div>
                                <div className="order-last w-full">
                                    <ReferenceManager
                                        locationId={l.id}
                                        name={l.name}
                                        references={l.references ?? []}
                                    />
                                </div>
                                <div className="flex gap-2">
                                    <button
                                        type="button"
                                        className={btn.secondary}
                                        onClick={() => setEditing(l.id)}
                                    >
                                        Ubah
                                    </button>
                                    <button
                                        type="button"
                                        className={btn.danger}
                                        aria-label={`Hapus ${l.name}`}
                                        onClick={async () => {
                                            const ok = await askConfirm({
                                                title: `Hapus lokasi ${l.name}?`,
                                                message:
                                                    "Catatan absen lama tetap tersimpan dan tidak ikut terhapus.",
                                                confirmLabel: "Hapus lokasi",
                                                danger: true,
                                            });
                                            if (!ok) return;
                                            router.delete(
                                                `/absensi/kontrol/lokasi/${l.id}`,
                                                { preserveScroll: true },
                                            );
                                        }}
                                    >
                                        <Trash2 className="h-4 w-4" />
                                    </button>
                                </div>
                            </div>
                        ),
                    )}
                </div>
            </SectionCard>

            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    settings.post("/absensi/kontrol/aturan", {
                        preserveScroll: true,
                    });
                }}
                className="space-y-5"
            >
                <SectionCard title="Jam kerja">
                    <div className="grid gap-3 sm:grid-cols-3">
                        <div>
                            <label className={label} htmlFor="set-start">
                                Jam batas masuk
                            </label>
                            <input
                                id="set-start"
                                type="time"
                                className={field}
                                value={s.start_time}
                                onChange={(e) =>
                                    set("start_time", e.target.value)
                                }
                            />
                        </div>
                        <div>
                            <label className={label} htmlFor="set-grace">
                                Toleransi telat, menit
                            </label>
                            <input
                                id="set-grace"
                                type="number"
                                min={0}
                                max={120}
                                className={field}
                                value={s.grace_minutes}
                                onChange={(e) =>
                                    set("grace_minutes", Number(e.target.value))
                                }
                            />
                        </div>
                        <div>
                            <label className={label} htmlFor="set-end">
                                Jam pulang
                            </label>
                            <input
                                id="set-end"
                                type="time"
                                className={field}
                                value={s.end_time}
                                onChange={(e) =>
                                    set("end_time", e.target.value)
                                }
                            />
                            {settings.errors.end_time && (
                                <p className="mt-1 text-[12px] text-danger">
                                    {settings.errors.end_time}
                                </p>
                            )}
                        </div>
                    </div>
                    <p className="mt-2 text-[12.5px] text-text-muted">
                        Dengan toleransi {s.grace_minutes} menit, absen setelah{" "}
                        {s.start_time}
                        {s.grace_minutes > 0
                            ? ` lewat ${s.grace_minutes} menit`
                            : ":00 pas, bahkan satu detik,"}{" "}
                        tercatat Terlambat. Menit telat dihitung dari jam batas
                        masuk.
                    </p>
                    <p className={`${label} mt-4`}>Hari kerja</p>
                    <div className="flex flex-wrap gap-2">
                        {DAYS.map(([d, name]) => {
                            const on = s.work_days.includes(d);
                            return (
                                <button
                                    key={d}
                                    type="button"
                                    onClick={() =>
                                        set(
                                            "work_days",
                                            on
                                                ? s.work_days.filter(
                                                      (x) => x !== d,
                                                  )
                                                : [...s.work_days, d].sort(),
                                        )
                                    }
                                    className={`rounded-lg border px-3 py-1.5 text-[13px] font-medium ${on ? "border-navy bg-navy text-white" : "border-border-subtle bg-surface text-text-secondary"}`}
                                    aria-pressed={on}
                                >
                                    {name}
                                </button>
                            );
                        })}
                    </div>
                </SectionCard>

                <SectionCard title="Zona dan anti-kecurangan">
                    <div className="grid gap-3 lg:grid-cols-2">
                        <Toggle
                            checked={s.require_gps}
                            onChange={(v) => set("require_gps", v)}
                            title="Wajib di dalam zona GPS"
                            hint="Absen kantor ditolak bila di luar radius lokasi."
                        />
                        <Toggle
                            checked={s.gray_zone_review}
                            onChange={(v) => set("gray_zone_review", v)}
                            title="Tepi zona masuk Perlu Review"
                            hint="Bila sedikit di luar radius tapi masih dalam batas akurasi GPS, absen tersimpan dan dicek Owner, tidak langsung ditolak."
                        />
                        <Toggle
                            checked={s.allow_field_mode}
                            onChange={(v) => set("allow_field_mode", v)}
                            title="Izinkan Dinas Luar atau WFH"
                            hint="Wajib alasan dan foto, lalu menunggu ACC Owner."
                        />
                        <div className="rounded-lg border border-border-subtle px-3 py-2.5">
                            <label className={label} htmlFor="set-acc">
                                Batas akurasi GPS: {s.max_accuracy_m} m
                            </label>
                            <input
                                id="set-acc"
                                type="range"
                                min={10}
                                max={500}
                                step={5}
                                className="w-full accent-navy"
                                value={s.max_accuracy_m}
                                onChange={(e) =>
                                    set(
                                        "max_accuracy_m",
                                        Number(e.target.value),
                                    )
                                }
                            />
                        </div>
                    </div>
                    <div className="mt-3">
                        <label className={label} htmlFor="set-ips">
                            Alamat IP Wi-Fi kantor, boleh lebih dari satu
                            dipisah koma
                        </label>
                        <div className="flex flex-col gap-2 sm:flex-row">
                            <input
                                id="set-ips"
                                className={field}
                                value={s.office_ips}
                                onChange={(e) =>
                                    set("office_ips", e.target.value)
                                }
                                placeholder="Kosongkan bila belum dipakai"
                            />
                            {control.my_ip && (
                                <button
                                    type="button"
                                    className={btn.secondary}
                                    onClick={() =>
                                        set(
                                            "office_ips",
                                            [s.office_ips, control.my_ip]
                                                .filter(Boolean)
                                                .join(", "),
                                        )
                                    }
                                >
                                    Pakai IP saya: {control.my_ip}
                                </button>
                            )}
                        </div>
                        <p className="mt-1 text-[12px] text-text-muted">
                            Tekan tombol itu saat tersambung ke Wi-Fi kantor.
                            Absen dari Wi-Fi kantor diberi tanda sebagai bukti
                            tambahan; dari jaringan lain tetap sah bila GPS dan
                            foto lolos.
                        </p>
                    </div>
                </SectionCard>

                <SectionCard
                    title="Peringatan telat dan lokasi langsung"
                    subtitle="Pengingat belum absen, batas keterlambatan, dan titik posisi di peta Owner."
                >
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="rounded-lg border border-border-subtle px-3 py-2.5">
                            <label className={label} htmlFor="set-late-alert">
                                Tanda merah bila belum absen setelah
                            </label>
                            <div className="flex items-center gap-2">
                                <input
                                    id="set-late-alert"
                                    type="number"
                                    min={5}
                                    max={240}
                                    className={field}
                                    value={s.late_alert_minutes}
                                    onChange={(e) =>
                                        set(
                                            "late_alert_minutes",
                                            Number(e.target.value),
                                        )
                                    }
                                />
                                <span className="shrink-0 text-[13px] text-text-muted">
                                    menit
                                </span>
                            </div>
                            <p className="mt-1 text-[12px] leading-relaxed text-text-muted">
                                Dihitung dari jam masuk {s.start_time}. Karyawan
                                dan Owner mendapat notifikasi sekali per hari.
                            </p>
                        </div>
                        <div className="rounded-lg border border-border-subtle px-3 py-2.5">
                            <label className={label} htmlFor="set-late-limit">
                                Peringatan bila telat lebih dari
                            </label>
                            <div className="flex items-center gap-2">
                                <input
                                    id="set-late-limit"
                                    type="number"
                                    min={1}
                                    max={30}
                                    className={field}
                                    value={s.late_warning_limit}
                                    onChange={(e) =>
                                        set(
                                            "late_warning_limit",
                                            Number(e.target.value),
                                        )
                                    }
                                />
                                <span className="shrink-0 text-[13px] text-text-muted">
                                    kali sebulan
                                </span>
                            </div>
                            <p className="mt-1 text-[12px] leading-relaxed text-text-muted">
                                Telat ke-{s.late_warning_limit + 1} dan
                                seterusnya memunculkan peringatan dengan
                                ringkasan AI untuk Owner.
                            </p>
                        </div>
                        <div className="sm:col-span-2 space-y-2.5">
                            <Toggle
                                checked={s.live_tracking}
                                onChange={(v) => set("live_tracking", v)}
                                title="Tampilkan titik karyawan secara langsung di peta Owner"
                                hint="Hanya berjalan sejak absen masuk sampai absen pulang. Di aplikasi HP tetap berjalan saat layar terkunci dengan notifikasi yang selalu terlihat."
                            />
                            <Toggle
                                checked={s.gamification_enabled}
                                onChange={(v) => set("gamification_enabled", v)}
                                title="Aktifkan Teman Kerja (Pet) dan Poin Disiplin"
                                hint="Menampilkan hewan peliharaan virtual ringan, poin, koin aksesori, lencana, dan Top 3 disiplin untuk memotivasi karyawan."
                            />
                        </div>
                    </div>
                </SectionCard>

                <AntiFraudSettings
                    s={s}
                    onChange={(patch) =>
                        settings.setData({ ...settings.data, ...patch })
                    }
                />

                <SectionCard
                    title="Verifikasi foto AI"
                    subtitle={
                        control.ai_available
                            ? "Memakai Google Gemini dari pengaturan Administrator, satu pemeriksaan hemat per absen masuk."
                            : "Kunci Google Gemini belum diaktifkan Administrator. Selama belum aktif, foto masuk antrean review manual."
                    }
                >
                    <div className="grid gap-3 lg:grid-cols-2">
                        <Toggle
                            checked={s.require_logo_ai}
                            onChange={(v) => set("require_logo_ai", v)}
                            title="Cek foto absen masuk dengan AI"
                            hint="Wajah, penanda kantor, dan tanda foto dari layar."
                        />
                        <Toggle
                            checked={s.anti_spoof}
                            onChange={(v) => set("anti_spoof", v)}
                            title="Tolak foto dari layar HP atau kertas"
                        />
                        <Toggle
                            checked={s.ai_strict}
                            onChange={(v) => set("ai_strict", v)}
                            title="Tulisan harus sama persis"
                            hint="Seluruh tulisan kantor harus terbaca utuh dan berurutan, termasuk PT. Tulisan yang hanya mirip tidak dihitung."
                        />
                        <div className="rounded-lg border border-border-subtle px-3 py-2.5">
                            <label className={label} htmlFor="set-photo-min">
                                Kemiripan foto dengan patokan minimal:{" "}
                                {s.photo_match_min}%
                            </label>
                            <input
                                id="set-photo-min"
                                type="range"
                                min={50}
                                max={100}
                                step={5}
                                className="w-full accent-navy"
                                value={s.photo_match_min}
                                onChange={(e) =>
                                    set(
                                        "photo_match_min",
                                        Number(e.target.value),
                                    )
                                }
                            />
                            <p className="text-[12px] leading-relaxed text-text-muted">
                                Berlaku bila lokasi punya foto patokan. Di bawah
                                angka ini tulisan kantor tidak dihitung.
                            </p>
                        </div>
                        <div className="rounded-lg border border-border-subtle px-3 py-2.5">
                            <p className={label}>
                                Skor bukti: lokasi 60%, tulisan kantor 40%
                            </p>
                            <div className="flex flex-wrap gap-3 text-[13px]">
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="radio"
                                        className="accent-navy"
                                        checked={s.evidence_min_score !== 100}
                                        onChange={() =>
                                            set("evidence_min_score", 60)
                                        }
                                    />{" "}
                                    Sah mulai 60%, lokasi sesuai sudah cukup
                                </label>
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="radio"
                                        className="accent-navy"
                                        checked={s.evidence_min_score === 100}
                                        onChange={() =>
                                            set("evidence_min_score", 100)
                                        }
                                    />{" "}
                                    Wajib 100%, di bawahnya dicek Owner
                                </label>
                            </div>
                        </div>
                        <div className="rounded-lg border border-emerald-200 bg-emerald-50/60 px-3 py-2.5">
                            <p className="text-[13.5px] font-medium text-text-primary">
                                Wajah dan tulisan kantor wajib terlihat
                            </p>
                            <p className="text-[12px] leading-relaxed text-text-muted">
                                Kamera depan terbuka untuk selfie dengan tulisan
                                kantor di belakang. Foto tanpa wajah atau tanpa
                                tulisan persis ditolak AI dan diulang, paling
                                banyak 3 kali, lalu foto berikutnya dicek Owner.
                            </p>
                        </div>
                        <div className="rounded-lg border border-emerald-200 bg-emerald-50/60 px-3 py-2.5">
                            <p className="text-[13.5px] font-medium text-text-primary">
                                Absen pulang wajib foto, jam berapa pun
                            </p>
                            <p className="text-[12px] leading-relaxed text-text-muted">
                                Pulang cepat, tepat waktu, atau lembur tetap
                                harus selfie. Owner diberi tahu bila pulang
                                lewat 15 menit dari jam pulang, dan bila belum
                                absen pulang 1 jam setelah jam pulang.
                            </p>
                        </div>
                        <Toggle
                            checked={s.checkout_ai ?? true}
                            onChange={(v) => set("checkout_ai", v)}
                            title="Cek foto pulang dengan AI"
                            hint="Wajah, orang yang sama, dan tulisan kantor dicek seperti foto masuk. Absen pulang tidak ditolak, foto yang tidak sesuai ditandai dan Owner diberi tahu. Menambah 1 panggilan AI per karyawan per hari."
                        />
                        <div className="rounded-lg border border-border-subtle px-3 py-2.5">
                            <p className={label}>Bila AI menolak foto</p>
                            <div className="flex flex-wrap gap-3 text-[13px]">
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="radio"
                                        className="accent-navy"
                                        checked={s.ai_fail_action === "reject"}
                                        onChange={() =>
                                            set("ai_fail_action", "reject")
                                        }
                                    />{" "}
                                    Tolak dan wajib foto ulang
                                </label>
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="radio"
                                        className="accent-navy"
                                        checked={s.ai_fail_action === "review"}
                                        onChange={() =>
                                            set("ai_fail_action", "review")
                                        }
                                    />{" "}
                                    Simpan dan masuk review
                                </label>
                            </div>
                        </div>
                    </div>
                    <div className="mt-3 grid gap-3 sm:grid-cols-2">
                        <div>
                            <label className={label} htmlFor="set-pass">
                                Lolos otomatis bila skor minimal
                            </label>
                            <input
                                id="set-pass"
                                type="number"
                                min={1}
                                max={100}
                                className={field}
                                value={s.ai_pass_score}
                                onChange={(e) =>
                                    set("ai_pass_score", Number(e.target.value))
                                }
                            />
                        </div>
                        <div>
                            <label className={label} htmlFor="set-review">
                                Perlu review bila skor minimal
                            </label>
                            <input
                                id="set-review"
                                type="number"
                                min={0}
                                max={99}
                                className={field}
                                value={s.ai_review_score}
                                onChange={(e) =>
                                    set(
                                        "ai_review_score",
                                        Number(e.target.value),
                                    )
                                }
                            />
                            {settings.errors.ai_review_score && (
                                <p className="mt-1 text-[12px] text-danger">
                                    {settings.errors.ai_review_score}
                                </p>
                            )}
                        </div>
                    </div>
                    <p className="mt-2 text-[12.5px] text-text-muted">
                        Di bawah {s.ai_review_score}, atau wajah dan penanda
                        tidak terlihat, foto dianggap tidak lolos.
                    </p>
                </SectionCard>

                <SectionCard title="Pengingat, rekap, dan penyimpanan">
                    <Toggle
                        checked={s.notify_enabled}
                        onChange={(v) => set("notify_enabled", v)}
                        title="Kirim pengingat dan rekap otomatis"
                        hint="Masuk ke lonceng CRM dan notifikasi aplikasi HP. Tidak dikirim di hari libur."
                    />
                    <div className="mt-3 grid gap-3 sm:grid-cols-3">
                        <div>
                            <label className={label} htmlFor="set-rin">
                                Pengingat absen masuk
                            </label>
                            <input
                                id="set-rin"
                                type="time"
                                className={field}
                                value={s.reminder_in}
                                onChange={(e) =>
                                    set("reminder_in", e.target.value)
                                }
                            />
                        </div>
                        <div>
                            <label className={label} htmlFor="set-recap">
                                Rekap untuk Owner dan Admin
                            </label>
                            <input
                                id="set-recap"
                                type="time"
                                className={field}
                                value={s.recap_time}
                                onChange={(e) =>
                                    set("recap_time", e.target.value)
                                }
                            />
                        </div>
                        <div>
                            <label className={label} htmlFor="set-rout">
                                Pengingat absen pulang
                            </label>
                            <input
                                id="set-rout"
                                type="time"
                                className={field}
                                value={s.reminder_out}
                                onChange={(e) =>
                                    set("reminder_out", e.target.value)
                                }
                            />
                            <p className="mt-1 text-[11.5px] text-text-muted">
                                Karyawan dengan jam pulang sendiri diingatkan
                                dengan selisih yang sama dari jam pulangnya.
                            </p>
                        </div>
                    </div>
                    <div className="mt-4 grid gap-3 sm:grid-cols-2">
                        <div>
                            <label className={label} htmlFor="set-ret">
                                Lama simpan foto absen
                            </label>
                            <select
                                id="set-ret"
                                className={field}
                                value={s.photo_retention_days}
                                onChange={(e) =>
                                    set(
                                        "photo_retention_days",
                                        Number(e.target.value),
                                    )
                                }
                            >
                                {control.retention_choices.map((d) => (
                                    <option key={d} value={d}>
                                        {d} hari
                                    </option>
                                ))}
                            </select>
                        </div>
                        <p className="self-end text-[12.5px] text-text-muted">
                            Foto absensi saat ini memakai {mb} MB. Angka absen
                            dan rekap tetap disimpan permanen walau fotonya
                            dihapus.
                        </p>
                    </div>
                </SectionCard>

                <SectionCard
                    title="Ekspor Excel Absensi (Format Payroll)"
                    subtitle="Ekspor Excel (.xlsx) 3 sheet: ABSEN, REKAP ABSEN, dan MASTER DATA. Atur visibilitas untuk Owner dan Karyawan."
                >
                    <div className="space-y-3">
                        <Toggle
                            checked={Boolean(s.excel_export_owner)}
                            onChange={(v) => set("excel_export_owner", v)}
                            title="Munculkan Ekspor Excel di halaman Owner"
                            hint="Bila dimatikan, tombol Ekspor Excel tidak muncul dan diblokir untuk Owner. Admin tetap dapat mengunduh pratinjau di bawah."
                        />
                        <Toggle
                            checked={Boolean(s.excel_export_employee)}
                            onChange={(v) => set("excel_export_employee", v)}
                            title="Munculkan Ekspor Excel di halaman Karyawan"
                            hint="Bila dimatikan, tombol Unduh Excel tidak muncul di halaman Absen Saya. Bila dinyalakan, karyawan hanya bisa mengunduh rekap absensi miliknya sendiri."
                        />
                    </div>

                    <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <label className={label} htmlFor="set-cut-start">
                                Tanggal awal periode
                            </label>
                            <input
                                id="set-cut-start"
                                type="number"
                                min={1}
                                max={28}
                                className={field}
                                value={s.excel_cutoff_start_day}
                                onChange={(e) =>
                                    set(
                                        "excel_cutoff_start_day",
                                        Number(e.target.value),
                                    )
                                }
                            />
                        </div>
                        <div>
                            <label className={label} htmlFor="set-cut-end">
                                Tanggal akhir periode
                            </label>
                            <input
                                id="set-cut-end"
                                type="number"
                                min={1}
                                max={31}
                                className={field}
                                value={s.excel_cutoff_end_day}
                                onChange={(e) =>
                                    set(
                                        "excel_cutoff_end_day",
                                        Number(e.target.value),
                                    )
                                }
                            />
                        </div>
                        <div>
                            <label className={label} htmlFor="set-fine-late">
                                Denda telat / jam (Rp)
                            </label>
                            <input
                                id="set-fine-late"
                                type="number"
                                min={0}
                                step={1000}
                                className={field}
                                value={s.fine_late_per_hour}
                                onChange={(e) =>
                                    set(
                                        "fine_late_per_hour",
                                        Number(e.target.value),
                                    )
                                }
                            />
                        </div>
                        <div>
                            <label className={label} htmlFor="set-fine-absent">
                                Denda tidak absen / Alpha (Rp)
                            </label>
                            <input
                                id="set-fine-absent"
                                type="number"
                                min={0}
                                step={1000}
                                className={field}
                                value={s.fine_absent_per_day}
                                onChange={(e) =>
                                    set(
                                        "fine_absent_per_day",
                                        Number(e.target.value),
                                    )
                                }
                            />
                        </div>
                    </div>
                    <p className="mt-2 text-[12px] leading-relaxed text-text-muted">
                        Bawaan cut-off 26 sampai 25: bulan Desember mencakup 26
                        Nov s/d 25 Des. Menit telat dibulatkan ke atas per jam
                        (-1 jam, -2 jam, dst.). Tarif khusus per karyawan bisa
                        diisi di daftar jadwal khusus di bawah.
                    </p>

                    <div className="mt-4 rounded-[10px] border border-border-subtle bg-surface-muted/40 p-3.5">
                        <p className="mb-2 flex items-center gap-1.5 text-[13px] font-semibold text-text-primary">
                            <FileSpreadsheet
                                className="h-4 w-4 text-navy"
                                aria-hidden
                            />
                            Pratinjau dan Unduh Excel Admin
                        </p>
                        <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-end">
                            <div>
                                <label
                                    className={label}
                                    htmlFor="admin-xlsx-from"
                                >
                                    Dari tanggal
                                </label>
                                <input
                                    id="admin-xlsx-from"
                                    type="date"
                                    className={`${field} w-full sm:w-auto`}
                                    value={excelFrom}
                                    onChange={(e) =>
                                        setExcelFrom(e.target.value)
                                    }
                                />
                            </div>
                            <div>
                                <label
                                    className={label}
                                    htmlFor="admin-xlsx-to"
                                >
                                    Sampai tanggal
                                </label>
                                <input
                                    id="admin-xlsx-to"
                                    type="date"
                                    className={`${field} w-full sm:w-auto`}
                                    value={excelTo}
                                    onChange={(e) => setExcelTo(e.target.value)}
                                />
                            </div>
                            <div className="w-full sm:w-auto">
                                <label
                                    className={label}
                                    htmlFor="admin-xlsx-user"
                                >
                                    Karyawan
                                </label>
                                <select
                                    id="admin-xlsx-user"
                                    className={`${field} w-full sm:w-auto`}
                                    value={excelUserId}
                                    onChange={(e) =>
                                        setExcelUserId(e.target.value)
                                    }
                                >
                                    <option value="">Semua karyawan</option>
                                    {control.people
                                        .filter((p) => p.subject)
                                        .map((p) => (
                                            <option key={p.id} value={p.id}>
                                                {p.name}
                                            </option>
                                        ))}
                                </select>
                            </div>
                            <a
                                href={`/absensi/ekspor-excel?${new URLSearchParams(
                                    {
                                        ...(excelFrom
                                            ? { dari: excelFrom }
                                            : {}),
                                        ...(excelTo ? { sampai: excelTo } : {}),
                                        ...(excelUserId
                                            ? { user: excelUserId }
                                            : {}),
                                    },
                                ).toString()}`}
                                className={`${btn.secondary} w-full sm:w-auto`}
                            >
                                <Download className="h-4 w-4" /> Unduh Excel
                                (.xlsx)
                            </a>
                        </div>
                    </div>
                </SectionCard>

                <div className="sticky bottom-[calc(4.75rem+env(safe-area-inset-bottom))] z-20 flex justify-start sm:justify-end sm:pr-16 md:bottom-3 md:pr-20">
                    <button
                        type="submit"
                        className={`${btn.primary} shadow-lg`}
                        disabled={settings.processing}
                    >
                        <Save className="h-4 w-4" /> Simpan aturan
                    </button>
                </div>
            </form>

            <SectionCard
                title="Hari libur kantor"
                subtitle="Tidak ada Alpha dan tidak ada pengingat di tanggal ini."
            >
                <form
                    className="flex flex-col gap-2 sm:flex-row"
                    onSubmit={(e) => {
                        e.preventDefault();
                        holiday.post("/absensi/kontrol/libur", {
                            preserveScroll: true,
                            onSuccess: () => holiday.reset(),
                        });
                    }}
                >
                    <input
                        type="date"
                        aria-label="Tanggal libur"
                        className={`${field} sm:w-48`}
                        value={holiday.data.holiday_date}
                        onChange={(e) =>
                            holiday.setData("holiday_date", e.target.value)
                        }
                    />
                    <input
                        aria-label="Nama libur"
                        className={field}
                        placeholder="Contoh: Tahun Baru"
                        value={holiday.data.name}
                        maxLength={120}
                        onChange={(e) =>
                            holiday.setData("name", e.target.value)
                        }
                    />
                    <button
                        type="submit"
                        className={btn.primary}
                        disabled={
                            holiday.processing ||
                            !holiday.data.holiday_date ||
                            !holiday.data.name.trim()
                        }
                    >
                        <Plus className="h-4 w-4" /> Tambah
                    </button>
                </form>
                {holiday.errors.holiday_date && (
                    <p className="mt-1 text-[12px] text-danger">
                        {holiday.errors.holiday_date}
                    </p>
                )}
                <ul className="mt-3 divide-y divide-border-subtle">
                    {control.holidays.map((h) => (
                        <li
                            key={h.id}
                            className="flex items-center justify-between gap-2 py-2 text-[13px]"
                        >
                            <span>
                                <span className="font-medium text-text-primary">
                                    {h.label}
                                </span>{" "}
                                · {h.name}
                            </span>
                            <button
                                type="button"
                                className="inline-flex h-10 w-10 items-center justify-center rounded-lg text-text-muted hover:bg-surface-muted hover:text-danger sm:h-8 sm:w-8"
                                aria-label={`Hapus libur ${h.name}`}
                                onClick={async () => {
                                    const ok = await askConfirm({
                                        title: `Hapus hari libur "${h.name}"?`,
                                        message:
                                            "Tanggal ini akan kembali mengikuti jadwal hari kerja biasa.",
                                        confirmLabel: "Hapus libur",
                                        danger: true,
                                    });
                                    if (!ok) return;
                                    router.delete(
                                        `/absensi/kontrol/libur/${h.id}`,
                                        { preserveScroll: true },
                                    );
                                }}
                            >
                                <Trash2 className="h-4 w-4" />
                            </button>
                        </li>
                    ))}
                </ul>
            </SectionCard>

            <SectionCard
                title="Siapa wajib absen, jadwal, dan denda khusus"
                subtitle="Atur kewajiban absen, jam shift, dan tarif denda khusus per karyawan."
            >
                <ul className="divide-y divide-border-subtle">
                    {control.people.map((p) => (
                        <OverrideRow key={p.id} person={p} />
                    ))}
                </ul>
            </SectionCard>

            <SecurityPeopleCard people={control.security ?? []} />

            <SectionCard
                title="Koreksi manual"
                subtitle="Koreksi manual bila HP atau sinyal bermasalah; alasan tercatat di Riwayat Aktivitas."
            >
                <form
                    className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        manual.post("/absensi/kontrol/koreksi", {
                            preserveScroll: true,
                            onSuccess: () => manual.reset(),
                        });
                    }}
                >
                    <div>
                        <label className={label} htmlFor="man-user">
                            Karyawan
                        </label>
                        <select
                            id="man-user"
                            className={field}
                            value={manual.data.user_id}
                            onChange={(e) =>
                                manual.setData("user_id", e.target.value)
                            }
                        >
                            <option value="">Pilih</option>
                            {control.people.map((p) => (
                                <option key={p.id} value={p.id}>
                                    {p.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className={label} htmlFor="man-date">
                            Tanggal
                        </label>
                        <input
                            id="man-date"
                            type="date"
                            className={field}
                            value={manual.data.date}
                            onChange={(e) =>
                                manual.setData("date", e.target.value)
                            }
                        />
                    </div>
                    <div>
                        <label className={label} htmlFor="man-status">
                            Status
                        </label>
                        <select
                            id="man-status"
                            className={field}
                            value={manual.data.status}
                            onChange={(e) =>
                                manual.setData("status", e.target.value)
                            }
                        >
                            {Object.entries(control.statuses).map(([k, v]) => (
                                <option key={k} value={k}>
                                    {k === "on_time"
                                        ? "Hadir, dihitung dari jam masuk"
                                        : v}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className={label} htmlFor="man-in">
                            Jam masuk
                        </label>
                        <input
                            id="man-in"
                            type="time"
                            className={field}
                            value={manual.data.check_in}
                            onChange={(e) =>
                                manual.setData("check_in", e.target.value)
                            }
                        />
                    </div>
                    <div>
                        <label className={label} htmlFor="man-out">
                            Jam pulang
                        </label>
                        <input
                            id="man-out"
                            type="time"
                            className={field}
                            value={manual.data.check_out}
                            onChange={(e) =>
                                manual.setData("check_out", e.target.value)
                            }
                        />
                    </div>
                    <div>
                        <label className={label} htmlFor="man-reason">
                            Alasan
                        </label>
                        <input
                            id="man-reason"
                            className={field}
                            maxLength={300}
                            value={manual.data.reason}
                            onChange={(e) =>
                                manual.setData("reason", e.target.value)
                            }
                        />
                        {manual.errors.reason && (
                            <p className="mt-1 text-[12px] text-danger">
                                {manual.errors.reason}
                            </p>
                        )}
                    </div>
                    <div className="sm:col-span-2 lg:col-span-3">
                        <button
                            type="submit"
                            className={btn.primary}
                            disabled={
                                manual.processing ||
                                !manual.data.user_id ||
                                !manual.data.date ||
                                manual.data.reason.trim().length < 5
                            }
                        >
                            <Save className="h-4 w-4" /> Simpan koreksi
                        </button>
                    </div>
                </form>
            </SectionCard>

            <SectionCard title="Hak akses tambahan">
                <p className="text-[13px] leading-relaxed text-text-secondary">
                    Izin Kelola Kontrol Absensi dan Review absensi tim bisa
                    diberikan ke Owner atau staf HR lewat{" "}
                    <Link
                        href="/users"
                        className="font-medium text-navy underline"
                    >
                        Akun Tim dan Akses
                    </Link>
                    .
                </p>
            </SectionCard>
            {confirmDialog}
        </div>
    );
}

function OverrideRow({ person }: { person: ControlData["people"][number] }) {
    const form = useForm({
        user_id: person.id,
        required: person.required,
        start: person.start ?? "",
        end: person.end ?? "",
        fine_late_per_hour:
            person.fine_late_per_hour !== null &&
            person.fine_late_per_hour !== undefined
                ? String(person.fine_late_per_hour)
                : "",
        fine_absent_per_day:
            person.fine_absent_per_day !== null &&
            person.fine_absent_per_day !== undefined
                ? String(person.fine_absent_per_day)
                : "",
    });
    return (
        <li className="flex flex-col gap-2 py-3 lg:flex-row lg:items-center">
            <div className="min-w-0 lg:w-52">
                <p className="text-[13.5px] font-medium text-text-primary">
                    {person.name}
                </p>
                <p className="text-[12px] text-text-muted">
                    {person.role} ·{" "}
                    {person.subject ? "wajib absen" : "tidak wajib absen"}
                </p>
            </div>
            <form
                className="flex flex-1 flex-wrap items-center gap-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => ({
                        ...d,
                        start: d.start || null,
                        end: d.end || null,
                        fine_late_per_hour:
                            d.fine_late_per_hour.trim() === ""
                                ? null
                                : Number(d.fine_late_per_hour),
                        fine_absent_per_day:
                            d.fine_absent_per_day.trim() === ""
                                ? null
                                : Number(d.fine_absent_per_day),
                    }));
                    form.post("/absensi/kontrol/jadwal-khusus", {
                        preserveScroll: true,
                    });
                }}
            >
                <select
                    aria-label={`Wajib absen ${person.name}`}
                    className={`${field} w-full sm:w-auto`}
                    value={form.data.required}
                    onChange={(e) =>
                        form.setData(
                            "required",
                            e.target.value as typeof form.data.required,
                        )
                    }
                >
                    <option value="default">Ikuti bawaan</option>
                    <option value="yes">Wajib absen</option>
                    <option value="no">Tidak wajib absen</option>
                </select>
                <div className="flex w-full items-center gap-2 sm:w-auto">
                    <input
                        type="time"
                        aria-label={`Jam masuk khusus ${person.name}`}
                        className={`${field} min-w-0 flex-1 sm:w-auto sm:flex-none`}
                        value={form.data.start}
                        onChange={(e) => form.setData("start", e.target.value)}
                    />
                    <span className="shrink-0 text-[12px] text-text-muted">sampai</span>
                    <input
                        type="time"
                        aria-label={`Jam pulang khusus ${person.name}`}
                        className={`${field} min-w-0 flex-1 sm:w-auto sm:flex-none`}
                        value={form.data.end}
                        onChange={(e) => form.setData("end", e.target.value)}
                    />
                </div>
                <div className="grid w-full grid-cols-1 gap-2 min-[380px]:grid-cols-2 sm:flex sm:w-auto">
                    <input
                        type="number"
                        min={0}
                        step={1000}
                        placeholder="Denda/jam (Rp)"
                        aria-label={`Denda telat per jam khusus ${person.name}`}
                        className={`${field} w-full sm:w-36`}
                        value={form.data.fine_late_per_hour}
                        onChange={(e) =>
                            form.setData("fine_late_per_hour", e.target.value)
                        }
                    />
                    <input
                        type="number"
                        min={0}
                        step={1000}
                        placeholder="Denda alpha (Rp)"
                        aria-label={`Denda tidak absen khusus ${person.name}`}
                        className={`${field} w-full sm:w-36`}
                        value={form.data.fine_absent_per_day}
                        onChange={(e) =>
                            form.setData("fine_absent_per_day", e.target.value)
                        }
                    />
                </div>
                <button
                    type="submit"
                    className={btn.secondary}
                    disabled={form.processing || !form.isDirty}
                >
                    Simpan
                </button>
            </form>
        </li>
    );
}
