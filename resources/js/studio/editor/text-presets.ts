import type { Clip } from "./types";

/** Template teks siap pakai supaya tidak perlu mengatur satu per satu. */
export const TEXT_PRESETS: {
    label: string;
    sample: string;
    patch: Partial<Clip>;
}[] = [
    {
        label: "Judul besar",
        sample: "Judul besar",
        patch: {
            fontSize: 110,
            textStyle: "outline",
            color: "#ffffff",
            bold: true,
            y: 0.25,
        },
    },
    {
        label: "Subtitle",
        sample: "Teks yang diucapkan",
        patch: {
            fontSize: 56,
            textStyle: "box",
            color: "#ffffff",
            bold: true,
            y: 0.78,
        },
    },
    {
        label: "Harga promo",
        sample: "Harga promo",
        patch: {
            fontSize: 96,
            textStyle: "box",
            color: "#f2b544",
            bold: true,
            y: 0.6,
        },
    },
    {
        label: "Ajakan",
        sample: "Pesan sekarang",
        patch: {
            fontSize: 72,
            textStyle: "box",
            color: "#ffffff",
            bold: true,
            y: 0.72,
            animIn: "pop",
        },
    },
    {
        label: "Catatan kecil",
        sample: "Catatan kecil",
        patch: {
            fontSize: 40,
            textStyle: "plain",
            color: "#ffffff",
            bold: false,
            y: 0.9,
        },
    },
];

/** Warna brand JUNSO dan warna dasar yang aman dibaca di video. */
export const BRAND_COLORS = [
    { value: "#ffffff", label: "Putih" },
    { value: "#f2b544", label: "Kuning Junso" },
    { value: "#09103a", label: "Navy Junso" },
    { value: "#000000", label: "Hitam" },
];
