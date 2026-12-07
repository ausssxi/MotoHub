<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AftermarketFitment;
use App\Models\BikeModel;
use App\Services\Parts\AftermarketFitmentService;
use Illuminate\Console\Command;

/**
 * 社外品の適合が、パーツマップのどの部品の行に出るかを数える（読み取り専用）。
 *
 *   php artisan parts:mall-zone-coverage
 *
 * 出すのは2つ：
 *   1. ジャンル別 … モールのジャンルごとの適合の数と、対応表（config/mall_part_zones.php）の有無。
 *      「★ 対応表にない」ジャンルを対応表に足していくために使う。
 *   2. 車種別 … 部品の行に出る適合の数と、確認用URL。
 *
 * ★ DBは読むだけ。モールのAPIは叩かない。
 */
final class MallZoneCoverage extends Command
{
    protected $signature = 'parts:mall-zone-coverage
        {--limit=30 : 車種別に出す件数}
        {--url=https://motohub.jp : 確認用URLのドメイン}';

    protected $description = '社外品の適合がパーツマップのどの部品の行に出るかを数える（読み取り専用）';

    public function handle(AftermarketFitmentService $service): int
    {
        $partKeys = $this->partKeys();

        $this->line('パーツマップの部品: '.count($partKeys).'件（config/part_zones.php）');
        $this->line('対応表のジャンル: 楽天 '.count((array) config('mall_part_zones.rakuten', []))
            .'件 / Yahoo! '.count((array) config('mall_part_zones.yahoo', [])).'件'
            .'（config/mall_part_zones.php）');

        $this->reportGenres();
        $this->reportModels($service, $partKeys);

        return self::SUCCESS;
    }

    /** ジャンル別の適合の数と、対応表の有無。 */
    private function reportGenres(): void
    {
        foreach ([
            ['mall' => 'rakuten', 'label' => '楽天', 'idColumn' => 'rakuten_genre_id', 'nameColumn' => null],
            ['mall' => 'yahoo', 'label' => 'Yahoo!ショッピング', 'idColumn' => 'yahoo_category_id', 'nameColumn' => 'yahoo_category_name'],
        ] as $target) {
            $map = (array) config('mall_part_zones.'.$target['mall'], []);

            $query = AftermarketFitment::query()
                ->visible()
                ->whereNotNull($target['idColumn'])
                ->selectRaw($target['idColumn'].' as genre_id, COUNT(*) as fitments');

            if ($target['nameColumn'] !== null) {
                $query->selectRaw('MAX('.$target['nameColumn'].') as genre_name');
            }

            $rows = $query->groupBy($target['idColumn'])->orderByDesc('fitments')->get();

            $this->newLine();
            $this->info('==== ジャンル別：'.$target['label'].' ====');

            if ($rows->isEmpty()) {
                $this->warn('ジャンルが入った行がありません（parts:mall-fitments がまだ回っていないか、列を足す前の行だけ）。');

                continue;
            }

            $this->table(
                ['ジャンルID', 'ジャンル名', '適合', '対応する部品'],
                $rows->map(function ($row) use ($map, $target) {
                    $id = (string) $row->genre_id;
                    $keys = $map[$id] ?? null;

                    return [
                        $id,
                        $target['nameColumn'] === null
                            ? '（楽天APIはジャンル名を返さない）'
                            : ((string) ($row->genre_name ?? '') ?: '（名前なし）'),
                        $row->fitments,
                        match (true) {
                            $keys === null => '★ 対応表にない',
                            $keys === [] => '対応なし（まとめ枠に出す）',
                            default => implode(' / ', (array) $keys),
                        },
                    ];
                })->all(),
            );

            $missing = $rows->filter(fn ($row) => ! array_key_exists((string) $row->genre_id, $map));
            if ($missing->isNotEmpty()) {
                $this->warn('★ 対応表にないジャンル: '.$missing->count().'件（'.$missing->sum('fitments').'適合）');
                $this->line('  config/mall_part_zones.php の \''.$target['mall'].'\' に足してください。');
            }
        }
    }

    /**
     * 車種別に、部品の行に出る適合の数と確認用URL。
     *
     * @param  array<int, string>  $partKeys
     */
    private function reportModels(AftermarketFitmentService $service, array $partKeys): void
    {
        $limit = max(1, (int) $this->option('limit'));
        $base = rtrim((string) $this->option('url'), '/');

        $modelIds = AftermarketFitment::query()->visible()->distinct()->pluck('bike_model_id');
        $models = BikeModel::with('manufacturer')->whereIn('id', $modelIds)->get();

        $rows = $models->map(function (BikeModel $model) use ($service, $partKeys, $base) {
            $inZones = 0;
            foreach ($partKeys as $partKey) {
                $inZones += count($service->forPartKey($model, $partKey));
            }

            return [
                'slug' => (string) $model->slug,
                'in_zones' => $inZones,
                'displayed' => count($service->forModel($model)),
                'stored' => AftermarketFitment::where('bike_model_id', $model->id)->visible()->count(),
                'url' => $base.'/bikes/'.($model->manufacturer->slug ?? '?').'/'.$model->slug.'/parts',
            ];
        })
            ->sortByDesc('in_zones')
            ->values();

        $this->newLine();
        $this->info('==== 車種別（画面で確認できる車種）====');

        if ($rows->isEmpty()) {
            $this->warn('適合を持つ車種がありません。');

            return;
        }

        $this->line('適合を持つ車種: '.$rows->count().'件 / そのうち部品の行に出る車種: '
            .$rows->where('in_zones', '>', 0)->count().'件');
        $this->newLine();

        $this->table(
            ['車種', '部品の行に出る適合', 'まとめ枠に出る品番', '保存している適合', '確認用URL'],
            $rows->take($limit)->map(fn (array $row) => [
                $row['slug'],
                $row['in_zones'] > 0 ? $row['in_zones'] : '-',
                $row['displayed'],
                $row['stored'],
                $row['url'],
            ])->all(),
        );

        if ($rows->count() > $limit) {
            $this->line('  …ほか '.($rows->count() - $limit).'車種（--limit で増やせます）');
        }

        $this->newLine();
        $this->line('※ 「部品の行に出る適合」が0の車種は、対応表にあるジャンルの適合を持っていません。');
        $this->line('   その適合は「社外品の適合（ショップ記載）」のまとめ枠に出ます。');
    }

    /**
     * パーツマップの部品キー（config/part_zones.php。車種によって変わらない）。
     *
     * @return array<int, string>
     */
    private function partKeys(): array
    {
        $out = [];

        foreach ((array) config('part_zones', []) as $zoneKey => $zone) {
            foreach (array_values($zone['items'] ?? []) as $index => $item) {
                $out[] = (string) ($item['key'] ?? ($zoneKey.'_'.$index));
            }
        }

        return array_values(array_unique($out));
    }
}
