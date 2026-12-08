<?php

namespace App\Http\Controllers;

use App\Enums\ChannelCode;
use App\Models\AffiliateLinkClick;
use App\Models\AffiliateSubmission;
use App\Models\AffiliateTrackingLink;
use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\MasterSku;
use App\Models\TikTokAffiliateOrder;
use App\Services\Channels\TikTokShopAdapter;
use App\Services\CrmSettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Kelola Affiliate Tracking Links + Redirect Pelacak Klik Publik (`/t/{code}`).
 *
 * - Publik (`/t/{code}`): nol login, nol CRM shell, catat klik real-time (total & unik)
 *   lalu langsung 302 redirect ke URL tujuan / TikTok Share Link.
 * - CRM (`/affiliates/tracking-links`): Owner & Administrator dapat membuat,
 *   aktifkan/nonaktifkan, panggil TikTok Tracking Link API (Scope 1873988 / 890884),
 *   dan menghapus link. Karyawan dapat melihat, menyalin, & membagikan link lewat WA.
 */
class AffiliateTrackingLinkController extends Controller
{
    public function redirect(Request $request, string $code): RedirectResponse
    {
        $link = AffiliateTrackingLink::query()
            ->where('code', $code)
            ->where('is_active', true)
            ->first();

        if ($link === null) {
            abort(404, 'Link affiliate tidak ditemukan atau sudah dinonaktifkan.');
        }

        $ip = (string) ($request->ip() ?? '0.0.0.0');
        $ipHash = hash('sha256', $ip.'|'.config('app.key'));
        $ua = mb_substr((string) ($request->userAgent() ?? ''), 0, 255);
        $referer = mb_substr((string) ($request->headers->get('referer') ?? ''), 0, 500) ?: null;
        $device = $this->detectDevice($ua);

        DB::transaction(function () use ($link, $ipHash, $ua, $referer, $device): void {
            $alreadyClicked = AffiliateLinkClick::query()
                ->where('affiliate_tracking_link_id', $link->id)
                ->where('ip_hash', $ipHash)
                ->exists();

            AffiliateLinkClick::query()->create([
                'affiliate_tracking_link_id' => $link->id,
                'ip_hash' => $ipHash,
                'referer' => $referer,
                'user_agent' => $ua !== '' ? $ua : null,
                'device_type' => $device,
                'clicked_at' => now(),
            ]);

            $link->increment('clicks_total');
            if (! $alreadyClicked) {
                $link->increment('unique_clicks');
            }
            $link->forceFill(['last_clicked_at' => now()])->saveQuietly();
        });

        return redirect()->away($link->resolvedRedirectUrl(), 302)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    public function store(
        Request $request,
        TikTokShopAdapter $tiktok,
        CrmSettingsService $settings,
    ): RedirectResponse {
        $validated = $request->validate([
            'affiliate_submission_id' => ['nullable', 'integer', 'exists:affiliate_submissions,id'],
            'master_sku_id' => ['nullable', 'integer', 'exists:master_skus,id'],
            'creator_username' => ['nullable', 'string', 'max:80'],
            'title' => ['required', 'string', 'max:160'],
            'channel' => ['required', Rule::in(array_keys(AffiliateTrackingLink::CHANNELS))],
            'destination_url' => ['nullable', 'string', 'max:1000', 'url:http,https'],
            'code' => ['nullable', 'string', 'min:3', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', 'unique:affiliate_tracking_links,code'],
            'utm_campaign' => ['nullable', 'string', 'max:100'],
            'tiktok_material_id' => ['nullable', 'string', 'max:120'],
            'generate_tiktok_link' => ['nullable', 'boolean'],
        ], [
            'title.required' => 'Judul tracking link wajib diisi.',
            'destination_url.url' => 'URL tujuan harus diawali http:// atau https://.',
            'code.regex' => 'Kode pendek hanya boleh huruf, angka, tanda hubung (-), atau garis bawah (_).',
            'code.unique' => 'Kode pendek tersebut sudah dipakai link lain.',
        ]);

        $submission = ! empty($validated['affiliate_submission_id'])
            ? AffiliateSubmission::query()->find((int) $validated['affiliate_submission_id'])
            : null;
        $sku = ! empty($validated['master_sku_id'])
            ? MasterSku::query()->find((int) $validated['master_sku_id'])
            : null;

        $creatorUsername = trim((string) ($validated['creator_username'] ?? ''));
        if ($creatorUsername === '' && $submission !== null && $submission->tiktok_username) {
            $creatorUsername = $submission->tiktok_username;
        }
        $normalizedHandle = TikTokAffiliateOrder::normalizeHandle($creatorUsername);
        $displayHandle = $normalizedHandle !== null ? '@'.$normalizedHandle : ($creatorUsername !== '' ? $creatorUsername : null);

        $destinationUrl = trim((string) ($validated['destination_url'] ?? ''));
        $materialId = trim((string) ($validated['tiktok_material_id'] ?? ''));

        if ($sku !== null && $materialId === '') {
            $tiktokListing = ChannelListing::query()
                ->where('master_sku_id', $sku->id)
                ->whereHas('channel', fn ($q) => $q->where('code', ChannelCode::TikTok->value))
                ->first();
            if ($tiktokListing?->external_product_id) {
                $materialId = (string) $tiktokListing->external_product_id;
            }
        }

        if ($destinationUrl === '') {
            $webBase = rtrim((string) $settings->get('junso_web_base_url'), '/') ?: 'https://junso.id';
            if ($validated['channel'] === 'tiktok' && $materialId !== '') {
                $destinationUrl = 'https://shop.tiktok.com/view/product/'.$materialId;
            } elseif ($sku !== null) {
                $destinationUrl = $webBase.'/products?q='.rawurlencode($sku->sku);
            } else {
                $destinationUrl = $webBase;
            }
        }

        $code = trim((string) ($validated['code'] ?? ''));
        if ($code === '') {
            $hint = $normalizedHandle ?: ($sku?->sku ?: $validated['title']);
            $code = AffiliateTrackingLink::generateUniqueCode($hint);
        } else {
            $code = strtolower($code);
        }

        $tiktokShareLink = null;
        $tiktokStatus = null;
        $tiktokNote = null;

        if (! empty($validated['generate_tiktok_link'])) {
            $apiResult = $this->tryGenerateTikTokLink($tiktok, $materialId, $code);
            $tiktokShareLink = $apiResult['share_link'];
            $tiktokStatus = $apiResult['status'];
            $tiktokNote = $apiResult['note'];
        }

        $link = AffiliateTrackingLink::query()->create([
            'code' => $code,
            'affiliate_submission_id' => $submission?->id,
            'master_sku_id' => $sku?->id,
            'creator_username' => $displayHandle,
            'title' => trim($validated['title']),
            'channel' => $validated['channel'],
            'destination_url' => $destinationUrl,
            'tiktok_share_link' => $tiktokShareLink,
            'tiktok_material_id' => $materialId !== '' ? $materialId : null,
            'tiktok_link_status' => $tiktokStatus,
            'tiktok_link_note' => $tiktokNote,
            'utm_source' => 'affiliate',
            'utm_medium' => $validated['channel'],
            'utm_campaign' => isset($validated['utm_campaign']) && trim((string) $validated['utm_campaign']) !== ''
                ? trim((string) $validated['utm_campaign'])
                : ($sku?->sku ?: $code),
            'is_active' => true,
            'created_by' => $request->user()?->id,
        ]);

        $flash = "Tracking link \"{$link->title}\" ({$link->trackingUrl()}) berhasil dibuat.";
        if ($tiktokNote !== null && $tiktokShareLink === null) {
            $flash .= " Catatan TikTok API: {$tiktokNote}";
        } elseif ($tiktokShareLink !== null) {
            $flash .= ' Link promosi resmi TikTok API juga berhasil ditautkan.';
        }

        return back()->with('success', $flash);
    }

    public function toggle(AffiliateTrackingLink $trackingLink): RedirectResponse
    {
        $trackingLink->update(['is_active' => ! $trackingLink->is_active]);
        $state = $trackingLink->is_active ? 'diaktifkan kembali' : 'dinonaktifkan sementara';

        return back()->with('success', "Tracking link \"{$trackingLink->title}\" {$state}.");
    }

    public function regenerateTikTokLink(
        AffiliateTrackingLink $trackingLink,
        TikTokShopAdapter $tiktok,
    ): RedirectResponse {
        $materialId = trim((string) ($trackingLink->tiktok_material_id ?? ''));
        if ($materialId === '' && $trackingLink->master_sku_id !== null) {
            $listing = ChannelListing::query()
                ->where('master_sku_id', $trackingLink->master_sku_id)
                ->whereHas('channel', fn ($q) => $q->where('code', ChannelCode::TikTok->value))
                ->first();
            if ($listing?->external_product_id) {
                $materialId = (string) $listing->external_product_id;
            }
        }

        if ($materialId === '' && preg_match('/\/product\/(\d{6,})/', $trackingLink->destination_url, $m) === 1) {
            $materialId = $m[1];
        }

        $res = $this->tryGenerateTikTokLink($tiktok, $materialId, $trackingLink->code);
        $trackingLink->update([
            'tiktok_material_id' => $materialId !== '' ? $materialId : $trackingLink->tiktok_material_id,
            'tiktok_share_link' => $res['share_link'] ?? $trackingLink->tiktok_share_link,
            'tiktok_link_status' => $res['status'],
            'tiktok_link_note' => $res['note'],
        ]);

        if ($res['share_link'] !== null) {
            return back()->with('success', "Link promosi TikTok API untuk \"{$trackingLink->title}\" berhasil dibuat dan ditautkan.");
        }

        return back()->with('error', $res['note'] ?? 'Gagal membuat link melalui TikTok Affiliate Tracking Link API.');
    }

    public function destroy(AffiliateTrackingLink $trackingLink): RedirectResponse
    {
        $title = $trackingLink->title;
        $trackingLink->delete();

        return back()->with('success', "Tracking link \"{$title}\" telah dihapus.");
    }

    /**
     * @return array{share_link: string|null, status: string, note: string}
     */
    private function tryGenerateTikTokLink(TikTokShopAdapter $tiktok, string $materialId, string $tag): array
    {
        $channel = Channel::query()
            ->where('code', ChannelCode::TikTok->value)
            ->where('is_active', true)
            ->first();

        if ($channel === null || ! $tiktok->isConfigured($channel)) {
            return [
                'share_link' => null,
                'status' => 'disconnected',
                'note' => 'TikTok Shop belum terhubung ke Live API; link pelacak JUNSO (/t/'.$tag.') tetap aktif penuh.',
            ];
        }

        if ($materialId === '') {
            return [
                'share_link' => null,
                'status' => 'missing_product',
                'note' => 'Pilih produk TikTok Shop atau isi ID Produk TikTok agar bisa dibuatkan link via TikTok API; link pelacak JUNSO tetap aktif.',
            ];
        }

        $res = $tiktok->generateAffiliateTrackingLink($channel, $materialId, $tag);
        if ($res['ok'] && ! empty($res['share_link'])) {
            return [
                'share_link' => (string) $res['share_link'],
                'status' => 'synced',
                'note' => $res['message'],
            ];
        }

        return [
            'share_link' => null,
            'status' => $res['scope_missing'] ? 'scope_missing' : 'error',
            'note' => $res['message'],
        ];
    }

    private function detectDevice(string $ua): string
    {
        $lower = strtolower($ua);
        if ($lower === '') {
            return 'mobile';
        }
        if (str_contains($lower, 'bot') || str_contains($lower, 'crawl') || str_contains($lower, 'spider')) {
            return 'bot';
        }
        if (str_contains($lower, 'ipad') || str_contains($lower, 'tablet')) {
            return 'tablet';
        }
        if (str_contains($lower, 'mobile') || str_contains($lower, 'android') || str_contains($lower, 'iphone') || str_contains($lower, 'tiktok')) {
            return 'mobile';
        }

        return 'desktop';
    }
}
