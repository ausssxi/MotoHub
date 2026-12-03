{{--
    ネイキッドの側面図。MotoHubの自作線画（分解図・写真のトレース、ロゴは不使用）。
    viewBox 360x200。座標は config/bike_silhouettes.php の 'naked' と対応。
--}}
<svg viewBox="0 0 360 200" fill="none" xmlns="http://www.w3.org/2000/svg"
     class="{{ $attributes->get('class', 'h-full w-full') }}" aria-hidden="true" focusable="false"
     stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">

    <g stroke-width="4">
        <circle cx="90" cy="142" r="31"></circle>
        <circle cx="280" cy="142" r="31"></circle>
    </g>
    <g stroke-width="1.5" opacity="0.45">
        <path d="M90 111v62M59 142h62M68 120l44 44M112 120l-44 44"></path>
        <path d="M280 111v62M249 142h62M258 120l44 44M302 120l-44 44"></path>
    </g>
    <g stroke-width="3">
        <circle cx="90" cy="142" r="9"></circle>
        <circle cx="280" cy="142" r="9"></circle>
    </g>

    {{-- フレーム（ツインスパー気味に太く） --}}
    <g stroke-width="5">
        <path d="M90 142l40-40"></path>
        <path d="M130 102h100"></path>
        <path d="M230 98l-48 22"></path>
    </g>
    <path d="M90 142h64" stroke-width="4"></path>

    {{-- 角ばったタンク --}}
    <path d="M176 100c10-14 34-16 50-8 8 4 7 12 0 15-14 7-38 6-50-1-2-1-2-4 0-6z" stroke-width="4"></path>

    {{-- 段付きシート --}}
    <path d="M120 96h56v9h-54c-4 0-6-2-6-4.5s2-4.5 4-4.5z" stroke-width="4"></path>
    <path d="M112 96l10-8h14" stroke-width="3"></path>

    {{-- 並列エンジン --}}
    <path d="M152 118h46v32h-46z" stroke-width="4"></path>
    <path d="M160 118v-12h28v12" stroke-width="3"></path>

    {{-- アップマフラー --}}
    <path d="M198 146l-40 14" stroke-width="4"></path>
    <path d="M158 160h-26" stroke-width="9" opacity="0.85"></path>

    {{-- 倒立フォーク・バーハンドル --}}
    <g stroke-width="5">
        <path d="M230 98l50 44"></path>
        <path d="M238 92l-8-16"></path>
    </g>
    <path d="M218 76h34" stroke-width="4"></path>
    <circle cx="252" cy="86" r="10" stroke-width="4"></circle>

    <path d="M130 102l-40 40" stroke-width="5" opacity="0.85"></path>
</svg>
