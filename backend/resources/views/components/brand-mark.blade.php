{{--
    MotoHub のブランドマーク（タイヤ）。public/favicon.svg と同じ形：
    角丸の四角＋円＋スポーク（X）＋ハブ。

    ★ favicon.svg 自体は触っていない。違いは地の色だけで、
      favicon は #111827、こちらは新UIのアクセント（Tailwind の accent = #F26A1B）。
      地と中央ハブの穴は currentColor なので、色はクラス（既定 text-accent）で決まる。
    ★ 形の比率は favicon と同じ：viewBox 512 / 角丸 rx=112 / 線幅 40。

    サイズは呼び出し側で指定する（既定を持たせると h-* が二重に当たるため）：
      <x-brand-mark class="h-7 w-7" />
      <x-brand-mark class="h-[26px] w-[26px] md:h-[30px] md:w-[30px]" />

    使っている場所：components/navigation.blade.php（ヘッダー）、components/footer.blade.php
--}}
<svg {{ $attributes->class(['text-accent']) }}
     viewBox="0 0 512 512" fill="none" xmlns="http://www.w3.org/2000/svg"
     aria-hidden="true" focusable="false">
    <rect width="512" height="512" rx="112" fill="currentColor"></rect>
    <circle cx="256" cy="256" r="160" stroke="#fff" stroke-width="40"></circle>
    <path d="M142.843 142.843L369.157 369.157" stroke="#fff" stroke-width="40" stroke-linecap="round"></path>
    <path d="M369.157 142.843L142.843 369.157" stroke="#fff" stroke-width="40" stroke-linecap="round"></path>
    <circle cx="256" cy="256" r="40" fill="#fff"></circle>
    <circle cx="256" cy="256" r="20" fill="currentColor"></circle>
</svg>
