<?php

declare(strict_types=1);

// ------------------------------------------------------------------
// レンタルスペース（レンタルボックス・トランクルーム）の提携サービス（レントラックス）。
//
// ★ 自前のピン（rental_garages）には、この2社の拠点が入っていない。
//   拠点データを相手サイトから集めないので、ピンではなく「案内枠」として出す。
// ★ URL が .env に無いサービスは出さない（2社とも無ければ枠ごと出さない）。
// ★ 説明は広告主の公式に書いてある事実だけ。数字（料金・拠点数）は入れない。
// ★ 外部リンクは rel="nofollow sponsored noopener"、PR表記を出す。
//
// 作法は BuybackServicesTest と揃えている。
// ------------------------------------------------------------------

it('URLが設定されていなければ、レンタルスペースの枠ごと出さない', function () {
    config(['rental_space.services' => [
        ['key' => 'spaceplus', 'name' => 'スペースプラス', 'url' => null, 'note' => ''],
        ['key' => 'hellostorage', 'name' => 'ハローストレージ', 'url' => '', 'note' => ''],
    ]]);

    $html = $this->get(route('rental-garage.area.index'))->assertOk()->getContent();

    expect($html)->not->toContain('レンタルボックス・トランクルームを借りる')
        ->not->toContain('スペースプラス')
        ->not->toContain('ハローストレージ');
});

it('URLがあるサービスだけを、設定の順番どおりに出す', function () {
    config(['rental_space.services' => [
        ['key' => 'spaceplus', 'name' => 'スペースプラス', 'url' => 'https://example.com/spaceplus', 'note' => ''],
        ['key' => 'hellostorage', 'name' => 'ハローストレージ', 'url' => '', 'note' => ''],   // 未設定
    ]]);

    $html = $this->get(route('rental-garage.area.index'))->assertOk()->getContent();

    expect($html)->toContain('レンタルボックス・トランクルームを借りる')
        ->toContain('https://example.com/spaceplus')
        // 未設定のサービスは出ない
        ->not->toContain('ハローストレージ');

    // 並び順（設定の順番）
    config(['rental_space.services' => [
        ['key' => 'b', 'name' => 'Bサービス', 'url' => 'https://example.com/b', 'note' => ''],
        ['key' => 'a', 'name' => 'Aサービス', 'url' => 'https://example.com/a', 'note' => ''],
    ]]);

    $html = $this->get(route('rental-garage.area.index'))->assertOk()->getContent();

    expect(strpos($html, 'https://example.com/b'))->toBeLessThan(strpos($html, 'https://example.com/a'));
});

it('広告であることを示し、外部リンクの作法を守る', function () {
    config(['rental_space.services' => [
        ['key' => 'spaceplus', 'name' => 'スペースプラス', 'url' => 'https://example.com/spaceplus', 'note' => ''],
    ]]);

    $html = $this->get(route('rental-garage.area.index'))->assertOk()->getContent();

    expect($html)->toContain('>PR<')
        ->toContain('このコーナーは広告です')
        ->toContain('rel="nofollow sponsored noopener"')
        // 自前の地図とは別物である旨・空室や料金を保証しない旨
        ->toContain('MotoHubの地図には出ていない事業者です')
        ->toContain('各社のサイトでご確認ください');
});

it('説明が空のサービスは、名前とボタンだけ出す（こちらで文言を作らない）', function () {
    config(['rental_space.services' => [
        ['key' => 'hellostorage', 'name' => 'ハローストレージ', 'url' => 'https://example.com/hello', 'note' => ''],
    ]]);

    $html = $this->get(route('rental-garage.area.index'))->assertOk()->getContent();

    expect($html)->toContain('ハローストレージ')
        ->toContain('ハローストレージで探す')
        // 公式で確認していない売り文句を足さない
        ->not->toContain('業界最大手')
        ->not->toContain('No.1');
});

it('表示計測用の画像は、設定されているサービスにだけ出す', function () {
    config(['rental_space.services' => [
        ['key' => 'spaceplus', 'name' => 'スペースプラス', 'url' => 'https://example.com/spaceplus',
            'imp_url' => 'https://example.com/imp-spaceplus.gif', 'note' => ''],
        // 計測URLが無いサービス
        ['key' => 'hellostorage', 'name' => 'ハローストレージ', 'url' => 'https://example.com/hello',
            'imp_url' => '', 'note' => ''],
    ]]);

    $html = $this->get(route('rental-garage.area.index'))->assertOk()->getContent();

    expect($html)->toContain('<img src="https://example.com/imp-spaceplus.gif" width="1" height="1" alt="" style="border:0">')
        ->not->toContain('imp-hello');

    expect(substr_count($html, 'width="1" height="1" alt="" style="border:0"'))->toBe(1);
});

it('リンクURLが無ければ、計測用の画像も出さない', function () {
    config(['rental_space.services' => [
        ['key' => 'spaceplus', 'name' => 'スペースプラス', 'url' => '',
            'imp_url' => 'https://example.com/imp-spaceplus.gif', 'note' => ''],
    ]]);

    $html = $this->get(route('rental-garage.area.index'))->assertOk()->getContent();

    expect($html)->not->toContain('imp-spaceplus');
});

it('説明には変わる数字を入れない（料金・拠点数・室数などを書かない）', function () {
    // ★ 広告主の公式に書いてある事実だけを1行で。変わる数字は入れない約束にしている
    //   （料金・拠点数・室数・「No.1」など）。
    // ★ 例外は「24時間」だけ。設備の事実で、料金のように月単位では変わらないため
    //   （一覧・詳細ページの設備バッジ「24時間出入り」と同じ扱い）。
    //   例外を増やすときは、ここに理由を書いてから足すこと。
    foreach ((array) config('rental_space.services', []) as $service) {
        $note = (string) ($service['note'] ?? '');
        $rest = str_replace('24時間', '', $note);

        expect(preg_match('/[0-9０-９]/u', $rest))
            ->toBe(0, '「'.($service['name'] ?? '?').'」の説明に数字が入っている: '.$note);
    }
});

it('既定の設定では、.env が無いので何も出ない', function () {
    // config/rental_space.php には既定URLを置かない（A8のような直書きURLが無い）。
    // .env に RENTAL_SPACEPLUS_URL / RENTAL_HELLOSTORAGE_URL を入れるまで画面に出ないこと。
    expect(\App\Support\RentalSpaceServices::all())->toHaveCount(0);
})->skip(fn (): bool => filled(env('RENTAL_SPACEPLUS_URL')) || filled(env('RENTAL_HELLOSTORAGE_URL')),
    '.env にURLが入っている環境では確認しない');

// ------------------------------------------------------------------
// 置き場所。ライダーズマップはSQLiteでも描けるが、レイヤー連動は Alpine の属性なので
// ブレードの静的ガードで見る（BuybackServicesTest の model_detail と同じやり方）。
// ------------------------------------------------------------------

it('ライダーズマップでは、レンタルガレージのレイヤーがONのときだけ出す', function () {
    $blade = (string) file_get_contents(resource_path('views/riders/map.blade.php'));

    expect($blade)->toContain("@include('rental_garage.partials.space_services')")
        // ガレージ登録ボタンと同じ連動（x-init とイベントの両方）
        ->toContain('show = !!(window.ridersMapLayers && window.ridersMapLayers.rental_garage)')
        ->toContain('show = !!$event.detail.rental_garage');

    // 枠は1つだけ（増やすときはこの数を意図して変えること）
    expect(substr_count($blade, 'rental_garage.partials.space_services'))->toBe(1);
});

it('レンタルガレージのエリア別一覧（全国・都道府県・市区町村）に出す', function () {
    foreach (['area-index', 'area-prefecture', 'area-city'] as $view) {
        $blade = (string) file_get_contents(resource_path("views/rental_garage/{$view}.blade.php"));

        expect(substr_count($blade, "@include('rental_garage.partials.space_services')"))
            ->toBe(1, "{$view} に案内枠が1つ入っていること");
    }
});
