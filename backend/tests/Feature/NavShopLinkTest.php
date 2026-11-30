<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// ★ 新UI（4本柱）で「ショップを探す」はマップの柱に入った。
//   ヘッダーは柱のラベル（マップ）だけを出し、「ショップを探す」はトップの柱カード・
//   /more・トップ最下部「その他のコンテンツ」から辿る形に変わっている。
//   見ているもの（どのページからもショップ一覧に行けること）は変えていない。
//   旧ドロップダウン（absolute left-0 top-full / hidden md:flex relative）はヘッダーの
//   作り替えで無くなったため、その配置テストは削除した。

it('shows a ショップを探す link pointing to /shops/area from the home page and /more', function () {
    $res = $this->get('/')->assertOk();

    // ラベルが存在し、/shops/area を指す（トップ：マップの柱カード＋その他のコンテンツ）
    $res->assertSee('ショップを探す');
    $res->assertSee('href="'.route('shops.area.index').'"', false);

    // スマホの「その他」（/more）にも入っている
    $more = $this->get(route('more.index'))->assertOk();
    $more->assertSee('ショップを探す');
    $more->assertSee('href="'.route('shops.area.index').'"', false);
});

it('keeps the shop name-search entry point reachable from the home page', function () {
    // 旧トップにあった店名検索（/shops/search）の導線。新UIでは「その他」に収容している
    $this->get('/')
        ->assertOk()
        ->assertSee('href="'.route('shops.search').'"', false);
});

it('renders shop area/repair pages 200 with the nav present', function () {
    $this->get(route('shops.area.index'))->assertOk()->assertSee('ショップを探す');
    $this->get(route('shops.repair.index'))->assertOk()->assertSee('ショップを探す');
});

it('highlights the マップ pillar while on the shop pages', function () {
    // shops/* はマップの柱（config/nav.php の active パターン）。現在地のピルが出る
    $this->get(route('shops.area.index'))
        ->assertOk()
        ->assertSee('aria-current="page"', false);
});
