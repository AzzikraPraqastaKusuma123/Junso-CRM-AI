/**
 * Format harga integer rupiah untuk tampilan: 279000 → "Rp 279.000".
 * Uang SELALU integer rupiah tanpa desimal (CLAUDE.md).
 */
export function formatRupiah(amount: number): string {
    return `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount)}`;
}
