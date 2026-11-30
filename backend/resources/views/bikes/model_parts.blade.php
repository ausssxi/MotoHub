{{--
    車種の確認済みパーツ（/bikes/{メーカー}/{車種}/parts）。

    出しているのは model_parts の verified 行だけ（0件なら Controller が404）。
    価格・在庫はDBに持たないので、購入導線は品番での横断検索（/parts/search）へ内部リンクする。

    ★ Blade のコメント内でもディレクティブは展開される。アットマーク付きの語を書かないこと
      （JSON-LD は PHPブロックで組んで json_encode する）。
--}}
@php
    $modelLabel = trim(($model->manufacturer->name ?? '').' '.($model->display_name ?: $model->name));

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
    <x-slot:metaDescription>{{ $modelLabel }}の部品と品番{{ number_format($partsCount) }}点。MotoHubが実物とパーツリストで確認した品番だけを載せています。</x-slot:metaDescription>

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
                    実物とパーツリストで確認した品番だけを載せています（{{ number_format($partsCount) }}点）。
                    年式・型式で品番が変わることがあります。<strong class="font-bold text-ink">購入前に必ず現車と照合してください。</strong>
                </p>
                @if($lastVerifiedAt)
                    <p class="mt-2 font-numeric text-xs text-muted">最終確認日：{{ \Illuminate\Support\Carbon::parse($lastVerifiedAt)->format('Y/m/d') }}</p>
                @endif
            </header>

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
                                            <span class="font-numeric font-bold text-ink">{{ $part->part_number }}</span>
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
                                            {{-- 価格・在庫は持たないので、品番で横断検索へ送る（内部リンク） --}}
                                            <a href="{{ route('parts.search', ['keyword' => $part->part_number]) }}"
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

    <script type="application/ld+json">{!! json_encode($breadcrumbLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
</x-layout>
