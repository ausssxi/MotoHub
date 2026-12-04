<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Models\EbayPartCandidate;
use Illuminate\Console\Command;

/**
 * 集めた候補を見る（読むだけ）。
 *
 *   php artisan parts:ebay-candidates --model=gt750
 */
final class EbayListCandidates extends Command
{
    protected $signature = 'parts:ebay-candidates
        {--model= : 車種slug}
        {--oem-only : 純正候補（oem）だけ}
        {--multi-only : 異なる出品3件以上で出たものだけ}';

    protected $description = 'eBay由来の品番候補を一覧する（品番・ブランド・年式・件数）';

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

        $candidates = EbayPartCandidate::where('bike_model_id', $model->id)
            ->when($this->option('oem-only'), fn ($q) => $q->where('kind', 'oem'))
            ->when($this->option('multi-only'), fn ($q) => $q->where('evidence_count', '>=', $threshold))
            ->orderByDesc('evidence_count')
            ->orderBy('part_number')
            ->get();

        $this->info('■ '.($model->manufacturer->name ?? '').' '.($model->display_name ?: $model->name));

        if ($candidates->isEmpty()) {
            $this->warn('候補はまだありません（parts:ebay-collect は既定 dry-run で、保存しません）。');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', '品番', 'ブランド', '種別', '年式', '出どころ', '出品数', '判定', '最終確認'],
            $candidates->map(fn (EbayPartCandidate $c) => [
                $c->id,
                $c->part_number,
                $c->brand ?? '-',
                $c->kind,
                trim(($c->year_from ?? '').'〜'.($c->year_to ?? ''), '〜') ?: '-',
                $c->source_field,
                $c->evidence_count,
                $c->confidence(),
                $c->last_seen_at?->format('Y-m-d H:i') ?? '-',
            ])->all(),
        );

        $this->line('※ ここに出るのは候補です。確認したものだけ parts:promote-candidate で model_parts へ移します。');

        return self::SUCCESS;
    }
}
