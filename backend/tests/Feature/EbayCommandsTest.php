<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayPartCandidate;
use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Services\Parts\Ebay\EbayMockSource;
use App\Services\Parts\EbayCandidateCollector;

// ------------------------------------------------------------------
// コマンド3本。
//   parts:ebay-collect      … 集める（既定 dry-run・キーが無ければモック）
//   parts:ebay-candidates   … 候補を見る
//   parts:promote-candidate … 確認したものを model_parts へ（既定 dry-run）
// ------------------------------------------------------------------

function ebayCommandModel(): BikeModel
{
    $mfr = Manufacturer::where('slug', 'suzuki')->first()
        ?? Manufacturer::forceCreate(['name' => 'スズキ', 'slug' => 'suzuki']);

    return BikeModel::forceCreate([
        'manufacturer_id' => $mfr->id,
        'name' => 'GT750',
        'display_name' => 'GT750',
        'slug' => 'gt750',
        'displacement' => 738,
        'release_year' => 1971,
    ]);
}

it('キーが無ければモックで動き、dry-run ではDBが変わらない', function () {
    ebayCommandModel();
    config(['services.ebay.client_id' => '', 'services.ebay.client_secret' => '']);

    $this->artisan('parts:ebay-collect --models=gt750 --dry-run')
        ->expectsOutputToContain('モック（キー未設定）')
        ->expectsOutputToContain('13370-31010')
        ->assertSuccessful();

    expect(EbayPartCandidate::count())->toBe(0);
});

it('--apply は規約確認が済むまで失敗する', function () {
    ebayCommandModel();

    $this->artisan('parts:ebay-collect --models=gt750 --apply --mock')
        ->expectsOutputToContain('--apply は無効です。')
        ->assertFailed();

    expect(EbayPartCandidate::count())->toBe(0);
});

it('候補一覧は、集めるまで空', function () {
    ebayCommandModel();

    $this->artisan('parts:ebay-candidates --model=gt750')
        ->expectsOutputToContain('候補はまだありません')
        ->assertSuccessful();
});

it('規約確認が済めば、集めて一覧に出せる', function () {
    $model = ebayCommandModel();
    config(['ebay.apply_enabled' => true]);

    $this->artisan('parts:ebay-collect --models=gt750 --apply --mock')->assertSuccessful();

    $this->artisan('parts:ebay-candidates --model=gt750 --oem-only --multi-only')
        ->expectsOutputToContain('13370-31010')
        ->assertSuccessful();

    expect(EbayPartCandidate::where('bike_model_id', $model->id)->count())->toBeGreaterThan(0);
});

it('昇格は既定 dry-run。--apply で model_parts に入る', function () {
    $model = ebayCommandModel();
    config(['ebay.apply_enabled' => true]);
    app(EbayCandidateCollector::class)->collect($model, new EbayMockSource, true);

    $candidate = EbayPartCandidate::where('part_number_normalized', '1337031010')->sole();

    // dry-run では入らない
    $this->artisan('parts:promote-candidate '.$candidate->id.' --verified-by=uchida --system=carburetor --name-ja=フロートバルブ')
        ->expectsOutputToContain('dry-run')
        ->assertSuccessful();
    expect(ModelPart::count())->toBe(0);

    $this->artisan('parts:promote-candidate '.$candidate->id.' --verified-by=uchida --system=carburetor --name-ja=フロートバルブ --source-1=パーツリスト\ p.12 --apply')
        ->assertSuccessful();

    $part = ModelPart::sole();
    expect($part->part_number)->toBe('13370-31010')
        ->and($part->name_ja)->toBe('フロートバルブ')
        ->and($part->system)->toBe('carburetor')
        ->and($part->maker)->toBe('Suzuki')
        ->and($part->kind)->toBe('oem')
        ->and($part->verified_by)->toBe('uchida')
        ->and($part->verified_at->isToday())->toBeTrue();
});

it('昇格には確認した人・系統・部品名が要る（eBayから作らない）', function () {
    $model = ebayCommandModel();
    config(['ebay.apply_enabled' => true]);
    app(EbayCandidateCollector::class)->collect($model, new EbayMockSource, true);

    $id = EbayPartCandidate::where('part_number_normalized', '1337031010')->sole()->id;

    $this->artisan('parts:promote-candidate '.$id.' --apply')
        ->expectsOutputToContain('--verified-by は必須です')
        ->assertFailed();

    $this->artisan('parts:promote-candidate '.$id.' --verified-by=uchida --system=nope --name-ja=フロートバルブ --apply')
        ->expectsOutputToContain('config/parts_systems.php に無い系統です')
        ->assertFailed();

    expect(ModelPart::count())->toBe(0);
});

it('昇格も規約確認が済むまで --apply は通らない', function () {
    $model = ebayCommandModel();
    config(['ebay.apply_enabled' => true]);
    app(EbayCandidateCollector::class)->collect($model, new EbayMockSource, true);
    $id = EbayPartCandidate::where('part_number_normalized', '1337031010')->sole()->id;

    config(['ebay.apply_enabled' => false]);

    $this->artisan('parts:promote-candidate '.$id.' --verified-by=uchida --system=carburetor --name-ja=フロートバルブ --apply')
        ->expectsOutputToContain('--apply は無効です')
        ->assertFailed();

    expect(ModelPart::count())->toBe(0);
});
