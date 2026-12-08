<x-layout>
    @php
        $feeText = null;
        if ($garage->monthly_fee_min && $garage->monthly_fee_max) {
            $feeText = number_format($garage->monthly_fee_min).'〜'.number_format($garage->monthly_fee_max).'円';
        } elseif ($garage->monthly_fee_min) {
            $feeText = number_format($garage->monthly_fee_min).'円〜';
        } elseif ($garage->monthly_fee_max) {
            $feeText = '〜'.number_format($garage->monthly_fee_max).'円';
        }
        $areaName = $garage->city ?: $garage->prefecture;

        // 加瀬倉庫の物件分類（判定はモデルに集約）。バイクヤード=バイク専用（1.6畳ルール対象外）、
        // レンタルボックス=注記対象。$kaseMaskLower は下限がバイク不可(1.6畳未満)のレンタルボックス。
        $isKaseBikeYard  = $garage->isKaseBikeYard();
        $isKaseRentalBox = $garage->isKaseRentalBox();
        $kaseMaskLower   = $garage->kaseLowerBelowBikeMin();
        // 区画サイズは施設の実サイズを書き換えずそのまま出す（バイク可条件は下の注記で補う）。
        $displaySize     = $garage->size_text;

        // 加瀬の区画種別（type_code 駆動。表示名は config）。注記・売り・スロープの出し分けに使う。
        $kaseTypeLabels    = $garage->kaseTypeLabels();          // [code => label]（種別を分けて見せる）
        $showsBikeSizeNote = $garage->showsKaseBikeSizeNote();   // cntn/trnk のみ（bike/bike-out には出さない）
        $kaseTypeDescs     = $garage->kaseTypeDescriptions();    // この物件が持つ種別の説明（config 駆動）
        $showsSlope        = $garage->showsKaseSlopeRental();    // 対象県 + cntn + 対象外でない
        $slopeCfg          = config('rental_garage.kase_slope');

        // 送客先がアフィリエイトに差し替わる事業者か（config/rental_garage_affiliate.php）。
        // 差し替わるときだけ PR表記を出し、外部リンクを nofollow sponsored にする。
        // ★ 送客先URL自体はリダイレクト側（/go/rental-garage/{id}）で差し替えるので、
        //   リンク先は従来どおり中継ルートのまま（計測を切らない）。
        $isAffiliate   = \App\Support\RentalGarageAffiliate::isAffiliate($garage);
        $affiliateImp  = \App\Support\RentalGarageAffiliate::impUrl($garage);   // 1×1（詳細ページのみ）
        $outboundRel   = $isAffiliate ? 'nofollow sponsored noopener' : 'noopener';

        // 設備 3値表示: null=情報なし / true=あり / false=なし
        $eq = fn ($v) => is_null($v) ? '情報なし' : ($v ? 'あり' : 'なし');
        $eqClass = fn ($v) => is_null($v) ? 'text-gray-400' : ($v ? 'text-emerald-600' : 'text-gray-500');

        // title 用エリア表記（都道府県＋市区町村を連結。空なら「の」ごと出さない＝$areaName と同じ空扱い）。
        $titleArea = ($garage->prefecture ?? '').($garage->city ?? '');

        // 自動生成の説明文。DBカラムは書き換えず、既にビューへ渡された変数のみ使用（新クエリなし）。
        // 評価語（安心・便利・おすすめ等）は入れない。条件に合う文だけを順に連結する。
        $autoSentences = [];
        $pc = ($garage->prefecture ?? '').($garage->city ?? '');
        // 1) 概要（operator の有無で分岐。name / garage_type_label は常に存在）
        if ($garage->operator) {
            $autoSentences[] = $garage->name.'は、'.$pc.'にある'.$garage->operator.'の'.$garage->garage_type_label.'のレンタルガレージです。';
        } else {
            $autoSentences[] = $garage->name.'は、'.$pc.'にある'.$garage->garage_type_label.'のレンタルガレージです。';
        }
        // 2) 月額（3桁区切り・下限が必須。下限が無ければ出さない）
        //    加瀬レンタルボックスで下限がバイク不可のときは「全区画で」と明示し、下限を最安に見せない。
        $feePrefix = $kaseMaskLower ? '月額は全区画で' : '月額は';
        if ($garage->monthly_fee_min && $garage->monthly_fee_max) {
            $autoSentences[] = $feePrefix.number_format($garage->monthly_fee_min).'円から'.number_format($garage->monthly_fee_max).'円です。';
        } elseif ($garage->monthly_fee_min) {
            $autoSentences[] = $feePrefix.number_format($garage->monthly_fee_min).'円です。';
        }
        // 3) 区画サイズ（施設の実サイズをそのまま出す。書き換えない）
        if ($displaySize) {
            $autoSentences[] = '区画サイズは'.$displaySize.'です。';
        }
        // 4) 収容台数
        if ($garage->capacity) {
            $autoSentences[] = '収容台数は'.$garage->capacity.'台です。';
        }
        // 5) 設備（true のものだけ列挙。null＝情報なし／false は列挙にも否定にも使わない）
        $eqOn = [];
        foreach (['is_24h' => '24時間出入り', 'has_power' => '電源', 'has_security' => '防犯設備', 'has_shutter' => 'シャッター'] as $field => $label) {
            // is_null で情報なしを除外し、その上で真のものだけ採用（false/0 は入らない）。
            if (! is_null($garage->$field) && $garage->$field) {
                $eqOn[] = $label;
            }
        }
        if (! empty($eqOn)) {
            $autoSentences[] = implode('、', $eqOn).'があります。';
        }
        // 6) 最寄りの洗車場（既存 $nearbyCarWashes を再利用。dist_m=メートル、近い順ソート済み→ first が最寄り）
        if ($nearbyCarWashes->isNotEmpty()) {
            $autoSentences[] = '最寄りの洗車場まで約'.round($nearbyCarWashes->first()->dist_m / 1000, 1).'km。';
        }
        // 7) 最寄りのバイク駐車場（既存 $nearbyParkings を再利用）
        if ($nearbyParkings->isNotEmpty()) {
            $autoSentences[] = '最寄りのバイク駐車場まで約'.round($nearbyParkings->first()->dist_m / 1000, 1).'km。';
        }
        // 8) 周辺のレンタルガレージ件数（既存 $nearbyGarages を再利用）
        if ($nearbyGarages->isNotEmpty()) {
            $autoSentences[] = '周辺にレンタルガレージが'.$nearbyGarages->count().'件あります。';
        }
        $autoBody = implode('', $autoSentences);

        // パンくずの JSON-LD（画面パンくずと同じ階層・position を詰め直す）。URL は全て route() 生成。
        $crumbs = [
            ['name' => 'HOME', 'item' => url('/')],
            ['name' => 'レンタルガレージ', 'item' => route('rental-garage.area.index')],
        ];
        if (filled($garage->prefecture)) {
            $crumbs[] = ['name' => $garage->prefecture, 'item' => route('rental-garage.area.prefecture', $garage->prefecture)];
        }
        if (filled($garage->city)) {
            $crumbs[] = ['name' => $garage->city, 'item' => route('rental-garage.area.city', [$garage->prefecture, $garage->city])];
        }
        $crumbs[] = ['name' => $garage->name, 'item' => route('rental-garage.show', $garage->id)];
        $breadcrumbLd = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [],
        ];
        foreach ($crumbs as $i => $c) {
            $breadcrumbLd['itemListElement'][] = [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $c['name'],
                'item' => $c['item'],
            ];
        }
    @endphp

    <x-slot:title>{{ $garage->name }}｜{{ $titleArea !== '' ? $titleArea.'の' : '' }}レンタルガレージ・バイク保管 - MotoHub</x-slot:title>
    <x-slot:metaDescription>{{ ($garage->prefecture ?? '').($garage->city ?? '') }}のレンタルガレージ・バイク保管場所「{{ $garage->name }}」の詳細。{{ $garage->garage_type_label }}{{ $feeText ? '／月額'.$feeText : '' }}。住所・地図・設備情報を掲載。</x-slot:metaDescription>

    @if($noindex)
        <x-slot:robotsMeta>noindex, follow</x-slot:robotsMeta>
    @endif

    <x-slot:styles>
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin=""/>
        <style>
            #detail-map { height: 250px; z-index: 10; border-radius: 12px; }
        </style>
    </x-slot:styles>

    <x-slot:scripts>
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
        @if($garage->latitude && $garage->longitude)
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const lat = {{ $garage->latitude }};
                const lng = {{ $garage->longitude }};
                const map = L.map('detail-map').setView([lat, lng], 16);
                L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; <a href="http://www.openstreetmap.org/copyright">OpenStreetMap</a>'
                }).addTo(map);
                L.marker([lat, lng]).addTo(map);
                if (typeof lucide !== 'undefined') lucide.createIcons();
            });
        </script>
        @endif
    </x-slot:scripts>

    <x-slot:navigation>
        <x-navigation :showSearch="true" />
    </x-slot:navigation>

    <div class="bg-gray-50 min-h-screen py-8">
        <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8">

            {{-- パンくず --}}
            <nav class="flex text-xs font-bold text-gray-400 mb-6" aria-label="Breadcrumb">
                <ol class="flex items-center space-x-2">
                    <li><a href="/" class="hover:text-gray-600 transition-colors">HOME</a></li>
                    <li><span class="text-gray-300">＞</span></li>
                    <li><a href="{{ route('rental-garage.area.index') }}" class="hover:text-gray-600 transition-colors">レンタルガレージ</a></li>
                    @if(filled($garage->prefecture))
                    <li><span class="text-gray-300">＞</span></li>
                    <li><a href="{{ route('rental-garage.area.prefecture', $garage->prefecture) }}" class="hover:text-gray-600 transition-colors">{{ $garage->prefecture }}</a></li>
                    @endif
                    @if(filled($garage->city))
                    <li><span class="text-gray-300">＞</span></li>
                    <li><a href="{{ route('rental-garage.area.city', [$garage->prefecture, $garage->city]) }}" class="hover:text-gray-600 transition-colors">{{ $garage->city }}</a></li>
                    @endif
                    <li><span class="text-gray-300">＞</span></li>
                    <li><span class="text-gray-800">{{ $garage->name }}</span></li>
                </ol>
            </nav>

            <div class="bg-white rounded-3xl shadow-sm border border-gray-100 p-6 sm:p-8">
                {{-- 見出し（市区町村名を含む） --}}
                <h1 class="text-xl font-black text-gray-900 mb-2">
                    {{ $areaName ? $areaName.'の' : '' }}レンタルガレージ「{{ $garage->name }}」
                </h1>
                {{-- 未確認ユーザー投稿の可視ラベル（noindex は検索向けで訪問者には伝わらないため明示） --}}
                @if($noindex)
                <div class="mb-3">
                    <span class="inline-flex items-center gap-1 px-2.5 py-1 bg-amber-100 text-amber-800 text-[11px] font-black rounded-md">
                        <i data-lucide="alert-triangle" class="w-3.5 h-3.5"></i> ユーザー投稿・運営未確認
                    </span>
                </div>
                @endif
                <div class="flex flex-wrap items-center gap-2 mb-4">
                    <span class="inline-block px-2.5 py-1 bg-violet-50 text-violet-700 text-[11px] font-bold rounded-md">{{ $garage->garage_type_label }}</span>
                    {{-- 加瀬の区画種別（config ラベル）。種別を分けて見せる。bike と bike-out は別物として並ぶ。 --}}
                    @foreach($kaseTypeLabels as $code => $label)
                    <span class="inline-block px-2.5 py-1 bg-gray-100 text-gray-700 text-[11px] font-bold rounded-md">{{ $label }}</span>
                    @endforeach
                    @if($isKaseBikeYard)
                    <span class="inline-flex items-center gap-1 px-2.5 py-1 bg-emerald-50 text-emerald-700 text-[11px] font-black rounded-md"><i data-lucide="bike" class="w-3.5 h-3.5"></i>バイク専用</span>
                    @endif
                    @if($garage->operator)
                    <span class="inline-block px-2.5 py-1 bg-gray-100 text-gray-600 text-[11px] font-bold rounded-md">{{ $garage->operator }}</span>
                    @endif
                </div>

                @if($garage->address)
                <p class="text-xs text-gray-500 mb-1"><i data-lucide="map-pin" class="inline w-3.5 h-3.5"></i> {{ $garage->postal_code ? '〒'.$garage->postal_code.' ' : '' }}{{ $garage->address }}</p>
                @endif
                @if($garage->phone)
                <p class="text-xs text-gray-500 mb-3"><i data-lucide="phone" class="inline w-3.5 h-3.5"></i> {{ $garage->phone }}</p>
                @endif

                {{-- 地図 --}}
                @if($garage->latitude && $garage->longitude)
                <div id="detail-map" class="w-full mb-2"></div>
                {{-- 地図の位置の確かさを注記する。文言は解決レベル（geocode_level）で出し分ける。
                     oaza … 町字の中心まで解決（地図にも薄い点線ピンで出している）
                     city … 市区町村の代表点（地図のピンには出していない。詳細ページのみ） --}}
                @if($garage->geocode_level === 'oaza')
                <p class="text-[11px] text-amber-700 bg-amber-50 rounded-lg px-3 py-2 mb-4">
                    地図の位置はおおよそです。正確な場所は公式サイトでご確認ください。
                </p>
                @elseif($garage->geocode_status === 'approximate')
                <p class="text-[11px] text-amber-700 bg-amber-50 rounded-lg px-3 py-2 mb-4">
                    この施設の地図上の位置は市区町村レベルの概算です。正確な所在地は住所欄と公式サイトをご確認ください。
                </p>
                @else
                <div class="mb-4"></div>
                @endif
                @endif

                {{-- 料金・サイズ。
                     ★ 値が無い項目は行ごと出さない（「情報なし」と書かない）。
                       事実として持っていないことを、空の行で見せる必要はないため。
                       料金・サイズ・台数のすべてが無い施設では、この枠自体を出さない。 --}}
                @if($feeText || $displaySize || $garage->capacity)
                <div class="bg-gray-50 rounded-lg p-4 mb-4 space-y-2">
                    @if($feeText)
                    <div class="flex items-start gap-2">
                        <span class="text-[11px] font-bold text-gray-400 w-24 shrink-0 pt-0.5">月額</span>
                        <span class="text-sm text-gray-800 font-bold">
                            <span class="inline-block text-[10px] font-bold text-gray-500 bg-gray-100 rounded px-1 py-0.5 mr-1 align-middle">参考価格</span>{{ $feeText }}<span class="text-[10px] font-normal text-gray-400 ml-1">{{ $kaseMaskLower ? '（全区画）' : '（区画により変動）' }}</span>
                        </span>
                    </div>
                    @endif
                    {{-- 加瀬レンタルボックスで下限がバイク不可のときの料金の補足。枠を外し料金行の直下に小さく置く（文言は変えない）。 --}}
                    @if($kaseMaskLower)
                    <p class="text-[11px] text-gray-500 leading-relaxed">
                        ※上の月額は全区画の料金帯です。バイクを収納できる区画（1.6畳以上）の料金は、上記の下限より高くなります。
                    </p>
                    @endif
                    @if($displaySize)
                    <div class="flex items-start gap-2">
                        <span class="text-[11px] font-bold text-gray-400 w-24 shrink-0 pt-0.5">区画サイズ</span>
                        <span class="text-sm text-gray-700">{{ $displaySize }}</span>
                    </div>
                    @endif
                    @if($garage->capacity)
                    <div class="flex items-start gap-2">
                        <span class="text-[11px] font-bold text-gray-400 w-24 shrink-0 pt-0.5">台数</span>
                        <span class="text-sm text-gray-700">{{ $garage->capacity }}台</span>
                    </div>
                    @endif
                    {{-- 参考価格の断り書き（宿題①: 料金は月単位で変わる）。公式サイトへ送客。
                         rel は $outboundRel（アフィリエイトに差し替わる事業者だけ nofollow sponsored）。 --}}
                    @if($feeText)
                    <p class="text-[11px] text-gray-500 leading-relaxed pt-1">
                        ※料金は変更される場合があります。最新の情報は@if($garage->website_url)<a href="{{ route('rental-garage.go', $garage->id) }}" target="_blank" rel="{{ $outboundRel }}" class="text-violet-600 font-bold hover:underline">公式サイト</a>@else公式サイト@endifでご確認ください。
                    </p>
                    @endif
                </div>
                @endif

                {{-- バイク収納の注記（安武さん要望）。type_code に cntn / trnk を含む物件のみ。
                     bike / bike-out（バイク専用＝バイクヤード）には出さない（1.4畳標準で最初からバイク用のため）。 --}}
                @if($showsBikeSizeNote)
                {{-- 注意喚起。売り（黄色）と性質が違うので薄いグレーに落とし、左に情報アイコン（inline SVG）を1つ。 --}}
                <div class="flex items-start gap-2 text-xs text-gray-600 bg-gray-50 border border-gray-100 rounded-lg px-3 py-2 mb-4 leading-relaxed">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="shrink-0 text-gray-400" aria-hidden="true">
                        <circle cx="12" cy="12" r="9"/>
                        <line x1="12" y1="11" x2="12" y2="16"/>
                        <line x1="12" y1="8" x2="12" y2="8"/>
                    </svg>
                    <div class="space-y-2">
                        {{-- 公式サイトの文言をそのまま引用（こちらで文言を作らない）。引用体裁は保つ。 --}}
                        <p>
                            「バイクをレンタルボックスに収納する際は、バイクのサイズによって入らない場合があります。地面の段差、前面の通路幅、扉の幅などを現地でご確認のうえ、お申し込みください。」
                            @if($garage->website_url)
                            <a href="{{ route('rental-garage.go', $garage->id) }}" target="_blank" rel="noopener" class="text-violet-600 font-bold hover:underline">（加瀬倉庫 公式サイトより）</a>
                            @else
                            <span class="text-gray-500">（加瀬倉庫 公式サイトより）</span>
                            @endif
                        </p>
                        <p>バイク収納が可能な区画は、原則として下段・1.6畳以上となります。区画ごとの広さ・寸法は公式サイトでご確認ください。</p>
                    </div>
                </div>
                @endif

                {{-- 売り（阿部さん要望）。この物件が持つ区画種別の説明を config から出す（畳数は書かない）。
                     文言はコードに直書きせず config/rental_garage.php の kase_type_descriptions から引く。 --}}
                @if(!empty($kaseTypeDescs))
                <div class="text-xs text-gray-700 bg-gray-50 border border-gray-100 rounded-lg px-3 py-2 mb-4 leading-relaxed space-y-2">
                    <p class="font-bold text-gray-900"><i data-lucide="check-circle" class="inline w-3.5 h-3.5 text-emerald-600"></i> バイクの保管場所として使えます</p>
                    @foreach($kaseTypeDescs as $desc)
                    {{-- 種別ごとに形の分かる inline SVG アイコンを付ける（partial・未知コードは汎用で落とさない）。 --}}
                    <div class="flex items-start gap-2">
                        @include('rental_garage.partials.type-icon', ['code' => $desc['code']])
                        <div>
                            <p class="font-bold text-gray-900">{{ $desc['label'] }}</p>
                            <p>{{ $desc['body'] }}</p>
                        </div>
                    </div>
                    @endforeach
                </div>
                @endif

                {{-- バイクスロープの無料レンタル（宿題④）。対象県 + cntn + 対象外でない物件のみ。
                     「無料」だけを残さない。送料が別途かかる旨を必ず併記する（誤認防止）。 --}}
                @if($showsSlope)
                <div class="text-xs text-gray-700 bg-amber-50 border border-gray-100 rounded-lg px-3 py-2 mb-4 leading-relaxed space-y-1">
                    <p class="font-bold text-gray-900"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="inline-block align-middle shrink-0" aria-hidden="true"><line x1="3" y1="20" x2="21" y2="20"/><line x1="4" y1="20" x2="19" y2="7"/><line x1="19" y1="7" x2="19" y2="20"/></svg> バイクスロープの無料レンタルあり</p>
                    <p>※送料は別途必要です（初回契約時 {{ number_format($slopeCfg['shipping_first_yen']) }}円 / 契約後 {{ number_format($slopeCfg['shipping_after_yen']) }}円・税込）</p>
                    <p>※{{ implode('・', $slopeCfg['prefectures']) }}の物件が対象です</p>
                    <p><a href="{{ $slopeCfg['help_url'] }}" target="_blank" rel="noopener" class="text-violet-600 font-bold hover:underline">詳細は公式サイトでご確認ください</a></p>
                </div>
                @endif

                {{-- 設備（あり／なし）。
                     ★ null（＝事業者サイトに記載が無い）は行ごと出さない。「情報なし」とは書かない。
                       4項目すべてが null の施設では、このグリッド自体を出さない。
                     ★ false（＝なし）は事実なので出す。null と false は厳密に区別する。 --}}
                @php
                    $equipmentLabels = ['is_24h' => '24時間出入り', 'has_power' => '電源', 'has_security' => '防犯設備', 'has_shutter' => 'シャッター'];
                    $knownEquipment = array_filter($equipmentLabels, fn (string $l, string $f): bool => ! is_null($garage->$f), ARRAY_FILTER_USE_BOTH);
                @endphp
                @if($knownEquipment !== [])
                <div class="grid grid-cols-2 gap-2 mb-4">
                    @foreach($knownEquipment as $field => $label)
                    <div class="flex items-center justify-between px-3 py-2 border border-gray-100 rounded-lg text-sm">
                        <span class="text-gray-600">{{ $label }}</span>
                        <span class="font-bold {{ $eqClass($garage->$field) }}">{{ $eq($garage->$field) }}</span>
                    </div>
                    @endforeach
                </div>
                @endif

                {{-- 自動生成の説明文（施設データから組み立て・DBは書き換えていない）。相場比較の直前に置く --}}
                @if($autoBody !== '')
                <p class="text-sm text-gray-700 leading-relaxed mb-4">{{ $autoBody }}</p>
                @endif

                {{-- 相場比較の一文。加瀬レンタルボックスで下限がバイク不可の物件は、その monthly_fee_min が
                     バイク不可区画の料金なので「相場より安め」等は誤り→非表示にする。 --}}
                @if($prefMedian && $garage->monthly_fee_min && ! $kaseMaskLower)
                <p class="text-xs text-gray-600 mb-4 bg-violet-50 rounded-lg px-3 py-2">
                    {{ $garage->prefecture }}のレンタルガレージ月額中央値は約{{ number_format($prefMedian) }}円です。この施設（下限{{ number_format($garage->monthly_fee_min) }}円）は
                    @if($garage->monthly_fee_min < $prefMedian)<strong class="text-emerald-600">相場より安め</strong>
                    @elseif($garage->monthly_fee_min > $prefMedian)<strong class="text-gray-700">相場よりやや高め</strong>
                    @else<strong>相場並み</strong>@endif
                    です。
                </p>
                @endif

                {{-- 公式サイト・備考 --}}
                @if($garage->website_url)
                {{-- 送客計測のため中継ルート経由（記録→302で送客先へ）。
                     rel はアフィリエイトに差し替わる事業者のときだけ nofollow sponsored を足す。 --}}
                {{-- 文言: アフィリエイトに差し替わる事業者は「空き状況・料金を見る」。
                     送客先が一般LP/ディープリンクで、着地後にユーザーが行うことに合わせる。
                     差し替えが無い事業者は従来どおり「公式サイトで見る」。 --}}
                <a href="{{ route('rental-garage.go', $garage->id) }}" target="_blank" rel="{{ $outboundRel }}" class="flex items-center justify-center gap-1.5 w-full px-4 py-2.5 bg-violet-600 text-white text-xs font-bold rounded-lg hover:bg-violet-700 transition mb-2">
                    <i data-lucide="external-link" class="w-3.5 h-3.5"></i> {{ $isAffiliate ? '空き状況・料金を見る' : '公式サイトで見る' }}
                </a>
                @if($isAffiliate)
                {{-- PR表記は、送客先がアフィリエイトに差し替わる事業者のページだけに出す。 --}}
                <p class="mb-2 flex items-start gap-1.5 text-[10px] leading-relaxed text-gray-500">
                    <span class="shrink-0 rounded-full bg-gray-100 px-1.5 py-0.5 font-bold text-gray-500">PR</span>
                    <span>上のリンクは広告です。MotoHubはリンク先での申し込み・契約により報酬を受け取ることがあります。</span>
                </p>
                {{-- 表示計測用の画像（1×1）。★詳細ページだけに置く（地図のポップアップには出さない）。 --}}
                @if($affiliateImp)
                <img src="{{ $affiliateImp }}" width="1" height="1" alt="" style="border:0">
                @endif
                @endif
                @endif
                @if($garage->latitude && $garage->longitude)
                <a href="https://www.google.com/maps/dir/?api=1&destination={{ $garage->latitude }},{{ $garage->longitude }}" target="_blank" rel="noopener" class="flex items-center justify-center gap-1.5 w-full px-4 py-2.5 bg-gray-100 text-gray-700 text-xs font-bold rounded-lg hover:bg-gray-200 transition mb-2">ルート案内</a>
                @endif
                @if($garage->description)
                <div class="mt-3 text-sm text-gray-700 whitespace-pre-line bg-gray-50 rounded-lg p-3">{{ $garage->description }}</div>
                @endif
            </div>

            {{-- 周辺の関連（薄いページ対策・内部リンク） --}}
            @if($nearbyGarages->isNotEmpty() || $nearbyCarWashes->isNotEmpty() || $nearbyParkings->isNotEmpty() || $nearbyRentalBikes->isNotEmpty())
            <div class="mt-6 grid gap-4 sm:grid-cols-3">
                @if($nearbyGarages->isNotEmpty())
                <div class="bg-white rounded-2xl border border-gray-100 p-4">
                    <h2 class="text-xs font-black text-gray-900 mb-2">近くのレンタルガレージ</h2>
                    <ul class="space-y-1.5">
                        @foreach($nearbyGarages as $g)
                        <li><a href="{{ route('rental-garage.show', $g->id) }}" class="text-xs text-violet-600 hover:underline font-bold">{{ $g->name }}</a></li>
                        @endforeach
                    </ul>
                </div>
                @endif
                @if($nearbyCarWashes->isNotEmpty())
                <div class="bg-white rounded-2xl border border-gray-100 p-4">
                    <h2 class="text-xs font-black text-gray-900 mb-2">近くの洗車場</h2>
                    <ul class="space-y-1.5">
                        {{-- 洗車場の詳細ページへ（短縮URL /senshajo/{id} が prefecture/city を解決して正規URLへ301）。 --}}
                        @foreach($nearbyCarWashes as $c)
                        <li><a href="{{ route('senshajo.short', $c->id) }}" class="text-xs text-sky-600 hover:underline font-bold">{{ $c->display_name }}</a></li>
                        @endforeach
                    </ul>
                </div>
                @endif
                @if($nearbyParkings->isNotEmpty())
                <div class="bg-white rounded-2xl border border-gray-100 p-4">
                    <h2 class="text-xs font-black text-gray-900 mb-2">近くのバイク駐車場</h2>
                    <ul class="space-y-1.5">
                        @foreach($nearbyParkings as $p)
                        <li><a href="{{ route('parking.show', $p->id) }}" class="text-xs text-green-600 hover:underline font-bold">{{ $p->name }}</a></li>
                        @endforeach
                    </ul>
                </div>
                @endif
                {{-- 近くのレンタルバイク店（相互リンク）。★1件も無いブロックは出さない。 --}}
                @if($nearbyRentalBikes->isNotEmpty())
                <div class="bg-white rounded-2xl border border-gray-100 p-4">
                    <h2 class="text-xs font-black text-gray-900 mb-2">近くのレンタルバイク</h2>
                    <ul class="space-y-1.5">
                        @foreach($nearbyRentalBikes as $rb)
                        <li><a href="{{ route('rental-bike.show', $rb->id) }}" class="text-xs text-violet-600 hover:underline font-bold">{{ $rb->name }}</a></li>
                        @endforeach
                    </ul>
                </div>
                @endif
            </div>
            @endif

            {{-- 回遊リンク --}}
            <div class="mt-6">
                <x-theft-insurance-cta />
                <x-cross-links :crossLinks="$crossLinks" />
            </div>
        </div>
    </div>

    {{-- JSON-LD: SelfStorage は「確認済み」情報のときのみ（未確認ユーザー投稿は構造化データにしない）。BreadcrumbList は常に出す。 --}}
    @unless($noindex)
    <script type="application/ld+json">
    {
        "@@context": "https://schema.org",
        "@@type": "SelfStorage",
        "name": "{{ e($garage->name) }}",
        "url": "{{ route('rental-garage.show', $garage->id) }}",
        @if($garage->phone)"telephone": "{{ e($garage->phone) }}",@endif
        @if($feeText)"priceRange": "{{ e($feeText) }}",@endif
        "address": {
            "@@type": "PostalAddress",
            @if($garage->postal_code)"postalCode": "{{ e($garage->postal_code) }}",@endif
            @if($garage->prefecture)"addressRegion": "{{ e($garage->prefecture) }}",@endif
            @if($garage->city)"addressLocality": "{{ e($garage->city) }}",@endif
            "streetAddress": "{{ e($garage->address) }}",
            "addressCountry": "JP"
        }@if($garage->latitude && $garage->longitude),
        "geo": {
            "@@type": "GeoCoordinates",
            "latitude": "{{ $garage->latitude }}",
            "longitude": "{{ $garage->longitude }}"
        }@endif
    }
    </script>
    @endunless
    {{-- 画面パンくずと同じ階層（HOME＞レンタルガレージ＞都道府県＞市区町村＞施設名）。position は $breadcrumbLd で詰め直し済み --}}
    <script type="application/ld+json">
    {!! json_encode($breadcrumbLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
    </script>
</x-layout>
