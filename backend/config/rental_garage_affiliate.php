<?php

declare(strict_types=1);

// レンタルガレージの送客先の差し替え（operator単位）。
//
// ★ DBは事実のまま。rental_garages.website_url には素の拠点ページURLを保存しておき、
//   送客（/go/rental-garage/{id} の302先）だけをここで差し替える。
//   契約が終わったら .env を空にするだけで素のURLに戻る（データ修正は不要）。
//
// ★ キーは rental_garages.operator の値そのまま。設定が無い事業者
//   （加瀬倉庫・イナバボックス・ストレージ王）は今までどおり website_url へ飛ぶ。
//
// ★ 優先順位（App\Support\RentalGarageAffiliate）:
//     1. deep_link … {url} に拠点ページURLを入れて飛ばす（拠点ページに着地できる場合）
//     2. url       … 一般LP（ディープリンクが使えない場合）
//     3. どちらも未設定 → website_url（素のURL）
//   ★ deep_link の {url} は rawurlencode して埋める。テンプレートに {url} が
//     含まれていなければ、そのURLをそのまま使う（クエリ形式が違うASPでも置ける）。
//
// ★ bot には差し替えを適用しない（素の website_url へ）。
//   成果にならないクリックをASPへ送らないため。判定は BotDetector（記録と同じ）。
//
// ★ 画面側の作法（rental_garage/show.blade.php）:
//   差し替えが効く事業者のページだけ、PR表記と「報酬を受け取ることがあります」の一文を出し、
//   リンクを rel="nofollow sponsored noopener" にする。表示計測の1×1画像は詳細ページのみ
//   （地図のポップアップには出さない。表示回数が実態より跳ねるため）。
//
// ★ 成果地点と報酬は社内の情報。画面には出さないのでコメントで持つ：
//     スペースプラス … レントラックス（成果地点・報酬は未記入）

return [

    'operators' => [

        'スペースプラス' => [
            // 拠点ページへ着地できるディープリンク。可否は内田が確認中。
            // 例: 'https://.../click?...&url={url}' のように {url} を含める。
            'deep_link' => env('RENTAL_SPACEPLUS_DEEP_URL'),
            // ディープリンクが使えないときの一般LP（買取枠と同じ .env キーを共用）。
            'url' => env('RENTAL_SPACEPLUS_URL'),
            // 表示計測用の1×1画像（詳細ページのみ）。
            'imp_url' => env('RENTAL_SPACEPLUS_IMP_URL'),
        ],

    ],

];
