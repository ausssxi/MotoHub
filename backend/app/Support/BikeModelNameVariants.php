<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 車種名を「カタカナ表記 ⇔ 英語表記」の違いを畳んだキーに直す。
 *
 * `model:dedup` の正規化（全角半角・空白・ダッシュのゆれだけを畳む）では、
 * 「CB400SUPER FOUR」と「cb400スーパーフォア」が別キーになり拾えない。ここはその差だけを埋める。
 *
 * やること（順番に意味がある）
 *   1. 全角英数を半角へ（mb_convert_kana 'as'）
 *   2. config/bike_model_name_variants.php の対応表で、カタカナ語を英語へ置換（長い語から）
 *   3. 小文字化し、英数字・かな・漢字以外（空白・ハイフン・中黒・括弧など）を落とす
 *
 * 表に無いカタカナは**残す**。消すと「スーパーカブ50プロ」と「スーパーカブ50」が同じキーになり、
 * 別の車種を同一視してしまう（実際に試して誤検出が出たため、この方針にしている）。
 */
final class BikeModelNameVariants
{
    /** @var array<string, string>|null 長いキーから順に並べ替えた対応表（プロセス内で1回だけ作る） */
    private static ?array $sorted = null;

    /** 比較用のキー。空文字になり得る（記号だけの名前など）。 */
    public static function key(string $name): string
    {
        $s = mb_convert_kana(trim($name), 'as');

        foreach (self::dictionary() as $kana => $english) {
            $s = str_replace($kana, $english, $s);
        }

        $s = mb_strtolower($s);

        // 英数字・ひらがな・カタカナ・長音符・漢字と「+」だけ残す。
        // ★ 「+」は落とさない。落とすと「NINJA H2 SX SE」と「NINJA H2 SX SE+」が同じキーになり、
        //   別グレードを同じ車種として候補に出してしまう（実データで出たので残す側に変えた）。
        return (string) preg_replace('/[^0-9a-z+\x{3041}-\x{3096}\x{30A1}-\x{30FA}\x{30FC}\x{4E00}-\x{9FFF}]/u', '', $s);
    }

    /** 名前にかな（ひらがな・カタカナ）が含まれるか。英語名/カタカナ名の判定に使う。 */
    public static function hasKana(string $name): bool
    {
        return (bool) preg_match('/[\x{3041}-\x{3096}\x{30A1}-\x{30FA}]/u', $name);
    }

    /**
     * 対応表（キーの長い順）。長い語を先に置換しないと「スーパーカブ」が「スーパーCUB」になる。
     *
     * @return array<string, string>
     */
    public static function dictionary(): array
    {
        if (self::$sorted !== null) {
            return self::$sorted;
        }

        /** @var array<string, string> $dict */
        $dict = (array) config('bike_model_name_variants.kana_to_english', []);
        uksort($dict, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return self::$sorted = $dict;
    }

    /** テスト用（config を差し替えたときにキャッシュを捨てる）。 */
    public static function flush(): void
    {
        self::$sorted = null;
    }
}
