<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\BikeModel;
use App\Models\EbayPart;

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

    /**
     * 1車種ぶん。出すものが無ければ空配列（呼び出し側はセクションごと出さない）。
     *
     * @return array<int, array<string, mixed>> 枠ごと（label / note / parts）
     */
    public function forModel(BikeModel $model): array
    {
        $perPart = max(1, (int) config('ebay.display_sources_per_part', 1));

        $parts = EbayPart::query()
            ->where('bike_model_id', $model->id)
            ->displayable()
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
}
