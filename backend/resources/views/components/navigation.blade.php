{{--
    グローバルヘッダー（新UI・4本柱）。

    - 黒(ink)背景。左にロゴ、中央に4本柱＋その他、右に通知・比較・お気に入り・ログイン
    - 柱の定義は config/nav.php が唯一の正。ここにリンクを直書きしない
    - 既存のPC検索パネル／スマホ検索パネルとサジェストは維持している。
      ★ suggest.js が ID で要素を掴んでいる（public/js/search/suggest.js:179-229）。
        nav-search-input / nav-suggest-results / nav-suggest-list / nav-search-form / nav-search-container
        mobile-nav-search-input / mobile-nav-suggest-results / mobile-nav-suggest-list /
        mobile-nav-search-form / mobile-nav-search-bar
        これらの ID は変更しないこと。
    - 旧スマホメニュー（ハンバーガー内の大量のリンク）は /more（more.index）へ移設済み。
--}}
@props(['showSearch' => true, 'keyword' => ''])

@php
    $pillars = config('nav.pillars', []);
    $activePillar = \App\Support\Nav::activePillarKey();
    $isOther = \App\Support\Nav::isOther();
@endphp

<header class="sticky top-0 z-50 bg-ink text-base-100 font-body">
    <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        <div class="flex h-14 items-center gap-3 md:h-[68px] md:gap-6">

            {{-- ロゴ --}}
            <a href="{{ route('bikes.index') }}" class="flex shrink-0 items-center gap-2 text-base-100 hover:text-base-100">
                <span class="flex h-[26px] w-[26px] items-center justify-center rounded-md bg-accent font-numeric text-sm font-bold text-ink md:h-[30px] md:w-[30px] md:text-base">M</span>
                <span class="font-numeric text-lg font-bold tracking-tight md:text-[22px]">MotoHub</span>
            </a>

            {{-- 4本柱＋その他（PC） --}}
            <nav aria-label="メインメニュー" class="hidden flex-1 items-center gap-1 md:flex">
                @foreach($pillars as $pillar)
                    @php $isActive = $activePillar === $pillar['key']; @endphp
                    <a href="{{ route($pillar['route']) }}"
                       @if($isActive) aria-current="page" @endif
                       class="flex items-center gap-2 whitespace-nowrap rounded-full px-4 py-2.5 text-sm font-bold transition-colors {{ $isActive ? 'bg-accent text-ink' : 'text-base-100 hover:bg-ink-700' }}">
                        {{ $pillar['label'] }}
                        @if(!empty($pillar['badge_short']))
                            <span class="rounded-full bg-ink-600 px-2 py-0.5 text-[11px] font-medium text-base-200">{{ $pillar['badge_short'] }}</span>
                        @endif
                    </a>
                @endforeach

                {{-- その他（ドロップダウン） --}}
                <div class="relative" x-data="{ open: false }">
                    <button type="button"
                            @click="open = !open" @click.outside="open = false" @keydown.escape="open = false"
                            x-bind:aria-expanded="open ? 'true' : 'false'"
                            class="flex items-center gap-1.5 whitespace-nowrap rounded-full px-4 py-2.5 text-sm font-medium transition-colors {{ $isOther ? 'bg-ink-700 text-base-100' : 'text-muted-300 hover:bg-ink-700 hover:text-base-100' }}">
                        その他
                        <i data-lucide="chevron-down" class="h-3 w-3 transition-transform duration-200" x-bind:class="{ 'rotate-180': open }"></i>
                    </button>

                    <div x-show="open" x-transition x-cloak
                         class="absolute left-0 top-full z-50 mt-2 max-h-[calc(100vh-6rem)] w-[620px] overflow-y-auto rounded-2xl border border-line bg-white shadow-2xl"
                         x-on:click="open = false">
                        <x-other-menu variant="dropdown" />
                    </div>
                </div>
            </nav>

            {{-- 右側のアクション --}}
            <div class="ml-auto flex shrink-0 items-center gap-1 md:ml-0 md:gap-2">

                {{-- スマホ用検索ボタン --}}
                @if($showSearch)
                <button type="button" id="mobile-nav-search-toggle"
                        class="rounded-full p-2 text-base-200 transition-colors hover:text-accent md:hidden"
                        aria-label="検索">
                    <i data-lucide="search" class="h-5 w-5"></i>
                </button>
                @endif

                {{-- PC用検索アイコン（$showSearch=false のトップページでは非表示） --}}
                @if($showSearch)
                <button type="button" title="検索"
                        class="hidden items-center gap-1.5 rounded-full px-3 py-2 text-[13px] font-medium text-base-200 transition-colors hover:bg-ink-700 hover:text-base-100 md:flex"
                        onclick="document.getElementById('nav-search-panel').classList.toggle('hidden'); setTimeout(() => document.getElementById('nav-search-input')?.focus(), 100);">
                    <i data-lucide="search" class="h-4 w-4"></i>
                    <span class="hidden lg:inline">検索</span>
                </button>
                @endif

                {{-- 通知ベル（対応環境のみ表示） --}}
                <div class="relative" x-data="pushBellDropdown()" x-on:click.outside="open = false" x-show="supported" x-cloak>
                    <button type="button" x-on:click="toggle()" title="通知設定"
                            class="relative flex min-w-[36px] items-center justify-center rounded-full px-2 py-2 transition-colors hover:bg-ink-700"
                            x-bind:class="count > 0 ? 'text-accent' : 'text-base-200 hover:text-base-100'">
                        <i data-lucide="bell" class="h-5 w-5"></i>
                        <span x-show="count > 0" x-text="count"
                              class="absolute -right-0.5 -top-0.5 flex h-[18px] min-w-[18px] items-center justify-center rounded-full border-2 border-ink bg-accent px-1 text-[10px] font-bold text-ink">
                        </span>
                    </button>
                    <div x-show="open" x-transition x-cloak
                         class="absolute right-0 z-50 mt-2 w-72 rounded-2xl border border-line bg-white py-2 shadow-2xl">
                        <div class="border-b border-line px-4 py-2">
                            <p class="text-xs font-bold text-ink">通知中の車種</p>
                            <p class="mt-0.5 text-[10px] font-medium text-muted">📬 毎朝 8:30 に値下げ・新着をお届け中</p>
                        </div>
                        <div class="max-h-60 overflow-y-auto">
                            <template x-if="count === 0">
                                <p class="px-4 py-6 text-center text-xs text-muted">通知登録はまだありません。<br>車種詳細ページから登録できます。</p>
                            </template>
                            <template x-for="item in items" x-bind:key="item.id">
                                <a x-bind:href="item.url" class="flex items-center justify-between px-4 py-2.5 transition-colors hover:bg-base-100">
                                    <span class="truncate text-xs font-bold text-ink" x-text="item.name"></span>
                                    <i data-lucide="chevron-right" class="h-3 w-3 shrink-0 text-base-400"></i>
                                </a>
                            </template>
                        </div>
                    </div>
                </div>
                <script>
                    document.addEventListener('alpine:init', function() {
                        Alpine.data('pushBellDropdown', function() {
                            return {
                                open: false,
                                count: 0,
                                items: [],
                                supported: false,
                                init: function() {
                                    // defer読み込み順の問題を回避: init時に判定
                                    try {
                                        this.supported = typeof MotoHubPush !== 'undefined'
                                            && typeof MotoHubPush.getNotificationSupport === 'function'
                                            && MotoHubPush.getNotificationSupport() === 'supported';
                                    } catch(e) {
                                        this.supported = false;
                                    }
                                    // それでもfalseなら少し待って再判定
                                    if (!this.supported) {
                                        var self = this;
                                        setTimeout(function() {
                                            try {
                                                self.supported = typeof MotoHubPush !== 'undefined'
                                                    && typeof MotoHubPush.getNotificationSupport === 'function'
                                                    && MotoHubPush.getNotificationSupport() === 'supported';
                                            } catch(e) {}
                                        }, 500);
                                    }
                                    this.loadSubs();
                                    var self = this;
                                    window.addEventListener('push-subs-changed', function() {
                                        self.items = [];
                                        self.loadSubs();
                                    });
                                },
                                toggle: function() {
                                    this.loadSubs();
                                    this.open = !this.open;
                                    var self = this;
                                    if (this.open) {
                                        this.$nextTick(function() { if (typeof lucide !== 'undefined') lucide.createIcons(); });
                                    }
                                },
                                loadSubs: function() {
                                    try {
                                        var subs = JSON.parse(localStorage.getItem('push_subs') || '{}');
                                        var ids = Object.keys(subs);
                                        this.count = ids.length;
                                        if (ids.length === 0) {
                                            this.items = [];
                                            return;
                                        }
                                        var self = this;
                                        fetch('/api/push/subscribed-models?ids=' + ids.join(','))
                                            .then(function(r) { return r.json(); })
                                            .then(function(data) {
                                                self.items = data;
                                                self.$nextTick(function() { if (typeof lucide !== 'undefined') lucide.createIcons(); });
                                            })
                                            .catch(function() {
                                                self.items = ids.map(function(id) {
                                                    return { id: id, name: '車種ID: ' + id, url: '/bikes/search?bike_model_id=' + id };
                                                });
                                            });
                                    } catch(e) { this.count = 0; this.items = []; }
                                }
                            };
                        });
                    });
                </script>

                {{-- 比較 --}}
                <a href="{{ route('bikes.compare') }}" title="車両比較"
                   class="relative hidden min-w-[36px] items-center justify-center rounded-full px-2 py-2 text-base-200 transition-colors hover:bg-ink-700 hover:text-base-100 sm:flex">
                    <i data-lucide="scale" class="h-5 w-5"></i>
                    <span id="compare-count-badge"
                          class="absolute -right-0.5 -top-0.5 hidden h-[18px] min-w-[18px] items-center justify-center rounded-full border-2 border-ink bg-accent px-1 text-[10px] font-bold text-ink">
                    </span>
                </a>
                <script>
                    document.addEventListener('DOMContentLoaded', function() {
                        var ids = JSON.parse(localStorage.getItem('motohub_compare_list') || '[]');
                        var badge = document.getElementById('compare-count-badge');
                        if (badge && ids.length > 0) {
                            badge.textContent = ids.length;
                            badge.classList.remove('hidden');
                            badge.classList.add('flex');
                        }
                    });
                </script>

                {{-- お気に入り --}}
                <a href="{{ route('wishlist') }}" title="お気に入り一覧"
                   class="relative flex min-w-[36px] items-center justify-center gap-1.5 rounded-full px-2 py-2 text-base-200 transition-colors hover:bg-ink-700 hover:text-base-100 md:px-3">
                    <i data-lucide="heart" class="h-5 w-5"></i>
                    <span class="hidden text-[13px] font-medium lg:inline">お気に入り</span>
                    <span id="wishlist-count"
                          class="absolute -right-0.5 -top-0.5 flex h-[18px] min-w-[18px] items-center justify-center rounded-full border-2 border-ink bg-accent px-1 text-[10px] font-bold text-ink {{ isset($wishlistCount) && $wishlistCount > 0 ? '' : 'hidden' }}">
                        {{ $wishlistCount ?? '' }}
                    </span>
                </a>

                {{-- ログイン・アカウント --}}
                <div class="relative" x-data="{ open: false }">
                    @auth
                        <button type="button" @click="open = !open" @click.outside="open = false"
                                class="flex items-center gap-2 rounded-full px-1.5 py-1.5 transition-colors hover:bg-ink-700">
                            <span class="flex h-8 w-8 items-center justify-center overflow-hidden rounded-full bg-base-100 text-ink">
                                @if(auth()->user()->avatar_url)
                                    <img src="{{ auth()->user()->avatar_url }}" alt="" class="h-full w-full object-cover">
                                @else
                                    <i data-lucide="user" class="h-4 w-4"></i>
                                @endif
                            </span>
                            <span class="hidden max-w-[100px] truncate text-[13px] font-medium text-base-100 sm:block">{{ auth()->user()->displayName() }}</span>
                            <i data-lucide="chevron-down" class="h-3 w-3 text-muted-300"></i>
                        </button>

                        <div x-show="open" x-transition x-cloak
                             class="absolute right-0 z-50 mt-2 w-52 overflow-hidden rounded-2xl border border-line bg-white py-1 shadow-2xl">
                            <div class="border-b border-line px-4 py-3">
                                <p class="text-xs text-muted">ログイン中</p>
                                <p class="truncate text-sm font-bold text-ink">{{ auth()->user()->email }}</p>
                            </div>
                            <a href="{{ route('dashboard') }}" class="flex items-center gap-2 px-4 py-2.5 text-xs font-bold text-ink transition-colors hover:bg-base-100">
                                <i data-lucide="layout-dashboard" class="h-3.5 w-3.5"></i> マイページ
                            </a>
                            {{-- 自分の公開プロフィール（公開ガレージがある時だけ表示） --}}
                            @if(auth()->user()->public_token)
                            <a href="{{ route('riders.profile', auth()->user()->public_token) }}" target="_blank" rel="noopener" class="flex items-center gap-2 px-4 py-2.5 text-xs font-bold text-ink transition-colors hover:bg-base-100">
                                <i data-lucide="user-circle" class="h-3.5 w-3.5"></i> 公開プロフィールを見る
                            </a>
                            @endif
                            <a href="{{ route('profile.edit') }}" class="flex items-center gap-2 px-4 py-2.5 text-xs font-bold text-ink transition-colors hover:bg-base-100">
                                <i data-lucide="settings" class="h-3.5 w-3.5"></i> アカウント設定
                            </a>
                            <form method="POST" action="{{ route('logout') }}" class="mt-1 border-t border-line">
                                @csrf
                                <button type="submit" class="flex w-full items-center gap-2 px-4 py-2.5 text-left text-xs font-bold text-accent-text transition-colors hover:bg-base-100">
                                    <i data-lucide="log-out" class="h-3.5 w-3.5"></i> ログアウト
                                </button>
                            </form>
                        </div>
                    @else
                        <div class="flex items-center gap-1">
                            <a href="{{ route('login') }}" class="whitespace-nowrap rounded-full bg-base-100 px-4 py-2.5 text-[13px] font-bold text-ink transition-colors hover:bg-base-200">
                                ログイン
                            </a>
                            <a href="{{ route('register') }}" class="hidden whitespace-nowrap rounded-full px-3 py-2.5 text-[13px] font-medium text-base-200 transition-colors hover:bg-ink-700 hover:text-base-100 lg:inline-block">
                                会員登録
                            </a>
                        </div>
                    @endauth
                </div>
            </div>
        </div>

        {{-- スマホ用ドロップダウン検索バー（旧メニューのリンク群は /more に移設済み） --}}
        @if($showSearch)
        <div id="mobile-nav-search-bar" class="relative hidden pb-4 pt-2 md:hidden">
            <form action="{{ route('bikes.search') }}" method="GET" id="mobile-nav-search-form" autocomplete="off" class="w-full">
                <div class="relative w-full">
                    <div class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-muted">
                        <i data-lucide="search" class="h-4 w-4"></i>
                    </div>
                    <input type="search" name="keyword" id="mobile-nav-search-input" value="{{ $keyword }}"
                           placeholder="車種名を入力..."
                           class="w-full rounded-xl border-none bg-base-100 py-3 pl-10 pr-4 text-base text-ink transition focus:ring-2 focus:ring-accent">
                </div>
            </form>

            <a href="{{ route('more.index') }}" class="mt-3 flex items-center justify-between rounded-xl bg-ink-700 px-4 py-3 text-base-200 transition-colors active:bg-ink-600">
                <span class="flex items-center gap-2 text-[13px] font-bold">
                    <i data-lucide="layout-grid" class="h-4 w-4"></i>
                    その他のコンテンツをすべて見る
                </span>
                <i data-lucide="chevron-right" class="h-4 w-4 opacity-60"></i>
            </a>

            <div id="mobile-nav-suggest-results" class="absolute left-0 right-0 top-[56px] z-[120] mt-1 hidden overflow-hidden rounded-xl border border-line bg-white text-left shadow-2xl">
                <div id="mobile-nav-suggest-list" class="max-h-[300px] overflow-y-auto py-2"></div>
            </div>
        </div>
        @endif
    </div>

    {{-- PC用フルワイド検索パネル --}}
    @if($showSearch)
    <div id="nav-search-panel" class="hidden border-t border-ink-700 bg-ink">
        <div id="nav-search-container" class="relative mx-auto max-w-xl px-4 py-4">
            <form action="{{ route('bikes.search') }}" method="GET" id="nav-search-form" autocomplete="off" class="w-full">
                <div class="relative w-full">
                    <div class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-muted">
                        <i data-lucide="search" class="h-4 w-4"></i>
                    </div>
                    <input type="text" name="keyword" id="nav-search-input" value="{{ $keyword }}" placeholder="車種を検索..."
                           class="w-full rounded-xl border-none bg-base-100 py-3 pl-10 pr-10 text-sm text-ink transition focus:ring-2 focus:ring-accent">
                    <button type="button" aria-label="検索パネルを閉じる"
                            class="absolute inset-y-0 right-2 flex items-center text-muted hover:text-ink"
                            onclick="document.getElementById('nav-search-panel').classList.add('hidden')">
                        <i data-lucide="x" class="h-4 w-4"></i>
                    </button>
                </div>
            </form>
            <div id="nav-suggest-results" class="mt-2 hidden overflow-hidden rounded-xl bg-white text-left shadow-2xl">
                <div id="nav-suggest-list" class="max-h-[400px] overflow-y-auto py-2"></div>
            </div>
        </div>
    </div>
    @endif
</header>

{{-- サジェスト用スクリプト --}}
@if($showSearch)
    <script src="{{ asset('js/search/suggest.js') }}?v={{ asset_buster(public_path('js/search/suggest.js')) }}"></script>
@endif
