{{--
    トップページ（新UI・4本柱）。

    構成は docs/new-ui-design-ref/Main.dc.html（PC）/ Mobile.dc.html（スマホ）の順。
      1. 検索（黒背景・4タブ）        5. 作業記録
      2. 今日のMotoHub（オレンジ帯）  6. 最近見た車種／見た車種の新着（localStorage）
      3. MotoHubでできること（4本柱） 7. その他のコンテンツ
      4. 今日の中古バイク（4タブ）    8. フッター

    ★ H1は1つだけ。title / metaDescription / JSON-LD は維持（文言のみ新しくした）。
    ★ 検索タブはAlpineで切り替えるが、JSが無くても「バイク」検索は素のGETで動く
      （非バイク用の入力は disabled で出荷し、Alpineが有効化する）。
    ★ 柱の定義は config/nav.php、その他は config/nav.php + config/games.php が正。
--}}
<x-layout>
    <x-slot:title>MotoHub - 中古・新車バイク一括検索</x-slot:title>
    <x-slot:metaDescription>MotoHubは全国{{ number_format($totalListings) }}台以上の中古・新車バイクを一括検索できるバイクポータルサイト。価格比較、車種判定AI、39,000件のバイク駐車場マップなど、バイク選びに必要な全てが揃います。</x-slot:metaDescription>

    <x-slot:modifiedTime>{{ now()->toIso8601String() }}</x-slot:modifiedTime>

    <x-slot:scripts>
        <script src="{{ asset('js/search/suggest.js') }}?v={{ asset_buster(public_path('js/search/suggest.js')) }}"></script>
        {{-- 「あなたが見た車種の新着」再訪フック（記録があれば #viewed-models-widget に描画） --}}
        <script src="{{ asset('js/viewed-models.js') }}?v={{ asset_buster(public_path('js/viewed-models.js')) }}" defer></script>

        {{-- 閲覧履歴の描画（manager.js は layout.blade.php で読み込み済み） --}}
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                if (window.HistoryManager) {
                    const bodyLoggedIn = document.body.dataset.loggedIn === 'true';
                    const metaLoggedIn = document.querySelector('meta[name="auth-check"]')?.content === 'true';
                    const isLoggedIn = bodyLoggedIn || metaLoggedIn;

                    HistoryManager.init(isLoggedIn).then(() => {
                        HistoryManager.render('top-history-widget').then(() => {
                            const widget = document.getElementById('top-history-widget');
                            if (widget && widget.children.length > 0) {
                                document.getElementById('top-history-section').classList.remove('hidden');
                            }
                        });
                    });
                }
            });
        </script>
    </x-slot:scripts>

    <x-slot:navigation>
        <x-navigation :showSearch="false" />
    </x-slot:navigation>

    <div class="bg-base-100 font-body text-ink">

        {{-- ===================================================== --}}
        {{-- 1. 検索（黒背景・4タブ）                                --}}
        {{-- ===================================================== --}}
        <section class="bg-ink text-base-100"
                 x-data="{
                     tab: 'bikes',
                     tabs: [
                         { key: 'bikes', label: 'バイク', action: '{{ route('bikes.search') }}', placeholder: '車種名・メーカー・キーワード（例：SR400、CB400SF）', hint: '全国の販売店の在庫をまとめて検索します' },
                         { key: 'map',   label: 'マップ', action: '{{ route('parking.name-search') }}', placeholder: '駐車場名・地名で探す（例：新宿駅）', hint: '駐車場を名前・地名で探します。地図から探すならライダーズマップへ' },
                         { key: 'parts', label: 'パーツ', action: '{{ route('parts.index') }}', placeholder: '部品名か車種名（例：マフラー、GT750）', hint: '楽天・Yahoo!から部品の価格を横断して探します' },
                         { key: 'store', label: 'ストア', action: '', placeholder: 'OH済みキャブ・リユースパーツ（準備中）', hint: 'オープンしたらお知らせします' }
                     ],
                     get cur() { return this.tabs.find(t =&gt; t.key === this.tab) || this.tabs[0]; }
                 }">
            <div class="mx-auto max-w-7xl px-4 py-10 sm:px-6 sm:py-14 lg:px-8" id="search-container">

                <h1 class="font-display text-xl font-bold leading-relaxed sm:text-[26px]">
                    中古バイク・マップ・パーツをまとめて検索
                </h1>

                {{-- 検索の種類（4タブ）
                     ★ min-h はタブの高さ(44px)+pb-1 の先取り。x-for で後から生えるため、
                       確保しておかないと下のフォームが押し下げられて CLS が出る。 --}}
                <div role="tablist" aria-label="検索の種類" class="mt-6 flex min-h-[48px] gap-2 overflow-x-auto pb-1">
                    <template x-for="def in tabs" x-bind:key="def.key">
                        <button type="button" role="tab" x-on:click="tab = def.key"
                                x-bind:aria-selected="tab === def.key ? 'true' : 'false'"
                                x-bind:class="tab === def.key ? 'bg-accent text-ink' : 'bg-ink-700 text-base-200'"
                                class="min-h-[44px] shrink-0 rounded-full px-5 text-sm font-bold transition-colors"
                                x-text="def.label"></button>
                    </template>
                    {{-- JS無効時：タブは出さず「バイク検索」として機能させる（下のフォームが素で動く） --}}
                    <noscript>
                        <span class="inline-flex min-h-[44px] items-center rounded-full bg-accent px-5 text-sm font-bold text-ink">バイク</span>
                    </noscript>
                </div>

                {{-- 検索フォーム。action / 入力名 をタブで差し替える --}}
                <form method="GET" id="search-form" autocomplete="off"
                      action="{{ route('bikes.search') }}"
                      x-bind:action="cur.action"
                      x-on:submit="if (tab === 'store') $event.preventDefault()"
                      class="relative mt-4 max-w-[880px]">
                    <div class="flex flex-wrap gap-2 rounded-2xl bg-base-100 p-2">
                        {{-- バイク／パーツ用（name=keyword）。既定で有効なのでJS無しでもバイク検索が動く --}}
                        <input type="text" name="keyword" id="search-input"
                               placeholder="車種名・メーカー・キーワード（例：SR400、CB400SF）"
                               x-bind:placeholder="cur.placeholder"
                               x-bind:disabled="tab !== 'bikes' && tab !== 'parts'"
                               x-show="tab === 'bikes' || tab === 'parts'"
                               class="min-w-0 flex-1 border-0 bg-transparent px-4 py-4 text-base text-ink outline-none placeholder:text-muted focus:ring-0 sm:text-lg">

                        {{-- マップ用（name=q → 駐車場名検索）。JS無効時は disabled のままで送信されない --}}
                        <input type="text" name="q" disabled style="display:none" x-cloak
                               x-bind:placeholder="cur.placeholder"
                               x-bind:disabled="tab !== 'map'"
                               x-show="tab === 'map'"
                               class="min-w-0 flex-1 border-0 bg-transparent px-4 py-4 text-base text-ink outline-none placeholder:text-muted focus:ring-0 sm:text-lg">

                        <button type="submit"
                                x-bind:disabled="tab === 'store'"
                                class="flex min-h-[56px] items-center justify-center gap-2.5 rounded-xl bg-ink px-8 text-base font-bold text-base-100 transition-colors hover:bg-ink-700 disabled:opacity-40">
                            <i data-lucide="search" class="h-5 w-5"></i>
                            検索
                        </button>
                    </div>

                    {{-- サジェスト（suggest.js が描画。バイクタブのときだけ出す） --}}
                    <div x-show="tab === 'bikes'">
                        <div id="suggest-results" class="absolute left-0 right-0 top-full z-[110] mt-2 hidden overflow-hidden rounded-2xl border border-line bg-white text-left shadow-2xl">
                            <div id="suggest-list" class="max-h-[400px] overflow-y-auto py-2"></div>
                        </div>
                    </div>
                </form>

                <p class="mt-4 text-[13px] text-muted-400" x-text="cur.hint">全国の販売店の在庫をまとめて検索します</p>

                {{-- ストアタブのときだけ、準備中ページへの導線を出す --}}
                <p x-show="tab === 'store'" x-cloak class="mt-3">
                    <a href="{{ route('store.index') }}" class="text-[13px] font-bold text-accent hover:underline">ストア（準備中）について →</a>
                </p>
                {{-- マップタブのときだけ、地図そのものへの導線を出す --}}
                <p x-show="tab === 'map'" x-cloak class="mt-3">
                    <a href="{{ route('riders.map') }}" class="text-[13px] font-bold text-accent hover:underline">地図から探す（ライダーズマップ） →</a>
                </p>

                {{-- トレンドタグ＋主要メーカー（検索窓の下に小さく）
                     ★ $popularTags は ListingSearchService::getPopularTags() の「文字列の配列」。
                       オブジェクトではないので ['tag' => $tag] のまま渡す（旧トップと同じ契約）。 --}}
                @if(! empty($popularTags) || $manufacturers->isNotEmpty())
                <div class="mt-7 space-y-2.5">
                    @if(! empty($popularTags))
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="mr-1 text-[11px] font-bold text-muted-400">トレンド</span>
                        @foreach($popularTags as $tag)
                            <a href="{{ route('bikes.search', ['tag' => $tag]) }}"
                               class="rounded-full border border-ink-600 px-3 py-1 text-[12px] font-medium text-base-200 transition-colors hover:border-accent hover:text-accent">
                                #{{ $tag }}
                            </a>
                        @endforeach
                    </div>
                    @endif

                    @if($manufacturers->isNotEmpty())
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="mr-1 text-[11px] font-bold text-muted-400">メーカー</span>
                        @foreach($manufacturers as $maker)
                            <a href="{{ route('bikes.search', ['manufacturer_id' => $maker->id]) }}"
                               class="rounded-full border border-ink-600 px-3 py-1 text-[12px] font-medium text-base-200 transition-colors hover:border-accent hover:text-accent">
                                {{ $maker->name }}
                            </a>
                        @endforeach
                    </div>
                    @endif
                </div>
                @endif
            </div>
        </section>

        {{-- ===================================================== --}}
        {{-- 2. 今日のMotoHub（オレンジ帯）                          --}}
        {{-- ===================================================== --}}
        <section aria-label="今日のMotoHub" class="bg-accent text-ink">
            <div class="mx-auto grid max-w-7xl grid-cols-2 gap-4 px-4 py-5 sm:px-6 lg:grid-cols-4 lg:px-8">
                @php
                    $todayStats = [
                        ['label' => '掲載バイク', 'value' => $totalListings, 'url' => route('bikes.search')],
                        ['label' => '本日値下げ', 'value' => $priceDropCount, 'url' => route('bikes.price_drops')],
                        ['label' => '新着', 'value' => $newListingsCount, 'url' => route('bikes.new_arrivals')],
                        ['label' => '前日に売れた', 'value' => $todaySoldCount, 'url' => route('ranking.index')],
                    ];
                @endphp
                @foreach($todayStats as $stat)
                    <a href="{{ $stat['url'] }}" class="block text-ink hover:opacity-80">
                        <span class="block text-xs font-bold">{{ $stat['label'] }}</span>
                        <span class="mt-0.5 block font-numeric text-2xl font-bold tabular-nums sm:text-3xl">
                            {{ number_format($stat['value']) }}<span class="font-body text-sm"> 台</span>
                        </span>
                    </a>
                @endforeach
            </div>
        </section>

        {{-- ===================================================== --}}
        {{-- 3. MotoHubでできること（4本柱）                         --}}
        {{-- ===================================================== --}}
        <section class="mx-auto max-w-7xl px-4 pb-10 pt-14 sm:px-6 sm:pt-16 lg:px-8">
            <h2 class="font-display text-2xl font-black sm:text-[28px]">MotoHubでできること</h2>

            <div class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:gap-5">
                @foreach(\App\Support\Nav::pillars() as $i => $pillar)
                    @php
                        // パーツ＝黒カード＋NEW、ストア＝点線＋COMING SOON（設計リファレンスどおり）
                        $isDark = ($pillar['key'] ?? '') === 'parts';
                        $isSoon = ! empty($pillar['coming_soon']);
                    @endphp
                    <div class="flex min-h-[260px] flex-col gap-3.5 rounded-[20px] p-6 lg:min-h-[300px] lg:p-7
                                {{ $isDark ? 'bg-ink text-base-100' : 'bg-white' }}
                                {{ $isSoon ? 'border border-dashed border-base-400' : ($isDark ? '' : 'border border-line') }}">
                        <span class="font-numeric text-sm font-bold {{ $isDark ? 'text-accent' : 'text-accent-text' }}">
                            {{ str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) }}@if(!empty($pillar['badge'])) · {{ $pillar['badge'] }}@endif
                        </span>

                        <a href="{{ route($pillar['route']) }}" class="font-display text-2xl font-black {{ $isDark ? 'text-base-100 hover:text-accent' : 'text-ink hover:text-accent-text' }}">
                            {{ $pillar['label'] }}
                        </a>

                        <p class="text-sm leading-loose {{ $isDark ? 'text-muted-300' : 'text-muted' }}">{{ $pillar['lead'] }}</p>

                        <div class="mt-auto flex flex-col gap-2 text-sm font-bold">
                            @foreach($pillar['links'] as $link)
                                <a href="{{ route($link['route'], $link['params'] ?? []) }}"
                                   class="{{ $isDark ? 'text-base-100 hover:text-accent' : 'text-ink hover:text-accent-text' }}">
                                    {{ $link['label'] }} →
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- ===================================================== --}}
        {{-- 4. 今日の中古バイク（4タブ・タブはリンク）               --}}
        {{-- ===================================================== --}}
        <section aria-labelledby="today-bikes-title" class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
            <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
                <h2 id="today-bikes-title" class="font-display text-2xl font-black sm:text-[28px]">今日の中古バイク</h2>

                {{-- タブ＝リンク。表示中の1タブだけをサーバで算出している（JS不要） --}}
                <div class="flex flex-wrap gap-2" role="tablist" aria-label="車両の種類">
                    @foreach(\App\Http\Controllers\Bike\BikeController::TODAY_TABS as $key => $def)
                        <a href="{{ route('bikes.index', ['tab' => $key]) }}#today-bikes-title"
                           @if($todayTab === $key) aria-current="page" @endif
                           class="min-h-[40px] rounded-full px-4 py-2.5 text-[13px] font-bold transition-colors
                                  {{ $todayTab === $key ? 'bg-ink text-base-100' : 'border border-base-300 text-ink hover:border-accent' }}">
                            {{ $def['label'] }}
                        </a>
                    @endforeach
                </div>
            </div>

            @if($todayListings->isNotEmpty())
                <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                    @foreach($todayListings as $listing)
                        <x-top-listing-card :listing="$listing"
                                            :badge="$todayTab === 'bargains' && $listing->top_percent_off ? '-'.$listing->top_percent_off.'%' : null" />
                    @endforeach
                </div>

                <a href="{{ route(\App\Http\Controllers\Bike\BikeController::TODAY_TABS[$todayTab]['all_route']) }}"
                   class="mt-5 inline-block text-sm font-bold text-ink hover:text-accent-text">
                    {{ \App\Http\Controllers\Bike\BikeController::TODAY_TABS[$todayTab]['all_label'] }} →
                </a>
            @else
                <p class="rounded-2xl border border-line bg-white px-5 py-8 text-center text-sm text-muted">
                    今日はまだ該当する車両がありません。
                    <a href="{{ route(\App\Http\Controllers\Bike\BikeController::TODAY_TABS[$todayTab]['all_route']) }}"
                       class="font-bold text-accent-text hover:underline">{{ \App\Http\Controllers\Bike\BikeController::TODAY_TABS[$todayTab]['all_label'] }} →</a>
                </p>
            @endif
        </section>

        {{-- ===================================================== --}}
        {{-- 5. 作業記録（記事が無ければセクションごと非表示）         --}}
        {{-- ===================================================== --}}
        @if($worklogPosts->isNotEmpty())
        <section aria-labelledby="worklog-title" class="mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
            {{-- ★ スマホは縦積み。flex-1 / flex-[2] をブレークポイント無しで当てると、
                   狭い幅でも横2分割のままになり見出しが1文字ずつ折れる。 --}}
            <div class="flex flex-col gap-8 rounded-[28px] bg-ink p-7 text-base-100 lg:flex-row lg:gap-10 lg:p-10">

                <div class="min-w-0 lg:flex-1 lg:basis-80">
                    <h2 id="worklog-title" class="font-display text-2xl font-black sm:text-[28px]">作業記録</h2>
                    <p class="mt-3 text-[15px] leading-loose text-muted-300">
                        実際に分解して確かめた品番と、ハマった所まで。MotoHubが自分の手で直した記録です。
                    </p>

                    <div class="mt-6 flex flex-wrap gap-2">
                        @foreach($worklogChips as $i => $chip)
                            <a href="{{ $chip['url'] }}"
                               class="rounded-full px-3.5 py-2 text-[13px] font-bold transition-colors
                                      {{ $i === 0 ? 'bg-accent text-ink' : 'bg-ink-700 text-base-200 hover:text-accent' }}">
                                {{ $chip['label'] }}
                            </a>
                        @endforeach
                        {{-- 「絶版車」チップの近くに絶版バイク一覧への導線も置く --}}
                        <a href="{{ route('bikes.discontinued') }}"
                           class="rounded-full bg-ink-700 px-3.5 py-2 text-[13px] font-bold text-base-200 transition-colors hover:text-accent">
                            絶版バイクを探す
                        </a>
                    </div>

                    <a href="{{ route('blog.index') }}"
                       class="mt-7 inline-flex min-h-[48px] items-center rounded-full bg-base-100 px-6 text-[15px] font-bold text-ink transition-colors hover:bg-base-200">
                        作業記録をすべて見る
                    </a>
                </div>

                <div class="grid min-w-0 gap-4 sm:grid-cols-2 lg:flex-[2] lg:basis-[520px] lg:grid-cols-3">
                    @foreach($worklogPosts as $post)
                        <a href="{{ route('blog.show', $post->slug) }}"
                           class="flex flex-col overflow-hidden rounded-2xl bg-ink-800 text-base-100 transition-colors hover:bg-ink-700">
                            @if($post->getEyecatchUrl())
                                <img src="{{ $post->getEyecatchUrl() }}" alt="{{ $post->title }}"
                                     class="aspect-[1200/630] w-full object-cover" loading="lazy" decoding="async">
                            @else
                                <span class="flex aspect-[1200/630] w-full items-center justify-center bg-ink-600 text-xs text-muted-400">[カバー写真]</span>
                            @endif
                            <span class="flex flex-col gap-1.5 p-4">
                                @if($post->series)
                                    <span class="text-xs font-bold text-accent">{{ $post->series->title }}</span>
                                @endif
                                <span class="text-[15px] font-bold leading-relaxed">{{ $post->title }}</span>
                                <span class="text-xs text-muted-400">→ 記事を読む</span>
                            </span>
                        </a>
                    @endforeach
                </div>
            </div>
        </section>
        @endif

        {{-- ===================================================== --}}
        {{-- 6. localStorage のパーソナル枠（JS描画・SEO非対象）       --}}
        {{-- ===================================================== --}}

        {{-- あなたが見た車種の新着。記録があるユーザーにのみ viewed-models.js が描画 --}}
        <section id="viewed-models-section" class="mx-auto hidden max-w-7xl px-4 pb-4 pt-6 sm:px-6 lg:px-8">
            <div class="mb-5 flex items-end justify-between gap-4">
                <h2 class="font-display text-xl font-black">あなたが見た車種の新着</h2>
                <button type="button" id="viewed-models-clear" class="text-xs font-bold text-muted hover:text-ink">履歴をクリア</button>
            </div>
            <div id="viewed-models-widget" class="-mx-2 flex snap-x snap-mandatory gap-4 overflow-x-auto px-2 pb-4 sm:mx-0 sm:px-0"></div>
        </section>

        {{-- 最近見た車両 --}}
        <section id="top-history-section" class="mx-auto hidden max-w-7xl px-4 pb-4 pt-6 sm:px-6 lg:px-8">
            <div class="mb-5">
                <h2 class="font-display text-xl font-black">最近見た車両</h2>
            </div>
            <div id="top-history-widget" class="scrollbar-hide -mx-2 flex snap-x snap-mandatory gap-4 overflow-x-auto px-2 pb-4 sm:mx-0 sm:px-0"></div>
        </section>

        {{-- ===================================================== --}}
        {{-- 7. その他のコンテンツ（トップからの内部リンクを確保）     --}}
        {{-- ===================================================== --}}
        <section id="others" class="mx-auto max-w-7xl px-4 pb-20 pt-10 sm:px-6 lg:px-8">
            <h2 class="font-display text-2xl font-black sm:text-[28px]">その他のコンテンツ</h2>
            <p class="mb-7 mt-2 text-sm text-muted">今までのコンテンツは、ぜんぶここに残しています。</p>

            <x-other-menu variant="columns" />
        </section>
    </div>
</x-layout>
