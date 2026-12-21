<?php

namespace App\Models;

use App\Models\Concerns\RecordsHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Data resmi produk yang menjadi pegangan Cleo dan Ari: nomor BPOM,
 * bahan utama, klaim resmi beserta sumbernya, dan klaim terlarang.
 * Diisi manusia, tidak pernah dikarang AI.
 */
class AiProductFact extends Model
{
    use RecordsHistory;

    protected $fillable = [
        'master_sku_id',
        'bpom_number',
        'ingredients',
        'official_claims',
        'forbidden_claims',
        'notes',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'official_claims' => 'array',
            'forbidden_claims' => 'array',
        ];
    }

    /** @return BelongsTo<MasterSku, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(MasterSku::class, 'master_sku_id');
    }

    /** @return list<array{claim: string, source: string}> */
    public function officialClaims(): array
    {
        return array_values(array_filter(
            array_map(fn ($c): array => [
                'claim' => trim((string) ($c['claim'] ?? '')),
                'source' => trim((string) ($c['source'] ?? '')),
            ], (array) ($this->official_claims ?? [])),
            fn (array $c): bool => $c['claim'] !== '',
        ));
    }

    /** @return list<string> */
    public function forbiddenClaims(): array
    {
        return array_values(array_filter(array_map(
            fn ($c): string => trim((string) $c),
            (array) ($this->forbidden_claims ?? []),
        ), fn (string $c): bool => $c !== ''));
    }

    public function isComplete(): bool
    {
        return trim((string) $this->bpom_number) !== '' && $this->officialClaims() !== [];
    }
}
