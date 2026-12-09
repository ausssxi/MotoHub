<?php

declare(strict_types=1);

// 品番（またはJAN）での価格比較の設定。
// 対象は楽天市場・Yahoo!ショッピングの「公式API」だけ。HTMLは取りに行かない。
//
// ★ version は キャッシュ／スナップショットの世代。取得条件・除外・並び順を変えたら必ず上げる
//   （cache:clear は打てないため、作り直すときは世代を上げる）。
return [

    'version' => 'v1',

    // 各モールから取る件数（1モールあたり）
    'hits' => 30,

    // 当日スナップショットを読む前段のキャッシュ（秒）
    'cache_ttl' => 600,

    // 片方のモールも取れなかったときの短いTTL（秒）。
    // 通常TTLで焼くと「取得できなかった」を「0件」として配り続けてしまう。
    'cache_ttl_on_failure' => 60,

    // スナップショットに入れる商品説明の上限文字数（行が膨らむのを防ぐ）
    'caption_limit' => 1000,

    // 出さないショップ
    'exclude' => [
        // ウェビック楽天市場店。2026-08-10 に掲載停止の要請を受けて承諾しているため出さない。
        // 楽天の商品検索APIに「店を除外する」パラメータは無いので、取得後に shopCode で落とす。
        'rakuten_shop_codes' => ['webike-rb'],

        // Yahoo!側のウェビック店は出店の有無・seller id を確認できていないため空。
        // 分かったら seller id（hits[].seller.sellerId）を足す。空のままでも動く。
        'yahoo_seller_ids' => [],
    ],

    // 品番で検索したページへのリンクだけ置く相手（価格は取らない）
    'link_only' => [
        // モノタロウ: 利用規約で価格の転載が禁止されているため、リンクのみ
        'monotaro' => 'https://www.monotaro.com/s/?q=',
        // モトカスタム店（カスタムジャパン）: 公式APIが無く、価格はJSで描画されるため取得しない。
        // 検索のパラメータ名は q（2026-12-09 に実地確認）
        'moto_custom' => 'https://moto.customjapan.net/search?q=',
    ],
];
