<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Models\ModelFitment;
use App\Services\Parts\ModelFrameYears;

/*
 * 「その車種ページの世代として扱う型式」（ModelFrameYears::generationCodes）と、
 * それを探す調査コマンド（parts:ebay-framecode-shapes）。
 *
 * 見張ること:
 *   1. frame_years に登録した型式のうち、販売年が車種の販売年と重なるものを世代として扱う
 *   2. 重ならない型式（NSR250R の MC21）は世代に入れない＝旧世代の出品はこれまでどおり捨てる
 *   3. 別名表の cygnus-x に世代が入っている（SE12J・SE44J・SEA5J・SED8J）
 *   4. 調査コマンドは「形が違うのに未登録」の車種を出し、DBを変えない
 */

function fgMaker(string $name = 'ヤマハ', string $slug = 'yamaha'): Manufacturer
{
    return Manufacturer::where('slug', $slug)->first()
        ?? Manufacturer::forceCreate(['name' => $name, 'slug' => $slug]);
}

function fgModel(string $slug, string $modelCode, array $overrides = []): BikeModel
{
    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => fgMaker()->id,
        'name' => strtoupper($slug),
        'display_name' => strtoupper($slug),
        'slug' => $slug,
        'displacement' => 124,
        'model_code' => $modelCode,
    ], $overrides));
}

it('別名表の cygnus-x に世代（SE12J・SE44J・SEA5J・SED8J）が入っている', function () {
    $entry = config('ebay_model_aliases.cygnus-x');

    expect($entry['frame_years'] ?? null)->toBe([
        'SED8J' => [2017, null],
        'SEA5J' => [2015, 2017],
        'SE44J' => [2007, 2014],
        'SE12J' => [2003, 2007],
    ])
        // 全世代が1ページに載るので、販売開始年はいちばん古い世代に合わせる
        // （SE12J より後ろにすると、2003年式だけが書かれた出品を年式ちがいで落としてしまう）
        ->and($entry['start_year'] ?? null)->toBe(2003)
        // ★ SEJ4J（2021/12〜）はシグナスグリファス＝別の車種ページなので入れない
        ->and(array_keys($entry['frame_years']))->not->toContain('SEJ4J');
});

it('販売年が重なる frame_years を世代として扱う（シグナスX）', function () {
    $model = fgModel('cygnus-x', '2BJ-SED8J');

    $codes = app(ModelFrameYears::class)->generationCodes($model);

    // 車種自身の型式（規制記号を落とした形）＋ 重なる世代
    expect($codes)->toContain('SED8J', 'SEA5J', 'SE44J', 'SE12J')
        ->and($codes)->not->toContain('2BJ-SED8J')
        ->and($codes)->not->toContain('SEJ4J');
});

it('販売年が重ならない世代は世代として扱わない（NSR250R の MC21）', function () {
    // NSR250R は frame_years に MC18 / MC21 / MC28 を持つが、ページの販売年は MC28 の世代
    $model = fgModel('nsr250r', 'MC28', [
        'manufacturer_id' => fgMaker('ホンダ', 'honda')->id,
        'displacement' => 249,
        'production_end_year' => 1996,
    ]);

    expect(app(ModelFrameYears::class)->generationCodes($model))->toBe(['MC28']);
});

it('世代に入れていない型式は、frame_years に書いても画面には出さない（従来どおり）', function () {
    // 販売年の分からない車種では広がらない（分からないものを現行として出さない）
    $model = fgModel('cb400super-four', 'ホンダ・2BL-NC42', [
        'manufacturer_id' => fgMaker('ホンダ', 'honda')->id,
        'displacement' => 399,
    ]);

    expect(app(ModelFrameYears::class)->generationCodes($model))->toBe(['NC42']);
});

it('parts:ebay-framecode-shapes は形が違う未登録の型式を出す（読むだけ）', function () {
    // AXIS Z（8BJ-SEJ6J＝3-1-1）に、形の違う旧型式（SE53J＝2-2-1）の curated 行がある状態
    $model = fgModel('axis-z', '8BJ-SEJ6J');
    config(['ebay_model_aliases' => ['axis-z' => ['AXIS Z', 'SEJ6J']]]);

    ModelFitment::forceCreate([
        'bike_model_id' => $model->id,
        'task' => 'battery',
        'frame_code' => 'EBJ-SE53J',
        'year_range' => '2012/08〜',
        'recommended_part_no' => 'YT7B-BS',
    ]);

    // ★ expectsOutputToContain は1つの期待で1行を使い切る（同じ行に2つ当てられない）。
    //   表の行は1行に全部入るので、行の確認は1つだけにして、ほかは別の行で見る
    $this->artisan('parts:ebay-framecode-shapes')
        ->expectsOutputToContain('うち未登録 1件')
        ->expectsOutputToContain('SE53J（2-2-1）')   // 表の行（slug・車種の型式・★未登録も同じ行）
        ->expectsOutputToContain('読むだけです。DBは何も変えていません。')
        ->assertSuccessful();

    // DBは触らない
    expect(ModelFitment::count())->toBe(1)
        ->and($model->fresh()->model_code)->toBe('8BJ-SEJ6J');
});

it('ダックス125の世代（JB04 2022-2024 / JB06 2025-）が別名表に入っている', function () {
    $entry = config('ebay_model_aliases.dax-125');

    expect($entry['frame_years'] ?? null)->toBe(['JB06' => [2025, null], 'JB04' => [2022, 2024]])
        // 旧ダックス（dax50=A-AB26 / dax70=ST70）の出品が混ざらないよう、販売開始年を入れる
        ->and($entry['start_year'] ?? null)->toBe(2022)
        ->and($entry['aliases'] ?? null)->toContain('JB06');

    // ★ 重複の行（id=3341・249cc・MD21）は収集しない。空の行は parts:ebay-aliases --write でも残る
    expect(config('ebay_model_aliases.dax125'))->toBe([]);
});

it('ダックス125は両方の世代を自分のものとして扱い、旧ダックスは捨てる', function () {
    $model = fgModel('dax-125', '8BJ-JB06', [
        'manufacturer_id' => fgMaker('ホンダ', 'honda')->id,
        'name' => 'ダックス125',
        'display_name' => 'ダックス125',
    ]);

    $classifier = app(\App\Services\Parts\EbayPartClassifier::class);
    $frameYears = app(ModelFrameYears::class);

    $codes = $frameYears->generationCodes($model);
    $aliases = $classifier->aliases($model);
    $years = $classifier->modelYears($model);

    expect($codes)->toBe(['JB06', 'JB04'])
        // ★ パーツコードの照合に使う型式にも両世代が入る（K26 の品番を消さないため）
        ->and($frameYears->allFrameCodes($model))->toContain('JB06', 'JB04')
        ->and($classifier->partCodeIsForOtherGeneration('43251-K26-900', $frameYears->allFrameCodes($model)))->toBeFalse();

    // 両世代の出品を取り込み、型式も記録する
    expect($classifier->frameCodesInTitle('Honda Dax 125 JB04 2023 side cover', $aliases, 'JB06', $codes))->toBe(['JB04'])
        ->and($classifier->titleIsForOtherGeneration('Honda Dax 125 JB04 2023 side cover', 'JB06', $aliases, $codes))->toBeFalse()
        ->and($classifier->titleIsForOtherGeneration('Honda Dax 125 JB06 2025 seat', 'JB06', $aliases, $codes))->toBeFalse();

    // 旧ダックス（ST50・1972）の出品は型式でも年式でも落ちる
    expect($classifier->titleIsForOtherGeneration('Honda Dax ST50 1972 fender', 'JB06', $aliases, $codes))->toBeTrue()
        ->and($classifier->titleIsForOtherYears('Honda Dax ST50 1972 fender', $years['start'], $years['end'], $aliases))->toBeTrue();
});
