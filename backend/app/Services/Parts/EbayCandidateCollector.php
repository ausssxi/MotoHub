<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\BikeModel;
use App\Models\EbayCandidateEvidence;
use App\Models\EbayPartCandidate;
use App\Services\Parts\Ebay\BrowseSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * eBayの出品から「品番の候補」を拾って、車種×品番にまとめる。
 *
 * ★ 取り出すのは次の3つだけ。順番に見て、最初に取れたものを使う：
 *     1. mpn（APIの構造化項目）
 *     2. localizedAspects の Manufacturer Part Number / MPN
 *     3. タイトルからの正規表現（既存の PartsCodeExtractor）
 *   AIには作らせない。
 *
 * ★ 残すのは事実だけ：品番・ブランド・車種・年式・根拠の件数・取得日時。
 *   価格・タイトル・商品URL・画像・出品者は、この層から先へ持ち出さない。
 *   （保存してよい項目の線引きをこのクラスに閉じ込めている）
 *
 * ★ 書き込みは config('ebay.apply_enabled') が true のときだけ。
 *   eBayの規約で保存可否・期間を確認するまでは false のまま＝dry-run しかできない。
 */
final class EbayCandidateCollector
{
    /** 品番として短すぎるものは拾わない（型式や年式を品番と間違えないため） */
    private const MIN_PART_NUMBER_LENGTH = 6;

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
     * 1車種ぶん集める。
     *
     * @return array{
     *     source: string,
     *     query: string,
     *     searched: int,
     *     inspected: int,
     *     candidates: array<int, array<string, mixed>>,
     *     skipped_no_part_number: int,
     *     applied: bool,
     *     ok: bool,
     *     total: ?int,
     *     warnings: array<int, array<string, mixed>>,
     *     params: array<string, mixed>,
     *     error: array{status: int, errors: array<int, string>, ids: array<int, int>}|null,
     *     retried_without_compatibility: bool
     * }
     */
    public function collect(BikeModel $model, BrowseSource $source, bool $apply = false): array
    {
        $query = $this->query($model);
        $categoryId = (string) config('ebay.category_id', '6028');
        $searchLimit = (int) config('ebay.search_limit', 20);
        $detailLimit = (int) config('ebay.detail_limit', 10);

        $compatibility = $this->compatibility($model);
        $search = $source->search($query, $categoryId, $compatibility, $searchLimit);

        // ★ 適合（Year/Make/Model）は、そもそも使えないカテゴリがある
        //   （カテゴリ6028は「The category ID submitted does not support fitment.」= HTTP 400）。
        //   また旧車はeBayのカタログに載っておらず0件になりやすい。
        //   どちらの場合も、適合を外して1回だけ引き直す。
        $retriedWithoutCompatibility = false;
        if ($compatibility !== [] && (! $search['ok'] || $search['items'] === [])) {
            $search = $source->search($query, $categoryId, [], $searchLimit);
            $retriedWithoutCompatibility = true;
        }

        $summaries = $search['items'];

        $rows = [];
        $skipped = 0;
        $inspected = 0;

        foreach (array_slice($summaries, 0, $detailLimit) as $summary) {
            $itemId = (string) ($summary['itemId'] ?? '');
            if ($itemId === '') {
                continue;
            }

            $item = $source->getItem($itemId) ?? $summary;
            $inspected++;

            // 1つの出品に品番が複数あることがある（mpn欄に「A, B」と並ぶ実例あり）
            $foundList = $this->extractAll($item);
            if ($foundList === []) {
                $skipped++;

                continue;
            }

            foreach ($foundList as $found) {
                $key = $found['normalized'];
                if (! isset($rows[$key])) {
                    $rows[$key] = [
                        'part_number' => $found['part_number'],
                        'part_number_normalized' => $key,
                        'brand' => $found['brand'],
                        'kind' => $this->kind($found['brand']),
                        'source_field' => $found['source_field'],
                        'item_ids' => [],
                    ];
                }

                // 同じ出品を二度数えない（＝「異なる出品◯件」の◯を正しく出す）
                $rows[$key]['item_ids'][$itemId] = true;

                // 品番の出どころは強いほうを残す（mpn > aspects > title）
                if ($this->rank($found['source_field']) > $this->rank($rows[$key]['source_field'])) {
                    $rows[$key]['source_field'] = $found['source_field'];
                    $rows[$key]['part_number'] = $found['part_number'];
                }
                // ブランドは分かったところで埋める
                if ($rows[$key]['brand'] === null && $found['brand'] !== null) {
                    $rows[$key]['brand'] = $found['brand'];
                    $rows[$key]['kind'] = $this->kind($found['brand']);
                }
            }
        }

        $threshold = (int) config('ebay.multi_threshold', 3);

        $candidates = [];
        foreach ($rows as $row) {
            $count = count($row['item_ids']);
            $candidates[] = [
                'part_number' => $row['part_number'],
                'part_number_normalized' => $row['part_number_normalized'],
                'brand' => $row['brand'],
                'kind' => $row['kind'],
                'source_field' => $row['source_field'],
                'evidence_count' => $count,
                'confidence' => $count >= $threshold ? 'multi' : 'single',
                'item_ids' => array_keys($row['item_ids']),
            ];
        }

        // 根拠の多い順 → 品番順（見せる順番を安定させる）
        usort($candidates, fn (array $a, array $b) => [$b['evidence_count'], $a['part_number']] <=> [$a['evidence_count'], $b['part_number']]);

        $applied = false;
        if ($apply && $this->applyEnabled()) {
            $this->save($model, $candidates);
            $applied = true;
        }

        return [
            'source' => $source->label(),
            'query' => $query,
            'searched' => count($summaries),
            'inspected' => $inspected,
            'candidates' => $candidates,
            'skipped_no_part_number' => $skipped,
            'applied' => $applied,
            // ★ 0件だったときの切り分け用（APIに届いたか・eBayの総件数・警告・送った値）
            'ok' => $search['ok'],
            'total' => $search['total'],
            'warnings' => $search['warnings'],
            'params' => $search['params'],
            'error' => $search['error'] ?? null,
            'retried_without_compatibility' => $retriedWithoutCompatibility,
            'compatibility_skipped' => (bool) ($search['compatibility_skipped'] ?? false),
        ];
    }

    /** 書き込んでよいか（eBayの規約確認が済むまで false）。 */
    public function applyEnabled(): bool
    {
        return (bool) config('ebay.apply_enabled', false);
    }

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
     *   区切り文字で分けて、それぞれを別の候補として数える。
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
            if (preg_match($pattern, $title, $m) === 1 && $this->usable($m[1])) {
                return [$this->found($m[1], $brand, 'title')];
            }
        }

        $fromTitle = PartsCodeExtractor::extractPartNumber($title);
        if ($fromTitle !== null && $this->usable($fromTitle)) {
            return [$this->found($fromTitle, $brand, 'title')];
        }

        return [];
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

        // 区切りはカンマ・読点・セミコロン・スラッシュ・縦棒・改行だけ（空白では割らない）
        foreach (preg_split('/[,、;；\/|\r\n]+/u', $value) ?: [] as $piece) {
            $piece = trim($piece);
            if ($piece === '' || ! $this->usable($piece)) {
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
     * 候補をDBへ。既にある行は件数と最終確認日を更新する。
     *
     * @param  array<int, array<string, mixed>>  $candidates
     */
    private function save(BikeModel $model, array $candidates): void
    {
        $now = Carbon::now();

        DB::transaction(function () use ($model, $candidates, $now) {
            foreach ($candidates as $candidate) {
                $row = EbayPartCandidate::firstOrNew([
                    'bike_model_id' => $model->id,
                    'part_number_normalized' => $candidate['part_number_normalized'],
                ]);

                $row->part_number = $candidate['part_number'];
                $row->brand = $candidate['brand'];
                $row->kind = $candidate['kind'];
                $row->source_field = $candidate['source_field'];
                // 年式は車種マスタの値をそのまま写す（eBay側から年式を作らない）
                $row->year_from = $model->release_year ? (int) $model->release_year : null;
                $row->year_to = $model->production_end_year ? (int) $model->production_end_year : null;
                $row->first_seen_at ??= $now;
                $row->last_seen_at = $now;
                $row->save();

                // 根拠は item_id だけ。期限が来たら消える
                foreach ($candidate['item_ids'] as $itemId) {
                    EbayCandidateEvidence::updateOrCreate(
                        ['ebay_part_candidate_id' => $row->id, 'item_id' => $itemId],
                        ['seen_at' => $now],
                    );
                }

                $row->evidence_count = $row->evidence()->count();
                $row->save();
            }
        });
    }

    /** 期限切れの根拠（item_id）を消す。件数は消す前の値を残す。 */
    public function purgeExpiredEvidence(): int
    {
        $hours = max(1, (int) config('ebay.evidence_ttl_hours', 24));

        return EbayCandidateEvidence::where('seen_at', '<', Carbon::now()->subHours($hours))->delete();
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

    /** 純正候補か（Suzuki / Honda / Yamaha / Kawasaki）。 */
    private function kind(?string $brand): string
    {
        $oem = array_map('strtolower', (array) config('ebay.oem_brands', []));

        return in_array(strtolower(trim((string) $brand)), $oem, true) ? 'oem' : 'aftermarket';
    }

    /** 品番として使える文字列か。 */
    private function usable(string $value): bool
    {
        // 「Does Not Apply」「N/A」など、eBayでよく入る無意味な値は落とす
        $normalized = EbayPartCandidate::normalize($value);
        if (strlen($normalized) < self::MIN_PART_NUMBER_LENGTH) {
            return false;
        }

        $junk = ['doesnotapply', 'notapplicable', 'unbranded', 'genericpart', 'aftermarket', 'universal'];

        return ! in_array(strtolower($normalized), $junk, true);
    }

    /**
     * @return array{part_number: string, normalized: string, brand: ?string, source_field: string}
     */
    private function found(string $partNumber, ?string $brand, string $sourceField): array
    {
        return [
            'part_number' => trim($partNumber),
            'normalized' => EbayPartCandidate::normalize($partNumber),
            'brand' => $brand,
            'source_field' => $sourceField,
        ];
    }

    private function rank(string $sourceField): int
    {
        return match ($sourceField) {
            'mpn' => 3,
            'aspects' => 2,
            default => 1,
        };
    }
}
