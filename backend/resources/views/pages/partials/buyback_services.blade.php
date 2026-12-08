{{--
    バイク買取の提携サービス（レントラックス／A8）。

    ★ 出すのは config/buyback.php に URL が入っているサービスだけ（.env 未設定なら出さない）。
    ★ 見せ方は config の tier で決まる。ここに社名も順番も直書きしない。
        tier='primary' … 上位。1社ずつ大きいカード
        それ以外        … コンパクトな行で一覧
    ★ 説明は広告主の公式に書いてある事実だけ。数字・効果の表現は置かない。
      note が空のサービスは、名前とボタンだけ出す。
    ★ 外部リンクは rel="nofollow sponsored noopener"。見出しに PR 表記を出す。
    ★ この画面（/sell）は旧UIの配色（gray / blue 系）で作られているので、それに合わせる。
--}}
@php
    $buybackPrimary = \App\Support\BuybackServices::primary();
    $buybackListed = \App\Support\BuybackServices::listed();
@endphp

@if($buybackPrimary->isNotEmpty() || $buybackListed->isNotEmpty())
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

            {{-- 上位: 1社ずつ大きいカード --}}
            @if($buybackPrimary->isNotEmpty())
                <ul class="space-y-3">
                    @foreach($buybackPrimary as $service)
                        <li class="rounded-2xl border border-gray-100 bg-gray-50 p-4 sm:p-5">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div class="min-w-0">
                                    <p class="text-base font-black text-gray-900">{{ $service['name'] }}</p>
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
            @endif

            {{-- 一覧: コンパクトな行（上位より控えめ・社数が増えても縦に伸びすぎない） --}}
            @if($buybackListed->isNotEmpty())
                <p class="mt-6 mb-2 text-xs font-bold text-gray-400">ほかの買取サービス</p>
                <ul class="divide-y divide-gray-100 rounded-2xl border border-gray-100">
                    @foreach($buybackListed as $service)
                        <li class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-black text-gray-900">{{ $service['name'] }}</p>
                                @if(trim((string) ($service['note'] ?? '')) !== '')
                                    <p class="mt-0.5 text-[11px] leading-relaxed text-gray-500">{{ $service['note'] }}</p>
                                @endif
                            </div>

                            <a href="{{ $service['url'] }}"
                               target="_blank"
                               rel="nofollow sponsored noopener"
                               class="inline-flex min-h-[44px] shrink-0 items-center justify-center gap-1.5 rounded-xl border border-blue-200 bg-white px-4 text-xs font-black text-blue-700 transition-colors hover:bg-blue-50">
                                査定する
                                <i data-lucide="external-link" class="w-3.5 h-3.5"></i>
                            </a>

                            @if(trim((string) ($service['imp_url'] ?? '')) !== '')
                                <img src="{{ $service['imp_url'] }}" width="1" height="1" alt="" style="border:0">
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
@endif
