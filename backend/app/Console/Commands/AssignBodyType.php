<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 車種の body_type（側面図の種類）を categories から自動で割り当てる。
 *
 * ★ 既定は dry-run。書き込むのは --apply を付けたときだけ。
 * ★ 対応表は config/bike_silhouettes.php の category_map。ここに無い分類は generic。
 * ★ 元の category / category_id は触らない（読むだけ）。
 * ★ 既に body_type が入っている車種は上書きしない（--overwrite で上書き可）。
 *
 * 判定の優先順:
 *   1. categories.name（bike_models.category_id の参照先）
 *   2. bike_models.category（文字列。category_id が無い車種の保険）
 *   どちらも対応表に無ければ generic。
 */
final class AssignBodyType extends Command
{
    protected $signature = 'bikes:assign-body-type
        {--apply : 実際にDBへ書き込む（既定はdry-run）}
        {--overwrite : すでに body_type が入っている車種も上書きする}';

    protected $description = '車種の body_type を categories から割り当てる（既定dry-run）';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $overwrite = (bool) $this->option('overwrite');

        $map = config('bike_silhouettes.category_map', []);
        if ($map === []) {
            $this->error('config/bike_silhouettes.php の category_map が空です。');

            return self::FAILURE;
        }

        $query = BikeModel::query()
            ->leftJoin('categories', 'categories.id', '=', 'bike_models.category_id')
            ->select([
                'bike_models.id',
                'bike_models.name',
                'bike_models.body_type',
                'bike_models.category as category_text',
                'categories.name as category_name',
            ]);

        if (! $overwrite) {
            $query->whereNull('bike_models.body_type');
        }

        $plan = [];      // body_type => 件数
        $bySource = ['categories' => 0, 'category_text' => 0, 'fallback' => 0];
        $updates = [];   // body_type => [id, ...]

        foreach ($query->cursor() as $row) {
            $type = $map[$row->category_name] ?? null;
            $source = 'categories';

            if ($type === null) {
                $type = $map[$row->category_text] ?? null;
                $source = 'category_text';
            }

            if ($type === null) {
                $type = 'generic';
                $source = 'fallback';
            }

            $plan[$type] = ($plan[$type] ?? 0) + 1;
            $bySource[$source]++;
            $updates[$type][] = $row->id;
        }

        $total = array_sum($plan);

        if ($total === 0) {
            $this->info('対象の車種がありません（すべて body_type 設定済み。上書きするなら --overwrite）。');

            return self::SUCCESS;
        }

        if ($apply) {
            DB::transaction(function () use ($updates) {
                foreach ($updates as $type => $ids) {
                    foreach (array_chunk($ids, 500) as $chunk) {
                        BikeModel::whereIn('id', $chunk)->update(['body_type' => $type]);
                    }
                }
            });
        } else {
            $this->comment('=== DRY-RUN（DBは変更していません。書き込むには --apply）===');
        }

        ksort($plan);
        $rows = [];
        foreach ($plan as $type => $count) {
            $rows[] = [$type, $count, sprintf('%.1f%%', $count / $total * 100)];
        }
        $this->table(['body_type', '件数', '割合'], $rows);

        $this->info("対象 {$total} 件（categories から {$bySource['categories']} / category列から {$bySource['category_text']} / 対応表に無く generic {$bySource['fallback']}）");

        // 側面図がまだ無いタイプは generic で描かれる。どれだけ該当するかを出しておく
        $drawn = config('bike_silhouettes.types', []);
        $missing = array_diff(array_keys($plan), $drawn);
        if ($missing !== []) {
            $pending = array_sum(array_map(fn ($t) => $plan[$t], $missing));
            $this->comment('側面図が未作成のタイプ（generic の絵で表示）: '.implode(', ', $missing)." … {$pending}件");
        }

        return self::SUCCESS;
    }
}
