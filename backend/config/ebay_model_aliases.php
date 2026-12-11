<?php

declare(strict_types=1);

// eBayの出品が「その車種のものか」を判断するための別名表。
//
// ★ ここに無い車種は収集しない（どの出品がその車種のものか判断できないため）。
// ★ タイトルにこのどれかが出てこない出品は、取り込まない。
//   照合は大文字小文字・空白・ハイフンの違いを無視する（Super Cub 110 = SUPERCUB-110）。
//   語の切れ目は見るので「C110」が「NC110」に当たることはない。
//
// ★ 自動で作る分（slug・英字の車種名・型式）は parts:ebay-aliases が作る。
//   よく使われる略称（C110 / JA44 など）は、ここに手で足す。手で足した行は
//   parts:ebay-aliases --write でも消えない。
//
// ★ frame_years … 型式ごとの販売年 ['型式' => [開始年, 終了年（現行なら null）]]。
//   1つの車種ページには世代の違う型式がぶら下がる（レブル250 のページに
//   旧CMX250 の MC13 が混ざる）。社外品の適合（parts:mall-fitments）は
//     ・取り込み時 … 説明文の年式がその型式の販売年と重なるかを見る
//     ・表示時     … ここに書いた型式のうち、車種の販売年と重なるものだけを出す
//   に使う（App\Services\Parts\ModelFrameYears）。
//   ここに書いていない型式は、その車種自身の型式（bike_models.model_code）以外は画面に出ない。
//   model_fitments / model_parts の year_range も読むが、終わりが開いている行が多く
//   旧世代が現行と重なって見えるため、表示の許可には使わない（取り込み時の判定にだけ使う）。

return [
    '110-lite' => ['110 Lite', 'JA79'],
    '110-lite-2' => ['110 Lite 2', 'JA76'],
    '125ex' => ['125ex', 'EA23M'],
    '250-e-clutch' => ['250 E Clutch', 'MC49'],
    '250-s' => ['250 S'],
    '250-s-e-clutch' => ['250 S E Clutch', 'MC49'],
    '250tr' => ['250TR', 'BJ250F'],
    '400se' => ['400se'],
    '900superfour' => ['900SUPERFOUR'],
    'address-110' => ['Address 110', 'CE47A'],
    'address-125' => ['Address 125', 'EN11J'],
    'adv-160' => ['ADV160', 'KF54'],
    'avenis-125' => ['Avenis 125', 'EA12J'],
    'axis-z' => ['AXIS Z'],
    // バリオス（初代・ZR250A）と バリオスII（ZR250B）は別の行。どちらも249ccなので
    // 排気量では分けられない。「BALIUS」は「BALIUS-II」のタイトルにも当たるため、
    // 世代が決まるのは型式が書かれた出品だけ（titleIsForOtherGeneration が ZR250B を外す）。
    'balius' => ['BALIUS', 'ZR250A'],
    'balius-2' => ['BALIUS-2', 'ZR250A'],
    'balius-ii' => ['BALIUS-II', 'ZR250B'],
    'burgman-200' => ['Burgman 200', 'CH41A'],
    'burgman-400' => ['Burgman 400', 'DU11N'],
    'cb1100' => ['CB1100', 'SC65'],
    'cb1100ex' => ['CB1100EX', 'SC65'],
    // CB1100 RS は2017年〜（型式は SC65。EX と同じ型式で、グレードが違う）
    'cb1100rs' => ['aliases' => ['CB1100RS', 'CB1100 RS', 'SC65'], 'start_year' => 2017],
    'cb125r' => ['CB125R', 'JC91'],
    'cb1300super-2' => ['Cb1300super 2', 'SC54'],
    'cb1300super-four' => ['CB1300SUPER FOUR', 'SC54'],
    'cb1300super-four-sp' => ['CB1300SUPER FOUR SP', 'SC54'],
    'cb250r' => ['CB250R', 'MC52'],
    'cb400-super' => ['Cb400 Super', 'NC42'],
    'cb400f' => ['CB400F', 'NC47'],
    // CB400SUPER FOUR（id=59）。1992年のNC31から2022年のNC42まで、全世代がこの1ページに載っている
    // （在庫135台の内訳：NC31期40台 / NC39期8台 / NC42期35台・2026-12-10 実測）。
    // ★ 「CB400SF」はどの世代でも使われる略称なので、型式が書かれた出品だけが世代まで決まる。
    //   型式の販売年は frame_years に書いて ModelFrameYears に判断させる（世代別の車種ページは作らない）。
    'cb400super-four' => [
        'aliases' => ['CB400SUPER FOUR', 'CB400SF', 'NC31', 'NC39', 'NC42'],
        // 根拠: NC31=1992-1998 / NC39=1999-2007（VTEC〜SPEC3）/ NC42=2008-（VTEC REVO）
        'frame_years' => ['NC31' => [1992, 1998], 'NC39' => [1999, 2007], 'NC42' => [2008, null]],
    ],
    // ★ id=56「cb400four」は品番を付けない（空にしておく）。
    //   1975年のCB400FOUR（ヨンフォア・型式 CB400F系）と、1997年〜のCB400FOUR（NC36）が
    //   同じ名前で1ページに混ざっているため、出品がどちらの品番か決められない。
    //   空の行にしておけば isCollectable() が false になり、parts:ebay-aliases --write でも残る。
    'cb400four' => [],
    'cb400super-four-vtec-revo' => ['CB400SUPER FOUR VTEC REVO', 'NC42'],
    'cb400super-vtec-revo' => ['Cb400super Vtec Revo', 'NC42'],
    'cb650r' => ['CB650R', 'RH17'],
    'cb750' => ['CB750', 'RC42'],
    'cb750four' => ['CB750FOUR', 'RC42'],
    'cbr1000rr' => ['CBR1000RR', 'SC77'],
    'cbr250r' => ['CBR250R', 'MC41'],
    'cbr250rr' => ['CBR250RR', 'MC51'],
    'cbr400r' => ['CBR400R', 'NC56'],
    // CBR400RR（id=116・型式 NC29）。NC23（1988-89）は別の世代で、この行には入れない
    'cbr400rr' => ['CBR400RR', 'NC29'],
    'cbr600rr' => ['CBR600RR', 'PC40'],
    'cbr650r' => ['CBR650R', 'RH17'],
    'cl250' => ['CL250', 'MC57'],
    'cl250-e-clutch' => ['CL250 E-CLUTCH', 'MC57'],
    'crf250' => ['Crf250', 'MD47'],
    'crf250l' => ['CRF250L', 'MD47'],
    // JA60が現行（2022/04〜）。JA45（2018/02〜）は別の世代
    'cross-cub-110' => [
        'aliases' => ['Cross Cub 110', 'JA60'],
        'start_year' => 2022,
        'frame_years' => ['JA60' => [2022, null]],
    ],
    'cross-cub-50' => ['Cross Cub 50', 'AA06'],
    // ★ 「Trail 125」は北米での車名（JA65 と同じ車体。2021年〜の現行だけが名乗る）。
    //   eBayの出品はこの名前しか書かないものがあり、別名に無いあいだは取り込めなかった。
    'ct125' => ['aliases' => ['CT125', 'JA65', 'Hunter Cub', 'Trail 125'], 'start_year' => 2020],
    'cygnus-gryphus' => ['Cygnus Gryphus'],
    // シグナスX（id=1456・型式 2BJ-SED8J）。1つのページに全世代が載っている
    // （MotoHubの掲載は2004年式〜2026年式・2026-12-10 実測）。
    // ★ ヤマハは新旧で型式の形が変わる。SE12J・SE44J は「英字2＋数字2＋英字1」、
    //   いまの SED8J は「英字3＋数字1＋英字1」。形の違う型式は frameCodesInTitle の
    //   「車種の型式と同じ形だけ残す」で捨てられ、SE12J / SE44J の品番が
    //   「型式の分からない品番」になっていた（6品番・2026-12-10 実測）。
    //   frame_years に登録した型式は、形が違っても型式として扱う
    //   （App\Services\Parts\ModelFrameYears::generationCodes）。
    //   SED8J … 2017年〜。根拠: model_fitments の battery 行「2BJ-SED8J（2017/08〜）」。
    //           規制記号が EBJ → 2BJ（平成28年規制）で変わるのが世代の切れ目
    //   SEA5J … 2015-2017。根拠: battery 行「EBJ-SEA5J/SE44J（2015/02〜）」と
    //           後継 2BJ-SED8J の 2017/08
    //   SE44J … 2007-2014。根拠: battery 行「EBJ-SE44J（2007/10〜）」と
    //           後継 EBJ-SEA5J の 2015/02
    //   SE12J … 2003-2007。終わりの根拠は後継 EBJ-SE44J の 2007/10。
    //           開始年は curated な根拠が無く、MotoHubの掲載年式（2003年式が2台）に合わせて
    //           広めに取っている。狭めると、その年式の出品を「年式ちがい」で落としてしまう
    // ★ 車種ページの start_year も同じ2003にする。SE12J より後ろにすると、
    //   2003年式だけが書かれた出品を落とすことになる（titleIsForOtherYears）。
    // ★ SEJ4J（2021/12〜）はシグナスグリファス（別の車種ページ）なので入れない。
    'cygnus-x' => [
        'aliases' => ['Cygnus X', 'SED8J'],
        'start_year' => 2003,
        'frame_years' => [
            'SED8J' => [2017, null],
            'SEA5J' => [2015, 2017],
            'SE44J' => [2007, 2014],
            'SE12J' => [2003, 2007],
        ],
    ],
    // ダックス125（id=503・123cc・型式 8BJ-JB06）。世代は2つ。
    //   JB04 … 2022-2024。根拠: 掲載タイトル「ダックス125［JB04モデル…］」の年式が
    //          2022年式3台 / 2023年式72台 / 2024年式15台（2026-12-10 実測）
    //   JB06 … 2025年〜。根拠: 同「［ＪＢ０６型 最新国内正規 自動遠心クラッチ４速］」が
    //          2025年式32台 / 2026年式411台。2024年式の記載も9台あるが、
    //          台数は2025年式以降が主（新車の年式表記のゆれと見られる）
    // ★ start_year 2022 は、旧ダックス（dax50=A-AB26 / dax70=ST70 の別の行）の出品が
    //   この行に混ざらないようにするためにも要る。
    'dax-125' => [
        'aliases' => ['Dax 125', 'JB06'],
        'start_year' => 2022,
        'frame_years' => ['JB06' => [2025, null], 'JB04' => [2022, 2024]],
    ],
    // ★ id=3341「dax125」は収集しない（空にしておく）。
    //   ダックス125（id=503）の重複で、スペックが誤って入っている（249cc・型式 MD21・1994年）。
    //   掲載は本物のダックス125なので、model:merge-pairs で id=503 に統合する予定
    //   （model:name-variants が「⚠️排気量不一致(123/249)」付きで検出済み）。
    //   それまでこの行で収集すると、K26 の品番が「パーツコードが別世代」で捨てられ、
    //   本来 dax-125 に付くべき品番が付かない。
    //   空の行にしておけば isCollectable() が false になり、parts:ebay-aliases --write でも残る。
    'dax125' => [],
    'dio' => ['DIO', 'AF68'],
    'dio110' => ['Dio 110', 'JK03'],
    'dio110-2' => ['Dio110 2', 'JK03'],
    'dio110-3' => ['Dio110 3', 'AF68'],
    'dio110-lite' => ['DIO110 LITE', 'JK46'],
    'dr-z4s' => ['DR-Z4S'],
    'dr-z4sm' => ['DR-Z4SM'],
    'drag-star-250' => ['Drag Star 250', 'VG05J'],
    'drag-star-400' => ['Drag Star 400', 'VH02J'],
    'drag-star-400-classic' => ['Drag Star 400 Classic', 'VH02J'],
    'dunk' => ['Dunk', 'AF78'],
    'em1-e' => ['EM1 E:', 'EF16'],
    'estrella' => ['Estrella', 'BJ250A'],
    'estrella-rs' => ['Estrella Rs', 'BJ250A'],
    'fazzio-125' => ['Fazzio 125'],
    'flstc' => ['Flstc'],
    'flstf' => ['Flstf'],
    'forza' => ['Forza', 'MF17'],
    'ftr223' => ['FTR223', 'MC34'],
    'fxdl' => ['Fxdl'],
    'g310r' => ['G310R'],
    'gb350' => ['aliases' => ['GB350', 'NC59'], 'start_year' => 2021],
    'gb350s' => ['GB350S', 'NC59'],
    'gear' => ['GEAR', 'UA08J'],
    'giorno' => ['Giorno', 'AF77'],
    'gixxer-150' => ['GIXXER 150', 'ED131'],
    'gixxer-250' => ['GIXXER 250', 'ED22Y'],
    'gixxer-sf-250' => ['GIXXER SF 250', 'ED22Y'],
    'gpz900r' => ['GPZ900R', 'ZR900S'],
    'grass-tracker' => ['Grass Tracker'],
    'grom' => ['aliases' => ['Grom', 'JC92'], 'start_year' => 2021],
    'gsr250' => ['GSR250', 'GJ55D'],
    'gsx-8r' => ['GSX-8R'],
    'gsx-8s' => ['GSX-8S'],
    'gsx-8t' => ['GSX-8T'],
    'gsx-8tt' => ['GSX-8TT'],
    'gsx-r125' => ['GSX-R125', 'DL32D'],
    // GSX-R400（GK76A）。GK73A（1984-87）は別の世代で、この行には入れない。
    // 「GSX-R400」は語の切れ目を見るので「GSX-R400R」には当たらない（R は別の行）
    'gsx-r400' => ['GSX-R400', 'GK76A'],
    'gsx-r400r' => ['GSX-R400R', 'GK76A'],
    'gsx-s1000' => ['GSX-S1000'],
    'gsx-s1000gt' => ['GSX-S1000GT'],
    'gsx-s1000gx' => ['GSX-S1000GX'],
    'gsx-s125' => ['GSX-S125', 'DL32D'],
    'gsx250r' => ['GSX250R', 'DN12B'],
    'gyro-canopy' => ['Gyro Canopy', 'TA03'],
    'gyro-x' => ['Gyro X', 'TD01'],
    'hayabusa-1300' => ['Hayabusa 1300', 'EJ11A'],
    'hornet' => ['HORNET', 'MC31'],
    'icon-e' => ['Icon E', 'EF23'],
    // ジェイド（id=227・型式 MC23）。「JADE」は英語の単語でもあるので、
    // 色や素材の表記（jade green など）に当たることがある。品番の形・メーカーの判定で絞る
    'jade' => ['JADE', 'MC23'],
    'jog' => ['aliases' => ['JOG', 'AY01'], 'start_year' => 2018],
    'jog-125' => ['Jog 125'],
    'jog-one' => ['JOG ONE', 'AY01'],
    'jog-zr' => ['JOG ZR'],
    'klx230' => ['KLX230', 'LX232A'],
    'klx230-2' => ['Klx230 2', 'LX232A'],
    'klx230-s' => ['KLX230 S', 'LX232A'],
    'klx230s' => ['Klx230s', 'LX232A'],
    'klx230sm' => ['KLX230SM', 'LX232A'],
    'lead-125' => ['Lead 125', 'JK12'],
    'lets-4' => ['Lets 4', 'CA45A'],
    'little-cub' => ['Little Cub', 'AA01'],
    'magna-fifty' => ['MAGNA FIFTY', 'AC13'],
    'majesty-s' => ['Majesty S', 'SG52J'],
    'maxam' => ['Maxam', 'SG21J'],
    // モンキー（id=566・49cc・型式 AB27）。
    // ★ 別名「Monkey」は語の切れ目を見るので「Monkey 125」にも当たる。
    //   「Monkey 125」「Z125 Monkey」は排気量ちがいで落ちるが、
    //   「Monkey」とだけ書かれ排気量も型式も無い出品は、ほかの規則では落とせない
    //   （モンキー125の部品が混ざる。2026-12-10 に 43251-K26-900 で実害）。
    //   最後の砦はホンダのパーツコードの表（config/honda_parts_codes.php）。
    // ★ bike_models.release_year が null で年式の規則が丸ごと効いていなかったので、
    //   販売開始年をここで補う。根拠: MotoHubの掲載年式が1967年から連続している
    //   （1967年式4台・2026-12-10 実測）。終わりは bike_models.production_end_year（2019）を使う。
    'monkey' => ['aliases' => ['Monkey', 'AB27'], 'start_year' => 1967],
    // JB05（この車種ページの型式）と JB03 はどちらも 2022年〜 と重なるので、両方を画面に出す。
    //   JB03 … 2021/09〜。根拠: model_fitments の battery 行「8BJ-JB03（2021/09〜）」
    //   JB02 … 2018/07〜2021。根拠: model_fitments の battery 行「2BJ-JB02（2018/07〜）」と、
    //          後継 8BJ-JB03 の 2021/09。規制記号が 2BJ（平成28年規制）→ 8BJ（令和2年規制）で
    //          変わっており、ここが世代の切れ目
    // ★ Z125M / Z125MA は海外向けの型式（MA はABS仕様）。eBayのタイトルは
    //   「Honda Monkey 125 Z125M Z125MA ABS」のように併記されることが多く、
    //   別名表に無いあいだは自車の型式が「別の車種名」として数えられていた（2026-12-10 実測）。
    //   どの世代でも使われる表記なので、世代の切り分けは start_year と frame_years に任せる
    //   （CB400SF と同じ扱い）。
    'monkey-125' => [
        'aliases' => ['Monkey 125', 'JB05', 'Z125M', 'Z125MA'],
        'start_year' => 2022,
        'frame_years' => ['JB03' => [2021, null], 'JB02' => [2018, 2021]],
    ],
    'mt-03' => ['MT-03', 'RH25J'],
    'mt-07' => ['MT-07', 'RM48J'],
    'mt-09' => ['MT-09', 'RN87J'],
    'mt-125' => ['MT-125', 'RE45J'],
    'mt-25' => ['MT-25', 'RG95J'],
    'ninja-1000' => ['NINJA 1000', 'ZXT02K'],
    'ninja-1000-sx' => ['NINJA 1000 SX', 'ZXT02K'],
    'ninja-1100-sx-se' => ['NINJA 1100 SX SE', 'ZXT10H'],
    'ninja-250' => ['NINJA 250', 'EX250Y'],
    'ninja-400' => ['NINJA 400', 'EX400L'],
    'ninja-650' => ['NINJA 650', 'ER650S'],
    'ninja-zx-14r' => ['NINJA ZX-14R'],
    'ninja-zx-25r-2' => ['Ninja ZX-25R', 'Ninja Zx 25r 2', 'ZX250H'],
    'ninja-zx-25r-se' => ['NINJA ZX-25R SE', 'ZX250H'],
    'ninja-zx-4r-se' => ['NINJA ZX-4R SE', 'ZX400P'],
    'ninja-zx-4rr' => ['NINJA ZX-4RR', 'ZX400P'],
    'ninja-zx-6r' => ['NINJA ZX-6R', 'ZX636J'],
    // ★ 「N-MAX」はハイフン入りの表記ゆれ。別名の照合は語の切れ目を見るので、
    //   'NMAX' だけでは「N-MAX」に当たらない（NMAX155 は別の排気量なので足さない）。
    'nmax' => ['NMAX', 'NMAX125', 'N-MAX'],
    'nmax155' => ['NMAX 155', 'SG92J'],
    // NS-1（ホンダ・id=257・49cc・型式 AC12）。eBayの出品では「NS-1」「NS1」の両方が使われる。
    // ★ 手で足した行。parts:ebay-aliases --write でも消えない。
    'ns-1' => ['NS-1', 'NS1', 'AC12'],
    // NSR250R。DBの3行（無印・SE・SP）はどれも型式が MC28 で、MC18・MC21 の行は無い。
    //   MC18 … 1988-1989
    //   MC21 … 1990-1992
    //   MC28 … 1993-（この車種ページの型式）
    // ★ 型式が書かれた出品だけが世代まで決まる。画面には frame_years に書いた型式だけを出す。
    'nsr250r' => [
        'aliases' => ['NSR250R', 'MC28'],
        'frame_years' => ['MC28' => [1993, null], 'MC21' => [1990, 1992], 'MC18' => [1988, 1989]],
    ],
    'nsr250r-se' => ['NSR250R SE', 'MC28'],
    'nsr250r-sp' => ['NSR250R SP', 'MC28'],
    'pcx' => ['aliases' => ['PCX', 'JK05'], 'start_year' => 2021],
    'pcx-125' => ['PCX125', 'JK05'],
    'pcx-160' => ['PCX160', 'KF47'],
    'rebel-1100' => ['Rebel 1100', 'SC87'],
    // MC49は2017年〜。旧CMX250（MC13）を外すため
    //   MC49 … 2017年〜。根拠: model_fitments の plug 行「MC49（2017/04〜）」
    //   MC13 … 1985-2016。根拠: 旧CMX250（レブル）の販売期間。MC49 が2017年に出るまでの世代
    'rebel-250' => [
        'aliases' => ['Rebel 250', 'MC49'],
        'start_year' => 2017,
        'frame_years' => ['MC49' => [2017, null], 'MC13' => [1985, 2016]],
    ],
    'rebel-500' => ['Rebel 500', 'PC60'],
    'serow-250' => ['Serow 250', 'DG31J'],
    'sr400' => ['aliases' => ['SR400', 'RH16J'], 'start_year' => 2018],   // RH16Jは2018年〜（2010-2017はRH03J）
    'st250-e' => ['St250 E'],
    'steed-400' => ['Steed 400', 'NC26'],
    // JA59／JA61 が同じ世代（model_fitments の「8BJ-JA59/JA61（2022/04〜）」）。
    // JA07（2009/06〜）・JA10（2012/03〜）・JA44 は別の世代
    'super-cub-110' => [
        'aliases' => ['Super Cub 110', 'JA59'],
        'start_year' => 2022,
        'frame_years' => ['JA59' => [2022, null], 'JA61' => [2022, null]],
    ],
    // AA09が現行。AA01・AA04 は別の世代
    //   AA09 … 2017/11〜。根拠: model_fitments の plug 行「AA09（2017/11〜）」
    //   AA04 … 2012/05〜2017/10。根拠: model_fitments の plug 行（終わりまで入っている）
    //   AA01 … 2007/09〜2012/04。根拠: 同上
    // ★ AA06 は curated 行では「2BH-AA06/2BH-AA09（2018/02〜）」と AA09 と同じ行に並んでいる。
    //   年式だけでは AA09 の世代と区別できない（兄弟車の型式の可能性）ので、ここには入れない＝画面に出さない。
    //   AA06 が何かの根拠が取れたら足すこと。
    'super-cub-50' => [
        'aliases' => ['Super Cub 50', 'AA09'],
        'start_year' => 2022,
        'frame_years' => ['AA09' => [2017, null], 'AA04' => [2012, 2017], 'AA01' => [2007, 2012]],
    ],
    'super-cub-c125' => ['Super Cub C125', 'JA58'],
    'sv650' => ['SV650', 'VP55E'],
    'sv650x' => ['SV650X', 'VP55E'],
    'tact-basic' => ['Tact Basic', 'AF79'],
    'tenere-700' => ['Tenere 700', 'DM17J'],
    'tmax560' => ['TMAX 560', 'SJ21J'],
    'today' => ['Today', 'AF67'],
    'tricity-125' => ['Tricity 125'],
    'tricity-155' => ['Tricity 155'],
    'tricker' => ['Tricker', 'DG32J'],
    'tw225e' => ['TW225E', 'DG09J'],
    'v-250' => ['V 250', 'DS12E'],
    'v-250sx' => ['V 250sx', 'EL11L'],
    'v-twin-magna' => ['V-TWIN MAGNA', 'MC29'],
    'v125s' => ['V125s'],
    'v250' => ['V250', 'DS12E'],
    'v250sx' => ['V250sx', 'EL11L'],
    'v50' => ['V50'],
    'vanvan-200' => ['Vanvan 200', 'NH42A'],
    'vfr400r' => ['VFR400R', 'NC30'],
    'vino' => ['aliases' => ['Vino', 'AY02'], 'start_year' => 2018],
    'vox' => ['VOX', 'SA31J'],
    'vtr250' => ['VTR250', 'MC33'],
    'w230' => ['W230', 'BJ230A'],
    'w650' => ['W650', 'EJ650A'],
    'w800' => ['W800', 'EJ800E'],
    'wr125r' => ['WR125R', 'DE14J'],
    'x-max250' => ['X-MAX250'],
    'x-sr' => ['X Sr'],
    'xjr1300' => ['XJR1300', 'RP17J'],
    // XJR400（無印）と XJR400R はどちらも型式 RH02J。
    // 「XJR400」は語の切れ目を見るので「XJR400R」には当たらない
    'xjr400' => ['XJR400', 'RH02J'],
    'xjr400r' => ['XJR400R', 'RH02J'],
    'xl1200x' => ['Xl1200x'],
    'xl883n' => ['Xl883n'],
    'xsr125' => ['XSR125', 'RE46J'],
    'xsr155' => ['XSR155'],
    'xsr700' => ['XSR700', 'RM41J'],
    'xsr900' => ['XSR900', 'RN96J'],
    'xsr900gp' => ['XSR900GP', 'RN96J'],
    'yzf-r125' => ['YZF-R125', 'RE45J'],
    'yzf-r15' => ['YZF-R15', 'RG86J'],
    'yzf-r25' => ['aliases' => ['YZF-R25', 'R25', 'RG95J'], 'start_year' => 2019],
    'yzf-r3' => ['YZF-R3', 'RH25J'],
    'z1000' => ['Z1000', 'ZXT00W'],
    'z125pro' => ['Z125PRO', 'BR125K'],
    'z250' => ['Z250', 'EX250Y'],
    'z400' => ['Z400', 'EX400L'],
    'z650rs' => ['Z650RS', 'ER650R'],
    'z900' => ['Z900', 'ZR900S'],
    'z900rs' => ['Z900RS', 'ZR902A'],
    'z900rs-2' => ['Z900rs 2', 'ZR900S'],
    'zephyr' => ['Zephyr', 'ZR400C'],
    'zephyr1100' => ['ZEPHYR 1100', 'ZRT10A'],
    'zephyr400' => ['ZEPHYR 400', 'ZR400C'],
    'zephyr750' => ['ZEPHYR 750', 'ZR750C'],
    'zoomer' => ['Zoomer', 'AF58'],
    'zrx1200-daeg' => ['ZRX1200 DAEG'],
    'zrx1200r' => ['ZRX1200R', 'ZRT20A'],
    'zrx400' => ['ZRX400', 'ZR400E'],
    // ZXR250（ZX250C）/ ZXR400（ZX400L）。
    // 「ZXR250」は語の切れ目を見るので「ZXR250R」には当たらない（ZXR250R は掲載1台で別名表に入れない）
    'zxr250' => ['ZXR250', 'ZX250C'],
    'zxr400' => ['ZXR400', 'ZX400L'],

];
