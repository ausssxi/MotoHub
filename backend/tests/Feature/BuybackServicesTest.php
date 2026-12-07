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

it('既存のアフィリエイトリンクにも sponsored / noopener が付いている', function () {
    // ★ target="_blank" のリンクに noopener が無いのは作法として直す（2026-12-07）
    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect(substr_count($html, 'rel="nofollow sponsored noopener"'))->toBeGreaterThanOrEqual(2)
        ->and($html)->not->toContain('target="_blank" rel="nofollow" class="relative block');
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
