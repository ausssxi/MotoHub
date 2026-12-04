<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\EbayPartCandidate;
use App\Models\ModelPart;
use App\Services\Parts\EbayCandidateCollector;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * 内田が確認した候補を model_parts に昇格させる（＝表示に出す）。
 *
 * ★ 自動では絶対に入れない。このコマンドを人が打ったときだけ。
 * ★ 既定は dry-run。--apply で書き込む。
 * ★ --apply は config('ebay.apply_enabled') が true のときだけ通る（ステップ0の規約確認まで無効）。
 * ★ 部品名・系統は候補に入っていない（eBayから作らない）。打つ人が渡す。
 *
 *   php artisan parts:promote-candidate 12 --verified-by=uchida --system=carburetor \
 *     --name-ja=フロートバルブ --maker=スズキ --source-1="パーツリスト p.12" --apply
 */
final class EbayPromoteCandidate extends Command
{
    protected $signature = 'parts:promote-candidate
        {id : ebay_part_candidates.id}
        {--verified-by= : 確認した人（例 uchida）}
        {--system= : config/parts_systems.php のキー（carburetor / engine ...）}
        {--name-ja= : 部品名（フロートバルブ 等）}
        {--maker= : メーカー表記（スズキ / ミクニ 等）。省略時は候補のブランド}
        {--kind= : oem / aftermarket / standard。省略時は候補の判定}
        {--quantity=1 : 1台あたりの必要数}
        {--source-1= : 出典1（パーツリスト p.12 など）}
        {--source-2= : 出典2}
        {--dry-run : 表示するだけ（既定）}
        {--apply : 実際に model_parts へ書き込む}';

    protected $description = '確認した eBay 候補を model_parts へ昇格させる（既定 dry-run）';

    public function handle(EbayCandidateCollector $collector): int
    {
        $apply = (bool) $this->option('apply');

        if ($apply && ! $collector->applyEnabled()) {
            $this->error('--apply は無効です。eBayの規約確認（ステップ0）が済むまで昇格できません。');

            return self::FAILURE;
        }

        $candidate = EbayPartCandidate::with('bikeModel.manufacturer')->find((int) $this->argument('id'));
        if ($candidate === null) {
            $this->error('候補が見つかりません: '.$this->argument('id'));

            return self::FAILURE;
        }

        $verifiedBy = trim((string) $this->option('verified-by'));
        $system = trim((string) $this->option('system'));
        $nameJa = trim((string) $this->option('name-ja'));

        // ★ eBayの出品から部品名・系統を作らない。確認した人が渡すものだけを使う
        foreach (['--verified-by' => $verifiedBy, '--system' => $system, '--name-ja' => $nameJa] as $option => $value) {
            if ($value === '') {
                $this->error($option.' は必須です（確認した人が自分で入れる項目です）。');

                return self::FAILURE;
            }
        }

        if (! array_key_exists($system, (array) config('parts_systems', []))) {
            $this->error('config/parts_systems.php に無い系統です: '.$system);

            return self::FAILURE;
        }

        $attributes = [
            'bike_model_id' => $candidate->bike_model_id,
            'system' => $system,
            'name_ja' => $nameJa,
            'maker' => trim((string) ($this->option('maker') ?: $candidate->brand ?? '')),
            'kind' => trim((string) ($this->option('kind') ?: $candidate->kind)),
            'part_number' => $candidate->part_number,
            'part_number_normalized' => ModelPart::normalizePartNumber($candidate->part_number),
            'quantity' => max(1, (int) $this->option('quantity')),
            'frame_code' => '',
            'year_range' => trim(($candidate->year_from ?? '').'-'.($candidate->year_to ?? ''), '-'),
            'source_1_name' => trim((string) $this->option('source-1')) ?: null,
            'source_2_name' => trim((string) $this->option('source-2')) ?: null,
            'verified_at' => Carbon::today(),
            'verified_by' => $verifiedBy,
        ];

        $this->info('■ 昇格する内容'.($apply ? '  [実行]' : '  [dry-run]'));
        $this->table(['項目', '値'], collect($attributes)->map(fn ($v, $k) => [$k, is_null($v) ? '-' : (string) $v])->values()->all());

        if ($attributes['maker'] === '') {
            $this->error('--maker が決まりません（候補にブランドが無いので、自分で指定してください）。');

            return self::FAILURE;
        }

        if (! $apply) {
            $this->warn('dry-run です。書き込んでいません。実行するには --apply を付けてください。');

            return self::SUCCESS;
        }

        $part = ModelPart::updateOrCreate(
            [
                'bike_model_id' => $attributes['bike_model_id'],
                'part_number_normalized' => $attributes['part_number_normalized'],
                'frame_code' => $attributes['frame_code'],
                'year_range' => $attributes['year_range'],
            ],
            $attributes,
        );

        $this->info('model_parts #'.$part->id.' に昇格しました。');

        return self::SUCCESS;
    }
}
