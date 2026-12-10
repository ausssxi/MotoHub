{{--
    車種のパーツページ（/bikes/{メーカー}/{車種}/parts）。

    上：パーツマップ（側面図の部位をタップ → その部位の部品一覧）
    下：確認済みパーツ（model_parts の verified 行。無ければセクションごと出ない）

    ★ 「適合」と出すのは model_fitments / model_parts の verified 行だけ。
      推測で適合を作らない。確認済みデータが無い部品は、バッジを付けずに検索リンクだけ置く
      （2026-12-07 に「未登録」「要確認」のバッジは出すのをやめた）。
    ★ 価格・在庫はDBに持たない。リンクは App\Support\MallSearchLink が組み立てる。
    ★ JSなしでも全部位が読めるよう、下にアコーディオンの全件一覧を出す。
    ★ Blade のコメント内でもディレクティブは展開される。アットマーク付きの語を書かないこと
      （JSON-LD は PHPブロックで組んで json_encode する）。
--}}
@php
    $modelLabel = trim(($model->manufacturer->name ?? '').' '.$model->display_label);

    $kindLabels = ['oem' => '純正', 'aftermarket' => '社外', 'standard' => '規格品'];

    $breadcrumbLd = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'MotoHub', 'item' => route('bikes.index')],
            ['@type' => 'ListItem', 'position' => 2, 'name' => $modelLabel, 'item' => route('bikes.model_detail', [$model->manufacturer->slug, $model->slug])],
            ['@type' => 'ListItem', 'position' => 3, 'name' => 'パーツ', 'item' => route('bikes.model_parts', [$model->manufacturer->slug, $model->slug])],
        ],
    ];
@endphp

<x-layout>
    <x-slot:title>{{ $modelLabel }} のパーツ・品番一覧 | MotoHub</x-slot:title>
    <x-slot:metaDescription>{{ $modelLabel }}のパーツを部位から探せます。{{ $partsCount > 0 ? 'MotoHubが実物とパーツリストで確認した品番'.number_format($partsCount).'点つき。' : '' }}タイヤ・プラグ・バッテリーなどを型式つきで検索できます。</x-slot:metaDescription>

    @unless($hasVerified)
        {{-- 確認済みの適合が1件も無いページは検索結果に出さない（薄いページを量産しない） --}}
        <x-slot:robotsMeta>noindex, follow</x-slot:robotsMeta>
    @endunless

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <div class="min-h-screen bg-base-100 font-body">
        <div class="mx-auto max-w-5xl px-4 py-8 sm:px-6 lg:px-8">

            {{-- パンくず --}}
            <nav aria-label="パンくず" class="mb-6">
                <ol class="flex flex-wrap items-center gap-1.5 text-xs text-muted">
                    <li><a href="{{ route('bikes.index') }}" class="hover:text-accent-text hover:underline">MotoHub</a></li>
                    <li aria-hidden="true">/</li>
                    <li><a href="{{ route('bikes.model_detail', [$model->manufacturer->slug, $model->slug]) }}" class="hover:text-accent-text hover:underline">{{ $modelLabel }}</a></li>
                    <li aria-hidden="true">/</li>
                    <li class="font-bold text-ink" aria-current="page">パーツ</li>
                </ol>
            </nav>

            <header class="mb-6">
                <h1 class="font-display text-2xl font-black leading-tight text-ink sm:text-3xl">
                    {{ $modelLabel }} のパーツ・品番
                </h1>
                <p class="mt-3 text-sm leading-loose text-muted">
                    バイクの絵から部位を選び、部品の行を開くと、楽天市場・Yahoo!ショッピングの商品が出ます。
                    「適合」はMotoHubが確認した情報です。<strong class="font-bold text-ink">購入前に商品ページの適合表もご確認ください。</strong>
                </p>
                @if($modelCode)
                    {{-- 型式は表示だけ。検索語には入れない（入れると0件になりやすい） --}}
                    <p class="mt-2 font-numeric text-xs text-muted">型式：{{ $modelCode }}</p>
                @endif
                @if($lastVerifiedAt)
                    <p class="mt-1 font-numeric text-xs text-muted">品番の最終確認日：{{ \Illuminate\Support\Carbon::parse($lastVerifiedAt)->format('Y/m/d') }}</p>
                @endif
            </header>

            {{-- ===== パーツマップ（側面図 → 部位） ===== --}}
            <section aria-labelledby="parts-map-title" class="mb-10">
                <h2 id="parts-map-title" class="sr-only">部位から探す</h2>

                <div class="rounded-2xl border border-line bg-white p-4 sm:p-6">
                    <div class="relative mx-auto aspect-[360/200] w-full max-w-[680px] text-ink" data-body-type="{{ $bodyType }}">
                        <x-dynamic-component :component="'bike-silhouette.'.$bodyType" class="h-full w-full" />

                        {{-- ホットスポット。44px以上のタップ領域。JSなしでも下の一覧へ飛ぶ --}}
                        @foreach($zones as $zone)
                            @php $pos = $hotspots[$zone['key']] ?? null; @endphp
                            @if($pos)
                                {{-- タップ領域は44px（透明）。見た目の丸は小さくして絵を隠さない --}}
                                <a href="#zone-{{ $zone['key'] }}" title="{{ $zone['label'] }}"
                                   class="group absolute flex h-11 w-11 -translate-x-1/2 -translate-y-1/2 items-center justify-center"
                                   style="left: {{ round($pos[0] / 360 * 100, 2) }}%; top: {{ round($pos[1] / 200 * 100, 2) }}%;"
                                   aria-label="{{ $zone['label'] }}の部品へ">
                                    <span class="flex h-5 w-5 items-center justify-center rounded-full border-2 bg-white shadow-sm transition-transform group-hover:scale-125
                                                 {{ $zone['verified'] ? 'border-accent' : 'border-base-400' }}" aria-hidden="true">
                                        <span class="h-2 w-2 rounded-full {{ $zone['verified'] ? 'bg-accent' : 'bg-base-400' }}"></span>
                                    </span>
                                </a>
                            @endif
                        @endforeach
                    </div>

                    <p class="mt-3 text-center text-xs text-muted">
                        丸をタップすると、その部位の部品一覧へ移動します
                        <span class="ml-2 inline-flex items-center gap-1">
                            <span class="inline-block h-2.5 w-2.5 rounded-full bg-accent"></span>適合データあり
                        </span>
                    </p>
                </div>

                {{-- 部位の一覧（JSなしで全部読める。SEOのテキストもここに残る） --}}
                <div class="mt-6 space-y-3">
                    @foreach($zones as $zone)
                        <details id="zone-{{ $zone['key'] }}" class="scroll-mt-20 overflow-hidden rounded-2xl border border-line bg-white" open>
                            <summary class="flex min-h-[52px] cursor-pointer list-none items-center justify-between gap-3 px-5 py-3">
                                <span class="min-w-0 truncate font-display text-base font-bold text-ink">{{ $zone['label'] }}</span>
                                {{-- ★ 見出しのバッジは1つだけ（その部位の品番の合計）。
                                     モバイルでも1行に収まるよう、shrink-0 で縮めずに並べる。
                                     0件のときは何も出さない。 --}}
                                <span class="flex shrink-0 items-center gap-2">
                                    @if(!empty($zone['part_number_count']))
                                        <span class="shrink-0 rounded-full bg-accent px-2.5 py-0.5 text-[11px] font-bold text-ink">品番 {{ $zone['part_number_count'] }}件</span>
                                    @endif
                                    <i data-lucide="chevron-down" class="h-4 w-4 text-muted"></i>
                                </span>
                            </summary>

                            <div class="border-t border-line">
                                {{-- 部品の行。開くとその場に商品リストが入る（開いたときだけAPIを呼ぶ） --}}
                                @foreach($zone['items'] as $item)
                                    <details class="border-b border-line last:border-b-0"
                                             x-data="partProducts('{{ route('bikes.model_part_items', [$model->manufacturer->slug, $model->slug, $item['zone'], $item['index']]) }}')"
                                             x-on:toggle="if ($el.open) load()">
                                        <summary class="flex min-h-[56px] cursor-pointer list-none flex-col gap-2 px-5 py-4 sm:flex-row sm:items-start sm:justify-between">
                                            <div class="min-w-0">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="text-sm font-bold text-ink">{{ $item['label'] }}</span>

                                                    {{-- ★ 「要確認」「未登録」は出さない（データが無い行には何も付けない）。
                                                         付けるのは「適合」（MotoHub確認済み）と「スペック表記」だけ --}}
                                                    @if(in_array($item['status'], [
                                                        \App\Services\Bike\PartZoneService::STATUS_FITMENT,
                                                        \App\Services\Bike\PartZoneService::STATUS_SPEC,
                                                    ], true))
                                                        <span class="rounded-full px-2.5 py-0.5 text-[11px] font-bold
                                                            @if($item['status'] === \App\Services\Bike\PartZoneService::STATUS_FITMENT) bg-accent text-ink
                                                            @else border border-line text-muted @endif">
                                                            {{ $item['badge'] }}
                                                        </span>
                                                    @endif

                                                    {{-- 自動で集めた品番があることを、行を閉じたままでも分かるようにする。
                                                         押すと行が開いて、品番の一覧までスクロールする（下の requestScroll）。
                                                         色は「適合（MotoHub確認済み）」のオレンジと区別する --}}
                                                    @if(!empty($item['ebay_count']))
                                                        <span x-on:click="requestScroll()"
                                                              class="rounded-full bg-ink-700 px-2.5 py-0.5 text-[11px] font-bold text-base-100">
                                                            純正品番 {{ $item['ebay_count'] }}件
                                                        </span>
                                                    @endif
                                                    @if(!empty($item['shop_count']))
                                                        <span x-on:click="requestScroll()"
                                                              class="rounded-full border border-ink-500 px-2.5 py-0.5 text-[11px] font-bold text-ink">
                                                            社外適合 {{ $item['shop_count'] }}件
                                                        </span>
                                                    @endif
                                                </div>

                                                @if($item['value'] !== '')
                                                    {{-- MotoHubが確認した品番がある行は、そちらを出す（自動収集はバッジだけ）。
                                                         品番ページがある品番はリンクにする（粘度・タイヤサイズは value_code が無いので文字のまま）。
                                                         ★ summary の中の <a> は、押したときに行が開かないよう click.stop を付ける --}}
                                                    <p class="mt-1 font-numeric text-sm font-bold text-ink">
                                                        @if($item['value_url'] ?? null)
                                                            <a href="{{ $item['value_url'] }}" x-on:click.stop
                                                               class="underline decoration-dotted hover:text-accent-text">{{ $item['value'] }}</a>
                                                        @else
                                                            {{ $item['value'] }}
                                                        @endif
                                                    </p>
                                                @elseif(!empty($item['ebay_top_mpn']))
                                                    {{-- 確認済みが無い行は、いちばん出品数の多い純正品番を1つ出す。
                                                         品番ページがあればリンク、無ければ押すと行が開く（これまでどおり） --}}
                                                    <p class="mt-1 font-numeric text-sm font-bold text-ink">
                                                        @if($item['ebay_top_url'] ?? null)
                                                            <a href="{{ $item['ebay_top_url'] }}" x-on:click.stop
                                                               class="underline decoration-dotted hover:text-accent-text">{{ $item['ebay_top_mpn'] }}</a>
                                                        @else
                                                            <span x-on:click="requestScroll()">{{ $item['ebay_top_mpn'] }}</span>
                                                        @endif
                                                        @if($item['ebay_top_more'] > 0)<span x-on:click="requestScroll()" class="text-xs font-bold text-muted">ほか{{ $item['ebay_top_more'] }}件</span>@endif
                                                    </p>
                                                @endif
                                                @if($item['note'])
                                                    <p class="mt-1 text-xs leading-relaxed text-muted">{{ $item['note'] }}</p>
                                                @endif
                                            </div>

                                            <span class="inline-flex shrink-0 items-center gap-1 self-start rounded-full border border-line bg-base-100 px-3 py-1.5 text-xs font-bold text-ink">
                                                商品を見る
                                                <i data-lucide="chevron-down" class="h-3.5 w-3.5 text-muted"></i>
                                            </span>
                                        </summary>

                                        {{-- 読み込み中・失敗（JSがあるときだけ出る） --}}
                                        <div x-show="loading" x-cloak class="border-t border-line bg-base-100 px-5 py-4 text-xs text-muted">
                                            商品を読み込んでいます…
                                        </div>
                                        <div x-show="failed" x-cloak class="border-t border-line bg-base-100 px-5 py-4 text-xs leading-relaxed text-muted">
                                            商品情報を取得できませんでした。少し待ってから、もう一度開いてみてください。
                                        </div>

                                        {{-- サーバが返したHTMLの断片（商品リスト）がここに入る。
                                             バッジ・品番から開いたときは、ここまでスクロールする --}}
                                        <div x-html="html" x-ref="parts"></div>

                                        {{-- 検索リンクはリストの下に小さく残す。JSなしでもここから探せる --}}
                                        <div class="border-t border-line px-5 py-3">
                                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px]">
                                                @foreach($item['links'] as $link)
                                                    <a href="{{ $link['url'] }}"
                                                       @if($link['external']) target="_blank" rel="noopener sponsored" @endif
                                                       data-part-click="{{ $link['key'] }}"
                                                       data-part-zone="{{ $item['zone'] }}"
                                                       data-part-key="{{ $item['key'] }}"
                                                       class="{{ $loop->first ? 'font-bold text-accent-text' : 'text-muted' }} hover:text-accent-text hover:underline">
                                                        {{ $link['label'] }}
                                                    </a>
                                                @endforeach
                                            </div>
                                            <p class="mt-1 font-numeric text-[11px] leading-relaxed text-muted">
                                                検索語：{{ $item['query'] }}
                                                @if(!empty($item['fallback']))
                                                    <br>0件のときは
                                                    <a href="{{ $item['fallback']['links'][0]['url'] }}"
                                                       class="font-bold text-accent-text hover:underline">「{{ $item['fallback']['query'] }}」だけで探す</a>
                                                @endif
                                            </p>
                                        </div>
                                    </details>
                                @endforeach
                            </div>
                        </details>
                    @endforeach
                </div>

                <p class="mt-4 text-xs leading-loose text-muted">
                    「適合」はMotoHubが確認した情報です。購入前に商品ページの適合表もご確認ください。
                    バッジが付いていない部品は、検索の入口だけを置いています（適合を保証するものではありません）。
                    「スペック表記」はメーカー公表値で、実車をご確認ください。
                </p>
            </section>

            {{-- ===== 確認済みパーツ（model_parts）。0件ならこのセクションごと出ない ===== --}}
            @if($partsCount > 0)
                <h2 class="mb-4 font-display text-xl font-black text-ink">MotoHubが確認した品番（{{ number_format($partsCount) }}点）</h2>
            @endif

            @foreach($groups as $group)
                <section class="mb-8" aria-labelledby="system-{{ $group['key'] }}">
                    <h2 id="system-{{ $group['key'] }}" class="mb-3 font-display text-lg font-bold text-ink">{{ $group['label'] }}</h2>

                    <div class="overflow-x-auto rounded-2xl border border-line bg-white">
                        <table class="w-full min-w-[640px] text-sm">
                            <thead>
                                <tr class="border-b border-line text-left text-xs text-muted">
                                    <th scope="col" class="px-4 py-3 font-bold">部品</th>
                                    <th scope="col" class="px-4 py-3 font-bold">品番</th>
                                    <th scope="col" class="px-4 py-3 font-bold">区分</th>
                                    <th scope="col" class="px-4 py-3 font-bold">数量</th>
                                    <th scope="col" class="px-4 py-3 font-bold">適合</th>
                                    <th scope="col" class="px-4 py-3 font-bold">探す</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($group['parts'] as $part)
                                    <tr class="border-b border-line last:border-b-0 align-top">
                                        <td class="px-4 py-3">
                                            <span class="block font-bold text-ink">{{ $part->name_ja }}</span>
                                            @if($part->name_en)
                                                <span class="block text-xs text-muted">{{ $part->name_en }}</span>
                                            @endif
                                            @if($part->note_public)
                                                <span class="mt-1 block text-xs leading-relaxed text-muted">{{ $part->note_public }}</span>
                                            @endif
                                            @if($part->blogPost && $part->blogPost->status === 'published')
                                                <a href="{{ route('blog.show', $part->blogPost->slug) }}"
                                                   class="mt-1.5 inline-flex items-center gap-1 text-xs font-bold text-accent-text hover:underline">
                                                    <i data-lucide="wrench" class="h-3 w-3"></i>
                                                    この部品を使った作業記録
                                                </a>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3">
                                            {{-- 品番ページ（/parts/number/{品番}）がある品番はリンクにする。
                                                 無い品番は文字のまま（404へのリンクを作らない）。内部リンクなので rel は付けない --}}
                                            @if(isset($verifiedPartUrls[$part->part_number]))
                                                <a href="{{ $verifiedPartUrls[$part->part_number] }}"
                                                   class="font-numeric font-bold text-ink underline decoration-dotted hover:text-accent-text">{{ $part->part_number }}</a>
                                            @else
                                                <span class="font-numeric font-bold text-ink">{{ $part->part_number }}</span>
                                            @endif
                                            <span class="mt-0.5 block text-xs text-muted">{{ $part->maker }}</span>
                                            @if(!empty($part->spec))
                                                <span class="mt-0.5 block text-xs text-muted">
                                                    @foreach($part->spec as $k => $v){{ $k }}: {{ is_array($v) ? implode('/', $v) : $v }}@if(!$loop->last) / @endif @endforeach
                                                </span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-xs text-muted">{{ $kindLabels[$part->kind] ?? $part->kind }}</td>
                                        <td class="px-4 py-3 font-numeric text-xs text-muted">{{ $part->quantity }}</td>
                                        <td class="px-4 py-3 text-xs leading-relaxed text-muted">
                                            @if($part->frame_code === '' && $part->year_range === '')
                                                <span>全年式</span>
                                            @else
                                                @if($part->frame_code !== ''){{ $part->frame_code }}@endif
                                                @if($part->year_range !== '')<span class="block">{{ $part->year_range }}</span>@endif
                                            @endif
                                        </td>
                                        <td class="px-4 py-3">
                                            {{-- 価格・在庫は持たないので、品番で価格比較ページへ送る（内部リンク）。
                                                 ★ parts.search は JSON API なのでリンクしない。
                                                 ★ 品番は keyword ではなく partnum で送る。そうすると比較ページ側で
                                                   当日スナップショットが効き（APIを叩き直さない）、品番バッジ・
                                                   純正の絞り込みも使える。品番の形でない値は keyword のまま
                                                   （判定は App\Support\PartNumber::compareParams）。 --}}
                                            <a href="{{ route('parts.compare', \App\Support\PartNumber::compareParams($part->part_number, ['ref' => 'model-parts'])) }}"
                                               class="inline-flex min-h-[36px] items-center rounded-full bg-base-100 px-3 text-xs font-bold text-ink transition-colors hover:text-accent-text">
                                                品番で探す
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    {{-- 根拠（パーツリスト等）。行ごとに持っているが、系統の下にまとめて出す --}}
                    @php
                        $sources = $group['parts']
                            ->flatMap(fn ($p) => [
                                ['name' => $p->source_1_name, 'url' => $p->source_1_url],
                                ['name' => $p->source_2_name, 'url' => $p->source_2_url],
                            ])
                            ->filter(fn ($s) => ! empty($s['name']))
                            ->unique('name')
                            ->values();
                    @endphp
                    @if($sources->isNotEmpty())
                        <p class="mt-2 px-1 text-xs text-muted">
                            出典：
                            @foreach($sources as $s)
                                @if(!empty($s['url']))
                                    <a href="{{ $s['url'] }}" rel="nofollow noopener" target="_blank" class="hover:text-accent-text hover:underline">{{ $s['name'] }}</a>
                                @else
                                    {{ $s['name'] }}
                                @endif
                                @if(!$loop->last) ／ @endif
                            @endforeach
                        </p>
                    @endif
                </section>
            @endforeach

            {{-- 社外品の適合（ショップ記載・自動収集）。データが無い車種はセクションごと出さない --}}
            @if(!empty($aftermarketFitments))
                @include('bikes.partials.aftermarket_fitments', ['aftermarketFitments' => $aftermarketFitments])
            @endif

            {{-- eBayで出品中の品番（自動収集）。データが無い車種はセクションごと出さない --}}
            @if(!empty($ebayParts))
                @include('bikes.partials.ebay_parts', ['ebayParts' => $ebayParts])
            @endif

            <div class="mt-10 flex flex-wrap gap-3">
                <a href="{{ route('bikes.model_detail', [$model->manufacturer->slug, $model->slug]) }}"
                   class="inline-flex min-h-[44px] items-center rounded-full border border-line bg-white px-5 text-sm font-bold text-ink transition-colors hover:border-accent">
                    {{ $modelLabel }} の車種ページへ
                </a>
                <a href="{{ route('parts.index') }}"
                   class="inline-flex min-h-[44px] items-center rounded-full border border-line bg-white px-5 text-sm font-bold text-ink transition-colors hover:border-accent">
                    パーツを探す
                </a>
            </div>
        </div>
    </div>

    {{--
        部品の行を開いたときだけ、その部品の商品リスト（HTMLの断片）を取りにいく。
        ・ページ表示では1件も呼ばない（1ページに33部品あるのでまとめて叩けない）
        ・一度読んだ行は再取得しない。失敗した行は閉じて開き直せば再試行する
        ・組み立て済みのHTMLを差し込むだけ（JS側でマークアップを作らない）
    --}}
    {{--
        どの部品の「見る」ボタン・検索リンクが押されたかを記録する。
        ・リンクはそのまま開く（preventDefault しない）。記録は sendBeacon で別送り
        ・送るのは車種ID・部位・部品・モール・並び順だけ（個人を特定する情報は送らない）
        ・失敗しても何もしない（リンクの動きに影響させない）
    --}}
    <script>
        (function () {
            var endpoint = @json(route('api.part_click'));
            var token = @json(csrf_token());
            var modelId = @json($model->id);

            document.addEventListener('click', function (event) {
                var link = event.target.closest('a[data-part-click]');
                if (!link || !navigator.sendBeacon) return;

                try {
                    var payload = JSON.stringify({
                        _token: token,
                        bike_model_id: modelId,
                        zone_key: link.getAttribute('data-part-zone'),
                        part_key: link.getAttribute('data-part-key'),
                        mall: link.getAttribute('data-part-click'),
                        position: link.getAttribute('data-part-position'),
                    });
                    navigator.sendBeacon(endpoint, new Blob([payload], { type: 'application/json' }));
                } catch (e) {
                    // 記録できなくてもリンクは普通に開く
                }
            }, true);
        })();

        document.addEventListener('alpine:init', function () {
            Alpine.data('partProducts', function (url) {
                return {
                    html: '',
                    loaded: false,
                    loading: false,
                    failed: false,
                    // 品番のバッジ・品番そのものから開いたときだけ、品番の一覧までスクロールする
                    scrollAfterLoad: false,
                    load: function () {
                        if (this.loaded || this.loading) return;
                        this.loading = true;
                        this.failed = false;

                        var self = this;
                        fetch(url, { headers: { 'X-Requested-With': 'fetch' } })
                            .then(function (res) {
                                if (!res.ok) throw new Error('HTTP ' + res.status);
                                return res.text();
                            })
                            .then(function (text) {
                                self.html = text;
                                self.loaded = true;
                                if (self.scrollAfterLoad) self.scrollToParts();
                            })
                            .catch(function () {
                                self.failed = true;
                            })
                            .then(function () {
                                self.loading = false;
                            });
                    },
                    /**
                     * バッジ・品番が押された。
                     * 押すと details が開く（summary の既定の動き）ので、
                     * 読み込みが終わってからスクロールする。既に読み込み済みならすぐスクロールする。
                     * ★ 開いている行で押すと閉じるので、閉じたときはスクロールしない。
                     */
                    requestScroll: function () {
                        this.scrollAfterLoad = true;

                        var self = this;
                        setTimeout(function () {
                            if (!self.$el.open) {
                                self.scrollAfterLoad = false;

                                return;
                            }
                            if (self.loaded) self.scrollToParts();
                        }, 0);
                    },
                    scrollToParts: function () {
                        this.scrollAfterLoad = false;

                        var target = this.$refs.parts;
                        if (!target || !target.scrollIntoView) return;

                        target.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    },
                };
            });
        });
    </script>

    <script type="application/ld+json">{!! json_encode($breadcrumbLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
</x-layout>
