<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\BikeModel;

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
     * 車種の別名（config/ebay_model_aliases.php）。無ければ空＝その車種は収集しない。
     *
     * @return array<int, string>
     */
    public function aliases(BikeModel $model): array
    {
        $aliases = config('ebay_model_aliases.'.$model->slug, []);

        return is_array($aliases) ? array_values(array_filter(array_map('trim', $aliases))) : [];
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
     * 1b. タイトルの車種名の直後に、排気量の違う数字が付いていないか。
     *
     * ★ 「Vino」で引くと「Yamaha Vino 125」（2004-2009の別モデル）まで当たってしまう。
     *   車種名のすぐ後ろの数字が、その車種の排気量と違うときは別の車種とみなす。
     *   例：ビーノ（49cc）の出品に「Vino 125」→ 別物。PCX（124cc）に「PCX150」→ 別物。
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

            // 別名の直後の数字を見る
            if (preg_match_all($this->aliasPattern($alias, true), $title, $matches) === 0) {
                continue;
            }

            $numbers = [];
            foreach ($matches[1] ?? [] as $number) {
                // 年式（1985 / 2023）は排気量ではない
                if (preg_match('/^(19|20)\d{2}$/', (string) $number) === 1) {
                    continue;
                }

                if (abs((int) $number - $displacement) <= self::DISPLACEMENT_TOLERANCE) {
                    return false;   // 合っている表記が1つでもあれば、その車種のもの
                }

                $numbers[] = $number;
            }

            // 別名の後ろに付いていた数字が、どれも排気量と合わない
            return $numbers !== [];
        }

        return false;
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
        preg_match_all('/[A-Za-z]{1,5}[-]?\d{2,4}[A-Za-z]?/u', $title, $matches);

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
        $tokens = preg_split('/[^A-Za-z0-9]+/u', trim($alias), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === []) {
            return '/(?!)/';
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

        // 排気量を見るときは、別名の直後の数字を拾う（「Vino 125」の 125）
        $tail = $captureFollowingNumber ? '[\s\-]*(\d{2,4})(?![A-Za-z0-9])' : '(?![A-Za-z0-9])';

        return '/(?<![A-Za-z0-9])'.implode('[\s\-_]*', $parts).$tail.'/i';
    }
}
