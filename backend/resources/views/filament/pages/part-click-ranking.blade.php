{{--
    部品クリックのランキング。
    「適合なし」＝ 適合データを持てる部品なのに、まだ確認済みが無い行。
    ここが確認待ちリストで先に確認すると効く場所。
--}}
<x-filament-panels::page>
    <div class="grid gap-6 lg:grid-cols-2">
        @foreach([['直近7日', $this->week], ['直近30日', $this->month]] as [$title, $rows])
            <div class="rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900">
                <h2 class="border-b border-gray-200 px-4 py-3 font-bold text-gray-950 dark:border-gray-700 dark:text-white">
                    {{ $title }}
                </h2>

                @if(count($rows) === 0)
                    <p class="px-4 py-8 text-center text-sm text-gray-500">まだクリックの記録がありません。</p>
                @else
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 text-left text-xs text-gray-500 dark:border-gray-700">
                                <th class="px-4 py-2 font-bold">車種</th>
                                <th class="px-4 py-2 font-bold">部品</th>
                                <th class="px-4 py-2 text-right font-bold">クリック</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($rows as $row)
                                {{--
                                    ★ 色は Filament のCSSにあるものだけ使う。
                                      bg-warning-* / bg-danger-* は（色の変数が fi-color-* の要素にしか
                                      入らないので）管理画面では効かない。目立たせるのはバッジに任せる。
                                --}}
                                <tr @class([
                                    'border-b border-gray-100 last:border-b-0 dark:border-gray-800',
                                    'bg-gray-50 dark:bg-gray-800' => $row['fitment_possible'] && ! $row['has_fitment'],
                                ])>
                                    <td class="px-4 py-2">
                                        @if($row['url'])
                                            <a href="{{ $row['url'] }}" target="_blank" rel="noopener"
                                               class="hover:underline">{{ $row['model'] }}</a>
                                        @else
                                            {{ $row['model'] }}
                                        @endif
                                    </td>
                                    <td class="px-4 py-2">
                                        <span class="inline-flex items-center gap-2">
                                            {{ $row['part'] }}
                                            @if($row['fitment_possible'] && ! $row['has_fitment'])
                                                <x-filament::badge color="warning" size="sm">適合なし</x-filament::badge>
                                            @endif
                                        </span>
                                    </td>
                                    <td class="px-4 py-2 text-right font-bold">{{ number_format($row['clicks']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        @endforeach
    </div>

    <p class="mt-4 text-xs text-gray-500">
        記録しているのは「車種・部位・部品・モール・並び順・日時」だけです（IPやユーザーIDは保存していません）。
        90日より古い記録は日次でまとめ（part_click_daily）に寄せています。
    </p>
</x-filament-panels::page>
