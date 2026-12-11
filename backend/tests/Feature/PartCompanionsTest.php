<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Models\PartCompanion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

/*
 * 一緒に交換することが多い部品（手入力だけ）。
 *
 * 見張ること:
 *   1. 紐付けは双方向（Aのページに B、Bのページに A）。組は1行で持つ
 *   2. 品番ページを開けるものだけ出す（404リンクを作らない）
 *   3. 0件のときは枠ごと出さない
 *   4. 自動推定はしない（入るのは人が紐付けたものだけ）
 */

uses(RefreshDatabase::class);

function companionMaker(): Manufacturer
{
    return Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);
}

function companionModel(): BikeModel
{
    return BikeModel::where('slug', 'cb400sf-companion')->first()
        ?? BikeModel::forceCreate([
            'manufacturer_id' => companionMaker()->id,
            'name' => 'CB400SF companion',
            'display_name' => 'CB400SF',
            'slug' => 'cb400sf-companion',
            'displacement' => 399,
        ]);
}

/** 確認済みの部品を1件（＝その品番のページが開ける状態にする） */
function companionPart(string $number, string $name = '部品'): ModelPart
{
    return ModelPart::create([
        'bike_model_id' => companionModel()->id,
        'system' => 'carburetor',
        'name_ja' => $name,
        'maker' => 'ホンダ',
        'kind' => 'oem',
        'part_number' => $number,
        'part_number_normalized' => ModelPart::normalizePartNumber($number),
        'verified_at' => '2026-12-01',
    ]);
}

it('組は1行で持ち、どちらの品番ページにも出る（双方向）', function () {
    companionPart('16010-KEN-B11', 'ガスケットセット');
    companionPart('16211-KAZ-000', 'インシュレーター');

    [$pair, $error] = PartCompanion::pair('16211-KAZ-000', '16010-KEN-B11', 'OH時に同時交換推奨');

    expect($error)->toBeNull()
        ->and(PartCompanion::count())->toBe(1);

    // 入れ方の順番にかかわらず、同じ組は1行のまま（メモだけ入れ直す）
    PartCompanion::pair('16010-KEN-B11', '16211-KAZ-000', '同時交換');

    expect(PartCompanion::count())->toBe(1)
        ->and($pair->fresh()->note)->toBe('同時交換');

    // 両方のページに出る
    $a = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();
    $b = $this->get('/parts/number/16010-KEN-B11')->assertOk()->getContent();

    expect($a)->toContain('一緒に交換することが多い部品')
        ->toContain('16010-KEN-B11')
        ->toContain('同時交換')
        ->and($b)->toContain('一緒に交換することが多い部品')
        ->toContain('16211-KAZ-000');
});

it('品番ページを開けない品番は出さない（404リンクを作らない）', function () {
    companionPart('16211-KAZ-000', 'インシュレーター');

    // 相手はどこにもデータが無い品番（ページが開けない）
    PartCompanion::pair('16211-KAZ-000', '99999-ZZZ-999');

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->not->toContain('一緒に交換することが多い部品')
        ->not->toContain('99999-ZZZ-999');

    // 相手のデータが増えたら出るようになる
    companionPart('99999-ZZZ-999', 'ダイヤフラム');
    Cache::flush();

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('一緒に交換することが多い部品')
        ->toContain('99999-ZZZ-999');
});

it('紐付けが無い品番では枠ごと出さない', function () {
    companionPart('16211-KAZ-000', 'インシュレーター');

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->not->toContain('一緒に交換することが多い部品');
});

it('同じ品番どうし・読めない品番は紐付けない', function () {
    [$pair, $error] = PartCompanion::pair('16211-KAZ-000', '16211-KAZ-000');

    expect($pair)->toBeNull()
        ->and($error)->toBe('同じ品番どうしは紐付けられません');

    [$pair, $error] = PartCompanion::pair('16211-KAZ-000', '   ');

    expect($pair)->toBeNull()
        ->and($error)->toBe('品番として読めません');

    expect(PartCompanion::count())->toBe(0);
});

it('余計な文字が付いた品番は整形してから紐付ける', function () {
    [$pair, $error] = PartCompanion::pair('16211-KAZ-000', '_16010-KEN-B11（在庫）');

    expect($error)->toBeNull()
        ->and([$pair->code, $pair->companion_code])->toContain('16010-KEN-B11');
});

it('管理画面から紐付けて外せる', function () {
    companionPart('16211-KAZ-000', 'インシュレーター');
    companionPart('16010-KEN-B11', 'ガスケットセット');

    $admin = User::factory()->create(['is_admin' => true]);

    \Livewire\Livewire::actingAs($admin)
        ->test(\App\Filament\Pages\PartPhotos::class)
        ->call('edit', '16211-KAZ-000')
        ->set('companionTarget', '16010-KEN-B11')
        ->set('companionNote', 'OH時に同時交換推奨')
        ->call('addCompanion')
        ->assertSet('companionTarget', '');

    expect(PartCompanion::count())->toBe(1)
        ->and(PartCompanion::first()->note)->toBe('OH時に同時交換推奨');

    \Livewire\Livewire::actingAs($admin)
        ->test(\App\Filament\Pages\PartPhotos::class)
        ->call('edit', '16211-KAZ-000')
        ->call('removeCompanion', PartCompanion::first()->id);

    expect(PartCompanion::count())->toBe(0);
});
