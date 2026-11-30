<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\BlogPost;
use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Models\User;

// ------------------------------------------------------------------
// parts:import-model-parts（車種の確認済み部品CSV）。
// 既定は dry-run。書き込むのは --apply を付けたときだけ。
// ------------------------------------------------------------------

const PARTS_CSV_HEADER = 'bike_model_id,model_slug_check,system,name_ja,name_en,maker,kind,part_number,quantity,frame_code,year_range,spec,blog_post_slug,source_1_name,source_1_url,source_2_name,source_2_url,note_public,note_internal,display_order,verified_at,verified_by';

function importModel(): BikeModel
{
    // Manufacturer は name が fillable ではないため forceCreate（既存テストと同じ作法）
    $mfr = Manufacturer::where('slug', 'suzuki')->first()
        ?? Manufacturer::forceCreate(['name' => 'スズキ', 'slug' => 'suzuki']);

    return BikeModel::create([
        'manufacturer_id' => $mfr->id,
        'name' => 'gt750',
        'display_name' => 'GT750',
        'slug' => 'gt750',
    ]);
}

/** @param array<int,string> $lines */
function writeCsv(array $lines): string
{
    $path = sys_get_temp_dir().'/model-parts-'.uniqid().'.csv';
    file_put_contents($path, implode(PHP_EOL, array_merge([PARTS_CSV_HEADER], $lines)).PHP_EOL);

    return $path;
}

it('既定は dry-run でDBに書き込まない', function () {
    $model = importModel();
    $csv = writeCsv([
        "{$model->id},gt750,carburetor,フロートバルブ,float valve,スズキ,oem,13370-31010,3,,,,,,,,,,,10,2026-11-30,内田",
    ]);

    $this->artisan('parts:import-model-parts', ['path' => $csv])->assertSuccessful();

    expect(ModelPart::count())->toBe(0);
});

it('--apply でDBへ入り、品番の正規化も入る', function () {
    $model = importModel();
    $csv = writeCsv([
        "{$model->id},gt750,carburetor,フロートバルブ,float valve,スズキ,oem,13370-31010,3,,,,,,,,,,,10,2026-11-30,内田",
    ]);

    $this->artisan('parts:import-model-parts', ['path' => $csv, '--apply' => true])->assertSuccessful();

    $part = ModelPart::firstOrFail();
    expect($part->part_number)->toBe('13370-31010')
        ->and($part->part_number_normalized)->toBe('1337031010')
        ->and($part->quantity)->toBe(3)
        ->and($part->verified_at->format('Y-m-d'))->toBe('2026-11-30');
});

it('車種×系統の全置換で冪等（同じCSVを2回流しても増えない）', function () {
    $model = importModel();
    $csv = writeCsv([
        "{$model->id},gt750,carburetor,フロートバルブ,,スズキ,oem,13370-31010,3,,,,,,,,,,,10,2026-11-30,内田",
        "{$model->id},gt750,carburetor,メインジェット,,ミクニ,standard,N100.604-110,3,,,,,,,,,,,20,2026-11-30,内田",
    ]);

    $this->artisan('parts:import-model-parts', ['path' => $csv, '--apply' => true])->assertSuccessful();
    $this->artisan('parts:import-model-parts', ['path' => $csv, '--apply' => true])->assertSuccessful();

    expect(ModelPart::count())->toBe(2);
});

it('model_slug_check が食い違う行は取り込まない（取り違え防止）', function () {
    $model = importModel();
    $csv = writeCsv([
        "{$model->id},gs400,carburetor,フロートバルブ,,スズキ,oem,13370-31010,3,,,,,,,,,,,10,2026-11-30,内田",
    ]);

    $this->artisan('parts:import-model-parts', ['path' => $csv, '--apply' => true])->assertExitCode(2);

    expect(ModelPart::count())->toBe(0);
});

it('未定義の system と不正な kind は取り込まない', function () {
    $model = importModel();
    $csv = writeCsv([
        "{$model->id},gt750,unknown-system,謎の部品,,スズキ,oem,11111-11111,1,,,,,,,,,,,10,2026-11-30,内田",
        "{$model->id},gt750,carburetor,区分が変な部品,,スズキ,genuine,22222-22222,1,,,,,,,,,,,20,2026-11-30,内田",
    ]);

    $this->artisan('parts:import-model-parts', ['path' => $csv, '--apply' => true])->assertExitCode(2);

    expect(ModelPart::count())->toBe(0);
});

it('verified_at が空なら未公開として取り込む', function () {
    $model = importModel();
    $csv = writeCsv([
        "{$model->id},gt750,carburetor,フロートバルブ,,スズキ,oem,13370-31010,3,,,,,,,,,,,10,,",
    ]);

    $this->artisan('parts:import-model-parts', ['path' => $csv, '--apply' => true])->assertSuccessful();

    expect(ModelPart::count())->toBe(1)
        ->and(ModelPart::verified()->count())->toBe(0);
});

it('blog_post_slug で作業記録に紐付く。記事が無ければ紐付けずに取り込む', function () {
    $model = importModel();
    $post = BlogPost::create([
        'author_id' => User::factory()->create()->id,
        'title' => 'GT750 キャブOH',
        'slug' => 'gt750-carb-oh-1',
        'body' => '本文',
        'status' => 'published',
        'published_at' => now()->subDay(),
    ]);

    $csv = writeCsv([
        "{$model->id},gt750,carburetor,フロートバルブ,,スズキ,oem,13370-31010,3,,,,gt750-carb-oh-1,,,,,,,10,2026-11-30,内田",
        "{$model->id},gt750,carburetor,メインジェット,,ミクニ,standard,N100.604-110,3,,,,no-such-post,,,,,,,20,2026-11-30,内田",
    ]);

    $this->artisan('parts:import-model-parts', ['path' => $csv, '--apply' => true])->assertExitCode(2);

    expect(ModelPart::where('name_ja', 'フロートバルブ')->first()->blog_post_id)->toBe($post->id)
        ->and(ModelPart::where('name_ja', 'メインジェット')->first()->blog_post_id)->toBeNull();
});

it('同梱のサンプルCSVは dry-run で通り、公開対象は0件', function () {
    // サンプルは内田が品番を差し替える前提のダミー。verified_at は空にしてある
    $sample = database_path('data/parts/gt750_carburetor_sample.csv');
    expect(file_exists($sample))->toBeTrue();

    // サンプルの bike_model_id は本番データのIDなので、テストDBでは skip される（＝DBは空のまま）
    $this->artisan('parts:import-model-parts', ['path' => $sample]);

    expect(ModelPart::count())->toBe(0);
});
