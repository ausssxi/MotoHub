{{--
  純正バッジ。判定は App\Support\PartGenuine（商品名のみで判定・迷ったら付けない）。
  同じ品番でも純正と互換品・社外品・並行輸入品が並ぶため、純正だけに印を付ける。
--}}
@if($isGenuine ?? false)
    <span class="inline-block px-1.5 py-0.5 bg-gray-900 text-white text-[10px] font-black rounded">純正</span>
@endif
