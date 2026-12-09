<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\PartPriceSnapshot;
use App\Support\PartGenuine;
use App\Support\PartNumber;
use App\Support\RakutenRateGate;
use App\Support\YahooRateGate;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 品番（またはJAN）の価格比較。楽天市場・Yahoo!ショッピングの公式APIだけを使う。
 *
 * 設計:
 *  - 1回の比較で各モール config('part_price_compare.hits') 件まで取り、1本の配列にマージする。
 *  - 並び順は **価格の安い順**（初期設定）。
 *    ★ 送料の「金額」はどちらのAPIにも無い（楽天は postageFlag の0/1、Yahoo!は shipping.code だけ）。
 *      そのため推定の総額は作らない。出すのは「送料無料かどうか」のバッジまでにする。
 *      「送料無料を優先」した並びは画面の並び替え（JS）で選べるようにしてある。
 *  - 「最安値」として見せる値は価格そのものの最小。
 *  - 当日のスナップショット（part_price_snapshots）があればAPIを叩かない。
 *    再訪・リロード・クローラ巡回でモールAPIを消費しないため（楽天は実測で429を返す）。
 *  - どちらのモールが落ちても例外は投げない。取れた分だけ返す（最悪は空配列）。
 *
 * 除外: config('part_price_compare.exclude')。ウェビック楽天店（webike-rb）は出さない。
 */
final class PartPriceCompareService
{
    private const TIMEOUT = 10;

    private const YAHOO_URL = 'https://shopping.yahooapis.jp/ShoppingWebService/V3/itemSearch';

    /** @var array<string, string> 直近の取得で起きたモール別エラー */
    private array $lastErrors = [];

    public function __construct(
        private readonly RakutenRateGate $gate,
        private readonly YahooRateGate $yahooGate,
    ) {}

    /**
     * 品番（JAN・キーワードでも動く）の価格比較。
     *
     * @param  bool  $snapshot  true のとき当日スナップショットを読み書きする（品番・JANのときだけ true にする）
     * @return array{
     *     code: string,
     *     items: array<int, array<string, mixed>>,
     *     rakuten: array<int, array<string, mixed>>,
     *     yahoo: array<int, array<string, mixed>>,
     *     cheapest: ?array<string, mixed>,
     *     genuine_cheapest: ?array<string, mixed>,
     *     obtained: array{rakuten: bool, yahoo: bool},
     *     errors: array<string, string>,
     *     from_snapshot: bool,
     *     snapshot_date: string,
     * }
     */
    public function compare(string $query, bool $snapshot = true): array
    {
        $this->lastErrors = [];

        $code = PartNumber::normalize($query);
        $version = (string) config('part_price_compare.version', 'v1');
        $today = Carbon::today();
        $cacheKey = 'part_price_compare:'.$version.':'.$today->toDateString().':'.md5($code);

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        // ① 当日のスナップショット（APIを叩かない経路）
        if ($snapshot) {
            $row = PartPriceSnapshot::query()
                ->where('code', $code)
                ->where('version', $version)
                ->whereDate('snapshot_date', $today)
                ->first();

            if ($row !== null) {
                $payload = (array) $row->payload;
                $result = $this->buildResult(
                    $code,
                    (array) ($payload['items'] ?? []),
                    // 保存時にどちらのモールから取れたかも持っている（片方失敗の日を「0件」と誤読しないため）
                    (array) ($payload['obtained'] ?? ['rakuten' => true, 'yahoo' => true]),
                    true,
                    $today
                );
                Cache::put($cacheKey, $result, (int) config('part_price_compare.cache_ttl', 600));

                return $result;
            }
        }

        // ② モールから取得
        [$items, $obtained] = $this->fetch($code);

        $result = $this->buildResult($code, $items, $obtained, false, $today);

        // 片方でも取れたら当日分として保存。両方ダメなら書かない（「0件」として配らないため）
        if ($snapshot && ($obtained['rakuten'] || $obtained['yahoo'])) {
            $this->store($code, $version, $today, $result);
        }

        Cache::put(
            $cacheKey,
            $result,
            ($obtained['rakuten'] && $obtained['yahoo'])
                ? (int) config('part_price_compare.cache_ttl', 600)
                : (int) config('part_price_compare.cache_ttl_on_failure', 60)
        );

        return $result;
    }

    /** 直近の compare() で起きたモール別エラー（空配列ならエラー無し）。 */
    public function lastErrors(): array
    {
        return $this->lastErrors;
    }

    // ───────────────────────── 取得 ─────────────────────────

    /**
     * 楽天・Yahoo! を並列で取得して正規化した配列を返す。
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array{rakuten: bool, yahoo: bool}}
     */
    private function fetch(string $code): array
    {
        $hits = max(1, min(30, (int) config('part_price_compare.hits', 30)));

        // 両モールともゲート（間隔制御＋ブレーカー）を通す。迂回はしない。
        $rakutenAllowed = $this->allow($this->gate, 'rakuten', $code);
        $yahooAllowed = $this->allow($this->yahooGate, 'yahoo', $code);

        $responses = Http::pool(function ($pool) use ($rakutenAllowed, $yahooAllowed, $code, $hits) {
            $requests = [];

            if ($rakutenAllowed) {
                // ★ 品番検索では「バイク」の前置とジャンル絞り（genreId）を付けない。
                //   品番は十分に特異で、絞ると純正部品が別ジャンルに置かれている取りこぼしが出る。
                $requests[] = $pool->as('rakuten')
                    ->withHeaders([
                        'Origin' => 'https://motohub.jp',
                        'Referer' => 'https://motohub.jp',
                        'User-Agent' => 'MotoHub',
                    ])
                    ->timeout(self::TIMEOUT)
                    ->get(config('services.rakuten.item_search_url'), array_filter([
                        'applicationId' => config('services.rakuten.app_id'),
                        'accessKey' => config('services.rakuten.access_key'),
                        'keyword' => $code,
                        'hits' => $hits,
                        'page' => 1,
                        'format' => 'json',
                        'affiliateId' => config('services.rakuten.affiliate_id'),
                    ]));
            }

            if ($yahooAllowed) {
                $requests[] = $pool->as('yahoo')
                    ->timeout(self::TIMEOUT)
                    ->get(self::YAHOO_URL, [
                        'appid' => config('services.yahoo_shopping.client_id'),
                        'query' => $code,
                        'results' => $hits,
                        'start' => 1,
                        'sort' => '+price',
                    ]);
            }

            return $requests;
        });

        $rakutenJson = $rakutenAllowed ? $this->json($responses, 'rakuten', $this->gate, $code) : null;
        $yahooJson = $yahooAllowed ? $this->json($responses, 'yahoo', $this->yahooGate, $code) : null;

        $items = array_merge(
            $this->normalizeRakuten($rakutenJson ?? []),
            $this->normalizeYahoo($yahooJson ?? []),
        );

        return [$items, [
            'rakuten' => $rakutenAllowed && $rakutenJson !== null,
            'yahoo' => $yahooAllowed && $yahooJson !== null,
        ]];
    }

    /** ゲートを通れるか（休止中・枠が取れないときは叩かない）。 */
    private function allow(RakutenRateGate|YahooRateGate $gate, string $mall, string $code): bool
    {
        if ($gate->isPaused()) {
            $this->lastErrors[$mall] = $gate->pausedReason();

            return false;
        }

        if (! $gate->acquireSlot()) {
            $this->lastErrors[$mall] = $gate->waitExceededReason();

            return false;
        }

        return true;
    }

    /**
     * pool のレスポンスからJSONを取り出す。429 ならブレーカーを立てる。
     *
     * ⚠️ Http::pool は接続できなかったリクエストに対して Response ではなく例外オブジェクトを **返す**
     *    （投げない）。型を確かめないと ->successful() で落ちる（本番で一度発生している）。
     */
    private function json(array $responses, string $mall, RakutenRateGate|YahooRateGate $gate, string $code): ?array
    {
        $result = $responses[$mall] ?? null;

        if ($result instanceof Response) {
            if (! $result->successful()) {
                $this->lastErrors[$mall] = 'HTTP '.$result->status();
                $gate->logErrorResponse('PartPriceCompareService', $result->status(), $code, $result->body());

                if ($result->status() === 429) {
                    $gate->pause($code, 'PartPriceCompareService');
                }

                return null;
            }

            $json = $result->json();

            return is_array($json) ? $json : null;
        }

        if ($result instanceof Throwable) {
            $this->lastErrors[$mall] = '接続できず: '.$result->getMessage();
            Log::warning("PartPriceCompareService {$mall} へ接続できませんでした", [
                'code' => $code,
                'error' => $result->getMessage(),
            ]);
        }

        return null;
    }

    // ───────────────────────── 正規化 ─────────────────────────

    /**
     * 楽天の商品を正規化。送料は postageFlag（0=送料込み/無料・1=送料別）だけが頼り。
     *
     * @return array<int, array<string, mixed>>
     */
    private function normalizeRakuten(array $json): array
    {
        $excluded = (array) config('part_price_compare.exclude.rakuten_shop_codes', []);
        $limit = (int) config('part_price_compare.caption_limit', 1000);

        $out = [];
        foreach ($json['Items'] ?? [] as $wrapper) {
            $item = $wrapper['Item'] ?? $wrapper;

            $shopCode = (string) ($item['shopCode'] ?? '');
            if ($shopCode !== '' && in_array($shopCode, $excluded, true)) {
                continue;
            }

            $name = (string) ($item['itemName'] ?? '');
            $url = (string) ($item['itemUrl'] ?? '');
            if ($name === '' || $url === '') {
                continue;
            }

            $caption = strip_tags((string) ($item['itemCaption'] ?? ''));
            $codes = PartsCodeExtractor::extract($name, $caption);

            $out[] = [
                'mall' => 'rakuten',
                'name' => $name,
                'price' => (int) ($item['itemPrice'] ?? 0),
                'image' => (string) ($item['mediumImageUrls'][0]['imageUrl'] ?? ''),
                'url' => $url,
                'shop' => (string) ($item['shopName'] ?? ''),
                'shop_code' => $shopCode,
                'review_count' => (int) ($item['reviewCount'] ?? 0),
                'review_avg' => (float) ($item['reviewAverage'] ?? 0),
                'point_rate' => (int) ($item['pointRate'] ?? 1),
                'caption' => mb_substr($caption, 0, 200),
                'caption_full' => mb_substr($caption, 0, $limit),
                'postage_flag' => (int) ($item['postageFlag'] ?? 1),
                // 0=送料込み/送料無料, 1=送料別
                'shipping' => ((int) ($item['postageFlag'] ?? 1)) === 0 ? 'free' : 'extra',
                'jan_code' => $codes['jan'],
                'part_number' => $codes['partNumber'],
            ];
        }

        return $out;
    }

    /**
     * Yahoo! の商品を正規化。URL は ValueCommerce でラップしてアフィリエイト化する。
     *
     * 送料は shipping.code だけ（実測の分布: 1=設定なし / 2=送料無料）。
     *   2 → free, 3 → conditional（条件付き送料無料）, それ以外 → unknown
     *
     * @return array<int, array<string, mixed>>
     */
    private function normalizeYahoo(array $json): array
    {
        $excluded = (array) config('part_price_compare.exclude.yahoo_seller_ids', []);
        $vcSid = config('services.yahoo_shopping.valuecommerce_sid');
        $vcPid = config('services.yahoo_shopping.valuecommerce_pid');

        $out = [];
        foreach ($json['hits'] ?? [] as $hit) {
            $sellerId = (string) ($hit['seller']['sellerId'] ?? '');
            if ($sellerId !== '' && in_array($sellerId, $excluded, true)) {
                continue;
            }

            $name = (string) ($hit['name'] ?? '');
            $url = (string) ($hit['url'] ?? '');
            if ($name === '' || $url === '') {
                continue;
            }

            if ($vcSid && $vcPid) {
                $url = 'https://ck.jp.ap.valuecommerce.com/servlet/referral?sid='.$vcSid
                    .'&pid='.$vcPid
                    .'&vc_url='.urlencode($url);
            }

            $shippingCode = (int) ($hit['shipping']['code'] ?? 0);

            $out[] = [
                'mall' => 'yahoo',
                'name' => $name,
                'price' => (int) ($hit['price'] ?? 0),
                'image' => (string) ($hit['image']['medium'] ?? $hit['image']['small'] ?? ''),
                'url' => $url,
                'shop' => (string) ($hit['seller']['name'] ?? ''),
                'shop_code' => $sellerId,
                'review_count' => (int) ($hit['review']['count'] ?? 0),
                'review_avg' => (float) ($hit['review']['rate'] ?? 0),
                'point_rate' => 1,
                'caption' => '',
                'caption_full' => '',
                'postage_flag' => null,
                'shipping' => match ($shippingCode) {
                    2 => 'free',
                    3 => 'conditional',
                    default => 'unknown',
                },
                'jan_code' => ($hit['janCode'] ?? '') !== '' ? (string) $hit['janCode'] : null,
                'part_number' => null,
            ];
        }

        return $out;
    }

    // ───────────────────────── 組み立て・保存 ─────────────────────────

    /**
     * 並び順と最安値を決めて結果の形にする。
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array{rakuten: bool, yahoo: bool}  $obtained
     * @return array<string, mixed>
     */
    private function buildResult(string $code, array $items, array $obtained, bool $fromSnapshot, Carbon $date): array
    {
        $items = array_values(array_filter($items, fn (array $i) => ($i['price'] ?? 0) > 0));

        // 純正かどうかは商品名と店名から毎回付け直す（判定を直したとき、保存済みのスナップショットにも効く）
        $items = array_map(function (array $item): array {
            $item['is_genuine'] = PartGenuine::isGenuine(
                (string) ($item['name'] ?? ''),
                (string) ($item['shop'] ?? '')
            );

            return $item;
        }, $items);

        // 一覧の並びは「価格の安い順」。
        // ★ 以前は送料無料を先に出していたが、実データでは送料無料の商品が多く、
        //   本当の最安（送料が設定なしの商品）が一覧の10件目以降に沈んでしまった。
        //   送料無料はバッジと「送料無料のみ」フィルタで分かるようにして、
        //   「送料無料を優先」したい人は画面の並び替えで選ぶ（JS側）。
        usort($items, fn (array $a, array $b): int => $a['price'] <=> $b['price']);

        $byPrice = $items;
        $cheapest = $byPrice[0] ?? null;

        // モール別は価格の安い順（画面の「楽天の最安」「Yahoo!の最安」が実際の最安になるように）
        $rakuten = array_values(array_filter($byPrice, fn (array $i) => $i['mall'] === 'rakuten'));
        $yahoo = array_values(array_filter($byPrice, fn (array $i) => $i['mall'] === 'yahoo'));

        // 純正の最安（純正と互換品が同じ品番で並ぶので、全体の最安とは別に出す）
        $genuineCheapest = null;
        foreach ($byPrice as $item) {
            if ($item['is_genuine'] ?? false) {
                $genuineCheapest = $item;
                break;
            }
        }

        return [
            'code' => $code,
            'items' => $items,
            'rakuten' => $rakuten,
            'yahoo' => $yahoo,
            'cheapest' => $cheapest,
            'genuine_cheapest' => $genuineCheapest,
            'obtained' => $obtained,
            'errors' => $this->lastErrors,
            'from_snapshot' => $fromSnapshot,
            'snapshot_date' => $date->toDateString(),
        ];
    }

    /** 当日分として保存（1品番×1日×1世代で1行）。 */
    private function store(string $code, string $version, Carbon $date, array $result): void
    {
        try {
            PartPriceSnapshot::updateOrCreate(
                ['code' => $code, 'version' => $version, 'snapshot_date' => $date->toDateString()],
                [
                    'payload' => ['items' => $result['items'], 'obtained' => $result['obtained']],
                    'rakuten_count' => count($result['rakuten']),
                    'yahoo_count' => count($result['yahoo']),
                    'cheapest_price' => $result['cheapest']['price'] ?? null,
                    'fetched_at' => now(),
                ]
            );
        } catch (Throwable $e) {
            // 保存に失敗しても画面は出す（次のリクエストで取り直すだけ）
            Log::warning('PartPriceCompareService スナップショットの保存に失敗', [
                'code' => $code,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
