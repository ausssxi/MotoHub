<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\Manufacturer;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * parts:ebay-framecode-diff（読むだけ）
 *
 * 見張ること:
 *   1. デプロイ前後で「型式が分かった品番」が減った品番を、原因つきで出せる
 *   2. 変わっていない品番は出さない（差分だけを見る道具なので）
 *   3. DBを一切書き換えない
 */

uses(RefreshDatabase::class);

function fcdMaker(string $name = 'ヤマハ', string $slug = 'yamaha'): Manufacturer
{
    return Manufacturer::where('slug', $slug)->first()
        ?? Manufacturer::forceCreate(['name' => $name, 'slug' => $slug]);
}

function fcdModel(array $attributes): BikeModel
{
    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => fcdMaker()->id,
        'name' => 'NMAX',
        'display_name' => 'NMAX',
        'slug' => 'fcd-nmax',
        'displacement' => 155,
    ], $attributes));
}

function fcdPart(BikeModel $model, string $raw, string $title): EbayPart
{
    $part = EbayPart::create([
        'bike_model_id' => $model->id,
        'mpn' => EbayPart::normalize($raw),
        'mpn_raw' => $raw,
        'brand' => 'Yamaha',
        'category' => 'genuine',
        'source' => 'title',
        'live_count' => 1,
        'is_hidden' => false,
        'frame_codes' => null,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    $part->sources()->create([
        'item_id' => 'v1|'.bin2hex(random_bytes(4)).'|0',
        'title' => $title,
        'item_web_url' => 'https://www.ebay.com/itm/123456789',
        'price_value' => 30.00,
        'price_currency' => 'USD',
        'is_live' => true,
        'checked_at' => now(),
    ]);

    return $part;
}

it('車種の型式が読めるようになったせいで型式を失った品番を、原因つきで出す', function () {
    // ★ 8BJ-SEL1J は、デプロイ前は型式として読めなかった（英字＋数字2〜3 の形しか見ていなかった）。
    //   読めるようになった結果、frameCodesInTitle の「同じ形だけ残す」絞り込みが効き始め、
    //   形の違う SG52J（2-2-1 ≠ 3-1-1）がタイトルから拾われなくなる。
    $model = fcdModel(['model_code' => 'ヤマハ・8BJ-SEL1J']);
    config(['ebay_model_aliases' => ['fcd-nmax' => ['NMAX', 'SEL1J']]]);

    $part = fcdPart($model, '2DP-E4451-00', 'YAMAHA NMAX 155 SG52J air filter genuine 2DP-E4451-00');

    $this->artisan('parts:ebay-framecode-diff --models=fcd-nmax')
        ->expectsOutputToContain('型式が分からなくなった品番: 1件')
        ->expectsOutputToContain('車種の型式が読めるようになり、形の合わない型式が外れた（なし → SEL1J）')
        ->expectsOutputToContain('2DP-E4451-00')
        // 旧は SG52J を拾えていた／新は拾えない
        ->expectsOutputToContain('[SG52J] → なし')
        ->expectsOutputToContain('読むだけです。DBは何も変えていません。')
        ->assertSuccessful();

    // DBは触らない
    expect($part->fresh()->frame_codes)->toBeNull()
        ->and(EbayPart::count())->toBe(1);
});

it('前後で変わらない品番は出さない', function () {
    // 型式がタイトルに書かれていない品番は、旧・新どちらでも「型式なし」で変わらない
    $model = fcdModel(['model_code' => 'ヤマハ・8BJ-SEL1J']);
    config(['ebay_model_aliases' => ['fcd-nmax' => ['NMAX', 'SEL1J']]]);

    fcdPart($model, '2DP-E4451-00', 'YAMAHA NMAX 155 air filter genuine 2DP-E4451-00');

    $this->artisan('parts:ebay-framecode-diff --models=fcd-nmax')
        ->expectsOutputToContain('型式が分からなくなった品番: 0件')
        ->expectsOutputToContain('型式が分かるようになった品番: 0件')
        ->expectsOutputToContain('型式の中身が入れ替わった品番: 0件')
        ->assertSuccessful();
});
