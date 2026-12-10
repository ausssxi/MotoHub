<?php

declare(strict_types=1);

namespace App\Http\Controllers\Bike;

use App\Http\Controllers\Controller;
use App\Models\BikeModel;
use App\Services\Bike\PartProductListService;
use App\Services\Parts\PartNumberPageService;
use Illuminate\Contracts\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * パーツマップの部品1件ぶんの商品リスト（HTMLの断片）を返す。
 *
 * /bikes/{メーカー}/{車種}/parts/items/{部位}/{並び順}
 *
 * ★ 部品の行を開いたときだけ呼ばれる。ページ表示では呼ばない。
 * ★ 検索語はサーバ側（PartZoneService）で組む。URLに検索語を載せないのは、
 *   任意の語でモールAPIを叩かせないため。
 * ★ 返すのはHTMLの断片。JSでマークアップを組まないので、
 *   ビルド済みCSSに無いクラスが混ざる事故が起きない。
 * ★ 外部APIが落ちていても 5xx は出さない（断片の中で「取れなかった」と伝える）。
 */
final class ModelPartProductsController extends Controller
{
    public function __construct(
        private readonly PartProductListService $products,
        private readonly PartNumberPageService $partNumberPage,
    ) {}

    public function show(string $mfrSlug, string $modelSlug, string $zone, int $index): View|Response
    {
        $model = BikeModel::with('manufacturer')
            ->where('slug', $modelSlug)
            ->whereHas('manufacturer', fn ($q) => $q->where('slug', $mfrSlug))
            ->firstOrFail();

        $result = $this->products->forItem($model, $zone, $index);
        if ($result === null) {
            abort(404);
        }

        // 開いた行に出る品番（「ほか1件」の中身）も、品番ページを開けるものはリンクにする
        return view('bikes.partials.part_products', $this->withPartNumberLinks($result));
    }

    /**
     * 開いた行に出る品番に、品番ページ（/parts/number/{品番}）へのリンクを足す。
     *
     * ★ 開けないページへのリンクは作らない（pageUrls が返した品番だけ）。
     * ★ URLはここで組み、画面側は if だけにする（Blade に式を書かない）。
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function withPartNumberLinks(array $result): array
    {
        $codes = [$result['item']['value_code'] ?? null];

        foreach ((array) ($result['ebayParts'] ?? []) as $part) {
            $codes[] = $part['mpn'] ?? null;
        }

        $urls = $this->partNumberPage->pageUrls(array_values(array_unique(array_filter($codes))));

        $result['item']['value_url'] = $urls[$result['item']['value_code'] ?? ''] ?? null;

        foreach ((array) ($result['ebayParts'] ?? []) as $index => $part) {
            $result['ebayParts'][$index]['page_url'] = $urls[$part['mpn'] ?? ''] ?? null;
        }

        return $result;
    }
}
