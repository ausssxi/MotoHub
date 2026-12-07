{{--
    バイク買取の提携サービス（レントラックス）。

    ★ 出すのは config/buyback.php に URL が入っているサービスだけ（.env 未設定なら出さない）。
    ★ 説明は広告主の公式に書いてある事実だけ。査定額・効果の表現は置かない。
    ★ 外部リンクは rel="nofollow sponsored noopener"。見出しに PR 表記を出す。
    ★ この画面（/sell）は旧UIの配色（gray / blue 系）で作られているので、それに合わせる。
--}}
@php
    $buybackServices = collect(config('buyback.services', []))
        ->filter(fn (array $service) => trim((string) ($service['url'] ?? '')) !== '')
        ->values();
@endphp

@if($buybackServices->isNotEmpty())
    {{-- 結果カードの中のリンク（#buyback-services）から、ここへ飛ぶ --}}
    <section id="buyback-services" class="max-w-4xl mx-auto px-4 mt-16 scroll-mt-24" aria-labelledby="buyback-services-heading">
        <div class="bg-white rounded-3xl shadow-sm border border-gray-100 p-6 sm:p-8">
            <div class="flex flex-wrap items-center gap-2 mb-1">
                <h2 id="buyback-services-heading" class="text-lg font-black text-gray-900">バイクの買取査定を申し込む</h2>
                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-bold text-gray-500">PR</span>
            </div>

            <p class="text-xs text-gray-500 leading-relaxed mb-5">
                このコーナーは広告です。MotoHubはリンク先での申し込み・成約により報酬を受け取ることがあります。
                査定額・買取価格はMotoHubが保証するものではありません。
            </p>

            <ul class="space-y-3">
                @foreach($buybackServices as $service)
                    <li class="rounded-2xl border border-gray-100 bg-gray-50 p-4">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div class="min-w-0">
                                <p class="font-black text-gray-900">{{ $service['name'] }}</p>
                                @if(trim((string) ($service['note'] ?? '')) !== '')
                                    <p class="mt-1 text-xs leading-relaxed text-gray-500">{{ $service['note'] }}</p>
                                @endif
                            </div>

                            <a href="{{ $service['url'] }}"
                               target="_blank"
                               rel="nofollow sponsored noopener"
                               class="inline-flex min-h-[44px] shrink-0 items-center justify-center gap-2 rounded-xl bg-blue-600 px-5 text-sm font-black text-white transition-colors hover:bg-blue-500">
                                {{ $service['name'] }}で査定
                                <i data-lucide="external-link" class="w-4 h-4"></i>
                            </a>
                        </div>

                        {{-- 表示計測用の画像（1×1）。.env に入っているサービスだけ出す。
                             ★ 上の flex（justify-between）の中に置かないこと。
                               3つ目の要素になってボタンが中央に寄る。 --}}
                        @if(trim((string) ($service['imp_url'] ?? '')) !== '')
                            <img src="{{ $service['imp_url'] }}" width="1" height="1" alt="" style="border:0">
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    </section>
@endif
