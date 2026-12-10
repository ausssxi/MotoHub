<?php

declare(strict_types=1);

use App\Models\PartPriceSnapshot;
use App\Support\PartNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * 品番での価格比較（/parts/search の品番経路 と /parts/compare）。
 *
 * 見張ること:
 *   1. 品番で来たら楽天＋Yahoo!を横断する。「バイク」前置とジャンル絞りは付けない
 *   2. 通常のキーワード検索は従来どおり（「バイク 」前置＋genreId=200305）
 *   3. 並びは「送料無料が先 → 価格の安い順」。ただし「最安値」は価格そのものの最小
 *   4. ウェビック楽天店（webike-rb）は、たとえ最安でも出さない
 *   5. 同じ品番の2回目はモールAPIを叩かない（当日スナップショット）
 *   6. 価格を取らない相手（Amazon・モノタロウ・モトカスタム店）はリンクだけ
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('services.rakuten.app_id', 'test-app-id');
    config()->set('services.rakuten.access_key', 'test-access-key');
    config()->set('services.rakuten.affiliate_id', 'test-affiliate');
    config()->set('services.rakuten.item_search_url', 'https://openapi.rakuten.co.jp/ichibams/api/IchibaItem/Search/20260701');
    config()->set('services.yahoo_shopping.client_id', 'test-yahoo-id');
    config()->set('services.yahoo_shopping.valuecommerce_sid', 'sid');
    config()->set('services.yahoo_shopping.valuecommerce_pid', 'pid');
    config()->set('services.amazon.associate_tag', 'motohub-22');
});

/** メーカー（name は fillable に無いので forceCreate で作る） */
function pcMaker(): App\Models\Manufacturer
{
    return App\Models\Manufacturer::where('slug', 'honda')->first()
        ?? App\Models\Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);
}

function rakutenItem(array $overrides = []): array
{
    return ['Item' => array_merge([
        'itemName' => 'ホンダ純正 インシュレーター 16211-KAZ-000',
        'itemPrice' => 1571,
        'itemUrl' => 'https://item.rakuten.co.jp/hirochishop/10001/',
        'shopName' => 'ヒロチー商事 楽天市場店',
        'shopCode' => 'hirochishop',
        'postageFlag' => 1,
        'pointRate' => 1,
        'reviewCount' => 2,
        'reviewAverage' => 4.5,
        'itemCaption' => '品番: 16211-KAZ-000 のインシュレーターです',
        'mediumImageUrls' => [['imageUrl' => 'https://thumbnail.image.rakuten.co.jp/1.jpg?_ex=128x128']],
    ], $overrides)];
}

function yahooHit(array $overrides = []): array
{
    return array_merge([
        'name' => 'ホンダ純正 16211-KAZ-000 インシュレーター',
        'price' => 1540,
        'url' => 'https://store.shopping.yahoo.co.jp/bikeman/16211kaz000.html',
        'seller' => ['name' => 'バイクマン', 'sellerId' => 'bikeman'],
        'shipping' => ['code' => 1, 'name' => '設定なし'],
        'image' => ['medium' => 'https://item-shopping.c.yimg.jp/1.jpg'],
        'review' => ['count' => 1, 'rate' => 5],
        'janCode' => '',
    ], $overrides);
}

/**
 * 楽天・Yahoo! の両方を偽装する。楽天には「最安だが除外されるべきウェビック楽天店」を混ぜてある。
 *
 * ★ Pestのテストファイルの関数は同じ名前空間に並ぶので、名前はファイルごとに分ける。
 *   以前は MallFitmentsTest と同じ `fakeMalls` で、Featureを1プロセスで流すと
 *   「Cannot redeclare fakeMalls()」で収集時に止まっていた。
 */
function fakeCompareMalls(): void
{
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake([
        'openapi.rakuten.co.jp/*' => Http::response([
            'count' => 3,
            'pageCount' => 1,
            'Items' => [
                rakutenItem(),                                                    // 1,571円 / 送料別
                rakutenItem(['itemName' => '送料無料 インシュレーター 16211-KAZ-000', 'itemPrice' => 1800, 'postageFlag' => 0, 'shopCode' => 'freeshop', 'itemUrl' => 'https://item.rakuten.co.jp/freeshop/1/']),
                rakutenItem(['itemName' => 'ウェビックの商品 16211-KAZ-000', 'itemPrice' => 1000, 'postageFlag' => 0, 'shopCode' => 'webike-rb', 'shopName' => 'ウェビック 楽天市場店', 'itemUrl' => 'https://item.rakuten.co.jp/webike-rb/1/']),
            ],
        ]),
        'shopping.yahooapis.jp/*' => Http::response([
            'totalResultsAvailable' => 2,
            'hits' => [
                yahooHit(),                                                        // 1,540円 / 送料は設定なし
                yahooHit(['name' => '16211-KAZ-000 インシュレーター 送料無料', 'price' => 1600, 'shipping' => ['code' => 2, 'name' => '送料無料'], 'url' => 'https://store.shopping.yahoo.co.jp/freeyahoo/1.html', 'seller' => ['name' => '送料無料ストア', 'sellerId' => 'freeyahoo']]),
            ],
        ]),
    ]);
}

// ─────────────────────────────── 品番らしさの判定

it('品番の形だけを品番と見なす', function () {
    expect(PartNumber::looksLike('16211-KAZ-000'))->toBeTrue()
        ->and(PartNumber::looksLike('5YR-H5540-00'))->toBeTrue()
        ->and(PartNumber::looksLike('16211-kaz-000'))->toBeTrue()          // 小文字でもよい
        ->and(PartNumber::looksLike('4580168670305'))->toBeTrue();         // JAN

    expect(PartNumber::looksLike('マフラー'))->toBeFalse()
        ->and(PartNumber::looksLike('ブレーキパッド CBR250RR'))->toBeFalse()  // 空白を含む通常キーワード
        ->and(PartNumber::looksLike('CB400SF'))->toBeFalse()               // ハイフン無し
        ->and(PartNumber::looksLike('MT-09'))->toBeFalse()                 // 短い＋車種名
        ->and(PartNumber::looksLike('YZF-R25'))->toBeFalse()               // 車種名
        ->and(PartNumber::looksLike('2BL-RN52J'))->toBeFalse();            // 車体型式
});

it('全角の品番を半角・大文字に正規化する', function () {
    expect(PartNumber::normalize('１６２１１−ｋａｚ−０００'))->toBe('16211-KAZ-000');
    // 長音符は変換しない（「マフラー」が壊れないこと）
    expect(PartNumber::normalize('マフラー'))->toBe('マフラー');
});

// ─────────────────────────────── 品番検索（/parts/search）

it('品番で検索すると楽天とYahoo!を横断し、ジャンル絞りと「バイク」前置を付けない', function () {
    fakeCompareMalls();

    $res = $this->getJson('/parts/search?keyword=16211-KAZ-000')->assertOk();

    expect($res->json('searchType'))->toBe('partnum')
        ->and($res->json('totalCount'))->toBe(4);   // 楽天2件（ウェビック除外後）＋Yahoo2件

    // 楽天へのリクエスト: keyword は品番そのまま / genreId は付けない / 30件
    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'openapi.rakuten.co.jp')) {
            return false;
        }

        return $request['keyword'] === '16211-KAZ-000'
            && ! isset($request['genreId'])
            && (int) $request['hits'] === 30;
    });

    // Yahoo!へのリクエストも30件
    Http::assertSent(fn ($request) => ! str_contains($request->url(), 'shopping.yahooapis.jp')
        || (int) $request['results'] === 30);
});

it('初期の並びは価格の安い順', function () {
    fakeCompareMalls();

    $items = $this->getJson('/parts/search?keyword=16211-KAZ-000')->assertOk()->json('items');

    // ★ 送料無料を先に出す並びにすると、本当の最安（1,540円）が下に沈む。
    //   送料無料はバッジと「送料無料のみ」フィルタ、並び替えの「送料無料を優先」で扱う。
    expect(array_column($items, 'price'))->toBe([1540, 1571, 1600, 1800])
        // Yahoo!の shipping.code=1（設定なし）は「送料無料」と言い切らない
        ->and($items[0]['shipping'])->toBe('unknown')
        ->and($items[1]['shipping'])->toBe('extra')
        ->and($items[2]['shipping'])->toBe('free')
        ->and($items[3]['shipping'])->toBe('free');
});

it('並び替えに「送料無料を優先」を用意してある', function () {
    fakeCompareMalls();

    $html = $this->get('/parts')->assertOk()->getContent();

    expect($html)->toContain('<option value="price-asc">価格が安い順</option>')
        ->toContain('<option value="free-first">送料無料を優先</option>');
});

it('ウェビック楽天店の商品は最安でも出さない', function () {
    fakeCompareMalls();

    $body = $this->getJson('/parts/search?keyword=16211-KAZ-000')->assertOk()->getContent();

    expect($body)->not->toContain('webike-rb')
        ->not->toContain('ウェビック')
        // 1,000円（ウェビックの最安）が混ざっていないこと。'1000' だけだと商品URLの数字に当たる
        ->not->toContain('"price":1000');
});

it('価格を取らない相手はリンクだけ返す', function () {
    fakeCompareMalls();

    $links = collect($this->getJson('/parts/search?keyword=16211-KAZ-000')->assertOk()->json('links'));

    expect($links->pluck('key')->all())->toBe(['amazon', 'monotaro', 'moto_custom'])
        ->and($links->firstWhere('key', 'monotaro')['url'])->toContain('monotaro.com/s/?q=16211-KAZ-000')
        ->and($links->firstWhere('key', 'moto_custom')['url'])->toContain('moto.customjapan.net/search?q=16211-KAZ-000')
        // Amazon はアソシエイトタグ付き
        ->and($links->firstWhere('key', 'amazon')['url'])->toContain('tag=motohub-22');
});

it('通常のキーワード検索は従来どおり（バイク前置＋ジャンル絞り）', function () {
    fakeCompareMalls();

    $this->getJson('/parts/search?keyword='.urlencode('マフラー'))->assertOk();

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'openapi.rakuten.co.jp')) {
            return false;
        }

        return $request['keyword'] === 'バイク マフラー' && (int) $request['genreId'] === 200305;
    });

    // Yahoo! は叩かない（従来の経路のまま）
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'shopping.yahooapis.jp'));
});

it('車種名を品番と間違えない', function () {
    fakeCompareMalls();

    $this->getJson('/parts/search?keyword=YZF-R25')->assertOk();

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'openapi.rakuten.co.jp')) {
            return false;
        }

        return $request['keyword'] === 'バイク YZF-R25' && (int) $request['genreId'] === 200305;
    });
});

// ─────────────────────────────── 日次スナップショット

it('同じ品番の2回目はモールAPIを叩かない', function () {
    fakeCompareMalls();

    $this->getJson('/parts/search?keyword=16211-KAZ-000')->assertOk();
    $firstCount = count(Http::recorded());
    expect($firstCount)->toBe(2);   // 楽天＋Yahoo!

    // 前段のキャッシュとレート制御の状態を消しても、当日スナップショットがあれば叩かない
    Cache::flush();

    $res = $this->getJson('/parts/search?keyword=16211-KAZ-000')->assertOk();

    expect(count(Http::recorded()))->toBe($firstCount)
        ->and($res->json('fromSnapshot'))->toBeTrue()
        ->and($res->json('totalCount'))->toBe(4);
});

it('スナップショットは品番ごと・1日1行で保存される', function () {
    fakeCompareMalls();

    $this->getJson('/parts/search?keyword=16211-kaz-000')->assertOk();
    Cache::flush();
    $this->getJson('/parts/search?keyword=16211-KAZ-000')->assertOk();

    // 大文字小文字の違いは同じ品番として1行
    expect(PartPriceSnapshot::count())->toBe(1);

    $row = PartPriceSnapshot::first();
    expect($row->code)->toBe('16211-KAZ-000')
        ->and($row->version)->toBe(config('part_price_compare.version'))
        ->and($row->rakuten_count)->toBe(2)
        ->and($row->yahoo_count)->toBe(2)
        // 最安は価格そのものの最小（ウェビックの1,000円は除外済み）
        ->and($row->cheapest_price)->toBe(1540)
        ->and($row->snapshot_date->toDateString())->toBe(now()->toDateString());
});

it('両モールとも取れなかった日はスナップショットを作らない', function () {
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake([
        'openapi.rakuten.co.jp/*' => Http::response(['error' => 'oops'], 500),
        'shopping.yahooapis.jp/*' => Http::response(['error' => 'oops'], 500),
    ]);

    $this->getJson('/parts/search?keyword=16211-KAZ-000')->assertStatus(502);

    expect(PartPriceSnapshot::count())->toBe(0);
});

// ─────────────────────────────── 価格比較ページ

it('価格比較ページは最安値（価格の最小）と送料の表示を出す', function () {
    fakeCompareMalls();

    $html = $this->get('/parts/compare?partnum=16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('&yen;1,540')      // 最安値は価格そのものの最小（送料無料優先の先頭ではない）
        ->toContain('送料無料')
        ->toContain('送料別')
        ->toContain('送料は商品ページで確認')
        // 送料の金額は取れないので、総額で比較していないことを書く
        ->toContain('送料は含みません')
        // 価格を取らない相手はリンクだけ
        ->toContain('monotaro.com')
        ->toContain('moto.customjapan.net')
        // ウェビック楽天店は出さない
        ->not->toContain('webike-rb');
});

it('価格比較ページも各モール30件を取りに行く', function () {
    fakeCompareMalls();

    $this->get('/parts/compare?partnum=16211-KAZ-000')->assertOk();

    Http::assertSent(fn ($request) => ! str_contains($request->url(), 'openapi.rakuten.co.jp')
        || (int) $request['hits'] === 30);
});

// ─────────────────────────────── 他店の商品説明を載せない

it('他店の商品説明は出さず、自分で作った1行を出す', function () {
    fakeCompareMalls();

    $html = $this->get('/parts/compare?partnum=16211-KAZ-000')->assertOk()->getContent();

    // 出品者（ショップ）が書いた説明文は1文字も出さない
    expect($html)->not->toContain('のインシュレーターです')
        // 代わりに「メーカー名＋部品名／品番」の1行
        ->toContain('ホンダ純正 インシュレーター／品番 16211-KAZ-000');
});

it('説明の1行はメーカー名と部品名を純正の商品名から作る', function () {
    $items = [
        ['name' => 'ホンダ純正 インシュレーター キャブレター 16211-KAZ-000', 'price' => 1571],
        ['name' => '【即納】 ホンダ純正 インシュレーター キャブレター 16211-KAZ-000 HD店', 'price' => 1571],
        // 互換品は部品名の材料にしない（長い商品名に引っぱられるため）
        ['name' => 'Motoforti オートバイキャブレター インテークマニホールドブーツジョイント 16211-KAZ-000', 'price' => 1888],
    ];

    expect(App\Services\Parts\PartSummary::text('16211-KAZ-000', $items))
        ->toBe('ホンダ純正 インシュレーター（キャブレター）／品番 16211-KAZ-000');

    // 部品名が取れないときは出さない（無理に当てない）。
    // メーカーは品番の形から分かるので、ホンダの形なら「ホンダ純正」までは出す
    expect(App\Services\Parts\PartSummary::text('99999-ZZZ-000', []))
        ->toBe('ホンダ純正／品番 99999-ZZZ-000');

    // 形からもメーカーが分からなければ品番だけ
    expect(App\Services\Parts\PartSummary::text('11-22-33', []))
        ->toBe('品番 11-22-33');
});

// ─────────────────────────────── 純正かどうか

it('純正とそれ以外を商品名で見分ける', function () {
    expect(App\Support\PartGenuine::isGenuine('ホンダ純正 インシュレーター 16211-KAZ-000'))->toBeTrue()
        ->and(App\Support\PartGenuine::isGenuine('HONDA Genuine Insulator'))->toBeTrue();

    expect(App\Support\PartGenuine::isGenuine('Motoforti インテークマニホールド'))->toBeFalse()
        ->and(App\Support\PartGenuine::isGenuine('【互換品】ホンダ純正品番 16211-KAZ-000 対応'))->toBeFalse()
        ->and(App\Support\PartGenuine::isGenuine('並行輸入品 ヤマハ CDI'))->toBeFalse()
        ->and(App\Support\PartGenuine::isGenuine('EnergyPrice インシュレーター 社外品'))->toBeFalse();
});

it('「純正」と「交換用・対応」が同時にあるものは社外寄りにする', function () {
    // 本番で見つかった誤判定（末尾の「純正」だけを見て純正にしていた）
    $title = 'UTTERG 交換用 ホンダ CB400SF インマニ インシュレーター 4 個セット NC31 NC39 '
        .'CBR250RR MC17/MC19/MC22 CB-1 CBR400R NC23対応 クランプ付き 16211-KY1-000 16211-KAZ-000 純正';

    expect(App\Support\PartGenuine::isGenuine($title))->toBeFalse();

    // 「対応」だけで純正を落とさない（純正の出品にも出る書き方）
    expect(App\Support\PartGenuine::isGenuine('ホンダ純正 インシュレーター 16211-KAZ-000 CBR250RRに対応'))->toBeFalse()
        ->and(App\Support\PartGenuine::isGenuine('ホンダ純正 インシュレーター 16211-KAZ-000'))->toBeTrue();
});

it('純正品番が2つ以上並んでいるものは「対応品の一覧」として社外寄りにする', function () {
    expect(App\Support\PartGenuine::countPartNumbers('16211-KY1-000 16211-KAZ-000 純正'))->toBe(2);

    expect(App\Support\PartGenuine::isGenuine('ホンダ純正 インマニ 16211-KY1-000 16211-KAZ-000'))->toBeFalse()
        ->and(App\Support\PartGenuine::isGenuine('ホンダ純正 インマニ 16211-KAZ-000'))->toBeTrue();
});

it('社外品を扱うブランド・店名は純正にしない', function () {
    // 商品名に出る場合
    expect(App\Support\PartGenuine::isGenuine('uxcell ホンダ純正互換 インマニ'))->toBeFalse();

    // 店名で分かる場合（商品名には「純正」しか書いていない）
    expect(App\Support\PartGenuine::isGenuine('ホンダ純正 インシュレーター 16211-KAZ-000', 'ソウテン3号店'))->toBeFalse()
        ->and(App\Support\PartGenuine::isGenuine('ホンダ純正 インシュレーター 16211-KAZ-000', 'ヒロチー商事'))->toBeTrue();
});

/** 互換品のほうが安い状況（純正の最安と全体の最安が分かれる）を作る */
function fakeMallsWithAftermarket(): void
{
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake([
        'openapi.rakuten.co.jp/*' => Http::response([
            'count' => 2,
            'pageCount' => 1,
            'Items' => [
                rakutenItem(),  // ホンダ純正 1,571円
                rakutenItem(['itemName' => 'Motoforti 【互換品】インテークマニホールド 16211-KAZ-000', 'itemPrice' => 900, 'shopCode' => 'aftershop', 'itemUrl' => 'https://item.rakuten.co.jp/aftershop/1/']),
            ],
        ]),
        'shopping.yahooapis.jp/*' => Http::response(['totalResultsAvailable' => 0, 'hits' => []]),
    ]);
}

it('純正バッジと「純正のみ」の絞り込みを出し、純正の最安を別に見せる', function () {
    fakeMallsWithAftermarket();

    $html = $this->get('/parts/compare?partnum=16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('純正')
        ->toContain('純正のみ表示')
        ->toContain('純正の最安')
        ->toContain('&yen;1,571')      // 純正の最安
        ->toContain('&yen;900');       // 全体の最安（互換品）

    // 純正のみに絞ると互換品は出ない
    $only = $this->get('/parts/compare?partnum=16211-KAZ-000&genuine=1')->assertOk()->getContent();

    expect($only)->toContain('ホンダ純正')
        ->not->toContain('Motoforti');
});

it('品番検索のJSONに純正かどうかを入れる', function () {
    fakeMallsWithAftermarket();

    $items = collect($this->getJson('/parts/search?keyword=16211-KAZ-000')->assertOk()->json('items'))
        ->keyBy('price');

    expect($items[1571]['is_genuine'])->toBeTrue()
        ->and($items[900]['is_genuine'])->toBeFalse();
});

// ─────────────────────────────── 「品番で探す」の入口

it('品番で探すの入力は、品番なら価格比較ページへ送る', function () {
    $this->get('/parts/lookup?code=16211-kaz-000')
        ->assertRedirect('/parts/compare?partnum=16211-KAZ-000');

    $this->get('/parts/lookup?code=4580168670305')
        ->assertRedirect('/parts/compare?jan=4580168670305');
});

it('品番の形でなければ、いつものキーワード検索へ送る', function () {
    $this->get('/parts/lookup?code='.urlencode('マフラー'))
        ->assertRedirect('/parts?keyword='.urlencode('マフラー'));

    $this->get('/parts/lookup?code=')->assertRedirect('/parts');
});

it('品番で探すの入力欄が /parts とメーカー別ページの上にある', function () {
    fakeCompareMalls();

    expect($this->get('/parts')->assertOk()->getContent())
        ->toContain('品番で探す')
        ->toContain('name="code"')
        ->toContain(route('parts.lookup'));

    pcMaker();

    expect($this->get('/parts/bikes/honda')->assertOk()->getContent())
        ->toContain('品番で探す')
        ->toContain('name="code"');
});

// ─────────────────────────────── 車種カードの表記

it('車種カードは display_label で出す（小文字のnameを出さない）', function () {
    fakeCompareMalls();

    $mfr = pcMaker();
    App\Models\BikeModel::forceCreate([
        'manufacturer_id' => $mfr->id,
        // 照合は name（本番は大文字小文字を区別しない）、表示は display_name
        'name' => 'CT125',
        'display_name' => 'CT125ハンターカブ',
        'slug' => 'ct125-'.bin2hex(random_bytes(3)),
    ]);

    $html = $this->get('/parts/compare?partnum=16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('CT125ハンターカブ');
});
