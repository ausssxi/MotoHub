<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\EbayPartSource;
use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Services\Parts\Ebay\EbayMockSource;
use App\Services\Parts\EbayPartSync;
use Illuminate\Support\Facades\Http;

// ------------------------------------------------------------------
// コマンド。
//   parts:ebay-sync         … 集める／見直す（--apply は EBAY_APPLY_ENABLED のときだけ）
//   parts:ebay-collect      … 1車種ぶん見るだけ（常に dry-run）
//   parts:ebay-candidates   … 集めた品番を見る
//   parts:promote-candidate … 確認したものを model_parts へ（既定 dry-run）
// ------------------------------------------------------------------

beforeEach(function () {
    // テスト用の別名表（本物の config/ebay_model_aliases.php には旧車のGT750は入っていない）
    config(['ebay_model_aliases' => ['gt750' => ['GT750']]]);
});

function commandModel(): BikeModel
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

/** 本物のクライアントを使わせるための設定（HTTPはフェイクする） */
function fakeLiveCredentials(): void
{
    config([
        'services.ebay.client_id' => 'Dummy-App-PRD-xxxxxxxxx-xxxxxxxx',
        'services.ebay.client_secret' => 'PRD-dummy',
        'services.ebay.env' => 'production',
    ]);
}

it('キーが無ければモックで動き、dry-run ではDBが変わらない', function () {
    commandModel();
    config(['services.ebay.client_id' => '', 'services.ebay.client_secret' => '']);

    $this->artisan('parts:ebay-collect --models=gt750')
        ->expectsOutputToContain('モック（キー未設定）')
        ->expectsOutputToContain('13370-31010')
        ->assertSuccessful();

    expect(EbayPart::count())->toBe(0);
});

it('認証に失敗したら「0件」ではなく、認証エラーとして止まる（回帰）', function () {
    commandModel();
    fakeLiveCredentials();

    Http::fake([
        'api.ebay.com/identity/v1/oauth2/token' => Http::response(
            ['error' => 'invalid_client', 'error_description' => 'client authentication failed'], 401
        ),
    ]);

    $this->artisan('parts:ebay-collect --models=gt750')
        ->expectsOutputToContain('eBayに接続できません')
        ->expectsOutputToContain('invalid_client client authentication failed')
        ->doesntExpectOutputToContain('出品が0件でした')
        ->assertFailed();
});

it('適合非対応カテゴリの400は、適合を外して引き直す（回帰）', function () {
    commandModel();
    fakeLiveCredentials();

    Http::fake(function ($request) {
        if (str_contains($request->url(), 'oauth2/token')) {
            return Http::response(['access_token' => 'dummy', 'expires_in' => 7200]);
        }
        if (str_contains($request->url(), 'compatibility_filter')) {
            return Http::response(['errors' => [[
                'errorId' => 12506,
                'message' => 'The category ID submitted does not support fitment.',
            ]]], 400);
        }
        if (str_contains($request->url(), '/buy/browse/v1/item/')) {
            return Http::response([
                'itemId' => 'v1|9001|0',
                'title' => 'Suzuki GT750 piston',
                'brand' => 'Suzuki',
                'mpn' => '12110-31000',
            ]);
        }

        return Http::response([
            'total' => 1,
            'itemSummaries' => [['itemId' => 'v1|9001|0', 'title' => 'Suzuki GT750 piston 12110-31000']],
        ]);
    });

    $this->artisan('parts:ebay-collect --models=gt750 --limit=2')
        ->expectsOutputToContain('適合を外して引き直しました')
        ->expectsOutputToContain('12110-31000')
        ->assertSuccessful();
});

it('eBayのエラーは画面に出す（ログを見に行かせない）', function () {
    commandModel();
    fakeLiveCredentials();

    Http::fake([
        'api.ebay.com/identity/v1/oauth2/token' => Http::response(['access_token' => 'dummy', 'expires_in' => 7200]),
        'api.ebay.com/buy/browse/v1/item_summary/search*' => Http::response([
            'errors' => [['errorId' => 12001, 'message' => 'The request is invalid.', 'longMessage' => 'Check the parameters.']],
        ], 400),
    ]);

    // ★ expectsOutputToContain は1行につき1つしか消費しないので、1行ぶんをまとめて見る
    $this->artisan('parts:ebay-collect --models=gt750 --no-category')
        ->expectsOutputToContain('eBayがエラーを返しました（HTTP 400）')
        ->expectsOutputToContain('[12001] The request is invalid. Check the parameters.')
        ->assertSuccessful();
});

it('EPNのIDがあれば affiliate URL を保存し、無ければ通常URLを使う', function () {
    $model = commandModel();
    config(['ebay.apply_enabled' => true]);
    fakeLiveCredentials();

    $item = [
        'itemId' => 'v1|9100|0',
        'title' => 'Suzuki GT750 float valve',
        'brand' => 'Suzuki',
        'mpn' => '13370-31010',
        'itemWebUrl' => 'https://www.ebay.com/itm/9100',
        'price' => ['value' => '48.00', 'currency' => 'USD'],
    ];

    // ★ Http::fake は後から呼んでも最初のスタブが優先される。
    //   そこで eBay と同じように「EPNのヘッダーが来たときだけ affiliate URL を返す」1つのフェイクにする。
    Http::fake(function ($request) use ($item) {
        if (str_contains($request->url(), 'oauth2/token')) {
            return Http::response(['access_token' => 'dummy', 'expires_in' => 7200]);
        }

        $context = $request->header('X-EBAY-C-ENDUSERCTX')[0] ?? '';

        if (str_contains($request->url(), '/buy/browse/v1/item/')) {
            return Http::response($context !== ''
                ? $item + ['itemAffiliateWebUrl' => 'https://www.ebay.com/itm/9100?campid=5339001234']
                : $item);
        }

        return Http::response(['total' => 1, 'itemSummaries' => [['itemId' => 'v1|9100|0']]]);
    });

    // EPNなし → 通常URL
    config(['services.ebay.epn_campaign_id' => null]);
    $this->artisan('parts:ebay-sync --collect --models=gt750 --apply')->assertSuccessful();

    $source = EbayPartSource::sole();
    expect($source->item_affiliate_web_url)->toBeNull()
        ->and($source->url())->toBe('https://www.ebay.com/itm/9100');

    // EPNあり → affiliate URL
    config(['services.ebay.epn_campaign_id' => '5339001234']);
    $this->artisan('parts:ebay-sync --collect --models=gt750 --apply')->assertSuccessful();

    expect(EbayPartSource::sole()->url())->toContain('campid=5339001234');

    // ★ キャンペーンIDをヘッダーに付けている（キー自体は画面にもログにも出さない）
    Http::assertSent(fn ($request) => ! str_contains($request->url(), 'oauth2/token')
        ? ($request->header('X-EBAY-C-ENDUSERCTX')[0] ?? '') === 'affiliateCampaignId=5339001234'
        : true);
});

it('--apply は EBAY_APPLY_ENABLED=false なら dry-run に落ちる（スケジュールを落とさない）', function () {
    commandModel();
    config(['ebay.apply_enabled' => false]);

    $this->artisan('parts:ebay-sync --collect --models=gt750 --apply --mock')
        ->expectsOutputToContain('dry-run で動かします')
        ->assertSuccessful();

    expect(EbayPart::count())->toBe(0);
});

it('--collect も --refresh も付けないと失敗する', function () {
    $this->artisan('parts:ebay-sync --mock')
        ->expectsOutputToContain('--collect か --refresh')
        ->assertFailed();
});

it('集めた品番を一覧できる', function () {
    $model = commandModel();
    config(['ebay.apply_enabled' => true]);

    $this->artisan('parts:ebay-candidates --model=gt750')
        ->expectsOutputToContain('品番はまだありません')
        ->assertSuccessful();

    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    $this->artisan('parts:ebay-candidates --model=gt750 --genuine-only --multi-only')
        ->expectsOutputToContain('13370-31010')
        ->assertSuccessful();
});

it('見直しは理由を1つずつ分けて出し、理由ごとの件数も出す', function () {
    $model = commandModel();   // slug gt750・別名 ['GT750']・スズキ
    config(['ebay.apply_enabled' => true]);

    // 理由がそれぞれ違う品番を作る
    $cases = [
        ['mpn' => '13370-31011', 'title' => 'Suzuki carburetor float valve', 'reason' => '車種名が無い'],
        ['mpn' => '13370-31012', 'title' => 'GT750 CB750 CBR600 VFR750 XJR1300 universal lever', 'reason' => '車種名が多すぎる'],
        ['mpn' => '13370-31010', 'title' => 'Suzuki GT750 float valve', 'reason' => null],
    ];

    foreach ($cases as $i => $case) {
        $part = EbayPart::create([
            'bike_model_id' => $model->id,
            'mpn' => str_replace('-', '', $case['mpn']),
            'mpn_raw' => $case['mpn'],
            'brand' => 'Suzuki',
            'category' => 'aftermarket',
            'source' => 'mpn',
            'live_count' => 1,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
        $part->sources()->create([
            'item_id' => 'v1|reason'.$i.'|0',
            'title' => $case['title'],
            'item_web_url' => 'https://www.ebay.com/itm/'.$i,
            'is_live' => true,
            'checked_at' => now(),
        ]);
    }

    $this->artisan('parts:ebay-recheck --show=5')
        ->expectsOutputToContain('消える品番: 2件')
        ->expectsOutputToContain('［車種名が無い］1件')
        ->expectsOutputToContain('［車種名が多すぎる］1件')
        ->assertSuccessful();

    // dry-run なので消えていない
    expect(EbayPart::count())->toBe(3);
});

it('見直しで「バイク以外のカテゴリ」で落とすのは社外品だけ（純正品番の形は残す）', function () {
    $model = commandModel();
    config(['ebay.apply_enabled' => true]);

    $cases = [
        // 車の部品のカテゴリ（33559）に出ている社外品 → 消える
        ['mpn' => 'TBW1333', 'brand' => 'Kitaco', 'path' => '6000|6028|33559'],
        // ★ 車のカテゴリ（9886 Other Car & Truck Parts）でも、純正品番の形なら残す
        //   出品者がカテゴリを間違えているだけ（2026-12-07 にこれでバイクの純正品番を163件消した）
        ['mpn' => '18590-31000', 'brand' => 'Suzuki', 'path' => '6000|6028|9886'],
        // バイクの部品（10063 の下）→ 残る
        ['mpn' => '13370-31010', 'brand' => 'Suzuki', 'path' => '6000|6028|10063|177925'],
        // カテゴリが分からない行 → 判断できないので残す
        ['mpn' => '32110-31000', 'brand' => 'Suzuki', 'path' => null],
    ];

    foreach ($cases as $i => $case) {
        $part = EbayPart::create([
            'bike_model_id' => $model->id,
            'mpn' => str_replace('-', '', $case['mpn']),
            'mpn_raw' => $case['mpn'],
            'brand' => $case['brand'],
            'category' => 'aftermarket',
            'source' => 'mpn',
            'live_count' => 1,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);
        $part->sources()->create([
            'item_id' => 'v1|category'.$i.'|0',
            'title' => 'Suzuki GT750 part '.$i,
            'category_path' => $case['path'],
            'item_web_url' => 'https://www.ebay.com/itm/cat'.$i,
            'is_live' => true,
            'checked_at' => now(),
        ]);
    }

    $this->artisan('parts:ebay-recheck --show=5 --apply')
        ->expectsOutputToContain('消える品番: 1件')
        ->expectsOutputToContain('［バイク以外のカテゴリ］1件')
        ->assertSuccessful();

    expect(EbayPart::where('mpn', 'TBW1333')->exists())->toBeFalse()
        // ★ 車のカテゴリでも純正品番の形は残る
        ->and(EbayPart::where('mpn', '1859031000')->exists())->toBeTrue()
        ->and(EbayPart::where('mpn', '1337031010')->exists())->toBeTrue()
        // カテゴリが分からない品番は消さない
        ->and(EbayPart::where('mpn', '3211031000')->exists())->toBeTrue();
});

it('検索カテゴリを変えて件数を比べられる（dry-run・書き込みなし）', function () {
    commandModel();
    config(['services.ebay.client_id' => '', 'services.ebay.client_secret' => '']);

    $this->artisan('parts:ebay-category-compare --models=gt750 --categories=6028,10063 --detail-limit=3')
        ->expectsOutputToContain('[dry-run・DBへは書き込みません]')
        ->expectsOutputToContain('比べるカテゴリ: 6028 / 10063')
        ->expectsOutputToContain('まとめ（6028 → 10063）')
        ->assertSuccessful();

    // 読み取り専用。品番は1件も入らない
    expect(EbayPart::count())->toBe(0)
        ->and(EbayPartSource::count())->toBe(0);
});

it('別名表に無いせいで品番が0件になる車種を一覧に出す', function () {
    $mfr = Manufacturer::where('slug', 'suzuki')->first()
        ?? Manufacturer::forceCreate(['name' => 'スズキ', 'slug' => 'suzuki']);

    // 別名表に無い車種（config には gt750 しか入れていない）
    $unknown = BikeModel::forceCreate([
        'manufacturer_id' => $mfr->id,
        'name' => 'GT550',
        'display_name' => 'GT550',
        'slug' => 'gt550',
        'displacement' => 543,
        'model_code' => 'GT550-1',
    ]);

    $part = EbayPart::create([
        'bike_model_id' => $unknown->id,
        'mpn' => 'ALIASLESS0001',
        'mpn_raw' => 'ALIASLESS-0001',
        'brand' => 'Suzuki',
        'category' => 'aftermarket',
        'source' => 'mpn',
        'live_count' => 1,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);
    $part->sources()->create([
        'item_id' => 'v1|aliasless|0',
        'title' => 'Suzuki GT550 part',
        'item_web_url' => 'https://www.ebay.com/itm/1',
        'is_live' => true,
        'checked_at' => now(),
    ]);

    $this->artisan('parts:ebay-recheck --show=5')
        ->expectsOutputToContain('［別名表に無い車種］1件')
        ->expectsOutputToContain('別名表に無いために品番が0件になる車種')
        ->expectsOutputToContain('gt550')
        ->assertSuccessful();
});

it('昇格は既定 dry-run。--apply で model_parts に入る', function () {
    $model = commandModel();
    config(['ebay.apply_enabled' => true]);
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    $part = EbayPart::where('mpn', '1337031010')->sole();

    $this->artisan('parts:promote-candidate '.$part->id.' --verified-by=uchida --system=carburetor --name-ja=フロートバルブ')
        ->expectsOutputToContain('dry-run')
        ->assertSuccessful();
    expect(ModelPart::count())->toBe(0);

    $this->artisan('parts:promote-candidate '.$part->id.' --verified-by=uchida --system=carburetor --name-ja=フロートバルブ --apply')
        ->assertSuccessful();

    $row = ModelPart::sole();
    expect($row->part_number)->toBe('13370-31010')
        ->and($row->maker)->toBe('Suzuki')
        ->and($row->kind)->toBe('oem')
        ->and($row->verified_by)->toBe('uchida')
        ->and($row->verified_at->isToday())->toBeTrue();
});

it('昇格には確認した人・系統・部品名が要る（eBayから作らない）', function () {
    $model = commandModel();
    config(['ebay.apply_enabled' => true]);
    app(EbayPartSync::class)->collectModel($model, new EbayMockSource, true);

    $id = EbayPart::where('mpn', '1337031010')->sole()->id;

    $this->artisan('parts:promote-candidate '.$id.' --apply')
        ->expectsOutputToContain('--verified-by は必須です')
        ->assertFailed();

    $this->artisan('parts:promote-candidate '.$id.' --verified-by=uchida --system=nope --name-ja=フロートバルブ --apply')
        ->expectsOutputToContain('config/parts_systems.php に無い系統です')
        ->assertFailed();

    expect(ModelPart::count())->toBe(0);
});

it('消す前に品番の一覧をファイルに残す（消したら戻せないため）', function () {
    $model = commandModel();
    config(['ebay.apply_enabled' => true]);

    $part = EbayPart::create([
        'bike_model_id' => $model->id,
        'mpn' => 'TBW1333',
        'mpn_raw' => 'TBW1333',
        'brand' => 'Kitaco',
        'category' => 'aftermarket',
        'source' => 'mpn',
        'live_count' => 1,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);
    $part->sources()->create([
        'item_id' => 'v1|removelog|0',
        'title' => 'Kitaco muffler for scooters',   // 車種名が無いので消える
        'item_web_url' => 'https://www.ebay.com/itm/removelog',
        'is_live' => true,
        'checked_at' => now(),
    ]);

    // ★ 同じ run の別のテストが作ったファイルと混ざらないよう、先に片付ける
    foreach (glob(storage_path('logs/ebay-recheck-removed-*.tsv')) ?: [] as $stale) {
        unlink($stale);
    }
    $before = [];

    $this->artisan('parts:ebay-recheck --apply')
        ->expectsOutputToContain('消した品番の一覧:')
        ->assertSuccessful();

    $after = glob(storage_path('logs/ebay-recheck-removed-*.tsv')) ?: [];
    $created = array_values(array_diff($after, $before));

    expect($created)->toHaveCount(1);

    $content = (string) file_get_contents($created[0]);

    expect($content)->toContain('TBW1333')
        ->toContain('gt750')
        ->toContain('車種名が無い')
        // 根拠の出品IDも残す（あとから確かめられるように）
        ->toContain('v1|removelog|0');

    unlink($created[0]);
});
