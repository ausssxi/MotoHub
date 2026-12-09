<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Listing;
use App\Models\Manufacturer;
use App\Models\Site;
use App\Support\BikeModelNameVariants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

/*
 * 英語名/カタカナ名で分かれている車種の検出（model:name-variants）。
 *
 * 見張ること:
 *   1. 「CB400SUPER FOUR」と「cb400スーパーフォア」を同じ組として拾う
 *   2. カタカナを消して比べない（「スーパーカブ50プロ」と「スーパーカブ50」を同一視しない）
 *   3. 統合先（canonical）は在庫の多い方
 *   4. DBには一切書き込まない
 *   5. 承認（y）した行だけ model:merge-pairs 用のCSVになる。IDを入れ替えたらその通りに出す
 */

uses(RefreshDatabase::class);

function nvModel(string $name, ?int $displacement = null, array $overrides = []): BikeModel
{
    $mfr = Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);

    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => $mfr->id,
        'name' => $name,
        'displacement' => $displacement,
        'slug' => 'nv-'.bin2hex(random_bytes(4)),
    ], $overrides));
}

function nvStock(BikeModel $model, int $count): void
{
    $site = Site::first();
    if ($site === null) {
        $site = new Site;
        $site->forceFill(['name' => 'テストサイト '.uniqid()])->save();
    }

    foreach (range(1, $count) as $i) {
        Listing::forceCreate([
            'bike_model_id' => $model->id,
            'site_id' => $site->id,
            'source_url' => 'https://example.test/'.bin2hex(random_bytes(5)),
            'title' => 'テスト出品',
            'total_price' => 500000,
            'condition' => '中古車',
            'is_sold_out' => false,
        ]);
    }
}

function nvTmp(string $ext): string
{
    return storage_path('framework/testing/name-variants-'.bin2hex(random_bytes(4)).'.'.$ext);
}

// ─────────────────────────────── 比較キー

it('カタカナ名と英語名が同じキーになる', function () {
    expect(BikeModelNameVariants::key('CB400SUPER FOUR'))
        ->toBe(BikeModelNameVariants::key('cb400スーパーフォア'));

    expect(BikeModelNameVariants::key('NINJA 250'))->toBe(BikeModelNameVariants::key('ニンジャ 250'));
    expect(BikeModelNameVariants::key('ZEPHYR 1100'))->toBe(BikeModelNameVariants::key('ゼファー1100'));
    // 逆向き（英語名のほうが少数派）でも同じキーになる
    expect(BikeModelNameVariants::key('Hayabusa'))->toBe(BikeModelNameVariants::key('ハヤブサ'));
});

it('対応表に無いカタカナは残すので、別車種が同じキーにならない', function () {
    // 「プロ」は PRO に置換されるが、置換後も語として残るので別キーのまま
    expect(BikeModelNameVariants::key('スーパーカブ50プロ'))
        ->not->toBe(BikeModelNameVariants::key('スーパーカブ50'));

    expect(BikeModelNameVariants::key('CB400SUPER FOUR'))
        ->not->toBe(BikeModelNameVariants::key('CB400SUPER BOLDOR'));
});

it('末尾の + は別グレードとして残す', function () {
    // NINJA H2 SX SE と SE+ は別グレード。「+」を落とすと同じ組として出てしまう
    expect(BikeModelNameVariants::key('ninja h2 sx se'))
        ->not->toBe(BikeModelNameVariants::key('ninja h2 sx se+'));

    // それでも カタカナ/英語 の違いは畳める
    expect(BikeModelNameVariants::key('ninja h2 sx se+'))
        ->toBe(BikeModelNameVariants::key('ニンジャ h2 sx se+'));
});

it('かなを含むかどうかを判定できる', function () {
    expect(BikeModelNameVariants::hasKana('cb400スーパーフォア'))->toBeTrue()
        ->and(BikeModelNameVariants::hasKana('CB400SUPER FOUR'))->toBeFalse()
        ->and(BikeModelNameVariants::hasKana('ぜふぁー400'))->toBeTrue();
});

// ─────────────────────────────── 検出

it('英語名とカタカナ名の組を検出し、在庫の多い方を統合先にする', function () {
    $english = nvModel('CB400SUPER FOUR');
    $kana = nvModel('cb400スーパーフォア');
    nvStock($english, 3);
    nvStock($kana, 1);

    $out = nvTmp('tsv');
    Artisan::call('model:name-variants', ['--out' => $out]);

    $lines = file($out, FILE_IGNORE_NEW_LINES);
    expect($lines[0])->toStartWith('承認');

    $row = explode("\t", $lines[1]);
    expect($row[1])->toBe((string) $english->id)   // 統合先ID = 在庫3台の英語名
        ->and($row[3])->toBe('3')
        ->and($row[4])->toBe((string) $kana->id)   // 統合元ID = 在庫1台のカタカナ名
        ->and($row[6])->toBe('1')
        ->and($row[0])->toBe('');                  // 承認は空（人が入れる）

    // ★ DBは変わっていない
    expect(BikeModel::find($kana->id)->merged_into_id)->toBeNull();
});

it('どちらもカタカナ・どちらも英語の組は出さない', function () {
    // 同じキーになるが表記体系が同じ（＝空白のゆれ）組は model:dedup の担当。ここでは拾わない
    $kanaA = nvModel('ニンジャ250');
    $kanaB = nvModel('ニンジャ 250');
    $latinA = nvModel('ZEPHYR750');
    $latinB = nvModel('ZEPHYR 750');
    nvStock($kanaA, 2);
    nvStock($latinA, 2);

    $out = nvTmp('tsv');
    Artisan::call('model:name-variants', ['--out' => $out]);

    $contents = file_get_contents($out);
    expect($contents)->not->toContain((string) $kanaB->id)
        ->not->toContain((string) $latinB->id);
});

it('すでに統合済みの車種は候補にしない', function () {
    $english = nvModel('NINJA 250');
    $kana = nvModel('ニンジャ 250', null, ['merged_into_id' => $english->id, 'merged_at' => now()]);
    nvStock($english, 2);

    $out = nvTmp('tsv');
    Artisan::call('model:name-variants', ['--out' => $out]);

    expect(file_get_contents($out))->not->toContain((string) $kana->id);
});

it('排気量が違う組には印をつける（消さずに残す）', function () {
    $english = nvModel('NINJA 400', 399);
    $kana = nvModel('ニンジャ 400', 250);
    nvStock($english, 2);
    nvStock($kana, 1);

    $out = nvTmp('tsv');
    Artisan::call('model:name-variants', ['--out' => $out]);

    $contents = file_get_contents($out);
    expect($contents)->toContain((string) $kana->id)
        ->toContain('排気量不一致');
});

it('--min-stock で在庫の少ない組を省ける', function () {
    $english = nvModel('ZEPHYR 1100');
    $kana = nvModel('ゼファー1100');
    nvStock($english, 1);
    nvStock($kana, 1);

    $out = nvTmp('tsv');
    Artisan::call('model:name-variants', ['--out' => $out, '--min-stock' => 5]);

    expect(file_get_contents($out))->not->toContain((string) $kana->id);
});

// ─────────────────────────────── TSV → CSV

it('承認した行だけ model:merge-pairs 用のCSVになる', function () {
    $english = nvModel('NINJA 650');
    $kana = nvModel('ニンジャ 650');
    $other = nvModel('ZEPHYR 750');
    $otherKana = nvModel('ゼファー750');

    $tsv = nvTmp('tsv');
    file_put_contents($tsv, implode("\n", [
        implode("\t", ['承認', '統合先ID', '統合先name', '統合先在庫', '統合元ID', '統合元name', '統合元在庫', 'メーカー', 'キー', '備考']),
        implode("\t", ['y', (string) $english->id, 'NINJA 650', '5', (string) $kana->id, 'ニンジャ 650', '1', 'カワサキ', 'ninja650', '']),
        implode("\t", ['', (string) $other->id, 'ZEPHYR 750', '5', (string) $otherKana->id, 'ゼファー750', '1', 'カワサキ', 'zephyr750', '']),
    ])."\n");

    $csv = nvTmp('csv');
    Artisan::call('model:name-variants', ['--from-tsv' => $tsv, '--to-csv' => $csv]);

    $pairs = collect(file($csv, FILE_IGNORE_NEW_LINES))
        ->reject(fn (string $l) => trim($l) === '' || str_starts_with(trim($l), '#'))
        ->values();

    expect($pairs)->toHaveCount(1)
        ->and($pairs[0])->toBe($english->id.','.$kana->id);
});

it('統合先と統合元のIDを入れ替えたら、その通りにCSVへ出す', function () {
    $english = nvModel('AXIS Z');
    $kana = nvModel('アクシス z');

    // 人がTSVで「カタカナ名を残す」と決めたケース（在庫が多い方が正しいとは限らない）
    $tsv = nvTmp('tsv');
    file_put_contents($tsv, implode("\n", [
        implode("\t", ['承認', '統合先ID', '統合先name', '統合先在庫', '統合元ID', '統合元name', '統合元在庫', 'メーカー', 'キー', '備考']),
        implode("\t", ['y', (string) $kana->id, 'アクシス z', '1', (string) $english->id, 'AXIS Z', '5', 'ヤマハ', 'axisz', '']),
    ])."\n");

    $csv = nvTmp('csv');
    Artisan::call('model:name-variants', ['--from-tsv' => $tsv, '--to-csv' => $csv]);

    $pairs = collect(file($csv, FILE_IGNORE_NEW_LINES))
        ->reject(fn (string $l) => trim($l) === '' || str_starts_with(trim($l), '#'))
        ->values();

    expect($pairs[0])->toBe($kana->id.','.$english->id);
});

it('統合済み・存在しないIDの行はCSVに出さない', function () {
    $canonical = nvModel('VULCAN S');
    $alreadyMerged = nvModel('バルカン s', null, ['merged_into_id' => $canonical->id, 'merged_at' => now()]);

    $tsv = nvTmp('tsv');
    file_put_contents($tsv, implode("\n", [
        implode("\t", ['承認', '統合先ID', '統合先name', '統合先在庫', '統合元ID', '統合元name', '統合元在庫', 'メーカー', 'キー', '備考']),
        implode("\t", ['y', (string) $canonical->id, 'VULCAN S', '5', (string) $alreadyMerged->id, 'バルカン s', '0', 'カワサキ', 'vulcans', '']),
        implode("\t", ['y', (string) $canonical->id, 'VULCAN S', '5', '99999999', '無い車種', '0', 'カワサキ', 'x', '']),
    ])."\n");

    $csv = nvTmp('csv');
    $code = Artisan::call('model:name-variants', ['--from-tsv' => $tsv, '--to-csv' => $csv]);

    expect($code)->toBe(0)
        // 有効な行が1つも無いのでCSVは作らない
        ->and(is_file($csv))->toBeFalse()
        ->and(Artisan::output())->toContain('既に統合済み');
});
