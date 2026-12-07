<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AftermarketFitment;
use App\Models\BikeModel;
use App\Services\Parts\MallFitmentCollector;
use App\Services\Parts\MallFitmentExtractor;
use Illuminate\Console\Command;

/**
 * 楽天・Yahoo!の商品説明から社外品の適合を集める。
 *
 *   php artisan parts:mall-fitments                        … 上位5車種を見るだけ（既定 dry-run）
 *   php artisan parts:mall-fitments --models=rebel-250
 *   php artisan parts:mall-fitments --models=rebel-250 --apply
 *
 * ★ 既定は dry-run。--apply を付けたときだけ aftermarket_fitments に書き込む。
 * ★ 保存するのは事実だけ（車種・型式・年式・メーカー名・メーカー品番・JAN・モール名・
 *   ショップ数・取得日）。商品名・ショップ名・商品URL・モールの商品IDは保存しない。
 * ★ 新しいスクレイピングはしない。取得は既存の商品検索API（ProductSearchService）だけ。
 */
final class MallFitments extends Command
{
    protected $signature = 'parts:mall-fitments
        {--models= : 車種slug をカンマ区切りで（省略時は別名表の車種を長く見ていない順に回す）}
        {--model-count= : 1回に回す車種数（既定 config mall_fitments.models_per_run）}
        {--limit= : 1検索あたりに受け取る商品数（既定 config mall_fitments.hits）}
        {--keywords= : 検索語に足す部品名をカンマ区切りで（既定 config mall_fitments.part_keywords）}
        {--makers= : 検索語に足すメーカー名をカンマ区切りで（既定 config mall_fitments.maker_keywords / none で無し）}
        {--apply : 実際に aftermarket_fitments に書き込む（既定は dry-run）}';

    protected $description = '楽天・Yahoo!の商品説明から社外品の適合を集める（既定 dry-run）';

    /** 捨てた理由の表示名 */
    private const REASONS = [
        MallFitmentExtractor::STATUS_NO_DESCRIPTION => '説明文が無い',
        MallFitmentExtractor::STATUS_NO_HEADING => '適合の見出しが無い',
        MallFitmentExtractor::STATUS_NO_FRAME_CODE => 'その車種の型式が無い',
        MallFitmentExtractor::STATUS_NEGATED => '否定の近くにある型式',
        MallFitmentExtractor::STATUS_FITMENT_TABLE => '適合表の貼り付け',
        MallFitmentExtractor::STATUS_YEAR_MISMATCH => '年式が重ならない',
        MallFitmentExtractor::STATUS_NO_PART_NUMBER => 'メーカー品番が取れない',
        MallFitmentExtractor::STATUS_OEM_NUMBER => '純正品番の形',
    ];

    public function handle(MallFitmentCollector $collector): int
    {
        $apply = (bool) $this->option('apply');
        $hits = $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null;
        $keywords = collect(explode(',', (string) $this->option('keywords')))
            ->map(fn (string $s) => trim($s))->filter()->values()->all();

        // --makers=none でメーカー名の検索を止められる（部品名だけに戻す）。
        // 指定が無ければ null を渡して config の maker_keywords を使わせる
        $makersOption = trim((string) $this->option('makers'));
        $makers = match (true) {
            strtolower($makersOption) === 'none' => [],
            $makersOption === '' => null,
            default => collect(explode(',', $makersOption))
                ->map(fn (string $s) => trim($s))->filter()->values()->all(),
        };

        $models = $this->models($collector);
        if ($models === []) {
            $this->error('車種が見つかりません。');

            return self::FAILURE;
        }

        $partWords = $keywords !== [] ? $keywords : (array) config('mall_fitments.part_keywords', []);
        $makerWords = $makers ?? (array) config('mall_fitments.maker_keywords', []);
        $interval = max(0, (int) config('mall_fitments.request_interval', 2));

        $this->line('取得元: 楽天 商品検索API / Yahoo! itemSearch'.($apply ? '  [実行]' : '  [dry-run]'));
        $this->line('車種: '.count($models).'件');
        $this->line('検索語に足す部品名: '.(implode('・', $partWords) ?: '（なし）'));
        $this->line('検索語に足すメーカー名: '.(implode('・', $makerWords) ?: '（なし）'));
        $this->line('APIの呼び出し見積り: 約'
            .(count($models) * (count($partWords) + count($makerWords)) * 2).'回'
            .'（車種 ×（部品名＋メーカー名）× 2モール。検索1回ごとに'.$interval.'秒待つ）');
        $this->line('※ 保存するのは事実だけ（型式・年式・メーカー名・メーカー品番・JAN・モール名・ショップ数・取得日）。');
        $this->line('※ 商品名・ショップ名・商品URL・モールの商品IDは保存しません。');

        $totals = ['products' => 0, 'rows' => 0, 'multi' => 0, 'new' => 0, 'updated' => 0];
        $dropped = [];
        $byMaker = [];
        $examples = [];
        $minShops = max(1, (int) config('mall_fitments.min_shops_for_multi', 2));

        foreach ($models as $model) {
            $this->newLine();
            $this->info('■ '.($model->manufacturer->name ?? '').' '
                .($model->display_name ?: $model->name).'（slug: '.$model->slug.'）');

            $result = $collector->collectModel($model, $apply, $hits, $keywords, $makers);

            if ($result['note'] !== null) {
                $this->warn('  '.$result['note']);

                continue;
            }

            $this->line('  型式: '.implode(' / ', $result['known_codes'])
                .' / 販売年: '.($result['years']['start'] ?? '?').'〜'.($result['years']['end'] ?? '現行'));

            // ★ 画面に出す型式（その車種ページの世代）と、保存だけする型式を分けて出す
            $storedOnly = array_values(array_diff($result['known_codes'], $result['display_codes']));
            $this->line('  画面に出す型式: '.(implode(' / ', $result['display_codes']) ?: '（なし）')
                .($storedOnly !== [] ? '  ／ 保存のみ（別の世代）: '.implode(' / ', $storedOnly) : ''));

            $this->line('  検索語: 「'.implode('」「', $result['queries']).'」');

            foreach ($result['errors'] as $what => $message) {
                $this->warn('  取得できなかった検索があります（'.$what.'）: '.$message);
            }

            $multi = count(array_filter($result['rows'], fn (array $r) => $r['shop_count'] >= $minShops));

            $this->line('  見た商品 '.$result['products'].'件 → 採用した適合 '.count($result['rows']).'件'
                .'（複数ショップ記載 '.$multi.'件 / メーカー名が取れず '.$result['maker_unknown'].'件）');

            if ($result['rows'] !== []) {
                $this->table(
                    ['型式', 'メーカー', 'メーカー品番', 'JAN', 'ショップ数（楽天/Yahoo!）', '年式'],
                    array_map(fn (array $r) => [
                        $r['frame_code'].($r['displayed'] ? '' : '（保存のみ）'),
                        $r['maker'] ?? '-',
                        $r['part_number'],
                        $r['jan'] ?? '-',
                        $this->shopLabel($r),
                        $this->yearLabel($r),
                    ], array_slice(array_values($result['rows']), 0, 15)),
                );
            }

            $this->line('  捨てた理由: '.$this->reasonLine($result['dropped']));

            $totals['products'] += $result['products'];
            $totals['rows'] += count($result['rows']);
            $totals['multi'] += $multi;
            $totals['new'] += $result['new_rows'];
            $totals['updated'] += $result['updated_rows'];

            foreach ($result['dropped'] as $status => $count) {
                $dropped[$status] = ($dropped[$status] ?? 0) + $count;
            }

            foreach ($result['by_maker'] as $maker => $count) {
                $byMaker[$maker] = ($byMaker[$maker] ?? 0) + $count;
            }

            foreach ($result['examples'] as $row) {
                if (count($examples) < 10) {
                    $examples[] = array_merge(['slug' => $model->slug], $row);
                }
            }
        }

        $this->newLine();
        $this->info('==== 合計 ====');
        $this->line('見た商品: '.$totals['products'].'件');
        $this->line('採用した適合: '.$totals['rows'].'件（複数ショップ記載 '.$totals['multi'].'件）');
        $this->line('捨てた理由: '.$this->reasonLine($dropped));

        if ($byMaker !== []) {
            arsort($byMaker);

            $this->newLine();
            $this->line('---- メーカー別の採用件数 ----');
            $this->table(
                ['メーカー', '採用した適合'],
                array_map(fn (string $maker, int $count) => [$maker, $count],
                    array_keys($byMaker), array_values($byMaker)),
            );
        }

        if ($examples !== []) {
            $this->newLine();
            $this->line('---- 採用例（最大10件）----');
            $this->table(
                ['車種', '型式', 'メーカー', 'メーカー品番', 'JAN', 'ショップ数（楽天/Yahoo!）', '年式'],
                array_map(fn (array $r) => [
                    $r['slug'],
                    $r['frame_code'].(($r['displayed'] ?? true) ? '' : '（保存のみ）'),
                    $r['maker'] ?? '-',
                    $r['part_number'],
                    $r['jan'] ?? '-',
                    $this->shopLabel($r),
                    $this->yearLabel($r),
                ], $examples),
            );
        }

        // ★ 型式が無くて飛ばした車種を出す（型式を先に埋めるべき車種が見える）。
        //   スケジュールは出力を logs/parts.log に追記するので、これがそのままログになる。
        $this->reportModelsWithoutFrameCode($collector);

        if (! $apply) {
            $this->newLine();
            $this->warn('dry-run です。DBは何も変えていません（書き込むには --apply）。');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->info('書き込みました: 新規 '.$totals['new'].'件 / 更新 '.$totals['updated'].'件'
            .' / 合計 '.AftermarketFitment::count().'件');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $dropped
     */
    private function reasonLine(array $dropped): string
    {
        $parts = [];
        foreach (self::REASONS as $status => $label) {
            $parts[] = $label.' '.($dropped[$status] ?? 0).'件';
        }

        return implode(' / ', $parts);
    }

    /**
     * 別名表にあるのに型式が無い車種（＝毎晩のスケジュールが飛ばす車種）を出す。
     *
     * 型式が無いと「その車種の型式が説明文に書かれているか」を確かめられないので集められない。
     * 一覧を出しておけば、どの車種の型式（bike_models.model_code / model_fitments）を
     * 先に埋めればよいかが分かる。
     */
    private function reportModelsWithoutFrameCode(MallFitmentCollector $collector): void
    {
        $models = $collector->modelsWithoutFrameCode();

        $this->newLine();

        if ($models->isEmpty()) {
            $this->line('型式が無くて飛ばした車種: 0件');

            return;
        }

        $this->warn('型式が無くて飛ばした車種: '.$models->count().'件（型式を埋めれば集められます）');

        $this->line('  '.$models->map(fn ($model) => (string) $model->slug)->implode(' / '));
    }

    /**
     * 「3（楽天2/Yahoo!1）」のような表示。合計とモール別を一度に見せる。
     *
     * @param  array<string, mixed>  $row
     */
    private function shopLabel(array $row): string
    {
        return $row['shop_count']
            .'（楽天'.($row['shop_count_rakuten'] ?? 0).'/Yahoo!'.($row['shop_count_yahoo'] ?? 0).'）';
    }

    /** @param array<string, mixed> $row */
    private function yearLabel(array $row): string
    {
        if ($row['year_start'] === null) {
            return '記載なし';
        }

        if ($row['year_end'] === null || $row['year_end'] === $row['year_start']) {
            return $row['year_start'].'年';
        }

        return $row['year_start'].'〜'.$row['year_end'].'年';
    }

    /**
     * @return array<int, BikeModel>
     */
    private function models(MallFitmentCollector $collector): array
    {
        $slugs = collect(explode(',', (string) $this->option('models')))
            ->map(fn (string $s) => trim($s))->filter()->values()->all();

        if ($slugs === []) {
            $count = $this->option('model-count') !== null ? max(1, (int) $this->option('model-count')) : null;

            return $collector->modelsForRun($count)->all();
        }

        $models = BikeModel::with('manufacturer')->whereIn('slug', $slugs)->get()->keyBy('slug');

        $out = [];
        foreach ($slugs as $slug) {
            if (isset($models[$slug])) {
                $out[] = $models[$slug];
            } else {
                $this->warn('車種が見つかりません: '.$slug);
            }
        }

        return $out;
    }
}
