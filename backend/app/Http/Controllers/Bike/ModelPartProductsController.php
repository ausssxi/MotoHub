<?php

declare(strict_types=1);

namespace App\Http\Controllers\Bike;

use App\Http\Controllers\Controller;
use App\Models\BikeModel;
use App\Services\Bike\PartProductListService;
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
    public function __construct(private readonly PartProductListService $products) {}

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

        return view('bikes.partials.part_products', $result);
    }
}
