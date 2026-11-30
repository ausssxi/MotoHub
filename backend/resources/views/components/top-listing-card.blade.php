{{--
    トップページ「今日の中古バイク」の車両カード。

    ★ bikes/partials/bike_card.blade.php は検索サービスが整形した「配列」を受け取る契約
      （images / region_bargain / お得バッジ等）なので、Listing モデルをそのまま渡せない。
      トップは4台×1タブの軽い表示なので、モデルを受け取る小さなカードを別に用意した。

    受け取るprop:
      listing … App\Models\Listing
      badge   … 右上に出す短いラベル（「-12%」など）。null なら出さない
--}}
@props(['listing', 'badge' => null])

@php
    $name = trim(($listing->bikeModel?->manufacturer?->name ?? '').' '.($listing->bikeModel?->name ?? ''));
    if ($name === '') {
        $name = $listing->title ?? '車両';
    }
    // 画像は images アクセサ経由（掲載停止サイトは空配列になる）
    $image = $listing->images[0] ?? null;

    $meta = array_filter([
        $listing->model_year ? $listing->model_year.'年' : null,
        $listing->mileage ? number_format((int) $listing->mileage).'km' : null,
        $listing->shop?->prefecture,
    ]);
@endphp

<a href="{{ route('bikes.show', $listing->id) }}"
   class="group flex flex-col overflow-hidden rounded-2xl border border-line bg-white transition-colors hover:border-accent">
    <div class="relative aspect-[4/3] overflow-hidden bg-base-200">
        @if($image)
            <img src="{{ $image }}" alt="{{ $name }}"
                 class="h-full w-full object-cover transition-transform duration-500 group-hover:scale-105"
                 width="400" height="300" loading="lazy" decoding="async">
        @else
            <span class="flex h-full w-full items-center justify-center text-xs text-muted">画像なし</span>
        @endif

        @if($badge)
            <span class="absolute left-0 top-0 rounded-br-xl bg-accent px-2.5 py-1 font-numeric text-xs font-bold text-ink">{{ $badge }}</span>
        @endif
    </div>

    <div class="flex flex-col gap-1 p-3.5">
        <span class="truncate text-sm font-bold text-ink">{{ $name }}</span>
        <span class="font-numeric text-xl font-bold text-ink">
            @if($listing->total_price)
                {{ number_format((int) $listing->total_price) }}<span class="font-body text-xs font-bold text-muted">円</span>
            @else
                <span class="font-body text-xs font-bold text-muted">価格応談</span>
            @endif
        </span>
        <span class="truncate text-xs text-muted">{{ $meta === [] ? '―' : implode(' · ', $meta) }}</span>
    </div>
</a>
