<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Models\PartClick;
use App\Models\PartClickDaily;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

// ------------------------------------------------------------------
// パーツマップのクリック記録。
//
// ★ 残すのは「車種・部位・部品・モール・並び順・日時」だけ。
//   IP・ユーザーIDは保存しない（ボット判定と連打よけに使うだけ）。
// ------------------------------------------------------------------

beforeEach(function () {
    Cache::flush();
});

function clickModel(): BikeModel
{
    $mfr = Manufacturer::where('slug', 'yamaha')->first()
        ?? Manufacturer::forceCreate(['name' => 'ヤマハ', 'slug' => 'yamaha']);

    return BikeModel::forceCreate([
        'manufacturer_id' => $mfr->id,
        'name' => 'sr400',
        'display_name' => 'SR400',
        'slug' => 'sr400',
        'displacement' => 399,
    ]);
}

/**
 * 同じ人の連打を再現するため、セッションのCookieを固定して送る。
 * （テストのリクエストは既定だと毎回セッションが変わる。ブラウザはCookieを持ち回る）
 * ★ JSONのリクエストでCookieを送るには withCredentials が必要
 *   （sendBeacon は同一オリジンなので、実際のブラウザではCookieが付く）。
 */
function asSession(string $sid): void
{
    // セッションIDは英数40文字でないと（Laravel が無効と見て）作り直される
    test()->withCredentials()->withCookie((string) config('session.cookie'), sha1($sid));
}

/** @param array<string,mixed> $overrides */
function postClick(array $overrides = [], array $headers = []): Illuminate\Testing\TestResponse
{
    $model = $overrides['model'] ?? null;
    unset($overrides['model']);

    return test()->withHeaders(array_merge([
        'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15',
    ], $headers))->postJson('/api/part-click', array_merge([
        'bike_model_id' => $model?->id ?? 1,
        'zone_key' => 'engine',
        'part_key' => 'plug',
        'mall' => 'rakuten',
        'position' => 0,
    ], $overrides));
}

it('「見る」ボタンのクリックを記録する', function () {
    $model = clickModel();

    postClick(['model' => $model])->assertNoContent();

    $click = PartClick::sole();
    expect($click->bike_model_id)->toBe($model->id)
        ->and($click->zone_key)->toBe('engine')
        ->and($click->part_key)->toBe('plug')
        ->and($click->mall)->toBe('rakuten')
        ->and($click->position)->toBe(0);
});

it('個人を特定する情報は保存しない（列そのものを持たない）', function () {
    $model = clickModel();
    postClick(['model' => $model])->assertNoContent();

    $columns = array_keys(PartClick::sole()->getAttributes());

    expect($columns)->not->toContain('ip')
        ->and($columns)->not->toContain('ip_address')
        ->and($columns)->not->toContain('user_id')
        ->and($columns)->not->toContain('user_agent')
        ->and($columns)->not->toContain('session_id');
});

it('ボットのUAは記録しない', function () {
    $model = clickModel();

    postClick(['model' => $model], ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'])->assertNoContent();
    postClick(['model' => $model], ['User-Agent' => 'curl/8.4.0'])->assertNoContent();

    expect(PartClick::count())->toBe(0);
});

it('同じ人の連打は1分に1件まで', function () {
    $model = clickModel();

    asSession('rider-a');
    postClick(['model' => $model])->assertNoContent();
    postClick(['model' => $model])->assertNoContent();
    postClick(['model' => $model])->assertNoContent();

    expect(PartClick::count())->toBe(1);

    // 別の部品なら別枠で数える
    postClick(['model' => $model, 'part_key' => 'battery', 'zone_key' => 'electrical'])->assertNoContent();
    expect(PartClick::count())->toBe(2);

    // 別の人（別セッション）は同じ部品でも数える
    asSession('rider-b');
    postClick(['model' => $model])->assertNoContent();
    expect(PartClick::count())->toBe(3);
});

it('1分たてば同じ部品をまた数える', function () {
    $model = clickModel();

    asSession('rider-a');
    postClick(['model' => $model])->assertNoContent();
    postClick(['model' => $model])->assertNoContent();
    expect(PartClick::count())->toBe(1);

    $this->travel(61)->seconds();

    postClick(['model' => $model])->assertNoContent();
    expect(PartClick::count())->toBe(2);
});

it('知らない部品キー・モールは記録しない', function () {
    $model = clickModel();

    postClick(['model' => $model, 'part_key' => 'nope'])->assertNoContent();
    postClick(['model' => $model, 'mall' => 'mercari'])->assertNoContent();
    postClick(['model' => $model, 'bike_model_id' => 0])->assertNoContent();

    expect(PartClick::count())->toBe(0);
});

it('パーツマップのリンクに記録用の属性が付いている（リンク自体は外部へ直接飛ぶ）', function () {
    $model = clickModel();

    $html = $this->get(route('bikes.model_parts', ['yamaha', 'sr400']))->assertOk()->getContent();

    expect($html)->toContain('data-part-click="motohub"')
        ->and($html)->toContain('data-part-key="plug"')
        ->and($html)->toContain('sendBeacon')
        // リダイレクトを挟む作りになっていないこと（アフィリエイトのリンクを壊さない）
        ->and($html)->not->toContain('/parts/redirect');

    // 記録に失敗してもリンクは普通に開く
    // ＝ クリックを止めない（preventDefault を呼ばない）／sendBeacon は try で囲む
    $script = Str::between($html, 'a[data-part-click]', 'alpine:init');
    expect($script)->toContain('try {')
        ->and($script)->not->toContain('preventDefault')
        ->and($script)->not->toContain('return false');
});

it('90日より古い記録はまとめて消せる（既定は dry-run）', function () {
    $model = clickModel();

    PartClick::create([
        'bike_model_id' => $model->id, 'zone_key' => 'engine', 'part_key' => 'plug',
        'mall' => 'rakuten', 'position' => 1, 'created_at' => now()->subDays(100),
    ]);
    PartClick::create([
        'bike_model_id' => $model->id, 'zone_key' => 'engine', 'part_key' => 'plug',
        'mall' => 'rakuten', 'position' => 2, 'created_at' => now()->subDays(100),
    ]);
    PartClick::create([
        'bike_model_id' => $model->id, 'zone_key' => 'engine', 'part_key' => 'plug',
        'mall' => 'rakuten', 'position' => 0, 'created_at' => now()->subDay(),
    ]);

    // dry-run では消さない
    $this->artisan('parts:rollup-clicks')->assertSuccessful();
    expect(PartClick::count())->toBe(3)
        ->and(PartClickDaily::count())->toBe(0);

    $this->artisan('parts:rollup-clicks --apply')->assertSuccessful();

    expect(PartClick::count())->toBe(1)                 // 90日以内の1件だけ残る
        ->and(PartClickDaily::sole()->clicks)->toBe(2); // 古い2件はまとめへ
});
