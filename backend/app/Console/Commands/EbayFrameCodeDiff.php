<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\EbayPartSource;
use App\Services\Parts\EbayPartClassifier;
use App\Services\Parts\EbayPartExtractor;
use App\Services\Parts\ModelFrameYears;
use Illuminate\Console\Command;

/**
 * 「型式が分かった品番」がデプロイ前後でどう変わったかを、品番ごとに出す（読むだけ）。
 *
 *   php artisan parts:ebay-framecode-diff
 *   php artisan parts:ebay-framecode-diff --show=50
 *   php artisan parts:ebay-framecode-diff --models=nmax,fazzio-125
 *
 * ★ eBayのAPIは叩かない。DBも一切書き換えない（parts:ebay-recheck の dry-run と同じ読み方）。
 * ★ 2026-12-10 のデプロイで `parts:ebay-recheck` の「型式が分かった品番」が
 *   83件 → 77件 に減った。その6件が「意図どおり」か「取りこぼし」かを見るための道具。
 *
 * デプロイに入った変更（main: da91f81a）のうち、型式の数に効くのはこの3つ。
 * このコマンドは3つとも「旧の動き」を写し持っていて、同じ品番を旧・新の2回で判定する。
 *
 *   1. frameCodeOf（1725f17c）… 型式の形に「数字1＋英字1」（SEL1J）が増えた。
 *      ヤマハ系41車種で、それまで null だった車種の型式が読めるようになった
 *   2. frameCodesInTitle / looksLikeFrameCode（1725f17c）… 上と同じ形の追加
 *   3. otherModelTokens（0cf61b27）… 純正品番を伏せる・末尾の英字を2文字まで見る
 *
 * 加えて別名表に3語（Z125M / Z125MA / Trail 125 / N-MAX）が増えたので、
 * 旧の判定ではこの語を無かったものとして扱う（ALIASES_ADDED）。
 *
 * ★ ここに写した「旧の動き」は、この調査のためだけのもの。
 *   判定の本体は EbayPartClassifier にあり、こちらを直してはいけない。
 *   調べ終わったらこのコマンドは消してよい。
 */
final class EbayFrameCodeDiff extends Command
{
    protected $signature = 'parts:ebay-framecode-diff
        {--show=20 : 区分ごとに何件まで明細を出すか}
        {--models= : 車種slug をカンマ区切りで絞る}';

    protected $description = 'デプロイ前後で「型式が分かった品番」の増減を品番ごとに出す（読むだけ・書き込みなし）';

    /**
     * デプロイ前の型式の形（英字のあとは「数字2〜3（＋英字1）」だけ）。
     * いまは数字1＋英字1（SEL1J）も認める（EbayPartClassifier::FRAME_CODE_TAIL）。
     */
    private const OLD_FRAME_CODE_TAIL = '\d{2,3}[A-Z]?';

    /** デプロイで別名表に足された語（旧の判定では無かったものとして扱う） */
    private const ALIASES_ADDED = [
        'monkey-125' => ['Z125M', 'Z125MA'],
        'ct125' => ['Trail 125'],
        'nmax' => ['N-MAX'],
    ];

    public function handle(EbayPartClassifier $classifier, EbayPartExtractor $extractor, ModelFrameYears $frameYears): int
    {
        $slugs = collect(explode(',', (string) $this->option('models')))
            ->map(fn (string $s) => trim($s))->filter()->values()->all();

        $parts = EbayPart::with(['bikeModel.manufacturer', 'sources'])
            ->when($slugs !== [], fn ($q) => $q->whereHas('bikeModel', fn ($m) => $m->whereIn('slug', $slugs)))
            ->get();

        $this->line('対象: 品番 '.$parts->count().'件 / 車種 '
            .$parts->pluck('bike_model_id')->unique()->count().'件'
            .'　［読むだけ・DBは変えません］');

        // parts:ebay-recheck と同じ数え方（出品1件が3品番以上の根拠ならまとめ売り）
        $partsPerItem = EbayPartSource::query()
            ->selectRaw('item_id, COUNT(DISTINCT ebay_part_id) as parts')
            ->groupBy('item_id')
            ->pluck('parts', 'item_id');

        $lost = [];          // 型式が分からなくなった品番
        $gained = [];        // 型式が分かるようになった品番
        $changed = [];       // 型式の中身が入れ替わった品番（どちらも空でない）
        $count = ['old' => ['kept' => 0, 'frame' => 0], 'new' => ['kept' => 0, 'frame' => 0]];

        foreach ($parts as $part) {
            $model = $part->bikeModel;
            if ($model === null) {
                continue;
            }

            // ★ デプロイで変わっていない門（品番の形・別メーカーの形）は、いまの判定だけで見る。
            //   ここで落ちる品番は旧・新どちらでも落ちるので、増減には関われない。
            $makerSlug = $model->manufacturer?->slug;
            if ($classifier->aliases($model) === []
                || ! $extractor->isSinglePartNumber($part->mpn_raw)
                || $classifier->isForeignMakerNumber($part->mpn_raw, $makerSlug)) {
                continue;
            }

            // 旧の判定には「登録された世代」の考えが無かったので空で渡す
            $generationCodes = $frameYears->generationCodes($model);
            $old = $this->evaluate($classifier, $part, $model, $partsPerItem, true, []);
            $new = $this->evaluate($classifier, $part, $model, $partsPerItem, false, $generationCodes);

            foreach (['old' => $old, 'new' => $new] as $key => $pass) {
                if ($pass['survived']) {
                    $count[$key]['kept']++;
                    if ($pass['codes'] !== []) {
                        $count[$key]['frame']++;
                    }
                }
            }

            $oldHas = $old['survived'] && $old['codes'] !== [];
            $newHas = $new['survived'] && $new['codes'] !== [];

            if ($oldHas && ! $newHas) {
                $lost[] = [$part, $model, $old, $new];
            } elseif (! $oldHas && $newHas) {
                $gained[] = [$part, $model, $old, $new];
            } elseif ($oldHas && $newHas && $old['codes'] !== $new['codes']) {
                $changed[] = [$part, $model, $old, $new];
            }
        }

        $this->summary($count);
        $this->section('型式が分からなくなった品番', $lost);
        $this->section('型式が分かるようになった品番', $gained);
        $this->section('型式の中身が入れ替わった品番', $changed);

        $this->newLine();
        $this->warn('読むだけです。DBは何も変えていません。');

        return self::SUCCESS;
    }

    /**
     * 1つの品番を、旧または新の判定で見直す（parts:ebay-recheck の中身と同じ順番）。
     *
     * @param  \Illuminate\Support\Collection<int|string, int>  $partsPerItem
     * @return array{own: ?string, survived: bool, codes: array<int, string>, reason: ?string, sources: array<int, array{item: string, title: string, reason: ?string, codes: array<int, string>}>}
     */
    private function evaluate(
        EbayPartClassifier $classifier,
        EbayPart $part,
        BikeModel $model,
        $partsPerItem,
        bool $old,
        array $generationCodes = [],
    ): array {
        $aliases = $old ? $this->oldAliases($classifier, $model) : $classifier->aliases($model);
        $own = $old ? $this->oldFrameCodeOf($model->model_code) : $classifier->frameCodeOf($model->model_code);
        $years = $classifier->modelYears($model);
        $isOemNumber = $classifier->looksLikeOemNumber((string) $part->mpn_raw);

        $codes = [];
        $sources = [];
        $reasons = [];
        $survived = false;

        foreach ($part->sources as $source) {
            $title = (string) $source->title;

            $reason = match (true) {
                $title === '' => 'タイトルが無い',
                ! $isOemNumber && $classifier->isOtherCategoryListing($source->category_path) => 'バイク以外のカテゴリ',
                ! $classifier->titleMentionsModel($title, $aliases) => '車種名が無い',
                $classifier->titleHasConflictingDisplacement($title, $aliases, $model->displacement) => '排気量ちがい',
                $old
                    ? $this->oldTitleIsForOtherGeneration($classifier, $title, $own, $aliases)
                    : $classifier->titleIsForOtherGeneration($title, $own, $aliases, $generationCodes) => '別の型式',
                $classifier->titleIsForOtherYears($title, $years['start'], $years['end'], $aliases) => '年式ちがい',
                $old
                    ? $this->oldMentionsTooManyModels($classifier, $title, $aliases)
                    : $classifier->mentionsTooManyModels($title, $aliases) => '車種名が多すぎる',
                $classifier->isBundleListing($title, (int) ($partsPerItem[$source->item_id] ?? 0)) => 'まとめ売り',
                default => null,
            };

            $found = $reason !== null ? [] : ($old
                ? $this->oldFrameCodesInTitle($classifier, $title, $aliases, $own)
                : $classifier->frameCodesInTitle($title, $aliases, $own, $generationCodes));

            if ($reason === null) {
                $survived = true;
                $codes = array_merge($codes, $found);
            } else {
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            }

            $sources[] = [
                'item' => (string) $source->item_id,
                'title' => $title,
                'reason' => $reason,
                'codes' => $found,
            ];
        }

        arsort($reasons);

        return [
            'own' => $own,
            'survived' => $survived,
            'codes' => array_values(array_unique($codes)),
            'reason' => $survived ? null : (array_key_first($reasons) ?? '根拠の出品が無い'),
            'sources' => $sources,
        ];
    }

    /** 旧・新の件数を並べて出す */
    private function summary(array $count): void
    {
        $this->newLine();
        $this->table(
            ['', '旧（デプロイ前）', '新（いま）', '差'],
            [
                [
                    '残る品番',
                    $count['old']['kept'].'件',
                    $count['new']['kept'].'件',
                    $this->signed($count['new']['kept'] - $count['old']['kept']),
                ],
                [
                    '型式が分かった品番',
                    $count['old']['frame'].'件',
                    $count['new']['frame'].'件',
                    $this->signed($count['new']['frame'] - $count['old']['frame']),
                ],
            ],
        );
    }

    /**
     * 変わった品番の明細を出す。
     *
     * @param  array<int, array{0: EbayPart, 1: BikeModel, 2: array, 3: array}>  $rows
     */
    private function section(string $label, array $rows): void
    {
        $this->newLine();

        if ($rows === []) {
            $this->line($label.': 0件');

            return;
        }

        $this->warn($label.': '.count($rows).'件');

        // ★ 原因ごとの件数を先に出す（意図どおりか取りこぼしかの当たりを付けるため）
        $byCause = [];
        foreach ($rows as [, , $old, $new]) {
            $cause = $this->cause($old, $new);
            $byCause[$cause] = ($byCause[$cause] ?? 0) + 1;
        }
        arsort($byCause);
        foreach ($byCause as $cause => $n) {
            $this->line('  ・'.$cause.' … '.$n.'件');
        }

        $show = max(0, (int) $this->option('show'));
        $shown = 0;

        foreach ($rows as [$part, $model, $old, $new]) {
            if ($shown >= $show) {
                $this->newLine();
                $this->line('  …ほか '.(count($rows) - $shown).'件（--show を増やすと出ます）');
                break;
            }
            $shown++;

            $this->newLine();
            $this->line('  '.$part->mpn_raw.'　'.($model->display_name ?: $model->name)
                .'（'.$model->slug.' / '.($model->model_code ?: '型式なし').'）');
            $this->line('    車種の型式の読み取り : '.($old['own'] ?? 'なし').' → '.($new['own'] ?? 'なし'));
            $this->line('    拾えた型式           : '.$this->codeList($old['codes']).' → '.$this->codeList($new['codes']));
            $this->line('    品番の生き死に       : '.$this->aliveLabel($old).' → '.$this->aliveLabel($new));
            $this->line('    原因                 : '.$this->cause($old, $new));
            $this->line('    根拠の出品:');

            foreach ($new['sources'] as $i => $source) {
                $before = $old['sources'][$i] ?? ['reason' => null, 'codes' => []];

                $this->line('      旧 '.$this->verdict($before).'　→　新 '.$this->verdict($source));
                $this->line('         '.$this->shorten($source['title']).'　['.$source['item'].']');
            }
        }
    }

    /**
     * 増減の原因を1行で言う。
     *
     * ★ 「出品が落ちた」のか「型式の形の照合で外れた」のかを分ける。
     *   後者は旧が ownShape === null で素通りしていたぶんなので、取りこぼしの疑いが濃い。
     */
    private function cause(array $old, array $new): string
    {
        if ($old['survived'] && ! $new['survived']) {
            return '品番ごと消えた（'.$new['reason'].'）';
        }

        if (! $old['survived'] && $new['survived']) {
            return '品番が残るようになった（旧は '.$old['reason'].'）';
        }

        if ($old['own'] !== $new['own']) {
            return '車種の型式が読めるようになり、形の合わない型式が外れた'
                .'（'.($old['own'] ?? 'なし').' → '.($new['own'] ?? 'なし').'）';
        }

        // 出品の採否が変わったものを探して言う
        foreach ($new['sources'] as $i => $source) {
            $before = $old['sources'][$i] ?? null;
            if ($before !== null && $before['reason'] !== $source['reason']) {
                return '出品の採否が変わった（'.($before['reason'] ?? '通る').' → '.($source['reason'] ?? '通る').'）';
            }
        }

        return '型式の読み取りの形が変わった';
    }

    /** 出品1件の採否（○＝根拠になる／×＋理由） */
    private function verdict(array $source): string
    {
        return ($source['reason'] === null ? '○ ' : '× '.$source['reason'].' ')
            .$this->codeList($source['codes']);
    }

    private function aliveLabel(array $pass): string
    {
        return $pass['survived'] ? '残る' : '消える（'.$pass['reason'].'）';
    }

    /** @param  array<int, string>  $codes */
    private function codeList(array $codes): string
    {
        return $codes === [] ? 'なし' : '['.implode(' ', $codes).']';
    }

    private function signed(int $n): string
    {
        return ($n > 0 ? '+' : '').$n.'件';
    }

    private function shorten(string $title, int $max = 110): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        return mb_strlen($title) <= $max ? $title : mb_substr($title, 0, $max).'…';
    }

    // ───────────── 以下はデプロイ前の動きの写し（この調査のためだけ） ─────────────

    /**
     * 旧の別名（デプロイで足した語を外す）。
     *
     * @return array<int, string>
     */
    private function oldAliases(EbayPartClassifier $classifier, BikeModel $model): array
    {
        $added = array_map('strtoupper', self::ALIASES_ADDED[$model->slug] ?? []);
        if ($added === []) {
            return $classifier->aliases($model);
        }

        return array_values(array_filter(
            $classifier->aliases($model),
            fn (string $alias) => ! in_array(strtoupper($alias), $added, true),
        ));
    }

    /** 旧 frameCodeOf（英字1〜3＋数字2〜3＋英字0〜1 の形しか型式として読まなかった） */
    private function oldFrameCodeOf(?string $modelCode): ?string
    {
        $value = trim((string) preg_replace('/^.*・/u', '', (string) $modelCode));
        if ($value === '' || $value === '-') {
            return null;
        }

        $parts = preg_split('/[-\s]+/', $value) ?: [];
        $last = strtoupper(trim((string) end($parts)));

        return preg_match('/^[A-Z]{1,3}'.self::OLD_FRAME_CODE_TAIL.'$/', $last) === 1 ? $last : null;
    }

    /** 旧 looksLikeFrameCode（当時は titleIsForOtherGeneration の中に直接書かれていた） */
    private function oldLooksLikeFrameCode(string $code): bool
    {
        return preg_match('/^[A-Z]{2,3}'.self::OLD_FRAME_CODE_TAIL.'$/', strtoupper(trim($code))) === 1;
    }

    /**
     * 旧 frameCodesInTitle。
     * 英字始まりの形だけが違う（数字1＋英字1 を拾わない）。あとの絞り込みは当時と同じ。
     *
     * @param  array<int, string>  $aliases
     * @return array<int, string>
     */
    private function oldFrameCodesInTitle(EbayPartClassifier $classifier, string $title, array $aliases, ?string $own): array
    {
        $codes = [];

        if (preg_match_all('/(?<![A-Za-z0-9-])([A-Z]{2,3}'.self::OLD_FRAME_CODE_TAIL.')(?![A-Za-z0-9-])/', $title, $m) > 0) {
            foreach ($m[1] as $code) {
                $codes[strtoupper($code)] = true;
            }
        }

        // ヤマハの型式（1JR / 2RD）。ここは変わっていない
        if (preg_match_all('/(?<![A-Za-z0-9-])(\d[A-Z]{2})(?![-A-Za-z0-9])/', $title, $m) > 0) {
            foreach ($m[1] as $code) {
                $codes[strtoupper($code)] = true;
            }
        }

        $own = $own === null ? null : strtoupper(trim($own));
        $ownShape = $own === null ? null : $this->codeShape($own);

        return array_values(array_filter(
            array_keys($codes),
            function (string $code) use ($classifier, $aliases, $own, $ownShape) {
                if ($code === $own) {
                    return true;
                }

                if ($classifier->titleMentionsModel($code, $aliases)) {
                    return false;
                }

                if (preg_match('/^\d[A-Z]{2}$/', $code) === 1) {
                    return true;
                }

                return $ownShape === null || $this->codeShape($code) === $ownShape;
            },
        ));
    }

    /** 旧 titleIsForOtherGeneration */
    private function oldTitleIsForOtherGeneration(EbayPartClassifier $classifier, string $title, ?string $own, array $aliases): bool
    {
        if ($own === null || trim($own) === '') {
            return false;
        }

        $codes = array_filter(
            $this->oldFrameCodesInTitle($classifier, $title, $aliases, $own),
            fn (string $code) => $this->oldLooksLikeFrameCode($code),
        );

        if ($codes === []) {
            return false;
        }

        return ! in_array(strtoupper(trim($own)), $codes, true);
    }

    /** 旧 codeShape（変わっていないが、旧 frameCodesInTitle から呼ぶため写す） */
    private function codeShape(string $code): string
    {
        if (preg_match('/^([A-Z]+)(\d+)([A-Z]?)$/', strtoupper(trim($code)), $m) !== 1) {
            return 'other';
        }

        return strlen($m[1]).'-'.strlen($m[2]).'-'.($m[3] === '' ? '0' : '1');
    }

    /**
     * 旧 otherModelTokens（純正品番を伏せない・末尾の英字は1文字まで）。
     *
     * @param  array<int, string>  $aliases
     * @return array<int, string>
     */
    private function oldOtherModelTokens(EbayPartClassifier $classifier, string $title, array $aliases): array
    {
        preg_match_all('/[A-Za-z]{1,5}[-]?\d{2,4}[A-Za-z]?/u', $title, $matches);

        $tokens = [];
        foreach ($matches[0] ?? [] as $token) {
            $key = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $token));

            if (strlen($key) < 4 || preg_match('/^(19|20)\d{2}$/', $key) === 1) {
                continue;
            }

            if ($classifier->titleMentionsModel($token, $aliases)) {
                continue;
            }

            $tokens[$key] = true;
        }

        return array_keys($tokens);
    }

    /** 旧 mentionsTooManyModels */
    private function oldMentionsTooManyModels(EbayPartClassifier $classifier, string $title, array $aliases): bool
    {
        return count($this->oldOtherModelTokens($classifier, $title, $aliases))
            >= (int) config('ebay.max_other_model_tokens', 4);
    }
}
