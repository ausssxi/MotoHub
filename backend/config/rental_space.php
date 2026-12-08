<?php

declare(strict_types=1);

// レンタルスペース（レンタルボックス・トランクルーム）の提携サービス（レントラックス）。
// ライダーズマップのレンタルガレージレイヤーと、レンタルガレージのエリア別一覧ページに
// 「マップの横の案内」として1つの枠でまとめて出す。
//
// ★ ピンではなく案内枠として出す理由：
//   自前のピン（rental_garages）には、この2社の拠点が1件も入っていない。
//   拠点データを相手サイトから集めることはしないので、今後も入らない前提で作る。
//
// ★ 並び順はこの配列の順番そのまま。順番を変えたいときはここを並べ替える。
//
// ★ リンクURLは .env に置く。未設定のサービスは画面に出さない（空のカードを出さない）。
//     RENTAL_SPACEPLUS_URL / RENTAL_HELLOSTORAGE_URL
//   2社とも未設定なら、枠ごと出ない（buyback と同じ作法）。
//
// ★ 表示計測用の画像（1×1）も .env に置く。設定されていればリンクの近くに出す。
//     RENTAL_SPACEPLUS_IMP_URL / RENTAL_HELLOSTORAGE_IMP_URL
//   未設定なら出さない。リンクURLだけ・計測URLだけ、どちらでも動く。
//
// ★ note（1行の特徴）に書いてよいのは、広告主の公式に書いてある事実だけ。
//   料金・拠点数・室数などの数字は入れない（変わるため）。
//   公式の記載が確認できていないサービスは空のままにする＝名前とボタンだけ出る。
//
// ★ リンクは rel="nofollow sponsored noopener"、見出しに PR 表記を出す
//   （rental_garage/partials/space_services）。
//
// ★ 成果地点と報酬は社内の情報。画面には出さないのでコメントで持つ：
//     スペースプラス   … レントラックス（成果地点・報酬は未記入）
//     ハローストレージ … レントラックス（成果地点・報酬は未記入）

return [

    'services' => [

        [
            'key' => 'spaceplus',
            'name' => 'スペースプラス',
            'url' => env('RENTAL_SPACEPLUS_URL'),
            'imp_url' => env('RENTAL_SPACEPLUS_IMP_URL'),
            // 出典: https://www.spaceplus.jp/（2026-12-07 に取得して確認。robots.txt は 404 ＝ Disallow の指定なし）
            //   「スペースプラスのレンタルスペースには、大きく分けて
            //     トランクルーム（屋内型）とコンテナトランク（屋外型）の2種類があります」
            //   「コンテナトランク（屋外型）／・24時間利用可能 ・バイク収納可能」
            //   （運営は株式会社ランドピア。拠点数は公式に数字で書かれているが、変わるので入れない）
            'note' => '屋外型のコンテナトランクはバイク収納可能・24時間利用可能。屋内型のトランクルームもある。',
        ],

        [
            'key' => 'hellostorage',
            'name' => 'ハローストレージ',
            'url' => env('RENTAL_HELLOSTORAGE_URL'),
            'imp_url' => env('RENTAL_HELLOSTORAGE_IMP_URL'),
            // 出典の確認を試みた先: https://www.hello-storage.com/lineup/（2026-12-07）。
            //   本文が JavaScript で描画されるページで、HTML からは文言が読めなかった
            //   （ヘッドレスブラウザでのレンダリングはしない。/api/ も叩かない）。
            //   robots.txt は /hello-contena/ /hello-storage/ /hello-trunk/ を Disallow。
            //   meta description にある掲載件数は数字なので使わない。
            // → 文言は空のまま（名前とボタンだけ出る）。公式の記載を人が確認できたら1行入れる。
            'note' => '',
        ],

    ],

];
