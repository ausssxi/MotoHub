{{--
    社外品の適合（ショップ記載）。

    ★ MotoHubが確認した適合ではない。「適合（MotoHub確認済み）」とは別のセクション・別のラベルにする。
    ★ 商品名・ショップ名・商品URLは持っていない（楽天ウェブサービス規約 第10条1項7号・9号）。
      名乗りは「メーカー名＋メーカー品番」、導線は品番＋車種名での検索リンク。
    ★ 「複数ショップ記載」は、同じ品番×型式を2ショップ以上が書いていたもの。
    ★ 色クラスはビルド済みCSSにあるものだけを使う（bg-base-100 / text-muted / border-line 等）。
--}}
<section class="mt-10">
    <h2 class="text-lg font-bold text-ink">社外品の適合（ショップ記載）</h2>

    <p class="mt-1 text-xs leading-relaxed text-muted">
        ショップの商品説明に書かれた適合です。MotoHubは確認していません。
        購入前に商品ページの適合表もご確認ください。
    </p>

    <ul class="mt-3 space-y-2">
        @foreach($aftermarketFitments as $fitment)
            <li class="rounded-xl border border-line bg-white p-4">
                <div class="flex flex-wrap items-start gap-3">
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-numeric text-sm font-bold text-ink">{{ $fitment['part_number'] }}</span>

                            @if($fitment['maker'])
                                <span class="text-xs text-muted">{{ $fitment['maker'] }}</span>
                            @endif

                            <span class="rounded-full bg-base-100 px-2 py-0.5 text-[11px] font-bold text-ink">
                                {{ implode(' / ', $fitment['frame_codes']) }}
                            </span>

                            @if($fitment['multi'])
                                <span class="rounded-full bg-accent px-2 py-0.5 text-[11px] font-bold text-ink">複数ショップ記載</span>
                            @endif
                        </div>

                        <p class="mt-1 text-[11px] leading-relaxed text-muted">
                            @if($fitment['year_label'])
                                年式 {{ $fitment['year_label'] }} ／
                            @endif
                            {{ implode('・', $fitment['malls']) }}の
                            <span class="font-numeric">{{ $fitment['shop_count'] }}</span>ショップが記載
                            @if($fitment['jan'])
                                ／ JAN {{ $fitment['jan'] }}
                            @endif
                            @if($fitment['last_seen_at'])
                                ／ 取得 {{ $fitment['last_seen_at']->format('Y-m-d') }}
                            @endif
                        </p>
                    </div>

                    <a href="{{ $fitment['search_url'] }}"
                       class="inline-flex min-h-[36px] shrink-0 items-center rounded-full bg-base-100 px-4 text-xs font-bold text-ink transition-colors hover:text-accent-text">
                        品番で探す
                    </a>
                </div>
            </li>
        @endforeach
    </ul>

    <p class="mt-3 text-[11px] leading-relaxed text-muted">
        型式・年式はショップの商品説明に書かれていたものです。年式の記載が無い商品は「年式」を出していません。
    </p>
</section>
