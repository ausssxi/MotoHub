<?php

declare(strict_types=1);

namespace App\Http\Controllers\Parts;

use App\Http\Controllers\Controller;
use App\Models\BikeModel;
use App\Models\Manufacturer;
use Illuminate\Contracts\View\View;

/**
 * 「メーカー → 車種を選ぶ → その車種のパーツマップ」の中間ページ（/parts/bikes/{メーカー}）。
 *
 * ★ 内部ナビの受け皿なので noindex（車種一覧はメーカーハブ /bikes/{メーカー} が本体）。
 * ★ 出すのは車種名とリンクだけ。外部APIは叩かない。
 */
final class PartsBikePickerController extends Controller
{
    public function show(string $mfrSlug): View
    {
        $manufacturer = Manufacturer::where('slug', $mfrSlug)->firstOrFail();

        // 並びは掲載台数（在庫）の多い順。見る人の多い車種を上に出す。
        $models = BikeModel::where('manufacturer_id', $manufacturer->id)
            ->whereNull('merged_into_id')
            ->whereNotNull('slug')
            ->withCount(['listings as active_listings_count' => fn ($q) => $q->where('is_sold_out', false)])
            ->orderByDesc('active_listings_count')
            ->orderByRaw('displacement is null, displacement desc')
            ->orderBy('name')
            ->get(['id', 'name', 'display_name', 'slug', 'displacement']);

        return view('parts.bike_picker', [
            'manufacturer' => $manufacturer,
            'models' => $models,
        ]);
    }
}
