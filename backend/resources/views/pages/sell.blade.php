<x-layout>
    <x-slot:title>バイク買取相場・一括査定シミュレーション | MotoHub</x-slot:title>
    <x-slot:metaDescription>あなたのバイク、今いくらで売れる？MotoHubの膨大な市場データから、愛車のリアルな買取相場を3秒で診断します。会員登録不要・無料。</x-slot:metaDescription>

    <x-slot:navigation>
        <x-navigation :showSearch="true" />
    </x-slot:navigation>

    <div class="bg-gray-50 min-h-screen pb-20">
        
        {{-- ヒーローエリア --}}
        <div class="relative bg-gray-900 overflow-hidden">
            <div class="absolute inset-0 opacity-40">
                <img src="https://images.unsplash.com/photo-1558981403-c5f9899a28bc?q=80&w=2070" class="w-full h-full object-cover">
            </div>
            <div class="absolute inset-0 bg-gradient-to-b from-gray-900/50 to-gray-900"></div>

            <div class="relative max-w-4xl mx-auto px-4 pt-20 pb-32 text-center text-white">
                {{-- 車種ページの買取CTA（?from=車種ID）から来たときは、その車種名を見出しに出す。
                     ★ 車種が特定できないときは従来の見出しに戻す（SellController 参照）。 --}}
                @php
                    $fromModel = $fromModel ?? null;
                    $fromModelName = $fromModel === null ? null : trim(
                        ($fromModel->manufacturer->name ?? '').' '.($fromModel->display_name ?: $fromModel->name)
                    );
                @endphp
                <h1 class="text-3xl sm:text-5xl font-black mb-6 leading-tight tracking-tight">
                    @if($fromModelName)
                        {{ $fromModelName }}の<br class="sm:hidden">買取相場を比べる
                    @else
                        あなたのバイク、<br class="sm:hidden">今いくらで売れる？
                    @endif
                </h1>
                <p class="text-gray-300 font-bold text-sm sm:text-base mb-10">
                    国内最大級のデータを持つMotoHubが、<br>
                    現在の市場価格から<span class="text-yellow-400">「リアルな買取相場」</span>を算出します。
                </p>

                {{-- 査定フォーム --}}
                <div class="bg-white rounded-3xl p-6 sm:p-10 shadow-2xl max-w-2xl mx-auto text-left transform translate-y-10"
                     x-data="sellForm()" x-cloak>
                    <form id="sell-form" @submit.prevent="calculate">
                        @csrf
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-6 mb-6">

                            {{-- メーカー選択 --}}
                            <div class="relative" @click.outside="makerOpen = false">
                                <label class="block text-xs font-bold text-gray-500 mb-2">メーカー</label>
                                <div class="relative">
                                    <input type="text"
                                           x-model="makerSearch"
                                           @focus="makerOpen = true; $event.target.select()"
                                           @keydown.arrow-down.prevent="makerHighlight = Math.min(makerHighlight + 1, filteredMakers.length - 1)"
                                           @keydown.arrow-up.prevent="makerHighlight = Math.max(makerHighlight - 1, 0)"
                                           @keydown.enter.prevent="if(filteredMakers.length > 0) selectMaker(filteredMakers[makerHighlight])"
                                           @keydown.escape="makerOpen = false"
                                           placeholder="メーカーを検索（例: ヤマハ）"
                                           autocomplete="off"
                                           class="w-full bg-gray-50 border border-gray-200 text-gray-900 text-sm font-bold rounded-xl focus:ring-blue-500 focus:border-blue-500 block p-3.5 pr-10">
                                    <i data-lucide="chevron-down" class="absolute right-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 pointer-events-none transition-transform" :class="makerOpen && 'rotate-180'"></i>
                                </div>
                                <ul x-show="makerOpen && filteredMakers.length > 0"
                                    x-transition.opacity
                                    class="absolute z-50 w-full mt-1 bg-white border border-gray-200 shadow-lg rounded-xl max-h-60 overflow-y-auto">
                                    <template x-for="(m, idx) in filteredMakers" :key="m.id">
                                        <li @click="selectMaker(m)"
                                            @mouseenter="makerHighlight = idx"
                                            class="py-3 px-4 text-sm font-bold cursor-pointer flex items-center justify-between transition-colors"
                                            :class="idx === makerHighlight ? 'bg-blue-50 text-blue-700' : 'text-gray-700 hover:bg-gray-50'">
                                            <span x-text="m.name"></span>
                                            <i data-lucide="check" class="w-4 h-4 text-blue-500" x-show="selectedMakerId === m.id" x-cloak></i>
                                        </li>
                                    </template>
                                </ul>
                                <p x-show="makerOpen && makerSearch && filteredMakers.length === 0" class="absolute z-50 w-full mt-1 bg-white border border-gray-200 shadow-lg rounded-xl py-3 px-4 text-sm text-gray-400">
                                    該当するメーカーがありません
                                </p>
                            </div>

                            {{-- 車種選択 --}}
                            <div class="relative" @click.outside="modelOpen = false">
                                <label class="block text-xs font-bold text-gray-500 mb-2">車種</label>
                                <div class="relative">
                                    <input type="text"
                                           x-model="modelSearch"
                                           @focus="if(selectedMakerId) { modelOpen = true; $event.target.select() }"
                                           @keydown.arrow-down.prevent="modelHighlight = Math.min(modelHighlight + 1, filteredModels.length - 1)"
                                           @keydown.arrow-up.prevent="modelHighlight = Math.max(modelHighlight - 1, 0)"
                                           @keydown.enter.prevent="if(filteredModels.length > 0) selectModel(filteredModels[modelHighlight])"
                                           @keydown.escape="modelOpen = false"
                                           :disabled="!selectedMakerId"
                                           :placeholder="selectedMakerId ? '車種を検索（例: レブル）' : 'メーカーを選択してください'"
                                           autocomplete="off"
                                           class="w-full bg-gray-50 border border-gray-200 text-sm font-bold rounded-xl focus:ring-blue-500 focus:border-blue-500 block p-3.5 pr-10 disabled:opacity-50 disabled:cursor-not-allowed"
                                           :class="selectedMakerId ? 'text-gray-900' : 'text-gray-400'">
                                    <i data-lucide="chevron-down" class="absolute right-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 pointer-events-none transition-transform" :class="modelOpen && 'rotate-180'"></i>
                                </div>
                                <ul x-show="modelOpen && filteredModels.length > 0"
                                    x-transition.opacity
                                    class="absolute z-50 w-full mt-1 bg-white border border-gray-200 shadow-lg rounded-xl max-h-60 overflow-y-auto">
                                    <template x-for="(m, idx) in filteredModels" :key="m.id">
                                        <li @click="selectModel(m)"
                                            @mouseenter="modelHighlight = idx"
                                            class="py-3 px-4 text-sm font-bold cursor-pointer flex items-center justify-between transition-colors"
                                            :class="idx === modelHighlight ? 'bg-blue-50 text-blue-700' : 'text-gray-700 hover:bg-gray-50'">
                                            <span x-text="m.name"></span>
                                            <i data-lucide="check" class="w-4 h-4 text-blue-500" x-show="selectedModelId === m.id" x-cloak></i>
                                        </li>
                                    </template>
                                </ul>
                                <p x-show="modelOpen && modelSearch && filteredModels.length === 0" class="absolute z-50 w-full mt-1 bg-white border border-gray-200 shadow-lg rounded-xl py-3 px-4 text-sm text-gray-400">
                                    該当する車種がありません
                                </p>
                                <p x-show="loadingModels" class="absolute z-50 w-full mt-1 bg-white border border-gray-200 shadow-lg rounded-xl py-3 px-4 text-sm text-gray-400">
                                    読み込み中...
                                </p>
                            </div>
                        </div>

                        {{-- 年式・走行距離 --}}
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-6 mb-8">
                            <div>
                                <label class="block text-xs font-bold text-gray-500 mb-2">年式 <span class="text-gray-400 font-normal ml-1">(任意)</span></label>
                                <div class="relative">
                                    <select id="select-year" class="w-full bg-gray-50 border border-gray-200 text-gray-900 text-sm font-bold rounded-xl focus:ring-blue-500 focus:border-blue-500 block p-3.5 appearance-none">
                                        <option value="">不明</option>
                                        @for($y = date('Y'); $y >= 1980; $y--)
                                            <option value="{{ $y }}">{{ $y }}年</option>
                                        @endfor
                                    </select>
                                    <i data-lucide="chevron-down" class="absolute right-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 pointer-events-none"></i>
                                </div>
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-500 mb-2">走行距離 <span class="text-gray-400 font-normal ml-1">(任意)</span></label>
                                <div class="relative">
                                    <input type="number" id="input-mileage" min="0" max="999999" placeholder="例: 15000" class="w-full bg-gray-50 border border-gray-200 text-gray-900 text-sm font-bold rounded-xl focus:ring-blue-500 focus:border-blue-500 block p-3.5">
                                    <span class="absolute right-3.5 top-1/2 -translate-y-1/2 text-xs font-bold text-gray-400 pointer-events-none">km</span>
                                </div>
                            </div>
                        </div>

                        <button type="submit" :disabled="!selectedModelId || calculating" class="w-full bg-blue-600 hover:bg-blue-500 disabled:bg-gray-300 text-white font-black text-lg py-4 rounded-xl shadow-lg shadow-blue-500/30 disabled:shadow-none transition transform active:scale-95 flex items-center justify-center gap-2">
                            <template x-if="calculating">
                                <span class="flex items-center gap-2"><i data-lucide="loader-2" class="w-5 h-5 animate-spin"></i> 計算中...</span>
                            </template>
                            <template x-if="!calculating">
                                <span class="flex items-center gap-2">相場をチェックする <i data-lucide="calculator" class="w-5 h-5"></i></span>
                            </template>
                        </button>
                    </form>
                </div>
            </div>
        </div>

        {{-- 結果表示エリア --}}
        <div id="result-area" class="max-w-4xl mx-auto px-4 mt-24 hidden">
            <div class="bg-white rounded-3xl shadow-xl border border-blue-100 overflow-hidden">
                <div class="bg-blue-50 p-6 text-center border-b border-blue-100">
                    <p class="text-sm font-bold text-blue-600 mb-1" id="result-title">HONDA PCX (2020年式)</p>
                    <h2 class="text-xl font-black text-gray-900">買取相場シミュレーション結果</h2>
                </div>
                
                <div class="p-8 sm:p-12 text-center">
                    <p class="text-sm text-gray-500 font-bold mb-4">推定買取価格レンジ</p>
                    
                    <div class="flex items-end justify-center gap-2 mb-2">
                        <span class="text-4xl sm:text-6xl font-black text-gray-900 tracking-tighter" id="result-min">---</span>
                        <span class="text-xl font-bold text-gray-400 pb-2">〜</span>
                        <span class="text-4xl sm:text-6xl font-black text-red-600 tracking-tighter" id="result-max">---</span>
                        <span class="text-xl font-bold text-gray-400 pb-2">万円</span>
                    </div>

                    <p class="text-xs text-gray-400 mb-6">
                        <span id="result-basis-text">売却実績データから算出</span><br>
                        <span id="result-note" class="text-orange-500 hidden">※売却実績が少ないため、出品中の平均価格から推計しています</span>
                    </p>

                    {{-- 算出根拠 --}}
                    <div id="result-details" class="hidden mb-10">
                        <details class="text-left bg-gray-50 rounded-xl border border-gray-100 overflow-hidden">
                            <summary class="px-5 py-3 cursor-pointer text-xs font-bold text-gray-600 hover:bg-gray-100 transition-colors flex items-center gap-1">
                                <i data-lucide="info" class="w-3.5 h-3.5"></i>
                                算出根拠を見る
                            </summary>
                            <div class="px-5 py-4 text-xs text-gray-600 space-y-2 border-t border-gray-100">
                                <div class="flex justify-between">
                                    <span>売却データ件数</span>
                                    <span class="font-bold" id="detail-count">-</span>
                                </div>
                                <div class="flex justify-between" id="detail-avg-row">
                                    <span>平均売却価格</span>
                                    <span class="font-bold" id="detail-avg">-</span>
                                </div>
                                <div class="flex justify-between" id="detail-speed-row">
                                    <span>平均売却日数</span>
                                    <span class="font-bold" id="detail-speed">-</span>
                                </div>
                                <div class="flex justify-between" id="detail-mileage-row">
                                    <span>走行距離補正</span>
                                    <span class="font-bold" id="detail-mileage">-</span>
                                </div>
                                <div class="flex justify-between" id="detail-year-row">
                                    <span>年式補正</span>
                                    <span class="font-bold" id="detail-year">-</span>
                                </div>
                                <div class="flex justify-between pt-2 border-t border-gray-200">
                                    <span>データ信頼度</span>
                                    <span class="font-bold" id="detail-confidence">-</span>
                                </div>
                            </div>
                        </details>
                    </div>

                    {{-- ★ 買取サービスへの導線は、下の1つの枠（#buyback-services）にまとめた。
                         ここは「比べる」リンクだけにする（2026-12-07）。 --}}
                    <div class="max-w-2xl mx-auto">
                        <a href="#buyback-services"
                           class="inline-flex min-h-[48px] items-center justify-center gap-2 rounded-xl bg-blue-600 px-6 text-sm font-black text-white transition-colors hover:bg-blue-500">
                            この金額で売るなら、買取査定サービスを比べる
                            <i data-lucide="arrow-down" class="w-4 h-4"></i>
                        </a>
                    </div>
                </div>
                
                <div class="bg-gray-50 p-4 text-center border-t border-gray-100">
                    <p class="text-[10px] text-gray-400 leading-relaxed">
                        ※この試算結果はMotoHub独自の市場データに基づく推計値です。<br>
                        実際の買取価格は、車両の状態（キズ・サビ・消耗品の劣化など）や時期、地域により変動します。<br>
                        正確な金額を知りたい場合は、下の買取サービスにて実車査定をご依頼ください。
                    </p>
                </div>
            </div>
        </div>

        {{-- 買取の提携サービス。本体の買取はここに1枠でまとめて出す（2026-12-07 に統一）。
             ★ 並び順・文言・上位/一覧の振り分け（tier）は config/buyback.php。URLが無いサービスは出ない。
             ★ 結果カードの中の「買取査定サービスを比べる」からここへ飛ぶ（#buyback-services）。 --}}
        @include('pages.partials.buyback_services')

        {{-- ウェア・用品の宅配買取（本体とは別枠・小さく）。config/buyback.php の 'wear'。 --}}
        @include('pages.partials.wear_buyback')

    </div>

    {{-- メーカーデータ + JS読み込み --}}
    <script>
        window.__sellMakers = @json($manufacturers->map(fn ($m) => ['id' => $m->id, 'name' => $m->name]));
        {{-- 車種ページの買取CTA（/sell?from=車種ID）から来たときの初期値。
             ★ 壊れた from（存在しないID・数字以外）では $fromModel が null なので、
               この変数ごと出さない＝今までと同じ空のフォームになる（SellController 参照）。
             ★ 表示する名前は、車種の一覧API（models-light）が返す表記に合わせる。
               ここで渡す名前は、一覧に見つからなかったときの控え。 --}}
        @if($fromModel !== null && $fromModel->manufacturer !== null)
        {{-- ★ 配列は下のブロックで組んでから1行で渡すこと。
               複数行で配列をそのまま渡すと、ディレクティブの解析で「Unclosed '['」になる。
             ★ このコメントにディレクティブ名（アットマーク付き）を書かないこと。
               コメントより先に展開されて、同じように壊れる。 --}}
        @php
            $sellPrefill = [
                'makerId' => $fromModel->manufacturer->id,
                'makerName' => $fromModel->manufacturer->name,
                'modelId' => $fromModel->id,
                'modelName' => $fromModel->display_name ?: $fromModel->name,
            ];
        @endphp
        window.__sellPrefill = @json($sellPrefill);
        @endif
    </script>
    <script src="{{ asset('js/pages/sell.js') }}?v={{ asset_buster(public_path('js/pages/sell.js')) }}"></script>
</x-layout>