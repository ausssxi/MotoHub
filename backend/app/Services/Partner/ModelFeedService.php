<?php

declare(strict_types=1);

namespace App\Services\Partner;

use App\Models\BikeModel;
use App\Models\Listing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * MOTO MATCH 向けのデータ作り（車種一覧・週次の集計）。
 *
 * ★ 出すのは集計だけ。個々の出品（価格・URL・店名）は1件も出さない。
 * ★ 統合済みの車種（merged_into_id あり）は出さない。URLが301で動く＝相手側で重複するため。
 * ★ 価格の条件（下限・上限）と「掲載中」の定義は、サイトの相場表示と同じものを使う：
 *     掲載中 = listings.is_sold_out = false（Listing::active スコープ）
 *     価格   = total_price（諸費用込み）。config/partner_feed.php の範囲内のみ
 *   別の数字が出ると「サイトと違う」と問い合わせになるため、ここを揃える。
 */
final class ModelFeedService
{
    /**
     * 車種一覧（1ページ分）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function models(int $page, int $perPage): array
    {
        $query = BikeModel::query()
            ->with('manufacturer')
            ->whereNull('merged_into_id')
            // URLが作れない車種（slugもメーカーslugも無い）は出さない
            ->whereHas('manufacturer', fn ($q) => $q->whereNotNull('slug'))
            ->orderBy('id');

        $total = $query->count();

        $items = $query->forPage($page, $perPage)->get()
            ->map(fn (BikeModel $m): array => [
                'bike_model_id' => $m->id,
                'manufacturer' => $m->manufacturer->name ?? null,
                'name' => $m->display_label,
                'url' => url($m->seo_url),
                'updated_at' => $m->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * 統合された車種の一覧（1ページ分）。
     *
     * 一覧（models）からは統合済みが消えるので、相手が持っている旧IDを付け替えられるように
     * 「旧ID → 統合先ID」をここで出す。
     *
     * ★ 統合先がさらに統合されている場合（A→B のあとで B→C）は、最終的な統合先（C）を返す。
     *   相手が2回引き直さなくて済むようにするため。chain は merged_into_id を辿って解決する。
     * ★ merged_at は統合した日時。列を足す前に統合されたぶんは、当時の updated_at で埋めた目安値
     *   （移行 2026_12_09_000200）。
     *
     * @param  ?Carbon  $since  指定するとこの日時以降に統合されたものだけ
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function mergedModels(int $page, int $perPage, ?Carbon $since = null): array
    {
        $query = BikeModel::query()
            ->whereNotNull('merged_into_id')
            ->when($since !== null, fn ($q) => $q->where('merged_at', '>=', $since))
            ->orderBy('merged_at')
            ->orderBy('id');

        $total = $query->count();
        $rows = $query->forPage($page, $perPage)->get(['id', 'name', 'display_name', 'merged_into_id', 'merged_at']);

        // 連鎖（A→B→C）を辿るための対応表。統合済みは全体でも少数なので一括で持つ
        $chain = BikeModel::query()->whereNotNull('merged_into_id')->pluck('merged_into_id', 'id')->all();

        $targetIds = [];
        $resolved = [];
        foreach ($rows as $row) {
            $final = $this->resolveMergeTarget((int) $row->merged_into_id, $chain);
            $resolved[$row->id] = $final;
            $targetIds[$final] = true;
        }

        $targets = BikeModel::query()
            ->with('manufacturer')
            ->whereIn('id', array_keys($targetIds))
            ->get()
            ->keyBy('id');

        $items = $rows->map(function (BikeModel $row) use ($resolved, $targets): array {
            $finalId = $resolved[$row->id];
            /** @var ?BikeModel $target */
            $target = $targets->get($finalId);

            return [
                'bike_model_id' => $row->id,
                'name' => $row->display_label,
                'merged_into_id' => $finalId,
                'merged_into_name' => $target?->display_label,
                'merged_into_url' => $target !== null ? url($target->seo_url) : null,
                'merged_at' => $row->merged_at?->toIso8601String(),
            ];
        })->values()->all();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * 最終的な統合先を返す。循環や異常に長い連鎖は打ち切って、そこまでのIDを返す（無限ループ防止）。
     *
     * @param  array<int, int>  $chain  旧ID => 統合先ID
     */
    private function resolveMergeTarget(int $id, array $chain): int
    {
        $seen = [$id => true];

        for ($i = 0; $i < 10; $i++) {
            $next = $chain[$id] ?? null;
            if ($next === null || isset($seen[$next])) {
                break;
            }
            $id = (int) $next;
            $seen[$id] = true;
        }

        return $id;
    }

    /**
     * 週次の集計（1ページ分）。
     *
     * ★ 集計日（aggregated_on）は「その週の月曜」。週の途中で何度呼んでも同じ値を返す
     *   （キャッシュのキーに週の月曜を入れている）。
     * ★ 年式別は listings.model_year から作る。model_year が空の出品もあるので、
     *   内訳の合計が全体と一致しない。差は year_unknown_count で明示する。
     *
     * @param  array<int, int>  $modelIds  指定があればその車種だけ（サンプル作成・相手の指定取得用）
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int, aggregated_on: string}
     */
    public function weeklyStats(int $page, int $perPage, array $modelIds = [], bool $withYears = true): array
    {
        $weekStart = $this->weekStart();

        $query = BikeModel::query()
            ->whereNull('merged_into_id')
            ->when($modelIds !== [], fn ($q) => $q->whereIn('id', $modelIds))
            // 掲載が1台も無い車種は出さない（空の集計を送らない）
            ->whereHas('listings', fn ($q) => $q->active())
            ->orderBy('id');

        $total = $query->count();
        $ids = $query->forPage($page, $perPage)->pluck('id')->all();

        $items = [];
        foreach ($ids as $id) {
            $items[] = Cache::remember(
                $this->cacheKey($id, $weekStart, $withYears),
                (int) config('partner_feed.cache_ttl', 86400),
                fn (): array => $this->statsFor($id, $weekStart, $withYears)
            );
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'aggregated_on' => $weekStart->toDateString(),
        ];
    }

    /** その週の月曜（集計日）。 */
    public function weekStart(): Carbon
    {
        return Carbon::now()->startOfWeek(Carbon::MONDAY)->startOfDay();
    }

    private function cacheKey(int $modelId, Carbon $weekStart, bool $withYears): string
    {
        // ★ 世代（v1）を必ず入れる。計算を変えたら v2 に上げる（cache:clear は使えない）
        return 'partner_feed:weekly:v1:'.$weekStart->toDateString().':'.($withYears ? 'y' : 'n').':'.$modelId;
    }

    /**
     * 1車種の集計。
     *
     * @return array<string, mixed>
     */
    private function statsFor(int $modelId, Carbon $weekStart, bool $withYears): array
    {
        $rows = Listing::query()
            ->where('bike_model_id', $modelId)
            ->active()
            ->get(['total_price', 'model_year']);

        $priced = $rows
            ->filter(fn (Listing $l): bool => $this->usablePrice($l->total_price))
            ->values();

        $out = [
            'bike_model_id' => $modelId,
            'aggregated_on' => $weekStart->toDateString(),
            // 掲載台数は価格の有無に関わらず「掲載中の全台数」
            'listing_count' => $rows->count(),
            // 価格は条件に合う台数だけで出す（何台で計算したかも返す）
            'price_sample_count' => $priced->count(),
        ] + $this->priceBlock($priced->pluck('total_price')->all());

        if ($withYears) {
            $out['years'] = $this->yearBlocks($priced);
            // 年式が分からない出品の数（内訳の合計と全体の差）
            $out['year_unknown_count'] = $priced->whereNull('model_year')->count();
        }

        return $out;
    }

    /**
     * 価格の最安・中央値・最高（円）。対象が無ければ null。
     *
     * @param  array<int, mixed>  $prices
     * @return array{price_min: ?int, price_median: ?int, price_max: ?int}
     */
    private function priceBlock(array $prices): array
    {
        $values = array_values(array_map('intval', array_filter($prices, fn ($p) => $p !== null)));
        sort($values);

        $count = count($values);
        if ($count === 0) {
            return ['price_min' => null, 'price_median' => null, 'price_max' => null];
        }

        $mid = intdiv($count, 2);
        $median = $count % 2 === 1
            ? $values[$mid]
            : (int) round(($values[$mid - 1] + $values[$mid]) / 2);

        return [
            'price_min' => $values[0],
            'price_median' => $median,
            'price_max' => $values[$count - 1],
        ];
    }

    /**
     * 年式別の内訳（新しい年式が先）。
     *
     * @param  \Illuminate\Support\Collection<int, Listing>  $priced
     * @return array<int, array<string, mixed>>
     */
    private function yearBlocks(\Illuminate\Support\Collection $priced): array
    {
        $minCount = max(0, (int) config('partner_feed.year_min_count', 2));

        return $priced
            ->whereNotNull('model_year')
            ->groupBy(fn (Listing $l): int => (int) $l->model_year)
            ->filter(fn ($group) => $group->count() >= $minCount)
            ->map(fn ($group, $year): array => [
                'model_year' => (int) $year,
                'listing_count' => $group->count(),
            ] + $this->priceBlock($group->pluck('total_price')->all()))
            ->sortByDesc('model_year')
            ->values()
            ->all();
    }

    /** 集計に入れてよい価格か（サイトの相場表示と同じ条件）。 */
    private function usablePrice(mixed $price): bool
    {
        if (! is_numeric($price)) {
            return false;
        }

        $value = (int) $price;

        return $value > (int) config('partner_feed.price_min', 10000)
            && $value < (int) config('partner_feed.price_max', 50000000);
    }
}
