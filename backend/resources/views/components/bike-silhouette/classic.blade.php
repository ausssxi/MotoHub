{{--
    クラシック（単気筒ネオクラ・SR400 など）の側面図。MotoHubの自作線画。
    ★ 分解図・写真のトレース、ロゴは使っていない。色は currentColor と白（背景色）のみ。
    ★ viewBox 360x200。ホットスポットの座標は config/bike_silhouettes.php の 'classic' と対応。

    組み立ての順番（重なりの前後が意味を持つので変えないこと）:
      ホイール → フェンダー → フレーム → エキパイ → クランクケース（濃いグレー）
      → フィン付きシリンダー（前傾・上端はタンクの下へ）→ タンク → シート
--}}
<svg viewBox="0 0 360 200" fill="none" xmlns="http://www.w3.org/2000/svg"
     class="{{ $attributes->get('class', 'h-full w-full') }}" aria-hidden="true" focusable="false"
     stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">

    {{-- ───── ホイール（スポーク） ───── --}}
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

    {{-- ───── フェンダー ───── --}}
    <path d="M70 128a34 34 0 0 1 54-20" stroke-width="5"></path>
    <path d="M242 128a34 34 0 0 1 54-20" stroke-width="5"></path>

    {{-- ───── フレーム ───── --}}
    <g stroke-width="5">
        <path d="M100 140l36-34"></path>   {{-- リアサス --}}
        <path d="M136 106h92"></path>      {{-- トップチューブ --}}
        <path d="M226 110l-26 14"></path>  {{-- ダウンチューブ --}}
        <path d="M100 140h54"></path>      {{-- スイングアーム（チェーンライン） --}}
    </g>

    {{-- ───── エキパイ（シリンダー前から出て、エンジン下を通って後ろへ） ───── --}}
    <path d="M200 112c12 6 14 20 4 28-8 6-22 10-52 14" stroke-width="4"></path>

    {{-- ───── マフラー（後方へ。メッキのハイライト入り） ───── --}}
    <path d="M152 152l-56 6 1 9 56-6z" fill="currentColor" stroke="currentColor" stroke-width="2" opacity="0.9"></path>
    <path d="M148 157l-48 5" stroke="#fff" stroke-width="1.6" opacity="0.85"></path>

    {{-- ───── クランクケース（濃いグレーで塗る） ───── --}}
    <path d="M152 120h46v30a4 4 0 0 1-4 4h-38a4 4 0 0 1-4-4z"
          fill="currentColor" fill-opacity="0.6" stroke="currentColor" stroke-width="4"></path>

    {{-- ───── フィン付きシリンダー（少し前傾。上端だけタンクの下に隠れる） ───── --}}
    <path d="M162 126l5-30h27l-5 30z" fill="#fff" stroke="currentColor" stroke-width="4"></path>
    <g stroke-width="2.6" opacity="0.95">
        <path d="M164 120h27M166 112h27M168 104h26"></path>
    </g>

    {{-- ───── ティアドロップ・タンク（シリンダーの上にのせる。上端を少しかぶせる） ───── --}}
    <path d="M176 100c8-16 30-22 48-15 9 4 11 12 4 16-14 8-38 9-50 5-3-1-3-4-2-6z"
          fill="currentColor" stroke="currentColor" stroke-width="3"></path>

    {{-- ───── シート（タンクの後ろにくっつける） ───── --}}
    <path d="M132 96h44v10h-42c-4 0-7-2-7-5s3-5 5-5z" fill="currentColor" stroke="currentColor" stroke-width="3"></path>
    <path d="M130 106h46" stroke="#fff" stroke-width="1.4" opacity="0.7"></path>

    {{-- ───── サイドカバー（電装） ───── --}}
    <path d="M120 110h26l6 12h-32z" fill="currentColor" fill-opacity="0.6" stroke="currentColor" stroke-width="2"></path>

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
