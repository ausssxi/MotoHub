<?php

declare(strict_types=1);

// eBay品番コレクターの設定。
//
// ★ 集めるのは「事実」だけ：品番（MPN）・ブランド・車種・年式・根拠になった出品の件数・取得日時。
//   出品者の写真・説明文・出品者ID・価格は保存しない（価格は表示するときに都度取りに行く）。
// ★ 品番・適合をAIに作らせない。APIの構造化項目（mpn / localizedAspects）と
//   既存の正規表現（PartsCodeExtractor）だけで取り出す。

return [

    /*
    |--------------------------------------------------------------------------
    | 本実行のゲート（ステップ0）
    |--------------------------------------------------------------------------
    |
    | ★ 既定は false。eBayの規約で「何を・どれだけの期間 保存してよいか」を
    |   一次情報で確認するまで、DBへの書き込み（--apply）と昇格を一切させない。
    |   確認が済んだら .env に EBAY_APPLY_ENABLED=true を置く。
    |   確認した日付と根拠URLを docs に残してから有効にすること。
    |
    */
    'apply_enabled' => env('EBAY_APPLY_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | 取得
    |--------------------------------------------------------------------------
    */

    // eBay US の「eBay Motors > Parts & Accessories > Motorcycle & Scooter Parts & Accessories」。
    // 検索を部品カテゴリに閉じ込めるために必ず付ける（車両本体やグッズを拾わないため）。
    //
    // ★ 2026-12-07 に 6028（Parts & Accessories）から 10063 に変更した。
    //   6028 は車の部品も含む親カテゴリで、車の部品が混ざっていた
    //   （実例：ホンダ S2000（車）のノックセンサー 30530-PCX-003 が「PCX」に当たって入りかけた）。
    //   10063 はバイク・スクーター専用なので、検索の段階で車の部品が落ちる。
    //
    // ★ このカテゴリは適合（fitment）に対応していない。compatibility_filter を付けると
    //   HTTP 400「There is no compatibility information found…」（errorId 12503）や
    //   「The category ID submitted does not support fitment.」（errorId 12506）が返る
    //   （2026-12-05 / 2026-12-06 に実際に確認。詳細は docs/ebay-check-compatibility-survey.md）。
    //   コレクターは400を受けたら適合を外して引き直し、
    //   そのカテゴリでは24時間ほど適合フィルタを付けないよう覚える。
    'category_id' => env('EBAY_CATEGORY_ID', '10063'),

    // 親カテゴリ（6028 Parts & Accessories）も引くか。
    //
    // ★ 出品者が車のカテゴリ（9886 Other Car & Truck Parts など）に間違えて出している
    //   バイクの純正部品を拾うための設定。拾った品番は「純正品番の形か」で判断するので、
    //   車の部品が混ざっても入らない（EbayPartSync の 3b）。
    //
    // ★ 既定は無効（空）。有効にすると呼び出し数が増える：
    //     1車種あたり +1検索 +parent_detail_limit 件の明細
    //     例）90車種・明細8件 → +810回／晩。
    //         いまの見積り（collect 2,070 + refresh 2,400 = 4,470）に足すと 5,280 で、
    //         daily_api_calls（4,500）も eBayの枠（5,000）も超える。
    //   有効にするなら、次のどれかと合わせること：
    //     a) models_per_night を 65 前後まで下げる（65×(4+28)=2,080 + 2,400 = 4,480）
    //     b) 特定の車種だけ手で回す（parts:ebay-sync --collect --models=... なら夜間の枠を使わない）
    //     c) refresh のまとめ取り（getItems）がeBayに承認されたら、refresh が 120回/日 まで
    //        下がるので余裕ができる
    //   効果は parts:ebay-category-compare（6028 と 10063 の比較）で測れる。
    'collect_parent_category' => env('EBAY_COLLECT_PARENT_CATEGORY', ''),

    // 「バイクの部品」と認める親カテゴリ。出品のカテゴリ（categoryIdPath）がこの下に
    // 無い出品は、社外品の品番の根拠にしない（純正品番の形のものは残す）。
    //
    // ★ 検索に使う category_id とは別に持つ。検索カテゴリを変えて件数を比べたい
    //   （parts:ebay-category-compare）ときに、判定の基準まで一緒に動いてしまうと
    //   「何件が車の部品だったのか」が測れなくなるため。
    // ★ 出品のカテゴリが分からない行は落とさない（判断できないものは消さない）。
    //   refresh が categoryIdPath を取ってきて埋め、その次の見直しで判断できるようになる。
    'motorcycle_category_id' => env('EBAY_MOTORCYCLE_CATEGORY_ID', '10063'),

    // 1車種あたりに見る出品の件数。多く見ても精度は上がらず、APIを余計に叩くだけなので控えめに。
    'search_limit' => 20,

    // 明細（mpn / localizedAspects）を取りに行く上限。検索結果のうち上位この件数だけ。
    'detail_limit' => 10,

    // 検索語に足す語（車種名のあと）。部品以外を減らす。
    'query_suffix' => 'parts',

    // 純正狙いの検索語。{maker}（Honda 等）と {model}（Monkey 125 等）を差し替える。
    //
    // ★ 「{maker} {model} parts」だけだと社外パーツが上位を占めて、純正品番が少なくなる。
    //   eBayでは純正を「OEM」「Genuine」と書くのが通例なので、その語で引いた分も見る。
    // ★ 1車種あたりの検索はここの数＋1回。明細（出品の詳細）は重複を除いてから取るので、
    //   増えるのは検索の回数だけ（1車種あたり+2回）。
    //   効果は parts:ebay-query-compare で比べられる（本番・dry-run）。
    'oem_query_templates' => [
        '{maker} OEM {model}',
        'Genuine {maker} {model}',
    ],

    /*
    |--------------------------------------------------------------------------
    | 判定
    |--------------------------------------------------------------------------
    */

    // 同じ「車種×品番」が、異なる出品この件数以上で出たら multi（1〜2件は single）。
    'multi_threshold' => 3,

    // このブランドの品番は「純正（oem）候補」として扱う。表記ゆれは小文字で比較する。
    'oem_brands' => ['suzuki', 'honda', 'yamaha', 'kawasaki'],

    /*
    |--------------------------------------------------------------------------
    | 取り込みの絞り込み（合っている可能性が高いものだけ入れる）
    |--------------------------------------------------------------------------
    |
    | ★ 方針は「少なくても正しいものだけを保存する」。
    |   迷ったら入れない。入れなかったものは次の収集でまた見に行くだけで害がない。
    |
    */

    // タイトルに「別の車種名・型式」がこの数以上並ぶ出品は、どの車種のものか決められないので捨てる
    // （「For CB400 CB750 CBR600 VFR750 …」のような、何にでも付くと謳う出品）
    'max_other_model_tokens' => 4,

    // メーカー名の表記ゆれ（Brand 欄がこのどれかを含めば、そのメーカーとみなす）
    'maker_brand_names' => [
        'honda' => ['honda', 'ホンダ'],
        'yamaha' => ['yamaha', 'ヤマハ'],
        'suzuki' => ['suzuki', 'スズキ'],
        'kawasaki' => ['kawasaki', 'カワサキ'],
    ],

    // 社外メーカー・ブランド。タイトルかBrandにこれが出てきたら社外に振る。
    // ★ 増やすのはここだけ。小文字で比較する
    'aftermarket_brands' => [
        // 日本の社外メーカー
        'takegawa', 'sp武川', '武川', 'kitaco', 'キタコ', 'daytona', 'デイトナ',
        'kijima', 'キジマ', 'yoshimura', 'ヨシムラ', 'moriwaki', 'モリワキ',
        'over racing', 'beet', 'ビート', 'morin', 'posh', 'hurricane', 'ハリケーン',
        'ntb', 'nankai', 'endurance', 'g-craft', 'gクラフト', 'shift up', 'シフトアップ',
        // 海外の社外・流通ブランド
        'parts unlimited', 'athena', 'ebc', 'k&n', 'vesrah', 'wiseco', 'prox', 'tourmax',
        'all balls', 'motion pro', 'dr.pulley', 'malossi', 'polini', 'naraku', 'stage6',
        'maple motorcycle parts', 'mc motoparts', 'kalana parts', 'kanala parts',
        'eddie moto', 'niche', 'caltric', 'rick\'s motorsport', 'psychic',
    ],

    /*
    | 純正品番の形。メーカーごとに決まった形があるので、
    |   ・その車種のメーカーの形に合うか（純正の判定）
    |   ・別のメーカーだけが使う形になっていないか（取り違いの検出）
    | の2つに使う。
    |
    | ★ 5桁-5桁（13370-31010）や 5桁-4桁 は複数メーカーが使うので、
    |   「このメーカーだけ」の判定には使わない（unique を false にしている）。
    */
    'oem_number_formats' => [
        // ホンダ 45107-MA3-006 / 77300-GT0-M00
        ['makers' => ['honda'], 'unique' => true, 'pattern' => '/^\d{5}-[A-Z0-9]{3}-[A-Z0-9]{3,4}$/i'],
        // ヤマハ 1WD-WF01A-00 / 2RD-83540-20-00 / 1AA-83330-K9-00 / BS8-E1603-00 / B7B-...
        // ★ 先頭3文字は数字始まり（1WD）だけでなく英字始まり（BS8 / B7B）もある
        //   （2026-12-06 の本番データで確認）
        ['makers' => ['yamaha'], 'unique' => true, 'pattern' => '/^[0-9A-Z]{3}(-[A-Z0-9]{4,5})(-[A-Z0-9]{2}){1,2}$/i'],
        // スズキ 13370-31010 / 47111-31200-762、ヤマハ 93399-99932 / 93399-999Y3 など
        // ★ 後ろ5桁に英字が混ざるものもある（複数メーカーが使う形）
        ['makers' => ['suzuki', 'yamaha', 'kawasaki'], 'unique' => false, 'pattern' => '/^\d{5}-[0-9A-Z]{4,5}(-\d{3})?$/i'],
        // カワサキ 11060-1234 など（複数メーカーが使う）
        ['makers' => ['kawasaki', 'suzuki', 'yamaha'], 'unique' => false, 'pattern' => '/^\d{5}-\d{4}$/'],
    ],

    /*
    |--------------------------------------------------------------------------
    | 表示（eBay API License Agreement 8.1）
    |--------------------------------------------------------------------------
    |
    | 8.1(c)：出品情報は eBay サイトより6時間以上古くしてはいけない。
    |   checked_at がこの時間より古い出品は画面に出さない（refresh が追いつくまで非表示）。
    | 8.1(b)(1)：公開されなくなった eBay Content は削除する。
    |   → 根拠の出品が0件になった品番は行ごと消す（parts:ebay-sync --refresh）。
    | 8.1(d)：平均販売価格などの統計は事前許可が必要。
    |   → 価格は「その出品の価格」を出すだけ。平均・最安・相場は出さない。
    |
    */
    'display_max_age_hours' => env('EBAY_DISPLAY_MAX_AGE_HOURS', 6),

    // 1つの品番について、画面に出す出品の数（代表のみ。並べすぎない）
    'display_sources_per_part' => 1,

    // 1車種のページに出す品番の数
    'display_parts_per_model' => 12,

    /*
    |--------------------------------------------------------------------------
    | 自動同期（parts:ebay-sync）
    |--------------------------------------------------------------------------
    */
    /*
    | 1日の呼び出し数の見積り（eBayのProduction既定枠は5,000回/日）
    |
    |   collect … 90車種 ×（検索3 + 明細20）≒ 2,070回／晩
    |              ★ 検索が1回から3回に増えた（純正狙いの OEM / Genuine を足したぶん）。
    |                refresh（2,400回）を足して 4,470回 で、下の daily_api_calls（4,500）に収まるよう
    |                1晩の車種数を100→90に下げている。明細は重複を除いてから取るので増えない。
    |   refresh … 1出品につき1日4回（6時間ごと）確認する
    |               ・1件ずつ（いまのキーセット）: 600件 × 4回 = 2,400回／日
    |               ・まとめ取り（getItems・20件/回）: 600 ÷ 20 × 4回 = 120回／日
    |   合計 ≒ 4,350回／日（上限 4,500・eBayの枠 5,000 に収まる）
    |
    | ★ まとめ取り（getItems）は 2026-12-05 時点のキーセットでは 403 Access denied だった。
    |   使えるときは自動でまとめ取り、使えないときは自動で1件ずつに落ちる。
    |   eBayの承認が下りたら EBAY_REFRESH_LIMIT を上げてよい（2,000なら呼び出しは400回／日）。
    |
    | ★ 表示を保てる出品数は refresh の能力で決まる＝ refresh_limit がそのまま上限。
    */
    'sync' => [
        // 1晩に回す車種数（アクセスの多い順 → 長く見ていない順）
        // ★ 純正狙いの検索を足して1車種あたり+2回になったぶん、100→90に下げた（上の見積りを参照）
        'models_per_night' => env('EBAY_MODELS_PER_NIGHT', 90),

        // 1車種あたり、検索で見る出品の件数と、明細を取りに行く件数
        'search_limit' => env('EBAY_SYNC_SEARCH_LIMIT', 50),
        'detail_limit' => env('EBAY_SYNC_DETAIL_LIMIT', 20),

        // 1日のAPI呼び出し上限。超えたらその日は止めて翌日に回す
        'daily_api_calls' => env('EBAY_DAILY_API_CALLS', 4500),

        // 親カテゴリ（collect_parent_category）から明細を取りに行く件数。
        // 0 なら親カテゴリは引かない（既定）。上の collect_parent_category の見積りを参照。
        'parent_detail_limit' => env('EBAY_PARENT_DETAIL_LIMIT', 0),

        // 1回の refresh で見直す出品の上限（＝常時表示できる出品数の上限）
        // まとめ取りが使えるようになったら、ここを増やしてよい
        'refresh_limit' => env('EBAY_REFRESH_LIMIT', 600),
    ],

];
