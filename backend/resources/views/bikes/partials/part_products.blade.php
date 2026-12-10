{{--
    パーツマップの部品1件ぶんの商品リスト（HTMLの断片）。
    /bikes/{メーカー}/{車種}/parts/items/{部位}/{並び順} が返す。

    ★ 行を開いたときだけ呼ばれる（ページ表示では呼ばない）。
    ★ 価格・在庫はDBに持たない。モールAPIの結果をその場で出すだけ。
    ★ 外部リンクは target="_blank" rel="noopener sponsored"（アフィリエイト）。
    ★ 返すクラスはビルド済みCSSにあるものだけ（JS側でマークアップを組まない）。
--}}
@php
    $highlights = $item['highlights'] ?? [];

    // 楽天の画像は 128x128 で返るので、200x200 をもらう（比較ページと同じ扱い）
    $thumb = fn (string $url) => $url === '' ? '' : str_replace('?_ex=128x128', '?_ex=200x200', $url);

@endphp

<div class="border-t border-line bg-base-100 px-5 py-4">

    {{-- この一覧が何なのかを明示する（規格があるかどうかで見出しを変える） --}}
    <p class="text-xs font-bold text-ink">{{ $item['list_label'] }}</p>
    <p class="mt-0.5 text-[11px] leading-relaxed text-muted">購入前に商品ページで適合をご確認ください。</p>
    @if($fallback_used)
        <p class="mt-0.5 font-numeric text-[11px] leading-relaxed text-muted">
            「{{ $item['query'] }}」では0件だったので、「{{ $query }}」で探しました。
        </p>
    @endif

    {{-- 社外品（ショップ記載の適合）。この部品に対応づけられたジャンルのものだけ
         （config/mall_part_zones.php）。
         ★ MotoHubが確認した適合ではない。名乗りは「ショップ記載」。
         ★ 商品名・商品URLは持っていないので、メーカー名＋メーカー品番で名乗り、
           導線は品番＋車種名での検索リンク。 --}}
    @if(!empty($shopFitments))
        <div class="mt-3 rounded-xl border border-line bg-white p-3">
            <p class="text-xs font-bold text-ink">社外品（ショップ記載の適合）</p>
            <p class="mt-0.5 text-[11px] leading-relaxed text-muted">
                ショップの商品説明に書かれた適合です。MotoHubは確認していません。
                購入前に商品ページの適合表もご確認ください。
            </p>

            <ul class="mt-2 space-y-2">
                @foreach($shopFitments as $shopFitment)
                    <li class="flex flex-wrap items-center gap-2 border-t border-line pt-2 first:border-t-0 first:pt-0">
                        <span class="font-numeric text-sm font-bold text-ink">{{ $shopFitment['part_number'] }}</span>

                        @if($shopFitment['maker'])
                            <span class="text-[11px] text-muted">{{ $shopFitment['maker'] }}</span>
                        @endif

                        <span class="rounded-full bg-base-100 px-2 py-0.5 text-[11px] font-bold text-ink">
                            {{ implode(' / ', $shopFitment['frame_codes']) }}
                        </span>

                        @if($shopFitment['multi'])
                            <span class="rounded-full bg-accent px-2 py-0.5 text-[11px] font-bold text-ink">複数ショップ記載</span>
                        @endif

                        @if($shopFitment['year_label'])
                            <span class="text-[11px] text-muted">年式 {{ $shopFitment['year_label'] }}</span>
                        @endif

                        <a href="{{ $shopFitment['search_url'] }}"
                           class="ml-auto inline-flex min-h-[36px] shrink-0 items-center rounded-full bg-base-100 px-3 text-xs font-bold text-ink transition-colors hover:text-accent-text">
                            品番で探す
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- 純正品番（eBay出品）。この部品に対応づけられたカテゴリの品番だけ（config/ebay_part_zones.php）。
         ★ 「適合（MotoHub確認済み）」とは別のラベル。MotoHubは適合を確認していない。
         ★ 出るのは「出品中」かつ「6時間以内に確認した」出品だけ（規約 8.1(c)）。
         ★ 価格はその出品の価格をそのまま出す（平均・相場は出さない＝8.1(d)）。 --}}
    @if(!empty($ebayParts))
        <div class="mt-3 rounded-xl border border-line bg-white p-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs font-bold text-ink">純正品番（eBay出品）</p>

                {{-- キャンペーンIDが入っているあいだはアフィリエイトリンクになるのでPR表記を出す --}}
                @if(\App\Support\EbayAffiliate::enabled())
                    <span class="text-[10px] font-black tracking-widest text-gray-500 uppercase">PR・広告</span>
                @endif
            </div>
            <p class="mt-0.5 text-[11px] leading-relaxed text-muted">
                eBay（アメリカ）の出品から自動で集めた品番です。MotoHubは適合を確認していません。
                購入前に商品ページで適合をご確認ください。
            </p>

            <ul class="mt-2 space-y-2">
                @foreach($ebayParts as $ebayPart)
                    @php($ebaySource = $ebayPart['sources'][0] ?? null)
                    <li class="flex flex-wrap items-center gap-2 border-t border-line pt-2 first:border-t-0 first:pt-0">
                        {{-- 品番ページ（/parts/number/{品番}）がある品番はリンクにする。
                             無い品番は文字のまま（404へのリンクを作らない）。内部リンクなので rel は付けない。
                             URLはコントローラが入れる（page_url） --}}
                        @if($ebayPart['page_url'] ?? null)
                            <a href="{{ $ebayPart['page_url'] }}"
                               class="font-numeric text-sm font-bold text-ink underline decoration-dotted hover:text-accent-text">{{ $ebayPart['mpn'] }}</a>
                        @else
                            <span class="font-numeric text-sm font-bold text-ink">{{ $ebayPart['mpn'] }}</span>
                        @endif

                        @if($ebayPart['brand'])
                            <span class="text-[11px] text-muted">{{ $ebayPart['brand'] }}</span>
                        @endif

                        <span @class([
                            'rounded-full px-2 py-0.5 text-[11px]',
                            'bg-base-100 font-bold text-ink' => $ebayPart['has_frame_code'],
                            'text-muted' => ! $ebayPart['has_frame_code'],
                        ])>{{ $ebayPart['frame_code_label'] }}</span>

                        @if($ebaySource && $ebaySource['price'])
                            <span class="font-numeric text-[11px] text-muted">{{ $ebaySource['price'] }}</span>
                        @endif

                        @if($ebaySource && $ebaySource['url'])
                            <a href="{{ $ebaySource['url'] }}" target="_blank" rel="{{ \App\Support\EbayAffiliate::REL }}"
                               data-part-click="ebay"
                               data-part-zone="{{ $item['zone'] }}"
                               data-part-key="{{ $item['key'] }}"
                               class="ml-auto inline-flex min-h-[36px] shrink-0 items-center rounded-full bg-base-100 px-3 text-xs font-bold text-ink transition-colors hover:text-accent-text">
                                eBayで見る
                            </a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($products !== [])
        <ul class="mt-3 space-y-2">
            @foreach($products as $product)
                <li class="flex gap-3 rounded-xl border border-line bg-white p-3">
                    <div class="h-16 w-16 shrink-0 overflow-hidden rounded-lg bg-base-100">
                        @if(!empty($product['image']))
                            <img src="{{ $thumb($product['image']) }}" alt=""
                                 class="h-full w-full object-contain" loading="lazy" decoding="async">
                        @endif
                    </div>

                    <div class="min-w-0 flex-1">
                        <p class="line-clamp-2 text-xs leading-relaxed text-ink">
                            {!! \App\Support\ProductNameHighlight::html((string) $product['name'], $highlights) !!}
                        </p>

                        {{-- 社外品の適合（ショップ記載）。MotoHubが確認した適合ではないので、
                             必ず「ショップ記載」と名乗る（aftermarket_fitments に入っている品番だけ付く） --}}
                        @if(!empty($product['shop_fitment']))
                            <p class="mt-1">
                                <span class="inline-block rounded-full bg-base-100 px-2 py-0.5 text-[11px] font-bold text-ink">
                                    {{ $product['shop_fitment']['label'] }}
                                </span>
                                <span class="ml-1 text-[11px] text-muted">
                                    型式 {{ implode(' / ', $product['shop_fitment']['frame_codes']) }}
                                </span>
                            </p>
                        @endif

                        <p class="mt-1 text-[11px] text-muted">
                            @if(!empty($product['maker']))
                                <span class="font-bold text-ink">{{ $product['maker'] }}</span>
                                <span aria-hidden="true"> ／ </span>
                            @endif
                            {{ $product['mall'] === 'rakuten' ? '楽天市場' : 'Yahoo!ショッピング' }}
                            @if(!empty($product['shop']))
                                <span class="block truncate">{{ $product['shop'] }}</span>
                            @endif
                        </p>

                        <div class="mt-1.5 flex items-center justify-between gap-2">
                            <span class="font-numeric text-sm font-black text-ink">
                                @if((int) $product['price'] > 0)
                                    &yen;{{ number_format((int) $product['price']) }}
                                @else
                                    価格は商品ページで
                                @endif
                            </span>
                            {{-- data-part-click … どの部品が押されたかの記録用（リンクの動きは変えない） --}}
                            <a href="{{ $product['url'] }}" target="_blank" rel="noopener sponsored"
                               data-part-click="{{ $product['mall'] }}"
                               data-part-zone="{{ $item['zone'] }}"
                               data-part-key="{{ $item['key'] }}"
                               data-part-position="{{ $loop->index }}"
                               class="inline-flex min-h-[36px] shrink-0 items-center rounded-full bg-accent px-4 text-xs font-bold text-accent-text transition-opacity hover:opacity-80">
                                見る
                            </a>
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>

        <p class="mt-2 text-[11px] leading-relaxed text-muted">
            楽天市場・Yahoo!ショッピングの検索結果です（アフィリエイトリンクを含みます）。
            価格・在庫は商品ページでご確認ください。
        </p>
        @if(collect($products)->contains(fn ($p) => ! empty($p['shop_fitment'])))
            <p class="mt-1 text-[11px] leading-relaxed text-muted">
                「適合（ショップ記載）」は、ショップの商品説明に書かれた適合です。MotoHubは確認していません。
            </p>
        @endif
    @elseif($unavailable)
        <p class="mt-3 rounded-xl border border-line bg-white p-3 text-xs leading-relaxed text-muted">
            いま商品情報を取得できませんでした（アクセスが混み合っています）。
            少し待ってから、もう一度開いてみてください。
        </p>
    @else
        {{-- 0件のときは、下に残してある検索リンク（モールの検索ページ）へ誘導する --}}
        <p class="mt-3 text-xs leading-relaxed text-muted">
            この検索語では商品が見つかりませんでした。下のリンクから各モールで探してみてください。
        </p>
    @endif
</div>
