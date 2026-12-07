<?php

declare(strict_types=1);

// バイク買取の提携サービス（/sell に1つの枠でまとめて出す）。
//
// ★ 並び順はこの配列の順番そのまま。順番を変えたいときはここを並べ替える。
//
// ★ リンクURLは .env に置く。未設定のサービスは画面に出さない（空のカードを出さない）。
//     BUYBACK_MUSCLE_URL / BUYBACK_PASSION_URL / BUYBACK_BIKEONE_URL /
//     BUYBACK_BIKEBOON_URL / BUYBACK_GOODSPEED_URL
//   バイクワン・バイクBOON（A8）は、もともと画面に直接書いてあったURLを既定値にしてあるので、
//   .env に入れなくても今までどおり出る。差し替えたいときだけ .env を使う。
//
// ★ 表示計測用の画像（1×1）も .env に置く。設定されていればリンクの近くに出す。
//     BUYBACK_MUSCLE_IMP_URL / BUYBACK_PASSION_IMP_URL / BUYBACK_BIKEONE_IMP_URL /
//     BUYBACK_BIKEBOON_IMP_URL / BUYBACK_GOODSPEED_IMP_URL
//   未設定なら出さない。リンクURLだけ・計測URLだけ、どちらでも動く。
//
// ★ note（1行の特徴）に書いてよいのは、広告主の公式に書いてある事実だけ。
//   査定額・「高く売れる」などの数字や効果は書かない（こちらで作らない）。
//   公式の記載が確認できていないサービスは空のままにする＝名前とボタンだけ出る。
//
// ★ 成果地点と報酬は社内の情報。画面には出さないのでコメントで持つ：
//     マッスル         … 成約 7,040円（レントラックス）
//     バイクパッション … 申込 6,160円（レントラックス）
//     グッドスピード   … 成約 6,160円（レントラックス）
//     バイクワン / バイクBOON … A8
//
// ★ リンクは rel="nofollow sponsored noopener"、見出しに PR 表記を出す（partials/buyback_services）。

return [

    'services' => [

        [
            'key' => 'muscle',
            'name' => 'マッスル',
            'url' => env('BUYBACK_MUSCLE_URL'),
            'imp_url' => env('BUYBACK_MUSCLE_IMP_URL'),
            // 出典: https://kaitori-muscle.com/（2026-12-07 に確認。robots.txt は /ap/ /cp/ /customer/ /test/ のみ Disallow）
            //   「電話番号の登録なしに専用ページ上で各買取業者の査定額を比較できます」
            //   「出張査定を依頼するかはユーザーさんの任意です」
            'note' => '電話番号の登録なしで各社の査定額を比較。出張査定の依頼は任意。',
        ],

        [
            'key' => 'passion',
            'name' => 'バイクパッション',
            'url' => env('BUYBACK_PASSION_URL'),
            'imp_url' => env('BUYBACK_PASSION_IMP_URL'),
            // 出典: https://www.bike-passion.net/（2026-12-07 に内田が公式で確認）
            //   「北海道を除く日本全国でオートバイの出張買取査定に対応」
            // ★ このサイトはこちらからの取得が 403 で弾かれる（robots.txt は /api/* のみ Disallow）。
            //   UAを偽装して取りに行くことはしないので、文言の確認は人が行う。
            'note' => '北海道を除く全国で出張査定に対応。',
        ],

        [
            'key' => 'bikeone',
            'name' => 'バイクワン',
            // もともと pages/sell.blade.php に直接書いてあったA8のURL
            'url' => env('BUYBACK_BIKEONE_URL', 'https://px.a8.net/svt/ejp?a8mat=4AX6CG+5PEKHE+1BFI+61RIA'),
            'imp_url' => env('BUYBACK_BIKEONE_IMP_URL', 'https://www18.a8.net/0.gif?a8mat=4AX6CG+5PEKHE+1BFI+61RIA'),
            // もとの画面にあった文言をそのまま使う
            'note' => 'カスタム車・改造車もOK',
        ],

        [
            'key' => 'bikeboon',
            'name' => 'バイクBOON',
            'url' => env('BUYBACK_BIKEBOON_URL', 'https://px.a8.net/svt/ejp?a8mat=4AX6CG+5QLFOY+1T3W+62ENM'),
            'imp_url' => env('BUYBACK_BIKEBOON_IMP_URL', 'https://www18.a8.net/0.gif?a8mat=4AX6CG+5QLFOY+1T3W+62ENM'),
            'note' => '旧車・ハーレー・大型車に強い',
        ],

        [
            'key' => 'goodspeed',
            'name' => 'グッドスピード',
            'url' => env('BUYBACK_GOODSPEED_URL'),
            'imp_url' => env('BUYBACK_GOODSPEED_IMP_URL'),
            // 内田が確認した事実
            'note' => '出張買取は東海・兵庫・福岡。他地域はWeb査定。',
        ],

    ],

];
