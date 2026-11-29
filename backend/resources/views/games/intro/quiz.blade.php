{{-- /quiz ＝ 紹介ページ。ゲーム本体は /quiz/play（quiz.index ビュー） --}}
<x-layout>
    <x-slot:title>バイク4択クイズ - 中古価格・売れ筋・売却スピードを当てろ！ | MotoHub</x-slot:title>
    <x-slot:metaDescription>{{ config('games.quiz.lead') }}無料・登録不要でブラウザからそのまま遊べます。</x-slot:metaDescription>

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <x-game-intro game-key="quiz" />
</x-layout>
