{{-- /warashibe ＝ 紹介ページ。ゲーム本体は /warashibe/play（warashibe.index ビュー） --}}
<x-layout>
    <x-slot:title>バイクわらしべ長者 - カブ50から始まる交換の旅 | MotoHub</x-slot:title>
    <x-slot:metaDescription>{{ config('games.warashibe.lead') }}無料・登録不要でブラウザからそのまま遊べます。</x-slot:metaDescription>
    <x-slot:ogImage>{{ asset(config('games.warashibe.og_image')) }}</x-slot:ogImage>

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <x-game-intro game-key="warashibe" />
</x-layout>
