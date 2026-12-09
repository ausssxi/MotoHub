<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Partner\ModelFeedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * 提携先向けの車種データ提供（第1弾の相手は MOTO MATCH）。
 *
 *   GET /api/v1/models               … 車種の一覧
 *   GET /api/v1/models/weekly-stats  … 週次の集計（必要なら年式別の内訳つき）
 *   GET /api/v1/models/merged        … 統合された車種（旧ID → 統合先ID）
 *
 * ★ 既存の提携先API（/api/v1/rankings/... 等）と同じ枠に入れる。
 *   認証は api.key（api_keys テーブル・キーごとに失効できる）、レート制限は throttle:rankings-api。
 * ★ 出すのは集計だけ。個々の出品（価格・URL・店名）は返さない。
 * ★ 1リクエストの件数は config/partner_feed.php の上限まで。ページ送りは page / per_page。
 */
final class ModelFeedApiController extends Controller
{
    public function __construct(private readonly ModelFeedService $feed) {}

    public function models(Request $request): JsonResponse
    {
        [$page, $perPage] = $this->paging($request);

        $result = $this->feed->models($page, $perPage);

        return response()->json([
            'data' => $result['items'],
            'meta' => [
                'total' => $result['total'],
                'page' => $result['page'],
                'per_page' => $result['per_page'],
                'generated_at' => now()->toIso8601String(),
                'notes' => '統合済みの車種は含みません。name は表示用の表記です。',
            ],
        ]);
    }

    /**
     * 統合された車種の一覧（旧ID → 統合先ID）。
     *
     * /models からは統合済みが消えるため、相手が持っている旧IDをこれで付け替えてもらう。
     * since=2026-12-01（または ISO8601）で、その日時以降に統合されたぶんだけ取れる。
     */
    public function merged(Request $request): JsonResponse
    {
        [$page, $perPage] = $this->paging($request);

        $since = null;
        $raw = trim((string) $request->query('since', ''));
        if ($raw !== '') {
            try {
                $since = Carbon::parse($raw);
            } catch (\Throwable) {
                return response()->json(['message' => 'since の形式が不正です（例: 2026-12-01）'], 422);
            }
        }

        $result = $this->feed->mergedModels($page, $perPage, $since);

        return response()->json([
            'data' => $result['items'],
            'meta' => [
                'total' => $result['total'],
                'page' => $result['page'],
                'per_page' => $result['per_page'],
                'since' => $since?->toIso8601String(),
                'generated_at' => now()->toIso8601String(),
                'notes' => '車種は統合されることがあります。統合された車種は /models から消えるため、'
                    .'merged_into_id の車種へ付け替えてください。統合先がさらに統合された場合は最終的な統合先を返します。',
            ],
        ]);
    }

    public function weeklyStats(Request $request): JsonResponse
    {
        [$page, $perPage] = $this->paging($request);

        // bike_model_id=1,2,3 で車種を指定できる（相手が必要な車種だけ取りに来る用）
        $modelIds = collect(explode(',', (string) $request->query('bike_model_id', '')))
            ->map(fn (string $v): int => (int) trim($v))
            ->filter(fn (int $v): bool => $v > 0)
            ->unique()
            ->take((int) config('partner_feed.per_page_max', 500))
            ->values()
            ->all();

        // years=0 で年式別の内訳を省ける（軽くしたいとき用）
        $withYears = $request->query('years', '1') !== '0';

        $result = $this->feed->weeklyStats($page, $perPage, $modelIds, $withYears);

        return response()->json([
            'data' => $result['items'],
            'meta' => [
                'total' => $result['total'],
                'page' => $result['page'],
                'per_page' => $result['per_page'],
                'aggregated_on' => $result['aggregated_on'],
                'generated_at' => now()->toIso8601String(),
                'currency' => 'JPY',
                'price_basis' => 'total_price（諸費用込み）。'
                    .number_format((int) config('partner_feed.price_min')).'円以下と'
                    .number_format((int) config('partner_feed.price_max')).'円以上は集計から除外',
                'notes' => '掲載中（売り切れでない）出品の集計です。個々の出品は含みません。'
                    .'年式別は model_year がある出品のみ。残りは year_unknown_count に入ります。',
            ],
        ]);
    }

    /**
     * ページ送りの値を整える。
     *
     * @return array{0: int, 1: int}
     */
    private function paging(Request $request): array
    {
        $max = (int) config('partner_feed.per_page_max', 500);
        $default = (int) config('partner_feed.per_page_default', 100);

        $page = max(1, (int) $request->query('page', 1));
        $perPage = (int) $request->query('per_page', $default);
        $perPage = max(1, min($max, $perPage));

        return [$page, $perPage];
    }
}
