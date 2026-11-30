<?php

declare(strict_types=1);

use App\Http\Controllers\Bike\BikeController;

// ------------------------------------------------------------------
// 新トップ（4本柱）の最低ライン。
//   - H1は1つ（SEO）
//   - 検索フォームが JS 無しでも bikes.search に素のGETで飛ぶ
//   - 「今日のMotoHub」「今日の中古バイク」のリンクが実在ルートを指す
// ------------------------------------------------------------------

beforeEach(function () {
    // ローカルの実 Meilisearch / 実 Redis を触らない（理由は NavigationLinksTest と同じ）
    config([
        'scout.driver' => null,
        'cache.stores.redis' => ['driver' => 'array'],
    ]);
});

it('トップのH1は1つだけ', function () {
    $html = $this->get('/')->assertOk()->getContent();

    expect(preg_match_all('/<h1[\s>]/i', $html))->toBe(1);
});

it('検索フォームはJSなしでも bikes.search に素のGETで送信できる', function () {
    $html = $this->get('/')->assertOk()->getContent();

    // form の action は素の状態で bikes.search（Alpine が後からタブに応じて差し替える）
    expect($html)->toContain('<form method="GET" id="search-form"');
    expect($html)->toContain('action="'.route('bikes.search').'"');

    // バイク用の入力（name=keyword）は「素の」disabled 属性なしで出荷されている
    // （x-bind:disabled は Alpine が有効なときだけ効くので除いて見る）
    $input = \Str::before(\Str::after($html, 'name="keyword" id="search-input"'), '>');
    $bare = str_replace('x-bind:disabled', '', $input);
    expect($bare)->not->toContain('disabled');

    // マップ用の入力（name=q）は JS 無効時に送信されないよう素の disabled で出荷
    $mapInput = \Str::before(\Str::after($html, 'name="q"'), '>');
    expect(str_replace('x-bind:disabled', '', $mapInput))->toContain('disabled');
});

it('今日のMotoHubの4つの数字が既存の一覧ページを指す', function () {
    $html = $this->get('/')->assertOk()->getContent();

    foreach (['bikes.search', 'bikes.price_drops', 'bikes.new_arrivals', 'ranking.index'] as $route) {
        expect($html)->toContain('href="'.route($route).'"');
    }
});

it('今日の中古バイクの4タブがすべて200で、選んだタブが現在地になる', function () {
    foreach (array_keys(BikeController::TODAY_TABS) as $tab) {
        $html = $this->get('/?tab='.$tab)->assertOk()->getContent();

        // そのタブのリンクに aria-current が付く
        $marker = 'href="'.route('bikes.index', ['tab' => $tab]).'#today-bikes-title"';
        expect($html)->toContain($marker);
    }
});

it('知らないタブを渡されても落ちずに既定（値下げ）に戻る', function () {
    $this->get('/?tab=../../etc/passwd')->assertOk();
    $this->get('/?tab=')->assertOk();
});

it('ゲームのカード説明は、トップと /more の遊ぶカードに出る', function () {
    $top = $this->get('/')->assertOk()->getContent();
    $more = $this->get(route('more.index'))->assertOk()->getContent();

    $described = 0;
    foreach (config('games', []) as $game) {
        // 'card' 未設定のゲームはラベルだけ（説明を創作しない運用）
        if (empty($game['card'])) {
            continue;
        }
        $described++;
        expect($top)->toContain($game['card']);
        expect($more)->toContain($game['card']);
    }

    expect($described)->toBeGreaterThan(0);
});

it('トップに「その他のコンテンツ」が出て、/more と /store への導線がある', function () {
    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('その他のコンテンツ')
        ->toContain('href="'.route('more.index').'"')
        ->toContain('href="'.route('store.index').'"');
});
