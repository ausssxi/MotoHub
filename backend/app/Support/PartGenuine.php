<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 商品名から「純正部品かどうか」を判定する。
 *
 * 品番で検索すると、純正部品と互換品・社外品・並行輸入品が同じ品番で並ぶ
 * （例: 16211-KAZ-000 に Motoforti の互換インマニが混ざる）。
 * 価格を見比べるときに「同じ物の値段差」と誤解されないよう、純正だけに印を付ける。
 *
 * 判定は商品名のみ。説明文は他店の文章なので読まない（画面にも出さない）。
 * 迷ったら「純正ではない」側に寄せる（互換品を純正と出すほうが害が大きい）。
 */
final class PartGenuine
{
    /** これがあれば純正の候補 */
    private const POSITIVE = ['純正', 'genuine', 'ジェニュイン'];

    /** これがあれば純正にしない（POSITIVE より強い） */
    private const NEGATIVE = [
        '互換', '社外', '非純正', '並行輸入', 'リプレイス', 'リプレース',
        'コピー品', '純正タイプ', '純正相当', '純正同等', 'アフターマーケット',
    ];

    public static function isGenuine(?string $title): bool
    {
        $title = trim((string) $title);
        if ($title === '') {
            return false;
        }

        $lower = mb_strtolower($title);

        foreach (self::NEGATIVE as $word) {
            if (str_contains($lower, mb_strtolower($word))) {
                return false;
            }
        }

        foreach (self::POSITIVE as $word) {
            if (str_contains($lower, mb_strtolower($word))) {
                return true;
            }
        }

        return false;
    }
}
