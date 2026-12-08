<?php

declare(strict_types=1);

namespace App\Services\RentalGarage\Scrapers;

use Illuminate\Support\Sleep;
use Symfony\Component\DomCrawler\Crawler;

/**
 * スペースプラス（株式会社ランドピア）バイクコンテナ スクレイパー。
 *
 * 対象は「バイクコンテナ」だけ。トランクルーム／コンテナトランク一般（search_container）は辿らない。
 *   ハブ:     https://www.spaceplus.jp/result/search_bike/
 *   都道府県: https://www.spaceplus.jp/result/search_bike/{都道府県コード2桁}/
 *   拠点:     https://www.spaceplus.jp/result/{拠点ID}/
 *
 * 実HTML構造（2026-12-08 時点で確認）:
 *   ハブ/都道府県ページ
 *     ・都道府県リンク = <a href="/result/search_bike/13/">東京都（29件）</a>
 *       ★ 市区町村リンク（/result/search_bike/13/103/ ＝2セグメント）は辿らない。
 *         拠点との対応が書かれておらず、辿っても得るものが無い（リクエストだけ増える）。
 *     ・拠点一覧はHTMLの表ではなく、Googleマップ用のJS配列にだけ入っている：
 *         var locations = [["スペースプラスバイクコンテナ堀切", 35.74…, 139.82…, "2531/"], …]
 *       → [0]=拠点名 / [3]=拠点ID。件数はページ見出しの件数と一致する。
 *     ・住所・料金はこのページに無い（「丁目」0件・「円」0件）。住所は拠点ページにしかない。
 *   拠点ページ
 *     ・<p>〒124-0006<br>東京都葛飾区堀切4-14-9<br><br>◇近辺現場情報◇…</p>
 *       → 〒 の次の <br> から次のタグまでが住所。
 *
 * ★ 取るのは事実だけ: 拠点名 / 住所 / 都道府県 / 拠点ページURL ＋ 24時間出入り（is_24h）。
 *   画像・料金・説明文はコピーしない。郵便番号と「舗装」アイコンも、ページには出ているが保存しない。
 *   足すときは相談してから。
 * ★ is_24h は「24時間利用可能」アイコンがあるときだけ true。無い場合は false ではなく
 *   キーを置かない（＝不明 null のまま）。このサイトは「ある設備だけ」アイコンを出すため。
 * ★ 緯度経度は locations に入っているが使わない。座標は自前のジオコーディング
 *   （rental_garage:geocode ＝ 国土地理院）で付ける。そのため行に geocode_status を含めず、
 *   新規作成時はDB既定の 'pending' のままにする（'source' を付けると geocode 対象外になる）。
 * ★ robots.txt は存在しない（404 ＝ Disallow の指定なし。2026-12-08 確認）。
 * ★ 1リクエストごとに3秒空ける（throttle を override）。並列リクエストは投げない。
 */
final class SpacePlusBikeScraper extends AbstractRentalGarageScraper
{
    private const BASE = 'https://www.spaceplus.jp';

    private const HUB_URL = self::BASE.'/result/search_bike/';

    private const OPERATOR = 'スペースプラス';

    public function key(): string
    {
        return 'spaceplus';
    }

    public function label(): string
    {
        return self::OPERATOR;
    }

    /** 1リクエストごとの待機（秒）。基底は1秒だが、この社は拠点ページを1件ずつ辿るため長めにとる。 */
    private const THROTTLE_SECONDS = 3;

    /**
     * 1リクエストにつき3秒空ける（基底は1秒）。
     * 拠点ページを1件ずつ辿るためリクエスト数が三桁になる。相手サーバーへの配慮として長めにとる。
     *
     * ★ Sleep ファサード経由にしてあるのは、テストで Sleep::fake() して
     *   「実時間を使わずに 3秒空けているか」を検証できるようにするため
     *   （基底 get() の sleep はリトライ用なので触らない）。
     */
    protected function throttle(): void
    {
        Sleep::for(self::THROTTLE_SECONDS)->seconds();
    }

    public function fetch(?int $limit = null): iterable
    {
        $hub = $this->get(self::HUB_URL);
        if ($hub === null) {
            return; // ハブが取れなければ何も出さない（県の一覧が分からないため）
        }

        $emitted = 0;

        foreach ($this->extractPrefectureUrls($hub) as $prefUrl) {
            $this->throttle();
            $listHtml = $this->get($prefUrl);
            if ($listHtml === null) {
                continue; // この県は飛ばす（他県は続行）
            }

            foreach ($this->extractFacilities($listHtml) as $facility) {
                $this->throttle();
                $detailHtml = $this->get($facility['source_url']);
                if ($detailHtml === null) {
                    continue; // この拠点は飛ばす
                }

                yield $this->buildRow($facility['name'], $facility['source_url'], $detailHtml);

                $emitted++;
                if ($limit !== null && $emitted >= $limit) {
                    return;
                }
            }
        }
    }

    /**
     * ハブHTMLから都道府県ページの絶対URLを重複なく取り出す（出現順）。
     * 拾うのは /result/search_bike/{2桁}/ のみ。ハブ自身（セグメント無し）と
     * 市区町村ページ（{2桁}/{3桁}/）は除く。
     *
     * @return array<int, string>
     */
    private function extractPrefectureUrls(string $html): array
    {
        $urls = [];

        (new Crawler($html))->filter('a')->each(function (Crawler $a) use (&$urls): void {
            $href = $a->attr('href') ?? '';
            if (! preg_match('#^/result/search_bike/\d{2}/$#', $href)) {
                return;
            }
            $url = self::BASE.$href;
            if (! in_array($url, $urls, true)) {
                $urls[] = $url;
            }
        });

        return $urls;
    }

    /**
     * 都道府県ページの locations 配列から 拠点名 と 拠点ページURL を取り出す。
     * 緯度経度（[1] [2]）は意図的に捨てる。
     *
     * @return array<int, array{name: string, source_url: string}>
     */
    private function extractFacilities(string $html): array
    {
        if (! preg_match('/var\s+locations\s*=\s*(\[.*?\]);/s', $html, $m)) {
            return []; // 配列が無い＝掲載0件、または構造が変わった
        }

        $decoded = json_decode($m[1], true);
        if (! is_array($decoded)) {
            return [];
        }

        $items = [];
        foreach ($decoded as $row) {
            if (! is_array($row) || ! isset($row[0], $row[3])) {
                continue;
            }

            $name = $this->normalizeText((string) $row[0]);
            // 「2531/」のような相対指定。前後のスラッシュを落としてIDだけ残す。
            $id = trim((string) $row[3], '/ ');
            if ($name === '' || ! preg_match('/^\d+$/', $id)) {
                continue;
            }

            $items[] = [
                'name' => $name,
                // 末尾スラッシュ付きで固定する（source_url は取り込みの突合キー。表記を揺らさない）
                'source_url' => self::BASE.'/result/'.$id.'/',
            ];
        }

        return $items;
    }

    /**
     * 拠点ページから住所を取り、rental_garages 用の1行を組む。
     *
     * 住所が読めなかった場合も行は返す（dry-run の「欠落」として人の目に出すため。
     * 黙って落とすと、構造が変わったときに件数が静かに減って気づけない）。
     *
     * @return array<string, mixed>
     */
    private function buildRow(string $name, string $sourceUrl, string $detailHtml): array
    {
        $address = $this->extractAddress($detailHtml);

        $row = [
            'name' => $name,
            'operator' => self::OPERATOR,
            // バイクコンテナは屋外型のコンテナ（公式の分類）。一覧・地図のピンは「屋外コンテナ」になる。
            'garage_type' => 'container',
            'address' => $address,
            'prefecture' => $address !== '' ? $this->extractPrefecture($address) : null,
            'city' => $address !== '' ? $this->extractCity($address) : null,
            // 送客先は素の拠点ページURL（事実）。アフィリエイトへの差し替えは表示側で行う。
            'website_url' => $sourceUrl,
            'source_url' => $sourceUrl,
            'is_active' => true,
            // ★ 料金・サイズ・説明文・画像は入れない。
            //   既存行を更新するときに値を消さないため、キー自体を置かない。
        ];

        // 24時間出入り: 設備アイコンに「24時間利用可能」があるときだけ true を入れる。
        // ★ アイコンが無い場合は false ではなく「キーを置かない」＝不明(null)のまま。
        //   このサイトは「ある設備だけ」アイコンを出す作りで、無いことの表明ではないため
        //   （画面側も null は行ごと非表示にする）。
        if ($this->has24hIcon($detailHtml)) {
            $row['is_24h'] = true;
        }

        return $row;
    }

    /**
     * 拠点ページの設備アイコンに「24時間利用可能」があるか。
     * 実HTML: <ul id="icon_list"><li><img ... title="24時間利用可能" alt="24時間利用可能"></li></ul>
     * title / alt のどちらかに入っていれば true（画像ファイル名には依存しない）。
     */
    private function has24hIcon(string $html): bool
    {
        $icons = (new Crawler($html))->filter('#icon_list img');
        if ($icons->count() === 0) {
            return false;
        }

        foreach ($icons as $img) {
            $text = ($img->getAttribute('title') ?? '').' '.($img->getAttribute('alt') ?? '');
            if (str_contains($text, '24時間')) {
                return true;
            }
        }

        return false;
    }

    /**
     * 拠点ページHTMLから住所を取り出す。「〒123-4567<br>東京都…」の <br> 直後からタグまで。
     * 取れなければ空文字。
     */
    private function extractAddress(string $html): string
    {
        if (! preg_match('/〒\s*\d{3}-?\d{4}\s*<br\s*\/?>\s*([^<]+)/u', $html, $m)) {
            return '';
        }

        // ジオコーディング精度のための正規化は共通処理に委譲（AddressNormalizer）。
        return $this->normalizeAddress($this->normalizeText($m[1]));
    }
}
