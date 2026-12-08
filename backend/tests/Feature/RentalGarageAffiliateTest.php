<?php

declare(strict_types=1);

use App\Models\RentalGarage;
use App\Models\RentalGarageClick;
use App\Support\RentalGarageAffiliate;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * レンタルガレージの送客先の差し替え（config/rental_garage_affiliate.php）。
 *
 * ★ DBの website_url は素の拠点URLのまま。差し替えるのは /go/rental-garage/{id} の302先だけ。
 * ★ bot には差し替えを適用しない（成果にならないクリックをASPへ送らない）。
 * ★ PR表記・nofollow sponsored は、差し替えが効く事業者のページだけに出す。
 * ★ 計測の1×1画像は詳細ページだけ（地図のポップアップには出さない）。
 */

uses(RefreshDatabase::class);

const HUMAN_UA = 'Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/120 Safari/537.36';

/**
 * @param  array<string, mixed>  $overrides
 */
function makeAffiliateGarage(array $overrides = []): RentalGarage
{
    return RentalGarage::create(array_merge([
        'name' => 'スペースプラスバイクコンテナ堀切',
        'operator' => 'スペースプラス',
        'garage_type' => 'container',
        'prefecture' => '東京都',
        'city' => '葛飾区',
        'address' => '東京都葛飾区堀切4-14-9',
        'latitude' => 35.7468,
        'longitude' => 139.8250,
        'geocode_status' => 'ok',
        'source' => 'official',
        'source_url' => 'https://www.spaceplus.jp/result/'.random_int(1000, 9999).'/',
        'website_url' => 'https://www.spaceplus.jp/result/2531/',
        'is_active' => true,
    ], $overrides));
}

function setAffiliateConfig(array $config): void
{
    config(['rental_garage_affiliate.operators' => ['スペースプラス' => $config]]);
}

// ---------------------------------------------------------------- 送客先の解決

it('設定が無い事業者は、素の website_url に飛ばす', function () {
    config(['rental_garage_affiliate.operators' => []]);
    $garage = makeAffiliateGarage(['operator' => '加瀬倉庫']);

    expect(RentalGarageAffiliate::isAffiliate($garage))->toBeFalse()
        ->and(RentalGarageAffiliate::redirectUrl($garage))->toBe('https://www.spaceplus.jp/result/2531/');

    $this->withHeaders(['User-Agent' => HUMAN_UA])
        ->get('/go/rental-garage/'.$garage->id)
        ->assertRedirect('https://www.spaceplus.jp/result/2531/');
});

it('ディープリンクがあれば {url} に拠点URLを入れて飛ばす', function () {
    setAffiliateConfig(['deep_link' => 'https://asp.example/click?id=9&url={url}', 'url' => 'https://asp.example/lp']);
    $garage = makeAffiliateGarage();

    $expected = 'https://asp.example/click?id=9&url='.rawurlencode('https://www.spaceplus.jp/result/2531/');

    expect(RentalGarageAffiliate::isAffiliate($garage))->toBeTrue()
        ->and(RentalGarageAffiliate::redirectUrl($garage))->toBe($expected);

    $this->withHeaders(['User-Agent' => HUMAN_UA])
        ->get('/go/rental-garage/'.$garage->id)
        ->assertRedirect($expected);
});

it('ディープリンクに {url} が無ければ、そのURLをそのまま使う', function () {
    setAffiliateConfig(['deep_link' => 'https://asp.example/fixed-entry']);

    expect(RentalGarageAffiliate::redirectUrl(makeAffiliateGarage()))->toBe('https://asp.example/fixed-entry');
});

it('ディープリンクが無ければ一般LPへ飛ばす', function () {
    setAffiliateConfig(['deep_link' => null, 'url' => 'https://asp.example/lp']);

    expect(RentalGarageAffiliate::redirectUrl(makeAffiliateGarage()))->toBe('https://asp.example/lp');
});

it('URLが両方未設定なら差し替えない（空のリンクを作らない）', function () {
    setAffiliateConfig(['deep_link' => '', 'url' => '', 'imp_url' => 'https://asp.example/imp.gif']);
    $garage = makeAffiliateGarage();

    expect(RentalGarageAffiliate::isAffiliate($garage))->toBeFalse()
        ->and(RentalGarageAffiliate::redirectUrl($garage))->toBe('https://www.spaceplus.jp/result/2531/')
        // URLが無いのに計測画像だけ出すことはしない
        ->and(RentalGarageAffiliate::impUrl($garage))->toBeNull();
});

it('bot には差し替えを適用せず、記録だけ残す', function () {
    setAffiliateConfig(['deep_link' => 'https://asp.example/click?url={url}']);
    $garage = makeAffiliateGarage();

    $res = $this->withHeaders(['User-Agent' => 'Googlebot/2.1 (+http://www.google.com/bot.html)'])
        ->get('/go/rental-garage/'.$garage->id);

    // 素のURLへ（ASPへは送らない）
    $res->assertRedirect('https://www.spaceplus.jp/result/2531/');

    // 記録は従来どおり1件（is_bot=true）。計測の連続性を切らない。
    $clicks = RentalGarageClick::where('rental_garage_id', $garage->id)->get();
    expect($clicks)->toHaveCount(1)
        ->and((bool) $clicks->first()->is_bot)->toBeTrue();
});

// ---------------------------------------------------------------- 画面の作法

it('差し替えが効く事業者の詳細ページには、PR表記と nofollow sponsored と1×1画像を出す', function () {
    setAffiliateConfig([
        'deep_link' => 'https://asp.example/click?url={url}',
        'imp_url' => 'https://asp.example/imp.gif',
    ]);
    $garage = makeAffiliateGarage();

    $html = $this->get(route('rental-garage.show', $garage->id))->assertOk()->getContent();

    expect($html)->toContain('>PR<')
        ->toContain('上のリンクは広告です')
        ->toContain('rel="nofollow sponsored noopener"')
        ->toContain('<img src="https://asp.example/imp.gif" width="1" height="1" alt="" style="border:0">');
});

it('差し替えが無い事業者の詳細ページには、PR表記も計測画像も出さない', function () {
    config(['rental_garage_affiliate.operators' => []]);
    $garage = makeAffiliateGarage(['operator' => '加瀬倉庫']);

    $html = $this->get(route('rental-garage.show', $garage->id))->assertOk()->getContent();

    expect($html)->not->toContain('>PR<')
        ->not->toContain('上のリンクは広告です')
        ->not->toContain('rel="nofollow sponsored noopener"')
        ->not->toContain('width="1" height="1"')
        // 送客リンク自体は従来どおり出る
        ->toContain('rel="noopener"');
});

it('差し替えが効く事業者のボタン文言は「空き状況・料金を見る」', function () {
    setAffiliateConfig(['deep_link' => 'https://asp.example/click?url={url}']);
    $garage = makeAffiliateGarage();

    $html = $this->get(route('rental-garage.show', $garage->id))->assertOk()->getContent();

    expect($html)->toContain('空き状況・料金を見る')
        ->not->toContain('公式サイトで見る');
});

it('差し替えが無い事業者のボタン文言は「公式サイトで見る」のまま', function () {
    config(['rental_garage_affiliate.operators' => []]);
    $garage = makeAffiliateGarage(['operator' => '加瀬倉庫']);

    $html = $this->get(route('rental-garage.show', $garage->id))->assertOk()->getContent();

    expect($html)->toContain('公式サイトで見る')
        ->not->toContain('空き状況・料金を見る');
});

// ---------------------------------------------------------------- 値が無い項目は出さない

it('月額・区画サイズ・設備が無い施設では、行ごと出さず「情報なし」とも書かない', function () {
    config(['rental_garage_affiliate.operators' => []]);
    // スペースプラスの取り込みと同じ状態（料金・サイズ・設備は持たない。is_24h だけ true）
    $garage = makeAffiliateGarage([
        'monthly_fee_min' => null,
        'monthly_fee_max' => null,
        'size_text' => null,
        'capacity' => null,
        'is_24h' => true,
        'has_power' => null,
        'has_security' => null,
        'has_shutter' => null,
    ]);

    $html = $this->get(route('rental-garage.show', $garage->id))->assertOk()->getContent();

    expect($html)->not->toContain('情報なし')
        // 無い項目の見出しごと出さない
        ->not->toContain('区画サイズ')
        ->not->toContain('>電源<')
        ->not->toContain('防犯設備')
        ->not->toContain('シャッター')
        // 持っている事実（24時間出入り）は出す
        ->toContain('24時間出入り')
        ->toContain('あり');
});

it('false（なし）は事実なので出す（null と区別する）', function () {
    config(['rental_garage_affiliate.operators' => []]);
    $garage = makeAffiliateGarage(['has_power' => false, 'is_24h' => null, 'has_security' => null, 'has_shutter' => null]);

    $html = $this->get(route('rental-garage.show', $garage->id))->assertOk()->getContent();

    expect($html)->toContain('>電源<')
        ->toContain('なし')
        ->not->toContain('情報なし')
        // null の項目は出さない
        ->not->toContain('24時間出入り');
});

it('計測用の1×1画像は詳細ページだけ（地図APIの応答には出さない）', function () {
    setAffiliateConfig([
        'deep_link' => 'https://asp.example/click?url={url}',
        'imp_url' => 'https://asp.example/imp.gif',
    ]);
    $garage = makeAffiliateGarage();

    $res = $this->getJson('/api/rental-garages?ne_lat=36&ne_lng=140.5&sw_lat=35&sw_lng=139')->assertOk();

    $res->assertJsonFragment([
        'name' => 'スペースプラスバイクコンテナ堀切',
        // 地図には素の website_url のまま返す（差し替えは /go/ 側で行う）
        'website_url' => 'https://www.spaceplus.jp/result/2531/',
    ]);

    // 計測画像は地図の応答に混ぜない
    expect($res->getContent())->not->toContain('imp.gif');
});
