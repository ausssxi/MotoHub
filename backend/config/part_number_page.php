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
        // 1日に取り直す品番の数。1品番あたり楽天＋Yahoo!で1回ずつ呼ぶ（＝300件で600回）。
        //
        // ■ モール側の上限（根拠は各ゲートのコメント）
        //   楽天   … 秒単位の制限。日次クォータではない（本番の429本文で確認済み。
        //            App\Support\RakutenRateGate::MIN_INTERVAL = 1.1秒）
        //   Yahoo! … 商品検索(v3) はアプリケーションIDごとに**1分30リクエスト**
        //            （2022-06-21 変更。App\Support\YahooRateGate のコメント）＝実質2秒に1回
        //   → 1日の総量ではなく「間隔」が効く制限なので、300件なら Yahoo! 側の2秒間隔で
        //     約10分かかる（05:00開始なら05:10ごろ終わり、05:20の parts:mall-fitments と重ならない）。
        //
        // ★ これ以上増やすなら、終わる時刻（＝ほかのモール系ジョブとの重なり）を先に確認すること。
        //   件数ではなく時間が先に当たる。
        'daily_limit' => 300,

        // 1品番ごとに空ける秒数。
        // ★ 0 でよい。間隔はゲート（楽天1.1秒 / Yahoo!2秒）が共有キャッシュで守っていて、
        //   ここで足すと二重に待って時間だけ伸びる。
        'sleep_seconds' => 0,

        // 1日ぶんのうち「まだ1件も取っていない品番」に回す割合。
        // ★ 残りが「既に系列がある品番」に回る。半々にしておけば、
        //   系列がある品番ばかり取り続けて未取得が後回しになり続けることがない。
        'fresh_share' => 0.5,
    ],

    // 構造化データ（JSON-LD）。App\Support\PartStructuredData
    //
    // ★ Google の公式ドキュメントで確かめた形だけを出す（根拠は PartStructuredData の冒頭）。
    //   ・このページは「product snippet」。merchant listing（買えるページ）ではない
    //   ・AggregateOffer は「複数の店が売っている商品」に使ってよい（lowPrice と priceCurrency が必須）
    //   ・通貨は混ぜられない → 円（楽天・Yahoo!）だけ。eBayのドルは入れない（8.1(d)）
    //   ・画面に出していない価格は数えない
    'schema' => [
        'enabled' => env('PART_NUMBER_PAGE_SCHEMA', true),

        // スナップショットがこれより古い品番は、価格（offers）を出さない。
        // ★ 「priceValidUntil が過去だと snippet が出ない」と公式に書かれている。
        //   古い値を出し続けるより、価格を伏せて Product だけ出すほうが正しい。
        'offer_max_age_days' => 7,

        // priceValidUntil に入れる日数（取得日＋この日数）。
        'offer_valid_days' => 7,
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
    //   v11: 一緒に交換することが多い部品（companions）を追加
    'cache_version' => 'v11',
];
