<x-layout>
    <x-slot:title>MotoHub ストア（準備中） | MotoHub</x-slot:title>
    <x-slot:metaDescription>OH済みキャブ、リユースパーツを準備しています。MotoHubが自分の手で分解・清掃・調整した部品をお届けする予定です。</x-slot:metaDescription>
    {{-- まだ商品が無い準備中ページなので検索結果には出さない。リンクは辿らせる --}}
    <x-slot:robotsMeta>noindex, follow</x-slot:robotsMeta>

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <div class="min-h-screen bg-base-100 font-body">

        {{-- 準備中の告知 --}}
        <section class="bg-ink text-base-100">
            <div class="mx-auto max-w-4xl px-4 py-16 sm:px-6 lg:px-8">
                <p class="font-numeric text-sm font-bold text-accent">04 · COMING SOON</p>
                <h1 class="mt-3 font-display text-3xl font-black leading-tight sm:text-4xl">
                    MotoHub ストア
                </h1>
                <p class="mt-5 max-w-2xl text-[15px] leading-loose text-muted-300">
                    OH済みキャブ・リユースパーツを準備しています。<br class="hidden sm:block">
                    手を入れて、よみがえらせた部品をお届けする予定です。
                </p>

                <div class="mt-8 flex flex-wrap gap-3">
                    <a href="{{ route('blog.index') }}"
                       class="inline-flex min-h-[48px] items-center gap-2 rounded-full bg-base-100 px-6 text-[15px] font-bold text-ink transition-colors hover:bg-base-200">
                        <i data-lucide="wrench" class="h-4 w-4"></i>
                        作業記録を見る
                    </a>
                    <a href="{{ route('parts.index') }}"
                       class="inline-flex min-h-[48px] items-center gap-2 rounded-full border border-ink-600 px-6 text-[15px] font-bold text-base-100 transition-colors hover:border-accent hover:text-accent">
                        <i data-lucide="search" class="h-4 w-4"></i>
                        いまはパーツを探す
                    </a>
                </div>
            </div>
        </section>

        {{-- 何を準備しているか（創作しない。指示書にある範囲だけ） --}}
        <section class="mx-auto max-w-4xl px-4 py-14 sm:px-6 lg:px-8">
            <h2 class="font-display text-2xl font-black text-ink">準備しているもの</h2>
            <div class="mt-6 grid gap-4 sm:grid-cols-2">
                <div class="rounded-2xl border border-line bg-white p-6">
                    <h3 class="font-display text-lg font-bold text-ink">OH済みキャブレター</h3>
                    <p class="mt-2 text-sm leading-relaxed text-muted">
                        分解・清掃・調整まで済ませたキャブレター。[TODO: 説明]
                    </p>
                </div>
                <div class="rounded-2xl border border-line bg-white p-6">
                    <h3 class="font-display text-lg font-bold text-ink">リユースパーツ</h3>
                    <p class="mt-2 text-sm leading-relaxed text-muted">
                        部品取り車から外して状態を確認した中古部品。[TODO: 説明]
                    </p>
                </div>
            </div>

            {{-- 作業記録への導線（ストアの中身は、この作業の延長にある） --}}
            <div class="mt-10 rounded-2xl bg-ink p-8 text-base-100">
                <h2 class="font-display text-xl font-black">作業記録</h2>
                <p class="mt-2 text-sm leading-loose text-muted-300">
                    実際に分解して確かめた品番と、ハマった所まで。MotoHubが自分の手で直した記録です。
                </p>
                <div class="mt-5 flex flex-wrap gap-2">
                    @php
                        // 存在するタグだけをチップにする（無いタグへのリンクで404を出さない）
                        $chipSlugs = collect(config('worklog.chips', []))->pluck('tag')->filter()->all();
                        $existingChipSlugs = $chipSlugs === []
                            ? []
                            : \App\Models\BlogTag::whereIn('slug', $chipSlugs)->pluck('slug')->all();
                    @endphp
                    <a href="{{ route('blog.index') }}"
                       class="rounded-full bg-accent px-4 py-2 text-[13px] font-bold text-ink">すべて</a>
                    @foreach(config('worklog.chips', []) as $chip)
                        @if(in_array($chip['tag'], $existingChipSlugs, true))
                            <a href="{{ route('blog.tag', ['slug' => $chip['tag']]) }}"
                               class="rounded-full bg-ink-700 px-4 py-2 text-[13px] font-bold text-base-200 transition-colors hover:text-accent">{{ $chip['label'] }}</a>
                        @endif
                    @endforeach
                    {{-- 絶版車チップの近くに、絶版バイク一覧への導線も置く --}}
                    <a href="{{ route('bikes.discontinued') }}"
                       class="rounded-full bg-ink-700 px-4 py-2 text-[13px] font-bold text-base-200 transition-colors hover:text-accent">絶版バイクを探す</a>
                </div>
            </div>
        </section>
    </div>
</x-layout>
