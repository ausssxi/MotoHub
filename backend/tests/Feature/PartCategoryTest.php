<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Models\PartManualInfo;
use App\Support\PartCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * 部品の分類（エンジン／キャブ／ブレーキ／電装／外装／足回り…）。
 *
 * 見張ること:
 *   1. 決め方は「手入力 → 品番の前半 → その他」。分からないものは無理に当てない
 *   2. 品番の前半は **メーカーが分かるときだけ** 引く（5桁-5桁は3社が同じ形）
 *   3. 分類の語彙は config/parts_systems.php（増やさない）
 *   4. 品番ページ・eBay品番の枠に出る
 */

uses(RefreshDatabase::class);

function catMaker(string $name = 'ホンダ', string $slug = 'honda'): Manufacturer
{
    return Manufacturer::where('slug', $slug)->first()
        ?? Manufacturer::forceCreate(['name' => $name, 'slug' => $slug]);
}

it('分からない品番は「その他」にする（無理に当てない）', function () {
    // config/part_categories.php はまだ空（根拠が取れた前半だけ入れる方針）
    $found = PartCategory::of('16211-KAZ-000', 'honda');

    expect($found['key'])->toBe('other')
        ->and($found['source'])->toBe('unknown')
        ->and($found['label'])->toBe('その他');
});

it('品番の前半とメーカーが表にあれば、その分類にする', function () {
    config(['part_categories.honda' => ['16' => 'carburetor', '45' => 'brake']]);

    expect(PartCategory::of('16211-KAZ-000', 'honda'))
        ->toMatchArray(['key' => 'carburetor', 'source' => 'number'])
        ->and(PartCategory::of('45126-KAZ-000', 'honda')['key'])->toBe('brake')
        // 表に無い前半は「その他」
        ->and(PartCategory::of('90105-KAZ-000', 'honda')['key'])->toBe('other');

    // ★ メーカーが分からない品番は引かない（5桁-5桁はスズキ・ヤマハ・カワサキ共通）
    expect(PartCategory::of('16211-35820')['key'])->toBe('other')
        ->and(PartCategory::of('16211-35820', null)['source'])->toBe('unknown');

    // ホンダの形（5桁-3桁-3〜4桁）はメーカーが一意に決まるので、渡さなくても引ける
    expect(PartCategory::of('16211-KAZ-000')['key'])->toBe('carburetor');
});

it('手入力の分類は必ず勝つ', function () {
    config(['part_categories.honda' => ['16' => 'carburetor']]);

    PartManualInfo::create([
        'code' => '16211-KAZ-000',
        'code_normalized' => ModelPart::normalizePartNumber('16211-KAZ-000'),
        'category' => 'gasket',
    ]);

    expect(PartCategory::of('16211-KAZ-000', 'honda'))
        ->toMatchArray(['key' => 'gasket', 'source' => 'manual']);

    // 語彙（config/parts_systems.php）に無い値は使わない
    PartManualInfo::forCode(ModelPart::normalizePartNumber('16211-KAZ-000'))->update(['category' => 'nonsense']);

    expect(PartCategory::of('16211-KAZ-000', 'honda')['key'])->toBe('carburetor');
});

it('手入力のメーカーがあれば、それで前半を引く', function () {
    config(['part_categories.suzuki' => ['59' => 'brake']]);

    // 5桁-5桁なのでメーカーは品番から決まらないが、手入力にスズキがある
    PartManualInfo::create([
        'code' => '59100-35820',
        'code_normalized' => ModelPart::normalizePartNumber('59100-35820'),
        'maker' => 'スズキ',
    ]);

    expect(PartCategory::of('59100-35820'))
        ->toMatchArray(['key' => 'brake', 'source' => 'number']);
});

it('一覧用のまとめ引きも同じ結果になる', function () {
    config(['part_categories.honda' => ['16' => 'carburetor']]);

    $found = PartCategory::forCodes(['16211-KAZ-000', '90105-KAZ-000', ''], 'honda');

    expect($found)->toHaveCount(2)
        ->and($found['16211-KAZ-000']['key'])->toBe('carburetor')
        ->and($found['90105-KAZ-000']['key'])->toBe('other');
});

it('eBay品番の枠に分類を出す（分からないものは出さない）', function () {
    config([
        'part_categories.honda' => ['16' => 'carburetor'],
        'ebay_model_aliases' => ['cat-cb400' => ['CB400SF']],
        'ebay.apply_enabled' => true,
    ]);

    $model = BikeModel::forceCreate([
        'manufacturer_id' => catMaker()->id,
        'name' => 'CB400SF',
        'display_name' => 'CB400SF',
        'slug' => 'cat-cb400',
        'displacement' => 399,
    ]);

    foreach (['16211-KAZ-000', '90105-KAZ-000'] as $raw) {
        $part = EbayPart::create([
            'bike_model_id' => $model->id,
            'mpn' => EbayPart::normalize($raw),
            'mpn_raw' => $raw,
            'brand' => 'Honda',
            'category' => 'genuine',
            'source' => 'title',
            'live_count' => 1,
            'is_hidden' => false,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $part->sources()->create([
            'item_id' => 'v1|'.bin2hex(random_bytes(3)).'|0',
            'title' => 'Genuine Honda CB400SF '.$raw,
            'item_web_url' => 'https://www.ebay.com/itm/1',
            'price_value' => 20.00,
            'price_currency' => 'USD',
            'is_live' => true,
            'checked_at' => now(),
        ]);
    }

    $html = $this->get(route('bikes.model_parts', ['honda', 'cat-cb400']))->assertOk()->getContent();

    expect($html)->toContain('キャブレター')   // 16 → carburetor
        ->toContain('16211-KAZ-000')
        ->toContain('90105-KAZ-000');

    // 分からない品番にはラベルを付けない（「その他」とは出さない）
    $parts = collect(app(\App\Services\Parts\EbayPartDisplayService::class)->forModel($model))
        ->flatMap(fn (array $section) => $section['parts'])
        ->keyBy('mpn');

    expect($parts['16211-KAZ-000']['part_category_label'])->toBe('キャブレター')
        ->and($parts['90105-KAZ-000']['part_category_label'])->toBeNull();
});

it('品番ページに分類を出す', function () {
    config(['part_categories.honda' => ['16' => 'carburetor']]);

    $model = BikeModel::forceCreate([
        'manufacturer_id' => catMaker()->id,
        'name' => 'CB400SF',
        'display_name' => 'CB400SF',
        'slug' => 'cat-cb400-page',
        'displacement' => 399,
    ]);

    ModelPart::create([
        'bike_model_id' => $model->id,
        'system' => 'carburetor',
        'name_ja' => 'インシュレーター',
        'maker' => 'ホンダ',
        'kind' => 'oem',
        'part_number' => '16211-KAZ-000',
        'part_number_normalized' => ModelPart::normalizePartNumber('16211-KAZ-000'),
        'verified_at' => '2026-12-01',
    ]);

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('キャブレター');
});
