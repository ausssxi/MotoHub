<?php

declare(strict_types=1);

// バイク買取の提携サービス（/sell に1つの枠でまとめて出す）。
//
// ★ 並び順はこの配列の順番そのまま。順番を変えたいときはここを並べ替える。
//
// ★ tier で見せ方を変える（画面の作りは partials/buyback_services）：
//     'primary' … 上位。1社ずつ大きいカードで出す
//     'list'    … それ以外。コンパクトな行で並べる
//   tier を省略した社は 'list' 扱い。上位に出す社を入れ替えたいときは、この値だけを直す
//   （ビューには社名も順番も直書きしない）。
//
// ★ 社を増やすときはこの配列に1件足すだけ（env に URL が入るまで画面には出ない）。
//   申請中: バイク館 / CTN一括査定 / KATIX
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
//     バイク王(1133) / バイクランド(1519) / オフバイクル(6372) /
//     モトメガネ買取(11737) / バイクエース(13950) … レントラックス（成果地点・報酬は未記入）
//
// ★ リンクは rel="nofollow sponsored noopener"、見出しに PR 表記を出す（partials/buyback_services）。

return [

    'services' => [

        // ───────── 上位（大きいカード）─────────

        [
            'key' => 'bikeou',
            'name' => 'バイク王',
            'tier' => 'primary',
            'url' => env('BUYBACK_BIKEOU_URL'),
            'imp_url' => env('BUYBACK_BIKEOU_IMP_URL'),
            // 出典: https://www.8190.jp/stepup/selling/（2026-12-08 取得。robots.txt は Disallow 空）
            //   「全国のご自宅へ無料でバイク買取にお伺いします」
            //   「無料の出張買取は最短で当日にお伺いすることが可能です」
            'note' => '全国どこでも無料で出張買取。最短で当日の訪問にも対応。',
        ],

        [
            'key' => 'bikeland',
            'name' => 'バイクランド',
            'tier' => 'primary',
            'url' => env('BUYBACK_BIKELAND_URL'),
            'imp_url' => env('BUYBACK_BIKELAND_IMP_URL'),
            // ★ 公式サイトに到達できていない（bikeland.co.jp は名前解決せず、検索で出てくる
            //   bikeland.opal.ne.jp は「公式サイトはこちら」と書いてある第三者のLP）。
            //   他社の紹介ページを出典に文言を作らない方針なので空のままにする。
            //   公式URLが分かったら、そこの記載を確認して1行入れる。
            'note' => '',
        ],

        [
            'key' => 'offbicycle',
            'name' => 'オフバイクル',
            'tier' => 'primary',
            'url' => env('BUYBACK_OFFBICYCLE_URL'),
            'imp_url' => env('BUYBACK_OFFBICYCLE_IMP_URL'),
            // ★ note は空のまま（内田の指示・2026-12-08）。
            //   レントラックス上の広告主は「株式会社ラフトジャパン」。
            //   こちらが読んだ https://www.offbikecrew.co.jp/ はフッターが
            //   「Copyright © 2022 株式会社ラフトジャパン」で会社名は一致していたが、
            //   送客先URLが同じサービスを指すかは内田が確認中。URLが確定するまで文言は入れない
            //   （別サービスの事実を書いてしまう事故を避ける）。
            //   確定したら、そのリンク先の記載を確認して1行入れる。
            //   参考（offbikecrew.co.jp の記載。採用するかは URL 確定後に判断）:
            //     「バイク買取」「レンタルバイク」「丁寧に無料査定させていただきます」
            //     所在地: 神奈川県横浜市戸塚区矢部町74
            'note' => '',
        ],

        // ───────── 一覧（コンパクトな行）─────────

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

        [
            'key' => 'motomegane',
            'name' => 'モトメガネ買取',
            'url' => env('BUYBACK_MOTOMEGANE_URL'),
            'imp_url' => env('BUYBACK_MOTOMEGANE_IMP_URL'),
            // 出典: https://kaitori.motomegane.com/（2026-12-08 取得。robots.txt は無い＝指定なし）
            //   「写真だけで全国の買取店の査定がわかる！」「面倒な営業電話なし」
            //   「買取会社が競い合い、査定額が上がります」＝オークション形式
            //   ※「全国50社」は数字なので入れない。
            'note' => '写真を登録すると買取店が入札するオークション形式。営業電話はなし。',
        ],

        [
            'key' => 'bikeace',
            'name' => 'バイクエース',
            'url' => env('BUYBACK_BIKEACE_URL'),
            'imp_url' => env('BUYBACK_BIKEACE_IMP_URL'),
            // 出典: https://www.bike-ace.com/（2026-12-08 取得。robots.txt は無い＝指定なし）
            //   「事故車・不動車もお任せ！」「オンライン査定 事前に査定金額をご案内」「出張買取予約」
            //   ※「高価格」「満額」は宣伝文句なので入れない。
            'note' => 'オンライン査定で事前に金額を案内。出張買取に対応し、事故車・不動車も扱う。',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | バイクウェア・用品の宅配買取（本体の買取とは別枠）
    |--------------------------------------------------------------------------
    | /sell の買取一覧とは別の小さい枠で出す（partials/wear_buyback）。
    | 「バイク本体とは別に、ウェアや用品も売れる」という位置づけ。
    | URL が未設定なら枠ごと出さない。
    */
    'wear' => [
        'key' => 'stst',
        'name' => 'STST（ストスト）',
        'url' => env('BUYBACK_STST_URL'),
        'imp_url' => env('BUYBACK_STST_IMP_URL'),
        // 出典: https://www.stst-used.jp/bikewear/（2026-12-08 取得。robots.txt は /wp-admin/ のみ Disallow）
        //   「無料査定」「送料無料 キャンセル料無料」「振込手数料無料」
        //   「お送り頂きました商品点数に関わらず、査定料は一切かかりません」
        //   ※ 買取実績の金額・「どこよりも高く」は数字／宣伝文句なので入れない。
        'note' => 'ウェアやヘルメットの宅配買取。査定料・送料・キャンセル料・振込手数料はかからない。',
    ],

];
