<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\EbayPartSource;
use App\Models\EbaySyncRun;
use App\Models\Manufacturer;
use App\Models\PartClick;
use App\Services\Parts\Ebay\EbayMockSource;
use App\Services\Parts\EbayPartSync;
use Illuminate\Support\Facades\Schema;

// ------------------------------------------------------------------
// eBay品番の自動取り込み・自動削除。
//
// eBay API License Agreement:
//   8.1(b)(1) 公開されなくなったものは削除 → 根拠0件の品番は消す
//   8.1(c)   出品情報は6時間以上古くしない → 古いものは表示しない
//   8.1(d)   平均販売価格などの統計は事前許可 → 平均・相場は出さない
//   出品者情報は保存しない
// ------------------------------------------------------------------

function syncModel(string $slug = 'gt750'): BikeModel
{
    $mfr = Manufacturer::where('slug', 'suzuki')->first()
        ?? Manufacturer::forceCreate(['name' => 'スズキ', 'slug' => 'suzuki']);

    return BikeModel::forceCreate([
        'manufacturer_id' => $mfr->id,
        'name' => strtoupper($slug),
        'display_name' => strtoupper($slug),
        'slug' => $slug,
        'displacement' => 738,
        'release_year' => 1971,
    ]);
}

beforeEach(function () {
    config([
        'ebay.apply_enabled' => true,
        // テスト用の別名表（本物の config/ebay_model_aliases.php には旧車のGT750は入っていない）
        'ebay_model_aliases' => [
            'gt750' => ['GT750'], 'gt550' => ['GT550'],
            'clicked-model' => ['Clicked Model'], 'plain-model' => ['Plain Model'],
        ],
    ]);
});

it('集めると品番と根拠の出品が入る', function () {
    $model = syncModel();

    $result = app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    expect($result['applied'])->toBeTrue()
        ->and(EbayPart::count())->toBe(3)
        ->and(EbayPartSource::count())->toBe(5);

    $part = EbayPart::where('mpn', '1337031010')->sole();
    expect($part->live_count)->toBe(3)
        ->and($part->confidence())->toBe('multi')
        ->and($part->category)->toBe('genuine')
        ->and($part->brand)->toBe('Suzuki')
        ->and($part->mpn_raw)->toBe('13370-31010')
        ->and($part->first_seen_at)->not->toBeNull();

    // 二度集めても増えない（同じ出品を二重に数えない）
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);
    expect(EbayPart::count())->toBe(3)
        ->and(EbayPart::where('mpn', '1337031010')->sole()->live_count)->toBe(3);
});

it('バイク以外のカテゴリで落とすのは社外品だけ（純正品番の形は残す）', function () {
    $model = syncModel();

    $items = [
        // バイクの部品（10063 の下）
        [
            'itemId' => 'v1|2001|0',
            'title' => 'Suzuki GT750 Carburetor Float Valve',
            'brand' => 'Suzuki',
            'mpn' => '13370-31010',
            'categoryId' => '177925',
            'categoryIdPath' => '6000|6028|10063|177925',
            'categoryPath' => 'eBay Motors|Parts & Accessories|Motorcycle & Scooter Parts & Accessories|Brakes',
            'itemWebUrl' => 'https://www.ebay.com/itm/2001',
        ],
        // 車のカテゴリ（33559 = 車のブレーキ）に出ている社外品 → 落とす
        [
            'itemId' => 'v1|2002|0',
            'title' => 'Kitaco Suzuki GT750 sport muffler',
            'brand' => 'Kitaco',
            'mpn' => 'TBW1333',
            'categoryId' => '33559',
            'categoryIdPath' => '6000|6028|33559',
            'itemWebUrl' => 'https://www.ebay.com/itm/2002',
        ],
        // ★ 車のカテゴリに出ていても、純正品番の形なら残す
        //   （出品者がカテゴリを間違えているだけ。2026-12-07 にこれで163件消した）
        [
            'itemId' => 'v1|2004|0',
            'title' => 'Suzuki GT750 oil pump genuine',
            'brand' => 'Suzuki',
            'mpn' => '16110-31001',
            'categoryId' => '9886',
            'categoryIdPath' => '6000|6028|9886',
            'itemWebUrl' => 'https://www.ebay.com/itm/2004',
        ],
        // カテゴリが分からない出品は落とさない（判断できないものは消さない）
        [
            'itemId' => 'v1|2003|0',
            'title' => 'Suzuki GT750 points plate assembly',
            'brand' => 'Suzuki',
            'mpn' => '32110-31000',
            'itemWebUrl' => 'https://www.ebay.com/itm/2003',
        ],
    ];

    $result = app(EbayPartSync::class)->collectModel($model, new EbayMockSource($items), true);

    expect($result['dropped']['other_category'])->toBe(1)
        ->and(EbayPart::count())->toBe(3)
        // 社外品はカテゴリで落ちる
        ->and(EbayPart::where('mpn', 'TBW1333')->exists())->toBeFalse()
        // ★ 純正品番の形は、車のカテゴリに出ていても残す
        ->and(EbayPart::where('mpn', '1611031001')->exists())->toBeTrue();

    // 出品のカテゴリは保存する（あとから見直せるように）
    $source = EbayPartSource::where('item_id', 'v1|2001|0')->sole();
    expect($source->category_id)->toBe('177925')
        ->and($source->category_path)->toBe('6000|6028|10063|177925');

    // カテゴリが分からない出品は空のまま（refresh が埋める）
    expect(EbayPartSource::where('item_id', 'v1|2003|0')->sole()->category_path)->toBeNull();
});

it('EBAY_APPLY_ENABLED=false なら collect も refresh も書き込まない', function () {
    $model = syncModel();
    config(['ebay.apply_enabled' => false]);

    $sync = app(EbayPartSync::class);

    $collected = $sync->collectModel($model, new EbayMockSource, true);
    expect($collected['applied'])->toBeFalse()
        ->and($collected['parts'])->not->toBeEmpty()   // 見えてはいる
        ->and(EbayPart::count())->toBe(0)              // 書き込みはしていない
        ->and(EbaySyncRun::count())->toBe(0);

    $refreshed = $sync->refresh(new EbayMockSource, true);
    expect($refreshed['dry_run'])->toBeTrue()
        ->and(EbaySyncRun::count())->toBe(0);
});

it('出品が終わったら表示から外し、根拠0件の品番は消える', function () {
    $model = syncModel();
    $sync = app(EbayPartSync::class);
    $sync->collectModel($model, new EbayMockSource, true);

    $part = EbayPart::where('mpn', '3211031000')->sole();   // 根拠1件の品番
    expect($part->live_count)->toBe(1);

    // 6時間経って、その出品はeBayから消えた（モックから取り除く＝404扱い）
    $this->travel(7)->hours();
    $remaining = collect(EbayMockSource::defaultItems())
        ->reject(fn (array $item) => $item['itemId'] === 'v1|1004|0')
        ->values()->all();

    $result = $sync->refresh(new EbayMockSource($remaining), true);

    expect($result['ended_sources'])->toBe(1)
        ->and($result['removed_parts'])->toBe(1)
        // 品番ごと消えている（規約 8.1(b)(1)）
        ->and(EbayPart::where('mpn', '3211031000')->exists())->toBeFalse()
        // 根拠の行も一緒に消えている
        ->and(EbayPartSource::where('item_id', 'v1|1004|0')->exists())->toBeFalse()
        // 生きている品番は残る
        ->and(EbayPart::where('mpn', '1337031010')->exists())->toBeTrue();
});

it('こちらの都合で取れなかった出品は消さない（429・通信エラー）', function () {
    $model = syncModel();
    $sync = app(EbayPartSync::class);
    $sync->collectModel($model, new EbayMockSource, true);

    $this->travel(7)->hours();

    // 取れない（gone ではない）取得口。429や通信エラーのとき
    $source = new class implements App\Services\Parts\Ebay\BrowseSource
    {
        public function search(string $query, ?string $categoryId = null, array $compatibility = [], int $limit = 20, int $offset = 0): array
        {
            return ['items' => [], 'total' => 0, 'warnings' => [], 'params' => [], 'ok' => false, 'error' => null];
        }

        public function getItem(string $itemId): ?array
        {
            return null;
        }

        public function fetchItem(string $itemId): array
        {
            return ['ok' => false, 'status' => 429, 'gone' => false, 'item' => null];
        }

        public function fetchItems(array $itemIds): array
        {
            // まとめ取りそのものが失敗（429）。何も判断しない
            return ['ok' => false, 'items' => [], 'gone' => [], 'unknown' => array_values($itemIds), 'status' => 429];
        }

        public function callsToday(): int
        {
            return 0;
        }

        public function label(): string
        {
            return 'テスト用（取れない）';
        }

        public function isLive(): bool
        {
            return false;
        }

        public function checkConnection(): array
        {
            return ['ok' => true, 'status' => null, 'message' => 'OK'];
        }
    };

    $result = $sync->refresh($source, true);

    expect($result['ended_sources'])->toBe(0)
        ->and($result['removed_parts'])->toBe(0)
        ->and(EbayPart::count())->toBe(3);
});

it('6時間より古い出品は画面に出さない（確認が追いつくまで非表示）', function () {
    $model = syncModel();
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    expect(EbayPart::displayable()->count())->toBe(3);

    $this->travel(7)->hours();

    // checked_at が6時間より古くなったので、表示対象から外れる
    expect(EbayPart::displayable()->count())->toBe(0)
        // 行自体は消さない（refresh が確認すれば戻る）
        ->and(EbayPart::count())->toBe(3);
});

it('価格の統計を持たない。出品者の列も無い', function () {
    $model = syncModel();
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    $partColumns = Schema::getColumnListing('ebay_parts');
    $sourceColumns = Schema::getColumnListing('ebay_part_sources');

    // 平均・最安・相場の列は作らない（8.1(d)）
    foreach (['avg_price', 'average_price', 'min_price', 'max_price', 'median_price', 'price_stats'] as $forbidden) {
        expect($partColumns)->not->toContain($forbidden)
            ->and($sourceColumns)->not->toContain($forbidden);
    }

    // 出品者・購入者の列は作らない
    foreach (['seller', 'seller_id', 'seller_name', 'buyer', 'feedback_score'] as $forbidden) {
        expect($sourceColumns)->not->toContain($forbidden);
    }

    $dumped = json_encode(EbayPartSource::all()->toArray(), JSON_UNESCAPED_UNICODE);
    expect($dumped)->not->toContain('mock_seller_a');
});

it('refresh は出品を20件ずつまとめて確認する（呼び出し数を1/20にする）', function () {
    $model = syncModel();
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    // 確認対象を25件に増やす（2回の呼び出しで済むはず）
    $part = EbayPart::where('mpn', '1337031010')->sole();
    for ($i = 0; $i < 22; $i++) {
        EbayPartSource::create([
            'ebay_part_id' => $part->id,
            'item_id' => 'v1|2'.str_pad((string) $i, 3, '0', STR_PAD_LEFT).'|0',
            'item_web_url' => 'https://www.ebay.com/itm/2'.$i,
            'is_live' => true,
            'checked_at' => now()->subHours(7),
        ]);
    }
    EbayPartSource::query()->update(['checked_at' => now()->subHours(7)]);

    $stale = EbayPartSource::where('is_live', true)->count();
    expect($stale)->toBe(27);

    $source = new EbayMockSource;
    $result = app(EbayPartSync::class)->refresh($source, true);

    expect($result['checked'])->toBe(27)
        // 27件 → まとめ取り2回（20件＋7件）。
        // モックに無い22件は gone として返るので、1件ずつの確かめ直しは起きない
        ->and($source->callsToday())->toBe(2)
        ->and($result['ended_sources'])->toBe(22)
        ->and($result['api_calls'])->toBe(2);
});

it('まとめ取りが使えないキーセット（403）なら、1件ずつに落として続ける', function () {
    $model = syncModel();
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);
    EbayPartSource::query()->update(['checked_at' => now()->subHours(7)]);

    // getItems は 403（権限なし）。1件ずつなら答える取得口
    $source = new class implements App\Services\Parts\Ebay\BrowseSource
    {
        public int $singleCalls = 0;

        public int $bulkCalls = 0;

        public function search(string $query, ?string $categoryId = null, array $compatibility = [], int $limit = 20, int $offset = 0): array
        {
            return ['items' => [], 'total' => 0, 'warnings' => [], 'params' => [], 'ok' => true, 'error' => null];
        }

        public function getItem(string $itemId): ?array
        {
            return $this->fetchItem($itemId)['item'];
        }

        public function fetchItem(string $itemId): array
        {
            $this->singleCalls++;

            // モックの出品（v1|100x|0）は生きている。それ以外は終了
            return str_starts_with($itemId, 'v1|100')
                ? ['ok' => true, 'status' => 200, 'gone' => false, 'item' => ['itemId' => $itemId, 'title' => '生きている出品']]
                : ['ok' => false, 'status' => 404, 'gone' => true, 'item' => null];
        }

        public function fetchItems(array $itemIds): array
        {
            $this->bulkCalls++;

            return ['ok' => false, 'items' => [], 'gone' => [], 'unknown' => array_values($itemIds), 'denied' => true, 'status' => 403];
        }

        public function callsToday(): int
        {
            return $this->singleCalls + $this->bulkCalls;
        }

        public function label(): string
        {
            return 'テスト用（まとめ取り不可）';
        }

        public function isLive(): bool
        {
            return false;
        }

        public function checkConnection(): array
        {
            return ['ok' => true, 'status' => null, 'message' => 'OK'];
        }
    };

    $result = app(EbayPartSync::class)->refresh($source, true);

    expect($result['checked'])->toBe(5)          // 1件ずつでも全部見ている
        ->and($source->singleCalls)->toBe(5)
        ->and($result['ended_sources'])->toBe(0)
        ->and(EbayPart::count())->toBe(3);        // 生きているので消さない
});

it('まとめ取りで判断がつかない出品は、1件ずつ確かめ直してから消す', function () {
    $model = syncModel();
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);
    EbayPartSource::query()->update(['checked_at' => now()->subHours(7)]);

    // まとめ取りでは「分からない」と返し、1件ずつなら生きていると答える取得口
    $source = new class implements App\Services\Parts\Ebay\BrowseSource
    {
        public int $singleCalls = 0;

        public function search(string $query, ?string $categoryId = null, array $compatibility = [], int $limit = 20, int $offset = 0): array
        {
            return ['items' => [], 'total' => 0, 'warnings' => [], 'params' => [], 'ok' => true, 'error' => null];
        }

        public function getItem(string $itemId): ?array
        {
            return $this->fetchItem($itemId)['item'];
        }

        public function fetchItem(string $itemId): array
        {
            $this->singleCalls++;

            return ['ok' => true, 'status' => 200, 'gone' => false, 'item' => ['itemId' => $itemId, 'title' => '生きている出品']];
        }

        public function fetchItems(array $itemIds): array
        {
            return ['ok' => true, 'items' => [], 'gone' => [], 'unknown' => array_values($itemIds), 'status' => 200];
        }

        public function callsToday(): int
        {
            return 0;
        }

        public function label(): string
        {
            return 'テスト用（まとめ取りで分からない）';
        }

        public function isLive(): bool
        {
            return false;
        }

        public function checkConnection(): array
        {
            return ['ok' => true, 'status' => null, 'message' => 'OK'];
        }
    };

    $before = EbayPart::count();
    $result = app(EbayPartSync::class)->refresh($source, true);

    expect($source->singleCalls)->toBe(5)        // 分からなかった5件だけ1件ずつ確認
        ->and($result['ended_sources'])->toBe(0) // 生きていたので消さない
        ->and(EbayPart::count())->toBe($before);
});

it('1日のAPI呼び出し上限を超えたら止める', function () {
    syncModel('gt750');
    syncModel('gt550');

    config(['ebay.sync.daily_api_calls' => 1]);

    $source = new EbayMockSource;
    $result = app(EbayPartSync::class)->collect($source, true, 10);

    expect($result['stopped_by_budget'])->toBeTrue()
        ->and($result['models'])->toBeLessThan(2)
        ->and($result['note'])->toContain('上限');
});

it('実行結果が記録される（管理画面に出す）', function () {
    $model = syncModel();

    app(EbayPartSync::class)->collect(new EbayMockSource, true, 5, [$model->slug]);

    $run = EbaySyncRun::where('kind', 'collect')->sole();
    expect($run->dry_run)->toBeFalse()
        ->and($run->models)->toBe(1)
        ->and($run->new_parts)->toBe(3)
        ->and($run->api_calls)->toBeGreaterThan(0);
});

it('収集する車種はクリックの多い順→掲載台数の多い順→長く見ていない順', function () {
    $clicked = syncModel('clicked-model');
    $plain = syncModel('plain-model');

    PartClick::create([
        'bike_model_id' => $clicked->id, 'zone_key' => 'engine', 'part_key' => 'plug',
        'mall' => 'rakuten', 'position' => 0, 'created_at' => now()->subDay(),
    ]);

    $order = app(EbayPartSync::class)->modelsForTonight(5)->pluck('slug')->all();
    expect($order[0])->toBe('clicked-model');

    // 集めたら、次は長く見ていないほうが先に来る
    app(EbayPartSync::class)->collectModel($clicked, new EbayMockSource, true);

    $order = app(EbayPartSync::class)->modelsForTonight(5)->pluck('slug')->all();
    expect($order[0])->toBe($plain->slug);
});

it('明細は、純正の手がかりがあるタイトルを先に見る（件数は増やさない）', function () {
    $model = syncModel();

    // 手がかりの無い出品を先に20件、純正の手がかりがある出品を後ろに置く
    // （検索の並び順どおり上から見ると、後ろの3件に届かない）
    $items = [];
    for ($i = 0; $i < 20; $i++) {
        $items[] = [
            'itemId' => 'v1|plain'.$i.'|0',
            'title' => 'Kitaco Suzuki GT750 custom part '.$i,
            'brand' => 'Kitaco',
            'mpn' => 'TBW'.(2000 + $i),
            'itemWebUrl' => 'https://www.ebay.com/itm/plain'.$i,
        ];
    }

    // 純正品番の形がタイトルにある（優先度2）
    $items[] = [
        'itemId' => 'v1|oem1|0',
        'title' => 'Suzuki GT750 cylinder 11210-31000 NOS',
        'brand' => 'Suzuki',
        'mpn' => '11210-31000',
        'itemWebUrl' => 'https://www.ebay.com/itm/oem1',
    ];
    // タイトルに Genuine（優先度1）
    $items[] = [
        'itemId' => 'v1|oem2|0',
        'title' => 'Genuine Suzuki GT750 oil pump',
        'brand' => 'Suzuki',
        'mpn' => '16110-31001',
        'itemWebUrl' => 'https://www.ebay.com/itm/oem2',
    ];
    // タイトルに OEM（優先度1）
    $items[] = [
        'itemId' => 'v1|oem3|0',
        'title' => 'OEM Suzuki GT750 points plate',
        'brand' => 'Suzuki',
        'mpn' => '32110-31000',
        'itemWebUrl' => 'https://www.ebay.com/itm/oem3',
    ];

    // 明細は3件だけ見る（API の上限は変えずに、選び方だけを見る）
    config(['ebay.sync.detail_limit' => 3, 'ebay.sync.search_limit' => 50]);

    $result = app(EbayPartSync::class)->collectModel($model, new EbayMockSource($items), true);

    // 見た明細は3件のまま
    expect($result['inspected'])->toBe(3);

    // ★ 後ろに置いた純正の3件が選ばれている
    expect(EbayPart::pluck('mpn')->sort()->values()->all())
        ->toBe(['1121031000', '1611031001', '3211031000']);

    // 純正品番の形（優先度2）がいちばん先
    expect(app(App\Services\Parts\EbayPartExtractor::class)->oemPriority('Suzuki GT750 cylinder 11210-31000 NOS'))->toBe(2)
        ->and(app(App\Services\Parts\EbayPartExtractor::class)->oemPriority('Genuine Suzuki GT750 oil pump'))->toBe(1)
        ->and(app(App\Services\Parts\EbayPartExtractor::class)->oemPriority('Kitaco Suzuki GT750 custom part'))->toBe(0);
});
