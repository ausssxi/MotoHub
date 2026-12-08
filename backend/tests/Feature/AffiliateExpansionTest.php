<?php

declare(strict_types=1);

use App\Models\BikeParking;
use App\Support\BuybackServices;
use App\Support\TokuPLink;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * アフィリエイト枠の追加・整理（A〜E）。
 *
 * 共通ルール（全ケースで見張る）:
 *   ・.env のURLが入っているときだけ表示（未設定なら枠ごと非表示・偽ボタンを置かない）
 *   ・rel="nofollow sponsored noopener" と PR表記、レントラックスは計測用1×1画像
 *   ・説明（note）は config に書かれたものだけ。ビューで文言を作らない
 */

uses(RefreshDatabase::class);

// ───────────────────────────────── A. /sell の買取10社（上位3社＋一覧）

function setBuybackServices(array $services): void
{
    config(['buyback.services' => $services, 'buyback.wear' => ['key' => 'stst', 'name' => 'STST', 'url' => null]]);
}

it('tier=primary は大きいカード、それ以外はコンパクトな一覧に出る', function () {
    setBuybackServices([
        ['key' => 'bikeou', 'name' => 'バイク王', 'tier' => 'primary', 'url' => 'https://example.com/bikeou', 'note' => '全国どこでも無料で出張買取。'],
        ['key' => 'muscle', 'name' => 'マッスル', 'url' => 'https://example.com/muscle', 'note' => ''],
    ]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect($html)->toContain('バイクの買取査定を申し込む')
        // 上位は「〇〇で査定」の大きいボタン
        ->toContain('バイク王で査定')
        // 一覧は見出し＋「査定する」の控えめなボタン
        ->toContain('ほかの買取サービス')
        ->toContain('査定する')
        ->toContain('https://example.com/bikeou')
        ->toContain('https://example.com/muscle')
        // 上位が先（tier の振り分けが順番にも効く）
        ->and(strpos($html, 'https://example.com/bikeou'))
        ->toBeLessThan(strpos($html, 'https://example.com/muscle'));
});

it('tier を省略したサービスは一覧（list）扱い', function () {
    setBuybackServices([
        ['key' => 'muscle', 'name' => 'マッスル', 'url' => 'https://example.com/muscle', 'note' => ''],
    ]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect($html)->toContain('ほかの買取サービス')
        ->not->toContain('マッスルで査定');   // 大きいカードのボタン文言は出ない

    expect(BuybackServices::primary())->toHaveCount(0)
        ->and(BuybackServices::listed())->toHaveCount(1);
});

it('上位だけ・一覧だけでも枠は出る', function () {
    setBuybackServices([
        ['key' => 'bikeou', 'name' => 'バイク王', 'tier' => 'primary', 'url' => 'https://example.com/bikeou', 'note' => ''],
    ]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect($html)->toContain('バイク王で査定')
        ->not->toContain('ほかの買取サービス');  // 一覧が空なら見出しも出さない
});

it('上位・一覧のどちらも外部リンクの作法と計測画像を守る', function () {
    setBuybackServices([
        ['key' => 'bikeou', 'name' => 'バイク王', 'tier' => 'primary',
            'url' => 'https://example.com/bikeou', 'imp_url' => 'https://example.com/imp-bikeou.gif', 'note' => ''],
        ['key' => 'muscle', 'name' => 'マッスル',
            'url' => 'https://example.com/muscle', 'imp_url' => 'https://example.com/imp-muscle.gif', 'note' => ''],
    ]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect(substr_count($html, 'rel="nofollow sponsored noopener"'))->toBe(2)
        ->and($html)->toContain('>PR<')
        ->toContain('<img src="https://example.com/imp-bikeou.gif" width="1" height="1" alt="" style="border:0">')
        ->toContain('<img src="https://example.com/imp-muscle.gif" width="1" height="1" alt="" style="border:0">');
});

it('既定の config は10社。URL未設定の社は画面に出ない', function () {
    // 既定で出るのは A8 の2社（URLが config に直書きされている）だけ。
    $keys = collect(config('buyback.services'))->pluck('key')->all();

    expect($keys)->toHaveCount(10)
        ->and($keys)->toContain('bikeou', 'bikeland', 'offbicycle', 'motomegane', 'bikeace')
        // 上位3社は内田の指示どおりの初期値
        ->and(collect(config('buyback.services'))->where('tier', 'primary')->pluck('key')->all())
        ->toBe(['bikeou', 'bikeland', 'offbicycle']);

    expect(BuybackServices::all()->pluck('key')->all())->toBe(['bikeone', 'bikeboon']);
});

// ───────────────────────────────── B. ウェア宅配買取（STST）

it('ウェア買取の枠は URL があるときだけ出す', function () {
    config(['buyback.wear' => [
        'key' => 'stst', 'name' => 'STST（ストスト）',
        'url' => 'https://example.com/stst', 'imp_url' => 'https://example.com/imp-stst.gif',
        'note' => 'ウェアやヘルメットの宅配買取。',
    ]]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect($html)->toContain('ウェアや用品も売る')
        ->toContain('STST（ストスト）')
        ->toContain('ウェアやヘルメットの宅配買取。')
        ->toContain('https://example.com/stst')
        ->toContain('rel="nofollow sponsored noopener"')
        ->toContain('>PR<')
        ->toContain('<img src="https://example.com/imp-stst.gif" width="1" height="1" alt="" style="border:0">');
});

it('ウェア買取の URL が未設定なら枠ごと出さない', function () {
    config(['buyback.wear' => ['key' => 'stst', 'name' => 'STST（ストスト）', 'url' => '', 'imp_url' => 'https://example.com/imp-stst.gif']]);

    $html = $this->get(route('sell.index'))->assertOk()->getContent();

    expect($html)->not->toContain('ウェアや用品も売る')
        ->not->toContain('STST')
        ->not->toContain('imp-stst');

    expect(BuybackServices::wear())->toBeNull();
});

it('ウェア買取の説明にも数字を入れない', function () {
    $note = (string) (config('buyback.wear.note') ?? '');

    expect(preg_match('/[0-9０-９]/u', $note))->toBe(0, "ウェア買取の説明に数字が入っている: {$note}");
});

// ───────────────────────────────── C. 特P（駐車場詳細）

function tokupParking(array $attrs = []): BikeParking
{
    return BikeParking::create(array_merge([
        'name' => '【予約制：特P】テスト駐車場', 'address' => '北海道札幌市北区北12条西1丁目',
        'latitude' => 43.07, 'longitude' => 141.34,
        'prefecture' => '北海道', 'city' => '札幌市北区', 'parking_type' => 'bike_only', 'is_active' => true,
        'management_company' => '株式会社アース・カー',
        'source_url' => 'https://www.jmpsa.or.jp/parking/999',
        // 実データと同じ形
        'notes' => '駐車場予約サービス「特P」のサイトよりご予約ください。https://toku-p.earth-car.com/parking-detail/310026318',
    ], $attrs));
}

it('特PのURLを抽出でき、会社名は判定に使わない', function () {
    // 会社名が別でも、notes にURLがあれば特Pで予約できる（実データに1件ある）
    expect(TokuPLink::isTokuPParking('…ご予約ください。https://toku-p.earth-car.com/parking-detail/1'))->toBeTrue()
        ->and(TokuPLink::extractTokuPUrl('…https://toku-p.earth-car.com/parking-detail/310026318'))
        ->toBe('https://toku-p.earth-car.com/parking-detail/310026318')
        // URLが無ければ対象外（name に「特P」とあっても出さない）
        ->and(TokuPLink::isTokuPParking('【予約制：特P】ですがURLはありません'))->toBeFalse();
});

it('特PのCTAは、ディープリンク未設定ならトップLPへ飛ばす', function () {
    config(['affiliate.tokup' => ['url' => 'https://asp.example/tokup-lp', 'imp_url' => 'https://asp.example/imp.gif', 'deep_url' => '']]);
    $p = tokupParking();

    $html = $this->get(route('parking.show', $p))->assertOk()->getContent();

    expect($html)->toContain('この駐車場は予約できます')
        ->toContain('href="https://asp.example/tokup-lp"')
        ->toContain('特Pで予約する')
        ->toContain('rel="nofollow sponsored noopener"')
        ->toContain('PR・広告')
        ->toContain('https://asp.example/imp.gif')
        // notes の文言は残るが、生URLは表示から消える（導線はCTAに一本化）
        ->toContain('ご予約ください')
        ->not->toContain('toku-p.earth-car.com/parking-detail/310026318');
});

it('特PのCTAは、ディープリンクが設定されていれば個別ページへ飛ばす', function () {
    config(['affiliate.tokup' => ['url' => 'https://asp.example/tokup-lp', 'imp_url' => '', 'deep_url' => 'https://asp.example/click?url={url}']]);
    $p = tokupParking();

    $html = $this->get(route('parking.show', $p))->assertOk()->getContent();

    $expected = 'https://asp.example/click?url='.rawurlencode('https://toku-p.earth-car.com/parking-detail/310026318');

    expect($html)->toContain(htmlspecialchars($expected, ENT_QUOTES))
        ->toContain('この駐車場を特Pで予約する');
});

it('特PのURLが無い駐車場にはCTAを出さない', function () {
    config(['affiliate.tokup' => ['url' => 'https://asp.example/tokup-lp', 'imp_url' => '', 'deep_url' => '']]);
    $p = tokupParking(['management_company' => 'パラカ株式会社', 'notes' => '普通の備考', 'name' => 'ただの駐車場']);

    $html = $this->get(route('parking.show', $p))->assertOk()->getContent();

    expect($html)->not->toContain('この駐車場は予約できます')
        ->not->toContain('特Pで予約する');
});

it('特PのURLが .env に無ければCTAを出さない（偽ボタンを置かない）', function () {
    config(['affiliate.tokup' => ['url' => '', 'imp_url' => 'https://asp.example/imp.gif', 'deep_url' => '']]);
    $p = tokupParking();

    $html = $this->get(route('parking.show', $p))->assertOk()->getContent();

    expect($html)->not->toContain('この駐車場は予約できます')
        ->not->toContain('asp.example')
        // CTAが無くても生URLは表示しない（素のリンクをクリックさせない）
        ->not->toContain('toku-p.earth-car.com/parking-detail/310026318');

    expect(TokuPLink::ctaFor($p->notes))->toBeNull();
});

// ───────────────────────────────── D. 保険（/hoken）

it('保険CTAの計測画像は imp_url があるときだけ出す', function () {
    config(['insurance.affiliate.url' => 'https://asp.example/insurance',
        'insurance.affiliate.imp_url' => 'https://asp.example/imp-ins.gif',
        'insurance.affiliate.provider' => 'インズウェブ']);

    $html = $this->get(route('hoken'))->assertOk()->getContent();

    expect($html)->toContain('href="https://asp.example/insurance"')
        ->toContain('rel="nofollow sponsored noopener"')
        ->toContain('提供: インズウェブ・PR')
        ->toContain('https://asp.example/imp-ins.gif');
});

it('保険CTAのURLが無ければ、計測画像もCTAも出さない', function () {
    config(['insurance.affiliate.url' => '', 'insurance.affiliate.imp_url' => 'https://asp.example/imp-ins.gif']);

    $html = $this->get(route('hoken'))->assertOk()->getContent();

    expect($html)->not->toContain('imp-ins.gif')
        ->not->toContain('条件を入れて比較する');
});

it('A8のときは imp_url を入れないので画像は出ない（同時に2社は出さない）', function () {
    config(['insurance.affiliate.url' => 'https://px.a8.net/svt/ejp?a8mat=XXXX',
        'insurance.affiliate.imp_url' => '']);

    $html = $this->get(route('hoken'))->assertOk()->getContent();

    expect($html)->toContain('px.a8.net')
        ->not->toContain('width="1" height="1"');
});

// ───────────────────────────────── E. 自社ローンの窓口（車両詳細）

it('自社ローンの枠は URL があるときだけ出し、注意書きを必ず併記する', function () {
    config(['affiliate.jisha_loan' => [
        'url' => 'https://asp.example/jisha-loan',
        'imp_url' => 'https://asp.example/imp-loan.gif',
        'note' => '信販ローンの審査が不安な方へ：自社ローンという選択肢もあります。審査の仕組みが違う分、総支払額は割高になりやすいので、比較してから検討してください。',
        'label' => '自社ローンの窓口を見る',
    ]]);

    $html = view('bikes.partials.jisha-loan-cta')->render();

    expect($html)->toContain('href="https://asp.example/jisha-loan"')
        ->toContain('rel="nofollow sponsored noopener"')
        ->toContain('>PR<')
        ->toContain('総支払額は割高になりやすい')
        ->toContain('自社ローンの窓口を見る')
        ->toContain('https://asp.example/imp-loan.gif');
});

it('自社ローンの URL が未設定なら何も出さない', function () {
    config(['affiliate.jisha_loan' => ['url' => '', 'imp_url' => 'https://asp.example/imp-loan.gif', 'note' => 'x', 'label' => 'y']]);

    expect(trim(view('bikes.partials.jisha-loan-cta')->render()))->toBe('');
});

it('自社ローンの枠はローン試算ブロックの中に1つだけ置く', function () {
    $blade = (string) file_get_contents(resource_path('views/bikes/show.blade.php'));

    expect(substr_count($blade, "@include('bikes.partials.jisha-loan-cta')"))->toBe(1);
    // 「※シミュレーション結果は概算です」の直後＝ローンの話題が閉じる位置
    expect(strpos($blade, '※シミュレーション結果は概算です'))
        ->toBeLessThan(strpos($blade, "@include('bikes.partials.jisha-loan-cta')"));
});

it('既定の config では、追加した枠はどれも出ない（.env 未設定）', function () {
    expect(trim((string) config('affiliate.tokup.url')))->toBe('')
        ->and(trim((string) config('affiliate.jisha_loan.url')))->toBe('')
        ->and(trim((string) config('buyback.wear.url')))->toBe('')
        ->and(trim((string) config('insurance.affiliate.imp_url')))->toBe('');
})->skip(fn (): bool => filled(env('TOKUP_URL')) || filled(env('JISHA_LOAN_URL')) || filled(env('BUYBACK_STST_URL')),
    '.env にURLが入っている環境では確認しない');
