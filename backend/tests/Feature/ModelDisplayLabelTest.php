<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * 車種名の表示（2026-12-09）。
 *
 * 【背景】
 *   bike_models.name は正規化・検索・slug生成に使う列で、小文字で入っている
 *   （例「sr400」「ninja 400」「cb400スーパーフォア」）。表示にそのまま使うと小文字で出る。
 *   表記用は display_name で、入っていればそれを出す。
 *   /sell のフォームの車種候補が name をそのまま返していたのが発覚点（models-light）。
 *
 * 【見張ること】
 *   1. BikeModel::display_label が display_name → name の順で返す
 *   2. models-light が表示名を返す（キー名は name のまま・並び順は name 順）
 *   3. 検索・URLパラメータに使う name は変えない（data-search / route のクエリ）
 *   4. 画面（例: /news/model/{id}）に表示名が出る
 */

uses(RefreshDatabase::class);

function labelModel(array $overrides = []): BikeModel
{
    $mfr = Manufacturer::where('slug', 'yamaha')->first()
        ?? Manufacturer::forceCreate(['name' => 'ヤマハ', 'slug' => 'yamaha']);

    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => $mfr->id,
        'name' => 'sr400',
        'display_name' => 'SR400',
        'slug' => 'sr400-'.bin2hex(random_bytes(3)),
        'displacement' => 399,
    ], $overrides));
}

it('display_label は display_name → name の順で返す', function () {
    expect(labelModel()->display_label)->toBe('SR400');

    // display_name が空・null・空白だけのときは name
    expect(labelModel(['name' => 'cb400スーパーフォア', 'display_name' => null])->display_label)
        ->toBe('cb400スーパーフォア')
        ->and(labelModel(['name' => 'zephyr 400', 'display_name' => ''])->display_label)
        ->toBe('zephyr 400')
        ->and(labelModel(['name' => 'ninja 400', 'display_name' => '   '])->display_label)
        ->toBe('ninja 400');
});

it('display_label は name 列を書き換えない（検索・slugの元は小文字のまま）', function () {
    $model = labelModel();

    expect($model->name)->toBe('sr400')
        ->and($model->display_label)->toBe('SR400')
        // slug も変わらない（URLは slug から作る）
        ->and($model->slug)->toStartWith('sr400-');
});

it('models-light は表示名を返す（キー名は name のまま）', function () {
    $model = labelModel();
    $noDisplay = labelModel(['name' => 'xjr400r', 'display_name' => null]);

    $res = $this->getJson('/api/manufacturers/'.$model->manufacturer_id.'/models-light')->assertOk();

    $rows = collect($res->json())->keyBy('id');

    expect($rows[$model->id]['name'])->toBe('SR400')           // display_name がある
        ->and($rows[$noDisplay->id]['name'])->toBe('xjr400r')  // 無ければ name
        // 返すのは id と name だけ（display_name の生値は返さない）
        ->and(array_keys($rows[$model->id]))->toBe(['id', 'name']);
});

it('models-light の並び順は name（小文字の正規化名）の順', function () {
    $mfr = Manufacturer::forceCreate(['name' => 'テスト', 'slug' => 'test-'.bin2hex(random_bytes(3))]);

    foreach ([['b-second', 'ZZZ'], ['a-first', 'AAA'], ['c-third', 'MMM']] as [$name, $display]) {
        BikeModel::forceCreate([
            'manufacturer_id' => $mfr->id, 'name' => $name, 'display_name' => $display,
            'slug' => $name.'-'.bin2hex(random_bytes(3)),
        ]);
    }

    $names = collect($this->getJson('/api/manufacturers/'.$mfr->id.'/models-light')->assertOk()->json())
        ->pluck('name')->all();

    // 表示名（ZZZ/AAA/MMM）ではなく name 順（a-first, b-second, c-third）
    expect($names)->toBe(['AAA', 'ZZZ', 'MMM']);
});

it('検索の絞り込みに使う値は name のまま（表示だけ display_label にする）', function () {
    $blade = (string) file_get_contents(resource_path('views/bikes/search.blade.php'));

    expect($blade)->toContain('data-label="{{ $model->display_label }}"')
        ->toContain('data-search="{{ $model->name }}"');
});

it('URLのクエリに車種名を載せる箇所は name のまま', function () {
    // サイトマップの検索URL・パーツ検索・在庫検索のクエリは name（正規化名）を使う。
    // 表示名に変えると、既存のURLと検索の当たり方が変わってしまう。
    $sitemap = (string) file_get_contents(resource_path('views/sitemap.blade.php'));
    $ranking = (string) file_get_contents(resource_path('views/ranking/model.blade.php'));

    expect($sitemap)->toContain("route('bikes.search', ['keyword' => \$model->name])")
        ->and($ranking)->toContain("'model' => \$bikeModel->name")
        ->and($ranking)->toContain("'bike' => \$bikeModel->name");
});

it('画面に表示名が出る（車種別ニュースページ）', function () {
    $model = labelModel(['name' => 'ninja 400', 'display_name' => 'NINJA 400']);

    $html = $this->get('/news/model/'.$model->id)->assertOk()->getContent();

    // 見出し・タイトルは表示名
    preg_match('#<h1[^>]*>(.*?)</h1>#s', $html, $h1);
    preg_match('#<title>(.*?)</title>#s', $html, $title);

    expect(trim(strip_tags($h1[1] ?? '')))->toContain('NINJA 400')
        ->and($title[1] ?? '')->toContain('NINJA 400');

    // 本文（タグを除いた文字）に小文字の名前は出ない。
    // ★ 属性やURLのクエリには name（小文字）が残る＝そこは検索用なので変えない。
    expect(strip_tags($html))->not->toContain('ninja 400');
});
