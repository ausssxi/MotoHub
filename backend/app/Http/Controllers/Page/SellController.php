<?php

declare(strict_types=1);

namespace App\Http\Controllers\Page;

use App\Http\Controllers\Controller;
use App\Models\BikeModel;
use App\Services\Page\SellService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SellController extends Controller
{
    public function __construct(
        private readonly SellService $sellService
    ) {}

    /**
     * 査定LPの表示
     *
     * ★ ?from=車種ID は車種ページ（/bikes/{mfr}/{model}）の買取CTAから来たことを表す。
     *   その車種名を見出しに出して「自分のバイクの話だ」と分かるようにする。
     *   見つからないID・数字以外は無視して通常の見出しに戻す（入口を404にしない）。
     */
    public function index(Request $request): View
    {
        // サービスからデータを取得
        $manufacturers = $this->sellService->getManufacturersForForm();

        $fromModel = null;
        $from = $request->query('from');
        if (is_string($from) && ctype_digit($from)) {
            $fromModel = BikeModel::with('manufacturer')->find((int) $from);
        }

        return view('pages.sell', compact('manufacturers', 'fromModel'));
    }

    /**
     * 査定額の計算API
     */
    public function calculate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bike_model_id' => 'required|integer',
            'year' => 'nullable|integer|min:1980|max:'.(date('Y') + 1),
            'mileage' => 'nullable|integer|min:0|max:999999',
        ]);

        $modelId = (int) $validated['bike_model_id'];
        $year = ! empty($validated['year']) ? (int) $validated['year'] : null;
        $mileage = ! empty($validated['mileage']) ? (int) $validated['mileage'] : null;

        // ビジネスロジックを実行
        $result = $this->sellService->calculateAssessment($modelId, $year, $mileage);

        if (isset($result['status']) && $result['status'] === 'error') {
            return response()->json($result, 404);
        }

        return response()->json($result);
    }
}
