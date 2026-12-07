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

    /** パーツマップの部品1件の行に出す品番の数 */
    private const PARTS_PER_ZONE_ITEM = 3;

    public function __construct(private readonly ModelFrameYears $frameYears) {}

    /**
     * 車種ページ・パーツマップに出す行。
     *
     * 同じメーカー品番は1行にまとめる（型式は並べて出す）。
     *
     * ★ ショップ数は、行が持っている合計（楽天＋Yahoo!）をそのまま使う。
     *   同じ品番が複数の型式に出てくる場合は、いちばん多かった型式の数を採る
     *   （書いているショップはたいてい同じなので、型式ごとに足すと二重に数えることになる）。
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
                'shop_count' => 0,
                'last_seen_at' => $row->last_seen_at,
            ];

            $group = &$grouped[$key];

            if (! in_array($row->frame_code, $group['frame_codes'], true)) {
                $group['frame_codes'][] = (string) $row->frame_code;
            }
            foreach ($row->mallLabels() as $mallLabel) {
                if (! in_array($mallLabel, $group['malls'], true)) {
                    $group['malls'][] = $mallLabel;
                }
            }

            // 型式が複数あるときは、いちばん多かった型式の数を採る（同じ店を二重に数えない）
            $group['shop_count'] = max($group['shop_count'], $row->totalShopCount());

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
            $out[] = $group + [
                'multi' => $group['shop_count'] >= $minShops,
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
     * パーツマップの部品1件ぶんの「社外品（ショップ記載の適合）」。
     *
     * ★ 対応表は config/mall_part_zones.php（モールのジャンル → part_zones の key）。
     *   対応が無いジャンルの適合は、この行には出さず、まとめ枠（forModel）に出る。
     * ★ 出すのは、その車種ページの世代の型式だけ（forModel と同じ）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function forPartKey(BikeModel $model, string $partKey): array
    {
        $genres = $this->genreIdsFor($partKey);
        if ($genres['rakuten'] === [] && $genres['yahoo'] === []) {
            return [];
        }

        $generation = $this->frameYears->displayableCodes($model);
        if ($generation === []) {
            return [];
        }

        $modelName = trim((string) ($model->display_name ?: $model->name));
        $minShops = max(1, (int) config('mall_fitments.min_shops_for_multi', 2));

        $rows = AftermarketFitment::query()
            ->visible()
            ->where('bike_model_id', $model->id)
            ->whereIn('frame_code', $generation)
            ->where(function ($q) use ($genres) {
                if ($genres['rakuten'] !== []) {
                    $q->orWhereIn('rakuten_genre_id', $genres['rakuten']);
                }
                if ($genres['yahoo'] !== []) {
                    $q->orWhereIn('yahoo_category_id', $genres['yahoo']);
                }
            })
            ->orderByDesc('shop_count')
            ->orderBy('part_number')
            ->limit(self::PARTS_PER_ZONE_ITEM)
            ->get();

        return $rows->map(fn (AftermarketFitment $row) => [
            'part_number' => (string) $row->part_number,
            'maker' => $row->maker,
            'frame_codes' => [(string) $row->frame_code],
            'year_label' => $row->yearLabel(),
            'shop_count' => $row->totalShopCount(),
            'multi' => $row->totalShopCount() >= $minShops,
            'malls' => $row->mallLabels(),
            'search_url' => MallSearchLink::motohub(
                MallSearchLink::query($row->maker, $modelName, (string) $row->part_number)
            ),
        ])->all();
    }

    /**
     * 部品ごとの「社外品（ショップ記載の適合）」の件数。
     *
     * ★ 行を閉じたままでも分かるように、ページを描くときに数える。
     *   1部品ずつ問い合わせると31回になるので、1回読んで対応表
     *   （config/mall_part_zones.php）で部品に振り分ける。
     *
     * @param  array<int, string>  $partKeys
     * @return array<string, int>
     */
    public function countsByPartKey(BikeModel $model, array $partKeys): array
    {
        $out = [];
        foreach ($partKeys as $partKey) {
            $out[(string) $partKey] = 0;
        }

        // ジャンルID → 部品キー（モールごと）
        $byGenre = ['rakuten' => [], 'yahoo' => []];
        foreach (['rakuten', 'yahoo'] as $mall) {
            foreach ((array) config('mall_part_zones.'.$mall, []) as $genreId => $keys) {
                foreach ((array) $keys as $key) {
                    if (isset($out[(string) $key])) {
                        $byGenre[$mall][(string) $genreId][] = (string) $key;
                    }
                }
            }
        }

        if ($byGenre['rakuten'] === [] && $byGenre['yahoo'] === []) {
            return $out;
        }

        $generation = $this->frameYears->displayableCodes($model);
        if ($generation === []) {
            return $out;
        }

        $rows = AftermarketFitment::query()
            ->visible()
            ->where('bike_model_id', $model->id)
            ->whereIn('frame_code', $generation)
            ->where(function ($q) use ($byGenre) {
                if ($byGenre['rakuten'] !== []) {
                    $q->orWhereIn('rakuten_genre_id', array_keys($byGenre['rakuten']));
                }
                if ($byGenre['yahoo'] !== []) {
                    $q->orWhereIn('yahoo_category_id', array_keys($byGenre['yahoo']));
                }
            })
            ->get(['rakuten_genre_id', 'yahoo_category_id']);

        foreach ($rows as $row) {
            $keys = [];
            foreach ($byGenre['rakuten'][(string) $row->rakuten_genre_id] ?? [] as $key) {
                $keys[$key] = true;
            }
            foreach ($byGenre['yahoo'][(string) $row->yahoo_category_id] ?? [] as $key) {
                $keys[$key] = true;
            }

            foreach (array_keys($keys) as $key) {
                $out[$key]++;
            }
        }

        return $out;
    }

    /**
     * その部品に対応づけられたモールのジャンル。
     *
     * @return array{rakuten: array<int, string>, yahoo: array<int, string>}
     */
    public function genreIdsFor(string $partKey): array
    {
        $out = ['rakuten' => [], 'yahoo' => []];

        foreach (['rakuten', 'yahoo'] as $mall) {
            foreach ((array) config('mall_part_zones.'.$mall, []) as $genreId => $keys) {
                if (in_array($partKey, (array) $keys, true)) {
                    $out[$mall][] = (string) $genreId;
                }
            }
        }

        return $out;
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

            $index[$key] ??= ['shop_count' => 0, 'multi' => false, 'frame_codes' => []];

            $index[$key]['shop_count'] = max($index[$key]['shop_count'], $row->totalShopCount());

            if (! in_array($row->frame_code, $index[$key]['frame_codes'], true)) {
                $index[$key]['frame_codes'][] = (string) $row->frame_code;
            }
        }

        foreach ($index as $key => $entry) {
            $index[$key]['multi'] = $entry['shop_count'] >= $minShops;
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
