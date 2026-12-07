<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\AftermarketFitment;

/**
 * 楽天・Yahoo!の商品説明から「社外品の適合」を取り出す。
 *
 * ■ 方針は「少なくても正しい」。推測で適合を作らない。
 *   採用するのは、次を全部満たすときだけ：
 *
 *   1. 説明文に「適合」「対応車種」「適合車種」などの見出しがあり、
 *      その見出しの範囲の中に型式が書かれている。
 *   2. その型式が「その車種の型式」である。
 *      ★ 型式は、こちらが既に持っている正解（bike_models.model_code /
 *        model_fitments.frame_code / model_parts.frame_code）だけを探す。
 *        文章から「型式らしき語」を発見する方式は採らない。
 *        そうしないと「CB250R」のような車種名を型式として拾ってしまい、
 *        「車種名だけで型式が無いものは採用しない」という条件を自分で破ることになる。
 *   3. 年式が書いてあれば、その車種の販売年と重なる。
 *      書いていなければ、年式は無しとして採る（書いていないことを推測で埋めない）。
 *   4. 「〜には付きません」「不適合」「加工が必要」の近くにある型式は採らない。
 *   5. メーカー品番が取れる（取れないものは、どの商品の適合なのか特定できないので採らない）。
 *
 * ■ 既存の抽出器との役割分担
 *   - 品番・JAN … PartsCodeExtractor（既存。手を入れない）
 *   - 全角半角の正規化・型式の形 … FitmentTextExtractor（既存）
 *   - 見出しの範囲・否定の語・年式の重なり … このクラス（新規）
 *
 *   FitmentTextExtractor は【適合型式】ラベルがある商品だけを相手にする。
 *   こちらは「適合」の見出し（■適合車種／対応車種：など）まで広げたうえで、
 *   既知の型式しか探さないことで精度を保つ。
 *
 * ■ このクラスはDBにも外部APIにも触らない。渡された文字列だけを見る。
 */
final class MallFitmentExtractor
{
    /** 採用できた */
    public const STATUS_ADOPTED = 'adopted';

    /** 適合の見出しが無い */
    public const STATUS_NO_HEADING = 'no_heading';

    /** 見出しの範囲に、その車種の型式が無い（車種名だけ・別の車種の型式など） */
    public const STATUS_NO_FRAME_CODE = 'no_frame_code';

    /** 型式はあったが、否定の語の近くだった（「〜には付きません」等） */
    public const STATUS_NEGATED = 'negated';

    /** 年式がその車種の販売年と重ならない */
    public const STATUS_YEAR_MISMATCH = 'year_mismatch';

    /** メーカー品番が取れない */
    public const STATUS_NO_PART_NUMBER = 'no_part_number';

    /** 説明文が空（モールが返さなかった） */
    public const STATUS_NO_DESCRIPTION = 'no_description';

    /** メーカーの適合表を貼っただけの商品（1車種向けの説明ではない） */
    public const STATUS_FITMENT_TABLE = 'fitment_table';

    /** 品番が純正品番の形（社外ブランドの出品でも、純正品番は社外の適合にしない） */
    public const STATUS_OEM_NUMBER = 'oem_number';

    /** 年として扱う範囲（これを外れた4桁は年式ではない） */
    private const YEAR_MIN = 1950;

    private const YEAR_MAX = 2035;

    /** 2桁の年（「17年」）を4桁に直すときの境目。これ以下なら2000年代とみなす */
    private const TWO_DIGIT_PIVOT = 40;

    /**
     * 「純正品番の形」の判定だけを借りる。
     * 形の定義（config('ebay.oem_number_formats')）を2か所に書かないため。
     */
    public function __construct(private readonly EbayPartClassifier $classifier) {}

    /**
     * 商品1件を見て、適合として採れるかを決める。
     *
     * @param  string  $name  商品名
     * @param  string  $description  商品説明（楽天 itemCaption / Yahoo! description）
     * @param  string|null  $brand  モールが返したメーカー名（Yahoo!の brand.name。楽天は null）
     * @param  array<int, string>  $knownCodes  その車種の型式（正規化済み・裸の型式）
     * @param  array<string, array{start: int|null, end: int|null}>  $frameYears  型式ごとの販売年
     *                                                                            （ModelFrameYears::yearsOf）。年式の照合はこれと行う
     * @return array{
     *     status: string,
     *     frame_codes: array<int, string>,
     *     year_start: int|null,
     *     year_end: int|null,
     *     maker: string|null,
     *     part_number: string|null,
     *     jan: string|null
     * }
     */
    public function evaluate(
        string $name,
        string $description,
        ?string $brand,
        array $knownCodes,
        array $frameYears = [],
    ): array {
        $empty = [
            'status' => self::STATUS_NO_DESCRIPTION,
            'frame_codes' => [],
            'year_start' => null,
            'year_end' => null,
            'maker' => null,
            'part_number' => null,
            'jan' => null,
        ];

        if (trim($description) === '') {
            return $empty;
        }

        // 見出しは商品名側にも書かれることがあるので、商品名＋説明文で探す
        $sections = $this->fitmentSections($name."\n".$description);
        if ($sections === []) {
            return ['status' => self::STATUS_NO_HEADING] + $empty;
        }

        $found = $this->frameCodesInSections($sections, $knownCodes);

        if ($found['codes'] === []) {
            return [
                'status' => $found['negated'] ? self::STATUS_NEGATED : self::STATUS_NO_FRAME_CODE,
            ] + $empty;
        }

        // ★ メーカーの適合表を説明文に丸ごと貼っている商品は採らない。
        //   表の1行に車種と型式が正しく並んでいても、それはその商品の適合ではない。
        //   実害の記録は FitmentTextExtractor の FITMENT_TABLE_FRAME_CODE_THRESHOLD を参照
        //   （別車種向けのプラグ MR7E-9 が採用された）。
        if ($this->looksLikeFitmentTable($found['sections'])) {
            return [
                'status' => self::STATUS_FITMENT_TABLE,
                'frame_codes' => $found['codes'],
                'year_start' => null,
                'year_end' => null,
                'maker' => null,
                'part_number' => null,
                'jan' => null,
            ];
        }

        // 年式は「型式が見つかった範囲」から読む（別の見出しの年式を混ぜない）
        $years = $this->years(implode("\n", $found['sections']));

        // ★ 年式が書いてあるなら、その型式の販売年と重なるものだけを残す。
        //   ・重なる型式が1つも無ければ、その適合ごと捨てる（「1965年」のような年式）
        //   ・販売年が分からない型式は、年式が書いてあっても採らない
        //     （確かめる材料が無いまま「合う」と言わないため）
        $codes = $found['codes'];
        if ($years['start'] !== null) {
            $codes = $this->codesWithOverlappingYears($codes, $years, $frameYears);

            if ($codes === []) {
                return [
                    'status' => self::STATUS_YEAR_MISMATCH,
                    'frame_codes' => $found['codes'],
                    'year_start' => $years['start'],
                    'year_end' => $years['end'],
                    'maker' => null,
                    'part_number' => null,
                    'jan' => null,
                ];
            }
        }

        $partNumber = $this->partNumber($name, $description, $knownCodes);
        if ($partNumber === null) {
            return [
                'status' => self::STATUS_NO_PART_NUMBER,
                'frame_codes' => $codes,
                'year_start' => $years['start'],
                'year_end' => $years['end'],
                'maker' => $this->maker($name, $brand),
                'part_number' => null,
                'jan' => null,
            ];
        }

        // ★ 純正品番の形（ホンダ 15412-MGS-D21 など）は、社外の適合にしない。
        //   ブランド欄が社外メーカー（キジマ等）でも、純正品番は純正部品の品番であって
        //   その社外メーカーの商品の品番ではない。
        //   形の定義は config('ebay.oem_number_formats') に1つだけ置いてあるので、それを使う。
        if ($this->classifier->looksLikeOemNumber($partNumber)) {
            return [
                'status' => self::STATUS_OEM_NUMBER,
                'frame_codes' => $codes,
                'year_start' => $years['start'],
                'year_end' => $years['end'],
                'maker' => $this->maker($name, $brand),
                'part_number' => $partNumber,
                'jan' => null,
            ];
        }

        return [
            'status' => self::STATUS_ADOPTED,
            'frame_codes' => $codes,
            'year_start' => $years['start'],
            'year_end' => $years['end'],
            'maker' => $this->maker($name, $brand),
            'part_number' => $partNumber,
            'jan' => PartsCodeExtractor::extractJan($name.' '.$description),
        ];
    }

    /**
     * 「適合」の見出しの範囲を取り出す。
     *
     * 範囲は「見出しの直後」から、次の見出しらしきもの（別の【】ラベル・■●◆などの記号・
     * 空行）まで。見つからなければ config('mall_fitments.section_chars') 文字まで。
     *
     * ★ 見出しが無い商品は、そもそも相手にしない（汎用品の除外フィルタとして働く）。
     *
     * @return array<int, string>
     */
    public function fitmentSections(string $text): array
    {
        $text = $this->normalize($text);
        if ($text === '') {
            return [];
        }

        $headings = (array) config('mall_fitments.headings', []);
        $limit = max(40, (int) config('mall_fitments.section_chars', 400));

        // 長い見出しから先に当てる（「適合車種」を「適合」で切ってしまわないため）
        usort($headings, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        $pattern = implode('|', array_map(fn (string $h) => preg_quote($h, '/'), array_filter($headings)));
        if ($pattern === '') {
            return [];
        }

        // 見出しの前後にある飾り（【】［］[]■●◆◎★・: ：）は読み飛ばす。
        //
        // ★ 直前が「不」「非」「未」「要」のときは見出しにしない。
        //   そうしないと「不適合：MC49」の「適合」を見出しとして拾い、
        //   範囲（MC49）に否定の語が入らないまま採用してしまう
        //   （否定の語は見出しの手前にあるので、範囲の中を見ても気づけない）。
        $re = '/[【\[［■●◆◎★☆\*\s]*(?<![不非未要])('.$pattern.')[】\]］]?\s*[:：]?/u';

        if (preg_match_all($re, $text, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }

        $sections = [];

        foreach ($matches[0] as $match) {
            $start = (int) $match[1] + strlen($match[0]);
            $rest = substr($text, $start);
            if ($rest === '' || $rest === false) {
                continue;
            }

            $sections[] = mb_substr($this->cutAtNextHeading($rest), 0, $limit);
        }

        return array_values(array_filter(array_map('trim', $sections), fn (string $s) => $s !== ''));
    }

    /**
     * 既知の型式が、見出しの範囲の中に「語として」出てくるかを見る。
     * 否定の語の近くにあるものは採らない。
     *
     * @param  array<int, string>  $sections
     * @param  array<int, string>  $knownCodes
     * @return array{codes: array<int, string>, negated: bool, sections: array<int, string>}
     */
    public function frameCodesInSections(array $sections, array $knownCodes): array
    {
        $codes = [];
        $hitSections = [];
        $negated = false;

        foreach ($sections as $section) {
            $haystack = strtoupper($this->normalize($section));
            $hit = false;

            foreach ($knownCodes as $code) {
                $code = strtoupper(trim($code));
                if ($code === '') {
                    continue;
                }

                // 語の切れ目を見る（車台番号 LC6DS12EZ01100001 の中の DS12E は拾わない）
                $re = '/(?<![A-Z0-9\-])'.preg_quote($code, '/').'(?![A-Z0-9\-])/u';
                if (preg_match_all($re, $haystack, $m, PREG_OFFSET_CAPTURE) < 1) {
                    continue;
                }

                $clean = false;
                foreach ($m[0] as $occurrence) {
                    if ($this->isNegated($haystack, (int) $occurrence[1], strlen($occurrence[0]))) {
                        $negated = true;

                        continue;
                    }
                    $clean = true;
                }

                if ($clean && ! in_array($code, $codes, true)) {
                    $codes[] = $code;
                    $hit = true;
                }
            }

            if ($hit) {
                $hitSections[] = $section;
            }
        }

        return ['codes' => $codes, 'negated' => $negated && $codes === [], 'sections' => $hitSections];
    }

    /**
     * 適合の範囲が「1車種向けの説明」ではなく「メーカーの適合表の貼り付け」に見えるか。
     *
     * 見分けは、範囲に出てくる型式らしき語の数。1商品が正当に持つ型式は、
     * 年式違い・グレード違いを含めても数個までで、適合表には無関係な車種の型式が何十個も並ぶ。
     * 数え方は既存の FitmentTextExtractor（英字2＋数字2＋任意英字）に合わせる。
     *
     * @param  array<int, string>  $sections
     */
    public function looksLikeFitmentTable(array $sections): bool
    {
        $max = max(1, (int) config('mall_fitments.max_frame_codes_in_section', 6));

        $tokens = [];
        foreach ($sections as $section) {
            foreach (FitmentTextExtractor::distinctFrameCodeTokens($section) as $token) {
                $tokens[$token] = true;
            }
        }

        return count($tokens) >= $max;
    }

    /**
     * 型式が書かれていた位置の近くに、否定の語があるか。
     *
     * 「XX には付きません」「※JA44は不適合」「加工が必要」のような書き方を外すためのもの。
     * 前後 config('mall_fitments.negative_window') 文字を見る。
     */
    public function isNegated(string $text, int $offset, int $length): bool
    {
        $window = max(0, (int) config('mall_fitments.negative_window', 40));
        $words = (array) config('mall_fitments.negative_words', []);

        $from = max(0, $offset - $window);
        $around = substr($text, $from, ($offset - $from) + $length + $window);

        foreach ($words as $word) {
            if ($word !== '' && mb_stripos($around, (string) $word) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * 年式を読む。
     *
     * 読むのは次の2つの形だけ。文章中の4桁の数字を片っ端から年と見なすと
     * 「2000円」「全長2000mm」まで年式になってしまう。
     *   - 「2017年」（4桁＋年）
     *   - 「2017-2023」「2017〜2023」（4桁と4桁を記号でつないだもの）
     *   - 「17年」（2桁＋年）。40以下なら2000年代とみなす
     *
     * 複数あれば最小と最大を範囲とする。1つも無ければ両方 null。
     *
     * @return array{start: int|null, end: int|null}
     */
    public function years(string $text): array
    {
        $text = $this->normalize($text);
        $years = [];

        // 4桁＋年
        if (preg_match_all('/(?<![0-9])(\d{4})\s*年/u', $text, $m) >= 1) {
            foreach ($m[1] as $value) {
                $years[] = (int) $value;
            }
        }

        // 4桁と4桁を記号でつないだもの
        if (preg_match_all('/(?<![0-9])(\d{4})\s*[〜~\-–—－]\s*(\d{4})(?![0-9])/u', $text, $m) >= 1) {
            foreach ([$m[1], $m[2]] as $group) {
                foreach ($group as $value) {
                    $years[] = (int) $value;
                }
            }
        }

        // 2桁＋年
        if (preg_match_all('/(?<![0-9])(\d{2})\s*年/u', $text, $m) >= 1) {
            foreach ($m[1] as $value) {
                $value = (int) $value;
                $years[] = $value <= self::TWO_DIGIT_PIVOT ? 2000 + $value : 1900 + $value;
            }
        }

        $years = array_values(array_filter($years, fn (int $y) => $y >= self::YEAR_MIN && $y <= self::YEAR_MAX));

        if ($years === []) {
            return ['start' => null, 'end' => null];
        }

        return ['start' => min($years), 'end' => max($years)];
    }

    /**
     * 読み取った年式と販売年が重なる型式だけを返す。
     *
     * ★ 販売年が分からない型式は返さない（確かめる材料が無いまま「合う」と言わないため）。
     *   指示どおり「販売年が不明な車種は、年式があっても採用しない」。
     *
     * @param  array<int, string>  $codes
     * @param  array{start: int|null, end: int|null}  $years  説明文に書かれていた年式
     * @param  array<string, array{start: int|null, end: int|null}>  $frameYears  型式ごとの販売年
     * @return array<int, string>
     */
    public function codesWithOverlappingYears(array $codes, array $years, array $frameYears): array
    {
        if ($years['start'] === null) {
            return $codes;
        }

        $foundEnd = $years['end'] ?? $years['start'];

        $out = [];
        foreach ($codes as $code) {
            $sold = $frameYears[strtoupper($code)] ?? null;

            if ($sold === null || $sold['start'] === null) {
                continue;   // 販売年が分からない型式は採らない
            }

            $soldEnd = $sold['end'] ?? self::YEAR_MAX;

            if ($years['start'] <= $soldEnd && $foundEnd >= $sold['start']) {
                $out[] = $code;
            }
        }

        return $out;
    }

    /**
     * メーカー名。
     *
     * ★ 表記は config('mall_fitments.makers') のキー（カタカナ）に統一する。
     *   モールが返したメーカー名（Yahoo!の brand.name）も、そのままでは使わない。
     *   Yahoo!は「KITACO」と返してくるので、表を通して「キタコ」に直す
     *   （直さないと KITACO と キタコ が別のメーカーとして並ぶ）。
     * ★ 表に無いブランド名は、返ってきた文字列をそのまま使う（モールが言っている事実）。
     *   商品名からも分からなければ null（商品名から推測はしない）。
     */
    public function maker(string $name, ?string $brand = null): ?string
    {
        $brand = trim((string) $brand);

        if ($brand !== '') {
            return $this->canonicalMaker($brand) ?? mb_substr($brand, 0, 50);
        }

        return $this->canonicalMaker($name);
    }

    /**
     * 表記ゆれの表（config('mall_fitments.makers')）に当てはまるメーカー名を返す。
     * 当てはまらなければ null。
     */
    public function canonicalMaker(string $text): ?string
    {
        $haystack = strtoupper($this->normalize($text));
        if ($haystack === '') {
            return null;
        }

        foreach ((array) config('mall_fitments.makers', []) as $canonical => $aliases) {
            foreach ((array) $aliases as $alias) {
                if ($this->mentionsAlias($haystack, (string) $alias)) {
                    return mb_substr((string) $canonical, 0, 50);
                }
            }
        }

        return null;
    }

    /**
     * メーカー名の表記が、商品名（やブランド欄）に出てくるか。
     *
     * ★ 英数字だけの表記は語の切れ目を見る。見ないと「ENGINE COVER」の中の「OVER」に
     *   当たって、オーヴァーレーシングの商品だと誤判定する。
     *   日本語の表記には語の切れ目が無いので、そのまま含まれるかを見る。
     */
    private function mentionsAlias(string $haystackUpper, string $alias): bool
    {
        $alias = strtoupper($this->normalize($alias));
        if ($alias === '') {
            return false;
        }

        if (preg_match("/^[A-Z0-9.'&\\- ]+$/", $alias) === 1) {
            return preg_match('/(?<![A-Z0-9])'.preg_quote($alias, '/').'(?![A-Z0-9])/u', $haystackUpper) === 1;
        }

        return str_contains($haystackUpper, $alias);
    }

    /**
     * メーカー品番。
     *
     * 探す順は「商品名 → 説明文の品番ラベル」。
     * 説明文の全文から拾わないのは、適合の範囲に書かれた別の品番
     * （純正品番・別の車種向けの品番）を、その商品の品番として取ってしまうため。
     *
     * @param  array<int, string>  $knownCodes  その車種の型式（品番と間違えないため）
     */
    public function partNumber(string $name, string $description, array $knownCodes = []): ?string
    {
        $candidates = array_filter([
            PartsCodeExtractor::extractPartNumber($name),
            $this->labelledPartNumber($description),
        ]);

        foreach ($candidates as $candidate) {
            $candidate = $this->stripTrailingLabel($candidate);

            if ($this->usablePartNumber($candidate, $knownCodes)) {
                return mb_substr(trim($candidate), 0, 40);
            }
        }

        return null;
    }

    /**
     * 品番の後ろにくっついた次の見出しを落とす。
     *
     * 実データ（2026-12-07 の本番 dry-run）:
     *   「品番：EGH021JANコード：4547…」→ EGH021JAN として拾ってしまっていた
     *   「品番：EHZ2729BKJANコード…」  → EHZ2729BK が正
     *
     * 品番の文字種（英数字とハイフン）が続くかぎり拾うため、次の見出しが英字で始まると
     * そのまま繋がってしまう。日本語の見出し（「重量」等）は文字種が違うので勝手に切れる。
     * 繋がりうるのは JAN（JANコード）だけなので、そこだけを落とす。
     */
    public function stripTrailingLabel(string $value): string
    {
        $value = trim($value);

        $stripped = (string) preg_replace('/JAN(?:CODE)?$/iu', '', $value);

        // 落とした結果が品番として短すぎるなら、落とさない（元が「JAN...」という品番のとき）
        return strlen(AftermarketFitment::normalize($stripped)) >= 6 ? $stripped : $value;
    }

    /** 説明文の「品番：XXXX」から拾う（ラベルがあるものだけ）。 */
    private function labelledPartNumber(string $description): ?string
    {
        $text = $this->normalize($description);

        if (preg_match('/(?:品番|型番|商品コード|メーカー品番|Part ?No\.?)\s*[:：]?\s*([A-Za-z0-9][A-Za-z0-9_\-]{4,})/u', $text, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * 品番として使える値か。
     *
     * ★ 型式（JA59 等）は品番ではない。「型式が書いてある」ことを採用条件にしているので、
     *   型式をそのまま品番として保存してしまうと、適合も品番も同じ値になってしまう。
     *
     * @param  array<int, string>  $knownCodes
     */
    private function usablePartNumber(string $value, array $knownCodes): bool
    {
        $normalized = AftermarketFitment::normalize($value);

        if (strlen($normalized) < 6 || strlen($normalized) > 40) {
            return false;
        }

        // 数字が1つも無いものは品番ではない
        if (preg_match('/\d/', $normalized) !== 1) {
            return false;
        }

        foreach ($knownCodes as $code) {
            if ($normalized === AftermarketFitment::normalize((string) $code)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 見出しの範囲を、次の見出しらしきところで切る。
     *
     * 切る目印は、別の【】［］ラベル・■●◆◎★の記号・空行。
     * どれも無ければそのまま返す（呼び出し側が文字数で切る）。
     */
    private function cutAtNextHeading(string $text): string
    {
        if (preg_match('/[【\[［■●◆◎★☆]|\R\s*\R/u', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            $cut = (int) $m[0][1];
            if ($cut > 0) {
                return substr($text, 0, $cut);
            }
        }

        return $text;
    }

    /** 全角英数記号を半角へ寄せる（空白は語の切れ目に使うので消さない）。 */
    private function normalize(string $text): string
    {
        return mb_convert_kana($text, 'a');
    }
}
