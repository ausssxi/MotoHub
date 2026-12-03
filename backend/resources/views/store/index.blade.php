{{--
    ストア一覧（/store）。config/store.php の商品だけを出す。

    ★ 価格・在庫はモールから取りに行かない。price_label はconfigに手で書いた表示用の文字列。
    ★ 販売中が1件も無いときは「準備中」の見せ方に戻す（薄い商品一覧を出さない）。
--}}
<x-layout>
    <x-slot:title>MotoHub ストア｜分解・清掃した部品を販売中 | MotoHub</x-slot:title>
    <x-slot:metaDescription>MotoHubで分解・清掃した中古パーツを、ヤフオク・メルカリで販売しています。作業内容と注意事項をそのまま載せています。</x-slot:metaDescription>

    @unless($hasOnSale)
        {{-- 出品が無いあいだは検索結果に出さない。リンクは辿らせる --}}
        <x-slot:robotsMeta>noindex, follow</x-slot:robotsMeta>
    @endunless

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <div class="min-h-screen bg-base-100 font-body">

        <section class="bg-ink text-base-100">
            <div class="mx-auto max-w-5xl px-4 py-14 sm:px-6 lg:px-8">
                <p class="font-numeric text-sm font-bold text-accent">
                    04 @unless($hasOnSale)· COMING SOON @endunless
                </p>
                <h1 class="mt-3 font-display text-3xl font-black leading-tight sm:text-4xl">MotoHub ストア</h1>
                <p class="mt-5 max-w-2xl text-[15px] leading-loose text-muted-300">
                    MotoHubで分解・清掃した部品を、ヤフオク・メルカリで販売しています。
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
                        パーツを探す
                    </a>
                </div>
            </div>
        </section>

        <section class="mx-auto max-w-5xl px-4 py-12 sm:px-6 lg:px-8">
            @if($items->isEmpty())
                <div class="rounded-2xl border border-line bg-white px-6 py-12 text-center">
                    <p class="text-sm font-bold text-ink">現在、出品中の商品はありません</p>
                    <p class="mt-2 text-sm leading-loose text-muted">
                        手を入れた部品ができたら、ここで紹介します。作業の記録は先に公開しています。
                    </p>
                    <a href="{{ route('blog.index') }}"
                       class="mt-6 inline-flex min-h-[44px] items-center rounded-full bg-ink px-6 text-sm font-bold text-base-100 transition-colors hover:bg-ink-700">
                        作業記録を見る
                    </a>
                </div>
            @else
                <h2 class="mb-6 font-display text-2xl font-black text-ink">出品中・販売実績</h2>

                <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach($items as $item)
                        <a href="{{ route('store.show', $item['slug']) }}"
                           class="group flex flex-col overflow-hidden rounded-2xl border border-line bg-white transition-colors hover:border-accent">
                            <span class="relative block aspect-[4/3] overflow-hidden bg-base-200">
                                @if($item['images'] !== [])
                                    {{-- 縦位置の写真でも切らない（商品の全体が見えることを優先） --}}
                                    <img src="{{ $item['images'][0] }}" alt="{{ $item['title'] }}"
                                         class="h-full w-full object-contain transition-transform duration-500 group-hover:scale-105"
                                         loading="lazy" decoding="async">
                                @else
                                    <span class="flex h-full w-full items-center justify-center text-xs text-muted">写真を準備中</span>
                                @endif

                                <span class="absolute left-0 top-0 rounded-br-xl px-2.5 py-1 text-xs font-bold
                                             {{ $item['is_on_sale'] ? 'bg-accent text-ink' : 'bg-ink text-base-100' }}">
                                    {{ $item['status_label'] }}
                                </span>
                            </span>

                            <span class="flex flex-1 flex-col gap-1.5 p-4">
                                <span class="text-[15px] font-bold leading-relaxed text-ink">{{ $item['title'] }}</span>
                                @if($item['subtitle'] !== '')
                                    <span class="text-xs leading-relaxed text-muted">{{ $item['subtitle'] }}</span>
                                @endif
                                @if($item['price_label'] !== '')
                                    <span class="mt-auto pt-2 font-numeric text-lg font-bold {{ $item['is_on_sale'] ? 'text-ink' : 'text-muted' }}">
                                        {{ $item['price_label'] }}
                                    </span>
                                @endif
                            </span>
                        </a>
                    @endforeach
                </div>

                <p class="mt-8 text-xs leading-loose text-muted">
                    購入・お支払い・発送は各モールの取引ルールに従います。価格は出品時点のもので、最新はモール側の出品ページをご確認ください。
                </p>
            @endif
        </section>
    </div>
</x-layout>
