<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 車種ごとの「確認済み部品」。CSV由来の手入力データのみ（AIにも外部APIにも作らせない）。
 * verified_at が入った行だけが公開対象（ModelPartsController のゲート）。
 *
 * ★ モール由来の情報（価格・在庫・商品URL・画像・商品ID）は持たない。
 *   購入導線は表示時に品番でモールを検索するリンクで出す。
 */
final class ModelPart extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'spec' => 'array',
        'verified_at' => 'date',
        'quantity' => 'integer',
        'display_order' => 'integer',
    ];

    public function bikeModel(): BelongsTo
    {
        return $this->belongsTo(BikeModel::class);
    }

    /** この部品を使った作業記録（ブログ記事）。任意。 */
    public function blogPost(): BelongsTo
    {
        return $this->belongsTo(BlogPost::class);
    }

    /** 公開対象（検証済み）に限定するスコープ。ModelFitment::scopeVerified と同形。 */
    public function scopeVerified($query)
    {
        return $query->whereNotNull('verified_at');
    }

    /**
     * 品番の正規化（英数字のみ・大文字）。CSV取り込みと検索の双方でこれを使う。
     * 例: '13370-31010' → '1337031010'、'45107-MA3-006' → '45107MA3006'
     */
    public static function normalizePartNumber(string $partNumber): string
    {
        $value = mb_convert_kana($partNumber, 'as');

        return mb_strtoupper((string) preg_replace('/[^A-Za-z0-9]/u', '', $value));
    }
}
