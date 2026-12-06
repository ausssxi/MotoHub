<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\Manufacturer;
use App\Models\PartClick;
use App\Services\Parts\Ebay\EbayMockSource;
use App\Services\Parts\EbayPartSync;

// ------------------------------------------------------------------
// パーツページの「eBayで出品中の品番」。
//
// ★ 「適合（MotoHub確認済み）」とは別の枠・別のラベルで出す。
// ★ 出すのは6時間以内に確認した出品だけ。平均・相場は出さない。
// ------------------------------------------------------------------

function pageModel(): BikeModel
{
    $mfr = Manufacturer::where('slug', 'suzuki')->first()
        ?? Manufacturer::forceCreate(['name' => 'スズキ', 'slug' => 'suzuki']);

    return BikeModel::forceCreate([
        'manufacturer_id' => $mfr->id,
        'name' => 'GT750',
        'display_name' => 'GT750',
        'slug' => 'gt750',
        'displacement' => 738,
        'release_year' => 1971,
    ]);
}

beforeEach(function () {
    config([
        'ebay.apply_enabled' => true,
        // テスト用の別名表（本物の config/ebay_model_aliases.php には旧車のGT750は入っていない）
        'ebay_model_aliases' => ['gt750' => ['GT750'], 'gt550' => ['GT550']],
    ]);
});

it('品番があればセクションが出る（適合とは別の枠・別のラベル）', function () {
    $model = pageModel();
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();

    expect($html)->toContain('eBayで出品中の品番')
        ->toContain('13370-31010')
        ->toContain('MotoHubは適合を確認していません')
        ->toContain('購入前に商品ページで適合をご確認ください')
        // 「適合（MotoHub確認済み）」と混ぜていない
        ->not->toContain('適合（MotoHub確認済み）')
        // 外部リンクの作法とクリック記録
        ->toContain('rel="noopener sponsored"')
        ->toContain('data-part-click="ebay"');
});

it('純正・社外・ブランド不明の3つの枠に分けて出す（出品1件でも出す）', function () {
    $model = pageModel();

    $parts = [
        ['mpn' => 'PART-GENUINE-1', 'category' => 'genuine', 'brand' => 'Yamaha', 'count' => 1],
        ['mpn' => 'PART-AFTER-1', 'category' => 'aftermarket', 'brand' => 'Kitaco', 'count' => 2],
        ['mpn' => 'PART-FORMAT-1', 'category' => 'genuine_format', 'brand' => 'Unbranded', 'count' => 1],
    ];

    foreach ($parts as $i => $part) {
        $row = EbayPart::create([
            'bike_model_id' => $model->id,
            'mpn' => str_replace('-', '', $part['mpn']),
            'mpn_raw' => $part['mpn'],
            'brand' => $part['brand'],
            'category' => $part['category'],
            'source' => 'mpn',
            'live_count' => $part['count'],
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        for ($n = 0; $n < $part['count']; $n++) {
            $row->sources()->create([
                'item_id' => 'v1|'.$i.$n.'|0',
                'title' => $part['mpn'].' のタイトル',
                'item_web_url' => 'https://www.ebay.com/itm/'.$i.$n,
                'is_live' => true,
                'checked_at' => now(),
            ]);
        }
    }

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();

    // 枠の順番：純正 → 社外 → ブランド不明
    expect(strpos($html, '純正部品'))->toBeLessThan(strpos($html, '社外パーツ'))
        ->and(strpos($html, '社外パーツ'))->toBeLessThan(strpos($html, '純正品番（ブランド不明）'))
        // ブランド不明の枠には注意書きを付ける
        ->and($html)->toContain('純正品番の形ですが、純正品かは出品ページでご確認ください。')
        // 出品1件でも出す
        ->toContain('PART-GENUINE-1')
        ->toContain('PART-AFTER-1')
        ->toContain('PART-FORMAT-1');
});

it('品番の横に「どの型式向けか」を出す（書かれていなければ記載なし）', function () {
    $model = pageModel();

    foreach ([
        ['mpn' => 'WITH-CODE-1', 'codes' => ['JA59']],
        ['mpn' => 'NO-CODE-1', 'codes' => []],
    ] as $i => $part) {
        $row = EbayPart::create([
            'bike_model_id' => $model->id,
            'mpn' => str_replace('-', '', $part['mpn']),
            'mpn_raw' => $part['mpn'],
            'brand' => 'Honda',
            'category' => 'genuine',
            'source' => 'mpn',
            'frame_codes' => $part['codes'],
            'live_count' => 1,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $row->sources()->create([
            'item_id' => 'v1|code'.$i.'|0',
            'title' => $part['mpn'].' のタイトル',
            'item_web_url' => 'https://www.ebay.com/itm/'.$i,
            'is_live' => true,
            'checked_at' => now(),
        ]);
    }

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();

    expect($html)->toContain('JA59向け')
        ->toContain('型式の記載なし');
});

it('平均・最安・相場は出さない（規約 8.1(d)）', function () {
    $model = pageModel();
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();

    // ページ全体には既存の相場コンテンツがあるので、eBayのセクションだけを見る
    $section = Illuminate\Support\Str::between($html, 'eBayで出品中の品番', '</section>');

    foreach (['平均', '相場', '最安', '価格の推移', '中央値', '統計'] as $forbidden) {
        expect($section)->not->toContain($forbidden);
    }

    // 出品者も出さない（そもそも保存していない）
    expect($html)->not->toContain('mock_seller_a');
});

it('6時間より古い出品しかない車種は、セクションごと出さない', function () {
    $model = pageModel();
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    $this->travel(7)->hours();

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();
    expect($html)->not->toContain('eBayで出品中の品番');
});

it('データが無い車種はセクションごと出さない', function () {
    pageModel();

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();
    expect($html)->not->toContain('eBayで出品中の品番');
});

it('管理画面で非表示にした品番はページに出ない', function () {
    $model = pageModel();
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    EbayPart::where('mpn', '1337031010')->update(['is_hidden' => true]);

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();
    expect($html)->not->toContain('13370-31010')
        // 他の品番は出たまま
        ->toContain('32110-31000');
});

it('「eBayで見る」のクリックを記録できる', function () {
    $model = pageModel();

    $this->withCredentials()->withCookie((string) config('session.cookie'), sha1('rider-ebay'));

    $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'])
        ->postJson('/api/part-click', [
            'bike_model_id' => $model->id,
            'zone_key' => 'ebay',
            'part_key' => 'ebay_part',
            'mall' => 'ebay',
        ])->assertNoContent();

    $click = PartClick::sole();
    expect($click->mall)->toBe('ebay')
        ->and($click->zone_key)->toBe('ebay')
        ->and($click->part_key)->toBe('ebay_part');
});

it('管理画面のeBay品番一覧は管理者だけが開け、非表示に切り替えられる', function () {
    $model = pageModel();
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    $this->get('/admin/ebay-parts')->assertRedirect();

    $user = App\Models\User::factory()->create(['is_admin' => false]);
    $this->actingAs($user)->get('/admin/ebay-parts')->assertForbidden();

    $admin = App\Models\User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin)->get('/admin/ebay-parts')->assertOk()->assertSee('eBay品番');

    $part = EbayPart::where('mpn', '1337031010')->sole();

    Livewire\Livewire::actingAs($admin)
        ->test(App\Filament\Pages\EbayParts::class)
        ->assertSee('13370-31010')
        ->call('toggleHidden', $part->id);

    expect($part->fresh()->is_hidden)->toBeTrue();
});
