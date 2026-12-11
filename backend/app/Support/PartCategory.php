<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ModelPart;
use App\Models\PartManualInfo;

/**
 * 部品の分類（エンジン／キャブ／ブレーキ／電装／外装／足回り…）を決める。
 *
 * ■ 決め方（この順。上が強い）
 *   1. 手入力（part_manual_info.category）… 品番ごとの上書き。必ず勝つ
 *   2. 品番の前半（config/part_categories.php）… メーカーが分かるときだけ引く
 *   3. 分からなければ other（「その他」）。無理に当てない
 *
 * ■ メーカーの決め方
 *   品番だけでは決まらない形がある（5桁-5桁はスズキ・ヤマハ・カワサキ共通）。
 *   そこで次の順に見る。
 *   1. 手入力のメーカー（part_manual_info.maker。「スズキ」→ suzuki）
 *   2. 呼び出し側が知っているメーカー（車種ページなら その車種のメーカー）
 *   3. 品番の形から一意に決まるメーカー（ホンダの 5桁-3桁-3〜4桁 など。
 *      config('ebay.oem_number_formats') の unique=true の行）
 *   どれでも決まらなければ引かない＝other。
 *
 * ★ 分類の語彙は config/parts_systems.php（model_parts.system と同じキー）。増やさない。
 */
final class PartCategory
{
    public const OTHER = 'other';

    /**
     * 分類のキーとラベル、どこで決まったか。
     *
     * @param  string|null  $makerSlug  呼び出し側が知っているメーカー（車種のメーカーなど）
     * @return array{key: string, label: string, source: string}
     */
    public static function of(string $partNumber, ?string $makerSlug = null): array
    {
        $key = ModelPart::normalizePartNumber($partNumber);

        return self::decide($partNumber, $makerSlug, $key === '' ? null : PartManualInfo::forCode($key));
    }

    /**
     * 分類を決める本体（手入力の行は呼び出し側が渡す）。
     *
     * @return array{key: string, label: string, source: string}
     */
    private static function decide(string $partNumber, ?string $makerSlug, ?PartManualInfo $info): array
    {
        // 1. 手入力の上書き（分類の語彙にある値だけ）
        $manual = trim((string) ($info?->category ?? ''));
        if ($manual !== '' && self::label($manual) !== null) {
            return ['key' => $manual, 'label' => (string) self::label($manual), 'source' => 'manual'];
        }

        // 2. 品番の前半 × メーカー
        $maker = self::makerSlug($partNumber, $makerSlug, $info);
        $prefix = self::prefix($partNumber);

        if ($maker !== null && $prefix !== null) {
            $found = config('part_categories.'.$maker.'.'.$prefix);

            if (is_string($found) && self::label($found) !== null) {
                return ['key' => $found, 'label' => (string) self::label($found), 'source' => 'number'];
            }
        }

        // 3. 分からない
        return ['key' => self::OTHER, 'label' => (string) (self::label(self::OTHER) ?? 'その他'), 'source' => 'unknown'];
    }

    /**
     * 一覧用。品番をまとめて分類する（手入力の読み込みはクエリ1本）。
     *
     * @param  array<int, string>  $partNumbers
     * @return array<string, array{key: string, label: string, source: string}> 渡した表記 => 分類
     */
    public static function forCodes(array $partNumbers, ?string $makerSlug = null): array
    {
        $keyed = [];
        foreach ($partNumbers as $number) {
            $number = trim((string) $number);
            if ($number === '') {
                continue;
            }

            $keyed[$number] = ModelPart::normalizePartNumber($number);
        }

        if ($keyed === []) {
            return [];
        }

        $infos = PartManualInfo::query()
            ->whereIn('code_normalized', array_values(array_unique($keyed)))
            ->get()
            ->keyBy('code_normalized');

        $out = [];
        foreach ($keyed as $number => $key) {
            $out[$number] = self::decide($number, $makerSlug, $infos->get($key));
        }

        return $out;
    }

    /** 分類のラベル（語彙に無ければ null）。 */
    public static function label(string $key): ?string
    {
        $label = config('parts_systems.'.$key.'.label');

        return is_string($label) && $label !== '' ? $label : null;
    }

    /** 品番の前半2桁（数字で始まらない品番は null）。 */
    private static function prefix(string $partNumber): ?string
    {
        $value = (string) preg_replace('/[^0-9A-Za-z]/', '', $partNumber);

        return preg_match('/^(\d{2})/', $value, $m) === 1 ? $m[1] : null;
    }

    /**
     * メーカーのslug。決まらなければ null。
     */
    private static function makerSlug(string $partNumber, ?string $makerSlug, ?PartManualInfo $info): ?string
    {
        // 1. 手入力のメーカー名（「スズキ」「SUZUKI」→ suzuki）
        $manualMaker = self::slugFromMakerName((string) ($info?->maker ?? ''));
        if ($manualMaker !== null) {
            return $manualMaker;
        }

        // 2. 呼び出し側が知っているメーカー
        $given = trim((string) $makerSlug);
        if ($given !== '') {
            return mb_strtolower($given);
        }

        // 3. 品番の形から一意に決まるメーカー
        foreach ((array) config('ebay.oem_number_formats', []) as $format) {
            if (($format['unique'] ?? false) && preg_match($format['pattern'], trim($partNumber)) === 1) {
                return $format['makers'][0] ?? null;
            }
        }

        return null;
    }

    /** 「スズキ」「SUZUKI」→ suzuki。分からなければ null。 */
    private static function slugFromMakerName(string $name): ?string
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }

        $map = [
            'ホンダ' => 'honda', 'HONDA' => 'honda',
            'ヤマハ' => 'yamaha', 'YAMAHA' => 'yamaha',
            'スズキ' => 'suzuki', 'SUZUKI' => 'suzuki',
            'カワサキ' => 'kawasaki', 'KAWASAKI' => 'kawasaki',
        ];

        foreach ($map as $word => $slug) {
            if (mb_stripos($name, $word) !== false) {
                return $slug;
            }
        }

        return null;
    }
}
