{{-- /games/riders-tower ＝ 紹介ページ。ゲーム本体は /games/riders-tower/play（games.riders-tower ビュー）
     ★ 本体は <x-layout> を使わない独立HTMLなので、ヘッダー・フッターはこの紹介ページ側だけに付く --}}
<x-layout>
    <x-slot:title>バイク日本縦断 - 放置系バイクRPG | MotoHub</x-slot:title>
    <x-slot:metaDescription>{{ config('games.riders-tower.lead') }}ブラウザからそのまま遊べます。</x-slot:metaDescription>

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <x-game-intro game-key="riders-tower" />
</x-layout>
