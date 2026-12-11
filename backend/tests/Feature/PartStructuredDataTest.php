<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Models\PartPhoto;
use App\Models\PartPriceSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * 品番ページの構造化データ（App\Support\PartStructuredData）。
 *
 * 見張ること（根拠はGoogleの公式ドキュメント。PartStructuredData の冒頭にまとめてある）:
 *   1. Product と BreadcrumbList を出す。merchant listing 用の項目（配送・返品・在庫）は出さない
 *   2. AggregateOffer に入れるのは **楽天・Yahoo!の純正・円** だけ。eBayのドルは入れない（8.1(d)）
 *   3. 数えるのは画面に出ている価格だけ（出していない価格を数えない）
 *   4. スナップショットが古い品番は価格を出さない（priceValidUntil が過去だと snippet が出ない）
 *   5. aggregateRating / review は入れない（モールの星はMotoHubが集めたものではない）
 *   6. noindex のページには何も出さない
 */

uses(RefreshDatabase::class);

function sdMaker(string $name = 'ホンダ', string $slug = 'honda'): Manufacturer
{
    return Manufacturer::where('slug', $slug)->first()
        ?? Manufacturer::forceCreate(['name' => $name, 'slug' => $slug]);
}

function sdModel(string $slug = 'cbr250rr-sd', ?Manufacturer $maker = null): BikeModel
{
    return BikeModel::where('slug', $slug)->first()
        ?? BikeModel::forceCreate([
            'manufacturer_id' => ($maker ?? sdMaker())->id,
            'name' => 'CBR250RR '.$slug,
            'display_name' => 'CBR250RR',
            'slug' => $slug,
            'displacement' => 249,
        ]);
}

/** 確認済みの部品を1件（＝適合車種あり） */
function sdPart(BikeModel $model, string $number = '16211-KAZ-000'): ModelPart
{
    return ModelPart::create([
        'bike_model_id' => $model->id,
        'system' => 'carburetor',
        'name_ja' => 'インシュレーター',
        'maker' => 'ホンダ',
        'kind' => 'oem',
        'part_number' => $number,
        'part_number_normalized' => ModelPart::normalizePartNumber($number),
        'verified_at' => '2026-12-01',
    ]);
}

function sdItem(string $mall, int $price, string $name, string $shop): array
{
    return [
        'mall' => $mall,
        'name' => $name,
        'price' => $price,
        'image' => 'https://thumbnail.image.rakuten.co.jp/x.jpg',
        'url' => 'https://item.rakuten.co.jp/shop/'.$price.'/',
        'shop' => $shop,
        'shipping' => 'extra',
    ];
}

/**
 * 価格の記録を3日ぶん入れる（index の条件を満たすため）。最新の日の商品だけを渡す。
 *
 * @param  array<int, array<string, mixed>>  $items
 */
function sdSnapshots(string $code, array $items, int $latestDaysAgo = 0): void
{
    for ($i = 0; $i < 3; $i++) {
        $date = today()->subDays($latestDaysAgo + $i)->toDateString();

        PartPriceSnapshot::create([
            'code' => $code,
            'version' => config('part_price_compare.version', 'v1'),
            'snapshot_date' => $date,
            'payload' => ['items' => $items, 'obtained' => ['rakuten' => true, 'yahoo' => true]],
            'rakuten_count' => count(array_filter($items, fn ($x) => ($x['mall'] ?? '') === 'rakuten')),
            'yahoo_count' => count(array_filter($items, fn ($x) => ($x['mall'] ?? '') === 'yahoo')),
            'cheapest_price' => min(array_map(fn ($x) => (int) $x['price'], $items)),
            'fetched_at' => now(),
        ]);
    }
}

/**
 * ページのJSON-LDを種類ごとに取り出す。
 *
 * ★ サイト共通の Organization / WebSite（@graph、どのページにも出る）は数えない。
 *   見たいのは品番ページが足したぶんだけ。
 *
 * @return array<string, array<string, mixed>>
 */
function sdSchemas(string $html): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

    $out = [];
    foreach ($m[1] as $json) {
        $decoded = json_decode(trim($json), true);
        expect($decoded)->toBeArray();

        $type = (string) ($decoded['@type'] ?? '');
        if (in_array($type, ['Product', 'BreadcrumbList'], true)) {
            $out[$type] = $decoded;
        }
    }

    return $out;
}

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

it('Product と BreadcrumbList を出す（買えるページのふりはしない）', function () {
    $model = sdModel();
    sdPart($model);
    PartPhoto::create([
        'code' => '16211-KAZ-000',
        'code_normalized' => ModelPart::normalizePartNumber('16211-KAZ-000'),
        'path' => 'part-photos/16211-kaz-000-aaa.webp',
        'thumb_path' => 'part-photos/16211-kaz-000-aaa-thumb.webp',
        'width' => 1200,
        'height' => 900,
        'bytes' => 1234,
        'sort' => 1,
        'original_name' => '16211-KAZ-000.jpg',
    ]);
    sdSnapshots('16211-KAZ-000', [
        sdItem('rakuten', 1571, 'ホンダ純正 インシュレーター 16211-KAZ-000', 'テスト商店'),
        sdItem('yahoo', 1540, 'ホンダ純正 インシュレーター 16211-KAZ-000', 'ヤフー商店'),
    ]);

    $schemas = sdSchemas($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent());

    expect($schemas)->toHaveKeys(['Product', 'BreadcrumbList']);

    $product = $schemas['Product'];

    expect($product['name'])->toContain('16211-KAZ-000')
        ->and($product['mpn'])->toBe('16211-KAZ-000')
        ->and($product['brand']['name'])->toBe('ホンダ')
        // 画像は自分で撮った写真だけ（モールの画像は入れない）
        ->and($product['image'][0])->toContain('part-photos/')
        ->and(json_encode($product))->not->toContain('rakuten.co.jp')
        // 買えるページ（merchant listing）のふりをしない
        ->and($product)->not->toHaveKey('hasMerchantReturnPolicy')
        ->and($product)->not->toHaveKey('shippingDetails')
        ->and($product['offers'] ?? [])->not->toHaveKey('availability')
        // モールの星は使わない
        ->and($product)->not->toHaveKey('aggregateRating')
        ->and($product)->not->toHaveKey('review')
        // 売っているのはMotoHubではないので在庫番号は名乗らない
        ->and($product)->not->toHaveKey('sku');

    // パンくずは パーツ → 品番
    expect($schemas['BreadcrumbList']['itemListElement'][0]['name'])->toBe('パーツ')
        ->and($schemas['BreadcrumbList']['itemListElement'][1]['name'])->toBe('16211-KAZ-000');
});

it('AggregateOffer は楽天・Yahoo!の純正・円だけを数える', function () {
    $model = sdModel();
    sdPart($model);
    sdSnapshots('16211-KAZ-000', [
        sdItem('rakuten', 1571, 'ホンダ純正 インシュレーター 16211-KAZ-000', 'テスト商店'),
        sdItem('yahoo', 1540, 'ホンダ純正 インシュレーター 16211-KAZ-000', 'ヤフー商店'),
        // 社外・互換品は入れない（同じ品番でも別の物）
        sdItem('rakuten', 980, 'インシュレーター 16211-KAZ-000 対応 互換品', '社外パーツ店'),
    ]);

    $product = sdSchemas($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent())['Product'];
    $offers = $product['offers'];

    expect($offers['@type'])->toBe('AggregateOffer')
        ->and($offers['priceCurrency'])->toBe('JPY')
        ->and($offers['lowPrice'])->toBe(1540)
        ->and($offers['highPrice'])->toBe(1571)
        ->and($offers['offerCount'])->toBe(2)
        // 社外品の980円は入らない
        ->and($offers['lowPrice'])->not->toBe(980)
        // 取得日＋7日
        ->and($offers['priceValidUntil'])->toBe(today()->addDays(7)->toDateString());
});

it('純正が1件も無ければ価格を出さない（Product だけ出す）', function () {
    $model = sdModel();
    sdPart($model);
    sdSnapshots('16211-KAZ-000', [
        sdItem('rakuten', 980, 'インシュレーター 16211-KAZ-000 対応 互換品', '社外パーツ店'),
        sdItem('yahoo', 1200, 'インシュレーター 16211-KAZ-000 適合品', 'ヤフー商店'),
    ]);

    $product = sdSchemas($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent())['Product'];

    expect($product)->not->toHaveKey('offers')
        ->and(json_encode($product))->not->toContain('980');
});

it('スナップショットが古い品番は価格を出さない', function () {
    $model = sdModel();
    sdPart($model);
    // いちばん新しい記録が8日前（offer_max_age_days = 7 を超える）
    sdSnapshots('16211-KAZ-000', [
        sdItem('rakuten', 1571, 'ホンダ純正 インシュレーター 16211-KAZ-000', 'テスト商店'),
    ], latestDaysAgo: 8);

    $product = sdSchemas($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent())['Product'];

    expect($product['mpn'])->toBe('16211-KAZ-000')
        ->and($product)->not->toHaveKey('offers');
});

it('eBayの出品だけの品番では価格を出さない（ドルを混ぜない）', function () {
    $model = sdModel();
    sdPart($model);
    sdSnapshots('16211-KAZ-000', [
        sdItem('rakuten', 1571, 'ホンダ純正 インシュレーター 16211-KAZ-000', 'テスト商店'),
    ]);

    // eBayの出品を足しても、通貨はJPYのまま・件数も増えない
    $part = \App\Models\EbayPart::create([
        'bike_model_id' => $model->id,
        'mpn' => \App\Models\EbayPart::normalize('16211-KAZ-000'),
        'mpn_raw' => '16211-KAZ-000',
        'brand' => 'Honda',
        'category' => 'genuine',
        'source' => 'title',
        'live_count' => 1,
        'is_hidden' => false,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);
    $part->sources()->create([
        'item_id' => 'v1|111|0',
        'title' => 'HONDA Genuine Insulator 16211-KAZ-000',
        'item_web_url' => 'https://www.ebay.com/itm/111',
        'price_value' => 25.00,
        'price_currency' => 'USD',
        'is_live' => true,
        'checked_at' => now(),
    ]);

    Cache::flush();

    $product = sdSchemas($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent())['Product'];

    expect($product['offers']['priceCurrency'])->toBe('JPY')
        ->and($product['offers']['offerCount'])->toBe(1)
        ->and(json_encode($product['offers']))->not->toContain('USD')
        ->and(json_encode($product['offers']))->not->toContain('25');
});

it('メーカーが混ざる共通部品では brand を名乗らない', function () {
    $honda = sdModel('cbr250rr-sd');
    $yamaha = sdModel('yamaha-sd', sdMaker('ヤマハ', 'yamaha'));
    sdPart($honda);
    sdPart($yamaha);
    sdSnapshots('16211-KAZ-000', [
        sdItem('rakuten', 1571, 'ホンダ純正 インシュレーター 16211-KAZ-000', 'テスト商店'),
    ]);

    $product = sdSchemas($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent())['Product'];

    expect($product)->not->toHaveKey('brand');
});

it('noindex のページには構造化データを出さない', function () {
    $model = sdModel();
    sdPart($model);
    // 価格の記録1日ぶん・商品1件＝index の条件（3日 または 3件）を満たさない
    PartPriceSnapshot::create([
        'code' => '16211-KAZ-000',
        'version' => config('part_price_compare.version', 'v1'),
        'snapshot_date' => today()->toDateString(),
        'payload' => ['items' => [sdItem('rakuten', 1571, 'ホンダ純正 インシュレーター 16211-KAZ-000', 'テスト商店')]],
        'rakuten_count' => 1,
        'yahoo_count' => 0,
        'cheapest_price' => 1571,
        'fetched_at' => now(),
    ]);

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('noindex, follow')
        ->and(sdSchemas($html))->toBe([]);
});

it('config で止められる', function () {
    config(['part_number_page.schema.enabled' => false]);

    $model = sdModel();
    sdPart($model);
    sdSnapshots('16211-KAZ-000', [
        sdItem('rakuten', 1571, 'ホンダ純正 インシュレーター 16211-KAZ-000', 'テスト商店'),
    ]);

    expect(sdSchemas($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent()))->toBe([]);
});
