<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\ModelFitment;
use App\Models\ModelPart;
use App\Services\Parts\EbayPartClassifier;
use App\Services\Parts\FitmentTextExtractor;
use App\Services\Parts\ModelFrameYears;
use Illuminate\Console\Command;

/**
 * 「新しい型式と古い型式の形が違う」車種を洗い出す（読むだけ）。
 *
 *   php artisan parts:ebay-framecode-shapes
 *   php artisan parts:ebay-framecode-shapes --show=40
 *   php artisan parts:ebay-framecode-shapes --models=cygnus-x,nmax
 *
 * ★ eBayのAPIは叩かない。DBも書き換えない。
 *
 * ■ なぜ要るか
 *   frameCodesInTitle は「車種の型式と同じ形の型式だけ」を型式として拾う
 *   （「SR400C」「CMX250C」のような車名の変種を型式と間違えないため）。
 *   ところがヤマハは世代で型式の形が変わる。
 *     シグナスX … SE12J / SE44J（英字2＋数字2＋英字1）→ SED8J（英字3＋数字1＋英字1）
 *   このため旧世代の型式が「形が違う」として捨てられ、品番の世代が分からなくなっていた
 *   （2026-12-10・シグナスXの6品番で実測）。
 *   直し方は frame_years への登録（ModelFrameYears::generationCodes）。
 *   このコマンドは「ほかに同じことが起きている車種」を探す。
 *
 * ■ 2つの見方
 *   【1】curated な型式（model_fitments / model_parts）と車種の型式の形が違う車種。
 *        eBayの品番がまだ無い車種でも見つかる＝先に frame_years を用意できる
 *   【2】保存済みのeBay出品タイトルで、実際に形が違うせいで捨てている型式。
 *        いま実害が出ている車種
 */
final class EbayFrameCodeShapes extends Command
{
    protected $signature = 'parts:ebay-framecode-shapes
        {--show=30 : 何件まで出すか（区分ごと）}
        {--models= : 車種slug をカンマ区切りで絞る}';

    protected $description = '新旧で型式の形が違う車種（型式を捨てている車種）を洗い出す（読むだけ・書き込みなし）';

    public function handle(EbayPartClassifier $classifier, ModelFrameYears $frameYears): int
    {
        $slugs = collect(explode(',', (string) $this->option('models')))
            ->map(fn (string $s) => trim($s))->filter()->values()->all();

        $show = max(0, (int) $this->option('show'));

        // 別名表に入っている車種（＝収集の対象）だけを見る
        $targets = collect(config('ebay_model_aliases', []))
            ->filter(fn ($entry, string $slug) => ($slugs === [] || in_array($slug, $slugs, true))
                && $this->aliasesOf($entry) !== [])
            ->keys()
            ->all();

        $models = BikeModel::with('manufacturer')->whereIn('slug', $targets)->get();

        $this->line('別名表の車種: '.count($targets).'件（DBにあるのは '.$models->count().'件）'
            .'　［読むだけ・DBは変えません］');

        $this->reportCuratedShapes($classifier, $frameYears, $models, $show);
        $this->reportDroppedInTitles($classifier, $frameYears, $slugs, $show);

        $this->newLine();
        $this->warn('読むだけです。DBは何も変えていません。');

        return self::SUCCESS;
    }

    /**
     * 【1】curated な型式と、車種の型式の形が違う車種。
     *
     * @param  \Illuminate\Support\Collection<int, BikeModel>  $models
     */
    private function reportCuratedShapes(
        EbayPartClassifier $classifier,
        ModelFrameYears $frameYears,
        $models,
        int $show,
    ): void {
        $rows = [];

        foreach ($models as $model) {
            $own = $classifier->frameCodeOf($model->model_code);
            if ($own === null) {
                continue;   // 車種の型式が読めない車種は、形の比較そのものをしていない
            }

            $ownShape = $classifier->codeShape($own);
            $registered = array_map('strtoupper', array_keys($frameYears->configuredYears($model)));
            $generation = array_map('strtoupper', $frameYears->generationCodes($model));

            foreach ($frameYears->curatedRanges($model) as $raw => $years) {
                foreach ($this->bareCodes($classifier, (string) $raw) as $code) {
                    if ($code === $own || $classifier->codeShape($code) === $ownShape) {
                        continue;
                    }
                    if (! $classifier->looksLikeFrameCode($code)) {
                        continue;   // 型式の形をしていない語（車名など）は対象外
                    }

                    $rows[] = [
                        $model->slug,
                        mb_substr((string) ($model->display_name ?: $model->name), 0, 14),
                        $own.'（'.$ownShape.'）',
                        $code.'（'.$classifier->codeShape($code).'）',
                        $this->yearsLabel($years),
                        in_array($code, $generation, true) ? '世代として扱う'
                            : (in_array($code, $registered, true) ? '登録のみ（年式が重ならない）' : '★未登録'),
                    ];
                }
            }
        }

        $this->newLine();

        if ($rows === []) {
            $this->line('【1】curated な型式と形が違う車種: 0件');

            return;
        }

        // ★未登録 を先に見せる（frame_years に足す候補）
        usort($rows, fn (array $a, array $b) => ($b[5] === '★未登録' ? 1 : 0) <=> ($a[5] === '★未登録' ? 1 : 0));

        $unregistered = count(array_filter($rows, fn (array $r) => $r[5] === '★未登録'));

        $this->warn('【1】curated な型式（model_fitments / model_parts）と車種の型式の形が違う: '
            .count($rows).'件（うち未登録 '.$unregistered.'件）');
        $this->line('   未登録の行は、タイトルにその型式が書かれていても型式として拾えない＝frame_years に足す候補');

        $this->table(
            ['slug', '車種', '車種の型式（形）', '形の違う型式（形）', 'curated の年式', '登録'],
            array_slice($rows, 0, $show),
        );

        if (count($rows) > $show) {
            $this->line('   …ほか '.(count($rows) - $show).'件（--show を増やすと出ます）');
        }
    }

    /**
     * 【2】保存済みのeBay出品タイトルで、形が違うために捨てている型式。
     *
     * @param  array<int, string>  $slugs
     */
    private function reportDroppedInTitles(
        EbayPartClassifier $classifier,
        ModelFrameYears $frameYears,
        array $slugs,
        int $show,
    ): void {
        $parts = EbayPart::with(['bikeModel.manufacturer', 'sources'])
            ->when($slugs !== [], fn ($q) => $q->whereHas('bikeModel', fn ($m) => $m->whereIn('slug', $slugs)))
            ->get();

        // ★ 捨てた語には「別車種の車名」（SR500 / CB250 / XL100 など）も混ざる。これは正しい挙動。
        //   DBに実在する型式（どれかの車種の model_code・curated な frame_code）だけを
        //   「型式なのに捨てている」として出し、残りは件数だけ出す。
        $knownCodes = $this->knownFrameCodeSet($classifier);

        $dropped = [];   // slug|型式 => ['count' => n, 'title' => 例, 'shape' => 形]
        $looksLikeModelName = 0;

        foreach ($parts as $part) {
            $model = $part->bikeModel;
            if ($model === null) {
                continue;
            }

            $aliases = $classifier->aliases($model);
            if ($aliases === []) {
                continue;
            }

            $own = $classifier->frameCodeOf($model->model_code);
            if ($own === null) {
                continue;
            }

            $generation = $frameYears->generationCodes($model);

            foreach ($part->sources as $source) {
                $title = (string) $source->title;
                if ($title === '') {
                    continue;
                }

                $kept = $classifier->frameCodesInTitle($title, $aliases, $own, $generation);

                foreach ($classifier->frameCodeCandidatesInTitle($title) as $code) {
                    if (in_array($code, $kept, true)) {
                        continue;
                    }
                    // 車名として落ちたもの（SR400 など）は正しい挙動なので数えない
                    if ($classifier->titleMentionsModel($code, $aliases)) {
                        continue;
                    }
                    if (! $classifier->looksLikeFrameCode($code)) {
                        continue;
                    }
                    if (! isset($knownCodes[$code])) {
                        $looksLikeModelName++;   // 別車種の車名らしい語（捨ててよい）

                        continue;
                    }

                    $key = $model->slug.'|'.$code;
                    $dropped[$key]['count'] = ($dropped[$key]['count'] ?? 0) + 1;
                    $dropped[$key]['title'] ??= $title;
                    $dropped[$key]['own'] = $own.'（'.$classifier->codeShape($own).'）';
                    $dropped[$key]['shape'] = $classifier->codeShape($code);
                }
            }
        }

        $this->newLine();

        if ($dropped === []) {
            $this->line('【2】出品タイトルで形が違うために捨てている型式: 0件'
                .'（別車種の車名らしい語を '.$looksLikeModelName.'件 捨てた。これは正しい挙動）');

            return;
        }

        uasort($dropped, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        $this->warn('【2】保存済みの出品タイトルで、形が違うために捨てている「実在する型式」: '.count($dropped).'通り');
        $this->line('   ほかに別車種の車名らしい語を '.$looksLikeModelName.'件 捨てている（SR500 / CB250 など。正しい挙動）');

        $rows = [];
        foreach (array_slice($dropped, 0, $show, true) as $key => $row) {
            [$slug, $code] = explode('|', $key, 2);
            $rows[] = [
                $slug,
                $row['own'],
                $code.'（'.$row['shape'].'）',
                $row['count'].'件',
                $this->shorten((string) $row['title']),
            ];
        }

        $this->table(['slug', '車種の型式（形）', '捨てた型式（形）', '出品数', '例のタイトル'], $rows);

        if (count($dropped) > $show) {
            $this->line('   …ほか '.(count($dropped) - $show).'通り（--show を増やすと出ます）');
        }
    }

    /**
     * DBに実在する型式の一覧（型式 => true）。
     *
     * bike_models.model_code と、curated な frame_code（model_fitments / model_parts）から作る。
     * ★ 「捨てた語が本当に型式なのか、別車種の車名なのか」を data で分けるために使う。
     *   車名（SR500 / CB250）はどの車種の型式でもないので、ここに入らない。
     *
     * @return array<string, true>
     */
    private function knownFrameCodeSet(EbayPartClassifier $classifier): array
    {
        $out = [];

        $sources = [
            BikeModel::query()->whereNotNull('model_code')->pluck('model_code'),
            ModelFitment::query()->whereNotNull('frame_code')->pluck('frame_code'),
            ModelPart::query()->whereNotNull('frame_code')->pluck('frame_code'),
        ];

        foreach ($sources as $values) {
            foreach ($values as $raw) {
                foreach ($this->bareCodes($classifier, (string) $raw) as $code) {
                    if ($classifier->looksLikeFrameCode($code)) {
                        $out[$code] = true;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * 「EBJ-SEA5J/SE44J」→ [SEA5J, SE44J]。規制記号を落とした形にする。
     *
     * ★ FitmentTextExtractor::normalizeFrameCodesForMatching は「英字2＋数字2（＋英字1）」しか
     *   型式と見ないので、ヤマハの新しい形（SED8J）では規制記号が落ちず「2BJ-SED8J」のまま残る。
     *   そこで、落ち残った語は frameCodeOf（ハイフンの最後を見る）でもう一度落とす。
     *
     * @return array<int, string>
     */
    private function bareCodes(EbayPartClassifier $classifier, string $raw): array
    {
        $out = [];

        foreach (FitmentTextExtractor::normalizeFrameCodesForMatching($raw) as $token) {
            $code = $classifier->frameCodeOf($token) ?? strtoupper(trim($token));
            if ($code !== '') {
                $out[$code] = true;
            }
        }

        // ★ 数字だけの語（「250」など）は配列のキーで int になるので、文字列に戻す
        return array_map('strval', array_keys($out));
    }

    /** @param  array{start: int|null, end: int|null}  $years */
    private function yearsLabel(array $years): string
    {
        if ($years['start'] === null && $years['end'] === null) {
            return '-';
        }

        return ($years['start'] ?? '?').'-'.($years['end'] ?? '');
    }

    private function shorten(string $title, int $max = 56): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        return mb_strlen($title) <= $max ? $title : mb_substr($title, 0, $max).'…';
    }

    /**
     * 別名表の行から別名を取り出す（2つの書き方を許す）。
     *
     * @return array<int, string>
     */
    private function aliasesOf(mixed $entry): array
    {
        $aliases = is_array($entry) ? ($entry['aliases'] ?? $entry) : [];

        return is_array($aliases) ? array_values(array_filter(array_map('trim', $aliases))) : [];
    }
}
