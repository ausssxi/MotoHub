<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 品番ページに出す「自分で撮った写真」。
 *
 * ★ モールの画像（楽天・Yahoo!・eBay）とは別物。あちらは商品カードの中だけで使う。
 * ★ 公開URLは part_photo_url() を通す（保存先を public / r2_images で切り替えられるため）。
 */
final class PartPhoto extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'width' => 'integer',
        'height' => 'integer',
        'bytes' => 'integer',
        'sort' => 'integer',
    ];

    /** その品番の写真（並び順）。 */
    public function scopeForCode($query, string $normalizedCode)
    {
        return $query->where('code_normalized', $normalizedCode)
            ->orderBy('sort')
            ->orderBy('id');
    }

    public function url(): string
    {
        return part_photo_url((string) $this->path);
    }

    /** 一覧用の小さい画像。無ければ本体を返す。 */
    public function thumbUrl(): string
    {
        return part_photo_url((string) ($this->thumb_path ?: $this->path));
    }
}
