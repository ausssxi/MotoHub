<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\RentalGarage;
use App\Support\AddressNormalizer;
use App\Support\JapanCityPrefecture;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * rental_garages のジオコーディング（精度優先）。
 *
 * ★重要（実測に基づく設計）:
 *   共有の GsiGeocodingService は geocode(prefecture, city, address) が pref+city を必ず前置するが、
 *   本テーブルの address は既に「愛知県名古屋市…」のフル住所を保持しているため二重前置になり、
 *   GSI が「愛知県名古屋市」等の代表点（市役所）に丸まってしまう（多数の重複座標の原因）。
 *   → 本コマンドでは GSI エンドポイントを直接叩き、フル住所をそのまま渡す。加えて title を見て
 *     「市区町村どまりの代表点」を弾く。GsiGeocodingService は他機能が使うため変更しない。
 *
 * ★なぜ GsiGeocodingService を経由しないか（将来「統一」しないための注意・2026-08-11 追記）:
 *   1. forward は GSI のみという要件は充足済み。本コマンドは GsiGeocodingService と同一の GSI
 *      エンドポイント（msearch.gsi.go.jp/AddressSearch）を叩いており、Nominatim/OSM/Google は不使用。
 *   2. サービスへ委譲すると isRepresentativeTitle 相当の代表点棄却が失われる。GsiGeocodingService の
 *      ガードは「title が県名のみ」しか弾かず、「愛知県名古屋市」等の市区中心 title（city名を含む）は
 *      通すため、番地未解決時に市区中心座標が ok として保存される（＝もっともらしく間違った座標）。
 *   3. 段2の 'approximate'（pref+city で市区中心を意図的に取得）は、city レベルのクエリを棄却する
 *      GsiGeocodingService の設計と非互換。
 *
 * ★Nominatim(OpenStreetMap)フォールバックは 2026-08-10 に完全撤去した。理由:
 *   1. 利用ポリシー違反: Nominatim は「大量データの一括ジオコーディング」を明確に禁止している。
 *      加瀬倉庫の取り込みで701件が座標未設定になっており、このまま流すと違反になる。
 *   2. 地理院のみで十分: poi:geocode で Nominatim を外し地理院のみにしたところ 220/220 件成功。
 *      GSI 単独で機能することを実測で確認済み。
 *   本コマンドは共有 GsiGeocodingService ではなく GSI エンドポイントを直接叩いているため（上記の
 *   二重前置回避のため）、2026-08-10 の GsiGeocodingService 側改善（政令市の区・ヶ/ケの表記ゆれ・
 *   郡の省略・廃止/改称自治体の対応表・浜松市の区再編）は直接は反映されない点に留意。
 */
final class GeocodeRentalGarages extends Command
{
    protected $signature = 'rental_garage:geocode
        {--retry-failed : geocode_status=failed も対象に含める}
        {--retry-approximate : geocode_status=approximate も対象に含める}
        {--force : 全レコードを対象にし、座標を破棄して引き直す}
        {--dry-run : DBに書かず、解決レベル（street/oaza/city）の内訳だけ出す}
        {--limit= : 処理件数上限}
        {--sleep=1000 : 1件ごとの待機ミリ秒（既定1秒）}';

    protected $description = 'rental_garages の住所をジオコーディングし座標を埋める（GSI→切り詰めの順・解決レベルを記録）';

    private const GSI_ENDPOINT = 'https://msearch.gsi.go.jp/address-search/AddressSearch';

    private const GSI_USER_AGENT = 'MotoHub/1.0 (+https://motohub.jp; info@motohub.jp)';

    /*
     * 解決レベル（rental_garages.geocode_level）。精度そのものを持たせ、地図の出し分けに使う。
     *   street … 番地まで解決（通常のピン）
     *   oaza   … 町字まで解決（薄いピン＋「おおよその位置」注記）
     *   city   … 市区町村どまり（地図に出さない）
     * ★ status との対応: street/oaza は 'ok'、city は 'approximate'。
     *   既存の地図API（geocode_status != 'approximate'）の意味を変えずに精度を足すため。
     */
    public const LEVEL_STREET = 'street';

    public const LEVEL_OAZA = 'oaza';

    public const LEVEL_CITY = 'city';

    // 日本の緯度経度おおよその範囲（範囲外は誤ジオコーディングとして out_of_range 扱い）。
    private const JP_LAT_MIN = 20.0;

    private const JP_LAT_MAX = 46.0;

    private const JP_LNG_MIN = 122.0;

    private const JP_LNG_MAX = 154.0;

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        $sleepMs = (int) $this->option('sleep');
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;

        // geocode_status='source'（スクレイパー提供の権威座標）は --force / --retry-* でも絶対に処理しない。
        $sourceExcluded = RentalGarage::query()->where('geocode_status', 'source')->count();

        $query = RentalGarage::query()
            ->where('geocode_status', '!=', 'source')
            ->orderBy('id');
        if (! $force) {
            $statuses = ['pending'];
            if ($this->option('retry-failed')) {
                $statuses[] = 'failed';
            }
            if ($this->option('retry-approximate')) {
                $statuses[] = 'approximate';
            }
            $query->whereIn('geocode_status', $statuses);
        }
        if ($limit !== null) {
            $query->limit($limit);
        }
        $records = $query->get();

        if ($sourceExcluded > 0) {
            $this->info("source（スクレイパー提供座標）につき除外: {$sourceExcluded} 件");
        }

        $totalTargets = $records->count();
        if ($totalTargets === 0) {
            $this->info('対象レコードなし。');

            return self::SUCCESS;
        }

        $this->info("ジオコーディング対象: {$totalTargets} 件".($force ? '（--force: 全件引き直し）' : ''));

        $ok = 0;
        $approximate = 0;
        $failed = 0;
        $outOfRange = 0;
        $processed = 0;
        /** @var array<string, array<string, int>> 事業者 => [レベル => 件数] */
        $byOperator = [];

        foreach ($records as $garage) {
            $pref = trim((string) ($garage->prefecture ?? ''));
            $addr = trim((string) ($garage->address ?? ''));

            // address が47都道府県のいずれかで始まっていない場合に限り prefecture を前置。
            // 既に都道府県で始まっていれば絶対に前置しない（pref+city 二重前置の再発防止）。
            $full = ($pref !== '' && $addr !== '' && ! JapanCityPrefecture::startsWithPrefecture($addr))
                ? $pref.$addr
                : $addr;

            $lat = null;
            $lng = null;
            $status = null;
            $level = null;
            $title = null;

            if ($full !== '') {
                // 段1: GSI にフル住所。title から解決レベルを判定する。
                //   番地まで → street（通常のピン）
                //   町字まで → oaza（薄いピン＋「おおよその位置」注記。座標は町字の中心）
                //   市区町村どまり → ここでは採用せず段2へ落とす
                // ★ 以前は「数字を含まない title」を一律で棄却して段2（市区町村中心）に落としていた。
                //   そのため町字中心の座標まで捨てていた（郊外の地番・字付き住所が approximate に
                //   集まっていた原因）。町字中心は市区町村中心よりはるかに近いので採用する。
                $g = $this->gsiQuery($full);
                if ($g !== null) {
                    $candidate = $this->levelFromTitle($g['title'], $pref, (string) ($garage->city ?? ''));
                    if ($candidate !== self::LEVEL_CITY) {
                        $lat = $g['lat'];
                        $lng = $g['lng'];
                        $status = 'ok';
                        $level = $candidate;
                        $title = $g['title'];
                    }
                }
            }

            // 段2: それでもだめなら市区町村まで切り詰めて GSI。取れたら座標は入れるが approximate。
            // （Nominatim フォールバックは撤去済み。クラスコメント参照）
            if ($status === null && $pref !== '' && $garage->city) {
                $g3 = $this->gsiQuery($pref.(string) $garage->city);
                if ($g3 !== null) {
                    $lat = $g3['lat'];
                    $lng = $g3['lng'];
                    $status = 'approximate';
                    $level = self::LEVEL_CITY;
                    $title = $g3['title'];
                }
            }

            // 範囲チェック: 日本の外に落ちたら座標は入れず out_of_range。
            if ($status !== null && $this->outOfRange($lat, $lng)) {
                $status = 'out_of_range';
                $lat = null;
                $lng = null;
                $level = null;
            }

            // 段3: 全部だめなら failed。
            if ($status === null) {
                $status = 'failed';
            }

            // 事業者別の内訳（dry-run の報告・本実行のサマリ共通）。
            $operatorKey = ($garage->operator ?? '') !== '' ? (string) $garage->operator : '(運営不明)';
            $levelKey = $level ?? $status; // 座標が付かなかった行は status で数える
            $byOperator[$operatorKey][$levelKey] = ($byOperator[$operatorKey][$levelKey] ?? 0) + 1;

            // 保存（--force/再試行で毎回引き直すため、失敗時は座標を破棄＝null で上書き）。
            // ★ dry-run では1行も書かない（内訳の集計だけ）。
            if (! $dryRun) {
                $garage->latitude = $lat;
                $garage->longitude = $lng;
                $garage->geocode_status = $status;
                $garage->geocode_level = $level;
                $garage->geocode_title = $title;
                $garage->save();
            }

            match ($status) {
                'ok' => $ok++,
                'approximate' => $approximate++,
                'out_of_range' => $outOfRange++,
                default => $failed++,
            };

            $processed++;
            if ($processed % 50 === 0) {
                $this->line("  {$processed}/{$totalTargets} 件（ok {$ok} / approx {$approximate} / failed {$failed} / range外 {$outOfRange}）");
            }

            if ($sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
        }

        // 事後: 重複座標（2件以上が同一 lat/lng）を検査。住所が混在するグループのみ代表点として降格。
        // ★ dry-run では1行も書かないので実行しない（降格はDB更新を伴う）。
        $demoted = 0;
        $preservedGroups = 0;
        if (! $dryRun) {
            ['demoted' => $demoted, 'preservedGroups' => $preservedGroups] = $this->demoteDuplicateCoordinates();
        }

        $this->newLine();
        $this->info($dryRun ? '===== 完了（dry-run: DBは変更していない） =====' : '===== 完了 =====');
        $this->info("処理: {$processed} 件 → ok {$ok} / approximate {$approximate} / failed {$failed} / out_of_range {$outOfRange}");

        // 解決レベルの内訳（事業者別）。地図に出るのは street / oaza、出ないのは city。
        $this->newLine();
        $this->info('----- 解決レベルの内訳（事業者別）-----');
        $this->line(sprintf('  %-16s %7s %7s %7s %7s %7s', '事業者', 'street', 'oaza', 'city', 'failed', '範囲外'));
        $totals = [];
        ksort($byOperator);
        foreach ($byOperator as $operator => $levels) {
            $this->line(sprintf(
                '  %-16s %7d %7d %7d %7d %7d',
                mb_strimwidth($operator, 0, 16, ''),
                $levels[self::LEVEL_STREET] ?? 0,
                $levels[self::LEVEL_OAZA] ?? 0,
                $levels[self::LEVEL_CITY] ?? 0,
                $levels['failed'] ?? 0,
                $levels['out_of_range'] ?? 0,
            ));
            foreach ($levels as $k => $v) {
                $totals[$k] = ($totals[$k] ?? 0) + $v;
            }
        }
        $this->line(sprintf(
            '  %-16s %7d %7d %7d %7d %7d',
            '合計',
            $totals[self::LEVEL_STREET] ?? 0,
            $totals[self::LEVEL_OAZA] ?? 0,
            $totals[self::LEVEL_CITY] ?? 0,
            $totals['failed'] ?? 0,
            $totals['out_of_range'] ?? 0,
        ));
        $this->line(sprintf(
            '  → 地図に出る: %d件（street %d ＋ oaza %d）／ 出ない: %d件（city %d ＋ failed %d ＋ 範囲外 %d）',
            ($totals[self::LEVEL_STREET] ?? 0) + ($totals[self::LEVEL_OAZA] ?? 0),
            $totals[self::LEVEL_STREET] ?? 0,
            $totals[self::LEVEL_OAZA] ?? 0,
            ($totals[self::LEVEL_CITY] ?? 0) + ($totals['failed'] ?? 0) + ($totals['out_of_range'] ?? 0),
            $totals[self::LEVEL_CITY] ?? 0,
            $totals['failed'] ?? 0,
            $totals['out_of_range'] ?? 0,
        ));
        $this->newLine();

        if ($dryRun) {
            $this->warn('dry-run のため保存していません（重複座標の降格も未実行）。本実行は --dry-run を外してください。');

            return self::SUCCESS;
        }

        $this->info("重複座標により oaza（おおよその位置）へ降格: {$demoted} 件");
        $this->info("同一敷地（住所一致）とみなし降格を見送ったグループ: {$preservedGroups} 件");

        // テーブル全体の最終内訳。
        $breakdown = RentalGarage::query()
            ->selectRaw('geocode_status, COUNT(*) as c')
            ->groupBy('geocode_status')
            ->pluck('c', 'geocode_status');
        $this->info(sprintf(
            'テーブル全体: ok %d / approximate %d / failed %d / out_of_range %d / pending %d',
            (int) ($breakdown['ok'] ?? 0),
            (int) ($breakdown['approximate'] ?? 0),
            (int) ($breakdown['failed'] ?? 0),
            (int) ($breakdown['out_of_range'] ?? 0),
            (int) ($breakdown['pending'] ?? 0),
        ));

        return self::SUCCESS;
    }

    /**
     * GSI AddressSearch にクエリし、先頭候補の title と座標を返す。見つからなければ null。
     *
     * @return array{lat: float, lng: float, title: string}|null
     */
    private function gsiQuery(string $q): ?array
    {
        try {
            $response = Http::withHeaders(['User-Agent' => self::GSI_USER_AGENT])
                ->timeout(5)
                ->get(self::GSI_ENDPOINT, ['q' => $q]);

            if (! $response->successful()) {
                return null;
            }

            $features = $response->json();
            if (! is_array($features) || count($features) === 0) {
                return null;
            }

            $coords = $features[0]['geometry']['coordinates'] ?? null;
            if (! is_array($coords) || count($coords) < 2) {
                return null;
            }

            return [
                'lat' => (float) $coords[1], // GeoJSON は [経度, 緯度]
                'lng' => (float) $coords[0],
                'title' => (string) ($features[0]['properties']['title'] ?? ''),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * GSI の title から解決レベルを判定する。
     *
     *   「群馬県太田市古戸町1187-3」→ street（番地まで）
     *   「群馬県太田市古戸町」      → oaza  （町字まで。座標は町字の中心）
     *   「群馬県高崎市」            → city  （市区町村どまり）
     *
     * 判定は「数字・丁目・番地・号を含むか」→ street、含まない場合は
     * title から都道府県名・市区町村名を取り除いた残り（＝町字）があるか、で分ける。
     * 郡つき市区町村（例「丹羽郡扶桑町」）も city として渡されるため同じ手順で落とせる。
     */
    private function levelFromTitle(string $title, string $pref, string $city): string
    {
        if (! $this->isRepresentativeTitle($title)) {
            return self::LEVEL_STREET;
        }

        $rest = $title;
        if ($pref !== '') {
            $rest = str_replace($pref, '', $rest);
        }
        if ($city !== '') {
            $rest = str_replace($city, '', $rest);
        }

        return trim($rest) !== '' ? self::LEVEL_OAZA : self::LEVEL_CITY;
    }

    /**
     * GSI の title が「代表点（番地まで解決していない）」か。番地・丁目・号・数字を一切含まなければ代表点とみなす。
     * （実測: 代表点 title は「愛知県名古屋市」「群馬県太田市古戸町」等で数字を含まない。番地レベルは必ず数字/丁目/番地/号を含む。）
     */
    private function isRepresentativeTitle(string $title): bool
    {
        if (preg_match('/[0-9０-９]/u', $title)) {
            return false;
        }
        if (preg_match('/(丁目|番地|番|号)/u', $title)) {
            return false;
        }

        return true;
    }

    private function outOfRange(float $lat, float $lng): bool
    {
        return $lat < self::JP_LAT_MIN || $lat > self::JP_LAT_MAX
            || $lng < self::JP_LNG_MIN || $lng > self::JP_LNG_MAX;
    }

    /**
     * 同一 (latitude, longitude) を2件以上持つ座標グループを検査する。
     * グループ内の正規化後 address が全件同一なら「同一敷地の別棟」とみなし降格しない。
     * 1件でも住所が異なれば代表点とみなし、そのグループの 'ok' 行を 'approximate' に降格する。
     *
     * @return array{demoted: int, preservedGroups: int}
     */
    private function demoteDuplicateCoordinates(): array
    {
        // source（スクレイパー提供の権威座標）は降格対象外なので検査から除外する。
        $dupes = RentalGarage::query()
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->where('geocode_status', '!=', 'source')
            ->selectRaw('latitude, longitude, COUNT(*) as c')
            ->groupBy('latitude', 'longitude')
            ->havingRaw('COUNT(*) >= 2')
            ->get();

        $demoted = 0;
        $preservedGroups = 0;

        foreach ($dupes as $d) {
            $rows = RentalGarage::query()
                ->where('latitude', $d->latitude)
                ->where('longitude', $d->longitude)
                ->where('geocode_status', '!=', 'source')
                ->get(['id', 'address']);

            // 正規化後の住所が全件一致か（前後空白を除いて厳密一致）。
            $normalized = $rows
                ->map(fn ($r) => trim(AddressNormalizer::normalize((string) $r->address)))
                ->unique();

            if ($normalized->count() === 1) {
                // 全件同一住所＝同一敷地の別棟（松戸秋山 1〜3号店等）。降格しない。
                $preservedGroups++;

                continue;
            }

            // 住所が混在＝代表点。street として入った行の精度を oaza（おおよその位置）へ落とす。
            // ★ 以前は approximate（地図から消す）に落としていたが、代表点でも町字の中心なら
            //   位置はおおむね合っているため、隠さず「おおよそ」として出す方針に変えた。
            //   地図に出す/出さないの境目は geocode_level === 'city' に移っている。
            // ★ 既に oaza の行は触らない（同じ町字の施設が同じ座標を共有するのは正常）。
            // ★ geocode_level が null の行（この変更より前にジオコーディングされた行）は
            //   精度が不明なまま street 相当で扱われているので、同じく oaza に落とす。
            $demoted += RentalGarage::query()
                ->where('latitude', $d->latitude)
                ->where('longitude', $d->longitude)
                ->where('geocode_status', 'ok')
                ->where(function ($q): void {
                    $q->where('geocode_level', self::LEVEL_STREET)->orWhereNull('geocode_level');
                })
                ->update(['geocode_level' => self::LEVEL_OAZA]);
        }

        return ['demoted' => $demoted, 'preservedGroups' => $preservedGroups];
    }
}
