<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\Manufacturer;
use App\Models\ModelFitment;
use App\Models\ModelPart;
use App\Services\Parts\PartNumberPageService;

/*
 * 部品マップ（/bikes/{メーカー}/{車種}/parts）の品番を、品番ページへのリンクにする。
 *
 * 見張ること:
 *   1. 品番ページが開ける品番だけリンクにする（404へのリンクを作らない）
 *   2. 品番でない値（オイルの粘度・タイヤサイズ）はリンクにしない
 *   3. 「ほか1件」を開いた中の品番（eBayの純正品番）もリンクになる
 *   4. 内部リンクなので rel は付けない
 *   5. 判定（pageUrls）と実際のページ（page）が食い違わない
 */

function linkMaker(): Manufacturer
{
    return Manufacturer::where('slug', 'yamaha')->first()
        ?? Manufacturer::forceCreate(['name' => 'ヤマハ', 'slug' => 'yamaha']);
}

function linkModel(array $attrs = []): BikeModel
{
    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => linkMaker()->id,
        'name' => 'sr400',
        'display_name' => 'SR400',
        'slug' => 'sr400',
        'displacement' => 399,
    ], $attrs));
}

function linkFitment(BikeModel $model, string $task, string $partNo): ModelFitment
{
    return ModelFitment::create([
        'bike_model_id' => $model->id,
        'task' => $task,
        'frame_code' => '',
        'year_range' => '',
        'recommended_part_no' => $partNo,
        'verified_at' => '2026-12-01',
    ]);
}

function linkUrl(BikeModel $model): string
{
    return route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]);
}

it('確認済みの品番が品番ページへのリンクになる（relは付けない）', function () {
    $model = linkModel();
    linkFitment($model, 'plug', 'BPR6ES');

    $html = $this->get(linkUrl($model))->assertOk()->getContent();

    $url = route('parts.number', ['code' => 'BPR6ES']);

    // ★ href のすぐ後ろが x-on:click.stop ＝ rel を付けていない（内部リンク）
    expect($html)->toContain('<a href="'.$url.'" x-on:click.stop')
        ->toContain('>BPR6ES</a>');
});

it('品番でない値（オイルの粘度）はリンクにしない', function () {
    $model = linkModel();
    linkFitment($model, 'oil', '10W-40');

    $html = $this->get(linkUrl($model))->assertOk()->getContent();

    // 値そのものは出るが、品番ページへは送らない（/parts/number/10W-40 は404になる）
    expect($html)->toContain('10W-40')
        ->not->toContain(route('parts.number', ['code' => '10W-40']));
});

it('eBayの代表の品番もリンクになる', function () {
    $model = linkModel();

    // 部品の行に出る品番（config/ebay_part_zones.php のカテゴリに紐づく出品が根拠）
    $part = EbayPart::create([
        'bike_model_id' => $model->id,
        'mpn' => '17210K26G00',
        'mpn_raw' => '17210-K26-G00',
        'brand' => 'Honda',
        'category' => 'genuine',
        'source' => 'title',
        'live_count' => 1,
        'is_hidden' => false,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    $part->sources()->create([
        'item_id' => 'v1|5001|0',
        'title' => 'Genuine Yamaha SR400 Air Filter 17210-K26-G00',
        'item_web_url' => 'https://www.ebay.com/itm/5001',
        'category_id' => (string) array_key_first((array) config('ebay_part_zones', [])),
        'price_value' => 30.00,
        'price_currency' => 'USD',
        'is_live' => true,
        'checked_at' => now(),
    ]);

    $html = $this->get(linkUrl($model))->assertOk()->getContent();

    expect($html)->toContain('<a href="'.route('parts.number', ['code' => '17210-K26-G00']).'" x-on:click.stop')
        ->toContain('>17210-K26-G00</a>');
});

it('行を開いた中（ほかN件）の品番もリンクになる', function () {
    $model = linkModel();

    $categoryId = (string) array_key_first((array) config('ebay_part_zones', []));
    $partKey = (string) (config('ebay_part_zones')[$categoryId][0] ?? '');

    $part = EbayPart::create([
        'bike_model_id' => $model->id,
        'mpn' => '43251K26900',
        'mpn_raw' => '43251-K26-900',
        'brand' => 'Honda',
        'category' => 'genuine',
        'source' => 'title',
        'live_count' => 1,
        'is_hidden' => false,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    $part->sources()->create([
        'item_id' => 'v1|5002|0',
        'title' => 'Genuine Brake Disc 43251-K26-900',
        'item_web_url' => 'https://www.ebay.com/itm/5002',
        'category_id' => $categoryId,
        'price_value' => 60.00,
        'price_currency' => 'USD',
        'is_live' => true,
        'checked_at' => now(),
    ]);

    // その部品の行を開いたときに返る断片（JSが差し込むHTML）
    $zones = app(\App\Services\Bike\PartZoneService::class)->forModel($model);
    $target = null;
    foreach ($zones['zones'] as $zone) {
        foreach ($zone['items'] as $item) {
            if (($item['key'] ?? '') === $partKey) {
                $target = $item;
                break 2;
            }
        }
    }

    expect($target)->not->toBeNull();

    $html = $this->get(route('bikes.model_part_items', [
        $model->manufacturer->slug, $model->slug, $target['zone'], $target['index'],
    ]))->assertOk()->getContent();

    expect($html)->toContain('href="'.route('parts.number', ['code' => '43251-K26-900']).'"')
        ->toContain('>43251-K26-900</a>');
});

it('適合表ページの推奨品番・新車搭載の純正品番がリンクになる', function () {
    $model = linkModel();

    ModelFitment::create([
        'bike_model_id' => $model->id,
        'task' => 'plug',
        'frame_code' => 'RH16J',
        'year_range' => '2018〜',
        'recommended_part_no' => 'BPR6ES',
        'oem_part_no' => 'CR7E',
        'verified_at' => '2026-12-01',
    ]);

    $html = $this->get(route('fitments.show', [$model->slug, 'plug']))->assertOk()->getContent();

    // 即答ボックスと適合表の両方でリンクになる（相対で2回以上出る）
    expect(substr_count($html, 'href="'.route('parts.number', ['code' => 'BPR6ES']).'"'))->toBeGreaterThanOrEqual(2)
        ->and(substr_count($html, 'href="'.route('parts.number', ['code' => 'CR7E']).'"'))->toBeGreaterThanOrEqual(2);
});

it('オイルの適合表は粘度なのでリンクにしない', function () {
    $model = linkModel();

    ModelFitment::create([
        'bike_model_id' => $model->id,
        'task' => 'oil',
        'frame_code' => '',
        'year_range' => '',
        'recommended_part_no' => '10W-40',
        'verified_at' => '2026-12-01',
    ]);

    $html = $this->get(route('fitments.show', [$model->slug, 'oil']))->assertOk()->getContent();

    expect($html)->toContain('10W-40')
        ->not->toContain('/parts/number/');
});

it('確認済みパーツ表の品番がリンクになる', function () {
    $model = linkModel();

    ModelPart::create([
        'bike_model_id' => $model->id,
        'system' => 'carburetor',
        'name_ja' => 'フロートバルブ',
        'maker' => 'ヤマハ',
        'kind' => 'oem',
        'part_number' => '13370-31010',
        'part_number_normalized' => ModelPart::normalizePartNumber('13370-31010'),
        'quantity' => 1,
        'verified_at' => '2026-12-01',
    ]);

    $html = $this->get(linkUrl($model))->assertOk()->getContent();

    expect($html)->toContain('href="'.route('parts.number', ['code' => '13370-31010']).'"')
        ->toContain('>13370-31010</a>');
});

it('判定（pageUrls）とページ（page）が食い違わない', function () {
    $model = linkModel();
    linkFitment($model, 'plug', 'BPR6ES');

    $service = app(PartNumberPageService::class);

    $urls = $service->pageUrls(['BPR6ES', '99999-ZZZ-999', '10W-40', '']);

    // 適合車種がある品番だけリンクにする
    expect(array_keys($urls))->toBe(['BPR6ES'])
        ->and($urls['BPR6ES'])->toBe(route('parts.number', ['code' => 'BPR6ES']));

    // ★ リンクにした品番は必ずページが開ける（404にならない）
    expect($service->page('BPR6ES'))->not->toBeNull()
        // リンクにしなかった品番はページも無い
        ->and($service->page('99999-ZZZ-999'))->toBeNull()
        ->and($service->page('10W-40'))->toBeNull();
});

it('統合された車種・slugが無い車種しか持たない品番はリンクにしない', function () {
    $into = linkModel();
    $merged = linkModel(['name' => 'sr400 (old)', 'slug' => 'sr400-old', 'merged_into_id' => $into->id]);
    linkFitment($merged, 'plug', 'BPR7ES');

    $service = app(PartNumberPageService::class);

    // page() 側も統合済みの車種を適合車種に出さない（＝中身が無いので404）
    expect($service->pageUrls(['BPR7ES']))->toBe([])
        ->and($service->page('BPR7ES'))->toBeNull();
});
