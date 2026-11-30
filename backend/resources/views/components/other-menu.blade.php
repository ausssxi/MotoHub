{{--
    「その他」メニュー。中身は config/nav.php の 'other' が唯一の正。
    同じデータを3つの見た目で出す：

      variant="dropdown" … PCヘッダーの その他▾（2列・コンパクト）
      variant="page"     … スマホ /more（グループ見出し＋白いリストカード。遊ぶは2列）
      variant="columns"  … トップ最下部「その他のコンテンツ」（リンクのみの多段グリッド）

    リンクを足す/消すときは config/nav.php だけを直す。
--}}
@props(['variant' => 'page'])

@php
    $groups = config('nav.other', []);

    // 「遊ぶ」はゲーム定義（config/games.php）から組み立てる。リンク先は各ゲームの紹介ページ。
    $gameItems = [];
    foreach (config('games', []) as $game) {
        $gameItems[] = [
            'label' => $game['label'],
            'route' => $game['intro_route'],
            'icon' => $game['icon'] ?? 'gamepad-2',
            // 1行の説明。未設定のゲームはラベルだけ出す（config/games.php の 'card'）
            'desc' => $game['card'] ?? null,
        ];
    }
    if ($gameItems !== []) {
        $groups[] = ['title' => '遊ぶ', 'items' => $gameItems];
    }
@endphp

@if($variant === 'dropdown')
    <div class="grid grid-cols-2 gap-x-6 gap-y-5 p-5 font-body">
        @foreach($groups as $group)
            <div>
                <p class="mb-2 text-[11px] font-bold text-accent-text">{{ $group['title'] }}</p>
                <ul class="space-y-0.5">
                    @foreach($group['items'] as $item)
                        <li>
                            <a href="{{ route($item['route'], $item['params'] ?? []) }}"
                               class="flex items-center gap-2 rounded-lg px-2 py-1.5 text-[13px] font-medium text-ink hover:bg-base-100 hover:text-accent-text transition-colors">
                                @if(!empty($item['icon']))
                                    <i data-lucide="{{ $item['icon'] }}" class="w-3.5 h-3.5 shrink-0 text-muted"></i>
                                @endif
                                <span class="truncate">{{ $item['label'] }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>

@elseif($variant === 'columns')
    <div class="grid grid-cols-2 gap-8 text-sm md:grid-cols-3 lg:grid-cols-4 font-body">
        @foreach($groups as $group)
            <div>
                <p class="mb-2 text-[13px] font-bold text-accent-text">{{ $group['title'] }}</p>
                <ul class="space-y-1.5 leading-relaxed">
                    @foreach($group['items'] as $item)
                        <li>
                            <a href="{{ route($item['route'], $item['params'] ?? []) }}"
                               class="text-ink hover:text-accent-text hover:underline transition-colors">
                                {{ $item['label'] }}
                            </a>
                            @if(!empty($item['desc']))
                                <span class="mt-0.5 block text-[11px] leading-snug text-muted">{{ $item['desc'] }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>

@else
    {{-- variant="page"（/more）。タップ領域44px以上。PCで開いても崩れないよう最大幅を持たせる --}}
    <div class="mx-auto max-w-3xl space-y-8 font-body">
        @foreach($groups as $group)
            <section>
                <h2 class="mb-3 px-1 font-display text-lg font-bold text-ink">{{ $group['title'] }}</h2>

                @if($group['title'] === '遊ぶ')
                    {{-- 遊ぶは2列のボタン（各ゲームの紹介ページへ）。
                         ★ 640px未満は1列。2列だとゲーム名と1行説明が細かく折り返すため。 --}}
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        @foreach($group['items'] as $item)
                            <a href="{{ route($item['route'], $item['params'] ?? []) }}"
                               class="flex min-h-[64px] items-center gap-3 rounded-2xl border border-line bg-white px-4 py-3 transition-colors hover:border-accent active:bg-base-100">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-base-100">
                                    <i data-lucide="{{ $item['icon'] ?? 'gamepad-2' }}" class="w-4 h-4 text-accent-text"></i>
                                </span>
                                <span class="min-w-0">
                                    <span class="block text-[13px] font-bold leading-tight text-ink">{{ $item['label'] }}</span>
                                    @if(!empty($item['desc']))
                                        <span class="mt-1 block text-[11px] leading-snug text-muted">{{ $item['desc'] }}</span>
                                    @endif
                                </span>
                            </a>
                        @endforeach
                    </div>
                @else
                    <ul class="overflow-hidden rounded-2xl border border-line bg-white">
                        @foreach($group['items'] as $item)
                            <li class="border-b border-line last:border-b-0">
                                <a href="{{ route($item['route'], $item['params'] ?? []) }}"
                                   class="flex min-h-[56px] items-center justify-between gap-3 px-4 py-3 transition-colors active:bg-base-100">
                                    <span class="flex items-center gap-3">
                                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-base-100">
                                            <i data-lucide="{{ $item['icon'] ?? 'chevron-right' }}" class="w-4 h-4 text-muted"></i>
                                        </span>
                                        <span class="text-sm font-bold text-ink">{{ $item['label'] }}</span>
                                    </span>
                                    <i data-lucide="chevron-right" class="w-4 h-4 shrink-0 text-base-400"></i>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endforeach
    </div>
@endif
