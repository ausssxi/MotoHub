{{--
    アメリカン／クルーザーの側面図。MotoHubの自作線画。
    ★ 分解図・写真のトレース、ロゴは使っていない。色は currentColor と白（背景色）のみ。
    ★ viewBox 360x200。座標は config/bike_silhouettes.php の 'american' と対応。

    クルーザーらしさ：長いホイールベース、寝かせたフォーク、低く長いシート、
    ティアドロップタンク、Vツイン（前後2本のフィン付きシリンダー）、
    後ろへ長く伸びる2本出しマフラー、太いリアタイヤ。

    重なりの順番：ホイール → フェンダー → フレーム → エキパイ・マフラー →
    クランクケース → Vツイン → タンク → シート → サイドカバー → フォーク・ライト
--}}
<svg viewBox="0 0 360 200" fill="none" xmlns="http://www.w3.org/2000/svg"
     class="{{ $attributes->get('class', 'h-full w-full') }}" aria-hidden="true" focusable="false"
     stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">

    {{-- ───── ホイール（後ろは太く、前は大径） ───── --}}
    <circle cx="84" cy="142" r="32" stroke-width="9"></circle>
    <circle cx="84" cy="142" r="19" stroke-width="2.5"></circle>
    <circle cx="288" cy="140" r="36" stroke-width="6"></circle>
    <circle cx="288" cy="140" r="24" stroke-width="2.5"></circle>
    <g stroke-width="1.1" opacity="0.8">
        @foreach([0, 30, 60, 90, 120, 150] as $deg)
            <line x1="84" y1="123" x2="84" y2="161" transform="rotate({{ $deg }} 84 142)"></line>
            <line x1="288" y1="116" x2="288" y2="164" transform="rotate({{ $deg }} 288 140)"></line>
        @endforeach
    </g>
    <circle cx="84" cy="142" r="5" fill="currentColor" stroke="none"></circle>
    <circle cx="288" cy="140" r="5" fill="currentColor" stroke="none"></circle>

    {{-- ───── 深いフェンダー ───── --}}
    <path d="M52 134a32 32 0 0 1 50-22" stroke-width="7"></path>
    <path d="M254 128a36 36 0 0 1 58-20" stroke-width="7"></path>

    {{-- ───── フレーム（低く長い） ───── --}}
    <g stroke-width="5">
        <path d="M84 142h62"></path>
        <path d="M100 142l22-24"></path>
        <path d="M122 118h108"></path>
        <path d="M226 122l-28 12"></path>
    </g>

    {{-- ───── エキパイ＋2本出しマフラー（後ろへ長い） ───── --}}
    <path d="M196 120c10 6 12 16 3 22l-40 10" stroke-width="4"></path>
    <path d="M160 150l-74 6 1 8 74-6z" fill="currentColor" stroke="currentColor" stroke-width="2" opacity="0.9"></path>
    <path d="M158 160l-70 6 1 7 70-6z" fill="currentColor" stroke="currentColor" stroke-width="2" opacity="0.72"></path>
    <path d="M152 155l-58 5" stroke="#fff" stroke-width="1.6" opacity="0.85"></path>

    {{-- ───── クランクケース（濃いグレー） ───── --}}
    <path d="M148 126h46v26a4 4 0 0 1-4 4h-38a4 4 0 0 1-4-4z"
          fill="currentColor" fill-opacity="0.6" stroke="currentColor" stroke-width="4"></path>

    {{-- ───── Vツイン（前後2本のフィン付きシリンダー。前側はタンクの下へ潜らせる） ───── --}}
    <path d="M152 128l-8-16 16-7 10 19z" fill="#fff" stroke="currentColor" stroke-width="4"></path>
    <path d="M182 128l8-20 18 8-12 20z" fill="#fff" stroke="currentColor" stroke-width="4"></path>
    <g stroke-width="2.2" opacity="0.95">
        <path d="M147 117l15-7M150 123l15-7"></path>
        <path d="M187 116l17 7M184 122l17 7"></path>
    </g>

    {{-- ───── ティアドロップ・タンク（フレームの上にのせ、前シリンダーをかぶせる） ───── --}}
    <path d="M170 112c10-20 38-26 58-16 10 5 10 16 0 20-18 8-45 8-56 3-3-2-3-5-2-7z"
          fill="currentColor" stroke="currentColor" stroke-width="3"></path>

    {{-- ───── 低く長いシート（段付き。タンクのすぐ後ろ） ───── --}}
    <path d="M100 108h50v12h-46c-5 0-9-3-9-6s4-6 5-6z" fill="currentColor" stroke="currentColor" stroke-width="3"></path>
    <path d="M96 120h54" stroke="#fff" stroke-width="1.4" opacity="0.7"></path>
    <path d="M96 108l10-12h12" stroke-width="4"></path>

    {{-- ───── サイドカバー（電装） ───── --}}
    <path d="M96 126h26l6 12h-32z" fill="currentColor" fill-opacity="0.6" stroke="currentColor" stroke-width="2"></path>

    {{-- ───── 寝かせたフォーク・プルバックハンドル ───── --}}
    <g stroke-width="5">
        <path d="M230 116l58 24"></path>
        <path d="M236 112l56 22" opacity="0.55"></path>
        <path d="M240 104l-6-18"></path>
        <path d="M216 82h34"></path>
    </g>

    {{-- ───── ヘッドライト ───── --}}
    <circle cx="258" cy="96" r="12" fill="currentColor" stroke="currentColor" stroke-width="3"></circle>
    <circle cx="255" cy="93" r="3.4" fill="#fff" stroke="none" opacity="0.9"></circle>
</svg>
