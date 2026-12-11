{{--
    eBayで出品中の品番（自動収集）。

    ★ 「適合（MotoHub確認済み）」とは別のセクション・別のラベルにする。混ぜない。
    ★ ここに出るのは「出品中」かつ「6時間以内に確認した」出品だけ
      （eBay API License Agreement 8.1(c)）。古いものは自動で消える。
    ★ 価格はその出品の価格をそのまま出すだけ。平均・最安・相場は出さない（8.1(d)）。
    ★ 出品者名は持っていない。
    ★ 枠は「純正部品」→「社外パーツ」→「純正品番（ブランド不明）」の順。
    ★ 外部リンクは target="_blank" rel（App\Support\EbayAffiliate::REL
      ＝ noopener nofollow sponsored）。data-part-click でクリックを記録する（モールは ebay）。
    ★ eBay Partner Network のキャンペーンIDが入っているあいだはアフィリエイトリンクになるので、
      ほかのアフィリエイトと同じ「PR・広告」を出す。空のときは素のリンクなので出さない。
--}}
<section class="mt-10">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-lg font-bold text-ink">eBayで出品中の品番</h2>

        @if(\App\Support\EbayAffiliate::enabled())
            <span class="text-[10px] font-black tracking-widest text-gray-500 uppercase">PR・広告</span>
        @endif
    </div>

    <p class="mt-1 text-xs leading-relaxed text-muted">
        eBay（アメリカ）の出品から自動で集めた品番です。MotoHubは適合を確認していません。
        購入前に商品ページで適合をご確認ください。
    </p>

    @foreach($ebayParts as $section)
        <h3 class="mt-6 text-sm font-bold text-ink">{{ $section['label'] }}</h3>

        @if($section['note'])
            <p class="mt-1 text-[11px] leading-relaxed text-muted">{{ $section['note'] }}</p>
        @endif

        <ul class="mt-3 space-y-2">
            @foreach($section['parts'] as $part)
                @php($source = $part['sources'][0] ?? null)
                <li class="rounded-xl border border-line bg-white p-4">
                    <div class="flex flex-wrap items-start gap-3">
                        @if($source && $source['image_url'])
                            <div class="h-16 w-16 shrink-0 overflow-hidden rounded-lg bg-base-100">
                                {{-- 画像はeBayのURLをそのまま参照する（保存しない） --}}
                                <img src="{{ $source['image_url'] }}" alt="" class="h-full w-full object-contain"
                                     loading="lazy" decoding="async" referrerpolicy="no-referrer">
                            </div>
                        @endif

                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                {{-- 品番ページ（適合車種・価格の記録・入手性をまとめた内部ページ）へ --}}
                                <a href="{{ route('parts.number', ['code' => \App\Support\PartNumber::normalize($part['mpn'])]) }}"
                                   class="font-numeric text-sm font-bold text-ink underline decoration-dotted hover:text-accent-text">{{ $part['mpn'] }}</a>

                                @if($part['brand'])
                                    <span class="text-xs text-muted">{{ $part['brand'] }}</span>
                                @endif

                                {{-- 部品の分類（品番の前半＋手入力）。分からないものは出さない --}}
                                @if($part['part_category_label'] ?? null)
                                    <span class="rounded-full border border-line px-2 py-0.5 text-[11px] text-muted">{{ $part['part_category_label'] }}</span>
                                @endif

                                {{-- どの型式向けか（出品タイトルに書かれていたもの）。無ければ「型式の記載なし」 --}}
                                <span @class([
                                    'rounded-full px-2 py-0.5 text-[11px]',
                                    'bg-base-100 font-bold text-ink' => $part['has_frame_code'],
                                    'text-muted' => ! $part['has_frame_code'],
                                ])>{{ $part['frame_code_label'] }}</span>

                                <span class="font-numeric text-[11px] text-muted">出品 {{ $part['listing_count'] }}件</span>
                            </div>

                            @if($source && $source['title'])
                                <p class="mt-1 line-clamp-2 text-xs leading-relaxed text-muted">{{ $source['title'] }}</p>
                            @endif
                        </div>

                        <div class="flex shrink-0 flex-col items-end gap-1">
                            @if($source && $source['price'])
                                {{-- その出品の価格。平均・相場ではない --}}
                                <span class="font-numeric text-sm font-bold text-ink">{{ $source['price'] }}</span>
                            @endif

                            @if($source && $source['url'])
                                <a href="{{ $source['url'] }}" target="_blank" rel="{{ \App\Support\EbayAffiliate::REL }}"
                                   data-part-click="ebay"
                                   data-part-zone="ebay"
                                   data-part-key="ebay_part"
                                   class="inline-flex min-h-[36px] shrink-0 items-center rounded-full bg-accent px-4 text-xs font-bold text-accent-text transition-opacity hover:opacity-80">
                                    eBayで見る
                                </a>
                            @endif

                            {{-- 国内（楽天・Yahoo!）の価格比較へ。品番そのままで送るので partnum。
                                 eBayは米国の出品なので、国内でいくらかを見られる導線をここに足す --}}
                            <a href="{{ route('parts.compare', \App\Support\PartNumber::compareParams($part['mpn'], ['ref' => 'ebay-parts'])) }}"
                               class="inline-flex min-h-[36px] shrink-0 items-center rounded-full border border-line px-4 text-xs font-bold text-ink transition-colors hover:border-accent">
                                国内の価格を比較
                            </a>
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
    @endforeach

    <p class="mt-3 text-[11px] leading-relaxed text-muted">
        出品が終わると自動で消えます。価格・在庫はeBayの商品ページでご確認ください。
    </p>
</section>
