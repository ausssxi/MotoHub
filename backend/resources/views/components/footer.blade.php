{{--
    フッター（新UI・ink背景）。

    ★ 既存のSEO内部リンクは1本も削っていない。見た目だけを新トークンに寄せている。
      トップから外したセクションの受け皿も兼ねているため、リンクを減らさないこと。
    ★ 旧 .footer-link クラス（layout.blade.php 内のCSS）は白背景前提だったため、
      Tailwindのトークンクラスに置き換えた。
--}}
<footer class="bg-ink pb-12 pt-16 font-body text-muted-400">
    <div class="mx-auto max-w-7xl px-4">
        <div class="flex flex-col items-center text-center">

            <!-- サイトロゴ & 紹介 -->
            <div class="mb-10 max-w-2xl">
                <div class="mb-4 flex items-center justify-center gap-2">
                    <span class="flex h-7 w-7 items-center justify-center rounded-md bg-accent font-numeric text-sm font-bold text-ink">M</span>
                    <span class="font-numeric text-xl font-bold tracking-tight text-base-100">MotoHub</span>
                </div>
                <p class="text-xs leading-relaxed text-muted-400">
                    MotoHub（モトハブ）は、日本中のバイク販売店から中古車・新車情報を集約し、<br class="hidden sm:block">
                    あなたに最適な一台を最速で見つけるためのバイク一括検索プラットフォームです。
                </p>
            </div>

            <!-- SEO内部リンク: 排気量から探す -->
            <div class="mb-10 w-full max-w-4xl">
                <h3 class="mb-4 text-xs font-bold uppercase tracking-widest text-accent">排気量から探す</h3>
                <div class="flex flex-wrap justify-center gap-2">
                    @foreach([
                        '50' => '50cc以下',
                        '125' => '51〜125cc',
                        '250' => '126〜250cc',
                        '400' => '251〜400cc',
                        '750' => '401〜750cc',
                        'over750' => '751cc以上',
                    ] as $slug => $label)
                        <a href="{{ route('bikes.category_cc', ['slug' => $slug]) }}"
                           class="rounded-lg border border-ink-600 bg-ink-800 px-3 py-1.5 text-xs font-bold text-base-200 transition-colors hover:border-accent hover:text-accent">
                            {{ $label }}
                        </a>
                    @endforeach
                </div>
            </div>

            <!-- SEO内部リンク: タイプから探す -->
            <div class="mb-10 w-full max-w-4xl">
                <h3 class="mb-4 text-xs font-bold uppercase tracking-widest text-accent">タイプから探す</h3>
                <div class="flex flex-wrap justify-center gap-2">
                    @foreach([
                        'naked' => 'ネイキッド',
                        'scooter' => 'スクーター',
                        'american' => 'アメリカン',
                        'sport' => 'スポーツ/レプリカ',
                        'offroad' => 'オフロード',
                        'tourer' => 'ツアラー',
                        'classic' => 'クラシック',
                        'adventure' => 'アドベンチャー',
                        'street-fighter' => 'ストリートファイター',
                        'mini' => 'ミニバイク',
                    ] as $slug => $label)
                        <a href="{{ route('bikes.category_type', ['slug' => $slug]) }}"
                           class="rounded-lg border border-ink-600 bg-ink-800 px-3 py-1.5 text-xs font-bold text-base-200 transition-colors hover:border-accent hover:text-accent">
                            {{ $label }}
                        </a>
                    @endforeach
                </div>
            </div>

            <!-- SEO内部リンク: 人気の車種 -->
            @if(isset($footerPopularBikes) && $footerPopularBikes->isNotEmpty())
            <div class="mb-10 w-full max-w-4xl">
                <h3 class="mb-4 text-xs font-bold uppercase tracking-widest text-accent">人気の車種</h3>
                <div class="flex flex-wrap justify-center gap-2">
                    @foreach($footerPopularBikes as $bike)
                        <a href="{{ $bike->seo_url }}"
                           class="rounded-lg border border-ink-600 bg-ink-800 px-3 py-1.5 text-xs font-bold text-base-200 transition-colors hover:border-accent hover:text-accent">
                            {{ $bike->manufacturer?->name }} {{ $bike->name }}
                        </a>
                    @endforeach
                </div>
            </div>
            @endif

            <!-- SEO内部リンク: カテゴリから探す -->
            @if(isset($footerCategories) && $footerCategories->isNotEmpty())
            <div class="mb-10 w-full max-w-4xl">
                <h3 class="mb-4 text-xs font-bold uppercase tracking-widest text-accent">カテゴリから探す</h3>
                <div class="flex flex-wrap justify-center gap-2">
                    @foreach($footerCategories as $category)
                        <a href="{{ route('bikes.search', ['category_id' => $category->id]) }}"
                           class="rounded-lg border border-ink-600 bg-ink-800 px-3 py-1.5 text-xs font-bold text-base-200 transition-colors hover:border-accent hover:text-accent">
                            {{ $category->name }}
                        </a>
                    @endforeach
                </div>
            </div>
            @endif

            <!-- リンクメニュー -->
            <nav class="mb-10">
                <ul class="flex flex-wrap justify-center gap-x-8 gap-y-4 text-xs font-bold uppercase tracking-widest text-muted-400">
                    <li>
                        <a href="{{ route('pages.about') }}" class="transition-colors hover:text-accent hover:underline">運営者情報</a>
                    </li>
                    <li>
                        <a href="{{ route('pages.contact') }}" class="transition-colors hover:text-accent hover:underline">お問い合わせ</a>
                    </li>

                    {{-- スマートフォン表示時のみ、ここで強制改行を入れる --}}
                    <div class="basis-full h-0 sm:hidden"></div>

                    <li>
                        <a href="{{ route('pages.privacy-policy') }}" class="transition-colors hover:text-accent hover:underline">プライバシーポリシー</a>
                    </li>
                    <li>
                        <a href="{{ route('pages.terms') }}" class="transition-colors hover:text-accent hover:underline">利用規約・免責事項</a>
                    </li>

                    <div class="basis-full h-0 sm:hidden"></div>

                    <li>
                        <a href="{{ route('hoken') }}" class="transition-colors hover:text-accent hover:underline">バイク保険・維持費</a>
                    </li>
                    <li>
                        <a href="{{ route('theft') }}" class="transition-colors hover:text-accent hover:underline">バイクの盗難データ（全国）</a>
                    </li>
                    <li>
                        <a href="{{ route('pages.widget') }}" class="transition-colors hover:text-accent hover:underline">相場ウィジェット</a>
                    </li>
                    <li>
                        <a href="{{ route('data') }}" class="transition-colors hover:text-accent hover:underline">データ提供</a>
                    </li>
                    <li>
                        <a href="{{ route('riders.map') }}" class="transition-colors hover:text-accent hover:underline">ライダーズマップ</a>
                    </li>
                    <li>
                        <a href="{{ route('touring.index') }}" class="transition-colors hover:text-accent hover:underline">ツーリングガイド</a>
                    </li>
                    <li>
                        <a href="{{ route('michinoeki.index') }}" class="transition-colors hover:text-accent hover:underline">道の駅を探す</a>
                    </li>
                    <li>
                        <a href="{{ route('senshajo.index') }}" class="transition-colors hover:text-accent hover:underline">洗車場を探す</a>
                    </li>
                    <li>
                        <a href="{{ route('gs.index') }}" class="transition-colors hover:text-accent hover:underline">ガソリンスタンドを探す</a>
                    </li>
                    <li>
                        <a href="{{ route('konbini.index') }}" class="transition-colors hover:text-accent hover:underline">コンビニを探す</a>
                    </li>
                    <li>
                        <a href="{{ route('parking.index') }}" class="transition-colors hover:text-accent hover:underline">バイク駐車場マップ</a>
                    </li>
                    <li>
                        <a href="{{ route('parking.area.index') }}" class="transition-colors hover:text-accent hover:underline">エリアから駐車場を探す</a>
                    </li>
                    <li>
                        <a href="{{ route('parking.station.index') }}" class="transition-colors hover:text-accent hover:underline">駅から駐車場を探す</a>
                    </li>
                    <li>
                        <a href="{{ route('parking.reviews') }}" class="transition-colors hover:text-accent hover:underline">駐車場の口コミ（新着）</a>
                    </li>
                    <li>
                        <a href="{{ route('rental-garage.area.index') }}" class="transition-colors hover:text-accent hover:underline">エリアからレンタルガレージを探す</a>
                    </li>
                    <li>
                        <a href="{{ route('rental-bike.index') }}" class="transition-colors hover:text-accent hover:underline">エリアからレンタルバイクを探す</a>
                    </li>
                    <li>
                        <a href="{{ route('shops.area.index') }}" class="transition-colors hover:text-accent hover:underline">エリアからバイクショップを探す</a>
                    </li>
                    <li>
                        <a href="{{ route('shops.repair.index') }}" class="transition-colors hover:text-accent hover:underline">整備・修理のお店を探す</a>
                    </li>
                    <li>
                        <a href="{{ route('shops.reviews') }}" class="transition-colors hover:text-accent hover:underline">みんなの口コミ（新着）</a>
                    </li>
                    <li>
                        <a href="{{ route('bikes.bargains') }}" class="transition-colors hover:text-accent hover:underline">お買い得バイク</a>
                    </li>
                    <li>
                        <a href="{{ route('bikes.overseas') }}" class="transition-colors hover:text-accent hover:underline">輸入バイク中古車</a>
                    </li>
                    <li>
                        <a href="{{ route('bikes.discontinued') }}" class="transition-colors hover:text-accent hover:underline">絶版バイク・生産終了モデル</a>
                    </li>
                    <li>
                        <a href="{{ route('bikes.model_compare_hub') }}" class="transition-colors hover:text-accent hover:underline">バイク車種を比較する</a>
                    </li>
                    <li>
                        <a href="{{ route('parts.index') }}" class="transition-colors hover:text-accent hover:underline">バイクパーツ検索</a>
                    </li>
                    <li>
                        <a href="{{ route('bikes.tire_size.index') }}" class="transition-colors hover:text-accent hover:underline">タイヤサイズから探す</a>
                    </li>
                    <li>
                        <a href="{{ route('trouble.index') }}" class="transition-colors hover:text-accent hover:underline">バイクトラブル診断</a>
                    </li>
                    <li>
                        <a href="{{ route('ranking.index') }}" class="transition-colors hover:text-accent hover:underline">売れ筋ランキング</a>
                    </li>
                    <li>
                        <a href="{{ route('features.index') }}" class="transition-colors hover:text-accent hover:underline">特集・おすすめバイク</a>
                    </li>
                    <li>
                        <a href="{{ route('garage.public.index') }}" class="transition-colors hover:text-accent hover:underline">愛車ガレージ</a>
                    </li>
                    <li>
                        <a href="{{ route('license.index') }}" class="transition-colors hover:text-accent hover:underline">バイク免許ガイド</a>
                    </li>
                    <li>
                        <a href="{{ route('license.schools.index') }}" class="transition-colors hover:text-accent hover:underline">教習所を探す</a>
                    </li>
                    <li>
                        <a href="{{ route('more.index') }}" class="transition-colors hover:text-accent hover:underline">その他のコンテンツ</a>
                    </li>
                </ul>
            </nav>

            <!-- メディア掲載実績 -->
            @php
                $mediaFeatures = [
                    [
                        'date' => '2026.06.28',
                        'name' => 'PRESSNOW プレスナウ',
                        'url'  => 'https://pressnow.jp/2026/06/28/motohub-4/',
                    ],
                    [
                        'date' => '2026.06.27',
                        'name' => 'PRESSNOW プレスナウ',
                        'url'  => 'https://pressnow.jp/2026/06/27/motohub-3/',
                    ],
                    [
                        'date' => '2026.05.20',
                        'name' => 'PRESSNOW プレスナウ',
                        'url'  => 'https://pressnow.jp/2026/05/20/motohub/',
                    ],
                    [
                        'date' => '2026.05.19',
                        'name' => 'valuepress',
                        'url'  => 'https://www.value-press.com/pressrelease/374582',
                    ],
                ];
            @endphp
            <div class="mb-10 w-full max-w-4xl">
                <h3 class="mb-4 text-xs font-bold uppercase tracking-widest text-accent">メディア掲載実績</h3>
                <div class="flex flex-col items-center gap-2">
                    @foreach($mediaFeatures as $media)
                        <div class="text-[11px]">
                            <span class="text-muted-300">{{ $media['date'] }}</span>
                            <span class="mx-1 text-ink-500">&mdash;</span>
                            <a href="{{ $media['url'] }}"
                               target="_blank"
                               rel="noopener"
                               class="text-muted-400 transition-colors hover:text-accent">
                                {{ $media['name'] }} に掲載されました
                            </a>
                        </div>
                    @endforeach
                </div>
            </div>

            <!-- データ出典 -->
            <div class="w-full border-t border-ink-600 pt-6">
                <p class="text-[10px] leading-relaxed text-muted-400">駅データ: 国土数値情報（鉄道データ）国土交通省</p>
            </div>

            <!-- アフィリエイト開示 -->
            <div class="w-full pt-4">
                <p class="text-[10px] leading-relaxed text-muted-400">当サイトは楽天アフィリエイト、Amazonアソシエイト、バリューコマース等のアフィリエイトプログラムに参加しています。Amazonのアソシエイトとして、MotoHubは適格販売により収入を得ています。</p>
            </div>

            <!-- コピーライト -->
            <div class="w-full pt-4">
                <p class="text-[10px] font-bold uppercase tracking-widest text-ink-500">
                    &copy; {{ date('Y') }} MotoHub Project - All Rights Reserved.
                </p>
            </div>
        </div>
    </div>
</footer>
