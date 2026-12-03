{{--
    スマホ下部タブナビゲーション（md以上で非表示）。

    新UI（4本柱）：探す／マップ／パーツ／ストア／その他 の5タブ。
    - タブの定義は config/nav.php の pillars が唯一の正
    - 「その他」は /more（more.index）へ。旧ハンバーガーの大量リンクはそこへ移設済み
    - 各タブは最低44pxのタップ領域を確保（h-16 ＝ 64px）
    ★ 高さを変えたら layout.blade.php の body の pb-16 も合わせること
--}}
@php
    $pillars = \App\Support\Nav::pillars();
    $activePillar = \App\Support\Nav::activePillarKey();
    $isOther = \App\Support\Nav::isOther();
@endphp

<nav id="bottom-nav"
     class="fixed bottom-0 left-0 right-0 z-50 h-16 w-full border-t border-ink-700 bg-ink font-body md:hidden"
     style="padding-bottom: env(safe-area-inset-bottom, 0px);"
     aria-label="モバイルナビゲーション">
    <div class="grid h-full w-full grid-cols-5">

        @foreach($pillars as $pillar)
            @php $isActive = $activePillar === $pillar['key']; @endphp
            <a href="{{ route($pillar['route']) }}"
               @if($isActive) aria-current="page" @endif
               class="flex min-h-[44px] flex-col items-center justify-center gap-1 {{ $isActive ? 'text-accent' : 'text-muted-300' }}">
                <i data-lucide="{{ $pillar['icon'] }}" class="h-[22px] w-[22px]"></i>
                <span class="text-[11px] font-bold leading-none">{{ $pillar['short'] }}</span>
            </a>
        @endforeach

        {{-- その他 → /more --}}
        <a href="{{ route('more.index') }}"
           @if($isOther) aria-current="page" @endif
           class="flex min-h-[44px] flex-col items-center justify-center gap-1 {{ $isOther ? 'text-accent' : 'text-muted-300' }}">
            <i data-lucide="menu" class="h-[22px] w-[22px]"></i>
            <span class="text-[11px] font-bold leading-none">その他</span>
        </a>
    </div>
</nav>
