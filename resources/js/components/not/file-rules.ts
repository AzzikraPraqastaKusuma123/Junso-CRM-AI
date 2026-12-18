/** Aturan file NOT yang sama di halaman NOT dan jendela Kirim Note. Server memeriksa ulang aturan ini. */

/** Ekstensi video, dipakai untuk mengenali video yang jenisnya tidak terbaca browser. */
export const VIDEO_EXTENSIONS = [
    "mp4",
    "m4v",
    "mov",
    "qt",
    "webm",
    "mkv",
    "avi",
    "wmv",
    "asf",
    "flv",
    "f4v",
    "3gp",
    "3g2",
    "mpeg",
    "mpg",
    "mpe",
    "m2v",
    "ts",
    "mts",
    "m2ts",
    "ogv",
    "ogg",
    "vob",
    "hevc",
    "h264",
    "h265",
    "mxf",
    "dv",
    "rm",
    "rmvb",
    "divx",
    "xvid",
    "mod",
    "tod",
    "insv",
    "lrv",
];
/** File apa pun boleh dikirim, kecuali program dan skrip yang bisa dijalankan. */
export const BLOCKED_EXTENSIONS = [
    "exe",
    "msi",
    "msp",
    "bat",
    "cmd",
    "com",
    "scr",
    "pif",
    "cpl",
    "msc",
    "dll",
    "sys",
    "drv",
    "ps1",
    "psm1",
    "vbs",
    "vbe",
    "js",
    "jse",
    "mjs",
    "wsf",
    "wsh",
    "hta",
    "jar",
    "reg",
    "lnk",
    "inf",
    "php",
    "phtml",
    "phar",
    "php3",
    "php4",
    "php5",
    "php7",
    "php8",
    "pht",
    "sh",
    "bash",
    "cgi",
    "pl",
    "py",
    "htaccess",
    "gadget",
    "application",
    "appref-ms",
    "ws",
    "scf",
    "url",
];
export const DOC_MAX_MB = 50;
export const VIDEO_MAX_MB = 200;
/** Jumlah file paling banyak dalam sekali kirim. */
export const MAX_FILES = 20;

export function isVideoFile(file: File): boolean {
    const ext = file.name.split(".").pop()?.toLowerCase() ?? "";
    return file.type.startsWith("video/") || VIDEO_EXTENSIONS.includes(ext);
}

/** Cek ukuran sebelum dikirim supaya tidak menunggu lama lalu ditolak server. */
export function attachmentProblem(file: File): string | null {
    const parts = file.name.toLowerCase().split(".").slice(1);
    if (parts.some((p) => BLOCKED_EXTENSIONS.includes(p))) {
        return `${file.name} tidak bisa dikirim. File program atau skrip seperti EXE, BAT, PHP, atau JS ditolak demi keamanan.`;
    }
    const mb = file.size / (1024 * 1024);
    if (isVideoFile(file)) {
        return mb > VIDEO_MAX_MB
            ? `Video ${file.name} ${formatBytes(file.size)} terlalu besar. Maksimal ${VIDEO_MAX_MB} MB.`
            : null;
    }
    return mb > DOC_MAX_MB
        ? `${file.name} ${formatBytes(file.size)} terlalu besar. File maksimal ${DOC_MAX_MB} MB, video maksimal ${VIDEO_MAX_MB} MB.`
        : null;
}

export function formatBytes(bytes: number | null | undefined): string {
    const n = Number(bytes ?? 0);
    if (!n) return "";
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${Math.round(n / 1024)} KB`;
    return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}
