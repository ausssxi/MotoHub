<?php

declare(strict_types=1);

use App\Models\AftermarketFitment;
use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Services\Parts\AftermarketFitmentService;
use App\Services\Parts\MallFitmentCollector;
use App\Services\Parts\MallFitmentExtractor;
use Illuminate\Support\Facades\Http;

// ------------------------------------------------------------------
// 楽天・Yahoo!の商品説明から社外品の適合を作る（parts:mall-fitments）。
//
// ★ 方針は「少なくても正しい」。推測で適合を作らない。
// ★ 保存するのは事実だけ。商品名・ショップ名・商品URL・モールの商品IDは保存しない
//   （楽天ウェブサービス規約 第10条1項7号・9号。docs/mall-fitments-terms.md）。
// ------------------------------------------------------------------

// ★ テストから本物のモールAPIを叩かない。キーを空にしておき、
//   フェイクしていないリクエストは例外にする（.env に本番のIDが入っているため）。
beforeEach(function () {
    Http::preventStrayRequests();

    config([
        'services.rakuten.app_id' => '',
        'services.rakuten.access_key' => '',
        'services.yahoo_shopping.client_id' => '',
    ]);
});

function mallModel(?string $modelCode = '2BK-MC49'): BikeModel
{
    $mfr = Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);

    return BikeModel::forceCreate([
        'manufacturer_id' => $mfr->id,
        'name' => 'レブル250',
        'display_name' => 'レブル250',
        'slug' => 'rebel-250',
        'displacement' => 249,
        'model_code' => $modelCode,
        'release_year' => 2017,
    ]);
}

/**
 * 楽天・Yahoo!の応答をフェイクする。
 *
 * @param  array<int, array<string, mixed>>  $rakuten  [name, caption, shop]
 * @param  array<int, array<string, mixed>>  $yahoo  [name, description, shop, brand]
 */
function fakeMalls(array $rakuten, array $yahoo = []): void
{
    config([
        'services.rakuten.app_id' => 'dummy-app-id',
        'services.rakuten.access_key' => 'pk_dummy',
        'services.rakuten.affiliate_id' => '',
        'services.yahoo_shopping.client_id' => $yahoo === [] ? '' : 'dummy-client-id',
        'services.yahoo_shopping.valuecommerce_sid' => '',
        'services.yahoo_shopping.valuecommerce_pid' => '',
        // テストでは1検索だけにして、待機も入れない
        'mall_fitments.part_keywords' => ['パーツ'],
        'mall_fitments.request_interval' => 0,
    ]);

    Http::fake([
        'openapi.rakuten.co.jp/*' => Http::response([
            'Items' => array_map(fn (array $i, int $n) => ['Item' => [
                'itemCode' => 'shop:item'.$n,
                'itemName' => $i['name'],
                'itemCaption' => $i['caption'] ?? '',
                'itemPrice' => 3000,
                'itemUrl' => 'https://item.rakuten.co.jp/shop/item'.$n,
                'shopName' => $i['shop'] ?? 'ショップA',
                'mediumImageUrls' => [],
            ]], $rakuten, array_keys($rakuten)),
        ]),
        'shopping.yahooapis.jp/*' => Http::response([
            'hits' => array_map(fn (array $i, int $n) => [
                'code' => 'yitem'.$n,
                'name' => $i['name'],
                'description' => $i['description'] ?? '',
                'price' => 3200,
                'url' => 'https://store.shopping.yahoo.co.jp/shop/item'.$n,
                'seller' => ['name' => $i['shop'] ?? 'ショップY'],
                'brand' => ['name' => $i['brand'] ?? ''],
                'image' => [],
            ], $yahoo, array_keys($yahoo)),
        ]),
    ]);
}

it('適合の見出しの中にその車種の型式があるものだけを採る', function () {
    $extractor = app(MallFitmentExtractor::class);
    $known = ['MC49'];

    // 見出しがあり、その範囲に型式がある → 採用
    $adopted = $extractor->evaluate(
        'ハリケーン HB6-1234 ハンドル レブル250',
        "■適合車種 レブル250（MC49）2017年〜2023年\n■注意 取り付けは専門店へ",
        null,
        $known,
        2017,
        null,
    );
    expect($adopted['status'])->toBe(MallFitmentExtractor::STATUS_ADOPTED)
        ->and($adopted['frame_codes'])->toBe(['MC49'])
        ->and($adopted['part_number'])->toBe('HB6-1234')
        ->and($adopted['year_start'])->toBe(2017)
        ->and($adopted['year_end'])->toBe(2023)
        ->and($adopted['maker'])->toBe('ハリケーン');

    // 見出しが無い（汎用品）→ 採らない
    expect($extractor->evaluate('汎用 バイク フィルター HB7-9999', 'MC49にも使える高品質なフィルターです。', null, $known, 2017, null)['status'])
        ->toBe(MallFitmentExtractor::STATUS_NO_HEADING);

    // 車種名だけで型式が無い → 採らない
    expect($extractor->evaluate('シート レブル250 用 HB6-1234', '【適合車種】レブル250', null, $known, 2017, null)['status'])
        ->toBe(MallFitmentExtractor::STATUS_NO_FRAME_CODE);

    // 別の車種の型式しか無い → 採らない
    expect($extractor->evaluate('シート HB6-1234', '【適合車種】レブル500（PC60）', null, $known, 2017, null)['status'])
        ->toBe(MallFitmentExtractor::STATUS_NO_FRAME_CODE);
});

it('否定の近くにある型式は採らない', function () {
    $extractor = app(MallFitmentExtractor::class);

    foreach ([
        '【適合車種】レブル500 ※MC49には付きません',
        '【適合車種】レブル500（MC49は不適合）',
        '【適合車種】レブル250 MC49（加工が必要）',
    ] as $description) {
        expect($extractor->evaluate('シート HB6-1234', $description, null, ['MC49'], 2017, null)['status'])
            ->toBe(MallFitmentExtractor::STATUS_NEGATED, '「'.$description.'」は採らない');
    }

    // ★ 「不適合」「非適合」の中の「適合」を見出しにしない。
    //   見出しにしてしまうと、否定の語が範囲の手前に残り、範囲の中を見ても気づけない
    foreach ([
        '不適合：MC49',
        '非適合車種：MC49',
        '未適合車種：MC49',
    ] as $description) {
        expect($extractor->evaluate('シート HB6-1234', $description, null, ['MC49'], 2017, null)['status'])
            ->toBe(MallFitmentExtractor::STATUS_NO_HEADING, '「'.$description.'」は見出しにしない');
    }
});

it('年式が書いてあって、その車種の販売年と重ならないものは採らない', function () {
    $extractor = app(MallFitmentExtractor::class);

    // 2008〜2012年 は 2017年〜 と重ならない
    expect($extractor->evaluate('シート HB6-1234', '【適合車種】レブル250 MC49 2008年〜2012年', null, ['MC49'], 2017, null)['status'])
        ->toBe(MallFitmentExtractor::STATUS_YEAR_MISMATCH);

    // 重なれば採る
    expect($extractor->evaluate('シート HB6-1234', '【適合車種】レブル250 MC49 2017年07月〜2023年03月', null, ['MC49'], 2017, null)['status'])
        ->toBe(MallFitmentExtractor::STATUS_ADOPTED);

    // 年式が書いていなければ、年式なしとして採る（推測で埋めない）
    $noYear = $extractor->evaluate('シート HB6-1234', '【適合車種】レブル250 MC49', null, ['MC49'], 2017, null);
    expect($noYear['status'])->toBe(MallFitmentExtractor::STATUS_ADOPTED)
        ->and($noYear['year_start'])->toBeNull()
        ->and($noYear['year_end'])->toBeNull();
});

it('メーカー品番が取れないものは採らない（品番ラベルがあれば採る）', function () {
    $extractor = app(MallFitmentExtractor::class);

    // 商品名にも説明文にも品番が無い
    expect($extractor->evaluate('レブル250 用 カスタムシート', '【適合車種】レブル250 MC49', null, ['MC49'], 2017, null)['status'])
        ->toBe(MallFitmentExtractor::STATUS_NO_PART_NUMBER);

    // 説明文の「品番：」から拾う（キタコの 674-1423000 のような形は商品名からは取れない）
    $labelled = $extractor->evaluate(
        'キタコ エアクリーナー レブル250',
        "【適合車種】レブル250 MC49\n品番：674-1423000",
        null,
        ['MC49'],
        2017,
        null,
    );
    expect($labelled['status'])->toBe(MallFitmentExtractor::STATUS_ADOPTED)
        ->and($labelled['part_number'])->toBe('674-1423000')
        ->and($labelled['maker'])->toBe('キタコ');

    // 型式そのものは品番にしない
    expect($extractor->evaluate('シート MC49', '【適合車種】レブル250 MC49', null, ['MC49'], 2017, null)['status'])
        ->toBe(MallFitmentExtractor::STATUS_NO_PART_NUMBER);
});

it('メーカーの適合表を貼っただけの商品は採らない', function () {
    $extractor = app(MallFitmentExtractor::class);

    $table = '【適合車種】レブル250 MC49／CB250R MC52／PCX JF81／JF84／AA07／AA08／JA44';

    expect($extractor->evaluate('NGK プラグ CR8EH-9', $table, null, ['MC49'], 2017, null)['status'])
        ->toBe(MallFitmentExtractor::STATUS_FITMENT_TABLE);
});

it('型式を持っていない車種は集めない', function () {
    $model = mallModel(modelCode: null);

    $result = app(MallFitmentCollector::class)->collectModel($model, false);

    expect($result['note'])->toBeString()
        ->and(str_contains((string) $result['note'], '型式を持っていません'))->toBeTrue()
        ->and($result['rows'])->toBe([])
        ->and($result['products'])->toBe(0);

    // モールを1回も叩かない（型式が無いと確かめようがないので、叩く意味がない）
    Http::assertNothingSent();
});

it('dry-run では書き込まず、--apply で事実だけを保存する', function () {
    $model = mallModel();

    fakeMalls([
        ['name' => 'ハリケーン HB6-1234 ハンドル レブル250', 'caption' => '【適合車種】レブル250 MC49 2017年〜2023年', 'shop' => 'ショップA'],
        ['name' => '汎用フィルター HB7-9999', 'caption' => '高品質です。', 'shop' => 'ショップB'],
    ]);

    $collector = app(MallFitmentCollector::class);

    $dry = $collector->collectModel($model, false);
    expect($dry['rows'])->toHaveCount(1)
        ->and($dry['dropped'][MallFitmentExtractor::STATUS_NO_HEADING])->toBe(1)
        ->and(AftermarketFitment::count())->toBe(0);

    $applied = $collector->collectModel($model, true);
    expect($applied['new_rows'])->toBe(1)
        ->and(AftermarketFitment::count())->toBe(1);

    $row = AftermarketFitment::sole();
    expect($row->frame_code)->toBe('MC49')
        ->and($row->part_number)->toBe('HB6-1234')
        ->and($row->part_number_normalized)->toBe('HB61234')
        ->and($row->maker)->toBe('ハリケーン')
        ->and($row->mall)->toBe('rakuten')
        ->and($row->year_start)->toBe(2017)
        ->and($row->year_end)->toBe(2023)
        ->and($row->shop_count)->toBe(1)
        ->and($row->last_seen_at)->not->toBeNull();

    // ★ 商品名・ショップ名・商品URL・モールの商品IDはどこにも入っていない
    $dumped = json_encode($row->getAttributes(), JSON_UNESCAPED_UNICODE);
    expect($dumped)->not->toContain('ショップA')
        ->and($dumped)->not->toContain('rakuten.co.jp')
        ->and($dumped)->not->toContain('ハンドル')
        ->and($dumped)->not->toContain('shop:item');

    // 列そのものが無い
    expect(array_keys($row->getAttributes()))
        ->not->toContain('shop_name')
        ->not->toContain('item_url')
        ->not->toContain('product_name');
});

it('同じ品番×型式を2ショップ以上が書いていたら「複数ショップ記載」にする', function () {
    $model = mallModel();

    fakeMalls(
        [
            ['name' => 'ハリケーン HB6-1234 ハンドル レブル250', 'caption' => '【適合車種】レブル250 MC49', 'shop' => 'ショップA'],
            ['name' => '【送料無料】ハリケーン HB6-1234 ハンドル', 'caption' => '【適合車種】レブル250 MC49', 'shop' => 'ショップB'],
            // 同じショップが2回出てきても1ショップとして数える
            ['name' => 'ハリケーン HB6-1234 ハンドル 在庫あり', 'caption' => '【適合車種】レブル250 MC49', 'shop' => 'ショップB'],
        ],
        [
            ['name' => 'ハリケーン HB6-1234 ハンドル', 'description' => '【適合車種】レブル250 MC49', 'shop' => 'ヤフー店', 'brand' => 'ハリケーン'],
        ],
    );

    app(MallFitmentCollector::class)->collectModel($model, true);

    // 行はモールごと（楽天2ショップ・Yahoo!1ショップ）
    expect(AftermarketFitment::count())->toBe(2)
        ->and(AftermarketFitment::where('mall', 'rakuten')->sole()->shop_count)->toBe(2)
        ->and(AftermarketFitment::where('mall', 'yahoo')->sole()->shop_count)->toBe(1);

    // 表示では1行にまとめ、モールをまたいで足した数で「複数ショップ記載」を判断する
    $display = app(AftermarketFitmentService::class)->forModel($model);

    expect($display)->toHaveCount(1)
        ->and($display[0]['part_number'])->toBe('HB6-1234')
        ->and($display[0]['shop_count'])->toBe(3)
        ->and($display[0]['multi'])->toBeTrue()
        ->and($display[0]['malls'])->toBe(['楽天', 'Yahoo!ショッピング'])
        ->and($display[0]['frame_codes'])->toBe(['MC49'])
        // 購入導線は商品URLではなく「メーカー品番＋車種名」の検索
        ->and($display[0]['search_url'])->toContain('HB6-1234');
});

it('パーツマップに「適合（ショップ記載）」が出て、確認済みの適合とは別の枠になる', function () {
    $model = mallModel();

    AftermarketFitment::create([
        'bike_model_id' => $model->id,
        'frame_code' => 'MC49',
        'maker' => 'ハリケーン',
        'part_number' => 'HB6-1234',
        'part_number_normalized' => 'HB61234',
        'mall' => 'rakuten',
        'shop_count' => 2,
        'year_start' => 2017,
        'year_end' => 2023,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    $res = $this->get(route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]))->assertOk();

    $res->assertSee('社外品の適合（ショップ記載）')
        ->assertSee('ショップの商品説明に書かれた適合です。MotoHubは確認していません。')
        ->assertSee('HB6-1234')
        ->assertSee('MC49')
        ->assertSee('複数ショップ記載')
        // MotoHubが確認した適合として出していない
        ->assertDontSee('MotoHubが確認した品番');
});

it('隠した行（is_hidden）は画面に出ない', function () {
    $model = mallModel();

    AftermarketFitment::create([
        'bike_model_id' => $model->id,
        'frame_code' => 'MC49',
        'maker' => 'ハリケーン',
        'part_number' => 'HB6-1234',
        'part_number_normalized' => 'HB61234',
        'mall' => 'rakuten',
        'shop_count' => 2,
        'is_hidden' => true,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    expect(app(AftermarketFitmentService::class)->forModel($model))->toBe([]);

    $this->get(route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]))
        ->assertOk()
        ->assertDontSee('社外品の適合（ショップ記載）');
});

it('モールの商品に印を付けるのは、適合が入っている品番だけ', function () {
    $model = mallModel();

    AftermarketFitment::create([
        'bike_model_id' => $model->id,
        'frame_code' => 'MC49',
        'maker' => 'ハリケーン',
        'part_number' => 'HB6-1234',
        'part_number_normalized' => 'HB61234',
        'mall' => 'rakuten',
        'shop_count' => 2,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    $service = app(AftermarketFitmentService::class);
    $index = $service->indexForModel($model);

    $badge = $service->badgeFor($index, 'ハリケーン HB6-1234 ハンドル レブル250');
    expect($badge)->not->toBeNull()
        ->and($badge['label'])->toBe('適合（ショップ記載・複数ショップ）')
        ->and($badge['frame_codes'])->toBe(['MC49']);

    // 適合が入っていない品番・品番が無い商品には何も付けない
    expect($service->badgeFor($index, 'ハリケーン HB9-0000 ハンドル'))->toBeNull()
        ->and($service->badgeFor($index, 'レブル250 用 カスタムシート'))->toBeNull();
});

it('コマンドは既定 dry-run で、採用した適合と捨てた理由を出す', function () {
    $model = mallModel();

    fakeMalls([
        ['name' => 'ハリケーン HB6-1234 ハンドル レブル250', 'caption' => '【適合車種】レブル250 MC49 2017年〜2023年', 'shop' => 'ショップA'],
        ['name' => '汎用フィルター HB7-9999', 'caption' => '高品質です。', 'shop' => 'ショップB'],
    ]);

    $this->artisan('parts:mall-fitments --models=rebel-250')
        ->expectsOutputToContain('[dry-run]')
        ->expectsOutputToContain('商品名・ショップ名・商品URL・モールの商品IDは保存しません')
        ->expectsOutputToContain('採用した適合 1件')
        ->expectsOutputToContain('適合の見出しが無い 1件')
        ->expectsOutputToContain('dry-run です。DBは何も変えていません')
        ->assertSuccessful();

    expect(AftermarketFitment::count())->toBe(0);
});
