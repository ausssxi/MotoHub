<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Services\Parts\Ebay\BrowseSource;
use App\Services\Parts\Ebay\EbayBrowseClient;
use App\Services\Parts\Ebay\EbayMockSource;
use App\Services\Parts\EbayPartSync;
use Illuminate\Console\Command;

/**
 * 検索カテゴリを変えると件数がどう変わるかを比べる（読み取り専用・DBへは書き込まない）。
 *
 *   php artisan parts:ebay-category-compare
 *   php artisan parts:ebay-category-compare --models=sr400 --detail-limit=5
 *
 * ★ 6028（Parts & Accessories）は車の部品も含む親カテゴリで、
 *   10063（Motorcycle & Scooter Parts & Accessories）はバイク・スクーター専用。
 *   同じ車種を両方のカテゴリで引いて、受け取り件数・バイク以外で捨てた件数・
 *   最終的に取れた品番の数を並べて見る。
 *
 * ★ 「バイク以外のカテゴリ」の判定に使うのは config('ebay.motorcycle_category_id')（10063）で、
 *   検索カテゴリとは別。だから 6028 で引いた回も「何件が車の部品だったか」が数えられる。
 *
 * ★ APIの呼び出し数は 車種数 × カテゴリ数 ×（検索1 + 明細 detail-limit）。
 *   既定（5車種・2カテゴリ・明細10件）で約110回。実行前に見積りを出す。
 */
final class EbayCompareCategory extends Command
{
    protected $signature = 'parts:ebay-category-compare
        {--models= : 車種slug をカンマ区切りで（既定は下の DEFAULT_MODELS）}
        {--categories=6028,10063 : 比べるカテゴリIDをカンマ区切りで}
        {--search-limit=20 : 1カテゴリあたり検索で受け取る件数}
        {--detail-limit=10 : 1カテゴリあたり明細を取りに行く件数}
        {--show-categories : 見た出品のカテゴリの内訳も出す}
        {--mock : キーがあってもモックを使う}';

    protected $description = 'eBayの検索カテゴリ（6028 と 10063）で件数がどう変わるかを比べる（dry-run・書き込みなし）';

    /** 既定で比べる車種。別名表（config/ebay_model_aliases.php）にあるものを選ぶ。 */
    private const DEFAULT_MODELS = ['sr400', 'yzf-r25', 'rebel-250', 'super-cub-110', 'cross-cub-110'];

    public function handle(EbayPartSync $sync, EbayBrowseClient $client): int
    {
        $slugs = $this->slugs();
        $categories = $this->categories();

        if ($categories === []) {
            $this->error('--categories にカテゴリIDを1つ以上指定してください。');

            return self::FAILURE;
        }

        $searchLimit = max(1, (int) $this->option('search-limit'));
        $detailLimit = max(1, (int) $this->option('detail-limit'));

        // ★ collectModel は config から件数を読む。ここで差し替えて、
        //   車種・カテゴリの比較に使う件数を揃える（dry-run なので書き込みは起きない）。
        config([
            'ebay.sync.search_limit' => $searchLimit,
            'ebay.sync.detail_limit' => $detailLimit,
        ]);

        $source = $this->source($client);

        $this->line('取得元: '.$source->label().'  [dry-run・DBへは書き込みません]');
        $this->line('比べるカテゴリ: '.implode(' / ', $categories));
        $this->line('「バイクの部品」と認める親カテゴリ: '.(string) config('ebay.motorcycle_category_id', '10063'));
        $this->line('APIの呼び出し見積り: 約'.(count($slugs) * count($categories) * (1 + $detailLimit)).'回'
            .'（今日ここまで '.$source->callsToday().'回）');

        $check = $source->checkConnection();
        if (! $check['ok']) {
            $this->error('eBayに接続できません'.($check['status'] ? '（HTTP '.$check['status'].'）' : ''));
            $this->line('  理由: '.$check['message']);

            return self::FAILURE;
        }

        $models = BikeModel::with('manufacturer')->whereIn('slug', $slugs)->get()->keyBy('slug');

        foreach ($slugs as $slug) {
            if (! isset($models[$slug])) {
                $this->warn('車種が見つかりません: '.$slug);
            }
        }

        $callsAtStart = $source->callsToday();
        $summary = [];

        foreach ($slugs as $slug) {
            $model = $models[$slug] ?? null;
            if ($model === null) {
                continue;
            }

            $this->newLine();
            $this->info('■ '.($model->manufacturer->name ?? '').' '
                .($model->display_name ?: $model->name).'（slug: '.$model->slug.'）');

            $rows = [];

            foreach ($categories as $categoryId) {
                $result = $sync->collectModel($model, $source, false, $categoryId);

                if ($result['note'] !== null) {
                    $this->warn('  '.$result['note']);
                    break;
                }

                if (! $result['ok']) {
                    $this->error('  カテゴリ '.$categoryId.': eBayがエラーを返しました'
                        .(isset($result['error']['status']) ? '（HTTP '.$result['error']['status'].'）' : ''));
                    foreach ($result['error']['errors'] ?? [] as $message) {
                        $this->line('    '.$message);
                    }

                    continue;
                }

                $dropped = $result['dropped'];
                $otherReasons = array_sum($dropped) - $dropped['other_category'];

                $rows[] = [
                    $categoryId,
                    $result['total'] ?? '-',
                    $result['searched'],
                    $result['inspected'],
                    $dropped['other_category'],
                    $otherReasons,
                    $result['skipped_no_part_number'],
                    count($result['parts']),
                ];

                $summary[$slug][$categoryId] = [
                    'parts' => count($result['parts']),
                    'other_category' => $dropped['other_category'],
                    'inspected' => $result['inspected'],
                ];

                if ($this->option('show-categories') && $result['categories'] !== []) {
                    arsort($result['categories']);
                    $this->line('  ［カテゴリ '.$categoryId.'］見た出品のカテゴリ:');
                    foreach ($result['categories'] as $label => $count) {
                        $this->line('    '.$count.'件  '.$label);
                    }
                }
            }

            if ($rows !== []) {
                $this->table(
                    ['カテゴリ', 'eBayの総件数', '受け取り', '明細確認', 'バイク以外', 'その他の理由で捨てた', '品番なし', '取れた品番'],
                    $rows,
                );
            }
        }

        $this->printSummary($summary, $categories);

        $this->newLine();
        $this->info('API呼び出し: '.max(0, $source->callsToday() - $callsAtStart).'回');
        $this->warn('dry-run です。DBは何も変えていません。');

        return self::SUCCESS;
    }

    /**
     * 車種ごとの差分（品番の数がカテゴリでどう変わったか）。
     *
     * @param  array<string, array<string, array{parts: int, other_category: int, inspected: int}>>  $summary
     * @param  array<int, string>  $categories
     */
    private function printSummary(array $summary, array $categories): void
    {
        if ($summary === [] || count($categories) < 2) {
            return;
        }

        $first = $categories[0];
        $last = $categories[count($categories) - 1];

        $rows = [];
        foreach ($summary as $slug => $byCategory) {
            $a = $byCategory[$first] ?? null;
            $b = $byCategory[$last] ?? null;
            if ($a === null || $b === null) {
                continue;
            }

            $diff = $b['parts'] - $a['parts'];

            $rows[] = [
                $slug,
                $a['parts'],
                $b['parts'],
                ($diff > 0 ? '+' : '').$diff,
                $a['other_category'].' → '.$b['other_category'],
            ];
        }

        if ($rows === []) {
            return;
        }

        $this->newLine();
        $this->info('==== まとめ（'.$first.' → '.$last.'）====');
        $this->table(
            ['車種', $first.' の品番', $last.' の品番', '差', 'バイク以外で捨てた件数'],
            $rows,
        );
        $this->line('※ 「バイク以外で捨てた件数」が '.$first.' で多く '.$last.' で0に近いほど、');
        $this->line('   '.$last.' に絞ることで車の部品が検索の段階で落ちているということです。');
    }

    /** @return array<int, string> */
    private function slugs(): array
    {
        $given = collect(explode(',', (string) $this->option('models')))
            ->map(fn (string $s) => trim($s))->filter()->values()->all();

        return $given !== [] ? $given : self::DEFAULT_MODELS;
    }

    /** @return array<int, string> */
    private function categories(): array
    {
        return collect(explode(',', (string) $this->option('categories')))
            ->map(fn (string $s) => trim($s))->filter()->unique()->values()->all();
    }

    private function source(EbayBrowseClient $client): BrowseSource
    {
        if ($this->option('mock') || ! $client->hasCredentials()) {
            return new EbayMockSource;
        }

        return $client;
    }
}
