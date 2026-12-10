<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\EbayPartSource;
use App\Models\Manufacturer;
use Illuminate\Support\Facades\Http;

/*
 * eBay Partner Network（EPN）のアフィリエイトリンク。
 *
 * 見張ること:
 *   1. キャンペーンIDが入っていれば X-EBAY-C-ENDUSERCTX を付けて呼び、
 *      itemAffiliateWebUrl を保存して表示に使う
 *   2. 保存済みの出品（ebay_part_sources）も、6時間ごとの見直し（--refresh）で
 *      アフィリエイトリンクに置き換わる
 *   3. 未設定のときは普通の商品リンクのまま。PR表記も出さない
 *   4. 外部リンクには rel="noopener nofollow sponsored" を付ける
 *
 * ★ キャンペーンIDは画面にもログにも出さない。
 */

beforeEach(function () {
    config([
        'ebay.apply_enabled' => true,
        'ebay_model_aliases' => ['gt750' => ['GT750']],
        // 本物のクライアントを使わせる（HTTPはフェイクする）
        'services.ebay.client_id' => 'Dummy-App-PRD-xxxxxxxxx-xxxxxxxx',
        'services.ebay.client_secret' => 'PRD-dummy',
        'services.ebay.env' => 'production',
    ]);
});

function affModel(): BikeModel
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

/** 保存済みの出品1件（アフィリエイトリンクはまだ無い＝キャンペーンID取得前に集めたもの） */
function affSavedSource(BikeModel $model): EbayPartSource
{
    $part = EbayPart::create([
        'bike_model_id' => $model->id,
        'mpn' => '1337031010',
        'mpn_raw' => '13370-31010',
        'brand' => 'Suzuki',
        'category' => 'genuine',
        'source' => 'title',
        'live_count' => 1,
        'is_hidden' => false,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    return $part->sources()->create([
        'item_id' => 'v1|9100|0',
        'title' => 'Suzuki GT750 Genuine Gasket 13370-31010',
        'item_web_url' => 'https://www.ebay.com/itm/9100',
        'item_affiliate_web_url' => null,
        'price_value' => 48.00,
        'price_currency' => 'USD',
        'is_live' => true,
        // ★ 6時間より前に確認した＝見直しの対象
        'checked_at' => now()->subHours(7),
    ]);
}

/**
 * eBayのフェイク。キャンペーンIDをヘッダーで受け取ったときだけ itemAffiliateWebUrl を返す
 * （本番の Browse API と同じふるまい）。
 */
function affFakeEbay(array $item): void
{
    Http::fake(function ($request) use ($item) {
        if (str_contains($request->url(), 'oauth2/token')) {
            return Http::response(['access_token' => 'dummy-token', 'expires_in' => 7200]);
        }

        $context = $request->header('X-EBAY-C-ENDUSERCTX')[0] ?? '';
        $withAffiliate = $context !== ''
            ? $item + ['itemAffiliateWebUrl' => 'https://www.ebay.com/itm/9100?mkcid=1&campid=5339272043']
            : $item;

        // まとめ取り（getItems）は items[] で返す
        if (str_contains($request->url(), 'item_ids=')) {
            return Http::response(['items' => [$withAffiliate]]);
        }

        return Http::response($withAffiliate);
    });
}

it('保存済みの出品も、6時間ごとの見直しでアフィリエイトリンクに置き換わる', function () {
    $source = affSavedSource(affModel());
    affFakeEbay([
        'itemId' => 'v1|9100|0',
        'title' => 'Suzuki GT750 Genuine Gasket 13370-31010',
        'itemWebUrl' => 'https://www.ebay.com/itm/9100',
        'price' => ['value' => '48.00', 'currency' => 'USD'],
    ]);

    config(['services.ebay.epn_campaign_id' => '5339272043']);

    $this->artisan('parts:ebay-sync --refresh --apply')->assertSuccessful();

    $fresh = $source->fresh();

    expect($fresh->item_affiliate_web_url)->toContain('campid=5339272043')
        // 画面に出すリンクはアフィリエイトURLになる
        ->and($fresh->url())->toContain('campid=5339272043')
        // 元のURLは消さない（キャンペーンを止めたときに戻せる）
        ->and($fresh->item_web_url)->toBe('https://www.ebay.com/itm/9100')
        ->and($fresh->is_live)->toBeTrue();

    // ★ キャンペーンIDはヘッダーで渡している（URLには出さない）
    Http::assertSent(fn ($request) => str_contains($request->url(), 'oauth2/token')
        || ($request->header('X-EBAY-C-ENDUSERCTX')[0] ?? '') === 'affiliateCampaignId=5339272043');
});

it('キャンペーンIDが未設定なら、見直しても普通の商品リンクのまま', function () {
    $source = affSavedSource(affModel());
    affFakeEbay([
        'itemId' => 'v1|9100|0',
        'title' => 'Suzuki GT750 Genuine Gasket 13370-31010',
        'itemWebUrl' => 'https://www.ebay.com/itm/9100',
        'price' => ['value' => '48.00', 'currency' => 'USD'],
    ]);

    config(['services.ebay.epn_campaign_id' => null]);

    $this->artisan('parts:ebay-sync --refresh --apply')->assertSuccessful();

    expect($source->fresh()->item_affiliate_web_url)->toBeNull()
        ->and($source->fresh()->url())->toBe('https://www.ebay.com/itm/9100');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'oauth2/token')
        || ($request->header('X-EBAY-C-ENDUSERCTX')[0] ?? null) === null);
});

it('キャンペーンIDが入っているときだけ、PR表記を出す（リンクのrelは常に付ける）', function () {
    $model = affModel();
    $source = affSavedSource($model);
    $source->update([
        'item_affiliate_web_url' => 'https://www.ebay.com/itm/9100?mkcid=1&campid=5339272043',
        'checked_at' => now(),
    ]);

    config(['services.ebay.epn_campaign_id' => '5339272043']);

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();

    expect($html)->toContain('PR・広告')
        ->toContain('rel="noopener nofollow sponsored"')
        // 表示に使うのはアフィリエイトURL
        ->toContain('campid=5339272043')
        ->toContain('data-part-click="ebay"')
        // ★ キャンペーンIDを「affiliateCampaignId=」の形で画面に出していない
        ->not->toContain('affiliateCampaignId');

    // 未設定ならPR表記は出さない（成果が発生しないため）。relは広告リンクなので付けたまま
    config(['services.ebay.epn_campaign_id' => '']);

    $html = $this->get(route('bikes.model_parts', ['suzuki', 'gt750']))->assertOk()->getContent();

    expect($html)->not->toContain('PR・広告')
        ->toContain('rel="noopener nofollow sponsored"');
});
