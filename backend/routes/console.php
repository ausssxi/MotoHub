<?php

use App\Support\ScheduledTaskFailureLog;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// ↓ ->runInBackground() を付けた3件だけ ->onFailure() を明示している。Laravel は
//   ScheduleRunCommand で `$event->exitCode != 0 && ! $event->runInBackground` のときしか
//   ScheduledTaskFailed を投げないため、バックグラウンド実行の失敗は RecordScheduledTaskFailure
//   （通常のスケジュール用リスナー）では捕捉できず、日次サマリの死角になるため。
//   onFailure は schedule:finish から Event::finish() 経由で呼ばれ、終了コードが入った状態で走る。
//   ※ このとき例外オブジェクトは存在しない（単に終了コードが非0なだけ）ので output は null。

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ── ログ出力先について ──────────────────────────────────
// スケジュール実行の標準出力は appendOutputTo で用途ごとのファイルへ残す。
// 付けないと失敗しても中身が分からず、laravel.log にも出ない（poi:fetch の504がまさにそれだった）。
// ファイルを用途ごとに分けるのは、追う時に無関係な出力を読まずに済ませるため。
//
// ログ肥大の心配は不要: ホスト側 logrotate が
//   /var/www/motohub/backend/storage/logs/*.log を daily・7世代・圧縮・copytruncate
// で回しており、ここで新規に作るファイルもワイルドカードで自動的に対象になる。
// ※ ただし「付けない」と明記されている登録（system:check-disk）はその判断を尊重して触らない。

// Shop市区町村バックフィル（毎日4:00 — 新規shop対応）
Schedule::command('shops:backfill-city')->dailyAt('04:00')->appendOutputTo(storage_path('logs/shops.log'));

// 店名正規化バックフィル（毎日4:20 — スクレイパー投入分の name_normalized を埋める。
// backfill-city(04:00) の後・bulk-sold(04:50)/classify(月05:00) と非衝突）
Schedule::command('shops:normalize-names')->dailyAt('04:20')->appendOutputTo(storage_path('logs/shops.log'));

// Shop種別分類（毎週月曜5:00 — Webike店舗クロール後にservice_tagsからshop_typeを導出）
Schedule::command('shops:classify')->weeklyOn(1, '05:00')->appendOutputTo(storage_path('logs/shops.log'));

// 症状診断ファネルの計測イベントを180日で削除（毎日1:10 — 早朝の空き枠・他ジョブと非衝突）
Schedule::command('trouble:prune')->dailyAt('01:10')->appendOutputTo(storage_path('logs/trouble.log'));

// 本番バックアップ（spatie/laravel-backup → Cloudflare R2 / 非本番は local）。
// 03:10実行 → 03:50世代クリーンアップ → 08:00健全性チェック（失敗時のみメール通知）。
// 他ジョブと非衝突: 01:10 prune / 04:00 backfill-city / 04:20 normalize-names / 05:10 warmer の前の空き枠。
Schedule::command('backup:run')->dailyAt('03:10')->withoutOverlapping()->appendOutputTo(storage_path('logs/backup.log'));
Schedule::command('backup:clean')->dailyAt('03:50')->appendOutputTo(storage_path('logs/backup.log'));
Schedule::command('backup:monitor')->dailyAt('08:00')->appendOutputTo(storage_path('logs/backup.log'));

// ブログ予約投稿チェック（毎分）
// 毎分実行だが、公開対象が無い回は何も出力しないため追記量はほぼゼロ
// （出力は「N件の記事を公開しました。」の1行だけ）。
Schedule::command('blog:publish-scheduled')->everyMinute()->appendOutputTo(storage_path('logs/blog.log'));

// ブログサイトマップ生成（毎日3:00）
Schedule::command('blog:generate-sitemap')->dailyAt('03:00')->appendOutputTo(storage_path('logs/blog.log'));

// YouTube動画取得（毎日3:00・render pathから分離）
// DB動画が無い在庫車種を人気順に最大80件/日 = 8,000 units でquota厳守。
// 旧 youtube:fetch-videos --chunk=50 を置換（render pathがAPIを叩かなくなったため一本化）。
$youtubeRefresh = Schedule::command('youtube:refresh')->dailyAt('03:00')->withoutOverlapping()->runInBackground()
    ->appendOutputTo(storage_path('logs/youtube.log'));
$youtubeRefresh->onFailure(fn () => ScheduledTaskFailureLog::recordEvent($youtubeRefresh));

// YouTube動画リフレッシュ（毎週月曜3:30）
Schedule::command('youtube:refresh-videos --days=30')->weeklyOn(1, '03:30')->appendOutputTo(storage_path('logs/youtube.log'));

// バイクニュース取得（毎時）
Schedule::command('news:fetch')->hourly()->appendOutputTo(storage_path('logs/news.log'));

// 楽天パーツ事前取得（在庫車種を日次ローテーション・render pathから分離）
// 失効分のみ約800件/日 → 7日TTLで全在庫車種(~4300)をカバー。A案のためwarmとの順序不問。
$partsRefresh = Schedule::command('parts:refresh')->dailyAt('02:00')->withoutOverlapping()->runInBackground()
    ->appendOutputTo(storage_path('logs/parts.log'));
$partsRefresh->onFailure(fn () => ScheduledTaskFailureLog::recordEvent($partsRefresh));

// 車種別ニュース事前取得（Google News RSS・render pathから分離）
// RSSは1コール~2sと軽いので上限大きめ。7日TTLで在庫全車種を日次カバー。
$newsRefresh = Schedule::command('news:refresh')->dailyAt('02:30')->withoutOverlapping()->runInBackground()
    ->appendOutputTo(storage_path('logs/news.log'));
$newsRefresh->onFailure(fn () => ScheduledTaskFailureLog::recordEvent($newsRefresh));

// 一括sold_out除外IDの事前計算は bootstrap/app.php の 04:50 に一本化（cache:warm-ranking 05:10 の前）

// 売却済み在庫のローカル画像をR2転送後に掃除（毎日6:30）。
// listings:migrate-images-to-r2（bootstrap/app.php で毎日6:00・--since-hours=30）が
// R2へ転送し終えてから走る必要があるため、その30分後の6:30に配置する。R2未確認は削除しない
// ガードも併存するが、転送完了後に回すことで取りこぼしを防ぐ。対象は売却済み在庫のみ（稼働在庫は
// 消すと次回クロールで再取得が走るため絶対に対象にしない — 2026-08-07 の実測に基づく設計）。
Schedule::command('listings:prune-local-images --execute')->dailyAt('06:30')->appendOutputTo(storage_path('logs/listings.log'));

// ランキングニュース自動生成
Schedule::command('news:generate-ranking --type=daily')->dailyAt('06:00')->appendOutputTo(storage_path('logs/news.log'));
Schedule::command('news:generate-ranking --type=weekly')->weeklyOn(1, '06:30')->appendOutputTo(storage_path('logs/news.log'));
Schedule::command('news:generate-ranking --type=monthly')->monthlyOn(1, '07:00')->appendOutputTo(storage_path('logs/news.log'));

// ランキングニュース X(Twitter)自動投稿 → 停止（Xシェアボタンに移行）
// Schedule::command('twitter:post-ranking --type=daily')->dailyAt('06:05');
// Schedule::command('twitter:post-ranking --type=weekly')->weeklyOn(1, '06:35');
// Schedule::command('twitter:post-ranking --type=monthly')->monthlyOn(1, '07:05');

// 週間相場速報生成（X投稿は停止）
Schedule::command('news:generate-weekly-report --publish')->weeklyOn(1, '08:30')->appendOutputTo(storage_path('logs/news.log'));

// 新車発表→中古影響分析記事（X投稿は停止）
Schedule::command('news:generate-new-model-impact --publish')->dailyAt('09:00')->appendOutputTo(storage_path('logs/news.log'));

// 月次市場レポート生成（X投稿は停止）
Schedule::command('news:generate-monthly-report --publish')->monthlyOn(1, '08:00')->appendOutputTo(storage_path('logs/news.log'));

// お買い得BOT（1日1回のみ残す）
// Schedule::command('bikes:tweet-bargains')->dailyAt('12:00');

// ランキング画像付きX投稿
// 月曜8:00 - 売れ筋ランキング
Schedule::command('x:generate-ranking-image --type=weekly-sales')->weeklyOn(1, '07:55')->appendOutputTo(storage_path('logs/x_post.log'));
Schedule::command('x:post-ranking-image --type=weekly-sales')->weeklyOn(1, '08:00')->appendOutputTo(storage_path('logs/x_post.log'));

// 水曜12:00 - お買い得ランキング
Schedule::command('x:generate-ranking-image --type=bargains')->weeklyOn(3, '11:55')->appendOutputTo(storage_path('logs/x_post.log'));
Schedule::command('x:post-ranking-image --type=bargains')->weeklyOn(3, '12:00')->appendOutputTo(storage_path('logs/x_post.log'));

// 以下は週2本（月曜・水曜）に削減のため停止
// 金曜18:00 - 都道府県ランキング
// Schedule::command('x:post-ranking-image --type=prefecture')->weeklyOn(5, '18:00');

// 火曜12:00 - 10万円以下ランキング
// Schedule::command('x:post-ranking-image --type=budget')->weeklyOn(2, '12:00');

// 木曜18:00 - 即売れランキング
// Schedule::command('x:post-ranking-image --type=fast-selling')->weeklyOn(4, '18:00');

// 土曜10:00 - 値上がりランキング
// Schedule::command('x:post-ranking-image --type=price-up')->weeklyOn(6, '10:00');

// 日曜10:00 - 排気量別ランキング
// Schedule::command('x:post-ranking-image --type=displacement')->weeklyOn(0, '10:00');

// POIデータ取得（毎日3:30 — Overpass APIからGS・コンビニ・道の駅）
// 標準出力を捨てると、どの地方が 504 で失敗したのか事後に追えないため poi.log へ残す。
Schedule::command('poi:fetch')->dailyAt('03:30')->appendOutputTo(storage_path('logs/poi.log'));

// POI市区町村割り当て（毎日4:10 — poi:fetch(3:30)で増えたPOIに座標→N03ポリゴンから市区町村を付与）。
// 未割当(municipality_code=NULL)のままだと市区町村まとめページにもサイトマップにも出ない。poi:geocode(4:30)より前に実行すること。
Schedule::command('pois:assign-municipality --execute')->dailyAt('04:10')->appendOutputTo(storage_path('logs/poi.log'));

// POI住所逆ジオコーディング（毎日4:30 — 5000件ずつ段階処理）
Schedule::command('poi:geocode')->dailyAt('04:30')->appendOutputTo(storage_path('logs/poi.log'));

// POI最近傍の事前計算（毎晩4:50 — 「次のGS/コンビニまで◯km」を表示時ではなく夜間に計算）。
// ★毎晩にする理由: poi:fetch(3:30)が毎晩POIを追加するため、週次だと最大7日分の未計算行が溜まり、
//   「離島(近傍なし)」と「未計算」を区別できず誤って『他にありません』表示になる（本番で佐久市等が該当）。
//   既定は nearest_computed_at IS NULL の差分だけ処理＝新規分は数秒（全件79秒は初回のみ）。
// 種別指定なし＝gas_station/convenience_store/car_wash/michi_no_eki の未計算行をまとめて処理する。
// 時刻の根拠: その晩の poi:geocode(4:30)の後・05:10 cache:warm-ranking の前の空き枠。初回全件は手動(--limit/--force)。
Schedule::command('poi:compute-nearest')->dailyAt('04:50')->withoutOverlapping()->appendOutputTo(storage_path('logs/poi.log'));

// OGP画像キャッシュの掃除（毎日4:40 — 30日より古い ogp/ 配下のキャッシュを削除）。
// 遅延生成キャッシュなので消えても次アクセスで再生成される。掃除が無く月2GB増だった対策。
// 保持日数を30日にする理由: 本番実測で ogp は月2.4万件・約2GBのペースで増える。90日保持だと
// 定常状態が約7万件・5.6GBになるため、上限を約2GBに抑える30日とする（コマンド既定の90日は据え置き）。
// 直前の poi:geocode(4:30) と重ならないよう 4:40 に配置（他ジョブとも非衝突の空き枠）。
Schedule::command('ogp:prune --execute --days=30')->dailyAt('04:40')->appendOutputTo(storage_path('logs/poi.log'));

// 日次異常サマリ通知（毎日8:00 — 前日のスケジュール失敗・ERROR/WARNING・ディスク使用率を1通に）。
// 「laravel.log に記録はあるが誰も見ない」状態の解消が目的なので、異常が無い日も必ず送る
// （届かないこと自体を「通知の仕組みが壊れた」サインとして使うため）。
Schedule::command('ops:daily-report')->dailyAt('08:00')->appendOutputTo(storage_path('logs/ops.log'));

// ディスク使用率チェック（毎日7:00 — backup:monitor 08:00 の前）
// ディスク100%→全ページ500の再発防止。しきい値超過時のみメール通知。
// appendOutputTo は付けない（無制限ログ増加を新規に増やさないため）。
Schedule::command('system:check-disk')->dailyAt('07:00');

// ── レンタルガレージ事業者スクレイパー（週1回・深夜帯） ──────────────
// ★現状は「登録の準備」だけ。有効化（＝コメント解除）は運用側の判断で行う。
//
// 時間帯の根拠: 00:00〜01:00 は既存スケジュールが1件も無い唯一の連続空き帯
//   （最も近い隣接ジョブは 01:10 trouble:prune、次は 02:00 parts:refresh）。
//   事業者と合意済みの「週1回・深夜帯」を満たしつつ、02:00 parts:refresh /
//   03:10-03:50 backup / 03:30-05:00 の POI・shops 系 / 04:50・05:10 warmer と非衝突。
//   3社を別々の曜日の 00:30 に置くことで、スクレイパー同士の同時実行も起きない
//   （各社はスロットリング 1req/1s で数分かかりうるため、曜日分散で確実に分離する）。
// withoutOverlapping: 前週の実行が長引いても翌週分と多重起動しないため。
// runInBackground: ネットワークI/O中心でスケジューラループを塞がないため。
// onFailure: runInBackground の失敗は通常リスナーで捕捉できず日次サマリの死角になるため、
//   既存の parts/news/youtube と同じく明示的に記録する（ファイル冒頭の注記参照）。
//
$kaseFetch = Schedule::command('rental_garage:fetch --operator=kase')
    ->weeklyOn(2, '00:30')->withoutOverlapping()->runInBackground()
    ->appendOutputTo(storage_path('logs/rental_garages.log'));
$kaseFetch->onFailure(fn () => ScheduledTaskFailureLog::recordEvent($kaseFetch));

$storageohFetch = Schedule::command('rental_garage:fetch --operator=storageoh')
    ->weeklyOn(4, '00:30')->withoutOverlapping()->runInBackground()
    ->appendOutputTo(storage_path('logs/rental_garages.log'));
$storageohFetch->onFailure(fn () => ScheduledTaskFailureLog::recordEvent($storageohFetch));

$inabaFetch = Schedule::command('rental_garage:fetch --operator=inaba')
    ->weeklyOn(6, '00:30')->withoutOverlapping()->runInBackground()
    ->appendOutputTo(storage_path('logs/rental_garages.log'));
$inabaFetch->onFailure(fn () => ScheduledTaskFailureLog::recordEvent($inabaFetch));

// スペースプラス（バイクコンテナ）。他社と同じ 00:30 の曜日分散に乗せ、日曜に置く
// （火=加瀬 / 木=ストレージ王 / 土=イナバ と重ならない）。
// ★ この社だけ 1リクエスト3秒・拠点ページを1件ずつ辿るため 100件で7分前後かかる。
//   runInBackground + withoutOverlapping で他の夜間ジョブを塞がない。
$spaceplusFetch = Schedule::command('rental_garage:fetch --operator=spaceplus')
    ->weeklyOn(0, '00:30')->withoutOverlapping()->runInBackground()
    ->appendOutputTo(storage_path('logs/rental_garages.log'));
$spaceplusFetch->onFailure(fn () => ScheduledTaskFailureLog::recordEvent($spaceplusFetch));

// 取り込みのあとに座標を付ける（新規拠点は geocode_status='pending' で入るため）。
//   日曜 01:30: 上の取り込み（00:30開始・7分前後）から十分な余裕をとる。runInBackground の
//   完了を待てないので、時刻をずらす形で順番を担保する（次の取り込みは翌週なので競合しない）。
// ★ 対象はスペースプラスに限らず pending 全件（他社の取りこぼしもここで拾える）。
//   国土地理院に 1件1秒で投げるため、1回の上限を 200件に抑える（取り残しは翌週に回る）。
// ★ approximate / failed の再試行はしない（--retry-* は人が結果を見てから手で打つ）。
$garageGeocode = Schedule::command('rental_garage:geocode --limit=200')
    ->weeklyOn(0, '01:30')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/rental_garages.log'));
$garageGeocode->onFailure(fn () => ScheduledTaskFailureLog::recordEvent($garageGeocode));

// レンタルバイクの参考料金（ヤマハ・二輪処）を月1回更新する。
//   毎月2日 05:10: 1日はスクレイパー集中＋monthlyレポート(07:00/08:00)があるので2日にずらす。
//   05:10 は POI/shops の夜間チェーン(〜05:00)後・news系(06:00〜)前の空きスロット（04:40 ogp:prune 等と非衝突）。
//   前景実行（runInBackground を付けない）: リクエスト2ページ＋数行更新の短時間処理で、非0終了は
//   ScheduleRunCommand が自動で失敗記録する（0件/例外/異常は 2-2 で Log::error/warning も出す＝ops:daily-report に載る）。
//   withoutOverlapping: 万一の長引きでも多重起動しない。timezone は Asia/Tokyo（config/app.php）＝JST。
Schedule::command('rental-bike:fetch-price')
    ->monthlyOn(2, '05:10')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/rental_bike.log'));

// パーツクリックの古い記録（90日より前）を日次のまとめへ寄せて削除する。
//   毎日 04:50: 夜間チェーン（〜04:40）の後、news系（06:00〜）の前の空きスロット。
//   前景実行・短時間（集計1クエリ＋upsert＋削除）。--apply を付けるのはスケジュールだけで、
//   手で打つときは既定の dry-run で件数を確かめてから。
Schedule::command('parts:rollup-clicks --apply')
    ->dailyAt('04:50')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/parts.log'));

// eBayの品番を集める（毎晩1回）。1晩の車種数とAPI上限は config/ebay.php。
//   03:40: 夜間の収集チェーン（〜03:00 Webike）とカブり過ぎない時間に置く。
//   ★ EBAY_APPLY_ENABLED=false のあいだは dry-run として素通りする（書き込まない）。
Schedule::command('parts:ebay-sync --collect --apply')
    ->dailyAt('03:40')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/ebay.log'));

// 社外品の適合を集める（毎晩1回・20車種ずつ）。
//   05:20: eBayの collect（03:40）とは別の時間に置く。04:50 の parts:rollup-clicks /
//   poi:compute-nearest のあと、06:00 からの news 系の前の空きスロット。
//   ★ リクエスト数は 20車種 ×（部品名4＋メーカー名10）× 2モール ＝ 約560回。
//     検索1回ごとに2秒空けるので20分弱かかる（06:00 までに終わる）。
//     モール側のレート制御は RakutenRateGate / YahooRateGate が持つ。
//   ★ 別名表（config/ebay_model_aliases.php・201車種）を長く見ていない順に回すので、
//     20車種/晩なら10日で一周する。型式が無い車種は飛ばし、一覧をログに出す。
Schedule::command('parts:mall-fitments --model-count=20 --apply')
    ->dailyAt('05:20')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/parts.log'));

// 品番ページがある品番の価格を1日1回ぶん貯める（純正の最安の推移グラフの元）。
//   05:00: 同じモールのAPIを使う parts:mall-fitments（05:20）とぶつけない。
//   ★ 1日の件数は config('part_number_page.snapshot.daily_limit')（既定60件）。
//     1品番あたり楽天＋Yahoo!の2回なので、60件で1日120回。1品番ごとに1秒空ける。
//   ★ 取るのは「品番ページがある品番」だけ。今日ぶんが既にある品番は飛ばす。
Schedule::command('parts:price-snapshots --apply')
    ->dailyAt('05:00')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/parts.log'));

// 出品の生死を見直す（6時間ごと）。規約対応の要。
//   eBay API License Agreement 8.1(c)：出品情報を6時間以上古くしない
//   8.1(b)(1)：公開されなくなったものは削除する
//   → 終了した出品を外し、根拠が0件になった品番を消す。止まると表示側も自然に消える。
Schedule::command('parts:ebay-sync --refresh --apply')
    ->everySixHours()->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/ebay.log'));
