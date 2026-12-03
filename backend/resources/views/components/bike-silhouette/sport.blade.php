{{--
    スポーツ／レプリカ（フルカウル）の側面図。MotoHubの自作線画。
    ★ 分解図・写真のトレース、ロゴは使っていない。色は currentColor と白（背景色）のみ。
    ★ viewBox 360x200。座標は config/bike_silhouettes.php の 'sport' と対応。

    スポーツらしさ：フルカウル、前傾姿勢、跳ね上がったシートカウル、
    低いクリップオンハンドル、短いサイレンサー、キャストホイール。
--}}
<svg viewBox="0 0 360 200" fill="none" xmlns="http://www.w3.org/2000/svg"
     class="{{ $attributes->get('class', 'h-full w-full') }}" aria-hidden="true" focusable="false"
     stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">

    {{-- ───── キャストホイール ───── --}}
    @foreach([[100, 144], [272, 144]] as [$cx, $cy])
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="33" stroke-width="7"></circle>
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="22" stroke-width="3"></circle>
        <g stroke-width="5">
            @foreach([0, 72, 144, 216, 288] as $deg)
                <line x1="{{ $cx }}" y1="{{ $cy - 20 }}" x2="{{ $cx }}" y2="{{ $cy - 6 }}"
                      transform="rotate({{ $deg }} {{ $cx }} {{ $cy }})"></line>
            @endforeach
        </g>
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="6" fill="currentColor" stroke="none"></circle>
    @endforeach

    {{-- ───── スイングアーム・リンク ───── --}}
    <g stroke-width="6">
        <path d="M100 144h54"></path>
    </g>

    {{-- ───── 短いサイレンサー（斜め上向き） ───── --}}
    <path d="M168 142l30 8 4 12-32-10z" fill="currentColor" stroke="currentColor" stroke-width="2" opacity="0.9"></path>
    <path d="M176 146l20 6" stroke="#fff" stroke-width="1.6" opacity="0.85"></path>

    {{-- ───── エンジン（カウル内。上側だけ見える） ───── --}}
    <path d="M160 118h42v24h-42z" fill="currentColor" fill-opacity="0.6" stroke="currentColor" stroke-width="4"></path>

    {{-- ───── フルカウル（前〜下。塗り） ───── --}}
    <path d="M214 92c16 4 26 16 28 32 1 8-1 14-6 18l-40 4-8-18 10-28z"
          fill="currentColor" stroke="currentColor" stroke-width="3"></path>
    {{-- アンダーカウル --}}
    <path d="M150 142h50l-6 12h-38z" fill="currentColor" fill-opacity="0.75" stroke="currentColor" stroke-width="3"></path>
    {{-- カウルのダクト（白抜き） --}}
    <path d="M222 112h12l2 10h-12z" fill="#fff" stroke="currentColor" stroke-width="2"></path>

    {{-- ───── タンクカバー ───── --}}
    <path d="M166 104c10-10 32-14 48-10l-4 14c-14 4-36 4-45 1-2-1-2-3 1-5z"
          fill="currentColor" stroke="currentColor" stroke-width="3"></path>

    {{-- ───── 跳ね上がったシートカウル ───── --}}
    <path d="M108 104h54l-6 14h-44c-6 0-10-3-10-7s4-7 6-7z" fill="currentColor" stroke="currentColor" stroke-width="3"></path>
    <path d="M104 104l12-14h18l-4 14" fill="currentColor" stroke="currentColor" stroke-width="3"></path>

    {{-- ───── 倒立フォーク（カウルの内側から前輪へ） ───── --}}
    <g stroke-width="6">
        <path d="M236 108l36 36"></path>
        <path d="M242 104l34 34" opacity="0.5"></path>
    </g>

    {{-- ───── クリップオンハンドル（低い） ───── --}}
    <path d="M222 94l-14-6" stroke-width="5"></path>

    {{-- ───── スクリーン ───── --}}
    <path d="M216 90c10-4 18-2 22 2" stroke-width="4" opacity="0.85"></path>

    {{-- ───── ヘッドライト（カウル一体の二眼風） ───── --}}
    <path d="M238 100l14 6-2 10-14-6z" fill="#fff" stroke="currentColor" stroke-width="3"></path>
</svg>
