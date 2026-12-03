<?php

declare(strict_types=1);

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\BikeModel;
use App\Models\BlogPost;
use App\Support\Store;
use Illuminate\Contracts\View\View;

/**
 * ストア（/store）。MotoHubで作業した部品を紹介し、ヤフオク／メルカリの出品ページへ案内する。
 *
 * ★ 決済・カート・在庫管理は持たない。購入は各モールで行う。
 * ★ モールの価格・在庫をAPIやスクレイピングで取りに行かない。出すのは config/store.php の文字列だけ。
 */
final class StoreController extends Controller
{
    public function index(): View
    {
        return view('store.index', [
            'items' => Store::forIndex(),
            'hasOnSale' => Store::onSale()->isNotEmpty(),
        ]);
    }

    public function show(string $slug): View
    {
        $item = Store::find($slug);
        abort_if($item === null, 404);

        return view('store.show', [
            'item' => $item,
            'posts' => $this->worklogPosts($item['blog_slugs']),
            'bikeModel' => $this->bikeModel($item['bike_model_slug']),
        ]);
    }

    /**
     * 「この部品の作業記録」。公開記事だけを、configに書いた順で返す。
     *
     * @param  array<int, string>  $slugs
     * @return \Illuminate\Support\Collection<int, BlogPost>
     */
    private function worklogPosts(array $slugs)
    {
        if ($slugs === []) {
            return collect();
        }

        $posts = BlogPost::published()
            ->whereIn('slug', $slugs)
            ->get()
            ->keyBy('slug');

        return collect($slugs)
            ->map(fn (string $slug) => $posts->get($slug))
            ->filter()
            ->values();
    }

    /** 車種ページへのリンク用。slug が無い／車種が見つからないときは null。 */
    private function bikeModel(?string $slug): ?BikeModel
    {
        if ($slug === null || $slug === '') {
            return null;
        }

        return BikeModel::with('manufacturer')->where('slug', $slug)->first();
    }
}
