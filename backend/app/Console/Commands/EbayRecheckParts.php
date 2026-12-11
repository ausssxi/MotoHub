<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\EbayPartSource;
use App\Services\Parts\EbayPartClassifier;
use App\Services\Parts\EbayPartExtractor;
use App\Services\Parts\ModelFrameYears;
use App\Support\PartNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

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
 *     5. バイク以外のカテゴリの出品しか根拠が無い「社外品」の品番
 *        （カテゴリが分からない行は落とさない。refresh が埋めてから判断する）
 *        ★ 純正品番の形のものはカテゴリでは落とさない。出品者が車のカテゴリに
 *          間違えて出していることがあり、それでバイクの純正品番を消してしまったため
 */
final class EbayRecheckParts extends Command
{
    protected $signature = 'parts:ebay-recheck
        {--apply : 実際に消して分類を付け直す（既定は dry-run）}
        {--show=20 : 消える品番を何件まで出すか}';

    protected $description = '既存のeBay品番を、いまの取り込み規則で見直す（既定 dry-run）';

    public function handle(EbayPartClassifier $classifier, EbayPartExtractor $extractor, ModelFrameYears $frameYears): int
    {
        $apply = (bool) $this->option('apply');

        $parts = EbayPart::with(['bikeModel.manufacturer', 'sources'])->get();

        $this->info('見直し前: 品番 '.$parts->count().'件 / 車種 '.$parts->pluck('bike_model_id')->unique()->count().'件');

        $remove = [];
        // 整形して残した品番（品番 => 直した形）。消す前に直せるものは直す
        $fixed = [];
        $withFrameCode = 0;
        $recategorized = 0;
        $byCategory = [];

        // ★ まとめ売りの判定材料：1つの出品が3つ以上の品番の根拠になっていれば、まとめ売り
        //   （収集時は出品1件から取れた品番の数で見る。見直しでも同じ数になるよう、
        //     保存済みの関係から **品番の数** を数える）
        // ★ 行数（ebay_part_id）で数えてはいけない。同じ品番が複数の車種に付くと
        //   1出品でも行が増え、品番2つ×車種2つ＝4行で「まとめ売り」と誤判定する。
        //   実害: MT-25 の 93399-99932 / 93399-999Y3 が見直しで消え、次の収集で入り直す、
        //   というループになっていた（2026-12-11 本番で確認）。
        $partsPerItem = EbayPartSource::query()
            ->join('ebay_parts', 'ebay_parts.id', '=', 'ebay_part_sources.ebay_part_id')
            ->selectRaw('ebay_part_sources.item_id as item_id, COUNT(DISTINCT ebay_parts.mpn) as parts')
            ->groupBy('ebay_part_sources.item_id')
            ->pluck('parts', 'item_id');

        foreach ($parts as $part) {
            $model = $part->bikeModel;
            $makerSlug = $model?->manufacturer?->slug;
            $aliases = $model ? $classifier->aliases($model) : [];

            // 1. 別名表に無い車種（＝判断できないので持たない）
            if ($aliases === []) {
                $remove[] = [$part, '別名表に無い車種'];

                continue;
            }

            // 0. そもそも品番の形をしていないもの（取り込み規則が厳しくなる前に入った行）。
            //   ★ 捨てる前に整形してみる。本物の品番に余計な文字が付いただけのもの
            //     （長いハイフン・目に見えない文字・後ろの括弧書き・前後の記号）は直して残す。
            //     「$」「+」が混ざるもの（価格・セット）は整形しても通らないので消える。
            if (! $extractor->isSinglePartNumber($part->mpn_raw)) {
                $clean = PartNumber::sanitize((string) $part->mpn_raw);

                if ($clean !== '' && $clean !== (string) $part->mpn_raw && $extractor->isSinglePartNumber($clean)) {
                    $fixed[] = [$part, $clean];

                    if ($apply) {
                        $this->fixPartNumber($part, $clean);
                    }

                    continue;
                }

                $remove[] = [$part, '品番の形をしていない'];

                continue;
            }

            // 4. 別メーカーだけが使う形の品番
            if ($classifier->isForeignMakerNumber($part->mpn_raw, $makerSlug)) {
                $remove[] = [$part, '別メーカーの品番の形'];

                continue;
            }

            // 4b. ホンダのパーツコード（中央3桁）が、その車種の型式と明らかに違う品番。
            //   別名が兄弟車にも当たる取り違い（Monkey ⊂ Monkey 125）で入ったものを落とす。
            //   表（config/honda_parts_codes.php）に無いパーツコードは落とさない
            if ($model !== null
                && $classifier->partCodeIsForOtherGeneration($part->mpn_raw, $frameYears->allFrameCodes($model))) {
                $remove[] = [$part, 'パーツコードが別世代'];

                continue;
            }

            // 2・3. 根拠になる出品のうち、
            //   「車種名がある」「排気量が食い違わない」「別の型式でない」
            //   「車種名が並びすぎていない」ものを探す
            $ownFrameCode = $classifier->frameCodeOf($model?->model_code);
            // その車種ページの世代として登録された型式（旧世代を捨てない・形違いも型式として拾う）
            $generationCodes = $model ? $frameYears->generationCodes($model) : [];
            $years = $model ? $classifier->modelYears($model) : ['start' => null, 'end' => null];
            $goodTitle = null;
            $frameCodes = [];
            $reasons = [];   // 落ちた理由ごとの件数（出品単位）

            // ★ 品番が純正の形なら、カテゴリでは落とさない。
            //   出品者が車のカテゴリ（9886 Other Car & Truck Parts など）に間違えて出していることがあり、
            //   それでバイクの純正品番まで消してしまった（2026-12-07・163件）。
            //   純正品番の形は「どのメーカーの純正か」まで決まっている強い手がかりなので、
            //   ほかの条件（車種名・排気量・型式・年式）を通っていればカテゴリは見ない。
            //   カテゴリで落とすのは社外品だけにする。
            $isOemNumber = $classifier->looksLikeOemNumber((string) $part->mpn_raw);

            foreach ($part->sources as $source) {
                $title = (string) $source->title;

                // ★ 落ちた理由を1つずつ分けて数える（まとめて「どれか」にしない）
                $reason = match (true) {
                    $title === '' => 'タイトルが無い',
                    // ★ カテゴリが空の行は落とさない（判断できないものは消さない）。
                    //   refresh が categoryIdPath を埋めたあとで判断できるようになる。
                    // ★ 純正品番の形のものは、カテゴリでは落とさない（上の $isOemNumber を参照）
                    ! $isOemNumber && $classifier->isOtherCategoryListing($source->category_path) => 'バイク以外のカテゴリ',
                    ! $classifier->titleMentionsModel($title, $aliases) => '車種名が無い',
                    $classifier->titleHasConflictingDisplacement($title, $aliases, $model?->displacement) => '排気量ちがい',
                    $classifier->titleIsForOtherGeneration($title, $ownFrameCode, $aliases, $generationCodes) => '別の型式',
                    $classifier->titleIsForOtherYears($title, $years['start'], $years['end'], $aliases) => '年式ちがい',
                    $classifier->mentionsTooManyModels($title, $aliases) => '車種名が多すぎる',
                    $classifier->isBundleListing($title, (int) ($partsPerItem[$source->item_id] ?? 0)) => 'まとめ売り',
                    default => null,
                };

                if ($reason !== null) {
                    $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;

                    continue;
                }

                $goodTitle ??= $title;
                $frameCodes = array_merge($frameCodes, $classifier->frameCodesInTitle($title, $aliases, $ownFrameCode, $generationCodes));
            }

            if ($goodTitle === null) {
                // いちばん多かった理由を、その品番が落ちた理由とする
                arsort($reasons);
                $remove[] = [$part, array_key_first($reasons) ?? '根拠の出品が無い'];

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
        // ★ 整形して残す品番（消す前に直せたもの）
        if ($fixed !== []) {
            $this->info('整形して残す品番: '.count($fixed).'件'.($apply ? '（直しました）' : '（dry-run）'));

            foreach (array_slice($fixed, 0, max(0, (int) $this->option('show'))) as [$part, $clean]) {
                $this->line('    '.str_pad((string) $part->mpn_raw, 28).' → '.str_pad($clean, 22)
                    .($part->bikeModel?->display_name ?: $part->bikeModel?->name ?? '?'));
            }

            if (count($fixed) > (int) $this->option('show')) {
                $this->line('    …ほか '.(count($fixed) - (int) $this->option('show')).'件');
            }

            $this->newLine();
        }

        $this->warn('消える品番: '.count($remove).'件');

        // ★ 理由ごとの件数
        $byReason = [];
        foreach ($remove as [, $reason]) {
            $byReason[$reason] = ($byReason[$reason] ?? 0) + 1;
        }
        arsort($byReason);

        foreach ($byReason as $reason => $count) {
            $this->line('  '.str_pad($reason, 24, '　').str_pad((string) $count, 4, ' ', STR_PAD_LEFT).'件');
        }

        // ★ 理由ごとに、どの品番が消えるか
        $show = max(0, (int) $this->option('show'));
        foreach ($byReason as $reason => $count) {
            $this->newLine();
            $this->line('［'.$reason.'］'.$count.'件');

            $shown = 0;
            foreach ($remove as [$part, $partReason]) {
                if ($partReason !== $reason) {
                    continue;
                }
                if ($shown >= $show) {
                    $this->line('    …ほか '.($count - $shown).'件');
                    break;
                }

                $this->line('    '.str_pad((string) $part->mpn_raw, 24)
                    .($part->bikeModel?->display_name ?: $part->bikeModel?->name ?? '?'));
                $shown++;
            }
        }

        // ★ 別名表に無いせいで品番が0件になる車種（＝別名表に足す候補）
        $this->reportMissingAliasModels($remove, $parts);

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

        // ★ 消す前に一覧をファイルに残す。
        //   ebay_parts はソフトデリートではないので、消したら戻せない。
        //   2026-12-07 に判定の誤りで163件消したとき、何が消えたのか追えなかった。
        $logPath = $this->writeRemovalLog($remove);

        foreach ($remove as [$part, $reason]) {
            $part->delete();   // 根拠の出品は外部キーのcascadeで一緒に消える
        }

        $this->info('消しました: '.count($remove).'件 / 残り '.EbayPart::count().'件');
        $this->line('消した品番の一覧: '.$logPath);

        return self::SUCCESS;
    }

    /**
     * 品番の表記を直す（整形後の形に差し替える）。
     *
     * ★ 同じ車種に整形後の品番が既にあるときは、そちらへ根拠の出品を移して、
     *   崩れていた行を消す（ebay_parts は (bike_model_id, mpn) で一意なので、
     *   そのまま更新すると衝突する）。
     * ★ 出品が重なっている分は捨てる（(ebay_part_id, item_id) も一意）。
     */
    private function fixPartNumber(EbayPart $part, string $clean): void
    {
        $normalized = EbayPart::normalize($clean);

        $existing = EbayPart::query()
            ->where('bike_model_id', $part->bike_model_id)
            ->where('mpn', $normalized)
            ->where('id', '<>', $part->id)
            ->first();

        if ($existing === null) {
            $part->update(['mpn_raw' => $clean, 'mpn' => $normalized]);

            return;
        }

        // 既にある品番へ根拠の出品を移す
        $itemIds = $existing->sources()->pluck('item_id')->all();

        foreach ($part->sources as $source) {
            if (in_array($source->item_id, $itemIds, true)) {
                $source->delete();

                continue;
            }

            $source->update(['ebay_part_id' => $existing->id]);
        }

        $existing->update([
            'live_count' => $existing->sources()->where('is_live', true)->count(),
            'last_seen_at' => now(),
        ]);

        $part->delete();
    }

    /**
     * 消す品番の一覧をファイルに書く（消す前に呼ぶ）。
     *
     * ★ ebay_parts はソフトデリートではないので、消したら戻せない。
     *   品番・車種・理由・根拠の出品IDを残しておけば、
     *   判定を直したあとに collect で戻す（または出品IDから確かめる）ことができる。
     *
     * @param  array<int, array{0: EbayPart, 1: string}>  $remove
     * @return string 書いたファイルのパス
     */
    private function writeRemovalLog(array $remove): string
    {
        // ミリ秒まで入れる（同じ秒に2回動かしても上書きしない）
        $path = storage_path('logs/ebay-recheck-removed-'.now()->format('Ymd-His-v').'.tsv');

        $lines = ["品番\t車種slug\t理由\t根拠の出品ID"];

        foreach ($remove as [$part, $reason]) {
            $lines[] = implode("\t", [
                (string) $part->mpn_raw,
                (string) ($part->bikeModel?->slug ?? '?'),
                $reason,
                $part->sources->pluck('item_id')->implode(','),
            ]);
        }

        file_put_contents($path, implode("\n", $lines)."\n");

        Log::warning('parts:ebay-recheck が品番を消しました', [
            'count' => count($remove),
            'list' => $path,
        ]);

        return $path;
    }

    /**
     * 別名表に無いせいで品番が1件も残らない車種を出す。
     * ★ 別名を足せばまた集められる車種なので、追加の候補として見られるようにする。
     *
     * @param  array<int, array{0: EbayPart, 1: string}>  $remove
     * @param  \Illuminate\Support\Collection<int, EbayPart>  $parts
     */
    private function reportMissingAliasModels(array $remove, $parts): void
    {
        $lost = [];
        foreach ($remove as [$part, $reason]) {
            if ($reason !== '別名表に無い車種' || $part->bikeModel === null) {
                continue;
            }

            $lost[$part->bike_model_id] = ($lost[$part->bike_model_id] ?? 0) + 1;
        }

        if ($lost === []) {
            return;
        }

        // 消えなかった品番が1件でも残る車種は、候補から外す
        $kept = [];
        foreach ($parts as $part) {
            $kept[$part->bike_model_id] = true;
        }
        foreach ($remove as [$part]) {
            unset($kept[$part->bike_model_id]);
        }

        $candidates = array_diff_key($lost, $kept);
        if ($candidates === []) {
            return;
        }

        arsort($candidates);

        $models = BikeModel::with('manufacturer')
            ->withCount(['listings as active_listings_count' => fn ($q) => $q->where('is_sold_out', false)])
            ->whereIn('id', array_keys($candidates))
            ->get()
            ->keyBy('id');

        $this->newLine();
        $this->warn('別名表に無いために品番が0件になる車種: '.count($candidates).'件（別名表に足す候補）');
        $this->table(
            ['slug', '車種', '型式', '消える品番', 'MotoHubの掲載台数'],
            collect($candidates)->map(function (int $count, int $modelId) use ($models) {
                $model = $models[$modelId] ?? null;

                return [
                    $model?->slug ?? '?',
                    trim(($model?->manufacturer?->name ?? '').' '.($model?->display_name ?: $model?->name ?? '')),
                    $model?->model_code ?: '-',
                    $count,
                    number_format((int) ($model?->active_listings_count ?? 0)),
                ];
            })->values()->all(),
        );
    }
}
