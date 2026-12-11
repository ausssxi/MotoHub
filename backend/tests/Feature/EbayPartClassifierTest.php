<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Services\Parts\EbayPartClassifier;

// ------------------------------------------------------------------
// 「その車種のものか」で絞り込み、純正／社外／純正品番（ブランド不明）に分ける。
//
// ★ 方針は「少なくても正しいものだけを保存する」。迷ったら入れない。
// ------------------------------------------------------------------

function classifierModel(string $slug, string $makerSlug = 'honda'): BikeModel
{
    $mfr = Manufacturer::where('slug', $makerSlug)->first()
        ?? Manufacturer::forceCreate(['name' => ucfirst($makerSlug), 'slug' => $makerSlug]);

    return BikeModel::forceCreate([
        'manufacturer_id' => $mfr->id,
        'name' => strtoupper($slug),
        'display_name' => strtoupper($slug),
        'slug' => $slug,
        'displacement' => 110,
    ]);
}

it('タイトルに車種名が出てこない出品は取り込まない', function () {
    $classifier = app(EbayPartClassifier::class);
    $aliases = ['Super Cub 110', 'C110', 'JA44', 'JA59'];

    // 表記ゆれは吸収する
    expect($classifier->titleMentionsModel('Honda Super Cub 110 Front Brake Shoe', $aliases))->toBeTrue()
        ->and($classifier->titleMentionsModel('HONDA SUPERCUB110 JA44 genuine', $aliases))->toBeTrue()
        ->and($classifier->titleMentionsModel('honda super-cub-110 seat', $aliases))->toBeTrue()
        ->and($classifier->titleMentionsModel('Honda C110 chain cover', $aliases))->toBeTrue()
        // 車種名が無いものは取り込まない
        ->and($classifier->titleMentionsModel('Honda Motorcycle Brake Shoe Set', $aliases))->toBeFalse()
        ->and($classifier->titleMentionsModel('Yamaha JOG Front Fender', $aliases))->toBeFalse();

    // 語の切れ目を見るので、別の型式には当たらない
    expect($classifier->titleMentionsModel('Honda NC110 cover', ['C110']))->toBeFalse()
        ->and($classifier->titleMentionsModel('Honda JA449 part', ['JA44']))->toBeFalse()
        // 「PCX」は「PCX150」に当たらない（排気量が違う別の車種）
        ->and($classifier->titleMentionsModel('Battery for Honda PCX150', ['PCX']))->toBeFalse();

    // ★ 英字と数字の間が空いていても当たる（eBayのタイトルは表記がまちまち）
    expect($classifier->titleMentionsModel('2015-2017 Yamaha SR 400 Petcock Rebuild Kit', ['SR400']))->toBeTrue()
        ->and($classifier->titleMentionsModel('Yamaha SR-400 seat', ['SR400']))->toBeTrue()
        ->and($classifier->titleMentionsModel('Yamaha SR400 seat', ['SR400']))->toBeTrue();
});

it('車種名の後ろの排気量が違う出品は取り込まない（別の車種）', function () {
    $classifier = app(EbayPartClassifier::class);

    // ビーノ（49cc）。「Vino 125」は2004-2009の別モデル（実データで確認）
    expect($classifier->titleHasConflictingDisplacement('Yamaha Vino 125 YJ125 scooter part', ['Vino'], 49))->toBeTrue()
        ->and($classifier->titleHasConflictingDisplacement('Yamaha Vino 50 seat', ['Vino'], 49))->toBeFalse()
        ->and($classifier->titleHasConflictingDisplacement('Yamaha Vino muffler', ['Vino'], 49))->toBeFalse();

    // PCX（124cc）。「PCX150」は別の車種
    expect($classifier->titleHasConflictingDisplacement('Battery for Honda PCX150', ['PCX'], 124))->toBeTrue()
        ->and($classifier->titleHasConflictingDisplacement('Honda PCX 125 cover', ['PCX'], 124))->toBeFalse();

    // 別名に数字が入っている車種（Super Cub 110）は、別名そのもので絞れているので見ない
    expect($classifier->titleHasConflictingDisplacement('Honda Super Cub 110 JA59 seat', ['Super Cub 110'], 109))->toBeFalse();

    // 排気量が分からない車種では判断しない
    expect($classifier->titleHasConflictingDisplacement('Yamaha Vino 125 part', ['Vino'], null))->toBeFalse();

    // ★ 車種名の後ろの数字が年式のときは、排気量とみなさない
    expect($classifier->titleHasConflictingDisplacement('GENUINE YAMAHA JOG 1985-1987 stator', ['JOG'], 49))->toBeFalse()
        ->and($classifier->titleHasConflictingDisplacement('Yamaha JOG 2020 seat cover', ['JOG'], 49))->toBeFalse();
});

it('車種名の前の排気量が違う出品も取り込まない（CB1000 Hornet など）', function () {
    $classifier = app(EbayPartClassifier::class);

    $hornet = ['HORNET', 'MC31'];   // ホーネット250（249cc）

    // ★ 現役の兄弟車。数字が車名の前に来るので、後ろだけを見ていたときは取り込んでいた（2026-12-10 実測）
    expect($classifier->titleHasConflictingDisplacement('Honda CB1000 Hornet 2025 brake pad', $hornet, 249))->toBeTrue()
        ->and($classifier->titleHasConflictingDisplacement('Honda CB750 Hornet seat cover', $hornet, 249))->toBeTrue()
        ->and($classifier->titleHasConflictingDisplacement('Honda CB900 Hornet radiator', $hornet, 249))->toBeTrue()
        // 後ろに付く書き方はこれまでどおり
        ->and($classifier->titleHasConflictingDisplacement('Honda Hornet 600 PC34 radiator', $hornet, 249))->toBeTrue();

    // その車種のものは落とさない
    expect($classifier->titleHasConflictingDisplacement('Honda Hornet 250 MC31 carburetor', $hornet, 249))->toBeFalse()
        ->and($classifier->titleHasConflictingDisplacement('Honda Hornet MC31 chain guard', $hornet, 249))->toBeFalse()
        ->and($classifier->titleHasConflictingDisplacement('Honda Hornet front fender genuine', $hornet, 249))->toBeFalse()
        // ★ 型式が車名の前に来ても、型式の数字を排気量と読まない（MC31 の 31）
        ->and($classifier->titleHasConflictingDisplacement('Honda MC31 Hornet fender', $hornet, 249))->toBeFalse()
        // ★ 年式が車名の前に来ても排気量と読まない
        ->and($classifier->titleHasConflictingDisplacement('1999 Honda Hornet tail light', $hornet, 249))->toBeFalse()
        // ★ 数量（2x / 10pcs）も排気量と読まない
        ->and($classifier->titleHasConflictingDisplacement('2x Hornet turn signal bulb', $hornet, 249))->toBeFalse();

    // 現役車でも誤って落とさないこと（型式が車名の前に来る実例）
    expect($classifier->titleHasConflictingDisplacement('Honda AF58 Zoomer seat', ['Zoomer'], 49))->toBeFalse()
        ->and($classifier->titleHasConflictingDisplacement('Honda AF68 Dio front brake shoe', ['DIO'], 49))->toBeFalse()
        ->and($classifier->titleHasConflictingDisplacement('Yamaha SA37J Vino muffler', ['Vino'], 49))->toBeFalse()
        ->and($classifier->titleHasConflictingDisplacement('Yamaha 3KJ JOG cylinder', ['JOG'], 49))->toBeFalse()
        // 排気量が合っている書き方は通す（Z50 Monkey=49cc / MSX125 Grom=124cc）
        ->and($classifier->titleHasConflictingDisplacement('Honda Z50 Monkey seat', ['Monkey'], 49))->toBeFalse()
        ->and($classifier->titleHasConflictingDisplacement('Honda MSX125 Grom radiator', ['Grom'], 124))->toBeFalse()
        // 排気量が違う兄弟車は落とす（Z125 はモンキー125）
        ->and($classifier->titleHasConflictingDisplacement('Honda Z125 Monkey fender', ['Monkey'], 49))->toBeTrue();
});

it('frame_years に登録された世代は、形が違っても型式として扱う（シグナスX）', function () {
    $classifier = app(EbayPartClassifier::class);

    $aliases = ['Cygnus X', 'SED8J'];
    // ★ ModelFrameYears::generationCodes が渡してくるもの（config の frame_years から）
    $generations = ['SED8J', 'SEA5J', 'SE44J', 'SE12J'];

    $old = 'Yamaha Cygnus X SE44J drive belt genuine';

    // ★ SE44J・SE12J は「英字2＋数字2＋英字1」、いまの SED8J は「英字3＋数字1＋英字1」。
    //   形が違うため、登録するまでは型式として拾えず、品番の世代が分からなかった（6品番・2026-12-10 実測）
    expect($classifier->frameCodesInTitle($old, $aliases, 'SED8J', $generations))->toBe(['SE44J'])
        ->and($classifier->frameCodesInTitle('Yamaha Cygnus X SE12J brake pad', $aliases, 'SED8J', $generations))->toBe(['SE12J'])
        // 登録された世代なので「別の型式」では落とさない
        ->and($classifier->titleIsForOtherGeneration($old, 'SED8J', $aliases, $generations))->toBeFalse()
        // いまの世代はこれまでどおり
        ->and($classifier->frameCodesInTitle('YAMAHA CYGNUS-X SED8J air filter', $aliases, 'SED8J', $generations))->toBe(['SED8J']);

    // ★ 登録していない型式は、これまでどおり別の世代として捨てる
    //   （SEJ4J はシグナスグリファス＝別の車種ページ）
    expect($classifier->titleIsForOtherGeneration('Yamaha Cygnus X SEJ4J cover', 'SED8J', $aliases, $generations))->toBeTrue()
        // NSR250R の MC21 はページの販売年と重ならないので generationCodes に入らない＝捨てたまま
        ->and($classifier->titleIsForOtherGeneration('Honda NSR250R MC21 cylinder', 'MC28', ['NSR250R', 'MC28'], ['MC28']))->toBeTrue();

    // 世代を渡さなければ、これまでの動き（形が違う型式は拾わない）
    expect($classifier->frameCodesInTitle($old, $aliases, 'SED8J'))->toBe([]);

    // 絞り込み前の候補は、形にかかわらず拾えている（捨てているのは絞り込みの側）
    expect($classifier->frameCodeCandidatesInTitle($old))->toContain('SE44J')
        ->and($classifier->codeShape('SE44J'))->toBe('2-2-1')
        ->and($classifier->codeShape('SED8J'))->toBe('3-1-1');
});

it('K26 の品番はモンキー（49cc）には付かず、125ccの3車種には付く', function () {
    $classifier = app(EbayPartClassifier::class);

    // ★ 表の型式は「車種ページが持っている型式」を全部入れる。1つでも漏れると、
    //   その車種の正しい品番が「別世代」として消える
    expect(config('honda_parts_codes.K26'))
        ->toContain('JC61', 'JC75', 'JC92')   // グロム
        ->toContain('JB02', 'JB03', 'JB05')   // モンキー125
        ->toContain('JB04', 'JB06');          // ダックス125（世代が2つある）

    // モンキー（49cc・AB27）には付かない＝取り込まない
    expect($classifier->partCodeIsForOtherGeneration('43251-K26-900', ['AB27']))->toBeTrue()
        ->and($classifier->partCodeIsForOtherGeneration('45251-K26-C12', ['AB27']))->toBeTrue()
        ->and($classifier->partCodeIsForOtherGeneration('17110-K26-910', ['AB27']))->toBeTrue()
        ->and($classifier->partCodeIsForOtherGeneration('13000-K26-B00', ['AB27']))->toBeTrue();

    // 125ccの3車種には付く＝取り込む（各ページの model_code で確認）
    expect($classifier->partCodeIsForOtherGeneration('43251-K26-900', ['JC92']))->toBeFalse()          // グロム
        ->and($classifier->partCodeIsForOtherGeneration('43251-K26-900', ['JB05', 'JB03', 'JB02']))->toBeFalse()   // モンキー125
        ->and($classifier->partCodeIsForOtherGeneration('43251-K26-900', ['JB06']))->toBeFalse()       // ダックス125（2025-）
        ->and($classifier->partCodeIsForOtherGeneration('43251-K26-900', ['JB04']))->toBeFalse();      // ダックス125（-2024）

    // 表に無いパーツコードは捨てない（分からないものは「要確認」で出す）
    expect($classifier->partCodeIsForOtherGeneration('43251-ZZZ-900', ['AB27']))->toBeFalse()
        // ホンダの形でない品番も見ない
        ->and($classifier->partCodeIsForOtherGeneration('2RD-83540-20-00', ['RH16J']))->toBeFalse()
        // 車種の型式が分からないときは「違う」と言わない
        ->and($classifier->partCodeIsForOtherGeneration('43251-K26-900', []))->toBeFalse();
});

it('モンキー（49cc）に販売開始年を入れて、年式の規則を効かせる', function () {
    $classifier = app(EbayPartClassifier::class);
    $config = config('ebay_model_aliases.monkey');

    // ★ bike_models.release_year が null で年式の規則が丸ごと効いていなかった
    expect($config['start_year'] ?? null)->toBe(1967)
        ->and($config['aliases'] ?? null)->toBe(['Monkey', 'AB27']);

    // 終わりは bike_models.production_end_year（2019）を使う
    $monkey = classifierModel('monkey-year-test');
    $monkey->forceFill(['displacement' => 49, 'production_end_year' => 2019])->save();
    config(['ebay_model_aliases.monkey-year-test' => ['aliases' => ['Monkey'], 'start_year' => 1967]]);

    $years = $classifier->modelYears($monkey);

    expect($years)->toBe(['start' => 1967, 'end' => 2019]);

    // 2020年以降だけの出品は、モンキー125のものなので落ちる
    expect($classifier->titleIsForOtherYears('Honda Monkey 2022-2023 rear fender', $years['start'], $years['end'], ['Monkey']))->toBeTrue()
        // 1967-2017 の範囲に重なる出品はこれまでどおり残す
        ->and($classifier->titleIsForOtherYears('Honda Monkey 1978 tail light', $years['start'], $years['end'], ['Monkey']))->toBeFalse()
        ->and($classifier->titleIsForOtherYears('Honda Monkey 2016 seat', $years['start'], $years['end'], ['Monkey']))->toBeFalse();
});

it('別の車種名・型式が4つ以上並ぶ出品は取り込まない', function () {
    $classifier = app(EbayPartClassifier::class);
    $aliases = ['CB400', 'NC42'];

    $many = 'Brake Lever for CB400 CB750 CBR600 VFR750 XJR1300 universal';
    expect($classifier->otherModelTokens($many, $aliases))->toContain('CB750', 'CBR600', 'VFR750', 'XJR1300')
        ->and($classifier->otherModelTokens($many, $aliases))->not->toContain('CB400')
        ->and($classifier->mentionsTooManyModels($many, $aliases))->toBeTrue();

    // 1〜2車種なら取り込む（年式は車種名として数えない）
    $few = 'Honda CB400 Super Four 2015-2020 clutch cable NC42';
    expect($classifier->mentionsTooManyModels($few, $aliases))->toBeFalse();
});

it('品番の断片を車種名として数えない', function () {
    $classifier = app(EbayPartClassifier::class);
    $aliases = ['CBR250RR', 'MC51'];

    // ★ 「16211-KAZ-000」の「KAZ-000」が「KAZ000」という車種名に見えていた（2026-12-10 修正）。
    //   そのぶん「車種名が多すぎ」が押し上がり、1車種しか書いていない出品まで捨てていた。
    $title = 'Genuine Honda CBR250RR Carburetor Insulator 16211-KAZ-000 New';
    expect($classifier->otherModelTokens($title, $aliases))->not->toContain('KAZ000')
        ->and($classifier->mentionsTooManyModels($title, $aliases))->toBeFalse();

    // メーカー別の品番の形はどれも伏せる（ホンダ/ヤマハ/スズキ・カワサキ）
    expect($classifier->otherModelTokens('Yamaha Tail Lamp 2RD-83540-20-00 for SR400', ['SR400']))->toBe([])
        ->and($classifier->otherModelTokens('Suzuki Gasket 13370-31010 GT750', ['GT750']))->toBe([])
        ->and($classifier->otherModelTokens('Kawasaki Gasket 11060-1234 Z900RS', ['Z900RS']))->toBe([]);

    // ★ 車種名はどの品番の形にも当たらないので、これまでどおり数える
    expect($classifier->otherModelTokens('Brake pad for ZX-10R and CBR600', ['CB400']))
        ->toContain('ZX10R', 'CBR600');

    // ★ 末尾が2文字の車種名（CBR250RR / Z900RS）は、その車種自身なら数えない
    expect($classifier->otherModelTokens('Genuine Honda CBR250RR clutch lever', ['CBR250RR']))->toBe([])
        ->and($classifier->otherModelTokens('Kawasaki Gasket 11060-1234 Z900RS', ['Z900RS']))->toBe([]);
});

it('タイトルから型式を拾う（品番の頭は型式として拾わない）', function () {
    $classifier = app(EbayPartClassifier::class);

    $sr400 = ['SR400', 'RH16J'];

    expect($classifier->frameCodesInTitle('Honda Super Cub 110 JA59 genuine seat', ['Super Cub 110'], 'JA59'))->toBe(['JA59'])
        ->and($classifier->frameCodesInTitle('Yamaha SR400 RH16J cylinder', $sr400, 'RH16J'))->toBe(['RH16J'])
        ->and($classifier->frameCodesInTitle('Kawasaki Z900RS ZR902A tank', ['Z900RS'], 'ZR902A'))->toBe(['ZR902A'])
        // ヤマハの型式（数字始まり）も拾う
        ->and($classifier->frameCodesInTitle('Yamaha SR400 1JR model carburetor', $sr400, 'RH16J'))->toBe(['1JR'])
        // ★ 品番の頭（1JR-11631-00）は品番であって型式ではない
        ->and($classifier->frameCodesInTitle('Yamaha piston 1JR-11631-00', $sr400, 'RH16J'))->toBe([])
        // ★ 車名（SR400）は型式ではないので拾わない
        ->and($classifier->frameCodesInTitle('Yamaha SR400 seat cover', $sr400, 'RH16J'))->toBe([])
        // 別の世代の型式はそのまま拾う（捨てる判断に使う）
        ->and($classifier->frameCodesInTitle('Honda Super Cub 110 JA44 seat', ['Super Cub 110'], 'JA59'))->toBe(['JA44'])
        // ★ 車名の変種（SR400C / CMX250C）は型式と形が違うので、型式として扱わない
        ->and($classifier->frameCodesInTitle('2015 Yamaha SR400C SR400 meter', $sr400, 'RH16J'))->toBe([])
        ->and($classifier->frameCodesInTitle('Honda Rebel 250 CMX250C carb', ['Rebel 250'], 'MC49'))->toBe([]);
});

it('その車種ページの型式と違う型式だけが書かれた出品は取り込まない', function () {
    $classifier = app(EbayPartClassifier::class);

    // スーパーカブ110（JA59）のページに、JA44 だけが書かれた出品
    expect($classifier->titleIsForOtherGeneration('Honda Super Cub 110 JA44 seat', 'JA59'))->toBeTrue()
        // 自分の型式が書かれていれば取り込む（他の型式も併記されていてよい）
        ->and($classifier->titleIsForOtherGeneration('Honda Super Cub 110 JA44 JA59 seat', 'JA59'))->toBeFalse()
        ->and($classifier->titleIsForOtherGeneration('Honda Super Cub 110 JA59 seat', 'JA59'))->toBeFalse()
        // 型式が書かれていない出品は捨てない（多くの出品は書いていない）
        ->and($classifier->titleIsForOtherGeneration('Honda Super Cub 110 seat', 'JA59'))->toBeFalse()
        // こちらの型式が分からなければ判断しない
        ->and($classifier->titleIsForOtherGeneration('Honda Super Cub 110 JA44 seat', null))->toBeFalse();

    // 型式は bike_models.model_code から取り出す
    expect($classifier->frameCodeOf('ホンダ・8BJ-JA59'))->toBe('JA59')
        ->and($classifier->frameCodeOf('2BL-RH16J'))->toBe('RH16J')
        ->and($classifier->frameCodeOf('-'))->toBeNull()
        ->and($classifier->frameCodeOf(null))->toBeNull();
});

it('ヤマハの新しい型式（SEL1J など）も型式として扱う', function () {
    $classifier = app(EbayPartClassifier::class);

    // ★ 「英字＋数字2〜3」の形しか見ていなかったため、NMAX（8BJ-SEL1J）・ファツィオ（SEL6J）・
    //   AXIS Z（SEJ6J）など41車種が「型式が分からない」扱いだった（2026-12-10 実測）。
    expect($classifier->frameCodeOf('8BJ-SEL1J'))->toBe('SEL1J')
        ->and($classifier->frameCodeOf('8BJ-SEL6J'))->toBe('SEL6J')
        ->and($classifier->frameCodeOf('8BJ-SEJ6J'))->toBe('SEJ6J')
        // これまでの形も変わらず取り出せる
        ->and($classifier->frameCodeOf('8BK-RG95J'))->toBe('RG95J')
        ->and($classifier->frameCodeOf('8BL-ZR902A'))->toBe('ZR902A');

    $nmax = ['NMAX', 'NMAX125', 'N-MAX'];

    // タイトルからも拾う
    expect($classifier->frameCodesInTitle('Yamaha NMAX SEL1J drive belt genuine', $nmax, 'SEL1J'))->toBe(['SEL1J'])
        // ★ 「SET3」「QTY2」のようなただの語は型式として拾わない（末尾の英字を必須にしている）
        ->and($classifier->frameCodesInTitle('Yamaha NMAX SET3 QTY2 bolts', $nmax, 'SEL1J'))->toBe([]);

    // 別の型式だけが書かれた出品は捨てる（NMAXのページに AXIS Z の SEJ6J だけ）
    expect($classifier->titleIsForOtherGeneration('Yamaha NMAX SEJ6J cover', 'SEL1J', $nmax))->toBeTrue()
        ->and($classifier->titleIsForOtherGeneration('Yamaha NMAX SEL1J SEJ6J cover', 'SEL1J', $nmax))->toBeFalse()
        // 型式が書かれていない出品は捨てない
        ->and($classifier->titleIsForOtherGeneration('Yamaha NMAX 125 air filter', 'SEL1J', $nmax))->toBeFalse()
        // ★ 形が違う型式（RG95J は 2-2-1、SEL1J は 3-1-1）は比べない＝これで捨てない
        ->and($classifier->titleIsForOtherGeneration('Yamaha NMAX RG95J part', 'SEL1J', $nmax))->toBeFalse();
});

it('ハンターカブとNMAXの表記ゆれを別名で拾う', function () {
    $classifier = app(EbayPartClassifier::class);

    $ct125 = config('ebay_model_aliases.ct125.aliases', []);
    $nmax = config('ebay_model_aliases.nmax', []);

    // ★ 「Trail 125」は北米での車名（JA65 と同じ車体）
    expect($ct125)->toContain('Trail 125')
        ->and($classifier->titleMentionsModel('Honda Trail 125 Rear Rack Genuine', $ct125))->toBeTrue()
        ->and($classifier->titleMentionsModel('Honda TRAIL125 2023 side cover', $ct125))->toBeTrue()
        // 別のバイク（Trail 90 / CT90）には当たらない
        ->and($classifier->titleMentionsModel('Honda Trail 90 CT90 rear rack', $ct125))->toBeFalse();

    // ★ ハイフン入りの「N-MAX」。'NMAX' だけでは語の切れ目で当たらない
    expect($nmax)->toContain('N-MAX')
        ->and($classifier->titleMentionsModel('Yamaha N-MAX 125 Air Filter Genuine', $nmax))->toBeTrue()
        ->and($classifier->titleMentionsModel('Yamaha NMAX air filter', $nmax))->toBeTrue()
        // NMAX155 は別の排気量なので当たらない
        ->and($classifier->titleMentionsModel('Yamaha NMAX155 seat cover', $nmax))->toBeFalse();
});

it('年式がその車種の販売年と重ならない出品は取り込まない', function () {
    $classifier = app(EbayPartClassifier::class);

    // レブル250（MC49）は2017年〜。旧CMX250（1985-2016）の出品は捨てる
    expect($classifier->titleIsForOtherYears('Carburetor For Honda Rebel CMX 250 1985-2016', 2017, null))->toBeTrue()
        ->and($classifier->titleIsForOtherYears('Honda Rebel 250 1985~2014 carb', 2017, null))->toBeTrue()
        ->and($classifier->titleIsForOtherYears('Honda Rebel 250 2004 seat', 2017, null))->toBeTrue()
        // 重なっていれば残す
        ->and($classifier->titleIsForOtherYears('Honda Rebel 250 2017-2024 seat', 2017, null))->toBeFalse()
        ->and($classifier->titleIsForOtherYears('Honda Rebel 250 2020 seat', 2017, null))->toBeFalse()
        ->and($classifier->titleIsForOtherYears('Yamaha SR400 15-17 petcock', 2015, null))->toBeFalse()
        // 年式が書かれていない出品は捨てない
        ->and($classifier->titleIsForOtherYears('Honda Rebel 250 seat', 2017, null))->toBeFalse()
        // 販売年が分からない車種では判断しない
        ->and($classifier->titleIsForOtherYears('Honda Rebel 250 1985-2016 carb', null, null))->toBeFalse()
        // ★ 単位が続く数字は年式ではない（実データ：JOGの「*2000 RPM*」）
        ->and($classifier->titleIsForOtherYears('YAMAHA JOG 50 CLUTCH SPRING SET *2000 RPM*', 2018, null))->toBeFalse();

    // 2桁の年式範囲も読む（条件を全部満たすときだけ）
    $sr400 = ['SR400', 'RH16J'];
    expect($classifier->yearRangesInTitle('Parts Unlimited Petcock Kit Yamaha SR400 15-17 TDM850 92-93', $sr400))
        ->toContain([2015, 2017], [1992, 1993])
        // RH16J は2018年〜なので、15-17 の出品は捨てる
        ->and($classifier->titleIsForOtherYears('Petcock Kit Yamaha SR400 15-17', 2018, null, $sr400))->toBeTrue()
        ->and($classifier->titleIsForOtherYears('Seat for Yamaha SR400 18-21', 2018, null, $sr400))->toBeFalse();

    // ★ 品番の一部は年式として読まない
    expect($classifier->yearRangesInTitle('Parts Unlimited 0705-0406 Petcock Kit Yamaha SR400', $sr400))->toBe([])
        ->and($classifier->yearRangesInTitle('Yamaha SR400 Petcock Kit 60-1000', $sr400))->toBe([])
        ->and($classifier->yearRangesInTitle('Yamaha SR400 sprocket 16-17T', $sr400))->toBe([])
        ->and($classifier->yearRangesInTitle('Yamaha SR400 bolt 15-17mm', $sr400))->toBe([])
        // 後ろが前より小さい並びは年式ではない
        ->and($classifier->yearRangesInTitle('Yamaha SR400 kit 30-20', $sr400))->toBe([])
        // 車種名が書かれていないタイトルでは2桁範囲を読まない
        ->and($classifier->yearRangesInTitle('Petcock Repair Kit 15-17', $sr400))->toBe([]);

    // 9x-0x の世紀またぎは読む
    expect($classifier->yearRangesInTitle('Yamaha SR400 99-03 parts', $sr400))->toContain([1999, 2003]);

    // 範囲つきの書き方も読む
    expect($classifier->yearRangesInTitle('Honda Rebel 250 2017-2024 seat'))->toContain([2017, 2024])
        ->and($classifier->yearRangesInTitle('Yamaha SR400 2015-17 petcock'))->toContain([2015, 2017])
        ->and($classifier->yearRangesInTitle('2015 15-17 Yamaha SR400C meter'))->toContain([2015, 2015]);
});

it('ヤマハ純正の形（BS8-／93399-999Y3）も純正として扱う', function () {
    $classifier = app(EbayPartClassifier::class);

    foreach (['BS8-E1603-00', 'B7B-E5311-00', '1WD-WF01A-00', '93399-999Y3', '93399-99932'] as $number) {
        expect($classifier->matchesMakerFormat($number, 'yamaha'))
            ->toBeTrue('「'.$number.'」はヤマハ純正の形');
    }

    // Brand が Yamaha なら genuine
    expect($classifier->category('BS8-E1603-00', 'Yamaha', 'Yamaha YZF-R25 genuine cover', 'yamaha'))
        ->toBe(EbayPartClassifier::GENUINE)
        ->and($classifier->category('93399-999Y3', 'Yamaha', 'Yamaha SR400 bearing', 'yamaha'))
        ->toBe(EbayPartClassifier::GENUINE);
});

it('バイク以外のカテゴリの出品は根拠にしない', function () {
    $classifier = app(EbayPartClassifier::class);

    // 10063（Motorcycle & Scooter Parts & Accessories）が親にいればバイクの部品
    expect($classifier->isOtherCategoryListing('6000|6028|10063|177925'))->toBeFalse()
        // 末端が 10063 そのものでもよい
        ->and($classifier->isOtherCategoryListing('6000|6028|10063'))->toBeFalse()
        // 車の部品（33559 = 車のブレーキ）は 10063 の下に無い
        ->and($classifier->isOtherCategoryListing('6000|6028|33559'))->toBeTrue();

    // ★ カテゴリが分からない行は落とさない（「判断できない」と「バイク以外」は別物）。
    //   カテゴリを保存する前に集めた品番が、一度に消えてしまわないように
    expect($classifier->isOtherCategoryListing(null))->toBeFalse()
        ->and($classifier->isOtherCategoryListing(''))->toBeFalse()
        // 末端のIDだけで親が分からないときも落とさない
        ->and($classifier->isOtherCategoryListing('177925'))->toBeFalse();

    // 「10063」が別のIDの一部に当たることはない（100630 を含んでいても別物）
    expect($classifier->isOtherCategoryListing('6000|100630'))->toBeTrue();
});

it('まとめ売りは根拠にしない', function () {
    $classifier = app(EbayPartClassifier::class);

    // タイトルに LOT / BUNDLE / SET OF PARTS
    foreach ([
        'LOT OF 5 Yamaha SR400 engine parts',
        'Yamaha SR400 parts lots',
        'Honda Monkey 125 bundle of spares',
        'Yamaha SR400 set of parts',
        'Job lot Honda CT125 spares',
    ] as $title) {
        expect($classifier->isBundleListing($title))->toBeTrue('「'.$title.'」はまとめ売り');
    }

    // ★ 語の切れ目を見るので、pilot / slotted には当たらない
    foreach ([
        'Yamaha SR400 pilot jet',
        'Honda CT125 slotted brake disc',
        'Yamaha SR400 carburetor float valve',
    ] as $title) {
        expect($classifier->isBundleListing($title))->toBeFalse('「'.$title.'」はまとめ売りではない');
    }

    // 1つの出品から品番が3つ以上取れたら、まとめ売り
    expect($classifier->isBundleListing('Yamaha SR400 parts', 3))->toBeTrue()
        ->and($classifier->isBundleListing('Yamaha SR400 parts', 2))->toBeFalse();
});

it('別メーカーだけが使う形の品番は取り込まない', function () {
    $classifier = app(EbayPartClassifier::class);

    // ホンダ車に、ヤマハだけが使う形（3-5-2）の品番
    expect($classifier->isForeignMakerNumber('1WD-WF01A-00', 'honda'))->toBeTrue()
        // ヤマハ車なら当然そのまま
        ->and($classifier->isForeignMakerNumber('1WD-WF01A-00', 'yamaha'))->toBeFalse()
        // ヤマハ車に、ホンダだけが使う形（5-3-3）
        ->and($classifier->isForeignMakerNumber('45107-MA3-006', 'yamaha'))->toBeTrue()
        ->and($classifier->isForeignMakerNumber('45107-MA3-006', 'honda'))->toBeFalse();

    // 5桁-5桁は複数メーカーが使うので、取り違いとは言えない（捨てない）
    expect($classifier->isForeignMakerNumber('13370-31010', 'honda'))->toBeFalse()
        ->and($classifier->isForeignMakerNumber('93399-99932', 'suzuki'))->toBeFalse();
});

it('純正・社外・純正品番（ブランド不明）に分ける', function () {
    $classifier = app(EbayPartClassifier::class);

    // 純正：Brandがメーカー＋そのメーカーの純正品番の形＋社外名なし
    expect($classifier->category('77300-GT0-M00', 'Honda', 'Honda Super Cub 110 genuine cover', 'honda'))
        ->toBe(EbayPartClassifier::GENUINE)
        ->and($classifier->category('77300-GT0-M00', 'Genuine Honda Parts', 'Honda Super Cub 110 cover', 'honda'))
        ->toBe(EbayPartClassifier::GENUINE);

    // 社外：タイトルかBrandに社外メーカー名がある
    expect($classifier->category('09-05-0033', 'Takegawa', 'SP Takegawa Super Cub 110 camshaft', 'honda'))
        ->toBe(EbayPartClassifier::AFTERMARKET)
        ->and($classifier->category('77300-GT0-M00', 'Honda', 'Kitaco Super Cub 110 cover (fits 77300-GT0-M00)', 'honda'))
        ->toBe(EbayPartClassifier::AFTERMARKET)
        // ブランドが分かっていて純正の形でもない
        ->and($classifier->category('MC6176518', 'GRANDE-PARTS', 'Super Cub 110 cover', 'honda'))
        ->toBe(EbayPartClassifier::AFTERMARKET);

    // 純正品番（ブランド不明）：Unbranded／空 で、品番が純正の形
    expect($classifier->category('5YR-H5540-00', 'Unbranded', 'Yamaha Vino headlight 5YR-H5540-00', 'yamaha'))
        ->toBe(EbayPartClassifier::GENUINE_FORMAT)
        ->and($classifier->category('77300-GT0-M00', null, 'Super Cub 110 cover', 'honda'))
        ->toBe(EbayPartClassifier::GENUINE_FORMAT)
        // ブランド不明で純正の形でもないものは社外（最後の受け皿）
        ->and($classifier->category('MC6176518', 'Unbranded', 'Super Cub 110 cover', 'honda'))
        ->toBe(EbayPartClassifier::AFTERMARKET);
});

it('別名表に無い車種は収集しない', function () {
    $classifier = app(EbayPartClassifier::class);

    config(['ebay_model_aliases' => ['super-cub-110' => ['Super Cub 110']]]);

    $known = classifierModel('super-cub-110');
    $unknown = classifierModel('unknown-model');

    expect($classifier->isCollectable($known))->toBeTrue()
        ->and($classifier->isCollectable($unknown))->toBeFalse()
        ->and($classifier->aliases($known))->toBe(['Super Cub 110']);
});

it('別名表は上位車種ぶんが入っている', function () {
    $config = config('ebay_model_aliases');
    // 別名だけの行と、start_year などを持つ行の両方がある
    $aliases = fn (string $slug) => $config[$slug]['aliases'] ?? $config[$slug] ?? [];

    expect($config)->toBeArray()
        ->and(count($config))->toBeGreaterThanOrEqual(150)
        // 車名・現行の型式は入っている
        ->and($aliases('ct125'))->toContain('CT125', 'JA65', 'Hunter Cub')
        ->and($aliases('super-cub-110'))->toContain('Super Cub 110', 'JA59')
        // ★ 別世代の型式は入れない（MotoHubの車種ページは model_code の世代を指している）
        ->and($aliases('super-cub-110'))->not->toContain('JA44', 'JA10', 'JA07')
        ->and($aliases('pcx'))->not->toContain('JF81', 'JF56', 'JF28')
        ->and($aliases('grom'))->not->toContain('JC75', 'JC61')
        ->and($aliases('yzf-r25'))->not->toContain('RG43J', 'RG10J')
        ->and($aliases('jog'))->not->toContain('SA36J', 'SA39J')
        ->and($aliases('ct125'))->not->toContain('JA55')
        // ★ 範囲が広すぎる略称も入れない（カブ系全体に当たってしまう）
        ->and($aliases('super-cub-110'))->not->toContain('C110')
        ->and($aliases('super-cub-50'))->not->toContain('C50')
        // ★ 旧世代を落とすための販売開始年（bike_models に年式が無い車種のぶん）
        ->and($config['rebel-250']['start_year'] ?? null)->toBe(2017)
        ->and($config['sr400']['start_year'] ?? null)->toBe(2018);
});

it('モンキー125は海外の型式も別名に持つ（カワサキZ125 PROには当たらない）', function () {
    $classifier = app(EbayPartClassifier::class);

    $aliases = config('ebay_model_aliases.monkey-125.aliases', []);

    // ★ Z125M / Z125MA は海外向けの型式（MA はABS仕様）。
    //   別名表に無いあいだは、自車の型式が「別の車種名」として数えられていた（2026-12-10 実測）。
    expect($aliases)->toContain('Z125M', 'Z125MA');

    $title = 'DC 12V Fast Charger USB Type-C Port Kit For Honda Monkey 125 Z125M Z125MA ABS';
    expect($classifier->titleMentionsModel($title, $aliases))->toBeTrue()
        ->and($classifier->otherModelTokens($title, $aliases))->toBe([])
        // 海外の型式だけが書かれた出品も、その車種のものとして扱う
        ->and($classifier->titleMentionsModel('Honda Z125MA ABS front brake disc', $aliases))->toBeTrue()
        ->and($classifier->titleMentionsModel('Honda Z125M fuel tank genuine', $aliases))->toBeTrue();

    // ★ カワサキ Z125 PRO は別のバイク。語の切れ目を見るので当たらない
    expect($classifier->titleMentionsModel('Kawasaki Z125 PRO 2019 chain and sprocket kit', $aliases))->toBeFalse()
        ->and($classifier->titleMentionsModel('Kawasaki Z 125 Pro brake pad set', $aliases))->toBeFalse()
        ->and($classifier->titleMentionsModel('Kawasaki Z125 Pro BR125H clutch cover', $aliases))->toBeFalse()
        ->and($classifier->titleMentionsModel('Kawasaki Z125 seat', $aliases))->toBeFalse();
});

it('絶版車（物販の対象）も別名表に入っている', function () {
    $classifier = app(EbayPartClassifier::class);
    $config = config('ebay_model_aliases');
    $aliases = fn (string $slug) => $config[$slug]['aliases'] ?? $config[$slug] ?? [];

    // 車名＋その車種ページの型式（bike_models.model_code）が入っている
    expect($aliases('cbr400rr'))->toContain('CBR400RR', 'NC29')
        ->and($aliases('vfr400r'))->toContain('VFR400R', 'NC30')
        ->and($aliases('nsr250r'))->toContain('NSR250R', 'MC28')
        ->and($aliases('nsr250r-se'))->toContain('NSR250R SE', 'MC28')
        ->and($aliases('nsr250r-sp'))->toContain('NSR250R SP', 'MC28')
        ->and($aliases('zxr400'))->toContain('ZXR400', 'ZX400L')
        ->and($aliases('zxr250'))->toContain('ZXR250', 'ZX250C')
        ->and($aliases('gsx-r400'))->toContain('GSX-R400', 'GK76A')
        ->and($aliases('gsx-r400r'))->toContain('GSX-R400R', 'GK76A')
        ->and($aliases('balius'))->toContain('BALIUS', 'ZR250A')
        ->and($aliases('balius-2'))->toContain('BALIUS-2', 'ZR250A')
        ->and($aliases('xjr400'))->toContain('XJR400', 'RH02J')
        ->and($aliases('xjr400r'))->toContain('XJR400R', 'RH02J')
        ->and($aliases('jade'))->toContain('JADE', 'MC23');

    // ★ 別世代の型式は別名に入れない（画面に出す世代は frame_years で決める）
    expect($aliases('nsr250r'))->not->toContain('MC18', 'MC21')
        ->and($aliases('cbr400rr'))->not->toContain('NC23')
        ->and($aliases('gsx-r400'))->not->toContain('GK73A')
        ->and($aliases('balius'))->not->toContain('ZR250B');

    // NSR250R の世代（MC18:1988-89 / MC21:1990-92 / MC28:1993-）
    expect($config['nsr250r']['frame_years'] ?? null)
        ->toBe(['MC28' => [1993, null], 'MC21' => [1990, 1992], 'MC18' => [1988, 1989]]);

    // 旧世代の型式だけが書かれた出品は、MC28 のページには入れない
    expect($classifier->titleIsForOtherGeneration('Honda NSR250R MC21 cylinder', 'MC28', $aliases('nsr250r')))->toBeTrue()
        ->and($classifier->titleIsForOtherGeneration('Honda NSR250R MC28 cylinder', 'MC28', $aliases('nsr250r')))->toBeFalse()
        // バリオスII（ZR250B）の出品は初代（ZR250A）のページに入れない
        ->and($classifier->titleIsForOtherGeneration('Kawasaki Balius II ZR250B tank', 'ZR250A', $aliases('balius')))->toBeTrue();

    // 語の切れ目を見るので、派生の車名には当たらない
    expect($classifier->titleMentionsModel('Yamaha XJR400R oil cooler', $aliases('xjr400')))->toBeFalse()
        ->and($classifier->titleMentionsModel('Kawasaki ZXR250R front fork', $aliases('zxr250')))->toBeFalse()
        ->and($classifier->titleMentionsModel('Suzuki GSX-R400R seat', $aliases('gsx-r400')))->toBeFalse()
        // 車名そのものには当たる（表記ゆれも吸収する）
        ->and($classifier->titleMentionsModel('Yamaha XJR 400 carburetor', $aliases('xjr400')))->toBeTrue()
        ->and($classifier->titleMentionsModel('Honda NSR 250R rear shock', $aliases('nsr250r')))->toBeTrue();
});
