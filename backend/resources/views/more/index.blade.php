<x-layout>
    <x-slot:title>その他のコンテンツ | MotoHub</x-slot:title>
    <x-slot:metaDescription>MotoHubの相場・保険・愛車ガレージ・ニュース・ブログ・診断ツール・ゲームなど、すべてのコンテンツの一覧です。</x-slot:metaDescription>
    {{-- 内部ナビの受け皿。検索結果に出す必要はないが、リンクは辿らせる --}}
    <x-slot:robotsMeta>noindex, follow</x-slot:robotsMeta>

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <div class="min-h-screen bg-base-100 font-body">
        <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">

            <header class="mx-auto mb-8 max-w-3xl">
                <h1 class="font-display text-2xl font-black text-ink">その他のコンテンツ</h1>
                <p class="mt-2 text-sm text-muted">今までのコンテンツは、ぜんぶここに残しています。</p>
            </header>

            {{-- 中身は config/nav.php の 'other'。PCヘッダーのドロップダウンと同一 --}}
            <x-other-menu variant="page" />

            {{-- 4本柱へ戻る導線。
                 ★ 柱のサブリンク（「ショップを探す」など）もここに出す。トップの柱カードにしか
                   無いと、スマホで /more だけを見ている人から辿れなくなるため。 --}}
            <nav aria-label="主要メニュー" class="mx-auto mt-12 max-w-3xl">
                <h2 class="mb-3 px-1 font-display text-lg font-bold text-ink">メインメニュー</h2>
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach(\App\Support\Nav::pillars() as $pillar)
                        <div class="rounded-2xl border border-line bg-white p-4">
                            <a href="{{ route($pillar['route']) }}"
                               class="flex min-h-[44px] items-center gap-3 transition-colors hover:text-accent-text">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-base-100">
                                    <i data-lucide="{{ $pillar['icon'] }}" class="w-4 h-4 text-accent-text"></i>
                                </span>
                                <span class="min-w-0">
                                    <span class="block truncate text-[13px] font-bold text-ink">
                                        {{ $pillar['label'] }}
                                        @if(!empty($pillar['badge_short']))
                                            <span class="ml-1 rounded-full bg-base-200 px-2 py-0.5 text-[10px] font-medium text-muted">{{ $pillar['badge_short'] }}</span>
                                        @endif
                                    </span>
                                    <span class="block truncate text-[11px] text-muted">{{ $pillar['lead_short'] }}</span>
                                </span>
                            </a>

                            <ul class="mt-3 flex flex-wrap gap-2 border-t border-line pt-3">
                                @foreach($pillar['links'] as $link)
                                    <li>
                                        <a href="{{ route($link['route'], $link['params'] ?? []) }}"
                                           class="inline-flex min-h-[36px] items-center rounded-full bg-base-100 px-3 text-[12px] font-bold text-ink transition-colors hover:text-accent-text">
                                            {{ $link['label'] }}
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                </div>
            </nav>

        </div>
    </div>
</x-layout>
