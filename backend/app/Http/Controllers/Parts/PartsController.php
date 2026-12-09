<?php

namespace App\Http\Controllers\Parts;

use App\Http\Controllers\Controller;
use App\Models\BikeModel;
use App\Services\Parts\PartPriceCompareService;
use App\Services\Parts\PartsCodeExtractor;
use App\Services\Parts\PartSummary;
use App\Support\MallSearchLink;
use App\Support\PartNumber;
use App\Support\RakutenRateGate;
use App\Support\YahooRateGate;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PartsController extends Controller
{
    // 価格比較（/parts/compare）の取得・キャッシュ・スナップショットは
    // App\Services\Parts\PartPriceCompareService へ移した。TTLは config/part_price_compare.php。

    /**
     * キーワード組み立て（共通）
     */
    private function buildSearchQuery(Request $request): string
    {
        $parts = ['バイク'];
        if ($request->filled('keyword')) {
            $parts[] = $request->input('keyword');
        }
        if ($request->filled('bike')) {
            $parts[] = $request->input('bike');
        }
        if ($request->filled('category')) {
            $parts[] = $request->input('category');
        }

        return implode(' ', $parts);
    }

    /**
     * 楽天API呼び出し（共通）
     * $genreId を指定するとジャンル絞り込み（200305=バイク用品）
     */
    private function fetchRakuten(string $searchQuery, int $page = 1, int $hits = 30, ?int $genreId = null): ?array
    {
        $appId = config('services.rakuten.app_id');
        $accessKey = config('services.rakuten.access_key');
        if (! $appId || ! $accessKey) {
            return null;
        }

        $cacheKey = 'rakuten_parts_'.md5($searchQuery.'_page_'.$page.'_hits_'.$hits.'_genre_'.($genreId ?? 0));

        return Cache::remember($cacheKey, 600, function () use ($appId, $accessKey, $searchQuery, $page, $hits, $genreId) {
            $gate = app(RakutenRateGate::class);

            // 楽天のレート枠は全経路の共有。休止中はここでも叩かない（迂回はしない）。
            if ($gate->isPaused()) {
                Log::warning('PartsController rakuten がエラー応答', [
                    'status' => 0,
                    'keyword' => $searchQuery,
                    'body' => $gate->pausedReason(),
                ]);

                return null;
            }

            // 間隔制御の枠を取れなければ叩かずに null を返す（CLI=5秒/Web=0.5秒はゲートが判定）。
            if (! $gate->acquireSlot()) {
                Log::warning('PartsController rakuten がエラー応答', [
                    'status' => 0,
                    'keyword' => $searchQuery,
                    'body' => $gate->waitExceededReason(),
                ]);

                return null;
            }

            $params = [
                'applicationId' => $appId,
                'accessKey' => $accessKey,
                'keyword' => $searchQuery,
                'hits' => $hits,
                'page' => $page,
                'format' => 'json',
            ];
            if ($genreId) {
                $params['genreId'] = $genreId;
            }
            $affiliateId = config('services.rakuten.affiliate_id');
            if ($affiliateId) {
                $params['affiliateId'] = $affiliateId;
            }

            $response = Http::withHeaders([
                'Origin' => 'https://motohub.jp',
                'Referer' => 'https://motohub.jp',
                'User-Agent' => 'MotoHub',
            ])->timeout(10)->get(config('services.rakuten.item_search_url'), $params);

            if (! $response->successful()) {
                // かつては失敗を無言で null にしていた。429を「取得できず」と混同すると障害が見えないため、
                // ProductSearchService と同じ書式（status/keyword/本文先頭200文字）でログに残す。
                $gate->logErrorResponse('PartsController', $response->status(), $searchQuery, $response->body());

                if ($response->status() === 429) {
                    $gate->pause($searchQuery, 'PartsController');
                }

                return null;
            }

            return $response->json();
        });
    }

    /**
     * 楽天レスポンス整形（共通）
     * $withCodes=true の場合、itemCaption からJAN/品番を抽出して付与
     */
    private function formatRakutenItems(array $data, bool $withCodes = false): array
    {
        return collect($data['Items'] ?? [])->map(function ($wrapper) use ($withCodes) {
            $item = $wrapper['Item'] ?? $wrapper;
            $result = [
                'name' => $item['itemName'] ?? '',
                'price' => $item['itemPrice'] ?? 0,
                'image' => $item['mediumImageUrls'][0]['imageUrl'] ?? '',
                'url' => $item['itemUrl'] ?? '',
                'shop' => $item['shopName'] ?? '',
                'review_count' => $item['reviewCount'] ?? 0,
                'review_avg' => $item['reviewAverage'] ?? 0,
                'caption' => mb_substr(strip_tags($item['itemCaption'] ?? ''), 0, 200),
                'caption_full' => strip_tags($item['itemCaption'] ?? ''),
                'postage_flag' => (int) ($item['postageFlag'] ?? 0),
                // 楽天の postageFlag は 0=送料込み/送料無料・1=送料別。
                // 画面はこの 'shipping' を見る（postage_flag の0/1を画面側で読み違える事故があったため）。
                'shipping' => ((int) ($item['postageFlag'] ?? 1)) === 0 ? 'free' : 'extra',
                'point_rate' => (int) ($item['pointRate'] ?? 1),
            ];
            if ($withCodes) {
                $codes = PartsCodeExtractor::extract(
                    $item['itemName'] ?? '',
                    $item['itemCaption'] ?? ''
                );
                $result['jan_code'] = $codes['jan'];
                $result['part_number'] = $codes['partNumber'];
            }

            return $result;
        })->all();
    }

    /**
     * Yahoo API呼び出し（共通）
     */
    private function fetchYahoo(string $searchQuery, int $page = 1, int $results = 20): ?array
    {
        $clientId = config('services.yahoo_shopping.client_id');
        if (! $clientId) {
            return null;
        }

        $cacheKey = 'yahoo_parts_'.md5($searchQuery.'_page_'.$page.'_results_'.$results);

        return Cache::remember($cacheKey, 600, function () use ($clientId, $searchQuery, $page, $results) {
            // 間隔制御（2.1秒＝公式上限 30req/分）。枠が取れなければ Yahoo は叩かずに null を返す。
            // キャッシュ未ヒット時だけ通るので、表示のたびに待たされることはない。
            $gate = app(YahooRateGate::class);
            if ($gate->isPaused() || ! $gate->acquireSlot()) {
                return null;
            }

            $start = ($page - 1) * $results + 1;
            $response = Http::timeout(10)->get('https://shopping.yahooapis.jp/ShoppingWebService/V3/itemSearch', [
                'appid' => $clientId,
                'query' => $searchQuery,
                'results' => $results,
                'start' => $start,
                'sort' => '+price',
            ]);

            return $response->successful() ? $response->json() : null;
        });
    }

    /**
     * Yahooレスポンス整形（共通）
     */
    private function formatYahooItems(array $data): array
    {
        $vcSid = config('services.yahoo_shopping.valuecommerce_sid');
        $vcPid = config('services.yahoo_shopping.valuecommerce_pid');

        return collect($data['hits'] ?? [])->map(function ($item) use ($vcSid, $vcPid) {
            $productUrl = $item['url'] ?? '';
            if ($vcSid && $vcPid && $productUrl) {
                $productUrl = 'https://ck.jp.ap.valuecommerce.com/servlet/referral?sid='.$vcSid
                    .'&pid='.$vcPid
                    .'&vc_url='.urlencode($productUrl);
            }
            $image = $item['image']['medium'] ?? $item['image']['small'] ?? '';

            return [
                'name' => $item['name'] ?? '',
                'price' => $item['price'] ?? 0,
                'image' => $image,
                'url' => $productUrl,
                'shop' => $item['seller']['name'] ?? '',
                'review_count' => $item['review']['count'] ?? 0,
                'review_avg' => $item['review']['rate'] ?? 0,
            ];
        })->all();
    }

    /**
     * パーツ検索ページ表示（人気カテゴリのプリロード結果付き）
     */
    public function index()
    {
        $popularCategories = [
            'マフラー' => 'マフラー',
            'タイヤ' => 'タイヤ',
            'チェーン' => 'ドライブチェーン',
        ];
        $popularItems = [];

        foreach ($popularCategories as $label => $query) {
            $cacheKey = 'parts_popular_'.md5($query.'_genre_200305');
            $items = Cache::remember($cacheKey, 3600, function () use ($query) {
                $data = $this->fetchRakuten($query, 1, 4, genreId: 200305);

                return $data ? $this->formatRakutenItems($data) : [];
            });
            $popularItems[$label] = $items;
        }

        return view('parts.index', compact('popularItems'));
    }

    /**
     * 楽天市場APIを叩いて結果を返す（JAN/品番付き）
     */
    public function search(Request $request)
    {
        $request->validate([
            'keyword' => 'nullable|string|max:200',
            'bike' => 'nullable|string|max:100',
            'category' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1|max:100',
        ]);

        if (! $request->filled('keyword') && ! $request->filled('bike')) {
            return response()->json(['error' => 'キーワードまたは車種名を入力してください', 'items' => []], 422);
        }

        // ★ 品番（またはJAN）で来たときは、楽天＋Yahoo!を横断して価格順に並べる。
        //   「バイク」の前置とジャンル絞りも付けない（品番は十分に特異で、絞ると取りこぼす）。
        //   車種名・カテゴリが一緒に入っているときは通常のキーワード検索のまま（品番単体のときだけ）。
        $keyword = (string) $request->input('keyword', '');
        if ($keyword !== '' && ! $request->filled('bike') && ! $request->filled('category')
            && PartNumber::looksLike($keyword)) {
            return $this->searchByPartNumber($keyword);
        }

        $searchQuery = $this->buildSearchQuery($request);
        $page = $request->input('page', 1);
        $data = $this->fetchRakuten($searchQuery, $page, 30, genreId: 200305);

        if ($data === null) {
            return response()->json(['error' => '楽天APIからデータを取得できませんでした。', 'items' => []], 502);
        }

        return response()->json([
            'items' => $this->formatRakutenItems($data, withCodes: true),
            'currentPage' => (int) $page,
            'totalPages' => (int) ($data['pageCount'] ?? 1),
            'totalCount' => (int) ($data['count'] ?? 0),
            'hasMore' => $page < ($data['pageCount'] ?? 1),
        ]);
    }

    /**
     * 品番（JAN）での検索結果。楽天＋Yahoo!を1本の配列で返す。
     *
     * 返すJSONの形は従来の search() と同じ（items / currentPage / totalPages / totalCount / hasMore）。
     * 受け手のJSを壊さないため。足しているのは searchType・partNumber・links などの追加キーだけ。
     *
     * 並び順は「送料無料が先 → 価格の安い順」。送料の金額はどちらのAPIにも無いので推定の総額は作らない。
     * ページ送りは無し（1回で各モール30件まで取り、全部返す）。
     */
    private function searchByPartNumber(string $code)
    {
        $result = app(PartPriceCompareService::class)->compare($code, snapshot: true);

        // 両モールとも取れなかったときだけエラー。片方だけなら取れた分を返す
        if (! $result['obtained']['rakuten'] && ! $result['obtained']['yahoo']) {
            return response()->json([
                'error' => '楽天・Yahoo!の両方からデータを取得できませんでした。少し待ってからお試しください。',
                'items' => [],
            ], 502);
        }

        return response()->json([
            'items' => $result['items'],
            'currentPage' => 1,
            'totalPages' => 1,
            'totalCount' => count($result['items']),
            'hasMore' => false,
            'searchType' => 'partnum',
            'partNumber' => $result['code'],
            // 価格を取らない相手（Amazon・モノタロウ・モトカスタム店）は検索ページへのリンクだけ
            'links' => MallSearchLink::forPartNumber($result['code']),
            'fromSnapshot' => $result['from_snapshot'],
            'snapshotDate' => $result['snapshot_date'],
        ]);
    }

    /**
     * Yahoo!ショッピングAPIを叩いて結果を返す
     */
    public function searchYahoo(Request $request)
    {
        $request->validate([
            'keyword' => 'nullable|string|max:200',
            'bike' => 'nullable|string|max:100',
            'category' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1|max:100',
        ]);

        if (! $request->filled('keyword') && ! $request->filled('bike')) {
            return response()->json(['error' => 'キーワードまたは車種名を入力してください', 'items' => []], 422);
        }

        $searchQuery = $this->buildSearchQuery($request);
        $page = $request->input('page', 1);
        $data = $this->fetchYahoo($searchQuery, $page);

        if ($data === null) {
            return response()->json(['error' => 'Yahoo!ショッピングAPIからデータを取得できませんでした。', 'items' => []], 502);
        }

        $totalCount = $data['totalResultsAvailable'] ?? 0;
        $totalPages = $totalCount > 0 ? (int) ceil($totalCount / 20) : 1;

        return response()->json([
            'items' => $this->formatYahooItems($data),
            'currentPage' => (int) $page,
            'totalPages' => min($totalPages, 100),
            'totalCount' => (int) $totalCount,
            'hasMore' => $page < min($totalPages, 100),
        ]);
    }

    /**
     * カテゴリ別ランディングページ
     */
    public function category(string $slug)
    {
        $categories = config('parts-categories', []);
        $category = collect($categories)->firstWhere('slug', $slug);

        if (! $category) {
            abort(404);
        }

        $otherCategories = collect($categories)->where('slug', '!=', $slug)->values();

        // 実勢価格統計（parts_category_price_stats）と保存済み商品（parts_category_products）を読む。
        // ★どちらも DB から十数行を引くだけ。24時間キャッシュには入れない（parts:compute-category-prices --execute
        //   の更新がページへ最大24h反映されない事故を防ぐ。既存の $items 用 Cache::remember は撤去済み）。
        // テーブル未作成でもページを落とさないよう try/catch。
        $priceStats = null;
        try {
            $priceStats = DB::table('parts_category_price_stats')->where('category_slug', $slug)->first();
        } catch (\Throwable) {
            $priceStats = null;
        }

        // 商品カード（1カテゴリ1クエリ・rank順）。ライブAPIは叩かない。
        $categoryProducts = collect();
        try {
            $categoryProducts = DB::table('parts_category_products')
                ->where('category_slug', $slug)
                ->orderBy('rank')
                ->get();
        } catch (\Throwable) {
            $categoryProducts = collect();
        }
        // 注記用の日付（全商品が同一 fetched_at＝価格統計の computed_at と同時刻）。価格分布注記と同じ Y年n月j日。
        $categoryProductsDate = $categoryProducts->isNotEmpty()
            ? Carbon::parse($categoryProducts->first()->fetched_at)->format('Y年n月j日')
            : null;

        // 分布バーの幾何（最安〜最高を全幅とした Q1/中央値/Q3 の位置％）と日付ラベルをここで用意する。
        // ※blade 側にインライン @php を足さないため、計算はコントローラに寄せる。
        $priceBand = null;
        if ($priceStats) {
            $span = max(1, (int) $priceStats->price_max - (int) $priceStats->price_min);
            $pct = fn ($v) => round(((int) $v - (int) $priceStats->price_min) / $span * 100, 1);
            $priceBand = [
                'q1_pct' => $pct($priceStats->price_q1),
                'q3_pct' => $pct($priceStats->price_q3),
                'median_pct' => $pct($priceStats->price_median),
                'date_full' => Carbon::parse($priceStats->computed_at)->format('Y年n月j日'),
                'date_ym' => Carbon::parse($priceStats->computed_at)->format('Y年n月'),
            ];
        }

        return view('parts.category', [
            'category' => $category,
            'otherCategories' => $otherCategories,
            'priceStats' => $priceStats,
            'priceBand' => $priceBand,
            'categoryProducts' => $categoryProducts,
            'categoryProductsDate' => $categoryProductsDate,
        ]);
    }

    /**
     * 価格比較ページ（JAN/品番/キーワードで楽天・Yahoo並列取得）
     */
    public function compare(Request $request)
    {
        $request->validate([
            'jan' => 'nullable|string|size:13',
            'partnum' => 'nullable|string|max:50',
            'keyword' => 'nullable|string|max:300',
        ]);

        $jan = $request->input('jan');
        $partnum = $request->input('partnum');
        $keyword = $request->input('keyword');

        // 検索クエリ決定（優先順位: JAN > 品番 > キーワード）
        if ($jan) {
            $searchQuery = $jan;
            $searchType = 'jan';
        } elseif ($partnum) {
            $searchQuery = $partnum;
            $searchType = 'partnum';
        } elseif ($keyword) {
            $searchQuery = $keyword;
            $searchType = 'keyword';
        } else {
            abort(422, '検索条件が指定されていません');
        }

        // 表示用タイトル
        $displayTitle = $keyword ?: $partnum ?: $jan;

        // 取得は PartPriceCompareService に寄せた（楽天＋Yahoo!・各30件・ゲート経由・送料無料優先の並び）。
        // 品番・JANのときは当日スナップショット（part_price_snapshots）を読み書きし、
        // 同じ品番の再訪ではモールAPIを叩かない。キーワードのときは従来どおり短いキャッシュだけ。
        $result = app(PartPriceCompareService::class)->compare(
            $searchQuery,
            snapshot: in_array($searchType, ['jan', 'partnum'], true),
        );

        // 純正だけに絞る（?genuine=1）。同じ品番で純正と互換品が並ぶため
        $genuineOnly = $request->boolean('genuine');

        // モール別は価格の安い順（画面の「楽天の最安」「Yahoo!の最安」が実際の最安になるように）
        $rakutenItems = $genuineOnly ? $this->onlyGenuine($result['rakuten']) : $result['rakuten'];
        $yahooItems = $genuineOnly ? $this->onlyGenuine($result['yahoo']) : $result['yahoo'];

        // 最安値は価格そのものの最小。送料の金額はAPIに無いので、推定の総額では並べない。
        // 「純正の最安」は絞り込みの有無に関わらず全体から計算する（純正と互換品の差が分かるように）
        $best = $this->withSource($genuineOnly ? ($result['genuine_cheapest'] ?? null) : $result['cheapest']);
        $genuineBest = $this->withSource($result['genuine_cheapest'] ?? null);
        $overallBest = $this->withSource($result['cheapest']);

        // 画面に出す説明は自分で作る（他店の商品説明は載せない）。
        // 品番・JANのときだけ。キーワード検索では「品番 マフラー」のような変な行になるため。
        $partSummary = in_array($searchType, ['jan', 'partnum'], true)
            ? PartSummary::text($result['code'], $result['items'])
            : null;

        $genuineCount = count(array_filter($result['items'], fn ($i) => $i['is_genuine'] ?? false));

        // 品番ページ（適合車種・価格の記録をまとめた内部ページ）があればリンクする。
        // ★ 中身が無い品番のページは作らないので、存在するときだけ出す。
        $partNumberUrl = null;
        if (in_array($searchType, ['jan', 'partnum'], true)
            && app(\App\Services\Parts\PartNumberPageService::class)->page($result['code']) !== null) {
            $partNumberUrl = route('parts.number', ['code' => $result['code']]);
        }

        // Amazon検索URL（JAN or 品番 or keyword）。組み立ては App\Support\MallSearchLink に集約。
        $amazonQuery = $jan ?: $partnum ?: $keyword;
        $amazonUrl = MallSearchLink::amazon($amazonQuery);

        // 価格を取らない相手（Amazon・モノタロウ・モトカスタム店）は「検索ページへのリンク」だけ置く。
        // モノタロウは利用規約で価格の転載が禁止、モトカスタム店は公式APIが無いため。
        $partLinks = MallSearchLink::forPartNumber((string) $amazonQuery);

        // カテゴリ代表画像（キャッシュ済みデータの1件目）
        $categories = config('parts-categories', []);
        $categoryImages = [];
        foreach ($categories as $cat) {
            $cachedItems = Cache::get('parts_category_'.$cat['slug']);
            $categoryImages[$cat['slug']] = $cachedItems[0]['image'] ?? null;
        }

        // 人気車種の画像。
        // ★ 名前の照合は name（正規化済みの小文字名）で行い、画面に出すのは display_label。
        //   name をそのまま出すと「cbr250rr」「ct125」のように小文字で並ぶ。
        $popularBikeNames = ['CBR250RR', 'PCX', 'レブル250', 'スーパーカブ', 'モンキー125',
            'CT125', 'YZF-R25', 'Ninja250', 'Z900RS', 'MT-07'];
        $bikeCards = BikeModel::with('representativeListing')
            ->whereNull('merged_into_id')
            ->whereIn('name', $popularBikeNames)
            ->get()
            ->map(fn ($bike) => [
                'name' => $bike->display_label,
                'search_name' => $bike->name,
                'image_url' => $bike->image_url,
            ])
            ->sortBy(fn ($b) => array_search($b['search_name'], $popularBikeNames))
            ->values()
            ->all();

        return view('parts.compare', [
            'displayTitle' => $displayTitle,
            'jan' => $jan,
            'partNumber' => $partnum,
            'searchType' => $searchType,
            'rakutenItems' => $rakutenItems,
            'yahooItems' => $yahooItems,
            'best' => $best,
            'amazonUrl' => $amazonUrl,
            'partLinks' => $partLinks,
            'partSummary' => $partSummary,
            'partNumberUrl' => $partNumberUrl,
            'genuineOnly' => $genuineOnly,
            'genuineCount' => $genuineCount,
            'genuineBest' => $genuineBest,
            'overallBest' => $overallBest,
            'fromSnapshot' => $result['from_snapshot'],
            'snapshotDate' => $result['snapshot_date'],
            'categoryImages' => $categoryImages,
            'bikeCards' => $bikeCards,
        ]);
    }

    /**
     * 「品番で探す」の入口（/parts/lookup?code=...）。
     *
     * 入力が品番・JANの形なら価格比較ページへ、そうでなければ通常のキーワード検索へ送る。
     * 判定を1か所に寄せるため、フォームの action は全部このURLにしている。
     */
    public function lookup(Request $request)
    {
        $request->validate(['code' => 'nullable|string|max:60']);

        $code = trim((string) $request->input('code'));
        if ($code === '') {
            return redirect()->route('parts.index');
        }

        if (PartNumber::isJan($code)) {
            return redirect()->route('parts.compare', ['jan' => PartNumber::normalize($code)]);
        }

        if (PartNumber::looksLike($code)) {
            return redirect()->route('parts.compare', ['partnum' => PartNumber::normalize($code)]);
        }

        // 品番の形でなければ、いつものキーワード検索（/parts?keyword=... は自動で検索が走る）
        return redirect()->route('parts.index', ['keyword' => $code]);
    }

    /** 純正だけに絞る。 */
    private function onlyGenuine(array $items): array
    {
        return array_values(array_filter($items, fn (array $i) => $i['is_genuine'] ?? false));
    }

    /** 画面が使う 'source'（モール名）を足す。 */
    private function withSource(?array $item): ?array
    {
        return $item !== null ? $item + ['source' => $item['mall']] : null;
    }
}
