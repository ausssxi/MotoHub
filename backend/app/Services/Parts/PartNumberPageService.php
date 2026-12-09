<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\ModelFitment;
use App\Models\ModelPart;
use App\Models\PartPriceSnapshot;
use App\Support\HondaPartsCode;
use App\Support\MallSearchLink;
use App\Support\PartGenuine;
use App\Support\PartNumber;
use Illuminate\Support\Facades\Cache;

/**
 * 品番ページ（/parts/number/{品番}）に出すものを集める。
 *
 * ★ モールAPIは一切叩かない。読むのはDBだけ:
 *     part_price_snapshots … 価格（/parts/compare が1日1回貯めたもの）と商品の一覧
 *     ebay_parts / ebay_part_sources … eBayの出品（6時間以内に確認したものだけ）
 *     ebay_parts / model_parts / model_fitments … この品番が付く車種
 *   以前 /parts/compare がページを開くたびにAPIを叩いて502を招いたので、同じ作りにしない。
 *
 * ★ 入手性（A）とMotoHubの在庫（B）はまだ無いので、置き場所だけ用意して null を返す。
 *   データが無いときは画面に何も出さない。
 */
final class PartNumberPageService
{
    /**
     * ページ1枚ぶんのデータ。中身が何も無ければ null（コントローラで404）。
     *
     * @return array<string, mixed>|null
     */
    public function page(string $rawCode): ?array
    {
        $key = ModelPart::normalizePartNumber($rawCode);  // 照合用（記号を落とした形）
        if ($key === '' || PartNumber::normalize($rawCode) === '') {
            return null;
        }

        // 表示・リンク用の形。DBに「16211-KAZ-000」のようなハイフンつきの原文があればそれを正とする。
        // ebay_parts.mpn は記号を落とした形（16211KAZ000）なので、そのままURLに出すと
        // part_price_snapshots（ハイフンつきで保存）と突き合わせられない。
        $code = $this->displayCode($rawCode, $key);

        $version = (string) config('part_number_page.cache_version', 'v1');
        $cacheKey = 'part_number_page:'.$version.':'.md5($key);

        $page = Cache::remember(
            $cacheKey,
            (int) config('part_number_page.cache_ttl', 1800),
            fn () => $this->build($code, $key)
        );

        // 中身が何も無いページは作らない（薄いページを量産しない）
        if ($page['models'] === [] && $page['products'] === [] && $page['ebay'] === []) {
            return null;
        }

        return $page;
    }

    /**
     * index にしてよいページか（満たさなければ noindex, follow）。
     *
     * @param  array<string, mixed>  $page
     */
    public function indexable(array $page): bool
    {
        $rules = (array) config('part_number_page.index', []);

        if (count($page['models']) < (int) ($rules['min_models'] ?? 1)) {
            return false;
        }

        return count($page['history']) >= (int) ($rules['min_snapshot_days'] ?? 3)
            || count($page['products']) >= (int) ($rules['min_products'] ?? 3);
    }

    /**
     * 表示・リンクに使う品番の形。ハイフンつきの原文がDBにあればそれを使う。
     */
    private function displayCode(string $rawCode, string $key): string
    {
        $candidates = [
            EbayPart::query()->where('mpn', $key)->orderByDesc('live_count')->value('mpn_raw'),
            ModelPart::query()->where('part_number_normalized', $key)->value('part_number'),
        ];

        foreach ($candidates as $candidate) {
            $value = PartNumber::normalize((string) $candidate);
            // 記号が入っている（＝区切りが分かる）形を優先する
            if ($value !== '' && $value !== $key) {
                return $value;
            }
        }

        return PartNumber::normalize($rawCode);
    }

    /**
     * @return array<string, mixed>
     */
    private function build(string $code, string $key): array
    {
        $models = $this->models($key, $code);

        // スナップショットは「ハイフンつきの形」で保存されている。URLの形と原文の形の両方で引く
        $codes = array_values(array_unique([$code, $key]));

        $snapshot = PartPriceSnapshot::query()
            ->whereIn('code', $codes)
            ->orderByDesc('snapshot_date')
            ->first();

        $history = PartPriceSnapshot::query()
            ->whereIn('code', $codes)
            ->whereNotNull('cheapest_price')
            ->orderByDesc('snapshot_date')
            ->limit((int) config('part_number_page.history_days', 30))
            ->get(['snapshot_date', 'cheapest_price', 'rakuten_count', 'yahoo_count'])
            ->map(fn (PartPriceSnapshot $row): array => [
                'date' => $row->snapshot_date->toDateString(),
                'price' => (int) $row->cheapest_price,
            ])
            ->values()
            ->all();

        $items = $snapshot !== null ? (array) ($snapshot->payload['items'] ?? []) : [];

        // 純正かどうかは商品名と店名から毎回付け直す（判定を直したら保存済みのスナップショットにも効く）
        $items = array_map(function (array $item): array {
            $item['is_genuine'] = PartGenuine::isGenuine(
                (string) ($item['name'] ?? ''),
                (string) ($item['shop'] ?? '')
            );

            return $item;
        }, $items);

        $products = $this->products($items);

        // 純正の最安は別に出す。社外・互換品のほうが安いことが普通にあり、
        // 全体の最安だけだと「純正の相場」と誤解される
        $genuinePrices = array_values(array_map(
            fn (array $i) => (int) $i['price'],
            array_filter($items, fn (array $i) => ($i['is_genuine'] ?? false) && ($i['price'] ?? 0) > 0)
        ));
        sort($genuinePrices);

        return [
            'code' => $code,
            'key' => $key,
            'summary' => PartSummary::text($code, $items),
            'models' => $models,
            // 同じ品番が複数の車種に付いていれば「共通部品」。判定は ebay_parts の行がそれぞれ
            // EbayPartClassifier を通っていることに依る（このサービスでは判定し直さない）
            'shared' => count($models) > 1,
            'snapshot_date' => $snapshot?->snapshot_date?->toDateString(),
            'cheapest' => $snapshot?->cheapest_price !== null ? (int) $snapshot->cheapest_price : null,
            'genuine_cheapest' => $genuinePrices[0] ?? null,
            'history' => $history,
            'products' => $products,
            // 画面は「純正」と「社外・互換品」に分けて並べる
            'products_genuine' => array_values(array_filter($products, fn (array $i) => $i['is_genuine'] ?? false)),
            'products_aftermarket' => array_values(array_filter($products, fn (array $i) => ! ($i['is_genuine'] ?? false))),
            'ebay' => $this->ebayListings($key),
            // 価格を取らない相手（Amazon・モノタロウ・モトカスタム店）は検索ページへのリンクだけ
            'links' => MallSearchLink::forPartNumber($code),
            // A（入手性）・B（MotoHubの在庫）はまだデータが無い。枠だけ用意しておく
            'availability' => null,
            'shop_items' => [],
        ];
    }

    /**
     * この品番が付く車種。ebay_parts（自動収集）・model_parts（確認済み）・model_fitments（確認済み）から集める。
     *
     * @return array<int, array<string, mixed>>
     */
    private function models(string $key, string $code): array
    {
        // 確認済み（MotoHubが人で確かめたもの）の車種IDを先に押さえる
        $verifiedIds = ModelPart::query()->whereNotNull('verified_at')
            ->where('part_number_normalized', $key)->pluck('bike_model_id');

        $ids = EbayPart::query()
            ->where('mpn', $key)
            ->where('is_hidden', false)
            ->pluck('bike_model_id');

        $ids = $ids->merge($verifiedIds);

        // model_fitments は品番の列が3つ（推奨・OEM・互換のJSON）あるので、PHPで照合する。
        // 行数が少ない（本番264行）ので全件読んでよい。
        $verifiedIds = $verifiedIds->merge(
            ModelFitment::query()->whereNotNull('verified_at')
                ->get(['bike_model_id', 'recommended_part_no', 'oem_part_no', 'compatible_part_nos'])
                ->filter(function (ModelFitment $f) use ($key): bool {
                    $values = [$f->recommended_part_no, $f->oem_part_no];
                    foreach ((array) $f->compatible_part_nos as $compatible) {
                        $values[] = is_array($compatible) ? ($compatible['part_no'] ?? null) : $compatible;
                    }

                    foreach ($values as $value) {
                        if ($value !== null && $value !== '' && ModelPart::normalizePartNumber((string) $value) === $key) {
                            return true;
                        }
                    }

                    return false;
                })
                ->pluck('bike_model_id')
        );

        $verifiedIds = $verifiedIds->filter()->unique();
        $ids = $ids->merge($verifiedIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return BikeModel::query()
            ->whereIn('id', $ids)
            ->whereNull('merged_into_id')
            ->whereNotNull('slug')
            ->with('manufacturer:id,name,slug')
            ->withCount(['listings as stock' => fn ($q) => $q->active()])
            ->get()
            ->sortByDesc('stock')
            ->map(fn (BikeModel $m): array => [
                'id' => $m->id,
                'name' => $m->display_label,
                'maker' => $m->manufacturer->name ?? '',
                'stock' => (int) $m->stock,
                'url' => $m->seo_url,
                // 確かさを3段に分ける（確認済み / 型式が一致 / 要確認）
                ...$this->confidence($m, $code, $verifiedIds->contains($m->id)),
                'parts_url' => $m->manufacturer?->slug
                    ? route('bikes.model_parts', [$m->manufacturer->slug, $m->slug])
                    : null,
            ])
            ->values()
            ->all();
    }

    /**
     * その車種の確かさ。3段に分ける。
     *
     *   verified    … MotoHubが人で確かめたデータ（model_parts / model_fitments）
     *   frame_match … ホンダのパーツコード表（config/honda_parts_codes.php）と型式が一致した
     *   unconfirmed … 表に無い（分からない）／型式が合わなかった
     *
     * ★ 合わなかった車種も消さない。KAZ のように本当に複数世代で共通の品番があるため、
     *   「要確認」として理由つきで出す。
     *
     * @return array{confidence: string, confidence_note: ?string}
     */
    private function confidence(BikeModel $model, string $code, bool $verified): array
    {
        if ($verified) {
            return ['confidence' => 'verified', 'confidence_note' => null];
        }

        $frameCodes = $this->frameCodesOf($model);
        $matches = HondaPartsCode::matches($code, $frameCodes);

        if ($matches === true) {
            return ['confidence' => 'frame_match', 'confidence_note' => null];
        }

        if ($matches === false) {
            $allowed = implode('・', HondaPartsCode::frameCodes($code) ?? []);

            return [
                'confidence' => 'unconfirmed',
                'confidence_note' => 'この品番は '.$allowed.' 向けとして記録しています（この車種の型式と一致しません）',
            ];
        }

        return ['confidence' => 'unconfirmed', 'confidence_note' => null];
    }

    /**
     * その車種の型式（世代が複数ある車種があるので配列）。
     * bike_models.model_code と、別名表の型式（aliases / frame_years）から集める。
     *
     * @return array<int, string>
     */
    private function frameCodesOf(BikeModel $model): array
    {
        $classifier = app(EbayPartClassifier::class);

        $codes = [$classifier->frameCodeOf($model->model_code)];

        $entry = config('ebay_model_aliases.'.$model->slug, []);
        $entry = is_array($entry) ? $entry : [];

        foreach (array_keys((array) ($entry['frame_years'] ?? [])) as $frameCode) {
            $codes[] = (string) $frameCode;
        }

        // 別名に型式そのものが入っていることがある（['CB400SF','NC31','NC39','NC42']）
        foreach ($classifier->aliases($model) as $alias) {
            if (preg_match('/^[A-Z]{2,3}\d{2,3}[A-Z]?$/i', $alias) === 1) {
                $codes[] = $alias;
            }
        }

        return array_values(array_unique(array_filter(array_map(
            fn ($code) => $code === null ? '' : mb_strtoupper(trim((string) $code)),
            $codes
        ))));
    }

    /**
     * スナップショットに入っている商品（楽天・Yahoo!）。安い順にモールごとの上限まで。
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function products(array $items): array
    {
        $limit = max(1, (int) config('part_number_page.max_products_per_mall', 6));
        $images = (array) config('part_number_page.images', []);

        $out = [];
        foreach (['rakuten', 'yahoo'] as $mall) {
            $rows = array_values(array_filter($items, fn (array $i) => ($i['mall'] ?? '') === $mall));
            usort($rows, fn (array $a, array $b) => ($a['price'] ?? 0) <=> ($b['price'] ?? 0));

            foreach (array_slice($rows, 0, $limit) as $row) {
                // 画像を出さない設定のモールは、URLを空にして渡す（画面側で分岐を増やさない）
                if (! ($images[$mall] ?? true)) {
                    $row['image'] = '';
                }
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * eBayの出品（6時間以内に確認したものだけ）。品番は1つなので、車種をまたいでまとめる。
     *
     * @return array<int, array<string, mixed>>
     */
    private function ebayListings(string $key): array
    {
        $showImage = (bool) (config('part_number_page.images.ebay') ?? true);

        return EbayPart::query()
            ->displayable()
            ->where('mpn', $key)
            ->with(['bikeModel.manufacturer:id,name,slug', 'sources' => fn ($q) => $q
                ->where('is_live', true)
                ->where('checked_at', '>=', EbayPart::freshSince())
                ->orderByDesc('checked_at'),
            ])
            ->get()
            ->map(function (EbayPart $part) use ($showImage): ?array {
                $source = $part->sources->first();
                if ($source === null) {
                    return null;
                }

                return [
                    'mpn' => $part->mpn_raw ?: $part->mpn,
                    'brand' => $part->brand,
                    'model' => $part->bikeModel?->display_label,
                    'title' => $source->title,
                    // ★ 価格はその出品の価格をそのまま出すだけ（平均・最安・相場は出さない。規約8.1(d)）
                    'price' => $source->price_value !== null
                        ? rtrim(rtrim(number_format((float) $source->price_value, 2), '0'), '.').' '.($source->price_currency ?: 'USD')
                        : null,
                    'url' => $source->item_affiliate_web_url ?: $source->item_web_url,
                    // ★ 画像はeBayのURLをそのまま参照する（保存しない）
                    'image' => $showImage ? (string) $source->image_url : '',
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
