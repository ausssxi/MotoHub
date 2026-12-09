<?php

use App\Http\Controllers\Api\AiSearchController;
use App\Http\Controllers\Api\BikeApiController;
// コントローラーの読み込み
use App\Http\Controllers\Api\PoiApiController;
use App\Http\Controllers\Api\RoadsideStationApiController;
use App\Http\Controllers\Ar\ArController;
use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\Auth\LineAuthController;
use App\Http\Controllers\Bike\BargainsController; // Breeze用
// 統計情報API
use App\Http\Controllers\Bike\BargainsOgpController; // 買取査定LP
use App\Http\Controllers\Bike\BikeController; // 愛車ログ機能
use App\Http\Controllers\Bike\BikeIdentifierController; // 公開ガレージ
use App\Http\Controllers\Bike\CategoryLandingController;
use App\Http\Controllers\Bike\DiscontinuedController;
use App\Http\Controllers\Bike\NewArrivalsController;
use App\Http\Controllers\Bike\NewArrivalsOgpController;
use App\Http\Controllers\Bike\OverseasBikeController;
use App\Http\Controllers\Bike\PriceDropsController;
use App\Http\Controllers\Bike\PriceDropsOgpController;
use App\Http\Controllers\Bike\ReviewOgpController;
use App\Http\Controllers\Bike\TrendController;
use App\Http\Controllers\DealOgpController;
use App\Http\Controllers\Feature\FeatureController;
use App\Http\Controllers\License\LicenseController;
use App\Http\Controllers\License\LicenseSchoolController;
use App\Http\Controllers\MyBike\GarageOgpController;
use App\Http\Controllers\MyBike\GaragePublicController;
use App\Http\Controllers\MyBike\MyBikeController;
use App\Http\Controllers\MyBike\RiderProfileController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\Page\SellController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\Parking\ParkingAreaController;
use App\Http\Controllers\Parking\ParkingController;
use App\Http\Controllers\Parking\StationParkingController;
use App\Http\Controllers\Parts\PartsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RankingController;
use App\Http\Controllers\RidersMapController;
use App\Http\Controllers\Shindan\ShindanController;
use App\Http\Controllers\Shop\ShopAreaController;
use App\Http\Controllers\Shop\ShopController;
use App\Http\Controllers\Trouble\TroubleController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * MotoHub Route Definitions
 * ==========================================
 * リダイレクト設定 (SEO評価引き継ぎ用)
 * ==========================================
 */

// 1. 車種一覧ページ
Route::redirect('/models', '/bikes/models', 301);

// 2. 検索ページ
Route::get('/search', function (Request $request) {
    return redirect()->route('bikes.search', $request->all(), 301);
});

// 3. サジェスト機能
Route::get('/suggest', function (Request $request) {
    return redirect()->route('bikes.suggest', $request->all(), 301);
});

/**
 * ==========================================
 * メインルート設定 (MotoHub)
 * ==========================================
 */

// トップページ
Route::get('/', [BikeController::class, 'index'])->name('bikes.index');

// sort パラメータ付き /bikes リダイレクト
Route::get('/bikes', function (Request $request) {
    $sort = $request->query('sort');
    if ($sort === 'newest' || $sort === 'new' || $sort === 'latest') {
        return redirect()->route('bikes.new_arrivals', [], 301);
    }
    if ($sort === 'bargain_desc') {
        return redirect()->route('bikes.price_drops', [], 301);
    }

    return redirect()->route('bikes.search', $request->except('sort'), 301);
});

// '/bikes' グループ (検索・一覧・詳細)
Route::prefix('bikes')->name('bikes.')->controller(BikeController::class)->group(function () {
    Route::get('/search', 'search')->name('search');    // /bikes/search
    Route::get('/models', 'models')->name('models');    // /bikes/models
    Route::get('/models/{manufacturer}/bikes', 'modelsApi')->name('models.api'); // Ajax
    Route::get('/suggest', 'suggest')->name('suggest'); // /bikes/suggest
    Route::get('/prefectures', 'prefectures')->name('prefectures');

    // 車種判定AI
    Route::get('/identify', [BikeIdentifierController::class, 'index'])->name('identify');
    Route::post('/identify', [BikeIdentifierController::class, 'identify'])->name('identify.post');

    // 新着入荷OGP画像
    Route::get('/new-arrivals/ogp.png', [NewArrivalsOgpController::class, 'show'])
        ->name('new_arrivals_ogp');

    // 新着入荷ページ
    Route::get('/new-arrivals/{date?}', [NewArrivalsController::class, 'index'])
        ->where('date', '\d{4}-\d{2}-\d{2}')
        ->name('new_arrivals');

    // 値下げOGP画像
    Route::get('/price-drops/ogp.png', [PriceDropsOgpController::class, 'show'])
        ->name('price_drops_ogp');

    // 値下げページ
    Route::get('/price-drops/{date?}', [PriceDropsController::class, 'index'])
        ->where('date', '\d{4}-\d{2}-\d{2}')
        ->name('price_drops');

    // お買い得OGP画像
    Route::get('/bargains/ogp.png', [BargainsOgpController::class, 'show'])
        ->name('bargains_ogp');

    // お買い得ページ
    Route::get('/bargains', [BargainsController::class, 'index'])
        ->name('bargains');

    // 絶版バイク一覧
    Route::get('/discontinued', [DiscontinuedController::class, 'index'])
        ->name('discontinued');

    // SEO着地ページ（市区町村レベル — セグメント数が多いので先に定義）
    Route::get('/area/{prefecture}/{city}/{slug}', 'cityLanding')->name('city_landing');

    // 4+セグメントcatch-all（GSC 404リダイレクト）
    Route::get('/area/{prefecture}/{extra}', function (string $prefecture, string $extra) {
        $firstSegment = explode('/', $extra)[0];
        $seoService = app(\App\Services\Bike\SeoLandingService::class);
        $pageInfo = $seoService->resolvePageInfo($prefecture, $firstSegment);
        if (! empty($pageInfo)) {
            return redirect("/bikes/area/{$prefecture}/{$firstSegment}", 301);
        }

        return redirect("/bikes/area/{$prefecture}", 301);
    })->where('extra', '.+/.+');

    // SEO着地ページ（都道府県レベル）
    Route::get('/area/{prefecture}/{slug}', 'landing')->name('landing');

    // 都道府県エリアインデックス
    Route::get('/area/{prefecture}', 'areaIndex')->name('area_index');

    // カタログページ（地域なしプログラマティックSEO）
    Route::get('/catalog/{slug}', 'catalog')->name('catalog');

    // 車種比較ハブ（200ペアの索引ページ）。静的パスを {slug} より先に登録。
    Route::get('/compare', 'modelCompareHub')->name('model_compare_hub');

    // 車種比較ページ（SEOプログラマティック）
    Route::get('/compare/{slug}', 'modelCompare')->name('model_compare');

    // 地域差・独立ページ（SEO）。静的indexを {slug} より先に登録。
    Route::get('/region-price', 'regionPriceIndex')->name('region_price_index');
    Route::get('/region-price/{slug}', 'regionPrice')->name('region_price');

    // レビュー一覧ハブ（車種軸）
    Route::get('/reviews', 'reviewsIndex')->name('reviews_index');

    // seo_urlフォールバック: メーカーslugがないモデルの /bikes/model/{id} を処理
    Route::get('/model/{id}', function ($id) {
        $model = \App\Models\BikeModel::with('manufacturer')->findOrFail($id);
        if ($model->merged_into_id) {
            return redirect($model->canonicalModel()->seo_url, 301);
        }
        $mfrSlug = $model->manufacturer?->slug;
        $modelSlug = $model->slug;

        if ($mfrSlug && $modelSlug) {
            return redirect("/bikes/{$mfrSlug}/{$modelSlug}", 301);
        }
        if ($mfrSlug) {
            return redirect("/bikes/{$mfrSlug}/{$id}", 301);
        }
        $controller = app(\App\Http\Controllers\Bike\BikeController::class);
        $priceStats = app(\App\Services\Bike\PriceStatsService::class);

        return $controller->modelDetail($id, $priceStats);
    })->where('id', '[0-9]+')->name('model_detail.fallback');

    // トレンド・ランキング
    Route::get('/trends', [TrendController::class, 'index'])->name('trends');

    // 輸入バイクLP
    Route::get('/overseas', [OverseasBikeController::class, 'index'])->name('overseas');
    Route::get('/overseas/{makerSlug}', [OverseasBikeController::class, 'maker'])
        ->where('makerSlug', '[a-z][a-z0-9\-]*')
        ->name('overseas.maker');

    // カテゴリ別LP（排気量）
    Route::get('/cc/{slug}', [CategoryLandingController::class, 'byDisplacement'])
        ->where('slug', '50|125|250|400|750|over750')
        ->name('category_cc');

    // カテゴリ別LP（タイプ）
    Route::get('/type/{slug}', [CategoryLandingController::class, 'byType'])
        ->where('slug', '[a-z][a-z0-9\-]*')
        ->name('category_type');

    // 車種別カタログページ
    Route::get('/models/{id}', function ($id) {
        $model = \App\Models\BikeModel::with('manufacturer')->findOrFail($id);
        if ($model->merged_into_id) {
            return redirect($model->canonicalModel()->seo_url, 301);
        }
        $mfrSlug = $model->manufacturer?->slug;
        $modelSlug = $model->slug;

        if ($mfrSlug && $modelSlug) {
            return redirect("/bikes/{$mfrSlug}/{$modelSlug}", 301);
        }
        if ($mfrSlug) {
            return redirect("/bikes/{$mfrSlug}/{$id}", 301);
        }
        $controller = app(\App\Http\Controllers\Bike\BikeController::class);
        $priceStats = app(\App\Services\Bike\PriceStatsService::class);

        return $controller->modelDetail($id, $priceStats);
    })->where('id', '[0-9]+')->name('model_detail.legacy');

    // レビュー投稿（★スパム対策：1分間に3回までのレート制限を追加）
    Route::post('/models/{id}/reviews', 'storeReview')
        ->name('model_detail.review')
        ->middleware('throttle:3,1');
    // レビューへの「参考になった」（重複防止つき）
    Route::post('/reviews/{reviewId}/helpful', 'markReviewHelpful')
        ->where('reviewId', '[0-9]+')->name('review.helpful')->middleware('throttle:20,1');

    // 詳細ページ (ID指定) - 他の固定ルートより後に書く
    Route::get('/{id}', 'show')->name('show')->where('id', '[0-9]+');

    // お買い得OGP画像
    Route::get('/{listing}/ogp.png', [DealOgpController::class, 'show'])->name('deal_ogp')->where('listing', '[0-9]+');
});

// タイヤサイズ別ページ。1セグ /bikes/tire-size が下の /bikes/{makerSlug} に、2セグ /bikes/tire-size/{sizeSlug} が
// /bikes/{mfrSlug}/{ccSlug} や /bikes/{mfrSlug}/{modelSlug} に飲み込まれないよう、これら可変ルート群より前に置く。
Route::get('/bikes/tire-size', [\App\Http\Controllers\Bike\TireSizeController::class, 'index'])
    ->name('bikes.tire_size.index');
Route::get('/bikes/tire-size/{sizeSlug}', [\App\Http\Controllers\Bike\TireSizeController::class, 'show'])
    ->where('sizeSlug', '[a-z0-9\-]+')
    ->name('bikes.tire_size.show');

// メーカー×排気量カテゴリページ (例: /bikes/honda/250cc)
Route::get('/bikes/{mfrSlug}/{ccSlug}', [BikeController::class, 'categoryByDisplacement'])
    ->where('mfrSlug', '[a-z][a-z0-9\-]*')
    ->where('ccSlug', '\d+cc')
    ->name('bikes.category_displacement');

// メーカー単体ハブページ (例: /bikes/harley-davidson)。1セグメント・英字slugのみ。
// bikes グループの固定1セグルート(search/models/prefectures 等)は先に登録済みで衝突せず、
// /bikes/{id}(数字) とも相互排他。未解決slugは controller が 404。
Route::get('/bikes/{makerSlug}', [\App\Http\Controllers\Bike\ManufacturerHubController::class, 'show'])
    ->where('makerSlug', '[a-z][a-z0-9\-]*')
    ->name('bikes.manufacturer_hub');

// レビューOGP画像（車種全体 / 個別レビュー）
Route::get('/bikes/{mfrSlug}/{modelSlug}/review-ogp/{reviewId}.png', [ReviewOgpController::class, 'showBySlug'])
    ->where('mfrSlug', '[a-z][a-z0-9\-]*')
    ->where('reviewId', '[0-9]+')
    ->name('bikes.review_ogp_individual');

Route::get('/bikes/{mfrSlug}/{modelSlug}/review-ogp.png', [ReviewOgpController::class, 'showBySlug'])
    ->where('mfrSlug', '[a-z][a-z0-9\-]*')
    ->name('bikes.review_ogp');

// レビューページ（個別レビュー / 車種全体）
Route::get('/bikes/{mfrSlug}/{modelSlug}/reviews/{reviewId}', [BikeController::class, 'modelReviews'])
    ->where('mfrSlug', '[a-z][a-z0-9\-]*')
    ->where('reviewId', '[0-9]+')
    ->name('bikes.model_review_single');

// レビュー個別ページ（IDベース：slugがない車種用フォールバック）
Route::get('/bikes/models/{modelId}/reviews/{reviewId}', [BikeController::class, 'modelReviewsById'])
    ->where(['modelId' => '[0-9]+', 'reviewId' => '[0-9]+'])
    ->name('bikes.model_review_single_by_id');

Route::get('/bikes/{mfrSlug}/{modelSlug}/reviews', [BikeController::class, 'modelReviews'])
    ->where('mfrSlug', '[a-z][a-z0-9\-]*')
    ->name('bikes.model_reviews');

// 車種Q&A 質問詳細（ロングテールSEOの固有URL・/{mfr}/{model} の前に配置）
Route::get('/bikes/{mfrSlug}/{modelSlug}/questions/{id}', [\App\Http\Controllers\Bike\ModelQaController::class, 'showQuestion'])
    ->where(['mfrSlug' => '[a-z][a-z0-9\-]*', 'id' => '[0-9]+'])
    ->name('bikes.model_question');
// 車種の質問一覧（車種ページの「すべて見る」導線先）
Route::get('/bikes/{mfrSlug}/{modelSlug}/questions', [\App\Http\Controllers\Bike\ModelQaController::class, 'listQuestions'])
    ->where('mfrSlug', '[a-z][a-z0-9\-]*')
    ->name('bikes.model_questions');
// 旧Q&Aの新規投稿経路は統合スレッド(bikes.thread.*)へ一本化したため撤去（UGC Phase1.1）。
// 既存の質問詳細/一覧(showQuestion/listQuestions)はSEO資産のため当面残置。「参考になった」も維持。
Route::post('/bikes/answers/{answerId}/helpful', [\App\Http\Controllers\Bike\ModelQaController::class, 'markHelpful'])
    ->where('answerId', '[0-9]+')->name('bikes.model_answer.helpful')->middleware('throttle:20,1');

// 統合スレッド型クチコミ（質問/相談）。type=question には MotoHub必答（公式AI）が即時付与される。
// 安全弁は既存Q&Aと同型（NGワード＋honeypot＋IPハッシュ＋throttle＋通報＋status キルスイッチ）。
Route::get('/bikes/{mfrSlug}/{modelSlug}/threads/{id}', [\App\Http\Controllers\Bike\DiscussionThreadController::class, 'show'])
    ->where(['mfrSlug' => '[a-z][a-z0-9\-]*', 'id' => '[0-9]+'])
    ->name('bikes.thread');
Route::post('/bikes/models/{modelId}/threads', [\App\Http\Controllers\Bike\DiscussionThreadController::class, 'store'])
    ->where('modelId', '[0-9]+')->name('bikes.thread.store')->middleware('throttle:3,1');
Route::post('/bikes/threads/{threadId}/replies', [\App\Http\Controllers\Bike\DiscussionThreadController::class, 'storeReply'])
    ->where('threadId', '[0-9]+')->name('bikes.thread.reply')->middleware('throttle:3,1');
Route::post('/bikes/replies/{replyId}/vote', [\App\Http\Controllers\Bike\DiscussionThreadController::class, 'vote'])
    ->where('replyId', '[0-9]+')->name('bikes.thread.reply.vote')->middleware('throttle:20,1');

// 車種の確認済みパーツ（model_parts）。verified 行が1件も無ければコントローラで404（公開ゲート）。
// ★ 2セグメントの /bikes/{mfrSlug}/{ccSlug} に食われないよう、車種詳細と同じ3セグメント形にしている。
Route::get('/bikes/{mfrSlug}/{modelSlug}/parts', [\App\Http\Controllers\Bike\ModelPartsController::class, 'show'])
    ->where('mfrSlug', '[a-z][a-z0-9\-]*')
    ->name('bikes.model_parts');

// パーツマップのクリック記録（sendBeacon の受け口）。常に204を返す。
// ★ リンクはそのまま外部へ飛ばし、記録だけ別送りにしている（アフィリエイトのリンクを壊さない）。
Route::post('/api/part-click', [\App\Http\Controllers\Api\PartClickController::class, 'store'])
    ->middleware('throttle:120,1')
    ->name('api.part_click');

// パーツマップの部品1件ぶんの商品リスト（HTMLの断片）。行を開いたときだけ呼ぶ。
// ★ 検索語はサーバ側で組むのでURLには載せない（任意の語でモールAPIを叩かせない）。
// ★ 外部APIを使うので軽くthrottleをかける。
Route::get('/bikes/{mfrSlug}/{modelSlug}/parts/items/{zone}/{index}', [\App\Http\Controllers\Bike\ModelPartProductsController::class, 'show'])
    ->where(['mfrSlug' => '[a-z][a-z0-9\-]*', 'zone' => '[a-z_]+', 'index' => '[0-9]{1,2}'])
    ->middleware('throttle:60,1')
    ->name('bikes.model_part_items');

Route::get('/bikes/{mfrSlug}/{modelSlug}', [BikeController::class, 'modelDetailBySlug'])
    ->where('mfrSlug', '[a-z][a-z0-9\-]*')
    ->name('bikes.model_detail');

// ライダーズマップ（統合マップ）
Route::get('/riders-map', [RidersMapController::class, 'index'])->name('riders.map');

Route::prefix('shops')->name('shops.')->group(function () {
    // マップページ → ライダーズマップへ301リダイレクト
    Route::get('/map', fn (Request $request) => redirect()->route('riders.map', $request->query(), 301))->name('map');
    // エリア検索API (※公開APIなので一旦ここに残します)
    Route::get('/api/area', [ShopController::class, 'area'])->name('api.area');

    // エリア別ショップページ
    Route::prefix('area')->name('area.')->controller(ShopAreaController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{prefecture}', 'prefecture')->name('prefecture');
        Route::get('/{prefecture}/{city}', 'city')->name('city');
    });

    // 整備・修理ショップ（repair_only）エリアページ
    Route::prefix('repair')->name('repair.')->controller(\App\Http\Controllers\Shop\ShopRepairAreaController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{prefecture}', 'prefecture')->name('prefecture');
        Route::get('/{prefecture}/{city}', 'city')->name('city');
    });

    // 店名検索（内部検索・noindex・/{id} の前に配置）
    Route::get('/search', [\App\Http\Controllers\Shop\ShopSearchController::class, 'index'])->name('search')->middleware('throttle:60,1');

    // 全店横断「みんなの口コミ（新着）」フィード（/{id} の前に配置）
    Route::get('/reviews', [ShopController::class, 'reviewsFeed'])->name('reviews');

    // ユーザー投稿による店舗登録（承認制・/{id} の前に配置）
    Route::get('/submit', [\App\Http\Controllers\Shop\ShopSubmissionController::class, 'create'])->name('submit.create');
    Route::get('/submit/check', [\App\Http\Controllers\Shop\ShopSubmissionController::class, 'check'])->name('submit.check')->middleware('throttle:20,1');
    Route::get('/submit/cities', [\App\Http\Controllers\Shop\ShopSubmissionController::class, 'cities'])->name('submit.cities')->middleware('throttle:60,1');
    Route::post('/submit', [\App\Http\Controllers\Shop\ShopSubmissionController::class, 'store'])->name('submit.store')->middleware('throttle:3,1');

    // チェーン別まとめページ（/{id} の前に配置）
    Route::get('/chain/{chainSlug}', [ShopController::class, 'chainShow'])->name('chain');

    Route::get('/{id}', [ShopController::class, 'show'])->name('show')->where('id', '[0-9]+');
    Route::post('/{shop}/visited', [ShopController::class, 'visited'])->name('visited')->where('shop', '[0-9]+')->middleware('throttle:10,1');
    Route::post('/{shop}/acceptance-report', [ShopController::class, 'submitAcceptanceReport'])->name('acceptance-report')->where('shop', '[0-9]+')->middleware('throttle:3,1');
    Route::post('/{shop}/suggest-url', [\App\Http\Controllers\Shop\ShopSubmissionController::class, 'suggestUrl'])->name('suggest-url')->where('shop', '[0-9]+')->middleware('throttle:3,1');
});

// 公開ガレージ（auth不要）
Route::prefix('garage/public')->name('garage.public.')->controller(GaragePublicController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/{myBike}', 'show')->name('show')->where('myBike', '[0-9]+');
});

// 公開ガレージの動的OGP画像（非公開は 404）
Route::get('/garage/public/{myBike}/ogp.png', [GarageOgpController::class, 'show'])
    ->name('garage.public.ogp')
    ->where('myBike', '[0-9]+');

// 公開ライダープロフィール（auth不要・非連番トークンキー・公開ハンドル＋公開ガレージのみ）
Route::get('/riders/{token}', [RiderProfileController::class, 'show'])
    ->name('riders.profile')
    ->where('token', '[A-Za-z0-9]+');

// ギャラリー画像の配信（auth不要）。許可はメソッド内で判定：
// 「所有者」OR「is_public ガレージのカバー(=1枚目)」なら200、それ以外は404。
// 非公開ガレージの画像・is_publicの非カバー写真は owner 以外404（leak防止）。
Route::get('/garage/{myBike}/images/{image}', [MyBikeController::class, 'showImage'])
    ->name('mybikes.images.show')
    ->where(['myBike' => '[0-9]+', 'image' => '[0-9]+']);

// 駐車場マップ（公開）
Route::prefix('parking')->name('parking.')->controller(ParkingController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/api/search', 'search')->name('search');
    // 駐車場名検索（/shops/search と同型・DB LIKE・/{bikeParking} の前に配置）
    Route::get('/search', [\App\Http\Controllers\Parking\ParkingSearchController::class, 'index'])->name('name-search')->middleware('throttle:60,1');
    // 全駐車場横断の口コミ新着フィード（/shops/reviews の駐車場版・/{bikeParking} の前に配置）
    Route::get('/reviews', 'reviewsFeed')->name('reviews');
    Route::get('/create', 'create')->name('create')->middleware('auth');
    Route::get('/{bikeParking}', 'show')->name('show')->where('bikeParking', '[0-9]+');
    Route::post('/{bikeParking}/review', 'storeReview')->name('review')->where('bikeParking', '[0-9]+')->middleware('throttle:3,1');
});

// 駅別駐車場ページ
Route::prefix('parking/station')->name('parking.station.')->controller(StationParkingController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/{station}', 'show')->name('show');
});

// 駐車場エリア別ページ
Route::prefix('parking/area')->name('parking.area.')->controller(ParkingAreaController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/{prefecture}', 'prefecture')->name('prefecture');
    Route::get('/{prefecture}/{city}', 'city')->name('city');
    Route::get('/{prefecture}/{city}/{stationName}', 'stationInArea')->name('station');
});

// 駐車場マップ（要ログイン）
Route::middleware('auth')->prefix('parking')->name('parking.')->controller(ParkingController::class)->group(function () {
    Route::post('/', 'store')->name('store')->middleware('throttle:3,60'); // 同一IP 1時間3件（レンタルガレージ store と同一）
    Route::get('/{bikeParking}/edit', 'edit')->name('edit')->where('bikeParking', '[0-9]+');
    Route::put('/{bikeParking}', 'update')->name('update')->where('bikeParking', '[0-9]+');
});

// レンタルガレージ投稿（要ログイン・駐輪場と同構成。store は 1時間3件の throttle）
Route::middleware('auth')->prefix('rental-garage')->name('rental-garage.')
    ->controller(\App\Http\Controllers\RentalGarage\RentalGarageController::class)->group(function () {
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store')->middleware('throttle:3,60'); // 同一IP 1時間3件
    });

// レンタルガレージ エリア別一覧（公開・認証なし）。shops/area・parking/area と同じ {prefecture}/{city} 構成。
// 詳細 /rental-garages/{id} と同じ接頭辞に置く。{id} は [0-9]+ 制約があるため 'area' とは衝突しない。
Route::prefix('rental-garages/area')->name('rental-garage.area.')
    ->controller(\App\Http\Controllers\RentalGarage\RentalGarageAreaController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{prefecture}', 'prefecture')->name('prefecture');
        Route::get('/{prefecture}/{city}', 'city')->name('city');
    });

// レンタルガレージ詳細（公開・is_active=false は404）
Route::get('/rental-garages/{id}', [\App\Http\Controllers\RentalGarage\RentalGarageController::class, 'show'])
    ->name('rental-garage.show')->where('id', '[0-9]+');

// 事業者サイトへの送客中継（記録 → 302）。JS非依存で確実に計測し、bot はサーバー側で除外。
Route::get('/go/rental-garage/{id}', [\App\Http\Controllers\RentalGarage\RentalGarageClickController::class, 'go'])
    ->name('rental-garage.go')->where('id', '[0-9]+');

// レンタルバイク店舗（公開・認証なし）。事業者横断で集めた事実情報のみ（★画像・紹介文・在庫は扱わない）。
// 全国一覧 → 都道府県別（地図あり）→ 詳細。★市区町村ページは作らない（薄いページ量産を避ける）。
Route::get('/rental-bikes', [\App\Http\Controllers\RentalBike\RentalBikeController::class, 'index'])
    ->name('rental-bike.index');
// 詳細は {id}（[0-9]+ 制約）。都道府県別 {prefecture}（日本語）とは制約で衝突しないが、先に宣言しておく。
Route::get('/rental-bikes/{id}', [\App\Http\Controllers\RentalBike\RentalBikeController::class, 'show'])
    ->name('rental-bike.show')->where('id', '[0-9]+');
// 車格別の料金比較（第3段階）。★{prefecture}（制約なし）が "price" を飲み込むため、必ずその前に宣言する。
//   /rental-bikes/price（ハブ）と /rental-bikes/price/{class}（原付/125cc/250cc/400cc/大型）。
Route::get('/rental-bikes/price', [\App\Http\Controllers\RentalBike\RentalBikeController::class, 'priceIndex'])
    ->name('rental-bike.price.index');
Route::get('/rental-bikes/price/{class}', [\App\Http\Controllers\RentalBike\RentalBikeController::class, 'priceShow'])
    ->name('rental-bike.price.show');
// 都道府県別（{id} の数字制約に外れた文字列＝都道府県名がここに来る）。該当0件は404。
Route::get('/rental-bikes/{prefecture}', [\App\Http\Controllers\RentalBike\RentalBikeController::class, 'prefecture'])
    ->name('rental-bike.prefecture');

// 道の駅 一覧・都道府県別（公開・認証なし）
Route::get('/michinoeki', [\App\Http\Controllers\RoadsideStation\RoadsideStationController::class, 'index'])
    ->name('michinoeki.index');
Route::get('/michinoeki/area/{prefecture}', [\App\Http\Controllers\RoadsideStation\RoadsideStationController::class, 'area'])
    ->name('michinoeki.area');

// 道の駅 詳細（公開・認証なし）。station_code は先頭ゼロを含む5桁文字列（intキャスト禁止）。
Route::get('/michinoeki/{station_code}', [\App\Http\Controllers\RoadsideStation\RoadsideStationController::class, 'show'])
    ->name('michinoeki.show')
    ->where('station_code', '[0-9]{5}');

// GS・コンビニ 市区町村まとめ（公開・認証なし）。種別は defaults('type', ...) で共通コントローラに渡す。
// 地名は日本語をそのままURLに使う（michinoeki.area と同流儀）。
Route::get('/gs', [\App\Http\Controllers\Poi\PoiAreaController::class, 'index'])
    ->defaults('type', 'gas_station')->name('gs.index');
// 短縮URL /gs/{id}（地図ピン等 prefecture/city を持たない導線用）→ 正規URLへリダイレクト。
// ★必ず /gs/{prefecture} より前に宣言する（senshajo.short と同じ理由）。whereNumber('id') と宣言順の両方が必須。
Route::get('/gs/{id}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'short'])
    ->whereNumber('id')->defaults('type', 'gas_station')->name('gs.short');
Route::get('/gs/{prefecture}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'prefecture'])
    ->defaults('type', 'gas_station')->name('gs.prefecture');
Route::get('/gs/{prefecture}/{city}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'city'])
    ->defaults('type', 'gas_station')->name('gs.city');
Route::get('/gs/{prefecture}/{city}/{id}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'show'])
    ->whereNumber('id')
    ->defaults('type', 'gas_station')->name('gs.show');
Route::get('/konbini', [\App\Http\Controllers\Poi\PoiAreaController::class, 'index'])
    ->defaults('type', 'convenience_store')->name('konbini.index');
// 短縮URL /konbini/{id} → 正規URLへリダイレクト。★必ず /konbini/{prefecture} より前（gs.short と同じ理由）。
// whereNumber('id') と宣言順の両方が必須（/konbini/北海道 が short に吸われないように）。
Route::get('/konbini/{id}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'short'])
    ->whereNumber('id')->defaults('type', 'convenience_store')->name('konbini.short');
Route::get('/konbini/{prefecture}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'prefecture'])
    ->defaults('type', 'convenience_store')->name('konbini.prefecture');
Route::get('/konbini/{prefecture}/{city}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'city'])
    ->defaults('type', 'convenience_store')->name('konbini.city');
Route::get('/konbini/{prefecture}/{city}/{id}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'show'])
    ->whereNumber('id')
    ->defaults('type', 'convenience_store')->name('konbini.show');
Route::get('/senshajo', [\App\Http\Controllers\Poi\PoiAreaController::class, 'index'])
    ->defaults('type', 'car_wash')->name('senshajo.index');
// 短縮URL /senshajo/{id}（prefecture/city を持たない地図ピン等の内部導線用）→ 正規URLへリダイレクト。
// ★必ず /senshajo/{prefecture} より前に宣言する。Laravel は宣言順マッチのため、後ろに置くと
//   /senshajo/49773 が senshajo.prefecture に吸われる。whereNumber('id') と宣言順の両方が必須。
Route::get('/senshajo/{id}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'short'])
    ->whereNumber('id')->defaults('type', 'car_wash')->name('senshajo.short');
Route::get('/senshajo/{prefecture}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'prefecture'])
    ->defaults('type', 'car_wash')->name('senshajo.prefecture');
Route::get('/senshajo/{prefecture}/{city}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'city'])
    ->defaults('type', 'car_wash')->name('senshajo.city');
Route::get('/senshajo/{prefecture}/{city}/{id}', [\App\Http\Controllers\Poi\PoiAreaController::class, 'show'])
    ->whereNumber('id')
    ->defaults('type', 'car_wash')->name('senshajo.show');

// AR駐車場・ショップファインダー
Route::get('/ar', [ArController::class, 'index'])->name('ar.index');

// パーツ検索（楽天市場・Yahoo!ショッピングAPI）
Route::get('/parts', [PartsController::class, 'index'])->name('parts.index');
Route::get('/parts/search', [PartsController::class, 'search'])->name('parts.search');
// 「品番で探す」の入口。品番・JANなら /parts/compare、それ以外は /parts?keyword= へ振り分ける。
Route::get('/parts/lookup', [PartsController::class, 'lookup'])->name('parts.lookup');
// 品番ページ（パス型・index可）。中身はDBだけで作る＝モールAPIは叩かない。
// ★ スラッシュを含む品番は受けない（URLが曖昧になるため）。
Route::get('/parts/number/{code}', [\App\Http\Controllers\Parts\PartNumberController::class, 'show'])
    ->where('code', '[A-Za-z0-9][A-Za-z0-9.\-]{2,39}')
    ->name('parts.number');
// メーカー → 車種 → その車種のパーツマップ（/bikes/{メーカー}/{車種}/parts）への中間ページ。noindex。
Route::get('/parts/bikes/{mfrSlug}', [\App\Http\Controllers\Parts\PartsBikePickerController::class, 'show'])
    ->where('mfrSlug', '[a-z][a-z0-9\-]*')
    ->name('parts.bikes');
Route::get('/parts/search/yahoo', [PartsController::class, 'searchYahoo'])->name('parts.search.yahoo');
Route::get('/parts/compare', [PartsController::class, 'compare'])->name('parts.compare');
Route::get('/parts/category/{slug}', [PartsController::class, 'category'])->name('parts.category');

// ニュースページ
Route::prefix('news')->name('news.')->controller(NewsController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/model/{bikeModelId}', 'model')->name('model');
    Route::get('/{id}', 'show')->name('show')->where('id', '[0-9]+');
    // コメント投稿はログイン不要（安全弁: NGワード＋honeypot＋IPハッシュ＋throttle＋通報＋キルスイッチ）
    Route::post('/{newsId}/comment', 'comment')->name('comment')->middleware('throttle:3,1');
});

Route::middleware('auth')->prefix('news')->name('news.')->controller(NewsController::class)->group(function () {
    // ピック・いいねはログイン必須のまま（本人紐付けが要る機能）
    Route::post('/{newsId}/pick', 'togglePick')->name('pick')->middleware('throttle:10,1');
    Route::post('/comment/{commentId}/like', 'toggleCommentLike')->name('comment.like')->middleware('throttle:10,1');
});

// ソーシャル②: フォロー / ガレージいいね（ログイン必須・トグル）
Route::middleware('auth')->group(function () {
    Route::post('/riders/{token}/follow', [\App\Http\Controllers\Social\FollowController::class, 'toggle'])
        ->name('riders.follow')->where('token', '[A-Za-z0-9]+')->middleware('throttle:30,1');
    Route::post('/garage/{myBike}/like', [\App\Http\Controllers\Social\GarageLikeController::class, 'toggle'])
        ->name('garage.like')->where('myBike', '[0-9]+')->middleware('throttle:30,1');
    Route::post('/garage/{myBike}/comments', [\App\Http\Controllers\Social\GarageCommentController::class, 'store'])
        ->name('garage.comment')->where('myBike', '[0-9]+')->middleware('throttle:10,1');
});

// 売れ筋ランキング
Route::prefix('ranking')->name('ranking.')->controller(RankingController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    // キャッシュミス時は重い集計5本が走るため、連打・列挙を抑える（同一IP 1分10回）。
    Route::get('/download', 'downloadCsv')->name('download')->middleware('throttle:10,1');
    Route::get('/daily/{date?}', 'daily')->name('daily')->where('date', '\d{4}-\d{2}-\d{2}');
    Route::get('/weekly', 'weekly')->name('weekly');
    Route::get('/monthly/{month?}', 'monthly')->name('monthly')->where('month', '\d{4}-\d{1,2}');
    Route::get('/model/{bikeModelId}', 'modelStats')->name('model_stats')->where('bikeModelId', '[0-9]+');
});

// 特集ページ (SEOランディング)
Route::prefix('features')->name('features.')->controller(FeatureController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/{slug}', 'show')->name('show');
});

// 新基準原付ハブ（データハブ・恒久slug・月次更新でもURL不変）
Route::get('/shinkijun-gentsuki', [\App\Http\Controllers\ShinkijunGentsukiController::class, 'show'])->name('shinkijun_gentsuki');

// 保険ハブ（情報提供＋一括見積もり送客・恒久slug）
Route::get('/hoken', [\App\Http\Controllers\HokenController::class, 'show'])->name('hoken');

// 盗難データハブ（情報提供＋盗難保険送客・恒久slug）
Route::get('/theft', [\App\Http\Controllers\TheftController::class, 'show'])->name('theft');

// 中古バイク相場ハブ（恒久slug・自社集計・データ蓄積とともに精度が上がる）
Route::get('/market', [\App\Http\Controllers\MarketController::class, 'show'])->name('market');

// お気に入り・比較機能 (未ログインでも閲覧可能なページ)
Route::get('/wishlist', [BikeController::class, 'wishlist'])->name('wishlist');
Route::get('/api/wishlist/fetch', [BikeController::class, 'fetchWishlist'])->name('api.wishlist.fetch');
Route::get('/compare', [BikeController::class, 'compare'])->name('bikes.compare');

// API関連 (※公開APIなのでここに残します)
Route::prefix('api')->group(function () {
    Route::get('/bikes/count', [BikeApiController::class, 'count']);
    // 閲覧履歴(localStorage)の車種スラグ群→現在active在庫数（再訪フック用・最大10・ライブ集計）
    Route::get('/bikes/viewed-stock', [BikeApiController::class, 'viewedStock']);
    Route::get('/manufacturers/{manufacturer}/models', [BikeApiController::class, 'models']);
    Route::get('/manufacturers/{manufacturer}/models-light', [BikeApiController::class, 'modelsLight']);
    Route::get('/stats/price/{bikeModelId}', [App\Http\Controllers\Api\StatsApiController::class, 'getPriceStats']);
    Route::get('/widget/price/{bikeModelId}', [\App\Http\Controllers\Api\WidgetApiController::class, 'price']);
    Route::get('/pois', [PoiApiController::class, 'search'])->name('api.pois');
    Route::post('/pois/along-route', [PoiApiController::class, 'alongRoute'])->name('api.pois.along_route');
    Route::get('/roadside-stations', [RoadsideStationApiController::class, 'search'])->name('api.roadside_stations');
    Route::get('/rental-garages', [\App\Http\Controllers\Api\RentalGarageApiController::class, 'search'])->name('api.rental_garages');
    Route::get('/rental-bikes', [\App\Http\Controllers\Api\RentalBikeApiController::class, 'search'])->name('api.rental_bikes');
});

// 管理者限定: 承認前の投稿画像プレビュー配信（非公開ディスク・is_admin以外は404）
Route::get('/admin/shop-submissions/{submission}/image', [\App\Http\Controllers\Admin\ShopSubmissionImageController::class, 'show'])
    ->name('admin.shop-submission.image')
    ->where('submission', '[0-9]+');

// 管理者限定: 道の駅の座標入力（座標NULLの駅を地図クリックで埋める・コントローラで is_admin以外は404）
Route::middleware('auth')->group(function () {
    Route::get('/admin/roadside-stations/coordinates', [\App\Http\Controllers\Admin\RoadsideStationCoordinateController::class, 'index'])
        ->name('admin.roadside-stations.coordinates.index');
    Route::post('/admin/roadside-stations/{station}/coordinates', [\App\Http\Controllers\Admin\RoadsideStationCoordinateController::class, 'update'])
        ->name('admin.roadside-stations.coordinates.update')
        ->where('station', '[0-9]+');
});

// 固定ページ (運営者情報など)
Route::prefix('pages')->name('pages.')->group(function () {
    Route::get('/about', [PageController::class, 'about'])->name('about');
    Route::get('/contact', [PageController::class, 'contact'])->name('contact');
    Route::post('/contact', [PageController::class, 'send'])->name('contact.send');
    Route::get('/privacy-policy', [PageController::class, 'privacyPolicy'])->name('privacy-policy');
    Route::get('/terms', [PageController::class, 'terms'])->name('terms');
    Route::get('/widget', [PageController::class, 'widget'])->name('widget');
});

// データAPI 紹介ページ（PR/Zenn/ブログからの受け皿・公開URLは /data）
Route::get('/data', [PageController::class, 'data'])->name('data');

// 新UI（4本柱）: その他。スマホ下部ナビの「その他」タブ＝PCヘッダーのドロップダウンと同じ中身。
// 内部ナビの受け皿なので noindex（ビュー側の robots メタ）。
Route::view('/more', 'more.index')->name('more.index');

// 新UI（4本柱）: ストア。MotoHubで作業した部品を紹介し、ヤフオク／メルカリの出品へ案内する。
// 商品は config/store.php が唯一の正（DB・外部APIは使わない）。
Route::get('/store', [\App\Http\Controllers\Store\StoreController::class, 'index'])->name('store.index');
Route::get('/store/{slug}', [\App\Http\Controllers\Store\StoreController::class, 'show'])
    ->where('slug', '[a-z0-9][a-z0-9\-]*')
    ->name('store.show');

// ------------------------------------------------------------------
// ゲーム。既存URL＝紹介ページ、ゲーム本体は /play（SEOとブックマークを守るためURLは変えない）。
// sitemap に入れるのは紹介ページのみ（本体は noindex）。
// ------------------------------------------------------------------

// バイク4択クイズ
Route::view('/quiz', 'games.intro.quiz')->name('quiz');
Route::view('/quiz/play', 'quiz.index')->name('quiz.play');

// バイクわらしべ長者
Route::view('/warashibe', 'games.intro.warashibe')->name('warashibe');
Route::view('/warashibe/play', 'warashibe.index')->name('warashibe.play');

// バイク2048パズル
Route::view('/puzzle', 'games.intro.puzzle')->name('puzzle');
Route::view('/puzzle/play', 'puzzle.index')->name('puzzle.play');

// バイクガレージパズル（スバラシティ風）
Route::view('/games/subaracity', 'games.intro.subaracity')->name('games.subaracity');
Route::view('/games/subaracity/play', 'games.subaracity')->name('games.subaracity.play');

// ライダーの塔（放置系RPG）
Route::view('/games/riders-tower', 'games.intro.riders-tower')->name('games.riders-tower');
Route::view('/games/riders-tower/play', 'games.riders-tower')->name('games.riders-tower.play');

// AIスマート検索
Route::get('/ai-search', [AiSearchController::class, 'index'])->name('ai-search');

// 買取査定LP
Route::get('/sell', [SellController::class, 'index'])->name('sell.index');
Route::post('/api/sell/calculate', [SellController::class, 'calculate'])->name('sell.calculate');

/**
 * ==========================================
 * 会員機能ルート (Breeze & マイページ等)
 * ==========================================
 */

// ログイン後のダッシュボード (マイページ)
Route::get('/dashboard', function () {
    return view('dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

// 認証が必要な「画面・Web機能」グループ (※ここは auth に戻します)
Route::middleware('auth')->group(function () {

    // お気に入りAPI
    Route::post('/api/favorites/toggle', [\App\Http\Controllers\Api\FavoriteController::class, 'toggle'])->name('api.favorites.toggle');
    Route::get('/api/favorites/ids', [\App\Http\Controllers\Api\FavoriteController::class, 'index'])->name('api.favorites.ids');

    // 検索条件の保存API
    Route::post('/api/saved-searches', [\App\Http\Controllers\Api\SavedSearchController::class, 'store'])->name('api.saved_searches.store');

    // 閲覧履歴API
    Route::post('/api/history/record', [\App\Http\Controllers\Api\HistoryController::class, 'record'])->name('api.history.record');
    Route::get('/api/history/ids', [\App\Http\Controllers\Api\HistoryController::class, 'index'])->name('api.history.ids');
    Route::post('/api/history/sync', [\App\Http\Controllers\Api\HistoryController::class, 'sync'])->name('api.history.sync');

    // お気に入りスポットAPI
    Route::get('/api/spots', [\App\Http\Controllers\Api\SavedSpotController::class, 'index'])->name('api.spots.index');
    Route::post('/api/spots', [\App\Http\Controllers\Api\SavedSpotController::class, 'store'])->name('api.spots.store');
    Route::delete('/api/spots/{id}', [\App\Http\Controllers\Api\SavedSpotController::class, 'destroy'])->name('api.spots.destroy');

    // お気に入りスポット一覧ページ
    Route::get('/mypage/saved-spots', function () {
        $spots = \App\Models\UserSavedSpot::where('user_id', auth()->id())
            ->orderByDesc('created_at')
            ->get();

        return view('mypage.saved-spots', compact('spots'));
    })->name('mypage.saved_spots');

    // マイコンテンツ（投稿履歴）ハブ：自分の投稿を集約・元ページ遷移・所有者のみ削除
    Route::get('/mypage/contributions', [\App\Http\Controllers\MyBike\MyContributionsController::class, 'index'])
        ->name('mypage.contributions');
    Route::delete('/mypage/contributions/{type}/{id}', [\App\Http\Controllers\MyBike\MyContributionsController::class, 'destroy'])
        ->name('mypage.contributions.destroy')->where('id', '[0-9]+');

    // プロフィール編集 (Breeze標準)
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    // プロフィール表示設定（駐車場レビュー等のオプトアウト）。名前/メール更新とは別フォーム。
    Route::patch('/profile/visibility', [ProfileController::class, 'updateVisibility'])->name('profile.visibility');
    // アバターのアップロード/削除（画像処理を伴うため名前/メール更新とは別フォーム）。
    // 認証済み・自分1枚なので高スパム面ではないが、連投アップロードの軽い抑制で throttle を付ける。
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar'])
        ->name('profile.avatar.update')->middleware('throttle:10,1');
    Route::delete('/profile/avatar', [ProfileController::class, 'destroyAvatar'])->name('profile.avatar.destroy');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // 愛車ログ機能
    Route::prefix('garage')->name('mybikes.')->controller(MyBikeController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{myBike}', 'show')->name('show')->where('myBike', '[0-9]+');
        // 愛車情報の編集（愛称＋走行距離・owner-only。車種変更/公開設定は対象外）
        Route::put('/{myBike}', 'update')->name('update')->where('myBike', '[0-9]+');
        Route::delete('/{myBike}', 'destroy')->name('destroy');
        Route::post('/{myBike}/visibility', 'updateVisibility')->name('visibility')->where('myBike', '[0-9]+');
        Route::get('/{myBike}/export', 'exportCsv')->name('export')->where('myBike', '[0-9]+');
        Route::post('/{myBike}/fuel', 'storeFuel')->name('fuel.store');
        // 給油記録の編集／削除（owner-only・更新/削除後に燃費・総走行距離を再計算）
        Route::put('/{myBike}/fuel/{fuelLog}', 'updateFuel')->name('fuel.update')->where(['myBike' => '[0-9]+', 'fuelLog' => '[0-9]+']);
        Route::delete('/{myBike}/fuel/{fuelLog}', 'destroyFuel')->name('fuel.destroy')->where(['myBike' => '[0-9]+', 'fuelLog' => '[0-9]+']);
        Route::post('/{myBike}/maintenance', 'storeMaintenance')->name('maintenance.store')->where('myBike', '[0-9]+');
        // 整備記録の編集（owner-only・type検証・走行距離/維持費は次回表示で再集計）
        Route::put('/{myBike}/maintenance/{record}', 'updateMaintenance')->name('maintenance.update')->where(['myBike' => '[0-9]+', 'record' => '[0-9]+']);
        // カスタム記録の保存／編集／記録（整備・カスタム）の削除（owner-only）
        Route::post('/{myBike}/custom', 'storeCustom')->name('custom.store')->where('myBike', '[0-9]+');
        Route::put('/{myBike}/custom/{record}', 'updateCustom')->name('custom.update')->where(['myBike' => '[0-9]+', 'record' => '[0-9]+']);
        Route::delete('/{myBike}/records/{record}', 'destroyRecord')->name('records.destroy')->where(['myBike' => '[0-9]+', 'record' => '[0-9]+']);
        // 記録(整備/カスタム)の添付写真（owner-only・private配信）。後付け追加/配信/削除。
        Route::post('/{myBike}/records/{record}/images', 'storeRecordImage')->name('records.images.store')->where(['myBike' => '[0-9]+', 'record' => '[0-9]+']);
        Route::get('/{myBike}/records/{record}/images/{image}', 'showRecordImage')->name('records.images.show')->where(['myBike' => '[0-9]+', 'record' => '[0-9]+', 'image' => '[0-9]+']);
        Route::delete('/{myBike}/records/{record}/images/{image}', 'destroyRecordImage')->name('records.images.destroy')->where(['myBike' => '[0-9]+', 'record' => '[0-9]+', 'image' => '[0-9]+']);
        // 給油フォームのOCR入力補完（owner-only・コスト無防備を防ぐため throttle 必須）
        Route::post('/{myBike}/ocr/fuel', 'extractFuelOcr')->name('ocr.fuel')->where('myBike', '[0-9]+')->middleware('throttle:ocr-extract');
        // 給油フォームの音声入力補完（owner-only・throttle 必須）
        Route::post('/{myBike}/voice/fuel', 'parseFuelVoice')->name('voice.fuel')->where('myBike', '[0-9]+')->middleware('throttle:voice-extract');
        // 整備・カスタム記録の OCR/voice 入力補完（owner-only・throttle は給油と共有＝合算）
        Route::post('/{myBike}/ocr/record', 'extractRecordOcr')->name('ocr.record')->where('myBike', '[0-9]+')->middleware('throttle:ocr-extract');
        Route::post('/{myBike}/voice/record', 'parseRecordVoice')->name('voice.record')->where('myBike', '[0-9]+')->middleware('throttle:voice-extract');
        // ギャラリー画像の操作（owner-only）。アップロード/キャプション/削除は本人のみ。
        Route::post('/{myBike}/images', 'storeImage')->name('images.store')->where('myBike', '[0-9]+');
        Route::patch('/{myBike}/images/{image}', 'updateImageCaption')->name('images.caption')->where(['myBike' => '[0-9]+', 'image' => '[0-9]+']);
        Route::delete('/{myBike}/images/{image}', 'destroyImage')->name('images.destroy')->where(['myBike' => '[0-9]+', 'image' => '[0-9]+']);
        Route::get('/api/search-models', 'searchModels')->name('api.search_models');
        // カスタム記録のパーツ名/ブランド サジェスト（自前データのみ・外部API不使用・軽量）。乱用防止に軽くthrottle。
        Route::get('/api/parts-suggest', 'partsSuggest')->name('api.parts_suggest')->middleware('throttle:60,1');
        // カスタム記録の商品検索（2a・「商品を探す」押下時のみ外部API・ProductSearchServiceでグレースフル）。
        Route::get('/api/parts-products', 'partsProducts')->name('api.parts_products')->middleware('throttle:30,1');
    });
});

// --- Google認証ルート ---
Route::get('/auth/google/redirect', [GoogleLoginController::class, 'redirect'])
    ->name('auth.google.redirect');
Route::get('/auth/google/callback', [GoogleLoginController::class, 'callback'])
    ->name('auth.google.callback');

// --- LINE認証ルート ---
Route::get('/auth/line/redirect', [LineAuthController::class, 'redirect'])
    ->name('auth.line.redirect');
Route::get('/auth/line/callback', [LineAuthController::class, 'callback'])
    ->name('auth.line.callback');

// --- LINE連携解除（認証必要） ---
Route::middleware('auth')->group(function () {
    // 既存のルート...

    Route::delete('/auth/line/unlink', [LineAuthController::class, 'unlink'])
        ->name('auth.line.unlink');
});

Route::get('/shindan', [ShindanController::class, 'index'])->name('shindan.index');
Route::post('/shindan/diagnose', [ShindanController::class, 'diagnose'])
    ->name('shindan.diagnose')
    ->middleware('throttle:3,1');
Route::get('/shindan/result', [ShindanController::class, 'result'])->name('shindan.result');

// 症状自己診断ツール（トラブル診断）— ルールベース決定木。クライアント側で辿る
Route::get('/trouble', [TroubleController::class, 'index'])->name('trouble.index');
// ファネル計測（PIIなし・常に204・fire-and-forget）
Route::post('/trouble/track', [TroubleController::class, 'track'])->name('trouble.track')->middleware('throttle:60,1');

// 不適切投稿の通報（polymorphic・ログイン不要・生IP非保存）。連投濫用を抑える throttle。
Route::post('/reports', [\App\Http\Controllers\ReportController::class, 'store'])->name('reports.store')->middleware('throttle:5,10');

// 車種×作業（型番）ページ。B案 /maintenance/... を採用（/bikes/{mfr}/{model} が2セグメントを占有済みのため）。
// task追加時は whereIn を拡張。verified行が無ければコントローラで404（公開ゲート）。
Route::get('/maintenance/{bikeModel:slug}/{task}', [\App\Http\Controllers\FitmentPageController::class, 'show'])
    ->whereIn('task', ['battery', 'plug', 'oil', 'tire_front', 'tire_rear', 'chain'])
    ->name('fitments.show');

// Breezeの認証ルート読み込み (login, register等)
require __DIR__.'/auth.php';

// ブログ機能ルート読み込み
require __DIR__.'/blog.php';

// ツーリングガイド機能ルート読み込み
require __DIR__.'/touring.php';

// --- RSSフィード（Google News Publisher Center用） ---
use App\Http\Controllers\FeedController;

Route::get('/feed/news', [FeedController::class, 'news'])->name('feed.news');
Route::get('/feed/blog', [FeedController::class, 'blog'])->name('feed.blog');
Route::get('/feed/original', [FeedController::class, 'original'])->name('feed.original');

// バイク免許ガイド
Route::get('/license', [LicenseController::class, 'index'])->name('license.index');
// 二輪教習が受けられる指定自動車教習所一覧（/license/{class} ワイルドカードより前に定義すること）
Route::get('/license/schools', [LicenseSchoolController::class, 'index'])->name('license.schools.index');
Route::get('/license/schools/{pref}', [LicenseSchoolController::class, 'show'])->name('license.schools.show')
    ->where('pref', '[a-z]+');
Route::get('/license/{class}', [LicenseController::class, 'show'])->name('license.show')
    ->where('class', 'gentsuki|kogata|futsuu|oogata');
