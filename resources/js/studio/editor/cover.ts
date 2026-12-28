const COVER = "__sampul.jpg";

/** Simpan sampul proyek di laptop ini untuk daftar proyek. */
export async function saveCover(projectId: string, blob: Blob): Promise<void> {
    const root = await navigator.storage.getDirectory();
    const dir = await root.getDirectoryHandle(`proyek-${projectId}`, {
        create: true,
    });
    const handle = await dir.getFileHandle(COVER, { create: true });
    const out = await handle.createWritable();
    await out.write(blob);
    await out.close();
}

export async function loadCover(projectId: string): Promise<File | null> {
    try {
        const root = await navigator.storage.getDirectory();
        const dir = await root.getDirectoryHandle(`proyek-${projectId}`);
        const file = await (await dir.getFileHandle(COVER)).getFile();
        return file.size > 0 ? file : null;
    } catch {
        return null;
    }
}
