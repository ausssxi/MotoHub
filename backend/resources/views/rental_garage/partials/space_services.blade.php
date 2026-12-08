{{--
    レンタルスペース（レンタルボックス・トランクルーム）の提携サービス（レントラックス）。

    ★ 出すのは config/rental_space.php に URL が入っているサービスだけ。
      2社とも .env 未設定なら、この枠ごと出ない（空のカードを出さない）。
    ★ 説明は広告主の公式に書いてある事実だけ。料金・拠点数などの数字は置かない。
      note が空のサービスは、名前とボタンだけ出す。
    ★ 外部リンクは rel="nofollow sponsored noopener"。見出しに PR 表記を出す。
    ★ 置き場所は2つ（どちらも自前のピンとは別物だと分かるよう、カードを分けて出す）：
        1. ライダーズマップ（riders/map）… レンタルガレージのレイヤーがONのときだけ
        2. レンタルガレージのエリア別一覧（rental_garage/area-*）… 一覧の下
      外枠の余白・背景は呼び出し側が持つ。このファイルはカード1枚だけを描く。
    ★ 配色はレンタルガレージの紫系に揃える（一覧・ピンと同じ系統）。
--}}
@php($rentalSpaceServices = \App\Support\RentalSpaceServices::all())

@if($rentalSpaceServices->isNotEmpty())
    <section class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 sm:p-6" aria-labelledby="rental-space-services-heading">
        <div class="flex flex-wrap items-center gap-2 mb-1">
            <h2 id="rental-space-services-heading" class="text-base font-black text-gray-900">レンタルボックス・トランクルームを借りる</h2>
            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-bold text-gray-500">PR</span>
        </div>

        <p class="text-[11px] text-gray-500 leading-relaxed mb-4">
            このコーナーは広告です。MotoHubはリンク先での申し込み・契約により報酬を受け取ることがあります。
            MotoHubの地図には出ていない事業者です。空室・料金・バイクを置けるかは各社のサイトでご確認ください。
        </p>

        <ul class="space-y-3">
            @foreach($rentalSpaceServices as $service)
                <li class="rounded-xl border border-gray-100 bg-gray-50 p-4">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <p class="font-black text-gray-900">{{ $service['name'] }}</p>
                            @if(trim((string) ($service['note'] ?? '')) !== '')
                                <p class="mt-1 text-[11px] leading-relaxed text-gray-500">{{ $service['note'] }}</p>
                            @endif
                        </div>

                        <a href="{{ $service['url'] }}"
                           target="_blank"
                           rel="nofollow sponsored noopener"
                           class="inline-flex min-h-[44px] shrink-0 items-center justify-center gap-2 rounded-xl bg-purple-600 px-5 text-sm font-black text-white transition-colors hover:bg-purple-700">
                            {{ $service['name'] }}で探す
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
    </section>
@endif
