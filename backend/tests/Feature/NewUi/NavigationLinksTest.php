<?php

declare(strict_types=1);

use App\Models\BlogPost;
use App\Models\BlogTag;
use App\Models\User;

// ------------------------------------------------------------------
// 新UI（4本柱）のナビゲーション。
//
// ねらいは「リンクの取りこぼしを検知する」こと。config/nav.php と config/games.php に
// 書いたルートが全て引けて、かつ実際に開けることを確認する。
// ------------------------------------------------------------------

/** ログインが要るルート。ゲストでは 302（ログインへ）になるのが正しい */
const AUTH_ONLY_ROUTES = [
    'mybikes.index',
];

beforeEach(function () {
    // ★ ローカルの実 Meilisearch / 実 Redis を触らせない。
    //   bikes.search などは Scout 経由なので、ドライバを外さないとローカルの本物の
    //   インデックスを引いてメモリを食い潰す（実際に memory_limit 256M で落ちた）。
    //   ここで見たいのは「全リンクが引けて200か」なので、検索結果は空で足りる。
    config([
        'scout.driver' => null,
        'cache.stores.redis' => ['driver' => 'array'],
    ]);
});

/** @return array<int, array{route: string, params: array}> */
function navOtherItems(): array
{
    $items = [];
    foreach (config('nav.other', []) as $group) {
        foreach ($group['items'] as $item) {
            $items[] = ['route' => $item['route'], 'params' => $item['params'] ?? []];
        }
    }

    return $items;
}

it('その他の全リンクがルート解決でき、ゲストでも開ける', function () {
    $items = navOtherItems();
    expect($items)->not->toBeEmpty();

    foreach ($items as $item) {
        $url = route($item['route'], $item['params']);

        $response = $this->get($url);

        $expected = in_array($item['route'], AUTH_ONLY_ROUTES, true) ? [302] : [200];
        expect($response->getStatusCode())
            ->toBeIn($expected, "{$item['route']} ({$url}) が想定外のステータスを返した");
    }
});

it('4本柱のリンクとカード内のサブリンクが全て開ける', function () {
    $pillars = config('nav.pillars', []);
    expect($pillars)->toHaveCount(4);

    foreach ($pillars as $pillar) {
        $this->get(route($pillar['route']))->assertStatus(200);

        foreach ($pillar['links'] as $link) {
            $url = route($link['route'], $link['params'] ?? []);
            expect($this->get($url)->getStatusCode())
                ->toBe(200, "{$link['route']} ({$url}) が200を返さない");
        }
    }
});

it('ステップ0で洗い出した既存リンクが、柱・その他・フッターのどこかに必ず残っている', function () {
    // 旧ヘッダー／旧スマホメニュー／旧下部ナビ／旧トップにあった遷移先。
    // 新UIで「どこからも辿れない」ものが出ていないかを見る回帰テスト。
    $legacyRoutes = [
        // 旧ヘッダー・旧スマホメニュー
        'ai-search', 'shindan.index', 'ranking.index', 'news.index', 'riders.map',
        'shops.area.index', 'blog.index', 'market', 'bikes.trends',
        'bikes.region_price_index', 'sell.index', 'bikes.reviews_index', 'hoken',
        'theft', 'pages.widget', 'parts.index', 'trouble.index', 'bikes.identify',
        'garage.public.index', 'ar.index', 'touring.index', 'license.index', 'data',
        'wishlist', 'mybikes.index',
        // 旧トップにしか無かったもの（内部リンクの喪失を防ぐ）
        'bikes.discontinued', 'features.index', 'bikes.overseas', 'bikes.bargains',
        'bikes.models', 'bikes.prefectures', 'shops.search',
        // 旧フッター
        'license.schools.index', 'bikes.tire_size.index', 'bikes.model_compare_hub',
    ];

    // 柱・柱のサブリンク・その他 に入っているルート名を集める
    $covered = [];
    foreach (config('nav.pillars', []) as $pillar) {
        $covered[] = $pillar['route'];
        foreach ($pillar['links'] as $link) {
            $covered[] = $link['route'];
        }
    }
    foreach (navOtherItems() as $item) {
        $covered[] = $item['route'];
    }

    // フッターは実レンダリング結果のURLで確認する（config化していないため）
    $footerHtml = $this->get('/')->getContent();

    foreach ($legacyRoutes as $routeName) {
        $inNav = in_array($routeName, $covered, true);
        $inFooter = str_contains($footerHtml, route($routeName));

        expect($inNav || $inFooter)->toBeTrue(
            "{$routeName} が柱・その他・フッターのどこからも辿れない"
        );
    }
});

it('ヘッダーとスマホ下部ナビが /more と /store を指している', function () {
    $html = $this->get('/')->getContent();

    expect($html)->toContain(route('more.index'))
        ->toContain(route('store.index'));
});

it('その他のリンクはゲームの紹介ページを指し、ゲーム本体(/play)は出さない', function () {
    // 「遊ぶ」グループは config/nav.php には書かず、components/other-menu.blade.php が
    // config/games.php から組み立てる。よって描画結果で確認する。
    $html = $this->get(route('more.index'))->assertOk()->getContent();

    foreach (config('games', []) as $game) {
        expect($html)->toContain('href="'.route($game['intro_route']).'"');
        expect($html)->not->toContain(route($game['play_route']));
    }
});

it('ログインしていれば愛車ガレージも開ける', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('mybikes.index'))->assertStatus(200);
});

it('作業記録の記事が0件なら、セクションごと出ない', function () {
    // 薄いセクションを出さない。記事が無ければ見出し・CTAごと消える
    $this->get('/')
        ->assertStatus(200)
        ->assertDontSee('作業記録をすべて見る');
});

// ★ 記事あり／なしを1つのテストに混ぜないこと。
//   トップの作業記録は Cache::remember('top:worklog:v1') で30分キャッシュするため、
//   同じテスト内で「0件→作成→再アクセス」をやると空の結果を引き続ける。
it('作業記録のチップは、実在するタグのぶんだけ出る', function () {
    $worklogTag = BlogTag::create(['name' => '作業記録', 'slug' => config('worklog.tag')]);
    $chip = BlogTag::create(['name' => 'キャブOH', 'slug' => config('worklog.chips.0.tag')]);

    $post = BlogPost::create([
        'author_id' => User::factory()->create()->id,
        'title' => 'GT750 キャブOH 第1回 分解編',
        'slug' => 'gt750-carb-oh-1',
        'body' => '本文',
        'status' => 'published',
        'published_at' => now()->subDay(),
    ]);
    $post->tags()->attach([$worklogTag->id, $chip->id]);

    $response = $this->get('/');

    $response->assertStatus(200);
    $response->assertSee('作業記録をすべて見る');
    $response->assertSee('GT750 キャブOH 第1回 分解編');
    // 実在するチップ（キャブOH）は出て、作っていないチップ（部品取り）は出ない
    $response->assertSee(route('blog.tag', ['slug' => $chip->slug]));
    $response->assertDontSee(route('blog.tag', ['slug' => config('worklog.chips.1.tag')]));
});
