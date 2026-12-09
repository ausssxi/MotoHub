<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * 車種ページの買取CTA（2026-12-09 変更）。
 *
 * 【変更の理由】
 *   以前は車種ページから買取業者（パッション）へ直接飛ばしていたが、
 *   表示322回でクリック1回しか押されなかった。車種ページに来る人は「買いたい人」で、
 *   いきなり業者の申込みに飛ばしても押さない。
 *   → 文言を「このバイク、今売るといくら？」に変え、リンク先を買取比較ページ（/sell）にした。
 *
 * 【見張ること】
 *   1. 車種ページのCTAは /sell?from=車種ID へのサイト内リンク（業者への直リンクは無い）
 *   2. 広告の作法（PR表記・rel=sponsored・計測画像）は車種ページから消えている
 *      ＝広告リンクは /sell 側の枠に集約した
 *   3. /sell?from=車種ID で、その車種名が見出しに出る
 *   4. 壊れた from（存在しないID・数字以外）でも /sell は普通に開く
 *
 * ★ model_detail は SQLite では描画できないため、車種ページ側はブレードの静的ガードで見る
 *   （BuybackServicesTest と同じやり方）。/sell は実際にリクエストして確かめる。
 */

uses(RefreshDatabase::class);

function sellCtaBlade(): string
{
    return (string) file_get_contents(resource_path('views/bikes/model_detail.blade.php'));
}

/**
 * /sell の h1 のテキストだけを取り出す。
 * ★ 「あなたのバイク、今いくらで売れる？」は meta description / OGP にも入っているので、
 *   見出しが入れ替わったかは h1 の中身で判断する。
 */
function sellCtaHeading(string $html): string
{
    preg_match('#<h1[^>]*>(.*?)</h1>#s', $html, $m);

    return trim(preg_replace('/\s+/u', ' ', strip_tags($m[1] ?? '')) ?? '');
}

function sellCtaModel(array $overrides = []): BikeModel
{
    $mfr = Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);

    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => $mfr->id,
        'name' => 'CB400スーパーフォア',
        'display_name' => 'CB400SF',
        'slug' => 'cb400sf-'.bin2hex(random_bytes(3)),
        'displacement' => 399,
    ], $overrides));
}

// ─────────────────────────────── 車種ページ側

it('CTAの文言と説明が変わっている', function () {
    $blade = sellCtaBlade();

    expect($blade)->toContain('このバイク、今売るといくら？')
        ->toContain('大手買取')
        ->toContain('社をまとめて比較')
        // 以前の文言は残っていない
        ->not->toContain('個人情報なしで相場をチェック')
        ->not->toContain('個人情報不要・3クリックで愛車のお見積もり')
        ->not->toContain('ほかの買取サービスも比べる');
});

it('CTAは /sell へ車種IDを付けたサイト内リンク', function () {
    $blade = sellCtaBlade();

    expect($blade)->toContain("route('sell.index', ['from' => \$model->id])")
        // 外部リンクの作法（新しいタブ・sponsored）は要らない＝付けていない
        ->not->toContain('nofollow sponsored noopener');
});

it('社数は config の数を出す（実際より多く言わない）', function () {
    $blade = sellCtaBlade();

    // 「10社」などを直書きしない。URLが入っているサービスの数を数えて出す
    expect($blade)->toContain('BuybackServices::all()->count()')
        ->toContain('大手買取{{ $sellServiceCount }}社をまとめて比較')
        ->not->toContain('大手買取10社をまとめて比較');
});

// ─────────────────────────────── /sell 側

it('?from=車種ID で、その車種名を見出しに出す', function () {
    $model = sellCtaModel();

    $html = $this->get(route('sell.index', ['from' => $model->id]))->assertOk()->getContent();

    expect(sellCtaHeading($html))->toBe('ホンダ CB400SFの買取相場を比べる');
});

it('display_name が無ければ name を使う', function () {
    $model = sellCtaModel(['name' => 'ゼファー400', 'display_name' => null]);

    $html = $this->get(route('sell.index', ['from' => $model->id]))->assertOk()->getContent();

    expect(sellCtaHeading($html))->toContain('ゼファー400の');
});

it('from が無い・壊れていても /sell は普通に開く', function () {
    foreach ([null, '', 'abc', '0', '999999999', '1;DROP TABLE'] as $from) {
        $url = $from === null ? route('sell.index') : route('sell.index', ['from' => $from]);

        $heading = sellCtaHeading($this->get($url)->assertOk()->getContent());

        // 見出しは汎用文に戻る（toContain は複数渡すと「全部含むこと」になるので1つずつ見る）
        expect($heading)->toContain('あなたのバイク、')
            ->not->toContain('買取相場を比べる');
    }
});

// ─────────────────────────────── /sell のフォーム自動入力（?from=車種ID）

it('?from=車種ID で、メーカーと車種の初期値をフォームに渡す', function () {
    $model = sellCtaModel();

    $html = $this->get(route('sell.index', ['from' => $model->id]))->assertOk()->getContent();

    expect($html)->toContain('window.__sellPrefill')
        ->toContain('"makerId":'.$model->manufacturer_id)
        ->toContain('"modelId":'.$model->id)
        ->toContain('"modelName":"CB400SF"');
});

it('from が無い・壊れているときは初期値を渡さない（空のフォームのまま）', function () {
    foreach ([null, '', 'abc', '0', '999999999'] as $from) {
        $url = $from === null ? route('sell.index') : route('sell.index', ['from' => $from]);

        expect($this->get($url)->assertOk()->getContent())
            ->not->toContain('window.__sellPrefill');
    }
});

it('フォーム側は初期値を受け取って選択状態にする（JSの静的ガード）', function () {
    // ★ JSのテスト基盤が無いので、繋ぎ込みがあることだけ固定する。
    $js = (string) file_get_contents(public_path('js/pages/sell.js'));

    expect($js)->toContain('window.__sellPrefill')
        // Alpine の init で、メーカー → 車種一覧の取得 → 車種選択の順に入れる
        ->toContain('async init()')
        ->toContain('await this.fetchModels(prefill.makerId)')
        ->toContain('this.selectedModelId = prefill.modelId')
        // 初期値が無ければ何もしない（今までどおり空のフォーム）
        ->toContain('if (!prefill || !prefill.makerId || !prefill.modelId) return;');
});

it('/sell の買取枠（広告）はそのまま出る', function () {
    config(['buyback.services' => [
        ['key' => 'bikeou', 'name' => 'バイク王', 'tier' => 'primary', 'url' => 'https://example.com/bikeou', 'note' => ''],
    ]]);

    $model = sellCtaModel();
    $html = $this->get(route('sell.index', ['from' => $model->id]))->assertOk()->getContent();

    // 広告リンクとPR表記は /sell 側にある（車種ページから移した先）
    expect($html)->toContain('バイクの買取査定を申し込む')
        ->toContain('>PR<')
        ->toContain('rel="nofollow sponsored noopener"');
});
