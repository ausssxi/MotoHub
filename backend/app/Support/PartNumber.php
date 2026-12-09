<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Parts\PartsCodeExtractor;

/**
 * 検索語が「品番（またはJAN）」かどうかの判定と、その正規化。
 *
 * 品番で来たときだけ、楽天＋Yahoo! を横断して価格順に並べる経路へ回す（通常のキーワード検索は従来のまま）。
 * 判定は**きつめ**にしている。キーワード検索を品番と誤判定すると、
 * 「バイク」前置とジャンル絞りが外れて関係ない商品が混ざるため。
 *
 * 弾くもの:
 *   - ハイフンの無い語（CB400SF など）
 *   - 6文字未満（MT-09 など）
 *   - 車種名・車体型式（YZF-R25 / 2BL-RN52J）… 判定は PartsCodeExtractor と共有
 *   - 空白を含む語（「マフラー CBR250RR」などの通常キーワード）
 */
final class PartNumber
{
    /** 品番として扱う長さの下限・上限 */
    private const MIN_LENGTH = 6;

    private const MAX_LENGTH = 30;

    /** 英数字のかたまりがハイフンで2〜5個つながった形（16211-KAZ-000 / 5YR-H5540-00 / NTB-1234） */
    private const SHAPE = '/^[0-9A-Z]+(?:-[0-9A-Z]+){1,4}$/';

    /** JAN（13桁） */
    private const JAN = '/^\d{13}$/';

    /**
     * 比較・キャッシュキー用の正規化。
     * 全角英数→半角、全角マイナス・ダッシュ類→半角ハイフン、大文字化、前後の空白を落とす。
     */
    public static function normalize(string $raw): string
    {
        $value = mb_convert_kana(trim($raw), 'as');
        // 全角マイナス(U+FF0D)・マイナス記号(U+2212)・各種ダッシュを半角ハイフンへ寄せる。
        // ★ 長音符（ー・U+30FC）は変換しない。「マフラー」が「マフラ-」になってしまう。
        $value = (string) preg_replace('/[\x{FF0D}\x{2212}\x{2010}-\x{2015}]/u', '-', $value);

        return mb_strtoupper(trim($value));
    }

    /** 品番（またはJAN）の形をしているか。 */
    public static function looksLike(string $raw): bool
    {
        $value = self::normalize($raw);

        if ($value === '' || preg_match('/\s/u', $value)) {
            return false;
        }

        if (self::isJan($value)) {
            return true;
        }

        $length = strlen($value);
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            return false;
        }

        if (! preg_match(self::SHAPE, $value)) {
            return false;
        }

        // 数字を1つも含まない語（ABC-DEF など）は品番と見なさない
        if (! preg_match('/\d/', $value)) {
            return false;
        }

        // 車種名・車体型式は品番ではない（判定は PartsCodeExtractor と共有）
        return ! PartsCodeExtractor::isVehicleOrModelCode($value);
    }

    /** JAN（13桁）か。 */
    public static function isJan(string $raw): bool
    {
        return (bool) preg_match(self::JAN, self::normalize($raw));
    }

    /**
     * 「自前のデータに入っている値が、品番として扱える形か」。
     *
     * looksLike() との違い:
     *   looksLike() … 人が検索窓に入れた文字列の判定。きつめ（ハイフン必須・6文字以上）。
     *                 普通のキーワード検索を品番と誤判定しないため。
     *   isCodeLike() … model_parts.part_number / model_fitments.recommended_part_no /
     *                 ebay_parts.mpn のように、もともと品番の列に入っている値の判定。
     *                 ハイフンの無いプラグ型番（CR6HSA）も品番として扱いたいので緩い。
     *
     * 通すもの: CR6HSA / YTX7L-BS / GT4B-5 / CPR6EA-9S / 16211-KAZ-000
     * 弾くもの: 「ヤマルーブ プレミアムシンセティック」「要確認(カワサキ純正 MA適合油)」
     *           「ECSTAR R9000 (10W-40 MA2)」（空白・日本語を含む＝銘柄名）
     *           「10W-40」（粘度。品番ではない）
     */
    public static function isCodeLike(string $raw): bool
    {
        $value = self::normalize($raw);

        if ($value === '' || preg_match('/\s/u', $value)) {
            return false;
        }

        $length = strlen($value);
        if ($length < 4 || $length > self::MAX_LENGTH) {
            return false;
        }

        // ASCIIの英数字と - . / だけ（日本語・括弧が入っていたら銘柄名や注記）
        if (! preg_match('#^[0-9A-Z][0-9A-Z./-]*$#', $value)) {
            return false;
        }

        // 数字を1つも含まない語（ECSTAR など）は品番と見なさない
        if (! preg_match('/\d/', $value)) {
            return false;
        }

        // オイルの粘度（10W-40・5W30）は品番ではない
        if (preg_match('/^\d+W-?\d+$/', $value)) {
            return false;
        }

        return true;
    }

    /**
     * 価格比較ページ（/parts/compare）へ渡すクエリを作る。
     *
     * 品番として扱える値は partnum で送る。こうすると比較ページ側で
     *   ・当日スナップショットが効く（同じ品番でモールAPIを叩き直さない）
     *   ・「メーカー名＋部品名／品番」の説明と品番バッジが出る
     *   ・純正バッジ・「純正のみ」が使える
     * 品番でない値（オイルの銘柄名など）は、これまでどおり keyword で送る。
     *
     * @param  array<string, mixed>  $extra  ref など、そのまま足すクエリ
     * @return array<string, mixed>
     */
    public static function compareParams(string $value, array $extra = []): array
    {
        $value = trim($value);

        $key = self::isCodeLike($value)
            ? ['partnum' => self::normalize($value)]
            : ['keyword' => $value];

        return $key + $extra;
    }
}
