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

/** 楽天・Yahoo! の両方を偽装する。楽天には「最安だが除外されるべきウェビック楽天店」を混ぜてある。 */
function fakeMalls(): void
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
    fakeMalls();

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
    fakeMalls();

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
    fakeMalls();

    $html = $this->get('/parts')->assertOk()->getContent();

    expect($html)->toContain('<option value="price-asc">価格が安い順</option>')
        ->toContain('<option value="free-first">送料無料を優先</option>');
});

it('ウェビック楽天店の商品は最安でも出さない', function () {
    fakeMalls();

    $body = $this->getJson('/parts/search?keyword=16211-KAZ-000')->assertOk()->getContent();

    expect($body)->not->toContain('webike-rb')
        ->not->toContain('ウェビック')
        // 1,000円（ウェビックの最安）が混ざっていないこと。'1000' だけだと商品URLの数字に当たる
        ->not->toContain('"price":1000');
});

it('価格を取らない相手はリンクだけ返す', function () {
    fakeMalls();

    $links = collect($this->getJson('/parts/search?keyword=16211-KAZ-000')->assertOk()->json('links'));

    expect($links->pluck('key')->all())->toBe(['amazon', 'monotaro', 'moto_custom'])
        ->and($links->firstWhere('key', 'monotaro')['url'])->toContain('monotaro.com/s/?q=16211-KAZ-000')
        ->and($links->firstWhere('key', 'moto_custom')['url'])->toContain('moto.customjapan.net/search?q=16211-KAZ-000')
        // Amazon はアソシエイトタグ付き
        ->and($links->firstWhere('key', 'amazon')['url'])->toContain('tag=motohub-22');
});

it('通常のキーワード検索は従来どおり（バイク前置＋ジャンル絞り）', function () {
    fakeMalls();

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
    fakeMalls();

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
    fakeMalls();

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
    fakeMalls();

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
    fakeMalls();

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
    fakeMalls();

    $this->get('/parts/compare?partnum=16211-KAZ-000')->assertOk();

    Http::assertSent(fn ($request) => ! str_contains($request->url(), 'openapi.rakuten.co.jp')
        || (int) $request['hits'] === 30);
});
