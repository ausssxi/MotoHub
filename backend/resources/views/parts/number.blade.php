{{--
    品番ページ（/parts/number/{品番}）。

    ★ ここに出すのは全部DBから読んだもの。モールAPIは叩かない（502の再発を防ぐ）。
    ★ 価格は「取得した日の記録」。最新を見たい人は /parts/compare のボタンへ送る。
    ★ 入手性（A）とMotoHubの在庫（B）は、データが無いときは何も出さない。
--}}
<x-layout>
    <x-slot:title>{{ $page['code'] }} の適合車種・価格 | MotoHub</x-slot:title>

    <x-slot:metaDescription>
        品番 {{ $page['code'] }}（{{ $page['summary'] }}）が付く車種と、楽天市場・Yahoo!ショッピングの価格の記録。
    </x-slot:metaDescription>

    @unless($indexable)
        {{-- 適合車種や価格の記録が足りないページは検索結果に出さない（薄いページを量産しない） --}}
        <x-slot:robotsMeta>noindex, follow</x-slot:robotsMeta>
    @endunless

    <x-slot:canonical>{{ $canonical }}</x-slot:canonical>

    {{-- 自分で撮った写真があれば og:image に使う（モールの画像は使わない） --}}
    @if(($page['photos'] ?? []) !== [])
        <x-slot:ogImage>{{ $page['photos'][0]['url'] }}</x-slot:ogImage>
    @endif

    <x-slot:navigation>
        <x-navigation :showSearch="true" />
    </x-slot:navigation>

    {{--
        構造化データ（Product / BreadcrumbList）。中身はコントローラで組む（App\Support\PartStructuredData）。
        ★ noindex のページには出ない。価格は楽天・Yahoo!の純正だけ・円だけ（eBayは入れない）。
        ★ 根拠にしたGoogleの公式ドキュメントは PartStructuredData の冒頭にまとめてある。
    --}}
    @foreach(($jsonLd ?? []) as $schema)
    <script type="application/ld+json">
        {!! json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) !!}
    </script>
    @endforeach

    <div class="bg-gray-50 min-h-screen">
        {{-- ヘッダー --}}
        <section class="bg-gradient-to-r from-gray-900 to-gray-800 text-white py-8">
            <div class="max-w-5xl mx-auto px-4">
                <nav class="text-xs text-gray-400 mb-3">
                    <a href="{{ route('parts.index') }}" class="hover:text-white">パーツ</a>
                    <span class="mx-1">/</span>
                    <span>品番</span>
                </nav>
                <h1 class="text-xl sm:text-2xl font-black font-mono">{{ $page['code'] }}</h1>

                {{-- 見出しは PartSummary が組む1行。手で入れたメーカー・部品名があればそれを優先する
                     （商品名からの読み取りはモールの表記ゆれに弱い） --}}
                <div class="flex flex-wrap items-center gap-2 mt-2">
                    {{-- 部品の分類（手入力 → 品番の前半 → その他）。分からないものは出さない --}}
                    @if(($page['category']['key'] ?? 'other') !== 'other')
                    <span class="bg-white/15 text-white text-[10px] font-black px-2 py-0.5 rounded">{{ $page['category']['label'] }}</span>
                    @endif
                    <p class="text-gray-300 text-sm">{{ $page['summary'] }}</p>
                </div>

                @if($page['manual']['note'] ?? null)
                <p class="text-gray-400 text-xs mt-1">{{ $page['manual']['note'] }}</p>
                @endif
            </div>
        </section>

        <div class="max-w-5xl mx-auto px-4 py-6 space-y-6">

            {{-- 自分で撮った写真。ページのいちばん上に出す。
                 ★ モールの画像（楽天・Yahoo!・eBay）はここに混ぜない（商品カードの中だけ）。
                 ★ ?? [] は古い形のキャッシュを読んでしまったときの保険（cache_version は v5 に上げた） --}}
            @if(($page['photos'] ?? []) !== [])
            <section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
                <div class="flex items-center justify-between gap-3 mb-3 flex-wrap">
                    <h2 class="text-sm font-black text-gray-800">この品番の写真</h2>
                    <span class="text-[10px] font-black tracking-widest text-gray-400 uppercase">MotoHub撮影</span>
                </div>

                @php($main = $page['photos'][0])
                <img src="{{ $main['url'] }}" alt="{{ $page['code'] }} の写真"
                     @if($main['width'] && $main['height']) width="{{ $main['width'] }}" height="{{ $main['height'] }}" @endif
                     class="w-full max-h-[420px] object-contain rounded-lg bg-gray-50">

                @if(count($page['photos']) > 1)
                <ul class="mt-3 flex flex-wrap gap-2">
                    @foreach(array_slice($page['photos'], 1) as $photo)
                    <li>
                        <a href="{{ $photo['url'] }}" target="_blank">
                            <img src="{{ $photo['thumb'] }}" alt="" loading="lazy"
                                 class="h-20 w-20 object-contain rounded border border-gray-200 bg-gray-50">
                        </a>
                    </li>
                    @endforeach
                </ul>
                @endif
            </section>
            @endif

            {{-- 価格の記録 --}}
            <section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
                <h2 class="text-sm font-black text-gray-800 mb-3">価格</h2>

                @if($page['cheapest'] !== null)
                    {{-- 純正の最安を先に出す。社外・互換品のほうが安いことが普通にあるため、
                         全体の最安だけだと「純正の相場」と誤解される --}}
                    @if(($page['genuine_cheapest'] ?? null) !== null)
                        <div class="flex items-end gap-3 flex-wrap">
                            <span class="bg-gray-900 text-white text-[10px] font-black px-2 py-0.5 rounded">純正の最安</span>
                            <span class="text-3xl font-black text-green-600">&yen;{{ number_format($page['genuine_cheapest']) }}</span>
                        </div>
                        @if(($page['genuine_cheapest'] ?? null) !== $page['cheapest'])
                        <p class="text-xs text-gray-500 mt-2">
                            全体の最安は &yen;{{ number_format($page['cheapest']) }}（社外・互換品を含みます）
                        </p>
                        @endif
                    @else
                        <div class="flex items-end gap-3 flex-wrap">
                            <span class="text-3xl font-black text-gray-800">&yen;{{ number_format($page['cheapest']) }}</span>
                            <span class="text-xs text-gray-500">社外・互換品を含む最安です（純正は見つかりませんでした）</span>
                        </div>
                    @endif
                    <p class="text-xs text-gray-500 mt-1">
                        {{ $page['snapshot_date'] }} 時点・商品価格（送料は含みません）
                    </p>
                @else
                    <p class="text-sm text-gray-500">価格の記録はまだありません。</p>
                @endif

                {{-- 純正の最安の推移。3日分たまってから出す（config: history_min_days）。
                     ★ 楽天・Yahoo!のスナップショットだけ。eBayの価格は使わない（規約8.1(d)）。
                     ★ グラフはCSSの棒だけで描く（JSを読まない。shops/show の月別販売推移と同じ作り） --}}
                @php($trend = $page['history_genuine'] ?? [])
                @if(count($trend) >= (int) config('part_number_page.history_min_days', 3))
                    @php($trendMax = max(array_column($trend, 'price')))
                    @php($trendMin = min(array_column($trend, 'price')))
                    <div class="mt-5">
                        <h3 class="text-xs font-black text-gray-600 flex items-center gap-2">
                            純正の最安の推移
                            <span class="font-normal text-gray-400">{{ count($trend) }}日分</span>
                        </h3>
                        <p class="text-[11px] text-gray-400 mt-0.5 mb-2">
                            楽天市場・Yahoo!ショッピングで取得した、純正とみなせる商品の最安です。
                        </p>

                        <div class="flex items-end gap-0.5 h-20">
                            @foreach($trend as $point)
                                @php($ratio = $trendMax > 0 ? $point['price'] / $trendMax : 0)
                                <div class="flex-1 flex flex-col items-center justify-end gap-0.5"
                                     title="{{ $point['date'] }} ¥{{ number_format($point['price']) }}">
                                    <div class="w-full rounded-t-sm {{ $point['price'] === $trendMin ? 'bg-green-500' : 'bg-gray-300' }}"
                                         style="height: {{ max(round($ratio * 56), 3) }}px"></div>
                                </div>
                            @endforeach
                        </div>
                        <div class="flex items-center justify-between text-[10px] text-gray-400 mt-1">
                            <span>{{ $trend[0]['date'] }}</span>
                            <span>いちばん安い日 &yen;{{ number_format($trendMin) }} / 高い日 &yen;{{ number_format($trendMax) }}</span>
                            <span>{{ $trend[count($trend) - 1]['date'] }}</span>
                        </div>
                    </div>
                @endif

                @if(count($page['history']) > 1)
                    <div class="mt-4 overflow-x-auto">
                        <p class="text-[11px] text-gray-400 mb-1">全体の最安（社外・互換品を含む）の記録</p>
                        <table class="text-xs w-full min-w-[320px]">
                            <thead>
                                <tr class="text-gray-500 border-b border-gray-100">
                                    <th class="text-left py-1.5 pr-3 font-bold">日付</th>
                                    <th class="text-right py-1.5 font-bold">全体の最安</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach(array_slice($page['history'], 0, 10) as $row)
                                <tr class="border-b border-gray-50">
                                    <td class="py-1.5 pr-3 text-gray-600">{{ $row['date'] }}</td>
                                    <td class="py-1.5 text-right font-mono text-gray-800">&yen;{{ number_format($row['price']) }}</td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                {{-- 店ごとの価格（安い順・最安との差額）。
                     ★ 楽天・Yahoo!のスナップショットだけ。eBayの価格は集計・比較に使わない
                       （eBay API License Agreement 8.1(d)）。
                     ★ 1店しか無いときは差額が意味を持たないので出さない。
                     ★ ?? は古い形のキャッシュを読んでしまったときの保険（cache_version は v9） --}}
                @php($shops = $page['shops'] ?? ['rows' => [], 'shop_count' => 0])
                @if(count($shops['rows']) > 1)
                <div class="mt-5">
                    <h3 class="text-xs font-black text-gray-600 flex items-center gap-2">
                        店ごとの価格
                        <span class="font-normal text-gray-400">{{ $shops['shop_count'] }}店</span>
                        @if($page['snapshot_date'])
                        <span class="font-normal text-[10px] text-gray-400">{{ $page['snapshot_date'] }} 時点</span>
                        @endif
                    </h3>
                    <p class="text-[11px] text-gray-400 mt-0.5 mb-2">
                        楽天市場・Yahoo!ショッピングで取得したものです。純正と社外・互換品が混ざるので、行の印をご確認ください。
                    </p>

                    <div class="overflow-x-auto">
                        <table class="text-xs w-full min-w-[480px]">
                            <thead>
                                <tr class="text-gray-500 border-b border-gray-100">
                                    <th class="text-left py-1.5 pr-3 font-bold">店</th>
                                    <th class="text-left py-1.5 pr-3 font-bold">モール</th>
                                    <th class="text-right py-1.5 pr-3 font-bold">価格</th>
                                    <th class="text-right py-1.5 font-bold">最安との差</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($shops['rows'] as $row)
                                <tr class="border-b border-gray-50">
                                    <td class="py-1.5 pr-3">
                                        <span class="text-gray-800">{{ $row['shop'] }}</span>
                                        @if($row['is_genuine'])
                                        <span class="ml-1 bg-gray-900 text-white text-[10px] font-black px-1.5 py-0.5 rounded">純正</span>
                                        @else
                                        <span class="ml-1 border border-gray-300 text-gray-500 text-[10px] font-black px-1.5 py-0.5 rounded">社外</span>
                                        @endif
                                        @if($row['postage_included'])
                                        <span class="ml-1 text-[10px] text-gray-400">送料込み</span>
                                        @endif
                                    </td>
                                    <td class="py-1.5 pr-3 text-gray-500">{{ $row['mall_label'] }}</td>
                                    <td class="py-1.5 pr-3 text-right font-mono text-gray-800">&yen;{{ number_format($row['price']) }}</td>
                                    <td class="py-1.5 text-right font-mono {{ $row['diff'] > 0 ? 'text-gray-500' : 'text-green-600 font-bold' }}">
                                        {{ $row['diff'] > 0 ? '+¥'.number_format($row['diff']) : '最安' }}
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                @endif

                <a href="{{ $compareUrl }}"
                    class="mt-4 inline-flex items-center gap-1.5 bg-gray-900 hover:bg-gray-800 text-white text-xs font-bold px-4 py-2.5 rounded-lg transition-colors">
                    いまの価格を楽天・Yahoo!で見る
                </a>
            </section>

            {{-- 入手性（A）。データが無ければ何も出さない --}}
            @if($page['availability'])
            <section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
                <h2 class="text-sm font-black text-gray-800 mb-2">入手性</h2>
                <p class="text-sm text-gray-700">{{ $page['availability']['label'] }}</p>
                @if($page['availability']['note'] ?? null)
                <p class="text-xs text-gray-500 mt-1">{{ $page['availability']['note'] }}</p>
                @endif
            </section>
            @endif

            {{-- MotoHubの在庫（B）。データが無ければ何も出さない --}}
            @if($page['shop_items'] !== [])
            <section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
                <h2 class="text-sm font-black text-gray-800 mb-3">MotoHubで買う</h2>
                @foreach($page['shop_items'] as $item)
                <a href="{{ $item['url'] }}" class="block border border-gray-200 rounded-lg px-3 py-2.5 hover:border-gray-300">
                    <span class="text-sm font-bold text-gray-800">{{ $item['title'] }}</span>
                    <span class="text-sm font-black text-gray-900 ml-2">&yen;{{ number_format($item['price']) }}</span>
                </a>
                @endforeach
            </section>
            @endif

            {{-- 適合車種 --}}
            <section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
                <h2 class="text-sm font-black text-gray-800 mb-1">この品番が付く車種</h2>
                @if($page['shared'])
                    <p class="text-xs text-gray-500 mb-3">{{ count($page['models']) }}車種に共通の部品です。</p>
                @else
                    <p class="text-xs text-gray-500 mb-3">出品のタイトルとMotoHubの確認済みデータから集めています。</p>
                @endif

                @if($page['models'] === [])
                    <p class="text-sm text-gray-500">まだ分かっていません。</p>
                @else
                    {{-- 確かさを3段に分ける。合わないものも消さず「要確認」として理由つきで出す
                         （本当に複数世代で共通の品番があるため） --}}
                    @foreach([
                        'verified' => ['label' => 'MotoHubで確認済み', 'note' => '実物やパーツリストで確かめたものです。'],
                        'frame_match' => ['label' => '型式が一致', 'note' => 'この品番が使われる型式と、車種の型式が一致しています。'],
                        'unconfirmed' => ['label' => '要確認', 'note' => '出品のタイトルから拾ったもので、世代（型式）までは確かめていません。'],
                    ] as $tier => $meta)
                    @php($rows = array_values(array_filter($page['models'], fn ($m) => ($m['confidence'] ?? 'unconfirmed') === $tier)))
                    @if($rows !== [])
                    <div class="mt-3">
                        <h3 class="text-xs font-black text-gray-600 flex items-center gap-2">
                            @if($tier === 'verified')
                                <span class="bg-gray-900 text-white text-[10px] font-black px-1.5 py-0.5 rounded">{{ $meta['label'] }}</span>
                            @elseif($tier === 'frame_match')
                                <span class="bg-gray-100 text-gray-700 text-[10px] font-black px-1.5 py-0.5 rounded">{{ $meta['label'] }}</span>
                            @else
                                <span class="border border-gray-300 text-gray-500 text-[10px] font-black px-1.5 py-0.5 rounded">{{ $meta['label'] }}</span>
                            @endif
                            <span class="font-normal text-gray-400">{{ count($rows) }}車種</span>
                        </h3>
                        <p class="text-[11px] text-gray-400 mt-0.5 mb-2">{{ $meta['note'] }}</p>
                        <ul class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            @foreach($rows as $model)
                            <li class="border {{ $tier === 'unconfirmed' ? 'border-dashed border-gray-200' : 'border-gray-200' }} rounded-lg px-3 py-2.5">
                                <a href="{{ $model['url'] }}" class="text-sm font-bold {{ $tier === 'unconfirmed' ? 'text-gray-600' : 'text-gray-800' }} hover:text-blue-600">
                                    {{ $model['maker'] }} {{ $model['name'] }}
                                </a>
                                @if($model['confidence_note'] ?? null)
                                <p class="text-[11px] text-gray-500 mt-1">{{ $model['confidence_note'] }}</p>
                                @endif
                                <div class="flex items-center gap-2 mt-1">
                                    @if($model['parts_url'])
                                    <a href="{{ $model['parts_url'] }}" class="text-[11px] text-blue-600 hover:underline">パーツ・品番一覧</a>
                                    @endif
                                    @if($model['stock'] > 0)
                                    <span class="text-[11px] text-gray-400">中古 {{ number_format($model['stock']) }}台</span>
                                    @endif
                                </div>
                            </li>
                            @endforeach
                        </ul>
                    </div>
                    @endif
                    @endforeach
                @endif
            </section>

            {{-- 一緒に交換することが多い部品（手で紐付けたものだけ・双方向）。
                 ★ 自動推定はしない。0件なら枠ごと出さない。
                 ★ 出るのは品番ページを開けるものだけ（サービス側で絞ってある） --}}
            @if(($page['companions'] ?? []) !== [])
            <section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
                <h2 class="text-sm font-black text-gray-800 mb-1">一緒に交換することが多い部品</h2>
                <p class="text-xs text-gray-500 mb-3">MotoHubが手で紐付けたものです。</p>

                <ul class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    @foreach($page['companions'] as $companion)
                    <li class="border border-gray-200 rounded-lg px-3 py-2.5">
                        <a href="{{ $companion['url'] }}" class="font-mono text-sm font-bold text-gray-800 hover:text-blue-600 underline decoration-dotted">{{ $companion['code'] }}</a>
                        @if($companion['note'])
                        <p class="text-[11px] text-gray-500 mt-0.5">{{ $companion['note'] }}</p>
                        @endif
                    </li>
                    @endforeach
                </ul>
            </section>
            @endif

            {{-- この品番を使った記事（model_parts.blog_post_id）。公開済みの記事だけ --}}
            @if(($page['articles'] ?? []) !== [])
            <section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
                <h2 class="text-sm font-black text-gray-800 mb-1">この品番を使った記事</h2>
                <p class="text-xs text-gray-500 mb-3">MotoHubの作業記録です。</p>

                <ul class="divide-y divide-gray-100">
                    @foreach($page['articles'] as $article)
                    <li class="py-2.5">
                        <a href="{{ $article['url'] }}" class="text-sm font-bold text-gray-800 hover:text-blue-600">{{ $article['title'] }}</a>
                    </li>
                    @endforeach
                </ul>
            </section>
            @endif

            {{-- 同じ車種のほかの部品。品番ページ同士をつなぐ内部リンク。
                 ★ 送り元は「確認済み」「型式が一致」の車種だけ（要確認の車種からは送らない）。
                 ★ 出るのは品番ページを開ける品番だけ（サービス側で判定済み）。
                 ★ ?? [] は古い形のキャッシュを読んでしまったときの保険（cache_version は v3 に上げた） --}}
            @if(($page['related'] ?? []) !== [])
            <section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
                <h2 class="text-sm font-black text-gray-800 mb-1">同じ車種のほかの部品</h2>
                <p class="text-xs text-gray-500 mb-3">この品番が付く車種（確認済み・型式が一致）の、ほかの品番です。</p>

                <ul class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    @foreach($page['related'] as $related)
                    <li class="border border-gray-200 rounded-lg px-3 py-2.5">
                        <a href="{{ $related['url'] }}" class="font-mono text-sm font-bold text-gray-800 hover:text-blue-600 underline decoration-dotted">{{ $related['code'] }}</a>
                        @if($related['label'])
                        <span class="text-xs text-gray-600 ml-1.5">{{ $related['label'] }}</span>
                        @endif
                        @if($related['model'])
                        <p class="text-[11px] text-gray-400 mt-0.5">{{ $related['model'] }}</p>
                        @endif
                    </li>
                    @endforeach
                </ul>
            </section>
            @endif

            {{-- 商品（スナップショットから。ライブAPIは叩かない） --}}
            @if($page['products'] !== [])
            <section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
                <div class="flex items-center justify-between gap-3 mb-3 flex-wrap">
                    <h2 class="text-sm font-black text-gray-800">この品番の商品</h2>
                    <span class="text-[10px] font-black tracking-widest text-gray-400 uppercase">PR・広告</span>
                </div>
                <p class="text-xs text-gray-500 mb-3">{{ $page['snapshot_date'] }} 時点で取得したものです。価格・在庫は商品ページでご確認ください。</p>

                {{-- 純正と社外・互換品を分けて並べる。同じ品番でも別の商品なので、混ぜて安さだけ比べさせない --}}
                @foreach(['genuine' => '純正', 'aftermarket' => '社外・互換品'] as $group => $label)
                {{-- ?? [] は古い形のキャッシュを読んでしまったときの保険（キーを増やしたら
                     config の cache_version も上げること） --}}
                @php($rows = $page['products_'.$group] ?? [])
                @if($rows !== [])
                <h3 class="text-xs font-black text-gray-600 mt-3 mb-1 flex items-center gap-2">
                    {{ $label }}
                    <span class="font-normal text-gray-400">{{ count($rows) }}件</span>
                    @if($group === 'aftermarket')
                    <span class="font-normal text-[10px] text-gray-400">純正品番に「対応」と書かれた商品です。適合は商品ページでご確認ください</span>
                    @endif
                </h3>
                <ul class="divide-y divide-gray-100">
                    @foreach($rows as $item)
                    <li class="flex items-center gap-3 py-3">
                        <div class="shrink-0 w-14 h-14 bg-gray-100 rounded-lg overflow-hidden flex items-center justify-center">
                            @if($item['image'] ?? '')
                                <img src="{{ $item['image'] }}" alt="" class="w-full h-full object-contain p-1" loading="lazy">
                            @else
                                <span class="text-gray-300 text-xl">&#128295;</span>
                            @endif
                        </div>
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-1.5 flex-wrap mb-0.5">
                                @if(($item['mall'] ?? '') === 'yahoo')
                                    <span class="shrink-0 bg-blue-100 text-blue-600 text-[9px] font-black px-1.5 py-0.5 rounded">Yahoo!</span>
                                @else
                                    <span class="shrink-0 bg-red-100 text-red-600 text-[9px] font-black px-1.5 py-0.5 rounded">楽天</span>
                                @endif
                                @include('parts.partials.genuine_badge', ['isGenuine' => $item['is_genuine'] ?? false])
                                @include('parts.partials.shipping_badge', ['shipping' => $item['shipping'] ?? null])
                            </div>
                            <p class="text-xs font-bold text-gray-800 line-clamp-1">{{ $item['name'] }}</p>
                            <p class="text-[10px] text-gray-400">{{ $item['shop'] }}</p>
                        </div>
                        <div class="shrink-0 text-right flex flex-col items-end gap-1">
                            <span class="text-sm font-black text-gray-900">&yen;{{ number_format((int) $item['price']) }}</span>
                            <a href="{{ $item['url'] }}" target="_blank" rel="nofollow noopener noreferrer sponsored"
                                class="text-[10px] font-bold text-blue-600 hover:underline whitespace-nowrap">見る &rarr;</a>
                        </div>
                    </li>
                    @endforeach
                </ul>
                @endif
                @endforeach
            </section>
            @endif

            {{-- eBayの出品（6時間以内に確認したものだけ・平均や相場は出さない） --}}
            @if($page['ebay'] !== [])
            <section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
                <div class="flex items-center justify-between gap-3 mb-1 flex-wrap">
                    <h2 class="text-sm font-black text-gray-800">eBayで出品中</h2>

                    {{-- キャンペーンIDが入っているあいだはアフィリエイトリンクになるのでPR表記を出す --}}
                    @if(\App\Support\EbayAffiliate::enabled())
                    <span class="text-[10px] font-black tracking-widest text-gray-400 uppercase">PR・広告</span>
                    @endif
                </div>
                <p class="text-xs text-gray-500 mb-3">
                    eBay（アメリカ）の出品です。MotoHubは適合を確認していません。購入前に商品ページでご確認ください。
                </p>
                <ul class="divide-y divide-gray-100">
                    @foreach($page['ebay'] as $item)
                    <li class="flex items-center gap-3 py-3">
                        <div class="shrink-0 w-14 h-14 bg-gray-100 rounded-lg overflow-hidden flex items-center justify-center">
                            @if($item['image'])
                                {{-- 画像はeBayのURLをそのまま参照する（保存しない） --}}
                                <img src="{{ $item['image'] }}" alt="" class="w-full h-full object-contain p-1"
                                     loading="lazy" decoding="async" referrerpolicy="no-referrer">
                            @else
                                <span class="text-gray-300 text-xl">&#128295;</span>
                            @endif
                        </div>
                        <div class="flex-1 min-w-0">
                            <p class="text-xs font-bold text-gray-800 line-clamp-2">{{ $item['title'] }}</p>
                            <p class="text-[10px] text-gray-400">
                                {{ $item['brand'] ?: '' }}@if($item['model']) / {{ $item['model'] }}向けの出品@endif
                            </p>
                        </div>
                        <div class="shrink-0 text-right flex flex-col items-end gap-1">
                            @if($item['price'])
                            <span class="text-sm font-black text-gray-900">{{ $item['price'] }}</span>
                            @endif
                            <a href="{{ $item['url'] }}" target="_blank" rel="{{ \App\Support\EbayAffiliate::REL }}"
                                data-part-click="ebay" data-part-zone="part-number" data-part-key="ebay_part"
                                class="text-[10px] font-bold text-blue-600 hover:underline whitespace-nowrap">eBayで見る &rarr;</a>
                        </div>
                    </li>
                    @endforeach
                </ul>
                <p class="text-[11px] text-gray-400 mt-3">出品が終わると自動で消えます。</p>
            </section>
            @endif

            {{-- 価格を取らない相手（Amazon・モノタロウ・モトカスタム店）はリンクだけ --}}
            @include('parts.partials.link_only', ['links' => $page['links']])

            {{-- 海外の純正パーツ店（CMSNL / CJ経由）。.env が揃っているときだけ出る --}}
            @include('parts.partials.overseas_link', ['links' => $page['overseas_links'] ?? []])
        </div>
    </div>
</x-layout>
