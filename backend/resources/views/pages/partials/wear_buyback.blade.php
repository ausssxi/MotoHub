{{--
    バイクウェア・用品の宅配買取（config/buyback.php の 'wear'）。

    ★ 位置づけ: 「バイク本体とは別に、ウェアや用品も売れる」。本体の買取一覧とは別の小さい枠。
    ★ URL が .env に入っていなければ枠ごと出さない（偽ボタンを置かない）。
    ★ 説明は広告主の公式に書いてある事実だけ。買取実績の金額は置かない。
    ★ 外部リンクは rel="nofollow sponsored noopener"、PR 表記、表示計測の1×1画像。
    ★ /sell は旧UIの配色（gray / blue 系）。買取一覧より控えめにする（枠を小さく・ボタンは白地）。
--}}
@php($wearService = \App\Support\BuybackServices::wear())

@if($wearService !== null)
    <section class="max-w-4xl mx-auto px-4 mt-4" aria-labelledby="wear-buyback-heading">
        <div class="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
            <div class="flex flex-wrap items-center gap-2 mb-1">
                <h2 id="wear-buyback-heading" class="text-sm font-black text-gray-900">ウェアや用品も売る</h2>
                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-[10px] font-bold text-gray-500">PR</span>
            </div>

            <p class="text-[11px] text-gray-500 leading-relaxed mb-3">
                バイク本体とは別に、着なくなったウェアやヘルメットを宅配で買い取るサービスです。
                このコーナーは広告で、MotoHubはリンク先での申し込みにより報酬を受け取ることがあります。
            </p>

            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0">
                    <p class="text-sm font-black text-gray-900">{{ $wearService['name'] }}</p>
                    @if(trim((string) ($wearService['note'] ?? '')) !== '')
                        <p class="mt-0.5 text-[11px] leading-relaxed text-gray-500">{{ $wearService['note'] }}</p>
                    @endif
                </div>

                <a href="{{ $wearService['url'] }}"
                   target="_blank"
                   rel="nofollow sponsored noopener"
                   class="inline-flex min-h-[44px] shrink-0 items-center justify-center gap-1.5 rounded-xl border border-blue-200 bg-white px-4 text-xs font-black text-blue-700 transition-colors hover:bg-blue-50">
                    ウェアの買取を見る
                    <i data-lucide="external-link" class="w-3.5 h-3.5"></i>
                </a>
            </div>

            {{-- 表示計測用の画像（1×1）。上の flex の中には置かない（ボタンの配置が崩れる）。 --}}
            @if(trim((string) ($wearService['imp_url'] ?? '')) !== '')
                <img src="{{ $wearService['imp_url'] }}" width="1" height="1" alt="" style="border:0">
            @endif
        </div>
    </section>
@endif
