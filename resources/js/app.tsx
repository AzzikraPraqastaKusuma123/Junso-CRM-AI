import { createInertiaApp, router } from "@inertiajs/react";
import CrmLayout from "@/layouts/crm-layout";
import NotAppLayout from "@/layouts/not-app-layout";
import {
    installAutoUpdateHooks,
    scheduleAutoUpdate,
} from "@/lib/auto-updater";
import { installEditorDeviceGuard } from "@/lib/editor-device-guard";
import { isNotAppMode } from "@/lib/not-app-mode";

// Layar muat saat pindah halaman / menyimpan data. Muncul hanya bila proses
// lebih dari 200 ms supaya perpindahan cepat tidak berkedip. Pembaruan latar
// (partial reload, prefetch, async) tidak memunculkan layar muat.
if (typeof window !== "undefined") {
    // Studio Editor AI hanya untuk komputer: HP dan jendela kecil dapat pemberitahuan.
    installEditorDeviceGuard();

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

    installAutoUpdateHooks();

    // Deteksi HP lipat (Viewport Segments API) secara progresif tanpa media query eksperimental di CSS.
    const syncFoldPosture = () => {
        const segs = (
            window as unknown as {
                viewport?: { segments?: DOMRectReadOnly[] };
            }
        ).viewport?.segments;
        if (!Array.isArray(segs) || segs.length < 2) {
            delete document.documentElement.dataset.foldPosture;
            return;
        }
        const [a, b] = segs;
        if (Math.abs(a.left - b.left) > Math.abs(a.top - b.top)) {
            document.documentElement.dataset.foldPosture = "book";
        } else {
            document.documentElement.dataset.foldPosture = "tabletop";
        }
    };
    window.addEventListener("load", syncFoldPosture, { once: true });
    window.addEventListener("resize", syncFoldPosture, { passive: true });
}

if (
    typeof window !== "undefined" &&
    "serviceWorker" in navigator &&
    !window.location.pathname.startsWith("/f/") &&
    !window.location.pathname.startsWith("/klaim-poin")
) {
    window.addEventListener("load", () => {
        let hadController = Boolean(navigator.serviceWorker.controller);
        navigator.serviceWorker.addEventListener("controllerchange", () => {
            if (hadController) {
                scheduleAutoUpdate();
            }
            hadController = true;
        });

        navigator.serviceWorker
            .register("/sw.js")
            .then((reg) => {
                if (reg.waiting && navigator.serviceWorker.controller) {
                    scheduleAutoUpdate({ waitingReg: reg });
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
                            scheduleAutoUpdate({ waitingReg: reg });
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
        return "CRM Junso";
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
