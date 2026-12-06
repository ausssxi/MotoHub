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
