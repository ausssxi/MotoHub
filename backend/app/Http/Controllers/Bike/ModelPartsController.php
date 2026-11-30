<?php

declare(strict_types=1);

namespace App\Http\Controllers\Bike;

use App\Http\Controllers\Controller;
use App\Models\BikeModel;
use App\Models\ModelPart;
use Illuminate\Contracts\View\View;

/**
 * 車種のパーツページ（/bikes/{メーカー}/{車種}/parts）。
 *
 * 出すのは model_parts の **verified_at が入った行だけ**。1件も無ければ 404 にする
 * （中身の無いページを公開しない。FitmentPageController と同じ公開ゲート）。
 *
 * ★ 価格・在庫はDBに持たない。購入導線は品番でモールを検索するリンクとして表示時に組み立てる。
 */
final class ModelPartsController extends Controller
{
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

        abort_if($parts->isEmpty(), 404);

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

        return view('bikes.model_parts', [
            'model' => $model,
            'groups' => $groups,
            'partsCount' => $parts->count(),
            'lastVerifiedAt' => $parts->max('verified_at'),
        ]);
    }
}
