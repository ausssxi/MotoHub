<?php

declare(strict_types=1);

namespace App\Services\RentalGarage\Scrapers;

use App\Services\Parking\AddressParser;
use App\Support\AddressNormalizer;
use App\Support\JapanCityPrefecture;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * レンタルガレージ事業者スクレイパーの共通基盤。
 * 社ごとの実装は fetch() で rental_garages 用の配列を1件ずつ yield する。
 *
 * ネットワーク・リトライ・住所/料金パースの共通処理をここに集約し、
 * 各社サブクラスはセレクタとフィールド抽出に専念できるようにする。
 */
abstract class AbstractRentalGarageScraper
{
    // 必ずこの UA を送る（ブラウザ偽装はしない）。
    // ★ 連絡先（メール）を必ず含める。相手サイトから見て誰が取得しているか分かるようにするため
    //   （CLAUDE.md「外部サイトを取得するときの作法」）。全社共通でこの値を使う。
    protected const USER_AGENT = 'MotoHub/1.0 (+https://motohub.jp; info@motohub.jp)';

    // リトライ設定（FetchPois::fetchRegion と同流儀）。
    protected const MAX_RETRIES = 3;

    protected const RETRY_BACKOFF = [5, 15, 45]; // 秒（リトライ1/2/3回目の待機）

    protected const RETRYABLE_STATUSES = [429, 502, 503, 504];

    /**
     * 市区町村抽出に使う共通パーサ。コンストラクタDIが無いクラス構成のため遅延生成してキャッシュする。
     * shops / parkings / stations と同じ App\Services\Parking\AddressParser を共有する。
     */
    private ?AddressParser $addressParser = null;

    /** スクレイパー識別子（config/rental_garages.php のキーと一致）。例: 'inaba' */
    abstract public function key(): string;

    /** 表示名。例: 'イナバボックス' */
    abstract public function label(): string;

    /**
     * rental_garages に入れる配列を1件ずつ yield するジェネレータ。
     *
     * @return iterable<int, array<string, mixed>>
     */
    abstract public function fetch(?int $limit = null): iterable;

    /**
     * HTML を取得。429/502/503/504 と接続タイムアウトは指数バックオフでリトライ（最大 MAX_RETRIES 回）。
     * 429 以外の 4xx（Not Found 等）は即失敗して null。取得できなければ null。
     */
    protected function get(string $url): ?string
    {
        for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
            try {
                // connectTimeout: 接続確立の上限。timeout: 応答完了までの上限。
                // 両方を明示し、応答が返らないときに永久ブロックしないようにする（イナバ側にも効く）。
                $response = Http::withHeaders(['User-Agent' => self::USER_AGENT])
                    ->connectTimeout(10)
                    ->timeout(30)
                    ->get($url);

                if ($response->successful()) {
                    return $response->body();
                }

                $status = $response->status();

                // 429 以外の 4xx はリトライしない。
                if ($status >= 400 && $status < 500 && $status !== 429) {
                    return null;
                }

                // リトライ対象外のステータス（想定外）も失敗扱い。
                if (! in_array($status, self::RETRYABLE_STATUSES, true)) {
                    return null;
                }

                if ($attempt >= self::MAX_RETRIES) {
                    return null;
                }

                sleep(self::RETRY_BACKOFF[$attempt]);
            } catch (ConnectionException $e) {
                if ($attempt >= self::MAX_RETRIES) {
                    return null;
                }

                sleep(self::RETRY_BACKOFF[$attempt]);
            }
        }

        return null;
    }

    /**
     * 1リクエストにつき最低1秒空ける（相手サーバーへの配慮）。
     */
    protected function throttle(): void
    {
        sleep(1);
    }

    /**
     * 料金テキストから [min, max] を取り出す。
     * 「8,800円～16,500円」→ [8800, 16500] / 「8,800円」→ [8800, null] / 取れなければ [null, null]。
     *
     * @return array{0: int|null, 1: int|null}
     */
    protected function parseFee(string $text): array
    {
        if ($text === '') {
            return [null, null];
        }

        // 「9,900 円」「9,900円」いずれも「数字（カンマ可）＋円」で拾う。
        preg_match_all('/([0-9][0-9,]*)\s*円/u', $text, $m);
        $nums = array_map(static fn (string $n): int => (int) str_replace(',', '', $n), $m[1]);

        if (count($nums) === 0) {
            return [null, null];
        }
        if (count($nums) === 1) {
            return [$nums[0], null];
        }

        return [$nums[0], $nums[1]];
    }

    /**
     * 住所先頭に都道府県が「文字として」付いていればそれを返す。無ければ null。
     * （フォールバックはしない純粋な前方一致判定。extractCity で prefix 剥がしにも使う。）
     */
    private function matchPrefecturePrefix(string $address): ?string
    {
        if (preg_match('/^(東京都|北海道|(?:京都|大阪)府|.{2,3}県)/u', $address, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * 住所から都道府県を得る。先頭に都道府県表記があればそれ、無ければ
     * 政令市・23区の市区名から引く（岡山市…等、市名始まり表記の救済）。取れなければ null。
     */
    protected function extractPrefecture(string $address): ?string
    {
        $literal = $this->matchPrefecturePrefix($address);
        if ($literal !== null) {
            return $literal;
        }

        // 「岡山市北区…」のように都道府県が省略された市区名始まりを救済。
        return JapanCityPrefecture::fromCity($address);
    }

    /**
     * 住所から市区町村を抜く。取れなければ null。
     *
     * 旧実装の自前正規表現は第2候補が非貪欲なため「名古屋市名東区…」で最初の「市」で止まり、
     * 政令市の区を取り落としていた。shops / parkings / stations と共有の AddressParser は
     * 第1候補が /^(.+?市.+?区)/ で政令市＋区を最優先に拾うため、これに委譲して統一する。
     */
    protected function extractCity(string $address): ?string
    {
        $city = $this->addressParser()->parse($address)['city'];

        return $city !== '' ? $city : null;
    }

    /** AddressParser を遅延生成してキャッシュする（コンストラクタDIが無い構成のため）。 */
    private function addressParser(): AddressParser
    {
        return $this->addressParser ??= new AddressParser;
    }

    /**
     * 店舗名の先頭に事業者名を補って表記を揃える（例「北長瀬店」→「イナバボックス北長瀬店」）。
     * 一覧HTMLが事業者名を省く物件がまれにあるため。既に事業者名を含む名前には付け足さない。
     */
    protected function ensureOperatorPrefix(string $name, string $operator): string
    {
        if ($name === '' || $operator === '') {
            return $name;
        }
        if (str_contains($name, $operator)) {
            return $name;
        }

        return $operator.$name;
    }

    /**
     * 全角空白・改行・連続空白を正規化して trim。
     */
    protected function normalizeText(string $s): string
    {
        $s = str_replace("\u{3000}", ' ', $s); // 全角空白→半角
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s; // 改行・連続空白→単一空白

        return trim($s);
    }

    /**
     * 店舗名の先頭に付く【…】ブロック（開店予定日などの注記）を切り離す。
     * 例「【2026年8月下旬OPEN予定】イナバボックス蓮田黒浜店」
     *   → ['name' => 'イナバボックス蓮田黒浜店', 'annotation' => '2026年8月下旬OPEN予定']
     *
     * ※ 全角【】・半角[]・全角［］に対応。先頭に無い括弧には触れない（^ アンカー必須）。
     *
     * @return array{name: string, annotation: string|null}
     */
    protected function splitNameAnnotation(string $rawName): array
    {
        $name = $this->normalizeText($rawName);

        // 先頭の括弧ブロックのみ。中身を捕捉し、括弧ごと除去する。
        if (preg_match('/^\s*[【\[［](.*?)[】\]］]\s*/u', $name, $m)) {
            $annotation = $this->normalizeText($m[1]);
            $name = $this->normalizeText(preg_replace('/^\s*[【\[［].*?[】\]］]\s*/u', '', $name) ?? $name);

            return [
                'name' => $name,
                'annotation' => $annotation !== '' ? $annotation : null,
            ];
        }

        return ['name' => $name, 'annotation' => null];
    }

    /**
     * ジオコーディング精度を上げるための住所正規化。
     * ロジックは App\Support\AddressNormalizer に集約（GeocodeRentalGarages の重複判定と共有するため）。
     */
    protected function normalizeAddress(string $address): string
    {
        return AddressNormalizer::normalize($address);
    }

    /**
     * URL からクエリ文字列・フラグメントを除去して正規化（source_url を updateOrCreate キーにするため）。
     */
    protected function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        if (($hash = strpos($url, '#')) !== false) {
            $url = substr($url, 0, $hash);
        }
        if (($q = strpos($url, '?')) !== false) {
            $url = substr($url, 0, $q);
        }

        return $url;
    }
}
