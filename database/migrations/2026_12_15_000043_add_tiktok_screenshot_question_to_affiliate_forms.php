<?php

use App\Services\AffiliateFormService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Formulir affiliate yang sudah ada mendapat pertanyaan "SS profil TikTok", tepat setelah
 * pertanyaan username TikTok. Formulir yang sudah punya pertanyaan Gambar tidak diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('affiliate_forms')->get(['id', 'fields']) as $form) {
            $fields = json_decode((string) $form->fields, true);
            if (! is_array($fields)) {
                continue;
            }
            $hasImage = collect($fields)->contains(fn ($f): bool => is_array($f) && ($f['type'] ?? '') === 'image');
            $keyTaken = collect($fields)->contains(fn ($f): bool => is_array($f) && ($f['key'] ?? '') === 'tiktok_screenshot');
            if ($hasImage || $keyTaken) {
                continue;
            }

            $at = count($fields);
            foreach ($fields as $i => $f) {
                if (is_array($f) && (($f['system_map'] ?? '') === 'tiktok_username' || ($f['key'] ?? '') === 'tiktok_username')) {
                    $at = $i + 1;
                    break;
                }
            }
            array_splice($fields, $at, 0, [AffiliateFormService::screenshotField()]);

            DB::table('affiliate_forms')->where('id', $form->id)->update([
                'fields' => json_encode(array_values($fields), JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('affiliate_forms')->get(['id', 'fields']) as $form) {
            $fields = json_decode((string) $form->fields, true);
            if (! is_array($fields)) {
                continue;
            }
            $kept = array_values(array_filter(
                $fields,
                fn ($f): bool => ! (is_array($f) && ($f['key'] ?? '') === 'tiktok_screenshot' && ($f['type'] ?? '') === 'image'),
            ));
            if (count($kept) !== count($fields)) {
                DB::table('affiliate_forms')->where('id', $form->id)->update(['fields' => json_encode($kept, JSON_UNESCAPED_UNICODE)]);
            }
        }
    }
};
