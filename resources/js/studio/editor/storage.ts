import type { Asset, AssetKind } from "./types";

/**
 * File video, foto, dan audio mentah disimpan di penyimpanan browser (OPFS), bukan di hosting.
 * Server hanya menyimpan susunan proyek. Ruang hosting tetap aman dan unggahan besar tidak perlu.
 */
async function projectDir(
    projectId: string,
): Promise<FileSystemDirectoryHandle> {
    const root = await navigator.storage.getDirectory();
    return root.getDirectoryHandle(`proyek-${projectId}`, { create: true });
}

export function storageSupported(): boolean {
    return (
        typeof navigator !== "undefined" && !!navigator.storage?.getDirectory
    );
}

export async function saveAssetFile(
    projectId: string,
    assetId: string,
    file: File,
): Promise<void> {
    const dir = await projectDir(projectId);
    const handle = await dir.getFileHandle(assetId, { create: true });
    const writable = await handle.createWritable();
    await writable.write(file);
    await writable.close();
}

export async function loadAssetFile(
    projectId: string,
    assetId: string,
): Promise<File | null> {
    try {
        const dir = await projectDir(projectId);
        const handle = await dir.getFileHandle(assetId);
        return await handle.getFile();
    } catch {
        return null;
    }
}

export async function removeAssetFile(
    projectId: string,
    assetId: string,
): Promise<void> {
    try {
        const dir = await projectDir(projectId);
        await dir.removeEntry(assetId);
    } catch {
        // File memang sudah tidak ada.
    }
}

/** Ambil file dari server editor, misalnya foto produk CRM, lalu simpan juga di browser. */
export async function fetchRemoteFile(
    projectId: string,
    asset: Asset,
): Promise<File | null> {
    if (!asset.src || !asset.src.startsWith("/")) return null;
    try {
        const res = await fetch(asset.src, { credentials: "same-origin" });
        if (!res.ok) return null;
        const blob = await res.blob();
        if (
            !blob.type.startsWith("image/") &&
            !blob.type.startsWith("video/") &&
            !blob.type.startsWith("audio/")
        )
            return null;
        const file = new File([blob], asset.name, { type: blob.type });
        await saveAssetFile(projectId, asset.id, file);
        return file;
    } catch {
        return null;
    }
}

export function kindOf(file: File): AssetKind | null {
    if (file.type.startsWith("video/")) return "video";
    if (file.type.startsWith("image/")) return "image";
    if (file.type.startsWith("audio/")) return "audio";
    return null;
}

/** Baca durasi dan ukuran file media. */
export function probe(file: File, kind: AssetKind, id: string): Promise<Asset> {
    const url = URL.createObjectURL(file);
    const base = { id, name: file.name, kind, size: file.size };
    return new Promise((resolve, reject) => {
        const done = (asset: Asset) => {
            URL.revokeObjectURL(url);
            resolve(asset);
        };
        const fail = () => {
            URL.revokeObjectURL(url);
            reject(new Error(`File ${file.name} tidak bisa dibaca browser.`));
        };
        if (kind === "image") {
            const img = new Image();
            img.onload = () =>
                done({
                    ...base,
                    duration: 3,
                    width: img.naturalWidth,
                    height: img.naturalHeight,
                });
            img.onerror = fail;
            img.src = url;
            return;
        }
        const el = document.createElement(kind === "video" ? "video" : "audio");
        el.preload = "metadata";
        el.onloadedmetadata = () => {
            const v = el as HTMLVideoElement;
            done({
                ...base,
                duration: Number.isFinite(el.duration) ? el.duration : 0,
                width: kind === "video" ? v.videoWidth : undefined,
                height: kind === "video" ? v.videoHeight : undefined,
            });
        };
        el.onerror = fail;
        el.src = url;
    });
}

/**
 * Minta browser menyimpan file proyek secara permanen, supaya tidak dihapus otomatis saat disk hampir penuh.
 * Chrome memutuskan sendiri tanpa jendela izin. Hasilnya dipakai untuk peringatan di layar.
 */
export async function ensurePersistent(): Promise<boolean> {
    try {
        if (!navigator.storage?.persist) return false;
        if (await navigator.storage.persisted()) return true;
        return await navigator.storage.persist();
    } catch {
        return false;
    }
}

export type StorageInfo = { used: number; free: number; persisted: boolean };

/** Ruang penyimpanan browser yang terpakai dan yang masih tersisa untuk situs ini. */
export async function storageInfo(): Promise<StorageInfo | null> {
    try {
        const est = await navigator.storage.estimate();
        const persisted = (await navigator.storage.persisted?.()) ?? false;
        return {
            used: est.usage ?? 0,
            free: Math.max(0, (est.quota ?? 0) - (est.usage ?? 0)),
            persisted,
        };
    } catch {
        return null;
    }
}

export const formatBytes = (n: number): string =>
    n >= 1024 ** 3
        ? `${(n / 1024 ** 3).toFixed(1)} GB`
        : n >= 1024 ** 2
          ? `${Math.round(n / 1024 ** 2)} MB`
          : `${Math.max(1, Math.round(n / 1024))} KB`;

/**
 * File tujuan ekspor di penyimpanan browser. Video ditulis bertahap ke disk,
 * bukan ditampung utuh di memori, supaya tab tidak tertutup saat video panjang.
 */
export async function exportFileHandle(
    projectId: string,
): Promise<FileSystemFileHandle> {
    const dir = await projectDir(projectId);
    return dir.getFileHandle("__ekspor.mp4", { create: true });
}
