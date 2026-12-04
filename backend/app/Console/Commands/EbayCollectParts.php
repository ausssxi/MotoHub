<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Services\Parts\Ebay\BrowseSource;
use App\Services\Parts\Ebay\EbayBrowseClient;
use App\Services\Parts\Ebay\EbayMockSource;
use App\Services\Parts\EbayCandidateCollector;
use Illuminate\Console\Command;

/**
 * eBay Browse API から品番の候補を集める。
 *
 * ★ 既定は dry-run。表示するだけで、DBは1行も変わらない。
 * ★ --apply は config('ebay.apply_enabled') が true のときだけ通る。
 *   eBayの規約で「何を・どれだけの期間 保存してよいか」を一次情報で確認する（ステップ0）までは
 *   false のままにしておくこと。
 * ★ キーが無ければモックで動く（取得口を差し替えるだけで、処理は同じ経路を通る）。
 *
 *   php artisan parts:ebay-collect --models=gt750 --dry-run
 */
final class EbayCollectParts extends Command
{
    protected $signature = 'parts:ebay-collect
        {--models= : 車種slug をカンマ区切りで（例 gt750,cb750four）}
        {--limit=5 : 1車種あたり明細を見る出品の上限}
        {--dry-run : 表示するだけ（既定）}
        {--apply : DBに書き込む（規約確認が済むまで無効）}
        {--mock : キーがあってもモックを使う}';

    protected $description = 'eBay Browse API から純正品番の候補を集める（既定 dry-run）';

    public function handle(EbayCandidateCollector $collector, EbayBrowseClient $client): int
    {
        $apply = (bool) $this->option('apply');

        if ($apply && ! $collector->applyEnabled()) {
            $this->error('--apply は無効です。');
            $this->line('  eBayの規約で「何を・どれだけの期間 保存してよいか」を一次情報で確認してから、');
            $this->line('  .env に EBAY_APPLY_ENABLED=true を置いてください（docs/parts-ebay-collector-instructions.md ステップ0）。');

            return self::FAILURE;
        }

        $models = $this->models();
        if ($models->isEmpty()) {
            $this->error('--models= で車種slug を指定してください（例 --models=gt750）。');

            return self::FAILURE;
        }

        $source = $this->source($client);
        $this->line('取得元: '.$source->label().($apply ? '  [実行]' : '  [dry-run]'));

        if (! $source->isLive()) {
            $this->warn('キーが無い（または --mock）ので、モックの応答で動かしています。');
        }

        // 明細を見る件数は、暴発しないようオプションで上書きする
        config(['ebay.detail_limit' => max(1, (int) $this->option('limit'))]);

        foreach ($models as $model) {
            $this->newLine();
            $this->info('■ '.($model->manufacturer->name ?? '').' '.($model->display_name ?: $model->name).'（slug: '.$model->slug.'）');

            $result = $collector->collect($model, $source, $apply);

            $this->line('  検索語: '.$result['query']);
            $this->line('  出品 '.$result['searched'].'件ヒット → 明細 '.$result['inspected'].'件を確認'
                .'（品番なし '.$result['skipped_no_part_number'].'件）');

            if ($result['candidates'] === []) {
                $this->warn('  品番の候補は取れませんでした。');

                continue;
            }

            $this->table(
                ['品番', 'ブランド', '種別', '出どころ', '出品数', '判定'],
                array_map(fn (array $c) => [
                    $c['part_number'],
                    $c['brand'] ?? '-',
                    $c['kind'],
                    $c['source_field'],
                    $c['evidence_count'],
                    $c['confidence'],
                ], $result['candidates']),
            );

            if ($result['applied']) {
                $this->info('  DBに保存しました。');
            }
        }

        if (! $apply) {
            $this->newLine();
            $this->warn('dry-run です。DBは何も変えていません（書き込むには規約確認とEBAY_APPLY_ENABLED=trueが必要）。');
        } else {
            $purged = $collector->purgeExpiredEvidence();
            $this->line('期限切れの根拠（item_id）を '.$purged.' 件消しました。');
        }

        return self::SUCCESS;
    }

    /** @return \Illuminate\Support\Collection<int, BikeModel> */
    private function models(): \Illuminate\Support\Collection
    {
        $slugs = collect(explode(',', (string) $this->option('models')))
            ->map(fn (string $s) => trim($s))
            ->filter()
            ->values();

        if ($slugs->isEmpty()) {
            return collect();
        }

        $models = BikeModel::with('manufacturer')->whereIn('slug', $slugs)->get();

        foreach ($slugs as $slug) {
            if (! $models->contains(fn (BikeModel $m) => $m->slug === $slug)) {
                $this->warn('見つからない車種slug: '.$slug);
            }
        }

        return $models;
    }

    private function source(EbayBrowseClient $client): BrowseSource
    {
        if ($this->option('mock') || ! $client->hasCredentials()) {
            return new EbayMockSource;
        }

        return $client;
    }
}
