<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Support\PartNumber;

/**
 * eBayの出品から「品番」と「表示に使う出品情報」を取り出す。
 *
 * ★ 品番の取り出しは次の順。AIには作らせない：
 *     1. mpn（APIの構造化項目）
 *     2. localizedAspects の Manufacturer Part Number / MPN
 *     3. タイトルからの正規表現（純正品番の形 → 既存の PartsCodeExtractor）
 *
 * ★ 出品から持ち出してよい項目をこのクラスに閉じ込める。
 *   出品者名・購入者・個人情報は取り出さない（eBay API License Agreement 9.10・個人情報の扱い）。
 *   価格は「その出品の価格」としてだけ持ち出す（平均・相場は作らない＝8.1(d)）。
 *
 * ★ DBには触らない。保存は EbayPartSync の仕事。
 */
final class EbayPartExtractor
{
    /** 品番として短すぎるものは拾わない（型式や年式を品番と間違えないため） */
    private const MIN_PART_NUMBER_LENGTH = 6;

    /** 長すぎるものも品番ではない（説明文がそのまま入っている出品がある） */
    private const MAX_PART_NUMBER_LENGTH = 32;

    /**
     * よくある排気量。「CMX250C」「SR400C」のような車種名を品番と間違えないために使う。
     * ★ 1500 / 2000 は入れない（KJ1500 のように回転数を品番に使う社外品があるため）。
     */
    private const DISPLACEMENTS = [
        50, 70, 80, 90, 100, 110, 125, 150, 155, 160, 200, 250, 300, 350,
        400, 450, 500, 600, 650, 750, 800, 900, 1000, 1100, 1200, 1300,
    ];

    /**
     * 日本メーカーの純正品番の形（タイトルから拾うとき用）。
     *
     * ★ 既存の PartsCodeExtractor は楽天の商品名向けで、
     *   「13370-31010」（スズキ・カワサキ・ヤマハの5桁始まり）や
     *   「45107-MA3-006」（ホンダ）を拾わない。既存の抽出器は触らず、
     *   eBayのタイトル用にここで足す。正規表現だけで、AIは使わない。
     */
    private const OEM_TITLE_PATTERNS = [
        '/(?<![A-Za-z0-9-])(\d{5}-[A-Z0-9]{3}-[A-Z0-9]{3,4})(?![A-Za-z0-9-])/i',  // ホンダ 45107-MA3-006
        '/(?<![A-Za-z0-9-])(\d{5}-\d{3,5})(?![A-Za-z0-9-])/',                      // スズキ 13370-31010 / カワサキ 11060-1234
    ];

    /**
     * 日本メーカーの純正品番の形（値そのものの判定用）。
     *
     * ★ ブランドが Unbranded / 空の出品は、出品者の管理番号を MPN 欄に入れていることが多い
     *   （実データ：「MC6176518」）。そういう値を品番として出すと嘘になるので、
     *   ブランドが分からない出品は「純正品番の形」をしているものだけ残す。
     */
    private const OEM_NUMBER_PATTERNS = [
        '/^\d{5}-[A-Z0-9]{3}-[A-Z0-9]{3,4}$/i',          // ホンダ 77300-GT0-M00 / 45107-MA3-006
        '/^\d{5}-\d{3,5}$/',                              // スズキ 13370-31010 / ヤマハ 93399-99932
        '/^[0-9A-Z]{3}-[0-9A-Z]{4,5}(-[0-9A-Z]{2}){1,2}$/i', // ヤマハ 5YR-H5540-00 / 2RD-83540-20-00
    ];

    /** ブランド名として意味を持たない表記（実質「不明」） */
    private const UNKNOWN_BRANDS = ['unbranded', 'generic', 'none', 'n/a', 'na', 'no brand', 'nobrand', 'unbranded/generic'];

    /**
     * 出品1件から品番を取り出す（先頭の1つ）。取れなければ null。
     *
     * @param  array<string, mixed>  $item
     * @return array{part_number: string, normalized: string, brand: ?string, source_field: string}|null
     */
    public function extract(array $item): ?array
    {
        return $this->extractAll($item)[0] ?? null;
    }

    /**
     * 出品1件から品番を全部取り出す。
     *
     * ★ 1つの出品が複数の品番を持つことがある（「2RD-83570-10-00, 2RD-83540-20-00」のように
     *   mpn欄に2つ入っている実例あり。2026-12-05 にeBayの実データで確認）。
     *   区切り文字で分けて、それぞれを別の品番として数える。
     *
     * @param  array<string, mixed>  $item
     * @return array<int, array{part_number: string, normalized: string, brand: ?string, source_field: string}>
     */
    public function extractAll(array $item): array
    {
        $brand = $this->brand($item);

        // ① APIの構造化項目
        $found = $this->fromValue((string) ($item['mpn'] ?? ''), $brand, 'mpn');
        if ($found !== []) {
            return $found;
        }

        // ② localizedAspects の Manufacturer Part Number / MPN
        $aspect = $this->aspect($item, ['manufacturer part number', 'mpn', 'oem part number']);
        if ($aspect !== null) {
            $found = $this->fromValue($aspect, $brand, 'aspects');
            if ($found !== []) {
                return $found;
            }
        }

        // ③ タイトルから正規表現（純正品番の形 → 既存の抽出器の順。AIは使わない）
        $title = (string) ($item['title'] ?? '');

        foreach (self::OEM_TITLE_PATTERNS as $pattern) {
            if (preg_match($pattern, $title, $m) !== 1) {
                continue;
            }

            $candidate = PartNumber::sanitize($m[1]);
            if ($candidate !== '' && $this->usable($candidate)) {
                return [$this->found($candidate, $brand, 'title')];
            }
        }

        // 既存の抽出器はいろいろな形を拾うので、ブランドが分からない出品では
        // 純正品番の形のものだけ通す（出品者の管理番号を品番にしない）
        $fromTitle = PartsCodeExtractor::extractPartNumber($title);
        $fromTitle = $fromTitle === null ? null : (PartNumber::sanitize($fromTitle) ?: null);
        if ($fromTitle !== null && $this->usable($fromTitle)
            && ($this->brandKnown($brand) || $this->looksLikeOemNumber($fromTitle))) {
            return [$this->found($fromTitle, $brand, 'title')];
        }

        return [];
    }

    /**
     * 出品から「表示に使う分」だけを取り出す。
     *
     * ★ ここに無い項目は保存しない（出品者・購入者・説明文・送料・在庫数など）。
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $summary  検索結果の要約（明細に無い項目の控え）
     * @return array<string, mixed>
     */
    public function sourceRow(array $item, array $summary = []): array
    {
        $price = $item['price'] ?? $summary['price'] ?? [];
        $value = is_array($price) ? ($price['value'] ?? null) : null;

        return [
            'item_id' => (string) ($item['itemId'] ?? $summary['itemId'] ?? ''),
            'title' => mb_substr(trim((string) ($item['title'] ?? $summary['title'] ?? '')), 0, 255) ?: null,
            // 出品のカテゴリ。「本当にバイクの部品か」を後からでも判断できるように残す
            'category_id' => $this->categoryId($item, $summary),
            'category_path' => $this->categoryIdPath($item),
            // 名前の並びは対応表（config/ebay_part_zones.php）を作るときに読むためだけに持つ
            'category_name_path' => $this->categoryNamePath($item),
            // 画像はeBayのURLをそのまま使う（ダウンロード・保存はしない）
            'image_url' => $this->firstUrl([
                $item['image']['imageUrl'] ?? null,
                $summary['image']['imageUrl'] ?? null,
                $item['thumbnailImages'][0]['imageUrl'] ?? null,
            ]),
            'item_web_url' => $this->firstUrl([$item['itemWebUrl'] ?? null, $summary['itemWebUrl'] ?? null]),
            // EPNのキャンペーンIDを付けて呼んだときだけ入る
            'item_affiliate_web_url' => $this->firstUrl([
                $item['itemAffiliateWebUrl'] ?? null,
                $summary['itemAffiliateWebUrl'] ?? null,
            ]),
            'price_value' => is_numeric($value) ? (float) $value : null,
            'price_currency' => is_array($price) ? ($price['currency'] ?? null) : null,
            'item_end_date' => $this->date($item['itemEndDate'] ?? null),
        ];
    }

    /**
     * 出品の末端カテゴリID。
     *
     * 明細（getItem）は categoryId を持ち、検索結果の要約は categories[] で返す。
     * どちらも無ければ categoryIdPath の末尾を使う。取れなければ null。
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $summary
     */
    public function categoryId(array $item, array $summary = []): ?string
    {
        $candidates = [
            $item['categoryId'] ?? null,
            $summary['categoryId'] ?? null,
            $item['categories'][0]['categoryId'] ?? null,
            $summary['categories'][0]['categoryId'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $value = trim((string) $candidate);
            if ($value !== '') {
                return mb_substr($value, 0, 20);
            }
        }

        $path = $this->categoryIdPath($item);
        if ($path !== null) {
            $last = trim((string) array_slice(explode('|', $path), -1)[0]);

            return $last !== '' ? mb_substr($last, 0, 20) : null;
        }

        return null;
    }

    /**
     * 出品のカテゴリの親子（eBayの categoryIdPath。「6000|6028|10063|177925」）。
     *
     * ★ 「親をたどって 10063 の下か」を判断するための材料。
     *   末端のIDしか分からないときは null を返す（1つのIDだけを path として保存すると、
     *   親が分からないのに「10063 の下でない」と判断してしまうため）。
     *
     * @param  array<string, mixed>  $item
     */
    public function categoryIdPath(array $item): ?string
    {
        $path = trim((string) ($item['categoryIdPath'] ?? ''));

        return $path === '' ? null : mb_substr($path, 0, 255);
    }

    /**
     * 出品のカテゴリ名の並び（eBayの categoryPath）。
     *
     * 「eBay Motors|Parts & Accessories|Motorcycle & Scooter Parts|Brakes & Brake Parts|Brake Pads」
     *
     * ★ 判定には使わない（判定はIDの並び）。対応表を作るときに人が読むためだけに持つ。
     *
     * @param  array<string, mixed>  $item
     */
    public function categoryNamePath(array $item): ?string
    {
        $path = trim((string) ($item['categoryPath'] ?? ''));

        return $path === '' ? null : mb_substr($path, 0, 255);
    }

    /**
     * 1車種ぶんの検索語。
     *
     *   1本目 … 「メーカー名 車種名 parts」（今までと同じ）
     *   2本目〜… 純正狙い（config('ebay.oem_query_templates')）。
     *            「Honda OEM Monkey 125」「Genuine Honda Monkey 125」
     *
     * ★ 「parts」だけだと社外パーツが上位を占めて純正品番が少なくなるので、
     *   eBayで純正を指す語（OEM / Genuine）でも引く。
     * ★ 同じ出品は itemId で重複を除くので、明細を2度取りに行くことはない。
     *
     * @return array<int, string>
     */
    public function queries(BikeModel $model, bool $withOem = true): array
    {
        $queries = [$this->query($model)];

        if (! $withOem) {
            return $queries;
        }

        $maker = $this->englishMaker($model);
        $name = $this->modelKeyword($model);

        foreach ((array) config('ebay.oem_query_templates', []) as $template) {
            $query = trim((string) preg_replace('/\s+/', ' ',
                str_replace(['{maker}', '{model}'], [$maker, $name], (string) $template)));

            if ($query !== '' && ! in_array($query, $queries, true)) {
                $queries[] = $query;
            }
        }

        return $queries;
    }

    /** 検索語。「メーカー名 車種名 parts」。型式は入れない（商品名に入っていない）。 */
    public function query(BikeModel $model): string
    {
        return trim(implode(' ', array_filter([
            $this->englishMaker($model),
            $this->modelKeyword($model),
            (string) config('ebay.query_suffix', 'parts'),
        ])));
    }

    /**
     * eBayに投げる車種名。英語圏のサイトなので日本語表記は使わない。
     * display_name → name → slug の順に、英数字だけで書けているものを選ぶ。
     */
    public function modelKeyword(BikeModel $model): string
    {
        foreach ([(string) $model->display_name, (string) $model->name] as $candidate) {
            $candidate = trim($candidate);
            if ($candidate !== '' && preg_match('/^[\x20-\x7E]+$/', $candidate) === 1) {
                return $candidate;
            }
        }

        // 日本語名しか無い車種は slug から起こす（super-cub-50 → super cub 50）
        return trim(str_replace('-', ' ', (string) $model->slug));
    }

    /**
     * 適合（Year/Make/Model）。取れるものだけ入れる。
     *
     * @return array{year?: string, make?: string, model?: string}
     */
    public function compatibility(BikeModel $model): array
    {
        $out = [];

        $maker = $this->englishMaker($model);
        if ($maker !== '') {
            $out['make'] = $maker;
        }

        $name = $this->modelKeyword($model);
        if ($name !== '') {
            $out['model'] = $name;
        }

        if ($model->release_year) {
            $out['year'] = (string) $model->release_year;
        }

        return $out;
    }

    /** ブランドが分かっているか（Unbranded・空は「分からない」）。 */
    public function brandKnown(?string $brand): bool
    {
        $brand = strtolower(trim((string) $brand));

        return $brand !== '' && ! in_array($brand, self::UNKNOWN_BRANDS, true);
    }

    /** 日本メーカーの純正品番の形をしているか。 */
    public function looksLikeOemNumber(string $value): bool
    {
        foreach (self::OEM_NUMBER_PATTERNS as $pattern) {
            if (preg_match($pattern, trim($value)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * 明細（出品の詳細）を取りに行く優先度。
     *
     * ★ 検索結果に入っているタイトルだけで決める。追加のAPIは叩かない。
     *   明細の件数には上限（detail_limit）があり、検索の並び順どおりに上から20件見ると、
     *   純正狙いの検索（OEM / Genuine）で見つかった出品まで届かない
     *   （2026-12-07 の実測：新しい出品が80件以上見つかったのに純正品番が増えなかった）。
     *
     *   2 … タイトルに純正品番の形がある（12345-ABC-000 / 12345-12345）
     *   1 … タイトルに OEM / Genuine がある
     *   0 … それ以外（検索の並び順のまま）
     */
    public function oemPriority(string $title): int
    {
        foreach (self::OEM_TITLE_PATTERNS as $pattern) {
            if (preg_match($pattern, $title) === 1) {
                return 2;
            }
        }

        // 語の切れ目を見る（「Genuinely」「OEMs」のような語に当てない）
        return preg_match('/\b(oem|genuine)\b/i', $title) === 1 ? 1 : 0;
    }

    /** 品番の出どころの強さ（mpn > aspects > title）。 */
    public function rank(string $sourceField): int
    {
        return match ($sourceField) {
            'mpn' => 3,
            'aspects' => 2,
            default => 1,
        };
    }

    /** eBayは英語圏なので、メーカー名はローマ字表記を使う（slug から起こす）。 */
    private function englishMaker(BikeModel $model): string
    {
        $slug = trim((string) ($model->manufacturer->slug ?? ''));

        return $slug === '' ? '' : ucfirst($slug);
    }

    /** @param array<string, mixed> $item */
    private function brand(array $item): ?string
    {
        $brand = trim((string) ($item['brand'] ?? ''));
        if ($brand === '') {
            $brand = trim((string) ($this->aspect($item, ['brand']) ?? ''));
        }

        return $brand === '' ? null : $brand;
    }

    /**
     * localizedAspects から名前が一致するものの値を取る。
     *
     * @param  array<string, mixed>  $item
     * @param  array<int, string>  $names  小文字で渡す
     */
    private function aspect(array $item, array $names): ?string
    {
        foreach ($item['localizedAspects'] ?? [] as $aspect) {
            $name = strtolower(trim((string) ($aspect['name'] ?? '')));
            if (in_array($name, $names, true)) {
                $value = trim((string) ($aspect['value'] ?? ''));
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * 「2RD-83570-10-00, 2RD-83540-20-00」のような欄を、品番ごとに分ける。
     * 使えない値（Does Not Apply 等）は落とす。
     *
     * @return array<int, array{part_number: string, normalized: string, brand: ?string, source_field: string}>
     */
    private function fromValue(string $value, ?string $brand, string $sourceField): array
    {
        $out = [];
        $seen = [];

        // 区切りはカンマ（全角も）・読点・セミコロン・スラッシュ・縦棒・改行だけ（空白では割らない）
        $brandKnown = $this->brandKnown($brand);

        foreach (preg_split('/[,，、;；\/／|｜\r\n]+/u', $value) ?: [] as $piece) {
            // ★ 余計な文字（長いハイフン・目に見えない文字・後ろの括弧書き・前後の記号）を
            //   落としてから見る。本物の品番に余計な文字が付いただけのものを捨てないため
            $piece = PartNumber::sanitize($piece);
            if ($piece === '' || ! $this->usable($piece)) {
                continue;
            }

            // ブランドが分からない出品は、純正品番の形のものだけ残す
            // （出品者の管理番号を品番として出さないため）
            if (! $brandKnown && ! $this->looksLikeOemNumber($piece)) {
                continue;
            }

            $found = $this->found($piece, $brand, $sourceField);
            if (isset($seen[$found['normalized']])) {
                continue;
            }

            $seen[$found['normalized']] = true;
            $out[] = $found;
        }

        return $out;
    }

    /**
     * 品番として使える文字列か。
     *
     * ★ eBayのMPN欄には、品番ではない文字列を入れている出品がかなりある
     *   （2026-12-05 の実データ：「For HONDA PCX 125 150 160 2000-2024」「various」
     *   「Ns   SEE PICS」「MULTIPLE P」「motorcycle parts」など）。
     *   品番として出すと嘘になるので、次の3つで落とす：
     *     - 空白を含む（本物の品番はほぼ1語）
     *     - 数字が1つも無い
     *     - 短すぎる／長すぎる
     */
    /**
     * 1つの品番として保存できる形か（区切り文字で複数が繋がっていないか）。
     * 「0451080，650144，634245」のように複数が1つの行に入ってしまった古い行を見つけるのに使う。
     */
    public function isSinglePartNumber(string $value): bool
    {
        return $this->usable($value) && preg_match('/[,，、;；\/／|｜\r\n]/u', $value) !== 1;
    }

    public function usable(string $value): bool
    {
        $value = trim($value);

        // 空白を含むものは品番ではなく説明文（「For HONDA PCX 125 150」など）
        if (preg_match('/[\s\x{3000}]/u', $value) === 1) {
            return false;
        }

        // 数字が1つも無いものは品番ではない（「various」「parts」など）
        if (preg_match('/\d/', $value) !== 1) {
            return false;
        }

        // ★ 品番に使える文字は英数字・ハイフン・ピリオドだけ。
        //   それ以外の記号が混ざっているものは、取り込みが崩れている。
        //   2026-12-11 の本番データ：「2MP1147$29」（MPN欄に価格が混ざった形）が
        //   品番として保存され、価格スナップショットの対象にまで入っていた。
        //   ★ PartNumber::looksLike は記号を弾いていたが、こちら（取り込み側）が緩く、
        //     判定が食い違っていた。きつい側に揃える。
        if (preg_match('/^[0-9A-Za-z.-]+$/', $value) !== 1) {
            return false;
        }

        // ★ 車種名・型式そのもの（CMX250C / SR400C / CB400 / JA59）は品番ではない。
        //   2026-12-06 の本番データで、品番として入ってしまっていた。
        //   ただし「英字＋数字」の社外品番（TBW1333 / KJ1500）は本物なので残す。
        //   見分けは「数字が排気量」か「型式の形」かで付ける。
        if (preg_match('/^([A-Za-z]{1,4})(\d{2,4})([A-Za-z]{0,2})$/', $value, $m) === 1) {
            $isDisplacement = in_array((int) $m[2], self::DISPLACEMENTS, true);
            $isFrameCodeShape = preg_match('/^[A-Za-z]{2,3}\d{2,3}[A-Za-z]?$/', $value) === 1;

            if ($isDisplacement || $isFrameCodeShape) {
                return false;
            }
        }

        $normalized = EbayPart::normalize($value);
        if (strlen($normalized) < self::MIN_PART_NUMBER_LENGTH || strlen($normalized) > self::MAX_PART_NUMBER_LENGTH) {
            return false;
        }

        // 「Does Not Apply」「N/A」など、eBayでよく入る無意味な値は落とす
        $junk = ['doesnotapply', 'notapplicable', 'unbranded', 'genericpart', 'aftermarket', 'universal', 'naa', 'none'];

        return ! in_array(strtolower($normalized), $junk, true);
    }

    /**
     * @return array{part_number: string, normalized: string, brand: ?string, source_field: string}
     */
    private function found(string $partNumber, ?string $brand, string $sourceField): array
    {
        return [
            'part_number' => trim($partNumber),
            'normalized' => EbayPart::normalize($partNumber),
            'brand' => $brand,
            'source_field' => $sourceField,
        ];
    }

    /** @param array<int, mixed> $candidates */
    private function firstUrl(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $url = trim((string) $candidate);
            if ($url !== '') {
                return mb_substr($url, 0, 500);
            }
        }

        return null;
    }

    private function date(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return null;
        }
    }
}
