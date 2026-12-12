{{--
  海外の純正パーツ店への「検索ページへのリンク」だけを並べる。

  ★ CMSNL（オランダの純正パーツ店） … CJ経由のディープリンク。価格・在庫・画像は取らない。
  ★ 設定（.env）が揃っているときだけ $links に中身が入る。空ならこのセクションは出ない。

  $links は App\Support\MallSearchLink::overseasForPartNumber() の戻り値。
--}}
@php($links = collect($links ?? []))
@if($links->isNotEmpty())
<section class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 sm:p-5">
    <div class="flex items-center justify-between gap-3 mb-3 flex-wrap">
        <h3 class="text-sm font-black text-gray-800">海外の純正パーツ店で探す</h3>
        <span class="text-[10px] font-black tracking-widest text-gray-400 uppercase">PR・広告</span>
    </div>
    <p class="text-xs text-gray-500 mb-3">
        海外の純正パーツ店です。国内で見つからない品番も扱っていることがあります。品番で検索したページが開くので、価格・送料・在庫は各サイトでご確認ください。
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
