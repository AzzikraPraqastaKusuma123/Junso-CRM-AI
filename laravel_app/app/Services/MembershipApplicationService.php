<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Models\Membership;
use App\Models\User;
use App\Services\Shipping\ShippingException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pendaftaran & pengelolaan keanggotaan Junso Skin Club (berbayar, tier VIP).
 * Alur: pelanggan daftar (form survei + alamat) → status pending → bayar
 * otomatis lewat DOKU (keputusan klien 02/09/2026, lihat MembershipPaymentService)
 * → aktif otomatis dari webhook. Pendaftaran lama (payment_gateway null, dari
 * sebelum DOKU) tetap pakai alur transfer manual + bukti WhatsApp lama.
 */
class MembershipApplicationService
{
    public function __construct(
        private SettingsService $settings,
        private ShippingService $shipping,
    ) {}

    /**
     * Buat / perbarui pendaftaran keanggotaan untuk user. Pendaftaran yang
     * sudah aktif tidak boleh ditimpa (cegah daftar ulang saat masih aktif).
     * Saat promo facewash gratis aktif, ongkir dihitung ULANG & dikunci di
     * sini dari layanan kurir yang dipilih (jangan percaya cost dari klien —
     * pola sama dengan CheckoutService::place).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function apply(User $user, array $data): Membership
    {
        $membership = $user->membership ?? new Membership(['user_id' => $user->id]);

        $membership->fill($data);
        $membership->user_id = $user->id;
        $membership->status = MembershipStatus::Pending;
        $membership->applied_at = now();
        $membership->member_no = null;
        $membership->started_at = null;
        $membership->expires_at = null;

        // Dikunci di titik daftar (bukan dibaca ulang saat bayar) — supaya
        // nominal yang ditagih ke DOKU konsisten dengan yang ditampilkan ke
        // pelanggan meski admin ganti setting iuran belakangan.
        $membership->fee = (int) $this->settings->get('membership_fee');
        $membership->payment_gateway = 'doku';
        $membership->invoice_number ??= 'MBR-'.mb_strtoupper(Str::random(10));
        // Reset sesi checkout lama (kalau ada, dari percobaan daftar
        // sebelumnya) — nominal/data bisa beda, jangan pakai sesi kedaluwarsa.
        $membership->payment_reference = null;
        $membership->payment_url = null;
        $membership->payment_url_expires_at = null;
        $membership->paid_at = null;

        if ($this->facewashPromoEnabled()) {
            $membership->shipping_service = (string) $data['shipping_service'];
            $membership->shipping_cost = $this->lockShippingCost($data);
            // Dikunci di titik daftar, bukan dibaca ulang nanti — biar histori
            // pendaftaran lama tidak berubah kalau admin ganti setting ini.
            $membership->shipping_free = $this->facewashFreeShippingEnabled();
        } else {
            $membership->shipping_province = null;
            $membership->shipping_city = null;
            $membership->shipping_district = null;
            $membership->shipping_postal_code = null;
            $membership->shipping_area_code = null;
            $membership->shipping_service = null;
            $membership->shipping_cost = null;
            $membership->shipping_free = false;
        }

        $membership->save();

        return $membership;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function lockShippingCost(array $data): int
    {
        try {
            $rate = $this->shipping->rateForService(
                (string) $data['shipping_postal_code'],
                $this->facewashWeightGrams(),
                (string) $data['shipping_service'],
                (string) $data['shipping_area_code'],
            );
        } catch (ShippingException $e) {
            throw ValidationException::withMessages(['shipping_service' => $e->getMessage()]);
        }

        if ($rate === null) {
            throw ValidationException::withMessages([
                'shipping_service' => 'Layanan pengiriman tidak tersedia, silakan pilih ulang.',
            ]);
        }

        return $rate['cost'];
    }

    /** Aktifkan keanggotaan (aksi admin manual): terbitkan nomor kartu + masa berlaku. */
    public function activate(Membership $membership, User $admin): Membership
    {
        return $this->doActivate($membership, $admin->id);
    }

    /**
     * Aktifkan keanggotaan dari notifikasi/webhook gateway pembayaran — tanpa
     * aksi admin, mirip {@see PaymentService::markPaid()} untuk
     * Order (docs/business-rules.md §6, keputusan klien 02/09/2026).
     */
    public function activateFromPayment(Membership $membership): Membership
    {
        return $this->doActivate($membership, null);
    }

    private function doActivate(Membership $membership, ?int $adminId): Membership
    {
        $months = max(1, (int) $this->settings->get('membership_duration_months'));
        $now = now();

        $membership->forceFill([
            'status' => MembershipStatus::Active,
            'member_no' => $membership->member_no ?? $this->generateMemberNo(),
            'started_at' => $now,
            'expires_at' => $now->addMonths($months),
            'activated_by' => $adminId,
            'admin_note' => null,
        ])->save();

        return $membership;
    }

    /** Tolak pendaftaran dengan alasan. */
    public function reject(Membership $membership, User $admin, string $reason): Membership
    {
        $membership->forceFill([
            'status' => MembershipStatus::Rejected,
            'activated_by' => $admin->id,
            'admin_note' => $reason,
        ])->save();

        return $membership;
    }

    /** Nomor kartu 12 digit yang unik (ditampilkan berkelompok 4 di kartu). */
    public function generateMemberNo(): string
    {
        do {
            $number = (string) random_int(100_000_000_000, 999_999_999_999);
        } while (Membership::where('member_no', $number)->exists());

        return $number;
    }

    /**
     * Ringkasan iuran & rekening untuk halaman pendaftaran/instruksi bayar.
     *
     * @return array<string, mixed>
     */
    public function paymentInfo(): array
    {
        return [
            'fee' => (int) $this->settings->get('membership_fee'),
            'duration_months' => (int) $this->settings->get('membership_duration_months'),
            'benefit_text' => (string) $this->settings->get('membership_benefit_text'),
            'bank' => (string) $this->settings->get('membership_bank'),
            'account_number' => (string) $this->settings->get('membership_account_number'),
            'account_holder' => (string) $this->settings->get('membership_account_holder'),
            'whatsapp' => (string) $this->settings->get('whatsapp_number'),
            'facewash_promo_enabled' => $this->facewashPromoEnabled(),
            'facewash_free_shipping_enabled' => $this->facewashFreeShippingEnabled(),
        ];
    }

    /**
     * Opsi kurir + ongkir untuk kirim facewash gratis ke tujuan terpilih.
     * Dipanggil dari halaman pendaftaran saat pelanggan memilih alamat lewat
     * pencarian area (partial reload) — pola sama dengan
     * {@see CheckoutService::pageProps()}.
     *
     * @return array{options: array<int, array{service: string, label: string, cost: int, etd: string|null}>, error: string|null}
     */
    public function shippingOptionsFor(?string $postalCode, ?string $areaCode): array
    {
        if (! $this->facewashPromoEnabled() || $postalCode === null || $postalCode === '') {
            return ['options' => [], 'error' => null];
        }

        try {
            $options = $this->shipping->ratesFor($postalCode, $this->facewashWeightGrams(), $areaCode);

            return ['options' => $options, 'error' => null];
        } catch (ShippingException $e) {
            return ['options' => [], 'error' => $e->getMessage()];
        }
    }

    public function facewashPromoEnabled(): bool
    {
        return (bool) $this->settings->get('membership_facewash_promo_enabled');
    }

    public function facewashFreeShippingEnabled(): bool
    {
        return (bool) $this->settings->get('membership_facewash_free_shipping_enabled');
    }

    private function facewashWeightGrams(): int
    {
        return (int) $this->settings->get('membership_facewash_weight_grams');
    }
}
