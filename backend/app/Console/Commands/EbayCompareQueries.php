<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Services\Parts\Ebay\BrowseSource;
use App\Services\Parts\Ebay\EbayBrowseClient;
use App\Services\Parts\Ebay\EbayMockSource;
use App\Services\Parts\EbayPartClassifier;
use App\Services\Parts\EbayPartSync;
use Illuminate\Console\Command;

/**
 * 純正狙いの検索語（OEM / Genuine）を足すと純正品番が増えるかを比べる（dry-run のみ）。
 *
 *   php artisan parts:ebay-query-compare
 *   php artisan parts:ebay-query-compare --models=monkey-125,grom --detail-limit=20
 *
 * ★ 1車種につき2回集める（純正狙いあり／なし）。
 *   呼び出し数は 車種数 ×（1+3 検索 + 明細×2）。既定（2車種・明細20）で約88回。
 * ★ 書き込みはしない。品番の分類（純正／社外）ごとの数を並べて出す。
 */
final class EbayCompareQueries extends Command
{
    protected $signature = 'parts:ebay-query-compare
        {--models= : 車種slug をカンマ区切りで（既定は下の DEFAULT_MODELS）}
        {--search-limit=50 : 1検索で受け取る件数}
        {--detail-limit=20 : 明細を取りに行く件数}
        {--mock : キーがあってもモックを使う}';

    protected $description = '純正狙いの検索語（OEM / Genuine）で純正品番が増えるかを比べる（dry-run・書き込みなし）';

    /** 既定で比べる車種 */
    private const DEFAULT_MODELS = ['monkey-125', 'grom'];

    public function handle(EbayPartSync $sync, EbayBrowseClient $client): int
    {
        $slugs = collect(explode(',', (string) $this->option('models')))
            ->map(fn (string $s) => trim($s))->filter()->values()->all();
        $slugs = $slugs !== [] ? $slugs : self::DEFAULT_MODELS;

        $searchLimit = max(1, (int) $this->option('search-limit'));
        $detailLimit = max(1, (int) $this->option('detail-limit'));

        // ★ collectModel は config から件数を読む。比較の条件を揃えるため差し替える
        config([
            'ebay.sync.search_limit' => $searchLimit,
            'ebay.sync.detail_limit' => $detailLimit,
        ]);

        $source = $this->source($client);

        $this->line('取得元: '.$source->label().'  [dry-run・DBへは書き込みません]');
        $this->line('純正狙いの検索語: '.implode(' / ', (array) config('ebay.oem_query_templates', [])));
        $this->line('APIの呼び出し見積り: 約'.(count($slugs) * (4 + $detailLimit * 2)).'回'
            .'（今日ここまで '.$source->callsToday().'回）');

        $check = $source->checkConnection();
        if (! $check['ok']) {
            $this->error('eBayに接続できません'.($check['status'] ? '（HTTP '.$check['status'].'）' : ''));
            $this->line('  理由: '.$check['message']);

            return self::FAILURE;
        }

        $models = BikeModel::with('manufacturer')->whereIn('slug', $slugs)->get()->keyBy('slug');
        $callsAtStart = $source->callsToday();
        $summary = [];

        foreach ($slugs as $slug) {
            $model = $models[$slug] ?? null;
            if ($model === null) {
                $this->warn('車種が見つかりません: '.$slug);

                continue;
            }

            $this->newLine();
            $this->info('■ '.($model->manufacturer->name ?? '').' '
                .($model->display_name ?: $model->name).'（slug: '.$model->slug.'）');

            $rows = [];

            foreach ([false => '「parts」だけ', true => '純正狙いも足す'] as $withOem => $label) {
                $result = $sync->collectModel($model, $source, false, null, (bool) $withOem);

                if ($result['note'] !== null) {
                    $this->warn('  '.$result['note']);
                    break;
                }

                if (! $result['ok']) {
                    $this->error('  '.$label.': eBayがエラーを返しました');
                    foreach ($result['error']['errors'] ?? [] as $message) {
                        $this->line('    '.$message);
                    }

                    continue;
                }

                $byCategory = $this->countByCategory($result['parts']);

                $rows[] = [
                    $label,
                    count($result['queries']),
                    $result['searched'],
                    $result['inspected'],
                    count($result['parts']),
                    $byCategory[EbayPartClassifier::GENUINE] ?? 0,
                    $byCategory[EbayPartClassifier::GENUINE_FORMAT] ?? 0,
                    $byCategory[EbayPartClassifier::AFTERMARKET] ?? 0,
                ];

                $summary[$slug][(bool) $withOem] = [
                    'parts' => count($result['parts']),
                    'genuine' => ($byCategory[EbayPartClassifier::GENUINE] ?? 0)
                        + ($byCategory[EbayPartClassifier::GENUINE_FORMAT] ?? 0),
                ];

                // 検索語ごとに、新しく増えた出品の数
                if ((bool) $withOem) {
                    foreach ($result['queries'] as $queryText => $added) {
                        $this->line('    「'.$queryText.'」→ 新しく '.$added.'件');
                    }
                }
            }

            if ($rows !== []) {
                $this->table(
                    ['検索語', '検索回数', '受け取り', '明細確認', '品番', '純正', '純正品番（ブランド不明）', '社外'],
                    $rows,
                );
            }
        }

        $this->printSummary($summary);

        $this->newLine();
        $this->info('API呼び出し: '.max(0, $source->callsToday() - $callsAtStart).'回');
        $this->warn('dry-run です。DBは何も変えていません。');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, array<int, array{parts: int, genuine: int}>>  $summary
     */
    private function printSummary(array $summary): void
    {
        $rows = [];

        foreach ($summary as $slug => $byMode) {
            if (! isset($byMode[0], $byMode[1])) {
                continue;
            }

            $diff = $byMode[1]['genuine'] - $byMode[0]['genuine'];

            $rows[] = [
                $slug,
                $byMode[0]['genuine'],
                $byMode[1]['genuine'],
                ($diff > 0 ? '+' : '').$diff,
                $byMode[0]['parts'].' → '.$byMode[1]['parts'],
            ];
        }

        if ($rows === []) {
            return;
        }

        $this->newLine();
        $this->info('==== まとめ（純正品番＝純正＋ブランド不明）====');
        $this->table(['車種', '「parts」だけ', '純正狙いも足す', '差', '品番ぜんぶ'], $rows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $parts
     * @return array<string, int>
     */
    private function countByCategory(array $parts): array
    {
        $out = [];
        foreach ($parts as $part) {
            $category = (string) ($part['category'] ?? '');
            $out[$category] = ($out[$category] ?? 0) + 1;
        }

        return $out;
    }

    private function source(EbayBrowseClient $client): BrowseSource
    {
        if ($this->option('mock') || ! $client->hasCredentials()) {
            return new EbayMockSource;
        }

        return $client;
    }
}
