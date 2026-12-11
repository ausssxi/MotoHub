<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Support\PartCategory;

/**
 * パーツページに出す「eBayで出品中の品番」。
 *
 * ★ 「適合（MotoHub確認済み）」とは別の枠・別のラベルで出す。混ぜない。
 * ★ 出すのは「出品中」かつ「6時間以内に確認した」出品だけ
 *   （eBay API License Agreement 8.1(c)：出品情報を6時間以上古くしない）。
 *   refresh が追いつかなければ、その分は黙って非表示になる。
 * ★ 価格はその出品の価格をそのまま出すだけ。平均・最安・相場は出さない（8.1(d)）。
 * ★ 出品者名は持っていないので出しようがない。
 * ★ 枠は「純正部品」「社外パーツ」「純正品番（ブランド不明）」の3つに分ける。
 *   出品が1件でも出す（枠の中は出品数の多い順）。
 */
final class EbayPartDisplayService
{
    /** 画面に出す枠の順番とラベル */
    private const SECTIONS = [
        EbayPartClassifier::GENUINE => ['label' => '純正部品', 'note' => null],
        EbayPartClassifier::AFTERMARKET => ['label' => '社外パーツ', 'note' => null],
        EbayPartClassifier::GENUINE_FORMAT => [
            'label' => '純正品番（ブランド不明）',
            'note' => '純正品番の形ですが、純正品かは出品ページでご確認ください。',
        ],
    ];

    /** パーツマップの部品1件の行に出す品番の数 */
    private const PARTS_PER_ZONE_ITEM = 3;

    /**
     * 1車種ぶん（ページ下のまとめ枠）。出すものが無ければ空配列。
     *
     * @param  array<int, int>  $excludeIds  部品の行に出すので、この枠からは外す品番のID
     * @return array<int, array<string, mixed>> 枠ごと（label / note / parts）
     */
    public function forModel(BikeModel $model, array $excludeIds = []): array
    {
        $perPart = max(1, (int) config('ebay.display_sources_per_part', 1));

        $parts = EbayPart::query()
            ->where('bike_model_id', $model->id)
            ->displayable()
            ->when($excludeIds !== [], fn ($q) => $q->whereNotIn('id', $excludeIds))
            ->with(['sources' => fn ($q) => $q->where('is_live', true)
                ->where('checked_at', '>=', EbayPart::freshSince())
                ->orderByDesc('checked_at'),
            ])
            ->orderByDesc('live_count')
            ->orderBy('mpn_raw')
            ->limit(max(1, (int) config('ebay.display_parts_per_model', 12)))
            ->get();

        $rows = $parts->map(function (EbayPart $part) use ($perPart) {
            // ★ 商品ページへ行けない出品は出さない（押せないものを並べても仕方がない）
            $sources = $part->sources
                ->filter(fn ($source) => $source->url() !== null)
                ->take($perPart)
                ->map(fn ($source) => [
                    'item_id' => $source->item_id,
                    'title' => $source->title,
                    'image_url' => $source->thumbnailUrl(),
                    'url' => $source->url(),
                    'price' => $source->priceLabel(),
                ])
                ->values()
                ->all();

            return [
                'id' => $part->id,
                'mpn' => $part->mpn_raw,
                'brand' => $part->brand,
                'category' => $part->category,
                // 「JA59向け」。出品に型式が書かれていなければ「型式の記載なし」
                'frame_code_label' => $part->frameCodeLabel(),
                'has_frame_code' => $part->frame_codes !== null && $part->frame_codes !== [],
                // 表示に使える出品の数（この場で数えた事実。価格の集計ではない）
                'listing_count' => $part->sources->count(),
                'sources' => $sources,
            ];
        })
            ->filter(fn (array $row) => $row['sources'] !== [])
            ->values();

        // 部品の分類（手入力 → 品番の前半 → その他）。クエリは1本。
        // ★ 'category' は純正／社外の分類で既に使っているので別の名前にする
        $categories = PartCategory::forCodes(
            $rows->pluck('mpn')->filter()->all(),
            $model->manufacturer->slug ?? null,
        );

        $rows = $rows->map(function (array $row) use ($categories): array {
            $found = $categories[(string) $row['mpn']] ?? null;
            $row['part_category_label'] = ($found !== null && $found['key'] !== PartCategory::OTHER)
                ? $found['label']
                : null;

            return $row;
        });

        $sections = [];
        foreach (self::SECTIONS as $category => $section) {
            $inSection = $rows->where('category', $category)
                // 枠の中は出品数の多い順（同数なら品番順）
                ->sortBy([
                    fn (array $a, array $b) => $b['listing_count'] <=> $a['listing_count'],
                    fn (array $a, array $b) => strcmp((string) $a['mpn'], (string) $b['mpn']),
                ])
                ->values()
                ->all();

            if ($inSection !== []) {
                $sections[] = $section + ['key' => $category, 'parts' => $inSection];
            }
        }

        return $sections;
    }

    /**
     * パーツマップの部品1件ぶんの「純正品番（eBay出品）」。
     *
     * ★ 出すのは純正品番だけ（分類が genuine / genuine_format）。
     *   枠のラベルが「純正品番」なので、社外パーツは混ぜない（下のまとめ枠に出る）。
     * ★ 対応表は config/ebay_part_zones.php（出品の末端カテゴリ → part_zones の key）。
     * ★ 「出品中」かつ「6時間以内に確認した」出品だけ（規約 8.1(c)）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function forPartKey(BikeModel $model, string $partKey): array
    {
        $categoryIds = $this->categoryIdsFor($partKey);
        if ($categoryIds === []) {
            return [];
        }

        $perPart = max(1, (int) config('ebay.display_sources_per_part', 1));

        $parts = EbayPart::query()
            ->where('bike_model_id', $model->id)
            ->displayable()
            ->whereIn('category', [EbayPartClassifier::GENUINE, EbayPartClassifier::GENUINE_FORMAT])
            ->whereHas('sources', fn ($q) => $this->freshSources($q)->whereIn('category_id', $categoryIds))
            ->with(['sources' => fn ($q) => $this->freshSources($q)
                ->whereIn('category_id', $categoryIds)
                ->orderByDesc('checked_at'),
            ])
            ->orderByDesc('live_count')
            ->orderBy('mpn_raw')
            ->limit(self::PARTS_PER_ZONE_ITEM)
            ->get();

        return $parts->map(fn (EbayPart $part) => [
            'mpn' => $part->mpn_raw,
            'brand' => $part->brand,
            'category' => $part->category,
            'frame_code_label' => $part->frameCodeLabel(),
            'has_frame_code' => $part->frame_codes !== null && $part->frame_codes !== [],
            'listing_count' => $part->sources->count(),
            'sources' => $part->sources
                ->filter(fn ($source) => $source->url() !== null)
                ->take($perPart)
                ->map(fn ($source) => [
                    'title' => $source->title,
                    'url' => $source->url(),
                    'price' => $source->priceLabel(),
                ])
                ->values()
                ->all(),
        ])
            ->filter(fn (array $row) => $row['sources'] !== [])
            ->values()
            ->all();
    }

    /**
     * 部品ごとの「純正品番（eBay出品）」の件数と、代表の品番。
     *
     * ★ 行を閉じたままでも分かるように、ページを描くときに数える。
     *   1部品ずつ問い合わせると31回になるので、品番と根拠の出品をまとめて読み、
     *   対応表（config/ebay_part_zones.php）で部品に振り分ける。
     *
     * @param  array<int, string>  $partKeys
     * @return array<string, array{count: int, top_mpn: string|null, top_listing_count: int}>
     */
    public function countsByPartKey(BikeModel $model, array $partKeys): array
    {
        $out = [];
        foreach ($partKeys as $partKey) {
            $out[(string) $partKey] = ['count' => 0, 'top_mpn' => null, 'top_listing_count' => 0];
        }

        // 対応表に出てくるカテゴリID → 部品キー（複数）
        $byCategory = [];
        foreach ((array) config('ebay_part_zones', []) as $categoryId => $keys) {
            foreach ((array) $keys as $key) {
                if (isset($out[(string) $key])) {
                    $byCategory[(string) $categoryId][] = (string) $key;
                }
            }
        }

        if ($byCategory === []) {
            return $out;
        }

        $parts = EbayPart::query()
            ->where('bike_model_id', $model->id)
            ->displayable()
            ->whereIn('category', [EbayPartClassifier::GENUINE, EbayPartClassifier::GENUINE_FORMAT])
            ->whereHas('sources', fn ($q) => $this->freshSources($q)->whereIn('category_id', array_keys($byCategory)))
            ->with(['sources' => fn ($q) => $this->freshSources($q)])
            // 出品数の多い順（代表の品番はこの先頭）
            ->orderByDesc('live_count')
            ->orderBy('mpn_raw')
            ->get();

        foreach ($parts as $part) {
            // その品番がどの部品に出るか（根拠の出品のカテゴリから）
            $keys = [];
            foreach ($part->sources as $source) {
                foreach ($byCategory[(string) $source->category_id] ?? [] as $key) {
                    $keys[$key] = true;
                }
            }

            foreach (array_keys($keys) as $key) {
                $out[$key]['count']++;

                if ($out[$key]['top_mpn'] === null) {
                    $out[$key]['top_mpn'] = (string) $part->mpn_raw;
                    $out[$key]['top_listing_count'] = $part->sources->count();
                }
            }
        }

        return $out;
    }

    /**
     * 部品の行に出す品番のID（ページ下のまとめ枠から外すため）。
     *
     * ★ 外すのは「実際に行に出るもの」だけ。対応表にあっても、その車種のページに
     *   その部品が無ければ下の枠に残す（どこにも出ない品番を作らない）。
     *
     * @param  array<int, string>  $partKeys  そのページにある部品のキー
     * @return array<int, int>
     */
    public function partIdsInZones(BikeModel $model, array $partKeys): array
    {
        $categoryIds = [];
        foreach ($partKeys as $partKey) {
            $categoryIds = array_merge($categoryIds, $this->categoryIdsFor((string) $partKey));
        }
        $categoryIds = array_values(array_unique($categoryIds));

        if ($categoryIds === []) {
            return [];
        }

        return EbayPart::query()
            ->where('bike_model_id', $model->id)
            ->displayable()
            ->whereIn('category', [EbayPartClassifier::GENUINE, EbayPartClassifier::GENUINE_FORMAT])
            ->whereHas('sources', fn ($q) => $this->freshSources($q)->whereIn('category_id', $categoryIds))
            ->pluck('id')
            ->all();
    }

    /**
     * その部品に対応づけられた、eBayの末端カテゴリID。
     *
     * @return array<int, string>
     */
    public function categoryIdsFor(string $partKey): array
    {
        $out = [];

        foreach ((array) config('ebay_part_zones', []) as $categoryId => $keys) {
            if (in_array($partKey, (array) $keys, true)) {
                $out[] = (string) $categoryId;
            }
        }

        return $out;
    }

    /** 表示してよい出品（出品中・6時間以内に確認）に絞る。 */
    private function freshSources($query)
    {
        return $query->where('is_live', true)->where('checked_at', '>=', EbayPart::freshSince());
    }
}
