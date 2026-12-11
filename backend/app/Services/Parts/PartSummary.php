<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Support\PartGenuine;

/**
 * 品番ページの短い説明文を自分で組み立てる。
 *
 * ★ 他店（楽天・Yahoo!の出品）の商品説明は画面に出さない。よその文章だから。
 *   以前は楽天の itemCaption をそのまま出していて、「メーカー側の仕様変更や廃盤による…」という
 *   ショップの注意書きが MotoHub のページに載っていた（2026-12-09 に本番で発覚）。
 *
 * 作るのは「メーカー名＋部品名＋品番」だけの1行:
 *     ホンダ純正 インシュレーター（キャブレター）／品番 16211-KAZ-000
 * 部品名が取れなければ品番だけにする（無理に当てない）。
 *
 * 部品名は**純正とみなせる商品名からだけ**拾う。互換品のタイトル
 * （「オートバイキャブレター インテークマニホールドブーツジョイント…」）を混ぜると
 * 部品名が長くて別物になるため。
 */
final class PartSummary
{
    /** 品番の形からメーカーが分かるもの */
    private const SHAPE_MAKERS = [
        // ホンダ: 16211-KAZ-000（5桁-3桁-3〜4桁）
        '/^\d{5}-[0-9A-Z]{3}-[0-9A-Z]{3,4}$/i' => 'ホンダ',
        // ヤマハ: 5YR-H5540-00
        '/^[0-9A-Z]{3}-[0-9A-Z]{4,5}(?:-[0-9A-Z]{2}){1,2}$/i' => 'ヤマハ',
    ];

    /** 商品名に出てくるメーカー表記（表示はカタカナに寄せる） */
    private const MAKER_WORDS = [
        'ホンダ' => 'ホンダ', 'HONDA' => 'ホンダ',
        'ヤマハ' => 'ヤマハ', 'YAMAHA' => 'ヤマハ',
        'スズキ' => 'スズキ', 'SUZUKI' => 'スズキ',
        'カワサキ' => 'カワサキ', 'KAWASAKI' => 'カワサキ',
    ];

    /** 部品名として採らない語（メーカー名・売り文句・単位など） */
    private const STOP_WORDS = [
        '純正', '部品', '用品', 'パーツ', 'セット', 'ポイント', 'クーポン', '送料無料', '即納', '新品',
        'ホンダ', 'ヤマハ', 'スズキ', 'カワサキ', 'バイク', 'オートバイ', 'メーカー', 'タイプ',
        '在庫', '取寄', '取り寄せ', '注文', '発送', '対応', '適合', '車種', '互換', '並行輸入', '社外',
        'ブランド', 'オプション', 'アウトレット', '限定', '特価', '激安', '正規品', '日本製', '中国製',
    ];

    /** 部品名として採る語の長さ */
    private const MIN_NAME = 3;

    private const MAX_NAME = 14;

    /**
     * 画面に出す1行を返す。
     *
     * ★ 手で入れた情報（part_photos の maker / part_name）があれば、それを必ず優先する。
     *   商品名からの読み取りは、モールの表記ゆれに弱い。
     *   実例: 楽天の「シ-ルセツト,ピストン」（全角ハイフン・カンマ区切り）から
     *   「ピストン（ルセツト）」という壊れた部品名を作っていた（2026-12-11 本番で発覚）。
     * ★ メーカーは入れた文字をそのまま出す（「スズキ純正」と入れればそう出る）。
     *   品番からメーカーは決められない形（5桁-5桁＝スズキ・ヤマハ・カワサキ共通）があるため。
     *
     * @param  array<int, array<string, mixed>>  $items  PartPriceCompareService の正規化済み商品
     * @param  array{maker?: ?string, part_name?: ?string}  $manual  手で入れた品番の情報
     */
    public static function text(string $code, array $items, array $manual = []): string
    {
        $manualMaker = trim((string) ($manual['maker'] ?? ''));
        $manualName = trim((string) ($manual['part_name'] ?? ''));

        // 手で入れた部品名があれば、商品名からは読まない
        if ($manualName !== '') {
            return trim($manualMaker.' '.$manualName).'／品番 '.$code;
        }

        $maker = self::maker($code, $items);
        $partName = self::partName($code, $items);

        $makerLabel = $manualMaker !== '' ? $manualMaker : ($maker !== null ? $maker.'純正' : '');
        $head = trim($makerLabel.' '.($partName ?? ''));

        return $head !== ''
            ? $head.'／品番 '.$code
            : '品番 '.$code;
    }

    /**
     * メーカー名。商品名の表記を優先し、無ければ品番の形から推測する。
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public static function maker(string $code, array $items): ?string
    {
        $counts = [];
        foreach (self::genuineNames($items) as $name) {
            $upper = mb_strtoupper($name);
            foreach (self::MAKER_WORDS as $word => $label) {
                if (str_contains($upper, mb_strtoupper($word))) {
                    $counts[$label] = ($counts[$label] ?? 0) + 1;
                }
            }
        }

        if ($counts !== []) {
            arsort($counts);

            return (string) array_key_first($counts);
        }

        foreach (self::SHAPE_MAKERS as $pattern => $label) {
            if (preg_match($pattern, $code)) {
                return $label;
            }
        }

        return null;
    }

    /**
     * 部品名。純正の商品名に共通して出てくるカタカナ・漢字の語を使う。
     * 取れなければ null（無理に当てない）。
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public static function partName(string $code, array $items): ?string
    {
        $names = self::genuineNames($items);
        if ($names === []) {
            return null;
        }

        $counts = [];
        foreach ($names as $name) {
            foreach (array_unique(self::words($name, $code)) as $word) {
                $counts[$word] = ($counts[$word] ?? 0) + 1;
            }
        }

        if ($counts === []) {
            return null;
        }

        // 多く出てくる語を優先。同数なら長い語（具体的な部品名）を優先
        uksort($counts, function (string $a, string $b) use ($counts): int {
            return [$counts[$b], mb_strlen($b)] <=> [$counts[$a], mb_strlen($a)];
        });

        $words = array_keys($counts);
        $top = $words[0];
        $second = $words[1] ?? null;

        // 2語目は、1語目と同じくらい出てくるときだけ括弧で添える（キャブレター等の部位名）
        if ($second !== null && $counts[$second] >= max(2, (int) ceil($counts[$top] / 2))) {
            return $top.'（'.$second.'）';
        }

        return $top;
    }

    /**
     * 純正とみなせる商品名だけを集める。
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, string>
     */
    private static function genuineNames(array $items): array
    {
        $names = [];
        foreach ($items as $item) {
            $name = (string) ($item['name'] ?? '');
            if ($name !== '' && PartGenuine::isGenuine($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * 商品名から部品名の候補を取り出す。
     *
     * @return array<int, string>
     */
    private static function words(string $name, string $code): array
    {
        // 品番（ハイフン有無）・【即納】等の囲み・「HD店」などの店舗記号を落とす
        $plain = str_ireplace([$code, str_replace('-', '', $code)], ' ', $name);
        $plain = (string) preg_replace('/[【\[（(][^】\]）)]*[】\]）)]/u', ' ', $plain);
        $plain = (string) preg_replace('/\b[A-Z]{2}店\b/u', ' ', $plain);

        $candidates = [];
        // カタカナの語（長音符を含む）
        if (preg_match_all('/[\x{30A1}-\x{30FA}\x{30FC}]{'.self::MIN_NAME.',}/u', $plain, $m)) {
            $candidates = array_merge($candidates, $m[0]);
        }
        // 漢字の語（2文字以上。「点火」「配線」など）
        if (preg_match_all('/[\x{4E00}-\x{9FFF}]{2,}/u', $plain, $m)) {
            $candidates = array_merge($candidates, $m[0]);
        }

        return array_values(array_filter($candidates, function (string $word): bool {
            if (mb_strlen($word) > self::MAX_NAME) {
                return false;
            }

            foreach (self::STOP_WORDS as $stop) {
                if (str_contains($word, $stop)) {
                    return false;
                }
            }

            return true;
        }));
    }
}
