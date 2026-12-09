<?php

declare(strict_types=1);

use App\Services\Parts\Ebay\BrowseSource;
use App\Services\Parts\Ebay\EbayBrowseClient;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * parts:ebay-jdm-research（調査専用）の回帰テスト。
 *
 * ★ eBayには触らない（BrowseSource を差し替える）。
 * ★ 見張りたいのは5点:
 *     1. 検索条件（カテゴリ10063・新品・出品場所JP・{model} genuine / OEM）を必ず送る
 *     2. 品番ごとに 出品数・出品者数・最安/中央値/最高 を集計する
 *     3. 中央値の高い順に並び、カワサキには仕入れメモが付く
 *     4. 呼び出し上限を超えない（超えそうなら打ち切って、それまでの分を書き出す）
 *     5. DBには1行も書かない
 */

uses(RefreshDatabase::class);

/** 検索条件を記録し、決め打ちの出品を返す BrowseSource。 */
final class FakeJdmBrowseSource implements BrowseSource
{
    /** @var array<int, array<string, mixed>> 受け取った検索条件 */
    public array $calls = [];

    /** @var array<string, array<int, array<string, mixed>>> クエリ => 返す出品 */
    public array $itemsByQuery = [];

    /** @var array<string, array<string, mixed>> 出品ID => 明細（カタログ画像の確認用） */
    public array $itemDetails = [];

    /** @var array<int, string> 明細を取りに行った出品ID */
    public array $detailCalls = [];

    public function search(string $query, ?string $categoryId = null, array $compatibility = [], int $limit = 20, int $offset = 0, ?string $filter = null): array
    {
        $this->calls[] = ['q' => $query, 'category' => $categoryId, 'limit' => $limit, 'offset' => $offset, 'filter' => $filter];

        return [
            'items' => $this->itemsByQuery[$query] ?? [],
            'total' => count($this->itemsByQuery[$query] ?? []),
            'warnings' => [],
            'params' => [],
            'ok' => true,
            'error' => null,
        ];
    }

    public function checkConnection(): array
    {
        return ['ok' => true, 'status' => 200, 'message' => 'OK'];
    }

    public function getItem(string $itemId): ?array
    {
        return null;
    }

    public function fetchItem(string $itemId): array
    {
        $this->detailCalls[] = $itemId;

        $item = $this->itemDetails[$itemId] ?? null;

        return ['ok' => $item !== null, 'status' => $item !== null ? 200 : 404, 'gone' => false, 'item' => $item];
    }

    public function fetchItems(array $itemIds): array
    {
        return ['ok' => true, 'items' => [], 'gone' => [], 'unknown' => [], 'denied' => false, 'status' => null];
    }

    public function callsToday(): int
    {
        return count($this->calls);
    }

    public function label(): string
    {
        return 'テスト用の取得元';
    }

    public function isLive(): bool
    {
        return false;
    }
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function jdmItem(string $title, float $price, string $seller, ?float $shipping = 10.0, array $overrides = []): array
{
    $item = [
        'itemId' => 'v1|'.bin2hex(random_bytes(4)).'|0',
        'title' => $title,
        'price' => ['value' => (string) $price, 'currency' => 'USD'],
        'seller' => ['username' => $seller],
        'itemWebUrl' => 'https://www.ebay.com/itm/'.random_int(100000, 999999),
    ];

    if ($shipping !== null) {
        $item['shippingOptions'] = [['shippingCost' => ['value' => (string) $shipping, 'currency' => 'USD']]];
    }

    return array_merge($item, $overrides);
}

/** テスト用に車種を2つだけにし、Fake を取得元として使わせる。 */
function bindJdmSource(FakeJdmBrowseSource $fake): void
{
    config([
        'ebay_jdm_research.models' => [
            'ホンダ' => ['CB400SF'],
            'カワサキ' => ['Zephyr 400'],
        ],
        'ebay_jdm_research.usd_jpy' => 150.0,
    ]);

    // EbayBrowseClient は final でモックにできないので、コマンドが見る
    // BrowseSource の束ね先を差し替える（本番では束ねていない）。
    app()->instance(BrowseSource::class, $fake);
}

afterEach(function () {
    foreach (glob(storage_path('logs/ebay-jdm-research-test-*.tsv')) ?: [] as $f) {
        @unlink($f);
    }
    // 見積もりテキストはファイル名に日付しか入らないので、テストで作ったものは毎回消す
    foreach (glob(storage_path('logs/takei-quote-'.now()->format('Ymd').'-*.txt')) ?: [] as $f) {
        @unlink($f);
    }
});

it('カテゴリ・新品・出品場所JP と genuine / OEM の検索語を必ず送る', function () {
    $fake = new FakeJdmBrowseSource;
    bindJdmSource($fake);

    $out = storage_path('logs/ebay-jdm-research-test-queries.tsv');
    $this->artisan('parts:ebay-jdm-research --out='.$out)->assertSuccessful();

    expect(collect($fake->calls)->pluck('q')->all())->toBe([
        'CB400SF genuine', 'CB400SF OEM',
        'Zephyr 400 genuine', 'Zephyr 400 OEM',
    ]);

    foreach ($fake->calls as $call) {
        expect($call['category'])->toBe('10063')
            ->and($call['filter'])->toBe('conditions:{NEW},itemLocationCountry:JP');
    }
});

it('品番ごとに出品数・出品者数・最安/中央値/最高（送料込み）を集計する', function () {
    $fake = new FakeJdmBrowseSource;
    // 同じ品番を3件（うち2件は同じ出品者）＝出品3・出品者2
    $fake->itemsByQuery['CB400SF genuine'] = [
        jdmItem('Honda CB400SF Genuine Side Cover 83600-MY9-000 NEW', 100.0, 'seller_a', 10.0),
        jdmItem('CB400 Super Four OEM 83600-MY9-000 genuine part', 200.0, 'seller_a', 10.0),
        jdmItem('Genuine Honda 83600-MY9-000 for CB400SF', 300.0, 'seller_b', 10.0),
    ];
    bindJdmSource($fake);

    $out = storage_path('logs/ebay-jdm-research-test-agg.tsv');
    $this->artisan('parts:ebay-jdm-research --out='.$out)->assertSuccessful();

    $tsv = (string) file_get_contents($out);
    $row = collect(explode("\n", $tsv))->first(fn (string $l) => str_starts_with($l, '83600-MY9-000'));
    $cells = explode("\t", (string) $row);

    expect($cells[0])->toBe('83600-MY9-000')
        ->and($cells[1])->toBe('ホンダ')
        ->and($cells[2])->toBe('3')                 // 出品数
        ->and($cells[3])->toBe('2')                 // 出品者数
        // 送料込み: 110 / 210 / 310 ドル → 1ドル150円
        ->and($cells[4])->toBe((string) (int) round(110 * 150))
        ->and($cells[5])->toBe((string) (int) round(210 * 150))
        ->and($cells[6])->toBe((string) (int) round(310 * 150))
        ->and($cells[7])->toBe('110.00')
        ->and($cells[8])->toBe('210.00')
        ->and($cells[9])->toBe('310.00')
        ->and($cells[10])->toBe('CB400SF');
});

it('中央値の高い順に並び、カワサキには仕入れメモが付く', function () {
    $fake = new FakeJdmBrowseSource;
    $fake->itemsByQuery['CB400SF genuine'] = [
        jdmItem('Honda CB400SF genuine 83600-MY9-000', 50.0, 'seller_a', 0.0),
    ];
    $fake->itemsByQuery['Zephyr 400 genuine'] = [
        jdmItem('Kawasaki Zephyr 400 genuine 11060-1234 NEW', 400.0, 'seller_z', 0.0),
    ];
    bindJdmSource($fake);

    $out = storage_path('logs/ebay-jdm-research-test-sort.tsv');
    $this->artisan('parts:ebay-jdm-research --out='.$out)->assertSuccessful();

    $lines = collect(explode("\n", (string) file_get_contents($out)))
        ->reject(fn (string $l) => $l === '' || str_starts_with($l, '#') || str_starts_with($l, '品番'))
        ->values();

    // 中央値400ドルのカワサキが先、50ドルのホンダが後
    expect($lines[0])->toStartWith('11060-1234')
        ->and($lines[1])->toStartWith('83600-MY9-000');

    $kawasaki = explode("\t", $lines[0]);
    $honda = explode("\t", $lines[1]);

    expect($kawasaki[1])->toBe('カワサキ')
        ->and($kawasaki[11])->toBe('武井=定価・北島=扱いなし')
        ->and($honda[11])->toBe('');   // カワサキ以外にはメモを付けない
});

it('送料が応答に無い出品は商品価格だけで数え、件数をTSVに残す', function () {
    $fake = new FakeJdmBrowseSource;
    $fake->itemsByQuery['CB400SF genuine'] = [
        jdmItem('Honda CB400SF genuine 83600-MY9-000', 100.0, 'seller_a', null),
    ];
    bindJdmSource($fake);

    $out = storage_path('logs/ebay-jdm-research-test-ship.tsv');
    $this->artisan('parts:ebay-jdm-research --out='.$out)->assertSuccessful();

    $row = collect(explode("\n", (string) file_get_contents($out)))
        ->first(fn (string $l) => str_starts_with($l, '83600-MY9-000'));
    $cells = explode("\t", (string) $row);

    expect($cells[8])->toBe('100.00')   // 送料を0と断定せず商品価格のまま
        ->and($cells[12])->toBe('1');   // 送料不明の出品数
});

it('呼び出し上限を超えない（超えそうなら打ち切って、それまでの分を書き出す）', function () {
    $fake = new FakeJdmBrowseSource;
    $fake->itemsByQuery['CB400SF genuine'] = [
        jdmItem('Honda CB400SF genuine 83600-MY9-000', 100.0, 'seller_a', 0.0),
    ];
    bindJdmSource($fake);

    $out = storage_path('logs/ebay-jdm-research-test-cap.tsv');
    // 車種2 × 検索語2 = 4回ぶんあるが、上限1回で止める
    $this->artisan('parts:ebay-jdm-research --max-calls=1 --out='.$out)
        ->expectsOutputToContain('呼び出し上限')
        ->assertFailed();           // 打ち切りは異常終了として返す（気づけるように）

    expect($fake->calls)->toHaveCount(1)
        // 打ち切っても、そこまでの集計は書き出す
        ->and(file_exists($out))->toBeTrue()
        ->and((string) file_get_contents($out))->toContain('83600-MY9-000');
});

it('DBには1行も書かない', function () {
    $fake = new FakeJdmBrowseSource;
    $fake->itemsByQuery['CB400SF genuine'] = [
        jdmItem('Honda CB400SF genuine 83600-MY9-000', 100.0, 'seller_a', 0.0),
    ];
    bindJdmSource($fake);

    $before = [
        'parts' => \App\Models\EbayPart::count(),
        'sources' => \App\Models\EbayPartSource::count(),
    ];

    $this->artisan('parts:ebay-jdm-research --out='.storage_path('logs/ebay-jdm-research-test-nodb.tsv'))
        ->assertSuccessful();

    expect(\App\Models\EbayPart::count())->toBe($before['parts'])
        ->and(\App\Models\EbayPartSource::count())->toBe($before['sources']);
});

it('epid は検索結果から拾い、カタログ画像は代表1件の明細で確かめる', function () {
    $fake = new FakeJdmBrowseSource;
    $fake->itemsByQuery['CB400SF genuine'] = [
        // epid あり（カタログ画像あり）
        jdmItem('Honda CB400SF genuine 83600-MY9-000', 100.0, 'seller_a', 0.0,
            ['itemId' => 'item-with-epid', 'epid' => '240123456']),
        // 同じ品番の別出品（epidなし）＝epid付き出品数は1のまま
        jdmItem('Honda CB400SF OEM 83600-MY9-000', 120.0, 'seller_b', 0.0),
        // epid が無い品番＝確認対象にしない（空欄）
        jdmItem('Honda CB400SF genuine 17210-MY9-000', 80.0, 'seller_c', 0.0),
    ];
    $fake->itemDetails['item-with-epid'] = [
        'itemId' => 'item-with-epid',
        'product' => ['imageUrls' => ['https://i.ebayimg.com/images/g/catalog/s-l1600.jpg']],
    ];
    bindJdmSource($fake);

    $out = storage_path('logs/ebay-jdm-research-test-epid.tsv');
    $this->artisan('parts:ebay-jdm-research --skip-takei --out='.$out)->assertSuccessful();

    $lines = collect(explode("\n", (string) file_get_contents($out)));
    $withEpid = explode("\t", (string) $lines->first(fn (string $l) => str_starts_with($l, '83600-MY9-000')));
    $noEpid = explode("\t", (string) $lines->first(fn (string $l) => str_starts_with($l, '17210-MY9-000')));

    expect($withEpid[13])->toBe('240123456')
        ->and($withEpid[14])->toBe('1')       // epid付き出品数（2件のうち1件）
        ->and($withEpid[15])->toBe('あり')    // カタログ画像
        // epid が無い品番は確認もしない（空欄）
        ->and($noEpid[13])->toBe('')
        ->and($noEpid[15])->toBe('');

    // 明細を取ったのは epid を持つ代表1件だけ
    expect($fake->detailCalls)->toBe(['item-with-epid']);
});

it('カタログ画像が無ければ「なし」、枠が足りなければ「未確認」と書く', function () {
    $fake = new FakeJdmBrowseSource;
    $fake->itemsByQuery['CB400SF genuine'] = [
        jdmItem('Honda CB400SF genuine 83600-MY9-000', 100.0, 'seller_a', 0.0,
            ['itemId' => 'no-catalog-image', 'epid' => '240000001']),
    ];
    // product が無い＝カタログに紐づいていても画像が無い
    $fake->itemDetails['no-catalog-image'] = ['itemId' => 'no-catalog-image'];
    bindJdmSource($fake);

    $out = storage_path('logs/ebay-jdm-research-test-nocat.tsv');
    $this->artisan('parts:ebay-jdm-research --skip-takei --out='.$out)->assertSuccessful();
    $row = explode("\t", (string) collect(explode("\n", (string) file_get_contents($out)))
        ->first(fn (string $l) => str_starts_with($l, '83600-MY9-000')));
    expect($row[15])->toBe('なし');

    // --catalog-checks=0 なら明細を取らず「未確認」
    $fake2 = new FakeJdmBrowseSource;
    $fake2->itemsByQuery['CB400SF genuine'] = $fake->itemsByQuery['CB400SF genuine'];
    bindJdmSource($fake2);

    $out2 = storage_path('logs/ebay-jdm-research-test-skipcat.tsv');
    $this->artisan('parts:ebay-jdm-research --skip-takei --catalog-checks=0 --out='.$out2)->assertSuccessful();
    $row2 = explode("\t", (string) collect(explode("\n", (string) file_get_contents($out2)))
        ->first(fn (string $l) => str_starts_with($l, '83600-MY9-000')));

    expect($row2[15])->toBe('未確認')
        ->and($fake2->detailCalls)->toBe([]);
});

it('武井への見積もりテキストは、カワサキを除き 5,000〜30,000円 を先に並べて50品番ずつ割る', function () {
    $fake = new FakeJdmBrowseSource;
    // 1ドル=150円。最安が band 内（6,000円=40ドル）/ band 外（150,000円=1000ドル）/ カワサキ
    $fake->itemsByQuery['CB400SF genuine'] = [
        jdmItem('Honda CB400SF genuine 17210-MY9-000', 40.0, 'seller_a', 0.0),    // band内
        jdmItem('Honda CB400SF genuine 83600-MY9-000', 1000.0, 'seller_b', 0.0),  // band外（高すぎ）
        jdmItem('Honda CB400SF genuine 90101-MY9-000', 5.0, 'seller_c', 0.0),     // band外（安すぎ 750円）
    ];
    $fake->itemsByQuery['Zephyr 400 genuine'] = [
        jdmItem('Kawasaki Zephyr 400 genuine 11060-1234', 300.0, 'seller_z', 0.0), // 除外
    ];
    bindJdmSource($fake);

    $this->artisan('parts:ebay-jdm-research --takei-chunk=2 --out='.storage_path('logs/ebay-jdm-research-test-takei.tsv'))
        ->assertSuccessful();

    $first = storage_path('logs/takei-quote-'.now()->format('Ymd').'-1.txt');
    $second = storage_path('logs/takei-quote-'.now()->format('Ymd').'-2.txt');

    expect(file_exists($first))->toBeTrue()
        ->and(file_exists($second))->toBeTrue();

    $lines1 = array_values(array_filter(explode("\n", (string) file_get_contents($first))));
    $lines2 = array_values(array_filter(explode("\n", (string) file_get_contents($second))));

    // 1行1品番・「品番 × 1」の形
    expect($lines1[0])->toBe('17210-MY9-000 × 1')   // band内が先頭
        ->and($lines1)->toHaveCount(2)
        ->and($lines2)->toHaveCount(1);

    // カワサキはどのファイルにも出さない
    $all = implode("\n", array_merge($lines1, $lines2));
    expect($all)->not->toContain('11060-1234')
        ->toContain('83600-MY9-000 × 1')
        ->toContain('90101-MY9-000 × 1');
});

it('メーカーは品番の形で判定し、形で判らないものだけ検索語の出どころを使う', function () {
    $fake = new FakeJdmBrowseSource;
    // Zephyr 400（カワサキ）の検索に、ホンダ形の品番とカワサキ形の品番が混ざる実例
    $fake->itemsByQuery['Zephyr 400 genuine'] = [
        jdmItem('Genuine HONDA CB400F Early Type Air Cleaner Case Comp 17230-377-000 NOS', 200.0, 'seller_h', 0.0),
        jdmItem('Kawasaki Zephyr 400 ZR400C OEM Left Handle Switch 46091-1661 NOS', 100.0, 'seller_k', 0.0),
    ];
    // ヤマハ形（英数3始まり）は、どの車種の検索から来てもヤマハ。
    // ★ 品番は実データで取れたもの（4HM-14940-00）を使う。既存の抽出器は
    //   「5YR-H5540-00」のように2つ目の区切りに英字が入る形をタイトルから拾えないため
    //   （抽出器は触らない約束なので、テストも取れる形で書く）。
    $fake->itemsByQuery['CB400SF genuine'] = [
        jdmItem('Yamaha genuine carburetor 4HM-14940-00 new', 50.0, 'seller_y', 0.0),
    ];
    bindJdmSource($fake);

    $out = storage_path('logs/ebay-jdm-research-test-shape.tsv');
    $this->artisan('parts:ebay-jdm-research --skip-takei --catalog-checks=0 --out='.$out)->assertSuccessful();

    $lines = collect(explode("\n", (string) file_get_contents($out)));
    $honda = explode("\t", (string) $lines->first(fn (string $l) => str_starts_with($l, '17230-377-000')));
    $kawasaki = explode("\t", (string) $lines->first(fn (string $l) => str_starts_with($l, '46091-1661')));
    $yamaha = explode("\t", (string) $lines->first(fn (string $l) => str_starts_with($l, '4HM-14940-00')));

    // 形で判るものは形が勝つ（検索は Zephyr 400＝カワサキだが、品番はホンダ形）
    expect($honda[1])->toBe('ホンダ')
        ->and($honda[16])->toBe('ホンダ型')
        ->and($honda[11])->toBe('')                 // カワサキの仕入れメモは付かない
        ->and($honda[10])->toBe('Zephyr 400')       // どの検索で見つけたかは車種列に残る
        // 形で判らない 5桁-数字 は検索語のメーカー（カワサキ）
        ->and($kawasaki[1])->toBe('カワサキ')
        ->and($kawasaki[16])->toBe('5桁-数字（スズキ/カワサキ/ヤマハ共通）')
        ->and($kawasaki[11])->toBe('武井=定価・北島=扱いなし')
        // ヤマハ形は検索語がホンダ車でもヤマハ
        ->and($yamaha[1])->toBe('ヤマハ')
        ->and($yamaha[16])->toBe('ヤマハ型');
});

it('ホンダ形の品番は、カワサキ車の検索で見つかっても見積もりテキストに入る', function () {
    $fake = new FakeJdmBrowseSource;
    $fake->itemsByQuery['Zephyr 400 genuine'] = [
        // 1160ドル＝band外だが、カワサキ除外に巻き込まれないことを見る
        jdmItem('Genuine HONDA CB400F Air Cleaner Case 17230-377-000 NOS', 1160.0, 'seller_h', 0.0),
        jdmItem('Kawasaki Zephyr 400 OEM Handle Switch 46091-1661 NOS', 100.0, 'seller_k', 0.0),
    ];
    bindJdmSource($fake);

    $this->artisan('parts:ebay-jdm-research --catalog-checks=0 --out='.storage_path('logs/ebay-jdm-research-test-shapetakei.tsv'))
        ->assertSuccessful();

    $quote = (string) file_get_contents(storage_path('logs/takei-quote-'.now()->format('Ymd').'-1.txt'));

    expect($quote)->toContain('17230-377-000 × 1')   // ホンダ形なので武井に聞ける
        ->not->toContain('46091-1661');              // カワサキ形は除外のまま
});

it('カタログ画像の確認は50件ごとに進捗を出す', function () {
    $fake = new FakeJdmBrowseSource;

    // epid 付きの出品を60件（品番も60通り）用意する
    $items = [];
    for ($i = 1; $i <= 60; $i++) {
        $pn = sprintf('%05d-MY9-%03d', 10000 + $i, $i);
        $items[] = jdmItem('Honda CB400SF genuine '.$pn, 100.0 + $i, 'seller_'.$i, 0.0,
            ['itemId' => 'item-'.$i, 'epid' => '2400000'.$i]);
        $fake->itemDetails['item-'.$i] = ['itemId' => 'item-'.$i, 'product' => ['imageUrls' => ['https://example.test/x.jpg']]];
    }
    $fake->itemsByQuery['CB400SF genuine'] = $items;
    bindJdmSource($fake);

    $this->artisan('parts:ebay-jdm-research --skip-takei --out='.storage_path('logs/ebay-jdm-research-test-progress.tsv'))
        ->expectsOutputToContain('カタログ画像を確認します: 対象 60品番')
        ->expectsOutputToContain('カタログ画像 50/60品番')
        ->assertSuccessful();

    expect($fake->detailCalls)->toHaveCount(60);
});

it('--models で車種を絞れる', function () {
    $fake = new FakeJdmBrowseSource;
    bindJdmSource($fake);

    $this->artisan('parts:ebay-jdm-research --models="Zephyr 400" --out='.storage_path('logs/ebay-jdm-research-test-filter.tsv'))
        ->assertSuccessful();

    expect(collect($fake->calls)->pluck('q')->all())->toBe(['Zephyr 400 genuine', 'Zephyr 400 OEM']);
});
