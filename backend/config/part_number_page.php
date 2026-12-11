<?php

declare(strict_types=1);

// 品番ページ（/parts/number/{品番}）の設定。
//
// ★ このページは **DBだけ** で描ける（モールAPIは叩かない）。価格は part_price_snapshots、
//   品番と車種は ebay_parts / model_parts / model_fitments から読む。
//   以前 /parts/compare がライブAPIを叩いていて502の原因になったため、同じ轍を踏まない。
return [

    // 商品画像を出すモール。各プログラムの規約を確認して、問題があればここをfalseにする。
    // ★ 既定は現状のサイトと同じ（/parts・/parts/compare では既に表示している）。
    //   eBayは「URLを参照するだけ・保存しない」「6時間以内に確認した出品だけ」を守っている
    //   （eBay API License Agreement 8.1(c)）。
    'images' => [
        'rakuten' => env('PART_NUMBER_PAGE_IMAGE_RAKUTEN', true),
        'yahoo' => env('PART_NUMBER_PAGE_IMAGE_YAHOO', true),
        'ebay' => env('PART_NUMBER_PAGE_IMAGE_EBAY', true),
    ],

    // 検索結果に出す（index）条件。満たさないページは noindex, follow のまま。
    // ★ 薄いページを量産しないため。中身が育ったら自動的に index に変わる。
    'index' => [
        // 適合車種（この品番が付く車種）が何件以上あるか
        'min_models' => 1,
        // 価格の記録が何日ぶんあるか（part_price_snapshots の行数）
        'min_snapshot_days' => 3,
        // または商品が何件以上あるか
        'min_products' => 3,
    ],

    // 1モールあたり画面に出す商品の数
    'max_products_per_mall' => 6,

    // 価格の推移を何日ぶん見せるか
    'history_days' => 30,

    // 純正の最安のグラフを出すのに必要な日数。少ないうちは出さない
    // （2点では「推移」と言えないので3日から）
    'history_min_days' => 3,

    // 毎日のスナップショット取り（parts:price-snapshots）
    'snapshot' => [
        // 1日に取り直す品番の数。1品番あたり楽天＋Yahoo!で2回APIを呼ぶので、
        // 60件なら1日120回。モール側の上限に余裕を持たせた値にする
        'daily_limit' => 60,
        // 1品番ごとに空ける秒数（モールへの礼儀。レート制御は RakutenRateGate / YahooRateGate）
        'sleep_seconds' => 1,
    ],

    // ページのキャッシュ（秒）。★世代はキーに入れる（cache:clear は打てない）
    'cache_ttl' => 1800,
    // ★ ページに出す項目（配列のキー）を増やしたら必ず上げる。
    //   上げないと、古い形のキャッシュを新しい画面が読んで500になる（2026-12-10 にローカルで発生）。
    //   v2: 純正/社外の分け・純正の最安・世代の確かさ（confidence）を追加
    //   v3: 「同じ車種のほかの部品」（related）を追加
    //   v4: 「この品番を使った記事」（articles）を追加
    //   v5: 自分で撮った写真（photos）を追加
    //   v6: 手で入れた品番の情報（manual）を追加・写真だけでもページを出す
    //   v7: 見出し（summary）が手入力の部品名を優先するようになった
    //   v8: 部品の分類（category）を追加・手入力の置き場を part_manual_info に移した
    //   v9: 店ごとの価格（shops）を追加
    //   v10: 純正の最安の推移（history_genuine）を追加
    'cache_version' => 'v10',
];
