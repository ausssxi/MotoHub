<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 品番の根拠になっている eBay の出品1件。
 *
 * ★ 出品者情報は持たない。価格はその出品の表示用だけで、集計には使わない。
 * ★ 画像はeBayのURLをそのまま使う（ダウンロード・保存はしない）。
 * ★ 出品が終わったら is_live=false にし、品番の根拠が0件になったら品番ごと消す。
 */
final class EbayPartSource extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'price_value' => 'decimal:2',
        'item_end_date' => 'datetime',
        'checked_at' => 'datetime',
        'is_live' => 'boolean',
    ];

    public function part(): BelongsTo
    {
        return $this->belongsTo(EbayPart::class, 'ebay_part_id');
    }

    /** 画面に出すリンク。アフィリエイトURLがあればそちらを優先する。 */
    public function url(): ?string
    {
        return $this->item_affiliate_web_url ?: $this->item_web_url;
    }

    /**
     * 一覧に出す小さい画像。
     * eBayの画像URLは末尾でサイズが決まる（s-l1600 = 1600px）。一覧には大きすぎるので、
     * 同じeBayのCDNの小さい版を指す。画像は保存も加工もしない（URLを差し替えるだけ）。
     */
    public function thumbnailUrl(): ?string
    {
        if ($this->image_url === null) {
            return null;
        }

        return (string) preg_replace('#/s-l\d{2,4}\.(jpg|jpeg|png|webp)$#i', '/s-l225.$1', $this->image_url);
    }

    /** 「$48.00」のような表示。価格が無ければ null（相場の計算には使わない）。 */
    public function priceLabel(): ?string
    {
        if ($this->price_value === null) {
            return null;
        }

        $symbol = match ($this->price_currency) {
            'USD' => '$',
            'JPY' => '¥',
            default => '',
        };

        return $symbol.number_format((float) $this->price_value, $this->price_currency === 'JPY' ? 0 : 2)
            .($symbol === '' ? ' '.(string) $this->price_currency : '');
    }
}
