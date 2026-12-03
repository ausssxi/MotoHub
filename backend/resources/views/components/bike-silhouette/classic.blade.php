{{--
    クラシック（単気筒ネオクラ・SR400 など）の側面図。MotoHubの自作線画。
    ★ 分解図・写真のトレース、ロゴは使っていない。色は currentColor のみ。
    ★ viewBox 360x200。座標は config/bike_silhouettes.php の 'classic' と対応。
--}}
<svg viewBox="0 0 360 200" fill="none" xmlns="http://www.w3.org/2000/svg"
     class="{{ $attributes->get('class', 'h-full w-full') }}" aria-hidden="true" focusable="false"
     stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">

    {{-- ホイール（前後とも大径＝クラシック） --}}
    <g stroke-width="4">
        <circle cx="90" cy="140" r="34"></circle>
        <circle cx="280" cy="140" r="34"></circle>
    </g>
    <g stroke-width="1.5" opacity="0.45">
        <path d="M90 106v68M56 140h68M66 116l48 48M114 116l-48 48"></path>
        <path d="M280 106v68M246 140h68M256 116l48 48M304 116l-48 48"></path>
    </g>
    <g stroke-width="3">
        <circle cx="90" cy="140" r="8"></circle>
        <circle cx="280" cy="140" r="8"></circle>
    </g>

    {{-- フレーム（セミダブルクレードル） --}}
    <g stroke-width="4">
        <path d="M90 140l32-34"></path>
        <path d="M122 106h110"></path>
        <path d="M228 110l-42 12"></path>
        <path d="M90 140h62"></path>
    </g>

    {{-- ティアドロップ・タンク --}}
    <path d="M180 104c8-13 28-16 44-10 8 3 9 10 2 13-13 7-36 7-45 2-2-1-2-4-1-5z" stroke-width="4"></path>

    {{-- フラットシート --}}
    <path d="M118 98h58v9h-56c-4 0-7-2-7-4.5s3-4.5 5-4.5z" stroke-width="4"></path>

    {{-- 単気筒エンジン（縦フィン） --}}
    <path d="M154 120h40v32h-40z" stroke-width="4"></path>
    <path d="M162 120v-14h22v14" stroke-width="3"></path>
    <g stroke-width="2" opacity="0.7">
        <path d="M164 112h18M164 106h18"></path>
    </g>

    {{-- マフラー（ストレート・低め） --}}
    <path d="M194 150l-42 10" stroke-width="4"></path>
    <path d="M152 160h-28" stroke-width="8" opacity="0.85"></path>

    {{-- フォーク・ハンドル・丸目ライト --}}
    <g stroke-width="4">
        <path d="M232 98l48 42"></path>
        <path d="M240 92l-8-18"></path>
        <path d="M222 74h34"></path>
    </g>
    <circle cx="254" cy="86" r="12" stroke-width="4"></circle>

    {{-- リアサス --}}
    <path d="M126 102l-36 38" stroke-width="5" opacity="0.85"></path>
</svg>
