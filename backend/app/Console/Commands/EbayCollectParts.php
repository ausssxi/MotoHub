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
 * 1車種ぶんを見るだけのコマンド（切り分け用）。書き込みは一切しない。
 *
 *   php artisan parts:ebay-collect --models=sr400 --limit=5
 *
 * ★ 保存するのは parts:ebay-sync --collect --apply のほう。こちらは常に dry-run。
 *   検索語・送信パラメータ・eBayの total / warnings / エラーをそのまま出すので、
 *   「取れない」ときの原因切り分けに使う。
 */
final class EbayCollectParts extends Command
{
    protected $signature = 'parts:ebay-collect
        {--models= : 車種slug をカンマ区切りで（例 sr400,gt750）}
        {--limit=5 : 1車種あたり明細を見る出品の上限}
        {--no-category : カテゴリで絞らずに検索する（0件のときの切り分け用）}
        {--mock : キーがあってもモックを使う}';

    protected $description = 'eBayの品番を1車種ぶん見る（常に dry-run。保存は parts:ebay-sync）';

    public function handle(EbayPartSync $sync, EbayBrowseClient $client): int
    {
        $slugs = collect(explode(',', (string) $this->option('models')))
            ->map(fn (string $s) => trim($s))->filter()->values();

        if ($slugs->isEmpty()) {
            $this->error('--models= で車種slug を指定してください（例 --models=sr400）。');

            return self::FAILURE;
        }

        $source = $this->source($client);
        $this->line('取得元: '.$source->label().'  [dry-run]');

        if (! $source->isLive()) {
            $this->warn('キーが無い（または --mock）ので、モックの応答で動かしています。');
        }

        // ★ 認証を先に確かめる。ここを飛ばすと、認証が通っていないだけなのに
        //   「出品0件」と見えてしまう（実際に 2026-12-05 にそう誤解した）。
        $check = $source->checkConnection();
        if (! $check['ok']) {
            $this->error('eBayに接続できません'.($check['status'] ? '（HTTP '.$check['status'].'）' : ''));
            $this->line('  理由: '.$check['message']);

            if (str_contains($check['message'], 'invalid_client')) {
                $this->line('  → .env の EBAY_CLIENT_ID（App ID）と EBAY_CLIENT_SECRET（Cert ID）を確認してください。');
                $this->line('    Cert ID は「PRD-…」の形です。UUID（8-4-4-4-12）は Dev ID なので、ここには入りません。');
            }

            return self::FAILURE;
        }

        if ($source->isLive()) {
            $this->info('認証OK（アプリトークンを取得できました）');
        }

        config(['ebay.sync.detail_limit' => max(1, (int) $this->option('limit'))]);

        if ($this->option('no-category')) {
            config(['ebay.category_id' => null]);
            $this->warn('カテゴリ指定を外して検索します（部品以外も混ざります）。');
        }

        foreach (BikeModel::with('manufacturer')->whereIn('slug', $slugs)->get() as $model) {
            $this->newLine();
            $this->info('■ '.($model->manufacturer->name ?? '').' '.($model->display_name ?: $model->name).'（slug: '.$model->slug.'）');

            $result = $sync->collectModel($model, $source, false);

            $this->line('  送信: '.json_encode($result['params'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            if ($result['retried_without_compatibility']) {
                $this->warn('  適合（Year/Make/Model）付きでは取れなかったので、適合を外して引き直しました。');
            } elseif ($result['compatibility_skipped']) {
                $this->line('  ※ このカテゴリは適合（fitment）に対応していないため、適合フィルタは付けていません。');
            }

            foreach ($result['warnings'] as $warning) {
                $this->warn('  warning: '.trim(($warning['message'] ?? '').' '.($warning['longMessage'] ?? '')));
            }

            if (! $result['ok']) {
                $this->error('  eBayがエラーを返しました'.(isset($result['error']['status']) ? '（HTTP '.$result['error']['status'].'）' : '').'。');
                foreach ($result['error']['errors'] ?? ['内容を取得できませんでした（通信エラーの可能性）。'] as $message) {
                    $this->line('    '.$message);
                }

                continue;
            }

            $this->line('  eBayの総件数(total): '.($result['total'] ?? '-')
                .' / 受け取り '.$result['searched'].'件 → 明細 '.$result['inspected'].'件を確認'
                .'（品番なし '.$result['skipped_no_part_number'].'件）');

            if ($result['parts'] === []) {
                $this->warn($result['searched'] === 0
                    ? '  この条件では出品が0件でした（APIは通っています）。--no-category を付けるか、検索語を見直してください。'
                    : '  出品はありましたが、品番は取れませんでした。');

                continue;
            }

            $this->table(
                ['品番', 'ブランド', '分類', '出どころ', '出品数'],
                array_map(fn (array $p) => [$p['mpn_raw'], $p['brand'] ?? '-', $p['category'], $p['source'], $p['live_count']], $result['parts']),
            );
        }

        $this->newLine();
        $this->warn('このコマンドは常に dry-run です（保存は parts:ebay-sync --collect --apply）。');

        return self::SUCCESS;
    }

    private function source(EbayBrowseClient $client): BrowseSource
    {
        if ($this->option('mock') || ! $client->hasCredentials()) {
            return new EbayMockSource;
        }

        return $client;
    }
}
