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

            @if($models->isEmpty())
                <p class="rounded-2xl border border-line bg-white px-5 py-8 text-center text-sm text-muted">登録されている車種がありません。</p>
            @else
                <ul class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach($models as $m)
                        <li>
                            <a href="{{ route('bikes.model_parts', [$manufacturer->slug, $m->slug]) }}"
                               class="flex min-h-[48px] items-center justify-between gap-3 rounded-xl border border-line bg-white px-4 py-2.5 text-sm transition-colors hover:border-accent">
                                <span class="min-w-0 truncate font-bold text-ink">{{ $m->display_name ?: $m->name }}</span>
                                <span class="shrink-0 text-right font-numeric text-xs text-muted">
                                    @if($m->displacement){{ $m->displacement }}cc @endif
                                    @if($m->active_listings_count > 0)
                                        <span class="block">掲載{{ number_format($m->active_listings_count) }}台</span>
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
