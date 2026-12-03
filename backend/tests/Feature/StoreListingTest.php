<?php

declare(strict_types=1);

use App\Models\BlogPost;
use App\Models\User;

/** テスト用の画像を backend/public 配下に置く（後片付けは afterEach）。 */
function putStoreImage(string $relativePath): void
{
    $full = public_path($relativePath);
    if (! is_dir(dirname($full))) {
        mkdir(dirname($full), 0775, true);
    }
    file_put_contents($full, 'dummy');
}

afterEach(function () {
    // テストで作った public/images/store/__test__ を消す（リポジトリを汚さない）
    $dir = public_path('images/store/__test__');
    if (is_dir($dir)) {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
});

// ------------------------------------------------------------------
// ストア（/store・/store/{slug}）。商品は config/store.php が唯一の正。
// 決済もカートも無く、購入は外部モール（ヤフオク／メルカリ）で行う。
// ------------------------------------------------------------------

/** @param array<string,mixed> $overrides */
function storeItem(array $overrides = []): array
{
    return array_merge([
        'slug' => 'gt750-carb-01',
        'title' => 'スズキ GT750 純正ミクニ 3連キャブ',
        'subtitle' => '分解清掃・ガスケット新品',
        'status' => 'on_sale',
        'price_label' => '29,800円〜',
        'images' => [],
        'summary' => '3連のまま分解し、つけ置き洗浄しました。',
        'work_done' => ['3連のまま分解し、つけ置き洗浄'],
        'notes' => ['同調は取っていません'],
        'bike_model_slug' => null,
        'blog_slugs' => [],
        'links' => ['yahoo' => null, 'mercari' => null],
        'listed_at' => '2026-12-03',
        'sold_at' => null,
    ], $overrides);
}

/** @param array<int,array<string,mixed>> $items */
function setStoreItems(array $items): void
{
    config(['store.items' => $items]);
}

it('一覧は商品が0件なら「出品中の商品はありません」を出す', function () {
    setStoreItems([]);

    $this->get(route('store.index'))
        ->assertOk()
        ->assertSee('現在、出品中の商品はありません')
        ->assertSee(route('blog.index'), false);
});

it('一覧は販売中を先に、SOLDを後ろに並べる', function () {
    setStoreItems([
        storeItem(['slug' => 'sold-one', 'title' => '売れた部品', 'status' => 'sold', 'sold_at' => '2026-12-01']),
        storeItem(['slug' => 'on-sale-one', 'title' => '販売中の部品']),
    ]);

    $html = $this->get(route('store.index'))->assertOk()->getContent();

    expect(mb_strpos($html, '販売中の部品'))->toBeLessThan(mb_strpos($html, '売れた部品'));
});

it('links が null のモールのボタンは出さない', function () {
    setStoreItems([storeItem()]);

    $this->get(route('store.show', 'gt750-carb-01'))
        ->assertOk()
        ->assertDontSee('ヤフオクで見る')
        ->assertDontSee('メルカリで見る');
});

it('links があるモールだけボタンを出し、rel に noopener sponsored を付ける', function () {
    setStoreItems([storeItem([
        'links' => ['yahoo' => 'https://page.auctions.yahoo.co.jp/jp/auction/x000000000', 'mercari' => null],
    ])]);

    $res = $this->get(route('store.show', 'gt750-carb-01'))->assertOk();

    $res->assertSee('ヤフオクで見る')
        ->assertDontSee('メルカリで見る')
        ->assertSee('rel="noopener sponsored"', false)
        ->assertSee('target="_blank"', false)
        ->assertSee('https://page.auctions.yahoo.co.jp/jp/auction/x000000000', false);
});

it('SOLD はボタンが消え、noindex になる', function () {
    setStoreItems([storeItem([
        'status' => 'sold',
        'sold_at' => '2026-12-02',
        'links' => ['yahoo' => 'https://page.auctions.yahoo.co.jp/jp/auction/x000000000', 'mercari' => null],
    ])]);

    $res = $this->get(route('store.show', 'gt750-carb-01'))->assertOk();

    $res->assertDontSee('ヤフオクで見る')
        ->assertSee('この商品は販売を終了しました')
        ->assertSee('name="robots" content="noindex', false);
});

it('販売中の詳細は noindex にしない', function () {
    setStoreItems([storeItem()]);

    $this->get(route('store.show', 'gt750-carb-01'))
        ->assertOk()
        ->assertDontSee('name="robots" content="noindex', false);
});

it('詳細に Product の構造化データを入れない（誤った価格を出さないため）', function () {
    setStoreItems([storeItem()]);

    $html = $this->get(route('store.show', 'gt750-carb-01'))->assertOk()->getContent();

    expect($html)->not->toContain('"Product"')
        ->and($html)->not->toContain('"offers"');
});

it('作業内容と注意事項を出す', function () {
    setStoreItems([storeItem([
        'work_done' => ['フロートのピンホールをはんだで修理'],
        'notes' => ['車体への取り付け・エンジン始動での確認はしていません'],
    ])]);

    $this->get(route('store.show', 'gt750-carb-01'))
        ->assertOk()
        ->assertSee('フロートのピンホールをはんだで修理')
        ->assertSee('車体への取り付け・エンジン始動での確認はしていません')
        ->assertSee('購入・お支払い・発送は各モールの取引ルールに従います');
});

it('この部品の作業記録は公開記事だけを出す', function () {
    $author = User::factory()->create();
    BlogPost::create([
        'author_id' => $author->id, 'title' => '公開した記録', 'slug' => 'published-note',
        'body' => '本文', 'status' => 'published', 'published_at' => now()->subDay(),
    ]);
    BlogPost::create([
        'author_id' => $author->id, 'title' => '下書きの記録', 'slug' => 'draft-note',
        'body' => '本文', 'status' => 'draft',
    ]);

    setStoreItems([storeItem(['blog_slugs' => ['published-note', 'draft-note']])]);

    $this->get(route('store.show', 'gt750-carb-01'))
        ->assertOk()
        ->assertSee('公開した記録')
        ->assertDontSee('下書きの記録');
});

it('config に書いた画像でも実ファイルが無ければ出さず、プレースホルダにする', function () {
    setStoreItems([storeItem(['images' => ['images/store/__test__/missing.jpg']])]);

    $this->get(route('store.show', 'gt750-carb-01'))
        ->assertOk()
        ->assertSee('写真を準備中')
        ->assertDontSee('images/store/__test__/missing.jpg');
});

it('public 配下に実ファイルがある画像は asset() で出す', function () {
    putStoreImage('images/store/__test__/01.jpg');
    setStoreItems([storeItem(['images' => ['images/store/__test__/01.jpg']])]);

    $this->get(route('store.show', 'gt750-carb-01'))
        ->assertOk()
        ->assertSee(asset('images/store/__test__/01.jpg'), false)
        ->assertDontSee('写真を準備中');
});

it('先頭スラッシュ付きで書かれていても public 配下として解決する', function () {
    putStoreImage('images/store/__test__/01.jpg');
    setStoreItems([storeItem(['images' => ['/images/store/__test__/01.jpg']])]);

    $this->get(route('store.show', 'gt750-carb-01'))
        ->assertOk()
        ->assertSee(asset('images/store/__test__/01.jpg'), false);
});

it('存在しない slug は404', function () {
    setStoreItems([storeItem()]);

    $this->get('/store/no-such-item')->assertNotFound();
});

it('販売中が0件ならナビの「準備中」バッジが残る', function () {
    setStoreItems([storeItem(['status' => 'sold'])]);

    $this->get('/')
        ->assertOk()
        ->assertSee('準備中')
        ->assertSee('COMING SOON');
});

it('販売中が1件でもあればナビの「準備中」バッジが消える', function () {
    setStoreItems([storeItem()]);

    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->not->toContain('COMING SOON');
    // ストアの柱自体は残る
    expect($html)->toContain(route('store.index'));
});

it('一覧は出品が無いあいだ noindex、出品があれば index', function () {
    setStoreItems([]);
    $this->get(route('store.index'))->assertOk()->assertSee('name="robots" content="noindex', false);

    setStoreItems([storeItem()]);
    $this->get(route('store.index'))->assertOk()->assertDontSee('name="robots" content="noindex', false);
});
