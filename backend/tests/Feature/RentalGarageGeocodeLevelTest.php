<?php

declare(strict_types=1);

use App\Console\Commands\GeocodeRentalGarages;
use App\Models\RentalGarage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

/*
 * ジオコーディングの解決レベル（rental_garages.geocode_level）。
 *
 * ★ 国土地理院には触らない（Http::fake で AddressSearch の応答を差し替える）。
 * ★ 見張りたいのは4点:
 *     1. title から street / oaza / city を正しく判定し、根拠（title）も残す
 *     2. 町字どまり（oaza）は status='ok' ＝地図に出る。市区町村どまり（city）は approximate ＝出さない
 *        （以前は町字の座標を捨てて市区町村中心に落としていた）
 *     3. 重複座標の降格は「地図から消す」ではなく「oaza に落とす」
 *     4. --dry-run はDBを1行も書かない
 */

uses(RefreshDatabase::class);

/** GSI AddressSearch の応答を1件作る。 */
function gsiFeature(string $title, float $lat, float $lng): array
{
    return [[
        'geometry' => ['type' => 'Point', 'coordinates' => [$lng, $lat]], // GeoJSON は [経度, 緯度]
        'properties' => ['title' => $title],
    ]];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function makeGeocodeGarage(array $overrides = []): RentalGarage
{
    return RentalGarage::create(array_merge([
        'name' => 'テスト拠点',
        'operator' => 'スペースプラス',
        'garage_type' => 'container',
        'prefecture' => '群馬県',
        'city' => '太田市',
        'address' => '群馬県太田市古戸町1187-3',
        'source' => 'official',
        'source_url' => 'https://example.test/'.bin2hex(random_bytes(4)),
        'geocode_status' => 'pending',
    ], $overrides));
}

it('番地まで解決できたら street（通常のピン）', function () {
    Http::fake(['*' => Http::response(gsiFeature('群馬県太田市古戸町1187-3', 36.29, 139.37))]);
    $garage = makeGeocodeGarage();

    $this->artisan('rental_garage:geocode --sleep=0')->assertSuccessful();

    $garage->refresh();
    expect($garage->geocode_status)->toBe('ok')
        ->and($garage->geocode_level)->toBe(GeocodeRentalGarages::LEVEL_STREET)
        ->and($garage->geocode_title)->toBe('群馬県太田市古戸町1187-3')
        ->and((float) $garage->latitude)->toBe(36.29);
});

it('町字までしか解決できなければ oaza。座標は町字の中心を入れて地図に出す', function () {
    // ★ 以前はこの応答を棄却して「群馬県太田市」の中心へ落としていた（approximate＝地図非表示）。
    //   町字の中心は市区町村の中心よりはるかに近いので、おおよその位置として出す。
    Http::fake(['*' => Http::response(gsiFeature('群馬県太田市古戸町', 36.2812, 139.3701))]);
    $garage = makeGeocodeGarage();

    $this->artisan('rental_garage:geocode --sleep=0')->assertSuccessful();

    $garage->refresh();
    expect($garage->geocode_status)->toBe('ok')   // ＝地図に出る
        ->and($garage->geocode_level)->toBe(GeocodeRentalGarages::LEVEL_OAZA)
        ->and($garage->geocode_title)->toBe('群馬県太田市古戸町')
        ->and((float) $garage->latitude)->toBe(36.2812);
});

it('市区町村どまりは city ＝ approximate（地図に出さない）', function () {
    // フル住所でも市区町村名だけが返る＝番地も町字も解決できていない。
    Http::fake(['*' => Http::response(gsiFeature('群馬県高崎市', 36.32, 139.00))]);
    $garage = makeGeocodeGarage(['city' => '高崎市', 'address' => '群馬県高崎市']);

    $this->artisan('rental_garage:geocode --sleep=0')->assertSuccessful();

    $garage->refresh();
    expect($garage->geocode_status)->toBe('approximate')
        ->and($garage->geocode_level)->toBe(GeocodeRentalGarages::LEVEL_CITY);
});

it('郡つきの市区町村でも町字を見分ける', function () {
    Http::fake(['*' => Http::response(gsiFeature('愛知県丹羽郡扶桑町斉藤', 35.35, 136.90))]);
    $garage = makeGeocodeGarage([
        'prefecture' => '愛知県', 'city' => '丹羽郡扶桑町', 'address' => '愛知県丹羽郡扶桑町斉藤字旭374',
    ]);

    $this->artisan('rental_garage:geocode --sleep=0')->assertSuccessful();

    expect($garage->refresh()->geocode_level)->toBe(GeocodeRentalGarages::LEVEL_OAZA);
});

it('同じ座標を住所違いで共有していたら、消すのではなく oaza に落とす', function () {
    // 2件が同じ座標（＝代表点）。title は番地入りだが、座標は同一。
    Http::fake(['*' => Http::response(gsiFeature('群馬県太田市古戸町1187-3', 36.29, 139.37))]);
    $a = makeGeocodeGarage(['address' => '群馬県太田市古戸町1187-3']);
    $b = makeGeocodeGarage(['address' => '群馬県太田市古戸町9999-9']); // 住所違い

    $this->artisan('rental_garage:geocode --sleep=0')->assertSuccessful();

    // 地図には出したまま（status=ok）、精度だけ落とす
    expect($a->refresh()->geocode_status)->toBe('ok')
        ->and($a->geocode_level)->toBe(GeocodeRentalGarages::LEVEL_OAZA)
        ->and($b->refresh()->geocode_level)->toBe(GeocodeRentalGarages::LEVEL_OAZA);
});

it('同一住所で座標が同じなら同一敷地とみなし、精度は落とさない', function () {
    Http::fake(['*' => Http::response(gsiFeature('千葉県松戸市秋山1-1', 35.76, 139.91))]);
    $a = makeGeocodeGarage(['prefecture' => '千葉県', 'city' => '松戸市', 'address' => '千葉県松戸市秋山1-1']);
    $b = makeGeocodeGarage(['prefecture' => '千葉県', 'city' => '松戸市', 'address' => '千葉県松戸市秋山1-1']);

    $this->artisan('rental_garage:geocode --sleep=0')->assertSuccessful();

    expect($a->refresh()->geocode_level)->toBe(GeocodeRentalGarages::LEVEL_STREET)
        ->and($b->refresh()->geocode_level)->toBe(GeocodeRentalGarages::LEVEL_STREET);
});

it('--dry-run はDBを1行も書かない', function () {
    Http::fake(['*' => Http::response(gsiFeature('群馬県太田市古戸町', 36.2812, 139.3701))]);
    $garage = makeGeocodeGarage();

    $this->artisan('rental_garage:geocode --dry-run --sleep=0')
        ->expectsOutputToContain('dry-run')
        ->assertSuccessful();

    $garage->refresh();
    expect($garage->geocode_status)->toBe('pending')
        ->and($garage->geocode_level)->toBeNull()
        ->and($garage->latitude)->toBeNull();
});

it('地図APIは oaza を返し、city は返さない', function () {
    $visible = makeGeocodeGarage([
        'name' => '町字どまりの拠点', 'latitude' => 36.2812, 'longitude' => 139.3701,
        'geocode_status' => 'ok', 'geocode_level' => GeocodeRentalGarages::LEVEL_OAZA, 'is_active' => true,
    ]);
    makeGeocodeGarage([
        'name' => '市区町村どまりの拠点', 'latitude' => 36.32, 'longitude' => 139.00,
        'geocode_status' => 'approximate', 'geocode_level' => GeocodeRentalGarages::LEVEL_CITY, 'is_active' => true,
    ]);

    $res = $this->getJson('/api/rental-garages?ne_lat=37&ne_lng=140&sw_lat=35&sw_lng=138')->assertOk();

    $res->assertJsonFragment(['name' => '町字どまりの拠点', 'geocode_level' => 'oaza'])
        ->assertJsonMissing(['name' => '市区町村どまりの拠点']);

    // ピンの見た目は geocode_level をJSが見る（public/js/riders/map.js）
    expect($res->json())->toHaveCount(1)
        ->and($visible->refresh()->geocode_level)->toBe('oaza');
});

it('詳細ページの注記は解決レベルで出し分ける', function () {
    $oaza = makeGeocodeGarage([
        'latitude' => 36.2812, 'longitude' => 139.3701,
        'geocode_status' => 'ok', 'geocode_level' => GeocodeRentalGarages::LEVEL_OAZA, 'is_active' => true,
    ]);
    $city = makeGeocodeGarage([
        'latitude' => 36.32, 'longitude' => 139.00,
        'geocode_status' => 'approximate', 'geocode_level' => GeocodeRentalGarages::LEVEL_CITY, 'is_active' => true,
    ]);
    $street = makeGeocodeGarage([
        'latitude' => 36.29, 'longitude' => 139.37,
        'geocode_status' => 'ok', 'geocode_level' => GeocodeRentalGarages::LEVEL_STREET, 'is_active' => true,
    ]);

    expect($this->get(route('rental-garage.show', $oaza->id))->assertOk()->getContent())
        ->toContain('地図の位置はおおよそです。正確な場所は公式サイトでご確認ください。')
        ->not->toContain('市区町村レベルの概算');

    expect($this->get(route('rental-garage.show', $city->id))->assertOk()->getContent())
        ->toContain('市区町村レベルの概算');

    expect($this->get(route('rental-garage.show', $street->id))->assertOk()->getContent())
        ->not->toContain('おおよそ')
        ->not->toContain('市区町村レベルの概算');
});
