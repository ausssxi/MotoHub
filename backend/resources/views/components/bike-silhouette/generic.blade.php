{{--
    汎用（body_type 未設定／絵が無いタイプ）の側面図。MotoHubの自作線画。
    ★ 分解図・写真のトレース、ロゴは使っていない。色は currentColor のみ。
    ★ viewBox 360x200。座標は config/bike_silhouettes.php の 'generic' と対応。
--}}
<svg viewBox="0 0 360 200" fill="none" xmlns="http://www.w3.org/2000/svg"
     class="{{ $attributes->get('class', 'h-full w-full') }}" aria-hidden="true" focusable="false"
     stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">

    {{-- ホイール --}}
    <g stroke-width="4">
        <circle cx="90" cy="140" r="32"></circle>
        <circle cx="280" cy="140" r="32"></circle>
    </g>
    <g stroke-width="1.5" opacity="0.45">
        <path d="M90 108v64M58 140h64M67 117l46 46M113 117l-46 46"></path>
        <path d="M280 108v64M248 140h64M257 117l46 46M303 117l-46 46"></path>
    </g>
    <g stroke-width="3">
        <circle cx="90" cy="140" r="9"></circle>
        <circle cx="280" cy="140" r="9"></circle>
    </g>

    {{-- フレーム --}}
    <g stroke-width="4">
        <path d="M90 140l34-34"></path>          {{-- リアサス〜シートレール --}}
        <path d="M124 106h108"></path>           {{-- トップチューブ --}}
        <path d="M228 108l-44 14"></path>        {{-- ダウンチューブ --}}
        <path d="M90 140h62"></path>             {{-- スイングアーム／チェーンライン --}}
    </g>

    {{-- タンク（トップチューブの上） --}}
    <path d="M178 104c8-12 28-15 44-9 7 3 8 9 2 12-12 7-36 7-45 2-2-1-2-3-1-5z" stroke-width="4"></path>

    {{-- シート（タンクの後ろ） --}}
    <path d="M122 98h54v8h-52c-4 0-6-2-6-4s2-4 4-4z" stroke-width="4"></path>

    {{-- エンジン --}}
    <path d="M152 118h44v34h-44z" stroke-width="4"></path>
    <path d="M162 118v-10h24v10" stroke-width="3"></path>

    {{-- マフラー --}}
    <path d="M196 148l-44 12" stroke-width="4"></path>
    <path d="M152 160h-26" stroke-width="8" opacity="0.85"></path>

    {{-- フォーク・ハンドル・ライト --}}
    <g stroke-width="4">
        <path d="M232 100l48 40"></path>
        <path d="M238 96l-6-18"></path>
        <path d="M218 78h32"></path>
    </g>
    <circle cx="252" cy="88" r="10" stroke-width="4"></circle>
</svg>
