import { useEffect, useRef } from "react";

// Satu penanda riwayat per jendela. Disimpan di luar komponen karena halaman NOT
// bisa dipasang ulang saat pindah kunjungan, sedangkan riwayat browser tetap ada.
let armed = false;

function arm(): void {
    window.history.pushState(window.history.state, "", window.location.href);
    armed = true;
}

/**
 * Tombol kembali HP di aplikasi NOT: menutup lapisan teratas, misalnya foto, chat, atau tab,
 * dan baru keluar aplikasi dari daftar chat.
 *
 * @param layers Jumlah lapisan yang sedang terbuka. 0 berarti daftar chat.
 * @param closeTop Menutup satu lapisan teratas.
 */
export function useNotAppBack(layers: number, closeTop: () => void): void {
    const latest = useRef({ layers, closeTop });
    useEffect(() => {
        latest.current = { layers, closeTop };
    });

    useEffect(() => {
        if (layers > 0 && !armed) {
            arm();
        }
    }, [layers]);

    useEffect(() => {
        // Fase capture supaya berjalan sebelum Inertia, yang akan memuat ulang data lama dari riwayat.
        const onPop = (e: PopStateEvent) => {
            if (!armed) {
                return;
            }
            armed = false;
            e.stopImmediatePropagation();
            const open = latest.current.layers;
            if (open === 0) {
                // Lapisan sudah ditutup lewat tombol di layar: teruskan langkah kembali.
                window.history.back();
                return;
            }
            latest.current.closeTop();
            if (open > 1) {
                arm();
            }
        };
        window.addEventListener("popstate", onPop, true);
        return () => window.removeEventListener("popstate", onPop, true);
    }, []);
}
