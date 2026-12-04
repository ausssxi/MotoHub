<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * eBay由来の「品番の候補」。確認済みデータではないので公開しない。
 *
 * ★ 価格・タイトル・商品URL・画像・出品者は持たない（列が無い）。
 */
final class EbayPartCandidate extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'evidence_count' => 'integer',
        'year_from' => 'integer',
        'year_to' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function bikeModel(): BelongsTo
    {
        return $this->belongsTo(BikeModel::class);
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(EbayCandidateEvidence::class);
    }

    /** 異なる出品3件以上で出たら multi、1〜2件は single（しきい値は config/ebay.php）。 */
    public function confidence(): string
    {
        return $this->evidence_count >= (int) config('ebay.multi_threshold', 3) ? 'multi' : 'single';
    }

    /** 品番の正規化。model_parts と同じ規則にそろえる（照合できるように）。 */
    public static function normalize(string $partNumber): string
    {
        return ModelPart::normalizePartNumber($partNumber);
    }
}
