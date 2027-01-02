import { createInertiaApp } from "@inertiajs/react";
import { ErrorBoundary } from "@/components/error-boundary";
import { installDropGuard } from "@/lib/drop-guard";

// Studio Editor AI di dalam CRM, dengan aplikasi terpisah dari menu CRM.
// Hanya halaman Studio yang dimuat di sini, jadi dasbor CRM tidak ikut berat.
if (typeof window !== "undefined") {
    // File atau tautan file:/// yang dijatuhkan di luar area unggah tidak dibuka browser.
    installDropGuard();
}

createInertiaApp({
    pages: "./studio/pages",
    title: (title) =>
        title ? `${title} · Studio Editor AI Junso` : "Studio Editor AI Junso",
    withApp: (app) => <ErrorBoundary>{app}</ErrorBoundary>,
    progress: { color: "#F2B544" },
});
