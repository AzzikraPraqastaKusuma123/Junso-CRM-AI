import { createInertiaApp, router } from "@inertiajs/react";
import CrmLayout from "@/layouts/crm-layout";
import NotAppLayout from "@/layouts/not-app-layout";
import { isNotAppMode } from "@/lib/not-app-mode";

// Layar muat saat pindah halaman / menyimpan data. Muncul hanya bila proses
// lebih dari 200 ms supaya perpindahan cepat tidak berkedip. Pembaruan latar
// (partial reload, prefetch, async) tidak memunculkan layar muat.
if (typeof window !== "undefined") {
    let timer: number | undefined;
    const loader = () => document.getElementById("junso-loader");

    router.on("start", (event) => {
        const visit = event.detail.visit;
        if (
            visit.only.length > 0 ||
            visit.async ||
            visit.prefetch ||
            !visit.showProgress
        ) {
            return;
        }
        // Aplikasi HP NOT: pindah tab dan filter tanpa layar muat penuh.
        if (
            visit.method === "get" &&
            ["/tasks", "/account/security"].includes(visit.url.pathname) &&
            isNotAppMode()
        ) {
            return;
        }
        window.clearTimeout(timer);
        timer = window.setTimeout(() => {
            const el = loader();
            if (el) {
                el.querySelector(".jl-text")!.textContent =
                    visit.method === "get" ? "Memuat halaman…" : "Menyimpan…";
                el.classList.add("is-nav");
                el.classList.remove("is-hidden");
            }
        }, 200);
    });

    // File yang dijatuhkan di luar area unggah diabaikan, supaya browser tidak
    // mencoba membuka file lokal (file:///) dan memunculkan Security Error.
    // Area unggah (tugas, avatar) menangani drop-nya sendiri lebih dulu.
    const ignoreStrayFileDrop = (e: DragEvent) => {
        if (
            e.dataTransfer &&
            Array.from(e.dataTransfer.types).includes("Files")
        ) {
            e.preventDefault();
        }
    };
    window.addEventListener("dragover", ignoreStrayFileDrop);
    window.addEventListener("drop", ignoreStrayFileDrop);

    router.on("finish", () => {
        window.clearTimeout(timer);
        loader()?.classList.add("is-hidden");
    });
}

if (
    typeof window !== "undefined" &&
    "serviceWorker" in navigator &&
    !window.location.pathname.startsWith("/f/") &&
    !window.location.pathname.startsWith("/klaim-poin")
) {
    window.addEventListener("load", () => {
        navigator.serviceWorker
            .register("/sw.js")
            .then((reg) => {
                if (reg.waiting) {
                    window.dispatchEvent(
                        new CustomEvent("junso:sw-waiting", { detail: reg }),
                    );
                }
                reg.addEventListener("updatefound", () => {
                    const installing = reg.installing;
                    if (!installing) {
                        return;
                    }
                    installing.addEventListener("statechange", () => {
                        if (
                            installing.state === "installed" &&
                            navigator.serviceWorker.controller
                        ) {
                            window.dispatchEvent(
                                new CustomEvent("junso:sw-waiting", {
                                    detail: reg,
                                }),
                            );
                        }
                    });
                });
            })
            .catch(() => undefined);
    });
}

createInertiaApp({
    title: (title) => {
        if (title && title.includes("JUNSO Official")) return title;
        if (
            isNotAppMode() &&
            /^\/(tasks|account)/.test(window.location.pathname)
        ) {
            return title ? `${title} — NOT Junso` : "NOT Junso";
        }
        return title ? `${title} — CRM Junso` : "CRM Junso";
    },
    layout: (name) => {
        if (name.startsWith("auth/") || name.startsWith("public/")) {
            return undefined;
        }
        // Aplikasi HP NOT Junso: halaman NOT dan Profil Akun tanpa menu CRM lain.
        if (
            ["tasks/index", "account/security"].includes(name) &&
            isNotAppMode()
        ) {
            return NotAppLayout;
        }
        return CrmLayout;
    },
    progress: {
        color: "#2C3B7E",
    },
});
