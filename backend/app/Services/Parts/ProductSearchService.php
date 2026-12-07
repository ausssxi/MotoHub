<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Support\RakutenRateGate;
use App\Support\YahooRateGate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 楽天 / Yahoo 商品検索（愛車ガレージ カスタム記録の商品連携・第2段階2a）。
 *
 * 設計の肝:
 *  - 必ずグレースフル: 各モールAPIを try/catch し、失敗時は空配列にフォールバックする。
 *    呼び出し元（エンドポイント）は絶対に 5xx を出さない
 *    （旧 PartsController の「Rakuten失敗時 return 502」は踏襲しない）。
 *  - 外部APIは「商品を探す」押下時のみ。入力中（キーストローク）では叩かない。
 *  - 10分キャッシュ・短timeout で負荷とコストを抑える。
 *  - 返す URL はアフィリエイト済み
 *    （Rakuten=affiliateId 付きの itemUrl, Yahoo=ValueCommerce ラップ）。
 *
 * 既存 PartsController の private メソッドは流用せず、責務分離のため本サービスに集約する
 * （PartsController 側の置き換えは今回スコープ外＝リスク低減）。
 */
final class ProductSearchService
{
    // 楽天商品検索APIのURLは config('services.rakuten.item_search_url') に一本化（バージョン廃止時に1箇所で切替）。
    private const YAHOO_URL = 'https://shopping.yahooapis.jp/ShoppingWebService/V3/itemSearch';

    private const RAKUTEN_BIKE_GENRE = 200305; // バイク用品

    private const CACHE_TTL = 600; // 10分

    /**
     * どちらかのモールが失敗した回のキャッシュTTL（秒）。
     * 通常TTLで焼くと、一時的な429やタイムアウトの「空配列」が10分間そのまま返り続け、
     * 「0件だった」のか「取れなかった」のか誰にも分からなくなる。かといってキャッシュしないと
     * 相手APIが不調なときにアクセスのたび叩いて追い打ちをかけるため、短めに焼く。
     */
    private const CACHE_TTL_ON_ERROR = 60;

    private const TIMEOUT = 8;

    /** 楽天のレート保護（間隔制御・ブレーカー）を担う共有ゲート。 */
    private RakutenRateGate $gate;

    /** Yahoo のレート保護（ブレーカーのみ）を担う共有ゲート。間隔制御は持たない。 */
    private YahooRateGate $yahooGate;

    public function __construct(?RakutenRateGate $gate = null, ?YahooRateGate $yahooGate = null)
    {
        $this->gate = $gate ?? app(RakutenRateGate::class);
        $this->yahooGate = $yahooGate ?? app(YahooRateGate::class);
    }

    /**
     * 直近の searchProducts() で発生したモール別のエラー。['rakuten' => 'HTTP 429', ...]。
     * 空配列なら「エラー無し」。キャッシュヒット時も空配列（今回HTTPしていないため）。
     *
     * グレースフルに空配列を返す設計は維持しつつ、呼び出し側が
     * 「0件」と「取得失敗」を区別できるようにするための出口。
     *
     * @var array<string, string>
     */
    private array $lastErrors = [];

    /**
     * 直近の searchProducts() のモール別エラー。空配列ならエラー無し。
     *
     * @return array<string, string>
     */
    public function lastErrors(): array
    {
        return $this->lastErrors;
    }

    /**
     * キーワードで楽天 + Yahoo を検索し、正規化した商品候補を返す。
     * どのモールが落ちても例外は投げず、取れた分だけ返す（最悪は空配列）。
     *
     * $withDescription=true のときだけ、商品説明文（楽天 itemCaption / Yahoo! description）を
     * 'description' として追加で返す。
     * 既定 false の場合の戻り値は従来と完全に同一（キーの数・順序も変えていない）。
     * 適合データの歩留まり測定（fitment:probe）と取り込み（parts:mall-fitments）専用のフラグで、
     * 通常の商品検索（愛車ガレージのカスタム記録）では使わない。
     * 説明文は数KBあり、通常用途には不要なため。
     *
     * $respectBreaker=false のときだけ、429後の休止（ブレーカー）を無視して叩きにいく。
     * 明示的な再試行（fitment:probe のバックオフ）専用。画面からの呼び出しは既定の true のまま。
     *
     * $page は2ページ目以降を取りたいときに渡す（楽天は page、Yahoo! は start に変換）。
     * 除外語でふるった結果が足りないときの補充用。
     *
     * $maxWait を渡すと、間隔制御の順番待ちの上限を既定（Web 0.5秒／CLI 60秒）から差し替える。
     * ページ描画の裏で動く取得（クリックで開いた行の商品リスト）用。既定の0.5秒では
     * 楽天1.1秒・Yahoo2.1秒の枠を一度も取れず、1リクエストで2回検索（0件→部品名だけで再検索）
     * することができないため。渡さない呼び出しの挙動は変わらない。
     *
     * ★ 'maker' はモール側がメーカー名を返したときだけ入る（Yahoo!の brand.name）。
     *   楽天の商品検索APIはメーカー名のフィールドを持たないため常に空文字になる。
     *   商品名から推測はしない（間違ったメーカーを出すほうが害が大きい）。
     *   ★ 既存のキャッシュ（10分）には 'maker' が無い配列が残っているので、
     *     読む側は必ず $p['maker'] ?? '' で受けること。
     *
     * @return array<int, array{mall:string, product_id:string, name:string, image:string, price:int, url:string, shop:string, maker:string, description?:string}>
     */
    public function searchProducts(string $keyword, int $hits = 20, bool $withDescription = false, bool $rakutenOnly = false, bool $respectBreaker = true, ?float $maxWait = null, int $page = 1): array
    {
        $page = max(1, $page);
        // 1文字トークンの結合はここ（サービスの入口）で行う。全呼び出し元に効かせるため、
        // かつキャッシュキーも正規化後の文字列で引くため（"axis z" と "axisz" を同じ枠にする）。
        $keyword = $this->sanitizeKeyword($keyword);
        if (mb_strlen($keyword) < 2) {
            // 楽天は1文字の検索語を受け付けない（400 keyword is not valid）。叩かずに空を返す。
            return [];
        }
        $hits = max(1, min($hits, 30));

        // 説明文つき／楽天のみは payload の形・中身が違うため、キャッシュキーを分ける。
        // (どちらも false のときのキーは従来と同一文字列＝既存のキャッシュがそのまま効く)
        // page は2ページ目以降だけキーに足す（1ページ目のキーは従来と同一文字列＝既存キャッシュが効く）
        $cacheKey = 'garage_product_search_'.md5(
            $keyword.'_'.$hits.($withDescription ? '_desc' : '').($rakutenOnly ? '_rkt' : '').($page > 1 ? '_p'.$page : '')
        );

        $this->lastErrors = [];

        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            // キャッシュヒット＝今回はHTTPしていないので lastErrors は空のまま
            return $cached;
        }

        // 各モールAPIの関連度順を尊重してマージ（楽天→Yahoo）。
        // ★価格昇順ソートは廃止する：Yahoo はジャンル絞りが無く、最安の無関係品
        //   （チェーンクリップ¥5・ドレンパッキン¥15 等）が上位に浮上し、楽天の良質な該当商品を
        //   押しのけて「おすすめ商品」枠を汚染していた（本番のオイル/バッテリー枠で誤表示が発生）。
        //   関連度順なら各モールが該当商品を上位に返すため、先頭 slice がそのまま良質候補になる。
        $results = array_merge(
            $this->searchRakuten($keyword, $hits, $withDescription, $respectBreaker, $maxWait, $page),
            // $rakutenOnly=true のときは Yahoo を叩かない。適合抽出の測定は楽天だけを集計するため、
            // 呼ぶだけ無駄なリクエストになり、楽天のレート制限に当たりやすくなる。
            $rakutenOnly ? [] : $this->searchYahoo($keyword, $hits, $respectBreaker, $maxWait, $page, $withDescription),
        );

        // キャッシュの焼き方は3通りに分ける。
        //  1) エラー無し          → 通常TTL
        //  2) エラーあるが結果あり → 短いTTL（片方のモールだけ失敗。使えるデータはある）
        //  3) エラーありで結果空   → 焼かない
        //     焼くと「取得失敗」を「0件」として配り続けるうえ、呼び出し側の再試行が
        //     キャッシュに阻まれて必ず空を返すようになる（再試行が無意味になる）。
        //     ★ここで焼かないぶんの歯止めは「空配列を焼く」ではなくブレーカー（休止フラグ）が持つ。
        //       結果をキャッシュするやり方は「取得失敗」を「0件」として配ってしまうため使わない。
        if ($this->lastErrors === []) {
            Cache::put($cacheKey, $results, self::CACHE_TTL);
        } elseif ($results !== []) {
            Cache::put($cacheKey, $results, self::CACHE_TTL_ON_ERROR);
        }

        return $results;
    }

    /**
     * 検索語を楽天が受け付ける形に整える。
     *
     * 楽天は1文字のトークンを含む検索語を 400 で弾く
     * （本番実測: keyword="axis z バッテリー" → {"error":"wrong_parameter","error_description":"keyword is not valid"}）。
     *
     * 1文字トークンは「除去」ではなく「隣へ結合」する。"axis z" の "z" は車種名の一部であり、
     * 落とすと AXIS（別車種）の商品が返ってしまうため。結合すれば "axisz" となり、
     * 楽天の全文検索は表記ゆれを吸収するので該当商品に届く。
     *
     * 結合先は原則ひとつ前のトークン。先頭が1文字のときだけ次のトークンへ寄せる（"z axis" → "zaxis"）。
     * 判定は文字種を問わない（"PCX 用 オイル" → "PCX用 オイル"）。日本語1文字だけ別扱いにする根拠が
     * 実測に無いため、規則を分けずに揃えている。
     */
    private function sanitizeKeyword(string $keyword): string
    {
        $tokens = preg_split('/[\s\x{3000}]+/u', trim($keyword), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $out = [];
        foreach ($tokens as $token) {
            if (mb_strlen($token) === 1 && $out !== []) {
                $out[count($out) - 1] .= $token;

                continue;
            }
            $out[] = $token;
        }

        // 先頭が1文字のまま残った場合は次のトークンへ結合する。
        if (count($out) >= 2 && mb_strlen($out[0]) === 1) {
            $out[1] = $out[0].$out[1];
            array_shift($out);
        }

        return implode(' ', $out);
    }

    /**
     * 楽天検索（失敗時は []）。affiliateId を渡すと itemUrl がアフィリエイトURLになる。
     *
     * $withDescription=true のときだけ itemCaption を 'description' として付与する。
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchRakuten(string $keyword, int $hits, bool $withDescription = false, bool $respectBreaker = true, ?float $maxWait = null, int $page = 1): array
    {
        $appId = config('services.rakuten.app_id');
        $accessKey = config('services.rakuten.access_key');
        if (! $appId || ! $accessKey) {
            return [];
        }

        // 休止中はAPIを叩かず空を返す。結果はキャッシュしない（休止が明けたら普通に取り直す）。
        // 迂回できるのは fitment:probe の明示的な再試行（$respectBreaker=false）だけ。
        if ($respectBreaker && $this->gate->isPaused()) {
            $this->lastErrors['rakuten'] = $this->gate->pausedReason();

            return [];
        }

        // 間隔制御はブレーカーを迂回する呼び出しにも効かせる。429を出さないための本体はこちらで、
        // ブレーカーは「それでも出てしまったとき」の後始末にすぎないため。
        if (! $this->gate->acquireSlot($maxWait)) {
            $this->lastErrors['rakuten'] = $this->gate->waitExceededReason();

            return [];
        }

        try {
            $params = [
                'applicationId' => $appId,
                'accessKey' => $accessKey,
                'keyword' => $keyword,
                'hits' => $hits,
                'format' => 'json',
                'genreId' => self::RAKUTEN_BIKE_GENRE,
                // 1ページ目は従来どおり（page=1 は既定値なので送っても結果は変わらない）
                'page' => $page,
            ];
            $affiliateId = config('services.rakuten.affiliate_id');
            if ($affiliateId) {
                $params['affiliateId'] = $affiliateId;
            }

            $response = Http::withHeaders([
                'Origin' => 'https://motohub.jp',
                'Referer' => 'https://motohub.jp',
                'User-Agent' => 'MotoHub',
            ])->timeout(self::TIMEOUT)->get(config('services.rakuten.item_search_url'), $params);

            if (! $response->successful()) {
                // 握りつぶさない。429（レート制限）を「0件」と誤読すると、
                // 検索語が悪いのかAPIが断ったのかが区別できなくなる。
                $this->lastErrors['rakuten'] = 'HTTP '.$response->status();
                $this->gate->logErrorResponse('ProductSearchService', $response->status(), $keyword, $response->body());

                // 休止させるのは429だけ。400（検索語が不正）は休んでも直らないし、
                // 検索語ごとの問題なので他の検索まで止めてしまうと害のほうが大きい。
                if ($response->status() === 429) {
                    $this->gate->pause($keyword, 'ProductSearchService');
                }

                return [];
            }

            return collect($response->json('Items') ?? [])->map(function ($wrapper) use ($withDescription) {
                $item = $wrapper['Item'] ?? $wrapper;

                return [
                    'mall' => 'rakuten',
                    'product_id' => (string) ($item['itemCode'] ?? ''),
                    'name' => (string) ($item['itemName'] ?? ''),
                    'image' => (string) ($item['mediumImageUrls'][0]['imageUrl'] ?? ''),
                    'price' => (int) ($item['itemPrice'] ?? 0),
                    'url' => (string) ($item['itemUrl'] ?? ''),
                    'shop' => (string) ($item['shopName'] ?? ''),
                    // 楽天の商品検索APIにメーカー名のフィールドは無い。推測しないので空のまま。
                    'maker' => '',
                    // 適合抽出の測定用。既定では含めない（キャプションは数KBあり通常用途では不要）。
                    // PartsController::formatRakutenItems と同じく strip_tags のみ通す。
                    // genre_id は「その商品が置かれているジャンル」。社外品の適合を
                    // パーツマップの部品に対応づけるのに使う（config/mall_part_zones.php）。
                    ...($withDescription ? [
                        'description' => strip_tags((string) ($item['itemCaption'] ?? '')),
                        'genre_id' => (string) ($item['genreId'] ?? ''),
                        'genre_name' => '',   // 楽天の商品検索APIはジャンル名を返さない
                    ] : []),
                ];
            })->filter(fn ($i) => $i['name'] !== '' && $i['url'] !== '')->values()->all();
        } catch (\Throwable $e) {
            $this->lastErrors['rakuten'] = '例外: '.$e->getMessage();
            Log::warning('ProductSearchService rakuten failed: '.$e->getMessage(), ['keyword' => $keyword]);

            return [];
        }
    }

    /**
     * Yahoo検索（失敗時は []）。URL は ValueCommerce で自前ラップしてアフィリエイト化する。
     *
     * $withDescription=true のときだけ description を付与する（楽天の itemCaption と同じ扱い）。
     * 適合データの抽出（parts:mall-fitments）専用で、通常の商品検索では付けない
     * （説明文は数KBあり、画面には使わないため）。
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchYahoo(string $keyword, int $hits, bool $respectBreaker = true, ?float $maxWait = null, int $page = 1, bool $withDescription = false): array
    {
        $clientId = config('services.yahoo_shopping.client_id');
        if (! $clientId) {
            return [];
        }

        // ブレーカーはモール単位。楽天が休止していても Yahoo は叩く（逆も同じ）。
        // Yahoo も 429 を返すため、ブレーカーは共有の {@see YahooRateGate} へ切り出した
        // （PartsController::compare() 経路と休止状態を共有し、迂回を解消する）。
        if ($respectBreaker && $this->yahooGate->isPaused()) {
            $this->lastErrors['yahoo'] = $this->yahooGate->pausedReason();

            return [];
        }

        // 間隔制御（2.1秒＝公式上限 30req/分）。楽天と同じく、ブレーカーを迂回する呼び出しにも効かせる。
        if (! $this->yahooGate->acquireSlot($maxWait)) {
            $this->lastErrors['yahoo'] = $this->yahooGate->waitExceededReason();

            return [];
        }

        try {
            // sort は指定しない＝Yahoo 既定の関連度（-score）順。
            // ★以前の '+price'（価格昇順）は最安の無関係品を上位に押し上げ、おすすめ枠を汚染していた。
            $response = Http::timeout(self::TIMEOUT)->get(self::YAHOO_URL, [
                'appid' => $clientId,
                'query' => $keyword,
                'results' => $hits,
                // Yahoo! はページ番号ではなく「何件目から」で指定する（1始まり）
                'start' => ($page - 1) * $hits + 1,
            ]);

            if (! $response->successful()) {
                // 楽天と同じ理由で握りつぶさない（0件と取得失敗を区別できるようにする）。
                $this->lastErrors['yahoo'] = 'HTTP '.$response->status();
                Log::warning('ProductSearchService yahoo がエラー応答', [
                    'status' => $response->status(),
                    'keyword' => $keyword,
                ]);

                if ($response->status() === 429) {
                    $this->yahooGate->pause($keyword, 'ProductSearchService');
                }

                return [];
            }

            $vcSid = config('services.yahoo_shopping.valuecommerce_sid');
            $vcPid = config('services.yahoo_shopping.valuecommerce_pid');

            return collect($response->json('hits') ?? [])->map(function ($item) use ($vcSid, $vcPid, $withDescription) {
                $url = (string) ($item['url'] ?? '');
                if ($vcSid && $vcPid && $url !== '') {
                    $url = 'https://ck.jp.ap.valuecommerce.com/servlet/referral?sid='.$vcSid
                        .'&pid='.$vcPid
                        .'&vc_url='.urlencode($url);
                }

                return [
                    'mall' => 'yahoo',
                    'product_id' => (string) ($item['code'] ?? ''),
                    'name' => (string) ($item['name'] ?? ''),
                    'image' => (string) ($item['image']['medium'] ?? $item['image']['small'] ?? ''),
                    'price' => (int) ($item['price'] ?? 0),
                    'url' => $url,
                    'shop' => (string) ($item['seller']['name'] ?? ''),
                    // Yahoo! は brand.name でメーカー名を返す（例「NGK」）。無い商品もある。
                    'maker' => (string) ($item['brand']['name'] ?? ''),
                    // 適合抽出の測定・取り込み用。既定では含めない（楽天の itemCaption と同じ扱い）。
                    // Yahoo!はジャンル名も返すので一緒に持つ（対応表を書くときに読む）
                    ...($withDescription ? [
                        'description' => strip_tags((string) ($item['description'] ?? '')),
                        'genre_id' => (string) ($item['genreCategory']['id'] ?? ''),
                        'genre_name' => (string) ($item['genreCategory']['name'] ?? ''),
                    ] : []),
                ];
            })->filter(fn ($i) => $i['name'] !== '' && $i['url'] !== '')->values()->all();
        } catch (\Throwable $e) {
            $this->lastErrors['yahoo'] = '例外: '.$e->getMessage();
            Log::warning('ProductSearchService yahoo failed: '.$e->getMessage(), ['keyword' => $keyword]);

            return [];
        }
    }
}
