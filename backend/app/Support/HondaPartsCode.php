<?php

declare(strict_types=1);

namespace App\Support;

/**
 * ホンダ純正品番の中央3桁（パーツコード）から、その品番が使われる型式を引く。
 *
 *   16211-KAZ-000 → KAZ → ['MC22', 'NC31', 'NC39']
 *
 * 表は config/honda_parts_codes.php（確実なものだけを手で入れる）。
 * 表に無いパーツコードは null を返す＝「分からない」。分からないものを「違う」とは言わない。
 *
 * ★ 型式の一致を見るのは「車種を消すため」ではなく「要確認と区別するため」。
 *   KAZ のように本当に複数世代で共通の品番があるので、合わないものも残して印を付ける。
 */
final class HondaPartsCode
{
    /** ホンダ純正品番の形（5桁-3桁-3〜4桁） */
    private const SHAPE = '/^(\d{5})-([0-9A-Z]{3})-([0-9A-Z]{3,4})$/i';

    /** 中央3桁（パーツコード）。ホンダの形でなければ null。 */
    public static function of(string $partNumber): ?string
    {
        $value = PartNumber::normalize($partNumber);

        return preg_match(self::SHAPE, $value, $m) === 1 ? mb_strtoupper($m[2]) : null;
    }

    /**
     * そのパーツコードが使われる型式。表に無ければ null（＝分からない）。
     *
     * @return array<int, string>|null
     */
    public static function frameCodes(string $partNumber): ?array
    {
        $code = self::of($partNumber);
        if ($code === null) {
            return null;
        }

        $codes = config('honda_parts_codes.'.$code);

        if (! is_array($codes) || $codes === []) {
            return null;
        }

        return array_values(array_map(fn ($v) => mb_strtoupper(trim((string) $v)), $codes));
    }

    /**
     * 品番とその車種の型式が合っているか。
     *
     *   true  … 表にあり、型式が一致した
     *   false … 表にあり、型式が一致しなかった
     *   null  … 表に無い（分からない）
     *
     * @param  array<int, string>  $modelFrameCodes  その車種の型式（複数世代ありうる）
     */
    public static function matches(string $partNumber, array $modelFrameCodes): ?bool
    {
        $allowed = self::frameCodes($partNumber);
        if ($allowed === null) {
            return null;
        }

        foreach ($modelFrameCodes as $code) {
            $code = mb_strtoupper(trim((string) $code));
            if ($code !== '' && in_array($code, $allowed, true)) {
                return true;
            }
        }

        return false;
    }
}
