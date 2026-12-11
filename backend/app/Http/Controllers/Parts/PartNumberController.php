<?php

declare(strict_types=1);

namespace App\Http\Controllers\Parts;

use App\Http\Controllers\Controller;
use App\Services\Parts\PartNumberPageService;
use App\Support\PartNumber;
use App\Support\PartStructuredData;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * 品番ページ（/parts/number/{品番}）。
 *
 * ★ 中身はDBだけで作る（モールAPIは叩かない）。価格の最新値を見たい人は
 *   /parts/compare へのボタンで送る（あちらは robots.txt で Disallow のまま）。
 * ★ 中身が何も無い品番は404（薄いページを作らない）。
 * ★ index にするのは config/part_number_page.php の条件を満たすページだけ。
 */
final class PartNumberController extends Controller
{
    public function __construct(private readonly PartNumberPageService $service) {}

    public function show(string $code): View|RedirectResponse
    {
        $page = $this->service->page($code);

        if ($page === null) {
            abort(404);
        }

        $canonical = route('parts.number', ['code' => $page['code']]);

        // 小文字・区切り無しのURLで来たら、正規の形へ301で寄せる（URLを1本にする）
        if ($page['code'] !== $code) {
            return redirect($canonical, 301);
        }

        $indexable = $this->service->indexable($page);

        return view('parts.number', [
            'page' => $page,
            'indexable' => $indexable,
            'canonical' => $canonical,
            // 構造化データ（JSON-LD）。組むのはここ（Blade の @php(...) は壊れやすい）
            'jsonLd' => PartStructuredData::forPage($page, $canonical, $indexable),
            'compareUrl' => route('parts.compare', PartNumber::compareParams($page['code'], ['ref' => 'part-number'])),
        ]);
    }
}
