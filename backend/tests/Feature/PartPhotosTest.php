<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Models\PartPhoto;
use App\Services\Parts\PartPhotoStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

/*
 * 品番の写真（自分で撮ったもの）。
 *
 * 見張ること:
 *   1. ファイル名が品番なら紐付ける（_2 のような連番サフィックスは落とす）
 *   2. 品番として読めないファイル名は保存しない（取り違いを作らない）
 *   3. WebPに変換し、長辺をそろえる（拡大はしない）
 *   4. 品番ページの一番上に出し、og:image にも使う
 *   5. モールの画像は混ぜない
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    config(['filesystems.part_photo_disk' => 'public']);
});

/** テスト用の画像ファイルを作る（長辺2000pxのPNG） */
function photoFile(int $width = 2000, int $height = 1200): string
{
    $path = sys_get_temp_dir().'/part-photo-'.bin2hex(random_bytes(4)).'.png';
    $image = (new ImageManager(new Driver))->create($width, $height)->fill('#cccccc');
    file_put_contents($path, (string) $image->toPng());

    return $path;
}

function photoModel(): BikeModel
{
    $maker = Manufacturer::where('slug', 'yamaha')->first()
        ?? Manufacturer::forceCreate(['name' => 'ヤマハ', 'slug' => 'yamaha']);

    return BikeModel::forceCreate([
        'manufacturer_id' => $maker->id,
        'name' => 'SR400',
        'display_name' => 'SR400',
        'slug' => 'sr400',
        'displacement' => 399,
    ]);
}

it('ファイル名から品番を読む（連番サフィックスは落とす）', function () {
    $store = app(PartPhotoStore::class);

    // 純正品番の形はそのまま通る
    expect($store->codeFromFilename('59100-35820.jpg'))->toBe('59100-35820')
        ->and($store->codeFromFilename('59100-35820_2.jpg'))->toBe('59100-35820')
        ->and($store->codeFromFilename('59100-35820-3.JPEG'))->toBe('59100-35820')
        ->and($store->codeFromFilename('59100-35820 (4).webp'))->toBe('59100-35820');

    // ★ カメラのファイル名は品番にしない（isSinglePartNumber はこれらを通してしまう）
    expect($store->codeFromFilename('IMG_0001.jpg'))->toBeNull()
        ->and($store->codeFromFilename('DSC1234.jpg'))->toBeNull()
        ->and($store->codeFromFilename('P1010001.jpg'))->toBeNull()
        ->and($store->codeFromFilename('写真.jpg'))->toBeNull()
        ->and($store->codeFromFilename('.jpg'))->toBeNull()
        // 純正品番の形でなく、MotoHubのデータにも無い品番は通さない
        ->and($store->codeFromFilename('5910035820.png'))->toBeNull();
});

it('純正品番の形でなくても、MotoHubが知っている品番なら通す（プラグの型番など）', function () {
    $model = photoModel();

    \App\Models\ModelFitment::create([
        'bike_model_id' => $model->id,
        'task' => 'plug',
        'frame_code' => '',
        'year_range' => '',
        'recommended_part_no' => 'BPR6ES',
        'verified_at' => '2026-12-01',
    ]);

    $store = app(PartPhotoStore::class);

    expect($store->codeFromFilename('BPR6ES.jpg'))->toBe('BPR6ES')
        ->and($store->codeFromFilename('BPR6ES_2.jpg'))->toBe('BPR6ES')
        // 知らない型番は通さない
        ->and($store->codeFromFilename('BPR7ES.jpg'))->toBeNull();
});

it('WebPに変換して長辺をそろえ、品番に紐付けて保存する', function () {
    $store = app(PartPhotoStore::class);

    $result = $store->store(photoFile(2000, 1200), '59100-35820.jpg');

    expect($result['ok'])->toBeTrue()
        ->and($result['code'])->toBe('59100-35820');

    $photo = $result['photo'];

    expect($photo->code_normalized)->toBe(ModelPart::normalizePartNumber('59100-35820'))
        // 長辺1200にそろえる
        ->and($photo->width)->toBe(1200)
        ->and($photo->height)->toBe(720)
        ->and($photo->path)->toEndWith('.webp')
        ->and($photo->sort)->toBe(1);

    Storage::disk('public')->assertExists($photo->path);
    Storage::disk('public')->assertExists($photo->thumb_path);

    // WebPとして保存されている
    expect(substr((string) Storage::disk('public')->get($photo->path), 8, 4))->toBe('WEBP');

    // 2枚目は連番が進む
    $second = $store->store(photoFile(800, 800), '59100-35820_2.jpg');

    expect($second['photo']->sort)->toBe(2)
        // 小さい画像は拡大しない
        ->and($second['photo']->width)->toBe(800);
});

it('品番として読めないファイルは保存しない', function () {
    $result = app(PartPhotoStore::class)->store(photoFile(), 'IMG_0001.jpg');

    expect($result['ok'])->toBeFalse()
        ->and($result['code'])->toBeNull()
        ->and($result['reason'])->toContain('品番として読めません')
        ->and(PartPhoto::count())->toBe(0);
});

it('画像として読めないファイルは保存しない', function () {
    $path = sys_get_temp_dir().'/not-an-image-'.bin2hex(random_bytes(4)).'.jpg';
    file_put_contents($path, 'これは画像ではありません');

    $result = app(PartPhotoStore::class)->store($path, '59100-35820.jpg');

    expect($result['ok'])->toBeFalse()
        ->and($result['reason'])->toContain('画像として読めません')
        ->and(PartPhoto::count())->toBe(0);
});

it('品番ページの一番上に写真を出し、og:image にも使う', function () {
    $model = photoModel();

    ModelPart::create([
        'bike_model_id' => $model->id,
        'system' => 'engine',
        'name_ja' => 'ガスケット',
        'maker' => 'ヤマハ',
        'kind' => 'oem',
        'part_number' => '59100-35820',
        'part_number_normalized' => ModelPart::normalizePartNumber('59100-35820'),
        'verified_at' => '2026-12-01',
    ]);

    $photo = app(PartPhotoStore::class)->store(photoFile(), '59100-35820.jpg')['photo'];

    $html = $this->get('/parts/number/59100-35820')->assertOk()->getContent();

    expect($html)->toContain('この品番の写真')
        ->toContain('MotoHub撮影')
        ->toContain($photo->url())
        // og:image と twitter:image に入る
        ->toContain('<meta property="og:image" content="'.e($photo->url()).'"');
});

it('写真が無い品番では枠を出さず、og:image も差し替えない', function () {
    $model = photoModel();

    ModelPart::create([
        'bike_model_id' => $model->id,
        'system' => 'engine',
        'name_ja' => 'ガスケット',
        'maker' => 'ヤマハ',
        'kind' => 'oem',
        'part_number' => '59100-35821',
        'part_number_normalized' => ModelPart::normalizePartNumber('59100-35821'),
        'verified_at' => '2026-12-01',
    ]);

    $html = $this->get('/parts/number/59100-35821')->assertOk()->getContent();

    expect($html)->not->toContain('この品番の写真')
        ->toContain('images/about-ogp.png');   // 既定のOGP画像
});

it('写真を消すとファイルも消える', function () {
    $store = app(PartPhotoStore::class);
    $photo = $store->store(photoFile(), '59100-35820.jpg')['photo'];

    $path = $photo->path;
    $thumb = $photo->thumb_path;

    $store->delete($photo);

    expect(PartPhoto::count())->toBe(0);
    Storage::disk('public')->assertMissing($path);
    Storage::disk('public')->assertMissing($thumb);
});

it('管理画面のアップロードページは管理者だけが開ける', function () {
    $this->get('/admin/part-photos')->assertRedirect();

    $user = \App\Models\User::factory()->create(['is_admin' => false]);
    $this->actingAs($user)->get('/admin/part-photos')->assertForbidden();

    $admin = \App\Models\User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin)->get('/admin/part-photos')->assertOk()
        ->assertSee('品番の写真')
        // 紐付けの説明（ファイル名が品番）
        ->assertSee('59100-35820.jpg');
});

it('写真しか無い品番でもページを出す（ただし noindex のまま）', function () {
    // 適合車種も商品もeBayの出品も無い品番
    $store = app(PartPhotoStore::class);
    $store->store(photoFile(), '59100-35820.jpg', [
        'maker' => 'スズキ',
        'part_name' => 'キャリパーシールセット',
        'note' => '実物を確認して撮影',
    ]);

    $html = $this->get('/parts/number/59100-35820')->assertOk()->getContent();

    expect($html)->toContain('この品番の写真')
        // 手で入れた情報（品番からメーカーは決められないため）
        ->toContain('スズキ キャリパーシールセット')
        ->toContain('実物を確認して撮影')
        // ★ 写真があるだけでは index にしない
        ->toContain('noindex, follow');

    // 写真を消すと、またページは出なくなる（薄いページを残さない）
    app(PartPhotoStore::class)->delete(PartPhoto::first());
    Cache::flush();

    $this->get('/parts/number/59100-35820')->assertNotFound();
});

it('写真の並びは1から詰める（消しても「1枚目」が無くならない）', function () {
    $store = app(PartPhotoStore::class);

    $first = $store->store(photoFile(), '59100-35820.jpg')['photo'];
    $second = $store->store(photoFile(), '59100-35820_2.jpg')['photo'];
    $third = $store->store(photoFile(), '59100-35820_3.jpg')['photo'];

    expect([$first->sort, $second->sort, $third->sort])->toBe([1, 2, 3]);

    // 1枚目を消すと、残りが 1・2 に詰まる
    $store->delete($first);

    expect($second->fresh()->sort)->toBe(1)
        ->and($third->fresh()->sort)->toBe(2);

    // そのあとに足したものは末尾（3枚目）
    $fourth = $store->store(photoFile(), '59100-35820_9.jpg')['photo'];

    expect($fourth->sort)->toBe(3)
        // ファイル名は連番に依らないので、消して入れ直しても衝突しない
        ->and($fourth->path)->not->toBe($first->path);
});

it('見出しは手で入れた部品名を優先する（モールの商品名から読まない）', function () {
    // 楽天の商品名から部品名を読むと「シ-ルセツト,ピストン」が壊れて出る
    $items = [
        ['mall' => 'rakuten', 'name' => 'スズキ 純正 シ-ルセツト,ピストン 59100-35820', 'price' => 3200, 'shop' => 'バイク館'],
    ];

    expect(\App\Services\Parts\PartSummary::text('59100-35820', $items))
        ->not->toBe('スズキ キャリパーシールセット／品番 59100-35820');

    // 手で入れた部品名があれば、それを使う
    expect(\App\Services\Parts\PartSummary::text('59100-35820', $items, [
        'maker' => 'スズキ',
        'part_name' => 'キャリパーシールセット',
    ]))->toBe('スズキ キャリパーシールセット／品番 59100-35820');

    // メーカーだけ入れたときは、商品名から読んだ部品名に手入力のメーカーを付ける
    expect(\App\Services\Parts\PartSummary::text('59100-35820', $items, ['maker' => 'スズキ純正']))
        ->toStartWith('スズキ純正');
});

it('品番ページの見出しも手入力を優先する', function () {
    $store = app(PartPhotoStore::class);
    $store->store(photoFile(), '59100-35820.jpg', ['maker' => 'スズキ', 'part_name' => 'キャリパーシールセット']);

    $html = $this->get('/parts/number/59100-35820')->assertOk()->getContent();

    expect($html)->toContain('スズキ キャリパーシールセット／品番 59100-35820');
});

it('品番の情報をあとから直せる（その品番の写真すべてに入る）', function () {
    $store = app(PartPhotoStore::class);
    $store->store(photoFile(), '59100-35820.jpg');
    $store->store(photoFile(), '59100-35820_2.jpg');

    $key = ModelPart::normalizePartNumber('59100-35820');

    expect(PartPhoto::where('code_normalized', $key)->whereNotNull('maker')->count())->toBe(0);

    $count = $store->updateInfo($key, [
        'maker' => 'スズキ',
        'part_name' => 'キャリパーシールセット',
        'note' => '実物を確認して撮影',
    ]);

    expect($count)->toBe(2)
        ->and(PartPhoto::where('code_normalized', $key)->whereNotNull('maker')->count())->toBe(2);

    Cache::flush();
    $html = $this->get('/parts/number/59100-35820')->assertOk()->getContent();

    expect($html)->toContain('スズキ キャリパーシールセット')
        ->toContain('実物を確認して撮影');

    // 空にすれば消える
    $store->updateInfo($key, ['maker' => '', 'part_name' => '', 'note' => '']);

    expect(PartPhoto::where('code_normalized', $key)->whereNotNull('maker')->count())->toBe(0);
});
