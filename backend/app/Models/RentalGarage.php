<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

final class RentalGarage extends Model
{
    use SoftDeletes;

    protected $table = 'rental_garages';

    protected $fillable = [
        'name',
        'operator',
        'garage_type',
        'postal_code',
        'prefecture',
        'city',
        'address',
        'latitude',
        'longitude',
        'monthly_fee_min',
        'monthly_fee_max',
        'size_text',
        'is_24h',
        'has_power',
        'has_security',
        'has_shutter',
        'capacity',
        'phone',
        'website_url',
        'description',
        'source',
        'source_url',
        'submitted_by',
        'is_active',
        'is_verified',
        'geocode_status',
        // 解決レベル（street / oaza / city）と、判定の根拠にしたGSIのtitle。
        // 値の意味は GeocodeRentalGarages::LEVEL_* とマイグレーションのコメントが正。
        'geocode_level',
        'geocode_title',
    ];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'is_24h' => 'boolean',
        'has_power' => 'boolean',
        'has_security' => 'boolean',
        'has_shutter' => 'boolean',
        'is_active' => 'boolean',
        'is_verified' => 'boolean',
    ];

    private const GARAGE_TYPE_LABELS = [
        'indoor' => '屋内ガレージ',
        'container' => '屋外コンテナ',
        'open' => '青空月極',
        'other' => 'その他',
    ];

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** 加瀬倉庫の区画種別（cntn / bike / bike-out / trnk）。他社は空。 */
    public function types(): HasMany
    {
        return $this->hasMany(RentalGarageType::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * garage_type の日本語ラベル。
     */
    public function getGarageTypeLabelAttribute(): string
    {
        return self::GARAGE_TYPE_LABELS[$this->garage_type] ?? 'その他';
    }

    /**
     * size_text の記号の表記ゆれを正規化する（唯一の正解の置き場所）。
     *
     * - 波ダッシュ U+301C「〜」と半角チルダ U+007E「~」を全角チルダ U+FF5E「～」に統一
     * - 帖 U+5E16 を畳 U+7573 に統一
     * - 前後の空白を trim
     * - null / 空文字は null
     *
     * ※ 数値書式や「2.8畳～10.1畳」のように単位が両側に付く形は変えない（機械的補正で情報を壊さない）。
     */
    public static function normalizeSizeText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = str_replace(["\u{301C}", "\u{007E}"], "\u{FF5E}", $value);
        $value = str_replace("\u{5E16}", "\u{7573}", $value);
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * size_text ミューテタ。スクレイパー・ユーザー投稿・管理画面など全書き込み経路を
     * Eloquent 経由で正規化に集約する（normalizeSizeText を通す）。
     */
    public function setSizeTextAttribute(?string $value): void
    {
        $this->attributes['size_text'] = self::normalizeSizeText($value);
    }

    /** 加瀬倉庫の運営会社名（分類・注記の判定に使う唯一の定数）。 */
    private const KASE_OPERATOR = '加瀬倉庫';

    /** バイク収納可能とされる最小サイズ（畳）。加瀬IT戦略推進部の確認: 原則「下段・1.6畳以上」。 */
    private const KASE_BIKE_MIN_JO = 1.6;

    /**
     * 加瀬倉庫の「バイクヤード」（バイク専用施設）か。1.6畳ルールの対象外。
     *
     * ★加瀬物件の2分類（バイクヤード / レンタルボックス）の判定はここ1か所に集約する。
     *   name に「バイクヤード」を含むかで確実に分類できる（該当0件のグレーは無い）。
     */
    public function isKaseBikeYard(): bool
    {
        return $this->operator === self::KASE_OPERATOR
            && mb_strpos((string) $this->name, 'バイクヤード') !== false;
    }

    /** 加瀬倉庫の「レンタルボックス」（バイクヤード以外）。1.6畳ルールの注記対象。 */
    public function isKaseRentalBox(): bool
    {
        return $this->operator === self::KASE_OPERATOR && ! $this->isKaseBikeYard();
    }

    /**
     * size_text から下限・上限（畳）を取り出す。畳/帖・各種チルダ対応。取れなければ [null, null]。
     *
     * @return array{0: ?float, 1: ?float}
     */
    public function sizeJoBounds(): array
    {
        $s = $this->size_text;
        if ($s === null || $s === '') {
            return [null, null];
        }
        $t = str_replace(["\u{301C}", "\u{007E}", "\u{FF5E}"], '~', $s);
        if (! preg_match_all('/([0-9]+(?:\.[0-9]+)?)\s*(?:畳|帖)/u', $t, $m)) {
            return [null, null];
        }
        $nums = array_map('floatval', $m[1]);

        return [min($nums), max($nums)];
    }

    /**
     * 加瀬レンタルボックスで、size_text の下限がバイク不可（1.6畳未満）か。
     * true のとき下限サイズ・monthly_fee_min はバイク不可区画のものなので、表示側で断り書きが要る。
     */
    public function kaseLowerBelowBikeMin(): bool
    {
        if (! $this->isKaseRentalBox()) {
            return false;
        }
        [$lo] = $this->sizeJoBounds();

        return $lo !== null && $lo < self::KASE_BIKE_MIN_JO;
    }

    /**
     * この物件が持つ加瀬区画種別コードの配列（未取得なら空）。
     *
     * @return array<int, string>
     */
    public function kaseTypeCodes(): array
    {
        return $this->types->pluck('type_code')->all();
    }

    /**
     * 与えたコードのいずれかを持つか。
     *
     * @param  array<int, string>  $codes
     */
    public function hasAnyKaseType(array $codes): bool
    {
        return $this->types->whereIn('type_code', $codes)->isNotEmpty();
    }

    /**
     * 表示用の種別ラベル [code => label]（config 駆動。未知コードは除外）。
     * 種別を分けて見せるための唯一の整形口。表示名はコードに直書きせず config から引く。
     *
     * @return array<string, string>
     */
    public function kaseTypeLabels(): array
    {
        $map = (array) config('rental_garage.kase_types', []);
        $out = [];
        foreach ($this->kaseTypeCodes() as $code) {
            if (isset($map[$code])) {
                $out[$code] = $map[$code];
            }
        }

        return $out;
    }

    /**
     * 「バイク収納可能な区画は原則 下段・1.6畳以上」注記（安武さん要望）を出すか。
     *
     * cntn / trnk を含むときのみ true。bike / bike-out（バイク専用）には出さない。
     * ★ types 未取得（コマンド未実行）の間は名前ベースの isKaseRentalBox() でフォールバックし、
     *   誤認防止側（注記を出す側）に倒す。types が入れば type_code 判定に切り替わる。
     */
    public function showsKaseBikeSizeNote(): bool
    {
        $noteTypes = (array) config('rental_garage.kase_bike_size_note_types', ['cntn', 'trnk']);

        if ($this->relationLoaded('types') && $this->types->isNotEmpty()) {
            return $this->hasAnyKaseType($noteTypes);
        }

        return $this->isKaseRentalBox();
    }

    /**
     * この物件が持つ区画種別の説明 [['label'=>…, 'body'=>…], …]（阿部さん要望）。
     * config の kase_type_descriptions のうち、この物件が持つ type_code に該当し
     * label / body が揃っているものだけを config の並び順で返す（未取得なら空）。
     * 種別を分けて売りを見せるための唯一の整形口。文言はコードに直書きせず config から引く。
     *
     * @return array<int, array{code: string, label: string, body: string}>
     */
    public function kaseTypeDescriptions(): array
    {
        $defs = (array) config('rental_garage.kase_type_descriptions', []);
        $codes = $this->kaseTypeCodes();
        $out = [];
        foreach ($defs as $code => $def) { // config の並び順で安定させる
            if (in_array($code, $codes, true) && isset($def['label'], $def['body'])) {
                $out[] = ['code' => (string) $code, 'label' => (string) $def['label'], 'body' => (string) $def['body']];
            }
        }

        return $out;
    }

    /**
     * バイクスロープ無料レンタル(宿題④)の対象か。
     * 対象都道府県 かつ cntn を持ち かつ 対象外物件でないこと。
     */
    public function showsKaseSlopeRental(): bool
    {
        $prefs = (array) config('rental_garage.kase_slope.prefectures', []);
        if (! in_array($this->prefecture, $prefs, true)) {
            return false;
        }
        if (! $this->hasAnyKaseType(['cntn'])) {
            return false;
        }

        return ! $this->matchesKaseSlopeExcluded();
    }

    /**
     * スロープ・レンタル対象外物件（name 照合）か。
     * config のトークンを name と完全一致で判定する（部分一致は「旭」等の断片が
     * 別物件を巻き込むため不可。config には実 name のフル値を入れること）。
     */
    public function matchesKaseSlopeExcluded(): bool
    {
        $excluded = (array) config('rental_garage.kase_slope.excluded', []);
        $name = (string) $this->name;
        foreach ($excluded as $token) {
            if ($token !== '' && $name === (string) $token) {
                return true;
            }
        }

        return false;
    }
}
