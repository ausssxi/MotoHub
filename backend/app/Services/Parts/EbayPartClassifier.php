<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\BikeModel;
use App\Support\HondaPartsCode;

/**
 * eBayの出品を「その車種のものか」で絞り込み、純正／社外に分ける。
 *
 * ■ 方針
 *   少なくても正しいものだけをDBに入れる。迷ったら入れない。
 *   入れなかったものは次の収集でまた見に行くだけなので、取りこぼしの害は小さい。
 *
 * ■ 捨てるもの（取り込み時）
 *   1. タイトルにその車種の名前（別名・型式）が出てこない出品
 *   2. タイトルに別の車種名・型式が4つ以上並ぶ出品（何にでも付くと謳う出品）
 *   3. その車種のメーカーと違うメーカーだけが使う形の品番
 *
 * ■ 分類
 *   genuine        … Brandが車種のメーカーと同じ＋品番がそのメーカーの純正品番の形＋社外名が出てこない
 *   aftermarket    … タイトルかBrandに社外メーカー名がある／純正の形でない
 *   genuine_format … Brandが不明で、品番が純正品番の形のもの（純正かどうかは分からない）
 *
 * ★ 判定はすべて文字列の照合だけ。AIには判断させない。
 */
final class EbayPartClassifier
{
    public const GENUINE = 'genuine';

    public const AFTERMARKET = 'aftermarket';

    public const GENUINE_FORMAT = 'genuine_format';

    /** ブランド名として意味を持たない表記（実質「不明」） */
    private const UNKNOWN_BRANDS = ['unbranded', 'generic', 'none', 'n/a', 'na', 'no brand', 'nobrand', 'unbranded/generic'];

    /** 排気量の表記ゆれの許容（49cc を「50」と書く出品があるため） */
    private const DISPLACEMENT_TOLERANCE = 5;

    /**
     * 車名の前に付く数字を「排気量」として扱ってよい値。
     *
     * ★ 「CB1000 Hornet」の 1000 は排気量だが、「AF58 Zoomer」の 58・「MC31 Hornet」の 31 は型式。
     *   形では見分けられない（どちらも英字2〜3＋数字2〜3）ので、排気量として実在する区分だけを通す。
     */
    private const DISPLACEMENT_CLASSES = [
        50, 80, 90, 100, 110, 125, 150, 155, 160, 200, 230, 250, 300, 320, 350, 400,
        500, 600, 650, 700, 750, 800, 900, 1000, 1100, 1200, 1300, 1400, 1800,
    ];

    /** 1つの出品からこの数以上の品番が取れたら、まとめ売りとみなす */
    private const BUNDLE_PART_NUMBERS = 3;

    /**
     * 数字のあとに続いたら「年式ではない」と判断する単位。
     * 「*2000 RPM*」「16-17T（スプロケットの歯数）」「15-17mm」など。
     */
    private const UNIT_WORDS = 'rpm|cc|ml|mm|cm|km|kg|kw|w|v|t|psi|mph|hp|nm|oz|in|ft|pcs|pc|pk|amp|ah';

    /**
     * 型式の英字のあとに続く形（車体記号の後半）。2つの形を認める。
     *
     *   数字2〜3（＋英字1） … JA59 / MC49 / RG95J / ZR902A / ED131
     *   数字1＋英字1        … SEL1J / SEJ6J / S1T（ヤマハの新しい型式・カワサキの旧型式）
     *
     * ★ 数字1桁のほうは末尾の英字を必須にする。「SET3」「QTY2」のような
     *   ただの語を型式として拾わないため。
     */
    private const FRAME_CODE_TAIL = '(?:\d{2,3}[A-Z]?|\d[A-Z])';

    /**
     * 車種の別名（config/ebay_model_aliases.php）。無ければ空＝その車種は収集しない。
     *
     * @return array<int, string>
     */
    public function aliases(BikeModel $model): array
    {
        $entry = config('ebay_model_aliases.'.$model->slug, []);

        // 2つの書き方を許す：
        //   ['Super Cub 110', 'JA59']
        //   ['aliases' => ['Rebel 250', 'MC49'], 'start_year' => 2017]
        $aliases = is_array($entry) ? ($entry['aliases'] ?? $entry) : [];

        return is_array($aliases) ? array_values(array_filter(array_map('trim', $aliases))) : [];
    }

    /**
     * その車種の販売年（start / end）。
     *
     * ★ bike_models の年式の列を優先し、入っていなければ別名表の start_year / end_year を使う。
     *   どちらも無ければ null（年式では判断しない）。
     *
     * @return array{start: ?int, end: ?int}
     */
    public function modelYears(BikeModel $model): array
    {
        $entry = config('ebay_model_aliases.'.$model->slug, []);
        $entry = is_array($entry) ? $entry : [];

        $start = $model->release_year ?: ($entry['start_year'] ?? null);
        $end = $model->production_end_year ?: ($entry['end_year'] ?? null);

        return [
            'start' => $start === null ? null : (int) $start,
            'end' => $end === null ? null : (int) $end,
        ];
    }

    /**
     * 1d. タイトルの年式が、その車種の販売年とまったく重ならないか。
     *
     * ★ 「1985-2016」「2004」「1985~2014」のような書き方を見る。
     *   1つでも重なる年があれば、その車種のものとして残す。
     * ★ 年式が書かれていない出品は捨てない。販売年が分からない車種でも判断しない。
     */
    public function titleIsForOtherYears(string $title, ?int $start, ?int $end, array $aliases = []): bool
    {
        if ($start === null) {
            return false;
        }

        $end ??= (int) date('Y') + 1;
        $ranges = $this->yearRangesInTitle($title, $aliases);

        if ($ranges === []) {
            return false;
        }

        foreach ($ranges as [$from, $to]) {
            if ($from <= $end && $to >= $start) {
                return false;   // 1つでも重なれば、その車種のもの
            }
        }

        return true;
    }

    /**
     * タイトルに書かれている年式の範囲を取り出す。
     *
     * 「1985-2016」「1985~2014」「2015-17」「2004」などに対応する。
     *
     * @return array<int, array{0: int, 1: int}>
     */
    public function yearRangesInTitle(string $title, array $aliases = []): array
    {
        $ranges = [];

        // 範囲（2015-2017 / 1985~2014 / 2015-17）
        if (preg_match_all('/((?:19|20)\d{2})\s*(?:-|–|—|~|〜|to)\s*((?:19|20)\d{2}|\d{2})(?![\d])/iu', $title, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                $from = (int) $hit[1];
                $to = strlen($hit[2]) === 2 ? (int) (substr((string) $from, 0, 2).$hit[2]) : (int) $hit[2];
                $ranges[] = [min($from, $to), max($from, $to)];
            }
        }

        // 単独の年式。
        // ★ 「*2000 RPM*」「1500 W」のように単位が続く数字は年式ではない
        //   （実データ：JOGのクラッチスプリング「*2000 RPM*」を年式と誤読していた）
        if (preg_match_all('/(?<![\d-])((?:19|20)\d{2})(?![\d-])(?!\s*(?:'.self::UNIT_WORDS.')\b)/i', $title, $m) > 0) {
            foreach ($m[1] as $year) {
                $ranges[] = [(int) $year, (int) $year];
            }
        }

        // 2桁の範囲（「SR400 15-17」「TDM850 92-93」）。
        // ★ 品番の一部を年式と誤読しないよう、条件を全部満たすときだけ読む：
        //     - 前後が数字・ハイフン・英字でない（0705-0406 のような品番は対象外）
        //     - 直後に単位（mm / cc / rpm / T など）が続かない
        //     - 解釈後に「後ろ ≧ 前」（99-03 のような世紀またぎも通る）
        //     - 同じタイトルに、その車種名が書かれている
        if ($aliases !== [] && $this->titleMentionsModel($title, $aliases)
            && preg_match_all('/(?<![\dA-Za-z-])(\d{2})\s*-\s*(\d{2})(?![\dA-Za-z-])(?!\s*(?:'.self::UNIT_WORDS.')\b)/i', $title, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                $from = $this->expandTwoDigitYear((int) $hit[1]);
                $to = $this->expandTwoDigitYear((int) $hit[2]);

                if ($to >= $from) {
                    $ranges[] = [$from, $to];
                }
            }
        }

        return $ranges;
    }

    /** 2桁の年式を西暦にする。50〜99 は19xx、00〜49 は20xx。 */
    private function expandTwoDigitYear(int $value): int
    {
        return $value >= 50 ? 1900 + $value : 2000 + $value;
    }

    /** 別名を持たない車種は収集しない（どの出品がその車種のものか判断できないため）。 */
    public function isCollectable(BikeModel $model): bool
    {
        return $this->aliases($model) !== [];
    }

    /**
     * 1. タイトルにその車種の名前が出てくるか。
     *
     * 「Super Cub 110」「super-cub110」「SUPERCUB 110」などの揺れを吸収する。
     * 語の切れ目は見るので、「C110」が「NC110」に当たることはない。
     *
     * @param  array<int, string>  $aliases
     */
    public function titleMentionsModel(string $title, array $aliases): bool
    {
        foreach ($aliases as $alias) {
            if (preg_match($this->aliasPattern($alias), $title) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * 1b. タイトルの車種名のそばに、排気量の違う数字が付いていないか。
     *
     * ★ 「Vino」で引くと「Yamaha Vino 125」（2004-2009の別モデル）まで当たってしまう。
     *   車種名のすぐそばの数字が、その車種の排気量と違うときは別の車種とみなす。
     *   例：ビーノ（49cc）の出品に「Vino 125」→ 別物。PCX（124cc）に「PCX150」→ 別物。
     * ★ 車名の「前」に付く書き方も見る（2026-12-10 追加）。
     *   ホーネット250（249cc）の別名「HORNET」は「CB1000 Hornet」「CB750 Hornet」にも当たり、
     *   数字が後ろに無いので排気量では落とせず、現役の兄弟車の部品が混ざっていた（実測）。
     * ★ 49cc と「50」のような表記の差は許す（±5cc）。
     *
     * @param  array<int, string>  $aliases
     */
    public function titleHasConflictingDisplacement(string $title, array $aliases, ?int $displacement): bool
    {
        if ($displacement === null || $displacement <= 0) {
            return false;
        }

        foreach ($aliases as $alias) {
            // 別名そのものに数字が入っているなら（Super Cub 110）、その数字で絞れているので見ない
            if (preg_match('/\d/', $alias) === 1) {
                continue;
            }

            $numbers = [];

            // 別名の直後の数字（「Vino 125」の 125）
            if (preg_match_all($this->aliasPattern($alias, true), $title, $matches) > 0) {
                foreach ($matches[1] ?? [] as $number) {
                    // 年式（1985 / 2023）は排気量ではない
                    if (preg_match('/^(19|20)\d{2}$/', (string) $number) === 1) {
                        continue;
                    }

                    $numbers[] = (int) $number;
                }
            }

            // 別名の直前の数字（「CB1000 Hornet」の 1000）
            foreach ($this->precedingDisplacements($title, $alias) as $number) {
                $numbers[] = $number;
            }

            foreach ($numbers as $number) {
                if (abs($number - $displacement) <= self::DISPLACEMENT_TOLERANCE) {
                    return false;   // 合っている表記が1つでもあれば、その車種のもの
                }
            }

            // 別名のそばに付いていた数字が、どれも排気量と合わない
            if ($numbers !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * 車名の「前」に付いた排気量（「CB1000 Hornet」「CB750 Hornet」「Z125 Monkey」の数字）。
     *
     * ★ 型式（「AF58 Zoomer」の AF58・「MC31 Hornet」の MC31）を排気量と読み違えないよう、
     *   排気量として通る数字を DISPLACEMENT_CLASSES に限る。型式の数字（58 / 31 / 59）は入っていない。
     * ★ 年式（1999 Hornet）も DISPLACEMENT_CLASSES に無いので通らない。
     *
     * @return array<int, int>
     */
    private function precedingDisplacements(string $title, string $alias): array
    {
        $body = $this->aliasBody($alias);
        if ($body === null) {
            return [];
        }

        // 「英字1〜5＋数字2〜4」が車名の直前にある形だけを見る（数量「2x」「10pcs」は英字が後ろなので当たらない）
        $pattern = '/(?<![A-Za-z0-9])[A-Za-z]{1,5}[\s\-]?(\d{2,4})[\s\-_]+'.$body.'(?![A-Za-z0-9])/i';

        if (preg_match_all($pattern, $title, $matches) === 0) {
            return [];
        }

        $out = [];
        foreach ($matches[1] ?? [] as $number) {
            if (in_array((int) $number, self::DISPLACEMENT_CLASSES, true)) {
                $out[] = (int) $number;
            }
        }

        return $out;
    }

    /**
     * タイトルに書かれている型式を拾う（JA59 / RG95J / RH16J / 1JR など）。
     *
     * ★ 2つの形を見る：
     *     - 英字始まり（JA59 / MC49 / RG95J / ZR902A / SEL1J）… 日本の車体記号
     *     - 数字始まり（1JR / 2RD / 5YR）… ヤマハの型式。ただし品番の頭
     *       （「1JR-11631-00」）はただの品番なので拾わない
     * ★ 拾えなければ空。画面では「型式の記載なし」と出す。
     *
     * @param  array<int, string>  $aliases
     * @param  array<int, string>  $generationCodes  その車種ページの世代として登録された型式
     *                                               （App\Services\Parts\ModelFrameYears::generationCodes）
     * @return array<int, string>
     */
    public function frameCodesInTitle(string $title, array $aliases = [], ?string $ownFrameCode = null, array $generationCodes = []): array
    {
        // ★ 車名（SR400 / GB350 など）は型式ではない。別名に当たるものは落とす。
        //   ただしその車種自身の型式（別名にも入っている RH16J など）は残す。
        $own = $ownFrameCode === null ? null : strtoupper(trim($ownFrameCode));
        $ownShape = $own === null ? null : $this->codeShape($own);
        $generations = $this->upperAll($generationCodes);

        return array_values(array_filter(
            $this->frameCodeCandidatesInTitle($title),
            function (string $code) use ($aliases, $own, $ownShape, $generations) {
                if ($code === $own) {
                    return true;
                }

                // ★ frame_years に登録された世代は、形が違っても型式として扱う。
                //   ヤマハは新旧で型式の形が変わる（シグナスX：SE12J・SE44J は 2-2-1、
                //   いまの SED8J は 3-1-1）。下の「同じ形だけ」で旧世代の型式が捨てられ、
                //   品番の世代が分からなくなっていた（2026-12-10 実測・6品番）。
                if (in_array($code, $generations, true)) {
                    return true;
                }

                if ($this->titleMentionsModel($code, $aliases)) {
                    return false;
                }

                // ヤマハの型式（1JR / 2RD）は書き方が違うので、形の比較はしない
                if (preg_match('/^\d[A-Z]{2}$/', $code) === 1) {
                    return true;
                }

                // ★ 「SR400C」「CMX250C」のような車名の変種を型式と間違えないよう、
                //   その車種の型式と同じ形のものだけを型式として扱う
                //   （JA59 と JA44 は同じ形。JA59 と SR400C は違う形）。
                return $ownShape === null || $this->codeShape($code) === $ownShape;
            },
        ));
    }

    /**
     * タイトルから「型式の形をした語」を拾う（絞り込みをしない生の候補）。
     *
     * frameCodesInTitle は、ここから車名・形違いを落としたものを返す。
     * ★ 「どの候補が絞り込みで落ちているか」を見る調査コマンド
     *   （parts:ebay-framecode-shapes）も同じ候補を見るため public。
     *
     * @return array<int, string>
     */
    public function frameCodeCandidatesInTitle(string $title): array
    {
        $codes = [];

        // 英字2〜3＋数字（FRAME_CODE_TAIL）。前後が英数字でないこと
        if (preg_match_all('/(?<![A-Za-z0-9-])([A-Z]{2,3}'.self::FRAME_CODE_TAIL.')(?![A-Za-z0-9-])/', $title, $m) > 0) {
            foreach ($m[1] as $code) {
                $codes[strtoupper($code)] = true;
            }
        }

        // ヤマハの型式（1JR / 2RD）。
        // ★ 「1WD-WE63A-00」のような品番の頭は型式ではないので、後ろにハイフンが続くものは除く
        if (preg_match_all('/(?<![A-Za-z0-9-])(\d[A-Z]{2})(?![-A-Za-z0-9])/', $title, $m) > 0) {
            foreach ($m[1] as $code) {
                $codes[strtoupper($code)] = true;
            }
        }

        return array_keys($codes);
    }

    /**
     * その車種ページの型式と違う型式「だけ」が書かれた出品か。
     *
     * ★ 型式が書かれていない出品は捨てない（多くの出品は書いていない）。
     * ★ 数字始まり（1JR 等）は品番の頭と紛らわしいので、この判定には使わない。
     * ★ frame_years に登録された世代（$generationCodes）は「その車種ページのもの」として扱う。
     *   シグナスXのように1つのページが複数世代を持つ車種で、旧世代の型式が書かれた出品を
     *   捨てないため。登録していない型式（NSR250R の MC21 など）はこれまでどおり捨てる。
     *
     * @param  array<int, string>  $aliases
     * @param  array<int, string>  $generationCodes
     */
    public function titleIsForOtherGeneration(string $title, ?string $ownFrameCode, array $aliases = [], array $generationCodes = []): bool
    {
        if ($ownFrameCode === null || trim($ownFrameCode) === '') {
            return false;
        }

        $codes = array_filter(
            $this->frameCodesInTitle($title, $aliases, $ownFrameCode, $generationCodes),
            fn (string $code) => $this->looksLikeFrameCode($code),
        );

        if ($codes === []) {
            return false;
        }

        // その車種の型式（自分＋登録された世代）が1つでも書かれていれば、その車種のもの
        $mine = $this->upperAll(array_merge([$ownFrameCode], $generationCodes));

        return array_intersect($codes, $mine) === [];
    }

    /**
     * 型式の表記を揃える（前後の空白を落として大文字に）。
     *
     * @param  array<int, string>  $codes
     * @return array<int, string>
     */
    private function upperAll(array $codes): array
    {
        return array_values(array_map(fn (string $code) => strtoupper(trim($code)), $codes));
    }

    /**
     * その語が型式（車体記号）の形か。
     *
     * ★ 「別名表に型式がそのまま入っている」行（['CB400SF','NC31',…]）を見分けるのにも使う。
     *   形の定義をここに一本化する（同じ正規表現を別の場所に持たない）。
     */
    public function looksLikeFrameCode(string $code): bool
    {
        return preg_match('/^[A-Z]{2,3}'.self::FRAME_CODE_TAIL.'$/', strtoupper(trim($code))) === 1;
    }

    /**
     * 型式の「形」。英字の数・数字の数・末尾の英字の有無で表す。
     * JA59 → 2-2-0、RH16J → 2-2-1、ZR902A → 2-3-1、SR400C → 2-3-1、SEL1J → 3-1-1。
     *
     * ★ 「形が違うせいで型式を捨てていないか」を見る調査コマンド
     *   （parts:ebay-framecode-shapes）も同じ形を見るため public。
     */
    public function codeShape(string $code): string
    {
        if (preg_match('/^([A-Z]+)(\d+)([A-Z]?)$/', strtoupper(trim($code)), $m) !== 1) {
            return 'other';
        }

        return strlen($m[1]).'-'.strlen($m[2]).'-'.($m[3] === '' ? '0' : '1');
    }

    /**
     * bike_models.model_code から車体記号を取り出す（ホンダ・8BJ-JA59 → JA59）。
     * 取り出せなければ null。
     *
     * ★ ヤマハの新しい型式（8BJ-SEL1J → SEL1J）も取り出す。
     *   「英字＋数字2〜3」の形しか見ていなかったため、NMAX・ファツィオ・AXIS Z・
     *   シグナス・トリシティなど41車種が「型式が分からない」扱いになり、
     *   「別の型式だけが書かれた出品を捨てる」規則が効いていなかった（2026-12-10 実測）。
     */
    public function frameCodeOf(?string $modelCode): ?string
    {
        $value = trim((string) preg_replace('/^.*・/u', '', (string) $modelCode));
        if ($value === '' || $value === '-') {
            return null;
        }

        $parts = preg_split('/[-\s]+/', $value) ?: [];
        $last = strtoupper(trim((string) end($parts)));

        return preg_match('/^[A-Z]{1,3}'.self::FRAME_CODE_TAIL.'$/', $last) === 1 ? $last : null;
    }

    /**
     * バイク以外のカテゴリの出品か（＝品番の根拠にしない）。
     *
     * ★ 判断材料は出品のカテゴリの親子（eBayの categoryIdPath。「6000|6028|10063|177925」）。
     *   config('ebay.motorcycle_category_id')（10063）が並びのどこかに出てくれば、バイクの部品。
     *
     * ★ カテゴリが分からない出品は false を返す（＝落とさない）。
     *   「判断できない」と「バイク以外」は別物で、分からないものを消すと、
     *   カテゴリを保存する前に集めた品番が一度に消えてしまう。
     *   refresh が categoryIdPath を取ってきて埋め、その次の見直しで判断できるようになる。
     *
     * @param  string|null  $categoryPath  ebay_part_sources.category_path（categoryIdPath）
     */
    public function isOtherCategoryListing(?string $categoryPath): bool
    {
        $root = trim((string) config('ebay.motorcycle_category_id', '10063'));
        $path = trim((string) $categoryPath);

        if ($root === '' || $path === '') {
            return false;
        }

        $ids = array_map('trim', explode('|', $path));

        if (in_array($root, $ids, true)) {
            return false;
        }

        // 親が分からない（末端のIDが1つだけ）ときも落とさない。
        // eBayの categoryIdPath は必ず親から並ぶので、1つだけの値は
        // 「古い行に末端IDだけが入っている」等の判断できない状態として扱う
        return count($ids) > 1;
    }

    /**
     * まとめ売りの出品か。
     *
     * ★ まとめ売りは「どの品番がいくらなのか」が分からないので、品番の根拠にしない。
     *   見分けは2つ：
     *     - タイトルに LOT / LOTS / BUNDLE / SET OF PARTS がある
     *     - 1つの出品から品番が3つ以上取れる
     *
     * @param  int  $partNumberCount  その出品から取れた品番の数
     */
    public function isBundleListing(string $title, int $partNumberCount = 0): bool
    {
        if ($partNumberCount >= self::BUNDLE_PART_NUMBERS) {
            return true;
        }

        // 「pilot」「slotted」に当たらないよう、語の切れ目を見る
        return preg_match('/\b(lot|lots|job lot|bundle|set of parts)\b/i', $title) === 1;
    }

    /**
     * 2. タイトルに出てくる「別の車種名・型式らしき語」の数。
     *
     * 「CB400 CB750 CBR600 VFR750」のように並ぶ出品は、どの車種のものか決められない。
     * 英字と数字が混ざった語（CB400 / JA44 / PCX160）を車種名・型式とみなして数え、
     * その車種の別名に当たるものは除く。
     *
     * @param  array<int, string>  $aliases
     */
    public function otherModelTokens(string $title, array $aliases): array
    {
        // ★ 先に純正品番を伏せる。伏せないと「16211-KAZ-000」の「KAZ-000」が
        //   「KAZ000」という車種名に見えて、別の車種名として数えられてしまう。
        //   そのぶん mentionsTooManyModels（車種名が多すぎ＝どの車種か決められない）が
        //   押し上がり、1車種しか書いていない出品まで捨てていた（2026-12-10 実測）。
        $title = $this->maskOemNumbers($title);

        // ★ 末尾の英字は2文字まで見る。1文字までだと「CBR250RR」が「CBR250R」で切れ、
        //   その車種自身の名前なのに別名と一致せず「別の車種」として数えられてしまう
        //   （Z900RS も同じ。2026-12-10 修正）。
        preg_match_all('/[A-Za-z]{1,5}[-]?\d{2,4}[A-Za-z]{0,2}/u', $title, $matches);

        $tokens = [];
        foreach ($matches[0] ?? [] as $token) {
            $key = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $token));

            // 年式（2020 など）や短すぎる語は車種名とみなさない
            if (strlen($key) < 4 || preg_match('/^(19|20)\d{2}$/', $key) === 1) {
                continue;
            }

            // その車種の別名に当たるものは数えない
            if ($this->titleMentionsModel($token, $aliases)) {
                continue;
            }

            $tokens[$key] = true;
        }

        return array_keys($tokens);
    }

    /** 2. 別の車種名が多すぎて、どの車種のものか決められない出品か。 */
    public function mentionsTooManyModels(string $title, array $aliases): bool
    {
        return count($this->otherModelTokens($title, $aliases)) >= (int) config('ebay.max_other_model_tokens', 4);
    }

    /**
     * 文中の純正品番を空白に置き換える（車種名の数え上げから外すため）。
     *
     * ★ 「品番かどうか」の判断は config('ebay.oem_number_formats') に一本化する（looksLikeOemNumber）。
     *   ここで別の正規表現を持つと、品番の形の定義が二重になる。
     * ★ 車種名（ZX-10R / CB400SF など）はどの形にも当たらないので伏せられない。
     */
    private function maskOemNumbers(string $text): string
    {
        // ハイフンでつながった英数字のかたまりだけを候補にする
        return (string) preg_replace_callback(
            '/[0-9A-Za-z]{2,6}(?:-[0-9A-Za-z]{1,6}){1,3}/u',
            fn (array $m): string => $this->looksLikeOemNumber($m[0]) ? ' ' : $m[0],
            $text
        ) ?: $text;
    }

    /**
     * 3c. ホンダのパーツコード（品番の中央3桁）が、その車種の型式と**明らかに違う**か。
     *
     *   43251-K26-900 → K26 → 表に「JB02 / JB03」だけが載っている
     *   → モンキー(49cc・AB27)の品番ではないので取り込まない
     *
     * ★ 表（config/honda_parts_codes.php）に無いパーツコードは false（＝捨てない）。
     *   「分からないもの」は今までどおり取り込んで、画面では「要確認」として出す。
     * ★ 渡す型式は ModelFrameYears::allFrameCodes（年式で絞らない全部）。
     *   年式で絞ったものを渡すと、販売年が分からない車種（CB400SF）で
     *   自分の世代の品番まで落ちてしまう。
     * ★ これは「別名が兄弟車にも当たる」取り違い（Monkey ⊂ Monkey 125）への対策。
     *   タイトルに排気量も型式も書かれていない出品は、ほかの規則では落とせない。
     *
     * @param  array<int, string>  $frameCodes  その車種が持つ型式の全部
     */
    public function partCodeIsForOtherGeneration(string $partNumber, array $frameCodes): bool
    {
        if ($frameCodes === []) {
            return false;   // 車種の型式が分からないなら「違う」とは言えない
        }

        return HondaPartsCode::matches($partNumber, $frameCodes) === false;
    }

    /**
     * 3. その車種のメーカーと違うメーカー「だけ」が使う形の品番か。
     *
     * ★ 5桁-5桁 のように複数メーカーが使う形では判断しない（取り違いを疑えないため）。
     */
    public function isForeignMakerNumber(string $number, ?string $makerSlug): bool
    {
        $maker = $this->uniqueFormatMaker($number);

        return $maker !== null && $makerSlug !== null && $maker !== $makerSlug;
    }

    /** 品番が、そのメーカーが使う純正品番の形か。 */
    public function matchesMakerFormat(string $number, ?string $makerSlug): bool
    {
        if ($makerSlug === null) {
            return false;
        }

        foreach ((array) config('ebay.oem_number_formats', []) as $format) {
            if (in_array($makerSlug, $format['makers'] ?? [], true)
                && preg_match($format['pattern'], trim($number)) === 1) {
                return true;
            }
        }

        return false;
    }

    /** 品番が、どこかのメーカーの純正品番の形か。 */
    public function looksLikeOemNumber(string $number): bool
    {
        foreach ((array) config('ebay.oem_number_formats', []) as $format) {
            if (preg_match($format['pattern'], trim($number)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * 4. 純正／社外／純正品番（ブランド不明）の分類。
     */
    public function category(string $number, ?string $brand, string $title, ?string $makerSlug): string
    {
        // 社外メーカーの名前がタイトルかBrandにあれば社外（純正品番の形でも、社外品の互換表記のことがある）
        if ($this->mentionsAftermarketBrand($title.' '.(string) $brand)) {
            return self::AFTERMARKET;
        }

        if ($this->brandIsMaker($brand, $makerSlug) && $this->matchesMakerFormat($number, $makerSlug)) {
            return self::GENUINE;
        }

        if (! $this->brandKnown($brand) && $this->looksLikeOemNumber($number)) {
            return self::GENUINE_FORMAT;
        }

        return self::AFTERMARKET;
    }

    /** ブランドが分かっているか（Unbranded・空は「分からない」）。 */
    public function brandKnown(?string $brand): bool
    {
        $brand = strtolower(trim((string) $brand));

        return $brand !== '' && ! in_array($brand, self::UNKNOWN_BRANDS, true);
    }

    /** Brand が車種のメーカーか（「Genuine Honda Parts」のような表記も拾う）。 */
    public function brandIsMaker(?string $brand, ?string $makerSlug): bool
    {
        $brand = strtolower(trim((string) $brand));
        if ($brand === '' || $makerSlug === null) {
            return false;
        }

        foreach ((array) config('ebay.maker_brand_names.'.$makerSlug, [$makerSlug]) as $name) {
            if (str_contains($brand, strtolower((string) $name))) {
                return true;
            }
        }

        return false;
    }

    /** 社外メーカーの名前が出てくるか。 */
    public function mentionsAftermarketBrand(string $text): bool
    {
        $text = strtolower($text);

        foreach ((array) config('ebay.aftermarket_brands', []) as $brand) {
            $brand = strtolower(trim((string) $brand));
            if ($brand !== '' && str_contains($text, $brand)) {
                return true;
            }
        }

        return false;
    }

    /** その形を使うメーカーが1社に決まるなら、そのメーカー。決まらなければ null。 */
    private function uniqueFormatMaker(string $number): ?string
    {
        foreach ((array) config('ebay.oem_number_formats', []) as $format) {
            if (($format['unique'] ?? false) && preg_match($format['pattern'], trim($number)) === 1) {
                return $format['makers'][0] ?? null;
            }
        }

        return null;
    }

    /**
     * 別名から照合用の正規表現を作る。
     *
     * 「Super Cub 110」→ /(?<![a-z0-9])super[\s\-_]*cub[\s\-_]*110(?![a-z0-9])/i
     *
     * ★ 英字と数字の境目でも区切りを許す。eBayのタイトルは表記がまちまちで、
     *   「SR400」と書く出品も「SR 400」と書く出品もあるため（実データで確認）。
     * ★ 語の切れ目は見るので、「PCX」が「PCX150」に当たることはない。
     */
    private function aliasPattern(string $alias, bool $captureFollowingNumber = false): string
    {
        $body = $this->aliasBody($alias);
        if ($body === null) {
            return '/(?!)/';
        }

        // 排気量を見るときは、別名の直後の数字を拾う（「Vino 125」の 125）
        $tail = $captureFollowingNumber ? '[\s\-]*(\d{2,4})(?![A-Za-z0-9])' : '(?![A-Za-z0-9])';

        return '/(?<![A-Za-z0-9])'.$body.$tail.'/i';
    }

    /**
     * 別名の本体（前後の境目を付けない形）。「SR400」→ `SR[\s\-_]*400`。
     * 取れなければ null（別名が空など）。
     */
    private function aliasBody(string $alias): ?string
    {
        $tokens = preg_split('/[^A-Za-z0-9]+/u', trim($alias), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === []) {
            return null;
        }

        // 「SR400」→「SR」「400」のように、英字と数字の境目でも分ける
        $parts = [];
        foreach ($tokens as $token) {
            foreach (preg_split('/(?<=[A-Za-z])(?=\d)|(?<=\d)(?=[A-Za-z])/', $token) ?: [$token] as $piece) {
                if ($piece !== '') {
                    $parts[] = preg_quote($piece, '/');
                }
            }
        }

        return implode('[\s\-_]*', $parts);
    }
}
