<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayPartCandidate;
use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Services\Parts\Ebay\EbayMockSource;
use App\Services\Parts\EbayCandidateCollector;

// ------------------------------------------------------------------
// コマンド3本。
//   parts:ebay-collect      … 集める（既定 dry-run・キーが無ければモック）
//   parts:ebay-candidates   … 候補を見る
//   parts:promote-candidate … 確認したものを model_parts へ（既定 dry-run）
// ------------------------------------------------------------------

function ebayCommandModel(): BikeModel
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

it('キーが無ければモックで動き、dry-run ではDBが変わらない', function () {
    ebayCommandModel();
    config(['services.ebay.client_id' => '', 'services.ebay.client_secret' => '']);

    $this->artisan('parts:ebay-collect --models=gt750 --dry-run')
        ->expectsOutputToContain('モック（キー未設定）')
        ->expectsOutputToContain('13370-31010')
        ->assertSuccessful();

    expect(EbayPartCandidate::count())->toBe(0);
});

it('認証に失敗したら「0件」ではなく、認証エラーとして止まる（回帰）', function () {
    ebayCommandModel();

    // 本物のクライアントを使わせる。トークンの取得だけ失敗させる
    config([
        'services.ebay.client_id' => 'Dummy-App-PRD-xxxxxxxxx-xxxxxxxx',
        'services.ebay.client_secret' => 'wrong-secret',
        'services.ebay.env' => 'production',
    ]);
    Illuminate\Support\Facades\Http::fake([
        'api.ebay.com/identity/v1/oauth2/token' => Illuminate\Support\Facades\Http::response(
            ['error' => 'invalid_client', 'error_description' => 'client authentication failed'], 401
        ),
    ]);

    $this->artisan('parts:ebay-collect --models=gt750 --dry-run')
        ->expectsOutputToContain('eBayに接続できません')
        ->expectsOutputToContain('invalid_client')
        // 「出品0件」で終わらせない
        ->doesntExpectOutputToContain('出品が0件でした')
        ->assertFailed();
});

it('認証が通れば、0件は0件として報告する（total と送信内容を出す）', function () {
    ebayCommandModel();

    config([
        'services.ebay.client_id' => 'Dummy-App-PRD-xxxxxxxxx-xxxxxxxx',
        'services.ebay.client_secret' => 'PRD-dummy',
        'services.ebay.env' => 'production',
    ]);
    Illuminate\Support\Facades\Http::fake([
        'api.ebay.com/identity/v1/oauth2/token' => Illuminate\Support\Facades\Http::response(['access_token' => 'dummy', 'expires_in' => 7200]),
        'api.ebay.com/buy/browse/v1/item_summary/search*' => Illuminate\Support\Facades\Http::response([
            'total' => 0,
            'warnings' => [['message' => 'The compatibility filter was ignored.']],
        ]),
    ]);

    $this->artisan('parts:ebay-collect --models=gt750 --dry-run')
        ->expectsOutputToContain('認証OK')
        ->expectsOutputToContain('"q":"Suzuki GT750 parts"')
        ->expectsOutputToContain('eBayの総件数(total): 0')
        ->expectsOutputToContain('The compatibility filter was ignored.')
        ->expectsOutputToContain('この条件では出品が0件でした')
        ->assertSuccessful();
});

it('適合非対応カテゴリの400は、適合を外して引き直す（回帰）', function () {
    ebayCommandModel();

    config([
        'services.ebay.client_id' => 'Dummy-App-PRD-xxxxxxxxx-xxxxxxxx',
        'services.ebay.client_secret' => 'PRD-dummy',
        'services.ebay.env' => 'production',
    ]);

    // 1回目（compatibility_filter つき）は 400、2回目（適合なし）は1件返す
    Illuminate\Support\Facades\Http::fake(function ($request) {
        if (str_contains($request->url(), 'oauth2/token')) {
            return Illuminate\Support\Facades\Http::response(['access_token' => 'dummy', 'expires_in' => 7200]);
        }

        if (str_contains($request->url(), 'compatibility_filter')) {
            return Illuminate\Support\Facades\Http::response([
                'errors' => [[
                    'errorId' => 12506,
                    'domain' => 'API_BROWSE',
                    'category' => 'REQUEST',
                    'message' => 'The category ID submitted does not support fitment.',
                ]],
            ], 400);
        }

        // 出品の明細（mpn がある）
        if (str_contains($request->url(), '/buy/browse/v1/item/')) {
            return Illuminate\Support\Facades\Http::response([
                'itemId' => 'v1|9001|0',
                'title' => 'Yamaha SR400 piston',
                'brand' => 'Yamaha',
                'mpn' => '1JR-11631-00',
            ]);
        }

        return Illuminate\Support\Facades\Http::response([
            'total' => 1,
            'itemSummaries' => [['itemId' => 'v1|9001|0', 'title' => 'Yamaha SR400 piston 1JR-11631-00']],
        ]);
    });

    $this->artisan('parts:ebay-collect --models=gt750 --limit=2 --dry-run')
        ->expectsOutputToContain('適合を外して引き直しました')
        ->expectsOutputToContain('1JR-11631-00')
        ->assertSuccessful();
});

it('eBayのエラーは画面に出す（ログを見に行かせない）', function () {
    ebayCommandModel();

    config([
        'services.ebay.client_id' => 'Dummy-App-PRD-xxxxxxxxx-xxxxxxxx',
        'services.ebay.client_secret' => 'PRD-dummy',
        'services.ebay.env' => 'production',
    ]);

    Illuminate\Support\Facades\Http::fake([
        'api.ebay.com/identity/v1/oauth2/token' => Illuminate\Support\Facades\Http::response(['access_token' => 'dummy', 'expires_in' => 7200]),
        'api.ebay.com/buy/browse/v1/item_summary/search*' => Illuminate\Support\Facades\Http::response([
            'errors' => [['errorId' => 12001, 'message' => 'The request is invalid.', 'longMessage' => 'Check the parameters.']],
        ], 400),
    ]);

    // ★ expectsOutputToContain は1行につき1つしか消費しないので、1行ぶんをまとめて見る
    $this->artisan('parts:ebay-collect --models=gt750 --dry-run --no-category')
        ->expectsOutputToContain('eBayがエラーを返しました（HTTP 400）')
        ->expectsOutputToContain('[12001] The request is invalid. Check the parameters.')
        ->assertSuccessful();
});

it('--no-category でカテゴリを外して検索できる', function () {
    ebayCommandModel();

    config([
        'services.ebay.client_id' => 'Dummy-App-PRD-xxxxxxxxx-xxxxxxxx',
        'services.ebay.client_secret' => 'PRD-dummy',
        'services.ebay.env' => 'production',
    ]);
    Illuminate\Support\Facades\Http::fake([
        'api.ebay.com/identity/v1/oauth2/token' => Illuminate\Support\Facades\Http::response(['access_token' => 'dummy', 'expires_in' => 7200]),
        'api.ebay.com/buy/browse/v1/item_summary/search*' => Illuminate\Support\Facades\Http::response(['total' => 0]),
    ]);

    $this->artisan('parts:ebay-collect --models=gt750 --dry-run --no-category')
        ->expectsOutputToContain('カテゴリ指定を外して検索します')
        ->doesntExpectOutputToContain('category_ids')
        ->assertSuccessful();
});

it('--apply は規約確認が済むまで失敗する', function () {
    ebayCommandModel();

    $this->artisan('parts:ebay-collect --models=gt750 --apply --mock')
        ->expectsOutputToContain('--apply は無効です。')
        ->assertFailed();

    expect(EbayPartCandidate::count())->toBe(0);
});

it('候補一覧は、集めるまで空', function () {
    ebayCommandModel();

    $this->artisan('parts:ebay-candidates --model=gt750')
        ->expectsOutputToContain('候補はまだありません')
        ->assertSuccessful();
});

it('規約確認が済めば、集めて一覧に出せる', function () {
    $model = ebayCommandModel();
    config(['ebay.apply_enabled' => true]);

    $this->artisan('parts:ebay-collect --models=gt750 --apply --mock')->assertSuccessful();

    $this->artisan('parts:ebay-candidates --model=gt750 --oem-only --multi-only')
        ->expectsOutputToContain('13370-31010')
        ->assertSuccessful();

    expect(EbayPartCandidate::where('bike_model_id', $model->id)->count())->toBeGreaterThan(0);
});

it('昇格は既定 dry-run。--apply で model_parts に入る', function () {
    $model = ebayCommandModel();
    config(['ebay.apply_enabled' => true]);
    app(EbayCandidateCollector::class)->collect($model, new EbayMockSource, true);

    $candidate = EbayPartCandidate::where('part_number_normalized', '1337031010')->sole();

    // dry-run では入らない
    $this->artisan('parts:promote-candidate '.$candidate->id.' --verified-by=uchida --system=carburetor --name-ja=フロートバルブ')
        ->expectsOutputToContain('dry-run')
        ->assertSuccessful();
    expect(ModelPart::count())->toBe(0);

    $this->artisan('parts:promote-candidate '.$candidate->id.' --verified-by=uchida --system=carburetor --name-ja=フロートバルブ --source-1=パーツリスト\ p.12 --apply')
        ->assertSuccessful();

    $part = ModelPart::sole();
    expect($part->part_number)->toBe('13370-31010')
        ->and($part->name_ja)->toBe('フロートバルブ')
        ->and($part->system)->toBe('carburetor')
        ->and($part->maker)->toBe('Suzuki')
        ->and($part->kind)->toBe('oem')
        ->and($part->verified_by)->toBe('uchida')
        ->and($part->verified_at->isToday())->toBeTrue();
});

it('昇格には確認した人・系統・部品名が要る（eBayから作らない）', function () {
    $model = ebayCommandModel();
    config(['ebay.apply_enabled' => true]);
    app(EbayCandidateCollector::class)->collect($model, new EbayMockSource, true);

    $id = EbayPartCandidate::where('part_number_normalized', '1337031010')->sole()->id;

    $this->artisan('parts:promote-candidate '.$id.' --apply')
        ->expectsOutputToContain('--verified-by は必須です')
        ->assertFailed();

    $this->artisan('parts:promote-candidate '.$id.' --verified-by=uchida --system=nope --name-ja=フロートバルブ --apply')
        ->expectsOutputToContain('config/parts_systems.php に無い系統です')
        ->assertFailed();

    expect(ModelPart::count())->toBe(0);
});

it('昇格も規約確認が済むまで --apply は通らない', function () {
    $model = ebayCommandModel();
    config(['ebay.apply_enabled' => true]);
    app(EbayCandidateCollector::class)->collect($model, new EbayMockSource, true);
    $id = EbayPartCandidate::where('part_number_normalized', '1337031010')->sole()->id;

    config(['ebay.apply_enabled' => false]);

    $this->artisan('parts:promote-candidate '.$id.' --verified-by=uchida --system=carburetor --name-ja=フロートバルブ --apply')
        ->expectsOutputToContain('--apply は無効です')
        ->assertFailed();

    expect(ModelPart::count())->toBe(0);
});
