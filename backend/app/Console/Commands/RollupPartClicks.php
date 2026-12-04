<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PartClick;
use App\Models\PartClickDaily;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 90日より古いクリック記録を日次のまとめ（part_click_daily）へ寄せて、元の行を消す。
 *
 * ★ 既定は dry-run。件数を見てから --apply で実行する。
 */
final class RollupPartClicks extends Command
{
    protected $signature = 'parts:rollup-clicks
        {--days=90 : この日数より古い行をまとめる}
        {--apply : 実際に書き込む（既定は dry-run）}';

    protected $description = 'パーツクリックの古い記録を日次集計に寄せて削除する';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $apply = (bool) $this->option('apply');
        $before = Carbon::now()->subDays($days)->startOfDay();

        $old = PartClick::where('created_at', '<', $before);
        $count = (clone $old)->count();

        if ($count === 0) {
            $this->info($before->format('Y-m-d').' より古い記録はありません。');

            return self::SUCCESS;
        }

        $groups = (clone $old)
            ->selectRaw('DATE(created_at) as d, bike_model_id, zone_key, part_key, mall, COUNT(*) as clicks')
            ->groupBy('d', 'bike_model_id', 'zone_key', 'part_key', 'mall')
            ->get();

        $this->info(($apply ? '[実行] ' : '[dry-run] ')
            .$before->format('Y-m-d').' より古い記録 '.number_format($count).' 件 → '
            .number_format($groups->count()).' 行のまとめ');

        foreach ($groups->take(5) as $g) {
            $this->line('  '.$g->d.' 車種'.$g->bike_model_id.' '.$g->part_key.' '.$g->mall.' '.$g->clicks.'回');
        }
        if ($groups->count() > 5) {
            $this->line('  …ほか '.number_format($groups->count() - 5).' 行');
        }

        if (! $apply) {
            $this->warn('書き込んでいません。実行するには --apply を付けてください。');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($groups, $old) {
            foreach ($groups as $g) {
                $daily = PartClickDaily::firstOrNew([
                    'date' => $g->d,
                    'bike_model_id' => $g->bike_model_id,
                    'part_key' => $g->part_key,
                    'mall' => $g->mall,
                ]);
                $daily->zone_key = $g->zone_key;
                $daily->clicks = (int) $daily->clicks + (int) $g->clicks;
                $daily->save();
            }

            $old->delete();
        });

        $this->info('まとめて削除しました。');

        return self::SUCCESS;
    }
}
