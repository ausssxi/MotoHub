<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\EbayPartSource;
use App\Services\Parts\EbayPartClassifier;
use App\Services\Parts\EbayPartDisplayService;
use Illuminate\Console\Command;

/**
 * eBayの品番が、パーツマップのどの部品の行に出るかを数える（読み取り専用）。
 *
 *   php artisan parts:ebay-zone-coverage
 *   php artisan parts:ebay-zone-coverage --limit=50
 *
 * 出すのは2つ：
 *   1. カテゴリ別 … 出品の末端カテゴリごとの品番数と、対応表（config/ebay_part_zones.php）の有無。
 *      「対応表にない」カテゴリを名前で見て、対応表に足していくために使う。
 *   2. 車種別 … 部品の行に出る純正品番の数と、確認用のURL。
 *      どの車種なら画面で見られるかが分かる。
 *
 * ★ DBは読むだけ。eBayのAPIは叩かない。
 * ★ 数えるのは「表示できる品番」だけ（出品中・6時間以内に確認・規約 8.1(c)）。
 */
final class EbayZoneCoverage extends Command
{
    protected $signature = 'parts:ebay-zone-coverage
        {--limit=30 : 車種別に出す件数}
        {--sort=zones : 車種別の並び（zones=部品の行に出る数 / genuine=純正品番の数）}
        {--url=https://motohub.jp : 確認用URLのドメイン}';

    protected $description = 'eBayの品番がパーツマップのどの部品の行に出るかを数える（読み取り専用）';

    public function handle(EbayPartDisplayService $display): int
    {
        $partKeys = $this->partKeys();

        $this->line('パーツマップの部品: '.count($partKeys).'件（config/part_zones.php）');
        $this->line('対応表のカテゴリ: '.count((array) config('ebay_part_zones', [])).'件（config/ebay_part_zones.php）');

        $this->reportCategories();
        $this->reportModels($display, $partKeys);

        return self::SUCCESS;
    }

    /**
     * カテゴリ別の品番数と、対応表の有無。
     *
     * ★ category_name_path は refresh が埋める。空のうちは「（未取得）」と出る
     *   （2026-12-07 に列を足したので、次の refresh までは空）。
     */
    private function reportCategories(): void
    {
        $map = (array) config('ebay_part_zones', []);

        // 表示できる出品を持つ品番だけを数える
        $rows = EbayPartSource::query()
            ->whereNotNull('category_id')
            ->where('is_live', true)
            ->where('checked_at', '>=', EbayPart::freshSince())
            ->whereHas('part', fn ($q) => $q->displayable())
            ->selectRaw('category_id, MAX(category_name_path) as name_path, COUNT(DISTINCT ebay_part_id) as parts')
            ->groupBy('category_id')
            ->orderByDesc('parts')
            ->get();

        $this->newLine();
        $this->info('==== カテゴリ別（対応表に足す候補）====');

        if ($rows->isEmpty()) {
            $this->warn('表示できる品番がありません（collect / refresh が回っていないか、カテゴリが未取得）。');

            return;
        }

        $this->table(
            ['カテゴリID', 'カテゴリ名', '品番', '対応する部品'],
            $rows->map(function ($row) use ($map) {
                $id = (string) $row->category_id;
                $keys = $map[$id] ?? null;

                return [
                    $id,
                    $row->name_path ?: '（未取得。次の refresh で入ります）',
                    $row->parts,
                    match (true) {
                        $keys === null => '★ 対応表にない',
                        $keys === [] => '対応なし（下のまとめ枠に出す）',
                        default => implode(' / ', (array) $keys),
                    },
                ];
            })->all(),
        );

        $missing = $rows->filter(fn ($row) => ! array_key_exists((string) $row->category_id, $map));
        if ($missing->isNotEmpty()) {
            $this->warn('★ 対応表にないカテゴリ: '.$missing->count().'件（'.$missing->sum('parts').'品番）');
            $this->line('  カテゴリ名を見て、config/ebay_part_zones.php に足してください。');
            $this->line('  対応する部品が無いカテゴリは [] を書いておくと「見たうえで対応なし」が残ります。');
        }
    }

    /**
     * 車種別に、部品の行に出る純正品番の数と確認用URL。
     *
     * @param  array<int, string>  $partKeys
     */
    private function reportModels(EbayPartDisplayService $display, array $partKeys): void
    {
        $limit = max(1, (int) $this->option('limit'));
        $base = rtrim((string) $this->option('url'), '/');

        $modelIds = EbayPart::query()
            ->displayable()
            ->whereIn('category', [EbayPartClassifier::GENUINE, EbayPartClassifier::GENUINE_FORMAT])
            ->distinct()
            ->pluck('bike_model_id');

        $models = BikeModel::with('manufacturer')->whereIn('id', $modelIds)->get();

        $rows = $models->map(function (BikeModel $model) use ($display, $partKeys, $base) {
            $inZones = count($display->partIdsInZones($model, $partKeys));

            return [
                'slug' => (string) $model->slug,
                'in_zones' => $inZones,
                'genuine' => EbayPart::where('bike_model_id', $model->id)
                    ->displayable()
                    ->whereIn('category', [EbayPartClassifier::GENUINE, EbayPartClassifier::GENUINE_FORMAT])
                    ->count(),
                'url' => $base.'/bikes/'.($model->manufacturer->slug ?? '?').'/'.$model->slug.'/parts',
            ];
        })
            // --sort=genuine なら「純正品番の数」の多い順（車種ごとの件数を見たいとき）
            ->sortByDesc(strtolower((string) $this->option('sort')) === 'genuine' ? 'genuine' : 'in_zones')
            ->values();

        $this->newLine();
        $this->info('==== 車種別（画面で確認できる車種）====');

        if ($rows->isEmpty()) {
            $this->warn('表示できる純正品番を持つ車種がありません。');

            return;
        }

        $withZones = $rows->where('in_zones', '>', 0);

        $this->line('純正品番を持つ車種: '.$rows->count().'件 / そのうち部品の行に出る車種: '.$withZones->count().'件');
        $this->newLine();

        $this->table(
            ['車種', '部品の行に出る品番', '純正品番（全体）', '確認用URL'],
            $rows->take($limit)->map(fn (array $row) => [
                $row['slug'],
                $row['in_zones'] > 0 ? $row['in_zones'] : '-',
                $row['genuine'],
                $row['url'],
            ])->all(),
        );

        if ($rows->count() > $limit) {
            $this->line('  …ほか '.($rows->count() - $limit).'車種（--limit で増やせます）');
        }

        $this->newLine();
        $this->line('※ 「部品の行に出る品番」が0の車種は、対応表にあるカテゴリの品番を持っていません。');
        $this->line('   その車種の品番は、ページ下の「eBayで出品中の品番」に出ます。');
    }

    /**
     * パーツマップの部品キー。
     *
     * ★ 部品の並びは config/part_zones.php で決まっていて、車種によって変わらないので
     *   configから作る（車種ごとに PartZoneService を回す必要がない）。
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
