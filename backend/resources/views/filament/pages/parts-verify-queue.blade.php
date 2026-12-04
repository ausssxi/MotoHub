{{--
    確認待ちリスト（タイヤ）。
    上から順に確認すれば、見られているページから「適合」が増える並びになっている。

    キーボード：Enter で先頭（または開いている車種）の確認画面、→ で次の車種へ。
--}}
<x-filament-panels::page>
    <div
        x-data="{
            onKey(event) {
                if (event.target.matches('input, textarea, select')) return;
                if (event.key === 'Enter') { $wire.openNext(); }
                if (event.key === 'ArrowRight') { $wire.skip(); }
            }
        }"
        x-on:keydown.window="onKey($event)"
        class="space-y-4"
    >
        {{-- 進み具合 --}}
        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
            <div class="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm">
                <span class="font-bold text-gray-950 dark:text-white">
                    確認済み {{ number_format($this->queue['done'] ?? 0) }} 車種 /
                    対象 {{ number_format($this->queue['total'] ?? 0) }} 車種
                </span>
                <span class="text-gray-500">残り {{ number_format($this->queue['remaining'] ?? 0) }} 車種</span>
                {{-- ★ 色は Filament のCSSにあるものだけ使う。バッジは x-filament::badge に任せる --}}
                <x-filament::badge color="primary">
                    今日 {{ number_format($this->queue['today'] ?? 0) }} 車種
                </x-filament::badge>
                <span class="text-xs text-gray-500">
                    Enter で確認画面 ／ → で次の車種
                </span>
            </div>

            {{--
                車種名・型式でしぼり込む（進み具合の数は動かない）。
                「ホンダ公式PDFあり」＝ config/maker_spec_links.php の対応表にある車種だけ。
            --}}
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <input type="search" wire:model.live.debounce.400ms="search" autocomplete="off"
                       placeholder="車種名・型式でしぼり込む（例：ハンターカブ / 8BJ-JA55）"
                       class="w-full max-w-md rounded-lg border-gray-300 text-sm dark:bg-gray-900 dark:border-gray-700">

                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                    <input type="checkbox" wire:model.live="onlyMakerSpec" class="rounded border-gray-300">
                    ホンダ公式PDFあり
                </label>

                @if(trim($this->search) !== '' || $this->onlyMakerSpec)
                    <x-filament::button size="sm" color="gray" wire:click="clearSearch">
                        検索をクリア
                    </x-filament::button>
                    <span class="text-xs text-gray-500">
                        該当 {{ number_format($this->queue['matched'] ?? 0) }} 車種
                    </span>
                @endif
            </div>
        </div>

        @forelse($this->queue['rows'] ?? [] as $row)
            {{-- ★ wire:key で車種ごとに別のDOMにする（入力欄が前の車種のまま使い回されないように） --}}
            <div wire:key="queue-row-{{ $row['id'] }}" @class([
                'rounded-xl border bg-white p-4 dark:bg-gray-900',
                'border-primary-500 ring-1 ring-primary-500' => $this->confirmingId === $row['id'],
                'border-gray-200 dark:border-gray-700' => $this->confirmingId !== $row['id'],
            ])>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <a href="{{ $row['url'] }}" target="_blank" rel="noopener"
                               class="font-bold text-gray-950 hover:underline dark:text-white">{{ $row['name'] }}</a>
                            @if($row['year'])
                                <span class="text-xs text-gray-500">{{ $row['year'] }}年〜</span>
                            @endif
                            @if($row['model_code'])
                                <span class="text-xs text-gray-500">型式：{{ $row['model_code'] }}</span>
                            @endif
                            @if($row['snoozed_until'])
                                <x-filament::badge color="gray" size="sm">{{ $row['snoozed_until'] }}まで保留</x-filament::badge>
                            @endif
                        </div>

                        <div class="mt-2 space-y-1 text-sm">
                            @foreach($row['targets'] as $target)
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="w-16 shrink-0 text-xs text-gray-500">{{ $target['label'] }}</span>
                                    @if($target['raw'] === '')
                                        <span class="text-xs text-gray-400">スペック表記なし</span>
                                    @else
                                        <span class="font-mono font-bold text-gray-950 dark:text-white">{{ $target['normalized'] ?? '読み取れず' }}</span>
                                        <span class="text-xs text-gray-500">元の表記：{{ $target['raw'] }}</span>
                                    @endif
                                    @if($target['verified'])
                                        <x-filament::badge color="success" size="sm">確認済み {{ $target['verified'] }}</x-filament::badge>
                                    @endif
                                </div>
                            @endforeach
                        </div>

                        <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-500">
                            <span>掲載 {{ number_format($row['listings']) }}台</span>
                            <span>30日クリック {{ number_format($row['clicks']) }}</span>
                            {{-- 諸元表のリンク。リンクを出すだけで中身は取りに行かない --}}
                            @if($row['maker_spec'])
                                <a href="{{ $row['maker_spec']['url'] }}" target="_blank" rel="noopener nofollow"
                                   class="font-bold text-primary-600 hover:underline dark:text-primary-400">
                                    {{ $row['maker_spec']['label'] }}
                                </a>
                            @endif
                            <a href="{{ $row['search_url'] }}" target="_blank" rel="noopener nofollow"
                               class="font-bold text-primary-600 hover:underline dark:text-primary-400">
                                メーカー公式の諸元表を探す
                            </a>
                        </div>
                    </div>

                    <div class="flex shrink-0 flex-wrap gap-2">
                        <x-filament::button size="sm" wire:click="startConfirm({{ $row['id'] }})">
                            このサイズで確認OK
                        </x-filament::button>
                        <x-filament::button size="sm" color="gray" wire:click="snooze({{ $row['id'] }})">
                            あとで
                        </x-filament::button>
                        <x-filament::button size="sm" color="danger" wire:click="startExclude({{ $row['id'] }})">
                            対象外
                        </x-filament::button>
                    </div>
                </div>

                {{--
                    確認フォーム（出典を2つ入れないと保存できない）。
                    ★ 出典欄は車種ごとに空で開く。前の車種の出典を持ち越さない
                      （見ていない出典が「確認済み」として残るのを防ぐ）。
                --}}
                @if($this->confirmingId === $row['id'])
                    <div wire:key="confirm-form-{{ $row['id'] }}"
                         class="mt-4 space-y-3 rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-800">
                        <p class="text-xs text-gray-500">
                            スペック表を見て、合っていればそのまま、違っていればサイズを直して保存してください。
                            元データ（スクレイプ元）は書き換えません。
                        </p>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <label class="flex items-center gap-2 text-sm">
                                <input type="checkbox" wire:model="useFront" class="rounded border-gray-300">
                                <span class="w-12 shrink-0">フロント</span>
                                <input type="text" wire:model="sizeFront" placeholder="90/100-18" autocomplete="off"
                                       class="w-full rounded-lg border-gray-300 font-mono text-sm dark:bg-gray-900">
                            </label>
                            <label class="flex items-center gap-2 text-sm">
                                <input type="checkbox" wire:model="useRear" class="rounded border-gray-300">
                                <span class="w-12 shrink-0">リア</span>
                                <input type="text" wire:model="sizeRear" placeholder="110/90-18" autocomplete="off"
                                       class="w-full rounded-lg border-gray-300 font-mono text-sm dark:bg-gray-900">
                            </label>
                        </div>

                        {{-- ★ autocomplete="off"：ブラウザが前の車種の出典を補完してこないように --}}
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="space-y-1">
                                <p class="text-xs font-bold text-gray-700 dark:text-gray-300">出典1（必須）</p>
                                <input type="text" wire:model="source1Name" placeholder="ヤマハ公式サイト 主要諸元 / 取扱説明書 p.12"
                                       autocomplete="off" data-1p-ignore data-lpignore="true"
                                       class="w-full rounded-lg border-gray-300 text-sm dark:bg-gray-900">
                                <input type="url" wire:model="source1Url" placeholder="https://…（あれば）"
                                       autocomplete="off" data-1p-ignore data-lpignore="true"
                                       class="w-full rounded-lg border-gray-300 text-sm dark:bg-gray-900">
                            </div>
                            <div class="space-y-1">
                                <p class="text-xs font-bold text-gray-700 dark:text-gray-300">出典2（必須）</p>
                                <input type="text" wire:model="source2Name" placeholder="サービスマニュアル p.3-5 など"
                                       autocomplete="off" data-1p-ignore data-lpignore="true"
                                       class="w-full rounded-lg border-gray-300 text-sm dark:bg-gray-900">
                                <input type="url" wire:model="source2Url" placeholder="https://…（あれば）"
                                       autocomplete="off" data-1p-ignore data-lpignore="true"
                                       class="w-full rounded-lg border-gray-300 text-sm dark:bg-gray-900">
                            </div>
                        </div>

                        <div class="flex flex-wrap gap-2">
                            <x-filament::button wire:click="confirm">
                                この内容で確認OK
                            </x-filament::button>
                            <x-filament::button color="gray" wire:click="cancelConfirm">
                                やめる
                            </x-filament::button>
                        </div>
                    </div>
                @endif

                {{-- 対象外の理由 --}}
                @if($this->excludingId === $row['id'])
                    <div class="mt-4 space-y-3 rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-800">
                        <p class="text-xs text-gray-600 dark:text-gray-300">年式違いが混ざっている等、確認できない理由を書いてください。</p>
                        <input type="text" wire:model="excludeReason" placeholder="例：年式で前後サイズが違い、1行にまとめられない"
                               class="w-full rounded-lg border-gray-300 text-sm dark:bg-gray-900">
                        <div class="flex gap-2">
                            <x-filament::button color="danger" wire:click="exclude">対象外にする</x-filament::button>
                            <x-filament::button color="gray" wire:click="cancelConfirm">やめる</x-filament::button>
                        </div>
                    </div>
                @endif
            </div>
        @empty
            <div class="rounded-xl border border-gray-200 bg-white p-8 text-center text-sm text-gray-500 dark:border-gray-700 dark:bg-gray-900">
                確認待ちの車種はありません。
            </div>
        @endforelse
    </div>
</x-filament-panels::page>
