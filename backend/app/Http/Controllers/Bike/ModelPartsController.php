<?php

declare(strict_types=1);

namespace App\Http\Controllers\Bike;

use App\Http\Controllers\Controller;
use App\Models\BikeModel;
use App\Models\ModelPart;
use App\Services\Bike\PartZoneService;
use App\Services\Parts\AftermarketFitmentService;
use App\Services\Parts\EbayPartDisplayService;
use App\Services\Parts\PartNumberPageService;
use Illuminate\Contracts\View\View;

/**
 * 車種のパーツページ（/bikes/{メーカー}/{車種}/parts）。
 *
 * 上：側面図（部位をタップ → その部位の部品一覧）
 * 下：確認済みパーツ（model_parts の verified 行）
 *
 * ★ ページは常に出す（側面図と検索リンクだけでも成立する）。
 *   ただし「適合」（verified の model_fitments / model_parts）が1件も無い車種は noindex にする。
 *   薄いページを大量にインデックスさせないため。
 * ★ 価格・在庫はDBに持たない。購入導線は検索リンク（App\Support\MallSearchLink）。
 */
final class ModelPartsController extends Controller
{
    public function __construct(
        private readonly PartZoneService $partZones,
        private readonly EbayPartDisplayService $ebayParts,
        private readonly AftermarketFitmentService $aftermarketFitments,
        private readonly PartNumberPageService $partNumberPage,
    ) {}

    public function show(string $mfrSlug, string $modelSlug): View
    {
        $model = BikeModel::with('manufacturer')
            ->where('slug', $modelSlug)
            ->whereHas('manufacturer', fn ($q) => $q->where('slug', $mfrSlug))
            ->firstOrFail();

        $parts = ModelPart::verified()
            ->where('bike_model_id', $model->id)
            ->with('blogPost')
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        $systems = config('parts_systems', []);

        // 系統ごとにまとめ、config の order で並べる（config に無い system は取り込み時に弾いている）
        $groups = $parts
            ->groupBy('system')
            ->sortBy(fn ($rows, $system) => $systems[$system]['order'] ?? 999)
            ->map(fn ($rows, $system) => [
                'key' => $system,
                'label' => $systems[$system]['label'] ?? $system,
                'parts' => $rows,
            ])
            ->values();

        $map = $this->partZones->forModel($model);

        // ★ 部品の行に出す純正品番は、下のまとめ枠からは外す（同じ品番を二重に出さない）。
        //   対応表（config/ebay_part_zones.php）にあっても、その部品がこのページに無ければ
        //   下の枠に残る。
        $partKeys = collect($map['zones'])
            ->flatMap(fn (array $zone) => collect($zone['items'])->pluck('key'))
            ->filter()->unique()->values()->all();

        // ★ 行を閉じたままでも品番があることが分かるように、件数をページ描画時に数える
        //   （開いたときだけ呼ぶモールAPIとは別。こちらはDBを読むだけ）。
        $zones = $this->withPartNumberCounts(
            $map['zones'],
            $this->ebayParts->countsByPartKey($model, $partKeys),
            $this->aftermarketFitments->countsByPartKey($model, $partKeys),
        );

        // ★ 行に出す品番のうち、品番ページ（/parts/number/{品番}）を開けるものだけリンクにする。
        //   開けない品番は文字のまま（404へのリンクを作らない）。
        //   判定はクエリ3本＋キャッシュなので、品番の数が増えても重くならない
        $zones = $this->withPartNumberLinks($zones);

        return view('bikes.model_parts', [
            'model' => $model,
            // ページ下の「確認済みパーツ」表の品番。開けるものだけリンクにする
            'verifiedPartUrls' => $this->partNumberPage->pageUrls(
                $parts->pluck('part_number')->filter()->unique()->values()->all()
            ),
            'groups' => $groups,
            'partsCount' => $parts->count(),
            'lastVerifiedAt' => $parts->max('verified_at'),
            'zones' => $zones,
            'bodyType' => $map['body_type'],
            'hotspots' => $this->partZones->hotspots($map['body_type']),
            'modelCode' => $map['model_code'],
            // eBayで出品中の品番（自動収集）。適合データとは別枠で出す。
            // 部品の行に出すものは、この枠からは外す
            'ebayParts' => $this->ebayParts->forModel(
                $model,
                $this->ebayParts->partIdsInZones($model, $partKeys),
            ),
            // 社外品の適合（ショップ記載・自動収集）。MotoHub確認済みの適合とは別枠・別ラベル
            'aftermarketFitments' => $this->aftermarketFitments->forModel($model),
            // 「適合」が1件も無いページは noindex（側面図と検索リンクだけの薄いページを量産しない）
            'hasVerified' => ($map['verified_count'] + $parts->count()) > 0,
        ]);
    }

    /**
     * 部品の行に、品番ページ（/parts/number/{品番}）へのリンクを足す。
     *
     * 足すもの:
     *   value_url     … 確認済みの型番（value）のリンク。
     *                   ★ value は品番でないことがある（オイルの粘度・タイヤサイズ）。
     *                     品番として扱えるものだけ PartZoneService が value_code に入れている
     *   ebay_top_url  … 代表の純正品番（ebay_top_mpn）のリンク
     *
     * ★ 開けないページへのリンクは作らない（pageUrls が返した品番だけ）。
     * ★ URLはここで組み、画面側は if だけにする（Blade に式を書かない）。
     *
     * @param  array<int, array<string, mixed>>  $zones
     * @return array<int, array<string, mixed>>
     */
    private function withPartNumberLinks(array $zones): array
    {
        $codes = [];

        foreach ($zones as $zone) {
            foreach ($zone['items'] as $item) {
                $codes[] = $item['value_code'] ?? null;
                $codes[] = $item['ebay_top_mpn'] ?? null;
            }
        }

        $urls = $this->partNumberPage->pageUrls(array_values(array_unique(array_filter($codes))));

        foreach ($zones as $zoneIndex => $zone) {
            foreach ($zone['items'] as $itemIndex => $item) {
                $zones[$zoneIndex]['items'][$itemIndex]['value_url'] = $urls[$item['value_code'] ?? ''] ?? null;
                $zones[$zoneIndex]['items'][$itemIndex]['ebay_top_url'] = $urls[$item['ebay_top_mpn'] ?? ''] ?? null;
            }
        }

        return $zones;
    }

    /**
     * 部品の行と部位の見出しに、品番の件数（と代表の品番）を足す。
     *
     * 行に足すもの:
     *   ebay_count / ebay_top_mpn / ebay_top_more … 純正品番（eBay出品）
     *   shop_count                                … 社外品（ショップ記載の適合）
     * 部位の見出しに足すもの: ebay_count / shop_count（その部位の合計）
     *
     * @param  array<int, array<string, mixed>>  $zones
     * @param  array<string, array{count: int, top_mpn: string|null, top_listing_count: int}>  $ebayCounts
     * @param  array<string, int>  $shopCounts
     * @return array<int, array<string, mixed>>
     */
    private function withPartNumberCounts(array $zones, array $ebayCounts, array $shopCounts): array
    {
        foreach ($zones as $zoneIndex => $zone) {
            $zoneEbay = 0;
            $zoneShop = 0;
            // 部位の見出しに出す「品番 N件」。
            // 数えるのは MotoHubが確認した品番 ＋ eBayの純正品番 ＋ 社外品の適合。
            // スペック表記（タイヤサイズ等）は品番ではないので数えない。
            $zonePartNumbers = 0;

            foreach ($zone['items'] as $itemIndex => $item) {
                $key = (string) ($item['key'] ?? '');
                $ebay = $ebayCounts[$key] ?? ['count' => 0, 'top_mpn' => null, 'top_listing_count' => 0];
                $shop = (int) ($shopCounts[$key] ?? 0);

                $zones[$zoneIndex]['items'][$itemIndex]['ebay_count'] = $ebay['count'];
                $zones[$zoneIndex]['items'][$itemIndex]['ebay_top_mpn'] = $ebay['top_mpn'];
                // 「17210-K26-G00 ほか2件」の「ほか2件」のぶん
                $zones[$zoneIndex]['items'][$itemIndex]['ebay_top_more'] = max(0, $ebay['count'] - 1);
                $zones[$zoneIndex]['items'][$itemIndex]['shop_count'] = $shop;

                $zoneEbay += $ebay['count'];
                $zoneShop += $shop;
                $zonePartNumbers += $ebay['count'] + $shop
                    + ($item['status'] === PartZoneService::STATUS_FITMENT ? 1 : 0);
            }

            $zones[$zoneIndex]['ebay_count'] = $zoneEbay;
            $zones[$zoneIndex]['shop_count'] = $zoneShop;
            $zones[$zoneIndex]['part_number_count'] = $zonePartNumbers;
        }

        return $zones;
    }
}
