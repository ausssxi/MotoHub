{{--
  価格を取らない相手への「検索ページへのリンク」だけを並べる。

  ★ モノタロウ … 利用規約で価格の転載が禁止されているため、価格は取得も表示もしない
  ★ モトカスタム店（カスタムジャパン） … 公式APIが無く、価格はJSで描画されるため取得しない
  ★ Amazon … PA-APIのキーが無いため価格は取得しない（アソシエイトタグ付きの検索リンクのみ）

  $links は App\Support\MallSearchLink::forPartNumber() の戻り値。
--}}
@php($links = collect($links ?? []))
@if($links->isNotEmpty())
<section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
    <div class="flex items-center justify-between gap-3 mb-3 flex-wrap">
        <h3 class="text-sm font-black text-gray-800">他のお店でも探す</h3>
        <span class="text-[10px] font-black tracking-widest text-gray-400 uppercase">PR・広告</span>
    </div>
    <p class="text-xs text-gray-500 mb-3">
        次のお店は価格を取得していません。品番で検索したページが開くので、価格は各サイトでご確認ください。
    </p>
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
        @foreach($links as $link)
        <a href="{{ $link['url'] }}" target="_blank" rel="nofollow noopener noreferrer sponsored"
            class="flex items-center justify-between gap-2 border border-gray-200 hover:border-gray-300 hover:bg-gray-50 rounded-lg px-3 py-2.5 transition-colors">
            <span class="text-xs font-bold text-gray-700">{{ $link['label'] }}</span>
            <span class="text-[10px] text-gray-400">{{ $link['note'] }}</span>
        </a>
        @endforeach
    </div>
</section>
@endif
