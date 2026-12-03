{{--
    クラシック（単気筒ネオクラ・SR400 など）の側面図。MotoHubの自作線画。
    ★ 分解図・写真のトレース、ロゴは使っていない。色は currentColor と白（背景色）のみ。
    ★ viewBox 360x200。ホットスポットの座標は config/bike_silhouettes.php の 'classic' と対応。

    作りの方針：
      - タンク・シート・ヘッドライトは塗りつぶして「重さ」を出す
      - エンジンは縦型シリンダー＋横フィン、マフラーは後方へ伸びる
      - ホイールは太いタイヤ＋細いスポーク、前後にフェンダー
      - 要素どうしを重ねない（重ねると黒い塊になって読めなくなる）
--}}
<svg viewBox="0 0 360 200" fill="none" xmlns="http://www.w3.org/2000/svg"
     class="{{ $attributes->get('class', 'h-full w-full') }}" aria-hidden="true" focusable="false"
     stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">

    {{-- ───── ホイール（太いタイヤ＋細いスポーク） ───── --}}
    @foreach([[100, 140], [272, 140]] as [$cx, $cy])
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="34" stroke-width="6"></circle>
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="23" stroke-width="2"></circle>
        <g stroke-width="1.1" opacity="0.8">
            @foreach([0, 22.5, 45, 67.5, 90, 112.5, 135, 157.5] as $deg)
                <line x1="{{ $cx }}" y1="{{ $cy - 23 }}" x2="{{ $cx }}" y2="{{ $cy + 23 }}"
                      transform="rotate({{ $deg }} {{ $cx }} {{ $cy }})"></line>
            @endforeach
        </g>
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="5" fill="currentColor" stroke="none"></circle>
    @endforeach

    {{-- ───── フェンダー（タイヤに沿う細いアーチ） ───── --}}
    <path d="M70 128a34 34 0 0 1 54-20" stroke-width="5"></path>
    <path d="M242 128a34 34 0 0 1 54-20" stroke-width="5"></path>

    {{-- ───── フレーム ───── --}}
    <g stroke-width="5">
        <path d="M100 140l38-34"></path>   {{-- リアサス --}}
        <path d="M138 106h88"></path>      {{-- トップチューブ --}}
        <path d="M224 110l-32 16"></path>  {{-- ダウンチューブ --}}
        <path d="M100 140h56"></path>      {{-- スイングアーム（チェーンライン） --}}
    </g>

    {{-- ───── エンジン（縦型シリンダー＋フィン） ───── --}}
    <path d="M158 116h40v32h-40z" stroke-width="4"></path>
    <path d="M166 116V86h24v30" stroke-width="4"></path>
    <g stroke-width="2.4" opacity="0.9">
        <path d="M168 92h20M168 99h20M168 106h20"></path>
    </g>

    {{-- ───── 排気管＋マフラー（後方へ伸びる） ───── --}}
    <path d="M192 118c8 10 8 20-2 26l-38 10" stroke-width="4"></path>
    <path d="M152 154l-48 4 1 8 48-4z" fill="currentColor" stroke="currentColor" stroke-width="2" opacity="0.9"></path>
    <path d="M148 158l-40 3" stroke="#fff" stroke-width="1.6" opacity="0.85"></path>

    {{-- ───── サイドカバー（電装まわり。シートとエンジンの間） ───── --}}
    <path d="M128 110h28l6 12h-34z" fill="currentColor" stroke="currentColor" stroke-width="2" opacity="0.85"></path>

    {{-- ───── ティアドロップ・タンク（塗り。シートとは離す） ───── --}}
    <path d="M190 104c6-13 24-18 38-13 8 3 10 10 4 14-12 7-31 8-40 4-2-1-3-3-2-5z"
          fill="currentColor" stroke="currentColor" stroke-width="3"></path>

    {{-- ───── シート（塗り。後ろ下がりの段付き） ───── --}}
    <path d="M138 96h38v8h-36c-4 0-7-2-7-4s3-4 5-4z" fill="currentColor" stroke="currentColor" stroke-width="3"></path>
    <path d="M134 104h42" stroke="#fff" stroke-width="1.4" opacity="0.7"></path>

    {{-- ───── フロントフォーク・ハンドル ───── --}}
    <g stroke-width="5">
        <path d="M228 104l44 36"></path>
        <path d="M234 100l42 34" opacity="0.55"></path>
        <path d="M240 90l-8-16"></path>
        <path d="M216 72h32"></path>
    </g>

    {{-- ───── 丸いヘッドライト ───── --}}
    <circle cx="254" cy="86" r="11" fill="currentColor" stroke="currentColor" stroke-width="3"></circle>
    <circle cx="251" cy="83" r="3.2" fill="#fff" stroke="none" opacity="0.9"></circle>
</svg>
