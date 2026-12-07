<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\AftermarketFitment;
use App\Models\BikeModel;
use App\Support\MallSearchLink;

/**
 * 社外品の適合（ショップ記載）を画面に出す。
 *
 * ★ 名乗りは必ず「適合（ショップ記載）」。MotoHubが確認した適合（model_fitments / model_parts）とは
 *   別のセクション・別のラベルにして、混ぜない。
 * ★ 商品名は持っていないので「メーカー名＋メーカー品番」で名乗る。
 *   購入導線は MallSearchLink（メーカー品番＋車種名で検索）。
 */
final class AftermarketFitmentService
{
    /** 1車種のページに出す品番の数 */
    private const DISPLAY_LIMIT = 12;

    public function __construct(private readonly ModelFrameYears $frameYears) {}

    /**
     * 車種ページ・パーツマップに出す行。
     *
     * 同じメーカー品番は1行にまとめる（型式は並べて出す）。
     *
     * ★ ショップ数の数え方：モールごとに「いちばん多かった型式の数」を採り、モールをまたいで足す。
     *   同じ品番が同じモールで複数の型式に出てくる場合、書いているショップはたいてい同じなので、
     *   型式ごとに足すと同じショップを二重に数えることになる。
     *   モールが違えばショップも違うので、そちらは足してよい。
     *
     * ★ 出すのは「販売年がその車種の販売年と重なる型式」だけ（ModelFrameYears::displayableCodes）。
     *   1つの車種ページには世代の違う型式がぶら下がるので、
     *   重ならない型式（レブル250 の MC13 など）の適合を出すと、別の世代のものを出すことになる。
     *   重なる世代が複数あれば、複数の型式が出る。
     *   行そのものは消さない（「CR6HSA は MC13 のプラグ」は事実なので保存は残す）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function forModel(BikeModel $model): array
    {
        $generation = $this->frameYears->displayableCodes($model);
        if ($generation === []) {
            return [];
        }

        $rows = AftermarketFitment::query()
            ->visible()
            ->where('bike_model_id', $model->id)
            ->whereIn('frame_code', $generation)
            ->orderByDesc('shop_count')
            ->orderBy('part_number')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $modelName = trim((string) ($model->display_name ?: $model->name));
        $minShops = max(1, (int) config('mall_fitments.min_shops_for_multi', 2));

        $grouped = [];

        foreach ($rows as $row) {
            $key = (string) $row->part_number_normalized;

            $grouped[$key] ??= [
                'part_number' => (string) $row->part_number,
                'maker' => $row->maker,
                'jan' => $row->jan,
                'frame_codes' => [],
                'year_label' => $row->yearLabel(),
                'malls' => [],
                'shops_by_mall' => [],
                'last_seen_at' => $row->last_seen_at,
            ];

            $group = &$grouped[$key];

            if (! in_array($row->frame_code, $group['frame_codes'], true)) {
                $group['frame_codes'][] = (string) $row->frame_code;
            }
            if (! in_array($row->mallLabel(), $group['malls'], true)) {
                $group['malls'][] = $row->mallLabel();
            }

            // モールごとに、いちばん多かったショップ数を持つ
            $mall = (string) $row->mall;
            $group['shops_by_mall'][$mall] = max($group['shops_by_mall'][$mall] ?? 0, (int) $row->shop_count);

            $group['maker'] ??= $row->maker;
            $group['jan'] ??= $row->jan;
            $group['year_label'] ??= $row->yearLabel();

            if ($row->last_seen_at !== null
                && ($group['last_seen_at'] === null || $row->last_seen_at->gt($group['last_seen_at']))) {
                $group['last_seen_at'] = $row->last_seen_at;
            }

            unset($group);
        }

        $out = [];

        foreach ($grouped as $group) {
            $shopCount = array_sum($group['shops_by_mall']);
            unset($group['shops_by_mall']);

            $out[] = $group + [
                'shop_count' => $shopCount,
                'multi' => $shopCount >= $minShops,
                'display_name' => trim(((string) $group['maker']).' '.$group['part_number']),
                // 購入導線は「メーカー品番＋車種名」の検索（商品URLは持っていない）
                'search_url' => MallSearchLink::motohub(
                    MallSearchLink::query($group['maker'], $modelName, $group['part_number'])
                ),
            ];
        }

        // ショップ数の多い順 → 品番順
        usort($out, fn (array $a, array $b) => [$b['shop_count'], $a['part_number']] <=> [$a['shop_count'], $b['part_number']]);

        return array_slice($out, 0, self::DISPLAY_LIMIT);
    }

    /**
     * モールの商品一覧に「適合（ショップ記載）」を付けるための索引。
     *
     * メーカー品番（正規化）=> ショップ数・複数ショップ記載か・型式。
     *
     * ★ forModel と同じく、その車種ページの世代の型式だけを見る。
     *
     * @return array<string, array{shop_count: int, multi: bool, frame_codes: array<int, string>}>
     */
    public function indexForModel(BikeModel $model): array
    {
        $minShops = max(1, (int) config('mall_fitments.min_shops_for_multi', 2));

        $generation = $this->frameYears->displayableCodes($model);
        if ($generation === []) {
            return [];
        }

        $index = [];

        $rows = AftermarketFitment::query()->visible()
            ->where('bike_model_id', $model->id)
            ->whereIn('frame_code', $generation)
            ->get();

        foreach ($rows as $row) {
            $key = (string) $row->part_number_normalized;

            $index[$key] ??= ['shop_count' => 0, 'multi' => false, 'frame_codes' => [], 'shops_by_mall' => []];

            $mall = (string) $row->mall;
            $index[$key]['shops_by_mall'][$mall] = max($index[$key]['shops_by_mall'][$mall] ?? 0, (int) $row->shop_count);

            if (! in_array($row->frame_code, $index[$key]['frame_codes'], true)) {
                $index[$key]['frame_codes'][] = (string) $row->frame_code;
            }
        }

        foreach ($index as $key => $entry) {
            $count = array_sum($entry['shops_by_mall']);

            $index[$key] = [
                'shop_count' => $count,
                'multi' => $count >= $minShops,
                'frame_codes' => $entry['frame_codes'],
            ];
        }

        return $index;
    }

    /**
     * モールの商品1件に付ける印。適合が無ければ null。
     *
     * ★ 商品名から取り出したメーカー品番で照合する。モールの商品IDは持っていないので使わない。
     *
     * @param  array<string, array{shop_count: int, multi: bool, frame_codes: array<int, string>}>  $index
     * @return array{label: string, frame_codes: array<int, string>, shop_count: int, multi: bool}|null
     */
    public function badgeFor(array $index, string $productName): ?array
    {
        if ($index === []) {
            return null;
        }

        $partNumber = PartsCodeExtractor::extractPartNumber($productName);
        if ($partNumber === null) {
            return null;
        }

        $key = AftermarketFitment::normalize($partNumber);
        if (! isset($index[$key])) {
            return null;
        }

        $entry = $index[$key];

        return [
            'label' => $entry['multi'] ? '適合（ショップ記載・複数ショップ）' : '適合（ショップ記載）',
            'frame_codes' => $entry['frame_codes'],
            'shop_count' => $entry['shop_count'],
            'multi' => $entry['multi'],
        ];
    }
}
