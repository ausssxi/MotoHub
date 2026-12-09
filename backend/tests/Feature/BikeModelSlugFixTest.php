<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\BikeModelSlugRedirect;
use App\Models\Manufacturer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

/*
 * 車種slugの付け替えと、統合済み車種の除外（2026-12-09）。
 *
 * 見張ること:
 *   1. 統合済み（merged_into_id）の車種が車種候補のAPIに出ない（/sell のフォームで発覚）
 *   2. slug を付け替えたら、旧URLが 301 で新URLへ飛ぶ
 *   3. 付け替えの対象は「車種名が落ちている slug」だけ。
 *      数字が本当の車名（250tr・400x）は対象外
 *   4. dry-run は1行も書かない。--from-tsv は確認済みの一覧をそのまま適用する
 */

uses(RefreshDatabase::class);

function slugMaker(string $name = 'ホンダ', string $slug = 'honda'): Manufacturer
{
    return Manufacturer::where('slug', $slug)->first()
        ?? Manufacturer::forceCreate(['name' => $name, 'slug' => $slug]);
}

function slugModel(array $overrides = []): BikeModel
{
    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => slugMaker()->id,
        'name' => 'レブル250 sエディション',
        'display_name' => 'レブル250 Sエディション',
        'slug' => '250-s',
    ], $overrides));
}

function fakeSlugApi(array $map): void
{
    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => json_encode($map, JSON_UNESCAPED_UNICODE)]],
        ]),
    ]);
}

afterEach(function () {
    foreach (glob(storage_path('logs/slug-fix-test-*.tsv')) ?: [] as $f) {
        @unlink($f);
    }
});

// ─────────────────────────────── 統合済みの除外

it('統合済みの車種は models-light に出さない', function () {
    $canonical = slugModel(['name' => 'ct125ハンターカブ', 'display_name' => 'CT125ハンターカブ', 'slug' => 'ct125']);
    $merged = slugModel([
        'name' => 'ct125 ハンターカブ', 'display_name' => null,
        'slug' => 'ct125-2', 'merged_into_id' => $canonical->id,
    ]);

    $rows = collect($this->getJson('/api/manufacturers/'.$canonical->manufacturer_id.'/models-light')
        ->assertOk()->json());

    expect($rows->pluck('id'))->toContain($canonical->id)
        ->not->toContain($merged->id)
        // 表示名で返る（小文字の name は出さない）
        ->and($rows->firstWhere('id', $canonical->id)['name'])->toBe('CT125ハンターカブ');
});

// ─────────────────────────────── 旧URLからの転送

it('slug を付け替えたら旧URLが301で新URLへ飛ぶ', function () {
    $model = slugModel(['slug' => 'rebel-250-s-edition']);

    BikeModelSlugRedirect::forceCreate([
        'manufacturer_id' => $model->manufacturer_id,
        'old_slug' => '250-s',
        'bike_model_id' => $model->id,
        'source' => 'test',
    ]);

    $this->get('/bikes/honda/250-s')
        ->assertStatus(301)
        ->assertRedirect('/bikes/honda/rebel-250-s-edition');
});

it('転送先がさらに統合済みなら canonical まで寄せる（301は1回）', function () {
    $canonical = slugModel(['name' => 'レブル250', 'display_name' => 'レブル250', 'slug' => 'rebel-250']);
    $old = slugModel(['name' => 'れぶる250', 'display_name' => null, 'slug' => 'rebel-250-old', 'merged_into_id' => $canonical->id]);

    BikeModelSlugRedirect::forceCreate([
        'manufacturer_id' => $old->manufacturer_id,
        'old_slug' => '250-legacy',
        'bike_model_id' => $old->id,
        'source' => 'test',
    ]);

    $this->get('/bikes/honda/250-legacy')
        ->assertStatus(301)
        ->assertRedirect('/bikes/honda/rebel-250');
});

it('登録の無い slug は今までどおり404', function () {
    slugModel();

    $this->get('/bikes/honda/まったく無いslug')->assertNotFound();
});

// ─────────────────────────────── 付け替えコマンド

it('数字が本当の車名の車種は対象にしない', function () {
    // 対象になるもの（車種名にカタカナがある）
    $target = slugModel(['name' => 'レブル250 sエディション', 'slug' => '250-s']);
    // 対象にならないもの（車種名が数字＋1文字の英字だけ）
    $numericName = slugModel(['name' => '250tr', 'display_name' => '250TR', 'slug' => '250tr']);
    $numericName2 = slugModel(['name' => '400x', 'display_name' => '400X', 'slug' => '400x']);

    fakeSlugApi([
        (string) $target->id => 'rebel-250-s-edition',
        (string) $numericName->id => 'two-fifty-tr',
        (string) $numericName2->id => 'four-hundred-x',
    ]);

    $out = storage_path('logs/slug-fix-test-scope.tsv');
    $this->artisan('bike-model:fix-slugs --dry-run --min-listings=0 --out='.$out)->assertSuccessful();

    $tsv = (string) file_get_contents($out);

    expect($tsv)->toContain('rebel-250-s-edition')
        ->not->toContain('two-fifty-tr')
        ->not->toContain('four-hundred-x');

    // slug は変わっていない（dry-run）
    expect($target->refresh()->slug)->toBe('250-s')
        ->and($numericName->refresh()->slug)->toBe('250tr');
});

it('--execute で slug を付け替え、旧slugのリダイレクトを登録する', function () {
    $model = slugModel();
    fakeSlugApi([(string) $model->id => 'rebel-250-s-edition']);

    $this->artisan('bike-model:fix-slugs --execute --min-listings=0 --out='.storage_path('logs/slug-fix-test-exec.tsv'))
        ->assertSuccessful();

    $model->refresh();

    expect($model->slug)->toBe('rebel-250-s-edition')
        // name / display_name は変えない
        ->and($model->name)->toBe('レブル250 sエディション')
        ->and($model->display_name)->toBe('レブル250 Sエディション');

    expect(BikeModelSlugRedirect::where('old_slug', '250-s')->where('bike_model_id', $model->id)->exists())
        ->toBeTrue();

    // 旧URLが新URLへ飛ぶ
    $this->get('/bikes/honda/250-s')->assertStatus(301)
        ->assertRedirect('/bikes/honda/rebel-250-s-edition');
});

it('使われている slug・数字始まり・形が違う案は採用しない', function () {
    $model = slugModel();
    $other = slugModel(['name' => 'レブル1100', 'display_name' => 'レブル1100', 'slug' => 'rebel-1100']);

    foreach ([
        'rebel-1100' => '同じメーカーで使用中',
        '250-s-edition' => '新slugも数字始まり（直っていない）',
        'ab' => '短すぎる／長すぎる',
        'null' => 'AIが判断できず',
    ] as $proposal => $expectedReason) {
        fakeSlugApi([(string) $model->id => $proposal, (string) $other->id => 'null']);

        $out = storage_path('logs/slug-fix-test-reject.tsv');
        $this->artisan('bike-model:fix-slugs --execute --min-listings=0 --out='.$out)->assertSuccessful();

        expect($model->refresh()->slug)->toBe('250-s', '「'.$proposal.'」は採用してはいけない')
            ->and((string) file_get_contents($out))->toContain($expectedReason);
    }
});

it('--from-tsv は確認済みの一覧をそのまま適用する（AIを呼ばない）', function () {
    $model = slugModel();

    $tsv = storage_path('logs/slug-fix-test-apply.tsv');
    file_put_contents($tsv, implode("\n", [
        implode("\t", ['ID', 'メーカー', '車種名', '今のslug', '新しいslug', '在庫', '判定']),
        implode("\t", [$model->id, 'ホンダ', 'レブル250 Sエディション', '250-s', 'rebel-250-s-edition', '333', 'OK']),
    ])."\n");

    Http::preventStrayRequests();

    $this->artisan('bike-model:fix-slugs --execute --from-tsv='.$tsv)
        ->expectsOutputToContain('TSVから適用')
        ->assertSuccessful();

    expect($model->refresh()->slug)->toBe('rebel-250-s-edition');
    Http::assertNothingSent();
});

it('--from-tsv は、今の slug がTSVと違う行を適用しない', function () {
    $model = slugModel(['slug' => 'already-fixed']);

    $tsv = storage_path('logs/slug-fix-test-stale.tsv');
    file_put_contents($tsv, implode("\n", [
        implode("\t", ['ID', 'メーカー', '車種名', '今のslug', '新しいslug', '在庫', '判定']),
        implode("\t", [$model->id, 'ホンダ', 'レブル250 Sエディション', '250-s', 'rebel-250-s-edition', '333', 'OK']),
    ])."\n");

    Http::preventStrayRequests();

    $this->artisan('bike-model:fix-slugs --execute --from-tsv='.$tsv)->assertSuccessful();

    expect($model->refresh()->slug)->toBe('already-fixed');
});
