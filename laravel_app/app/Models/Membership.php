<?php

namespace App\Models;

use App\Contracts\Payable;
use App\Enums\MembershipStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Keanggotaan Junso Skin Club (berbayar, tier VIP opsional). Hanya field form
 * yang mass-assignable; status/member_no/aktivasi diisi eksplisit di Service.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $member_no
 * @property string $tier
 * @property MembershipStatus $status
 * @property string $phone
 * @property string $address
 * @property string|null $shipping_province
 * @property string|null $shipping_city
 * @property string|null $shipping_district
 * @property string|null $shipping_postal_code
 * @property string|null $shipping_area_code
 * @property string|null $shipping_service
 * @property int|null $shipping_cost
 * @property bool $shipping_free
 * @property int|null $fee
 * @property string|null $invoice_number
 * @property string|null $payment_gateway
 * @property string|null $payment_reference
 * @property string|null $payment_url
 * @property CarbonInterface|null $payment_url_expires_at
 * @property CarbonInterface|null $paid_at
 * @property string|null $skin_type
 * @property array<int, string>|null $goals
 * @property string|null $interest
 * @property CarbonInterface|null $birthdate
 * @property CarbonInterface|null $applied_at
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $expires_at
 * @property int|null $activated_by
 * @property string|null $admin_note
 */
#[Fillable([
    'phone', 'address',
    'shipping_province', 'shipping_city', 'shipping_district', 'shipping_postal_code', 'shipping_area_code',
    'skin_type', 'goals', 'interest', 'birthdate',
    'fee', 'invoice_number', 'payment_gateway', 'payment_reference', 'payment_url', 'payment_url_expires_at', 'paid_at',
])]
class Membership extends Model implements Payable
{
    /** Opsi survei (value => label) — dipakai validasi & form pendaftaran. */
    public const SKIN_TYPES = [
        'berminyak' => 'Berminyak (oily)',
        'kering' => 'Kering (dry)',
        'kombinasi' => 'Kombinasi (combination)',
        'sensitif' => 'Sensitif (sensitive)',
        'normal' => 'Normal',
    ];

    public const GOALS = [
        'jerawat_terkontrol' => 'Jerawat hilang & lebih terkontrol',
        'bekas_jerawat' => 'Bekas jerawat memudar',
        'wajah_fresh' => 'Wajah lebih fresh & nggak berminyak',
        'pori_kecil' => 'Pori-pori terlihat lebih kecil',
        'kulit_sehat' => 'Kulit kelihatan lebih clean & sehat',
        'maintain' => 'Nggak ada masalah besar, cuma mau maintain',
    ];

    public const INTERESTS = [
        'gathering' => 'Gathering',
        'community' => 'Community',
        'talent' => 'Menjadi talent Junso',
        'belum' => 'Belum tertarik untuk saat ini',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => MembershipStatus::class,
            'shipping_free' => 'boolean',
            'fee' => 'integer',
            'payment_url_expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'goals' => 'array',
            'birthdate' => 'date',
            'applied_at' => 'datetime',
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Aktif bila status active dan belum lewat masa berlaku. */
    public function isActive(): bool
    {
        return $this->status === MembershipStatus::Active
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }

    public function paymentInvoiceNumber(): string
    {
        return (string) $this->invoice_number;
    }

    public function paymentAmount(): int
    {
        $fee = (int) $this->fee;

        return ($this->shipping_free || $this->shipping_cost === null)
            ? $fee
            : $fee + (int) $this->shipping_cost;
    }

    /** @return array<int, array{id: string, name: string, quantity: int, price: int, sku: string}> */
    public function paymentLineItems(): array
    {
        $items = [[
            'id' => 'MEMBERSHIP_FEE',
            'name' => 'Iuran Junso Skin Club ('.$this->tier.')',
            'quantity' => 1,
            'price' => (int) $this->fee,
            'sku' => 'MEMBERSHIP_FEE',
        ]];

        if (! $this->shipping_free && (int) $this->shipping_cost > 0) {
            $items[] = [
                'id' => 'SHIPPING',
                'name' => 'Ongkos Kirim Facewash',
                'quantity' => 1,
                'price' => (int) $this->shipping_cost,
                'sku' => 'SHIPPING',
            ];
        }

        return $items;
    }

    public function paymentCallbackUrl(): string
    {
        return route('account.membership');
    }

    /** @return array{id: string, name: string, phone: string, email: string, address: string, postcode: string, province: string, city: string} */
    public function paymentCustomer(): array
    {
        $this->loadMissing('user');

        return [
            'id' => (string) $this->user_id,
            'name' => $this->user->name,
            'phone' => $this->phone,
            'email' => $this->user->email,
            'address' => $this->address,
            'postcode' => $this->shipping_postal_code ?? '00000',
            'province' => $this->shipping_province ?? '-',
            'city' => $this->shipping_city ?? '-',
        ];
    }

    public function paymentDueMinutes(): ?int
    {
        // Membership tidak punya kolom batas bayar sendiri (beda dengan
        // Order::payment_deadline_at), jadi ikut jendela pembayaran toko —
        // angka yang sama yang dipakai OrderService saat menghitung
        // payment_deadline_at, supaya janji ke pelanggan konsisten.
        $jam = (int) Setting::get('payment_deadline_hours', config('store.payment_deadline_hours', 24));

        return max(1, $jam * 60);
    }
}
