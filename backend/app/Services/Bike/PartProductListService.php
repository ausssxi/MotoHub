<?php

declare(strict_types=1);

namespace App\Services\Bike;

use App\Models\BikeModel;
use App\Services\Parts\ProductSearchService;
use Illuminate\Support\Facades\Cache;

/**
 * パーツマップの部品1件ぶんの商品リスト（楽天・Yahoo!ショッピング）。
 *
 * 設計の肝：
 *  - 外部APIを叩くのは「部品の行を開いたとき」だけ。ページ表示では1件も叩かない
 *    （1ページに33部品あるので、まとめて叩くとレート制限に即当たる）。
 *  - 検索語は PartZoneService（＝画面と同じロジック）から取る。URLに検索語は載せない。
 *    任意の語でモールAPIを叩かせないため。
 *  - レート制御・ブレーカーは ProductSearchService（RakutenRateGate / YahooRateGate）が持つ。
 *    ここでは触らない。
 *  - 結果は24時間キャッシュ。キーには世代（v1）を入れる
 *    （cache:clear は使えない運用なので、作り直すときは v2 に上げる）。
 *  - 「0件」と「取得できなかった」を区別する。取得失敗は焼かない
 *    （焼くと、混み合っただけの空配列を24時間配り続けることになる）。
 */
final class PartProductListService
{
    /** 画面に出す最大件数（5〜8件に収める） */
    public const MAX_PRODUCTS = 8;

    /** モールから取る件数。両モールの上位から混ぜて MAX_PRODUCTS に絞る */
    private const HITS = 10;

    /** 24時間 */
    private const CACHE_TTL = 86400;

    private const CACHE_PREFIX = 'parts:map_products:v1:';

    /**
     * 間隔制御の順番待ちに使う上限（秒）。
     *
     * Webの既定は0.5秒だが、それでは楽天1.1秒・Yahoo2.1秒の枠を一度も取れない。
     * この経路は「行を開いたときに裏で走る取得」で、ページ描画を待たせないので数秒待ってよい。
     * 2.6秒あれば Yahoo の2.1秒間隔をまたげるため、1リクエストで
     * 「0件 → 部品名だけで再検索」まで到達できる。
     */
    private const GATE_MAX_WAIT = 2.6;

    public function __construct(
        private readonly PartZoneService $zones,
        private readonly ProductSearchService $search,
    ) {}

    /**
     * 部位キー＋並び順で指した部品の商品リスト。部品が無ければ null。
     *
     * @return array{
     *     item: array<string, mixed>,
     *     products: array<int, array<string, mixed>>,
     *     query: string,
     *     fallback_used: bool,
     *     unavailable: bool
     * }|null
     */
    public function forItem(BikeModel $model, string $zoneKey, int $index): ?array
    {
        $item = $this->zones->item($model, $zoneKey, $index);
        if ($item === null) {
            return null;
        }

        $query = (string) $item['query'];
        $result = $this->fetch($query);
        $fallbackUsed = false;

        // 0件なら、部品名だけの検索語で取り直す（「ヤマハ SR400 ガスケット」→「ガスケット」）。
        // 取得失敗（混み合い・ブレーカー）のときは再試行しない。追い打ちになるため。
        if ($result['products'] === [] && ! $result['unavailable'] && ! empty($item['fallback'])) {
            $fallbackQuery = (string) $item['fallback']['query'];
            $retry = $this->fetch($fallbackQuery);

            if ($retry['products'] !== []) {
                $result = $retry;
                $query = $fallbackQuery;
                $fallbackUsed = true;
            }
        }

        return [
            'item' => $item,
            'products' => $result['products'],
            'query' => $query,
            'fallback_used' => $fallbackUsed,
            'unavailable' => $result['unavailable'],
        ];
    }

    /**
     * 検索語1本ぶんの取得（キャッシュ込み）。
     *
     * @return array{products: array<int, array<string, mixed>>, unavailable: bool}
     */
    private function fetch(string $query): array
    {
        $key = self::CACHE_PREFIX.md5($query);

        $cached = Cache::get($key);
        if (is_array($cached)) {
            return ['products' => $cached, 'unavailable' => false];
        }

        $raw = $this->search->searchProducts($query, self::HITS, maxWait: self::GATE_MAX_WAIT);
        $errors = $this->search->lastErrors();
        $products = $this->pick($raw);

        if ($products !== []) {
            Cache::put($key, $products, self::CACHE_TTL);

            return ['products' => $products, 'unavailable' => false];
        }

        // 両モールが正常に答えて0件＝本当に0件。焼いて叩き直さない。
        if ($errors === []) {
            Cache::put($key, [], self::CACHE_TTL);

            return ['products' => [], 'unavailable' => false];
        }

        // 取得失敗。焼かずに「いま取れなかった」として返す。
        return ['products' => [], 'unavailable' => true];
    }

    /**
     * 両モールの上位から交互に拾って MAX_PRODUCTS 件に絞る。
     * 片方のモールだけで埋めないのは、価格とショップを見比べられるようにするため。
     *
     * @param  array<int, array<string, mixed>>  $raw
     * @return array<int, array<string, mixed>>
     */
    private function pick(array $raw): array
    {
        $rakuten = array_values(array_filter($raw, fn ($p) => ($p['mall'] ?? '') === 'rakuten'));
        $yahoo = array_values(array_filter($raw, fn ($p) => ($p['mall'] ?? '') === 'yahoo'));

        $out = [];
        $seen = [];

        for ($i = 0; $i < max(count($rakuten), count($yahoo)); $i++) {
            foreach ([$rakuten[$i] ?? null, $yahoo[$i] ?? null] as $product) {
                if ($product === null) {
                    continue;
                }
                // 同じ商品名が両モール・同一モール内で重複することがあるので1つにする
                $fingerprint = mb_strtolower(trim((string) $product['name']));
                if (isset($seen[$fingerprint])) {
                    continue;
                }
                $seen[$fingerprint] = true;
                $out[] = $product;

                if (count($out) >= self::MAX_PRODUCTS) {
                    return $out;
                }
            }
        }

        return $out;
    }
}
