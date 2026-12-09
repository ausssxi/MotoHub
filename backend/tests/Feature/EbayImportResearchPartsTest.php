<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\Manufacturer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

/*
 * 調査TSV（parts:ebay-jdm-research）の品番を ebay_parts に取り込むコマンド。
 *
 * 見張ること:
 *   1. 紐付けるのは「出品タイトルに車種名・型式が書いてある」行だけ
 *   2. タイトルが2車種以上に当たる行は捨てる（少なくても正しい）
 *   3. --skip-models で指定した車種は紐付けに使わない
 *   4. 既定は dry-run。DBに書かない。--execute は EBAY_APPLY_ENABLED=true のときだけ
 *   5. 既存の(車種,品番)は「既存」、それ以外は「新規」として分けて数える
 */

uses(RefreshDatabase::class);

function impMaker(): Manufacturer
{
    return Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);
}

function impModel(string $name, string $slug, array $overrides = []): BikeModel
{
    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => impMaker()->id,
        'name' => $name,
        'display_name' => $name,
        'slug' => $slug,
        'displacement' => 249,
    ], $overrides));
}

/**
 * 調査TSVを作る。$rows は [品番, 出品数, タイトル例, URL例] の配列。
 *
 * @param  array<int, array<int, string>>  $rows
 */
function impTsv(array $rows): string
{
    $lines = [
        '# eBay 日本専用車種の新品純正部品 調査',
        implode("\t", ['品番', 'メーカー', '出品数', '車種', '最安($)', 'タイトル例', 'URL例']),
    ];

    foreach ($rows as $row) {
        [$mpn, $count, $title, $url] = $row;
        $lines[] = implode("\t", [$mpn, 'ホンダ', $count, '（検索に使った車種）', '100.00', $title, $url]);
    }

    $path = tempnam(sys_get_temp_dir(), 'research').'.tsv';
    file_put_contents($path, implode("\n", $lines)."\n");

    return $path;
}

beforeEach(function () {
    config([
        'ebay.apply_enabled' => true,
        // テスト用の別名表（本物の config/ebay_model_aliases.php は使わない）
        'ebay_model_aliases' => [
            'cbr250rr' => ['CBR250RR', 'MC51'],
            'vtr250' => ['VTR250', 'MC33'],
        ],
    ]);
});

it('タイトルに車種名があれば紐付けて「新規」と数える', function () {
    impModel('CBR250RR', 'cbr250rr', ['model_code' => 'ホンダ・8BK-MC51']);

    $tsv = impTsv([
        ['22210-K64-305', '3', 'HONDA Genuine CBR250RR MC51 Clutch Outer 22210-K64-305 New', 'https://www.ebay.com/itm/123456789'],
    ]);

    Artisan::call('parts:ebay-import-research', ['tsv' => $tsv]);
    $out = Artisan::output();

    expect($out)->toContain('うち新規           : 1件')
        ->toContain('CBR250RR');

    // ドライランなのでDBには書かない
    expect(EbayPart::count())->toBe(0);
});

it('タイトルに車種名・型式が無ければ紐付けない（検索に使った車種名では紐付けない）', function () {
    impModel('CBR250RR', 'cbr250rr', ['model_code' => 'ホンダ・8BK-MC51']);

    // タイトルに車種名が無い（調査の検索語は「車種」列にあるだけ）
    $tsv = impTsv([
        ['22210-K64-305', '3', 'HONDA Genuine Clutch Outer 22210-K64-305 New Japan', 'https://www.ebay.com/itm/123456789'],
    ]);

    Artisan::call('parts:ebay-import-research', ['tsv' => $tsv]);

    expect(Artisan::output())->toContain('タイトルに車種名・型式が無い');
});

it('タイトルが2車種に当たる行は捨てる', function () {
    impModel('CBR250RR', 'cbr250rr', ['model_code' => 'ホンダ・8BK-MC51']);
    impModel('VTR250', 'vtr250', ['model_code' => 'ホンダ・MC33']);

    $tsv = impTsv([
        ['06455-KY2-305', '2', 'HONDA Genuine Brake Pad for CBR250RR VTR250 06455-KY2-305', 'https://www.ebay.com/itm/222222222'],
    ]);

    Artisan::call('parts:ebay-import-research', ['tsv' => $tsv]);

    expect(Artisan::output())->toContain('複数の車種に当たる');
});

it('--skip-models で指定した車種は紐付けに使わない', function () {
    $model = impModel('CBR250RR', 'cbr250rr', ['model_code' => 'ホンダ・8BK-MC51']);

    $tsv = impTsv([
        ['22210-K64-305', '3', 'HONDA Genuine CBR250RR MC51 Clutch Outer 22210-K64-305 New', 'https://www.ebay.com/itm/123456789'],
    ]);

    // IDで外す
    Artisan::call('parts:ebay-import-research', ['tsv' => $tsv, '--skip-models' => (string) $model->id]);
    $out = Artisan::output();

    expect($out)->toContain('紐付けに使わない車種')
        ->toContain('車種に紐付けできた   : 0件')
        ->toContain('タイトルに車種名・型式が無い');

    // slugでも外せる
    Artisan::call('parts:ebay-import-research', ['tsv' => $tsv, '--skip-models' => 'cbr250rr']);

    expect(Artisan::output())->toContain('車種に紐付けできた   : 0件');
});

it('すでに入っている(車種,品番)は「既存」として数える', function () {
    $model = impModel('CBR250RR', 'cbr250rr', ['model_code' => 'ホンダ・8BK-MC51']);

    EbayPart::create([
        'bike_model_id' => $model->id,
        'mpn' => EbayPart::normalize('22210-K64-305'),
        'mpn_raw' => '22210-K64-305',
        'category' => 'genuine',
        'source' => 'title',
        'live_count' => 1,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    $tsv = impTsv([
        ['22210-K64-305', '3', 'HONDA Genuine CBR250RR MC51 Clutch Outer 22210-K64-305 New', 'https://www.ebay.com/itm/123456789'],
    ]);

    Artisan::call('parts:ebay-import-research', ['tsv' => $tsv]);

    expect(Artisan::output())->toContain('うち新規           : 0件')
        ->toContain('うち既存           : 1件');
});

it('--execute は EBAY_APPLY_ENABLED=true のときだけ通る', function () {
    impModel('CBR250RR', 'cbr250rr', ['model_code' => 'ホンダ・8BK-MC51']);
    config(['ebay.apply_enabled' => false]);

    $tsv = impTsv([
        ['22210-K64-305', '3', 'HONDA Genuine CBR250RR MC51 Clutch Outer 22210-K64-305 New', 'https://www.ebay.com/itm/123456789'],
    ]);

    $code = Artisan::call('parts:ebay-import-research', ['tsv' => $tsv, '--execute' => true]);

    expect($code)->toBe(1)
        ->and(EbayPart::count())->toBe(0);
});

it('--execute で品番と根拠の出品を1件ずつ保存する', function () {
    $model = impModel('CBR250RR', 'cbr250rr', ['model_code' => 'ホンダ・8BK-MC51']);

    $tsv = impTsv([
        ['22210-K64-305', '26', 'HONDA Genuine CBR250RR MC51 Clutch Outer 22210-K64-305 New', 'https://www.ebay.com/itm/123456789'],
    ]);

    Artisan::call('parts:ebay-import-research', ['tsv' => $tsv, '--execute' => true]);

    // ★ --execute のときに「DB変更なし」と出さない（嘘になるため）
    expect(Artisan::output())->toContain('このあと保存します')
        ->not->toContain('DB変更なし');

    $part = EbayPart::where('bike_model_id', $model->id)->first();

    expect($part)->not->toBeNull()
        ->and($part->mpn)->toBe(EbayPart::normalize('22210-K64-305'))
        // 品番はタイトルから取ったので source は title
        ->and($part->source)->toBe('title')
        // TSVはタイトル例が1件だけなので、根拠（出品）も1件
        ->and($part->live_count)->toBe(1)
        ->and($part->sources()->count())->toBe(1);

    $source = $part->sources()->first();
    expect($source->item_id)->toBe('123456789')
        ->and($source->is_live)->toBeTrue()
        ->and($source->checked_at)->not->toBeNull();
});
