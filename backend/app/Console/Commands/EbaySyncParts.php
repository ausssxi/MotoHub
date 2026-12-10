<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Parts\Ebay\BrowseSource;
use App\Services\Parts\Ebay\EbayBrowseClient;
use App\Services\Parts\Ebay\EbayMockSource;
use App\Services\Parts\EbayPartSync;
use Illuminate\Console\Command;

/**
 * eBayの品番を集める／見直す。
 *
 *   php artisan parts:ebay-sync --collect           … 1晩ぶんの車種を集める（既定 dry-run）
 *   php artisan parts:ebay-sync --refresh --apply   … 出品の生死を見直し、終わったものを消す
 *
 * ★ --apply は config('ebay.apply_enabled')（.env の EBAY_APPLY_ENABLED）が true のときだけ効く。
 *   false のあいだは dry-run として素通りする（スケジュールから叩いてもエラーにしない）。
 * ★ refresh は規約対応の要。eBay API License Agreement 8.1(b)(1)（公開されなくなったものは削除）と
 *   8.1(c)（6時間以上古くしない）を守るために、collect と対で回す。
 */
final class EbaySyncParts extends Command
{
    protected $signature = 'parts:ebay-sync
        {--collect : 品番を集める}
        {--refresh : 出品の生死を見直し、終わった品番を消す}
        {--models= : 車種slug をカンマ区切りで（指定するとその車種だけ集める）}
        {--limit= : collect=車種数 / refresh=見直す出品数}
        {--apply : 実際に書き込む（EBAY_APPLY_ENABLED=true のときだけ）}
        {--mock : キーがあってもモックを使う}';

    protected $description = 'eBayの品番を集める／見直す（既定 dry-run）';

    public function handle(EbayPartSync $sync, EbayBrowseClient $client): int
    {
        $collect = (bool) $this->option('collect');
        $refresh = (bool) $this->option('refresh');

        if (! $collect && ! $refresh) {
            $this->error('--collect か --refresh のどちらかを付けてください。');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        if ($apply && ! $sync->applyEnabled()) {
            // ★ エラーにしない。スケジュールから毎晩叩かれるため、dry-run として素通りさせる
            $this->warn('EBAY_APPLY_ENABLED が false なので dry-run で動かします（書き込みません）。');
            $apply = false;
        }

        $source = $this->source($client);
        $this->line('取得元: '.$source->label().($apply ? '  [実行]' : '  [dry-run]'));

        $check = $source->checkConnection();
        if (! $check['ok']) {
            $this->error('eBayに接続できません'.($check['status'] ? '（HTTP '.$check['status'].'）' : ''));
            $this->line('  理由: '.$check['message']);

            return self::FAILURE;
        }

        if ($collect) {
            $this->runCollect($sync, $source, $apply);
        }

        if ($refresh) {
            $this->runRefresh($sync, $source, $apply);
        }

        if (! $apply) {
            $this->newLine();
            $this->warn('dry-run です。DBは何も変えていません。');
        }

        return self::SUCCESS;
    }

    private function runCollect(EbayPartSync $sync, BrowseSource $source, bool $apply): void
    {
        $slugs = collect(explode(',', (string) $this->option('models')))
            ->map(fn (string $s) => trim($s))->filter()->values()->all();

        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;

        $result = $sync->collect($source, $apply, $limit, $slugs);

        foreach ($result['per_model'] as $model) {
            $this->newLine();
            $this->info('■ '.($model['model']->manufacturer->name ?? '').' '
                .($model['model']->display_name ?: $model['model']->name).'（slug: '.$model['model']->slug.'）');
            if ($model['note'] !== null) {
                $this->warn('  '.$model['note']);

                continue;
            }

            $this->line('  送信: '.json_encode($model['params'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            // 検索語ごとに、新しく増えた出品の数（純正狙いの効き具合）
            if (count($model['queries'] ?? []) > 1) {
                foreach ($model['queries'] as $queryText => $added) {
                    $this->line('    「'.$queryText.'」→ 新しく '.$added.'件');
                }
            }

            if ($model['retried_without_compatibility']) {
                $this->warn('  適合（Year/Make/Model）付きでは取れなかったので、適合を外して引き直しました。');
            } elseif ($model['compatibility_skipped']) {
                $this->line('  ※ このカテゴリは適合（fitment）に対応していないため、適合フィルタは付けていません。');
            }

            foreach ($model['warnings'] as $warning) {
                $this->warn('  warning: '.trim(($warning['message'] ?? '').' '.($warning['longMessage'] ?? '')));
            }

            if (! $model['ok']) {
                $this->error('  eBayがエラーを返しました'.(isset($model['error']['status']) ? '（HTTP '.$model['error']['status'].'）' : '').'。');
                foreach ($model['error']['errors'] ?? ['内容を取得できませんでした。'] as $message) {
                    $this->line('    '.$message);
                }

                continue;
            }

            $this->line('  eBayの総件数(total): '.($model['total'] ?? '-')
                .' / 受け取り '.$model['searched'].'件 → 明細 '.$model['inspected'].'件を確認'
                .'（品番なし '.$model['skipped_no_part_number'].'件）');
            $this->line('  捨てた出品: バイク以外のカテゴリ '.$model['dropped']['other_category'].'件'
                .' / 車種名なし '.$model['dropped']['no_model_name'].'件'
                .' / 排気量ちがい '.$model['dropped']['other_displacement'].'件'
                .' / 別の型式 '.$model['dropped']['other_generation'].'件'
                .' / 年式ちがい '.$model['dropped']['other_years'].'件'
                .' / まとめ売り '.$model['dropped']['bundle'].'件'
                .' / 車種名が多すぎ '.$model['dropped']['too_many_models'].'件'
                .' / 別メーカーの品番 '.$model['dropped']['foreign_maker'].'件'
                .' / パーツコードが別世代 '.($model['dropped']['other_part_code'] ?? 0).'件');

            if ($model['parts'] === []) {
                $this->warn('  品番は取れませんでした。');

                continue;
            }

            $this->table(
                ['品番', 'ブランド', '分類', '出どころ', '出品数'],
                array_map(fn (array $p) => [$p['mpn_raw'], $p['brand'] ?? '-', $p['category'], $p['source'], $p['live_count']],
                    array_slice($model['parts'], 0, 15)),
            );
        }

        $this->newLine();
        $this->info('collect: 車種 '.$result['models'].' / 新しい品番 '.$result['new_parts']
            .' / API呼び出し '.$result['api_calls'].'回');

        if ($result['stopped_by_budget']) {
            $this->warn('1日のAPI呼び出し上限に達したので、残りは翌日に回します。');
        }
    }

    private function runRefresh(EbayPartSync $sync, BrowseSource $source, bool $apply): void
    {
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;

        $result = $sync->refresh($source, $apply, $limit);

        $this->newLine();
        $this->info('refresh: 6時間以上古い出品 '.$result['stale'].'件 → '.$result['checked'].'件を確認'
            .' / 終了していた出品 '.$result['ended_sources'].'件'
            .' / 消えた品番 '.$result['removed_parts'].'件'
            .' / API呼び出し '.$result['api_calls'].'回');

        if ($result['stopped_by_budget']) {
            $this->warn('1日のAPI呼び出し上限に達したので、残りは次回に回します。');
        }
    }

    private function source(EbayBrowseClient $client): BrowseSource
    {
        if ($this->option('mock') || ! $client->hasCredentials()) {
            return new EbayMockSource;
        }

        return $client;
    }
}
