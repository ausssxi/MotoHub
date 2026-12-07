<?php

declare(strict_types=1);

// eBayの出品カテゴリ（末端）→ パーツマップの部品（config/part_zones.php の key）の対応表。
//
// ■ 何に使うか
//   パーツマップの部品の行を開いたときに、その部品の「純正品番（eBay出品）」を出す。
//   ここに書いていないカテゴリの品番は、今までどおりページ下の
//   「eBayで出品中の品番」にまとめて出る（どこにも出なくなることはない）。
//
// ■ キーは eBay の末端カテゴリID（文字列）。カテゴリ名はコメントで併記する
//   カテゴリの一覧（10063 配下・289件）は docs/ebay-motorcycle-categories.md。
//   Taxonomy API で 2026-12-07 に1回だけ取得したもの（毎回は呼ばない）。
//   本番に実際に来ているカテゴリと品番数は、これで確認する：
//
//       php artisan parts:ebay-zone-coverage
//
// ■ 値は part_zones の key の配列
//   - 複数の部品に出してよい（eBayは前後を分けていないので Brake Pads は前後両方に出す）
//   - 空配列 [] は「見たうえで対応なし」。下のまとめ枠に残す
//   - ここに書いていないカテゴリは「まだ見ていない」。
//     parts:ebay-zone-coverage が「★ 対応表にない」として出すので、出てきたら足す
//
// ■ 書いていないカテゴリについて
//   289件すべてに [] を書くと読めない表になるので、
//   「対応する部品があるもの」と「間違えやすいもの（なぜ対応させないかを書く価値があるもの）」
//   だけを並べている。Audio・Luggage・電動バイク用など、パーツマップに部品が無い系統は書いていない。
//
// ■ 対応する部品が無い部品キー
//   engine_oil（エンジンオイル）/ chain_lube（チェーンルブ・清掃用品）は、
//   10063 配下にオイル・ケミカルのカテゴリが無いため対応できない
//   （eBayではオイル類が 10063 の外に置かれている）。
//
// ■ 出すのは純正品番だけ
//   行に出るのは分類が genuine / genuine_format（純正品番の形）の品番だけ。
//   社外パーツの品番は今までどおり下のまとめ枠に出る（枠のラベルと中身を合わせるため）。

return [

    /*
    |--------------------------------------------------------------------------
    | ブレーキ
    |--------------------------------------------------------------------------
    */

    // Brakes & Brake Parts > Brake Pads
    //   ★ eBay側は前後を分けていないので、前後どちらの行にも出す
    '177925' => ['brake_pad_front', 'brake_pad_rear'],

    // Brakes & Brake Parts > Brake Shoes
    //   ★ 後ろの行の名前が「ブレーキシュー／パッド（後）」なので、後ろだけに出す
    //     （前がドラムの車種はいま扱っていない）
    '177926' => ['brake_pad_rear'],

    // Brakes & Brake Parts > Brake Disc Rotors
    //   ★ part_zones にあるディスクの行は前だけ（brake_disc_front）
    '177922' => ['brake_disc_front'],

    // 迷うので対応させないもの
    '177927' => [],   // Brake Calipers & Brackets … キャリパー本体。パッドの行ではない
    '177923' => [],   // Brake Drums … ドラム本体。シューの行ではない
    '263024' => [],   // Brake Pad & Shoe Hardware … パッドを留める金具。パッド本体ではない
    '178995' => [],   // Brake Component Kits … パッド・シュー・ホースなどが混ざる詰め合わせ

    /*
    |--------------------------------------------------------------------------
    | タイヤ・ホイール
    |--------------------------------------------------------------------------
    */

    // Wheels, Tires & Parts > Tires
    //   ★ eBay側は前後を分けていないので、前後どちらの行にも出す
    '124313' => ['tire_front', 'tire_rear'],

    '147699' => [],   // Wheels & Rims … ホイール本体。該当する部品が part_zones に無い
    '88533' => [],    // Wheel & Tire Packages … ホイールとタイヤの組み合わせ売り
    '263045' => [],   // Tubes & Protection … チューブ。タイヤの行は除外語に「チューブ」を入れている

    /*
    |--------------------------------------------------------------------------
    | サスペンション
    |--------------------------------------------------------------------------
    */

    // Suspension & Handling > Fork Suspension & Parts > Fork Seals & Gaskets
    '178039' => ['fork_oil_seal'],

    // Suspension & Handling > Shocks & Coil Overs
    //   ★ バイクのこのカテゴリはリアショックが主。前はフォーク側のカテゴリになる
    '178042' => ['rear_suspension'],

    '178038' => [],   // Complete Forks … フォーク本体。オイルシールの行ではない
    '263034' => [],   // Fork Rebuild Kits … シールを含むことがあるがキット全体
    '263036' => [],   // Suspension Springs … バネ単体。リアサス本体ではない

    /*
    |--------------------------------------------------------------------------
    | 電気
    |--------------------------------------------------------------------------
    */

    '177958' => ['plug'],        // Electrical & Ignition Components > Spark Plugs
    '49782' => ['battery'],      // Electrical & Ignition Components > Batteries
    '177931' => ['fuse'],        // Electrical & Ignition Components > Fuses & Fuse Boxes
    '177955' => ['regulator'],   // Electrical & Ignition Components > Voltage Regulators & Rectifiers

    '263195' => [],   // Electric Motorcycle … > Batteries … 電動バイクの駆動用バッテリー。別物
    '263224' => [],   // Battery Accessories … 端子・充電器など。バッテリー本体ではない
    '177952' => [],   // Ignition Coils … イグニッションコイル。プラグの行ではない
    '177953' => [],   // Ignition Wires, Caps & Boots … プラグキャップ。プラグ本体ではない

    /*
    |--------------------------------------------------------------------------
    | エンジン
    |--------------------------------------------------------------------------
    */

    '177973' => ['oil_filter'],   // Engines & Engine Parts > Oil Filters
    '177971' => ['gasket'],       // Engines & Engine Parts > Gaskets, Seals & Kits

    // 迷うので対応させないもの（ガスケットの行はエンジン周りを想定している）
    '177776' => [],   // Air Intake & Fuel Delivery > Gaskets, Seals & O-Rings … 吸気系のガスケット
    '263352' => [],   // Engine Cooling > Gaskets, Seals & O-Rings … 冷却系のガスケット
    '177946' => [],   // Transmission & Drivetrain > Gaskets & Seals … ミッションのガスケット
    '178034' => [],   // Service Kits … オイル・フィルター・プラグなどが混ざる詰め合わせ
    '263339' => [],   // Oil Drain Plugs, Filler Caps & Dipsticks … ドレンボルト等。フィルターではない

    /*
    |--------------------------------------------------------------------------
    | 吸気・燃料
    |--------------------------------------------------------------------------
    */

    '177771' => ['air_filter'],   // Air Intake & Fuel Delivery > Air Filters
    '177773' => ['carburetor'],   // Air Intake & Fuel Delivery > Carburetors
    // Carburetor Parts … 行の名前が「キャブレター関連」なので部品も出す
    '263331' => ['carburetor'],
    '177781' => ['fuel_cock'],    // Fuel Petcocks & Taps
    '177777' => ['tank_cap'],     // Fuel Tank Caps
    '177782' => ['fuel_hose'],    // Fuel Hoses, Lines & Pipes

    '263329' => [],   // Air Filter Housings … エアクリーナーボックス。フィルター本体ではない
    '177778' => [],   // Fuel Filters … 燃料フィルター。該当する部品が part_zones に無い
    '35563' => [],    // Fuel Tanks … タンク本体。タンクキャップの行ではない

    /*
    |--------------------------------------------------------------------------
    | 排気
    |--------------------------------------------------------------------------
    */

    // Exhaust & Emission Systems > Silencers, Mufflers & Baffles
    '178000' => ['muffler'],
    // Exhaust System Kits … フルエキ。日本語では「マフラー」として扱われる
    '177996' => ['muffler'],
    // Exhaust & Emission Systems > Exhaust Gaskets & Seals
    '177993' => ['exhaust_gasket'],

    '177999' => [],   // Exhaust Pipes & Tips … エキパイ・テールピース単体。マフラー本体ではない
    '177995' => [],   // Clamps, Flanges, Hangers & Hardware … 留め具。ガスケットの行ではない

    /*
    |--------------------------------------------------------------------------
    | 駆動
    |--------------------------------------------------------------------------
    */

    // Final & Primary Drive Parts & Kits > Final Drive Belts & Chains
    //   ★ ベルト駆動の商品も混ざる（eBay側がチェーンとベルトを分けていない）
    '180031' => ['drive_chain'],
    // Final & Primary Drive Parts & Kits > Sprockets
    '263421' => ['sprocket'],
    // Final Drive Kits … チェーンとスプロケットのセット。両方の行に出す
    '263418' => ['drive_chain', 'sprocket'],

    '180032' => [],   // Primary Drive Belts & Chains … 一次駆動（ハーレー等）。ドライブチェーンとは別
    '263342' => [],   // Timing Components & Kits > Sprockets … カムチェーン側。駆動用ではない
    '49831' => [],    // Other Belt, Chain & Sprocket Parts … 何が入っているか決められない
    '177935' => [],   // Guards & Guides … チェーンガード・スライダー

    /*
    |--------------------------------------------------------------------------
    | 外装・ハンドル
    |--------------------------------------------------------------------------
    */

    '183727' => ['seat'],         // Body & Frame > Seats, Parts & Accessories > Seats
    '183728' => ['seat_cover'],   // Body & Frame > Seats, Parts & Accessories > Seat Covers
    '178006' => ['grip'],         // Handlebars, Grips & Controls > Grips, Covers & Pads

    '178032' => [],   // Seat Cowls … シートカウル。シート本体ではない
    '178033' => [],   // Additional Seat Parts … シートの付属部品

    /*
    |--------------------------------------------------------------------------
    | 灯火・ミラー
    |--------------------------------------------------------------------------
    */

    // Lighting & Lamps > Light Bulbs & LEDs
    //   ★ ヘッドライト以外（テール・ウインカー）の電球も混ざる。
    //     「ヘッドライトバルブ」の行に出し、どこ用かは出品ページで確かめてもらう
    '178019' => ['headlight_bulb'],
    // Lighting & Lamps > Tail & Brake Light Assemblies
    '178026' => ['tail_lamp'],
    // Lighting & Lamps > Turn Signal Light Assemblies
    '178023' => ['winker'],
    // Mirrors > Mirror Assemblies
    '263095' => ['mirror'],

    '178022' => [],   // Headlight Assemblies … ヘッドライト本体。バルブの行ではない
    '178024' => [],   // Lenses … レンズ。どの灯火のものか決められない
    '263096' => [],   // Mirror Components … ミラーの部品。本体ではない

];
