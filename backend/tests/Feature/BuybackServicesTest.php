<?php

declare(strict_types=1);

// ------------------------------------------------------------------
// 買取ページ（/sell）の提携サービス（レントラックス）。
//
// ★ URL が .env に無いサービスは出さない。
// ★ 説明は広告主の公式に書いてある事実だけ（数字・効果の表現を置かない）。
// ★ 外部リンクは rel="nofollow sponsored noopener"、PR表記を出す。
// ------------------------------------------------------------------

it('URLが設定されていなければ、買取サービスの枠ごと出さない', function () {
    config(['buyback.services' => [
        ['key' => 'muscle', 'name' => 'マッスル', 'url' => null, 'note' => ''],
        ['key' => 'passion', 'name' => 'バイクパッション', 'url' => '', 'note' => ''],
    ]]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect($html)->not->toContain('バイクの買取査定を申し込む')
        ->not->toContain('マッスル')
        ->not->toContain('バイクパッション');
});

it('URLがあるサービスだけを、設定の順番どおりに出す', function () {
    config(['buyback.services' => [
        ['key' => 'muscle', 'name' => 'マッスル', 'url' => 'https://example.com/muscle', 'note' => ''],
        ['key' => 'passion', 'name' => 'バイクパッション', 'url' => '', 'note' => ''],   // 未設定
        ['key' => 'goodspeed', 'name' => 'グッドスピード', 'url' => 'https://example.com/goodspeed',
            'note' => '出張買取は東海・兵庫・福岡。他地域はWeb査定。'],
    ]]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect($html)->toContain('バイクの買取査定を申し込む')
        ->toContain('https://example.com/muscle')
        ->toContain('https://example.com/goodspeed')
        // 未設定のサービスは出ない
        ->not->toContain('バイクパッション')
        // 内田が確認した事実（グッドスピードの対応地域）
        ->toContain('出張買取は東海・兵庫・福岡。他地域はWeb査定。');

    // 並び順（設定の順番）
    expect(strpos($html, 'https://example.com/muscle'))
        ->toBeLessThan(strpos($html, 'https://example.com/goodspeed'));
});

it('広告であることを示し、外部リンクの作法を守る', function () {
    config(['buyback.services' => [
        ['key' => 'muscle', 'name' => 'マッスル', 'url' => 'https://example.com/muscle', 'note' => ''],
    ]]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect($html)->toContain('>PR<')
        ->toContain('このコーナーは広告です')
        ->toContain('rel="nofollow sponsored noopener"')
        // 査定額を保証しない旨
        ->toContain('MotoHubが保証するものではありません');
});

it('説明は設定に書かれたものだけを出す（こちらで文言を作らない）', function () {
    config(['buyback.services' => [
        ['key' => 'muscle', 'name' => 'マッスル', 'url' => 'https://example.com/muscle', 'note' => ''],
    ]]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    // 説明が空のサービスは、名前とボタンだけ（効果や数字の文言を足さない）
    expect($html)->toContain('マッスル')
        ->not->toContain('高く売れる')
        ->not->toContain('買取価格No');
});

it('買取の導線は1つの枠にまとまっている（結果カードの中に大きいボタンを置かない）', function () {
    // ★ 2026-12-07：バイクワン・バイクBOONの大きいボタンをやめて、下の枠に5つまとめた。
    //   既定の config には2つのA8のURLが入っているので、.env が無くても出る。
    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect($html)
        // 結果カードの中は「比べる」リンクだけ
        ->toContain('この金額で売るなら、買取査定サービスを比べる')
        ->toContain('href="#buyback-services"')
        ->toContain('id="buyback-services"')
        // 2つは枠の中に、同じ形で出る
        ->toContain('カスタム車・改造車もOK')
        ->toContain('旧車・ハーレー・大型車に強い')
        // もとの大きいボタン（グラデーション）は残っていない
        ->not->toContain('from-blue-500 to-blue-600')
        ->not->toContain('from-red-500 to-red-600')
        ->not->toContain('今すぐ正確な金額を査定してみる');

    // 外部リンクの作法は5つとも同じ（既定で出るのは2つ）
    expect(substr_count($html, 'rel="nofollow sponsored noopener"'))->toBe(2);
});

it('並び順は config の順番どおりに変えられる', function () {
    config(['buyback.services' => [
        ['key' => 'b', 'name' => 'Bサービス', 'url' => 'https://example.com/b', 'imp_url' => '', 'note' => ''],
        ['key' => 'a', 'name' => 'Aサービス', 'url' => 'https://example.com/a', 'imp_url' => '', 'note' => ''],
    ]]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect(strpos($html, 'https://example.com/b'))->toBeLessThan(strpos($html, 'https://example.com/a'));
});

it('表示計測用の画像は、設定されているサービスにだけ出す', function () {
    config(['buyback.services' => [
        ['key' => 'muscle', 'name' => 'マッスル', 'url' => 'https://example.com/muscle',
            'imp_url' => 'https://example.com/imp-muscle.gif', 'note' => ''],
        // 計測URLが無いサービス
        ['key' => 'passion', 'name' => 'バイクパッション', 'url' => 'https://example.com/passion',
            'imp_url' => '', 'note' => ''],
    ]]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect($html)->toContain('<img src="https://example.com/imp-muscle.gif" width="1" height="1" alt="" style="border:0">')
        // 計測URLが無いサービスには出さない
        ->not->toContain('imp-passion');

    // 1×1の画像は、設定した1件だけ
    expect(substr_count($html, 'width="1" height="1" alt="" style="border:0"'))->toBe(1);
});

it('リンクURLが無ければ、計測用の画像も出さない', function () {
    config(['buyback.services' => [
        ['key' => 'muscle', 'name' => 'マッスル', 'url' => '',
            'imp_url' => 'https://example.com/imp-muscle.gif', 'note' => ''],
    ]]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect($html)->not->toContain('imp-muscle');
});

it('説明には数字を入れない（査定額・実績件数などを書かない）', function () {
    // ★ 広告主の公式に書いてある事実だけを1行で。数字は入れない約束にしている。
    foreach ((array) config('buyback.services', []) as $service) {
        $note = (string) ($service['note'] ?? '');

        expect(preg_match('/[0-9０-９]/u', $note))
            ->toBe(0, '「'.($service['name'] ?? '?').'」の説明に数字が入っている: '.$note);
    }
});

// ------------------------------------------------------------------
// 車種ページの買取CTA（株式会社パッション）。
// ★ model_detail は SQLite では描画できないので、ブレードの静的ガードで見る
//   （ModelInventoryPlacementTest と同じやり方）。
// ------------------------------------------------------------------

function buybackModelDetailBlade(): string
{
    return (string) file_get_contents(resource_path('views/bikes/model_detail.blade.php'));
}

it('車種ページの買取CTAは、config/buyback.php の passion を使う', function () {
    $blade = buybackModelDetailBlade();

    expect($blade)->toContain("BuybackServices::find('passion')")
        // URLと計測画像は buyback 側から取る
        ->toContain("\$passionBuyback['url']")
        ->toContain("\$passionBuyback['imp_url']")
        // 古い config のURL・計測URLはもう読まない
        ->not->toContain("config('bike.passion_affiliate.url')")
        ->not->toContain("config('bike.passion_affiliate.imp_url')")
        // 表示の文言（提供元・ボタン）は今までどおり
        ->toContain("config('bike.passion_affiliate.provider')")
        ->toContain("config('bike.passion_affiliate.label')");
});

it('車種ページから /sell のまとめ枠へ飛べる', function () {
    $blade = buybackModelDetailBlade();

    expect($blade)->toContain('ほかの買取サービスも比べる')
        ->toContain("route('sell.index') }}#buyback-services");
});

it('車種ページの買取枠は1つだけ（増やさない）', function () {
    $blade = buybackModelDetailBlade();

    // 買取の枠を増やすときは、この数を意図して変えること
    expect(substr_count($blade, 'buyback_services'))->toBe(0)
        ->and(substr_count($blade, 'BuybackServices::find'))->toBe(1);
});
