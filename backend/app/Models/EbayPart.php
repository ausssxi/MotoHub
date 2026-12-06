<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Parts\EbayPartClassifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * eBayで出品中の品番。自動で集め、根拠の出品が無くなったら自動で消す。
 *
 * ★ 「適合（MotoHub確認済み）」とは別物。混ぜて表示しない。
 * ★ 価格の平均・相場は持たない（列も作らない）。出品者情報も持たない。
 */
final class EbayPart extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'live_count' => 'integer',
        'is_hidden' => 'boolean',
        'frame_codes' => 'array',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function bikeModel(): BelongsTo
    {
        return $this->belongsTo(BikeModel::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(EbayPartSource::class);
    }

    /** 表示に使える出品（出品中かつ、確認してから6時間以内）。 */
    public function freshSources(): HasMany
    {
        return $this->sources()->where('is_live', true)->where('checked_at', '>=', self::freshSince());
    }

    /** 表示してよい品番だけ（隠していない・新しい出品がある）。 */
    public function scopeDisplayable(Builder $query): Builder
    {
        return $query->where('is_hidden', false)
            ->whereHas('sources', fn (Builder $q) => $q->where('is_live', true)->where('checked_at', '>=', self::freshSince()));
    }

    /**
     * 「6時間以内」の境目。
     * eBay API License Agreement 8.1(c)：出品情報はeBayより6時間以上古くしない。
     */
    public static function freshSince(): Carbon
    {
        return Carbon::now()->subHours((int) config('ebay.display_max_age_hours', 6));
    }

    /**
     * 「JA59向け」のように出す型式のラベル。
     * 出品に型式が書かれていなければ「型式の記載なし」。
     */
    public function frameCodeLabel(): string
    {
        $codes = array_values(array_filter((array) $this->frame_codes));

        return $codes === [] ? '型式の記載なし' : implode(' / ', array_slice($codes, 0, 3)).'向け';
    }

    /** 純正か（表示の枠分けに使う）。 */
    public function isGenuine(): bool
    {
        return $this->category === EbayPartClassifier::GENUINE;
    }

    /** 純正品番の形だが、ブランドが分からないもの。 */
    public function isGenuineFormat(): bool
    {
        return $this->category === EbayPartClassifier::GENUINE_FORMAT;
    }

    /** 異なる出品3件以上なら multi（しきい値は config/ebay.php）。 */
    public function confidence(): string
    {
        return $this->live_count >= (int) config('ebay.multi_threshold', 3) ? 'multi' : 'single';
    }

    /** 品番の正規化。model_parts と同じ規則（照合できるように）。 */
    public static function normalize(string $partNumber): string
    {
        return ModelPart::normalizePartNumber($partNumber);
    }
}
