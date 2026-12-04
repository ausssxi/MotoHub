<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * パーツマップのクリック1件（「見る」ボタン・モールの検索リンク）。
 *
 * ★ 個人を特定する情報は持たない。IP・ユーザーIDは保存しない
 *   （ボット判定・連打よけには使うが、行には残さない）。
 */
final class PartClick extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'position' => 'integer',
        'created_at' => 'datetime',
    ];

    public function bikeModel(): BelongsTo
    {
        return $this->belongsTo(BikeModel::class);
    }
}
