{{-- /puzzle ＝ 紹介ページ。ゲーム本体は /puzzle/play（puzzle.index ビュー） --}}
<x-layout>
    <x-slot:title>バイク2048パズル | MotoHub</x-slot:title>
    <x-slot:metaDescription>{{ config('games.puzzle.lead') }}無料・登録不要でブラウザからそのまま遊べます。</x-slot:metaDescription>

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <x-game-intro game-key="puzzle" />
</x-layout>
