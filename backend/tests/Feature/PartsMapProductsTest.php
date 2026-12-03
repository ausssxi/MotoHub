<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Models\ModelFitment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// ------------------------------------------------------------------
// パーツマップの「部品の行を開くと商品リストが出る」経路。
//
// ★ 外部APIを叩くのは行を開いたときだけ。ページ表示では1件も叩かない。
// ★ 検索語はサーバ側（PartZoneService）で組む。URLには載せない。
// ★ 「0件」と「取得できなかった」を区別する。取得失敗はキャッシュしない。
// ------------------------------------------------------------------

beforeEach(function () {
    // レートゲート（parts:rakuten:next_call_at 等）も毎回まっさらにする
    Cache::flush();

    config([
        'services.rakuten.app_id' => 'test-app-id',
        'services.rakuten.access_key' => 'test-access-key',
        'services.rakuten.affiliate_id' => 'test-affiliate',
        'services.rakuten.item_search_url' => 'https://app.rakuten.co.jp/services/api/IchibaItem/Search/20220601',
        'services.yahoo_shopping.client_id' => 'test-yahoo-id',
    ]);
});

function productModel(array $attrs = []): BikeModel
{
    $mfr = Manufacturer::where('slug', 'yamaha')->first()
        ?? Manufacturer::forceCreate(['name' => 'ヤマハ', 'slug' => 'yamaha']);

    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => $mfr->id,
        'name' => 'sr400',
        'display_name' => 'SR400',
        'slug' => 'sr400',
        'displacement' => 399,
    ], $attrs));
}

/** 部品の行を開いたとき（＝断片を取るとき）のURL。zone / 並び順は config/part_zones.php の順。 */
function itemsUrl(BikeModel $model, string $zone, int $index): string
{
    return route('bikes.model_part_items', [$model->manufacturer->slug, $model->slug, $zone, $index]);
}

/** @param array<int, array{name: string, price?: int, shop?: string}> $items */
function fakeRakuten(array $items): array
{
    return ['Items' => collect($items)->map(fn ($i) => ['Item' => [
        'itemCode' => 'rk:'.md5($i['name']),
        'itemName' => $i['name'],
        'itemPrice' => $i['price'] ?? 3980,
        'itemUrl' => 'https://item.rakuten.co.jp/shop/'.md5($i['name']).'/',
        'shopName' => $i['shop'] ?? '楽天のお店',
        'mediumImageUrls' => [['imageUrl' => 'https://thumbnail.image.rakuten.co.jp/x.jpg?_ex=128x128']],
    ]])->all()];
}

/** @param array<int, array{name: string, price?: int, shop?: string, brand?: string}> $hits */
function fakeYahoo(array $hits): array
{
    return ['hits' => collect($hits)->map(fn ($h) => [
        'code' => 'yh:'.md5($h['name']),
        'name' => $h['name'],
        'price' => $h['price'] ?? 4280,
        'url' => 'https://store.shopping.yahoo.co.jp/shop/'.md5($h['name']).'.html',
        'image' => ['medium' => 'https://item-shopping.c.yimg.jp/i/l/x.jpg'],
        'seller' => ['name' => $h['shop'] ?? 'Yahooのお店'],
        'brand' => ['name' => $h['brand'] ?? ''],
    ])->all()];
}

it('ページ表示では外部APIを1件も叩かない（33部品ぶんまとめて叩かない）', function () {
    Http::fake();
    $model = productModel();

    $this->get(route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]))->assertOk();

    Http::assertNothingSent();
});

it('ページには部品ごとの商品リストのURLが埋まっている（開いたときに呼ぶ）', function () {
    Http::fake();
    $model = productModel();

    $this->get(route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]))
        ->assertOk()
        ->assertSee(itemsUrl($model, 'engine', 0), false)   // スパークプラグ
        ->assertSee(itemsUrl($model, 'front_wheel', 0), false); // フロントタイヤ
});

it('行を開くと商品が出る（商品名・価格・ショップ・メーカー・見るボタン）', function () {
    Http::fake([
        '*rakuten*' => Http::response(fakeRakuten([
            ['name' => 'NGK スパークプラグ BPR6ES', 'price' => 460, 'shop' => 'バイクパーツ館'],
        ])),
        '*yahooapis*' => Http::response(fakeYahoo([
            ['name' => 'NGK プラグ BPR6ES 分離型', 'price' => 520, 'shop' => 'パーツ屋', 'brand' => 'NGK'],
        ])),
    ]);

    $model = productModel();
    ModelFitment::create([
        'bike_model_id' => $model->id,
        'task' => 'plug',
        'frame_code' => '',
        'year_range' => '',
        'recommended_part_no' => 'BPR6ES',
        'verified_at' => '2026-12-01',
    ]);

    $res = $this->get(itemsUrl($model, 'engine', 0))->assertOk();

    // 品番は太字になるので、商品名は品番の前後で見る
    $res->assertSee('NGK スパークプラグ')
        ->assertSee('分離型')
        ->assertSee('<strong class="font-bold text-ink">BPR6ES</strong>', false)
        ->assertSee('460')
        ->assertSee('520')
        ->assertSee('バイクパーツ館')
        ->assertSee('パーツ屋')
        ->assertSee('楽天市場')
        ->assertSee('Yahoo!ショッピング')
        ->assertSee('見る')
        ->assertSee('rel="noopener sponsored"', false)
        ->assertSee('target="_blank"', false);

    // メーカー名は Yahoo! の brand から出す（楽天はメーカーを返さないので出さない）
    $res->assertSee('>NGK<', false);
});

it('品番は商品名の中で太字になる', function () {
    Http::fake([
        '*rakuten*' => Http::response(fakeRakuten([['name' => 'NGKプラグ BPR6ESA 後継品']])),
        '*yahooapis*' => Http::response(fakeYahoo([])),
    ]);

    $model = productModel();
    ModelFitment::create([
        'bike_model_id' => $model->id,
        'task' => 'plug',
        'frame_code' => '',
        'year_range' => '',
        'recommended_part_no' => 'BPR6ES',
        'verified_at' => '2026-12-01',
    ]);

    $this->get(itemsUrl($model, 'engine', 0))
        ->assertOk()
        ->assertSee('<strong class="font-bold text-ink">BPR6ES</strong>A', false);
});

it('タイヤはサイズを太字にして「スペック表記のサイズで検索」と出す', function () {
    Http::fake([
        '*rakuten*' => Http::response(fakeRakuten([['name' => 'ダンロップ TT100GP 90/100-18 タイヤ']])),
        '*yahooapis*' => Http::response(fakeYahoo([])),
    ]);

    $model = productModel(['tire_size_front' => '90/100-18M/C 54S（チューブタイプ）']);

    $this->get(itemsUrl($model, 'front_wheel', 0))
        ->assertOk()
        ->assertSee('スペック表記のサイズで検索')
        ->assertSee('<strong class="font-bold text-ink">90/100-18</strong>', false);
});

it('ラベルは3種類を出し分ける（適合／スペック表記／検索結果）', function () {
    Http::fake([
        '*rakuten*' => Http::response(fakeRakuten([['name' => 'なにかの部品']])),
        '*yahooapis*' => Http::response(fakeYahoo([])),
    ]);

    $model = productModel();
    ModelFitment::create([
        'bike_model_id' => $model->id,
        'task' => 'battery',
        'frame_code' => '',
        'year_range' => '',
        'recommended_part_no' => 'GT4B-5',
        'verified_at' => '2026-12-01',
    ]);

    // 適合データあり（電装のバッテリー）
    $this->get(itemsUrl($model, 'electrical', 0))->assertOk()->assertSee('適合（MotoHub確認済み）');

    // 確認済みデータを持たない部品（エンジンのオイルフィルター）
    $this->get(itemsUrl($model, 'engine', 2))->assertOk()
        ->assertSee('検索結果（適合は商品ページで確認してください）');
});

it('0件なら部品名だけで探し直して、その旨を出す', function () {
    // 「ヤマハ SR400 ガスケット」は0件、「ガスケット」だけなら当たる状況を作る
    Http::fake(function ($request) {
        $url = $request->url();
        $isNarrow = str_contains(urldecode($url), 'SR400');

        if (str_contains($url, 'rakuten')) {
            return Http::response($isNarrow ? ['Items' => []] : fakeRakuten([['name' => '汎用 ガスケット']]));
        }

        return Http::response(['hits' => []]);
    });

    $model = productModel();

    $this->get(itemsUrl($model, 'engine', 4))  // ガスケット
        ->assertOk()
        ->assertSee('汎用 ガスケット')
        ->assertSee('では0件だったので');
});

it('探し直しても0件なら、見つからなかったと伝える', function () {
    Http::fake([
        '*rakuten*' => Http::response(['Items' => []]),
        '*yahooapis*' => Http::response(['hits' => []]),
    ]);

    $model = productModel();

    $this->get(itemsUrl($model, 'engine', 4))
        ->assertOk()
        ->assertSee('商品が見つかりませんでした');
});

it('取得できなかったときは「取得できませんでした」と伝え、キャッシュしない', function () {
    Http::fake([
        '*rakuten*' => Http::response('Rate limit is exceeded.', 429),
        '*yahooapis*' => Http::response('', 500),
    ]);

    $model = productModel();

    $this->get(itemsUrl($model, 'engine', 4))
        ->assertOk()
        ->assertSee('商品情報を取得できませんでした')
        ->assertDontSee('商品が見つかりませんでした');

    // 取得失敗を「0件」として24時間配らないこと
    expect(Cache::get('parts:map_products:v1:'.md5('ヤマハ SR400 ガスケット')))->toBeNull();
});

it('同じ検索語は24時間キャッシュし、2回目はAPIを叩かない', function () {
    Http::fake([
        '*rakuten*' => Http::response(fakeRakuten([['name' => 'エアフィルター 汎用']])),
        '*yahooapis*' => Http::response(fakeYahoo([])),
    ]);

    $model = productModel();
    $url = itemsUrl($model, 'engine', 3); // エアフィルター

    $this->get($url)->assertOk()->assertSee('エアフィルター 汎用');
    $sentAfterFirst = count(Http::recorded());
    expect($sentAfterFirst)->toBeGreaterThan(0);

    $this->get($url)->assertOk()->assertSee('エアフィルター 汎用');
    expect(count(Http::recorded()))->toBe($sentAfterFirst);

    expect(Cache::get('parts:map_products:v1:'.md5('ヤマハ SR400 エアフィルター')))->toBeArray();
});

it('商品は8件までに絞り、両モールから混ぜる', function () {
    $many = collect(range(1, 10))->map(fn ($n) => ['name' => '楽天の商品'.$n])->all();
    $manyY = collect(range(1, 10))->map(fn ($n) => ['name' => 'Yahooの商品'.$n])->all();

    Http::fake([
        '*rakuten*' => Http::response(fakeRakuten($many)),
        '*yahooapis*' => Http::response(fakeYahoo($manyY)),
    ]);

    $model = productModel();
    $html = $this->get(itemsUrl($model, 'engine', 3))->assertOk()->getContent();

    // 商品1件につき「見る」ボタンが1つ（断片の中に他の外部リンクは置いていない）
    expect(substr_count($html, 'rel="noopener sponsored"'))->toBe(8)
        ->and($html)->toContain('楽天の商品1')
        ->and($html)->toContain('Yahooの商品1');
});

it('存在しない部位・並び順は404', function () {
    Http::fake();
    $model = productModel();

    $this->get(itemsUrl($model, 'engine', 99))->assertNotFound();
    $this->get('/bikes/yamaha/sr400/parts/items/nowhere/0')->assertNotFound();
});

it('JSなしでも探せるよう、行の中に検索リンクは残っている', function () {
    Http::fake();
    $model = productModel();

    $this->get(route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]))
        ->assertOk()
        ->assertSee('商品を見る')
        ->assertSee('Yahoo!ショッピング')
        ->assertSee('Amazon');
});
