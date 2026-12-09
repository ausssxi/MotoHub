<?php

declare(strict_types=1);

namespace App\Services\Parts\Ebay;

use App\Support\EbayRateGate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * eBay Browse API のクライアント（OAuth client credentials）。
 *
 * ★ 叩くのは2つだけ：
 *     GET /buy/browse/v1/item_summary/search … キーワード＋カテゴリ＋適合で検索
 *     GET /buy/browse/v1/item/{item_id}      … mpn / brand / localizedAspects を取る
 * ★ 呼び出しは必ず EbayRateGate を通す（間隔制御と429ブレーカー）。
 * ★ 応答は「そのまま」返す。何を保存するかの判断は EbayCandidateCollector 側に置く
 *   （保存してよい項目の線引きを1か所にまとめるため）。
 */
final class EbayBrowseClient implements BrowseSource
{
    private const PRODUCTION_BASE = 'https://api.ebay.com';

    private const SANDBOX_BASE = 'https://api.sandbox.ebay.com';

    /** アプリトークンのキャッシュキー。環境とIDが変わったら別のキーになる。 */
    private const TOKEN_KEY_PREFIX = 'ebay:app_token:v1:';

    private const TIMEOUT = 20;

    /**
     * 「このカテゴリは適合（fitment）に対応していない」と言われたら覚えておくキー。
     * 毎回ムダに400を食わないよう、しばらく適合フィルタを付けない。
     */
    private const NO_FITMENT_KEY_PREFIX = 'ebay:no_fitment:v1:';

    private const NO_FITMENT_TTL = 86400;

    /** eBayが適合非対応のカテゴリに返すエラー番号 */
    private const ERROR_NO_FITMENT = 12506;

    /** getItems が一度に受け付ける出品の数（eBayの仕様） */
    private const MAX_ITEMS_PER_CALL = 20;

    /**
     * まとめ取り（getItems）が使えないキーセットだと分かったら覚えておくキー。
     * 2026-12-05 時点の本番キーは 403 Access denied（errorId 1100）だった。
     */
    private const NO_BULK_KEY_PREFIX = 'ebay:no_bulk_items:v1:';

    private const NO_BULK_TTL = 86400;

    /** 「その出品は無い」を表すエラー番号（終了・削除） */
    private const ITEM_NOT_FOUND_ERRORS = [11000, 11001];

    /**
     * 直近のエラー（画面に出すため。ログを見に行かなくて済むように）。
     *
     * @var array{status: int, errors: array<int, string>, ids: array<int, int>}|null
     */
    private ?array $lastError = null;

    public function __construct(private readonly EbayRateGate $gate) {}

    /** 認証情報が揃っているか（揃っていなければモックに切り替える）。 */
    public function hasCredentials(): bool
    {
        return trim((string) config('services.ebay.client_id')) !== ''
            && trim((string) config('services.ebay.client_secret')) !== '';
    }

    /**
     * 叩く環境。production と書いてあるときだけ本番、それ以外は sandbox。
     * ★ 綴り違いや別の値（Dev ID の貼り間違い等）で、うっかり本番を叩かないため。
     */
    public function environment(): string
    {
        return strtolower(trim((string) config('services.ebay.env'))) === 'production'
            ? 'production'
            : 'sandbox';
    }

    public function label(): string
    {
        return 'eBay Browse API（'.$this->environment().'）';
    }

    public function isLive(): bool
    {
        return true;
    }

    public function search(string $query, ?string $categoryId = null, array $compatibility = [], int $limit = 20, int $offset = 0, ?string $filter = null): array
    {
        $params = [
            'q' => $query,
            'limit' => max(1, min(200, $limit)),
            'offset' => max(0, $offset),
        ];

        if ($categoryId !== null && $categoryId !== '') {
            $params['category_ids'] = $categoryId;
        }

        // Browse API の filter（例 'conditions:{NEW},itemLocationCountry:JP'）。
        // ★ 渡されたときだけ付ける。既存の呼び出し（null）は今までと同じパラメータになる。
        if ($filter !== null && trim($filter) !== '') {
            $params['filter'] = trim($filter);
        }

        // 適合（Year/Make/Model）。eBayの仕様で category_ids と一緒のときだけ効く。
        // ★ 「適合に対応していないカテゴリ」と分かっているあいだは付けない（400になるだけなので）
        $filter = $this->compatibilityFilter($compatibility);
        $skippedCompatibility = false;
        if ($filter !== null && isset($params['category_ids'])) {
            if ($this->fitmentUnsupported((string) $params['category_ids'])) {
                $skippedCompatibility = true;
            } else {
                $params['compatibility_filter'] = $filter;
            }
        }

        $this->lastError = null;
        $json = $this->get('/buy/browse/v1/item_summary/search', $params, 'search:'.$query);

        // 「このカテゴリは適合に対応していない」と言われたら覚えておく
        if ($json === null
            && isset($params['compatibility_filter'], $params['category_ids'])
            && in_array(self::ERROR_NO_FITMENT, $this->lastError['ids'] ?? [], true)) {
            Cache::put(self::NO_FITMENT_KEY_PREFIX.$params['category_ids'], true, self::NO_FITMENT_TTL);
        }

        return [
            'items' => is_array($json['itemSummaries'] ?? null) ? $json['itemSummaries'] : [],
            'total' => isset($json['total']) ? (int) $json['total'] : null,
            'warnings' => is_array($json['warnings'] ?? null) ? $json['warnings'] : [],
            'params' => $params,
            // ★ json が null＝呼べていない（認証・レート・通信・400）。0件とは別物として扱う
            'ok' => $json !== null,
            'error' => $this->lastError,
            // 適合に対応していないカテゴリと分かっているので、最初から付けなかった
            'compatibility_skipped' => $skippedCompatibility,
        ];
    }

    /**
     * 共通ヘッダー。
     *
     * ★ EPN（eBay Partner Network）のキャンペーンIDがあれば X-EBAY-C-ENDUSERCTX に付ける。
     *   付けると応答に itemAffiliateWebUrl が入る。IDはログにも画面にも出さない。
     *
     * @return array<string, string>
     */
    private function headers(): array
    {
        $headers = [
            'X-EBAY-C-MARKETPLACE-ID' => (string) config('services.ebay.marketplace', 'EBAY_US'),
            // 外部サイトへ出すときの作法。連絡先を入れる
            'User-Agent' => 'MotoHub/1.0 (+https://motohub.jp; info@motohub.jp)',
        ];

        $campaignId = trim((string) config('services.ebay.epn_campaign_id'));
        if ($campaignId !== '') {
            $headers['X-EBAY-C-ENDUSERCTX'] = 'affiliateCampaignId='.$campaignId;
        }

        return $headers;
    }

    /** 今日の呼び出し数を数える（日次枠の目安。キーは環境ごと・日ごと）。 */
    private function countCall(): void
    {
        $key = $this->callCounterKey();

        // 無ければ作ってから増やす（明日の 00:00 すぎに自然に消える長さで持つ）
        Cache::add($key, 0, 60 * 60 * 36);
        Cache::increment($key);
    }

    private function callCounterKey(): string
    {
        return 'ebay:api_calls:v1:'.$this->environment().':'.now()->format('Y-m-d');
    }

    /** このカテゴリは適合（fitment）に対応していないと分かっているか。 */
    private function fitmentUnsupported(string $categoryId): bool
    {
        return (bool) Cache::get(self::NO_FITMENT_KEY_PREFIX.$categoryId, false);
    }

    /**
     * 認証と疎通の確認。トークンが取れるかだけを見る（検索はしない）。
     * ★ キー・トークンは返さない。返すのは eBay のエラー種別と説明だけ。
     */
    public function checkConnection(): array
    {
        if (! $this->hasCredentials()) {
            return ['ok' => false, 'status' => null, 'message' => 'EBAY_CLIENT_ID / EBAY_CLIENT_SECRET が設定されていません。'];
        }

        if ($this->gate->isPaused()) {
            return ['ok' => false, 'status' => 429, 'message' => $this->gate->pausedReason()];
        }

        if (! $this->gate->acquireSlot()) {
            return ['ok' => false, 'status' => null, 'message' => '順番待ちが長すぎるため中止しました。'];
        }

        $response = Http::asForm()
            ->withBasicAuth(trim((string) config('services.ebay.client_id')), trim((string) config('services.ebay.client_secret')))
            ->timeout(self::TIMEOUT)
            ->post($this->baseUrl().'/identity/v1/oauth2/token', [
                'grant_type' => 'client_credentials',
                'scope' => 'https://api.ebay.com/oauth/api_scope',
            ]);

        if ($response->successful() && (string) ($response->json('access_token') ?? '') !== '') {
            return ['ok' => true, 'status' => $response->status(), 'message' => 'OK'];
        }

        $error = trim((string) ($response->json('error') ?? ''));
        $description = trim((string) ($response->json('error_description') ?? ''));

        return [
            'ok' => false,
            'status' => $response->status(),
            'message' => trim($error.' '.$description) ?: mb_substr($response->body(), 0, 200),
        ];
    }

    public function getItem(string $itemId): ?array
    {
        return $this->fetchItem($itemId)['item'];
    }

    /**
     * 出品1件を取りに行き、結果の種類まで返す。
     *
     * ★ 「終了した出品」と「こちらの都合で取れなかった」を区別するために要る。
     *   404 は終了・削除＝表示をやめる合図。429や通信エラーは次回に回す（消さない）。
     */
    public function fetchItem(string $itemId): array
    {
        if (trim($itemId) === '') {
            return ['ok' => false, 'status' => null, 'gone' => false, 'item' => null];
        }

        $this->lastError = null;
        $item = $this->get('/buy/browse/v1/item/'.rawurlencode($itemId), [], 'item:'.$itemId);
        $status = $this->lastError['status'] ?? null;

        return [
            'ok' => $item !== null,
            'status' => $status,
            // 404/410＝eBayに無い（終了・削除）。これだけを「終了」と見なす
            'gone' => in_array($status, [404, 410], true),
            'item' => $item,
        ];
    }

    /**
     * 出品を最大20件まとめて取りに行く（GET /buy/browse/v1/item/?item_ids=...）。
     *
     * ★ eBayの仕様で一度に指定できるのは20件まで。
     * ★ 「無い」と言われた出品だけを gone に入れる。判断がつかないものは unknown にして、
     *   呼び出し側で1件ずつ確かめ直す（まとめ取りの取りこぼしで消してしまわないため）。
     */
    public function fetchItems(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_filter(array_map('trim', $itemIds))));
        $itemIds = array_slice($itemIds, 0, self::MAX_ITEMS_PER_CALL);

        if ($itemIds === []) {
            return ['ok' => true, 'items' => [], 'gone' => [], 'unknown' => [], 'denied' => false, 'status' => null];
        }

        // ★ まとめ取りが使えないキーセットだと分かっているあいだは、呼ばずに諦める
        //   （毎回403を1回食うのは無駄なので）。呼び出し側が1件ずつに切り替える。
        if ($this->bulkDenied()) {
            return ['ok' => false, 'items' => [], 'gone' => [], 'unknown' => $itemIds, 'denied' => true, 'status' => 403];
        }

        $this->lastError = null;
        $json = $this->get('/buy/browse/v1/item', ['item_ids' => implode(',', $itemIds)], 'items:'.count($itemIds).'件');

        if ($json === null) {
            $status = $this->lastError['status'] ?? null;

            // 403（Access denied / errorId 1100）＝ このアプリに getItems の権限が無い。
            // eBayの承認が下りるまでは1件ずつ取るしかないので、覚えておく。
            $denied = $status === 403;
            if ($denied) {
                Cache::put(self::NO_BULK_KEY_PREFIX.$this->environment(), true, self::NO_BULK_TTL);
                Log::info('EbayBrowseClient getItems（まとめ取り）が使えないため、1件ずつ確認に切り替えます', [
                    'status' => $status,
                ]);
            }

            return [
                'ok' => false,
                'items' => [],
                'gone' => [],
                'unknown' => $itemIds,
                'denied' => $denied,
                'status' => $status,
            ];
        }

        $items = [];
        foreach ($json['items'] ?? [] as $item) {
            if (is_array($item) && isset($item['itemId'])) {
                $items[(string) $item['itemId']] = $item;
            }
        }

        // eBayは取れなかった出品を warnings で返す。「無い」と明言されたものだけ gone にする
        $gone = [];
        foreach ($json['warnings'] ?? [] as $warning) {
            $notFound = in_array((int) ($warning['errorId'] ?? 0), self::ITEM_NOT_FOUND_ERRORS, true)
                || str_contains(strtolower((string) ($warning['message'] ?? '')), 'not found');

            if (! $notFound) {
                continue;
            }

            foreach ($warning['parameters'] ?? [] as $parameter) {
                if (in_array(strtolower((string) ($parameter['name'] ?? '')), ['item_id', 'item_ids'], true)) {
                    foreach (explode(',', (string) ($parameter['value'] ?? '')) as $id) {
                        $id = trim($id);
                        if ($id !== '') {
                            $gone[] = $id;
                        }
                    }
                }
            }
        }

        $unknown = array_values(array_diff($itemIds, array_keys($items), $gone));

        return [
            'ok' => true,
            'items' => $items,
            'gone' => array_values(array_intersect($itemIds, $gone)),
            'unknown' => $unknown,
            'denied' => false,
            'status' => 200,
        ];
    }

    /** まとめ取り（getItems）が使えないと分かっているか。 */
    public function bulkDenied(): bool
    {
        return (bool) Cache::get(self::NO_BULK_KEY_PREFIX.$this->environment(), false);
    }

    /** 今日この環境で何回APIを叩いたか（日次枠を焦がさないための目安）。 */
    public function callsToday(): int
    {
        return (int) Cache::get($this->callCounterKey(), 0);
    }

    /**
     * アプリトークン。期限が切れる少し前までキャッシュする。
     * 取れなければ null（呼び出し側は空を返すだけで、画面もバッチも落とさない）。
     */
    public function token(): ?string
    {
        if (! $this->hasCredentials()) {
            return null;
        }

        $clientId = trim((string) config('services.ebay.client_id'));
        $secret = trim((string) config('services.ebay.client_secret'));
        $key = self::TOKEN_KEY_PREFIX.$this->environment().':'.sha1($clientId.'|'.$secret);

        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        if (! $this->gate->acquireSlot()) {
            return null;
        }

        $this->countCall();

        $response = Http::asForm()
            ->withBasicAuth($clientId, $secret)
            ->timeout(self::TIMEOUT)
            ->post($this->baseUrl().'/identity/v1/oauth2/token', [
                'grant_type' => 'client_credentials',
                'scope' => 'https://api.ebay.com/oauth/api_scope',
            ]);

        if (! $response->successful()) {
            $this->gate->logErrorResponse('EbayBrowseClient', $response->status(), 'oauth token', $response->body());

            return null;
        }

        $token = (string) ($response->json('access_token') ?? '');
        $expires = (int) ($response->json('expires_in') ?? 0);
        if ($token === '') {
            return null;
        }

        // 期限ぎりぎりで使って失敗しないよう、60秒手前で切る
        Cache::put($key, $token, max(60, $expires - 60));

        return $token;
    }

    /**
     * 適合フィルタ（"Year:1975,Make:Suzuki,Model:GT750"）。材料が足りなければ null。
     *
     * @param  array{year?: string, make?: string, model?: string}  $compatibility
     */
    private function compatibilityFilter(array $compatibility): ?string
    {
        $parts = [];
        foreach (['Year' => 'year', 'Make' => 'make', 'Model' => 'model'] as $label => $key) {
            $value = trim((string) ($compatibility[$key] ?? ''));
            if ($value !== '') {
                $parts[] = $label.':'.$value;
            }
        }

        // Make と Model が揃っていないと、eBay側でフィルタとして成立しない
        return count($parts) >= 2 ? implode(',', $parts) : null;
    }

    /**
     * GET 1本。レートゲート → トークン → 送信。失敗は null。
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function get(string $path, array $params, string $what): ?array
    {
        if ($this->gate->isPaused()) {
            return null;
        }

        $token = $this->token();
        if ($token === null) {
            return null;
        }

        if (! $this->gate->acquireSlot()) {
            return null;
        }

        $this->countCall();

        $response = Http::withToken($token)
            ->withHeaders($this->headers())
            ->timeout(self::TIMEOUT)
            ->get($this->baseUrl().$path, $params);

        if ($response->status() === 429) {
            $this->gate->pause('EbayBrowseClient', $what);
            $this->lastError = ['status' => 429, 'errors' => [$this->gate->pausedReason()], 'ids' => []];

            return null;
        }

        if (! $response->successful()) {
            $this->gate->logErrorResponse('EbayBrowseClient', $response->status(), $what, $response->body());
            // ★ 画面にも出せるよう、eBayの errors[] を取り出して持っておく
            $this->lastError = $this->parseError($response->status(), $response->json(), $response->body());

            return null;
        }

        $json = $response->json();

        return is_array($json) ? $json : null;
    }

    /**
     * eBayのエラー応答を、画面に出せる形にする。
     * 例: {"errors":[{"errorId":12506,"message":"The category ID submitted does not support fitment."}]}
     *
     * @param  mixed  $json
     * @return array{status: int, errors: array<int, string>, ids: array<int, int>}
     */
    private function parseError(int $status, $json, string $body): array
    {
        $messages = [];
        $ids = [];

        foreach ((is_array($json) ? $json['errors'] ?? [] : []) as $error) {
            $ids[] = (int) ($error['errorId'] ?? 0);
            $messages[] = trim('['.($error['errorId'] ?? '-').'] '
                .($error['message'] ?? '').' '.($error['longMessage'] ?? ''));
        }

        if ($messages === []) {
            $messages[] = mb_substr($body, 0, 200);
        }

        return ['status' => $status, 'errors' => $messages, 'ids' => $ids];
    }

    private function baseUrl(): string
    {
        return $this->environment() === 'production' ? self::PRODUCTION_BASE : self::SANDBOX_BASE;
    }
}
