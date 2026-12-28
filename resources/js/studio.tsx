import { createInertiaApp } from "@inertiajs/react";

// Studio Editor AI di dalam CRM, dengan aplikasi terpisah dari menu CRM.
// Hanya halaman Studio yang dimuat di sini, jadi dasbor CRM tidak ikut berat.
createInertiaApp({
    pages: "./studio/pages",
    title: (title) =>
        title ? `${title} · Studio Editor AI Junso` : "Studio Editor AI Junso",
    progress: { color: "#F2B544" },
});
