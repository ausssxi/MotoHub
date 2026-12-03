<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * 商品名の中の品番・サイズを太字にする。
 *
 * 例：「NGKプラグ BPR6ESA ストックNO.93924」＋ 品番 BPR6ES
 *     → 「NGKプラグ <strong>BPR6ES</strong>A ストックNO.93924」
 *
 * ★ 先に全体をエスケープしてから、1回の置換でタグを差し込む。
 *   2回に分けると、差し込んだタグの中（class 名など）に2つ目の語が当たる事故が起きる。
 */
final class ProductNameHighlight
{
    /**
     * @param  array<int, string>  $tokens  目立たせる語（品番・タイヤサイズ）
     */
    public static function html(string $name, array $tokens): HtmlString
    {
        $escaped = e($name);

        $quoted = collect($tokens)
            ->map(fn ($t) => trim((string) $t))
            ->filter(fn (string $t) => mb_strlen($t) >= 3)
            ->map(fn (string $t) => preg_quote(e($t), '/'))
            ->unique()
            ->values()
            ->all();

        if ($quoted === []) {
            return new HtmlString($escaped);
        }

        $replaced = preg_replace(
            '/'.implode('|', $quoted).'/iu',
            '<strong class="font-bold text-ink">$0</strong>',
            $escaped
        );

        return new HtmlString($replaced ?? $escaped);
    }
}
