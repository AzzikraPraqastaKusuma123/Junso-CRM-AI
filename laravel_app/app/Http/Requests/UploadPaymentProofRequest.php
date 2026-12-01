<?php

namespace App\Http\Requests;

use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Bukti bayar: jpg/png/webp/pdf, maks 5 MB (docs/business-rules.md §5).
 */
class UploadPaymentProofRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            && $this->user() !== null
            && $order->user_id === $this->user()->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'proof.required' => 'Pilih berkas bukti pembayaran.',
            'proof.mimes' => 'Format harus JPG, PNG, WEBP, atau PDF.',
            'proof.max' => 'Ukuran berkas maksimal 5 MB.',
        ];
    }
}
