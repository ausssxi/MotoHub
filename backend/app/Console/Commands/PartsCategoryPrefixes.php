<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ModelPart;
use App\Support\PartCategory;
use Illuminate\Console\Command;

/**
 * 「メーカー × 品番の前半2桁 → 分類」の実績を、確認済みデータから出す（読むだけ）。
 *
 *   php artisan parts:category-prefixes
 *   php artisan parts:category-prefixes --min=3        … 3件以上そろった組だけ
 *   php artisan parts:category-prefixes --maker=honda
 *
 * ★ DBは一切変えない。外部APIも叩かない。
 * ★ config/part_categories.php に足す行の **根拠** を作るためのコマンド。
 *   出どころは model_parts（内田が確かめた確認済みデータ）の system と品番。
 *   1つの前半に分類が混ざっている組は「混在」と出す。混ざっているものは表に入れない。
 */
final class PartsCategoryPrefixes extends Command
{
    protected $signature = 'parts:category-prefixes
        {--min=1 : 何件以上そろった組を出すか}
        {--maker= : メーカー名・slugでしぼり込む}
        {--show=80 : 何行まで出すか}';

    protected $description = '確認済みデータから「メーカー×品番の前半2桁→分類」の実績を出す（読むだけ）';

    public function handle(): int
    {
        $min = max(1, (int) $this->option('min'));
        $show = max(1, (int) $this->option('show'));
        $filter = mb_strtolower(trim((string) $this->option('maker')));

        $rows = ModelPart::query()
            ->whereNotNull('verified_at')
            ->whereNotNull('part_number')
            ->get(['maker', 'part_number', 'system', 'name_ja']);

        $this->line('確認済みの部品: '.$rows->count().'件　［読むだけ・DBは変えません］');

        // メーカー => 前半2桁 => 分類 => 件数 / 例
        $map = [];
        $examples = [];

        foreach ($rows as $row) {
            $maker = trim((string) $row->maker);
            $prefix = $this->prefix((string) $row->part_number);
            $system = trim((string) $row->system);

            if ($maker === '' || $prefix === null || $system === '') {
                continue;
            }

            if ($filter !== '' && mb_stripos($maker, $filter) === false) {
                continue;
            }

            $map[$maker][$prefix][$system] = ($map[$maker][$prefix][$system] ?? 0) + 1;
            $examples[$maker][$prefix][$system] ??= trim($row->part_number.' '.$row->name_ja);
        }

        if ($map === []) {
            $this->warn('確認済みデータから引ける組がありません（model_parts に verified の行が無い／メーカーか system が空）。');

            return self::SUCCESS;
        }

        $table = [];
        $mixed = 0;

        foreach ($map as $maker => $prefixes) {
            ksort($prefixes);

            foreach ($prefixes as $prefix => $systems) {
                $total = array_sum($systems);
                if ($total < $min) {
                    continue;
                }

                arsort($systems);
                $top = (string) array_key_first($systems);
                $isMixed = count($systems) > 1;
                $mixed += $isMixed ? 1 : 0;

                $table[] = [
                    $maker,
                    $prefix,
                    $top.'（'.(PartCategory::label($top) ?? '?').'）',
                    $systems[$top].'/'.$total.'件',
                    $isMixed ? '★混在: '.implode(' / ', array_map(
                        fn ($s, $c) => $s.':'.$c,
                        array_keys($systems),
                        array_values($systems)
                    )) : '',
                    $examples[$maker][$prefix][$top] ?? '',
                ];
            }
        }

        if ($table === []) {
            $this->warn('--min='.$min.' を満たす組がありません。');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('config/part_categories.php に足す候補（混在していない組だけを入れること）');
        $this->table(['メーカー', '前半', '分類', '一致', '備考', '例'], array_slice($table, 0, $show));

        if (count($table) > $show) {
            $this->line('  …ほか '.(count($table) - $show).'行');
        }

        $this->newLine();
        $this->line('候補 '.count($table).'組（うち分類が混在 '.$mixed.'組）。混在している組は表に入れないこと。');
        $this->warn('読むだけです。DBは何も変えていません。');

        return self::SUCCESS;
    }

    private function prefix(string $partNumber): ?string
    {
        $value = (string) preg_replace('/[^0-9A-Za-z]/', '', $partNumber);

        return preg_match('/^(\d{2})/', $value, $m) === 1 ? $m[1] : null;
    }
}
