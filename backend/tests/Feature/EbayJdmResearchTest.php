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
        return ['ok' => false, 'status' => null, 'gone' => false, 'item' => null];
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

it('--models で車種を絞れる', function () {
    $fake = new FakeJdmBrowseSource;
    bindJdmSource($fake);

    $this->artisan('parts:ebay-jdm-research --models="Zephyr 400" --out='.storage_path('logs/ebay-jdm-research-test-filter.tsv'))
        ->assertSuccessful();

    expect(collect($fake->calls)->pluck('q')->all())->toBe(['Zephyr 400 genuine', 'Zephyr 400 OEM']);
});
