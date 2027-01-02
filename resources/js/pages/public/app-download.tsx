import { Head } from "@inertiajs/react";
import {
    ArrowLeft,
    BellRing,
    Check,
    Copy,
    Download,
    LogIn,
    Monitor,
    ShieldCheck,
    Smartphone,
} from "lucide-react";
import { useEffect, useState } from "react";

type Release = {
    label: string;
    version_name: string;
    version_code: number;
    size: number;
    notes: string;
    uploaded_at: string;
};

type Props = {
    release: Release | null;
    loggedIn: boolean;
    downloadUrl: string;
    inAppVersion: string | null;
};

type Device = "android" | "iphone" | "computer";

const STEPS = [
    {
        title: "Unduh APK",
        body: "Ketuk tombol Unduh di atas. Tunggu sampai file selesai terunduh.",
    },
    {
        title: "Buka file",
        body: "Ketuk notifikasi unduhan atau buka folder Download, lalu ketuk file crm-junso.",
    },
    {
        title: "Izinkan pemasangan",
        body: 'Bila HP meminta izin, ketuk Setelan lalu nyalakan "Izinkan dari sumber ini". Bila muncul peringatan Play Protect, pilih Tetap instal.',
    },
    {
        title: "Pasang dan buka",
        body: "Ketuk Instal. Setelah selesai, buka aplikasi CRM Junso lalu masuk dengan akun Anda.",
    },
    {
        title: "Izinkan notifikasi dan lokasi",
        body: "Ketuk Izinkan saat aplikasi meminta izin notifikasi dan lokasi (GPS), supaya seluruh kabar CRM masuk ke layar HP dan Absensi akurat.",
    },
];

const ROLES = [
    {
        name: "Owner",
        body: "NOT, chat tim, Absensi Tim (telat, review foto, pengajuan), pesanan, stok, website, affiliate, LIVE, Asisten AI, peringatan sistem, dan Bot Grup WA.",
    },
    {
        name: "Karyawan",
        body: "NOT, chat tim, pengingat dan status Absensi, pesanan, stok, chat pembeli, affiliate, konten, Asisten AI, dan kabar modul sesuai izin akun.",
    },
    {
        name: "Administrator",
        body: "Update Tim (Semua Orang dan grup), Absensi Tim dan Kontrol, permintaan akses, lupa kata sandi, koneksi sistem, peringatan sistem, dan Bot Grup WA.",
    },
];

function formatSize(bytes: number): string {
    if (bytes >= 1024 * 1024)
        return `${(bytes / 1024 / 1024).toFixed(1).replace(".", ",")} MB`;

    return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

function formatDate(value: string): string {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return "";

    return date.toLocaleDateString("id-ID", {
        day: "numeric",
        month: "long",
        year: "numeric",
        timeZone: "Asia/Jakarta",
    });
}

function compareSemver(a: string, b: string): number {
    const pa = a.replace(/^v/i, "").split(".").map((n) => Number.parseInt(n, 10) || 0);
    const pb = b.replace(/^v/i, "").split(".").map((n) => Number.parseInt(n, 10) || 0);
    const len = Math.max(pa.length, pb.length);
    for (let i = 0; i < len; i += 1) {
        const diff = (pa[i] ?? 0) - (pb[i] ?? 0);
        if (diff !== 0) return diff;
    }
    return 0;
}

export default function AppDownloadPage({
    release,
    loggedIn,
    downloadUrl,
    inAppVersion,
}: Props) {
    const [device, setDevice] = useState<Device>("android");
    const [copied, setCopied] = useState(false);
    const [pageUrl, setPageUrl] = useState("/unduh-aplikasi");

    useEffect(() => {
        const ua = navigator.userAgent;
        if (/android/i.test(ua)) setDevice("android");
        else if (
            /iphone|ipad|ipod/i.test(ua) ||
            (navigator.maxTouchPoints > 1 && /macintosh/i.test(ua))
        )
            setDevice("iphone");
        else setDevice("computer");
        setPageUrl(`${window.location.origin}/unduh-aplikasi`);
    }, []);

    const copyLink = async () => {
        try {
            await navigator.clipboard.writeText(pageUrl);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        } catch {
            setCopied(false);
        }
    };

    const upToDate =
        inAppVersion !== null &&
        release !== null &&
        compareSemver(inAppVersion, release.version_name) >= 0;

    return (
        <>
            <Head title="Unduh Aplikasi CRM Junso" />
            <div className="min-h-dvh bg-surface-muted px-4 py-8 sm:px-6 sm:py-12">
                <div className="mx-auto w-full max-w-[560px] space-y-4">
                    <a
                        href={loggedIn ? "/" : "/login"}
                        className="inline-flex items-center gap-1.5 text-[13px] font-medium text-text-secondary hover:text-text-primary"
                    >
                        <ArrowLeft className="h-4 w-4" />
                        {loggedIn ? "Kembali ke CRM" : "Ke halaman masuk"}
                    </a>

                    <section className="rounded-[10px] border border-border-subtle bg-surface p-6 sm:p-8">
                        <div className="flex flex-col items-center text-center">
                            <img
                                src="/icons/junso-app-icon.svg"
                                alt="CRM Junso"
                                className="mb-4 h-16 w-16 rounded-2xl"
                            />
                            <h1 className="text-[22px] leading-tight font-semibold tracking-[-0.02em] text-text-primary">
                                Aplikasi CRM Junso untuk Android
                            </h1>
                            <p className="mt-2 max-w-[400px] text-[13.5px] text-text-muted">
                                Semua fitur CRM di HP, lengkap dengan notifikasi
                                pesan NOT, chat tim, dan kabar dari setiap
                                bagian.
                            </p>
                        </div>

                        {release === null ? (
                            <div className="mt-6 rounded-lg border border-border-subtle bg-surface-muted px-4 py-3 text-center text-[13.5px] text-text-secondary">
                                Aplikasi belum tersedia untuk diunduh. Hubungi
                                Administrator.
                            </div>
                        ) : (
                            <>
                                <dl className="mt-6 grid grid-cols-2 divide-y divide-border-subtle rounded-lg border border-border-subtle text-center sm:grid-cols-3 sm:divide-x sm:divide-y-0">
                                    <div className="px-2 py-3 max-sm:border-r max-sm:border-border-subtle">
                                        <dt className="text-[12px] text-text-muted">
                                            Versi
                                        </dt>
                                        <dd className="mt-0.5 text-[14px] font-semibold text-text-primary">
                                            {release.version_name}
                                        </dd>
                                    </div>
                                    <div className="px-2 py-3">
                                        <dt className="text-[12px] text-text-muted">
                                            Ukuran
                                        </dt>
                                        <dd className="mt-0.5 text-[14px] font-semibold text-text-primary">
                                            {formatSize(release.size)}
                                        </dd>
                                    </div>
                                    <div className="col-span-2 px-2 py-3 sm:col-span-1">
                                        <dt className="text-[12px] text-text-muted">
                                            Diperbarui
                                        </dt>
                                        <dd className="mt-0.5 text-[14px] font-semibold text-text-primary">
                                            {formatDate(release.uploaded_at)}
                                        </dd>
                                    </div>
                                </dl>

                                {inAppVersion !== null && (
                                    <p className="mt-4 flex items-start gap-2 rounded-lg bg-surface-muted px-3.5 py-2.5 text-[13px] text-text-secondary">
                                        <Smartphone className="mt-0.5 h-4 w-4 shrink-0 text-navy" />
                                        {upToDate
                                            ? `Anda sudah memakai versi terbaru, ${inAppVersion}.`
                                            : `Anda memakai versi ${inAppVersion}. Unduh versi ${release.version_name} untuk memperbarui.`}
                                    </p>
                                )}

                                {device === "iphone" && (
                                    <p className="mt-4 rounded-lg bg-surface-muted px-3.5 py-2.5 text-[13px] text-text-secondary">
                                        Aplikasi ini khusus HP Android. Di
                                        iPhone, buka crm.junso.id di Safari,
                                        ketuk tombol Bagikan, lalu pilih Tambah
                                        ke Layar Utama.
                                    </p>
                                )}

                                <div className="mt-5">
                                    {loggedIn ? (
                                        <a
                                            href={downloadUrl}
                                            className="flex h-12 w-full items-center justify-center gap-2 rounded-lg bg-navy text-[15px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover"
                                        >
                                            <Download className="h-5 w-5" />
                                            Unduh APK versi{" "}
                                            {release.version_name}
                                        </a>
                                    ) : (
                                        <>
                                            <a
                                                href="/unduh-aplikasi/masuk"
                                                className="flex h-12 w-full items-center justify-center gap-2 rounded-lg bg-navy text-[15px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover"
                                            >
                                                <LogIn className="h-5 w-5" />
                                                Masuk untuk mengunduh
                                            </a>
                                            <p className="mt-2 flex items-center justify-center gap-1.5 text-[12.5px] text-text-muted">
                                                <ShieldCheck className="h-4 w-4" />
                                                File hanya bisa diunduh oleh
                                                akun tim Junso.
                                            </p>
                                        </>
                                    )}
                                </div>

                                {release.notes.trim() !== "" && (
                                    <div className="mt-5 border-t border-border-subtle pt-4">
                                        <p className="text-[12.5px] font-medium text-text-muted">
                                            Yang baru di versi{" "}
                                            {release.version_name}
                                        </p>
                                        <p className="mt-1 text-[13.5px] whitespace-pre-line text-text-secondary">
                                            {release.notes}
                                        </p>
                                    </div>
                                )}
                            </>
                        )}
                    </section>

                    {device === "computer" && (
                        <section className="rounded-[10px] border border-border-subtle bg-surface p-5">
                            <p className="flex items-center gap-2 text-[14px] font-semibold text-text-primary">
                                <Monitor className="h-4 w-4 text-navy" />
                                Sedang membuka dari komputer?
                            </p>
                            <p className="mt-1.5 text-[13px] text-text-muted">
                                Buka alamat ini di HP Android, atau kirim
                                tautannya ke HP lewat WhatsApp.
                            </p>
                            <div className="mt-3 flex items-center gap-2">
                                <code className="min-w-0 flex-1 truncate rounded-lg bg-surface-muted px-3 py-2 text-[13px] text-text-primary">
                                    {pageUrl}
                                </code>
                                <button
                                    type="button"
                                    onClick={copyLink}
                                    className="inline-flex h-9 shrink-0 items-center gap-1.5 rounded-lg border border-border-subtle px-3 text-[13px] font-medium text-text-secondary hover:bg-surface-muted"
                                >
                                    {copied ? (
                                        <Check className="h-4 w-4" />
                                    ) : (
                                        <Copy className="h-4 w-4" />
                                    )}
                                    {copied ? "Tersalin" : "Salin"}
                                </button>
                            </div>
                        </section>
                    )}

                    <section className="rounded-[10px] border border-border-subtle bg-surface p-5">
                        <h2 className="text-[15px] font-semibold text-text-primary">
                            Cara memasang
                        </h2>
                        <ol className="mt-3 space-y-3">
                            {STEPS.map((step, index) => (
                                <li key={step.title} className="flex gap-3">
                                    <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-navy text-[12px] font-semibold text-white">
                                        {index + 1}
                                    </span>
                                    <div>
                                        <p className="text-[13.5px] font-medium text-text-primary">
                                            {step.title}
                                        </p>
                                        <p className="text-[13px] text-text-muted">
                                            {step.body}
                                        </p>
                                    </div>
                                </li>
                            ))}
                        </ol>
                        <p className="mt-4 rounded-lg bg-surface-muted px-3.5 py-2.5 text-[13px] text-text-secondary">
                            Cukup pasang sekali. Versi berikutnya ditawarkan
                            otomatis saat aplikasi dibuka.
                        </p>
                    </section>

                    <section className="rounded-[10px] border border-border-subtle bg-surface p-5">
                        <h2 className="flex items-center gap-2 text-[15px] font-semibold text-text-primary">
                            <BellRing className="h-4 w-4 text-navy" />
                            Notifikasi sesuai akun
                        </h2>
                        <ul className="mt-3 space-y-2.5">
                            {ROLES.map((role) => (
                                <li key={role.name} className="text-[13px]">
                                    <span className="font-medium text-text-primary">
                                        {role.name}
                                    </span>
                                    <span className="text-text-muted">
                                        {" "}
                                        · {role.body}
                                    </span>
                                </li>
                            ))}
                        </ul>
                        <p className="mt-3 text-[13px] text-text-muted">
                            Setiap notifikasi menyebut asalnya, misalnya NOT ·
                            Grup atau Update Tim · Semua Orang. Suara notifikasi
                            bisa dibisukan dari ikon speaker di bilah atas
                            aplikasi.
                        </p>
                    </section>
                </div>
            </div>
        </>
    );
}
