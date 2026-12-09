<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\BlogPost;
use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Models\User;

// ------------------------------------------------------------------
// 車種のパーツページ（/bikes/{メーカー}/{車種}/parts）。
// 出すのは verified 行だけ。0件なら404（中身の無いページを公開しない）。
// ------------------------------------------------------------------

function partsModel(): BikeModel
{
    // Manufacturer は name が fillable ではないため forceCreate（既存テストと同じ作法）
    $mfr = Manufacturer::where('slug', 'suzuki')->first()
        ?? Manufacturer::forceCreate(['name' => 'スズキ', 'slug' => 'suzuki']);

    return BikeModel::create([
        'manufacturer_id' => $mfr->id,
        'name' => 'gt750',
        'display_name' => 'GT750',
        'slug' => 'gt750',
        'displacement' => 738,
        'is_discontinued' => true,
    ]);
}

/** @param array<string,mixed> $attrs */
function partRow(BikeModel $model, array $attrs = []): ModelPart
{
    static $seq = 0;
    $seq++;

    return ModelPart::create(array_merge([
        'bike_model_id' => $model->id,
        'system' => 'carburetor',
        'name_ja' => 'フロートバルブ',
        'maker' => 'スズキ',
        'kind' => 'oem',
        'part_number' => '13370-3101'.$seq,
        'part_number_normalized' => ModelPart::normalizePartNumber('13370-3101'.$seq),
        'quantity' => 3,
        'verified_at' => '2026-11-30',
    ], $attrs));
}

// ★ 2026-12-03 変更：パーツマップ（側面図＋検索リンク）を載せたので、確認済みの部品が無くても
//   ページ自体は出す。ただし「適合」が1件も無いページは noindex にして量産を防ぐ。
it('verified の部品が無くてもページは出る。ただし noindex', function () {
    $model = partsModel();
    partRow($model, ['verified_at' => null]); // 未確認の行しか無い

    $this->get(route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]))
        ->assertOk()
        ->assertSee('name="robots" content="noindex', false);
});

it('verified の部品があれば200で、品番と部品名が出る', function () {
    $model = partsModel();
    partRow($model, ['name_ja' => 'フロートバルブ', 'part_number' => '13370-31010', 'part_number_normalized' => '1337031010']);

    $res = $this->get(route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]))->assertOk();

    $res->assertSee('GT750')
        ->assertSee('フロートバルブ')
        ->assertSee('13370-31010')
        ->assertSee('キャブレター')           // config/parts_systems.php のラベル
        ->assertSee('購入前に商品ページの適合表もご確認ください');

    // 価格・在庫はDBに持たない。導線は品番での価格比較ページ（HTML・内部リンク）。
    // ★ parts.search は JSON API なのでリンクしない
    // ★ 品番は keyword ではなく partnum で送る（比較ページ側で当日スナップショットが効き、
    //   品番バッジ・純正の絞り込みも使える）。振り分けは App\Support\PartNumber::compareParams
    $res->assertSee(e(route('parts.compare', ['partnum' => '13370-31010', 'ref' => 'model-parts'])), false);
});

it('未確認（verified_at が空）の行はページに出さない', function () {
    $model = partsModel();
    partRow($model, ['name_ja' => '確認済みの部品']);
    partRow($model, ['name_ja' => 'まだ確認していない部品', 'verified_at' => null]);

    $this->get(route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]))
        ->assertOk()
        ->assertSee('確認済みの部品')
        ->assertDontSee('まだ確認していない部品');
});

it('作業記録（公開記事）が紐付いていればリンクを出す', function () {
    $model = partsModel();
    $post = BlogPost::create([
        'author_id' => User::factory()->create()->id,
        'title' => 'GT750 キャブOH 分解編',
        'slug' => 'gt750-carb-oh-1',
        'body' => '本文',
        'status' => 'published',
        'published_at' => now()->subDay(),
    ]);
    partRow($model, ['blog_post_id' => $post->id]);

    $this->get(route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]))
        ->assertOk()
        ->assertSee('この部品を使った作業記録')
        ->assertSee(route('blog.show', $post->slug), false);
});

it('下書きの作業記録は紐付いていてもリンクを出さない', function () {
    $model = partsModel();
    $post = BlogPost::create([
        'author_id' => User::factory()->create()->id,
        'title' => '下書きの記録',
        'slug' => 'draft-note',
        'body' => '本文',
        'status' => 'draft',
    ]);
    partRow($model, ['blog_post_id' => $post->id]);

    $this->get(route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]))
        ->assertOk()
        ->assertDontSee('この部品を使った作業記録');
});

it('存在しない車種は404', function () {
    partsModel();

    $this->get('/bikes/suzuki/not-exist/parts')->assertNotFound();
});

it('車種詳細のURLを壊していない（2セグメントのルートが生きている）', function () {
    $model = partsModel();

    // /bikes/{メーカー}/{車種} が /parts 追加の影響を受けていないこと
    expect(route('bikes.model_detail', [$model->manufacturer->slug, $model->slug]))
        ->toContain('/bikes/suzuki/gt750')
        ->not->toContain('/parts');
});
