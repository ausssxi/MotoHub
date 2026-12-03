{{--
    ストア商品の詳細（/store/{slug}）。中身は config/store.php が唯一の正。

    ★ Product の構造化データは入れない（価格は外部モールで変わるため、誤った価格を出さない）。
    ★ SOLD・終了は購入ボタンを出さず noindex（古い情報を検索結果に残さない）。
    ★ 外部リンクは target="_blank" rel="noopener sponsored"。
--}}
<x-layout>
    <x-slot:title>{{ $item['title'] }}｜MotoHub ストア</x-slot:title>
    <x-slot:metaDescription>{{ \Illuminate\Support\Str::limit($item['summary'] !== '' ? $item['summary'] : $item['subtitle'], 110) }}</x-slot:metaDescription>

    @unless($item['is_on_sale'])
        {{-- 販売が終わったものは検索結果に残さない --}}
        <x-slot:robotsMeta>noindex, follow</x-slot:robotsMeta>
    @endunless

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <div class="min-h-screen bg-base-100 font-body">
        <div class="mx-auto max-w-4xl px-4 py-8 sm:px-6 lg:px-8">

            {{-- パンくず --}}
            <nav aria-label="パンくず" class="mb-6">
                <ol class="flex flex-wrap items-center gap-1.5 text-xs text-muted">
                    <li><a href="{{ route('bikes.index') }}" class="hover:text-accent-text hover:underline">MotoHub</a></li>
                    <li aria-hidden="true">/</li>
                    <li><a href="{{ route('store.index') }}" class="hover:text-accent-text hover:underline">ストア</a></li>
                    <li aria-hidden="true">/</li>
                    <li class="font-bold text-ink" aria-current="page">{{ $item['title'] }}</li>
                </ol>
            </nav>

            {{-- 写真（スマホは横スワイプ） --}}
            @if($item['images'] !== [])
                <div class="-mx-4 flex snap-x snap-mandatory gap-3 overflow-x-auto px-4 pb-2 sm:mx-0 sm:px-0">
                    {{-- ★ 縦位置・横位置が混ざるので object-contain。商品写真を切らない。
                           高さを固定して横スクロールの行を揃える。 --}}
                    @foreach($item['images'] as $i => $image)
                        <img src="{{ $image }}" alt="{{ $item['title'] }}（写真{{ $i + 1 }}）"
                             class="h-[300px] w-auto max-w-[85%] shrink-0 snap-center rounded-2xl border border-line bg-base-200 object-contain sm:h-[420px] sm:max-w-[60%]"
                             loading="{{ $i === 0 ? 'eager' : 'lazy' }}" decoding="async">
                    @endforeach
                </div>
            @else
                {{-- 画像が1枚も無いとき。PCで間延びしないよう高さを決め打ちにする --}}
                <div class="flex h-56 w-full items-center justify-center rounded-2xl border border-line bg-base-200 text-xs text-muted sm:h-72">
                    写真を準備中
                </div>
            @endif

            <header class="mt-6">
                <span class="inline-block rounded-full px-3 py-1 text-xs font-bold
                             {{ $item['is_on_sale'] ? 'bg-accent text-ink' : 'bg-ink text-base-100' }}">
                    {{ $item['status_label'] }}
                </span>

                <h1 class="mt-3 font-display text-2xl font-black leading-tight text-ink sm:text-3xl">{{ $item['title'] }}</h1>

                @if($item['subtitle'] !== '')
                    <p class="mt-2 text-sm text-muted">{{ $item['subtitle'] }}</p>
                @endif

                @if($item['price_label'] !== '')
                    <p class="mt-4 font-numeric text-2xl font-bold {{ $item['is_on_sale'] ? 'text-ink' : 'text-muted' }}">
                        {{ $item['price_label'] }}
                    </p>
                @endif

                @if($item['summary'] !== '')
                    <p class="mt-4 text-[15px] leading-loose text-ink">{{ $item['summary'] }}</p>
                @endif
            </header>

            {{-- 購入ボタン（links があるモールだけ）。SOLD・終了では出さない --}}
            @if($item['is_on_sale'] && $item['links'] !== [])
                <div class="mt-7 flex flex-wrap gap-3">
                    @foreach($item['links'] as $link)
                        <a href="{{ $link['url'] }}" target="_blank" rel="noopener sponsored"
                           class="inline-flex min-h-[52px] items-center gap-2 rounded-full bg-accent px-7 text-[15px] font-bold text-ink transition-transform hover:scale-[1.02] active:scale-100">
                            <i data-lucide="{{ $link['icon'] }}" class="h-4 w-4"></i>
                            {{ $link['label'] }}
                        </a>
                    @endforeach
                </div>
            @elseif(! $item['is_on_sale'])
                <p class="mt-7 rounded-2xl border border-line bg-white px-5 py-4 text-sm font-bold text-muted">
                    この商品は販売を終了しました（{{ $item['status_label'] }}）。
                </p>
            @endif

            @if($item['work_done'] !== [])
                <section class="mt-10">
                    <h2 class="font-display text-xl font-black text-ink">作業内容</h2>
                    <ul class="mt-3 space-y-2">
                        @foreach($item['work_done'] as $work)
                            <li class="flex gap-2.5 rounded-2xl border border-line bg-white px-5 py-3 text-sm leading-relaxed text-ink">
                                <i data-lucide="check" class="mt-0.5 h-4 w-4 shrink-0 text-accent-text"></i>
                                <span>{{ $work }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if($item['notes'] !== [])
                <section class="mt-8">
                    <h2 class="font-display text-xl font-black text-ink">注意事項</h2>
                    <ul class="mt-3 space-y-2">
                        @foreach($item['notes'] as $note)
                            <li class="flex gap-2.5 rounded-2xl bg-base-200 px-5 py-3 text-sm leading-relaxed text-ink">
                                <i data-lucide="alert-triangle" class="mt-0.5 h-4 w-4 shrink-0 text-accent-text"></i>
                                <span>{{ $note }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if($posts->isNotEmpty())
                <section class="mt-10">
                    <h2 class="font-display text-xl font-black text-ink">この部品の作業記録</h2>
                    <div class="mt-4 grid gap-4 sm:grid-cols-3">
                        @foreach($posts as $post)
                            <a href="{{ route('blog.show', $post->slug) }}"
                               class="flex flex-col overflow-hidden rounded-2xl border border-line bg-white transition-colors hover:border-accent">
                                @if($post->getEyecatchUrl())
                                    <img src="{{ $post->getEyecatchUrl() }}" alt="{{ $post->title }}"
                                         class="aspect-[1200/630] w-full object-cover" loading="lazy" decoding="async">
                                @else
                                    <span class="flex aspect-[1200/630] w-full items-center justify-center bg-base-200 text-xs text-muted">記録</span>
                                @endif
                                <span class="flex flex-col gap-1.5 p-4">
                                    @if($post->series)
                                        <span class="text-xs font-bold text-accent-text">{{ $post->series->title }}</span>
                                    @endif
                                    <span class="text-sm font-bold leading-relaxed text-ink">{{ $post->title }}</span>
                                </span>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif

            <div class="mt-10 flex flex-wrap gap-3">
                @if($bikeModel && $bikeModel->manufacturer)
                    <a href="{{ route('bikes.model_detail', [$bikeModel->manufacturer->slug, $bikeModel->slug]) }}"
                       class="inline-flex min-h-[44px] items-center rounded-full border border-line bg-white px-5 text-sm font-bold text-ink transition-colors hover:border-accent">
                        {{ trim(($bikeModel->manufacturer->name ?? '').' '.($bikeModel->display_name ?: $bikeModel->name)) }} の車種ページ
                    </a>
                @endif
                <a href="{{ route('store.index') }}"
                   class="inline-flex min-h-[44px] items-center rounded-full border border-line bg-white px-5 text-sm font-bold text-ink transition-colors hover:border-accent">
                    ストアの一覧へ
                </a>
            </div>

            <p class="mt-8 text-xs leading-loose text-muted">
                購入・お支払い・発送は各モールの取引ルールに従います。価格・在庫は出品ページの表示が最新です。
                @if($item['listed_at'])
                    <span class="mt-1 block font-numeric">出品日：{{ $item['listed_at'] }}@if($item['sold_at']) ／ 販売終了：{{ $item['sold_at'] }}@endif</span>
                @endif
            </p>
        </div>
    </div>
</x-layout>
