{{--
    スクーターの側面図。MotoHubの自作線画（分解図・写真のトレース、ロゴは不使用）。
    viewBox 360x200。座標は config/bike_silhouettes.php の 'scooter' と対応。
--}}
<svg viewBox="0 0 360 200" fill="none" xmlns="http://www.w3.org/2000/svg"
     class="{{ $attributes->get('class', 'h-full w-full') }}" aria-hidden="true" focusable="false"
     stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">

    {{-- 小径ホイール --}}
    <g stroke-width="4">
        <circle cx="96" cy="146" r="26"></circle>
        <circle cx="276" cy="146" r="26"></circle>
    </g>
    <g stroke-width="1.5" opacity="0.45">
        <path d="M96 120v52M70 146h52M78 128l36 36M114 128l-36 36"></path>
        <path d="M276 120v52M250 146h52M258 128l36 36M294 128l-36 36"></path>
    </g>
    <g stroke-width="3">
        <circle cx="96" cy="146" r="7"></circle>
        <circle cx="276" cy="146" r="7"></circle>
    </g>

    {{-- ボディ（ステップスルー） --}}
    <g stroke-width="4">
        <path d="M122 146c-12-2-18-12-14-22l10-24h50"></path>
        <path d="M118 148h72"></path>
        <path d="M168 100c20 0 34 10 38 24 3 12 0 22-8 26h-76"></path>
    </g>

    {{-- レッグシールド〜ハンドル --}}
    <g stroke-width="4">
        <path d="M206 124l32-30"></path>
        <path d="M238 94l-10-16"></path>
        <path d="M214 78h32"></path>
    </g>
    <circle cx="248" cy="100" r="10" stroke-width="4"></circle>

    {{-- シート --}}
    <path d="M118 98h50c7 0 12 5 12 11v3h-70v-6c0-4 4-8 8-8z" stroke-width="4"></path>

    {{-- ユニットスイング（エンジン） --}}
    <path d="M100 134h42v22h-42z" stroke-width="4"></path>

    {{-- マフラー --}}
    <path d="M142 156h-24" stroke-width="8" opacity="0.85"></path>

    {{-- リアサス --}}
    <path d="M128 120l-32 26" stroke-width="5" opacity="0.85"></path>
</svg>
