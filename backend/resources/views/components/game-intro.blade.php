{{--
    ゲーム紹介ページの共通パーツ。5ゲームで使い回す。

    既存URL（/warashibe 等）＝この紹介ページ。ゲーム本体は /warashibe/play。
    URLを変えていないので、外部サイトからの既存リンクはこの紹介ページに着地する。

    中身は config/games.php が唯一の正。文言を足すときはそちらを直す。
    受け取るprop: gameKey … config/games.php のキー（quiz / warashibe / puzzle / subaracity / riders-tower）
--}}
@props(['gameKey'])

@php
    $game = config("games.{$gameKey}");
    abort_if($game === null, 404);

    $playUrl = route($game['play_route']);
    $introUrl = route($game['intro_route']);

    // 関連リンク（ほかのゲームの紹介ページ）
    $others = collect(config('games', []))
        ->reject(fn ($g, $k) => $k === $gameKey)
        ->values();
@endphp

<div class="min-h-screen bg-base-100 font-body">

    {{-- パンくず --}}
    <nav aria-label="パンくず" class="mx-auto max-w-4xl px-4 pt-6 sm:px-6 lg:px-8">
        <ol class="flex flex-wrap items-center gap-1.5 text-xs text-muted">
            <li><a href="{{ route('bikes.index') }}" class="hover:text-accent-text hover:underline">MotoHub</a></li>
            <li aria-hidden="true">/</li>
            <li><a href="{{ route('more.index') }}" class="hover:text-accent-text hover:underline">その他</a></li>
            <li aria-hidden="true">/</li>
            <li class="font-bold text-ink" aria-current="page">{{ $game['label'] }}</li>
        </ol>
    </nav>

    {{-- 見出し＋一番上の大きな「遊ぶ」ボタン --}}
    <header class="mx-auto max-w-4xl px-4 pb-10 pt-6 sm:px-6 lg:px-8">
        <h1 class="font-display text-3xl font-black leading-tight text-ink sm:text-4xl">{{ $game['label'] }}</h1>
        <p class="mt-4 max-w-2xl text-[15px] leading-loose text-muted">{{ $game['lead'] }}</p>

        <a href="{{ $playUrl }}"
           class="mt-7 inline-flex min-h-[56px] items-center gap-3 rounded-full bg-accent px-9 font-display text-lg font-bold text-ink transition-transform hover:scale-[1.02] active:scale-100">
            <i data-lucide="play" class="h-5 w-5"></i>
            遊ぶ
        </a>
        <p class="mt-3 text-xs text-muted">無料・登録不要でブラウザからそのまま遊べます。</p>
    </header>

    {{-- スクリーンショット（画像が無ければ枠だけ。内田が後で差し替え） --}}
    <section class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
        <h2 class="font-display text-xl font-black text-ink">画面</h2>
        <div class="mt-4 overflow-hidden rounded-2xl border border-line bg-white">
            @if(!empty($game['screenshot']))
                <img src="{{ asset($game['screenshot']) }}" alt="{{ $game['label'] }}の画面"
                     class="mx-auto block max-h-[480px] w-auto max-w-full" loading="lazy" decoding="async">
            @else
                <div class="flex aspect-[16/9] items-center justify-center bg-base-200 text-xs text-muted">
                    [スクリーンショット]
                </div>
            @endif
        </div>
    </section>

    {{-- 遊び方 --}}
    <section class="mx-auto max-w-4xl px-4 py-12 sm:px-6 lg:px-8">
        <h2 class="font-display text-xl font-black text-ink">遊び方</h2>
        <ol class="mt-4 space-y-3">
            @foreach($game['steps'] as $i => $step)
                <li class="flex gap-3 rounded-2xl border border-line bg-white px-5 py-4">
                    <span class="font-numeric text-sm font-bold text-accent-text">{{ str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) }}</span>
                    <span class="text-sm leading-relaxed text-ink">{{ $step }}</span>
                </li>
            @endforeach
        </ol>

        <a href="{{ $playUrl }}"
           class="mt-8 inline-flex min-h-[48px] items-center gap-2 rounded-full bg-ink px-7 text-[15px] font-bold text-base-100 transition-colors hover:bg-ink-700">
            <i data-lucide="play" class="h-4 w-4"></i>
            {{ $game['label'] }}を遊ぶ
        </a>
    </section>

    {{-- 関連リンク：ほかのゲーム --}}
    <section class="mx-auto max-w-4xl px-4 pb-12 sm:px-6 lg:px-8">
        <h2 class="font-display text-xl font-black text-ink">ほかのゲーム</h2>
        <div class="mt-4 grid gap-3 sm:grid-cols-2">
            @foreach($others as $other)
                <a href="{{ route($other['intro_route']) }}"
                   class="flex min-h-[64px] items-center gap-3 rounded-2xl border border-line bg-white px-4 py-3 transition-colors hover:border-accent">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-base-100">
                        <i data-lucide="{{ $other['icon'] }}" class="h-4 w-4 text-accent-text"></i>
                    </span>
                    <span class="text-sm font-bold text-ink">{{ $other['label'] }}</span>
                </a>
            @endforeach
        </div>
    </section>

    {{-- 4本柱への導線 --}}
    <section class="mx-auto max-w-4xl px-4 pb-16 sm:px-6 lg:px-8">
        <h2 class="font-display text-xl font-black text-ink">MotoHubでできること</h2>
        <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach(\App\Support\Nav::pillars() as $pillar)
                <a href="{{ route($pillar['route']) }}"
                   class="rounded-2xl border border-line bg-white p-5 transition-colors hover:border-accent">
                    <span class="block font-display text-base font-bold text-ink">{{ $pillar['label'] }}</span>
                    <span class="mt-1 block text-xs leading-relaxed text-muted">{{ $pillar['lead_short'] }}</span>
                </a>
            @endforeach
        </div>
    </section>

    {{-- JSON-LD（VideoGame／パンくず）
         ★ json ディレクティブ（アットマーク付きの json）は使わない。JSON-LDのキーである
           アットマーク付きの type / context を Blade がディレクティブとして食ってしまい、
           コンパイル後のPHPが壊れる（500になる）。配列はPHPブロックで組んで json_encode する。
         ★ 同じ理由で、このコメントにもアットマーク付きの語を書かないこと
           （Blade のコメント内でもディレクティブは展開される）。 --}}
    @php
        $gameLd = [
            '@context' => 'https://schema.org',
            '@type' => 'VideoGame',
            'name' => $game['label'],
            'description' => $game['lead'],
            'url' => $introUrl,
            'applicationCategory' => 'Game',
            'operatingSystem' => 'Web Browser',
            'gamePlatform' => 'Web Browser',
            'publisher' => ['@type' => 'Organization', 'name' => 'MotoHub'],
            'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'JPY'],
        ];

        $breadcrumbLd = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'MotoHub', 'item' => route('bikes.index')],
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'その他', 'item' => route('more.index')],
                ['@type' => 'ListItem', 'position' => 3, 'name' => $game['label'], 'item' => $introUrl],
            ],
        ];

        $ldFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;
    @endphp

    <script type="application/ld+json">{!! json_encode($gameLd, $ldFlags) !!}</script>
    <script type="application/ld+json">{!! json_encode($breadcrumbLd, $ldFlags) !!}</script>
</div>
