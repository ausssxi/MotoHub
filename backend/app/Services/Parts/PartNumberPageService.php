<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\BikeModel;
use App\Models\BlogPost;
use App\Models\EbayPart;
use App\Models\ModelFitment;
use App\Models\ModelPart;
use App\Models\PartCompanion;
use App\Models\PartManualInfo;
use App\Models\PartPhoto;
use App\Models\PartPriceSnapshot;
use App\Support\HondaPartsCode;
use App\Support\MallSearchLink;
use App\Support\PartCategory;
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
    /** 「同じ車種のほかの部品」に出す件数 */
    private const RELATED_LIMIT = 10;

    /** 同じ枠の候補をどこまで集めるか（出せる10件を作るための打ち切り） */
    private const RELATED_CANDIDATE_LIMIT = 40;

    /** 「この品番を使った記事」に出す件数 */
    private const ARTICLE_LIMIT = 5;

    /** 品番ページに出す自分の写真の枚数 */
    private const PHOTO_LIMIT = 6;

    /** 「店ごとの価格」に出す店の数 */
    private const SHOP_LIMIT = 10;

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

        // 中身が何も無いページは作らない（薄いページを量産しない）。
        // ★ 自分で撮った写真が1枚でもあれば「中身がある」とみなす。
        //   仕入れて実物を撮った品番は、適合車種や価格のデータが揃う前でもページを出したい。
        //   index にはしない（indexable() は適合車種1件以上を要求するので、自動で noindex のまま）。
        if ($page['models'] === [] && $page['products'] === [] && $page['ebay'] === []
            && ($page['photos'] ?? []) === []) {
            return null;
        }

        return $page;
    }

    /**
     * 品番ページを開ける品番だけ、そのURLを返す（開けないものは入らない）。
     *
     *   $service->pageUrls(['43251-K26-900', '10W-30'])
     *     → ['43251-K26-900' => 'https://…/parts/number/43251-K26-900']
     *
     * ■ 判定（404にならないこと）
     *   page() は「適合車種・商品・eBayの出品」のどれかがあればページを出す。
     *   ここで見るのは **適合車種（models）だけ**。models があれば page() は必ず中身を返すので、
     *   true のものは404にならない。
     *   ★ 商品・eBayだけで成り立つページは false になる（＝リンクにしない）。安全側に倒している。
     *     一覧の画面から呼ぶので、1品番ずつ page() を作る（スナップショットのJSONを開く）のは重い。
     *   ★ models() と条件が離れないよう、見るテーブル・列はあちらと同じにし、
     *     テストで「pageUrls が返した品番は page() が null にならない」ことを固定している。
     *
     * ■ 重さ
     *   品番の数にかかわらずクエリは3本（whereIn）。結果は品番の組ごとにキャッシュする。
     *
     * @param  array<int, string|null>  $codes  画面に出す形（ハイフンつきの原文）
     * @return array<string, string> 渡した表記 => 品番ページのURL
     */
    public function pageUrls(array $codes): array
    {
        // 表記 => 照合用のキー（記号を落とした形）
        $keyed = [];
        foreach ($codes as $code) {
            $code = trim((string) $code);
            if ($code === '' || PartNumber::normalize($code) === '') {
                continue;
            }

            $key = ModelPart::normalizePartNumber($code);
            if ($key !== '') {
                $keyed[$code] = $key;
            }
        }

        if ($keyed === []) {
            return [];
        }

        $keys = array_values(array_unique($keyed));
        sort($keys);

        $version = (string) config('part_number_page.cache_version', 'v1');
        $cacheKey = 'part_number_links:v1:'.$version.':'.md5(implode(',', $keys));

        /** @var array<string, true> $linkable */
        $linkable = Cache::remember(
            $cacheKey,
            (int) config('part_number_page.cache_ttl', 1800),
            fn () => $this->keysWithModels($keys)
        );

        $out = [];
        foreach ($keyed as $code => $key) {
            if (isset($linkable[$key])) {
                $out[$code] = route('parts.number', ['code' => PartNumber::normalize($code)]);
            }
        }

        return $out;
    }

    /**
     * 「適合車種が1件以上ある」品番のキー（models() と同じ3つの出どころを見る）。
     *
     * @param  array<int, string>  $keys
     * @return array<string, true>
     */
    private function keysWithModels(array $keys): array
    {
        $out = [];

        // 1. eBayの自動収集（models() と同じ条件：隠していない行・統合されていない車種）
        $found = EbayPart::query()
            ->whereIn('mpn', $keys)
            ->where('is_hidden', false)
            ->whereHas('bikeModel', fn ($q) => $q->whereNull('merged_into_id')->whereNotNull('slug'))
            ->distinct()
            ->pluck('mpn');

        foreach ($found as $key) {
            $out[(string) $key] = true;
        }

        // 2. 確認済みの model_parts
        $found = ModelPart::query()
            ->whereNotNull('verified_at')
            ->whereIn('part_number_normalized', $keys)
            ->whereHas('bikeModel', fn ($q) => $q->whereNull('merged_into_id')->whereNotNull('slug'))
            ->distinct()
            ->pluck('part_number_normalized');

        foreach ($found as $key) {
            $out[(string) $key] = true;
        }

        // 3. 確認済みの model_fitments（品番の列が3つあるので models() と同じくPHPで照合する）
        $remaining = array_values(array_diff($keys, array_keys($out)));
        if ($remaining === []) {
            return $out;
        }

        $rows = ModelFitment::query()
            ->whereNotNull('verified_at')
            ->whereHas('bikeModel', fn ($q) => $q->whereNull('merged_into_id')->whereNotNull('slug'))
            ->get(['recommended_part_no', 'oem_part_no', 'compatible_part_nos']);

        foreach ($rows as $fitment) {
            $values = [$fitment->recommended_part_no, $fitment->oem_part_no];
            foreach ((array) $fitment->compatible_part_nos as $compatible) {
                $values[] = is_array($compatible) ? ($compatible['part_no'] ?? null) : $compatible;
            }

            foreach ($values as $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                $key = ModelPart::normalizePartNumber((string) $value);
                if (in_array($key, $remaining, true)) {
                    $out[$key] = true;
                }
            }
        }

        return $out;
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

        // 手で入れた品番の情報（メーカー・部品名・説明）。見出しはこれを優先する
        $manual = $this->manualInfo($key);

        return [
            'code' => $code,
            'key' => $key,
            'summary' => PartSummary::text($code, $items, $manual),
            // 部品の分類（手入力 → 品番の前半 → その他）。App\Support\PartCategory
            'category' => PartCategory::of($code, $this->makerSlugOf($models)),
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
            // 同じ車種のほかの部品（品番ページ同士をつなぐ内部リンク）
            'related' => $this->relatedParts($models, $key),
            // この品番を使った記事（model_parts.blog_post_id）
            'articles' => $this->articles($key),
            // 一緒に交換することが多い部品（手で紐付けたものだけ・双方向）
            'companions' => $this->companions($key),
            // 店ごとの価格（安い順・最安との差額）。楽天・Yahoo!のスナップショットだけ
            'shops' => $this->shops($items),
            // 純正の最安の日ごとの推移（グラフ用）。3日分たまるまでは画面に出さない
            'history_genuine' => $this->genuineHistory($codes),
            // 自分で撮った写真（part_photos）。モールの画像とは別枠
            'photos' => $this->photos($key),
            // 手で入れた品番の情報（メーカー・部品名・説明）。写真と一緒に入れる
            'manual' => $manual,
            // 価格を取らない相手（Amazon・モノタロウ・モトカスタム店）は検索ページへのリンクだけ
            'links' => MallSearchLink::forPartNumber($code),
            // 海外の純正パーツ店（CMSNL / CJ経由）。.env が揃っているときだけ中身が入る
            'overseas_links' => MallSearchLink::overseasForPartNumber($code),
            // A（入手性）・B（MotoHubの在庫）はまだデータが無い。枠だけ用意しておく
            'availability' => null,
            'shop_items' => [],
        ];
    }

    /**
     * 純正の最安の、日ごとの推移。
     *
     * ■ 何を出すか
     *   part_price_snapshots の各日の payload から、**純正とみなせる商品の最安**を取る。
     *   ★ スナップショットの cheapest_price は「全体の最安」なので使わない
     *     （社外・互換品のほうが安いことが普通にあり、純正の相場に見えてしまう）。
     *   ★ 純正かどうかは毎回 PartGenuine で付け直す（判定を直したら過去の日にも効く）。
     *
     * ■ 使う価格
     *   ★ 楽天・Yahoo!だけ。eBayの価格は使わない（eBay API License Agreement 8.1(d)）。
     *
     * ■ 期間
     *   直近 config('part_number_page.history_days')日ぶん。古い順に並べて返す。
     *   純正が1件も無かった日は飛ばす（0円の点を打たない）。
     *
     * @param  array<int, string>  $codes  品番の表記ゆれ（ハイフンあり／なし）
     * @return array<int, array{date: string, price: int}>
     */
    private function genuineHistory(array $codes): array
    {
        $days = max(1, (int) config('part_number_page.history_days', 30));

        $snapshots = PartPriceSnapshot::query()
            ->whereIn('code', $codes)
            ->orderByDesc('snapshot_date')
            ->limit($days)
            ->get(['snapshot_date', 'payload']);

        $out = [];

        foreach ($snapshots as $snapshot) {
            $prices = [];

            foreach ((array) ($snapshot->payload['items'] ?? []) as $item) {
                $mall = (string) ($item['mall'] ?? '');
                $price = (int) ($item['price'] ?? 0);

                if (! in_array($mall, ['rakuten', 'yahoo'], true) || $price <= 0) {
                    continue;
                }

                if (! PartGenuine::isGenuine((string) ($item['name'] ?? ''), (string) ($item['shop'] ?? ''))) {
                    continue;
                }

                $prices[] = $price;
            }

            if ($prices === []) {
                continue;
            }

            $out[] = [
                'date' => $snapshot->snapshot_date->toDateString(),
                'price' => min($prices),
            ];
        }

        // 古い順（グラフは左から右へ時間が進む）
        return array_values(array_reverse($out));
    }

    /**
     * 店ごとの価格（安い順）と、最安との差額。
     *
     * ■ 使う価格
     *   ★ **楽天・Yahoo!のスナップショットだけ**。eBayの価格は集計・比較に使わない
     *     （eBay API License Agreement 8.1(d)：平均・最安・相場を出さない）。
     *     eBayの出品はページの別枠で「その出品の価格」をそのまま出すだけ。
     *   ★ スナップショットは /parts/compare が1日1回貯めたもの。ここでAPIは叩かない。
     *
     * ■ 並べ方
     *   同じ店の商品が複数あれば、その店のいちばん安いものを1件だけ出す
     *   （同じ店が何行も並ぶと「店ごとの差」が読めない）。
     *   差額は「全体の最安」との差。純正と社外・互換品は混ざるので、行ごとに印を付ける。
     *
     * @param  array<int, array<string, mixed>>  $items  スナップショットの商品（is_genuine 付き）
     * @return array{rows: array<int, array<string, mixed>>, shop_count: int, cheapest: ?int}
     */
    private function shops(array $items): array
    {
        $byShop = [];

        foreach ($items as $item) {
            $mall = (string) ($item['mall'] ?? '');
            $price = (int) ($item['price'] ?? 0);

            // ★ 楽天・Yahoo!だけ。価格が無いものは比較に入れない
            if (! in_array($mall, ['rakuten', 'yahoo'], true) || $price <= 0) {
                continue;
            }

            $shop = trim((string) ($item['shop'] ?? ''));
            $key = $mall.'|'.($shop !== '' ? $shop : (string) ($item['shop_code'] ?? ''));

            if (isset($byShop[$key]) && $byShop[$key]['price'] <= $price) {
                continue;
            }

            $byShop[$key] = [
                'shop' => $shop !== '' ? $shop : '（店名なし）',
                'mall' => $mall,
                'mall_label' => $mall === 'rakuten' ? '楽天市場' : 'Yahoo!ショッピング',
                'price' => $price,
                'url' => (string) ($item['url'] ?? ''),
                'is_genuine' => (bool) ($item['is_genuine'] ?? false),
                // 送料無料（楽天の postage_flag=0 が送料込み）
                'postage_included' => ($item['postage_flag'] ?? null) === 0,
            ];
        }

        if ($byShop === []) {
            return ['rows' => [], 'shop_count' => 0, 'cheapest' => null];
        }

        $rows = array_values($byShop);
        usort($rows, fn (array $a, array $b) => $a['price'] <=> $b['price']);

        $cheapest = (int) $rows[0]['price'];

        $rows = array_map(function (array $row) use ($cheapest): array {
            $row['diff'] = (int) $row['price'] - $cheapest;

            return $row;
        }, $rows);

        return [
            'rows' => array_slice($rows, 0, self::SHOP_LIMIT),
            'shop_count' => count($byShop),
            'cheapest' => $cheapest,
        ];
    }

    /**
     * 自分で撮った写真（part_photos）。
     *
     * ★ モールの画像（楽天・Yahoo!・eBay）とは別枠。あちらは商品カードの中だけで使う。
     * ★ 1枚目をページ最上部と og:image に使う（画面側で先頭を取る）。
     *
     * @return array<int, array{url: string, thumb: string, width: ?int, height: ?int}>
     */
    private function photos(string $key): array
    {
        return PartPhoto::query()
            ->forCode($key)
            ->limit(self::PHOTO_LIMIT)
            ->get()
            ->map(fn (PartPhoto $photo): array => [
                'url' => $photo->url(),
                'thumb' => $photo->thumbUrl(),
                'width' => $photo->width,
                'height' => $photo->height,
            ])
            ->all();
    }

    /**
     * 適合車種のメーカー（全部同じときだけ返す）。
     *
     * 品番の前半から分類を引くときに使う。メーカーが混ざっている品番
     * （共通部品）では決め打ちしない＝分類は引かない（その他になる）。
     *
     * @param  array<int, array<string, mixed>>  $models  models() の戻り
     */
    private function makerSlugOf(array $models): ?string
    {
        $slugs = [];
        foreach ($models as $model) {
            $slug = trim((string) ($model['maker_slug'] ?? ''));
            if ($slug !== '') {
                $slugs[$slug] = true;
            }
        }

        return count($slugs) === 1 ? (string) array_key_first($slugs) : null;
    }

    /**
     * 手で入れた品番の情報（メーカー・部品名・説明）。
     *
     * ★ 品番からメーカーは決められない（5桁-5桁はスズキ・ヤマハ・カワサキが同じ形を使う。
     *   config('ebay.oem_number_formats') の該当する形は unique=false）。だから手入力。
     * ★ 品番ごとの情報だが、入れ場所は part_photos（写真と同じ流れで入れられるため）。
     *   値が入っている最初の写真のものを使う。
     *
     * @return array{maker: ?string, part_name: ?string, note: ?string}
     */
    private function manualInfo(string $key): array
    {
        $info = PartManualInfo::forCode($key);

        return [
            'maker' => $info?->maker,
            'part_name' => $info?->part_name,
            'note' => $info?->note,
            'category' => $info?->category,
        ];
    }

    /**
     * 一緒に交換することが多い部品（手で紐付けたものだけ）。
     *
     * ★ 自動推定はしない。入るのは管理画面で人が紐付けた組だけ（part_companions）。
     * ★ 双方向。組は1行で持ち、「どちらかが自分」で引いてもう片方を出す。
     * ★ 品番ページを開けるものだけ出す（404へのリンクを作らない）。
     *   まだページが無い品番は、データが増えたら自然に出るようになる。
     *
     * @return array<int, array{code: string, url: string, note: ?string}>
     */
    private function companions(string $key): array
    {
        $pairs = PartCompanion::query()->forCode($key)->orderBy('id')->get();

        if ($pairs->isEmpty()) {
            return [];
        }

        $codes = $pairs->map(fn (PartCompanion $pair) => $pair->otherCode($key))->filter()->unique();
        $urls = $this->pageUrls($codes->all());

        $out = [];
        foreach ($pairs as $pair) {
            $code = $pair->otherCode($key);

            if (! isset($urls[$code])) {
                continue;
            }

            $out[] = ['code' => $code, 'url' => $urls[$code], 'note' => $pair->note];
        }

        return $out;
    }

    /**
     * この品番を使った記事。
     *
     * ★ 出どころは model_parts.blog_post_id（取り込み（parts:model-parts-import）が入れている）。
     *   パーツページの「この部品を使った作業記録」と同じデータなので、新しい表は作らない。
     * ★ 公開済みの記事だけ（下書き・予約・削除済みは出さない）。
     *
     * @return array<int, array{title: string, url: string}>
     */
    private function articles(string $key): array
    {
        $ids = ModelPart::query()
            ->where('part_number_normalized', $key)
            ->whereNotNull('blog_post_id')
            ->distinct()
            ->pluck('blog_post_id');

        if ($ids->isEmpty()) {
            return [];
        }

        return BlogPost::query()
            ->published()
            ->whereIn('id', $ids)
            ->orderByDesc('published_at')
            ->limit(self::ARTICLE_LIMIT)
            ->get(['id', 'title', 'slug'])
            ->map(fn (BlogPost $post): array => [
                'title' => (string) $post->title,
                'url' => route('blog.show', $post->slug),
            ])
            ->values()
            ->all();
    }

    /**
     * 同じ車種のほかの部品（品番ページへの内部リンク）。
     *
     * ■ どの車種から集めるか
     *   「この品番が付く車種」のうち **確認済み（verified）と型式一致（frame_match）だけ**。
     *   要確認（unconfirmed）の車種は、そもそもこの品番が付くかどうか確かめていないので、
     *   そこから別の部品へ送ると誤りが広がる。
     *
     * ■ 何を出すか（この順で詰める）
     *   1. 確認済みの部品（model_parts）… 部品名が分かる
     *   2. 確認済みの適合（model_fitments）… バッテリー・プラグなどの消耗品
     *   3. eBayの純正品番（出品数の多い順）
     *   ★ 自分自身は除く。品番ページを開けないもの（pageUrls が返さないもの）も出さない。
     *
     * ■ 重さ
     *   クエリは3本＋pageUrls の3本。結果はページのキャッシュに一緒に乗る
     *   （part_number_page.cache_ttl）。候補は CANDIDATE_LIMIT で打ち切る。
     *
     * @param  array<int, array<string, mixed>>  $models  models() の戻り
     * @return array<int, array{code: string, url: string, label: ?string, model: string}>
     */
    private function relatedParts(array $models, string $key): array
    {
        // 送り先にしてよい車種（確認済み・型式一致）。id => 車種名
        $names = [];
        foreach ($models as $model) {
            if (in_array($model['confidence'] ?? 'unconfirmed', ['verified', 'frame_match'], true)) {
                $names[(int) $model['id']] = (string) $model['name'];
            }
        }

        if ($names === []) {
            return [];
        }

        $ids = array_keys($names);
        $taskLabels = collect((array) config('fitments.tasks', []))
            ->map(fn ($task) => (string) ($task['label'] ?? ''))->all();

        // 正規化キー => 行（同じ品番は先に入れたものを残す＝確認済みが優先される）
        $candidates = [];

        $add = function (?string $code, ?string $label, int $modelId) use (&$candidates, $names, $key): void {
            $code = trim((string) $code);
            if ($code === '' || count($candidates) >= self::RELATED_CANDIDATE_LIMIT) {
                return;
            }

            $codeKey = ModelPart::normalizePartNumber($code);
            // 自分自身・既に入れた品番は飛ばす
            if ($codeKey === '' || $codeKey === $key || isset($candidates[$codeKey])) {
                return;
            }

            $candidates[$codeKey] = [
                'code' => PartNumber::normalize($code),
                'label' => ($label !== null && trim($label) !== '') ? trim($label) : null,
                'model' => $names[$modelId] ?? '',
            ];
        };

        // 1. 確認済みの部品
        $parts = ModelPart::query()->verified()
            ->whereIn('bike_model_id', $ids)
            ->orderBy('display_order')->orderBy('id')
            ->limit(self::RELATED_CANDIDATE_LIMIT)
            ->get(['bike_model_id', 'part_number', 'name_ja']);

        foreach ($parts as $part) {
            $add($part->part_number, $part->name_ja, (int) $part->bike_model_id);
        }

        // 2. 確認済みの適合（推奨品番・新車搭載）
        $fitments = ModelFitment::query()->verified()
            ->whereIn('bike_model_id', $ids)
            ->limit(self::RELATED_CANDIDATE_LIMIT)
            ->get(['bike_model_id', 'task', 'recommended_part_no', 'oem_part_no']);

        foreach ($fitments as $fitment) {
            $label = $taskLabels[(string) $fitment->task] ?? null;
            // ★ オイルは recommended_part_no が粘度（10W-30）で品番ではないので入れない
            if ((string) $fitment->task !== 'oil') {
                $add($fitment->recommended_part_no, $label, (int) $fitment->bike_model_id);
            }
            $add($fitment->oem_part_no, $label, (int) $fitment->bike_model_id);
        }

        // 3. eBayの純正品番（出品数の多い順）
        $ebay = EbayPart::query()
            ->whereIn('bike_model_id', $ids)
            ->where('is_hidden', false)
            ->orderByDesc('live_count')
            ->orderBy('mpn_raw')
            ->limit(self::RELATED_CANDIDATE_LIMIT)
            ->get(['bike_model_id', 'mpn_raw']);

        foreach ($ebay as $part) {
            $add($part->mpn_raw, null, (int) $part->bike_model_id);
        }

        if ($candidates === []) {
            return [];
        }

        // 品番ページを開けるものだけ（404へのリンクを作らない）
        $urls = $this->pageUrls(array_column($candidates, 'code'));

        $out = [];
        foreach ($candidates as $row) {
            if (! isset($urls[$row['code']])) {
                continue;
            }

            $out[] = $row + ['url' => $urls[$row['code']]];

            if (count($out) >= self::RELATED_LIMIT) {
                break;
            }
        }

        return $out;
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
                'maker_slug' => $m->manufacturer->slug ?? '',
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
        // ★ 判定の正は ModelFrameYears::allFrameCodes（取り込み側の「パーツコードが別世代」判定と同じもの）
        return app(ModelFrameYears::class)->allFrameCodes($model);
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
