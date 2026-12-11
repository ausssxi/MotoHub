<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Models\PartPriceSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * 品番ページ /parts/number/{品番}
 *
 * 見張ること:
 *   1. 中身はDBだけで作る（モールAPIを1回も叩かない）
 *   2. 適合車種・価格の記録・商品・eBayの出品を出す
 *   3. 中身が何も無い品番は404（薄いページを作らない）
 *   4. index にするのは「適合車種1件以上 ＋（価格の記録3日以上 または 商品3件以上）」だけ
 *   5. 区切り無し・小文字のURLは、正規の形へ301
 *   6. 画像は config でモールごとに止められる
 */

uses(RefreshDatabase::class);

function pnMaker(): Manufacturer
{
    return Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);
}

function pnModel(string $name = 'CBR250RR', string $slug = 'cbr250rr'): BikeModel
{
    return BikeModel::forceCreate([
        'manufacturer_id' => pnMaker()->id,
        'name' => $name,
        'display_name' => $name,
        'slug' => $slug,
        'displacement' => 249,
    ]);
}

/** ebay_parts に1件（根拠の出品つき＝画面に出る状態） */
function pnEbayPart(BikeModel $model, string $raw = '16211-KAZ-000', array $overrides = []): EbayPart
{
    $part = EbayPart::create(array_merge([
        'bike_model_id' => $model->id,
        'mpn' => EbayPart::normalize($raw),
        'mpn_raw' => $raw,
        'brand' => 'Honda',
        'category' => 'genuine',
        'source' => 'title',
        'live_count' => 1,
        'is_hidden' => false,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ], $overrides));

    $part->sources()->create([
        'item_id' => 'v1|'.bin2hex(random_bytes(4)).'|0',
        'title' => 'HONDA Genuine CBR250RR Insulator '.$raw,
        'item_web_url' => 'https://www.ebay.com/itm/123456789',
        'image_url' => 'https://i.ebayimg.com/images/g/abc/s-l500.jpg',
        'price_value' => 25.00,
        'price_currency' => 'USD',
        'is_live' => true,
        'checked_at' => now(),
    ]);

    return $part;
}

/** part_price_snapshots に1日ぶん */
function pnSnapshot(string $code, string $date, int $cheapest, array $items = []): PartPriceSnapshot
{
    return PartPriceSnapshot::create([
        'code' => $code,
        'version' => config('part_price_compare.version', 'v1'),
        'snapshot_date' => $date,
        'payload' => ['items' => $items, 'obtained' => ['rakuten' => true, 'yahoo' => true]],
        'rakuten_count' => count(array_filter($items, fn ($i) => ($i['mall'] ?? '') === 'rakuten')),
        'yahoo_count' => count(array_filter($items, fn ($i) => ($i['mall'] ?? '') === 'yahoo')),
        'cheapest_price' => $cheapest,
        'fetched_at' => now(),
    ]);
}

function pnItem(string $mall, int $price, array $overrides = []): array
{
    return array_merge([
        'mall' => $mall,
        'name' => 'ホンダ純正 インシュレーター 16211-KAZ-000',
        'price' => $price,
        'image' => 'https://thumbnail.image.rakuten.co.jp/x.jpg',
        'url' => 'https://item.rakuten.co.jp/shop/'.$price.'/',
        'shop' => 'テスト商店',
        'shipping' => 'extra',
        'is_genuine' => true,
    ], $overrides);
}

beforeEach(function () {
    Cache::flush();
    // ★ このページはモールAPIを叩かないので、通信が起きたらテストを落とす
    Http::preventStrayRequests();
});

it('適合車種・価格・商品・eBayの出品を出し、APIは叩かない', function () {
    $model = pnModel();
    pnEbayPart($model);
    pnSnapshot('16211-KAZ-000', now()->toDateString(), 1540, [pnItem('rakuten', 1571), pnItem('yahoo', 1540)]);

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('16211-KAZ-000')
        // 自前の1行（他店の商品説明は出さない）
        ->toContain('ホンダ純正 インシュレーター')
        // 適合車種
        ->toContain('CBR250RR')
        ->toContain('パーツ・品番一覧')
        // 価格の記録
        ->toContain('&yen;1,540')
        ->toContain('送料は含みません')
        // eBay枠
        ->toContain('eBayで出品中')
        ->toContain('MotoHubは適合を確認していません')
        // 価格を取らない相手はリンクだけ
        ->toContain('monotaro.com')
        ->toContain('moto.customjapan.net');
});

it('中身が何も無い品番は404', function () {
    $this->get('/parts/number/99999-ZZZ-999')->assertNotFound();
});

it('index の条件を満たさないページは noindex', function () {
    $model = pnModel();
    pnEbayPart($model);
    // 価格の記録1日・商品1件 → どちらの条件も満たさない
    pnSnapshot('16211-KAZ-000', now()->toDateString(), 1540, [pnItem('rakuten', 1540)]);

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('noindex, follow');
});

it('価格の記録が3日ぶんあれば index にする', function () {
    $model = pnModel();
    pnEbayPart($model);
    foreach ([0, 1, 2] as $i) {
        pnSnapshot('16211-KAZ-000', now()->subDays($i)->toDateString(), 1540 + $i, [pnItem('rakuten', 1540 + $i)]);
    }

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->not->toContain('noindex')
        // canonical は正規の形
        ->toContain('/parts/number/16211-KAZ-000');
});

it('商品が3件あれば index にする（価格の記録が1日でも）', function () {
    $model = pnModel();
    pnEbayPart($model);
    pnSnapshot('16211-KAZ-000', now()->toDateString(), 1540, [
        pnItem('rakuten', 1571), pnItem('rakuten', 1600), pnItem('yahoo', 1540),
    ]);

    expect($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent())->not->toContain('noindex');
});

it('区切り無し・小文字のURLは正規の形へ301', function () {
    $model = pnModel();
    pnEbayPart($model);

    $this->get('/parts/number/16211KAZ000')->assertRedirect('/parts/number/16211-KAZ-000');
    $this->get('/parts/number/16211-kaz-000')->assertRedirect('/parts/number/16211-KAZ-000');
});

it('確認済み品番（model_parts）からも適合車種を引く', function () {
    $model = pnModel('CB400SF', 'cb400sf');
    ModelPart::create([
        'bike_model_id' => $model->id,
        'system' => 'engine',
        'name_ja' => 'インシュレーター',
        'maker' => 'ホンダ',
        'kind' => 'genuine',
        'part_number' => '16211-KAZ-000',
        'part_number_normalized' => ModelPart::normalizePartNumber('16211-KAZ-000'),
        'verified_at' => '2026-12-01',
    ]);

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('CB400SF');
});

it('複数の車種に付く品番は「共通の部品」と出す', function () {
    $a = pnModel('CBR250RR', 'cbr250rr');
    $b = pnModel('CBR400RR', 'cbr400rr');
    pnEbayPart($a);
    pnEbayPart($b);

    expect($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent())
        ->toContain('2車種に共通');
});

it('config で楽天の画像を止められる', function () {
    config(['part_number_page.images.rakuten' => false]);

    $model = pnModel();
    pnEbayPart($model);
    pnSnapshot('16211-KAZ-000', now()->toDateString(), 1540, [pnItem('rakuten', 1540)]);

    expect($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent())
        ->not->toContain('thumbnail.image.rakuten.co.jp');
});

// ─────────────────────────────── 純正と社外・互換品の分離

it('商品を「純正」と「社外・互換品」に分けて出す', function () {
    $model = pnModel();
    pnEbayPart($model);
    pnSnapshot('16211-KAZ-000', now()->toDateString(), 900, [
        pnItem('rakuten', 1571, ['name' => 'ホンダ純正 インシュレーター 16211-KAZ-000', 'shop' => 'ヒロチー商事']),
        pnItem('rakuten', 900, ['name' => 'Motoforti インテークマニホールド CBR250に対応 16211-KAZ-000', 'shop' => 'ソウテン']),
        pnItem('yahoo', 1540, ['name' => 'ホンダ純正 16211-KAZ-000 インシュレーター', 'shop' => 'バイクマン']),
    ]);

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('純正')
        ->toContain('社外・互換品')
        ->toContain('純正品番に「対応」と書かれた商品です');
});

it('価格は「純正の最安」と「全体の最安」を分けて出す', function () {
    $model = pnModel();
    pnEbayPart($model);
    pnSnapshot('16211-KAZ-000', now()->toDateString(), 900, [
        pnItem('rakuten', 900, ['name' => '【互換品】インマニ 16211-KAZ-000 対応', 'shop' => 'ゼブランドショップ']),
        pnItem('rakuten', 1571, ['name' => 'ホンダ純正 インシュレーター 16211-KAZ-000', 'shop' => 'ヒロチー商事']),
    ]);

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('純正の最安')
        ->toContain('&yen;1,571')
        // 全体の最安（社外込み）は別に添える
        ->toContain('&yen;900')
        ->toContain('社外・互換品を含みます');
});

it('純正が見つからない品番は「社外・互換品を含む最安」と書く', function () {
    $model = pnModel();
    pnEbayPart($model);
    pnSnapshot('16211-KAZ-000', now()->toDateString(), 900, [
        pnItem('rakuten', 900, ['name' => 'uxcell インテークマニホールド 16211-KAZ-000 対応', 'shop' => 'uxcell japan']),
    ]);

    expect($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent())
        ->toContain('純正は見つかりませんでした');
});

// ─────────────────────────────── 世代（型式）の確かさ3段

it('ホンダ品番の中央3桁から、使われる型式を引ける', function () {
    config(['honda_parts_codes' => ['KAZ' => ['MC22', 'NC31', 'NC39'], 'K64' => ['MC51']]]);

    expect(App\Support\HondaPartsCode::of('16211-KAZ-000'))->toBe('KAZ')
        ->and(App\Support\HondaPartsCode::of('16211kaz000'))->toBe(null)   // 区切りが無い形は読まない
        ->and(App\Support\HondaPartsCode::of('5YR-H5540-00'))->toBe(null); // ヤマハの形

    expect(App\Support\HondaPartsCode::frameCodes('16211-KAZ-000'))->toBe(['MC22', 'NC31', 'NC39'])
        // 表に無い中央3桁は null（「分からない」。違うとは言わない）
        ->and(App\Support\HondaPartsCode::frameCodes('30510-KT7-023'))->toBeNull();

    expect(App\Support\HondaPartsCode::matches('16211-KAZ-000', ['NC31']))->toBeTrue()
        ->and(App\Support\HondaPartsCode::matches('22210-K64-305', ['NC31']))->toBeFalse()
        ->and(App\Support\HondaPartsCode::matches('30510-KT7-023', ['NC31']))->toBeNull();
});

it('型式が一致する車種と、要確認の車種を分けて出す', function () {
    config([
        'honda_parts_codes' => ['KAZ' => ['MC22', 'NC31', 'NC39']],
        'ebay_model_aliases' => [
            'cbr250rr-mc51' => ['aliases' => ['CBR250RR', 'MC51']],
            'cb400super-four' => [
                'aliases' => ['CB400SUPER FOUR', 'CB400SF', 'NC31'],
                'frame_years' => ['NC31' => [1992, 1998]],
            ],
        ],
    ]);

    // 型式が合う車種（NC31）と、合わない車種（MC51）
    $ok = pnModel('CB400SF', 'cb400super-four');
    $ok->forceFill(['model_code' => 'ホンダ・NC31'])->save();
    $ng = pnModel('CBR250RR', 'cbr250rr-mc51');
    $ng->forceFill(['model_code' => 'ホンダ・8BK-MC51'])->save();

    pnEbayPart($ok);
    pnEbayPart($ng);

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('型式が一致')
        ->toContain('要確認')
        // 合わない車種は消さず、理由を添える
        ->toContain('MC22・NC31・NC39 向けとして記録しています');
});

it('確認済みの車種は「MotoHubで確認済み」に入る', function () {
    $model = pnModel('CB400SF', 'cb400sf');
    ModelPart::create([
        'bike_model_id' => $model->id,
        'system' => 'engine',
        'name_ja' => 'インシュレーター',
        'maker' => 'ホンダ',
        'kind' => 'genuine',
        'part_number' => '16211-KAZ-000',
        'part_number_normalized' => ModelPart::normalizePartNumber('16211-KAZ-000'),
        'verified_at' => '2026-12-01',
    ]);

    expect($this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent())
        ->toContain('MotoHubで確認済み')
        ->toContain('実物やパーツリストで確かめたものです');
});

it('6時間より古いeBayの出品は出さない（規約8.1(c)）', function () {
    $model = pnModel();
    $part = pnEbayPart($model);
    $part->sources()->update(['checked_at' => now()->subHours(7)]);
    Cache::flush();

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    // 出品の情報（タイトル・価格・画像）は出さない
    expect($html)->not->toContain('eBayで出品中')
        ->not->toContain('i.ebayimg.com')
        // 「この品番が付く車種」はMotoHub側のデータなので残る。ただし価格も商品も無いので noindex
        ->toContain('CBR250RR')
        ->toContain('noindex, follow');
});

// ------------------------------------------------------------------
// 同じ車種のほかの部品（品番ページ同士をつなぐ内部リンク）
// ------------------------------------------------------------------

/** 確認済みの部品を1件足す（確認済み＝confidence verified になる） */
function pnVerifiedPart(BikeModel $model, string $number, string $name = 'インシュレーター'): ModelPart
{
    return ModelPart::create([
        'bike_model_id' => $model->id,
        'system' => 'engine',
        'name_ja' => $name,
        'maker' => 'ホンダ',
        'kind' => 'genuine',
        'part_number' => $number,
        'part_number_normalized' => ModelPart::normalizePartNumber($number),
        'verified_at' => '2026-12-01',
    ]);
}

it('確認済みの車種の、ほかの品番をリンクで出す（自分自身は出さない）', function () {
    $model = pnModel('CB400SF', 'cb400sf');
    pnVerifiedPart($model, '16211-KAZ-000');
    pnVerifiedPart($model, '17210-KAZ-900', 'エアクリーナー');

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('同じ車種のほかの部品')
        ->toContain('href="'.route('parts.number', ['code' => '17210-KAZ-900']).'"')
        ->toContain('エアクリーナー');

    // 自分自身は出さない（canonical では自分のURLが出るので、枠の中身で見る）
    $related = app(\App\Services\Parts\PartNumberPageService::class)->page('16211-KAZ-000')['related'];

    expect(collect($related)->pluck('code')->all())->toBe(['17210-KAZ-900']);
});

it('要確認の車種からは、ほかの部品を出さない', function () {
    // eBayの出品だけが根拠＝confidence は要確認（この品番が付くかを確かめていない）
    $model = pnModel('CBR250RR', 'cbr250rr-unconfirmed');
    pnEbayPart($model, '16211-KAZ-000');
    pnEbayPart($model, '17210-KAZ-900');

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('要確認')
        ->not->toContain('同じ車種のほかの部品');
});

it('ほかの部品は最大10件まで', function () {
    $model = pnModel('CB400SF', 'cb400sf');
    pnVerifiedPart($model, '16211-KAZ-000');

    for ($i = 1; $i <= 14; $i++) {
        pnVerifiedPart($model, '17210-KAZ-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), '部品'.$i);
    }

    $page = app(\App\Services\Parts\PartNumberPageService::class)->page('16211-KAZ-000');

    expect($page['related'])->toHaveCount(10)
        ->and(collect($page['related'])->pluck('code'))->not->toContain('16211-KAZ-000');
});

it('品番ページを開けない品番は、ほかの部品に出さない', function () {
    $model = pnModel('CB400SF', 'cb400sf');
    pnVerifiedPart($model, '16211-KAZ-000');

    // verified_at が無い行は適合車種を作れない＝その品番のページは開けない
    ModelPart::create([
        'bike_model_id' => $model->id,
        'system' => 'engine',
        'name_ja' => 'ガスケット',
        'maker' => 'ホンダ',
        'kind' => 'genuine',
        'part_number' => '19999-KAZ-999',
        'part_number_normalized' => ModelPart::normalizePartNumber('19999-KAZ-999'),
        'verified_at' => null,
    ]);

    $service = app(\App\Services\Parts\PartNumberPageService::class);
    $page = $service->page('16211-KAZ-000');

    expect($page['related'])->toBe([])
        // 実際にそのページは404（＝リンクを作らなかったのは正しい）
        ->and($service->page('19999-KAZ-999'))->toBeNull();
});

// ------------------------------------------------------------------
// この品番を使った記事（model_parts.blog_post_id）
// ------------------------------------------------------------------

it('この品番を使った記事を出す（公開済みだけ）', function () {
    $model = pnModel('CB400SF', 'cb400sf');
    $author = \App\Models\User::factory()->create(['role' => 'admin']);

    $published = \App\Models\BlogPost::create([
        'author_id' => $author->id,
        'title' => 'CB400SFのインシュレーター交換',
        'slug' => 'cb400sf-insulator',
        'body' => '本文',
        'status' => 'published',
        'published_at' => now()->subDay(),
    ]);

    $draft = \App\Models\BlogPost::create([
        'author_id' => $author->id,
        'title' => '下書きの記事',
        'slug' => 'cb400sf-draft',
        'body' => '本文',
        'status' => 'draft',
    ]);

    pnVerifiedPart($model, '16211-KAZ-000')->update(['blog_post_id' => $published->id]);
    pnVerifiedPart($model, '17210-KAZ-900', 'エアクリーナー')->update(['blog_post_id' => $draft->id]);

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('この品番を使った記事')
        ->toContain('CB400SFのインシュレーター交換')
        ->toContain(route('blog.show', 'cb400sf-insulator'))
        // 下書きは出さない（別の品番に紐づけたもの）
        ->not->toContain('下書きの記事');
});

// ------------------------------------------------------------------
// ホンダのパーツコードが別世代の品番は取り込まない（0-B）
// ------------------------------------------------------------------

it('パーツコードがその車種の型式と違う品番は、見直しで消える', function () {
    // 表に無いあいだは消さない（分からないものは消さない）
    $monkey = pnModel('モンキー', 'monkey-test');
    $monkey->forceFill(['displacement' => 49, 'model_code' => 'ホンダ・JBH-AB27'])->save();
    config([
        'ebay_model_aliases' => ['monkey-test' => ['Monkey', 'AB27']],
        // ★ 本物の表には K26 が入っているので、「表に無いとき」を作るために空にする
        'honda_parts_codes' => [],
    ]);

    pnEbayPart($monkey, '43251-K26-900');

    $this->artisan('parts:ebay-recheck')
        ->doesntExpectOutputToContain('パーツコードが別世代')
        ->assertSuccessful();

    // 表に入れると「別世代」として消える側に回る（dry-run なので消さない）
    config(['honda_parts_codes' => ['K26' => ['JB02', 'JB03', 'JB05']]]);

    $this->artisan('parts:ebay-recheck')
        ->expectsOutputToContain('パーツコードが別世代')
        ->assertSuccessful();

    expect(EbayPart::count())->toBe(1);   // dry-run は消さない
});

it('パーツコードが一致する車種の品番は消さない', function () {
    $m125 = pnModel('モンキー125', 'monkey-125-test');
    $m125->forceFill(['displacement' => 124, 'model_code' => 'ホンダ・2BJ-JB02'])->save();
    config([
        'ebay_model_aliases' => ['monkey-125-test' => ['Monkey 125', 'JB02']],
        'honda_parts_codes' => ['K26' => ['JB02', 'JB03', 'JB05']],
    ]);

    pnEbayPart($m125, '43251-K26-900');

    $this->artisan('parts:ebay-recheck')
        ->doesntExpectOutputToContain('パーツコードが別世代')
        ->assertSuccessful();
});

it('年式で絞らない型式（別世代も含む全部）で照合する', function () {
    // CB400SF は販売年が分からないので generationCodes は NC42 だけになる。
    // 年式で絞った型式で照合すると、NC31/NC39 向けの品番（KAZ）まで消えてしまう
    $model = pnModel('CB400SF', 'cb400super-four-test');
    $model->forceFill(['model_code' => 'ホンダ・2BL-NC42'])->save();
    config([
        'ebay_model_aliases' => ['cb400super-four-test' => [
            'aliases' => ['CB400SF', 'NC31', 'NC39', 'NC42'],
            'frame_years' => ['NC31' => [1992, 1998], 'NC39' => [1999, 2007], 'NC42' => [2008, null]],
        ]],
        'honda_parts_codes' => ['KAZ' => ['MC22', 'NC31', 'NC39']],
    ]);

    $frameYears = app(\App\Services\Parts\ModelFrameYears::class);

    expect($frameYears->allFrameCodes($model))->toContain('NC42', 'NC31', 'NC39')
        ->and($frameYears->generationCodes($model))->toBe(['NC42'])
        ->and(app(\App\Services\Parts\EbayPartClassifier::class)
            ->partCodeIsForOtherGeneration('16211-KAZ-000', $frameYears->allFrameCodes($model)))->toBeFalse();
});

// ------------------------------------------------------------------
// まとめ売りの数え方（同じ品番が複数の車種に付いても、まとめ売りにしない）
// ------------------------------------------------------------------

it('同じ出品・同じ品番が複数の車種に付いていても、まとめ売りにしない', function () {
    config(['ebay_model_aliases' => [
        'mt-25-test' => ['MT-25'],
        'yzf-r25-test' => ['YZF-R25'],
    ]]);

    $itemId = 'v1|8001|0';
    $title = 'YAMAHA Genuine MT-25 YZF-R25 Bearing 93399-99932 93399-999Y3';

    // 2車種 × 2品番 ＝ 4行。品番は2つなので「まとめ売り（3つ以上）」ではない
    foreach (['mt-25-test' => 'MT-25', 'yzf-r25-test' => 'YZF-R25'] as $slug => $name) {
        $model = BikeModel::forceCreate([
            'manufacturer_id' => Manufacturer::where('slug', 'yamaha')->first()?->id
                ?? Manufacturer::forceCreate(['name' => 'ヤマハ', 'slug' => 'yamaha'])->id,
            'name' => $name,
            'display_name' => $name,
            'slug' => $slug,
            'displacement' => 249,
        ]);

        foreach (['93399-99932', '93399-999Y3'] as $raw) {
            $part = EbayPart::create([
                'bike_model_id' => $model->id,
                'mpn' => EbayPart::normalize($raw),
                'mpn_raw' => $raw,
                'brand' => 'Yamaha',
                'category' => 'genuine',
                'source' => 'title',
                'live_count' => 1,
                'is_hidden' => false,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]);

            $part->sources()->create([
                'item_id' => $itemId,
                'title' => $title,
                'item_web_url' => 'https://www.ebay.com/itm/8001',
                'price_value' => 20.00,
                'price_currency' => 'USD',
                'is_live' => true,
                'checked_at' => now(),
            ]);
        }
    }

    $this->artisan('parts:ebay-recheck')
        ->doesntExpectOutputToContain('まとめ売り')
        ->assertSuccessful();

    expect(EbayPart::count())->toBe(4);
});

it('1つの出品から3つ以上の品番が取れていれば、まとめ売りとして消す', function () {
    config(['ebay_model_aliases' => ['mt-25-test' => ['MT-25']]]);

    $model = BikeModel::forceCreate([
        'manufacturer_id' => Manufacturer::where('slug', 'yamaha')->first()?->id
            ?? Manufacturer::forceCreate(['name' => 'ヤマハ', 'slug' => 'yamaha'])->id,
        'name' => 'MT-25',
        'display_name' => 'MT-25',
        'slug' => 'mt-25-test',
        'displacement' => 249,
    ]);

    foreach (['93399-99932', '93399-999Y3', '90387-08029'] as $raw) {
        $part = EbayPart::create([
            'bike_model_id' => $model->id,
            'mpn' => EbayPart::normalize($raw),
            'mpn_raw' => $raw,
            'brand' => 'Yamaha',
            'category' => 'genuine',
            'source' => 'title',
            'live_count' => 1,
            'is_hidden' => false,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $part->sources()->create([
            'item_id' => 'v1|8002|0',
            'title' => 'YAMAHA MT-25 parts 93399-99932 93399-999Y3 90387-08029',
            'item_web_url' => 'https://www.ebay.com/itm/8002',
            'price_value' => 20.00,
            'price_currency' => 'USD',
            'is_live' => true,
            'checked_at' => now(),
        ]);
    }

    $this->artisan('parts:ebay-recheck')
        ->expectsOutputToContain('まとめ売り')
        ->assertSuccessful();
});

// ------------------------------------------------------------------
// 店ごとの価格（安い順・最安との差額）
//   ★ 楽天・Yahoo!のスナップショットだけ。eBayの価格は集計・比較に使わない（規約8.1(d)）
// ------------------------------------------------------------------

it('店ごとの価格を安い順に並べ、最安との差額を出す', function () {
    $model = pnModel();
    pnEbayPart($model);

    pnSnapshot('16211-KAZ-000', today()->toDateString(), 2800, [
        pnItem('rakuten', 3600, ['shop' => 'バイク館', 'url' => 'https://item.rakuten.co.jp/a/1/']),
        pnItem('rakuten', 2800, ['shop' => 'パーツ屋', 'url' => 'https://item.rakuten.co.jp/b/1/', 'postage_flag' => 0]),
        pnItem('yahoo', 3200, ['shop' => 'ヤフー店', 'url' => 'https://store.shopping.yahoo.co.jp/c/1']),
    ]);

    $page = app(\App\Services\Parts\PartNumberPageService::class)->page('16211-KAZ-000');
    $rows = $page['shops']['rows'];

    expect($page['shops']['shop_count'])->toBe(3)
        ->and($page['shops']['cheapest'])->toBe(2800)
        // 安い順
        ->and(array_column($rows, 'shop'))->toBe(['パーツ屋', 'ヤフー店', 'バイク館'])
        // 最安との差額
        ->and(array_column($rows, 'diff'))->toBe([0, 400, 800])
        ->and($rows[0]['postage_included'])->toBeTrue()
        ->and($rows[1]['mall_label'])->toBe('Yahoo!ショッピング');

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('店ごとの価格')
        ->toContain('パーツ屋')
        ->toContain('+¥400')
        ->toContain('送料込み');
});

it('同じ店の商品が複数あれば、その店のいちばん安いものだけ出す', function () {
    $model = pnModel();
    pnEbayPart($model);

    pnSnapshot('16211-KAZ-000', today()->toDateString(), 2500, [
        pnItem('rakuten', 3600, ['shop' => 'バイク館']),
        pnItem('rakuten', 2500, ['shop' => 'バイク館']),
        pnItem('yahoo', 3000, ['shop' => 'ヤフー店']),
    ]);

    $rows = app(\App\Services\Parts\PartNumberPageService::class)->page('16211-KAZ-000')['shops']['rows'];

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray(['shop' => 'バイク館', 'price' => 2500, 'diff' => 0]);
});

it('eBayの出品の価格は、店ごとの価格に入れない（規約8.1(d)）', function () {
    $model = pnModel();
    // eBayの出品は1件だけ（価格 $25）。スナップショットには楽天の1店だけ
    pnEbayPart($model);

    pnSnapshot('16211-KAZ-000', today()->toDateString(), 3600, [
        pnItem('rakuten', 3600, ['shop' => 'バイク館']),
        // ★ 万一スナップショットにebayの行が混ざっても集計に入れない
        pnItem('ebay', 1000, ['shop' => 'ebay seller']),
    ]);

    $page = app(\App\Services\Parts\PartNumberPageService::class)->page('16211-KAZ-000');

    expect($page['shops']['shop_count'])->toBe(1)
        ->and($page['shops']['cheapest'])->toBe(3600)
        ->and(array_column($page['shops']['rows'], 'shop'))->not->toContain('ebay seller');

    // 1店だけなら差額の表は出さない
    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->not->toContain('店ごとの価格');
});

it('価格が無い商品は店ごとの価格に入れない', function () {
    $model = pnModel();
    pnEbayPart($model);

    pnSnapshot('16211-KAZ-000', today()->toDateString(), 3000, [
        pnItem('rakuten', 3000, ['shop' => 'バイク館']),
        pnItem('rakuten', 0, ['shop' => '価格なし店']),
        pnItem('yahoo', 3100, ['shop' => '', 'shop_code' => 'y-1']),
    ]);

    $rows = app(\App\Services\Parts\PartNumberPageService::class)->page('16211-KAZ-000')['shops']['rows'];

    expect(array_column($rows, 'shop'))->toBe(['バイク館', '（店名なし）']);
});

// ------------------------------------------------------------------
// 純正の最安の推移（グラフ）
//   ★ 3日分たまってから出す。楽天・Yahoo!だけ（eBayの価格は使わない）
// ------------------------------------------------------------------

it('純正の最安の推移を日ごとに出す（社外の価格は混ぜない）', function () {
    $model = pnModel();
    pnEbayPart($model);

    // 3日分。各日に純正と社外（もっと安い）を入れる
    foreach ([['2026-12-09', 3600, 1200], ['2026-12-10', 3400, 1100], ['2026-12-11', 3500, 1000]] as [$date, $genuine, $after]) {
        pnSnapshot('16211-KAZ-000', $date, $after, [
            pnItem('rakuten', $genuine, ['shop' => 'バイク館', 'is_genuine' => true,
                'name' => 'ホンダ純正 インシュレーター 16211-KAZ-000']),
            pnItem('yahoo', $after, ['shop' => '互換品店', 'is_genuine' => false,
                'name' => '互換 インシュレーター 16211-KAZ-000 対応']),
        ]);
    }

    $page = app(\App\Services\Parts\PartNumberPageService::class)->page('16211-KAZ-000');

    // 古い順・純正の最安だけ
    expect($page['history_genuine'])->toBe([
        ['date' => '2026-12-09', 'price' => 3600],
        ['date' => '2026-12-10', 'price' => 3400],
        ['date' => '2026-12-11', 'price' => 3500],
    ]);

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->toContain('純正の最安の推移')
        ->toContain('3日分')
        ->toContain('いちばん安い日 &yen;3,400')
        // 全体の最安（社外を含む）の表は別に出す
        ->toContain('全体の最安');
});

it('2日分しかない品番はグラフを出さない', function () {
    $model = pnModel();
    pnEbayPart($model);

    foreach ([['2026-12-10', 3400], ['2026-12-11', 3500]] as [$date, $price]) {
        pnSnapshot('16211-KAZ-000', $date, $price, [
            pnItem('rakuten', $price, ['shop' => 'バイク館', 'is_genuine' => true]),
        ]);
    }

    $page = app(\App\Services\Parts\PartNumberPageService::class)->page('16211-KAZ-000');

    expect($page['history_genuine'])->toHaveCount(2);

    $html = $this->get('/parts/number/16211-KAZ-000')->assertOk()->getContent();

    expect($html)->not->toContain('純正の最安の推移');
});

it('eBayの価格は推移に使わない（規約8.1(d)）／純正が無い日は点を打たない', function () {
    $model = pnModel();
    pnEbayPart($model);

    pnSnapshot('16211-KAZ-000', '2026-12-09', 1000, [
        // 社外だけの日（純正が無い）
        pnItem('rakuten', 1000, ['shop' => '互換品店', 'is_genuine' => false]),
    ]);
    pnSnapshot('16211-KAZ-000', '2026-12-10', 500, [
        // 万一 ebay の行が混ざっても使わない
        pnItem('ebay', 500, ['shop' => 'ebay seller', 'is_genuine' => true]),
        pnItem('rakuten', 3400, ['shop' => 'バイク館', 'is_genuine' => true]),
    ]);

    $page = app(\App\Services\Parts\PartNumberPageService::class)->page('16211-KAZ-000');

    expect($page['history_genuine'])->toBe([
        ['date' => '2026-12-10', 'price' => 3400],
    ]);
});

it('スナップショットを取り直すコマンドは、既定 dry-run で品番ページのある品番だけを選ぶ', function () {
    $model = pnModel();
    pnEbayPart($model, '16211-KAZ-000');

    // 今日ぶんが既にある品番は飛ばす
    pnSnapshot('16211-KAZ-000', today()->toDateString(), 3000, [
        pnItem('rakuten', 3000, ['shop' => 'バイク館']),
    ]);

    $this->artisan('parts:price-snapshots')
        ->expectsOutputToContain('[dry-run]')
        ->expectsOutputToContain('取る品番がありません')
        ->assertSuccessful();

    // 昨日までの分しか無ければ対象になる
    PartPriceSnapshot::query()->update(['snapshot_date' => today()->subDay()->toDateString()]);

    $this->artisan('parts:price-snapshots --limit=5')
        ->expectsOutputToContain('16211-KAZ-000')
        ->expectsOutputToContain('dry-run です。取得していません')
        ->assertSuccessful();

    // dry-run なのでスナップショットは増えない
    expect(PartPriceSnapshot::count())->toBe(1);
});

it('スナップショット取りは未取得と系列ありを半々に取る（全品番に順番が回る）', function () {
    $model = pnModel();

    // 系列がある品番を4つ（最後に取った日をずらす）＋未取得を4つ
    foreach ([['11111-K01-000', 5, 1], ['11111-K02-000', 5, 3], ['11111-K03-000', 2, 2], ['11111-K04-000', 2, 4]] as [$code, $days, $agoDays]) {
        pnEbayPart($model, $code);
        for ($i = 0; $i < $days; $i++) {
            pnSnapshot($code, today()->subDays($agoDays + $i)->toDateString(), 1000, [
                pnItem('rakuten', 1000, ['shop' => 'バイク館']),
            ]);
        }
    }

    foreach (['22222-K01-000', '22222-K02-000', '22222-K03-000', '22222-K04-000'] as $code) {
        pnEbayPart($model, $code);
    }

    config(['part_number_page.snapshot.fresh_share' => 0.5]);

    // ★ expectsOutputToContain は1つの期待で1行を使い切るので、1行ぶんをまとめて当てる
    $this->artisan('parts:price-snapshots --limit=4')
        ->expectsOutputToContain('内訳: 未取得 4件（今日は2件） / 系列あり 4件（今日は2件。うち3日未満 2件）')
        ->assertSuccessful();

    // 系列ありの中は「3日未満 → 最後に取った日が古い順」
    $this->artisan('parts:price-snapshots --limit=2')
        ->expectsOutputToContain('11111-K04-000')   // 2日ぶん・最後が4日前（いちばん古い）
        ->assertSuccessful();
});

it('片方が足りなければもう片方で埋める', function () {
    $model = pnModel();

    // 未取得が1件しか無い（系列ありは3件）
    foreach (['11111-K01-000', '11111-K02-000', '11111-K03-000'] as $code) {
        pnEbayPart($model, $code);
        pnSnapshot($code, today()->subDay()->toDateString(), 1000, [
            pnItem('rakuten', 1000, ['shop' => 'バイク館']),
        ]);
    }
    pnEbayPart($model, '22222-K01-000');

    config(['part_number_page.snapshot.fresh_share' => 0.5]);

    $this->artisan('parts:price-snapshots --limit=4')
        ->expectsOutputToContain('内訳: 未取得 1件（今日は1件） / 系列あり 3件（今日は3件。うち3日未満 3件）')
        ->assertSuccessful();
});

it('記号が混ざった品番は、見直しで消え、スナップショットの対象にもしない', function () {
    $model = pnModel();

    // 取り込みが崩れた行（本番で見つかった「2MP1147$29」）
    pnEbayPart($model, '2MP1147$29');
    // まともな品番も1つ
    pnEbayPart($model, '16211-KAZ-000');

    config(['ebay_model_aliases' => ['cbr250rr' => ['CBR250RR']]]);

    // 見直しでは「品番の形をしていない」として消える側に回る（dry-run なので消さない）
    $this->artisan('parts:ebay-recheck --show=10')
        ->expectsOutputToContain('品番の形をしていない')
        ->assertSuccessful();

    // スナップショットの対象にも入れない（無駄なAPI呼び出しをしない）
    $this->artisan('parts:price-snapshots --limit=10')
        ->expectsOutputToContain('16211-KAZ-000')
        ->doesntExpectOutputToContain('2MP1147')
        ->assertSuccessful();

    expect(EbayPart::count())->toBe(2);   // dry-run なので消えていない
});

it('余計な文字が付いただけの品番は、捨てずに整形して残す', function () {
    $model = pnModel();

    // 本番の見直しで見つかった形（長いハイフン／目に見えない文字／後ろの括弧書き／先頭の _）
    $cases = [
        "BK6\u{2013}W001A-00" => 'BK6-W001A-00',
        "\u{200E}99994-1040" => '99994-1040',
        '21160-1088（21160-0555）' => '21160-1088',
        "14073-1485(\u{00D7}2)" => '14073-1485',
        '301-35-10010(5)' => '301-35-10010',
        '_MCS-OF11-EB015' => 'MCS-OF11-EB015',
    ];

    foreach (array_keys($cases) as $raw) {
        pnEbayPart($model, $raw);
    }

    // 整形しても品番にならないもの（価格・セット）は消える側のまま
    pnEbayPart($model, '2MP1147$29');
    pnEbayPart($model, '16211-KAZ-000+16212-KAZ-000');

    config(['ebay_model_aliases' => ['cbr250rr' => ['CBR250RR']]]);

    $this->artisan('parts:ebay-recheck --show=20')
        ->expectsOutputToContain('整形して残す品番: 6件（dry-run）')
        ->assertSuccessful();

    // dry-run では直さない
    expect(EbayPart::where('mpn_raw', '_MCS-OF11-EB015')->exists())->toBeTrue();

    config(['ebay.apply_enabled' => true]);
    $this->artisan('parts:ebay-recheck --apply --show=20')->assertSuccessful();

    foreach ($cases as $raw => $clean) {
        expect(EbayPart::where('mpn_raw', $raw)->exists())->toBeFalse()
            ->and(EbayPart::where('mpn_raw', $clean)->exists())->toBeTrue()
            ->and(EbayPart::where('mpn', EbayPart::normalize($clean))->exists())->toBeTrue();
    }

    // 価格・セットの2件は消えている
    expect(EbayPart::where('mpn_raw', 'like', '%$%')->exists())->toBeFalse()
        ->and(EbayPart::where('mpn_raw', 'like', '%+%')->exists())->toBeFalse();
});

it('整形後の品番が同じ車種に既にあるときは、根拠の出品をそちらへ移す', function () {
    $model = pnModel();

    // ★ 括弧書きが付いた行は正規化後のキーが違うので、きれいな行と同時に存在できる。
    //   目に見えない文字だけの違いは正規化後が同じなので、DBの一意制約で同時に存在しない
    $good = pnEbayPart($model, '21160-1088');
    $broken = pnEbayPart($model, '21160-1088（21160-0555）');

    config(['ebay_model_aliases' => ['cbr250rr' => ['CBR250RR']], 'ebay.apply_enabled' => true]);

    expect(EbayPart::count())->toBe(2);

    $this->artisan('parts:ebay-recheck --apply')->assertSuccessful();

    // 崩れていた行は消え、出品は元の行に付く
    expect(EbayPart::count())->toBe(1)
        ->and(EbayPart::first()->mpn_raw)->toBe('21160-1088')
        ->and(EbayPart::first()->sources()->count())->toBe(2)
        ->and(EbayPart::find($broken->id))->toBeNull()
        ->and(EbayPart::find($good->id))->not->toBeNull();
});
