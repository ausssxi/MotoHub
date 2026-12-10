<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\BikeModel;
use App\Models\Listing;
use App\Models\ModelFitment;
use App\Services\Parts\PartNumberPageService;
use Illuminate\Contracts\View\View;

/**
 * 車種×作業（型番）ページ。verified_at が入った行を持つ車種×task のみ公開。
 * 適合の「事実」は全て DB（CSV由来）から。ハードコードしない。
 */
final class FitmentPageController extends Controller
{
    public function __construct(private readonly PartNumberPageService $partNumberPage) {}

    public function show(BikeModel $bikeModel, string $task): View
    {
        $fitments = ModelFitment::query()
            ->where('bike_model_id', $bikeModel->id)
            ->where('task', $task)
            ->verified()
            ->orderBy('frame_code')
            ->orderBy('year_range')
            ->get();

        // 公開ゲート: slugが存在してもデータ未検証なら404
        abort_if($fitments->isEmpty(), 404);

        // 在庫件数は既存の active() スコープ（is_sold_out=false）を再利用
        $stockCount = Listing::active()->where('bike_model_id', $bikeModel->id)->count();

        $taskConfig = config("fitments.tasks.{$task}", []);

        return view('fitments.show', [
            'bikeModel' => $bikeModel->loadMissing('manufacturer'),
            'task' => $task,
            'taskConfig' => $taskConfig,
            'fitments' => $fitments,
            'stockCount' => $stockCount,
            // 品番ページ（/parts/number/{品番}）を開ける品番 => URL。無い品番は文字のまま出す
            'partNumberUrls' => $this->partNumberUrls($fitments, $task),
        ]);
    }

    /**
     * 推奨品番・新車搭載の純正品番のうち、品番ページを開けるものだけのURL。
     *
     * ★ オイルは recommended_part_no が粘度（10W-30）で品番ではないので、はじめから見ない。
     * ★ 互換品番（compatible_part_nos）は他社の同等品なので、ここでは扱わない。
     * ★ 開けないページへのリンクは作らない（判定は PartNumberPageService::pageUrls）。
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, ModelFitment>  $fitments
     * @return array<string, string>
     */
    private function partNumberUrls($fitments, string $task): array
    {
        if ($task === 'oil') {
            return [];
        }

        $codes = $fitments
            ->flatMap(fn (ModelFitment $f) => [$f->recommended_part_no, $f->oem_part_no])
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $this->partNumberPage->pageUrls($codes);
    }
}
