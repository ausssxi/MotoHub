<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Parts\PartClickRecorder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * パーツマップのクリック記録（navigator.sendBeacon の受け口）。
 *
 * ★ リンクはそのまま外部へ飛ばし、記録だけを別送りにしている。
 *   リダイレクトを挟まないので、アフィリエイトのリンクを壊さない。
 * ★ 何があっても 204 を返す（画面側の動きに影響させない）。
 * ★ IP・ユーザーIDは保存しない。UAはボット判定だけに使う。
 */
final class PartClickController extends Controller
{
    public function __construct(private readonly PartClickRecorder $recorder) {}

    public function store(Request $request): Response
    {
        $zones = config('part_zones', []);

        $zoneKey = (string) $request->input('zone_key', '');
        $partKey = (string) $request->input('part_key', '');
        $mall = (string) $request->input('mall', '');
        $bikeModelId = (int) $request->input('bike_model_id', 0);
        $position = $request->input('position');

        // 知らないキーは数えない（外から任意の文字列を溜め込ませない）
        $knownPart = collect($zones[$zoneKey]['items'] ?? [])
            ->contains(fn (array $item) => ($item['key'] ?? null) === $partKey);

        // パーツマップの部位以外で数えるもの。いまは「eBayで出品中の品番」の1種類だけ
        if ($zoneKey === 'ebay' && $partKey === 'ebay_part') {
            $knownPart = true;
        }

        if ($bikeModelId <= 0 || ! $knownPart || ! in_array($mall, ['rakuten', 'yahoo', 'amazon', 'motohub', 'ebay'], true)) {
            return response()->noContent();
        }

        $this->recorder->record([
            'bike_model_id' => $bikeModelId,
            'zone_key' => $zoneKey,
            'part_key' => $partKey,
            'mall' => $mall,
            'position' => is_numeric($position) ? max(0, min(99, (int) $position)) : null,
        ], $request->userAgent(), $request->hasSession() ? $request->session()->getId() : null);

        return response()->noContent();
    }
}
