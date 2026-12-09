<?php

namespace App\Support;

/**
 * Merapikan teks tulisan AI sebelum tampil ke pengguna:
 * - buang karakter aksara asing/rusak yang kadang muncul dari model (mis. "Konྟen"),
 * - ganti simbol "&" menjadi "dan",
 * - lebur penjelasan dalam kurung menjadi bagian kalimat ("X (Y)" -> "X, Y"),
 *   kecuali satuan pendek (Rp, WIB, pcs, %) dan tautan markdown.
 */
final class CleanText
{
    private const KEEP_IN_PARENS = '/^(rp|wib|pcs|%|unit|x)$/i';

    /** True bila teks memuat aksara non-Latin (tanda keluaran model yang rusak). */
    public static function hasForeignGlyphs(string $text): bool
    {
        return preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $text) === 1;
    }

    public static function polish(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        // Hanya aksara Latin + simbol umum (angka, tanda baca, emoji) yang dipertahankan.
        $text = (string) preg_replace('/[^\p{Latin}\p{Common}\p{Inherited}]/u', '', $text);

        $text = (string) preg_replace('/(?<=\S) & (?=\S)/u', ' dan ', $text);
        $text = (string) preg_replace('/(?<=\S) &amp; (?=\S)/u', ' dan ', $text);

        // Penjelasan dalam kurung (didahului spasi, jadi tautan markdown "](url)" tidak tersentuh).
        $text = (string) preg_replace_callback(
            '/ \(([^()\n]{1,160})\)/u',
            function (array $m): string {
                $inner = trim($m[1]);
                if (preg_match(self::KEEP_IN_PARENS, trim($inner, '* ')) === 1) {
                    return $m[0];
                }

                return ', '.$inner;
            },
            $text,
        );

        // Rapikan tanda baca hasil peleburan.
        $text = (string) preg_replace('/,\s*([.,;:!?])/u', '$1', $text);
        $text = (string) preg_replace('/,\s*,/u', ',', $text);
        $text = (string) preg_replace('/(^|\n)(\s*[-*]?\s*),\s*/u', '$1$2', $text);
        $text = (string) preg_replace('/[ \t]{2,}/u', ' ', $text);

        return $text;
    }
}
