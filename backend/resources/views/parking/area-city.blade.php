<x-layout>
    <x-slot:title>{{ $city }}（{{ $prefecture }}）のバイク駐車場・駐輪場一覧（{{ $totalCount }}件） | MotoHub</x-slot:title>
    <x-slot:metaDescription>{{ $prefecture }}{{ $city }}のバイク駐車場・駐輪場を{{ $totalCount }}件掲載。@if($priceStats['avg_per_hour'])時間料金の相場は平均{{ $priceStats['avg_per_hour'] }}円/時。@endif料金・設備・レビューで比較できます。</x-slot:metaDescription>

    <x-slot:styles>
        <x-jsonld.breadcrumb-parking :prefecture="$prefecture" :city="$city" />
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin=""/>
        <style>
            #city-map { height: 300px; z-index: 10; border-radius: 12px; }
        </style>
    </x-slot:styles>

    <x-slot:scripts>
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
        @php
            $parkingMarkers = $parkings->map(fn($p) => [
                'lat' => $p->latitude,
                'lng' => $p->longitude,
                'name' => $p->name,
                'id' => $p->id,
            ])->values();
        @endphp
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const parkings = {!! json_encode($parkingMarkers, JSON_UNESCAPED_UNICODE) !!};
                const avgLat = {{ $avgLat }};
                const avgLng = {{ $avgLng }};
                const map = L.map('city-map').setView([avgLat, avgLng], 13);
                L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; <a href="http://www.openstreetmap.org/copyright">OpenStreetMap</a>'
                }).addTo(map);

                const bounds = [];
                parkings.forEach(p => {
                    if (p.lat && p.lng) {
                        const marker = L.marker([p.lat, p.lng]).addTo(map);
                        marker.bindPopup(`<a href="/parking/${p.id}" class="font-bold text-sm">${p.name}</a>`);
                        bounds.push([p.lat, p.lng]);
                    }
                });
                if (bounds.length > 1) {
                    map.fitBounds(bounds, { padding: [30, 30] });
                }
                if (typeof lucide !== 'undefined') lucide.createIcons();
            });
        </script>
    </x-slot:scripts>

    <x-slot:navigation>
        <x-navigation :showSearch="true" />
    </x-slot:navigation>

    <div class="bg-gray-50 min-h-screen py-8">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">

            {{-- パンくず --}}
            <nav class="overflow-x-auto text-xs font-bold text-gray-400 mb-6 scrollbar-hide" aria-label="Breadcrumb">
                <ol class="flex items-center space-x-2 whitespace-nowrap">
                    <li><a href="/" class="hover:text-gray-600 transition-colors">HOME</a></li>
                    <li><span class="text-gray-300">＞</span></li>
                    <li><a href="{{ route('parking.index') }}" class="hover:text-gray-600 transition-colors">駐車場マップ</a></li>
                    <li><span class="text-gray-300">＞</span></li>
                    <li><a href="{{ route('parking.area.index') }}" class="hover:text-gray-600 transition-colors">エリアから探す</a></li>
                    <li><span class="text-gray-300">＞</span></li>
                    <li><a href="{{ route('parking.area.prefecture', $prefecture) }}" class="hover:text-gray-600 transition-colors">{{ $prefecture }}</a></li>
                    <li><span class="text-gray-300">＞</span></li>
                    <li><span class="text-gray-800">{{ $city }}</span></li>
                </ol>
            </nav>

            {{-- ヘッダー --}}
            <div class="bg-white rounded-3xl shadow-sm border border-gray-100 p-6 sm:p-8 mb-8">
                <h1 class="text-2xl sm:text-3xl font-black text-gray-900 mb-4">
                    {{ $city }}（{{ $prefecture }}）のバイク駐車場・駐輪場
                </h1>
                <div class="flex flex-wrap gap-4">
                    <div class="flex items-center gap-2 bg-green-50 text-green-700 text-sm font-bold px-4 py-2 rounded-xl border border-green-100">
                        <i data-lucide="square-parking" class="w-4 h-4"></i>
                        {{ $totalCount }} 件
                    </div>
                    @if($freeCount > 0)
                    <div class="flex items-center gap-2 bg-yellow-50 text-yellow-700 text-sm font-bold px-4 py-2 rounded-xl border border-yellow-100">
                        <i data-lucide="circle-check" class="w-4 h-4"></i>
                        無料 {{ $freeCount }} 件
                    </div>
                    @endif
                </div>
                <div class="mt-4">
                    <a href="{{ route('parking.index', ['lat' => $avgLat, 'lng' => $avgLng]) }}"
                       class="inline-flex items-center gap-2 text-xs font-bold text-green-600 hover:text-green-700 transition-colors">
                        <i data-lucide="map" class="w-4 h-4"></i>
                        {{ $city }}の駐車場をマップで見る
                    </a>
                </div>
            </div>

            {{-- 料金相場 --}}
            @if($priceStats['avg_per_hour'] || $priceStats['avg_per_month'])
            <div class="bg-white rounded-3xl shadow-sm border border-gray-100 p-6 sm:p-8 mb-8">
                <h2 class="text-base font-black text-gray-900 mb-4 flex items-center gap-2">
                    <i data-lucide="coins" class="w-5 h-5 text-green-500"></i>
                    {{ $city }}の駐車料金相場
                </h2>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                    @if($priceStats['avg_per_hour'])
                    <div class="bg-gray-50 rounded-xl p-4 text-center">
                        <p class="text-[10px] font-bold text-gray-400 uppercase tracking-wider mb-1">平均時間料金</p>
                        <p class="text-xl font-black text-gray-900">{{ number_format($priceStats['avg_per_hour']) }}<span class="text-xs font-bold text-gray-400">円/時</span></p>
                    </div>
                    @endif
                    @if($priceStats['min_per_hour'])
                    <div class="bg-gray-50 rounded-xl p-4 text-center">
                        <p class="text-[10px] font-bold text-gray-400 uppercase tracking-wider mb-1">最安時間料金</p>
                        <p class="text-xl font-black text-green-600">{{ number_format($priceStats['min_per_hour']) }}<span class="text-xs font-bold text-gray-400">円/時</span></p>
                    </div>
                    @endif
                    @if($priceStats['max_per_hour'])
                    <div class="bg-gray-50 rounded-xl p-4 text-center">
                        <p class="text-[10px] font-bold text-gray-400 uppercase tracking-wider mb-1">最高時間料金</p>
                        <p class="text-xl font-black text-gray-500">{{ number_format($priceStats['max_per_hour']) }}<span class="text-xs font-bold text-gray-400">円/時</span></p>
                    </div>
                    @endif
                    @if($priceStats['avg_per_month'])
                    <div class="bg-gray-50 rounded-xl p-4 text-center">
                        <p class="text-[10px] font-bold text-gray-400 uppercase tracking-wider mb-1">平均月極料金</p>
                        <p class="text-xl font-black text-gray-900">{{ number_format($priceStats['avg_per_month']) }}<span class="text-xs font-bold text-gray-400">円/月</span></p>
                    </div>
                    @endif
                </div>
            </div>
            @endif

            {{-- 料金安い順TOP10 比較表 --}}
            @if(!empty($cheapTop10))
            <div class="bg-white rounded-3xl shadow-sm border border-gray-100 p-6 sm:p-8 mb-8">
                <h2 class="text-base font-black text-gray-900 mb-4 flex items-center gap-2">
                    <span class="text-lg">💰</span>
                    {{ $city }}の安い駐車場 TOP{{ count($cheapTop10) }}
                </h2>

                {{-- デスクトップ: テーブル --}}
                <div class="hidden sm:block overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead>
                            <tr class="border-b-2 border-gray-100">
                                <th class="text-left font-black text-gray-500 py-2 pr-3">駐車場名</th>
                                <th class="text-right font-black text-gray-500 py-2 px-2">時間料金</th>
                                <th class="text-right font-black text-gray-500 py-2 px-2">日額</th>
                                <th class="text-right font-black text-gray-500 py-2 px-2">月極</th>
                                <th class="text-center font-black text-gray-500 py-2 px-2">24h</th>
                                <th class="text-center font-black text-gray-500 py-2 px-2">屋根</th>
                                <th class="text-right font-black text-gray-500 py-2 pl-2">台数</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-50">
                            @foreach($cheapTop10 as $i => $row)
                            <tr class="hover:bg-gray-50 transition-colors">
                                <td class="py-2.5 pr-3">
                                    <span class="inline-flex items-center justify-center w-5 h-5 rounded-full text-[10px] font-black mr-1.5 {{ $i === 0 ? 'bg-yellow-100 text-yellow-700' : ($i === 1 ? 'bg-gray-200 text-gray-600' : ($i === 2 ? 'bg-orange-100 text-orange-700' : 'bg-gray-50 text-gray-400')) }}">{{ $i + 1 }}</span>
                                    <a href="{{ route('parking.show', $row['id']) }}" class="font-bold text-green-700 hover:underline">{{ \Illuminate\Support\Str::limit($row['name'], 20) }}</a>
                                </td>
                                <td class="text-right py-2.5 px-2 font-bold text-gray-800">
                                    {{ $row['price_per_hour'] ? number_format($row['price_per_hour']) . '円' : '-' }}
                                </td>
                                <td class="text-right py-2.5 px-2 text-gray-600">{{ $row['price_per_day'] ? number_format($row['price_per_day']) . '円' : '-' }}</td>
                                <td class="text-right py-2.5 px-2 text-gray-600">{{ $row['price_per_month'] ? number_format($row['price_per_month']) . '円' : '-' }}</td>
                                <td class="text-center py-2.5 px-2">{{ $row['available_24h'] ? '✅' : '❌' }}</td>
                                <td class="text-center py-2.5 px-2">{{ $row['is_covered'] ? '✅' : '❌' }}</td>
                                <td class="text-right py-2.5 pl-2 text-gray-600">{{ $row['capacity'] ? $row['capacity'] . '台' : '-' }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- モバイル: カード --}}
                <div class="sm:hidden space-y-3">
                    @foreach($cheapTop10 as $i => $row)
                    <a href="{{ route('parking.show', $row['id']) }}"
                       class="block bg-gray-50 rounded-xl p-4 hover:bg-green-50 transition-colors">
                        <div class="flex items-center gap-2 mb-2">
                            <span class="inline-flex items-center justify-center w-5 h-5 rounded-full text-[10px] font-black {{ $i === 0 ? 'bg-yellow-100 text-yellow-700' : ($i === 1 ? 'bg-gray-200 text-gray-600' : ($i === 2 ? 'bg-orange-100 text-orange-700' : 'bg-gray-50 text-gray-400')) }}">{{ $i + 1 }}</span>
                            <span class="font-bold text-sm text-green-700">{{ $row['name'] }}</span>
                        </div>
                        <div class="grid grid-cols-2 gap-x-4 gap-y-1 text-xs">
                            <div class="text-gray-500">時間料金</div>
                            <div class="text-right font-bold text-gray-800">
                                {{ $row['price_per_hour'] ? number_format($row['price_per_hour']) . '円/時' : '-' }}
                            </div>
                            @if($row['price_per_day'])
                            <div class="text-gray-500">日額</div>
                            <div class="text-right text-gray-700">{{ number_format($row['price_per_day']) }}円</div>
                            @endif
                            @if($row['price_per_month'])
                            <div class="text-gray-500">月極</div>
                            <div class="text-right text-gray-700">{{ number_format($row['price_per_month']) }}円</div>
                            @endif
                            <div class="text-gray-500">24h / 屋根</div>
                            <div class="text-right">{{ $row['available_24h'] ? '✅' : '❌' }} / {{ $row['is_covered'] ? '✅' : '❌' }}</div>
                            @if($row['capacity'])
                            <div class="text-gray-500">収容台数</div>
                            <div class="text-right text-gray-700">{{ $row['capacity'] }}台</div>
                            @endif
                        </div>
                    </a>
                    @endforeach
                </div>
            </div>
            @endif

            {{-- マップ --}}
            <div class="bg-white rounded-3xl shadow-sm border border-gray-100 p-6 mb-8">
                <h2 class="text-sm font-black text-gray-900 mb-3 flex items-center gap-2">
                    <i data-lucide="map" class="w-4 h-4 text-green-600"></i> {{ $city }}の駐車場マップ
                </h2>
                <div id="city-map" class="w-full"></div>
            </div>

            {{-- 駐車場カード一覧 --}}
            <section class="mb-8">
                <h2 class="text-base font-black text-gray-900 mb-4 flex items-center gap-2">
                    <i data-lucide="square-parking" class="w-5 h-5 text-green-500"></i>
                    {{ $city }}の駐車場一覧
                </h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                    @foreach($parkings as $parking)
                    <a href="{{ route('parking.show', $parking) }}"
                       class="group bg-white rounded-2xl shadow-sm border border-gray-100 hover:border-green-200 hover:shadow-md p-5 transition-all duration-200 hover:-translate-y-0.5 block">
                        <div class="flex items-start justify-between mb-2">
                            <h3 class="text-sm font-black text-gray-900 group-hover:text-green-700 transition-colors line-clamp-2 flex-1">{{ $parking->name }}</h3>
                            @if($parking->avg_rating > 0)
                            <span class="shrink-0 ml-2 text-sm font-black text-yellow-500 flex items-center gap-0.5">
                                <i data-lucide="star" class="w-3.5 h-3.5 fill-current"></i>
                                {{ number_format($parking->avg_rating, 1) }}
                            </span>
                            @endif
                        </div>

                        <p class="text-xs text-gray-400 line-clamp-1 mb-3">{{ $parking->address }}</p>

                        <div class="flex flex-wrap gap-2 mb-3">
                            <span class="inline-flex items-center gap-1 bg-green-50 text-green-700 text-[10px] font-bold px-2 py-0.5 rounded-full border border-green-100">
                                {{ $parking->getParkingTypeLabel() }}
                            </span>
                            @if($parking->is_free)
                            <span class="inline-flex items-center gap-1 bg-yellow-50 text-yellow-700 text-[10px] font-bold px-2 py-0.5 rounded-full border border-yellow-100">
                                無料
                            </span>
                            @endif
                            @if($parking->is_covered)
                            <span class="inline-flex items-center gap-1 bg-gray-50 text-gray-600 text-[10px] font-bold px-2 py-0.5 rounded-full border border-gray-100">
                                屋根あり
                            </span>
                            @endif
                            @if($parking->available_24h)
                            <span class="inline-flex items-center gap-1 bg-gray-50 text-gray-600 text-[10px] font-bold px-2 py-0.5 rounded-full border border-gray-100">
                                24h
                            </span>
                            @endif
                        </div>

                        <div class="flex items-center justify-between text-xs">
                            <span class="font-bold text-gray-600">{{ $parking->getPriceDisplay() }}</span>
                            <span class="text-gray-300 group-hover:text-green-500 transition-colors">
                                <i data-lucide="chevron-right" class="w-4 h-4"></i>
                            </span>
                        </div>
                    </a>
                    @endforeach
                </div>
            </section>

            {{-- 駅から探す --}}
            @if($stations->isNotEmpty())
            <section class="mb-8">
                <h2 class="text-base font-black text-gray-900 mb-4 flex items-center gap-2">
                    <i data-lucide="train-front" class="w-5 h-5 text-green-500"></i>
                    {{ $city }}の駅から探す
                </h2>
                <p class="text-xs text-gray-400 mb-3">{{ $city }}には{{ $stations->count() }}駅の駐車場情報があります。</p>
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                    @foreach($stations as $station)
                    <a href="{{ route('parking.area.station', [$prefecture, $city, $station->name . '駅']) }}"
                       class="group bg-white rounded-xl border border-gray-100 p-3 hover:bg-green-50 hover:border-green-200 transition-all">
                        <div class="flex items-center gap-2 mb-1">
                            <i data-lucide="train-front" class="w-3.5 h-3.5 text-green-500 shrink-0"></i>
                            <span class="text-sm font-black text-gray-800 group-hover:text-green-700 transition-colors">{{ $station->name }}駅</span>
                        </div>
                        @if($station->bike_parkings_count > 0)
                        <p class="text-[10px] text-gray-400 ml-5.5">駐車場 {{ $station->bike_parkings_count }}件</p>
                        @endif
                    </a>
                    @endforeach
                </div>
            </section>
            @endif

            {{-- FAQ --}}
            @php
                $faqs = [];
                if ($priceStats['avg_per_hour']) {
                    $faqs[] = [
                        'q' => "{$city}のバイク駐車場の料金相場は？",
                        'a' => "{$city}のバイク駐車場の時間料金は平均{$priceStats['avg_per_hour']}円/時です。" .
                               ($priceStats['min_per_hour'] ? "最安は{$priceStats['min_per_hour']}円/時からご利用いただけます。" : ''),
                    ];
                }
                $faqs[] = [
                    'q' => "{$city}にバイク駐車場は何件ある？",
                    'a' => "{$city}には{$totalCount}件のバイク駐車場・駐輪場があります。" .
                           ($freeCount > 0 ? "うち{$freeCount}件は無料で利用できます。" : ''),
                ];
                if ($priceStats['avg_per_month']) {
                    $faqs[] = [
                        'q' => "{$city}でバイクの月極駐車場はある？",
                        'a' => "はい、{$city}には月極契約が可能なバイク駐車場があります。平均月額は" . number_format($priceStats['avg_per_month']) . "円です。",
                    ];
                }
            @endphp

            @if(count($faqs) >= 2)
            <div class="bg-white rounded-3xl shadow-sm border border-gray-100 p-6 sm:p-8 mb-8" x-data="{ open: null }">
                <h2 class="text-sm font-black text-gray-900 mb-4 flex items-center gap-2">
                    <i data-lucide="help-circle" class="w-4 h-4 text-green-600"></i> よくある質問
                </h2>
                <div class="divide-y divide-gray-100">
                    @foreach($faqs as $i => $faq)
                    <div class="py-3 first:pt-0 last:pb-0">
                        <button type="button" @click="open = open === {{ $i }} ? null : {{ $i }}"
                            class="w-full flex items-start justify-between gap-3 text-left group">
                            <span class="text-sm font-bold text-gray-800 group-hover:text-blue-600 transition">{{ $faq['q'] }}</span>
                            <i data-lucide="chevron-down" class="w-4 h-4 text-gray-400 shrink-0 mt-0.5 transition-transform duration-200"
                               x-bind:class="{ 'rotate-180': open === {{ $i }} }"></i>
                        </button>
                        <div x-show="open === {{ $i }}" x-transition:enter="transition ease-out duration-200"
                             x-transition:enter-start="opacity-0 -translate-y-1" x-transition:enter-end="opacity-100 translate-y-0"
                             style="display: none;">
                            <p class="text-sm text-gray-600 mt-2 pl-0.5">{{ $faq['a'] }}</p>
                        </div>
                    </div>
                    @endforeach
                </div>
            </div>

            {{-- FAQPage JSON-LD --}}
            <script type="application/ld+json">
            {
                "@@context": "https://schema.org",
                "@@type": "FAQPage",
                "mainEntity": [
                    @foreach($faqs as $i => $faq)
                    {
                        "@@type": "Question",
                        "name": "{{ e($faq['q']) }}",
                        "acceptedAnswer": {
                            "@@type": "Answer",
                            "text": "{{ e($faq['a']) }}"
                        }
                    }@if(!$loop->last),@endif
                    @endforeach
                ]
            }
            </script>
            @endif

            {{-- 周辺エリア --}}
            @if($siblingCities->isNotEmpty())
            <section class="mb-8">
                <h2 class="text-base font-black text-gray-900 mb-4 flex items-center gap-2">
                    <i data-lucide="compass" class="w-5 h-5 text-green-500"></i>
                    {{ $prefecture }}の他のエリア
                </h2>
                <div class="flex flex-wrap gap-2">
                    @foreach($siblingCities as $sibling)
                    {{-- city が空の兄弟は route 生成しない（prefecture はページ必須なので常に有り） --}}
                    @if(!empty($sibling->city))
                    <a href="{{ route('parking.area.city', [$prefecture, $sibling->city]) }}"
                       class="px-3 py-1.5 rounded-lg bg-white border border-gray-100 text-xs font-bold text-gray-600 hover:bg-green-50 hover:border-green-200 hover:text-green-600 transition-colors">
                        {{ $sibling->city }} ({{ $sibling->count }}件)
                    </a>
                    @endif
                    @endforeach
                </div>
            </section>
            @endif

            {{-- このエリアで売っているバイク --}}
            @if($nearbyListings->isNotEmpty())
            <div class="bg-white rounded-3xl shadow-sm border border-gray-100 p-6 sm:p-8 mb-8">
                <h2 class="text-sm font-black text-gray-900 mb-4 flex items-center gap-2">
                    <i data-lucide="bike" class="w-4 h-4 text-green-600"></i> {{ $prefecture }}で売っているバイク
                </h2>
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                    @foreach($nearbyListings as $nl)
                    @php
                        $img = null;
                        if ($nl->local_image_paths && is_array($nl->local_image_paths) && count($nl->local_image_paths) > 0) {
                            $img = listing_image_url($nl->local_image_paths[0]);
                        } elseif ($nl->image_urls) {
                            $img = is_array($nl->image_urls) ? ($nl->image_urls[0] ?? null) : $nl->image_urls;
                        }
                        $price = $nl->total_price ? number_format((int)$nl->total_price / 10000, 1) : null;
                    @endphp
                    <a href="{{ route('bikes.show', $nl->id) }}" class="block bg-gray-50 rounded-xl overflow-hidden border border-gray-100 hover:shadow-md hover:-translate-y-0.5 transition-all group">
                        <div class="aspect-[4/3] bg-gray-200 overflow-hidden">
                            @if($img)
                            <img src="{{ $img }}" alt="{{ $nl->title }}" class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-300" loading="lazy"
                                 onerror="this.parentElement.innerHTML='<div class=\'w-full h-full flex items-center justify-center text-gray-300\'><svg class=\'w-8 h-8\' fill=\'none\' stroke=\'currentColor\' viewBox=\'0 0 24 24\'><path stroke-linecap=\'round\' stroke-linejoin=\'round\' stroke-width=\'1.5\' d=\'M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14\'/></svg></div>'">
                            @else
                            <div class="w-full h-full flex items-center justify-center text-gray-300">
                                <i data-lucide="image" class="w-8 h-8"></i>
                            </div>
                            @endif
                        </div>
                        <div class="p-2.5">
                            <p class="text-xs font-bold text-gray-800 truncate">{{ $nl->bikeModel->display_label ?? $nl->title }}</p>
                            @if($price)
                            <p class="text-sm font-black text-red-500 mt-0.5">{{ $price }}<span class="text-[10px] font-bold text-gray-400">万円</span></p>
                            @endif
                            <p class="text-[10px] text-gray-400 truncate mt-0.5">{{ $nl->shop->name ?? '' }}</p>
                        </div>
                    </a>
                    @endforeach
                </div>
                <div class="text-center mt-4">
                    <a href="{{ route('bikes.search', ['prefecture' => mb_substr($prefecture, 0, -1)]) }}"
                       class="inline-flex items-center gap-1 text-xs font-bold text-blue-600 hover:text-blue-700 transition">
                        {{ $prefecture }}の中古バイク一覧を見る
                        <i data-lucide="arrow-right" class="w-3.5 h-3.5"></i>
                    </a>
                </div>
            </div>
            @endif

            {{-- バイク検索クロスリンク --}}
            <div class="mt-8 bg-blue-50 rounded-2xl p-5 border border-blue-100 flex items-center justify-between hover:shadow-md transition-shadow">
                <div class="flex items-center gap-3">
                    <span class="text-2xl">🏍️</span>
                    <span class="text-sm font-black text-gray-800">{{ $prefecture }}の中古バイクを探す</span>
                </div>
                <a href="{{ route('bikes.search', ['prefecture' => $prefecture]) }}" class="text-xs font-bold text-blue-600 hover:text-blue-800 flex items-center gap-1">
                    検索する <i data-lucide="arrow-right" class="w-4 h-4"></i>
                </a>
            </div>

            {{-- 回遊リンク --}}
            <div class="mt-8">
                <x-cross-links :crossLinks="$crossLinks" />
            </div>
        </div>
    </div>
</x-layout>
