<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\EbayPart;
use App\Services\Parts\EbayPartClassifier;
use App\Services\Parts\EbayPartExtractor;
use Illuminate\Console\Command;

/**
 * 既にDBにある品番を、いまの取り込み規則で見直す。
 *
 *   php artisan parts:ebay-recheck            … 何が消えるかを見るだけ（既定 dry-run）
 *   php artisan parts:ebay-recheck --apply    … 実際に消して、分類を付け直す
 *
 * ★ eBayのAPIは一切叩かない。保存してある出品のタイトルだけで判断する。
 * ★ 消す条件は収集時と同じ：
 *     1. 別名表に無い車種のもの（その車種のものか判断できない）
 *     2. どの出品のタイトルにも車種名が出てこない品番
 *     3. 別の車種名・型式が並びすぎている出品しか根拠が無い品番
 *     4. その車種のメーカーと違うメーカーだけが使う形の品番
 */
final class EbayRecheckParts extends Command
{
    protected $signature = 'parts:ebay-recheck
        {--apply : 実際に消して分類を付け直す（既定は dry-run）}
        {--show=20 : 消える品番を何件まで出すか}';

    protected $description = '既存のeBay品番を、いまの取り込み規則で見直す（既定 dry-run）';

    public function handle(EbayPartClassifier $classifier, EbayPartExtractor $extractor): int
    {
        $apply = (bool) $this->option('apply');

        $parts = EbayPart::with(['bikeModel.manufacturer', 'sources'])->get();

        $this->info('見直し前: 品番 '.$parts->count().'件 / 車種 '.$parts->pluck('bike_model_id')->unique()->count().'件');

        $remove = [];
        $withFrameCode = 0;
        $recategorized = 0;
        $byCategory = [];

        foreach ($parts as $part) {
            $model = $part->bikeModel;
            $makerSlug = $model?->manufacturer?->slug;
            $aliases = $model ? $classifier->aliases($model) : [];

            // 1. 別名表に無い車種（＝判断できないので持たない）
            if ($aliases === []) {
                $remove[] = [$part, '別名表に無い車種'];

                continue;
            }

            // 0. そもそも品番の形をしていないもの（取り込み規則が厳しくなる前に入った行）
            if (! $extractor->isSinglePartNumber($part->mpn_raw)) {
                $remove[] = [$part, '品番の形をしていない'];

                continue;
            }

            // 4. 別メーカーだけが使う形の品番
            if ($classifier->isForeignMakerNumber($part->mpn_raw, $makerSlug)) {
                $remove[] = [$part, '別メーカーの品番の形'];

                continue;
            }

            // 2・3. 根拠になる出品のうち、
            //   「車種名がある」「排気量が食い違わない」「別の型式でない」
            //   「車種名が並びすぎていない」ものを探す
            $ownFrameCode = $classifier->frameCodeOf($model?->model_code);
            $years = $model ? $classifier->modelYears($model) : ['start' => null, 'end' => null];
            $goodTitle = null;
            $frameCodes = [];

            foreach ($part->sources as $source) {
                $title = (string) $source->title;
                if ($title === '') {
                    continue;
                }
                if ($classifier->titleMentionsModel($title, $aliases)
                    && ! $classifier->titleHasConflictingDisplacement($title, $aliases, $model?->displacement)
                    && ! $classifier->titleIsForOtherGeneration($title, $ownFrameCode, $aliases)
                    && ! $classifier->titleIsForOtherYears($title, $years['start'], $years['end'], $aliases)
                    && ! $classifier->mentionsTooManyModels($title, $aliases)) {
                    $goodTitle ??= $title;
                    $frameCodes = array_merge($frameCodes, $classifier->frameCodesInTitle($title, $aliases, $ownFrameCode));
                }
            }

            if ($goodTitle === null) {
                $remove[] = [$part, '車種名が無い／排気量ちがい／別の型式／年式ちがい／車種名が多すぎる'];

                continue;
            }

            // 残すものに、出品タイトルから拾った型式を入れ直す
            $frameCodes = array_values(array_unique($frameCodes));
            if ($apply && $frameCodes !== (array) $part->frame_codes) {
                $part->update(['frame_codes' => $frameCodes]);
            }
            if ($frameCodes !== []) {
                $withFrameCode++;
            }

            // 残すものに分類を付け直す
            $category = $classifier->category($part->mpn_raw, $part->brand, $goodTitle, $makerSlug);
            $byCategory[$category] = ($byCategory[$category] ?? 0) + 1;

            if ($part->category !== $category) {
                $recategorized++;
                if ($apply) {
                    $part->update(['category' => $category]);
                }
            }
        }

        $this->newLine();
        $this->warn('消える品番: '.count($remove).'件');
        foreach (array_slice($remove, 0, max(0, (int) $this->option('show'))) as [$part, $reason]) {
            $this->line('  '.str_pad((string) $part->mpn_raw, 24)
                .str_pad((string) ($part->bikeModel?->display_name ?: $part->bikeModel?->name ?? '?'), 18)
                .' ← '.$reason);
        }

        $this->newLine();
        $this->info('残る品番: '.(count($parts) - count($remove)).'件');
        foreach (['genuine' => '純正', 'aftermarket' => '社外', 'genuine_format' => '純正品番（ブランド不明）'] as $key => $label) {
            $this->line('  '.str_pad($label, 26).($byCategory[$key] ?? 0).'件');
        }
        $this->line('  分類を付け直した品番: '.$recategorized.'件');
        $this->line('  型式が分かった品番: '.$withFrameCode.'件');

        if (! $apply) {
            $this->newLine();
            $this->warn('dry-run です。DBは何も変えていません（実行するには --apply）。');

            return self::SUCCESS;
        }

        foreach ($remove as [$part, $reason]) {
            $part->delete();   // 根拠の出品は外部キーのcascadeで一緒に消える
        }

        $this->info('消しました: '.count($remove).'件 / 残り '.EbayPart::count().'件');

        return self::SUCCESS;
    }
}
