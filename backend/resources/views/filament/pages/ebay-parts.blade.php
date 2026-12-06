{{--
    eBay品番の一覧。自動で集めた品番で、適合データとは別物。
    ★ 色は Filament 同梱CSSにあるものだけ使う（bg-warning-* 等は効かない）。
--}}
<x-filament-panels::page>
    <div class="space-y-4">
        {{-- 件数と、最後の実行結果 --}}
        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
            <div class="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm">
                <span class="font-bold text-gray-950 dark:text-white">
                    品番 {{ number_format($this->summary['parts'] ?? 0) }} 件 ／
                    表示中 {{ number_format($this->summary['displayable'] ?? 0) }} 件
                </span>
                <span class="text-gray-500">車種 {{ number_format($this->summary['models'] ?? 0) }}</span>
                <span class="text-gray-500">非表示 {{ number_format($this->summary['hidden'] ?? 0) }}</span>
                <span class="text-xs text-gray-500">
                    表示されるのは「出品中かつ6時間以内に確認した出品」がある品番だけです。
                </span>
            </div>

            <div class="mt-3 flex flex-wrap items-center gap-3">
                <input type="search" wire:model.live.debounce.400ms="search" autocomplete="off"
                       placeholder="車種名・品番・ブランドでしぼり込む"
                       class="w-full max-w-md rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                    <input type="checkbox" wire:model.live="showHidden" class="rounded border-gray-300">
                    非表示も出す
                </label>
            </div>
        </div>

        {{-- 直近の実行結果（collect / refresh） --}}
        @if(count($this->runs) > 0)
            <div class="rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900">
                <h2 class="border-b border-gray-200 px-4 py-3 text-sm font-bold text-gray-950 dark:border-gray-700 dark:text-white">
                    直近の実行
                </h2>
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-xs text-gray-500 dark:border-gray-700">
                            <th class="px-4 py-2 font-bold">日時</th>
                            <th class="px-4 py-2 font-bold">種類</th>
                            <th class="px-4 py-2 text-right font-bold">車種</th>
                            <th class="px-4 py-2 text-right font-bold">新規品番</th>
                            <th class="px-4 py-2 text-right font-bold">終了した出品</th>
                            <th class="px-4 py-2 text-right font-bold">消えた品番</th>
                            <th class="px-4 py-2 text-right font-bold">API呼び出し</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($this->runs as $run)
                            <tr class="border-b border-gray-100 last:border-b-0 dark:border-gray-800">
                                <td class="px-4 py-2 text-xs text-gray-500">{{ $run['started_at'] }}</td>
                                <td class="px-4 py-2">
                                    {{ $run['kind'] }}
                                    @if($run['dry_run'])
                                        <x-filament::badge color="gray" size="sm">dry-run</x-filament::badge>
                                    @endif
                                    @if($run['note'])
                                        <span class="block text-xs text-gray-500">{{ $run['note'] }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-right">{{ number_format($run['models']) }}</td>
                                <td class="px-4 py-2 text-right">{{ number_format($run['new_parts']) }}</td>
                                <td class="px-4 py-2 text-right">{{ number_format($run['ended_sources']) }}</td>
                                <td class="px-4 py-2 text-right">{{ number_format($run['removed_parts']) }}</td>
                                <td class="px-4 py-2 text-right">{{ number_format($run['api_calls']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        {{-- 品番の一覧 --}}
        <div class="rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900">
            @if(count($this->rows) === 0)
                <p class="px-4 py-8 text-center text-sm text-gray-500">
                    品番がありません（parts:ebay-sync --collect --apply で集めます）。
                </p>
            @else
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-xs text-gray-500 dark:border-gray-700">
                            <th class="px-4 py-2 font-bold">車種</th>
                            <th class="px-4 py-2 font-bold">品番</th>
                            <th class="px-4 py-2 font-bold">ブランド</th>
                            <th class="px-4 py-2 text-right font-bold">出品数</th>
                            <th class="px-4 py-2 font-bold">最終確認</th>
                            <th class="px-4 py-2 font-bold">表示</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($this->rows as $row)
                            <tr wire:key="ebay-part-{{ $row['id'] }}" class="border-b border-gray-100 last:border-b-0 dark:border-gray-800">
                                <td class="px-4 py-2">
                                    @if($row['url'])
                                        <a href="{{ $row['url'] }}" target="_blank" rel="noopener" class="hover:underline">{{ $row['model'] }}</a>
                                    @else
                                        {{ $row['model'] }}
                                    @endif
                                </td>
                                <td class="px-4 py-2 font-mono font-bold text-gray-950 dark:text-white">{{ $row['mpn'] }}</td>
                                <td class="px-4 py-2">
                                    {{ $row['brand'] ?? '-' }}
                                    @if($row['category'] === 'genuine')
                                        <x-filament::badge color="success" size="sm">純正</x-filament::badge>
                                    @elseif($row['category'] === 'genuine_format')
                                        <x-filament::badge color="warning" size="sm">純正品番（ブランド不明）</x-filament::badge>
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-right">
                                    {{ number_format($row['live_count']) }}
                                    @if($row['fresh_count'] === 0)
                                        <span class="block text-xs text-gray-500">6時間超で非表示</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-xs text-gray-500">{{ $row['last_seen_at'] ?? '-' }}</td>
                                <td class="px-4 py-2">
                                    <x-filament::button size="sm" :color="$row['is_hidden'] ? 'gray' : 'danger'"
                                                        wire:click="toggleHidden({{ $row['id'] }})">
                                        {{ $row['is_hidden'] ? '表示に戻す' : '非表示にする' }}
                                    </x-filament::button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        <p class="text-xs text-gray-500">
            eBayの出品から自動で集めた品番です（適合は未確認）。出品が終わると自動で消えます。
            価格は出品の表示用で、平均・相場は出していません。出品者情報は保存していません。
        </p>
    </div>
</x-filament-panels::page>
