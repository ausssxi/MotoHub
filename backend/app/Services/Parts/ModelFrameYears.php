<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\BikeModel;
use App\Models\ModelFitment;
use App\Models\ModelPart;
use App\Support\MallSearchLink;

/**
 * 型式ごとの販売年と、「その車種ページに出してよい型式」を1か所で決める。
 *
 * ■ なぜ要るか
 *   1つの車種ページ（nameplate）には、世代の違う型式がぶら下がる。
 *   例：レブル250 のページは MC49（2017年〜）だが、model_fitments には
 *   旧CMX250 の MC13（1990年〜）も入っている。
 *   「CR6HSA は MC13 のプラグ」は事実なので保存はするが、
 *   2017年〜のページに MC13 の適合を出すと、別の世代のものを出すことになる。
 *
 * ■ 2つの役割
 *   1. yearsOf()          … 型式 => 販売年。取り込み時に「年式が重なるか」を見るのに使う
 *   2. displayableCodes() … その車種ページに出してよい型式
 *
 * ■ 表示してよいかの判定（displayableCodes）
 *   ★ 「現行の世代だけ」ではない。**その型式の販売年が、車種の販売年（start_year〜）と
 *     重なるか**で決める。だから1つのページに複数の世代が並ぶことはある
 *     （モンキー125 は JB05 と JB03 の両方が 2022年〜 と重なるので、両方出す）。
 *   ★ 年式が分からない型式は出さない。終わりが開いた curated データ（「2018/02〜」）だけでは、
 *     旧世代と現行を区別できないため（モンキー125 の JB02 がその形）。
 *     出なかった型式は parts:mall-fitments の出力に「保存のみ」と出るので、
 *     根拠が分かったものを config に足していく。
 *
 * ■ 年式の出どころ（この順で強い）
 *   1. config/ebay_model_aliases.php の frame_years（手で足す正。旧世代の終わりを書ける）
 *   2. model_fitments / model_parts の year_range（内田が確かめた curated データ）
 *   3. その車種自身の型式（bike_models.model_code）は、車種の販売年を使う
 *
 *   2 を混ぜるのは、旧世代の年式が既にそこに入っているため（手で写すと二重管理になる）。
 *   ただし 2 は終わりが開いている行が多いので、**表示の許可には使わない**
 *   （取り込み時の年式チェックにだけ使う）。表示を許すのは 1 と 3 だけ。
 *
 * ■ 年式の根拠をどこに書くか
 *   frame_years の各行には、その年式の根拠をコメントで併記する。根拠に使えるのは：
 *     - model_fitments / model_parts の year_range（内田が確かめた行。いちばん手近な根拠）
 *     - 型式の規制記号（2BJ＝平成28年規制／8BJ＝令和2年規制 など）。
 *       同じ車名で規制記号が変わっていれば、そこが世代の切れ目だと分かる
 *     - メーカーの発表（プレスリリース・諸元表）
 *   根拠が無い年式は書かない（書けば「分かっている」ことになってしまう）。
 */
final class ModelFrameYears
{
    /** 年式の上限（終わりが書かれていない＝現行とみなすときに使う） */
    private const OPEN_END = 2035;

    public function __construct(private readonly EbayPartClassifier $classifier) {}

    /**
     * 型式 => 販売年（取り込み時の年式チェック用）。
     *
     * @return array<string, array{start: int|null, end: int|null}>
     */
    public function yearsOf(BikeModel $model): array
    {
        $out = [];

        // 3. その車種自身の型式は、車種の販売年
        $modelYears = $this->classifier->modelYears($model);
        foreach ($this->codesOf((string) MallSearchLink::normalizeModelCode($model->model_code)) as $code) {
            $out[$code] = $modelYears;
        }

        // 2. curated な year_range（弱い。上書きされてよい）
        foreach ($this->curatedRanges($model) as $code => $years) {
            $out[$code] ??= $years;
        }

        // 1. config の frame_years（いちばん強い）
        foreach ($this->configuredYears($model) as $code => $years) {
            $out[$code] = $years;
        }

        return $out;
    }

    /**
     * その車種ページに出してよい型式。
     *
     * 判定は「その型式の販売年が、車種の販売年（start_year〜）と重なるか」。
     * 現行の1世代だけに絞るのではないので、重なる世代が複数あれば複数出る
     * （モンキー125：JB05 と JB03 はどちらも 2022年〜 と重なる）。
     *
     * 出してよいのは次の2つ：
     *   - その車種自身の型式（bike_models.model_code）
     *   - config の frame_years に書かれていて、年式がその車種の販売年と重なる型式
     *
     * ★ curated な year_range は使わない（終わりが開いていて、旧世代が現行と重なって見えるため）。
     *   config に書いていない型式は出さない。出なくなった型式は、
     *   parts:mall-fitments の出力に「保存のみ」として出るので、そこを見て config に足せる。
     *
     * @return array<int, string>
     */
    public function displayableCodes(BikeModel $model): array
    {
        $out = [];

        foreach ($this->codesOf((string) MallSearchLink::normalizeModelCode($model->model_code)) as $code) {
            $out[$code] = true;
        }

        $modelYears = $this->classifier->modelYears($model);

        foreach ($this->configuredYears($model) as $code => $years) {
            if ($this->overlaps($years, $modelYears)) {
                $out[$code] = true;
            } else {
                // config で「別の世代」と分かっているものは、車種自身の型式でも出さない
                unset($out[$code]);
            }
        }

        return array_keys($out);
    }

    /**
     * その車種ページの世代として扱う型式（取り込み時の照合に使う）。
     *
     *   - その車種自身の型式（bike_models.model_code から規制記号を落としたもの）
     *   - config の frame_years のうち、年式がその車種の販売年と重なるもの
     *
     * ★ 出品タイトルにこれが書かれていても「別の世代」として捨てない。
     *   また、形が違っても型式として拾う（EbayPartClassifier::frameCodesInTitle）。
     *   シグナスXのように1つのページが複数世代を持ち、かつ新旧で型式の形が変わる車種のため。
     * ★ displayableCodes との違いは2つ。
     *     1. 照合に使うので、規制記号を落とした形（2BJ-SED8J → SED8J）で返す
     *     2. 車種自身の型式は必ず含める（販売年が分からなくても、その車種の型式ではある）
     *   「画面に出してよいか」は displayableCodes、「その車種のものとして取り込むか」はこちら。
     * ★ 重なりを見るので、販売年の分からない車種では frame_years を足しても広がらない
     *   （NSR250R は MC21 を登録しているが、ページの販売年と重ならないので旧世代のまま捨てる）。
     *
     * @return array<int, string>
     */
    public function generationCodes(BikeModel $model): array
    {
        $out = [];

        $own = $this->classifier->frameCodeOf($model->model_code);
        if ($own !== null) {
            $out[$own] = true;
        }

        $modelYears = $this->classifier->modelYears($model);

        foreach ($this->configuredYears($model) as $code => $years) {
            if ($this->overlaps($years, $modelYears)) {
                $out[$code] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * その車種が持つ型式の全部（年式は見ない）。
     *
     *   - bike_models.model_code の車体記号（規制記号を落としたもの）
     *   - config の frame_years のキー（世代として書いたもの。年式が重なるかは見ない）
     *   - 別名表に型式そのものが入っている行（['CB400SF','NC31','NC39','NC42']）
     *
     * ★ generationCodes との違い：**年式の重なりを見ない**。
     *   「この車種が持ちうる型式」の全部なので、
     *     ・品番ページの「型式が一致」の判定（HondaPartsCode::matches）
     *     ・ホンダのパーツコードが別世代の品番を捨てる判定
     *   のように「**違うと言い切ってよいか**」を見るときに使う。
     *   年式で絞った generationCodes を使うと、販売年が分からない車種
     *   （CB400SF は start_year が無い）で自分の型式まで落ちてしまう。
     *
     * @return array<int, string>
     */
    public function allFrameCodes(BikeModel $model): array
    {
        $codes = [$this->classifier->frameCodeOf($model->model_code)];

        foreach (array_keys($this->configuredYears($model)) as $frameCode) {
            $codes[] = (string) $frameCode;
        }

        foreach ($this->classifier->aliases($model) as $alias) {
            if ($this->classifier->looksLikeFrameCode($alias)) {
                $codes[] = $alias;
            }
        }

        return array_values(array_unique(array_filter(array_map(
            fn ($code) => $code === null ? '' : mb_strtoupper(trim((string) $code)),
            $codes
        ))));
    }

    /**
     * 2つの年式の範囲が重なるか。
     *
     * 開始が分からないほうは「重なるとは言えない」として false
     * （分からないものを現行として出さないため）。
     *
     * @param  array{start: int|null, end: int|null}  $a
     * @param  array{start: int|null, end: int|null}  $b
     */
    public function overlaps(array $a, array $b): bool
    {
        if ($a['start'] === null || $b['start'] === null) {
            return false;
        }

        return $a['start'] <= ($b['end'] ?? self::OPEN_END)
            && ($a['end'] ?? self::OPEN_END) >= $b['start'];
    }

    /**
     * config/ebay_model_aliases.php の frame_years。
     *
     *   'rebel-250' => [
     *       'aliases' => ['Rebel 250', 'MC49'],
     *       'start_year' => 2017,
     *       'frame_years' => ['MC49' => [2017, null], 'MC13' => [1985, 2016]],
     *   ]
     *
     * @return array<string, array{start: int|null, end: int|null}>
     */
    public function configuredYears(BikeModel $model): array
    {
        $entry = config('ebay_model_aliases.'.$model->slug, []);
        $frameYears = is_array($entry) ? ($entry['frame_years'] ?? []) : [];

        $out = [];
        foreach (is_array($frameYears) ? $frameYears : [] as $code => $years) {
            $code = strtoupper(trim((string) $code));
            if ($code === '' || ! is_array($years)) {
                continue;
            }

            $out[$code] = [
                'start' => isset($years[0]) ? (int) $years[0] : null,
                'end' => isset($years[1]) && $years[1] !== null ? (int) $years[1] : null,
            ];
        }

        return $out;
    }

    /**
     * model_fitments / model_parts の year_range から読んだ型式ごとの年式。
     *
     * 「2017/04〜」「2007/09〜2012/04」のような表記を西暦の範囲にする。
     * 1つの行が「8BJ-JA59/JA61」のように複数の型式を持つときは、同じ年式を両方に入れる。
     *
     * @return array<string, array{start: int|null, end: int|null}>
     */
    public function curatedRanges(BikeModel $model): array
    {
        $rows = [];

        foreach (ModelFitment::where('bike_model_id', $model->id)->get(['frame_code', 'year_range']) as $row) {
            $rows[] = [(string) $row->frame_code, (string) $row->year_range];
        }
        foreach (ModelPart::where('bike_model_id', $model->id)->get(['frame_code', 'year_range']) as $row) {
            $rows[] = [(string) $row->frame_code, (string) $row->year_range];
        }

        $out = [];

        foreach ($rows as [$frameCode, $yearRange]) {
            $years = $this->parseYearRange($yearRange);
            if ($years['start'] === null) {
                continue;
            }

            foreach ($this->codesOf($frameCode) as $code) {
                // 同じ型式が複数の行に出たら、いちばん早い開始といちばん遅い終わりに広げる
                if (! isset($out[$code])) {
                    $out[$code] = $years;

                    continue;
                }

                $out[$code] = [
                    'start' => min($out[$code]['start'], $years['start']),
                    'end' => ($out[$code]['end'] === null || $years['end'] === null)
                        ? null
                        : max($out[$code]['end'], $years['end']),
                ];
            }
        }

        return $out;
    }

    /**
     * 「2017/04〜2023/03」→ [2017, 2023]、「2017/04〜」→ [2017, null]。
     * 読めなければ両方 null。
     *
     * @return array{start: int|null, end: int|null}
     */
    public function parseYearRange(string $value): array
    {
        $value = trim(mb_convert_kana($value, 'a'));
        if ($value === '') {
            return ['start' => null, 'end' => null];
        }

        if (preg_match_all('/(?<![0-9])((?:19|20)\d{2})/u', $value, $m) < 1) {
            return ['start' => null, 'end' => null];
        }

        $years = array_map('intval', $m[1]);
        $start = $years[0];

        // 「〜」で終わっている（＝現行）なら終わりは開いたまま
        $hasRange = preg_match('/[〜~\-–—－]/u', $value) === 1;
        $end = count($years) >= 2 ? max($years) : ($hasRange ? null : $start);

        return ['start' => $start, 'end' => $end];
    }

    /**
     * 「2BK-DS11A/8BK-DN12B」→ [DS11A, DN12B]（規制記号を落として分割）。
     *
     * @return array<int, string>
     */
    private function codesOf(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        return FitmentTextExtractor::normalizeFrameCodesForMatching($raw);
    }
}
