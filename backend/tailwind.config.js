import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        // vendor のビュー（ページネーション）。Laravel 既定の tailwind ページャを使っており
        // （bootstrap 上書きなし・各 ->links() は既定ビュー）、ここが無いとページャの
        // flex / space-x / rounded などが抜ける。simple 版も含めて明示登録する。
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/tailwind.blade.php',
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/simple-tailwind.blade.php',
        // ★ storage/framework/views（コンパイル済み Blade キャッシュ）は content に入れない。
        //   デプロイ時にキャッシュが温まっている/消えているでビルド対象が変わり、生成 CSS が
        //   142KB↔155KB と揺れていた（温かいと古い blade 版の死にクラスまで混ざる）。
        //   コンパイル済みビューは下の resources/views/**/*.blade.php が元ソースなので、
        //   source を走査すれば同じ（かそれ以上の）クラスを決定的に拾える。実測で
        //   storage 有無のビルドはバイト一致（134,442B）を確認済み。
        './resources/views/**/*.blade.php',
        './public/js/**/*.js',    // ★ 追加：publicディレクトリのJSファイル
        './resources/js/**/*.js', // ★ 追加：resourcesディレクトリのJSファイル（念のため）
        './app/Services/**/*.php', // ★追加: サービス内のクラスも抽出する
        './config/bike.php',
    ],

    safelist: [
        'z-[9999]', 
        'z-[9998]',

        // LINEカラー (以前追加したもの)
        'bg-line-green',
        'bg-line-green-hover',
        
        // グラデーション関連
        // Tailwindは from-xxx to-xxx を個別のクラスとして扱うため、1つずつ記述します
        'from-blue-500',
        'from-blue-600',
        'to-indigo-600',
        'to-indigo-700',

        // パーツ比較ページ (JS template literal内で使用)
        'bg-amber-500',
        'bg-amber-600',
        'hover:bg-amber-600',
        'bg-blue-500',
        'bg-blue-600',
        'hover:bg-blue-600',
    ],

    theme: {
        extend: {
            fontFamily: {
                sans: ['Figtree', ...defaultTheme.fontFamily.sans],

                // 新UI（4本柱）のタイポグラフィ。
                // ★ 既定の sans は変えない：変えると全ページの本文フォントが動くため、
                //   新UIの適用範囲（ヘッダー／下部ナビ／フッター／トップ／その他／ストア／ゲーム紹介）
                //   だけが font-body / font-display / font-numeric を明示的に使う。
                display: ['"Zen Kaku Gothic New"', ...defaultTheme.fontFamily.sans],   // 見出し 700/900
                body: ['"Noto Sans JP"', ...defaultTheme.fontFamily.sans],             // 本文 400/500/700
                numeric: ['"Space Grotesk"', ...defaultTheme.fontFamily.sans],         // 数字 700
            },
            colors: {
                'line-green': '#06C755',
                'line-green-hover': '#05b34c',

                // 新UI（4本柱）のカラートークン。
                // DEFAULT 以外の段階は設計リファレンス（docs/new-ui-design-ref/）で
                // 実際に使われている濃淡のみを定義している（任意の hex をテンプレートに置かないため）。
                ink: {
                    DEFAULT: '#141210',  // ヘッダー・濃い面
                    800: '#24201C',      // 濃い面の上のカード
                    700: '#2A2622',      // 濃い面の上のチップ
                    600: '#3A3632',      // 濃い面の上のプレースホルダ枠
                    500: '#4A453F',      // 濃い面の上の点線枠
                },
                // ★ base には DEFAULT を置かないこと。
                //   置くと Tailwind 既定のフォントサイズ `text-base`（font-size:1rem）と
                //   色の `text-base`（color）が同名で両方出力され、`text-xs text-base` のような
                //   組み合わせでフォントサイズが壊れる／文字色が意図せずクリームになる。
                //   背景・文字色ともに段階付きの base-100 を使う。
                base: {
                    100: '#F4F2EE',      // 背景・濃い面の上の文字
                    200: '#E7E3DC',      // 画像プレースホルダ
                    300: '#D6D0C6',      // 淡い枠線
                    400: '#B9B2A6',      // 点線枠（COMING SOON）
                },
                accent: {
                    DEFAULT: '#F26A1B',  // オレンジ：塗り・濃い背景の上の文字
                    text: '#B23C0A',     // 白・ベージュ背景の上のオレンジ文字（コントラスト確保）
                },
                line: '#E2DDD4',         // 枠線
                muted: {
                    DEFAULT: '#57524A',  // 補足文字（淡い背景の上）
                    300: '#C9C3B9',      // 補足文字（濃い背景の上）
                    400: '#A39C91',      // 補足文字（濃い背景の上・さらに弱く）
                },
            },
        },
    },

    plugins: [forms],
};
