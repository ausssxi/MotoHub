<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\BikeModel;
use App\Models\ModelFitment;
use App\Models\PartClick;
use Illuminate\Support\Carbon;

/**
 * 管理画面の「部品クリック」ランキング。
 *
 * どの車種のどの部品が押されているかを出す。適合がまだ無い行を目立たせて、
 * 確認待ちリストで先に確認すべき場所が分かるようにする。
 */
final class PartClickReportService
{
    /**
     * クリックの多い「車種×部品」。
     *
     * @return array<int, array<string, mixed>>
     */
    public function ranking(int $days, int $limit = 30): array
    {
        $rows = PartClick::query()
            ->where('created_at', '>=', Carbon::now()->subDays($days))
            ->selectRaw('bike_model_id, zone_key, part_key, COUNT(*) as clicks')
            ->groupBy('bike_model_id', 'zone_key', 'part_key')
            ->orderByDesc('clicks')
            ->limit($limit)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $models = BikeModel::with('manufacturer')
            ->whereIn('id', $rows->pluck('bike_model_id')->unique())
            ->get()
            ->keyBy('id');

        // 「適合あり」の判定に使う（部品キー → model_fitments.task）
        $taskByPart = $this->taskByPartKey();
        $verified = ModelFitment::verified()
            ->whereIn('bike_model_id', $rows->pluck('bike_model_id')->unique())
            ->get(['bike_model_id', 'task'])
            ->map(fn ($f) => $f->bike_model_id.'|'.$f->task)
            ->flip();

        $labels = $this->partLabels();

        return $rows->map(function ($row) use ($models, $labels, $taskByPart, $verified) {
            $model = $models->get($row->bike_model_id);
            $task = $taskByPart[$row->part_key] ?? null;

            return [
                'model' => $model
                    ? trim(($model->manufacturer->name ?? '').' '.($model->display_name ?: $model->name))
                    : '（削除された車種）',
                'url' => $model && $model->slug && $model->manufacturer?->slug
                    ? route('bikes.model_parts', [$model->manufacturer->slug, $model->slug])
                    : null,
                'part' => $labels[$row->part_key] ?? $row->part_key,
                'part_key' => $row->part_key,
                'clicks' => (int) $row->clicks,
                // 適合データを持てる部品なのに、まだ確認済みが無い＝確認すると効く
                'has_fitment' => $task !== null && $verified->has($row->bike_model_id.'|'.$task),
                'fitment_possible' => $task !== null,
            ];
        })->all();
    }

    /** @return array<string, string> 部品キー → 表示名 */
    private function partLabels(): array
    {
        $labels = [];
        foreach (config('part_zones', []) as $zone) {
            foreach ($zone['items'] ?? [] as $item) {
                if (isset($item['key'])) {
                    $labels[$item['key']] = $item['label'];
                }
            }
        }

        return $labels;
    }

    /** @return array<string, string> 部品キー → model_fitments.task */
    private function taskByPartKey(): array
    {
        $tasks = [];
        foreach (config('part_zones', []) as $zone) {
            foreach ($zone['items'] ?? [] as $item) {
                if (isset($item['key'], $item['fitment_task'])) {
                    $tasks[$item['key']] = $item['fitment_task'];
                }
            }
        }

        return $tasks;
    }
}
