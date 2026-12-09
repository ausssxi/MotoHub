<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * 車種マスタモデル
 */
final class BikeModel extends Model
{
    /**
     * 車種詳細ページ(model_detail)キャッシュのバージョン。
     * $stats等のキャッシュ構造を変えた際にバンプすると、旧キャッシュを破棄せず自然に無効化できる。
     * （BikeController::modelDetailBySlug 等と ListingObserver::purgeModelDetailCache が同じキーを共有）
     *
     * ⚠️ このバージョンを bump したら、デプロイ後に必ず1回 `php artisan cache:warm-models --all`
     *    を実行して全車種を新キーで再温めすること（バンプ直後は全ページがコールド＝TTFB悪化、
     *    日次ウォーマーは07:30まで走らない）。cache:clear は使わない（上書きウォームのみ）。
     */
    public const MODEL_DETAIL_CACHE_VERSION = 'v10'; // v10: さらに車種統合369組を実行し canonical 側の在庫件数/車種名が変わった stale cache を破棄（v9はこの統合前に焼かれ無効・要 warm）

    /**
     * model_detail ページのキャッシュキーを生成する（生成側とパージ側で必ず一致させるための単一の正本）。
     * slugが無い車種はID、IDベースのフォールバックは $mfrSlug='id' を渡す。
     */
    public static function modelDetailCacheKey(string $mfrSlug, string|int $slugForKey): string
    {
        return 'model_detail_'.self::MODEL_DETAIL_CACHE_VERSION."_{$mfrSlug}_{$slugForKey}";
    }

    /**
     * 複数代入可能な属性
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'merged_into_id',
        'merged_at',
        'name',
        'display_name',
        'is_discontinued',
        'production_end_year',
        'local_image_path',
        'displacement',
        'manufacturer_id',
        'category_id',
        'body_type',
        'slug',
        'enriched_content',
        'content_generated_at',
        'model_history',
        'history_generated_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'displacement' => 'integer',
        'is_discontinued' => 'boolean',
        'production_end_year' => 'integer',
        'local_image_path' => 'array',
        'enriched_content' => 'array',
        'content_generated_at' => 'datetime',
        'model_history' => 'array',
        'history_generated_at' => 'datetime',
        'merged_at' => 'datetime',
    ];

    /**
     * 表示用の名称を取得（display_name優先、なければname）
     */
    public function displayLabel(): string
    {
        return $this->display_name ?? $this->name;
    }

    /**
     * 画像のフルURLを $bike->image_url で取得できるようにする
     * 実際の掲載車両（Listing）の画像を優先し、なければ local_image_path にフォールバック
     */
    protected function imageUrl(): Attribute
    {
        return Attribute::make(
            get: function () {
                // 1. 代表Listingのローカル画像を優先（確実に表示できる）
                //    representativeListing は掲載停止サイト（Listing::IMAGE_SUPPRESSED_SITE_IDS）を
                //    既にクエリで除外しているため、ここで引ける画像は必ず許諾済みサイトのもの。
                $listing = $this->relationLoaded('representativeListing')
                    ? $this->representativeListing
                    : $this->representativeListing()->first();

                if ($listing) {
                    $localPaths = is_string($listing->local_image_paths)
                        ? json_decode($listing->local_image_paths, true)
                        : $listing->local_image_paths;
                    if (! empty($localPaths) && is_array($localPaths)) {
                        return listing_image_url(ltrim($localPaths[0], '/'));
                    }
                }

                // 2. BikeModel自身のローカル画像
                if (is_array($this->local_image_path) && ! empty($this->local_image_path)) {
                    // models/ 配下は model_image_url() が唯一の切替口
                    // （config('filesystems.model_image_disk') で public / r2_images を切り替える）。
                    return model_image_url(ltrim($this->local_image_path[0], '/'));
                }

                // 3. ローカル画像を持つ別のListingを探す
                //    掲載停止サイト（Listing::IMAGE_SUPPRESSED_SITE_IDS）はクエリ段階で除外する。
                //    除外しないと、抑止サイトの在庫が最新（max id）だった場合にそれを引き当て、
                //    アクセサで空になって“許諾済みの別在庫”に一度も辿り着けない（本番でジョルノに発生）。
                $altListing = $this->listings()
                    ->where('is_sold_out', false)
                    ->whereNotIn('site_id', Listing::IMAGE_SUPPRESSED_SITE_IDS)
                    ->whereNotNull('local_image_paths')
                    ->where('local_image_paths', '!=', '[]')
                    ->orderByDesc('id')
                    // site_id は掲載停止サイト（Webike）の画像非表示判定に必須（Listing::imagesAreSuppressed）。
                    ->first(['id', 'site_id', 'local_image_paths']);

                if ($altListing) {
                    $altPaths = is_string($altListing->local_image_paths)
                        ? json_decode($altListing->local_image_paths, true)
                        : $altListing->local_image_paths;
                    if (! empty($altPaths) && is_array($altPaths)) {
                        return listing_image_url(ltrim($altPaths[0], '/'));
                    }
                }

                // 4. 最終手段: 代表Listingの外部URL（GooBike等、404の可能性あり）
                if ($listing) {
                    $imageUrls = is_string($listing->image_urls)
                        ? json_decode($listing->image_urls, true)
                        : $listing->image_urls;
                    if (! empty($imageUrls) && is_array($imageUrls)) {
                        return $imageUrls[0];
                    }
                }

                return null;
            },
        );
    }

    /**
     * 代表となる1件のアクティブなListingを取得（画像フォールバック用）
     * ofMany で効率的なサブクエリJOINを生成（全Listingをロードしない）
     *
     * ★掲載停止サイト（Listing::IMAGE_SUPPRESSED_SITE_IDS）はここで除外する。
     *   このリレーションは image_url アクセサの画像フォールバック専用であり
     *   （価格・スペック等の他用途では参照されない。参照箇所は eager-load のみ）、
     *   抑止サイトの在庫が最新（max id）だと代表に選ばれてアクセサで空になり、
     *   許諾済みサイトの画像が一度も参照されない不具合を防ぐ。
     *   ※「抑止画像を表示する」変更ではなく「抑止対象を避けて許諾画像を選ぶ」ための除外。
     */
    public function representativeListing(): HasOne
    {
        return $this->hasOne(Listing::class)->ofMany(
            ['id' => 'max'],
            fn (Builder $q) => $q->where('is_sold_out', false)
                ->whereNotIn('site_id', Listing::IMAGE_SUPPRESSED_SITE_IDS)
        );
    }

    /**
     * 所属するカテゴリを取得
     */
    public function categoryData(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /**
     * 所属するメーカーを取得
     */
    public function manufacturer(): BelongsTo
    {
        return $this->belongsTo(Manufacturer::class);
    }

    /**
     * この車種に関連する出品情報を取得
     */
    public function listings(): HasMany
    {
        return $this->hasMany(Listing::class);
    }

    /**
     * 各サイト別の識別番号を取得
     */
    public function identifiers(): HasMany
    {
        return $this->hasMany(BikeModelIdentifier::class);
    }

    /**
     * 車種×作業の適合行（確認済みは verified_at あり）
     */
    public function fitments(): HasMany
    {
        return $this->hasMany(ModelFitment::class);
    }

    /**
     * 確認待ちリスト（管理画面）の状態。「あとで」「対象外」
     */
    public function verifyQueueStates(): HasMany
    {
        return $this->hasMany(VerifyQueueState::class);
    }

    /**
     * パーツマップのクリック記録（並び順・収集順の判断に使う）
     */
    public function partClicks(): HasMany
    {
        return $this->hasMany(PartClick::class);
    }

    /**
     * eBayで出品中の品番（自動収集・自動削除）。適合データとは別物
     */
    public function ebayParts(): HasMany
    {
        return $this->hasMany(EbayPart::class);
    }

    /**
     * レビューとのリレーション
     * 承認済み(is_approved=true)のレビューのみを新しい順で取得
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class)
            ->where('is_approved', true)
            ->orderBy('created_at', 'desc');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(ModelQuestion::class);
    }

    public function marketStats(): HasOne
    {
        return $this->hasOne(BikeModelMarketStat::class);
    }

    /**
     * 全国の地域別中古相場（中央値）行。お得バッジの基準値に使う。
     * region_block='全国' を絞った hasOne なので、eager load 時は
     * `WHERE bike_model_id IN (...) AND region_block='全国'` の一括取得＝N+1なし。
     */
    public function nationalPriceStat(): HasOne
    {
        return $this->hasOne(ModelRegionPriceStat::class)
            ->where('region_block', config('regions.national_label', '全国'));
    }

    /**
     * YouTube動画とのリレーション
     */
    public function videos(): HasMany
    {
        return $this->hasMany(BikeModelVideo::class)->orderBy('sort_order');
    }

    /**
     * 価格推移ログとのリレーション
     */
    public function priceLogs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(MarketPriceLog::class)->orderBy('recorded_at', 'asc');
    }

    /**
     * 画面に出す車種名。
     *
     * ★ name は正規化・検索・slug生成に使う列で、小文字で入っている
     *   （スクレイパーが小文字に揃えて取り込む。例「cb400スーパーフォア」「sr400」）。
     *   表示にそのまま使うと小文字のまま出るので、表記用の display_name を優先する。
     * ★ display_name が空の車種では name のまま出る（2026-12-09 時点で1,386件）。
     *   その穴埋めは display_name 側のデータを直す仕事で、ここでは何も加工しない
     *   （表示時に大文字化すると「E-Clutch」「Dio 110」のような固有の表記を壊すため）。
     * ★ 表示用の名前が必要な箇所は、必ずこのアクセサを使うこと（name を直接出さない）。
     *   検索語・URLパラメータ・比較に使うのは name のまま（表示ではないので変えない）。
     */
    public function getDisplayLabelAttribute(): string
    {
        $label = trim((string) ($this->display_name ?? ''));

        return $label !== '' ? $label : trim((string) $this->name);
    }

    /**
     * SEOフレンドリーなURLを生成
     * スラッグがあれば /bikes/honda/cb400sf
     * なければ /bikes/honda/123 (IDフォールバック)
     */
    public function getSeoUrlAttribute(): string
    {
        $mfrSlug = $this->manufacturer?->slug;
        $modelSlug = $this->slug;

        if ($mfrSlug && $modelSlug) {
            return "/bikes/{$mfrSlug}/{$modelSlug}";
        }

        // slugがない場合はIDベースフォールバック
        if ($mfrSlug) {
            return "/bikes/{$mfrSlug}/{$this->id}";
        }

        // メーカースラッグもない場合（レアケース）
        return "/bikes/model/{$this->id}";
    }

    /**
     * 統合済み(merged_into_id)なら canonical 側を返す（1ホップ／統合は直接 canonical を指すので連鎖しない）。
     * 統合されていなければ自分自身。モデル解決時の 301・キャッシュパージで使う。
     */
    public function canonicalModel(): self
    {
        if ($this->merged_into_id === null) {
            return $this;
        }

        return self::with('manufacturer')->find($this->merged_into_id) ?? $this;
    }
}
