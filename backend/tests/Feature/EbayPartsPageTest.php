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
        ->toContain('rel="noopener nofollow sponsored"')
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

// ------------------------------------------------------------------
// パーツマップの部品の行に出す「純正品番（eBay出品）」。
//   対応表は config/ebay_part_zones.php（出品の末端カテゴリ → 部品のキー）。
// ------------------------------------------------------------------

/**
 * 品番1件と、その根拠の出品1件を作る。
 *
 * @param  array<string, mixed>  $attrs
 */
function zonePart(BikeModel $model, string $mpn, ?string $categoryId, array $attrs = []): EbayPart
{
    $part = EbayPart::create(array_merge([
        'bike_model_id' => $model->id,
        'mpn' => str_replace('-', '', $mpn),
        'mpn_raw' => $mpn,
        'brand' => 'Suzuki',
        'category' => 'genuine',
        'source' => 'mpn',
        'live_count' => 1,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ], $attrs));

    $part->sources()->create([
        'item_id' => 'v1|zone'.$part->id.'|0',
        'title' => $mpn.' のタイトル',
        'category_id' => $categoryId,
        'category_path' => $categoryId === null ? null : '6000|6028|10063|'.$categoryId,
        'item_web_url' => 'https://www.ebay.com/itm/zone'.$part->id,
        'is_live' => true,
        'checked_at' => now(),
    ]);

    return $part;
}

it('対応表にあるカテゴリの純正品番は、部品の行に出て下のまとめ枠からは消える', function () {
    $model = pageModel();

    // モールAPIは叩かせない（キーを空にすると searchProducts が空を返す）
    config([
        'services.rakuten.app_id' => '', 'services.rakuten.access_key' => '',
        'services.yahoo_shopping.client_id' => '',
        // 177925 = Brake Pads → ブレーキパッド（前・後）
        'ebay_part_zones' => ['177925' => ['brake_pad_front', 'brake_pad_rear'], '177926' => []],
    ]);

    zonePart($model, '59100-31010', '177925');   // ブレーキパッドのカテゴリ
    zonePart($model, '54401-31000', '177926');   // 対応なしのカテゴリ
    zonePart($model, '13370-31010', null);       // カテゴリが分からない品番

    // 部品の行（front_wheel の2番目＝ブレーキパッド（前））
    $html = $this->get(route('bikes.model_part_items', ['suzuki', 'gt750', 'front_wheel', 1]))
        ->assertOk()->getContent();

    expect($html)->toContain('純正品番（eBay出品）')
        ->toContain('59100-31010')
        ->toContain('MotoHubは適合を確認していません')
        ->toContain('rel="noopener nofollow sponsored"')
        ->toContain('data-part-click="ebay"')
        // 別のカテゴリの品番は、この部品の行には出さない
        ->not->toContain('54401-31000')
        ->not->toContain('13370-31010');

    // 下のまとめ枠からは、行に出したものが消えている（二重に出さない）
    $page = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();

    expect($page)->toContain('eBayで出品中の品番')
        ->toContain('54401-31000')
        ->toContain('13370-31010');

    // ★ まとめ枠（見出しより後ろ）には、行に出したものを出さない。
    //   行の2行目には品番が出るので、ページ全体で探すと当たってしまう
    $summarySection = Illuminate\Support\Str::after($page, 'eBayで出品中の品番');
    expect($summarySection)->not->toContain('59100-31010');
});

it('社外パーツの品番は部品の行に出さない（枠のラベルは純正品番）', function () {
    $model = pageModel();

    config([
        'services.rakuten.app_id' => '', 'services.rakuten.access_key' => '',
        'services.yahoo_shopping.client_id' => '',
        'ebay_part_zones' => ['177925' => ['brake_pad_front']],
    ]);

    zonePart($model, 'KITACO-9999', '177925', ['category' => 'aftermarket', 'brand' => 'Kitaco']);

    $html = $this->get(route('bikes.model_part_items', ['suzuki', 'gt750', 'front_wheel', 1]))
        ->assertOk()->getContent();

    expect($html)->not->toContain('純正品番（eBay出品）')
        ->not->toContain('KITACO-9999');

    // 社外は下のまとめ枠に残る
    $page = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();
    expect($page)->toContain('社外パーツ')->toContain('KITACO-9999');
});

it('対応表の状況と車種ごとの件数を一覧できる', function () {
    $model = pageModel();

    config(['ebay_part_zones' => ['177925' => ['brake_pad_front', 'brake_pad_rear']]]);

    zonePart($model, '59100-31010', '177925');
    zonePart($model, '54401-31000', '177999');   // 対応表にないカテゴリ

    $this->artisan('parts:ebay-zone-coverage')
        ->expectsOutputToContain('カテゴリ別')
        ->expectsOutputToContain('★ 対応表にないカテゴリ: 1件')
        ->expectsOutputToContain('車種別')
        ->expectsOutputToContain('/bikes/suzuki/gt750/parts')
        ->assertSuccessful();
});

it('対応表の部品キーは part_zones に実在する', function () {
    // ★ 対応表（config/ebay_part_zones.php）に書き間違いがあると、
    //   その品番がどの行にも出ないまま気づけない。実在するキーかどうかを見張る。
    $partKeys = [];
    foreach ((array) config('part_zones', []) as $zone) {
        foreach (array_values($zone['items'] ?? []) as $item) {
            $partKeys[] = (string) ($item['key'] ?? '');
        }
    }

    $map = (array) config('ebay_part_zones', []);
    expect($map)->not->toBeEmpty();

    foreach ($map as $categoryId => $keys) {
        // キーはeBayのカテゴリID（数字の文字列）
        expect((string) $categoryId)->toMatch('/^\d+$/');

        foreach ((array) $keys as $key) {
            expect(in_array($key, $partKeys, true))
                ->toBeTrue('カテゴリ '.$categoryId.' の「'.$key.'」が part_zones に無い');
        }
    }
});

it('行を閉じたままでも、品番があることがバッジと品番で分かる', function () {
    $model = pageModel();

    config([
        'services.rakuten.app_id' => '', 'services.rakuten.access_key' => '',
        'services.yahoo_shopping.client_id' => '',
        'ebay_part_zones' => ['177925' => ['brake_pad_front', 'brake_pad_rear']],
    ]);

    // ブレーキパッドのカテゴリに純正品番を3件（出品数の多い順に代表が選ばれる）
    foreach ([['59100-31010', 3], ['59100-31020', 2], ['59100-31030', 1]] as [$mpn, $live]) {
        $part = EbayPart::create([
            'bike_model_id' => $model->id,
            'mpn' => str_replace('-', '', $mpn),
            'mpn_raw' => $mpn,
            'brand' => 'Suzuki',
            'category' => 'genuine',
            'source' => 'mpn',
            'live_count' => $live,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        for ($n = 0; $n < $live; $n++) {
            $part->sources()->create([
                'item_id' => 'v1|badge'.$part->id.$n.'|0',
                'title' => $mpn.' brake pad',
                'category_id' => '177925',
                'category_path' => '6000|6028|10063|177925',
                'item_web_url' => 'https://www.ebay.com/itm/badge'.$part->id.$n,
                'is_live' => true,
                'checked_at' => now(),
            ]);
        }
    }

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();

    // 部品の行のバッジ（件数つき）と、代表の品番＋ほかN件
    expect($html)->toContain('純正品番 3件')
        ->toContain('59100-31010')
        ->toContain('ほか2件')
        // 部位の見出しは「品番 N件」1つだけ（前後の行は別の部位なので、部位ごとに3件）
        ->toContain('text-[11px] font-bold text-ink">品番 3件')
        // 「要確認」「未登録」のバッジは出さない
        ->not->toContain('>未登録<')
        // 「適合（MotoHub確認済み）」のオレンジとは別の色にしている
        ->toContain('bg-ink-700')
        // 押すと行が開いて品番までスクロールする
        ->toContain('requestScroll()');
});

it('MotoHub確認済みの品番がある行は、そちらを出して自動収集はバッジだけにする', function () {
    $model = pageModel();

    config([
        'services.rakuten.app_id' => '', 'services.rakuten.access_key' => '',
        'services.yahoo_shopping.client_id' => '',
        // プラグの行に純正品番を対応づける（177958 = Spark Plugs）
        'ebay_part_zones' => ['177958' => ['plug']],
    ]);

    // プラグの確認済み適合（model_fitments）→ 行の2行目は確認済みの型番が出る
    App\Models\ModelFitment::create([
        'bike_model_id' => $model->id,
        'task' => 'plug',
        'frame_code' => '',
        'year_range' => '',
        'recommended_part_no' => 'CR8HSA',
        'verified_at' => '2026-12-01',
    ]);

    $part = EbayPart::create([
        'bike_model_id' => $model->id,
        'mpn' => '0947100230',
        'mpn_raw' => '09471-00230',
        'brand' => 'Suzuki',
        'category' => 'genuine',
        'source' => 'mpn',
        'live_count' => 1,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);
    $part->sources()->create([
        'item_id' => 'v1|plugbadge|0',
        'title' => '09471-00230 spark plug',
        'category_id' => '177958',
        'category_path' => '6000|6028|10063|177958',
        'item_web_url' => 'https://www.ebay.com/itm/plugbadge',
        'is_live' => true,
        'checked_at' => now(),
    ]);

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();

    // 確認済みの型番が2行目に出て、eBayの品番はバッジだけ
    expect($html)->toContain('CR8HSA')
        ->toContain('純正品番 1件')
        ->not->toContain('09471-00230');
});

it('eBayの品番から国内（楽天・Yahoo!）の価格比較へ内部リンクを出す', function () {
    $model = pageModel();
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();

    // ★ 品番は keyword ではなく partnum で送る（比較ページ側で当日スナップショットが効く）
    expect($html)->toContain('国内の価格を比較')
        ->toContain('partnum=13370-31010')
        ->toContain('ref=ebay-parts');
});
