<?php

namespace App\Models;

use App\Contracts\Payable;
use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $order_number format JNS-YYYYMMDD-XXXX
 * @property OrderStatus $status
 * @property int $subtotal
 * @property int $member_discount
 * @property string|null $voucher_code
 * @property int $voucher_discount
 * @property int $shipping_cost
 * @property int $total
 * @property bool $is_first_order_free_shipping
 * @property string|null $payment_gateway
 * @property string|null $payment_reference
 * @property string|null $payment_url
 * @property Carbon|null $payment_url_expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $payment_deadline_at
 * @property string $shipping_recipient_name
 * @property string $shipping_phone
 * @property string $shipping_province
 * @property string $shipping_city
 * @property string $shipping_district
 * @property string $shipping_postal_code
 * @property string|null $shipping_area_code
 * @property string $shipping_address_line
 * @property string $shipping_provider
 * @property string|null $shipping_service
 * @property string|null $airwaybill_number
 * @property string|null $shipping_tracking_id
 * @property string|null $shipping_status
 * @property Carbon|null $shipping_status_updated_at
 * @property Carbon|null $shipped_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'user_id', 'order_number', 'status', 'subtotal', 'member_discount',
    'voucher_code', 'voucher_discount',
    'shipping_cost', 'total', 'is_first_order_free_shipping',
    'payment_gateway', 'payment_reference', 'payment_url', 'payment_url_expires_at', 'paid_at',
    'payment_deadline_at', 'shipping_recipient_name', 'shipping_phone',
    'shipping_province', 'shipping_city', 'shipping_district',
    'shipping_postal_code', 'shipping_area_code', 'shipping_address_line',
    'shipping_provider', 'shipping_service', 'airwaybill_number', 'shipping_tracking_id', 'shipping_external_id',
    'shipping_status', 'shipping_status_updated_at', 'shipped_at', 'completed_at',
    'cancelled_at', 'cancel_reason',
])]
class Order extends Model implements Payable
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'subtotal' => 'integer',
            'member_discount' => 'integer',
            'voucher_discount' => 'integer',
            'shipping_cost' => 'integer',
            'total' => 'integer',
            'is_first_order_free_shipping' => 'boolean',
            'payment_url_expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'payment_deadline_at' => 'datetime',
            'shipping_status_updated_at' => 'datetime',
            'shipped_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** @return HasMany<PaymentProof, $this> */
    public function paymentProofs(): HasMany
    {
        return $this->hasMany(PaymentProof::class);
    }

    /** @return HasOne<Voucher, $this> */
    public function voucher(): HasOne
    {
        return $this->hasOne(Voucher::class);
    }

    /** @return HasMany<PointTransaction, $this> */
    public function pointTransactions(): HasMany
    {
        return $this->hasMany(PointTransaction::class);
    }

    public function paymentInvoiceNumber(): string
    {
        return $this->order_number;
    }

    public function paymentAmount(): int
    {
        return $this->total;
    }

    /** @return array<int, array{id: string, name: string, quantity: int, price: int, sku: string}> */
    public function paymentLineItems(): array
    {
        $this->loadMissing('items');

        $items = [];

        foreach ($this->items as $item) {
            $items[] = [
                'id' => (string) $item->sku,
                'name' => trim($item->product_name.' '.($item->variant_name ?? '')),
                'quantity' => (int) $item->qty,
                'price' => (int) $item->price,
                'sku' => (string) $item->sku,
            ];
        }

        if ($this->shipping_cost > 0) {
            $items[] = [
                'id' => 'SHIPPING',
                'name' => 'Ongkos Kirim',
                'quantity' => 1,
                'price' => (int) $this->shipping_cost,
                'sku' => 'SHIPPING',
            ];
        }

        // Baris negatif agar total line_items tetap mencerminkan order.total —
        // hanya kosmetik di halaman DOKU; order.amount tetap sumber kebenaran tagihan.
        if ($this->member_discount > 0) {
            $items[] = [
                'id' => 'DISCOUNT',
                'name' => 'Diskon Member',
                'quantity' => 1,
                'price' => -1 * (int) $this->member_discount,
                'sku' => 'DISCOUNT',
            ];
        }

        if ($this->voucher_discount > 0) {
            $items[] = [
                'id' => 'VOUCHER',
                'name' => 'Voucher '.$this->voucher_code,
                'quantity' => 1,
                'price' => -1 * (int) $this->voucher_discount,
                'sku' => 'VOUCHER',
            ];
        }

        return $items;
    }

    public function paymentCallbackUrl(): string
    {
        return route('checkout.confirmation', $this);
    }

    /** @return array{id: string, name: string, phone: string, email: string, address: string, postcode: string, province: string, city: string} */
    public function paymentCustomer(): array
    {
        $this->loadMissing('user');

        return [
            'id' => (string) $this->user_id,
            'name' => $this->shipping_recipient_name,
            'phone' => $this->shipping_phone,
            'email' => $this->user->email,
            'address' => $this->shipping_address_line,
            'postcode' => $this->shipping_postal_code,
            'province' => $this->shipping_province,
            'city' => $this->shipping_city,
        ];
    }

    public function paymentDueMinutes(): ?int
    {
        if ($this->payment_deadline_at === null) {
            return null;
        }

        // Sisa waktu sampai auto-cancel, bukan durasi penuh: kalau pelanggan
        // menekan "Bayar" lagi setelah 20 jam, sesi gateway harus mati
        // bersamaan dengan pesanannya, bukan hidup 24 jam lagi.
        //
        // Dibulatkan ke menit terdekat, bukan ke bawah: kolom deadline hanya
        // presisi detik sedangkan now() punya mikrodetik, jadi pembulatan ke
        // bawah selalu memangkas satu menit tanpa alasan. Selisih sub-menit
        // tidak berarti di sini — CancelExpiredOrders sendiri jalan tiap 15
        // menit, jadi pembatalan memang tidak pernah tepat di detik deadline.
        $sisa = (int) round(now()->diffInMinutes($this->payment_deadline_at, false));

        // Gateway tidak menerima 0; pesanan yang sudah lewat deadline tetap
        // dapat sesi terpendek, biar penolakan datang dari alur pembatalan.
        return max(1, $sisa);
    }
}
