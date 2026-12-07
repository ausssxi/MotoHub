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

/**
 * 型式ごとの販売年（ModelFrameYears::yearsOf が返す形）。
 * MC49 は現行（2017年〜）、MC13 は旧CMX250（1985-2016）。
 *
 * @return array<string, array{start: int|null, end: int|null}>
 */
function mallFrameYears(): array
{
    return [
        'MC49' => ['start' => 2017, 'end' => null],
        'MC13' => ['start' => 1985, 'end' => 2016],
    ];
}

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
        // （メーカー名の検索も止める。止めないと同じフェイクが何度も返って件数が増える）
        'mall_fitments.part_keywords' => ['パーツ'],
        'mall_fitments.maker_keywords' => [],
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
                // 楽天はジャンルIDを返す（ジャンル名は返さない）
                'genreId' => $i['genre'] ?? '',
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
                // Yahoo!はジャンルIDと名前を返す
                'genreCategory' => ['id' => $i['genre'] ?? '', 'name' => $i['genre_name'] ?? ''],
                'image' => [],
            ], $yahoo, array_keys($yahoo)),
        ]),
    ]);
}

it('適合の見出しの中にその車種の型式があるものだけを採る', function () {
    $extractor = app(MallFitmentExtractor::class);
    $years = mallFrameYears();
    $known = ['MC49'];

    // 見出しがあり、その範囲に型式がある → 採用
    $adopted = $extractor->evaluate(
        'ハリケーン HB6-1234 ハンドル レブル250',
        "■適合車種 レブル250（MC49）2017年〜2023年\n■注意 取り付けは専門店へ",
        null,
        $known,
        $years,
    );
    expect($adopted['status'])->toBe(MallFitmentExtractor::STATUS_ADOPTED)
        ->and($adopted['frame_codes'])->toBe(['MC49'])
        ->and($adopted['part_number'])->toBe('HB6-1234')
        ->and($adopted['year_start'])->toBe(2017)
        ->and($adopted['year_end'])->toBe(2023)
        ->and($adopted['maker'])->toBe('ハリケーン');

    // 見出しが無い（汎用品）→ 採らない
    expect($extractor->evaluate('汎用 バイク フィルター HB7-9999', 'MC49にも使える高品質なフィルターです。', null, $known, $years)['status'])
        ->toBe(MallFitmentExtractor::STATUS_NO_HEADING);

    // 車種名だけで型式が無い → 採らない
    expect($extractor->evaluate('シート レブル250 用 HB6-1234', '【適合車種】レブル250', null, $known, $years)['status'])
        ->toBe(MallFitmentExtractor::STATUS_NO_FRAME_CODE);

    // 別の車種の型式しか無い → 採らない
    expect($extractor->evaluate('シート HB6-1234', '【適合車種】レブル500（PC60）', null, $known, $years)['status'])
        ->toBe(MallFitmentExtractor::STATUS_NO_FRAME_CODE);
});

it('否定の近くにある型式は採らない', function () {
    $extractor = app(MallFitmentExtractor::class);
    $years = mallFrameYears();

    foreach ([
        '【適合車種】レブル500 ※MC49には付きません',
        '【適合車種】レブル500（MC49は不適合）',
        '【適合車種】レブル250 MC49（加工が必要）',
    ] as $description) {
        expect($extractor->evaluate('シート HB6-1234', $description, null, ['MC49'], $years)['status'])
            ->toBe(MallFitmentExtractor::STATUS_NEGATED, '「'.$description.'」は採らない');
    }

    // ★ 「不適合」「非適合」の中の「適合」を見出しにしない。
    //   見出しにしてしまうと、否定の語が範囲の手前に残り、範囲の中を見ても気づけない
    foreach ([
        '不適合：MC49',
        '非適合車種：MC49',
        '未適合車種：MC49',
    ] as $description) {
        expect($extractor->evaluate('シート HB6-1234', $description, null, ['MC49'], $years)['status'])
            ->toBe(MallFitmentExtractor::STATUS_NO_HEADING, '「'.$description.'」は見出しにしない');
    }
});

it('年式が書いてあって、その車種の販売年と重ならないものは採らない', function () {
    $extractor = app(MallFitmentExtractor::class);
    $years = mallFrameYears();

    // 2008〜2012年 は 2017年〜 と重ならない
    expect($extractor->evaluate('シート HB6-1234', '【適合車種】レブル250 MC49 2008年〜2012年', null, ['MC49'], $years)['status'])
        ->toBe(MallFitmentExtractor::STATUS_YEAR_MISMATCH);

    // 重なれば採る
    expect($extractor->evaluate('シート HB6-1234', '【適合車種】レブル250 MC49 2017年07月〜2023年03月', null, ['MC49'], $years)['status'])
        ->toBe(MallFitmentExtractor::STATUS_ADOPTED);

    // 年式が書いていなければ、年式なしとして採る（推測で埋めない）
    $noYear = $extractor->evaluate('シート HB6-1234', '【適合車種】レブル250 MC49', null, ['MC49'], $years);
    expect($noYear['status'])->toBe(MallFitmentExtractor::STATUS_ADOPTED)
        ->and($noYear['year_start'])->toBeNull()
        ->and($noYear['year_end'])->toBeNull();
});

it('メーカー品番が取れないものは採らない（品番ラベルがあれば採る）', function () {
    $extractor = app(MallFitmentExtractor::class);
    $years = mallFrameYears();

    // 商品名にも説明文にも品番が無い
    expect($extractor->evaluate('レブル250 用 カスタムシート', '【適合車種】レブル250 MC49', null, ['MC49'], $years)['status'])
        ->toBe(MallFitmentExtractor::STATUS_NO_PART_NUMBER);

    // 説明文の「品番：」から拾う（キタコの 674-1423000 のような形は商品名からは取れない）
    $labelled = $extractor->evaluate(
        'キタコ エアクリーナー レブル250',
        "【適合車種】レブル250 MC49\n品番：674-1423000",
        null,
        ['MC49'],
        $years,
    );
    expect($labelled['status'])->toBe(MallFitmentExtractor::STATUS_ADOPTED)
        ->and($labelled['part_number'])->toBe('674-1423000')
        ->and($labelled['maker'])->toBe('キタコ');

    // 型式そのものは品番にしない
    expect($extractor->evaluate('シート MC49', '【適合車種】レブル250 MC49', null, ['MC49'], $years)['status'])
        ->toBe(MallFitmentExtractor::STATUS_NO_PART_NUMBER);
});

it('メーカーの適合表を貼っただけの商品は採らない', function () {
    $extractor = app(MallFitmentExtractor::class);
    $years = mallFrameYears();

    $table = '【適合車種】レブル250 MC49／CB250R MC52／PCX JF81／JF84／AA07／AA08／JA44';

    expect($extractor->evaluate('NGK プラグ CR8EH-9', $table, null, ['MC49'], $years)['status'])
        ->toBe(MallFitmentExtractor::STATUS_FITMENT_TABLE);
});

it('ありえない年式は、その適合ごと捨てる', function () {
    $extractor = app(MallFitmentExtractor::class);
    $years = mallFrameYears();

    // 1965年 は MC49（2017年〜）も MC13（1985-2016）も重ならない
    expect($extractor->evaluate('シート HB6-1234', '【適合車種】レブル250 MC49 1965年', null, ['MC49'], $years)['status'])
        ->toBe(MallFitmentExtractor::STATUS_YEAR_MISMATCH);

    // ★ 販売年が分からない型式は、年式が書いてあっても採用しない
    expect($extractor->evaluate('シート HB6-1234', '【適合車種】レブル250 MC49 2019年', null, ['MC49'], [])['status'])
        ->toBe(MallFitmentExtractor::STATUS_YEAR_MISMATCH);

    // 年式が書いていなければ、販売年が分からなくても採る（書いていないことを推測で埋めない）
    expect($extractor->evaluate('シート HB6-1234', '【適合車種】レブル250 MC49', null, ['MC49'], [])['status'])
        ->toBe(MallFitmentExtractor::STATUS_ADOPTED);

    // 年式が重なる型式だけを残す（旧世代の年式なら旧世代の型式として採る）
    $old = $extractor->evaluate('シート HB6-1234', '【適合車種】レブル250 MC49 MC13 1995年', null, ['MC49', 'MC13'], $years);
    expect($old['status'])->toBe(MallFitmentExtractor::STATUS_ADOPTED)
        ->and($old['frame_codes'])->toBe(['MC13']);
});

it('純正品番の形は社外の適合にしない', function () {
    $extractor = app(MallFitmentExtractor::class);
    $years = mallFrameYears();

    // ★ ブランドが社外（キジマ）でも、品番が純正の形なら採らない
    //   （純正部品の品番であって、その社外メーカーの商品の品番ではない）
    //   実データでは説明文の「品番：」から拾われていた形
    foreach ([
        ['キジマ オイルフィルター', '15412-MGS-D21'],   // ホンダ 5桁-3桁-3桁
        ['デイトナ オイルフィルター', '16510-03G00'],    // スズキ 5桁-5桁
        ['NTB ウインカー', '5YR-H5540-00'],              // ヤマハ
    ] as [$name, $partNumber]) {
        $verdict = $extractor->evaluate(
            $name,
            "【適合車種】レブル250 MC49\n品番：".$partNumber,
            null,
            ['MC49'],
            $years,
        );

        expect($verdict['status'])->toBe(MallFitmentExtractor::STATUS_OEM_NUMBER, '「'.$partNumber.'」は純正品番の形')
            ->and($verdict['part_number'])->toBe($partNumber);
    }

    // 商品名に純正品番だけが書かれている商品も採らない（品番として取り出せないため）
    expect($extractor->evaluate('キジマ 15412-MGS-D21 オイルフィルター', '【適合車種】レブル250 MC49', null, ['MC49'], $years)['status'])
        ->toBe(MallFitmentExtractor::STATUS_NO_PART_NUMBER);

    // 社外の品番の形なら採る
    expect($extractor->evaluate('キタコ HB6-1234 オイルフィルター', '【適合車種】レブル250 MC49', null, ['MC49'], $years)['status'])
        ->toBe(MallFitmentExtractor::STATUS_ADOPTED);
});

it('型式ごとの販売年は config の frame_years を正とする', function () {
    $model = mallModel();   // slug rebel-250 / model_code 2BK-MC49
    $frameYears = app(App\Services\Parts\ModelFrameYears::class);

    config(['ebay_model_aliases.rebel-250' => [
        'aliases' => ['Rebel 250', 'MC49'],
        'start_year' => 2017,
        'frame_years' => ['MC49' => [2017, null], 'MC13' => [1985, 2016]],
    ]]);

    expect($frameYears->yearsOf($model))
        ->toMatchArray([
            'MC49' => ['start' => 2017, 'end' => null],
            'MC13' => ['start' => 1985, 'end' => 2016],
        ]);

    // 画面に出すのは、車種の販売年（2017年〜）と重なる型式だけ
    expect($frameYears->displayableCodes($model))->toBe(['MC49']);
});

it('旧世代の型式は保存するが画面には出さない', function () {
    $model = mallModel();

    config(['ebay_model_aliases.rebel-250' => [
        'aliases' => ['Rebel 250', 'MC49'],
        'start_year' => 2017,
        'frame_years' => ['MC49' => [2017, null], 'MC13' => [1985, 2016]],
    ]]);

    foreach ([['MC49', 'HB6-1234'], ['MC13', 'CR6HSA-9']] as [$frameCode, $partNumber]) {
        AftermarketFitment::create([
            'bike_model_id' => $model->id,
            'frame_code' => $frameCode,
            'maker' => 'ハリケーン',
            'part_number' => $partNumber,
            'part_number_normalized' => AftermarketFitment::normalize($partNumber),
            'shop_count_rakuten' => 2,
            'shop_count' => 2,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    // 保存は型式ごとに残る（「CR6HSA-9 は MC13 のもの」は事実）
    expect(AftermarketFitment::count())->toBe(2);

    // 画面に出るのは現行世代（MC49）だけ
    $display = app(AftermarketFitmentService::class)->forModel($model);
    expect($display)->toHaveCount(1)
        ->and($display[0]['part_number'])->toBe('HB6-1234');

    // モールの商品の印も、現行世代の品番にしか付かない
    $service = app(AftermarketFitmentService::class);
    $index = $service->indexForModel($model);
    expect($service->badgeFor($index, 'ハリケーン HB6-1234 ハンドル'))->not->toBeNull()
        ->and($service->badgeFor($index, 'NGK CR6HSA-9 プラグ'))->toBeNull();

    $this->get(route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]))
        ->assertOk()
        ->assertSee('HB6-1234')
        ->assertDontSee('CR6HSA-9')
        ->assertDontSee('MC13');
});

it('品番の後ろにくっついた「JAN」を品番に含めない', function () {
    $extractor = app(MallFitmentExtractor::class);
    $years = mallFrameYears();

    // 実データ（2026-12-07 の本番 dry-run）で見つかった2例
    foreach ([
        ['EGH021JANコード：4547836123456', 'EGH021'],
        ['EHZ2729BKJANコード：4547836123457', 'EHZ2729BK'],
    ] as [$written, $expected]) {
        $verdict = $extractor->evaluate(
            'エフェックス ハンドル レブル250',
            "【適合車種】レブル250 MC49\n品番：".$written,
            null,
            ['MC49'],
            $years,
        );

        expect($verdict['status'])->toBe(MallFitmentExtractor::STATUS_ADOPTED)
            ->and($verdict['part_number'])->toBe($expected);
    }

    // 「JAN」で終わる値しか無いときは落とさない（品番が短くなりすぎる場合）
    expect($extractor->stripTrailingLabel('JAN'))->toBe('JAN');
});

it('メーカー名の表記ゆれをカタカナにまとめる', function () {
    $extractor = app(MallFitmentExtractor::class);

    // ★ Yahoo!は brand.name に英字で返してくる（KITACO）。表を通してカタカナにする
    expect($extractor->maker('ハンドル レブル250', 'KITACO'))->toBe('キタコ')
        ->and($extractor->maker('ハンドル レブル250', 'HURRICANE'))->toBe('ハリケーン')
        ->and($extractor->maker('ハンドル', 'SP武川'))->toBe('スペシャルパーツ武川')
        ->and($extractor->maker('ハンドル', 'EFFEX'))->toBe('エフェックス')
        ->and($extractor->maker('ハンドル', 'KIJIMA'))->toBe('キジマ')
        ->and($extractor->maker('ハンドル', 'POSH'))->toBe('ポッシュ')
        ->and($extractor->maker('ハンドル', 'DAYTONA'))->toBe('デイトナ')
        ->and($extractor->maker('ハンドル', 'YOSHIMURA'))->toBe('ヨシムラ')
        ->and($extractor->maker('ハンドル', 'ENDURANCE'))->toBe('エンデュランス');

    // 商品名から拾うときも同じ表記になる
    expect($extractor->maker('KITACO キタコ ハンドル'))->toBe('キタコ')
        ->and($extractor->maker('スペシャルパーツ武川 ハンドル'))->toBe('スペシャルパーツ武川');

    // 表に無いブランド名は、モールが返した文字列をそのまま使う
    expect($extractor->maker('ハンドル', 'MotoHub特製'))->toBe('MotoHub特製');

    // ★ 英字の表記は語の切れ目を見る（「ENGINE COVER」の中の「OVER」に当てない）
    expect($extractor->maker('HONDA ENGINE COVER レブル250'))->toBeNull()
        ->and($extractor->maker('OVER RACING マフラー'))->toBe('オーヴァーレーシング');
});

it('販売年が重なる型式は、世代が違っても画面に出す', function () {
    // モンキー125：ページの型式は JB05（2022年〜）。JB03（2021/09〜）も 2022年〜 と重なる
    $mfr = Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);

    $model = BikeModel::forceCreate([
        'manufacturer_id' => $mfr->id,
        'name' => 'モンキー125',
        'display_name' => 'モンキー125',
        'slug' => 'monkey-125',
        'displacement' => 124,
        'model_code' => 'ホンダ・8BJ-JB05',
    ]);

    config(['ebay_model_aliases.monkey-125' => [
        'aliases' => ['Monkey 125', 'JB05'],
        'start_year' => 2022,
        'frame_years' => ['JB03' => [2021, null], 'JB02' => [2018, 2021]],
    ]]);

    $codes = app(App\Services\Parts\ModelFrameYears::class)->displayableCodes($model);

    // JB05（ページの型式）と JB03（2021年〜で重なる）は出す。JB02（2018-2021）は出さない
    expect($codes)->toContain('JB05')
        ->toContain('JB03')
        ->not->toContain('JB02');
});

it('メーカー名でも検索する（部品名だけだとプラグにかたよるため）', function () {
    $model = mallModel();

    fakeMalls([
        ['name' => 'キタコ HB6-1234 ハンドル レブル250', 'caption' => '【適合車種】レブル250 MC49', 'shop' => 'ショップA'],
    ]);

    // fakeMalls は部品名を1つに絞るので、メーカー名はここで与える
    $result = app(MallFitmentCollector::class)->collectModel($model, false, 20, ['パーツ'], ['キタコ', 'デイトナ']);

    expect($result['queries'])->toBe([
        'レブル250 パーツ',
        'レブル250 キタコ',
        'レブル250 デイトナ',
    ]);

    // メーカー別の採用件数を出す
    expect($result['by_maker'])->toBe(['キタコ' => 1]);
});

it('メーカー名で引かない指定もできる', function () {
    $model = mallModel();

    fakeMalls([
        ['name' => 'キタコ HB6-1234 ハンドル レブル250', 'caption' => '【適合車種】レブル250 MC49', 'shop' => 'ショップA'],
    ]);

    $result = app(MallFitmentCollector::class)->collectModel($model, false, 20, ['パーツ'], []);

    expect($result['queries'])->toBe(['レブル250 パーツ']);
});

it('回す車種は別名表の中から、長く見ていない順に選ぶ（型式が無い車種は飛ばす）', function () {
    $mfr = Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);

    $make = function (string $slug, ?string $modelCode) use ($mfr) {
        return BikeModel::forceCreate([
            'manufacturer_id' => $mfr->id,
            'name' => strtoupper($slug),
            'display_name' => strtoupper($slug),
            'slug' => $slug,
            'displacement' => 124,
            'model_code' => $modelCode,
        ]);
    };

    $withCode = $make('with-code', 'ホンダ・8BJ-JA59');
    $noCode = $make('no-code', null);
    $seen = $make('seen-already', 'ホンダ・2BK-MC49');
    $make('not-in-aliases', 'ホンダ・8BJ-JB05');   // 別名表に無い車種は回さない

    config(['ebay_model_aliases' => [
        'with-code' => ['With Code', 'JA59'],
        'no-code' => ['No Code'],
        'seen-already' => ['Seen Already', 'MC49'],
    ]]);

    // 見たことがある車種は後ろに回る
    App\Models\MallFitmentState::create([
        'bike_model_id' => $seen->id,
        'last_collected_at' => now()->subDay(),
        'last_found_rows' => 0,
    ]);

    $models = app(MallFitmentCollector::class)->modelsForRun(5);

    expect($models->pluck('slug')->all())->toBe(['with-code', 'seen-already']);

    // 型式が無い車種は「飛ばした車種」として一覧に出る
    expect(app(MallFitmentCollector::class)->modelsWithoutFrameCode()->pluck('slug')->all())
        ->toBe(['no-code']);
});

it('--apply すると、次に回す順番のために最後に見た時刻を記録する', function () {
    $model = mallModel();

    fakeMalls([
        ['name' => 'ハリケーン HB6-1234 ハンドル レブル250', 'caption' => '【適合車種】レブル250 MC49', 'shop' => 'ショップA'],
    ]);

    app(MallFitmentCollector::class)->collectModel($model, true);

    $state = App\Models\MallFitmentState::where('bike_model_id', $model->id)->sole();
    expect($state->last_collected_at)->not->toBeNull()
        ->and($state->last_found_rows)->toBe(1);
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
        ->and($row->mallLabels())->toBe(['楽天'])
        ->and($row->year_start)->toBe(2017)
        ->and($row->year_end)->toBe(2023)
        ->and($row->shop_count)->toBe(1)
        ->and($row->shop_count_rakuten)->toBe(1)
        ->and($row->shop_count_yahoo)->toBe(0)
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

    // ★ 楽天とYahoo!は1行にまとめる（モールごとの数も持つ）
    $row = AftermarketFitment::sole();
    expect($row->shop_count)->toBe(3)
        ->and($row->shop_count_rakuten)->toBe(2)
        ->and($row->shop_count_yahoo)->toBe(1)
        ->and($row->mallLabels())->toBe(['楽天', 'Yahoo!ショッピング'])
        // 「複数ショップ記載」はまとめた後のショップ数で判定する
        ->and($row->isMultiShop())->toBeTrue();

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
        'shop_count_rakuten' => 2,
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
        'shop_count_rakuten' => 2,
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
        'shop_count_rakuten' => 2,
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

it('モールのジャンルを保存し、対応表にあるジャンルは部品の行に出す', function () {
    $model = mallModel();

    fakeMalls(
        [[
            'name' => 'キタコ HB6-1234 ブレーキパッド レブル250',
            'caption' => '【適合車種】レブル250 MC49',
            'shop' => 'ショップA',
            'genre' => '565730',
        ]],
        [[
            'name' => 'キタコ HB6-1234 ブレーキパッド',
            'description' => '【適合車種】レブル250 MC49',
            'shop' => 'ヤフー店',
            'brand' => 'KITACO',
            'genre' => '2502',
            'genre_name' => 'ブレーキパッド',
        ]],
    );

    app(MallFitmentCollector::class)->collectModel($model, true);

    $row = AftermarketFitment::sole();
    expect($row->rakuten_genre_id)->toBe('565730')
        ->and($row->yahoo_category_id)->toBe('2502')
        ->and($row->yahoo_category_name)->toBe('ブレーキパッド');

    // 対応表に無いうちは、部品の行には出ない（まとめ枠に出る）
    $service = app(AftermarketFitmentService::class);
    expect($service->forPartKey($model, 'brake_pad_front'))->toBe([])
        ->and($service->forModel($model))->toHaveCount(1);

    // 対応表に足すと、部品の行に出る
    config(['mall_part_zones' => [
        'rakuten' => ['565730' => ['brake_pad_front', 'brake_pad_rear']],
        'yahoo' => ['2502' => ['brake_pad_front']],
    ]]);

    $inZone = $service->forPartKey($model, 'brake_pad_front');
    expect($inZone)->toHaveCount(1)
        ->and($inZone[0]['part_number'])->toBe('HB6-1234')
        ->and($inZone[0]['maker'])->toBe('キタコ')
        ->and($inZone[0]['shop_count'])->toBe(2)
        ->and($inZone[0]['multi'])->toBeTrue()
        ->and($inZone[0]['search_url'])->toContain('HB6-1234');

    // 対応づけていない部品の行には出ない
    expect($service->forPartKey($model, 'plug'))->toBe([]);
});

it('対応表のジャンルと車種ごとの件数を一覧できる', function () {
    $model = mallModel();

    AftermarketFitment::create([
        'bike_model_id' => $model->id,
        'frame_code' => 'MC49',
        'maker' => 'キタコ',
        'part_number' => 'HB6-1234',
        'part_number_normalized' => 'HB61234',
        'shop_count' => 2,
        'shop_count_rakuten' => 2,
        'rakuten_genre_id' => '565730',
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    config(['mall_part_zones' => ['rakuten' => [], 'yahoo' => []]]);

    $this->artisan('parts:mall-zone-coverage')
        ->expectsOutputToContain('ジャンル別：楽天')
        ->expectsOutputToContain('★ 対応表にないジャンル: 1件')
        ->expectsOutputToContain('車種別')
        ->expectsOutputToContain('/bikes/honda/rebel-250/parts')
        ->assertSuccessful();
});

it('対応表の部品キーは part_zones に実在する（モール側）', function () {
    // ★ 書き間違えると、その適合がどの行にも出ないまま気づけない
    expect(config('mall_part_zones'))->toBeArray();

    $partKeys = [];
    foreach ((array) config('part_zones', []) as $zone) {
        foreach (array_values($zone['items'] ?? []) as $item) {
            $partKeys[] = (string) ($item['key'] ?? '');
        }
    }

    foreach (['rakuten', 'yahoo'] as $mall) {
        foreach ((array) config('mall_part_zones.'.$mall, []) as $genreId => $keys) {
            expect((string) $genreId)->toMatch('/^\d+$/');

            foreach ((array) $keys as $key) {
                expect(in_array($key, $partKeys, true))
                    ->toBeTrue($mall.' のジャンル '.$genreId.' の「'.$key.'」が part_zones に無い');
            }
        }
    }
});
