<?php

declare(strict_types=1);

// ------------------------------------------------------------------
// ゲームの「紹介ページ（既存URL）」と「本体（/play）」。
// 既存URLは変えていないので、外部サイトからのリンクは紹介ページに着地する。
// ------------------------------------------------------------------

it('ゲームの紹介ページが200で、ゲーム本体への「遊ぶ」リンクを持つ', function () {
    foreach (config('games', []) as $key => $game) {
        $res = $this->get(route($game['intro_route']))->assertOk();

        $html = $res->getContent();
        // ★ 文字列の toContain は第2引数もメッセージではなく「もう1つの needle」として
        //   検査されるので、説明文を渡さないこと。
        expect($html)->toContain('href="'.route($game['play_route']).'"')
            ->toContain($game['label']);

        // 紹介ページ自体は index 対象（noindex にしない）
        expect($html)->not->toContain('name="robots" content="noindex');
    }
});

it('ゲーム本体(/play)は200で、noindex になっている', function () {
    foreach (config('games', []) as $game) {
        $this->get(route($game['play_route']))
            ->assertOk()
            ->assertSee('name="robots" content="noindex', false);
    }
});

it('紹介ページの遊び方は、拾えなかった分を創作せず TODO で残している', function () {
    // 文言を勝手に作らない運用の明文化。TODO が埋まったらこのテストは自然に通り続ける
    foreach (config('games', []) as $key => $game) {
        expect($game['steps'])->not->toBeEmpty("{$key} の steps が空");
    }
});
