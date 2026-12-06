<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Models\EbayPart;
use Illuminate\Console\Command;

/**
 * 集めた品番を見る（読むだけ）。
 *
 *   php artisan parts:ebay-candidates --model=sr400
 */
final class EbayListCandidates extends Command
{
    protected $signature = 'parts:ebay-candidates
        {--model= : 車種slug}
        {--genuine-only : 純正だけ}
        {--multi-only : 異なる出品3件以上で出ているものだけ}
        {--hidden : 管理画面で隠した品番も出す}';

    protected $description = 'eBay由来の品番を一覧する（品番・ブランド・出品数・最終確認）';

    public function handle(): int
    {
        $slug = trim((string) $this->option('model'));
        if ($slug === '') {
            $this->error('--model= で車種slug を指定してください。');

            return self::FAILURE;
        }

        $model = BikeModel::with('manufacturer')->where('slug', $slug)->first();
        if ($model === null) {
            $this->error('見つからない車種slug: '.$slug);

            return self::FAILURE;
        }

        $threshold = (int) config('ebay.multi_threshold', 3);

        $parts = EbayPart::with(['sources' => fn ($q) => $q->where('is_live', true)->orderByDesc('checked_at')])
            ->where('bike_model_id', $model->id)
            ->when(! $this->option('hidden'), fn ($q) => $q->where('is_hidden', false))
            ->when($this->option('genuine-only'), fn ($q) => $q->where('category', 'genuine'))
            ->when($this->option('multi-only'), fn ($q) => $q->where('live_count', '>=', $threshold))
            ->orderByDesc('live_count')
            ->orderBy('mpn_raw')
            ->get();

        $this->info('■ '.($model->manufacturer->name ?? '').' '.($model->display_name ?: $model->name));

        if ($parts->isEmpty()) {
            $this->warn('品番はまだありません（parts:ebay-sync --collect --apply で集めます）。');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', '品番', 'ブランド', '分類', '出どころ', '出品数', '判定', '最終確認', '表示'],
            $parts->map(fn (EbayPart $p) => [
                $p->id,
                $p->mpn_raw,
                $p->brand ?? '-',
                $p->category,
                $p->source,
                $p->live_count,
                $p->confidence(),
                $p->sources->first()?->checked_at?->format('Y-m-d H:i') ?? '-',
                $p->is_hidden ? '非表示' : ($p->freshSources()->exists() ? '表示中' : '（6時間超で非表示）'),
            ])->all(),
        );

        $this->line('※ eBayの出品から自動で集めた品番です。MotoHubは適合を確認していません。');

        return self::SUCCESS;
    }
}
