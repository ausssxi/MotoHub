<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 商品名で「別の部品」をふるい落とす。
 *
 * 判定は正規化してからの部分一致：
 *   全角英数字・記号 → 半角、半角カナ → 全角カナ、小文字化、空白をすべて除去。
 *   「オイル 1L」と「オイル1L」、「ＮＧＫ」と「NGK」を同じに扱うため。
 *
 * ★ 除外語は部分一致なので、その部品の名前の一部になっている語を入れてはいけない
 *   （「オイルフィルター」に「エンジンオイル」を入れると
 *     「エンジンオイルフィルター」まで落ちる）。定義は config/part_zones.php 側の責任。
 */
final class ProductNameFilter
{
    /** 比較用に正規化する。 */
    public static function normalize(string $value): string
    {
        // 'a' 全角英数→半角 / 's' 全角空白→半角 / 'K' 半角カナ→全角 / 'V' 濁点を1文字に結合
        $normalized = mb_convert_kana($value, 'asKV', 'UTF-8');
        $normalized = mb_strtolower($normalized, 'UTF-8');

        return (string) preg_replace('/[\s\x{3000}]+/u', '', $normalized);
    }

    /**
     * 商品を絞り込む。
     *
     * @param  array<int, array<string, mixed>>  $products
     * @param  array<int, string>  $exclude  どれかを含んでいたら落とす
     * @param  array<int, string>  $require  どれも含んでいなければ落とす（空なら判定しない）
     * @param  array<int, string>  $prefer  含んでいたら前に並べる（順序は安定）
     * @param  array<int, string>  $requireAll  すべて含んでいなければ落とす（型番・タイヤサイズ）
     * @return array{products: array<int, array<string, mixed>>, excluded: int, missing: int}
     */
    public static function apply(array $products, array $exclude, array $require, array $prefer = [], array $requireAll = []): array
    {
        $exclude = self::normalizeAll($exclude);
        $require = self::normalizeAll($require);
        $requireAll = self::normalizeAll($requireAll);
        $prefer = self::normalizeAll($prefer);

        $kept = [];
        $excluded = 0;
        $missing = 0;

        foreach ($products as $product) {
            $name = self::normalize((string) ($product['name'] ?? ''));

            if (self::containsAny($name, $exclude)) {
                $excluded++;

                continue;
            }

            if ($require !== [] && ! self::containsAny($name, $require)) {
                $missing++;

                continue;
            }

            // 型番・タイヤサイズは「どれか」ではなく「すべて」含んでいること
            if ($requireAll !== [] && ! self::containsAll($name, $requireAll)) {
                $missing++;

                continue;
            }

            $kept[] = $product;
        }

        return [
            'products' => self::sortByPreference($kept, $prefer),
            'excluded' => $excluded,
            'missing' => $missing,
        ];
    }

    /**
     * prefer を含む商品を前に出す（含むもの同士・含まないもの同士の順序は元のまま）。
     *
     * @param  array<int, array<string, mixed>>  $products
     * @param  array<int, string>  $prefer  正規化済み
     * @return array<int, array<string, mixed>>
     */
    private static function sortByPreference(array $products, array $prefer): array
    {
        if ($prefer === []) {
            return $products;
        }

        $hit = [];
        $rest = [];
        foreach ($products as $product) {
            $name = self::normalize((string) ($product['name'] ?? ''));
            if (self::containsAny($name, $prefer)) {
                $hit[] = $product;
            } else {
                $rest[] = $product;
            }
        }

        return array_merge($hit, $rest);
    }

    /**
     * @param  array<int, string>  $terms
     * @return array<int, string>
     */
    private static function normalizeAll(array $terms): array
    {
        return array_values(array_filter(
            array_map(static fn ($t) => self::normalize((string) $t), $terms),
            static fn (string $t) => $t !== '',
        ));
    }

    /** @param  array<int, string>  $terms  正規化済み */
    private static function containsAny(string $name, array $terms): bool
    {
        foreach ($terms as $term) {
            if (str_contains($name, $term)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<int, string>  $terms  正規化済み */
    private static function containsAll(string $name, array $terms): bool
    {
        foreach ($terms as $term) {
            if (! str_contains($name, $term)) {
                return false;
            }
        }

        return true;
    }
}
