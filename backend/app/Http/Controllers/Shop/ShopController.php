<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shop\StoreShopAcceptanceReportRequest;
use App\Http\Resources\Bike\ListingResource;
use App\Mail\ShopAcceptanceReportSubmitted;
use App\Models\BikeModel;
use App\Models\BlogPost;
use App\Models\Listing;
use App\Models\Shop;
use App\Models\ShopAcceptanceReport;
use App\Services\Fitment\FitmentSummaryService;
use App\Services\Shop\ShopAcceptanceService;
use App\Services\Shop\ShopService;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class ShopController extends Controller
{
    /** 店ページの適合表リンクブロックに載せる車種の上限。 */
    private const MAX_FITMENT_MODELS = 10;

    public function __construct(
        private readonly ShopService $shopService,
        private readonly ShopAcceptanceService $acceptanceService,
        private readonly FitmentSummaryService $fitmentSummary,
    ) {}

    /**
     * 店舗詳細ページ
     */
    public function show(int $id): View
    {
        // サービスからデータ（shop, listings）を一括取得
        $data = $this->shopService->getShopDetailWithListings($id);

        // ユーザー投稿の受け入れ情報（承認済み集計）
        $data['acceptanceSummary'] = $this->acceptanceService->getApprovedSummary($id);

        // 取扱車種 → 公開済み適合表への内部リンク（在庫と同一スコープ・リンクのみ）
        $data['fitmentModelLinks'] = $this->buildShopFitmentLinks($id);

        // 販売実績データ
        $data['salesStats'] = $this->getShopSalesStats($id);

        // チェーン店判定（在庫一括管理の案内用）。判定は Shop::chainSlug に委譲（pattern/patterns 両対応・表記ゆれ吸収）。
        $data['chainInfo'] = null;
        $data['isNationalStockEntry'] = false; // 全国共有型の在庫ゼロ個店＝SEO最適化対象（下記の単一条件で決定）
        $data['nationalStockSummary'] = null;
        $shop = $data['shop'];
        $chainSlug = Shop::chainSlug($shop->name);
        if ($chainSlug !== null) {
            $chain = config("bike.chains.{$chainSlug}");

            // チェーン親店（最大在庫店）の ID をチェーン単位でキャッシュ。結果は同一チェーン全店で同一のため、
            // 72,675行を走査する相関COUNTの重クエリ（約1秒）を毎リクエスト走らせない。
            // database ドライバは数値を文字列で返すため必ず (int) 化。見つからない場合は -1 センチネル
            // （null を返すと Cache::remember がミス扱いで毎回再計算＝キャッシュの意味が無くなるため）。
            $mainShopId = (int) Cache::remember("chain_main_shop_id_v1:{$chainSlug}", 1800, function () use ($chain) {
                $top = $this->chainShopsQuery($chain)
                    ->withCount(['listings' => fn ($q) => $q->where('is_sold_out', 0)])
                    ->orderByDesc('listings_count')
                    ->first();

                return $top?->id ?? -1;
            });

            // -1（親店なし）のときは Shop::find を呼ばない。ID から主キー検索で引き直し（ミリ秒）、
            // chainInfo['stock'] 用に非在庫数だけ withCount（対象1店・shop_id索引で軽い）。
            $mainShop = $mainShopId > 0
                ? Shop::withCount(['listings' => fn ($q) => $q->where('is_sold_out', 0)])->find($mainShopId)
                : null;
            if ($mainShop && $mainShop->id !== $shop->id && $mainShop->listings_count > 0) {
                $data['chainInfo'] = [
                    'name' => $chain['name'],
                    'slug' => $chainSlug,
                    'main_shop_id' => $mainShop->id,
                    'stock' => $mainShop->listings_count,
                ];
            }

            // 全国共有型（config national_stock）の在庫ゼロ個店だけを最適化対象にする。
            // canonical / title / meta / schema の全分岐は view 側でこの単一フラグだけを参照する。
            if ($this->isNationalStockZeroShop((int) $data['stockCount'], $chainSlug, $data['chainInfo'])) {
                $data['isNationalStockEntry'] = true;
                $data['nationalStockSummary'] = $this->getChainNationalSummary($chainSlug, $chain);
            }
        }

        return view('shops.show', $data);
    }

    /**
     * この個店ページを「全国在庫への入口」として最適化する唯一の条件（出し分けの単一の正本）。
     * ①自店在庫が0 ②チェーン店 ③そのチェーンに在庫を持つ親店舗が別に存在（chainInfo!=null＝全国在庫>0）
     * ④config で national_stock=true の全国共有型（＝レッドバロン/ナップスのみ。店舗別型/混在型は除外）。
     *
     * この4条件を満たさない店（店舗別型の在庫あり店・非チェーン店・全国在庫0のチェーン）は
     * canonical/title/meta/schema を一切変更しない。
     */
    private function isNationalStockZeroShop(int $ownStock, ?string $chainSlug, ?array $chainInfo): bool
    {
        return $ownStock === 0
            && $chainSlug !== null
            && $chainInfo !== null
            && ! empty(config("bike.chains.{$chainSlug}.national_stock"));
    }

    /**
     * 全国共有型チェーンの「軽い在庫サマリー」（主要車種Top3）。全個店で内容同一のためチェーン単位で
     * キャッシュ（307個店 → チェーン数分の実クエリに圧縮）。台数自体は chainInfo['stock']（追加クエリ0）。
     *
     * @param  array<string, mixed>  $chain
     * @return array{topModels: array<int, array{name: string, count: int}>}
     */
    private function getChainNationalSummary(string $chainSlug, array $chain): array
    {
        return Cache::remember("chain_national_summary_{$chainSlug}", 1800, function () use ($chain) {
            $shopIds = $this->chainShopsQuery($chain)->pluck('id');

            $topModels = Listing::whereIn('shop_id', $shopIds)
                ->where('is_sold_out', false)
                ->whereNotNull('bike_model_id')
                ->join('bike_models', 'listings.bike_model_id', '=', 'bike_models.id')
                ->select('bike_models.name', DB::raw('COUNT(*) as cnt'))
                ->groupBy('bike_models.name')
                ->orderByDesc('cnt')
                ->limit(3)
                ->get()
                ->map(fn ($r) => ['name' => (string) $r->name, 'count' => (int) $r->cnt])
                ->all();

            return ['topModels' => $topModels];
        });
    }

    /**
     * チェーン設定（pattern または patterns）から、別名を OR like でまとめた店舗クエリを返す。
     * 判定条件は Shop::scopeOfChain に一本化（ブログ用ショートコードと共有・ロジック二重化を回避）。
     *
     * @param  array<string, mixed>  $chain
     */
    private function chainShopsQuery(array $chain): \Illuminate\Database\Eloquent\Builder
    {
        return Shop::ofChain($chain);
    }

    /**
     * その店の在庫（表示中と同一スコープ = active／is_sold_out=false）にある車種のうち、
     * 公開済み適合表を持つものだけをリンク用に組み立てる。カニバリ回避のためリンクのみ
     * （品番・規格・費用は出さない）。在庫台数の多い順→車種名順・最大 MAX_FITMENT_MODELS 件。
     *
     * @return array<int,array{name:string,manufacturer:string,slug:string,tasks:array<int,string>,stock:int}>
     */
    private function buildShopFitmentLinks(int $shopId): array
    {
        // 1. 在庫（ページ表示と同一スコープ）から車種ごとの台数
        $stockByModel = Listing::where('shop_id', $shopId)
            ->active()
            ->whereNotNull('bike_model_id')
            ->select('bike_model_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('bike_model_id')
            ->pluck('cnt', 'bike_model_id'); // [model_id => count]

        if ($stockByModel->isEmpty()) {
            return [];
        }

        // 2. 公開済み適合マップと交差（公開判定は適合表ページ本体と完全一致）
        $taskMap = $this->fitmentSummary->publishedTaskMap();
        $modelIds = array_values(array_intersect(array_keys($taskMap), $stockByModel->keys()->all()));
        if (empty($modelIds)) {
            return [];
        }

        // 3. 表示用の車種名・メーカー名・slug を1クエリ（N+1回避）
        $models = BikeModel::with('manufacturer:id,name')
            ->whereIn('id', $modelIds)
            ->get(['id', 'manufacturer_id', 'name', 'slug']);

        $order = ['battery', 'plug', 'oil']; // タスク表示順（正順）

        $rows = [];
        foreach ($models as $model) {
            $tasks = array_values(array_intersect($order, $taskMap[$model->id] ?? []));
            if (empty($tasks)) {
                continue;
            }
            $rows[] = [
                'name' => $model->name,
                'manufacturer' => $model->manufacturer->name ?? '',
                'slug' => $model->slug,
                'tasks' => $tasks,
                'stock' => (int) ($stockByModel[$model->id] ?? 0),
            ];
        }

        // 4. 在庫台数の多い順 → 車種名順、最大 MAX_FITMENT_MODELS 件
        usort($rows, fn ($a, $b) => ($b['stock'] <=> $a['stock']) ?: strcmp($a['name'], $b['name']));

        return array_slice($rows, 0, self::MAX_FITMENT_MODELS);
    }

    private function getShopSalesStats(int $shopId): ?array
    {
        return Cache::remember("shop_sales_stats_{$shopId}", 3600, function () use ($shopId) {
            $threeMonthsAgo = Carbon::now()->subMonths(3);

            $totalSold = Listing::where('shop_id', $shopId)
                ->where('is_sold_out', true)
                ->where('updated_at', '>=', $threeMonthsAgo)
                ->count();

            if ($totalSold === 0) {
                return null;
            }

            // 販売推移（過去6ヶ月）
            $monthlySales = [];
            for ($i = 5; $i >= 0; $i--) {
                $ms = Carbon::now()->subMonths($i)->startOfMonth();
                $me = Carbon::now()->subMonths($i)->endOfMonth();
                $monthlySales[] = [
                    'label' => $ms->format('n月'),
                    'count' => Listing::where('shop_id', $shopId)
                        ->where('is_sold_out', true)
                        ->whereBetween('updated_at', [$ms, $me])
                        ->count(),
                ];
            }

            // 人気車種TOP5
            $topModels = Listing::where('shop_id', $shopId)
                ->where('is_sold_out', true)
                ->where('updated_at', '>=', $threeMonthsAgo)
                ->whereNotNull('bike_model_id')
                ->select('bike_model_id', DB::raw('COUNT(*) as sold_count'))
                ->groupBy('bike_model_id')
                ->orderByDesc('sold_count')
                ->limit(5)
                ->get();

            $models = BikeModel::with('manufacturer')
                ->whereIn('id', $topModels->pluck('bike_model_id'))
                ->get()->keyBy('id');

            $topModelsList = $topModels->map(function ($item) use ($models) {
                $m = $models->get($item->bike_model_id);

                return [
                    'bike_model_id' => $item->bike_model_id,
                    'name' => $m?->display_label ?? '不明',
                    'manufacturer' => $m->manufacturer->name ?? '',
                    'seo_url' => $m?->seo_url,
                    'sold_count' => $item->sold_count,
                ];
            });

            // 平均在庫日数
            $avgDays = Listing::where('shop_id', $shopId)
                ->where('is_sold_out', true)
                ->where('updated_at', '>=', $threeMonthsAgo)
                ->selectRaw('AVG(DATEDIFF(updated_at, created_at)) as avg_days')
                ->value('avg_days');

            return [
                'totalSold' => $totalSold,
                'monthlySales' => $monthlySales,
                'topModels' => $topModelsList,
                'avgDays' => (int) round((float) ($avgDays ?? 0)),
            ];
        });
    }

    /**
     * 訪問済みカウントをインクリメント
     */
    public function visited(Shop $shop): JsonResponse
    {
        $shop->increment('visited_count');

        return response()->json(['count' => $shop->visited_count]);
    }

    /**
     * 店舗の受け入れ情報をユーザー投稿として受け付ける（承認待ち）。
     * 匿名可。IPはハッシュ化して保存し、生IPは残さない。
     */
    public function submitAcceptanceReport(Shop $shop, StoreShopAcceptanceReportRequest $request): RedirectResponse
    {
        // === 表示名の解決（Reviewパターン踏襲・公開ハンドルのみ使用・User->name は絶対に使わない）===
        $user = $request->user();
        $userId = $user?->id;

        if ($user) {
            $handle = $user->review_display_name;
            if (empty($handle)) {
                // ログイン初回: 公開ハンドルを検証して保存（以降固定・タグ除去）
                $handle = trim(strip_tags((string) $request->input('submitter_name')));
                if ($handle === '' || mb_strlen($handle) > 30) {
                    return back()
                        ->withErrors(['submitter_name' => '公開表示名を1〜30文字で入力してください。'])
                        ->withInput();
                }
                $user->review_display_name = $handle;
                $user->save();
            }
            // 表示名は公開ハンドルのスナップショット（本名 name は入れない）
            $submitterName = $handle;
        } else {
            $submitterName = trim(strip_tags((string) $request->input('submitter_name'))) ?: '名無しライダー';
        }

        // コメント（主観・一言）は即反映（comment_approved=true）。事実系フラグは従来どおり
        // is_approved=false（承認待ち）。ただし新規ユーザー店は誤情報防止でコメントも承認へ。
        $comment = trim((string) $request->input('comment')) ?: null;
        $commentApproved = $comment !== null && ! $shop->isNewUserShop();

        $report = ShopAcceptanceReport::create([
            'shop_id' => $shop->id,
            'accepts_other_store' => $request->boolean('accepts_other_store'),
            'accepts_bring_in' => $request->boolean('accepts_bring_in'),
            'pickup_service' => $request->boolean('pickup_service'),
            'walk_in_ok' => $request->boolean('walk_in_ok'),
            'comment' => $comment,
            'submitter_name' => $submitterName,
            'is_approved' => false,
            'comment_approved' => $commentApproved,
            'user_id' => $userId,
            // 生IPは保存しない。app.key でソルトしたsha256のみ（重複/スパム検知用）。
            'submitter_ip_hash' => hash('sha256', $request->ip().'|'.config('app.key')),
        ]);

        // 管理者へ承認待ち通知（キュー）。失敗しても投稿自体は成功扱い。
        try {
            Mail::to(config('app.contact_admin_email'))->send(new ShopAcceptanceReportSubmitted($report));
        } catch (\Throwable $e) {
            report($e);
        }

        // 即反映コメントは掲載済み、そうでなければ承認待ちの文言を出し分ける。
        return redirect()->route('shops.show', $shop)
            ->with('acceptance_success', $commentApproved ? 'instant' : '1');
    }

    /**
     * ショップマップページ
     */
    public function map(): View
    {
        return view('shops.map');
    }

    /**
     * 全店横断「みんなの口コミ（新着）」フィード。
     * 即反映されたコメントが集まる一覧。店名リンクで個別店へ回遊させる。
     */
    public function reviewsFeed(): View
    {
        return view('shops.reviews_index', [
            'comments' => $this->acceptanceService->getRecentCommentsFeed(20)->withQueryString(),
        ]);
    }

    /**
     * チェーン別ショップまとめページ
     */
    public function chainShow(string $chainSlug): View
    {
        $chains = config('bike.chains');
        if (! isset($chains[$chainSlug])) {
            abort(404);
        }

        $chain = $chains[$chainSlug];
        // pattern/patterns 両対応の OR like（別名・支店名・英字表記を吸収）。
        $shops = $this->chainShopsQuery($chain)
            ->withCount(['listings' => fn ($q) => $q->where('is_sold_out', 0)])
            ->orderByDesc('listings_count')
            ->get();

        $totalStock = $shops->sum('listings_count');

        $mainShop = $shops->sortByDesc('listings_count')->first();
        $mainShopStock = $mainShop?->listings_count ?? 0;

        // チェーン全店舗横断の実在庫サンプル（最新24台）。カードは他ページと同じ ListingResource 形式
        // （生モデル渡しで maker/画像/整形価格が空になる不具合を避ける）。ItemList(Product/Offer) の素にもする。
        $shopIds = $shops->pluck('id');
        $latestModels = Listing::whereIn('shop_id', $shopIds)
            ->where('is_sold_out', false)
            ->with(['shop', 'site', 'bikeModel.manufacturer', 'bikeModel.categoryData', 'bikeModel.nationalPriceStat', 'tags'])
            ->orderByDesc('created_at')
            ->limit(24)
            ->get();
        $latestListings = collect(ListingResource::collection($latestModels)->resolve());
        $itemList = $latestModels->map(fn (Listing $l) => [
            'name' => $l->title ?: ($l->bikeModel?->display_label ?? '中古バイク'),
            'url' => route('bikes.show', $l->id),
            'image' => (is_array($l->image_urls) && ! empty($l->image_urls)) ? $l->image_urls[0] : null,
            'price' => $l->total_price ? (int) $l->total_price : null,
        ])->values()->all();

        // 解説記事（公開済みのみ）。config の guide_slug が設定されたチェーンだけ表示される。
        $guideArticle = ! empty($chain['guide_slug'])
            ? BlogPost::published()->where('slug', $chain['guide_slug'])->first(['id', 'slug', 'title'])
            : null;

        $crossLinks = [
            ['label' => '中古バイク検索', 'url' => route('bikes.search'), 'icon' => 'search', 'description' => '全国の在庫を検索'],
            ['label' => '車種カタログ', 'url' => route('bikes.models'), 'icon' => 'book-open', 'description' => '車種の相場を確認'],
            ['label' => 'ショップマップ', 'url' => route('shops.map'), 'icon' => 'store', 'description' => 'バイクショップを探す'],
        ];

        return view('shops.chain', compact('chain', 'chainSlug', 'shops', 'totalStock', 'mainShop', 'mainShopStock', 'crossLinks', 'guideArticle', 'latestListings', 'itemList'));
    }

    /**
     * 地図用データ取得API
     */
    public function area(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ne_lat' => 'required|numeric',
            'ne_lng' => 'required|numeric',
            'sw_lat' => 'required|numeric',
            'sw_lng' => 'required|numeric',
        ]);

        $shops = $this->shopService->getShopsInArea($validated);

        return response()->json($shops);
    }
}
