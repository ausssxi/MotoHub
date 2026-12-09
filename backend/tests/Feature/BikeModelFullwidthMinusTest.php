<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Listing;
use App\Models\Manufacturer;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

/*
 * 車種名の全角マイナス（− U+2212）を半角ハイフンに直すコマンド。
 *
 * 見張ること:
 *   1. 既定は dry-run。DBを変えない
 *   2. --execute で name / display_name を直し、その車種の出品に needs_reindex を立てる
 *   3. 直すと同名になる車種（統合前の重複）はスキップする
 *   4. --models で対象を絞れる
 */

uses(RefreshDatabase::class);

function fwMaker(): Manufacturer
{
    return Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);
}

function fwModel(string $name, string $slug, ?string $displayName = null): BikeModel
{
    return BikeModel::forceCreate([
        'manufacturer_id' => fwMaker()->id,
        'name' => $name,
        'display_name' => $displayName,
        'slug' => $slug,
    ]);
}

function fwListing(BikeModel $model): Listing
{
    $site = Site::first();
    if ($site === null) {
        $site = new Site;
        $site->forceFill(['name' => 'テストサイト '.uniqid()])->save();
    }

    return Listing::forceCreate([
        'bike_model_id' => $model->id,
        'site_id' => $site->id,
        'source_url' => 'https://example.test/'.bin2hex(random_bytes(5)),
        'title' => 'テスト出品',
        'total_price' => 300000,
        'condition' => '中古車',
        'is_sold_out' => false,
        'needs_reindex' => false,
    ]);
}

it('既定は dry-run で、DBを変えない', function () {
    $model = fwModel('ns−1', 'ns-1', 'NS−1');
    fwListing($model);

    Artisan::call('bike-model:fix-fullwidth-minus');

    expect(Artisan::output())->toContain('DB変更なし')
        ->toContain('ns-1');

    $model->refresh();
    expect($model->name)->toBe('ns−1')
        ->and($model->display_name)->toBe('NS−1');
});

it('--execute で name と display_name を直し、出品に再インデックスの印を立てる', function () {
    $model = fwModel('ns−1', 'ns-1', 'NS−1');
    $listing = fwListing($model);

    Artisan::call('bike-model:fix-fullwidth-minus', ['--execute' => true]);

    $model->refresh();
    expect($model->name)->toBe('ns-1')
        ->and($model->display_name)->toBe('NS-1')
        // slug は変えない（URLが変わるため）
        ->and($model->slug)->toBe('ns-1');

    expect((bool) $listing->refresh()->needs_reindex)->toBeTrue();
    expect(Artisan::output())->toContain('scout:sync-flagged');
});

it('直すと同名になる車種はスキップする（先に統合が必要）', function () {
    $full = fwModel('yzf−r1', 'yzf-r1-old', 'YZF−R1');
    fwModel('yzf-r1', 'yzf-r1', 'YZF-R1');

    Artisan::call('bike-model:fix-fullwidth-minus', ['--execute' => true]);

    expect(Artisan::output())->toContain('直すと同名になる車種');

    // 書き換えていない
    expect($full->refresh()->name)->toBe('yzf−r1');
});

it('--models で対象を絞れる', function () {
    $target = fwModel('ns−1', 'ns-1', 'NS−1');
    $other = fwModel('dj−1', 'dj-1', 'DJ−1');

    Artisan::call('bike-model:fix-fullwidth-minus', ['--models' => (string) $target->id, '--execute' => true]);

    expect($target->refresh()->name)->toBe('ns-1')
        ->and($other->refresh()->name)->toBe('dj−1');

    // slug でも絞れる
    Artisan::call('bike-model:fix-fullwidth-minus', ['--models' => 'dj-1', '--execute' => true]);
    expect($other->refresh()->name)->toBe('dj-1');
});
