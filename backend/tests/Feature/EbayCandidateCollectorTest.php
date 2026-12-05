<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\EbayCandidateEvidence;
use App\Models\EbayPartCandidate;
use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Services\Parts\Ebay\EbayMockSource;
use App\Services\Parts\EbayCandidateCollector;
use Illuminate\Support\Facades\Schema;

// ------------------------------------------------------------------
// eBay品番コレクター。
//
// ★ 集めるのは事実だけ：品番・ブランド・車種・年式・根拠の件数・取得日時。
//   価格・タイトル・商品URL・画像・出品者は保存しない。
// ★ 品番はAPIの構造化項目と正規表現からだけ取り出す（AIには作らせない）。
// ★ --apply は規約確認（ステップ0）が済むまで無効。
// ------------------------------------------------------------------

function ebayModel(): BikeModel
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
        'production_end_year' => 1977,
    ]);
}

it('mpn・aspects・タイトルの順で品番を取り出す', function () {
    $collector = app(EbayCandidateCollector::class);

    // ① mpn がある
    expect($collector->extract([
        'title' => 'Suzuki GT750 float valve',
        'brand' => 'Suzuki',
        'mpn' => '13370-31010',
    ]))->toMatchArray(['part_number' => '13370-31010', 'source_field' => 'mpn']);

    // ② mpn が無く aspects にある
    expect($collector->extract([
        'title' => 'Float valve for Suzuki',
        'localizedAspects' => [
            ['name' => 'Brand', 'value' => 'Suzuki'],
            ['name' => 'Manufacturer Part Number', 'value' => '13370-31010'],
        ],
    ]))->toMatchArray(['part_number' => '13370-31010', 'source_field' => 'aspects', 'brand' => 'Suzuki']);

    // ③ タイトルからの正規表現
    expect($collector->extract([
        'title' => 'NTB brake shoe set 54401-31000 for Suzuki GT750',
        'brand' => 'NTB',
    ]))->toMatchArray(['part_number' => '54401-31000', 'source_field' => 'title']);

    // ④ どこにも品番が無い
    expect($collector->extract(['title' => 'Vintage motorcycle manual', 'brand' => 'Unbranded']))->toBeNull();

    // 「Does Not Apply」のような無意味な値は品番にしない
    expect($collector->extract(['title' => 'part', 'mpn' => 'Does Not Apply']))->toBeNull();
});

it('1つの出品に品番が2つ並んでいたら、両方を候補にする', function () {
    $collector = app(EbayCandidateCollector::class);

    // eBayの実データにあった形（2026-12-05 SR400 の出品）
    $found = $collector->extractAll([
        'title' => 'Yamaha SR400 side cover set',
        'brand' => 'Yamaha',
        'mpn' => '2RD-83570-10-00, 2RD-83540-20-00',
    ]);

    expect($found)->toHaveCount(2)
        ->and($found[0]['part_number'])->toBe('2RD-83570-10-00')
        ->and($found[1]['part_number'])->toBe('2RD-83540-20-00')
        ->and($found[1]['source_field'])->toBe('mpn');

    // 区切りが無ければ1つのまま（品番の途中で割らない）
    expect($collector->extractAll(['mpn' => '3HT-11310-20-00', 'brand' => 'Yamaha']))->toHaveCount(1);
});

it('異なる出品3件以上で multi、1〜2件で single', function () {
    $model = ebayModel();

    $result = app(EbayCandidateCollector::class)->collect($model, new EbayMockSource);

    $byNumber = collect($result['candidates'])->keyBy('part_number_normalized');

    // 13370-31010 は 3件（mpn×2 + aspects×1）
    expect($byNumber['1337031010']['evidence_count'])->toBe(3)
        ->and($byNumber['1337031010']['confidence'])->toBe('multi')
        // 出どころは強いほう（mpn）が残る
        ->and($byNumber['1337031010']['source_field'])->toBe('mpn')
        // 1件ずつのものは single
        ->and($byNumber['3211031000']['evidence_count'])->toBe(1)
        ->and($byNumber['3211031000']['confidence'])->toBe('single')
        ->and($byNumber['5440131000']['confidence'])->toBe('single')
        // 品番の無い出品は候補にならない
        ->and($result['skipped_no_part_number'])->toBe(1);
});

it('ブランドで純正候補（oem）とそれ以外を分ける', function () {
    $model = ebayModel();

    $result = app(EbayCandidateCollector::class)->collect($model, new EbayMockSource);
    $byNumber = collect($result['candidates'])->keyBy('part_number_normalized');

    expect($byNumber['1337031010']['kind'])->toBe('oem')      // Suzuki
        ->and($byNumber['5440131000']['kind'])->toBe('aftermarket'); // NTB
});

it('dry-run ではDBが1行も変わらない', function () {
    $model = ebayModel();

    $result = app(EbayCandidateCollector::class)->collect($model, new EbayMockSource, false);

    expect($result['candidates'])->not->toBeEmpty()
        ->and($result['applied'])->toBeFalse()
        ->and(EbayPartCandidate::count())->toBe(0)
        ->and(EbayCandidateEvidence::count())->toBe(0)
        ->and(ModelPart::count())->toBe(0);
});

it('規約確認が済むまで --apply は効かない（既定）', function () {
    $model = ebayModel();

    expect(config('ebay.apply_enabled'))->toBeFalse();

    $result = app(EbayCandidateCollector::class)->collect($model, new EbayMockSource, true);

    expect($result['applied'])->toBeFalse()
        ->and(EbayPartCandidate::count())->toBe(0);
});

it('規約確認が済めば保存できる（価格・説明文・出品者は保存しない）', function () {
    $model = ebayModel();
    config(['ebay.apply_enabled' => true]);

    $result = app(EbayCandidateCollector::class)->collect($model, new EbayMockSource, true);

    expect($result['applied'])->toBeTrue()
        ->and(EbayPartCandidate::count())->toBe(count($result['candidates']));

    $candidate = EbayPartCandidate::where('part_number_normalized', '1337031010')->sole();
    expect($candidate->evidence_count)->toBe(3)
        ->and($candidate->confidence())->toBe('multi')
        ->and($candidate->brand)->toBe('Suzuki')
        ->and($candidate->kind)->toBe('oem')
        ->and($candidate->year_from)->toBe(1971)
        ->and($candidate->year_to)->toBe(1977)
        ->and($candidate->first_seen_at)->not->toBeNull();

    // 根拠は item_id だけ
    expect($candidate->evidence()->count())->toBe(3)
        ->and(array_keys(EbayCandidateEvidence::first()->getAttributes()))
        ->toBe(['id', 'ebay_part_candidate_id', 'item_id', 'seen_at']);

    // テーブルに出品まわりの列そのものが無い
    $columns = Schema::getColumnListing('ebay_part_candidates');
    foreach (['price', 'title', 'item_web_url', 'image', 'image_url', 'seller', 'seller_id', 'description'] as $forbidden) {
        expect($columns)->not->toContain($forbidden);
    }

    // 保存した値のどこにも価格・出品者・URLが混ざっていない
    $dumped = json_encode(EbayPartCandidate::with('evidence')->get()->toArray(), JSON_UNESCAPED_UNICODE);
    expect($dumped)->not->toContain('48.00')
        ->and($dumped)->not->toContain('mock_seller_a')
        ->and($dumped)->not->toContain('ebay.com/itm');
});

it('二度集めても同じ出品は二重に数えない', function () {
    $model = ebayModel();
    config(['ebay.apply_enabled' => true]);

    $collector = app(EbayCandidateCollector::class);
    $collector->collect($model, new EbayMockSource, true);
    $collector->collect($model, new EbayMockSource, true);

    $candidate = EbayPartCandidate::where('part_number_normalized', '1337031010')->sole();

    // 候補は3品番（13370-31010 / 32110-31000 / 54401-31000）。二度目で増えない
    expect(EbayPartCandidate::where('bike_model_id', $model->id)->count())->toBe(3)
        ->and($candidate->evidence_count)->toBe(3);
});

it('古い根拠（item_id）は期限で消える', function () {
    $model = ebayModel();
    config(['ebay.apply_enabled' => true, 'ebay.evidence_ttl_hours' => 24]);

    $collector = app(EbayCandidateCollector::class);
    $collector->collect($model, new EbayMockSource, true);

    expect($collector->purgeExpiredEvidence())->toBe(0);   // まだ新しい

    $this->travel(25)->hours();

    expect($collector->purgeExpiredEvidence())->toBeGreaterThan(0)
        ->and(EbayCandidateEvidence::count())->toBe(0)
        // 件数（事実）は残す
        ->and(EbayPartCandidate::where('part_number_normalized', '1337031010')->sole()->evidence_count)->toBe(3);
});

it('適合つきで0件なら、適合を外して1回だけ引き直す', function () {
    $model = ebayModel();

    // 1回目（適合つき）は0件、2回目（適合なし）は返す取得口
    $source = new class implements App\Services\Parts\Ebay\BrowseSource
    {
        /** @var array<int, array<string, mixed>> */
        public array $calls = [];

        public function search(string $query, ?string $categoryId = null, array $compatibility = [], int $limit = 20, int $offset = 0): array
        {
            $this->calls[] = $compatibility;

            return [
                'items' => $compatibility === [] ? (new App\Services\Parts\Ebay\EbayMockSource)->search($query)['items'] : [],
                'total' => $compatibility === [] ? 6 : 0,
                'warnings' => [],
                'params' => ['q' => $query],
                'ok' => true,
            ];
        }

        public function getItem(string $itemId): ?array
        {
            return (new App\Services\Parts\Ebay\EbayMockSource)->getItem($itemId);
        }

        public function label(): string
        {
            return 'テスト用';
        }

        public function isLive(): bool
        {
            return false;
        }

        public function checkConnection(): array
        {
            return ['ok' => true, 'status' => null, 'message' => 'OK'];
        }
    };

    $result = app(EbayCandidateCollector::class)->collect($model, $source);

    expect($source->calls)->toHaveCount(2)              // 引き直しは1回だけ
        ->and($source->calls[0])->not->toBe([])          // 1回目は適合つき
        ->and($source->calls[1])->toBe([])               // 2回目は適合なし
        ->and($result['retried_without_compatibility'])->toBeTrue()
        ->and($result['candidates'])->not->toBeEmpty();
});

it('検索語と適合（Year/Make/Model）を車種から組み立てる', function () {
    $model = ebayModel();
    $collector = app(EbayCandidateCollector::class);

    expect($collector->query($model))->toBe('Suzuki GT750 parts')
        ->and($collector->compatibility($model))->toBe([
            'make' => 'Suzuki',
            'model' => 'GT750',
            'year' => '1971',
        ]);
});

it('日本語名しか無い車種は、英字の名前かslugを使う（eBayは英語圏）', function () {
    $model = ebayModel();
    $collector = app(EbayCandidateCollector::class);

    // display_name が日本語なら name（英字）を使う
    $model->display_name = 'ハンターカブ';
    $model->name = 'CT125';
    expect($collector->modelKeyword($model))->toBe('CT125');

    // どちらも日本語なら slug から起こす
    $model->name = 'スーパーカブ50';
    $model->slug = 'super-cub-50';
    expect($collector->modelKeyword($model))->toBe('super cub 50')
        ->and($collector->query($model))->toBe('Suzuki super cub 50 parts');
});
