{{--
  送料の表示。$shipping は 'free' / 'conditional' / 'extra' / 'unknown'。

  ★ 送料の「金額」は楽天・Yahoo!のどちらのAPIにも無い（楽天は postageFlag の0/1、
    Yahoo!は shipping.code だけ）。そのため推定の総額は出さず、ここまでに留める。
--}}
@php($shipping = $shipping ?? null)
@if($shipping === 'free')
    <span class="inline-block px-1.5 py-0.5 bg-green-100 text-green-700 text-[10px] font-bold rounded">送料無料</span>
@elseif($shipping === 'conditional')
    <span class="inline-block px-1.5 py-0.5 bg-green-50 text-green-700 text-[10px] font-bold rounded">条件付き送料無料</span>
@elseif($shipping === 'extra')
    <span class="inline-block px-1.5 py-0.5 bg-gray-100 text-gray-500 text-[10px] font-bold rounded">送料別</span>
@else
    <span class="inline-block px-1.5 py-0.5 bg-gray-100 text-gray-500 text-[10px] font-bold rounded">送料は商品ページで確認</span>
@endif
