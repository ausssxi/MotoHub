<?php

declare(strict_types=1);

use App\Services\RentalGarage\Scrapers\SpacePlusBikeScraper;
use App\Support\AddressNormalizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * スペースプラス バイクコンテナ スクレイパーのパース回帰テスト。
 *
 * ★ ネットワークには触れない（Http::fake）。待機も実時間を使わない（Sleep::fake）。
 * ★ 見張りたいのは4点:
 *     1. 辿る範囲 … ハブ → 都道府県ページ → 拠点ページ。市区町村ページと
 *                   トランクルーム側（search_container）は辿らない。
 *     2. 保存する項目 … 拠点名・住所・都道府県・拠点URL だけ。料金・説明・画像・座標は入れない。
 *     3. 座標 … 相手ページの緯度経度は使わない（geocode_status を付けず pending のままにする）。
 *     4. 取得マナー … 1リクエストごとに3秒空ける／UAに連絡先が入っている。
 */

function spHub(): string
{
    // 実ページと同じ形: 都道府県リンク・市区町村リンク・トランクルーム側リンクが混在する
    return <<<'HTML'
    <ul>
      <li><a href="/result/search_bike/">バイクコンテナを探す</a></li>
      <li><a href="/result/search_bike/13/">東京都（2件）</a></li>
      <li><a href="/result/search_bike/13/">東京都（2件・重複リンク）</a></li>
      <li><a href="/result/search_bike/27/">大阪府（1件）</a></li>
      <li><a href="/result/search_bike/13/103/">港区（1）</a></li>
      <li><a href="/result/search_container/13/">東京都のトランクルーム</a></li>
    </ul>
    HTML;
}

function spPrefPage(string $locationsJson): string
{
    return <<<HTML
    <script type="text/javascript">
    function initialize(){
        var locations = {$locationsJson};
        for (i = 0; i < locations.length; i++){ }
    }
    </script>
    <ul class="result_pre"><li><a href="/result/search_bike/13/103/">港区（1）</a></li></ul>
    HTML;
}

function spDetailPage(string $postal, string $address): string
{
    // 実ページと同じ: 説明文 → 〒 → <br> → 住所 → <br><br> → 近辺情報
    return <<<HTML
    <div class="no_wrap"><h2 class="title_main_top">スペースプラスバイクコンテナ堀切</h2>
    <p>24時間利用可能なバイク収納のためのコンテナ型トランクルームです。</p>
    <p>
    〒{$postal}<br>{$address}<br><br>
    ◇近辺現場情報◇<br />・堀切菖蒲園駅前交差点付近<br />
    </p>
    <h3 class="title_sub">設備内容</h3>
    <ul id="icon_list"><li><img src="images/icon_txt_21.jpg" title="24時間利用可能" alt="24時間利用可能"></li></ul>
    </div>
    HTML;
}

/**
 * ページ応答を仕込む。$overrides で特定URLを404（取得失敗）に差し替えられる。
 *
 * @param  array<string, \Illuminate\Http\Client\Response|\Closure>  $overrides
 */
function spFakeHttp(array $overrides = []): void
{
    Sleep::fake();

    Http::preventStrayRequests();
    Http::fake($overrides + [
        'https://www.spaceplus.jp/result/search_bike/' => Http::response(spHub()),
        'https://www.spaceplus.jp/result/search_bike/13/' => Http::response(spPrefPage(
            '[["スペースプラスバイクコンテナ堀切",35.746868760725,139.82503739814999,"2531/"],'
            .'["スペースプラスバイクコンテナ大森西",35.5740606,139.7236024,"2432/"]]'
        )),
        'https://www.spaceplus.jp/result/search_bike/27/' => Http::response(spPrefPage(
            '[["スペースプラスバイクコンテナ大阪港",34.65,135.43,"3001/"]]'
        )),
        'https://www.spaceplus.jp/result/2531/' => Http::response(spDetailPage('124-0006', '東京都葛飾区堀切4-14-9')),
        'https://www.spaceplus.jp/result/2432/' => Http::response(spDetailPage('143-0015', '東京都大田区大森西5-18-10')),
        // 住所が読めない拠点（構造変化・記載漏れ）。黙って落とさず「欠落」として出す。
        'https://www.spaceplus.jp/result/3001/' => Http::response('<div class="no_wrap"><p>住所の記載がないページ</p></div>'),
    ]);
}

/** 実際に取得したURLを順番どおりに返す。 */
function spRequestedUrls(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair): string => (string) $pair[0]->url())
        ->all();
}

it('ハブ→都道府県→拠点の順に辿り、拠点名と住所を取る', function () {
    spFakeHttp();

    $rows = iterator_to_array((new SpacePlusBikeScraper)->fetch(), false);

    expect($rows)->toHaveCount(3);

    expect($rows[0])
        ->toMatchArray([
            'name' => 'スペースプラスバイクコンテナ堀切',
            'operator' => 'スペースプラス',
            'garage_type' => 'container',
            'address' => '東京都葛飾区堀切4-14-9',
            'prefecture' => '東京都',
            'city' => '葛飾区',
            'source_url' => 'https://www.spaceplus.jp/result/2531/',
            'website_url' => 'https://www.spaceplus.jp/result/2531/',
            'is_active' => true,
        ]);

    expect($rows[1]['address'])->toBe('東京都大田区大森西5-18-10')
        ->and($rows[1]['city'])->toBe('大田区');
});

it('市区町村ページとトランクルーム側（search_container）は辿らない', function () {
    spFakeHttp();

    iterator_to_array((new SpacePlusBikeScraper)->fetch(), false);

    expect(spRequestedUrls())->toBe([
        'https://www.spaceplus.jp/result/search_bike/',
        'https://www.spaceplus.jp/result/search_bike/13/',
        'https://www.spaceplus.jp/result/2531/',
        'https://www.spaceplus.jp/result/2432/',
        'https://www.spaceplus.jp/result/search_bike/27/',
        'https://www.spaceplus.jp/result/3001/',
    ]);
});

it('1リクエストごとに3秒空ける（ハブの1回目を除く5回）', function () {
    spFakeHttp();

    iterator_to_array((new SpacePlusBikeScraper)->fetch(), false);

    Sleep::assertSleptTimes(5);
    // totalSeconds は float で返るため、比較前に int へ寄せる
    Sleep::assertSlept(fn (\Carbon\CarbonInterval $duration): bool => (int) $duration->totalSeconds === 3, 5);
});

it('「24時間利用可能」アイコンがあれば is_24h=true、無ければキーを置かない（不明のまま）', function () {
    spFakeHttp();

    $rows = iterator_to_array((new SpacePlusBikeScraper)->fetch(), false);

    // アイコンのある拠点
    expect($rows[0]['is_24h'])->toBeTrue()
        ->and($rows[1]['is_24h'])->toBeTrue();

    // 設備アイコンが無いページ（住所も無い拠点）は false ではなくキーごと置かない。
    // ★ false を入れると「24時間出入りなし」という事実を作ってしまう。
    //   このサイトは「ある設備だけ」アイコンを出すので、無いことの表明ではない。
    expect($rows[2])->not->toHaveKey('is_24h');
});

it('料金・説明文・サイズ・その他の設備・座標は保存しない', function () {
    spFakeHttp();

    $rows = iterator_to_array((new SpacePlusBikeScraper)->fetch(), false);

    foreach ($rows as $row) {
        expect($row)->not->toHaveKeys([
            'monthly_fee_min', 'monthly_fee_max', 'size_text', 'description',
            'has_power', 'has_security', 'has_shutter', 'capacity', 'phone',
            // ★ 相手ページの緯度経度は使わない。geocode_status を付けない＝DB既定 pending のまま
            //   （'source' を付けると rental_garage:geocode の対象外になり、自前で座標を付けられない）
            'latitude', 'longitude', 'geocode_status', 'postal_code',
        ]);
    }
});

it('住所が読めない拠点は、黙って落とさず住所空で出す（dry-runで欠落として見える）', function () {
    spFakeHttp();

    $rows = iterator_to_array((new SpacePlusBikeScraper)->fetch(), false);

    expect($rows[2])->toMatchArray([
        'name' => 'スペースプラスバイクコンテナ大阪港',
        'address' => '',
        'prefecture' => null,
        'city' => null,
        'source_url' => 'https://www.spaceplus.jp/result/3001/',
    ]);
});

it('--limit で途中で止まる（止まったあとは取得しない）', function () {
    spFakeHttp();

    $rows = iterator_to_array((new SpacePlusBikeScraper)->fetch(1), false);

    expect($rows)->toHaveCount(1)
        ->and(spRequestedUrls())->toBe([
            'https://www.spaceplus.jp/result/search_bike/',
            'https://www.spaceplus.jp/result/search_bike/13/',
            'https://www.spaceplus.jp/result/2531/',
        ]);
});

it('ハブが取れなければ1件も出さない', function () {
    spFakeHttp(['https://www.spaceplus.jp/result/search_bike/' => Http::response('', 404)]);

    expect(iterator_to_array((new SpacePlusBikeScraper)->fetch(), false))->toBe([]);
});

it('都道府県ページが取れなくても、他県は続ける', function () {
    // ★ 404 を使う。503 だと基底 get() のリトライ（実時間 5+15+45 秒の sleep）が走り、
    //   テストが1分超になる（基底のリトライ待機は Sleep ファサードではなく素の sleep）。
    spFakeHttp(['https://www.spaceplus.jp/result/search_bike/13/' => Http::response('', 404)]);

    $rows = iterator_to_array((new SpacePlusBikeScraper)->fetch(), false);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['source_url'])->toBe('https://www.spaceplus.jp/result/3001/');
});

it('住所末尾の「隣地」「隣」を落とす（ジオコーディングのため）', function () {
    // ★ 全件ドライラン（99件）の実績に合わせて足した正規化。
    //   隣地1件（群馬県太田市古戸町1187-3隣地）/ 隣1件（愛知県名古屋市南区明治2-26-9隣）。
    //   付けたままだと国土地理院が解決できず、市区町村どまり（approximate）＝地図に出ない。
    expect(AddressNormalizer::normalize('群馬県太田市古戸町1187-3隣地'))->toBe('群馬県太田市古戸町1187-3')
        ->and(AddressNormalizer::normalize('愛知県名古屋市南区明治2-26-9隣'))->toBe('愛知県名古屋市南区明治2-26-9');

    // 末尾限定。住所途中の「隣」を含む地名は壊さない。
    expect(AddressNormalizer::normalize('東京都隣町1-2-3'))->toBe('東京都隣町1-2-3');
});

it('登録とUAの作法', function () {
    // config に1行足すだけで動く登録方式（rental_garage:fetch --operator=spaceplus）
    expect(config('rental_garages.scrapers.spaceplus'))->toBe(SpacePlusBikeScraper::class);

    $scraper = new SpacePlusBikeScraper;
    expect($scraper->key())->toBe('spaceplus')
        ->and($scraper->label())->toBe('スペースプラス');

    // UAは全社共通で連絡先入り（ブラウザ偽装はしない）
    $ua = (new ReflectionClass($scraper))->getConstant('USER_AGENT');
    expect($ua)->toBe('MotoHub/1.0 (+https://motohub.jp; info@motohub.jp)');
});
