<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/**
 * 各モールの「検索リンク」を1か所で組み立てる。
 *
 * これまで同じURLが3箇所にコピーされていた：
 *   - app/Http/Controllers/Parts/PartsController.php（Amazon）
 *   - resources/views/bikes/show.blade.php（Yahoo!ショッピング・Amazon）
 *   - resources/views/parts/index.blade.php の JS（Amazon・Yahoo!ショッピング）
 * PHP側の2つはこのクラスに寄せた。JS側は画面内で組み立てる必要があるため、
 * 同じ値（タグ・ベースURL）を @json で渡す形のまま残している。
 *
 * ★ 楽天だけ外部検索URLを作らない。楽天の検索URLは素のままだとアフィリエイトにならず、
 *   商品リンクは ProductSearchService（APIがaffiliateId付きのURLを返す）経由が正。
 *   よって楽天は「MotoHubの横断検索（/parts/search）」への内部リンクで受ける。
 */
final class MallSearchLink
{
    /** 検索語の最大長（長すぎるクエリはモール側で弾かれるため） */
    private const MAX_QUERY = 100;

    /**
     * 車種・型式・部品名から検索語を作る。
     * 形は「{車種名} {型式} {キーワード}」。型式が空なら車種名のみ。
     */
    public static function query(string $modelName, ?string $modelCode, string $keyword): string
    {
        $parts = array_filter([
            trim($modelName),
            self::normalizeModelCode($modelCode),
            trim($keyword),
        ], fn ($v) => $v !== '' && $v !== null);

        return Str::limit(implode(' ', $parts), self::MAX_QUERY, '');
    }

    /**
     * 型式の正規化。bike_models.model_code は「ホンダ・JBH-AC16」のように
     * メーカー名が前置された行が混ざるので、「・」より後ろだけを使う。
     * ★ 元データは書き換えない（表示・検索語の生成時だけの処理）。
     */
    public static function normalizeModelCode(?string $modelCode): ?string
    {
        if ($modelCode === null) {
            return null;
        }

        $value = trim($modelCode);
        if ($value === '') {
            return null;
        }

        // 全角中黒・半角スラッシュ等の区切りでメーカー名が付くケースだけを落とす
        if (str_contains($value, '・')) {
            $value = trim((string) Str::afterLast($value, '・'));
        }

        return $value !== '' ? $value : null;
    }

    /** Amazon の検索URL（アソシエイトタグがあれば付ける）。 */
    public static function amazon(string $query): string
    {
        $url = 'https://www.amazon.co.jp/s?k='.urlencode($query);
        $tag = config('services.amazon.associate_tag');

        if ($tag) {
            $url .= '&tag='.urlencode((string) $tag);
        }

        return $url;
    }

    /** Yahoo!ショッピングの検索URL。 */
    public static function yahooShopping(string $query): string
    {
        return 'https://shopping.yahoo.co.jp/search?p='.urlencode($query);
    }

    /**
     * MotoHubの横断検索（/parts/search）。楽天・Yahoo!の商品をAPIで引く内部ページ。
     * 楽天のアフィリエイトはこの経路でだけ成立する。
     */
    public static function motohub(string $query): string
    {
        return route('parts.search', ['keyword' => $query]);
    }

    /**
     * 画面にそのまま並べられる形で返す。
     *
     * @return array<int, array{key: string, label: string, url: string, external: bool}>
     */
    public static function all(string $query): array
    {
        return [
            ['key' => 'motohub', 'label' => '楽天・Yahoo!を横断', 'url' => self::motohub($query), 'external' => false],
            ['key' => 'yahoo', 'label' => 'Yahoo!ショッピング', 'url' => self::yahooShopping($query), 'external' => true],
            ['key' => 'amazon', 'label' => 'Amazon', 'url' => self::amazon($query), 'external' => true],
        ];
    }
}
