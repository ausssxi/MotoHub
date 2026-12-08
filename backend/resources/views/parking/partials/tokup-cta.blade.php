{{-- 特P（予約できる駐車場）送客CTA。akippa-cta と同じ作法・同じ見た目で揃える。
     リンクは App\Support\TokuPLink::ctaFor() が解決：
       ・notes（無ければ description）から特Pの個別URLが抽出できる駐車場でのみ表示
         （会社名では絞らない。管理会社が別でも特Pで予約できる物件があるため）
       ・TOKUP_DEEP_URL があれば {url} にその駐車場の個別URLを入れてディープリンク
       ・無ければ TOKUP_URL（トップLP）へ
       ・どちらも未設定なら非表示（偽ボタンも素のURLへの送客も置かない）
     ★ 特Pは常にアフィリエイト送客なので、PR・広告表記と rel="nofollow sponsored noopener"、
       計測img（設定時）を必ず出す。
     ★ 二輪可否は断定しない（物件ごとに異なるため「バイクを停められる区画もあります」とは書かない）。 --}}
@php $tokupCta = \App\Support\TokuPLink::ctaFor($parking->notes ?? null, $parking->description ?? null); @endphp
@if($tokupCta)
<div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-5 mb-6">
    <p class="text-[10px] font-black tracking-widest text-gray-500 uppercase mb-1">PR・広告</p>
    <div class="flex items-start gap-3">
        <span class="bg-green-50 text-green-600 p-2 rounded-lg shrink-0"><i data-lucide="calendar-check" class="w-5 h-5"></i></span>
        <div class="min-w-0">
            <p class="text-sm font-black text-gray-900">この駐車場は予約できます</p>
            <p class="text-xs text-gray-500 leading-relaxed mt-0.5">予約制の駐車場サービス「特P」で空き状況と料金を確認できます。</p>
            {{-- GA4 送客計測用の data-*（akippa と同じ委譲リスナーが outbound_parking_click を送る）。 --}}
            <a href="{{ $tokupCta['url'] }}" target="_blank" rel="nofollow sponsored noopener"
               data-outbound="parking"
               data-partner="tokup"
               data-position="detail_cta"
               data-parking-id="{{ $parking->id }}"
               data-prefecture="{{ $parking->prefecture }}"
               class="mt-3 inline-flex items-center gap-1.5 bg-gray-900 hover:bg-black text-white text-xs font-bold px-4 py-2.5 rounded-lg transition-colors">
                <i data-lucide="calendar-check" class="w-4 h-4"></i>{{ $tokupCta['deeplink'] ? 'この駐車場を特Pで予約する' : '特Pで予約する' }}
            </a>
        </div>
    </div>
    @if(!empty($tokupCta['imp_url']))
    <img src="{{ $tokupCta['imp_url'] }}" width="1" height="1" alt="" style="border:0;position:absolute;left:-9999px;" aria-hidden="true">
    @endif
</div>
@endif
