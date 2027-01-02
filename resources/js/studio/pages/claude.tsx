import { Head, router, usePage } from "@inertiajs/react";
import {
    Check,
    Copy,
    KeyRound,
    LoaderCircle,
    Plug,
    RefreshCw,
    Unplug,
} from "lucide-react";
import { useState } from "react";
import StudioShell from "@/studio/components/shell";
import type { SharedProps } from "@/studio/types";

type Tool = { name: string; description: string };

const csrf = () =>
    document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
        ?.content ?? "";

const EXAMPLES = [
    "Cari produk hair cream Junso, baca faktanya, lalu kasih 3 ide video TikTok 20 detik.",
    "Ide nomor 2 bagus. Tulis skrip per adegan lalu buatkan proyeknya di Studio Editor.",
    "Lihat skrip Tim AI terbaru, perbaiki hook-nya supaya lebih kuat, lalu buat proyek videonya.",
    "Tampilkan proyek video saya yang terakhir.",
];

function CopyField({ label, value }: { label: string; value: string }) {
    const [done, setDone] = useState(false);
    return (
        <div>
            <p className="mb-1 text-xs text-muted">{label}</p>
            <div className="flex items-center gap-2 rounded-lg border border-line-2 bg-panel-2 px-3 py-2">
                <code className="min-w-0 flex-1 truncate text-sm">{value}</code>
                <button
                    type="button"
                    onClick={() => {
                        void navigator.clipboard?.writeText(value);
                        setDone(true);
                        window.setTimeout(() => setDone(false), 1500);
                    }}
                    className="inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs text-muted hover:bg-panel-3 hover:text-white"
                >
                    {done ? (
                        <Check className="h-3.5 w-3.5" />
                    ) : (
                        <Copy className="h-3.5 w-3.5" />
                    )}
                    {done ? "Tersalin" : "Salin"}
                </button>
            </div>
        </div>
    );
}

/**
 * Halaman Sambungkan Claude. Claude Desktop tersambung langsung ke Studio Editor lewat connector,
 * memakai langganan Claude pengguna sendiri, tanpa API key dan tanpa token AI dari CRM.
 */
export default function ClaudePage({
    connectorUrl,
    publicReady,
    connected,
    status,
    method,
    loginAt,
    loginUsedAt,
    createdAt,
    usedAt,
    tools,
}: {
    connectorUrl: string;
    publicReady: boolean;
    connected: boolean;
    status: "belum" | "menunggu" | "tersambung";
    method: "login" | "kunci" | null;
    loginAt: string | null;
    loginUsedAt: string | null;
    createdAt: string | null;
    usedAt: string | null;
    tools: Tool[];
}) {
    const [key, setKey] = useState<string | null>(null);
    const [active, setActive] = useState(connected);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [checking, setChecking] = useState(false);
    const { flash, claude } = usePage<SharedProps>().props;
    // Kunci yang baru dibuat di halaman ini belum pernah dipakai Claude.
    const shown = !active
        ? "belum"
        : key || status === "belum"
          ? "menunggu"
          : status;
    const check = () => {
        setChecking(true);
        router.reload({ onFinish: () => setChecking(false) });
    };

    const call = async (method: "POST" | "DELETE") => {
        setBusy(true);
        setError(null);
        try {
            const res = await fetch("/studio/claude/kunci", {
                method,
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-CSRF-TOKEN": csrf(),
                },
            });
            if (!res.ok) throw new Error();
            const body = (await res.json()) as { key?: string };
            setKey(body.key ?? null);
            setActive(method === "POST");
        } catch {
            setError("Gagal. Muat ulang halaman lalu coba lagi.");
        } finally {
            setBusy(false);
        }
    };

    const newKey = () => {
        if (
            active &&
            !window.confirm(
                "Kunci lama akan langsung tidak berlaku dan Claude harus disambungkan ulang. Lanjut?",
            )
        )
            return;
        void call("POST");
    };

    return (
        <StudioShell
            title="Sambungkan Claude"
            subtitle="Claude Desktop membuat proyek video langsung di Studio"
        >
            <Head title="Sambungkan Claude" />
            <div className="max-w-3xl">
                <p className="text-[13px] leading-relaxed text-muted">
                    Hubungkan Claude Desktop atau claude.ai ke Studio Editor memakai langganan Claude Anda sendiri (tanpa kunci akses tambahan dan tanpa biaya token CRM).
                </p>

                {!publicReady ? (
                    <div className="mt-5 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm text-amber-100">
                        Alamat ini belum bisa dijangkau Claude. Claude
                        menyambung dari internet, jadi connector baru bisa
                        dipakai setelah CRM versi baru dengan Studio online di
                        https://crm.junso.id.
                    </div>
                ) : null}

                {flash.error ? (
                    <div
                        role="alert"
                        className="mt-5 rounded-lg border border-red-400/30 bg-red-500/10 p-3 text-sm text-red-100"
                    >
                        {flash.error}
                    </div>
                ) : null}

                <section
                    className={`mt-6 rounded-xl border bg-panel p-5 ${shown === "tersambung" ? "border-emerald-400/30" : shown === "menunggu" ? "border-amber-400/30" : "border-line"}`}
                >
                    <div className="flex flex-wrap items-center gap-2">
                        {shown === "tersambung" ? (
                            <Plug className="h-4 w-4 text-emerald-400" />
                        ) : shown === "menunggu" ? (
                            <span className="h-2.5 w-2.5 animate-pulse rounded-full bg-amber-400" />
                        ) : (
                            <Unplug className="h-4 w-4 text-muted" />
                        )}
                        <p className="font-semibold">
                            {shown === "tersambung"
                                ? "Claude tersambung"
                                : shown === "menunggu"
                                  ? "Menunggu Claude tersambung"
                                  : "Belum tersambung"}
                        </p>
                        {claude?.required && shown !== "tersambung" ? (
                            <span className="rounded-full border border-brand/30 bg-brand/10 px-2 py-0.5 text-[11px] font-semibold text-brand">
                                Wajib untuk memakai Studio
                            </span>
                        ) : null}
                    </div>
                    <p className="mt-1 text-xs leading-relaxed text-muted">
                        {shown === "tersambung"
                            ? method === "login"
                                ? `Tersambung lewat tombol Connect di Claude sejak ${loginAt ?? "baru saja"}${loginUsedAt ? ` · terakhir dipakai ${loginUsedAt}` : ""}`
                                : `Lewat kunci sambungan, dibuat ${createdAt ?? "baru saja"}${usedAt ? ` · terakhir dipakai Claude ${usedAt}` : ""}`
                            : shown === "menunggu"
                              ? "Kunci sudah dibuat. Pasang connector di Claude dengan langkah di bawah, kirim satu pesan ke Claude, lalu klik Cek status."
                              : "Pasang connector di Claude dengan langkah di bawah, lalu klik Connect dan Izinkan. Tidak perlu kunci."}
                    </p>

                    {key ? (
                        <div className="mt-4 space-y-3">
                            <div className="rounded-lg border border-brand/40 bg-brand/10 p-3 text-xs">
                                Salin kunci ini sekarang. Kunci hanya tampil
                                sekali. Jangan dikirim ke orang lain, karena
                                siapa pun yang memegangnya bisa membuat proyek
                                atas nama Anda.
                            </div>
                            <CopyField label="Kunci sambungan" value={key} />
                        </div>
                    ) : null}

                    <div className="mt-4 flex flex-wrap gap-2">
                        <button
                            type="button"
                            disabled={busy}
                            onClick={newKey}
                            className={`inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm disabled:opacity-60 ${method === "kunci" ? "bg-brand font-semibold text-navy hover:bg-brand-hover" : "border border-line-2 hover:bg-panel-3"}`}
                        >
                            <KeyRound className="h-4 w-4" />
                            {method === "kunci" || key
                                ? "Ganti kunci"
                                : "Pakai kunci, cara lain"}
                        </button>
                        {shown !== "tersambung" ? (
                            <button
                                type="button"
                                disabled={checking}
                                onClick={check}
                                className="inline-flex items-center gap-2 rounded-lg border border-line-2 px-4 py-2 text-sm hover:bg-panel-3 disabled:opacity-60"
                            >
                                {checking ? (
                                    <LoaderCircle className="h-4 w-4 animate-spin" />
                                ) : (
                                    <RefreshCw className="h-4 w-4" />
                                )}
                                Cek status
                            </button>
                        ) : null}
                        {active ? (
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => {
                                    if (
                                        !window.confirm(
                                            "Putuskan sambungan Claude dengan Junso Studio Editor? Anda harus menghubungkan ulang kunci baru untuk menggunakannya kembali.",
                                        )
                                    ) {
                                        return;
                                    }
                                    void call("DELETE");
                                }}
                                className="rounded-lg border border-line-2 px-4 py-2 text-sm hover:bg-panel-3 disabled:opacity-60"
                            >
                                Putuskan sambungan
                            </button>
                        ) : null}
                    </div>
                    {error ? (
                        <p role="alert" className="mt-2 text-xs text-red-300">
                            {error}
                        </p>
                    ) : null}
                </section>

                <section className="mt-6 rounded-xl border border-line bg-panel p-5">
                    <p className="font-semibold">Cara memasang di Claude</p>
                    <ol className="mt-3 list-decimal space-y-3 pl-5 text-sm">
                        <li>
                            Buka Claude Desktop atau claude.ai, masuk ke{" "}
                            <b>Settings</b>, lalu <b>Connectors</b>, lalu{" "}
                            <b>Add custom connector</b>.
                        </li>
                        <li>
                            Isi nama <b>Junso Studio Editor</b> dan alamat di
                            bawah ini. Bagian Advanced settings dibiarkan
                            kosong. Klik <b>Add</b>.
                            <div className="mt-2">
                                <CopyField
                                    label="Alamat connector"
                                    value={connectorUrl}
                                />
                            </div>
                        </li>
                        <li>
                            Klik <b>Connect</b>. Jendela CRM terbuka: masuk
                            dengan akun CRM Anda, lalu klik <b>Izinkan</b>.
                        </li>
                        <li>
                            Kembali ke halaman ini dan klik <b>Cek status</b>.
                            Statusnya berubah jadi Claude tersambung.
                        </li>
                    </ol>
                    <details className="mt-4 rounded-lg border border-line-2 bg-panel-2 p-3 text-sm">
                        <summary className="cursor-pointer font-medium">
                            Cara lain dengan kunci sambungan
                        </summary>
                        <p className="mt-2 text-xs leading-relaxed text-muted">
                            Hanya untuk akun Claude yang punya kolom{" "}
                            <b>Request headers</b> saat menambah connector. Klik
                            Pakai kunci di atas, salin kuncinya, lalu isi header{" "}
                            <code>authorization</code> dengan{" "}
                            <code>Bearer</code>, spasi, lalu kunci Anda. Setelah
                            itu kirim satu pesan ke Claude dan klik Cek status.
                        </p>
                    </details>
                    <p className="mt-3 text-xs text-muted">
                        Paket Claude Free hanya boleh satu connector buatan
                        sendiri. Pada paket Team, connector dipasang oleh Owner
                        organisasi Claude.
                    </p>
                </section>

                <section className="mt-6 rounded-xl border border-line bg-panel p-5">
                    <p className="font-semibold">Contoh perintah ke Claude</p>
                    <ul className="mt-3 space-y-2 text-sm">
                        {EXAMPLES.map((e) => (
                            <li
                                key={e}
                                className="rounded-lg bg-panel-2 px-3 py-2"
                            >
                                {e}
                            </li>
                        ))}
                    </ul>
                </section>

                <section className="mt-6 rounded-xl border border-line bg-panel p-5">
                    <p className="font-semibold">Yang bisa dilakukan Claude</p>
                    <ul className="mt-3 space-y-3 text-sm">
                        {tools.map((t) => (
                            <li key={t.name}>
                                <p className="font-medium">{t.name}</p>
                                <p className="text-xs text-muted">
                                    {t.description}
                                </p>
                            </li>
                        ))}
                    </ul>
                    <p className="mt-4 text-xs text-muted">
                        Claude tidak bisa menayangkan video, melihat HPP, atau membaca data pelanggan. Penayangan tetap lewat persetujuan di Upload Konten.
                    </p>
                </section>
            </div>
        </StudioShell>
    );
}
