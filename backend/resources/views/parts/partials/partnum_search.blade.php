{{--
  「品番で探す」の入力欄。送信先は /parts/lookup で、品番・JANなら価格比較ページ、
  それ以外はいつものキーワード検索へ振り分ける（判定は App\Support\PartNumber）。

  $compact = true のときは説明文を出さない（ページ最上部に置くとき用）。
--}}
<form action="{{ route('parts.lookup') }}" method="GET"
    class="bg-white rounded-xl border border-gray-200 shadow-sm p-3 sm:p-4">
    <label for="partnum-code" class="block text-xs font-bold text-gray-600 mb-1">品番で探す</label>
    <div class="flex gap-2">
        <input type="text" id="partnum-code" name="code" inputmode="latin" autocomplete="off"
            value="{{ request('code') }}"
            placeholder="例: 16211-KAZ-000"
            class="flex-1 min-w-0 border border-gray-300 rounded-lg px-3 py-2.5 text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
        <button type="submit"
            class="shrink-0 bg-blue-600 hover:bg-blue-700 text-white font-bold text-sm px-5 py-2.5 rounded-lg transition-colors">
            価格を比較
        </button>
    </div>
    @unless($compact ?? false)
    <p class="text-[11px] text-gray-500 mt-2">
        純正品番やJANを入れると、楽天市場とYahoo!ショッピングの価格を安い順に並べます。
    </p>
    @endunless
</form>
