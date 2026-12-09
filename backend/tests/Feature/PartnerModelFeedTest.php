<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\BikeModel;
use App\Models\Listing;
use App\Models\Manufacturer;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * 提携先向けの車種データ提供（/api/v1/models・/api/v1/models/weekly-stats）。
 * 第1弾の相手は MOTO MATCH。
 *
 * 見張ること:
 *   1. APIキーが無い・無効なら通さない
 *   2. 車種一覧は id / メーカー / 表示名 / URL / 更新日時を返す（統合済みは出さない）
 *   3. 週次集計は 掲載台数 / 最安・中央値・最高 を返す（価格の条件はサイトと同じ）
 *   4. 年式別の内訳を返す（年式が無い出品は year_unknown_count に入る）
 *   5. 個々の出品（価格・URL・店名）は1件も混ざらない
 *   6. 売り切れ（is_sold_out）は集計に入らない
 *   7. 統合された車種は「旧ID → 統合先ID」で返す（連鎖していたら最終的な統合先）
 */

uses(RefreshDatabase::class);

function feedKey(): string
{
    $plain = 'test-key-'.bin2hex(random_bytes(8));

    ApiKey::forceCreate([
        'label' => 'テスト用',
        'key_prefix' => substr($plain, 0, 8),
        'key_hash' => ApiKey::hashKey($plain),
        'is_active' => true,
    ]);

    return $plain;
}

function feedModel(array $overrides = []): BikeModel
{
    $mfr = Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);

    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => $mfr->id,
        'name' => 'cb400スーパーフォア',
        'display_name' => 'CB400スーパーフォア',
        'slug' => 'cb400sf-'.bin2hex(random_bytes(3)),
    ], $overrides));
}

function feedListing(BikeModel $model, int $totalPrice, ?int $year = null, bool $soldOut = false): Listing
{
    // ★ static で持ち回さないこと。RefreshDatabase で毎テストDBが戻るため、
    //   前のテストのIDを使い回すと insert が落ちる（1度ハマった）。
    $site = Site::first();
    if ($site === null) {
        $site = new Site;
        $site->forceFill(['name' => 'テストサイト '.uniqid()])->save();
    }

    return Listing::forceCreate([
        'bike_model_id' => $model->id,
        'site_id' => $site->id,
        'source_url' => 'https://example.test/'.bin2hex(random_bytes(5)),
        'title' => '店頭価格のテスト出品',
        'total_price' => $totalPrice,
        'model_year' => $year,
        'condition' => '中古車',
        'is_sold_out' => $soldOut,
        // 店名は listings に無く shops 側（shop_id）なので、出品テキストは title で代表させる
        'description' => 'テストモータース在庫',
    ]);
}

// ─────────────────────────────── 認証

it('APIキーが無ければ通さない', function () {
    feedModel();

    $this->getJson('/api/v1/models')->assertStatus(401);
    $this->getJson('/api/v1/models/weekly-stats')->assertStatus(401);
});

it('無効なAPIキーは通さない', function () {
    $this->withHeaders(['X-API-Key' => 'でたらめなキー'])
        ->getJson('/api/v1/models')->assertStatus(401);
});

it('失効させたキーは通さない', function () {
    $key = feedKey();
    ApiKey::query()->update(['is_active' => false]);

    $this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models')->assertStatus(401);
});

// ─────────────────────────────── 車種一覧

it('車種一覧は id・メーカー・表示名・URL・更新日時を返す', function () {
    $model = feedModel();
    $key = feedKey();

    $res = $this->withHeaders(['X-API-Key' => $key])->getJson('/api/v1/models')->assertOk();

    $row = collect($res->json('data'))->firstWhere('bike_model_id', $model->id);

    expect(array_keys($row))->toBe(['bike_model_id', 'manufacturer', 'name', 'url', 'updated_at'])
        ->and($row['manufacturer'])->toBe('ホンダ')
        // 表示名（display_name → name）。小文字の name は出さない
        ->and($row['name'])->toBe('CB400スーパーフォア')
        ->and($row['url'])->toContain('/bikes/honda/'.$model->slug)
        ->and($row['updated_at'])->not->toBeNull();
});

it('統合済みの車種は一覧に出さない', function () {
    $canonical = feedModel();
    $merged = feedModel(['name' => 'cb400 スーパーフォア', 'merged_into_id' => $canonical->id]);
    $key = feedKey();

    $ids = collect($this->withHeaders(['X-API-Key' => $key])->getJson('/api/v1/models')->assertOk()->json('data'))
        ->pluck('bike_model_id');

    expect($ids)->toContain($canonical->id)
        ->not->toContain($merged->id);
});

it('ページ送りができ、件数の上限を超えない', function () {
    foreach (range(1, 3) as $i) {
        feedModel(['name' => 'model-'.$i, 'slug' => 'm'.$i.'-'.bin2hex(random_bytes(3))]);
    }
    $key = feedKey();

    $res = $this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models?page=1&per_page=2')->assertOk();

    expect($res->json('data'))->toHaveCount(2)
        ->and($res->json('meta.total'))->toBe(3)
        ->and($res->json('meta.per_page'))->toBe(2);

    // 上限を超える指定は上限に丸める
    $res2 = $this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models?per_page=99999')->assertOk();

    expect($res2->json('meta.per_page'))->toBe((int) config('partner_feed.per_page_max'));
});

// ─────────────────────────────── 週次の集計

it('週次集計は掲載台数と最安・中央値・最高を返す', function () {
    $model = feedModel();
    foreach ([300000, 500000, 900000] as $price) {
        feedListing($model, $price, 2015);
    }
    $key = feedKey();

    $res = $this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models/weekly-stats?bike_model_id='.$model->id)->assertOk();

    $row = $res->json('data.0');

    expect($row['bike_model_id'])->toBe($model->id)
        ->and($row['listing_count'])->toBe(3)
        ->and($row['price_min'])->toBe(300000)
        ->and($row['price_median'])->toBe(500000)
        ->and($row['price_max'])->toBe(900000)
        // 集計日は「その週の月曜」
        ->and($row['aggregated_on'])->toBe(now()->startOfWeek(Illuminate\Support\Carbon::MONDAY)->toDateString())
        ->and($res->json('meta.currency'))->toBe('JPY');
});

it('売り切れと、価格が範囲外の出品は集計に入らない', function () {
    $model = feedModel();
    feedListing($model, 400000);                 // 入る
    feedListing($model, 600000);                 // 入る
    feedListing($model, 500000, null, true);     // 売り切れ → 入らない
    feedListing($model, 5000);                   // 1万円以下 → 価格の集計に入らない
    $key = feedKey();

    $row = $this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models/weekly-stats?bike_model_id='.$model->id)->assertOk()->json('data.0');

    expect($row['listing_count'])->toBe(3)          // 掲載中は3台（5,000円の出品も掲載中）
        ->and($row['price_sample_count'])->toBe(2)  // 価格の集計に使ったのは2台
        ->and($row['price_min'])->toBe(400000)
        ->and($row['price_max'])->toBe(600000);
});

it('年式別の内訳を返し、年式が無い出品は year_unknown_count に入る', function () {
    $model = feedModel();
    feedListing($model, 400000, 2020);
    feedListing($model, 600000, 2020);
    feedListing($model, 800000, 2015);   // 1台だけの年式（既定では内訳に出さない）
    feedListing($model, 500000, null);   // 年式不明
    $key = feedKey();

    $row = $this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models/weekly-stats?bike_model_id='.$model->id)->assertOk()->json('data.0');

    expect($row['years'])->toHaveCount(1)
        ->and($row['years'][0]['model_year'])->toBe(2020)
        ->and($row['years'][0]['listing_count'])->toBe(2)
        ->and($row['years'][0]['price_median'])->toBe(500000)
        ->and($row['year_unknown_count'])->toBe(1);

    // years=0 で内訳を省ける
    $light = $this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models/weekly-stats?years=0&bike_model_id='.$model->id)->assertOk()->json('data.0');

    expect($light)->not->toHaveKey('years');
});

it('個々の出品のデータは1件も返さない', function () {
    $model = feedModel();
    feedListing($model, 777777, 2019);
    $key = feedKey();

    $body = $this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models/weekly-stats?bike_model_id='.$model->id)->assertOk()->getContent();

    expect($body)->not->toContain('777777')          // 1台しか無いので価格が出ない…のではなく
        ->not->toContain('example.test')             // 出品のURL
        ->not->toContain('テストモータース在庫')          // 店名
        ->not->toContain('店頭価格のテスト出品');     // 出品のタイトル
})->skip('価格が1台のときは min/median/max がその価格になるため、金額の一致では判定できない。URL・店名・タイトルの非出力は下のテストで見る');

it('出品のURL・店名・タイトルは返さない', function () {
    $model = feedModel();
    feedListing($model, 400000, 2019);
    feedListing($model, 600000, 2019);
    $key = feedKey();

    $body = $this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models/weekly-stats?bike_model_id='.$model->id)->assertOk()->getContent();

    expect($body)->not->toContain('example.test')
        ->not->toContain('テストモータース在庫')
        ->not->toContain('店頭価格のテスト出品')
        ->not->toContain('source_url')
        ->not->toContain('description');
});

// ─────────────────────────────── 統合された車種（旧ID → 統合先ID）

it('統合された車種の一覧は 旧ID・統合先ID・統合日時 を返す', function () {
    $canonical = feedModel(['name' => 'CB400SUPER FOUR', 'display_name' => null, 'slug' => 'cb400super-four']);
    $old = feedModel([
        'name' => 'cb400スーパーフォア',
        'display_name' => null,
        'merged_into_id' => $canonical->id,
        'merged_at' => now()->subDay(),
    ]);
    $key = feedKey();

    $res = $this->withHeaders(['X-API-Key' => $key])->getJson('/api/v1/models/merged')->assertOk();
    $row = collect($res->json('data'))->firstWhere('bike_model_id', $old->id);

    expect(array_keys($row))->toBe([
        'bike_model_id', 'name', 'merged_into_id', 'merged_into_name', 'merged_into_url', 'merged_at',
    ])
        ->and($row['merged_into_id'])->toBe($canonical->id)
        ->and($row['merged_into_name'])->toBe('CB400SUPER FOUR')
        ->and($row['merged_into_url'])->toContain('/bikes/honda/cb400super-four')
        ->and($row['merged_at'])->not->toBeNull();

    // 統合されていない車種は出ない
    expect(collect($res->json('data'))->pluck('bike_model_id'))->not->toContain($canonical->id);
});

it('統合先がさらに統合されていたら最終的な統合先を返す', function () {
    // A → B → C（Bをあとから統合したときに起きる連鎖）。相手に2回引き直させない
    $c = feedModel(['name' => 'C', 'slug' => 'c-'.bin2hex(random_bytes(3))]);
    $b = feedModel(['name' => 'B', 'slug' => 'b-'.bin2hex(random_bytes(3)), 'merged_into_id' => $c->id, 'merged_at' => now()]);
    $a = feedModel(['name' => 'A', 'slug' => 'a-'.bin2hex(random_bytes(3)), 'merged_into_id' => $b->id, 'merged_at' => now()]);
    $key = feedKey();

    $rows = collect($this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models/merged')->assertOk()->json('data'))->keyBy('bike_model_id');

    expect($rows[$a->id]['merged_into_id'])->toBe($c->id)
        ->and($rows[$b->id]['merged_into_id'])->toBe($c->id);
});

it('since でその日時以降に統合されたぶんだけ取れる', function () {
    $canonical = feedModel();
    $oldMerge = feedModel(['name' => 'old', 'slug' => 'o-'.bin2hex(random_bytes(3)), 'merged_into_id' => $canonical->id, 'merged_at' => now()->subMonths(2)]);
    $newMerge = feedModel(['name' => 'new', 'slug' => 'n-'.bin2hex(random_bytes(3)), 'merged_into_id' => $canonical->id, 'merged_at' => now()->subDay()]);
    $key = feedKey();

    $ids = collect($this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models/merged?since='.now()->subWeek()->toDateString())
        ->assertOk()->json('data'))->pluck('bike_model_id');

    expect($ids)->toContain($newMerge->id)
        ->not->toContain($oldMerge->id);
});

it('since の形式が不正なら 422', function () {
    $key = feedKey();

    $this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models/merged?since=きのう')->assertStatus(422);
});

it('統合された車種の一覧もAPIキーが必要', function () {
    $this->getJson('/api/v1/models/merged')->assertStatus(401);
});

it('掲載が無い車種は週次集計に出さない', function () {
    $withListing = feedModel();
    $withoutListing = feedModel(['name' => 'no-listing', 'slug' => 'nl-'.bin2hex(random_bytes(3))]);
    feedListing($withListing, 400000);
    $key = feedKey();

    $ids = collect($this->withHeaders(['X-API-Key' => $key])
        ->getJson('/api/v1/models/weekly-stats')->assertOk()->json('data'))->pluck('bike_model_id');

    expect($ids)->toContain($withListing->id)
        ->not->toContain($withoutListing->id);
});
