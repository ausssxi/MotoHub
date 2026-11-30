<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Models\Review;

function reviewHubModel(string $mfrName, string $mfrSlug, string $name, string $slug, int $cc): BikeModel
{
    $mfr = Manufacturer::forceCreate(['name' => $mfrName, 'slug' => $mfrSlug]);

    return BikeModel::create(['manufacturer_id' => $mfr->id, 'name' => $name, 'slug' => $slug, 'displacement' => $cc]);
}

function makeReview(int $modelId, string $nickname, string $title, int $rating = 5): Review
{
    return Review::create([
        'bike_model_id' => $modelId, 'nickname' => $nickname, 'title' => $title,
        'body' => '使ってみての感想です。', 'rating' => $rating, 'is_approved' => true,
    ]);
}

it('reviews hub: 200, feed, maker filter, hides テスト seeds, shows CTA, no Review/Rating schema', function () {
    $honda = reviewHubModel('Honda', 'honda', 'PCX', 'pcx', 125);
    $yamaha = reviewHubModel('Yamaha', 'yamaha', 'R1', 'r1', 1000);

    makeReview($honda->id, 'たろう', 'よく走る良いバイク', 5);
    makeReview($yamaha->id, 'じろう', '速くて最高', 4);
    makeReview($honda->id, 'テスト', 'テスト投稿', 3); // 明らかなシード → 非表示

    $res = $this->get('/bikes/reviews')
        ->assertOk()
        ->assertSee('バイク 実車レビュー一覧')
        ->assertSee('よく走る良いバイク')   // 通常レビュー
        ->assertSee('速くて最高')
        ->assertSee('あなたのバイクのレビューを書く') // 投稿CTA
        ->assertSee('Honda')                 // メーカーフィルタ chip
        ->assertSee('Yamaha')
        ->assertDontSee('テスト投稿');       // "テスト"系は非表示

    // 個別 Review/Rating の JSON-LD は付けない（CollectionPage のみ）
    $res->assertSee('CollectionPage')
        ->assertDontSee('AggregateRating')
        ->assertDontSee('aggregateRating')
        ->assertDontSee('"@@type": "Review"', false);
});

it('reviews hub: maker filter narrows the feed', function () {
    $honda = reviewHubModel('Honda', 'honda', 'PCX', 'pcx', 125);
    $yamaha = reviewHubModel('Yamaha', 'yamaha', 'R1', 'r1', 1000);
    makeReview($honda->id, 'たろう', 'ホンダのレビュー本文', 5);
    makeReview($yamaha->id, 'じろう', 'ヤマハのレビュー本文', 4);

    $this->get('/bikes/reviews?maker='.$honda->manufacturer_id)
        ->assertOk()
        ->assertSee('ホンダのレビュー本文')
        ->assertDontSee('ヤマハのレビュー本文'); // Yamaha は除外
});

// ★ 新UI（4本柱）でトップの「最新レビュー」セクションを外したため、「すべてのレビューを見る」の
//   CTAは無くなった。トップからハブへ行けること（ナビ＝その他「オーナーレビュー」）は維持。
it('home page links to the reviews hub (nav)', function () {
    $honda = reviewHubModel('Honda', 'honda', 'PCX', 'pcx', 125);
    makeReview($honda->id, 'たろう', 'トップ用レビュー', 5);

    $this->get('/')
        ->assertOk()
        ->assertSee('href="'.route('bikes.reviews_index').'"', false)
        ->assertSee('オーナーレビュー');
});

it('review hub cards show a model thumbnail with lazy/fixed-ratio, and a fallback when no image', function () {
    $mfr = Manufacturer::forceCreate(['name' => 'Honda', 'slug' => 'honda']);
    $withImg = BikeModel::create(['manufacturer_id' => $mfr->id, 'name' => 'PCX', 'slug' => 'pcx', 'displacement' => 125, 'local_image_path' => ['bikes/pcx.jpg']]);
    $noImg = BikeModel::create(['manufacturer_id' => $mfr->id, 'name' => 'CB400', 'slug' => 'cb400', 'displacement' => 400]);
    makeReview($withImg->id, 'a', '画像ありレビュー');
    makeReview($noImg->id, 'b', '画像なしレビュー');

    $this->get('/bikes/reviews')
        ->assertOk()
        ->assertSee('loading="lazy"', false)      // サムネ img
        ->assertSee('aspect-[4/3]', false)        // CLS防止の固定アスペクト比
        ->assertSee('bikes/pcx.jpg', false)       // 画像ありモデルのサムネ
        ->assertSee('data-lucide="bike"', false); // 画像なしモデルのフォールバック
});
