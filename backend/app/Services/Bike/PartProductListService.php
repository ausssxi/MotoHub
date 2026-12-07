<?php

declare(strict_types=1);

namespace App\Services\Bike;

use App\Models\BikeModel;
use App\Services\Parts\AftermarketFitmentService;
use App\Services\Parts\EbayPartDisplayService;
use App\Services\Parts\ProductSearchService;
use App\Support\ProductNameFilter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * パーツマップの部品1件ぶんの商品リスト（楽天・Yahoo!ショッピング）。
 *
 * 設計の肝：
 *  - 外部APIを叩くのは「部品の行を開いたとき」だけ。ページ表示では1件も叩かない
 *    （1ページに31部品あるので、まとめて叩くとレート制限に即当たる）。
 *  - 検索語は PartZoneService（＝画面と同じロジック）から取る。URLに検索語は載せない。
 *    任意の語でモールAPIを叩かせないため。
 *  - 取った商品は部品ごとの除外語・必須語でふるう（config/part_zones.php）。
 *    ふるった結果が足りなければ2ページ目まで取りに行く。
 *  - レート制御・ブレーカーは ProductSearchService（RakutenRateGate / YahooRateGate）が持つ。
 *    ここでは待ち時間の上限だけ渡す。
 *  - 結果は24時間キャッシュ。キーには世代（v2）を入れる
 *    （cache:clear は使えない運用なので、作り直すときは v3 に上げる）。
 *  - 「0件」と「取得できなかった」を区別する。取得失敗は焼かない
 *    （焼くと、混み合っただけの空配列を24時間配り続けることになる）。
 */
final class PartProductListService
{
    /**
     * キャッシュの世代。
     * ★ 焼くのはモールから取った「素の一覧」で、除外語・必須語で絞るのは取り出したあと。
     *   そうしておくと、語を調整したときにキャッシュを作り直さなくても次の表示から効く。
     */
    private const CACHE_PREFIX = 'parts:map_products:v3:';

    /** 素の一覧として焼いておく上限（絞り込みで減るぶんの余裕を持たせる） */
    private const CACHE_MAX_RAW = 60;

    /** 24時間 */
    private const CACHE_TTL = 86400;

    /**
     * 間隔制御の順番待ちに使う上限（秒）。
     *
     * Webの既定は0.5秒だが、それでは楽天1.1秒・Yahoo2.1秒の枠を一度も取れない。
     * この経路は「行を開いたときに裏で走る取得」で、ページ描画を待たせないので数秒待ってよい。
     */
    private const GATE_MAX_WAIT = 2.6;

    /**
     * 1リクエストで検索に使ってよい時間（秒）。
     * 製品名での検索・2ページ目の取得は、これを超えたら打ち切る（待たせすぎない）。
     */
    private const TIME_BUDGET = 7.0;

    public function __construct(
        private readonly PartZoneService $zones,
        private readonly ProductSearchService $search,
        private readonly AftermarketFitmentService $shopFitments,
        private readonly EbayPartDisplayService $ebayParts,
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
        $result = $this->collect($item, $query);
        $fallbackUsed = false;

        // 0件なら、部品名だけの検索語で取り直す（「ヤマハ SR400 ガスケット」→「ガスケット」）。
        // 取得失敗（混み合い・ブレーカー）のときは再試行しない。追い打ちになるため。
        if ($result['products'] === [] && ! $result['unavailable'] && ! empty($item['fallback'])) {
            $fallbackQuery = (string) $item['fallback']['query'];
            $retry = $this->collect($item, $fallbackQuery);

            if ($retry['products'] !== []) {
                $result = $retry;
                $query = $fallbackQuery;
                $fallbackUsed = true;
            }
        }

        return [
            'item' => $item,
            // 社外品の適合（ショップ記載）が入っている品番には印を付ける
            'products' => $this->withShopFitments($model, $result['products']),
            // この部品に対応づけられたeBayの純正品番（config/ebay_part_zones.php）
            'ebayParts' => $this->ebayParts->forPartKey($model, (string) ($item['key'] ?? '')),
            // この部品に対応づけられた社外品の適合（config/mall_part_zones.php）
            'shopFitments' => $this->shopFitments->forPartKey($model, (string) ($item['key'] ?? '')),
            'query' => $query,
            'fallback_used' => $fallbackUsed,
            'unavailable' => $result['unavailable'],
        ];
    }

    /**
     * 商品に「適合（ショップ記載）」の印を付ける。
     *
     * ★ 照合は商品名から取り出したメーカー品番で行う（モールの商品IDは持っていない）。
     *   aftermarket_fitments に無い品番には何も付かない＝印が付くのは、
     *   ショップが説明文にその車種の型式を書いていた品番だけ。
     * ★ キャッシュは素の一覧（モールの結果）に対して焼く。印はそのあとで付けるので、
     *   取り込みで適合が増えたら、キャッシュを作り直さなくても次の表示から付く。
     *
     * @param  array<int, array<string, mixed>>  $products
     * @return array<int, array<string, mixed>>
     */
    private function withShopFitments(BikeModel $model, array $products): array
    {
        if ($products === []) {
            return $products;
        }

        $index = $this->shopFitments->indexForModel($model);
        if ($index === []) {
            return $products;
        }

        foreach ($products as $i => $product) {
            $badge = $this->shopFitments->badgeFor($index, (string) ($product['name'] ?? ''));
            if ($badge !== null) {
                $products[$i]['shop_fitment'] = $badge;
            }
        }

        return $products;
    }

    /**
     * 検索語1本ぶんの商品（キャッシュ込み）。
     *
     * 1) 推奨品の製品名があれば、その検索結果を先頭に置く
     * 2) 検索語で取る
     * 3) 除外語・必須語でふるって足りなければ2ページ目まで取る
     *
     * @param  array<string, mixed>  $item
     * @return array{products: array<int, array<string, mixed>>, unavailable: bool}
     */
    private function collect(array $item, string $query): array
    {
        $nameQuery = $item['name_query'] ?? null;
        $key = self::CACHE_PREFIX.md5($query.'|'.(string) $nameQuery);
        $max = (int) config('part_search.max_products', 8);

        $cached = Cache::get($key);
        if (is_array($cached)) {
            return ['products' => $this->pick($item, $cached, $max), 'unavailable' => false];
        }

        $maxPages = (int) config('part_search.max_pages', 2);
        $startedAt = microtime(true);

        $raw = [];
        $failures = 0;
        $attempts = 0;

        // 探す順番：推奨品の製品名 → 検索語 → 検索語の2ページ目…
        $rounds = [];
        if (is_string($nameQuery) && $nameQuery !== '') {
            $rounds[] = ['query' => $nameQuery, 'page' => 1];
        }
        for ($page = 1; $page <= max(1, $maxPages); $page++) {
            $rounds[] = ['query' => $query, 'page' => $page];
        }

        foreach ($rounds as $round) {
            // 絞ったあとで足りていれば、次のページは取りに行かない
            if (count($this->filter($item, $raw)['products']) >= $max) {
                break;
            }
            // 1回目以降は時間切れで打ち切る（開いた行を何秒も待たせない）
            if ($attempts > 0 && (microtime(true) - $startedAt) > self::TIME_BUDGET) {
                break;
            }

            $attempts++;
            $found = $this->search->searchProducts(
                $round['query'],
                (int) config('part_search.hits', 20),
                page: $round['page'],
                maxWait: self::GATE_MAX_WAIT,
            );
            if ($this->search->lastErrors() !== []) {
                $failures++;
            }

            $raw = $this->append($raw, $found, self::CACHE_MAX_RAW);
        }

        $filtered = $this->filter($item, $raw);

        // あとで語を調整するために、落とした件数を残す
        Log::info('parts_map.filtered', [
            'part' => $item['label'] ?? '',
            'query' => $query,
            'name_query' => $nameQuery,
            'found' => count($raw),
            'kept' => count($filtered['products']),
            'excluded' => $filtered['excluded'],
            'missing_required' => $filtered['missing'],
            'rounds' => $attempts,
        ]);

        if ($raw !== []) {
            // 焼くのは素の一覧。絞り込みは取り出すたびに行う（語を変えたらすぐ効く）
            Cache::put($key, $raw, self::CACHE_TTL);

            return ['products' => $this->pick($item, $raw, $max), 'unavailable' => false];
        }

        // 全部のモールが正常に答えて0件＝本当に0件。焼いて叩き直さない。
        if ($failures === 0) {
            Cache::put($key, [], self::CACHE_TTL);

            return ['products' => [], 'unavailable' => false];
        }

        // 取得失敗。焼かずに「いま取れなかった」として返す。
        return ['products' => [], 'unavailable' => true];
    }

    /**
     * 素の一覧 → 除外語・必須語で絞る。
     *
     * @param  array<string, mixed>  $item
     * @param  array<int, array<string, mixed>>  $raw
     * @return array{products: array<int, array<string, mixed>>, excluded: int, missing: int}
     */
    private function filter(array $item, array $raw): array
    {
        return ProductNameFilter::apply(
            $raw,
            $item['exclude'] ?? [],
            $item['require'] ?? [],
            $item['prefer'] ?? [],
            $item['require_all'] ?? [],
        );
    }

    /**
     * 画面に出すぶんを選ぶ（絞り込み → 両モールから交互に $max 件）。
     *
     * @param  array<string, mixed>  $item
     * @param  array<int, array<string, mixed>>  $raw
     * @return array<int, array<string, mixed>>
     */
    private function pick(array $item, array $raw, int $max): array
    {
        return $this->merge([], $this->filter($item, $raw)['products'], $max);
    }

    /**
     * 取得した素の一覧を足していく（同じ商品名は1つ・順序は取得順）。
     *
     * @param  array<int, array<string, mixed>>  $raw
     * @param  array<int, array<string, mixed>>  $found
     * @return array<int, array<string, mixed>>
     */
    private function append(array $raw, array $found, int $max): array
    {
        $seen = [];
        foreach ($raw as $product) {
            $seen[$this->fingerprint($product)] = true;
        }

        foreach ($found as $product) {
            if (count($raw) >= $max) {
                break;
            }
            $fingerprint = $this->fingerprint($product);
            if (isset($seen[$fingerprint])) {
                continue;
            }
            $seen[$fingerprint] = true;
            $raw[] = $product;
        }

        return $raw;
    }

    /**
     * 既に集めたぶんへ、両モールの上位から交互に足して $max 件まで埋める。
     * 片方のモールだけで埋めないのは、価格とショップを見比べられるようにするため。
     *
     * @param  array<int, array<string, mixed>>  $collected
     * @param  array<int, array<string, mixed>>  $add
     * @return array<int, array<string, mixed>>
     */
    private function merge(array $collected, array $add, int $max): array
    {
        $seen = [];
        foreach ($collected as $product) {
            $seen[$this->fingerprint($product)] = true;
        }

        $rakuten = array_values(array_filter($add, fn ($p) => ($p['mall'] ?? '') === 'rakuten'));
        $yahoo = array_values(array_filter($add, fn ($p) => ($p['mall'] ?? '') === 'yahoo'));

        for ($i = 0; $i < max(count($rakuten), count($yahoo)); $i++) {
            foreach ([$rakuten[$i] ?? null, $yahoo[$i] ?? null] as $product) {
                if ($product === null) {
                    continue;
                }
                $fingerprint = $this->fingerprint($product);
                if (isset($seen[$fingerprint])) {
                    continue;
                }
                $seen[$fingerprint] = true;
                $collected[] = $product;

                if (count($collected) >= $max) {
                    return $collected;
                }
            }
        }

        return $collected;
    }

    /** 同じ商品名は1つにする（両モール・同一モール内の重複を落とす）。 */
    private function fingerprint(array $product): string
    {
        return ProductNameFilter::normalize((string) ($product['name'] ?? ''));
    }
}
