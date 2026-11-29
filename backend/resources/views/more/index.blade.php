<x-layout>
    <x-slot:title>その他のコンテンツ | MotoHub</x-slot:title>
    <x-slot:metaDescription>MotoHubの相場・保険・愛車ガレージ・ニュース・ブログ・診断ツール・ゲームなど、すべてのコンテンツの一覧です。</x-slot:metaDescription>
    {{-- 内部ナビの受け皿。検索結果に出す必要はないが、リンクは辿らせる --}}
    <x-slot:robotsMeta>noindex, follow</x-slot:robotsMeta>

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <div class="min-h-screen bg-base font-body">
        <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">

            <header class="mx-auto mb-8 max-w-3xl">
                <h1 class="font-display text-2xl font-black text-ink">その他のコンテンツ</h1>
                <p class="mt-2 text-sm text-muted">今までのコンテンツは、ぜんぶここに残しています。</p>
            </header>

            {{-- 中身は config/nav.php の 'other'。PCヘッダーのドロップダウンと同一 --}}
            <x-other-menu variant="page" />

            {{-- 4本柱へ戻る導線 --}}
            <nav aria-label="主要メニュー" class="mx-auto mt-12 max-w-3xl">
                <h2 class="mb-3 px-1 font-display text-lg font-bold text-ink">メインメニュー</h2>
                <div class="grid grid-cols-2 gap-3">
                    @foreach(config('nav.pillars', []) as $pillar)
                        <a href="{{ route($pillar['route']) }}"
                           class="flex min-h-[64px] items-center gap-3 rounded-2xl border border-line bg-white px-4 py-3 transition-colors hover:border-accent active:bg-base">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-base">
                                <i data-lucide="{{ $pillar['icon'] }}" class="w-4 h-4 text-accent-text"></i>
                            </span>
                            <span class="min-w-0">
                                <span class="block truncate text-[13px] font-bold text-ink">{{ $pillar['label'] }}</span>
                                <span class="block truncate text-[11px] text-muted">{{ $pillar['lead_short'] }}</span>
                            </span>
                        </a>
                    @endforeach
                </div>
            </nav>

        </div>
    </div>
</x-layout>
