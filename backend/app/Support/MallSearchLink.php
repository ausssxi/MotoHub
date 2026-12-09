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
 *   よって楽天は「MotoHubの価格比較ページ（/parts/compare）」への内部リンクで受ける。
 *
 * ★ /parts/search は JSON API（生のJSONが返る）。人が踏むリンクに使わないこと。
 *   同じ注意は BatteryMaintenance / OilMaintenance にも書いてある。
 */
final class MallSearchLink
{
    /** 検索語の最大長（長すぎるクエリはモール側で弾かれるため） */
    private const MAX_QUERY = 100;

    /**
     * 「要確認」「未登録」の部品の検索語。形は「{メーカー名} {車種名} {部品名}」。
     *
     * ★ 型式（model_code）は入れない。2026-12-03 に本番で確認したところ、
     *   型式まで入れると0件になりやすかった（モール側の商品名に型式が入っていない）。
     *   型式は画面に表示するだけにして、検索語には使わない。
     */
    public static function query(?string $maker, string $modelName, string $keyword): string
    {
        $parts = array_filter([
            trim((string) $maker),
            trim($modelName),
            trim($keyword),
        ], fn ($v) => $v !== '');

        return Str::limit(implode(' ', $parts), self::MAX_QUERY, '');
    }

    /** 0件だったとき用の、部品名だけの検索語。 */
    public static function keywordOnly(string $keyword): string
    {
        return Str::limit(trim($keyword), self::MAX_QUERY, '');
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
     * モノタロウの検索URL。
     *
     * ★ 価格は取らない（利用規約で価格の転載が禁止されている）。品番で検索したページへのリンクだけ。
     */
    public static function monotaro(string $query): string
    {
        return config('part_price_compare.link_only.monotaro', 'https://www.monotaro.com/s/?q=').urlencode($query);
    }

    /**
     * モトカスタム店（カスタムジャパン）の検索URL。
     *
     * ★ 価格は取らない。公式APIが無く、価格はJSで描画されるためサーバーのHTMLにも入っていない。
     *   検索のパラメータ名は q（2026-12-09 に実地確認）。
     */
    public static function motoCustom(string $query): string
    {
        return config('part_price_compare.link_only.moto_custom', 'https://moto.customjapan.net/search?q=').urlencode($query);
    }

    /**
     * 品番ページに置く「探すだけ」のリンク集（価格は取らない相手）。
     *
     * @return array<int, array{key: string, label: string, note: string, url: string}>
     */
    public static function forPartNumber(string $code): array
    {
        return [
            ['key' => 'amazon', 'label' => 'Amazon', 'note' => '価格はAmazonで確認', 'url' => self::amazon($code)],
            ['key' => 'monotaro', 'label' => 'モノタロウ', 'note' => '価格はモノタロウで確認', 'url' => self::monotaro($code)],
            ['key' => 'moto_custom', 'label' => 'モトカスタム店', 'note' => '価格はモトカスタム店で確認', 'url' => self::motoCustom($code)],
        ];
    }

    /**
     * MotoHubの価格比較ページ（/parts/compare）。楽天・Yahoo!の商品をAPIで引いてHTMLで見せる。
     * 楽天のアフィリエイトはこの経路でだけ成立する。
     *
     * ★ /parts/search（JSON API）へは絶対にリンクしない（生JSONが表示される）。
     */
    public static function motohub(string $query): string
    {
        return route('parts.compare', ['keyword' => $query, 'ref' => 'parts-map']);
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
