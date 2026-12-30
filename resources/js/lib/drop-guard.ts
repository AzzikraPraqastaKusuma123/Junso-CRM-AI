/**
 * Penjaga seret dan lepas di tingkat jendela.
 *
 * Bila file, gambar, atau tautan dijatuhkan di luar area unggah, browser mencoba membukanya.
 * Aplikasi seperti editor kode atau panel screenshot mengirim alamat file:/// sebagai tautan,
 * sehingga Firefox memunculkan Security Error. Penjaga ini membatalkan aksi bawaan itu.
 * Area unggah tetap menangani drop-nya sendiri lebih dulu, dan teks biasa tetap bisa
 * dijatuhkan ke kolom ketik.
 */

const LINK_TYPES = ["text/uri-list", "text/x-moz-url"];

function isEditable(target: EventTarget | null): boolean {
    if (!(target instanceof Element)) {
        return false;
    }
    const field = target.closest("input, textarea, [contenteditable]");
    if (!field) {
        return false;
    }
    if (field instanceof HTMLInputElement) {
        return !["file", "checkbox", "radio", "button", "submit"].includes(
            field.type,
        );
    }
    return (
        !(field instanceof HTMLElement) ||
        field.getAttribute("contenteditable") !== "false"
    );
}

function kinds(e: DragEvent): { files: boolean; link: boolean } {
    const types = Array.from(e.dataTransfer?.types ?? []);
    return {
        files: types.includes("Files"),
        link: types.some((t) => LINK_TYPES.includes(t)),
    };
}

function droppedLocalPath(e: DragEvent): boolean {
    const data = e.dataTransfer;
    if (!data) {
        return false;
    }
    const text = `${data.getData("text/uri-list")}\n${data.getData("text/plain")}`;
    return /(^|\s)file:\/\//i.test(text);
}

export function installDropGuard(): void {
    window.addEventListener("dragover", (e) => {
        const { files, link } = kinds(e);
        if (files || (link && !isEditable(e.target))) {
            e.preventDefault();
        }
    });

    window.addEventListener("drop", (e) => {
        const { files, link } = kinds(e);
        if (files) {
            e.preventDefault();
            return;
        }
        if (!link) {
            return;
        }
        // Tautan web boleh dijatuhkan ke kolom ketik, tetapi alamat file lokal tidak.
        if (!isEditable(e.target) || droppedLocalPath(e)) {
            e.preventDefault();
        }
    });
}
