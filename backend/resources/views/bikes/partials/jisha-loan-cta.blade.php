{{-- 自社ローンの窓口（config/affiliate.php の jisha_loan）。

     ★ 置き場所: 車両詳細のローン試算ブロックの直下。目立たせない（1行＋小さいボタン）。
     ★ URL が .env に無ければ何も出さない（偽ボタンを置かない）。
     ★ 文言は config 側に持つ。「総支払額は割高になりやすい」という注意を必ず併記する
       （有利に見せる表現は置かない。ここで文言を作らない）。
     ★ 外部リンクは rel="nofollow sponsored noopener"、PR 表記、表示計測の1×1画像。
--}}
@php($jishaLoan = config('affiliate.jisha_loan'))

@if(is_array($jishaLoan) && trim((string) ($jishaLoan['url'] ?? '')) !== '')
    <div class="mt-3 rounded-2xl border border-gray-100 bg-gray-50 px-4 py-3">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-[11px] leading-relaxed text-gray-500">
                <span class="mr-1.5 rounded-full bg-gray-200 px-1.5 py-0.5 text-[10px] font-bold text-gray-500">PR</span>
                {{ $jishaLoan['note'] }}
            </p>
            <a href="{{ $jishaLoan['url'] }}"
               target="_blank"
               rel="nofollow sponsored noopener"
               class="inline-flex shrink-0 items-center justify-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 py-2 text-[11px] font-bold text-gray-600 transition-colors hover:bg-gray-100">
                {{ $jishaLoan['label'] ?? '詳しく見る' }}
                <i data-lucide="external-link" class="w-3.5 h-3.5"></i>
            </a>
        </div>

        {{-- 表示計測用の画像（1×1）。上の flex の中には置かない（ボタンの配置が崩れる）。 --}}
        @if(trim((string) ($jishaLoan['imp_url'] ?? '')) !== '')
            <img src="{{ $jishaLoan['imp_url'] }}" width="1" height="1" alt="" style="border:0;position:absolute;left:-9999px;" aria-hidden="true">
        @endif
    </div>
@endif
