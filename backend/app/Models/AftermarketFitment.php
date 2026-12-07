<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 社外品の適合（モールのショップが商品説明に書いていたもの）。
 *
 * ★ MotoHubが確認した適合ではない。表示は「適合（ショップ記載）」。
 * ★ 商品名・ショップ名・商品URL・モールの商品IDは持たない（マイグレーションの注記を参照）。
 */
final class AftermarketFitment extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'year_start' => 'integer',
        'year_end' => 'integer',
        'shop_count' => 'integer',
        'shop_count_rakuten' => 'integer',
        'shop_count_yahoo' => 'integer',
        'is_hidden' => 'boolean',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    /** 照合・重複防止に使う形（英数字のみ大文字）。 */
    public static function normalize(string $partNumber): string
    {
        return strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $partNumber));
    }

    public function bikeModel(): BelongsTo
    {
        return $this->belongsTo(BikeModel::class);
    }

    /** 画面に出す行だけに絞る。 */
    public function scopeVisible($query)
    {
        return $query->where('is_hidden', false);
    }

    /**
     * 記載があったモールの表示。
     *
     * ★ 行は「車種×品番×型式」で1つにまとめてあり、モールはショップ数の列で持つ。
     *   数が入っているモールだけを返す。
     *
     * @return array<int, string>
     */
    public function mallLabels(): array
    {
        $out = [];

        if ((int) $this->shop_count_rakuten > 0) {
            $out[] = '楽天';
        }
        if ((int) $this->shop_count_yahoo > 0) {
            $out[] = 'Yahoo!ショッピング';
        }

        return $out;
    }

    /** 同じ品番×型式を書いていたショップの数（モールの合計）。 */
    public function totalShopCount(): int
    {
        return max(
            (int) $this->shop_count,
            (int) $this->shop_count_rakuten + (int) $this->shop_count_yahoo,
        );
    }

    /** 2ショップ以上が書いていたか（「複数ショップ記載」の判定）。 */
    public function isMultiShop(): bool
    {
        return $this->totalShopCount() >= max(1, (int) config('mall_fitments.min_shops_for_multi', 2));
    }

    /**
     * 年式の範囲の表示。書かれていなければ null（「全年式」とは言わない＝書いていないだけ）。
     */
    public function yearLabel(): ?string
    {
        if ($this->year_start === null) {
            return null;
        }

        if ($this->year_end === null || $this->year_end === $this->year_start) {
            return $this->year_start.'年';
        }

        return $this->year_start.'〜'.$this->year_end.'年';
    }

    /**
     * 画面に出す商品名。モールの商品名は持っていないので「メーカー名＋メーカー品番」で名乗る。
     */
    public function displayName(): string
    {
        return trim(((string) $this->maker).' '.(string) $this->part_number);
    }
}
