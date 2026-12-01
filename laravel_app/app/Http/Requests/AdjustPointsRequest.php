<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AdjustPointsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Poin boleh negatif (pengurangan), tapi tidak boleh nol.
            'points' => ['required', 'integer', 'not_in:0'],
            'note' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'points.not_in' => 'Jumlah poin tidak boleh nol.',
            'note.required' => 'Alasan penyesuaian wajib diisi.',
        ];
    }
}
