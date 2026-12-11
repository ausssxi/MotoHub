<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * 品番ページ（/parts/number/{品番}）の構造化データ。
 *
 * ■ Google の公式ドキュメントで確かめたこと（2026-12-11）
 *   出どころ: https://developers.google.com/search/docs/appearance/structured-data/product-snippet
 *            https://developers.google.com/search/docs/appearance/structured-data/sd-policies
 *
 *   1. このページが名乗ってよいのは「product snippet」。
 *      公式は product snippet の対象を「editorial reviews, aggregator sites, and pages not
 *      focused on direct sales」とし、「merchant listing」を「pages where customers can
 *      purchase」としている。MotoHubでは買えない（買うのはモール側）ので **merchant listing
 *      ではない**。だから merchant listing 用の項目（配送・返品・在庫）は入れない。
 *   2. AggregateOffer は使ってよい。公式の説明そのまま:
 *      「An AggregateOffer is a kind of Offer representing an aggregation of other offers.
 *        For example, it can be used for a product that is being sold by multiple merchants.」
 *      必須は lowPrice と priceCurrency、推奨が highPrice と offerCount。
 *   3. priceCurrency は1つ。「When offering products for sale in multiple currencies, have a
 *      distinct URL per currency」なので、**1つの AggregateOffer に通貨を混ぜられない**。
 *      → 円（楽天・Yahoo!）だけを入れる。eBayのドル価格は入れない
 *        （そもそも eBay API License Agreement 8.1(d) で集計・比較に使えない）。
 *   4. 「Don't mark up content that is not visible to readers of the page」
 *      「Your structured data must be a true representation of the page content」
 *      → 画面の「店ごとの価格」に**出ている行だけ**を数える。表に出していない店は数えない。
 *   5. 「Your product snippet may not display if the priceValidUntil property indicates a
 *      past date」→ 価格は1日1回のスナップショットなので、古いスナップショットのときは
 *      価格を出さない（offers を付けない）。出すときは取得日＋数日を priceValidUntil に入れる。
 *   6. aggregateRating / review は入れない。モールの星はMotoHubが集めたものではなく、
 *      「reviews or ratings not by actual users may result in manual action」に当たりうる。
 *      （中古バイクの Product でも同じ理由で撤去済み: components/jsonld/product.blade.php）
 *   7. FAQ の構造化データは入れない（方針）。
 *
 * ■ 入れないもの（嘘を作らないため）
 *   ・sku … MotoHubの在庫番号は無い
 *   ・gtin / image のモール画像 … 自分のものではない。画像は自分で撮った写真だけ
 *   ・availability … スナップショットは「取った日に出品があった」ことしか示さない
 *   ・brand … メーカーが分からない品番では付けない（品番の形からは決まらない）
 */
final class PartStructuredData
{
    /**
     * ページに出す構造化データ（ld+json にそのまま流す配列の列）。
     *
     * ★ noindex のページには何も出さない。検索結果に出さないページの印は意味がなく、
     *   中身が育っていないページを「商品」として差し出すことにもなる。
     *
     * @param  array<string, mixed>  $page  PartNumberPageService::page() の戻り
     * @param  bool  $indexable  PartNumberPageService::indexable()
     * @return array<int, array<string, mixed>>
     */
    public static function forPage(array $page, string $canonical, bool $indexable): array
    {
        if (! (bool) config('part_number_page.schema.enabled', true) || ! $indexable) {
            return [];
        }

        return [
            self::breadcrumb($page, $canonical),
            self::product($page, $canonical),
        ];
    }

    /**
     * パンくず（パーツ → 品番）。
     *
     * ★ 分類（ブレーキなど）は中段に入れない。品番の分類に対応するページがまだ無く、
     *   URLの無い中段を挟んでもGoogleには何も伝わらない。
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private static function breadcrumb(array $page, string $canonical): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                [
                    '@type' => 'ListItem',
                    'position' => 1,
                    'name' => 'パーツ',
                    'item' => route('parts.index'),
                ],
                [
                    '@type' => 'ListItem',
                    'position' => 2,
                    'name' => (string) $page['code'],
                    'item' => $canonical,
                ],
            ],
        ];
    }

    /**
     * Product（product snippet）。
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private static function product(array $page, string $canonical): array
    {
        $code = (string) $page['code'];
        $partName = trim((string) ($page['manual']['part_name'] ?? ''));

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            // 画面の h1（品番）と同じものを名乗る。手で入れた部品名があれば足す
            'name' => $partName !== '' ? $code.' '.$partName : $code,
            'mpn' => $code,
            'description' => '品番 '.$code.'（'.trim((string) ($page['summary'] ?? '')).'）が付く車種と、'
                .'楽天市場・Yahoo!ショッピングの価格の記録。',
            'url' => $canonical,
        ];

        $brand = self::brand($page);
        if ($brand !== null) {
            $schema['brand'] = ['@type' => 'Brand', 'name' => $brand];
        }

        $category = (array) ($page['category'] ?? []);
        if (($category['key'] ?? 'other') !== 'other' && ($category['label'] ?? '') !== '') {
            $schema['category'] = (string) $category['label'];
        }

        // 画像は自分で撮った写真だけ（モールの画像は商品カードの中で参照するだけ）
        $images = array_values(array_filter(array_map(
            fn (array $photo): string => (string) ($photo['url'] ?? ''),
            (array) ($page['photos'] ?? [])
        )));
        if ($images !== []) {
            $schema['image'] = $images;
        }

        $offers = self::offers($page, $canonical);
        if ($offers !== null) {
            $schema['offers'] = $offers;
        }

        return $schema;
    }

    /**
     * メーカー名（分かるときだけ）。
     *
     * 手で入れたメーカー → 適合車種のメーカーが1つに揃っているとき。
     * 混ざっている（複数メーカーの共通部品）ときは付けない。
     *
     * @param  array<string, mixed>  $page
     */
    private static function brand(array $page): ?string
    {
        $manual = trim((string) ($page['manual']['maker'] ?? ''));
        if ($manual !== '') {
            return $manual;
        }

        $makers = [];
        foreach ((array) ($page['models'] ?? []) as $model) {
            $maker = trim((string) ($model['maker'] ?? ''));
            if ($maker !== '') {
                $makers[$maker] = true;
            }
        }

        return count($makers) === 1 ? (string) array_key_first($makers) : null;
    }

    /**
     * AggregateOffer（純正・円のみ）。
     *
     * ■ 数えるもの
     *   画面の「店ごとの価格」に出ている行のうち、**純正・価格あり**のものだけ。
     *   ★ 社外・互換品は入れない。この Product は「品番＝その部品」なので、
     *     「この品番に適合する別の部品」の価格を混ぜると値段の意味が変わる。
     *   ★ eBayの価格は入れない（通貨が混ざる／8.1(d)）。
     *
     * ■ 古い価格は出さない
     *   スナップショットが config('part_number_page.schema.offer_max_age_days') より古い品番は
     *   offers を付けない（Product だけ出す）。
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>|null
     */
    private static function offers(array $page, string $canonical): ?array
    {
        $date = trim((string) ($page['snapshot_date'] ?? ''));
        if ($date === '') {
            return null;
        }

        $maxAge = max(0, (int) config('part_number_page.schema.offer_max_age_days', 7));
        $validDays = max(1, (int) config('part_number_page.schema.offer_valid_days', 7));

        $taken = Carbon::parse($date)->startOfDay();
        if ($taken->diffInDays(Carbon::today()) > $maxAge) {
            return null;
        }

        $prices = [];
        foreach ((array) (($page['shops'] ?? [])['rows'] ?? []) as $row) {
            $price = (int) ($row['price'] ?? 0);
            if ($price > 0 && ($row['is_genuine'] ?? false)) {
                $prices[] = $price;
            }
        }

        if ($prices === []) {
            return null;
        }

        return [
            '@type' => 'AggregateOffer',
            'priceCurrency' => 'JPY',
            'lowPrice' => min($prices),
            'highPrice' => max($prices),
            'offerCount' => count($prices),
            'url' => $canonical,
            // 価格は取得日のもの。これを過ぎたら Google は snippet を出さない（＝古い値で出さない）
            'priceValidUntil' => $taken->copy()->addDays($validDays)->toDateString(),
        ];
    }
}
