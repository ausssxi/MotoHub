<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Models\ModelFitment;
use App\Support\MallSearchLink;

// ------------------------------------------------------------------
// 車種パーツマップ（/bikes/{メーカー}/{車種}/parts の上部）。
//
// 「適合」と出すのは model_fitments の verified_at がある行だけ。
// 無い部品は「未登録」「要確認」として検索リンクに切り替える（推測で適合を作らない）。
// ------------------------------------------------------------------

function mapModel(array $attrs = []): BikeModel
{
    $mfr = Manufacturer::where('slug', 'yamaha')->first()
        ?? Manufacturer::forceCreate(['name' => 'ヤマハ', 'slug' => 'yamaha']);

    // model_code / tire_size_* は fillable ではないので forceFill で入れる（既存の仕様）
    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => $mfr->id,
        'name' => 'sr400',
        'display_name' => 'SR400',
        'slug' => 'sr400',
        'displacement' => 399,
    ], $attrs));
}

/** Blade は href の & を &amp; に escape するので、比較もescapeしてから行う */
function mapHref(string $url): string
{
    return e($url);
}

function mapUrl(BikeModel $model): string
{
    return route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]);
}

/** @param array<string,mixed> $attrs */
function mapFitment(BikeModel $model, string $task, string $partNo, array $attrs = []): ModelFitment
{
    return ModelFitment::create(array_merge([
        'bike_model_id' => $model->id,
        'task' => $task,
        'frame_code' => '',
        'year_range' => '',
        'recommended_part_no' => $partNo,
        'verified_at' => '2026-12-01',
    ], $attrs));
}

it('確認済みの適合があると「適合」バッジと値が出る', function () {
    $model = mapModel();
    mapFitment($model, 'plug', 'BPR6ES');

    $res = $this->get(mapUrl($model))->assertOk();

    $res->assertSee('適合')
        ->assertSee('BPR6ES')
        ->assertSee('スパークプラグ');
});

it('verified_at が無い適合は「適合」として出さない（バッジも付けない）', function () {
    $model = mapModel();
    mapFitment($model, 'plug', 'BPR6ES', ['verified_at' => null]);

    $res = $this->get(mapUrl($model))->assertOk();

    // ★ 2026-12-07 変更：「未登録」「要確認」のバッジは出さない（データが無い行には何も付けない）
    $res->assertDontSee('BPR6ES')
        ->assertDontSee('未登録')
        ->assertDontSee('要確認</span>', false);
});

it('適合データが無い部品は、バッジを付けずに検索リンクへ切り替わる', function () {
    $model = mapModel(['model_code' => '2BL-RH16J']);

    $res = $this->get(mapUrl($model))->assertOk();
    $html = $res->getContent();

    // バッジは出さないが、探す導線（検索リンク）は残す
    expect($html)->not->toContain('未登録');
    // 検索リンクは「メーカー名 車種名 部品名」（型式は入れない）
    expect($html)->toContain(mapHref(MallSearchLink::amazon('ヤマハ SR400 バッテリー')));
});

it('検索語は「メーカー名 車種名 部品名」。型式は入れない', function () {
    // ★ 2026-12-03 変更：型式まで入れると0件になりやすかったため、検索語からは外した
    //   （型式は画面には出す）。
    $model = mapModel(['model_code' => '2BL-RH16J']);

    $html = $this->get(mapUrl($model))->assertOk()->getContent();

    expect($html)->toContain(mapHref(MallSearchLink::amazon('ヤマハ SR400 オイルフィルター')))
        ->and($html)->not->toContain(mapHref(MallSearchLink::amazon('ヤマハ SR400 2BL-RH16J オイルフィルター')));

    // 型式は「型式：」として表示はされる
    expect($html)->toContain('2BL-RH16J');
});

it('型式の「メーカー名・」接頭は表示時に落とす（元データは変えない）', function () {
    $model = mapModel(['model_code' => 'ホンダ・JBH-AC16']);

    $html = $this->get(mapUrl($model))->assertOk()->getContent();

    expect($html)->toContain('型式：JBH-AC16')
        ->and($model->fresh()->model_code)->toBe('ホンダ・JBH-AC16');
});

it('0件のときの逃げ道として、部品名だけの検索リンクも出す', function () {
    $model = mapModel();

    $html = $this->get(mapUrl($model))->assertOk()->getContent();

    // 逃げ道はMotoHubの価格比較ページ（1本だけ出す）
    expect($html)->toContain('0件のときは')
        ->and($html)->toContain(mapHref(route('parts.compare', ['keyword' => 'オイルフィルター', 'ref' => 'parts-map'])));
});

it('タイヤはスペック表記（要確認）として出し、「適合」にはしない', function () {
    $model = mapModel(['tire_size_front' => '90/100-18M/C 54S（チューブタイプ）']);

    $res = $this->get(mapUrl($model))->assertOk();

    $res->assertSee('スペック表記（要確認）')
        ->assertSee('90/100-18');
});

it('タイヤの検索語はサイズだけ（車種名を入れない）', function () {
    // ★ 2026-12-03 変更：車種名を入れると0件になりやすいので「サイズ＋タイヤ」で検索する
    $model = mapModel(['tire_size_front' => '90/100-18M/C 54S（チューブタイプ）']);

    $html = $this->get(mapUrl($model))->assertOk()->getContent();

    expect($html)->toContain(mapHref(MallSearchLink::amazon('90/100-18 タイヤ')))
        ->and($html)->not->toContain(mapHref(MallSearchLink::amazon('ヤマハ SR400 フロントタイヤ')));
});

it('バッテリー・プラグは型番だけで検索する', function () {
    $model = mapModel();
    mapFitment($model, 'battery', 'GT4B-5');
    mapFitment($model, 'plug', 'BPR6ES');

    $html = $this->get(mapUrl($model))->assertOk()->getContent();

    expect($html)->toContain(mapHref(MallSearchLink::amazon('GT4B-5')))
        ->and($html)->toContain(mapHref(MallSearchLink::amazon('BPR6ES')))
        ->and($html)->not->toContain(mapHref(MallSearchLink::amazon('ヤマハ SR400 バッテリー')));
});

it('MotoHub側のリンクは価格比較ページ（HTML）で、JSON APIには飛ばさない', function () {
    $model = mapModel();

    $html = $this->get(mapUrl($model))->assertOk()->getContent();

    expect($html)->toContain(mapHref(route('parts.compare', ['keyword' => 'ヤマハ SR400 オイルフィルター', 'ref' => 'parts-map'])))
        ->and($html)->not->toContain('/parts/search');
});

it('タイヤの旧表記（2.75-21 4PR）はサイズ本体だけを取り出す', function () {
    // セロー225 のような旧いインチ表記。「4PR」まで検索語に入れると0件になる
    $model = mapModel(['tire_size_front' => '2.75-21 4PR']);

    $html = $this->get(mapUrl($model))->assertOk()->getContent();

    expect($html)->toContain(mapHref(MallSearchLink::amazon('2.75-21 タイヤ')))
        ->and($html)->not->toContain('4PR');
});

it('サイズを読み取れない表記のときは検索語に使わない', function () {
    $model = mapModel(['tire_size_front' => '−']);

    $html = $this->get(mapUrl($model))->assertOk()->getContent();

    // 車種名での検索に落ちる（でたらめな語で検索しない）
    expect($html)->toContain(mapHref(MallSearchLink::amazon('ヤマハ SR400 フロントタイヤ')));
});

it('タイヤに確認済みの適合があれば、スペック表記より優先して「適合」で出す', function () {
    $model = mapModel(['tire_size_front' => '90/100-18M/C 54S']);
    mapFitment($model, 'tire_front', 'TT100GP 90/100-18');

    $res = $this->get(mapUrl($model))->assertOk();

    $res->assertSee('TT100GP 90/100-18')
        ->assertSee('適合');
});

it('body_type が null なら generic の絵を使う', function () {
    $model = mapModel(['body_type' => null]);

    $this->get(mapUrl($model))->assertOk()->assertSee('data-body-type="generic"', false);
});

it('body_type に絵があればそのタイプを使い、絵が無いタイプは generic にする', function () {
    $classic = mapModel(['body_type' => 'classic']);
    $this->get(mapUrl($classic))->assertOk()->assertSee('data-body-type="classic"', false);

    $sport = mapModel(['name' => 'yzf-r25', 'display_name' => 'YZF-R25', 'slug' => 'yzf-r25', 'body_type' => 'sport']);
    $this->get(mapUrl($sport))->assertOk()->assertSee('data-body-type="sport"', false);

    // config/bike_silhouettes.php の types に無い値（トライク等の未作成タイプ）は generic に落ちる
    $unknown = mapModel(['name' => 'trike-x', 'display_name' => 'TRIKE X', 'slug' => 'trike-x', 'body_type' => 'trike']);
    $this->get(mapUrl($unknown))->assertOk()->assertSee('data-body-type="generic"', false);
});

it('外部リンクには rel="noopener sponsored" と target="_blank" が付く', function () {
    $model = mapModel();

    $res = $this->get(mapUrl($model))->assertOk();

    $res->assertSee('rel="noopener sponsored"', false)
        ->assertSee('target="_blank"', false);
    // MotoHub内の価格比較は内部リンクなので target は付けない
    $res->assertSee(e(route('parts.compare', ['keyword' => 'ヤマハ SR400 プラグ', 'ref' => 'parts-map'])), false);
});

it('適合が1件も無い車種は noindex（薄いページを量産しない）', function () {
    $model = mapModel();

    $this->get(mapUrl($model))->assertOk()->assertSee('name="robots" content="noindex', false);
});

it('適合が1件でもあれば index する', function () {
    $model = mapModel();
    mapFitment($model, 'battery', 'YTX4L-BS');

    $this->get(mapUrl($model))->assertOk()->assertDontSee('name="robots" content="noindex', false);
});

it('確認済みパーツ（model_parts）が0件でもページは200で出る', function () {
    $model = mapModel();

    $this->get(mapUrl($model))
        ->assertOk()
        ->assertSee('部位から探す', false)   // sr-only の見出し
        ->assertSee('エンジン');
});

it('全部位がJSなしで読めるよう、アコーディオンが開いた状態で出る', function () {
    $model = mapModel();

    $html = $this->get(mapUrl($model))->assertOk()->getContent();

    foreach (array_keys(config('part_zones')) as $zoneKey) {
        expect($html)->toContain('id="zone-'.$zoneKey.'"');
    }

    // details は「部位」＋「部品」の2段。部位は open、部品は閉じた状態で出す
    // （部品を開いたときにだけ商品リストを取りにいくため）。
    $zoneCount = count(config('part_zones'));
    $itemCount = collect(config('part_zones'))->sum(fn (array $z) => count($z['items']));

    expect(substr_count($html, '<details'))->toBe($zoneCount + $itemCount)
        ->and(substr_count($html, 'open>'))->toBeGreaterThanOrEqual($zoneCount);
});

it('メーカーの車種ピッカーから車種のパーツマップへ行ける', function () {
    $model = mapModel();

    $this->get(route('parts.bikes', 'yamaha'))
        ->assertOk()
        ->assertSee('SR400')
        ->assertSee(mapUrl($model), false)
        ->assertSee('name="robots" content="noindex', false); // 内部ナビの受け皿
});

it('車種ピッカーの一覧は、モバイルで横にはみ出さない作りにする（回帰）', function () {
    // ★ 2026-12-07 の不具合：grid に1列目の指定が無く、暗黙の列が grid-auto-columns: auto
    //   （＝中身の幅）になっていた。中の truncate（white-space: nowrap）のせいで
    //   いちばん長い車種名が列幅を決め、375px の画面で 442px になってページが横にずれた。
    //   grid-cols-1（repeat(1, minmax(0, 1fr))）が消えると再発する。
    mapModel();

    $html = $this->get(route('parts.bikes', 'yamaha'))->assertOk()->getContent();

    expect($html)->toContain('grid grid-cols-1 gap-2 sm:grid-cols-2')
        // モバイルは2行（車種名／排気量・掲載台数）、sm以上は1行
        ->toContain('flex-col justify-center gap-0.5')
        ->toContain('sm:flex-row sm:items-center sm:justify-between')
        // 右側（排気量・掲載台数）は sm 以上でだけ右寄せ・縮めない
        ->toContain('sm:shrink-0 sm:text-right');
});

it('/parts からメーカーのピッカーへ行ける', function () {
    mapModel();

    $this->get(route('parts.index'))
        ->assertOk()
        ->assertSee('車種から探す')
        ->assertSee(route('parts.bikes', 'yamaha'), false);
});
