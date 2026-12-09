<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

/*
 * bike-model:fill-display-names（display_name の穴埋め）。
 *
 * ★ Claude API には触らない（Http::fake で応答を差し替える）。
 * ★ 見張ること:
 *     1. --dry-run / --execute のどちらも無ければ何もしない
 *     2. dry-run は1行も書かない
 *     3. --execute は display_name だけ更新し、name / slug は変えない
 *     4. AIが別の名前に書き換えてきたら採用しない（勝手な改名を防ぐ）
 *     5. 対象は「display_name が空」かつ「name に英字を含む」車種だけ
 *     6. --min-listings で掲載台数の下限を切れる
 */

uses(RefreshDatabase::class);

/**
 * Anthropic API の応答を差し替える（id => 表記）。
 *
 * ★ Http::fake() は呼ぶたびにスタブが積み重なり、同じURLに複数当てはまると
 *   「先に登録した方」が使われる。1つのテストの中で応答を切り替えたいので、
 *   毎回ファクトリを入れ替えてスタブを捨ててから登録する。
 */
function fakeDisplayNameApi(array $map): void
{
    Http::swap(new \Illuminate\Http\Client\Factory);

    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => json_encode($map, JSON_UNESCAPED_UNICODE)]],
        ]),
    ]);
}

function fillModel(array $overrides = []): BikeModel
{
    $mfr = Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);

    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => $mfr->id,
        'name' => 'ct125ハンターカブ',
        'display_name' => null,
        'slug' => 'ct125-'.bin2hex(random_bytes(3)),
    ], $overrides));
}

afterEach(function () {
    foreach (glob(storage_path('logs/display-names-test-*.tsv')) ?: [] as $f) {
        @unlink($f);
    }
});

it('--dry-run も --execute も無ければ何もしない', function () {
    fillModel();

    $this->artisan('bike-model:fill-display-names')
        ->expectsOutputToContain('--dry-run または --execute')
        ->assertFailed();

    Http::assertNothingSent();
});

it('dry-run は display_name を書き換えない', function () {
    $model = fillModel();
    fakeDisplayNameApi([(string) $model->id => 'CT125ハンターカブ']);

    $this->artisan('bike-model:fill-display-names --dry-run --out='.storage_path('logs/display-names-test-dry.tsv'))
        ->assertSuccessful();

    expect($model->refresh()->display_name)->toBeNull();

    // 一覧には生成案が出る
    $tsv = (string) file_get_contents(storage_path('logs/display-names-test-dry.tsv'));
    expect($tsv)->toContain('CT125ハンターカブ')
        ->toContain('OK');
});

it('--execute は display_name だけを更新し、name と slug は変えない', function () {
    $model = fillModel();
    $beforeName = $model->name;
    $beforeSlug = $model->slug;

    fakeDisplayNameApi([(string) $model->id => 'CT125ハンターカブ']);

    $this->artisan('bike-model:fill-display-names --execute --out='.storage_path('logs/display-names-test-exec.tsv'))
        ->assertSuccessful();

    $model->refresh();

    expect($model->display_name)->toBe('CT125ハンターカブ')
        ->and($model->display_label)->toBe('CT125ハンターカブ')
        // ★ URLと検索の元は変わらない
        ->and($model->name)->toBe($beforeName)
        ->and($model->slug)->toBe($beforeSlug);
});

it('別の名前に書き換えられていたら採用しない', function () {
    $model = fillModel(['name' => 'cb400スーパーフォア']);

    // 英訳・付け足し・改名はすべて採用しない
    foreach ([
        'CB400 Super Four',            // 英訳（日本語が消えている）
        'ホンダ CB400スーパーフォア',  // メーカー名の付け足し
        'CB1300スーパーフォア',        // 別の車種
        'null',                        // AIが判断できず
    ] as $bad) {
        fakeDisplayNameApi([(string) $model->id => $bad]);

        $this->artisan('bike-model:fill-display-names --execute --out='.storage_path('logs/display-names-test-bad.tsv'))
            ->assertSuccessful();

        expect($model->refresh()->display_name)->toBeNull('「'.$bad.'」は採用してはいけない');
    }

    // 大文字小文字・区切りだけの違いは採用する
    fakeDisplayNameApi([(string) $model->id => 'CB400スーパーフォア']);
    $this->artisan('bike-model:fill-display-names --execute --out='.storage_path('logs/display-names-test-ok.tsv'))
        ->assertSuccessful();

    expect($model->refresh()->display_name)->toBe('CB400スーパーフォア');
});

it('対象は display_name が空で英字を含む車種だけ', function () {
    $target = fillModel(['name' => 'sr400', 'display_name' => null]);
    $hasDisplay = fillModel(['name' => 'xjr400', 'display_name' => 'XJR400']);
    $japaneseOnly = fillModel(['name' => 'ゼファー', 'display_name' => null]);

    fakeDisplayNameApi([
        (string) $target->id => 'SR400',
        (string) $hasDisplay->id => 'XJR400R',
        (string) $japaneseOnly->id => 'ゼファー',
    ]);

    $this->artisan('bike-model:fill-display-names --execute --out='.storage_path('logs/display-names-test-scope.tsv'))
        ->assertSuccessful();

    expect($target->refresh()->display_name)->toBe('SR400')
        // 既に表記がある車種は触らない
        ->and($hasDisplay->refresh()->display_name)->toBe('XJR400')
        // 英字を含まない車種は対象外
        ->and($japaneseOnly->refresh()->display_name)->toBeNull();
});

it('--from-tsv は確認済みの一覧をそのまま適用する（AIを呼ばない）', function () {
    $ok = fillModel(['name' => 'sr400', 'slug' => 'sr400-'.bin2hex(random_bytes(3))]);
    $ng = fillModel(['name' => 'xjr400', 'slug' => 'xjr400-'.bin2hex(random_bytes(3))]);

    $tsv = storage_path('logs/display-names-test-apply.tsv');
    file_put_contents($tsv, implode("\n", [
        '# 確認済みの一覧',
        '# name / slug は変更していない',
        implode("\t", ['ID', 'メーカー', 'いまのname', '生成案', '掲載台数', '判定']),
        implode("\t", [$ok->id, 'ホンダ', 'sr400', 'SR400', '0', 'OK']),
        // 判定がOKでない行は適用しない
        implode("\t", [$ng->id, 'ホンダ', 'xjr400', 'XJR400R', '0', '別の名前になっている（採用しない）']),
    ])."\n");

    Http::preventStrayRequests();   // AIを呼んだら失敗する

    $this->artisan('bike-model:fill-display-names --execute --from-tsv='.$tsv)
        ->expectsOutputToContain('TSVから適用')
        ->assertSuccessful();

    expect($ok->refresh()->display_name)->toBe('SR400')
        ->and($ng->refresh()->display_name)->toBeNull();

    Http::assertNothingSent();
});

it('--from-tsv は、TSVとDBが食い違う行を適用しない', function () {
    $model = fillModel(['name' => 'sr400', 'slug' => 'sr400-'.bin2hex(random_bytes(3))]);

    $tsv = storage_path('logs/display-names-test-stale.tsv');
    file_put_contents($tsv, implode("\n", [
        implode("\t", ['ID', 'メーカー', 'いまのname', '生成案', '掲載台数', '判定']),
        // TSVを作ったあとに name が変わった場合（取り違え防止）
        implode("\t", [$model->id, 'ホンダ', 'sr400-old', 'SR400', '0', 'OK']),
        // AIの答えを手で別名に書き換えた場合
        implode("\t", [$model->id, 'ホンダ', 'sr400', 'CB400スーパーフォア', '0', 'OK']),
    ])."\n");

    Http::preventStrayRequests();

    $this->artisan('bike-model:fill-display-names --execute --from-tsv='.$tsv)->assertSuccessful();

    expect($model->refresh()->display_name)->toBeNull();
});

it('--min-listings で掲載台数の下限を切れる', function () {
    $many = fillModel(['name' => 'cb400sf-many', 'slug' => 'many-'.bin2hex(random_bytes(3))]);
    $few = fillModel(['name' => 'cb400sf-few', 'slug' => 'few-'.bin2hex(random_bytes(3))]);

    // 掲載を2台だけ付ける（Site は name が unique なので一意に作る）
    $site = new \App\Models\Site;
    $site->forceFill(['name' => 'テストサイト '.uniqid()])->save();

    foreach (range(1, 2) as $i) {
        \App\Models\Listing::forceCreate([
            'bike_model_id' => $many->id,
            'site_id' => $site->id,
            'source_url' => 'https://example.test/'.bin2hex(random_bytes(4)),
            'title' => 'テスト出品'.$i,
            'total_price' => 500000,
            'condition' => '中古車',
            'is_sold_out' => false,
        ]);
    }

    fakeDisplayNameApi([
        (string) $many->id => 'CB400SF-Many',
        (string) $few->id => 'CB400SF-Few',
    ]);

    $this->artisan('bike-model:fill-display-names --execute --min-listings=2 --out='.storage_path('logs/display-names-test-min.tsv'))
        ->assertSuccessful();

    expect($many->refresh()->display_name)->toBe('CB400SF-Many')
        ->and($few->refresh()->display_name)->toBeNull();
});
