<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Services\Parts\EbayPartExtractor;

// ------------------------------------------------------------------
// 出品から品番・表示用の項目を取り出すところ。
//
// ★ 品番はAPIの構造化項目と正規表現からだけ（AIには作らせない）。
// ★ 出品者情報は取り出さない。価格はその出品のぶんだけ。
// ------------------------------------------------------------------

function extractorModel(): BikeModel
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

it('mpn・aspects・タイトルの順で品番を取り出す', function () {
    $extractor = app(EbayPartExtractor::class);

    expect($extractor->extract([
        'title' => 'Suzuki GT750 float valve',
        'brand' => 'Suzuki',
        'mpn' => '13370-31010',
    ]))->toMatchArray(['part_number' => '13370-31010', 'source_field' => 'mpn']);

    expect($extractor->extract([
        'title' => 'Float valve for Suzuki',
        'localizedAspects' => [
            ['name' => 'Brand', 'value' => 'Suzuki'],
            ['name' => 'Manufacturer Part Number', 'value' => '13370-31010'],
        ],
    ]))->toMatchArray(['part_number' => '13370-31010', 'source_field' => 'aspects', 'brand' => 'Suzuki']);

    expect($extractor->extract([
        'title' => 'NTB brake shoe set 54401-31000 for Suzuki GT750',
        'brand' => 'NTB',
    ]))->toMatchArray(['part_number' => '54401-31000', 'source_field' => 'title']);

    expect($extractor->extract(['title' => 'Vintage motorcycle manual', 'brand' => 'Unbranded']))->toBeNull();
    expect($extractor->extract(['title' => 'part', 'mpn' => 'Does Not Apply']))->toBeNull();
});

it('品番でない文字列をMPN欄から拾わない（実データで見つかった形）', function () {
    $extractor = app(EbayPartExtractor::class);

    // 2026-12-05 の実データ。出品者がMPN欄に説明を書いている
    foreach ([
        'For HONDA PCX 125 150 160 2000-2024',
        'For YAMAHA Vino 125 50 2000-2023',
        'Steering Limiter Blocks Direction Stopper',
        'Ns   SEE PICS',
        'MULTIPLE P',
        'various',
        'motorcycle parts',
        'N/A',
    ] as $junk) {
        expect($extractor->extractAll(['title' => 'some part', 'mpn' => $junk]))
            ->toBe([], '「'.$junk.'」を品番として拾ってはいけない');
    }

    // 本物の品番は通る
    foreach (['1WD-WF01A-00', '13370-31010', '45107-MA3-006', '0640-1694', 'FOCYA03MCXXX105001A019', 'BS8-E1603-00'] as $real) {
        expect($extractor->extractAll(['mpn' => $real, 'brand' => 'Yamaha']))->toHaveCount(1);
    }
});

it('車種名・型式そのものは品番にしない', function () {
    $extractor = app(EbayPartExtractor::class);

    // 2026-12-06 の本番データで、品番として入ってしまっていた値
    foreach (['CMX250C', 'SR400C', 'CB400', 'PCX150', 'JA59', 'MC49', 'ZR902A'] as $modelName) {
        expect($extractor->extractAll(['mpn' => $modelName, 'brand' => 'Honda', 'title' => 'part']))
            ->toBe([], '「'.$modelName.'」は車種名・型式であって品番ではない');
    }

    // 区切りのある品番・長い英数字の品番は通る
    foreach (['K28-5531', '0705-0406', 'HCT125U0001'] as $real) {
        expect($extractor->extractAll(['mpn' => $real, 'brand' => 'Parts Unlimited']))->toHaveCount(1);
    }

    // ★ 「英字＋数字」でも、本物の社外品番は残す（数字が排気量でも型式の形でもない）
    foreach (['TBW1333', 'KJ1500', 'KJ2000'] as $real) {
        expect($extractor->extractAll(['mpn' => $real, 'brand' => 'TB Parts']))
            ->toHaveCount(1, '「'.$real.'」は社外の品番なので残す');
    }
});

it('1つの出品に品番が2つ並んでいたら、両方を取り出す', function () {
    $extractor = app(EbayPartExtractor::class);

    // eBayの実データにあった形（2026-12-05 SR400 の出品）
    $found = $extractor->extractAll([
        'title' => 'Yamaha SR400 side cover set',
        'brand' => 'Yamaha',
        'mpn' => '2RD-83570-10-00, 2RD-83540-20-00',
    ]);

    expect($found)->toHaveCount(2)
        ->and($found[0]['part_number'])->toBe('2RD-83570-10-00')
        ->and($found[1]['part_number'])->toBe('2RD-83540-20-00');

    expect($extractor->extractAll(['mpn' => '3HT-11310-20-00', 'brand' => 'Yamaha']))->toHaveCount(1);
});

it('表示に使う項目だけを取り出す（出品者・説明文は取り出さない）', function () {
    $row = app(EbayPartExtractor::class)->sourceRow([
        'itemId' => 'v1|1001|0',
        'title' => 'Suzuki GT750 float valve',
        'price' => ['value' => '48.00', 'currency' => 'USD'],
        'image' => ['imageUrl' => 'https://i.ebayimg.com/1001.jpg'],
        'itemWebUrl' => 'https://www.ebay.com/itm/1001',
        'itemAffiliateWebUrl' => 'https://www.ebay.com/itm/1001?campid=5339',
        'itemEndDate' => '2027-01-01T00:00:00.000Z',
        'categoryId' => '177925',
        'categoryIdPath' => '6000|6028|10063|177925',
        'categoryPath' => 'eBay Motors|Parts & Accessories|Motorcycle & Scooter Parts & Accessories|Brakes',
        'seller' => ['username' => 'someone', 'feedbackScore' => 999],
        'shortDescription' => '説明文',
        'estimatedAvailabilities' => [['estimatedAvailableQuantity' => 3]],
    ]);

    expect(array_keys($row))->toBe([
        'item_id', 'title', 'category_id', 'category_path', 'category_name_path',
        'image_url', 'item_web_url', 'item_affiliate_web_url',
        'price_value', 'price_currency', 'item_end_date',
    ])
        ->and($row['price_value'])->toBe(48.0)
        ->and($row['item_affiliate_web_url'])->toContain('campid=5339')
        // 判定に使うのはIDの並び。名前の並びは対応表を作るときに読むために持つ
        ->and($row['category_id'])->toBe('177925')
        ->and($row['category_path'])->toBe('6000|6028|10063|177925')
        ->and($row['category_name_path'])
        ->toBe('eBay Motors|Parts & Accessories|Motorcycle & Scooter Parts & Accessories|Brakes');

    // 出品者・説明文・在庫数はどこにも入っていない
    $dumped = json_encode($row, JSON_UNESCAPED_UNICODE);
    expect($dumped)->not->toContain('someone')
        ->and($dumped)->not->toContain('説明文')
        ->and($dumped)->not->toContain('feedbackScore');
});

it('カテゴリは親子が分かるときだけ path を持つ', function () {
    $extractor = app(EbayPartExtractor::class);

    // 検索結果の要約には categories[] しか無い。末端IDは取れるが親は分からない
    $row = $extractor->sourceRow([], [
        'itemId' => 'v1|2002|0',
        'title' => 'Honda Super Cub 110 brake shoe',
        'categories' => [['categoryId' => '177926', 'categoryName' => 'Brake Shoes']],
    ]);

    expect($row['category_id'])->toBe('177926')
        // ★ 末端IDだけを path として保存しない。親が分からないのに
        //   「10063 の下でない」と判断してしまうため
        ->and($row['category_path'])->toBeNull();

    // どちらも無ければ両方 null
    $empty = $extractor->sourceRow(['itemId' => 'v1|3003|0', 'title' => 'no category']);
    expect($empty['category_id'])->toBeNull()
        ->and($empty['category_path'])->toBeNull();
});

it('ブランドが分からない出品は、純正品番の形のものだけ残す', function () {
    $extractor = app(EbayPartExtractor::class);

    // 出品者の管理番号（実データ：ビーノの MC6176518）は品番にしない
    foreach (['MC6176518', 'ABC12345', '12345678', 'X-99'] as $sellerCode) {
        foreach (['Unbranded', '', 'Generic', 'no brand'] as $brand) {
            expect($extractor->extractAll(['mpn' => $sellerCode, 'brand' => $brand, 'title' => 'part']))
                ->toBe([], '「'.$sellerCode.'」（ブランド '.($brand ?: '空').'）を品番にしてはいけない');
        }
    }

    // 純正品番の形ならブランドが分からなくても残す
    foreach (['5YR-H5540-00', '77300-GT0-M00', '13370-31010', '2RD-83540-20-00', '93399-99932'] as $oem) {
        expect($extractor->extractAll(['mpn' => $oem, 'brand' => 'Unbranded']))
            ->toHaveCount(1, '「'.$oem.'」は純正品番の形なので残す');
    }

    // ブランドが分かっていれば、社外の管理番号もそのまま残す
    expect($extractor->extractAll(['mpn' => 'MC6176518', 'brand' => 'Parts Unlimited']))->toHaveCount(1)
        ->and($extractor->extractAll(['mpn' => '0705-0406', 'brand' => 'Parts Unlimited']))->toHaveCount(1);

    expect($extractor->brandKnown('Unbranded'))->toBeFalse()
        ->and($extractor->brandKnown(null))->toBeFalse()
        ->and($extractor->brandKnown('Yamaha'))->toBeTrue()
        ->and($extractor->looksLikeOemNumber('5YR-H5540-00'))->toBeTrue()
        ->and($extractor->looksLikeOemNumber('MC6176518'))->toBeFalse();
});

it('検索語と適合（Year/Make/Model）を車種から組み立てる', function () {
    $model = extractorModel();
    $extractor = app(EbayPartExtractor::class);

    expect($extractor->query($model))->toBe('Suzuki GT750 parts')
        ->and($extractor->compatibility($model))->toBe([
            'make' => 'Suzuki',
            'model' => 'GT750',
            'year' => '1971',
        ]);
});

it('日本語名しか無い車種は、英字の名前かslugを使う（eBayは英語圏）', function () {
    $model = extractorModel();
    $extractor = app(EbayPartExtractor::class);

    $model->display_name = 'ハンターカブ';
    $model->name = 'CT125';
    expect($extractor->modelKeyword($model))->toBe('CT125');

    $model->name = 'スーパーカブ50';
    $model->slug = 'super-cub-50';
    expect($extractor->modelKeyword($model))->toBe('super cub 50');
});

it('記号が混ざった品番は品番として扱わない（取り込みが崩れた行）', function () {
    $extractor = app(EbayPartExtractor::class);

    // ★ 2026-12-11 の本番データ。eBayのMPN欄に価格が混ざった形で入っていた。
    //   PartNumber::looksLike は弾いていたが、取り込み側のこの判定が緩く、保存されていた。
    expect($extractor->isSinglePartNumber('2MP1147$29'))->toBeFalse()
        ->and($extractor->isSinglePartNumber('2MP1147#29'))->toBeFalse()
        ->and($extractor->isSinglePartNumber('90105-KAZ-000*'))->toBeFalse()
        ->and($extractor->isSinglePartNumber('16211-KAZ-000(2)'))->toBeFalse()
        // 区切りで複数つながった行（これまでどおり）
        ->and($extractor->isSinglePartNumber('0451080，650144，634245'))->toBeFalse();

    // 英数字・ハイフン・ピリオドだけの品番は、これまでどおり通る
    expect($extractor->isSinglePartNumber('16211-KAZ-000'))->toBeTrue()
        ->and($extractor->isSinglePartNumber('2RD-83540-20-00'))->toBeTrue()
        ->and($extractor->isSinglePartNumber('93399-999Y3'))->toBeTrue()
        ->and($extractor->isSinglePartNumber('0705-0406'))->toBeTrue()
        ->and($extractor->isSinglePartNumber('TBW1333'))->toBeTrue()
        ->and($extractor->isSinglePartNumber('KJ1500'))->toBeTrue();
});
