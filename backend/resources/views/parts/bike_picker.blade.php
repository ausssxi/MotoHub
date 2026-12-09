{{--
    メーカーの車種から、その車種のパーツマップへ渡す中間ページ（/parts/bikes/{メーカー}）。
    内部ナビの受け皿なので noindex, follow。外部APIは叩かない。
--}}
<x-layout>
    <x-slot:title>{{ $manufacturer->name }}の車種からパーツを探す | MotoHub</x-slot:title>
    <x-slot:metaDescription>{{ $manufacturer->name }}の車種を選ぶと、その車種のパーツマップ（部位から探す）へ移動できます。</x-slot:metaDescription>
    <x-slot:robotsMeta>noindex, follow</x-slot:robotsMeta>

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <div class="min-h-screen bg-base-100 font-body">
        <div class="mx-auto max-w-5xl px-4 py-8 sm:px-6 lg:px-8">

            <nav aria-label="パンくず" class="mb-6">
                <ol class="flex flex-wrap items-center gap-1.5 text-xs text-muted">
                    <li><a href="{{ route('bikes.index') }}" class="hover:text-accent-text hover:underline">MotoHub</a></li>
                    <li aria-hidden="true">/</li>
                    <li><a href="{{ route('parts.index') }}" class="hover:text-accent-text hover:underline">パーツ</a></li>
                    <li aria-hidden="true">/</li>
                    <li class="font-bold text-ink" aria-current="page">{{ $manufacturer->name }}</li>
                </ol>
            </nav>

            <header class="mb-6">
                <h1 class="font-display text-2xl font-black text-ink sm:text-3xl">{{ $manufacturer->name }}の車種からパーツを探す</h1>
                <p class="mt-2 text-sm text-muted">車種を選ぶと、部位から部品を探せるパーツマップへ移動します（{{ number_format($models->count()) }}車種・掲載台数の多い順）。</p>
            </header>

            {{-- 品番が分かっているなら、車種を選ばずに価格比較へ行けるようにする --}}
            <div class="mb-6">
                @include('parts.partials.partnum_search')
            </div>

            @if($models->isEmpty())
                <p class="rounded-2xl border border-line bg-white px-5 py-8 text-center text-sm text-muted">登録されている車種がありません。</p>
            @else
                {{-- ★ grid-cols-1 を必ず書くこと。
                     書かないと暗黙の列が grid-auto-columns: auto（＝中身の幅）になり、
                     中の truncate（white-space: nowrap）のせいで
                     いちばん長い車種名が列幅を決めてしまう（375px で 442px になりページが横にずれた）。
                     grid-cols-1 は repeat(1, minmax(0, 1fr)) なので、列が画面幅に収まり truncate が効く。 --}}
                <ul class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach($models as $m)
                        <li>
                            {{-- モバイルは2行（車種名／排気量・掲載台数）、sm以上は1行で右寄せ --}}
                            <a href="{{ route('bikes.model_parts', [$manufacturer->slug, $m->slug]) }}"
                               class="flex min-h-[48px] flex-col justify-center gap-0.5 rounded-xl border border-line bg-white px-4 py-2.5 text-sm transition-colors hover:border-accent sm:flex-row sm:items-center sm:justify-between sm:gap-3">
                                <span class="min-w-0 truncate font-bold text-ink">{{ $m->display_label }}</span>
                                <span class="font-numeric text-xs text-muted sm:shrink-0 sm:text-right">
                                    @if($m->displacement){{ $m->displacement }}cc @endif
                                    @if($m->active_listings_count > 0)
                                        <span class="sm:block">掲載{{ number_format($m->active_listings_count) }}台</span>
                                    @endif
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif

            <div class="mt-8">
                <a href="{{ route('parts.index') }}" class="inline-flex min-h-[44px] items-center rounded-full border border-line bg-white px-5 text-sm font-bold text-ink transition-colors hover:border-accent">
                    パーツのトップへ戻る
                </a>
            </div>
        </div>
    </div>
</x-layout>
