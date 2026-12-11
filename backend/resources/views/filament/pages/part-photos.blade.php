{{--
    品番の写真をまとめてアップロードする画面。
    ★ 紐付けはファイル名（59100-35820.jpg / 59100-35820_2.jpg）。
    ★ 色は Filament 同梱CSSにあるものだけ使う（bg-warning-* 等は効かない）。
--}}
<x-filament-panels::page>
    <div class="space-y-4">

        {{-- アップロード --}}
        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
            <h2 class="text-sm font-bold text-gray-950 dark:text-white">写真を選ぶ</h2>
            <p class="mt-1 text-xs leading-relaxed text-gray-500">
                ファイル名を品番にしてください（例：<span class="font-mono">59100-35820.jpg</span>、2枚目以降は
                <span class="font-mono">59100-35820_2.jpg</span>）。品番として読めないファイルは保存しません。
                保存するときに WebP へ変換し、長辺1200pxにそろえます。元のファイルは保存しません。
            </p>

            {{-- 品番ごとの情報。品番からメーカーは決められない（5桁-5桁はスズキ・ヤマハ・
                 カワサキが同じ形を使う）ので、ここで手で入れる。空でもよい --}}
            <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-4">
                <label class="text-xs text-gray-500">
                    メーカー（任意）
                    <input type="text" wire:model="maker" list="part-photo-makers" placeholder="スズキ"
                           class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                    <datalist id="part-photo-makers">
                        @foreach($this->makerOptions as $option)
                            <option value="{{ $option }}"></option>
                        @endforeach
                    </datalist>
                </label>
                <label class="text-xs text-gray-500">
                    部品名（任意）
                    <input type="text" wire:model="partName" placeholder="キャリパーシールセット"
                           class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                </label>
                <label class="text-xs text-gray-500">
                    説明（任意）
                    <input type="text" wire:model="note" placeholder="実物を確認して撮影。前後共通"
                           class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                </label>
                <label class="text-xs text-gray-500">
                    分類（任意・空なら品番から判定）
                    <select wire:model="category"
                            class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                        <option value="">（品番から判定）</option>
                        @foreach($this->categoryOptions as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>

            <div class="mt-3 flex flex-wrap items-center gap-3">
                <input type="file" multiple wire:model="uploads" accept="image/*"
                       class="text-sm text-gray-700 dark:text-gray-300">

                <x-filament::button wire:click="save" wire:loading.attr="disabled" wire:target="uploads,save">
                    保存する
                </x-filament::button>

                <span wire:loading wire:target="uploads" class="text-xs text-gray-500">読み込んでいます…</span>
                <span wire:loading wire:target="save" class="text-xs text-gray-500">変換して保存しています…</span>
            </div>

            @error('uploads.*')
                <p class="mt-2 text-xs text-danger-600">{{ $message }}</p>
            @enderror
        </div>

        {{-- 直前の結果 --}}
        @if(count($this->results) > 0)
            <div class="rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900">
                <h2 class="border-b border-gray-200 px-4 py-3 text-sm font-bold text-gray-950 dark:border-gray-700 dark:text-white">
                    直前のアップロード
                </h2>
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-xs text-gray-500 dark:border-gray-700">
                            <th class="px-4 py-2">ファイル名</th>
                            <th class="px-4 py-2">品番</th>
                            <th class="px-4 py-2">結果</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($this->results as $result)
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="px-4 py-2 font-mono text-xs text-gray-700 dark:text-gray-300">{{ $result['name'] }}</td>
                                <td class="px-4 py-2 font-mono text-gray-950 dark:text-white">
                                    @if($result['page_url'])
                                        <a href="{{ $result['page_url'] }}" target="_blank" class="text-primary-600 hover:underline">{{ $result['code'] }}</a>
                                    @else
                                        {{ $result['code'] ?: '-' }}
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-xs">
                                    @if($result['ok'])
                                        <span class="font-bold text-gray-950 dark:text-white">保存しました</span>
                                        @unless($result['page_url'])
                                            <span class="text-gray-500">（品番ページはまだ中身がありません。データが増えたら出ます）</span>
                                        @endunless
                                    @else
                                        <span class="text-danger-600">保存していません：{{ $result['reason'] }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        {{-- 写真が無い品番の情報を入れる（分類の上書きは写真なしでも要る） --}}
        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
            <h2 class="text-sm font-bold text-gray-950 dark:text-white">品番を指定して情報を入れる</h2>
            <p class="mt-1 text-xs text-gray-500">
                写真が無い品番にも、メーカー・部品名・説明・分類を入れられます。
            </p>
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <input type="text" wire:model="editTarget" placeholder="59100-35820"
                       class="w-full max-w-xs rounded-lg border-gray-300 font-mono text-sm dark:border-gray-700 dark:bg-gray-900">
                <x-filament::button wire:click="editByCode" color="gray">この品番を開く</x-filament::button>
            </div>
        </div>

        {{-- 品番の情報をあとから直す（一覧の「情報を直す」で開く） --}}
        @if($this->editCode !== '')
            <div class="rounded-xl border border-primary-300 bg-white p-4 dark:border-primary-700 dark:bg-gray-900">
                <h2 class="text-sm font-bold text-gray-950 dark:text-white">
                    品番の情報を直す
                    <span class="ml-2 font-mono text-xs text-gray-500">{{ $this->editDisplayCode ?: $this->editCode }}</span>
                </h2>
                <p class="mt-1 text-xs text-gray-500">
                    この品番の情報として1行で保存します（写真が無くても入れられます）。空にすると消えます。
                    品番ページの見出し・分類は最長30分で入れ替わります（キャッシュ）。
                </p>

                <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-4">
                    <label class="text-xs text-gray-500">
                        メーカー
                        <input type="text" wire:model="editMaker" list="part-photo-makers"
                               class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                    </label>
                    <label class="text-xs text-gray-500">
                        部品名
                        <input type="text" wire:model="editPartName"
                               class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                    </label>
                    <label class="text-xs text-gray-500">
                        説明
                        <input type="text" wire:model="editNote"
                               class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                    </label>
                    <label class="text-xs text-gray-500">
                        分類（空なら品番から判定）
                        <select wire:model="editCategory"
                                class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                            <option value="">（品番から判定）</option>
                            @foreach($this->categoryOptions as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>

                <div class="mt-3 flex items-center gap-3">
                    <x-filament::button wire:click="saveInfo">この品番に保存する</x-filament::button>
                    <button type="button" wire:click="cancelEdit" class="text-xs text-gray-500 hover:underline">やめる</button>
                </div>

                {{-- 一緒に交換する部品（手入力だけ・双方向）。
                     ★ 自動推定はしない。入れた組は両方の品番ページに出る --}}
                <div class="mt-5 border-t border-gray-200 pt-4 dark:border-gray-700">
                    <h3 class="text-sm font-bold text-gray-950 dark:text-white">一緒に交換する部品</h3>
                    <p class="mt-1 text-xs text-gray-500">
                        品番どうしを紐付けます（例：キャブOHなら ダイヤフラム＋フロートバルブ＋ガスケット）。
                        紐付けは<strong>双方向</strong>で、両方の品番ページに出ます。
                        品番ページを開けない品番は、開けるようになるまで画面には出ません。
                    </p>

                    @if(count($this->companions) > 0)
                        <ul class="mt-3 space-y-1.5">
                            @foreach($this->companions as $companion)
                                <li class="flex flex-wrap items-center gap-2 text-sm">
                                    @if($companion['page_url'])
                                        <a href="{{ $companion['page_url'] }}" target="_blank"
                                           class="font-mono font-bold text-primary-600 hover:underline">{{ $companion['code'] }}</a>
                                    @else
                                        <span class="font-mono font-bold text-gray-950 dark:text-white">{{ $companion['code'] }}</span>
                                        <span class="text-[11px] text-gray-400">（品番ページはまだ中身がありません）</span>
                                    @endif

                                    @if($companion['note'])
                                        <span class="text-xs text-gray-600 dark:text-gray-300">{{ $companion['note'] }}</span>
                                    @endif

                                    <button type="button" wire:click="removeCompanion({{ $companion['id'] }})"
                                            wire:confirm="この紐付けを外します。よろしいですか？"
                                            class="text-[11px] text-danger-600 hover:underline">外す</button>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="mt-2 text-xs text-gray-400">まだ紐付けていません。</p>
                    @endif

                    <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <label class="text-xs text-gray-500">
                            紐付ける品番
                            <input type="text" wire:model="companionTarget" placeholder="16010-KEN-B11"
                                   class="mt-1 w-full rounded-lg border-gray-300 font-mono text-sm dark:border-gray-700 dark:bg-gray-900">
                        </label>
                        <label class="text-xs text-gray-500 sm:col-span-2">
                            理由・一言（任意）
                            <input type="text" wire:model="companionNote" placeholder="OH時に同時交換推奨"
                                   class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
                        </label>
                    </div>

                    <div class="mt-3">
                        <x-filament::button wire:click="addCompanion" color="gray">この品番と紐付ける</x-filament::button>
                    </div>
                </div>
            </div>
        @endif

        {{-- 保存済みの一覧 --}}
        <div class="rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 px-4 py-3 dark:border-gray-700">
                <h2 class="text-sm font-bold text-gray-950 dark:text-white">
                    保存済み {{ number_format($this->total) }} 枚
                </h2>
                <input type="search" wire:model.live.debounce.400ms="search" autocomplete="off"
                       placeholder="品番でしぼり込む"
                       class="w-full max-w-xs rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900">
            </div>

            @if(count($this->rows) === 0)
                <p class="px-4 py-6 text-sm text-gray-500">まだありません。</p>
            @else
                <ul class="grid grid-cols-2 gap-4 p-4 sm:grid-cols-3 lg:grid-cols-4">
                    @foreach($this->rows as $row)
                        <li class="rounded-lg border border-gray-200 p-2 dark:border-gray-700">
                            {{-- ★ object-fit は style で書く。Filament同梱CSSに object-contain が
                                 入っていないことがあり、class だけだと横に引き伸ばされる
                                 （2026-12-11 本番で発生） --}}
                            <a href="{{ $row['url'] }}" target="_blank">
                                <img src="{{ $row['thumb'] }}" alt="" loading="lazy"
                                     style="height:8rem;width:100%;object-fit:contain;background:#f3f4f6"
                                     class="rounded">
                            </a>
                            <p class="mt-2 font-mono text-xs font-bold text-gray-950 dark:text-white">{{ $row['code'] }}</p>
                            <p class="text-[11px] text-gray-500">{{ $row['size'] }} / {{ $row['kb'] }} / {{ $row['sort'] }}枚目</p>
                            @if($row['maker'] || $row['part_name'])
                                <p class="text-[11px] text-gray-600 dark:text-gray-300">{{ trim(($row['maker'] ?? '').' '.($row['part_name'] ?? '')) }}</p>
                            @else
                                <p class="text-[11px] text-gray-400">メーカー・部品名が未入力</p>
                            @endif
                            @if($row['category_label'] ?? null)
                                <p class="text-[11px] text-gray-500">分類: {{ $row['category_label'] }}</p>
                            @endif
                            <p class="truncate text-[11px] text-gray-400" title="{{ $row['original_name'] }}">{{ $row['original_name'] }}</p>
                            <div class="mt-1 flex items-center gap-3">
                                {{-- 品番ごとの情報をあとから直す（その品番の写真すべてに入る） --}}
                                <button type="button" wire:click="edit('{{ $row['code_normalized'] }}')"
                                        class="text-[11px] text-primary-600 hover:underline">情報を直す</button>
                                <button type="button" wire:click="remove({{ $row['id'] }})"
                                        wire:confirm="この写真を消します。よろしいですか？"
                                        class="text-[11px] text-danger-600 hover:underline">消す</button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</x-filament-panels::page>
