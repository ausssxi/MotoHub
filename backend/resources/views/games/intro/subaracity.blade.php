{{-- /games/subaracity ＝ 紹介ページ。ゲーム本体は /games/subaracity/play（games.subaracity ビュー） --}}
<x-layout>
    <x-slot:title>バイクガレージパズル | MotoHub</x-slot:title>
    <x-slot:metaDescription>{{ config('games.subaracity.lead') }}無料・登録不要でブラウザからそのまま遊べます。</x-slot:metaDescription>
    <x-slot:ogImage>{{ asset(config('games.subaracity.og_image')) }}</x-slot:ogImage>

    <x-slot:navigation>
        <x-navigation />
    </x-slot:navigation>

    <x-game-intro game-key="subaracity" />
</x-layout>
