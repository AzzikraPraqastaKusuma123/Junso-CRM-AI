import { createInertiaApp, router } from "@inertiajs/react";
import { ErrorBoundary } from "@/components/error-boundary";
import CrmLayout from "@/layouts/crm-layout";
import NotAppLayout from "@/layouts/not-app-layout";
import {
    installAutoUpdateHooks,
    scheduleAutoUpdate,
} from "@/lib/auto-updater";
import { installDropGuard } from "@/lib/drop-guard";
import { installEditorDeviceGuard } from "@/lib/editor-device-guard";
import { isNotAppMode } from "@/lib/not-app-mode";

// Layar muat saat pindah halaman / menyimpan data. Muncul hanya bila proses
// lebih dari 200 ms supaya perpindahan cepat tidak berkedip. Pembaruan latar
// (partial reload, prefetch, async) tidak memunculkan layar muat.
if (typeof window !== "undefined") {
    // Tandai lingkungan Android APK lebih awal (berlaku untuk CrmLayout maupun NotAppLayout).
    if (
        (window as unknown as { JunsoAndroid?: unknown }).JunsoAndroid ||
        navigator.userAgent.includes("JunsoNotAndroid")
    ) {
        document.body.dataset.androidApp = "1";
    }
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
                const label = el.querySelector(".jl-text");
                if (label) {
                    label.textContent =
                        visit.method === "get" ? "Memuat halaman…" : "Menyimpan…";
                }
                el.classList.add("is-nav");
                el.classList.remove("is-hidden");
            }
        }, 200);
    });

    // Tampilkan notifikasi ramah pengguna saat koneksi terputus atau sesi kedaluwarsa (419).
    const showGlobalNotice = (text: string) => {
        const existing = document.getElementById("junso-global-notice");
        existing?.remove();
        const box = document.createElement("div");
        box.id = "junso-global-notice";
        box.setAttribute("role", "alert");
        box.style.cssText =
            "position:fixed;bottom:5.5rem;left:50%;transform:translateX(-50%);z-index:9998;max-width:min(92vw,420px);padding:10px 14px;border-radius:10px;background:#09103A;color:#fff;font-size:13px;font-weight:500;box-shadow:0 10px 24px rgba(9,16,58,.24);text-align:center;";
        box.textContent = text;
        document.body.appendChild(box);
        window.setTimeout(() => box.remove(), 5000);
    };

    router.on("httpException", (event) => {
        const status = event.detail.response?.status;
        if (status === 419) {
            event.preventDefault();
            showGlobalNotice(
                "Sesi formulir kedaluwarsa. Menyegarkan halaman…",
            );
            window.setTimeout(() => window.location.reload(), 700);
        }
    });

    router.on("networkError", (event) => {
        event.preventDefault();
        window.clearTimeout(timer);
        loader()?.classList.add("is-hidden");
        showGlobalNotice(
            "Koneksi ke server terputus. Periksa internet Anda lalu coba lagi.",
        );
    });

    // File, gambar, atau tautan file:/// yang dijatuhkan di luar area unggah diabaikan,
    // supaya browser tidak mencoba membukanya dan memunculkan Security Error.
    installDropGuard();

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
    title: (title) =>
        title && title.includes("JUNSO Official") ? title : "CRM Junso",
    withApp: (app) => <ErrorBoundary>{app}</ErrorBoundary>,
    layout: (name) => {
        if (
            name === "error" ||
            name.startsWith("auth/") ||
            name.startsWith("public/")
        ) {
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
