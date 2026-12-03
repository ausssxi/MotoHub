{{--
    オフロード／アドベンチャーの側面図。MotoHubの自作線画。
    ★ 分解図・写真のトレース、ロゴは使っていない。色は currentColor と白（背景色）のみ。
    ★ viewBox 360x200。座標は config/bike_silhouettes.php の 'offroad' と対応。

    オフ車らしさ：大径ホイールとブロックタイヤ、長いサスで高い車高、
    タイヤから離して高い位置につけた前フェンダー、細いタンク、
    長くフラットなシート、アップマフラー、エンジン下のスキッドプレート。
--}}
<svg viewBox="0 0 360 200" fill="none" xmlns="http://www.w3.org/2000/svg"
     class="{{ $attributes->get('class', 'h-full w-full') }}" aria-hidden="true" focusable="false"
     stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">

    {{-- ───── 大径ホイール＋ブロックタイヤ ───── --}}
    @foreach([[96, 144], [278, 144]] as [$cx, $cy])
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="38" stroke-width="5"></circle>
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="24" stroke-width="2"></circle>
        {{-- トレッド（ブロック）を短い線で表す --}}
        <g stroke-width="4" opacity="0.9">
            @foreach([0, 36, 72, 108, 144, 180, 216, 252, 288, 324] as $deg)
                <line x1="{{ $cx }}" y1="{{ $cy - 40 }}" x2="{{ $cx }}" y2="{{ $cy - 34 }}"
                      transform="rotate({{ $deg }} {{ $cx }} {{ $cy }})"></line>
            @endforeach
        </g>
        <g stroke-width="1.1" opacity="0.75">
            @foreach([0, 30, 60, 90, 120, 150] as $deg)
                <line x1="{{ $cx }}" y1="{{ $cy - 24 }}" x2="{{ $cx }}" y2="{{ $cy + 24 }}"
                      transform="rotate({{ $deg }} {{ $cx }} {{ $cy }})"></line>
            @endforeach
        </g>
        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="5" fill="currentColor" stroke="none"></circle>
    @endforeach

    {{-- ───── 高い位置のフロントフェンダー（タイヤから離す） ───── --}}
    <path d="M240 96h44l6 6" stroke-width="5"></path>
    {{-- リアフェンダー（テールまで） --}}
    <path d="M62 112h40" stroke-width="5"></path>

    {{-- ───── 長いサスペンション ───── --}}
    <g stroke-width="6">
        <path d="M240 96l34 44"></path>            {{-- フロントフォーク（長い） --}}
        <path d="M130 108l-34 36" opacity="0.85"></path> {{-- リアサス --}}
    </g>

    {{-- ───── フレーム ───── --}}
    <g stroke-width="5">
        <path d="M96 144h58"></path>
        <path d="M110 128l24-22"></path>
        <path d="M134 106h102"></path>
        <path d="M232 110l-34 14"></path>
    </g>

    {{-- ───── アップマフラー（後ろ上がり） ───── --}}
    <path d="M196 118c12 4 16 12 10 20l-30 14" stroke-width="4"></path>
    <path d="M176 152l-54 14 2 9 54-14z" fill="currentColor" stroke="currentColor" stroke-width="2" opacity="0.9"></path>
    <path d="M172 158l-46 12" stroke="#fff" stroke-width="1.6" opacity="0.85"></path>

    {{-- ───── クランクケース＋スキッドプレート ───── --}}
    <path d="M152 118h44v26a4 4 0 0 1-4 4h-36a4 4 0 0 1-4-4z"
          fill="currentColor" fill-opacity="0.6" stroke="currentColor" stroke-width="4"></path>
    <path d="M146 150h56l-6 10h-44z" fill="currentColor" fill-opacity="0.45" stroke="currentColor" stroke-width="3"></path>

    {{-- ───── シリンダー（前傾・フィン） ───── --}}
    <path d="M166 118l6-22h24l-6 22z" fill="#fff" stroke="currentColor" stroke-width="4"></path>
    <g stroke-width="2.2" opacity="0.95">
        <path d="M168 110h24M170 103h24"></path>
    </g>

    {{-- ───── 細いタンク ───── --}}
    <path d="M182 102c8-12 28-16 44-10 8 3 8 10 1 13-13 6-34 6-43 2-2-1-3-3-2-5z"
          fill="currentColor" stroke="currentColor" stroke-width="3"></path>

    {{-- ───── 長くフラットなシート（タンクとの間に段差を作る） ───── --}}
    <path d="M112 100h56v9h-52c-5 0-8-2-8-4.5s3-4.5 4-4.5z" fill="currentColor" stroke="currentColor" stroke-width="3"></path>
    <path d="M108 109h60" stroke="#fff" stroke-width="1.4" opacity="0.7"></path>

    {{-- ───── ハンドル（高め・幅広） ───── --}}
    <g stroke-width="5">
        <path d="M238 92l-6-16"></path>
        <path d="M212 72h38"></path>
    </g>

    {{-- ───── ヘッドライト（角型ゼッケン風） ───── --}}
    <path d="M244 78h22l-4 20h-18z" fill="currentColor" stroke="currentColor" stroke-width="3"></path>
    <path d="M248 84h12" stroke="#fff" stroke-width="2" opacity="0.9"></path>
</svg>
