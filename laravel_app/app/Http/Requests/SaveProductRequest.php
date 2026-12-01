<?php

namespace App\Http\Requests;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi simpan produk (buat & ubah). Aturan SKU varian dibangun dinamis
 * agar unik per baris namun mengabaikan varian itu sendiri saat diedit.
 */
class SaveProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    public function product(): ?Product
    {
        $product = $this->route('product');

        return $product instanceof Product ? $product : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'slug' => [
                'nullable', 'string', 'max:255',
                Rule::unique('products', 'slug')->ignore($this->product()?->id),
            ],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'tagline' => ['nullable', 'string', 'max:255'],
            'short_description' => ['nullable', 'string', 'max:1000'],
            'description' => ['nullable', 'string', 'max:5000'],
            'how_to_use' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['boolean'],

            'variants' => ['required', 'array', 'min:1'],
            'variants.*.id' => ['nullable', 'integer'],
            'variants.*.name' => ['nullable', 'string', 'max:255'],
            'variants.*.barcode' => ['nullable', 'string', 'max:50'],
            'variants.*.price' => ['required', 'integer', 'min:0'],
            'variants.*.weight_grams' => ['required', 'integer', 'min:1'],
            'variants.*.length_cm' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'variants.*.width_cm' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'variants.*.height_cm' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'variants.*.stock' => ['required', 'integer', 'min:0'],
            'variants.*.is_active' => ['boolean'],

            'default_variant_index' => ['required', 'integer', 'min:0'],

            'images' => ['nullable', 'array'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_image_ids' => ['nullable', 'array'],
            'remove_image_ids.*' => ['integer'],
        ];

        // SKU unik per baris; saat edit, abaikan id varian itu sendiri.
        foreach ((array) $this->input('variants', []) as $index => $variant) {
            $rules["variants.{$index}.sku"] = [
                'required', 'string', 'max:100', 'distinct',
                Rule::unique('product_variants', 'sku')->ignore($variant['id'] ?? null),
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'variants.required' => 'Produk wajib memiliki minimal satu varian.',
            'variants.*.sku.unique' => 'SKU sudah dipakai varian lain.',
            'variants.*.sku.distinct' => 'SKU antar varian tidak boleh sama.',
        ];
    }
}
