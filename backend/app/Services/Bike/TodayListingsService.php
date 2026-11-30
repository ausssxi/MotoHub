<?php

declare(strict_types=1);

namespace App\Services\Bike;

use App\Models\BikeModel;
use App\Models\Listing;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * トップページ「今日の中古バイク」の4タブ（値下げ／新着／お買い得／売れ筋）の車両を返す。
 *
 * なぜサービスに切り出したか：
 *   同じ算出ロジックが PriceDropsController / NewArrivalsController / BargainsController の
 *   private メソッドにあり、トップから呼べなかった。各一覧ページ側は今回触っていないため、
 *   しきい値などの「基準」はここでも同じ config を読み、二重管理にならないようにしている。
 *     - 値下げのしきい値 … config/price_alerts.php（通知・一覧と同基準）
 *     - お買い得の基準   … 同一車種3台以上の平均価格に対して DISCOUNT_THRESHOLD 未満
 *                          （BargainsController::DISCOUNT_THRESHOLD と同じ 0.8）
 *
 * ★ キャッシュキーには世代（v1）を入れている。cache:clear が打てないため、
 *   算出ロジックを変えたときは v2 に上げること（CLAUDE.md）。
 */
final class TodayListingsService
{
    /** お買い得の判定しきい値。BargainsController と同じ値を使う */
    private const DISCOUNT_THRESHOLD = 0.8;

    /** 相場の信頼性のため、同一車種がこの台数以上あるものだけを平均の母数にする */
    private const MIN_SAMPLES_FOR_AVERAGE = 3;

    /** 値下げ・お買い得の候補を漁る上限。全件走査を避けるための天井 */
    private const SCAN_LIMIT = 500;

    private const TTL = 1800;

    /**
     * タブのキー（price_drops / new_arrivals / bargains / popular）から車両を返す。
     *
     * @return Collection<int, Listing>
     */
    public function forTab(string $tab, int $limit = 4): Collection
    {
        return match ($tab) {
            'price_drops' => $this->priceDrops($limit),
            'new_arrivals' => $this->newArrivals($limit),
            'bargains' => $this->bargains($limit),
            'popular' => $this->popular($limit),
            default => new Collection(),
        };
    }

    /**
     * 本日の値下げ車両（値下げ額の大きい順）。
     *
     * @return Collection<int, Listing>
     */
    public function priceDrops(int $limit = 4): Collection
    {
        return $this->remember("price_drops:{$limit}", function () use ($limit) {
            $minAmount = (int) config('price_alerts.min_drop_amount', 5000);
            $maxRatio = (float) config('price_alerts.max_drop_ratio', 0.5);

            // 本日値下げのあった listing_id を、値下げ額の大きい順に拾う
            $ids = DB::table('price_histories')
                ->where('created_at', '>=', today())
                ->where('created_at', '<', today()->addDay())
                ->whereColumn('old_price', '>', 'new_price')
                ->whereRaw('(old_price - new_price) >= ?', [$minAmount])
                ->whereRaw('(old_price - new_price) <= old_price * ?', [$maxRatio])
                ->orderByRaw('(old_price - new_price) DESC')
                ->limit(self::SCAN_LIMIT)
                ->pluck('listing_id')
                ->unique()
                ->values();

            if ($ids->isEmpty()) {
                return new Collection();
            }

            // 売り切れを除いたうえで、値下げ額順（= $ids の順）に並べ直す
            return $this->baseQuery()
                ->whereIn('listings.id', $ids)
                ->get()
                ->sortBy(fn (Listing $listing) => $ids->search($listing->id))
                ->take($limit)
                ->values();
        });
    }

    /**
     * 本日の新着車両（登録の新しい順）。
     *
     * @return Collection<int, Listing>
     */
    public function newArrivals(int $limit = 4): Collection
    {
        return $this->remember("new_arrivals:{$limit}", fn () => $this->baseQuery()
            ->where('listings.created_at', '>=', today())
            ->where('listings.created_at', '<', today()->addDay())
            ->orderByDesc('listings.created_at')
            ->limit($limit)
            ->get()
        );
    }

    /**
     * お買い得車両（同一車種の平均価格より十分に安いもの。割引率の高い順）。
     *
     * @return Collection<int, Listing>
     */
    public function bargains(int $limit = 4): Collection
    {
        return $this->remember("bargains:{$limit}", function () use ($limit) {
            // 「他車種」は相場比較の信頼性が低いので母数から除く（BargainsController と同じ扱い）
            $excludedModelIds = BikeModel::where('name', '他車種')->pluck('id');

            $modelAverages = Listing::active()
                ->whereNotNull('bike_model_id')
                ->whereNotNull('total_price')
                ->where('total_price', '>', 0)
                ->whereNotIn('bike_model_id', $excludedModelIds)
                ->select('bike_model_id', DB::raw('AVG(total_price) as avg_price'), DB::raw('COUNT(*) as cnt'))
                ->groupBy('bike_model_id')
                ->having('cnt', '>=', self::MIN_SAMPLES_FOR_AVERAGE)
                ->pluck('avg_price', 'bike_model_id');

            if ($modelAverages->isEmpty()) {
                return new Collection();
            }

            return $this->baseQuery()
                ->whereNotNull('listings.bike_model_id')
                ->whereNotNull('listings.total_price')
                ->where('listings.total_price', '>', 0)
                ->whereIn('listings.bike_model_id', $modelAverages->keys())
                ->orderByDesc('listings.created_at')
                ->limit(self::SCAN_LIMIT)
                ->get()
                ->map(function (Listing $listing) use ($modelAverages) {
                    $avg = (float) $modelAverages[$listing->bike_model_id];
                    // 表示用の割引率をその場で持たせる（DBには持たない）
                    $listing->setAttribute(
                        'top_percent_off',
                        $avg > 0 ? (int) round((($avg - (float) $listing->total_price) / $avg) * 100) : 0
                    );

                    return $listing;
                })
                ->filter(fn (Listing $listing) => $listing->top_percent_off > 0
                    && (float) $listing->total_price < ((float) $modelAverages[$listing->bike_model_id] * self::DISCOUNT_THRESHOLD)
                )
                ->sortByDesc('top_percent_off')
                ->take($limit)
                ->values();
        });
    }

    /**
     * 売れ筋車種（今月の販売実績上位）の在庫車両。
     *
     * ランキング自体は車種単位なので、その車種のいま買える在庫を見せる。
     *
     * @return Collection<int, Listing>
     */
    public function popular(int $limit = 4): Collection
    {
        return $this->remember("popular:{$limit}", function () use ($limit) {
            // cappedSold / excludeBulkSold は水増し対策。BikeController の売れ筋TOP5と同じ基準
            $modelIds = Listing::cappedSold(now()->startOfMonth(), now())
                ->excludeBulkSold()
                ->whereNotNull('bike_model_id')
                ->select('bike_model_id', DB::raw('COUNT(*) as sold_count'))
                ->groupBy('bike_model_id')
                ->orderByDesc('sold_count')
                ->limit(10)
                ->pluck('bike_model_id');

            if ($modelIds->isEmpty()) {
                return new Collection();
            }

            // 1車種に偏らないよう、車種ごとに1台ずつ拾う
            return $this->baseQuery()
                ->whereIn('listings.bike_model_id', $modelIds)
                ->orderByDesc('listings.created_at')
                ->limit(self::SCAN_LIMIT)
                ->get()
                ->unique('bike_model_id')
                ->take($limit)
                ->values();
        });
    }

    /**
     * 表示に必要なリレーションを積んだ共通クエリ。
     *
     * ★ select() で列を絞らないこと。images アクセサが site_id / local_image_paths / image_urls を
     *   参照しており（Listing::images）、絞ると掲載停止サイトの画像抑制が効かなくなる。
     */
    private function baseQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return Listing::active()->with(['bikeModel.manufacturer', 'shop']);
    }

    /**
     * @param  \Closure():Collection<int, Listing>  $callback
     * @return Collection<int, Listing>
     */
    private function remember(string $key, \Closure $callback): Collection
    {
        return Cache::remember("top:today_listings:v1:{$key}", self::TTL, $callback);
    }
}
