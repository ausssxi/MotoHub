{{--
    汎用（body_type 未設定／絵が無いタイプ）の側面図。MotoHubの自作線画。
    ★ 分解図・写真のトレース、ロゴは使っていない。色は currentColor と白（背景色）のみ。
    ★ classic と同じ太さ・質感（太いタイヤ＋細いスポーク、タンク/シート/ライトは塗り）。
      違いは、横置きエンジン・丸みのあるタンク・アップめのマフラーで「現代的な一般形」にしている点。
    ★ viewBox 360x200。座標は config/bike_silhouettes.php の 'generic' と対応。
--}}
<svg viewBox="0 0 360 200" fill="none" xmlns="http://www.w3.org/2000/svg"
     class="{{ $attributes->get('class', 'h-full w-full') }}" aria-hidden="true" focusable="false"
     stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">

    {{-- ───── ホイール（キャスト。classic のスポークと見分けがつくよう太い5本） ───── --}}
    @foreach([[100, 140], [272, 140]] as [$cx, $cy])
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="34" stroke-width="6"></circle>
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="23" stroke-width="3"></circle>
        <g stroke-width="5">
            @foreach([0, 72, 144, 216, 288] as $deg)
                <line x1="{{ $cx }}" y1="{{ $cy - 21 }}" x2="{{ $cx }}" y2="{{ $cy - 6 }}"
                      transform="rotate({{ $deg }} {{ $cx }} {{ $cy }})"></line>
            @endforeach
        </g>
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="6" fill="currentColor" stroke="none"></circle>
    @endforeach

    {{-- ───── フェンダー ───── --}}
    <path d="M70 128a34 34 0 0 1 54-20" stroke-width="5"></path>
    <path d="M242 128a34 34 0 0 1 54-20" stroke-width="5"></path>

    {{-- ───── フレーム ───── --}}
    <g stroke-width="5">
        <path d="M100 140l38-34"></path>
        <path d="M138 106h88"></path>
        <path d="M224 110l-32 16"></path>
        <path d="M100 140h56"></path>
    </g>

    {{-- ───── エンジン（横置き・シリンダーは前傾）
           クランクケースは classic と同じ濃いグレーで塗る ───── --}}
    <path d="M152 118h46v30a4 4 0 0 1-4 4h-38a4 4 0 0 1-4-4z"
          fill="currentColor" fill-opacity="0.6" stroke="currentColor" stroke-width="4"></path>
    <path d="M184 120l16-20 11 7-14 21z" fill="#fff" stroke="currentColor" stroke-width="4"></path>
    <g stroke-width="2.4" opacity="0.95">
        <path d="M188 114l13-16M193 118l13-16"></path>
    </g>

    {{-- ───── 排気管＋マフラー（やや上がり） ───── --}}
    <path d="M196 124c10 8 12 18 2 24l-34 12" stroke-width="4"></path>
    <path d="M164 160l-44 6 1 8 44-6z" fill="currentColor" stroke="currentColor" stroke-width="2" opacity="0.9"></path>
    <path d="M160 164l-38 5" stroke="#fff" stroke-width="1.6" opacity="0.85"></path>

    {{-- ───── サイドカバー（クランクケースと同じ濃さ） ───── --}}
    <path d="M120 110h26l6 12h-32z" fill="currentColor" fill-opacity="0.6" stroke="currentColor" stroke-width="2"></path>

    {{-- ───── タンク（丸みのある形・塗り） ───── --}}
    <path d="M190 104c8-14 28-18 42-10 7 4 7 11 0 14-13 6-32 6-40 2-2-1-3-4-2-6z"
          fill="currentColor" stroke="currentColor" stroke-width="3"></path>

    {{-- ───── シート（塗り） ───── --}}
    <path d="M138 96h38v8h-36c-4 0-7-2-7-4s3-4 5-4z" fill="currentColor" stroke="currentColor" stroke-width="3"></path>
    <path d="M134 104h42" stroke="#fff" stroke-width="1.4" opacity="0.7"></path>

    {{-- ───── フォーク・ハンドル ───── --}}
    <g stroke-width="5">
        <path d="M228 104l44 36"></path>
        <path d="M234 100l42 34" opacity="0.55"></path>
        <path d="M240 90l-8-16"></path>
        <path d="M216 72h32"></path>
    </g>

    {{-- ───── ヘッドライト ───── --}}
    <circle cx="254" cy="86" r="11" fill="currentColor" stroke="currentColor" stroke-width="3"></circle>
    <circle cx="251" cy="83" r="3.2" fill="#fff" stroke="none" opacity="0.9"></circle>
</svg>
