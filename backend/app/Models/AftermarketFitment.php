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

    /** モール名の表示（楽天 / Yahoo!ショッピング）。 */
    public function mallLabel(): string
    {
        return match ($this->mall) {
            'rakuten' => '楽天',
            'yahoo' => 'Yahoo!ショッピング',
            default => (string) $this->mall,
        };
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
