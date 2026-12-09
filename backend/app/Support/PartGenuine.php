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
 * 判定の順番（上から当たったら決まる）
 *   1. 強い否定語（互換・社外・並行輸入 等）→ 純正ではない
 *   2. 社外品を扱うブランド・ショップ名（config の deny_brands）→ 純正ではない
 *   3. 純正品番が2つ以上並んでいる → 「対応品の一覧」なので純正ではない
 *   4. 「純正」と弱い否定語（交換用・対応・適合品 等）が同時にある → 純正ではない
 *   5. 肯定語（純正 / Genuine）がある → 純正
 *   6. どれでもなければ 純正ではない
 *
 * ★ 判定は商品名と店名だけ。説明文は他店の文章なので読まない（画面にも出さない）。
 * ★ 迷ったら「純正ではない」側に寄せる（互換品を純正と出すほうが害が大きい）。
 * ★ 語とブランドは config/part_genuine.php。
 */
final class PartGenuine
{
    /** 純正品番の形（ホンダ 5桁-3桁-3〜4桁 / ヤマハ 3桁-4〜5桁-2桁） */
    private const PART_NUMBER_SHAPES = [
        '/(?<![A-Za-z0-9-])\d{5}-[0-9A-Z]{3}-[0-9A-Z]{3,4}(?![A-Za-z0-9-])/i',
        '/(?<![A-Za-z0-9-])[0-9A-Z]{3}-[0-9A-Z]{4,5}(?:-[0-9A-Z]{2}){1,2}(?![A-Za-z0-9-])/i',
    ];

    /**
     * @param  ?string  $title  商品名
     * @param  ?string  $shop  店名（分かれば渡す。社外品専門店の判定に使う）
     */
    public static function isGenuine(?string $title, ?string $shop = null): bool
    {
        $title = trim((string) $title);
        if ($title === '') {
            return false;
        }

        $haystack = mb_strtolower($title.' '.trim((string) $shop));

        // 1. 強い否定語
        foreach (self::words('negative') as $word) {
            if (str_contains($haystack, mb_strtolower($word))) {
                return false;
            }
        }

        // 2. 社外品を扱うブランド・ショップ
        foreach (self::words('deny_brands') as $brand) {
            if (str_contains($haystack, mb_strtolower($brand))) {
                return false;
            }
        }

        $hasPositive = false;
        foreach (self::words('positive') as $word) {
            if (str_contains($haystack, mb_strtolower($word))) {
                $hasPositive = true;
                break;
            }
        }

        if (! $hasPositive) {
            return false;
        }

        // 3. 純正品番が2つ以上並んでいる＝「この品番に対応」の一覧
        if (self::countPartNumbers($title) > max(1, (int) config('part_genuine.max_part_numbers', 1))) {
            return false;
        }

        // 4. 「純正」と弱い否定語が同時にある
        foreach (self::words('soft_negative') as $word) {
            if (str_contains($haystack, mb_strtolower($word))) {
                return false;
            }
        }

        return true;
    }

    /** タイトルに出てくる純正品番の数（重複は1つと数える）。 */
    public static function countPartNumbers(string $title): int
    {
        $found = [];
        foreach (self::PART_NUMBER_SHAPES as $pattern) {
            if (preg_match_all($pattern, $title, $m) > 0) {
                foreach ($m[0] as $code) {
                    $found[mb_strtoupper($code)] = true;
                }
            }
        }

        return count($found);
    }

    /**
     * @return array<int, string>
     */
    private static function words(string $key): array
    {
        return array_values(array_filter((array) config('part_genuine.'.$key, [])));
    }
}
