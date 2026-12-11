<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 品番ごとに手で入れた情報（メーカー・部品名・説明・カテゴリ）。
 *
 * ★ 1品番につき1行（code_normalized は unique）。写真が無い品番にも作れる。
 * ★ ここに入っている値は、品番や商品名からの自動判定より **必ず優先** する
 *   （カテゴリの上書き・見出しの部品名）。
 */
final class PartManualInfo extends Model
{
    protected $table = 'part_manual_info';

    protected $guarded = ['id'];

    /** その品番の行（無ければ null）。 */
    public static function forCode(string $normalizedCode): ?self
    {
        return self::query()->where('code_normalized', $normalizedCode)->first();
    }
}
